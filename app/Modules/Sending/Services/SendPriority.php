<?php

declare(strict_types=1);

namespace App\Modules\Sending\Services;

use App\Modules\Sending\Enums\Channel;
use App\Modules\Sending\Models\Message;
use App\Modules\Tenancy\Models\Workspace;

/**
 * Prioritásos-e egy levél a küldő IP napi keretére nézve (B1, 2026-12-11 incidens).
 *
 * Élesben egyetlen tranzakciós IP volt 50/nap kerettel, és egy ügyfél riasztás-áradata
 * reggelre elfogyasztotta: a ventSSO belépő-levelei órákig `NO_SENDING_IP`-vel álltak. A
 * Horizon-sorok prioritása (spec 7.) itt nem segít — a szűk erőforrás nem a worker, hanem
 * a NAPI IP-KERET, amit a korábban érkező levél visz el.
 *
 * A döntés: a keret egy fenntartott szelete (`sending.priority.reserve_percent`) csak a
 * prioritásos forgalomé. Prioritásos = TRANZAKCIÓS csatorna ÉS a `sending.priority.workspaces`
 * listán lévő tenant. A csatorna önmagában kevés: a családi appok és az ügyfelek riasztásai
 * egyaránt `transactional`-lal küldenek.
 */
final class SendPriority
{
    /** @var array<int, string|null> workspace_id → slug, futáson belüli gyorsítótár */
    private array $slugs = [];

    public function isPriority(Message $message): bool
    {
        if (Channel::tryFrom((string) $message->channel) !== Channel::Transactional) {
            return false;
        }

        $workspaces = (array) config('sending.priority.workspaces', []);

        if ($workspaces === [] || $message->workspace_id === null) {
            return false;
        }

        $slug = $this->slugOf((int) $message->workspace_id);

        return $slug !== null && in_array(strtolower($slug), $workspaces, true);
    }

    /**
     * A nem prioritásos forgalom napi plafonja egy IP-n: a keret mínusz a fenntartott
     * szelet. A fenntartás LEFELÉ kerekít, így kis keretnél (1–3) a többi forgalom sem áll
     * le teljesen.
     */
    public function capFor(int $dailyLimit, bool $priority): int
    {
        if ($priority) {
            return $dailyLimit;
        }

        return $dailyLimit - $this->reservedOf($dailyLimit);
    }

    public function reservedOf(int $dailyLimit): int
    {
        $percent = (int) config('sending.priority.reserve_percent', 0);

        return intdiv(max(0, $dailyLimit) * max(0, min(100, $percent)), 100);
    }

    private function slugOf(int $workspaceId): ?string
    {
        if (! array_key_exists($workspaceId, $this->slugs)) {
            $this->slugs[$workspaceId] = Workspace::query()->whereKey($workspaceId)->value('slug');
        }

        return $this->slugs[$workspaceId];
    }
}
