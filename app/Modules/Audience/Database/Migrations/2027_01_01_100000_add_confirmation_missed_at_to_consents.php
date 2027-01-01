<?php

declare(strict_types=1);

use App\Support\ConcurrentIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | v1.12 · 3. csomag — a LEVÉL NÉLKÜL maradt beiratkozási kérés jelölője, és a legutóbb KIMENT
 | megerősítő levél ideje. EXPAND-ONLY: két nullable oszlop és egy részleges index (csak a jelölt, kevés sorra), zárolás nélkül építve.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasColumn('consents', 'confirmation_missed_at')) {
            Schema::table('consents', function (Blueprint $table): void {
                $table->timestamp('confirmation_missed_at')->nullable();
            });
        }

        if (! Schema::hasColumn('consents', 'confirmation_sent_at')) {
            Schema::table('consents', function (Blueprint $table): void {
                $table->timestamp('confirmation_sent_at')->nullable();
            });
        }

        ConcurrentIndex::create(
            'consents_confirmation_missed_idx',
            'on consents (workspace_id, confirmation_missed_at) where confirmation_missed_at is not null',
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists consents_confirmation_missed_idx');

        Schema::table('consents', function (Blueprint $table): void {
            $table->dropColumn(['confirmation_missed_at', 'confirmation_sent_at']);
        });
    }
};
