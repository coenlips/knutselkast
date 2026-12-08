<?php
/**
 * Knutselkast API
 * Eén bestand dat de app verbindt met je MySQL-database en de foto's bewaart.
 * Zet dit samen met config.php en de map uploads/ in de map knutselkast-api op coenlips.nl (https://coenlips.nl/knutselkast-api/)
 * Werkt met PHP 7.4 en hoger.
 */
declare(strict_types=1);

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'config.php ontbreekt (kopieer config.example.php)']);
    exit;
}
$cfg = require __DIR__ . '/config.php';
if (strlen((string) ($cfg['password'] ?? '')) < 10 || ($cfg['password'] ?? '') === 'kies-hier-een-lang-familiewachtwoord'
    || ($cfg['db_user'] ?? '') === 'JOUW_GEBRUIKER') {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'vul config.php in: databasegegevens en een familie-wachtwoord van minstens 10 tekens']);
    exit;
}

/* ---------- CORS: alleen de eigen app mag de API gebruiken ---------- */
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $cfg['origins'], true)) {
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
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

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

// Tabellen worden bij het eerste gebruik vanzelf aangemaakt.
$pdo->exec("CREATE TABLE IF NOT EXISTS kk_docs (
    col VARCHAR(20) NOT NULL, id VARCHAR(64) NOT NULL, data MEDIUMTEXT NOT NULL, updated BIGINT NOT NULL,
    PRIMARY KEY (col, id)) DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS kk_tokens (
    hash CHAR(64) NOT NULL PRIMARY KEY, created BIGINT NOT NULL, device VARCHAR(100) NOT NULL DEFAULT '') DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS kk_files (
    id CHAR(32) NOT NULL PRIMARY KEY, ext VARCHAR(4) NOT NULL, bytes INT NOT NULL, created BIGINT NOT NULL) DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS kk_fails (
    ip VARCHAR(64) NOT NULL PRIMARY KEY, n INT NOT NULL, last BIGINT NOT NULL) DEFAULT CHARSET=utf8mb4");

const COLS = ['kids', 'works', 'settings'];
$UPLOADS = __DIR__ . '/uploads';
$action = (string) ($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- inloggen met het familie-wachtwoord ---------- */
if ($action === 'login') {
    if ($method !== 'POST') fail('POST verwacht', 405);
    $ip = client_ip();
    $st = $pdo->prepare('SELECT n, last FROM kk_fails WHERE ip = ?');
    $st->execute([$ip]);
    $f = $st->fetch();
    if ($f && (int) $f['n'] >= 5 && now() - (int) $f['last'] < 10 * 60 * 1000) fail('te vaak geprobeerd', 429);

    $b = body();
    $pw = (string) ($b['password'] ?? '');
    $ok = $pw !== '' && hash_equals(hash('sha256', (string) $cfg['password']), hash('sha256', $pw));
    if (!$ok) {
        $pdo->prepare('INSERT INTO kk_fails (ip, n, last) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE n = IF(last < ?, 1, n + 1), last = VALUES(last)')
            ->execute([$ip, now(), now() - 10 * 60 * 1000]);
        usleep(800000);
        fail('onjuist wachtwoord', 403);
    }
    $pdo->prepare('DELETE FROM kk_fails WHERE ip = ?')->execute([$ip]);
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO kk_tokens (hash, created, device) VALUES (?, ?, ?)')
        ->execute([hash('sha256', $token), now(), substr((string) ($b['device'] ?? ''), 0, 100)]);
    out(['token' => $token]);
}

/* ---------- alle andere acties: alleen met geldige sleutel ---------- */
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token = '';
if (stripos($auth, 'Bearer ') === 0) $token = trim(substr($auth, 7));
if ($token === '' && isset($_GET['t'])) $token = (string) $_GET['t']; // voor <img>-links
if (!preg_match('/^[a-f0-9]{64}$/', $token)) fail('niet ingelogd', 401);
$st = $pdo->prepare('SELECT 1 FROM kk_tokens WHERE hash = ?');
$st->execute([hash('sha256', $token)]);
if (!$st->fetch()) fail('niet ingelogd', 401);

function valid_id($id): bool
{
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1;
}

switch ($action) {
    case 'state': {
        $res = ['kids' => [], 'works' => [], 'settings' => []];
        foreach ($pdo->query('SELECT col, id, data FROM kk_docs') as $row) {
            if (!isset($res[$row['col']])) continue;
            $d = json_decode($row['data'], true);
            if (!is_array($d)) continue;
            if ($row['col'] === 'settings' && $row['id'] === 'lock') {
                // alleen wat de app nodig heeft om de ouder-code te controleren
                $d = ['salt' => $d['salt'] ?? '', 'hash' => $d['hash'] ?? '', 'set' => $d['set'] ?? 0];
            }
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
        if (!empty($b['merge'])) {
            $st = $pdo->prepare('SELECT data FROM kk_docs WHERE col = ? AND id = ?');
            $st->execute([$col, $id]);
            $old = $st->fetchColumn();
            $old = $old ? json_decode((string) $old, true) : [];
            $data = array_merge(is_array($old) ? $old : [], $data);
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 20000) fail('te groot', 413);
        $pdo->prepare('INSERT INTO kk_docs (col, id, data, updated) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated = VALUES(updated)')
            ->execute([$col, $id, $json, now()]);
        out(['ok' => true]);
    }

    case 'delete': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        if (!in_array($b['col'] ?? '', COLS, true) || !valid_id($b['id'] ?? '')) fail('ongeldige gegevens');
        $pdo->prepare('DELETE FROM kk_docs WHERE col = ? AND id = ?')->execute([$b['col'], $b['id']]);
        out(['ok' => true]);
    }

    case 'upload': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('geen foto ontvangen');
        if ($f['size'] > 15 * 1024 * 1024) fail('foto te groot', 413);
        $info = @getimagesize($f['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if (!$info || !isset($types[$info[2]])) fail('dit is geen foto');
        if (!is_dir($UPLOADS) && !mkdir($UPLOADS, 0750, true)) fail('uploads-map niet schrijfbaar', 500);
        $id = bin2hex(random_bytes(16));
        $ext = $types[$info[2]];
        if (!move_uploaded_file($f['tmp_name'], "$UPLOADS/$id.$ext")) fail('opslaan mislukt', 500);
        $pdo->prepare('INSERT INTO kk_files (id, ext, bytes, created) VALUES (?, ?, ?, ?)')->execute([$id, $ext, (int) $f['size'], now()]);
        out(['id' => $id]);
    }

    case 'img': {
        $id = (string) ($_GET['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('onbekend', 404);
        $st = $pdo->prepare('SELECT ext FROM kk_files WHERE id = ?');
        $st->execute([$id]);
        $ext = $st->fetchColumn();
        $path = "$UPLOADS/$id.$ext";
        if (!$ext || !is_file($path)) fail('onbekend', 404);
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext];
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=31536000, immutable');
        readfile($path);
        exit;
    }

    case 'file_delete': {
        if ($method !== 'POST') fail('POST verwacht', 405);
        $b = body();
        $id = (string) ($b['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('ongeldige gegevens');
        $st = $pdo->prepare('SELECT ext FROM kk_files WHERE id = ?');
        $st->execute([$id]);
        $ext = $st->fetchColumn();
        if ($ext && is_file("$UPLOADS/$id.$ext")) unlink("$UPLOADS/$id.$ext");
        $pdo->prepare('DELETE FROM kk_files WHERE id = ?')->execute([$id]);
        out(['ok' => true]);
    }

    case 'logout': {
        $pdo->prepare('DELETE FROM kk_tokens WHERE hash = ?')->execute([hash('sha256', $token)]);
        out(['ok' => true]);
    }
}
fail('onbekende actie', 404);
