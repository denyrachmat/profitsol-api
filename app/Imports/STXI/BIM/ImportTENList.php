<?php

namespace App\Imports\STXI\BIM;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\RegistersEventListeners;
use Maatwebsite\Excel\Events\BeforeSheet;
use Maatwebsite\Excel\Events\AfterSheet;

use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStartRow;

use App\Imports\STXI\BIM\ImportTENListByYear;
use App\Models\STXI\BIM\CircularTenList;
use App\Models\STXI\BIM\CircularTenListModelDet;

class ImportTENList implements ToModel, WithEvents, WithStartRow, WithMultipleSheets
{
    use Importable, RegistersEventListeners;

    public $data, $year, $sheetPos, $storedData;
    public function __construct($year, $sheetPos, $storedData = []) {
        $this->year = $year;
        $this->sheetsKeys = [];
        $this->sheetPos = $sheetPos;
        $this->storedData = $storedData;

        // PhpSpreadsheet holds the whole workbook in memory; this must happen
        // before the reader starts (the old per-row ini_set was too late).
        @ini_set('memory_limit', env('TEN_LIST_MEMORY_LIMIT', '1024M'));
    }

    public function sheets(): array
    {
        return [
            $this->sheetPos => $this,
            // 1 => new ImportTENListByYear
        ];
    }

    /**
     * @return int
     */
    public function startRow(): int
    {
        return 3;
    }

    private function excelDateOrNull($value): ?string
    {
        if (!is_numeric($value)) {
            return null;
        }

        try {
            $date = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($value);
        } catch (\Throwable $exception) {
            return null;
        }

        $year = (int) $date->format('Y');
        return $year >= 1 && $year <= 9999 ? $date->format('Y-m-d') : null;
    }

    /**
    * @param Collection $collection
    */
    public function model(Array $row)
    {
        // logger(json_encode($row));
        // if(!array_filter($row)) {
        //     return null;
        //  }

        if (
            !empty($row[3]) && !empty($row[4]) && !empty($row[5])
            // && (
            //     (substr($row[3],0,3) === 'TEN' && substr($row[2],0,3) === 'TEN') ||
            //     (substr($row[3],0,3) === 'N06' && substr($row[2],0,3) === 'N06') ||
            //     (substr($row[3],0,3) === 'N06' && substr($row[2],0,3) === 'TEN')
            // )
        ) {
            logger([$row[2],$row[3]]);
            $insert = CircularTenList::updateOrCreate([
                'CTT_SECTENNO' => $row[5],
                'CTT_IEITENNO' => $row[4],
            ],[
                'CTT_SUBJECT' => $row[7],
                'CTT_SECTENNO' => $row[5],
                'CTT_IEITENNO' => $row[4],
                'CTT_EMLDT' => $this->excelDateOrNull($row[3] ?? null),
                'CTT_EXCUPDT' => $this->excelDateOrNull($row[14] ?? null),
                'CTT_ITMUPDT' => $this->excelDateOrNull($row[15] ?? null),
                'CTT_BOMUPDT' => $this->excelDateOrNull($row[16] ?? null),
            ]);

            $this->storedData = $insert;

            if ($this->storedData->CTT_IEITENNO == $row[4] || (empty($row[4]) && !empty($row[13]))) {
                CircularTenListModelDet::updateOrCreate([
                    'CTT_ID' => $this->storedData->id,
                    'CTID_ITEMCDNEW' => (string)($row[13] ?? ''),
                ], [
                    'CTT_ID' => $this->storedData->id,
                    'CTID_ITEMCDOLD' => (string)($row[12] ?? ''),
                    'CTID_ITEMCDNEW' => (string)($row[13] ?? ''),
                ]);
            }

            // CircularTenListModelDet
        } else {
            if (!($this->storedData instanceof CircularTenList)) {
                return null;
            }

            if ($this->storedData->CTT_IEITENNO == $row[4] || (empty($row[4]) && !empty($row[13]))) {
                CircularTenListModelDet::updateOrCreate([
                    'CTT_ID' => $this->storedData->id,
                    'CTID_ITEMCDNEW' => (string)($row[13] ?? ''),
                ], [
                    'CTT_ID' => $this->storedData->id,
                    'CTID_ITEMCDOLD' => (string)($row[12] ?? ''),
                    'CTID_ITEMCDNEW' => (string)($row[13] ?? ''),
                ]);
            } else {
                return $this->storedData;
            }
        }
    }

    // public static function afterSheet(AfterSheet $event) {
    //     logger($event->getReader());
    // }
}
