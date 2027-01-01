<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | v1.12 · 4. csomag — VERZIÓ-PIN: melyik sablonverziót küldi a beütemezett kampány (és változata),
 | illetve a közzétett journey lépése. EXPAND-ONLY: nullable oszlopok; a NULL (a deploy előtt
 | élesített sorok) a korábbi viselkedés: az élő sablon megy ki.
 */
return new class extends Migration
{
    private const TABLES = ['campaigns', 'campaign_variants', 'journey_steps'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('template_version_id')->nullable()->constrained('template_versions')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('template_version_id');
            });
        }
    }
};
