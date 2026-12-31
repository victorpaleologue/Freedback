<?php

// Installation check. In a browser: /check.php?key=<check_key from config.php>.
// Over SSH: php public/check.php
//
// Written in old-style PHP so that it can still run, and say so, on a host
// whose PHP version is too old for the rest of the code.

ini_set('display_errors', '0');

$root = dirname(__DIR__);
$cli = PHP_SAPI === 'cli';
$failed = 0;

function report($ok, $label, $fix)
{
    global $failed;
    echo $ok ? "OK    $label\n" : "FAIL  $label\n      -> $fix\n";
    if (!$ok) {
        $failed++;
    }
    return $ok;
}

if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $settings = is_file("$root/config.php") ? require "$root/config.php" : array();
    $key = is_array($settings) && isset($settings['check_key']) ? (string) $settings['check_key'] : '';
    if ($key === '' || !isset($_GET['key']) || !hash_equals($key, (string) $_GET['key'])) {
        http_response_code(404);
        exit("Nothing to see here. To run the check, set 'check_key' in config.php and open /check.php?key=<that value>\n");
    }
}

if (!report(PHP_VERSION_ID >= 80100, 'PHP 8.1 or newer (this is ' . PHP_VERSION . ')', 'choose a newer PHP version in your hosting panel')) {
    exit(1);
}
foreach (array('pdo_mysql', 'openssl', 'json') as $extension) {
    report(extension_loaded($extension), "PHP extension $extension", 'enable it in your hosting panel, or ask your host');
}
if (!report(is_file("$root/vendor/autoload.php"), 'all files uploaded', 'the vendor/ folder is missing: upload the whole package again') || $failed) {
    exit(1);
}

ini_set('serialize_precision', '-1');
require "$root/vendor/autoload.php";

try {
    $config = Freedback\Config::load($root);
    report(true, 'config.php', '');
} catch (Throwable $e) {
    report(false, 'config.php', $e->getMessage());
    exit(1);
}

report(strpos($config->baseUrl, 'https://') === 0, "base_url uses https ({$config->baseUrl})", 'turn on HTTPS for this site, then fix base_url');
echo 'NOTE  publishing: ' . ($config->appKeys ? 'needs an app key (' . implode(', ', array_keys($config->appKeys)) . ')' : 'open to anyone') . "\n";
echo 'NOTE  reading: ' . ($config->readKeys ? 'needs a read key (' . implode(', ', array_keys($config->readKeys)) . ')' : 'open to anyone') . "\n";
if (!$cli) {
    $expected = parse_url($config->baseUrl, PHP_URL_HOST) . parse_url($config->baseUrl, PHP_URL_PATH) . '/check.php';
    $actual = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']) . strtok($_SERVER['REQUEST_URI'], '?');
    report($expected === $actual, 'base_url matches the address of this page', "you opened $actual but base_url says $expected");
}

try {
    $pdo = new PDO($config->dsn, $config->dbUser, $config->dbPassword, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    report(true, 'database connection', '');

    $query = $pdo->query("SELECT table_name AS n, table_collation AS c FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name IN ('annotations', 'tombstones')");
    $tables = $query->fetchAll(PDO::FETCH_KEY_PAIR);
    if (report(count($tables) === 2, 'database tables', 'import schema/schema.sql (README, step 3)')) {
        report(
            array_unique(array_values($tables)) === array('utf8mb4_bin'),
            'database tables are case-sensitive',
            'they were not created by schema/schema.sql: drop both tables and import it again'
        );
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO annotations (dedup_id, target, issuer, iat, body, inserted_at) VALUES ('check', '', '', 0, '{}', 0)");
        $pdo->exec("DELETE FROM annotations WHERE dedup_id = 'check'");
        $pdo->rollBack();
        report(true, 'database is writable', '');
    }
} catch (Throwable $e) {
    report(false, 'database', $e->getMessage());
}

try {
    $author = new Freedback\Client\Author();
    $validator = Freedback\Validation\Validator::default();
    $good = $validator->check(json_decode(json_encode($author->rating('https://example.com/', 4))));
    $bad = $validator->check(json_decode(json_encode($author->rating('https://example.com/', 9))));
    report($good['conforms'] === true && $bad['conforms'] === false, 'validator', 'it gives wrong answers: upload the whole package again');
    report(Freedback\Identity\Verifier::verifyAnnotation($good['annotation']), 'signatures', 'please report this, with your PHP and OpenSSL versions: ' . OPENSSL_VERSION_TEXT);
} catch (Throwable $e) {
    report(false, 'validator', $e->getMessage());
}

echo $failed ? "\n$failed problem(s) to fix.\n" : "\nEverything is in order.\n";
if (!$cli) {
    echo "When you are done, empty 'check_key' in config.php to switch this page off.\n";
}
exit($failed ? 1 : 0);
