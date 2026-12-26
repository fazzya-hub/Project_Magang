<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

requireMethod('POST');

try {
    if (!isset($_FILES['t42']) || !is_array($_FILES['t42'])) {
        sendJson(['ok' => false, 'error' => 'File template T.4.2 (.docx) wajib diunggah.'], 400);
    }

    $file = $_FILES['t42'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sendJson(['ok' => false, 'error' => 'Gagal mengunggah file T.4.2 ke server.'], 400);
    }

    $name = (string) ($file['name'] ?? 'Laporan_SIT_T42.docx');
    if (!str_ends_with(strtolower($name), '.docx')) {
        sendJson(['ok' => false, 'error' => 'Template T.4.2 harus berformat .docx.'], 400);
    }

    $mappingRaw = (string) ($_POST['mapping'] ?? '');
    $mapping = json_decode($mappingRaw, true);
    if (!is_array($mapping)) {
        sendJson(['ok' => false, 'error' => 'Data mapping JSON untuk injeksi tidak valid.'], 400);
    }

    $exportMode = (string) ($_POST['exportMode'] ?? 'autolist') === 'plain' ? 'plain' : 'autolist';

    $result = apiContainer()->injector()->injectFromFile((string) $file['tmp_name'], $mapping, $name, $exportMode);

    $metaPayload = base64_encode((string) json_encode([
        'outputFileName' => $result['outputFileName'],
        'exportMode' => $result['exportMode'],
        'testedBlocksWritten' => $result['testedBlocksWritten'],
        'untestedBlocksWritten' => $result['untestedBlocksWritten'],
        'inheritedFont' => $result['inheritedFont'],
        'inheritedFontSizePt' => $result['inheritedFontSizePt'],
        'testedNumId' => $result['testedNumId'],
        'untestedNumId' => $result['untestedNumId'],
        'warnings' => $result['warnings'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    http_response_code(200);
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $result['outputFileName']) . '"');
    header('Content-Length: ' . strlen($result['binary']));
    header('X-SIT-Meta: ' . $metaPayload);
    header('Access-Control-Expose-Headers: X-SIT-Meta, Content-Disposition');
    echo $result['binary'];
    exit;
} catch (Throwable $e) {
    sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
