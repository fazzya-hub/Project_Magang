<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('GET', 'POST');

try {
    $loader = apiContainer()->promptLoader();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        sendJson([
            'ok' => true,
            'systemPrompt' => $loader->readSystemPrompt(),
            'feedbackTemplate' => $loader->readFeedbackTemplate(),
            'filePath' => 'prompts/system_prompt.txt',
        ]);
    }

    $body = readJsonInput();
    $newPrompt = (string) ($body['systemPrompt'] ?? '');
    $loader->saveSystemPrompt($newPrompt);

    sendJson([
        'ok' => true,
        'message' => 'File eksternal prompts/system_prompt.txt berhasil diperbarui.',
        'systemPrompt' => $loader->readSystemPrompt(),
    ]);
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
