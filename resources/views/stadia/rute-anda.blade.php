@extends('stadia.layout')

@section('title', 'Rute Anda')

@push('styles')
<style>
    /* Rute Anda */
    .route-head { display:flex; align-items:center; gap:10px; background:#fff; padding:20px 18px; }
    .route-head .info { flex:1; min-width:0; display:flex; flex-direction:column; gap:4px; }
    .eyebrow { font-size:10px; font-weight:500; letter-spacing:.8px; color:var(--red); }
    .title { display:flex; align-items:center; gap:4px; font-size:20px; font-weight:700; }
    .title span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .title .arrow { color:var(--red); flex-shrink:0; }
    .btn-edit { flex-shrink:0; display:flex; flex-direction:column; align-items:center; gap:6px; padding:12px 12px 8px; border:1px solid var(--red); border-radius:2px; background:var(--red); color:#fff; font:500 10px/1.5 inherit; font-family:inherit; cursor:pointer; }
    .btn-edit:hover { background:#fff; color:var(--red); }
    .btn-edit:hover path { stroke:var(--red); }

    /* Ringkasan rute */
    .summary { display:flex; flex-direction:column; gap:12px; background:var(--cream); padding:0 18px 18px; }
    .map-wrap { position:relative; margin:0 -18px; aspect-ratio:4/3; overflow:hidden; background:var(--mist); }
    #map { position:absolute; inset:0; z-index:0; }
    .eta { position:absolute; top:30px; left:12px; z-index:10; background:#fff; padding:8px; border-radius:2px; box-shadow:var(--shadow); white-space:nowrap; }
    .eta small { display:block; font-size:9px; font-weight:500; color:var(--ink-2); }
    .eta b { font-size:12px; font-weight:700; color:var(--red); }
    .zoom { position:absolute; top:30px; right:12px; z-index:10; display:none; flex-direction:column; background:#fff; border-radius:2px; box-shadow:var(--shadow); overflow:hidden; }
    .zoom.ready { display:flex; }
    .zoom button { width:36px; height:36px; display:flex; align-items:center; justify-content:center; border:0; background:none; color:var(--ink); cursor:pointer; }
    .zoom button:disabled { color:var(--line); cursor:default; }
    .zoom hr { margin:0 6px; border:0; height:1px; background:var(--line); }
    .status { position:absolute; left:18px; right:18px; bottom:68px; z-index:10; padding:4px 8px; border-radius:2px; background:rgba(255,255,255,.9); font-size:12px; text-align:center; color:var(--ink-2); }
    .status[hidden] { display:none; }

    .cards { display:flex; gap:12px; }
    .card { flex:1; min-width:0; background:#fff; border:1px solid var(--cream); border-radius:2px; padding:12px; }
    .card small { display:block; font-size:10px; color:var(--muted); }
    .card div { font-size:20px; font-weight:700; }

    /* Modal Ubah Rute */
    .modal { position:fixed; inset:0; z-index:90; display:none; align-items:center; justify-content:center; padding:40px 18px 24px; background:rgba(0,0,0,.8); }
    .modal.open { display:flex; }
    .modal-box { position:relative; width:100%; max-width:324px; border-radius:4px; background:var(--cream); }
    .modal-close { position:absolute; top:-32px; right:0; width:24px; height:24px; border:0; background:none; color:#fff; font-size:24px; line-height:1; cursor:pointer; }
</style>
@endpush

@section('content')
    <!-- Rute Anda -->
    <div class="route-head">
        <div class="info">
            <p class="eyebrow">RUTE ANDA</p>
            <p class="title">
                <span>{{ $kota[$from]['nama'] }}</span>
                <span class="arrow" aria-label="ke">→</span>
                <span>{{ $kota[$to]['nama'] }}</span>
            </p>
        </div>
        <button type="button" class="btn-edit" onclick="toggleModal(true)">
            <svg xmlns="http://www.w3.org/2000/svg" width="23" height="26" viewBox="0 0 23 26" fill="none">
                <path d="M12.8987 23.2955C12.3387 23.7875 11.7775 24.2427 11.2151 24.6611C11.0085 24.8161 10.7571 24.8999 10.4988 24.8999C10.2404 24.8999 9.98904 24.8161 9.78237 24.6611C3.60253 20.0699 -2.9589 10.6295 3.67093 3.8087C4.55613 2.89117 5.61667 2.16088 6.78958 1.6612C7.96249 1.16151 9.22385 0.902624 10.4988 0.899902C13.0595 0.899902 15.5146 1.9463 17.3254 3.8087C19.3293 5.8679 20.1285 8.1671 20.0985 10.4999" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" stroke="#F7F7F7"/>
                <path d="M10.4991 12.8996C11.1356 12.8996 11.746 12.6468 12.1961 12.1967C12.6461 11.7466 12.899 11.1361 12.899 10.4996C12.899 9.86309 12.6461 9.25264 12.1961 8.80255C11.746 8.35247 11.1356 8.09961 10.4991 8.09961C9.86256 8.09961 9.25212 8.35247 8.80205 8.80255C8.35197 9.25264 8.09912 9.86309 8.09912 10.4996C8.09912 11.1361 8.35197 11.7466 8.80205 12.1967C9.25212 12.6468 9.86256 12.8996 10.4991 12.8996ZM14.4686 18.5096C14.3704 18.6145 14.2941 18.738 14.2443 18.8727C14.1944 19.0075 14.1719 19.1509 14.1782 19.2944L14.2346 20.8304L15.7801 20.7728C15.9237 20.7683 16.0649 20.7352 16.1956 20.6755C16.3262 20.6157 16.4436 20.5305 16.5409 20.4248L20.9292 15.6968C21.0271 15.5916 21.1033 15.4682 21.1534 15.3335C21.2035 15.1989 21.2265 15.0556 21.2212 14.9121C21.2158 14.7685 21.1822 14.6274 21.1222 14.4968C21.0622 14.3662 20.977 14.2488 20.8716 14.1512L20.4048 13.718C20.2997 13.62 20.1763 13.5438 20.0417 13.4935C19.9071 13.4433 19.7639 13.4202 19.6203 13.4254C19.4767 13.4307 19.3356 13.4642 19.205 13.5241C19.0744 13.584 18.9569 13.669 18.8592 13.7744L14.4686 18.5096Z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" stroke="#F7F7F7"/>
            </svg>
            Ubah Rute
        </button>
    </div>

    <!-- Peta + jarak/waktu -->
    <section class="summary" aria-label="Ringkasan rute">
        <div class="map-wrap">
            <div id="map" role="img" aria-label="Peta rute perjalanan"></div>
            <div class="eta" aria-live="polite"><small>ETA</small><b id="eta">Menghitung…</b></div>
            <div class="zoom" id="zoom">
                <button type="button" id="zoom-in" aria-label="Perbesar peta">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg>
                </button>
                <hr>
                <button type="button" id="zoom-out" aria-label="Perkecil peta">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 8h10"/></svg>
                </button>
            </div>
            <p class="status" id="status" role="status">Menghitung rute…</p>
        </div>

        <div class="cards">
            <div class="card"><small>Estimasi jarak</small><div id="distance">…</div></div>
            <div class="card"><small>Estimasi waktu tempuh</small><div id="duration">…</div></div>
        </div>
    </section>

    <!-- Modal Ubah Rute -->
    <div class="modal" id="modal" role="dialog" aria-modal="true" aria-label="Ubah rute perjalanan" onclick="if (event.target === this) toggleModal(false)">
        <div class="modal-box">
            <button type="button" class="modal-close" aria-label="Tutup" onclick="toggleModal(false)">×</button>
            @include('stadia.form-rute', ['cancel' => true])
        </div>
    </div>
@endsection

@push('styles')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
@endpush

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
// ===== Data dari Laravel =====
var asal = @json($kota[$from]);        // { nama, lat, lng }
var tujuan = @json($kota[$to]);
var urlRute = @json(route('stadia.api', ['from' => $from, 'to' => $to]));
var stadiaKey = @json($stadiaKey);
var mapStyle = @json($mapStyle);         // gaya peta Stadia, default "osm_bright"


// ===== Modal "Ubah Rute" =====
function toggleModal(buka) {
    document.getElementById('modal').classList.toggle('open', buka);
}

// Tekan Esc untuk menutup modal
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') toggleModal(false);
});


// ===== Tampilkan hasil di ETA, kartu jarak & waktu, dan pesan status =====
function tampilkanHasil(eta, jarak, waktu, pesan) {
    document.getElementById('eta').textContent = eta;
    document.getElementById('distance').textContent = jarak;
    document.getElementById('duration').textContent = waktu;

    var status = document.getElementById('status');
    status.textContent = pesan || '';
    status.hidden = !pesan;
}

function tampilkanError(pesan) {
    tampilkanHasil('–', '–', '–', pesan);
}


// ===== Format angka =====
// 307 menit -> "5 jam 7 menit"  (spasi = true)  atau  "5jam 7menit"  (spasi = false, sesuai design)
function formatWaktu(menit, spasi) {
    var jam = Math.floor(menit / 60);
    var sisa = menit % 60;
    var s = spasi ? ' ' : '';

    if (jam === 0) return sisa + s + 'menit';
    if (sisa === 0) return jam + s + 'jam';
    return jam + s + 'jam ' + sisa + s + 'menit';
}

// 1052.2 -> "1.052 km"
function formatJarak(km) {
    return Math.round(km).toLocaleString('id-ID') + ' km';
}


// ===== Ubah garis rute (encoded polyline, dikompres di Laravel) jadi daftar koordinat [lat, lng] =====
function decodePolyline(teks) {
    var titik = [];
    var i = 0, lat = 0, lng = 0;

    while (i < teks.length) {
        lat += bacaAngka();
        lng += bacaAngka();
        titik.push([lat / 100000, lng / 100000]);
    }
    return titik;

    function bacaAngka() {
        var hasil = 0, geser = 0, b;
        do {
            b = teks.charCodeAt(i++) - 63;
            hasil |= (b & 31) << geser;
            geser += 5;
        } while (b >= 32);
        return (hasil & 1) ? ~(hasil >> 1) : (hasil >> 1);
    }
}


// ===== Peta =====
// Padding supaya rute tidak tertutup kotak ETA (atas) dan pesan status (bawah)
var padding = { paddingTopLeft: [24, 92], paddingBottomRight: [24, 72] };

var map = L.map('map', {
    zoomControl: false,             // pakai tombol zoom sendiri
    attributionControl: false,
    scrollWheelZoom: false,         // scroll mouse tidak zoom peta
    dragging: !L.Browser.mobile,    // di HP: 1 jari untuk scroll halaman, 2 jari untuk zoom
    tap: !L.Browser.mobile,
});

L.control.attribution({ position: 'topright' }).addTo(map);
map.attributionControl.addAttribution('Rute: <a href="https://stadiamaps.com/" target="_blank">Stadia Maps</a> (Valhalla)');

// Gambar peta dari Stadia Maps ({r} = versi tajam untuk layar retina). 1 tile = 1 kredit Stadia
L.tileLayer('https://tiles.stadiamaps.com/tiles/' + mapStyle + '/{z}/{x}/{y}{r}.png?api_key=' + stadiaKey, {
    maxZoom: 19,
    attribution: '&copy; <a href="https://stadiamaps.com/" target="_blank">Stadia Maps</a> &copy; <a href="https://openmaptiles.org/" target="_blank">OpenMapTiles</a> &copy; <a href="https://www.openstreetmap.org/copyright" target="_blank">OpenStreetMap</a>',
}).addTo(map);

// Marker asal & tujuan
var titikAsal = [asal.lat, asal.lng];
var titikTujuan = [tujuan.lat, tujuan.lng];
L.marker(titikAsal).addTo(map).bindPopup('Awal: ' + asal.nama);
L.marker(titikTujuan).addTo(map).bindPopup('Tujuan: ' + tujuan.nama);
map.fitBounds([titikAsal, titikTujuan], padding);


// ===== Tombol zoom (+ / −) =====
function updateTombolZoom() {
    document.getElementById('zoom-in').disabled = map.getZoom() >= map.getMaxZoom();
    document.getElementById('zoom-out').disabled = map.getZoom() <= map.getMinZoom();
}

document.getElementById('zoom-in').onclick = function () { map.zoomIn(); };
document.getElementById('zoom-out').onclick = function () { map.zoomOut(); };
map.on('zoomend', updateTombolZoom);
updateTombolZoom();
document.getElementById('zoom').classList.add('ready');


// ===== Pesan error untuk pengunjung, berdasarkan status dari /api/route =====
function pesanError(status) {
    if (status === 404) return 'Rute tidak ditemukan untuk kendaraan ini.';
    if (status === 429) return 'Sedang banyak permintaan. Coba lagi dalam 1 menit.';
    if (status === 503) return 'Layanan rute sedang penuh. Silakan coba lagi nanti.';
    if (status >= 500) return 'Layanan rute sedang bermasalah. Coba lagi beberapa saat lagi.';
    return 'Rute gagal dimuat. Coba lagi.';
}


// ===== Ambil rute dari Laravel (/api/stadia/route -> Stadia Maps) lalu gambar di peta =====
tampilkanHasil('Menghitung…', '…', '…', 'Menghitung rute…');

var pesanGagal = null;

fetch(urlRute, { headers: { Accept: 'application/json' } })
    .then(function (res) {
        if (!res.ok) {
            pesanGagal = pesanError(res.status);
            throw new Error(pesanGagal);
        }
        return res.json();
    })
    .then(function (data) {
        // Gambar garis rute merah
        var garis = L.polyline(decodePolyline(data.geometry), { color: '#cc0000', weight: 5, opacity: 0.85 }).addTo(map);
        map.fitBounds(garis.getBounds().extend(titikAsal).extend(titikTujuan), padding);

        // Isi ETA, jarak, dan waktu tempuh
        tampilkanHasil(
            formatWaktu(data.duration_min, true),    // ETA: "5 jam 7 menit"
            formatJarak(data.distance_km),           // "445 km"
            formatWaktu(data.duration_min, false)    // kartu: "5jam 7menit"
        );
    })
    .catch(function () {
        // Kalau pesanGagal kosong berarti request tidak sampai ke server (internet putus)
        tampilkanError(pesanGagal || 'Rute gagal dimuat. Periksa koneksi dan coba lagi.');
    });
</script>
@endpush
