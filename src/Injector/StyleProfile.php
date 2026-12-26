<?php
declare(strict_types=1);

namespace App\Injector;

use App\Support\XmlHelpers;
use DOMDocument;
use DOMElement;

/**
 * Pewarisan profil gaya OOXML (<w:pPr>, <w:rPr>, <w:numPr>) dari paragraf placeholder T.4.2
 * dan pembangun elemen <w:p> baru yang menyatu 100% dengan dokumen asli.
 *
 * Node template disimpan di DOMDocument terpisah agar pointer libxml2 tetap aman
 * setelah paragraf placeholder dihapus dari dokumen target.
 */
final class StyleProfile
{
    private DOMDocument $templateDoc;
    private DOMElement $templateRoot;

    public ?DOMElement $plainPPr = null;
    public ?DOMElement $listLevel0PPr = null;
    public ?DOMElement $listLevel1PPr = null;
    public ?DOMElement $baseRPr = null;
    public ?string $numId = null;
    public int $baseIlvl = 0;
    public string $detectedFontName = 'Default Theme Font';
    public string $detectedFontSizeHalfPt = '';

    private const RPR_INSERT_BEFORE_TAGS = [
        'caps' => true, 'smallCaps' => true, 'strike' => true, 'dstrike' => true,
        'outline' => true, 'shadow' => true, 'emboss' => true, 'imprint' => true,
        'noProof' => true, 'snapToGrid' => true, 'vanish' => true, 'webHidden' => true,
        'color' => true, 'spacing' => true, 'w' => true, 'kern' => true, 'position' => true,
        'sz' => true, 'szCs' => true, 'highlight' => true, 'u' => true, 'effect' => true,
        'bdr' => true, 'shd' => true, 'fitText' => true, 'vertAlign' => true, 'rtl' => true,
        'cs' => true, 'em' => true, 'lang' => true, 'eastAsianLayout' => true,
        'specVanish' => true, 'oMath' => true,
    ];

    private const PPR_BEFORE_NUMPR_TAGS = [
        'pStyle' => true, 'keepNext' => true, 'keepLines' => true,
        'pageBreakBefore' => true, 'framePr' => true, 'widowControl' => true,
    ];

    private const PPR_BEFORE_TABS_TAGS = [
        'pStyle' => true, 'keepNext' => true, 'keepLines' => true, 'pageBreakBefore' => true,
        'framePr' => true, 'widowControl' => true, 'numPr' => true, 'suppressLineNumbers' => true,
        'pBdr' => true, 'shd' => true,
    ];

    private const PPR_BEFORE_SPACING_TAGS = [
        'pStyle' => true, 'keepNext' => true, 'keepLines' => true, 'pageBreakBefore' => true,
        'framePr' => true, 'widowControl' => true, 'numPr' => true, 'suppressLineNumbers' => true,
        'pBdr' => true, 'shd' => true, 'tabs' => true, 'suppressAutoHyphens' => true,
        'kinsoku' => true, 'wordWrap' => true, 'overflowPunct' => true, 'topLinePunct' => true,
        'autoSpaceDE' => true, 'autoSpaceDN' => true, 'bidi' => true, 'adjustRightInd' => true,
        'snapToGrid' => true,
    ];

    private const PPR_BEFORE_IND_TAGS = [
        'pStyle' => true, 'keepNext' => true, 'keepLines' => true, 'pageBreakBefore' => true,
        'framePr' => true, 'widowControl' => true, 'numPr' => true, 'suppressLineNumbers' => true,
        'pBdr' => true, 'shd' => true, 'tabs' => true, 'suppressAutoHyphens' => true,
        'kinsoku' => true, 'wordWrap' => true, 'overflowPunct' => true, 'topLinePunct' => true,
        'autoSpaceDE' => true, 'autoSpaceDN' => true, 'bidi' => true, 'adjustRightInd' => true,
        'snapToGrid' => true, 'spacing' => true,
    ];

    private const PPR_BEFORE_JC_TAGS = [
        'pStyle' => true, 'keepNext' => true, 'keepLines' => true, 'pageBreakBefore' => true,
        'framePr' => true, 'widowControl' => true, 'numPr' => true, 'suppressLineNumbers' => true,
        'pBdr' => true, 'shd' => true, 'tabs' => true, 'suppressAutoHyphens' => true,
        'kinsoku' => true, 'wordWrap' => true, 'overflowPunct' => true, 'topLinePunct' => true,
        'autoSpaceDE' => true, 'autoSpaceDN' => true, 'bidi' => true, 'adjustRightInd' => true,
        'snapToGrid' => true, 'spacing' => true, 'ind' => true, 'contextualSpacing' => true,
        'mirrorIndents' => true, 'suppressOverlap' => true,
    ];

    public function __construct()
    {
        $this->templateDoc = new DOMDocument('1.0', 'UTF-8');
        $root = $this->templateDoc->createElement('templates');
        $this->templateDoc->appendChild($root);
        $this->templateRoot = $root;
    }

    public function storeTemplateNode(DOMElement $node): DOMElement
    {
        $imported = $this->templateDoc->importNode($node, true);
        assert($imported instanceof DOMElement);
        $this->templateRoot->appendChild($imported);
        return $imported;
    }

    public static function harvest(DOMDocument $xmlDoc, DOMElement $rightCell, ?DOMElement $leftCellFallback): self
    {
        $profile = new self();
        $paragraphs = XmlHelpers::getDirectChildren($rightCell, 'p');

        foreach ($paragraphs as $p) {
            $pPr = XmlHelpers::getDirectChildren($p, 'pPr')[0] ?? null;
            if (!$pPr) {
                continue;
            }
            $numPr = XmlHelpers::getDirectChildren($pPr, 'numPr')[0] ?? null;
            $numIdEl = $numPr ? (XmlHelpers::getDirectChildren($numPr, 'numId')[0] ?? null) : null;
            $ilvlEl = $numPr ? (XmlHelpers::getDirectChildren($numPr, 'ilvl')[0] ?? null) : null;

            $pNumId = XmlHelpers::getWAttr($numIdEl, 'val');
            $pIlvl = (int) (XmlHelpers::getWAttr($ilvlEl, 'val') ?? '0');

            if ($pNumId !== null && $pNumId !== '0') {
                if ($profile->listLevel0PPr === null) {
                    $profile->listLevel0PPr = $profile->storeTemplateNode($pPr);
                    $profile->numId = $pNumId;
                    $profile->baseIlvl = $pIlvl;
                } elseif ($profile->listLevel1PPr === null && $pIlvl > $profile->baseIlvl) {
                    $profile->listLevel1PPr = $profile->storeTemplateNode($pPr);
                }
            } elseif ($profile->plainPPr === null) {
                $profile->plainPPr = $profile->storeTemplateNode($pPr);
            }
        }

        $profile->baseRPr = self::extractFirstTemplateRPr($profile, $paragraphs);

        if ($profile->baseRPr === null && $leftCellFallback !== null) {
            $leftParagraphs = XmlHelpers::getDirectChildren($leftCellFallback, 'p');
            $profile->baseRPr = self::extractFirstTemplateRPr($profile, $leftParagraphs);

            if ($profile->plainPPr === null && $profile->listLevel0PPr === null && isset($leftParagraphs[0])) {
                $lpPr = XmlHelpers::getDirectChildren($leftParagraphs[0], 'pPr')[0] ?? null;
                if ($lpPr) {
                    $stored = $profile->storeTemplateNode($lpPr);
                    XmlHelpers::removeDirectChildren($stored, ['numPr']);
                    $profile->plainPPr = $stored;
                }
            }
        }

        $rFonts = $profile->baseRPr ? (XmlHelpers::getDirectChildren($profile->baseRPr, 'rFonts')[0] ?? null) : null;
        $profile->detectedFontName =
            XmlHelpers::getWAttr($rFonts, 'ascii')
            ?? XmlHelpers::getWAttr($rFonts, 'hAnsi')
            ?? XmlHelpers::getWAttr($rFonts, 'cs')
            ?? 'Default Theme Font';

        $szEl = $profile->baseRPr ? (XmlHelpers::getDirectChildren($profile->baseRPr, 'sz')[0] ?? null) : null;
        $profile->detectedFontSizeHalfPt = XmlHelpers::getWAttr($szEl, 'val') ?? '';

        return $profile;
    }

    public static function syncMissingFont(self $target, self $source): void
    {
        if ($target->baseRPr === null && $source->baseRPr !== null) {
            $target->baseRPr = $target->storeTemplateNode($source->baseRPr);
            $target->detectedFontName = $source->detectedFontName;
            $target->detectedFontSizeHalfPt = $source->detectedFontSizeHalfPt;
        }
    }

    /**
     * Membangun paragraf polos (header/pengantar tanpa nomor) sesuai gaya standar tabel T.4.2.
     *
     * @param array<string, mixed> $block
     */
    public function buildParagraphElement(DOMDocument $xmlDoc, array $block, ?string $resolvedNumId = null): DOMElement
    {
        $p = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:p');
        $indentLvl = !empty($block['flushLeft']) ? 0 : max(0, (int) ($block['indentLevel'] ?? 0));
        $leftTwips = (string) ($indentLvl * 360);

        $pPr = $this->resolveParagraphProperties($xmlDoc, 'paragraph', null)
            ?? $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:pPr');
        XmlHelpers::removeDirectChildren($pPr, ['numPr', 'tabs', 'ind', 'spacing', 'jc']);

        $this->applyStandardTableLayoutPPr($xmlDoc, $pPr, $leftTwips, null);
        $p->appendChild($pPr);

        $this->appendContentRuns($xmlDoc, $p, $block['runs']);
        return $p;
    }

    /**
     * Membangun paragraf dengan Native Word Auto-List (`w:numPr`) dinamis sesuai `buildAutoListPlanForScope`.
     *
     * @param array<string, mixed> $block
     */
    public function buildAutoListParagraphElement(
        DOMDocument $xmlDoc,
        array $block,
        string $numId,
        int $ilvl
    ): DOMElement {
        $p = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:p');
        $leftTwips = (string) (($ilvl + 1) * 360);

        $pPr = $this->resolveParagraphProperties($xmlDoc, 'paragraph', null)
            ?? $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:pPr');
        XmlHelpers::removeDirectChildren($pPr, ['numPr', 'tabs', 'ind', 'spacing', 'jc']);

        $this->applyNumPr($xmlDoc, $pPr, $numId, $ilvl);
        $this->applyStandardTableLayoutPPr($xmlDoc, $pPr, $leftTwips, '360');
        $p->appendChild($pPr);

        $this->appendContentRuns($xmlDoc, $p, $block['runs']);
        return $p;
    }

    /**
     * Membangun paragraf mode "Tanpa Auto-List" / Presisi (prefix teks + tab + hanging indent) tanpa `<w:numPr>`.
     *
     * @param array<string, mixed> $block
     */
    public function buildPlainListParagraphElement(
        DOMDocument $xmlDoc,
        array $block,
        string $prefix,
        int $levelZeroBased
    ): DOMElement {
        $p = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:p');
        $leftTwips = (string) ((max(0, $levelZeroBased) + 1) * 360);

        $pPr = $this->resolveParagraphProperties($xmlDoc, 'paragraph', null)
            ?? $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:pPr');
        XmlHelpers::removeDirectChildren($pPr, ['numPr', 'tabs', 'ind', 'spacing', 'jc']);

        $tabs = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:tabs');
        $tab = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:tab');
        XmlHelpers::setWAttr($tab, 'val', 'left');
        XmlHelpers::setWAttr($tab, 'pos', $leftTwips);
        $tabs->appendChild($tab);
        $this->insertPPrChild($pPr, $tabs, self::PPR_BEFORE_TABS_TAGS);

        $this->applyStandardTableLayoutPPr($xmlDoc, $pPr, $leftTwips, '360');
        $p->appendChild($pPr);

        $prefixRun = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:r');
        $prefixBold = (bool) ($block['runs'][0]['bold'] ?? false);
        $prefixRPr = $this->buildRunProperties($xmlDoc, $prefixBold, false);
        if ($prefixRPr !== null) {
            $prefixRun->appendChild($prefixRPr);
        }
        $pt = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:t');
        $pt->setAttributeNS(XmlHelpers::XML_NS, 'xml:space', 'preserve');
        $pt->appendChild($xmlDoc->createTextNode($prefix));
        $prefixRun->appendChild($pt);
        $prefixRun->appendChild($xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:tab'));
        $p->appendChild($prefixRun);

        $this->appendContentRuns($xmlDoc, $p, $block['runs']);
        return $p;
    }

    private function applyStandardTableLayoutPPr(
        DOMDocument $xmlDoc,
        DOMElement $pPr,
        string $leftTwips,
        ?string $hangingTwips
    ): void {
        if (XmlHelpers::getDirectChildren($pPr, 'pStyle') === []) {
            $pStyle = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:pStyle');
            XmlHelpers::setWAttr($pStyle, 'val', 'TableParagraph');
            $pPr->insertBefore($pStyle, $pPr->firstChild);
        }

        $spacing = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:spacing');
        XmlHelpers::setWAttr($spacing, 'line', '276');
        XmlHelpers::setWAttr($spacing, 'lineRule', 'auto');
        XmlHelpers::setWAttr($spacing, 'before', '0');
        XmlHelpers::setWAttr($spacing, 'after', '0');
        $this->insertPPrChild($pPr, $spacing, self::PPR_BEFORE_SPACING_TAGS);

        $ind = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:ind');
        XmlHelpers::setWAttr($ind, 'left', $leftTwips);
        if ($hangingTwips !== null && $hangingTwips !== '0') {
            XmlHelpers::setWAttr($ind, 'hanging', $hangingTwips);
        }
        $this->insertPPrChild($pPr, $ind, self::PPR_BEFORE_IND_TAGS);

        $jc = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:jc');
        XmlHelpers::setWAttr($jc, 'val', 'both');
        $this->insertPPrChild($pPr, $jc, self::PPR_BEFORE_JC_TAGS);

        if (XmlHelpers::getDirectChildren($pPr, 'rPr') === []) {
            $markRPr = $this->buildRunProperties($xmlDoc, false, false);
            if ($markRPr !== null) {
                $pPr->appendChild($markRPr);
            }
        }
    }

    /**
     * @param array<int, array{text: string, bold: bool, italic: bool}> $rawRuns
     */
    private function appendContentRuns(DOMDocument $xmlDoc, DOMElement $p, array $rawRuns): void
    {
        $runs = $rawRuns !== [] ? $rawRuns : [['text' => '', 'bold' => false, 'italic' => false]];
        foreach ($runs as $runData) {
            if ($runData['text'] === '' && count($runs) > 1) {
                continue;
            }
            $r = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:r');
            $rPr = $this->buildRunProperties($xmlDoc, (bool) $runData['bold'], (bool) $runData['italic']);
            if ($rPr !== null) {
                $r->appendChild($rPr);
            }
            $t = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:t');
            $t->setAttributeNS(XmlHelpers::XML_NS, 'xml:space', 'preserve');
            $t->appendChild($xmlDoc->createTextNode($runData['text']));
            $r->appendChild($t);
            $p->appendChild($r);
        }
    }

    /**
     * @param array<string, true> $beforeTags
     */
    private function insertPPrChild(DOMElement $pPr, DOMElement $newChild, array $beforeTags): void
    {
        $insertBefore = null;
        foreach ($pPr->childNodes as $child) {
            if ($child instanceof DOMElement && !isset($beforeTags[$child->localName])) {
                $insertBefore = $child;
                break;
            }
        }
        $pPr->insertBefore($newChild, $insertBefore);
    }

    private function resolveParagraphProperties(DOMDocument $xmlDoc, string $type, ?string $resolvedNumId): ?DOMElement
    {
        if ($type === 'paragraph') {
            $pPr = null;
            if ($this->plainPPr !== null) {
                $imported = $xmlDoc->importNode($this->plainPPr, true);
                if ($imported instanceof DOMElement) {
                    XmlHelpers::removeDirectChildren($imported, ['numPr']);
                    $pPr = $imported;
                }
            } elseif ($this->listLevel0PPr !== null) {
                $imported = $xmlDoc->importNode($this->listLevel0PPr, true);
                if ($imported instanceof DOMElement) {
                    XmlHelpers::removeDirectChildren($imported, ['numPr', 'ind']);
                    $pStyle = XmlHelpers::getDirectChildren($imported, 'pStyle')[0] ?? null;
                    if ($pStyle && stripos(XmlHelpers::getWAttr($pStyle, 'val') ?? '', 'list') !== false) {
                        XmlHelpers::removeDirectChildren($imported, ['pStyle']);
                    }
                    $pPr = $imported;
                }
            }
            return ($pPr !== null && $pPr->childNodes->length > 0) ? $pPr : null;
        }

        if ($type === 'list_level_1') {
            $pPr = $this->clonePreferredListPPr($xmlDoc, $this->listLevel0PPr);
            if ($resolvedNumId !== null) {
                $this->applyNumPr($xmlDoc, $pPr, $resolvedNumId, $this->baseIlvl);
            }
            return $pPr;
        }

        if ($type === 'list_level_3') {
            $targetIlvl = min(8, $this->baseIlvl + 2);
            if ($this->listLevel1PPr !== null) {
                $pPr = $xmlDoc->importNode($this->listLevel1PPr, true);
                assert($pPr instanceof DOMElement);
                $indEl = XmlHelpers::getDirectChildren($pPr, 'ind')[0] ?? null;
                if ($indEl) {
                    $prevLeft = (int) (XmlHelpers::getWAttr($indEl, 'left') ?? '720');
                    XmlHelpers::setWAttr($indEl, 'left', (string) ($prevLeft + 360));
                }
            } elseif ($this->listLevel0PPr !== null) {
                $pPr = $xmlDoc->importNode($this->listLevel0PPr, true);
                assert($pPr instanceof DOMElement);
                $indEl = XmlHelpers::getDirectChildren($pPr, 'ind')[0] ?? null;
                if ($indEl) {
                    $prevLeft = (int) (XmlHelpers::getWAttr($indEl, 'left') ?? '360');
                    XmlHelpers::setWAttr($indEl, 'left', (string) ($prevLeft + 720));
                }
            } else {
                $pPr = $this->clonePreferredListPPr($xmlDoc, null);
                $ind = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:ind');
                XmlHelpers::setWAttr($ind, 'left', '1080');
                XmlHelpers::setWAttr($ind, 'hanging', '360');
                $pPr->appendChild($ind);
            }

            if ($resolvedNumId !== null) {
                $this->applyNumPr($xmlDoc, $pPr, $resolvedNumId, $targetIlvl);
            }
            return $pPr;
        }

        // list_level_2
        $targetIlvl = min(8, $this->baseIlvl + 1);
        if ($this->listLevel1PPr !== null) {
            $pPr = $xmlDoc->importNode($this->listLevel1PPr, true);
            assert($pPr instanceof DOMElement);
        } elseif ($this->listLevel0PPr !== null) {
            $pPr = $xmlDoc->importNode($this->listLevel0PPr, true);
            assert($pPr instanceof DOMElement);
            $indEl = XmlHelpers::getDirectChildren($pPr, 'ind')[0] ?? null;
            if ($indEl) {
                $prevLeft = (int) (XmlHelpers::getWAttr($indEl, 'left') ?? '360');
                XmlHelpers::setWAttr($indEl, 'left', (string) ($prevLeft + 360));
            }
        } else {
            $pPr = $this->clonePreferredListPPr($xmlDoc, null);
        }

        if ($resolvedNumId !== null) {
            $this->applyNumPr($xmlDoc, $pPr, $resolvedNumId, $targetIlvl);
        }
        return $pPr;
    }

    private function clonePreferredListPPr(DOMDocument $xmlDoc, ?DOMElement $preferred): DOMElement
    {
        if ($preferred !== null) {
            $imported = $xmlDoc->importNode($preferred, true);
            if ($imported instanceof DOMElement) {
                return $imported;
            }
        }
        if ($this->plainPPr !== null) {
            $imported = $xmlDoc->importNode($this->plainPPr, true);
            if ($imported instanceof DOMElement) {
                XmlHelpers::removeDirectChildren($imported, ['ind']);
                return $imported;
            }
        }
        return $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:pPr');
    }

    private function applyNumPr(DOMDocument $xmlDoc, DOMElement $pPr, string $numId, int $ilvl): void
    {
        XmlHelpers::removeDirectChildren($pPr, ['numPr']);

        $numPr = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:numPr');
        $ilvlEl = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:ilvl');
        XmlHelpers::setWAttr($ilvlEl, 'val', (string) $ilvl);
        $numIdEl = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:numId');
        XmlHelpers::setWAttr($numIdEl, 'val', $numId);

        $numPr->appendChild($ilvlEl);
        $numPr->appendChild($numIdEl);

        $insertBefore = null;
        foreach ($pPr->childNodes as $child) {
            if ($child instanceof DOMElement && !isset(self::PPR_BEFORE_NUMPR_TAGS[$child->localName])) {
                $insertBefore = $child;
                break;
            }
        }

        $pPr->insertBefore($numPr, $insertBefore);
    }

    private function buildRunProperties(DOMDocument $xmlDoc, bool $bold, bool $italic): ?DOMElement
    {
        $rPr = $this->baseRPr !== null
            ? $xmlDoc->importNode($this->baseRPr, true)
            : $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:rPr');
        assert($rPr instanceof DOMElement);

        if (XmlHelpers::getDirectChildren($rPr, 'rFonts') === []) {
            $fontName = ($this->detectedFontName !== 'Default Theme Font' && $this->detectedFontName !== '')
                ? $this->detectedFontName
                : 'Bookman Old Style';
            $rFonts = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:rFonts');
            XmlHelpers::setWAttr($rFonts, 'ascii', $fontName);
            XmlHelpers::setWAttr($rFonts, 'hAnsi', $fontName);
            XmlHelpers::setWAttr($rFonts, 'cs', $fontName);
            $rPr->insertBefore($rFonts, $rPr->firstChild);
        }
        if (XmlHelpers::getDirectChildren($rPr, 'sz') === []) {
            $sizeVal = is_numeric($this->detectedFontSizeHalfPt) && (int) $this->detectedFontSizeHalfPt > 0
                ? $this->detectedFontSizeHalfPt
                : '20';
            $szAnchor = null;
            foreach ($rPr->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, ['szCs', 'highlight', 'u', 'lang'], true)) {
                    $szAnchor = $child;
                    break;
                }
            }
            $sz = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:sz');
            XmlHelpers::setWAttr($sz, 'val', $sizeVal);
            $rPr->insertBefore($sz, $szAnchor);
            if (XmlHelpers::getDirectChildren($rPr, 'szCs') === []) {
                $szCs = $xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:szCs');
                XmlHelpers::setWAttr($szCs, 'val', $sizeVal);
                $rPr->insertBefore($szCs, $szAnchor);
            }
        }

        XmlHelpers::removeDirectChildren($rPr, ['b', 'bCs', 'i', 'iCs']);

        if (!$bold && !$italic) {
            return $rPr->childNodes->length > 0 ? $rPr : null;
        }

        $anchor = null;
        foreach ($rPr->childNodes as $child) {
            if ($child instanceof DOMElement && isset(self::RPR_INSERT_BEFORE_TAGS[$child->localName])) {
                $anchor = $child;
                break;
            }
        }

        if ($bold) {
            $rPr->insertBefore($xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:b'), $anchor);
            $rPr->insertBefore($xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:bCs'), $anchor);
        }
        if ($italic) {
            $rPr->insertBefore($xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:i'), $anchor);
            $rPr->insertBefore($xmlDoc->createElementNS(XmlHelpers::W_NS, 'w:iCs'), $anchor);
        }

        return $rPr;
    }

    /**
     * @param DOMElement[] $paragraphs
     */
    private static function extractFirstTemplateRPr(self $profile, array $paragraphs): ?DOMElement
    {
        foreach ($paragraphs as $p) {
            foreach (XmlHelpers::getDirectChildren($p, 'r') as $r) {
                $rPr = XmlHelpers::getDirectChildren($r, 'rPr')[0] ?? null;
                if ($rPr) {
                    return self::sanitizeRPr($profile, $rPr);
                }
            }
            $pPr = XmlHelpers::getDirectChildren($p, 'pPr')[0] ?? null;
            $pRPr = $pPr ? (XmlHelpers::getDirectChildren($pPr, 'rPr')[0] ?? null) : null;
            if ($pRPr) {
                return self::sanitizeRPr($profile, $pRPr);
            }
        }
        return null;
    }

    private static function sanitizeRPr(self $profile, DOMElement $sourceRPr): DOMElement
    {
        $stored = $profile->storeTemplateNode($sourceRPr);
        XmlHelpers::removeDirectChildren($stored, ['b', 'bCs', 'i', 'iCs', 'u', 'strike', 'dstrike', 'highlight']);
        return $stored;
    }
}
