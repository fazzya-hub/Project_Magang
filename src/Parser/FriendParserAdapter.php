<?php
declare(strict_types=1);

namespace App\Parser;

use App\Contracts\DraftParserInterface;

/**
 * Adapter penyambung Stage 1 (Non-AI Parser & Rule-Based PUEBI Formatter dari `t41`).
 */
final class FriendParserAdapter implements DraftParserInterface
{
    public function __construct(
        private readonly DocxT41Parser $docxParser = new DocxT41Parser(),
        private readonly RuleBasedDraftBuilder $draftBuilder = new RuleBasedDraftBuilder()
    ) {
    }

    public function parseDocxFile(string $filePath, string $originalName): array
    {
        $extracted = $this->docxParser->parse($filePath, $originalName);
        $built = $this->draftBuilder->buildWithDiagnostics(
            $extracted['rawFungsiDiuji'],
            $extracted['rawFungsiTidakDiuji'],
            is_array($extracted['diagnostics'] ?? null) ? $extracted['diagnostics'] : []
        );

        return [
            ...$extracted,
            'draftBlocks' => $built['draftBlocks'],
            'diagnostics' => $built['diagnostics'],
        ];
    }

    public function buildDraftFromRaw(string $rawFungsiDiuji, string $rawFungsiTidakDiuji): array
    {
        return $this->draftBuilder->build($rawFungsiDiuji, $rawFungsiTidakDiuji);
    }

    /**
     * Versi lengkap untuk Stage 1 PDF/raw text yang sekaligus menghasilkan sinyal diagnostik parser.
     *
     * @param array<string, mixed> $baseDiagnostics
     * @param array<string, mixed>|null $structuredHints
     * @return array{
     *   draftBlocks: array<string, mixed>,
     *   diagnostics: array<string, mixed>
     * }
     */
    public function buildDraftWithDiagnostics(
        string $rawFungsiDiuji,
        string $rawFungsiTidakDiuji,
        array $baseDiagnostics = [],
        ?array $structuredHints = null
    ): array {
        return $this->draftBuilder->buildWithDiagnostics(
            $rawFungsiDiuji,
            $rawFungsiTidakDiuji,
            $baseDiagnostics,
            $structuredHints
        );
    }
}
