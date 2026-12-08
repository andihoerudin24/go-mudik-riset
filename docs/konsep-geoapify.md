# Konsep Riset Geoapify (Peta + Hitung Rute)

Riset pembanding untuk versi **MapTiler + HeiGIT** (lihat `konsep-rute-redis.md`).
Geoapify menyediakan **peta dan perhitungan rute dalam satu akun dan satu API key**.
Datanya sama-sama dari OpenStreetMap.

Kedua versi **terpisah penuh** dan bisa dibuka berdampingan. Versi HeiGIT tidak diubah.

---

## Alur singkat

```
Browser  →  /geoapify/rute-anda?from=jakarta&to=semarang   (peta dari tile Geoapify)
   │
   └─ fetch /api/geoapify/route?from=jakarta&to=semarang
          │
          ├─ ada di Redis?  → langsung kirim (±0,02 detik, tanpa kredit)
          └─ belum ada      → panggil Geoapify Routing API (1 kredit)
                              → simpan ke Redis (tanpa TTL) → kirim
```

## Versi HeiGIT vs versi Geoapify

| | MapTiler + HeiGIT | Geoapify |
|---|---|---|
| Halaman pilih kota | `/rute` | `/geoapify/rute` |
| Halaman hasil | `/rute-anda?from=..&to=..` | `/geoapify/rute-anda?from=..&to=..` |
| API rute | `/api/route` | `/api/geoapify/route` |
| Controller | `RouteController` | `GeoapifyController` |
| View | `resources/views/rute*.blade.php` | `resources/views/geoapify/*` |
| Key Redis | `rute:v1:{asal}:{tujuan}` | `geoapify:v1:{asal}:{tujuan}` |
| `.env` | `MAPTILER_KEY`, `HEIGIT_ORS_KEY` | `GEOAPIFY_KEY`, `GEOAPIFY_MAP_STYLE=osm-carto` |

Dipakai bersama: `config/kota.php` dan tampilan halaman (desain sama, supaya yang dibandingkan murni peta dan hasil hitungan).

---

## Skema Redis

| Bagian | Nilai |
|---|---|
| Database | `0` (default Redis Laravel, `REDIS_DB`), sama dengan versi HeiGIT |
| Tipe data | **String** (isinya JSON) |
| TTL | **Tidak ada**, permanen sampai dihapus / dihitung ulang |
| Format key | `geoapify:{versi}:{asal}:{tujuan}` |
| Contoh key | `geoapify:v1:jakarta:semarang` |
| Key di redis-cli | `laravel-database-geoapify:v1:jakarta:semarang` (awalan dari `REDIS_PREFIX` Laravel) |
| Jumlah | 90 kota × 89 tujuan = **8.010 key** |
| Ukuran | ±2–35 KB per key, total ±100–150 MB |

- `{asal}` dan `{tujuan}` = key kota di `config/kota.php` (huruf kecil, contoh `tangerang-selatan`).
- **Arah dibedakan**: `jakarta:semarang` dan `semarang:jakarta` adalah 2 key berbeda.
- Awalan `geoapify:` membuat data ini **terpisah** dari data HeiGIT (`rute:v1:...`).

Key pencatat pemakaian:

| Key | Tipe | Isi |
|---|---|---|
| `geoapify:pemakaian:2026-12-08` | Hash | Jumlah panggilan ke Geoapify hari itu (**tanggal UTC**, sama dengan dashboard Geoapify): `berhasil`, `gagal`, `ditolak_429`. Dipakai warmup untuk memperkirakan sisa kredit |

Isi satu rute **sama formatnya dengan versi HeiGIT**:

```json
{ "distance_km": 441.1, "duration_min": 292, "geometry": "encoded polyline..." }
```

Geoapify mengembalikan:
- jarak dalam **meter**, waktu dalam **detik**;
- garis rute dalam **GeoJSON** (`[lon, lat]`).

Sebelum disimpan, Laravel mengubahnya:
- km dibulatkan 1 angka desimal, waktu dalam menit;
- garis rute dikompres jadi *encoded polyline* (presisi 5). Hasilnya lebih kecil di Redis, dan browser memakai fungsi `decodePolyline()` yang sama dengan versi HeiGIT.

| Field | Tipe | Keterangan |
|---|---|---|
| `distance_km` | number | Jarak dalam km, 1 angka desimal |
| `duration_min` | integer | Waktu tempuh dalam menit (tanpa macet) |
| `geometry` | string | Garis rute, *encoded polyline* (presisi 5), di-decode di browser |

Nama dan koordinat kota **tidak** disimpan di Redis. `/api/geoapify/route` menambahkannya dari `config/kota.php`.

### Apa itu `v1`?

Sama seperti di versi HeiGIT: **versi skema** key, supaya data lama tidak tercampur kalau format atau cara hitung berubah.

Kapan naik ke `v2`:
- isi JSON berubah (misalnya tambah field);
- cara hitung berubah (misalnya `mode=drive` diganti `truck`, atau tambah opsi hindari tol);
- koordinat **banyak** kota diubah sekaligus. Kalau hanya 1–2 kota, cukup `--kota=... --ulang`.

Cara pindah versi:
1. Ganti `v1` → `v2` di `GeoapifyController::redisKey()`.
2. Jalankan `php artisan geoapify:warmup`. Semua key `v2` belum ada, jadi semua rute dihitung ulang (±3 hari).
3. Setelah lengkap, hapus key `v1` lama:
   ```bash
   export REDISCLI_AUTH='<password redis>'
   redis-cli --scan --pattern 'laravel-database-geoapify:v1:*' | xargs redis-cli del
   ```

---

## Kuota dan limit Geoapify (paket gratis)

| | HeiGIT | Geoapify |
|---|---|---|
| Kuota harian | 2.000 request | **3.000 kredit** |
| Biaya 1 rute (2 titik) | 1 request | **1 kredit** |
| Batas kecepatan | 40 per menit | **5 per detik** (±300 per menit) |
| Kuota dipakai bersama? | Khusus Directions | **Ya**, semua layanan Geoapify dalam satu akun |
| Kartu kredit | Tidak perlu | Tidak perlu |
| Komersial | — | Boleh, dengan atribusi "Powered by Geoapify" + © OpenStreetMap |
| Hasil boleh disimpan | Ya (data OSM) | Ya, atribusi OSM tetap ditampilkan |

### Geoapify TIDAK mengirim info sisa kuota

Sudah dicek: semua header dan body balasan Geoapify, untuk perhitungan rute maupun tile peta, **tidak berisi limit, sisa kuota, atau jam reset**.

| Info | HeiGIT | Geoapify |
|---|---|---|
| Batas harian | `X-Ratelimit-Limit` | ❌ |
| Sisa kuota | `X-Ratelimit-Remaining` | ❌ |
| Jam reset | `X-Ratelimit-Reset` | ❌ |

Akibatnya:
- **Sisa kredit hanya bisa dilihat di dashboard** (myprojects.geoapify.com).
- Aplikasi hanya bisa **menghitung pemakaiannya sendiri** (`geoapify:pemakaian:{tanggal}`). Sisa kredit = 3.000 − hitungan itu, tapi hanya **perkiraan**: tes manual dan tile peta tidak ikut tercatat.
- **Kuota harian habis dan "terlalu cepat" tidak bisa dibedakan** dari balasan API. Di HeiGIT, 429 dengan sisa kuota 0 dijadikan 503 ("kuota harian habis"). Di versi Geoapify sekarang, **semua 429 dianggap "terlalu cepat"**.

### Yang masih perlu dicek di dashboard

1. **Apakah tile peta memotong kredit, dan berapa.** Kalau iya, 3.000 kredit dibagi antara tampilan peta dan perhitungan rute. Cara cek: catat sisa kredit, buka beberapa kali halaman `/geoapify/rute-anda` untuk rute yang sudah ada di Redis (tidak ada hitungan rute baru), lalu lihat apakah kreditnya berkurang.
2. **Jam reset kuota harian.** HeiGIT sekitar 11.27 WIB. Dashboard Geoapify memakai tanggal UTC, jadi kemungkinan besar reset **00.00 UTC = 07.00 WIB** (belum dipastikan).
3. **Apa yang terjadi saat kredit habis:** kode error dan isi pesannya.

---

## Perhitungan jumlah rute

Kota di `config/kota.php`: **90 kota** (sama dengan versi HeiGIT).

Setiap kota bisa ke **89 kota lain**: semua kota kecuali dirinya sendiri.
Arah dihitung terpisah (Jakarta → Bogor ≠ Bogor → Jakarta), karena jalurnya bisa berbeda (tol satu arah, putar balik).

```
90 kota × 89 tujuan = 8.010 rute
```

Contoh dengan 3 kota (Jakarta, Bogor, Bandung): 3 × 2 = 6 rute.

| Asal | Tujuan |
|---|---|
| Jakarta | Bogor, Bandung |
| Bogor | Jakarta, Bandung |
| Bandung | Jakarta, Bogor |

Kalau menambah 1 kota baru, ada 89 rute dari kota itu dan 89 rute ke kota itu, jadi **178 rute baru**.

### Ukuran di Redis

Garis rute Geoapify lebih detail daripada HeiGIT, jadi datanya lebih besar:

| Contoh rute | HeiGIT | Geoapify |
|---|---|---|
| Jakarta → Depok | — | ±2 KB |
| Jakarta → Semarang | ±9,5 KB | ±15 KB |
| Bandung → Malang | — | ±34 KB |

Perkiraan untuk 8.010 rute: **±100–150 MB** (HeiGIT ±80 MB). Ini masih kecil untuk Redis.

---

## Rencana cache sebelum live (18 Desember 2026)

Sama seperti versi HeiGIT, semua rute sebaiknya sudah ada di Redis sebelum live. Dengan begitu:
- pengunjung pertama pun langsung dapat hasil dari Redis;
- kredit Geoapify tidak habis di hari-hari awal.

Caranya sama dengan versi HeiGIT: `php artisan geoapify:warmup` (penjelasan lengkap di bagian berikutnya).

### Kecepatan

Batas Geoapify **5 request per detik**, jauh lebih longgar dari HeiGIT (40 per menit).

| | HeiGIT | Geoapify |
|---|---|---|
| Jeda antar rute | 2 detik | 0,5 detik (masih jauh di bawah 5/detik) |
| Waktu 1 rute (jawaban + jeda) | ±2,5–3 detik | ±1,5–2 detik |
| Rute per menit | ±20–24 | ±30–40 |
| Lama 1 run harian | ±1,5 jam (1.800 rute) | ±1,2–1,5 jam (2.800 rute) |

Yang membatasi warmup Geoapify adalah **kuota harian**, bukan kecepatan.

### Kuota per hari

| Kredit disisakan untuk pengunjung | Rute per hari | Lama sampai 8.010 rute |
|---|---|---|
| 200 | ±2.800 | **±3 hari** |
| 1.000 | ±2.000 | ±4 hari |
| 1.500 | ±1.500 | ±6 hari |

Sebelum live belum ada pengunjung, jadi cukup disisakan sedikit (200).

### Pembagian hari

Kondisi 8 Des 2026: Redis berisi 4 rute Geoapify (hasil tes), jadi sisa ±8.006 rute.

| Tanggal | Rute dihitung | Total di Redis | Yang dikerjakan |
|---|---|---|---|
| Sel, 8 Des | — | ±10 | `geoapify:warmup` dibuat dan dites. Cek di dashboard: tile memotong kredit atau tidak |
| Rab, 9 Des | ±2.800 | ±2.800 | Jabodetabek → semua kota dulu (rute terpenting), lalu kota lain |
| Kam, 10 Des | ±2.800 | ±5.600 | Lanjut |
| Jum, 11 Des | ±2.400 | **8.010 ✅** | Sisa rute, lengkap |
| 12–17 Des | — | — | Cadangan: tes, perbaiki koordinat, bandingkan dengan HeiGIT |
| **Jum, 18 Des** | — | — | **Live** |

Catatan:
- **Jalankan warmup setelah jam reset kuota** (kemungkinan 07.00 WIB, HeiGIT ±11.27 WIB), misalnya mulai jam 08.00 WIB. Kalau warmup jalan sebelum reset, yang terpakai sisa kuota hari sebelumnya.
- **Kuota Geoapify dan HeiGIT terpisah**, jadi warmup keduanya bisa jalan di hari yang sama tanpa saling mengganggu.
- Rencana ini **mengandaikan tile peta tidak memotong kredit**. Kalau tile memotong kredit, saat tes membuka halaman peta kreditnya ikut berkurang, dan jumlah rute per hari jadi lebih sedikit.

### Setelah live: perhatikan tile peta

Di versi HeiGIT, peta berasal dari **MapTiler** (kuota terpisah). Begitu semua rute ada di Redis, HeiGIT praktis tidak dipakai lagi.

Di versi Geoapify, **peta dan rute memakai kuota yang sama**. Kalau tile memotong kredit, setiap pengunjung yang membuka peta tetap memakai kredit, **walaupun semua rute sudah di Redis**. Saat trafik mudik tinggi, 3.000 kredit per hari bisa habis hanya karena tampilan peta. Ini yang paling penting dipastikan di dashboard sebelum memilih Geoapify untuk production.

---

## Warmup: `php artisan geoapify:warmup`

File: `app/Console/Commands/GeoapifyWarmup.php`. Cara kerjanya sama dengan `rute:warmup` (HeiGIT):
- urutan kota: Jabodetabek dulu, baru kota lainnya;
- rute yang sudah ada di Redis dilewati, jadi otomatis melanjutkan;
- aman dihentikan dengan `Ctrl + C`, karena setiap rute langsung disimpan.

| Perintah | Fungsi |
|---|---|
| `php artisan geoapify:warmup` | Semua rute yang belum ada di Redis |
| `php artisan geoapify:warmup --kota=pangandaran` | Hanya rute dari/ke kota baru (178 rute) |
| `php artisan geoapify:warmup --kota=bogor --ulang` | Koordinat Bogor diubah, jadi hitung ulang |
| `php artisan geoapify:warmup --ulang` | Hitung ulang semua rute |
| `--sisakan=500` | Berhenti kalau perkiraan sisa kredit tinggal 500. Default `GEOAPIFY_WARMUP_SISAKAN` (200) |
| `--jeda=0.5` | Jeda antar rute dalam detik. Default 0,5 (batas Geoapify 5/detik) |

### Pengaturan "sisakan" di `.env`

```
GEOAPIFY_KREDIT_HARIAN=3000     # jatah kredit paket (gratis 3.000)
GEOAPIFY_WARMUP_SISAKAN=200     # warmup berhenti kalau perkiraan sisa kredit tinggal segini
```

Terpisah dari HeiGIT (`RUTE_WARMUP_SISAKAN`), jadi mengubah yang satu tidak memengaruhi yang lain.
Dibaca lewat `config/services.php` → `services.geoapify.warmup_sisakan` dan `services.geoapify.kredit_harian`.

| `GEOAPIFY_WARMUP_SISAKAN` | Warmup boleh pakai per hari | Lama sampai 8.010 rute | Cocok untuk |
|---|---|---|---|
| 200 | ±2.800 | ±3 hari | Sebelum live (belum ada pengunjung) |
| 1.000 | ±2.000 | ±4 hari | Sudah ada pengunjung |
| 1.500 | ±1.500 | ±6 hari | Trafik tinggi, kredit lebih banyak untuk pengunjung |

Cara mengubah:
- **Permanen:** ganti angka di `.env`, lalu `php artisan config:clear`.
- **Sekali jalan:** `php artisan geoapify:warmup --sisakan=500` (`.env` tidak berubah).
- Kalau naik paket berbayar, ubah juga `GEOAPIFY_KREDIT_HARIAN` (misalnya 10000).

### Bedanya dengan warmup HeiGIT

| | `rute:warmup` (HeiGIT) | `geoapify:warmup` |
|---|---|---|
| Tahu sisa kuota dari | Header HeiGIT (angka pasti) | **Hitungan aplikasi sendiri** (perkiraan) |
| Berhenti kalau | Sisa kuota ≤ sisakan | Kredit dipakai hari ini ≥ 3.000 − sisakan |
| Jeda default | 2 detik | 0,5 detik |
| Kalau ditolak 429 | Tunggu 60 detik, coba lagi (maks 3×) | Tunggu 5 detik, coba lagi (maks 3×) |
| Masih 429 setelah 3× | Rute dilewati, lanjut rute berikutnya | **Berhenti**: dianggap kredit harian habis |
| Kalau 503 (kuota habis) | Berhenti | — (Geoapify tidak bisa dibedakan, lihat atas) |
| Timeout (>15 detik) | — | Dicatat gagal, lanjut rute berikutnya |

**Cara menghitung kredit sendiri:** setiap panggilan Geoapify dari aplikasi (halaman dan warmup) dicatat di `geoapify:pemakaian:{tanggal UTC}`. Kredit terpakai = `berhasil` + `gagal`. `ditolak_429` dianggap tidak memakai kredit.

Hitungan ini **hanya perkiraan**. Yang tidak ikut terhitung:
- tes manual di luar aplikasi;
- tile peta, kalau ternyata memotong kredit.

Kalau hitungan aplikasi lebih kecil dari angka sebenarnya, warmup bisa berjalan sampai kredit benar-benar habis. Saat itu Geoapify membalas 429 terus, dan warmup berhenti sendiri setelah 3 kali coba. Jadi tetap aman, hanya saja pengunjung hari itu tidak kebagian kredit. Kalau sudah ada pemakaian di luar aplikasi, naikkan `--sisakan`.

### Kalau ada update data

| Kasus | Perintah |
|---|---|
| Tambah kota baru di `config/kota.php` | `php artisan geoapify:warmup --kota=pangandaran` |
| Koordinat kota diubah | `php artisan geoapify:warmup --kota=bogor --ulang` |
| Hitung ulang semua rute | `php artisan geoapify:warmup --ulang` (butuh ±3 hari kredit) |
| Hapus satu rute (redis-cli) | `DEL laravel-database-geoapify:v1:jakarta:semarang` |
| Format data / cara hitung berubah | Ganti `v1` → `v2` di `GeoapifyController::redisKey()`, lalu jalankan warmup |

- `--kota` hanya memproses rute yang **asal atau tujuannya** kota tersebut (89 + 89 = 178 rute per kota).
- `--kota` boleh lebih dari satu: `--kota=pangandaran --kota=cikarang`.

---

### Kalau langsung live tanpa warmup

Aplikasi tetap jalan. Redis terisi sendiri dari pengunjung (`GeoapifyController::ambilRute()`).

| Risiko | Dampak ke pengunjung |
|---|---|
| Lebih dari 5 rute **baru** dicari dalam 1 detik | *"Sedang banyak permintaan. Coba lagi dalam 1 menit."* (lebih jarang terjadi dibanding HeiGIT) |
| Kredit harian 3.000 habis | Rute baru gagal. Karena Geoapify tidak mengirim info sisa kuota, pesannya sama dengan "terlalu cepat" (lihat bagian kuota). Rute yang sudah ada di Redis tetap normal |
| Pengunjung pertama per rute | Menunggu ±1 detik, bukan ±0,02 detik |

Error dari Geoapify **tidak disimpan** ke Redis, jadi pengunjung berikutnya otomatis mencoba lagi.

---

## Hasil perbandingan (8 Des 2026)

| Rute | HeiGIT | Geoapify | Selisih |
|---|---|---|---|
| Jakarta → Semarang | 445,1 km / 307 mnt | 441,1 km / 292 mnt | −4 km, −15 mnt |
| Bandung → Malang | 750,7 km / 530 mnt | 714,8 km / 522 mnt | **−36 km**, −8 mnt |
| Jakarta → Depok | 36,1 km / 36 mnt | 30,6 km / 39 mnt | −5,5 km, +3 mnt |

Catatan:
- **Hasil berbeda** karena mesin perhitungannya berbeda, walaupun datanya sama-sama OSM. Selisih besar seperti Bandung → Malang kemungkinan karena jalurnya berbeda. Cek di peta kedua versi.
- **Garis rute Geoapify lebih detail:** Jakarta → Semarang 4.454 titik (HeiGIT 2.666). Data per rute lebih besar, ±15 KB vs ±9,5 KB.
- **Kecepatan:** panggilan pertama ke Geoapify ±0,8–1,5 detik. Dari Redis ±0,02 detik.
- **Jangan campur sumber.** Data HeiGIT dan Geoapify disimpan di key yang berbeda, supaya hasilnya tidak tercampur.

---

## Kelebihan dan kekurangan

| | HeiGIT (+ MapTiler) | Geoapify |
|---|---|---|
| Akun / key | 2 (MapTiler + HeiGIT) | **1** |
| Kuota harian rute | 2.000 | **3.000** (kalau tile tidak memotong kredit) |
| Batas kecepatan | 40 per menit | **5 per detik** |
| Pantau sisa kuota dari aplikasi | **Bisa** (header) | Tidak bisa, lihat dashboard |
| Bedakan "kuota habis" vs "terlalu cepat" | **Bisa** | Tidak bisa dari balasan |
| Perkiraan warmup 8.010 rute | ±5 hari (1.800/hari) | ±3 hari (2.800/hari), kalau tile tidak memotong kredit |

---

## Status riset

| Bagian | Status |
|---|---|
| Halaman pilih kota dan hasil (peta Geoapify) | ✅ |
| API rute + cache Redis tanpa TTL | ✅ |
| Catat pemakaian harian | ✅ |
| Cek tile memotong kredit | ⏳ cek di dashboard |
| Jam reset | ⏳ kemungkinan 07.00 WIB (dashboard memakai UTC) |
| Pembeda pesan "kuota harian habis" (503) | ❌ belum |
| `geoapify:warmup` | ✅ |
| `geoapify:status` | ❌ belum |

## Perintah ringkas

```bash
# Tes API
curl "http://localhost:8000/api/geoapify/route?from=jakarta&to=semarang"

# Setelah mengubah .env
php artisan config:clear

# Warmup (lanjut otomatis dari yang belum ada)
php artisan geoapify:warmup
php artisan geoapify:warmup --sisakan=500           # ganti batas sisa kredit sekali jalan
php artisan geoapify:warmup --kota=pangandaran      # kota baru

# Lihat rute Geoapify di Redis
redis-cli --scan --pattern 'laravel-database-geoapify:v1:*'

# Pemakaian hari ini (dicatat aplikasi)
redis-cli hgetall laravel-database-geoapify:pemakaian:2026-12-08   # tanggal UTC

# Hapus semua rute Geoapify (misalnya pindah ke v2)
redis-cli --scan --pattern 'laravel-database-geoapify:v1:*' | xargs redis-cli del
```

Redis memakai password: jalankan dulu `export REDISCLI_AUTH=...` (password dari `redis.conf`).
