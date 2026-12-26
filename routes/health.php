<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use App\Http\Controllers\LivenessController;
use Illuminate\Support\Facades\Route;

/*
 | A Venture-család közös health-formátuma (application/health+json, a ventHub olvassa).
 |
 | A `web` csoporton KÍVÜL: nincs munkamenet, nincs süti, nincs CSRF, nincs Inertia. Minden
 | hoston (app, api, landing) ugyanaz — a megbízható-host őr globális, az itt is fut.
 |
 | `/up`: csak életjel (az edge blue/green próbája, a konténer-healthcheck, a dev Caddy
 | :2020-as listenere). `/health`: a függőségek ítélete; ütemkorlát helyett 10 s-os
 | gyorsítótár (egy Redis-re épülő limiter a „Redis áll"-t 500-zá tenné).
 */
Route::get('/up', LivenessController::class)->name('up');
Route::get('/health', HealthController::class)->name('health');
