<?php

namespace App\Console\Commands;

use App\Http\Controllers\StadiaController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * RISET STADIA MAPS: isi Redis dengan semua rute antar kota lewat Stadia (Valhalla).
 * Sama seperti rute:warmup (HeiGIT) dan geoapify:warmup.
 *
 * PENTING: hanya jalan kalau STADIA_CACHE=true. Syarat layanan Stadia melarang cache di server
 * dan membuat database turunan, jadi nyalakan HANYA setelah ada izin tertulis dari Stadia
 * (lihat docs/konsep-stadia.md).
 *
 * Kredit Stadia dihitung PER BULAN (gratis 200.000), 1 rute = 20 kredit.
 * Semua 8.010 rute = 160.200 kredit. Stadia tidak mengirim sisa kuota, jadi perintah ini
 * menghitung sendiri (StadiaController::kreditTerpakaiBulanIni) dan berhenti saat perkiraan
 * sisanya tinggal STADIA_WARMUP_SISAKAN. Dijalankan lagi -> otomatis lanjut.
 *
 * Contoh:
 *   php artisan stadia:warmup                         # semua rute (lanjut dari yang belum ada)
 *   php artisan stadia:warmup --kota=pangandaran      # hanya rute dari/ke kota baru
 *   php artisan stadia:warmup --kota=bogor --ulang    # koordinat Bogor diubah -> hitung ulang
 */
class StadiaWarmup extends Command
{
    protected $signature = 'stadia:warmup
        {--kota=* : Hanya rute dari/ke kota ini (key di config/kota.php), misalnya kota yang baru ditambah}
        {--ulang : Hitung ulang walaupun sudah ada di Redis (misalnya setelah koordinat diubah)}
        {--sisakan= : Berhenti kalau perkiraan sisa kredit BULAN INI tinggal segini (untuk tile peta & pengunjung). Default: STADIA_WARMUP_SISAKAN di .env}
        {--jeda=0.5 : Jeda antar permintaan ke Stadia (detik)}';

    protected $description = 'RISET STADIA: hitung semua rute lewat Stadia dan simpan ke Redis (hanya kalau STADIA_CACHE=true)';

    /** Kota asal yang dikerjakan paling awal: daerah asal pemudik terbanyak */
    private const KOTA_PRIORITAS = ['jakarta', 'bogor', 'depok', 'tangerang', 'tangerang-selatan', 'bekasi'];

    private StadiaController $controller;

    // Hitungan untuk ringkasan di akhir
    private int $jumlahBaru = 0;
    private int $jumlahGagal = 0;
    private bool $berhentiKarenaKuota = false;


    public function handle(StadiaController $controller): int
    {
        $this->controller = $controller;

        // Langkah 0: cache Stadia harus dinyalakan (dan sudah ada izin dari Stadia)
        if (! StadiaController::cacheAktif()) {
            $this->error('Cache Stadia MATI (STADIA_CACHE=false). Warmup tidak dijalankan.');
            $this->line('Syarat layanan Stadia melarang cache di server ("server-side caching is prohibited").');
            $this->line('Nyalakan STADIA_CACHE=true HANYA setelah ada izin tertulis dari Stadia. Lihat docs/konsep-stadia.md.');

            return self::FAILURE;
        }

        if (! config('services.stadia.key')) {
            $this->error('STADIA_KEY belum diisi di .env');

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
            $this->info('Semua rute Stadia sudah ada di Redis. Tidak ada yang perlu dihitung.');

            return self::SUCCESS;
        }

        // Langkah 4: hitung lewat Stadia dan simpan ke Redis, satu per satu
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
            $key = StadiaController::redisKey($asal, $tujuan);   // contoh: "stadia:v1:jakarta:semarang"

            if (! Redis::exists($key)) {
                $belumAda[] = $rute;
            }
        }

        return $belumAda;
    }


    /** Hitung setiap rute lewat Stadia lalu simpan ke Redis. Berhenti kalau kredit bulan ini hampir habis. */
    private function hitungSemuaRute(array $daftarRute): void
    {
        $kreditBulanan = (int) config('services.stadia.kredit_bulanan');
        $sisakan = (int) ($this->option('sisakan') ?? config('services.stadia.warmup_sisakan'));
        $jedaDetik = (float) $this->option('jeda');

        // Contoh: 200.000 - 30.000 = warmup boleh memakai sampai 170.000 kredit bulan ini
        $batasPakai = $kreditBulanan - $sisakan;

        $this->info(count($daftarRute).' rute belum ada di Redis dan akan dihitung ('.StadiaController::KREDIT_PER_RUTE.' kredit per rute).');
        $this->info('Kredit rute dipakai aplikasi bulan ini (UTC): '.StadiaController::kreditTerpakaiBulanIni()." / {$kreditBulanan}, berhenti di {$batasPakai} (sisakan {$sisakan}).");

        $progress = $this->output->createProgressBar(count($daftarRute));
        $progress->start();

        foreach ($daftarRute as $rute) {
            $asal = $rute[0];
            $tujuan = $rute[1];

            // Rute berikutnya akan melewati batas -> berhenti (lanjut bulan depan / setelah naik paket)
            if (StadiaController::kreditTerpakaiBulanIni() + StadiaController::KREDIT_PER_RUTE > $batasPakai) {
                $this->berhentiKarenaKuota = true;
                break;
            }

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
            usleep((int) ($jedaDetik * 1000000));   // jeda supaya tidak dianggap berlebihan oleh Stadia
        }

        // Tampilkan progres terakhir (tidak dipaksa 100% kalau berhenti di tengah)
        $progress->display();
        $this->newLine(2);
    }


    /**
     * Hitung 1 rute lewat Stadia lalu simpan ke Redis.
     *
     * Stadia tidak punya batas per detik yang tetap: 429 berarti kredit bulan ini habis
     * (StadiaController mengubahnya jadi 503). Jadi tidak perlu tunggu-lalu-coba-lagi
     * seperti HeiGIT dan Geoapify: langsung berhenti.
     *
     * Hasil: 'berhasil' | 'gagal' | 'kuota_habis'
     */
    private function hitungSatuRute(string $asal, string $tujuan): string
    {
        try {
            // Hitung lewat Stadia dan simpan ke Redis (lihat StadiaController::ambilRute)
            $this->controller->ambilRute($asal, $tujuan, paksaHitungUlang: true);

            return 'berhasil';
        } catch (RuntimeException $e) {
            // 503 = kredit Stadia bulan ini habis -> berhenti
            if ($e->getCode() === 503) {
                $this->newLine();
                $this->warn('Stadia menolak (429): kredit bulan ini habis atau sedang dibatasi.');

                return 'kuota_habis';
            }

            // Error lain (rute tidak ditemukan, timeout, dll) -> catat, lanjut ke rute berikutnya
            $this->newLine();
            $this->warn("{$asal} -> {$tujuan}: {$e->getMessage()}");

            return 'gagal';
        }
    }


    /** Tabel ringkasan setelah selesai / berhenti */
    private function tampilkanRingkasan(int $jumlahRute): void
    {
        $belumDihitung = $jumlahRute - $this->jumlahBaru - $this->jumlahGagal;
        $kreditBulanan = (int) config('services.stadia.kredit_bulanan');
        $terpakai = StadiaController::kreditTerpakaiBulanIni();

        $this->table(
            ['Baru disimpan', 'Gagal', 'Belum dihitung', 'Kredit rute dipakai aplikasi bulan ini (UTC)'],
            [[$this->jumlahBaru, $this->jumlahGagal, $belumDihitung, "{$terpakai} / {$kreditBulanan}"]]
        );

        $this->line('Angka kredit di atas hanya untuk rute dari aplikasi (tile peta tidak terhitung). Angka pastinya lihat dashboard Stadia.');

        if ($this->berhentiKarenaKuota) {
            $this->warn("Berhenti karena kredit Stadia bulan ini hampir habis. Jalankan lagi bulan depan atau setelah naik paket, {$belumDihitung} rute sisanya akan dilanjutkan.");
        }
    }
}
