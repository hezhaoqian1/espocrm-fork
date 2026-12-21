#Requires -Version 7.3
[CmdletBinding()]
param(
    [string]$BaseRef = 'HEAD~1',
    [string]$TargetRef = 'HEAD',
    [ValidateRange(1, 2)]
    [int]$Workers = 2,
    [string[]]$ExtraModules = @(),
    [string]$ReproTestPath = '',
    [string]$ReproFilter = '',
    [switch]$AllowUnfixedError,
    [string]$ExpectedErrorPattern = '',
    [string[]]$ReproBugIds = @(),
    [switch]$ProveNewTestsFailOnBase,
    [switch]$SkipUnit,
    [string]$ReportPath = '',
    [string]$OutputJson = '',
    [switch]$UseExistingDb,
    [string]$DbHost = '127.0.0.1',
    [ValidateRange(1, 65535)]
    [int]$DbPort = 3307,
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [string]$TestDbName = 'espocrm_qa_test',
    [string]$ReproDbName = 'espocrm_qa_repro',
    [string]$PhpBin = '',
    [string]$ComposerBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($BaseRef)) {
    throw '-BaseRef must not be empty.'
}
if ([string]::IsNullOrWhiteSpace($TargetRef)) {
    throw '-TargetRef must not be empty.'
}
if ($AllowUnfixedError) {
    if ([string]::IsNullOrWhiteSpace($ExpectedErrorPattern)) {
        throw '-AllowUnfixedError requires a non-empty -ExpectedErrorPattern regex.'
    }
    try {
        [void][regex]::new($ExpectedErrorPattern)
    }
    catch {
        throw "Invalid -ExpectedErrorPattern regex '$ExpectedErrorPattern': $($_.Exception.Message)"
    }
}
elseif (-not [string]::IsNullOrEmpty($ExpectedErrorPattern)) {
    throw '-ExpectedErrorPattern requires -AllowUnfixedError.'
}
if ($TestDbName -notmatch '\A[A-Za-z0-9_]+\z') {
    throw "Invalid -TestDbName '$TestDbName': only [A-Za-z0-9_] allowed."
}
if ($ReproDbName -notmatch '\A[A-Za-z0-9_]+\z') {
    throw "Invalid -ReproDbName '$ReproDbName': only [A-Za-z0-9_] allowed."
}

$knownLiveBugIds = @(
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
$knownLiveBugSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
foreach ($kbId in $knownLiveBugIds) { [void]$knownLiveBugSet.Add($kbId) }
$explicitLiveBugIds = [System.Collections.Generic.List[string]]::new()
$seenLiveBugIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
foreach ($rawId in @($ReproBugIds)) {
    foreach ($part in ($rawId -split ',')) {
        $trimmed = $part.Trim()
        if ([string]::IsNullOrWhiteSpace($trimmed)) { continue }
        if (-not $knownLiveBugSet.Contains($trimmed)) {
            throw "Unknown bug ID '$trimmed' in -ReproBugIds. Available: $($knownLiveBugIds -join ', ')"
        }
        if ($seenLiveBugIds.Add($trimmed)) {
            $explicitLiveBugIds.Add($trimmed)
        }
    }
}

. (Join-Path $PSScriptRoot 'common.ps1')

$resolvedReportPath = Resolve-QaOutputFilePath -Path $ReportPath -ParameterName 'ReportPath'
$resolvedOutputJson = Resolve-QaOutputFilePath -Path $OutputJson -ParameterName 'OutputJson'
if (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) {
    $ReproTestPath = $ReproTestPath.Trim()
    if ([System.IO.Path]::IsPathRooted($ReproTestPath) -and (-not [System.IO.Path]::IsPathFullyQualified($ReproTestPath))) {
        throw "Parameter -ReproTestPath '$ReproTestPath' must be a repository-relative or fully qualified path (drive-relative paths are not allowed)."
    }
}

$DbHost = Resolve-QaManagedDbHost -DbHost $DbHost -UseExistingDb:$UseExistingDb

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults -DbPort $DbPort
$runId = "$(Get-Date -Format 'yyyyMMdd-HHmmss')-p$PID-$([Guid]::NewGuid().ToString('N').Substring(0, 6))"
$runDir = Join-Path $defaults.RunsRoot "change-verify-$runId"
New-Item -ItemType Directory -Path $runDir -Force | Out-Null

$consoleLogPath = Join-Path $runDir 'console.log'
$pipelineStopwatch = [System.Diagnostics.Stopwatch]::StartNew()
$vcRedactSecrets = @($DbPassword, 'QaRepro123!')

function Write-VcLog {
    param(
        [string]$Message,
        [string]$Color = 'White'
    )
    $vcSecVar = Get-Variable -Name 'vcRedactSecrets' -ErrorAction SilentlyContinue
    $vcSecrets = if ($null -ne $vcSecVar -and $null -ne $vcSecVar.Value) { @($vcSecVar.Value) } else { @() }
    $safeMessage = Protect-QaSecretText -Text $Message -Secrets $vcSecrets
    $line = "[$(Get-Date -Format 'HH:mm:ss')] $safeMessage"
    Write-Host $line -ForegroundColor $Color
    Add-Content -LiteralPath $consoleLogPath -Value $line -Encoding UTF8
}

function Append-VcMdCodeBlock {
    param(
        [System.Text.StringBuilder]$Builder,
        [string]$Language,
        [string]$Text
    )

    $normalized = if ($null -eq $Text) { '' } else { ($Text -replace "`r`n", "`n") -replace "`r", "`n" }
    $maxTicks = 0
    foreach ($m in [regex]::Matches($normalized, '`+')) {
        if ($m.Length -gt $maxTicks) { $maxTicks = $m.Length }
    }
    $fence = '`' * [Math]::Max(3, $maxTicks + 1)
    $null = $Builder.AppendLine("${fence}${Language}")
    foreach ($line in ($normalized -split "`n")) {
        $null = $Builder.AppendLine($line)
    }
    $null = $Builder.AppendLine($fence)
}

function Protect-VcFailureEntries {
    param(
        [AllowEmptyCollection()][object[]]$Entries = @(),
        [AllowEmptyCollection()][string[]]$Secrets = @()
    )

    $out = [System.Collections.Generic.List[object]]::new()
    foreach ($entry in @($Entries)) {
        if ($null -eq $entry) { continue }
        $safeTest = if ($entry.PSObject.Properties['test'] -and $null -ne $entry.test) {
            Protect-QaSecretText -Text ([string]$entry.test) -Secrets $Secrets
        }
        else { '' }
        $safeType = if ($entry.PSObject.Properties['type'] -and $null -ne $entry.type) {
            Protect-QaSecretText -Text ([string]$entry.type) -Secrets $Secrets
        }
        else { '' }
        $safeMsg = if ($entry.PSObject.Properties['message'] -and $null -ne $entry.message) {
            Protect-QaSecretText -Text ([string]$entry.message) -Secrets $Secrets
        }
        else { '' }
        $clone = [PSCustomObject]@{
            test    = $safeTest
            kind    = if ($entry.PSObject.Properties['kind']) { [string]$entry.kind } else { '' }
            type    = $safeType
            message = $safeMsg
        }
        $out.Add($clone)
    }
    return @($out)
}

function Format-VcMarkdownReport {
    param(
        [bool]$OverallPass,
        [string]$BaseRef,
        [string]$BaseShort,
        [string]$BaseSubject,
        [string]$TargetRef,
        [string]$TargetShort,
        [string]$TargetSubject,
        [string]$PhpVersion,
        [string]$MariaDbVersion,
        [int]$Workers,
        [double]$TotalWallSec,
        [string]$SavedArtifactDir = '',
        [Parameter(Mandatory = $true)]$AffectedIntegSummary,
        [Parameter(Mandatory = $true)]$UnitSummary,
        [string]$ReproStatusStr = 'SKIPPED',
        [AllowEmptyCollection()][object[]]$AllChangedEntries = @(),
        [Parameter(Mandatory = $true)]$Impact,
        [AllowEmptyCollection()][string[]]$BaseProofGateReasons = @(),
        [AllowEmptyCollection()][object[]]$NewTestsTargetResults = @(),
        [AllowEmptyCollection()][object[]]$NewTestsBaseResults = @(),
        $ExplicitReproResult = $null,
        [AllowEmptyCollection()][object[]]$LiveBugCompareResults = @(),
        [AllowEmptyCollection()][string[]]$RedactSecrets = @()
    )

    $sb = [System.Text.StringBuilder]::new()
    $null = $sb.AppendLine('# EspoCRM Change Verification Report')
    $null = $sb.AppendLine('')
    $null = $sb.AppendLine('## Run Metadata')
    $null = $sb.AppendLine('')
    $null = $sb.AppendLine('| Field | Value |')
    $null = $sb.AppendLine('| --- | --- |')
    $null = $sb.AppendLine("| Date / Time | $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss zzz') |")
    $null = $sb.AppendLine("| Overall Verdict | **$(if ($OverallPass) { 'PASS' } else { 'FAIL' })** |")
    $safeBaseRef = (Protect-QaSecretText -Text ([string]$BaseRef) -Secrets $RedactSecrets) -replace '\|', '\|'
    $safeTargetRef = (Protect-QaSecretText -Text ([string]$TargetRef) -Secrets $RedactSecrets) -replace '\|', '\|'
    $safeBaseSubject = Protect-QaSecretText -Text ([string]$BaseSubject) -Secrets $RedactSecrets
    $safeTargetSubject = Protect-QaSecretText -Text ([string]$TargetSubject) -Secrets $RedactSecrets
    $null = $sb.AppendLine("| Base Ref | ``$safeBaseRef`` (``$BaseShort``) — $($safeBaseSubject -replace '\|', '\|') |")
    $null = $sb.AppendLine("| Target Ref | ``$safeTargetRef`` (``$TargetShort``) — $($safeTargetSubject -replace '\|', '\|') |")
    $safePhpVersion = (Protect-QaSecretText -Text ([string]$PhpVersion) -Secrets $RedactSecrets) -replace '\|', '\|'
    $safeMariaDbVersion = (Protect-QaSecretText -Text ([string]$MariaDbVersion) -Secrets $RedactSecrets) -replace '\|', '\|'
    $null = $sb.AppendLine("| PHP / MariaDB | PHP $safePhpVersion / $safeMariaDbVersion |")
    $null = $sb.AppendLine("| Parallel Workers | $Workers |")
    $null = $sb.AppendLine("| Wall-Clock Duration | **${TotalWallSec}s** (vs 826.37s sequential full baseline) |")
    if (-not [string]::IsNullOrWhiteSpace($SavedArtifactDir)) {
        $safeVcArtDir = (Protect-QaSecretText -Text ([string]$SavedArtifactDir) -Secrets $RedactSecrets) -replace '\|', '\|'
        $null = $sb.AppendLine("| Failure Artifacts | ``$safeVcArtDir`` |")
    }
    $null = $sb.AppendLine('')

    $null = $sb.AppendLine('## Three-Check Verification Summary')
    $null = $sb.AppendLine('')
    $null = $sb.AppendLine('| # | Verification Check | Status | Passed / Total | Failed | Errors | Time (s) |')
    $null = $sb.AppendLine('| --- | --- | :---: | ---: | ---: | ---: | ---: |')
    $null = $sb.AppendLine("| 1 | **Affected Integration Classes** (Real MariaDB, Workers=$($AffectedIntegSummary.Workers)) | **$($AffectedIntegSummary.Status)** | $($AffectedIntegSummary.Passed) / $($AffectedIntegSummary.Total) | $($AffectedIntegSummary.Failed) | $($AffectedIntegSummary.Errors) | $($AffectedIntegSummary.WallSec) |")
    $reproPassedSum = 0
    $reproTotalSum = 0
    $reproFailSum = 0
    $reproErrSum = 0
    $reproTimeSum = 0.0
    foreach ($nr in @($NewTestsTargetResults)) {
        $reproPassedSum += [int]$nr.Passed
        $reproTotalSum += [int]$nr.Total
        $reproFailSum += [int]$nr.Failed
        $reproErrSum += [int]$nr.Errors
        $reproTimeSum += [double]$nr.ElapsedSec
    }
    if ($null -ne $ExplicitReproResult) {
        $reproTotalSum += [int]$ExplicitReproResult.TargetTotal
        $reproPassedSum += [int]$ExplicitReproResult.TargetPassedCnt
        $reproFailSum += [int]$ExplicitReproResult.TargetFailedCnt
        $reproErrSum += [int]$ExplicitReproResult.TargetErrorCnt
        $reproTimeSum += [double]$ExplicitReproResult.TargetTimeSec + [double]$ExplicitReproResult.BaseTimeSec
    }
    $reproTimeSum = [Math]::Round($reproTimeSum, 3)
    $null = $sb.AppendLine("| 2 | **New / Modified Tests & Repro Proofs** | **$ReproStatusStr** | $reproPassedSum / $reproTotalSum (+$(@($LiveBugCompareResults).Count) live bug) | $reproFailSum | $reproErrSum | $reproTimeSum |")
    $null = $sb.AppendLine("| 3 | **Full Unit Suite (``tests/unit``)** | **$($UnitSummary.Status)** | $($UnitSummary.Passed) / $($UnitSummary.Total) | $($UnitSummary.Failed) | $($UnitSummary.Errors) | $($UnitSummary.ElapsedSec) |")
    $null = $sb.AppendLine('')

    $null = $sb.AppendLine("## Changed Files (``$BaseShort..$TargetShort``)")
    $null = $sb.AppendLine('')
    $null = $sb.AppendLine('| Status | Path |')
    $null = $sb.AppendLine('| :---: | --- |')
    foreach ($e in @($AllChangedEntries)) {
        $safeChPath = (Protect-QaSecretText -Text ([string]$e.Path) -Secrets $RedactSecrets) -replace '\|', '\|'
        $null = $sb.AppendLine("| ``$($e.Status)`` | ``$safeChPath`` |")
    }
    $null = $sb.AppendLine('')

    $null = $sb.AppendLine('## Impact Mapping (Changed Source -> Integration Tests)')
    $null = $sb.AppendLine('')
    if (@($Impact.MappingReasons).Count -eq 0) {
        $null = $sb.AppendLine('_No affected integration tests mapped._')
    }
    else {
        $null = $sb.AppendLine('| Changed File / Trigger | Mapped Integration Target | Reason |')
        $null = $sb.AppendLine('| --- | --- | --- |')
        foreach ($mr in @($Impact.MappingReasons)) {
            $safeMrSource = (Protect-QaSecretText -Text ([string]$mr.Source) -Secrets $RedactSecrets) -replace '\|', '\|'
            $safeMrTarget = (Protect-QaSecretText -Text ([string]$mr.Target) -Secrets $RedactSecrets) -replace '\|', '\|'
            $safeMrReason = (Protect-QaSecretText -Text ([string]$mr.Reason) -Secrets $RedactSecrets) -replace '\|', '\|'
            $null = $sb.AppendLine("| ``$safeMrSource`` | ``$safeMrTarget`` | $safeMrReason |")
        }
    }
    $null = $sb.AppendLine('')

    if (@($NewTestsTargetResults).Count -gt 0 -or $null -ne $ExplicitReproResult -or @($LiveBugCompareResults).Count -gt 0 -or @($BaseProofGateReasons).Count -gt 0) {
        $null = $sb.AppendLine('## New Tests & Before->After Reproduction Proofs')
        $null = $sb.AppendLine('')
        if (@($BaseProofGateReasons).Count -gt 0) {
            $null = $sb.AppendLine('### Base-Ref Before-Proof Gate Failures')
            $null = $sb.AppendLine('')
            foreach ($gr in @($BaseProofGateReasons)) {
                $safeGr = Protect-QaSecretText -Text ([string]$gr) -Secrets $RedactSecrets
                $null = $sb.AppendLine("- $safeGr")
            }
            $null = $sb.AppendLine('')
        }
        if (@($NewTestsTargetResults).Count -gt 0) {
            $null = $sb.AppendLine('### Added / Modified Test Files (on TargetRef)')
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine('| Kind | Test File | Status | Passed / Total | Time (s) |')
            $null = $sb.AppendLine('| --- | --- | :---: | ---: | ---: |')
            foreach ($nr in @($NewTestsTargetResults)) {
                $safeNrFile = (Protect-QaSecretText -Text ([string]$nr.File) -Secrets $RedactSecrets) -replace '\|', '\|'
                $null = $sb.AppendLine("| $($nr.Kind) | ``$safeNrFile`` | **$($nr.Status)** | $($nr.Passed) / $($nr.Total) | $($nr.ElapsedSec) |")
            }
            $null = $sb.AppendLine('')
        }
        if (@($NewTestsBaseResults).Count -gt 0) {
            $null = $sb.AppendLine('### Added / Modified Test Files on BaseRef (`-ProveNewTestsFailOnBase`)')
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine('| Kind | Test File | Valid Fail On Base | ErrorsOnlyOnBase | ParseError | CountParity | Failed | Errors | Skipped | Base / Target Total | Time (s) |')
            $null = $sb.AppendLine('| --- | --- | :---: | :---: | :---: | :---: | ---: | ---: | ---: | ---: | ---: |')
            foreach ($br in @($NewTestsBaseResults)) {
                $brSkipped = if ($br.PSObject.Properties['Skipped']) { $br.Skipped } else { 0 }
                $safeBrFile = (Protect-QaSecretText -Text ([string]$br.File) -Secrets $RedactSecrets) -replace '\|', '\|'
                $null = $sb.AppendLine("| $($br.Kind) | ``$safeBrFile`` | $(if ($br.FailedOnBase) { 'YES' } else { 'NO' }) | $(if ($br.ErrorsOnlyOnBase) { 'YES' } else { 'NO' }) | $(if ($br.ParseError) { 'YES' } else { 'NO' }) | $(if ($br.CountParity) { 'YES' } else { 'NO' }) | $($br.Failed) | $($br.Errors) | $brSkipped | $($br.Total) / $($br.TargetTotal) | $($br.ElapsedSec) |")
            }
            $null = $sb.AppendLine('')
        }
        if ($null -ne $ExplicitReproResult) {
            $null = $sb.AppendLine('### Explicit Reproduction Test Proof')
            $null = $sb.AppendLine('')
            $safeReproTestPath = Protect-QaSecretText -Text ([string]$ExplicitReproResult.TestPath) -Secrets $RedactSecrets
            $safeReproFilter = if ($ExplicitReproResult.Filter) { Protect-QaSecretText -Text ([string]$ExplicitReproResult.Filter) -Secrets $RedactSecrets } else { '' }
            $null = $sb.AppendLine("- **Test**: ``$safeReproTestPath`` $(if ($safeReproFilter) { "(filter: ``$safeReproFilter``)" })")
            $null = $sb.AppendLine("- **BaseRef (``$BaseShort``)**: failed=$($ExplicitReproResult.BaseFailedCnt), errors=$($ExplicitReproResult.BaseErrorCnt), skipped=$($ExplicitReproResult.BaseSkippedCnt), errorsOnly=$($ExplicitReproResult.BaseErrorsOnly), total=$($ExplicitReproResult.BaseTotal) -> **$(if ($ExplicitReproResult.BaseFailed) { 'FAILED AS EXPECTED' } else { 'UNEXPECTED' })** ($($ExplicitReproResult.BaseTimeSec)s)")
            $null = $sb.AppendLine("- **TargetRef (``$TargetShort``)**: passed=$($ExplicitReproResult.TargetPassedCnt)/$($ExplicitReproResult.TargetTotal), failed=$($ExplicitReproResult.TargetFailedCnt), errors=$($ExplicitReproResult.TargetErrorCnt), skipped=$($ExplicitReproResult.TargetSkippedCnt), countParity=$($ExplicitReproResult.CountParity) -> **$(if ($ExplicitReproResult.TargetPassed) { 'PASSED' } else { 'FAILED' })** ($($ExplicitReproResult.TargetTimeSec)s)")
            $null = $sb.AppendLine("- **Verdict**: **$(if ($ExplicitReproResult.Verified) { 'VERIFIED' } else { 'FAILED' })**")
            $null = $sb.AppendLine('')
        }
        if (@($LiveBugCompareResults).Count -gt 0) {
            $null = $sb.AppendLine('### Live-HEAD Bug Reproduction Transition (`verify-live-bugs.php`)')
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine('| Bug ID | BaseRef (`' + $BaseShort + '`) | TargetRef (`' + $TargetShort + '`) | Verdict |')
            $null = $sb.AppendLine('| --- | :---: | :---: | :---: |')
            foreach ($lr in @($LiveBugCompareResults)) {
                $safeLrBugId = (Protect-QaSecretText -Text ([string]$lr.BugId) -Secrets $RedactSecrets) -replace '\|', '\|'
                $safeLrBase = (Protect-QaSecretText -Text ([string]$lr.BaseStatus) -Secrets $RedactSecrets) -replace '\|', '\|'
                $safeLrTarget = (Protect-QaSecretText -Text ([string]$lr.TargetStatus) -Secrets $RedactSecrets) -replace '\|', '\|'
                $safeLrVerdict = (Protect-QaSecretText -Text ([string]$lr.Verdict) -Secrets $RedactSecrets) -replace '\|', '\|'
                $null = $sb.AppendLine("| ``$safeLrBugId`` | $safeLrBase | $safeLrTarget | **$safeLrVerdict** |")
            }
            $null = $sb.AppendLine('')
        }
    }

    if (@($AffectedIntegSummary.WorkerRuns).Count -gt 0) {
        $null = $sb.AppendLine('## Affected Integration Worker Breakdown')
        $null = $sb.AppendLine('')
        $null = $sb.AppendLine('| Worker | Files | Passed / Total | Failed | Errors | Elapsed (s) |')
        $null = $sb.AppendLine('| --- | ---: | ---: | ---: | ---: | ---: |')
        foreach ($wr in @($AffectedIntegSummary.WorkerRuns)) {
            $safeWrName = (Protect-QaSecretText -Text ([string]$wr.Name) -Secrets $RedactSecrets) -replace '\|', '\|'
            $null = $sb.AppendLine("| ``$safeWrName`` | $($wr.Files) | $($wr.Passed) / $($wr.Total) | $($wr.Failed) | $($wr.Errors) | $($wr.ElapsedSec) |")
        }
        $null = $sb.AppendLine('')
    }

    $safeUnitFails = @(Protect-VcFailureEntries -Entries @($UnitSummary.Failures) -Secrets $RedactSecrets)
    $safeIntegFails = @(Protect-VcFailureEntries -Entries @($AffectedIntegSummary.Failures) -Secrets $RedactSecrets)
    $allFailureEntries = [System.Collections.Generic.List[object]]::new()
    foreach ($f in $safeUnitFails) { $allFailureEntries.Add([PSCustomObject]@{ Section = 'Full Unit'; Entry = $f }) }
    foreach ($f in $safeIntegFails) { $allFailureEntries.Add([PSCustomObject]@{ Section = 'Affected Integration'; Entry = $f }) }
    foreach ($nr in @($NewTestsTargetResults)) {
        $safeNrSec = Protect-QaSecretText -Text ([string]$nr.File) -Secrets $RedactSecrets
        foreach ($f in @(Protect-VcFailureEntries -Entries @($nr.Failures) -Secrets $RedactSecrets)) {
            $allFailureEntries.Add([PSCustomObject]@{ Section = "New Test ($safeNrSec)"; Entry = $f })
        }
    }
    if ($null -ne $ExplicitReproResult) {
        $safeReproSec = Protect-QaSecretText -Text ([string]$ExplicitReproResult.TestPath) -Secrets $RedactSecrets
        foreach ($f in @(Protect-VcFailureEntries -Entries @($ExplicitReproResult.TargetFailures) -Secrets $RedactSecrets)) {
            $allFailureEntries.Add([PSCustomObject]@{ Section = "Explicit Repro ($safeReproSec)"; Entry = $f })
        }
    }
    if ($allFailureEntries.Count -gt 0) {
        $null = $sb.AppendLine('## Failure Details')
        $null = $sb.AppendLine('')
        foreach ($fe in $allFailureEntries) {
            $null = $sb.AppendLine("### [$($fe.Section)] ``$($fe.Entry.test)``")
            $safeFailureBody = Protect-QaSecretText -Text "$($fe.Entry.type): $($fe.Entry.message)" -Secrets $RedactSecrets
            Append-VcMdCodeBlock -Builder $sb -Language 'text' -Text $safeFailureBody
            $null = $sb.AppendLine('')
        }
    }

    return $sb.ToString()
}

function Invoke-VcGit {
    param([string[]]$GitArgs)
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $out = & git -C $repoRoot -c core.quotepath=false @GitArgs 2>&1
        $code = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    if ($code -ne 0) {
        throw "git $($GitArgs -join ' ') failed (exit $code): $((@($out) | Out-String).Trim())"
    }
    return @($out | ForEach-Object { $_.ToString() })
}

function Export-VcGitBlob {
    param(
        [Parameter(Mandatory = $true)][string]$GitSpec,
        [Parameter(Mandatory = $true)][string]$DestinationPath,
        [string]$PackageRoot = ''
    )
    $normPkgRoot = ''
    if (-not [string]::IsNullOrWhiteSpace($PackageRoot)) {
        $normPkgRoot = Assert-QaPathConfinedNoReparsePoint -RootPath $PackageRoot -TargetPath $DestinationPath -Context 'export git blob' -RootLabel 'PackageRoot'
    }
    if (Test-Path -LiteralPath $DestinationPath -PathType Container) {
        Remove-QaDirectorySafe -Path $DestinationPath
    }
    $parent = Split-Path -Parent $DestinationPath
    if (-not [string]::IsNullOrWhiteSpace($parent)) {
        $cursor = [System.IO.Path]::GetFullPath($parent).TrimEnd('\', '/')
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
        New-Item -ItemType Directory -Path $parent -Force | Out-Null
    }
    if (Test-Path -LiteralPath $DestinationPath -PathType Leaf) {
        try {
            $dAttrs = [System.IO.File]::GetAttributes($DestinationPath)
            if (($dAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                [System.IO.File]::SetAttributes($DestinationPath, [System.IO.FileAttributes]::Normal)
            }
        }
        catch {
            # Best effort before FileStream::Create; FileStream will surface any real permission failure.
        }
    }
    $psi = [System.Diagnostics.ProcessStartInfo]::new()
    $psi.FileName = 'git'
    $psi.ArgumentList.Add('-C')
    $psi.ArgumentList.Add($repoRoot)
    $psi.ArgumentList.Add('show')
    $psi.ArgumentList.Add($GitSpec)
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true

    $proc = [System.Diagnostics.Process]::new()
    $proc.StartInfo = $psi
    try {
        [void]$proc.Start()
        $stderrTask = $proc.StandardError.ReadToEndAsync()
        $fs = [System.IO.FileStream]::new($DestinationPath, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write)
        try {
            $proc.StandardOutput.BaseStream.CopyTo($fs)
        }
        finally {
            $fs.Dispose()
        }
        $proc.WaitForExit()
        $stderrText = $stderrTask.GetAwaiter().GetResult()
        if ($proc.ExitCode -ne 0) {
            Remove-Item -LiteralPath $DestinationPath -Force -ErrorAction SilentlyContinue
            throw "git show '$GitSpec' failed (exit $($proc.ExitCode)): $($stderrText.Trim())"
        }
    }
    finally {
        $proc.Dispose()
    }
}

function Test-VcGitObjectExists {
    param(
        [Parameter(Mandatory = $true)][string]$GitSpec
    )
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $null = & git -C $repoRoot cat-file -e $GitSpec 2>$null
        return ($LASTEXITCODE -eq 0)
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
}

function Get-VcGitObjectType {
    param(
        [Parameter(Mandatory = $true)][string]$GitSpec
    )
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $out = @(& git -C $repoRoot cat-file -t $GitSpec 2>$null)
        if ($LASTEXITCODE -eq 0 -and $out.Count -gt 0) {
            return ([string]$out[0]).Trim().ToLowerInvariant()
        }
        return ''
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
}

function Test-VcBaseFailureProof {
    param(
        [Parameter(Mandatory = $true)][object]$RunResult,
        [bool]$AllowError = $false,
        [string]$ErrorPattern = ''
    )

    $errorRecords = @($RunResult.Parsed.Failures | Where-Object { $_.kind -eq 'error' })
    $patternMatched = $false
    if ($AllowError -and -not [string]::IsNullOrWhiteSpace($ErrorPattern) -and $RunResult.Parsed.Errors -gt 0) {
        if ($errorRecords.Count -gt 0) {
            $allErrorsMatched = $true
            foreach ($ei in $errorRecords) {
                if ("$($ei.type) $($ei.message)" -notmatch $ErrorPattern) {
                    $allErrorsMatched = $false
                    break
                }
            }
            $patternMatched = $allErrorsMatched
        }
    }

    $skippedCount = if ($RunResult.Parsed.PSObject.Properties['Skipped'] -and $null -ne $RunResult.Parsed.Skipped) { [int]$RunResult.Parsed.Skipped } else { 0 }
    $hasSkippedOnBase = ($skippedCount -gt 0)
    $errorsOnlyOnBase = (-not $RunResult.Parsed.ParseError) -and ($RunResult.Parsed.Total -gt 0) -and ($RunResult.Parsed.Errors -gt 0) -and ($RunResult.Parsed.Failed -eq 0)
    $hasUnexpectedErrors = ($RunResult.Parsed.Errors -gt 0) -and (-not ($AllowError -and $patternMatched))

    $validBaseFailure = (-not $RunResult.Parsed.ParseError) -and ($RunResult.Parsed.Total -gt 0) -and ($RunResult.ExitCode -ne 0) -and (-not $hasSkippedOnBase) -and $(
        if ($AllowError) {
            ($RunResult.Parsed.Errors -gt 0) -and $patternMatched
        }
        else {
            ($RunResult.Parsed.Failed -gt 0) -and ($RunResult.Parsed.Errors -eq 0)
        }
    )

    return [PSCustomObject]@{
        ValidBaseFailure    = $validBaseFailure
        ErrorsOnlyOnBase    = $errorsOnlyOnBase
        HasUnexpectedErrors = $hasUnexpectedErrors
        ErrorPatternMatched = $patternMatched
        HasSkippedOnBase    = $hasSkippedOnBase
    }
}

function Parse-VcJunitXml {
    param([string]$Path)
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) {
        return [PSCustomObject]@{
            Total             = 0
            Passed            = 0
            Failed            = 0
            Errors            = 0
            Skipped           = 0
            DurationSec       = 0.0
            Failures          = @()
            PassedTestIds     = @()
            FaultTestIds      = @()
            ParseError        = $true
            ParseErrorMessage = "JUnit XML not found: $Path"
        }
    }

    try {
        $rawXml = Get-Content -LiteralPath $Path -Raw -Encoding UTF8
        if ([string]::IsNullOrWhiteSpace($rawXml)) {
            return [PSCustomObject]@{
                Total             = 0
                Passed            = 0
                Failed            = 0
                Errors            = 0
                Skipped           = 0
                DurationSec       = 0.0
                Failures          = @()
                PassedTestIds     = @()
                FaultTestIds      = @()
                ParseError        = $true
                ParseErrorMessage = "JUnit XML is empty: $Path"
            }
        }

        $doc = [System.Xml.XmlDocument]::new()
        $doc.XmlResolver = $null
        $doc.LoadXml($rawXml)
        if ($null -eq $doc.DocumentElement) {
            throw "JUnit XML has no root element; expected 'testsuites' or 'testsuite'."
        }
        $rootLocalName = [string]$doc.DocumentElement.LocalName
        $isRootTestsuites = [string]::Equals($rootLocalName, 'testsuites', [System.StringComparison]::Ordinal)
        $isRootTestsuite = [string]::Equals($rootLocalName, 'testsuite', [System.StringComparison]::Ordinal)
        if (-not ($isRootTestsuites -or $isRootTestsuite)) {
            throw "Unexpected XML root element '$rootLocalName'; expected exact lowercase 'testsuites' or 'testsuite'."
        }
        foreach ($elCheck in @($doc.SelectNodes('//*'))) {
            if ($null -eq $elCheck) { continue }
            $elLn = [string]$elCheck.LocalName
            $elLnLower = $elLn.ToLowerInvariant()
            if (
                (
                    [string]::Equals($elLnLower, 'testsuites', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'testsuite', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'testcase', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'failure', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'error', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'warning', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'skipped', [System.StringComparison]::Ordinal)
                ) -and (-not [string]::Equals($elLn, $elLnLower, [System.StringComparison]::Ordinal))
            ) {
                throw "JUnit XML contains non-lowercase JUnit element '<$elLn>'."
            }
            if (
                $elCheck.Attributes -and (
                    [string]::Equals($elLnLower, 'testsuites', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'testsuite', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'testcase', [System.StringComparison]::Ordinal)
                )
            ) {
                $isTcEl = [string]::Equals($elLnLower, 'testcase', [System.StringComparison]::Ordinal)
                foreach ($aNode in @($elCheck.Attributes)) {
                    if ($null -eq $aNode) { continue }
                    $aLn = [string]$aNode.LocalName
                    $aLower = $aLn.ToLowerInvariant()
                    if (
                        [string]::Equals($aLower, 'tests', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'failures', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'errors', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'warnings', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'skipped', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'time', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'classname', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'name', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'file', [System.StringComparison]::Ordinal) -or
                        ($isTcEl -and (
                            [string]::Equals($aLower, 'class', [System.StringComparison]::Ordinal) -or
                            [string]::Equals($aLower, 'line', [System.StringComparison]::Ordinal)
                        ))
                    ) {
                        if ((-not [string]::Equals($aLn, $aLower, [System.StringComparison]::Ordinal)) -or (-not [string]::IsNullOrEmpty([string]$aNode.Prefix))) {
                            throw "JUnit XML contains non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'."
                        }
                    }
                }
            }
            elseif (
                $elCheck.Attributes -and (
                    [string]::Equals($elLnLower, 'failure', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'error', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'warning', [System.StringComparison]::Ordinal) -or
                    [string]::Equals($elLnLower, 'skipped', [System.StringComparison]::Ordinal)
                )
            ) {
                foreach ($aNode in @($elCheck.Attributes)) {
                    if ($null -eq $aNode) { continue }
                    $aLn = [string]$aNode.LocalName
                    $aLower = $aLn.ToLowerInvariant()
                    if (
                        [string]::Equals($aLower, 'type', [System.StringComparison]::Ordinal) -or
                        [string]::Equals($aLower, 'message', [System.StringComparison]::Ordinal)
                    ) {
                        if ((-not [string]::Equals($aLn, $aLower, [System.StringComparison]::Ordinal)) -or (-not [string]::IsNullOrEmpty([string]$aNode.Prefix))) {
                            throw "JUnit XML contains non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'."
                        }
                    }
                }
            }
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuites'][parent::*]")).Count -gt 0) {
            throw 'JUnit XML contains nested non-root <testsuites> element(s).'
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuite'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            throw 'JUnit XML contains <testsuite> element(s) nested inside <testcase>.'
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            throw 'JUnit XML contains nested <testcase> element(s) inside another <testcase>.'
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][*[local-name()='skipped'] and (*[local-name()='failure'] or *[local-name()='error'] or *[local-name()='warning'])]")).Count -gt 0) {
            throw 'JUnit XML contains <testcase> element(s) with conflicting <skipped> and <failure>/<error>/<warning> children.'
        }

        $suiteNodesToValidate = [System.Collections.Generic.List[System.Xml.XmlNode]]::new()
        if ($isRootTestsuites) {
            $suiteNodesToValidate.Add($doc.DocumentElement)
        }
        foreach ($tsCheck in @($doc.SelectNodes("//*[local-name()='testsuite']"))) {
            if ($null -ne $tsCheck) { $suiteNodesToValidate.Add($tsCheck) }
        }
        foreach ($tsCheck in $suiteNodesToValidate) {
            $tsLabel = if ($tsCheck.Attributes -and $tsCheck.Attributes['name']) { [string]$tsCheck.Attributes['name'].Value } else { $tsCheck.LocalName }
            $directFaults = @($tsCheck.SelectNodes("./*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped']"))
            if ($directFaults.Count -gt 0) {
                throw "Suite '$tsLabel' contains $($directFaults.Count) suite-level <error>/<failure>/<warning>/<skipped> element(s)."
            }
            if ($tsCheck.Attributes -and $tsCheck.Attributes['time']) {
                $rawTsTime = ([string]$tsCheck.Attributes['time'].Value).Trim()
                if ($rawTsTime -ne '') {
                    $parsedTsTime = 0.0
                    if (-not ([double]::TryParse($rawTsTime, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTsTime) -and [double]::IsFinite($parsedTsTime) -and $parsedTsTime -ge 0.0)) {
                        throw "Suite '$tsLabel' has invalid non-finite or negative time='$rawTsTime' attribute."
                    }
                }
            }
            $actCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase']")).Count
            $actFailElems = @($tsCheck.SelectNodes(".//*[local-name()='testcase']/*[local-name()='failure']")).Count
            $actFailCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='failure']]")).Count
            $actErrElems = @($tsCheck.SelectNodes(".//*[local-name()='testcase']/*[local-name()='error']")).Count
            $actErrCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='error']]")).Count
            $actWarnElems = @($tsCheck.SelectNodes(".//*[local-name()='testcase']/*[local-name()='warning']")).Count
            $actWarnCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='warning']]")).Count
            $actSkipCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='skipped']]")).Count
            foreach ($attrName in @('tests', 'failures', 'errors', 'warnings', 'skipped')) {
                if ($tsCheck.Attributes -and $tsCheck.Attributes[$attrName]) {
                    $rawAttrVal = ([string]$tsCheck.Attributes[$attrName].Value).Trim()
                    $parsedAttrVal = 0
                    if (-not [int]::TryParse($rawAttrVal, [System.Globalization.NumberStyles]::None, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedAttrVal)) {
                        throw "Suite '$tsLabel' has invalid $attrName='$rawAttrVal' attribute."
                    }
                    $mismatch = switch ($attrName) {
                        'tests' { $parsedAttrVal -ne $actCases }
                        'failures' { ($parsedAttrVal -gt $actFailElems) -or ($parsedAttrVal -lt $actFailCases) }
                        'errors' { ($parsedAttrVal -gt ($actErrElems + $actWarnElems)) -or ($parsedAttrVal -lt $actErrCases) }
                        'warnings' { ($parsedAttrVal -gt $actWarnElems) -or ($parsedAttrVal -lt $actWarnCases) }
                        'skipped' { $parsedAttrVal -ne $actSkipCases }
                    }
                    if ($mismatch) {
                        throw "Suite '$tsLabel' attribute $attrName=$parsedAttrVal does not match descendant testcase counts (cases=$actCases, fail=$actFailCases/$actFailElems, err=$actErrCases/$actErrElems, warn=$actWarnCases/$actWarnElems, skip=$actSkipCases)."
                    }
                }
            }
        }

        $orphanFaults = @($doc.SelectNodes("//*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped'][not(parent::*[local-name()='testcase']) and not(parent::*[local-name()='testsuite']) and not(parent::*[local-name()='testsuites'])]"))
        if ($orphanFaults.Count -gt 0) {
            throw "JUnit XML contains $($orphanFaults.Count) wrapper-level <error>/<failure>/<warning>/<skipped> element(s) outside <testcase>/<testsuite>."
        }

        $cases = @($doc.SelectNodes("//*[local-name()='testcase']"))
        $total = 0; $passed = 0; $failed = 0; $errors = 0; $skipped = 0; $duration = 0.0
        $failureList = [System.Collections.Generic.List[object]]::new()
        $passedTestIds = [System.Collections.Generic.List[string]]::new()
        $faultTestIds = [System.Collections.Generic.List[string]]::new()
        $faultTestIdSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)

        foreach ($tc in $cases) {
            $total++
            $t = 0.0
            if ($tc.Attributes['time']) {
                $rawTcTime = ([string]$tc.Attributes['time'].Value).Trim()
                if ($rawTcTime -ne '') {
                    $parsedTcTime = 0.0
                    if (-not ([double]::TryParse($rawTcTime, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTcTime) -and [double]::IsFinite($parsedTcTime) -and $parsedTcTime -ge 0.0)) {
                        throw "Testcase has invalid non-finite or negative time='$rawTcTime' attribute."
                    }
                    $t = $parsedTcTime
                }
            }
            $duration += $t
            if (-not [double]::IsFinite($duration)) {
                throw 'JUnit XML testcase durations overflowed to a non-finite sum.'
            }

            $cls = if ($tc.Attributes['classname'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['classname'].Value)) { [string]$tc.Attributes['classname'].Value } elseif ($tc.Attributes['class'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['class'].Value)) { [string]$tc.Attributes['class'].Value } else { '' }
            $nm = if ($tc.Attributes['name']) { [string]$tc.Attributes['name'].Value } else { '' }
            $fullName = if ($cls) { "${cls}::${nm}" } else { $nm }

            $failNodes = @($tc.SelectNodes("*[local-name()='failure']"))
            $errNodes = @($tc.SelectNodes("*[local-name()='error']"))
            $warnNodes = @($tc.SelectNodes("*[local-name()='warning']"))
            $skipNode = $tc.SelectSingleNode("*[local-name()='skipped']")

            $formatVcFaultMsg = {
                param($faultNode)
                $attrMsg = if ($faultNode.Attributes -and $faultNode.Attributes['message']) { ([string]$faultNode.Attributes['message'].Value).Trim() } else { '' }
                $bodyMsg = ([string]$faultNode.InnerText).Trim()
                if ($attrMsg -ne '' -and $bodyMsg -ne '' -and (-not [string]::Equals($attrMsg, $bodyMsg, [System.StringComparison]::Ordinal))) {
                    return "$attrMsg`n$bodyMsg"
                }
                if ($attrMsg -ne '') { return $attrMsg }
                return $bodyMsg
            }
            if ($failNodes.Count -gt 0) {
                $failed++
                foreach ($failNode in $failNodes) {
                    $failureList.Add([PSCustomObject]@{
                        test    = $fullName
                        kind    = 'failure'
                        type    = if ($failNode.Attributes['type']) { [string]$failNode.Attributes['type'].Value } else { 'Failure' }
                        message = (& $formatVcFaultMsg $failNode)
                    })
                }
            }
            if ($errNodes.Count -gt 0 -or $warnNodes.Count -gt 0) {
                $errors++
                foreach ($errNode in $errNodes) {
                    $failureList.Add([PSCustomObject]@{
                        test    = $fullName
                        kind    = 'error'
                        type    = if ($errNode.Attributes['type']) { [string]$errNode.Attributes['type'].Value } else { 'Error' }
                        message = (& $formatVcFaultMsg $errNode)
                    })
                }
                foreach ($warnNode in $warnNodes) {
                    $failureList.Add([PSCustomObject]@{
                        test    = $fullName
                        kind    = 'error'
                        type    = if ($warnNode.Attributes['type']) { [string]$warnNode.Attributes['type'].Value } else { 'Warning' }
                        message = (& $formatVcFaultMsg $warnNode)
                    })
                }
            }
            if ($failNodes.Count -eq 0 -and $errNodes.Count -eq 0 -and $warnNodes.Count -eq 0) {
                if ($null -ne $skipNode) {
                    $skipped++
                }
                else {
                    $passed++
                    $passedTestIds.Add($fullName)
                }
            }
            else {
                if ($faultTestIdSet.Add($fullName)) {
                    $faultTestIds.Add($fullName)
                }
            }
        }

        return [PSCustomObject]@{
            Total             = $total
            Passed            = $passed
            Failed            = $failed
            Errors            = $errors
            Skipped           = $skipped
            DurationSec       = [Math]::Round($duration, 3)
            Failures          = @($failureList)
            PassedTestIds     = @($passedTestIds)
            FaultTestIds      = @($faultTestIds)
            ParseError        = $false
            ParseErrorMessage = ''
        }
    }
    catch {
        return [PSCustomObject]@{
            Total             = 0
            Passed            = 0
            Failed            = 0
            Errors            = 0
            Skipped           = 0
            DurationSec       = 0.0
            Failures          = @()
            PassedTestIds     = @()
            FaultTestIds      = @()
            ParseError        = $true
            ParseErrorMessage = $_.Exception.Message
        }
    }
}

function Build-VcOverlayPackage {
    param(
        [Parameter(Mandatory = $true)][string]$RefSha,
        [Parameter(Mandatory = $true)][string]$HeadSha,
        [Parameter(Mandatory = $true)][string]$BasePackageDir,
        [Parameter(Mandatory = $true)][string]$DestinationDir,
        [Parameter(Mandatory = $true)][string]$EspoVersion
    )

    if (Test-Path -LiteralPath $DestinationDir) {
        Remove-QaDirectorySafe -Path $DestinationDir
    }
    Invoke-QaRobocopy -SourceDir $BasePackageDir -DestinationDir $DestinationDir -Mirror

    $appliedCount = 0
    # Unify dirty-scrubbing and HEAD..RefSha diff into ONE global 2-pass pipeline (Pass 1: ALL deletions
    # + empty-parent pruning; Pass 2: ALL blob exports) so Windows NTFS case-only renames never vanish
    # even when the working tree has dirty edits or staged case-only renames.
    $vcDeleteSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    $vcBlobSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    $vcDeleteEntries = [System.Collections.Generic.List[object]]::new()
    $vcBlobEntries = [System.Collections.Generic.List[object]]::new()

    $dirtyInfo = Get-QaDirtyOverlayPaths -RepoRoot $repoRoot
    if ($dirtyInfo.HasDirty) {
        $dirtyPreview = ($dirtyInfo.Paths | Select-Object -First 8) -join ', '
        if ($dirtyInfo.Paths.Count -gt 8) { $dirtyPreview += ", ... (+$($dirtyInfo.Paths.Count - 8) more)" }
        Write-VcLog "[WARN] Dirty working tree detected under runtime overlay paths ($($dirtyInfo.Paths.Count) path(s): $dirtyPreview). Overlays diff against HEAD; syncing dirty path(s) in isolated overlay to $($RefSha.Substring(0, 10))." 'Yellow'
        foreach ($dirtyRel in $dirtyInfo.Paths) {
            $destFile = Join-Path $DestinationDir ($dirtyRel -replace '/', '\')
            if ((Get-VcGitObjectType -GitSpec "${RefSha}:${dirtyRel}") -ceq 'blob') {
                if ($vcBlobSet.Add($dirtyRel)) {
                    $vcBlobEntries.Add([PSCustomObject]@{ Rel = $dirtyRel; Dest = $destFile })
                }
            }
            elseif ($vcDeleteSet.Add($dirtyRel)) {
                $vcDeleteEntries.Add([PSCustomObject]@{ Rel = $dirtyRel; Dest = $destFile })
            }
        }
    }

    if ($RefSha -ne $HeadSha) {
        $overlayPathspecs = @(Get-QaOverlayPathspecs)
        $diffLines = Invoke-VcGit -GitArgs (@('diff', '--name-status', '--no-renames', $HeadSha, $RefSha, '--') + $overlayPathspecs)
        foreach ($line in $diffLines) {
            if ([string]::IsNullOrWhiteSpace($line)) { continue }
            $parts = $line -split "`t", 2
            if ($parts.Count -lt 2) { continue }
            $st = $parts[0].Trim().Substring(0, 1).ToUpperInvariant()
            $relPath = $parts[1].Trim().Replace('\', '/')
            $destFile = Join-Path $DestinationDir ($relPath -replace '/', '\')
            if ($st -eq 'D') {
                if ($vcDeleteSet.Add($relPath)) {
                    $vcDeleteEntries.Add([PSCustomObject]@{ Rel = $relPath; Dest = $destFile })
                }
            }
            else {
                if ($vcBlobSet.Add($relPath)) {
                    $vcBlobEntries.Add([PSCustomObject]@{ Rel = $relPath; Dest = $destFile })
                }
            }
        }
    }

    foreach ($delEntry in $vcDeleteEntries) {
        if (Remove-QaOverlayFileAndPruneEmptyParents -PackageDir $DestinationDir -FilePath $delEntry.Dest) {
            $appliedCount++
        }
    }
    foreach ($blobEntry in $vcBlobEntries) {
        Export-VcGitBlob -GitSpec "${RefSha}:$($blobEntry.Rel)" -DestinationPath $blobEntry.Dest -PackageRoot $DestinationDir
        Format-QaOverlayExportedFile -RelativePath $blobEntry.Rel -DestinationPath $blobEntry.Dest -EspoVersion $EspoVersion
        $appliedCount++
    }

    if (($RefSha -ne $HeadSha) -or $dirtyInfo.HasDirty) {
        # Explicitly stamp isOverlay=true so an overlay/scrubbed package can never pass -SkipBuild or clean-HEAD freshness checks if stranded.
        Write-QaOverlayBuildMeta -PackageDir $DestinationDir -RefSha $RefSha -Reason 'verify-change-overlay'
    }

    $pkgAppDir = Join-Path $DestinationDir 'application'
    if (Test-Path -LiteralPath $pkgAppDir -PathType Container) {
        (Get-Item -LiteralPath $pkgAppDir).LastWriteTimeUtc = [DateTime]::UtcNow
    }
    Write-VcLog "Built isolated overlay package for $($RefSha.Substring(0, 10)) ($appliedCount file(s) overlaid vs HEAD)." 'DarkGray'
}

function Initialize-VcUnitWorkDir {
    param(
        [Parameter(Mandatory = $true)][string]$PackageSourceDir,
        [Parameter(Mandatory = $true)][string]$DestinationDir,
        [Parameter(Mandatory = $true)][string]$RefSha,
        [Parameter(Mandatory = $true)][string]$HeadSha,
        [string]$TestOverlayRefSha = '',
        [string]$PreserveRelPath = ''
    )

    $null = Invoke-QaRobocopy -SourceDir $PackageSourceDir -DestinationDir $DestinationDir -Mirror
    $null = Invoke-QaRobocopy -SourceDir (Join-Path $repoRoot 'tests\unit') -DestinationDir (Join-Path $DestinationDir 'tests\unit') -Mirror
    $integTestClassesSrc = Join-Path $repoRoot 'tests\integration\testClasses'
    if (Test-Path -LiteralPath $integTestClassesSrc -PathType Container) {
        $null = Invoke-QaRobocopy -SourceDir $integTestClassesSrc -DestinationDir (Join-Path $DestinationDir 'tests\integration\testClasses') -Mirror
    }
    $phpunitXmlSrc = Join-Path $repoRoot 'phpunit.xml'
    if (Test-Path -LiteralPath $phpunitXmlSrc -PathType Leaf) {
        Copy-Item -LiteralPath $phpunitXmlSrc -Destination (Join-Path $DestinationDir 'phpunit.xml') -Force
    }

    $preserveNorm = ''
    if (-not [string]::IsNullOrWhiteSpace($PreserveRelPath)) {
        $preserveNorm = $PreserveRelPath.Trim().Replace('\', '/').TrimEnd('/')
        while ($preserveNorm.StartsWith('./')) {
            $preserveNorm = $preserveNorm.Substring(2)
        }
    }

    $effectiveTestRef = if (-not [string]::IsNullOrWhiteSpace($TestOverlayRefSha)) { $TestOverlayRefSha } else { $RefSha }
    # Unify HEAD..effectiveTestRef diff and dirty working-tree scrub into ONE global 2-pass pipeline
    # (Pass 1: ALL deletions + empty-parent pruning; Pass 2: ALL blob exports) so Windows NTFS
    # file/directory case-only renames never vanish and preserved local -ReproTestPath is never clobbered.
    $unitDeleteSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    $unitBlobSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    $unitDeleteEntries = [System.Collections.Generic.List[object]]::new()
    $unitBlobEntries = [System.Collections.Generic.List[object]]::new()
    $preservedDirtyLocal = $false

    if ($effectiveTestRef -ne $HeadSha) {
        $unitDiffLines = Invoke-VcGit -GitArgs @('diff', '--name-status', '--no-renames', $HeadSha, $effectiveTestRef, '--', 'tests/unit/', 'tests/integration/testClasses/', 'phpunit.xml')
        foreach ($ul in $unitDiffLines) {
            if ([string]::IsNullOrWhiteSpace($ul)) { continue }
            $up = $ul -split "`t", 2
            if ($up.Count -lt 2) { continue }
            $ust = $up[0].Trim().Substring(0, 1).ToUpperInvariant()
            $urel = $up[1].Trim().Replace('\', '/')
            $udest = Join-Path $DestinationDir ($urel -replace '/', '\')
            if ($ust -eq 'D') {
                if ($unitDeleteSet.Add($urel)) {
                    $unitDeleteEntries.Add([PSCustomObject]@{ Rel = $urel; Dest = $udest })
                }
            }
            else {
                if ($unitBlobSet.Add($urel)) {
                    $unitBlobEntries.Add([PSCustomObject]@{ Rel = $urel; Dest = $udest })
                }
            }
        }
    }

    # Scrub any uncommitted tracked edits or untracked local files copied from the working tree
    # so ref-isolated unit runs never get contaminated by dirty local workspace changes.
    $dirtyStatusLines = Invoke-VcGit -GitArgs @('status', '--porcelain=v1', '-uall', '--', 'tests/unit/', 'tests/integration/testClasses/', 'phpunit.xml')
    $dirtyUnitCandidates = [System.Collections.Generic.List[string]]::new()
    foreach ($dl in $dirtyStatusLines) {
        if ([string]::IsNullOrWhiteSpace($dl) -or $dl.Length -lt 4) { continue }
        $rawPath = $dl.Substring(3).Trim()
        if ($rawPath -match '^(.+?)\s+->\s+(.+)$') {
            $dirtyUnitCandidates.Add($Matches[1].Trim().Trim('"').Replace('\', '/'))
            $dirtyUnitCandidates.Add($Matches[2].Trim().Trim('"').Replace('\', '/'))
        }
        else {
            $dirtyUnitCandidates.Add($rawPath.Trim('"').Replace('\', '/'))
        }
    }
    foreach ($drel in $dirtyUnitCandidates) {
        if ([string]::IsNullOrWhiteSpace($drel)) { continue }
        if (
            -not [string]::IsNullOrWhiteSpace($preserveNorm) -and
            ($drel -ieq $preserveNorm -or $drel.StartsWith("$preserveNorm/", [System.StringComparison]::OrdinalIgnoreCase))
        ) {
            $preservedDirtyLocal = $true
            Write-VcLog "Preserving local dirty -ReproTestPath '$drel' in isolated unit workdir." 'DarkGray'
            continue
        }
        $ddest = Join-Path $DestinationDir ($drel -replace '/', '\')
        if ((Get-VcGitObjectType -GitSpec "${effectiveTestRef}:${drel}") -ceq 'blob') {
            if ($unitBlobSet.Add($drel)) {
                $unitBlobEntries.Add([PSCustomObject]@{ Rel = $drel; Dest = $ddest })
            }
        }
        elseif ($unitDeleteSet.Add($drel)) {
            $unitDeleteEntries.Add([PSCustomObject]@{ Rel = $drel; Dest = $ddest })
        }
    }

    foreach ($uDel in $unitDeleteEntries) {
        if (
            -not [string]::IsNullOrWhiteSpace($preserveNorm) -and
            ($uDel.Rel -ieq $preserveNorm -or $uDel.Rel.StartsWith("$preserveNorm/", [System.StringComparison]::OrdinalIgnoreCase))
        ) {
            Write-VcLog "Preserving local -ReproTestPath '$($uDel.Rel)' in isolated unit workdir (not present in $($effectiveTestRef.Substring(0, 10)))." 'DarkGray'
            continue
        }
        $null = Remove-QaOverlayFileAndPruneEmptyParents -PackageDir $DestinationDir -FilePath $uDel.Dest
    }
    foreach ($uBlob in $unitBlobEntries) {
        if (
            -not [string]::IsNullOrWhiteSpace($preserveNorm) -and
            ($uBlob.Rel -ieq $preserveNorm -or $uBlob.Rel.StartsWith("$preserveNorm/", [System.StringComparison]::OrdinalIgnoreCase))
        ) {
            $isExactPreserve = ($uBlob.Rel -ceq $preserveNorm -or $uBlob.Rel.StartsWith("$preserveNorm/", [System.StringComparison]::Ordinal))
            if ($preservedDirtyLocal -or -not $isExactPreserve) {
                Write-VcLog "Skipping export of '$($uBlob.Rel)' to preserve local -ReproTestPath '$preserveNorm' in isolated unit workdir." 'DarkGray'
                continue
            }
        }
        Export-VcGitBlob -GitSpec "${effectiveTestRef}:$($uBlob.Rel)" -DestinationPath $uBlob.Dest -PackageRoot $DestinationDir
    }
}

function Sync-VcUnitWorkDirAppOverlay {
    param(
        [Parameter(Mandatory = $true)][string]$SourcePackageDir,
        [Parameter(Mandatory = $true)][string]$UnitWorkDir
    )

    foreach ($spec in @(Get-QaOverlayPathspecs)) {
        $rel = $spec.TrimEnd('/').Replace('/', '\')
        $srcPath = Join-Path $SourcePackageDir $rel
        $dstPath = Join-Path $UnitWorkDir $rel
        if ($spec.EndsWith('/')) {
            if (Test-Path -LiteralPath $srcPath -PathType Container) {
                $null = Invoke-QaRobocopy -SourceDir $srcPath -DestinationDir $dstPath -Mirror
            }
            elseif (Test-Path -LiteralPath $dstPath -PathType Container) {
                Remove-QaDirectorySafe -Path $dstPath
            }
        }
        else {
            if (Test-Path -LiteralPath $srcPath -PathType Leaf) {
                $dstParent = Split-Path -Parent $dstPath
                if (-not [string]::IsNullOrWhiteSpace($dstParent) -and -not (Test-Path -LiteralPath $dstParent -PathType Container)) {
                    New-Item -ItemType Directory -Path $dstParent -Force | Out-Null
                }
                Copy-Item -LiteralPath $srcPath -Destination $dstPath -Force
            }
            elseif (Test-Path -LiteralPath $dstPath -PathType Leaf) {
                Remove-Item -LiteralPath $dstPath -Force
            }
        }
    }
}

function Select-VcCheck3IntegrationFiles {
    param(
        [string[]]$ImpactFiles,
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [string[]]$AlreadyRunRelPaths = @(),
        [bool]$NeedsTargetOverlay = $false,
        [string[]]$HeadToTargetModifiedRelPaths = @(),
        [string[]]$HeadToTargetDeletedRelPaths = @(),
        [string[]]$TargetOnlyRelPaths = @(),
        [string[]]$ExcludedUntrackedRelPaths = @(),
        [string[]]$HeadExportRelPaths = @()
    )

    $alreadySet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($AlreadyRunRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) { [void]$alreadySet.Add($p.Replace('\', '/')) }
    }
    $modMap = [System.Collections.Generic.Dictionary[string, string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($HeadToTargetModifiedRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) {
            $normP = $p.Replace('\', '/')
            $modMap[$normP] = $normP
        }
    }
    $delSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($HeadToTargetDeletedRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) { [void]$delSet.Add($p.Replace('\', '/')) }
    }
    $targetOnlyMap = [System.Collections.Generic.Dictionary[string, string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($TargetOnlyRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) {
            $normP = $p.Replace('\', '/')
            $targetOnlyMap[$normP] = $normP
        }
    }
    $untrackedSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($ExcludedUntrackedRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) { [void]$untrackedSet.Add($p.Replace('\', '/')) }
    }
    $headExportMap = [System.Collections.Generic.Dictionary[string, string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($HeadExportRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) {
            $normP = $p.Replace('\', '/')
            $headExportMap[$normP] = $normP
        }
    }

    $localFiles = [System.Collections.Generic.List[string]]::new()
    $exportRelPaths = [System.Collections.Generic.List[string]]::new()
    $exportFromHeadRelPaths = [System.Collections.Generic.List[string]]::new()
    $skippedDeleted = [System.Collections.Generic.List[string]]::new()
    $skippedUntracked = [System.Collections.Generic.List[string]]::new()
    $seenImpRel = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)

    foreach ($impFile in @($ImpactFiles)) {
        if ([string]::IsNullOrWhiteSpace($impFile)) { continue }
        $impRel = [System.IO.Path]::GetRelativePath($RepoRootPath, $impFile).Replace('\', '/')
        if (-not $seenImpRel.Add($impRel)) {
            continue
        }
        if ($alreadySet.Contains($impRel)) {
            continue
        }
        if ($NeedsTargetOverlay -and $untrackedSet.Contains($impRel)) {
            $skippedUntracked.Add($impRel)
            continue
        }
        # Evaluate TargetRef-present paths (modified / added / case-only renamed) BEFORE $delSet
        # so Windows NTFS case-only renames (fooTest.php -> FooTest.php) export using canonical TargetRef casing.
        if ($NeedsTargetOverlay -and $modMap.ContainsKey($impRel)) {
            $exportRelPaths.Add($modMap[$impRel])
            continue
        }
        if ($targetOnlyMap.ContainsKey($impRel)) {
            if ($NeedsTargetOverlay) {
                $exportRelPaths.Add($targetOnlyMap[$impRel])
            }
            continue
        }
        if ($NeedsTargetOverlay -and $delSet.Contains($impRel) -and ($impRel -notmatch '^tests/integration/Espo/QaRegression/')) {
            $skippedDeleted.Add($impRel)
            continue
        }
        if ($NeedsTargetOverlay -and $headExportMap.ContainsKey($impRel)) {
            $exportFromHeadRelPaths.Add($headExportMap[$impRel])
        }
        else {
            $localFiles.Add($impFile)
        }
    }

    return [PSCustomObject]@{
        LocalFiles               = @($localFiles)
        ExportRelPaths           = @($exportRelPaths)
        ExportFromHeadRelPaths   = @($exportFromHeadRelPaths)
        SkippedDeletedRelPaths   = @($skippedDeleted)
        SkippedUntrackedRelPaths = @($skippedUntracked)
    }
}

function Test-VcDirtyPathsRequireTargetIsolation {
    param(
        [AllowEmptyCollection()][string[]]$StatusPorcelainLines = @()
    )

    foreach ($line in @($StatusPorcelainLines)) {
        if ([string]::IsNullOrWhiteSpace($line) -or $line.Length -lt 4) { continue }
        $rawPath = $line.Substring(3).Trim()
        $paths = [System.Collections.Generic.List[string]]::new()
        if ($rawPath -match '^(.+?)\s+->\s+(.+)$') {
            $paths.Add($Matches[1].Trim().Trim('"').Replace('\', '/'))
            $paths.Add($Matches[2].Trim().Trim('"').Replace('\', '/'))
        }
        else {
            $paths.Add($rawPath.Trim('"').Replace('\', '/'))
        }
        foreach ($rel in $paths) {
            if ([string]::IsNullOrWhiteSpace($rel)) { continue }
            if (
                (Test-QaOverlayPath -Path $rel) -or
                ($rel -match '^tests/(unit|integration)(/|$)') -or
                ($rel -ieq 'phpunit.xml')
            ) {
                return $true
            }
        }
    }

    return $false
}

function Get-VcDirtyIntegrationOverlayAdjustments {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][string[]]$TargetAllIntegrationRelPaths,
        [AllowEmptyCollection()][string[]]$HeadAllIntegrationRelPaths = @()
    )

    $targetAllMap = [System.Collections.Generic.Dictionary[string, string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($TargetAllIntegrationRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) {
            $normT = $p.Trim().Replace('\', '/')
            $targetAllMap[$normT] = $normT
        }
    }
    $headAllMap = [System.Collections.Generic.Dictionary[string, string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($HeadAllIntegrationRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) {
            $normH = $p.Trim().Replace('\', '/')
            $headAllMap[$normH] = $normH
        }
    }

    $forceExport = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $forceExportFromHead = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $forceDeleted = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $untracked = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)

    $dirtyLines = Invoke-VcGit -GitArgs @('status', '--porcelain=v1', '-uall', '--', 'tests/integration/')
    foreach ($dl in @($dirtyLines)) {
        if ([string]::IsNullOrWhiteSpace($dl) -or $dl.Length -lt 4) { continue }
        $statusCode = $dl.Substring(0, 2)
        $indexCode = $statusCode.Substring(0, 1)
        $rawPath = $dl.Substring(3).Trim()
        $candidateItems = [System.Collections.Generic.List[object]]::new()
        if ($rawPath -match '^(.+?)\s+->\s+(.+)$') {
            $candidateItems.Add([PSCustomObject]@{
                Path      = $Matches[1].Trim().Trim('"').Replace('\', '/')
                IsNewDest = $false
            })
            $candidateItems.Add([PSCustomObject]@{
                Path      = $Matches[2].Trim().Trim('"').Replace('\', '/')
                IsNewDest = ($indexCode -in @('R', 'C'))
            })
        }
        else {
            $candidateItems.Add([PSCustomObject]@{
                Path      = $rawPath.Trim('"').Replace('\', '/')
                IsNewDest = ($statusCode -eq '??' -or $indexCode -eq 'A')
            })
        }

        foreach ($item in $candidateItems) {
            $dRel = [string]$item.Path
            if ([string]::IsNullOrWhiteSpace($dRel)) { continue }
            if ($dRel -notmatch '^tests/integration/') { continue }
            if ($dRel -ieq 'tests/integration/config.php') { continue }

            if ($targetAllMap.ContainsKey($dRel)) {
                [void]$forceExport.Add($targetAllMap[$dRel])
            }
            elseif ([bool]$item.IsNewDest) {
                [void]$untracked.Add($dRel)
            }
            elseif ($headAllMap.ContainsKey($dRel) -and ($dRel -match '^tests/integration/(?:Espo/QaRegression|testClasses/Qa)/')) {
                [void]$forceExportFromHead.Add($headAllMap[$dRel])
            }
            elseif ($dRel -notmatch '^tests/integration/(?:Espo/QaRegression|testClasses/Qa)/') {
                [void]$forceDeleted.Add($dRel)
            }
        }
    }

    return [PSCustomObject]@{
        ForceExportRelPaths         = @($forceExport | Sort-Object)
        ForceExportFromHeadRelPaths = @($forceExportFromHead | Sort-Object)
        ForceDeletedRelPaths        = @($forceDeleted | Sort-Object)
        UntrackedRelPaths           = @($untracked | Sort-Object)
    }
}

function Test-VcPackageMissingOrStale {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [Parameter(Mandatory = $true)][string]$PackageDirPath
    )

    return (Test-QaBuildPackageStale -RepoRootPath $RepoRootPath -PackageDirPath $PackageDirPath)
}

function Resolve-VcImpactMapping {
    param(
        [string[]]$ChangedAppFiles,
        [string[]]$ChangedTestFiles,
        [string[]]$ExtraModuleNames,
        [string]$RepoRootPath,
        [string[]]$TargetIntegrationRelPaths = @()
    )

    $integrationRoot = Join-Path $RepoRootPath 'tests\integration\Espo'
    $qaRegRoot = Join-Path $integrationRoot 'QaRegression'

    $selectedFiles = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $targetOnlyRelPaths = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $mappingReasons = [System.Collections.Generic.List[object]]::new()
    $autoDetectedBugIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)

    $targetIntegList = [System.Collections.Generic.List[string]]::new()
    $targetIntegSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($rawTargetRel in @($TargetIntegrationRelPaths)) {
        if ([string]::IsNullOrWhiteSpace($rawTargetRel)) { continue }
        $normT = $rawTargetRel.Trim().Replace('\', '/')
        if ($normT -match '^tests/integration/Espo/.*Test\.php$' -and $targetIntegSet.Add($normT)) {
            $targetIntegList.Add($normT)
        }
    }

    $addDirFiles = {
        param([string]$DirPath, [string]$SourceItem, [string]$Reason)
        $relDir = [System.IO.Path]::GetRelativePath($RepoRootPath, $DirPath).Replace('\', '/').TrimEnd('/')
        $localCount = 0
        if (Test-Path -LiteralPath $DirPath -PathType Container) {
            $found = @(Get-QaDiscoveredTestFiles -RepoRoot $RepoRootPath -TargetPaths @($DirPath))
            foreach ($f in $found) {
                [void]$selectedFiles.Add([string]$f)
            }
            $localCount = $found.Count
        }
        $targetDirPrefix = "$relDir/"
        $targetOnlyCount = 0
        foreach ($tRel in $targetIntegList) {
            if ($tRel.StartsWith($targetDirPrefix, [System.StringComparison]::OrdinalIgnoreCase)) {
                $virtualPath = Join-Path $RepoRootPath ($tRel -replace '/', '\')
                if (-not (Test-Path -LiteralPath $virtualPath -PathType Leaf)) {
                    [void]$selectedFiles.Add($virtualPath)
                    [void]$targetOnlyRelPaths.Add($tRel)
                    $targetOnlyCount++
                }
            }
        }
        $totalMatched = $localCount + $targetOnlyCount
        if ($totalMatched -gt 0) {
            $mappingReasons.Add([PSCustomObject]@{
                Source  = $SourceItem
                Target  = "$relDir ($totalMatched file(s))"
                Reason  = $Reason
            })
        }
        return $totalMatched
    }

    $addSingleFile = {
        param([string]$FilePath, [string]$SourceItem, [string]$Reason)
        $relFile = [System.IO.Path]::GetRelativePath($RepoRootPath, $FilePath).Replace('\', '/')
        $existsLocal = Test-Path -LiteralPath $FilePath -PathType Leaf
        $existsTargetOnly = (-not $existsLocal) -and $targetIntegSet.Contains($relFile)
        if (-not $existsLocal -and -not $existsTargetOnly) { return 0 }
        [void]$selectedFiles.Add($FilePath)
        if ($existsTargetOnly) {
            [void]$targetOnlyRelPaths.Add($relFile)
        }
        $mappingReasons.Add([PSCustomObject]@{
            Source  = $SourceItem
            Target  = $relFile
            Reason  = $Reason
        })
        return 1
    }

    # Explicit -ExtraModules
    foreach ($rawMod in @($ExtraModuleNames)) {
        foreach ($part in ($rawMod -split ',')) {
            $m = $part.Trim()
            if ([string]::IsNullOrWhiteSpace($m)) { continue }
            $modDir = Join-Path $integrationRoot $m
            $modPrefix = [System.IO.Path]::GetRelativePath($RepoRootPath, $modDir).Replace('\', '/').TrimEnd('/') + '/'
            $hasTargetMod = ($targetIntegList | Where-Object { $_.StartsWith($modPrefix, [System.StringComparison]::OrdinalIgnoreCase) } | Select-Object -First 1) -ne $null
            if (-not (Test-Path -LiteralPath $modDir -PathType Container) -and -not $hasTargetMod) {
                throw "Unknown integration module '$m' in -ExtraModules (directory '$modDir' not found)."
            }
            [void](& $addDirFiles $modDir "-ExtraModules:$m" 'Explicit module override')
        }
    }

    $unmappedAppCount = 0

    foreach ($appRel in @($ChangedAppFiles)) {
        if ([string]::IsNullOrWhiteSpace($appRel)) { continue }
        $norm = $appRel.Replace('\', '/')
        $matchedAny = 0

        # Auto-detect live-HEAD bug overlaps (BUG-01..67)
        if ($norm -match 'Meeting/Where/DateTimeItemTransformer\.php$|Core/Select/Where/Item\.php$|Classes/Select/Event/PrimaryFilters/Todays\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-01-timezone-allday-date-filter')
        }
        if ($norm -match '^application/Espo/Tools/WorkingTime/|^application/Espo/Classes/Select/WorkingTimeRange/') {
            [void]$autoDetectedBugIds.Add('BUG-02-workingtime-coupled-double-bug')
        }
        if ($norm -match 'Authentication/TwoFactor/Email/Util\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-03-email-2fa-final-attempt-off-by-one')
        }
        if ($norm -match 'Select/Email/Where/ItemConverters/InFolder\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-04-email-sent-folder-group-trash-column')
        }
        if ($norm -match 'TargetList/OptOutService\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-05-targetlist-cancel-optout-wrong-hook-name')
        }
        if ($norm -match 'Tools/Import/Import\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-06-import-acl-bypass')
        }
        if ($norm -match 'Tools/Import/Service\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-07-import-service-revert-delete-acl')
        }
        if ($norm -match 'Tools/Export/Jobs/Process\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-08-export-job-deactivated-user-acl')
        }
        if ($norm -match 'Hooks/Contact/Accounts\.php$|Hooks/Account/|RecordHooks/Account/|Repositories/Account\.php$|entityDefs/(Contact|Account)\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-09-account-delete-contact-dangling-fk')
        }
        if ($norm -match 'Classes/Jobs/AuthTokenControl\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-10-authtoken-control-and-vs-or')
        }
        if ($norm -match 'Core/Job/QueueUtil\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-11-queue-dedup-wipes-all-pending')
        }
        if ($norm -match 'Core/MassAction/(MassActionFactory|Service|Jobs/Process)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-12-massaction-idle-bypass-and-inactive-user')
        }
        if ($norm -match 'recordDefs/(Team|Role|Portal|PortalRole)\.json$|RecordHooks/(Team|Role|Portal|PortalRole)/|Hooks/(Team|Role|User|Portal|PortalRole)/|Repositories/Team\.php$|Record/(Team|Role|Portal|PortalRole)/|Acl/(Table/DefaultTable|Cache/Clearer)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-13-team-delete-restore-stale-acl-cache')
        }
        if ($norm -match 'Record/User/DeletedRestorer\.php$|Repositories/User(Data)?\.php$|entityDefs/User\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-14-user-delete-restore-2fa-wiped')
        }
        if ($norm -match 'Core/Webhook/(Queue|Manager|Sender)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-15-webhook-deactivated-api-user-exfil')
        }
        if ($norm -match 'Crm/Jobs/(SubmitPopupReminders|SendEmailReminders)\.php$|Crm/Tools/Reminder/Sender/EmailReminder\.php$|Crm/Tools/Activities/PopupNotificationsProvider\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-16-reminders-deactivated-and-revoked-acl-leak')
        }
        if ($norm -match 'Core/FieldProcessing/(EmailAddress|PhoneNumber)/(Saver|AccessChecker)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-17-email-phone-scalar-wipe-and-acl-bypass')
        }
        if ($norm -match 'Core/Record/Access/LinkCheck\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-18-linkcheck-parenttype-change-bypass')
        }
        if ($norm -match 'Core/Record/Deleted/DefaultRestorer\.php$|Hooks/PipelineStage/Order\.php$|Record/Hooks/Pipeline(Stage)?/|Record/Pipeline(Stage)?/|recordDefs/Pipeline(Stage)?\.json$|Tools/Pipeline/(CacheClearer|MoveService|PipelineDataProvider)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-19-pipeline-cascade-restore-order-and-cache')
        }
        if ($norm -match 'Tools/Import/(Import|Jobs/RunIdle)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-20-import-runidle-created-by-system')
        }
        if ($norm -match 'Classes/Jobs/SendScheduledEmails\.php$|Tools/Email/SendService\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-21-scheduled-emails-deactivated-and-system-modifier')
        }
        if ($norm -match 'Classes/Jobs/SendEmailNotifications\.php$|Tools/EmailNotification/Processor\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-22-email-notifications-deactivated-and-revoked-acl-leak')
        }
        if ($norm -match 'Tools/EmailNotification/(Jobs/NotifyAboutAssignment|AssignmentProcessor|HookProcessor)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-23-assignment-notification-deactivated-and-field-acl-leak')
        }
        if ($norm -match 'Crm/Jobs/ProcessMassEmail\.php$|Crm/Tools/MassEmail/(QueueCreator|SendingProcessor|Service)\.php$|Crm/Classes/(RecordHooks|Acl)/MassEmail/|Tools/EmailTemplate/Processor\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-24-mass-email-acl-bypass-and-forbidden-field-exfil')
        }
        if ($norm -match 'Tools/Stream/(Jobs/ControlFollowers|HookProcessor)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-25-control-followers-portal-skip-cross-tenant-leak')
        }
        if ($norm -match 'Tools/UserSecurity/Password/(Jobs/SendAccessInfo|Service|RecoveryService)\.php$|Formula/Functions/ExtGroup/UserGroup/SendAccessInfoType\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-26-send-access-info-overwrites-inactive-or-api-password')
        }
        if ($norm -match 'Tools/UserSecurity/(Password/Service|RevokeAuthenticationTokensService)\.php$|Services/User\.php$|Classes/RecordHooks/User/AfterUpdate\.php$|Hooks/User/.*\.php$|Tools/OAuthServer/(AuthorizationService|UserValidation|Revoke/TokenRevokeService|Login/OAuthLogin|League/Repositories/[^/]+Repository)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-27-password-change-leaves-oauth-tokens-active')
        }
        if ($norm -match 'Tools/OAuthServer/(AuthorizationService|UserValidation|Revoke/TokenRevokeService|League/Repositories/[^/]+Repository|Scope/UserAvailableScopesFilter|Login/OAuthLogin|Record/RevokeService)\.php$|Tools/UserSecurity/RevokeAuthenticationTokensService\.php$|Classes/RecordHooks/User/AfterUpdate\.php$|Hooks/User/.*\.php$|Repositories/User\.php$|Services/User\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-28-oauth-refresh-and-deactivation-token-retention')
        }
        if ($norm -match 'Tools/UserSecurity/Password/(RecoveryService|Service)\.php$|entityDefs/PasswordChangeRequest\.json$|Entities/PasswordChangeRequest\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-29-password-recovery-accepts-deactivated-disabled-expired')
        }
        if ($norm -match 'Tools/UserSecurity/Service\.php$|Controllers/(UserSecurity|TwoFactorEmail|TwoFactorSms)\.php$|Authentication/TwoFactor/Totp/TotpUserSetup\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-30-user-security-skips-admin-password-and-superadmin-2fa')
        }
        if ($norm -match 'Modules/Crm/Tools/Activities/UpcomingService\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-31-activities-upcoming-cross-user-acl-bypass')
        }
        if ($norm -match 'Core/Action/Actions/Merge(/Merger)?\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-32-merge-links-bypass-acl-and-portal-cross-tenant')
        }
        if ($norm -match 'Modules/Crm/Tools/Meeting/Service\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-33-meeting-call-get-attendees-swapped-acl-args')
        }
        if ($norm -match 'Core/Select/Text/(Applier|FullTextSearch/DefaultDataComposer|FullTextSearch/DataComposerFactory)\.php$|Tools/GlobalSearch/Service\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-34-fulltext-and-globalsearch-bypass-field-read-acl')
        }
        if ($norm -match 'Tools/Stream/(UserRecordService|NoteAccessControl|RecordService/QueryHelper|Api/GetOwn)\.php$|Controllers/Stream\.php$|Core/(Portal/)?AclManager\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-35-user-stream-cross-user-and-own-acl-bypass')
        }
        if ($norm -match 'Tools/Stream/(GlobalRecordService|RecordService/(QueryHelper|Helper))\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-36-global-stream-leaks-read-no-related-and-emails')
        }
        if ($norm -match 'Classes/AclPortal/Note/AccessChecker\.php$|Classes/RecordHooks/Note/BeforeCreate\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-37-portal-note-create-stream-no-bypass')
        }
        if ($norm -match 'Modules/Crm/Tools/Lead/ConvertService\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-38-lead-convert-hijacks-unrelated-activities-and-edit-no-acl')
        }
        if ($norm -match 'Core/Record/Access/LinkCheck\.php$|Core/Utils/FieldUtil\.php$|Modules/Crm/Resources/metadata/entityDefs/Email\.json$|Classes/FieldValidators/LinkMultipleType\.php$|Core/FieldProcessing/Relation/LinkMultipleSaver\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-39-linkcheck-columns-bypass-and-readonly-columns')
        }
        if ($norm -match 'Core/(Portal/)?AclManager\.php$|EntryPoints/Avatar\.php$|Modules/Crm/Tools/Calendar/(Api/GetBusyRanges|Service)\.php$|Core/Console/Commands/AclCheck\.php$|Hooks/Note/WebSocketSubmit\.php$|Tools/Email/(Api/PostSendTest|SendService)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-40-batch-spa-portal-acl-avatar-busyranges-ws-sendtest')
        }
        if ($norm -match 'Tools/Notification/(RecordService|Service|GroupAllService|GroupService|AccessChecker)\.php$|Classes/Acl(Portal)?/Notification/(AccessChecker|OwnershipChecker)\.php$|Classes/AclPortal/Attachment/AccessChecker\.php$|EntryPoints/Download\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-41-portal-notification-live-note-and-attachment-acl-bypass')
        }
        if ($norm -match 'Classes/Jobs/SendScheduledEmails\.php$|Classes/RecordHooks/Email/CheckFromAddress\.php$|Tools/Email/SendService\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-42-scheduled-email-impersonation-bypass')
        }
        if ($norm -match 'Core/Currency/(Converter|Rates|CalculatorUtil)\.php$|Core/Field/Currency(\.php$|/)|Core/Action/Actions/ConvertCurrency\.php$|Core/MassAction/Actions/MassConvertCurrency\.php$|Tools/Currency/Conversion/|Core/ORM/QueryComposer/Part/FunctionConverters/CurrencyRate\.php$|Core/Utils/Currency/DatabasePopulator\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-43-currency-convert-scientific-negative-and-mass-continue')
        }
        if ($norm -match 'Controllers/Preferences\.php$|Tools/App/PreferencesService\.php$|Repositories/Preferences\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-44-preferences-body-id-cross-user-overwrite')
        }
        if ($norm -match 'Core/Select/Where/(Applier|Checker|Converter|ItemGeneralConverter|Scanner)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-45-where-dotted-relation-acl-and-field-bypass')
        }
        if ($norm -match 'Tools/Email/(Api/PostImportEml|ImportEmlService)\.php$|Core/Mail/Importer/(DefaultImporter|(Default)?ParentFinder)\.php$|Classes/Acl/ImportEml/AccessChecker\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-46-import-eml-secret-parent-and-acl-bypass')
        }
        if ($norm -match 'Controllers/Note\.php$|Classes/Acl(Portal)?/Note/AccessChecker\.php$|Tools/Stream/(RecordService|NoteAccessControl)\.php$|Tools/Export/(Service|Export)\.php$|Core/Select/AccessControl/Filters/OnlyOwn\.php$|Resources/metadata/(recordDefs|selectDefs)/Note\.json$|Classes/Select/Note/') {
            [void]$autoDetectedBugIds.Add('BUG-47-note-export-list-and-portal-acl-bypass')
        }
        if ($norm -match 'Resources/metadata/recordDefs/(Attachment|Email)\.json$|Classes/Record/Attachment/(UpdateInputFilter|CreateInputFilter)\.php$|Classes/RecordHooks/(Attachment/(BeforeUpdate|BeforeDelete)|Email/(AfterUpdate|BeforeLink))\.php$|Tools/Attachment/UploadService\.php$|Core/Record/Access/LinkCheck\.php$|Tools/Email/SendService\.php$|Services/Email\.php$|Classes/MassAction/Attachment/MassDelete\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-48-email-attachment-mutation-and-link-acl-bypass')
        }
        if ($norm -match 'Controllers/(ExternalAccount|Integration)\.php$|Services/(ExternalAccount|Integration)\.php$|Tools/ExternalAccount/(Service|OAuthService)\.php$|Entities/(ExternalAccount|Integration)\.php$|Classes/Acl/ExternalAccount/AccessChecker\.php$|Resources/metadata/(aclDefs|recordDefs)/(ExternalAccount|Integration)\.json$|Core/Htmlizer/Htmlizer\.php$|Tools/EmailTemplate/Processor\.php$|Tools/DataPrivacy/Erasor\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-49-external-account-integration-acl-and-token-theft')
        }
        if ($norm -match '(Controllers|Services|Repositories|Entities)/DashboardTemplate\.php$|Tools/Dashboard/Service\.php$|Classes/Acl/DashboardTemplate/AccessChecker\.php$|Resources/metadata/(scopes|aclDefs|recordDefs|entityDefs)/DashboardTemplate\.json$|Core/Acl/Table/DefaultTable\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-50-dashboard-template-scoped-admin-acl-bypass')
        }
        if ($norm -match 'Tools/Attachment/(UploadUrlService|Checker)\.php$|Tools/Pdf/Dompdf/ImageSourceProvider\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-51-upload-url-raw-filename-copy-dompdf-and-varchar-overflow')
        }
        if ($norm -match 'Tools/DataPrivacy/Erasor\.php$|Controllers/DataPrivacy\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-52-dataprivacy-erasor-composite-field-edit-acl-bypass')
        }
        if ($norm -match 'Core/Duplicate/(Finder|WhereBuilderFactory)\.php$|Classes/DuplicateWhereBuilders/(General|Person|Company|Name)\.php$|Modules/Crm/Tools/Lead/ConvertService\.php$|Tools/Import/(Import|Jobs/RunIdle)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-53-duplicate-check-acl-bypass-and-read-no-exfil')
        }
        if ($norm -match '(Services|Core/Controllers)/RecordTree\.php$|Core/Repositories/CategoryTree\.php$|Tools/CategoryTree/(MoveService|Move/LoopReferenceChecker)\.php$|Modules/Crm/Resources/metadata/entityDefs/(KnowledgeBaseCategory|DocumentFolder)\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-54-record-tree-acl-move-and-children-link-bypass')
        }
        if ($norm -match 'Core/Select/Order/(Applier|MetadataProvider)\.php$|Core/Acl/Map/DataBuilder\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-55-order-applier-and-email-string-field-read-acl-bypass')
        }
        if ($norm -match 'Classes/Select/Email/(TextFilter|Where/ItemConverters/EmailAddressEquals)\.php$|Core/Select/Where/Checker\.php$|Core/Select/Text/(Applier|MetadataProvider)\.php$|Resources/metadata/fields/phone\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-56-email-textfilter-and-foreign-field-read-acl-bypass')
        }
        if ($norm -match 'Core/Action/Actions/Merge(/Merger)?\.php$|Core/Record/Access/LinkCheck\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-57-merge-portaluser-file-optedout-and-notes-stream-residuals')
        }
        if ($norm -match '(Repositories|Entities)/ArrayValue\.php$|Resources/metadata/entityDefs/ArrayValue\.json$|Core/FieldProcessing/MultiEnum/Saver\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-58-arrayvalue-numeric-string-coercion-and-truncation-loss')
        }
        if ($norm -match 'Tools/Notification/(RecordService|Service|GroupAllService|GroupService|AccessChecker)\.php$|Classes/Acl(Portal)?/Notification/(AccessChecker|OwnershipChecker)\.php$|Tools/Stream/(RecordService|NoteAccessControl)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-59-notification-nonnote-stream-oracles-and-preparenote-related-leak')
        }
        if ($norm -match 'Tools/Pipeline/MoveService\.php$|Tools/OAuth/(TokensProvider|TokenSetter)\.php$|Entities/Email\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-60-pipeline-oauth-forupdate-drain-and-email-bodyplain-resurrection')
        }
        if ($norm -match 'Core/Record/(Service|ConcurrencyControl/OptimisticProcessor)\.php$|Resources/metadata/entityDefs/User\.json$|Tools/Import/Import\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-61-optimistic-conflict-and-import-float-like-acl-bypass')
        }
        if ($norm -match 'Core/FieldProcessing/Reminder/(Loader|Saver)\.php$|Modules/Crm/Entities/Reminder\.php$|Modules/Crm/Resources/metadata/recordDefs/(Meeting|Call|Task)\.json$|Core/Templates/Metadata/Event/recordDefs\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-62-reminder-saver-duplicate-and-custom-wipe')
        }
        if ($norm -match 'Modules/Crm/Tools/Opportunity/Report/(ByLeadSource|ByStage|SalesByMonth|SalesPipeline|Util|DateRange)\.php$|Modules/Crm/Controllers/Opportunity\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-63-opportunity-reports-field-read-and-team-acl-bypass')
        }
        if ($norm -match 'Modules/Crm/Tools/TargetList/(RecordService|MetadataProvider)\.php$|Modules/Crm/Controllers/TargetList\.php$|Modules/Crm/Resources/metadata/(scopes|recordDefs)/TargetList\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-64-targetlist-unlinkall-foreign-scope-and-record-acl-bypass')
        }
        if ($norm -match 'Modules/Crm/Business/Event/(Invitations|Ics)\.php$|Modules/Crm/Tools/Meeting/(InvitationService|Invitation/Sender)\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-65-meeting-invitation-ics-acl-leak-and-status-wipe')
        }
        if ($norm -match 'Modules/Crm/Tools/Activities/(Api/GetComposeAddressList|ComposeEmailService)\.php$|Tools/Email/EmailAddressEntityPair\.php$') {
            [void]$autoDetectedBugIds.Add('BUG-66-compose-address-list-parent-link-and-name-acl-bypass')
        }
        if ($norm -match 'Tools/User/Api/PutTeamUserPosition\.php$|(Services|Repositories)/User\.php$|Repositories/Team\.php$|Classes/FieldValidators/User/|Classes/FieldSanitizers/User/|Classes/RecordHooks/User/|Hooks/User/|Classes/RecordHooks/Team/UnsetUserDefaultTeam\.php$|Classes/MassAction/User/MassUpdate\.php$|Classes/Record/User/InputFilter\.php$|Resources/metadata/(entityDefs|recordDefs)/User\.json$') {
            [void]$autoDetectedBugIds.Add('BUG-67-user-team-position-allowlist-and-dangling-default-team-bypass')
        }

        # 1. Exact stem match: application/Espo/<Sub>/<Class>.php -> tests/integration/Espo/<Sub>/<Class>Test.php
        if ($norm -match '^application/Espo/(.+)\.php$') {
            $stem = $Matches[1]
            $exactTest = Join-Path $integrationRoot (($stem -replace '/', '\') + 'Test.php')
            $matchedAny += (& $addSingleFile $exactTest $norm 'Direct class-to-test stem match')
        }

        # 2. High-precision domain rules
        if ($norm -match '^application/Espo/Tools/Import/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Import') $norm 'Import tool tests')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\DuplicateFindTest.php') $norm 'Record DuplicateFind integration test (Import)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm 'QA Import/Export regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Import)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Multi-process Import regression')
        }
        elseif ($norm -match '^application/Espo/Tools/Export/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Export') $norm 'Export integration tests')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm 'QA Import/Export regression')
        }
        elseif (($norm -cmatch 'Currency|AmountWeightedConverted') -or ($norm -cmatch '/(?:currency|currencyConversion|currencyConverted|rangeCurrency)\.json$')) {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Currency') $norm 'Currency integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm 'Actions integration tests (Currency)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Field\ValueObjectTest.php') $norm 'Core Field ValueObject currency tests')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Utils\Database\Fields\CurrencyFieldTest.php') $norm 'CurrencyField DB integration tests')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Formula\FormulaTest.php') $norm 'Formula currency tests')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Currency concurrency regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA CurrencyRate/DatabasePopulator/Currency VO regression')
            if ($norm -match 'FieldValidators/Settings/|Tools/Currency/(SyncManager|RateService)\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (Currency Settings/SyncManager)')
                if ($norm -match 'FieldValidators/Settings/') {
                    $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm 'FieldValidation integration tests (CurrencyList validator)')
                }
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings currency security regression')
            }
        }
        elseif ($norm -match '^application/Espo/(Tools/Attachment/|Hooks/Attachment/|(Classes/)?RecordHooks/Attachment/|(Classes/)?Record/Attachment/|Classes/Acl(Portal)?/Attachment/|Classes/MassAction/Attachment/|(.+/)?Duplicate/Attachment|Classes/FieldDuplicators/Attachment|Resources/metadata/(recordDefs|entityDefs|aclDefs)/Attachment\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests')
            if ($norm -match 'AclPortal') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (AclPortal Attachment)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream/Portal Note-Attachment ACL regression (AclPortal Attachment)')
            }
            if ($norm -match 'Tools/Attachment/(UploadUrlService|Checker|DetailsObtainer|Service)\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (Attachment image/URL)')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment security regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Chunked Upload regression (Attachment)')
        }
        elseif ($norm -match '^application/Espo/EntryPoints/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'EntryPoints') $norm 'EntryPoints integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\EntryPoint') $norm 'EntryPoint integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (EntryPoints)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (EntryPoints)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA EntryPoint/Attachment security regression')
        }
        elseif ($norm -match '^application/Espo/Tools/Notification/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Notification') $norm 'Core/Notification integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (Notification)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Note') $norm 'Note integration tests (Notification)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (Notification)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Notification)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream/Portal/Notification regression')
        }
        elseif ($norm -match '^application/Espo/Tools/App/Settings|Core/Utils/Config') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\App') $norm 'Tools/App integration tests')
            if ($norm -match 'Core/Utils/Config') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Security') $norm 'Core/Security integration tests (ConfigWriter/Config)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User/ExternalAccount integration tests (ConfigWriter/Config)')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings security regression')
        }
        elseif ($norm -match '^application/Espo/(Controllers/Preferences\.php$|Tools/App/PreferencesService\.php$|Repositories/Preferences\.php$|Entities/Preferences\.php$|Classes/Acl(Portal)?/Preferences/|Resources/metadata/(recordDefs|aclDefs|entityAcl|entityDefs|scopes)/Preferences\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\App') $norm 'Tools/App integration tests (Preferences)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (Preferences)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (Preferences)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Preferences)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Preferences lifecycle/ACL regression')
        }
        elseif ($norm -match '^application/Espo/((Controllers|Services|Repositories|Entities)/DashboardTemplate\.php$|Tools/Dashboard/Service\.php$|Classes/Acl/DashboardTemplate/AccessChecker\.php$|Resources/metadata/(scopes|aclDefs|recordDefs|entityDefs)/DashboardTemplate\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (DashboardTemplate)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (DashboardTemplate)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (DashboardTemplate)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA DashboardTemplate controller/ACL regression')
        }
        elseif ($norm -match '^application/Espo/(Tools/DataPrivacy/|Controllers/DataPrivacy\.php$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (DataPrivacy)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Security') $norm 'Core/Security integration tests (DataPrivacy)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Job\JobTest.php') $norm 'Core/Job Erasor integration tests (DataPrivacy)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'User\ExternalAccountTest.php') $norm 'User ExternalAccount Erasor integration tests (DataPrivacy)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA DataPrivacy Erasor regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (DataPrivacy)')
        }
        elseif ($norm -match '^application/Espo/Resources/metadata/authenticationMethods/[^/]+\.json$') {
            if ($norm -match '/OAuth\.json$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm 'OAuthServer integration tests (OAuth authenticationMethod)')
            }
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (authenticationMethods)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (authenticationMethods)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA OAuth2/Auth security regression (authenticationMethods)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (authenticationMethods)')
        }
        elseif ($norm -match '^application/Espo/(Controllers|Services|Repositories|Entities|Hooks|Classes/(Acl|Select)|Resources/metadata/(recordDefs|selectDefs|entityAcl|aclDefs|scopes|entityDefs))/OAuth(AccessToken|RefreshToken|AuthorizationCode|Client|ClientSecret)(\.php|\.json|/|$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm 'OAuthServer integration tests (OAuth entity)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA OAuthServer PKCE/scope/revoke regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (OAuth entity)')
        }
        elseif ($norm -match '^application/Espo/(Tools/Stream/|Classes/Acl(Portal)?/Note/|Classes/Select/Note/|Classes/Record/Note/|Classes/RecordHooks/Note/|Hooks/Note/|(Controllers|Services|Repositories|Entities)/(Stream|Note)\.php$|Resources/metadata/(recordDefs|selectDefs|aclDefs|entityAcl|entityDefs|scopes)/Note\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Note') $norm 'Note integration tests')
            if ($norm -match 'AclPortal') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream/Portal regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Note/Stream)')
        }
        elseif ($norm -match '^application/Espo/Tools/WorkingTime/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\WorkingTime') $norm 'WorkingTime integration tests')
        }
        elseif ($norm -match '^application/Espo/Core/(Acl(\.php$|/)|AclManager\.php$|Portal/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Role') $norm 'Role integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User/ACL integration tests')
            if ($norm -match 'Core/Portal/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (Core/Portal)')
            }
            if ($norm -match 'Core/Acl/SystemRestriction\.php$') {
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Formula\FormulaTest.php') $norm 'Formula integration tests (SystemRestriction)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Security') $norm 'Core/Security integration tests (SystemRestriction)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (SystemRestriction)')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression')
        }
        elseif ($norm -match '^application/Espo/Core/Select/|Where/.*DateTime|Where/Item\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core Select integration tests')
            if ($norm -match 'Core/Select/Text/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'GlobalSearch') $norm 'GlobalSearch integration tests')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Timezone/Date regression')
        }
        elseif ($norm -match '^application/Espo/Core/Record/|Core/ORM/|ORM/Mapper/|Classes/Jobs/Cleanup\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record service integration tests')
            if ($norm -match '^application/Espo/Core/Record/Access/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Record/Access)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Record/Access)')
                if ($norm -match 'WysiwygCheck\.php$') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (WysiwygCheck)')
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (WysiwygCheck)')
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (WysiwygCheck)')
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment security regression (WysiwygCheck)')
                }
            }
            if ($norm -match '^application/Espo/Core/Record/ConcurrencyControl/') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Multi-process concurrency regression (ConcurrencyControl)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (ConcurrencyControl)')
            }
            if ($norm -match '^application/Espo/Core/Record/Service\.php$') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Record/Service)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Multi-process concurrency regression (Core/Record/Service)')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency/OCC regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteOrphanRegressionTest.php') $norm 'QA Cascade/Orphan regression')
        }
        elseif ($norm -match '^application/Espo/(Core/FieldValidation/|Classes/FieldValidators/)') {
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm 'FieldValidation integration tests')
            if ($norm -match 'FieldValidators/Settings/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (FieldValidators/Settings)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings validation regression')
            }
        }
        elseif ($norm -match '^application/Espo/Core/Formula/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Formula') $norm 'Formula integration tests')
            if ($norm -match 'Core/Formula/Functions/ExtGroup/PdfGroup/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (Formula PdfGroup)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA PDF formula regression')
            }
        }
        elseif ($norm -match '^application/Espo/(Classes/Select/Email/|Classes/FieldProcessing/Email/|Tools/Email/|Tools/EmailFolder/|Classes/RecordHooks/Email/|Classes/Jobs/SendScheduledEmails\.php$|(Modules/Crm/)?Resources/metadata/(recordDefs|entityDefs|aclDefs)/Email\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Email') $norm 'Tools/Email integration tests')
            if ($norm -match '^application/Espo/Classes/Select/Email/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'GlobalSearch') $norm 'GlobalSearch integration tests (Classes/Select/Email)')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Email folder regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Email/Attachment security regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Email)')
        }
        elseif ($norm -match 'TargetList') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Modules\Crm') $norm 'CRM integration tests (TargetList, incl. TargetRef branch-only)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (TargetList)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (TargetList)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (TargetList)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA TargetList opt-out regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (TargetList)')
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/.*MassEmail') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Modules\Crm') $norm 'CRM MassEmail integration tests (incl. TargetRef branch-only)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (MassEmail)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (MassEmail)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (MassEmail)')
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/(Jobs/(SubmitPopupReminders|SendEmailReminders)\.php$|Tools/Reminder/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Modules\Crm') $norm 'CRM Reminder integration tests (incl. TargetRef branch-only)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\FieldProcessing\ReminderTest.php') $norm 'Core/FieldProcessing Reminder integration test')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (Reminder)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Activities') $norm 'Tools/Activities integration tests (Reminder)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (Reminder)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (Reminder)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Reminder)')
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/Business/Event/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Modules\Crm') $norm 'CRM Event/Invitations integration tests (incl. TargetRef branch-only)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (CRM Business/Event)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Activities') $norm 'Tools/Activities integration tests (CRM Business/Event)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (CRM Business/Event)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Email') $norm 'Tools/Email integration tests (CRM Business/Event)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (CRM Business/Event)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment/Email security regression (CRM Business/Event)')
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/.*/(Account|Contact|Opportunity|Lead|Case|CaseObj|Meeting|Task|Call|Activities|Calendar)(/|\.php$|\.json$)') {
            $ent = $Matches[1]
            $entDir = if ($ent -eq 'CaseObj') { 'Case' } else { $ent }
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $entDir) $norm "CRM $entDir integration tests")
            if ($ent -in @('Meeting', 'Call', 'Activities', 'Calendar')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm "CRM $entDir -> Event integration tests")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Activities') $norm "CRM $entDir -> Tools/Activities integration tests")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (CRM $entDir)")
            }
            if ($ent -eq 'Calendar') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (CRM Calendar)')
            }
            if ($ent -in @('Meeting', 'Task', 'Call', 'Calendar')) {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Date/TZ regression')
            }
            if ($ent -in @('Account', 'Contact', 'Opportunity')) {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteOrphanRegressionTest.php') $norm 'QA Cascade/Orphan regression')
            }
            if ($norm -match '/Classes/Select/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm "Core/Select integration tests (CRM $entDir Select)")
            }
            if ($norm -match '/Classes/FieldValidators/') {
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm "FieldValidation integration tests (CRM $entDir FieldValidators)")
            }
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/Classes/Select/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (Modules/Crm/Classes/Select)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Modules/Crm/Classes/Select)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Modules/Crm/Classes/Select)')
            if ($norm -match '/(KnowledgeBaseArticle|Document)/') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Search regression (Modules/Crm/Classes/Select)')
            }
            if ($norm -match '/EmailQueueItem/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (Modules/Crm/Classes/Select/EmailQueueItem)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (EmailQueueItem)')
            }
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/EntryPoints/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (Modules/Crm/EntryPoints)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\EntryPoint') $norm 'Core/EntryPoint integration tests (Modules/Crm/EntryPoints)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Unsubscribe/OptOut regression (Modules/Crm/EntryPoints)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Modules/Crm/EntryPoints)')
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/Classes/FormulaFunctions/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Formula') $norm 'Core/Formula integration tests (Modules/Crm/Classes/FormulaFunctions)')
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/Classes/FieldValidators/') {
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm 'FieldValidation integration tests (Modules/Crm/Classes/FieldValidators)')
            if ($norm -match '/Event/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (Modules/Crm FieldValidators)')
            }
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/.*/(Campaign|CampaignLogRecord|CampaignTrackingUrl|Document|KnowledgeBase|KnowledgeBaseArticle|EmailQueueItem|Target|Reminder)(/|\.php$|\.json$)') {
            $crmEnt = $Matches[1]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (CRM $crmEnt)")
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (CRM $crmEnt)")
            if ($crmEnt -in @('Campaign', 'CampaignLogRecord', 'CampaignTrackingUrl')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm "Tools/Pdf integration tests (CRM $crmEnt)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm "QA Campaign/TargetList regression (CRM $crmEnt)")
            }
            elseif ($crmEnt -in @('Document', 'KnowledgeBase', 'KnowledgeBaseArticle')) {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm "QA ORM Select/Search regression (CRM $crmEnt)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm "QA Attachment/Document security regression (CRM $crmEnt)")
            }
            elseif ($crmEnt -eq 'EmailQueueItem') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (CRM EmailQueueItem)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (CRM EmailQueueItem)')
            }
            elseif ($crmEnt -eq 'Reminder') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (CRM Reminder)')
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\FieldProcessing\ReminderTest.php') $norm 'Core/FieldProcessing Reminder integration test (CRM Reminder)')
            }
        }
        elseif ($norm -match '^application/Espo/Modules/Crm/Tools/EmailAddress/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (Modules/Crm/Tools/EmailAddress)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Modules/Crm/Tools/EmailAddress)')
        }
        elseif ($norm -match '^application/Espo/(Tools/UserSecurity/|Controllers/(UserSecurity|TwoFactorEmail|TwoFactorSms)\.php$|Entities/PasswordChangeRequest\.php$|Resources/metadata/(entityDefs|recordDefs)/PasswordChangeRequest\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\UserSecurity') $norm 'Tools/UserSecurity integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Password') $norm 'Password integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm 'OAuthServer integration tests')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (UserSecurity)')
        }
        elseif ($norm -match '^application/Espo/(Services|Controllers|Repositories|Entities|Hooks|Tools|Classes/Acl|Resources/metadata/(recordDefs|aclDefs|entityAcl))/(ExternalAccount|Integration)(/|\.php$|\.json$)') {
            $extMod = $Matches[3]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $extMod) $norm "$extMod integration tests")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot "Tools\$extMod") $norm "Tools/$extMod integration tests")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (ExternalAccount/Integration)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (ExternalAccount/Integration)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm 'OAuthServer integration tests (ExternalAccount/Integration)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings/ExternalAccount security regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (ExternalAccount/Integration)')
        }
        elseif ($norm -match '^application/Espo/Resources/metadata/(recordDefs|entityDefs|aclDefs)/Team\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Team metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Role') $norm 'Role integration tests (Team metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (Team metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Team metadata)')
        }
        elseif ($norm -match '^application/Espo/(Hooks/Pipeline(Stage)?/|Classes/Record/Hooks/Pipeline(Stage)?/|Resources/metadata/(recordDefs|entityDefs|aclDefs|scopes|selectDefs)/Pipeline(Stage)?\.json$)') {
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteOrphanRegressionTest.php') $norm 'QA PipelineStage/Orphan regression')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA PipelineStage/Restore regression')
        }
        elseif ($norm -match '^application/Espo/Tools/([A-Za-z0-9_]+)/') {
            $toolSub = $Matches[1]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot "Tools\$toolSub") $norm "Tools/$toolSub integration tests")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $toolSub) $norm "$toolSub integration tests")
            if ($toolSub -eq 'EntityManager') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\EntityTypeManager') $norm 'Tools/EntityTypeManager integration tests (EntityManager)')
            }
            elseif ($toolSub -eq 'OAuthServer') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA OAuthServer PKCE/scope/revoke regression')
            }
            elseif ($toolSub -eq 'User') {
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm 'FieldValidation integration tests (Tools/User)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/User)')
            }
            elseif ($toolSub -eq 'EmailTemplate') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (EmailTemplate)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Secret/Template security regression (EmailTemplate)')
            }
            elseif ($toolSub -eq 'Pdf') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (Tools/Pdf)')
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\WysiwygInlineAttachmentTest.php') $norm 'Record WysiwygInlineAttachment integration tests (Tools/Pdf)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment security regression (Tools/Pdf)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/Pdf)')
            }
            elseif ($toolSub -eq 'GlobalSearch') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (Tools/GlobalSearch)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Search regression (Tools/GlobalSearch)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/GlobalSearch)')
            }
            elseif ($toolSub -eq 'EmailNotification') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (EmailNotification)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Notification') $norm 'Core/Notification integration tests (EmailNotification)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (EmailNotification)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (EmailNotification)')
            }
            elseif ($toolSub -eq 'MassUpdate') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm 'Actions integration tests (Tools/MassUpdate)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Tools/MassUpdate)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/MassUpdate)')
            }
            elseif ($toolSub -eq 'Formula') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Formula') $norm 'Core/Formula integration tests (Tools/Formula)')
            }
            elseif ($toolSub -eq 'ExportCustom') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Export') $norm 'Export integration tests (Tools/ExportCustom)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm 'QA Import/Export regression (Tools/ExportCustom)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/ExportCustom)')
            }
            elseif ($toolSub -eq 'LinkManager') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\EntityTypeManager') $norm 'Tools/EntityTypeManager integration tests (Tools/LinkManager)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\FieldManager') $norm 'Tools/FieldManager integration tests (Tools/LinkManager)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Tools/LinkManager)')
            }
            elseif ($toolSub -eq 'EmailAccount') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (Tools/EmailAccount)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Email') $norm 'Tools/Email integration tests (Tools/EmailAccount)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Mail') $norm 'Core/Mail integration tests (Tools/EmailAccount)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA EmailAccount security regression')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/EmailAccount)')
            }
            elseif ($toolSub -in @('EmailAddress', 'PhoneNumber')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests (Tools/$toolSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (Tools/$toolSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm "Core/FieldProcessing integration tests (Tools/$toolSub)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (Tools/$toolSub)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm "QA Duplicate/Merge regression (Tools/$toolSub)")
            }
            elseif ($toolSub -in @('OAuth', 'Oidc', 'Captcha', 'Api')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm "Core/Authentication integration tests (Tools/$toolSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm "UserSecurity integration tests (Tools/$toolSub)")
                if ($toolSub -in @('OAuth', 'Oidc')) {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm "Tools/OAuthServer integration tests (Tools/$toolSub)")
                }
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm "QA Auth/OAuth security regression (Tools/$toolSub)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (Tools/$toolSub)")
            }
            elseif ($toolSub -in @('Layout', 'LayoutManager', 'PopupNotification', 'AdminNotifications')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (Tools/$toolSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm "Core/Acl integration tests (Tools/$toolSub)")
                if ($toolSub -in @('PopupNotification', 'AdminNotifications')) {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm "Tools/Notification integration tests (Tools/$toolSub)")
                }
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (Tools/$toolSub)")
            }
        }
        elseif ($norm -match '^application/Espo/Core/([A-Za-z0-9_]+)/') {
            $coreSub = $Matches[1]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot "Core\$coreSub") $norm "Core/$coreSub integration tests")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $coreSub) $norm "$coreSub integration tests (Core/$coreSub)")
            if ($coreSub -eq 'Action') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm 'Actions integration tests (Core/Action)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/Action)')
            }
            elseif ($coreSub -eq 'Api') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (Core/Api)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (Core/Api)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Api)')
            }
            elseif ($coreSub -eq 'FileStorage') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (Core/FileStorage)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment security regression (Core/FileStorage)')
            }
            elseif ($coreSub -eq 'Upgrades') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Upgrade') $norm 'Upgrade integration tests (Core/Upgrades)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Extension') $norm 'Extension integration tests (Core/Upgrades)')
            }
            elseif ($coreSub -eq 'FieldSanitize') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/FieldSanitize)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (Core/FieldSanitize)')
            }
            elseif ($coreSub -eq 'Hook') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (Core/Hook)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/Hook)')
            }
            elseif ($coreSub -in @('Controllers', 'Templates')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (Core/$coreSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm "Core/Acl integration tests (Core/$coreSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm "ORM integration tests (Core/$coreSub)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (Core/$coreSub)")
            }
            elseif ($coreSub -in @('ApplicationRunners', 'Session', 'Loaders')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm "Core/Authentication integration tests (Core/$coreSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm "Core/Acl integration tests (Core/$coreSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm "UserSecurity integration tests (Core/$coreSub)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm "QA Auth/Session regression (Core/$coreSub)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (Core/$coreSub)")
            }
            elseif ($coreSub -eq 'ExternalAccount') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (Core/ExternalAccount)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm 'OAuthServer integration tests (Core/ExternalAccount)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA ExternalAccount security regression (Core/ExternalAccount)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/ExternalAccount)')
            }
            elseif ($coreSub -eq 'Cleanup') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests (Core/Cleanup)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (Core/Cleanup)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteOrphanRegressionTest.php') $norm 'QA Cascade/Orphan regression (Core/Cleanup)')
            }
            elseif ($coreSub -eq 'Console') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Commands') $norm 'Commands integration tests (Core/Console)')
            }
            elseif ($coreSub -in @('Container', 'Application')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Binding') $norm "Core/Binding integration tests (Core/$coreSub)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm "Core/Rebuild integration tests (Core/$coreSub)")
            }
            elseif ($coreSub -eq 'PhoneNumber') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/PhoneNumber)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (Core/PhoneNumber)')
            }
            elseif ($coreSub -eq 'WebSocket') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (Core/WebSocket)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (Core/WebSocket)')
            }
            elseif ($coreSub -eq 'Utils' -and $norm -match '^application/Espo/Core/Utils/Acl/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Core/Utils/Acl)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Role') $norm 'Role integration tests (Core/Utils/Acl)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (Core/Utils/Acl)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (Core/Utils/Acl)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Utils/Acl)')
            }
        }
        elseif ($norm -match '^application/Espo/Classes/Cleanup/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests (Classes/Cleanup)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (Classes/Cleanup)')
            if ($norm -match 'PasswordChangeRequests\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Password') $norm 'Password integration tests (Classes/Cleanup)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (Classes/Cleanup)')
            }
            elseif ($norm -match 'TwoFactorCodes\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (Classes/Cleanup)')
            }
            elseif ($norm -match 'WebhookQueue\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Webhook') $norm 'Webhook integration tests (Classes/Cleanup)')
            }
            elseif ($norm -match 'Exports\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Export') $norm 'Export integration tests (Classes/Cleanup)')
            }
            elseif ($norm -match 'Audit\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (Classes/Cleanup)')
            }
        }
        elseif ($norm -match '^application/Espo/Classes/FieldSanitizers/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Classes/FieldSanitizers)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (Classes/FieldSanitizers)')
        }
        elseif ($norm -match '^application/Espo/Classes/ConsoleCommands/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Commands') $norm 'Commands integration tests (Classes/ConsoleCommands)')
            if ($norm -match '(CronRun|Job|PopulateScheduledJobs)\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests (ConsoleCommands)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (ConsoleCommands)')
            }
            elseif ($norm -match 'Import\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Import') $norm 'Tools/Import integration tests (ConsoleCommands/Import)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm 'QA Import/Export regression (ConsoleCommands/Import)')
            }
            elseif ($norm -match '(PopulateArrayValues|RebuildCategoryPaths)\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (ConsoleCommands)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Tree/ArrayValue regression (ConsoleCommands)')
            }
        }
        elseif ($norm -match '^application/Espo/Core/Application\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Core/Application)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Core/Application)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Binding') $norm 'Core/Binding integration tests (Core/Application)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Application)')
        }
        elseif ($norm -match '^application/Espo/Classes/FieldDuplicators/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Classes/FieldDuplicators)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (Classes/FieldDuplicators)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment/Wysiwyg security regression (Classes/FieldDuplicators)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Classes/FieldDuplicators)')
        }
        elseif ($norm -match '^application/Espo/Core/(ApplicationUser|ApplicationState)\.php$|^application/Espo/Resources/routes\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (AppUser/State/routes)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (AppUser/State/routes)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (AppUser/State/routes)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (AppUser/State/routes)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Auth security regression (AppUser/State/routes)')
        }
        elseif ($norm -match '^application/Espo/Core/(HookManager|DataManager)\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (HookManager/DataManager)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (HookManager/DataManager)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (HookManager/DataManager)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (HookManager/DataManager)')
        }
        elseif ($norm -match '^application/Espo/Resources/defaults/(config|systemConfig)\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (defaults config)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (defaults config)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (defaults config)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings security regression (defaults config)')
        }
        elseif ($norm -match '^application/Espo/(Controllers|Services|Repositories|Entities|Hooks|RecordHooks|Classes/RecordHooks|Classes/Record|Classes/MassAction|Classes/FieldProcessing|Classes/Select)/([A-Za-z0-9_]+)(\.php|/|$)') {
            $layerName = $Matches[1]
            $entName = $Matches[2]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $entName) $norm "$entName integration tests ($layerName)")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot "Tools\$entName") $norm "Tools/$entName integration tests ($layerName)")
            if ($layerName -eq 'Classes/Record') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests ($layerName/$entName)")
            }
            elseif ($layerName -eq 'Classes/MassAction') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm "Actions integration tests ($layerName/$entName)")
            }
            elseif ($layerName -eq 'Classes/FieldProcessing') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm "Core/FieldProcessing integration tests ($layerName/$entName)")
            }
            elseif ($layerName -eq 'Classes/Select') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm "Core/Select integration tests ($layerName/$entName)")
                if ($entName -eq 'Event') {
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Timezone/Date regression (Classes/Select/Event)')
                }
                elseif ($entName -in @('EmailFolder', 'GroupEmailFolder')) {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests ($layerName/$entName)")
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Email') $norm "Tools/Email integration tests ($layerName/$entName)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm "QA Email folder regression ($layerName/$entName)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
                }
                elseif ($entName -eq 'WorkingTimeRange') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\WorkingTime') $norm 'WorkingTime integration tests (Classes/Select/WorkingTimeRange)')
                }
                elseif ($entName -eq 'Template') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (Classes/Select/Template)')
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Classes/Select/Template)')
                }
                elseif ($entName -eq 'PipelineStage') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pipeline') $norm 'Tools/Pipeline integration tests (Classes/Select/PipelineStage)')
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Classes/Select/PipelineStage)')
                }
                elseif ($entName -in @('ScheduledJob', 'ActionHistoryRecord')) {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm "Core/Job integration tests ($layerName/$entName)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
                }
            }
            elseif ($layerName -eq 'Hooks' -and $entName -eq 'Common') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Hooks/Common)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Hooks/Common)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Hooks/Common)')
                if ($norm -match 'Stream|Collaborators') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (Hooks/Common)')
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Note') $norm 'Note integration tests (Hooks/Common)')
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (Hooks/Common)')
                }
                if ($norm -match 'DeleteId|VersionNumber|ValidateLocked|ForeignFields|NextNumber') {
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteOrphanRegressionTest.php') $norm 'QA Cascade/DeleteId regression (Hooks/Common)')
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency/OCC regression (Hooks/Common)')
                }
                if ($norm -match 'Formula') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Formula') $norm 'Core/Formula integration tests (Hooks/Common)')
                }
                if ($norm -match 'FieldProcessing') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (Hooks/Common)')
                }
                if ($norm -match 'Webhook') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Webhook') $norm 'Webhook integration tests (Hooks/Common)')
                }
                if ($norm -match 'Notifications') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (Hooks/Common)')
                }
                if ($norm -match 'Pipeline') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pipeline') $norm 'Tools/Pipeline integration tests (Hooks/Common)')
                }
            }
            if ($entName -eq 'AuthToken') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (AuthToken)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (AuthToken)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (AuthToken)')
            }
            elseif ($entName -in @('Role', 'PortalRole')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm "Core/Acl integration tests ($entName)")
                if ($entName -eq 'PortalRole') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (PortalRole)')
                }
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteRegressionTest.php') $norm "QA Cascade/Reference Delete regression ($entName)")
            }
            elseif ($entName -eq 'Team') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Team)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Role') $norm 'Role integration tests (Team)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (Team)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Team)')
            }
            elseif ($entName -in @('Import', 'Export')) {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm "QA Import/Export regression ($entName)")
            }
            elseif ($entName -in @('Settings', 'Attachment')) {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm "QA $entName security regression")
                if ($entName -eq 'Attachment') {
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Chunked Upload regression (Attachment)')
                }
            }
            elseif ($entName -eq 'EntityManager') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\EntityTypeManager') $norm 'Tools/EntityTypeManager integration tests (EntityManager)')
            }
            elseif ($entName -eq 'User') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (User)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs & Restore regression (User)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Preferences/OAuth/DataPrivacy regression (User)')
            }
            elseif ($entName -eq 'Email') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Email folder/stream regression (Email)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Email/Attachment security regression (Email)')
            }
            elseif ($entName -in @('EmailFilter', 'EmailAccount')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm "Core/Select integration tests ($entName)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests ($entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($entName)")
            }
            elseif ($entName -in @('EmailFolder', 'GroupEmailFolder')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests ($layerName/$entName)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Email') $norm "Tools/Email integration tests ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm "QA Email folder regression ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
            }
            elseif ($entName -eq 'InboundEmail') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (InboundEmail)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Email') $norm 'Tools/Email integration tests (InboundEmail)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Mail') $norm 'Core/Mail integration tests (InboundEmail)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA InboundEmail security regression')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (InboundEmail)')
            }
            elseif ($entName -in @('EmailAddress', 'PhoneNumber')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests ($layerName/$entName)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests ($layerName/$entName)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm "Core/FieldProcessing integration tests ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm "QA Duplicate/Merge regression ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm "QA DataPrivacy/Email/Phone regression ($layerName/$entName)")
            }
            elseif ($entName -in @('AuthenticationProvider', 'Oidc', 'Ldap', 'OAuthProvider', 'OAuthAccount')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm "Core/Authentication integration tests ($layerName/$entName)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm "OAuthServer integration tests ($layerName/$entName)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm "UserSecurity integration tests ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm "QA Auth/OAuth security regression ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
            }
            elseif ($entName -eq 'Admin') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (Admin)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Admin)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Admin)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Admin/Settings security regression')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Admin)')
            }
            elseif ($entName -in @('ScheduledJob', 'ScheduledJobLogRecord', 'Job', 'ActionHistoryRecord', 'AuthLogRecord')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm "Core/Job integration tests ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm "QA Background Jobs regression ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
            }
            elseif ($entName -eq 'Formula') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Formula') $norm "Core/Formula integration tests ($layerName/Formula)")
            }
            elseif ($entName -in @('Layout', 'LayoutSet', 'Metadata', 'LabelManager', 'I18n')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
            }
            elseif ($entName -in @('Template', 'TemplateManager')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm "Tools/Pdf integration tests ($layerName/$entName)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression ($layerName/$entName)")
            }
            elseif ($entName -eq 'PipelineStage') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pipeline') $norm "Tools/Pipeline integration tests ($layerName/PipelineStage)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm "QA Pipeline restore regression ($layerName/PipelineStage)")
            }
            elseif ($entName -in @('WorkingTimeCalendar', 'WorkingTimeRange')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\WorkingTime') $norm "Tools/WorkingTime integration tests ($layerName/$entName)")
            }
            elseif ($entName -in @('WebhookQueueItem', 'WebhookEventQueueItem')) {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Webhook') $norm "Webhook integration tests ($layerName/$entName)")
            }
            elseif ($entName -eq 'LeadCaptureLogRecord') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'LeadCapture') $norm "LeadCapture integration tests ($layerName/LeadCaptureLogRecord)")
            }
        }

        # 3. Cross-cutting QA regression & core integration suites (independent so overlapping source paths trigger all relevant suites)
        if ($norm -match '^application/Espo/Resources/metadata/entityAcl/(InboundEmail|EmailAccount|AppSecret|OAuthProvider|Currency|CurrencyRecord|CurrencyRecordRate)\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (entityAcl)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Formula\FormulaTest.php') $norm 'Core/Formula integration tests (entityAcl)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (entityAcl)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Secret/Settings security regression (entityAcl)')
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/(app/acl(?:Portal)?\.json$|entityAcl/|aclDefs/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (ACL metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Role') $norm 'Role integration tests (ACL metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (ACL metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (ACL metadata)')
            if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/(entityAcl|aclDefs)/([A-Za-z0-9_]+)\.json$') {
                $aclEnt = $Matches[3]
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $aclEnt) $norm "$aclEnt integration tests (ACL metadata)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot "Tools\$aclEnt") $norm "Tools/$aclEnt integration tests (ACL metadata)")
            }
        }
        if ($norm -match '^application/Espo/Core/Utils/InlineAttachment/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (InlineAttachmentUtil)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\WysiwygInlineAttachmentTest.php') $norm 'Record WysiwygInlineAttachment integration tests (InlineAttachmentUtil)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (InlineAttachmentUtil)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\EmailTemplate') $norm 'Tools/EmailTemplate integration tests (InlineAttachmentUtil)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Mail') $norm 'Core/Mail integration tests (InlineAttachmentUtil)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (InlineAttachmentUtil)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment security regression (InlineAttachmentUtil)')
        }
        if ($norm -match '^application/Espo/Core/Repositories/Database\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (Core/Repositories/Database)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm 'Core/ORM integration tests (Core/Repositories/Database)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/Repositories/Database)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency/OCC regression (Core/Repositories/Database)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Multi-process concurrency regression (Core/Repositories/Database)')
        }
        if ($norm -match '^application/Espo/(Repositories/ArrayValue\.php$|Entities/ArrayValue\.php$|Resources/metadata/entityDefs/ArrayValue\.json$|Core/FieldProcessing/MultiEnum/Saver\.php$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (ArrayValue)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm 'Core/ORM integration tests (ArrayValue)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (ArrayValue)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (ArrayValue)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (ArrayValue)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Alias regression (ArrayValue)')
        }
        if ($norm -match '^application/Espo/(Core/)?ORM/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests')
            if ($norm -match '^application/Espo/Core/ORM/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm 'Core/ORM integration tests')
            }
            if ($norm -match '^application/Espo/ORM/(BaseEntity\.php$|Relation/|Repository/)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm 'Core/ORM integration tests (ORM entity/relation/repository)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (ORM entity/relation/repository)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency/OCC regression (ORM entity/relation/repository)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Multi-process concurrency regression (ORM entity/relation/repository)')
            }
            if ($norm -match '^application/Espo/ORM/BaseEntity\.php$') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Currency') $norm 'Currency integration tests (BaseEntity DECIMAL)')
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Field\ValueObjectTest.php') $norm 'Core Field ValueObject tests (BaseEntity)')
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\Utils\Database\Fields\CurrencyFieldTest.php') $norm 'CurrencyField DB integration tests (BaseEntity)')
            }
            if ($norm -match '^application/Espo/(Core/)?ORM/TransactionManager\.php$') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency/OCC regression (TransactionManager)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'MultiProcessConcurrentWriteRegressionTest.php') $norm 'QA Multi-process concurrency regression (TransactionManager)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Upload/OAuth/DataPrivacy transaction regression (TransactionManager)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment/Settings transaction regression (TransactionManager)')
            }
        }
        if ($norm -match '^application/Espo/Core/FieldProcessing/(File|Wysiwyg)/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm 'Attachment integration tests (FieldProcessing File/Wysiwyg)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Attachment security regression (FieldProcessing File/Wysiwyg)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Chunked Upload regression (FieldProcessing File/Wysiwyg)')
        }
        if ($norm -match '^application/Espo/Core/FieldProcessing/(EmailAddress|PhoneNumber|Relation)/') {
            if ($norm -match '^application/Espo/Core/FieldProcessing/(EmailAddress|PhoneNumber)/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Security') $norm 'Core/Security integration tests (FieldProcessing EmailAddress/PhoneNumber)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA DataPrivacy/Email/Phone regression (FieldProcessing)')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (FieldProcessing EmailAddress/PhoneNumber/Relation)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm 'QA Duplicate/Merge regression (FieldProcessing EmailAddress/PhoneNumber/Relation)')
        }
        if ($norm -match '^application/Espo/Core/FieldProcessing/Reminder/') {
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\FieldProcessing\ReminderTest.php') $norm 'Core/FieldProcessing Reminder integration test')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (FieldProcessing Reminder)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Activities') $norm 'Tools/Activities integration tests (FieldProcessing Reminder)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (FieldProcessing Reminder)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs/Reminder regression (FieldProcessing Reminder)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Event/Date regression (FieldProcessing Reminder)')
        }
        if ($norm -match '^application/Espo/Modules/Crm/(Tools/Opportunity/Report/|Controllers/Opportunity\.php$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Modules\Crm') $norm 'CRM integration tests (Opportunity Reports, incl. TargetRef branch-only)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Opportunity Reports)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (Opportunity Reports)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Opportunity Reports)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Report regression (Opportunity Reports)')
        }
        if ($norm -match '^application/Espo/Core/Authentication/') {
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA OAuth2/Auth security regression (Core/Authentication)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Authentication)')
        }
        if ($norm -match '^application/Espo/Core/Authentication/TwoFactor/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (TwoFactor)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\UserSecurity') $norm 'Tools/UserSecurity integration tests (TwoFactor)')
        }
        if ($norm -match '^application/Espo/Core/Htmlizer/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\EmailTemplate') $norm 'Tools/EmailTemplate integration tests (Htmlizer)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (Htmlizer)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Htmlizer)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Secret/Template security regression (Htmlizer)')
        }
        if ($norm -match '(^|/)Classes/AclPortal/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (Classes/AclPortal)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Classes/AclPortal)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Classes/AclPortal)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream/Portal regression (Classes/AclPortal)')
        }
        if ($norm -match '(^|/)Classes/Acl/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Classes/Acl)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Classes/Acl)')
        }
        if ($norm -match '(^|/)Core/Console/Commands/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Commands') $norm 'Commands integration tests')
        }
        if ($norm -match 'Duplicate|Merger|Core/Action/Actions/Merge\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Merge') $norm 'Tools/Merge integration tests (cross-cutting)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm 'Actions integration tests (cross-cutting)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm 'QA Duplicate/Merge regression (cross-cutting)')
            if ($norm -match 'Core/Duplicate/|Classes/DuplicateWhereBuilders/') {
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\DuplicateFindTest.php') $norm 'Record DuplicateFind integration test')
                $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Tools\Import\ImportTest.php') $norm 'Tools/Import integration test (duplicate check)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm 'QA Import/Export regression (duplicate check)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (duplicate check)')
            }
        }
        if ($norm -match '(^|/)Core/Select/(AccessControl|Order|Text|Where)/') {
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL & Select access-control regression')
        }
        if ($norm -match '(^|/)Core/Mail/Importer/|(^|/)Classes/Acl/ImportEml/|(^|/)Tools/Email/(Api/PostImportEml|ImportEmlService)\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Mail') $norm 'Core/Mail integration tests (ImportEml/Importer)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (ImportEml/Importer)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (ImportEml/Importer)')
        }
        if ($norm -match '^application/Espo/Resources/metadata/(recordDefs|entityDefs|scopes)/(Role|PortalRole)\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Role/PortalRole metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Role/PortalRole metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteRegressionTest.php') $norm 'QA Cascade/Reference Delete regression (Role/PortalRole metadata)')
        }
        if ($norm -match '^application/Espo/(Core/HttpClient/|Core/Utils/Security/(UrlCheck|HostCheck)\.php$)') {
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA HttpClient/UrlCheck SSRF & Attachment security regression')
        }
        if ($norm -match '(^|/)Core/Job/|(^|/)Classes/Jobs/|(^|/)Core/Record/Deleted/|(^|/)Record/User/DeletedRestorer(\.php)?$|(^|/)Core/MassAction/|(^|/)Tools/Stream/Jobs/ControlFollowers(\.php)?$') {
            if ($norm -match '(^|/)Core/Job/|(^|/)Classes/Jobs/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests')
            }
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs & Deleted Restore regression')
        }
        if ($norm -match '^application/Espo/Modules/Crm/Tools/Lead/ConvertService\.php$') {
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\DuplicateFindTest.php') $norm 'Record DuplicateFind integration test (Lead ConvertService)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm 'QA Duplicate/Merge regression (Lead ConvertService)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Lead ConvertService)')
        }
        if ($norm -match '^application/Espo/Modules/Crm/.*/(Case|CaseObj)(/|\.php$|\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'GlobalSearch') $norm 'GlobalSearch integration tests (CRM Case)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (CRM Case)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Search regression (CRM Case)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm 'QA Duplicate/Merge regression (CRM Case)')
        }
        if ($norm -match '^application/Espo/Modules/Crm/.*/Lead(/|\.php$|\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (CRM Lead)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (CRM Lead)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm 'QA Duplicate/Merge regression (CRM Lead)')
        }
        if ($norm -match '^application/Espo/Modules/Crm/.*/(Account|Contact|Opportunity|Lead|Case|CaseObj)(/|\.php$)|(^|/)Core/Record/Service(\.php)?$') {
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'UserWorkflowSequenceRegressionTest.php') $norm 'QA CRM Workflow Sequence regression')
        }
        if ($norm -match '(^|/)Core/ORM/|(^|/)ORM/Repository/|(^|/)Core/Record/Deleted/|(^|/)Hooks/Contact/Accounts(\.php)?$|(^|/)Hooks/Account/') {
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteRegressionTest.php') $norm 'QA Cascade Delete regression')
        }
        if ($norm -match '^application/Espo/(Core/Select/(Where|Order|Applier)/|Core/Select/SelectBuilder(Factory)?\.php$|(Core/)?ORM/QueryComposer/|ORM/Query/(Select(Builder)?\.php$|Part/)|ORM/Mapper/|Core/Repositories/CategoryTree\.php$|Core/Entities/CategoryTreeItem\.php$|Tools/CategoryTree/|(Services|Core/Controllers)/RecordTree\.php$|Core/Templates/(Controllers|Services|Repositories|Entities)/CategoryTree\.php$|Core/Templates/Metadata/CategoryTree/.*\.json$|(Controllers|Entities|Services|Repositories)/EmailTemplateCategory\.php$|Resources/metadata/(entityDefs|recordDefs|aclDefs|scopes|clientDefs)/(DocumentFolder|KnowledgeBaseCategory|TargetListCategory|EmailTemplateCategory)\.json$|Modules/Crm/.*(DocumentFolder|KnowledgeBaseCategory|TargetListCategory)(/|\.php$|\.json$))') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (Select/QueryComposer/RecordTree/CategoryTree)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Alias/QueryComposer/RecordTree regression')
            if ($norm -match 'CategoryTree|RecordTree|DocumentFolder|KnowledgeBaseCategory|TargetListCategory|EmailTemplateCategory') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (RecordTree/CategoryTree)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (RecordTree/CategoryTree)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (RecordTree/CategoryTree)')
            }
            if ($norm -match '(Core/)?ORM/QueryComposer/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm 'Core/ORM integration tests (ORM/QueryComposer)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'CascadeDeleteRegressionTest.php') $norm 'QA Cascade Delete regression (ORM/QueryComposer)')
            }
        }
        if ($norm -match '^application/Espo/Core/Repositories/Event\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (Core/Repositories/Event)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Modules\Crm') $norm 'CRM integration tests (Core/Repositories/Event, incl. TargetRef branch-only)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Core\FieldProcessing\ReminderTest.php') $norm 'Core/FieldProcessing Reminder integration test (Core/Repositories/Event)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Activities') $norm 'Tools/Activities integration tests (Core/Repositories/Event)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Timezone/Date regression (Core/Repositories/Event)')
        }
        if ($norm -match '^application/Espo/Core/Field/(Date|DateTime|DateTimeOptional)\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Field') $norm 'Core/Field integration tests (Date/DateTime)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (Date/DateTime)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Timezone/Date regression (Date/DateTime)')
        }
        if ($norm -match '^application/Espo/Resources/metadata/fields/.*\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (field metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (field metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\FieldProcessing') $norm 'Core/FieldProcessing integration tests (field metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (field metadata)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'GlobalSearch') $norm 'GlobalSearch integration tests (field metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (field metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'OrmSelectAndAliasRegressionTest.php') $norm 'QA ORM Select/Alias regression (field metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'DuplicateMergeRegressionTest.php') $norm 'QA Duplicate/Merge regression (field metadata)')
        }
        if ($norm -match '^application/Espo/(Repositories/UserData\.php$|(Modules/Crm/)?Resources/metadata/(entityDefs|recordDefs|aclDefs|entityAcl|scopes|selectDefs)/User\.json$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (User metadata/UserData)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (User metadata/UserData)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (User metadata/UserData)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs & Restore regression (User metadata/UserData)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA Preferences/OAuth/DataPrivacy regression (User metadata/UserData)')
        }
        if ($norm -match '^application/Espo/Core/Utils/FieldUtil\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Core/Utils/FieldUtil)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Record') $norm 'Core/Record integration tests (Core/Utils/FieldUtil)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm 'Record FieldValidation integration test (Core/Utils/FieldUtil)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Utils/FieldUtil)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA DataPrivacy/FieldUtil regression')
        }
        if ($norm -match '^application/Espo/Core/Console/Commands/AclCheck\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (AclCheck command)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (AclCheck command)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Role') $norm 'Role integration tests (AclCheck command)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (AclCheck command)')
        }
        if ($norm -match '^application/Espo/Resources/metadata/(entityDefs|recordDefs|aclDefs|scopes)/Settings\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (Settings metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $integrationRoot 'Record\FieldValidationTest.php') $norm 'FieldValidation integration tests (Settings metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings security regression (Settings metadata)')
        }
        if ($norm -match '^application/Espo/(Binding\.php$|Core/(InjectableFactory|ServiceFactory)\.php$|Core/Di/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Binding') $norm 'Core/Binding integration tests (DI/Binding)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (DI/Binding)')
        }
        if ($norm -match '^application/Espo/Core/Exceptions/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Core/Exceptions)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (Core/Exceptions)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/Exceptions)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Core/Exceptions)')
        }
        if ($norm -match '^application/Espo/Classes/JobPreparators/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests (Classes/JobPreparators)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (Classes/JobPreparators)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (Classes/JobPreparators)')
        }
        if ($norm -match '^application/Espo/Classes/TemplateHelpers/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm 'Tools/Pdf integration tests (Classes/TemplateHelpers)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\EmailTemplate') $norm 'Tools/EmailTemplate integration tests (Classes/TemplateHelpers)')
        }
        if ($norm -match '^application/Espo/Entities/(TwoFactorCode|StreamSubscription|MassAction|ImportEntity|ImportError)\.php$') {
            $ent30 = $Matches[1]
            if ($ent30 -eq 'TwoFactorCode') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (TwoFactorCode)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (TwoFactorCode)')
            }
            elseif ($ent30 -eq 'StreamSubscription') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (StreamSubscription)')
            }
            elseif ($ent30 -eq 'MassAction') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm 'Actions integration tests (MassAction)')
            }
            else {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Import') $norm "Tools/Import integration tests ($ent30)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm "QA Import regression ($ent30)")
            }
        }
        if ($norm -match '^application/Espo/Controllers/(ApiIndex|PopupNotification)\.php$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (ApiIndex/PopupNotification)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (ApiIndex/PopupNotification)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (ApiIndex/PopupNotification)')
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/app/([A-Za-z0-9_]+)\.json$' -and $Matches[2] -notin @('acl', 'aclPortal')) {
            $appMeta = $Matches[2]
            if ($appMeta -match '^(authentication|api|entryPoints|clientRoutes|portal|containerServices|portalContainerServices|adminPanel)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm "Core/Authentication integration tests (app/$appMeta.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Binding') $norm "Core/Binding integration tests (app/$appMeta.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\EntryPoint') $norm "Core/EntryPoint integration tests (app/$appMeta.json)")
                if ($appMeta -match 'portal|Portal') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm "Portal integration tests (app/$appMeta.json)")
                }
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (app/$appMeta.json)")
            }
            elseif ($appMeta -match '^(orm|relationships|record|select|actions|massActions|fieldProcessing|hook|rebuild|entityManager|linkManager|formula|metadata|client)') {
                if ($appMeta -match '^(orm|relationships)') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm "ORM integration tests (app/$appMeta.json)")
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm "Core/ORM integration tests (app/$appMeta.json)")
                }
                if ($appMeta -match '^(record|actions|massActions|fieldProcessing|hook|client|metadata)') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (app/$appMeta.json)")
                }
                if ($appMeta -match '^(select|record)') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm "Core/Select integration tests (app/$appMeta.json)")
                }
                if ($appMeta -match '^(rebuild|entityManager|linkManager|metadata|hook)') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm "Core/Rebuild integration tests (app/$appMeta.json)")
                }
                if ($appMeta -match '^formula') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Formula') $norm "Core/Formula integration tests (app/$appMeta.json)")
                }
            }
            elseif ($appMeta -match '^(file|fileStorage|export|pdfEngines|templates|cleanup|scheduledJobs|config|email|currency|workingTime|stream|notification)') {
                if ($appMeta -match '^file') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Attachment') $norm "Attachment integration tests (app/$appMeta.json)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm "QA Attachment security regression (app/$appMeta.json)")
                }
                elseif ($appMeta -match '^export') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Export') $norm "Export integration tests (app/$appMeta.json)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm "QA Import/Export regression (app/$appMeta.json)")
                }
                elseif ($appMeta -match '^(pdfEngines|templates)') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm "Tools/Pdf integration tests (app/$appMeta.json)")
                }
                elseif ($appMeta -match '^(cleanup|scheduledJobs)') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm "Core/Job integration tests (app/$appMeta.json)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm "QA Background Jobs regression (app/$appMeta.json)")
                }
                elseif ($appMeta -match '^config') {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm "Settings integration tests (app/$appMeta.json)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm "QA Settings security regression (app/$appMeta.json)")
                }
                else {
                    $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (app/$appMeta.json)")
                    $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (app/$appMeta.json)")
                }
            }
            else {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm "Core/Rebuild integration tests (app/$appMeta.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (app/$appMeta.json)")
            }
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/recordDefs/([A-Za-z0-9_]+)\.json$') {
            $recEnt = $Matches[2]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests (recordDefs/$recEnt.json)")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $recEnt) $norm "$recEnt integration tests (recordDefs/$recEnt.json)")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot "Tools\$recEnt") $norm "Tools/$recEnt integration tests (recordDefs/$recEnt.json)")
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm "QA ACL regression (recordDefs/$recEnt.json)")
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/integrations/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (integrations metadata)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings/Integration security regression')
        }
        if ($norm -match '^application/Espo/(Resources/defaults/class-aliases\.php|Modules/Crm/Binding\.php)$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Binding') $norm 'Core/Binding integration tests (class-aliases/Crm Binding)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\ORM') $norm 'Core/ORM integration tests (class-aliases/Crm Binding)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (class-aliases/Crm Binding)')
        }
        if ($norm -match '^application/Espo/Core/(Entities/Person\.php|Name/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Core/Entities/Person & Core/Name)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Account') $norm 'Account integration tests (Core/Entities/Person & Core/Name)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (Core/Entities/Person & Core/Name)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Person/Name)')
        }
        if ($norm -match '^application/Espo/Modules/Crm/Resources/(routes|module)\.json$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Crm routes/module.json)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (Crm routes/module.json)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Account') $norm 'Account integration tests (Crm routes/module.json)')
        }
        if ($norm -eq 'application/Espo/Controllers/ImportError.php') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Import') $norm 'Tools/Import integration tests (Controllers/ImportError)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm 'QA Import/Export regression (Controllers/ImportError)')
        }
        if ($norm -match '^application/Espo/(Entities/UserData\.php|Tools/ActionHistory/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'User') $norm 'User integration tests (UserData/ActionHistory)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (UserData/ActionHistory)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (UserData/ActionHistory)')
        }
        if ($norm -eq 'application/Espo/Modules/Crm/Hooks/Common/CalendarWebSocket.php') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Event') $norm 'Event integration tests (CalendarWebSocket)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'TimezoneDateFilterRegressionTest.php') $norm 'QA Event/Timezone regression (CalendarWebSocket)')
        }
        if ($norm -eq 'application/Espo/Modules/Crm/Jobs/ControlKnowledgeBaseArticleStatus.php') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests (ControlKnowledgeBaseArticleStatus)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Background Jobs regression (ControlKnowledgeBaseArticleStatus)')
        }
        if ($norm -match '^application/Espo/(Core/Log/|Entities/AppLogRecord\.php|Controllers/AppLogRecord\.php|Tools/(OpenApi|ConsoleAppInfo|Installer|LabelManager)/|Classes/(AppInfo|AppParams|DefaultLayouts)/|Entities/(SystemState|SystemData|LayoutRecord)\.php)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Log/OpenApi/AppInfo/System)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (Log/OpenApi/AppInfo/System)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\App') $norm 'Tools/App integration tests (Log/OpenApi/AppInfo/System)')
        }
        if ($norm -match '^application/Espo/Classes/AssignmentNotificators/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (AssignmentNotificators)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Notification') $norm 'Core/Notification integration tests (AssignmentNotificators)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (AssignmentNotificators)')
        }
        if ($norm -match '^application/Espo/(Tools/(Kanban|Stars|UserReaction|Address)/|Classes/(AddressFormatters|FieldConverters|RecordHooks)/|Core/Sms/|Repositories/(Sms|UniqueId)\.php|Hooks/(Sms|AddressCountry)/|Controllers/(LastViewed|AddressCountry)\.php|Entities/(Sms|UserState|UserReaction|UniqueId|StarSubscription|NextNumber|KanbanOrder|Autofollow|AddressCountry)\.php)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (Kanban/Stars/Sms/Address/RecordHooks/Entities)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm 'Core/Select integration tests (Kanban/FieldConverters/Entities)')
            if ($norm -match '^application/Espo/Tools/UserReaction/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (Tools/UserReaction)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (Tools/UserReaction)')
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Notification') $norm 'Core/Notification integration tests (Tools/UserReaction)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream/Portal regression (Tools/UserReaction)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/UserReaction)')
            }
            if ($norm -match '^application/Espo/Tools/Kanban/') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pipeline') $norm 'Tools/Pipeline integration tests (Tools/Kanban)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (Tools/Kanban)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency regression (Tools/Kanban)')
            }
            if ($norm -match 'Autofollow') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (Autofollow)')
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream regression (Autofollow)')
            }
            if ($norm -match 'UniqueId|NextNumber') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (UniqueId/NextNumber)')
            }
        }
        if ($norm -match '^application/Espo/Tools/Pipeline/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pipeline') $norm 'Tools/Pipeline integration tests (Tools/Pipeline)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA Pipeline restore regression (Tools/Pipeline)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ConcurrentWriteRegressionTest.php') $norm 'QA Concurrency regression (Tools/Pipeline)')
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/(entityDefs|scopes|selectDefs|logicDefs|notificationDefs)/([A-Za-z0-9_]+)\.json$') {
            $metaKind = $Matches[2]
            $metaEnt = $Matches[3]
            if ($metaEnt -match '^(AuthToken|AuthenticationProvider|AuthLogRecord|AppSecret|TwoFactorCode|OAuth|Password)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm "Core/Authentication integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm "UserSecurity integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\OAuthServer') $norm "Tools/OAuthServer integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\AppSecret') $norm "Tools/AppSecret integration tests ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -match '^Portal') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm "Portal integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm "QA Portal regression ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -match '^(Email|GroupEmailFolder|InboundEmail)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -match '^(Import|Export)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Import') $norm "Tools/Import integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Export') $norm "Export integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'ImportExportRegressionTest.php') $norm "QA Import/Export regression ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -match '^(Job|ScheduledJob)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm "Core/Job integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm "QA Background Jobs regression ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -eq 'Webhook') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Webhook') $norm "Webhook integration tests ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -match '^WorkingTime') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\WorkingTime') $norm "Tools/WorkingTime integration tests ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -eq 'MassAction') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Actions') $norm "Actions integration tests ($metaKind/$metaEnt.json)")
            }
            if ($metaEnt -match '^(Integration|ExternalAccount)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm "Settings integration tests ($metaKind/$metaEnt.json)")
            }
            if ($metaKind -eq 'selectDefs') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Select') $norm "Core/Select integration tests (selectDefs/$metaEnt.json)")
            }
            if ($metaKind -eq 'logicDefs') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\DynamicLogic') $norm "Tools/DynamicLogic integration tests (logicDefs/$metaEnt.json)")
            }
            if ($metaKind -eq 'notificationDefs' -or $metaEnt -eq 'Notification') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm "Tools/Notification integration tests ($metaKind/$metaEnt.json)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Notification') $norm "Core/Notification integration tests ($metaKind/$metaEnt.json)")
            }
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $metaEnt) $norm "$metaEnt integration tests ($metaKind/$metaEnt.json)")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm "Record integration tests ($metaKind/$metaEnt.json)")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm "Core/Rebuild integration tests ($metaKind/$metaEnt.json)")
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/templates/([A-Za-z0-9_]+)/') {
            $tplGroup = $Matches[2]
            if ($tplGroup -match '^(passwordChangeLink|twoFactorCode|accessInfo)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm "UserSecurity integration tests (templates/$tplGroup)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm "Core/Authentication integration tests (templates/$tplGroup)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Password') $norm "Password integration tests (templates/$tplGroup)")
            }
            elseif ($tplGroup -match '^(assignment|mention|note|invitation|cancellation)') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm "Tools/Notification integration tests (templates/$tplGroup)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Notification') $norm "Core/Notification integration tests (templates/$tplGroup)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests (templates/$tplGroup)")
            }
            else {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Pdf') $norm "Tools/Pdf integration tests (templates/$tplGroup)")
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm "Email integration tests (templates/$tplGroup)")
            }
        }
        # Q33-06: Map remaining non-client/non-i18n/non-layout Test-QaOverlayPath runtime files (install/, public/, root entrypoints, bin/command, html/main.html, clientDefs/dashlets/themes, defaults/layouts, Resources/data & texts)
        if ($norm -match '^(install/|public/install/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (installer)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Settings') $norm 'Settings integration tests (installer)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (installer)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AttachmentAndSettingsSecurityRegressionTest.php') $norm 'QA Settings/installer security regression')
        }
        if ($norm -match '^public/(api/v1/portal-access/|portal/)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Portal') $norm 'Portal integration tests (public portal entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (public portal entrypoint)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Portal regression (public portal entrypoint)')
        }
        if ($norm -match '^public/api/v1/(\.htaccess|index\.php)$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (public API v1 entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Acl') $norm 'Core/Acl integration tests (public API v1 entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Record') $norm 'Record integration tests (public API v1 entrypoint)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AclPermissionRegressionTest.php') $norm 'QA ACL regression (public API v1 entrypoint)')
        }
        if ($norm -match '^public/(oauth/|\.well-known/|oauth-callback\.php$)') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Authentication') $norm 'Core/Authentication integration tests (public OAuth/.well-known entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'UserSecurity') $norm 'UserSecurity integration tests (public OAuth/.well-known entrypoint)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm 'QA OAuth regression (public OAuth entrypoint)')
        }
        if ($norm -match '^public/(index\.php|robots\.txt|web\.config)$' -or $norm -eq 'html/main.html' -or $norm -match '^(\.htaccess|web\.config|LICENSE\.txt|index\.php)$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (root/public web entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\App') $norm 'Tools/App integration tests (root/public web entrypoint)')
        }
        if ($norm -match '^(bootstrap\.php|preload\.php|rebuild\.php|clear_cache\.php|command\.php|upgrade\.php|extension\.php|bin/command)$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (root bootstrap/CLI entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Binding') $norm 'Core/Binding integration tests (root bootstrap/CLI entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'ORM') $norm 'ORM integration tests (root bootstrap/CLI entrypoint)')
        }
        if ($norm -match '^(cron\.php|daemon\.php)$') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Job') $norm 'Core/Job integration tests (cron/daemon entrypoint)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'BackgroundJobsAndRestoreRegressionTest.php') $norm 'QA BackgroundJobs regression (cron/daemon entrypoint)')
        }
        if ($norm -eq 'websocket.php') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Stream') $norm 'Stream integration tests (websocket entrypoint)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\Notification') $norm 'Tools/Notification integration tests (websocket entrypoint)')
            $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'StreamPortalAndEmailFolderRegressionTest.php') $norm 'QA Stream/Portal regression (websocket entrypoint)')
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/metadata/(clientDefs|dashlets|themes)/([A-Za-z0-9_]+)\.json$') {
            $uiMetaKind = $Matches[2]
            $uiMetaEnt = $Matches[3]
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm "Core/Rebuild integration tests ($uiMetaKind/$uiMetaEnt.json)")
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot $uiMetaEnt) $norm "$uiMetaEnt integration tests ($uiMetaKind/$uiMetaEnt.json)")
            if ($uiMetaKind -eq 'dashlets') {
                $matchedAny += (& $addSingleFile (Join-Path $qaRegRoot 'AuthUploadAndDataPrivacyRegressionTest.php') $norm "QA Dashboard/Preferences regression ($uiMetaKind/$uiMetaEnt.json)")
            }
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/defaults/layouts/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (defaults/layouts)')
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Tools\App') $norm 'Tools/App integration tests (defaults/layouts)')
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/data/') {
            if ($norm -match 'freeEmailProviderDomains') {
                $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Email') $norm 'Email integration tests (freeEmailProviderDomains.json)')
            }
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Resources/data)')
        }
        if ($norm -match '^application/Espo/(Modules/Crm/)?Resources/texts/') {
            $matchedAny += (& $addDirFiles (Join-Path $integrationRoot 'Core\Rebuild') $norm 'Core/Rebuild integration tests (Resources/texts)')
        }

        if ($matchedAny -eq 0) {
            $unmappedAppCount++
        }
    }

    # Safety fallback: if any application/ or install/ files had no specific module mapping, include QaRegression so
    # an application/install change NEVER runs zero integration checks.
    if ($unmappedAppCount -gt 0) {
        [void](& $addDirFiles $qaRegRoot "($unmappedAppCount unmapped application/install file(s))" 'Safety fallback: QA high-risk regression suite')
    }

    # Also include any existing local or TargetRef-only integration test files directly touched in the diff.
    foreach ($tRel in @($ChangedTestFiles)) {
        $norm = $tRel.Replace('\', '/')
        if ($norm -match '^tests/integration/.*Test\.php$') {
            $localFile = Join-Path $RepoRootPath ($norm -replace '/', '\')
            if ((Test-Path -LiteralPath $localFile -PathType Leaf) -or $targetIntegSet.Contains($norm)) {
                [void](& $addSingleFile $localFile $norm 'Directly modified integration test')
            }
        }
    }

    return [PSCustomObject]@{
        Files              = @($selectedFiles | Sort-Object)
        TargetOnlyRelPaths = @($targetOnlyRelPaths | Sort-Object)
        MappingReasons     = @($mappingReasons)
        AutoDetectedBugIds = @($autoDetectedBugIds | Sort-Object)
    }
}

function Test-VcNewTestsBaseProofGate {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][object[]]$BaseResults,
        [bool]$AllowUnfixedError = $false
    )

    $reasons = [System.Collections.Generic.List[string]]::new()
    if ($BaseResults.Count -eq 0) {
        $reasons.Add('No new/modified unit or integration test files were found in the diff while -ProveNewTestsFailOnBase was set.')
        return [PSCustomObject]@{
            Passed  = $false
            Reasons = @($reasons)
        }
    }

    $validBaseFiles = @($BaseResults | Where-Object { $_.FailedOnBase })
    $parseErrFiles = @($BaseResults | Where-Object { $_.ParseError })
    $unmatchedErrOnlyFiles = @($BaseResults | Where-Object { $_.ErrorsOnlyOnBase -and -not ($AllowUnfixedError -and $_.ErrorPatternMatched) })
    $unexpectedErrFiles = @($BaseResults | Where-Object { $_.HasUnexpectedErrors })
    $skippedBaseFiles = @($BaseResults | Where-Object {
        ($_.PSObject.Properties['Skipped'] -and [int]$_.Skipped -gt 0) -or
        ($_.PSObject.Properties['HasSkippedOnBase'] -and [bool]$_.HasSkippedOnBase)
    })
    $countMismatchFiles = @($BaseResults | Where-Object { -not $_.CountParity })
    $exitCodeMismatchFiles = @($BaseResults | Where-Object {
        if ($null -eq $_.PSObject.Properties['ExitCode']) { return $false }
        $ecVal = $_.ExitCode
        if ($null -eq $ecVal -or (-not (($ecVal -is [int]) -or ($ecVal -is [long])))) { return $true }
        $ecInt = [long]$ecVal
        $fCnt = if ($_.PSObject.Properties['Failed'] -and $null -ne $_.Failed) { [int]$_.Failed } else { 0 }
        $eCnt = if ($_.PSObject.Properties['Errors'] -and $null -ne $_.Errors) { [int]$_.Errors } else { 0 }
        $hasFaultOrFail = [bool]$_.FailedOnBase -or ($fCnt -gt 0) -or ($eCnt -gt 0)
        if ($hasFaultOrFail -and ($ecInt -eq 0L)) { return $true }
        if ((-not $hasFaultOrFail) -and (-not [bool]$_.ParseError) -and ($ecInt -ne 0L)) { return $true }
        return $false
    })
    $faultParityMismatchFiles = @($BaseResults | Where-Object {
        ($_.PSObject.Properties['FaultParity'] -and (-not [bool]$_.FaultParity)) -or
        ([bool]$_.FailedOnBase -and $_.PSObject.Properties['BaseFaultTestIds'] -and (@($_.BaseFaultTestIds).Count -eq 0))
    })

    if ($countMismatchFiles.Count -gt 0) {
        $mmList = ($countMismatchFiles | ForEach-Object { "$($_.File) (base=$($_.Total) vs target=$($_.TargetTotal))" }) -join ', '
        $reasons.Add("Test count parity mismatch on BaseRef: $mmList")
    }
    if ($exitCodeMismatchFiles.Count -gt 0) {
        $ecList = ($exitCodeMismatchFiles | ForEach-Object { "$($_.File) (exit=$($_.ExitCode), failedOnBase=$($_.FailedOnBase))" }) -join ', '
        $reasons.Add("PHPUnit ExitCode consistency mismatch on BaseRef: $ecList")
    }
    if ($faultParityMismatchFiles.Count -gt 0) {
        $fpList = ($faultParityMismatchFiles | ForEach-Object { $_.File }) -join ', '
        $reasons.Add("BaseRef failing test ID(s) not matched in TargetRef passed test IDs (FaultParity=false): $fpList")
    }
    if ($parseErrFiles.Count -gt 0) {
        $peList = ($parseErrFiles | ForEach-Object { $_.File }) -join ', '
        $reasons.Add("JUnit ParseError on BaseRef for modified test file(s): $peList")
    }
    if ($skippedBaseFiles.Count -gt 0) {
        $skList = ($skippedBaseFiles | ForEach-Object { $_.File }) -join ', '
        $reasons.Add("Skipped test(s) detected on BaseRef for modified test file(s): $skList")
    }
    if ($unmatchedErrOnlyFiles.Count -gt 0) {
        $eoList = ($unmatchedErrOnlyFiles | ForEach-Object { $_.File }) -join ', '
        $errHint = if (-not $AllowUnfixedError) {
            ' Pass -AllowUnfixedError -ExpectedErrorPattern <regex> only when an uncaught exception is the genuine unfixed bug.'
        }
        else {
            ' Every error record must match -ExpectedErrorPattern.'
        }
        $reasons.Add("ErrorsOnlyOnBase detected on BaseRef for modified test file(s): $eoList.$errHint")
    }
    elseif ($unexpectedErrFiles.Count -gt 0) {
        $ueList = ($unexpectedErrFiles | ForEach-Object { $_.File }) -join ', '
        $reasons.Add("Unmatched PHPUnit error(s) on BaseRef for modified test file(s): $ueList.")
    }
    if ($validBaseFiles.Count -eq 0) {
        $reasons.Add('-ProveNewTestsFailOnBase was set, but none of the new/modified tests produced a valid failure on BaseRef.')
    }

    return [PSCustomObject]@{
        Passed  = ($reasons.Count -eq 0)
        Reasons = @($reasons)
    }
}

function Get-VcTargetIntegrationSupportPaths {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][string[]]$RelativePaths
    )
    $excludedCorePaths = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($ex in @(
        'tests/integration/config.php',
        'tests/integration/config-env.php',
        'tests/integration/Core/Tester.php',
        'tests/integration/Core/DataLoader.php',
        'tests/integration/Core/Registry.php',
        'tests/integration/Core/BaseTestCase.php'
    )) {
        [void]$excludedCorePaths.Add($ex)
    }
    $selected = [System.Collections.Generic.List[string]]::new()
    foreach ($raw in @($RelativePaths)) {
        if ([string]::IsNullOrWhiteSpace($raw)) { continue }
        $norm = $raw.Trim().Replace('\', '/')
        if ($norm -notmatch '^tests/integration/') { continue }
        if ($norm -match 'Test\.php$') { continue }
        if ($excludedCorePaths.Contains($norm)) { continue }
        $selected.Add($norm)
    }
    return @($selected)
}

function Get-VcDeniedIntegrationSupportRelPaths {
    param(
        [AllowEmptyCollection()][string[]]$HeadToTargetDeletedRelPaths = @(),
        [AllowEmptyCollection()][string[]]$UntrackedRelPaths = @(),
        [AllowEmptyCollection()][string[]]$PresentInTargetRelPaths = @()
    )

    $presentTargetSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($p in @($PresentInTargetRelPaths)) {
        if (-not [string]::IsNullOrWhiteSpace($p)) {
            [void]$presentTargetSet.Add($p.Trim().Replace('\', '/'))
        }
    }
    $filteredDeleted = @(
        @($HeadToTargetDeletedRelPaths) |
        Where-Object {
            if ([string]::IsNullOrWhiteSpace($_)) { return $false }
            $normDel = $_.Trim().Replace('\', '/')
            ($normDel -notmatch '^tests/integration/(?:testClasses/Qa|Espo/QaRegression)/') -and
            (-not $presentTargetSet.Contains($normDel))
        }
    )
    return @(
        Get-VcTargetIntegrationSupportPaths -RelativePaths ($filteredDeleted + @($UntrackedRelPaths)) |
        Where-Object { $_ -match '\.php$' } |
        Sort-Object -Unique
    )
}

function Test-VcShouldExportReproFromTarget {
    param(
        [Parameter(Mandatory = $true)][string]$TargetSha,
        [Parameter(Mandatory = $true)][string]$HeadSha,
        [Parameter(Mandatory = $true)][bool]$NeedsTargetOverlay,
        [AllowEmptyString()][string]$ReproRelPath = ''
    )

    if (-not $NeedsTargetOverlay) { return $false }
    if ([string]::IsNullOrWhiteSpace($ReproRelPath)) { return $false }
    if ([string]::Equals($TargetSha, $HeadSha, [System.StringComparison]::OrdinalIgnoreCase)) {
        return $false
    }
    return $true
}

function Invoke-VcPhpUnitSingle {
    param(
        [Parameter(Mandatory = $true)][string]$Label,
        [Parameter(Mandatory = $true)][string]$PhpExe,
        [Parameter(Mandatory = $true)][string]$PhpUnitBin,
        [Parameter(Mandatory = $true)][string[]]$TargetArgs,
        [Parameter(Mandatory = $true)][string]$JunitPath,
        [string]$BootstrapFile = '',
        [string]$OverrideAppDir = '',
        [string]$OverrideIntegrationTestsDir = '',
        [string]$DenyIntegrationTestsRelPaths = '',
        [string]$WorkingDir = '',
        [string]$DbNameForRun = '',
        [string]$InstallPathForRun = '',
        [string]$ConfigPathForRun = '',
        [string[]]$ExtraPhpArgs = @()
    )

    $singleTmpDir = Join-Path (Split-Path -Parent $JunitPath) ("php-tmp-" + ($Label -replace '[^A-Za-z0-9._-]', '_') + "-" + [Guid]::NewGuid().ToString('N').Substring(0, 6))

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
    $phpArgs.Add("sys_temp_dir=$singleTmpDir")
    $phpArgs.Add('-d')
    $phpArgs.Add('session.save_handler=files')
    $phpArgs.Add('-d')
    $phpArgs.Add("session.save_path=$singleTmpDir")
    if (
        (-not [string]::IsNullOrWhiteSpace($OverrideAppDir) -or -not [string]::IsNullOrWhiteSpace($OverrideIntegrationTestsDir) -or -not [string]::IsNullOrWhiteSpace($DenyIntegrationTestsRelPaths)) -and
        (-not [string]::IsNullOrWhiteSpace($BootstrapFile))
    ) {
        $phpArgs.Add('-d')
        $phpArgs.Add("auto_prepend_file=$BootstrapFile")
    }
    foreach ($ea in @($ExtraPhpArgs)) {
        if (-not [string]::IsNullOrWhiteSpace($ea)) {
            $phpArgs.Add($ea)
        }
    }
    $phpArgs.Add($PhpUnitBin)
    if (-not [string]::IsNullOrWhiteSpace($BootstrapFile)) {
        $phpArgs.Add('--bootstrap')
        $phpArgs.Add($BootstrapFile)
    }
    $phpArgs.Add('--do-not-cache-result')
    $phpArgs.Add('--log-junit')
    $phpArgs.Add($JunitPath)
    foreach ($a in @($TargetArgs)) {
        if (-not [string]::IsNullOrWhiteSpace($a)) {
            $phpArgs.Add($a)
        }
    }

    $envKeys = @(
        'TEMP',
        'TMP',
        'TMPDIR',
        'ESPO_QA_OVERRIDE_APP_DIR',
        'ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR',
        'ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS',
        'TEST_DATABASE_HOST',
        'TEST_DATABASE_PORT',
        'TEST_DATABASE_NAME',
        'TEST_DATABASE_USER',
        'TEST_DATABASE_PASSWORD',
        'TEST_DATABASE_PLATFORM',
        'TEST_DATABASE_CHARSET',
        'TEST_INSTALL_PATH',
        'TEST_CONFIG_PATH',
        'TEST_DISABLE_CLEAN_SNAPSHOT',
        'MYSQL_PWD'
    )
    $saved = @{}
    foreach ($k in $envKeys) {
        $saved[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
    }

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    $pushedLoc = $false
    $sw = [System.Diagnostics.Stopwatch]::StartNew()
    try {
        New-Item -ItemType Directory -Path $singleTmpDir -Force | Out-Null
        $effectiveWorkDir = if (-not [string]::IsNullOrWhiteSpace($WorkingDir)) { $WorkingDir } else { $repoRoot }
        Push-Location -LiteralPath $effectiveWorkDir
        $pushedLoc = $true
        $env:TEMP = $singleTmpDir
        $env:TMP = $singleTmpDir
        $env:TMPDIR = $singleTmpDir
        if (-not [string]::IsNullOrWhiteSpace($OverrideAppDir)) {
            $env:ESPO_QA_OVERRIDE_APP_DIR = $OverrideAppDir
        }
        else {
            Remove-Item Env:ESPO_QA_OVERRIDE_APP_DIR -ErrorAction SilentlyContinue
        }
        if (-not [string]::IsNullOrWhiteSpace($OverrideIntegrationTestsDir)) {
            $env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR = $OverrideIntegrationTestsDir
        }
        else {
            Remove-Item Env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR -ErrorAction SilentlyContinue
        }
        if (-not [string]::IsNullOrWhiteSpace($DenyIntegrationTestsRelPaths)) {
            $env:ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS = $DenyIntegrationTestsRelPaths
        }
        else {
            Remove-Item Env:ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS -ErrorAction SilentlyContinue
        }

        if (-not [string]::IsNullOrWhiteSpace($DbNameForRun)) {
            $env:TEST_DATABASE_HOST = $DbHost
            $env:TEST_DATABASE_PORT = [string]$DbPort
            $env:TEST_DATABASE_NAME = $DbNameForRun
            $env:TEST_DATABASE_USER = $DbUser
            $env:TEST_DATABASE_PASSWORD = $DbPassword
            $env:TEST_DATABASE_PLATFORM = 'Mysql'
            $env:TEST_DATABASE_CHARSET = 'utf8mb4'
        }
        else {
            Remove-Item Env:TEST_DATABASE_HOST -ErrorAction SilentlyContinue
            Remove-Item Env:TEST_DATABASE_PORT -ErrorAction SilentlyContinue
            Remove-Item Env:TEST_DATABASE_NAME -ErrorAction SilentlyContinue
            Remove-Item Env:TEST_DATABASE_USER -ErrorAction SilentlyContinue
            Remove-Item Env:TEST_DATABASE_PASSWORD -ErrorAction SilentlyContinue
            Remove-Item Env:TEST_DATABASE_PLATFORM -ErrorAction SilentlyContinue
            Remove-Item Env:TEST_DATABASE_CHARSET -ErrorAction SilentlyContinue
        }
        if (-not [string]::IsNullOrWhiteSpace($InstallPathForRun)) {
            $installAbsForRun = if ([System.IO.Path]::IsPathRooted($InstallPathForRun)) {
                $InstallPathForRun
            }
            else {
                Join-Path $repoRoot $InstallPathForRun
            }
            $sep = [System.IO.Path]::DirectorySeparatorChar
            $normInstallAbs = [System.IO.Path]::GetFullPath($installAbsForRun).TrimEnd('\', '/')
            $normRepoAbs = [System.IO.Path]::GetFullPath($repoRoot).TrimEnd('\', '/')
            $normRootDrive = [System.IO.Path]::GetPathRoot($normInstallAbs).TrimEnd('\', '/')
            $isFsRoot = [string]::Equals($normInstallAbs, $normRootDrive, [System.StringComparison]::OrdinalIgnoreCase)
            $isRepoOrAncestor = [string]::Equals($normInstallAbs, $normRepoAbs, [System.StringComparison]::OrdinalIgnoreCase) -or
                $normRepoAbs.StartsWith($normInstallAbs + $sep, [System.StringComparison]::OrdinalIgnoreCase)

            $allowedToWipe = $false
            if (-not $isFsRoot -and -not $isRepoOrAncestor -and (Test-Path -LiteralPath $normInstallAbs -PathType Container)) {
                $normBuildDir = [System.IO.Path]::GetFullPath((Join-Path $normRepoAbs 'build')).TrimEnd('\', '/')
                $installParent = [System.IO.Path]::GetFullPath((Split-Path -Parent $normInstallAbs)).TrimEnd('\', '/')
                $installLeaf = Split-Path -Leaf $normInstallAbs
                if ([string]::Equals($installParent, $normBuildDir, [System.StringComparison]::OrdinalIgnoreCase) -and $installLeaf -match '^test-') {
                    $allowedToWipe = $true
                }
                elseif (-not [string]::IsNullOrWhiteSpace($JunitPath)) {
                    $junitParentRaw = Split-Path -Parent $JunitPath
                    if (-not [string]::IsNullOrWhiteSpace($junitParentRaw)) {
                        $normJunitParent = [System.IO.Path]::GetFullPath($junitParentRaw).TrimEnd('\', '/')
                        $normQaLocal = [System.IO.Path]::GetFullPath((Join-Path $normBuildDir '.qa-local')).TrimEnd('\', '/')
                        $junitInsideRepo = [string]::Equals($normJunitParent, $normRepoAbs, [System.StringComparison]::OrdinalIgnoreCase) -or
                            $normJunitParent.StartsWith($normRepoAbs + $sep, [System.StringComparison]::OrdinalIgnoreCase)
                        $junitInsideQaLocal = [string]::Equals($normJunitParent, $normQaLocal, [System.StringComparison]::OrdinalIgnoreCase) -or
                            $normJunitParent.StartsWith($normQaLocal + $sep, [System.StringComparison]::OrdinalIgnoreCase)
                        if (
                            $normInstallAbs.StartsWith($normJunitParent + $sep, [System.StringComparison]::OrdinalIgnoreCase) -and
                            ((-not $junitInsideRepo) -or $junitInsideQaLocal)
                        ) {
                            $allowedToWipe = $true
                        }
                    }
                }
            }
            if ($allowedToWipe) {
                $null = Remove-QaDirectorySafe -Path $normInstallAbs
            }
            $env:TEST_INSTALL_PATH = $InstallPathForRun
        }
        else {
            Remove-Item Env:TEST_INSTALL_PATH -ErrorAction SilentlyContinue
        }
        if (-not [string]::IsNullOrWhiteSpace($ConfigPathForRun)) {
            $env:TEST_CONFIG_PATH = $ConfigPathForRun
        }
        else {
            Remove-Item Env:TEST_CONFIG_PATH -ErrorAction SilentlyContinue
        }
        Remove-Item Env:TEST_DISABLE_CLEAN_SNAPSHOT -ErrorAction SilentlyContinue
        Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue

        $PSNativeCommandUseErrorActionPreference = $false
        $rawOut = @(& $PhpExe @phpArgs 2>&1)
        $exitCode = $LASTEXITCODE
    }
    finally {
        $sw.Stop()
        if ($pushedLoc) {
            Pop-Location
        }
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
        foreach ($k in $envKeys) {
            if ($null -eq $saved[$k]) {
                Remove-Item "Env:$k" -ErrorAction SilentlyContinue
            }
            else {
                [Environment]::SetEnvironmentVariable($k, $saved[$k], 'Process')
            }
        }
        if (Test-Path -LiteralPath $singleTmpDir) {
            try { Remove-QaDirectorySafe -Path $singleTmpDir } catch { }
        }
    }

    $textOut = (@($rawOut | ForEach-Object { $_.ToString() }) -join "`n").Trim()
    $parsed = Parse-VcJunitXml -Path $JunitPath
    $excerptLines = @($textOut -split "`r?`n")
    if ($excerptLines.Count -gt 40) {
        $excerptLines = @($excerptLines | Select-Object -Last 40)
    }

    return [PSCustomObject]@{
        Label         = $Label
        ExitCode      = $exitCode
        ElapsedSec    = [Math]::Round($sw.Elapsed.TotalSeconds, 3)
        Parsed        = $parsed
        JunitPath     = $JunitPath
        OutputExcerpt = ($excerptLines -join "`n")
    }
}

function Invoke-VcIntegrationParallel {
    param(
        [Parameter(Mandatory = $true)][string]$Label,
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][string[]]$TestFiles,
        [Parameter(Mandatory = $true)][int]$WorkerCount,
        [Parameter(Mandatory = $true)][object]$ToolchainObj,
        [Parameter(Mandatory = $true)][string]$PhpUnitBin,
        [Parameter(Mandatory = $true)][string]$BootstrapFile,
        [AllowEmptyString()][string]$OverrideAppDir = '',
        [AllowEmptyString()][string]$OverrideIntegrationTestsDir = '',
        [AllowEmptyString()][string]$DenyIntegrationTestsRelPaths = '',
        [Parameter(Mandatory = $true)][string]$WorkRunDir,
        [string[]]$ExtraPhpArgs = @()
    )

    if ($TestFiles.Count -eq 0) {
        return [PSCustomObject]@{
            Label         = $Label
            Status        = 'SKIPPED'
            Workers       = 0
            Total         = 0
            Passed        = 0
            Failed        = 0
            Errors        = 0
            Skipped       = 0
            WallSec       = 0.0
            Failures      = @()
            WorkerRuns    = @()
            FailedLogDirs = @()
        }
    }

    $effectiveWorkers = if ($WorkerCount -gt 1 -and $TestFiles.Count -ge 2) { $WorkerCount } else { 1 }
    $sw = [System.Diagnostics.Stopwatch]::StartNew()

    if ($effectiveWorkers -eq 1) {
        $shardCfg = Join-Path $WorkRunDir "phpunit-$Label-w1.xml"
        $null = New-QaPhpUnitShardConfig -OutputPath $shardCfg -RepoRoot $repoRoot -SuiteName $Label -TestFiles $TestFiles
        $null = Reset-QaDatabase -Toolchain $ToolchainObj -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
        $singleCfg = Join-Path $repoRoot 'tests\integration\config-env.php'
        $junit = Join-Path $WorkRunDir "junit-$Label.xml"
        $res = Invoke-VcPhpUnitSingle `
            -Label $Label `
            -PhpExe $ToolchainObj.PhpBin `
            -PhpUnitBin $PhpUnitBin `
            -TargetArgs @('-c', $shardCfg) `
            -JunitPath $junit `
            -BootstrapFile $BootstrapFile `
            -OverrideAppDir $OverrideAppDir `
            -OverrideIntegrationTestsDir $OverrideIntegrationTestsDir `
            -DenyIntegrationTestsRelPaths $DenyIntegrationTestsRelPaths `
            -DbNameForRun $TestDbName `
            -InstallPathForRun $vcInstallRel `
            -ConfigPathForRun $singleCfg `
            -ExtraPhpArgs $ExtraPhpArgs
        $sw.Stop()
        $ok = ($res.ExitCode -eq 0) -and (-not $res.Parsed.ParseError) -and ($res.Parsed.Failed -eq 0) -and ($res.Parsed.Errors -eq 0) -and ($res.Parsed.Skipped -eq 0) -and ($res.Parsed.Total -gt 0)
        $singleFailedLogDirs = [System.Collections.Generic.List[string]]::new()
        if (-not $ok) {
            $singleLogsSrc = Join-Path $buildTestDir 'data\logs'
            if (Test-Path -LiteralPath $singleLogsSrc -PathType Container) {
                $singleLogFiles = @(Get-ChildItem -LiteralPath $singleLogsSrc -File -ErrorAction SilentlyContinue)
                if ($singleLogFiles.Count -gt 0) {
                    $safeSingleName = "${Label}-w1" -replace '[^A-Za-z0-9._-]', '_'
                    $snapDst = Join-Path $WorkRunDir "failed-logs-$safeSingleName"
                    New-Item -ItemType Directory -Path $snapDst -Force | Out-Null
                    foreach ($lf in $singleLogFiles) {
                        Copy-Item -LiteralPath $lf.FullName -Destination (Join-Path $snapDst $lf.Name) -Force -ErrorAction SilentlyContinue
                    }
                    $singleFailedLogDirs.Add($snapDst)
                }
            }
        }
        return [PSCustomObject]@{
            Label         = $Label
            Status        = if ($ok) { 'PASS' } else { 'FAIL' }
            Workers       = 1
            Total         = $res.Parsed.Total
            Passed        = $res.Parsed.Passed
            Failed        = $res.Parsed.Failed
            Errors        = $res.Parsed.Errors
            Skipped       = $res.Parsed.Skipped
            WallSec       = [Math]::Round($sw.Elapsed.TotalSeconds, 3)
            Failures      = @($res.Parsed.Failures)
            WorkerRuns    = @([PSCustomObject]@{
                Name       = "${Label}-w1"
                Files      = $TestFiles.Count
                ElapsedSec = $res.ElapsedSec
                Total      = $res.Parsed.Total
                Passed     = $res.Parsed.Passed
                Failed     = $res.Parsed.Failed
                Errors     = $res.Parsed.Errors
                ExitCode   = $res.ExitCode
            })
            FailedLogDirs = @($singleFailedLogDirs)
        }
    }

    # 2-Worker LPT timing-balanced sharding
    $baselineFiles = @(Resolve-QaLatestTimingBaselineJunit -RunsRoot $defaults.RunsRoot -ExcludeDir $runDir)
    $timingMap = if ($baselineFiles.Count -gt 0) {
        (Get-QaJunitFileTimings -JunitFiles $baselineFiles -RepoRoot $repoRoot).Timings
    }
    else {
        @{}
    }
    $plan = Split-QaTestFilesLpt -TestFiles $TestFiles -RepoRoot $repoRoot -ShardCount $effectiveWorkers -TimingMap $timingMap
    $nonEmptyShards = @($plan.Shards | Where-Object { $_.FileCount -gt 0 })
    Write-VcLog ("LPT shard plan [$Label]: $($plan.TotalFiles) files -> " + (($nonEmptyShards | ForEach-Object { "w$($_.Index)=$($_.FileCount) (~$($_.PredictedSeconds)s)" }) -join ', ') + ", imbalance=$($plan.ImbalancePercent)%") 'DarkCyan'

    $workers = [System.Collections.Generic.List[object]]::new()
    $createdWorkerTmpDirs = [System.Collections.Generic.List[string]]::new()
    try {
        foreach ($shard in $nonEmptyShards) {
            $wIdx = $shard.Index
            $wDb = "${TestDbName}_w${wIdx}"
            $wInstallRel = "build/test-$DbPort-p$PID-w${wIdx}"
            $wInstallAbs = Join-Path $repoRoot "build\test-$DbPort-p$PID-w${wIdx}"
            $wConfigAbs = Join-Path $repoRoot 'tests\integration\config-env.php'
            $wShardCfg = Join-Path $WorkRunDir "phpunit-${Label}-w${wIdx}.xml"
            $wJunit = Join-Path $WorkRunDir "junit-${Label}-w${wIdx}.xml"
            $wStdout = Join-Path $WorkRunDir "worker-${Label}-w${wIdx}-stdout.log"
            $wStderr = Join-Path $WorkRunDir "worker-${Label}-w${wIdx}-stderr.log"
            $wTmpDir = Join-Path $WorkRunDir "php-tmp-${Label}-w${wIdx}"
            New-Item -ItemType Directory -Path $wTmpDir -Force | Out-Null
            $createdWorkerTmpDirs.Add($wTmpDir)

            $null = Reset-QaDatabase -Toolchain $ToolchainObj -DatabaseName $wDb -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
            if (Test-Path -LiteralPath $wInstallAbs) {
                $null = Remove-QaDirectorySafe -Path $wInstallAbs
            }
            $null = New-QaPhpUnitShardConfig -OutputPath $wShardCfg -RepoRoot $repoRoot -SuiteName "${Label}-w${wIdx}" -TestFiles $shard.Files

            $psi = [System.Diagnostics.ProcessStartInfo]::new()
            $psi.FileName = $ToolchainObj.PhpBin
            $psi.WorkingDirectory = $repoRoot
            $psi.UseShellExecute = $false
            $psi.RedirectStandardOutput = $true
            $psi.RedirectStandardError = $true
            $psi.CreateNoWindow = $true
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('memory_limit=1024M')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('opcache.enable_cli=0')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('opcache.restrict_api=')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('date.timezone=UTC')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('session.auto_start=0')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('display_errors=0')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('display_startup_errors=0')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add("sys_temp_dir=$wTmpDir")
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add('session.save_handler=files')
            $psi.ArgumentList.Add('-d')
            $psi.ArgumentList.Add("session.save_path=$wTmpDir")
            if (
                (-not [string]::IsNullOrWhiteSpace($OverrideAppDir) -or -not [string]::IsNullOrWhiteSpace($OverrideIntegrationTestsDir) -or -not [string]::IsNullOrWhiteSpace($DenyIntegrationTestsRelPaths)) -and
                (-not [string]::IsNullOrWhiteSpace($BootstrapFile))
            ) {
                $psi.ArgumentList.Add('-d')
                $psi.ArgumentList.Add("auto_prepend_file=$BootstrapFile")
            }
            foreach ($ea in @($ExtraPhpArgs)) {
                if (-not [string]::IsNullOrWhiteSpace($ea)) {
                    $psi.ArgumentList.Add($ea)
                }
            }
            foreach ($arg in @(
                $PhpUnitBin,
                '--bootstrap', $BootstrapFile,
                '-c', $wShardCfg,
                '--do-not-cache-result',
                '--log-junit', $wJunit
            )) {
                $psi.ArgumentList.Add($arg)
            }
            $psi.Environment['TEMP'] = $wTmpDir
            $psi.Environment['TMP'] = $wTmpDir
            $psi.Environment['TMPDIR'] = $wTmpDir
            $psi.Environment['TEST_DATABASE_HOST'] = $DbHost
            $psi.Environment['TEST_DATABASE_PORT'] = [string]$DbPort
            $psi.Environment['TEST_DATABASE_NAME'] = $wDb
            $psi.Environment['TEST_DATABASE_USER'] = $DbUser
            $psi.Environment['TEST_DATABASE_PASSWORD'] = $DbPassword
            $psi.Environment['TEST_DATABASE_PLATFORM'] = 'Mysql'
            $psi.Environment['TEST_DATABASE_CHARSET'] = 'utf8mb4'
            $psi.Environment['TEST_INSTALL_PATH'] = $wInstallRel
            $psi.Environment['TEST_CONFIG_PATH'] = $wConfigAbs
            [void]$psi.Environment.Remove('TEST_DISABLE_CLEAN_SNAPSHOT')
            [void]$psi.Environment.Remove('MYSQL_PWD')
            if (-not [string]::IsNullOrWhiteSpace($OverrideAppDir)) {
                $psi.Environment['ESPO_QA_OVERRIDE_APP_DIR'] = $OverrideAppDir
            }
            else {
                [void]$psi.Environment.Remove('ESPO_QA_OVERRIDE_APP_DIR')
            }
            if (-not [string]::IsNullOrWhiteSpace($OverrideIntegrationTestsDir)) {
                $psi.Environment['ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR'] = $OverrideIntegrationTestsDir
            }
            else {
                [void]$psi.Environment.Remove('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR')
            }
            if (-not [string]::IsNullOrWhiteSpace($DenyIntegrationTestsRelPaths)) {
                $psi.Environment['ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS'] = $DenyIntegrationTestsRelPaths
            }
            else {
                [void]$psi.Environment.Remove('ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS')
            }

            $proc = [System.Diagnostics.Process]::new()
            $proc.StartInfo = $psi
            [void]$proc.Start()
            $wSw = [System.Diagnostics.Stopwatch]::StartNew()
            $stdoutTask = $proc.StandardOutput.ReadToEndAsync()
            $stderrTask = $proc.StandardError.ReadToEndAsync()

            Write-VcLog "Launched worker [${Label}-w${wIdx}] (PID=$($proc.Id), db=$wDb, files=$($shard.FileCount))." 'DarkGray'
            $workers.Add([PSCustomObject]@{
                Index      = $wIdx
                Name       = "${Label}-w${wIdx}"
                DbName     = $wDb
                InstallAbs = $wInstallAbs
                TmpDir     = $wTmpDir
                FileCount  = $shard.FileCount
                JunitPath  = $wJunit
                StdoutLog  = $wStdout
                StderrLog  = $wStderr
                Pid        = $proc.Id
                Process    = $proc
                Stopwatch  = $wSw
                StdoutTask = $stdoutTask
                StderrTask = $stderrTask
                Done       = $false
            })
        }

        while (@($workers | Where-Object { -not $_.Done }).Count -gt 0) {
            foreach ($w in $workers) {
                if (-not $w.Done -and $w.Process.get_HasExited()) {
                    $w.Stopwatch.Stop()
                    $w.Done = $true
                    Write-VcLog "Worker [$($w.Name)] finished (exit=$($w.Process.ExitCode), elapsed=$([Math]::Round($w.Stopwatch.Elapsed.TotalSeconds, 2))s)." 'DarkGray'
                }
            }
            if (@($workers | Where-Object { -not $_.Done }).Count -gt 0) {
                Start-Sleep -Milliseconds 300
            }
        }

        $sw.Stop()
        $total = 0; $passed = 0; $failed = 0; $errors = 0; $skipped = 0
        $allFailures = [System.Collections.Generic.List[object]]::new()
        $workerSummaries = [System.Collections.Generic.List[object]]::new()
        $failedWorkerLogDirs = [System.Collections.Generic.List[string]]::new()
        $allOk = $true

        $vcParSecVar = Get-Variable -Name 'vcRedactSecrets' -ErrorAction SilentlyContinue
        $parRedactSecrets = if ($null -ne $vcParSecVar -and $null -ne $vcParSecVar.Value) {
            @($vcParSecVar.Value)
        }
        else {
            $dbPwdParVar = Get-Variable -Name 'DbPassword' -ErrorAction SilentlyContinue
            $dbPwdParVal = if ($null -ne $dbPwdParVar -and $null -ne $dbPwdParVar.Value) { [string]$dbPwdParVar.Value } else { '' }
            @($dbPwdParVal, 'QaRepro123!')
        }

        foreach ($w in $workers) {
            $outText = Protect-QaSecretText -Text ($w.StdoutTask.GetAwaiter().GetResult()) -Secrets $parRedactSecrets
            $errText = Protect-QaSecretText -Text ($w.StderrTask.GetAwaiter().GetResult()) -Secrets $parRedactSecrets
            [System.IO.File]::WriteAllText($w.StdoutLog, $outText, [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText($w.StderrLog, $errText, [System.Text.UTF8Encoding]::new($false))

            $parsed = Parse-VcJunitXml -Path $w.JunitPath
            $total += $parsed.Total
            $passed += $parsed.Passed
            $failed += $parsed.Failed
            $errors += $parsed.Errors
            $skipped += $parsed.Skipped
            foreach ($fl in @($parsed.Failures)) {
                $allFailures.Add($fl)
            }
            $wOk = ($w.Process.ExitCode -eq 0) -and (-not $parsed.ParseError) -and ($parsed.Failed -eq 0) -and ($parsed.Errors -eq 0) -and ($parsed.Skipped -eq 0) -and ($parsed.Total -gt 0)
            if (-not $wOk) {
                $allOk = $false
                $wLogsSrc = Join-Path $w.InstallAbs 'data\logs'
                if (Test-Path -LiteralPath $wLogsSrc -PathType Container) {
                    $wLogFiles = @(Get-ChildItem -LiteralPath $wLogsSrc -File -ErrorAction SilentlyContinue)
                    if ($wLogFiles.Count -gt 0) {
                        $safeWName = $w.Name -replace '[^A-Za-z0-9._-]', '_'
                        $snapDst = Join-Path $WorkRunDir "failed-logs-$safeWName"
                        New-Item -ItemType Directory -Path $snapDst -Force | Out-Null
                        foreach ($lf in $wLogFiles) {
                            Copy-Item -LiteralPath $lf.FullName -Destination (Join-Path $snapDst $lf.Name) -Force -ErrorAction SilentlyContinue
                        }
                        $failedWorkerLogDirs.Add($snapDst)
                    }
                }
            }

            $workerSummaries.Add([PSCustomObject]@{
                Name       = $w.Name
                Files      = $w.FileCount
                ElapsedSec = [Math]::Round($w.Stopwatch.Elapsed.TotalSeconds, 3)
                Total      = $parsed.Total
                Passed     = $parsed.Passed
                Failed     = $parsed.Failed
                Errors     = $parsed.Errors
                ExitCode   = $w.Process.ExitCode
            })
        }

        return [PSCustomObject]@{
            Label         = $Label
            Status        = if ($allOk -and $total -gt 0) { 'PASS' } else { 'FAIL' }
            Workers       = $workers.Count
            Total         = $total
            Passed        = $passed
            Failed        = $failed
            Errors        = $errors
            Skipped       = $skipped
            WallSec       = [Math]::Round($sw.Elapsed.TotalSeconds, 3)
            Failures      = @($allFailures)
            WorkerRuns    = @($workerSummaries)
            FailedLogDirs = @($failedWorkerLogDirs)
        }
    }
    finally {
        foreach ($w in $workers) {
            try {
                $wProc = if ($null -ne $w.PSObject.Properties['Process']) { $w.Process } else { $null }
                $wPid = if ($null -ne $w.PSObject.Properties['Pid']) { $w.Pid } else { $null }
                $null = Stop-QaPhpServer -Process $wProc -CachedPid $wPid -WaitTimeoutMs 3000
            }
            catch { }
            try { if ($null -ne $w.PSObject.Properties['StdoutTask'] -and $null -ne $w.StdoutTask) { $null = $w.StdoutTask.Wait(2000) } } catch { }
            try { if ($null -ne $w.PSObject.Properties['StderrTask'] -and $null -ne $w.StderrTask) { $null = $w.StderrTask.Wait(2000) } } catch { }
            if (Test-Path -LiteralPath $w.InstallAbs) {
                try { Remove-QaDirectorySafe -Path $w.InstallAbs } catch { }
            }
        }
        foreach ($tmpDirToClean in $createdWorkerTmpDirs) {
            if (-not [string]::IsNullOrWhiteSpace($tmpDirToClean) -and (Test-Path -LiteralPath $tmpDirToClean)) {
                try { Remove-QaDirectorySafe -Path $tmpDirToClean } catch { }
            }
        }
    }
}

function Invoke-VcLiveBugReproOnPackage {
    param(
        [Parameter(Mandatory = $true)][string]$RefLabel,
        [Parameter(Mandatory = $true)][string]$PackageDirPath,
        [Parameter(Mandatory = $true)][string[]]$BugIds,
        [Parameter(Mandatory = $true)][object]$ToolchainObj,
        [Parameter(Mandatory = $true)][string]$VerifyLiveScript,
        [string]$RunTag = '',
        [string]$LogSnapshotDir = ''
    )

    $effectiveRunTag = if (-not [string]::IsNullOrWhiteSpace($RunTag)) {
        $RunTag
    }
    else {
        "p$PID-$([Guid]::NewGuid().ToString('N').Substring(0, 6))"
    }
    $installDir = Join-Path $repoRoot "build\repro-vc-$RefLabel-$effectiveRunTag"
    $liveTmpBase = if ((Get-Variable -Name 'runDir' -ErrorAction SilentlyContinue) -and -not [string]::IsNullOrWhiteSpace($runDir)) {
        $runDir
    }
    else {
        Join-Path $repoRoot 'build'
    }
    $liveTmpDir = Join-Path $liveTmpBase "php-tmp-live-$RefLabel-$effectiveRunTag"
    $savedDbPwd = [Environment]::GetEnvironmentVariable('ESPO_QA_DB_PASSWORD', 'Process')
    $savedAdmPwd = [Environment]::GetEnvironmentVariable('ESPO_QA_ADMIN_PASSWORD', 'Process')
    $savedTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
    $savedTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
    $savedTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    $rawLines = @()
    $vcLiveSecVar = Get-Variable -Name 'vcRedactSecrets' -ErrorAction SilentlyContinue
    $liveRedactSecrets = if ($null -ne $vcLiveSecVar -and $null -ne $vcLiveSecVar.Value) {
        @($vcLiveSecVar.Value)
    }
    else {
        $dbPwdVar = Get-Variable -Name 'DbPassword' -ErrorAction SilentlyContinue
        $dbPwdVal = if ($null -ne $dbPwdVar -and $null -ne $dbPwdVar.Value) { [string]$dbPwdVar.Value } else { '' }
        @($dbPwdVal, 'QaRepro123!')
    }
    try {
        New-Item -ItemType Directory -Path $liveTmpDir -Force | Out-Null
        Reset-QaDatabase -Toolchain $ToolchainObj -DatabaseName $ReproDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
        if (Test-Path -LiteralPath $installDir) {
            Remove-QaDirectorySafe -Path $installDir
        }
        Invoke-QaRobocopy -SourceDir $PackageDirPath -DestinationDir $installDir -Mirror

        $env:TEMP = $liveTmpDir
        $env:TMP = $liveTmpDir
        $env:TMPDIR = $liveTmpDir
        $env:ESPO_QA_DB_PASSWORD = $DbPassword
        $env:ESPO_QA_ADMIN_PASSWORD = 'QaRepro123!'
        $phpArgs = @(
            '-d', 'memory_limit=1024M',
            '-d', 'opcache.enable_cli=0',
            '-d', 'opcache.restrict_api=',
            '-d', 'date.timezone=UTC',
            '-d', 'session.auto_start=0',
            '-d', 'display_errors=0',
            '-d', 'display_startup_errors=0',
            '-d', "sys_temp_dir=$liveTmpDir",
            '-d', 'session.save_handler=files',
            '-d', "session.save_path=$liveTmpDir",
            $VerifyLiveScript,
            "--target-dir=$installDir",
            "--db-host=$DbHost",
            "--db-port=$DbPort",
            "--db-name=$ReproDbName",
            "--db-user=$DbUser",
            '--admin-user=admin',
            "--only=$($BugIds -join ',')"
        )
        if ([string]::IsNullOrEmpty($DbPassword)) {
            $phpArgs += '--db-password='
        }

        $PSNativeCommandUseErrorActionPreference = $false
        $raw = @(& $ToolchainObj.PhpBin @phpArgs 2>&1)
        $rawLines = @($raw | ForEach-Object { $_.ToString() })
        $code = $LASTEXITCODE
        $stdout = (@($raw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $stderr = (@($raw | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        if ([string]::IsNullOrWhiteSpace($stdout)) {
            $safeStderr = Protect-QaSecretText -Text $stderr -Secrets $liveRedactSecrets
            throw "verify-live-bugs.php ($RefLabel) produced empty stdout (exit=$code): $safeStderr"
        }
        $hasStderrFatal = (-not [string]::IsNullOrWhiteSpace($stderr)) -and (
            $stderr -match '(?i)(?:\b(?:Fatal error|Parse error|Core Error|Core Warning|Compile error|Unable to initialize module|Allowed memory size of \d+ bytes exhausted)\b|\b(?:PHP Startup|PHP Warning|PHP Notice|PHP Deprecated):|\bUncaught\s+[A-Za-z_\\][A-Za-z0-9_\\]*)'
        )
        if ($hasStderrFatal) {
            $safeStderrFull = Protect-QaSecretText -Text $stderr -Secrets $liveRedactSecrets
            $errExcerpt = if ($safeStderrFull.Length -gt 400) { $safeStderrFull.Substring(0, 400) + '...' } else { $safeStderrFull }
            throw "verify-live-bugs.php ($RefLabel) emitted PHP startup/warning/fatal/uncaught error on stderr (exit=$code): $errExcerpt"
        }
        $obj = $null
        if ($stdout.StartsWith('{') -and $stdout.EndsWith('}')) {
            try {
                $candidate = $stdout | ConvertFrom-Json -ErrorAction Stop
                if ($null -ne $candidate -and $candidate -is [PSCustomObject]) {
                    $obj = $candidate
                }
            }
            catch {
                $obj = $null
            }
        }
        if ($null -eq $obj) {
            $safeStdoutFull = Protect-QaSecretText -Text $stdout -Secrets $liveRedactSecrets
            $outExcerpt = if ($safeStdoutFull.Length -gt 400) { $safeStdoutFull.Substring(0, 400) + '...' } else { $safeStdoutFull }
            throw "verify-live-bugs.php ($RefLabel) emitted non-JSON stdout prefix/suffix or malformed JSON (exit=$code): $outExcerpt"
        }
        $obj | Add-Member -NotePropertyName '_exitCode' -NotePropertyValue $code -Force
        return $obj
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
        if ($null -eq $savedDbPwd) { Remove-Item Env:ESPO_QA_DB_PASSWORD -ErrorAction SilentlyContinue } else { $env:ESPO_QA_DB_PASSWORD = $savedDbPwd }
        if ($null -eq $savedAdmPwd) { Remove-Item Env:ESPO_QA_ADMIN_PASSWORD -ErrorAction SilentlyContinue } else { $env:ESPO_QA_ADMIN_PASSWORD = $savedAdmPwd }
        [Environment]::SetEnvironmentVariable('TEMP', $savedTemp, 'Process')
        [Environment]::SetEnvironmentVariable('TMP', $savedTmp, 'Process')
        [Environment]::SetEnvironmentVariable('TMPDIR', $savedTmpDir, 'Process')
        if (Test-Path -LiteralPath $liveTmpDir) {
            try { Remove-QaDirectorySafe -Path $liveTmpDir } catch { }
        }
        if (-not [string]::IsNullOrWhiteSpace($LogSnapshotDir)) {
            try {
                $srcLogDir = Join-Path $installDir 'data\logs'
                $hasLogs = (Test-Path -LiteralPath $srcLogDir -PathType Container) -and (@(Get-ChildItem -LiteralPath $srcLogDir -File -ErrorAction SilentlyContinue).Count -gt 0)
                if ($hasLogs -or $rawLines.Count -gt 0) {
                    New-Item -ItemType Directory -Path $LogSnapshotDir -Force | Out-Null
                    if ($hasLogs) {
                        foreach ($logItem in @(Get-ChildItem -LiteralPath $srcLogDir -Force -ErrorAction SilentlyContinue)) {
                            Copy-Item -LiteralPath $logItem.FullName -Destination $LogSnapshotDir -Recurse -Force -ErrorAction SilentlyContinue
                        }
                    }
                    if ($rawLines.Count -gt 0) {
                        $safeRunnerOut = Protect-QaSecretText -Text (($rawLines -join "`n") + "`n") -Secrets $liveRedactSecrets
                        [System.IO.File]::WriteAllText(
                            (Join-Path $LogSnapshotDir 'runner-output.log'),
                            $safeRunnerOut,
                            [System.Text.UTF8Encoding]::new($false)
                        )
                    }
                }
            }
            catch { }
        }
        if (Test-Path -LiteralPath $installDir) {
            try { Remove-QaDirectorySafe -Path $installDir } catch { }
        }
    }
}

function Get-VcLiveReproRunnerState {
    param(
        [AllowNull()][object]$Report,
        [Parameter(Mandatory = $true)][string]$RefDescription,
        [string[]]$ExpectedBugIds = @()
    )

    if ($null -eq $Report) {
        return [PSCustomObject]@{
            RunnerError       = "$RefDescription runner error: verify-live-bugs.php returned null report."
            HasFailureSignal  = $true
            BugErrorCount     = 0
            ResultCount       = 0
        }
    }

    $hasStrictExitCode = $Report.PSObject.Properties['_exitCode'] -and ($null -ne $Report._exitCode) -and (($Report._exitCode -is [int]) -or ($Report._exitCode -is [long]))
    if (-not $hasStrictExitCode) {
        return [PSCustomObject]@{
            RunnerError      = "$RefDescription runner error: missing or non-integer _exitCode in verify-live-bugs.php report."
            HasFailureSignal = $true
            BugErrorCount    = 0
            ResultCount      = 0
        }
    }
    $exitCode = [int]$Report._exitCode
    $topErr = if ($Report.PSObject.Properties['error'] -and -not [string]::IsNullOrWhiteSpace([string]$Report.error)) {
        [string]$Report.error
    }
    else {
        ''
    }

    # Route through shared Test-QaLiveReproGate for strict schema, case-sensitive status, duplicate bugId,
    # summary parity, and expected-ID membership validation.
    $gate = Test-QaLiveReproGate -Report $Report -PhpExitCode $exitCode -ExpectedBugIds $ExpectedBugIds
    $structuralReasons = @($gate.FailureReasons | Where-Object {
        ($_ -notmatch '^verify-live-bugs\.php exited with code ') -and
        ($_ -ne 'report.ok is not strict boolean true') -and
        ($_ -notmatch '^recomputed error count is ')
    })

    $hasFailureSignal = (-not $gate.RunnerClean) -or (-not [string]::IsNullOrWhiteSpace($topErr))
    $runnerError = ''
    if (-not [string]::IsNullOrWhiteSpace($topErr)) {
        $runnerError = "$RefDescription runner error (exit=$exitCode): $topErr"
    }
    elseif ($structuralReasons.Count -gt 0) {
        $runnerError = "$RefDescription runner integrity error (exit=$exitCode): $($structuralReasons -join '; ')"
    }
    elseif (-not $gate.RunnerClean -and $gate.Errors -eq 0) {
        $runnerError = "$RefDescription runner error (exit=$exitCode): $($gate.FailureReasons -join '; ')"
    }

    return [PSCustomObject]@{
        RunnerError      = $runnerError
        HasFailureSignal = $hasFailureSignal
        BugErrorCount    = $gate.Errors
        ResultCount      = $gate.Total
    }
}

function Resolve-VcLiveBugTransition {
    param(
        [Parameter(Mandatory = $true)][string]$BaseStatus,
        [Parameter(Mandatory = $true)][string]$TargetStatus,
        [Parameter(Mandatory = $true)][bool]$IsExplicitBug
    )

    $ordEq = [System.StringComparison]::Ordinal
    if ([string]::Equals($BaseStatus, 'ERROR', $ordEq) -or [string]::Equals($TargetStatus, 'ERROR', $ordEq)) {
        return [PSCustomObject]@{ Verdict = 'ERROR'; TransitionOk = $false }
    }
    elseif ([string]::Equals($BaseStatus, 'REPRODUCED', $ordEq) -and [string]::Equals($TargetStatus, 'FIXED', $ordEq)) {
        return [PSCustomObject]@{ Verdict = 'FIXED_VERIFIED'; TransitionOk = $true }
    }
    elseif ([string]::Equals($BaseStatus, 'FIXED', $ordEq) -and [string]::Equals($TargetStatus, 'FIXED', $ordEq)) {
        if ($IsExplicitBug) {
            return [PSCustomObject]@{ Verdict = 'NOT_REPRODUCED_ON_BASE'; TransitionOk = $false }
        }
        return [PSCustomObject]@{ Verdict = 'STAYS_FIXED'; TransitionOk = $true }
    }
    elseif ([string]::Equals($BaseStatus, 'FIXED', $ordEq) -and [string]::Equals($TargetStatus, 'REPRODUCED', $ordEq)) {
        return [PSCustomObject]@{ Verdict = 'REGRESSED'; TransitionOk = $false }
    }
    elseif ([string]::Equals($BaseStatus, 'REPRODUCED', $ordEq) -and [string]::Equals($TargetStatus, 'REPRODUCED', $ordEq)) {
        # Informational when auto-detected by file overlap, strict FAIL if explicitly requested via -ReproBugIds
        return [PSCustomObject]@{
            Verdict      = if ($IsExplicitBug) { 'NOT_FIXED' } else { 'STILL_OPEN' }
            TransitionOk = (-not $IsExplicitBug)
        }
    }
    else {
        # Fail closed on any unexpected/corrupted status string (never fall through to STILL_OPEN)
        return [PSCustomObject]@{ Verdict = 'ERROR'; TransitionOk = $false }
    }
}

$toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -ComposerBin $ComposerBin -MariaDbBinDir $MariaDbBinDir
if (-not $toolchain.PhpBin) { throw 'PHP executable not found.' }
$phpunitBin = Join-Path $repoRoot 'vendor\bin\phpunit'
$reproBootstrap = Join-Path $PSScriptRoot 'repro-bootstrap.php'
$verifyLiveScript = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
if (-not (Test-Path -LiteralPath $phpunitBin -PathType Leaf)) {
    throw "PHPUnit not found at '$phpunitBin'. Run composer install first."
}

$origPath = $env:PATH
$envKeysToSave = @('MYSQL_PWD')
$savedEnv = @{}
foreach ($k in $envKeysToSave) {
    $savedEnv[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
}
$mariaDbHandle = $null
$mariaDbAttempted = $false
$mariaDbAttemptedAtUtc = $null
$headBackupDir = ''
$targetPkgDir = Join-Path $defaults.TmpRoot "espocrm-qa-vc-target-$runId"
$basePkgDir = Join-Path $defaults.TmpRoot "espocrm-qa-vc-base-$runId"
$unitWorkDir = Join-Path $defaults.TmpRoot "espocrm-qa-vc-unit-$runId"
$headSwapped = $false
$liveBuildDir = ''
$vcInstallRel = "build/test-$DbPort-p$PID"
$buildTestDir = Join-Path $repoRoot "build\test-$DbPort-p$PID"
$vcFailureLogDirs = [System.Collections.Generic.List[string]]::new()
$vcSavedArtifactDir = ''
$vcArtifactsSaved = $false
$vcDbReady = $false
$vcRequiredSchemas = @()

$snapshotVcBuildTestLogs = {
    param([string]$Tag)
    $srcLogs = Join-Path $buildTestDir 'data\logs'
    if (-not (Test-Path -LiteralPath $srcLogs -PathType Container)) {
        return
    }
    $logFiles = @(Get-ChildItem -LiteralPath $srcLogs -File -ErrorAction SilentlyContinue)
    if ($logFiles.Count -eq 0) {
        return
    }
    $safeTag = $Tag -replace '[^A-Za-z0-9._-]', '_'
    $snapDst = Join-Path $runDir "failed-logs-$safeTag"
    New-Item -ItemType Directory -Path $snapDst -Force | Out-Null
    foreach ($lf in $logFiles) {
        Copy-Item -LiteralPath $lf.FullName -Destination (Join-Path $snapDst $lf.Name) -Force -ErrorAction SilentlyContinue
    }
    $vcFailureLogDirs.Add($snapDst)
}

$saveVcFailureArtifacts = {
    if ($vcArtifactsSaved) {
        return
    }
    try {
        $vcJunitList = @(Get-ChildItem -LiteralPath $runDir -Filter 'junit-*.xml' -File -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName })
        $vcWorkerLogs = [System.Collections.Generic.List[string]]::new()
        foreach ($wPat in @('worker-*-stdout.log', 'worker-*-stderr.log')) {
            foreach ($wf in @(Get-ChildItem -LiteralPath $runDir -Filter $wPat -File -ErrorAction SilentlyContinue)) {
                $vcWorkerLogs.Add($wf.FullName)
            }
        }
        $vcExtraDirs = [System.Collections.Generic.List[string]]::new()
        if ($vcFailureLogDirs.Count -eq 0) {
            $vcExtraDirs.Add((Join-Path $buildTestDir 'data\logs'))
        }
        else {
            foreach ($sd in @($vcFailureLogDirs)) {
                $vcExtraDirs.Add($sd)
            }
        }
        $vcDumpDbs = if ($vcDbReady) {
            if (@($vcRequiredSchemas).Count -gt 0) { @($vcRequiredSchemas) } else { @($TestDbName) }
        }
        else {
            @()
        }
        $vcMariaDiag = Resolve-QaMariaDbFailureDiagLogs -TmpRoot $defaults.TmpRoot -DbPort $DbPort -MariaDbHandle $mariaDbHandle -Attempted $mariaDbAttempted -AttemptedAtUtc $mariaDbAttemptedAtUtc
        foreach ($vcMariaExtra in @($vcMariaDiag.ExtraFiles)) {
            if (-not [string]::IsNullOrWhiteSpace($vcMariaExtra) -and -not $vcWorkerLogs.Contains($vcMariaExtra)) {
                $vcWorkerLogs.Add($vcMariaExtra)
            }
        }
        $script:vcSavedArtifactDir = Save-QaFailureArtifacts `
            -RepoRoot $repoRoot `
            -RunId "change-verify-$runId" `
            -JunitFiles @($vcJunitList) `
            -ConsoleLogPath $consoleLogPath `
            -MariaDbErrorLog $vcMariaDiag.ErrorLog `
            -ExtraLogDirs @($vcExtraDirs) `
            -ExtraFiles @($vcWorkerLogs) `
            -Toolchain $toolchain `
            -DbHost $DbHost `
            -DbPort $DbPort `
            -DbUser $DbUser `
            -DbPassword $DbPassword `
            -RedactSecrets $vcRedactSecrets `
            -DumpDatabases $vcDumpDbs `
            -Metadata @{ baseRef = $BaseRef; targetRef = $TargetRef }
        $script:vcArtifactsSaved = $true
        Write-VcLog "Failure artifacts saved: $script:vcSavedArtifactDir" 'Yellow'
    }
    catch {
        Write-VcLog "[WARN] Failed saving failure artifacts: $($_.Exception.Message)" 'Yellow'
    }
}

$overallPass = $false
$liveBuildLock = $null

try {
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
    $extraPhpArgs = @(Get-QaPhpDisableShellExecArgs -Toolchain $toolchain)

    # Resolve refs
    $headSha = (Invoke-VcGit -GitArgs @('rev-parse', '--verify', 'HEAD^{commit}') | Select-Object -First 1).Trim()
    $baseSha = (Invoke-VcGit -GitArgs @('rev-parse', '--verify', "${BaseRef}^{commit}") | Select-Object -First 1).Trim()
    $targetSha = (Invoke-VcGit -GitArgs @('rev-parse', '--verify', "${TargetRef}^{commit}") | Select-Object -First 1).Trim()
    $baseShort = $baseSha.Substring(0, 10)
    $targetShort = $targetSha.Substring(0, 10)
    $targetSubject = (Invoke-VcGit -GitArgs @('show', '-s', '--format=%s', $targetSha) | Select-Object -First 1).Trim()
    $baseSubject = (Invoke-VcGit -GitArgs @('show', '-s', '--format=%s', $baseSha) | Select-Object -First 1).Trim()

    if ([string]::IsNullOrWhiteSpace($resolvedReportPath)) {
        $resolvedReportPath = Join-Path $defaults.ArtifactsRoot "change-verify-${targetShort}-${runId}.md"
    }

    Write-VcLog "=== EspoCRM Core Change Verification ($baseShort -> $targetShort, Workers=$Workers) ===" 'Cyan'
    Write-VcLog "BaseRef   : $BaseRef ($baseShort) — $baseSubject" 'DarkGray'
    Write-VcLog "TargetRef : $TargetRef ($targetShort) — $targetSubject" 'DarkGray'

    $hasDirtyTargetScope = $false
    if ($targetSha -eq $headSha) {
        $wtDirtyLines = @(Invoke-VcGit -GitArgs @('status', '--porcelain=v1', '-uall') | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
        if ($wtDirtyLines.Count -gt 0) {
            $hasDirtyTargetScope = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @($wtDirtyLines)
            $dirtyPreview = ($wtDirtyLines | Select-Object -First 8 | ForEach-Object { $_.Trim() }) -join ', '
            if ($wtDirtyLines.Count -gt 8) {
                $dirtyPreview += ", ... (+$($wtDirtyLines.Count - 8) more)"
            }
            if ($hasDirtyTargetScope) {
                Write-VcLog "[WARN] TargetRef '$TargetRef' resolves to HEAD ($targetShort) with dirty working-tree edits under runtime overlay or test paths ($($wtDirtyLines.Count) path(s): $dirtyPreview). Isolating TargetRef into a clean committed HEAD overlay and unit workdir so BaseRef..TargetRef strictly compares committed refs." 'Yellow'
            }
            else {
                Write-VcLog "[INFO] TargetRef '$TargetRef' resolves to HEAD ($targetShort) with unrelated dirty path(s) outside overlay/test scope ($($wtDirtyLines.Count) path(s): $dirtyPreview)." 'DarkGray'
            }
        }
    }

    # 1. Inspect diff between BaseRef and TargetRef
    $diffRaw = Invoke-VcGit -GitArgs @('diff', '--name-status', '--no-renames', $baseSha, $targetSha)
    $changedAppFiles = [System.Collections.Generic.List[string]]::new()
    $changedUnitTests = [System.Collections.Generic.List[string]]::new()
    $changedIntegrationTests = [System.Collections.Generic.List[string]]::new()
    $changedOtherFiles = [System.Collections.Generic.List[string]]::new()
    $allChangedEntries = [System.Collections.Generic.List[object]]::new()

    foreach ($line in $diffRaw) {
        if ([string]::IsNullOrWhiteSpace($line)) { continue }
        $parts = $line -split "`t", 2
        if ($parts.Count -lt 2) { continue }
        $st = $parts[0].Trim().Substring(0, 1).ToUpperInvariant()
        $rel = $parts[1].Trim().Replace('\', '/')
        $allChangedEntries.Add([PSCustomObject]@{ Status = $st; Path = $rel })

        if (Test-QaOverlayPath -Path $rel) {
            $changedAppFiles.Add($rel)
        }
        elseif ($rel -match '^tests/unit/.*Test\.php$' -and $st -ne 'D') {
            $changedUnitTests.Add($rel)
        }
        elseif ($rel -match '^tests/integration/.*Test\.php$' -and $st -ne 'D') {
            $changedIntegrationTests.Add($rel)
        }
        else {
            $changedOtherFiles.Add($rel)
        }
    }

    Write-VcLog "Diff files: total=$($allChangedEntries.Count) (application=$($changedAppFiles.Count), unitTests=$($changedUnitTests.Count), integrationTests=$($changedIntegrationTests.Count), other=$($changedOtherFiles.Count))" 'Cyan'

    $needsTargetOverlay = ($targetSha -ne $headSha) -or $hasDirtyTargetScope
    $targetAllIntegrationRelPaths = @()
    $targetIntegrationRelPaths = @()
    if ($needsTargetOverlay) {
        $targetTreeLines = Invoke-VcGit -GitArgs @('ls-tree', '-r', '--name-only', $targetSha, '--', 'tests/integration/')
        $targetAllIntegrationRelPaths = @(
            $targetTreeLines |
            ForEach-Object { $_.Trim().Replace('\', '/') } |
            Where-Object { -not [string]::IsNullOrWhiteSpace($_) }
        )
        $targetIntegrationRelPaths = @(
            $targetAllIntegrationRelPaths |
            Where-Object { $_ -match '^tests/integration/Espo/.*Test\.php$' }
        )
    }

    $impact = Resolve-VcImpactMapping `
        -ChangedAppFiles @($changedAppFiles) `
        -ChangedTestFiles @($changedIntegrationTests) `
        -ExtraModuleNames $ExtraModules `
        -RepoRootPath $repoRoot `
        -TargetIntegrationRelPaths $targetIntegrationRelPaths

    $effectiveLiveBugIds = [System.Collections.Generic.List[string]]::new()
    $seenBugFinal = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    foreach ($b in @($explicitLiveBugIds)) {
        if ($seenBugFinal.Add($b)) { $effectiveLiveBugIds.Add($b) }
    }
    foreach ($b in @($impact.AutoDetectedBugIds)) {
        if ($seenBugFinal.Add($b)) { $effectiveLiveBugIds.Add($b) }
    }

    Write-VcLog "Mapped affected integration test files: $($impact.Files.Count) file(s) (TargetRef-only=$($impact.TargetOnlyRelPaths.Count))." 'Cyan'
    if ($effectiveLiveBugIds.Count -gt 0) {
        Write-VcLog "Live-HEAD bug repro checks queued: $($effectiveLiveBugIds -join ', ')" 'Cyan'
    }

    # 2. Acquire cross-process live-build lock, recover any leftover HEAD backup, prepare clean HEAD build package, and isolate MariaDB 3307
    $espoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
    $liveBuildDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
    $headBackupDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion.qa-head-backup-$runId"

    $liveBuildLock = Enter-QaLiveBuildLock -RepoRoot $repoRoot -EspoVersion $espoVersion -CallerName 'verify-change.ps1' -RunId $runId
    $recovery = Restore-QaInterruptedHeadBackup -RepoRoot $repoRoot -EspoVersion $espoVersion
    if ($recovery.Recovered) {
        Write-VcLog "[RECOVERY] Restored interrupted HEAD backup '$($recovery.RestoredFrom)' into '$liveBuildDir'." 'Yellow'
    }
    if ($recovery.RemovedBackups.Count -gt 0) {
        Write-VcLog "[RECOVERY] Removed $($recovery.RemovedBackups.Count) stale/incomplete leftover backup(s): $($recovery.RemovedBackups -join ', ')" 'Yellow'
    }

    $isUnitRepro = (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) -and ($ReproTestPath.Replace('\', '/') -match '(^|/)tests/unit(/|$)')
    $needsBaseOverlay = ($effectiveLiveBugIds.Count -gt 0) -or (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) -or ($ProveNewTestsFailOnBase -and ($changedUnitTests.Count -gt 0 -or $changedIntegrationTests.Count -gt 0))

    # Compute Check 3 target integration test selection once up front (single source of truth
    # shared by $needsDb, -UseExistingDb required-schema validation, and Check 3 execution).
    $headToTargetIntegDiffSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $headToTargetIntegDeletedSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $dirtyIntegUntrackedRelPaths = @()
    $dirtyIntegHeadExportRelPaths = @()
    if ($needsTargetOverlay) {
        $targetAllIntegSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
        foreach ($tAll in @($targetAllIntegrationRelPaths)) {
            if (-not [string]::IsNullOrWhiteSpace($tAll)) {
                [void]$targetAllIntegSet.Add($tAll.Trim().Replace('\', '/'))
            }
        }
        $h2tLines = Invoke-VcGit -GitArgs @('diff', '--name-only', '--diff-filter=AM', '--no-renames', $headSha, $targetSha, '--', 'tests/integration/')
        foreach ($h2t in $h2tLines) {
            if (-not [string]::IsNullOrWhiteSpace($h2t)) {
                [void]$headToTargetIntegDiffSet.Add($h2t.Trim().Replace('\', '/'))
            }
        }
        $h2tDelLines = Invoke-VcGit -GitArgs @('diff', '--name-only', '--diff-filter=D', '--no-renames', $headSha, $targetSha, '--', 'tests/integration/')
        foreach ($h2tDel in $h2tDelLines) {
            if (-not [string]::IsNullOrWhiteSpace($h2tDel)) {
                $normDel = $h2tDel.Trim().Replace('\', '/')
                if (-not $targetAllIntegSet.Contains($normDel)) {
                    [void]$headToTargetIntegDeletedSet.Add($normDel)
                }
            }
        }

        # Scrub any dirty/untracked local working-tree edits under tests/integration/ so TargetRef != HEAD
        # never runs dirty local test/helper files instead of committed TargetRef (or clean HEAD) files.
        $headTreeAllLines = Invoke-VcGit -GitArgs @('ls-tree', '-r', '--name-only', $headSha, '--', 'tests/integration/')
        $headAllIntegrationRelPaths = @(
            $headTreeAllLines |
            ForEach-Object { $_.Trim().Replace('\', '/') } |
            Where-Object { -not [string]::IsNullOrWhiteSpace($_) }
        )
        $dirtyIntegAdj = Get-VcDirtyIntegrationOverlayAdjustments `
            -TargetAllIntegrationRelPaths $targetAllIntegrationRelPaths `
            -HeadAllIntegrationRelPaths $headAllIntegrationRelPaths
        foreach ($fe in @($dirtyIntegAdj.ForceExportRelPaths)) {
            [void]$headToTargetIntegDiffSet.Add($fe)
        }
        foreach ($fd in @($dirtyIntegAdj.ForceDeletedRelPaths)) {
            [void]$headToTargetIntegDeletedSet.Add($fd)
        }
        $dirtyIntegHeadExportRelPaths = @($dirtyIntegAdj.ForceExportFromHeadRelPaths)
        $dirtyIntegUntrackedRelPaths = @($dirtyIntegAdj.UntrackedRelPaths)
        $dirtyIntegTotal = @($dirtyIntegAdj.ForceExportRelPaths).Count + $dirtyIntegHeadExportRelPaths.Count + @($dirtyIntegAdj.ForceDeletedRelPaths).Count + $dirtyIntegUntrackedRelPaths.Count
        if ($dirtyIntegTotal -gt 0) {
            Write-VcLog "[WARN] Isolated $dirtyIntegTotal dirty/untracked local tests/integration/ path(s) from TargetRef ($targetShort) (re-export-target=$($dirtyIntegAdj.ForceExportRelPaths.Count), re-export-head=$($dirtyIntegHeadExportRelPaths.Count), exclude-absent=$($dirtyIntegAdj.ForceDeletedRelPaths.Count), exclude-untracked=$($dirtyIntegUntrackedRelPaths.Count))." 'Yellow'
        }
    }
    $check3Selection = Select-VcCheck3IntegrationFiles `
        -ImpactFiles @($impact.Files) `
        -RepoRootPath $repoRoot `
        -AlreadyRunRelPaths @($changedIntegrationTests) `
        -NeedsTargetOverlay $needsTargetOverlay `
        -HeadToTargetModifiedRelPaths @($headToTargetIntegDiffSet) `
        -HeadToTargetDeletedRelPaths @($headToTargetIntegDeletedSet) `
        -TargetOnlyRelPaths @($impact.TargetOnlyRelPaths) `
        -ExcludedUntrackedRelPaths $dirtyIntegUntrackedRelPaths `
        -HeadExportRelPaths $dirtyIntegHeadExportRelPaths
    $vcCheck3Count = @($check3Selection.LocalFiles).Count + @($check3Selection.ExportRelPaths).Count + @($check3Selection.ExportFromHeadRelPaths).Count
    $vcHasIntegrationRepro = (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) -and (-not $isUnitRepro)
    $needsDb = ($vcCheck3Count -gt 0) -or ($changedIntegrationTests.Count -gt 0) -or $vcHasIntegrationRepro -or ($effectiveLiveBugIds.Count -gt 0)

    $vcRequiredSchemas = [System.Collections.Generic.List[string]]::new()
    if ($needsDb) {
        $vcSeenSchemas = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
        $addVcSchema = {
            param([string]$SchemaName)
            if (-not [string]::IsNullOrWhiteSpace($SchemaName) -and $vcSeenSchemas.Add($SchemaName)) {
                $vcRequiredSchemas.Add($SchemaName)
            }
        }
        $vcCanUseWorkers = ($Workers -gt 1) -and ($vcCheck3Count -ge 2)
        $vcNeedsBaseTestDb = ($changedIntegrationTests.Count -gt 0) `
            -or $vcHasIntegrationRepro `
            -or ($vcCheck3Count -gt 0 -and -not $vcCanUseWorkers)
        if ($vcNeedsBaseTestDb) {
            & $addVcSchema $TestDbName
        }
        if ($vcCanUseWorkers) {
            for ($wIdx = 1; $wIdx -le $Workers; $wIdx++) {
                & $addVcSchema "${TestDbName}_w${wIdx}"
            }
        }
        if ($effectiveLiveBugIds.Count -gt 0) {
            & $addVcSchema $ReproDbName
        }
        if ($vcRequiredSchemas.Count -eq 0) {
            & $addVcSchema $TestDbName
        }
    }

    $preflight = Assert-QaEnvironmentPreflight `
        -ScriptDir $PSScriptRoot `
        -NeedsDb $needsDb `
        -CheckLiveDb:($UseExistingDb -and $needsDb) `
        -RequiredDbNames @($vcRequiredSchemas) `
        -RequireComposer $false `
        -RequireVendor $true `
        -DbHost $DbHost `
        -DbPort $DbPort `
        -DbUser $DbUser `
        -DbPassword $DbPassword `
        -PhpBin $PhpBin `
        -ComposerBin $ComposerBin `
        -MariaDbBinDir $MariaDbBinDir
    $phpVersion = $preflight.PhpVersion

    if (Test-VcPackageMissingOrStale -RepoRootPath $repoRoot -PackageDirPath $liveBuildDir) {
        Write-VcLog "Building/syncing clean HEAD package build/EspoCRM-$espoVersion..." 'Cyan'
        $null = Build-QaEspoPackage -RepoRoot $repoRoot -DestinationDir $liveBuildDir
    }

    $mariaDbVersion = 'n/a (not required)'
    if ($needsDb) {
        if (-not $toolchain.MariaDbClient -or (-not $UseExistingDb -and -not $toolchain.MariaDbDaemon)) {
            throw 'MariaDB binaries not found.'
        }
        if ($UseExistingDb) {
            $ping = (@(Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT 1;' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw) -join '').Trim()
            if ($ping -ne '1') { throw "Existing MariaDB check failed on ${DbHost}:$DbPort." }
            $dbReq = Assert-QaDbRequirements -Toolchain $toolchain -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -RequiredSchemas @($vcRequiredSchemas)
            Write-VcLog "Using existing MariaDB on ${DbHost}:$DbPort (version=$($dbReq.Version), time_zone=$($dbReq.SessionTimeZone), charset=$($dbReq.CharacterSetServer), maxPacket=$($dbReq.MaxAllowedPacket), InnoDB=$($dbReq.InnoDbSupport))." 'Green'
        }
        else {
            $mariaDbAttempted = $true
            $mariaDbAttemptedAtUtc = [DateTime]::UtcNow
            $mariaDbHandle = Start-QaMariaDb `
                -Toolchain $toolchain `
                -Port $DbPort `
                -DataDir $defaults.MariaDbDataDir `
                -TmpDir $defaults.MariaDbTmpDir `
                -DbUser $DbUser `
                -DbPassword $DbPassword
            Write-VcLog "Started isolated QA MariaDB (PID=$($mariaDbHandle.Pid), 127.0.0.1:$DbPort)." 'Green'
        }
        $mariaDbVersion = (@(Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT VERSION();' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw) -join '').Trim()
        $vcDbReady = $true
    }

    # Integration PHPUnit runs rely strictly on per-run TEST_CONFIG_PATH; never touch repo-root tests/integration/config.php.
    # Prepare base & target overlay packages (zero mutation to repo application/)
    if ($needsBaseOverlay) {
        Build-VcOverlayPackage -RefSha $baseSha -HeadSha $headSha -BasePackageDir $liveBuildDir -DestinationDir $basePkgDir -EspoVersion $espoVersion
    }
    if ($needsTargetOverlay) {
        Build-VcOverlayPackage -RefSha $targetSha -HeadSha $headSha -BasePackageDir $liveBuildDir -DestinationDir $targetPkgDir -EspoVersion $espoVersion
    }

    # Export any added/modified test files and non-*Test.php integration support files from TargetRef if TargetRef != HEAD
    $exportedUnitFiles = [System.Collections.Generic.List[string]]::new()
    $exportedIntegFiles = [System.Collections.Generic.List[string]]::new()
    $targetTestsRoot = Join-Path $runDir 'target-tests'
    $activeIntegTestsOverrideDir = ''
    $activeIntegDenyRelPathsEnv = ''
    if ($needsTargetOverlay) {
        $supportPaths = @(Get-VcTargetIntegrationSupportPaths -RelativePaths @($headToTargetIntegDiffSet))
        $headSupportPaths = @(Get-VcTargetIntegrationSupportPaths -RelativePaths @($dirtyIntegHeadExportRelPaths))
        $deniedSupportPaths = @(
            Get-VcDeniedIntegrationSupportRelPaths `
                -HeadToTargetDeletedRelPaths @($headToTargetIntegDeletedSet) `
                -UntrackedRelPaths @($dirtyIntegUntrackedRelPaths) `
                -PresentInTargetRelPaths @($targetAllIntegrationRelPaths)
        )
        if ($deniedSupportPaths.Count -gt 0) {
            $activeIntegDenyRelPathsEnv = ConvertTo-Json -InputObject @($deniedSupportPaths) -Compress
            Write-VcLog "Configured integration helper denylist ($($deniedSupportPaths.Count) deleted/untracked repo support PHP file(s))." 'DarkGray'
        }
        if ($supportPaths.Count -gt 0 -or $headSupportPaths.Count -gt 0) {
            $testDataChanged = [System.Collections.Generic.List[string]]::new()
            foreach ($sRel in $supportPaths) {
                $sDest = Join-Path $targetTestsRoot ($sRel -replace '/', '\')
                Export-VcGitBlob -GitSpec "${targetSha}:${sRel}" -DestinationPath $sDest -PackageRoot $targetTestsRoot
                if ($sRel -match '^tests/integration/testData/') {
                    $testDataChanged.Add($sRel)
                }
            }
            foreach ($hsRel in $headSupportPaths) {
                $hsDest = Join-Path $targetTestsRoot ($hsRel -replace '/', '\')
                Export-VcGitBlob -GitSpec "${headSha}:${hsRel}" -DestinationPath $hsDest -PackageRoot $targetTestsRoot
            }
            $activeIntegTestsOverrideDir = Join-Path $targetTestsRoot 'tests\integration'
            Write-VcLog "Exported $($supportPaths.Count) TargetRef + $($headSupportPaths.Count) clean-HEAD non-*Test.php integration support file(s) into isolated PSR-4 override." 'DarkGray'
            if ($testDataChanged.Count -gt 0) {
                Write-VcLog "[WARN] TargetRef modifies $($testDataChanged.Count) tests/integration/testData/ fixture file(s) ($($testDataChanged -join ', ')); note Tester::loadData() resolves testData/ relative to repo working tree." 'Yellow'
            }
        }
    }
    foreach ($uRel in $changedUnitTests) {
        if ($needsTargetOverlay) {
            $dest = Join-Path $targetTestsRoot ($uRel -replace '/', '\')
            Export-VcGitBlob -GitSpec "${targetSha}:${uRel}" -DestinationPath $dest -PackageRoot $targetTestsRoot
            $exportedUnitFiles.Add($dest)
        }
        else {
            $exportedUnitFiles.Add((Join-Path $repoRoot ($uRel -replace '/', '\')))
        }
    }
    foreach ($iRel in $changedIntegrationTests) {
        if ($needsTargetOverlay) {
            $dest = Join-Path $targetTestsRoot ($iRel -replace '/', '\')
            Export-VcGitBlob -GitSpec "${targetSha}:${iRel}" -DestinationPath $dest -PackageRoot $targetTestsRoot
            $exportedIntegFiles.Add($dest)
        }
        else {
            $exportedIntegFiles.Add((Join-Path $repoRoot ($iRel -replace '/', '\')))
        }
    }

    # Export explicit -ReproTestPath from TargetRef when TargetRef != HEAD and the file exists in TargetRef
    $reproRelPath = ''
    $effectiveReproTestTarget = $ReproTestPath
    $reproExportedFromTarget = $false
    $reproTargetObjType = ''
    if (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) {
        $reproTrimmed = $ReproTestPath.Trim()
        $effectiveReproTestTarget = $reproTrimmed
        if ([System.IO.Path]::IsPathRooted($reproTrimmed) -and (-not [System.IO.Path]::IsPathFullyQualified($reproTrimmed))) {
            throw "Parameter -ReproTestPath '$ReproTestPath' must be a repository-relative or fully qualified path (drive-relative paths are not allowed)."
        }
        if ([System.IO.Path]::IsPathFullyQualified($reproTrimmed)) {
            $fullReproNorm = [System.IO.Path]::GetFullPath($reproTrimmed)
            $rootNormSlash = [System.IO.Path]::GetFullPath($repoRoot).TrimEnd('\', '/') + '\'
            if ($fullReproNorm.StartsWith($rootNormSlash, [System.StringComparison]::OrdinalIgnoreCase)) {
                $reproRelPath = [System.IO.Path]::GetRelativePath($repoRoot, $fullReproNorm).Replace('\', '/')
            }
        }
        else {
            $reproRelPath = $reproTrimmed.Replace('\', '/')
            while ($reproRelPath.StartsWith('./')) {
                $reproRelPath = $reproRelPath.Substring(2)
            }
        }

        if ((Test-VcShouldExportReproFromTarget -TargetSha $targetSha -HeadSha $headSha -NeedsTargetOverlay $needsTargetOverlay -ReproRelPath $reproRelPath) -and (Test-VcGitObjectExists -GitSpec "${targetSha}:${reproRelPath}")) {
            $reproTargetObjType = Get-VcGitObjectType -GitSpec "${targetSha}:${reproRelPath}"
            if (-not $isUnitRepro) {
                if ($reproTargetObjType -eq 'blob') {
                    $destRepro = Join-Path $targetTestsRoot ($reproRelPath -replace '/', '\')
                    Export-VcGitBlob -GitSpec "${targetSha}:${reproRelPath}" -DestinationPath $destRepro -PackageRoot $targetTestsRoot
                    $effectiveReproTestTarget = $destRepro
                    $reproExportedFromTarget = $true
                    Write-VcLog "Exported -ReproTestPath '$reproRelPath' from TargetRef ($targetShort)." 'DarkGray'
                }
                elseif ($reproTargetObjType -eq 'tree') {
                    $treeFiles = Invoke-VcGit -GitArgs @('ls-tree', '-r', '--name-only', $targetSha, '--', $reproRelPath)
                    foreach ($tf in $treeFiles) {
                        if ([string]::IsNullOrWhiteSpace($tf)) { continue }
                        $tfRel = $tf.Trim().Replace('\', '/')
                        $destTf = Join-Path $targetTestsRoot ($tfRel -replace '/', '\')
                        Export-VcGitBlob -GitSpec "${targetSha}:${tfRel}" -DestinationPath $destTf -PackageRoot $targetTestsRoot
                    }
                    $effectiveReproTestTarget = Join-Path $targetTestsRoot ($reproRelPath -replace '/', '\')
                    $reproExportedFromTarget = $true
                    Write-VcLog "Exported -ReproTestPath directory '$reproRelPath' from TargetRef ($targetShort)." 'DarkGray'
                }
            }
            else {
                $reproExportedFromTarget = $true
            }
        }

        if (-not $reproExportedFromTarget -and -not [System.IO.Path]::IsPathFullyQualified($effectiveReproTestTarget)) {
            $repoAnchoredRepro = if (-not [string]::IsNullOrWhiteSpace($reproRelPath)) {
                Join-Path $repoRoot ($reproRelPath -replace '/', '\')
            } else { '' }
            if (-not [string]::IsNullOrWhiteSpace($repoAnchoredRepro) -and (Test-Path -LiteralPath $repoAnchoredRepro)) {
                $effectiveReproTestTarget = [System.IO.Path]::GetFullPath($repoAnchoredRepro)
            }
            else {
                $effectiveReproTestTarget = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($effectiveReproTestTarget)
            }
        }
    }

    # Swap TargetRef package into build/EspoCRM-<ver> if TargetRef != HEAD (restored unconditionally in finally)
    $activeAppOverrideDir = ''
    if ($needsTargetOverlay) {
        Move-QaDirectorySafe -SourceDir $liveBuildDir -DestinationDir $headBackupDir
        $headSwapped = $true
        Move-QaDirectorySafe -SourceDir $targetPkgDir -DestinationDir $liveBuildDir
        $activeAppOverrideDir = Join-Path $liveBuildDir 'application\Espo'
        if (Test-Path -LiteralPath $buildTestDir) {
            Remove-QaDirectorySafe -Path $buildTestDir
        }
    }

    # =========================================================================
    # CHECK 1/3: Existing Full Unit Suite (tests/unit) against TargetRef
    # =========================================================================
    $unitSummary = [PSCustomObject]@{
        Status     = 'SKIPPED'
        Total      = 0
        Passed     = 0
        Failed     = 0
        Errors     = 0
        Skipped    = 0
        ElapsedSec = 0.0
        Failures   = @()
    }
    $unitWorkDirPrepared = $false
    if ($needsTargetOverlay -and (-not $SkipUnit -or $changedUnitTests.Count -gt 0 -or $isUnitRepro)) {
        Initialize-VcUnitWorkDir -PackageSourceDir $liveBuildDir -DestinationDir $unitWorkDir -RefSha $targetSha -HeadSha $headSha -TestOverlayRefSha $targetSha -PreserveRelPath $(if ($isUnitRepro) { $reproRelPath } else { '' })
        if ($isUnitRepro -and $reproExportedFromTarget -and -not [string]::IsNullOrWhiteSpace($reproRelPath)) {
            if ($reproTargetObjType -eq 'blob') {
                Export-VcGitBlob -GitSpec "${targetSha}:${reproRelPath}" -DestinationPath (Join-Path $unitWorkDir ($reproRelPath -replace '/', '\')) -PackageRoot $unitWorkDir
                Write-VcLog "Exported unit -ReproTestPath '$reproRelPath' from TargetRef ($targetShort) into isolated unit workdir." 'DarkGray'
            }
            elseif ($reproTargetObjType -eq 'tree') {
                $treeFiles = Invoke-VcGit -GitArgs @('ls-tree', '-r', '--name-only', $targetSha, '--', $reproRelPath)
                foreach ($tf in $treeFiles) {
                    if ([string]::IsNullOrWhiteSpace($tf)) { continue }
                    $tfRel = $tf.Trim().Replace('\', '/')
                    Export-VcGitBlob -GitSpec "${targetSha}:${tfRel}" -DestinationPath (Join-Path $unitWorkDir ($tfRel -replace '/', '\')) -PackageRoot $unitWorkDir
                }
                Write-VcLog "Exported unit -ReproTestPath directory '$reproRelPath' from TargetRef ($targetShort) into isolated unit workdir." 'DarkGray'
            }
        }
        $unitWorkDirPrepared = $true
    }

    if (-not $SkipUnit) {
        Write-VcLog "[1/3] Running FULL unit suite (tests/unit) against $targetShort..." 'Cyan'
        $unitJunit = Join-Path $runDir 'junit-full-unit.xml'
        if ($unitWorkDirPrepared) {
            $unitRun = Invoke-VcPhpUnitSingle `
                -Label 'full-unit' `
                -PhpExe $toolchain.PhpBin `
                -PhpUnitBin (Join-Path $unitWorkDir 'vendor\bin\phpunit') `
                -TargetArgs @('-c', (Join-Path $unitWorkDir 'phpunit.xml'), 'tests/unit') `
                -JunitPath $unitJunit `
                -BootstrapFile (Join-Path $unitWorkDir 'vendor\autoload.php') `
                -WorkingDir $unitWorkDir `
                -ExtraPhpArgs $extraPhpArgs
        }
        else {
            $unitRun = Invoke-VcPhpUnitSingle `
                -Label 'full-unit' `
                -PhpExe $toolchain.PhpBin `
                -PhpUnitBin $phpunitBin `
                -TargetArgs @('tests/unit') `
                -JunitPath $unitJunit `
                -ExtraPhpArgs $extraPhpArgs
        }
        $unitOk = Test-QaSuiteSummaryPassed `
            -ExitCode $unitRun.ExitCode `
            -Total $unitRun.Parsed.Total `
            -Passed $unitRun.Parsed.Passed `
            -Failed $unitRun.Parsed.Failed `
            -Errors $unitRun.Parsed.Errors `
            -Skipped $unitRun.Parsed.Skipped `
            -ParseError ([bool]$unitRun.Parsed.ParseError)
        $unitSummary = [PSCustomObject]@{
            Status     = if ($unitOk) { 'PASS' } else { 'FAIL' }
            Total      = $unitRun.Parsed.Total
            Passed     = $unitRun.Parsed.Passed
            Failed     = $unitRun.Parsed.Failed
            Errors     = $unitRun.Parsed.Errors
            Skipped    = $unitRun.Parsed.Skipped
            ElapsedSec = $unitRun.ElapsedSec
            Failures   = @($unitRun.Parsed.Failures)
        }
        Write-VcLog "[1/3] Full Unit Suite: $($unitSummary.Status) ($($unitSummary.Passed)/$($unitSummary.Total), failed=$($unitSummary.Failed), errors=$($unitSummary.Errors), skipped=$($unitSummary.Skipped), time=$($unitSummary.ElapsedSec)s)" $(if ($unitOk) { 'Green' } else { 'Red' })
    }

    # =========================================================================
    # CHECK 2/3: Newly Added / Modified Tests & Repro Proofs
    # =========================================================================
    Write-VcLog "[2/3] Running new/modified tests and reproduction proofs..." 'Cyan'
    $reproSectionPass = $true
    $newTestsTargetResults = [System.Collections.Generic.List[object]]::new()
    $newTestsBaseResults = [System.Collections.Generic.List[object]]::new()
    $explicitReproResult = $null
    $liveBugCompareResults = [System.Collections.Generic.List[object]]::new()

    # 2a. New/modified unit tests on TargetRef
    for ($uIdx = 0; $uIdx -lt $changedUnitTests.Count; $uIdx++) {
        $uRel = $changedUnitTests[$uIdx]
        $label = "u$($uIdx + 1)-$([System.IO.Path]::GetFileNameWithoutExtension($uRel))"
        $jPath = Join-Path $runDir "junit-new-unit-$label.xml"
        if ($unitWorkDirPrepared) {
            $r = Invoke-VcPhpUnitSingle `
                -Label "new-unit-$label" `
                -PhpExe $toolchain.PhpBin `
                -PhpUnitBin (Join-Path $unitWorkDir 'vendor\bin\phpunit') `
                -TargetArgs @('-c', (Join-Path $unitWorkDir 'phpunit.xml'), $uRel) `
                -JunitPath $jPath `
                -BootstrapFile (Join-Path $unitWorkDir 'vendor\autoload.php') `
                -WorkingDir $unitWorkDir `
                -ExtraPhpArgs $extraPhpArgs
        }
        else {
            $r = Invoke-VcPhpUnitSingle `
                -Label "new-unit-$label" `
                -PhpExe $toolchain.PhpBin `
                -PhpUnitBin $phpunitBin `
                -TargetArgs @((Join-Path $repoRoot ($uRel -replace '/', '\'))) `
                -JunitPath $jPath `
                -ExtraPhpArgs $extraPhpArgs
        }
        $ok = ($r.ExitCode -eq 0) -and (-not $r.Parsed.ParseError) -and ($r.Parsed.Failed -eq 0) -and ($r.Parsed.Errors -eq 0) -and ($r.Parsed.Skipped -eq 0) -and ($r.Parsed.Passed -gt 0)
        if (-not $ok) { $reproSectionPass = $false }
        $newTestsTargetResults.Add([PSCustomObject]@{
            Kind          = 'unit'
            File          = $uRel
            Status        = if ($ok) { 'PASS' } else { 'FAIL' }
            Passed        = $r.Parsed.Passed
            Total         = $r.Parsed.Total
            Failed        = $r.Parsed.Failed
            Errors        = $r.Parsed.Errors
            Skipped       = $r.Parsed.Skipped
            ElapsedSec    = $r.ElapsedSec
            Failures      = @($r.Parsed.Failures)
            PassedTestIds = @($r.Parsed.PassedTestIds)
        })
        Write-VcLog "  [new unit] ${uRel}: $(if ($ok) { 'PASS' } else { 'FAIL' }) ($($r.Parsed.Passed)/$($r.Parsed.Total), $($r.ElapsedSec)s)" $(if ($ok) { 'Green' } else { 'Red' })
    }

    # 2b. New/modified integration tests on TargetRef (on real MariaDB)
    for ($iIdx = 0; $iIdx -lt $exportedIntegFiles.Count; $iIdx++) {
        $iFile = $exportedIntegFiles[$iIdx]
        $iRel = $changedIntegrationTests[$iIdx]
        $label = "i$($iIdx + 1)-$([System.IO.Path]::GetFileNameWithoutExtension($iFile))"
        $jPath = Join-Path $runDir "junit-new-integ-$label.xml"
        $cfgPath = Join-Path $repoRoot 'tests\integration\config-env.php'
        $newIntegPhpUnitCfg = Join-Path $runDir "phpunit-new-integ-$label.xml"
        $null = New-QaPhpUnitShardConfig -OutputPath $newIntegPhpUnitCfg -RepoRoot $repoRoot -SuiteName "new-integ-$label" -TestFiles @($iFile)
        $null = Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
        $r = Invoke-VcPhpUnitSingle `
            -Label "new-integ-$label" `
            -PhpExe $toolchain.PhpBin `
            -PhpUnitBin $phpunitBin `
            -TargetArgs @('-c', $newIntegPhpUnitCfg) `
            -JunitPath $jPath `
            -BootstrapFile $(if ($needsTargetOverlay) { $reproBootstrap } else { '' }) `
            -OverrideAppDir $activeAppOverrideDir `
            -OverrideIntegrationTestsDir $activeIntegTestsOverrideDir `
            -DenyIntegrationTestsRelPaths $activeIntegDenyRelPathsEnv `
            -DbNameForRun $TestDbName `
            -InstallPathForRun $vcInstallRel `
            -ConfigPathForRun $cfgPath `
            -ExtraPhpArgs $extraPhpArgs
        $ok = ($r.ExitCode -eq 0) -and (-not $r.Parsed.ParseError) -and ($r.Parsed.Failed -eq 0) -and ($r.Parsed.Errors -eq 0) -and ($r.Parsed.Skipped -eq 0) -and ($r.Parsed.Passed -gt 0)
        if (-not $ok) {
            $reproSectionPass = $false
            & $snapshotVcBuildTestLogs "new-integ-$label"
        }
        $newTestsTargetResults.Add([PSCustomObject]@{
            Kind          = 'integration'
            File          = $iRel
            Status        = if ($ok) { 'PASS' } else { 'FAIL' }
            Passed        = $r.Parsed.Passed
            Total         = $r.Parsed.Total
            Failed        = $r.Parsed.Failed
            Errors        = $r.Parsed.Errors
            Skipped       = $r.Parsed.Skipped
            ElapsedSec    = $r.ElapsedSec
            Failures      = @($r.Parsed.Failures)
            PassedTestIds = @($r.Parsed.PassedTestIds)
        })
        Write-VcLog "  [new integ] ${iRel}: $(if ($ok) { 'PASS' } else { 'FAIL' }) ($($r.Parsed.Passed)/$($r.Parsed.Total), $($r.ElapsedSec)s)" $(if ($ok) { 'Green' } else { 'Red' })
    }

    # 2c. Live-HEAD bug repro checks on TargetRef (and BaseRef below)
    $liveTargetMap = @{}
    $liveTargetError = ''
    $liveTargetLogSnapDir = ''
    if ($effectiveLiveBugIds.Count -gt 0) {
        Write-VcLog "  [live-repro TargetRef=$targetShort] Running verify-live-bugs.php ($($effectiveLiveBugIds -join ', '))..." 'Cyan'
        $liveTargetLogSnapDir = Join-Path $runDir "live-repro-logs-target-$targetShort"
        try {
            $liveTargetReport = Invoke-VcLiveBugReproOnPackage `
                -RefLabel "target-$targetShort" `
                -PackageDirPath $liveBuildDir `
                -BugIds @($effectiveLiveBugIds) `
                -ToolchainObj $toolchain `
                -VerifyLiveScript $verifyLiveScript `
                -RunTag $runId `
                -LogSnapshotDir $liveTargetLogSnapDir
        }
        catch {
            if (Test-Path -LiteralPath $liveTargetLogSnapDir -PathType Container) {
                $vcFailureLogDirs.Add($liveTargetLogSnapDir)
            }
            throw
        }
        $liveTargetState = Get-VcLiveReproRunnerState -Report $liveTargetReport -RefDescription "TargetRef($targetShort)" -ExpectedBugIds @($effectiveLiveBugIds)
        if (-not [string]::IsNullOrWhiteSpace($liveTargetState.RunnerError)) {
            $liveTargetError = $liveTargetState.RunnerError
            Write-VcLog "  [live-repro ERROR] $liveTargetError" 'Red'
            $reproSectionPass = $false
            if (Test-Path -LiteralPath $liveTargetLogSnapDir -PathType Container) {
                $vcFailureLogDirs.Add($liveTargetLogSnapDir)
            }
        }
        elseif ($liveTargetState.HasFailureSignal) {
            Write-VcLog "  [live-repro ERROR] TargetRef($targetShort) reported $($liveTargetState.BugErrorCount) per-bug ERROR(s) in batch of $($liveTargetState.ResultCount) bug(s)." 'Red'
            $reproSectionPass = $false
            if (Test-Path -LiteralPath $liveTargetLogSnapDir -PathType Container) {
                $vcFailureLogDirs.Add($liveTargetLogSnapDir)
            }
        }
        if ($null -ne $liveTargetReport -and $liveTargetReport.PSObject.Properties['results'] -and $null -ne $liveTargetReport.results) {
            foreach ($item in @($liveTargetReport.results)) {
                if ($null -ne $item -and $item.PSObject.Properties['bugId'] -and -not [string]::IsNullOrWhiteSpace([string]$item.bugId)) {
                    $liveTargetMap[[string]$item.bugId] = $item
                }
            }
        }
    }

    # 2d. Explicit -ReproTestPath on TargetRef
    $explicitReproTargetRun = $null
    if (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) {
        if ($isUnitRepro -and $unitWorkDirPrepared) {
            $unitReproTarget = if (-not [string]::IsNullOrWhiteSpace($reproRelPath) -and (Test-Path -LiteralPath (Join-Path $unitWorkDir ($reproRelPath -replace '/', '\')))) {
                $reproRelPath
            }
            else {
                $effectiveReproTestTarget
            }
            $reproTargetArgs = [System.Collections.Generic.List[string]]::new()
            $reproTargetArgs.Add('-c')
            $reproTargetArgs.Add((Join-Path $unitWorkDir 'phpunit.xml'))
            $reproTargetArgs.Add($unitReproTarget)
            if (-not [string]::IsNullOrWhiteSpace($ReproFilter)) {
                $reproTargetArgs.Add('--filter')
                $reproTargetArgs.Add($ReproFilter)
            }
            $explicitReproTargetRun = Invoke-VcPhpUnitSingle `
                -Label 'repro-target' `
                -PhpExe $toolchain.PhpBin `
                -PhpUnitBin (Join-Path $unitWorkDir 'vendor\bin\phpunit') `
                -TargetArgs @($reproTargetArgs) `
                -JunitPath (Join-Path $runDir 'junit-repro-target.xml') `
                -BootstrapFile (Join-Path $unitWorkDir 'vendor\autoload.php') `
                -WorkingDir $unitWorkDir `
                -ExtraPhpArgs $extraPhpArgs
        }
        else {
            $reproTargetArgs = [System.Collections.Generic.List[string]]::new()
            if (-not $isUnitRepro) {
                $reproTargetFiles = if (Test-Path -LiteralPath $effectiveReproTestTarget -PathType Container) {
                    @(Get-ChildItem -LiteralPath $effectiveReproTestTarget -Filter '*Test.php' -File -Recurse | Sort-Object FullName | ForEach-Object { $_.FullName })
                } else {
                    @($effectiveReproTestTarget)
                }
                if ($reproTargetFiles.Count -gt 0) {
                    $reproTargetPhpUnitCfg = Join-Path $runDir 'phpunit-repro-target.xml'
                    $null = New-QaPhpUnitShardConfig -OutputPath $reproTargetPhpUnitCfg -RepoRoot $repoRoot -SuiteName 'repro-target' -TestFiles $reproTargetFiles
                    $reproTargetArgs.Add('-c')
                    $reproTargetArgs.Add($reproTargetPhpUnitCfg)
                } else {
                    $reproTargetArgs.Add('--no-configuration')
                    $reproTargetArgs.Add($effectiveReproTestTarget)
                }
            } else {
                $reproTargetArgs.Add($effectiveReproTestTarget)
            }
            if (-not [string]::IsNullOrWhiteSpace($ReproFilter)) {
                $reproTargetArgs.Add('--filter')
                $reproTargetArgs.Add($ReproFilter)
            }
            if (-not $isUnitRepro) {
                $null = Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
            }
            $explicitReproTargetRun = Invoke-VcPhpUnitSingle `
                -Label 'repro-target' `
                -PhpExe $toolchain.PhpBin `
                -PhpUnitBin $phpunitBin `
                -TargetArgs @($reproTargetArgs) `
                -JunitPath (Join-Path $runDir 'junit-repro-target.xml') `
                -BootstrapFile $(if ($needsTargetOverlay -and -not $isUnitRepro) { $reproBootstrap } else { '' }) `
                -OverrideAppDir $(if ($isUnitRepro) { '' } else { $activeAppOverrideDir }) `
                -OverrideIntegrationTestsDir $(if ($isUnitRepro) { '' } else { $activeIntegTestsOverrideDir }) `
                -DenyIntegrationTestsRelPaths $(if ($isUnitRepro) { '' } else { $activeIntegDenyRelPathsEnv }) `
                -DbNameForRun $(if ($isUnitRepro) { '' } else { $TestDbName }) `
                -InstallPathForRun $(if ($isUnitRepro) { '' } else { $vcInstallRel }) `
                -ConfigPathForRun $(if ($isUnitRepro) { '' } else { Join-Path $repoRoot 'tests\integration\config-env.php' }) `
                -ExtraPhpArgs $extraPhpArgs
            if (-not $isUnitRepro) {
                $reproTargetOk = ($explicitReproTargetRun.ExitCode -eq 0) -and (-not $explicitReproTargetRun.Parsed.ParseError) -and ($explicitReproTargetRun.Parsed.Failed -eq 0) -and ($explicitReproTargetRun.Parsed.Errors -eq 0) -and ($explicitReproTargetRun.Parsed.Skipped -eq 0) -and ($explicitReproTargetRun.Parsed.Passed -gt 0)
                if (-not $reproTargetOk) {
                    & $snapshotVcBuildTestLogs 'repro-target'
                }
            }
        }
    }

    # =========================================================================
    # CHECK 3/3: Affected Integration Test Classes (2-Worker LPT Parallel)
    # =========================================================================
    # Exclude files already executed in Check 2b (new/modified integration tests) to avoid
    # duplicate runs and guarantee Check 3 never runs a stale HEAD copy of a modified test.
    # Reuse $check3Selection computed up front (single source of truth with DB schema validation).
    if ($check3Selection.SkippedDeletedRelPaths.Count -gt 0) {
        Write-VcLog "Skipping $($check3Selection.SkippedDeletedRelPaths.Count) integration test file(s) deleted in TargetRef ($targetShort): $($check3Selection.SkippedDeletedRelPaths -join ', ')" 'DarkGray'
    }
    $check3Files = [System.Collections.Generic.List[string]]::new()
    foreach ($localImp in @($check3Selection.LocalFiles)) {
        $check3Files.Add($localImp)
    }
    foreach ($expRel in @($check3Selection.ExportRelPaths)) {
        $dest = Join-Path $targetTestsRoot ($expRel -replace '/', '\')
        Export-VcGitBlob -GitSpec "${targetSha}:${expRel}" -DestinationPath $dest -PackageRoot $targetTestsRoot
        $check3Files.Add($dest)
    }
    foreach ($headExpRel in @($check3Selection.ExportFromHeadRelPaths)) {
        $dest = Join-Path $targetTestsRoot ($headExpRel -replace '/', '\')
        Export-VcGitBlob -GitSpec "${headSha}:${headExpRel}" -DestinationPath $dest -PackageRoot $targetTestsRoot
        $check3Files.Add($dest)
    }

    Write-VcLog "[3/3] Running affected integration test classes ($($check3Files.Count) file(s), Workers=$Workers) against $targetShort..." 'Cyan'
    $affectedIntegSummary = Invoke-VcIntegrationParallel `
        -Label 'affected-integration' `
        -TestFiles @($check3Files) `
        -WorkerCount $Workers `
        -ToolchainObj $toolchain `
        -PhpUnitBin $phpunitBin `
        -BootstrapFile $(if ($needsTargetOverlay) { $reproBootstrap } else { (Join-Path $repoRoot 'vendor\autoload.php') }) `
        -OverrideAppDir $activeAppOverrideDir `
        -OverrideIntegrationTestsDir $activeIntegTestsOverrideDir `
        -DenyIntegrationTestsRelPaths $activeIntegDenyRelPathsEnv `
        -WorkRunDir $runDir `
        -ExtraPhpArgs $extraPhpArgs
    Write-VcLog "[3/3] Affected Integration: $($affectedIntegSummary.Status) ($($affectedIntegSummary.Passed)/$($affectedIntegSummary.Total), failed=$($affectedIntegSummary.Failed), errors=$($affectedIntegSummary.Errors), wall=$($affectedIntegSummary.WallSec)s)" $(if ($affectedIntegSummary.Status -eq 'PASS' -or $affectedIntegSummary.Status -eq 'SKIPPED') { 'Green' } else { 'Red' })
    if ($affectedIntegSummary.PSObject.Properties['FailedLogDirs']) {
        foreach ($fDir in @($affectedIntegSummary.FailedLogDirs)) {
            if (-not [string]::IsNullOrWhiteSpace($fDir)) {
                $vcFailureLogDirs.Add($fDir)
            }
        }
    }

    # =========================================================================
    # OPTIONAL BASE-REF BEFORE-PROOF (when BaseRef repro comparison is requested)
    # =========================================================================
    $baseProofGateReasons = [System.Collections.Generic.List[string]]::new()
    if ($needsBaseOverlay -and ($effectiveLiveBugIds.Count -gt 0 -or -not [string]::IsNullOrWhiteSpace($ReproTestPath) -or $ProveNewTestsFailOnBase)) {
        Write-VcLog "[BEFORE-PROOF] Verifying unfixed behavior on BaseRef $baseShort..." 'Cyan'

        # 2c-base: Live-HEAD bug repro on BaseRef
        $liveBaseError = ''
        $liveBaseLogSnapDir = ''
        if ($effectiveLiveBugIds.Count -gt 0) {
            $liveBaseLogSnapDir = Join-Path $runDir "live-repro-logs-base-$baseShort"
            try {
                $liveBaseReport = Invoke-VcLiveBugReproOnPackage `
                    -RefLabel "base-$baseShort" `
                    -PackageDirPath $basePkgDir `
                    -BugIds @($effectiveLiveBugIds) `
                    -ToolchainObj $toolchain `
                    -VerifyLiveScript $verifyLiveScript `
                    -RunTag $runId `
                    -LogSnapshotDir $liveBaseLogSnapDir
            }
            catch {
                if (Test-Path -LiteralPath $liveBaseLogSnapDir -PathType Container) {
                    $vcFailureLogDirs.Add($liveBaseLogSnapDir)
                }
                throw
            }
            $liveBaseState = Get-VcLiveReproRunnerState -Report $liveBaseReport -RefDescription "BaseRef($baseShort)" -ExpectedBugIds @($effectiveLiveBugIds)
            $anyLiveTransitionFailed = $false
            if (-not [string]::IsNullOrWhiteSpace($liveBaseState.RunnerError)) {
                $liveBaseError = $liveBaseState.RunnerError
                Write-VcLog "  [live-repro ERROR] $liveBaseError" 'Red'
                $reproSectionPass = $false
                $anyLiveTransitionFailed = $true
            }
            elseif ($liveBaseState.HasFailureSignal) {
                Write-VcLog "  [live-repro ERROR] BaseRef($baseShort) reported $($liveBaseState.BugErrorCount) per-bug ERROR(s) in batch of $($liveBaseState.ResultCount) bug(s)." 'Red'
                $reproSectionPass = $false
                $anyLiveTransitionFailed = $true
            }
            $liveBaseMap = @{}
            if ($null -ne $liveBaseReport -and $liveBaseReport.PSObject.Properties['results'] -and $null -ne $liveBaseReport.results) {
                foreach ($item in @($liveBaseReport.results)) {
                    if ($null -ne $item -and $item.PSObject.Properties['bugId'] -and -not [string]::IsNullOrWhiteSpace([string]$item.bugId)) {
                        $liveBaseMap[[string]$item.bugId] = $item
                    }
                }
            }
            foreach ($bugId in $effectiveLiveBugIds) {
                $bItem = if ($liveBaseMap.ContainsKey($bugId)) { $liveBaseMap[$bugId] } else { $null }
                $tItem = if ($liveTargetMap.ContainsKey($bugId)) { $liveTargetMap[$bugId] } else { $null }
                $bStatusRaw = if ($null -ne $bItem -and $bItem.PSObject.Properties['status']) { [string]$bItem.status } else { '' }
                $tStatusRaw = if ($null -ne $tItem -and $tItem.PSObject.Properties['status']) { [string]$tItem.status } else { '' }
                $bStatus = if (-not [string]::IsNullOrWhiteSpace($liveBaseError) -or [string]::IsNullOrWhiteSpace($bStatusRaw)) { 'ERROR' } else { $bStatusRaw }
                $tStatus = if (-not [string]::IsNullOrWhiteSpace($liveTargetError) -or [string]::IsNullOrWhiteSpace($tStatusRaw)) { 'ERROR' } else { $tStatusRaw }
                $isExplicitBug = $seenLiveBugIds.Contains($bugId)

                $transEval = Resolve-VcLiveBugTransition -BaseStatus $bStatus -TargetStatus $tStatus -IsExplicitBug $isExplicitBug
                $verdict = $transEval.Verdict
                $transitionOk = [bool]$transEval.TransitionOk

                if (-not $transitionOk) {
                    $reproSectionPass = $false
                    $anyLiveTransitionFailed = $true
                }
                $bActualRaw = if ($null -ne $bItem -and $bItem.PSObject.Properties['actual']) { [string]$bItem.actual } else { '' }
                $tActualRaw = if ($null -ne $tItem -and $tItem.PSObject.Properties['actual']) { [string]$tItem.actual } else { '' }
                $liveBugCompareResults.Add([PSCustomObject]@{
                    BugId        = $bugId
                    Explicit     = $isExplicitBug
                    BaseStatus   = $bStatus
                    TargetStatus = $tStatus
                    Verdict      = $verdict
                    BaseActual   = if (-not [string]::IsNullOrWhiteSpace($bActualRaw)) { $bActualRaw } elseif (-not [string]::IsNullOrWhiteSpace($liveBaseError)) { $liveBaseError } else { '' }
                    TargetActual = if (-not [string]::IsNullOrWhiteSpace($tActualRaw)) { $tActualRaw } elseif (-not [string]::IsNullOrWhiteSpace($liveTargetError)) { $liveTargetError } else { '' }
                })
                $logColor = if (-not $transitionOk) { 'Red' } elseif ($verdict -eq 'STILL_OPEN') { 'Yellow' } else { 'Green' }
                Write-VcLog "  [live-repro] ${bugId}: Base($baseShort)=$bStatus -> Target($targetShort)=$tStatus => $verdict" $logColor
            }
            if ($anyLiveTransitionFailed) {
                foreach ($lDir in @($liveTargetLogSnapDir, $liveBaseLogSnapDir)) {
                    if (-not [string]::IsNullOrWhiteSpace($lDir) -and (Test-Path -LiteralPath $lDir -PathType Container) -and -not ($vcFailureLogDirs -contains $lDir)) {
                        $vcFailureLogDirs.Add($lDir)
                    }
                }
            }
        }

        # Swap BaseRef into build/EspoCRM-<ver> if PHPUnit base proofs are needed
        if (-not [string]::IsNullOrWhiteSpace($ReproTestPath) -or $ProveNewTestsFailOnBase) {
            $targetTempSave = Join-Path $defaults.TmpRoot "espocrm-qa-vc-target-save-$runId"
            try {
                if ($headSwapped) {
                    Move-QaDirectorySafe -SourceDir $liveBuildDir -DestinationDir $targetTempSave
                }
                else {
                    Move-QaDirectorySafe -SourceDir $liveBuildDir -DestinationDir $headBackupDir
                    $headSwapped = $true
                }
                Move-QaDirectorySafe -SourceDir $basePkgDir -DestinationDir $liveBuildDir
                $baseAppOverride = Join-Path $liveBuildDir 'application\Espo'
                if (Test-Path -LiteralPath $buildTestDir) { Remove-QaDirectorySafe -Path $buildTestDir }

                # Ensure isolated $unitWorkDir is materialized/synced for BaseRef whenever running unit proofs on a non-HEAD ref (or reusing TargetRef's unitWorkDir)
                $needsBaseUnitWorkDir = ($isUnitRepro -and -not [string]::IsNullOrWhiteSpace($ReproTestPath)) -or ($ProveNewTestsFailOnBase -and $changedUnitTests.Count -gt 0)
                if ($needsBaseUnitWorkDir -and ($unitWorkDirPrepared -or ($baseSha -ne $headSha))) {
                    if ($unitWorkDirPrepared) {
                        Sync-VcUnitWorkDirAppOverlay -SourcePackageDir $liveBuildDir -UnitWorkDir $unitWorkDir
                    }
                    else {
                        Initialize-VcUnitWorkDir -PackageSourceDir $liveBuildDir -DestinationDir $unitWorkDir -RefSha $baseSha -HeadSha $headSha -TestOverlayRefSha $targetSha -PreserveRelPath $(if ($isUnitRepro) { $reproRelPath } else { '' })
                        $unitWorkDirPrepared = $true
                    }
                }

                if (-not [string]::IsNullOrWhiteSpace($ReproTestPath)) {
                    if ($isUnitRepro -and $unitWorkDirPrepared) {
                        $unitBaseReproTarget = if (-not [string]::IsNullOrWhiteSpace($reproRelPath) -and (Test-Path -LiteralPath (Join-Path $unitWorkDir ($reproRelPath -replace '/', '\')))) {
                            $reproRelPath
                        }
                        else {
                            $effectiveReproTestTarget
                        }
                        $reproBaseArgs = [System.Collections.Generic.List[string]]::new()
                        $reproBaseArgs.Add('-c')
                        $reproBaseArgs.Add((Join-Path $unitWorkDir 'phpunit.xml'))
                        $reproBaseArgs.Add($unitBaseReproTarget)
                        if (-not [string]::IsNullOrWhiteSpace($ReproFilter)) {
                            $reproBaseArgs.Add('--filter')
                            $reproBaseArgs.Add($ReproFilter)
                        }
                        $baseReproRun = Invoke-VcPhpUnitSingle `
                            -Label 'repro-base' `
                            -PhpExe $toolchain.PhpBin `
                            -PhpUnitBin (Join-Path $unitWorkDir 'vendor\bin\phpunit') `
                            -TargetArgs @($reproBaseArgs) `
                            -JunitPath (Join-Path $runDir 'junit-repro-base.xml') `
                            -BootstrapFile (Join-Path $unitWorkDir 'vendor\autoload.php') `
                            -WorkingDir $unitWorkDir `
                            -ExtraPhpArgs $extraPhpArgs
                    }
                    else {
                        $reproBaseArgs = [System.Collections.Generic.List[string]]::new()
                        if (-not $isUnitRepro) {
                            $reproBaseFiles = if (Test-Path -LiteralPath $effectiveReproTestTarget -PathType Container) {
                                @(Get-ChildItem -LiteralPath $effectiveReproTestTarget -Filter '*Test.php' -File -Recurse | Sort-Object FullName | ForEach-Object { $_.FullName })
                            } else {
                                @($effectiveReproTestTarget)
                            }
                            if ($reproBaseFiles.Count -gt 0) {
                                $reproBasePhpUnitCfg = Join-Path $runDir 'phpunit-repro-base.xml'
                                $null = New-QaPhpUnitShardConfig -OutputPath $reproBasePhpUnitCfg -RepoRoot $repoRoot -SuiteName 'repro-base' -TestFiles $reproBaseFiles
                                $reproBaseArgs.Add('-c')
                                $reproBaseArgs.Add($reproBasePhpUnitCfg)
                            } else {
                                $reproBaseArgs.Add('--no-configuration')
                                $reproBaseArgs.Add($effectiveReproTestTarget)
                            }
                        } else {
                            $reproBaseArgs.Add($effectiveReproTestTarget)
                        }
                        if (-not [string]::IsNullOrWhiteSpace($ReproFilter)) {
                            $reproBaseArgs.Add('--filter')
                            $reproBaseArgs.Add($ReproFilter)
                        }
                        if (-not $isUnitRepro) {
                            $null = Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
                        }
                        $baseReproRun = Invoke-VcPhpUnitSingle `
                            -Label 'repro-base' `
                            -PhpExe $toolchain.PhpBin `
                            -PhpUnitBin $phpunitBin `
                            -TargetArgs @($reproBaseArgs) `
                            -JunitPath (Join-Path $runDir 'junit-repro-base.xml') `
                            -BootstrapFile $(if ($isUnitRepro -and ($baseSha -eq $headSha)) { '' } else { $reproBootstrap }) `
                            -OverrideAppDir $(if ($isUnitRepro -and ($baseSha -eq $headSha)) { '' } else { $baseAppOverride }) `
                            -OverrideIntegrationTestsDir $(if ($isUnitRepro) { '' } else { $activeIntegTestsOverrideDir }) `
                            -DenyIntegrationTestsRelPaths $(if ($isUnitRepro) { '' } else { $activeIntegDenyRelPathsEnv }) `
                            -DbNameForRun $(if ($isUnitRepro) { '' } else { $TestDbName }) `
                            -InstallPathForRun $(if ($isUnitRepro) { '' } else { $vcInstallRel }) `
                            -ConfigPathForRun $(if ($isUnitRepro) { '' } else { Join-Path $repoRoot 'tests\integration\config-env.php' }) `
                            -ExtraPhpArgs $extraPhpArgs
                    }

                    $baseProof = Test-VcBaseFailureProof -RunResult $baseReproRun -AllowError ([bool]$AllowUnfixedError) -ErrorPattern $ExpectedErrorPattern
                    $baseFailedValid = $baseProof.ValidBaseFailure
                    $targetPassedValid = ($explicitReproTargetRun.ExitCode -eq 0) -and (-not $explicitReproTargetRun.Parsed.ParseError) -and ($explicitReproTargetRun.Parsed.Failed -eq 0) -and ($explicitReproTargetRun.Parsed.Errors -eq 0) -and ($explicitReproTargetRun.Parsed.Skipped -eq 0) -and ($explicitReproTargetRun.Parsed.Passed -gt 0)
                    $countParity = ($baseReproRun.Parsed.Total -eq $explicitReproTargetRun.Parsed.Total) -and ($baseReproRun.Parsed.Total -gt 0)
                    $reproTargetPassedSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
                    foreach ($tpId in @($explicitReproTargetRun.Parsed.PassedTestIds)) { [void]$reproTargetPassedSet.Add([string]$tpId) }
                    $reproBaseFaultIds = @($baseReproRun.Parsed.FaultTestIds)
                    $faultParity = ($reproBaseFaultIds.Count -gt 0) -and (@($reproBaseFaultIds | Where-Object { -not $reproTargetPassedSet.Contains([string]$_) }).Count -eq 0)
                    $reproVerified = $baseFailedValid -and $targetPassedValid -and $countParity -and $faultParity
                    if (-not $reproVerified) {
                        $reproSectionPass = $false
                        if (-not $isUnitRepro -and (-not $baseFailedValid -or -not $countParity -or -not $faultParity)) {
                            & $snapshotVcBuildTestLogs 'repro-base'
                        }
                    }

                    $explicitReproResult = [PSCustomObject]@{
                        TestPath         = $ReproTestPath
                        Filter           = $ReproFilter
                        BaseExitCode     = $baseReproRun.ExitCode
                        BaseFailed       = $baseFailedValid
                        BaseErrorsOnly   = $baseProof.ErrorsOnlyOnBase
                        BaseTotal        = $baseReproRun.Parsed.Total
                        BaseFailedCnt    = $baseReproRun.Parsed.Failed
                        BaseErrorCnt     = $baseReproRun.Parsed.Errors
                        BaseSkippedCnt   = $baseReproRun.Parsed.Skipped
                        BaseTimeSec      = $baseReproRun.ElapsedSec
                        TargetExitCode   = $explicitReproTargetRun.ExitCode
                        TargetPassed     = $targetPassedValid
                        TargetPassedCnt  = $explicitReproTargetRun.Parsed.Passed
                        TargetFailedCnt  = $explicitReproTargetRun.Parsed.Failed
                        TargetErrorCnt   = $explicitReproTargetRun.Parsed.Errors
                        TargetSkippedCnt = $explicitReproTargetRun.Parsed.Skipped
                        TargetTotal      = $explicitReproTargetRun.Parsed.Total
                        TargetTimeSec    = $explicitReproTargetRun.ElapsedSec
                        CountParity      = $countParity
                        FaultParity      = $faultParity
                        BaseFaultTestIds = @($reproBaseFaultIds)
                        Verified         = $reproVerified
                        BaseFailures     = @($baseReproRun.Parsed.Failures)
                        TargetFailures   = @($explicitReproTargetRun.Parsed.Failures)
                    }
                    Write-VcLog "  [explicit repro] Base($baseShort): fail=$($baseReproRun.Parsed.Failed)/err=$($baseReproRun.Parsed.Errors)/skip=$($baseReproRun.Parsed.Skipped) (errorsOnly=$($baseProof.ErrorsOnlyOnBase)) -> Target($targetShort): pass=$($explicitReproTargetRun.Parsed.Passed)/$($explicitReproTargetRun.Parsed.Total) (skip=$($explicitReproTargetRun.Parsed.Skipped)) => $(if ($reproVerified) { 'VERIFIED' } else { 'FAILED' })" $(if ($reproVerified) { 'Green' } else { 'Red' })
                }

                if ($ProveNewTestsFailOnBase) {
                    $targetTotalByFile = @{}
                    $targetPassedIdsByFile = @{}
                    foreach ($nrItem in $newTestsTargetResults) {
                        $fKey = "$($nrItem.Kind):$($nrItem.File)"
                        $targetTotalByFile[$fKey] = [int]$nrItem.Total
                        $tSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
                        foreach ($tpId in @($nrItem.PassedTestIds)) { [void]$tSet.Add([string]$tpId) }
                        $targetPassedIdsByFile[$fKey] = $tSet
                    }
                    for ($uIdx = 0; $uIdx -lt $changedUnitTests.Count; $uIdx++) {
                        $uRel = $changedUnitTests[$uIdx]
                        $lbl = "u$($uIdx + 1)-$([System.IO.Path]::GetFileNameWithoutExtension($uRel))"
                        if ($unitWorkDirPrepared) {
                            $rb = Invoke-VcPhpUnitSingle -Label "base-unit-$lbl" -PhpExe $toolchain.PhpBin -PhpUnitBin (Join-Path $unitWorkDir 'vendor\bin\phpunit') -TargetArgs @('-c', (Join-Path $unitWorkDir 'phpunit.xml'), $uRel) -JunitPath (Join-Path $runDir "junit-base-unit-$lbl.xml") -BootstrapFile (Join-Path $unitWorkDir 'vendor\autoload.php') -WorkingDir $unitWorkDir -ExtraPhpArgs $extraPhpArgs
                        }
                        else {
                            $uFile = Join-Path $repoRoot ($uRel -replace '/', '\')
                            $rb = Invoke-VcPhpUnitSingle -Label "base-unit-$lbl" -PhpExe $toolchain.PhpBin -PhpUnitBin $phpunitBin -TargetArgs @($uFile) -JunitPath (Join-Path $runDir "junit-base-unit-$lbl.xml") -BootstrapFile $reproBootstrap -OverrideAppDir $baseAppOverride -ExtraPhpArgs $extraPhpArgs
                        }
                        $uProof = Test-VcBaseFailureProof -RunResult $rb -AllowError ([bool]$AllowUnfixedError) -ErrorPattern $ExpectedErrorPattern
                        $uTargetTotal = if ($targetTotalByFile.ContainsKey("unit:$uRel")) { [int]$targetTotalByFile["unit:$uRel"] } else { 0 }
                        $uCountParity = (-not $rb.Parsed.ParseError) -and ($rb.Parsed.Total -gt 0) -and ($rb.Parsed.Total -eq $uTargetTotal)
                        $uBaseFaultIds = @($rb.Parsed.FaultTestIds)
                        $uTargetPassedSet = if ($targetPassedIdsByFile.ContainsKey("unit:$uRel")) { $targetPassedIdsByFile["unit:$uRel"] } else { [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal) }
                        $uFaultParity = if ($uProof.ValidBaseFailure) {
                            ($uBaseFaultIds.Count -gt 0) -and (@($uBaseFaultIds | Where-Object { -not $uTargetPassedSet.Contains([string]$_) }).Count -eq 0)
                        }
                        else {
                            ($uBaseFaultIds.Count -eq 0) -or (@($uBaseFaultIds | Where-Object { -not $uTargetPassedSet.Contains([string]$_) }).Count -eq 0)
                        }
                        $newTestsBaseResults.Add([PSCustomObject]@{
                            Kind                = 'unit'
                            File                = $uRel
                            ExitCode            = $rb.ExitCode
                            FailedOnBase        = $uProof.ValidBaseFailure
                            ErrorsOnlyOnBase    = $uProof.ErrorsOnlyOnBase
                            HasUnexpectedErrors = $uProof.HasUnexpectedErrors
                            HasSkippedOnBase    = $uProof.HasSkippedOnBase
                            ErrorPatternMatched = $uProof.ErrorPatternMatched
                            ParseError          = $rb.Parsed.ParseError
                            Failed              = $rb.Parsed.Failed
                            Errors              = $rb.Parsed.Errors
                            Skipped             = $rb.Parsed.Skipped
                            Total               = $rb.Parsed.Total
                            TargetTotal         = $uTargetTotal
                            CountParity         = $uCountParity
                            FaultParity         = $uFaultParity
                            BaseFaultTestIds    = @($uBaseFaultIds)
                            ElapsedSec          = $rb.ElapsedSec
                        })
                        $uStatusNote = if ($rb.Parsed.ParseError) {
                            'REJECTED (JUnit parse error on BaseRef)'
                        }
                        elseif ($uProof.HasSkippedOnBase) {
                            'REJECTED (skipped test(s) on BaseRef)'
                        }
                        elseif ($uProof.ErrorsOnlyOnBase -and -not ($AllowUnfixedError -and $uProof.ErrorPatternMatched)) {
                            'REJECTED (errors-only on BaseRef; bootstrap/missing-class crash not counted)'
                        }
                        elseif ($uProof.HasUnexpectedErrors) {
                            'REJECTED (unexpected errors on BaseRef; pass -AllowUnfixedError -ExpectedErrorPattern matching all errors if expected)'
                        }
                        elseif (-not $uCountParity) {
                            'REJECTED (test count parity mismatch on BaseRef)'
                        }
                        elseif ($uProof.ValidBaseFailure) {
                            'VALID BEFORE-PROOF'
                        }
                        else {
                            'NO VALID FAILURE'
                        }
                        Write-VcLog "  [base new-unit] ${uRel}: failed=$($rb.Parsed.Failed), errors=$($rb.Parsed.Errors), skipped=$($rb.Parsed.Skipped), total=$($rb.Parsed.Total)/$uTargetTotal (parity=$uCountParity) -> $uStatusNote ($($rb.ElapsedSec)s)" $(if ($uProof.ValidBaseFailure -and $uCountParity) { 'Green' } elseif ($rb.Parsed.ParseError -or $uProof.HasSkippedOnBase -or ($uProof.ErrorsOnlyOnBase -and -not ($AllowUnfixedError -and $uProof.ErrorPatternMatched)) -or $uProof.HasUnexpectedErrors -or (-not $uCountParity)) { 'Red' } else { 'Yellow' })
                    }
                    for ($iIdx = 0; $iIdx -lt $exportedIntegFiles.Count; $iIdx++) {
                        $iFile = $exportedIntegFiles[$iIdx]
                        $iRel = $changedIntegrationTests[$iIdx]
                        $lbl = "i$($iIdx + 1)-$([System.IO.Path]::GetFileNameWithoutExtension($iFile))"
                        $baseIntegPhpUnitCfg = Join-Path $runDir "phpunit-base-integ-$lbl.xml"
                        $null = New-QaPhpUnitShardConfig -OutputPath $baseIntegPhpUnitCfg -RepoRoot $repoRoot -SuiteName "base-integ-$lbl" -TestFiles @($iFile)
                        $null = Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
                        $rb = Invoke-VcPhpUnitSingle -Label "base-integ-$lbl" -PhpExe $toolchain.PhpBin -PhpUnitBin $phpunitBin -TargetArgs @('-c', $baseIntegPhpUnitCfg) -JunitPath (Join-Path $runDir "junit-base-integ-$lbl.xml") -BootstrapFile $reproBootstrap -OverrideAppDir $baseAppOverride -OverrideIntegrationTestsDir $activeIntegTestsOverrideDir -DenyIntegrationTestsRelPaths $activeIntegDenyRelPathsEnv -DbNameForRun $TestDbName -InstallPathForRun $vcInstallRel -ConfigPathForRun (Join-Path $repoRoot 'tests\integration\config-env.php') -ExtraPhpArgs $extraPhpArgs
                        $iProof = Test-VcBaseFailureProof -RunResult $rb -AllowError ([bool]$AllowUnfixedError) -ErrorPattern $ExpectedErrorPattern
                        $iTargetTotal = if ($targetTotalByFile.ContainsKey("integration:$iRel")) { [int]$targetTotalByFile["integration:$iRel"] } else { 0 }
                        $iCountParity = (-not $rb.Parsed.ParseError) -and ($rb.Parsed.Total -gt 0) -and ($rb.Parsed.Total -eq $iTargetTotal)
                        $iBaseFaultIds = @($rb.Parsed.FaultTestIds)
                        $iTargetPassedSet = if ($targetPassedIdsByFile.ContainsKey("integration:$iRel")) { $targetPassedIdsByFile["integration:$iRel"] } else { [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal) }
                        $iFaultParity = if ($iProof.ValidBaseFailure) {
                            ($iBaseFaultIds.Count -gt 0) -and (@($iBaseFaultIds | Where-Object { -not $iTargetPassedSet.Contains([string]$_) }).Count -eq 0)
                        }
                        else {
                            ($iBaseFaultIds.Count -eq 0) -or (@($iBaseFaultIds | Where-Object { -not $iTargetPassedSet.Contains([string]$_) }).Count -eq 0)
                        }
                        $newTestsBaseResults.Add([PSCustomObject]@{
                            Kind                = 'integration'
                            File                = $iRel
                            ExitCode            = $rb.ExitCode
                            FailedOnBase        = $iProof.ValidBaseFailure
                            ErrorsOnlyOnBase    = $iProof.ErrorsOnlyOnBase
                            HasUnexpectedErrors = $iProof.HasUnexpectedErrors
                            HasSkippedOnBase    = $iProof.HasSkippedOnBase
                            ErrorPatternMatched = $iProof.ErrorPatternMatched
                            ParseError          = $rb.Parsed.ParseError
                            Failed              = $rb.Parsed.Failed
                            Errors              = $rb.Parsed.Errors
                            Skipped             = $rb.Parsed.Skipped
                            Total               = $rb.Parsed.Total
                            TargetTotal         = $iTargetTotal
                            CountParity         = $iCountParity
                            FaultParity         = $iFaultParity
                            BaseFaultTestIds    = @($iBaseFaultIds)
                            ElapsedSec          = $rb.ElapsedSec
                        })
                        $iStatusNote = if ($rb.Parsed.ParseError) {
                            'REJECTED (JUnit parse error on BaseRef)'
                        }
                        elseif ($iProof.HasSkippedOnBase) {
                            'REJECTED (skipped test(s) on BaseRef)'
                        }
                        elseif ($iProof.ErrorsOnlyOnBase -and -not ($AllowUnfixedError -and $iProof.ErrorPatternMatched)) {
                            'REJECTED (errors-only on BaseRef; bootstrap/missing-class crash not counted)'
                        }
                        elseif ($iProof.HasUnexpectedErrors) {
                            'REJECTED (unexpected errors on BaseRef; pass -AllowUnfixedError -ExpectedErrorPattern matching all errors if expected)'
                        }
                        elseif (-not $iCountParity) {
                            'REJECTED (test count parity mismatch on BaseRef)'
                        }
                        elseif ($iProof.ValidBaseFailure) {
                            'VALID BEFORE-PROOF'
                        }
                        else {
                            'NO VALID FAILURE'
                        }
                        Write-VcLog "  [base new-integ] ${iRel}: failed=$($rb.Parsed.Failed), errors=$($rb.Parsed.Errors), skipped=$($rb.Parsed.Skipped), total=$($rb.Parsed.Total)/$iTargetTotal (parity=$iCountParity) -> $iStatusNote ($($rb.ElapsedSec)s)" $(if ($iProof.ValidBaseFailure -and $iCountParity) { 'Green' } elseif ($rb.Parsed.ParseError -or $iProof.HasSkippedOnBase -or ($iProof.ErrorsOnlyOnBase -and -not ($AllowUnfixedError -and $iProof.ErrorPatternMatched)) -or $iProof.HasUnexpectedErrors -or (-not $iCountParity)) { 'Red' } else { 'Yellow' })
                        if (-not $iProof.ValidBaseFailure -or -not $iCountParity -or -not $iFaultParity) {
                            & $snapshotVcBuildTestLogs "base-integ-$lbl"
                        }
                    }
                    $gateEval = Test-VcNewTestsBaseProofGate -BaseResults @($newTestsBaseResults) -AllowUnfixedError $AllowUnfixedError.IsPresent
                    if (-not $gateEval.Passed) {
                        $reproSectionPass = $false
                        foreach ($reason in @($gateEval.Reasons)) {
                            $baseProofGateReasons.Add($reason)
                            Write-VcLog "  [BEFORE-PROOF] FAIL ($baseShort): $reason" 'Red'
                        }
                    }
                }
            }
            finally {
                if (Test-Path -LiteralPath $targetTempSave) {
                    try { Remove-QaDirectorySafe -Path $targetTempSave } catch { }
                }
            }
        }
    }

    if ($ProveNewTestsFailOnBase -and $newTestsBaseResults.Count -eq 0 -and $baseProofGateReasons.Count -eq 0) {
        $zeroGateEval = Test-VcNewTestsBaseProofGate -BaseResults @() -AllowUnfixedError $AllowUnfixedError.IsPresent
        if (-not $zeroGateEval.Passed) {
            $reproSectionPass = $false
            foreach ($reason in @($zeroGateEval.Reasons)) {
                $baseProofGateReasons.Add($reason)
                Write-VcLog "  [BEFORE-PROOF] FAIL ($baseShort): $reason" 'Red'
            }
        }
    }

    $pipelineStopwatch.Stop()
    $totalWallSec = [Math]::Round($pipelineStopwatch.Elapsed.TotalSeconds, 3)

    $unitOkFinal = ($unitSummary.Status -in @('PASS', 'SKIPPED'))
    $affectedOkFinal = ($affectedIntegSummary.Status -in @('PASS', 'SKIPPED'))
    $hasAnyReproItem = ($newTestsTargetResults.Count -gt 0) -or ($null -ne $explicitReproResult) -or ($liveBugCompareResults.Count -gt 0) -or $ProveNewTestsFailOnBase.IsPresent -or (-not $reproSectionPass)
    $reproStatusStr = if (-not $hasAnyReproItem) { 'SKIPPED' } elseif ($reproSectionPass) { 'PASS' } else { 'FAIL' }
    $overallPass = $unitOkFinal -and $affectedOkFinal -and $reproSectionPass

    if (-not $overallPass) {
        & $saveVcFailureArtifacts
    }

    # =========================================================================
    # GENERATE MARKDOWN REPORT
    # =========================================================================
    $unitSummary.Failures = @(Protect-VcFailureEntries -Entries @($unitSummary.Failures) -Secrets $vcRedactSecrets)
    $affectedIntegSummary.Failures = @(Protect-VcFailureEntries -Entries @($affectedIntegSummary.Failures) -Secrets $vcRedactSecrets)
    foreach ($nr in $newTestsTargetResults) {
        $nr.Failures = @(Protect-VcFailureEntries -Entries @($nr.Failures) -Secrets $vcRedactSecrets)
    }
    if ($null -ne $explicitReproResult) {
        $explicitReproResult.BaseFailures = @(Protect-VcFailureEntries -Entries @($explicitReproResult.BaseFailures) -Secrets $vcRedactSecrets)
        $explicitReproResult.TargetFailures = @(Protect-VcFailureEntries -Entries @($explicitReproResult.TargetFailures) -Secrets $vcRedactSecrets)
    }
    foreach ($lr in $liveBugCompareResults) {
        if ($null -eq $lr) { continue }
        if ($lr.PSObject.Properties['BaseActual'] -and $null -ne $lr.BaseActual) {
            $lr.BaseActual = Protect-QaSecretText -Text ([string]$lr.BaseActual) -Secrets $vcRedactSecrets
        }
        if ($lr.PSObject.Properties['TargetActual'] -and $null -ne $lr.TargetActual) {
            $lr.TargetActual = Protect-QaSecretText -Text ([string]$lr.TargetActual) -Secrets $vcRedactSecrets
        }
    }

    $vcReportMd = Format-VcMarkdownReport `
        -OverallPass $overallPass `
        -BaseRef $BaseRef `
        -BaseShort $baseShort `
        -BaseSubject ([string]$baseSubject) `
        -TargetRef $TargetRef `
        -TargetShort $targetShort `
        -TargetSubject ([string]$targetSubject) `
        -PhpVersion $phpVersion `
        -MariaDbVersion $mariaDbVersion `
        -Workers $Workers `
        -TotalWallSec $totalWallSec `
        -SavedArtifactDir ([string]$vcSavedArtifactDir) `
        -AffectedIntegSummary $affectedIntegSummary `
        -UnitSummary $unitSummary `
        -ReproStatusStr $reproStatusStr `
        -AllChangedEntries @($allChangedEntries) `
        -Impact $impact `
        -BaseProofGateReasons @($baseProofGateReasons) `
        -NewTestsTargetResults @($newTestsTargetResults) `
        -NewTestsBaseResults @($newTestsBaseResults) `
        -ExplicitReproResult $explicitReproResult `
        -LiveBugCompareResults @($liveBugCompareResults) `
        -RedactSecrets @($vcRedactSecrets)

    $reportParent = Split-Path -Parent $resolvedReportPath
    if (-not [string]::IsNullOrWhiteSpace($reportParent)) {
        New-Item -ItemType Directory -Path $reportParent -Force | Out-Null
    }
    [System.IO.File]::WriteAllText($resolvedReportPath, $vcReportMd, [System.Text.UTF8Encoding]::new($false))
    Write-VcLog "Report written: $resolvedReportPath" 'Cyan'

    if (-not [string]::IsNullOrWhiteSpace($resolvedOutputJson)) {
        $jsonParent = Split-Path -Parent $resolvedOutputJson
        if (-not [string]::IsNullOrWhiteSpace($jsonParent)) {
            New-Item -ItemType Directory -Path $jsonParent -Force | Out-Null
        }
        $jsonObj = [ordered]@{
            overallPass          = $overallPass
            baseRef              = $BaseRef
            baseSha              = $baseSha
            targetRef            = $TargetRef
            targetSha            = $targetSha
            workers              = $Workers
            wallClockSeconds     = $totalWallSec
            reportPath           = $resolvedReportPath
            artifactDir          = $vcSavedArtifactDir
            affectedIntegration  = $affectedIntegSummary
            newAndReproTests     = [ordered]@{
                status           = $reproStatusStr
                newTestsTarget   = @($newTestsTargetResults)
                newTestsBase     = @($newTestsBaseResults)
                explicitRepro    = $explicitReproResult
                liveBugCompare   = @($liveBugCompareResults)
            }
            fullUnit             = $unitSummary
        }
        $safeJsonObj = Protect-QaObjectSecrets -InputObject $jsonObj -Secrets $vcRedactSecrets
        [System.IO.File]::WriteAllText($resolvedOutputJson, ($safeJsonObj | ConvertTo-Json -Depth 8), [System.Text.UTF8Encoding]::new($false))
        Write-VcLog "Summary JSON written: $resolvedOutputJson" 'Cyan'
    }

    Write-VcLog "=== CHANGE VERIFICATION $(if ($overallPass) { 'PASSED' } else { 'FAILED' }) (wall=${totalWallSec}s) ===" $(if ($overallPass) { 'Green' } else { 'Red' })
}
finally {
    if (-not $overallPass -and -not $vcArtifactsSaved) {
        & $saveVcFailureArtifacts
    }
    if ($null -ne $mariaDbHandle) {
        try {
            Stop-QaMariaDb -Handle $mariaDbHandle
            $stoppedMariaPid = if ($null -ne $mariaDbHandle.PSObject.Properties['Pid']) { $mariaDbHandle.Pid } else { $null }
            Write-VcLog "Stopped isolated QA MariaDB (PID=$stoppedMariaPid)." 'DarkGray'
        }
        catch {
            Write-VcLog "[WARN] Failed stopping isolated QA MariaDB: $($_.Exception.Message)" 'Yellow'
        }
    }
    if ($headSwapped -and -not [string]::IsNullOrWhiteSpace($liveBuildDir) -and -not [string]::IsNullOrWhiteSpace($headBackupDir) -and (Test-Path -LiteralPath $headBackupDir -PathType Container)) {
        try {
            if (Test-Path -LiteralPath $liveBuildDir) { Remove-QaDirectorySafe -Path $liveBuildDir }
            Move-QaDirectorySafe -SourceDir $headBackupDir -DestinationDir $liveBuildDir
        }
        catch {
            Write-VcLog "[WARN] Failed restoring HEAD build package '$liveBuildDir' from '$headBackupDir': $($_.Exception.Message)" 'Yellow'
        }
    }
    foreach ($tmpDir in @($buildTestDir, $targetPkgDir, $basePkgDir, $unitWorkDir)) {
        if (-not [string]::IsNullOrWhiteSpace($tmpDir) -and (Test-Path -LiteralPath $tmpDir)) {
            try { Remove-QaDirectorySafe -Path $tmpDir }
            catch { Write-VcLog "[WARN] Failed removing temp dir '$tmpDir': $($_.Exception.Message)" 'Yellow' }
        }
    }
    if ($null -ne $liveBuildLock) {
        Exit-QaLiveBuildLock -LockHandle $liveBuildLock
        $liveBuildLock = $null
    }
    try {
        $env:PATH = $origPath
    }
    catch {
        Write-VcLog "[WARN] Failed restoring PATH: $($_.Exception.Message)" 'Yellow'
    }
    foreach ($k in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($k, $savedEnv[$k], 'Process')
    }
}

if (-not $overallPass) {
    exit 1
}
exit 0
