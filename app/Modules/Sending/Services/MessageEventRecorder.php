<?php

declare(strict_types=1);

namespace App\Modules\Sending\Services;

use App\Modules\Audit\Services\KeyedHash;
use App\Modules\Events\Models\MessageEvent;
use App\Modules\Sending\Models\Message;

/**
 * Az üzenet-események EGYETLEN írója a küldési úton.
 *
 * A dispatcher és a `messages:finalize-stuck-deferred` ugyanezen át ír: a küldő app
 * webhook-feldolgozója nem kaphat két különböző alakú `failed` eseményt attól függően,
 * hogy melyik út zárta le a levelet. Driver-t NEM birtokol (GateBypassGuard).
 */
final class MessageEventRecorder
{
    /**
     * A címzettenkénti esemény-írás.
     *
     * A naplóba SOHA nem kerül kirenderelt levéltörzs — csak a LENYOMATA. Egy 90 napig élő
     * eseménytáblában a törzs jelszó-visszaállító linket és magic-link tokent hordozna, és
     * ugyanezt a payloadot küldi ki az A3 webhook harmadik félnek is. A reprodukcióhoz a
     * lenyomat + a kanonikus törzs (a `messages` soron) elég.
     *
     * @param  array<string, array{html: ?string, text: ?string}>  $rendered
     * @param  array<string, mixed>  $payload
     * @param  list<string>|null  $recipients  csak ezekre — `null` esetén mindenkire
     */
    public function record(Message $message, string $type, array $rendered = [], array $payload = [], ?array $recipients = null): void
    {
        $shared = $message->echoedVariables();

        // MINDEN címzett kap eseményt: egyetlen sor batch esetén 999 címzettről nem tudna
        // semmit az A3 trace és a kézbesítési statisztika.
        foreach ($recipients ?? $message->recipients as $recipient) {
            $body = $rendered[(string) $recipient]['html'] ?? null;

            MessageEvent::create([
                'message_uuid' => $message->uuid,
                'type' => $type,
                'recipient' => $recipient,
                'channel' => $message->channel,
                'reason' => $message->reason,
                'tags' => $message->tags,
                // A `v:*` változók VISSZAJÖNNEK az eseményben és a webhookban (Mailgun-paritás):
                // az integrációk ebből azonosítják a saját rekordjaikat.
                'variables' => $shared,
                'payload' => [
                    ...$payload,
                    // Tartalom helyett LENYOMAT: bizonyítja, hogy melyik törzs ment ki,
                    // de nem őrzi meg a titkokat.
                    // Kulcsolt: a renderelt törzsben `t:variables` (rövid kód) is lehet.
                    'body_sha256' => $body === null ? null : KeyedHash::of('body', $body),
                ],
            ]);
        }
    }
}
