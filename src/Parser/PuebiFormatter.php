<?php
declare(strict_types=1);

namespace App\Parser;

/**
 * Engine standarisasi ejaan PUEBI, cetak miring istilah asing (berbasis kamus JSON),
 * dan tanda baca akhir daftar (; / ; dan / .) yang diadaptasi dari pipeline Non-AI Stage 1.
 */
final class PuebiFormatter
{
    private const AFFIX_PREFIXES = [
        'di', 'meng', 'men', 'mem', 'menge', 'peng', 'pem', 'pen', 'penge', 'ter', 'ber',
    ];

    private const AFFIX_SUFFIXES = ['kan', 'i', 'an', 'nya'];

    private const HYPHEN_PARTICLES = [
        'on' => true, 'off' => true, 'in' => true, 'out' => true, 'to' => true,
        'up' => true, 'down' => true, 'by' => true, 'friendly' => true,
        'based' => true, 'driven' => true, 'ready' => true, 'only' => true,
        'time' => true, 'end' => true, 'side' => true, 'level' => true, 'step' => true,
    ];

    /** @var array<int, string> */
    private array $foreignPhrases = [];

    /** @var array<string, true> */
    private array $foreignWords = [];

    /** @var array<string, true> */
    private array $idStopwords = [];

    public function __construct(?string $dictionaryPath = null)
    {
        $path = $dictionaryPath
            ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'puebi_dictionary.json';
        $this->loadDictionary($path);
    }

    private function loadDictionary(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        $raw = file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return;
        }

        $phrases = is_array($data['FOREIGN_PHRASES'] ?? null) ? $data['FOREIGN_PHRASES'] : [];
        $phrases[] = 'system integration';
        $phrases = array_values(array_unique(array_filter(array_map('strval', $phrases), static fn (string $s): bool => trim($s) !== '')));
        usort($phrases, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->foreignPhrases = $phrases;

        foreach (($data['FOREIGN_WORDS'] ?? []) as $w) {
            $lw = mb_strtolower(trim((string) $w), 'UTF-8');
            if ($lw !== '') {
                $this->foreignWords[$lw] = true;
            }
        }
        $this->foreignWords['integration'] = true;

        foreach (($data['ID_STOPWORDS'] ?? []) as $sw) {
            $lsw = mb_strtolower(trim((string) $sw), 'UTF-8');
            if ($lsw !== '') {
                $this->idStopwords[$lsw] = true;
            }
        }

        // Pengaman tambahan kata dasar bahasa Indonesia yang mirip akhiran/awalan kata Inggris
        foreach (['bermain', 'memainkan', 'dimainkan', 'permainan', 'berakhir', 'mengerti'] as $extra) {
            $this->idStopwords[$extra] = true;
        }
    }

    /**
     * Memecah run teks menjadi sub-run terstruktur {text, bold, italic} berdasarkan kaidah PUEBI & kamus asing.
     *
     * @param array<int, array{text: string, bold: bool, italic: bool}> $runs
     * @return array<int, array{text: string, bold: bool, italic: bool}>
     */
    public function formatRuns(array $runs): array
    {
        if ($runs === []) {
            return [];
        }

        $merged = [];
        foreach ($runs as $r) {
            $txt = (string) ($r['text'] ?? '');
            if ($txt === '') {
                continue;
            }
            $bold = (bool) ($r['bold'] ?? false);
            $italic = (bool) ($r['italic'] ?? false);
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && $merged[$lastIdx]['bold'] === $bold && $merged[$lastIdx]['italic'] === $italic) {
                $merged[$lastIdx]['text'] .= $txt;
            } else {
                $merged[] = ['text' => $txt, 'bold' => $bold, 'italic' => $italic];
            }
        }

        $out = [];
        foreach ($merged as $r) {
            if ($r['italic'] || trim($r['text']) === '') {
                $out[] = $r;
                continue;
            }

            $tagged = $this->formatTextWithItalicTags($r['text']);
            if (!str_contains($tagged, '<i>')) {
                $out[] = ['text' => $tagged, 'bold' => $r['bold'], 'italic' => false];
                continue;
            }

            $parts = preg_split('/(<\/?i>)/i', $tagged, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$tagged];
            $inItalic = false;
            foreach ($parts as $part) {
                if (strcasecmp($part, '<i>') === 0) {
                    $inItalic = true;
                } elseif (strcasecmp($part, '</i>') === 0) {
                    $inItalic = false;
                } elseif ($part !== '') {
                    $out[] = [
                        'text' => $part,
                        'bold' => $r['bold'],
                        'italic' => $inItalic,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Menerapkan standarisasi PUEBI & menandai istilah asing dengan tag <i>...</i>.
     */
    public function formatTextWithItalicTags(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // 1. Kata serapan Indonesia baku tetap tegak & tanpa strip
        $text = preg_replace('/\bdi[\s\-]+unggah\b/iu', 'diunggah', $text) ?? $text;
        $text = preg_replace('/\bdi[\s\-]+unduh\b/iu', 'diunduh', $text) ?? $text;
        $text = preg_replace('/\bpenginputan\b/iu', 'peng-<i>input</i>-an', $text) ?? $text;

        // 2. Frasa asing multi-kata (hanya dijalankan bila substring terdeteksi untuk efisiensi)
        $lowerSnapshot = mb_strtolower($text, 'UTF-8');
        foreach ($this->foreignPhrases as $phrase) {
            if (mb_stripos($lowerSnapshot, $phrase, 0, 'UTF-8') === false) {
                continue;
            }
            $escaped = preg_quote($phrase, '/');
            $regex = '/\b' . $escaped . '\b/iu';
            $text = $this->replaceOutsideItalicTags($text, static fn (string $seg): string => (
                preg_replace($regex, '<i>$0</i>', $seg) ?? $seg
            ));
        }

        // 3. Kata tunggal, kata ulang/majemuk ber-strip, dan imbuhan Indonesia + kata dasar asing
        $text = $this->replaceOutsideItalicTags($text, function (string $seg): string {
            return preg_replace_callback(
                '/\b[a-zA-Z0-9_\-]+\b/u',
                fn (array $m): string => $this->formatSingleToken($m[0]),
                $seg
            ) ?? $seg;
        });

        return preg_replace(['/<i>\s*<i>/i', '/<\/i>\s*<\/i>/i'], ['<i>', '</i>'], $text) ?? $text;
    }

    /**
     * Menerapkan standarisasi tanda baca akhir daftar T.4.2 (:, ;, ; dan, .).
     * Mengikuti algoritma stack multi-level & flag `continuesParent` (bagian 3.2) dari `t41-extractor`.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    public function applyStandardizedPunctuation(array $blocks, bool $isUntestedSection = false): array
    {
        $total = count($blocks);
        if ($total === 0) {
            return $blocks;
        }

        $levelMap = static function (array $b): int {
            return match ($b['type'] ?? 'paragraph') {
                'list_level_1' => 1,
                'list_level_2' => 2,
                'list_level_3' => 3,
                'list_level_4' => 4,
                default => !empty($b['indentLevel']) && empty($b['flushLeft']) && empty($b['isCategory'])
                    ? ((int) $b['indentLevel'] + 1)
                    : 0,
            };
        };

        $isHeaderBlock = static function (array $b): bool {
            $plain = trim(implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $b['runs'] ?? [])));
            if (!empty($b['isCategory'])) {
                return true;
            }
            if (self::isCategorySubheader($plain)) {
                return true;
            }
            return str_ends_with($plain, ':')
                && count(preg_split('/\s+/', $plain) ?: []) <= 3
                && $plain !== ''
                && !preg_match('/^(?:\d+|[a-z])\./i', $plain);
        };

        $stack = [];
        $finishedGroups = [];

        for ($i = 0; $i < $total; $i++) {
            $b = $blocks[$i];
            $lvl = $levelMap($b);

            if ($isHeaderBlock($b)) {
                while ($stack !== [] && $stack[count($stack) - 1]['level'] >= max(1, $lvl)) {
                    $finishedGroups[] = [
                        'items' => array_pop($stack)['items'],
                        'continuesParent' => false,
                    ];
                }
                continue;
            }

            if ($lvl === 0) {
                while ($stack !== []) {
                    $finishedGroups[] = [
                        'items' => array_pop($stack)['items'],
                        'continuesParent' => false,
                    ];
                }
                continue;
            }

            while ($stack !== [] && $stack[count($stack) - 1]['level'] > $lvl) {
                $popped = array_pop($stack)['items'];
                $continuesParent = $isUntestedSection && $stack !== [];
                $finishedGroups[] = [
                    'items' => $popped,
                    'continuesParent' => $continuesParent,
                ];
            }

            if ($stack === [] || $stack[count($stack) - 1]['level'] < $lvl) {
                $stack[] = ['level' => $lvl, 'items' => []];
            }

            $hasChildren = false;
            if ($i + 1 < $total) {
                $nextB = $blocks[$i + 1];
                $nextType = (string) ($nextB['type'] ?? 'paragraph');
                $nextPlain = trim(implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $nextB['runs'] ?? [])));
                $nextLvl = $levelMap($nextB);
                if (!$isHeaderBlock($nextB) && $nextLvl > $lvl) {
                    $hasChildren = true;
                } elseif ($lvl === 1 && $nextType === 'paragraph' && self::isCategorySubheader($nextPlain)) {
                    $hasChildren = true;
                }
            }

            $topIdx = count($stack) - 1;
            $stack[$topIdx]['items'][] = [
                'blockIndex' => $i,
                'hasChildren' => $hasChildren,
            ];
        }

        while ($stack !== []) {
            $finishedGroups[] = [
                'items' => array_pop($stack)['items'],
                'continuesParent' => false,
            ];
        }

        foreach ($finishedGroups as $fg) {
            $group = $fg['items'];
            $continuesParent = $fg['continuesParent'];
            $len = count($group);
            foreach ($group as $idx => $entry) {
                $bi = $entry['blockIndex'];
                if ($entry['hasChildren']) {
                    $suffix = ':';
                } elseif ($continuesParent) {
                    $suffix = ';';
                } elseif ($len === 1) {
                    $suffix = '.';
                } elseif ($idx < $len - 2) {
                    $suffix = ';';
                } elseif ($idx === $len - 2) {
                    $suffix = '; dan';
                } else {
                    $suffix = '.';
                }
                $blocks[$bi]['runs'] = $this->formatBlockEnding($blocks[$bi]['runs'], $suffix);
            }
        }

        return $blocks;
    }

    public static function isCategorySubheader(string $plain): bool
    {
        $clean = trim($plain);
        if ($clean === '') {
            return false;
        }
        return (bool) preg_match('/^(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur)\s*:?$/iu', $clean);
    }

    /**
     * @param callable(string): string $fn
     */
    private function replaceOutsideItalicTags(string $text, callable $fn): string
    {
        $parts = preg_split('/(<[^>]+>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $fn($text);
        }

        $insideI = false;
        foreach ($parts as $idx => $part) {
            if (strcasecmp($part, '<i>') === 0) {
                $insideI = true;
            } elseif (strcasecmp($part, '</i>') === 0) {
                $insideI = false;
            } elseif (!$insideI && !str_starts_with($part, '<')) {
                $parts[$idx] = $fn($part);
            }
        }

        return implode('', $parts);
    }

    private function formatSingleToken(string $word): string
    {
        if ($word === '') {
            return $word;
        }

        // Akronim all-caps 2+ karakter (SIT, UAT, OJK, APOLO, TKT, PPATK) tetap tegak
        if (strlen($word) >= 2 && $word === strtoupper($word) && preg_match('/^[A-Z0-9]+$/', $word)) {
            return $word;
        }

        $low = mb_strtolower($word, 'UTF-8');
        if (isset($this->idStopwords[$low])) {
            return $word;
        }

        if (str_contains($word, '-')) {
            $affixed = $this->tryFormatAffixedWord($word, true);
            if ($affixed !== null) {
                return $affixed;
            }

            $parts = array_values(array_filter(explode('-', $low), static fn (string $p): bool => $p !== ''));
            if (count($parts) === 2 && $parts[0] === $parts[1] && isset($this->foreignWords[$parts[0]])) {
                return '<i>' . $word . '</i>';
            }
            if (count($parts) >= 2) {
                $hasIdStop = false;
                $hasForeign = false;
                $allValid = true;
                foreach ($parts as $pt) {
                    if (isset($this->idStopwords[$pt])) {
                        $hasIdStop = true;
                        break;
                    }
                    $isForeign = isset($this->foreignWords[$pt]);
                    if ($isForeign) {
                        $hasForeign = true;
                    } elseif (!isset(self::HYPHEN_PARTICLES[$pt])) {
                        $allValid = false;
                        break;
                    }
                }
                if (!$hasIdStop && $hasForeign && $allValid) {
                    return '<i>' . $word . '</i>';
                }
            }
        } else {
            if (isset($this->foreignWords[$low])) {
                return '<i>' . $word . '</i>';
            }
            $affixed = $this->tryFormatAffixedWord($word, false);
            if ($affixed !== null) {
                return $affixed;
            }
        }

        return $word;
    }

    private function tryFormatAffixedWord(string $word, bool $hasHyphen): ?string
    {
        if ($hasHyphen) {
            $parts = explode('-', $word);
            if (count($parts) === 2 || count($parts) === 3) {
                $p1 = strtolower($parts[0]);
                $root = $parts[1];
                $rootLow = strtolower($root);
                $p3 = isset($parts[2]) ? strtolower($parts[2]) : '';
                if (
                    in_array($p1, self::AFFIX_PREFIXES, true)
                    && isset($this->foreignWords[$rootLow])
                    && !isset($this->idStopwords[$rootLow])
                    && ($p3 === '' || in_array($p3, self::AFFIX_SUFFIXES, true))
                ) {
                    return $p3 !== ''
                        ? "{$parts[0]}-<i>{$root}</i>-{$parts[2]}"
                        : "{$parts[0]}-<i>{$root}</i>";
                }
            }
            return null;
        }

        if (!preg_match('/^(di|meng|men|mem|menge|peng|pem|pen|penge|ter|ber)([a-zA-Z]{3,}?)(kan|i|an|nya)?$/i', $word, $m)) {
            return null;
        }

        $prefix = $m[1];
        $root = $m[2];
        $suffix = $m[3] ?? '';
        $rootLow = strtolower($root);

        if (!isset($this->foreignWords[$rootLow]) || isset($this->idStopwords[$rootLow])) {
            return null;
        }

        return $suffix !== ''
            ? "{$prefix}-<i>{$root}</i>-{$suffix}"
            : "{$prefix}-<i>{$root}</i>";
    }

    /**
     * @param array<int, array{text: string, bold: bool, italic: bool}> $runs
     * @return array<int, array{text: string, bold: bool, italic: bool}>
     */
    private function formatBlockEnding(array $runs, string $suffix): array
    {
        if ($runs === []) {
            return $runs;
        }

        $targetIdx = null;
        for ($i = count($runs) - 1; $i >= 0; $i--) {
            if (trim($runs[$i]['text']) !== '') {
                $targetIdx = $i;
                break;
            }
        }
        if ($targetIdx === null) {
            return $runs;
        }

        $t = rtrim($runs[$targetIdx]['text']);
        $t = preg_replace('/[;.,:!\s]+$/u', '', $t) ?? $t;
        $t = preg_replace('/\s+(?:dan|serta)$/iu', '', $t) ?? $t;
        $t = preg_replace('/[;.,:!\s]+$/u', '', $t) ?? $t;

        if ($t === '' || $t === '-') {
            return $runs;
        }

        $runs[$targetIdx]['text'] = $t . $suffix;
        return $runs;
    }
}
