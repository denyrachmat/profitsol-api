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
@if(isset($errors) && $errors->any())
    <div class="alert alert-danger">
        <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif
@endif

<form method="POST" action="{{ route('install.execute') }}">
    @csrf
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
    <div class="d-flex justify-content-between">
        <a href="{{ route('install.database') }}" class="btn btn-outline-secondary">← Back</a>
        <button type="submit" class="btn btn-success">Run migrations now</button>
    </div>
</form>
@endsection
