<?php

namespace App\Console\Commands;

use App\Http\Controllers\GeoapifyController;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * RISET GEOAPIFY: isi Redis dengan semua rute antar kota di config/kota.php lewat Geoapify,
 * supaya pengunjung langsung dapat hasil dari Redis. Sama seperti rute:warmup (HeiGIT).
 *
 * Kredit Geoapify gratis 3.000/hari, sedangkan semua kombinasi 8.010 rute.
 * Geoapify TIDAK mengirim sisa kuota, jadi perintah ini menghitung sendiri kredit yang
 * dipakai aplikasi hari ini (lihat GeoapifyController::kreditTerpakaiHariIni) dan berhenti
 * saat perkiraan sisanya tinggal GEOAPIFY_WARMUP_SISAKAN. Dijalankan lagi -> otomatis lanjut.
 *
 * Contoh:
 *   php artisan geoapify:warmup                         # semua rute (lanjut dari yang belum ada)
 *   php artisan geoapify:warmup --kota=pangandaran      # hanya rute dari/ke kota baru
 *   php artisan geoapify:warmup --kota=bogor --ulang    # koordinat Bogor diubah -> hitung ulang
 *   php artisan geoapify:warmup --ulang                 # hitung ulang SEMUA rute
 */
class GeoapifyWarmup extends Command
{
    protected $signature = 'geoapify:warmup
        {--kota=* : Hanya rute dari/ke kota ini (key di config/kota.php), misalnya kota yang baru ditambah}
        {--ulang : Hitung ulang walaupun sudah ada di Redis (misalnya setelah koordinat diubah)}
        {--sisakan= : Berhenti kalau perkiraan sisa kredit hari ini tinggal segini (untuk pengunjung website). Default: GEOAPIFY_WARMUP_SISAKAN di .env}
        {--jeda=0.5 : Jeda antar permintaan ke Geoapify (detik), batas Geoapify 5/detik}';

    protected $description = 'RISET GEOAPIFY: hitung semua rute lewat Geoapify dan simpan ke Redis (otomatis lanjut kalau terputus)';

    /** Kota asal yang dikerjakan paling awal: daerah asal pemudik terbanyak */
    private const KOTA_PRIORITAS = ['jakarta', 'bogor', 'depok', 'tangerang', 'tangerang-selatan', 'bekasi'];

    private GeoapifyController $controller;

    // Hitungan untuk ringkasan di akhir
    private int $jumlahBaru = 0;
    private int $jumlahGagal = 0;
    private bool $berhentiKarenaKuota = false;


    public function handle(GeoapifyController $controller): int
    {
        $this->controller = $controller;

        if (! config('services.geoapify.key')) {
            $this->error('GEOAPIFY_KEY belum diisi di .env');

            return self::FAILURE;
        }

        // Langkah 1: pastikan kota di --kota ada di config/kota.php
        if (! $this->kotaValid()) {
            return self::FAILURE;
        }

        // Langkah 2: susun semua pasangan rute, misalnya ['jakarta', 'semarang']
        $daftarRute = $this->susunDaftarRute();

        // Langkah 3: lewati rute yang sudah ada di Redis (supaya bisa lanjut kalau terputus)
        if (! $this->option('ulang')) {
            $daftarRute = $this->buangYangSudahAdaDiRedis($daftarRute);
        }

        if (count($daftarRute) === 0) {
            $this->info('Semua rute Geoapify sudah ada di Redis. Tidak ada yang perlu dihitung.');

            return self::SUCCESS;
        }

        // Langkah 4: hitung lewat Geoapify dan simpan ke Redis, satu per satu
        $this->hitungSemuaRute($daftarRute);

        // Langkah 5: tampilkan ringkasan
        $this->tampilkanRingkasan(count($daftarRute));

        return self::SUCCESS;
    }


    /** Cek apakah semua kota di opsi --kota ada di config/kota.php */
    private function kotaValid(): bool
    {
        $semuaKota = config('kota');

        foreach ($this->option('kota') as $kota) {
            if (! isset($semuaKota[$kota])) {
                $this->error("Kota tidak ada di config/kota.php: {$kota}");

                return false;
            }
        }

        return true;
    }


    /**
     * Susun semua pasangan [asal, tujuan].
     * - Asal dan tujuan tidak boleh sama.
     * - Kota prioritas (Jabodetabek) dikerjakan paling awal.
     * - Kalau pakai --kota, hanya rute yang asal ATAU tujuannya kota tersebut.
     */
    private function susunDaftarRute(): array
    {
        $semuaKota = array_keys(config('kota'));
        $hanyaKota = $this->option('kota');

        // Urutan kota asal: kota prioritas dulu, baru kota lainnya
        $urutanAsal = self::KOTA_PRIORITAS;
        foreach ($semuaKota as $kota) {
            if (! in_array($kota, $urutanAsal)) {
                $urutanAsal[] = $kota;
            }
        }

        $daftarRute = [];

        foreach ($urutanAsal as $asal) {
            foreach ($semuaKota as $tujuan) {
                if ($asal === $tujuan) {
                    continue;
                }

                if (count($hanyaKota) > 0 && ! in_array($asal, $hanyaKota) && ! in_array($tujuan, $hanyaKota)) {
                    continue;
                }

                $daftarRute[] = [$asal, $tujuan];
            }
        }

        return $daftarRute;
    }


    /** Ambil hanya rute yang BELUM ada di Redis */
    private function buangYangSudahAdaDiRedis(array $daftarRute): array
    {
        $belumAda = [];

        foreach ($daftarRute as $rute) {
            $asal = $rute[0];
            $tujuan = $rute[1];
            $key = GeoapifyController::redisKey($asal, $tujuan);   // contoh: "geoapify:v1:jakarta:semarang"

            if (! Redis::exists($key)) {
                $belumAda[] = $rute;
            }
        }

        return $belumAda;
    }


    /** Hitung setiap rute lewat Geoapify lalu simpan ke Redis. Berhenti kalau kredit hari ini hampir habis. */
    private function hitungSemuaRute(array $daftarRute): void
    {
        $kreditHarian = (int) config('services.geoapify.kredit_harian');
        $sisakan = (int) ($this->option('sisakan') ?? config('services.geoapify.warmup_sisakan'));
        $jedaDetik = (float) $this->option('jeda');

        // Contoh: 3.000 - 200 = warmup boleh memakai sampai 2.800 kredit hari ini
        $batasPakai = $kreditHarian - $sisakan;

        $this->info(count($daftarRute)." rute belum ada di Redis dan akan dihitung.");
        $this->info("Kredit dipakai aplikasi hari ini (UTC): ".GeoapifyController::kreditTerpakaiHariIni()." / {$kreditHarian}, berhenti di {$batasPakai} (sisakan {$sisakan}).");

        $progress = $this->output->createProgressBar(count($daftarRute));
        $progress->start();

        foreach ($daftarRute as $rute) {
            $asal = $rute[0];
            $tujuan = $rute[1];

            // Perkiraan kredit hari ini sudah mencapai batas -> berhenti (lanjut besok)
            if (GeoapifyController::kreditTerpakaiHariIni() >= $batasPakai) {
                $this->berhentiKarenaKuota = true;
                break;
            }

            // Hitung 1 rute (kalau kena 429, otomatis tunggu lalu coba lagi)
            $hasil = $this->hitungSatuRute($asal, $tujuan);

            if ($hasil === 'kuota_habis') {
                $this->berhentiKarenaKuota = true;
                break;
            }

            if ($hasil === 'berhasil') {
                $this->jumlahBaru++;
            }

            if ($hasil === 'gagal') {
                $this->jumlahGagal++;
            }

            $progress->advance();
            usleep((int) ($jedaDetik * 1000000));   // jeda supaya tidak melewati batas 5/detik
        }

        // Tampilkan progres terakhir (tidak dipaksa 100% kalau berhenti di tengah)
        $progress->display();
        $this->newLine(2);
    }


    /**
     * Hitung 1 rute lewat Geoapify lalu simpan ke Redis.
     *
     * Geoapify membalas 429 untuk dua hal yang tidak bisa dibedakan (tidak ada header sisa kuota):
     *   - terlalu cepat (batas 5/detik)  -> hilang setelah menunggu sebentar
     *   - kredit harian habis            -> tetap 429 walaupun sudah menunggu
     * Jadi: tunggu 5 detik lalu coba lagi rute yang SAMA (maksimal 3 kali).
     * Kalau masih 429 -> anggap kredit harian habis, warmup berhenti.
     *
     * Hasil: 'berhasil' | 'gagal' | 'kuota_habis'
     */
    private function hitungSatuRute(string $asal, string $tujuan): string
    {
        $maksimalPercobaan = 3;

        for ($percobaan = 1; $percobaan <= $maksimalPercobaan; $percobaan++) {
            try {
                // Hitung lewat Geoapify dan simpan ke Redis (lihat GeoapifyController::ambilRute)
                $this->controller->ambilRute($asal, $tujuan, paksaHitungUlang: true);

                return 'berhasil';
            } catch (RuntimeException $e) {
                // 429 = terlalu cepat ATAU kredit habis -> tunggu 5 detik, lalu ulangi rute yang sama
                if ($e->getCode() === 429) {
                    $this->newLine();
                    $this->warn("{$asal} -> {$tujuan}: Geoapify menolak (429), tunggu 5 detik lalu coba lagi ({$percobaan}/{$maksimalPercobaan})...");
                    sleep(5);

                    continue;
                }

                // Error lain (misalnya rute tidak ditemukan) -> catat, lanjut ke rute berikutnya
                $this->newLine();
                $this->warn("{$asal} -> {$tujuan}: {$e->getMessage()}");

                return 'gagal';
            } catch (ConnectionException $e) {
                // Geoapify tidak menjawab dalam 15 detik (timeout) -> lanjut ke rute berikutnya
                $this->newLine();
                $this->warn("{$asal} -> {$tujuan}: Geoapify tidak merespons (timeout)");

                return 'gagal';
            }
        }

        // Sudah 3 kali tetap 429 -> kemungkinan besar kredit harian habis
        $this->newLine();
        $this->warn("Masih ditolak setelah {$maksimalPercobaan} kali coba, kemungkinan kredit harian Geoapify habis.");

        return 'kuota_habis';
    }


    /** Tabel ringkasan setelah selesai / berhenti */
    private function tampilkanRingkasan(int $jumlahRute): void
    {
        $belumDihitung = $jumlahRute - $this->jumlahBaru - $this->jumlahGagal;
        $kreditHarian = (int) config('services.geoapify.kredit_harian');
        $terpakai = GeoapifyController::kreditTerpakaiHariIni();

        $this->table(
            ['Baru disimpan', 'Gagal', 'Belum dihitung', 'Kredit dipakai aplikasi hari ini (UTC)'],
            [[$this->jumlahBaru, $this->jumlahGagal, $belumDihitung, "{$terpakai} / {$kreditHarian}"]]
        );

        $this->line('Angka kredit di atas hanya hitungan aplikasi. Angka pastinya lihat dashboard Geoapify.');

        if ($this->berhentiKarenaKuota) {
            $this->warn("Berhenti karena kredit Geoapify hari ini hampir habis. Jalankan lagi setelah reset (±07.00 WIB), {$belumDihitung} rute sisanya akan dilanjutkan.");
        }
    }
}
