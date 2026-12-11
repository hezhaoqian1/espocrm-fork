<#
.SYNOPSIS
    Installs dependencies, builds frontend assets, resets the target MariaDB schema,
    runs EspoCRM installation, and executes rebuild.php.
#>
[CmdletBinding()]
param(
    [switch]$SkipDeps,
    [switch]$WithTestBuild,
    [switch]$KeepDbRunning,
    [string]$Database = '',
    [int]$DbPort = 3306,
    [int]$AppPort = 8080
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'env.ps1')
$paths = Initialize-EspoToolEnv -IncludeGitUnixBin:$WithTestBuild

if (-not (Test-Path -LiteralPath $paths.PhpExe)) {
    throw "PHP not found at '$($paths.PhpExe)'. Run 'dev/win/install-tools.ps1' first."
}
if (-not (Test-Path -LiteralPath $paths.ComposerBat)) {
    throw "Composer not found at '$($paths.ComposerBat)'. Run 'dev/win/install-tools.ps1' first."
}
if ((-not $SkipDeps) -or $WithTestBuild) {
    if (-not (Get-Command npm.cmd -ErrorAction SilentlyContinue)) {
        throw "npm.cmd not found on PATH (expected under '$($paths.NodeDir)')."
    }
    if (-not (Get-Command npx.cmd -ErrorAction SilentlyContinue)) {
        throw "npx.cmd not found on PATH (expected under '$($paths.NodeDir)')."
    }
}

$explicitDbPort = if ($PSBoundParameters.ContainsKey('DbPort')) { $DbPort } else { $null }
$effectiveDbPort = Resolve-EspoDbPort -ExplicitPort $explicitDbPort
Assert-SafeCoreAppPort -Port $AppPort

Push-Location $paths.RepoRoot
try {
    if (-not $SkipDeps) {
        Write-Host '[Setup] Step 1/4: Running composer install...'
        & $paths.ComposerBat install --no-interaction
        if ($LASTEXITCODE -ne 0) {
            throw "composer install failed with exit code $LASTEXITCODE."
        }

        Write-Host '[Setup] Step 2/4: Running npm ci...'
        # Workaround for legacy phantomjs-prebuilt@2.1.16 devDep inside selectize-for-espo on Windows + Node >=20.12
        $shimDir = Join-Path $paths.TmpDir 'npm-shims'
        $phantomShim = Join-Path $shimDir 'phantomjs.exe'
        $prevPath = $env:PATH
        $prevCdSkip = $env:CHROMEDRIVER_SKIP_DOWNLOAD
        $prevPupSkip = $env:PUPPETEER_SKIP_DOWNLOAD
        $prevPupChromSkip = $env:PUPPETEER_SKIP_CHROMIUM_DOWNLOAD
        try {
            $cscExe = 'C:\Windows\Microsoft.NET\Framework64\v4.0.30319\csc.exe'
            if ((Test-Path -LiteralPath $cscExe) -and -not (Test-Path -LiteralPath $phantomShim)) {
                New-Item -ItemType Directory -Path $shimDir -Force | Out-Null
                $csSrc = Join-Path $shimDir 'phantomjs.cs'
                [System.IO.File]::WriteAllText(
                    $csSrc,
                    'public static class P { public static void Main() { System.Console.WriteLine("2.1.1"); } }',
                    [System.Text.Encoding]::ASCII
                )
                $cscOut = & $cscExe /nologo /optimize "/out:$phantomShim" $csSrc 2>&1
                $cscExit = $LASTEXITCODE
                Remove-Item -LiteralPath $csSrc -Force -ErrorAction SilentlyContinue
                if ($cscExit -ne 0) {
                    throw "Failed to compile temporary phantomjs.exe shim (csc exit $cscExit): $($cscOut -join ' ')"
                }
            }
            if (Test-Path -LiteralPath $phantomShim) {
                $env:PATH = "$shimDir;$env:PATH"
            }
            $env:CHROMEDRIVER_SKIP_DOWNLOAD = 'true'
            $env:PUPPETEER_SKIP_DOWNLOAD = 'true'
            $env:PUPPETEER_SKIP_CHROMIUM_DOWNLOAD = 'true'

            & npm.cmd ci --no-audit --no-fund
            if ($LASTEXITCODE -ne 0) {
                throw "npm ci failed with exit code $LASTEXITCODE."
            }
        } finally {
            $env:PATH = $prevPath
            [System.Environment]::SetEnvironmentVariable('CHROMEDRIVER_SKIP_DOWNLOAD', $prevCdSkip, 'Process')
            [System.Environment]::SetEnvironmentVariable('PUPPETEER_SKIP_DOWNLOAD', $prevPupSkip, 'Process')
            [System.Environment]::SetEnvironmentVariable('PUPPETEER_SKIP_CHROMIUM_DOWNLOAD', $prevPupChromSkip, 'Process')
        }

        if (-not $WithTestBuild) {
            Write-Host '[Setup] Step 3/4: Building frontend assets (npx grunt internal)...'
            & npx.cmd grunt internal
            if ($LASTEXITCODE -ne 0) {
                throw "npx grunt internal failed with exit code $LASTEXITCODE."
            }
        }
    } else {
        Write-Host '[Setup] Skipping composer/npm/grunt (-SkipDeps).'
    }

    if ($WithTestBuild) {
        Write-Host '[Setup] Building frontend + integration test package (npx grunt offline-test)...'
        & npx.cmd grunt offline-test
        if ($LASTEXITCODE -ne 0) {
            throw "npx grunt offline-test failed with exit code $LASTEXITCODE."
        }
    }

    Write-Host '[Setup] Step 4/4: Initializing MariaDB & installing EspoCRM...'
    $wasDbListening = $false
    $probe = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $probe.BeginConnect('127.0.0.1', $effectiveDbPort, $null, $null)
        if ($iar.AsyncWaitHandle.WaitOne(400)) {
            $probe.EndConnect($iar)
            $wasDbListening = $true
        }
    } catch {
        $wasDbListening = $false
    } finally {
        $probe.Dispose()
    }

    $startedDbHere = $false
    try {
        & (Join-Path $PSScriptRoot 'db.ps1') -Action init -Port $effectiveDbPort
        if (-not $wasDbListening) {
            $startedDbHere = $true
        }

        $creds = Get-EspoDevCredentials -RequireAdmin
        $targetDb = if ($Database) { $Database } else { $creds.DbName }
        Assert-SqlIdentifier -Name $targetDb

        & (Join-Path $PSScriptRoot 'db.ps1') -Action reset-db -Database $targetDb -Port $effectiveDbPort

        # Clean previous local runtime config/cache so installation starts from a clean state
        foreach ($staleFile in @(
            (Join-Path $paths.RepoRoot 'data\config.php'),
            (Join-Path $paths.RepoRoot 'data\config-internal.php'),
            (Join-Path $paths.RepoRoot 'data\state.php'),
            (Join-Path $paths.RepoRoot 'install\config.php')
        )) {
            if (Test-Path -LiteralPath $staleFile) {
                Remove-Item -LiteralPath $staleFile -Force
            }
        }

        $cacheDir = Join-Path $paths.RepoRoot 'data\cache'
        if (Test-Path -LiteralPath $cacheDir) {
            Get-ChildItem -LiteralPath $cacheDir -Force | Remove-Item -Recurse -Force
        }

        # Pass credentials via child-process environment only (never via CLI args)
        $prevEnv = @{
            ESPO_DB_HOST        = $env:ESPO_DB_HOST
            ESPO_DB_PORT        = $env:ESPO_DB_PORT
            ESPO_DB_NAME        = $env:ESPO_DB_NAME
            ESPO_DB_USER        = $env:ESPO_DB_USER
            ESPO_DB_PASSWORD    = $env:ESPO_DB_PASSWORD
            ESPO_ADMIN_USER     = $env:ESPO_ADMIN_USER
            ESPO_ADMIN_PASSWORD = $env:ESPO_ADMIN_PASSWORD
            ESPO_SITE_URL       = $env:ESPO_SITE_URL
        }

        try {
            $env:ESPO_DB_HOST = $creds.DbHost
            $env:ESPO_DB_PORT = [string]$effectiveDbPort
            $env:ESPO_DB_NAME = $targetDb
            $env:ESPO_DB_USER = $creds.DbUser
            $env:ESPO_DB_PASSWORD = $creds.DbPassword
            $env:ESPO_ADMIN_USER = $creds.AdminUser
            $env:ESPO_ADMIN_PASSWORD = $creds.AdminPassword
            $env:ESPO_SITE_URL = "http://127.0.0.1:$AppPort"

            & $paths.PhpExe (Join-Path $PSScriptRoot 'install-app.php')
            if ($LASTEXITCODE -ne 0) {
                throw "EspoCRM installation failed with exit code $LASTEXITCODE."
            }
        } finally {
            foreach ($k in $prevEnv.Keys) {
                [System.Environment]::SetEnvironmentVariable($k, $prevEnv[$k], 'Process')
            }
        }

        Write-Host '[Setup] Running php rebuild.php...'
        & $paths.PhpExe (Join-Path $paths.RepoRoot 'rebuild.php')
        if ($LASTEXITCODE -ne 0) {
            throw "rebuild.php failed with exit code $LASTEXITCODE."
        }

        Write-Host "[Setup] Ready! Database '$targetDb' installed for http://127.0.0.1:$AppPort"
        Write-Host "[Setup] Credentials file: $($creds.CredentialsFile) (admin user: $($creds.AdminUser))"
    } finally {
        if ($startedDbHere -and -not $KeepDbRunning) {
            & (Join-Path $PSScriptRoot 'db.ps1') -Action stop -Port $effectiveDbPort
        }
    }
} finally {
    Pop-Location
}
