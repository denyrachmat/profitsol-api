<?php

namespace App\Traits\DMS;

use App\Models\DMS\DMSFolderMstr;
use App\Models\DMS\DMSDocMstr;
use App\Models\DMS\DMSFolderRootMstr;
use App\Models\DMS\DMSDocRootMstr;
use App\Models\DMS\DMSShareDet;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Config;
use Illuminate\Http\Request;
use App\Models\CMS\FormMaster;
use App\Traits\PORTAL\GencodeTraits;
use App\Models\PORTAL\PortalRoleUserMap;
use Illuminate\Filesystem\FilesystemAdapter;

trait FolderDocumentTraits
{
    use GencodeTraits;
    /** Last resolved scan path from browsePath(), for debugging. */
    public $browseScanPath = '';
    /** Memoized folder ancestry rows for path labels (per request). */
    protected $folderPathCache = [];
    public function getFolder($author, $idParentFolder = 0, $root = '', $isFetchAll = false, $isFetchShared = true, $id = 0, $sharedOnly = false)
    {
        set_time_limit(60);
        $users = $this->getAliasFolderbyAuthor($author, 'user');

        // return $users;
        $dataFolder = DMSFolderMstr::with('shared')
            ->where('p_u_username', $users)
            // ->whereDoesntHave('shared')
            ->orderBy('dfm_folder_name');

        // Own items are ALWAYS listed (shared or not): sharing something must
        // never make it disappear from its owner's own tree. `sharedOnly` is
        // only used by pickers that specifically want "items with a share".
        if ($sharedOnly) {
            $dataFolder->whereHas('shared');
        }

        if ($isFetchAll) {
            $dataFolder->with('doc.shared')
                ->with([
                    'childFolders' => function ($q) {
                        $q->orderBy('dfm_folder_name');

                    }
                ]);
        }

        if (!empty($root)) {
            $dataFolder->where('dfm_root_mstr', $root);
        }

        $docs = [];
        if ($idParentFolder > 0) {
            $dataFolder->where('dfm_parent_id', $idParentFolder);
            $docs = $this->getDoc($author, 0, $idParentFolder, $root);
        } elseif ($idParentFolder == 0) {
            $dataFolder->whereNull('dfm_parent_id');
            $docs = $this->getDoc($author, 0, 0, $root);
        }

        if ($id > 0) {
            $dataFolder->where('id', $id);
        }

        $getSharedHeader = DMSShareDet::select(
            'dfm_id',
            'p_u_username',
            'ddm_id',
        )
            ->groupBy(
                'dfm_id',
                'p_u_username',
                'ddm_id',
            );

        // INBOUND only: items other people shared with this user. Their own
        // (outbound) shares are already part of the normal listing above, so
        // merging them here would duplicate them at the root level.
        $getShared = (clone $getSharedHeader)->whereIn('ddfus_p_u_username', $this->shareAudience($author, $users))
            ->where('p_u_username', '<>', $users)
            ->get()
            ->toArray();

        // return $getShared;
        $dataShared = [];

        if ($isFetchShared && $idParentFolder == 0) {
            foreach ($getShared as $item) {
                // If Shared is Folder
                if (!empty($item['dfm_id'])) {
                    $getFolder = $this->getFolder($item['p_u_username'], -1, '', false, false, $item['dfm_id'], true)['child_folders'];

                    if (count($getFolder) > 0) {
                        foreach ($getFolder as $folder) {
                            $dataShared[] = $folder;
                        }
                    }
                }

                // If Shared is File
                if (!empty($item['ddm_id'])) {
                    $getDoc = $this->getDoc(
                        $item['p_u_username'],
                        $item['ddm_id'],
                        -1,
                        '',
                        true
                    );

                    if (count($getDoc) > 0) {
                        // $dataShared[] = $getDoc ;
                        foreach ($getDoc as $doc) {
                            $dataShared[] = $doc;
                        }
                    }
                }
            }
        }

        $formsCheck = FormMaster::where('cfm_type', 'files')->get();
        $listFilesOnForms = [];
        foreach ($formsCheck as $form) {
            $files[$form->cfmt_id] = [
                'idForms' => $form->cfmt_id,
                'files' => json_decode($form->cfm_content)->files ?? []
            ];
            if (is_array($files[$form->cfmt_id]['files'])) {
                $listFilesOnForms[] = $files[$form->cfmt_id];
            }
        }

        $dataFolder = $dataFolder->get()->map(function ($item) use ($listFilesOnForms, $sharedOnly) {
            $sharePointData = $this->getDataGencode('DMS_SHAREPOINT_SHARED', [
                'pgm_value' => $item->id,
            ], [
                'sites' => 'pgm_value2|string',
                'url' => 'pgm_value3|string'
            ], [], true);

            $idNya = $item->id;

            // return $listFilesOnForms;
            $filterByID = array_values(array_filter($listFilesOnForms, function ($valueDet) use ($idNya) {
                return count(array_filter($valueDet['files'], function ($file) use ($idNya) {
                    return $file->id == $idNya;
                })) > 0;
            }));

            $isSharedRow = $sharedOnly
                || (isset($item->shared) && count($item->shared) > 0);
            $pathInfo = $isSharedRow
                ? $this->pathInfoForFolder($item->dfm_parent_id)
                : ['path' => '', 'path_parts' => []];

            return array_merge(
                $item->toArray(),
                [
                    'sent_to_fp' => $filterByID,
                    'from_sharepoint' => $sharePointData ? true : false,
                    'sites' => $sharePointData ? json_decode($sharePointData['sites']) : '',
                    'url' => $sharePointData['url'] ?? '',
                    'type' => 'folder',
                    'path' => $pathInfo['path'],
                    'path_parts' => $pathInfo['path_parts'],
                ]
            );
        })->toArray();

        return [
            'child_folders' => array_values(array_filter(
                array_merge($dataFolder, $dataShared),
                function ($item) {
                    return isset($item['type']) && $item['type'] === 'folder';
                }
            )),
            'doc' => array_values(array_filter(
                array_merge($docs, $dataShared),
                function ($item) {
                    return isset($item['type']) && $item['type'] === 'file';
                }
            )),
            'author' => $this->getAliasFolderbyAuthor($author, 'user')
        ];
    }

    public function getDoc($author, $id = 0, $idFolder = 0, $root = '', $sharedOnly = false)
    {
        $users = $this->getAliasFolderbyAuthor($author, 'user');

        $dataFiles = DMSDocMstr::where('p_u_username', $users)->with('shared');

        // Same rule as folders: a shared file stays visible to its owner.
        if ($sharedOnly) {
            $dataFiles->whereHas('shared');
        }

        if (!empty($root)) {
            $dataFiles->where('dfm_root_mstr', $root);
        }

        if (!empty($id)) {
            $dataFiles->where('id', $id);
        }

        if (!empty($idFolder) && $idFolder > 0) {
            $dataFiles->where('dfm_id', $idFolder);
        } elseif ($idFolder === 0) {
            $dataFiles->whereNull('dfm_id');
        }

        $formsCheck = FormMaster::where('cfm_type', 'files')->get();
        $listFilesOnForms = [];
        foreach ($formsCheck as $form) {
            $files[$form->cfmt_id] = [
                'idForms' => $form->cfmt_id,
                'files' => json_decode($form->cfm_content)->files ?? []
            ];
            if (is_array($files[$form->cfmt_id]['files'])) {
                $listFilesOnForms[] = $files[$form->cfmt_id];
            }
        }

        return $dataFiles->get()->map(function ($item) use ($id, $sharedOnly, $listFilesOnForms) {
            $sharePointData = $this->getDataGencode('DMS_SHAREPOINT_SHARED', [
                'pgm_value' => $item->id,
            ], [
                'sites' => 'pgm_value2|string',
                'url' => 'pgm_value3|string'
            ], [], true);

            $dataShared = [];
            if ($sharedOnly) {
                $dataShared = DMSShareDet::where('ddm_id', $item->id)
                    ->first()
                        ?->toArray();
            }

            $idNya = $item->id;

            $filterByID = array_values(array_filter($listFilesOnForms, function ($valueDet) use ($idNya) {
                return count(array_filter($valueDet['files'], function ($file) use ($idNya) {
                    return $file->id == $idNya;
                })) > 0;
            }));

            $isSharedRow = $sharedOnly
                || (isset($item->shared) && count($item->shared) > 0);
            $pathInfo = $isSharedRow
                ? $this->pathInfoForFolder($item->dfm_id)
                : ['path' => '', 'path_parts' => []];

            return array_merge(
                $item->toArray(),
                [
                    'sent_to_fp' => $filterByID,
                    'type' => 'file',
                    'from_sharepoint' => $sharePointData ? true : false,
                    'sites' => $sharePointData ? json_decode($sharePointData['sites']) : '',
                    'path' => $pathInfo['path'],
                    'path_parts' => $pathInfo['path_parts'],
                    'url' => isset($sharePointData['url'])
                        ? $sharePointData['url']
                        : ($sharedOnly
                            ? env('APP_URL') . '/api/dms/documentsRoots/getSharedFilesFolder/' . $dataShared['ddfus_token'] . '/' . $dataShared['id']
                            : '')
                ]
            );
        })->toArray();
    }

    public function getAllFolder($author, $root = '')
    {
        return Storage::disk($this->getAliasFolderbyAuthor($author, 'root', $root))->allFiles();
    }

    public function getDiskAlias($author, $source)
    {
        $getMapping = DMSFolderRootMstr::where('p_u_username', $author)->where('dudrm_source', $source)->first();
        // fallback to alias user if mapping not found for original author
        if (!$getMapping) {
            $aliasUser = $this->getAliasFolderbyAuthor($author, 'user');
            if ($aliasUser !== $author) {
                $getMapping = DMSFolderRootMstr::where('p_u_username', $aliasUser)->where('dudrm_source', $source)->first();
            }
        }
        if (!$getMapping) {
            logger()->warning('getDiskAlias mapping not found', ['author' => $author, 'source' => $source]);
            abort(404, "Disk mapping not found for user {$author} / source {$source}");
        }
        return $this->installDisk($getMapping->dudrm_source);
    }

    public function getPathRoot($author, $source)
    {
        $getMapping = DMSFolderRootMstr::where('p_u_username', $author)->where('dudrm_source', $source)->first();

        $this->installDisk($getMapping->dudrm_source);

        $getRoot = DMSDocRootMstr::where('ddrm_name', $getMapping->dudrm_source)->first();

        return $getRoot ? $getRoot->ddrm_root : null;
    }

    public function getAliasFolderbyAuthor($author, $data = 'path', $root = '')
    {
        $checkRootAliasTest = DMSFolderRootMstr::where('p_u_username', $author)->first();

        $checkRootAlias = null;
        if (!empty($checkRootAliasTest->dudrm_alias_username)) {
            $checkRootAlias = DMSFolderRootMstr::where('p_u_username', $checkRootAliasTest->dudrm_alias_username)->first();
        }

        $users = empty($checkRootAlias)
            ? $author
            : ($data === 'user'
                ? $checkRootAlias->p_u_username
                : ($checkRootAlias->dudrm_path)
            );

        // return $users;

        if (empty($root)) {
            // logger($users);
            $root = empty($checkRootAlias->dudrm_source)
                ? 'data_folder'
                : $checkRootAlias->dudrm_source;

            // $checkID = DMSDocRootMstr::where('ddrm_name', $root)->first();

            // logger($root);
            // if ($checkID) {
            //     $this->installDisk($checkID->id);
            // }
        } else {
            $checkID = DMSDocRootMstr::where('ddrm_name', $root)->first();
            if ($checkID) {
                $this->installDisk($checkID->ddrm_name);
            }
        }

        $isUseRealNameFile = empty($checkRootAlias)
            ? 0
            : $checkRootAlias->dudrm_use_real_nm;

        return $data === 'path' || $data === 'user' || $data === 'source'
            ? ($data === 'source'
                ? $isUseRealNameFile
                : $users
            )
            : $root;
    }

    public function pathCreator($data, $hasil = '')
    {
        $hasil = $data['dfm_folder_name'];
        if (!empty($data['parent_folders'])) {
            return $this->pathCreator($data['parent_folders'], $data['dfm_folder_name']) . '/' . $hasil;
        }

        return $hasil;
    }

    /**
     * Human-readable ancestry for a folder id (root-most first).
     * Memoized per request; used to disambiguate duplicate names.
     */
    public function pathInfoForFolder($folderId)
    {
        $parts = [];
        $current = is_numeric($folderId) ? (int) $folderId : 0;
        $guard = 0;

        while ($current > 0 && $guard++ < 200) {
            if (!array_key_exists($current, $this->folderPathCache)) {
                $row = DMSFolderMstr::select('id', 'dfm_folder_name', 'dfm_parent_id')->find($current);
                $this->folderPathCache[$current] = $row
                    ? [
                        'label' => $row->dfm_folder_name,
                        'parent' => (int) ($row->dfm_parent_id ?? 0),
                    ]
                    : null;
            }

            $row = $this->folderPathCache[$current];
            if (!$row) {
                break;
            }

            array_unshift($parts, ['id' => $current, 'label' => $row['label']]);
            $current = $row['parent'];
        }

        return [
            'path' => implode(' / ', array_column($parts, 'label')),
            'path_parts' => $parts,
        ];
    }

    /**
     * Normalise a user-supplied file/folder name: no path separators, no
     * characters Windows forbids, single spaces, extension preserved.
     */
    public function sanitizeDmsName($name, $extension = null)
    {
        $name = trim(str_replace(['/', '\\'], ' ', (string) $name));
        $name = preg_replace('/[<>:"|?*\x00-\x1F]/', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        if ($extension && pathinfo($name, PATHINFO_EXTENSION) === '') {
            $name .= '.' . ltrim((string) $extension, '.');
        }

        return trim($name);
    }

    public function createNewFolder($author, $path, $root = '')
    {
        // return Config::get('filesystems.disks');
        return $this->getDiskAlias($author, $root)->makeDirectory($this->getAliasFolderbyAuthor($author) . '/' . $path);
    }

    public function deleteFolder($author, $path, $root = '')
    {
        return $this->getDiskAlias($author, $root)->deleteDirectory($this->getAliasFolderbyAuthor($author) . '/' . $path);
    }

    public function deleteFiles($author, $path, $file, $root = '')
    {
        return $this->getDiskAlias($author, $root)->delete($this->getAliasFolderbyAuthor($author) . '/' . $path . '/' . $file);
    }

    public function openFiles($author, $path, $file, $root = '', $id = '')
    {
        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = $this->getDiskAlias($author, $root);

        $base = trim($this->getAliasFolderbyAuthor($author), '/');

        $fullPath = $path === ''
            ? "$base/$file"
            : "$base/" . trim($path, '/') . "/$file";

        if (!$disk->exists($fullPath)) {
            logger('File not found', [
                'disk_root' => $disk->path(''),
                'fullPath' => $fullPath,
                'path' => $path,
                'base' => $base,
            ]);

            $fullPath = $path === ''
                ? "$file"
                : trim($path, '/') . "/$file";
        }

        if (!$disk->exists($fullPath)) {
            logger('File still not found with alternative path', [
                'disk_root' => $disk->path(''),
                'fullPath' => $fullPath,
                'path' => $path,
                'base' => $base,
            ]);

            abort(404, 'File not found');
        }

        $files = $disk->get($fullPath);
        $mime = $this->resolveMimeByName($file, $disk->mimeType($fullPath));
        $ext = pathinfo($file, PATHINFO_EXTENSION);

        $sharePointData = $this->getDataGencode('DMS_SHAREPOINT_SHARED', [
            'pgm_value' => $id,
        ], [
            'sites' => 'pgm_value2|string',
            'url' => 'pgm_value3|string'
        ]);

        return [
            'file' => $files,
            'mime' => $mime,
            'ext' => $ext,
            'from_sharepoint' => $sharePointData ? true : false,
            'sites' => $sharePointData ? json_decode($sharePointData['sites']) : [],
            'url' => $sharePointData ? $sharePointData['url'] : '',
            'test' => $this->getAliasFolderbyAuthor($author) . '/' . $path . '/' . $file
        ];
    }

    /**
     * Resolve the disk + full path of a document WITHOUT reading it into memory.
     * (openFiles() does $disk->get(), which is fatal for big files/videos.)
     * Returns [$disk, $fullPath].
     */
    public function getFilePath($author, $path, $file, $root = '')
    {
        $disk = $this->getDiskAlias($author, $root);
        $base = trim($this->getAliasFolderbyAuthor($author), '/');

        $fullPath = $path === ''
            ? "$base/$file"
            : "$base/" . trim($path, '/') . "/$file";

        if (!$disk->exists($fullPath)) {
            $fullPath = $path === ''
                ? "$file"
                : trim($path, '/') . "/$file";
        }

        return [$disk, $fullPath];
    }

    /**
     * Build a Response that streams a document's raw bytes WITHOUT loading it
     * into PHP memory. Uses a BinaryFileResponse (HTTP Range / 206 support) for
     * local disks so video/audio can play & seek in the browser, and falls back
     * to a plain stream for remote disks (S3/FTP).
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function fileStreamResponse($author, $path, $file, $root = '', $realName = null)
    {
        [$disk, $fullPath] = $this->getFilePath($author, $path, $file, $root);

        if (!$disk->exists($fullPath)) {
            abort(404, 'File not found');
        }

        $name = basename($realName ?: $file);
        // Prefer the extension for known types. finfo frequently labels media by
        // container (it reports video/quicktime for a real .mp4), and Chrome/Edge
        // refuse to play those inline -> they download instead of streaming,
        // while Firefox is lenient. Only unknown extensions fall back to finfo.
        $mime = $this->resolveMimeByName($name, $disk->mimeType($fullPath));
        // "?download=1" forces a save instead of inline rendering (used by the
        // DMS widgets so a click downloads instead of opening the file).
        $dispositionType = request()->boolean('download') ? 'attachment' : 'inline';
        $disposition = $dispositionType . '; filename="' . addslashes($name) . '"';

        try {
            $absolute = $disk->path($fullPath);
            if (is_file($absolute)) {
                return response()->file($absolute, [
                    'Content-Type' => $mime,
                    'Content-Disposition' => $disposition,
                    'Accept-Ranges' => 'bytes',
                ]);
            }
        } catch (\Throwable $e) {
            // Non-local driver (S3/FTP): path() unsupported -> fall through.
        }

        $stream = $disk->readStream($fullPath);
        $size = $disk->size($fullPath);

        return response()->stream(function () use ($stream) {
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Length' => $size,
            'Content-Disposition' => $disposition,
            'Accept-Ranges' => 'bytes',
        ]);
    }

    /**
     * Map a filename's extension to a MIME type (used when finfo returns
     * application/octet-stream). Keeps Chrome/Edge from downloading media.
     */
    public function mimeFromName($name, $fallback = 'application/octet-stream')
    {
        $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
        $map = [
            'mp4' => 'video/mp4',
            'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'ogv' => 'video/ogg',
            'ogg' => 'video/ogg',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            'mkv' => 'video/x-matroska',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'oga' => 'audio/ogg',
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            'svg' => 'image/svg+xml',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'json' => 'application/json',
        ];

        return $map[$ext] ?? $fallback;
    }

    /**
     * Pick the MIME type to serve a file with: the extension wins when it is a
     * known type, otherwise fall back to the detected (finfo) type.
     *
     * finfo reports media by container, not what the browser can play -- e.g.
     * it labels a real .mp4 as video/quicktime, which Chrome/Edge refuse to
     * play inline and download instead. Trusting the extension fixes that.
     */
    public function resolveMimeByName($name, $detected = null)
    {
        $extMime = $this->mimeFromName($name, null);

        if ($extMime !== null) {
            return $extMime;
        }

        return $detected ?: 'application/octet-stream';
    }

    /**
     * Quality renditions offered for videos: [label => target height].
     */
    public function videoRenditionTargets()
    {
        return ['1080p' => 1080, '720p' => 720, '480p' => 480, '360p' => 360];
    }

    public function isVideoName($name)
    {
        return in_array(strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)), [
            'mp4', 'm4v', 'mov', 'webm', 'ogv', 'ogg', 'avi', 'mkv', 'mpg', 'mpeg', 'wmv',
        ]);
    }

    /**
     * Path of a rendition next to the original file, e.g.
     * "author/DMS_abc.mp4" -> "author/DMS_abc.720p.mp4".
     */
    public function renditionPath($fullPath, $label)
    {
        $dir = dirname($fullPath);
        $base = pathinfo($fullPath, PATHINFO_FILENAME);
        $ext = pathinfo($fullPath, PATHINFO_EXTENSION) ?: 'mp4';
        $name = $base . '.' . $label . '.' . $ext;

        return ($dir === '.' || $dir === '') ? $name : $dir . '/' . $name;
    }

    /**
     * Download-friendly display name for a rendition, e.g.
     * "TEASHER.mp4" + "720p" -> "TEASHER (720p).mp4".
     */
    public function renditionRealName($realName, $label)
    {
        $base = pathinfo((string) $realName, PATHINFO_FILENAME);
        $ext = pathinfo((string) $realName, PATHINFO_EXTENSION) ?: 'mp4';

        return $base . ' (' . $label . ').' . $ext;
    }

    /**
     * Resolve the local filesystem path of a stored file for tools like ffmpeg,
     * copying it to a temp file when the disk is remote (S3/FTP). Returns
     * [$absolutePath, $isTemp].
     */
    public function localCopyPath($disk, $fullPath)
    {
        try {
            $absolute = $disk->path($fullPath);
            if ($absolute && is_file($absolute)) {
                return [$absolute, false];
            }
        } catch (\Throwable $e) {
            // non-local driver (S3/FTP) -> copy below
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dms_src_');
        $in = $disk->readStream($fullPath);
        $out = fopen($tmp, 'wb');
        if (is_resource($in)) {
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);

        return [$tmp, true];
    }

    /**
     * True while a rendition transcode is in flight (lock file present and
     * younger than $ttl). A stale lock left by a killed worker is ignored.
     */
    public function isRenditionProcessing($disk, $renditionPath, $ttl = 1800)
    {
        $lock = $renditionPath . '.lock';
        if (!$disk->exists($lock)) {
            return false;
        }

        try {
            return (time() - (int) $disk->lastModified($lock)) < $ttl;
        } catch (\Throwable $e) {
            return true;
        }
    }

    public function ffmpegBinary()
    {
        return config('dms.ffmpeg', 'ffmpeg');
    }

    public function ffprobeBinary()
    {
        return config('dms.ffprobe', 'ffprobe');
    }

    /**
     * Height (px) of the first video stream, or 0 when it can't be read.
     */
    public function probeVideoHeight($path)
    {
        try {
            $process = new \Symfony\Component\Process\Process([
                $this->ffprobeBinary(), '-v', 'error', '-select_streams', 'v:0',
                '-show_entries', 'stream=height', '-of', 'csv=p=0', $path,
            ]);
            $process->setTimeout(120);
            $process->run();

            if (!$process->isSuccessful()) {
                return 0;
            }

            return (int) trim($process->getOutput());
        } catch (\Throwable $e) {
            logger('ffprobe error', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Transcode $srcPath down to $height (H.264/AAC, faststart) at $outPath.
     * scale=-2: keeps the aspect ratio and forces an even width.
     */
    public function runFfmpeg($srcPath, $outPath, $height)
    {
        try {
            $process = new \Symfony\Component\Process\Process([
                $this->ffmpegBinary(), '-y', '-i', $srcPath,
                '-vf', 'scale=-2:' . (int) $height,
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24',
                '-c:a', 'aac', '-b:a', '128k',
                '-movflags', '+faststart',
                $outPath,
            ]);
            $process->setTimeout(3500);
            $process->run();

            if (!$process->isSuccessful()) {
                logger('ffmpeg failed', ['error' => $process->getErrorOutput()]);
            }

            return $process->isSuccessful();
        } catch (\Throwable $e) {
            logger('ffmpeg error', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Generate a JPEG thumbnail of an image document into $destPath.
     * Tries ffmpeg first (always available on the DMS host), then GD.
     *
     * Writes to a sibling temp file and renames it into place, so concurrent
     * requests (several users opening the same folder) can never serve a
     * half-written JPEG.
     */
    public function generateImageThumbnail($disk, $fullPath, $destPath, $width = 320)
    {
        [$srcPath, $isTemp] = $this->localCopyPath($disk, $fullPath);
        $tmpPath = $destPath . '.' . getmypid() . '.' . uniqid() . '.jpg';

        try {
            $created = $this->makeImageThumbWithFfmpeg($srcPath, $tmpPath, $width)
                || $this->makeImageThumbWithGd($srcPath, $tmpPath, $width);

            if (!$created || !is_file($tmpPath)) {
                return false;
            }

            return @rename($tmpPath, $destPath);
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
            if ($isTemp && is_file($srcPath)) {
                @unlink($srcPath);
            }
        }
    }

    public function makeImageThumbWithFfmpeg($srcPath, $destPath, $width)
    {
        try {
            $process = new \Symfony\Component\Process\Process([
                $this->ffmpegBinary(), '-y', '-i', $srcPath,
                '-vf', 'scale=' . (int) $width . ':-2',
                '-frames:v', '1', '-q:v', '4',
                $destPath,
            ]);
            $process->setTimeout(60);
            $process->run();

            return $process->isSuccessful() && is_file($destPath) && filesize($destPath) > 0;
        } catch (\Throwable $e) {
            logger('ffmpeg thumbnail error', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function makeImageThumbWithGd($srcPath, $destPath, $width)
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return false;
        }

        if (ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', '512M');
        }

        $data = @file_get_contents($srcPath);
        if ($data === false) {
            return false;
        }

        $source = @imagecreatefromstring($data);
        unset($data);

        if (!$source) {
            return false;
        }

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);
        if ($srcWidth < 1 || $srcHeight < 1) {
            imagedestroy($source);
            return false;
        }

        $width = (int) $width;
        $height = max(1, (int) round($srcHeight * ($width / $srcWidth)));
        $target = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($target, 255, 255, 255);
        imagefill($target, 0, 0, $white);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $srcWidth, $srcHeight);

        if (function_exists('imagejpeg')) {
            @imagejpeg($target, $destPath, 82);
        }

        imagedestroy($source);
        imagedestroy($target);

        return is_file($destPath) && filesize($destPath) > 0;
    }

    public function uploadFiles($author, $path, $file, $contents, $root = '')
    {
        // logger('disk', [$this->getAliasFolderbyAuthor($author, 'root', $root)]);
        // logger('put', [$this->getAliasFolderbyAuthor($author) . '/' . $path . '/' . $file]);
        return $this->getDiskAlias($author, $root)->put($this->getAliasFolderbyAuthor($author) . '/' . $path . '/' . $file, $contents);
    }

    public function getSizeFiles($author, $path, $file, $root = '')
    {
        logger($this->getDiskAlias($author, $root)->path($this->getAliasFolderbyAuthor($author) . '/' . $path . '/' . $file));
        try {
            return $this->getDiskAlias($author, $root)->size($this->getAliasFolderbyAuthor($author) . '/' . $path . '/' . $file);
        } catch (\Throwable $th) {
            return 0;
        }
    }

    public function convertFolderPathToArray($author, $path = '', $parentKey = 0, $hasil = [], $root = '')
    {
        try {
            $disk = $this->getDiskAlias($author, $root);
        } catch (\Throwable $e) {
            logger()->error('convertFolderPathToArray getDiskAlias failed', ['author' => $author, 'root' => $root, 'error' => $e->getMessage()]);
            return $parentKey == 0 ? ['key' => 0, 'folders_name' => $path, 'list_files' => [], 'children' => []] : [];
        }
        $scanPath = $path === '' ? '' : $path;
        try {
            $data = $disk->directories($scanPath);
        } catch (\Throwable $e) {
            logger()->warning('convertFolderPathToArray directories failed', ['author' => $author, 'root' => $root, 'scanPath' => $scanPath, 'error' => $e->getMessage()]);
            $data = [];
        }

        $kunci = 1;
        $pathDet = $path;
        foreach ($data as $key => $value) {
            $pathDet = !empty($path) ? $pathDet . '/' . $value : $value;
            try {
                $files = $disk->files($value);
            } catch (\Throwable $e) {
                logger()->warning('convertFolderPathToArray files failed', ['value' => $value, 'error' => $e->getMessage()]);
                $files = [];
            }
            $hasil[] = [
                'key' => $parentKey + $kunci,
                'folders_name' => $value,
                'list_files' => $files,
                'children' => $this->convertFolderPathToArray($author, $value, $kunci, [], $root)
            ];

            $kunci++;
        }

        if ($parentKey == 0) {
            try {
                $rootFiles = $disk->files($path === '' ? '' : $path);
            } catch (\Throwable $e) {
                logger()->warning('convertFolderPathToArray root files failed', ['path' => $path, 'error' => $e->getMessage()]);
                $rootFiles = [];
            }
            return [
                'key' => 0,
                'folders_name' => $path,
                'list_files' => $rootFiles,
                'children' => $hasil
            ];
        }

        return $hasil;
    }

    public function migrateFolderToDB($author, $path = '', $data = [], $root = '')
    {
        $dbUser = $this->getAliasFolderbyAuthor($author, 'user');
        logger()->info('migrateFolderToDB start', ['author' => $author, 'dbUser' => $dbUser, 'root' => $root, 'path' => $path]);
        if (count($data) === 0) {
            $converted = $this->convertFolderPathToArray($author, $path, 0, [], $root);
            logger()->info('convertFolderPathToArray result', ['converted' => $converted]);
            $data = [$converted];
        }

        $hasil = [];
        $listUpdatedData = [];
        foreach ($data as $key => $value) {
            // If Folders
            $cekParent = null;
            $idFolder = null;
            if (empty($value['folders_name'])) {
                $hasilTemp = [
                    'status' => 'Inserted successfully !',
                    'children' => count($value['children']) > 0 ? $this->migrateFolderToDB($author, '', $value['children'], $root) : []
                ];
            } else {
                // strip user alias prefix (e.g. "deny-rachmat/FolderA/Sub" -> "FolderA/Sub")
                $baseAlias = trim($this->getAliasFolderbyAuthor($author), '/');
                $rawPath = trim($value['folders_name'], '/');
                if ($baseAlias !== '' && str_starts_with($rawPath, $baseAlias)) {
                    $rawPath = ltrim(substr($rawPath, strlen($baseAlias)), '/');
                }
                $expFolder = $rawPath === '' ? [] : explode('/', $rawPath);
                if (empty($expFolder)) {
                    // fallback if stripping failed - use basename
                    $expFolder = [basename(trim($value['folders_name'], '/'))];
                }
                $folderName = $expFolder[count($expFolder) - 1];
                $parentName = count($expFolder) > 1 ? $expFolder[count($expFolder) - 2] : null;

                if (!empty($parentName)) {
                    $cekParent = DMSFolderMstr::where('dfm_folder_name', $parentName)
                        ->where('p_u_username', $dbUser)
                        ->where('dfm_root_mstr', $root)
                        ->orderBy('id', 'desc')
                        ->first();
                }

                $dataDBFolder = DMSFolderMstr::where('dfm_folder_name', $folderName)
                    ->where('dfm_parent_id', !empty($cekParent) ? $cekParent->id : null)
                    ->where('p_u_username', $dbUser)
                    ->where('dfm_root_mstr', $root)
                    ->first();

                $checkParent = !empty($cekParent) ? $cekParent->id : null;

                if (empty($dataDBFolder)) {
                    $insert = DMSFolderMstr::create([
                        'p_u_username' => $dbUser,
                        'dfm_folder_name' => $folderName,
                        'dfm_parent_id' => $checkParent,
                        'dfm_root_mstr' => $root
                    ]);
                    $idFolder = $insert->id;
                    $hasilTemp = array_merge(
                        $insert->toArray(),
                        [
                            'status' => 'Inserted successfully !',
                            'folderName' => $folderName,
                            'parents' => $parentName,
                            'created_data' => [
                                'p_u_username' => $dbUser,
                                'dfm_folder_name' => $folderName,
                                'dfm_parent_id' => $checkParent,
                                'dfm_root_mstr' => $root
                            ],
                            'children' => count($value['children']) > 0 ? $this->migrateFolderToDB($author, '', $value['children'], $root) : []
                        ]
                    );

                    $listUpdatedData[] = array_merge($insert->toArray(), ['type' => 'folder']);
                } else {
                    $idFolder = $dataDBFolder->id;
                    $listUpdatedData[] = array_merge($dataDBFolder->toArray(), ['type' => 'folder']);
                    // $checkParent2 = DMSFolderMstr::where('id', $idFolder)->where('dfm_parent_id', $checkParent)->first();

                    // $update = DMSFolderMstr::create([
                    //     'p_u_username' => $author,
                    //     'dfm_folder_name' => $expFolder[count($expFolder) - 1],
                    //     'dfm_parent_id' => $checkParent,
                    //     'dfm_root_mstr' => $root
                    // ]);

                    // $idFolder = $update->id;
                    $hasilTemp = array_merge(
                        $dataDBFolder->toArray(),
                        [
                            'status' => 'Folder Already exists !',
                            'children' => count($value['children']) > 0 ? $this->migrateFolderToDB($author, '', $value['children'], $root) : []
                        ]
                    );
                }
            }

            // If Files
            $files = [];
            foreach ($value['list_files'] as $keyFile => $valueFile) {
                $expFile = explode('/', $valueFile);
                $dataDBFileCheck = DMSDocMstr::where('ddm_doc_real_name', $expFile[count($expFile) - 1])
                    ->where('p_u_username', $dbUser)
                    ->where('dfm_root_mstr', $root);

                if (!empty($idFolder)) {
                    $dataDBFileCheck->where('dfm_id', $idFolder);
                } else {
                    $dataDBFileCheck->whereNull('dfm_id');
                }

                $dataDBFile = $dataDBFileCheck->first();

                $getRealName = $expFile[count($expFile) - 1];
                $docName = 'DMS_' . Str::random(50) . '.' . explode(".", $getRealName)[count(explode(".", $getRealName)) - 1];
                if (empty($dataDBFile)) {
                    $insertFile = DMSDocMstr::create([
                        'p_u_username' => $dbUser,
                        'dfm_id' => $idFolder,
                        'ddm_doc_name' => $getRealName,
                        'ddm_doc_real_name' => $getRealName,
                        'ddm_doc_size' => 0,
                        'ddm_doc_flag' => 0,
                        'dfm_root_mstr' => $root
                    ]);
                    $files[] = array_merge(
                        $insertFile->toArray(),
                        [
                            'status' => 'Inserted successfully !'
                        ]
                    );

                    $listUpdatedData[] = array_merge($insertFile->toArray(), ['type' => 'file']);
                } else {
                    $listUpdatedData[] = array_merge($dataDBFile->toArray(), ['type' => 'file']);
                    $files[] = array_merge(
                        $dataDBFile->toArray(),
                        [
                            'status' => 'Alredy exists !'
                        ]
                    );
                }
            }

            $hasil[] = array_merge(
                $hasilTemp,
                [
                    'files' => $files
                ]
            );
        }

        // Remove Data Not in List
        $folderNames = array_column(array_filter($listUpdatedData, function ($item) {
            return $item['type'] == 'folder';
        }), 'dfm_folder_name');

        if (count($folderNames) > 0) {
            DMSFolderMstr::whereNotIn('dfm_folder_name', $folderNames)
                ->where('dfm_parent_id', !empty($cekParent) ? $cekParent->id : null)
                ->where('p_u_username', $dbUser)
                ->where('dfm_root_mstr', $root)
                ->delete();
        }

        // per-folder file cleanup (fixes bug where only last $idFolder was cleaned)
        $filesByFolder = [];
        foreach ($listUpdatedData as $item) {
            if ($item['type'] === 'file') {
                $key = $item['dfm_id'] ?? '__root__';
                $filesByFolder[$key][] = $item['ddm_doc_real_name'];
            }
        }
        foreach ($filesByFolder as $fid => $names) {
            $q = DMSDocMstr::whereNotIn('ddm_doc_real_name', $names)
                ->where('p_u_username', $dbUser)
                ->where('dfm_root_mstr', $root);
            if ($fid === '__root__') {
                $q->whereNull('dfm_id');
            } else {
                $q->where('dfm_id', $fid);
            }
            $q->delete();
        }
        $fileNames = array_column(array_filter($listUpdatedData, function ($item) {
            return $item['type'] == 'file';
        }), 'ddm_doc_real_name');

        return [
            'data' => $hasil,
            'listFolderFile' => $folderNames,
            'listFile' => $fileNames
        ];
    }

    /**
     * Disk-relative path to start a scoped resync from. Returns '' when the
     * folder can't be resolved (caller falls back to a whole-root sync).
     *
     * Walks dfm_parent_id (not parentFolders) so it stays light: the eager
     * relation also loads every ancestor's docs + shares.
     */
    public function resolveSyncStartPath($folderId, $author, $root = '')
    {
        $folderId = (int) $folderId;
        if ($folderId <= 0) {
            return '';
        }

        $names = [];
        $current = DMSFolderMstr::where('id', $folderId)->first();
        $guard = 0;
        while ($current && $guard++ < 200) {
            array_unshift($names, $current->dfm_folder_name);
            if (empty($current->dfm_parent_id)) {
                break;
            }
            $current = DMSFolderMstr::where('id', $current->dfm_parent_id)->first();
        }

        $rel = trim(implode('/', array_filter($names, fn ($n) => $n !== null && $n !== '')), '/');
        if ($rel === '') {
            logger()->warning('resync: empty folder path', ['folder_id' => $folderId]);
            return '';
        }

        $base = trim((string) $this->getAliasFolderbyAuthor($author), '/');
        $disk = $this->getDiskAlias($author, $root);

        // Data may sit under "<alias>/<path>" or directly under "<path>"
        // depending on how the root is configured; use whichever exists.
        $withBase = $base !== '' ? $base . '/' . $rel : $rel;
        foreach (array_unique([$withBase, $rel]) as $candidate) {
            try {
                if ($disk->exists($candidate)) {
                    logger()->info('resync scope', [
                        'folder_id' => $folderId,
                        'scope' => $candidate,
                        'root' => $root,
                    ]);
                    return $candidate;
                }
            } catch (\Throwable $e) {
            }
        }

        logger()->warning('resync: folder path not found on disk', [
            'folder_id' => $folderId,
            'rel' => $rel,
            'base' => $base,
            'root' => $root,
        ]);

        return '';
    }

    /**
     * Start a chunked folder/file sync. With $startPath (a folder) only that
     * folder and its subfolders are synced; otherwise the whole root is scanned.
     * Lists only top-level entries initially (fast), stores queue in cache.
     * Subdirectories are expanded during polling.
     */
    public function syncFolderToDBPrepare($author, $root = '', $startPath = '')
    {
        $disk = $this->getDiskAlias($author, $root);
        $dbUser = $this->getAliasFolderbyAuthor($author, 'user');

        // Scoped: begin at the given folder (its subdirs expand during polling).
        // Whole root: scan every top-level directory.
        $start = trim((string) $startPath, '/');
        if ($start !== '') {
            $topDirs = [$start];
        } else {
            $topDirs = $disk->directories('');
            sort($topDirs);
        }

        $token = 'dms_sync_' . Str::random(24);
        Cache::put($token, [
            'author' => $author,
            'db_user' => $dbUser,
            'root' => $root,
            'scope' => $start,
            'queue' => $topDirs,
            'done' => 0,
            'total' => count($topDirs), // initial estimate, grows as subdirs expand
            'started_at' => now()->toDateTimeString(),
        ], now()->addHours(6));

        return [
            'token' => $token,
            'scope' => $start,
            'total' => count($topDirs),
            'done' => 0,
        ];
    }

    /**
     * Process the next batch of directories for a running sync token.
     * For each dir: migrate folder + files, then enqueue its subdirectories.
     */
    public function syncFolderToDBStep($token, $batch = 20)
    {
        $state = Cache::get($token);
        if (!$state) {
            return ['status' => 'done', 'token' => $token];
        }

        $queue = $state['queue'];
        $batch = max(1, (int) $batch);
        $slice = array_splice($queue, 0, $batch);

        $disk = $this->getDiskAlias($state['author'], $state['root']);

        foreach ($slice as $dirPath) {
            $this->migrateSingleDirToDB($state['author'], $dirPath, $state['root']);
            $state['done']++;

            // Expand subdirectories and add to queue
            try {
                $subDirs = $disk->directories($dirPath);
                if (count($subDirs) > 0) {
                    sort($subDirs);
                    $queue = array_merge($queue, $subDirs);
                    $state['total'] += count($subDirs);
                }
            } catch (\Throwable $e) {
                // ignore scan errors for subdirs
            }
        }

        $state['queue'] = $queue;
        Cache::put($token, $state, now()->addHours(6));

        $remaining = count($queue);
        if ($remaining === 0) {
            Cache::forget($token);
            return [
                'status' => 'done',
                'token' => $token,
                'total' => $state['total'],
                'done' => $state['done'],
            ];
        }

        return [
            'status' => 'running',
            'token' => $token,
            'total' => $state['total'],
            'done' => $state['done'],
            'remaining' => $remaining,
        ];
    }

    public function syncFolderToDBInfo($token)
    {
        $state = Cache::get($token);
        if (!$state) {
            return ['status' => 'done', 'token' => $token];
        }
        return [
            'status' => 'running',
            'token' => $token,
            'total' => $state['total'],
            'done' => $state['done'],
            'remaining' => count($state['queue']),
        ];
    }

    /**
     * Migrate a single directory (folder + its files) into the DB.
     * $dirPath is a path relative to the disk root, e.g. "FolderA/Sub".
     */
    public function migrateSingleDirToDB($author, $dirPath, $root = '')
    {
        $disk = $this->getDiskAlias($author, $root);
        $dbUser = $this->getAliasFolderbyAuthor($author, 'user');

        $dirPath = trim($dirPath, '/');
        $expFolder = $dirPath === '' ? [] : explode('/', $dirPath);
        $folderName = count($expFolder) > 0 ? $expFolder[count($expFolder) - 1] : '';
        $parentName = count($expFolder) > 1 ? $expFolder[count($expFolder) - 2] : null;

        $cekParent = null;
        if (!empty($parentName)) {
            $cekParent = DMSFolderMstr::where('dfm_folder_name', $parentName)
                ->where('p_u_username', $dbUser)
                ->where('dfm_root_mstr', $root)
                ->orderBy('id', 'desc')
                ->first();
        }
        $checkParent = !empty($cekParent) ? $cekParent->id : null;

        // Folder
        $idFolder = null;
        $dataDBFolder = DMSFolderMstr::where('dfm_folder_name', $folderName)
            ->where('dfm_parent_id', $checkParent)
            ->where('p_u_username', $dbUser)
            ->where('dfm_root_mstr', $root)
            ->first();

        if (empty($dataDBFolder)) {
            $dataDBFolder = DMSFolderMstr::create([
                'p_u_username' => $dbUser,
                'dfm_folder_name' => $folderName,
                'dfm_parent_id' => $checkParent,
                'dfm_root_mstr' => $root,
            ]);
        }
        $idFolder = $dataDBFolder->id;

        // Files
        try {
            $filesInDir = $disk->files($dirPath);
        } catch (\Throwable $e) {
            $filesInDir = [];
        }

        $existingFiles = [];
        foreach ($filesInDir as $valueFile) {
            $expFile = explode('/', $valueFile);
            $realName = $expFile[count($expFile) - 1];

            $exists = DMSDocMstr::where('ddm_doc_real_name', $realName)
                ->where('dfm_id', $idFolder)
                ->where('p_u_username', $dbUser)
                ->where('dfm_root_mstr', $root)
                ->first();

            if (empty($exists)) {
                DMSDocMstr::create([
                    'p_u_username' => $dbUser,
                    'dfm_id' => $idFolder,
                    'ddm_doc_name' => $realName,
                    'ddm_doc_real_name' => $realName,
                    'ddm_doc_size' => 0,
                    'ddm_doc_flag' => 0,
                    'dfm_root_mstr' => $root,
                ]);
            }
            $existingFiles[] = $realName;
        }

        // Cleanup: remove DB files in this folder that no longer exist on disk
        if (count($existingFiles) > 0) {
            DMSDocMstr::whereNotIn('ddm_doc_real_name', $existingFiles)
                ->where('dfm_id', $idFolder)
                ->where('p_u_username', $dbUser)
                ->where('dfm_root_mstr', $root)
                ->delete();
        }
    }

    public function dbSyncToRealDoc($author, $root = '')
    {
        $data = DMSFolderMstr::with('parentFolders')->with('doc')->where('p_u_username', $author)->where('dfm_parent_id', '<>', NULL)->get()->toArray();

        $hasil = [];
        foreach ($data as $key => $value) {
            $getFolder = Storage::disk($this->getAliasFolderbyAuthor($author, 'root', $root))->directories($this->pathCreator($value));

            if (!$getFolder) {
                $hasil[] = $value;
            }
            // $createRealFolder = $this->openFiles($this->getAliasFolderbyAuthor($author), $this->pathCreator($value));
        }

        return $hasil;
    }

    public function migrateRealFileToDB($author, $path = '', $isCheck = false)
    {
        // return $this->checkPath($author, $path);
        $files = $isCheck ? $this->checkPath($author, $path) : $this->migrateFolderToDB($author, $path);
        // $files = $this->convertFolderPathToArray($author);

        return $files;
    }

    public function checkPath($author, $path = '')
    {
        // return $path;
        // return Storage::disk($this->getAliasFolderbyAuthor($author, 'root'))->directories($path === '' ? $this->getAliasFolderbyAuthor($author) : $path);
        $files = $this->convertFolderPathToArray($author, $path);

        return $files;
    }

    /**
     * Flat listing of folders + files under a specific path.
     * Returns Table-Select friendly rows: value (relative path), label (name),
     * type (folder|file), path (relative path), id (DB id or null).
     * $type: 'both' (default), 'folder', 'file'.
     */
    public function browsePath($author, $root = '', $path = '', $recursive = false, $type = 'both')
    {
        $disk = $this->getDiskAlias($author, $root);
        $rawPath = trim($path ?? '', '/');
        $scanPath = $rawPath;
        $folderId = null;
        $canResolveIds = false;

        // Accept a DMS folder ID as well as a raw storage path
        if ($rawPath !== '' && is_numeric($rawPath)) {
            $folder = DMSFolderMstr::with('parentFolders')->find((int) $rawPath);
            if (!$folder) {
                abort(404, "Folder ID {$rawPath} not found");
            }
            if (!empty($root) && !empty($folder->dfm_root_mstr) && $folder->dfm_root_mstr !== $root) {
                abort(404, "Folder ID {$rawPath} does not belong to root {$root}");
            }
            $folderId = (int) $rawPath;
            $canResolveIds = true;
            $relative = $this->pathCreator($folder->toArray());
            $base = trim($this->getAliasFolderbyAuthor($author), '/');
            $prefixed = trim($base !== '' ? $base . '/' . $relative : $relative, '/');
            // Some roots (e.g. shared drives) are already scoped without the
            // user-alias prefix — use whichever variant actually exists.
            $scanPath = ($prefixed !== '' && $disk->directoryExists($prefixed))
                ? $prefixed
                : trim($relative, '/');
        } elseif ($rawPath === '') {
            $canResolveIds = true;
        }

        $this->browseScanPath = $scanPath;

        $type = strtolower(trim($type ?? 'both'));
        $wantFolders = in_array($type, ['both', 'folder', 'folders'], true);
        $wantFiles = in_array($type, ['both', 'file', 'files'], true);
        if (!$wantFolders && !$wantFiles) {
            $wantFolders = $wantFiles = true;
        }

        $dirs = $wantFolders
            ? ($recursive ? $disk->allDirectories($scanPath) : $disk->directories($scanPath))
            : [];
        $files = $wantFiles
            ? ($recursive ? $disk->allFiles($scanPath) : $disk->files($scanPath))
            : [];

        $result = [];
        foreach ($dirs as $dir) {
            $result[] = [
                'value' => $dir,
                'label' => basename($dir),
                'type' => 'folder',
                'path' => $dir,
                'id' => null,
            ];
        }
        foreach ($files as $file) {
            try {
                $size = $disk->size($file);
            } catch (\Throwable $e) {
                $size = null;
            }
            $result[] = [
                'value' => $file,
                'label' => basename($file),
                'type' => 'file',
                'path' => $file,
                'id' => null,
                'size' => $size,
                'size_human' => $size === null ? null : $this->formatBytes($size),
            ];
        }

        // Attach DB ids (folders by parent link, files by name variants).
        // Only possible for folder IDs and top level — raw paths skip this.
        if ($canResolveIds) {
            if ($folderId === null) {
                $dbFolders = DMSFolderMstr::whereNull('dfm_parent_id')->get(['id', 'dfm_folder_name']);
                $dbDocs = DMSDocMstr::whereNull('dfm_id')->get(['id', 'ddm_doc_name', 'ddm_doc_real_name']);
            } else {
                $dbFolders = DMSFolderMstr::where('dfm_parent_id', $folderId)->get(['id', 'dfm_folder_name']);
                $dbDocs = DMSDocMstr::where('dfm_id', $folderId)->get(['id', 'ddm_doc_name', 'ddm_doc_real_name']);
            }
            $folderIds = [];
            foreach ($dbFolders as $f) {
                if (!isset($folderIds[$f->dfm_folder_name])) {
                    $folderIds[$f->dfm_folder_name] = $f->id;
                }
            }
            $docIds = [];
            foreach ($dbDocs as $d) {
                foreach ([$d->ddm_doc_name, $d->ddm_doc_real_name] as $n) {
                    if ($n !== null && $n !== '' && !isset($docIds[$n])) {
                        $docIds[$n] = $d->id;
                    }
                }
            }
            foreach ($result as &$row) {
                $row['id'] = $row['type'] === 'folder'
                    ? ($folderIds[$row['label']] ?? null)
                    : ($docIds[$row['label']] ?? null);
            }
            unset($row);
        }

        return $result;
    }

    /**
     * Realtime check: compare real disk content against DB records.
     * $folderId null = top level (dfm_parent_id / dfm_id IS NULL).
     * Read-only — reports differences, never modifies anything.
     */
    public function browseRealtimeCheck($author, $root, $folderId, array $diskRows, $scanPath, array $types = ['folder', 'file'])
    {
        $checkFolders = in_array('folder', $types, true);
        $checkFiles = in_array('file', $types, true);
        if ($folderId === null) {
            $dbFolderRows = DMSFolderMstr::whereNull('dfm_parent_id')->get(['id', 'dfm_folder_name']);
            $dbDocRows = DMSDocMstr::whereNull('dfm_id')->get(['id', 'ddm_doc_name', 'ddm_doc_real_name']);
        } else {
            $dbFolderRows = DMSFolderMstr::where('dfm_parent_id', $folderId)->get(['id', 'dfm_folder_name']);
            $dbDocRows = DMSDocMstr::where('dfm_id', $folderId)->get(['id', 'ddm_doc_name', 'ddm_doc_real_name']);
        }

        $dbFolderNames = [];
        foreach ($dbFolderRows as $f) {
            $dbFolderNames[$f->dfm_folder_name] = $f->id;
        }

        // A doc matches if EITHER its display name or real name is on disk.
        $docVariants = [];
        foreach ($dbDocRows as $d) {
            foreach ([$d->ddm_doc_name, $d->ddm_doc_real_name] as $n) {
                if ($n !== null && $n !== '') {
                    $docVariants[$n] = true;
                }
            }
        }

        $diskFolderNames = [];
        $diskFileNames = [];
        foreach ($diskRows as $row) {
            if (($row['type'] ?? '') === 'folder') {
                $diskFolderNames[$row['label']] = true;
            } elseif (($row['type'] ?? '') === 'file') {
                $diskFileNames[$row['label']] = true;
            }
        }

        $base = trim($scanPath ?? '', '/');
        $onlyOnDisk = array_values(array_filter($diskRows, function ($row) use ($dbFolderNames, $docVariants) {
            if (($row['type'] ?? '') === 'folder') {
                return !isset($dbFolderNames[$row['label']]);
            }
            if (($row['type'] ?? '') === 'file') {
                return !isset($docVariants[$row['label']]);
            }
            return false;
        }));

        $onlyInDb = [];
        foreach ($dbFolderRows as $f) {
            if ($checkFolders && !isset($diskFolderNames[$f->dfm_folder_name])) {
                $onlyInDb[] = [
                    'label' => $f->dfm_folder_name,
                    'type' => 'folder',
                    'path' => $base !== '' ? $base . '/' . $f->dfm_folder_name : $f->dfm_folder_name,
                    'id' => $f->id,
                ];
            }
        }
        foreach ($dbDocRows as $d) {
            if ($checkFiles && !isset($diskFileNames[$d->ddm_doc_name]) && !isset($diskFileNames[$d->ddm_doc_real_name])) {
                $name = $d->ddm_doc_name ?: $d->ddm_doc_real_name;
                $onlyInDb[] = [
                    'label' => $name,
                    'type' => 'file',
                    'path' => $base !== '' ? $base . '/' . $name : $name,
                    'id' => $d->id,
                ];
            }
        }

        return [
            'in_sync' => count($onlyOnDisk) === 0 && count($onlyInDb) === 0,
            'folder_id' => $folderId,
            'only_on_disk' => $onlyOnDisk,
            'only_in_db' => $onlyInDb,
        ];
    }

    /**
     * Diagnostics for browsePath(): what the disk actually contains
     * around the resolved scan path. Only used with ?debug=1.
     */
    protected function formatBytes($bytes, $precision = 2)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max((float) $bytes, 0);
        $pow = $bytes > 0 ? floor(log($bytes, 1024)) : 0;
        $pow = min($pow, count($units) - 1);
        return round($bytes / pow(1024, $pow), $precision) . ' ' . $units[$pow];
    }    public function browseDebugInfo($author, $root = '')
    {
        $disk = $this->getDiskAlias($author, $root);
        $scanPath = $this->browseScanPath;
        $parent = dirname($scanPath);
        if ($parent === '.' || $parent === '/') {
            $parent = '';
        }

        return [
            'scan_path' => $scanPath,
            'scan_path_exists' => $disk->directoryExists($scanPath),
            'parent' => $parent,
            'parent_exists' => $parent === '' ? true : $disk->directoryExists($parent),
            'parent_listing' => array_slice($disk->directories($parent), 0, 50),
            'root_listing' => array_slice($disk->directories(''), 0, 50),
        ];
    }

    public function checkPerm($author, $root = '')
    {
        $diskName = $this->getAliasFolderbyAuthor($author, 'root', $root);
        try {
            // use ephemeral disk to support dynamic ddrm_name not registered in config/filesystems.php
            $disk = $this->installDisk($diskName);
            return $disk->allDirectories();
        } catch (\Throwable $e) {
            logger()->warning('checkPerm installDisk failed, fallback to Storage::disk', ['author' => $author, 'root' => $root, 'disk' => $diskName, 'error' => $e->getMessage()]);
            return Storage::disk($diskName)->allDirectories();
        }
    }

    public function syncRootFiles($author, $root = '')
    {
        $data = Storage::disk($this->getAliasFolderbyAuthor($author, 'root', $root))->files();
        $hasil = [];
        foreach ($data as $key => $value) {
            $docName = 'DMS_' . Str::random(50) . '.' . explode(".", $value)[count(explode(".", $value)) - 1];
            $hasil[] = DMSDocMstr::create([
                'p_u_username' => $author,
                'dfm_id' => NULL,
                'ddm_doc_name' => $docName,
                'ddm_doc_real_name' => $value,
                'ddm_doc_size' => 0,
                'ddm_doc_flag' => 0,
            ]);
        }

        return $hasil;
    }

    public function shareFileFolder(Request $request)
    {
        if ($request->has('ddfus_token') && !empty($request->ddfus_token)) {
            $token = $request->ddfus_token;
        } else {
            $token = Str::random(30);
        }

        // Optional per-recipient permissions: { "<identity>" : true|false }.
        // Falls back to the global ddfus_write when a recipient is absent.
        $writeMap = $request->input('ddfus_write_map', []);
        $writeMap = is_array($writeMap) ? $writeMap : [];

        $result = [];
        foreach ($request->det as $key => $value) {
            foreach ($request->ddfus_p_u_username as $keyUsers => $valueUsers) {
                $canWrite = array_key_exists($valueUsers, $writeMap)
                    ? filter_var($writeMap[$valueUsers], FILTER_VALIDATE_BOOLEAN)
                    : filter_var($request->ddfus_write, FILTER_VALIDATE_BOOLEAN);

                $result[] = DMSShareDet::updateOrCreate(
                    [
                        'ddm_id' => $value['type'] === 'files' ? $value['id'] : null,
                        'dfm_id' => $value['type'] === 'folder' ? $value['id'] : null,
                        'ddfus_p_u_username' => $valueUsers,
                        'ddfus_token' => $token,
                    ],
                    [
                        'p_u_username' => $request->header('username'),
                        'ddfus_read' => $request->ddfus_read,
                        'ddfus_write' => (int) $canWrite,
                    ]
                );
            }
        }

        if ($request->has('frontPageList') && count($request->frontPageList) > 0) {
            foreach ($request->frontPageList as $fp) {
                foreach ($fp['forms'] as $fpDetail) {
                    if (isset($fpDetail['checked']) && $fpDetail['checked'] === true) {
                        FormMaster::where('id', $fpDetail['id'])->update([
                            'cfm_content' => json_encode(array_merge(
                                $fpDetail['cfm_content'],
                                [
                                    'files' => array_merge(
                                        isset($fpDetail['cfm_content']['files']) ? $fpDetail['cfm_content']['files'] : [],
                                        $request->sharedData
                                    )
                                ]
                            ))
                        ]);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Network shares (SMB/UNC) can briefly fail is_dir()/is_readable() when
     * the session is reconnecting. Retry with a fresh stat cache and an
     * opendir() probe before reporting the root as unavailable.
     */
    private function assertLocalRootAccessible(string $normalizedRoot, string $configuredRoot): void
    {
        $attempts = 4;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if ($this->localRootIsAccessible($normalizedRoot)) {
                return;
            }

            if ($attempt < $attempts) {
                usleep(250000);
            }
        }

        throw new \RuntimeException(
            "Local disk root not accessible: {$normalizedRoot} (configured: {$configuredRoot}). "
            . "The network share may be reconnecting; retry the request."
        );
    }

    private function localRootIsAccessible(string $path): bool
    {
        clearstatcache(true, $path);

        if (@is_dir($path) && @is_readable($path)) {
            return true;
        }

        // On some Windows/SMB mappings is_readable() is unreliable for
        // directories, while opening the handle still works.
        if (@is_dir($path)) {
            $handle = @opendir($path);
            if ($handle !== false) {
                @closedir($handle);

                return true;
            }
        }

        return false;
    }

    public function installDisk($id)
    {
        $r = DMSDocRootMstr::where('ddrm_name', $id)->firstOrFail();

        $driver = strtolower($r->ddrm_driver);

        if ($driver === 'local') {
            $rawRoot = $r->ddrm_root;
            $driveMap = config('dms.drive_map', []);

            if (!empty($driveMap)) {
                $rawRoot = str_ireplace(array_keys($driveMap), array_values($driveMap), $rawRoot);
            }

            $normalizedRoot = str_replace('\\', '/', $rawRoot);
            $root = rtrim($normalizedRoot, '/');

            $this->assertLocalRootAccessible($normalizedRoot, $r->ddrm_root);

            return Storage::build([
                'driver' => 'local',
                'root' => $root,
            ]);
        }

        if ($driver === 's3') {
            // sesuaikan nama kolom DB kamu (ini contoh umum)
            return Storage::build([
                'driver' => 's3',
                'key' => $r->ddrm_key,       // AWS_ACCESS_KEY_ID
                'secret' => $r->ddrm_secret,    // AWS_SECRET_ACCESS_KEY
                'region' => $r->ddrm_region,    // AWS_DEFAULT_REGION
                'bucket' => $r->ddrm_bucket,    // AWS_BUCKET
                // optional:
                'url' => $r->ddrm_url ?: null,       // AWS_URL (kalau ada)
                'endpoint' => $r->ddrm_endpoint ?: null,  // penting untuk MinIO / custom S3
                'use_path_style_endpoint' => (bool) ($r->ddrm_path_style ?? false),
                'throw' => false, // kalau versi Laravel kamu support
            ]);
        }

        if ($driver === 'ftp' || $driver === 'sftp') {
            return Storage::build([
                'driver' => $driver,
                'host' => $r->ddrm_host,
                'username' => $r->ddrm_username,
                'password' => $r->ddrm_password,

                // optional tapi sering dibutuhkan:
                'root' => $r->ddrm_root ?: '/',  // remote root
                'port' => $r->ddrm_port ? (int) $r->ddrm_port : null,
                'timeout' => $r->ddrm_timeout ? (int) $r->ddrm_timeout : 30,

                // FTP-only optional:
                'passive' => $r->ddrm_passive !== null ? (bool) $r->ddrm_passive : true,

                // SFTP-only optional:
                // 'privateKey' => $r->ddrm_private_key_path,
                // 'passphrase' => $r->ddrm_passphrase,
            ]);
        }

        abort(400, "Unsupported filesystem driver: {$r->ddrm_driver}");
    }

    public function getDataFilter(Request $request)
    {
        $hist = new DMSDocRootMstr;

        if ($request->has('filter') && count(array_filter($request->filter, function ($f) {
            return !empty($f['cols']); })) > 0) {
            foreach ($request->filter as $key => $value) {
                if (isset($value['step']) && $value['step'] === 'or') {
                    $hist = (clone $hist)->orwhere($value['cols'], $value['param'], $value['param'] === 'like' ? "%{$value['value']}%" : $value['value']);
                } else {
                    $hist = (clone $hist)->where($value['cols'], $value['param'], $value['param'] === 'like' ? "%{$value['value']}%" : $value['value']);
                }
            }
        }

        if ((clone $hist)->count() > 0) {
            $datanya = (clone $hist)
                ->orderBy('created_at', 'desc')
                ->take(10)
                ->get()
                ->toArray();

            $hasil = [];
            foreach ($datanya as $value) {
                $status = true;
                $checkList = null;
                $error = null;

                try {
                    $disk = $this->installDisk($value['ddrm_name']);
                    // lightweight probe - do NOT use allDirectories/allFiles (recursive scan of entire NAS)
                    // is_dir already validated in installDisk for local; just verify disk is usable
                    $exists = $disk->directoryExists('') || $disk->exists('');
                    if (!$exists) {
                        throw new \RuntimeException("Disk root not reachable: {$value['ddrm_root']}");
                    }
                    // shallow listing only (no recursion) for sample - limit to 5 entries to avoid blocking
                    try {
                        $checkList = $disk->directories('', false);
                        $checkList = array_slice($checkList, 0, 5);
                    } catch (\Throwable $inner) {
                        $checkList = [];
                    }
                } catch (\Throwable $e) {
                    $status = false;
                    $error = $e->getMessage();
                    logger()->warning('Disk check failed for ddrm_name: ' . $value['ddrm_name'], ['exception' => $e]);
                    $checkList = [];
                }

                $hasil[] = array_merge($value, [
                    'config_status' => $status,
                    'check_list' => $checkList,
                    'check_error' => $error,
                ]);
            }

            return $this->handleResponse($hasil, 'Data Fetched');
        } else {
            return $this->handleError('No data found !!', []);
        }
    }

    /**
     * Resolve the identity of whoever is opening a share link, server-side.
     *
     * The `{users}` URL segment is NOT used for authorization: it is trivially
     * editable, so trusting it would let anyone read another user's restricted
     * share. Identity comes from the Sanctum bearer token (sent by the portal on
     * authenticated calls); older header-based clients fall back to the
     * `username` header. No identity => anonymous => public ("all") shares only.
     */
    protected function resolveShareRequester(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if ($user && !empty($user->username)) {
                return $user->username;
            }
        } catch (\Throwable $e) {
            // Sanctum guard unavailable/misconfigured -> fall back to header.
        }

        $header = $request->header('username');

        return $header ? trim($header) : '';
    }

    /**
     * Role ids (as "role:<id>" share tokens) granted to the given identities.
     * Role shares reuse the existing ddfus_p_u_username column, so no schema
     * change is needed.
     */
    public function roleShareTokens($usernames)
    {
        $usernames = is_array($usernames) ? $usernames : [$usernames];
        $usernames = array_values(array_unique(array_filter($usernames)));

        if (empty($usernames)) {
            return [];
        }

        return PortalRoleUserMap::whereIn('u_username', $usernames)
            ->pluck('rm_role_id')
            ->unique()
            ->map(function ($id) {
                return 'role:' . $id;
            })
            ->values()
            ->all();
    }

    /**
     * True when the given user was granted edit access to this folder (or to
     * one of its ancestors) through a share row.
     *
     * The nearest explicit share wins: a read-only share on the folder itself
     * overrides a writable share on a parent (otherwise re-sharing a subfolder
     * as view-only would still allow edits/delete).
     */
    public function canWriteSharedFolder($folder, $username)
    {
        $identities = array_values(array_unique(array_filter([
            $username,
            $this->getAliasFolderbyAuthor($username, 'user'),
        ])));

        $audience = array_values(array_unique(array_merge(
            ['all'],
            $identities,
            $this->roleShareTokens($identities)
        )));

        $current = $folder;
        for ($depth = 0; $current && $depth < 50; $depth++) {
            $grants = DMSShareDet::where('dfm_id', $current->id)
                ->whereIn('ddfus_p_u_username', $audience)
                ->get(['ddfus_write']);

            if ($grants->isNotEmpty()) {
                return $grants->contains(function ($row) {
                    return (int) $row->ddfus_write === 1;
                });
            }

            $current = $current->dfm_parent_id
                ? DMSFolderMstr::where('id', $current->dfm_parent_id)->first()
                : null;
        }

        return false;
    }

    /**
     * True when the user may modify (create inside / rename / delete) this
     * folder: either it is their own, or they hold a writable share on it or
     * on one of its ancestors.
     */
    public function canModifyFolder($folder, $username)
    {
        if (is_array($folder)) {
            $folder = DMSFolderMstr::find($folder['id'] ?? null);
        }

        if (!$folder || empty($username)) {
            return false;
        }

        $identities = array_values(array_unique(array_filter([
            $username,
            $this->getAliasFolderbyAuthor($username, 'user'),
        ])));

        if (in_array($folder->p_u_username, $identities, true)) {
            return true;
        }

        return $this->canWriteSharedFolder($folder, $username);
    }

    /**
     * Every ddfus_p_u_username value that should resolve for a viewer:
     * public, direct, and role-based grants.
     */
    protected function shareAudience($author, $users)
    {
        return array_values(array_unique(array_merge(
            ['all', $users],
            $this->roleShareTokens([$author, $users])
        )));
    }

    public function getSharedToken(Request $request, $token, $sharedId = '', $users = 'all')
    {
        $requester = $this->resolveShareRequester($request);

        $query = DMSShareDet::where('ddfus_token', $token)
            ->with('folder')
            ->with('file');

        if (!empty($sharedId)) {
            // The copied link carries ONE share row id (e.g. the row of the
            // recipient the owner happened to pick), but the same item is
            // shared with many people under the same token. Scope by the
            // shared ITEM (file/folder) instead of that exact row, so every
            // legitimate recipient can open the link they were given. The
            // audience filter below still limits rows to the viewer.
            $anchor = DMSShareDet::where('ddfus_token', $token)
                ->where('id', $sharedId)
                ->first();

            if ($anchor) {
                if (!empty($anchor->ddm_id)) {
                    $query->where('ddm_id', $anchor->ddm_id);
                } else {
                    $query->whereNull('ddm_id')->where('dfm_id', $anchor->dfm_id);
                }
            } else {
                $query->where('id', $sharedId);
            }
        }

        if (empty($requester)) {
            // Anonymous visitor: only a public ("all") share is visible.
            $query->where('ddfus_p_u_username', 'all');
        } else {
            // Direct shares are stored with the recipient's email in some
            // flows, so resolve against both the login and its alias.
            $identities = array_values(array_unique(array_filter([
                $requester,
                $this->getAliasFolderbyAuthor($requester, 'user'),
            ])));

            $audience = array_values(array_unique(array_merge(
                ['all'],
                $identities,
                $this->roleShareTokens($identities)
            )));

            // Public share, a share targeted at the resolved identity, a role
            // grant ("role:<id>"), or the owner previewing their own link.
            $query->where(function ($q) use ($audience, $identities) {
                $q->whereIn('ddfus_p_u_username', $audience)
                    ->orWhereIn('p_u_username', $identities);
            });
        }

        $rows = $query->get();

        if ($rows->isEmpty()) {
            // Makes "shared link shows not permitted" diagnosable.
            logger()->info('DMS shared link not resolved', [
                'token' => $token,
                'sharedId' => $sharedId,
                'requester' => $requester ?: 'anonymous',
            ]);
        }

        return $rows;
    }

    public function getSharedFilesFolder(Request $request, $token, $sharedId = '', $users = 'all')
    {
        $data = $this->getSharedToken($request, $token, $sharedId, $users);

        if (count($data) > 0) {
            $hasil = [];
            // base64_encode-ing a big file blows PHP's memory_limit (videos!).
            // Only inline small files; hand big ones a stream path instead.
            $inlineMax = (int) env('DMS_INLINE_MAX_BYTES', 8 * 1024 * 1024);
            $single = null;

            foreach ($data as $key => $value) {
                if (!empty($value->file)) {
                    $getData = DMSDocMstr::where('id', $value->file->id)->with('folder.parentFolders')->with('shared')->first()->toArray();

                    $root = empty($getData['folder']) ? $getData['dfm_root_mstr'] : $getData['folder']['dfm_root_mstr'];
                    $path = !empty($getData['folder']) ? $this->pathCreator($getData['folder']) : '';
                    $fileName = $this->getAliasFolderbyAuthor($getData['p_u_username'], 'source') == 1
                        ? $getData['ddm_doc_real_name']
                        : $getData['ddm_doc_name'];

                    // Resolve WITHOUT reading the file into memory.
                    [$disk, $fullPath] = $this->getFilePath($getData['p_u_username'], $path, $fileName, $root);

                    if (!$disk->exists($fullPath)) {
                        continue;
                    }

                    $mime = $this->resolveMimeByName($getData['ddm_doc_real_name'] ?: $fileName, $disk->mimeType($fullPath) ?: 'application/octet-stream');
                    $size = (int) $disk->size($fullPath);

                    $hasil[] = [
                        'data' => $getData,
                        'base64Files' => $size <= $inlineMax ? 'data:' . $mime . ';base64,' . base64_encode($disk->get($fullPath)) : null,
                        'mime' => $mime,
                        'ext' => pathinfo($fileName, PATHINFO_EXTENSION),
                        'filename' => $getData['ddm_doc_real_name'],
                        'size' => $size,
                        'streamPath' => "dms/documents/{$getData['id']}/stream",
                    ];

                    $single = [$getData['p_u_username'], $path, $fileName, $root, $getData['ddm_doc_real_name']];
                }
            }

            if (count($data) === 1 && $single !== null) {
                // A single shared file: stream its raw bytes straight to the
                // browser (with Range support) instead of base64 decode/echo.
                return $this->fileStreamResponse($single[0], $single[1], $single[2], $single[3], $single[4]);
            }

            return $hasil;
        } else {
            return $this->handleError("Shared files / folder not found !");
        }
    }
}
