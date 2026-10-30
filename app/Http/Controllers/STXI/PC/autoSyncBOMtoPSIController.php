<?php

namespace App\Http\Controllers\STXI\PC;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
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

        if (count($getDataPA100) === 0) {
            syncBOMToPSINotifQueue::dispatch($dataSend, $mailTo, $mailCc, [])->onQueue('sendEmailQueue');

            return 'Sync BOM Queued, Data to be updated : 0';
        }

        // Dispatch each item job individually (a Bus::batch bulk insert would
        // exceed SQL Server's 2100-parameter limit) and send the notification
        // only when the run counter reaches zero.
        $runId = (string) Str::uuid();

        DB::table('bom_sync_runs')->insert([
            'id' => $runId,
            'total_jobs' => count($getDataPA100),
            'pending_jobs' => count($getDataPA100),
            'payload' => json_encode($dataSend, JSON_INVALID_UTF8_SUBSTITUTE),
            'mail_to' => json_encode($mailTo),
            'mail_cc' => json_encode($mailCc),
            'prep_failed' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($getDataPA100 as $key => $value) {
            $job = new syncBOMToPSIQueue($value, $runTime);
            $job->runId = $runId;
            $job->onQueue('syncPA100BOMToPSI');
            dispatch($job);
        }

        return 'Sync BOM Queued, Data to be updated : ' . count($getDataPA100);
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
