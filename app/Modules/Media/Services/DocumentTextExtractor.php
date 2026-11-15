<?php

namespace App\Modules\Media\Services;

use RuntimeException;
use ZipArchive;

/**
 * Extracts text from uploaded CV documents (PDF and DOCX) so ContentGuard can
 * screen them for contact details before they are marked ready (SAF02, DEC18).
 */
class DocumentTextExtractor
{
    public function extract(string $bytes): string
    {
        if (str_starts_with($bytes, '%PDF-')) {
            return mb_scrub($this->extractPdf($bytes), 'UTF-8');
        }

        if (str_starts_with($bytes, "PK\x03\x04")) {
            return mb_scrub($this->extractDocx($bytes), 'UTF-8');
        }

        throw new RuntimeException('unreadable_document');
    }

    private function extractPdf(string $bytes): string
    {
        $chunks = [];

        // Extract top-level PDF info dictionary strings (e.g. /Title, /Subject)
        if (preg_match_all('#/(?:Title|Subject|Author|Keywords)\s*\(((?:\\\\.|[^\\\\()])*)\)#s', $bytes, $infoMatches)) {
            foreach ($infoMatches[1] as $literal) {
                $chunks[] = $this->decodePdfLiteral($literal);
            }
        }

        if (preg_match_all('/(<<.*?>>)?\s*stream\r?\n(.*?)\r?\nendstream/s', $bytes, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $dict = $match[1] ?? '';
                $rawStream = $match[2];

                // Skip embedded binary font or image streams
                if (preg_match('#/(?:FontFile\d*|Subtype\s*/(?:Image|TrueType|CIDFontType\d*)|Length1)\b#i', $dict)) {
                    continue;
                }

                $decoded = @gzuncompress($rawStream);
                if ($decoded === false) {
                    $decoded = @gzinflate($rawStream);
                }

                $content = is_string($decoded) ? $decoded : $rawStream;
                $chunks[] = $this->extractPdfStrings($content);
            }
        } else {
            $chunks[] = $this->extractPdfStrings($bytes);
        }

        return trim(implode("\n", array_filter($chunks)));
    }

    private function extractPdfStrings(string $content): string
    {
        $parts = [];

        // Join kerning-split strings inside [...] TJ arrays into whole words
        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $content, $tjArrays)) {
            foreach ($tjArrays[1] as $tjBody) {
                if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $tjBody, $segMatches)) {
                    $joined = '';
                    foreach ($segMatches[1] as $seg) {
                        $joined .= $this->decodePdfLiteral($seg);
                    }
                    if ($joined !== '') {
                        $parts[] = $joined;
                    }
                }
            }
        }

        // Parenthesised PDF text strings: (Ada Okafor) or UTF-16BE (\x00A\x00d\x00a)
        if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $content, $matches)) {
            foreach ($matches[1] as $literal) {
                $decoded = $this->decodePdfLiteral($literal);
                if ($decoded !== '') {
                    $parts[] = $decoded;
                }
            }
        }

        // Hex-encoded PDF text strings: <416461> or UTF-16BE <FEFF...>
        if (preg_match_all('/<([0-9A-Fa-f]{4,})>/', $content, $hexMatches)) {
            foreach ($hexMatches[1] as $hex) {
                if (strlen($hex) % 2 !== 0) {
                    $hex .= '0';
                }
                $bin = @hex2bin($hex);
                if (! is_string($bin)) {
                    continue;
                }
                if (str_starts_with($bin, "\xFE\xFF")) {
                    $parts[] = (string) @mb_convert_encoding(substr($bin, 2), 'UTF-8', 'UTF-16BE');
                } elseif (str_contains($bin, "\x00") && strlen($bin) % 2 === 0) {
                    $parts[] = (string) @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
                } else {
                    $parts[] = preg_replace('/[^\x20-\x7E\r\n\t]/', ' ', $bin) ?? '';
                }
            }
        }

        return implode(' ', $parts);
    }

    private function decodePdfLiteral(string $literal): string
    {
        $unescaped = preg_replace_callback(
            '/\\\\([0-7]{1,3}|[nrtbf()\\\\]|.)/s',
            static function (array $m): string {
                $seq = $m[1];
                if (preg_match('/^[0-7]{1,3}$/', $seq)) {
                    return chr(octdec($seq));
                }

                return match ($seq) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'b' => "\x08",
                    'f' => "\x0C",
                    '(' => '(',
                    ')' => ')',
                    '\\' => '\\',
                    default => $seq,
                };
            },
            $literal,
        ) ?? $literal;

        if (str_starts_with($unescaped, "\xFE\xFF")) {
            return (string) @mb_convert_encoding(substr($unescaped, 2), 'UTF-8', 'UTF-16BE');
        }

        if (str_contains($unescaped, "\x00")) {
            if (strlen($unescaped) % 2 === 0) {
                $utf8 = @mb_convert_encoding($unescaped, 'UTF-8', 'UTF-16BE');
                if (is_string($utf8) && $utf8 !== '') {
                    return $utf8;
                }
            }

            return str_replace("\x00", '', $unescaped);
        }

        return $unescaped;
    }

    private function extractDocx(string $bytes): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'whyme_docx_');
        if ($tmpFile === false) {
            throw new RuntimeException('unreadable_document');
        }

        file_put_contents($tmpFile, $bytes);

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmpFile) !== true) {
                throw new RuntimeException('unreadable_document');
            }

            $documentXml = $zip->getFromName('word/document.xml');
            if (! is_string($documentXml)) {
                $zip->close();

                throw new RuntimeException('unreadable_document');
            }

            $xmlParts = [$documentXml];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/(?:header|footer)\d*\.xml$#', $name)) {
                    $part = $zip->getFromIndex($i);
                    if (is_string($part)) {
                        $xmlParts[] = $part;
                    }
                }
            }

            $zip->close();

            $texts = [];
            foreach ($xmlParts as $xml) {
                $spaced = str_replace(['</w:p>', '</w:tr>', '<w:br/>', '<w:tab/>'], ["\n", "\n", "\n", ' '], $xml);
                $texts[] = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }

            return trim(implode("\n", $texts));
        } finally {
            @unlink($tmpFile);
        }
    }
}
