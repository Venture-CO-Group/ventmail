<?php

declare(strict_types=1);

namespace App\Modules\Identity\Testing;

use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Data\SsoRecipient;
use App\Modules\Identity\Exceptions\SsoDirectoryUnavailable;

/** Tesztelő címtár: `org|sub` → címzett. A kontraktus ugyanaz, mint a HTTP-meghajtóé. */
final class FakeSsoDirectory implements SsoDirectory
{
    /** @var array<string, SsoRecipient> */
    private array $people = [];

    public bool $unavailable = false;

    /** @var list<array{0: string, 1: string}> */
    public array $lookups = [];

    public function add(string $organizationId, string $subject, string $email, ?string $locale = null): self
    {
        $this->people[$organizationId.'|'.$subject] = new SsoRecipient($email, $locale);

        return $this;
    }

    public function resolve(string $organizationId, string $subject): ?SsoRecipient
    {
        $this->lookups[] = [$organizationId, $subject];

        if ($this->unavailable) {
            throw new SsoDirectoryUnavailable('fake: unavailable');
        }

        return $this->people[$organizationId.'|'.$subject] ?? null;
    }
}
