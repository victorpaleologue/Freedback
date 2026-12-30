<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Freedback\Http\Server;
use Freedback\Storage\MySqlStore;
use Freedback\Validation\ShaclGateway;

$dsn = getenv('FREEDBACK_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;dbname=freedback;charset=utf8mb4';
$user = getenv('FREEDBACK_MYSQL_USER') ?: 'root';
$password = getenv('FREEDBACK_MYSQL_PASSWORD') ?: '';
$baseUrl = rtrim(getenv('FREEDBACK_BASE_URL') ?: 'http://localhost:8080', '/');
$sidecar = getenv('FREEDBACK_SHACL_SIDECAR')
    ?: __DIR__ . '/../../../target/release/examples/shacl_sidecar';

$store = MySqlStore::connect($dsn, $user, $password);
$shacl = new ShaclGateway($sidecar);
$server = new Server($store, $shacl, $baseUrl);

$headers = [];
foreach (getallheaders() ?: [] as $name => $value) {
    $headers[strtolower($name)] = $value;
}

$response = $server->handle([
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
    'path' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/',
    'query' => $_GET,
    'headers' => $headers,
    'body' => file_get_contents('php://input') ?: '',
]);

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header("{$name}: {$value}");
}
echo $response['body'];
