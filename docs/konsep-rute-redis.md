# Konsep Cache Rute (Redis) & Kuota HeiGIT

## Alur singkat

```
Browser → /api/route?from=jakarta&to=semarang
              │
              ▼
      Ada di Redis? ── ya ──► kirim langsung (±0,01 detik, tanpa HeiGIT)
              │
            tidak
              ▼
      Hitung di HeiGIT → simpan ke Redis → kirim (±1 detik)
```

- Kode: `RouteController::ambilRute()` dan `app/Console/Commands/RuteWarmup.php`.

## Skema Redis

| Bagian      | Nilai                                                        |
|-------------|--------------------------------------------------------------|
| Database    | `0` (default Redis Laravel, `REDIS_DB`)                      |
| Tipe data   | **String** (isinya JSON)                                     |
| TTL         | **Tidak ada**, permanen sampai dihapus / dihitung ulang      |
| Format key  | `rute:{versi}:{asal}:{tujuan}`                               |
| Contoh key  | `rute:v1:jakarta:semarang`                                   |
| Key di redis-cli | `laravel-database-rute:v1:jakarta:semarang` (awalan dari `REDIS_PREFIX` Laravel) |
| Jumlah      | 90 kota × 89 tujuan = **8.010 key**                          |
| Ukuran      | ±10 KB per key, total ±80 MB                                 |

- `{asal}` dan `{tujuan}` = key kota di `config/kota.php` (huruf kecil, contoh `tangerang-selatan`).
- **Arah dibedakan**: `jakarta:semarang` dan `semarang:jakarta` adalah 2 key berbeda
  (rute pulang bisa beda karena jalan satu arah & pintu tol).

Isi value (JSON):

```json
{
  "distance_km": 445.1,
  "duration_min": 307,
  "geometry": "bcud@qf`kSbBA?c@oBHoCTI?i@Uo@Y..."
}
```

| Field          | Tipe    | Keterangan                                                      |
|----------------|---------|-----------------------------------------------------------------|
| `distance_km`  | number  | Jarak dalam km, 1 angka desimal                                 |
| `duration_min` | integer | Waktu tempuh dalam menit (tanpa macet)                          |
| `geometry`     | string  | Garis rute dalam bentuk *encoded polyline* (presisi 5), di-decode di browser |

Nama & koordinat kota **tidak** disimpan di Redis. `/api/route` menambahkannya dari `config/kota.php`.

### Apa itu `v1`?

`v1` adalah **versi skema** key. Gunanya supaya kalau format data berubah, data lama tidak
tercampur dengan data baru dan tidak perlu dihapus satu per satu.

Kapan naik ke `v2`:

- Isi JSON berubah, misalnya tambah field `toll_cost` atau ganti format `geometry`.
- Cara hitung berubah, misalnya ganti profil HeiGIT (mobil → truk) atau ganti layanan routing.
- Koordinat **banyak** kota diubah sekaligus. Kalau hanya 1–2 kota, cukup `--kota=... --ulang`.

Cara pindah versi:

1. Ganti `v1` → `v2` di `RouteController::redisKey()`.
2. Jalankan `php artisan rute:warmup`. Semua key `v2` belum ada, jadi semua rute dihitung ulang
   (butuh beberapa hari karena kuota HeiGIT 2.000/hari).
   Selama warmup berjalan, pengunjung yang mencari rute yang belum ada di `v2` tetap dapat hasil
   (dihitung langsung di HeiGIT lalu disimpan).
3. Setelah `v2` lengkap, hapus key `v1` lama supaya Redis tidak penuh:

   ```bash
   export REDISCLI_AUTH='<password redis>'
   redis-cli --scan --pattern 'laravel-database-rute:v1:*' | xargs redis-cli del
   ```

Karena naik versi berarti menghitung ulang semua 8.010 rute, naikkan versi **hanya kalau format
atau cara hitung berubah**, bukan untuk update kecil.

## Kuota HeiGIT (paket gratis)

| Endpoint      | Kuota harian | Kuota per menit |
|---------------|--------------|-----------------|
| Directions V2 | 2.000        | 40              |

- Kedua batas berlaku **bersamaan** dan dipakai bersama oleh **website + warmup** (API key yang sama).
- Sisa kuota harian dibaca dari header balasan HeiGIT `X-Ratelimit-Remaining`.
  Batas per menit tidak ada di header, baru ketahuan saat kena 429.
- Rute yang sudah ada di Redis **tidak memakai kuota sama sekali**.

## 1. Supaya tidak kena batas per menit (40/menit)

- Warmup memberi **jeda 2 detik** antar rute (`--jeda=2`, kode: `usleep(...)` di `hitungSemuaRute()`).
  Tidak ada angka "rute per menit" di kode; itu hasil hitungan:
  60 detik ÷ (±0,8 detik panggil HeiGIT + 2 detik jeda) ≈ **±20–24 rute/menit**
  (paling banyak 30 kalau HeiGIT menjawab instan), tetap di bawah batas 40.
- Kalau tetap kena **429**: warmup menunggu 60 detik lalu **mencoba lagi rute yang sama** (maksimal 3 kali).
  Kalau masih 429 setelah 3 kali, rute itu dilewati dan dihitung lagi di run berikutnya.
  Menunggu tidak memakai kuota, dan rute yang berhasil tetap hanya memakai 1 kuota.
- Jangan pakai `--jeda=0` untuk banyak rute.
- Warmup dijadwalkan **jam 01:00** (saat sepi) supaya tidak berebut kuota per menit dengan pengunjung.
- Di website, pengunjung yang kena batas ini melihat: *"Sedang banyak permintaan. Coba lagi dalam 1 menit."*

## 2. Kalau kena batas harian (2.000/hari)

- Warmup **berhenti sendiri** saat sisa kuota ≤ `RUTE_WARMUP_SISAKAN` (di `.env`).
  Sisa itu disisakan untuk pengunjung website.
- **Melanjutkannya:** cukup jalankan lagi `php artisan rute:warmup` (atau tunggu jadwal jam 01:00).
  Rute yang sudah ada di Redis otomatis dilewati, jadi lanjut dari yang belum ada.
- Aman dihentikan kapan saja dengan `Ctrl + C`, karena setiap rute langsung disimpan begitu selesai.
- Kalau kuota benar-benar habis, HeiGIT membalas 429 dengan sisa kuota 0 → Laravel mengubahnya jadi **503**.
  Warmup berhenti, pengunjung melihat: *"Layanan rute sedang penuh. Silakan coba lagi nanti."*

Perkiraan waktu sampai 8.010 rute lengkap:

| `RUTE_WARMUP_SISAKAN` | Rute dihitung per hari | Lama sampai lengkap |
|-----------------------|------------------------|---------------------|
| 1500                  | ±500                   | ±16 hari            |
| 200                   | ±1.800                 | ±4–5 hari           |

## 3. Kalau ada update data

| Kasus                                 | Perintah                                         |
|---------------------------------------|--------------------------------------------------|
| Tambah kota baru di `config/kota.php` | `php artisan rute:warmup --kota=pangandaran`     |
| Koordinat kota diubah                 | `php artisan rute:warmup --kota=bogor --ulang`   |
| Hitung ulang semua rute               | `php artisan rute:warmup --ulang` (butuh ±4 hari kuota) |
| Hapus satu rute (redis-cli)           | `DEL laravel-database-rute:v1:jakarta:semarang`  |
| Format data / API berubah             | Ganti `v1` → `v2` di `RouteController::redisKey()`, lalu jalankan warmup |

- `--kota` hanya memproses rute yang **asal atau tujuannya** kota tersebut (89 + 89 = 178 rute per kota).
- `--kota` boleh lebih dari satu: `--kota=pangandaran --kota=cikarang`.

## 4. Kalau langsung live tanpa warmup

Aplikasi **tetap jalan** tanpa warmup. Redis terisi sendiri dari permintaan pengunjung
(lihat `RouteController::ambilRute()`, fungsi yang sama dengan yang dipakai warmup):

```
Pengunjung pertama:  Jakarta → Depok
   → cek Redis: belum ada
   → hitung di HeiGIT (±1 detik, pakai 1 kuota)
   → simpan ke Redis → kirim

Pengunjung berikutnya: Jakarta → Depok
   → cek Redis: sudah ada → langsung kirim (±0,01 detik, tanpa kuota)
```

Warmup **bukan keharusan**, hanya mengisi Redis lebih dulu supaya pengunjung pertama pun tidak
menunggu HeiGIT.

Risiko kalau langsung live dengan Redis kosong:

| Risiko | Dampak ke pengunjung |
|--------|----------------------|
| Lebih dari 40 rute **baru** dicari dalam 1 menit (paling mungkin di hari-hari awal) | *"Sedang banyak permintaan. Coba lagi dalam 1 menit."* |
| Kuota harian 2.000 habis karena banyak rute berbeda | Rute baru: *"Layanan rute sedang penuh…"*. Rute yang sudah ada di Redis tetap normal |
| Pengunjung pertama per rute | Menunggu ±1 detik (bukan 0,01 detik) |
| 2 orang mencari rute yang sama di detik yang sama | Keduanya memanggil HeiGIT (2 kuota untuk 1 rute), dampak kecil |

Error dari HeiGIT **tidak disimpan** ke Redis, jadi pengunjung berikutnya otomatis mencoba lagi.

**Saran:** jalankan warmup beberapa hari sebelum live, supaya rute populer sudah ada di Redis.
Tidak perlu menunggu 8.010 rute lengkap. Rute dari Jabodetabek dikerjakan paling awal
(±1.000 rute dalam 1–2 hari); rute yang jarang dicari biarkan terisi sendiri dari pengunjung.

## 5. Rencana warmup sebelum live (18 Desember 2026)

Kondisi awal (Selasa, 8 Des 2026, 12.09 WIB):

- Sudah ada di Redis: 112 rute → sisa **7.898 rute**.
- Kuota HeiGIT di-reset sekitar **11.27 WIB** setiap hari (dari header `X-Ratelimit-Reset`,
  terlihat di `php artisan rute:status`). Cocok dengan dashboard HeiGIT bagian "renews in".
  Jam ini bisa bergeser sedikit, jadi cek lagi di `rute:status` sebelum menjadwalkan.

Pembagian dengan `RUTE_WARMUP_SISAKAN=200` (±1.800 rute/hari, ±1,5 jam per run):

| Tanggal       | Rute dihitung | Total di Redis | Yang dikerjakan |
|---------------|---------------|----------------|-----------------|
| Sel, 8 Des    | ±1.700        | ±1.800         | Jabodetabek → semua kota (rute terpenting) |
| Rab, 9 Des    | ±1.800        | ±3.600         | Lanjut kota lain |
| Kam, 10 Des   | ±1.800        | ±5.400         | Lanjut |
| Jum, 11 Des   | ±1.800        | ±7.200         | Lanjut |
| Sab, 12 Des   | ±800          | **8.010 ✅**   | Sisa rute, lengkap |
| 13–17 Des     | —             | —              | Cadangan: tes aplikasi, perbaiki koordinat (`--kota=... --ulang`), kejar hari yang terlewat |
| **Jum, 18 Des** | —           | —              | **Live.** Semua rute dari Redis, kuota HeiGIT jadi cadangan |

Penyesuaian yang diperlukan:

1. **`RUTE_WARMUP_SISAKAN` turun dari 1500 ke 200** selama masa warmup.
   Dengan 1.500 hanya ±500 rute/hari (±5.000 rute sampai tanggal 18, tidak lengkap).
   Sebelum live belum ada pengunjung, jadi tidak perlu menyisakan banyak kuota.
2. **Jadwal warmup dipindah dari 01.00 ke 12.00** (`routes/console.php`), yaitu setelah kuota di-reset (±11.27).
   Kalau jalan jam 01.00, yang terpakai sisa kuota hari sebelumnya lalu berhenti, padahal kuota baru
   keluar ±10 jam kemudian.
3. **Pastikan warmup benar-benar jalan setiap hari**:
   - di server: cron `schedule:run` (lihat Perintah ringkas), atau
   - di laptop: `php artisan schedule:work` harus terus terbuka dan laptop menyala, atau
   - jalankan manual `php artisan rute:warmup` setiap hari setelah jam 12.00.

Cek progres setiap hari (tidak memakai kuota):

```bash
php artisan rute:status
```

## 6. Cek progres & kuota: `php artisan rute:status`

Menampilkan progres warmup dan kuota HeiGIT **tanpa memanggil HeiGIT** (tidak memakai kuota):

```
  Rute di Redis       : 287 / 8010 (3.6%)
  Belum ada           : 7723
  Sisa kuota HeiGIT   : 1757 / 2000 (reset 09 Dec 11:27, dicatat 08 Dec 13:01)
  Pemakaian hari ini  : 1 (berhasil 1, gagal 0, ditolak 429: 0)
  Perkiraan selesai   : ±16 hari (±500 rute/hari, RUTE_WARMUP_SISAKAN=1500)
```

Asal datanya:

| Baris | Sumber |
|-------|--------|
| Rute di Redis / Belum ada | Cek setiap key `rute:v1:{asal}:{tujuan}` di Redis |
| Sisa kuota HeiGIT | Hash Redis `heigit:kuota`, diperbarui dari header HeiGIT setiap ada panggilan (website maupun warmup) |
| Pemakaian hari ini | Hash Redis `heigit:pemakaian:{tanggal WIB}`, isinya hitungan `berhasil`, `gagal`, `ditolak_429` |
| Perkiraan selesai | Belum ada ÷ (kuota harian − `RUTE_WARMUP_SISAKAN`) |

- "Sisa kuota" adalah angka **saat panggilan HeiGIT terakhir** (lihat "dicatat"), bukan real-time.
  Kalau ada pemakaian di luar aplikasi (Postman, tes manual), angka di dashboard HeiGIT bisa lebih kecil.
- Cara mencocokkan dengan dashboard: **pemakaian hari ini (berhasil)** ≈ **rute baru di Redis**,
  dan **2000 − sisa kuota** ≈ total pemakaian sejak kuota di-reset.
- Pencatatan ada di `RouteController::catatSisaKuota()` dan `catatPemakaian()`.

## Perintah ringkas

```bash
php artisan rute:warmup                      # isi/lanjutkan semua rute
php artisan rute:warmup --sisakan=200        # ganti batas sisa kuota sekali jalan
php artisan rute:status                      # progres & sisa kuota (tidak memakai kuota)
php artisan schedule:work                    # jalankan jadwal 01:00 di laptop
```

Cron di server (supaya jadwal 01:00 jalan):

```
* * * * * cd /path/ke/mudik-route && php artisan schedule:run >> /dev/null 2>&1
```

Cek isi Redis:

```
redis-cli
AUTH <password>
KEYS *rute*
GET laravel-database-rute:v1:jakarta:semarang
```
