<?php

declare(strict_types=1);

namespace App\Modules\Audience\Actions;

use App\Modules\Audience\Data\FormSubmission;
use App\Modules\Audience\Models\Contact;
use App\Modules\Audience\Models\Form;
use App\Modules\Audience\Services\OptInMailer;
use App\Modules\Consent\Services\ConsentRecorder;
use App\Modules\Journey\Enums\TriggerType;
use App\Modules\Journey\Services\JourneyTrigger;
use App\Modules\Sending\Contracts\AddressRiskScorer;
use App\Modules\Sending\Services\DomainNormalizer;
use App\Modules\Suppression\Models\Suppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ŰRLAP-BEIRATKOZÁS (50., 54. kritérium) — a double opt-in első lépése.
 *
 * ## A bot-szűrés két rétege, és miért nem CAPTCHA
 *
 * A CAPTCHA a valódi beiratkozók egy részét elveszíti — mobilon különösen. A honeypot +
 * time-trap páros a látogató számára LÁTHATATLAN, és a bot-forgalom nagy részét kifogja:
 *
 *  - **honeypot**: egy CSS-sel elrejtett mező, aminek a NEVE űrlaponként más. Az ember nem
 *    látja, tehát nem tölti ki; a bot minden mezőt kitölt. A generált név azért kell, mert
 *    egy állandó, kitalálható név (`website`) néhány hét alatt bekerül a bot-keretrendszerek
 *    kihagyási listájába;
 *  - **time-trap**: az ember kitöltése másodpercekben mérhető, a boté milliszekundumokban. A
 *    küszöb alatti beküldés eldobva.
 *
 * A BOTOT CSENDBEN dobjuk el, és a válasz UGYANAZ, mint a sikeres beküldésnél. Ha
 * megmondanánk, hogy „bot vagy", a következő próbálkozás megkerülné a csapdát — a
 * visszajelzés itt a támadót tanítja, nem a felhasználót.
 *
 * ## Ami NEM történik meg
 *
 * A beküldés SOHA nem ad `confirmed` consentet, és NINCS kapcsoló, amivel adhatna. Volt egy
 * `double_opt_in = false` ág, és a review megmérte, mit jelentett: az űrlap-beküldés
 * azonnal jogalapot teremtett, megerősítő link nélkül — vagyis a golden rule 4 egy tenant
 * által átkapcsolható booleanná vált, ADR nélkül.
 *
 * A kontakt `pending`, a consent `pending`, és a marketing addig NEM megy ki — ezt a
 * PreSendGate 3. kapuja érvényesíti, nem ez az action.
 */
final class SubmitForm
{
    public function __construct(
        private readonly ConsentRecorder $consent,
        private readonly OptInMailer $mailer,
        private readonly AddressRiskScorer $risk,
        private readonly JourneyTrigger $journeys,
    ) {}

    public function __invoke(Form $form, FormSubmission $submission): bool
    {
        if (! $form->active) {
            return false;
        }

        // 1. HONEYPOT — kitöltött csapda: bot.
        if (trim((string) $submission->honeypot) !== '') {
            $this->rejectedAsBot($form, 'honeypot');

            return true;
        }

        // 2. TIME-TRAP — túl gyors beküldés: bot.
        if ($submission->elapsedSeconds !== null && $submission->elapsedSeconds < $form->min_seconds) {
            $this->rejectedAsBot($form, 'time_trap');

            return true;
        }

        $email = DomainNormalizer::listKey(trim($submission->email));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        // 3. CÍMELLENŐRZÉS (A5) — a kockázatos cím nem kerül a listára.
        //
        // Nem a kényelemért: egy spam-trap vagy eldobható cím a listán a KÉZBESÍTHETŐSÉGET
        // rontja, és a kárt minden más ügyfél is fizeti a közös IP-n. A küszöb ugyanaz,
        // amit a 6. kapu használ.
        $risk = $this->risk->riskFor($email);

        if ($risk >= (float) config('sending.validation.risk_threshold', 0.9)) {
            // A CÍM nem kerül a naplóba: egy bot-özön különben idegen címekkel tömné meg.
            Log::info('Űrlap-beiratkozás elutasítva címellenőrzés miatt.', [
                'form' => $form->uuid,
                'risk' => $risk,
            ]);

            return true;
        }

        // 4. A SUPPRESSION-LISTA erősebb, mint az űrlap.
        //
        // Aki leiratkozott vagy panaszt tett, azt egy új űrlap-beküldés NEM hozza vissza —
        // különben a leiratkozás megkerülhető lenne azzal, hogy a címet valaki más
        // (vagy egy bot) újra beírja. A sor törlése operátori művelet.
        if ($this->isSuppressed($email)) {
            return true;
        }

        DB::transaction(function () use ($form, $submission, $email): void {
            $contact = Contact::query()->firstOrNew(['email' => $email]);

            // v1.1 · a FORRÁS csak új kontaktnál íródik: egy importált cím későbbi űrlap-
            // beküldése nem írja át, honnan érkezett eredetileg.
            if (! $contact->exists) {
                $contact->source = 'form';
            }

            // LÉTEZŐ KONTAKTNÁL CSAK AZ ÜRES MEZŐK töltődnek (review S4). A nyilvános űrlapot BÁRKI
            // beküldheti bármely címmel: ha felülírhatná a nevet és az attribútumokat, egy idegen
            // átírhatná egy megerősített feliratkozó adatait (hamis perszonalizáció, szegmens-
            // manipuláció). A saját adat módosítása a preference center tokenes útja.
            foreach (['first_name' => $submission->firstName, 'last_name' => $submission->lastName] as $field => $value) {
                if ($value !== null && $value !== '' && ($contact->{$field} === null || $contact->{$field} === '')) {
                    $contact->{$field} = $value;
                }
            }

            // Az attribútumok közül csak a HIÁNYZÓ kulcsok kerülnek be: a meglévő érték marad.
            $existing = (array) $contact->attributes;
            $contact->attributes = $existing + array_filter(
                $submission->attributes,
                static fn ($value): bool => $value !== null && $value !== '',
            );

            // A `pending` CSAK ÚJ kontaktnál (review N-c): a létező kontakt állapotát — legyen az
            // `subscribed`, `unsubscribed` vagy `bounced` — egy idegen beküldése nem írja át. A
            // feliratkozás megerősítése a levélben lévő linkből történik, nem az űrlapból.
            if (! $contact->exists) {
                $contact->status = 'pending';
            }
            $contact->save();

            // A LISTATAGSÁG csak ha még nincs: a meglévő (akár megerősített) tagságot egy idegen
            // beküldése nem írja vissza `pending`-re (ezzel a marketing a címzettnek leállna).
            if ($form->contact_list_id !== null && ! $contact->lists()->whereKey($form->contact_list_id)->exists()) {
                $contact->lists()->attach($form->contact_list_id, ['status' => 'pending', 'subscribed_at' => null]);
            }

            $consent = $this->consent->request(
                email: $email,
                channel: 'marketing',
                source: 'form',
                ip: $submission->ip,
                userAgent: $submission->userAgent,
                policyVersion: $form->policy_version,
                // A BIZONYÍTÉKBA az kerül, amit a FELHASZNÁLÓ LÁTOTT — nem egy belső kód.
                // Egy hatósági kérdésre a „consent=true" semmit nem ér; a szöveg mindent.
                formText: $form->consent_text,
                // MELYIK listára kérte: az újraküldés csak erre szólhat (D324) — a tagságok közt később
                // import vagy journey által felvett lista is lehet, amit az érintett nem kért.
                requestPayload: ['list' => $form->list?->uuid],
            );

            // NINCS egyszeres opt-in ág. A megerősítés KIZÁRÓLAG a levélben lévő linkből
            // történhet (golden rule 4) — a `ConsentRecorder::confirm()` ezen kívül
            // egyszeri használatra kötött és visszavont consentet nem támaszt fel.
            //
            // A kulcs az űrlapból, a címből és az órából áll: a dupla beküldés nem küld két levelet.
            $this->mailer->send($contact, $form->list, $consent, $form->uuid.'|'.$email.'|'.now()->format('YmdH'));
        });

        /*
         | JOURNEY-TRIGGER (B3 · 69. kritérium) — a TRANZAKCIÓ UTÁN.
         |
         | Nem a tranzakción belül: a beléptetés levelet küldhet (a journey első lépése),
         | és egy még nem commitolt kontaktra hivatkozó levél a worker oldalán „nem
         | találom" hibába futna. Ugyanaz az `afterCommit`-gondolat, mint az indexelő jobnál.
         |
         | A `form_signup` trigger a MI rendszerünkből jön, tehát a forrás bizonyított — a
         | 71. kritérium hamisítható-trigger szabálya (megerősített consent) ide nem
         | vonatkozik. A journey első levele viszont a PreSendGate 3. kapuján megy át, ami a
         | `pending` consenttel elutasít: a beléptetés megtörténik, a marketing levél nem
         | megy ki, amíg a címzett nem erősít meg.
         */
        $this->journeys->fire(TriggerType::FormSignup, $email, [
            'form' => (string) $form->uuid,
            'list' => $form->contact_list_id === null ? null : (string) $form->list?->uuid,
        ]);

        return true;
    }

    private function isSuppressed(string $email): bool
    {
        return Suppression::query()
            ->where('email', $email)
            ->get()
            ->contains(fn (Suppression $suppression) => $suppression->isActive());
    }

    private function rejectedAsBot(Form $form, string $reason): void
    {
        // NEM PII: az űrlap azonosítója és a szűrés oka. A cím szándékosan nem kerül bele —
        // egy bot-özön különben a naplót tömné meg idegen címekkel.
        Log::info('Űrlap-beküldés bot-szűrőn elakadt.', ['form' => $form->uuid, 'reason' => $reason]);
    }
}
