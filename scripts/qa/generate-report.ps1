#Requires -Version 7.3
[CmdletBinding()]
param(
    [string[]]$JunitFiles = @(),
    [string]$OutputPath = '',
    [string]$Command = '',
    [string]$PhpVersion = '',
    [string]$MariaDbVersion = '',
    [string]$Branch = '',
    [string]$GitSha = '',
    [string]$LogDir = '',
    [string]$ArtifactDir = '',
    [string[]]$ProofJson = @(),
    [string]$InstallSmokeJson = '',
    [int]$SlowestCount = 10,
    [int]$LogTailLines = 40,
    [string]$OverallStatusOverride = '',
    [int]$Workers = 0,
    [double]$WallClockSeconds = -1
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'common.ps1')

$repoRoot = Get-QaRepoRoot
if ([string]::IsNullOrWhiteSpace($OutputPath)) {
    $dateStamp = Get-Date -Format 'yyyy-MM-dd'
    $OutputPath = Join-Path $repoRoot "docs\qa-report-$dateStamp.md"
}
if ([string]::IsNullOrWhiteSpace($LogDir)) {
    $LogDir = Join-Path $repoRoot 'build\test\data\logs'
}

function Escape-MdCell {
    param([string]$Text)
    if ($null -eq $Text) { return '' }
    return ($Text -replace '\|', '\|' -replace "`r?`n", ' ').Trim()
}

function Format-QaSec {
    param([double]$Seconds)
    return [string]::Format([System.Globalization.CultureInfo]::InvariantCulture, '{0:F3}', $Seconds)
}

function Append-MdCodeBlock {
    param(
        [System.Text.StringBuilder]$Builder,
        [string]$Language,
        [string]$Text
    )

    $normalized = if ($null -eq $Text) { '' } else { ($Text -replace "`r`n", "`n") -replace "`r", "`n" }
    $fence = if ($normalized -match '```') { '~~~~' } else { '```' }
    $null = $Builder.AppendLine("${fence}${Language}")
    foreach ($line in ($normalized -split "`n")) {
        $null = $Builder.AppendLine($line)
    }
    $null = $Builder.AppendLine($fence)
}

function Get-GitInfoSafe {
    param([string]$RepoRoot, [string[]]$GitArgs)
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $out = & git -C $RepoRoot @GitArgs 2>$null
        if ($LASTEXITCODE -eq 0) {
            return (@($out) -join '').Trim()
        }
    }
    catch {
        # Ignore git errors when unavailable.
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    return 'unknown'
}

if ([string]::IsNullOrWhiteSpace($Branch)) {
    $Branch = Get-GitInfoSafe -RepoRoot $repoRoot -GitArgs @('branch', '--show-current')
}
if ([string]::IsNullOrWhiteSpace($GitSha)) {
    $GitSha = Get-GitInfoSafe -RepoRoot $repoRoot -GitArgs @('rev-parse', '--short', 'HEAD')
}
if ([string]::IsNullOrWhiteSpace($PhpVersion)) {
    $PhpVersion = 'n/a'
}
if ([string]::IsNullOrWhiteSpace($MariaDbVersion)) {
    $MariaDbVersion = 'n/a'
}

$suites = [System.Collections.Generic.List[object]]::new()
$allCases = [System.Collections.Generic.List[object]]::new()
$parseErrors = [System.Collections.Generic.List[string]]::new()

function Add-TestCasesFromNode {
    param(
        [System.Xml.XmlNode]$SuiteNode,
        [string]$SuiteLabel,
        [System.Collections.Generic.List[object]]$CaseBucket
    )

    $tcNodes = @($SuiteNode.SelectNodes('.//testcase'))
    foreach ($tc in $tcNodes) {
        $tcName = if ($tc.Attributes['name']) { [string]$tc.Attributes['name'].Value } else { '(unnamed)' }
        $tcClass = if ($tc.Attributes['classname']) { [string]$tc.Attributes['classname'].Value } elseif ($tc.Attributes['class']) { [string]$tc.Attributes['class'].Value } else { '' }
        $tcFile = if ($tc.Attributes['file']) { [string]$tc.Attributes['file'].Value } else { '' }
        $tcLine = if ($tc.Attributes['line']) { [string]$tc.Attributes['line'].Value } else { '' }

        $tcTime = 0.0
        if ($tc.Attributes['time']) {
            [double]::TryParse(
                [string]$tc.Attributes['time'].Value,
                [System.Globalization.NumberStyles]::Float,
                [System.Globalization.CultureInfo]::InvariantCulture,
                [ref]$tcTime
            ) | Out-Null
        }

        $failureNode = $tc.SelectSingleNode('failure')
        $errorNode = $tc.SelectSingleNode('error')
        $skippedNode = $tc.SelectSingleNode('skipped')

        $status = 'PASS'
        $detailType = ''
        $detailMessage = ''
        $detailTrace = ''

        if ($null -ne $failureNode) {
            $status = 'FAIL'
            $detailType = if ($failureNode.Attributes['type']) { [string]$failureNode.Attributes['type'].Value } else { 'AssertionFailure' }
            $detailMessage = if ($failureNode.Attributes['message']) { [string]$failureNode.Attributes['message'].Value } else { '' }
            $detailTrace = [string]$failureNode.InnerText
        }
        elseif ($null -ne $errorNode) {
            $status = 'ERROR'
            $detailType = if ($errorNode.Attributes['type']) { [string]$errorNode.Attributes['type'].Value } else { 'Error' }
            $detailMessage = if ($errorNode.Attributes['message']) { [string]$errorNode.Attributes['message'].Value } else { '' }
            $detailTrace = [string]$errorNode.InnerText
        }
        elseif ($null -ne $skippedNode) {
            $status = 'SKIPPED'
            $detailMessage = if ($skippedNode.Attributes['message']) { [string]$skippedNode.Attributes['message'].Value } else { [string]$skippedNode.InnerText }
        }

        $fullName = if (-not [string]::IsNullOrWhiteSpace($tcClass)) { "${tcClass}::${tcName}" } else { $tcName }

        $CaseBucket.Add([PSCustomObject]@{
            Suite     = $SuiteLabel
            ClassName = $tcClass
            Name      = $tcName
            FullName  = $fullName
            File      = $tcFile
            Line      = $tcLine
            Time      = $tcTime
            Status    = $status
            Type      = $detailType
            Message   = $detailMessage.Trim()
            Trace     = $detailTrace.Trim()
        })
    }
}

foreach ($junitFile in @($JunitFiles)) {
    if ([string]::IsNullOrWhiteSpace($junitFile)) { continue }

    if (-not (Test-Path -LiteralPath $junitFile -PathType Leaf)) {
        $parseErrors.Add("JUnit XML file not found: $junitFile")
        continue
    }

    try {
        $rawXml = Get-Content -LiteralPath $junitFile -Raw -Encoding UTF8
        if ([string]::IsNullOrWhiteSpace($rawXml)) {
            $parseErrors.Add("JUnit XML file '$junitFile' is empty.")
            continue
        }

        $doc = [System.Xml.XmlDocument]::new()
        $doc.XmlResolver = $null
        $doc.LoadXml($rawXml)

        if ($null -eq $doc.DocumentElement) {
            $parseErrors.Add("JUnit XML file '$junitFile' has no root element.")
            continue
        }
        if ($doc.DocumentElement.LocalName -notin @('testsuites', 'testsuite')) {
            $parseErrors.Add("Unexpected JUnit XML root element '<$($doc.DocumentElement.LocalName)>' in '$junitFile' (expected 'testsuites' or 'testsuite').")
            continue
        }

        $fileLabel = [System.IO.Path]::GetFileNameWithoutExtension($junitFile)

        $topSuites = @()
        if ($doc.DocumentElement.LocalName -eq 'testsuites') {
            $topSuites = @($doc.DocumentElement.SelectNodes('./testsuite'))
        }
        elseif ($doc.DocumentElement.LocalName -eq 'testsuite') {
            $topSuites = @($doc.DocumentElement)
        }

        if ($topSuites.Count -eq 0) {
            $suites.Add([PSCustomObject]@{
                Name    = $fileLabel
                Passed  = 0
                Failed  = 0
                Errors  = 0
                Skipped = 0
                Total   = 0
                Time    = 0.0
                Status  = 'EMPTY'
            })
            continue
        }

        foreach ($tsNode in $topSuites) {
            $rawName = if ($tsNode.Attributes['name'] -and -not [string]::IsNullOrWhiteSpace($tsNode.Attributes['name'].Value)) {
                [string]$tsNode.Attributes['name'].Value
            }
            else {
                $fileLabel
            }
            if ($rawName -match '(?i)\.xml$') {
                $namedChildSuites = @($tsNode.SelectNodes('./testsuite[not(@file)]'))
                if ($namedChildSuites.Count -eq 1 -and $namedChildSuites[0].Attributes['name'] -and -not [string]::IsNullOrWhiteSpace($namedChildSuites[0].Attributes['name'].Value)) {
                    $rawName = [string]$namedChildSuites[0].Attributes['name'].Value
                }
                else {
                    $rawName = $fileLabel
                }
            }
            $suiteName = if ($topSuites.Count -eq 1 -and $fileLabel -notmatch [regex]::Escape($rawName)) {
                "$fileLabel ($rawName)"
            }
            else {
                $rawName
            }

            $bucket = [System.Collections.Generic.List[object]]::new()
            Add-TestCasesFromNode -SuiteNode $tsNode -SuiteLabel $suiteName -CaseBucket $bucket

            foreach ($item in $bucket) {
                $allCases.Add($item)
            }

            $passed = @($bucket | Where-Object { $_.Status -eq 'PASS' }).Count
            $failed = @($bucket | Where-Object { $_.Status -eq 'FAIL' }).Count
            $errors = @($bucket | Where-Object { $_.Status -eq 'ERROR' }).Count
            $skipped = @($bucket | Where-Object { $_.Status -eq 'SKIPPED' }).Count
            $total = $bucket.Count

            $suiteTime = 0.0
            if ($tsNode.Attributes['time']) {
                [double]::TryParse(
                    [string]$tsNode.Attributes['time'].Value,
                    [System.Globalization.NumberStyles]::Float,
                    [System.Globalization.CultureInfo]::InvariantCulture,
                    [ref]$suiteTime
                ) | Out-Null
            }
            if ($suiteTime -le 0.0 -and $total -gt 0) {
                $suiteTime = ($bucket | Measure-Object -Property Time -Sum).Sum
            }

            $suiteStatus = if ($failed -gt 0 -or $errors -gt 0 -or $skipped -gt 0 -or ($total -gt 0 -and $passed -eq 0)) { 'FAIL' } elseif ($total -eq 0) { 'EMPTY' } else { 'PASS' }

            $suites.Add([PSCustomObject]@{
                Name    = $suiteName
                Passed  = $passed
                Failed  = $failed
                Errors  = $errors
                Skipped = $skipped
                Total   = $total
                Time    = [double]$suiteTime
                Status  = $suiteStatus
            })
        }
    }
    catch {
        $parseErrors.Add("Failed to parse JUnit XML '$junitFile': $($_.Exception.Message)")
    }
}

$totalPassed = @($allCases | Where-Object { $_.Status -eq 'PASS' }).Count
$totalFailed = @($allCases | Where-Object { $_.Status -eq 'FAIL' }).Count
$totalErrors = @($allCases | Where-Object { $_.Status -eq 'ERROR' }).Count
$totalSkipped = @($allCases | Where-Object { $_.Status -eq 'SKIPPED' }).Count
$totalCases = $allCases.Count
$totalTime = if ($suites.Count -gt 0) { [double](($suites | Measure-Object -Property Time -Sum).Sum) } else { 0.0 }

$overallStatus = if (-not [string]::IsNullOrWhiteSpace($OverallStatusOverride)) {
    $OverallStatusOverride
}
elseif ($parseErrors.Count -gt 0 -or $totalFailed -gt 0 -or $totalErrors -gt 0 -or $totalSkipped -gt 0 -or ($totalCases -gt 0 -and $totalPassed -eq 0)) {
    'FAIL'
}
elseif ($totalCases -eq 0) {
    'EMPTY'
}
else {
    'PASS'
}

$sb = [System.Text.StringBuilder]::new()
$null = $sb.AppendLine('# EspoCRM QA Regression Report')
$null = $sb.AppendLine('')
$null = $sb.AppendLine('## Run Metadata')
$null = $sb.AppendLine('')
$null = $sb.AppendLine('| Field | Value |')
$null = $sb.AppendLine('| --- | --- |')
$null = $sb.AppendLine("| Date / Time | $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss zzz') |")
$null = $sb.AppendLine("| Overall Status | **$overallStatus** |")
$null = $sb.AppendLine("| Branch | ``$(Escape-MdCell $Branch)`` |")
$null = $sb.AppendLine("| Git Commit | ``$(Escape-MdCell $GitSha)`` |")
$null = $sb.AppendLine("| PHP Version | $(Escape-MdCell $PhpVersion) |")
$null = $sb.AppendLine("| MariaDB Version | $(Escape-MdCell $MariaDbVersion) |")
if ($Workers -gt 0) {
    $null = $sb.AppendLine("| Workers | $Workers |")
}
if ($WallClockSeconds -ge 0) {
    $null = $sb.AppendLine("| Wall-Clock Duration | $(Format-QaSec $WallClockSeconds)s |")
}
if (-not [string]::IsNullOrWhiteSpace($Command)) {
    $null = $sb.AppendLine("| Command | ``$(Escape-MdCell $Command)`` |")
}
if (-not [string]::IsNullOrWhiteSpace($ArtifactDir)) {
    $null = $sb.AppendLine("| Failure Artifacts | ``$(Escape-MdCell $ArtifactDir)`` |")
}
$null = $sb.AppendLine('')

# Optional Install & HTTP Smoke section
if (-not [string]::IsNullOrWhiteSpace($InstallSmokeJson) -and (Test-Path -LiteralPath $InstallSmokeJson -PathType Leaf)) {
    try {
        $smoke = Get-Content -LiteralPath $InstallSmokeJson -Raw -Encoding UTF8 | ConvertFrom-Json
        $null = $sb.AppendLine('## Install & HTTP Smoke Verification')
        $null = $sb.AppendLine('')
        $null = $sb.AppendLine('| Check | Result |')
        $null = $sb.AppendLine('| --- | --- |')
        $null = $sb.AppendLine("| Fresh Install (``install-app.php``) | $(if ($smoke.installed) { 'PASS' } else { 'FAIL' }) (version=$($smoke.version), adminUserId=$($smoke.adminUserId), elapsed=$($smoke.elapsedMs)ms) |")
        if ($smoke.PSObject.Properties['httpProbes']) {
            foreach ($p in @($smoke.httpProbes)) {
                $probeLabel = if ($p.PSObject.Properties['name'] -and -not [string]::IsNullOrWhiteSpace([string]$p.name)) {
                    "HTTP Probe ``$(Escape-MdCell $p.url)`` ($(Escape-MdCell ([string]$p.name)))"
                }
                else {
                    "HTTP Probe ``$(Escape-MdCell $p.url)``"
                }
                $bodyErrNote = if ($p.PSObject.Properties['bodyError'] -and -not [string]::IsNullOrWhiteSpace([string]$p.bodyError)) {
                    "; $(Escape-MdCell ([string]$p.bodyError))"
                }
                else {
                    ''
                }
                $null = $sb.AppendLine("| $probeLabel | $(if ($p.ok) { 'PASS' } else { 'FAIL' }) (HTTP $($p.statusCode), expected $($p.expected)$bodyErrNote) |")
            }
        }
        $null = $sb.AppendLine('')
    }
    catch {
        $null = $sb.AppendLine("> Warning: Could not parse install smoke JSON ``$InstallSmokeJson``: $($_.Exception.Message)")
        $null = $sb.AppendLine('')
    }
}

# Suite Summary Table
$null = $sb.AppendLine('## Suite Summary')
$null = $sb.AppendLine('')
$null = $sb.AppendLine('| Suite | Passed | Failed | Errors | Skipped | Total | Time (s) | Status |')
$null = $sb.AppendLine('| --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |')
foreach ($s in $suites) {
    $null = $sb.AppendLine(
        ("| {0} | {1} | {2} | {3} | {4} | {5} | {6} | {7} |" -f
            (Escape-MdCell $s.Name), $s.Passed, $s.Failed, $s.Errors, $s.Skipped, $s.Total, (Format-QaSec $s.Time), $s.Status)
    )
}
$null = $sb.AppendLine(
    ("| **Total** | **{0}** | **{1}** | **{2}** | **{3}** | **{4}** | **{5}** | **{6}** |" -f
        $totalPassed, $totalFailed, $totalErrors, $totalSkipped, $totalCases, (Format-QaSec $totalTime), $overallStatus)
)
$null = $sb.AppendLine('')

if ($parseErrors.Count -gt 0) {
    $null = $sb.AppendLine('### Report Input Errors')
    $null = $sb.AppendLine('')
    foreach ($pe in $parseErrors) {
        $null = $sb.AppendLine("- $pe")
    }
    $null = $sb.AppendLine('')
}

# Slowest Top-N Cases
$null = $sb.AppendLine("## Slowest $SlowestCount Test Cases")
$null = $sb.AppendLine('')
if ($totalCases -gt 0) {
    $null = $sb.AppendLine('| # | Test Case | Suite | Status | Time (s) |')
    $null = $sb.AppendLine('| ---: | --- | --- | --- | ---: |')
    $slowest = @($allCases | Sort-Object -Property Time -Descending | Select-Object -First $SlowestCount)
    $rank = 1
    foreach ($tc in $slowest) {
        $null = $sb.AppendLine(
            ("| {0} | ``{1}`` | {2} | {3} | {4} |" -f
                $rank, (Escape-MdCell $tc.FullName), (Escape-MdCell $tc.Suite), $tc.Status, (Format-QaSec $tc.Time))
        )
        $rank++
    }
}
else {
    $null = $sb.AppendLine('_No test cases recorded._')
}
$null = $sb.AppendLine('')

# Detailed Test-Case Table
$null = $sb.AppendLine('## Detailed Test Cases')
$null = $sb.AppendLine('')
if ($totalCases -gt 0) {
    $null = $sb.AppendLine('| Suite | Test Case | Status | Time (s) |')
    $null = $sb.AppendLine('| --- | --- | --- | ---: |')
    foreach ($tc in $allCases) {
        $null = $sb.AppendLine(
            ("| {0} | ``{1}`` | {2} | {3} |" -f
                (Escape-MdCell $tc.Suite), (Escape-MdCell $tc.FullName), $tc.Status, (Format-QaSec $tc.Time))
        )
    }
}
else {
    $null = $sb.AppendLine('_No test cases recorded._')
}
$null = $sb.AppendLine('')

# Failure Details + EspoCRM Log Tail
$failedCases = @($allCases | Where-Object { $_.Status -in @('FAIL', 'ERROR') })
$null = $sb.AppendLine('## Failure Details')
$null = $sb.AppendLine('')
if ($failedCases.Count -eq 0) {
    $null = $sb.AppendLine('_No failures or errors._')
    $null = $sb.AppendLine('')
}
else {
    foreach ($fc in $failedCases) {
        $loc = if (-not [string]::IsNullOrWhiteSpace($fc.File)) {
            if (-not [string]::IsNullOrWhiteSpace($fc.Line)) { "$($fc.File):$($fc.Line)" } else { $fc.File }
        }
        else {
            'unknown'
        }
        $null = $sb.AppendLine("### [$($fc.Status)] ``$($fc.FullName)``")
        $null = $sb.AppendLine('')
        $null = $sb.AppendLine("- **Suite**: $($fc.Suite)")
        $null = $sb.AppendLine("- **Location**: ``$loc``")
        $null = $sb.AppendLine("- **Duration**: $([string]::Format([System.Globalization.CultureInfo]::InvariantCulture, '{0:F3}s', $fc.Time))")
        if (-not [string]::IsNullOrWhiteSpace($fc.Type)) {
            $null = $sb.AppendLine("- **Type**: ``$($fc.Type)``")
        }
        if (-not [string]::IsNullOrWhiteSpace($fc.Message)) {
            $singleLineMsg = ($fc.Message -replace "`r?`n", ' ').Trim()
            $null = $sb.AppendLine("- **Message**: $singleLineMsg")
        }
        if (-not [string]::IsNullOrWhiteSpace($fc.Trace)) {
            $null = $sb.AppendLine('')
            Append-MdCodeBlock -Builder $sb -Language 'text' -Text $fc.Trace
        }
        $null = $sb.AppendLine('')
    }

    if (-not [string]::IsNullOrWhiteSpace($ArtifactDir)) {
        $null = $sb.AppendLine("- **Full Failure Artifacts Directory**: ``$ArtifactDir``")
        $null = $sb.AppendLine('')
    }

    $logEntries = [System.Collections.Generic.List[object]]::new()
    if (-not [string]::IsNullOrWhiteSpace($ArtifactDir) -and (Test-Path -LiteralPath $ArtifactDir -PathType Container)) {
        $artRootNorm = [System.IO.Path]::GetFullPath($ArtifactDir).TrimEnd('\', '/')
        $allArtLogs = @(Get-ChildItem -LiteralPath $ArtifactDir -Recurse -Filter '*.log' -File -ErrorAction SilentlyContinue |
            Where-Object {
                $_.Name -notin @('console.log', 'mariadb-error.log', 'php-server-stdout.log', 'php-server-stderr.log') -and
                $_.Name -notmatch '^worker-.*-(stdout|stderr)\.log$'
            })
        $snapshotArtLogs = @($allArtLogs | Where-Object {
            $_.DirectoryName -match '(^|[\\/])failed-logs-'
        })
        $candidateArtLogs = if ($snapshotArtLogs.Count -gt 0) { $snapshotArtLogs } else { $allArtLogs }
        $artLogs = @(
            $candidateArtLogs |
            Sort-Object LastWriteTimeUtc -Descending |
            Select-Object -First 3
        )
        foreach ($lf in $artLogs) {
            $fullNorm = [System.IO.Path]::GetFullPath($lf.FullName)
            $label = if ($fullNorm.StartsWith($artRootNorm + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
                $fullNorm.Substring($artRootNorm.Length + 1).Replace('\', '/')
            }
            else {
                $lf.Name
            }
            $logEntries.Add([PSCustomObject]@{ File = $lf; Label = $label })
        }
    }
    if ($logEntries.Count -eq 0 -and (Test-Path -LiteralPath $LogDir -PathType Container)) {
        $dirLogs = @(Get-ChildItem -LiteralPath $LogDir -Filter '*.log' -File -ErrorAction SilentlyContinue | Sort-Object LastWriteTimeUtc -Descending | Select-Object -First 3)
        foreach ($lf in $dirLogs) {
            $logEntries.Add([PSCustomObject]@{ File = $lf; Label = $lf.Name })
        }
    }
    if ($logEntries.Count -gt 0) {
        $null = $sb.AppendLine("### EspoCRM Log Excerpt (tail $LogTailLines lines)")
        $null = $sb.AppendLine('')
        foreach ($entry in $logEntries) {
            $tail = @(Get-Content -LiteralPath $entry.File.FullName -Tail $LogTailLines -ErrorAction SilentlyContinue)
            $null = $sb.AppendLine("#### ``$($entry.Label)``")
            $null = $sb.AppendLine('')
            $logBody = if ($tail.Count -gt 0) { ($tail -join "`n") } else { '(empty log file)' }
            Append-MdCodeBlock -Builder $sb -Language 'log' -Text $logBody
            $null = $sb.AppendLine('')
        }
    }
}

# Optional Commit-Gate Proof Section (unfixed FAIL vs fixed 3x PASS)
$validProofFiles = @($ProofJson | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
if ($validProofFiles.Count -gt 0) {
    $null = $sb.AppendLine('## Commit-Gate Proof (Unfixed Fail vs Fixed Consecutive Passes)')
    $null = $sb.AppendLine('')

    foreach ($pf in $validProofFiles) {
        if (-not (Test-Path -LiteralPath $pf -PathType Leaf)) {
            $null = $sb.AppendLine("> Proof JSON not found: ``$pf``")
            $null = $sb.AppendLine('')
            continue
        }

        try {
            $proof = Get-Content -LiteralPath $pf -Raw -Encoding UTF8 | ConvertFrom-Json
            $verdict = if ($proof.verified) { 'VERIFIED' } else { 'FAILED' }
            $null = $sb.AppendLine("### Fix Commit ``$($proof.fixShortSha)`` — $($proof.fixSubject) (**$verdict**)")
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine("- **Test Path**: ``$($proof.testPath)``" + $(if (-not [string]::IsNullOrWhiteSpace($proof.filter)) { " (filter: ``$($proof.filter)``)" } else { '' }))
            $null = $sb.AppendLine("- **Parent Commit Tested (Unfixed)**: ``$($proof.parentCommit)``")
            $null = $sb.AppendLine("- **Touched ``application/`` Files**: $(@($proof.touchedApplicationFiles).Count)")
            $null = $sb.AppendLine('')

            $null = $sb.AppendLine('#### Unfixed Version Result (Expected: FAIL)')
            $null = $sb.AppendLine('')
            $u = $proof.unfixed
            $null = $sb.AppendLine('| Exit Code | Total | Passed | Failed | Errors | Duration (s) | Expectation Met |')
            $null = $sb.AppendLine('| ---: | ---: | ---: | ---: | ---: | ---: | --- |')
            $null = $sb.AppendLine(
                ("| {0} | {1} | {2} | {3} | {4} | {5} | {6} |" -f
                    $u.exitCode, $u.total, $u.passed, $u.failed, $u.errors, (Format-QaSec ([double]$u.durationSec)), $(if ($u.actualFailed) { 'YES (Failed as expected)' } else { 'NO' }))
            )
            if (-not [string]::IsNullOrWhiteSpace($u.outputExcerpt)) {
                $null = $sb.AppendLine('')
                Append-MdCodeBlock -Builder $sb -Language 'text' -Text $u.outputExcerpt.Trim()
            }
            $null = $sb.AppendLine('')

            $null = $sb.AppendLine("#### Fixed Version (HEAD) Consecutive Runs (x$($proof.repeatFixed))")
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine('| Run | Exit Code | Total | Passed | Failed | Errors | Skipped | Duration (s) |')
            $null = $sb.AppendLine('| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |')
            foreach ($r in @($proof.fixed.runs)) {
                $null = $sb.AppendLine(
                    ("| {0} | {1} | {2} | {3} | {4} | {5} | {6} | {7} |" -f
                        $r.run, $r.exitCode, $r.total, $r.passed, $r.failed, $r.errors, $r.skipped, (Format-QaSec ([double]$r.durationSec)))
                )
            }
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine("- **All Passed**: $(if ($proof.fixed.allPassed) { 'YES' } else { 'NO' })")
            $null = $sb.AppendLine("- **Deterministic Across Runs**: $(if ($proof.fixed.deterministic) { 'YES' } else { 'NO' })")
            if (-not [string]::IsNullOrWhiteSpace($proof.fixed.outputExcerpt)) {
                $null = $sb.AppendLine('')
                Append-MdCodeBlock -Builder $sb -Language 'text' -Text $proof.fixed.outputExcerpt.Trim()
            }
            $null = $sb.AppendLine('')
        }
        catch {
            $null = $sb.AppendLine("> Failed to render proof JSON ``$pf``: $($_.Exception.Message)")
            $null = $sb.AppendLine('')
        }
    }
}

$outParent = Split-Path -Parent $OutputPath
if (-not [string]::IsNullOrWhiteSpace($outParent)) {
    New-Item -ItemType Directory -Path $outParent -Force | Out-Null
}
[System.IO.File]::WriteAllText($OutputPath, $sb.ToString(), [System.Text.UTF8Encoding]::new($false))

Write-Host "QA report generated: $OutputPath (status=$overallStatus, total=$totalCases, passed=$totalPassed, failed=$totalFailed, errors=$totalErrors, skipped=$totalSkipped)"
