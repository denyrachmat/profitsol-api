@extends('install.layout')

@section('title', 'Run installation')

@section('content')
<h2 class="h5 mb-3">Step 3 — Run installation</h2>
<p class="text-muted">
    Your <code>.env</code> is written and <code>APP_KEY</code> generated.
    This step runs <code>php artisan migrate --force</code> and <code>php artisan storage:link</code>.
</p>

@if(session('install_log'))
    <pre class="bg-dark text-light p-3 rounded small">{{ implode("\n", (array) session('install_log')) }}</pre>
@endif

@if(!$hasUsers)
<h3 class="h6 mt-4">First administrator</h3>
<p class="text-muted small">No users exist yet. This account is created by the installer so you can log in.</p>
@endif

<form method="POST" action="{{ route('install.execute') }}" enctype="multipart/form-data">
    @csrf
    @if(isset($errors) && $errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif
    @if(!$hasUsers)
    <div class="row g-2 mb-3">
        <div class="col-md-4">
            <label class="form-label">Admin username</label>
            <input type="text" name="admin_username" class="form-control" value="{{ old('admin_username') }}" required>
        </div>
        <div class="col-md-4">
            <label class="form-label">Admin email</label>
            <input type="email" name="admin_email" class="form-control" value="{{ old('admin_email') }}" required>
        </div>
        <div class="col-md-4">
            <label class="form-label">Admin password</label>
            <input type="password" name="admin_password" class="form-control" required minlength="8">
        </div>
        <div class="col-md-4">
            <label class="form-label">Confirm password</label>
            <input type="password" name="admin_password_confirmation" class="form-control" required minlength="8">
        </div>
    </div>
    @endif

    @if(!$hasDomain)
    <h3 class="h6 mt-4">Portal domain &amp; branding</h3>
    <p class="text-muted small">Creates the first <code>portal_domain</code> row used by the login page (domain picker, logo, base color). You can add more domains later from Settings → Domain.</p>
    <div class="row g-2 mb-3">
        <div class="col-md-4">
            <label class="form-label">Domain name</label>
            <input type="text" name="pd_name" class="form-control" value="{{ old('pd_name', 'Portal') }}" required>
        </div>
        <div class="col-md-4">
            <label class="form-label">Domain description</label>
            <input type="text" name="pd_desc" class="form-control" value="{{ old('pd_desc', 'Main Portal') }}" required>
        </div>
        <div class="col-md-4">
            <label class="form-label">DB prefix</label>
            <input type="text" name="pd_prefix_db" class="form-control" value="{{ old('pd_prefix_db', $defaultPrefix ?? '') }}" placeholder="core_idp">
            <div class="form-text">Core DB names ahead of <code>_PORTAL</code>, <code>_AMS</code>, …</div>
        </div>
        <div class="col-md-4">
            <label class="form-label">Base color</label>
            <input type="text" name="pd_base_color" class="form-control" value="{{ old('pd_base_color', '#027be3') }}" placeholder="#027be3">
        </div>
        <div class="col-md-4">
            <label class="form-label">Logo (png/jpg/webp/svg, max 2 MB)</label>
            <input type="file" name="pd_logo" class="form-control" accept="image/*">
            <div class="form-text">Stored in <code>storage/app/public/branding</code>, served through <code>/storage/…</code>.</div>
        </div>
    </div>
    @endif
    <div class="form-check mb-3">
        <input type="hidden" name="install_rpa_bridge" value="0">
        <input type="checkbox" class="form-check-input" id="install_rpa_bridge" name="install_rpa_bridge" value="1"
               @checked(old('install_rpa_bridge', $installRpaBridge ?? false))>
        <label class="form-check-label" for="install_rpa_bridge">Install RPA Bridge?</label>
        <div class="form-text">Runs <code>sudo -n /usr/local/bin/install-rpa-bridge.sh</code> (max 5 minutes). A failure is logged as a warning and does not abort the installation.</div>
    </div>
    <div class="d-flex justify-content-between">
        <a href="{{ route('install.database') }}" class="btn btn-outline-secondary">← Back</a>
        <button type="submit" class="btn btn-success">Run migrations now</button>
    </div>
</form>
@endsection
