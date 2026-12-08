<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Isi Redis dengan rute antar kota setiap malam. Kalau kemarin terhenti karena kuota
// HeiGIT habis, malam ini otomatis lanjut (rute yang sudah ada dilewati).
// Butuh cron di server: * * * * * cd /path/ke/mudik-route && php artisan schedule:run
Schedule::command('rute:warmup')->dailyAt('01:00')->withoutOverlapping();
