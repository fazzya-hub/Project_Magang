<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Normalisasi dan pencocokan label cakupan SIT (template-agnostic).
 */
final class SitLabels
{
    public static function normalize(string $input): string
    {
        $replaced = preg_replace('/[\x{0095}\x{F0B7}\x{F0A7}\x{F076}\x{F0D8}\x{25CF}\x{25CB}\x{25A0}\x{25AA}\x{25E6}\x{2023}\x{2219}]/u', '•', $input) ?? $input;
        $replaced = preg_replace('/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $replaced) ?? $replaced;
        $replaced = preg_replace('/[–—−]/u', '-', $replaced) ?? $replaced;
        $replaced = preg_replace('/\s+/u', ' ', $replaced) ?? $replaced;
        return trim($replaced);
    }

    /**
     * Deteksi baris "Fungsi-fungsi yang tidak diuji" (butir 1.2).
     * Selalu dicek lebih dulu sebelum "Fungsi-fungsi yang diuji".
     */
    public static function isUntestedFunctionsLabel(string $raw): bool
    {
        $norm = mb_strtolower(self::normalize($raw), 'UTF-8');
        if ($norm === '') {
            return false;
        }

        return (bool) preg_match(
            '/(?:fungsi(?:\s*-\s*fungsi|\s+fungsi)?|fitur(?:\s*-\s*fitur|\s+fitur)?)\s+(?:yang|yg)\s+(?:akan\s+)?tidak\s+di\s*uji/iu',
            $norm
        ) || (bool) preg_match('/(?:^|\b)1\.2\.?\b.*tidak\s+di\s*uji/iu', $norm);
    }

    /**
     * Deteksi baris "Fungsi-fungsi yang diuji" (butir 1.1).
     */
    public static function isTestedFunctionsLabel(string $raw): bool
    {
        if (self::isUntestedFunctionsLabel($raw)) {
            return false;
        }
        $norm = mb_strtolower(self::normalize($raw), 'UTF-8');
        if ($norm === '') {
            return false;
        }

        return (bool) preg_match(
            '/(?:fungsi(?:\s*-\s*fungsi|\s+fungsi)?|fitur(?:\s*-\s*fitur|\s+fitur)?)\s+(?:yang|yg)\s+(?:akan\s+)?di\s*uji/iu',
            $norm
        ) || (bool) preg_match('/(?:^|\b)1\.1\.?\b.*\bdi\s*uji/iu', $norm);
    }

    public static function isEndOfScopeSectionLabel(string $raw): bool
    {
        $norm = self::normalize($raw);
        if ($norm === '' || self::isTestedFunctionsLabel($norm) || self::isUntestedFunctionsLabel($norm)) {
            return false;
        }

        return (bool) preg_match('/^(?:bab\s+[ii2-9v]|1\.[3-9]\b|[2-9]\.\d+\s+[A-Za-z])/iu', $norm)
            || (bool) preg_match(
                '/^(?:\d+(?:\.\d+)?\.?\s+)?(?:pendekatan|strategi|metodologi|kriteria\s+(?:lulus|keberhasilan|pengujian)|lingkungan\s+(?:dan\s+data\s+)?pengujian|lokasi\s+pengujian|jadwal(?:\s+(?:pelaksanaan|pengujian))?|risiko|organisasi\s+pengujian|perangkat\s+pengujian|kebutuhan\s+data|aspek\s+pendukung|tugas\s+(?:dan|&)\s+tanggung\s+jawab|tanggung\s+jawab|penanggung\s+jawab|pelaksanaan\s+pengujian|tahapan\s+pengujian|skenario\s+pengujian|hasil\s+temuan|daftar\s+penguji|tim\s+penguji|persetujuan)\b/iu',
                $norm
            );
    }

    public static function isT41ScopeHeading(string $raw): bool
    {
        return (bool) preg_match('/(?:cakupan|ruang\s+lingkup)\s*(?:pengujian)?/iu', self::normalize($raw));
    }

    public static function isT42SummaryHeading(string $raw): bool
    {
        return (bool) preg_match('/(?:rangkuman|ringkasan)\s+hasil\s+pengujian/iu', self::normalize($raw));
    }
}
