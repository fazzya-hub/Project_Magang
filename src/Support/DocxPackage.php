<?php
declare(strict_types=1);

namespace App\Support;

use ZipArchive;

/**
 * Pembaca dan penulis arsip .docx (OOXML ZIP) yang kompatibel penuh dengan XAMPP:
 * otomatis memakai ekstensi ZipArchive jika aktif, dan jatuh kembali ke parser/writer
 * PKZIP berbasis zlib murni apabila `extension=zip` belum diaktifkan di php.ini.
 */
final class DocxPackage
{
    /** @var array<string, string> */
    private array $entries = [];

    /** @var array<string, bool> */
    private array $directories = [];

    private function __construct()
    {
    }

    public static function openFromFile(string $filePath): self
    {
        if (!is_file($filePath)) {
            throw new \RuntimeException('File .docx tidak ditemukan di server.');
        }
        $bytes = file_get_contents($filePath);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('Gagal membaca isi file .docx.');
        }
        return self::openFromBinary($bytes);
    }

    public static function openFromBinary(string $binary): self
    {
        if (class_exists(ZipArchive::class)) {
            return self::readWithZipArchive($binary);
        }
        return self::readWithPurePhpZip($binary);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->entries);
    }

    public function get(string $name): ?string
    {
        return $this->entries[$name] ?? null;
    }

    public function set(string $name, string $content): void
    {
        unset($this->directories[$name]);
        $this->entries[$name] = $content;
    }

    public function toBinary(): string
    {
        if (class_exists(ZipArchive::class)) {
            return self::writeWithZipArchive($this->entries, $this->directories);
        }
        return self::writeWithPurePhpZip($this->entries, $this->directories);
    }

    private static function readWithZipArchive(string $binary): self
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'sitdocx_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Gagal membuat file sementara untuk membaca .docx.');
        }
        file_put_contents($tmpFile, $binary);

        $pkg = new self();
        $zip = new ZipArchive();
        if ($zip->open($tmpFile) !== true) {
            @unlink($tmpFile);
            throw new \RuntimeException('File .docx rusak atau bukan arsip ZIP yang valid.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }
            if (str_ends_with($name, '/')) {
                $pkg->directories[$name] = true;
                continue;
            }
            $content = $zip->getFromIndex($i);
            if ($content !== false) {
                $pkg->entries[$name] = $content;
            }
        }

        $zip->close();
        @unlink($tmpFile);
        return $pkg;
    }

    /**
     * @param array<string, string> $entries
     * @param array<string, bool> $directories
     */
    private static function writeWithZipArchive(array $entries, array $directories): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'sitout_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Gagal membuat file sementara untuk men-generate .docx.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new \RuntimeException('Gagal menginisialisasi arsip .docx.');
        }

        foreach (array_keys($directories) as $dir) {
            $zip->addEmptyDir(rtrim($dir, '/'));
        }
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
        $result = file_get_contents($tmpFile);
        @unlink($tmpFile);

        if ($result === false) {
            throw new \RuntimeException('Gagal membaca hasil arsip .docx.');
        }
        return $result;
    }

    private static function readWithPurePhpZip(string $binary): self
    {
        $eocdPos = strrpos($binary, "\x50\x4b\x05\x06");
        if ($eocdPos === false || strlen($binary) < $eocdPos + 22) {
            throw new \RuntimeException('File .docx tidak valid (EOCD header ZIP tidak ditemukan).');
        }

        $eocd = unpack(
            'vdisk/vcdDisk/vdiskEntries/vtotalEntries/VcdSize/VcdOffset/vcommentLen',
            substr($binary, $eocdPos + 4, 18)
        );
        if (!$eocd) {
            throw new \RuntimeException('Gagal mem-parsing End of Central Directory pada .docx.');
        }

        $pkg = new self();
        $pos = (int) $eocd['cdOffset'];
        $totalEntries = (int) $eocd['totalEntries'];
        $binaryLen = strlen($binary);

        for ($i = 0; $i < $totalEntries; $i++) {
            if ($pos + 46 > $binaryLen || substr($binary, $pos, 4) !== "\x50\x4b\x01\x02") {
                throw new \RuntimeException('Struktur Central Directory ZIP pada .docx tidak valid.');
            }

            $cd = unpack(
                'vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vintAttr/VextAttr/VlocalOffset',
                substr($binary, $pos + 4, 42)
            );
            if (!$cd) {
                throw new \RuntimeException('Gagal membaca entri Central Directory pada .docx.');
            }

            $nameLen = (int) $cd['nameLen'];
            $extraLen = (int) $cd['extraLen'];
            $commentLen = (int) $cd['commentLen'];
            $name = substr($binary, $pos + 46, $nameLen);
            $pos += 46 + $nameLen + $extraLen + $commentLen;

            if (str_ends_with($name, '/')) {
                $pkg->directories[$name] = true;
                continue;
            }

            $lfhOffset = (int) $cd['localOffset'];
            if ($lfhOffset + 30 > $binaryLen || substr($binary, $lfhOffset, 4) !== "\x50\x4b\x03\x04") {
                throw new \RuntimeException("Local File Header tidak valid untuk entri: {$name}");
            }

            $lfh = unpack('vnameLen/vextraLen', substr($binary, $lfhOffset + 26, 4));
            if (!$lfh) {
                throw new \RuntimeException("Gagal membaca panjang header entri: {$name}");
            }

            $dataStart = $lfhOffset + 30 + (int) $lfh['nameLen'] + (int) $lfh['extraLen'];
            $compSize = (int) $cd['compSize'];
            $compressed = substr($binary, $dataStart, $compSize);

            $method = (int) $cd['method'];
            if ($method === 0) {
                $pkg->entries[$name] = $compressed;
            } elseif ($method === 8) {
                $inflated = $compSize === 0 ? '' : @gzinflate($compressed);
                if ($inflated === false) {
                    throw new \RuntimeException("Gagal mendekompresi entri XML: {$name}");
                }
                $pkg->entries[$name] = $inflated;
            } else {
                throw new \RuntimeException("Metode kompresi ZIP ({$method}) tidak didukung untuk {$name}.");
            }
        }

        return $pkg;
    }

    /**
     * @param array<string, string> $entries
     * @param array<string, bool> $directories
     */
    private static function writeWithPurePhpZip(array $entries, array $directories): string
    {
        $localOutput = '';
        $centralDir = '';
        $count = 0;

        foreach (array_keys($directories) as $dirName) {
            $dirName = rtrim($dirName, '/') . '/';
            $offset = strlen($localOutput);
            $nameLen = strlen($dirName);

            $localOutput .= "\x50\x4b\x03\x04" . pack('vvvvvVVVvv', 20, 0, 0, 0, 0, 0, 0, 0, $nameLen, 0) . $dirName;
            $centralDir .= "\x50\x4b\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 0, 0, 0, 0, 0, 0, $nameLen, 0, 0, 0, 0, 16, $offset) . $dirName;
            $count++;
        }

        foreach ($entries as $name => $rawData) {
            $offset = strlen($localOutput);
            $crc = crc32($rawData);
            $uncompSize = strlen($rawData);
            $deflated = $uncompSize > 0 ? gzdeflate($rawData, 6) : '';

            if ($deflated !== false && strlen($deflated) < $uncompSize) {
                $method = 8;
                $payload = $deflated;
            } else {
                $method = 0;
                $payload = $rawData;
            }

            $compSize = strlen($payload);
            $nameLen = strlen($name);

            $localOutput .= "\x50\x4b\x03\x04"
                . pack('vvvvvVVVvv', 20, 0, $method, 0, 0, $crc, $compSize, $uncompSize, $nameLen, 0)
                . $name
                . $payload;

            $centralDir .= "\x50\x4b\x01\x02"
                . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, $method, 0, 0, $crc, $compSize, $uncompSize, $nameLen, 0, 0, 0, 0, 0, $offset)
                . $name;

            $count++;
        }

        $cdOffset = strlen($localOutput);
        $cdSize = strlen($centralDir);
        $eocd = "\x50\x4b\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, $cdSize, $cdOffset, 0);

        return $localOutput . $centralDir . $eocd;
    }
}
