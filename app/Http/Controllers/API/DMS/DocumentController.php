<?php

namespace App\Http\Controllers\API\DMS;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\API\PORTAL\BaseController;
use Illuminate\Support\Str;

use App\Traits\DMS\FolderDocumentTraits;
use App\Models\DMS\DMSDocMstr;
use App\Models\DMS\DMSDocVersion;
use App\Models\DMS\DMSFolderMstr;
use App\Models\DMS\DMSShareDet;
use App\Jobs\DMS\GenerateDocumentThumbnail;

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

        // When the POST body exceeds post_max_size, PHP discards it entirely:
        // $_POST and $_FILES come back empty. Without this guard the flow falls
        // through to "No file provided for upload.", which the shared
        // apiRequest helper silently swallows -- so the user saw nothing.
        if (
            (int) $req->header('Content-Length', 0) > 0
            && empty($req->all())
            && count($req->allFiles()) === 0
        ) {
            return $this->handleError(
                'Upload failed: the request body was dropped because it exceeds the server post_max_size limit. Increase post_max_size / upload_max_filesize.',
                ['file_all' => ['Request body too large for the server']]
            );
        }

        // Files must be persisted under the SAME owner identity folders use,
        // otherwise the list query (which resolves the alias
        // user) never finds
        // them: upload reports success but the file never
        // shows up. Server-to-server callers (e.g. AMS approval attachments)
        // send the identity as a form field instead of the `username` header.
        $identity = $req->header('username')
            ?: ($req->input('p_u_username') ?: $req->input('username'));
        $author = $this->getAliasFolderbyAuthor($identity, 'user');

        // Root must be stored as NULL, not "0"/0 (folder creation does the same).
        $dfmId = $req->dfm_id;
        if ($dfmId === '' || $dfmId === '0' || $dfmId === 0 || $dfmId === 'null' || $dfmId === null) {
            $dfmId = null;
        }

        $dataFolder = !empty($dfmId)
            ? DMSFolderMstr::where('id', $dfmId)->with('parentFolders')->first()
            : null;
        $folderPath = !empty($dataFolder) ? $this->pathCreator($dataFolder->toArray()) : '';

        // Same rule as storeChunk(): writing into a shared folder requires a
        // write grant, and the file stays owned by the folder's owner.
        $rootName = $req->dfm_root_mstr;
        if (!empty($dataFolder) && $dataFolder->p_u_username !== $author) {
            if (!$this->canWriteSharedFolder($dataFolder, $author)) {
                return $this->handleError('You do not have write access to this shared folder.', [], 403);
            }

            $author = $dataFolder->p_u_username;
            $rootName = $dataFolder->dfm_root_mstr ?: $rootName;
            $req->merge(['dfm_root_mstr' => $rootName]);
        }

        // logger($req->all());
        $result = [];

        // Multipart upload (real files, no base64): file_all[] sent as
        // UploadedFiles. Written straight to disk with putFileAs so large files
        // (e.g. videos) are streamed instead of loaded into memory, and aren't
        // inflated ~33% like base64-in-JSON (which overran post_max_size and
        // silently failed before).
        if ($req->hasFile('file_all')) {
            $uploads = $req->file('file_all');
            if (!is_array($uploads)) {
                $uploads = [$uploads];
            }

            $disk = $this->getDiskAlias($author, $req->dfm_root_mstr);
            $dir = $this->getAliasFolderbyAuthor($author) . '/' . $folderPath;
            $failed = [];

            foreach ($uploads as $upload) {
                if (!$upload || !$upload->isValid()) {
                    $failed[] = $upload ? $upload->getClientOriginalName() : 'unknown';
                    logger('store multipart skip: invalid upload', [
                        'name' => $upload ? $upload->getClientOriginalName() : null,
                        'error' => $upload ? $upload->getErrorMessage() : null,
                    ]);
                    continue;
                }

                $value = $upload->getClientOriginalName();

                $storedPath = false;
                try {
                    $storedPath = $disk->putFileAs($dir, $upload, $value);
                } catch (\Throwable $e) {
                    logger('store multipart put failed', [
                        'file' => $value,
                        'error' => $e->getMessage(),
                    ]);
                }

                // putFileAs returns false (instead of throwing) on some drivers.
                if ($storedPath === false) {
                    $failed[] = $value;
                    continue;
                }

                $stored = DMSDocMstr::create([
                    'p_u_username' => $author,
                    'dfm_id' => $dfmId,
                    'ddm_doc_name' => $value,
                    'ddm_doc_real_name' => $value,
                    'ddm_doc_size' => $upload->getSize(),
                    'ddm_doc_flag' => $req->ddm_doc_flag,
                    'dfm_root_mstr' => $req->dfm_root_mstr,
                ]);

                $this->queueUploadedDerivatives($req, $stored->id);
                $result[] = $stored;
            }

            // Surface failures (so the UI shows something) instead of a silent
            // "success" with nothing stored. Providing an `errors` object makes
            // the shared apiRequest helper display the message.
            if (count($result) === 0 && !empty($failed)) {
                return $this->handleError(
                    'Upload failed. The file(s) may exceed the server upload limit (upload_max_filesize/post_max_size).',
                    ['file_all' => array_map(fn ($n) => $n . ' failed to upload', $failed)]
                );
            }

            return $this->handleResponse($result, 'Store successfull !');
        }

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

                    $this->queueUploadedDerivatives($req, $stored->id);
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
                $this->getAliasFolderbyAuthor($identity, 'source') == 1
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

                $this->queueUploadedDerivatives($req, $stored['id']);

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
     * Receive ONE chunk of a large (chunked) upload.
     *
     * The browser splits a big file (e.g. a DMS video) into slices below the
     * Cloudflare request-body cap and posts them one by one. Chunks are written
     * to a temp dir; when the last one arrives they are streamed, in order, into
     * a single file on the DMS disk and the document row is created -- so the
     * size limit is per-chunk, not per-file.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function storeChunk(Request $req)
    {
        $req->validate([
            'upload_id' => 'required|string|max:64',
            'chunk_index' => 'required|integer|min:0',
            'total_chunks' => 'required|integer|min:1|max:10000',
            'fileName' => 'required|string',
            'chunk' => 'required|file',
        ]);

        if (!$req->hasFile('chunk')) {
            return $this->handleError('No chunk provided for upload.');
        }

        $uploadId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $req->upload_id);
        if ($uploadId === '') {
            return $this->handleError('Invalid upload id.');
        }

        $index = (int) $req->chunk_index;
        $total = (int) $req->total_chunks;

        $author = $this->getAliasFolderbyAuthor($req->header('username'), 'user');

        $tmpDir = storage_path('app/chunks/' . $uploadId);
        if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
            return $this->handleError('Could not prepare the upload temp directory.');
        }

        try {
            $req->file('chunk')->move($tmpDir, $index . '.part');
        } catch (\Throwable $e) {
            logger('storeChunk move failed', [
                'upload_id' => $uploadId,
                'index' => $index,
                'error' => $e->getMessage(),
            ]);
            return $this->handleError('Failed to store chunk.');
        }

        $received = count(glob($tmpDir . '/[0-9]*.part'));

        // Not everything is in yet -> acknowledge and wait for the rest.
        if ($received < $total) {
            return $this->handleResponse(
                ['received' => $index, 'chunks' => $received, 'total' => $total, 'done' => false],
                'Chunk received'
            );
        }

        // ---- All chunks present: assemble and persist ----
        $value = basename((string) $req->fileName);

        $dfmId = $req->dfm_id;
        if ($dfmId === '' || $dfmId === '0' || $dfmId === 0 || $dfmId === 'null' || $dfmId === null) {
            $dfmId = null;
        }

        $dataFolder = !empty($dfmId)
            ? DMSFolderMstr::where('id', $dfmId)->with('parentFolders')->first()
            : null;
        $folderPath = !empty($dataFolder) ? $this->pathCreator($dataFolder->toArray()) : '';

        // Uploading into someone else's folder: only allowed when that folder
        // was shared with the caller with write access. The file keeps
        // belonging to the folder owner so it shows up in their tree.
        $rootName = $req->dfm_root_mstr;
        if (!empty($dataFolder) && $dataFolder->p_u_username !== $author) {
            if (!$this->canWriteSharedFolder($dataFolder, $author)) {
                array_map('unlink', glob($tmpDir . '/*.part') ?: []);
                @rmdir($tmpDir);

                return $this->handleError('You do not have write access to this shared folder.', [], 403);
            }

            $author = $dataFolder->p_u_username;
            $rootName = $dataFolder->dfm_root_mstr ?: $rootName;
            $req->merge(['dfm_root_mstr' => $rootName]);
        }

        $finalTmp = $tmpDir . '/__final.part';
        $out = fopen($finalTmp, 'wb');
        if ($out === false) {
            return $this->handleError('Could not assemble the uploaded file.');
        }

        for ($i = 0; $i < $total; $i++) {
            $part = $tmpDir . '/' . $i . '.part';
            if (!is_file($part)) {
                fclose($out);
                return $this->handleError('Missing chunk ' . $i . ' of ' . $total . '.');
            }

            $in = fopen($part, 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
            @unlink($part);
        }
        fclose($out);

        $size = filesize($finalTmp);

        $disk = $this->getDiskAlias($author, $rootName);
        $dir = $this->getAliasFolderbyAuthor($author) . '/' . $folderPath;

        $stream = fopen($finalTmp, 'rb');
        $stored = false;
        try {
            $stored = $disk->writeStream($dir . '/' . $value, $stream);
        } catch (\Throwable $e) {
            logger('storeChunk writeStream failed', [
                'file' => $value,
                'error' => $e->getMessage(),
            ]);
        }
        if (is_resource($stream)) {
            fclose($stream);
        }
        @unlink($finalTmp);
        @rmdir($tmpDir);

        if ($stored === false) {
            return $this->handleError('Failed to write the assembled file to storage.');
        }

        $doc = DMSDocMstr::create([
            'p_u_username' => $author,
            'dfm_id' => $dfmId,
            'ddm_doc_name' => $value,
            'ddm_doc_real_name' => $value,
            'ddm_doc_size' => $size,
            'ddm_doc_flag' => $req->ddm_doc_flag,
            'dfm_root_mstr' => $rootName,
        ]);

        $this->queueUploadedDerivatives($req, $doc->id);

        return $this->handleResponse([$doc], 'Store successfull !');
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

        $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';
        $fileName = $getData['ddm_doc_name'];

        // Resolve the path WITHOUT reading the file (openFiles() does $disk->get()).
        [$disk, $fullPath] = $this->getFilePath($getData['p_u_username'], $path, $fileName, $root);

        if (!$disk->exists($fullPath)) {
            abort(404, 'File not found');
        }

        $mime = $this->resolveMimeByName($getData['ddm_doc_real_name'] ?: $fileName, $disk->mimeType($fullPath));
        $ext = pathinfo($fileName, PATHINFO_EXTENSION);
        $size = (int) $disk->size($fullPath);

        // Large files (videos, ...) must NOT be base64-encoded into the JSON
        // response: base64_encode($disk->get()) blows past PHP's memory_limit.
        // Hand those back as a stream path the browser can range-request.
        $inlineMax = (int) env('DMS_INLINE_MAX_BYTES', 8 * 1024 * 1024);

        $hasil = [
            'data' => $getData,
            'mime' => $mime,
            'ext' => $ext,
            'filename' => $getData['ddm_doc_real_name'],
            'size' => $size,
            'streamPath' => "dms/documents/{$id}/stream",
            'base64Files' => null,
        ];

        if ($size <= $inlineMax) {
            $hasil['base64Files'] = 'data:' . $mime . ';base64,' . base64_encode($disk->get($fullPath));
        }

        if ($fileOnly) {
            return $hasil;
        }

        return $this->handleResponse($hasil, 'Data Found !!');
    }

    /**
     * Stream a document's raw bytes. Uses a BinaryFileResponse (with HTTP Range
     * / 206 support) when the DMS root is a local disk, so video/audio can be
     * played and seeked in the browser -- without loading the file into PHP
     * memory. Falls back to a plain stream for remote disks (S3/FTP).
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function stream(Request $request, $id)
    {
        $getData = DMSDocMstr::where('id', $id)->with('folder.parentFolders')->first();
        if (!$getData) {
            abort(404, 'File not found');
        }
        $getData = $getData->toArray();

        $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';

        $file = $getData['ddm_doc_name'];
        $realName = $getData['ddm_doc_real_name'];

        // Optional rendition ("?r=720p"): serve the pre-encoded lower-quality
        // file when it exists, otherwise fall back to the original.
        $label = $request->query('r');
        if ($label && array_key_exists($label, $this->videoRenditionTargets())) {
            [$disk, $fullPath] = $this->getFilePath($getData['p_u_username'], $path, $file, $root);
            $rendition = $this->renditionPath($fullPath, $label);
            if ($disk->exists($rendition)) {
                $file = basename($rendition);
                $realName = $this->renditionRealName($getData['ddm_doc_real_name'] ?: $getData['ddm_doc_name'], $label);
            }
        }

        return $this->fileStreamResponse(
            $getData['p_u_username'],
            $path,
            $file,
            $root,
            $realName
        );
    }

    /**
     * Small JPEG preview for image documents, generated once and cached on
     * local storage. Lets folder grids show previews without downloading the
     * multi-MB originals.
     */
    public function thumb(Request $request, $id)
    {
        $width = (int) $request->query('w', 320);
        $thumbPath = $this->thumbnailPath($id, $width);

        if (!$thumbPath) {
            abort(404, 'Thumbnail unavailable');
        }

        return response()->file($thumbPath, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    /**
     * Return the cached thumbnail path for a document, generating it when
     * missing/stale. Null when the document isn't a raster image or the
     * source file can't be read.
     */
    public function thumbnailPath($id, $width = 320)
    {
        $width = max(80, min(640, (int) $width));

        $getData = DMSDocMstr::where('id', $id)->with('folder.parentFolders')->first();
        if (!$getData) {
            return null;
        }
        $getData = $getData->toArray();

        $realName = $getData['ddm_doc_real_name'] ?: $getData['ddm_doc_name'];
        $ext = strtolower(pathinfo($realName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
            return null;
        }

        $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';

        [$disk, $fullPath] = $this->getFilePath(
            $getData['p_u_username'],
            $path,
            $getData['ddm_doc_name'],
            $root
        );

        if (!$disk->exists($fullPath)) {
            return null;
        }

        // Thumbnails live under the public document root so Apache/Cloudflare
        // can serve them as plain static files: no PHP/DB per image, and a
        // thumbnail is shared by every user (and edge-cached) after it exists.
        $dir = public_path('dms-thumbs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            $dir = storage_path('app/dms_thumbs');
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        $thumbPath = $dir . DIRECTORY_SEPARATOR . $id . '_' . $width . '.jpg';

        // One-time migration of thumbnails generated before they lived in the
        // public root, so deploying doesn't re-encode every existing image.
        if (!is_file($thumbPath) && strpos($dir, public_path()) === 0) {
            $legacy = storage_path('app/dms_thumbs' . DIRECTORY_SEPARATOR . $id . '_' . $width . '.jpg');
            if (is_file($legacy)) {
                @copy($legacy, $thumbPath);
            }
        }

        try {
            $srcModified = (int) $disk->lastModified($fullPath);
        } catch (\Throwable $e) {
            $srcModified = time();
        }

        if (!is_file($thumbPath) || filemtime($thumbPath) < $srcModified) {
            if (!$this->generateImageThumbnail($disk, $fullPath, $thumbPath, $width)) {
                return null;
            }
        }

        return $thumbPath;
    }

    /**
     * Download the selected documents (and the contents of the selected
     * folders, recursively) as a single ZIP archive.
     */
    public function bulkDownload(Request $request)
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        $docIds = $this->parseIdList($request->query('ids'));
        $folderIds = $this->parseIdList($request->query('folders'));

        if (!empty($folderIds)) {
            $queue = DMSFolderMstr::whereIn('id', $folderIds)->get();
            $visited = [];

            while ($queue->isNotEmpty()) {
                $folder = $queue->shift();
                if (!$folder || isset($visited[$folder->id])) {
                    continue;
                }
                $visited[$folder->id] = true;

                foreach ($folder->doc()->pluck('id') as $docId) {
                    $docIds[] = $docId;
                }
                foreach ($folder->child()->pluck('id') as $childId) {
                    if (!isset($visited[$childId])) {
                        $child = DMSFolderMstr::find($childId);
                        if ($child) {
                            $queue->push($child);
                        }
                    }
                }
            }
        }

        $docIds = array_values(array_unique(array_map('intval', $docIds)));
        if (empty($docIds)) {
            return response()->json([
                'status' => false,
                'message' => 'No files to download',
            ], 422);
        }

        $maxFiles = (int) env('DMS_BULK_DOWNLOAD_MAX_FILES', 500);
        if (count($docIds) > $maxFiles) {
            return response()->json([
                'status' => false,
                'message' => 'Too many files (' . count($docIds) . '). Select ' . $maxFiles . ' or fewer.',
            ], 422);
        }

        if (!class_exists(\ZipArchive::class)) {
            return response()->json([
                'status' => false,
                'message' => 'ZIP extension is not available on the server',
            ], 500);
        }

        $tmpDir = storage_path('app/tmp');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }
        $zipPath = $tmpDir . DIRECTORY_SEPARATOR . 'dms_' . Str::random(12) . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create archive',
            ], 500);
        }

        $docs = DMSDocMstr::whereIn('id', $docIds)->with('folder.parentFolders')->get();
        $usedNames = [];
        $tempFiles = [];
        $added = 0;

        foreach ($docs as $docModel) {
            $doc = $docModel->toArray();
            $root = empty($doc['folder']) ? $doc['dfm_root_mstr'] : $doc['folder']['dfm_root_mstr'];
            $path = !empty($doc['folder']) ? $this->pathCreator($doc['folder']) : '';

            try {
                [$disk, $fullPath] = $this->getFilePath(
                    $doc['p_u_username'],
                    $path,
                    $doc['ddm_doc_name'],
                    $root
                );

                if (!$disk->exists($fullPath)) {
                    continue;
                }

                [$absolute, $isTemp] = $this->localCopyPath($disk, $fullPath);
                if ($isTemp) {
                    $tempFiles[] = $absolute;
                }

                $name = $this->uniqueArchiveName($doc['ddm_doc_real_name'] ?: $doc['ddm_doc_name'], $usedNames);
                if ($zip->addFile($absolute, $name)) {
                    $added++;
                }
            } catch (\Throwable $e) {
                logger('bulk download skipped file', [
                    'id' => $doc['id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $closed = $zip->close();

        foreach ($tempFiles as $tempFile) {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        if ($closed !== true || $added === 0) {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }

            return response()->json([
                'status' => false,
                'message' => 'No downloadable files were found',
            ], 422);
        }

        return response()->download($zipPath, 'DMS-' . date('Ymd-His') . '.zip', [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    protected function parseIdList($raw)
    {
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }

        $ids = [];
        foreach (explode(',', (string) $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part)) {
                $ids[] = (int) $part;
            }
        }

        return $ids;
    }

    protected function uniqueArchiveName($name, array &$used)
    {
        $name = basename((string) $name);
        $name = preg_replace('/[\\\\\\/:*?"<>|]+/', '_', $name) ?: 'file';

        $candidate = $name;
        $i = 1;
        while (isset($used[strtolower($candidate)])) {
            $info = pathinfo($name);
            $suffix = isset($info['extension']) ? '.' . $info['extension'] : '';
            $base = $info['filename'] ?? 'file';
            $candidate = $base . ' (' . $i . ')' . $suffix;
            $i++;
        }
        $used[strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * List the video quality renditions of a document and whether each is ready.
     */
    public function renditions($id)
    {
        $getData = DMSDocMstr::where('id', $id)->with('folder.parentFolders')->first();
        if (!$getData) {
            abort(404, 'File not found');
        }
        $getData = $getData->toArray();

        $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';
        $realName = $getData['ddm_doc_real_name'] ?: $getData['ddm_doc_name'];

        $isVideo = $this->isVideoName($realName);
        $list = [];

        if ($isVideo) {
            [$disk, $fullPath] = $this->getFilePath($getData['p_u_username'], $path, $getData['ddm_doc_name'], $root);
            foreach ($this->videoRenditionTargets() as $label => $height) {
                $rendition = $this->renditionPath($fullPath, $label);
                $ready = $disk->exists($rendition);

                // ".na" = source is already at/below this height (nothing to make);
                // don't offer it. ".failed" = encode failed; offered as unavailable.
                if (!$ready && $disk->exists($rendition . '.na')) {
                    continue;
                }

                $failed = !$ready && $disk->exists($rendition . '.failed');
                $list[] = [
                    'label' => $label,
                    'height' => $height,
                    'ready' => $ready,
                    'failed' => $failed,
                    'processing' => !$ready && !$failed && $this->isRenditionProcessing($disk, $rendition),
                ];
            }
        }

        return $this->handleResponse([
            'is_video' => $isVideo,
            'renditions' => $list,
        ], 'Renditions');
    }

    /**
     * Kick off background transcoding of every missing rendition (idempotent:
     * a per-rendition lock keeps concurrent viewers from queuing duplicates).
     *
     * Optional `labels` (e.g. "720p,480p" or labels[]) limits which qualities
     * are queued; `?force=1` clears failed markers and retries.
     */
    public function prepareRenditions(Request $request, $id)
    {
        if (!DMSDocMstr::where('id', $id)->exists()) {
            abort(404, 'File not found');
        }

        $labels = $this->parseRenditionLabels($request->input('labels'));
        $this->queueRenditionsForDoc($id, $labels, $request->boolean('force'));

        return $this->renditions($id);
    }

    /**
     * Normalize a requested rendition selection against the supported targets.
     * Returns [] when nothing (or nothing valid) was requested.
     */
    protected function parseRenditionLabels($raw)
    {
        $targets = array_keys($this->videoRenditionTargets());

        if (is_string($raw)) {
            $raw = preg_split('/[,\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
        }

        if (!is_array($raw) || count($raw) === 0) {
            return [];
        }

        return array_values(array_intersect($targets, array_map('strval', $raw)));
    }

    /**
     * Queue the (missing) encodes for a document, handling locks, ".na" and
     * ".failed" markers. $only limits the qualities ([] = all targets).
     * Smallest-first, so a low-bandwidth option becomes usable soonest.
     */
    public function queueRenditionsForDoc($id, array $only = [], $force = false)
    {
        $getData = DMSDocMstr::where('id', $id)->with('folder.parentFolders')->first();
        if (!$getData) {
            return;
        }
        $getData = $getData->toArray();

        $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';
        $realName = $getData['ddm_doc_real_name'] ?: $getData['ddm_doc_name'];

        if (!$this->isVideoName($realName)) {
            return;
        }

        [$disk, $fullPath] = $this->getFilePath($getData['p_u_username'], $path, $getData['ddm_doc_name'], $root);

        $targets = $this->videoRenditionTargets();
        if (!empty($only)) {
            $targets = array_intersect_key($targets, array_flip($only));
        }
        asort($targets);

        foreach ($targets as $label => $height) {
            $rendition = $this->renditionPath($fullPath, $label);

            if ($disk->exists($rendition) || $disk->exists($rendition . '.na')) {
                continue; // already made, or not applicable
            }

            if ($disk->exists($rendition . '.failed')) {
                if (!$force) {
                    continue; // known-bad; don't re-queue on every view
                }
                try {
                    $disk->delete($rendition . '.failed');
                } catch (\Throwable $e) {
                }
            }

            if ($this->isRenditionProcessing($disk, $rendition)) {
                continue;
            }

            try {
                $disk->put($rendition . '.lock', (string) time());
            } catch (\Throwable $e) {
                continue;
            }

            \App\Jobs\DMS\GenerateVideoRendition::dispatch($id, $label, $height)
                ->onQueue(config('dms.rendition_queue', 'renditions'));
        }
    }

    /**
     * Queue the derived assets of a freshly uploaded document: image
     * thumbnails always (cheap, avoids converting photos on first view) and
     * video renditions when the upload asked for them (e.g. "720p,480p").
     */
    protected function queueUploadedDerivatives(Request $req, $docId)
    {
        if (!$docId) {
            return;
        }

        GenerateDocumentThumbnail::dispatch($docId);

        if (!$req->filled('renditions')) {
            return;
        }

        $labels = $this->parseRenditionLabels($req->input('renditions'));
        if (count($labels) > 0) {
            $this->queueRenditionsForDoc($docId, $labels);
        }
    }

    /**
     * Transcode one rendition (runs inside the queue job). Cleans up its lock
     * and never upscales a source that is already at/below the target height.
     */
    public function generateVideoRendition($id, $label, $height)
    {
        $getData = DMSDocMstr::where('id', $id)->with('folder.parentFolders')->first();
        if (!$getData) {
            return;
        }
        $getData = $getData->toArray();

        $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
        $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';

        [$disk, $fullPath] = $this->getFilePath($getData['p_u_username'], $path, $getData['ddm_doc_name'], $root);
        $rendition = $this->renditionPath($fullPath, $label);
        $lock = $rendition . '.lock';
        $failedMarker = $rendition . '.failed';
        $naMarker = $rendition . '.na';

        if ($disk->exists($rendition)) {
            try {
                $disk->delete($lock);
            } catch (\Throwable $e) {
            }
            return;
        }

        $srcPath = null;
        $isTempSrc = false;
        $tmpOut = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('dms_out_', true) . '.mp4';
        $failed = false;

        try {
            // Fetch/mount the source inside the try so a copy failure still
            // clears the lock and marks the rendition failed.
            [$srcPath, $isTempSrc] = $this->localCopyPath($disk, $fullPath);

            $srcHeight = $this->probeVideoHeight($srcPath);
            if ($srcHeight <= 0) {
                logger('generateVideoRendition: unreadable video', ['doc' => $id, 'label' => $label]);
                $failed = true;
                return;
            }
            if ($srcHeight <= (int) $height) {
                // Never upscale: the original is already at (or below) this
                // quality, so this rendition is not applicable.
                try {
                    $disk->put($naMarker, (string) time());
                } catch (\Throwable $e) {
                }
                return;
            }

            if (!$this->runFfmpeg($srcPath, $tmpOut, (int) $height) || !is_file($tmpOut) || filesize($tmpOut) === 0) {
                logger('generateVideoRendition: encode failed', ['doc' => $id, 'label' => $label]);
                $failed = true;
                return;
            }

            $stream = fopen($tmpOut, 'rb');
            $written = @$disk->writeStream($rendition, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($written === false || !$disk->exists($rendition)) {
                logger('generateVideoRendition: write failed', ['doc' => $id, 'label' => $label]);
                try {
                    $disk->delete($rendition);
                } catch (\Throwable $e) {
                }
                $failed = true;
                return;
            }
            try {
                $disk->delete($failedMarker);
            } catch (\Throwable $e) {
            }
        } catch (\Throwable $e) {
            logger('generateVideoRendition: exception', ['doc' => $id, 'label' => $label, 'error' => $e->getMessage()]);
            $failed = true;
        } finally {
            if ($failed) {
                // Remember the failure so prepare() stops re-queuing this
                // rendition on every view (recoverable with ?force=1).
                try {
                    $disk->put($failedMarker, (string) time());
                } catch (\Throwable $e) {
                }
            }
            if ($isTempSrc && $srcPath && is_file($srcPath)) {
                @unlink($srcPath);
            }
            if (is_file($tmpOut)) {
                @unlink($tmpOut);
            }
            try {
                $disk->delete($lock);
            } catch (\Throwable $e) {
            }
        }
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
        $doc = DMSDocMstr::with('folder')->find($id);

        if (!$doc) {
            return $this->handleError('File not found', [], 404);
        }

        $username = $request->header('username') ?: $request->input('p_u_username') ?: $request->input('username');

        if (empty($username)) {
            return $this->handleError('Unauthorized', [], 401);
        }

        $isOwner = in_array($doc->p_u_username, array_values(array_unique([
            $username,
            $this->getAliasFolderbyAuthor($username, 'user'),
        ])), true);

        $canEdit = $isOwner || ($doc->folder && $this->canModifyFolder($doc->folder, $username));

        if (!$canEdit) {
            return $this->handleError('You do not have write access to this shared folder.', [], 403);
        }

        $validated = $request->validate([
            'ddm_title' => 'nullable|string|max:200',
            'ddm_desc' => 'nullable|string|max:1000',
            'ddm_doc_real_name' => 'nullable|string|max:255',
        ]);

        $updates = [
            'ddm_title' => $validated['ddm_title'] ?? null,
            'ddm_desc' => $validated['ddm_desc'] ?? null,
        ];

        // Optional rename (display name; physical file only when it is stored
        // under the real name, e.g. "source" roots).
        if ($request->filled('ddm_doc_real_name')) {
            $oldName = (string) $doc->ddm_doc_real_name;
            $extension = pathinfo($oldName, PATHINFO_EXTENSION);
            $newName = $this->sanitizeDmsName($validated['ddm_doc_real_name'], $extension);

            if ($newName === '') {
                return $this->handleError('Invalid file name.', [], 422);
            }

            if ($newName !== $oldName) {
                $alreadyExists = DMSDocMstr::where('p_u_username', $doc->p_u_username)
                    ->where('dfm_id', $doc->dfm_id)
                    ->where('id', '<>', $doc->id)
                    ->whereRaw('LOWER(ddm_doc_real_name) = ?', [mb_strtolower($newName)])
                    ->exists();

                if ($alreadyExists) {
                    return $this->handleError('A file with that name already exists in this folder.', [], 422);
                }

                try {
                    $path = !empty($doc->folder)
                        ? $this->pathCreator($doc->folder->toArray())
                        : '';
                    [$disk, $fullPath] = $this->getFilePath(
                        $doc->p_u_username,
                        $path,
                        $doc->ddm_doc_name ?: $oldName,
                        $doc->dfm_root_mstr
                    );

                    if ($disk->exists($fullPath) && basename($fullPath) === $oldName) {
                        $dir = dirname($fullPath);
                        $newFullPath = ($dir !== '.' ? trim(str_replace('\\', '/', $dir), '/') . '/' : '') . $newName;
                        $disk->move($fullPath, $newFullPath);
                        $updates['ddm_doc_name'] = $newName;
                    }
                } catch (\Throwable $e) {
                    logger()->error('DMS file rename failed', [
                        'doc_id' => $doc->id,
                        'old' => $oldName,
                        'new' => $newName,
                        'error' => $e->getMessage(),
                    ]);

                    return $this->handleError('Rename failed: ' . $e->getMessage(), [], 500);
                }

                $updates['ddm_doc_real_name'] = $newName;
            }
        }

        $doc->update($updates);

        return $this->handleResponse($doc->fresh(), 'File updated');
    }

    /**
     * Move selected files or folders into another folder (or to the root).
     *
     * POST dms/move { type: file|folder, ids: [...], dfm_id: <target|null> }
     * Only items owned by the caller can be moved, into a target of the same
     * owner and root, so the on-disk base path never changes.
     */
    public function move(Request $request)
    {
        $validated = $request->validate([
            'type' => 'required|in:file,folder',
            'ids' => 'required|array|min:1',
            'dfm_id' => 'nullable',
        ]);

        $username = $request->header('username') ?: $request->input('p_u_username') ?: $request->input('username');

        if (empty($username)) {
            return $this->handleError('Unauthorized', [], 401);
        }

        $alias = $this->getAliasFolderbyAuthor($username, 'user');
        $identities = array_values(array_unique([$username, $alias]));

        $targetId = $validated['dfm_id'] ? (int) $validated['dfm_id'] : null;
        $target = $targetId ? DMSFolderMstr::with('parentFolders')->find($targetId) : null;

        if ($targetId && !$target) {
            return $this->handleError('Target folder not found.', [], 404);
        }

        if ($target && !in_array($target->p_u_username, $identities, true)) {
            return $this->handleError('You can only move items into your own folders.', [], 403);
        }

        $targetRoot = $target ? $target->dfm_root_mstr : null;
        $targetPath = $target ? $this->pathCreator($target->toArray()) : '';

        $moved = 0;
        $errors = [];

        foreach ($validated['ids'] as $rawId) {
            $id = (int) $rawId;

            if (!$id) {
                continue;
            }

            try {
                if ($validated['type'] === 'folder') {
                    $item = DMSFolderMstr::with('parentFolders')->find($id);

                    if (!$item) {
                        $errors[] = "Folder #{$id} not found";
                        continue;
                    }

                    if (!in_array($item->p_u_username, $identities, true)) {
                        $errors[] = "Folder \"{$item->dfm_folder_name}\" is not yours";
                        continue;
                    }

                    if ($target && $target->p_u_username !== $item->p_u_username) {
                        $errors[] = "Folder \"{$item->dfm_folder_name}\" belongs to another owner";
                        continue;
                    }

                    if ($targetRoot && $item->dfm_root_mstr !== $targetRoot) {
                        $errors[] = "Folder \"{$item->dfm_folder_name}\" is in another root";
                        continue;
                    }

                    // Cannot move a folder into itself or one of its descendants.
                    if ($target && ($target->id === $item->id || $this->isFolderDescendantOf($target, $item->id))) {
                        $errors[] = "Cannot move \"{$item->dfm_folder_name}\" into itself";
                        continue;
                    }

                    $collision = DMSFolderMstr::where('p_u_username', $item->p_u_username)
                        ->where('dfm_root_mstr', $item->dfm_root_mstr)
                        ->where('dfm_parent_id', $targetId)
                        ->where('id', '<>', $item->id)
                        ->whereRaw('LOWER(dfm_folder_name) = ?', [mb_strtolower($item->dfm_folder_name)])
                        ->exists();

                    if ($collision) {
                        $errors[] = "A folder \"{$item->dfm_folder_name}\" already exists in the target";
                        continue;
                    }

                    $oldPath = $this->pathCreator($item->toArray());
                    $newPath = ($targetPath !== '' ? $targetPath . '/' : '') . $item->dfm_folder_name;

                    if (trim($oldPath, '/') !== trim($newPath, '/')) {
                        $this->moveOnDisk(
                            $item->p_u_username,
                            $item->dfm_root_mstr,
                            $oldPath,
                            $newPath
                        );
                    }

                    $item->update(['dfm_parent_id' => $targetId]);
                    $moved++;
                } else {
                    $item = DMSDocMstr::with('folder.parentFolders')->find($id);

                    if (!$item) {
                        $errors[] = "File #{$id} not found";
                        continue;
                    }

                    if (!in_array($item->p_u_username, $identities, true)) {
                        $errors[] = "File \"{$item->ddm_doc_real_name}\" is not yours";
                        continue;
                    }

                    if ($target && $target->p_u_username !== $item->p_u_username) {
                        $errors[] = "File \"{$item->ddm_doc_real_name}\" belongs to another owner";
                        continue;
                    }

                    if ($targetRoot && $item->dfm_root_mstr !== $targetRoot) {
                        $errors[] = "File \"{$item->ddm_doc_real_name}\" is in another root";
                        continue;
                    }

                    $collision = DMSDocMstr::where('p_u_username', $item->p_u_username)
                        ->where('dfm_id', $targetId)
                        ->where('id', '<>', $item->id)
                        ->whereRaw('LOWER(ddm_doc_real_name) = ?', [mb_strtolower((string) $item->ddm_doc_real_name)])
                        ->exists();

                    if ($collision) {
                        $errors[] = "A file \"{$item->ddm_doc_real_name}\" already exists in the target";
                        continue;
                    }

                    $fileName = $item->ddm_doc_name ?: $item->ddm_doc_real_name;
                    $oldFolderPath = !empty($item->folder) ? $this->pathCreator($item->folder->toArray()) : '';
                    $oldPath = trim($oldFolderPath . '/' . $fileName, '/');
                    $newPath = trim((($targetPath !== '' ? $targetPath . '/' : '') . $fileName), '/');

                    if ($oldPath !== $newPath) {
                        $this->moveOnDisk(
                            $item->p_u_username,
                            $item->dfm_root_mstr,
                            $oldPath,
                            $newPath
                        );
                    }

                    $item->update(['dfm_id' => $targetId]);
                    $moved++;
                }
            } catch (\Throwable $e) {
                logger()->error('DMS move failed', [
                    'type' => $validated['type'],
                    'id' => $id,
                    'target' => $targetId,
                    'error' => $e->getMessage(),
                ]);

                $errors[] = $e->getMessage();
            }
        }

        return $this->handleResponse([
            'moved' => $moved,
            'errors' => $errors,
        ], $moved > 0 ? 'Moved successfully' : 'Nothing moved');
    }

    /**
     * True when $folder is inside the tree of $ancestorId.
     */
    private function isFolderDescendantOf($folder, $ancestorId)
    {
        $current = $folder->dfm_parent_id ? DMSFolderMstr::find($folder->dfm_parent_id) : null;
        $guard = 0;

        while ($current && $guard++ < 200) {
            if ((int) $current->id === (int) $ancestorId) {
                return true;
            }

            $current = $current->dfm_parent_id ? DMSFolderMstr::find($current->dfm_parent_id) : null;
        }

        return false;
    }

    /**
     * Move a file/folder on disk (paths are relative to the author's disk root).
     */
    private function moveOnDisk($author, $root, $oldPath, $newPath)
    {
        $disk = $this->getDiskAlias($author, $root);
        $base = trim($this->getAliasFolderbyAuthor($author), '/');
        $oldRel = trim($base . '/' . ltrim($oldPath, '/'), '/');
        $newRel = trim($base . '/' . ltrim($newPath, '/'), '/');

        if ($oldRel === $newRel) {
            return;
        }

        if ($disk->directoryExists($oldRel)) {
            $disk->move($oldRel, $newRel);
            return;
        }

        if ($disk->exists($oldRel)) {
            $disk->move($oldRel, $newRel);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Version history
    |--------------------------------------------------------------------------
    | `dms_doc_mstr` always holds the CURRENT file; older revisions live under
    | {folder}/__versions/{ddm_id}/v{n}_{name} on the same disk/root.
    */

    public function versions(Request $request, $id)
    {
        $doc = DMSDocMstr::with('folder.parentFolders')->find($id);

        if (!$doc) {
            return $this->handleError('File not found', [], 404);
        }

        if (!$this->canReadDocument($doc, $request->header('username'))) {
            return $this->handleError('You do not have access to this file.', [], 403);
        }

        $versions = DMSDocVersion::where('ddm_id', $doc->id)
            ->orderByDesc('ddmv_no')
            ->get();

        return $this->handleResponse([
            'current' => [
                'doc_id' => (int) $doc->id,
                'name' => $doc->ddm_doc_real_name,
                'size' => (int) $doc->ddm_doc_size,
                'updated_at' => $doc->updated_at,
            ],
            'versions' => $versions,
        ], 'Data Found !');
    }

    public function storeVersion(Request $request, $id)
    {
        $request->validate([
            'file' => 'required|file',
            'note' => 'nullable|string|max:500',
        ]);

        $doc = DMSDocMstr::with('folder.parentFolders')->find($id);

        if (!$doc) {
            return $this->handleError('File not found', [], 404);
        }

        $username = $request->header('username') ?: $request->input('p_u_username') ?: $request->input('username');

        if (!$this->canModifyDocument($doc, $username)) {
            return $this->handleError('You do not have write access to this file.', [], 403);
        }

        $file = $request->file('file');
        $base = trim($this->getAliasFolderbyAuthor($doc->p_u_username), '/');
        $folderPath = !empty($doc->folder) ? $this->pathCreator($doc->folder->toArray()) : '';
        $storedName = $doc->ddm_doc_name ?: $doc->ddm_doc_real_name;
        $disk = $this->getDiskAlias($doc->p_u_username, $doc->dfm_root_mstr);

        $currentRel = trim($base . '/' . ($folderPath !== '' ? $folderPath . '/' : '') . $storedName, '/');

        if (!$disk->exists($currentRel)) {
            return $this->handleError('The current file is missing on the storage.', [], 500);
        }

        $nextNo = (int) (DMSDocVersion::where('ddm_id', $doc->id)->max('ddmv_no') ?? 0);

        // First new version: snapshot the current file as v1.
        if ($nextNo === 0) {
            $v1Name = 'v1_' . $storedName;
            $v1Rel = $this->versionRelPath($base, $folderPath, $doc->id, $v1Name);

            $disk->copy($currentRel, $v1Rel);

            DMSDocVersion::create([
                'ddm_id' => $doc->id,
                'ddmv_no' => 1,
                'ddmv_doc_name' => $storedName,
                'ddmv_doc_real_name' => $doc->ddm_doc_real_name,
                'ddmv_doc_size' => $doc->ddm_doc_size,
                'ddmv_note' => 'Initial version',
                'p_u_username' => $doc->p_u_username,
            ]);

            $nextNo = 1;
        }

        // Overwrite the current file (keeps its physical name so links and
        // renditions keep working).
        $dir = dirname($currentRel);
        $disk->putFileAs($dir === '.' ? '' : $dir, $file, basename($currentRel));

        $newNo = $nextNo + 1;

        $doc->update([
            'ddm_doc_real_name' => $file->getClientOriginalName(),
            'ddm_doc_size' => $disk->size($currentRel),
        ]);

        $version = DMSDocVersion::create([
            'ddm_id' => $doc->id,
            'ddmv_no' => $newNo,
            'ddmv_doc_name' => $storedName,
            'ddmv_doc_real_name' => $file->getClientOriginalName(),
            'ddmv_doc_size' => $disk->size($currentRel),
            'ddmv_note' => $request->input('note'),
            'p_u_username' => $username,
        ]);

        try {
            GenerateDocumentThumbnail::dispatch($doc->id);
        } catch (\Throwable $e) {
            logger()->warning('DMS version thumbnail refresh failed: ' . $e->getMessage());
        }

        return $this->handleResponse($version, 'New version uploaded');
    }

    public function downloadVersion(Request $request, $id, $vid)
    {
        $doc = DMSDocMstr::with('folder.parentFolders')->find($id);

        if (!$doc) {
            return $this->handleError('File not found', [], 404);
        }

        if (!$this->canReadDocument($doc, $request->header('username'))) {
            return $this->handleError('You do not have access to this file.', [], 403);
        }

        $version = DMSDocVersion::where('ddm_id', $doc->id)->find($vid);

        if (!$version) {
            return $this->handleError('Version not found', [], 404);
        }

        $base = trim($this->getAliasFolderbyAuthor($doc->p_u_username), '/');
        $folderPath = !empty($doc->folder) ? $this->pathCreator($doc->folder->toArray()) : '';
        $rel = $this->versionRelPath($base, $folderPath, $doc->id, 'v' . $version->ddmv_no . '_' . $version->ddmv_doc_name);

        $disk = $this->getDiskAlias($doc->p_u_username, $doc->dfm_root_mstr);

        if (!$disk->exists($rel)) {
            return $this->handleError('Version file is missing on the storage.', [], 404);
        }

        return $disk->download($rel, $version->ddmv_doc_real_name ?: basename($rel));
    }

    public function restoreVersion(Request $request, $id, $vid)
    {
        $doc = DMSDocMstr::with('folder.parentFolders')->find($id);

        if (!$doc) {
            return $this->handleError('File not found', [], 404);
        }

        $username = $request->header('username') ?: $request->input('p_u_username') ?: $request->input('username');

        if (!$this->canModifyDocument($doc, $username)) {
            return $this->handleError('You do not have write access to this file.', [], 403);
        }

        $version = DMSDocVersion::where('ddm_id', $doc->id)->find($vid);

        if (!$version) {
            return $this->handleError('Version not found', [], 404);
        }

        $base = trim($this->getAliasFolderbyAuthor($doc->p_u_username), '/');
        $folderPath = !empty($doc->folder) ? $this->pathCreator($doc->folder->toArray()) : '';
        $storedName = $doc->ddm_doc_name ?: $doc->ddm_doc_real_name;
        $currentRel = trim($base . '/' . ($folderPath !== '' ? $folderPath . '/' : '') . $storedName, '/');
        $versionRel = $this->versionRelPath($base, $folderPath, $doc->id, 'v' . $version->ddmv_no . '_' . $version->ddmv_doc_name);

        $disk = $this->getDiskAlias($doc->p_u_username, $doc->dfm_root_mstr);

        if (!$disk->exists($versionRel)) {
            return $this->handleError('Version file is missing on the storage.', [], 404);
        }

        $nextNo = (int) (DMSDocVersion::where('ddm_id', $doc->id)->max('ddmv_no') ?? 0);

        // Snapshot the current content before replacing it (append-only history).
        $snapshotName = 'v' . ($nextNo + 1) . '_' . $storedName;
        $snapshotRel = $this->versionRelPath($base, $folderPath, $doc->id, $snapshotName);

        if ($disk->exists($currentRel)) {
            $disk->copy($currentRel, $snapshotRel);

            DMSDocVersion::create([
                'ddm_id' => $doc->id,
                'ddmv_no' => $nextNo + 1,
                'ddmv_doc_name' => $storedName,
                'ddmv_doc_real_name' => $doc->ddm_doc_real_name,
                'ddmv_doc_size' => $doc->ddm_doc_size,
                'ddmv_note' => 'Snapshot before restoring v' . $version->ddmv_no,
                'p_u_username' => $username,
            ]);
        }

        $disk->copy($versionRel, $currentRel);

        $doc->update([
            'ddm_doc_real_name' => $version->ddmv_doc_real_name ?: $doc->ddm_doc_real_name,
            'ddm_doc_size' => $disk->size($currentRel),
        ]);

        try {
            GenerateDocumentThumbnail::dispatch($doc->id);
        } catch (\Throwable $e) {
            logger()->warning('DMS restore thumbnail refresh failed: ' . $e->getMessage());
        }

        return $this->handleResponse([
            'restored_from' => (int) $version->ddmv_no,
            'current_name' => $doc->fresh()->ddm_doc_real_name,
        ], 'Version restored');
    }

    private function versionRelPath($base, $folderPath, $docId, $fileName)
    {
        return trim(
            $base
            . '/' . ($folderPath !== '' ? $folderPath . '/' : '')
            . '__versions/' . $docId . '/' . $fileName,
            '/'
        );
    }

    private function canReadDocument($doc, $username)
    {
        if (empty($username)) {
            return false;
        }

        $alias = $this->getAliasFolderbyAuthor($username, 'user');
        $identities = array_values(array_unique(array_filter([$username, $alias])));

        if (in_array($doc->p_u_username, $identities, true)) {
            return true;
        }

        $audience = array_values(array_unique(array_merge(
            ['all'],
            $identities,
            $this->roleShareTokens($identities)
        )));

        return DMSShareDet::where(function ($q) use ($doc) {
            $q->where('ddm_id', $doc->id);

            if (!empty($doc->dfm_id)) {
                $q->orWhere('dfm_id', $doc->dfm_id);
            }
        })->whereIn('ddfus_p_u_username', $audience)->exists();
    }

    private function canModifyDocument($doc, $username)
    {
        if (empty($username)) {
            return false;
        }

        $alias = $this->getAliasFolderbyAuthor($username, 'user');

        if (in_array($doc->p_u_username, [$username, $alias], true)) {
            return true;
        }

        return !empty($doc->folder) && $this->canModifyFolder($doc->folder, $username);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, $id)
    {
        $splitID = explode(",", base64_decode($id));

        // Never delete a file the caller only has read access to.
        foreach ($splitID as $docId) {
            $doc = DMSDocMstr::with('folder')->find($docId);

            if (
                $doc && $doc->folder && $request->header('username')
                && !$this->canModifyFolder($doc->folder, $request->header('username'))
            ) {
                return $this->handleError('You do not have write access to this shared folder.', [], 403);
            }
        }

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

                // Drop the version history of the deleted file.
                DMSDocVersion::where('ddm_id', $value['id'])->delete();

                try {
                    $base = trim($this->getAliasFolderbyAuthor($value['p_u_username']), '/');
                    $folderPath = !empty($value['folder']) ? $this->pathCreator($value['folder']) : '';
                    $versionsRel = trim($base . '/' . ($folderPath !== '' ? $folderPath . '/' : '') . '__versions/' . $value['id'], '/');

                    $disk = $this->getDiskAlias($value['p_u_username'], $value['dfm_root_mstr']);

                    if ($disk->directoryExists($versionsRel)) {
                        $disk->deleteDirectory($versionsRel);
                    }
                } catch (\Throwable $e) {
                    logger()->warning('DMS delete version folder failed: ' . $e->getMessage());
                }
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
