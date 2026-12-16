<?php

declare(strict_types=1);

require_once __DIR__ . '/src/EnvLoader.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/SensorRegisterHandler.php';

EnvLoader::load(__DIR__ . '/.env', '/home/realtime/sensor_app/.env');

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, PHP_URL_PATH);
$normalizedPath = rtrim($path ?: '/', '/') ?: '/';

if ($normalizedPath === '/' || $normalizedPath === '/hello.php') {
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Hello King is Here\n";
    exit;
}

if ($normalizedPath === '/api/v1/sensors/register') {
    header('Content-Type: application/json; charset=UTF-8');

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed. Use POST.',
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    SensorRegisterHandler::handle();
    exit;
}

http_response_code(404);
header('Content-Type: application/json; charset=UTF-8');
echo json_encode([
    'success' => false,
    'error' => 'Not found',
], JSON_UNESCAPED_SLASHES);
