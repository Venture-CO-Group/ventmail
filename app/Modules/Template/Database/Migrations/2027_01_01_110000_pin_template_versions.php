<?php

declare(strict_types=1);

use App\Support\ConcurrentIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | v1.12 · 4. csomag — VERZIÓ-PIN: melyik sablonverziót küldi a beütemezett kampány (és változata),
 | illetve a közzétett journey lépése. EXPAND-ONLY: nullable oszlopok; a NULL (a deploy előtt
 | élesített sorok) a korábbi viselkedés: az élő sablon megy ki.
 |
 | Az index a verzió-törlés (`ON DELETE SET NULL`) keresését szolgálja. Tranzakción kívül: egy tábla
 | zárja nem várja meg a többit; félbeszakadás után újrafuttatható.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = ['campaigns', 'campaign_variants', 'journey_steps'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            // Az oszlop és az idegen kulcs EGYÜTT jön létre vagy egyik sem — különben egy félbeszakadt
            // futás után az oszlop megléte elrejtené a hiányzó kulcsot.
            if (! Schema::hasColumn($name, 'template_version_id')) {
                DB::transaction(static fn () => Schema::table($name, static function (Blueprint $table): void {
                    $table->foreignId('template_version_id')->nullable()->constrained('template_versions')->nullOnDelete();
                }));
            }

            ConcurrentIndex::create("{$name}_template_version_idx", "on {$name} (template_version_id) where template_version_id is not null");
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
