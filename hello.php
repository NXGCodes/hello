<?php
/* Hello is free software provided as is, without warranty. You use it at your own risk and
 * are responsible for how you use it. Licence: MIT. See LICENSE and DISCLAIMER.md. */
/**
 * Hello 1.0 by NXG Codes (https://nxgcodes.com).
 * Digital business cards with a QR code and "Save contact", on your own server. One PHP file. MIT licence.
 */

/* ---- Settings ---------------------------------------------------------- */

// Required. At least 10 characters, or a hash made with:  php -r "echo password_hash('your password', PASSWORD_DEFAULT);"
const PASSWORD = '';
// Where cards are kept. Empty means a "hello-data" folder beside this file.
const STORE = '';
// Sign out after this long without activity.
const IDLE_MINUTES = 60;

/* ---- Bootstrap --------------------------------------------------------- */

const MAX_TRIES = 6;
const LOCK_SECONDS = 300;
const MAX_PHOTO = 200000;
const GUARD = "<?php exit; ?>\n";
const FIELDS = ['name' => 80, 'title' => 80, 'company' => 80, 'about' => 300, 'phone' => 30, 'whatsapp' => 30, 'email' => 120, 'website' => 300, 'address' => 200];


$self = (string) ($_SERVER['SCRIPT_NAME'] ?? '/hello.php');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$hashed = !empty(password_get_info(PASSWORD)['algo']);
$ready = $hashed || strlen(PASSWORD) >= 10;
$store = rtrim(STORE !== '' ? STORE : __DIR__ . '/hello-data', '/\\');

function e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function prepare_store()
{
    global $store;
    if (!is_dir($store) && !@mkdir($store, 0700, true)) {
        return false;
    }
    if (!is_file("$store/.htaccess")) {
        @file_put_contents("$store/.htaccess", "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
        @file_put_contents("$store/index.html", '');
    }
    return is_writable($store);
}

/* Read, change and write a guarded JSON file under a lock. */
function record($file, $change)
{
    $h = @fopen($file, 'c+');
    if (!$h) {
        return null;
    }
    flock($h, LOCK_EX);
    $data = json_decode(substr((string) stream_get_contents($h), strlen(GUARD)), true) ?: [];
    $before = $data;
    $result = $change($data);
    if ($data !== $before) {
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, GUARD . json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
        fflush($h);
    }
    flock($h, LOCK_UN);
    fclose($h);
    return $result;
}



function card_file($slug)
{
    global $store;
    return "$store/c-$slug.php";
}

function load($slug)
{
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $slug) || !is_file(card_file($slug))) {
        return null;
    }
    $d = json_decode(substr((string) file_get_contents(card_file($slug)), strlen(GUARD)), true);
    return !empty($d['name']) ? $d : null;
}

function card_url($slug)
{
    global $self, $https;
    return ($https ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') . $self . '?' . $slug;
}

function vcard($c, $slug)
{
    $esc = function ($s) {
        return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], (string) $s);
    };
    $parts = preg_split('/\s+/', trim($c['name']));
    $family = count($parts) > 1 ? array_pop($parts) : '';
    $out = ['BEGIN:VCARD', 'VERSION:3.0', 'FN:' . $esc($c['name']), 'N:' . $esc($family) . ';' . $esc(implode(' ', $parts)) . ';;;'];
    foreach (['title' => 'TITLE', 'company' => 'ORG', 'phone' => 'TEL;TYPE=CELL', 'email' => 'EMAIL;TYPE=INTERNET', 'about' => 'NOTE'] as $k => $tag) {
        if ($c[$k] !== '') {
            $out[] = "$tag:" . $esc($c[$k]);
        }
    }
    if ($c['address'] !== '') {
        $out[] = 'ADR;TYPE=WORK:;;' . $esc($c['address']) . ';;;;';
    }
    foreach (array_filter(array_merge([$c['website']], $c['links'], [card_url($slug)])) as $url) {
        $out[] = 'URL:' . $url;
    }
    if ($c['photo'] !== '') {
        /* long lines are folded, as the format asks */
        $out[] = rtrim(chunk_split('PHOTO;ENCODING=b;TYPE=JPEG:' . $c['photo'], 74, "\r\n "));
    }
    $out[] = 'END:VCARD';
    return implode("\r\n", $out) . "\r\n";
}

/* ---- QR code (byte mode, level M, versions 1 to 10) ------------------- */

function qr_matrix($text)
{
    /* version => [ecc per block, data codewords of each block, alignment positions] */
    $table = [1 => [10, [16], []], 2 => [16, [28], [6, 18]], 3 => [26, [44], [6, 22]], 4 => [18, [32, 32], [6, 26]], 5 => [24, [43, 43], [6, 30]],
        6 => [16, [27, 27, 27, 27], [6, 34]], 7 => [18, [31, 31, 31, 31], [6, 22, 38]], 8 => [22, [38, 38, 39, 39], [6, 24, 42]],
        9 => [22, [36, 36, 36, 37, 37], [6, 26, 46]], 10 => [26, [43, 43, 43, 43, 44], [6, 28, 50]]];
    $len = strlen($text);
    $version = 0;
    foreach ($table as $v => $t) {
        if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= 8 * array_sum($t[1])) {
            $version = $v;
            break;
        }
    }
    if (!$version) {
        return null;
    }
    [$eccLen, $blocks, $align] = $table[$version];
    $capacity = array_sum($blocks) * 8;
    $bits = '0100' . str_pad(decbin($len), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
    }
    $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    for ($pad = 0; strlen($bits) < $capacity; $pad++) {
        $bits .= $pad % 2 ? '00010001' : '11101100';
    }
    $words = array_map('bindec', str_split($bits, 8));

    /* Reed-Solomon over GF(256) */
    $exp = [];
    $log = [];
    for ($i = 0, $x = 1; $i < 255; $i++) {
        $exp[$i] = $x;
        $log[$x] = $i;
        $x <<= 1;
        if ($x > 255) {
            $x ^= 0x11d;
        }
    }
    $mul = function ($a, $b) use ($exp, $log) {
        return $a && $b ? $exp[($log[$a] + $log[$b]) % 255] : 0;
    };
    $gen = [1];
    for ($i = 0; $i < $eccLen; $i++) {
        $next = array_fill(0, count($gen) + 1, 0);
        foreach ($gen as $j => $c) {
            $next[$j] ^= $c;
            $next[$j + 1] ^= $mul($c, $exp[$i]);
        }
        $gen = $next;
    }
    $data = [];
    $ecc = [];
    $at = 0;
    foreach ($blocks as $size) {
        $block = array_slice($words, $at, $size);
        $at += $size;
        $rest = array_merge($block, array_fill(0, $eccLen, 0));
        for ($i = 0; $i < $size; $i++) {
            $f = $rest[$i];
            foreach ($gen as $j => $c) {
                $rest[$i + $j] ^= $mul($c, $f);
            }
        }
        $data[] = $block;
        $ecc[] = array_slice($rest, $size);
    }
    $stream = '';
    for ($i = 0; $i < max($blocks); $i++) {
        foreach ($data as $b) {
            if (isset($b[$i])) {
                $stream .= str_pad(decbin($b[$i]), 8, '0', STR_PAD_LEFT);
            }
        }
    }
    for ($i = 0; $i < $eccLen; $i++) {
        foreach ($ecc as $b) {
            $stream .= str_pad(decbin($b[$i]), 8, '0', STR_PAD_LEFT);
        }
    }

    /* fixed patterns */
    $n = 17 + 4 * $version;
    $m = array_fill(0, $n, array_fill(0, $n, null));
    $set = function ($x, $y, $v) use (&$m, $n) {
        if ($x >= 0 && $y >= 0 && $x < $n && $y < $n) {
            $m[$y][$x] = $v ? 1 : 0;
        }
    };
    foreach ([[0, 0], [$n - 7, 0], [0, $n - 7]] as [$ox, $oy]) {
        for ($y = -1; $y <= 7; $y++) {
            for ($x = -1; $x <= 7; $x++) {
                $d = max(abs($x - 3), abs($y - 3));
                $set($ox + $x, $oy + $y, $d !== 2 && $d !== 4);
            }
        }
    }
    foreach ($align as $ay) {
        foreach ($align as $ax) {
            if ($m[$ay][$ax] !== null) {
                continue;
            }
            for ($y = -2; $y <= 2; $y++) {
                for ($x = -2; $x <= 2; $x++) {
                    $set($ax + $x, $ay + $y, max(abs($x), abs($y)) !== 1);
                }
            }
        }
    }
    for ($i = 8; $i < $n - 8; $i++) {
        $set($i, 6, $i % 2 === 0);
        $set(6, $i, $i % 2 === 0);
    }
    $format = function ($mask) use ($set, $n) {
        $rem = $mask;                       // level M is 00
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $f = (($mask << 10) | $rem) ^ 0x5412;
        $bit = function ($i) use ($f) {
            return ($f >> $i) & 1;
        };
        for ($i = 0; $i <= 5; $i++) {
            $set(8, $i, $bit($i));
        }
        $set(8, 7, $bit(6));
        $set(8, 8, $bit(7));
        $set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $set($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $set(8, $n - 15 + $i, $bit($i));
        }
        $set(8, $n - 8, 1);
    };
    $format(0);
    if ($version >= 7) {
        $rem = $version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 11) & 1) * 0x1f25);
        }
        $v = ($version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $b = ($v >> $i) & 1;
            $set($n - 11 + $i % 3, intdiv($i, 3), $b);
            $set(intdiv($i, 3), $n - 11 + $i % 3, $b);
        }
    }

    /* data, in columns of two from the right */
    $free = [];
    $at = 0;
    for ($right = $n - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5;
        }
        for ($i = 0; $i < $n; $i++) {
            $y = (($right + 1) & 2) === 0 ? $n - 1 - $i : $i;
            foreach ([$right, $right - 1] as $x) {
                if ($m[$y][$x] === null) {
                    $m[$y][$x] = $at < strlen($stream) ? (int) $stream[$at] : 0;
                    $at++;
                    $free[] = [$x, $y];
                }
            }
        }
    }

    /* choose the mask that is easiest to read */
    $rule = [
        function ($x, $y) { return ($x + $y) % 2 === 0; }, function ($x, $y) { return $y % 2 === 0; },
        function ($x, $y) { return $x % 3 === 0; }, function ($x, $y) { return ($x + $y) % 3 === 0; },
        function ($x, $y) { return (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; }, function ($x, $y) { return $x * $y % 2 + $x * $y % 3 === 0; },
        function ($x, $y) { return ($x * $y % 2 + $x * $y % 3) % 2 === 0; }, function ($x, $y) { return (($x + $y) % 2 + $x * $y % 3) % 2 === 0; },
    ];
    $plain = $m;
    $best = null;
    $bestScore = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $m = $plain;
        foreach ($free as [$x, $y]) {
            if ($rule[$mask]($x, $y)) {
                $m[$y][$x] ^= 1;
            }
        }
        $format($mask);
        $lines = [];
        for ($i = 0; $i < $n; $i++) {
            $lines[] = implode('', $m[$i]);
            $lines[] = implode('', array_column($m, $i));
        }
        $score = 0;
        foreach ($lines as $line) {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);
            foreach ($runs[0] as $r) {
                $score += strlen($r) - 2;
            }
            $score += 40 * (substr_count($line, '10111010000') + substr_count($line, '00001011101'));
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $s = $m[$y][$x] + $m[$y][$x + 1] + $m[$y + 1][$x] + $m[$y + 1][$x + 1];
                if ($s === 0 || $s === 4) {
                    $score += 3;
                }
            }
        }
        $dark = array_sum(array_map('array_sum', $m));
        $score += 10 * (int) (abs($dark * 100 / ($n * $n) - 50) / 5);
        if ($score < $bestScore) {
            $bestScore = $score;
            $best = $m;
        }
    }
    return $best;
}

function qr_svg($text)
{
    $m = qr_matrix($text);
    if (!$m) {
        return '';
    }
    $size = count($m) + 8;
    $d = '';
    foreach ($m as $y => $row) {
        foreach ($row as $x => $v) {
            if ($v) {
                $d .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
            }
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . "$size $size" . '" shape-rendering="crispEdges" role="img" aria-label="QR code"><rect width="' . $size . '" height="' . $size . '" fill="#fff"/><path fill="#000" d="' . $d . '"/></svg>';
}

/* ---- Visitors ---------------------------------------------------------- */

$query = (string) ($_SERVER['QUERY_STRING'] ?? '');
$slug = preg_match('/^([a-z0-9][a-z0-9-]{0,59})\/?(?:&(.*))?$/i', $query, $m) && !isset($_GET['api']) && $query !== 'login' ? strtolower($m[1]) : '';
$card = $slug !== '' && $ready ? load($slug) : null;
$public = $slug !== '' && $ready;
if ($card && isset($_GET['vcf'])) {
    header('Content-Type: text/vcard; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"$slug.vcf\"");
    header('X-Content-Type-Options: nosniff');
    echo vcard($card, $slug);
    exit;
}
if ($card && isset($_GET['qr'])) {
    header('Content-Type: image/svg+xml');
    header("Content-Disposition: attachment; filename=\"$slug-qr.svg\"");
    header('X-Content-Type-Options: nosniff');
    echo qr_svg(card_url($slug));
    exit;
}
if ($public && !$card) {
    http_response_code(404);
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; img-src data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');


ini_set('session.use_strict_mode', '1');
session_name('hello');
session_set_cookie_params(['lifetime' => 0, 'path' => $self, 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
if (!$public) {
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}
$fingerprint = hash('sha256', PASSWORD . '|' . __FILE__);
$owner = !$public && $ready && hash_equals($fingerprint, (string) ($_SESSION['auth'] ?? '')) && time() - (int) ($_SESSION['seen'] ?? 0) < IDLE_MINUTES * 60;
if ($owner) {
    $_SESSION['seen'] = time();
}

function csrf_ok()
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    return is_string($sent) && hash_equals($_SESSION['csrf'] ?? '-', $sent);
}

/* Failed passwords are counted per IP on the server, so clearing cookies does not reset them. */
function attempts($change = null, $kind = '', $max = MAX_TRIES)
{
    global $store;
    $ip = ($_SERVER['REMOTE_ADDR'] ?? '?') . $kind;
    return record("$store/tries.php", function (&$all) use ($ip, $change, $max) {
        $row = $all[$ip] ?? [0, 0];
        if ($row[1] && $row[1] <= time()) {
            $row = [0, 0];
        }
        if ($change === 'fail') {
            $row[0]++;
            if ($row[0] >= $max) {
                $row[1] = time() + LOCK_SECONDS;
            }
            $all[$ip] = $row;
        } elseif ($change === 'clear') {
            unset($all[$ip]);
        }
        return $row;
    }) ?: [0, 0];
}

/* ---- Owner: sign in and out ------------------------------------------- */

$error = '';
$do = $_POST['do'] ?? '';
$storeOk = $ready && prepare_store();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $do === 'login' && $storeOk) {
    $given = (string) ($_POST['password'] ?? '');
    if (!csrf_ok()) {
        $error = 'That page had expired. Try again.';
    } elseif (attempts()[1] > time()) {
        $error = 'Too many tries. Wait a few minutes.';
    } elseif ($hashed ? password_verify($given, PASSWORD) : hash_equals(PASSWORD, $given)) {
        attempts('clear');
        session_regenerate_id(true);
        $_SESSION = ['auth' => $fingerprint, 'seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
        header('Location: ' . $self);
        exit;
    } else {
        usleep(400000);
        attempts('fail');
        $error = 'Wrong password.';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $do === 'logout' && csrf_ok()) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $self);
    exit;
}

/* ---- Owner: API -------------------------------------------------------- */

function fail($code, $message)
{
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

function web($url)
{
    $url = trim($url);
    if ($url !== '' && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
        $url = 'https://' . $url;
    }
    if ($url !== '' && (strlen($url) > 300 || !preg_match('#^https?://[^\s/$.?\#][^\s"<>]*$#i', $url) || preg_match('/[\x00-\x20\x7f]/', $url))) {
        fail(400, "That does not look like a web address: $url");
    }
    return $url;
}

if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    if (!$owner || !$storeOk) {
        fail(401, 'Signed out. Reload the page to sign in.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_ok()) {
        fail(403, 'Your session expired. Reload the page.');
    }
    session_write_close();
    $api = (string) $_GET['api'];
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 400000), true) ?: [];
    $was = is_string($in['was'] ?? null) ? $in['was'] : '';
    $old = $was !== '' ? load($was) : null;

    if ($api === 'delete') {
        if ($old) {
            @unlink(card_file($was));
        }
        echo json_encode(['ok' => true]);
        exit;
    }
    if ($api !== 'save') {
        fail(400, 'Unknown request.');
    }
    $c = [];
    foreach (FIELDS as $k => $max) {
        $v = trim(preg_replace($k === 'about' ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', (string) ($in[$k] ?? '')) ?? '');
        preg_match('/^.{0,' . $max . '}/us', $v, $cut);
        $c[$k] = $cut[0] ?? '';
    }
    if ($c['name'] === '') {
        fail(400, 'Enter a name.');
    }
    foreach (['phone', 'whatsapp'] as $k) {
        if ($c[$k] !== '' && !preg_match('/^\+?[0-9 ()\/-]{5,}$/', $c[$k])) {
            fail(400, 'Use digits, spaces and + in phone numbers.');
        }
    }
    if ($c['email'] !== '' && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
        fail(400, 'Check the email address.');
    }
    $c['website'] = web($c['website']);
    $c['links'] = [];
    foreach (array_slice(preg_split('/\s+/', trim((string) ($in['links'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 10) as $l) {
        $c['links'][] = web($l);
    }
    $c['dark'] = !empty($in['dark']);
    $photo = (string) ($in['photo'] ?? '');
    if ($photo === 'keep') {
        $c['photo'] = $old['photo'] ?? '';
    } elseif ($photo === '') {
        $c['photo'] = '';
    } else {
        /* the browser sends a small square JPEG; anything else is refused */
        $raw = strlen($photo) <= MAX_PHOTO * 2 ? base64_decode($photo, true) : false;
        $info = $raw !== false && strlen($raw) <= MAX_PHOTO ? @getimagesizefromstring($raw) : false;
        if (!$info || $info[2] !== IMAGETYPE_JPEG) {
            fail(400, 'The photo could not be used.');
        }
        $c['photo'] = base64_encode($raw);
    }
    $wanted = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string) ($in['slug'] ?? '')) ?: $c['name'])), '-');
    $wanted = substr($wanted !== '' ? $wanted : 'card', 0, 50);
    if ($wanted === 'login') {
        $wanted = 'login-card';
    }
    $new = $wanted;
    for ($i = 2; $new !== $was && is_file(card_file($new)); $i++) {
        if (trim((string) ($in['slug'] ?? '')) !== '') {
            fail(409, 'Another card already uses that link name.');
        }
        $new = "$wanted-$i";
    }
    $c['created'] = $old['created'] ?? time();
    record(card_file($new), function (&$d) use ($c) {
        $d = $c;
    });
    if ($old && $new !== $was) {
        @unlink(card_file($was));
    }
    echo json_encode(['slug' => $new]);
    exit;
}

/* ---- Pages ------------------------------------------------------------- */

$cards = [];
if ($owner && $storeOk) {
    foreach (glob("$store/c-*.php") ?: [] as $f) {
        $s = substr(basename($f, '.php'), 2);
        if ($d = load($s)) {
            $cards[$s] = $d;
        }
    }
    uasort($cards, function ($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });
}
$mark = '<svg class="mark" viewBox="0 0 100 100" aria-hidden="true" fill="currentColor"><path d="M58 2A48 48 0 0 0 58 98C28 80 28 20 58 2Z"/><path d="M58 15A35 35 0 0 1 58 85C92 71 92 29 58 15Z"/></svg>';
$icons = [
    'theme' => '<circle cx="12" cy="12" r="9"/><path d="M12 3v18a9 9 0 0 0 0-18Z" fill="currentColor"/>',
    'out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
    'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3 19.5 19.5 0 0 1-6-6 19.8 19.8 0 0 1-3-8.7A2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.900.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.300-1.300a2 2 0 0 1 2.100-.4c.900.300 1.800.600 2.800.700a2 2 0 0 1 1.700 2z"/>',
    'chat' => '<path d="M21 11.500a8.400 8.400 0 0 1-12.300 7.400L3 21l2.100-5.700A8.400 8.400 0 1 1 21 11.500z"/>',
    'mail' => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>',
    'globe' => '<circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a14.500 14.500 0 0 0 0 20 14.500 14.500 0 0 0 0-20"/>',
    'pin' => '<path d="M20 10c0 5-8 12-8 12s-8-7-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
    'link' => '<path d="M10 13a5 5 0 0 0 7.500.500l3-3a5 5 0 0 0-7-7l-1.700 1.700M14 11a5 5 0 0 0-7.500-.500l-3 3a5 5 0 0 0 7 7l1.700-1.700"/>',
    'save' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M19 8v6M22 11h-6"/><circle cx="9" cy="7" r="4"/>',
];
$icon = function ($name) use ($icons) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icons[$name] . '</svg>';
};
$pretty = function ($url) {
    return rtrim(preg_replace('#^https?://(www\.)?#i', '', $url), '/');
};
$initials = function ($name) {
    preg_match_all('/(?<=^|\s)\p{L}/u', $name, $m);
    return implode('', array_slice($m[0], 0, 2));
};
?>
<!doctype html>
<html lang="en"<?= $card ? ' data-theme="' . ($card['dark'] ? 'dark' : 'light') . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title><?= $card ? e($card['name']) : 'Hello' ?></title>
<link rel="icon" href="data:image/svg+xml,<?= rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="-8 -8 116 116"><rect x="-8" y="-8" width="116" height="116" rx="24"/><path fill="#fff" d="M58 2A48 48 0 0 0 58 98C28 80 28 20 58 2Z"/><path fill="#fff" d="M58 15A35 35 0 0 1 58 85C92 71 92 29 58 15Z"/></svg>') ?>">
<style nonce="<?= e($nonce) ?>">
:root{--bg:#fff;--panel:#f6f6f5;--line:#e6e6e3;--ink:#0b0b0b;--soft:#6b6b68;--hover:#ededeb;--on:#0b0b0b;--onink:#fff;--bad:#b42318;color-scheme:light;--mono:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
:root[data-theme=dark]{--bg:#0b0b0b;--panel:#121212;--line:#262626;--ink:#f4f4f2;--soft:#9a9a96;--hover:#1d1d1d;--on:#f4f4f2;--onink:#0b0b0b;--bad:#ff8a80;color-scheme:dark}
*{box-sizing:border-box;margin:0;padding:0}
[hidden]{display:none!important}
body{font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;min-height:100dvh;display:flex;flex-direction:column}
svg{width:18px;height:18px;flex:none}
button,input,select,textarea{font:inherit;color:inherit}
button,.btn{cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;padding:0 20px;border:1px solid var(--line);border-radius:999px;background:var(--bg);white-space:nowrap;text-decoration:none;color:inherit}
button:hover,.btn:hover{background:var(--hover)}
.primary{background:var(--on)!important;color:var(--onink)!important;border-color:var(--on)!important}
.primary:hover{opacity:.85}
button:disabled{opacity:.4;cursor:default}
button.icon{width:38px;min-height:38px;padding:0;border-color:transparent;background:transparent}
:focus-visible{outline:2px solid var(--ink);outline-offset:2px}
input,select,textarea{width:100%;min-height:42px;padding:8px 14px;border:1px solid var(--line);border-radius:12px;background:var(--bg)}
textarea{resize:vertical;min-height:70px}
.mark{width:22px;height:22px}
.brand{display:flex;align-items:center;gap:10px;font-weight:600;white-space:nowrap}
.brand small{font-weight:400;color:var(--soft)}
header{display:flex;align-items:center;gap:6px;padding:10px 14px;border-bottom:1px solid var(--line)}
header .brand{margin-right:auto}
header form{display:contents}
main{width:100%;max-width:640px;margin:0 auto;padding:36px 16px 60px}
.centre{flex:1;display:flex;flex-direction:column;justify-content:center}
h1{font-size:2rem;letter-spacing:-.035em;line-height:1.15;margin-bottom:8px}
h2{font-size:1.05rem;margin:34px 0 10px}
.lead{color:var(--soft);margin-bottom:22px}
.stack{display:flex;flex-direction:column;gap:12px}
.error{color:var(--bad)}
code{font:13px var(--mono);background:var(--panel);border:1px solid var(--line);border-radius:10px;padding:12px;display:block;overflow-x:auto}
.options{display:grid;grid-template-columns:1fr 1fr;gap:12px}
label{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--soft)}
label input,label select,label textarea{color:var(--ink);font-size:15px}
.wide{grid-column:1/-1}
label.check{flex-direction:row;align-items:flex-start;gap:10px}
label.check input{width:18px;min-height:18px;height:18px;flex:none;accent-color:var(--on)}
.card{border:1px solid var(--line);border-radius:18px;padding:18px;margin-bottom:12px}
.card .top{display:flex;justify-content:space-between;gap:10px;align-items:baseline}
.card b{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.card p{color:var(--soft);font-size:.9rem}
.row{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.row input{flex:1 1 200px;width:auto;font:13px var(--mono)}

.visit{align-items:center;justify-content:center;padding:20px 14px;background:var(--panel)}
.bc{width:100%;max-width:400px;background:var(--bg);border:1px solid var(--line);border-radius:28px;overflow:hidden;text-align:center;padding:34px 24px 24px}
.avatar{width:112px;height:112px;border-radius:50%;margin:0 auto 16px;display:grid;place-items:center;background:var(--on);color:var(--onink);font-size:2.2rem;font-weight:600;overflow:hidden;text-transform:uppercase}
.avatar img{width:100%;height:100%;object-fit:cover}
.bc h1{font-size:1.75rem;margin:0}
.bc .role{color:var(--soft)}
.bc .about{margin-top:12px;white-space:pre-line;overflow-wrap:anywhere}
.bc .save{width:100%;margin-top:20px;min-height:50px}
.quick{display:flex;gap:10px;justify-content:center;margin-top:12px}
.quick a{flex:1;flex-direction:column;gap:2px;border-radius:16px;min-height:62px;padding:8px;font-size:.8rem}
.rows{margin-top:18px;text-align:left}
.rows a,.rows div{display:flex;gap:14px;align-items:center;padding:13px 2px;border-top:1px solid var(--line);color:inherit;text-decoration:none;overflow-wrap:anywhere;min-width:0}
.rows a:hover{text-decoration:underline}
.qr{margin:18px auto 0;width:168px}
.qr svg{display:block;width:100%;height:auto;border-radius:14px;border:1px solid var(--line)}
.by{margin-top:14px;font-size:.8rem;color:var(--soft)}
.by a{color:inherit}
.item{display:flex;gap:14px;align-items:center}
.item .avatar{width:52px;height:52px;margin:0;font-size:1rem;flex:none}
.item div:nth-child(2){min-width:0;flex:1}
.item p{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#editor{margin:22px 0 26px}
#editor[hidden]{display:none}
#app>.card:first-of-type{margin-top:22px}
@media(max-width:520px){.options{grid-template-columns:1fr}.brand small{display:none}}
</style>
<?php if (!$public) : ?><script nonce="<?= e($nonce) ?>">(function(){var t;try{t=localStorage.getItem('hello-theme')}catch(e){}document.documentElement.dataset.theme=t||(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light')})();</script><?php endif ?>
</head>
<body<?= $card ? ' class="visit"' : '' ?>>
<?php if ($card) : $c = $card; ?>
<article class="bc">
  <div class="avatar"><?php if ($c['photo'] !== '') : ?><img src="data:image/jpeg;base64,<?= e($c['photo']) ?>" alt="<?= e($c['name']) ?>"><?php else : ?><?= e($initials($c['name'])) ?><?php endif ?></div>
  <h1><?= e($c['name']) ?></h1>
  <p class="role"><?= e(implode(' · ', array_filter([$c['title'], $c['company']], 'strlen'))) ?></p>
  <?php if ($c['about'] !== '') : ?><p class="about"><?= e($c['about']) ?></p><?php endif ?>
  <a class="btn primary save" href="<?= e("$self?$slug&vcf=1") ?>"><?= $icon('save') ?> Save contact</a>
  <div class="quick">
    <?php if ($c['phone'] !== '') : ?><a class="btn" href="tel:<?= e(preg_replace('/[^0-9+]/', '', $c['phone'])) ?>"><?= $icon('phone') ?>Call</a><?php endif ?>
    <?php if ($c['whatsapp'] !== '') : ?><a class="btn" href="https://wa.me/<?= e(preg_replace('/\D/', '', $c['whatsapp'])) ?>" rel="noopener"><?= $icon('chat') ?>WhatsApp</a><?php endif ?>
    <?php if ($c['email'] !== '') : ?><a class="btn" href="mailto:<?= e($c['email']) ?>"><?= $icon('mail') ?>Email</a><?php endif ?>
  </div>
  <div class="rows">
    <?php if ($c['phone'] !== '') : ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $c['phone'])) ?>"><?= $icon('phone') ?><?= e($c['phone']) ?></a><?php endif ?>
    <?php if ($c['email'] !== '') : ?><a href="mailto:<?= e($c['email']) ?>"><?= $icon('mail') ?><?= e($c['email']) ?></a><?php endif ?>
    <?php if ($c['website'] !== '') : ?><a href="<?= e($c['website']) ?>" rel="noopener"><?= $icon('globe') ?><?= e($pretty($c['website'])) ?></a><?php endif ?>
    <?php foreach ($c['links'] as $l) : ?><a href="<?= e($l) ?>" rel="noopener"><?= $icon('link') ?><?= e($pretty($l)) ?></a><?php endforeach ?>
    <?php if ($c['address'] !== '') : ?><div><?= $icon('pin') ?><?= e($c['address']) ?></div><?php endif ?>
  </div>
  <div class="qr"><?= qr_svg(card_url($slug)) ?></div>
  <p class="by">Scan to open this card</p>
</article>
<?php else : ?>
<header>
  <span class="brand"><?= $mark ?> Hello <small>by NXG Codes</small></span>
  <?php if (!$public) : ?><button class="icon" id="theme" title="Light or dark" aria-label="Light or dark"><?= $icon('theme') ?></button><?php endif ?>
  <?php if ($owner) : ?><form method="post" action="<?= e($self) ?>"><input type="hidden" name="do" value="logout"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><button class="icon" title="Sign out" aria-label="Sign out"><?= $icon('out') ?></button></form><?php endif ?>
</header>
<?php if (!$ready) : ?>
<main class="centre stack"><h1>Set a password first</h1><p class="lead">Open this file on your server and fill in the <b>PASSWORD</b> line near the top, with at least 10 characters.</p><code>const PASSWORD = 'choose-a-long-password';</code></main>
<?php elseif ($public) : ?>
<main class="centre"><h1>No card here</h1><p class="lead">This card does not exist or has been removed.</p></main>
<?php elseif (!$storeOk) : ?>
<main class="centre"><h1>Hello cannot save cards</h1><p class="lead">Make the folder that holds this file writable, or set <b>STORE</b> to a folder that is.</p></main>
<?php elseif (!$owner) : ?>
<main class="centre"><form class="stack" method="post" action="<?= e($self) ?>">
  <h1>Your card, one scan away</h1>
  <p class="lead">Sign in to make and edit cards.</p>
  <input type="hidden" name="do" value="login"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
  <input type="password" name="password" placeholder="Password" aria-label="Password" autocomplete="current-password" required autofocus>
  <?php if ($error) : ?><p class="error" role="alert"><?= e($error) ?></p><?php endif ?>
  <button class="primary">Sign in</button>
</form></main>
<?php else : ?>
<main id="app" data-csrf="<?= e($_SESSION['csrf']) ?>">
  <h1><?= $cards ? 'Your cards' : 'Make your first card' ?></h1>
  <p class="lead">Share the link or the QR code. People can save you to their contacts in one tap.</p>
  <p><button class="primary" id="add"<?= $cards ? '' : ' hidden' ?>>New card</button></p><p></p>
  <form id="editor" class="stack"<?= $cards ? ' hidden' : '' ?>>
    <input type="hidden" id="was">
    <div class="options">
      <label class="wide">Name<input id="f-name" maxlength="80" required></label>
      <label>Job title<input id="f-title" maxlength="80"></label>
      <label>Company<input id="f-company" maxlength="80"></label>
      <label>Phone<input id="f-phone" inputmode="tel" maxlength="30" placeholder="+91 98765 43210"></label>
      <label>WhatsApp<input id="f-whatsapp" inputmode="tel" maxlength="30" placeholder="with country code"></label>
      <label>Email<input id="f-email" type="email" maxlength="120"></label>
      <label>Website<input id="f-website" maxlength="300"></label>
      <label class="wide">Address<input id="f-address" maxlength="200"></label>
      <label class="wide">About<textarea id="f-about" maxlength="300"></textarea></label>
      <label class="wide">Social and other links, one per line<textarea id="links" placeholder="instagram.com/yourname"></textarea></label>
      <label>Photo<input type="file" id="photo" accept="image/*"></label>
      <label>Link name, optional<input id="slug" maxlength="50" placeholder="from your name"></label>
      <label class="check"><input type="checkbox" id="dark"> Dark card</label>
      <label class="check" id="dropwrap" hidden><input type="checkbox" id="nophoto"> Remove photo</label>
    </div>
    <div class="row"><button class="primary" id="save">Save card</button><button type="button" id="cancel"<?= $cards ? '' : ' hidden' ?>>Cancel</button></div>
    <p id="state" class="error" aria-live="polite"></p>
  </form>
  <?php foreach ($cards as $s => $c) : ?>
  <div class="card" data-slug="<?= e($s) ?>" data-link="<?= e(card_url($s)) ?>" data-card="<?= e(json_encode(array_diff_key($c, ['photo' => 1]) + ['hasPhoto' => $c['photo'] !== ''])) ?>">
    <div class="item"><div class="avatar"><?php if ($c['photo'] !== '') : ?><img src="data:image/jpeg;base64,<?= e($c['photo']) ?>" alt=""><?php else : ?><?= e($initials($c['name'])) ?><?php endif ?></div>
      <div><b><?= e($c['name']) ?></b><p><?= e(implode(' · ', array_filter([$c['title'], $c['company']], 'strlen'))) ?></p></div></div>
    <div class="row"><button class="primary" data-copy>Copy link</button><a class="btn" href="<?= e("$self?$s") ?>" target="_blank" rel="noopener">View</a><a class="btn" href="<?= e("$self?$s&qr=1") ?>">QR code</a><button data-edit>Edit</button><button data-delete>Delete</button></div>
  </div>
  <?php endforeach ?>
</main>
<?php endif ?>
<?php endif ?>

<?php if (!$public) : ?><script nonce="<?= e($nonce) ?>">
'use strict';
(() => {
const $ = id => document.getElementById(id);
$('theme').onclick = () => {
  const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
  document.documentElement.dataset.theme = next;
  try { localStorage.setItem('hello-theme', next); } catch {}
};
const app = $('app');
if (!app) return;
const FIELDS = ['name', 'title', 'company', 'phone', 'whatsapp', 'email', 'website', 'address', 'about'];
async function call(api, body) {
  const res = await fetch('?api=' + api, {method: 'POST', body: JSON.stringify(body), headers: {'X-CSRF-Token': app.dataset.csrf, 'Content-Type': 'application/json'}});
  const data = await res.json().catch(() => ({error: 'The server did not answer properly.'}));
  if (!res.ok || data.error) throw new Error(data.error || 'Request failed.');
  return data;
}
/* The photo is cropped square and shrunk here, so large phone pictures are fine. */
async function square(file) {
  const img = await createImageBitmap(file), side = Math.min(img.width, img.height), c = document.createElement('canvas');
  c.width = c.height = 400;
  const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, 400, 400);
  g.drawImage(img, (img.width - side) / 2, (img.height - side) / 2, side, side, 0, 0, 400, 400);
  return c.toDataURL('image/jpeg', 0.82).split(',')[1];
}
function open(card) {
  const d = card ? JSON.parse(card.dataset.card) : {};
  $('editor').reset(); $('state').textContent = '';
  $('was').value = card ? card.dataset.slug : '';
  FIELDS.forEach(f => $('f-' + f).value = d[f] || '');
  $('links').value = (d.links || []).join('\n');
  $('slug').value = card ? card.dataset.slug : '';
  $('dark').checked = !!d.dark;
  $('dropwrap').hidden = !d.hasPhoto;
  $('editor').hidden = false; window.scrollTo(0, 0); $('f-name').focus();
}
$('add').onclick = () => open(null);
$('cancel').onclick = () => $('editor').hidden = true;
$('editor').onsubmit = async e => {
  e.preventDefault();
  $('save').disabled = true; $('state').textContent = '';
  try {
    const file = $('photo').files[0];
    const body = {was: $('was').value, slug: $('slug').value, links: $('links').value, dark: $('dark').checked,
      photo: file ? await square(file).catch(() => { throw new Error('That picture could not be read.'); }) : ($('nophoto').checked ? '' : 'keep')};
    FIELDS.forEach(f => body[f] = $('f-' + f).value);
    await call('save', body);
    location.reload();
  } catch (err) { $('state').textContent = err.message; $('save').disabled = false; }
};
document.querySelectorAll('.card').forEach(card => {
  const b = s => card.querySelector(s);
  b('[data-copy]').onclick = async e => {
    try { await navigator.clipboard.writeText(card.dataset.link); }
    catch { const t = document.body.appendChild(Object.assign(document.createElement('textarea'), {value: card.dataset.link})); t.select(); document.execCommand('copy'); t.remove(); }
    e.target.textContent = 'Copied'; setTimeout(() => e.target.textContent = 'Copy link', 1500);
  };
  b('[data-edit]').onclick = () => open(card);
  let armed;
  b('[data-delete]').onclick = async e => {
    if (!armed) { armed = setTimeout(() => { armed = 0; e.target.textContent = 'Delete'; }, 3000); e.target.textContent = 'Delete for good?'; return; }
    try { await call('delete', {was: card.dataset.slug}); location.reload(); } catch (err) { $('state').textContent = err.message; }
  };
});
})();
</script><?php endif ?>
</body>
</html>
