<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('POST');

try {
    $body = readJsonInput();
    $fileName = trim((string) ($body['fileName'] ?? 'Dokumen_T41'));
    $rawDiuji = (string) ($body['rawFungsiDiuji'] ?? '');
    $rawTidakDiuji = (string) ($body['rawFungsiTidakDiuji'] ?? '');
    $currentResult = is_array($body['currentResult'] ?? null) ? $body['currentResult'] : null;
    $currentAssessment = is_array($body['currentAssessment'] ?? null) ? $body['currentAssessment'] : null;
    $parserDiagnostics = is_array($body['parserDiagnostics'] ?? null) ? $body['parserDiagnostics'] : null;
    $feedbackNote = trim((string) ($body['feedbackNote'] ?? ''));

    if ($currentResult === null || $feedbackNote === '') {
        sendJson(['ok' => false, 'error' => 'Feedback perbaikan dan hasil saat ini wajib diisi.'], 400);
    }

    $container = apiContainer();
    $revised = $container->aiValidator()->reviseWithFeedback(
        $rawDiuji,
        $rawTidakDiuji,
        $currentResult,
        $feedbackNote,
        $currentAssessment,
        $parserDiagnostics
    );

    $updatedHistory = $container->feedbackRepository()->save([
        'sourceFileName' => $fileName,
        'feedbackNote' => $feedbackNote,
        'rawInput' => [
            'fungsi_diuji' => $rawDiuji,
            'fungsi_tidak_diuji' => $rawTidakDiuji,
        ],
        'correctedOutput' => $revised['result'],
        'formatAssessment' => $revised['formatAssessment'],
    ]);

    sendJson([
        'ok' => true,
        'data' => $revised,
        'historyCount' => count($updatedHistory),
    ]);
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
