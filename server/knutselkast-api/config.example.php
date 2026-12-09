<?php
// Vul hieronder je eigen gegevens in. Zolang dat niet is gebeurd, werkt de API niet.
// Dit bestand blijft alleen op je hosting staan (niet in GitHub).
return [
    // MySQL-gegevens uit het controlepaneel van je hosting
    'dsn'     => 'mysql:host=localhost;dbname=JOUW_DATABASE;charset=utf8mb4',
    'db_user' => 'JOUW_GEBRUIKER',
    'db_pass' => 'JOUW_WACHTWOORD',

    // Beheerwachtwoord (minstens 12 tekens): hiermee log je in op beheer.html
    // om families aan te maken en sleutels uit te geven. Alleen voor jou.
    'admin_password' => 'kies-hier-een-lang-beheerwachtwoord',

    // Alleen nodig als je de knutselkast al gebruikte vóór er meerdere families waren:
    // je bestaande werkjes komen dan bij een familie met deze naam, en het oude
    // familie-wachtwoord blijft daarvoor werken als sleutel.
    'first_family_name' => 'Mijn familie',
    'password' => '',

    // Pushmeldingen: alleen nodig als je cronjob een webadres aanroept in plaats van
    // 'php cron.php'. Kies dan een lange willekeurige code (minstens 12 tekens).
    'cron_key' => '',

    // Alleen deze websites mogen de API gebruiken
    'origins' => ['https://knutselkast.coenlips.nl'],
];
