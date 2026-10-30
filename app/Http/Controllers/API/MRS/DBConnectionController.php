<?php

namespace App\Http\Controllers\API\MRS;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Controllers\API\PORTAL\BaseController as BaseController;
use Illuminate\Support\Facades\Config;
use Doctrine\DBAL\DriverManager;

use App\Models\MRS\MRSDBConnMstr;
use App\Models\MRS\MRSReportMstr;
use App\Http\Requests\MRS\DBConnectionCreateRequest;
use Illuminate\Support\Facades\DB;

use App\Traits\MRS\ConnectionDBTraits;

class DBConnectionController extends BaseController
{
    use ConnectionDBTraits;
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $data = MRSDBConnMstr::select(
            DB::raw('CAST(id AS INT) as value'),
            DB::raw("concat(mdm_name, ' ( ', mdm_host,' )') as label"),
            'id',
            'mdm_name',
            'mdm_host',
            'mdm_port',
            'mdm_username',
            'p_u_username',
            'created_at',
            'updated_at'
        )->get();
        return $this->handleResponse($data, 'Data Found !');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(DBConnectionCreateRequest $request)
    {
        $insert = MRSDBConnMstr::create($request->all());
        return $this->handleResponse($insert, 'Data Created !');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $data = MRSDBConnMstr::find($id);

        if (empty($data)) {
            return $this->handleError('Connection not found!');
        }

        return $this->handleResponse($data, 'Data Found !');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $data = MRSDBConnMstr::find($id);

        if (empty($data)) {
            return $this->handleError('Connection not found!');
        }

        $validated = $request->validate([
            'p_u_username' => 'nullable',
            'mdm_host' => 'required|unique:sqlsrv_mrs.mrs_db_mstr,mdm_host,' . $id,
            'mdm_port' => 'nullable|integer',
            'mdm_name' => 'required',
            'mdm_username' => 'required',
            'mdm_password' => 'nullable',
        ]);

        // An empty password keeps the existing one (the FE never receives it).
        if (empty($validated['mdm_password'])) {
            unset($validated['mdm_password']);
        }

        $data->update($validated);

        return $this->handleResponse($data->fresh(), 'Data Updated !');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $data = MRSDBConnMstr::find($id);

        if (empty($data)) {
            return $this->handleError('Connection not found!');
        }

        if (MRSReportMstr::where('mdm_id', $id)->exists()) {
            return $this->handleError('Connection is used by one or more reports and cannot be deleted.');
        }

        $data->delete();

        return $this->handleResponse(['id' => (int) $id], 'Data Deleted !');
    }

    public function listDB($id, $list = 'db', $dbname = 'master'){
        $conn = $this->masterConn($id, $dbname);
        $sm = $conn->createSchemaManager();

        if ($list == 'db') {
            return $this->handleResponse($sm->listDatabases(), 'Data Found !');
        } elseif ($list == 'view') {
            $tables = $sm->listViews();

            $listTable = [];
            foreach ($tables as $table) {
                $listTable[] = $table->getName();
            }
            
            sort($listTable);
            return $this->handleResponse($listTable, 'Data Found !');
        } elseif ($list == 'sp') {
            // select o.name,p.name from sys.all_parameters p inner join sys.all_objects o on p.object_id = o.object_id 
            // where o.type = 'P'
            $sm2 = (clone $conn)->createQueryBuilder()
                ->select('o.name')
                ->from('sys.all_parameters','p')
                ->innerJoin('p', 'sys.all_objects', 'o', 'o.object_id = p.object_id')
                ->andwhere("o.type = 'P'")
                ->andwhere("o.schema_id = 1")
                ->groupBy('o.name')
                ->executeQuery()
                ->fetchAllAssociative();

            $hasilSP = [];
            foreach ($sm2 as $key => $value) {
                $hasilSP[] = $value['name'];
            }

            return $this->handleResponse($hasilSP, 'Data Found !');
        } elseif ($list == 'tables' || $list == 'query') {
            $tables = $sm->listTables();

            $listTable = [];
            foreach ($tables as $table) {
                $listTable[] = $table->getName();
            }

            sort($listTable);
            return $this->handleResponse($listTable, 'Data Found !');
        } else {
            return $this->handleError('No list defined');
        }
    }

    public function getParameterSP($id, $dbname = 'master', $sp = ''){
        $conn = $this->masterConn($id, $dbname);
        $sm2 = (clone $conn)->createQueryBuilder()
                ->select('p.name')
                ->from('sys.all_parameters','p')
                ->innerJoin('p', 'sys.all_objects', 'o', 'o.object_id = p.object_id')
                ->andwhere("o.type = 'P'")
                ->andwhere("o.schema_id = 1")
                ->andwhere("o.name = '".$sp."'")
                ->groupBy('p.name')
                ->executeQuery()
                ->fetchAllAssociative();

        $hasil = [];
        foreach ($sm2 as $key => $value) {
            $hasil[] = $value['name'];
        }
        
        return $this->handleResponse($hasil, 'Data Found !');
    }

    public function testConnection(Request $request){
        $data = $request->all();
    
        $conn = $this->masterConn('', 'master', $data);
        return $this->handleResponse($conn->connect(), 'Connection DB Secured !');
    }
}
