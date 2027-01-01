<?php

declare(strict_types=1);

namespace App\Modules\Audience\Services;

use App\Modules\Audience\Enums\OptInMailResult;
use App\Modules\Audience\Models\Contact;
use App\Modules\Audience\Models\ContactList;
use App\Modules\Consent\Models\Consent;
use App\Modules\Consent\Models\ConsentEvent;
use App\Modules\Suppression\Models\Suppression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A MEGERŐSÍTŐ LEVÉL ÚJRAKÜLDÉSE (v1.12 · 3. csomag, D322–D325).
 *
 * KI KAPHAT ÚJRA LEVELET: akinek a kérése a MI űrlapunkról jött, friss, és még nem döntött. Az
 * importált címnek nincs saját kérése — neki „megerősítő" levelet küldeni kéretlen levél lenne.
 *
 * MELYIK LISTÁRA: amelyiket az érintett az űrlapon KÉRTE (a `requested` esemény rögzíti), és csak ha
 * a tagsága ott még függő. A kontakt többi függő tagságát import vagy journey is írhatta; egy arra
 * szóló link olyan listára iratná fel, amit sosem kért.
 *
 * NINCS AUTOMATIKUS újraküldés: a plafon épp az idegen címmel való visszaélést fogja meg, és egy
 * ütemezett újraküldés a bombázást másnap a mi nevünkben folytatná. Ember indítja, ugyanazzal a
 * címenkénti plafonnal (`OptInMailer`).
 */
final class OptInResender
{
    /** Ennél régebbi kérésre nem küldünk: a hozzájárulási szándék elavult (új beiratkozás kell). */
    public const MAX_REQUEST_AGE_DAYS = 30;

    /** Egy kattintás legfeljebb ennyi KÍSÉRLET (sikeres vagy sem); a maradékot az oldal kiírja. */
    public const BATCH = 100;

    /** Ennyi egymást követő kapu-elutasítás után a köteg megáll: a hiba közös (pl. hitelesítetlen domain). */
    private const MAX_REJECTIONS = 5;

    /** Ennyi percen belül kiment levél után nem megy újabb (dupla kattintás, párhuzamos kezelők). */
    private const COOLDOWN_MINUTES = 1;

    public function __construct(private readonly OptInMailer $mailer) {}

    public function eligible(Contact $contact): bool
    {
        $consent = $this->consentOf($contact)->first();

        return $consent !== null && $this->requestedList($contact, $consent) !== false;
    }

    /** A levél nélkül maradt, újraküldhető kérések száma. */
    public function missedCount(): int
    {
        return $this->missed()->count();
    }

    /** @param bool $onlyMissed kötegben: a zár alatt is jelölt legyen (egy másik futás közben elküldhette) */
    public function resend(Contact $contact, bool $onlyMissed = false): OptInMailResult
    {
        return DB::transaction(function () use ($contact, $onlyMissed): OptInMailResult {
            // A consent SORA zárolva: a közben megerősített vagy visszavont kérésre nem megy levél, és
            // két egyszerre indított újraküldés sorban fut.
            $consent = $this->consentOf($contact)->lockForUpdate()->first();
            $contact->refresh();

            if ($consent === null || ($onlyMissed && $consent->confirmation_missed_at === null)) {
                return OptInMailResult::NotEligible;
            }

            $list = $this->requestedList($contact, $consent);

            if ($list === false) {
                return OptInMailResult::NotEligible;
            }

            if ($consent->confirmation_sent_at?->gt(now()->subMinutes(self::COOLDOWN_MINUTES))) {
                return OptInMailResult::AlreadySent;
            }

            // A duplázást a sorzár és a várakozás zárja ki, ezért a kulcs kísérletenként egyedi.
            return $this->mailer->send($contact, $list, $consent, 'resend|'.$consent->uuid.'|'.now()->getTimestampMs());
        });
    }

    /**
     * A jelölt (levél nélkül maradt) kérések újraküldése, a legrégebben próbálttal kezdve.
     *
     * @return array{sent: int, failed: int, remaining: int}
     */
    public function resendMissed(int $batch = self::BATCH): array
    {
        $sent = 0;
        $failed = 0;
        $rejections = 0;

        foreach ($this->missed()->orderBy('updated_at')->orderBy('id')->limit($batch)->get(['id', 'email_hash']) as $consent) {
            $contact = Contact::query()->where('email_hash', $consent->email_hash)->first();
            $result = null;

            if ($contact !== null) {
                try {
                    $result = $this->resend($contact, onlyMissed: true);
                } catch (Throwable $e) {
                    // A kivétel szövege címet hordozhat: csak az osztálya kerül a naplóba.
                    Log::warning('A megerősítő levél újraküldése egy kontaktnál elbukott.', ['contact' => $contact->uuid, 'exception' => $e::class]);
                }
            }

            if ($result?->delivered()) {
                $sent++;
                $rejections = 0;

                continue;
            }

            $failed++;
            // A sikertelen a sor VÉGÉRE kerül, hogy ne szorítsa ki a küldhetőket (esemény és audit nélkül).
            Consent::query()->whereKey($consent->getKey())->toBase()->update(['updated_at' => now()]);

            $shared = $result === OptInMailResult::Rejected || $result === OptInMailResult::NoSender;
            $rejections = $shared ? $rejections + 1 : 0;

            if ($rejections >= self::MAX_REJECTIONS) {
                break;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'remaining' => $this->missedCount()];
    }

    /** @return Builder<Consent> */
    private function missed(): Builder
    {
        return $this->pending()
            ->whereNotNull('confirmation_missed_at')
            // A kérés maga is friss: a jelölő legfeljebb az első kimaradáskor íródott.
            ->where('confirmation_missed_at', '>=', now()->subDays(self::MAX_REQUEST_AGE_DAYS))
            ->whereIn('email_hash', Contact::query()->where('status', 'pending')->select('email_hash'))
            ->whereNotIn('email_hash', Suppression::query()
                ->whereNotNull('email_hash')
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->select('email_hash'));
    }

    /** @return Builder<Consent> a kontakt függő marketing-consentje */
    private function consentOf(Contact $contact): Builder
    {
        return $this->pending()->where('email_hash', $contact->email_hash);
    }

    /** @return Builder<Consent> függő marketing-consent; a törölt érintett (üres című) sora nem számít */
    private function pending(): Builder
    {
        return Consent::query()
            ->where('channel', 'marketing')
            ->where('status', 'pending')
            ->whereNull('revoked_at')
            ->where('email', '<>', '');
    }

    /**
     * Az érintett által KÉRT lista; `null`, ha az űrlap listához nem kötött; `false`, ha nem jár levél.
     */
    private function requestedList(Contact $contact, Consent $consent): ContactList|null|false
    {
        if ((string) $contact->status !== 'pending' || $this->suppressed($contact)) {
            return false;
        }

        $request = ConsentEvent::query()
            ->where('email_hash', $consent->email_hash)
            ->where('consent_id', $consent->getKey())
            ->where('type', 'requested')
            ->where('source', 'form')
            ->where('occurred_at', '>=', now()->subDays(self::MAX_REQUEST_AGE_DAYS))
            ->orderByDesc('id')
            ->first();

        // A v1.12 előtti kérés nem rögzítette a listát: nem találgatunk.
        if ($request === null || ! array_key_exists('list', (array) $request->payload)) {
            return false;
        }

        $uuid = $request->payload['list'];

        if ($uuid === null) {
            return null;
        }

        return $contact->lists()->wherePivot('status', 'pending')->where('contact_lists.uuid', $uuid)->first() ?? false;
    }

    /** Cím VAGY hash szerint: a redaktált sorban csak a hash él, pepper-váltás után csak a cím egyezik. */
    private function suppressed(Contact $contact): bool
    {
        return Suppression::query()->where(fn (Builder $query) => $query
            ->where('email', (string) $contact->email)->orWhere('email_hash', (string) $contact->email_hash))->get()
            ->contains(fn (Suppression $suppression) => $suppression->isActive());
    }
}
