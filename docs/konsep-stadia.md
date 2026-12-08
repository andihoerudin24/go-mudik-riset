# Konsep Riset Stadia Maps (Peta + Hitung Rute Valhalla)

Riset pembanding untuk versi **MapTiler + HeiGIT** (`konsep-rute-redis.md`) dan **Geoapify** (`konsep-geoapify.md`).
Stadia Maps menyediakan **peta dan perhitungan rute dalam satu akun dan satu API key**.
Mesin rutenya **Valhalla**, sama dengan contoh dari designer (Leaflet + OSM + Valhalla).

Ketiga versi **terpisah penuh**. Versi HeiGIT dan Geoapify tidak diubah.

> ⚠️ **Perbedaan terbesar dengan HeiGIT dan Geoapify:**
> syarat layanan Stadia **melarang cache hasil rute di server** (kutipan lengkap di bagian "Aturan cache Stadia").
> Cache Redis dan warmup **sudah dibuat secara teknis**, tapi **dimatikan** (`STADIA_CACHE=false`).
> Nyalakan **hanya setelah ada izin tertulis dari Stadia** (misalnya perjanjian enterprise).

---

## Alur singkat

**Cache MATI** (default, sesuai syarat layanan Stadia):

```
Browser  →  /stadia/rute-anda?from=jakarta&to=semarang   (peta dari tile Stadia, 1 tile = 1 kredit)
   │
   └─ fetch /api/stadia/route?from=jakarta&to=semarang
          └─ SELALU panggil Stadia Routing API (20 kredit) → kirim ke browser, tidak disimpan
```

**Cache NYALA** (`STADIA_CACHE=true`, setelah ada izin), sama dengan HeiGIT dan Geoapify:

```
   └─ fetch /api/stadia/route?from=jakarta&to=semarang
          ├─ ada di Redis?  → langsung kirim (tanpa kredit)
          └─ belum ada      → panggil Stadia (20 kredit) → simpan ke Redis (tanpa TTL) → kirim
```

## Versi HeiGIT vs Geoapify vs Stadia

| | HeiGIT | Geoapify | Stadia Maps |
|---|---|---|---|
| Halaman pilih kota | `/rute` | `/geoapify/rute` | `/stadia/rute` |
| Halaman hasil | `/rute-anda` | `/geoapify/rute-anda` | `/stadia/rute-anda` |
| API rute | `/api/route` | `/api/geoapify/route` | `/api/stadia/route` |
| Controller | `RouteController` | `GeoapifyController` | `StadiaController` |
| View | `resources/views/rute*.blade.php` | `resources/views/geoapify/*` | `resources/views/stadia/*` |
| Cache rute di Redis | ✅ `rute:v1:…` | ✅ `geoapify:v1:…` | ⏸️ `stadia:v1:…` **siap, default mati** |
| Warmup | ✅ `rute:warmup` | ✅ `geoapify:warmup` | ⏸️ `stadia:warmup` **siap, hanya jalan kalau cache nyala** |

Dipakai bersama: `config/kota.php` dan tampilan halaman (desain sama).

### Pengaturan di `.env`

```
STADIA_KEY=...                  # API key Stadia
STADIA_MAP_STYLE=osm_bright     # gaya peta
STADIA_KREDIT_BULANAN=200000    # jatah kredit per bulan (gratis 200.000)
# Cache rute Stadia: JANGAN true sebelum ada izin tertulis Stadia
STADIA_CACHE=false
STADIA_WARMUP_SISAKAN=30000     # warmup berhenti kalau perkiraan sisa kredit bulan ini tinggal segini
```

Setelah mengubah `.env`: `php artisan config:clear`.

---

## Aturan cache Stadia (untuk dibaca tim)

### Sumber

| Dokumen | URL |
|---|---|
| Terms of Service, bagian **8. Conduct and Acceptable Use** | https://stadiamaps.com/terms-of-service/ |
| Service Limits (akibat kalau dilanggar) | https://docs.stadiamaps.com/limits |
| Pricing (biaya kredit) | https://stadiamaps.com/pricing/ |

Dicek 8 Desember 2026. Syarat layanan bisa berubah; untuk mencari kalimatnya di halaman, cari kata **"server-side caching"**.

### Kalimat aslinya

Daftar larangan di bagian 8 diawali dengan:

> *"Furthermore, you herein agree not to make use of Stadia Maps' Services in any of the following ways:"*
>
> (Anda setuju untuk tidak menggunakan layanan Stadia Maps dengan cara-cara berikut:)

**1. Larangan cache di server**, yang paling penting:

> *"proxying or caching access to our Services in any way, except for the above exception of limited downloads for offline use in a mobile application, use of the cacheable static maps endpoint as defined in the section Cacheable Static Maps, or standard client-side caching (**server-side caching is prohibited**) for performance reasons provided that the cache is local to the client device and the data is not retained for longer than the HTTP caching headers, or 7 days in the case that a header is not returned;"*

Artinya: dilarang mem-proxy atau meng-cache akses ke layanan Stadia dengan cara apa pun, kecuali:
- unduhan terbatas untuk pemakaian offline di aplikasi mobile;
- endpoint *cacheable static maps*;
- cache biasa di **perangkat pengguna** (browser), tidak lebih lama dari header cache HTTP, atau 7 hari kalau tidak ada header.

**Cache di sisi server dilarang.** Redis di server kita termasuk ini.

**2. Larangan database turunan**, berkaitan dengan warmup:

> *"creating derivative databases by systematically extracting, reutilizing, or compiling substantial portions of data from our Services;"*

Artinya: dilarang membuat database turunan dengan mengambil atau mengumpulkan sebagian besar data Stadia secara sistematis. Warmup 8.010 rute termasuk ini.

**3. Larangan unduhan massal:**

> *"bulk downloading of data, except for the purpose of caching small amounts of data for offline use in a mobile application, not to exceed 100MB cached at a time per device;"*

### Paket berbayar juga tidak otomatis boleh

Larangan di atas berlaku untuk **semua paket**. Pengecualian yang terkait paket hanya untuk layanan lain:

| Layanan | Boleh disimpan? | Syarat |
|---|---|---|
| Static maps | ✅ | Paket berbayar aktif |
| Hasil geocoding | ✅ permanen | Paket Standard, Professional, atau Enterprise aktif |
| **Hasil rute** | ❌ | Tidak ada pengecualian, hanya lewat **perjanjian enterprise** |

Dari halaman Service Limits: cache dan unduhan massal dilarang kecuali diizinkan perjanjian enterprise. Kalau dilanggar, permintaan diperlambat lalu dibatasi.

### Paket gratis hanya non-komersial

Dari Terms of Service bagian 13: paket gratis hanya untuk pemakaian **non-komersial atau evaluasi**, misalnya *proof of concept*. Bagian 1 menyebut pemakaian oleh **organisasi yang mencari keuntungan** termasuk komersial, walaupun tidak menghasilkan pendapatan. Pengecualian: pengembangan, pengujian, dan demo. Riset di localhost boleh; production portal berita wajib paket berbayar.

### Catatan soal "proxying"

Kalimat pertama juga menyebut **"proxying"**. Versi riset memanggil Stadia **dari server** (Laravel), lalu meneruskan hasilnya ke browser. Untuk production perlu dikonfirmasi ke Stadia apakah pola ini boleh, atau rute harus dipanggil langsung dari browser.

### Yang perlu ditanyakan ke Stadia

- Aplikasi mudik di portal berita (komersial), 90 kota di Jawa, **8.010 rute tetap**.
- Hasil rute (jarak, waktu, garis rute) ingin **disimpan di server (Redis)** dan dipakai ulang untuk semua pengunjung.
- Rute dihitung ulang hanya kalau ada perubahan data (kota baru, koordinat berubah).
- Apakah Laravel boleh memanggil Stadia dari server (proxy).
- Perkiraan trafik saat musim mudik, dan paket/harga yang sesuai.

---

## Skema Redis

| Bagian | Nilai |
|---|---|
| Database | `0` (default Redis Laravel), sama dengan HeiGIT dan Geoapify |
| Tipe data | **String** (isinya JSON) |
| TTL | **Tidak ada**, permanen sampai dihapus / dihitung ulang |
| Format key | `stadia:{versi}:{asal}:{tujuan}` |
| Contoh key | `stadia:v1:jakarta:semarang` |
| Key di redis-cli | `laravel-database-stadia:v1:jakarta:semarang` |
| Jumlah | 90 kota × 89 tujuan = **8.010 key** |
| Dipakai kalau | **Hanya** `STADIA_CACHE=true`. Kalau mati, tidak ada key rute yang dibuat |

Key pencatat pemakaian (**selalu aktif**, hanya hitungan, bukan data rute):

| Key | Tipe | Isi |
|---|---|---|
| `stadia:pemakaian:2026-12` | Hash | Jumlah panggilan ke Stadia **bulan itu** (UTC, sama dengan periode Stadia): `berhasil`, `gagal`, `ditolak_429`. Dipakai warmup untuk memperkirakan sisa kredit |

Isi satu rute **sama formatnya** dengan HeiGIT dan Geoapify:

```json
{ "distance_km": 444.2, "duration_min": 278, "geometry": "encoded polyline..." }
```

| Field | Tipe | Keterangan |
|---|---|---|
| `distance_km` | number | Jarak dalam km, 1 angka desimal |
| `duration_min` | integer | Waktu tempuh dalam menit (tanpa macet) |
| `geometry` | string | Garis rute, *encoded polyline* presisi 5 |

Stadia (Valhalla) mengembalikan:
- jarak dalam **km**, waktu dalam **detik**;
- garis rute per bagian (*leg*) dalam *encoded polyline* **presisi 6** (HeiGIT dan Google presisi 5).

Laravel men-decode presisi 6, lalu meng-encode ulang ke **presisi 5**, sehingga browser memakai `decodePolyline()` yang sama. Kalau tidak diubah, garis rute muncul di tempat yang salah.

### Apa itu `v1`?

Sama seperti HeiGIT dan Geoapify: **versi skema** key. Naikkan ke `v2` kalau format isi atau cara hitung berubah (misalnya `costing` diganti dari `auto` ke `truck`). Caranya: ganti `v1` → `v2` di `StadiaController::redisKey()`, jalankan warmup, lalu hapus key `v1`.

---

## Kuota dan limit Stadia

| | HeiGIT | Geoapify | Stadia Maps |
|---|---|---|---|
| Jatah gratis | 2.000 rute **per hari** | 3.000 kredit **per hari** | **200.000 kredit per bulan** |
| Biaya 1 rute | 1 | 1 kredit | **20 kredit** |
| Biaya 1 tile peta | — (MapTiler) | Belum diketahui | **1 kredit** |
| Setara rute per periode (tanpa tile) | 2.000/hari | 3.000/hari | **10.000/bulan** |
| Batas kecepatan | 40/menit | 5/detik | Tidak ada batas tetap (bisa dibatasi kalau dianggap berlebihan) |
| Saat jatah habis | 429 | 429 | **429 sampai bulan berikutnya** (tidak ditagih otomatis) |
| Reset | ±11.27 WIB setiap hari | Kemungkinan 07.00 WIB setiap hari | **Awal bulan** (bulan kalender) |
| Komersial di paket gratis | — | Boleh | ❌ **Tidak boleh** |
| Paket berbayar | — | Mulai ±$59/bulan | $20 (1 juta kredit), $80 (7,5 juta), $250 (25 juta) per bulan |

### Stadia TIDAK mengirim info sisa kuota

Sudah dicek: header balasan rute dan tile **tidak berisi limit, sisa kredit, atau jam reset**. Sisa kredit hanya bisa dilihat di dashboard Stadia (client.stadiamaps.com).

Karena Stadia tidak punya batas per detik yang tetap, **429 hampir pasti berarti kredit bulan ini habis**. Laravel mengubahnya jadi **503**, dan pengunjung melihat *"Layanan rute sedang penuh. Silakan coba lagi nanti."*

Pesan error lain:

| Kondisi | Status | Pesan |
|---|---|---|
| Rute tidak bisa dibuat (Valhalla 400) | 404 | Rute tidak ditemukan |
| Kredit habis (Stadia 429) | 503 | Kredit Stadia Maps bulan ini habis atau sedang dibatasi |
| Stadia tidak menjawab dalam 15 detik | 504 | Stadia Maps tidak merespons, coba lagi |
| Error lain | 502 | Gagal mengambil rute dari Stadia Maps |

---

## Perhitungan jumlah rute dan biaya

Kota di `config/kota.php`: **90 kota × 89 tujuan = 8.010 rute**.

### Biaya 1 kali membuka halaman hasil

| Bagian | Cache mati | Cache nyala (rute sudah di Redis) |
|---|---|---|
| Rute | 20 | 0 |
| Tile peta (±15–30 saat halaman dibuka) | ±15–30 | ±15–30 |
| **Total** | **±35–50 kredit** | **±15–30 kredit** |

### Perkiraan kunjungan per bulan

| Paket | Kredit/bulan | Cache mati | Cache nyala |
|---|---|---|---|
| Gratis (non-komersial) | 200.000 | ±4.000–5.700 | ±1.300–2.600 (sisa kredit setelah warmup 160.200) |
| Starter $20 | 1.000.000 | ±20.000–28.000 | ±28.000–56.000 (setelah warmup) |
| Standard $80 | 7.500.000 | ±150.000–210.000 | ±245.000–490.000 |
| Professional $250 | 25.000.000 | ±500.000–700.000 | ±830.000–1.660.000 |

Dengan cache, biaya rute hanya dibayar **sekali** (warmup), lalu yang tersisa hanya biaya tile peta.

---

## Warmup: `php artisan stadia:warmup`

File: `app/Console/Commands/StadiaWarmup.php`. Cara kerjanya sama dengan `rute:warmup` dan `geoapify:warmup`:
- **Menolak jalan kalau `STADIA_CACHE=false`**, dengan pesan yang menyebut alasannya;
- urutan kota: Jabodetabek dulu;
- rute yang sudah ada di Redis dilewati, jadi otomatis melanjutkan;
- aman dihentikan dengan `Ctrl + C`.

| Perintah | Fungsi |
|---|---|
| `php artisan stadia:warmup` | Semua rute yang belum ada di Redis |
| `php artisan stadia:warmup --kota=pangandaran` | Hanya rute dari/ke kota baru (178 rute = 3.560 kredit) |
| `php artisan stadia:warmup --kota=bogor --ulang` | Koordinat Bogor diubah, jadi hitung ulang |
| `php artisan stadia:warmup --ulang` | Hitung ulang semua rute (160.200 kredit) |
| `--sisakan=50000` | Berhenti kalau perkiraan sisa kredit bulan ini tinggal 50.000. Default `STADIA_WARMUP_SISAKAN` (30.000) |
| `--jeda=0.5` | Jeda antar rute dalam detik. Default 0,5 |

### Pengaturan "sisakan"

Kredit Stadia **per bulan** dan dipakai bersama tile peta, jadi yang disisakan harus cukup untuk **tile pengunjung sampai akhir bulan**.

| Paket | `STADIA_WARMUP_SISAKAN` | Warmup boleh pakai | Cukup untuk 8.010 rute (160.200)? |
|---|---|---|---|
| Gratis 200.000 | 30.000 (default) | 170.000 | ✅ sekali jalan, sisa ±30.000 untuk tile |
| Starter 1.000.000 | 200.000 | 800.000 | ✅ |

Kalau naik paket, ubah juga `STADIA_KREDIT_BULANAN`.

### Bedanya dengan warmup HeiGIT dan Geoapify

| | HeiGIT | Geoapify | Stadia |
|---|---|---|---|
| Syarat jalan | — | — | **`STADIA_CACHE=true`** |
| Kuota | Harian | Harian | **Bulanan** |
| Lama sampai 8.010 rute | ±5 hari | ±3 hari | **±1 hari** (±2,5–3 jam sekali jalan) |
| Tahu sisa kuota dari | Header HeiGIT | Hitungan aplikasi | Hitungan aplikasi (`berhasil + gagal` × 20) |
| Kalau ditolak 429 | Tunggu 60 detik, coba lagi | Tunggu 5 detik, coba lagi | **Langsung berhenti** (429 = kredit habis) |

Hitungan kredit aplikasi **hanya untuk rute**. Tile peta dan pemakaian di luar aplikasi tidak terhitung, jadi cocokkan dengan dashboard Stadia.

### Kalau ada update data

| Kasus | Perintah |
|---|---|
| Tambah kota baru di `config/kota.php` | `php artisan stadia:warmup --kota=pangandaran` |
| Koordinat kota diubah | `php artisan stadia:warmup --kota=bogor --ulang` |
| Hapus satu rute (redis-cli) | `DEL laravel-database-stadia:v1:jakarta:semarang` |
| Format data / cara hitung berubah | Ganti `v1` → `v2` di `StadiaController::redisKey()`, lalu jalankan warmup |

---

## Rencana sebelum live (18 Desember 2026)

**Kalau izin cache belum ada** (`STADIA_CACHE=false`):
1. Pilih **paket berbayar** dari perkiraan kunjungan saat musim mudik (tabel "cache mati").
2. Putuskan **additional usage**: kalau aktif, request tetap jalan saat kredit habis dan dikenai biaya tambahan. Kalau tidak, pengunjung melihat "layanan penuh" sampai bulan berikutnya.
3. Daftarkan **domain production** di dashboard Stadia (lihat "Keamanan key").

**Kalau izin cache sudah ada**:
1. Isi `STADIA_CACHE=true`, lalu `php artisan config:clear`.
2. Jalankan `php artisan stadia:warmup`. Semua rute selesai dalam satu kali jalan (±2,5–3 jam), asal kreditnya cukup.
3. Cek di dashboard bahwa sisa kredit cukup untuk tile sampai akhir bulan.

### Alternatif kalau izin tidak didapat

| Pilihan | Keterangan |
|---|---|
| Self-host Valhalla | Open source, data OSM. Tidak terikat syarat Stadia, jadi Redis + warmup boleh. Butuh server sendiri |
| Rute dari HeiGIT/Geoapify, peta dari Stadia | Rute di-cache, Stadia hanya untuk tile peta |

---

## Hasil perbandingan (8 Des 2026)

| Rute | HeiGIT | Geoapify | Stadia (Valhalla) |
|---|---|---|---|
| Jakarta → Semarang | 445,1 km / 307 mnt | 441,1 km / 292 mnt | 444,2 km / **278 mnt** |
| Bandung → Malang | 750,7 km / 530 mnt | 714,8 km / 522 mnt | 744,8 km / **484 mnt** |
| Jakarta → Depok | 36,1 km / 36 mnt | 30,6 km / 39 mnt | 30,8 km / **31 mnt** |

Catatan:
- **Jarak Stadia dekat dengan HeiGIT** untuk rute jauh, dan dekat dengan Geoapify untuk Jakarta → Depok.
- **Waktu tempuh Stadia paling singkat** di ketiga rute. Semua provider menghitung tanpa macet.
- **Kecepatan:** ±0,4–0,9 detik per permintaan ke Stadia.
- **Ukuran balasan:** Jakarta → Semarang ±15 KB, Bandung → Malang ±28 KB, Jakarta → Depok ±2,4 KB.

---

## Keamanan key

- Key Stadia ada di URL tile (`?api_key=...`), jadi **terlihat di browser** (view source), sama seperti MapTiler dan Geoapify.
- Untuk production, Stadia menyarankan **otentikasi domain**: daftarkan domain website di dashboard, lalu tile bisa dipanggil tanpa key. Key hanya dipakai di server (untuk rute).

---

## Kelebihan dan kekurangan

| | HeiGIT (+ MapTiler) | Geoapify | Stadia Maps |
|---|---|---|---|
| Akun / key | 2 | 1 | 1 |
| Mesin rute sama dengan contoh designer | Tidak | Tidak | **Ya (Valhalla)** |
| Cache rute di server | ✅ | ✅ | ⏸️ siap, butuh izin enterprise |
| Biaya per kunjungan | 0 setelah warmup | 0 setelah warmup (kecuali tile) | ±35–50 kredit (cache mati), ±15–30 (cache nyala) |
| Pantau sisa kuota dari aplikasi | ✅ header | ❌ | ❌ |
| Bedakan "kuota habis" vs "terlalu cepat" | ✅ | ❌ | ✅ (429 = kredit habis) |
| Komersial gratis | — | ✅ | ❌ (mulai $20/bulan) |

**Ringkasnya:** Stadia cocok kalau mau mesin rute yang sama dengan contoh designer dan siap membayar. Konsep "hitung sekali, simpan selamanya" baru bisa dipakai setelah ada izin dari Stadia.

---

## Status riset

| Bagian | Status |
|---|---|
| Halaman pilih kota dan hasil (peta Stadia `osm_bright`) | ✅ |
| API rute (presisi 6 → 5) | ✅ |
| Pesan jelas: 404, 503 kredit habis, 504 timeout | ✅ |
| Catat pemakaian bulanan | ✅ |
| Cache rute di Redis | ✅ siap, **default mati** (`STADIA_CACHE=false`) |
| `stadia:warmup` | ✅ siap, **hanya jalan kalau cache nyala** |
| Izin cache dari Stadia | ⏳ akan ditanyakan lewat email |

Tes cache dan warmup memakai **respons Stadia simulasi** (bukan data asli), lalu dibersihkan. Jadi belum ada data rute Stadia asli yang pernah disimpan di Redis.

## Perintah ringkas

```bash
# Tes API (cache mati: setiap panggilan = 20 kredit)
curl "http://localhost:8000/api/stadia/route?from=jakarta&to=semarang"

# Setelah mengubah .env
php artisan config:clear

# Warmup (hanya jalan kalau STADIA_CACHE=true)
php artisan stadia:warmup
php artisan stadia:warmup --sisakan=50000
php artisan stadia:warmup --kota=pangandaran

# Pemakaian bulan ini (dicatat aplikasi, bulan UTC)
redis-cli hgetall laravel-database-stadia:pemakaian:2026-12

# Lihat / hapus semua rute Stadia di Redis
redis-cli --scan --pattern 'laravel-database-stadia:v1:*'
redis-cli --scan --pattern 'laravel-database-stadia:v1:*' | xargs redis-cli del
```

Redis memakai password: jalankan dulu `export REDISCLI_AUTH=...` (password dari `redis.conf`).
