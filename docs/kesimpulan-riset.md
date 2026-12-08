# Kesimpulan Riset Rute Mudik Nataru

Ringkasan riset 3 provider peta dan hitung rute untuk aplikasi Mudik Nataru (90 kota di Jawa, 8.010 rute).
Dicek 8 Desember 2026.

Ketiganya memakai **konsep cache Redis yang sama** (simpan hasil rute tanpa TTL + warmup), hanya providernya berbeda.

Detail tiap provider:

| Dokumen | Provider | Cache Redis |
|---|---|---|
| `konsep-rute-redis.md` | HeiGIT + MapTiler | ✅ aktif, key `rute:v1:…` |
| `konsep-geoapify.md` | Geoapify | ✅ aktif, key `geoapify:v1:…` |
| `konsep-stadia.md` | Stadia Maps | ⏸️ siap, default mati (dilarang syarat layanan Stadia), key `stadia:v1:…` |

Nama `konsep-rute-redis.md` berasal dari riset pertama (HeiGIT). Isinya khusus HeiGIT + MapTiler, tapi konsep Redis-nya juga dipakai Geoapify dan Stadia.

---

## Ringkasan

| | HeiGIT + MapTiler | Geoapify | Stadia Maps |
|---|---|---|---|
| URL di aplikasi | `/rute` | `/geoapify/rute` | `/stadia/rute` |
| Gratis untuk komersial | ✅ | ✅ (dengan atribusi) | ❌ (mulai $20/bulan) |
| Boleh disimpan di Redis | ✅ | ✅ | ❌ (kecuali enterprise) |
| Cache Redis di aplikasi | ✅ aktif (`rute:v1:…`) | ✅ aktif (`geoapify:v1:…`) | ⏸️ siap, default mati (`stadia:v1:…`) |
| Kuota gratis | 2.000 rute/hari | 3.000 kredit/hari | 200.000 kredit/bulan (1 rute = 20 kredit) |
| Warmup 8.010 rute | ±5 hari | ±3 hari | Tidak boleh (siap, tapi mati) |
| Jumlah akun/key | 2 | 1 | 1 |
| Biaya per pengunjung setelah warmup | 0 | 0 (tile peta belum pasti) | ±35–50 kredit, setiap kunjungan |
| Mesin rute sama dengan contoh designer | Tidak | Tidak | Ya (Valhalla) |

## Hasil hitungan

| Rute | HeiGIT | Geoapify | Stadia |
|---|---|---|---|
| Jakarta → Semarang | 445,1 km / 307 mnt | 441,1 km / 292 mnt | 444,2 km / 278 mnt |
| Bandung → Malang | 750,7 km / 530 mnt | 714,8 km / 522 mnt | 744,8 km / 484 mnt |
| Jakarta → Depok | 36,1 km / 36 mnt | 30,6 km / 39 mnt | 30,8 km / 31 mnt |

Hasilnya mirip tapi tidak sama:
- jarak berbeda beberapa km, kecuali Bandung → Malang di Geoapify (±36 km lebih pendek);
- waktu tempuh berbeda sampai ±30–45 menit untuk rute jauh.

Semua provider menghitung **tanpa macet**, jadi waktu tempuh sebaiknya ditampilkan sebagai "perkiraan".

---

## Kesimpulan

1. **HeiGIT + MapTiler paling cocok untuk live 18 Desember.**
   - Gratis dan hasil boleh disimpan.
   - Kekurangannya hanya warmup lebih lama (±5 hari), tapi masih sempat sebelum tanggal 18.
2. **Geoapify cocok sebagai cadangan.**
   - Satu key untuk peta dan rute, warmup lebih cepat.
   - Kekurangannya: belum pasti apakah tile peta ikut memotong kredit.
3. **Stadia Maps belum cocok untuk konsep kita.**
   - Rutenya memakai Valhalla, sama dengan contoh designer.
   - Tapi syarat layanannya melarang hasil rute disimpan di server, jadi setiap pengunjung memakai kredit.
   - Bisa dipertimbangkan kalau Stadia memberi izin (perjanjian enterprise). Kodenya sudah siap (`STADIA_CACHE=true`).

## Saran

| Langkah | Keterangan |
|---|---|
| Live dengan **HeiGIT + MapTiler** | Pastikan warmup selesai sebelum 18 Des |
| Simpan **Geoapify** sebagai cadangan | Cek di dashboard: apakah tile peta memotong kredit |
| **Stadia** menunggu jawaban email | Tanyakan izin cache dan proxy dari server |
| Tampilkan waktu sebagai perkiraan | Misalnya "± 5 jam 7 menit (tanpa macet)" |

## Yang masih terbuka

- Geoapify: biaya kredit tile peta dan jam reset kuota (kemungkinan 07.00 WIB).
- Stadia: izin cache dan pola panggilan dari server (proxy).
- Semua provider: belum memperhitungkan kemacetan. Kalau dibutuhkan, perlu layanan lalu lintas terpisah (misalnya Google, berbayar dan tidak boleh disimpan).
