<?php

namespace App\Console\Commands;

use App\Http\Controllers\RouteController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Isi Redis dengan semua rute antar kota di config/kota.php, supaya pengunjung
 * langsung dapat hasil dari Redis tanpa menunggu HeiGIT.
 *
 * Kuota HeiGIT gratis 2.000 rute/hari, sedangkan semua kombinasi ±8.000 rute.
 * Jadi perintah ini berhenti sendiri saat kuota hampir habis. Saat dijalankan lagi,
 * rute yang sudah ada di Redis dilewati, jadi otomatis melanjutkan.
 *
 * Contoh:
 *   php artisan rute:warmup                         # semua rute (lanjut dari yang belum ada)
 *   php artisan rute:warmup --kota=pangandaran      # hanya rute dari/ke kota baru
 *   php artisan rute:warmup --kota=bogor --ulang    # koordinat Bogor diubah -> hitung ulang
 *   php artisan rute:warmup --ulang                 # hitung ulang SEMUA rute
 */
class RuteWarmup extends Command
{
    protected $signature = 'rute:warmup
        {--kota=* : Hanya rute dari/ke kota ini (key di config/kota.php), misalnya kota yang baru ditambah}
        {--ulang : Hitung ulang walaupun sudah ada di Redis (misalnya setelah koordinat diubah)}
        {--sisakan= : Berhenti kalau sisa kuota harian HeiGIT tinggal segini (untuk pengunjung website). Default: RUTE_WARMUP_SISAKAN di .env}
        {--jeda=2 : Jeda antar permintaan ke HeiGIT (detik), batas HeiGIT 40/menit}';

    protected $description = 'Hitung semua rute lewat HeiGIT dan simpan ke Redis (otomatis lanjut kalau terputus)';

    /** Kota asal yang dikerjakan paling awal: daerah asal pemudik terbanyak */
    private const KOTA_PRIORITAS = ['jakarta', 'bogor', 'depok', 'tangerang', 'tangerang-selatan', 'bekasi'];

    private RouteController $controller;

    // Hitungan untuk ringkasan di akhir
    private int $jumlahBaru = 0;
    private int $jumlahGagal = 0;
    private bool $berhentiKarenaKuota = false;


    public function handle(RouteController $controller): int
    {
        $this->controller = $controller;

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
            $this->info('Semua rute sudah ada di Redis. Tidak ada yang perlu dihitung.');

            return self::SUCCESS;
        }

        // Langkah 4: hitung lewat HeiGIT dan simpan ke Redis, satu per satu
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
            $key = RouteController::redisKey($asal, $tujuan);   // contoh: "rute:v1:jakarta:semarang"

            if (! Redis::exists($key)) {
                $belumAda[] = $rute;
            }
        }

        return $belumAda;
    }


    /** Hitung setiap rute lewat HeiGIT lalu simpan ke Redis. Berhenti kalau kuota hampir habis. */
    private function hitungSemuaRute(array $daftarRute): void
    {
        $sisakan = (int) ($this->option('sisakan') ?? config('services.heigit.warmup_sisakan'));
        $jedaDetik = (float) $this->option('jeda');

        $this->info(count($daftarRute)." rute belum ada di Redis dan akan dihitung (berhenti kalau sisa kuota HeiGIT tinggal {$sisakan}).");

        $progress = $this->output->createProgressBar(count($daftarRute));
        $progress->start();

        foreach ($daftarRute as $rute) {
            $asal = $rute[0];
            $tujuan = $rute[1];

            // Sisa kuota harian sudah mencapai batas -> berhenti (lanjut besok)
            $sisaKuota = $this->controller->sisaKuotaHeigit;   // null = belum tahu (belum ada panggilan ke HeiGIT)
            if ($sisaKuota !== null && $sisaKuota <= $sisakan) {
                $this->berhentiKarenaKuota = true;
                break;
            }

            // Hitung 1 rute (kalau kena batas per menit, otomatis tunggu lalu coba lagi)
            $hasil = $this->hitungSatuRute($asal, $tujuan);

            if ($hasil === 'kuota_habis') {
                // Kuota harian HeiGIT habis -> berhenti (lanjut besok)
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
            usleep((int) ($jedaDetik * 1000000));   // jeda supaya tidak melewati batas 40/menit
        }

        // Tampilkan progres terakhir (tidak dipaksa 100% kalau berhenti di tengah)
        $progress->display();
        $this->newLine(2);
    }


    /**
     * Hitung 1 rute lewat HeiGIT lalu simpan ke Redis.
     *
     * Kalau kena batas PER MENIT HeiGIT (429): tunggu 60 detik, lalu coba lagi rute yang SAMA
     * (maksimal 3 kali). Jadi rute tidak terlewat dan tidak perlu menunggu run berikutnya.
     *
     * Hasil: 'berhasil' | 'gagal' | 'kuota_habis' | 'dilewati' (masih 429 setelah 3 kali coba)
     */
    private function hitungSatuRute(string $asal, string $tujuan): string
    {
        $maksimalPercobaan = 3;

        for ($percobaan = 1; $percobaan <= $maksimalPercobaan; $percobaan++) {
            try {
                // Hitung lewat HeiGIT dan simpan ke Redis (lihat RouteController::ambilRute)
                $this->controller->ambilRute($asal, $tujuan, paksaHitungUlang: true);

                return 'berhasil';
            } catch (RuntimeException $e) {
                $kodeError = $e->getCode();

                // 503 = kuota HARIAN habis -> tidak ada gunanya mencoba lagi hari ini
                if ($kodeError === 503) {
                    return 'kuota_habis';
                }

                // 429 = batas PER MENIT tercapai -> tunggu 60 detik, lalu ulangi rute yang sama
                if ($kodeError === 429) {
                    $this->newLine();
                    $this->warn("{$asal} -> {$tujuan}: batas per menit HeiGIT tercapai, tunggu 60 detik lalu coba lagi ({$percobaan}/{$maksimalPercobaan})...");
                    sleep(60);

                    continue;
                }

                // Error lain (misalnya rute tidak ditemukan) -> catat, lanjut ke rute berikutnya
                $this->newLine();
                $this->warn("{$asal} -> {$tujuan}: {$e->getMessage()}");

                return 'gagal';
            }
        }

        // Sudah 3 kali tetap kena 429 -> lewati dulu, akan dihitung lagi di run berikutnya
        $this->newLine();
        $this->warn("{$asal} -> {$tujuan}: dilewati, masih kena batas per menit setelah {$maksimalPercobaan} kali coba.");

        return 'dilewati';
    }


    /** Tabel ringkasan setelah selesai / berhenti */
    private function tampilkanRingkasan(int $jumlahRute): void
    {
        $belumDihitung = $jumlahRute - $this->jumlahBaru - $this->jumlahGagal;
        $sisaKuota = $this->controller->sisaKuotaHeigit ?? '-';

        $this->table(
            ['Baru disimpan', 'Gagal', 'Belum dihitung', 'Sisa kuota HeiGIT hari ini'],
            [[$this->jumlahBaru, $this->jumlahGagal, $belumDihitung, $sisaKuota]]
        );

        if ($this->berhentiKarenaKuota) {
            $this->warn("Berhenti karena kuota HeiGIT hari ini hampir habis. Jalankan lagi besok, {$belumDihitung} rute sisanya akan dilanjutkan.");
        }
    }
}
