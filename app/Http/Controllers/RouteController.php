<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\Rule;
use RuntimeException;

class RouteController extends Controller
{
    /** Sisa kuota harian HeiGIT dari balasan terakhir (header X-Ratelimit-Remaining) */
    public ?int $sisaKuotaHeigit = null;

    /** Halaman awal "Mau mudik ke mana?": /rute */
    public function pilih()
    {
        return view('rute', ['kota' => config('kota')]);
    }

    /** Halaman hasil "Rute Anda": /rute-anda?from=jakarta&to=depok */
    public function index(Request $request)
    {
        $kota = config('kota');
        $from = $request->query('from');
        $to = $request->query('to');

        // Kota belum dipilih / tidak valid / sama -> kembali ke halaman pilih kota
        if (! isset($kota[$from], $kota[$to]) || $from === $to) {
            return redirect()->route('rute.pilih');
        }

        return view('rute-anda', [
            'kota' => $kota,
            'from' => $from,
            'to' => $to,
            'maptilerKey' => config('services.maptiler.key'),
            'maptilerStyle' => config('services.maptiler.style'),
        ]);
    }

    /** GET /api/route?from=jakarta&to=depok -> jarak, ETA, garis rute */
    public function route(Request $request)
    {
        $kota = config('kota');

        $request->validate([
            'from' => ['required', Rule::in(array_keys($kota))],
            'to' => ['required', Rule::in(array_keys($kota))],
        ]);

        try {
            $hasil = $this->ambilRute($request->from, $request->to);
        } catch (RuntimeException $e) {
            // code exception = HTTP status (404 rute tidak ada, 500/502 error)
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 500);
        }

        return response()->json([
            'from' => $kota[$request->from],
            'to' => $kota[$request->to],
            ...$hasil,
        ]);
    }

    /** Nama key Redis untuk satu rute, misalnya "rute:v1:jakarta:semarang" */
    public static function redisKey(string $from, string $to): string
    {
        return "rute:v1:{$from}:{$to}";
    }

    /**
     * Ambil rute dari Redis. Kalau belum ada, hitung lewat HeiGIT lalu simpan ke Redis.
     * Dipakai oleh API /api/route dan perintah "php artisan rute:warmup".
     *
     * @return array{distance_km: float, duration_min: int, geometry: string}
     *
     * @throws RuntimeException kalau rute tidak ditemukan / HeiGIT error (tidak disimpan ke Redis)
     */
    public function ambilRute(string $from, string $to, bool $paksaHitungUlang = false): array
    {
        $redisKey = self::redisKey($from, $to);

        // 1. Cek Redis dulu
        if (! $paksaHitungUlang) {
            $simpanan = Redis::get($redisKey);

            if ($simpanan) {
                return json_decode($simpanan, true);
            }
        }

        // 2. Belum ada di Redis -> hitung lewat HeiGIT
        $hasil = $this->hitungDiHeigit(config('kota')[$from], config('kota')[$to]);

        // 3. Simpan ke Redis sebagai string biasa, tanpa masa kedaluwarsa (TTL).
        //    Untuk menghitung ulang: php artisan rute:warmup --ulang (atau --kota=... --ulang)
        Redis::set($redisKey, json_encode($hasil));

        return $hasil;
    }

    /** Panggil HeiGIT openrouteservice untuk menghitung rute mobil antara dua kota. */
    private function hitungDiHeigit(array $from, array $to): array
    {
        $key = config('services.heigit.key');

        if (! $key) {
            throw new RuntimeException('HEIGIT_ORS_KEY belum diisi di .env', 500);
        }

        // Koordinat format [lng, lat]. Endpoint /json mengirim garis rute sebagai
        // encoded polyline (jauh lebih kecil dari /geojson).
        $response = Http::withHeaders(['Authorization' => $key])
            ->timeout(15)
            ->post(config('services.heigit.base_url').'/v2/directions/driving-car/json', [
                'coordinates' => [
                    [$from['lng'], $from['lat']],
                    [$to['lng'], $to['lat']],
                ],
                'units' => 'km',
                'instructions' => false,
            ]);

        // Catat sisa kuota HeiGIT (dari header balasan) ke Redis, untuk "php artisan rute:status"
        $this->catatSisaKuota($response);

        // HeiGIT membalas 404 kalau titik tidak bisa dijangkau lewat jalan
        if ($response->status() === 404) {
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Rute tidak ditemukan', 404);
        }

        // 429 + sisa kuota 0 = kuota HARIAN habis (baru bisa lagi besok) -> 503
        if ($response->status() === 429 && $this->sisaKuotaHeigit === 0) {
            $this->catatPemakaian('ditolak_429');
            throw new RuntimeException('Kuota harian HeiGIT habis', 503);
        }

        // 429 biasa = batas PER MENIT HeiGIT (40/menit) tercapai, bisa coba lagi sebentar lagi
        if ($response->status() === 429) {
            $this->catatPemakaian('ditolak_429');
            throw new RuntimeException('Batas per menit HeiGIT tercapai, coba lagi dalam 1 menit', 429);
        }

        if ($response->failed()) {
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Gagal mengambil rute dari HeiGIT (HTTP '.$response->status().')', 502);
        }

        $this->catatPemakaian('berhasil');
        $route = $response->json('routes.0');

        return [
            'distance_km' => round($route['summary']['distance'], 1),
            'duration_min' => (int) round($route['summary']['duration'] / 60),
            // Encoded polyline (presisi 5), di-decode di browser
            'geometry' => $route['geometry'],
        ];
    }

    /**
     * Simpan info kuota dari header balasan HeiGIT ke Redis (hash "heigit:kuota"):
     * sisa, limit, reset (jam kuota diperbarui), diperbarui (kapan dicatat).
     */
    private function catatSisaKuota($response): void
    {
        $sisa = $response->header('X-Ratelimit-Remaining');

        if ($sisa === '') {
            return;   // header tidak ada (misalnya HeiGIT error), tidak ada yang dicatat
        }

        $this->sisaKuotaHeigit = (int) $sisa;

        Redis::hmset('heigit:kuota', [
            'sisa' => (int) $sisa,
            'limit' => (int) $response->header('X-Ratelimit-Limit'),
            'reset' => (int) $response->header('X-Ratelimit-Reset'),   // Unix timestamp
            'diperbarui' => time(),
        ]);
    }

    /**
     * Hitung pemakaian HeiGIT per hari (WIB) di Redis, hash "heigit:pemakaian:2026-12-08".
     * $jenis: 'berhasil' | 'gagal' | 'ditolak_429'
     */
    private function catatPemakaian(string $jenis): void
    {
        $tanggal = now('Asia/Jakarta')->format('Y-m-d');

        Redis::hincrby("heigit:pemakaian:{$tanggal}", $jenis, 1);
    }
}
