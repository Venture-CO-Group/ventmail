# Feladat: mail-ovh-01 hardening + ventMail éles deploy (ventmail.app) + ventSSO bejelentkezés

Egy friss OVH dedikált szerveren (RISE sorozat, 2 lemez soft RAID 1, Ubuntu 24.04) kell élesíteni a ventMailt.

**Mi fut ezen a gépen:** a teljes ventMail: web/API app, worker, scheduler, Postgres, Redis és az MTA (a repó szerinti motor, várhatóan Postal). Más app nem kerül ide, mert a küldő IP-k reputációja a termék értéke.

**A ventSSO már él** (https://sso.ventureco.app, `ssh trust`, v1.2: claim-katalógus, consent). A ventMail bejelentkezése ezen keresztül működik.

**Infra-minták:** a `venture-infra` repó (`boxes/trust/`, `docs/RUNBOOK-trust.md`) mintáit vedd át (bootstrap, edge Caddy, Postgres, backup, deploy.sh rollbackkel). Ne írd őket újra.

**A trust boxtól eltérően:** ez a gép az OVH-nál van, nincs közös VPC a Vultrral. A ventSSO és a ventMail publikus HTTPS-en, TLS-sel és API kulccsal beszél egymással.

## Futtatási mód: autonóm, egy menetben

Megszakítás nélkül, egyben csinálod végig: felmérés, terv, hardening, infra, repó-módosítások, teljes tesztelés, merge, push, deploy, éles ellenőrzés. Közben nem kérdezel és nem vársz jóváhagyásra.

- **Terv és döntések:** a PLAN és a döntéseid indoklással a ventMail repó `docs/plans/deploy-ovh.md` fájljába kerülnek.
- **Tesztek:** modulonként megírod őket ("teszt előbb"), a teljes tesztelés a végén egyben fut.
- **Emberi lépések:** ami emberi lépést igényel, a HUMAN-QUEUE-ba kerül, és ahol lehet, nem blokkolja a többi munkát.

**Kényszer-STOP pontok** (csak ezeknél állsz meg, és pontosan megmondod, mit kell tennem):
- **S1 · DNS:** a rekordlistát én veszem fel.
- **S2 · PTR:** a reverse DNS-t én állítom be az OVH panelen.
- **S3 · GHCR token:** egy read-only (`read:packages`) token kell a szerverre. Egy parancsot adsz, amit én futtatok le a szerveren, a token nem kerül a chatbe.
- **S4 · Seed-címek:** ha a lenti paraméterekben nincsenek kitöltve, kérd el őket a tesztküldés előtt.

Hiba esetén ezeknél is megállsz:
- **F1:** a teljes tesztcsomag 3 javítási kör után sem zöld. Nincs merge és nincs deploy.
- **F2:** az éles ellenőrzés elbukik. Automatikus rollback, utána riport.
- **F3:** valamelyik IP feketelistán van. Ilyenkor IP-t cserélek.
- **F4:** a kimenő 25-ös port mégis zárva van.
- **F5:** destruktív művelet kellene éles adaton.

A STOP-ok alatt minden mást, ami tőlük nem függ, készíts elő, hogy a folytatás gyors legyen.

## Paraméterek

- **Első belépés:** `ssh ubuntu@141.95.64.117` az `~/.ssh/id_ed25519_venture_prod` kulccsal. Az OVH Ubuntu-sablonjában a root SSH tiltva van, a sudo jogú user az `ubuntu`.
- **SSH alias:** az `~/.ssh/config`-ba vedd fel a `mail` hostot a `trust` blokk mintájára: `HostName 141.95.64.117`, `IdentityFile ~/.ssh/id_ed25519_venture_prod`, `IdentitiesOnly yes`, `AddKeysToAgent yes`, `UseKeychain yes`. A user eleinte `ubuntu`, a hardening után `deploy`.
- **Fő IPv4 (tranzakciós pool):** `141.95.64.117`
- **Additional IP (marketing pool):** `141.95.64.254`
- **IPv6:** `2001:41d0:700:5c75::/64`. Csak a web/API forgalomhoz, SMTP-küldésre nem.
- **Saját IP-m** (SSH csak innen): `84.2.31.202`. Ez otthoni, változhat, ezért a runbookba kerüljön, hogyan frissítem.
- **ventMail repó:** `/Users/vezertamasdaniel/Developer/venture/ventmail`. Ha nem itt van, keresd meg a `venture/` alatt.
- **Registry:** `ghcr.io/venture-co-group/ventmail`
- **Webcímek:**
  - `app.ventmail.app` (web)
  - `api.ventmail.app` (API)
  - apex `ventmail.app` → 301 `app.ventmail.app`-ra
- **MTA hostnevek** (PTR, HELO és TLS is erre mutat): `mta-tx1.ventmail.app` → `141.95.64.117`, `mta-mk1.ventmail.app` → `141.95.64.254`
- **A Venture saját tranzakciós küldő domainje:** `notify.ventureco.app`, feladó `noreply@notify.ventureco.app`.
- **OIDC:** issuer `https://sso.ventureco.app`, kliens `ventmail`.
- **Seed-címek** (kizárólag ide mehet levél): `vezertamasdaniel@gmail.com`, `thanky@windowslive.com`. A mail-tester.com címet futáskor adom meg, ha kéred; ha nem kapsz ilyet, ez a pont kerüljön a HUMAN-QUEUE-ba.

## Kemény szabályok

1. **Titkok:** secret soha nem kerül chatbe, logba vagy commitba. A secreteket a szerveren generálod (`.env` fájl, `chmod 600`, owner `deploy`). A gépek közötti secret-átadás közvetlenül történik, például `ssh trust … | ssh mail …` csővel, a kimenet kiírása nélkül.
2. **Biztonsági alapok:** destruktív lépés csak az F5 szerint történhet. Az sshd módosításakor lockout-védelem kell: nyitott session, `sshd -t`, majd második kapcsolat tesztje. Minden script idempotens. Élesen csak tagelt CI-image futhat, pinelve.
3. **Tesztküldés:** levél kizárólag a seed-címekre mehet ki. Nincs listaimport, nincs kampány, nincs tömeges küldés, és a 300k-s listához nem nyúlsz. A `SENDING_LIVE` és a marketing-küldés flagje `false` marad, a seed-allowlist bekapcsolva. Ezeket csak én kapcsolom át.
4. **SMTP csak IPv4-en:** a kimenő SMTP IPv6-on le van tiltva.
5. **Két pool, soha nem keveredve:** a tranzakciós és a marketing forgalom külön IP-n, külön poolban, külön Return-Path/bounce domainnel megy. Ezt teszt bizonyítja.
6. **Nyitott portok:**
   - Hostra csak a `80`, `443` és `25` (bejövő bounce/DSN) publikálható.
   - A `587`/`465` csak akkor, ha a repó v1-ben támogatja az SMTP submissiont.
   - Ha az MTA host networkkel fut, minden belső szolgáltatása `127.0.0.1`-re bindel, és ezt `ss -tlnp` igazolja.
   - Docker esetén nincs `ports:` a Postgresen és a Redisen.
7. **ICMP nyitva:** az OVH a dedikált szervereket pinggel monitorozza. Ha az ICMP tiltva van, az OVH beavatkozást indíthat, ezért nem szabad blokkolni.
8. **Migrációk:** csak visszafelé kompatibilisek lehetnek (expand-only), hogy a rollback adatbázis-visszaállítás nélkül működjön.

## 0. Felmérés

**Szerver** (`ssh ubuntu@141.95.64.117`):
- `lsb_release -a`, `lsblk`, `cat /proc/mdstat`: a RAID 1 ép és szinkronizált-e; ha még épp szinkronizál, azt jelezd.
- `ip a`: megvan-e a fő IPv4 és az IPv6.
- Az Additional IP konfigurálva van-e már. Az OVH-n általában kézzel kell netplanba felvenni.
- `df -h`, `free -h`.

**Port 25:** `nc -4 -vz -w 7 gmail-smtp-in.l.google.com 25` és `nc -4 -vz -w 7 mx1.hotmail.com 25`. Ha bármelyik zárva van: F4.

**Feketelisták:** mindkét IP-t ellenőrizd a szerver saját resolverével (Spamhaus ZEN, Barracuda, SpamCop, UCEPROTECT L1–L3). Publikus resolveren a Spamhaus `127.255.255.254`-et ad, ezt kezeld. Ha valamelyik IP listán van: F3.

**Repó:**
- `CLAUDE.md`, `PHASE.md`, `HUMAN-QUEUE.md` és a spec sending-engine fejezete;
- a ténylegesen használt MTA-motor, a driverek és a `_LIVE` flagek;
- a PreSendGate, a domain-auth wizard és a suppression állapota;
- kell-e Meilisearch vagy Reverb;
- van-e SMTP submission;
- a hardcode-olt domainek (grep).

Az eredményt és a PLAN-t a `docs/plans/deploy-ovh.md`-be írod, és jóváhagyás nélkül folytatod.

## 1. Hardening (mail-ovh-01)

A `venture-infra` `bootstrap-host.sh` scriptjével, `boxes/mail/` alatt, az alábbi eltérésekkel:

- **Rendszer:**
  - hostname `mail-ovh-01`, timezone UTC, `systemd-timesyncd`;
  - `unattended-upgrades` csak security frissítésekre, automatikus reboot nélkül;
  - `deploy` user sudo joggal, a `venture_prod` kulccsal, docker csoportban.
- **Az `ubuntu` user:** a `deploy` működésének igazolása után letiltod (a fiók marad, a login megszűnik).
- **sshd:** `PermitRootLogin no`, `PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `AllowUsers deploy`, drop-in fájlban.
- **ufw (IPv4 és IPv6):**
  - default deny incoming;
  - nyitva: `80/tcp`, `443/tcp`, `443/udp`, `25/tcp` és ICMP;
  - `22/tcp` csak `84.2.31.202`-ről.
- **Additional IP:** tartósan, netplanban, reboot-állóan konfigurálod. Az OVH dokumentációja szerint dedikált szerveren alias IP-ként, virtuális MAC nélkül.
- **Docker és tár:**
  - Docker CE a hivatalos repóból, `daemon.json`: log rotáció, `live-restore`;
  - heti image- és builder-prune (volume-prune nélkül);
  - swap: ha a telepítő nem hozott létre, 4 GB swapfile `vm.swappiness=10`-zel.
- **RAID-figyelés:** az `mdadm` monitor be van kapcsolva. Az értesítés, amíg a ventMail nem küld, a szerver logjába megy, és HUMAN-QUEUE tétel lesz a riasztási csatornára.

## 2. MTA réteg

A repó szerinti motort telepíted (Postal esetén a hivatalos konténerekkel és a saját MariaDB-jével).

- **Két IP pool:**
  - `transactional`: `141.95.64.117`, HELO `mta-tx1.ventmail.app`;
  - `marketing`: `141.95.64.254`, HELO `mta-mk1.ventmail.app`.
- **Az MTA TLS-tanúsítványa** érvényes a HELO-nevekre (a Caddy tanúsítványát osztod meg vele, vagy külön ACME-t használsz).
- **Bejövő bounce, DSN és FBL** a 25-ös porton. A visszafordulások és a panaszok a ventMail suppression táblájába kerülnek.
- **Kezdeti rate limit** domain-csoportonként (Gmail, Microsoft, Yahoo, egyéb), óvatos értékekkel.
- **Resource limitek:** a gép nagy (32 GB RAM), de a limitek akkor is kellenek, hogy egy elszálló worker ne vigye el az MTA-t.

## 3. ventMail repó módosítások (branch: `feat/deploy-prod`)

**OIDC bejelentkezés a ventSSO-n keresztül:**
- provider `https://sso.ventureco.app`, kliens `ventmail`, scope-ok: `openid profile email`;
- a szerepkörök a `resource_access.ventmail.roles` claimből jönnek;
- a workspace-tagságot a ventMail saját `workspace_members` táblája kezeli;
- RP-initiated logout.

  **Tesztek:** login callback fake JWKS-szel; rossz issuer, rossz audience és lejárt token elutasítása; a role-mapping.
- **Proxy és URL-ek:** az issuer és minden URL configból jön, TrustProxies, `__Host-` session cookie. A tesztek ugyanazok, mint a ventSSO-nál.
- **Pool-szétválasztás:** teszt bizonyítja, hogy a `channel=transactional` üzenet soha nem mehet a marketing poolra, és fordítva, és hogy a Return-Path is poolonként külön van.
- **Küldési flagek:** a `SENDING_LIVE` és a marketing-küldés flagje alapból `false`, a `SEND_ALLOWLIST` env pedig mindenki mást elutasít. Teszt mindkét állapotra.
- **Production image és deploy:** a ventSSO mintája szerint: multi-stage Dockerfile; app, worker és scheduler role; `deploy/compose.prod.yml`; `deploy.sh` rollbackkel; GitHub Actions → GHCR.
- **ventSSO-driver előkészítése a ventSSO repóban** (branch `feat/ventmail-driver`):
  - a VentMail driver a `/v1/messages` endpointot hívja Idempotency-Key-jel, outbox mintával és újrapróbával;
  - feature flag mögött van, alapból a Null driver marad aktív;
  - tesztekkel.

  Élesen nem kapcsolod át (lásd a 6. pontot).

## 4. Deploy

- **Konténerek:** edge Caddy (`app.`, `api.`, az apex 301-gyel), saját Postgres, Redis, a GHCR pull (S3), majd a `deploy.sh`.
- **OIDC kliens a prod ventSSO-ban:** az `ssh trust` gépen, az admin felületen vagy artisan paranccsal hozod létre.
  - Redirect URI pontosan az, amit a kód használ.
  - A v1.2-es claim-katalógusban a ventMail csak a nevet és az e-mailt kéri (kötelezőként), céllal: "A fiókod azonosításához és a csapattagok megjelenítéséhez."
  - A client secret közvetlenül a mail box `.env`-jébe kerül, a fenti csöves módszerrel.
- **S1 · DNS:** pontos táblázatot adsz (típus, név, érték, TTL, cél), és megvárod, amíg a `dig` több resolverrel is egyezik. A lista elemei:
  - `app`, `api` és az apex: A és AAAA;
  - `mta-tx1` és `mta-mk1`: csak A rekord;
  - a `ventmail.app` SPF-je és DMARC-ja;
  - a `notify.ventureco.app` SPF-je (`ip4:141.95.64.117`), DKIM-je (2048 bit) és DMARC-ja (`p=none`, rua-val);
  - a Return-Path és a tracking domain CNAME-jei;
  - opcionálisan MTA-STS és TLS-RPT.
- **S2 · PTR:** megmondod, hol állítom be az OVH panelen (Network → Public IP Addresses → reverse DNS), mindkét IP-re. A beállítás után ellenőrzöd a forward-confirmed rDNS-t.
- **Workspace és küldő domain:** létrehozod a Venture rendszer-workspace-t, és felveszed a `notify.ventureco.app`-ot a domain-auth wizardban, amíg verified nem lesz.

## 5. Teljes tesztelés, kiadás, éles ellenőrzés

**Tesztelés egyben:**
- a teljes PHP tesztcsomag;
- statikus elemzés, `composer audit` és `npm audit`;
- Playwright E2E: bejelentkezés a prod ventSSO-n egy ideiglenes teszt-userrel, consent, dashboard, kijelentkezés;
- coderabbit, aikido, nightvision és pr-review-toolkit, ha CLI-ből elérhetők; ha nem, HUMAN-QUEUE tétel lesz.

Piros esetén javítasz és újrafuttatsz, legfeljebb 3 körben (utána F1).

**Kiadás:**
1. Merge `main`-be `--no-ff`-fel, push.
2. Tag `v1.0.0`, push, és `gh run watch` a GitHub Actions buildig.
3. Deploy előtt `pg_dump`, utána `deploy.sh v1.0.0`.
4. A ventSSO repóban a `feat/ventmail-driver` is merge és tag (patch verzió), deploy a trust boxra. A flag kikapcsolva marad, így éles hatása nincs.

**Éles ellenőrzés** (minden pont mellé bizonyíték, secret nélkül; ha bármi elbukik: rollback és F2):
1. A `https://app.ventmail.app` működik, a bejelentkezés a ventSSO-n keresztül megy, a consent képernyőn a név és az e-mail jelenik meg, és a kijelentkezés is működik.
2. Egy API teszt kulccs (`messages:send` scope) elfogad egy üzenetet, és az Idempotency-Key duplikált kérésre egy küldést eredményez.
3. Tranzakciós tesztlevél a Gmail és az Outlook seed-címre:
   - megérkezik az Inboxba;
   - SPF pass, DKIM pass és aligned, DMARC pass;
   - TLS-sel jön;
   - a küldő IP `141.95.64.117`, a HELO `mta-tx1.ventmail.app`.
4. Mail-tester eredmény legalább 9/10, ha megadtam címet.
5. Az allowlisten kívüli címzettet a rendszer elutasítja, a marketing pool pedig küldés-tiltott.
6. Bounce-teszt: a bounce feldolgozódik, a cím a suppression listára kerül, és a következő küldést a PreSendGate elutasítja.
7. A signed webhook HMAC-cel érkezik egy teszt-végpontra.
8. Porttérkép kívülről, IPv4-en és IPv6-on: csak a 22 (a saját IP-mről), a 25, a 80 és a 443 nyitott, a ping válaszol.
9. Reboot-teszt: mindkét IPv4 visszajön, a RAID ép, minden konténer elindul.
10. Rollback-teszt, és backup restore-teszt az app DB-re és az MTA DB-re is.

A végén a teszt-usert és a teszt API kulcsot töröld, és ezt igazold.

## 6. ventSSO e-mailek átkötése: csak előkészítés

- A Venture workspace-ben létrehozod a `ventsso` API kulcsot (`messages:send`, `templates:read`), és közvetlenül a trust box `.env`-jébe kerül. Felveszed a ventSSO auth-sablonjait (verifikáció, jelszó-reset, magic link, 2FA értesítés) HU/EN nyelven.
- A ventSSO driver-flagje **kikapcsolva marad**. Mivel a ventMailben a seed-allowlist aktív, élesben a valódi felhasználók levelei elutasításra kerülnének.
- HUMAN-QUEUE tétel a pontos átkapcsolási sorrenddel:
  1. warm-up indul;
  2. `SENDING_LIVE` be;
  3. az allowlist ki;
  4. a ventSSO driver-flag be;
  5. jelszó-reset teszt a saját fiókomra.

## 7. Leadandók

- `venture-infra`: `boxes/mail/` és `docs/RUNBOOK-mail.md`, benne:
  - deploy és rollback;
  - IP-csere, PTR és DNS;
  - az SSH-engedély frissítése, ha változik az IP-m;
  - **az OVH anti-spam (Vade) port 25-ös tiltásának kezelése:** riasztás, okfeltárás a Message-ID-k alapján, és csak utána feloldás a panelen vagy API-n, mert az ismételt tiltás egyre hosszabb;
  - feketelista-figyelés;
  - bounce- és complaint-kezelés;
  - a rate limitek emelése;
  - RAID-csere menete;
  - a `SENDING_LIVE` és az allowlist kezelése.
- `docs/WARMUP-PLAN.md` javaslatként, nem indítod el:
  - a 300k-s lista szegmentált, engagement-alapú warm-upja a marketing poolon;
  - a szükséges további IP-k száma;
  - napi volumen-lépcsők providerenként;
  - stop-feltételek: bounce > 2%, panasz > 0,1%, Postmaster-reputáció romlása;
  - lista-higiénia és re-permission kampány;
  - a GDPR-jogalap ellenőrzése a nem magyar részre.
- Frissített `CLAUDE.md` és `HUMAN-QUEUE.md` mindkét repóban, valamint a `docs/plans/deploy-ovh.md`.
- Záró riport, röviden:
  - a 10 pont pass/fail bontásban;
  - a meghozott döntések;
  - a nyitott HUMAN-QUEUE tételek prioritás szerint, várhatóan:
    - Google Postmaster Tools, Microsoft SNDS/JMRP, Yahoo CFL;
    - a DMARC `p=none` → `quarantine` ütemezése;
    - a warm-up indítása;
    - a ventSSO átkapcsolási sorrendje;
    - backup cél (OVH Backup Storage vagy Wasabi);
    - riasztási csatorna.
