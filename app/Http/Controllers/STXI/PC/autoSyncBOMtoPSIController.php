<?php

namespace App\Http\Controllers\STXI\PC;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use App\Jobs\STXI\PC\syncBOMToPSIQueue;
use App\Jobs\STXI\PC\syncDeletePSItoBOMQueue;
use App\Jobs\STXI\PC\syncBOMToPSINotifQueue;

use App\Models\PSI\ENG\BOMSTX_TBL;

class autoSyncBOMtoPSIController extends Controller
{
    public function syncBOM(): string
    {
        @set_time_limit(0);

        $runTime = date('Y-m-d H:i:s');
        $getDataPA100 = DB::connection('sqlsrv_mega_sme')
            ->select("SET NOCOUNT ON;exec Z_STXI_DOWNLOAD_PA100_BOM_FOR_SYNC_PSI 1");

        $getDataPA100 = array_map(function ($valueDe2) {
            return (array) $valueDe2;
        }, $getDataPA100);

        $payloadHash = $this->hashPayload($getDataPA100);

        $mailTo = [
            'hadi.cahyono@smt.co.id',
            'ida.damayanti@smt.co.id',
            'irma@smt.co.id',
            'lia.meliyanti@smt.co.id',
            'siti.fatmawati@smt.co.id',
            'PSI-PPC.Partcontrol@smt.co.id',
            'andy@smt.co.id',
        ];

        $mailCc = [
            // 'dadan-setiawan@sumitronics.co.jp',
            'wawan-setiawan@sumitronics.co.jp',
            'rexon-julianto@sumitronics.co.jp',
            'mohammad-mujib@sumitronics.co.jp',
            // 'bella-setivany@sumitronics.co.jp',
            'ludh-praditto@sumitronics.co.jp',
            'widiatama-rahayu@sumitronics.co.jp',
            'retno-astuti@sumitronics.co.jp',
            'huda@smt.co.id',
            'krista.diana@smt.co.id',
            'deny-rachmat@sumitronics.co.jp'
        ];

        // Serialize the start so two cron triggers cannot both pass the "no
        // active run" check and start overlapping runs (each of which sends its
        // own identical summary email). The run row is the durable guard; this
        // lock only closes the check-then-insert race.
        $lock = Cache::lock('stxi:pc:syncBOMtoPSI', 300);

        if (! $lock->get()) {
            return 'Sync BOM skipped, another sync is starting';
        }

        $runId = null;

        try {
            // Reap runs that stopped making progress so a stuck run can never
            // block future syncs forever (and only one trigger reports it).
            $this->reapStaleRuns();

            if ($this->hasActiveRun()) {
                return 'Sync BOM skipped, another sync is still in progress';
            }

            // Change detection: source data is identical to the last fully
            // successful run, so there is nothing to sync and no email to send.
            if ($this->isUnchanged($payloadHash)) {
                return 'Sync BOM skipped, no changes since the last successful sync';
            }

            if (count($getDataPA100) === 0) {
                syncBOMToPSINotifQueue::dispatch([], $mailTo, $mailCc, [])->onQueue('sendEmailQueue');

                $this->recordSuccess($payloadHash);

                return 'Sync BOM Queued, Data to be updated : 0';
            }

            // Claim the run before releasing the lock so an overlapping trigger
            // is rejected by hasActiveRun() above.
            $runId = (string) Str::uuid();

            DB::table('bom_sync_runs')->insert([
                'id' => $runId,
                'total_jobs' => count($getDataPA100),
                'pending_jobs' => count($getDataPA100),
                'payload' => null,
                'mail_to' => null,
                'mail_cc' => null,
                'prep_failed' => json_encode([]),
                'payload_hash' => $payloadHash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            $lock->release();
        }

        try {
            $getListModelPart = [];
            $count = 0;

            foreach ($getDataPA100 as $keyPart => $valuePart) {
                $getListModelPart['DATA'][$valuePart['MODEL CODE']]['MODEL'] = $valuePart['MODEL CODE'];

                $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['MODEL'] = $valuePart['MODEL CODE'];
                $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['MODEL_DESC'] = $valuePart['MODEL DESC'];
                $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['REVISION'] = $valuePart['REVISION'];
                $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['IEI_TEN_NO'] = trim($valuePart['IEI TEN NO']) == '' ? 'N/A' : trim($valuePart['IEI TEN NO']);
                $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['CHANGE_OVERVIEW'] = $valuePart['CHANGE OVERVIEW'];

                if ($keyPart > 0 && $valuePart['MODEL CODE'] == $getDataPA100[$keyPart - 1]['MODEL CODE']) {
                    $count++;
                } else {
                    $count = 0;
                }

                $getListModelPart[$valuePart['MODEL CODE']]['MAIN_PART'][$count] = $valuePart['MAIN PART CODE'];
            }

            foreach ($getListModelPart['DATA'] ?? [] as $keyPartModel => $valuePartModel) {
                // Delete Model Part if not approved yet
                BOMSTX_TBL::where('MODEL_CODE', $valuePartModel['MODEL'])
                    // ->whereIn('MAIN_PART_CODE', array_values($valuePartModel['MAIN_PART']))
                    ->whereNull('APRVDT')
                    ->delete();
            }

            $revisionCache = [];
            foreach ($getDataPA100 as $keyData => $valueData) {
                $revisionKey = $valueData['MODEL CODE'] . '|' . $valueData['REVISION'];

                if (!array_key_exists($revisionKey, $revisionCache)) {
                    $revisionCache[$revisionKey] = BOMSTX_TBL::where('MODEL_CODE', $valueData['MODEL CODE'])
                        // ->where('MAIN_PART_CODE', $valueData['MAIN PART CODE'])
                        ->where('REVISION', $valueData['REVISION'])
                        ->orderBy('TEN_UPDATE_DATE', 'asc')
                        ->first();
                }

                $cekDataBOM = $revisionCache[$revisionKey];

                if (!empty($cekDataBOM) && $cekDataBOM->TEN_UPDATE_DATE <> $valueData['TEN_UPDATE_DATE']) {
                    $getDataPA100[$keyData]['REVISION'] = (float)$valueData['REVISION'] + 0.01;
                }
            }

            $dataSend = isset($getListModelPart['EMAIL']) ? array_values($getListModelPart['EMAIL']) : [];

            DB::table('bom_sync_runs')->where('id', $runId)->update([
                'payload' => json_encode($dataSend, JSON_INVALID_UTF8_SUBSTITUTE),
                'mail_to' => json_encode($mailTo),
                'mail_cc' => json_encode($mailCc),
                'updated_at' => now(),
            ]);

            // Dispatch each item job individually (a Bus::batch bulk insert
            // would exceed SQL Server's 2100-parameter limit) and send the
            // notification only when the run counter reaches zero.
            foreach ($getDataPA100 as $key => $value) {
                $job = new syncBOMToPSIQueue($value, $runTime);
                $job->runId = $runId;
                $job->onQueue('syncPA100BOMToPSI');
                dispatch($job);
            }

            return 'Sync BOM Queued, Data to be updated : ' . count($getDataPA100);
        } catch (\Throwable $e) {
            // Release the claim so a preparation/dispatch failure does not block
            // the next run.
            DB::table('bom_sync_failed_items')->where('batch_id', $runId)->delete();
            DB::table('bom_sync_runs')->where('id', $runId)->delete();

            logger()->error('BOM sync failed to dispatch', [
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);

            return 'Sync BOM failed : ' . Str::limit($e->getMessage(), 500);
        }
    }

    public function syncBOMbyItem($item)
    {
        @set_time_limit(0);

        $proses = $this->buildBOMSyncJobs($item);

        foreach ($proses['jobs'] as $job) {
            $job->onQueue('syncPA100BOMToPSIItem');
            dispatch($job);
        }

        return [
            'message' => $proses['message'],
            'data' => $proses['data'],
        ];
    }

    private function buildBOMSyncJobs($item): array
    {
        $runTime = date('Y-m-d H:i:s');
        $getDataPA100 = DB::connection('sqlsrv_mega_sme')
            ->select("SET NOCOUNT ON;exec Z_STXI_DOWNLOAD_PA100_BOM_FOR_SYNC_PSI 0, '" . $item . "'");

        $getDataPA100 = array_map(function ($valueDe2) {
            return (array) $valueDe2;
        }, $getDataPA100);

        $getListModelPart = [];
        foreach ($getDataPA100 as $keyPart => $valuePart) {
            $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['MODEL'] = $valuePart['MODEL CODE'];
            $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['MODEL_DESC'] = $valuePart['MODEL DESC'];
            $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['REVISION'] = $valuePart['REVISION'];
            $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['IEI_TEN_NO'] = trim($valuePart['IEI TEN NO']) == '' ? 'N/A' : trim($valuePart['IEI TEN NO']);
            $getListModelPart['EMAIL'][$valuePart['MODEL CODE']]['CHANGE_OVERVIEW'] = $valuePart['CHANGE OVERVIEW'];

            $getListModelPart[$valuePart['MODEL CODE'] . $valuePart['MAIN PART CODE']] = $valuePart['MAIN PART CODE'];
        }

        // Delete Model
        BOMSTX_TBL::where('MODEL_CODE', $item)
            // ->whereIn('MAIN_PART_CODE', array_values($getListModelPart))
            ->whereNull('APRVDT')
            ->delete();

        $revisionCache = [];
        foreach ($getDataPA100 as $keyData => $valueData) {
            $revisionKey = $valueData['MODEL CODE'] . '|' . $valueData['REVISION'];

            if (!array_key_exists($revisionKey, $revisionCache)) {
                $revisionCache[$revisionKey] = BOMSTX_TBL::where('MODEL_CODE', $valueData['MODEL CODE'])
                    // ->where('MAIN_PART_CODE', $valueData['MAIN PART CODE'])
                    ->where('REVISION', $valueData['REVISION'])
                    ->orderBy('TEN_UPDATE_DATE', 'asc')
                    ->first();
            }

            $cekDataBOM = $revisionCache[$revisionKey];

            if (!empty($cekDataBOM) && $cekDataBOM->TEN_UPDATE_DATE <> $valueData['TEN_UPDATE_DATE']) {
                $getDataPA100[$keyData]['REVISION'] = (float)$valueData['REVISION'] + 0.01;
            }
        }

        $jobs = [];
        foreach ($getDataPA100 as $key => $value) {
            $jobs[] = new syncBOMToPSIQueue($value, $runTime);
        }

        return [
            'message' => 'Sync BOM Queued, Data to be updated : ' . count($getDataPA100),
            'data' => isset($getListModelPart['EMAIL']) ? array_values($getListModelPart['EMAIL']) : [],
            'jobs' => $jobs,
        ];
    }

    public function syncAllNotInterfaced(): array
    {
        $cekItem = DB::connection('sqlsrv_psi_eng')->table('MITM_TBL_STX')
            ->select('MITM_ITMCD', 'MITM_MODEL')
            ->leftJoin('BOMSTX_TBL', 'MODEL_CODE', 'MITM_ITMCD')
            ->where('MITM_MODEL', 1)
            ->whereNull('MODEL_CODE')
            ->where('MITM_ACTIVE', 'A')
            ->get()->toArray();

        return $cekItem;
    }

    public function syncDeleteData($dataPA100 = [])
    {
        $runTime = date('Y-m-d H:i:s');
        $getPSIDataForDelete = BOMSTX_TBL::where('APPROVED', 0)->get();

        if (count($dataPA100) === 0) {
            $dataSTXI = DB::connection('sqlsrv_mega_sme')
                ->select('SET NOCOUNT ON;exec Z_STXI_DOWNLOAD_PA100_BOM_FOR_SYNC_PSI');

            $dataSTXI = array_map(function ($valueDe2) {
                return (array) $valueDe2;
            }, $dataSTXI);
        } else {
            $dataSTXI = $dataPA100;
        }

        foreach ($getPSIDataForDelete as $keyPSI => $valuePSI) {
            syncDeletePSItoBOMQueue::dispatch($dataSTXI, $valuePSI, $runTime)->onQueue('deletePA100BOMToPSI');
        }

        return 'Sync BOM For delete Queued, Data to be updated : ' . count($getPSIDataForDelete);
    }

    public function syncWithoutJobs(Request $request)
    {
        @set_time_limit(0);

        $hasil = '';

        $dataSend = [];
        $jobs = [];
        $prepFailed = [];
        foreach ($request->data as $key => $value) {
            try {
                $proses = $this->buildBOMSyncJobs($value);

                // $proses['data'] is already a list of model rows; merging keeps the
                // payload flat (nesting it made the email template receive arrays
                // without a MODEL key).
                $dataSend = array_merge($dataSend, $proses['data'] ?? []);
                $jobs = array_merge($jobs, $proses['jobs'] ?? []);
                $hasil .= "Item : {{$value}} - {{$proses['message']}}<br>";
            } catch (\Throwable $e) {
                logger()->error('BOM sync preparation failed', [
                    'item' => $value,
                    'error' => $e->getMessage(),
                ]);

                $prepFailed[] = [
                    'model_code' => $value,
                    'model_desc' => null,
                    'part_code' => null,
                    'revision' => null,
                    'message' => Str::limit($e->getMessage(), 1000),
                ];

                $hasil .= "Item : {{$value}} - FAILED : {{$e->getMessage()}}<br>";
            }
        }

        $mailTo = [
            'deny-rachmat@sumitronics.co.jp'
        ];

        if (count($jobs) === 0) {
            syncBOMToPSINotifQueue::dispatch($dataSend, $mailTo, [], $prepFailed)
                ->onQueue('sendEmailQueue');

            return $hasil;
        }

        // A database queue bulk-inserts a whole Bus::batch in one statement,
        // which blows past SQL Server's 2100-parameter limit for large syncs.
        // Dispatch each job individually and use a run counter so the
        // notification is sent only after the last job finishes.
        $runId = (string) Str::uuid();

        DB::table('bom_sync_runs')->insert([
            'id' => $runId,
            'total_jobs' => count($jobs),
            'pending_jobs' => count($jobs),
            'payload' => json_encode($dataSend, JSON_INVALID_UTF8_SUBSTITUTE),
            'mail_to' => json_encode($mailTo),
            'mail_cc' => json_encode([]),
            'prep_failed' => json_encode($prepFailed, JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($jobs as $job) {
            $job->runId = $runId;
            $job->onQueue('syncPA100BOMToPSIItem');
            dispatch($job);
        }

        return $hasil;
    }

    /**
     * Stable hash of the PA100 rows so we can tell whether the source data
     * changed since the last fully successful sync. Only the columns the sync
     * actually persists are hashed; unrelated/volatile columns returned by the
     * stored procedure must not defeat the check.
     */
    private function hashPayload(array $rows): string
    {
        $fields = [
            'MODEL CODE', 'MODEL DESC', 'REVISION', 'MAIN PART CODE', 'MAIN SPTNO',
            'MAIN MAKERNM', 'MS NO', 'MODEL QTY', 'PART QTY', 'MAIN PA%',
            'PO FAILURE', 'KO FAILURE', 'DETAIL REMARK', 'CONSIDER PO MRP',
            'CONSIDER KO MRP', 'PROCESS CODE', 'EPSON ORG PART', 'EPSON SPTNO',
            'EPSON MAKERNM', 'BOM REMARK', 'SUB', 'SUB SPTNO', 'SUB MAKERNM',
            'SUB PA%', 'SUB1', 'SUB1 SPTNO', 'SUB2', 'SUB2 SPTNO', 'IEI TEN NO',
            'SEC TEN NO', 'TEN RECEIVE DATE', 'CHANGE OVERVIEW', 'TEN_UPDATE_DATE',
        ];

        $normalized = array_map(function ($row) use ($fields) {
            $picked = [];

            foreach ($fields as $field) {
                $value = $row[$field] ?? null;
                $picked[$field] = is_string($value) ? trim($value) : $value;
            }

            return $picked;
        }, $rows);

        usort($normalized, function ($a, $b) {
            $keyA = $a['MODEL CODE'] . '|' . $a['MAIN PART CODE'] . '|' . $a['REVISION'];
            $keyB = $b['MODEL CODE'] . '|' . $b['MAIN PART CODE'] . '|' . $b['REVISION'];

            return $keyA === $keyB
                ? strcmp(json_encode($a), json_encode($b))
                : strcmp($keyA, $keyB);
        });

        return hash('sha256', json_encode($normalized, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function isUnchanged(string $payloadHash): bool
    {
        $state = DB::table('bom_sync_state')->where('id', 'syncBOM')->first();

        return $state !== null
            && !empty($state->last_hash)
            && hash_equals((string) $state->last_hash, $payloadHash);
    }

    private function recordSuccess(string $payloadHash): void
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

    private function hasActiveRun(): bool
    {
        return DB::table('bom_sync_runs')->where('pending_jobs', '>', 0)->exists();
    }

    /**
     * Clean up runs that no longer make progress. A stuck run would otherwise
     * block every later sync forever and its summary email would never be sent.
     */
    private function reapStaleRuns(): void
    {
        $staleRuns = DB::table('bom_sync_runs')
            ->where('updated_at', '<', now()->subHours(6))
            ->get();

        foreach ($staleRuns as $run) {
            $failed = [];

            if ((int) $run->pending_jobs > 0) {
                $failed[] = [
                    'model_code' => null,
                    'model_desc' => null,
                    'part_code' => null,
                    'revision' => null,
                    'message' => 'Sync stalled: ' . $run->pending_jobs . ' job(s) never completed.',
                ];

                try {
                    syncBOMToPSINotifQueue::dispatch(
                        json_decode($run->payload ?? '[]', true) ?: [],
                        json_decode($run->mail_to ?? '[]', true) ?: [],
                        json_decode($run->mail_cc ?? '[]', true) ?: [],
                        $failed
                    )->onQueue('sendEmailQueue');
                } catch (\Throwable $e) {
                    logger()->error('Failed to dispatch stale BOM sync notification', [
                        'run_id' => $run->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            DB::table('bom_sync_failed_items')->where('batch_id', $run->id)->delete();
            DB::table('bom_sync_retry_results')->where('batch_id', $run->id)->delete();
            DB::table('bom_sync_runs')->where('id', $run->id)->delete();

            logger()->warning('Reaped stale BOM sync run', [
                'run_id' => $run->id,
                'total_jobs' => $run->total_jobs,
                'pending_jobs' => $run->pending_jobs,
            ]);
        }

        // Orphaned result rows (their run was already removed) can never be
        // emailed and would otherwise accumulate.
        DB::table('bom_sync_failed_items')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('bom_sync_runs')
                    ->whereColumn('bom_sync_runs.id', 'bom_sync_failed_items.batch_id');
            })
            ->delete();

        DB::table('bom_sync_retry_results')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('bom_sync_runs')
                    ->whereColumn('bom_sync_runs.id', 'bom_sync_retry_results.batch_id');
            })
            ->delete();
    }

    public function updateStockSGL()
    {
        ini_set('max_execution_time', 7200);
        ini_set("memory_limit", "2G");
        $getData = DB::connection('sqlsrv_psi_eng')->table('BOMSTX_TBL')->select('MAIN_PART_CODE')->groupBy('MAIN_PART_CODE')->get();

        $hasil = [];
        foreach ($getData as $key => $value) {
            $searchDataCPO = DB::connection('sqlsrv_mega_sme')->table('PPO2_TBL')->select(DB::raw('Sum([PPO2_POQTY]-[PPO2_GRNQT]) AS TOT'))->where('PPO2_ITMCD', $value->MAIN_PART_CODE)->first();
            $searchDataSGL = DB::connection('sqlsrv_mega_sme')->table('IBAL_TBL')->select(DB::raw('SUM(IBAL_BLQTY) AS TOT'))->where('IBAL_OWNER', 'STX')->where('IBAL_LOCCD', 'PSGL')->where('IBAL_ITMCD', $value->MAIN_PART_CODE)->first();

            $hasil[] = DB::connection('sqlsrv_psi_eng')->table('BOMSTX_TBL')->where('MAIN_PART_CODE', $value->MAIN_PART_CODE)->update([
                'STOCK_SGL' => isset($searchDataSGL) ? $searchDataSGL->TOT : 0,
                'STOCK_CPO' => isset($searchDataCPO) ? $searchDataCPO->TOT : 0,
                'UPDDT_STOCK' => date('Y-m-d H:i:s')
            ]);
        }

        return $hasil;
    }
}
