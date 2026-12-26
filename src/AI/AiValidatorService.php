<?php
declare(strict_types=1);

namespace App\AI;

use App\Parser\PuebiFormatter;
use App\Storage\FeedbackRepository;
use App\Support\BlockNormalizer;

/**
 * Layanan Format Gatekeeper, Validasi & Perbaikan AI (Stage 2).
 * Menggabungkan teks sumber T.4.1 + Diagnostik & Draf Coding Non-AI (Stage 1) + Prompt Eksternal (.txt)
 * + Histori Koreksi & Feedback, menentukan status `non_format_penulisan` vs `sesuai_format`,
 * memperbaiki kesalahan coding Stage 1, lalu menerapkan Guardrail Auto-List.
 */
final class AiValidatorService
{
    private readonly PuebiFormatter $puebiFormatter;

    public function __construct(
        private readonly PromptLoader $promptLoader,
        private readonly OllamaClient $ollamaClient,
        private readonly FeedbackRepository $feedbackRepo,
        private readonly int $activeFewShotLimit = 1,
        ?PuebiFormatter $puebiFormatter = null
    ) {
        $this->puebiFormatter = $puebiFormatter ?? new PuebiFormatter();
    }

    /**
     * Menilai status non-format penulisan dan menyempurnakan draf coding non-AI (Stage 1).
     *
     * @param array<string, mixed>|null $draftBlocks
     * @param array<string, mixed>|null $parserDiagnostics
     * @return array{
     *   result: array<string, mixed>,
     *   formatAssessment: array<string, mixed>,
     *   usedFewShotCount: int,
     *   modelUsed: string,
     *   durationMs: int
     * }
     */
    public function validateAndPolish(
        string $rawFungsiDiuji,
        string $rawFungsiTidakDiuji,
        ?array $draftBlocks = null,
        ?array $parserDiagnostics = null
    ): array {
        $references = $this->feedbackRepo->all();
        [$messages, $usedFewShotCount] = $this->buildValidationMessages(
            $rawFungsiDiuji,
            $rawFungsiTidakDiuji,
            $draftBlocks,
            $parserDiagnostics,
            $references
        );

        return $this->runAndNormalize($messages, $usedFewShotCount, $parserDiagnostics, true, $draftBlocks);
    }

    /**
     * Merevisi hasil JSON dan penilaian format saat ini berdasarkan feedback tertulis dari pengguna.
     *
     * @param array<string, mixed> $currentResult
     * @param array<string, mixed>|null $currentAssessment
     * @param array<string, mixed>|null $parserDiagnostics
     * @return array{
     *   result: array<string, mixed>,
     *   formatAssessment: array<string, mixed>,
     *   usedFewShotCount: int,
     *   modelUsed: string,
     *   durationMs: int
     * }
     */
    public function reviseWithFeedback(
        string $rawFungsiDiuji,
        string $rawFungsiTidakDiuji,
        array $currentResult,
        string $feedbackNote,
        ?array $currentAssessment = null,
        ?array $parserDiagnostics = null
    ): array {
        $references = $this->feedbackRepo->all();
        [$messages, $usedFewShotCount] = $this->buildValidationMessages(
            $rawFungsiDiuji,
            $rawFungsiTidakDiuji,
            $currentResult,
            $parserDiagnostics,
            $references
        );

        $assistantPayload = [
            'format_assessment' => self::normalizeFormatAssessment($currentAssessment),
            'fungsi_diuji' => self::compactBlocksForPrompt(is_array($currentResult['fungsi_diuji'] ?? null) ? $currentResult['fungsi_diuji'] : []),
            'fungsi_tidak_diuji' => self::compactBlocksForPrompt(is_array($currentResult['fungsi_tidak_diuji'] ?? null) ? $currentResult['fungsi_tidak_diuji'] : []),
        ];

        $messages[] = [
            'role' => 'assistant',
            'content' => (string) json_encode($assistantPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $messages[] = [
            'role' => 'user',
            'content' => $this->promptLoader->buildFeedbackInstructionMessage($feedbackNote),
        ];

        return $this->runAndNormalize($messages, $usedFewShotCount, $parserDiagnostics, false, $currentResult);
    }

    /**
     * @param array<string, mixed>|null $draftBlocks
     * @param array<string, mixed>|null $parserDiagnostics
     * @param array<int, array<string, mixed>> $references
     * @return array{0: array<int, array{role: string, content: string}>, 1: int}
     */
    private function buildValidationMessages(
        string $rawFungsiDiuji,
        string $rawFungsiTidakDiuji,
        ?array $draftBlocks,
        ?array $parserDiagnostics,
        array $references
    ): array {
        $systemPrompt = $this->promptLoader->buildSystemPromptWithHistory($references);
        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        $selectedRefs = array_slice($references, 0, max(0, $this->activeFewShotLimit));
        foreach ($selectedRefs as $ref) {
            $rawIn = is_array($ref['rawInput'] ?? null) ? $ref['rawInput'] : [];
            $corrected = is_array($ref['correctedOutput'] ?? null) ? $ref['correctedOutput'] : [];
            $refAssessment = is_array($ref['formatAssessment'] ?? null) ? $ref['formatAssessment'] : null;

            if ($refAssessment === null && !empty($ref['feedbackNote'])) {
                $refAssessment = [
                    'classification' => 'non_format_penulisan',
                    'is_non_format' => true,
                    'structure_valid' => true,
                    'writing_rules_valid' => false,
                    'summary' => 'Terdapat penyesuaian kaidah penulisan sesuai catatan feedback.',
                    'non_format_reasons' => [(string) $ref['feedbackNote']],
                    'coded_draft_fixes' => [(string) $ref['feedbackNote']],
                ];
            }

            $messages[] = [
                'role' => 'user',
                'content' => $this->formatUserValidationPrompt(
                    $this->truncateText((string) ($rawIn['fungsi_diuji'] ?? '-')),
                    $this->truncateText((string) ($rawIn['fungsi_tidak_diuji'] ?? '-')),
                    null,
                    null
                ),
            ];
            $messages[] = [
                'role' => 'assistant',
                'content' => (string) json_encode(
                    [
                        'format_assessment' => self::normalizeFormatAssessment($refAssessment),
                        'fungsi_diuji' => self::compactBlocksForPrompt(is_array($corrected['fungsi_diuji'] ?? null) ? $corrected['fungsi_diuji'] : []),
                        'fungsi_tidak_diuji' => self::compactBlocksForPrompt(is_array($corrected['fungsi_tidak_diuji'] ?? null) ? $corrected['fungsi_tidak_diuji'] : []),
                    ],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            ];
        }

        $messages[] = [
            'role' => 'user',
            'content' => $this->formatUserValidationPrompt(
                $rawFungsiDiuji,
                $rawFungsiTidakDiuji,
                $draftBlocks,
                $parserDiagnostics
            ),
        ];

        return [$messages, count($selectedRefs)];
    }

    /**
     * @param array<string, mixed>|null $draftBlocks
     * @param array<string, mixed>|null $parserDiagnostics
     */
    private function formatUserValidationPrompt(
        string $rawDiuji,
        string $rawTidakDiuji,
        ?array $draftBlocks,
        ?array $parserDiagnostics
    ): string {
        $parts = [
            'Periksa sumber asli T.4.1, nilai status format penulisan (sesuai_format vs non_format_penulisan), dan validasi/perbaiki struktur JSON hasil coding Stage 1:',
            '',
            '=== SUMBER ASLI T.4.1 (1.1 FUNGSI-FUNGSI YANG DIUJI) ===',
            trim($rawDiuji) !== '' ? trim($rawDiuji) : '-',
            '',
            '=== SUMBER ASLI T.4.1 (1.2 FUNGSI-FUNGSI YANG TIDAK DIUJI) ===',
            trim($rawTidakDiuji) !== '' ? trim($rawTidakDiuji) : '-',
        ];

        if ($parserDiagnostics !== null && $parserDiagnostics !== []) {
            $diagJson = json_encode($parserDiagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($diagJson !== false) {
                $parts[] = '';
                $parts[] = '=== DIAGNOSTIK PARSER CODING STAGE 1 ===';
                $parts[] = $diagJson;
            }
        }

        if ($draftBlocks !== null) {
            $outline = self::formatDraftOutline($draftBlocks);
            if ($outline !== '') {
                $parts[] = '';
                $parts[] = '=== DRAF AWAL NON-AI (HASIL CODING STAGE 1 — PERIKSA & KOREKSI JIKA ADA KESALAHAN) ===';
                $parts[] = $outline;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Merangkum blok Stage 1 menjadi format baris ringkas `[type] teks` (*italic*, **bold**)
     * agar jauh lebih hemat token dan cepat diproses model lokal dibanding JSON `runs` mentah.
     *
     * @param array<string, mixed> $draftBlocks
     */
    private static function formatDraftOutline(array $draftBlocks): string
    {
        $out = [];
        foreach (['fungsi_diuji' => '1.1', 'fungsi_tidak_diuji' => '1.2'] as $key => $label) {
            $compact = self::compactBlocksForPrompt(is_array($draftBlocks[$key] ?? null) ? $draftBlocks[$key] : []);
            if ($compact === []) {
                continue;
            }
            $out[] = "[Bagian {$label}]";
            foreach ($compact as $item) {
                $out[] = "- [{$item['type']}] {$item['text']}";
            }
        }
        return implode("\n", $out);
    }

    /**
     * Mengubah ContentBlock[] (`runs`) ke bentuk ringkas `{type, text}` (*italic*, **bold**) untuk prompt Ollama.
     *
     * @param array<int, mixed> $blocks
     * @return array<int, array{type: string, text: string}>
     */
    private static function compactBlocksForPrompt(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            if (!is_array($b)) {
                continue;
            }
            $type = (string) ($b['type'] ?? 'paragraph');
            if (isset($b['text']) && is_string($b['text'])) {
                $text = $b['text'];
            } else {
                $runs = is_array($b['runs'] ?? null) ? $b['runs'] : [];
                $text = '';
                foreach ($runs as $r) {
                    if (!is_array($r)) {
                        continue;
                    }
                    $t = (string) ($r['text'] ?? '');
                    if ($t === '') {
                        continue;
                    }
                    $bold = !empty($r['bold']);
                    $italic = !empty($r['italic']);
                    if ($bold && $italic) {
                        $text .= '***' . $t . '***';
                    } elseif ($bold) {
                        $text .= '**' . $t . '**';
                    } elseif ($italic) {
                        $text .= '*' . $t . '*';
                    } else {
                        $text .= $t;
                    }
                }
            }
            if (trim($text) !== '') {
                $out[] = ['type' => $type, 'text' => $text];
            }
        }
        return $out;
    }

    /**
     * Mengonversi respons blok AI (baik `{type, text}` maupun `{type, runs}`) ke `ContentBlock[]` terstruktur.
     *
     * @param array<int, mixed> $rawBlocks
     * @return array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>
     */
    private static function parseAiBlocks(array $rawBlocks): array
    {
        $prepared = [];
        foreach ($rawBlocks as $b) {
            if (!is_array($b)) {
                continue;
            }
            $type = (string) ($b['type'] ?? 'paragraph');
            if (isset($b['runs']) && is_array($b['runs'])) {
                $prepared[] = ['type' => $type, 'runs' => $b['runs']];
            } elseif (isset($b['text']) && is_string($b['text'])) {
                $prepared[] = [
                    'type' => $type,
                    'runs' => [['text' => $b['text'], 'bold' => false, 'italic' => false]],
                ];
            }
        }

        return BlockNormalizer::normalizeBlocks($prepared);
    }

    /**
     * Memastikan tanda baca akhir daftar (; / ; dan / .) dan cetak miring istilah asing PUEBI
     * tetap konsisten pada hasil validasi awal AI.
     *
     * @param array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}> $blocks
     * @return array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>
     */
    private function applyPuebiPolish(array $blocks, bool $isUntestedSection = false): array
    {
        if ($blocks === []) {
            return [];
        }
        $punctuated = $this->puebiFormatter->applyStandardizedPunctuation($blocks, $isUntestedSection);
        foreach ($punctuated as $idx => $block) {
            $plain = implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $block['runs']));
            if (PuebiFormatter::isCategorySubheader($plain)) {
                continue;
            }
            $punctuated[$idx]['runs'] = $this->puebiFormatter->formatRuns($block['runs']);
        }
        return BlockNormalizer::normalizeBlocks($punctuated);
    }

    /**
     * Memulihkan metadata presisi Stage 1 (`prefix`, `isCategory`, `flushLeft`, `indentLevel`)
     * ke blok hasil AI apabila teks dan urutan strukturnya sepadan.
     *
     * @param array<int, array<string, mixed>> $aiBlocks
     * @param array<int, mixed>|null $refBlocks
     * @return array<int, array<string, mixed>>
     */
    private static function reconcileMetadataFromReference(array $aiBlocks, ?array $refBlocks): array
    {
        if ($refBlocks === null || $refBlocks === []) {
            return $aiBlocks;
        }

        $usedRefIndices = [];
        $normalizeKey = static function (array $b): string {
            $plain = implode('', array_map(static fn ($r): string => is_array($r) ? (string) ($r['text'] ?? '') : '', $b['runs'] ?? []));
            $low = mb_strtolower(trim($plain), 'UTF-8');
            $low = preg_replace('/[;.,:\s]+$/u', '', $low) ?? $low;
            $low = preg_replace('/\s+(?:dan|serta)$/iu', '', $low) ?? $low;
            return preg_replace('/\s+/u', ' ', trim($low)) ?? trim($low);
        };

        foreach ($aiBlocks as $i => $aiBlock) {
            $aiKey = $normalizeKey($aiBlock);
            if ($aiKey === '') {
                continue;
            }

            $matchedIdx = null;
            // Prioritas 1: kecocokan tepat teks di sekitar posisi yang berdekatan
            foreach ($refBlocks as $ri => $rb) {
                if (!is_array($rb) || isset($usedRefIndices[$ri])) {
                    continue;
                }
                if ($normalizeKey($rb) === $aiKey) {
                    $matchedIdx = $ri;
                    break;
                }
            }

            // Prioritas 2: kemiripan teks dominan pada indeks sepadan
            if ($matchedIdx === null) {
                $bestScore = 0.0;
                foreach ($refBlocks as $ri => $rb) {
                    if (!is_array($rb) || isset($usedRefIndices[$ri])) {
                        continue;
                    }
                    similar_text($aiKey, $normalizeKey($rb), $pct);
                    if ($pct >= 78.0 && $pct > $bestScore) {
                        $bestScore = $pct;
                        $matchedIdx = $ri;
                    }
                }
            }

            if ($matchedIdx === null) {
                continue;
            }

            $usedRefIndices[$matchedIdx] = true;
            $ref = $refBlocks[$matchedIdx];

            if (($aiBlock['type'] ?? 'paragraph') !== 'paragraph' && empty($aiBlock['prefix']) && !empty($ref['prefix'])) {
                $aiBlocks[$i]['prefix'] = (string) $ref['prefix'];
            }
            if (empty($aiBlock['isCategory']) && !empty($ref['isCategory'])) {
                $aiBlocks[$i]['isCategory'] = true;
            }
            if (empty($aiBlock['flushLeft']) && !empty($ref['flushLeft']) && ($aiBlock['type'] ?? 'paragraph') === 'paragraph') {
                $aiBlocks[$i]['flushLeft'] = true;
            }
            if (!isset($aiBlock['indentLevel']) && isset($ref['indentLevel']) && ($aiBlock['type'] ?? 'paragraph') === 'paragraph') {
                $aiBlocks[$i]['indentLevel'] = (int) $ref['indentLevel'];
            }
        }

        return $aiBlocks;
    }

    private function truncateText(string $text, int $maxChars = 1800): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }
        return mb_substr($text, 0, $maxChars, 'UTF-8') . "\n...[dipotong untuk efisiensi konteks]";
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed>|null $parserDiagnostics
     * @return array{
     *   result: array<string, mixed>,
     *   formatAssessment: array<string, mixed>,
     *   usedFewShotCount: int,
     *   modelUsed: string,
     *   durationMs: int
     * }
     */
    private function runAndNormalize(
        array $messages,
        int $usedFewShotCount,
        ?array $parserDiagnostics = null,
        bool $ensureDefaultUntested = true,
        ?array $referenceResult = null
    ): array {
        $chatRes = $this->ollamaClient->chatStructured($messages);
        $rawContent = $chatRes['content'];

        $parsed = json_decode($rawContent, true);
        if (!is_array($parsed)) {
            if (preg_match('/\{[\s\S]*\}/', $rawContent, $m)) {
                $parsed = json_decode($m[0], true);
            }
        }
        if (!is_array($parsed)) {
            throw new \RuntimeException('Respons AI dari Ollama bukan JSON yang valid.');
        }

        $diuji = self::parseAiBlocks(is_array($parsed['fungsi_diuji'] ?? null) ? $parsed['fungsi_diuji'] : []);
        $tidakDiuji = self::parseAiBlocks(is_array($parsed['fungsi_tidak_diuji'] ?? null) ? $parsed['fungsi_tidak_diuji'] : []);

        $diuji = self::reconcileMetadataFromReference(
            $diuji,
            is_array($referenceResult['fungsi_diuji'] ?? null) ? $referenceResult['fungsi_diuji'] : null
        );
        $tidakDiuji = self::reconcileMetadataFromReference(
            $tidakDiuji,
            is_array($referenceResult['fungsi_tidak_diuji'] ?? null) ? $referenceResult['fungsi_tidak_diuji'] : null
        );

        if ($ensureDefaultUntested) {
            $tidakDiuji = BlockNormalizer::ensureDefaultUntestedBlocks($tidakDiuji);
            $diuji = $this->applyPuebiPolish($diuji, false);
            $tidakDiuji = $this->applyPuebiPolish($tidakDiuji, true);
        }
        $assessment = self::normalizeFormatAssessment(
            is_array($parsed['format_assessment'] ?? null) ? $parsed['format_assessment'] : null,
            $parserDiagnostics
        );

        $fallbackEmpty = [['type' => 'paragraph', 'runs' => [['text' => '-', 'bold' => false, 'italic' => false]]]];

        return [
            'result' => [
                'fungsi_diuji' => $diuji !== [] ? $diuji : $fallbackEmpty,
                'fungsi_tidak_diuji' => $tidakDiuji !== [] ? $tidakDiuji : ($ensureDefaultUntested ? BlockNormalizer::defaultUntestedBlocks() : $fallbackEmpty),
            ],
            'formatAssessment' => $assessment,
            'usedFewShotCount' => $usedFewShotCount,
            'modelUsed' => $chatRes['modelUsed'],
            'durationMs' => $chatRes['durationMs'],
        ];
    }

    /**
     * Menjamin field `format_assessment` konsisten dan siap ditampilkan di UI maupun disimpan ke histori.
     *
     * @param array<string, mixed>|null $raw
     * @param array<string, mixed>|null $parserDiagnostics
     * @return array{
     *   classification: string,
     *   is_non_format: bool,
     *   structure_valid: bool,
     *   writing_rules_valid: bool,
     *   summary: string,
     *   non_format_reasons: string[],
     *   coded_draft_fixes: string[]
     * }
     */
    public static function normalizeFormatAssessment(?array $raw, ?array $parserDiagnostics = null): array
    {
        $rawClass = isset($raw['classification']) ? trim((string) $raw['classification']) : '';
        $classification = $rawClass === 'non_format_penulisan' ? 'non_format_penulisan' : 'sesuai_format';

        if ($raw === null && !empty($parserDiagnostics['usedFallback'])) {
            $classification = 'non_format_penulisan';
        }

        $structureValid = isset($raw['structure_valid'])
            ? (bool) $raw['structure_valid']
            : empty($parserDiagnostics['isNonStandardStructure']);
        $writingRulesValid = isset($raw['writing_rules_valid'])
            ? (bool) $raw['writing_rules_valid']
            : ($classification === 'sesuai_format');

        $reasons = self::cleanStringList($raw['non_format_reasons'] ?? []);
        $fixes = self::cleanStringList($raw['coded_draft_fixes'] ?? []);

        $isNonFormat = $classification === 'non_format_penulisan';
        $summary = isset($raw['summary']) ? trim((string) $raw['summary']) : '';
        if ($summary === '') {
            $summary = $isNonFormat
                ? 'Dokumen/draf terdeteksi masuk kategori non-format penulisan dan telah diperbaiki oleh AI.'
                : 'Struktur dokumen T.4.1 dan kaidah penulisan sudah sesuai format standar.';
        }

        return [
            'classification' => $classification,
            'is_non_format' => $isNonFormat,
            'structure_valid' => $structureValid,
            'writing_rules_valid' => $writingRulesValid,
            'summary' => $summary,
            'non_format_reasons' => $reasons,
            'coded_draft_fixes' => $fixes,
        ];
    }

    /**
     * @param mixed $items
     * @return string[]
     */
    private static function cleanStringList(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            $s = trim((string) $item);
            if ($s !== '' && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }
        return $out;
    }
}
