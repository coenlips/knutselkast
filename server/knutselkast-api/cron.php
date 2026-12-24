<?php
/**
 * Cronjob: stuurt pushmeldingen over nieuw opgehangen werkjes.
 * Meestal gaat een melding al direct na het ophangen weg (via index.php); deze cronjob is het vangnet.
 * Laat dit elke paar minuten draaien, bijvoorbeeld elke 5 minuten:
 *   php /pad/naar/knutselkast-api/cron.php
 * Kan je host alleen een webadres aanroepen? Zet dan 'cron_key' in config.php en gebruik
 *   https://coenlips.nl/knutselkast-api/cron.php?key=JOUW_CRON_KEY
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { ini_set('display_errors', '0'); ini_set('log_errors', '1'); } // als webadres: fouten alleen in het log
require __DIR__ . '/push.php';

$cli = PHP_SAPI === 'cli';
function say(string $s): void { echo $s, "\n"; }

if (!is_file(__DIR__ . '/config.php')) { http_response_code(500); say('config.php ontbreekt'); exit(1); }
$cfg = require __DIR__ . '/config.php';
if (!$cli) {
    $key = trim((string) ($cfg['cron_key'] ?? ''));
    if (strlen($key) < 12) { http_response_code(403); say("geen toegang: zet 'cron_key' (minstens 12 tekens) in config.php"); exit; }
    if (!isset($_GET['key']) || $_GET['key'] === '') { http_response_code(403); say('geen toegang: ?key=... ontbreekt in het adres'); exit; }
    if (!hash_equals($key, trim((string) $_GET['key']))) { http_response_code(403); say('geen toegang: de code in het adres is anders dan cron_key in config.php'); exit; }
    header('Content-Type: text/plain; charset=utf-8');
}

// Gaat er iets mis, dan staat de reden in het antwoord (alleen te zien met de juiste cron_key, dus bijv. in de geschiedenis van cron-job.org)
// en in het foutlog van de server. Zonder dit gaf de server alleen een kale "500".
function fout(string $waar, Throwable $e): void
{
    $m = $waar . ': ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    error_log('knutselkast cron ' . $m);
    say('fout bij ' . $m);
}
$ok = true;
try {
    $pdo = new PDO($cfg['dsn'], $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    if (!$cli) http_response_code(500);
    fout('verbinden met de database', $e);
    exit(1);
}
try {
    foreach (push_process($pdo, $cfg) as $line) say($line);
} catch (Throwable $e) {
    $ok = false;
    fout('meldingen versturen', $e);
}
// Opruimen: IP-adressen van mislukte inlogpogingen na een dag, verlopen koppelcodes na 10 minuten.
// Ook als de meldingen hierboven misgingen.
try {
    $nu = (int) round(microtime(true) * 1000);
    $pdo->prepare('DELETE FROM kk_fails WHERE last < ?')->execute([$nu - 24 * 3600 * 1000]);
    $pdo->prepare('DELETE FROM kk_pair WHERE created < ?')->execute([$nu - 10 * 60000]);
    guest_purge($pdo); // gasten die een jaar niet kwamen
} catch (Throwable $e) { /* tabellen bestaan nog niet */ }
if (!$ok) { if (!$cli) http_response_code(500); exit(1); }
