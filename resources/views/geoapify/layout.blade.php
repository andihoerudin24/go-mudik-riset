<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <title>@yield('title', 'Rute') - MudikHub Nataru</title>
    <meta name="theme-color" content="#024035">
    <style>
        @font-face { font-family:"CNN Sans"; font-weight:400; font-display:swap; src:url(https://cdn.cnnindonesia.com/cnnid/fonts/CNNSansW04-Regular.woff2) format("woff2"); }
        @font-face { font-family:"CNN Sans"; font-weight:500; font-display:swap; src:url(https://cdn.cnnindonesia.com/cnnid/fonts/CNNSansW04-Medium.woff2) format("woff2"); }
        @font-face { font-family:"CNN Sans"; font-weight:700; font-display:swap; src:url(https://cdn.cnnindonesia.com/cnnid/fonts/CNNSansW04-Bold.woff2) format("woff2"); }

        :root {
            --mudik-green:#024035; --red:#cc0000; --ink:#1a1a1a; --ink-2:#4d4d4d; --muted:#8a8a8a;
            --cream:#f2f1ee; --mist:#e6e6e3; --line:#dcdcd8; --sand:#e8e2d4; --shadow:0 2px 8px rgba(0,0,0,.12);
        }
        * { box-sizing:border-box; }
        p, h1 { margin:0; }
        body { margin:0; font-family:"CNN Sans",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; background:var(--cream); color:var(--ink); -webkit-font-smoothing:antialiased; }
        .app { max-width:480px; margin:0 auto; min-height:100vh; background:#fff; display:flex; flex-direction:column; box-shadow:var(--shadow); }
        main { flex:1; display:flex; flex-direction:column; }

        /* Header */
        header { position:sticky; top:0; z-index:40; height:58px; background:var(--mudik-green); color:#fff; display:flex; align-items:center; padding:0 12px; font-size:22px; font-weight:700; }
        header a { color:inherit; text-decoration:none; }

        /* Form pilih rute (dipakai di halaman /rute dan modal "Ubah Rute") */
        .route-form { display:flex; flex-direction:column; gap:18px; padding:18px; }
        .route-form .fields { display:flex; flex-direction:column; gap:12px; }
        .field { display:flex; flex-direction:column; gap:4px; }
        .field label { font-size:12px; color:var(--ink-2); }
        .field label span { color:var(--red); }
        .select { position:relative; }
        .select .pin { position:absolute; left:12px; top:50%; transform:translateY(-50%); pointer-events:none; }
        .select .chevron { position:absolute; right:12px; top:50%; transform:translateY(-50%); pointer-events:none; }
        .select select { width:100%; appearance:none; -webkit-appearance:none; padding:12px 44px; border:1px solid var(--line); border-radius:2px; background:#fff; font:500 14px/20px inherit; font-family:inherit; color:var(--ink); cursor:pointer; }
        .select select:invalid { color:var(--muted); }
        .btn-submit { width:100%; display:flex; align-items:center; justify-content:center; gap:12px; padding:11px 16px; border:1px solid var(--red); border-radius:2px; background:var(--red); color:#fff; font:500 14px/20px inherit; font-family:inherit; cursor:pointer; }
        .btn-submit:hover { background:#fff; color:var(--red); }
        .btn-submit:disabled { border-color:var(--muted); background:var(--muted); color:#fff; cursor:default; }
        .btn-cancel { border:0; background:none; font:500 12px inherit; font-family:inherit; color:var(--ink-2); cursor:pointer; }

        /* Footer */
        footer { background:var(--mudik-green); padding:16px 18px; display:flex; flex-direction:column; gap:16px; }
        footer .brand { color:#fff; font-size:16px; font-weight:700; letter-spacing:.5px; }
        footer hr { width:100%; margin:0; border:0; height:1px; background:var(--sand); opacity:.1; }
        footer p { font-size:12px; line-height:17px; color:var(--sand); opacity:.5; }

        /* Bottom nav */
        .spacer { height:58px; flex-shrink:0; }
        nav.bottom { position:fixed; left:0; right:0; bottom:0; z-index:40; max-width:480px; margin:0 auto; display:flex; background:#fff; box-shadow:var(--shadow); border:2px solid #fff; border-bottom:0; }
        nav.bottom a { flex:1; display:flex; flex-direction:column; align-items:center; gap:4px; padding:8px 0 10px; font-size:9px; font-weight:500; letter-spacing:.54px; text-transform:uppercase; text-decoration:none; background:var(--cream); color:rgba(26,26,26,.7); }
        nav.bottom a.active, nav.bottom a:hover { background:#fff; color:var(--red); }
        nav.bottom svg { width:21px; height:21px; }
    </style>
    @stack('styles')
</head>
<body>
<div class="app">
    <header><a href="{{ route('geoapify.pilih') }}">Mudik Nataru</a><small style="margin-left:8px;font-size:11px;font-weight:500;opacity:.7">riset: Geoapify</small></header>

    <main>
        @yield('content')
    </main>

    <footer>
        <p class="brand">CNN Indonesia — News We Can Trust</p>
        <hr>
        <p>© 2020 Trans Media, CNN name, logo and all associated elements (R) and © 2020 Cable News Network, Inc. A Time Warner Company. All rights reserved.</p>
    </footer>

    <div class="spacer"></div>
</div>

<nav class="bottom" aria-label="Navigasi utama">
    <a href="#">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" aria-hidden="true"><path d="M4 10.5 12 4l8 6.5V20H4z"/><path d="M10 20v-5h4v5"/></svg>
        Beranda
    </a>
    <a href="{{ route('geoapify.pilih') }}" class="active" aria-current="page">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M8.5 6H16a3 3 0 0 1 0 6H8a3 3 0 0 0 0 6h7.5"/></svg>
        Rute Anda
    </a>
    <a href="#">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="6.5" width="13" height="11" rx="1.5"/><path d="m16 10.5 5-3v9l-5-3z"/></svg>
        CCTV
    </a>
</nav>

@stack('scripts')
</body>
</html>
