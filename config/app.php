<?php
declare(strict_types=1);

/**
 * Konfigurasi terpusat modul Web SIT Automator (T.4.1 -> T.4.2).
 * Seluruh path file prompt eksternal (.txt) dan storage histori koreksi diatur di sini.
 */
$baseDir = dirname(__DIR__);

return [
    'ollama' => [
        'base_url' => 'http://localhost:11434',
        // Model AI dikunci tetap ke satu model agar konsistensi validasi & pembelajaran histori terjaga
        'model' => 'qwen2.5:3b',
        'temperature' => 0.1,
        'timeout_seconds' => 420,
        'num_ctx' => 6144,
    ],
    'paths' => [
        'base_dir' => $baseDir,
        'system_prompt_file' => $baseDir . DIRECTORY_SEPARATOR . 'prompts' . DIRECTORY_SEPARATOR . 'system_prompt.txt',
        'feedback_prompt_file' => $baseDir . DIRECTORY_SEPARATOR . 'prompts' . DIRECTORY_SEPARATOR . 'feedback_revise_prompt.txt',
        'puebi_dictionary_file' => $baseDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'puebi_dictionary.json',
        'history_file' => $baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'feedback_history.json',
    ],
    'few_shot' => [
        'active_limit' => 1,
        'max_stored' => 30,
        'max_learned_rules' => 6,
    ],
];
