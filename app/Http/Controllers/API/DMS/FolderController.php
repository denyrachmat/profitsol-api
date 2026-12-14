<?php

namespace App\Http\Controllers\API\DMS;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use App\Models\DMS\DMSFolderMstr;
use App\Models\DMS\DMSDocMstr;
use App\Traits\DMS\FolderDocumentTraits;
use App\Http\Controllers\API\PORTAL\BaseController;
use App\Traits\PORTAL\GencodeTraits;
use App\Models\PORTAL\PortalGencode;
use App\Jobs\DMS\WarmFolderThumbnails;

class FolderController extends BaseController
{
    use FolderDocumentTraits, GencodeTraits;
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
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $ownerUsername = $request->p_u_username;
        $rootName = $request->dfm_root_mstr;

        // Creating inside an existing folder requires write access to it.
        // Shared folders belong to the owner, so the new folder is stored
        // under the owner's tree.
        if (!empty($request->dfm_parent_id)) {
            $parent = DMSFolderMstr::find($request->dfm_parent_id);

            if (
                $parent && $request->header('username')
                && !$this->canModifyFolder($parent, $request->header('username'))
            ) {
                return $this->handleError('You do not have write access to this shared folder.', [], 403);
            }

            if ($parent) {
                $ownerUsername = $parent->p_u_username;
                $rootName = $parent->dfm_root_mstr ?: $rootName;
            }
        }

        $stored = DMSFolderMstr::create([
            'p_u_username' => $this->getAliasFolderbyAuthor($ownerUsername, 'user'),
            'dfm_folder_name' => $request->dfm_folder_name,
            'dfm_parent_id' => $request->dfm_parent_id,
            'dfm_root_mstr' => $rootName,
        ]);

        $data = DMSFolderMstr::where('id', $stored->id)->with('parentFolders')->first()->toArray();
        if ($request->has('from_sharepoint') && $request->from_sharepoint == true) {
            PortalGencode::updateOrCreate(
                [
                    'pgm_code' => 'DMS_SHAREPOINT_SHARED',
                    'pgm_value' => $stored->id,
                ],[
                    'pgm_code' => 'DMS_SHAREPOINT_SHARED',
                    'pgm_value' => $stored->id,
                    'pgm_value2' => json_encode($request->sites),
                    'pgm_value3' => $request->url,
                    'pgm_desc' => 'Folder imported from SharePoint'
                ]
            );
        }
        try {
            $createRealFolder = $this->createNewFolder($this->getAliasFolderbyAuthor($ownerUsername, 'user'), $this->pathCreator($data), $rootName);
            return $this->handleResponse([
                'stored' => $stored,
                'store_real_folder' => $createRealFolder
            ], 'Folder created successfully !');
        } catch (\Throwable $th) {
            DMSFolderMstr::where('id', $stored->id)->delete();

            return $this->handleError($th->getMessage());
        }

    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    /**
     * Collect every accessible folder whose name matches (e.g. all "FORM"
     * folders across the user's own tree and everything shared with them).
     * Used by the page-builder files widget "collect by name" mode.
     *
     * GET dms/folderList/collect/{username}?name=FORM&limit=30
     */
    public function collectByName(Request $request, $username)
    {
        $name = trim((string) $request->query('name', ''));

        if ($name === '') {
            return $this->handleResponse([], 'No folder name given');
        }

        $limit = max(1, min((int) $request->query('limit', 30), 100));
        $alias = $this->getAliasFolderbyAuthor($username, 'user');
        $identities = array_values(array_unique(array_filter([$username, $alias])));
        $audience = $this->shareAudience($username, $alias);

        $folders = DMSFolderMstr::with('shared')
            ->where('dfm_folder_name', 'like', '%' . $name . '%')
            ->where(function ($q) use ($identities, $audience) {
                $q->whereIn('p_u_username', $identities)
                    ->orWhereHas('shared', function ($s) use ($audience) {
                        $s->whereIn('ddfus_p_u_username', $audience);
                    });
            })
            ->orderBy('dfm_folder_name')
            ->limit($limit)
            ->get();

        $hasil = $folders->map(function ($folder) use ($audience) {
            $shareRow = $folder->shared->firstWhere('ddfus_p_u_username', 'all')
                ?: $folder->shared->first(function ($row) use ($audience) {
                    return in_array($row->ddfus_p_u_username, $audience, true);
                })
                ?: $folder->shared->first();

            $pathInfo = $this->pathInfoForFolder($folder->dfm_parent_id);

            return [
                'id' => $folder->id,
                'name' => $folder->dfm_folder_name,
                'owner' => $folder->p_u_username,
                'root' => $folder->dfm_root_mstr,
                'path' => $pathInfo['path'] ?? '',
                'path_parts' => $pathInfo['path_parts'] ?? [],
                'type' => 'folder',
                'shared' => $folder->shared->toArray(),
                'share' => $shareRow && $shareRow->ddfus_token
                    ? ['token' => $shareRow->ddfus_token, 'id' => $shareRow->id]
                    : null,
            ];
        })->values();

        return $this->handleResponse($hasil, 'Data Found !!');
    }

    public function show(Request $request, $id)
    {
        $files = $this->getFolder($id);

        return $this->handleResponse($files, 'Data Found !!');
    }

    /**
     * Existence probe for auto-refreshing viewers: tells whether a folder still
     * exists and, when it does, its current parent so the client can browse up
     * the (possibly changed) tree.
     *
     * GET dms/folderList/exists/{id}
     */
    public function exists($id)
    {
        $folder = DMSFolderMstr::where('id', $id)->first();

        return $this->handleResponse([
            'id' => $folder ? (int) $folder->id : null,
            'parent_id' => $folder && $folder->dfm_parent_id ? (int) $folder->dfm_parent_id : null,
            'exists' => (bool) $folder,
        ], $folder ? 'Data Found !!' : 'Data not found !!');
    }

    public function showList(Request $request, $username, $root, $idParentFolder = null, $isFetchAll = false, $id = 0, $shared = false)
    {
        $root = in_array($root, ['', '-', 'all'], true) ? '' : $root;

        // `?include_shared=0` keeps the listing scoped to the requested drive:
        // without it, a root-level listing also merges every inbound share from
        // other roots (the explorer relies on that; the page widget does not).
        $includeShared = (string) $request->query('include_shared', '1') !== '0';

        $files = $this->getFolder($username, $idParentFolder, $root, $isFetchAll, $includeShared, $id, (bool) $shared);

        $this->warmFolderThumbnails($idParentFolder ?: $id);

        return $this->handleResponse($files, 'Data Found !!');
    }

    /**
     * Deep search across the caller's own folders and files (all sub-folders
     * under the selected root). Every hit carries its ancestry so the UI can
     * show where it lives and jump straight to it.
     *
     * GET dms/folderList/search/{username}/{root?}?q=...&limit=...
     */
    public function search(Request $request, $username, $root = '-')
    {
        try {
            $term = trim((string) $request->query('q', ''));
            $limit = (int) $request->query('limit', 25);
            $limit = max(1, min($limit, 50));

            if ($term === '') {
                return $this->handleResponse([
                    'query' => '',
                    'folders' => [],
                    'files' => [],
                    'total' => 0,
                ], 'Data Found !!');
            }

            $alias = $this->getAliasFolderbyAuthor($username, 'user');
            $rootFilter = in_array($root, ['', '-', 'all'], true) ? null : $root;
            $like = '%' . $term . '%';

            // Optional scope: search only the selected folder and everything
            // below it (the files widget searches its own subtree, not the
            // whole drive).
            $folderId = (int) $request->query('folder_id', 0);
            $descendantIds = null;

            if ($folderId > 0) {
                $allFolders = DMSFolderMstr::where('p_u_username', $alias)
                    ->when($rootFilter, function ($q) use ($rootFilter) {
                        $q->where('dfm_root_mstr', $rootFilter);
                    })
                    ->get(['id', 'dfm_parent_id']);

                $children = [];
                foreach ($allFolders as $row) {
                    $children[(int) ($row->dfm_parent_id ?? 0)][] = (int) $row->id;
                }

                $descendantIds = [];
                $queue = [$folderId];

                while (!empty($queue)) {
                    $id = array_pop($queue);

                    if (isset($descendantIds[$id])) {
                        continue;
                    }

                    $descendantIds[$id] = true;

                    foreach ($children[$id] ?? [] as $child) {
                        $queue[] = $child;
                    }
                }

                $descendantIds = array_keys($descendantIds);
            }

            $folders = DMSFolderMstr::with('shared')
                ->where('p_u_username', $alias)
                ->when($rootFilter, function ($q) use ($rootFilter) {
                    $q->where('dfm_root_mstr', $rootFilter);
                })
                ->when($descendantIds !== null, function ($q) use ($descendantIds) {
                    $q->whereIn('id', $descendantIds);
                })
                ->where('dfm_folder_name', 'like', $like)
                ->orderBy('dfm_folder_name')
                ->limit($limit)
                ->get();

            $files = DMSDocMstr::with('shared')
                ->where('p_u_username', $alias)
                ->when($rootFilter, function ($q) use ($rootFilter) {
                    $q->where('dfm_root_mstr', $rootFilter);
                })
                ->when($descendantIds !== null, function ($q) use ($descendantIds) {
                    $q->whereIn('dfm_id', $descendantIds);
                })
                ->where(function ($q) use ($like) {
                    $q->where('ddm_doc_name', 'like', $like)
                        ->orWhere('ddm_doc_real_name', 'like', $like);
                })
                ->orderBy('ddm_doc_real_name')
                ->limit($limit)
                ->get();

            $sharePoint = PortalGencode::where('pgm_code', 'DMS_SHAREPOINT_SHARED')
                ->whereIn('pgm_value', $folders->pluck('id')->merge($files->pluck('id'))->map(function ($id) {
                    return (string) $id;
                })->all())
                ->get()
                ->keyBy('pgm_value');

            $folderRows = $folders->map(function ($item) use ($sharePoint) {
                $pathInfo = $this->pathInfoForFolder($item->dfm_parent_id);
                $sp = $sharePoint->get((string) $item->id);

                return array_merge($item->toArray(), [
                    'type' => 'folder',
                    'path' => $pathInfo['path'],
                    'path_parts' => $pathInfo['path_parts'],
                    'from_sharepoint' => $sp ? true : false,
                    'sites' => $sp && $sp->pgm_value2 ? json_decode($sp->pgm_value2) : '',
                    'url' => $sp->pgm_value3 ?? '',
                ]);
            })->values();

            $fileRows = $files->map(function ($item) use ($sharePoint) {
                $pathInfo = $this->pathInfoForFolder($item->dfm_id);
                $sp = $sharePoint->get((string) $item->id);

                return array_merge($item->toArray(), [
                    'type' => 'file',
                    'path' => $pathInfo['path'],
                    'path_parts' => $pathInfo['path_parts'],
                    'from_sharepoint' => $sp ? true : false,
                    'sites' => $sp && $sp->pgm_value2 ? json_decode($sp->pgm_value2) : '',
                    'url' => $sp->pgm_value3 ?? '',
                ]);
            })->values();

            return $this->handleResponse([
                'query' => $term,
                'folders' => $folderRows,
                'files' => $fileRows,
                'total' => $folderRows->count() + $fileRows->count(),
            ], 'Data Found !!');
        } catch (\Throwable $th) {
            return $this->handleError($th->getMessage());
        }
    }

    /**
     * Queue thumbnail generation for a browsed folder (at most once every
     * 30 minutes per folder), so static thumbnails exist for the next visits.
     */
    protected function warmFolderThumbnails($folderId)
    {
        if (!is_numeric($folderId) || (int) $folderId <= 0) {
            return;
        }

        if (Cache::add('dms_thumbs_warm_' . (int) $folderId, 1, 1800)) {
            WarmFolderThumbnails::dispatch((int) $folderId);
        }
    }

    /**
     * Flat folder + file listing under a specific storage path.
     * Query: ?recursive=1 to include all children recursively.
     *        ?type=folder|file to list only that kind (default: both).
     *        ?realtime=1 to also diff disk vs DB (folder ID or empty path only).
     */
    public function browse(Request $request, $users, $root, $path = null)
    {
        try {
            $recursive = filter_var($request->query('recursive', false), FILTER_VALIDATE_BOOLEAN);
            $realtime = filter_var($request->query('realtime', false), FILTER_VALIDATE_BOOLEAN);
            $type = strtolower(trim($request->query('type', 'both')));
            $wantFolders = in_array($type, ['both', 'folder', 'folders'], true);
            $wantFiles = in_array($type, ['both', 'file', 'files'], true);
            if (!$wantFolders && !$wantFiles) {
                $wantFolders = $wantFiles = true;
            }

            if (filter_var($request->query('refresh', false), FILTER_VALIDATE_BOOLEAN)) {
                // Force a fresh SMB/disk stat on the next installDisk() call.
                clearstatcache(true);
            }

            $data = $this->browsePath($users, $root, $path ?? '', $recursive, $wantFolders && $wantFiles ? 'both' : ($wantFolders ? 'folder' : 'file'));

            $sync = null;
            if ($realtime) {
                $trimmed = trim($path ?? '', '/');
                if ($trimmed !== '' && !is_numeric($trimmed)) {
                    return $this->handleError('Realtime check requires a folder ID or empty path.');
                }
                $syncTypes = [];
                if ($wantFolders) {
                    $syncTypes[] = 'folder';
                }
                if ($wantFiles) {
                    $syncTypes[] = 'file';
                }
                $sync = $this->browseRealtimeCheck(
                    $users,
                    $root,
                    $trimmed === '' ? null : (int) $trimmed,
                    $data,
                    $this->browseScanPath,
                    $syncTypes
                );
            }

            if ($request->query('debug')) {
                return $this->handleResponse([
                    'rows' => $data,
                    'sync' => $sync,
                    'debug' => array_merge(
                        $this->browseDebugInfo($users, $root),
                        [
                            'recursive' => $recursive,
                            'total' => count($data),
                        ]
                    ),
                ], 'Data Found !!');
            }

            if ($sync !== null) {
                return $this->handleResponse([
                    'rows' => $data,
                    'sync' => $sync,
                ], 'Data Found !!');
            }

            return $this->handleResponse($data, 'Data Found !!');
        } catch (\Throwable $th) {
            return $this->handleError($th->getMessage());
        }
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
        $folder = DMSFolderMstr::with('parentFolders')->find($id);

        if (!$folder) {
            return $this->handleError('Folder not found', [], 404);
        }

        $username = $request->header('username') ?: $request->input('p_u_username') ?: $request->input('username');

        if (empty($username)) {
            return $this->handleError('Unauthorized', [], 401);
        }

        if (!$this->canModifyFolder($folder, $username)) {
            return $this->handleError('You do not have write access to this shared folder.', [], 403);
        }

        $validated = $request->validate([
            'dfm_folder_name' => 'required|string|max:200',
        ]);

        $newName = $this->sanitizeDmsName($validated['dfm_folder_name']);

        if ($newName === '') {
            return $this->handleError('Invalid folder name.', [], 422);
        }

        if ($newName === $folder->dfm_folder_name) {
            return $this->handleResponse($folder, 'No change');
        }

        // Sibling collision (same parent + same owner).
        $alreadyExists = DMSFolderMstr::where('p_u_username', $folder->p_u_username)
            ->where('dfm_root_mstr', $folder->dfm_root_mstr)
            ->where('dfm_parent_id', $folder->dfm_parent_id)
            ->where('id', '<>', $folder->id)
            ->whereRaw('LOWER(dfm_folder_name) = ?', [mb_strtolower($newName)])
            ->exists();

        if ($alreadyExists) {
            return $this->handleError('A folder with that name already exists here.', [], 422);
        }

        $oldPath = $this->pathCreator($folder->toArray());
        $parentPath = dirname($oldPath);
        $parentPath = in_array($parentPath, ['.', '\\', '/', ''], true) ? '' : trim(str_replace('\\', '/', $parentPath), '/');
        $newPath = ($parentPath !== '' ? $parentPath . '/' : '') . $newName;

        try {
            $author = $folder->p_u_username;
            $root = $folder->dfm_root_mstr;
            $base = trim($this->getAliasFolderbyAuthor($author), '/');

            $disk = $this->getDiskAlias($author, $root);
            $oldRel = trim($base . '/' . ltrim($oldPath, '/'), '/');
            $newRel = trim($base . '/' . ltrim($newPath, '/'), '/');

            // Keep the physical folder in sync; children follow automatically
            // because their path is derived from the parent chain.
            if ($disk->directoryExists($oldRel) && $oldRel !== $newRel) {
                $disk->move($oldRel, $newRel);
            }

            $folder->update(['dfm_folder_name' => $newName]);
        } catch (\Throwable $e) {
            logger()->error('DMS folder rename failed', [
                'folder_id' => $folder->id,
                'old' => $oldPath,
                'new' => $newPath,
                'error' => $e->getMessage(),
            ]);

            return $this->handleError('Rename failed: ' . $e->getMessage(), [], 500);
        }

        return $this->handleResponse($folder->fresh(), 'Folder renamed');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, $id)
    {
        $splitID = explode(",", base64_decode($id));

        // Never delete a folder the caller only has read access to.
        foreach ($splitID as $folderId) {
            $folder = DMSFolderMstr::find($folderId);

            if (
                $folder && $request->header('username')
                && !$this->canModifyFolder($folder, $request->header('username'))
            ) {
                return $this->handleError('You do not have write access to this shared folder.', [], 403);
            }
        }

        $data = DMSFolderMstr::whereIn('id', $splitID)->with('parentFolders')->get()->toArray();

        $deleteRealFolder = [];
        foreach ($data as $key => $value) {
            $delete = $this->deleteFolder(
                $value['p_u_username'],
                $this->pathCreator($value), 
                $value['dfm_root_mstr']
            );

            if ($delete) {
                DMSFolderMstr::where('id', $value['id'])->delete();
                DMSDocMstr::where('dfm_id', $value['id'])->delete();
            }

            $deleteRealFolder[] = $this->pathCreator($value);
        }
        return $this->handleResponse([
            'deleted' => $data,
            'delete_real_folder' => $deleteRealFolder
        ], 'Folder deleted successfully !');
    }
}
