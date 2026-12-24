# Onze knutselkast

Web-app om kleurplaten, tekeningen en knutselwerkjes van de kinderen als foto te bewaren, opgehangen op een muur. Kinderen maken op de iPad zelf een foto (kindmodus); de app knipt het werkje uit. Ouders gebruiken iPhone en iPad. Elke familie logt in met een eigen familiesleutel en ziet alleen haar eigen werkjes. Interface in het Nederlands.

- App: https://knutselkast.coenlips.nl (GitHub Pages, map `docs/`)
- Beheerpagina: https://knutselkast.coenlips.nl/beheer.html (families en sleutels)
- Server: https://coenlips.nl/knutselkast-api/ (PHP + MySQL op eigen hosting, map `server/knutselkast-api/`)

## Belangrijkste bestanden
- `docs/index.html` – de hele app (html, opmaak en script in één bestand)
- `docs/beheer.html` – beheerpagina
- `docs/config.js` – adres van de API (`KK_API`)
- `docs/sw.js` – service worker, alleen voor pushmeldingen (cachet niets)
- `docs/qrcode.js`, `docs/fonts/` – onderdelen van anderen, staan in VEILIGHEID.md
- `docs/manifest.webmanifest`, `docs/icon-*.png`, `docs/CNAME` – app-icoon en webadres
- `server/knutselkast-api/index.php` – de API
- `server/knutselkast-api/push.php`, `cron.php` – pushmeldingen en opruimen
- `server/knutselkast-api/.htaccess`, `uploads/.htaccess` – afscherming
- `server/knutselkast-api/config.example.php` – voorbeeld voor `config.php` (die staat niet in git)
- `tools/csp.py` – zet bij het online zetten de Content-Security-Policy in de pagina's
- `VEILIGHEID.md` – wat geregeld is en de maandelijkse controle

## Starten en testen
- Starten: `cd docs && python3 -m http.server 8000`, open http://localhost:8000
- Zonder server kun je niet inloggen; gebruik nooit een echte familiesleutel.
- Er zijn geen automatische tests in deze repo. Test met Playwright op een nagebootste iPhone en iPad.
- Schermafbeeldingen van tests horen buiten de repo.

## Versienummer
- Niets met de hand verhogen. Bij het online zetten vult de workflow `BUILD` in `docs/index.html`
  in en maakt `docs/version.txt`; de app ziet dan zelf dat er een nieuwe versie is.
- Laat `const BUILD='dev'` in `docs/index.html` precies zo staan, anders mislukt het online zetten.

## Online zetten
- Vanzelf: elke push naar `main` die iets in `docs/` of `tools/` verandert, staat binnen een paar minuten online.
  Op de iPad of iPhone daarna de app helemaal sluiten en opnieuw openen.
- Alleen `docs/` komt online; `server/`, `tools/`, README, VEILIGHEID.md, `.claude/` en CLAUDE.md niet.
- Zelf doen door Coen: na een wijziging in `server/` alles uit `server/knutselkast-api/` uploaden naar
  coenlips.nl/knutselkast-api/, ook de verborgen `.htaccess`-bestanden. `config.php` en de map `uploads/`
  op de hosting laten staan; die staan bewust niet in git.

## Vaste wensen
- Niet inzoomen door dubbeltikken: `touch-action: manipulation`.
- De app laadt niets van een CDN of een andere site, ook de lettertypes niet.
- Databasevragen met gebruikersinvoer altijd via `prepare()`; elke vraag filtert op de familie van het token.
- Gasten (opa en oma) mogen op de server alleen wat in `guest_action()` in `index.php` staat; een nieuw veld van een werkje is voor hen verborgen tot het in `guest_work()` staat.
- Teksten van gebruikers (titels, notities, namen, reacties) altijd escapen voordat ze in de pagina komen.
- Foto's en geluid alleen via de API met een geldig token, nooit rechtstreeks uit `uploads/`.
- Content-Security-Policy: alleen scripts van de eigen site en de inline scripts met hun vingerafdruk (`tools/csp.py`). Attributen als `onclick="…"` in de html werken daardoor niet.

## Werkwijze
- Werk op een eigen branch en open een pull request. Nooit rechtstreeks naar main: main gaat vanzelf live.
- Grote of riskante wijziging: eerst de subagent ontwerper, daarna akkoord van Coen op het plan.
- Elke wijziging: subagent tester (in energie-log: energietester), daarna subagent controleur. Los alles op wat MOET en laat het opnieuw controleren. Na twee rondes nog niet goed: stop en leg het uit.
- Alleen tekst of een kleur aangepast: testen is genoeg, de controleur mag je overslaan. Dit geldt niet voor energie-log.
- Samenvoegen met main alleen als Coen in dit gesprek zegt dat het live mag, en alleen als de tests op GitHub groen zijn (als de repo die heeft).
- Coen programmeert niet. Schrijf aan hem in eenvoudig Nederlands: wat er verandert, wat hij kan proberen en wat hij nog zelf moet doen.

## Vragen en sparren
- Stelt Coen een vraag of wil hij sparren over een idee: geef antwoord en verander niets. Geen branch, geen pull request.
- Leg het uit in gewone taal, zonder code. Lees eerst de code als het antwoord daarvan afhangt. Weet je iets niet zeker, zeg dat.
- Bij een idee: geef je eerlijke mening, ook als je het geen goed idee vindt. Zeg hoeveel werk het is en wat er mis kan gaan. Noem hooguit drie mogelijkheden, met je advies.
- Ga pas bouwen als Coen zegt dat het moet gebeuren. Dan geldt de Werkwijze hierboven.
