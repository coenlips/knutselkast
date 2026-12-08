<?php
// Kopieer dit bestand naar config.php (op je hosting) en vul je eigen gegevens in.
// config.php staat NIET in GitHub (zie .gitignore).
return [
    // MySQL-gegevens uit het controlepaneel van je hosting
    'dsn'     => 'mysql:host=localhost;dbname=JOUW_DATABASE;charset=utf8mb4',
    'db_user' => 'JOUW_GEBRUIKER',
    'db_pass' => 'JOUW_WACHTWOORD',

    // Familie-wachtwoord: hiermee log je één keer in op elk toestel (iPad, iPhone).
    // Kies iets langs dat je kinderen niet raden, bv. drie losse woorden.
    'password' => 'kies-hier-een-lang-familiewachtwoord',

    // Alleen deze websites mogen de API gebruiken
    'origins' => ['https://knutselkast.coenlips.nl'],
];
