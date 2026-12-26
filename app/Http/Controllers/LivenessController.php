<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * `/up` — CSAK ÉLETJEL, a Venture-család közös health-formátumában (`{"status":"pass"}`,
 * `application/health+json`).
 *
 * Függőséget NEM kérdez: az edge blue/green próbája és a konténer-healthcheck erre néz, és
 * egy adatbázis-zökkenő miatt nem húzhat le egy színt, ami a kéréseit még ki tudná szolgálni.
 * A függőségek ítélete a `/health`. A leállított (draining) szín 503-át a kép Caddy-je adja,
 * mielőtt a kérés ideér.
 */
final class LivenessController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['status' => 'pass'], 200, [
            'Content-Type' => 'application/health+json',
            'Cache-Control' => 'no-store',
        ]);
    }
}
