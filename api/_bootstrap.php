<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use App\AppContainer;

/**
 * Helper bersama untuk seluruh endpoint REST JSON di folder `api/`.
 */
function apiContainer(): AppContainer
{
    return new AppContainer();
}

function sendJson(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        sendJson(['ok' => false, 'error' => 'Payload JSON tidak valid.'], 400);
    }
    return $decoded;
}

function requireMethod(string ...$allowedMethods): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, $allowedMethods, true)) {
        sendJson(['ok' => false, 'error' => "Metode {$method} tidak diizinkan."], 405);
    }
}
