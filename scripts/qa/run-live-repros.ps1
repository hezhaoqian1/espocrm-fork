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
    [ValidateRange(1, 65535)][int]$DbPort = 3307,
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
if ($DbName -notmatch '\A[A-Za-z0-9_]+\z') {
    throw "Unsafe database name '$DbName'. Only [A-Za-z0-9_] characters are allowed."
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
    'BUG-14-user-delete-restore-2fa-wiped',
    'BUG-15-webhook-deactivated-api-user-exfil',
    'BUG-16-reminders-deactivated-and-revoked-acl-leak',
    'BUG-17-email-phone-scalar-wipe-and-acl-bypass',
    'BUG-18-linkcheck-parenttype-change-bypass',
    'BUG-19-pipeline-cascade-restore-order-and-cache',
    'BUG-20-import-runidle-created-by-system',
    'BUG-21-scheduled-emails-deactivated-and-system-modifier',
    'BUG-22-email-notifications-deactivated-and-revoked-acl-leak',
    'BUG-23-assignment-notification-deactivated-and-field-acl-leak',
    'BUG-24-mass-email-acl-bypass-and-forbidden-field-exfil',
    'BUG-25-control-followers-portal-skip-cross-tenant-leak',
    'BUG-26-send-access-info-overwrites-inactive-or-api-password',
    'BUG-27-password-change-leaves-oauth-tokens-active',
    'BUG-28-oauth-refresh-and-deactivation-token-retention',
    'BUG-29-password-recovery-accepts-deactivated-disabled-expired',
    'BUG-30-user-security-skips-admin-password-and-superadmin-2fa',
    'BUG-31-activities-upcoming-cross-user-acl-bypass',
    'BUG-32-merge-links-bypass-acl-and-portal-cross-tenant',
    'BUG-33-meeting-call-get-attendees-swapped-acl-args',
    'BUG-34-fulltext-and-globalsearch-bypass-field-read-acl',
    'BUG-35-user-stream-cross-user-and-own-acl-bypass',
    'BUG-36-global-stream-leaks-read-no-related-and-emails',
    'BUG-37-portal-note-create-stream-no-bypass',
    'BUG-38-lead-convert-hijacks-unrelated-activities-and-edit-no-acl',
    'BUG-39-linkcheck-columns-bypass-and-readonly-columns',
    'BUG-40-batch-spa-portal-acl-avatar-busyranges-ws-sendtest',
    'BUG-41-portal-notification-live-note-and-attachment-acl-bypass',
    'BUG-42-scheduled-email-impersonation-bypass',
    'BUG-43-currency-convert-scientific-negative-and-mass-continue',
    'BUG-44-preferences-body-id-cross-user-overwrite',
    'BUG-45-where-dotted-relation-acl-and-field-bypass',
    'BUG-46-import-eml-secret-parent-and-acl-bypass',
    'BUG-47-note-export-list-and-portal-acl-bypass',
    'BUG-48-email-attachment-mutation-and-link-acl-bypass',
    'BUG-49-external-account-integration-acl-and-token-theft',
    'BUG-50-dashboard-template-scoped-admin-acl-bypass',
    'BUG-51-upload-url-raw-filename-copy-dompdf-and-varchar-overflow',
    'BUG-52-dataprivacy-erasor-composite-field-edit-acl-bypass',
    'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil',
    'BUG-54-record-tree-acl-move-and-children-link-bypass',
    'BUG-55-order-applier-and-email-string-field-read-acl-bypass',
    'BUG-56-email-textfilter-and-foreign-field-read-acl-bypass',
    'BUG-57-merge-portaluser-file-optedout-and-notes-stream-residuals',
    'BUG-58-arrayvalue-numeric-string-coercion-and-truncation-loss',
    'BUG-59-notification-nonnote-stream-oracles-and-preparenote-related-leak',
    'BUG-60-pipeline-oauth-forupdate-drain-and-email-bodyplain-resurrection',
    'BUG-61-optimistic-conflict-and-import-float-like-acl-bypass',
    'BUG-62-reminder-saver-duplicate-and-custom-wipe',
    'BUG-63-opportunity-reports-field-read-and-team-acl-bypass',
    'BUG-64-targetlist-unlinkall-foreign-scope-and-record-acl-bypass',
    'BUG-65-meeting-invitation-ics-acl-leak-and-status-wipe',
    'BUG-66-compose-address-list-parent-link-and-name-acl-bypass',
    'BUG-67-user-team-position-allowlist-and-dangling-default-team-bypass'
)

$knownBugSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
foreach ($kbId in $knownBugIds) { [void]$knownBugSet.Add($kbId) }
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
        if (-not $knownBugSet.Contains($trimmed)) {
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

. (Join-Path $PSScriptRoot 'common.ps1')

$resolvedOutputJson = Resolve-QaOutputFilePath -Path $OutputJson -ParameterName 'OutputJson'

$DbHost = Resolve-QaManagedDbHost -DbHost $DbHost -UseExistingDb:$UseExistingDb

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults -DbPort $DbPort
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

$null = Assert-QaEnvironmentPreflight `
    -ScriptDir $PSScriptRoot `
    -NeedsDb $true `
    -CheckLiveDb:$UseExistingDb `
    -RequiredDbNames @($DbName) `
    -RequireComposer $false `
    -RequireVendor $true `
    -DbHost $DbHost `
    -DbPort $DbPort `
    -DbUser $DbUser `
    -DbPassword $DbPassword `
    -PhpBin $PhpBin `
    -ComposerBin $ComposerBin `
    -MariaDbBinDir $MariaDbBinDir

$vendorAutoload = Join-Path $repoRoot 'vendor\autoload.php'
if (-not (Test-Path -LiteralPath $vendorAutoload -PathType Leaf)) {
    throw "vendor/autoload.php not found at '$vendorAutoload'. Run composer install first."
}

$espoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
$packageDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
$reproInstallDir = Join-Path $repoRoot "build\repro-live-$DbPort-p$PID"

$envKeysToSave = @(
    'TEMP',
    'TMP',
    'TMPDIR',
    'ESPO_QA_DB_PASSWORD',
    'ESPO_QA_ADMIN_PASSWORD',
    'MYSQL_PWD'
)
$savedEnv = @{}
foreach ($k in $envKeysToSave) {
    $savedEnv[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
}

function Test-LiveReproStdoutNoise {
    param(
        [AllowEmptyString()][string]$StdoutText = '',
        [int]$JsonStart = -1,
        [int]$JsonEnd = -1,
        [AllowEmptyString()][string]$StderrText = ''
    )

    $effectiveStart = -1
    $effectiveEnd = -1
    $effectiveSlice = ''

    $isPrimaryReportObject = {
        param([object]$Obj)
        if ($null -eq $Obj -or $Obj -isnot [PSCustomObject]) {
            return $false
        }
        if (-not ($Obj.PSObject.Properties['ok'] -and ($Obj.ok -is [bool]) `
            -and $Obj.PSObject.Properties['results'] -and ($Obj.results -is [System.Array]) `
            -and $Obj.PSObject.Properties['summary'] -and ($Obj.summary -is [PSCustomObject]))) {
            return $false
        }
        if (-not $Obj.summary.PSObject.Properties['total'] -or -not ($Obj.summary.total -is [int] -or $Obj.summary.total -is [long]) -or ([long]$Obj.summary.total -lt 0L)) {
            return $false
        }
        foreach ($optKey in @('reproduced', 'fixed', 'errors')) {
            if ($Obj.summary.PSObject.Properties[$optKey]) {
                if ((-not ($Obj.summary.$optKey -is [int] -or $Obj.summary.$optKey -is [long])) -or ([long]$Obj.summary.$optKey -lt 0L)) {
                    return $false
                }
            }
        }
        return $true
    }
    $isErrorOnlyReportObject = {
        param([object]$Obj)
        if ($null -eq $Obj -or $Obj -isnot [PSCustomObject]) {
            return $false
        }
        return [bool](
            $Obj.PSObject.Properties['ok'] -and ($Obj.ok -is [bool]) -and (-not $Obj.ok) `
            -and $Obj.PSObject.Properties['error'] -and ($Obj.error -is [string]) -and (-not [string]::IsNullOrWhiteSpace($Obj.error))
        )
    }

    # Always scan all balanced JSON-string-aware top-level `{...}` spans across full stdout so duplicate
    # primary/error reports cannot slip past a caller-supplied JsonStart/JsonEnd span.
    # 3-tier priority: Tier 1 primary (ok:bool + results:array + summary.total:int) > Tier 2 error-only (ok:false + error:string) > Tier 3 fallback object.
    $primaryCount = 0
    $errorCount = 0
    $standaloneErrorCount = 0
    if (-not [string]::IsNullOrWhiteSpace($StdoutText)) {
        $len = $StdoutText.Length
        $i = 0
        $lastPrimaryStart = -1
        $lastPrimaryEnd = -1
        $lastPrimarySlice = ''
        $lastErrorStart = -1
        $lastErrorEnd = -1
        $lastErrorSlice = ''
        $lastAnyStart = -1
        $lastAnyEnd = -1
        $lastAnySlice = ''
        while ($i -lt $len) {
            if ($StdoutText[$i] -ne '{') {
                $i++
                continue
            }
            $depth = 0
            $inStr = $false
            $escaped = $false
            $spanEnd = -1
            for ($j = $i; $j -lt $len; $j++) {
                $ch = $StdoutText[$j]
                if ($inStr) {
                    if ($escaped) {
                        $escaped = $false
                    }
                    elseif ($ch -eq '\') {
                        $escaped = $true
                    }
                    elseif ($ch -eq '"') {
                        $inStr = $false
                    }
                    continue
                }
                if ($ch -eq '"') {
                    $inStr = $true
                }
                elseif ($ch -eq '{') {
                    $depth++
                }
                elseif ($ch -eq '}') {
                    $depth--
                    if ($depth -eq 0) {
                        $spanEnd = $j
                        break
                    }
                }
            }
            if ($spanEnd -ge $i) {
                $candSpan = $StdoutText.Substring($i, $spanEnd - $i + 1)
                $parsedOk = $false
                try {
                    $parsedSpan = $candSpan | ConvertFrom-Json -ErrorAction Stop
                    if ($null -ne $parsedSpan -and $parsedSpan -is [PSCustomObject]) {
                        $prevAnyEnd = $lastAnyEnd
                        $parsedOk = $true
                        $lastAnyStart = $i
                        $lastAnyEnd = $spanEnd
                        $lastAnySlice = $candSpan
                        if (& $isPrimaryReportObject $parsedSpan) {
                            $primaryCount++
                            $lastPrimaryStart = $i
                            $lastPrimaryEnd = $spanEnd
                            $lastPrimarySlice = $candSpan
                        }
                        elseif (& $isErrorOnlyReportObject $parsedSpan) {
                            $errorCount++
                            $lastErrorStart = $i
                            $lastErrorEnd = $spanEnd
                            $lastErrorSlice = $candSpan
                            $lineStartIdx = if ($i -gt 0) { $StdoutText.LastIndexOf("`n", $i - 1) } else { -1 }
                            $prefixSeg = if ($lineStartIdx -ge 0) { $StdoutText.Substring($lineStartIdx + 1, $i - $lineStartIdx - 1) } else { $StdoutText.Substring(0, $i) }
                            $afterPrevOnlyWs = ($prevAnyEnd -ge 0) -and ([string]::IsNullOrWhiteSpace($StdoutText.Substring($prevAnyEnd + 1, $i - $prevAnyEnd - 1)))
                            $startsClean = [string]::IsNullOrWhiteSpace($prefixSeg) -or $afterPrevOnlyWs
                            $nextNlIdx = if (($spanEnd + 1) -lt $len) { $StdoutText.IndexOf("`n", $spanEnd + 1) } else { -1 }
                            $suffixSeg = if (($spanEnd + 1) -ge $len) { '' } elseif ($nextNlIdx -ge 0) { $StdoutText.Substring($spanEnd + 1, $nextNlIdx - $spanEnd - 1) } else { $StdoutText.Substring($spanEnd + 1) }
                            $endsClean = [string]::IsNullOrWhiteSpace($suffixSeg) -or $suffixSeg.TrimStart().StartsWith('{')
                            if ($startsClean -and $endsClean) {
                                $standaloneErrorCount++
                            }
                        }
                    }
                }
                catch {
                }
                if ($parsedOk) {
                    $i = $spanEnd + 1
                }
                else {
                    $i++
                }
            }
            else {
                $i++
            }
        }
        if ($primaryCount -gt 1) {
            $multiMsg = "Multiple live-repro primary JSON report objects detected on stdout ($primaryCount); failing closed."
            $multiNoise = (@($multiMsg, $StderrText.Trim()) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n"
            return [PSCustomObject]@{
                HasNoise      = $true
                HasFatalNoise = $true
                NoiseExcerpt  = if ($multiNoise.Length -gt 400) { $multiNoise.Substring(0, 400) + '...' } else { $multiNoise }
                JsonStart     = -1
                JsonEnd       = -1
                JsonSlice     = ''
            }
        }
        if ($primaryCount -gt 0 -and $standaloneErrorCount -gt 0) {
            $mixedMsg = "Both live-repro primary ($primaryCount) and standalone error ($standaloneErrorCount) JSON report objects detected on stdout; failing closed."
            $mixedNoise = (@($mixedMsg, $StderrText.Trim()) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n"
            return [PSCustomObject]@{
                HasNoise      = $true
                HasFatalNoise = $true
                NoiseExcerpt  = if ($mixedNoise.Length -gt 400) { $mixedNoise.Substring(0, 400) + '...' } else { $mixedNoise }
                JsonStart     = -1
                JsonEnd       = -1
                JsonSlice     = ''
            }
        }
        if ($primaryCount -eq 0 -and $errorCount -gt 1) {
            $multiErrMsg = "Multiple live-repro error JSON report objects detected on stdout ($errorCount); failing closed."
            $multiErrNoise = (@($multiErrMsg, $StderrText.Trim()) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n"
            return [PSCustomObject]@{
                HasNoise      = $true
                HasFatalNoise = $true
                NoiseExcerpt  = if ($multiErrNoise.Length -gt 400) { $multiErrNoise.Substring(0, 400) + '...' } else { $multiErrNoise }
                JsonStart     = -1
                JsonEnd       = -1
                JsonSlice     = ''
            }
        }
        if ($primaryCount -eq 1 -and $lastPrimaryStart -ge 0) {
            $effectiveStart = $lastPrimaryStart
            $effectiveEnd = $lastPrimaryEnd
            $effectiveSlice = $lastPrimarySlice
        }
        elseif ($errorCount -eq 1 -and $lastErrorStart -ge 0) {
            $effectiveStart = $lastErrorStart
            $effectiveEnd = $lastErrorEnd
            $effectiveSlice = $lastErrorSlice
        }
        elseif ($lastAnyStart -ge 0) {
            $effectiveStart = $lastAnyStart
            $effectiveEnd = $lastAnyEnd
            $effectiveSlice = $lastAnySlice
        }
    }

    $combinedParts = [System.Collections.Generic.List[string]]::new()
    if ($effectiveStart -lt 0 -or $effectiveEnd -lt $effectiveStart) {
        $wholeOut = $StdoutText.Trim()
        if (-not [string]::IsNullOrWhiteSpace($wholeOut)) {
            $combinedParts.Add($wholeOut)
        }
    }
    else {
        if ($effectiveStart -gt 0 -and $effectiveStart -le $StdoutText.Length) {
            $prefix = $StdoutText.Substring(0, $effectiveStart).Trim()
            if (-not [string]::IsNullOrWhiteSpace($prefix)) {
                $combinedParts.Add($prefix)
            }
        }
        if ($effectiveEnd -ge 0 -and ($effectiveEnd + 1) -lt $StdoutText.Length) {
            $suffix = $StdoutText.Substring($effectiveEnd + 1).Trim()
            if (-not [string]::IsNullOrWhiteSpace($suffix)) {
                $combinedParts.Add($suffix)
            }
        }
    }
    $errTrimmed = $StderrText.Trim()
    if (-not [string]::IsNullOrWhiteSpace($errTrimmed)) {
        $combinedParts.Add($errTrimmed)
    }

    $combinedNoise = ($combinedParts -join "`n").Trim()
    $hasNoise = -not [string]::IsNullOrWhiteSpace($combinedNoise)
    $hasFatalNoise = $hasNoise -and ($combinedNoise -match '(?i)(?:\b(?:Fatal error|Parse error|Core Error|Core Warning|Compile error|Unable to initialize module|Allowed memory size of \d+ bytes exhausted)\b|\bPHP Startup:|\bUncaught\s+[A-Za-z_\\][A-Za-z0-9_\\]*)')

    return [PSCustomObject]@{
        HasNoise      = $hasNoise
        HasFatalNoise = $hasFatalNoise
        NoiseExcerpt  = if ($combinedNoise.Length -gt 400) { $combinedNoise.Substring(0, 400) + '...' } else { $combinedNoise }
        JsonStart     = $effectiveStart
        JsonEnd       = $effectiveEnd
        JsonSlice     = $effectiveSlice
    }
}

$mariaDbHandle = $null
$liveBuildLock = $null
$dbReady = $false
$rlrRedactSecrets = @(@($DbPassword, 'QaRepro123!') | Where-Object { -not [string]::IsNullOrEmpty($_) })
$runId = "$(Get-Date -Format 'yyyyMMdd-HHmmss')-p$PID-$([Guid]::NewGuid().ToString('N').Substring(0, 6))"
$livePhpTmpDir = Join-Path $defaults.RunsRoot "php-tmp-live-$runId"
$rlrConsoleLogPath = Join-Path $defaults.TmpRoot "espocrm-qa-live-repros-console-$runId.log"
$exitCode = 1
$stopwatch = [System.Diagnostics.Stopwatch]::StartNew()

function Test-QaApplicationNewerThanPackage {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [Parameter(Mandatory = $true)][string]$PackageDirPath
    )

    return (Test-QaBuildPackageStale -RepoRootPath $RepoRootPath -PackageDirPath $PackageDirPath)
}

function Test-LiveReproSkipBuildPackageValid {
    param(
        [Parameter(Mandatory = $true)][string]$PackageDir,
        [Parameter(Mandatory = $true)][string]$CurrentHeadSha,
        [string]$RepoRootPath = '',
        [object]$ExpectedFingerprint = $null
    )

    $metaPath = Join-Path $PackageDir '.qa-build-meta.json'
    if (-not (Test-Path -LiteralPath $metaPath -PathType Leaf)) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Missing '.qa-build-meta.json' in '$PackageDir' — cannot verify package HEAD matches '$CurrentHeadSha'."
        }
    }
    try {
        $meta = Get-Content -LiteralPath $metaPath -Raw | ConvertFrom-Json
    }
    catch {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Unreadable '.qa-build-meta.json' in '$PackageDir': $($_.Exception.Message)"
        }
    }

    if ($null -eq $meta) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Empty or null '.qa-build-meta.json' in '$PackageDir'."
        }
    }

    $metaHeadProp = $meta.PSObject.Properties['headSha']
    if ($null -eq $metaHeadProp -or ($metaHeadProp.Value -isnot [string])) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Manifest '.qa-build-meta.json' is missing strict string 'headSha' field."
        }
    }
    $metaHead = $metaHeadProp.Value.Trim()
    if (
        [string]::IsNullOrWhiteSpace($metaHead) -or
        (-not [string]::Equals($metaHead, $CurrentHeadSha.Trim(), [System.StringComparison]::OrdinalIgnoreCase))
    ) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Package HEAD '$metaHead' does not match current HEAD '$CurrentHeadSha'."
        }
    }

    $overlayProp = $meta.PSObject.Properties['isOverlay']
    if ($null -eq $overlayProp -or ($overlayProp.Value -isnot [bool])) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Manifest '.qa-build-meta.json' is missing strict boolean 'isOverlay' field."
        }
    }
    if ($overlayProp.Value) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Package is marked as an overlay build (isOverlay=true).'
        }
    }

    $dirtyProp = $meta.PSObject.Properties['dirtyAppInstall']
    if ($null -eq $dirtyProp -or ($dirtyProp.Value -isnot [bool])) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Manifest '.qa-build-meta.json' is missing strict boolean 'dirtyAppInstall' field."
        }
    }
    if ($dirtyProp.Value) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Package was built from a dirty working tree (dirtyAppInstall=true).'
        }
    }

    $fp = $ExpectedFingerprint
    if ($null -eq $fp -and -not [string]::IsNullOrWhiteSpace($RepoRootPath)) {
        $fp = Get-QaRepoBuildFingerprint -RepoRoot $RepoRootPath
    }
    if ($null -eq $fp) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Unable to resolve repository build fingerprint (supply -ExpectedFingerprint or -RepoRootPath); refusing -SkipBuild.'
        }
    }

    $gitAvailProp = $fp.PSObject.Properties['GitAvailable']
    if ($null -eq $gitAvailProp -or ($gitAvailProp.Value -isnot [bool]) -or (-not $gitAvailProp.Value)) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Repository Git fingerprint is unavailable (GitAvailable=false); refusing -SkipBuild.'
        }
    }

    $fpTreeProp = $fp.PSObject.Properties['TreeHash']
    $fpTree = if ($null -ne $fpTreeProp -and ($fpTreeProp.Value -is [string])) { $fpTreeProp.Value.Trim() } else { '' }
    if ([string]::IsNullOrWhiteSpace($fpTree)) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Current repository treeHash is missing/empty; refusing -SkipBuild.'
        }
    }
    $treeProp = $meta.PSObject.Properties['treeHash']
    $metaTree = if ($null -ne $treeProp -and ($treeProp.Value -is [string])) { $treeProp.Value.Trim() } else { '' }
    if ([string]::IsNullOrWhiteSpace($metaTree) -or (-not [string]::Equals($metaTree, $fpTree, [System.StringComparison]::OrdinalIgnoreCase))) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Package treeHash '$metaTree' does not match current repo treeHash '$fpTree'."
        }
    }

    $fpLockProp = $fp.PSObject.Properties['ComposerLockHash']
    $fpLock = if ($null -ne $fpLockProp -and ($fpLockProp.Value -is [string])) { $fpLockProp.Value.Trim() } else { '' }
    if ([string]::IsNullOrWhiteSpace($fpLock)) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Current repository composerLockHash is missing/empty; refusing -SkipBuild.'
        }
    }
    $lockProp = $meta.PSObject.Properties['composerLockHash']
    $metaLock = if ($null -ne $lockProp -and ($lockProp.Value -is [string])) { $lockProp.Value.Trim() } else { '' }
    if ([string]::IsNullOrWhiteSpace($metaLock) -or (-not [string]::Equals($metaLock, $fpLock, [System.StringComparison]::OrdinalIgnoreCase))) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Package composerLockHash '$metaLock' does not match current composer.lock hash '$fpLock'."
        }
    }

    $fpVendorProp = $fp.PSObject.Properties['VendorInstalledHash']
    $fpVendor = if ($null -ne $fpVendorProp -and ($fpVendorProp.Value -is [string])) { $fpVendorProp.Value.Trim() } else { '' }
    if ([string]::IsNullOrWhiteSpace($fpVendor)) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = 'Current repository vendorInstalledHash is missing/empty; refusing -SkipBuild.'
        }
    }
    $vendorProp = $meta.PSObject.Properties['vendorInstalledHash']
    $metaVendor = if ($null -ne $vendorProp -and ($vendorProp.Value -is [string])) { $vendorProp.Value.Trim() } else { '' }
    if ([string]::IsNullOrWhiteSpace($metaVendor) -or (-not [string]::Equals($metaVendor, $fpVendor, [System.StringComparison]::OrdinalIgnoreCase))) {
        return [PSCustomObject]@{
            Valid  = $false
            Reason = "Package vendorInstalledHash '$metaVendor' does not match current vendor/composer/installed.json hash '$fpVendor'."
        }
    }

    return [PSCustomObject]@{
        Valid  = $true
        Reason = ''
    }
}

function Export-LiveReproGitBlob {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [Parameter(Mandatory = $true)][string]$GitSpec,
        [Parameter(Mandatory = $true)][string]$DestinationPath,
        [string]$PackageRoot = ''
    )

    $normPkgRoot = ''
    if (-not [string]::IsNullOrWhiteSpace($PackageRoot)) {
        $normPkgRoot = [System.IO.Path]::GetFullPath($PackageRoot).TrimEnd('\', '/')
        $normDest = [System.IO.Path]::GetFullPath($DestinationPath).TrimEnd('\', '/')
        if (-not $normDest.StartsWith($normPkgRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
            throw "Refusing to export git blob outside PackageRoot: destination '$DestinationPath' is outside '$PackageRoot'."
        }
    }
    if (Test-Path -LiteralPath $DestinationPath -PathType Container) {
        Remove-QaDirectorySafe -Path $DestinationPath
    }
    $destParent = Split-Path -Parent $DestinationPath
    if (-not [string]::IsNullOrWhiteSpace($destParent)) {
        $cursor = [System.IO.Path]::GetFullPath($destParent).TrimEnd('\', '/')
        while (-not [string]::IsNullOrWhiteSpace($cursor)) {
            if (-not [string]::IsNullOrWhiteSpace($normPkgRoot)) {
                if (
                    [string]::Equals($cursor, $normPkgRoot, [System.StringComparison]::OrdinalIgnoreCase) -or
                    (-not $cursor.StartsWith($normPkgRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase))
                ) {
                    break
                }
            }
            if (Test-Path -LiteralPath $cursor -PathType Container) {
                break
            }
            if (Test-Path -LiteralPath $cursor -PathType Leaf) {
                try {
                    $cAttrs = [System.IO.File]::GetAttributes($cursor)
                    if (($cAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                        [System.IO.File]::SetAttributes($cursor, [System.IO.FileAttributes]::Normal)
                    }
                }
                catch {}
                Remove-Item -LiteralPath $cursor -Force -ErrorAction Stop
                break
            }
            $nextCursor = Split-Path -Parent $cursor
            if ($nextCursor -eq $cursor) { break }
            $cursor = $nextCursor
        }
        New-Item -ItemType Directory -Path $destParent -Force | Out-Null
    }

    if (Test-Path -LiteralPath $DestinationPath -PathType Leaf) {
        try {
            $existingAttrs = [System.IO.File]::GetAttributes($DestinationPath)
            if (($existingAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                [System.IO.File]::SetAttributes($DestinationPath, [System.IO.FileAttributes]::Normal)
            }
        }
        catch {
            # Best effort before File::Create; File::Create will surface any real permission failure.
        }
    }

    $psi = [System.Diagnostics.ProcessStartInfo]::new()
    $psi.FileName = 'git'
    $psi.WorkingDirectory = $RepoRootPath
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true
    $psi.ArgumentList.Add('show')
    $psi.ArgumentList.Add($GitSpec)

    $proc = [System.Diagnostics.Process]::new()
    $proc.StartInfo = $psi
    try {
        [void]$proc.Start()
        $stderrTask = $proc.StandardError.ReadToEndAsync()
        $fs = [System.IO.File]::Create($DestinationPath)
        try {
            $proc.StandardOutput.BaseStream.CopyTo($fs)
        }
        finally {
            $fs.Dispose()
        }
        $proc.WaitForExit()
        $errMsg = $stderrTask.GetAwaiter().GetResult()
        if ($proc.ExitCode -ne 0) {
            Remove-Item -LiteralPath $DestinationPath -Force -ErrorAction SilentlyContinue
            throw "git show '$GitSpec' failed (exit $($proc.ExitCode)): $($errMsg.Trim())"
        }
    }
    finally {
        $proc.Dispose()
    }
}

function Invoke-LiveReproTargetOverlay {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [Parameter(Mandatory = $true)][string]$ReproInstallDir,
        [Parameter(Mandatory = $true)][string]$TargetRef,
        [Parameter(Mandatory = $true)][string]$EspoVersion
    )

    $prevNativeGit = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $headFull = ((& git -C $RepoRootPath rev-parse --verify 'HEAD^{commit}' 2>&1) -join '').Trim()
        if ($LASTEXITCODE -ne 0) { throw "Failed to resolve HEAD: $headFull" }
        $targetFull = ((& git -C $RepoRootPath rev-parse --verify "${TargetRef}^{commit}" 2>&1) -join '').Trim()
        if ($LASTEXITCODE -ne 0) { throw "Failed to resolve -TargetRef '$TargetRef': $targetFull" }
        $resolvedTargetSha = $targetFull.Substring(0, 10)

        $dirtyInfo = Get-QaDirtyOverlayPaths -RepoRoot $RepoRootPath
        $overlaid = 0
        # Unify dirty-scrubbing and HEAD..targetFull diff into ONE global 2-pass pipeline with Ordinal sets
        # (Pass 1: ALL deletions + empty-parent pruning; Pass 2: ALL blob exports) so Windows NTFS
        # case-only renames never vanish even when the working tree has dirty edits or staged renames.
        $rlrDeleteSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $rlrBlobSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $rlrDeleteEntries = [System.Collections.Generic.List[object]]::new()
        $rlrBlobEntries = [System.Collections.Generic.List[object]]::new()

        if ($dirtyInfo.HasDirty) {
            $dirtyPreview = ($dirtyInfo.Paths | Select-Object -First 8) -join ', '
            if ($dirtyInfo.Paths.Count -gt 8) { $dirtyPreview += ", ... (+$($dirtyInfo.Paths.Count - 8) more)" }
            Write-Host "[WARN] Dirty working tree detected under runtime overlay paths ($($dirtyInfo.Paths.Count) path(s): $dirtyPreview). Overlays diff against HEAD; syncing dirty path(s) in build/repro-live cleanly to TargetRef '$TargetRef' ($resolvedTargetSha) so uncommitted drift does not contaminate the overlay." -ForegroundColor Yellow
            foreach ($dirtyRel in $dirtyInfo.Paths) {
                $destFile = Join-Path $ReproInstallDir ($dirtyRel -replace '/', '\')
                $objTypeOut = & git -C $RepoRootPath cat-file -t "${targetFull}:${dirtyRel}" 2>$null
                $objType = if ($LASTEXITCODE -eq 0 -and $null -ne $objTypeOut) { (@($objTypeOut) -join '').Trim() } else { '' }
                if ($objType -ceq 'blob') {
                    if ($rlrBlobSet.Add($dirtyRel)) {
                        $rlrBlobEntries.Add([PSCustomObject]@{ Rel = $dirtyRel; Dest = $destFile })
                    }
                }
                elseif ($rlrDeleteSet.Add($dirtyRel)) {
                    $rlrDeleteEntries.Add([PSCustomObject]@{ Rel = $dirtyRel; Dest = $destFile })
                }
            }
        }

        if ($targetFull -ne $headFull) {
            $overlayPathspecs = @(Get-QaOverlayPathspecs)
            $diffLines = @(& git -C $RepoRootPath -c core.quotepath=false diff --name-status --no-renames $headFull $targetFull -- @overlayPathspecs 2>&1)
            if ($LASTEXITCODE -ne 0) { throw "git diff failed for -TargetRef '$TargetRef': $($diffLines -join ' ')" }
            foreach ($dl in $diffLines) {
                if ([string]::IsNullOrWhiteSpace($dl)) { continue }
                $parts = $dl -split "`t", 2
                if ($parts.Count -lt 2) { continue }
                $st = $parts[0].Trim().Substring(0, 1).ToUpperInvariant()
                $relPath = $parts[1].Trim().Replace('\', '/')
                $destFile = Join-Path $ReproInstallDir ($relPath -replace '/', '\')
                if ($st -eq 'D') {
                    if ($rlrDeleteSet.Add($relPath)) {
                        $rlrDeleteEntries.Add([PSCustomObject]@{ Rel = $relPath; Dest = $destFile })
                    }
                }
                else {
                    if ($rlrBlobSet.Add($relPath)) {
                        $rlrBlobEntries.Add([PSCustomObject]@{ Rel = $relPath; Dest = $destFile })
                    }
                }
            }
        }

        foreach ($de in $rlrDeleteEntries) {
            if (Remove-QaOverlayFileAndPruneEmptyParents -PackageDir $ReproInstallDir -FilePath $de.Dest) {
                $overlaid++
            }
        }
        foreach ($be in $rlrBlobEntries) {
            Export-LiveReproGitBlob -RepoRootPath $RepoRootPath -GitSpec "${targetFull}:$($be.Rel)" -DestinationPath $be.Dest -PackageRoot $ReproInstallDir
            Format-QaOverlayExportedFile -RelativePath $be.Rel -DestinationPath $be.Dest -EspoVersion $EspoVersion
            $overlaid++
        }

        if ($targetFull -ne $headFull) {
            Write-QaOverlayBuildMeta -PackageDir $ReproInstallDir -RefSha $targetFull -Reason 'live-repro-target-overlay'
            Write-Host "[OVERLAY] Applied TargetRef '$TargetRef' ($resolvedTargetSha) onto build/repro-live ($overlaid file(s), repo untouched)." -ForegroundColor Cyan
        }
        elseif ($overlaid -gt 0) {
            Write-QaOverlayBuildMeta -PackageDir $ReproInstallDir -RefSha $targetFull -Reason 'live-repro-dirty-scrub'
            Write-Host "[OVERLAY] TargetRef '$TargetRef' matches HEAD ($($headFull.Substring(0, 10))); cleaned $overlaid dirty working-tree path(s) in build/repro-live." -ForegroundColor Cyan
        }
        else {
            Write-Host "[OVERLAY] TargetRef '$TargetRef' matches HEAD ($($headFull.Substring(0, 10)))." -ForegroundColor DarkGray
        }

        return [PSCustomObject]@{
            HeadFull          = $headFull
            TargetFull        = $targetFull
            ResolvedTargetSha = $resolvedTargetSha
            OverlaidCount     = $overlaid
        }
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativeGit
    }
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

$mariaDbAttempted = $false
$mariaDbAttemptedAtUtc = $null

try {
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
    $gitHead = Get-QaGitHeadShort -RepoRootPath $repoRoot
    Write-Host "=== EspoCRM Live-HEAD Bug Reproduction Suite (version=$espoVersion, HEAD=$gitHead) ===" -ForegroundColor Cyan

    # 1. Start isolated MariaDB (or verify existing + enforce UTC timezone)
    if ($UseExistingDb) {
        $ping = Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT 1;' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw
        if ((@($ping) -join '').Trim() -ne '1') {
            throw "Existing MariaDB check failed on ${DbHost}:$DbPort."
        }
        $dbReq = Assert-QaDbRequirements -Toolchain $toolchain -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -RequiredSchemas @($DbName)
        Write-Host "[DB] Using existing MariaDB on ${DbHost}:$DbPort (version=$($dbReq.Version), time_zone=$($dbReq.SessionTimeZone), charset=$($dbReq.CharacterSetServer), maxPacket=$($dbReq.MaxAllowedPacket), InnoDB=$($dbReq.InnoDbSupport))." -ForegroundColor Green
    }
    else {
        Write-Host "[DB] Starting isolated QA MariaDB on 127.0.0.1:$DbPort..." -ForegroundColor Cyan
        $mariaDbAttempted = $true
        $mariaDbAttemptedAtUtc = [DateTime]::UtcNow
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
    $dbReady = $true
    Write-Host "[DB] Connected MariaDB version: $mariaDbVersion" -ForegroundColor DarkGray

    # 2. Acquire cross-process live-build lock, recover any leftover HEAD backup & ensure build/EspoCRM-<version> exists
    $liveBuildLock = Enter-QaLiveBuildLock -RepoRoot $repoRoot -EspoVersion $espoVersion -CallerName 'run-live-repros.ps1' -RunId $runId
    $recovery = Restore-QaInterruptedHeadBackup -RepoRoot $repoRoot -EspoVersion $espoVersion
    if ($recovery.Recovered) {
        Write-Host "[RECOVERY] Restored interrupted HEAD backup '$($recovery.RestoredFrom)' into build/EspoCRM-$espoVersion." -ForegroundColor Yellow
    }
    if ($recovery.RemovedBackups.Count -gt 0) {
        Write-Host "[RECOVERY] Removed $($recovery.RemovedBackups.Count) stale/incomplete backup dir(s): $($recovery.RemovedBackups -join ', ')" -ForegroundColor Yellow
    }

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
        if (-not [string]::IsNullOrWhiteSpace($TargetRef)) {
            $prevNativeHead = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $curHeadFull = ((& git -C $repoRoot rev-parse --verify 'HEAD^{commit}' 2>&1) -join '').Trim()
                if ($LASTEXITCODE -ne 0) { throw "Failed to resolve HEAD: $curHeadFull" }
            }
            finally {
                $PSNativeCommandUseErrorActionPreference = $prevNativeHead
            }
            $skipCheck = Test-LiveReproSkipBuildPackageValid -PackageDir $packageDir -CurrentHeadSha $curHeadFull -RepoRootPath $repoRoot
            if (-not $skipCheck.Valid) {
                throw "Refusing -SkipBuild with -TargetRef '$TargetRef': $($skipCheck.Reason) Omit -SkipBuild or pass -RebuildPackage to rebuild build/EspoCRM-$espoVersion cleanly."
            }
        }
        Write-Host "[BUILD] Reusing existing package at $packageDir (-SkipBuild)." -ForegroundColor Yellow
    }
    elseif (Test-QaApplicationNewerThanPackage -RepoRootPath $repoRoot -PackageDirPath $packageDir) {
        Write-Host "[BUILD] Build manifest/source stale (HEAD, dirty state, composer.lock/vendor, or application/install/public/client/html/bin/root PHP changes) — syncing build/EspoCRM-$espoVersion..." -ForegroundColor Cyan
        Build-QaEspoPackage -RepoRoot $repoRoot -DestinationDir $packageDir | Out-Null
    }
    else {
        Write-Host "[BUILD] Reusing up-to-date package at $packageDir." -ForegroundColor Green
    }
    Assert-QaBuildPackageIntegrity -PackageDir $packageDir -RejectOverlay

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
        $overlayRes = Invoke-LiveReproTargetOverlay `
            -RepoRootPath $repoRoot `
            -ReproInstallDir $reproInstallDir `
            -TargetRef $TargetRef `
            -EspoVersion $espoVersion
        $resolvedTargetSha = $overlayRes.ResolvedTargetSha
    }

    # 4. Run verify-live-bugs.php against real MariaDB & isolated build/repro-live
    New-Item -ItemType Directory -Path $livePhpTmpDir -Force | Out-Null
    $env:TEMP = $livePhpTmpDir
    $env:TMP = $livePhpTmpDir
    $env:TMPDIR = $livePhpTmpDir
    $env:ESPO_QA_DB_PASSWORD = $DbPassword
    $env:ESPO_QA_ADMIN_PASSWORD = 'QaRepro123!'

    $phpArgs = [System.Collections.Generic.List[string]]::new()
    $phpArgs.Add('-d')
    $phpArgs.Add('memory_limit=1024M')
    $phpArgs.Add('-d')
    $phpArgs.Add('opcache.enable_cli=0')
    $phpArgs.Add('-d')
    $phpArgs.Add('opcache.restrict_api=')
    $phpArgs.Add('-d')
    $phpArgs.Add('date.timezone=UTC')
    $phpArgs.Add('-d')
    $phpArgs.Add('session.auto_start=0')
    $phpArgs.Add('-d')
    $phpArgs.Add('display_errors=0')
    $phpArgs.Add('-d')
    $phpArgs.Add('display_startup_errors=0')
    $phpArgs.Add('-d')
    $phpArgs.Add("sys_temp_dir=$livePhpTmpDir")
    $phpArgs.Add('-d')
    $phpArgs.Add('session.save_handler=files')
    $phpArgs.Add('-d')
    $phpArgs.Add("session.save_path=$livePhpTmpDir")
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
    $safeStdoutText = Protect-QaSecretText -Text $stdoutText -Secrets $rlrRedactSecrets
    $safeStderrText = Protect-QaSecretText -Text $stderrText -Secrets $rlrRedactSecrets

    try {
        $consoleBody = "=== EXIT=$phpExitCode ===`n--- STDOUT ---`n$safeStdoutText`n--- STDERR ---`n$safeStderrText`n"
        $rlrConsoleParent = Split-Path -Parent $rlrConsoleLogPath
        if (-not [string]::IsNullOrWhiteSpace($rlrConsoleParent)) {
            New-Item -ItemType Directory -Path $rlrConsoleParent -Force | Out-Null
        }
        [System.IO.File]::WriteAllText($rlrConsoleLogPath, $consoleBody, [System.Text.UTF8Encoding]::new($false))
    }
    catch { }

    if (-not [string]::IsNullOrWhiteSpace($safeStderrText)) {
        Write-Host "[STDERR]`n$safeStderrText" -ForegroundColor Yellow
    }

    $jsonStart = $stdoutText.IndexOf('{')
    $jsonEnd = $stdoutText.LastIndexOf('}')
    $stdoutNoise = Test-LiveReproStdoutNoise -StdoutText $stdoutText -JsonStart $jsonStart -JsonEnd $jsonEnd -StderrText $stderrText
    if ($stdoutNoise.HasNoise) {
        $safeNoiseExcerpt = Protect-QaSecretText -Text $stdoutNoise.NoiseExcerpt -Secrets $rlrRedactSecrets
        Write-Host "[WARN] verify-live-bugs.php emitted non-JSON stdout/stderr noise: $safeNoiseExcerpt" -ForegroundColor Yellow
        if ($stdoutNoise.HasFatalNoise) {
            throw "verify-live-bugs.php emitted fatal/uncaught PHP noise on stdout/stderr (exit=$phpExitCode): $safeNoiseExcerpt"
        }
    }
    $jsonSlice = if (-not [string]::IsNullOrWhiteSpace($stdoutNoise.JsonSlice)) {
        $stdoutNoise.JsonSlice
    }
    elseif ($jsonStart -ge 0 -and $jsonEnd -ge $jsonStart) {
        $stdoutText.Substring($jsonStart, $jsonEnd - $jsonStart + 1)
    }
    else {
        $stdoutText
    }

    if ([string]::IsNullOrWhiteSpace($jsonSlice)) {
        throw "verify-live-bugs.php produced empty stdout (exit=$phpExitCode):`nSTDERR: $safeStderrText"
    }

    $report = $null
    try {
        $report = $jsonSlice | ConvertFrom-Json
    }
    catch {
        throw "verify-live-bugs.php produced invalid JSON (exit=$phpExitCode):`nSTDOUT: $safeStdoutText`nSTDERR: $safeStderrText"
    }

    if ($null -eq $report -or $report -isnot [PSCustomObject]) {
        throw "verify-live-bugs.php did not produce a JSON object (exit=$phpExitCode):`nSTDOUT: $safeStdoutText`nSTDERR: $safeStderrText"
    }

    $resultsList = if ($report.PSObject.Properties['results'] -and $null -ne $report.results -and ($report.results -is [System.Array])) { @($report.results) } else { @() }
    $expectedIdsForGate = if ($requestedIds.Count -gt 0) { @($requestedIds) } else { @($knownBugIds) }
    $gateEval = Test-QaLiveReproGate `
        -Report $report `
        -PhpExitCode $phpExitCode `
        -ExpectedBugIds $expectedIdsForGate `
        -ExpectAllReproduced:$ExpectAllReproduced `
        -ExpectAllFixed:$ExpectAllFixed
    $totalCount = $gateEval.Total
    $reproducedCount = $gateEval.Reproduced
    $fixedCount = $gateEval.Fixed
    $errorCount = $gateEval.Errors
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
        $safeTopLevelError = Protect-QaSecretText -Text $topLevelError -Secrets $rlrRedactSecrets
        Write-Host "[PHP ERROR] ${errPrefix}${safeTopLevelError}${errSuffix}" -ForegroundColor Red
    }

    function Get-QaLiveReproItemField {
        param(
            [AllowNull()]$Item,
            [Parameter(Mandatory = $true)][string]$Name,
            [string]$Default = ''
        )
        if ($null -eq $Item -or $Item -isnot [PSCustomObject]) {
            return $Default
        }
        $prop = $Item.PSObject.Properties[$Name]
        if ($null -eq $prop -or $null -eq $prop.Value) {
            return $Default
        }
        return [string]$prop.Value
    }

    # 5. Print clean summary table & concise per-bug details
    Write-Host ''
    Write-Host 'Summary Table:' -ForegroundColor White
    $colBugWidth = 64
    $colStatusWidth = 12
    $colTimeWidth = 10
    $headerLine = ('{0,-' + $colBugWidth + '} {1,-' + $colStatusWidth + '} {2,' + $colTimeWidth + '}  {3}') -f 'BUG ID', 'STATUS', 'TIME (ms)', 'SOURCE'
    Write-Host $headerLine -ForegroundColor Cyan
    Write-Host ('-' * ($colBugWidth + $colStatusWidth + $colTimeWidth + 40)) -ForegroundColor DarkGray

    foreach ($item in $resultsList) {
        $st = Get-QaLiveReproItemField -Item $item -Name 'status' -Default 'ERROR'
        $bugIdStr = Get-QaLiveReproItemField -Item $item -Name 'bugId' -Default '(missing)'
        $elapsedStr = Get-QaLiveReproItemField -Item $item -Name 'elapsedMs' -Default ''
        $sourceStr = Get-QaLiveReproItemField -Item $item -Name 'sourceFile' -Default ''
        $color = if ([string]::Equals($st, 'REPRODUCED', [System.StringComparison]::Ordinal)) {
            'Yellow'
        }
        elseif ([string]::Equals($st, 'FIXED', [System.StringComparison]::Ordinal)) {
            'Green'
        }
        else {
            'Red'
        }
        $rowLine = ('{0,-' + $colBugWidth + '} {1,-' + $colStatusWidth + '} {2,' + $colTimeWidth + '}  {3}') -f `
            $bugIdStr, $st, $elapsedStr, $sourceStr
        Write-Host $rowLine -ForegroundColor $color
    }

    Write-Host ''
    Write-Host 'Detailed Findings:' -ForegroundColor White
    foreach ($item in $resultsList) {
        $st = Get-QaLiveReproItemField -Item $item -Name 'status' -Default 'ERROR'
        $bugIdStr = Get-QaLiveReproItemField -Item $item -Name 'bugId' -Default '(missing)'
        $expectedStr = Protect-QaSecretText -Text (Get-QaLiveReproItemField -Item $item -Name 'expected' -Default '') -Secrets $rlrRedactSecrets
        $actualStr = Protect-QaSecretText -Text (Get-QaLiveReproItemField -Item $item -Name 'actual' -Default '') -Secrets $rlrRedactSecrets
        $hdrColor = if ([string]::Equals($st, 'REPRODUCED', [System.StringComparison]::Ordinal)) {
            'Yellow'
        }
        elseif ([string]::Equals($st, 'FIXED', [System.StringComparison]::Ordinal)) {
            'Green'
        }
        else {
            'Red'
        }
        Write-Host "  [$st] $bugIdStr" -ForegroundColor $hdrColor
        Write-Host "    Expected: $expectedStr" -ForegroundColor DarkGray
        Write-Host "    Actual:   $actualStr" -ForegroundColor Gray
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

    $runnerClean = [bool]$gateEval.RunnerClean
    $gatePassed = [bool]$gateEval.GatePassed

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
            elapsedMs      = if ($report.PSObject.Properties['elapsedMs'] -and (($report.elapsedMs -is [int]) -or ($report.elapsedMs -is [long])) -and ([long]$report.elapsedMs -ge 0L)) { [long]$report.elapsedMs } else { 0L }
            wallElapsedMs  = [long][Math]::Round($stopwatch.Elapsed.TotalMilliseconds)
            summary        = [ordered]@{
                total      = $totalCount
                reproduced = $reproducedCount
                fixed      = $fixedCount
                errors     = $errorCount
            }
            results        = @($resultsList)
        }
        if (-not [string]::IsNullOrWhiteSpace($topLevelError)) {
            $outPayload['error'] = Protect-QaSecretText -Text $topLevelError -Secrets $rlrRedactSecrets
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
        $safeOutPayload = Protect-QaObjectSecrets -InputObject $outPayload -Secrets $rlrRedactSecrets
        $safeOutJson = $safeOutPayload | ConvertTo-Json -Depth 12
        [System.IO.File]::WriteAllText($resolvedOutputJson, $safeOutJson, [System.Text.UTF8Encoding]::new($false))
        Write-Host ''
        Write-Host "[OUTPUT] JSON report written to: $resolvedOutputJson" -ForegroundColor Cyan
    }

    Write-Host ''
    $verdictColor = if ($gatePassed) { 'Green' } else { 'Red' }
    Write-Host ("Totals: total=$totalCount, REPRODUCED=$reproducedCount, FIXED=$fixedCount, ERRORS=$errorCount, mode=$expectMode, wall=$([Math]::Round($stopwatch.Elapsed.TotalSeconds, 2))s") -ForegroundColor $verdictColor

    if (-not $runnerClean) {
        $reasonDetail = if ($gateEval.FailureReasons.Count -gt 0) { " ($($gateEval.FailureReasons -join '; '))" } else { '' }
        Write-Host "[FAIL] Reproduction runner integrity check failed$reasonDetail." -ForegroundColor Red
        $exitCode = 1
    }
    elseif (-not $gatePassed) {
        $reasonDetail = if ($gateEval.FailureReasons.Count -gt 0) { " ($($gateEval.FailureReasons -join '; '))" } else { '' }
        Write-Host "[FAIL] CI gate '$expectMode' did not pass$reasonDetail." -ForegroundColor Red
        $exitCode = 1
    }
    else {
        $exitCode = 0
    }
}
catch {
    Write-Host "[ERROR] $(Protect-QaSecretText -Text $_.Exception.Message -Secrets $rlrRedactSecrets)" -ForegroundColor Red
    $exitCode = 1
}
finally {
    if ($exitCode -ne 0) {
        try {
            $rlrExtraFiles = [System.Collections.Generic.List[string]]::new()
            if (-not [string]::IsNullOrWhiteSpace($resolvedOutputJson) -and (Test-Path -LiteralPath $resolvedOutputJson -PathType Leaf)) {
                $rlrExtraFiles.Add($resolvedOutputJson)
            }
            $rlrMariaDiag = Resolve-QaMariaDbFailureDiagLogs -TmpRoot $defaults.TmpRoot -DbPort $DbPort -MariaDbHandle $mariaDbHandle -Attempted $mariaDbAttempted -AttemptedAtUtc $mariaDbAttemptedAtUtc
            foreach ($rlrMariaExtra in @($rlrMariaDiag.ExtraFiles)) {
                if (-not [string]::IsNullOrWhiteSpace($rlrMariaExtra) -and -not $rlrExtraFiles.Contains($rlrMariaExtra)) {
                    $rlrExtraFiles.Add($rlrMariaExtra)
                }
            }
            $rlrDumpDbs = if ($dbReady) { @($DbName) } else { @() }
            $rlrArtDir = Save-QaFailureArtifacts `
                -RepoRoot $repoRoot `
                -RunId "live-repros-$runId" `
                -ConsoleLogPath $(if (Test-Path -LiteralPath $rlrConsoleLogPath -PathType Leaf) { $rlrConsoleLogPath } else { '' }) `
                -MariaDbErrorLog $rlrMariaDiag.ErrorLog `
                -ExtraLogDirs @((Join-Path $reproInstallDir 'data\logs')) `
                -ExtraFiles @($rlrExtraFiles) `
                -Toolchain $toolchain `
                -DbHost $DbHost `
                -DbPort $DbPort `
                -DbUser $DbUser `
                -DbPassword $DbPassword `
                -RedactSecrets $rlrRedactSecrets `
                -DumpDatabases $rlrDumpDbs `
                -Metadata @{ targetRef = $TargetRef; only = ($Only -join ','); dbName = $DbName }
            Write-Host "[ARTIFACTS] Failure artifacts saved: $rlrArtDir" -ForegroundColor Yellow
        }
        catch {
            Write-Host "[WARN] Failed saving failure artifacts: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets $rlrRedactSecrets)" -ForegroundColor Yellow
        }
    }

    if ($null -ne $mariaDbHandle) {
        try {
            Stop-QaMariaDb -Handle $mariaDbHandle
            $stoppedMariaPid = if ($null -ne $mariaDbHandle.PSObject.Properties['Pid']) { $mariaDbHandle.Pid } else { $null }
            Write-Host "[CLEANUP] Stopped isolated MariaDB (PID=$stoppedMariaPid)." -ForegroundColor DarkGray
        }
        catch {
            Write-Host "[WARN] Failed while stopping MariaDB: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets $rlrRedactSecrets)" -ForegroundColor Yellow
        }
    }

    if (Test-Path -LiteralPath $reproInstallDir) {
        try {
            Write-Host "[CLEANUP] Removing isolated repro directory '$reproInstallDir'..." -ForegroundColor DarkGray
            Remove-QaDirectorySafe -Path $reproInstallDir
        }
        catch {
            Write-Host "[WARN] Failed to remove '$reproInstallDir': $(Protect-QaSecretText -Text $_.Exception.Message -Secrets $rlrRedactSecrets)" -ForegroundColor Yellow
        }
    }

    if (Test-Path -LiteralPath $livePhpTmpDir) {
        try { Remove-QaDirectorySafe -Path $livePhpTmpDir } catch { }
    }
    if (-not [string]::IsNullOrWhiteSpace($rlrConsoleLogPath) -and (Test-Path -LiteralPath $rlrConsoleLogPath -PathType Leaf)) {
        try { Remove-Item -LiteralPath $rlrConsoleLogPath -Force -ErrorAction SilentlyContinue } catch { }
    }

    if ($null -ne $liveBuildLock) {
        Exit-QaLiveBuildLock -LockHandle $liveBuildLock
        $liveBuildLock = $null
    }

    foreach ($k in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($k, $savedEnv[$k], 'Process')
    }
}

exit $exitCode
