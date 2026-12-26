<?php
/**
 * Knutselkast API (meerdere families)
 * Verbindt de app met je MySQL-database en bewaart de foto's.
 * Staat in de map knutselkast-api op coenlips.nl (https://coenlips.nl/knutselkast-api/)
 * Werkt met PHP 7.4 en hoger.
 *
 * Elke familie logt in met een eigen sleutel en ziet alleen haar eigen werkjes.
 * Families en sleutels beheer je op de beheerpagina (beheer.html) met het beheerwachtwoord.
 *
 * Gasten (opa en oma) komen binnen met een uitnodiging van de familie. Ze hebben een eigen soort inlog
 * (kk_guest_tokens, dus niet kk_tokens) en mogen alleen wat in guest_action() staat.
 */
declare(strict_types=1);

// Meldingen van PHP (zoals 'deprecated' bij een nieuwere PHP-versie) nooit in het antwoord: dat breekt de JSON voor de app.
// Ze komen wel in het foutenlog van de hoster.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

function early_fail(string $msg): void
{
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
// Elke fout als leesbare melding teruggeven (ook voor de app, dus met CORS-headers).
// Details (bijvoorbeeld van de database) gaan naar het foutenlog van de hoster, niet naar de app.
set_exception_handler(function (Throwable $e): void {
    error_log('knutselkast: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    $waar = $e instanceof ParseError ? ' (in ' . basename($e->getFile()) . ', regel ' . $e->getLine() . ')' : '';
    early_fail('serverfout' . $waar . '. Kijk in het foutenlog van de hosting voor details.');
});
if (!is_file(__DIR__ . '/config.php')) {
    $cfg = ['origins' => ['https://knutselkast.coenlips.nl']];
} else {
    $cfg = require __DIR__ . '/config.php';
    if (!is_array($cfg)) $cfg = [];
}
/* ---------- CORS: alleen de eigen app mag de API gebruiken ---------- */
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, (array) ($cfg['origins'] ?? ['https://knutselkast.coenlips.nl']), true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (!is_file(__DIR__ . '/config.php')) early_fail('config.php ontbreekt (kopieer config.example.php)');
$ADMIN_PW = (string) ($cfg['admin_password'] ?? '');
if (($cfg['db_user'] ?? '') === 'JOUW_GEBRUIKER') early_fail('vul config.php in: databasegegevens');
if (strlen($ADMIN_PW) < 12 || $ADMIN_PW === 'kies-hier-een-lang-beheerwachtwoord') {
    early_fail('vul config.php in: een beheerwachtwoord (admin_password) van minstens 12 tekens');
}

require __DIR__ . '/push.php';
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

function out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400): void
{
    out(['error' => $msg], $code);
}
function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 200000) fail('te groot', 413);
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}
function now(): int
{
    return (int) round(microtime(true) * 1000);
}
function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '?'), 0, 64);
}
function rid(int $bytes = 8): string
{
    return bin2hex(random_bytes($bytes));
}
// Sleutels: hoofdletters/cijfers, streepjes en spaties tellen niet mee.
function norm_key(string $k): string
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($k)) ?? '';
}
function key_hash(string $k): string
{
    return hash('sha256', 'kk-key:' . norm_key($k));
}
function new_key(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // zonder 0/O en 1/I
    $s = '';
    for ($i = 0; $i < 16; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
    return implode('-', str_split($s, 4));
}

/* ---------- database ---------- */
try {
    $pdo = new PDO($cfg['dsn'], $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    fail('geen verbinding met de database', 500);
}

/* ---------- tabellen aanmaken / bijwerken (gaat vanzelf) ---------- */
$pdo->exec("CREATE TABLE IF NOT EXISTS kk_meta (k VARCHAR(32) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL) DEFAULT CHARSET=utf8mb4");
$ver = (int) ($pdo->query("SELECT v FROM kk_meta WHERE k = 'schema'")->fetchColumn() ?: 0);
if ($ver < 2) {
    $has = function (string $t) use ($pdo): bool {
        return (bool) $pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn();
    };
    $hasCol = function (string $t, string $c) use ($pdo): bool {
        return (bool) $pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c))->fetchColumn();
    };
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_families (
        id VARCHAR(32) NOT NULL PRIMARY KEY, name VARCHAR(80) NOT NULL, key_hash CHAR(64) NOT NULL UNIQUE,
        created BIGINT NOT NULL, disabled TINYINT NOT NULL DEFAULT 0) DEFAULT CHARSET=utf8mb4");
    // versie 1 (één familie) → versie 2: kolom 'family' toevoegen
    if ($has('kk_docs') && !$hasCol('kk_docs', 'family')) {
        $pdo->exec("ALTER TABLE kk_docs ADD family VARCHAR(32) NOT NULL DEFAULT '' FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (family, col, id)");
    }
    if ($has('kk_files') && !$hasCol('kk_files', 'family')) {
        $pdo->exec("ALTER TABLE kk_files ADD family VARCHAR(32) NOT NULL DEFAULT '' AFTER id, ADD INDEX (family)");
    }
    if ($has('kk_tokens') && !$hasCol('kk_tokens', 'family')) {
        $pdo->exec("ALTER TABLE kk_tokens ADD family VARCHAR(32) NOT NULL DEFAULT '' AFTER hash, ADD INDEX (family)");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_docs (
        family VARCHAR(32) NOT NULL, col VARCHAR(20) NOT NULL, id VARCHAR(64) NOT NULL, data MEDIUMTEXT NOT NULL, updated BIGINT NOT NULL,
        PRIMARY KEY (family, col, id)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_files (
        id CHAR(32) NOT NULL PRIMARY KEY, family VARCHAR(32) NOT NULL, ext VARCHAR(4) NOT NULL, bytes INT NOT NULL, created BIGINT NOT NULL,
        INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_tokens (
        hash CHAR(64) NOT NULL PRIMARY KEY, family VARCHAR(32) NOT NULL, created BIGINT NOT NULL, device VARCHAR(100) NOT NULL DEFAULT '',
        INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_fails (
        ip VARCHAR(64) NOT NULL PRIMARY KEY, n INT NOT NULL, last BIGINT NOT NULL) DEFAULT CHARSET=utf8mb4");
    // Bestaande gegevens (van vóór meerdere families) horen bij de eerste familie.
    $old = (int) $pdo->query("SELECT (SELECT COUNT(*) FROM kk_docs WHERE family = '') + (SELECT COUNT(*) FROM kk_files WHERE family = '') + (SELECT COUNT(*) FROM kk_tokens WHERE family = '')")->fetchColumn();
    if ($old > 0) {
        $legacy = (string) ($cfg['password'] ?? '');
        $kh = key_hash($legacy !== '' ? $legacy : new_key());
        // Als een eerdere poging al een familie had gemaakt: die gebruiken.
        $st = $pdo->prepare('SELECT id FROM kk_families WHERE key_hash = ?');
        $st->execute([$kh]);
        $fid = (string) ($st->fetchColumn() ?: '');
        if ($fid === '') {
            $fid = rid();
            $pdo->prepare('INSERT INTO kk_families (id, name, key_hash, created) VALUES (?, ?, ?, ?)')
                ->execute([$fid, (string) ($cfg['first_family_name'] ?? 'Eerste familie'), $kh, now()]);
        }
        foreach (['kk_docs', 'kk_files', 'kk_tokens'] as $t) {
            $pdo->prepare("UPDATE `$t` SET family = ? WHERE family = ''")->execute([$fid]);
        }
    }
    $pdo->exec("REPLACE INTO kk_meta (k, v) VALUES ('schema', '2')");
}
if ($ver < 3) { // pushmeldingen
    push_tables($pdo);
    $pdo->exec("REPLACE INTO kk_meta (k, v) VALUES ('schema', '3')");
}
if ($ver < 4) { // koppelcodes (QR) voor een nieuw toestel
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_pair (
        hash CHAR(64) NOT NULL PRIMARY KEY, family VARCHAR(32) NOT NULL, created BIGINT NOT NULL, uses INT NOT NULL DEFAULT 0,
        INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("REPLACE INTO kk_meta (k, v) VALUES ('schema', '4')");
}
if ($ver < 5) { // gasten (opa en oma): alleen nieuwe tabellen, bestaande gegevens blijven zoals ze zijn
    // Staat ook in push.php, maar tijdens het uploaden kan daar nog even de oude versie van staan.
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_guest_push (
        hash CHAR(64) NOT NULL, guest VARCHAR(32) NOT NULL, family VARCHAR(32) NOT NULL, tok CHAR(64) NOT NULL, endpoint TEXT NOT NULL,
        p256dh VARCHAR(128) NOT NULL, auth VARCHAR(64) NOT NULL, created BIGINT NOT NULL,
        PRIMARY KEY (hash, guest), INDEX (family), INDEX (tok)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_guests (
        id VARCHAR(32) NOT NULL PRIMARY KEY, family VARCHAR(32) NOT NULL, name VARCHAR(80) NOT NULL,
        created BIGINT NOT NULL, invited BIGINT NOT NULL, seen BIGINT NOT NULL DEFAULT 0, INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_guest_tokens (
        hash CHAR(64) NOT NULL PRIMARY KEY, guest VARCHAR(32) NOT NULL, family VARCHAR(32) NOT NULL, created BIGINT NOT NULL,
        used BIGINT NOT NULL, device VARCHAR(100) NOT NULL DEFAULT '', INDEX (guest), INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_guest_invites (
        hash CHAR(64) NOT NULL PRIMARY KEY, guest VARCHAR(32) NOT NULL, family VARCHAR(32) NOT NULL, kind VARCHAR(8) NOT NULL,
        expires BIGINT NOT NULL, uses INT NOT NULL, INDEX (guest), INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_guest_comments (
        id VARCHAR(40) NOT NULL PRIMARY KEY, family VARCHAR(32) NOT NULL, work VARCHAR(64) NOT NULL, guest VARCHAR(32) NOT NULL,
        name VARCHAR(80) NOT NULL, txt VARCHAR(800) NOT NULL, at BIGINT NOT NULL, INDEX (family, work)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("REPLACE INTO kk_meta (k, v) VALUES ('schema', '5')");
}
const PAIR_MINUTES = 10; // zo lang is een koppelcode geldig
const PAIR_USES = 3;     // zo vaak mag hij gebruikt worden (Safari én beginscherm-app)
function pair_hash(string $code): string
{
    return hash('sha256', 'kk-pair:' . norm_key($code));
}

/* ---------- gasten: opa en oma ---------- */
const INVITE_DAYS = 7;       // zo lang werkt de link uit een uitnodiging
const INVITE_USES = 3;       // zo vaak mag hij gebruikt worden (bijvoorbeeld telefoon en tablet)
const GUEST_CODE_MINUTES = 10; // korte code waarmee een gast de app op zijn eigen beginscherm inlogt
const GUEST_MAX = 20;        // gasten per familie
const GUEST_DEVICES = 5;     // toestellen per gast; bij meer vervalt het langst niet gebruikte
const GUEST_COMMENTS = 20;   // reacties per gast bij één werkje
function invite_hash(string $code): string
{
    return hash('sha256', 'kk-invite:' . norm_key($code));
}
/* Alle toegang van gasten intrekken: van een hele familie, of van één gast. Reacties blijven hangen. */
function guest_revoke(PDO $pdo, string $col, string $id): void
{
    $col = $col === 'guest' ? 'guest' : 'family';
    foreach (['kk_guest_invites', 'kk_guest_tokens', 'kk_guest_push'] as $t) $pdo->prepare("DELETE FROM `$t` WHERE $col = ?")->execute([$id]);
}
/* Uitnodiging inwisselen. De teller gaat in één stap omlaag, zodat hij nooit vaker werkt dan bedoeld. */
function guest_join(PDO $pdo, string $code, string $device): ?array
{
    if (!in_array(strlen(norm_key($code)), [8, 32], true)) return null;
    $h = invite_hash($code);
    $st = $pdo->prepare('UPDATE kk_guest_invites SET uses = uses - 1 WHERE hash = ? AND uses > 0 AND expires > ?');
    $st->execute([$h, now()]);
    if ($st->rowCount() !== 1) return null;
    $st = $pdo->prepare('SELECT g.id, g.name, g.family, f.name AS fname, f.disabled FROM kk_guest_invites i
        JOIN kk_guests g ON g.id = i.guest JOIN kk_families f ON f.id = g.family WHERE i.hash = ?');
    $st->execute([$h]);
    $g = $st->fetch();
    if (!$g) return null;
    if ((int) $g['disabled']) fail('deze familie is geblokkeerd', 403);
    // De teller van foute pogingen blijft staan: een gast kan zelf codes maken, en mag daarmee het maximum niet omzeilen.
    $t = bin2hex(random_bytes(32));
    $n = now();
    $pdo->prepare('INSERT INTO kk_guest_tokens (hash, guest, family, created, used, device) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([hash('sha256', $t), $g['id'], $g['family'], $n, $n, substr($device, 0, 100)]);
    $pdo->prepare('UPDATE kk_guests SET seen = ? WHERE id = ?')->execute([$n, $g['id']]);
    $st = $pdo->prepare('SELECT hash FROM kk_guest_tokens WHERE guest = ? ORDER BY used DESC, created DESC');
    $st->execute([$g['id']]);
    foreach (array_slice($st->fetchAll(PDO::FETCH_COLUMN), GUEST_DEVICES) as $old) guest_logout($pdo, $old);
    return ['token' => $t, 'guest' => ['name' => $g['name']], 'family' => ['id' => $g['family'], 'name' => $g['fname']]];
}
function guest_logout(PDO $pdo, string $hash): void
{
    $pdo->prepare('DELETE FROM kk_guest_push WHERE tok = ?')->execute([$hash]);
    $pdo->prepare('DELETE FROM kk_guest_tokens WHERE hash = ?')->execute([$hash]);
}
/* Reacties van gasten, per werkje. Hun id begint met 'g-', zodat ze nooit in het werkje zelf worden opgeslagen. */
function guest_comments(PDO $pdo, string $fam, string $me = ''): array
{
    $st = $pdo->prepare('SELECT id, work, guest, name, txt, at FROM kk_guest_comments WHERE family = ? ORDER BY at');
    $st->execute([$fam]);
    $res = [];
    foreach ($st->fetchAll() as $c) {
        $x = ['id' => $c['id'], 'n' => $c['name'], 't' => $c['txt'], 'at' => (int) $c['at'], 'g' => 1];
        if ($me !== '' && $c['guest'] === $me) $x['mine'] = 1;
        $res[$c['work']][] = $x;
    }
    return $res;
}
function with_comments(array $work, array $extra): array
{
    if (!$extra) return $work;
    $all = array_merge(array_values(array_filter((array) ($work['comments'] ?? []), 'is_array')), $extra);
    usort($all, fn($a, $b) => (int) ($a['at'] ?? 0) <=> (int) ($b['at'] ?? 0));
    $work['comments'] = $all;
    return $work;
}
/* Alleen deze velden gaan naar een gast. Dus geen notitie, geen originele foto en geen geboortedatum. */
function guest_pick(array $d, array $fields): array
{
    return array_intersect_key($d, array_flip($fields));
}
function guest_work(array $d): array
{
    $w = guest_pick($d, ['kid', 'kids', 'kind', 'title', 'date', 'img', 'thumb', 'ar', 'audio', 'audioDur', 'fav', 'stickers', 'created']);
    if (is_array($d['photos'] ?? null)) {
        $w['photos'] = [];
        foreach ($d['photos'] as $p) if (is_array($p)) $w['photos'][] = guest_pick($p, ['img', 'thumb', 'ar']);
    }
    $w['comments'] = [];
    foreach ((array) ($d['comments'] ?? []) as $c) if (is_array($c)) $w['comments'][] = guest_pick($c, ['id', 'n', 't', 'at']);
    return $w;
}
function guest_may_see(PDO $pdo, string $fam, string $file): bool
{
    $st = $pdo->prepare("SELECT data FROM kk_docs WHERE family = ? AND col = 'works' AND data LIKE ?");
    $st->execute([$fam, "%$file%"]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) {
        $w = guest_work((array) json_decode((string) $j, true));
        $ok = [$w['img'] ?? '', $w['thumb'] ?? '', $w['audio'] ?? ''];
        foreach ($w['photos'] ?? [] as $p) array_push($ok, $p['img'] ?? '', $p['thumb'] ?? '');
        if (in_array($file, $ok, true)) return true;
    }
    return false;
}

const COLS = ['kids', 'works', 'settings'];
const ADMIN = '*beheer*';
const MIMES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'm4a' => 'audio/mp4', 'webm' => 'audio/webm', 'ogg' => 'audio/ogg'];
$UPLOADS = __DIR__ . '/uploads';
$action = (string) ($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- bescherming tegen raden ---------- */
const FAIL_KEEP_MS = 24 * 3600 * 1000; // IP-adressen van mislukte pogingen: na een dag weg (zie de privacyverklaring)
function purge_old(PDO $pdo): void
{
    $pdo->prepare('DELETE FROM kk_fails WHERE last < ?')->execute([now() - FAIL_KEEP_MS]);
    $pdo->prepare('DELETE FROM kk_pair WHERE created < ?')->execute([now() - PAIR_MINUTES * 60000]);
    try { guest_purge($pdo); } catch (Throwable $e) { error_log('knutselkast opruimen: ' . $e->getMessage()); } // opruimen mag inloggen en kijken nooit tegenhouden
}
function check_fails(PDO $pdo): void
{
    purge_old($pdo);
    $st = $pdo->prepare('SELECT n, last FROM kk_fails WHERE ip = ?');
    $st->execute([client_ip()]);
    $f = $st->fetch();
    if ($f && (int) $f['n'] >= 5 && now() - (int) $f['last'] < 10 * 60 * 1000) fail('te vaak geprobeerd', 429);
}
function add_fail(PDO $pdo): void
{
    $pdo->prepare('INSERT INTO kk_fails (ip, n, last) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE n = IF(last < ?, 1, n + 1), last = VALUES(last)')
        ->execute([client_ip(), now(), now() - 10 * 60 * 1000]);
    usleep(800000);
}
/* $wis: alleen na de echte familiesleutel of het beheerwachtwoord de teller van foute pogingen op nul zetten.
   Na een koppelcode niet: die kan iedereen van de familie zelf maken, en zo zou het maximum te omzeilen zijn. */
function issue_token(PDO $pdo, string $family, string $device, bool $wis = false): string
{
    if ($wis) $pdo->prepare('DELETE FROM kk_fails WHERE ip = ?')->execute([client_ip()]);
    $t = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO kk_tokens (hash, family, created, device) VALUES (?, ?, ?, ?)')
        ->execute([hash('sha256', $t), $family, now(), substr($device, 0, 100)]);
    return $t;
}

/* ---------- inloggen: familie met sleutel, beheerder met beheerwachtwoord ---------- */
if ($action === 'login' || $action === 'admin_login') {
    if ($method !== 'POST') fail('POST verwacht', 405);
    check_fails($pdo);
    $b = body();
    if ($action === 'admin_login') {
        $pw = (string) ($b['password'] ?? '');
        if ($pw === '' || !hash_equals(hash('sha256', $ADMIN_PW), hash('sha256', $pw))) {
            add_fail($pdo);
            fail('onjuist wachtwoord', 403);
        }
        out(['token' => issue_token($pdo, ADMIN, 'beheer', true)]);
    }
    $key = (string) ($b['key'] ?? $b['password'] ?? '');
    $st = $pdo->prepare('SELECT id, disabled FROM kk_families WHERE key_hash = ?');
    $st->execute([key_hash($key)]);
    $fam = $st->fetch();
    // Code van 8 tekens: daarmee zet een gast de app op zijn eigen beginscherm.
    if (!$fam && strlen(norm_key($key)) === 8 && ($g = guest_join($pdo, $key, (string) ($b['device'] ?? '')))) out($g);
    // Geen familiesleutel? Misschien een koppelcode van 6 tekens (uit de QR-code).
    $echteSleutel = (bool) $fam;   // de familiesleutel zelf, geen koppelcode
    if (!$fam && strlen(norm_key($key)) === 6) {
        $pdo->prepare('DELETE FROM kk_pair WHERE created < ?')->execute([now() - PAIR_MINUTES * 60000]);
        $st = $pdo->prepare('SELECT p.family AS id, f.disabled FROM kk_pair p JOIN kk_families f ON f.id = p.family WHERE p.hash = ? AND p.uses < ?');
        $st->execute([pair_hash($key), PAIR_USES]);
        $fam = $st->fetch();
        if ($fam) $pdo->prepare('UPDATE kk_pair SET uses = uses + 1 WHERE hash = ?')->execute([pair_hash($key)]);
    }
    if ($key === '' || !$fam) {
        add_fail($pdo);
        fail('onbekende sleutel', 403);
    }
    if ((int) $fam['disabled']) fail('deze familie is geblokkeerd', 403);
    out(['token' => issue_token($pdo, $fam['id'], (string) ($b['device'] ?? ''), $echteSleutel)]);
}

/* ---------- gast komt binnen met een uitnodiging ---------- */
if ($action === 'guest_join') {
    if ($method !== 'POST') fail('POST verwacht', 405);
    check_fails($pdo);
    $b = body();
    $g = guest_join($pdo, (string) ($b['code'] ?? ''), (string) ($b['device'] ?? ''));
    if ($g) out($g);
    add_fail($pdo);
    fail('deze uitnodiging klopt niet of is verlopen', 403);
}

/* ---------- alle andere acties: alleen met geldige sleutel ---------- */
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token = '';
if (stripos($auth, 'Bearer ') === 0) $token = trim(substr($auth, 7));
if ($token === '' && isset($_GET['t'])) $token = (string) $_GET['t']; // voor <img>-links
if (!preg_match('/^[a-f0-9]{64}$/', $token)) fail('niet ingelogd', 401);
$st = $pdo->prepare('SELECT t.family, t.created, f.name, f.disabled FROM kk_tokens t LEFT JOIN kk_families f ON f.id = t.family WHERE t.hash = ?');
$st->execute([hash('sha256', $token)]);
$me = $st->fetch();
if (!$me) {
    $st = $pdo->prepare('SELECT t.hash, t.guest, t.family, t.used, g.name AS gname, f.name, f.disabled FROM kk_guest_tokens t
        JOIN kk_guests g ON g.id = t.guest AND g.family = t.family JOIN kk_families f ON f.id = t.family WHERE t.hash = ?');
    $st->execute([hash('sha256', $token)]);
    $gast = $st->fetch();
    if ($gast) {
        if ((int) $gast['disabled'] && $action !== 'logout') fail('deze familie is geblokkeerd', 403); // tijdelijk: de toegang zelf blijft bestaan
        guest_action($pdo, $gast, $action, $method, $UPLOADS);
        fail('dat kan niet als gast', 403);
    }
}
if (!$me) fail('niet ingelogd', 401);
$isAdmin = $me['family'] === ADMIN;
if ($isAdmin && now() - (int) $me['created'] > 12 * 3600 * 1000) fail('niet ingelogd', 401); // beheer: 12 uur geldig
if (!$isAdmin && ($me['name'] === null || (int) $me['disabled'])) fail('niet ingelogd', 401);
$FAM = $me['family'];

if ($action === 'logout') {
    $pdo->prepare('DELETE FROM kk_tokens WHERE hash = ?')->execute([hash('sha256', $token)]);
    out(['ok' => true]);
}

function valid_id($id): bool
{
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1;
}
function send_file(string $path, string $ext, int $age): void
{
    $mime = MIMES[$ext] ?? 'application/octet-stream';
    $size = filesize($path);
    header('Content-Type: ' . $mime);
    header("Cache-Control: private, max-age=$age, immutable");
    header('Accept-Ranges: bytes');
    // iPhone-Safari speelt geluid alleen af als het in stukjes (Range) opgehaald kan worden
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') { $start = max(0, $size - (int) $m[2]); $end = $size - 1; }
        else { $start = (int) $m[1]; $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1); }
        if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
        header('Content-Length: ' . ($end - $start + 1));
        $fh = fopen($path, 'rb');
        fseek($fh, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fh)) { $chunk = fread($fh, min(65536, $left)); echo $chunk; $left -= strlen($chunk); }
        fclose($fh);
        exit;
    }
    header('Content-Length: ' . $size);
    readfile($path);
    exit;
}
/* ingesproken verhaaltjes: herken het geluidsformaat aan de eerste bytes */
function audio_ext(string $path): string
{
    $h = (string) @file_get_contents($path, false, null, 0, 12);
    if (strlen($h) < 12) return '';
    if (substr($h, 4, 4) === 'ftyp') return 'm4a';
    if (substr($h, 0, 4) === "\x1A\x45\xDF\xA3") return 'webm';
    if (substr($h, 0, 4) === 'OggS') return 'ogg';
    return '';
}
/* De uploads-map afschermen, ook als de .htaccess daar ontbreekt (bijvoorbeeld niet mee-geüpload):
   .htaccess sluit de map af op Apache, en een lege index.html voorkomt dat een server de bestanden in de map opsomt. */
function guard_uploads(string $dir): void
{
    if (!is_dir($dir)) return;
    if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess", "# Foto's alleen via de API (met inlog), nooit rechtstreeks\nRequire all denied\n");
    if (!is_file("$dir/index.html")) @file_put_contents("$dir/index.html", '');
}
function delete_family_files(PDO $pdo, string $fam, string $dir): void
{
    $st = $pdo->prepare('SELECT id, ext FROM kk_files WHERE family = ?');
    $st->execute([$fam]);
    foreach ($st->fetchAll() as $f) {
        $p = "$dir/{$f['id']}.{$f['ext']}";
        if (is_file($p)) unlink($p);
    }
    $pdo->prepare('DELETE FROM kk_files WHERE family = ?')->execute([$fam]);
}

/* ---------- wat een gast mag: alleen wat hier staat ---------- */
function guest_action(PDO $pdo, array $g, string $action, string $method, string $dir): void
{
    $fam = $g['family'];
    if (now() - (int) $g['used'] > 3600 * 1000) { // hooguit eens per uur bijhouden
        $pdo->prepare('UPDATE kk_guest_tokens SET used = ? WHERE hash = ?')->execute([now(), $g['hash']]);
        $pdo->prepare('UPDATE kk_guests SET seen = ? WHERE id = ?')->execute([now(), $g['guest']]);
    }
    if ($action === 'state') {
        $res = ['family' => ['id' => $fam, 'name' => $g['name']], 'guest' => ['name' => $g['gname']], 'kids' => [], 'works' => [], 'settings' => []];
        $extra = guest_comments($pdo, $fam, $g['guest']);
        $st = $pdo->prepare("SELECT col, id, data FROM kk_docs WHERE family = ? AND col IN ('kids', 'works')");
        $st->execute([$fam]);
        foreach ($st->fetchAll() as $row) {
            $d = json_decode($row['data'], true);
            if (!is_array($d)) continue;
            $d = $row['col'] === 'works' ? with_comments(guest_work($d), $extra[$row['id']] ?? []) : guest_pick($d, ['name', 'color', 'order']);
            $d['id'] = $row['id'];
            $res[$row['col']][] = $d;
        }
        out($res);
    }
    if ($action === 'img') {
        $id = (string) ($_GET['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('onbekend', 404);
        $st = $pdo->prepare('SELECT ext FROM kk_files WHERE id = ? AND family = ?');
        $st->execute([$id, $fam]);
        $ext = (string) $st->fetchColumn();
        if ($ext === '' || !is_file("$dir/$id.$ext") || !guest_may_see($pdo, $fam, $id)) fail('onbekend', 404);
        send_file("$dir/$id.$ext", $ext, 7 * 86400);
    }
    if ($action === 'push_key') out(['key' => b64u(vapid_keys($pdo)['pub'])]);
    if (!in_array($action, ['logout', 'comment_add', 'comment_delete', 'push_sub', 'push_unsub', 'guest_code'], true)) return;
    if ($method !== 'POST') fail('POST verwacht', 405);
    $b = body();
    if ($action === 'logout') {
        guest_logout($pdo, $g['hash']);
        out(['ok' => true]);
    }
    if ($action === 'comment_add') {
        $work = $b['work'] ?? '';
        $txt = is_string($b['text'] ?? null) ? trim($b['text']) : '';
        if (!valid_id($work) || $txt === '' || preg_match('/^.{1,200}$/us', $txt) !== 1) fail('ongeldige gegevens');
        $st = $pdo->prepare("SELECT 1 FROM kk_docs WHERE family = ? AND col = 'works' AND id = ?");
        $st->execute([$fam, $work]);
        if (!$st->fetchColumn()) fail('onbekend', 404);
        $st = $pdo->prepare('SELECT COUNT(*) FROM kk_guest_comments WHERE family = ? AND work = ? AND guest = ?');
        $st->execute([$fam, $work, $g['guest']]);
        if ((int) $st->fetchColumn() >= GUEST_COMMENTS) fail('je hebt hier al genoeg reacties geplaatst', 429);
        $id = 'g-' . rid();
        $pdo->prepare('INSERT INTO kk_guest_comments (id, family, work, guest, name, txt, at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $fam, $work, $g['guest'], $g['gname'], $txt, now()]);
        out(['id' => $id]);
    }
    if ($action === 'comment_delete') { // alleen een eigen reactie
        $pdo->prepare('DELETE FROM kk_guest_comments WHERE id = ? AND family = ? AND guest = ?')->execute([(string) ($b['id'] ?? ''), $fam, $g['guest']]);
        out(['ok' => true]);
    }
    if ($action === 'push_sub') {
        $s = push_sub_check($b);
        if (!$s) fail('ongeldige gegevens');
        $pdo->prepare('DELETE FROM kk_push_subs WHERE hash = ?')->execute([$s['hash']]);
        $pdo->prepare('REPLACE INTO kk_guest_push (hash, guest, family, tok, endpoint, p256dh, auth, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$s['hash'], $g['guest'], $fam, $g['hash'], $s['endpoint'], $s['p256dh'], $s['auth'], now()]);
        out(['ok' => true]);
    }
    if ($action === 'push_unsub') {
        $pdo->prepare('DELETE FROM kk_guest_push WHERE hash = ? AND guest = ?')->execute([hash('sha256', (string) ($b['endpoint'] ?? '')), $g['guest']]);
        out(['ok' => true]);
    }
    if ($action === 'guest_code') { // voor de app op het beginscherm van dezelfde gast
        $pdo->prepare("DELETE FROM kk_guest_invites WHERE guest = ? AND kind = 'code'")->execute([$g['guest']]);
        $code = substr(str_replace('-', '', new_key()), 0, 8);
        $pdo->prepare("INSERT INTO kk_guest_invites (hash, guest, family, kind, expires, uses) VALUES (?, ?, ?, 'code', ?, 1)")
            ->execute([invite_hash($code), $g['guest'], $fam, now() + GUEST_CODE_MINUTES * 60000]);
        out(['code' => substr($code, 0, 4) . '-' . substr($code, 4), 'minutes' => GUEST_CODE_MINUTES]);
    }
}

/* ---------- beheer ---------- */
if (strpos($action, 'admin_') === 0) {
    if (!$isAdmin) fail('alleen voor beheer', 403);
    if ($action === 'admin_list') {
        $rows = $pdo->query("SELECT f.id, f.name, f.created, f.disabled,
            (SELECT COUNT(*) FROM kk_docs d WHERE d.family = f.id AND d.col = 'works') AS works,
            (SELECT COUNT(*) FROM kk_docs d WHERE d.family = f.id AND d.col = 'kids') AS kids,
            (SELECT COALESCE(SUM(bytes), 0) FROM kk_files x WHERE x.family = f.id) AS bytes,
            (SELECT MAX(updated) FROM kk_docs d WHERE d.family = f.id) AS active,
            (SELECT COUNT(*) FROM kk_tokens t WHERE t.family = f.id) AS devices
            FROM kk_families f ORDER BY f.created")->fetchAll();
        foreach ($rows as &$r) foreach (['created', 'disabled', 'works', 'kids', 'bytes', 'active', 'devices'] as $k) $r[$k] = (int) $r[$k];
        out(['families' => $rows]);
    }
    if ($method !== 'POST') fail('POST verwacht', 405);
    $b = body();
    if ($action === 'admin_create') {
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '' || strlen($name) > 160) fail('geef de familie een naam');
        $key = new_key();
        $id = rid();
        $pdo->prepare('INSERT INTO kk_families (id, name, key_hash, created) VALUES (?, ?, ?, ?)')->execute([$id, $name, key_hash($key), now()]);
        out(['id' => $id, 'name' => $name, 'key' => $key]);
    }
    $id = (string) ($b['id'] ?? '');
    $st = $pdo->prepare('SELECT id, name FROM kk_families WHERE id = ?');
    $st->execute([$id]);
    $fam = $st->fetch();
    if (!$fam) fail('onbekende familie', 404);
    if ($action === 'admin_rename') {
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '' || strlen($name) > 160) fail('geef de familie een naam');
        $pdo->prepare('UPDATE kk_families SET name = ? WHERE id = ?')->execute([$name, $id]);
        out(['ok' => true]);
    }
    if ($action === 'admin_rekey') { // nieuwe sleutel; alle toestellen van die familie moeten opnieuw inloggen
        $key = new_key();
        $pdo->prepare('UPDATE kk_families SET key_hash = ? WHERE id = ?')->execute([key_hash($key), $id]);
        $pdo->prepare('DELETE FROM kk_tokens WHERE family = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM kk_pair WHERE family = ?')->execute([$id]);
        // Uitgelogde toestellen krijgen ook geen meldingen meer (met de naam van het kind erin). Na opnieuw inloggen meldt de app zich weer aan.
        $pdo->prepare('DELETE FROM kk_push_subs WHERE family = ?')->execute([$id]);
        guest_revoke($pdo, 'family', $id);
        out(['key' => $key]);
    }
    if ($action === 'admin_block') {
        $off = !empty($b['disabled']) ? 1 : 0;
        $pdo->prepare('UPDATE kk_families SET disabled = ? WHERE id = ?')->execute([$off, $id]);
        out(['ok' => true]);
    }
    if ($action === 'admin_delete') {
        if (trim((string) ($b['confirm'] ?? '')) !== $fam['name']) fail('typ de naam van de familie ter bevestiging');
        delete_family_files($pdo, $id, $UPLOADS);
        foreach (['kk_docs', 'kk_tokens', 'kk_push_subs', 'kk_push_queue', 'kk_pair', 'kk_guests', 'kk_guest_comments'] as $t) $pdo->prepare("DELETE FROM `$t` WHERE family = ?")->execute([$id]);
        guest_revoke($pdo, 'family', $id);
        $pdo->prepare('DELETE FROM kk_families WHERE id = ?')->execute([$id]);
        out(['ok' => true]);
    }
    fail('onbekende actie', 404);
}
if ($isAdmin) fail('log in als familie om de kast te gebruiken', 403);

/* ---------- de kast van deze familie ---------- */
switch ($action) {
    case 'state': {
        purge_old($pdo); // ook opruimen als er lang niemand inlogt
        guard_uploads($UPLOADS);
        // 'guests' vertelt de app dat deze server gasten kent
        $res = ['family' => ['name' => $me['name']], 'guests' => true, 'kids' => [], 'works' => [], 'settings' => []];
        // Alleen de familie van de beheerder krijgt in de app een knop naar beheer.html. Het is een wegwijzer, geen recht: inloggen blijft nodig.
        $own = trim((string) ($cfg['admin_family'] ?? ''));
        if ($own !== '' && strcasecmp($own, trim((string) $me['name'])) === 0) $res['beheer'] = true;
        $extra = guest_comments($pdo, $FAM);
        $st = $pdo->prepare('SELECT col, id, data FROM kk_docs WHERE family = ?');
        $st->execute([$FAM]);
        foreach ($st->fetchAll() as $row) {
            if (!isset($res[$row['col']])) continue;
            $d = json_decode($row['data'], true);
            if (!is_array($d)) continue;
            if ($row['col'] === 'settings' && $row['id'] === 'lock') {
                $d = ['salt' => $d['salt'] ?? '', 'hash' => $d['hash'] ?? '', 'set' => $d['set'] ?? 0];
            }
            if ($row['col'] === 'works') $d = with_comments($d, $extra[$row['id']] ?? []);
            $d['id'] = $row['id'];
            $res[$row['col']][] = $d;
        }
        out($res);
    }

    case 'save': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        $col = $b['col'] ?? '';
        $id = $b['id'] ?? '';
        $data = $b['data'] ?? null;
        if (!in_array($col, COLS, true) || !valid_id($id) || !is_array($data)) fail('ongeldige gegevens');
        unset($data['id']);
        // Reacties van gasten staan in een eigen tabel: nooit ook nog in het werkje zelf bewaren.
        if ($col === 'works' && is_array($data['comments'] ?? null)) {
            $data['comments'] = array_values(array_filter($data['comments'], fn($c) => is_array($c) && strpos((string) ($c['id'] ?? ''), 'g-') !== 0));
        }
        if (!empty($b['merge'])) {
            $st = $pdo->prepare('SELECT data FROM kk_docs WHERE family = ? AND col = ? AND id = ?');
            $st->execute([$FAM, $col, $id]);
            $old = $st->fetchColumn();
            $old = $old ? json_decode((string) $old, true) : [];
            $data = array_merge(is_array($old) ? $old : [], $data);
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 20000) fail('te groot', 413);
        $ins = $pdo->prepare('INSERT INTO kk_docs (family, col, id, data, updated) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated = VALUES(updated)');
        $ins->execute([$FAM, $col, $id, $json, now()]);
        // Nieuw werkje (niet een wijziging): de cronjob stuurt er een melding over.
        if ($col === 'works' && $ins->rowCount() === 1) {
            $pdo->prepare('INSERT INTO kk_push_queue (family, work, device, created) VALUES (?, ?, ?, ?)')
                ->execute([$FAM, $id, substr((string) ($data['by'] ?? ''), 0, 40), now()]);
            // Meteen versturen (net als bij Ricetta). Kan de server eerst antwoorden en daarna doorwerken,
            // dan hoeft de app niet te wachten; anders gaat de melding direct mee, vóór het antwoord.
            // Mislukt het, dan probeert de cronjob het bij de volgende ronde opnieuw.
            if (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request')) {
                register_shutdown_function(function () use ($pdo, $cfg): void {
                    ignore_user_abort(true);
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else litespeed_finish_request();
                    try { push_process($pdo, $cfg); } catch (Throwable $e) { /* de cronjob probeert het opnieuw */ }
                });
            } else {
                try { push_process($pdo, $cfg); } catch (Throwable $e) { /* de cronjob probeert het opnieuw */ }
            }
        }
        out(['ok' => true]);
    }

    case 'delete': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        if (!in_array($b['col'] ?? '', COLS, true) || !valid_id($b['id'] ?? '')) fail('ongeldige gegevens');
        $pdo->prepare('DELETE FROM kk_docs WHERE family = ? AND col = ? AND id = ?')->execute([$FAM, $b['col'], $b['id']]);
        if ($b['col'] === 'works') $pdo->prepare('DELETE FROM kk_guest_comments WHERE family = ? AND work = ?')->execute([$FAM, $b['id']]);
        out(['ok' => true]);
    }

    case 'pair_create': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $pdo->prepare('DELETE FROM kk_pair WHERE family = ? OR created < ?')->execute([$FAM, now() - PAIR_MINUTES * 60000]);
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 6; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)];
        $pdo->prepare('INSERT INTO kk_pair (hash, family, created) VALUES (?, ?, ?)')->execute([pair_hash($code), $FAM, now()]);
        out(['code' => substr($code, 0, 3) . '-' . substr($code, 3), 'minutes' => PAIR_MINUTES]);
    }

    /* ---------- opa en oma uitnodigen ---------- */
    case 'guest_list': {
        $st = $pdo->prepare('SELECT g.id, g.name, g.seen,
            (SELECT COUNT(*) FROM kk_guest_tokens t WHERE t.guest = g.id) AS devices,
            (SELECT MAX(i.expires) FROM kk_guest_invites i WHERE i.guest = g.id AND i.kind = \'link\' AND i.uses > 0 AND i.expires > ?) AS invite
            FROM kk_guests g WHERE g.family = ? ORDER BY g.created');
        $st->execute([now(), $FAM]);
        $rows = $st->fetchAll();
        foreach ($rows as &$r) foreach (['seen', 'devices', 'invite'] as $k) $r[$k] = (int) $r[$k];
        out(['guests' => $rows]);
    }

    case 'guest_invite': { // nieuwe gast (naam) of een nieuwe link voor een bestaande gast (id)
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        $id = is_string($b['id'] ?? null) ? $b['id'] : '';
        if ($id !== '') {
            $st = $pdo->prepare('SELECT name FROM kk_guests WHERE id = ? AND family = ?');
            $st->execute([$id, $FAM]);
            $name = $st->fetchColumn();
            if ($name === false) fail('onbekend', 404);
            $pdo->prepare('UPDATE kk_guests SET invited = ? WHERE id = ?')->execute([now(), $id]);
        } else {
            $name = is_string($b['name'] ?? null) ? trim($b['name']) : '';
            if (preg_match('/^[^\p{C}]{1,20}$/u', $name) !== 1) fail('vul een naam in van hooguit 20 tekens');
            $st = $pdo->prepare('SELECT COUNT(*) FROM kk_guests WHERE family = ?');
            $st->execute([$FAM]);
            if ((int) $st->fetchColumn() >= GUEST_MAX) fail('er zijn al ' . GUEST_MAX . ' gasten; verwijder er eerst een');
            $id = rid();
            $pdo->prepare('INSERT INTO kk_guests (id, family, name, created, invited) VALUES (?, ?, ?, ?, ?)')->execute([$id, $FAM, $name, now(), now()]);
        }
        $pdo->prepare('DELETE FROM kk_guest_invites WHERE guest = ?')->execute([$id]); // de vorige link vervalt
        $code = rid(16);
        $pdo->prepare("INSERT INTO kk_guest_invites (hash, guest, family, kind, expires, uses) VALUES (?, ?, ?, 'link', ?, ?)")
            ->execute([invite_hash($code), $id, $FAM, now() + INVITE_DAYS * 86400000, INVITE_USES]);
        out(['id' => $id, 'name' => $name, 'code' => $code, 'days' => INVITE_DAYS, 'uses' => INVITE_USES]);
    }

    case 'guest_remove': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $id = (string) (body()['id'] ?? '');
        $st = $pdo->prepare('DELETE FROM kk_guests WHERE id = ? AND family = ?');
        $st->execute([$id, $FAM]);
        if ($st->rowCount()) guest_revoke($pdo, 'guest', $id);
        out(['ok' => true]);
    }

    case 'guest_comment_delete': { // de familie mag elke reactie van een gast weghalen
        if ($method !== 'POST') fail('POST verwacht', 405);
        $pdo->prepare('DELETE FROM kk_guest_comments WHERE id = ? AND family = ?')->execute([(string) (body()['id'] ?? ''), $FAM]);
        out(['ok' => true]);
    }

    case 'push_key': {
        out(['key' => b64u(vapid_keys($pdo)['pub'])]);
    }

    case 'push_sub': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        $s = push_sub_check($b);
        if (!$s) fail('ongeldige gegevens');
        $pdo->prepare('DELETE FROM kk_guest_push WHERE hash = ?')->execute([$s['hash']]);
        $pdo->prepare('REPLACE INTO kk_push_subs (hash, family, endpoint, p256dh, auth, device, created) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$s['hash'], $FAM, $s['endpoint'], $s['p256dh'], $s['auth'], substr((string) ($b['device'] ?? ''), 0, 40), now()]);
        out(['ok' => true]);
    }

    case 'push_unsub': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        $pdo->prepare('DELETE FROM kk_push_subs WHERE hash = ? AND family = ?')->execute([hash('sha256', (string) ($b['endpoint'] ?? '')), $FAM]);
        out(['ok' => true]);
    }

    case 'upload': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('geen foto ontvangen');
        if ($f['size'] > 15 * 1024 * 1024) fail('foto te groot', 413);
        $info = @getimagesize($f['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        $ext = ($info && isset($types[$info[2]])) ? $types[$info[2]] : audio_ext($f['tmp_name']);
        if (!$ext) fail('dit is geen foto of geluid');
        if (!is_dir($UPLOADS) && !mkdir($UPLOADS, 0750, true)) fail('uploads-map niet schrijfbaar', 500);
        guard_uploads($UPLOADS);
        $id = bin2hex(random_bytes(16));
        if (!move_uploaded_file($f['tmp_name'], "$UPLOADS/$id.$ext")) fail('opslaan mislukt', 500);
        $pdo->prepare('INSERT INTO kk_files (id, family, ext, bytes, created) VALUES (?, ?, ?, ?, ?)')->execute([$id, $FAM, $ext, (int) $f['size'], now()]);
        out(['id' => $id]);
    }

    case 'img': {
        $id = (string) ($_GET['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('onbekend', 404);
        $st = $pdo->prepare('SELECT ext FROM kk_files WHERE id = ? AND family = ?');
        $st->execute([$id, $FAM]);
        $ext = $st->fetchColumn();
        $path = "$UPLOADS/$id.$ext";
        if (!$ext || !is_file($path)) fail('onbekend', 404);
        send_file($path, (string) $ext, 31536000);
    }

    case 'file_delete': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        $id = (string) ($b['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('ongeldige gegevens');
        $st = $pdo->prepare('SELECT ext FROM kk_files WHERE id = ? AND family = ?');
        $st->execute([$id, $FAM]);
        $ext = $st->fetchColumn();
        if ($ext) {
            if (is_file("$UPLOADS/$id.$ext")) unlink("$UPLOADS/$id.$ext");
            $pdo->prepare('DELETE FROM kk_files WHERE id = ? AND family = ?')->execute([$id, $FAM]);
        }
        out(['ok' => true]);
    }
}
fail('onbekende actie', 404);
