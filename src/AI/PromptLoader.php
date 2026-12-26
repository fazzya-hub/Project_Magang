<?php
declare(strict_types=1);

namespace App\AI;

/**
 * Pembaca & perakit prompt eksternal dari file `.txt` di luar kode PHP.
 * Memungkinkan admin/tim mengubah instruksi AI langsung di `prompts/*.txt` tanpa edit kodingan.
 */
final class PromptLoader
{
    public function __construct(
        private readonly string $systemPromptPath,
        private readonly string $feedbackPromptPath,
        private readonly int $maxLearnedRules = 8
    ) {
    }

    public function readSystemPrompt(): string
    {
        if (!is_file($this->systemPromptPath)) {
            throw new \RuntimeException('File prompt eksternal tidak ditemukan: ' . $this->systemPromptPath);
        }
        $content = file_get_contents($this->systemPromptPath);
        if ($content === false || trim($content) === '') {
            throw new \RuntimeException('File system_prompt.txt kosong atau tidak terbaca.');
        }
        return trim($content);
    }

    public function saveSystemPrompt(string $newPrompt): void
    {
        $clean = trim($newPrompt);
        if ($clean === '') {
            throw new \InvalidArgumentException('Isi system_prompt.txt tidak boleh kosong.');
        }
        $dir = dirname($this->systemPromptPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $fp = fopen($this->systemPromptPath, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('Gagal membuka file system_prompt.txt untuk penyimpanan.');
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                throw new \RuntimeException('Gagal mengunci file system_prompt.txt.');
            }
            ftruncate($fp, 0);
            rewind($fp);
            if (fwrite($fp, $clean . "\n") === false) {
                throw new \RuntimeException('Gagal menulis perubahan ke file system_prompt.txt.');
            }
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }
    }

    public function readFeedbackTemplate(): string
    {
        if (!is_file($this->feedbackPromptPath)) {
            return "Perbaiki hasil JSON saat ini berdasarkan feedback berikut:\n\"{{FEEDBACK_NOTE}}\"";
        }
        $content = file_get_contents($this->feedbackPromptPath);
        return $content !== false && trim($content) !== ''
            ? trim($content)
            : "Perbaiki hasil JSON saat ini berdasarkan feedback berikut:\n\"{{FEEDBACK_NOTE}}\"";
    }

    /**
     * Menggabungkan system prompt eksternal (.txt) dengan daftar aturan hasil feedback sebelumnya.
     *
     * @param array<int, array<string, mixed>> $references
     */
    public function buildSystemPromptWithHistory(array $references): string
    {
        $basePrompt = $this->readSystemPrompt();
        $notes = [];

        foreach ($references as $ref) {
            $note = isset($ref['feedbackNote']) ? trim((string) $ref['feedbackNote']) : '';
            if ($note !== '' && !in_array($note, $notes, true)) {
                $notes[] = $note;
                if (count($notes) >= $this->maxLearnedRules) {
                    break;
                }
            }
        }

        if ($notes === []) {
            return $basePrompt;
        }

        $rulesLines = [];
        foreach ($notes as $i => $note) {
            $rulesLines[] = ($i + 1) . '. ' . $note;
        }

        return $basePrompt
            . "\n\nATURAN TAMBAHAN DARI HISTORI FEEDBACK PENGGUNA (WAJIB DIPATUHI):\n"
            . implode("\n", $rulesLines);
    }

    public function buildFeedbackInstructionMessage(string $feedbackNote): string
    {
        $template = $this->readFeedbackTemplate();
        return str_replace('{{FEEDBACK_NOTE}}', trim($feedbackNote), $template);
    }
}
