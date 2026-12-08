<?php

use App\Http\Controllers\GeoapifyController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\StadiaController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/rute');

Route::get('/rute', [RouteController::class, 'pilih'])->name('rute.pilih');

Route::get('/rute-anda', [RouteController::class, 'index'])->name('rute.index');

Route::middleware('throttle:60,1')->group(function () {
    Route::get('/api/route', [RouteController::class, 'route'])->name('rute.api');
});

// ===== RISET GEOAPIFY (peta + hitung rute Geoapify), terpisah dari versi MapTiler + HeiGIT =====
Route::get('/geoapify/rute', [GeoapifyController::class, 'pilih'])->name('geoapify.pilih');
Route::get('/geoapify/rute-anda', [GeoapifyController::class, 'index'])->name('geoapify.index');

Route::middleware('throttle:60,1')->group(function () {
    Route::get('/api/geoapify/route', [GeoapifyController::class, 'route'])->name('geoapify.api');
});

// ===== RISET STADIA MAPS (peta + hitung rute Valhalla), terpisah dari HeiGIT dan Geoapify =====
Route::get('/stadia/rute', [StadiaController::class, 'pilih'])->name('stadia.pilih');
Route::get('/stadia/rute-anda', [StadiaController::class, 'index'])->name('stadia.index');

Route::middleware('throttle:60,1')->group(function () {
    Route::get('/api/stadia/route', [StadiaController::class, 'route'])->name('stadia.api');
});
