<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * RISET GEOAPIFY: peta + hitung rute dari Geoapify.
 * Terpisah dari versi MapTiler + HeiGIT (RouteController), keduanya bisa dibandingkan.
 *
 *   /geoapify/rute                          halaman pilih kota
 *   /geoapify/rute-anda?from=..&to=..       halaman hasil (peta Geoapify)
 *   /api/geoapify/route?from=..&to=..       API rute (Redis -> Geoapify)
 */
class GeoapifyController extends Controller
{
    /** Halaman awal "Mau mudik ke mana?": /geoapify/rute */
    public function pilih()
    {
        return view('geoapify.rute', ['kota' => config('kota')]);
    }

    /** Halaman hasil: /geoapify/rute-anda?from=jakarta&to=depok */
    public function index(Request $request)
    {
        $kota = config('kota');
        $from = $request->query('from');
        $to = $request->query('to');

        // Kota belum dipilih / tidak valid / sama -> kembali ke halaman pilih kota
        if (! isset($kota[$from], $kota[$to]) || $from === $to) {
            return redirect()->route('geoapify.pilih');
        }

        return view('geoapify.rute-anda', [
            'kota' => $kota,
            'from' => $from,
            'to' => $to,
            'geoapifyKey' => config('services.geoapify.key'),
            'mapStyle' => config('services.geoapify.map_style'),
        ]);
    }

    /** GET /api/geoapify/route?from=jakarta&to=depok -> jarak, waktu, garis rute */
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
            // code exception = HTTP status (404 rute tidak ada, 429 batas, 500/502 error)
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 500);
        }

        return response()->json([
            'from' => $kota[$request->from],
            'to' => $kota[$request->to],
            ...$hasil,
        ]);
    }

    /** Nama key Redis untuk satu rute Geoapify, misalnya "geoapify:v1:jakarta:semarang" */
    public static function redisKey(string $from, string $to): string
    {
        return "geoapify:v1:{$from}:{$to}";
    }

    /**
     * Ambil rute dari Redis. Kalau belum ada, hitung lewat Geoapify lalu simpan ke Redis
     * (string biasa, tanpa TTL).
     *
     * $paksaHitungUlang = true: lewati Redis, selalu hitung di Geoapify (dipakai geoapify:warmup --ulang).
     *
     * @return array{distance_km: float, duration_min: int, geometry: string}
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

        // 2. Belum ada -> hitung lewat Geoapify
        $hasil = $this->hitungDiGeoapify(config('kota')[$from], config('kota')[$to]);

        // 3. Simpan ke Redis tanpa TTL
        Redis::set($redisKey, json_encode($hasil));

        return $hasil;
    }

    /** Panggil Geoapify Routing API untuk menghitung rute mobil antara dua kota. */
    private function hitungDiGeoapify(array $from, array $to): array
    {
        $key = config('services.geoapify.key');

        if (! $key) {
            throw new RuntimeException('GEOAPIFY_KEY belum diisi di .env', 500);
        }

        // Geoapify memakai format "lat,lon|lat,lon" (kebalikan HeiGIT yang [lng, lat])
        $response = Http::timeout(15)->get('https://api.geoapify.com/v1/routing', [
            'waypoints' => "{$from['lat']},{$from['lng']}|{$to['lat']},{$to['lng']}",
            'mode' => 'drive',
            'apiKey' => $key,
        ]);

        if ($response->status() === 429) {
            $this->catatPemakaian('ditolak_429');
            throw new RuntimeException('Batas permintaan Geoapify tercapai, coba lagi sebentar lagi', 429);
        }

        if ($response->failed()) {
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Gagal mengambil rute dari Geoapify (HTTP '.$response->status().')', 502);
        }

        $rute = $response->json('features.0');

        if (! $rute) {
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Rute tidak ditemukan', 404);
        }

        $this->catatPemakaian('berhasil');

        // Geoapify: jarak dalam meter, waktu dalam detik, garis rute GeoJSON MultiLineString [[[lon, lat], ...]]
        return [
            'distance_km' => round($rute['properties']['distance'] / 1000, 1),
            'duration_min' => (int) round($rute['properties']['time'] / 60),
            // Dikompres jadi encoded polyline supaya kecil di Redis (±10 KB, bukan ±60 KB),
            // formatnya sama dengan versi HeiGIT, jadi di browser bisa di-decode dengan cara yang sama
            'geometry' => $this->encodePolyline($rute['geometry']['coordinates']),
        ];
    }

    /**
     * Ubah koordinat GeoJSON MultiLineString [[[lon, lat], ...], ...] menjadi satu
     * encoded polyline (format Google, presisi 5).
     */
    private function encodePolyline(array $multiLine): string
    {
        $hasil = '';
        $latSebelum = 0;
        $lngSebelum = 0;

        foreach ($multiLine as $garis) {
            foreach ($garis as $titik) {
                $lat = (int) round($titik[1] * 100000);
                $lng = (int) round($titik[0] * 100000);

                // Yang disimpan hanya selisih dari titik sebelumnya
                $hasil .= $this->encodeAngka($lat - $latSebelum);
                $hasil .= $this->encodeAngka($lng - $lngSebelum);

                $latSebelum = $lat;
                $lngSebelum = $lng;
            }
        }

        return $hasil;
    }

    /** Encode satu angka ke format polyline */
    private function encodeAngka(int $angka): string
    {
        $angka = $angka < 0 ? ~($angka << 1) : ($angka << 1);
        $teks = '';

        while ($angka >= 0x20) {
            $teks .= chr((0x20 | ($angka & 0x1f)) + 63);
            $angka >>= 5;
        }

        return $teks.chr($angka + 63);
    }

    /**
     * Hitung pemakaian Geoapify per hari di Redis, hash "geoapify:pemakaian:2026-12-08".
     * $jenis: 'berhasil' | 'gagal' | 'ditolak_429'
     *
     * Tanggal memakai UTC, sama dengan dashboard Geoapify (jatah harian kemungkinan
     * di-reset 00.00 UTC = 07.00 WIB).
     */
    private function catatPemakaian(string $jenis): void
    {
        Redis::hincrby('geoapify:pemakaian:'.self::tanggalKuota(), $jenis, 1);
    }

    /** Tanggal jatah kredit Geoapify (UTC), misalnya "2026-12-08" */
    public static function tanggalKuota(): string
    {
        return now('UTC')->format('Y-m-d');
    }

    /**
     * Perkiraan kredit Geoapify yang sudah dipakai APLIKASI hari ini (berhasil + gagal).
     * Ditolak 429 dianggap tidak memakai kredit.
     * Pemakaian di luar aplikasi (tes manual, tile peta) tidak ikut terhitung, cek dashboard.
     */
    public static function kreditTerpakaiHariIni(): int
    {
        $pemakaian = Redis::hgetall('geoapify:pemakaian:'.self::tanggalKuota());

        return (int) ($pemakaian['berhasil'] ?? 0) + (int) ($pemakaian['gagal'] ?? 0);
    }
}
