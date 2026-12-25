<?php

declare(strict_types=1);

namespace App\Modules\Identity\Exceptions;

use RuntimeException;

/** A ventSSO címtár most nem használható (nincs bekötve, hálózat, 5xx, 429, token). Újrapróbálható. */
final class SsoDirectoryUnavailable extends RuntimeException {}
