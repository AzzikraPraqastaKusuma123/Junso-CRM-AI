<?php

namespace App\Services\AndroidApp;

use RuntimeException;
use ZipArchive;

/**
 * Membaca nama paket, versionCode, dan versionName dari AndroidManifest.xml biner di dalam APK,
 * supaya Admin cukup mengunggah file APK tanpa mengetik nomor versi.
 */
class ApkManifestReader
{
    private const CHUNK_STRING_POOL = 0x0001;

    private const CHUNK_RESOURCE_MAP = 0x0180;

    private const CHUNK_START_ELEMENT = 0x0102;

    private const ATTR_VERSION_CODE = 0x0101021B;

    private const ATTR_VERSION_NAME = 0x0101021C;

    private const TYPE_STRING = 0x03;

    /**
     * @return array{package: string, version_code: int, version_name: string}
     */
    public function read(string $apkPath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($apkPath) !== true) {
            throw new RuntimeException('File bukan APK yang valid.');
        }
        $xml = $zip->getFromName('AndroidManifest.xml');
        $zip->close();

        if (! is_string($xml) || strlen($xml) < 8) {
            throw new RuntimeException('AndroidManifest.xml tidak ditemukan di dalam APK.');
        }

        return $this->parse($xml);
    }

    /**
     * @return array{package: string, version_code: int, version_name: string}
     */
    public function parse(string $xml): array
    {
        $length = strlen($xml);
        $strings = [];
        $resourceIds = [];
        $offset = $this->u16($xml, 2); // Lewati kepala file XML.

        while ($offset + 8 <= $length) {
            $type = $this->u16($xml, $offset);
            $headerSize = $this->u16($xml, $offset + 2);
            $size = $this->u32($xml, $offset + 4);
            if ($size < 8 || $offset + $size > $length) {
                break;
            }

            if ($type === self::CHUNK_STRING_POOL) {
                $strings = $this->readStringPool($xml, $offset);
            } elseif ($type === self::CHUNK_RESOURCE_MAP) {
                for ($i = $offset + $headerSize; $i + 4 <= $offset + $size; $i += 4) {
                    $resourceIds[] = $this->u32($xml, $i);
                }
            } elseif ($type === self::CHUNK_START_ELEMENT) {
                $nameIndex = $this->u32($xml, $offset + 20);
                if (($strings[$nameIndex] ?? null) === 'manifest') {
                    return $this->readManifestAttributes($xml, $offset, $headerSize, $strings, $resourceIds);
                }
            }

            $offset += $size;
        }

        throw new RuntimeException('Bagian manifest tidak ditemukan di APK.');
    }

    /**
     * @param  list<string>  $strings
     * @param  list<int>  $resourceIds
     * @return array{package: string, version_code: int, version_name: string}
     */
    private function readManifestAttributes(string $xml, int $offset, int $headerSize, array $strings, array $resourceIds): array
    {
        $base = $offset + $headerSize;
        $attributeStart = $this->u16($xml, $base + 8);
        $attributeSize = $this->u16($xml, $base + 10) ?: 20;
        $attributeCount = $this->u16($xml, $base + 12);

        $result = ['package' => '', 'version_code' => 0, 'version_name' => ''];
        for ($i = 0; $i < $attributeCount; $i++) {
            $at = $base + $attributeStart + $i * $attributeSize;
            $nameIndex = $this->u32($xml, $at + 4);
            $rawIndex = $this->u32($xml, $at + 8);
            $dataType = ord($xml[$at + 15]);
            $data = $this->u32($xml, $at + 16);

            $name = $strings[$nameIndex] ?? '';
            $resourceId = $resourceIds[$nameIndex] ?? 0;
            $stringValue = $rawIndex !== 0xFFFFFFFF ? ($strings[$rawIndex] ?? '') : ($dataType === self::TYPE_STRING ? ($strings[$data] ?? '') : '');

            if ($name === 'package') {
                $result['package'] = $stringValue;
            } elseif ($resourceId === self::ATTR_VERSION_CODE || $name === 'versionCode') {
                $result['version_code'] = $stringValue !== '' ? (int) $stringValue : $data;
            } elseif ($resourceId === self::ATTR_VERSION_NAME || $name === 'versionName') {
                $result['version_name'] = $stringValue;
            }
        }

        if ($result['package'] === '' || $result['version_code'] <= 0) {
            throw new RuntimeException('Nama paket atau versionCode tidak terbaca dari APK.');
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function readStringPool(string $xml, int $offset): array
    {
        $count = $this->u32($xml, $offset + 8);
        $flags = $this->u32($xml, $offset + 16);
        $stringsStart = $this->u32($xml, $offset + 20);
        $isUtf8 = ($flags & 0x100) !== 0;
        $headerSize = $this->u16($xml, $offset + 2);

        $strings = [];
        for ($i = 0; $i < $count; $i++) {
            $pos = $offset + $stringsStart + $this->u32($xml, $offset + $headerSize + $i * 4);
            if ($isUtf8) {
                $pos += (ord($xml[$pos]) & 0x80) ? 2 : 1; // panjang dalam UTF-16, tidak dipakai
                $len = ord($xml[$pos]);
                if ($len & 0x80) {
                    $len = (($len & 0x7F) << 8) | ord($xml[$pos + 1]);
                    $pos += 2;
                } else {
                    $pos += 1;
                }
                $strings[] = substr($xml, $pos, $len);
            } else {
                $len = $this->u16($xml, $pos);
                if ($len & 0x8000) {
                    $len = (($len & 0x7FFF) << 16) | $this->u16($xml, $pos + 2);
                    $pos += 4;
                } else {
                    $pos += 2;
                }
                $strings[] = (string) mb_convert_encoding(substr($xml, $pos, $len * 2), 'UTF-8', 'UTF-16LE');
            }
        }

        return $strings;
    }

    private function u16(string $s, int $o): int
    {
        return unpack('v', substr($s, $o, 2))[1];
    }

    private function u32(string $s, int $o): int
    {
        return unpack('V', substr($s, $o, 4))[1];
    }
}
