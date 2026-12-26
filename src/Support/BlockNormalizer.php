<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Normalizer blok konten Rich-Text & Guardrail deterministik untuk aturan Auto-List vs Paragraf.
 */
final class BlockNormalizer
{
    public const LEADING_LIST_MARKER_RE =
        '/^\s*(?:(?:[•▪▫◦○●∙·\*]\s*)?(?:\([a-zA-Z0-9ivxlcdmIVXLCDM]+\)\s*|(?:i{1,3}|iv|vi{1,3}|ix|x|[a-zA-Z])[\.\)]\s+|\d{1,3}(?:\.\d+)*[\.\)](?=\s|[A-Z]))|[•▪▫◦○●∙·]\s*|[\-\*]\s+|o\s+(?=[a-zA-Z0-9(]))/u';

    /** @var array<int, string> */
    private const VALID_LIST_TYPES = ['list_level_1', 'list_level_2', 'list_level_3', 'list_level_4'];

    /**
     * @param array{text?: string, bold?: bool, italic?: bool} $run
     * @return array<int, array{text: string, bold: bool, italic: bool}>
     */
    public static function expandMarkdownInRun(array $run): array
    {
        $src = (string) ($run['text'] ?? '');
        $baseBold = (bool) ($run['bold'] ?? false);
        $baseItalic = (bool) ($run['italic'] ?? false);

        if ($src === '' || !str_contains($src, '*')) {
            return $src !== '' ? [['text' => $src, 'bold' => $baseBold, 'italic' => $baseItalic]] : [];
        }

        $pattern = '/(\*\*\*[^*]+\*\*\*|\*\*[^*]+\*\*|\*[^*\s][^*]*?\*)/u';
        if (!preg_match_all($pattern, $src, $matches, PREG_OFFSET_CAPTURE)) {
            return [['text' => $src, 'bold' => $baseBold, 'italic' => $baseItalic]];
        }

        $result = [];
        $lastOffset = 0;

        foreach ($matches[0] as [$token, $offset]) {
            if ($offset > $lastOffset) {
                $result[] = [
                    'text' => substr($src, $lastOffset, $offset - $lastOffset),
                    'bold' => $baseBold,
                    'italic' => $baseItalic,
                ];
            }

            if (str_starts_with($token, '***') && str_ends_with($token, '***') && strlen($token) > 6) {
                $result[] = ['text' => substr($token, 3, -3), 'bold' => true, 'italic' => true];
            } elseif (str_starts_with($token, '**') && str_ends_with($token, '**') && strlen($token) > 4) {
                $result[] = ['text' => substr($token, 2, -2), 'bold' => true, 'italic' => $baseItalic];
            } elseif (str_starts_with($token, '*') && str_ends_with($token, '*') && strlen($token) > 2) {
                $result[] = ['text' => substr($token, 1, -1), 'bold' => $baseBold, 'italic' => true];
            } else {
                $result[] = ['text' => $token, 'bold' => $baseBold, 'italic' => $baseItalic];
            }

            $lastOffset = $offset + strlen($token);
        }

        if ($lastOffset < strlen($src)) {
            $result[] = [
                'text' => substr($src, $lastOffset),
                'bold' => $baseBold,
                'italic' => $baseItalic,
            ];
        }

        return $result;
    }

    /**
     * @param array<int, array{text?: string, bold?: bool, italic?: bool}> $rawRuns
     * @return array<int, array{text: string, bold: bool, italic: bool}>
     */
    public static function normalizeRuns(array $rawRuns, bool $stripLeadingListMarker = false): array
    {
        $expanded = [];
        foreach ($rawRuns as $r) {
            if (!is_array($r) || !isset($r['text']) || !is_string($r['text'])) {
                continue;
            }
            foreach (self::expandMarkdownInRun($r) as $sub) {
                $expanded[] = $sub;
            }
        }

        // Jaga spasi antar-run apabila gaya bold/italic berubah di perbatasan kata
        $spaced = [];
        foreach ($expanded as $item) {
            $text = preg_replace('/\r?\n+/u', ' ', $item['text']) ?? $item['text'];
            if ($text === '') {
                continue;
            }
            $curr = [
                'text' => $text,
                'bold' => (bool) $item['bold'],
                'italic' => (bool) $item['italic'],
            ];

            if ($spaced !== []) {
                $lastIdx = count($spaced) - 1;
                $prev = $spaced[$lastIdx];
                $styleChanged = $prev['bold'] !== $curr['bold'] || $prev['italic'] !== $curr['italic'];
                if (
                    $styleChanged
                    && preg_match('/[A-Za-z0-9]$/', $prev['text'])
                    && preg_match('/^[A-Za-z0-9]/', $curr['text'])
                ) {
                    $spaced[$lastIdx]['text'] .= ' ';
                }
            }

            $spaced[] = $curr;
        }

        // Gabungkan run berurutan yang memiliki gaya identik
        $merged = [];
        foreach ($spaced as $run) {
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && $merged[$lastIdx]['bold'] === $run['bold'] && $merged[$lastIdx]['italic'] === $run['italic']) {
                $merged[$lastIdx]['text'] .= $run['text'];
            } else {
                $merged[] = $run;
            }
        }

        $extractedPrefix = '';
        if ($merged !== []) {
            $merged[0]['text'] = ltrim($merged[0]['text']);
            if ($stripLeadingListMarker) {
                $fullPlain = implode('', array_map(static fn (array $r): string => $r['text'], $merged));
                if (preg_match(self::LEADING_LIST_MARKER_RE, $fullPlain, $pm)) {
                    $extractedPrefix = trim($pm[0]);
                    $charsToRemove = strlen($pm[0]);
                    foreach ($merged as $mi => $mr) {
                        if ($charsToRemove <= 0) {
                            break;
                        }
                        $len = strlen($mr['text']);
                        if ($len <= $charsToRemove) {
                            $charsToRemove -= $len;
                            $merged[$mi]['text'] = '';
                        } else {
                            $merged[$mi]['text'] = substr($mr['text'], $charsToRemove);
                            $charsToRemove = 0;
                        }
                    }
                    if (isset($merged[0])) {
                        $merged = array_values(array_filter($merged, static fn (array $r): bool => $r['text'] !== ''));
                        if ($merged !== []) {
                            $merged[0]['text'] = ltrim($merged[0]['text']);
                        }
                    }
                }
            }
            if ($merged !== []) {
                $lastIdx = count($merged) - 1;
                $merged[$lastIdx]['text'] = rtrim($merged[$lastIdx]['text']);
            }
        }

        return array_values(array_filter($merged, static fn (array $r): bool => $r['text'] !== ''));
    }

    /**
     * Seperti normalizeRuns(), sekaligus mengembalikan prefix marker yang terdeteksi di awal teks.
     *
     * @param array<int, array{text?: string, bold?: bool, italic?: bool}> $rawRuns
     * @return array{runs: array<int, array{text: string, bold: bool, italic: bool}>, prefix: string}
     */
    public static function normalizeRunsExtractingPrefix(array $rawRuns, bool $stripLeadingListMarker = false): array
    {
        $expanded = [];
        foreach ($rawRuns as $r) {
            if (!is_array($r) || !isset($r['text']) || !is_string($r['text'])) {
                continue;
            }
            foreach (self::expandMarkdownInRun($r) as $sub) {
                $expanded[] = $sub;
            }
        }

        $spaced = [];
        foreach ($expanded as $item) {
            $text = preg_replace('/\r?\n+/u', ' ', $item['text']) ?? $item['text'];
            if ($text === '') {
                continue;
            }
            $curr = [
                'text' => $text,
                'bold' => (bool) $item['bold'],
                'italic' => (bool) $item['italic'],
            ];

            if ($spaced !== []) {
                $lastIdx = count($spaced) - 1;
                $prev = $spaced[$lastIdx];
                $styleChanged = $prev['bold'] !== $curr['bold'] || $prev['italic'] !== $curr['italic'];
                if (
                    $styleChanged
                    && preg_match('/[A-Za-z0-9]$/', $prev['text'])
                    && preg_match('/^[A-Za-z0-9]/', $curr['text'])
                ) {
                    $spaced[$lastIdx]['text'] .= ' ';
                }
            }

            $spaced[] = $curr;
        }

        $merged = [];
        foreach ($spaced as $run) {
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && $merged[$lastIdx]['bold'] === $run['bold'] && $merged[$lastIdx]['italic'] === $run['italic']) {
                $merged[$lastIdx]['text'] .= $run['text'];
            } else {
                $merged[] = $run;
            }
        }

        $extractedPrefix = '';
        if ($merged !== []) {
            $merged[0]['text'] = ltrim($merged[0]['text']);
            if ($stripLeadingListMarker) {
                $fullPlain = implode('', array_map(static fn (array $r): string => $r['text'], $merged));
                if (preg_match(self::LEADING_LIST_MARKER_RE, $fullPlain, $pm)) {
                    $extractedPrefix = trim($pm[0]);
                    $charsToRemove = strlen($pm[0]);
                    foreach ($merged as $mi => $mr) {
                        if ($charsToRemove <= 0) {
                            break;
                        }
                        $len = strlen($mr['text']);
                        if ($len <= $charsToRemove) {
                            $charsToRemove -= $len;
                            $merged[$mi]['text'] = '';
                        } else {
                            $merged[$mi]['text'] = substr($mr['text'], $charsToRemove);
                            $charsToRemove = 0;
                        }
                    }
                    $merged = array_values(array_filter($merged, static fn (array $r): bool => $r['text'] !== ''));
                    if ($merged !== []) {
                        $merged[0]['text'] = ltrim($merged[0]['text']);
                    }
                }
            }
            if ($merged !== []) {
                $lastIdx = count($merged) - 1;
                $merged[$lastIdx]['text'] = rtrim($merged[$lastIdx]['text']);
            }
        }

        return [
            'runs' => array_values(array_filter($merged, static fn (array $r): bool => $r['text'] !== '')),
            'prefix' => $extractedPrefix,
        ];
    }

    /**
     * Guardrail deterministik untuk mencegah kesalahan klasifikasi Auto-List:
     * 1. Simbol kosong seperti "-" / "Tidak ada" / "Tidak terdapat ..." wajib menjadi paragraph.
     * 2. Kalimat pengantar yang diakhiri tanda ":" sebelum item sejajar wajib menjadi paragraph
     *    (kecuali bila item di bawahnya adalah anak sub-list list_level_2 / kategori Input-Proses-Output).
     * 3. Sub-list yatim tanpa induk dipromosikan ke level yang sesuai.
     *
     * @param array<int, array{type?: string, runs?: array<int, array{text?: string, bold?: bool, italic?: bool}>}> $blocks
     * @return array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>
     */
    public static function normalizeBlocks(array $blocks): array
    {
        $normalized = [];
        $blockList = array_values($blocks);
        $total = count($blockList);
        $hasOpenLevel1 = false;
        $hasOpenLevel2 = false;
        $hasOpenLevel3 = false;
        $promoteChildrenDepth = false;

        for ($idx = 0; $idx < $total; $idx++) {
            $b = $blockList[$idx];
            if (!is_array($b) || !isset($b['runs']) || !is_array($b['runs'])) {
                continue;
            }

            $rawType = $b['type'] ?? 'paragraph';
            $validType = in_array($rawType, self::VALID_LIST_TYPES, true)
                ? $rawType
                : 'paragraph';
            $isList = $validType !== 'paragraph';

            $normRes = self::normalizeRunsExtractingPrefix($b['runs'], $isList);
            $runs = $normRes['runs'];
            if ($runs === []) {
                continue;
            }

            $explicitPrefix = isset($b['prefix']) && is_string($b['prefix']) ? trim($b['prefix']) : '';
            $resolvedPrefix = $explicitPrefix !== '' ? $explicitPrefix : $normRes['prefix'];
            $isCategory = !empty($b['isCategory']);
            $flushLeft = !empty($b['flushLeft']);
            $indentLevel = isset($b['indentLevel']) && is_numeric($b['indentLevel']) ? max(0, (int) $b['indentLevel']) : 0;

            $plain = trim(implode('', array_map(static fn (array $r): string => $r['text'], $runs)));

            if ($promoteChildrenDepth) {
                if ($validType === 'list_level_2') {
                    $validType = 'list_level_1';
                } elseif ($validType === 'list_level_3') {
                    $validType = 'list_level_2';
                } elseif ($validType === 'list_level_4') {
                    $validType = 'list_level_3';
                } else {
                    $promoteChildrenDepth = false;
                }
            }

            // Guardrail 1: Tanda "-" atau pernyataan nihil tidak boleh menjadi butir auto-list
            if ($isList && self::isEmptyOrNegativeStatement($plain)) {
                $validType = 'paragraph';
                $resolvedPrefix = '';
                $promoteChildrenDepth = false;
            }

            // Guardrail 2: Kalimat pengantar berakhir ":" diikuti item setara wajib menjadi paragraph,
            // dan kalimat pengantar umum dokumen ("Fungsi... meliputi:", "Cakupan... sebagai berikut:") selalu paragraph
            // (serta anak list_level_2 di bawahnya dinaikkan menjadi list_level_1).
            if ($validType === 'list_level_1' && !$isCategory && str_ends_with($plain, ':') && $idx + 1 < $total) {
                if (self::isScopeIntroSentence($plain)) {
                    $validType = 'paragraph';
                    $resolvedPrefix = '';
                    $promoteChildrenDepth = true;
                } else {
                    $nextRawType = $blockList[$idx + 1]['type'] ?? 'paragraph';
                    $nextRuns = is_array($blockList[$idx + 1]['runs'] ?? null) ? $blockList[$idx + 1]['runs'] : [];
                    $nextPlain = trim(implode('', array_map(
                        static fn ($r): string => is_array($r) ? (string) ($r['text'] ?? '') : '',
                        $nextRuns
                    )));
                    $nextIsChild = in_array($nextRawType, ['list_level_2', 'list_level_3', 'list_level_4'], true)
                        || self::isCategoryHeader($nextPlain);
                    if (!$nextIsChild) {
                        $validType = 'paragraph';
                        $resolvedPrefix = '';
                    }
                }
            }

            // Guardrail 3: Sub-list yatim dipromosikan ke level terdekat yang memiliki induk
            if ($validType === 'list_level_4') {
                if (!$hasOpenLevel3) {
                    $validType = $hasOpenLevel2 ? 'list_level_3' : ($hasOpenLevel1 ? 'list_level_2' : 'list_level_1');
                }
            }
            if ($validType === 'list_level_3') {
                if (!$hasOpenLevel2) {
                    $validType = $hasOpenLevel1 ? 'list_level_2' : 'list_level_1';
                }
            }
            if ($validType === 'list_level_2' && !$hasOpenLevel1) {
                $validType = 'list_level_1';
            }

            if ($validType === 'paragraph') {
                if (self::isCategoryHeader($plain) && $hasOpenLevel1 && !$flushLeft) {
                    $hasOpenLevel2 = false;
                    $hasOpenLevel3 = false;
                } else {
                    $hasOpenLevel1 = false;
                    $hasOpenLevel2 = false;
                    $hasOpenLevel3 = false;
                }
                if (self::isCategoryHeader($plain)) {
                    $isCategory = true;
                }
            } elseif ($validType === 'list_level_1') {
                $hasOpenLevel1 = true;
                $hasOpenLevel2 = false;
                $hasOpenLevel3 = false;
            } elseif ($validType === 'list_level_2') {
                $hasOpenLevel2 = true;
                $hasOpenLevel3 = false;
            } elseif ($validType === 'list_level_3') {
                $hasOpenLevel3 = true;
            }

            $entry = [
                'type' => $validType,
                'runs' => $runs,
            ];
            if ($validType !== 'paragraph' && $resolvedPrefix !== '') {
                $entry['prefix'] = $resolvedPrefix;
            }
            if ($isCategory) {
                $entry['isCategory'] = true;
            }
            if ($flushLeft) {
                $entry['flushLeft'] = true;
            }
            if ($validType === 'paragraph' && $indentLevel > 0) {
                $entry['indentLevel'] = $indentLevel;
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    private static function isCategoryHeader(string $plain): bool
    {
        return (bool) preg_match('/^(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur)\s*:?$/iu', trim($plain));
    }

    private static function isScopeIntroSentence(string $plain): bool
    {
        return (bool) preg_match(
            '/^(?:adapun\s+)?(?:fungsi(?:\s*-\s*fungsi)?|fitur(?:\s*-\s*fitur)?|cakupan|ruang\s+lingkup|pengujian|berikut)\b.*(?:meliputi|sebagai\s+berikut|terdiri\s+dari|adalah(?:\s+sebagai\s+berikut)?)\s*:$/iu',
            trim($plain)
        );
    }

    private static function isEmptyOrNegativeStatement(string $plain): bool
    {
        $lower = mb_strtolower(trim($plain), 'UTF-8');
        if ($lower === '-' || $lower === '–' || $lower === '—' || $lower === 'n/a') {
            return true;
        }
        return (bool) preg_match(
            '/^(?:tidak\s+(?:ada|terdapat)|nihil)\b.*$/iu',
            $lower
        );
    }

    /**
     * Mengembalikan 2 poin penutup standar T.4.2 untuk bagian 1.2 (Fungsi tidak diuji).
     *
     * @return array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>
     */
    public static function defaultUntestedBlocks(): array
    {
        return [
            [
                'type' => 'list_level_1',
                'prefix' => '-',
                'runs' => [
                    ['text' => 'Fungsi ', 'bold' => false, 'italic' => false],
                    ['text' => 'existing', 'bold' => false, 'italic' => true],
                    ['text' => ' yang tidak terdampak tidak diuji; dan', 'bold' => false, 'italic' => false],
                ],
            ],
            [
                'type' => 'list_level_1',
                'prefix' => '-',
                'runs' => [
                    ['text' => 'Validitas data akan diuji pada ', 'bold' => false, 'italic' => false],
                    ['text' => 'User Acceptance Test', 'bold' => false, 'italic' => true],
                    ['text' => ' (UAT).', 'bold' => false, 'italic' => false],
                ],
            ],
        ];
    }

    /**
     * Memastikan 2 poin penutup standar T.4.2 selalu ada di bagian 1.2 (Fungsi tidak diuji),
     * menggantikan placeholder kosong/nihil ("-", "Tidak ada", "Nihil") atau menyambung di akhir daftar.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    public static function ensureDefaultUntestedBlocks(array $blocks): array
    {
        $normalized = self::normalizeBlocks($blocks);
        $custom = [];

        foreach ($normalized as $b) {
            $plain = trim(implode('', array_map(static fn (array $r): string => $r['text'], $b['runs'])));
            if (self::isEmptyOrNegativeStatement($plain) || self::isDefaultUntestedBlockText($plain)) {
                continue;
            }
            if (!isset($b['prefix']) && $b['type'] !== 'paragraph') {
                $b['prefix'] = $b['type'] === 'list_level_1' ? '-' : '▪';
            }
            $custom[] = $b;
        }

        if ($custom !== []) {
            $lastIdx = count($custom) - 1;
            if ($custom[$lastIdx]['type'] !== 'paragraph' && $custom[$lastIdx]['runs'] !== []) {
                $lastRunIdx = count($custom[$lastIdx]['runs']) - 1;
                $lastText = $custom[$lastIdx]['runs'][$lastRunIdx]['text'];
                $trimmedLast = rtrim($lastText);
                if (str_ends_with($trimmedLast, '.')) {
                    $custom[$lastIdx]['runs'][$lastRunIdx]['text'] = substr($trimmedLast, 0, -1) . ';';
                }
            }
        }

        return array_merge($custom, self::defaultUntestedBlocks());
    }

    private static function isDefaultUntestedBlockText(string $plain): bool
    {
        $lower = mb_strtolower(trim($plain), 'UTF-8');
        return str_contains($lower, 'fungsi existing yang tidak terdampak')
            || str_contains($lower, 'validitas data akan diuji pada user acceptance test')
            || preg_match('/^user\s+acceptance\s+test\s*\(?\s*uat\s*\)?\.?$/iu', $lower) === 1;
    }

    /**
     * @param array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}> $blocks
     */
    public static function toPlainSummary(array $blocks): string
    {
        $alphaIdx = 0;
        $subIdx = 0;
        $lines = [];

        foreach ($blocks as $b) {
            $text = implode('', array_map(static fn (array $r): string => $r['text'], $b['runs']));
            $prefix = isset($b['prefix']) && is_string($b['prefix']) ? trim($b['prefix']) : '';
            if ($b['type'] === 'paragraph') {
                if (!self::isCategoryHeader($text)) {
                    $alphaIdx = 0;
                }
                $subIdx = 0;
                $lines[] = $text;
            } elseif ($b['type'] === 'list_level_1') {
                $marker = $prefix !== '' ? $prefix : chr(97 + ($alphaIdx % 26)) . '.';
                $alphaIdx++;
                $subIdx = 0;
                $lines[] = "{$marker} {$text}";
            } elseif ($b['type'] === 'list_level_2') {
                $subIdx++;
                $marker = $prefix !== '' ? $prefix : "{$subIdx})";
                $lines[] = "   {$marker} {$text}";
            } elseif ($b['type'] === 'list_level_3') {
                $marker = $prefix !== '' ? $prefix : '•';
                $lines[] = "      {$marker} {$text}";
            } else {
                $marker = $prefix !== '' ? $prefix : 'a.';
                $lines[] = "         {$marker} {$text}";
            }
        }

        return implode("\n", $lines);
    }
}
