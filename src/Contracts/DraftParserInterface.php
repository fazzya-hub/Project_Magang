<?php
declare(strict_types=1);

namespace App\Contracts;

/**
 * Kontrak antarmuka untuk Stage 1 (Parser Non-AI).
 * Memudahkan integrasi fungsi/modul parser non-AI milik anggota tim lain
 * sebelum hasil drafnya divalidasi oleh Stage 2 (AI Validator Ollama).
 */
interface DraftParserInterface
{
    /**
     * Mem-parsing file T.4.1 (.docx / teks hasil ekstraksi) menjadi teks mentah + draf terstruktur awal.
     *
     * @return array{
     *   fileName: string,
     *   fileType: string,
     *   rawFungsiDiuji: string,
     *   rawFungsiTidakDiuji: string,
     *   draftBlocks: array{
     *     fungsi_diuji: array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>,
     *     fungsi_tidak_diuji: array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>
     *   },
     *   warnings: string[],
     *   diagnostics: array<string, mixed>,
     *   meta: array{extractionMethod: string, details: string}
     * }
     */
    public function parseDocxFile(string $filePath, string $originalName): array;

    /**
     * Menyusun draf terstruktur non-AI dari pasangan teks mentah 1.1 & 1.2
     * (misalnya hasil ekstraksi koordinat PDF di sisi browser atau parser eksternal).
     *
     * @return array{
     *   fungsi_diuji: array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>,
     *   fungsi_tidak_diuji: array<int, array{type: string, runs: array<int, array{text: string, bold: bool, italic: bool}>}>
     * }
     */
    public function buildDraftFromRaw(string $rawFungsiDiuji, string $rawFungsiTidakDiuji): array;
}
