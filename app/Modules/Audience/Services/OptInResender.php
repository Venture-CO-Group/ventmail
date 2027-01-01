<?php

declare(strict_types=1);

namespace App\Modules\Audience\Services;

use App\Modules\Audience\Enums\OptInMailResult;
use App\Modules\Audience\Models\Contact;
use App\Modules\Consent\Models\Consent;
use App\Modules\Consent\Models\ConsentEvent;
use App\Modules\Suppression\Models\Suppression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A MEGERŐSÍTŐ LEVÉL ÚJRAKÜLDÉSE (v1.12 · 3. csomag, D322–D324).
 *
 * KI KAPHAT ÚJRA LEVELET: akinek a kérése a MI űrlapunkról jött, friss, és még nem döntött. Az
 * importált címnek nincs saját kérése — neki „megerősítő" levelet küldeni kéretlen levél lenne.
 *
 * NINCS AUTOMATIKUS újraküldés: a plafon épp az idegen címmel való visszaélést fogja meg, és egy
 * ütemezett újraküldés a bombázást másnap a mi nevünkben folytatná. Ember indítja, ugyanazzal a
 * címenkénti plafonnal (`OptInMailer`).
 */
final class OptInResender
{
    /** Ennél régebbi kérésre nem küldünk: a hozzájárulási szándék elavult (új beiratkozás kell). */
    public const MAX_REQUEST_AGE_DAYS = 30;

    /** Egy kérésben legfeljebb ennyi levél indul; a maradékot az oldal kiírja. */
    public const BATCH = 100;

    /** Egy kérésben legfeljebb ennyi jelölt sort nézünk meg (a plafonon lévők nem foglalhatják el a keretet). */
    private const SCAN = 500;

    public function __construct(private readonly OptInMailer $mailer) {}

    public function eligible(Contact $contact): bool
    {
        return (string) $contact->status === 'pending'
            && $this->pending()->where('email_hash', $contact->email_hash)->exists()
            && ! $this->suppressed((string) $contact->email);
    }

    /** A levél nélkül maradt, újraküldhető kérések száma. */
    public function missedCount(): int
    {
        return $this->missed()->count();
    }

    public function resend(Contact $contact): OptInMailResult
    {
        return DB::transaction(function () use ($contact): OptInMailResult {
            // A consent SORA zárolva: a közben megerősített vagy visszavont kérésre nem megy levél, és
            // két egyszerre indított újraküldés sorban fut.
            $consent = Consent::query()
                ->where('email_hash', $contact->email_hash)
                ->where('channel', 'marketing')
                ->lockForUpdate()
                ->first();

            if ($consent === null || ! $this->eligible($contact)) {
                return OptInMailResult::NotEligible;
            }

            // A token EGY listára szól: a legutóbb kért, még meg nem erősített listára.
            $list = $contact->lists()->wherePivot('status', 'pending')->orderByPivot('created_at', 'desc')->first();

            return $this->mailer->send($contact, $list, $consent, 'resend|'.$consent->uuid.'|'.now()->format('YmdHi'));
        });
    }

    /**
     * A jelölt (levél nélkül maradt) kérések újraküldése, a legrégebbivel kezdve.
     *
     * @return array{sent: int, failed: int, remaining: int}
     */
    public function resendMissed(int $batch = self::BATCH): array
    {
        $sent = 0;
        $failed = 0;

        foreach ($this->missed()->orderBy('confirmation_missed_at')->orderBy('id')->limit(self::SCAN)->pluck('email_hash') as $hash) {
            if ($sent >= $batch) {
                break;
            }

            $contact = Contact::query()->where('email_hash', $hash)->first();

            if ($contact === null) {
                continue;
            }

            try {
                $this->resend($contact)->delivered() ? $sent++ : $failed++;
            } catch (Throwable $e) {
                // A kivétel szövege címet hordozhat: csak az osztálya kerül a naplóba.
                Log::warning('A megerősítő levél újraküldése egy kontaktnál elbukott.', ['contact' => $contact->uuid, 'exception' => $e::class]);
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'remaining' => $this->missedCount()];
    }

    /** @return Builder<Consent> */
    private function missed(): Builder
    {
        return $this->pending()
            ->whereNotNull('confirmation_missed_at')
            ->whereIn('email_hash', Contact::query()->where('status', 'pending')->select('email_hash'));
    }

    /** @return Builder<Consent> függő, friss és űrlapról kért marketing-consent */
    private function pending(): Builder
    {
        return Consent::query()
            ->where('channel', 'marketing')
            ->where('status', 'pending')
            ->whereNull('revoked_at')
            ->whereIn('id', ConsentEvent::query()
                ->where('type', 'requested')
                ->where('source', 'form')
                ->where('occurred_at', '>=', now()->subDays(self::MAX_REQUEST_AGE_DAYS))
                ->select('consent_id'));
    }

    private function suppressed(string $email): bool
    {
        return Suppression::query()->where('email', $email)->get()
            ->contains(fn (Suppression $suppression) => $suppression->isActive());
    }
}
