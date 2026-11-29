#Requires -Version 7.3
[CmdletBinding()]
param(
    [string]$OutputJson = '',
    [string[]]$Only = @(),
    [string]$TargetRef = '',
    [switch]$ExpectAllReproduced,
    [switch]$ExpectAllFixed,
    [switch]$UseExistingDb,
    [switch]$SkipBuild,
    [switch]$RebuildPackage,
    [string]$DbHost = '127.0.0.1',
    [int]$DbPort = 3307,
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [string]$DbName = 'espocrm_qa_repro',
    [string]$PhpBin = '',
    [string]$ComposerBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ($ExpectAllReproduced -and $ExpectAllFixed) {
    throw 'Cannot combine -ExpectAllReproduced and -ExpectAllFixed.'
}
if ($SkipBuild -and $RebuildPackage) {
    throw 'Cannot combine -SkipBuild and -RebuildPackage.'
}
if ($DbName -notmatch '^[A-Za-z0-9_]+$') {
    throw "Unsafe database name '$DbName'. Only [A-Za-z0-9_] characters are allowed."
}
if (-not $UseExistingDb -and $DbHost -ne '127.0.0.1') {
    throw "Isolated QA MariaDB binds 127.0.0.1; pass -UseExistingDb to target DbHost='$DbHost'."
}

$knownBugIds = @(
    'BUG-01-timezone-allday-date-filter',
    'BUG-02-workingtime-coupled-double-bug',
    'BUG-03-email-2fa-final-attempt-off-by-one',
    'BUG-04-email-sent-folder-group-trash-column',
    'BUG-05-targetlist-cancel-optout-wrong-hook-name',
    'BUG-06-import-acl-bypass',
    'BUG-07-import-service-revert-delete-acl',
    'BUG-08-export-job-deactivated-user-acl',
    'BUG-09-account-delete-contact-dangling-fk',
    'BUG-10-authtoken-control-and-vs-or',
    'BUG-11-queue-dedup-wipes-all-pending',
    'BUG-12-massaction-idle-bypass-and-inactive-user',
    'BUG-13-team-delete-restore-stale-acl-cache',
    'BUG-14-user-delete-restore-2fa-wiped'
)

$requestedIds = [System.Collections.Generic.List[string]]::new()
$seenRequestedIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
foreach ($rawEntry in @($Only)) {
    if ([string]::IsNullOrWhiteSpace($rawEntry)) {
        continue
    }
    foreach ($token in ($rawEntry -split ',')) {
        $trimmed = $token.Trim()
        if ([string]::IsNullOrWhiteSpace($trimmed)) {
            continue
        }
        if ($trimmed -notin $knownBugIds) {
            throw "Unknown bug ID '$trimmed' in -Only. Available: $($knownBugIds -join ', ')"
        }
        if ($seenRequestedIds.Add($trimmed)) {
            $requestedIds.Add($trimmed)
        }
    }
}
if ($Only.Count -gt 0 -and $requestedIds.Count -eq 0) {
    throw "Empty -Only filter. Available: $($knownBugIds -join ', ')"
}

$resolvedOutputJson = ''
if (-not [string]::IsNullOrWhiteSpace($OutputJson)) {
    $resolvedOutputJson = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputJson)
}

. (Join-Path $PSScriptRoot 'common.ps1')

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults
$verifyScript = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'

if (-not (Test-Path -LiteralPath $verifyScript -PathType Leaf)) {
    throw "Reproduction runner not found at '$verifyScript'."
}

$toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -ComposerBin $ComposerBin -MariaDbBinDir $MariaDbBinDir
if (-not $toolchain.PhpBin) {
    throw 'PHP executable not found. Run scripts/qa/check-env.ps1 for details.'
}
if (-not $toolchain.MariaDbClient -or (-not $UseExistingDb -and -not $toolchain.MariaDbDaemon)) {
    throw 'MariaDB binaries not found. Run scripts/qa/check-env.ps1 for details.'
}

$vendorAutoload = Join-Path $repoRoot 'vendor\autoload.php'
if (-not (Test-Path -LiteralPath $vendorAutoload -PathType Leaf)) {
    throw "vendor/autoload.php not found at '$vendorAutoload'. Run composer install first."
}

$espoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
$packageDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
$reproInstallDir = Join-Path $repoRoot 'build\repro-live'

$envKeysToSave = @(
    'ESPO_QA_DB_PASSWORD',
    'ESPO_QA_ADMIN_PASSWORD',
    'MYSQL_PWD'
)
$savedEnv = @{}
foreach ($k in $envKeysToSave) {
    $savedEnv[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
}

$mariaDbHandle = $null
$exitCode = 1
$stopwatch = [System.Diagnostics.Stopwatch]::StartNew()

function Test-QaApplicationNewerThanPackage {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [Parameter(Mandatory = $true)][string]$PackageDirPath
    )

    $pkgAppDir = Join-Path $PackageDirPath 'application'
    $requiredFiles = @(
        'bootstrap.php',
        'vendor\autoload.php',
        'install\core\Installer.php',
        'application\Espo\Resources\defaults\config.php'
    )
    if (-not (Test-Path -LiteralPath $pkgAppDir -PathType Container)) {
        return $true
    }
    foreach ($rel in $requiredFiles) {
        if (-not (Test-Path -LiteralPath (Join-Path $PackageDirPath $rel) -PathType Leaf)) {
            return $true
        }
    }

    $pkgStamp = (Get-Item -LiteralPath $pkgAppDir).LastWriteTimeUtc
    foreach ($srcRel in @('application', 'install')) {
        $srcDir = Join-Path $RepoRootPath $srcRel
        if (-not (Test-Path -LiteralPath $srcDir -PathType Container)) {
            continue
        }

        $newer = Get-ChildItem -LiteralPath $srcDir -Recurse -File -ErrorAction SilentlyContinue |
            Where-Object { $_.LastWriteTimeUtc -gt $pkgStamp } |
            Select-Object -First 1

        if ($null -ne $newer) {
            return $true
        }
    }

    return $false
}

function Get-QaGitHeadShort {
    param([string]$RepoRootPath)

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $sha = ((& git -C $RepoRootPath rev-parse --short HEAD 2>$null) -join '').Trim()
        if ($LASTEXITCODE -eq 0 -and -not [string]::IsNullOrWhiteSpace($sha)) {
            return $sha
        }
    }
    catch {
        # Ignore if git is unavailable.
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    return 'unknown'
}

try {
    $gitHead = Get-QaGitHeadShort -RepoRootPath $repoRoot
    Write-Host "=== EspoCRM Live-HEAD Bug Reproduction Suite (version=$espoVersion, HEAD=$gitHead) ===" -ForegroundColor Cyan

    # 1. Start isolated MariaDB (or verify existing)
    if ($UseExistingDb) {
        $ping = Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT 1;' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw
        if ((@($ping) -join '').Trim() -ne '1') {
            throw "Existing MariaDB check failed on ${DbHost}:$DbPort."
        }
        Write-Host "[DB] Using existing MariaDB on ${DbHost}:$DbPort." -ForegroundColor Green
    }
    else {
        Write-Host "[DB] Starting isolated QA MariaDB on 127.0.0.1:$DbPort..." -ForegroundColor Cyan
        $mariaDbHandle = Start-QaMariaDb `
            -Toolchain $toolchain `
            -Port $DbPort `
            -DataDir $defaults.MariaDbDataDir `
            -TmpDir $defaults.MariaDbTmpDir `
            -DbUser $DbUser `
            -DbPassword $DbPassword
        Write-Host "[DB] Started isolated MariaDB (PID=$($mariaDbHandle.Pid), 127.0.0.1:$DbPort)." -ForegroundColor Green
    }

    $mariaDbVersion = (@(Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT VERSION();' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw) -join '').Trim()
    Write-Host "[DB] Connected MariaDB version: $mariaDbVersion" -ForegroundColor DarkGray

    # 2. Ensure build/EspoCRM-<version> exists (or build / sync if stale)
    $packageExists = (Test-Path -LiteralPath $packageDir -PathType Container) `
        -and (Test-Path -LiteralPath (Join-Path $packageDir 'bootstrap.php') -PathType Leaf) `
        -and (Test-Path -LiteralPath (Join-Path $packageDir 'vendor\autoload.php') -PathType Leaf) `
        -and (Test-Path -LiteralPath (Join-Path $packageDir 'install\core\Installer.php') -PathType Leaf) `
        -and (Test-Path -LiteralPath (Join-Path $packageDir 'application\Espo\Resources\defaults\config.php') -PathType Leaf)
    if ($RebuildPackage) {
        Write-Host "[BUILD] Rebuilding clean package build/EspoCRM-$espoVersion (-RebuildPackage)..." -ForegroundColor Cyan
        Build-QaEspoPackage -RepoRoot $repoRoot -DestinationDir $packageDir -Force | Out-Null
    }
    elseif (-not $packageExists) {
        if ($SkipBuild) {
            throw "Build package not found at '$packageDir' and -SkipBuild was specified."
        }
        Write-Host "[BUILD] Assembling clean package build/EspoCRM-$espoVersion..." -ForegroundColor Cyan
        Build-QaEspoPackage -RepoRoot $repoRoot -DestinationDir $packageDir -Force | Out-Null
    }
    elseif ($SkipBuild) {
        Write-Host "[BUILD] Reusing existing package at $packageDir (-SkipBuild)." -ForegroundColor Yellow
    }
    elseif (Test-QaApplicationNewerThanPackage -RepoRootPath $repoRoot -PackageDirPath $packageDir) {
        Write-Host "[BUILD] Detected newer files under application/ or install/ — syncing build/EspoCRM-$espoVersion..." -ForegroundColor Cyan
        Build-QaEspoPackage -RepoRoot $repoRoot -DestinationDir $packageDir | Out-Null
    }
    else {
        Write-Host "[BUILD] Reusing up-to-date package at $packageDir." -ForegroundColor Green
    }

    # 3. Reset fresh reproduction database & prepare isolated install directory build/repro-live
    Write-Host "[SETUP] Resetting database '$DbName' and mirroring package to build/repro-live..." -ForegroundColor Cyan
    Reset-QaDatabase -Toolchain $toolchain -DatabaseName $DbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword

    if (Test-Path -LiteralPath $reproInstallDir) {
        Remove-QaDirectorySafe -Path $reproInstallDir
    }
    Invoke-QaRobocopy -SourceDir $packageDir -DestinationDir $reproInstallDir -Mirror

    # Optional: overlay a target git commit (e.g., crm-core's b3c895a663) onto build/repro-live without mutating repo
    $resolvedTargetSha = ''
    if (-not [string]::IsNullOrWhiteSpace($TargetRef)) {
        $prevNativeGit = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $headFull = ((& git -C $repoRoot rev-parse --verify 'HEAD^{commit}' 2>&1) -join '').Trim()
            if ($LASTEXITCODE -ne 0) { throw "Failed to resolve HEAD: $headFull" }
            $targetFull = ((& git -C $repoRoot rev-parse --verify "${TargetRef}^{commit}" 2>&1) -join '').Trim()
            if ($LASTEXITCODE -ne 0) { throw "Failed to resolve -TargetRef '$TargetRef': $targetFull" }
            $resolvedTargetSha = $targetFull.Substring(0, 10)
            if ($targetFull -ne $headFull) {
                $diffLines = @(& git -C $repoRoot -c core.quotepath=false diff --name-status --no-renames $headFull $targetFull -- application/ install/ 2>&1)
                if ($LASTEXITCODE -ne 0) { throw "git diff failed for -TargetRef '$TargetRef': $($diffLines -join ' ')" }
                $overlaid = 0
                foreach ($dl in $diffLines) {
                    if ([string]::IsNullOrWhiteSpace($dl)) { continue }
                    $parts = $dl -split "`t", 2
                    if ($parts.Count -lt 2) { continue }
                    $st = $parts[0].Trim().Substring(0, 1).ToUpperInvariant()
                    $relPath = $parts[1].Trim()
                    $destFile = Join-Path $reproInstallDir ($relPath -replace '/', '\')
                    if ($st -eq 'D') {
                        if (Test-Path -LiteralPath $destFile -PathType Leaf) {
                            Remove-Item -LiteralPath $destFile -Force
                            $overlaid++
                        }
                    }
                    else {
                        $destParent = Split-Path -Parent $destFile
                        if (-not [string]::IsNullOrWhiteSpace($destParent)) {
                            New-Item -ItemType Directory -Path $destParent -Force | Out-Null
                        }
                        $psi = [System.Diagnostics.ProcessStartInfo]::new()
                        $psi.FileName = 'git'
                        $psi.WorkingDirectory = $repoRoot
                        $psi.UseShellExecute = $false
                        $psi.RedirectStandardOutput = $true
                        $psi.RedirectStandardError = $true
                        $psi.CreateNoWindow = $true
                        $psi.ArgumentList.Add('show')
                        $psi.ArgumentList.Add("${targetFull}:${relPath}")
                        $p = [System.Diagnostics.Process]::new()
                        $p.StartInfo = $psi
                        try {
                            [void]$p.Start()
                            $errTask = $p.StandardError.ReadToEndAsync()
                            $fs = [System.IO.File]::Create($destFile)
                            try { $p.StandardOutput.BaseStream.CopyTo($fs) } finally { $fs.Dispose() }
                            $p.WaitForExit()
                            $errMsg = $errTask.GetAwaiter().GetResult()
                            if ($p.ExitCode -ne 0) { throw "git show '${targetFull}:${relPath}' failed: $errMsg" }
                        }
                        finally { $p.Dispose() }
                        if ($relPath -ieq 'application/Espo/Resources/defaults/config.php') {
                            $cfgText = [System.IO.File]::ReadAllText($destFile, [System.Text.UTF8Encoding]::new($false))
                            $cfgText = $cfgText.Replace('@@version', $espoVersion)
                            [System.IO.File]::WriteAllText($destFile, $cfgText, [System.Text.UTF8Encoding]::new($false))
                        }
                        $overlaid++
                    }
                }
                Write-Host "[OVERLAY] Applied TargetRef '$TargetRef' ($($targetFull.Substring(0, 10))) onto build/repro-live ($overlaid file(s), repo untouched)." -ForegroundColor Cyan
            }
            else {
                Write-Host "[OVERLAY] TargetRef '$TargetRef' matches HEAD ($($headFull.Substring(0, 10)))." -ForegroundColor DarkGray
            }
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNativeGit
        }
    }

    # 4. Run verify-live-bugs.php against real MariaDB & isolated build/repro-live
    $env:ESPO_QA_DB_PASSWORD = $DbPassword
    $env:ESPO_QA_ADMIN_PASSWORD = 'QaRepro123!'

    $phpArgs = [System.Collections.Generic.List[string]]::new()
    $phpArgs.Add('-d')
    $phpArgs.Add('memory_limit=1024M')
    $phpArgs.Add($verifyScript)
    $phpArgs.Add("--target-dir=$reproInstallDir")
    $phpArgs.Add("--db-host=$DbHost")
    $phpArgs.Add("--db-port=$DbPort")
    $phpArgs.Add("--db-name=$DbName")
    $phpArgs.Add("--db-user=$DbUser")
    if ([string]::IsNullOrEmpty($DbPassword)) {
        $phpArgs.Add('--db-password=')
    }
    $phpArgs.Add('--admin-user=admin')
    if ($requestedIds.Count -gt 0) {
        $phpArgs.Add("--only=$($requestedIds -join ',')")
    }

    Write-Host "[RUN] Executing verify-live-bugs.php against ${DbHost}:${DbPort}/${DbName}..." -ForegroundColor Cyan

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $rawOut = @(& $toolchain.PhpBin @phpArgs 2>&1)
        $phpExitCode = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    $stdoutText = (@($rawOut | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
    $stderrText = (@($rawOut | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()

    if (-not [string]::IsNullOrWhiteSpace($stderrText)) {
        Write-Host "[STDERR]`n$stderrText" -ForegroundColor Yellow
    }

    $jsonStart = $stdoutText.IndexOf('{')
    $jsonEnd = $stdoutText.LastIndexOf('}')
    $jsonSlice = if ($jsonStart -ge 0 -and $jsonEnd -ge $jsonStart) {
        $stdoutText.Substring($jsonStart, $jsonEnd - $jsonStart + 1)
    }
    else {
        $stdoutText
    }

    if ([string]::IsNullOrWhiteSpace($jsonSlice)) {
        throw "verify-live-bugs.php produced empty stdout (exit=$phpExitCode):`nSTDERR: $stderrText"
    }

    $report = $null
    try {
        $report = $jsonSlice | ConvertFrom-Json
    }
    catch {
        throw "verify-live-bugs.php produced invalid JSON (exit=$phpExitCode):`nSTDOUT: $stdoutText`nSTDERR: $stderrText"
    }

    if ($null -eq $report -or $report -isnot [PSCustomObject]) {
        throw "verify-live-bugs.php did not produce a JSON object (exit=$phpExitCode):`nSTDOUT: $stdoutText`nSTDERR: $stderrText"
    }

    $resultsList = if ($report.PSObject.Properties['results'] -and $null -ne $report.results) { @($report.results) } else { @() }
    $totalCount = if ($report.PSObject.Properties['summary'] -and $null -ne $report.summary) { [int]$report.summary.total } else { $resultsList.Count }
    $reproducedCount = if ($report.PSObject.Properties['summary'] -and $null -ne $report.summary) { [int]$report.summary.reproduced } else { 0 }
    $fixedCount = if ($report.PSObject.Properties['summary'] -and $null -ne $report.summary) { [int]$report.summary.fixed } else { 0 }
    $errorCount = if ($report.PSObject.Properties['summary'] -and $null -ne $report.summary) { [int]$report.summary.errors } else { 1 }
    $topLevelError = if ($report.PSObject.Properties['error'] -and -not [string]::IsNullOrWhiteSpace([string]$report.error)) { [string]$report.error } else { '' }
    $topLevelException = if ($report.PSObject.Properties['exception'] -and -not [string]::IsNullOrWhiteSpace([string]$report.exception)) { [string]$report.exception } else { '' }
    $topLevelLocation = if ($report.PSObject.Properties['file'] -and $report.PSObject.Properties['line'] -and -not [string]::IsNullOrWhiteSpace([string]$report.file)) {
        "$($report.file):$($report.line)"
    }
    else {
        ''
    }

    if (-not [string]::IsNullOrWhiteSpace($topLevelError)) {
        Write-Host ''
        $errPrefix = if (-not [string]::IsNullOrWhiteSpace($topLevelException)) { "${topLevelException}: " } else { '' }
        $errSuffix = if (-not [string]::IsNullOrWhiteSpace($topLevelLocation)) { " ($topLevelLocation)" } else { '' }
        Write-Host "[PHP ERROR] ${errPrefix}${topLevelError}${errSuffix}" -ForegroundColor Red
    }

    # 5. Print clean summary table & concise per-bug details
    Write-Host ''
    Write-Host 'Summary Table:' -ForegroundColor White
    $colBugWidth = 46
    $colStatusWidth = 12
    $colTimeWidth = 10
    $headerLine = ('{0,-' + $colBugWidth + '} {1,-' + $colStatusWidth + '} {2,' + $colTimeWidth + '}  {3}') -f 'BUG ID', 'STATUS', 'TIME (ms)', 'SOURCE'
    Write-Host $headerLine -ForegroundColor Cyan
    Write-Host ('-' * ($colBugWidth + $colStatusWidth + $colTimeWidth + 40)) -ForegroundColor DarkGray

    foreach ($item in $resultsList) {
        $st = [string]$item.status
        $color = switch ($st) {
            'REPRODUCED' { 'Yellow' }
            'FIXED'      { 'Green' }
            default      { 'Red' }
        }
        $rowLine = ('{0,-' + $colBugWidth + '} {1,-' + $colStatusWidth + '} {2,' + $colTimeWidth + '}  {3}') -f `
            ([string]$item.bugId), $st, ([string]$item.elapsedMs), ([string]$item.sourceFile)
        Write-Host $rowLine -ForegroundColor $color
    }

    Write-Host ''
    Write-Host 'Detailed Findings:' -ForegroundColor White
    foreach ($item in $resultsList) {
        $st = [string]$item.status
        $hdrColor = switch ($st) {
            'REPRODUCED' { 'Yellow' }
            'FIXED'      { 'Green' }
            default      { 'Red' }
        }
        Write-Host "  [$st] $($item.bugId)" -ForegroundColor $hdrColor
        Write-Host "    Expected: $($item.expected)" -ForegroundColor DarkGray
        Write-Host "    Actual:   $($item.actual)" -ForegroundColor Gray
    }

    $expectMode = if ($ExpectAllReproduced) {
        'ExpectAllReproduced'
    }
    elseif ($ExpectAllFixed) {
        'ExpectAllFixed'
    }
    else {
        'ReportOnly'
    }

    $runnerClean = ($phpExitCode -eq 0) -and ($report.PSObject.Properties['ok'] -and [bool]$report.ok) -and ($errorCount -eq 0) -and ($totalCount -gt 0)
    $gatePassed = $runnerClean
    if ($gatePassed -and $ExpectAllReproduced) {
        $gatePassed = ($reproducedCount -eq $totalCount)
    }
    elseif ($gatePassed -and $ExpectAllFixed) {
        $gatePassed = ($fixedCount -eq $totalCount)
    }

    # 6. Write optional JSON output
    if (-not [string]::IsNullOrWhiteSpace($resolvedOutputJson)) {
        $outPayload = [ordered]@{
            ok             = $runnerClean
            gatePassed     = $gatePassed
            expectMode     = $expectMode
            gitHead        = $gitHead
            targetRef      = if (-not [string]::IsNullOrWhiteSpace($TargetRef)) { $TargetRef } else { 'HEAD' }
            targetSha      = if (-not [string]::IsNullOrWhiteSpace($resolvedTargetSha)) { $resolvedTargetSha } else { $gitHead }
            timestamp      = if ($report.PSObject.Properties['timestamp']) { [string]$report.timestamp } else { (Get-Date).ToString('o') }
            espoVersion    = if ($report.PSObject.Properties['espoVersion']) { [string]$report.espoVersion } else { '' }
            phpVersion     = if ($report.PSObject.Properties['phpVersion']) { [string]$report.phpVersion } else { '' }
            mariaDbVersion = $mariaDbVersion
            database       = $DbName
            elapsedMs      = if ($report.PSObject.Properties['elapsedMs']) { [int]$report.elapsedMs } else { 0 }
            wallElapsedMs  = [int][Math]::Round($stopwatch.Elapsed.TotalMilliseconds)
            summary        = [ordered]@{
                total      = $totalCount
                reproduced = $reproducedCount
                fixed      = $fixedCount
                errors     = $errorCount
            }
            results        = @($resultsList)
        }
        if (-not [string]::IsNullOrWhiteSpace($topLevelError)) {
            $outPayload['error'] = $topLevelError
            if (-not [string]::IsNullOrWhiteSpace($topLevelException)) {
                $outPayload['exception'] = $topLevelException
            }
            if (-not [string]::IsNullOrWhiteSpace($topLevelLocation)) {
                $outPayload['errorLocation'] = $topLevelLocation
            }
        }

        $outParent = Split-Path -Parent $resolvedOutputJson
        if (-not [string]::IsNullOrWhiteSpace($outParent)) {
            New-Item -ItemType Directory -Path $outParent -Force | Out-Null
        }
        [System.IO.File]::WriteAllText($resolvedOutputJson, ($outPayload | ConvertTo-Json -Depth 12), [System.Text.UTF8Encoding]::new($false))
        Write-Host ''
        Write-Host "[OUTPUT] JSON report written to: $resolvedOutputJson" -ForegroundColor Cyan
    }

    Write-Host ''
    $verdictColor = if ($gatePassed) { 'Green' } else { 'Red' }
    Write-Host ("Totals: total=$totalCount, REPRODUCED=$reproducedCount, FIXED=$fixedCount, ERRORS=$errorCount, mode=$expectMode, wall=$([Math]::Round($stopwatch.Elapsed.TotalSeconds, 2))s") -ForegroundColor $verdictColor

    if (-not $runnerClean) {
        Write-Host '[FAIL] One or more reproductions encountered an ERROR.' -ForegroundColor Red
        $exitCode = 1
    }
    elseif (-not $gatePassed) {
        Write-Host "[FAIL] CI gate '$expectMode' did not pass." -ForegroundColor Red
        $exitCode = 1
    }
    else {
        $exitCode = 0
    }
}
catch {
    Write-Host "[ERROR] $($_.Exception.Message)" -ForegroundColor Red
    $exitCode = 1
}
finally {
    if ($null -ne $mariaDbHandle) {
        try {
            Write-Host "[CLEANUP] Stopping isolated MariaDB (PID=$($mariaDbHandle.Pid))..." -ForegroundColor DarkGray
            Stop-QaMariaDb -Handle $mariaDbHandle
        }
        catch {
            Write-Host "[WARN] Failed while stopping MariaDB: $($_.Exception.Message)" -ForegroundColor Yellow
        }
    }

    if (Test-Path -LiteralPath $reproInstallDir) {
        try {
            Write-Host '[CLEANUP] Removing isolated build/repro-live directory...' -ForegroundColor DarkGray
            Remove-QaDirectorySafe -Path $reproInstallDir
        }
        catch {
            Write-Host "[WARN] Failed to remove '$reproInstallDir': $($_.Exception.Message)" -ForegroundColor Yellow
        }
    }

    foreach ($k in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($k, $savedEnv[$k], 'Process')
    }
}

exit $exitCode
