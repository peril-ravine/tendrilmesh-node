<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Trellis\Node\Bootstrap;

require dirname(__DIR__).'/vendor/autoload.php';

// Load .env if present (optional in containerized deployments)
if (is_file(dirname(__DIR__).'/.env')) {
    Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
}

$app = new Bootstrap;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$body = file_get_contents('php://input') ?: '';

$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$referer = $_SERVER['HTTP_REFERER'] ?? null;
$authorization = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? null;

$ip = $_SERVER['REMOTE_ADDR'] ?? null;

$app->kernel->handle($method, $path, $body, $host, $_GET, $referer, $authorization, $_FILES, $ip)->send();
