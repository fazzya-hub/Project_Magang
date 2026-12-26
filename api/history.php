<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('GET', 'POST', 'DELETE');

try {
    $repo = apiContainer()->feedbackRepository();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        sendJson(['ok' => true, 'items' => $repo->all()]);
    }

    $body = readJsonInput();

    if ($method === 'POST') {
        $sourceFileName = trim((string) ($body['sourceFileName'] ?? ''));
        $rawInput = is_array($body['rawInput'] ?? null) ? $body['rawInput'] : null;
        $correctedOutput = is_array($body['correctedOutput'] ?? null) ? $body['correctedOutput'] : null;
        $feedbackNote = isset($body['feedbackNote']) ? (string) $body['feedbackNote'] : null;
        $formatAssessment = is_array($body['formatAssessment'] ?? null) ? $body['formatAssessment'] : null;

        if ($sourceFileName === '' || $rawInput === null || $correctedOutput === null) {
            sendJson(['ok' => false, 'error' => 'Data histori koreksi tidak lengkap.'], 400);
        }

        $items = $repo->save([
            'sourceFileName' => $sourceFileName,
            'feedbackNote' => $feedbackNote,
            'rawInput' => [
                'fungsi_diuji' => (string) ($rawInput['fungsi_diuji'] ?? ''),
                'fungsi_tidak_diuji' => (string) ($rawInput['fungsi_tidak_diuji'] ?? ''),
            ],
            'correctedOutput' => $correctedOutput,
            'formatAssessment' => $formatAssessment,
        ]);

        sendJson(['ok' => true, 'items' => $items, 'historyCount' => count($items)]);
    }

    // DELETE
    $id = trim((string) ($body['id'] ?? ($_GET['id'] ?? '')));
    if (($body['clearAll'] ?? false) === true) {
        $repo->clearAll();
        sendJson(['ok' => true, 'items' => [], 'historyCount' => 0]);
    }

    if ($id === '') {
        sendJson(['ok' => false, 'error' => 'Parameter id wajib diisi untuk menghapus entri.'], 400);
    }

    $items = $repo->delete($id);
    sendJson(['ok' => true, 'items' => $items, 'historyCount' => count($items)]);
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
