<?php
declare(strict_types=1);

namespace App\Storage;

/**
 * Penyimpanan Histori Koreksi & Feedback berbasis file JSON lokal (`storage/feedback_history.json`).
 * Dilindungi file locking (LOCK_EX) dan siap diganti ke repository MySQL kapan saja.
 */
final class FeedbackRepository
{
    public function __construct(
        private readonly string $historyFilePath,
        private readonly int $maxStored = 30
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        if (!is_file($this->historyFilePath)) {
            return [];
        }

        $raw = file_get_contents($this->historyFilePath);
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @param array{
     *   sourceFileName: string,
     *   feedbackNote?: string|null,
     *   rawInput: array{fungsi_diuji: string, fungsi_tidak_diuji: string},
     *   correctedOutput: array<string, mixed>,
     *   formatAssessment?: array<string, mixed>|null
     * } $entry
     * @return array<int, array<string, mixed>>
     */
    public function save(array $entry): array
    {
        $existing = $this->all();
        $note = isset($entry['feedbackNote']) ? trim((string) $entry['feedbackNote']) : '';
        $assessment = isset($entry['formatAssessment']) && is_array($entry['formatAssessment'])
            ? $entry['formatAssessment']
            : null;

        $newItem = [
            'id' => 'ref-' . bin2hex(random_bytes(6)),
            'createdAt' => gmdate('c'),
            'sourceFileName' => (string) $entry['sourceFileName'],
            'feedbackNote' => $note !== '' ? $note : null,
            'rawInput' => $entry['rawInput'],
            'correctedOutput' => $entry['correctedOutput'],
            'formatAssessment' => $assessment,
        ];

        $filtered = array_values(array_filter(
            $existing,
            static fn (array $item): bool => ($item['sourceFileName'] ?? '') !== $newItem['sourceFileName']
        ));

        $updated = array_slice(array_merge([$newItem], $filtered), 0, $this->maxStored);
        $this->writeAll($updated);
        return $updated;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function delete(string $id): array
    {
        $updated = array_values(array_filter(
            $this->all(),
            static fn (array $item): bool => ($item['id'] ?? '') !== $id
        ));
        $this->writeAll($updated);
        return $updated;
    }

    public function clearAll(): void
    {
        $this->writeAll([]);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function writeAll(array $items): void
    {
        $dir = dirname($this->historyFilePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $json = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Gagal mengenkode histori koreksi ke JSON.');
        }

        $fp = fopen($this->historyFilePath, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('Gagal membuka file storage histori koreksi.');
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                throw new \RuntimeException('Gagal mengunci file storage histori koreksi.');
            }
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $json . "\n");
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }
    }
}
