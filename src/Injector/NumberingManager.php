<?php
declare(strict_types=1);

namespace App\Injector;

use App\Support\DocxPackage;
use App\Support\XmlHelpers;
use DOMDocument;
use DOMElement;

/**
 * Pengelola `word/numbering.xml` pada T.4.2.
 * Mengimplementasikan `buildAutoListPlanForScope` dan `classifyPrefixForAutoList` dari `t41-extractor`:
 * - Membangun `<w:abstractNum>` & `<w:num>` Word secara dinamis mengikuti format asli T.4.1
 *   (`1.`, `a.`, `A.`, `i.`, `1)`, `(1)`, `•`, `o`, dll.) hingga 4+ level & restart per kategori SIGAP.
 * - Menjamin Poin 3.2 (Fungsi tidak diuji) selalu memakai native Word Auto-List bullet `-` (level 0) & `▪` (level 1).
 */
final class NumberingManager
{
    /**
     * @param array<int, array<string, mixed>> $testedBlocks
     * @param array<int, array<string, mixed>> $untestedBlocks
     * @return array{
     *   testedNumId: ?string,
     *   untestedNumId: ?string,
     *   itemAssignments: array<int, array{numId: string, ilvl: int}>
     * }
     */
    public static function ensureWithPlan(
        DocxPackage $pkg,
        StyleProfile $testedProfile,
        StyleProfile $untestedProfile,
        array $testedBlocks,
        array $untestedBlocks,
        bool $useAutoList
    ): array {
        $testedHasList = self::hasListBlocks($testedBlocks);
        $untestedHasList = self::hasListBlocks($untestedBlocks);

        self::inheritMissingListPPr($testedProfile, $untestedProfile);
        self::inheritMissingListPPr($untestedProfile, $testedProfile);

        $numDoc = self::loadOrCreateNumberingDoc($pkg);
        $root = $numDoc->documentElement;
        assert($root instanceof DOMElement);

        // Bersihkan entri generated lama (numId 910-999 & abstractNumId 9100-9999) agar injeksi ulang idempoten
        self::purgeGeneratedEntries($root);

        $existingAbs = XmlHelpers::getDirectChildren($root, 'abstractNum');
        $existingNums = XmlHelpers::getDirectChildren($root, 'num');

        // Deteksi apakah template sudah memiliki definisi dash (-) / square (▪) resmi
        $dashAbsId = self::findDashAbstractNumId($existingAbs);
        $fontName = self::resolvePreferredFont($testedProfile, $untestedProfile);

        if ($dashAbsId === null && $untestedHasList) {
            $dashAbsId = '9998';
            $dashAbsEl = self::buildDashAbstractNum($numDoc, $dashAbsId, $fontName);
            $root->insertBefore($dashAbsEl, $existingNums[0] ?? null);
            $existingAbs[] = $dashAbsEl;
        }

        $untestedNumId = null;
        if ($untestedHasList && $dashAbsId !== null) {
            $untestedNumId = '998';
            $root->appendChild(self::createNumElement($numDoc, $untestedNumId, $dashAbsId));
        }

        $itemAssignments = [];
        $testedNumId = null;

        if ($useAutoList && $testedHasList) {
            $plan = self::buildAutoListPlanForScope($testedBlocks);
            foreach ($plan['abstracts'] as $absSpec) {
                $absEl = self::buildDynamicAbstractNum($numDoc, $absSpec, $fontName);
                $root->insertBefore($absEl, XmlHelpers::getDirectChildren($root, 'num')[0] ?? null);
            }
            foreach ($plan['nums'] as $numSpec) {
                $root->appendChild(self::buildDynamicNum($numDoc, $numSpec));
            }
            $itemAssignments = $plan['itemAssignments'];
            if ($plan['nums'] !== []) {
                $testedNumId = $plan['nums'][0]['id'];
            }
        }

        $serialized = $numDoc->saveXML();
        if ($serialized !== false) {
            $pkg->set('word/numbering.xml', $serialized);
        }

        return [
            'testedNumId' => $testedNumId,
            'untestedNumId' => $untestedNumId,
            'itemAssignments' => $itemAssignments,
        ];
    }

    /**
     * Port langsung `classifyPrefixForAutoList()` dari `t41-extractor/popup.js`.
     *
     * @return array{key: string, numFmt: string, lvlTextTpl: string, start: int, isBullet: bool}|null
     */
    public static function classifyPrefixForAutoList(
        string $cleanPrefix,
        int $level,
        string $nextSameLevelPrefix = ''
    ): ?array {
        if ($cleanPrefix === '' || $level < 0) {
            return null;
        }
        // Penomoran multi-segmen (misal Persuratan `1.1.`, `1.2.`) tetap non-Auto-List agar nomor presisi terjaga
        if (preg_match('/^\d+\.\d+/', $cleanPrefix)) {
            return null;
        }

        if (preg_match('/^(\d+)\.$/', $cleanPrefix, $m)) {
            return ['key' => 'dec_dot', 'numFmt' => 'decimal', 'lvlTextTpl' => '%L.', 'start' => max(1, (int) $m[1]), 'isBullet' => false];
        }
        if (preg_match('/^(\d+)\)$/', $cleanPrefix, $m)) {
            return ['key' => 'dec_paren', 'numFmt' => 'decimal', 'lvlTextTpl' => '%L)', 'start' => max(1, (int) $m[1]), 'isBullet' => false];
        }
        if (preg_match('/^\((\d+)\)$/', $cleanPrefix, $m)) {
            return ['key' => 'dec_wrap', 'numFmt' => 'decimal', 'lvlTextTpl' => '(%L)', 'start' => max(1, (int) $m[1]), 'isBullet' => false];
        }
        if (preg_match('/^([A-Z])\.$/', $cleanPrefix, $m)) {
            return ['key' => 'upper_dot', 'numFmt' => 'upperLetter', 'lvlTextTpl' => '%L.', 'start' => ord($m[1]) - 64, 'isBullet' => false];
        }
        if (preg_match('/^([A-Z])\)$/', $cleanPrefix, $m)) {
            return ['key' => 'upper_paren', 'numFmt' => 'upperLetter', 'lvlTextTpl' => '%L)', 'start' => ord($m[1]) - 64, 'isBullet' => false];
        }
        if (preg_match('/^(ii|iii|iv|vi{1,3}|ix|xi{1,3}|[ivxlcdm]{2,})\.$/i', $cleanPrefix, $m)) {
            return ['key' => 'lroman_dot', 'numFmt' => 'lowerRoman', 'lvlTextTpl' => '%L.', 'start' => self::romanToIntSimple($m[1]), 'isBullet' => false];
        }
        if (preg_match('/^([a-z])\.$/', $cleanPrefix, $m)) {
            if ($m[1] === 'i' && preg_match('/^ii[\.\)]$/i', trim($nextSameLevelPrefix))) {
                return ['key' => 'lroman_dot', 'numFmt' => 'lowerRoman', 'lvlTextTpl' => '%L.', 'start' => 1, 'isBullet' => false];
            }
            return ['key' => 'lower_dot', 'numFmt' => 'lowerLetter', 'lvlTextTpl' => '%L.', 'start' => ord($m[1]) - 96, 'isBullet' => false];
        }
        if (preg_match('/^([a-z])\)$/', $cleanPrefix, $m)) {
            return ['key' => 'lower_paren', 'numFmt' => 'lowerLetter', 'lvlTextTpl' => '%L)', 'start' => ord($m[1]) - 96, 'isBullet' => false];
        }
        if (preg_match('/^\(([a-z])\)$/', $cleanPrefix, $m)) {
            return ['key' => 'lower_wrap', 'numFmt' => 'lowerLetter', 'lvlTextTpl' => '(%L)', 'start' => ord($m[1]) - 96, 'isBullet' => false];
        }
        if (preg_match('/^[•▪▫◦○●∙·\-\*o]$/u', $cleanPrefix)) {
            $bulletChar = $cleanPrefix === '*' ? '•' : $cleanPrefix;
            return ['key' => 'bullet_' . $bulletChar, 'numFmt' => 'bullet', 'lvlTextTpl' => $bulletChar, 'start' => 1, 'isBullet' => true];
        }

        return null;
    }

    /**
     * Port langsung `buildAutoListPlanForScope()` dari `t41-extractor/popup.js`.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return array{
     *   itemAssignments: array<int, array{numId: string, ilvl: int}>,
     *   abstracts: array<int, array{id: string, levels: array<int, array<string, mixed>>}>,
     *   nums: array<int, array{id: string, abstractId: string, overrides: array<int, int>}>
     * }
     */
    public static function buildAutoListPlanForScope(array $blocks): array
    {
        $abstracts = [];
        $nums = [];
        $itemAssignments = [];
        $nextAbsId = 9100;
        $nextNumId = 910;

        $activeAbsIndex = null;
        $activeNumIndex = null;
        /** @var array<int, int> $levelCounters */
        $levelCounters = [];

        $metaList = [];
        foreach ($blocks as $i => $b) {
            $type = (string) ($b['type'] ?? 'paragraph');
            $runs = is_array($b['runs'] ?? null) ? $b['runs'] : [];
            $fullText = trim(implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $runs)));
            $rawLvl = match ($type) {
                'list_level_1' => 0,
                'list_level_2' => 1,
                'list_level_3' => 2,
                'list_level_4' => 3,
                default => -1,
            };
            $prefix = isset($b['prefix']) && is_string($b['prefix']) ? trim($b['prefix']) : '';
            if ($rawLvl >= 0 && $prefix === '') {
                $prefix = self::fallbackPrefixForLevel($rawLvl);
            }
            $metaList[$i] = [
                'isSkip' => $fullText === '',
                'cleanPrefix' => $prefix,
                'rawLvl' => $rawLvl,
            ];
        }

        $total = count($blocks);
        for ($i = 0; $i < $total; $i++) {
            $meta = $metaList[$i];
            if ($meta['isSkip']) {
                continue;
            }

            $nextSamePrefix = '';
            for ($j = $i + 1; $j < $total; $j++) {
                if (!$metaList[$j]['isSkip'] && $metaList[$j]['rawLvl'] === $meta['rawLvl']) {
                    $nextSamePrefix = $metaList[$j]['cleanPrefix'];
                    break;
                }
            }

            $fmt = self::classifyPrefixForAutoList($meta['cleanPrefix'], $meta['rawLvl'], $nextSamePrefix);
            if ($fmt === null) {
                if ($meta['cleanPrefix'] === '' || $meta['rawLvl'] < 0) {
                    $activeAbsIndex = null;
                    $activeNumIndex = null;
                    $levelCounters = [];
                }
                continue;
            }

            $ilvl = max(0, min(8, $meta['rawLvl']));
            $needNewList = $activeAbsIndex === null || $activeNumIndex === null;
            $existingLvl = !$needNewList ? ($abstracts[$activeAbsIndex]['levels'][$ilvl] ?? null) : null;
            $formatConflict = $existingLvl !== null && $existingLvl['key'] !== $fmt['key'];

            if ($needNewList) {
                $absId = (string) $nextAbsId++;
                $abstracts[] = [
                    'id' => $absId,
                    'levels' => [$ilvl => $fmt],
                ];
                $activeAbsIndex = count($abstracts) - 1;

                $overrides = !$fmt['isBullet'] ? [$ilvl => $fmt['start']] : [];
                $nums[] = [
                    'id' => (string) $nextNumId++,
                    'abstractId' => $absId,
                    'overrides' => $overrides,
                ];
                $activeNumIndex = count($nums) - 1;
                $levelCounters = [$ilvl => $fmt['start']];
            } elseif ($formatConflict) {
                $clonedLevels = [];
                for ($k = 0; $k < $ilvl; $k++) {
                    if (isset($abstracts[$activeAbsIndex]['levels'][$k])) {
                        $clonedLevels[$k] = $abstracts[$activeAbsIndex]['levels'][$k];
                    }
                }
                $clonedLevels[$ilvl] = $fmt;

                $absId = (string) $nextAbsId++;
                $abstracts[] = [
                    'id' => $absId,
                    'levels' => $clonedLevels,
                ];
                $activeAbsIndex = count($abstracts) - 1;

                $newOverrides = [];
                for ($k = 0; $k < $ilvl; $k++) {
                    if (isset($levelCounters[$k]) && isset($clonedLevels[$k]) && !$clonedLevels[$k]['isBullet']) {
                        $newOverrides[$k] = $levelCounters[$k] + 1;
                    }
                }
                if (!$fmt['isBullet']) {
                    $newOverrides[$ilvl] = $fmt['start'];
                }

                $nums[] = [
                    'id' => (string) $nextNumId++,
                    'abstractId' => $absId,
                    'overrides' => $newOverrides,
                ];
                $activeNumIndex = count($nums) - 1;
                $levelCounters[$ilvl] = $fmt['start'];
                for ($k = $ilvl + 1; $k <= 8; $k++) {
                    unset($levelCounters[$k]);
                }
            } else {
                if ($existingLvl === null) {
                    $abstracts[$activeAbsIndex]['levels'][$ilvl] = $fmt;
                    if (!$fmt['isBullet'] && $fmt['start'] !== 1 && !isset($nums[$activeNumIndex]['overrides'][$ilvl])) {
                        $nums[$activeNumIndex]['overrides'][$ilvl] = $fmt['start'];
                    }
                    $levelCounters[$ilvl] = $fmt['start'];
                } else {
                    $levelCounters[$ilvl] = ($levelCounters[$ilvl] ?? 0) + 1;
                }
                for ($k = $ilvl + 1; $k <= 8; $k++) {
                    unset($levelCounters[$k]);
                }
            }

            $itemAssignments[$i] = [
                'numId' => $nums[$activeNumIndex]['id'],
                'ilvl' => $ilvl,
            ];
        }

        return [
            'itemAssignments' => $itemAssignments,
            'abstracts' => $abstracts,
            'nums' => $nums,
        ];
    }

    public static function fallbackPrefixForLevel(int $ilvl): string
    {
        return match ($ilvl) {
            0 => 'a.',
            1 => '1)',
            2 => '•',
            default => 'a.',
        };
    }

    private static function romanToIntSimple(string $str): int
    {
        $map = ['i' => 1, 'v' => 5, 'x' => 10, 'l' => 50, 'c' => 100, 'd' => 500, 'm' => 1000];
        $total = 0;
        $s = strtolower($str);
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $cur = $map[$s[$i]] ?? 0;
            $nxt = ($i + 1 < $len) ? ($map[$s[$i + 1]] ?? 0) : 0;
            $total += ($cur < $nxt) ? -$cur : $cur;
        }
        return $total > 0 ? $total : 1;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private static function hasListBlocks(array $blocks): bool
    {
        foreach ($blocks as $b) {
            if (($b['type'] ?? 'paragraph') !== 'paragraph') {
                return true;
            }
        }
        return false;
    }

    private static function resolvePreferredFont(StyleProfile $tested, StyleProfile $untested): string
    {
        if ($tested->detectedFontName !== 'Default Theme Font' && $tested->detectedFontName !== '') {
            return $tested->detectedFontName;
        }
        if ($untested->detectedFontName !== 'Default Theme Font' && $untested->detectedFontName !== '') {
            return $untested->detectedFontName;
        }
        return 'Bookman Old Style';
    }

    private static function inheritMissingListPPr(StyleProfile $target, StyleProfile $donor): void
    {
        if ($target->listLevel0PPr === null && $donor->listLevel0PPr !== null) {
            $target->listLevel0PPr = $target->storeTemplateNode($donor->listLevel0PPr);
            $target->baseIlvl = $donor->baseIlvl;
        }
    }

    private static function loadOrCreateNumberingDoc(DocxPackage $pkg): DOMDocument
    {
        $existing = $pkg->get('word/numbering.xml');
        if ($existing !== null) {
            return XmlHelpers::loadXml($existing, 'Gagal mem-parsing word/numbering.xml.');
        }

        self::registerNumberingPartInPackage($pkg);
        $minimal = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:numbering xmlns:w="' . XmlHelpers::W_NS . '"></w:numbering>';
        return XmlHelpers::loadXml($minimal, 'Gagal membuat word/numbering.xml.');
    }

    private static function purgeGeneratedEntries(DOMElement $root): void
    {
        foreach (XmlHelpers::getDirectChildren($root, 'num') as $n) {
            $id = (int) (XmlHelpers::getWAttr($n, 'numId') ?? '0');
            if ($id >= 910 && $id <= 999) {
                $root->removeChild($n);
            }
        }
        foreach (XmlHelpers::getDirectChildren($root, 'abstractNum') as $ab) {
            $id = (int) (XmlHelpers::getWAttr($ab, 'abstractNumId') ?? '0');
            if ($id >= 9100 && $id <= 9999) {
                $root->removeChild($ab);
            }
        }
    }

    /**
     * @param DOMElement[] $abstracts
     */
    private static function findDashAbstractNumId(array $abstracts): ?string
    {
        foreach ($abstracts as $ab) {
            $abId = XmlHelpers::getWAttr($ab, 'abstractNumId');
            $lvl0Fmt = null;
            $lvl0Txt = null;
            $lvl1Fmt = null;
            $lvl1Txt = null;

            foreach (XmlHelpers::getDirectChildren($ab, 'lvl') as $lvl) {
                $ilvl = XmlHelpers::getWAttr($lvl, 'ilvl');
                $fmtEl = XmlHelpers::getDirectChildren($lvl, 'numFmt')[0] ?? null;
                $txtEl = XmlHelpers::getDirectChildren($lvl, 'lvlText')[0] ?? null;
                if ($ilvl === '0') {
                    $lvl0Fmt = XmlHelpers::getWAttr($fmtEl, 'val');
                    $lvl0Txt = XmlHelpers::getWAttr($txtEl, 'val');
                } elseif ($ilvl === '1') {
                    $lvl1Fmt = XmlHelpers::getWAttr($fmtEl, 'val');
                    $lvl1Txt = XmlHelpers::getWAttr($txtEl, 'val');
                }
            }

            if ($lvl0Fmt === 'bullet' && $lvl0Txt === '-' && $lvl1Fmt === 'bullet' && $lvl1Txt === '▪') {
                return $abId;
            }
        }
        return null;
    }

    private static function createNumElement(DOMDocument $numDoc, string $numId, string $abstractNumId): DOMElement
    {
        $numEl = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:num');
        XmlHelpers::setWAttr($numEl, 'numId', $numId);
        $absRef = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:abstractNumId');
        XmlHelpers::setWAttr($absRef, 'val', $abstractNumId);
        $numEl->appendChild($absRef);
        return $numEl;
    }

    /**
     * @param array{id: string, levels: array<int, array<string, mixed>>} $absSpec
     */
    private static function buildDynamicAbstractNum(DOMDocument $numDoc, array $absSpec, string $fontName): DOMElement
    {
        $abstractNum = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:abstractNum');
        XmlHelpers::setWAttr($abstractNum, 'abstractNumId', $absSpec['id']);

        $multiLevel = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:multiLevelType');
        XmlHelpers::setWAttr($multiLevel, 'val', 'hybridMultilevel');
        $abstractNum->appendChild($multiLevel);

        for ($k = 0; $k <= 8; $k++) {
            if (!isset($absSpec['levels'][$k])) {
                continue;
            }
            $spec = $absSpec['levels'][$k];
            $leftPos = (string) (($k + 1) * 360);
            $lvlText = !empty($spec['isBullet'])
                ? (string) $spec['lvlTextTpl']
                : str_replace('%L', '%' . ($k + 1), (string) $spec['lvlTextTpl']);

            $abstractNum->appendChild(self::buildLevelNode(
                $numDoc,
                (string) $k,
                (string) $spec['numFmt'],
                $lvlText,
                $leftPos,
                '360',
                $fontName
            ));
        }

        return $abstractNum;
    }

    /**
     * @param array{id: string, abstractId: string, overrides: array<int, int>} $numSpec
     */
    private static function buildDynamicNum(DOMDocument $numDoc, array $numSpec): DOMElement
    {
        $numEl = self::createNumElement($numDoc, $numSpec['id'], $numSpec['abstractId']);
        foreach ($numSpec['overrides'] as $ilvl => $startVal) {
            $lvlOverride = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:lvlOverride');
            XmlHelpers::setWAttr($lvlOverride, 'ilvl', (string) $ilvl);
            $startOv = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:startOverride');
            XmlHelpers::setWAttr($startOv, 'val', (string) $startVal);
            $lvlOverride->appendChild($startOv);
            $numEl->appendChild($lvlOverride);
        }
        return $numEl;
    }

    private static function buildDashAbstractNum(DOMDocument $numDoc, string $abstractNumId, string $fontName): DOMElement
    {
        $abstractNum = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:abstractNum');
        XmlHelpers::setWAttr($abstractNum, 'abstractNumId', $abstractNumId);

        $multiLevel = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:multiLevelType');
        XmlHelpers::setWAttr($multiLevel, 'val', 'hybridMultilevel');
        $abstractNum->appendChild($multiLevel);

        $abstractNum->appendChild(self::buildLevelNode($numDoc, '0', 'bullet', '-', '360', '360', $fontName));
        $abstractNum->appendChild(self::buildLevelNode($numDoc, '1', 'bullet', '▪', '720', '360', $fontName));

        return $abstractNum;
    }

    private static function buildLevelNode(
        DOMDocument $numDoc,
        string $ilvl,
        string $numFmtVal,
        string $lvlTextVal,
        string $leftTwips,
        string $hangingTwips,
        string $fontName
    ): DOMElement {
        $lvl = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:lvl');
        XmlHelpers::setWAttr($lvl, 'ilvl', $ilvl);

        $start = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:start');
        XmlHelpers::setWAttr($start, 'val', '1');
        $lvl->appendChild($start);

        $numFmt = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:numFmt');
        XmlHelpers::setWAttr($numFmt, 'val', $numFmtVal);
        $lvl->appendChild($numFmt);

        $lvlText = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:lvlText');
        XmlHelpers::setWAttr($lvlText, 'val', $lvlTextVal);
        $lvl->appendChild($lvlText);

        $lvlJc = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:lvlJc');
        XmlHelpers::setWAttr($lvlJc, 'val', 'left');
        $lvl->appendChild($lvlJc);

        $pPr = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:pPr');
        $ind = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:ind');
        XmlHelpers::setWAttr($ind, 'left', $leftTwips);
        XmlHelpers::setWAttr($ind, 'hanging', $hangingTwips);
        $pPr->appendChild($ind);
        $lvl->appendChild($pPr);

        $rPr = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:rPr');
        $rFonts = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:rFonts');
        XmlHelpers::setWAttr($rFonts, 'ascii', $fontName);
        XmlHelpers::setWAttr($rFonts, 'hAnsi', $fontName);
        XmlHelpers::setWAttr($rFonts, 'cs', $fontName);
        $rPr->appendChild($rFonts);
        $sz = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:sz');
        XmlHelpers::setWAttr($sz, 'val', '20');
        $rPr->appendChild($sz);
        $szCs = $numDoc->createElementNS(XmlHelpers::W_NS, 'w:szCs');
        XmlHelpers::setWAttr($szCs, 'val', '20');
        $rPr->appendChild($szCs);
        $lvl->appendChild($rPr);

        return $lvl;
    }

    private static function registerNumberingPartInPackage(DocxPackage $pkg): void
    {
        $ctXml = $pkg->get('[Content_Types].xml');
        if ($ctXml !== null) {
            $ctDoc = XmlHelpers::loadXml($ctXml, 'Gagal membaca [Content_Types].xml.');
            $hasOverride = false;
            foreach (XmlHelpers::getDirectChildren($ctDoc->documentElement, 'Override') as $ov) {
                if ($ov->getAttribute('PartName') === '/word/numbering.xml') {
                    $hasOverride = true;
                    break;
                }
            }
            if (!$hasOverride && $ctDoc->documentElement) {
                $ov = $ctDoc->createElementNS(XmlHelpers::CONTENT_TYPES_NS, 'Override');
                $ov->setAttribute('PartName', '/word/numbering.xml');
                $ov->setAttribute('ContentType', XmlHelpers::NUMBERING_CONTENT_TYPE);
                $ctDoc->documentElement->appendChild($ov);
                $saved = $ctDoc->saveXML();
                if ($saved !== false) {
                    $pkg->set('[Content_Types].xml', $saved);
                }
            }
        }

        $relsXml = $pkg->get('word/_rels/document.xml.rels');
        if ($relsXml !== null) {
            $relsDoc = XmlHelpers::loadXml($relsXml, 'Gagal membaca word/_rels/document.xml.rels.');
            $hasRel = false;
            $maxId = 0;
            foreach (XmlHelpers::getDirectChildren($relsDoc->documentElement, 'Relationship') as $rel) {
                if ($rel->getAttribute('Type') === XmlHelpers::NUMBERING_REL_TYPE) {
                    $hasRel = true;
                    break;
                }
                if (preg_match('/^rId(\d+)$/', $rel->getAttribute('Id'), $m)) {
                    $maxId = max($maxId, (int) $m[1]);
                }
            }
            if (!$hasRel && $relsDoc->documentElement) {
                $rel = $relsDoc->createElementNS(XmlHelpers::REL_PKG_NS, 'Relationship');
                $rel->setAttribute('Id', 'rId' . ($maxId + 1));
                $rel->setAttribute('Type', XmlHelpers::NUMBERING_REL_TYPE);
                $rel->setAttribute('Target', 'numbering.xml');
                $relsDoc->documentElement->appendChild($rel);
                $saved = $relsDoc->saveXML();
                if ($saved !== false) {
                    $pkg->set('word/_rels/document.xml.rels', $saved);
                }
            }
        }
    }
}
