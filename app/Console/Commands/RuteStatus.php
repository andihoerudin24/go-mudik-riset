<?php

namespace App\Console\Commands;

use App\Http\Controllers\RouteController;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

/**
 * Tampilkan progres warmup & kuota HeiGIT tanpa memanggil HeiGIT (tidak memakai kuota).
 *
 *   php artisan rute:status
 *
 * Data kuota diambil dari Redis, dicatat setiap kali aplikasi memanggil HeiGIT
 * (lihat RouteController::catatSisaKuota dan catatPemakaian).
 */
class RuteStatus extends Command
{
    protected $signature = 'rute:status';

    protected $description = 'Lihat jumlah rute di Redis, sisa kuota HeiGIT, dan perkiraan selesai warmup';

    public function handle(): int
    {
        // 1. Hitung rute yang sudah ada di Redis
        $semuaKota = array_keys(config('kota'));
        $totalRute = 0;
        $sudahAda = 0;

        foreach ($semuaKota as $asal) {
            foreach ($semuaKota as $tujuan) {
                if ($asal === $tujuan) {
                    continue;
                }

                $totalRute++;

                if (Redis::exists(RouteController::redisKey($asal, $tujuan))) {
                    $sudahAda++;
                }
            }
        }

        $belumAda = $totalRute - $sudahAda;
        $persen = round($sudahAda / $totalRute * 100, 1);

        // 2. Sisa kuota HeiGIT (dicatat dari panggilan HeiGIT terakhir)
        $kuota = Redis::hgetall('heigit:kuota');

        // 3. Pemakaian HeiGIT hari ini (WIB)
        $tanggal = now('Asia/Jakarta')->format('Y-m-d');
        $pemakaian = Redis::hgetall("heigit:pemakaian:{$tanggal}");
        $berhasil = (int) ($pemakaian['berhasil'] ?? 0);
        $gagal = (int) ($pemakaian['gagal'] ?? 0);
        $ditolak = (int) ($pemakaian['ditolak_429'] ?? 0);

        // 4. Tampilkan
        $this->newLine();
        $this->line("  Rute di Redis       : {$sudahAda} / {$totalRute} ({$persen}%)");
        $this->line("  Belum ada           : {$belumAda}");

        if ($kuota) {
            // Tampilkan dalam WIB
            $jamReset = Carbon::createFromTimestamp((int) $kuota['reset'], 'Asia/Jakarta')->format('d M H:i');
            $dicatat = Carbon::createFromTimestamp((int) $kuota['diperbarui'], 'Asia/Jakarta')->format('d M H:i');
            $this->line("  Sisa kuota HeiGIT   : {$kuota['sisa']} / {$kuota['limit']} (reset {$jamReset}, dicatat {$dicatat})");
        } else {
            $this->line('  Sisa kuota HeiGIT   : belum ada data (belum ada panggilan ke HeiGIT sejak pencatatan aktif)');
        }

        $this->line('  Pemakaian hari ini  : '.($berhasil + $gagal + $ditolak)." (berhasil {$berhasil}, gagal {$gagal}, ditolak 429: {$ditolak})");

        // 5. Perkiraan selesai: kuota harian dikurangi yang disisakan untuk pengunjung
        $sisakan = (int) config('services.heigit.warmup_sisakan');
        $limitHarian = (int) ($kuota['limit'] ?? 2000);
        $rutePerHari = $limitHarian - $sisakan;

        if ($belumAda === 0) {
            $this->line('  Perkiraan selesai   : sudah lengkap ✅');
        } elseif ($rutePerHari <= 0) {
            $this->line("  Perkiraan selesai   : tidak akan selesai, RUTE_WARMUP_SISAKAN ({$sisakan}) >= kuota harian ({$limitHarian})");
        } else {
            $hari = (int) ceil($belumAda / $rutePerHari);
            $this->line("  Perkiraan selesai   : ±{$hari} hari (±{$rutePerHari} rute/hari, RUTE_WARMUP_SISAKAN={$sisakan})");
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
