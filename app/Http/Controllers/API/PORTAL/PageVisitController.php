<?php

namespace App\Http\Controllers\API\PORTAL;

use App\Exports\PORTAL\PageVisitExport;
use App\Http\Controllers\API\PORTAL\BaseController as BaseController;
use App\Models\CMS\FormMasterTitle;
use App\Models\PORTAL\PortalPageVisit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

class PageVisitController extends BaseController
{
    private const SOURCES = ['email', 'teams', 'notification', 'link'];

    /**
     * Record a page/post visit. Called from the public page endpoint
     * (FormController::viewBySlug) so both email-link clicks and direct
     * visits are captured, including anonymous visitors.
     */
    public function record(Request $request, int $formId, ?string $slug = null, ?string $title = null): void
    {
        try {
            $ip = $this->clientIp($request);
            $username = $this->resolveUsername($request);
            $source = $this->resolveSource($request);

            // The page endpoint is hit a few times per open (mount + watcher).
            // Collapse repeats from the same visitor within a short window.
            $dedupeKey = 'ppv:' . $formId . ':' . md5(($username ?? 'guest') . '|' . $ip . '|' . $source);
            if (!Cache::add($dedupeKey, 1, 60)) {
                return;
            }

            if ($title === null) {
                $title = FormMasterTitle::where('id', $formId)->value('cfmt_title');
            }

            PortalPageVisit::create([
                'cfmt_id' => $formId,
                'ppv_slug' => $slug !== null ? mb_substr($slug, 0, 255) : null,
                'ppv_title' => $title !== null ? mb_substr($title, 0, 255) : null,
                'ppv_username' => $username,
                'ppv_source' => $source,
                'ppv_ip' => $ip,
                'ppv_user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'ppv_referer' => $request->headers->get('referer')
                    ? mb_substr((string) $request->headers->get('referer'), 0, 512)
                    : null,
                'ppv_visited_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Analytics must never break page rendering.
            logger()->warning('Page visit logging failed: ' . $e->getMessage());
        }
    }

    /**
     * Paginated visit list + summary for the Front Page Configuration menu.
     */
    public function index(Request $request)
    {
        if (!Schema::connection('sqlsrv')->hasTable('portal_page_visit_mstr')) {
            return $this->handleResponse([
                'rows' => [],
                'total' => 0,
                'summary' => [
                    'total' => 0,
                    'email' => 0,
                    'direct' => 0,
                    'unique_users' => 0,
                    'guests' => 0,
                ],
                'not_migrated' => true,
            ], 'Page visits table is not migrated yet');
        }

        $rowsPerPage = (int) $request->input('rowsPerPage', 25);
        if ($rowsPerPage <= 0) {
            $rowsPerPage = 25;
        }
        $rowsPerPage = min($rowsPerPage, 200);
        $page = max((int) $request->input('page', 1), 1);

        $build = function () use ($request) {
            $query = PortalPageVisit::query();

            $search = trim((string) $request->input('search', ''));
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $like = '%' . $search . '%';
                    $q->where('ppv_username', 'like', $like)
                        ->orWhere('ppv_ip', 'like', $like)
                        ->orWhere('ppv_slug', 'like', $like)
                        ->orWhere('ppv_title', 'like', $like);
                });
            }

            $source = strtolower(trim((string) $request->input('source', '')));
            if ($source !== '' && in_array($source, self::SOURCES, true)) {
                $query->where('ppv_source', $source);
            }

            if ($from = $this->parseDate($request->input('dateFrom'))) {
                $query->where('ppv_visited_at', '>=', $from->startOfDay());
            }
            if ($to = $this->parseDate($request->input('dateTo'))) {
                $query->where('ppv_visited_at', '<=', $to->endOfDay());
            }

            return $query;
        };

        $total = $build()->count();

        $rows = $build()
            ->orderByDesc('ppv_visited_at')
            ->orderByDesc('id')
            ->forPage($page, $rowsPerPage)
            ->get()
            ->map(function (PortalPageVisit $visit) {
                return [
                    'id' => $visit->id,
                    'cfmt_id' => $visit->cfmt_id,
                    'slug' => $visit->ppv_slug,
                    'title' => $visit->ppv_title,
                    'username' => $visit->ppv_username,
                    'source' => $visit->ppv_source,
                    'ip' => $visit->ppv_ip,
                    'user_agent' => $visit->ppv_user_agent,
                    'referer' => $visit->ppv_referer,
                    'visited_at' => optional($visit->ppv_visited_at)->format('Y-m-d H:i:s'),
                ];
            })
            ->values();

        $emailCount = $build()->where('ppv_source', 'email')->count();
        $directCount = $build()->where('ppv_source', 'direct')->count();
        $uniqueUsers = $build()->whereNotNull('ppv_username')->distinct()->count('ppv_username');
        $guests = $build()->whereNull('ppv_username')->count();

        return $this->handleResponse([
            'rows' => $rows,
            'total' => $total,
            'summary' => [
                'total' => $total,
                'email' => $emailCount,
                'direct' => $directCount,
                'unique_users' => $uniqueUsers,
                'guests' => $guests,
            ],
        ], 'Page visits retrieved');
    }

    /**
     * Customisable Excel export. The caller chooses the columns and can group
     * the result (e.g. group by user + page and count the visits coming from
     * source "email"). Current list filters are honoured.
     */
    public function export(Request $request)
    {
        if (!Schema::connection('sqlsrv')->hasTable('portal_page_visit_mstr')) {
            return $this->handleError('Page visits table is not migrated yet');
        }

        $definitions = $this->exportDefinitions();
        $expressions = $this->exportExpressions();

        $requested = array_values(array_filter(
            (array) $request->input('columns', []),
            function ($column) use ($definitions) {
                return isset($definitions[$column]);
            }
        ));

        if (empty($requested)) {
            $requested = ['visited_at', 'username', 'page', 'source', 'ip'];
        }

        $groupBy = array_values(array_unique(array_filter(
            (array) $request->input('groupBy', []),
            function ($column) use ($definitions) {
                return isset($definitions[$column]) && $definitions[$column]['groupable'];
            }
        )));

        $query = $this->buildVisitQuery($request);
        $rows = [];

        if (!empty($groupBy)) {
            $selects = [];
            foreach ($groupBy as $key) {
                $selects[] = $expressions[$key] . ' as ' . $key;
            }
            $selects[] = 'COUNT(*) as visits';
            $selects[] = 'MIN(ppv_visited_at) as first_visit';
            $selects[] = 'MAX(ppv_visited_at) as last_visit';

            $records = $query
                ->selectRaw(implode(', ', $selects))
                ->groupBy(array_map(function ($key) use ($expressions) {
                    return DB::raw($expressions[$key]);
                }, $groupBy))
                ->orderByDesc('visits')
                ->limit(100000)
                ->get();

            // Grouping keys are always shown so every row stays identifiable;
            // only the aggregated metrics are appended from the selection.
            $columns = $groupBy;
            foreach ($requested as $key) {
                if ($definitions[$key]['metric'] && !in_array($key, $columns, true)) {
                    $columns[] = $key;
                }
            }

            if (!array_intersect($columns, ['visits', 'first_visit', 'last_visit'])) {
                $columns[] = 'visits';
            }

            foreach ($records as $record) {
                $row = [];
                foreach ($columns as $key) {
                    $value = $record->{$key} ?? null;
                    if ($key === 'first_visit' || $key === 'last_visit') {
                        $value = $this->formatVisitDate($value);
                    }
                    $row[] = $value;
                }
                $rows[] = $row;
            }
        } else {
            $columns = array_values(array_filter($requested, function ($key) use ($definitions) {
                return empty($definitions[$key]['metric']);
            }));

            if (empty($columns)) {
                $columns = ['visited_at', 'username', 'page', 'source', 'ip'];
            }

            $selects = [];
            foreach ($columns as $key) {
                $selects[] = $expressions[$key] . ' as ' . $key;
            }

            $records = $query
                ->selectRaw(implode(', ', $selects))
                ->orderByDesc('ppv_visited_at')
                ->orderByDesc('id')
                ->limit(50000)
                ->get();

            foreach ($records as $record) {
                $row = [];
                foreach ($columns as $key) {
                    $value = $record->{$key} ?? null;
                    if ($key === 'visited_at') {
                        $value = $this->formatVisitDate($value);
                    }
                    $row[] = $value;
                }
                $rows[] = $row;
            }
        }

        $headings = array_map(function ($key) use ($definitions) {
            return $definitions[$key]['label'];
        }, $columns);

        $filename = 'page-visits-' . Carbon::now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new PageVisitExport($headings, $rows), $filename);
    }

    private function exportDefinitions(): array
    {
        return [
            'visited_at' => ['label' => 'When', 'groupable' => false, 'metric' => false],
            'username' => ['label' => 'User', 'groupable' => true, 'metric' => false],
            'page' => ['label' => 'Page', 'groupable' => true, 'metric' => false],
            'slug' => ['label' => 'Slug', 'groupable' => true, 'metric' => false],
            'source' => ['label' => 'Source', 'groupable' => true, 'metric' => false],
            'ip' => ['label' => 'IP', 'groupable' => true, 'metric' => false],
            'visits' => ['label' => 'Visits', 'groupable' => false, 'metric' => true],
            'first_visit' => ['label' => 'First visit', 'groupable' => false, 'metric' => true],
            'last_visit' => ['label' => 'Last visit', 'groupable' => false, 'metric' => true],
            'user_agent' => ['label' => 'Device', 'groupable' => false, 'metric' => false],
            'referer' => ['label' => 'Referer', 'groupable' => false, 'metric' => false],
        ];
    }

    private function exportExpressions(): array
    {
        return [
            'visited_at' => 'ppv_visited_at',
            'username' => "COALESCE(NULLIF(ppv_username, ''), 'Guest')",
            'page' => "COALESCE(NULLIF(ppv_title, ''), NULLIF(ppv_slug, ''), '-')",
            'slug' => 'ppv_slug',
            'source' => 'ppv_source',
            'ip' => 'ppv_ip',
            'user_agent' => 'ppv_user_agent',
            'referer' => 'ppv_referer',
        ];
    }

    private function buildVisitQuery(Request $request)
    {
        $query = PortalPageVisit::query();

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('ppv_username', 'like', $like)
                    ->orWhere('ppv_ip', 'like', $like)
                    ->orWhere('ppv_slug', 'like', $like)
                    ->orWhere('ppv_title', 'like', $like);
            });
        }

        $source = strtolower(trim((string) $request->input('source', '')));
        if ($source !== '' && in_array($source, self::SOURCES, true)) {
            $query->where('ppv_source', $source);
        }

        if ($from = $this->parseDate($request->input('dateFrom'))) {
            $query->where('ppv_visited_at', '>=', $from->startOfDay());
        }
        if ($to = $this->parseDate($request->input('dateTo'))) {
            $query->where('ppv_visited_at', '<=', $to->endOfDay());
        }

        return $query;
    }

    private function formatVisitDate($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }

    public function destroy($id)
    {
        $deleted = PortalPageVisit::whereKey($id)->delete();

        if (!$deleted) {
            return $this->handleError('Visit not found', [], 404);
        }

        return $this->handleResponse([], 'Visit deleted');
    }

    public function destroyBulk(Request $request)
    {
        $ids = $request->input('ids', []);
        if (!is_array($ids) || count($ids) === 0) {
            return $this->handleError('No visits selected');
        }

        $deleted = PortalPageVisit::whereIn('id', $ids)->delete();

        return $this->handleResponse(['deleted' => $deleted], 'Visits deleted');
    }

    private function clientIp(Request $request): ?string
    {
        $ip = $request->header('CF-Connecting-IP')
            ?: $request->header('X-Real-IP')
            ?: $request->ip();

        if (!$ip) {
            return null;
        }

        // X-Forwarded-For may contain a chain; keep the first (client) address.
        $ip = trim(explode(',', (string) $ip)[0]);

        return mb_substr($ip, 0, 64);
    }

    private function resolveUsername(Request $request): ?string
    {
        $username = trim((string) ($request->header('username') ?: $request->input('username', '')));

        // Email-link clicks are anonymous (no session/header); fall back to the
        // signed recipient identity embedded in the link.
        if ($username === '') {
            $username = $this->resolveSignedIdentity($request);
        }

        if ($username === '') {
            return null;
        }

        $user = User::where('username', $username)->first();

        if (!$user && str_contains($username, '@')) {
            $user = User::where('email', $username)->first();
        }

        return $user ? mb_substr($user->username, 0, 255) : null;
    }

    /**
     * Identity from `for` + `sig` (HMAC of the identity with the app key),
     * added to notification links so a click can be attributed to a recipient.
     */
    private function resolveSignedIdentity(Request $request): string
    {
        $identity = trim((string) ($request->query('for') ?: $request->input('for', '')));
        $signature = (string) ($request->query('sig') ?: $request->input('sig', ''));

        if ($identity === '' || $signature === '') {
            return '';
        }

        $expected = hash_hmac('sha256', strtolower($identity), (string) config('app.key'));

        return hash_equals($expected, $signature) ? $identity : '';
    }

    private function resolveSource(Request $request): string
    {
        $source = strtolower(trim((string) $request->query('src', '')));

        return in_array($source, self::SOURCES, true) ? $source : 'direct';
    }

    private function parseDate($value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
