<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Data\SsoRecipient;
use App\Modules\Identity\Exceptions\SsoDirectoryUnavailable;

/**
 * Egy ventSSO alany (`sub`) feloldása levélcímmé és nyelvvé — a ventHub értesítő leveleihez.
 *
 * A ventMail az identitás gazdája NEM (golden rule 1): itt csak OLVASUNK a ventSSO-ból, semmit
 * nem tárolunk. A hívó (ventHub) címet soha nem lát és nem küld.
 */
interface SsoDirectory
{
    /**
     * A címzett, ha az alany a szervezet AKTÍV tagja, a fiókja él, és a címe megerősített;
     * különben `null`. A `null` okát a hívó nem tudja meg (nincs ilyen ember / nem tag / tiltott /
     * nem megerősített cím — mind ugyanaz), így a végpont nem lesz létezés-orákulum.
     *
     * @throws SsoDirectoryUnavailable ha a ventSSO most nem válaszolt használhatóan (újrapróbálható)
     */
    public function resolve(string $organizationId, string $subject): ?SsoRecipient;
}
