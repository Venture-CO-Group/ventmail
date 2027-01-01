<?php

declare(strict_types=1);

namespace App\Modules\Audience\Enums;

/** Mi lett a megerősítő levéllel (v1.12 · 3. csomag). */
enum OptInMailResult: string
{
    case Sent = 'sent';
    /** Ugyanez a levél már kiment (idempotens visszajátszás): új nem keletkezett. */
    case AlreadySent = 'already_sent';
    /** A címenkénti napi plafon (D117, D123). */
    case Capped = 'capped';
    /** A PreSendGate elutasította (pl. hitelesítetlen feladó-domain). */
    case Rejected = 'rejected';
    /** Nincs beállított feladó. */
    case NoSender = 'no_sender';
    /** Nem jár neki megerősítő levél (nincs friss, saját kérése; már megerősítette; tiltott cím). */
    case NotEligible = 'not_eligible';

    /** A címzettnél van-e (friss) levél. */
    public function delivered(): bool
    {
        return $this === self::Sent || $this === self::AlreadySent;
    }
}
