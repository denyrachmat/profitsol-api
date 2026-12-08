<?php

namespace App\Imports\STXI\BIM;

use Spatie\PdfToText\Pdf;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Converts a Circular TEN PDF into rows that ImportCircularTen can consume.
 *
 * Two layouts are supported:
 *  - standard : 1.Applicable / 2.Contents / 3.Issued|Revised documents
 *  - tag      : <Applicable> / <Contents> / <Documents>
 *
 * The rows are deliberately shaped like spreadsheet rows so the existing
 * model/content parsing in ImportCircularTen is reused unchanged.
 */
class CircularTenPdfReader
{
    private ?string $binary;

    public function __construct(?string $binary = null)
    {
        $this->binary = $binary ?: config('services.pdftotext.binary');
    }

    public function extractText(string $pdfPath): string
    {
        $binary = $this->binary ?: (new ExecutableFinder())->find('pdftotext');

        try {
            // Xpdf supports -table; it keeps columns aligned.
            $text = Pdf::getText($pdfPath, $binary, ['table'], 120);
        } catch (\Throwable $e) {
            // Poppler has no -table option; fall back to -layout.
            $text = Pdf::getText($pdfPath, $binary, ['layout'], 120);
        }

        return str_replace(
            ["\r\n", "\r", "\f", "\xC2\xA0"],
            ["\n", "\n", "\n", ' '],
            $text
        );
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function rowsFromFile(string $pdfPath): array
    {
        return $this->rowsFromText($this->extractText($pdfPath));
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function rowsFromText(string $text): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $lines[] = rtrim($line);
        }

        return $this->hasTagTemplate($text)
            ? $this->parseTag($lines)
            : $this->parseStandard($lines);
    }

    private function hasTagTemplate(string $text): bool
    {
        return str_contains($text, '<Applicable>') || str_contains($text, '<Contents>');
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function parseStandard(array $lines): array
    {
        $rows = [];

        $appStart = $this->findSection($lines, '/^\s*\d*\.?\s*Applicable\b/i');
        $conStart = $this->findSection($lines, '/^\s*\d*\.?\s*Cont/i');
        $revStart = $this->findSection($lines, '/^\s*\d*\.?\s*(Issued|Revised)\b/i');

        if ($appStart === null && $conStart === null) {
            return $rows;
        }

        if ($appStart !== null) {
            $rows[] = ['1.Applicable'];
            // Synthetic header so the first data row is never skipped even
            // when the PDF has no header line.
            $rows[] = ['Filing No.', 'Spec.', 'Assy No.'];

            $lastRow = null;
            $end = $conStart ?? $revStart ?? count($lines);

            for ($i = $appStart + 1; $i < $end; $i++) {
                $line = $lines[$i];
                $trim = trim($line);

                if ($trim === '' || $this->isFooter($trim)) {
                    continue;
                }

                if (preg_match('/Filing\s*No|Assy\b|Spec\./i', $trim)
                    && !preg_match('/\d{6,8}\s*-\s*(?:\d{1,3}|\*\*)\s*$/', $trim)
                    && !preg_match('/^\s*\d{3,4}\s*[A-Za-z]?\s+/', $line)) {
                    continue;
                }

                $rest = $trim;
                $item = '';

                if (preg_match('/(\d{6,8}\s*-\s*(?:\d{1,3}|\*\*))\s*$/', $rest, $im)) {
                    $item = trim($im[1]);
                    $rest = trim(substr($rest, 0, -strlen($im[0])));
                } elseif (preg_match('/(\d{6,8})\s*$/', $rest, $im)) {
                    $item = trim($im[1]);
                    $rest = trim(substr($rest, 0, -strlen($im[0])));
                }

                if ($item !== '') {
                    if (preg_match('/^(\d{3,4}\s*[A-Za-z]?)\s+(.*)$/', $rest, $m)) {
                        $name = preg_replace('/\s+/', ' ', trim($m[1]));
                        $spec = preg_replace('/\s+/', ' ', trim($m[2]));
                    } else {
                        $cells = $this->splitColumns($rest, 2);
                        $name = $cells[0] ?? '';
                        $spec = count($cells) > 1
                            ? preg_replace('/\s+/', ' ', implode(' ', array_slice($cells, 1)))
                            : '';
                    }

                    $rows[] = [$name, $spec, $item];
                    $lastRow = count($rows) - 1;
                } else {
                    $spec = preg_replace('/\s+/', ' ', $trim);
                    if ($lastRow !== null && isset($rows[$lastRow][1])) {
                        // Wrapped Spec. cell (the PDF splits it over several lines).
                        $rows[$lastRow][1] = trim($rows[$lastRow][1] . ' ' . $spec);
                    } else {
                        // Applicable section with only model codes (no Filing No.).
                        $rows[] = [$spec, '', ''];
                        $lastRow = count($rows) - 1;
                    }
                }
            }
        }

        if ($conStart !== null) {
            $rows[] = [];
            $rows[] = ['2.Contents'];
            $end = $revStart ?? count($lines);

            for ($i = $conStart + 1; $i < $end; $i++) {
                $trim = trim($lines[$i]);
                if ($trim === '' || $this->isFooter($trim)) {
                    continue;
                }
                $rows[] = $this->splitColumns($lines[$i], 2);
            }

            $rows[] = [];
        }

        if ($revStart !== null) {
            $label = stripos($lines[$revStart], 'issued') !== false
                ? '3.Issued documents'
                : '3.Revised documents';
            $rows[] = [$label];

            for ($i = $revStart + 1; $i < count($lines); $i++) {
                $trim = trim($lines[$i]);
                if ($trim === '' || $this->isFooter($trim)) {
                    continue;
                }
                $rows[] = $this->splitColumns($lines[$i], 2);
            }
        }

        $rows[] = [];

        return $rows;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function parseTag(array $lines): array
    {
        $rows = [];
        $mode = null;

        foreach ($lines as $line) {
            $trim = trim($line);

            if ($trim === '') {
                continue;
            }

            if (stripos($trim, '<Applicable>') === 0) {
                $rows[] = ['<Applicable>'];
                $mode = 'applicable';
                continue;
            }

            if (stripos($trim, '<Contents>') === 0) {
                $rows[] = [];
                $rows[] = ['<Contents>'];
                $mode = 'contents';
                continue;
            }

            if (stripos($trim, '<Documents>') === 0) {
                $rows[] = [];
                $rows[] = ['<Documents>'];
                $mode = 'documents';
                continue;
            }

            if ($this->isFooter($trim)) {
                continue;
            }

            if ($mode === 'applicable') {
                if (str_contains($trim, ':')) {
                    [$key, $value] = explode(':', $trim, 2);
                    $rows[] = [trim($key), trim($value)];
                } else {
                    $cells = $this->splitColumns($line, 2);
                    if (count($cells) >= 2) {
                        $rows[] = $cells;
                    } elseif (!empty($rows)) {
                        $last = count($rows) - 1;
                        $lastKey = count($rows[$last]) - 1;
                        $rows[$last][$lastKey] = trim($rows[$last][$lastKey] . ' ' . $trim);
                    } else {
                        $rows[] = [$trim];
                    }
                }
                continue;
            }

            if ($mode === 'contents' || $mode === 'documents') {
                $rows[] = $this->splitColumns($line, 2);
            }
        }

        $rows[] = [];

        return $rows;
    }

    private function findSection(array $lines, string $pattern): ?int
    {
        foreach ($lines as $i => $line) {
            if (preg_match($pattern, $line)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function splitColumns(string $line, int $minGap = 2): array
    {
        $cells = preg_split('/\s{' . $minGap . ',}/', trim($line)) ?: [];

        return array_values(array_filter(
            array_map('trim', $cells),
            fn($value) => $value !== ''
        ));
    }

    private function isFooter(string $line): bool
    {
        return (bool) preg_match('/Confidential|Scope of disclosure|Page\s+\d+\s*\/\s*\d+/i', $line);
    }
}
