<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Data\SsoRecipient;
use App\Modules\Identity\Exceptions\SsoDirectoryUnavailable;

/**
 * Az alapértelmezett meghajtó (`HUB_MESSAGES_DIRECTORY=none`): senkit nem old fel, és ezt
 * ÁTMENETI hibaként mondja — a ventHub újrapróbál, de levél nem megy ki, amíg egy ember a
 * ventSSO-kulcsot be nem köti.
 */
final class NullSsoDirectory implements SsoDirectory
{
    public function resolve(string $organizationId, string $subject): ?SsoRecipient
    {
        throw new SsoDirectoryUnavailable('A ventSSO címtár nincs bekötve (HUB_MESSAGES_DIRECTORY=none).');
    }
}
