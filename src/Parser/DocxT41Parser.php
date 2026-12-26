<?php
declare(strict_types=1);

namespace App\Parser;

use App\Support\DocxPackage;
use App\Support\SitLabels;
use App\Support\XmlHelpers;
use DOMElement;

/**
 * Ekstraktor tabel `<w:tbl>/<w:tc>` dokumen T.4.1 berformat .docx di sisi server PHP.
 */
final class DocxT41Parser
{
    /** @var array<string, string> */
    private array $numMap = [];

    /** @var array<string, array<string, array{fmt: string, lvlText: string, start: int}>> */
    private array $abstractNumMap = [];

    /** @var array<string, array<string, int>> */
    private array $numStartOverrides = [];

    /** @var array<string, int> */
    private array $listCounters = [];

    /**
     * @return array{
     *   fileName: string,
     *   fileType: string,
     *   rawFungsiDiuji: string,
     *   rawFungsiTidakDiuji: string,
     *   warnings: string[],
     *   diagnostics: array<string, mixed>,
     *   meta: array{extractionMethod: string, details: string}
     * }
     */
    public function parse(string $filePath, string $originalName): array
    {
        $warnings = [];
        $pkg = DocxPackage::openFromFile($filePath);
        $xmlText = $pkg->get('word/document.xml');

        if ($xmlText === null) {
            throw new \RuntimeException('File .docx tidak valid: word/document.xml tidak ditemukan.');
        }

        $this->loadNumberingDefinitions($pkg->get('word/numbering.xml'));

        $xmlDoc = XmlHelpers::loadXml($xmlText, 'Gagal mem-parsing XML dari dokumen T.4.1 (.docx).');
        $body = XmlHelpers::findFirstDescendant($xmlDoc->documentElement, 'body');
        if (!$body) {
            throw new \RuntimeException('Elemen <w:body> tidak ditemukan pada dokumen T.4.1.');
        }

        $allTables = XmlHelpers::collectBodyTablesWithHeadingFlag(
            $body,
            static fn (string $text): bool => SitLabels::isT41ScopeHeading($text)
        );

        $orderedTables = array_merge(
            array_values(array_filter($allTables, static fn (array $t): bool => $t['afterHeading'])),
            array_values(array_filter($allTables, static fn (array $t): bool => !$t['afterHeading']))
        );

        $testedChunks = [];
        $untestedChunks = [];
        $matchedTableIndex = -1;

        foreach ($orderedTables as $tIdx => $entry) {
            $rows = XmlHelpers::getDirectChildren($entry['tbl'], 'tr');
            $activeTarget = null;
            $localTested = [];
            $localUntested = [];

            foreach ($rows as $tr) {
                $cells = XmlHelpers::getDirectChildren($tr, 'tc');
                $split = $this->splitRowColumns($cells);
                $leftLabel = $split['leftLabel'];
                $rightContent = $split['rightContent'];

                if (SitLabels::isUntestedFunctionsLabel($leftLabel)) {
                    $activeTarget = 'untested';
                    if ($rightContent !== '') {
                        $localUntested[] = $rightContent;
                    }
                } elseif (SitLabels::isTestedFunctionsLabel($leftLabel)) {
                    $activeTarget = 'tested';
                    if ($rightContent !== '') {
                        $localTested[] = $rightContent;
                    }
                } elseif ($activeTarget !== null && $split['isContinuation']) {
                    if ($rightContent !== '') {
                        if ($activeTarget === 'tested') {
                            $localTested[] = $rightContent;
                        } else {
                            $localUntested[] = $rightContent;
                        }
                    }
                } elseif ($leftLabel !== '') {
                    $activeTarget = null;
                }
            }

            if ($localTested !== [] || $localUntested !== []) {
                array_push($testedChunks, ...$localTested);
                array_push($untestedChunks, ...$localUntested);
                $matchedTableIndex = $tIdx + 1;
                if ($testedChunks !== [] && $untestedChunks !== []) {
                    break;
                }
            }
        }

        $usedFallback = false;
        if ($testedChunks === [] && $untestedChunks === []) {
            $usedFallback = true;
            $warnings[] = 'Tabel <w:tbl> Cakupan Pengujian tidak ditemukan; menggunakan fallback paragraf.';
            [$testedChunks, $untestedChunks] = $this->extractFallbackParagraphs($body);
        }

        $rawFungsiDiuji = trim(implode("\n", $testedChunks));
        $rawFungsiTidakDiuji = trim(implode("\n", $untestedChunks));

        if ($rawFungsiDiuji === '') {
            $warnings[] = 'Bagian "Fungsi-fungsi yang diuji" tidak ditemukan atau kosong pada T.4.1.';
        }
        if ($rawFungsiTidakDiuji === '') {
            $warnings[] = 'Bagian "Fungsi-fungsi yang tidak diuji" tidak ditemukan atau kosong pada T.4.1.';
        }

        $foundTestedAnchor = $testedChunks !== [];
        $foundUntestedAnchor = $untestedChunks !== [];

        return [
            'fileName' => $originalName,
            'fileType' => 'docx',
            'rawFungsiDiuji' => $rawFungsiDiuji,
            'rawFungsiTidakDiuji' => $rawFungsiTidakDiuji,
            'warnings' => $warnings,
            'diagnostics' => [
                'sourceType' => 'docx',
                'extractionMode' => $usedFallback ? 'fallback_paragraphs' : 'table',
                'usedFallback' => $usedFallback,
                'foundTestedAnchor' => $foundTestedAnchor,
                'foundUntestedAnchor' => $foundUntestedAnchor,
                'isNonStandardStructure' => $usedFallback || !$foundTestedAnchor || !$foundUntestedAnchor,
                'tableCount' => count($allTables),
                'warningsCount' => count($warnings),
            ],
            'meta' => [
                'extractionMethod' => 'PHP DOCX XML Table Parser (DOMDocument <w:tbl>/<w:tc>)',
                'details' => $matchedTableIndex > 0
                    ? "Memisahkan kolom kiri & kanan pada tabel #{$matchedTableIndex} dari total " . count($allTables) . ' tabel.'
                    : 'Ekstraksi fallback paragraf dokumen.',
            ],
        ];
    }

    /**
     * @param DOMElement[] $cells
     * @return array{leftLabel: string, rightContent: string, isContinuation: bool}
     */
    private function splitRowColumns(array $cells): array
    {
        $count = count($cells);
        if ($count === 0) {
            return ['leftLabel' => '', 'rightContent' => '', 'isContinuation' => false];
        }
        if ($count === 1) {
            return [
                'leftLabel' => $this->extractCellContent($cells[0], false),
                'rightContent' => '',
                'isContinuation' => false,
            ];
        }

        $firstLabel = $this->extractCellContent($cells[0], false);
        $firstCont = $this->isVerticallyMergedContinuation($cells[0]);

        if ($count === 2) {
            return [
                'leftLabel' => $firstLabel,
                'rightContent' => $this->extractCellContent($cells[1], true),
                'isContinuation' => $firstCont || $firstLabel === '',
            ];
        }

        $secondLabel = $this->extractCellContent($cells[1], false);
        $combinedFirstTwo = trim($firstLabel . ' ' . $secondLabel);

        if (
            !SitLabels::isTestedFunctionsLabel($firstLabel)
            && !SitLabels::isUntestedFunctionsLabel($firstLabel)
            && (
                SitLabels::isTestedFunctionsLabel($secondLabel)
                || SitLabels::isUntestedFunctionsLabel($secondLabel)
                || SitLabels::isTestedFunctionsLabel($combinedFirstTwo)
                || SitLabels::isUntestedFunctionsLabel($combinedFirstTwo)
                || (bool) preg_match('/^\d+(?:\.\d+)*\.?$/', $firstLabel)
            )
        ) {
            $rightParts = [];
            foreach (array_slice($cells, 2) as $c) {
                $txt = $this->extractCellContent($c, true);
                if ($txt !== '') {
                    $rightParts[] = $txt;
                }
            }
            $secondCont = $this->isVerticallyMergedContinuation($cells[1]);
            return [
                'leftLabel' => $combinedFirstTwo,
                'rightContent' => implode("\n", $rightParts),
                'isContinuation' => ($firstCont || $firstLabel === '') && ($secondCont || $secondLabel === ''),
            ];
        }

        $rightParts = [];
        foreach (array_slice($cells, 1) as $c) {
            $txt = $this->extractCellContent($c, true);
            if ($txt !== '') {
                $rightParts[] = $txt;
            }
        }

        return [
            'leftLabel' => $firstLabel,
            'rightContent' => implode("\n", $rightParts),
            'isContinuation' => $firstCont || $firstLabel === '',
        ];
    }

    private function isVerticallyMergedContinuation(DOMElement $tcEl): bool
    {
        $tcPr = XmlHelpers::getDirectChildren($tcEl, 'tcPr')[0] ?? null;
        if (!$tcPr) {
            return false;
        }
        $vMerge = XmlHelpers::getDirectChildren($tcPr, 'vMerge')[0] ?? null;
        if (!$vMerge) {
            return false;
        }
        return XmlHelpers::getWAttr($vMerge, 'val') !== 'restart';
    }

    private function extractCellContent(DOMElement $tcEl, bool $preserveRichHints): string
    {
        $lines = [];
        foreach ($tcEl->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 'p') {
                $text = $preserveRichHints
                    ? $this->extractRichParagraph($child)
                    : SitLabels::normalize($child->textContent ?? '');
                if ($text !== '') {
                    $lines[] = $text;
                }
            } elseif ($child->localName === 'tbl') {
                foreach (XmlHelpers::getDirectChildren($child, 'tr') as $tr) {
                    $rowParts = [];
                    foreach (XmlHelpers::getDirectChildren($tr, 'tc') as $c) {
                        $txt = $this->extractCellContent($c, $preserveRichHints);
                        if ($txt !== '') {
                            $rowParts[] = $txt;
                        }
                    }
                    if ($rowParts !== []) {
                        $lines[] = implode(' : ', $rowParts);
                    }
                }
            } elseif ($child->localName === 'sdt') {
                $sdtContent = XmlHelpers::getDirectChildren($child, 'sdtContent')[0] ?? null;
                if ($sdtContent) {
                    $nested = $this->extractCellContent($sdtContent, $preserveRichHints);
                    if ($nested !== '') {
                        $lines[] = $nested;
                    }
                }
            }
        }

        return trim(implode("\n", $lines));
    }

    private function extractRichParagraph(DOMElement $pEl): string
    {
        $pPr = XmlHelpers::getDirectChildren($pEl, 'pPr')[0] ?? null;
        $numPr = $pPr ? (XmlHelpers::getDirectChildren($pPr, 'numPr')[0] ?? null) : null;
        $ilvlEl = $numPr ? (XmlHelpers::getDirectChildren($numPr, 'ilvl')[0] ?? null) : null;
        $numIdEl = $numPr ? (XmlHelpers::getDirectChildren($numPr, 'numId')[0] ?? null) : null;

        $numId = XmlHelpers::getWAttr($numIdEl, 'val');
        $ilvlRaw = XmlHelpers::getWAttr($ilvlEl, 'val');
        $ilvl = $ilvlRaw !== null ? (int) $ilvlRaw : 0;

        $rawRuns = [];
        $collectRuns = static function (DOMElement $container) use (&$collectRuns, &$rawRuns): void {
            foreach ($container->childNodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                if ($node->localName === 'r') {
                    $rPr = XmlHelpers::getDirectChildren($node, 'rPr')[0] ?? null;
                    $bold = XmlHelpers::isRunFlagEnabled($rPr, 'b');
                    $italic = XmlHelpers::isRunFlagEnabled($rPr, 'i');

                    $runText = '';
                    foreach ($node->childNodes as $rChild) {
                        if (!$rChild instanceof DOMElement) {
                            continue;
                        }
                        if ($rChild->localName === 't') {
                            $runText .= $rChild->textContent ?? '';
                        } elseif ($rChild->localName === 'tab') {
                            $runText .= ' ';
                        } elseif ($rChild->localName === 'br' || $rChild->localName === 'cr') {
                            $runText .= "\n";
                        }
                    }

                    if ($runText !== '') {
                        $normalizedText = preg_replace(
                            '/[\x{0095}\x{F0B7}\x{F0A7}\x{F076}\x{F0D8}\x{25CF}\x{25CB}\x{25A0}\x{25AA}\x{25E6}\x{2023}\x{2219}]/u',
                            '•',
                            $runText
                        ) ?? $runText;
                        $rawRuns[] = [
                            'text' => $normalizedText,
                            'bold' => $bold,
                            'italic' => $italic,
                        ];
                    }
                } elseif (in_array($node->localName, ['hyperlink', 'smartTag', 'sdtContent'], true)) {
                    $collectRuns($node);
                } elseif ($node->localName === 'sdt') {
                    $sdtContent = XmlHelpers::getDirectChildren($node, 'sdtContent')[0] ?? null;
                    if ($sdtContent) {
                        $collectRuns($sdtContent);
                    }
                }
            }
        };

        $collectRuns($pEl);

        // Jika satu paragraf penuh (4+ kata) tidak sengaja di-italic seluruhnya di tabel T.4.1,
        // lepas italic massal tersebut agar PuebiFormatter hanya memiringkan istilah asing.
        $plainParagraph = trim(implode('', array_map(static fn (array $r): string => $r['text'], $rawRuns)));
        $wordCount = preg_match_all('/\p{L}+/u', $plainParagraph);
        $hasAnyNonSpace = false;
        $allItalic = true;
        foreach ($rawRuns as $r) {
            if (trim($r['text']) !== '') {
                $hasAnyNonSpace = true;
                if (!$r['italic']) {
                    $allItalic = false;
                    break;
                }
            }
        }
        if ($hasAnyNonSpace && $allItalic && $wordCount >= 4) {
            foreach ($rawRuns as $idx => $r) {
                $rawRuns[$idx]['italic'] = false;
            }
        }

        $lineParts = '';
        foreach ($rawRuns as $r) {
            $runText = $r['text'];
            $trimmed = trim($runText);
            if ($trimmed !== '' && ($r['bold'] || $r['italic'])) {
                preg_match('/^\s*/', $runText, $leadM);
                preg_match('/\s*$/', $runText, $trailM);
                $lead = $leadM[0] ?? '';
                $trail = $trailM[0] ?? '';
                $marker = ($r['bold'] && $r['italic']) ? '***' : ($r['bold'] ? '**' : '*');
                $lineParts .= "{$lead}{$marker}{$trimmed}{$marker}{$trail}";
            } else {
                $lineParts .= $runText;
            }
        }

        $cleaned = trim(preg_replace('/[ \t]+/', ' ', $lineParts) ?? $lineParts);
        if ($cleaned === '') {
            return '';
        }

        $plainForPrefix = SitLabels::normalize($plainParagraph);
        $resolvedPrefix = $this->resolveListPrefix($numId, $ilvlRaw ?? '0', $plainForPrefix);
        if ($resolvedPrefix !== '') {
            $cleaned = $resolvedPrefix . $cleaned;
        }

        if ($numId !== null && $numId !== '0') {
            $indent = str_repeat('  ', min(4, max(0, $ilvl)));
            $alreadyMarked = (bool) preg_match('/^(?:[a-zA-Z][\.\)]|\d+(?:\.\d+)*[\.\)]|\([a-zA-Z0-9]+\)|[-•▪◦·])/u', $cleaned);
            return $alreadyMarked ? ($indent . $cleaned) : ($indent . '- ' . $cleaned);
        }

        $indEl = $pPr ? (XmlHelpers::getDirectChildren($pPr, 'ind')[0] ?? null) : null;
        $leftTwips = (int) (XmlHelpers::getWAttr($indEl, 'left') ?? '0');
        if ($leftTwips >= 2160) {
            return '      ' . $cleaned;
        }
        if ($leftTwips >= 1440) {
            return '    ' . $cleaned;
        }
        if ($leftTwips >= 540) {
            return '  ' . $cleaned;
        }
        if ($plainForPrefix !== '' && (bool) preg_match('/^(?:[a-zA-Z][\.\)]\s+|\([a-zA-Z0-9]+\)\s+)/u', $plainForPrefix)) {
            return '  ' . $cleaned;
        }

        return $cleaned;
    }

    private function loadNumberingDefinitions(?string $numXmlStr): void
    {
        $this->numMap = [];
        $this->abstractNumMap = [];
        $this->numStartOverrides = [];
        $this->listCounters = [];

        if ($numXmlStr === null || trim($numXmlStr) === '') {
            return;
        }

        try {
            $numDoc = XmlHelpers::loadXml($numXmlStr, 'Invalid numbering.xml');
        } catch (\Throwable) {
            return;
        }

        $root = $numDoc->documentElement;
        if (!$root) {
            return;
        }

        foreach (XmlHelpers::getDirectChildren($root, 'abstractNum') as $ab) {
            $abId = XmlHelpers::getWAttr($ab, 'abstractNumId');
            if ($abId === null || $abId === '') {
                continue;
            }
            $levels = [];
            foreach (XmlHelpers::getDirectChildren($ab, 'lvl') as $lvl) {
                $ilvl = XmlHelpers::getWAttr($lvl, 'ilvl') ?? '0';
                $numFmtEl = XmlHelpers::getDirectChildren($lvl, 'numFmt')[0] ?? null;
                $lvlTextEl = XmlHelpers::getDirectChildren($lvl, 'lvlText')[0] ?? null;
                $startEl = XmlHelpers::getDirectChildren($lvl, 'start')[0] ?? null;
                $defaultTpl = '%' . ((int) $ilvl + 1) . '.';
                $levels[$ilvl] = [
                    'fmt' => XmlHelpers::getWAttr($numFmtEl, 'val') ?? 'decimal',
                    'lvlText' => XmlHelpers::getWAttr($lvlTextEl, 'val') ?? $defaultTpl,
                    'start' => max(1, (int) (XmlHelpers::getWAttr($startEl, 'val') ?? '1')),
                ];
            }
            $this->abstractNumMap[$abId] = $levels;
        }

        foreach (XmlHelpers::getDirectChildren($root, 'num') as $n) {
            $numId = XmlHelpers::getWAttr($n, 'numId');
            $abRef = XmlHelpers::getDirectChildren($n, 'abstractNumId')[0] ?? null;
            $abVal = XmlHelpers::getWAttr($abRef, 'val');
            if ($numId !== null && $numId !== '' && $abVal !== null && $abVal !== '') {
                $this->numMap[$numId] = $abVal;
            }
            foreach (XmlHelpers::getDirectChildren($n, 'lvlOverride') as $ov) {
                $ovIlvl = XmlHelpers::getWAttr($ov, 'ilvl');
                $startOv = XmlHelpers::getDirectChildren($ov, 'startOverride')[0] ?? null;
                $ovVal = XmlHelpers::getWAttr($startOv, 'val');
                if ($numId !== null && $ovIlvl !== null && $ovVal !== null && is_numeric($ovVal)) {
                    $this->numStartOverrides[$numId][$ovIlvl] = (int) $ovVal;
                }
            }
        }
    }

    private function resolveListPrefix(?string $numId, string $ilvl, string $plainText): string
    {
        if ($numId === null || $numId === '' || $numId === '0') {
            return '';
        }
        $abId = $this->numMap[$numId] ?? null;
        if ($abId === null) {
            return '';
        }
        $abDef = $this->abstractNumMap[$abId] ?? null;
        $lvlDef = $abDef[$ilvl] ?? null;
        if ($lvlDef === null) {
            return '';
        }

        $counterKey = "{$numId}_{$ilvl}";
        if (!isset($this->listCounters[$counterKey])) {
            $this->listCounters[$counterKey] = $this->numStartOverrides[$numId][$ilvl] ?? $lvlDef['start'];
        } else {
            $this->listCounters[$counterKey]++;
        }

        // Reset sub-level counters ketika induk meningkat
        $ilvlInt = (int) $ilvl;
        for ($sub = $ilvlInt + 1; $sub <= 8; $sub++) {
            unset($this->listCounters["{$numId}_{$sub}"]);
        }

        $alreadyNumbered = (bool) preg_match('/^(?:(\d+(?:\.\d+)*|[a-zA-Z])[\.\)]|[•\-▪◦·])\s+/u', $plainText);
        if ($alreadyNumbered) {
            return '';
        }

        $fmt = $lvlDef['fmt'];
        if ($fmt === 'bullet') {
            $lvlChar = trim($lvlDef['lvlText']);
            if ($lvlChar === '-' || $lvlChar === '▪' || $lvlChar === 'o' || $lvlChar === '·') {
                return $lvlChar . ' ';
            }
            return '• ';
        }

        $currentVal = $this->listCounters[$counterKey];
        $formatted = preg_replace_callback('/%(\d+)/', function (array $m) use ($numId, $ilvl, $currentVal, $abDef, $lvlDef): string {
            $targetLvl = (string) ((int) $m[1] - 1);
            $val = $targetLvl === $ilvl ? $currentVal : ($this->listCounters["{$numId}_{$targetLvl}"] ?? 1);
            $targetFmt = $abDef[$targetLvl]['fmt'] ?? $lvlDef['fmt'];
            return self::formatLevelNumber($val, $targetFmt);
        }, $lvlDef['lvlText']) ?? ($currentVal . '.');

        return $formatted . ' ';
    }

    private static function formatLevelNumber(int $val, string $fmt): string
    {
        return match ($fmt) {
            'lowerLetter' => self::toLetters($val),
            'upperLetter' => strtoupper(self::toLetters($val)),
            'lowerRoman' => self::toRoman($val),
            'upperRoman' => strtoupper(self::toRoman($val)),
            'bullet' => '•',
            default => (string) $val,
        };
    }

    private static function toLetters(int $num): string
    {
        $s = '';
        $n = max(1, $num);
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $s = chr(97 + $rem) . $s;
            $n = intdiv($n - 1, 26);
        }
        return $s;
    }

    private static function toRoman(int $num): string
    {
        $map = [
            [1000, 'm'], [900, 'cm'], [500, 'd'], [400, 'cd'],
            [100, 'c'], [90, 'xc'], [50, 'l'], [40, 'xl'],
            [10, 'x'], [9, 'ix'], [5, 'v'], [4, 'iv'], [1, 'i'],
        ];
        $res = '';
        $n = max(1, $num);
        foreach ($map as [$val, $sym]) {
            while ($n >= $val) {
                $res .= $sym;
                $n -= $val;
            }
        }
        return $res;
    }

    /**
     * @return array{0: string[], 1: string[]}
     */
    private function extractFallbackParagraphs(DOMElement $body): array
    {
        $tested = [];
        $untested = [];
        $allNonEmpty = [];
        $mode = null;

        foreach ($body->childNodes as $node) {
            if (!$node instanceof DOMElement || $node->localName !== 'p') {
                continue;
            }
            $plain = SitLabels::normalize($node->textContent ?? '');
            if ($plain === '') {
                continue;
            }
            if (preg_match('/^T\.?\s*4\.\s*\d+$/iu', $plain) || preg_match('/^\d{1,3}$/', $plain)) {
                continue;
            }
            $rich = $this->extractRichParagraph($node);
            if ($rich !== '') {
                $allNonEmpty[] = $rich;
            }

            if (SitLabels::isUntestedFunctionsLabel($plain)) {
                $mode = 'untested';
                continue;
            }
            if (SitLabels::isTestedFunctionsLabel($plain)) {
                $mode = 'tested';
                continue;
            }
            if ($mode !== null && SitLabels::isEndOfScopeSectionLabel($plain)) {
                break;
            }
            if ($mode === 'tested') {
                $tested[] = $rich;
            } elseif ($mode === 'untested') {
                $untested[] = $rich;
            }
        }

        // Jika dokumen sama sekali tidak memiliki label 1.1 / 1.2 (struktur non-standar),
        // teruskan seluruh paragraf isi agar Stage 1 & AI Gatekeeper tetap dapat menilai & memperbaiki.
        if ($tested === [] && $untested === [] && $allNonEmpty !== []) {
            $tested = $allNonEmpty;
        }

        return [$tested, $untested];
    }
}
