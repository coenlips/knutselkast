<?php
/**
 * Cronjob: stuurt pushmeldingen over nieuw opgehangen werkjes.
 * Laat dit elke paar minuten draaien, bijvoorbeeld elke 5 minuten:
 *   php /pad/naar/knutselkast-api/cron.php
 * Kan je host alleen een webadres aanroepen? Zet dan 'cron_key' in config.php en gebruik
 *   https://coenlips.nl/knutselkast-api/cron.php?key=JOUW_CRON_KEY
 */
declare(strict_types=1);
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

$pdo = new PDO($cfg['dsn'], $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
push_tables($pdo);
// Niet twee keer tegelijk draaien.
if (!(int) $pdo->query("SELECT GET_LOCK('kk_push_cron', 0)")->fetchColumn()) { say('draait al'); exit; }

$subject = (string) ($cfg['push_contact'] ?? 'https://knutselkast.coenlips.nl');
$now = (int) round(microtime(true) * 1000);
$rows = $pdo->query('SELECT n, family, work, device, created FROM kk_push_queue ORDER BY n')->fetchAll();
if (!$rows) { say('niets te melden'); exit; }

$vapid = vapid_keys($pdo);
$byFam = [];
foreach ($rows as $r) $byFam[$r['family']][] = $r;
$sent = 0; $gone = 0;

foreach ($byFam as $fam => $items) {
    // Werkjes die al weer weggegooid zijn of ouder dan een dag: niet meer melden.
    $works = [];
    $st = $pdo->prepare("SELECT data FROM kk_docs WHERE family = ? AND col = 'works' AND id = ?");
    foreach ($items as $it) {
        if ($now - (int) $it['created'] > 24 * 3600 * 1000) continue;
        $st->execute([$fam, $it['work']]);
        $d = json_decode((string) ($st->fetchColumn() ?: ''), true);
        if (is_array($d)) $works[] = ['id' => $it['work'], 'device' => $it['device'], 'data' => $d];
    }
    if ($works) {
        $kidNames = [];
        $st = $pdo->prepare("SELECT id, data FROM kk_docs WHERE family = ? AND col = 'kids'");
        $st->execute([$fam]);
        foreach ($st->fetchAll() as $k) { $kd = json_decode($k['data'], true); $kidNames[$k['id']] = (string) ($kd['name'] ?? ''); }

        $subs = $pdo->prepare('SELECT hash, endpoint, p256dh, auth, device FROM kk_push_subs WHERE family = ?');
        $subs->execute([$fam]);
        foreach ($subs->fetchAll() as $sub) {
            // Het toestel dat het werkje ophing hoeft er zelf geen melding van te krijgen.
            $mine = array_values(array_filter($works, fn($w) => $w['device'] === '' || $w['device'] !== $sub['device']));
            if (!$mine) continue;
            $names = [];
            foreach ($mine as $w) {
                $ids = (array) ($w['data']['kids'] ?? [$w['data']['kid'] ?? '']);
                foreach ($ids as $id) $names[] = $kidNames[$id] ?? '';
            }
            $who = push_names($names);
            $n = count($mine);
            // De iPhone zet er zelf "from Knutselkast" onder, dus de titel zegt wát er nieuw is.
            if ($n === 1) {
                $title = $who !== '' ? "Nieuw werkje van $who" : 'Nieuw werkje';
                $body = 'Tik om het in de kast te bekijken.';
            } else {
                $title = "$n nieuwe werkjes";
                $body = ($who !== '' ? "Van $who. " : '') . 'Tik om ze in de kast te bekijken.';
            }
            $msg = ['title' => $title, 'body' => $body, 'tag' => 'kk-nieuw', 'work' => $n === 1 ? $mine[0]['id'] : ''];
            try {
                $code = push_send($vapid, $sub, $msg, $subject);
            } catch (Throwable $e) {
                say('fout: ' . $e->getMessage());
                continue;
            }
            if ($code === 404 || $code === 410) {
                $pdo->prepare('DELETE FROM kk_push_subs WHERE hash = ?')->execute([$sub['hash']]);
                $gone++;
            } elseif ($code >= 200 && $code < 300) {
                $sent++;
            } else {
                say("pushdienst gaf $code");
            }
        }
    }
    $pdo->prepare('DELETE FROM kk_push_queue WHERE family = ? AND n <= ?')->execute([$fam, max(array_column($items, 'n'))]);
}
say("verstuurd: $sent" . ($gone ? ", verlopen toestellen opgeruimd: $gone" : ''));
