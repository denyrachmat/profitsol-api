<?php

namespace App\Http\Controllers;

use App\Support\Installer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Schema;
use App\Models\User;
use App\Models\PORTAL\PortalDomain;
use App\Models\PORTAL\PortalRole;
use App\Models\PORTAL\PortalRoleUserMap;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class InstallController extends Controller
{
    /** Root helper that installs the Python RPA bridge and writes its .env keys. */
    private const RPA_BRIDGE_SCRIPT = '/usr/local/bin/install-rpa-bridge.sh';

    /** Step 1: requirements check (WordPress-style welcome). */
    public function index()
    {
        $requirements = Installer::requirements();
        $alreadyHasEnv = file_exists(base_path('.env'));

        return view('install.requirements', [
            'checks' => $requirements['checks'],
            'canContinue' => $requirements['passed'],
            'hasWarnings' => $requirements['warnings'],
            'alreadyHasEnv' => $alreadyHasEnv,
            'step' => 1,
        ]);
    }

    /** Step 2: environment + core databases form. */
    public function database()
    {
        $requirements = Installer::requirements();
        if (!$requirements['passed']) {
            return redirect()->route('install.index')
                ->with('error', 'Please fix the failed requirements before continuing.');
        }

        $env = $this->currentEnvValues();

        return view('install.database', [
            'step' => 2,
            'drivers' => array_values(array_intersect(Installer::supportedDrivers(), Installer::availableDrivers())),
            'groups' => Installer::coreDatabases(),
            'env' => $env,
            'installRpaBridge' => (bool) session('install_rpa_bridge', false),
        ]);
    }

    /** AJAX: test a single DB connection without saving anything. */
    public function testConnection(Request $request)
    {
        $data = $request->validate([
            'driver' => 'required|string',
            'host' => 'nullable|string|max:255',
            'port' => 'nullable|string|max:10',
            'database' => 'nullable|string|max:255',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:255',
        ]);

        $result = Installer::testConnection(
            $data['driver'],
            $data['host'] ?? null,
            $data['port'] ?? null,
            $data['database'] ?? null,
            $data['username'] ?? null,
            $data['password'] ?? null
        );

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /** Step 2 submit: validate, test every core DB, write .env, generate key. */
    public function store(Request $request)
    {
        $groups = Installer::coreDatabases();

        $rules = [
            'app_name' => 'required|string|max:100',
            'app_url' => 'required|url|max:255',
            'app_env' => 'required|in:local,production',
            'frontend_config' => 'nullable|array',
            'install_rpa_bridge' => 'nullable|boolean',
        ];
        $frontendEnvKeys = [
            'APP_NAME' => 'FE_APP_NAME',
            'APP_LOGO' => 'FE_APP_LOGO',
            'BASE_COLOR' => 'FE_BASE_COLOR',
            'MS_CLIENTID' => 'FE_MS_CLIENTID',
            'MS_AUTHORITY' => 'FE_MS_AUTHORITY',
            'GRAPH_API' => 'FE_GRAPH_API',
            'SHAREPOINT_URL' => 'FE_SHAREPOINT_URL',
            'SOCKET_URL' => 'FE_SOCKET_URL',
            'INTRANET_URL' => 'FE_INTRANET_URL',
            'VAPID_KEY' => 'FE_VAPID_KEY',
        ];
        foreach ($frontendEnvKeys as $key => $envKey) {
            $rule = 'nullable|string|max:2048';
            if (in_array($key, ['APP_LOGO', 'MS_AUTHORITY', 'GRAPH_API', 'SHAREPOINT_URL', 'SOCKET_URL', 'INTRANET_URL'], true)) {
                $rule .= '|url:http,https';
            }
            $rules["frontend_config.{$key}"] = $rule;
        }
        foreach ($groups as $key => $group) {
            $rules["db.{$key}.driver"] = 'required|string|in:sqlsrv,mysql,pgsql,sqlite';
            $rules["db.{$key}.host"] = 'required_unless:db.'.$key.'.driver,sqlite|string|max:255|nullable';
            $rules["db.{$key}.port"] = 'nullable|string|max:10';
            $rules["db.{$key}.database"] = 'required|string|max:255';
            $rules["db.{$key}.username"] = 'nullable|string|max:255';
            $rules["db.{$key}.password"] = 'nullable|string|max:255';
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return redirect()->route('install.database')
                ->withErrors($validator)
                ->withInput();
        }
        $data = $validator->validated();

        // Test every core connection before writing anything.
        $failures = [];
        foreach ($groups as $key => $group) {
            $cfg = $data['db'][$key];
            $result = Installer::testConnection(
                $cfg['driver'],
                $cfg['host'] ?? null,
                $cfg['port'] ?? null,
                $cfg['database'],
                $cfg['username'] ?? null,
                $cfg['password'] ?? null
            );
            if (!$result['ok']) {
                $failures["db.{$key}.database"] = "{$group['label']}: {$result['message']}";
            }
        }

        if (!empty($failures)) {
            return redirect()->route('install.database')
                ->withErrors($failures)
                ->withInput()
                ->with('error', 'One or more database connections failed. Fix them and try again.');
        }

        // Build .env values: app + every core DB group.
        $values = [
            'APP_NAME' => $data['app_name'],
            'APP_ENV' => $data['app_env'],
            'APP_URL' => rtrim($data['app_url'], '/'),
            'APP_DEBUG' => $data['app_env'] === 'local' ? 'true' : 'false',
        ];
        $defaultPorts = ['sqlsrv' => '1433', 'mysql' => '3306', 'pgsql' => '5432', 'sqlite' => ''];
        foreach ($groups as $key => $group) {
            $cfg = $data['db'][$key];
            $prefix = $group['prefix'];
            $values[$prefix.'CONNECTION'] = $group['connection'];
            $values[$prefix.'DRIVER'] = $cfg['driver'];
            $values[$prefix.'HOST'] = $cfg['host'] ?? '';
            $values[$prefix.'PORT'] = ($cfg['port'] !== null && $cfg['port'] !== '')
                ? $cfg['port']
                : ($defaultPorts[$cfg['driver']] ?? '');
            $values[$prefix.'DATABASE'] = $cfg['database'];
            $values[$prefix.'USERNAME'] = $cfg['username'] ?? '';
            $values[$prefix.'PASSWORD'] = $cfg['password'] ?? '';
        }
        foreach ($frontendEnvKeys as $key => $envKey) {
            $values[$envKey] = $data['frontend_config'][$key] ?? '';
        }
        if (empty($values['FE_APP_NAME'])) {
            $values['FE_APP_NAME'] = $data['app_name'];
        }
        // RPA_URL / RPA_BRIDGE_KEY / RPA_CALLBACK_KEY are not typed in the wizard:
        // /usr/local/bin/install-rpa-bridge.sh writes them (see execute()).

        try {
            Installer::writeEnv($values);
        } catch (\Throwable $e) {
            return redirect()->route('install.database')
                ->withInput()
                ->with('error', $e->getMessage());
        }

        // Regenerate key into the freshly written .env.
        try {
            Artisan::call('key:generate', ['--force' => true]);
        } catch (\Throwable $e) {
            return redirect()->route('install.database')
                ->withInput()
                ->with('error', '.env was written but APP_KEY generation failed: '.$e->getMessage());
        }

        return redirect()->route('install.run')
            ->with('install_rpa_bridge', (bool) ($data['install_rpa_bridge'] ?? false))
            ->with('success', '.env created and APP_KEY generated. Now run the final installation step.');
    }

    /** Step 3: run migrations + storage link. */
    public function run()
    {
        if (!file_exists(base_path('.env'))) {
            return redirect()->route('install.database')
                ->with('error', '.env not found. Complete step 2 first.');
        }

        return view('install.run', [
            'step' => 3,
            'installRpaBridge' => (bool) session('install_rpa_bridge', false),
            'hasUsers' => Schema::hasTable('users') && \App\Models\User::query()->exists(),
            'hasDomain' => Schema::hasTable('portal_domain') && PortalDomain::query()->exists(),
            'defaultPrefix' => $this->defaultPrefix(),
        ]);
    }

    protected function defaultPrefix(): string
    {
        $db = (string) env('DB_DATABASE', 'core_idp_core');
        $prefix = preg_replace('/_core$/i', '', $db);

        return $prefix !== '' ? $prefix : 'portal';
    }

    public function execute(Request $request)
    {
        $log = [];

        $hasUsers = Schema::hasTable('users') && \App\Models\User::query()->exists();
        $admin = null;
        if (!$hasUsers) {
            $data = $request->validate([
                'admin_username' => 'required|string|max:100',
                'admin_email' => 'required|email|max:255',
                'admin_password' => 'required|string|min:8|confirmed',
            ], [], [
                'admin_username' => 'admin username',
                'admin_email' => 'admin email',
                'admin_password' => 'admin password',
            ]);
            $admin = $data;
        }

        $hasDomain = Schema::hasTable('portal_domain') && PortalDomain::query()->exists();
        $domain = null;
        if (!$hasDomain) {
            $domain = $request->validate([
                'pd_name' => 'required|string|max:255',
                'pd_desc' => 'required|string|max:255',
                'pd_prefix_db' => 'nullable|string|max:100|alpha_dash',
                'pd_base_color' => 'nullable|string|max:20',
                'pd_logo' => 'nullable|file|mimes:png,jpg,jpeg,webp,svg|max:2048',
            ], [], [
                'pd_name' => 'domain name',
                'pd_desc' => 'domain description',
            ]);
        }

        try {
            Artisan::call('migrate', ['--force' => true]);
            $log[] = '--- migrate --force ---';
            $log[] = Artisan::output();
        } catch (\Throwable $e) {
            return redirect()->route('install.run')
                ->with('error', 'Migration failed: '.$e->getMessage())
                ->with('install_log', $log);
        }

        try {
            Artisan::call('storage:link');
            $log[] = '--- storage:link ---';
            $log[] = Artisan::output();
        } catch (\Throwable $e) {
            // Non-fatal on shared hosting / Windows — keep going.
            $log[] = 'storage:link warning: '.$e->getMessage();
        }

        if ($admin !== null) {
            $user = User::create([
                'username' => $admin['admin_username'],
                'email' => $admin['admin_email'],
                'password' => Hash::make($admin['admin_password']),
                'email_verified_at' => now(),
                'is_ms_checking' => 0,
                'is_mobileacc' => 0,
            ]);
            $log[] = '--- first admin created ---';
            $log[] = 'username: '.$user->username.' (id '.$user->id.')';

            try {
                $role = PortalRole::firstOrCreate(
                    ['u_username' => $user->username, 'rm_role_name' => 'Administrator'],
                    ['rm_role_desc' => 'Portal administrator']
                );
                PortalRoleUserMap::firstOrCreate([
                    'u_username' => $user->username,
                    'rm_role_id' => $role->id,
                ]);
                $log[] = '--- portal administrator role assigned ---';
                $log[] = 'role: '.$role->rm_role_name.' (id '.$role->id.')';
            } catch (\Throwable $e) {
                // Do not abort install: the role can still be assigned from the portal UI.
                $log[] = 'role assign warning: '.$e->getMessage();
            }

            try {
                Artisan::call('db:seed', ['--class' => 'PortalEssentialSeeder', '--force' => true]);
                $log[] = '--- portal essential seeder ---';
                $log[] = Artisan::output();
            } catch (\Throwable $e) {
                // Non-fatal: the essential portal data can be re-seeded later.
                $log[] = 'portal essential seeder warning: '.$e->getMessage();
            }
        }

        if ($domain !== null) {
            $prefix = $domain['pd_prefix_db'] ?: $this->defaultPrefix();
            $logoUrl = null;
            if ($request->hasFile('pd_logo')) {
                $file = $request->file('pd_logo');
                $name = 'branding/install-logo.'.($file->getClientOriginalExtension() ?: 'png');
                Storage::disk('public')->put($name, file_get_contents($file->getRealPath()));
                $logoUrl = '/storage/'.$name;
            }
            $domainRow = new PortalDomain();
            $domainRow->p_u_username = $admin['admin_username'] ?? '';
            $domainRow->pd_name = $domain['pd_name'];
            $domainRow->pd_desc = $domain['pd_desc'];
            $domainRow->pd_prefix_db = $prefix;
            $domainRow->pd_img = $logoUrl;
            $domainRow->pd_base_color = $domain['pd_base_color'] ?: '#027be3';
            $domainRow->pd_dbtype = (string) env('DB_DRIVER', 'mysql');
            $domainRow->pd_host = (string) env('DB_HOST', '127.0.0.1');
            $domainRow->pd_port = (string) env('DB_PORT', '3306');
            $domainRow->pd_username = (string) env('DB_USERNAME', '');
            $domainRow->pd_password = (string) env('DB_PASSWORD', '');
            $domainRow->pd_is_cms = 0;
            $domainRow->save();
            $log[] = '--- domain created ---';
            $log[] = 'name: '.$domainRow->pd_name.' (id '.$domainRow->id.')';
        }

        if ($request->boolean('install_rpa_bridge')) {
            $log[] = '--- RPA bridge (sudo -n /usr/local/bin/install-rpa-bridge.sh) ---';
            try {
                $process = new Process([
                    'sudo', '-n', self::RPA_BRIDGE_SCRIPT,
                ]);
                $process->setTimeout(300);
                $process->run();
                $log[] = trim($process->getOutput()."\n".$process->getErrorOutput());
                if (!$process->isSuccessful()) {
                    // Non-fatal: the bridge can be installed later from the CLI.
                    $log[] = 'RPA bridge install warning: exit code '.$process->getExitCode();
                }
            } catch (\Throwable $e) {
                $log[] = 'RPA bridge install warning: '.$e->getMessage();
            }
        }

        Installer::markInstalled(['app_url' => env('APP_URL')]);

        return redirect()->route('install.complete')->with('install_log', $log);
    }

    /** Step 4: done. */
    public function complete()
    {
        if (!Installer::isInstalled()) {
            return redirect()->route('install.index');
        }

        return view('install.complete', [
            'step' => 4,
            'log' => session('install_log', []),
            'appUrl' => env('APP_URL', config('app.url')),
        ]);
    }

    /**
     * Prefill the form: current .env values if present,
     * otherwise sensible defaults per core group.
     */
    protected function currentEnvValues(): array
    {
        $env = [];
        $envFile = base_path('.env');
        $source = file_exists($envFile) ? $envFile : base_path('.env.example');

        if (is_readable($source)) {
            foreach (file($source, FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\s*$/', $line, $m)) {
                    $env[$m[1]] = trim($m[2], " \t\"'");
                }
            }
        }

        $env['APP_NAME'] = $env['APP_NAME'] ?? 'ProfitSol';
        $env['APP_URL'] = $env['APP_URL'] ?? request()->getSchemeAndHttpHost();
        $env['APP_ENV'] = $env['APP_ENV'] ?? 'production';
        $env['FE_APP_NAME'] = $env['FE_APP_NAME'] ?? $env['APP_NAME'];
        $env['FE_APP_LOGO'] = $env['FE_APP_LOGO'] ?? '';
        $env['FE_BASE_COLOR'] = $env['FE_BASE_COLOR'] ?? '#027be3';
        $env['FE_MS_CLIENTID'] = $env['FE_MS_CLIENTID'] ?? '';
        $env['FE_MS_AUTHORITY'] = $env['FE_MS_AUTHORITY'] ?? '';
        $env['FE_GRAPH_API'] = $env['FE_GRAPH_API'] ?? 'https://graph.microsoft.com/v1.0/';
        $env['FE_SHAREPOINT_URL'] = $env['FE_SHAREPOINT_URL'] ?? 'https://graph.microsoft.com/v1.0/sites/root?select=id,drive';
        $env['FE_SOCKET_URL'] = $env['FE_SOCKET_URL'] ?? '';
        $env['FE_INTRANET_URL'] = $env['FE_INTRANET_URL'] ?? '';
        $env['FE_VAPID_KEY'] = $env['FE_VAPID_KEY'] ?? '';

        foreach (Installer::coreDatabases() as $group) {
            $p = $group['prefix'];

            // Resolve the driver: prefer the explicit *_DRIVER key; fall back to
            // the older installer that wrote the driver into *_CONNECTION; else default.
            $driver = $env[$p.'DRIVER'] ?? null;
            if (!$driver) {
                $legacy = $env[$p.'CONNECTION'] ?? null;
                $driver = in_array($legacy, Installer::supportedDrivers(), true)
                    ? $legacy
                    : $group['default_driver'];
            }
            $origDriver = $driver;
            // Only offer drivers whose PHP extension is loaded here.
            $available = array_values(array_intersect(
                Installer::supportedDrivers(),
                Installer::availableDrivers()
            ));
            if ($available && !in_array($driver, $available, true)) {
                $driver = $available[0];
            }
            $env[$p.'DRIVER'] = $driver;

            // The connection name itself stays stable (hardcoded in the app).
            $env[$p.'CONNECTION'] = $group['connection'];

            $defaultPorts = ['sqlsrv' => '1433', 'mysql' => '3306', 'pgsql' => '5432', 'sqlite' => ''];
            if ($driver !== $origDriver) {
                // Driver was switched by auto-detect — stale sqlsrv host/port would be useless.
                $env[$p.'HOST'] = '127.0.0.1';
                $env[$p.'PORT'] = $defaultPorts[$driver] ?? '';
                $env[$p.'DATABASE'] = '';
                $env[$p.'USERNAME'] = '';
                $env[$p.'PASSWORD'] = '';
            }

            $env[$p.'HOST'] = $env[$p.'HOST'] ?? ($env['DB_HOST'] ?? '127.0.0.1');
            $env[$p.'PORT'] = $env[$p.'PORT'] ?? ($env['DB_PORT'] ?? '1433');
            $env[$p.'DATABASE'] = $env[$p.'DATABASE'] ?? $group['default_database'];
            $env[$p.'USERNAME'] = $env[$p.'USERNAME'] ?? ($env['DB_USERNAME'] ?? 'sa');
            // Never prefill passwords from example; leave empty unless .env already has one.
            if (!file_exists($envFile)) {
                $env[$p.'PASSWORD'] = '';
            } else {
                $env[$p.'PASSWORD'] = $env[$p.'PASSWORD'] ?? '';
            }
        }

        return $env;
    }
}
