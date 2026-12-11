<?php

declare(strict_types=1);

namespace App\Modules\Sending\Services;

/**
 * Visszalépés a halasztott (4xx) kézbesítésnél (19. kritérium).
 *
 * Exponenciális, felső korláttal. A korlát nélkül a sor sosem ürülne ki; a korlátozatlan
 * ÚJRAPRÓBÁLÁS nélkül viszont egy greylistelt levél SOSEM érkezne meg — a greylist épp
 * arra épül, hogy a legitim küldő újrapróbál.
 */
final class RetryPolicy
{
    private const BASE_SECONDS = 60;

    private const MAX_SECONDS = 21_600; // 6 óra

    private const MAX_ATTEMPTS = 8;

    /** A halasztás teljes felső határa (spec 7.: „max 72ó"). */
    private const MAX_AGE_HOURS = 72;

    public function delaySeconds(int $attempt): int
    {
        $delay = self::BASE_SECONDS * (2 ** max(0, $attempt - 1));

        return (int) min($delay, self::MAX_SECONDS);
    }

    public function maxDelaySeconds(): int
    {
        return self::MAX_SECONDS;
    }

    public function maxAttempts(): int
    {
        return self::MAX_ATTEMPTS;
    }

    public function shouldGiveUp(int $attempt): bool
    {
        return $attempt > self::MAX_ATTEMPTS;
    }

    /**
     * Túllépte-e a levél a halasztás teljes időkeretét? A kimerült napi keret miatti
     * következő-napos ütemnél a próbaszám-plafon önmagában napokig engedné a várakozást.
     */
    public function tooOld(?\DateTimeInterface $createdAt): bool
    {
        return $createdAt !== null && $createdAt <= now()->subHours(self::MAX_AGE_HOURS);
    }
}
