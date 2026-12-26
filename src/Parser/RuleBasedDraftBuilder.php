<?php
declare(strict_types=1);

namespace App\Parser;

use App\Support\BlockNormalizer;

/**
 * Pembangun draf awal Non-AI berbasis aturan (Stage 1) dari teks mentah T.4.1.
 * Menggabungkan logika `t41-extractor` (preservasi prefix asli, 4 level hierarki, sub-poin 3.2 `▪`,
 * skip narasi pengantar bila ada list, kamus PUEBI, & standarisasi tanda baca stack multi-level)
 * dengan diagnostik untuk AI Gatekeeper (Stage 2).
 */
final class RuleBasedDraftBuilder
{
    public function __construct(
        private readonly PuebiFormatter $puebiFormatter = new PuebiFormatter()
    ) {
    }

    /**
     * @return array{
     *   fungsi_diuji: array<int, array<string, mixed>>,
     *   fungsi_tidak_diuji: array<int, array<string, mixed>>
     * }
     */
    public function build(string $rawFungsiDiuji, string $rawFungsiTidakDiuji): array
    {
        return $this->buildWithDiagnostics($rawFungsiDiuji, $rawFungsiTidakDiuji)['draftBlocks'];
    }

    /**
     * Menyusun draf Stage 1 sekaligus mengumpulkan sinyal diagnostik struktur & kaidah penulisan
     * untuk dievaluasi oleh AI Gatekeeper (Stage 2).
     *
     * @param array<string, mixed> $baseDiagnostics
     * @param array<string, mixed>|null $structuredHints
     * @return array{
     *   draftBlocks: array{
     *     fungsi_diuji: array<int, array<string, mixed>>,
     *     fungsi_tidak_diuji: array<int, array<string, mixed>>
     *   },
     *   diagnostics: array<string, mixed>
     * }
     */
    public function buildWithDiagnostics(
        string $rawFungsiDiuji,
        string $rawFungsiTidakDiuji,
        array $baseDiagnostics = [],
        ?array $structuredHints = null
    ): array {
        $diag = [
            'lineContinuationsMerged' => 0,
            'inlineBulletsSplit' => 0,
            'categorySubheaders' => 0,
            'introParagraphsSkippedOrKept' => 0,
            'emptyOrNegativeCount' => 0,
        ];

        $hints31 = is_array($structuredHints['scope31'] ?? null) ? $structuredHints['scope31'] : [];
        $hints32 = is_array($structuredHints['scope32'] ?? null) ? $structuredHints['scope32'] : [];
        $usedFallback = !empty($baseDiagnostics['usedFallback']);

        if ($hints31 !== [] && !$usedFallback) {
            $diuji = $this->buildBlocksFromPdfHints($hints31, false, $diag);
        } else {
            $diuji = $this->parseSectionText($rawFungsiDiuji, $diag, false);
        }

        if ($hints32 !== [] && !$usedFallback) {
            $tidakDiuji = $this->buildBlocksFromPdfHints($hints32, true, $diag);
        } else {
            $tidakDiuji = $this->parseSectionText($rawFungsiTidakDiuji, $diag, true);
        }

        $mergedDiagnostics = array_merge($baseDiagnostics, $diag, [
            'draftDiujiBlockCount' => count($diuji),
            'draftTidakDiujiBlockCount' => count($tidakDiuji),
        ]);

        return [
            'draftBlocks' => [
                'fungsi_diuji' => $diuji,
                'fungsi_tidak_diuji' => $tidakDiuji,
            ],
            'diagnostics' => $mergedDiagnostics,
        ];
    }

    /**
     * Membangun ContentBlock[] langsung dari hint tercluster (`xClusters`) milik `pdfExtractor.js`.
     *
     * @param array<int, mixed> $hints
     * @param array<string, int> $diag
     * @return array<int, array<string, mixed>>
     */
    private function buildBlocksFromPdfHints(array $hints, bool $isUntestedSection, array &$diag): array
    {
        $blocks = [];

        foreach ($hints as $h) {
            if (!is_array($h)) {
                continue;
            }
            $richText = trim((string) ($h['richText'] ?? ($h['text'] ?? '')));
            if ($richText === '') {
                continue;
            }
            $plainCheck = trim(str_replace(['**', '*'], '', $richText));
            $lvl = isset($h['level']) && is_numeric($h['level']) ? (int) $h['level'] : 0;
            $isCat = !empty($h['isCategory']);

            if ($isUntestedSection) {
                $blocks[] = [
                    'type' => $lvl > 0 ? 'list_level_2' : 'list_level_1',
                    'prefix' => $lvl > 0 ? '▪' : '-',
                    'runs' => [['text' => $richText, 'bold' => false, 'italic' => false]],
                ];
                continue;
            }

            if ($lvl < 0) {
                $diag['categorySubheaders']++;
                $blocks[] = [
                    'type' => 'paragraph',
                    'isCategory' => true,
                    'flushLeft' => true,
                    'runs' => [['text' => $richText, 'bold' => false, 'italic' => false]],
                ];
                continue;
            }

            $markerFamily = self::detectMarkerFamily($plainCheck);
            if ($markerFamily === null) {
                if ($isCat || PuebiFormatter::isCategorySubheader($plainCheck)) {
                    $diag['categorySubheaders']++;
                }
                $block = [
                    'type' => 'paragraph',
                    'runs' => [['text' => $richText, 'bold' => false, 'italic' => false]],
                ];
                if ($isCat || PuebiFormatter::isCategorySubheader($plainCheck)) {
                    $block['isCategory'] = true;
                }
                if ($lvl > 0) {
                    $block['indentLevel'] = $lvl;
                }
                $blocks[] = $block;
                continue;
            }

            $listType = match (min(3, max(0, $lvl))) {
                0 => 'list_level_1',
                1 => 'list_level_2',
                2 => 'list_level_3',
                default => 'list_level_4',
            };

            $block = [
                'type' => $listType,
                'runs' => [['text' => $richText, 'bold' => false, 'italic' => false]],
            ];
            if ($isCat || self::isPrefixedCategory($plainCheck)) {
                $diag['categorySubheaders']++;
                $block['isCategory'] = true;
            }
            $blocks[] = $block;
        }

        return $this->finalizeSectionBlocks($blocks, $isUntestedSection, $diag);
    }

    /**
     * @param array<string, int> $diag
     * @return array<int, array<string, mixed>>
     */
    private function parseSectionText(string $rawText, array &$diag, bool $isUntestedSection = false): array
    {
        $normalizedChars = self::normalizeBulletsAndSpaces($rawText);
        $trimmed = trim($normalizedChars);
        if ($trimmed === '' || self::isEmptyLine($trimmed)) {
            $diag['emptyOrNegativeCount']++;
            return $isUntestedSection
                ? BlockNormalizer::defaultUntestedBlocks()
                : [['type' => 'paragraph', 'runs' => [['text' => '-', 'bold' => false, 'italic' => false]]]];
        }

        if ($isUntestedSection) {
            return $this->parseUntestedText($trimmed, $diag);
        }

        $lines = preg_split('/\r?\n/', $trimmed) ?: [];
        $expandedLines = [];
        foreach ($lines as $rawLine) {
            foreach ($this->splitInlineCategoryAndBullets($rawLine, $diag) as $piece) {
                $expandedLines[] = $piece;
            }
        }

        $logicalItems = $this->buildLogicalItems($expandedLines, $diag);
        $blocks = $this->assignHierarchyBlocks($logicalItems, $diag);

        return $this->finalizeSectionBlocks($blocks, false, $diag);
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, int> $diag
     * @return array<int, array<string, mixed>>
     */
    private function finalizeSectionBlocks(array $blocks, bool $isUntestedSection, array &$diag): array
    {
        $normalized = BlockNormalizer::normalizeBlocks($blocks);
        if ($isUntestedSection) {
            $normalized = BlockNormalizer::ensureDefaultUntestedBlocks($normalized);
        }
        if ($normalized === []) {
            $diag['emptyOrNegativeCount']++;
            return $isUntestedSection
                ? BlockNormalizer::defaultUntestedBlocks()
                : [['type' => 'paragraph', 'runs' => [['text' => '-', 'bold' => false, 'italic' => false]]]];
        }

        $punctuated = $this->puebiFormatter->applyStandardizedPunctuation($normalized, $isUntestedSection);
        foreach ($punctuated as $idx => $block) {
            $plain = implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $block['runs']));
            if (PuebiFormatter::isCategorySubheader($plain)) {
                continue;
            }
            $punctuated[$idx]['runs'] = $this->puebiFormatter->formatRuns($block['runs']);
        }

        $finalized = BlockNormalizer::normalizeBlocks($punctuated);
        if ($isUntestedSection) {
            $finalized = BlockNormalizer::ensureDefaultUntestedBlocks($finalized);
        }
        if ($finalized !== []) {
            return $finalized;
        }

        return $isUntestedSection
            ? BlockNormalizer::defaultUntestedBlocks()
            : [['type' => 'paragraph', 'runs' => [['text' => '-', 'bold' => false, 'italic' => false]]]];
    }

    /**
     * @param array<string, int> $diag
     * @return array<int, array<string, mixed>>
     */
    private function parseUntestedText(string $trimmed, array &$diag): array
    {
        $clean = preg_replace('/\bT\.?\s*4\.\s*\d+\b/iu', '', $trimmed) ?? $trimmed;
        $clean = preg_replace(
            '/^(?:\d+(?:\.\d+)?\.?\s*)?(?:Fungsi\s*-\s*)?fungsi(?:\s+yang)?(?:\s+tidak)?\s+di\s*uji\s*[:\-–—\s]*/iu',
            '',
            trim($clean)
        ) ?? $clean;
        $clean = preg_replace(
            '/(?:^|\r?\n)\s*(?:\d+(?:\.\d+)?\.?\s*)?(?:Fungsi\s*-\s*)?fungsi\s+yang\s+(?:tidak\s+)?di\s*uji\s*(?=\r?\n|$)/imu',
            '',
            trim($clean)
        ) ?? $clean;
        $clean = trim($clean);

        if ($clean === '' || preg_match('/^[\-\–\—\s.;:]+$/u', $clean) || self::isEmptyLine($clean)) {
            $diag['emptyOrNegativeCount']++;
            return BlockNormalizer::defaultUntestedBlocks();
        }

        $hasNumberedParents = (bool) preg_match('/(?:^|\r?\n|\s+)(?:\d+[\.\)]|[a-zA-Z][\.\)])\s+/u', $clean);
        $marked = preg_replace_callback(
            '/(?:^|\r?\n)(\s*)(?:([•▪▫◦·\*])|([-])(?=\s+)|(o)(?=\s+[a-zA-Z0-9(]))\s*|(?:\s+([•▪▫◦\*])\s+)|(?:\r?\n|\s+)(?![0-9]+\.[0-9]+)(\(?\d+[\.\)]|\(?[a-zA-Z][\.\)])\s+/u',
            static function (array $m): string {
                if (!empty($m[2]) || !empty($m[3]) || !empty($m[4]) || !empty($m[5])) {
                    $leadingSpaces = isset($m[1]) ? strlen($m[1]) : 0;
                    $glyph = $m[2] ?: ($m[5] ?: '');
                    if ($glyph === '▪' || $leadingSpaces >= 2) {
                        return '<<<BRK>>><<<SUB_FORCE>>>';
                    }
                    return '<<<BRK>>><<<SUB>>>';
                }
                if (!empty($m[6])) {
                    return '<<<BRK>>><<<NUM>>>';
                }
                return ' ';
            },
            $clean
        ) ?? $clean;

        $parts = array_values(array_filter(explode('<<<BRK>>>', $marked), static fn (string $s): bool => trim($s) !== ''));
        $blocks = [];

        foreach ($parts as $sp) {
            $forceSub = str_starts_with($sp, '<<<SUB_FORCE>>>');
            $isBulletChunk = $forceSub || str_starts_with($sp, '<<<SUB>>>');
            $itemText = preg_replace('/^<<<(?:SUB_FORCE|SUB|NUM)>>>/', '', $sp) ?? $sp;
            $itemText = preg_replace('/\s*\r?\n\s*/u', ' ', trim($itemText)) ?? trim($itemText);
            $itemText = preg_replace(
                '/^(?:[•▪▫◦·\-\*]\s*|o\s+(?=[a-zA-Z0-9(])|\(?\d+[\.\)]\s*|\(?[a-zA-Z][\.\)]\s*)+/u',
                '',
                trim($itemText)
            ) ?? trim($itemText);
            $itemText = preg_replace(
                '/^(?:\d+(?:\.\d+)?\.?\s*)?(?:(?:Fungsi\s*-\s*)?fungsi(?:\s+yang)?(?:\s+tidak)?|(?:yang\s+)?tidak)?\s*di\s*uji\s*[:\-–—\s]*/iu',
                '',
                trim($itemText)
            ) ?? trim($itemText);
            $itemText = preg_replace('/[;\.]\s*$/u', '', trim($itemText)) ?? trim($itemText);

            $plainCheck = trim(str_replace(['**', '*'], '', $itemText));
            if (
                $plainCheck === ''
                || preg_match('/^[\-\–\—\s.;:]+$/u', $plainCheck)
                || preg_match('/^\d{1,3}$/', $plainCheck)
                || self::isEmptyLine($plainCheck)
            ) {
                continue;
            }

            $isSubBullet = $forceSub || ($hasNumberedParents && $isBulletChunk);
            $blocks[] = [
                'type' => $isSubBullet ? 'list_level_2' : 'list_level_1',
                'prefix' => $isSubBullet ? '▪' : '-',
                'runs' => [['text' => $itemText, 'bold' => false, 'italic' => false]],
            ];
        }

        return $this->finalizeSectionBlocks($blocks, true, $diag);
    }

    private static function normalizeBulletsAndSpaces(string $text): string
    {
        $res = preg_replace(
            '/[\x{0095}\x{F0B7}\x{F0A7}\x{F076}\x{F0D8}\x{25CF}\x{25CB}\x{25A0}\x{25AA}\x{25E6}\x{2023}\x{2219}]/u',
            '•',
            $text
        ) ?? $text;
        $res = str_replace("\xC2\xA0", ' ', $res);
        $res = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $res) ?? $res;
        return $res;
    }

    /**
     * Memecah baris bertipe "Input: • Item 1 • Item 2" menjadi beberapa baris terstruktur.
     *
     * @param array<string, int> $diag
     * @return string[]
     */
    private function splitInlineCategoryAndBullets(string $line, array &$diag): array
    {
        $trimmed = ltrim($line);
        $indent = substr($line, 0, strlen($line) - strlen($trimmed));
        $results = [];

        if (preg_match('/^((?:\*{1,3})?(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur)(?:\*{1,3})?\s*:)\s+(.*)$/iu', $trimmed, $m)) {
            $results[] = $indent . trim($m[1]);
            $trimmed = trim($m[2]);
            $indent = $indent === '' ? '  ' : $indent;
        }

        $bulletCount = preg_match_all('/[•▪◦·]/u', $trimmed);
        if ($bulletCount >= 2) {
            $parts = preg_split('/\s*(?=[•▪◦·])/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY);
            if ($parts !== false && count($parts) > 1) {
                $diag['inlineBulletsSplit'] += count($parts) - 1;
                $bulletIndent = $indent !== '' ? $indent : '  ';
                foreach ($parts as $p) {
                    $cleanP = preg_replace('/^([•▪◦·])\s*/u', '$1 ', trim($p)) ?? trim($p);
                    if ($cleanP !== '') {
                        $results[] = $bulletIndent . $cleanP;
                    }
                }
                return $results;
            }
        }

        if ($trimmed !== '') {
            $results[] = $indent . $trimmed;
        }
        return $results;
    }

    /**
     * Pass A: Mengelompokkan baris mentah menjadi item logis, membuang kalimat pengantar pembuka
     * apabila tersedia daftar fungsi terstruktur, dan menggabungkan sambungan kalimat terpotong.
     *
     * @param string[] $expandedLines
     * @param array<string, int> $diag
     * @return array<int, array{kind: string, indent: int, family: ?string, content: string, plain: string, isPrefixedCategory: bool}>
     */
    private function buildLogicalItems(array $expandedLines, array &$diag): array
    {
        // Cek apakah dokumen memiliki minimal satu starter list atau sub-judul kategori
        $firstRealIdx = -1;
        foreach ($expandedLines as $idx => $rawLine) {
            $plainCheck = trim(str_replace(['**', '*'], '', ltrim($rawLine)));
            if ($plainCheck === '') {
                continue;
            }
            if (
                self::detectMarkerFamily($plainCheck) !== null
                || PuebiFormatter::isCategorySubheader($plainCheck)
                || self::isPrefixedCategory($plainCheck)
                || self::isGenericColonCategory($plainCheck)
            ) {
                $firstRealIdx = $idx;
                break;
            }
        }

        $items = [];
        $hasStartedRealContent = ($firstRealIdx === -1);

        foreach ($expandedLines as $idx => $rawLine) {
            $lineNoTrail = rtrim($rawLine);
            if (trim($lineNoTrail) === '') {
                continue;
            }

            preg_match('/^(\s*)/', $lineNoTrail, $indentM);
            $indentLen = strlen($indentM[1] ?? '');
            $content = ltrim($lineNoTrail);
            $plainCheck = trim(str_replace(['**', '*'], '', $content));

            if (preg_match('/^T\.?\s*4\.\s*\d+$/iu', $plainCheck) || preg_match('/^\d{1,3}$/', $plainCheck)) {
                continue;
            }

            if (!$hasStartedRealContent) {
                if ($idx < $firstRealIdx) {
                    $diag['introParagraphsSkippedOrKept']++;
                    continue;
                }
                $hasStartedRealContent = true;
            }

            if (self::isEmptyLine($plainCheck)) {
                $items[] = [
                    'kind' => 'empty',
                    'indent' => $indentLen,
                    'family' => null,
                    'content' => $content,
                    'plain' => $plainCheck,
                    'isPrefixedCategory' => false,
                ];
                continue;
            }

            if (PuebiFormatter::isCategorySubheader($plainCheck) || self::isGenericColonCategory($plainCheck)) {
                $items[] = [
                    'kind' => 'category',
                    'indent' => $indentLen,
                    'family' => null,
                    'content' => $content,
                    'plain' => $plainCheck,
                    'isPrefixedCategory' => false,
                ];
                continue;
            }

            $markerFamily = self::detectMarkerFamily($plainCheck);
            if ($markerFamily !== null) {
                $items[] = [
                    'kind' => 'list',
                    'indent' => $indentLen,
                    'family' => $markerFamily,
                    'content' => $content,
                    'plain' => $plainCheck,
                    'isPrefixedCategory' => self::isPrefixedCategory($plainCheck),
                ];
                continue;
            }

            if ($items !== []) {
                $lastIdx = count($items) - 1;
                $prev = $items[$lastIdx];
                if ($prev['kind'] !== 'category' && $prev['kind'] !== 'empty') {
                    $prevPlain = $prev['plain'];
                    $prevIncomplete = $prevPlain !== '' && !preg_match('/[\.\:\;\?\!]$/', $prevPlain);
                    $isWrappedContinuation = $prevIncomplete && !str_ends_with($plainCheck, ':');
                    $isIndentedListExtraSentence =
                        $prev['kind'] === 'list'
                        && $indentLen > $prev['indent']
                        && !str_ends_with($plainCheck, ':');

                    if ($isWrappedContinuation || $isIndentedListExtraSentence) {
                        $diag['lineContinuationsMerged']++;
                        $joiner = preg_match('/[A-Za-z0-9]-$/', $prevPlain) ? '' : ' ';
                        $items[$lastIdx]['content'] .= $joiner . $content;
                        $items[$lastIdx]['plain'] = trim(str_replace(['**', '*'], '', $items[$lastIdx]['content']));
                        continue;
                    }
                }
            }

            $items[] = [
                'kind' => 'paragraph',
                'indent' => $indentLen,
                'family' => null,
                'content' => $content,
                'plain' => $plainCheck,
                'isPrefixedCategory' => false,
            ];
        }

        return $items;
    }

    /**
     * Pass B: Menetapkan level hierarki (`paragraph`, `list_level_1`..`list_level_4`)
     * dengan stack indentasi & keluarga marker (`t41-extractor`).
     *
     * @param array<int, array{kind: string, indent: int, family: ?string, content: string, plain: string, isPrefixedCategory: bool}> $logicalItems
     * @param array<string, int> $diag
     * @return array<int, array<string, mixed>>
     */
    private function assignHierarchyBlocks(array $logicalItems, array &$diag): array
    {
        $blocks = [];
        /** @var array<int, array{indent: int, family: string, afterCategory: bool, isCatItem: bool}> $stack */
        $stack = [];
        $inRootCategoryMode = false;

        $hasExplicitIndentation = false;
        foreach ($logicalItems as $li) {
            if ($li['kind'] === 'list' && $li['indent'] > 0) {
                $hasExplicitIndentation = true;
                break;
            }
        }

        foreach ($logicalItems as $item) {
            $kind = $item['kind'];
            $content = $item['content'];
            $plain = $item['plain'];
            $indent = $item['indent'];

            if ($kind === 'empty') {
                $diag['emptyOrNegativeCount']++;
                $stack = [];
                $inRootCategoryMode = false;
                $blocks[] = [
                    'type' => 'paragraph',
                    'runs' => [['text' => $content, 'bold' => false, 'italic' => false]],
                ];
                continue;
            }

            if ($kind === 'category') {
                $diag['categorySubheaders']++;
                $cleanCat = str_ends_with($plain, ':') ? $plain : ($plain . ':');
                $flushLeft = false;

                if ($stack === []) {
                    $inRootCategoryMode = true;
                    $flushLeft = true;
                } elseif ($inRootCategoryMode) {
                    $stack = [];
                    $flushLeft = true;
                } else {
                    $stack[0]['afterCategory'] = true;
                    while (count($stack) > 1) {
                        array_pop($stack);
                    }
                }

                $entry = [
                    'type' => 'paragraph',
                    'isCategory' => true,
                    'runs' => [['text' => $cleanCat, 'bold' => true, 'italic' => false]],
                ];
                if ($flushLeft) {
                    $entry['flushLeft'] = true;
                }
                $blocks[] = $entry;
                continue;
            }

            if ($kind === 'paragraph') {
                if (str_ends_with($plain, ':')) {
                    $diag['introParagraphsSkippedOrKept']++;
                }
                if ($stack !== [] && $indent > $stack[0]['indent']) {
                    // Paragraf penjelasan berindentasi di bawah induk (contoh: APOLO ETL "Pengelolaan Metadata.")
                    $indentLvl = max(1, count($stack));
                    $blocks[] = [
                        'type' => 'paragraph',
                        'indentLevel' => $indentLvl,
                        'runs' => [['text' => $content, 'bold' => false, 'italic' => false]],
                    ];
                } else {
                    $stack = [];
                    $inRootCategoryMode = false;
                    $blocks[] = [
                        'type' => 'paragraph',
                        'runs' => [['text' => $content, 'bold' => false, 'italic' => false]],
                    ];
                }
                continue;
            }

            $family = (string) $item['family'];
            $isCatItem = $item['isPrefixedCategory'];

            while ($stack !== []) {
                $top = $stack[count($stack) - 1];

                if ($indent < $top['indent']) {
                    array_pop($stack);
                    continue;
                }

                if ($indent === $top['indent']) {
                    if ($isCatItem && $top['isCatItem']) {
                        // A. Fungsi Input -> B. Fungsi Proses -> C. Fungsi Output
                        array_pop($stack);
                        continue;
                    }
                    if ($top['afterCategory'] && !$isCatItem) {
                        // SIPBU: `1. Pengelolaan` -> `Input:` -> `• Item` bersarang
                        break;
                    }
                    if ($family === $top['family']) {
                        array_pop($stack);
                        continue;
                    }
                    if ($family === 'decimal_sub' && in_array($top['family'], ['decimal_dot', 'decimal_sub'], true)) {
                        // Persuratan: `1.` -> `1.1.` -> `1.2.` pada indent sama tetap sejajar
                        array_pop($stack);
                        continue;
                    }
                    if ($top['family'] === 'decimal_sub' && $family === 'bullet') {
                        // Persuratan: `1.1.` -> `·` pada indent sama tetap sejajar
                        array_pop($stack);
                        continue;
                    }
                    if (!$hasExplicitIndentation && count($stack) === 1 && self::isSubordinateFamily($top['family'], $family, $top['isCatItem'])) {
                        // Teks datar tanpa spasi indent (misal `1.` lalu `a.` atau `A. Fungsi Input` lalu `1.`)
                        break;
                    }
                    array_pop($stack);
                    continue;
                }

                // $indent > $top['indent'] => anak bersarang di bawah $top
                break;
            }

            if ($stack !== []) {
                $topIdx = count($stack) - 1;
                $stack[$topIdx]['afterCategory'] = false;
            }

            $depth = count($stack); // 0 => list_level_1, 1 => list_level_2, ..., 3 => list_level_4
            if ($depth >= 4) {
                array_pop($stack);
                $depth = 3;
            }

            $stack[] = [
                'indent' => $indent,
                'family' => $family,
                'afterCategory' => false,
                'isCatItem' => $isCatItem,
            ];

            $resolvedType = match ($depth) {
                0 => 'list_level_1',
                1 => 'list_level_2',
                2 => 'list_level_3',
                default => 'list_level_4',
            };

            $entry = [
                'type' => $resolvedType,
                'runs' => [['text' => $content, 'bold' => false, 'italic' => false]],
            ];
            if ($isCatItem) {
                $entry['isCategory'] = true;
            }
            $blocks[] = $entry;
        }

        return $blocks;
    }

    private static function isSubordinateFamily(string $parentFamily, string $childFamily, bool $parentIsCat): bool
    {
        if ($parentIsCat) {
            return in_array($childFamily, ['decimal_dot', 'lower_alpha_dot', 'lower_alpha_paren', 'bullet', 'paren_wrapped'], true);
        }
        if ($parentFamily === 'upper_alpha') {
            return in_array($childFamily, ['decimal_dot', 'lower_alpha_dot', 'bullet'], true);
        }
        if ($parentFamily === 'decimal_dot') {
            return in_array($childFamily, ['lower_alpha_dot', 'lower_alpha_paren', 'lower_roman_dot', 'lower_roman_paren', 'paren_wrapped', 'decimal_paren', 'bullet'], true);
        }
        return false;
    }

    private static function isGenericColonCategory(string $plain): bool
    {
        $nonCat = '/^(?:yaitu|yakni|antara\s+lain|sebagai\s+berikut|meliputi|terdiri\s+dari|berupa|adalah|seperti|misalnya|contoh|contohnya|berikut):?$/iu';
        return str_ends_with($plain, ':')
            && count(preg_split('/\s+/', $plain) ?: []) <= 2
            && !preg_match('/^(?:\d+(?:\.\d+)*|[a-zA-Z])[\.\)]/u', $plain)
            && !preg_match($nonCat, $plain);
    }

    private static function isPrefixedCategory(string $plain): bool
    {
        return (bool) preg_match('/^[A-Z]\.\s+\S+/u', $plain)
            || (bool) preg_match('/^\d+\.\s+(?:Fungsi\s+)(?:Input|Proses|Output|General|Fitur):?$/iu', $plain);
    }

    private static function isEmptyLine(string $plainCheck): bool
    {
        $lower = mb_strtolower(trim($plainCheck), 'UTF-8');
        return $lower === '-'
            || $lower === '–'
            || $lower === '—'
            || $lower === '−'
            || $lower === 'n/a'
            || $lower === 'nihil'
            || $lower === 'none'
            || $lower === 'kosong'
            || str_starts_with($lower, 'tidak ada')
            || str_starts_with($lower, 'tidak terdapat');
    }

    private static function detectMarkerFamily(string $plainCheck): ?string
    {
        if (preg_match('/^\d{1,3}\.\d+(?:\.\d+)*[\.\)]?(?=\s|[A-Z])/u', $plainCheck)) {
            return 'decimal_sub';
        }
        if (preg_match('/^\d{1,3}\)(?=\s|[A-Z])/u', $plainCheck)) {
            return 'decimal_paren';
        }
        if (preg_match('/^\d{1,3}\.(?=\s|[A-Z])/u', $plainCheck)) {
            return 'decimal_dot';
        }
        if (preg_match('/^(?:ii|iii|iv|vi{1,3}|ix|xi{1,3})\.(?=\s)/iu', $plainCheck)) {
            return 'lower_roman_dot';
        }
        if (preg_match('/^(?:ii|iii|iv|vi{1,3}|ix|xi{1,3})\)(?=\s)/iu', $plainCheck)) {
            return 'lower_roman_paren';
        }
        if (preg_match('/^[A-Z]\.(?=\s)/u', $plainCheck)) {
            return 'upper_alpha';
        }
        if (preg_match('/^[A-Z]\)(?=\s)/u', $plainCheck)) {
            return 'upper_alpha_paren';
        }
        if (preg_match('/^[a-z]\)(?=\s)/u', $plainCheck)) {
            return 'lower_alpha_paren';
        }
        if (preg_match('/^[a-z]\.(?=\s)/u', $plainCheck)) {
            return 'lower_alpha_dot';
        }
        if (preg_match('/^\([a-zA-Z0-9]+\)(?=\s)/u', $plainCheck)) {
            return 'paren_wrapped';
        }
        if (preg_match('/^(?:[-•▪◦–—●∙*]\s+|·(?=\s|\S)|o\s+(?=[a-zA-Z0-9(]))/u', $plainCheck)) {
            return 'bullet';
        }
        return null;
    }
}
