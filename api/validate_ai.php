<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('POST');

try {
    $body = readJsonInput();
    $rawDiuji = (string) ($body['rawFungsiDiuji'] ?? '');
    $rawTidakDiuji = (string) ($body['rawFungsiTidakDiuji'] ?? '');
    $draftBlocks = is_array($body['draftBlocks'] ?? null) ? $body['draftBlocks'] : null;
    $parserDiagnostics = is_array($body['parserDiagnostics'] ?? null) ? $body['parserDiagnostics'] : null;

    if (trim($rawDiuji) === '' && trim($rawTidakDiuji) === '') {
        sendJson(['ok' => false, 'error' => 'Teks mentah T.4.1 tidak boleh kosong.'], 400);
    }

    $result = apiContainer()->aiValidator()->validateAndPolish(
        $rawDiuji,
        $rawTidakDiuji,
        $draftBlocks,
        $parserDiagnostics
    );

    sendJson(['ok' => true, 'data' => $result]);
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
