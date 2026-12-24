# Onze knutselkast

Een webapp om de kleurplaten, tekeningen en knutselwerkjes van de kinderen te bewaren.
Kinderen kunnen op de iPad zelf een foto maken; de app knipt het werkje automatisch uit.

- **App:** https://knutselkast.coenlips.nl (GitHub Pages, map `docs/`)
- **Opslag:** https://coenlips.nl/knutselkast-api/ (PHP + MySQL op eigen hosting, map `server/knutselkast-api/`)

```
docs/                    → de app (wordt door GitHub Pages online gezet)
  index.html             → de hele app
  beheer.html            → beheerpagina: families aanmaken en sleutels uitgeven
  config.js              → adres van de API
  CNAME                  → knutselkast.coenlips.nl
  manifest.webmanifest, icon-*.png → app-icoon op het beginscherm
server/knutselkast-api/  → uploaden naar je hosting als coenlips.nl/knutselkast-api/
  index.php              → de API
  config.example.php     → voorbeeld; kopieer naar config.php en vul in
  .htaccess              → beveiliging
  uploads/               → hier komen de foto's (niet rechtstreeks op te vragen)
```

## 1. De opslag op je hosting (coenlips.nl/knutselkast-api)

1. Maak in het controlepaneel van je hosting een **MySQL-database** aan en noteer
   databasenaam, gebruiker en wachtwoord.
2. Upload de map `server/knutselkast-api/` naar de webmap van **coenlips.nl**, zodat
   `https://coenlips.nl/knutselkast-api/index.php` bestaat. Neem ook de verborgen
   `.htaccess`-bestanden mee (ook die in `uploads/`).
3. Kopieer `config.example.php` naar `config.php` (op de hosting) en vul in:
   - de databasegegevens,
   - een **beheerwachtwoord** (`admin_password`, minstens 12 tekens). Daarmee log je
     in op de beheerpagina om families en sleutels te maken.
4. Zorg dat de map `uploads/` schrijfbaar is voor PHP (meestal al zo; anders rechten 755).
5. Controleer dat coenlips.nl via **https** werkt (nodig, want de app draait op https).
6. Test: open `https://coenlips.nl/knutselkast-api/?a=state` in je browser.
   Je hoort `{"error":"niet ingelogd"}` te zien. Dan werkt de database-koppeling.
   (De tabellen worden bij het eerste gebruik vanzelf aangemaakt.)

Vereisten: PHP 7.4 of hoger met PDO MySQL (standaard op vrijwel alle hosting).
Foto's worden in de app al verkleind tot max. ±2200 pixels (meestal 0,5–1,5 MB per werkje).

## 2. De app op GitHub Pages (knutselkast.coenlips.nl)

1. Ga op GitHub naar **Settings → Pages**:
   - Source: **GitHub Actions** (de workflow `.github/workflows/pages.yml` zet de map `docs/` online)
   - Custom domain: **knutselkast.coenlips.nl** (staat al in `docs/CNAME`)
   - Zet **Enforce HTTPS** aan zodra dat kan (kan een kwartiertje duren).
2. Maak bij je domeinbeheer (DNS van coenlips.nl) een record aan:

   | Type  | Naam      | Waarde               |
   |-------|-----------|----------------------|
   | CNAME | knutselkast | coenlips.github.io.  |

3. Open https://knutselkast.coenlips.nl/beheer.html, log in met het beheerwachtwoord (de gebruikersnaam `beheerder` staat al ingevuld, voor je wachtwoordmanager)
   en maak een familie aan (zie hieronder).

## Families en sleutels

Elke familie heeft een eigen **familiesleutel** (bv. `K7QM-3XRT-P2HD-9WNE`) en ziet
alleen haar eigen kinderen en werkjes.

- **Beheerpagina:** https://knutselkast.coenlips.nl/beheer.html
- **Knop in de app:** zet in `config.php` bij `admin_family` de naam van je eigen familie, precies zoals op de
  beheerpagina. Alleen die familie ziet dan bij Instellingen de knop *Families en sleutels*. Het beheerwachtwoord
  blijft nodig. Wijzig je de familienaam, pas dan ook deze regel aan.
- **Nieuwe familie:** vul een naam in → *Sleutel maken*. De sleutel staat maar één keer
  in beeld (hij wordt alleen versleuteld bewaard). Kopieer de sleutel of de complete
  uitnodiging en stuur die naar de familie.
- **Sleutel kwijt of uitgelekt:** *Nieuwe sleutel*. Alle toestellen van die familie
  worden uitgelogd, krijgen geen meldingen meer en moeten met de nieuwe sleutel opnieuw inloggen.
- **Blokkeren:** de familie kan tijdelijk niet meer inloggen; de gegevens blijven bewaard.
- **Verwijderen:** alle werkjes en foto's van die familie worden definitief gewist
  (je moet ter bevestiging de naam intypen).
- Hoofd- en kleine letters, spaties en streepjes in de sleutel maken niet uit.

## Opa en oma

Een ouder nodigt opa of oma zelf uit: Instellingen → *Opa of oma uitnodigen* → naam invullen → link sturen of
QR-code laten scannen. Opa en oma kunnen kijken, luisteren, reageren en meldingen krijgen, maar niets veranderen.

- Een link werkt 7 dagen en 3 keer. Bij *Nieuwe link* vervalt de vorige.
- Op een iPhone of iPad krijgt de gast een korte code (10 minuten, 1 keer) om de app op het beginscherm in te loggen.
- Een gast heeft hooguit 5 toestellen. In Instellingen zie je per gast hoeveel het er zijn.
- Opa en oma kunnen meer families volgen: elke familie nodigt ze apart uit, en in de app wisselen ze bovenaan van kast.
- *Verwijderen* logt alle toestellen van die gast uit en stopt de meldingen. Reacties blijven hangen.
- Een jaar niet gekeken: de toegang vervalt vanzelf. Een nieuwe familiesleutel trekt ook alle gasttoegang in.
- De tabellen (`kk_guest…`) maakt de server vanzelf aan. Bestaande gegevens veranderen niet.

**Overstappen van de oude versie (één familie):** bij de eerste aanroep van de nieuwe
`index.php` worden alle bestaande gegevens ondergebracht in de familie `first_family_name`.
Het oude `password` uit `config.php` wordt de sleutel van die familie, en toestellen
die al ingelogd zijn blijven gewoon ingelogd. Daarna kun je via de beheerpagina een
nieuwe sleutel voor je eigen familie maken.

## Wijzigingen doorvoeren

- **App** (`docs/`): elke push naar `main` staat binnen een paar minuten online.
  Op de iPad/iPhone de app even helemaal sluiten en opnieuw openen.
- **API** (`server/knutselkast-api/`): na een wijziging `index.php` opnieuw uploaden
  naar coenlips.nl/knutselkast-api/. Laat `config.php` en de map `uploads/` op de
  hosting staan; die zitten bewust niet in GitHub.

## 3. Op de iPad en iPhone

Open https://knutselkast.coenlips.nl in Safari → Deel → **Zet op beginscherm**.
Log één keer in met de familiesleutel. (Uitloggen: Kinderen → *Dit toestel*.) Zet op de iPad de **kindmodus** aan;
je kiest dan een ouder-code van 4 cijfers waarmee je hem weer uitzet.

## Veiligheid

- Zonder familiesleutel is niets te zien of te wijzigen; foto's zijn alleen via
  de API op te vragen met een geldige inlog, en alleen door de eigen familie.
- Sleutels en inlogtokens worden alleen als hash (sha256) bewaard.
- Een beheer-inlog stopt zodra je de beheerpagina verlaat (en altijd na 12 uur) en kan geen familiegegevens lezen.
- Na 5 foute inlogpogingen wacht de API 10 minuten.
- Alleen https://knutselkast.coenlips.nl mag de API gebruiken (instelling `origins`).
- Toestel kwijt? Geef die familie op de beheerpagina een *Nieuwe sleutel*; alle
  toestellen van die familie moeten daarna opnieuw inloggen.

## Back-up

Maak af en toe een back-up van de database (tabellen `kk_…`) en de map `knutselkast-api/uploads/`.
