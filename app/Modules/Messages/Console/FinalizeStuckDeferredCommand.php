<?php

declare(strict_types=1);

namespace App\Modules\Messages\Console;

use App\Modules\Events\Models\MessageEvent;
use App\Modules\Sending\Models\Message;
use App\Modules\Sending\Services\RetryPolicy;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Az ELAKADT halasztott üzenetek egyszeri lezárása `failed`-re (B2, 2026-12-11 incidens).
 *
 * A javítás előtt a `NO_SENDING_IP` / `DOMAIN_THROTTLED` halasztás nem nézte a
 * `RetryPolicy` plafonját: a nyolcadik próba után az ütemező már nem vette elő a sort, és
 * végleges állapot sem született. Ezek a sorok maguktól sosem zárulnak le — ez a parancs
 * zárja le őket, PONTOSAN úgy, ahogy a dispatcher most zárná: `failed`, az eredeti ok
 * megmarad, és `failed` esemény megy (webhookon a küldő appnak) a még ki nem ment
 * címzettekre.
 *
 * ELAKADT = `deferred`, régebbi `--older-than` óránál, ÉS vagy túllépte a plafont, vagy
 * nincs `next_attempt_at`-ja (az ütemező egyiket sem venné elő). Az élő újrapróbálás
 * érintetlen marad.
 *
 * - Alapból DRY-RUN: csak számol (tenantonként, okonként). Írni a `--apply` ír.
 * - IDEMPOTENS: csak `deferred` sort ír, soronként zárolva; a második futás nem talál semmit.
 * - SOHA NEM KÜLD ÚJRA: a levél a lezárással véget ér; ha a küldő app újra akarja, új
 *   kéréssel küldi (a hívó dönt, nem mi).
 */
final class FinalizeStuckDeferredCommand extends Command
{
    protected $signature = 'messages:finalize-stuck-deferred
        {--older-than=24 : csak az ennél régebben (óra) létrehozott üzenetek}
        {--apply : ténylegesen lezár (enélkül dry-run)}';

    protected $description = 'Az elakadt deferred üzenetek lezárása failed-re, failed eseménnyel (újraküldés nélkül).';

    public function handle(WorkspaceContext $context, RetryPolicy $retry): int
    {
        $apply = (bool) $this->option('apply');
        $hours = max(1, (int) $this->option('older-than'));
        $cutoff = now()->subHours($hours);
        $previous = $context->hasWorkspace() ? $context->workspace() : null;

        $this->line(sprintf(
            '%s — deferred, %d óránál régebbi, plafon (%d) fölött vagy next_attempt_at nélkül.',
            $apply ? 'APPLY' : 'dry-run (írás nincs; --apply a lezáráshoz)',
            $hours,
            $retry->maxAttempts(),
        ));

        $rows = [];
        $total = 0;

        try {
            Workspace::query()->orderBy('id')->chunkById(100, function ($workspaces) use ($context, $retry, $cutoff, $apply, &$rows, &$total): void {
                foreach ($workspaces as $workspace) {
                    $context->set($workspace);

                    $byReason = $this->stuck($retry, $cutoff)
                        ->selectRaw("coalesce(reason, '-') as reason, count(*) as total")
                        ->groupBy('reason')
                        ->pluck('total', 'reason');

                    if ($byReason->isEmpty()) {
                        continue;
                    }

                    $finalized = $apply ? $this->finalize($retry, $cutoff) : 0;

                    foreach ($byReason as $reason => $count) {
                        $rows[] = [$workspace->getKey(), $workspace->slug, $reason, (int) $count];
                    }

                    $total += $apply ? $finalized : (int) $byReason->sum();
                }
            });
        } finally {
            // A hívó tenant-kontextusa visszaáll (ld. `messages:dispatch-scheduled`).
            $previous === null ? $context->forget() : $context->set($previous);
        }

        if ($rows !== []) {
            $this->table(['workspace_id', 'slug', 'reason', 'deferred'], $rows);
        }

        $this->info($apply ? "Lezárva (failed): {$total}" : "Lezárható (dry-run): {$total}");

        return self::SUCCESS;
    }

    /** @return Builder<Message> */
    private function stuck(RetryPolicy $retry, \DateTimeInterface $cutoff): Builder
    {
        return Message::query()
            ->where('status', 'deferred')
            ->where('created_at', '<=', $cutoff)
            ->where(fn ($query) => $query
                ->where('attempts', '>', $retry->maxAttempts())
                ->orWhereNull('next_attempt_at'));
    }

    private function finalize(RetryPolicy $retry, \DateTimeInterface $cutoff): int
    {
        $finalized = 0;

        $this->stuck($retry, $cutoff)->orderBy('id')->chunkById(200, function ($messages) use (&$finalized): void {
            foreach ($messages as $candidate) {
                $finalized += DB::transaction(function () use ($candidate): int {
                    // ZÁROLVA és ÚJRA ellenőrizve: a futás közben az ütemező vagy egy másik
                    // példány már lezárhatta — akkor nem írunk, és eseményt sem duplikálunk.
                    $message = Message::query()->whereKey($candidate->getKey())->where('status', 'deferred')->lockForUpdate()->first();

                    if ($message === null) {
                        return 0;
                    }

                    // Modellen át: a `updated` hook így a csatolmány-bájtokat is törli.
                    $message->forceFill([
                        'status' => 'failed',
                        'next_attempt_at' => null,
                        'render_variables' => null,
                    ])->save();

                    $delivered = (array) ($message->options['delivered_recipients'] ?? []);

                    foreach (array_diff((array) $message->recipients, $delivered) as $recipient) {
                        MessageEvent::create([
                            'message_uuid' => $message->uuid,
                            'type' => 'failed',
                            'recipient' => $recipient,
                            'channel' => $message->channel,
                            'reason' => $message->reason,
                            'tags' => $message->tags,
                            'variables' => $message->echoedVariables(),
                            'payload' => [
                                'reason' => $message->reason,
                                'attempt' => (int) $message->attempts,
                                'finalized' => 'stuck_deferred',
                            ],
                        ]);
                    }

                    return 1;
                });
            }
        });

        return $finalized;
    }
}
