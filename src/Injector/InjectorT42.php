<?php
declare(strict_types=1);

namespace App\Injector;

use App\Support\BlockNormalizer;
use App\Support\DocxPackage;
use App\Support\SitLabels;
use App\Support\XmlHelpers;
use DOMDocument;
use DOMElement;

/**
 * Injector XML non-destruktif untuk template Laporan SIT T.4.2 (.docx).
 * Mengganti isi sel kolom kanan "Fungsi-fungsi yang diuji" & "Fungsi-fungsi yang tidak diuji"
 * dengan mewarisi style dan native Word numbering asli.
 */
final class InjectorT42
{
    /**
     * @param array{
     *   fungsi_diuji?: array<int, array{type?: string, runs?: array<int, array{text?: string, bold?: bool, italic?: bool}>}>,
     *   fungsi_tidak_diuji?: array<int, array{type?: string, runs?: array<int, array{text?: string, bold?: bool, italic?: bool}>}>
     * } $mapping
     * @return array{
     *   binary: string,
     *   outputFileName: string,
     *   testedBlocksWritten: int,
     *   untestedBlocksWritten: int,
     *   inheritedFont: string,
     *   inheritedFontSizePt: string,
     *   testedNumId: ?string,
     *   untestedNumId: ?string,
     *   warnings: string[]
     * }
     */
    public function injectFromFile(
        string $t42Path,
        array $mapping,
        string $originalName = 'Laporan_SIT_T42.docx',
        string $exportMode = 'autolist'
    ): array {
        $useAutoList = $exportMode !== 'plain';
        $warnings = [];
        $pkg = DocxPackage::openFromFile($t42Path);
        $docXml = $pkg->get('word/document.xml');
        if ($docXml === null) {
            throw new \RuntimeException('File T.4.2 bukan .docx valid (word/document.xml tidak ditemukan).');
        }

        $xmlDoc = XmlHelpers::loadXml($docXml, 'Gagal membaca word/document.xml dari template T.4.2.');
        $body = XmlHelpers::findFirstDescendant($xmlDoc->documentElement, 'body');
        if (!$body) {
            throw new \RuntimeException('Elemen <w:body> tidak ditemukan pada template T.4.2.');
        }

        $bestMatch = $this->locateBestTargetTable($body);
        if (!$bestMatch['afterSummaryHeading']) {
            $warnings[] = 'Judul bab "Rangkuman Hasil Pengujian" tidak terdeteksi secara eksplisit; menggunakan tabel label paling cocok.';
        }

        $testedBlocks = BlockNormalizer::normalizeBlocks($mapping['fungsi_diuji'] ?? []);
        $untestedBlocks = BlockNormalizer::normalizeBlocks($mapping['fungsi_tidak_diuji'] ?? []);

        $testedProfile = $bestMatch['testedRow'] !== null
            ? StyleProfile::harvest($xmlDoc, $bestMatch['testedRow']['rightCell'], $bestMatch['testedRow']['leftCell'])
            : new StyleProfile();

        $untestedProfile = $bestMatch['untestedRow'] !== null
            ? StyleProfile::harvest($xmlDoc, $bestMatch['untestedRow']['rightCell'], $bestMatch['untestedRow']['leftCell'])
            : new StyleProfile();

        StyleProfile::syncMissingFont($testedProfile, $untestedProfile);
        StyleProfile::syncMissingFont($untestedProfile, $testedProfile);

        $numPlan = NumberingManager::ensureWithPlan(
            $pkg,
            $testedProfile,
            $untestedProfile,
            $testedBlocks,
            $untestedBlocks,
            $useAutoList
        );

        $testedWritten = 0;
        if ($bestMatch['testedRow'] !== null) {
            $testedWritten = $this->replaceCellBody(
                $xmlDoc,
                $bestMatch['testedRow']['rightCell'],
                $testedBlocks,
                $testedProfile,
                $numPlan['testedNumId'],
                $useAutoList,
                false,
                $numPlan['itemAssignments']
            );
        } else {
            $warnings[] = 'Baris "Fungsi-fungsi yang diuji" tidak ditemukan pada tabel T.4.2.';
        }

        $untestedWritten = 0;
        if ($bestMatch['untestedRow'] !== null) {
            $untestedWritten = $this->replaceCellBody(
                $xmlDoc,
                $bestMatch['untestedRow']['rightCell'],
                $untestedBlocks,
                $untestedProfile,
                $numPlan['untestedNumId'],
                $useAutoList,
                true,
                []
            );
        } else {
            $warnings[] = 'Baris "Fungsi-fungsi yang tidak diuji" tidak ditemukan pada tabel T.4.2.';
        }

        $updatedXml = $xmlDoc->saveXML();
        if ($updatedXml === false) {
            throw new \RuntimeException('Gagal menserialisasi XML word/document.xml hasil injeksi.');
        }
        $pkg->set('word/document.xml', $updatedXml);

        $cleanStem = preg_replace('/\.docx$/i', '', $originalName) ?? $originalName;
        $halfPt = is_numeric($testedProfile->detectedFontSizeHalfPt) ? (int) $testedProfile->detectedFontSizeHalfPt : 20;
        $displayFont = ($testedProfile->detectedFontName !== 'Default Theme Font' && $testedProfile->detectedFontName !== '')
            ? $testedProfile->detectedFontName
            : 'Bookman Old Style';
        $modeSuffix = $useAutoList ? '_Terisi.docx' : '_Terisi_TanpaAutoList.docx';

        return [
            'binary' => $pkg->toBinary(),
            'outputFileName' => $cleanStem . $modeSuffix,
            'exportMode' => $useAutoList ? 'autolist' : 'plain',
            'testedBlocksWritten' => $testedWritten,
            'untestedBlocksWritten' => $untestedWritten,
            'inheritedFont' => $displayFont,
            'inheritedFontSizePt' => ($halfPt > 0 ? ($halfPt / 2) : 10) . ' pt',
            'testedNumId' => $numPlan['testedNumId'],
            'untestedNumId' => $numPlan['untestedNumId'],
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{
     *   afterSummaryHeading: bool,
     *   testedRow: ?array{leftCell: ?DOMElement, rightCell: DOMElement},
     *   untestedRow: ?array{leftCell: ?DOMElement, rightCell: DOMElement}
     * }
     */
    private function locateBestTargetTable(DOMElement $body): array
    {
        $tables = XmlHelpers::collectBodyTablesWithHeadingFlag(
            $body,
            static fn (string $txt): bool => SitLabels::isT42SummaryHeading($txt)
        );

        $candidates = [];
        foreach ($tables as $entry) {
            $testedRow = null;
            $untestedRow = null;

            foreach (XmlHelpers::getDirectChildren($entry['tbl'], 'tr') as $tr) {
                $cells = XmlHelpers::getDirectChildren($tr, 'tc');
                $resolved = $this->resolveTargetRowCells($cells);
                if ($resolved['rightTargetCell'] === null) {
                    continue;
                }

                if ($untestedRow === null && SitLabels::isUntestedFunctionsLabel($resolved['labelText'])) {
                    $untestedRow = ['leftCell' => $resolved['leftCell'], 'rightCell' => $resolved['rightTargetCell']];
                } elseif ($testedRow === null && SitLabels::isTestedFunctionsLabel($resolved['labelText'])) {
                    $testedRow = ['leftCell' => $resolved['leftCell'], 'rightCell' => $resolved['rightTargetCell']];
                }
            }

            if ($testedRow !== null || $untestedRow !== null) {
                $candidates[] = [
                    'afterSummaryHeading' => $entry['afterHeading'],
                    'testedRow' => $testedRow,
                    'untestedRow' => $untestedRow,
                ];
            }
        }

        if ($candidates === []) {
            throw new \RuntimeException(
                'Tabel target dengan baris "Fungsi-fungsi yang diuji" / "Fungsi-fungsi yang tidak diuji" tidak ditemukan pada dokumen T.4.2.'
            );
        }

        usort($candidates, static function (array $a, array $b): int {
            $scoreA = ($a['afterSummaryHeading'] ? 10 : 0) + ($a['testedRow'] ? 3 : 0) + ($a['untestedRow'] ? 3 : 0);
            $scoreB = ($b['afterSummaryHeading'] ? 10 : 0) + ($b['testedRow'] ? 3 : 0) + ($b['untestedRow'] ? 3 : 0);
            return $scoreB <=> $scoreA;
        });

        return $candidates[0];
    }

    /**
     * @param DOMElement[] $cells
     * @return array{labelText: string, leftCell: ?DOMElement, rightTargetCell: ?DOMElement}
     */
    private function resolveTargetRowCells(array $cells): array
    {
        if (count($cells) < 2) {
            return ['labelText' => '', 'leftCell' => $cells[0] ?? null, 'rightTargetCell' => null];
        }

        $c0Text = SitLabels::normalize($cells[0]->textContent ?? '');
        if (count($cells) === 2) {
            return ['labelText' => $c0Text, 'leftCell' => $cells[0], 'rightTargetCell' => $cells[1]];
        }

        $c1Text = SitLabels::normalize($cells[1]->textContent ?? '');
        $combined = trim($c0Text . ' ' . $c1Text);

        if ($c1Text === ':') {
            return ['labelText' => $c0Text, 'leftCell' => $cells[0], 'rightTargetCell' => $cells[2]];
        }

        if (
            !SitLabels::isTestedFunctionsLabel($c0Text)
            && !SitLabels::isUntestedFunctionsLabel($c0Text)
            && (
                SitLabels::isTestedFunctionsLabel($c1Text)
                || SitLabels::isUntestedFunctionsLabel($c1Text)
                || SitLabels::isTestedFunctionsLabel($combined)
                || SitLabels::isUntestedFunctionsLabel($combined)
            )
        ) {
            return ['labelText' => $combined, 'leftCell' => $cells[1], 'rightTargetCell' => $cells[2]];
        }

        return ['labelText' => $c0Text, 'leftCell' => $cells[0], 'rightTargetCell' => $cells[1]];
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, array{numId: string, ilvl: int}> $itemAssignments
     */
    private function replaceCellBody(
        DOMDocument $xmlDoc,
        DOMElement $targetCell,
        array $blocks,
        StyleProfile $profile,
        ?string $resolvedNumId,
        bool $useAutoList = true,
        bool $isUntestedSection = false,
        array $itemAssignments = []
    ): int {
        for ($i = $targetCell->childNodes->length - 1; $i >= 0; $i--) {
            $child = $targetCell->childNodes->item($i);
            if ($child instanceof DOMElement && $child->localName !== 'tcPr') {
                $targetCell->removeChild($child);
            }
        }

        $safeBlocks = $blocks !== []
            ? $blocks
            : [['type' => 'paragraph', 'runs' => [['text' => '-', 'bold' => false, 'italic' => false]]]];

        $alphaIdx = 0;
        $subIdx = 0;

        foreach ($safeBlocks as $idx => $block) {
            $type = (string) ($block['type'] ?? 'paragraph');

            if ($isUntestedSection) {
                if ($type !== 'paragraph' && $resolvedNumId !== null) {
                    $lvl32 = $type === 'list_level_1' ? 0 : 1;
                    $targetCell->appendChild($profile->buildAutoListParagraphElement($xmlDoc, $block, $resolvedNumId, $lvl32));
                } else {
                    $targetCell->appendChild($profile->buildParagraphElement($xmlDoc, $block, null));
                }
                continue;
            }

            if ($useAutoList && isset($itemAssignments[$idx])) {
                $assign = $itemAssignments[$idx];
                $targetCell->appendChild($profile->buildAutoListParagraphElement($xmlDoc, $block, $assign['numId'], $assign['ilvl']));
                continue;
            }

            if ($type === 'paragraph') {
                $plain = trim(implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $block['runs'])));
                if (!\App\Parser\PuebiFormatter::isCategorySubheader($plain)) {
                    $alphaIdx = 0;
                }
                $subIdx = 0;
                $targetCell->appendChild($profile->buildParagraphElement($xmlDoc, $block, null));
                continue;
            }

            $lvl = match ($type) {
                'list_level_1' => 0,
                'list_level_2' => 1,
                'list_level_3' => 2,
                'list_level_4' => 3,
                default => 0,
            };

            $prefix = isset($block['prefix']) && is_string($block['prefix']) ? trim($block['prefix']) : '';
            if ($prefix === '') {
                if ($type === 'list_level_1') {
                    $prefix = chr(97 + ($alphaIdx % 26)) . '.';
                    $alphaIdx++;
                    $subIdx = 0;
                } elseif ($type === 'list_level_2') {
                    $subIdx++;
                    $prefix = "{$subIdx})";
                } elseif ($type === 'list_level_3') {
                    $prefix = '•';
                } else {
                    $prefix = 'a.';
                }
            }

            $targetCell->appendChild($profile->buildPlainListParagraphElement($xmlDoc, $block, $prefix, $lvl));
        }

        return count($safeBlocks);
    }
}
