<?php

namespace App\Http\Controllers\API\DMS;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\API\PORTAL\BaseController;
use Illuminate\Support\Str;

use App\Traits\DMS\FolderDocumentTraits;
use App\Models\DMS\DMSDocMstr;
use App\Models\DMS\DMSFolderMstr;

class DocumentController extends BaseController
{
    use FolderDocumentTraits;
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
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
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $req)
    {
        $validated = $req->validate([
            'file_all' => 'nullable|array',
            'file' => 'nullable|file|max:2097152'
        ]);

        if (!$validated) {
            return $this->handleError('Validation failed');
        }

        // Files must be persisted under the SAME owner identity folders use,
        // otherwise the list query (which resolves the alias user) never finds
        // them: upload reports success but the file never shows up.
        $author = $this->getAliasFolderbyAuthor($req->header('username'), 'user');

        // Root must be stored as NULL, not "0"/0 (folder creation does the same).
        $dfmId = $req->dfm_id;
        if ($dfmId === '' || $dfmId === '0' || $dfmId === 0 || $dfmId === 'null' || $dfmId === null) {
            $dfmId = null;
        }

        $dataFolder = !empty($dfmId)
            ? DMSFolderMstr::where('id', $dfmId)->with('parentFolders')->first()
            : null;
        $folderPath = !empty($dataFolder) ? $this->pathCreator($dataFolder->toArray()) : '';

        // logger($req->all());
        $result = [];
        if (is_array($req->fileName)) {
            foreach ($req->fileName as $key => $value) {
                // Skip entries where the base64 payload is missing.
                if (!isset($req->file_all[$key]) || empty($req->file_all[$key])) {
                    logger('store skip: missing file_all payload', ['fileName' => $value, 'key' => $key]);
                    continue;
                }

                $file = base64_decode(explode(",", $req->file_all[$key])[1] ?? '');
                if ($file === false || $file === '') {
                    logger('store skip: base64 decode failed', ['fileName' => $value, 'key' => $key]);
                    continue;
                }

                $storeRealFile = $this->uploadFiles(
                    $author,
                    $folderPath,
                    $value,
                    $file,
                    $req->dfm_root_mstr
                );

                logger('store 1', ['result' => $storeRealFile, 'author' => $author, 'path' => $folderPath]);

                if ($storeRealFile) {
                    $stored = DMSDocMstr::create([
                        'p_u_username' => $author,
                        'dfm_id' => $dfmId,
                        'ddm_doc_name' => $value,
                        'ddm_doc_real_name' => $value,
                        'ddm_doc_size' => $this->getSizeFiles(
                            $author,
                            $folderPath,
                            $value,
                            $req->dfm_root_mstr
                        ),
                        'ddm_doc_flag' => $req->ddm_doc_flag,
                        'dfm_root_mstr' => $req->dfm_root_mstr
                    ]);

                    $result[] = $stored;
                }
            }
        } else {
            if (!$req->hasFile('file')) {
                return $this->handleError('No file provided for upload.');
            }

            $fileNameFormat = 'DMS_' . Str::random(50) . '.' . pathinfo($req->filename ?? $req->file->getClientOriginalName(), PATHINFO_EXTENSION);
            $storeRealFile = $this->uploadFiles(
                $author,
                $folderPath,
                $this->getAliasFolderbyAuthor($req->header('username'), 'source') == 1
                ? $req->file->getClientOriginalName()
                : $fileNameFormat,
                file_get_contents($req->file),
                $req->dfm_root_mstr
            );

            // return $storeRealFile;
            logger('store 2', ['result' => $storeRealFile, 'author' => $author, 'path' => $folderPath]);
            if ($storeRealFile) {
                $stored = DMSDocMstr::updateOrCreate([
                    'p_u_username' => $author,
                    'dfm_id' => $dfmId,
                    'ddm_doc_real_name' => $req->file->getClientOriginalName(),
                    'dfm_root_mstr' => $req->dfm_root_mstr
                ], [
                    'p_u_username' => $author,
                    'dfm_id' => $dfmId,
                    'ddm_doc_name' => $fileNameFormat,
                    'ddm_doc_real_name' => $req->file->getClientOriginalName(),
                    'ddm_doc_size' => $this->getSizeFiles(
                        $author,
                        $folderPath,
                        $fileNameFormat,
                        $req->dfm_root_mstr
                    ),
                    'ddm_doc_flag' => $req->ddm_doc_flag,
                    'dfm_root_mstr' => $req->dfm_root_mstr
                ])->toArray();

                return $this->handleResponse(array_merge($stored, ['path' => $folderPath]), 'Store successfull !');
            }

            return $this->handleError("Something's wrong with the upload !");
        }

        if (count($result) > 0) {
            return $this->handleResponse($result, 'Store successfull !');
        } else {
            return $this->handleError("Something's wrong with the upload !");
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id, $fileOnly = false)
    {
        $getData = DMSDocMstr::where('id', $id)->with('folder.parentFolders')->with('shared')->first()->toArray();

        // return empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        // return $this->getAliasFolderbyAuthor($getData['p_u_username'], 'source', $getData['dfm_root_mstr']);
        // $files = $this->openFiles(
        //     $getData['p_u_username'],
        //     !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '',
        //     $this->getAliasFolderbyAuthor($getData['p_u_username'], 'source', $getData['dfm_root_mstr']) == 1
        //     ? $getData['ddm_doc_real_name']
        //     : $getData['ddm_doc_name'],
        //     empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'],
        //     $getData['id']
        // );

        $files = $this->openFiles(
            $getData['p_u_username'],
            !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '',
            $getData['ddm_doc_name'],
            empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'],
            $getData['id']
        );

        // return $files;

        $hasil = [
            'data' => $getData,
            'base64Files' => 'data:' . $files['mime'] . ';base64,' . base64_encode($files['file']),
            'mime' => $files['mime'],
            'ext' => $files['ext'],
            'filename' => $getData['ddm_doc_real_name'],
        ];

        // return $files;
        if ($fileOnly) {
            return $hasil;
        }

        return $this->handleResponse($hasil, 'Data Found !!');
    }

    public function sourceOnly($id)
    {
        return $this->show($id, true);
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
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $splitID = explode(",", base64_decode($id));
        $data = DMSDocMstr::whereIn('id', $splitID)->with('folder.parentFolders')->get()->toArray();

        $deleteRealFiles = [];
        foreach ($data as $key => $value) {
            $delete = $this->deleteFiles(
                $this->getAliasFolderbyAuthor($value['p_u_username'], 'user'),
                !empty($value['folder']) ? $this->pathCreator($value['folder']) : '',
                $this->getAliasFolderbyAuthor($value['p_u_username'], 'source') == 1
                ? $value['ddm_doc_real_name']
                : $value['ddm_doc_name'],
                $value['dfm_root_mstr']
            );

            if ($delete) {
                DMSDocMstr::where('id', $value['id'])->delete();
            }

            $deleteRealFiles[] = $delete;
        }
        return $this->handleResponse([
            'deleted' => $data,
            'delete_real_folder' => $deleteRealFiles
        ], 'Files deleted successfully !');
    }

    public function uploadFilesForAPI(Request $request)
    {
        $request->validate([
            'file' => 'required|file|max:2097152'
        ]);
        $file = $request->file('file');
        
        $path = $file->store('editor', 'public');
        
        return response()->json([
            'url' => asset('storage/' . $path),
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);
    }

    // public function uploadFiles($username, $path, $filename, $file, $root)
    // {
    //     $fullPath = $root . '/' . $path . '/' . $filename;
    //     Storage::disk($this->getAliasFolderbyAuthor($username, 'user'))->put($fullPath, $file);

    //     return $fullPath;
    // }
}
