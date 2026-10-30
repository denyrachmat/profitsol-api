<?php

namespace App\Jobs\STXI\PC;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use App\Models\PSI\ENG\BOMSTX_TBL;
use App\Models\STXI\PC\BPSM_MSTR;

class syncBOMToPSIQueue implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;
    public $backoff = [10, 30, 60, 120];
    public $timeout = 300;

    public $data, $runTime;
    /**
     * Create a new job instance.
     */
    public function __construct($data, $runTime)
    {
        $this->data = $data;
        $this->runTime = $runTime;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        @set_time_limit(0);

        $cekData = BOMSTX_TBL::NoLock()
            ->where('MODEL_CODE', trim($this->data['MODEL CODE']))
            ->where('REVISION', trim($this->data['REVISION']))
            ->where('MAIN_PART_CODE', trim($this->data['MAIN PART CODE']))
            // ->where('MAIN_SPTNO', $this->data['MAIN SPTNO'])
            // ->where('MS_NO', $this->data['MS NO'])
            // ->where('IEI_TEN_NO', $this->data['IEI TEN NO'])
            ->first();

        if ($this->data['MAIN PART CODE'] == 'L630PNL_WS') {
            logger('cek apakah item L630PNL_WS muncul');
            logger($cekData);
        }

        if (!empty($cekData)) {
            // $cekDoubleData = BOMSTX_TBL::NoLock()
            //     ->where('MODEL_CODE', trim($this->data['MODEL CODE']))
            //     ->where('REVISION', trim($this->data['REVISION']))
            //     ->where('MAIN_PART_CODE', trim($this->data['MAIN PART CODE']))
            //     ->where('TEN_UPDATE_DATE', $this->data['TEN_UPDATE_DATE'])
            //     ->count();

            $bomSTXonPSI = BOMSTX_TBL::where('MODEL_CODE', trim($this->data['MODEL CODE']))
                ->where('REVISION', trim($this->data['REVISION']))
                ->where('MAIN_PART_CODE', trim($this->data['MAIN PART CODE']))
                // ->where('MAIN_SPTNO', $this->data['MAIN SPTNO'])
                // ->where('MS_NO', $this->data['MS NO'])
                ->update([
                    'MODEL_CODE' => $this->data['MODEL CODE'],
                    'MODEL_DESC' => $this->data['MODEL DESC'],
                    'REVISION' => $this->data['REVISION'],
                    'MAIN_PART_CODE' => $this->data['MAIN PART CODE'],
                    'MAIN_SPTNO' => $this->data['MAIN SPTNO'],
                    'MAIN_MAKERNM' => $this->data['MAIN MAKERNM'],
                    'MS_NO' => $this->data['MS NO'],
                    'MODEL_QTY' => $this->data['MODEL QTY'],
                    'PART_QTY' => $this->data['PART QTY'],
                    'MAIN_PA_PERCENT' => $this->data['MAIN PA%'],
                    'PO_FAILURE' => $this->data['PO FAILURE'],
                    'KO_FAILURE' => $this->data['KO FAILURE'],
                    'DETAIL_REMARK' => $this->data['DETAIL REMARK'],
                    'CONSIDER_PO_MRP' => $this->data['CONSIDER PO MRP'],
                    'CONSIDER_KO_MRP' => $this->data['CONSIDER KO MRP'],
                    'PROCESS_CODE' => $this->data['PROCESS CODE'],
                    'EPSON_ORG_PART' => $this->data['EPSON ORG PART'],
                    'EPSON_SPTNO' => $this->data['EPSON SPTNO'],
                    'EPSON_MAKERNM' => $this->data['EPSON MAKERNM'],
                    'BOM_REMARK' => $this->data['BOM REMARK'],
                    'SUB' => $this->data['SUB'],
                    'SUB_SPTNO' => $this->data['SUB SPTNO'],
                    'SUB_MAKERNM' => $this->data['SUB MAKERNM'],
                    'SUB_PA_PERCENT' => $this->data['SUB PA%'],
                    'SUB1' => $this->data['SUB1'],
                    'SUB1_SPTNO' => $this->data['SUB1 SPTNO'],
                    'SUB2' => '',
                    'SUB2_SPTNO' => $this->data['SUB2 SPTNO'],
                    'IEI_TEN_NO' => trim($this->data['IEI TEN NO']) == '' ? 'N/A' : trim($this->data['IEI TEN NO']),
                    'SEC_TEN_NO' => $this->data['SEC TEN NO'],
                    'TEN_RECEIVE_DATE' => $this->data['TEN RECEIVE DATE'],
                    'CHANGE_OVERVIEW' => $this->data['CHANGE OVERVIEW'],
                    'TEN_UPDATE_DATE' => $this->data['TEN_UPDATE_DATE'],
                    'UPDDT' => date('Y-m-d H:i:s')
                ]);

            BPSM_MSTR::updateOrCreate([
                'BPSM_ITMCD' => $this->data['MAIN PART CODE'],
                'BPSM_MDLCD' => $this->data['MODEL CODE'],
                'BPSM_REV' => $this->data['REVISION'],
            ], [
                'BPSM_ITMCD' => $this->data['MAIN PART CODE'],
                'BPSM_MDLCD' => $this->data['MODEL CODE'],
                'BPSM_REV' => $this->data['REVISION'],
                'BPSM_STAT' => 2,
                'BPSM_REMARKS' => 'BOM Was updated !',
                'BPSM_RUNTIME' => $this->runTime,
            ]);
        } else {
            $bomSTXonPSI = BOMSTX_TBL::NoLock()->create([
                'MODEL_CODE' => $this->data['MODEL CODE'],
                'MODEL_DESC' => $this->data['MODEL DESC'],
                'REVISION' => $this->data['REVISION'],
                'MAIN_PART_CODE' => $this->data['MAIN PART CODE'],
                'MAIN_SPTNO' => $this->data['MAIN SPTNO'],
                'MAIN_MAKERNM' => $this->data['MAIN MAKERNM'],
                'MS_NO' => $this->data['MS NO'],
                'MODEL_QTY' => $this->data['MODEL QTY'],
                'PART_QTY' => $this->data['PART QTY'],
                'MAIN_PA_PERCENT' => $this->data['MAIN PA%'],
                'PO_FAILURE' => $this->data['PO FAILURE'],
                'KO_FAILURE' => $this->data['KO FAILURE'],
                'DETAIL_REMARK' => $this->data['DETAIL REMARK'],
                'CONSIDER_PO_MRP' => $this->data['CONSIDER PO MRP'],
                'CONSIDER_KO_MRP' => $this->data['CONSIDER KO MRP'],
                'PROCESS_CODE' => $this->data['PROCESS CODE'],
                'EPSON_ORG_PART' => $this->data['EPSON ORG PART'],
                'EPSON_SPTNO' => $this->data['EPSON SPTNO'],
                'EPSON_MAKERNM' => $this->data['EPSON MAKERNM'],
                'BOM_REMARK' => $this->data['BOM REMARK'],
                'SUB' => $this->data['SUB'],
                'SUB_SPTNO' => $this->data['SUB SPTNO'],
                'SUB_MAKERNM' => $this->data['SUB MAKERNM'],
                'SUB_PA_PERCENT' => $this->data['SUB PA%'],
                'SUB1' => $this->data['SUB1'],
                'SUB1_SPTNO' => $this->data['SUB1 SPTNO'],
                'SUB2' => $this->data[''],
                'SUB2_SPTNO' => $this->data['SUB2 SPTNO'],
                'IEI_TEN_NO' => trim($this->data['IEI TEN NO']) == '' ? 'N/A' : trim($this->data['IEI TEN NO']),
                'SEC_TEN_NO' => $this->data['SEC TEN NO'],
                'TEN_RECEIVE_DATE' => $this->data['TEN RECEIVE DATE'],
                'CHANGE_OVERVIEW' => $this->data['CHANGE OVERVIEW'],
                'TEN_UPDATE_DATE' => $this->data['TEN_UPDATE_DATE'],
                'UPDDT' => date('Y-m-d H:i:s'),
            ]);

            BPSM_MSTR::updateOrCreate([
                'BPSM_ITMCD' => $this->data['MAIN PART CODE'],
                'BPSM_MDLCD' => $this->data['MODEL CODE'],
                'BPSM_REV' => $this->data['REVISION'],
            ], [
                'BPSM_ITMCD' => $this->data['MAIN PART CODE'],
                'BPSM_MDLCD' => $this->data['MODEL CODE'],
                'BPSM_REV' => $this->data['REVISION'],
                'BPSM_STAT' => 1,
                'BPSM_REMARKS' => 'BOM Was inserted !',
                'BPSM_RUNTIME' => $this->runTime,
            ]);
        }
    }

    /**
     * Record the failed part so the batch callback can report it by name.
     */
    public function failed(\Throwable $exception): void
    {
        if (empty($this->batchId)) {
            return;
        }

        try {
            DB::table('bom_sync_failed_items')->insert([
                'batch_id' => $this->batchId,
                'model_code' => $this->data['MODEL CODE'] ?? null,
                'model_desc' => $this->data['MODEL DESC'] ?? null,
                'part_code' => $this->data['MAIN PART CODE'] ?? null,
                'revision' => $this->data['REVISION'] ?? null,
                'message' => Str::limit($exception->getMessage(), 1000),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            logger()->error('Failed to record BOM sync failure', [
                'batch_id' => $this->batchId,
                'model_code' => $this->data['MODEL CODE'] ?? null,
                'part_code' => $this->data['MAIN PART CODE'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
