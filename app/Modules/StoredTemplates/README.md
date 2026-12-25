# StoredTemplates modul

**Sáv:** PLATFORM (Mailgun-kiváltás)

Tárolt sablonok API verziózással (Platform-oldal, a Template modul a Studio-oldal).

## Határok
- Minden entitás `workspace_id`-hez kötött, global scope-pal (Tenancy).
- Külső gazda csak interfész mögött; a fake teszttel fedett kontraktus.
- A modul nem épít saját identity / consent-banner / fájltár / számlázó / landing-page réteget.

## Állapot
Váz (M0-0). A tartalmat a saját packetje tölti fel — lásd `PHASE.md` és
`docs/ventmail-roadmap.md`.

## Változó-feltétel (v1.7.0)
A `template=` úton küldött tárolt sablonban egy szakasz a hívó egyetlen, legfelső szintű változója
szerint látszik: `ConditionalContent::open(['kind' => 'variable', 'field' => '<név>', 'op' => '<op>'])` …
`ConditionalContent::END`; op: `is_set`, `is_not_set`, `is_https_url`, `is_not_https_url`. A Studio
`field`/`segment` feltétele itt nem értékelődik ki (D58), a `/v1` saját törzse és az SMTP változatlan.
A `data-vm-notrack` jelölésű `<a>`-t a klikk-követés nem csomagolja be (tokenes, hitelesítő link), és a jelölő a
kiment levélből eltűnik. A hitelesítő változó `t:variables`-ben jöjjön; ha `v:`-ként érkezik és szerepel a
`sending.secret_variables`-ben, a fogadás a `t:`-be helyezi (sosem visszhangzik).
