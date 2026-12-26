<?php

declare(strict_types=1);

namespace App\Modules\Identity\Data;

/** Egy feloldott ventSSO alany: a cím és a nyelv (a `locale` a ventSSO profiljából, null is lehet). */
final readonly class SsoRecipient
{
    public function __construct(
        public string $email,
        public ?string $locale,
    ) {}
}
