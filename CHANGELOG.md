# Changelog — ventMail

Formátum: [Keep a Changelog](https://keepachangelog.com/hu/1.1.0/). Verziózás: a kiadás tagje `vMAJOR.MINOR.PATCH`.
A részletes döntési nyomvonal: `docs/plans/v1.1.md` (D1–D300).

## [Unreleased]

### Fixed
- **OpenAPI:** az `ErrorCode` felsorolja az `IDEMPOTENCY_KEY_RESERVED` kódot, a `GET /v1/templates` pedig a lapozást (`limit`, `cursor`, `next_cursor`). A szerver működése nem változott.

### Changed
- A nem használt `@venture/sdk` npm-függőség kikerült; a drift-teszt a venture-sdk rögzített kiadását (`v0.5.0`) olvassa.

## [1.12.0] — 2027-01-01 (a tömeges küldés kódoldala)

### Added
- **Workspace-beállítások oldal** (`/settings/workspace`, Beállítások → Workspace; `workspace.manage`): időzóna és postai cím felületről. A postai címet a szerver ellenőrzi (10–300 karakter, legfeljebb 5 sor, a katalógus helyőrző címe, vezérlőkarakter és merge-tag elutasítva); a mentés auditált (`workspace.settings_updated`), a cím értéke nélkül; a sablonok blokk-fája ezért már nem kerül az auditba (a verziótörténet őrzi). A helyőrző címmel már elkészült sablonok lábléce egy kattintással a valódi címre cserélhető (új sablonverzió, a kézzel beírt címek maradnak) — ezzel a D64 miatti kampányindítás-blokk feloldható. A kampány-checklist a hiányzó postai címnél ide linkel. Migráció nincs.

- **Megerősítő levél újraküldése (double opt-in):** a napi plafon (D117, D123), elutasított küldés vagy hiányzó feladó miatt levél nélkül maradt beiratkozás jelölést kap; a Közönség oldalon kötegben, a kontakt adatlapján egyenként küldhető újra, ugyanazzal a plafonnal. Csak friss (30 napon belüli), űrlapról kért, függő hozzájárulásra; importált, megerősített, visszavont vagy tiltólistás címre nem. A link arra a listára szól, amelyet az érintett az űrlapon kért. Auditált, cím nélkül. Migráció: `consents.confirmation_missed_at`, `consents.confirmation_sent_at` + részleges index (expand-only).

- **Aktív sablon jelzése:** a sablonlista és a kampány tartalom-szakasza mutatja, ha egy sablont aktív kampány vagy journey használ, és hogy a felhasználónak írásvédett-e. A szerkesztő a közzétevőknek is jelzi, hogy a módosítás a már élesített küldésekre nem hat; az ilyen sablon törlés-gombja le van tiltva.

### Changed
- **ventTask-meghívó, `recipient`:** a szerződés szövege pontosítva (`docs/integration/manifests/venttask.json`): a meghívott címe az 1.6.1 óta külön sorban áll a gomb fölött, `recipient`-tel és nélküle is, az `intro`-nak már nem kell ismételnie. Új teszt a valódi `/v1/messages` `template=` úton (régi küldő, M8.0 küldő, eltérő `recipient`). A sablon törzse nem változott.

- **Verzió-pin:** az ütemezett kampány (az A/B-változatokkal) az ütemezéskori, a közzétett journey a közzétételkori sablonverziót küldi, nem az élő sablont. A kampányoldal jelzi, ha a sablont azóta átírták; az új tartalomhoz újra kell ütemezni, journey-nél újra közzétenni. A rögzített verziót a 100-as verziókorlát nem törli. A deploy előtt már futó kampány és journey a korábbi módon megy tovább. Migráció: `template_version_id` a `campaigns`, `campaign_variants`, `journey_steps` táblán (expand-only).

- **Kampány-interakció trigger:** új journey-nél az alapértelmezés a kattintás. A megnyitás választható marad, figyelmeztetéssel: az Apple Mail (MPP) gépi megnyitásai is beléptethetnek. A meglévő journey-k nem változnak.

### Fixed
- **Sorba tett levél csak commit után indul** (`DeliverMessage`): a tranzakcióból küldött levelet (pl. az űrlap megerősítő levele) a worker a commit előtt felvehette, nem találta, és a levél `accepted` állapotban ragadt.

- **A/B-változat ütemezett kampányon:** közzétételi jog nélkül is hozzáadható vagy törölhető volt, így a jóváhagyott tartalom megváltozhatott. Változat mostantól csak vázlatban módosítható.
- **Kampány-hőtérkép:** a ténylegesen kiküldött sablonverziót mutatja, nem az indításkori legutolsót.

### Security
- Függőségek új biztonsági figyelmeztetések miatt (a CI auditja a `main`-en is elbukna): `egulias/email-validator` 4.0.7 (CRLF → SMTP-parancsinjektálás), `league/commonmark` 2.13.2, `nette/utils` 4.1.7, `ws` 8.23.4 (fejlesztői).
- `openspout/openspout` 5.3.0 → **4.33.3**: a négy XLSX/ODS DoS-hiba javítása PHP 8.3-mal csak a 4.x ágon van; a `composer.json` audit-kivétele ezzel megszűnt. Az izolált gyerekfolyamat és korlátai (D220) maradnak. Az ismételt `Relationship Id`-t tartalmazó XLSX mostantól formátum-hiba, mert az olvasó-verziók más munkalapot választanának.

## [1.11.1] — 2027-01-01 (ventSSO-meghívók, függőség-frissítés)

### Added
- **Két új ventSSO-sablon (hu + en):** `sso-client_invitation` (meghívás egy alkalmazásba) és `sso-account_invitation` (rendszergazda által felvett fiók, első jelszó). A ventSSO v1.9 / v1.11 óta küldi ezeket a triggereket, sablon nélkül `UNKNOWN_TEMPLATE` volt a válasz. Import: `ops ventmail:templates:import venture ventsso` (a többi sablon változatlan).

## [1.11.0] — 2026-12-28 (ventWatch-levelek)

### Added
- **`ventwatch` sablonkészlet** (`resources/mail-templates/ventwatch/`, manifeszt: `docs/integration/manifests/ventwatch.json`): `ventwatch.notice` — médiafigyelési riasztás és cím-megerősítés; nyelvfüggetlen elrendezés, minden szöveg a `t:variables`-ben, gomb és leiratkozó link csak https értéknél, követés nélkül. Deploy után: `ops ventmail:templates:import venture ventwatch`.

## [1.10.0] — 2026-12-27 (ventSupport-levelek)

### Added
- **`ventsupport` sablonkészlet** (`resources/mail-templates/ventsupport/`, manifeszt: `docs/integration/manifests/ventsupport.json`): `ventsupport.received`, `.reply`, `.fixed`, `.closed`, `.csat` — nyelvfüggetlen elrendezés (a szöveg a `t:variables`-ben, a nyelv a `locale` változó), gomb csak https linkkel, követés nélkül. Deploy után: `ops ventmail:templates:import venture ventsupport`.

## [1.9.0] — 2026-12-26 (közös health-formátum)

### Added
- **`GET /health` — a Venture-család közös health-formátuma** (`application/health+json`, a ventHub olvassa): `status` `pass`/`warn`/`fail`, `version` (a kiadás címkéje; `dev` képnél `null`) és komponensenként egy bejegyzés a `checks` alatt — `database`, `cache` (Redis), `queue` (Horizon + tranzakciós sor-mélység), `sending` (a küldő driver), és csak ha használatban van: `search` (Meilisearch), `inbound` (MX-fogadó). `fail` → HTTP 503, `pass`/`warn` → 200. A forrás a SuperAdmin `ClusterHealth` (86. kritérium), de CSAK az állapot-szó megy ki: se késleltetés, se sor-mélység, se host, se kivétel. `unknown` → `warn` (a nem tudás nem kiesés), kivéve az adatbázist és a Redist, amelyek próbája csak elérhetetlenségnél dob. Az IP-pool nem kerül ki (üzemeltetési topológia, a riport kapuja védi). Az ítélet 10 s-ig gyorsítótárazott; hitelesítés, munkamenet, süti nincs; az apex (landing) hoston nem él.

### Changed
- **`GET /up`** szerepe változatlan (az edge blue/green próbája, a konténer-healthcheck, a dev Caddy :2020): függőséget nem kérdez, de a válasz mostantól `{"status":"pass"}` `application/health+json`-ként (Laravel HTML-oldala helyett). Mindkét útvonal a `web` csoporton kívül, a `routes/health.php`-ben.

## [1.8.1] — 2026-12-26 (ventHub értesítő levelek: biztonsági keményítés)

### Added
- **`ventpay.invoice.document_ready` tárolt sablon** (ventPay `DocumentCustomerNotice`, HUMAN-QUEUE #177): a végügyfélnek szól (`customer`, tranzakciós csatorna), két nyelvű (magyar elöl, angol alatta), rövid és semleges: elkészült a dokumentum, gomb a megtekintéséhez / letöltéséhez, a link 90 napig érvényes. Változók: `billing_document_id`, `document_number` (nullable: üresen a sor kimarad, `kind: variable` `is_set` feltétellel), `document_url` (`t:variables`-ben érkezik; csak a törzsben, a tárgyban soha; `data-vm-notrack`, követés nélkül). A tárgy a sablon sajátja (a ventPay `subject: null`-t küld): „Elkészült a dokumentumod / Your document is ready”. Manifeszt: `docs/integration/manifests/ventpay.json`; tesztek: `FamilyTemplateSetsTest`, `TemplateImportTest`.
- **`is_https_url` őr a `document_url`-en**: a gomb és a nyers link sor csak https értéknél jelenik meg (a `ventpay.dunning.customer_action_required` `card_update_url` mintájára, HTML és text); hiányzó vagy nem https érték esetén semleges mondat (hu+en: „A dokumentumot a szolgáltatódnál éred el.” / „You can reach the document at your provider.”), üres vagy nem https `href` soha.
- **Cross-contract tesztek** (`tests/Feature/Api/VentPayContractTest.php`): pontosan a ventPay alakjában (`template`, `v:*`, `t:variables` JSON objektum) érkező `POST /v1/messages` a két ventPay-sablonra (`document_url`, `card_update_url`): a link a törzsbe (html + text) kerül, és sehol nem visszhangzik. A `RenderVariablesTest` mindkét titkos linkre paraméterezett viselkedés-teszt (`t:` és `v:`→`t:` áthelyezés).
- **`document_url` titkos változó** (`sending.secret_variables`): a bizonylatlink 90 napos, hordozó jellegű link, ezért ha `v:`-ként érkezne, a fogadás a `card_update_url`-hez hasonlóan áthelyezi a `t:`-be.

### Security
- **`POST /v1/hub/messages` keményítése (ventHub értesítő levelek).**
  - **Ügyfél-workspace nem oldhat fel címet (magas).** A `messages:send:sso` scope kikerült az önkiszolgáló kulcskiadásból (API-kulcsok oldal, `POST /api-keys`); csak az üzemeltető adja ki: `ventmail:api-key:issue <workspace> <név> --scope=messages:send:sso`. A végpont csak a `HUB_MESSAGES_WORKSPACES`-ben felsorolt workspace-ek kulcsait fogadja (más → `403 WORKSPACE_NOT_ALLOWED`, címtár-hívás nélkül; üres lista = senki). A feladó (`HUB_MESSAGES_FROM`) domainjének hitelesítését a címtár-hívás ELŐTT ellenőrzi a kapu saját domain-ellenőrzésével (`503 SENDER_DOMAIN_UNVERIFIED`, `Retry-After`) — feloldott cím így nem kerülhet elutasított `Message` sorba.
  - **Nincs tagság-orákulum (közepes).** Az Idempotency-Key visszajátszása és ütközése (`409`) a feloldás ELŐTT dől el (a kérés kulcsolt lenyomata alapján); a személyenkénti óránkénti keret minden alanyra, az ismeretlenre is ugyanúgy fogy; a PreSendGate címzett-függő végleges elutasítása (pl. `SUPPRESSED`, `VALIDATION_RISK`) ugyanaz a `422 RECIPIENT_UNRESOLVABLE` törzs, mint az ismeretlen alanyé (a pontos ok a naplóban marad). Az átmeneti `429`/`503` válaszok maradnak (a ventHub újrapróbálja őket).
  - **Csatorna-kényszer (alacsony).** A kulcsnak a `transactional` csatornára kell jogot adnia (különben `403 CHANNEL_NOT_ALLOWED`) — egy csak marketingre kiadott kulcs `o:channel=marketing`-gel sem küldhet.
  - **ventSSO 404 (alacsony).** Csak a ventSSO Admin API saját „nincs ilyen" válasza (`{"error":"not_found"}`, illetve a szervezet route-binding 404-e) jelent ismeretlen alanyt; minden más 404 (rossz URL, proxy) `503 DIRECTORY_UNAVAILABLE`.
  - **Atomi keret (alacsony).** A személyenkénti keret foglalása atomi (növelés, majd ellenőrzés) a küldés előtt; a visszajátszás, a címtár-kiesés és az átmeneti elutasítás visszaadja a foglalást.
- **PHP:** `nesbot/carbon` 3.17.0 (3.16.0 volt; közepes: PKSA-b3p7-s4gx-q5h5, alacsony: PKSA-nd2j-dhbc-377c).

### Telepítés
- Migráció nincs. **Új env: `HUB_MESSAGES_WORKSPACES`** (workspace slugok vesszővel; élesben `HUB_MESSAGES_WORKSPACES=venture`). **A deploy ELŐTT be kell állítani**: üresen a végpont minden kérésre `403 WORKSPACE_NOT_ALLOWED`-et ad, és a ventHub a 403-at véglegesnek veszi (eldobja az értesítőt). A már kiadott `messages:send:sso` kulcsok érvényesek maradnak; ha ügyfél-workspace-ben is van ilyen, érdemes visszavonni (`ventmail:api-key:revoke`). A HUB_MESSAGES_LINK_HOSTS alapértéke nem változott.
- ventPay-sablon: import a telepítés után: `ventmail:templates:import venture ventpay` (idempotens: a két meglévő ventPay-sablon változatlan marad).

## [1.8.0] — 2026-12-26 (ventHub értesítő levelek)

### Added
- **ventHub értesítő levél: `POST /v1/hub/messages`** (új, additív végpont; scope: `messages:send:sso`, a `messages:send` nem elég). A ventHub egy ventSSO ALANYNAK küld (`organization`, `to.sso_subject`, `template: venthub.notification`, `data`), címet nem küld és nem tárol; a ventMail a ventSSO Admin API-ból oldja fel a címet és a nyelvet (`admin:orgs:read`: a szervezet aktív tagja-e; `admin:users:read`: megerősített cím, élő fiók, nyelv). Minden nem feloldható ok ugyanaz a `422 RECIPIENT_UNRESOLVABLE` (nem létezés-orákulum); a ventSSO kiesése `503 DIRECTORY_UNAVAILABLE` (`Retry-After`). A levél a tárolt `venthub-notification-<hu|en>` sablonnal (más nyelv → en), tranzakciós csatornán, a PreSendGate-en és az idempotencián át, követés nélkül megy ki; a `data` `t:variables`-ként utazik (eseménybe/webhookba nem kerül), HTML-escape-elve. Linkek csak https, `HUB_MESSAGES_LINK_HOSTS` hoszton (alap `ventureco.app`, `ventsign.app`, `venturl.app`, `ventdocs.app`, `app.ventmail.app` + aldomainjeik): idegen `inbox_url` → `422 LINK_NOT_ALLOWED`, idegen `action_url` → a gomb kimarad. Személyenként óránként `HUB_MESSAGES_PER_RECIPIENT_PER_HOUR` (alap 60) levél (`429 RATE_LIMITED`). Új hibakódok az OpenAPI-ban: `RECIPIENT_UNRESOLVABLE`, `DIRECTORY_UNAVAILABLE`, `LINK_NOT_ALLOWED`.
- **`venthub` sablonkészlet** (`resources/mail-templates/venthub/`, manifeszt: `docs/integration/manifests/venthub.json`).
- **`GET /changelog.json`**: az ügyfélnek szóló kiadási jegyzetek a ventHub feedjéhez (forrás: `resources/changelog/public.json`, kézzel szerkesztve), publikus, süti nélkül, partnerenként 30/perc.

### Telepítés
- Migráció nincs. Új env (mind opcionális, alapból a végpont 503-at ad): `HUB_MESSAGES_DIRECTORY` (`none` | `ventsso`), `VENTSSO_ADMIN_API_URL`, `VENTSSO_DIRECTORY_TOKEN_URL`, `VENTSSO_DIRECTORY_CLIENT_ID`, `VENTSSO_DIRECTORY_CLIENT_SECRET`, `HUB_MESSAGES_FROM`, `HUB_MESSAGES_FROM_NAME`, `HUB_MESSAGES_LINK_HOSTS`, `HUB_MESSAGES_PER_RECIPIENT_PER_HOUR`. `ventsso` mellett éles/staging alatt a hiányos konfiguráció boot-hiba. Lépések: HUMAN-QUEUE (P2, ventHub értesítő levelek).

## [1.7.0] — 2026-12-25 (ventPay kártyafrissítő link a dunning-levélben)

### Added
- **`card_update_url` a `ventpay.dunning.customer_action_required` sablonban** (ventPay v1.38.0): a ventPay saját, egyszer használható, korlátozott ideig érvényes kártyafrissítő linkje (`https://pay.ventureco.app/p/card/{token}`). **`t:variables`-ben utazik** (titkosítva vár, a küldés után törlődik, sosem visszhangzik). Ha a ventPay https linket küld, a levél mindkét nyelven „Kártya frissítése / Update your card” gombot és ugyanazt a linket szövegként is mutatja („korlátozott ideig érvényes, egyszer használható”, „a kártyafrissítés a ventPay oldalán indul”, lejárt linknél a fiókos út). Az időtartamot a ventPay birtokolja, a szöveg nem égeti be. Ha nem küld, vagy az érték nem https URL, a mai, fiókra utaló szöveg marad, link nélkül. Csak a törzsben, a tárgyban soha (a ventPay `subject: null`-t küld). Manifeszt: `docs/integration/manifests/ventpay.json`.
- **A tárolt sablon változó-feltétele** (`<!--vm:if:…-->`, `kind: variable`, `is_set` · `is_not_set` · `is_https_url` · `is_not_https_url`): a `template=` úton küldött törzsben egy szakasz a hívó egyetlen, legfelső szintű változójának megléte szerint látszik. Az `is_https_url` csak hoszttal bíró `https://` abszolút URL-t fogad el (nincs `http:`, `javascript:`, protokoll-relatív alak, whitespace, `user@host`). A Studio `field`/`segment` feltétele ezen az úton továbbra sem értékelődik ki (D58), a Studio nem kap új feltétel-típust, a `/v1` saját html-törzse és az SMTP változatlan. A hibás változó-feltétel mögötti tartalom rejtve marad; ez az út soha nem dob kivételt (a 32-nél mélyebb beágyazás rejtett szakasz, a le nem zárt jelölő úgy viselkedik, mint az `unmark()`). A `stored_template` jelölőt csak a kontroller állítja, és nincs az idempotencia-lenyomatban (az 1.6.5-ös lenyomatot fixture rögzíti).
- **Titkos sablonváltozók** (`sending.secret_variables`, alap: `card_update_url`): ha mégis `v:`-ként érkeznek, a fogadás (`SendMessage`) a `t:`-be helyezi őket (a `t:` értéke nyer), így sem a `messages.variables` sorban, sem eseményben, a napló-API-ban vagy webhookban nem jelennek meg; az `echoedVariables()` egy korábban tárolt sorból sem adja ki. Elutasítás nincs: a régebbi küldő levele ugyanúgy kirenderelődik.
- **`data-vm-notrack`**: az ilyen jelölésű `<a>` linket a klikk-követés nem csomagolja be (a kártyafrissítő link maga a hitelesítő adat), és a jelölő a kiment levélből követéssel és anélkül is eltűnik.

### Security
- **npm:** `axios` 1.23.0 (a lockfile-ban 1.20.0 volt; magas: GHSA-6746-99mh-37fc, GHSA-26pv-57r2-4g6r).
- **PHP:** `league/commonmark` 2.11.4 (közepes: GHSA-3jp3-hwvj-8g9p).
- **`openspout/openspout` (magas, PKSA-fzw3-cjhk-3239, XLSX/ODS DoS):** a javított 5.16.1+ PHP 8.4-et kér, a platform 8.3. A `composer.json` `config.audit.ignore` CSAK ezt az azonosítót engedi el, D220 indoklással (izolált gyerekfolyamat: memory_limit 256M, `ulimit -v`/`-t`, falióra-kill; ODS elutasítva; `audience.manage` jog). A `ulimit -v` az Alpine prod-image-ben érvényesül (mérve; a Dockerfile build-kapuként is ellenőrzi). Átállás PHP 8.4-re: HUMAN-QUEUE P2.

### Megőrzés (GDPR)
- A ventMail a kirenderelt törzset nem tárolja, de a Postal (tx pool) a kiküldött levelet — a kártyafrissítő tokennel együtt — a saját megőrzési idejéig tartja. A token egyszer használható és lejár; a Postal retenciója a megőrzési jegyzetbe kerül (HUMAN-QUEUE P2).

### Telepítés
- Migráció és env-változás nincs. Deploy után: `ops ventmail:templates:import venture ventpay` (a `ventpay.dunning.customer_action_required` új verziót kap, a `ventpay.operator_alert` változatlan). Az import a ventPay v1.38.0 előtt és után is biztonságos: `card_update_url` nélkül a levél a mai szöveget mutatja.

### Visszaállítás (rollback)
- Ha a kód 1.6.5-re áll vissza, miközben az 1.7.0-s sablonverzió aktív, a régi renderer a változó-feltételt nem ismeri: **mindkét ág** (gomb és fiókos szöveg) megjelenne. Ezért a `./deploy.sh v1.6.5` után azonnal az 1.6.5-ös sablont kell visszaaktiválni, az 1.6.5-ös image importjával (új aktív verziót hoz létre a régi törzzsel): `cd /srv/apps/ventmail && VENTMAIL_TAG=v1.6.5 VENTMAIL_COLOR=ops docker compose -p ventmail-ops -f compose.prod.yml --profile ops run --rm --no-deps -T ops artisan ventmail:templates:import venture ventpay`. Felületről ugyanez: Tárolt sablonok › `ventpay.dunning.customer_action_required` › az előző verzió aktiválása.

## [1.6.5] — 2026-12-20 (biztonsági függőségfrissítés)

### Security
- **PHP:** `guzzlehttp/guzzle` 7.19.1, `guzzlehttp/psr7` 2.13.8, `symfony/*` 7.4.27 (console, error-handler, finder, http-foundation, http-kernel, mailer, mime, process, routing, string, translation; a dev-only yaml 7.4.23-ról), `laravel/reverb` 1.15.0 — a `composer audit` újra tiszta. A `-W` miatt patch/minor szinten jött még: `nesbot/carbon` 3.16.0, `monolog/monolog` 3.14.0, `league/commonmark` 2.10.15.
- **npm:** `vite` 7.3.8 (kritikus, de csak a fejlesztői szervert érinti, az éles buildet nem: GHSA-p4f5-76q4-ffq7). Maradt 5 közepes (echarts, minimatch, vue-tsc lánc): csak törő verzióugrással javíthatók, a CI kapuja (`--audit-level=high`) nem áll meg rajtuk.

### Changed
- **DKIM:** a symfony/mime 7.4.27 a `Content-Type`-ot és a `Content-Transfer-Encoding`-ot is aláírja, túlaláírva (`h=`); eddig ez ismert korlát volt. Egy ezeket átíró továbbító eddig is megtörte a `bh=`-t, új kézbesítési kockázat nincs. A `DkimSigningTest` N1 most ezt őrzi, az aláírás érvényes.

### Telepítés
- Migráció és env-változás nincs.

## [1.6.4] — 2026-12-17 (a soft bounce-tiltás lejár)

### Fixed
- **A soft bounce-ból lett tiltás lejár.** A `recordBounce` soft ágon is `expires_at = null`-t írt, így egy fogadói rate-limit (451) öt próbálkozás után a címet VÉGLEGESEN letiltotta, és minden további tranzakciós levél `SUPPRESSED`-del bukott (2026-12-10/16: a tulajdonos címe a Jersey Magic és a Venture munkaterületen). Mostantól a soft tiltás `SENDING_SOFT_BOUNCE_SUPPRESSION_DAYS` (alap 7) nap múlva lejár; a hard bounce, a panasz, a policy és a blocked tiltás továbbra is lejárat nélküli.
- **A soft bounce-ok csak az ablakon belül számítanak.** A limit (`SENDING_SOFT_BOUNCE_LIMIT`, alap 5, eddig konstans) a `SENDING_SOFT_BOUNCE_SUPPRESSION_DAYS` napon belüli soft/mailbox_full próbákat számolja; korábban az összeset, így egy lejárt tiltás után az első új soft bounce azonnal újra tiltott volna.
- **Lejárt sor felülírása, élő sor fésülése:** egy LEJÁRT sorra érkező tiltás friss sorként írja felül (ok, hatókör, detail, lejárat) — egy lejárt soft sorra jött leiratkozás így `unsubscribe`/`marketing` lesz, nem örökli az `all` hatókört (review #82). Élő soron a lejárat csak szigorodhat: a lejárat nélküli (`null`) nyer, egyébként a későbbi. A hard bounce élő soft sort is véglegessé tesz; lejárat nélküli kézi/API-felvétel és leiratkozás nem örökli a soft sor lejáratát.
- **Ismert korlát:** egy ÉLŐ soft sorra érkező leiratkozás a hatókört `all`-on hagyja (a hatókör nem szűkülhet), lejárat nélkül — ez a javítás előtt is így volt; döntés kell róla (külön sor vagy szűkítés).

### Telepítés
- Migráció nincs. Új, opcionális env: `SENDING_SOFT_BOUNCE_SUPPRESSION_DAYS` (alap 7), `SENDING_SOFT_BOUNCE_LIMIT` (alap 5).
- A javítás előtt írt soft sorok (`reason = bounce`, `detail = soft`, `expires_at IS NULL`) lejárat nélküliek maradnak: adatot a kiadás nem ír át (expand-only); ezeket az üzemeltető egyenként oldja fel (felület: Tiltólisták › Bounce-ok, indoklással).

## [1.6.3] — 2026-12-13 (ventPay dunning-sablon, Nexago sablonkészlet)

### Added
- **Nexago tranzakciós sablonkészlet** (11 sablon, hu; #79).
- **ventPay ügyfél-értesítés (dunning):** `ventpay.dunning.customer_action_required` a ventPay-készletben (`resources/mail-templates/ventpay/`, manifeszt: `docs/integration/manifests/ventpay.json`), tranzakciós csatorna, `venture` munkaterület. Változók: `billing_document_id` (a hivatkozás), `failure_code` (a semleges hibakód, kódként mutatva; üresen „nincs megadva” / „not given”). Fix név (a ventPay a következő kiadásában erre nevezi át a sablonkulcsát), nyelvi utótag nélkül, ezért egy kétnyelvű törzs: magyar elöl, alatta angol; a tárgy „Teendő a fizetéseddel / Action needed on your payment” (a ventPay saját tárgya felülírja). Link nincs (a ventPay nem küld): a fizetési módot az ügyfél az alkalmazásbeli fiókjában frissíti. PSP-név és kártyaadat nincs benne — a `FamilyTemplateSetsTest` ezt, a `TemplateImportTest` a pontos nevet őrzi.

### Security
- `laravel/pint` 1.32.3 (GHSA-x3fj-vxgr-g763, medium, csak fejlesztői függőség): a `composer audit` miatt bukott a backend-kapu. Csak a `composer.lock` változott, a meglévő `^1.24` tartományon belül.

### Telepítés
- Migráció és env-változás nincs. A kiadás deployja után: `ops ventmail:templates:import venture ventpay` és `ops ventmail:templates:import venture nexago` (a ventpay-készletben a `ventpay.operator_alert` is új verziót kap: a lábléc HU/EN mondatai `lang`-jelölést kaptak, a szöveg változatlan).
- **Sorrend:** az import bármikor lefuttatható, a ventPay-re nincs hatása. A ventPay csak attól a kiadásától használja a sablont, amely a `DunningCustomerNotice::TEMPLATE`-et `ventpay.dunning.customer_action_required`-re nevezi át (és elhagyja a saját, csak angol tárgyát); a ventPay `VENTMAIL_ENABLED` kapcsolója addig kikapcsolva marad.

## [1.6.2] — 2026-12-11 (tranzakciós prioritás, halasztás-lezárás, IP-visszafogás)

### Fixed
- **A tranzakciós IP keretét nem viheti el más forgalom** (2026-12-11 incidens: egy ügyfél riasztás-áradata elfogyasztotta az egyetlen tx IP 50/napos keretét, a ventSSO/ventTask levelei `NO_SENDING_IP`-vel álltak). Minden IP napi keretének `SENDING_PRIORITY_RESERVE_PERCENT` százaléka (alap 30, lefelé kerekítve) csak a `SENDING_PRIORITY_WORKSPACES` (slug-lista, alap `venture`) tenantjainak TRANZAKCIÓS levelére jár; a többi forgalom a maradékig mehet. A csatorna itt nem választ el (minden app `o:channel=transactional`-lal küld), ezért a tenant dönt. A `select()` és az atomi `claim()` ugyanazt a képletet használja.
- **Halasztott levél nem ragad örökre `deferred`-ben.** A `NO_SENDING_IP` és a `DOMAIN_THROTTLED` halasztás mostantól betartja a `RetryPolicy` plafonját (8 próba): utána `failed` (az ok megmarad), és `failed` esemény/webhook megy a még ki nem ment címzettekre — ahogy a driver-hibánál eddig is. A KIMERÜLT napi keret miatti halasztás a következő UTC nap elejére (+0–10 perc szórás) ütemez, nem 15 percre; a halasztás teljes felső határa 72 óra (spec 7.).
- **A reputáció-visszafogás nem racsni.** Az óránkénti `ip:reputation` a már felezett keretet felezte újra (500 → … → 50-es padló), és warmup nélkül semmi nem emelte vissza. Mostantól a visszafogás az alap-keretből (`ip_addresses.base_daily_limit`, warmup alatt a görbe és az alap közül a kisebb) számol, tiszta arányoknál visszaáll rá, és a 0-s (zárt) IP-t nem nyitja 50-re.

### Added
- `messages:finalize-stuck-deferred {--older-than=24} {--apply}`: a javítás előtt beragadt `deferred` sorok (plafon fölött vagy `next_attempt_at` nélkül, N óránál régebbiek) lezárása `failed`-re, `failed` eseménnyel. Alapból dry-run (tenantonkénti, okonkénti számok); idempotens; SOHA nem küld újra. Az esemény a dispatcherrel közös íróval (`MessageEventRecorder`), azonos payload-alakkal készül.
- A `sends_counter` üzenetenként egyszer mér: a `deferred` újrapróbák nem mérnek újra.

### Security
- `composer audit`: guzzlehttp/guzzle 7.18.0, laravel/framework 12.77.0, league/commonmark 2.10.12, nesbot/carbon 3.15.2 (+ szükséges tranzitív patch/minor). `npm audit` (high): vue-i18n 11.4.28 (@intlify). Nyitva (moderate, major kellene): echarts < 6.1.0, minimatch (vue-tsc 2) (#77).

### Telepítés
- Migráció: `ip_addresses.base_daily_limit` (nullable, expand-only). Új, opcionális env: `SENDING_PRIORITY_WORKSPACES`, `SENDING_PRIORITY_RESERVE_PERCENT`.
- Deploy után **kötelező** (most és minden további deploynál, `docs/plans/deploy-ovh.md`): `ops ventmail:ip-pools:sync … --transactional-daily-limit=500 --marketing-daily-limit=0` (ez írja be az alap-keretet és állítja vissza a tx IP-t 500-ra), majd `ops messages:finalize-stuck-deferred` (dry-run) → ellenőrzés → `--apply`.

## [1.6.1] — 2026-12-04 (ventTask meghívó, ventSSO reclaim-értesítés)

### Added
- **ventTask sablonkészlet** (`resources/mail-templates/venttask/`, manifeszt: `docs/integration/manifests/venttask.json`): `venttask_notification`, `venttask_digest`, `venttask_invitation`, `venttask_import_report` — nyelvfüggetlen elrendezés, a lefordított szöveg a `t:variables`-ben, a nyelv a `locale` változó (`<html lang="{{ locale || en }}">`). Élesben már importálva (`ventmail:templates:import venture venttask`), a fájlok bájtra egyeznek az élő verziókkal.
- **ventTask heti összefoglaló, 2. verzió** (`venttask_digest_weekly`, ventTask H41): szakaszos elrendezés (Lejárt, Esedékes, Kiosztva, Említések, Státuszjelentések + `schedule` lábléc) ugyanarra a kérésre; az üres szakasz (null cím, üres sorok) üres dobozként, összecsukódó margóval tűnik el. A `venttask_digest` változatlan (visszafelé kompatibilis), a ventTask a heti levélhez `VENTTASK_DIGEST_WEEKLY_TEMPLATE=venttask_digest_weekly`-vel választja.
- **ventTask meghívó: `recipient`** (ventTask M8.0): a meghívott cím külön, félkövér sorban a gomb fölött (html és txt), escape-elve. A sor a renderer saját, megbízható `recipient_email`-jét (a valódi To-cím) mutatja, nem a hívó `recipient`-jét, így sosem üres és nem hamisítható; a `recipient`-et továbbra is némán elfogadjuk. A manifeszt-másolat `recipient`-tel bővült.
- **ventSSO biztonsági értesítés: `unverified_account_reclaimed`** (ventSSO v1.13.1): új „Megerősítés módja” sor (`{{ method || – }}`) és egy „Mit jelent az esemény” szakasz, amely MINDEN eseményt a kódja alatt magyaráz — a reclaim-nél: mi történt, mi törlődött (jelszó, második faktor, jelkulcsok, összekötött bejelentkezések, munkamenetek, profil, elfogadott feltételek, szervezeti tagságok), és mi a teendő, ha a korábbi fiók a címzetté volt. API-küldésben nincs feltételes blokk, ezért egy törzs magyaráz minden eseményt. A `sso-security_alert` mostantól de, fr, it, es és ru nyelven is megvan (a ventSSO egyelőre csak hu|en nyelven küld). Mind a hét nyelven új adathalászat elleni sor („jelszót vagy kódot soha nem kérünk e-mailben; a Biztonság oldalt magad nyisd meg, ne linkből”), és `social_linked`-nél a tanács: ha nem te voltál, a kapcsolt bejelentkezést is távolítsd el. A ventSSO-manifeszt másolatában a `security_alert` bejegyzés a ventSSO `master`-éhez igazítva (a `client_invitation` még nincs itt).
- `FamilyTemplateSetsTest`: a manifeszt opcionális `locale_variable` mezője jelöli a nyelvfüggetlen készletet — csak ott fogadja el a `lang="{{ var || <locale> }}"` alakot, és csak ott hasonlítja a html/txt ikreket a `<body>`-ra (a `<title>`/`lang` változóinak nincs szöveges párja). A többi készlet ellenőrzése változatlan, és literál `lang` nélkül sem csúszhat át.

### Security
- `laravel/framework` 12.75.0 (CVE-2026-142612): a `composer audit` miatt bukott a backend-kapu. Csak a `composer.lock` változott (#73).
- `ws` 8.23.1 (GHSA-37g9-w4hg-h9qr, high, csak fejlesztői tranzitív függőség): az `npm audit --audit-level=high` miatt bukott a frontend-kapu. Csak a `package-lock.json` változott, a meglévő `^8.21.0` tartományon belül (#73).
- Symfony `http-kernel` 7.4.25, `mailer` 7.4.24, `routing` 7.4.24 (#70).

### Telepítés
- Migráció és env-változás nincs. Deploy után: `ops ventmail:templates:import venture venttask` (`venttask_invitation` új verzió) és `ops ventmail:templates:import venture ventsso` (`sso-security_alert` en/hu új verzió, de/fr/it/es/ru új).

## [1.6.0] — 2026-11-22 (kimenő csatolmány)

### Added
- **Kimenő csatolmány a `POST /v1/messages`-en** (Jersey Magic H123): új, additív `attachments` JSON-mező — `[{filename, content_type?, content (base64)}]`. Allowlist: JPEG, PNG, GIF, WebP (`SENDING_ATTACHMENT_TYPES`; a PDF a katalógusban van, de alapból KI, amíg nincs kimenő víruskereső); a deklarált típusnak a tartalom mágikus bájtjaival egyeznie kell. Korlátok: darabonként 5 MB, üzenetenként 10 MB és 10 darab, batch-ben csatolmány-bájt × címzett ≤ 25 MB, workspace-enként a kiküldésre váró csatolmány-bájtok ≤ 200 MB (`SENDING_ATTACHMENT_*`); csatolmánnyal legfeljebb 24 órával előre ütemezhető. A fájlnév tisztítva megy ki. Tárolt sablonnal is működik; az idempotencia-lenyomat a csatolmányt is fedi (más csatolmány ugyanazzal a kulccsal `409`). Új hibakódok: `INVALID_ATTACHMENT`, `UNSUPPORTED_ATTACHMENT_TYPE`, `ATTACHMENT_TYPE_MISMATCH`, `ATTACHMENT_TOO_LARGE`, `TOO_MANY_ATTACHMENTS` (400), `ATTACHMENT_PENDING_LIMIT` (429, átmeneti), `ATTACHMENT_STORE_FAILED` (503, átmeneti). A multipart `attachment` / `inline` továbbra is `400 UNSUPPORTED_ATTACHMENT`.
- **Megőrzés:** a csatolmány-bájtok TITKOSÍTVA, a `message_attachments` táblában várják a kiküldést, az `accepted` átmenettel egy tranzakcióban leírva. A lezárt üzenet (delivered, sent, bounced, failed, rejected) bájtjai azonnal törlődnek; a felső határ a kérés + 48 óra, ütemezett levélnél a `deliverytime` + 48 óra (a `deliverytime` csatolmánnyal ≤ 24 óra) — `SENDING_ATTACHMENT_RETENTION_HOURS`. Testmode-ban és kapu-elutasításnál nem is tárolódnak. Új parancs: `messages:purge-attachments` (óránként). Az Art. 17 törlés (`logs:redact-subject`) a csatolmányt is viszi és megszámolja. A tábla sorai a deploy előtti dumpban (`deploy.sh`) és a napi mentésben (venture-infra `backup-pg.sh`) nincsenek benne. A Postal a kiküldött nyers levelet (csatolmánnyal) a tranzakciós szerveren 1 napig őrzi (venture-infra `provision.rb`). A `messages` soron csak a típus és a méret marad (trace).

### Fixed
- Egy `deferred` levél újrapróbálásánál a dispatcher a memóriabeli példányt nem állította `sending`-re: az újabb `deferred` kimenet nem íródott ki, a sor `sending`-ben ragadt, amit az ütemező nem vesz elő — a levél soha nem jutott `failed`-ig.

### Telepítés
- Migráció: `message_attachments` (új tábla, expand-only). Az env-be nem kell semmi: az alapértékek a `config/sending.php`-ban (`SENDING_ATTACHMENT_TYPES`, `…_MAX_COUNT` 10, `…_MAX_FILE_BYTES` 5 MB, `…_MAX_TOTAL_BYTES` 10 MB, `…_MAX_BATCH_BYTES` 25 MB, `…_MAX_PENDING_BYTES` 200 MB, `…_MAX_SCHEDULE_HOURS` 24, `…_RETENTION_HOURS` 48).
- A scheduler új óránkénti parancsot futtat (`messages:purge-attachments`).
- venture-infra (külön PR): `backup-pg.sh` `--exclude-table-data=message_attachments`, a Postal tx szerver `raw_message_retention_days: 1` (a provisioning újrafuttatásával érvényes).

## [1.5.0] — 2026-11-19 (kézbesítési-esemény webhookok)

### Added
- **Kézbesítési-esemény webhookok az integrációknak** (Jersey Magic kérése): új `failed` eseménytípus — a ventMail VÉGLEG feladta a kézbesítést végleges bounce nélkül (a driver-újrapróbálások kimerültek, vagy a Postal ideiglenes kóddal adta fel a `MessageDeliveryFailed`-et). A `/v1/events`, a `/v1/webhooks/endpoints` és a felület eseménylistája bővült vele. **Figyelem:** az üres eseménylistájú (= minden esemény) meglévő végpontok a deploy után `failed` eseményt is kapnak, és a szűretlen `GET /v1/events` is visszaadja — az OpenAPI mostantól kimondja, hogy ismeretlen típust a fogadó hagyjon figyelmen kívül (2xx-szel); egy ismeretlen típusra 4xx-et adó fogadó 6 kísérlet után dead-letterbe fut.
- Webhook-payload (additív mezők): `id` — az esemény stabil azonosítója (= `/v1/events` `id`; végpontonként, újrapróbálásnál és replay-nél ugyanaz) és az `X-VentMail-Event-Id` fejléc; `message.recipient_masked` (`a***@domain`); `delivery.bounce_type` (`hard` | `soft`, csak `bounced`-on).
- Végpont-kapcsoló `redact_recipient` (`/v1` és felület): `true` esetén a nyers címzett-cím nem megy ki és nem tárolódik a kézbesítési sorban, csak a maszkolt alak. Alapérték `false` (a meglévő végpontok szerződése változatlan).
- A webhook-aláírás KAT-vektorai a fogyasztói dokumentációban (`docs/openapi/ventmail-v1.yaml` `x-webhook-signature`, fejlesztői útmutató, mind a 7 nyelven); a teszt a dokumentált vektorokat a futó aláíróval ellenőrzi.

### Fixed
- A driver ÁTMENETI elutasítása (kivétel nélkül, kód nélkül vagy 4xx — pl. a Postal HTTP nem-2xx-e) után az üzenet `deferred` maradt `next_attempt_at` nélkül, tehát sosem próbálkoztunk újra és végállapot sem született. Most a `RetryPolicy` ütemez, a kimerült keret `failed` (üzenet + esemény).
- A Postal kód nélküli `MessageDeliveryFailed`-je (pl. „Connection timed out”, `SoftFail`) eddig 550-es hard bounce lett, azonnali suppressionnel. Most `failed` esemény, suppression nélkül (a `HardFail` viselkedése változatlan).

### Security
- `laravel/framework` 12.69.0 → 12.73.0 (GHSA-63hm-g96r-2m2q / PKSA-yxbx-3c9s-cjt9, „Task Output Injection — Concurrency Process”): a `composer audit` új figyelmeztetése miatt bukott a backend-kapu. Csak a `composer.lock` változott, egyetlen csomag.

### Changed
- A `/v1` webhook-replay (`POST /v1/webhooks/deliveries/{uuid}/replay`) mostantól auditált (`webhook.replayed`, mint a felületi replay; a kontextusban az API-kulcs uuid-ja).

### Telepítés
- Migráció: `webhook_endpoints.redact_recipient` (expand-only, alapértékes oszlop).

## [1.4.13] — 2026-11-05 (Symfony biztonsági javítások)

### Security
- Symfony 7.4.x javítóverziók (`http-foundation`, `http-kernel`, `routing`, `yaml` 7.4.23 és függőségeik): a `composer audit` hét új figyelmeztetése miatt bukott a v1.4.12 kiadási kapuja. Csak a `composer.lock` változott, új csomag nincs. A v1.4.12 tartalma ezzel a kiadással megy ki.

## [1.4.12] — 2026-11-02 (Vemoa: kedvenc helyek akciói, csomag vége, DPA-változás, KYC-döntés)

### Added
- **Vemoa sablonkészlet (BL-74):** `favorite_deal` — egy kedvenc hely új akciója a vendégnek (marketing-csatorna, a vendég saját opt-inje; a Vemoa aláírt egykattintásos leiratkozó linkje `links_unsubscribe`, a ventMail List-Unsubscribe-ja `unsubscribed` webhookként jön vissza `v:guest_mail_id`-vel), hu + en.
- **Vemoa sablonkészlet:** `provider-dpa-changed` — az adatfeldolgozói megállapodás (a szolgáltatói ÁSZF melléklete) új változata a szolgáltatónak, külön levélben (tranzakciós, fiók-értesítés; külön elfogadás nincs), hu + en.
- **Vemoa sablonkészlet (BL-83):** `provider-kyc-decided` — az Elavon döntése a szolgáltató kereskedői fiókjáról (KYC), ahogy a Vemoa rögzítette: jóváhagyás, elutasítás (a P2B 4. cikk szerinti korlátozás indokolása, panaszúttal) vagy pótlás; indok, hivatkozás, hatás, teendő (tranzakciós, fiók-értesítés), hu + en.
- **Vemoa sablonkészlet (M3.4):** `billing-plan-ended` — a fizetős csomag a ventPay behajtása után véget ért (eddig hiányzott a készletből), hu + en.

### Changed
- `vemoa-review_request-en`: a lábléc leiratkozó linkje angolul („Unsubscribe”). A Vemoa `export_ventmail.py` exportja; `docs/integration/manifests/vemoa.json` frissítve.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, utána a Vemoa `VEMOA_MAIL_PENDING_TEMPLATES` listájából a `favorite_deal`, a `billing-plan-ended`, a `provider-dpa-changed` és a `provider-kyc-decided` törölhető. A `favorite_deal` csak nyitott marketing-csatornán megy ki (Vemoa: `VENTMAIL_MARKETING_ENABLED=true`).

## [1.4.11] — 2026-10-28 (ventPay üzemeltetői riasztás)

### Added
- **ventPay sablonkészlet:** `ventpay.operator_alert` — a ventPay üzemeltetői riasztása (outbox-riasztás, elbukott ütemezett feladat, dead-letter, beavatkozást igénylő tokenrendelés; owner D3, ventPay HUMAN-QUEUE #26/#99). Pontosan azon a néven, amelyen a ventPay küldi (`template=ventpay.operator_alert`, nyelvi utótag nélkül, tranzakciós csatorna), ezért egyetlen, kétnyelvű (magyar, alatta angol) sablon; változók: `alert_kind`, `alert_name`, `reference`, `tenant_id`, `mode`, `occurred_at`, `admin_url` — csak azonosítók, személyes adat nincs. Új manifeszt: `docs/integration/manifests/ventpay.json`; a `FamilyTemplateSetsTest` a manifeszt `name` mezőjével a rögzített (utótag nélküli) nevet is ellenőrzi.

### Telepítés
- `ops ventmail:templates:import venture ventpay`. A küldéshez a ventPay oldalán: `VENTPAY_MAIL_DRIVER=ventmail`, `VENTMAIL_ENABLED=true`, `VENTPAY_ALERT_EMAIL`.

## [1.4.10] — 2026-10-23 (Vemoa kapcsolatfelvételi üzenet)

### Added
- **Vemoa sablonkészlet:** `contact-message` (a vemoa.app/kapcsolat űrlapon küldött üzenet a Vemoa support-postafiókjába; a `Reply-To` a feladó címe, a „Válaszolok” gomb `mailto:` link — a `links_reply`), hu + en. A Vemoa `export_ventmail.py` exportja; `docs/integration/manifests/vemoa.json` frissítve. Kódváltozás nem kellett: a `h:Reply-To` a `HeaderSafetyGate` engedélyezett fejléce.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, utána a Vemoa `VEMOA_MAIL_PENDING_TEMPLATES` listájából a `contact-message` törölhető.

## [1.4.9] — 2026-10-22 (Vemoa szolgáltatói üdvözlés)

### Added
- **Vemoa sablonkészlet (BL-54):** `provider-welcome` (a beállító varázsló végén: a megosztható foglalási link és a beállítási lista — profil, üzleti adatok, ügyfélimport), hu + en. A Vemoa `export_ventmail.py` exportja; `docs/integration/manifests/vemoa.json` frissítve.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, utána a Vemoa `VEMOA_MAIL_PENDING_TEMPLATES` listájából a `provider-welcome` törölhető.

## [1.4.8] — 2026-10-22 (Vemoa BL-25 függő sablonok)

### Added
- **Vemoa sablonkészlet (BL-25):** kilenc kulcs, hu + en — `booking-request-received`, `booking-request-declined`, `provider-booking-request` (jóváhagyásos foglalás, BL-44), `provider-terms-changed` (ÁSZF-változás, P2B 3. cikk, BL-40), `privacy-notice-changed` (adatkezelési tájékoztató új verziója, GDPR 12–13. cikk), `content-notice-received`, `content-notice-decided`, `content-restricted-provider`, `content-restricted-author` (DSA tartalombejelentés és indokolás, BL-39). A Vemoa `export_ventmail.py` exportja; `docs/integration/manifests/vemoa.json` frissítve.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, utána a Vemoa `VEMOA_MAIL_PENDING_TEMPLATES` listájából a kilenc kulcs törölhető.

## [1.4.7] — 2026-10-22 (PHP 8.3.36 biztonsági javítás)

### Security
- **PHP 8.3.33 → 8.3.36** (`php:8.3.36-fpm-alpine3.24`, index digest `sha256:aaf1ad25fc6484613be770743d1038e98e3e7e07409d78b97410eccdf3628f75`): a PHP2Shell (CVE-2026-109618, CVE-2026-109619, CVSS 9.2, hitelesítés nélküli RCE) javítása. Más változás nincs.

### Telepítés
- `./deploy.sh v1.4.7`; konténerenként `php -v` / `php-fpm -v` = 8.3.36.

## [1.4.6] — 2026-10-21 (Vemoa előleg-link)

### Added
- **Vemoa sablonkészlet:** `deposit-payment-request` (BL-34, előleg-link a kézzel rögzített foglaláshoz; az időpontot a befizetésig tartjuk, utána a foglalás elmarad), hu + en. `docs/integration/manifests/vemoa.json` frissítve.

### Changed
- **Vemoa sablonok lábléce:** az üzemeltető minden Vemoa-levélben a Venture CO Group Kft. (címmel, adószámmal) — a Vemoa #170 export-szinkronja.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, utána a Vemoa `VEMOA_MAIL_PENDING_TEMPLATES` listájából a `deposit-payment-request` törölhető.

## [1.4.5] — 2026-10-19 (Vemoa fennmaradó összeg)

### Added
- **Vemoa sablonkészlet:** `balance-payment-request` (BL-60, fizetési link a látogatás fennmaradó összegére, 24 óráig él) és `balance-receipt` (BL-60, nyugta a mentett kártya terheléséről), hu + en. `docs/integration/manifests/vemoa.json` frissítve.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, a Vemoa BL-60 kiadása előtt.

## [1.4.4] — 2026-10-18 (Vemoa szolgáltatói értesítések)

### Added
- **Vemoa sablonkészlet:** `provider-new-booking` (P2, új foglalás) és `provider-daily-summary` (P4, esti összefoglaló), hu + en. `docs/integration/manifests/vemoa.json` frissítve.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, a Vemoa v0.8.4 előtt.

## [1.4.3] — 2026-10-18 (Vemoa kereskedői adatmódosítás)

### Added
- **Vemoa sablonkészlet:** `provider-trader-change-accepted` (S2) és `provider-trader-change-declined` (S3), hu + en — a szuperadmin elbírálta a szolgáltató kereskedői adatmódosítási kérelmét. `docs/integration/manifests/vemoa.json` frissítve.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, a Vemoa v0.8.3 előtt.

## [1.4.2] — 2026-10-17 (Vemoa áthelyezés és szolgáltatói lemondás)

### Added
- **Vemoa sablonkészlet:** négy új kulcs, hu + en — `reschedule-declined` (a szolgáltató elutasította a vendég áthelyezési kérését), `provider-booking-rescheduled` (a vendég áthelyezte a foglalását), `provider-reschedule-requested` (a vendég áthelyezést kér), `booking-cancelled-by-provider` (a szolgáltató lemondta, indoklással). `docs/integration/manifests/vemoa.json` frissítve a Vemoa szerződéséből.

### Telepítés
- `ops ventmail:templates:import venture vemoa`, utána a Vemoa `VEMOA_MAIL_PENDING_TEMPLATES` listája üríthető.

## [1.4.1] — 2026-10-16 (Vemoa redesign e-mailek)

### Changed
- **Vemoa sablonkészlet** (`resources/mail-templates/vemoa/`): a Vemoa 2026-os design-sablonjai — új verzió a `booking-confirmation-request`, `booking_confirmation`, `reminder_24h`, `review_request`, `provider-approved`, `provider-suspended` kulcsra, új kulcs a `booking-rescheduled`, `booking-cancelled`, `provider-booking-cancelled`, `provider-new-review`; hu + en. Lapos, aláhúzásos merge-tagek (`booking_time`), szöveges logó, beégetett link nélkül. A felfüggesztési levél a kifogást a `support@vemoa.hu` címre kéri (P2B 11. cikk). `docs/integration/manifests/vemoa.json` a Vemoa szerződésének másolata.

### Telepítés
- Előbb a Vemoa ≥ v0.7.0 (mindkét változónév-készletet küldi), utána `ops ventmail:templates:import venture vemoa`; a négy új kulcsot a Vemoa `VEMOA_MAIL_REDESIGN_LIVE` kapcsolója az import után engedi.

## [1.4.0] — 2026-10-16 (családi bekötés)

### Added
- **Családi sablonkészletek** (`resources/mail-templates/{ventsso,ventsec,ventcookie,vemoa}`, hu + en, `.html`/`.txt`/`.subject`), manifesztek `docs/integration/manifests/`, `FamilyTemplateSetsTest` (foglalt változónév-tilalommal).
- **`unsubscribed` esemény + v: változók az eseményekben (FO18).** Az egykattintásos leiratkozás `unsubscribed` eseményt ír (üzenet + címzett párosonként egyszer, webhookra megy); a Postal `delivered`/`deferred` és a `bounced` esemény a hívó `v:` változóit is viszi (Mailgun-paritás, a kliens ebből korrelál).
- **Family onboarding (FO1–FO13, `docs/plans/family-onboarding.md`).**
  - Tárolt sablonverzió **tárgya** (nullable `subject`): `ventmail:templates:import` olvassa a `<név>.subject` fájlt; ha a küldési kérés nem ad tárgyat, a sablon tárgya megy, `{{ var }}` helyőrzőkkel (sima szöveg, CR/LF nélkül, a törzsével azonos változó-szemantika); a kérés tárgya mindig nyer. A felületen a verziók tárgya látszik, és új verzió hozható létre tárggyal (7 nyelv). `/v1` változatlan.
  - **ventSec**: `VentSecScanner` (`INBOUND_SCANNER=clamav|ventsec`, alap `clamav`) — Ed25519-ellenőrzött, fail-closed ítélet (a ventSec független vektorán mérve), m2m token a ventSSO-tól, kulcs-cache + rotáció; VSES eseménykibocsátó (`VENTSEC_EVENTS_ENABLED=false` alapból), `ventsec:heartbeat` percenként, `inbound.attachment_verdict` és `smtp.auth_failed` események. Éles boot-guard hiányos konfigurációra.
  - **ventCookie**: e-mail-consent főkönyv kliens (`CONSENT_LEDGER_DRIVER=fake|ventcookie`, alap `fake`) — a double opt-in kérése, megerősítése és a visszavonás/leiratkozás bizonyítéka commit után sorba állított jobbal; HMAC-elt alany-hivatkozás, nyers cím/IP/UA nélkül; a nyugta a `consents.ledger_receipt_id` oszlopra kerül. A helyi consent marad a hivatalos, a főkönyv-hiba nem blokkol.
  - **Idempotency (kliens-szerződés):** egy még feldolgozás alatt álló kérés ismétlése 409 `IN_PROGRESS` (+ `Retry-After`) — ugyanazzal a kulccsal újra kell próbálni; ez nem az `IDEMPOTENCY_KEY_REUSED`. Deploy után egyszer: `php artisan sending:release-transient-keys`.
  - **Idempotency:** a kapu átmeneti elutasítása (SENDING_RESTRICTED, RATE_LIMITED, QUOTA_EXCEEDED, DOMAIN_UNVERIFIED, CHANNEL_DISABLED, GATE_ERROR) nem köti le az `Idempotency-Key`-t: az ismételt kérés újra átmegy a kapun (a végleges elutasítás továbbra is visszajátszódik).

### Fixed
- **GDPR: a Google Fonts CDN kivezetve.** A látogatók IP-je a hozzájárulás előtt a Google-hez ment (az app-, landing- és hosztolt oldalakról). A betűk (Inter, Space Grotesk, JetBrains Mono) mostantól a saját originről jönnek (`@venture/design/fonts.css`, 0.4.0, OFL-licencekkel, a szövegek a `public/fonts/LICENSE-*.txt` alól szolgálódnak); a két fő vágás preload (`App\Support\FontPreload`). A CSP-ből a `fonts.googleapis.com` és a `fonts.gstatic.com` törölve (`font-src`/`style-src` csak `'self'`). Őr-tesztek: renderelt HTML, CSP és a `resources/` + `docker/` forrásai; Playwright: a betűk betöltődnek, Google-kérés nincs.

## [1.2.0] — 2026-10-14 (ventMail v1.1)

> A kiadás tagje `v1.2.0`, a terv/prompt neve „v1.1": a `v1.1.0` tag már élesben fut, kiadott tag nem írható át (D1).

### Added

**Felület és profil**
- Felső navigáció (Platform / Studio / Settings csoportok), workspace-váltó, avatar-menü (monogram), nyelvválasztó; mobilon harmonika. Új workspace létrehozása (`POST /workspaces`, plafon: 20 birtokolt workspace).
- Profil-beállítások: időzóna, dátum- és számformátum, értesítések, alapértelmezett workspace. A nyelv első belépéskor a ventSSO `locale` claimből jön. Személyes adat, jelszó, 2FA: a ventSSO fiókoldalán.
- Francia nyelv (hu, en, de, fr, it, es, ru). Minden szám, dátum és gépi kód (trace-esemény, kapunév, állapot) a profil formátumában és nyelvén jelenik meg.
- Közös űrlap-komponensek (`VmForm` család) és átfedés-kapu (`e2e/layout-overlap.spec.ts`, 1440/1024/390 px).
- Áttekintő oldal: KPI-sor sparkline-nal, legutóbbi kampányok, kézbesíthetőség-kártya, teendők; a listák és szegmensek szerveroldali lapozással és kereséssel.

**Studio**
- Kontakt-import: kézi, CSV és XLSX (300 000 soros fájlig), elválasztó- és kódolás-felismerés (UTF-8, Windows-1250), előnézet, hibariport, jogalap + forrás + dátum kötelező; suppression-találat sosem éled fel.
- Sablonszerkesztő: drag-and-drop (egér, érintés, billentyűzet), új blokkok és layoutok, feltételes blokk, stílusok, linkellenőrzés, optimalizáló, verziótörténet (visszaállítással), sablonkönyvtár, teszt-küldés, webes változat (`/w/{token}`), képfeltöltés (újrakódolt, workspace-kvótával).
- Szegmensépítő (csoportok, 3 szint, 50 szabály), címkék, tömeges címkézés, engagement-szűrők, közönség-dashboard.
- Kampány: checklist, időzóna-tudatos ütemezés, A/B (tárgy, tartalom, feladó), preheader, célzás kereséssel és lapozással, címzett-választó chipekkel.
- Űrlapok és preference center (név és egyéni mezők), hosztolt oldalak (`/f`, `/c`, `/p`) süti és script nélkül.
- Journey vászon (`@vue-flow`): verziózott gráf, elágazás, várakozás, cél, webhook-csomópont, évfordulós trigger, teszt-futtatás, statisztika, új `journey.publish` képesség.

**Platform**
- Domainek: Return-Path ellenőrzés, részletpanel, DKIM-rotáció.
- API-kulcsok: IP-allowlist, helyes `validate:run` scope; `GET/POST/DELETE /v1/suppressions` (additív).
- Webhookok: eseményszerkesztő, titok-rotáció 24 órás türelmi ablakkal (`X-VentMail-Signature-Previous`), teszt-esemény, kézbesítési napló szűrőkkel.
- Napló: Message-ID, idővonal, CSV-export (alapból maszkolt címzett; teljes címhez `logs.export_pii` képesség).
- Suppression: külön listák, kötelező indoklás törléskor; panasz/leiratkozás visszavonhatatlan.
- Domain-statisztika (`domain_daily_stats`), infrastruktúra-nézet platform-adminoknak, appon belüli fejlesztői dokumentáció az OpenAPI-ból.

**Analitika**
- ECharts grafikonok, PNG-export minden grafikonon, „Top linkek CSV", levelezőkliens-bontás (saját osztályozó, nyers user-agent nem tárolódik).
- PDF-riport (Gotenberg) kampányra és időszakra, workspace-branding (logó PNG/JPEG/WebP ≤ 1 MB, színek), aláírt, 10 percig érvényes letöltőlink, a fájl 7 napig él.

**Fejlesztői eszközök**
- `npm run test:unit` (vitest 4.1.11 + happy-dom 20.14.5), `npm run screenshots` (app és mockup képernyőképek: `docs/screenshots/v1.1/`).

### Changed
- A kampány-indítás külön sorra és külön Horizon supervisorra került (`campaign-start`); a PDF-riport is (`reports`). A Horizon környezetenként explicit supervisor-listát kap (production: sending, background, campaign-start, reports; imports: imports, imports-inspect).
- Az import külön `worker-imports` konténerben fut (3 GB), a felmérés külön `imports-inspect` sorban; az XLSX-olvasás izolált gyerekfolyamatban, kemény memória- és időkorláttal.
- Idempotency-Key fenntartott előtagok a `/v1`-en (`campaign:`, `journey:`, `template-test:`, `invite:`, `optin:`, `smtp:`, `inbound-fwd-`, `dev-seed-`) → `400 IDEMPOTENCY_KEY_RESERVED` (OpenAPI dokumentálja).
- Aktív kampányhoz vagy journey-hez kötött sablon módosítása `template.publish` jogot kér.
- A bounce-ok a suppression listában egységesen `bounce` okkal (hard/soft a `detail` mezőben; a régi `hard_bounce`/`soft_bounce` olvasáskor normalizálódik; OpenAPI: additív `detail`).
- Composer `process-timeout` 900 s (a soros tesztsorozat meghaladta a 300 s-ot).
- A kontakt-import kérés-limitje: 140 MB az import-útvonalakon, 16 MB máshol.

### Fixed
- A kampány indítása a felületről nem hozott létre címzetteket (`StartCampaign`).
- A preference center mentése nem iratkoztatta le a lista nélküli kontaktot.
- API-kulcs scope: a felület `validate`-et adott, a route `validate:run`-t várt.
- A kampány-oldal variáns-hibája (`variant.variant` → `label`).
- Duplikált listanév 500-as hiba helyett validációs hibát ad.
- `Accept-Language` feldolgozás (a Symfony egyezés híján az első elemet adta).
- Mobil import-lépésjelző, DNS-tábla csonkolása, journey-paletta feliratok, tördelő sávok mobilon.

### Security
- Import: zip-bomba és XML-bomba védelem, DTD/entitás tiltás, kódolás- és bináris-hely ellenőrzés; hibaüzenet és `failed_jobs` nem szivárogtat PII-t (`RedactQueryException`, redaktáló failed-job tároló); CSV-képletinjekció elleni védelem.
- Verified-consent import után a `consents` sor `pending` marad (marketing consent nélkül nincs marketing-küldés).
- Hosztolt oldalak és a webes változat szigorú CSP-vel, sütik nélkül; PreSendGate a teszt-küldésen is.
- SMTP submission újra-ellenőrzi a hitelesítőt (visszavont/rotált → `421`); API-kulcs IP-allowlist ugyanazt a `401`-et adja, mint a rossz kulcs (nincs orákulum).
- Platform-szintű tiltás sosem látszik a `/v1/suppressions` végpontokon; napló-export alapból maszkolt.
- PDF-renderer hálózat nélküli, read-only, `cap_drop ALL` konténerben; éles környezetben a `fake` renderer az indulást állítja meg (fail-closed).
- Kampány-életciklus és sablon-zárak (`FOR UPDATE`/`FOR SHARE`, CAS) a versenyhelyzetek ellen; köteg-számlálás címzettenként legfeljebb egyszer.

### Deploy
- **Megosztott fájltár:** két külső volume (`ventmail-storage`, `ventmail-storage-public`) az app/worker/worker-imports/scheduler/ops konténerekben; a `web` csak a public részt látja, csak olvasva. Enélkül az import, a sablon-képek és a PDF élesben nem működne (D227).
- **Első deploy átállása:** a `deploy.sh` a régi szín fájljait (sablon-képek, privát fájlok) átmásolja a volume-okra, bájtra ellenőrzi, és csak utána távolítja el a régi színt. Hibánál a régi szín leállítva megmarad, minden további deploy tilos, amíg `./deploy.sh --migrate-storage` le nem fut (D254, D277–D300).
- **Gotenberg render sidecar:** `deploy/compose.render.yml` (`ventmail-render` projekt, `internal` háló, tag + digest pin, 1 GB). Új env: `ANALYTICS_PDF_RENDERER=gotenberg`, `GOTENBERG_URL`, `ANALYTICS_PDF_TIMEOUT`. Deploy után: `php artisan analytics:render-smoke`.
- **Memória:** egy szín 7,75 GB, blue/green átfedéssel +7,75 GB, + Gotenberg 1 GB ≈ 16,5 GB a 31 GB-os boxon (jóváhagyva, D252).
- **Rollback:** régebbi tagre visszalépéskor is a mostani `compose.prod.yml`/`compose.data.yml`/`compose.render.yml` maradjon a boxon; visszaállítás előtt a gráf-alapú journey-ket szüneteltetni kell (lásd `HUMAN-QUEUE.md`).
- Migrációk expand-only (új, nullable vagy alapértékes oszlopok és táblák); a `2026_10_13_140000` migráció a kiadás előtt, helyben bővült (sosem futott éles DB-n).

### Known limitations
- Natív dátummezők (import hozzájárulás-dátuma, napló szűrők) a böngésző formátumát követik, nem a profilét.
- Mobilon a táblák vízszintesen görgetnek (kártyanézet nincs); a kontakttábla egyszerűbb a mockupnál.
- A fejlesztői dokumentációból hiányzik a paramétertábla és a nyelvi kódminta-fülek; az API-referencia szövege csak magyar.
- A PDF-riport rendszerbetűket használ (OFL betűk beágyazása nyitott); a hőtérkép nem kerül a PDF-be.
- Bekötetlen journey-triggerek: `tag_added`, `tag_removed`, `field_changed` („hamarosan", nem publikálható).
- A sablon-képek és a riport-fájlok helyi megosztott volume-on élnek (ventVault-integráció nyitott); nincs avatar-kép.
- Az `@venture/sdk`-ban a suppressions metódusok és a `detail` mező még nincsenek meg.
- A teljes nyitott lista: `HUMAN-QUEUE.md`.

## [1.1.0] — 2026-10-12
- ventSSO-stílusú bejelentkezés, app-shell, statikus termékoldal az apexen (`ventmail.app`).

## [1.0.2] — 2026-10-12
- A szerepkörök az ellenőrzött ventSSO access tokenből jönnek; megszemélyesített (impersonated) munkamenet elutasítva.

## [1.0.1] — 2026-10-12
- Kijelentkezés gomb az app-shellben (Inertia-barát RP-initiated logout).

## [1.0.0] — 2026-10-12
- Első éles kiadás (`mail-ovh-01`).
