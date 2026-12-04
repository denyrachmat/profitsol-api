#Requires -Version 5.1
[CmdletBinding()]
param(
    [string]$PhpVersion = "8.4.27",
    [ValidateSet("x64", "x86")]
    [string]$Arch = "x64",
    [switch]$ThreadSafe,
    [string]$InstallPath,
    [string]$SqlsrvVersion = "5.13.3",
    [ValidateSet("Machine", "User", "None")]
    [string]$PathScope = "Machine",
    [switch]$Force,
    [switch]$SkipSqlsrv,
    [switch]$SkipComposer
)

$ErrorActionPreference = "Stop"
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$ReleasesUrl = "https://windows.php.net/downloads/releases/"
$TsLabel = if ($ThreadSafe) { "ts" } else { "nts" }

function Write-Step {
    param([string]$Message)
    Write-Host "==> $Message" -ForegroundColor Cyan
}

function Test-Admin {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Save-Url {
    param([string]$Url, [string]$OutFile)
    for ($attempt = 1; $attempt -le 3; $attempt++) {
        try {
            Invoke-WebRequest -Uri $Url -OutFile $OutFile -UseBasicParsing -TimeoutSec 600
            return
        } catch {
            if ($attempt -eq 3) { throw }
            Write-Warning "Download failed (attempt $attempt of 3): $($_.Exception.Message)"
            Start-Sleep -Seconds (2 * $attempt)
        }
    }
}

function Set-IniValue {
    param([string]$Path, [string]$Key, [string]$Value)
    $lines = New-Object System.Collections.Generic.List[string]
    foreach ($line in (Get-Content -LiteralPath $Path)) { $lines.Add($line) }
    $pattern = '(?i)^\s*' + [regex]::Escape($Key) + '\s*='
    $index = -1
    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match $pattern) { $index = $i; break }
    }
    $entry = "$Key = $Value"
    if ($index -ge 0) { $lines[$index] = $entry } else { $lines.Add($entry) }
    Set-Content -LiteralPath $Path -Value $lines -Encoding ASCII
}

function Enable-IniExtension {
    param([string]$Path, [string]$Name)
    $lines = New-Object System.Collections.Generic.List[string]
    foreach ($line in (Get-Content -LiteralPath $Path)) { $lines.Add($line) }
    $escaped = [regex]::Escape($Name)
    $activePattern = '(?i)^\s*extension\s*=\s*"?' + $escaped + '"?\s*$'
    $inactivePattern = '(?i)^\s*;\s*extension\s*=\s*"?' + $escaped + '"?\s*$'
    $entry = "extension=$Name"
    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match $activePattern) { return }
    }
    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match $inactivePattern) {
            $lines[$i] = $entry
            Set-Content -LiteralPath $Path -Value $lines -Encoding ASCII
            return
        }
    }
    $lines.Add($entry)
    Set-Content -LiteralPath $Path -Value $lines -Encoding ASCII
}

if ([Environment]::Is64BitOperatingSystem -and -not [Environment]::Is64BitProcess) {
    Write-Warning "You are running 32-bit PowerShell on 64-bit Windows. Prefer the 64-bit PowerShell console."
}

Write-Step "Resolving PHP $PhpVersion ($TsLabel, $Arch) from windows.php.net"
$page = Invoke-WebRequest -Uri $ReleasesUrl -UseBasicParsing -TimeoutSec 120
$hrefs = [regex]::Matches($page.Content, 'href="(php-[^"]+?\.zip)"') | ForEach-Object { $_.Groups[1].Value } | Sort-Object -Unique

$builds = foreach ($href in $hrefs) {
    if ($href -match '^php-(?<version>\d+\.\d+\.\d+)(?:-(?<revision>\d+))?-(?<ts>nts|ts)-Win32-(?<toolchain>vs\d+)-(?<arch>x64|x86)\.zip$') {
        [pscustomobject]@{
            File     = $href
            Version  = $Matches['version']
            Revision = if ($Matches['revision']) { [int]$Matches['revision'] } else { 0 }
            Ts       = $Matches['ts']
            Arch     = $Matches['arch']
        }
    }
}

$build = $builds | Where-Object {
    $_.Ts -eq $TsLabel -and $_.Arch -eq $Arch -and ($_.Version -eq $PhpVersion -or $_.Version -like "$PhpVersion.*")
} | Sort-Object @{ Expression = { [version]$_.Version } }, Revision | Select-Object -Last 1

if (-not $build) {
    $available = $builds | Where-Object { $_.Ts -eq $TsLabel -and $_.Arch -eq $Arch } |
        Sort-Object @{ Expression = { [version]$_.Version } } -Descending |
        Select-Object -ExpandProperty Version -Unique | Select-Object -First 10
    throw "PHP $PhpVersion ($TsLabel, $Arch) was not found. Recent available versions: $($available -join ', ')"
}

Write-Host "    Selected $($build.File)"

if (-not $InstallPath) {
    $defaultPath = Join-Path "C:\php" $build.Version
    $entered = Read-Host "Enter the install path for PHP $($build.Version) [$defaultPath]"
    if ([string]::IsNullOrWhiteSpace($entered)) { $InstallPath = $defaultPath } else { $InstallPath = $entered.Trim('"') }
}
$InstallPath = [IO.Path]::GetFullPath($InstallPath)

if ($PathScope -eq "Machine" -and -not (Test-Admin)) {
    throw "PathScope 'Machine' requires an elevated PowerShell. Re-run as Administrator or use -PathScope User."
}

New-Item -ItemType Directory -Path $InstallPath -Force | Out-Null

if ((Test-Path (Join-Path $InstallPath "php.exe")) -and -not $Force) {
    throw "PHP already exists at $InstallPath. Use -Force to overwrite the files."
}

$work = Join-Path $env:TEMP ("php-setup-" + [guid]::NewGuid().ToString("N"))
New-Item -ItemType Directory -Path $work -Force | Out-Null

try {
    $phpZip = Join-Path $work $build.File
    Write-Step "Downloading PHP $($build.Version)"
    Save-Url -Url ($ReleasesUrl + $build.File) -OutFile $phpZip

    Write-Step "Verifying PHP SHA256 checksum"
    $shaText = (Invoke-WebRequest -Uri ($ReleasesUrl + "sha256sum.txt") -UseBasicParsing -TimeoutSec 120).Content
    $expected = $null
    foreach ($line in ($shaText -split "`r?`n")) {
        if ($line -match '^([0-9a-fA-F]{64})\s+\*?(.+?)\s*$' -and $Matches[2] -eq $build.File) {
            $expected = $Matches[1].ToLower()
            break
        }
    }
    if (-not $expected) { throw "No SHA256 checksum found for $($build.File)." }
    $actual = (Get-FileHash -LiteralPath $phpZip -Algorithm SHA256).Hash.ToLower()
    if ($actual -ne $expected) { throw "SHA256 mismatch for $($build.File). Expected $expected but got $actual." }
    Write-Host "    Checksum OK"

    Write-Step "Extracting PHP to $InstallPath"
    Expand-Archive -LiteralPath $phpZip -DestinationPath $InstallPath -Force

    $iniPath = Join-Path $InstallPath "php.ini"
    $productionIni = Join-Path $InstallPath "php.ini-production"
    if (-not (Test-Path $productionIni)) { throw "php.ini-production not found in the extracted archive." }

    if ((Test-Path $iniPath) -and -not $Force) {
        Write-Step "Keeping existing php.ini (use -Force to replace it)"
    } else {
        if (Test-Path $iniPath) {
            $backup = "$iniPath.bak-" + (Get-Date -Format "yyyyMMddHHmmss")
            Copy-Item -LiteralPath $iniPath -Destination $backup
            Write-Host "    Backed up existing php.ini to $backup"
        }
        Copy-Item -LiteralPath $productionIni -Destination $iniPath -Force
        Write-Host "    Created php.ini from php.ini-production"
    }

    $extDir = Join-Path $InstallPath "ext"
    Write-Step "Configuring php.ini"
    Set-IniValue -Path $iniPath -Key "extension_dir" -Value ('"' + $extDir + '"')

    $extensions = @("curl", "exif", "fileinfo", "gd", "intl", "mbstring", "openssl", "sodium", "zip")
    foreach ($extension in $extensions) { Enable-IniExtension -Path $iniPath -Name $extension }

    $opcacheDll = Join-Path $extDir "php_opcache.dll"
    if (Test-Path $opcacheDll) {
        $lines = New-Object System.Collections.Generic.List[string]
        foreach ($line in (Get-Content -LiteralPath $iniPath)) { $lines.Add($line) }
        $activeIndex = -1
        for ($i = 0; $i -lt $lines.Count; $i++) {
            if ($lines[$i] -match '(?i)^\s*zend_extension\s*=\s*"?[^"]*opcache[^"]*"?\s*$') { $activeIndex = $i; break }
        }
        if ($activeIndex -lt 0) {
            $replaced = $false
            for ($i = 0; $i -lt $lines.Count; $i++) {
                if ($lines[$i] -match '(?i)^\s*;\s*zend_extension\s*=\s*"?[^"]*opcache[^"]*"?\s*$') {
                    $lines[$i] = "zend_extension=php_opcache.dll"
                    $replaced = $true
                    break
                }
            }
            if (-not $replaced) { $lines.Add("zend_extension=php_opcache.dll") }
            Set-Content -LiteralPath $iniPath -Value $lines -Encoding ASCII
        }
    }

    if (-not $SkipSqlsrv) {
        if ($SqlsrvVersion -eq "latest") {
            $release = Invoke-RestMethod -Uri "https://api.github.com/repos/microsoft/msphpsql/releases/latest" -Headers @{ "User-Agent" = "php-setup-script" } -UseBasicParsing -TimeoutSec 120
            $SqlsrvVersion = $release.tag_name.TrimStart("v")
        }

        $driverAsset = "Windows_${SqlsrvVersion}RTW.zip"
        $driverUrl = "https://github.com/microsoft/msphpsql/releases/download/v$SqlsrvVersion/$driverAsset"
        $driverZip = Join-Path $work $driverAsset

        Write-Step "Downloading Microsoft Drivers for PHP for SQL Server v$SqlsrvVersion"
        Save-Url -Url $driverUrl -OutFile $driverZip

        $driverDir = Join-Path $work "sqlsrv"
        Expand-Archive -LiteralPath $driverZip -DestinationPath $driverDir -Force

        $tag = ($build.Version -split "\.")[0..1] -join ""
        $suffix = "${tag}_${TsLabel}_$Arch"
        $sqlsrvName = "php_sqlsrv_$suffix.dll"
        $pdoName = "php_pdo_sqlsrv_$suffix.dll"

        $sqlsrvFile = Get-ChildItem -LiteralPath $driverDir -Recurse -Filter $sqlsrvName | Select-Object -First 1
        $pdoFile = Get-ChildItem -LiteralPath $driverDir -Recurse -Filter $pdoName | Select-Object -First 1

        if (-not $sqlsrvFile -or -not $pdoFile) {
            $available = Get-ChildItem -LiteralPath $driverDir -Recurse -Filter "php_*sqlsrv_*.dll" |
                Select-Object -ExpandProperty Name -Unique | Sort-Object
            throw "No SQL Server driver DLL for PHP $($build.Version) ($TsLabel, $Arch). Available: $($available -join ', ')"
        }

        Write-Step "Installing SQL Server extensions ($sqlsrvName, $pdoName)"
        Copy-Item -LiteralPath $sqlsrvFile.FullName -Destination (Join-Path $extDir $sqlsrvName) -Force
        Copy-Item -LiteralPath $pdoFile.FullName -Destination (Join-Path $extDir $pdoName) -Force
        Enable-IniExtension -Path $iniPath -Name $sqlsrvName
        Enable-IniExtension -Path $iniPath -Name $pdoName
    }

    if (-not $SkipComposer) {
        $composerPhar = Join-Path $InstallPath "composer.phar"
        if ($Force -or -not (Test-Path $composerPhar)) {
            $composerUrl = "https://getcomposer.org/download/latest-stable/composer.phar"
            Write-Step "Installing Composer"
            Save-Url -Url $composerUrl -OutFile $composerPhar
            $composerSha = (Invoke-WebRequest -Uri "$($composerUrl).sha256" -UseBasicParsing -TimeoutSec 120).Content.Trim().Split()[0].ToLower()
            $composerActual = (Get-FileHash -LiteralPath $composerPhar -Algorithm SHA256).Hash.ToLower()
            if ($composerActual -ne $composerSha) { throw "Composer SHA256 mismatch." }
            Write-Host "    Composer checksum OK"
        }

        $composerBat = Join-Path $InstallPath "composer.bat"
        if ($Force -or -not (Test-Path $composerBat)) {
            if (Test-Path $composerBat) {
                $backup = "$composerBat.bak-" + (Get-Date -Format "yyyyMMddHHmmss")
                Copy-Item -LiteralPath $composerBat -Destination $backup
            }
            $bat = '@echo off' + "`r`n" + '"%~dp0php.exe" "%~dp0composer.phar" %*' + "`r`n"
            Set-Content -LiteralPath $composerBat -Value $bat -Encoding ASCII
            Write-Host "    Created Composer wrapper at $composerBat"
        }
    }

    if ($PathScope -ne "None") {
        Write-Step "Adding $InstallPath to the $PathScope PATH"
        $target = if ($PathScope -eq "Machine") { [EnvironmentVariableTarget]::Machine } else { [EnvironmentVariableTarget]::User }
        $current = [Environment]::GetEnvironmentVariable("Path", $target)
        $parts = @($current -split ";" | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
        $normalized = $InstallPath.TrimEnd("\")
        $already = $parts | Where-Object { $_.TrimEnd("\") -ieq $normalized }
        if (-not $already) {
            [Environment]::SetEnvironmentVariable("Path", ((@($normalized) + $parts) -join ";"), $target)
            Write-Host "    Added to $PathScope PATH"
        } else {
            Write-Host "    Already present in $PathScope PATH"
        }
        $env:Path = $normalized + ";" + $env:Path
    }

    Write-Step "Verifying installation"
    $phpExe = Join-Path $InstallPath "php.exe"
    if (-not (Test-Path $phpExe)) { throw "php.exe not found at $phpExe" }

    & $phpExe -v
    $loadedText = (& $phpExe -m) -join "`n"

    if (-not $SkipSqlsrv) {
        if ($loadedText -match "(?m)^sqlsrv\s*$") { Write-Host "    sqlsrv loaded" } else { Write-Warning "sqlsrv did not load. Check php.ini and the ext folder." }
        if ($loadedText -match "(?m)^pdo_sqlsrv\s*$") { Write-Host "    pdo_sqlsrv loaded" } else { Write-Warning "pdo_sqlsrv did not load. Check php.ini and the ext folder." }
    }

    if (-not $SkipComposer) {
        $composerVersion = & $phpExe $composerPhar --version 2>&1
        foreach ($line in $composerVersion) { Write-Host "    $line" }
    }

    Write-Host ""
    Write-Host "PHP $($build.Version) installed at $InstallPath" -ForegroundColor Green
    if (-not $SkipComposer) { Write-Host "Composer wrapper: $InstallPath\composer.bat" }
    Write-Host "Open a new terminal (and restart Apache) to pick up the PATH change."
} finally {
    Remove-Item -LiteralPath $work -Recurse -Force -ErrorAction SilentlyContinue
}
