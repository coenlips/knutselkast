# Veiligheid en onderhoud van de knutselkast

Laatste controle: 12 december 2026 (PHP-versie). Onderdelen van anderen: 11 december 2026.

## Gebruikte onderdelen van anderen

| Onderdeel | Versie in de knutselkast | Nieuwste (dec 2026) | Waar | Licentie | Waarvoor |
|---|---|---|---|---|---|
| QR Code Generator (Kazuhiko Arase) | 1.4.4 | 2.0.4 (`qrcode-generator`) | `docs/qrcode.js` | MIT | QR-code om een ander toestel te koppelen |
| Nunito (via @fontsource/nunito) | 5.3.1 | 5.3.1 | `docs/fonts/` | SIL OFL 1.1 | Lettertype voor de tekst |
| Baloo 2 (via @fontsource/baloo-2) | 5.3.1 | 5.3.1 | `docs/fonts/` | SIL OFL 1.1 | Lettertype voor de koppen |

`npm audit` op qrcode-generator 1.4.4: geen bekende kwetsbaarheden (11 december 2026).

Alle onderdelen staan op de eigen site. De app laadt niets van een CDN of een andere site, ook de lettertypes niet meer.

De server (`server/knutselkast-api/`) is gewone PHP zonder onderdelen van anderen. Wel belangrijk:

- **PHP-versie bij de hosting:** 8.6 (gecontroleerd op 12 december 2026). Kijk elke maand of die nog beveiligingsupdates krijgt. De API werkt met PHP 7.4 en hoger.
- **MySQL/MariaDB** wordt door de hosting bijgehouden.

## Wat er al goed geregeld is

- Familiesleutels zijn lang en willekeurig (16 tekens). De server bewaart alleen een sha256-hash ervan.
- Inlogtokens zijn 64 willekeurige tekens. Ook daarvan staat alleen de hash in de database.
- Pogingen zijn beperkt: na 5 foute sleutels of koppelcodes per IP is het 10 minuten dicht.
- Alle databasevragen met gebruikersinvoer gaan via `prepare()` (geen SQL-injectie).
- Elke familie ziet alleen haar eigen werkjes, kinderen en foto's: elke vraag aan de database filtert op de familie van het token.
- CORS alleen voor de eigen app (`origins` in `config.php`).
- Uploads alleen als echte jpg, png of webp (`getimagesize`) of als geluid (m4a, webm, ogg, herkend aan de eerste bytes).
- De map `uploads/` is niet rechtstreeks te openen (`.htaccess`; de API zet die er zelf neer als hij ontbreekt, plus een lege `index.html` tegen het opsommen van bestanden). Foto's en geluid komen alleen via de API, met een geldig token. Bestanden hebben een willekeurige naam van 32 tekens.
- `config.php` (met het databasewachtwoord en het beheerwachtwoord) staat niet in git en is via het web niet op te vragen (`.htaccess`). Dat geldt ook voor `push.php`.
- Beheer: wachtwoord van minstens 12 tekens, een beheertoken is 12 uur geldig. De beheerpagina bewaart het niet: wie de pagina verlaat of herlaadt, is uitgelogd.
- De knop naar de beheerpagina in de app is alleen een wegwijzer: de familie uit `admin_family` in `config.php` ziet hem, gasten en andere families niet. Rechten geeft hij niet.
- Een nieuwe sleutel voor een familie logt meteen alle toestellen van die familie uit.
- Opa en oma (gasten) hebben een eigen soort inlog in aparte tabellen. De server laat ze alleen doen wat in `guest_action()` staat: kijken, reageren, een eigen reactie weghalen, meldingen en uitloggen. Al het andere wordt geweigerd, ook als de app het zou vragen.
- Gasten krijgen van de server geen notities, geboortedatums, ouder-code of originele foto's (`guest_work()` heeft een lijst van velden die wel mogen; een nieuw veld blijft dus vanzelf verborgen).
- Een uitnodiging is een willekeurige code van 32 tekens achter het `#` in de link (komt niet in logboeken), werkt 7 dagen en 3 keer, en wordt alleen gehasht bewaard.
- Volgt een gast meer families, dan heeft hij per familie een losse inlog. De server koppelt families nooit aan elkaar.
- Een nieuwe familiesleutel stopt ook de meldingen op alle oude toestellen en trekt alle gasttoegang in.
- Koppelcodes (QR) zijn 10 minuten geldig en maximaal 3 keer te gebruiken.
- De cronjob via een webadres werkt alleen met de geheime `cron_key`.
- Teksten van gebruikers (titels, notities, namen, reacties) worden altijd ge-escaped voordat ze in de pagina komen.

## Verbeterd bij deze controle

1. **Content-Security-Policy** op `index.html` en `beheer.html`. De browser voert alleen scripts van de eigen site uit, plus precies de inline scripts van de app (herkend aan hun sha256-vingerafdruk). De pagina mag ook alleen met de eigen site en de API praten. De CSP wordt bij het online zetten automatisch toegevoegd door `tools/csp.py` (zie `.github/workflows/pages.yml`), omdat de vingerafdruk bij elke versie verandert.
2. **Lettertypes op de eigen site** in plaats van bij Google Fonts. Daardoor krijgt Google niet meer bij elk bezoek het IP-adres van de gebruiker.
3. **Pushmeldingen alleen naar echte pushdiensten**: Apple, Google, Mozilla en Microsoft. Daarvoor kon een ingelogd toestel de server naar elk https-adres laten sturen. De server volgt ook geen doorverwijzingen meer en gebruikt alleen https.
4. **Extra header op de API:** `X-Frame-Options: DENY` (naast `nosniff` en `no-referrer`).
5. **Foutmeldingen:** details van een serverfout (bijvoorbeeld van de database) gaan naar het foutenlog van de hosting, niet meer naar de app. PHP-meldingen komen nooit in het antwoord.
6. **Klaar voor nieuwere PHP:** geen `curl_close` meer (verouderd vanaf PHP 8.5).

## Kleine punten om te onthouden

- Foto's worden geladen met het token in het adres (`?t=...`), omdat een `<img>` geen header kan meesturen. Dat adres kan in de toegangslogboeken van de hosting staan.
- Een toestel blijft ingelogd tot je uitlogt of de familie een nieuwe sleutel krijgt. Dat is handig voor de iPad van de kinderen. Kwijtgeraakt toestel? Geef de familie een nieuwe sleutel via `beheer.html`.
- Er is geen maximum aan de totale hoeveelheid foto's per familie (wel 15 MB per bestand). Op `beheer.html` zie je per familie hoeveel ruimte er gebruikt wordt.
- Een gast kan met de korte code voor het beginscherm nog een toestel koppelen (samen hooguit 5) en die code dus ook aan een ander geven. De ouder ziet per gast het aantal toestellen en kan de gast verwijderen.
- Wat een gast al heeft gezien, opgeslagen of als schermafdruk heeft bewaard, is niet terug te halen. Foto's kunnen nog hooguit 7 dagen in het geheugen van de browser van de gast staan.
- De kindercode (kindermodus) is een kinderslot, geen echte beveiliging: iedereen in de familie kan hem omzeilen.
- De API zegt of een sleutel klopt. Dat is nodig om in te loggen. Raden wordt beperkt door het maximum aantal pogingen.

## Maandelijkse controle

1. Vergelijk de versies in de tabel hierboven met `npm view qrcode-generator version`, `npm view @fontsource/nunito version` en `npm view @fontsource/baloo-2 version`.
2. Zoek bij elk onderdeel naar beveiligingsmeldingen (GitHub Security Advisories, `npm audit`).
3. Controleer de PHP-versie bij de hosting.
4. Werk een onderdeel bij als er een beveiligingsprobleem is of als hij ver achterloopt. Test daarna de app.
5. Werk de datum en de tabel hierboven bij.
