<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// SATUSEHAT: kirim/coba ulang kunjungan yang tertunda
Illuminate\Support\Facades\Schedule::command("satusehat:send-pending")->everyTenMinutes()->withoutOverlapping();

// Antrean hari sebelumnya yang menggantung ditutup otomatis. Tiap jam,
// karena pergantian hari berbeda per zona waktu klinik (WIB/WITA/WIT).
Illuminate\Support\Facades\Schedule::command("queues:close-stale")->hourly()->withoutOverlapping();

Illuminate\Support\Facades\Schedule::command("bpjs:send-pending")->everyTenMinutes()->withoutOverlapping();

// Telemedisin: konsultasi yang tidak dibayar sampai batas waktu dibuka lagi slotnya
Illuminate\Support\Facades\Schedule::command("telemedicine:expire-unpaid")->everyFiveMinutes()->withoutOverlapping();
