<?php

namespace App\Jobs\STXI\PC;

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
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;
    public $backoff = [10, 30, 60, 120];
    public $timeout = 300;

    public $data, $runTime, $runId;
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
                    'SUB2' => $this->data['SUB2'] ?? '',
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
                'SUB2' => $this->data['SUB2'] ?? '',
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

        if ($this->attempts() > 1) {
            $this->recordRetrySuccess();
        }

        $this->finishRun();
    }

    /**
     * Record a part that failed on an earlier attempt but succeeded after a
     * queue re-submit, so the run notification can list the re-submit result.
     */
    protected function recordRetrySuccess(): void
    {
        if (empty($this->runId)) {
            return;
        }

        try {
            DB::table('bom_sync_retry_results')->insert([
                'batch_id' => $this->runId,
                'model_code' => $this->data['MODEL CODE'] ?? null,
                'model_desc' => $this->data['MODEL DESC'] ?? null,
                'part_code' => $this->data['MAIN PART CODE'] ?? null,
                'revision' => $this->data['REVISION'] ?? null,
                'attempts' => $this->attempts(),
                'message' => 'Succeeded on re-submit attempt ' . $this->attempts(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            logger()->error('Failed to record BOM sync retry success', [
                'run_id' => $this->runId,
                'model_code' => $this->data['MODEL CODE'] ?? null,
                'part_code' => $this->data['MAIN PART CODE'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Record the failed part so the run can report it by name.
     */
    public function failed(\Throwable $exception): void
    {
        if (empty($this->runId)) {
            return;
        }

        try {
            DB::table('bom_sync_failed_items')->insert([
                'batch_id' => $this->runId,
                'model_code' => $this->data['MODEL CODE'] ?? null,
                'model_desc' => $this->data['MODEL DESC'] ?? null,
                'part_code' => $this->data['MAIN PART CODE'] ?? null,
                'revision' => $this->data['REVISION'] ?? null,
                'attempts' => $this->attempts() ?: $this->tries,
                'message' => Str::limit($exception->getMessage(), 1000),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            logger()->error('Failed to record BOM sync failure', [
                'run_id' => $this->runId,
                'model_code' => $this->data['MODEL CODE'] ?? null,
                'part_code' => $this->data['MAIN PART CODE'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }

        $this->finishRun();
    }

    /**
     * Decrement the run counter and send the summary email when this was the
     * last remaining job. The UPDATE ... OUTPUT keeps the decrement atomic so
     * only one worker can finalize the run.
     */
    protected function finishRun(): void
    {
        if (empty($this->runId)) {
            return;
        }

        try {
            $row = DB::selectOne(
                'UPDATE bom_sync_runs SET pending_jobs = pending_jobs - 1, updated_at = ? '
                . 'OUTPUT INSERTED.pending_jobs AS remaining '
                . 'WHERE id = ? AND pending_jobs > 0',
                [now(), $this->runId]
            );

            if (empty($row) || (int) $row->remaining > 0) {
                return;
            }

            $run = DB::table('bom_sync_runs')->where('id', $this->runId)->first();

            if (empty($run)) {
                return;
            }

            $failed = DB::table('bom_sync_failed_items')
                ->where('batch_id', $this->runId)
                ->orderBy('id')
                ->get()
                ->map(function ($item) {
                    return (array) $item;
                })
                ->all();

            $prepFailed = json_decode($run->prep_failed ?? '[]', true) ?: [];
            $failed = array_merge($prepFailed, $failed);

            $retries = DB::table('bom_sync_retry_results')
                ->where('batch_id', $this->runId)
                ->orderBy('id')
                ->get()
                ->map(function ($item) {
                    return (array) $item;
                })
                ->all();

            syncBOMToPSINotifQueue::dispatch(
                json_decode($run->payload ?? '[]', true) ?: [],
                json_decode($run->mail_to ?? '[]', true) ?: [],
                json_decode($run->mail_cc ?? '[]', true) ?: [],
                $failed,
                $retries
            )->onQueue('sendEmailQueue');

            // Remember the source hash only when nothing ultimately failed, so
            // the next identical run is skipped instead of re-syncing and
            // resending the same email. Items recovered by re-submit still count
            // as success; a failed run leaves the old hash so it is retried.
            if (empty($failed) && !empty($run->payload_hash)) {
                $this->markSyncSuccess((string) $run->payload_hash);
            }

            DB::table('bom_sync_failed_items')->where('batch_id', $this->runId)->delete();
            DB::table('bom_sync_retry_results')->where('batch_id', $this->runId)->delete();
            DB::table('bom_sync_runs')->where('id', $this->runId)->delete();
        } catch (\Throwable $e) {
            logger()->error('Failed to finalize BOM sync run', [
                'run_id' => $this->runId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Persist the hash of the last fully successful sync so the controller can
     * detect unchanged source data.
     */
    protected function markSyncSuccess(string $payloadHash): void
    {
        $updated = DB::table('bom_sync_state')
            ->where('id', 'syncBOM')
            ->update([
                'last_hash' => $payloadHash,
                'last_success_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            DB::table('bom_sync_state')->insert([
                'id' => 'syncBOM',
                'last_hash' => $payloadHash,
                'last_success_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
