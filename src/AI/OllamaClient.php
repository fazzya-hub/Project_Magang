<?php
declare(strict_types=1);

namespace App\AI;

/**
 * Klien HTTP server-side (cURL) menuju endpoint lokal Ollama (/api/tags & /api/chat).
 * Karena berjalan dari server PHP, browser tidak terkena pembatasan CORS.
 */
final class OllamaClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $fixedModel,
        private readonly float $temperature = 0.1,
        private readonly int $timeoutSeconds = 300,
        private readonly int $numCtx = 8192
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public static function getStrictJsonSchema(): array
    {
        $blockArraySchema = [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['paragraph', 'list_level_1', 'list_level_2', 'list_level_3', 'list_level_4'],
                    ],
                    'text' => ['type' => 'string'],
                ],
                'required' => ['type', 'text'],
                'additionalProperties' => false,
            ],
        ];

        $formatAssessmentSchema = [
            'type' => 'object',
            'properties' => [
                'classification' => [
                    'type' => 'string',
                    'enum' => ['sesuai_format', 'non_format_penulisan'],
                ],
                'is_non_format' => ['type' => 'boolean'],
                'structure_valid' => ['type' => 'boolean'],
                'writing_rules_valid' => ['type' => 'boolean'],
                'non_format_reasons' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'maxLength' => 140],
                    'maxItems' => 3,
                ],
                'coded_draft_fixes' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'maxLength' => 140],
                    'maxItems' => 3,
                ],
                'summary' => [
                    'type' => 'string',
                    'maxLength' => 180,
                ],
            ],
            'required' => [
                'classification',
                'is_non_format',
                'structure_valid',
                'writing_rules_valid',
                'non_format_reasons',
                'coded_draft_fixes',
                'summary',
            ],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'fungsi_diuji' => $blockArraySchema,
                'fungsi_tidak_diuji' => $blockArraySchema,
                'format_assessment' => $formatAssessmentSchema,
            ],
            'required' => ['fungsi_diuji', 'fungsi_tidak_diuji', 'format_assessment'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array{state: string, message: string, activeModel: string, baseUrl: string}
     */
    public function checkStatus(): array
    {
        $url = rtrim($this->baseUrl, '/') . '/api/tags';
        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'state' => 'offline',
                'message' => 'Ekstensi cURL PHP tidak tersedia.',
                'activeModel' => $this->fixedModel,
                'baseUrl' => $this->baseUrl,
            ];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);

        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($body === false || $httpCode === 0) {
            return [
                'state' => 'offline',
                'message' => "Server Ollama belum aktif di {$this->baseUrl}. Jalankan ollama serve atau start-ai.bat. ({$curlErr})",
                'activeModel' => $this->fixedModel,
                'baseUrl' => $this->baseUrl,
            ];
        }

        if ($httpCode !== 200) {
            return [
                'state' => 'offline',
                'message' => "Ollama merespons dengan status HTTP {$httpCode}.",
                'activeModel' => $this->fixedModel,
                'baseUrl' => $this->baseUrl,
            ];
        }

        $data = json_decode((string) $body, true);
        $models = is_array($data['models'] ?? null) ? $data['models'] : [];
        $names = array_map(
            static fn (array $m): string => strtolower((string) ($m['name'] ?? $m['model'] ?? '')),
            $models
        );

        $target = strtolower($this->fixedModel);
        $found = in_array($target, $names, true) || in_array($target . ':latest', $names, true);

        if (!$found) {
            return [
                'state' => 'model_missing',
                'message' => "Ollama aktif, tetapi model \"{$this->fixedModel}\" belum tersedia. Jalankan: ollama pull {$this->fixedModel}",
                'activeModel' => $this->fixedModel,
                'baseUrl' => $this->baseUrl,
            ];
        }

        return [
            'state' => 'connected',
            'message' => "Terhubung ke Ollama ({$this->fixedModel})",
            'activeModel' => $this->fixedModel,
            'baseUrl' => $this->baseUrl,
        ];
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @return array{content: string, durationMs: int, modelUsed: string}
     */
    public function chatStructured(array $messages): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($this->timeoutSeconds + 30);
        }

        $url = rtrim($this->baseUrl, '/') . '/api/chat';
        $payload = json_encode([
            'model' => $this->fixedModel,
            'messages' => $messages,
            'stream' => false,
            'format' => self::getStrictJsonSchema(),
            'options' => [
                'temperature' => $this->temperature,
                'repeat_penalty' => 1.15,
                'num_ctx' => $this->numCtx,
                'num_predict' => 2048,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payload === false) {
            throw new \RuntimeException('Gagal menyusun payload JSON untuk Ollama.');
        }

        $started = microtime(true);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Gagal menginisialisasi koneksi cURL ke Ollama.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false || $httpCode === 0) {
            throw new \RuntimeException(
                "Gagal menghubungi server Ollama ({$url}). Pastikan `ollama serve` berjalan. ({$curlErr})"
            );
        }

        $decoded = json_decode((string) $response, true);
        if ($httpCode !== 200) {
            $errMsg = is_array($decoded) && isset($decoded['error']) ? (string) $decoded['error'] : (string) $response;
            throw new \RuntimeException("Ollama HTTP {$httpCode}: {$errMsg}");
        }

        if (!is_array($decoded) || !isset($decoded['message']['content'])) {
            throw new \RuntimeException('Format respons dari Ollama tidak valid atau kosong.');
        }

        return [
            'content' => trim((string) $decoded['message']['content']),
            'durationMs' => (int) round((microtime(true) - $started) * 1000),
            'modelUsed' => $this->fixedModel,
        ];
    }
}
