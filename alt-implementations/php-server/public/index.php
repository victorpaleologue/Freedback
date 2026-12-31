<?php

declare(strict_types=1);

// Never let PHP print errors into a response: a failed database connection
// would otherwise show its credentials. Details go to the PHP error log.
ini_set('display_errors', '0');
ini_set('serialize_precision', '-1');

require __DIR__ . '/../vendor/autoload.php';

use Freedback\Config;
use Freedback\Http\Server;
use Freedback\Storage\MySqlStore;
use Freedback\Validation\Validator;

try {
    $config = Config::load(dirname(__DIR__));
    $server = new Server(
        MySqlStore::connect($config->dsn, $config->dbUser, $config->dbPassword),
        Validator::default(),
        $config->baseUrl,
        $config->oauthTokens,
        cacheMaxAge: $config->cacheMaxAge,
        corsAllowAll: $config->corsAllowAll,
        defaultLicense: $config->defaultLicense,
        appKeys: $config->appKeys,
        readKeys: $config->readKeys,
    );

    $headers = [];
    foreach (getallheaders() ?: [] as $name => $value) {
        $headers[strtolower((string) $name)] = $value;
    }
    // Where Apache leaves the header after public/.htaccess has rescued it.
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($auth !== '') {
        $headers['authorization'] ??= $auth;
    }

    // Routes are relative to base_url, which may include a folder.
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
    $prefix = (string) parse_url($config->baseUrl, PHP_URL_PATH);
    if ($prefix !== '' && str_starts_with($path, "{$prefix}/")) {
        $path = substr($path, strlen($prefix));
    }

    $response = $server->handle([
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'path' => $path,
        'query' => array_filter($_GET, 'is_string'),
        'headers' => $headers,
        'body' => (string) file_get_contents('php://input'),
    ]);
} catch (\Throwable $e) {
    error_log('freedback: ' . get_class($e) . ': ' . $e->getMessage());
    $response = [
        'status' => 500,
        'headers' => ['Content-Type' => 'application/json'],
        'body' => '{"error":"internal server error"}',
    ];
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header("{$name}: {$value}");
}
echo $response['body'];
