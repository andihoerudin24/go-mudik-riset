@extends('geoapify.layout')

@section('title', 'Rute')

@push('styles')
<style>
    /* Hero: taruh foto di public/images/hero-rute.jpg (kalau belum ada, tampil warna gelap) */
    .hero { position:relative; aspect-ratio:906/510; display:flex; flex-direction:column; justify-content:flex-end; gap:8px; padding:20px 18px 18px; color:#fff;
        background:linear-gradient(to bottom, rgba(0,0,0,0) 35%, rgba(0,0,0,.75)), url('{{ asset('images/hero-rute.jpg') }}') center / cover, #3d4a3c; }
    .hero h1 { font-size:24px; line-height:1.3; font-weight:700; }
    .hero p { font-size:12px; line-height:1.5; }
    .form-wrap { background:var(--cream); }
</style>
@endpush

@section('content')
    <section class="hero">
        <h1>Mau mudik ke mana?</h1>
        <p>Atur perjalanan untuk cek estimasi tarif tol, cuaca, dan tempat singgah di rute Anda.</p>
    </section>

    <div class="form-wrap">
        @include('geoapify.form-rute', ['from' => null, 'to' => null])
    </div>
@endsection
