<?php
/**
 * Pushmeldingen (Web Push met VAPID) zonder extra pakketten: alleen openssl en curl.
 * Wordt gebruikt door index.php (aanmelden van toestellen) en cron.php (versturen).
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}
function b64u_dec(string $s): string
{
    return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

/* Tabellen voor meldingen (gaat vanzelf). */
function push_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_push_subs (
        hash CHAR(64) NOT NULL PRIMARY KEY, family VARCHAR(32) NOT NULL, endpoint TEXT NOT NULL,
        p256dh VARCHAR(128) NOT NULL, auth VARCHAR(64) NOT NULL, device VARCHAR(40) NOT NULL DEFAULT '',
        created BIGINT NOT NULL, INDEX (family)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_push_queue (
        n INT NOT NULL AUTO_INCREMENT PRIMARY KEY, family VARCHAR(32) NOT NULL, work VARCHAR(64) NOT NULL,
        device VARCHAR(40) NOT NULL DEFAULT '', created BIGINT NOT NULL) DEFAULT CHARSET=utf8mb4");
    // Toestellen van gasten (opa en oma). Eén toestel kan meerdere families volgen, dus de gast hoort bij de sleutel.
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_guest_push (
        hash CHAR(64) NOT NULL, guest VARCHAR(32) NOT NULL, family VARCHAR(32) NOT NULL, tok CHAR(64) NOT NULL, endpoint TEXT NOT NULL,
        p256dh VARCHAR(128) NOT NULL, auth VARCHAR(64) NOT NULL, created BIGINT NOT NULL,
        PRIMARY KEY (hash, guest), INDEX (family), INDEX (tok)) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kk_push_meta (k VARCHAR(32) NOT NULL PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4");
}

/* Gasten die een jaar niets meer met de knutselkast deden: toegang vervalt vanzelf. Verlopen uitnodigingen ook opruimen. */
function guest_purge(PDO $pdo): void
{
    $nu = (int) round(microtime(true) * 1000);
    $jaar = $nu - 365 * 86400000;
    $pdo->prepare('DELETE FROM kk_guest_invites WHERE expires < ?')->execute([$nu]);
    $pdo->prepare('DELETE FROM kk_guest_tokens WHERE used < ?')->execute([$jaar]);
    $pdo->prepare('DELETE FROM kk_guests WHERE seen < ? AND invited < ?')->execute([$jaar, $jaar]);
    $pdo->exec('DELETE FROM kk_guest_push WHERE NOT EXISTS (SELECT 1 FROM kk_guest_tokens t WHERE t.hash = kk_guest_push.tok)');
}

/* De VAPID-sleutels van deze server: worden de eerste keer gemaakt en daarna bewaard. */
function vapid_keys(PDO $pdo): array
{
    $pem = (string) ($pdo->query("SELECT v FROM kk_push_meta WHERE k = 'vapid'")->fetchColumn() ?: '');
    if ($pem === '') {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$k || !openssl_pkey_export($k, $pem)) throw new RuntimeException('kon geen sleutel voor meldingen maken (openssl)');
        $pdo->prepare("INSERT IGNORE INTO kk_push_meta (k, v) VALUES ('vapid', ?)")->execute([$pem]);
        $pem = (string) $pdo->query("SELECT v FROM kk_push_meta WHERE k = 'vapid'")->fetchColumn();
    }
    $priv = openssl_pkey_get_private($pem);
    if (!$priv) throw new RuntimeException('sleutel voor meldingen is beschadigd');
    return ['priv' => $priv, 'pub' => ec_pub_raw($priv)];
}
function ec_pub_raw($key): string
{
    $d = openssl_pkey_get_details($key);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}
function ec_pub_from_raw(string $raw)
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}

/* ES256-handtekening: openssl geeft DER, JWT wil r||s van elk 32 bytes. */
function der_to_raw(string $der): string
{
    $p = 2;
    if (ord($der[1]) & 0x80) $p += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$p + 1]);
        $v = ltrim(substr($der, $p + 2, $len), "\0");
        $out .= str_pad($v, 32, "\0", STR_PAD_LEFT);
        $p += 2 + $len;
    }
    return $out;
}
function vapid_header(array $vapid, string $endpoint, string $subject): string
{
    $u = parse_url($endpoint);
    $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
    openssl_sign("$h.$c", $sig, $vapid['priv'], OPENSSL_ALGO_SHA256);
    return 'vapid t=' . "$h.$c." . b64u(der_to_raw($sig)) . ', k=' . b64u($vapid['pub']);
}

/* Versleutelen volgens RFC 8291 (aes128gcm). */
function push_encrypt(string $payload, string $uaPub, string $authSecret): string
{
    $local = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $asPub = ec_pub_raw($local);
    $peer = ec_pub_from_raw($uaPub);
    if (!$peer) throw new RuntimeException('ongeldige sleutel van toestel');
    $ecdh = openssl_pkey_derive($peer, $local, 32);
    if ($ecdh === false) throw new RuntimeException('sleuteluitwisseling mislukt');
    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPub . $asPub, $authSecret);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}

/* Alleen de echte pushdiensten van Apple, Google, Mozilla en Microsoft: de server stuurt nooit iets naar een ander adres. */
function push_endpoint_ok(string $endpoint): bool
{
    if (!preg_match('#^https://([a-z0-9.-]+)(:443)?/[^\s]{4,980}$#i', $endpoint, $m)) return false;
    $host = strtolower($m[1]);
    foreach (['push.apple.com', 'fcm.googleapis.com', 'android.googleapis.com', 'push.services.mozilla.com', 'notify.windows.com'] as $ok) {
        if ($host === $ok || substr($host, -strlen('.' . $ok)) === '.' . $ok) return true;
    }
    return false;
}

/* Een aanmelding voor meldingen controleren (van de familie of van een gast). Geeft null als er iets niet klopt. */
function push_sub_check(array $b): ?array
{
    foreach (['endpoint', 'p256dh', 'auth'] as $k) if (!is_string($b[$k] ?? null)) return null;
    if (!push_endpoint_ok($b['endpoint']) || !preg_match('/^[A-Za-z0-9_-]{80,100}$/', $b['p256dh']) || !preg_match('/^[A-Za-z0-9_-]{16,30}$/', $b['auth'])) return null;
    return ['hash' => hash('sha256', $b['endpoint']), 'endpoint' => $b['endpoint'], 'p256dh' => $b['p256dh'], 'auth' => $b['auth']];
}

/* Eén melding versturen. Geeft de HTTP-status terug (201 = gelukt, 404/410 = toestel bestaat niet meer). */
function push_send(array $vapid, array $sub, array $msg, string $subject): int
{
    if (!push_endpoint_ok((string) $sub['endpoint'])) return 410; // geen echte pushdienst: aanmelding laten opruimen
    $body = push_encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), b64u_dec($sub['p256dh']), b64u_dec($sub['auth']));
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: 86400',
            'Urgency: high',
            'Authorization: ' . vapid_header($vapid, $sub['endpoint'], $subject),
        ],
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return $code;
}

/* Wat er in de melding staat. */
function push_names(array $names): string
{
    $names = array_values(array_unique(array_filter($names)));
    if (!$names) return '';
    if (count($names) === 1) return $names[0];
    return implode(', ', array_slice($names, 0, -1)) . ' en ' . end($names);
}

/* Alle wachtende meldingen versturen (door cron.php, en direct na het ophangen van een werkje). */
function push_process(PDO $pdo, array $cfg): array
{
    push_tables($pdo);
    // Niet twee keer tegelijk (cronjob en direct versturen na het ophangen).
    if (!(int) $pdo->query("SELECT GET_LOCK('kk_push_cron', 5)")->fetchColumn()) return ['draait al'];
    try {
        return push_run($pdo, $cfg);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('kk_push_cron')");
    }
}
function push_run(PDO $pdo, array $cfg): array
{
    $log = [];

    $subject = (string) ($cfg['push_contact'] ?? 'https://knutselkast.coenlips.nl');
    $now = (int) round(microtime(true) * 1000);
    $rows = $pdo->query('SELECT n, family, work, device, created FROM kk_push_queue ORDER BY n')->fetchAll();
    if (!$rows) return ['niets te melden'];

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

            $subs = $pdo->prepare("SELECT hash, endpoint, p256dh, auth, device, '' AS fname FROM kk_push_subs WHERE family = ?");
            $subs->execute([$fam]);
            $all = $subs->fetchAll();
            // Gasten (opa en oma), alleen met geldige toegang. Zij volgen soms meer families: zet erbij van wie het is.
            try {
                $subs = $pdo->prepare("SELECT p.hash, p.endpoint, p.p256dh, p.auth, '' AS device, f.name AS fname FROM kk_guest_push p
                    JOIN kk_guest_tokens t ON t.hash = p.tok JOIN kk_guests g ON g.id = p.guest JOIN kk_families f ON f.id = p.family AND f.disabled = 0
                    WHERE p.family = ? GROUP BY p.hash, p.endpoint, p.p256dh, p.auth, f.name");
                $subs->execute([$fam]);
                $all = array_merge($all, $subs->fetchAll());
            } catch (Throwable $e) { /* tabellen voor gasten bestaan nog niet: die maakt index.php */ }
            foreach ($all as $sub) {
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
                if ($sub['fname'] !== '') { // gast
                    $msg['body'] = 'In de kast van ' . $sub['fname'] . '. ' . str_replace(' in de kast te', ' te', $msg['body']);
                    $msg['tag'] = 'kk-nieuw-' . $fam;
                    $msg['fam'] = (string) $fam;
                }
                try {
                    $code = push_send($vapid, $sub, $msg, $subject);
                } catch (Throwable $e) {
                    $log[] = 'fout: ' . $e->getMessage();
                    continue;
                }
                if ($code === 404 || $code === 410) {
                    foreach (['kk_push_subs', 'kk_guest_push'] as $t) $pdo->prepare("DELETE FROM `$t` WHERE hash = ?")->execute([$sub['hash']]);
                    $gone++;
                } elseif ($code >= 200 && $code < 300) {
                    $sent++;
                } else {
                    $log[] = "pushdienst gaf $code";
                }
            }
        }
        $pdo->prepare('DELETE FROM kk_push_queue WHERE family = ? AND n <= ?')->execute([$fam, max(array_column($items, 'n'))]);
    }
    $log[] = "verstuurd: $sent" . ($gone ? ", verlopen toestellen opgeruimd: $gone" : '');
    return $log;
}
