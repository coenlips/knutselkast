# Onze knutselkast

Een webapp om de kleurplaten, tekeningen en knutselwerkjes van de kinderen te bewaren.
Kinderen kunnen op de iPad zelf een foto maken; de app knipt het werkje automatisch uit.

- **App:** https://knutsels.coenlips.nl (GitHub Pages, map `docs/`)
- **Opslag:** https://knutselkast.coenlips.nl/api/ (PHP + MySQL op eigen hosting, map `server/api/`)

```
docs/                 → de app (wordt door GitHub Pages online gezet)
  index.html          → de hele app
  config.js           → adres van de API
  CNAME               → knutsels.coenlips.nl
  manifest.webmanifest, icon-*.png → app-icoon op het beginscherm
server/api/           → uploaden naar je hosting (knutselkast.coenlips.nl/api/)
  index.php           → de API
  config.example.php  → voorbeeld; kopieer naar config.php en vul in
  .htaccess           → beveiliging
  uploads/            → hier komen de foto's (niet rechtstreeks op te vragen)
```

## 1. De opslag op je hosting (knutselkast.coenlips.nl/api)

1. Maak in het controlepaneel van je hosting een **MySQL-database** aan en noteer
   databasenaam, gebruiker en wachtwoord.
2. Maak het subdomein **knutselkast.coenlips.nl** aan en zet er **HTTPS (SSL / Let's Encrypt)** aan.
3. Upload de map `server/api/` naar de webmap van dat subdomein, zodat
   `https://knutselkast.coenlips.nl/api/index.php` bestaat. Neem ook de verborgen
   `.htaccess`-bestanden mee.
4. Kopieer `config.example.php` naar `config.php` (op de hosting) en vul in:
   - de databasegegevens,
   - een **familie-wachtwoord** (lang, bv. drie losse woorden). Daarmee log je
     één keer in op elk toestel.
5. Zorg dat de map `uploads/` schrijfbaar is voor PHP (meestal al zo; anders rechten 755).
6. Test: open `https://knutselkast.coenlips.nl/api/?a=state` in je browser.
   Je hoort `{"error":"niet ingelogd"}` te zien. Dan werkt de database-koppeling.
   (De tabellen worden bij het eerste gebruik vanzelf aangemaakt.)

Vereisten: PHP 7.4 of hoger met PDO MySQL (standaard op vrijwel alle hosting).
Foto's worden in de app al verkleind tot max. ±2200 pixels (meestal 0,5–1,5 MB per werkje).

## 2. De app op GitHub Pages (knutsels.coenlips.nl)

1. Zet deze repository op GitHub (`coenlips/Knutselkast`).
2. Ga op GitHub naar **Settings → Pages**:
   - Source: **Deploy from a branch**
   - Branch: **main**, map **/docs** → Save
   - Custom domain: **knutsels.coenlips.nl** (staat al in `docs/CNAME`)
   - Zet **Enforce HTTPS** aan zodra dat kan (kan een kwartiertje duren).
3. Maak bij je domeinbeheer (DNS van coenlips.nl) een record aan:

   | Type  | Naam      | Waarde               |
   |-------|-----------|----------------------|
   | CNAME | knutsels  | coenlips.github.io.  |

4. Open https://knutsels.coenlips.nl, log in met het familie-wachtwoord en
   voeg onder **Kinderen** de namen toe.

## 3. Op de iPad en iPhone

Open https://knutsels.coenlips.nl in Safari → Deel → **Zet op beginscherm**.
Log één keer in met het familie-wachtwoord. Zet op de iPad de **kindmodus** aan;
je kiest dan een ouder-code van 4 cijfers waarmee je hem weer uitzet.

## Veiligheid

- Zonder familie-wachtwoord is niets te zien of te wijzigen; foto's zijn alleen via
  de API op te vragen met een geldige inlog.
- Na 5 foute inlogpogingen wacht de API 10 minuten.
- Alleen https://knutsels.coenlips.nl mag de API gebruiken (instelling `origins`).
- Toestel kwijt? Leeg dan de tabel `kk_tokens` in de database; alle toestellen
  moeten daarna opnieuw inloggen. Verander eventueel ook het familie-wachtwoord.

## Back-up

Maak af en toe een back-up van de database (tabellen `kk_…`) en de map `api/uploads/`.
