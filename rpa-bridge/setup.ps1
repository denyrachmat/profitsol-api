param(
    [int]$Port = 0,
    [string]$LaravelBaseUrl = "",
    [string]$BridgeKey = "",
    [string]$CallbackKey = "",
    [switch]$SkipInstall
)

$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $root

if ($Port -le 0) {
    $answer = Read-Host "Bridge port (default 5000)"
    if ([string]::IsNullOrWhiteSpace($answer)) { $Port = 5000 } else { $Port = [int]$answer }
}

if ([string]::IsNullOrEmpty($LaravelBaseUrl)) {
    $LaravelBaseUrl = Read-Host "Laravel base URL (e.g. http://stx-api.test, leave empty to skip callbacks)"
}

if ([string]::IsNullOrEmpty($BridgeKey)) {
    $BridgeKey = Read-Host "BRIDGE_KEY (incoming X-RPA-Key, empty to disable)"
}

if ([string]::IsNullOrEmpty($CallbackKey)) {
    $CallbackKey = Read-Host "CALLBACK_KEY (matches Laravel RPA_CALLBACK_KEY, empty if unused)"
}

        $envContent = @"
BRIDGE_HOST=0.0.0.0
BRIDGE_PORT=$Port
BRIDGE_KEY=$BridgeKey
DEFAULT_HANDLER=
HANDLER_TIMEOUT_SECONDS=300
MAX_WORKERS=2
RUN_STORE_PATH=runs.sqlite3
LARAVEL_BASE_URL=$LaravelBaseUrl
CALLBACK_PATH=/api/rpa/rpaHist/{job_id}/callback
CALLBACK_KEY=$CallbackKey
CALLBACK_TIMEOUT_SECONDS=10
CALLBACK_MAX_ATTEMPTS=3
CALLBACK_BACKOFF_SECONDS=2
LOG_LEVEL=INFO
"@

Set-Content -Path (Join-Path $root ".env") -Value $envContent -Encoding ASCII
Write-Host "Wrote $root\.env (port $Port)"

if (-not $SkipInstall) {
    $venv = Join-Path $root ".venv"
    if (-not (Test-Path $venv)) {
        python -m venv $venv
    }
    $python = Join-Path $venv "Scripts\python.exe"
    & $python -m pip install --upgrade pip
    & $python -m pip install -r (Join-Path $root "requirements.txt")
    Write-Host "Installed dependencies into $venv"
}

Write-Host ""
Write-Host "Start the bridge with:"
Write-Host "  .\.venv\Scripts\python.exe run_bridge.py"
Write-Host "Or bind NSSM to that command with AppDirectory $root"
