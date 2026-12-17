<?php

declare(strict_types=1);

namespace App\Modules\Sending\Actions;

use App\Modules\Events\Models\MessageEvent;
use App\Modules\Logs\Models\SmtpTransaction;
use App\Modules\Logs\Services\SmtpTranscriptRedactor;
use App\Modules\Sending\Data\BounceClass;
use App\Modules\Sending\Models\DeliveryAttempt;
use App\Modules\Sending\Models\Message;
use App\Modules\Sending\Services\BounceClassifier;
use App\Modules\Suppression\Services\SuppressionStore;

/**
 * A fogadó válaszának feldolgozása (20. kritérium).
 *
 * Ez köti össze a bounce-osztályozót a VALÓSÁGGAL: az osztály nem önmagáért van, hanem
 * azért, hogy a hard bounce AZONNAL suppression-listára kerüljön (minden további küldés a
 * reputációt rombolja), a soft viszont csak N sikertelen próba után — különben egy nyaraló
 * ügyfél telített postafiókja miatt véglegesen elveszítenénk a címzettet.
 *
 * A hívók: a küldési út (szinkron 5xx/4xx) és az A3 webhook-feldolgozó (aszinkron bounce).
 */
final class RecordDeliveryOutcome
{
    public function __construct(
        private readonly BounceClassifier $classifier,
        private readonly SmtpTranscriptRedactor $redactor,
    ) {}

    /**
     * @param  list<array{direction: string, line: string}>  $transcript
     */
    public function __invoke(
        Message $message,
        string $recipient,
        int $code,
        string $response,
        ?string $enhanced = null,
        array $transcript = [],
    ): BounceClass {
        $class = $this->classifier->classify($code, $response, $enhanced);

        // A FOGADÓ VÁLASZA a trace-be is bekerül: ez az a sor, amit a support megnéz,
        // amikor az ügyfél azt írja, „nem jött meg". A `lines` a valódi SMTP-párbeszédnél
        // telik meg; API-alapú MTA-nál (Postal HTTP) a kód és a szöveg az, amink van.
        //
        // A párbeszéd REDAKTÁLVA kerül be: az `AUTH` sor base64-je maga a jelszó.
        SmtpTransaction::create([
            'message_uuid' => $message->uuid,
            'recipient' => $recipient,
            'ip_address_id' => $message->ip_address_id,
            'response_code' => $code,
            'enhanced_code' => $enhanced,
            'response_text' => $response,
            'lines' => $this->redactor->redact($transcript),
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        DeliveryAttempt::create([
            'message_uuid' => $message->uuid,
            'recipient' => $recipient,
            'attempt' => (int) $message->attempts,
            'code' => $code,
            'enhanced_code' => $enhanced,
            'response' => $response,
            'classification' => $class->value,
            'ip_address_id' => $message->ip_address_id,
        ]);

        MessageEvent::create([
            'message_uuid' => $message->uuid,
            'type' => $code >= 500 ? 'bounced' : 'deferred',
            'recipient' => $recipient,
            'channel' => $message->channel,
            'reason' => $class->value,
            'tags' => $message->tags,
            'variables' => $message->echoedVariables(),
            // A fogadó szövege NEM megy az eseménybe: az A3 webhook harmadik félnek küldi
            // ki, és a bounce-szöveg gyakran az eredeti tárgyat is tartalmazza.
            'payload' => ['code' => $code, 'enhanced_code' => $enhanced, 'classification' => $class->value],
        ]);

        if ($class->suppressesImmediately()) {
            $this->suppress($recipient, $class);

            return $class;
        }

        // Soft: N sikertelen próba után már nem a fogadó ideiglenes baja, hanem a cím
        // halott. A számlálás a kísérletekből jön, nem a memóriából — és csak az ablakon belül
        // (`sending.soft_bounce.suppression_days`): a lejárt soft tiltás után a régi próbák nem
        // tiltják újra a címet az első új soft bounce-ra.
        $softAttempts = DeliveryAttempt::query()
            ->where('recipient', $recipient)
            ->whereIn('classification', [BounceClass::Soft->value, BounceClass::MailboxFull->value])
            ->where('created_at', '>', now()->subDays((int) config('sending.soft_bounce.suppression_days')))
            ->count();

        if ($softAttempts >= (int) config('sending.soft_bounce.limit')) {
            $this->suppress($recipient, $class);
        }

        return $class;
    }

    private function suppress(string $recipient, BounceClass $class): void
    {
        // A KÖZÖS írási ponton, `bounce` okkal (D206): így a tiltás a Bounce-ok listáján
        // látszik, és a ragadós/monoton szabályok erre az útra is érvényesek.
        app(SuppressionStore::class)->recordBounce($recipient, $class === BounceClass::Hard);
    }
}
