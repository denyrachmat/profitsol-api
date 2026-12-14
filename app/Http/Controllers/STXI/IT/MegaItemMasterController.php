<?php

namespace App\Http\Controllers\STXI\IT;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class MegaItemMasterController extends Controller
{
    public function search(Request $request, $conn)
    {
        $search = $request->input('filter');
        $data = \DB::connection('sqlsrv_mega_' . $conn)->table('MITM_TBL');

        if ($request->input('filter') && count($request->input('filter')) > 0) {
            foreach ($request->filter as $key => $value) {
                $data->where($key, 'like', '%' . $value . '%');
            }
        }

        return response()->json($data->get());
    }
}
