<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('GET');

try {
    $container = apiContainer();
    $ollama = $container->ollamaClient()->checkStatus();
    $history = $container->feedbackRepository()->all();
    $cfg = $container->config();

    sendJson([
        'ok' => true,
        'ollama' => $ollama,
        'historyCount' => count($history),
        'activeFewShotLimit' => (int) $cfg['few_shot']['active_limit'],
        'promptFile' => 'prompts/system_prompt.txt',
    ]);
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
