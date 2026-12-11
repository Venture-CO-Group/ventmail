<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Az IP OPERÁTORI alap-kerete (2026-12-11 incidens, expand-only).
 |
 | A `daily_limit` a MAI, effektív keret: a warmup-görbe és a reputáció-visszafogás írja.
 | Alap nélkül a visszafogás a már visszafogott értéket felezte újra óránként (racsni),
 | és a keret a reputáció helyreállása után sem tért vissza. A `base_daily_limit` az a
 | plafon, amihez a visszafogás viszonyít, és amire tiszta arányoknál visszaáll.
 |
 | NULL = régi sor; az `ip:reputation` első futása a mostani `daily_limit`-et veszi át.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_addresses', function (Blueprint $table) {
            $table->unsignedInteger('base_daily_limit')->nullable()->after('daily_limit');
        });
    }

    public function down(): void
    {
        Schema::table('ip_addresses', function (Blueprint $table) {
            $table->dropColumn('base_daily_limit');
        });
    }
};
