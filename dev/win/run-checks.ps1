<#
.SYNOPSIS
    Runs official EspoCRM verification checks sequentially (one heavy task at a time):
    repo-wide php -l, PHPStan (level 8), PHPUnit unit suite, optional PHPUnit integration suite, and tsc --noEmit.
#>
[CmdletBinding()]
param(
    [switch]$IncludeIntegration,
    [switch]$RebuildTestBuild,
    [switch]$AllowStaleBuild,
    [switch]$KeepDbRunning,
    [switch]$SkipLint,
    [switch]$SkipPhpstan,
    [switch]$SkipUnit,
    [switch]$SkipTsc,
    [string[]]$IntegrationPaths = @('tests/integration'),
    [string]$TestDatabase = '',
    [int]$DbPort = 3306
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'env.ps1')
$paths = Initialize-EspoToolEnv -IncludeGitUnixBin:$IncludeIntegration

if (-not (Test-Path -LiteralPath $paths.PhpExe)) {
    throw "PHP not found at '$($paths.PhpExe)'. Run 'dev/win/install-tools.ps1' first."
}

$hasExplicitDbPort = $PSBoundParameters.ContainsKey('DbPort')
if ($hasExplicitDbPort) {
    Assert-SafeCoreDbPort -Port $DbPort
}

$results = [System.Collections.Generic.List[object]]::new()
$anyFailed = $false

function Invoke-CheckStep {
    param(
        [Parameter(Mandatory)][string]$Name,
        [Parameter(Mandatory)][scriptblock]$Body
    )

    Write-Host ''
    Write-Host "============================================================"
    Write-Host "[Check] $Name"
    Write-Host "============================================================"
    $sw = [System.Diagnostics.Stopwatch]::StartNew()
    $status = 'PASS'

    try {
        & $Body
    } catch {
        $status = 'FAIL'
        $script:anyFailed = $true
        Write-Host "[Check] $Name FAILED: $_" -ForegroundColor Red
    } finally {
        $sw.Stop()
    }

    $results.Add([pscustomobject]@{
        Check    = $Name
        Status   = $status
        Duration = [Math]::Round($sw.Elapsed.TotalSeconds, 2)
    })
}

Push-Location $paths.RepoRoot
try {
    if (-not $SkipLint) {
        Invoke-CheckStep -Name 'PHP Syntax (php -l, full repo)' -Body {
            $phpFiles = @(Get-ChildItem -LiteralPath $paths.RepoRoot -Recurse -Filter '*.php' -File | Where-Object {
                $rel = $_.FullName.Substring($paths.RepoRoot.Length + 1)
                $rel -notmatch '^(vendor|build|node_modules|data)\\' `
                    -and $rel -notmatch '^tests\\unit\\testData\\cache\\' `
                    -and $rel -notmatch '^(install|tests\\integration)\\config\.php$'
            })

            Write-Host "Scanning $($phpFiles.Count) PHP files (concurrency = 2)..."
            $phpExeLocal = $paths.PhpExe
            $failures = $phpFiles | ForEach-Object -ThrottleLimit 2 -Parallel {
                $out = & $using:phpExeLocal -l $_.FullName 2>&1
                if ($LASTEXITCODE -ne 0) {
                    "$($_.FullName): $($out -join ' ')"
                }
            }

            $failureList = @($failures | Where-Object { $_ })
            if ($failureList.Count -gt 0) {
                $failureList | ForEach-Object { Write-Host $_ }
                throw "$($failureList.Count) PHP file(s) failed syntax check."
            }
            Write-Host "All $($phpFiles.Count) PHP files passed php -l with 0 errors."
        }
    }

    if (-not $SkipPhpstan) {
        Invoke-CheckStep -Name 'PHPStan (Level 8)' -Body {
            & $paths.PhpExe -d memory_limit=1G (Join-Path $paths.RepoRoot 'vendor\bin\phpstan') analyse --no-progress
            if ($LASTEXITCODE -ne 0) {
                throw "PHPStan exited with code $LASTEXITCODE."
            }
        }
    }

    if (-not $SkipUnit) {
        Invoke-CheckStep -Name 'PHPUnit Unit Suite' -Body {
            & $paths.PhpExe (Join-Path $paths.RepoRoot 'vendor\bin\phpunit') tests/unit
            if ($LASTEXITCODE -ne 0) {
                throw "PHPUnit unit suite exited with code $LASTEXITCODE."
            }
        }
    }

    if ($IncludeIntegration) {
        Invoke-CheckStep -Name 'PHPUnit Integration Suite' -Body {
            $buildRoot = Join-Path $paths.RepoRoot 'build'
            $builtDirs = @(Get-ChildItem -LiteralPath $buildRoot -Directory -Filter 'EspoCRM-*' -ErrorAction SilentlyContinue | Sort-Object LastWriteTimeUtc -Descending)

            $needsRebuild = $false
            $staleReason = ''

            if ($builtDirs.Count -eq 0) {
                $needsRebuild = $true
                $staleReason = "No built package found in 'build/EspoCRM-*'."
            } else {
                $latestBuild = $builtDirs[0]
                $buildTimes = @($latestBuild.LastWriteTimeUtc, $latestBuild.CreationTimeUtc)
                foreach ($child in @(Get-ChildItem -LiteralPath $latestBuild.FullName -ErrorAction SilentlyContinue)) {
                    $buildTimes += $child.LastWriteTimeUtc
                }
                $buildStampUtc = ($buildTimes | Measure-Object -Maximum).Maximum

                $sourceRoots = @(
                    (Join-Path $paths.RepoRoot 'application'),
                    (Join-Path $paths.RepoRoot 'public'),
                    (Join-Path $paths.RepoRoot 'install'),
                    (Join-Path $paths.RepoRoot 'schema'),
                    (Join-Path $paths.RepoRoot 'bootstrap.php'),
                    (Join-Path $paths.RepoRoot 'composer.lock')
                )

                $newestSourceFile = $null
                foreach ($src in $sourceRoots) {
                    if (-not (Test-Path -LiteralPath $src)) {
                        continue
                    }
                    $item = Get-Item -LiteralPath $src
                    $candidates = if ($item.PSIsContainer) {
                        Get-ChildItem -LiteralPath $src -Recurse -File -ErrorAction SilentlyContinue | Where-Object {
                            $_.FullName -ne (Join-Path $paths.RepoRoot 'install\config.php')
                        }
                    } else {
                        @($item)
                    }
                    foreach ($c in $candidates) {
                        if ($null -eq $newestSourceFile -or $c.LastWriteTimeUtc -gt $newestSourceFile.LastWriteTimeUtc) {
                            $newestSourceFile = $c
                        }
                    }
                }

                if ($null -ne $newestSourceFile -and $newestSourceFile.LastWriteTimeUtc -gt $buildStampUtc) {
                    $needsRebuild = $true
                    $relSrc = $newestSourceFile.FullName.Substring($paths.RepoRoot.Length + 1)
                    $staleReason = "Build snapshot '$($latestBuild.Name)' ($($buildStampUtc.ToString('u'))) is older than '$relSrc' ($($newestSourceFile.LastWriteTimeUtc.ToString('u')))."
                }
            }

            if ($needsRebuild) {
                if ($RebuildTestBuild) {
                    Write-Host "[Check] $staleReason Rebuilding via 'npx grunt offline-test'..."
                    & npx.cmd grunt offline-test
                    if ($LASTEXITCODE -ne 0) {
                        throw "npx grunt offline-test failed with exit code $LASTEXITCODE."
                    }
                } elseif ($AllowStaleBuild -and $builtDirs.Count -gt 0) {
                    Write-Warning "[Check] Proceeding with stale integration build (-AllowStaleBuild): $staleReason"
                } else {
                    throw "$staleReason Pass -RebuildTestBuild (or run 'npx grunt offline-test') so Tester.php loads fresh metadata/hooks/templates, or pass -AllowStaleBuild if only Composer-autoloaded PHP classes changed."
                }
            }

            $creds = Get-EspoDevCredentials
            $explicitDbPort = if ($hasExplicitDbPort) { $DbPort } else { $null }
            $effectiveDbPort = Resolve-EspoDbPort -ExplicitPort $explicitDbPort

            $targetTestDb = if ($TestDatabase) { $TestDatabase } else { $creds.DbTestName }
            Assert-SqlIdentifier -Name $targetTestDb

            $protectedTestDbs = @($creds.DbName, 'espocrm_qa', 'espocrm_qa_test', 'mysql', 'information_schema', 'performance_schema', 'sys')
            if ($protectedTestDbs -contains $targetTestDb) {
                throw "Refusing to use protected database '$targetTestDb' as -TestDatabase."
            }

            $wasDbListening = $false
            $probe = New-Object System.Net.Sockets.TcpClient
            try {
                $iar = $probe.BeginConnect($creds.DbHost, $effectiveDbPort, $null, $null)
                if ($iar.AsyncWaitHandle.WaitOne(400)) {
                    $probe.EndConnect($iar)
                    $wasDbListening = $true
                }
            } catch {
                $wasDbListening = $false
            } finally {
                $probe.Dispose()
            }

            $prevTestEnv = @{
                TEST_DATABASE_PLATFORM = $env:TEST_DATABASE_PLATFORM
                TEST_DATABASE_CHARSET  = $env:TEST_DATABASE_CHARSET
                TEST_DATABASE_HOST     = $env:TEST_DATABASE_HOST
                TEST_DATABASE_PORT     = $env:TEST_DATABASE_PORT
                TEST_DATABASE_NAME     = $env:TEST_DATABASE_NAME
                TEST_DATABASE_USER     = $env:TEST_DATABASE_USER
                TEST_DATABASE_PASSWORD = $env:TEST_DATABASE_PASSWORD
            }

            $integrationConfigPath = Join-Path $paths.RepoRoot 'tests\integration\config.php'
            $startedDbHere = $false

            try {
                if (-not $wasDbListening) {
                    & (Join-Path $PSScriptRoot 'db.ps1') -Action start -Port $effectiveDbPort
                    $startedDbHere = $true
                }

                if ($TestDatabase -and $targetTestDb -ne $creds.DbTestName) {
                    & (Join-Path $PSScriptRoot 'db.ps1') -Action reset-db -Database $targetTestDb -Port $effectiveDbPort
                }

                if (Test-Path -LiteralPath $integrationConfigPath) {
                    Remove-Item -LiteralPath $integrationConfigPath -Force
                }

                $env:TEST_DATABASE_PLATFORM = 'Mysql'
                $env:TEST_DATABASE_CHARSET = 'utf8mb4'
                $env:TEST_DATABASE_HOST = $creds.DbHost
                $env:TEST_DATABASE_PORT = [string]$effectiveDbPort
                $env:TEST_DATABASE_NAME = $targetTestDb
                $env:TEST_DATABASE_USER = $creds.DbUser
                $env:TEST_DATABASE_PASSWORD = $creds.DbPassword

                & $paths.PhpExe (Join-Path $paths.RepoRoot 'vendor\bin\phpunit') @IntegrationPaths
                if ($LASTEXITCODE -ne 0) {
                    throw "PHPUnit integration suite exited with code $LASTEXITCODE."
                }
            } finally {
                Remove-Item -LiteralPath $integrationConfigPath -Force -ErrorAction SilentlyContinue
                foreach ($k in $prevTestEnv.Keys) {
                    [System.Environment]::SetEnvironmentVariable($k, $prevTestEnv[$k], 'Process')
                }
                if ($startedDbHere -and -not $KeepDbRunning) {
                    & (Join-Path $PSScriptRoot 'db.ps1') -Action stop -Port $effectiveDbPort
                }
            }
        }
    }

    if (-not $SkipTsc) {
        Invoke-CheckStep -Name 'TypeScript Check (tsc --noEmit)' -Body {
            $tscBin = Join-Path $paths.RepoRoot 'node_modules\.bin\tsc.cmd'
            if (Test-Path -LiteralPath $tscBin) {
                & $tscBin --noEmit
            } else {
                & npx.cmd tsc --noEmit
            }
            if ($LASTEXITCODE -ne 0) {
                throw "tsc --noEmit exited with code $LASTEXITCODE."
            }
            Write-Host 'tsc --noEmit passed with 0 errors.'
        }
    }
} finally {
    Pop-Location
}

Write-Host ''
Write-Host '=== Verification Summary ==='
$results | Format-Table -AutoSize

if ($anyFailed) {
    exit 1
}
