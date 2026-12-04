<?php

namespace App\Http\Controllers\API\PORTAL;

use App\Http\Controllers\API\CMS\FormController;
use App\Http\Controllers\API\PORTAL\BaseController;
use App\Models\CMS\FormMaster;
use App\Models\CMS\FormMasterTitle;
use App\Models\DMS\DMSShareDet;
use Illuminate\Http\Request;
use App\Traits\PORTAL\GencodeTraits;
use App\Models\PORTAL\PortalGencode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Jobs\PORTAL\notifSentQueue;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Support\SqlDialect;

class FrontPageController extends BaseController
{
    use GencodeTraits;

    protected $headerImage = null;

    private function normalizeIntId($value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || $trimmed === '#') {
                return null;
            }

            if (!is_numeric($trimmed)) {
                return null;
            }

            $value = $trimmed;
        }

        if (!is_numeric($value)) {
            return null;
        }

        $intValue = (int) $value;

        return $intValue > 0 ? $intValue : null;
    }

    private function clearNavMenuCache(): void
    {
        Cache::forget('portal.nav_menu.default.all');
        Cache::forget('portal.nav_menu.all.all');

        foreach (Cache::get('portal.nav_menu.role_keys', []) as $key) {
            Cache::forget($key);
        }
        Cache::forget('portal.nav_menu.role_keys');
    }

    private function trackNavMenuCacheKey(string $key): void
    {
        $keys = Cache::get('portal.nav_menu.role_keys', []);
        if (!in_array($key, $keys, true)) {
            $keys[] = $key;
            Cache::put('portal.nav_menu.role_keys', $keys, now()->addMinutes(10));
        }
    }

    function __construct()
    {
        $this->headerImage = null;
    }
    public function getFPMenu($id = '', ?Request $request = null)
    {
        if (empty($id)) {
            $data = $this->getDataGencode('FP_CONF_MENU', [], [
                'idx' => 'id',
                'value' => 'pgm_value',
                'label' => 'pgm_desc',
                'icon' => 'pgm_value2',
                'index' => 'pgm_value3',
                'isFrontData' => 'pgm_desc2',
            ]);
        } else {
            $data = $this->getDataGencode('FP_CONF_MENU', ['id' => $id], [
                'idx' => 'id',
                'value' => 'pgm_value',
                'label' => 'pgm_desc',
                'icon' => 'pgm_value2',
                'index' => 'pgm_value3',
                'isFrontData' => 'pgm_desc2',
            ]);
        }

        foreach ($data as $key => $value) {
            $dataMapFP = $this->getDataGencode(
                'FP_CONF_MENU_VIEW',
                [
                    'pgm_value' => !empty($request) ? $request->header('username', '') : '',
                    'pgm_value2' => $value['idx']
                ],
                [
                    'idx' => 'id',
                    'value' => 'pgm_value3',
                    'label' => 'pgm_desc',
                    'icon' => 'pgm_value2',
                ],
                [],
                true
            );
            $data[$key]['view_option'] = $dataMapFP['value'] ?? (
                $value['isFrontData'] == 1 ? 'all' : 'own'
            );
        }

        usort($data, function ($a, $b) {
            return ($a['index'] ?? 0) <=> ($b['index'] ?? 0);
        });

        if (empty($data)) {
            return $this->handleError('No front page menu found', 404);
        } else {
            return $this->handleResponse($data, 'Front page menu retrieved successfully');
        }
    }

    /**
     * Front Page Configuration menus granted to the requesting user
     * (UPDATE_FP). Lets the admin dialog pick up newly added menus without
     * requiring a re-login, since the login response is cached client-side.
     */
    public function getMyFPMenu(Request $request)
    {
        $username = trim((string) $request->header('username', ''));
        if ($username === '') {
            return $this->handleError('Unauthorized', [], 401);
        }

        $dataGencode = $this->getDataGencode(
            'UPDATE_FP',
            ['pgm_value' => $username],
            ['ID_MENU' => 'pgm_value2|int']
        );

        $menus = [];
        foreach ($dataGencode as $valueGencode) {
            $menu = $this->getFPMenu($valueGencode['ID_MENU'])->getOriginalContent()['data'][0] ?? [];
            if (!empty($menu)) {
                $menus[] = $menu;
            }
        }

        return $this->handleResponse($menus, 'Front page menu retrieved successfully');
    }

    public function getNavMenuFromAPI($showAll = false)
    {
        $roleFilter = (bool) request()->query('rolefilter', false);
        $requestRole = trim((string) request()?->header('roleid'));
        $roleTag = $roleFilter ? ('role.' . ($requestRole !== '' ? $requestRole : 'none')) : 'all';
        $cacheKey = 'portal.nav_menu.' . ($showAll ? 'all' : 'default') . '.' . $roleTag;

        if ($roleFilter) {
            $this->trackNavMenuCacheKey($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($showAll) {
            return $this->getNavMenu([], (bool) $showAll);
        });
    }

    public function getNavMenu($data = [], $showAll = false, $id = '')
    {
        $requestRole = trim((string) request()?->header('roleid'));

        if (empty($data)) {
            $data = $this->getDataGencode('FP_NAV', !empty($id) ? ['id' => $id] : [], [
                'idx' => 'id',
                'value' => 'id',
                'label' => 'pgm_value',
                'icon' => 'pgm_value2',
                'type' => 'pgm_desc',
                'linkto' => 'pgm_value3',
                'page' => 'pgm_value3',
                'url' => 'pgm_value3',
                'children' => 'children',
                'parent' => 'pgm_parent',
                'tags' => 'pgm_desc2',
                'dmsShared' => 'pgm_desc3|bool',
                'order' => 'pgm_order',
            ], [
                'pgm_order' => 'asc',
                'id' => 'asc'
            ], false, true, $showAll);
        }

        if (!empty($data)) {
            $rolesMap = $this->navRolesMap();

            $withRoles = function ($items) use (&$withRoles, $rolesMap) {
                foreach ($items as &$navItem) {
                    $navId = (string) ($navItem['idx'] ?? ($navItem['value'] ?? ''));
                    $navItem['roles'] = $navId !== '' ? ($rolesMap[$navId] ?? []) : [];

                    if (isset($navItem['children']) && is_array($navItem['children'])) {
                        $navItem['children'] = $withRoles($navItem['children']);
                    }
                }
                unset($navItem);
                return $items;
            };
            $data = $withRoles($data);

            // Global filter: restricted menus only show for their assigned
            // roles. Opt-in so management screens (which must see everything)
            // keep working — they simply don't send ?rolefilter=1.
            if (request()->query('rolefilter')) {
                $data = $this->filterNavByRole($data, $requestRole !== '' ? $requestRole : null);
            }
        }

        $pages = $this->getDataGencode('URL_PAGE_GEN', [], [
            'value' => 'pgm_value',
            'url' => 'pgm_desc',
            'is_main' => 'pgm_value2',
            'desc' => 'pgm_desc2',
        ]);

        $pagesByValue = [];
        foreach ($pages as $page) {
            if (isset($page['value'])) {
                $pagesByValue[(string) $page['value']] = $page;
            }
        }

        $postsByTagsCache = [];

        $processTree = function ($items) use (&$processTree, $pagesByValue, &$postsByTagsCache) {
            foreach ($items as &$navItem) {
                $pageData = $pagesByValue[(string) ($navItem['linkto'] ?? '')] ?? [];

                $navItem['is_main'] = $pageData['is_main'] ?? 0;
                $navItem['pages'] = $pageData;
                $navItem['url'] = isset($pageData['url']) ? (string) $pageData['url'] : '';
                $navItem['forms'] = [];

                if (isset($navItem['children']) && is_array($navItem['children']) && count($navItem['children']) > 0) {
                    $navItem['children'] = $processTree($navItem['children']);
                }

                if (!empty($navItem['tags'])) {
                    $decodedTags = is_array($navItem['tags'])
                        ? $navItem['tags']
                        : json_decode((string) $navItem['tags'], true);

                    if (is_array($decodedTags) && count($decodedTags) > 0) {
                        $tagsKey = md5(json_encode(array_values($decodedTags)));

                        if (!isset($postsByTagsCache[$tagsKey])) {
                            $postsByTagsCache[$tagsKey] = FormMasterTitle::query()
                                ->select('cms_form_mstr_title.id', 'cms_form_mstr_title.cfmt_title')
                                ->leftJoin(DB::raw('STX_PORTAL.dbo.portal_gencode_mstr as pgTags'), function ($join) {
                                    $join->on(DB::raw('STX_CMS.dbo.cms_form_mstr_title.id'), '=', 'pgTags.pgm_value')
                                        ->where('pgTags.pgm_code', 'FP_TAGS_LIST')
                                        ->whereNotNull('pgTags.pgm_value2');
                                })
                                ->join(DB::raw('STX_PORTAL.dbo.portal_gencode_mstr as pg'), function ($join) {
                                    $join->on(DB::raw('STX_CMS.dbo.cms_form_mstr_title.id'), '=', 'pg.pgm_value')
                                        ->where('pg.pgm_code', 'FP_PUBLISH_POSTS')
                                        ->whereNotNull('pg.pgm_value2');
                                })
                                ->where('cms_form_mstr_title.cfmt_quiz_flag', 3)
                                ->whereIn('pgTags.pgm_value2', array_values($decodedTags))
                                ->orderBy('cms_form_mstr_title.created_at', 'desc')
                                ->limit(5)
                                ->get()
                                ->toArray();
                        }

                        $resultForm = [];
                        foreach ($postsByTagsCache[$tagsKey] as $value) {
                            $postId = (int) ($value['id'] ?? 0);
                            if ($postId <= 0) {
                                continue;
                            }

                            $resultForm[] = [
                                'idx' => (string) ($value['id'] ?? $navItem['idx'] ?? ''),
                                'value' => (string) ($value['id'] ?? $navItem['idx'] ?? ''),
                                'label' => $value['cfmt_title'] ?? '',
                                'icon' => 'label',
                                'type' => 'page',
                                'linkto' => (string) ($value['id'] ?? '#'),
                                'page' => (string) ($value['id'] ?? '#'),
                                'url' => (string) ($value['id'] ?? '#'),
                                // Keep payload lightweight to avoid OOM on big nav trees
                                'forms' => [],
                            ];
                        }

                        $navItem['children'] = $resultForm;
                    }
                }
            }

            unset($navItem);
            return $items;
        };

        $data = $processTree($data);

        if (empty($data)) {
            return $this->handleError('No navigation menu found', 404);
        } else {
            return $this->handleResponse($data, 'Navigation menu retrieved successfully');
        }
    }

    public function saveNavMenu(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|string',
            'label' => 'nullable|string',
            'icon' => 'nullable|string',
            'dmsShared' => 'nullable|boolean',
        ]);

        $resolvedParent = !empty(trim((string) $request->parent))
            ? trim((string) $request->parent)
            : null;

        $existingNav = null;
        if (!empty($request->id)) {
            $existingNav = PortalGencode::where('pgm_code', 'FP_NAV')
                ->where('id', $request->id)
                ->first();

            if (!$existingNav) {
                return $this->handleError('Navigation menu not found', 404);
            }
        }

        $getLastOrder = PortalGencode::where('pgm_code', 'FP_NAV')
            ->where('pgm_parent', $resolvedParent)
            ->when($existingNav, function ($query) use ($existingNav) {
                $query->where('id', '<>', $existingNav->id);
            })
            ->orderBy('pgm_order', 'desc')
            ->first();

        $resolvedOrder = $existingNav
            ? (
                (string) ($existingNav->pgm_parent ?? '') === (string) ($resolvedParent ?? '')
                ? $existingNav->pgm_order
                : (($getLastOrder->pgm_order ?? 0) + 1)
            )
            : (($getLastOrder->pgm_order ?? 0) + 1);

        $linkValue = $data['type'] === 'page'
            ? ($request->page !== null ? (string) $request->page : null)
            : ($request->url ?? null);

        $resolvedLabel = $data['label'] ?? ($existingNav->pgm_value ?? null);
        $resolvedIcon = $data['icon'] ?? ($existingNav->pgm_value2 ?? null);
        $resolvedValue = $linkValue ?? ($existingNav->pgm_value3 ?? null);

        $gencode = PortalGencode::updateOrCreate(
            [
                'id' => $request->id ?? null,
                'pgm_code' => 'FP_NAV',
            ],
            [
                'pgm_code' => 'FP_NAV',
                'pgm_value' => $resolvedLabel,
                'pgm_value2' => $resolvedIcon,
                'pgm_desc' => $data['type'],
                'pgm_value3' => $resolvedValue,
                'pgm_desc2' => $request->has('tags') && !empty($request->tags) ? json_encode($request->tags) : null,
                'pgm_desc3' => isset($data['dmsShared']) && $data['dmsShared'] == true ? '1' : '0',
                'pgm_parent' => $resolvedParent,
                'pgm_order' => $resolvedOrder,
            ]
        );

        // The role allowlist lives in a companion gencode row (FP_NAV_ROLES)
        // because FP_NAV's own columns are all taken. Only touch it when the
        // caller actually sent a `roles` field, so unrelated saves don't wipe it.
        if ($request->has('roles')) {
            $this->saveNavRoles($gencode->id, $request->input('roles'));
        }

        $this->clearNavMenuCache();

        return $this->handleResponse($gencode, 'Navigation menu saved successfully');
    }

    /**
     * Persist the global role allowlist of a nav item. An empty list removes the
     * restriction (visible to everyone).
     */
    private function saveNavRoles($navId, $roles): void
    {
        $normalized = [];
        if (is_array($roles)) {
            foreach ($roles as $role) {
                if (is_array($role)) {
                    $role = $role['value'] ?? ($role['id'] ?? null);
                }
                $role = $role === null ? null : trim((string) $role);
                if ($role !== null && $role !== '') {
                    $normalized[$role] = $role;
                }
            }
        }
        $normalized = array_values($normalized);

        if (empty($normalized)) {
            PortalGencode::where('pgm_code', 'FP_NAV_ROLES')
                ->whereRaw(SqlDialect::castText('pgm_value', 'sqlsrv') . ' = ?', [(string) $navId])
                ->delete();
            return;
        }

        PortalGencode::updateOrCreate(
            ['pgm_code' => 'FP_NAV_ROLES', 'pgm_value' => (string) $navId],
            [
                'pgm_code' => 'FP_NAV_ROLES',
                'pgm_value' => (string) $navId,
                'pgm_value2' => json_encode($normalized),
                'pgm_desc' => 'nav_roles',
            ]
        );
    }

    /**
     * Map of nav id => role allowlist (list of role ids).
     *
     * @return array<string, string[]>
     */
    private function navRolesMap(): array
    {
        $rows = PortalGencode::where('pgm_code', 'FP_NAV_ROLES')->get();
        $map = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->pgm_value2, true);
            $map[(string) $row->pgm_value] = is_array($decoded)
                ? array_values(array_map('strval', $decoded))
                : [];
        }
        return $map;
    }

    /**
     * Keep only nav items whose role allowlist is empty (public) or contains the
     * requester's role. Parents left without children are dropped only when they
     * are pure section headers (no own link).
     */
    private function filterNavByRole($items, ?string $roleId): array
    {
        if (!is_array($items)) {
            return [];
        }

        $roleId = $roleId === null ? '' : trim($roleId);
        $out = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $roles = array_map('strval', $item['roles'] ?? []);
            $allowed = empty($roles) || ($roleId !== '' && in_array($roleId, $roles, true));
            if (!$allowed) {
                continue;
            }

            $hadChildren = isset($item['children']) && is_array($item['children']) && count($item['children']) > 0;
            if ($hadChildren) {
                $item['children'] = $this->filterNavByRole($item['children'], $roleId);

                $ownLink = (string) ($item['url'] ?? ($item['linkto'] ?? ''));
                if (empty($item['children']) && $ownLink === '') {
                    continue;
                }
            }

            $out[] = $item;
        }

        return $out;
    }
    public function deleteNavMenu($id)
    {
        $gencode = PortalGencode::where('id', $id)->first();
        if (!$gencode) {
            return $this->handleError('Navigation menu not found', 404);
        }

        // Also delete all children with pgm_parent = $id
        $childIds = PortalGencode::where('pgm_code', 'FP_NAV')
            ->where('pgm_parent', $id)
            ->pluck('id')
            ->map(fn ($childId) => (string) $childId)
            ->all();

        PortalGencode::where('pgm_parent', $id)->delete();
        $gencode->delete();

        PortalGencode::where('pgm_code', 'FP_NAV_ROLES')
            ->where(function ($query) use ($id, $childIds) {
                $query->whereRaw(SqlDialect::castText('pgm_value', 'sqlsrv') . ' = ?', [(string) $id]);
                if (!empty($childIds)) {
                    $query->orWhereIn('pgm_value', $childIds);
                }
            })
            ->delete();

        $this->clearNavMenuCache();

        return $this->handleResponse([], 'Navigation menu deleted successfully');
    }

    public function getNavConf($id = '')
    {
        $data = $this->getDataGencode('FP_NAV_LIST_CONF', !empty($id) ? ['id' => $id] : [], [
            'keys' => 'pgm_value',
            'config' => 'pgm_value2',
            'url' => 'pgm_value3',
            'label' => 'pgm_desc',
            'method' => 'pgm_desc2',
            'order' => 'pgm_parent',
            'color' => 'pgm_desc3',
            'idx' => 'id',
            'children' => 'children',
        ], [], false, true);

        if (empty($data)) {
            return $this->handleError('No navigation configuration found', 404);
        } else {
            return $this->handleResponse($data, 'Navigation configuration retrieved successfully');
        }
    }

    public function updateOrderNav(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'order' => 'required|integer',
            'parentID' => 'nullable|integer',
        ]);

        $datas = PortalGencode::where('id', $data['id'])->where('pgm_code', 'FP_NAV')->first();

        if (!$datas) {
            return $this->handleError('Navigation item not found', 404);
        } else {
            $checkPrevOrder = PortalGencode::where('pgm_parent', $data['parentID'])
                ->where('pgm_code', 'FP_NAV')
                ->where('pgm_order', $data['order'])
                ->first();

            if ($checkPrevOrder) {
                $checkPrevOrder->pgm_order = $datas->pgm_order;
                $checkPrevOrder->save();
            }

            $datas->pgm_order = $data['order'];

            $datas->save();
        }

        PortalGencode::where('pgm_parent', $data['parentID'])
            ->where('pgm_code', 'FP_NAV')
            ->orderBy('pgm_order', 'asc')
            ->orderBy('id', 'asc')
            ->get()->each(function ($item, $index) {
                $item->pgm_order = $index + 1;
                $item->save();
            });

        $this->clearNavMenuCache();


        return $this->handleResponse([], 'Navigation order updated successfully');
    }

    public function updateMainPage($id, $state)
    {
        $gencode = PortalGencode::updateOrCreate(
            [
                'pgm_value' => $id,
                'pgm_code' => 'URL_PAGE_GEN'
            ],
            ['pgm_value2' => $state]
        );

        // return $gencode;

        // Update Home Page nav menu to point to this page if state is 1 (active)
        $this->saveNavMenu(new Request([
            'id' => '116',
            'type' => 'page',
            'page' => $id,
        ]));

        PortalGencode::where('pgm_code', 'URL_PAGE_GEN')
            ->where('pgm_value', '<>', $id)
            ->update(['pgm_value2' => '0']); // Ensure '0' is a non-null string

        return $this->handleResponse($gencode, 'Main page content updated successfully');
    }

    public function getMainConf($id = '')
    {
        $data = $this->getDataGencode('FP_GENERAL_CONF', !empty($id) ? ['id' => $id] : [], [
            'keys' => 'pgm_value',
            'config' => 'pgm_value2',
            'url' => 'pgm_value3',
            'label' => 'pgm_desc',
            'method' => 'pgm_desc2',
            'color' => 'pgm_desc3',
            'idx' => 'id',
            'children' => 'children',
            'parent' => 'pgm_parent',
        ], [], false, true);

        if (empty($data)) {
            return $this->handleError('No navigation configuration found', 404);
        } else {
            return $this->handleResponse($data, 'Navigation configuration retrieved successfully');
        }
    }

    public function saveMainConf(Request $request)
    {
        $data = $request->input('data', []);

        if (!is_array($data) || empty($data)) {
            return $this->handleError('No configuration data provided', 400);
        }

        // Validation rules for each config item
        $rules = [
            '*.keys' => 'required|string',
            '*.config' => 'nullable|string',
            '*.url' => 'nullable|string',
            '*.method' => 'nullable|string',
            '*.color' => 'nullable|string',
            '*.children' => 'nullable|array',
            '*.parent' => 'nullable',
        ];

        // Validate the array of configs
        $validated = $request->validate([
            'data' => 'required|array',
            'data.*.keys' => 'required|string',
            'data.*.config' => 'nullable|string',
            'data.*.url' => 'nullable|string',
            'data.*.method' => 'nullable|string',
            'data.*.color' => 'nullable|string',
            'data.*.children' => 'nullable|array',
            'data.*.parent' => 'nullable',
        ]);

        // Recursive function to save config and children
        $saveConfig = function ($configs, $parentId = null) use (&$saveConfig) {
            foreach ($configs as $item) {
                $gencode = PortalGencode::updateOrCreate(
                    [
                        'pgm_code' => 'FP_GENERAL_CONF',
                        'pgm_value' => $item['keys'],
                        'pgm_parent' => $item['parent'] ?? $parentId,
                    ],
                    [
                        'pgm_value2' => $item['config'] ?? null,
                        'pgm_value3' => $item['url'] ?? null,
                        'pgm_desc' => isset($item['label']) ? ($item['label'] === null ? ' ' : $item['label']) : '',
                        'pgm_desc2' => $item['method'] ?? null,
                        'pgm_desc3' => $item['color'] ?? null,
                        'pgm_parent' => $item['parent'] ?? $parentId,
                    ]
                );
                if (isset($item['children']) && is_array($item['children']) && count($item['children']) > 0) {
                    $saveConfig($item['children'], $gencode->id);
                }
            }
        };

        $saveConfig($data);

        return $this->handleResponse([], 'Main configuration saved successfully');
    }

    public function saveTags(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'tags' => 'required|array',
        ]);

        // Replace the whole category set for this post. The old updateOrCreate
        // key did not include the tag value, so every category overwrote the
        // previous one and only the last tag survived.
        PortalGencode::where('pgm_code', 'FP_TAGS_LIST')
            ->where('pgm_value', $request->id)
            ->forceDelete();

        $getTags = [];
        $cleanTags = [];
        foreach ($data['tags'] as $tag) {
            if (!is_scalar($tag)) {
                continue;
            }

            $tag = trim((string) $tag);
            if ($tag === '') {
                continue;
            }

            $cleanTags[$tag] = $tag;
        }

        foreach (array_values($cleanTags) as $tag) {
            $getTags[] = PortalGencode::create([
                'pgm_code' => 'FP_TAGS_LIST',
                'pgm_value' => $request->id,
                'pgm_value2' => $tag,
                'pgm_desc' => 'Tags assignment',
            ])->toArray();
        }

        return $this->handleResponse($getTags, 'Tags saved successfully');
    }

    public function saveHashTags(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'hashtags' => 'required|array',
        ]);

        // Same fix as saveTags: persist the full hashtag set, not just the last.
        PortalGencode::where('pgm_code', 'FP_HASHTAGS_LIST')
            ->where('pgm_value', $request->id)
            ->forceDelete();

        $getTags = [];
        $cleanTags = [];
        foreach ($data['hashtags'] as $tag) {
            if (!is_scalar($tag)) {
                continue;
            }

            $tag = trim((string) $tag);
            if ($tag === '') {
                continue;
            }

            $cleanTags[$tag] = $tag;
        }

        foreach (array_values($cleanTags) as $tag) {
            $getTags[] = PortalGencode::create([
                'pgm_code' => 'FP_HASHTAGS_LIST',
                'pgm_value' => $request->id,
                'pgm_value2' => $tag,
                'pgm_desc' => 'Hashtags assignment',
            ])->toArray();
        }

        return $this->handleResponse($getTags, 'Hashtags saved successfully');
    }

    public function removeHashTag($id, $tag)
    {
        $gencode = PortalGencode::where('pgm_code', 'FP_HASHTAGS_LIST')
            ->where('pgm_value', $id)
            ->where(DB::raw(SqlDialect::castText('pgm_value2', 'sqlsrv')), $tag)
            ->first();

        if (!$gencode) {
            return $this->handleError('Hashtag not found', 404);
        }

        $gencode->delete();

        return $this->handleResponse([], 'Hashtag removed successfully');
    }

    public function removeTag($id, $tag)
    {
        $gencode = PortalGencode::where('pgm_code', 'FP_TAGS_LIST')
            ->where('pgm_value', $id)
            ->where(DB::raw(SqlDialect::castText('pgm_value2', 'sqlsrv')), $tag)
            ->first();

        if (!$gencode) {
            return $this->handleError('Tag not found', 404);
        }

        $gencode->delete();

        return $this->handleResponse([], 'Tag removed successfully');
    }

    public function getPosts(Request $request)
    {
        $data = $this->getDataGencode('FP_POSTS', [], [
            'value' => 'pgm_value',
            'label' => 'pgm_desc',
            'icon' => 'pgm_value2',
            'index' => 'pgm_value3',
        ]);

        usort($data, function ($a, $b) {
            return ($a['index'] ?? 0) <=> ($b['index'] ?? 0);
        });

        if (empty($data)) {
            return $this->handleError('No posts found', 404);
        } else {
            return $this->handleResponse($data, 'Posts retrieved successfully');
        }
    }

    public function publishPost(Request $request, $id, $state = 0)
    {
        $existingPublish = PortalGencode::where('pgm_code', 'FP_PUBLISH_POSTS')
            ->where('pgm_value', $id)
            ->first();

        // Reuse the existing publish timestamp so repeated calls for an already
        // published post do not create a new notification event. Unpublishing
        // clears it, so a later republish is a genuinely new event.
        $publishAt = null;
        if ($state == 1) {
            $publishAt = ($existingPublish && !empty($existingPublish->pgm_value2))
                ? $existingPublish->pgm_value2
                : date('Y-m-d H:i:s');
        }

        $data = PortalGencode::updateOrCreate(
            [
                'pgm_code' => 'FP_PUBLISH_POSTS',
                'pgm_value' => $id,
            ],
            [
                'pgm_value' => $id,
                'pgm_value2' => $publishAt,
                'pgm_desc' => $state == 1 ? "Post $id published" : 'Post unpublished',
            ]
        );

        if ($state == 1) {
            $listNotifData = [];

            $formController = app(FormController::class);
            $dataForm = $formController->viewByID((int) $id)->getOriginalContent()['data']['value'] ?? [];

            // Categories to match subscribers on: posts use `tags`; a page-as-post
            // keeps its categories under `feedCategories`.
            $notifCategories = array_values(array_unique(array_merge(
                is_array($dataForm['tags'] ?? null) ? $dataForm['tags'] : [],
                is_array($dataForm['feedCategories'] ?? null) ? $dataForm['feedCategories'] : []
            )));

            // Get list notification by category
            foreach ($notifCategories as $category) {
                $listNotifData = array_merge(
                    $listNotifData,
                    $this->getSubscribedData('categories', $category)
                );
            }

            // Get list notification by creator
            $dataSubscriberByCreator = $this->getSubscribedData(
                'users',
                $dataForm['p_u_username'] ?? ''
            );

            if (count($dataSubscriberByCreator) > 0) {
                $listNotifData = array_merge($listNotifData, $dataSubscriberByCreator);
            }

            // Get list notification by hashtags. Hashtag subscriptions use the
            // same layout as categories: pgm_value2 = hashtag, pgm_value3 = subscriber.
            $hashtags = is_array($dataForm['hashtags'] ?? null) ? $dataForm['hashtags'] : [];
            if (!empty($hashtags)) {
                $dataSubscriberByHashtags = $this->getSubscribedData('tags', $hashtags);
                if (count($dataSubscriberByHashtags) > 0) {
                    $listNotifData = array_merge($listNotifData, $dataSubscriberByHashtags);
                }
            }

            // Email preview: first image + first ~200 chars of body, rendered
            // above the "View Post" button (mirrors the posts-widget card).
            $previewText = $this->extractHtmlPreview($dataForm['forms'] ?? []);
            $previewHtml = '';
            if (!empty($this->headerImage)) {
                $previewHtml .= '<img src="' . e($this->headerImage) . '" alt="" style="max-width:100%;height:auto;border-radius:8px;display:block;margin:0 auto 12px;">';
            }
            if ($previewText !== '') {
                $previewHtml .= '<p style="color:#666;line-height:1.6;">' . nl2br(e($previewText)) . '</p>';
            }

            $url = rtrim((string) (config('app.fe_url') ?: config('app.url')), '/');

            // Mark notification-driven visits so the FP activity log can
            // tell email clicks apart from direct page access.
            $postLink = $url . '/pages/' . ($notifCategories[0] ?? 'uncategorized') . '/' . ($dataForm['url'] ?? '');
            $postLink .= (Str::contains($postLink, '?') ? '&' : '?') . 'src=email';

            // Collapse every matched subscriber into one recipient list so a
            // user subscribed to multiple categories/author/hashtag is only
            // queued once.
            $recipients = [];
            foreach ($listNotifData as $valueNotif) {
                $status = (string) ($valueNotif['status'] ?? '');
                if ($status === '0') {
                    continue; // subscription disabled
                }

                $subscriber = trim((string) ($valueNotif['subscriber'] ?? ''));
                if ($subscriber === '') {
                    continue;
                }

                if ($subscriber === '_ALL') {
                    $subscribers = app(UsersController::class)->userActiveOnly()->getOriginalContent()['data'] ?? [];
                } else {
                    $subscribers = User::query()
                        ->with(['det' => function ($query) {
                            $query->where('pud_is_active', 1);
                        }])
                        ->whereHas('det', function ($query) {
                            $query->where('pud_is_active', 1);
                        })
                        ->where(function ($query) use ($subscriber) {
                            $query->where('username', $subscriber)
                                ->orWhere('email', $subscriber);
                        })
                        ->orderBy('email')
                        ->get()
                        ->map(function ($item) {
                            return [
                                'username' => $item->username,
                                'email' => $item->email,
                                'pud_first_name' => $item->det ? $item->det->pud_first_name : null,
                                'pud_last_name' => $item->det ? $item->det->pud_last_name : null,
                            ];
                        })
                        ->values()
                        ->toArray();

                    if (empty($subscribers) && Str::contains($subscriber, '@')) {
                        $subscribers = [[
                            'username' => $subscriber,
                            'email' => $subscriber,
                        ]];
                    }
                }

                foreach ($subscribers as $subscriberUser) {
                    $identity = trim((string) ($subscriberUser['username'] ?? ''));
                    if ($identity === '') {
                        $identity = trim((string) ($subscriberUser['email'] ?? ''));
                    }
                    if ($identity === '') {
                        continue;
                    }

                    $recipientKey = strtolower($identity);
                    if (!isset($recipients[$recipientKey])) {
                        $recipients[$recipientKey] = $subscriberUser;
                    }
                }
            }

            // Stable identity for this publish event; retries use the same key
            // so a recipient/channel is never sent twice.
            $publishEventId = $id . ':' . $publishAt;

            foreach ($recipients as $valueUser) {
                // Signed identity so the visit log can attribute an email
                // click to its recipient instead of "Guest".
                $recipientLink = $postLink;
                $identity = trim((string) ($valueUser['username'] ?? ''));
                if ($identity === '') {
                    $identity = trim((string) ($valueUser['email'] ?? ''));
                }
                if ($identity !== '') {
                    $recipientLink .= '&for=' . rawurlencode($identity)
                        . '&sig=' . rawurlencode(hash_hmac('sha256', strtolower($identity), (string) config('app.key')));
                }

                notifSentQueue::dispatch(
                    $dataForm['p_u_username'],
                    $valueUser['username'],
                    'New Post Published : ' . ($dataForm['title'] ?? 'Untitled'),
                    'A new post has been published on our Intranet.',
                    date('Y-m-d H:i:s'),
                    null,
                    'post',
                    'email',
                    $recipientLink,
                    '',
                    '',
                    $request->graph ?? null,
                    $previewHtml,
                    $publishEventId
                )->onQueue('notifications');
            }
        }

        return $this->handleResponse($data, 'Post published successfully');
    }

    public function extractHtmlPreview($forms)
    {
        $this->headerImage = null;
        $text = '';

        if (is_array($forms)) {
            foreach ($forms as $form) {
                $this->scanPreviewForEmail($form, $this->headerImage, $text);
            }
        }

        $trimmed = trim($text);
        return mb_substr($trimmed, 0, 200) . (mb_strlen($trimmed) > 200 ? '...' : '');
    }

    /**
     * Recursively find the first image + first text of a post/page for the email
     * preview. Handles posts (html block) and page-builder blocks (text/html/
     * image/gallery/columns/container/carousel), incl. `html` blocks whose
     * content is a JSON string.
     */
    protected function scanPreviewForEmail($node, &$img, &$text)
    {
        if (!is_array($node)) {
            return;
        }

        $content = $node['content'] ?? null;
        if (is_string($content)) {
            $decoded = json_decode($content, true);
            if (is_array($decoded) && json_last_error() === JSON_ERROR_NONE) {
                $content = $decoded;
            }
        }

        // ---- first image ----
        if ($img === null) {
            if (is_string($content) && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $content, $m)) {
                $img = $m[1];
            } elseif (is_array($content)) {
                foreach (['src', 'image', 'backgroundImage'] as $k) {
                    if (!empty($content[$k]) && is_string($content[$k])) {
                        $img = $content[$k];
                        break;
                    }
                }
                if ($img === null && !empty($content['images']) && is_array($content['images'])) {
                    foreach ($content['images'] as $im) {
                        $u = is_array($im) ? ($im['src'] ?? ($im['url'] ?? null)) : (is_string($im) ? $im : null);
                        if ($u) {
                            $img = $u;
                            break;
                        }
                    }
                }
                if ($img === null && !empty($content['body']) && is_string($content['body'])
                    && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $content['body'], $m)) {
                    $img = $m[1];
                }
            }
        }

        // ---- first text ----
        if ($text === '' && $content !== null) {
            if (is_string($content)) {
                $t = $this->htmlToPreviewText($content);
                if ($t !== '') {
                    $text = $t;
                }
            } elseif (is_array($content)) {
                foreach (['body', 'html'] as $k) {
                    if (!empty($content[$k]) && is_string($content[$k])) {
                        $t = $this->htmlToPreviewText($content[$k]);
                        if ($t !== '') {
                            $text = $t;
                            break;
                        }
                    }
                }
            }
        }

        // ---- recurse ----
        $children = [];
        if (is_array($content)) {
            if ($this->isSequentialArray($content)) {
                $children[] = $content;
            }
            foreach (['children', 'columns', 'slides', 'items', 'tabs'] as $k) {
                if (isset($content[$k])) {
                    $children[] = $content[$k];
                }
            }
        }
        foreach (['children', 'columns', 'slides', 'items', 'tabs'] as $k) {
            if (isset($node[$k])) {
                $children[] = $node[$k];
            }
        }

        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            if ($this->isSequentialArray($child)) {
                foreach ($child as $c) {
                    $this->scanPreviewForEmail($c, $img, $text);
                }
            } else {
                $this->scanPreviewForEmail($child, $img, $text);
            }
        }
    }

    protected function isSequentialArray(array $a): bool
    {
        return count($a) > 0 && array_keys($a) === range(0, count($a) - 1);
    }

    /**
     * Convert an HTML fragment into clean preview text. Embedded attachments
     * (PDF/file cards and their type chips) are dropped so only the body copy
     * is shown, block boundaries become line breaks, and entities such as
     * `&nbsp;` are decoded so the preview keeps its spacing.
     */
    protected function htmlToPreviewText(string $html): string
    {
        $html = $this->stripEmbeddedAttachments($html);

        $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $html = preg_replace('/<\/(?:p|div|li|ul|ol|tr|td|th|h[1-6]|blockquote|section|article|figure)\s*>/i', "\n", $html);
        $html = preg_replace('/<(?:p|div|li|ul|ol|tr|h[1-6]|blockquote|section|article|figure)\b[^>]*>/i', "\n", $html);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text);
        $text = preg_replace('/ *\n */u', "\n", $text);
        $text = preg_replace('/\n{3,}/u', "\n\n", $text);

        return trim($text);
    }

    /**
     * Remove attachment markup from an HTML fragment. Attachments are embedded
     * as `[data-embed]` cards (PDF/file), sometimes preceded by a coloured
     * file-type chip such as "PDF"; neither belongs in a text preview.
     */
    protected function stripEmbeddedAttachments(string $html): string
    {
        if (trim($html) === '' || !class_exists(\DOMDocument::class)) {
            return $html;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $doc = new \DOMDocument('1.0', 'UTF-8');
            $loaded = $doc->loadHTML(
                '<?xml encoding="utf-8"?><div id="__preview_root">' . $html . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );

            if (!$loaded) {
                return $html;
            }

            $xpath = new \DOMXPath($doc);
            $remove = [];

            foreach ($xpath->query('//*[@data-embed or @data-pdf-url or @data-pdf-name or @data-pdf-action or @download]') as $node) {
                $remove[] = $node;
            }

            $chips = ['PDF', 'DOC', 'DOCX', 'XLS', 'XLSX', 'PPT', 'PPTX', 'CSV', 'TXT', 'ZIP'];
            foreach ($xpath->query('//span[@style]') as $span) {
                $label = strtoupper(trim((string) $span->textContent));
                $style = strtolower((string) $span->getAttribute('style'));
                if (in_array($label, $chips, true) && str_contains($style, 'background')) {
                    $remove[] = $span;
                }
            }

            foreach ($remove as $node) {
                if ($node->parentNode) {
                    $node->parentNode->removeChild($node);
                }
            }

            $root = null;
            foreach ($doc->getElementsByTagName('div') as $div) {
                if ($div->getAttribute('id') === '__preview_root') {
                    $root = $div;
                    break;
                }
            }

            $clean = '';
            if ($root) {
                foreach ($root->childNodes as $child) {
                    $clean .= $doc->saveHTML($child);
                }
            }

            return $clean !== '' ? $clean : $html;
        } catch (\Throwable $e) {
            return $html;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function getSubscribedData($type, $value, $subscriber = '')
    {
        // get list notification by category
        return $this->getDataGencode(
            'FP_SUBSCRIBE_POSTS',
            $subscriber ?
            [
                'pgm_value' => $type,
                'pgm_value2' => $value,
                'pgm_value3' => $subscriber,
                'pgm_desc2' => '1'
            ]
            : [
                'pgm_value' => $type,
                'pgm_value2' => $value,
            ],
            [
                'type' => 'pgm_value|string',
                'value' => 'pgm_value2|string',
                'subscriber' => 'pgm_value3|string',
                'status' => 'pgm_desc2|string',
            ]
        );
    }

    public function copyPost($id)
    {
        $post = PortalGencode::where('pgm_code', 'FP_POSTS')
            ->where('pgm_value', $id)
            ->first();

        if (!$post) {
            return $this->handleError('Post not found', 404);
        }

        $newPost = $post->replicate();
        $newPost->pgm_value = null; // Reset the value to create a new post
        $newPost->save();

        return $this->handleResponse($newPost, 'Post copied successfully');
    }

    /**
     * Grouped category mappings: one entry per mapping key, with the categories
     * and the target users/roles it applies to.
     *
     * Stored in PortalGencode as FP_CATEGORY_MAPPING rows:
     *   pgm_value  = mapping key (slug)
     *   pgm_desc   = label
     *   pgm_value2 = category name
     *   pgm_value3 = user email OR "role:<id>"
     */
    public function getCategoryMappings()
    {
        $rows = PortalGencode::where('pgm_code', 'FP_CATEGORY_MAPPING')
            ->orderBy('pgm_value')
            ->get(['id', 'pgm_value', 'pgm_desc', 'pgm_value2', 'pgm_value3']);

        $grouped = [];

        foreach ($rows as $row) {
            $key = trim((string) $row->pgm_value);

            if ($key === '') {
                continue;
            }

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'key' => $key,
                    'label' => $row->pgm_desc ?: $key,
                    'categories' => [],
                    'users' => [],
                    'roles' => [],
                ];
            }

            $category = trim((string) $row->pgm_value2);
            if ($category !== '') {
                $grouped[$key]['categories'][] = $category;
            }

            $target = trim((string) $row->pgm_value3);
            if ($target !== '') {
                if (str_starts_with($target, 'role:')) {
                    $grouped[$key]['roles'][] = substr($target, 5);
                } else {
                    $grouped[$key]['users'][] = $target;
                }
            }
        }

        foreach ($grouped as &$item) {
            $item['categories'] = array_values(array_unique($item['categories']));
            $item['users'] = array_values(array_unique($item['users']));
            $item['roles'] = array_values(array_unique($item['roles']));
            $item['users_count'] = count($item['users']);
            $item['roles_count'] = count($item['roles']);
            $item['categories_count'] = count($item['categories']);
        }
        unset($item);

        return $this->handleResponse(array_values($grouped), 'Data Found !');
    }

    /**
     * Create or replace one category mapping (same key = replace).
     */
    public function saveCategoryMapping(Request $request)
    {
        $validated = $request->validate([
            'key' => 'nullable|string|max:150',
            'label' => 'nullable|string|max:200',
            'categories' => 'array',
            'categories.*' => 'string',
            'users' => 'array',
            'users.*' => 'string',
            'roles' => 'array',
        ]);

        $label = trim((string) ($validated['label'] ?? ''));
        $key = trim((string) ($validated['key'] ?? ''));
        $key = $key !== '' ? Str::slug($key) : Str::slug($label);

        if ($key === '') {
            return $this->handleError('Mapping key/label is required.', [], 422);
        }

        $categories = array_values(array_unique(array_filter(array_map('trim', $validated['categories'] ?? []))));

        $targets = array_values(array_unique(array_filter(array_map('trim', $validated['users'] ?? []))));
        foreach (array_values(array_unique($validated['roles'] ?? [])) as $roleId) {
            $roleId = trim((string) $roleId);
            if ($roleId !== '') {
                $targets[] = 'role:' . $roleId;
            }
        }
        $targets = array_values(array_unique($targets));

        if (empty($categories) || empty($targets)) {
            return $this->handleError('Select at least one category and one user or role.', [], 422);
        }

        // Replace the whole mapping (edit-safe: removed combinations disappear).
        PortalGencode::where('pgm_code', 'FP_CATEGORY_MAPPING')
            ->where('pgm_value', $key)
            ->forceDelete();

        $created = 0;

        foreach ($targets as $target) {
            foreach ($categories as $category) {
                PortalGencode::create([
                    'pgm_code' => 'FP_CATEGORY_MAPPING',
                    'pgm_value' => $key,
                    'pgm_desc' => $label !== '' ? $label : $key,
                    'pgm_value2' => $category,
                    'pgm_value3' => $target,
                    'pgm_created_by' => $request->header('username'),
                ]);

                $created++;
            }
        }

        return $this->handleResponse([
            'key' => $key,
            'label' => $label !== '' ? $label : $key,
            'rows' => $created,
        ], 'Mapping saved successfully');
    }

    public function deleteCategoryMapping($key)
    {
        $deleted = PortalGencode::where('pgm_code', 'FP_CATEGORY_MAPPING')
            ->where('pgm_value', $key)
            ->forceDelete();

        return $this->handleResponse(['deleted' => $deleted], 'Mapping deleted');
    }

    /**
     * Categories the current user is allowed to see (used by the front page to
     * hide restricted category chips/links).
     */
    public function visibleCategories(Request $request)
    {
        $categories = PortalGencode::where('pgm_code', 'FP_POST_TAGS')
            ->pluck('pgm_value')
            ->filter()
            ->values()
            ->all();

        return $this->handleResponse(
            \App\Support\CategoryAccess::visibleCategories($request->header('username'), $categories),
            'Data Found !'
        );
    }

    public function getNavAssignedDMS()
    {
        $data = $this->getDataGencode('FP_NAV', ['pgm_desc3' => '1'], [
            'idx' => 'id',
            'value' => 'id',
            'label' => 'pgm_value',
            'icon' => 'pgm_value2',
            'type' => 'pgm_desc',
            'linkto' => 'pgm_value3',
            'page' => 'pgm_value3',
            'url' => 'pgm_value3',
            'children' => 'children',
            'parent' => 'pgm_parent',
            'tags' => 'pgm_desc2',
            'dmsShared' => 'pgm_desc3|bool',
        ], [
            'pgm_order' => 'asc',
            'id' => 'asc'
        ], false, true, true, withParents: true);

        // return $data;
        $hasil = [];
        foreach ($data as $key => $value) {
            $pageId = $this->normalizeIntId($value['page'] ?? null);

            $getCMSForms = $pageId
                ? FormMaster::where('cfmt_id', $pageId)->where('cfm_type', 'files')->get()->toArray()
                : [];

            $dataCMS = [];
            foreach ($getCMSForms as $keyData => $valueData) {
                $dataCMS[] = array_merge(
                    $valueData,
                    [
                        'cfm_content' => json_decode($valueData['cfm_content'], true),
                    ]
                );
            }

            $dataTemp = [
                'id' => $value['idx'],
                'label' => $value['label'],
                'icon' => $value['icon'],
                'idPage' => $value['page'],
                'forms' => $dataCMS,
                'parent' => !empty($value['parent'])
                    ? $this->getDataGencode(
                        'FP_NAV',
                        [
                            // 'pgm_desc3' => '1',
                            'id' => (int)$value['parent']
                        ],
                        [
                            'value' => 'id',
                            'label' => 'pgm_value',
                            'icon' => 'pgm_value2',
                        ],
                        firstSelect: true
                    )
                    : null
            ];

            if (isset($value['children'])) {
                $dataTemp = array_merge($dataTemp, [
                    'children' => $value['children']
                ]);
            }

            $hasil[] = $dataTemp;
        }

        if (empty($data)) {
            return $this->handleError('No navigation menu found', 404);
        } else {
            return $this->handleResponse($hasil, 'Navigation menu retrieved successfully');
        }
    }

    public function saveDMStoFrontPage(Request $request)
    {
        $data = $request->validate([
            'idPage' => 'required|array',
            'idPage.*' => 'required|string',
            'sharedData' => 'nullable|array',
            'options' => 'required|array',
            'options.createPage' => 'required|boolean',
            'userId' => 'required|string',
            'editedShared' => 'array',
        ]);

        // return $data;

        // Check Navigation Menu and get the forms
        $listSelectedNav = [];
        foreach ($data['idPage'] as $idPage) {
            $getNav = $this->getNavMenu([], true, $idPage)->getOriginalContent();
            if ($getNav['status']) {
                $getEditedShared = array_filter($data['editedShared'], function ($item) use ($idPage) {
                    return $item['formId'] == $idPage;
                });

                $getNavDetail = $this->getDataGencode('FP_NAV', ['id' => $idPage], [
                    'code' => 'pgm_code',
                    'name' => 'pgm_value',
                    'icon' => 'pgm_value2',
                    'idForm' => 'pgm_value3',
                    'type' => 'pgm_desc',
                    'parent' => 'pgm_parent',
                ], [], true) ?? null;


                $getNavDetailID = $this->normalizeIntId($getNavDetail['idForm'] ?? null);
                // return $data['options']['createPage'];

                // Combine existing files with new sharedData
                if (!empty($getEditedShared)) {
                    $editedSharedItem = array_values($getEditedShared)[0];
                    $mergedFiles = array_merge($editedSharedItem['files'] ?? [], $data['sharedData']);
                    $editedSharedItem['files'] = $mergedFiles;
                    // $listSelectedNav[] = $editedSharedItem;
                }

                $formMaster = $getNavDetailID
                    ? FormMaster::where('cfmt_id', $getNavDetailID)
                        ->where('cfm_type', 'files')
                        ->first()
                    : null;

                if ($formMaster) {
                    $formMaster->update([
                        'cfm_content' => json_encode([
                            'files' => $editedSharedItem['files'] ?? [],
                            'orderBy' => 'created_at',
                            'order' => 'desc',
                            'layout' => 'grid',
                            'maxShow' => 5,
                            'username' => 'deny-rachmat@sumitronics.co.jp',
                            'mode' => 'all',
                        ]),
                    ]);

                    $idForm = FormMasterTitle::where('id', $formMaster->cfmt_id)->first()->id ?? null;
                } else {
                    $storeHeaderForm = FormMasterTitle::create([
                        'cfmt_title' => 'DMS Shared - ' . ($getNavDetail['name'] ?? 'No Name'),
                        'cfmt_quiz_flag' => 2,
                        'p_u_username' => $request->header('username'),
                    ]);

                    $storeRow = FormMaster::create([
                        'cfmt_id' => $storeHeaderForm->id,
                        'cfm_type' => 'row',
                        'cfm_seq_name' => '1',
                        'cfm_parent_id' => 0,
                        'p_u_username' => $request->header('username'),
                    ]);

                    $formsCreate = FormMaster::create([
                        'cfmt_id' => $storeHeaderForm->id,
                        'cfm_type' => 'files',
                        'cfm_content' => json_encode([
                            'files' => $data['sharedData'] ?? [],
                            'orderBy' => 'created_at',
                            'order' => 'desc',
                            'layout' => 'grid',
                            'maxShow' => 5,
                            'username' => '',
                            'mode' => 'all',
                        ]),
                        'cfm_parent_id' => $storeRow->id,
                        'cfm_seq_name' => '1',
                        'p_u_username' => $request->header('username'),
                    ]);

                    $idForm = $storeHeaderForm->id;
                }

                PortalGencode::updateOrCreate(
                    [
                        'pgm_code' => 'FP_NAV',
                        'pgm_value' => $getNavDetail['name'],
                        // 'pgm_value3' => (string)$idForm,
                    ],
                    [
                        'pgm_code' => 'FP_NAV',
                        'pgm_value' => $getNavDetail['name'],
                        'pgm_value2' => $getNavDetail['icon'] ?? null,
                        'pgm_value3' => (string) $idForm,
                        'pgm_desc' => 'page',
                        'pgm_parent' => !empty(trim($getNavDetail['parent'])) ? trim($getNavDetail['parent']) : null,
                        'pgm_desc3' => '1', // Mark as DMS Shared
                    ]
                );

                // If Create new navigation based on files
                if ($data['options']['createPage']) {
                    foreach ($data['sharedData'] as $keyFiles => $valueFiles) {
                        if ($valueFiles['type'] == 'file') {
                            $getSharedFiles = DMSShareDet::where('ddm_id', $valueFiles['id'])->first();

                            if (!empty($getSharedFiles)) {
                                $storeHeaderForm = FormMasterTitle::create([
                                    'cfmt_title' => 'DMS Shared - ' . ($valueFiles['editValue'] ?? $valueFiles['ddm_doc_name']),
                                    'cfmt_quiz_flag' => 2,
                                    'p_u_username' => $request->header('username'),
                                ]);

                                $storeRow = FormMaster::create([
                                    'cfmt_id' => $storeHeaderForm->id,
                                    'cfm_type' => 'row',
                                    'cfm_seq_name' => '1',
                                    'cfm_parent_id' => 0,
                                    'p_u_username' => $request->header('username'),
                                ]);

                                $formsCreate = FormMaster::create([
                                    'cfmt_id' => $storeHeaderForm->id,
                                    'cfm_type' => 'html',
                                    'cfm_content' => '<p><iframe width="100%" style="border: none;height: 80vh;" src="https://mozilla.github.io/pdf.js/web/viewer.html?file=https%3A%2F%2Fapi.sumitronics-indonesia.com%2Fapi%2Fdms%2FdocumentsRoots%2FgetSharedFilesFolder%2F' . $getSharedFiles->ddfus_token . '%2F' . $getSharedFiles->id . '"></iframe></p>',
                                    'cfm_parent_id' => $storeRow->id,
                                    'cfm_seq_name' => '1',
                                    'p_u_username' => $request->header('username'),
                                ]);

                                PortalGencode::updateOrCreate(
                                    [
                                        'pgm_code' => 'FP_NAV',
                                        'pgm_value' => $valueFiles['editValue'] ?? $valueFiles['ddm_doc_name'],
                                        'pgm_value3' => (string) $storeRow->id,
                                    ],
                                    [
                                        'pgm_code' => 'FP_NAV',
                                        'pgm_value' => $valueFiles['editValue'] ?? $valueFiles['ddm_doc_name'],
                                        'pgm_value2' => 'file_open',
                                        'pgm_value3' => (string) $storeHeaderForm->id,
                                        'pgm_desc' => 'page',
                                        'pgm_parent' => !empty(trim($idPage)) ? trim(trim($idPage)) : null,
                                        'pgm_desc3' => '0', // Mark as DMS Shared
                                    ]
                                );
                            }
                        }
                    }
                }

                $listSelectedNav[] = $getNavDetailID;
            }
        }

        // return $listSelectedNav;
        // Process the data as needed, e.g., save to database
        // For demonstration, we'll just return the received data

        return $this->handleResponse($listSelectedNav, 'DMS items saved to front page successfully');
    }

    public function subscribePosts(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'type' => 'required|string|in:users,categories,tags,_all',
            'id' => 'required|string',
            'user_id' => 'required|string',
        ]);

        PortalGencode::updateOrCreate(
            [
                'pgm_code' => 'FP_SUBSCRIBE_POSTS',
                'pgm_value' => $validated['type'],
                'pgm_value2' => $validated['id'],
                'pgm_value3' => $validated['user_id'],
            ],
            [
                'pgm_code' => 'FP_SUBSCRIBE_POSTS',
                'pgm_value' => $validated['type'],
                'pgm_value2' => $validated['id'],
                'pgm_value3' => $validated['user_id'],
                'pgm_desc' => 'Subscription to post',
            ]
        );

        return response()->json(['message' => 'Subscribed to post successfully'], 200);
    }

    public function updateBulkSubscribePosts(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|array',
            'status' => 'required|in:0,1,2',
            'type' => 'required|string|in:users,categories,tags,_all',
        ]);

        foreach ($validated['email'] as $subscription) {
            $valueDatas = $validated['type'] === 'users'
                ? $request->valAuthor
                : ($validated['type'] === 'categories'
                    ? $request->valCategories
                    : $request->valHashtags);

            PortalGencode::where('pgm_code', 'FP_SUBSCRIBE_POSTS')
                ->where('pgm_value', $validated['type'])
                ->where('pgm_value3', $subscription)
                ->delete();

            foreach ($valueDatas as $key => $valueData) {
                PortalGencode::updateOrCreate(
                    [
                        'pgm_code' => 'FP_SUBSCRIBE_POSTS',
                        'pgm_value' => $validated['type'],
                        'pgm_value2' => $valueData,
                        'pgm_value3' => $subscription,
                    ],
                    [
                        'pgm_code' => 'FP_SUBSCRIBE_POSTS',
                        'pgm_value' => $validated['type'],
                        'pgm_value2' => $valueData,
                        'pgm_value3' => $subscription,
                        'pgm_desc' => 'Subscription to post',
                        'pgm_desc2' => $validated['status']
                    ]
                );
            }
        }

        return response()->json(['message' => 'Bulk subscriptions updated successfully'], 200);
    }

    public function subscribe(Request $request)
    {
        $user = User::where('username', $request->header('username'))->first();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'User not authenticated.'], 401);
        }

        // Validasi data dari frontend
        $request->validate([
            'endpoint' => 'required',
            'keys.auth' => 'required',
            'keys.p256dh' => 'required',
        ]);

        // Simpan data subscription ke tabel push_subscriptions
        $user->updatePushSubscription(
            $request->endpoint,
            $request->keys['p256dh'],
            $request->keys['auth']
        );

        return response()->json(['success' => true, 'message' => 'Subscribed to push notifications successfully.'], 200);
    }

    public function unsubscribe(Request $request)
    {
        $user = User::where('username', $request->header('username'))->first();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'User not authenticated.'], 401);
        }

        // Validasi data dari frontend
        $request->validate([
            'endpoint' => 'required',
        ]);

        // Hapus data subscription dari tabel push_subscriptions
        $user->deletePushSubscription($request->endpoint);

        return response()->json(['success' => true, 'message' => 'Unsubscribed from push notifications successfully.'], 200);
    }

    /**
     * Get the per-domain frontpage header configuration.
     * Stored under FP_HEADER_CONF / "HEADER_CONFIG" to keep it out of the
     * regular FP_GENERAL_CONF settings list.
     */
    public function getHeaderConf()
    {
        $row = PortalGencode::where('pgm_code', 'FP_HEADER_CONF')
            ->where('pgm_value', 'HEADER_CONFIG')
            ->first();

        $config = null;
        if ($row && !empty($row->pgm_value2)) {
            $decoded = json_decode($row->pgm_value2, true);
            $config = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }

        return $this->handleResponse($config, 'Header configuration retrieved successfully');
    }

    /**
     * Save the per-domain frontpage header configuration.
     */
    public function saveHeaderConf(Request $request)
    {
        $config = $request->input('config', []);

        if (!is_array($config)) {
            return $this->handleError('Invalid header configuration', 400);
        }

        $row = PortalGencode::updateOrCreate(
            [
                'pgm_code' => 'FP_HEADER_CONF',
                'pgm_value' => 'HEADER_CONFIG',
            ],
            [
                'pgm_value2' => json_encode($config),
                'pgm_desc' => 'Frontpage Header Configuration',
            ]
        );

        return $this->handleResponse(
            json_decode($row->pgm_value2, true),
            'Header configuration saved successfully'
        );
    }

    /**
     * Default layout used by every front-page post unless the post opts out
     * (setupTraining.useGlobalSetup = false) and provides its own.
     */
    private function postConfDefaults(): array
    {
        return [
            'containerWidth' => 'contained',
            'pagePadding' => 'comfortable',
            'showHeader' => true,
            'mobileFriendly' => false,
            'header' => ['mode' => 'inherit', 'config' => null],
        ];
    }

    /**
     * Get the global post setup (stored under FP_POST_CONF / "POST_CONFIG").
     */
    public function getPostConf()
    {
        $row = PortalGencode::where('pgm_code', 'FP_POST_CONF')
            ->where('pgm_value', 'POST_CONFIG')
            ->first();

        $config = $this->postConfDefaults();

        if ($row && !empty($row->pgm_value2)) {
            $decoded = json_decode($row->pgm_value2, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $config = array_merge($config, $decoded);
                if (isset($decoded['header']) && is_array($decoded['header'])) {
                    $config['header'] = array_merge(
                        $this->postConfDefaults()['header'],
                        $decoded['header']
                    );
                }
            }
        }

        return $this->handleResponse($config, 'Post configuration retrieved successfully');
    }

    /**
     * Save the global post setup. Per-post settings still override this when
     * the post disables "Use global post setup".
     */
    public function savePostConf(Request $request)
    {
        $config = $request->input('config', []);

        if (!is_array($config)) {
            return $this->handleError('Invalid post configuration', [], 400);
        }

        $config = array_merge($this->postConfDefaults(), $config);
        if (isset($config['header']) && is_array($config['header'])) {
            $config['header'] = array_merge(
                $this->postConfDefaults()['header'],
                $config['header']
            );
        }

        PortalGencode::updateOrCreate(
            [
                'pgm_code' => 'FP_POST_CONF',
                'pgm_value' => 'POST_CONFIG',
            ],
            [
                'pgm_code' => 'FP_POST_CONF',
                'pgm_value' => 'POST_CONFIG',
                'pgm_value2' => json_encode($config),
                'pgm_desc' => 'Global Post Configuration',
            ]
        );

        return $this->handleResponse($config, 'Post configuration saved successfully');
    }
}
