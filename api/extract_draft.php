<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('POST');

try {
    $container = apiContainer();
    $parser = $container->draftParser();

    // Jalur A: Upload file .docx ke server PHP (atau integrasi parser teman)
    if (isset($_FILES['file']) && is_array($_FILES['file'])) {
        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            sendJson(['ok' => false, 'error' => 'Gagal mengunggah file T.4.1 ke server.'], 400);
        }

        $name = (string) ($file['name'] ?? 'T41.docx');
        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if (!str_ends_with(strtolower($name), '.docx')) {
            sendJson(['ok' => false, 'error' => 'Upload server-side mendukung .docx; file .pdf diekstrak lewat parser PDF browser lalu dikirim ke endpoint ini.'], 400);
        }

        $extracted = $parser->parseDocxFile($tmpPath, $name);
        sendJson(['ok' => true, 'data' => $extracted]);
    }

    // Jalur B: Teks mentah hasil ekstraksi koordinat PDF di browser -> bangun Draf Non-AI (Stage 1)
    $body = readJsonInput();
    $fileName = trim((string) ($body['fileName'] ?? 'T41.pdf'));
    $rawDiuji = (string) ($body['rawFungsiDiuji'] ?? '');
    $rawTidakDiuji = (string) ($body['rawFungsiTidakDiuji'] ?? '');
    $warnings = is_array($body['warnings'] ?? null) ? $body['warnings'] : [];
    $baseDiagnostics = is_array($body['diagnostics'] ?? null) ? $body['diagnostics'] : [];
    $structuredHints = is_array($body['structuredHints'] ?? null) ? $body['structuredHints'] : null;
    $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [
        'extractionMethod' => 'PDF Coordinate X/Y + PHP Stage 1 Non-AI Draft',
        'details' => '',
    ];

    if ($parser instanceof \App\Parser\FriendParserAdapter) {
        $built = $parser->buildDraftWithDiagnostics($rawDiuji, $rawTidakDiuji, $baseDiagnostics, $structuredHints);
        $draftBlocks = $built['draftBlocks'];
        $diagnostics = $built['diagnostics'];
    } else {
        $draftBlocks = $parser->buildDraftFromRaw($rawDiuji, $rawTidakDiuji);
        $diagnostics = $baseDiagnostics;
    }

    sendJson([
        'ok' => true,
        'data' => [
            'fileName' => $fileName,
            'fileType' => 'pdf',
            'rawFungsiDiuji' => $rawDiuji,
            'rawFungsiTidakDiuji' => $rawTidakDiuji,
            'draftBlocks' => $draftBlocks,
            'warnings' => $warnings,
            'diagnostics' => $diagnostics,
            'meta' => $meta,
        ],
    ]);
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
