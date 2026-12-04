<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\ExcelArtifactCombiner;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

class ExcelArtifactCombinerTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->files = [];
        parent::tearDown();
    }

    public function test_merges_sheets_with_same_title_into_one_sheet_with_union_headers(): void
    {
        $first = $this->excelFile('Delivery Report', ['Item', 'Date A'], [['A', '1']]);
        $second = $this->excelFile('Delivery Report', ['Item', 'Date B'], [['B', '2']]);
        $output = $this->tempPath('combined');

        $sheetCount = (new ExcelArtifactCombiner())->merge([$first, $second], $output);

        $this->assertSame(1, $sheetCount);

        $result = IOFactory::load($output);
        $sheets = $result->getAllSheets();

        $this->assertCount(1, $sheets);
        $this->assertSame('Delivery Report', $sheets[0]->getTitle());
        $this->assertSame('Delivery Report', $sheets[0]->getCell('A1')->getValue());
        $this->assertSame('Item', $sheets[0]->getCell('A2')->getValue());
        $this->assertSame('Date A', $sheets[0]->getCell('B2')->getValue());
        $this->assertSame('Date B', $sheets[0]->getCell('C2')->getValue());
        $this->assertSame('A', $sheets[0]->getCell('A3')->getValue());
        $this->assertSame('1', (string) $sheets[0]->getCell('B3')->getValue());
        $this->assertSame('B', $sheets[0]->getCell('A4')->getValue());
        $this->assertSame('2', (string) $sheets[0]->getCell('C4')->getValue());

        $result->disconnectWorksheets();
    }

    public function test_keeps_different_titles_on_separate_sheets(): void
    {
        $first = $this->excelFile('Report A', ['Item'], [['first']]);
        $second = $this->excelFile('Report B', ['Item'], [['second']]);
        $output = $this->tempPath('combined');

        $sheetCount = (new ExcelArtifactCombiner())->merge([$first, $second], $output);

        $this->assertSame(2, $sheetCount);

        $result = IOFactory::load($output);
        $sheets = $result->getAllSheets();

        $this->assertCount(2, $sheets);
        $this->assertSame('Report A', $sheets[0]->getTitle());
        $this->assertSame('Report B', $sheets[1]->getTitle());
        $this->assertSame('first', $sheets[0]->getCell('A3')->getValue());
        $this->assertSame('second', $sheets[1]->getCell('A3')->getValue());

        $result->disconnectWorksheets();
    }

    private function excelFile(string $title, array $headers, array $rows): string
    {
        $path = $this->tempPath('source');
        $workbook = new Spreadsheet();
        $sheet = $workbook->getActiveSheet();
        $sheet->setCellValue('A1', $title);
        $sheet->fromArray($headers, null, 'A2');
        $sheet->fromArray($rows, null, 'A3');
        (new Xlsx($workbook))->save($path);
        $workbook->disconnectWorksheets();

        return $path;
    }

    private function tempPath(string $prefix): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . uniqid('', true) . '.xlsx';
        $this->files[] = $path;

        return $path;
    }
}
