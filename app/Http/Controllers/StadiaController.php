<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * RISET STADIA MAPS: peta + hitung rute (mesin Valhalla) dari Stadia Maps.
 * Terpisah dari versi HeiGIT (RouteController) dan Geoapify (GeoapifyController).
 *
 *   /stadia/rute                          halaman pilih kota
 *   /stadia/rute-anda?from=..&to=..       halaman hasil (peta Stadia)
 *   /api/stadia/route?from=..&to=..       API rute (langsung ke Stadia)
 *
 * PENTING: cache rute di Redis DEFAULT MATI (STADIA_CACHE=false).
 * Syarat layanan Stadia melarang cache di server ("server-side caching is prohibited")
 * dan membuat database turunan (lihat docs/konsep-stadia.md). Jadi selama mati,
 * setiap permintaan = 1 panggilan ke Stadia (20 kredit).
 *
 * Kodenya sudah siap: kalau Stadia memberi izin (perjanjian enterprise),
 * cukup isi STADIA_CACHE=true di .env, lalu cara kerjanya sama dengan HeiGIT dan Geoapify.
 */
class StadiaController extends Controller
{
    /** Halaman awal "Mau mudik ke mana?": /stadia/rute */
    public function pilih()
    {
        return view('stadia.rute', ['kota' => config('kota')]);
    }

    /** Halaman hasil: /stadia/rute-anda?from=jakarta&to=depok */
    public function index(Request $request)
    {
        $kota = config('kota');
        $from = $request->query('from');
        $to = $request->query('to');

        // Kota belum dipilih / tidak valid / sama -> kembali ke halaman pilih kota
        if (! isset($kota[$from], $kota[$to]) || $from === $to) {
            return redirect()->route('stadia.pilih');
        }

        return view('stadia.rute-anda', [
            'kota' => $kota,
            'from' => $from,
            'to' => $to,
            'stadiaKey' => config('services.stadia.key'),
            'mapStyle' => config('services.stadia.map_style'),
        ]);
    }

    /** GET /api/stadia/route?from=jakarta&to=depok -> jarak, waktu, garis rute */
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
            // code exception = HTTP status (404 rute tidak ada, 503 kredit habis, 502/504 error)
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 500);
        }

        return response()->json([
            'from' => $kota[$request->from],
            'to' => $kota[$request->to],
            ...$hasil,
        ]);
    }

    /** Cache rute Stadia di Redis sedang dinyalakan? (STADIA_CACHE di .env, default false) */
    public static function cacheAktif(): bool
    {
        return (bool) config('services.stadia.cache');
    }

    /** Nama key Redis untuk satu rute Stadia, misalnya "stadia:v1:jakarta:semarang" */
    public static function redisKey(string $from, string $to): string
    {
        return "stadia:v1:{$from}:{$to}";
    }

    /**
     * Ambil rute.
     * - Cache MATI (default): selalu hitung di Stadia, tidak disimpan.
     * - Cache NYALA: cek Redis dulu. Kalau belum ada, hitung di Stadia lalu simpan (tanpa TTL),
     *   sama seperti versi HeiGIT dan Geoapify.
     *
     * $paksaHitungUlang = true: lewati Redis, selalu hitung di Stadia (dipakai stadia:warmup --ulang).
     *
     * @return array{distance_km: float, duration_min: int, geometry: string}
     */
    public function ambilRute(string $from, string $to, bool $paksaHitungUlang = false): array
    {
        $kota = config('kota');

        // Cache mati -> langsung ke Stadia, tidak ada yang disimpan
        if (! self::cacheAktif()) {
            return $this->hitungDiStadia($kota[$from], $kota[$to]);
        }

        $redisKey = self::redisKey($from, $to);

        // 1. Cek Redis dulu
        if (! $paksaHitungUlang) {
            $simpanan = Redis::get($redisKey);

            if ($simpanan) {
                return json_decode($simpanan, true);
            }
        }

        // 2. Belum ada -> hitung lewat Stadia
        $hasil = $this->hitungDiStadia($kota[$from], $kota[$to]);

        // 3. Simpan ke Redis tanpa TTL
        Redis::set($redisKey, json_encode($hasil));

        return $hasil;
    }

    /**
     * Panggil Stadia Maps Routing API (Valhalla) untuk rute mobil antara dua kota.
     *
     * @return array{distance_km: float, duration_min: int, geometry: string}
     */
    public function hitungDiStadia(array $from, array $to): array
    {
        $key = config('services.stadia.key');

        if (! $key) {
            throw new RuntimeException('STADIA_KEY belum diisi di .env', 500);
        }

        try {
            $response = Http::timeout(15)->post('https://api.stadiamaps.com/route/v1?api_key='.$key, [
                'locations' => [
                    ['lat' => $from['lat'], 'lon' => $from['lng']],
                    ['lat' => $to['lat'], 'lon' => $to['lng']],
                ],
                'costing' => 'auto',              // mobil
                'units' => 'kilometers',
                'directions_type' => 'none',      // tanpa petunjuk arah, cukup jarak, waktu, garis
            ]);
        } catch (ConnectionException $e) {
            // Stadia tidak menjawab dalam 15 detik
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Stadia Maps tidak merespons, coba lagi', 504);
        }

        // Stadia tidak punya batas per detik yang tetap. 429 = kredit bulan ini habis (atau dibatasi Stadia)
        if ($response->status() === 429) {
            $this->catatPemakaian('ditolak_429');
            throw new RuntimeException('Kredit Stadia Maps bulan ini habis atau sedang dibatasi', 503);
        }

        // Valhalla membalas 400 kalau rute tidak bisa dibuat (misalnya error_code 442: no path found)
        if ($response->status() === 400) {
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Rute tidak ditemukan', 404);
        }

        if ($response->failed()) {
            $this->catatPemakaian('gagal');
            throw new RuntimeException('Gagal mengambil rute dari Stadia Maps (HTTP '.$response->status().')', 502);
        }

        $this->catatPemakaian('berhasil');

        // Valhalla: jarak (length) dalam km, waktu (time) dalam detik,
        // garis rute per "leg" berupa encoded polyline PRESISI 6
        $trip = $response->json('trip');

        // Gabungkan semua leg jadi satu daftar titik [lat, lng]
        $titik = [];
        foreach ($trip['legs'] as $leg) {
            foreach ($this->decodePolyline($leg['shape'], 6) as $satuTitik) {
                $titik[] = $satuTitik;
            }
        }

        return [
            'distance_km' => round($trip['summary']['length'], 1),
            'duration_min' => (int) round($trip['summary']['time'] / 60),
            // Diubah ke presisi 5 supaya sama dengan HeiGIT & Geoapify (browser pakai decodePolyline yang sama)
            'geometry' => $this->encodePolyline($titik),
        ];
    }

    /**
     * Ubah encoded polyline jadi daftar titik [lat, lng].
     * $presisi: 6 untuk Valhalla/Stadia (bagi 1.000.000), 5 untuk Google/HeiGIT (bagi 100.000).
     */
    private function decodePolyline(string $teks, int $presisi): array
    {
        $pembagi = 10 ** $presisi;
        $titik = [];
        $posisi = 0;
        $lat = 0;
        $lng = 0;

        while ($posisi < strlen($teks)) {
            // Baca selisih latitude, lalu selisih longitude
            $lat += $this->bacaAngka($teks, $posisi);
            $lng += $this->bacaAngka($teks, $posisi);

            $titik[] = [$lat / $pembagi, $lng / $pembagi];
        }

        return $titik;
    }

    /** Baca satu angka dari encoded polyline, $posisi ikut maju */
    private function bacaAngka(string $teks, int &$posisi): int
    {
        $hasil = 0;
        $geser = 0;

        do {
            $b = ord($teks[$posisi++]) - 63;
            $hasil |= ($b & 0x1f) << $geser;
            $geser += 5;
        } while ($b >= 0x20);

        return ($hasil & 1) ? ~($hasil >> 1) : ($hasil >> 1);
    }

    /** Ubah daftar titik [lat, lng] jadi encoded polyline presisi 5 */
    private function encodePolyline(array $titik): string
    {
        $hasil = '';
        $latSebelum = 0;
        $lngSebelum = 0;

        foreach ($titik as $satuTitik) {
            $lat = (int) round($satuTitik[0] * 100000);
            $lng = (int) round($satuTitik[1] * 100000);

            // Yang disimpan hanya selisih dari titik sebelumnya
            $hasil .= $this->encodeAngka($lat - $latSebelum);
            $hasil .= $this->encodeAngka($lng - $lngSebelum);

            $latSebelum = $lat;
            $lngSebelum = $lng;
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
     * Hitung pemakaian Stadia per BULAN (UTC, sama dengan periode tagihan Stadia)
     * di Redis, hash "stadia:pemakaian:2026-12". Ini hanya hitungan, bukan data rute.
     * $jenis: 'berhasil' | 'gagal' | 'ditolak_429'
     */
    private function catatPemakaian(string $jenis): void
    {
        Redis::hincrby('stadia:pemakaian:'.self::bulanKuota(), $jenis, 1);
    }

    /** Bulan jatah kredit Stadia (UTC), misalnya "2026-12" */
    public static function bulanKuota(): string
    {
        return now('UTC')->format('Y-m');
    }

    /** Biaya 1 permintaan rute Stadia (Standard Routing) */
    public const KREDIT_PER_RUTE = 20;

    /**
     * Perkiraan kredit Stadia yang sudah dipakai APLIKASI bulan ini untuk rute:
     * (berhasil + gagal) x 20. Ditolak 429 dianggap tidak memakai kredit.
     * Tile peta dan pemakaian di luar aplikasi TIDAK ikut terhitung, cek dashboard Stadia.
     */
    public static function kreditTerpakaiBulanIni(): int
    {
        $pemakaian = Redis::hgetall('stadia:pemakaian:'.self::bulanKuota());
        $jumlahPanggilan = (int) ($pemakaian['berhasil'] ?? 0) + (int) ($pemakaian['gagal'] ?? 0);

        return $jumlahPanggilan * self::KREDIT_PER_RUTE;
    }
}
