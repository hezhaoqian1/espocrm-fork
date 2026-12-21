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
    [ValidateRange(0, 10000)][int]$SlowestCount = 10,
    [ValidateRange(0, 10000)][int]$LogTailLines = 40,
    [string]$OverallStatusOverride = '',
    [int]$Workers = 0,
    [double]$WallClockSeconds = -1,
    [string[]]$RedactSecrets = @()
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if (-not [double]::IsFinite($WallClockSeconds)) {
    throw "Parameter -WallClockSeconds must be a finite number (got '$WallClockSeconds')."
}

. (Join-Path $PSScriptRoot 'common.ps1')

$repoRoot = Get-QaRepoRoot
if ([string]::IsNullOrWhiteSpace($OutputPath)) {
    $dateStamp = Get-Date -Format 'yyyy-MM-dd'
    $OutputPath = Join-Path $repoRoot "docs\qa-report-$dateStamp.md"
    if (Test-Path -LiteralPath $OutputPath -PathType Container) {
        throw "Parameter -OutputPath '$OutputPath' refers to an existing directory."
    }
}
else {
    $OutputPath = Resolve-QaOutputFilePath -Path $OutputPath -ParameterName 'OutputPath'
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
        [System.Collections.Generic.List[object]]$CaseBucket,
        [System.Xml.XmlNode[]]$ExplicitCaseNodes = $null,
        [System.Collections.Generic.List[string]]$ErrorBucket = $null,
        [string]$SourceLabel = ''
    )

    $tcNodes = if ($null -ne $ExplicitCaseNodes) {
        @($ExplicitCaseNodes)
    }
    else {
        @($SuiteNode.SelectNodes(".//*[local-name()='testcase']"))
    }
    foreach ($tc in $tcNodes) {
        $tcName = if ($tc.Attributes['name']) { [string]$tc.Attributes['name'].Value } else { '(unnamed)' }
        $tcClass = if ($tc.Attributes['classname'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['classname'].Value)) { [string]$tc.Attributes['classname'].Value } elseif ($tc.Attributes['class'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['class'].Value)) { [string]$tc.Attributes['class'].Value } else { '' }
        $tcFile = if ($tc.Attributes['file']) { [string]$tc.Attributes['file'].Value } else { '' }
        $tcLine = if ($tc.Attributes['line']) { [string]$tc.Attributes['line'].Value } else { '' }

        $tcTime = 0.0
        if ($tc.Attributes['time']) {
            $rawTcTime = ([string]$tc.Attributes['time'].Value).Trim()
            if ($rawTcTime -ne '') {
                $parsedTcTime = 0.0
                if (
                    [double]::TryParse(
                        $rawTcTime,
                        [System.Globalization.NumberStyles]::Float,
                        [System.Globalization.CultureInfo]::InvariantCulture,
                        [ref]$parsedTcTime
                    ) -and [double]::IsFinite($parsedTcTime) -and $parsedTcTime -ge 0.0
                ) {
                    $tcTime = $parsedTcTime
                }
                elseif ($null -ne $ErrorBucket) {
                    $ErrorBucket.Add("JUnit XML '$SourceLabel' testcase '$tcName' has invalid non-finite or negative time='$rawTcTime' attribute.")
                }
            }
        }

        $failureNodes = @($tc.SelectNodes("*[local-name()='failure']"))
        $errorNodes = @($tc.SelectNodes("*[local-name()='error']"))
        $warningNodes = @($tc.SelectNodes("*[local-name()='warning']"))
        $skippedNode = $tc.SelectSingleNode("*[local-name()='skipped']")

        $hasFailure = ($failureNodes.Count -gt 0)
        $hasError = ($errorNodes.Count -gt 0 -or $warningNodes.Count -gt 0)
        $status = 'PASS'
        $typeParts = [System.Collections.Generic.List[string]]::new()
        $msgParts = [System.Collections.Generic.List[string]]::new()
        $traceParts = [System.Collections.Generic.List[string]]::new()
        $multiDiag = ($failureNodes.Count + $errorNodes.Count + $warningNodes.Count) -gt 1

        if ($hasFailure) {
            foreach ($fn in $failureNodes) {
                $tVal = if ($fn.Attributes['type']) { [string]$fn.Attributes['type'].Value } else { 'AssertionFailure' }
                $mVal = if ($fn.Attributes['message']) { [string]$fn.Attributes['message'].Value } else { '' }
                $trVal = ([string]$fn.InnerText).Trim()
                $typeParts.Add($(if ($multiDiag) { "[failure] $tVal" } else { $tVal }))
                if (-not [string]::IsNullOrWhiteSpace($mVal)) {
                    $msgParts.Add($(if ($multiDiag) { "[failure] $($mVal.Trim())" } else { $mVal.Trim() }))
                }
                if (-not [string]::IsNullOrWhiteSpace($trVal)) {
                    $traceParts.Add($(if ($multiDiag) { "[failure]`n$trVal" } else { $trVal }))
                }
            }
        }
        if ($errorNodes.Count -gt 0) {
            foreach ($en in $errorNodes) {
                $tVal = if ($en.Attributes['type']) { [string]$en.Attributes['type'].Value } else { 'Error' }
                $mVal = if ($en.Attributes['message']) { [string]$en.Attributes['message'].Value } else { '' }
                $trVal = ([string]$en.InnerText).Trim()
                $typeParts.Add($(if ($multiDiag) { "[error] $tVal" } else { $tVal }))
                if (-not [string]::IsNullOrWhiteSpace($mVal)) {
                    $msgParts.Add($(if ($multiDiag) { "[error] $($mVal.Trim())" } else { $mVal.Trim() }))
                }
                if (-not [string]::IsNullOrWhiteSpace($trVal)) {
                    $traceParts.Add($(if ($multiDiag) { "[error]`n$trVal" } else { $trVal }))
                }
            }
        }
        if ($warningNodes.Count -gt 0) {
            foreach ($wn in $warningNodes) {
                $tVal = if ($wn.Attributes['type']) { [string]$wn.Attributes['type'].Value } else { 'Warning' }
                $mVal = if ($wn.Attributes['message']) { [string]$wn.Attributes['message'].Value } else { '' }
                $trVal = ([string]$wn.InnerText).Trim()
                $typeParts.Add($(if ($multiDiag) { "[warning] $tVal" } else { $tVal }))
                if (-not [string]::IsNullOrWhiteSpace($mVal)) {
                    $msgParts.Add($(if ($multiDiag) { "[warning] $($mVal.Trim())" } else { $mVal.Trim() }))
                }
                if (-not [string]::IsNullOrWhiteSpace($trVal)) {
                    $traceParts.Add($(if ($multiDiag) { "[warning]`n$trVal" } else { $trVal }))
                }
            }
        }

        if ($hasFailure -and $hasError) {
            $status = 'FAIL+ERROR'
        }
        elseif ($hasFailure) {
            $status = 'FAIL'
        }
        elseif ($hasError) {
            $status = 'ERROR'
        }
        elseif ($null -ne $skippedNode) {
            $status = 'SKIPPED'
            $skipMsg = if ($skippedNode.Attributes['message']) { [string]$skippedNode.Attributes['message'].Value } else { [string]$skippedNode.InnerText }
            if (-not [string]::IsNullOrWhiteSpace($skipMsg)) {
                $msgParts.Add($skipMsg.Trim())
            }
        }

        $detailType = ($typeParts -join '; ')
        $detailMessage = ($msgParts -join ' | ')
        $detailTrace = ($traceParts -join "`n---`n")

        $fullName = if (-not [string]::IsNullOrWhiteSpace($tcClass)) { "${tcClass}::${tcName}" } else { $tcName }

        $CaseBucket.Add([PSCustomObject]@{
            Suite      = $SuiteLabel
            ClassName  = $tcClass
            Name       = $tcName
            FullName   = $fullName
            File       = $tcFile
            Line       = $tcLine
            Time       = $tcTime
            Status     = $status
            HasFailure = $hasFailure
            HasError   = $hasError
            Type       = $detailType
            Message    = $detailMessage.Trim()
            Trace      = $detailTrace.Trim()
        })
    }
}

foreach ($junitFile in @($JunitFiles)) {
    if ([string]::IsNullOrWhiteSpace($junitFile)) {
        $parseErrors.Add('JUnit XML file path entry is empty or whitespace-only.')
        continue
    }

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
        $rootLocalName = [string]$doc.DocumentElement.LocalName
        $isRootTestsuites = [string]::Equals($rootLocalName, 'testsuites', [System.StringComparison]::Ordinal)
        $isRootTestsuite = [string]::Equals($rootLocalName, 'testsuite', [System.StringComparison]::Ordinal)
        if (-not ($isRootTestsuites -or $isRootTestsuite)) {
            $parseErrors.Add("Unexpected JUnit XML root element '<$rootLocalName>' in '$junitFile' (expected exact lowercase 'testsuites' or 'testsuite').")
            continue
        }
        $mixedCaseJunitTag = $null
        $badJunitAttrMsg = $null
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
                $mixedCaseJunitTag = $elLn
                break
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
                            $badJunitAttrMsg = "non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'"
                            break
                        }
                    }
                }
                if ($null -ne $badJunitAttrMsg) { break }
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
                            $badJunitAttrMsg = "non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'"
                            break
                        }
                    }
                }
                if ($null -ne $badJunitAttrMsg) { break }
            }
        }
        if ($null -ne $mixedCaseJunitTag) {
            $parseErrors.Add("JUnit XML '$junitFile' contains non-lowercase JUnit element '<$mixedCaseJunitTag>'.")
            continue
        }
        if ($null -ne $badJunitAttrMsg) {
            $parseErrors.Add("JUnit XML '$junitFile' contains $badJunitAttrMsg.")
            continue
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuites'][parent::*]")).Count -gt 0) {
            $parseErrors.Add("JUnit XML '$junitFile' contains nested non-root <testsuites> element(s).")
            continue
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuite'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            $parseErrors.Add("JUnit XML '$junitFile' contains <testsuite> element(s) nested inside <testcase>.")
            continue
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            $parseErrors.Add("JUnit XML '$junitFile' contains nested <testcase> element(s) inside another <testcase>.")
            continue
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][*[local-name()='skipped'] and (*[local-name()='failure'] or *[local-name()='error'] or *[local-name()='warning'])]")).Count -gt 0) {
            $parseErrors.Add("JUnit XML '$junitFile' contains <testcase> element(s) with conflicting <skipped> and <failure>/<error>/<warning> children.")
            continue
        }

        $suiteNodesToValidate = [System.Collections.Generic.List[System.Xml.XmlNode]]::new()
        if ($isRootTestsuites) {
            $suiteNodesToValidate.Add($doc.DocumentElement)
        }
        foreach ($tsCheck in @($doc.SelectNodes("//*[local-name()='testsuite']"))) {
            if ($null -ne $tsCheck) {
                $suiteNodesToValidate.Add($tsCheck)
            }
        }
        foreach ($tsCheck in $suiteNodesToValidate) {
            $tsLabel = if ($tsCheck.Attributes -and $tsCheck.Attributes['name']) { [string]$tsCheck.Attributes['name'].Value } else { $tsCheck.LocalName }
            $directFaults = @($tsCheck.SelectNodes("./*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped']"))
            if ($directFaults.Count -gt 0) {
                $parseErrors.Add("JUnit XML '$junitFile' suite '$tsLabel' contains $($directFaults.Count) suite-level <error>/<failure>/<warning>/<skipped> element(s).")
            }
            if ($tsCheck.Attributes -and $tsCheck.Attributes['time']) {
                $rawTsTime = ([string]$tsCheck.Attributes['time'].Value).Trim()
                if ($rawTsTime -ne '') {
                    $parsedTsTime = 0.0
                    if (-not ([double]::TryParse($rawTsTime, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTsTime) -and [double]::IsFinite($parsedTsTime) -and $parsedTsTime -ge 0.0)) {
                        $parseErrors.Add("JUnit XML '$junitFile' suite '$tsLabel' has invalid non-finite or negative time='$rawTsTime' attribute.")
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
                        $parseErrors.Add("JUnit XML '$junitFile' suite '$tsLabel' has invalid $attrName='$rawAttrVal' attribute.")
                        continue
                    }
                    $mismatch = switch ($attrName) {
                        'tests' { $parsedAttrVal -ne $actCases }
                        'failures' { ($parsedAttrVal -gt $actFailElems) -or ($parsedAttrVal -lt $actFailCases) }
                        'errors' { ($parsedAttrVal -gt ($actErrElems + $actWarnElems)) -or ($parsedAttrVal -lt $actErrCases) }
                        'warnings' { ($parsedAttrVal -gt $actWarnElems) -or ($parsedAttrVal -lt $actWarnCases) }
                        'skipped' { $parsedAttrVal -ne $actSkipCases }
                    }
                    if ($mismatch) {
                        $parseErrors.Add("JUnit XML '$junitFile' suite '$tsLabel' attribute $attrName=$parsedAttrVal does not match descendant testcase counts (cases=$actCases, fail=$actFailCases/$actFailElems, err=$actErrCases/$actErrElems, warn=$actWarnCases/$actWarnElems, skip=$actSkipCases).")
                    }
                }
            }
        }

        $orphanFaults = @($doc.SelectNodes("//*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped'][not(parent::*[local-name()='testcase']) and not(parent::*[local-name()='testsuite']) and not(parent::*[local-name()='testsuites'])]"))
        if ($orphanFaults.Count -gt 0) {
            $parseErrors.Add("JUnit XML '$junitFile' contains $($orphanFaults.Count) wrapper-level <error>/<failure>/<warning>/<skipped> element(s) outside <testcase>/<testsuite>.")
        }

        $fileLabel = [System.IO.Path]::GetFileNameWithoutExtension($junitFile)

        $topSuites = @()
        $directRootCases = @()
        if ($isRootTestsuites) {
            $topSuites = @($doc.DocumentElement.SelectNodes(".//*[local-name()='testsuite' and not(ancestor::*[local-name()='testsuite'])]"))
            $directRootCases = @($doc.DocumentElement.SelectNodes(".//*[local-name()='testcase' and not(ancestor::*[local-name()='testsuite'])]"))
        }
        elseif ($isRootTestsuite) {
            $topSuites = @($doc.DocumentElement)
        }

        $totalDocCases = @($doc.SelectNodes("//*[local-name()='testcase']")).Count
        $collectedInFile = 0

        if ($topSuites.Count -eq 0 -and $directRootCases.Count -eq 0) {
            if ($totalDocCases -gt 0) {
                $parseErrors.Add("JUnit XML '$junitFile' collected 0 testcase(s) out of $totalDocCases total <testcase> element(s).")
            }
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
                $namedChildSuites = @($tsNode.SelectNodes("./*[local-name()='testsuite' and not(@file)]"))
                if ($namedChildSuites.Count -eq 1 -and $namedChildSuites[0].Attributes['name'] -and -not [string]::IsNullOrWhiteSpace($namedChildSuites[0].Attributes['name'].Value)) {
                    $rawName = [string]$namedChildSuites[0].Attributes['name'].Value
                }
                else {
                    $rawName = $fileLabel
                }
            }
            $suiteName = if ($topSuites.Count -eq 1 -and $directRootCases.Count -eq 0 -and $fileLabel -notmatch [regex]::Escape($rawName)) {
                "$fileLabel ($rawName)"
            }
            else {
                $rawName
            }

            $bucket = [System.Collections.Generic.List[object]]::new()
            Add-TestCasesFromNode -SuiteNode $tsNode -SuiteLabel $suiteName -CaseBucket $bucket -ErrorBucket $parseErrors -SourceLabel $junitFile

            foreach ($item in $bucket) {
                $allCases.Add($item)
            }
            $collectedInFile += $bucket.Count

            $passed = @($bucket | Where-Object { $_.Status -eq 'PASS' }).Count
            $failed = @($bucket | Where-Object { $_.HasFailure }).Count
            $errors = @($bucket | Where-Object { $_.HasError }).Count
            $skipped = @($bucket | Where-Object { $_.Status -eq 'SKIPPED' }).Count
            $total = $bucket.Count

            $suiteTime = 0.0
            if ($tsNode.Attributes['time']) {
                $rawSuiteTime = ([string]$tsNode.Attributes['time'].Value).Trim()
                if ($rawSuiteTime -ne '') {
                    $parsedSuiteTime = 0.0
                    if (
                        [double]::TryParse(
                            $rawSuiteTime,
                            [System.Globalization.NumberStyles]::Float,
                            [System.Globalization.CultureInfo]::InvariantCulture,
                            [ref]$parsedSuiteTime
                        ) -and [double]::IsFinite($parsedSuiteTime) -and $parsedSuiteTime -ge 0.0
                    ) {
                        $suiteTime = $parsedSuiteTime
                    }
                }
            }
            if ($total -gt 0) {
                $sumSuiteTime = [double](($bucket | Measure-Object -Property Time -Sum).Sum)
                if (-not [double]::IsFinite($sumSuiteTime) -or $sumSuiteTime -lt 0.0) {
                    $parseErrors.Add("JUnit XML '$junitFile' suite '$suiteName' testcase durations overflowed to a non-finite sum.")
                    if ($suiteTime -le 0.0) {
                        $suiteTime = 0.0
                    }
                }
                elseif ($suiteTime -le 0.0) {
                    $suiteTime = $sumSuiteTime
                }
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

        if ($directRootCases.Count -gt 0) {
            $directSuiteName = if ($topSuites.Count -gt 0) { "$fileLabel (direct testcases)" } else { $fileLabel }
            $directBucket = [System.Collections.Generic.List[object]]::new()
            Add-TestCasesFromNode -SuiteNode $doc.DocumentElement -SuiteLabel $directSuiteName -CaseBucket $directBucket -ExplicitCaseNodes $directRootCases -ErrorBucket $parseErrors -SourceLabel $junitFile
            foreach ($item in $directBucket) {
                $allCases.Add($item)
            }
            $collectedInFile += $directBucket.Count
            $dPassed = @($directBucket | Where-Object { $_.Status -eq 'PASS' }).Count
            $dFailed = @($directBucket | Where-Object { $_.HasFailure }).Count
            $dErrors = @($directBucket | Where-Object { $_.HasError }).Count
            $dSkipped = @($directBucket | Where-Object { $_.Status -eq 'SKIPPED' }).Count
            $dTotal = $directBucket.Count
            $dTime = if ($dTotal -gt 0) { [double](($directBucket | Measure-Object -Property Time -Sum).Sum) } else { 0.0 }
            if (-not [double]::IsFinite($dTime) -or $dTime -lt 0.0) {
                $parseErrors.Add("JUnit XML '$junitFile' suite '$directSuiteName' testcase durations overflowed to a non-finite sum.")
                $dTime = 0.0
            }
            $dStatus = if ($dFailed -gt 0 -or $dErrors -gt 0 -or $dSkipped -gt 0 -or ($dTotal -gt 0 -and $dPassed -eq 0)) { 'FAIL' } elseif ($dTotal -eq 0) { 'EMPTY' } else { 'PASS' }
            $suites.Add([PSCustomObject]@{
                Name    = $directSuiteName
                Passed  = $dPassed
                Failed  = $dFailed
                Errors  = $dErrors
                Skipped = $dSkipped
                Total   = $dTotal
                Time    = $dTime
                Status  = $dStatus
            })
        }

        if ($collectedInFile -ne $totalDocCases) {
            $parseErrors.Add("JUnit XML '$junitFile' collected $collectedInFile testcase(s) out of $totalDocCases total <testcase> element(s).")
        }
    }
    catch {
        $parseErrors.Add("Failed to parse JUnit XML '$junitFile': $($_.Exception.Message)")
    }
}

$totalPassed = @($allCases | Where-Object { $_.Status -eq 'PASS' }).Count
$totalFailed = @($allCases | Where-Object { $_.HasFailure }).Count
$totalErrors = @($allCases | Where-Object { $_.HasError }).Count
$totalSkipped = @($allCases | Where-Object { $_.Status -eq 'SKIPPED' }).Count
$totalCases = $allCases.Count
$totalTime = if ($suites.Count -gt 0) { [double](($suites | Measure-Object -Property Time -Sum).Sum) } else { 0.0 }
if (-not [double]::IsFinite($totalTime) -or $totalTime -lt 0.0) {
    $parseErrors.Add('Aggregate JUnit suite durations overflowed to a non-finite sum.')
    $totalTime = 0.0
}
$hasEmptySuite = (@($suites | Where-Object { $_.Status -eq 'EMPTY' }).Count -gt 0)

$isStrictInt = {
    param($val)
    return ($null -ne $val) -and ($val -is [int] -or $val -is [long])
}
$isStrictNumber = {
    param($val)
    if ($null -eq $val) { return $false }
    if (-not ($val -is [int] -or $val -is [long] -or $val -is [double] -or $val -is [decimal])) { return $false }
    $d = [double]$val
    return (-not [double]::IsNaN($d)) -and (-not [double]::IsInfinity($d)) -and ($d -ge 0.0)
}
$isStrictTrue = {
    param($val)
    return ($val -is [bool]) -and $val
}
$isStrictFalse = {
    param($val)
    return ($val -is [bool]) -and (-not $val)
}

$probeStatusMatchesExpected = {
    param($StatusCodeVal, $ExpectedVal)
    if (-not (& $isStrictInt $StatusCodeVal)) { return $false }
    if ($null -eq $ExpectedVal -or ($ExpectedVal -isnot [string]) -or [string]::IsNullOrWhiteSpace($ExpectedVal)) { return $false }
    $tokens = @($ExpectedVal.Trim() -split '[/,|]' | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
    if ($tokens.Count -eq 0) { return $false }
    foreach ($tok in $tokens) {
        if ($tok -cnotmatch '\A[0-9]{3}\z') { return $false }
    }
    $statusStr = [string][long]$StatusCodeVal
    foreach ($tok in $tokens) {
        if ([string]::Equals($tok, $statusStr, [System.StringComparison]::Ordinal)) { return $true }
    }
    return $false
}

# Pre-parse optional Install & HTTP Smoke JSON before finalizing Overall Status
$smokeRequested = -not [string]::IsNullOrWhiteSpace($InstallSmokeJson)
$smokeData = $null
$smokeFailed = $false
$smokeErrorMsg = ''
if ($smokeRequested) {
    if (-not (Test-Path -LiteralPath $InstallSmokeJson -PathType Leaf)) {
        $smokeFailed = $true
        $smokeErrorMsg = "Install smoke JSON not found: '$InstallSmokeJson'."
        $parseErrors.Add($smokeErrorMsg)
    }
    else {
        try {
            $parsedSmoke = Get-Content -LiteralPath $InstallSmokeJson -Raw -Encoding UTF8 | ConvertFrom-Json
            if ($null -eq $parsedSmoke -or $parsedSmoke -isnot [PSCustomObject]) {
                $smokeFailed = $true
                $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' is empty or not a JSON object."
                $parseErrors.Add($smokeErrorMsg)
            }
            elseif (-not $parsedSmoke.PSObject.Properties['installed']) {
                $smokeFailed = $true
                $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' is missing required property 'installed'."
                $parseErrors.Add($smokeErrorMsg)
            }
            else {
                $smokeData = $parsedSmoke
                $smokeTopErrorInvalid = $smokeData.PSObject.Properties['error'] -and $null -ne $smokeData.error -and (
                    ($smokeData.error -isnot [string]) -or (-not [string]::IsNullOrWhiteSpace($smokeData.error))
                )
                $smokeAdminValid = $smokeData.PSObject.Properties['adminUserId'] -and ($smokeData.adminUserId -is [string]) -and (-not [string]::IsNullOrWhiteSpace($smokeData.adminUserId))
                $smokeVersionValid = $smokeData.PSObject.Properties['version'] -and ($smokeData.version -is [string]) -and (-not [string]::IsNullOrWhiteSpace($smokeData.version)) -and (-not $smokeData.version.Contains('@@'))
                $smokeElapsedValid = $smokeData.PSObject.Properties['elapsedMs'] -and (& $isStrictInt $smokeData.elapsedMs) -and ([long]$smokeData.elapsedMs -ge 0L)

                if (-not (& $isStrictTrue $smokeData.installed)) {
                    $smokeFailed = $true
                }
                else {
                    if ($smokeTopErrorInvalid) {
                        $smokeFailed = $true
                        $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' reported installed=true alongside non-empty or non-string top-level 'error'."
                        $parseErrors.Add($smokeErrorMsg)
                    }
                    if (-not $smokeAdminValid) {
                        $smokeFailed = $true
                        $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' is missing a valid non-empty string 'adminUserId'."
                        $parseErrors.Add($smokeErrorMsg)
                    }
                    if (-not $smokeVersionValid) {
                        $smokeFailed = $true
                        $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' has a missing, blank, non-string, or placeholder 'version'."
                        $parseErrors.Add($smokeErrorMsg)
                    }
                    if (-not $smokeElapsedValid) {
                        $smokeFailed = $true
                        $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' has a missing, negative, or non-integer 'elapsedMs'."
                        $parseErrors.Add($smokeErrorMsg)
                    }
                    if (
                        -not $smokeData.PSObject.Properties['httpProbes'] -or
                        $null -eq $smokeData.httpProbes -or
                        ($smokeData.httpProbes -isnot [System.Array]) -or
                        $smokeData.httpProbes.Count -eq 0
                    ) {
                        $smokeFailed = $true
                        $smokeErrorMsg = "Install smoke JSON '$InstallSmokeJson' reported installed=true but contains 0 valid httpProbes (missing, non-array, or empty 'httpProbes')."
                        $parseErrors.Add($smokeErrorMsg)
                    }
                    else {
                        foreach ($p in $smokeData.httpProbes) {
                            $pNoBodyError = ($null -ne $p) -and ($p -is [PSCustomObject]) -and (
                                (-not $p.PSObject.Properties['bodyError']) -or
                                ($null -eq $p.bodyError) -or
                                (($p.bodyError -is [string]) -and [string]::IsNullOrWhiteSpace($p.bodyError))
                            )
                            $pValid = ($null -ne $p) `
                                -and ($p -is [PSCustomObject]) `
                                -and $p.PSObject.Properties['ok'] -and (& $isStrictTrue $p.ok) `
                                -and $p.PSObject.Properties['url'] -and ($p.url -is [string]) -and (-not [string]::IsNullOrWhiteSpace($p.url)) `
                                -and $p.PSObject.Properties['statusCode'] -and (& $isStrictInt $p.statusCode) `
                                -and $p.PSObject.Properties['expected'] -and ($p.expected -is [string]) -and (-not [string]::IsNullOrWhiteSpace($p.expected)) `
                                -and (& $probeStatusMatchesExpected $p.statusCode $p.expected) `
                                -and $pNoBodyError
                            if (-not $pValid) {
                                $smokeFailed = $true
                                if (-not $pNoBodyError -and $null -ne $p -and $p -is [PSCustomObject] -and $p.PSObject.Properties['bodyError'] -and $null -ne $p.bodyError -and $p.bodyError -isnot [string]) {
                                    $parseErrors.Add("Install smoke JSON '$InstallSmokeJson' contains a probe with non-string 'bodyError'.")
                                }
                                break
                            }
                        }
                    }
                }
            }
        }
        catch {
            $smokeData = $null
            $smokeFailed = $true
            $smokeErrorMsg = "Could not parse install smoke JSON '$InstallSmokeJson': $($_.Exception.Message)"
            $parseErrors.Add($smokeErrorMsg)
        }
    }
}

# Pre-parse optional Commit-Gate Proof JSON files before finalizing Overall Status
$validProofFiles = @($ProofJson)
$parsedProofEntries = [System.Collections.Generic.List[object]]::new()
$proofFailed = $false
foreach ($pf in $validProofFiles) {
    if ([string]::IsNullOrWhiteSpace($pf)) {
        $proofFailed = $true
        $msg = 'Proof JSON file path entry is empty or whitespace-only.'
        $parseErrors.Add($msg)
        $parsedProofEntries.Add([PSCustomObject]@{ Path = '(empty)'; Data = $null; EffectiveVerified = $false; Error = $msg })
        continue
    }
    if (-not (Test-Path -LiteralPath $pf -PathType Leaf)) {
        $proofFailed = $true
        $msg = "Proof JSON not found: '$pf'."
        $parseErrors.Add($msg)
        $parsedProofEntries.Add([PSCustomObject]@{ Path = $pf; Data = $null; EffectiveVerified = $false; Error = $msg })
        continue
    }
    try {
        $proofObj = Get-Content -LiteralPath $pf -Raw -Encoding UTF8 | ConvertFrom-Json
        if ($null -eq $proofObj -or $proofObj -isnot [PSCustomObject]) {
            $proofFailed = $true
            $msg = "Proof JSON '$pf' is empty or not a JSON object."
            $parseErrors.Add($msg)
            $parsedProofEntries.Add([PSCustomObject]@{ Path = $pf; Data = $null; EffectiveVerified = $false; Error = $msg })
            continue
        }
        $missingProofProps = @('verified', 'fixShortSha', 'unfixed', 'fixed' | Where-Object { -not $proofObj.PSObject.Properties[$_] })
        if ($missingProofProps.Count -gt 0) {
            $proofFailed = $true
            $msg = "Proof JSON '$pf' is missing required property(ies): $($missingProofProps -join ', ')."
            $parseErrors.Add($msg)
            $parsedProofEntries.Add([PSCustomObject]@{ Path = $pf; Data = $null; EffectiveVerified = $false; Error = $msg })
            continue
        }
        $uObj = $proofObj.unfixed
        $fObj = $proofObj.fixed
        $schemaIssues = [System.Collections.Generic.List[string]]::new()
        if (
            ($proofObj.fixShortSha -isnot [string]) -or
            [string]::IsNullOrWhiteSpace($proofObj.fixShortSha) -or
            ($proofObj.fixShortSha -cnotmatch '\A[0-9a-fA-F]{7,40}\z')
        ) {
            $schemaIssues.Add("'fixShortSha' must be a non-empty 7-40 char hex SHA string")
        }
        if ($null -eq $uObj -or $uObj -isnot [PSCustomObject]) {
            $schemaIssues.Add("'unfixed' must be a JSON object")
        }
        else {
            $missU = @('exitCode', 'total', 'passed', 'failed', 'errors', 'durationSec', 'actualFailed' | Where-Object { -not $uObj.PSObject.Properties[$_] })
            if ($missU.Count -gt 0) {
                $schemaIssues.Add("'unfixed' missing: $($missU -join ', ')")
            }
        }
        if ($null -eq $fObj -or $fObj -isnot [PSCustomObject]) {
            $schemaIssues.Add("'fixed' must be a JSON object")
        }
        else {
            $missF = @('runs', 'allPassed', 'deterministic' | Where-Object { -not $fObj.PSObject.Properties[$_] })
            if ($missF.Count -gt 0) {
                $schemaIssues.Add("'fixed' missing: $($missF -join ', ')")
            }
            elseif ($null -eq $fObj.runs -or ($fObj.runs -isnot [System.Array])) {
                $schemaIssues.Add("'fixed.runs' must be a JSON array")
            }
            elseif ($fObj.runs.Count -eq 0) {
                $schemaIssues.Add("'fixed.runs' must contain at least one run")
            }
            else {
                foreach ($runItem in $fObj.runs) {
                    if ($null -eq $runItem -or $runItem -isnot [PSCustomObject]) {
                        $schemaIssues.Add("'fixed.runs' contains a non-object entry")
                        break
                    }
                    $missR = @('run', 'exitCode', 'total', 'passed', 'failed', 'errors', 'skipped', 'durationSec' | Where-Object { -not $runItem.PSObject.Properties[$_] })
                    if ($missR.Count -gt 0) {
                        $schemaIssues.Add("'fixed.runs' entry missing: $($missR -join ', ')")
                        break
                    }
                }
            }
        }
        if ($schemaIssues.Count -gt 0) {
            $proofFailed = $true
            $msg = "Proof JSON '$pf' has invalid schema ($($schemaIssues -join '; '))."
            $parseErrors.Add($msg)
            $parsedProofEntries.Add([PSCustomObject]@{ Path = $pf; Data = $null; EffectiveVerified = $false; Error = $msg })
            continue
        }

        $unfixedNoParseErr = (-not $uObj.PSObject.Properties['parseError']) -or (& $isStrictFalse $uObj.parseError)
        $unfixedExpFailOk = (-not $uObj.PSObject.Properties['expectedFailure']) -or (& $isStrictTrue $uObj.expectedFailure)
        $allowUnfixedErrTypeValid = (-not $proofObj.PSObject.Properties['allowUnfixedError']) -or ($proofObj.allowUnfixedError -is [bool])
        $allowUnfixedErr = $allowUnfixedErrTypeValid -and ($proofObj.PSObject.Properties['allowUnfixedError']) -and (& $isStrictTrue $proofObj.allowUnfixedError)
        $expectedErrPatternTypeValid = (-not $proofObj.PSObject.Properties['expectedErrorPattern']) -or ($proofObj.expectedErrorPattern -is [string])
        $expectedErrPatternHasAnyChar = $expectedErrPatternTypeValid -and ($proofObj.PSObject.Properties['expectedErrorPattern']) -and (-not [string]::IsNullOrEmpty($proofObj.expectedErrorPattern))
        $expectedErrPatternNonEmpty = $expectedErrPatternTypeValid -and ($proofObj.PSObject.Properties['expectedErrorPattern']) -and (-not [string]::IsNullOrWhiteSpace($proofObj.expectedErrorPattern))
        $expectedErrPatternValid = $expectedErrPatternTypeValid -and $(
            if ($allowUnfixedErr) {
                $expectedErrPatternNonEmpty
            }
            else {
                -not $expectedErrPatternHasAnyChar
            }
        )
        $errPatternMatchedTypeValid = (-not $uObj.PSObject.Properties['errorPatternMatched']) -or ($uObj.errorPatternMatched -is [bool])
        $errPatternMatched = $errPatternMatchedTypeValid -and ($uObj.PSObject.Properties['errorPatternMatched']) -and (& $isStrictTrue $uObj.errorPatternMatched)
        $errPatternMatchedConsistent = $errPatternMatchedTypeValid -and ($allowUnfixedErr -or (-not $errPatternMatched))
        $unfixedSkipValid = (-not $uObj.PSObject.Properties['skipped']) -or (
            (& $isStrictInt $uObj.skipped) -and ([long]$uObj.skipped -ge 0L)
        )
        $uSkippedCount = if ($uObj.PSObject.Properties['skipped'] -and $unfixedSkipValid) { [long]$uObj.skipped } else { 0L }
        $unfixedCountsValid = $false
        if (
            (& $isStrictInt $uObj.exitCode) -and ([long]$uObj.exitCode -ne 0L) `
            -and (& $isStrictInt $uObj.total) -and ([long]$uObj.total -gt 0L) `
            -and (& $isStrictInt $uObj.passed) -and ([long]$uObj.passed -ge 0L) `
            -and (& $isStrictInt $uObj.failed) -and ([long]$uObj.failed -ge 0L) `
            -and (& $isStrictInt $uObj.errors) -and ([long]$uObj.errors -ge 0L) `
            -and (& $isStrictNumber $uObj.durationSec) `
            -and $unfixedSkipValid `
            -and ($uSkippedCount -eq 0L)
        ) {
            $uT = [long]$uObj.total
            $uP = [long]$uObj.passed
            $uF = [long]$uObj.failed
            $uE = [long]$uObj.errors
            if ($uP -le $uT) {
                $uRem = $uT - $uP
                if ($uSkippedCount -le $uRem) {
                    $uFaultSlots = $uRem - $uSkippedCount
                    if ($uF -le $uFaultSlots -and $uE -le $uFaultSlots -and $uF -ge ($uFaultSlots - $uE)) {
                        $unfixedCountsValid = $true
                    }
                }
            }
        }
        $unfixedFailuresValid = $false
        $unfixedErrRecs = [System.Collections.Generic.List[object]]::new()
        $unfixedFailedTestIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $unfixedErrorTestIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $unfixedAllFaultTestIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $hasAnyStructuredOutcomes = $false
        foreach ($rStructChk in $fObj.runs) {
            if ($null -ne $rStructChk -and $rStructChk -is [PSCustomObject] -and $rStructChk.PSObject.Properties['testOutcomes']) {
                $hasAnyStructuredOutcomes = $true
                break
            }
        }
        $strictStructuredTestIdPat = '\A(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^\r\n]*"))?\z'
        $strictFailTestIdPat = '\A(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"(?<ds>(?:(?!;[^;:"\r\n]*::[^;:"\r\n]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^";\r\n]*"))?\s*=)[^"\r\n]|"(?!\s*=(?:(?:P|F|E|FE|S)(?![A-Za-z0-9_])|[^;"\r\n]*;[^;:"\r\n]*::|[^;"\r\n]*\z)))*)"))?\z'
        $dsNestedPrefixPat = ';[^;:"\r\n]*::[^;:"\r\n]* with data set "'
        $hasNestedDatasetSmuggle = {
            param([System.Text.RegularExpressions.Match]$MatchObj)
            if (-not $MatchObj.Groups['ds'].Success) { return $false }
            $dsVal = $MatchObj.Groups['ds'].Value
            $pM = [regex]::Match($dsVal, $dsNestedPrefixPat)
            return ($pM.Success -and [regex]::IsMatch($dsVal.Substring($pM.Index + $pM.Length), '"\s*='))
        }
        if ($uObj.PSObject.Properties['failures'] -and ($uObj.failures -is [System.Array])) {
            $allFailRecsWellFormed = $true
            foreach ($frItem in $uObj.failures) {
                if ($null -eq $frItem -or $frItem -isnot [PSCustomObject]) {
                    $allFailRecsWellFormed = $false
                    break
                }
                $frKind = if ($frItem.PSObject.Properties['kind'] -and ($frItem.kind -is [string])) { $frItem.kind } else { '' }
                $frTest = if ($frItem.PSObject.Properties['test'] -and ($frItem.test -is [string])) { $frItem.test } else { '' }
                $isFailKind = [string]::Equals($frKind, 'failure', [System.StringComparison]::Ordinal)
                $isErrKind = [string]::Equals($frKind, 'error', [System.StringComparison]::Ordinal)
                if (-not ($isFailKind -or $isErrKind)) {
                    $allFailRecsWellFormed = $false
                    break
                }
                if ($hasAnyStructuredOutcomes) {
                    if ($frTest -cnotmatch $strictStructuredTestIdPat) {
                        $allFailRecsWellFormed = $false
                        break
                    }
                }
                else {
                    $frMatch = [regex]::Match($frTest, $strictFailTestIdPat)
                    if (-not $frMatch.Success -or (& $hasNestedDatasetSmuggle $frMatch)) {
                        $allFailRecsWellFormed = $false
                        break
                    }
                }
                if ($isFailKind) {
                    [void]$unfixedFailedTestIds.Add($frTest)
                    [void]$unfixedAllFaultTestIds.Add($frTest)
                }
                elseif ($isErrKind) {
                    [void]$unfixedErrorTestIds.Add($frTest)
                    [void]$unfixedAllFaultTestIds.Add($frTest)
                    $unfixedErrRecs.Add($frItem)
                }
            }
            if ($allFailRecsWellFormed -and $unfixedCountsValid) {
                $failCountMatch = ([long]$unfixedFailedTestIds.Count -eq [long]$uObj.failed)
                $errCountMatch = ([long]$unfixedErrorTestIds.Count -eq [long]$uObj.errors)
                $unionCountMatch = ([long]$unfixedAllFaultTestIds.Count -eq ([long]$uObj.total - [long]$uObj.passed - [long]$uSkippedCount))
                $unfixedFailuresValid = $failCountMatch -and $errCountMatch -and $unionCountMatch
            }
        }
        $errPatternRegexValid = $true
        $errRecordsMatchPattern = $true
        if ($allowUnfixedErr) {
            if (-not $expectedErrPatternValid) {
                $errPatternRegexValid = $false
                $errRecordsMatchPattern = $false
            }
            else {
                try {
                    $null = [regex]::new([string]$proofObj.expectedErrorPattern)
                }
                catch {
                    $errPatternRegexValid = $false
                    $errRecordsMatchPattern = $false
                }
                if ($errPatternRegexValid) {
                    if ($unfixedErrRecs.Count -eq 0) {
                        $errRecordsMatchPattern = $false
                    }
                    else {
                        foreach ($erItem in $unfixedErrRecs) {
                            $erType = if ($erItem.PSObject.Properties['type'] -and ($erItem.type -is [string])) { $erItem.type } else { '' }
                            $erMsg = if ($erItem.PSObject.Properties['message'] -and ($erItem.message -is [string])) { $erItem.message } else { '' }
                            if ("$erType $erMsg" -notmatch [string]$proofObj.expectedErrorPattern) {
                                $errRecordsMatchPattern = $false
                                break
                            }
                        }
                    }
                }
            }
        }
        $unfixedFailureKindValid = $unfixedCountsValid -and $unfixedFailuresValid -and $allowUnfixedErrTypeValid -and $expectedErrPatternValid -and $errPatternMatchedConsistent -and $(
            if ($allowUnfixedErr) {
                $errPatternRegexValid -and $errPatternMatched -and $errRecordsMatchPattern -and ([long]$uObj.errors -gt 0)
            }
            else {
                ([long]$uObj.failed -gt 0) -and ([long]$uObj.errors -eq 0)
            }
        )
        $unfixedValidFail = (& $isStrictTrue $uObj.actualFailed) -and $unfixedNoParseErr -and $unfixedExpFailOk -and $unfixedFailureKindValid

        $repeatCountValid = $proofObj.PSObject.Properties['repeatFixed'] `
            -and (& $isStrictInt $proofObj.repeatFixed) `
            -and ([long]$proofObj.repeatFixed -ge 1) `
            -and ([long]$fObj.runs.Count -eq [long]$proofObj.repeatFixed)
        $parityPropValid = (-not $proofObj.PSObject.Properties['testCountParity']) -or (& $isStrictTrue $proofObj.testCountParity)
        $coveredPropValid = (-not $proofObj.PSObject.Properties['unfixedFaultsCovered']) -or (& $isStrictTrue $proofObj.unfixedFaultsCovered)

        $runsAllGreen = $true
        $runsDeterministic = $true
        $expectedRunNum = [long]1
        $firstRunSignature = $null
        $firstRunOutcomesKey = $null
        $firstRunSigIds = $null
        $firstRunOutcome = $null
        foreach ($runItem in $fObj.runs) {
            $runOutcomesKey = $null
            $runNoParseErr = (-not $runItem.PSObject.Properties['parseError']) -or (& $isStrictFalse $runItem.parseError)
            $runCountsStrict = (& $isStrictInt $runItem.run) `
                -and ([long]$runItem.run -eq $expectedRunNum) `
                -and (& $isStrictInt $runItem.exitCode) `
                -and (& $isStrictInt $runItem.total) `
                -and (& $isStrictInt $runItem.passed) `
                -and (& $isStrictInt $runItem.failed) `
                -and (& $isStrictInt $runItem.errors) `
                -and (& $isStrictInt $runItem.skipped)
            $sigVal = if ($runItem.PSObject.Properties['signature']) { $runItem.signature } else { $null }
            $runSigOk = ($null -ne $sigVal) -and ($sigVal -is [string]) -and (-not [string]::IsNullOrWhiteSpace($sigVal))
            if ($runSigOk) {
                if ((-not [string]::Equals($sigVal, $sigVal.Trim(), [System.StringComparison]::Ordinal)) -or $sigVal -match '[\r\n]' -or $sigVal -ieq 'parse-error') {
                    $runSigOk = $false
                }
                elseif (-not $runCountsStrict -or [long]$runItem.total -le 0) {
                    $runSigOk = $false
                }
                elseif ($hasAnyStructuredOutcomes) {
                    if (-not ($runItem.PSObject.Properties['testOutcomes'] -and ($runItem.testOutcomes -is [System.Array]))) {
                        $runSigOk = $false
                    }
                    elseif ([long]$runItem.testOutcomes.Count -ne [long]$runItem.total) {
                        $runSigOk = $false
                    }
                    else {
                        $seenSigIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
                        $rebuiltParts = [System.Collections.Generic.List[string]]::new()
                        $rebuiltCanonParts = [System.Collections.Generic.List[string]]::new()
                        foreach ($toItem in $runItem.testOutcomes) {
                            if ($null -eq $toItem -or $toItem -isnot [PSCustomObject]) {
                                $runSigOk = $false
                                break
                            }
                            $toTest = if ($toItem.PSObject.Properties['test'] -and ($toItem.test -is [string])) { $toItem.test } else { '' }
                            $toStatus = if ($toItem.PSObject.Properties['status'] -and ($toItem.status -is [string])) { $toItem.status } else { '' }
                            if ((-not [string]::Equals($toStatus, 'P', [System.StringComparison]::Ordinal)) -or $toTest -cnotmatch $strictStructuredTestIdPat -or (-not $seenSigIds.Add($toTest))) {
                                $runSigOk = $false
                                break
                            }
                            $rebuiltParts.Add("${toTest}=${toStatus}")
                            $rebuiltCanonParts.Add("$($toTest.Length):${toTest}=${toStatus}")
                        }
                        if ($runSigOk -and (-not [string]::Equals(($rebuiltParts -join ';'), $sigVal, [System.StringComparison]::Ordinal))) {
                            $runSigOk = $false
                        }
                        if ($runSigOk) {
                            $runOutcomesKey = ($rebuiltCanonParts -join '|')
                            if ($null -eq $firstRunOutcomesKey) {
                                $firstRunOutcomesKey = $runOutcomesKey
                            }
                            elseif (-not [string]::Equals($runOutcomesKey, $firstRunOutcomesKey, [System.StringComparison]::Ordinal)) {
                                $runSigOk = $false
                            }
                        }
                        if ($runSigOk -and $null -eq $firstRunSigIds) {
                            $firstRunSigIds = $seenSigIds
                        }
                    }
                }
                else {
                    $sigEntryPat = '(?<id>(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"(?<ds>(?:(?!;[^;:"\r\n]*::[^;:"\r\n]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^";\r\n]*"))?\s*=)[^"\r\n]|"(?!\s*=(?:(?:P|F|E|FE|S)(?![A-Za-z0-9_])|[^;"\r\n]*;[^;:"\r\n]*::|[^;"\r\n]*\z)))*)"))?)=P'
                    $sigMatches = [regex]::Matches($sigVal, '(?:\A|(?!\A)\G;)' + $sigEntryPat, [System.Text.RegularExpressions.RegexOptions]::None)
                    if ([long]$sigMatches.Count -ne [long]$runItem.total) {
                        $runSigOk = $false
                    }
                    else {
                        $lastMatch = $sigMatches[$sigMatches.Count - 1]
                        if (($lastMatch.Index + $lastMatch.Length) -ne $sigVal.Length) {
                            $runSigOk = $false
                        }
                        else {
                            $seenSigIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
                            foreach ($sigMatch in $sigMatches) {
                                if (& $hasNestedDatasetSmuggle $sigMatch) {
                                    $runSigOk = $false
                                    break
                                }
                                $idPart = $sigMatch.Groups['id'].Value
                                if (-not $seenSigIds.Add($idPart)) {
                                    $runSigOk = $false
                                    break
                                }
                            }
                            if ($runSigOk -and $null -eq $firstRunSigIds) {
                                $firstRunSigIds = $seenSigIds
                            }
                        }
                    }
                }
            }
            if ($runSigOk) {
                if ($null -eq $firstRunSignature) {
                    $firstRunSignature = $sigVal
                }
                elseif (-not [string]::Equals($sigVal, $firstRunSignature, [System.StringComparison]::Ordinal)) {
                    $runSigOk = $false
                }
            }
            $runOutcomeConsistent = $false
            if ($runNoParseErr -and $runSigOk -and $runCountsStrict) {
                $runOutcomeKey = "$([long]$runItem.exitCode)|$([long]$runItem.total)|$([long]$runItem.passed)|$([long]$runItem.failed)|$([long]$runItem.errors)|$([long]$runItem.skipped)"
                if ($null -eq $firstRunOutcome) {
                    $firstRunOutcome = $runOutcomeKey
                    $runOutcomeConsistent = $true
                }
                elseif ([string]::Equals($runOutcomeKey, $firstRunOutcome, [System.StringComparison]::Ordinal)) {
                    $runOutcomeConsistent = $true
                }
            }
            if (-not $runOutcomeConsistent) {
                $runsDeterministic = $false
            }
            if (
                -not $runNoParseErr -or
                -not $runSigOk -or
                -not $runCountsStrict -or
                -not (& $isStrictNumber $runItem.durationSec) -or
                ([long]$runItem.exitCode -ne 0L) -or
                ([long]$runItem.failed -ne 0L) -or
                ([long]$runItem.errors -ne 0L) -or
                ([long]$runItem.skipped -ne 0L) -or
                ([long]$runItem.total -le 0L) -or
                ([long]$runItem.passed -le 0L) -or
                ([long]$runItem.passed -ne [long]$runItem.total) -or
                ($unfixedCountsValid -and ([long]$runItem.total -ne [long]$uObj.total))
            ) {
                $runsAllGreen = $false
            }
            $expectedRunNum++
        }
        $unfixedFaultsCoveredByFixed = ($null -ne $firstRunSigIds) -and ($unfixedAllFaultTestIds.Count -gt 0)
        if ($unfixedFaultsCoveredByFixed) {
            foreach ($faultTestId in $unfixedAllFaultTestIds) {
                if (-not $firstRunSigIds.Contains($faultTestId)) {
                    $unfixedFaultsCoveredByFixed = $false
                    break
                }
            }
        }
        $fixedAllGreen = (& $isStrictTrue $fObj.allPassed) -and $runsAllGreen -and $repeatCountValid
        $fixedDeterministic = (& $isStrictTrue $fObj.deterministic) -and $runsDeterministic -and $repeatCountValid
        $effectiveVerified = (& $isStrictTrue $proofObj.verified) `
            -and $unfixedValidFail `
            -and $unfixedFaultsCoveredByFixed `
            -and $repeatCountValid `
            -and $parityPropValid `
            -and $coveredPropValid `
            -and $fixedAllGreen `
            -and $fixedDeterministic
        if (-not $effectiveVerified) {
            $proofFailed = $true
        }
        $parsedProofEntries.Add([PSCustomObject]@{
            Path               = $pf
            Data               = $proofObj
            EffectiveVerified  = $effectiveVerified
            UnfixedValidFail   = $unfixedValidFail
            FixedAllGreen      = $fixedAllGreen
            FixedDeterministic = $fixedDeterministic
            Error              = ''
        })
    }
    catch {
        $proofFailed = $true
        $msg = "Failed to parse proof JSON '$pf': $($_.Exception.Message)"
        $parseErrors.Add($msg)
        $parsedProofEntries.Add([PSCustomObject]@{ Path = $pf; Data = $null; EffectiveVerified = $false; Error = $msg })
    }
}

$computedStatus = if ($parseErrors.Count -gt 0 -or $totalFailed -gt 0 -or $totalErrors -gt 0 -or $totalSkipped -gt 0 -or $hasEmptySuite -or $smokeFailed -or $proofFailed -or ($totalCases -gt 0 -and $totalPassed -eq 0)) {
    'FAIL'
}
elseif ($totalCases -eq 0 -and (-not $smokeRequested) -and ($parsedProofEntries.Count -eq 0)) {
    'EMPTY'
}
else {
    'PASS'
}

# -OverallStatusOverride is strictly allowlisted (PASS/WARN/FAIL) and downgrade-only:
# it can force FAIL or WARN on PASS, but can NEVER upgrade a computed FAIL or EMPTY status to PASS,
# and rejects arbitrary/unvalidated strings that could spoof status or inject Markdown.
$trimmedOverride = if ($null -eq $OverallStatusOverride) { '' } else { $OverallStatusOverride.Trim().ToUpperInvariant() }
$ovIsPass = [string]::Equals($trimmedOverride, 'PASS', [System.StringComparison]::Ordinal)
$ovIsWarn = [string]::Equals($trimmedOverride, 'WARN', [System.StringComparison]::Ordinal)
$ovIsFail = [string]::Equals($trimmedOverride, 'FAIL', [System.StringComparison]::Ordinal)
if (-not [string]::IsNullOrWhiteSpace($trimmedOverride) -and (-not ($ovIsPass -or $ovIsWarn -or $ovIsFail))) {
    throw "Invalid -OverallStatusOverride value '$OverallStatusOverride': allowed values are PASS, WARN, or FAIL."
}
$overallStatus = if ([string]::Equals($computedStatus, 'FAIL', [System.StringComparison]::Ordinal)) {
    'FAIL'
}
elseif ($ovIsFail) {
    'FAIL'
}
elseif ([string]::Equals($computedStatus, 'EMPTY', [System.StringComparison]::Ordinal)) {
    'EMPTY'
}
elseif ($ovIsWarn) {
    'WARN'
}
else {
    $computedStatus
}

$sb = [System.Text.StringBuilder]::new()
$null = $sb.AppendLine('# EspoCRM QA Regression Report')
$null = $sb.AppendLine('')
$null = $sb.AppendLine('## Run Metadata')
$null = $sb.AppendLine('')
$null = $sb.AppendLine('| Field | Value |')
$null = $sb.AppendLine('| --- | --- |')
$null = $sb.AppendLine("| Date / Time | $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss zzz') |")
$null = $sb.AppendLine("| Overall Status | **$(Escape-MdCell $overallStatus)** |")
$safeBranch = Protect-QaSecretText -Text ([string]$Branch) -Secrets $RedactSecrets
$safeGitSha = Protect-QaSecretText -Text ([string]$GitSha) -Secrets $RedactSecrets
$safePhpVersion = Protect-QaSecretText -Text ([string]$PhpVersion) -Secrets $RedactSecrets
$safeMariaDbVersion = Protect-QaSecretText -Text ([string]$MariaDbVersion) -Secrets $RedactSecrets
$safeArtifactDir = Protect-QaSecretText -Text ([string]$ArtifactDir) -Secrets $RedactSecrets
$null = $sb.AppendLine("| Branch | ``$(Escape-MdCell $safeBranch)`` |")
$null = $sb.AppendLine("| Git Commit | ``$(Escape-MdCell $safeGitSha)`` |")
$null = $sb.AppendLine("| PHP Version | $(Escape-MdCell $safePhpVersion) |")
$null = $sb.AppendLine("| MariaDB Version | $(Escape-MdCell $safeMariaDbVersion) |")
if ($Workers -gt 0) {
    $null = $sb.AppendLine("| Workers | $Workers |")
}
if ($WallClockSeconds -ge 0) {
    $null = $sb.AppendLine("| Wall-Clock Duration | $(Format-QaSec $WallClockSeconds)s |")
}
if (-not [string]::IsNullOrWhiteSpace($Command)) {
    $safeCommand = Protect-QaSecretText -Text $Command -Secrets $RedactSecrets
    $null = $sb.AppendLine("| Command | ``$(Escape-MdCell $safeCommand)`` |")
}
if (-not [string]::IsNullOrWhiteSpace($ArtifactDir)) {
    $null = $sb.AppendLine("| Failure Artifacts | ``$(Escape-MdCell $safeArtifactDir)`` |")
}
$null = $sb.AppendLine('')

# Optional Install & HTTP Smoke section
if ($smokeRequested) {
    $null = $sb.AppendLine('## Install & HTTP Smoke Verification')
    $null = $sb.AppendLine('')
    if ($null -ne $smokeData) {
        try {
            $sVersionValidRender = $smokeData.PSObject.Properties['version'] -and ($smokeData.version -is [string]) -and (-not [string]::IsNullOrWhiteSpace($smokeData.version)) -and (-not $smokeData.version.Contains('@@'))
            $sVersion = if ($sVersionValidRender) { $smokeData.version } else { 'unknown' }
            $sAdminValidRender = $smokeData.PSObject.Properties['adminUserId'] -and ($smokeData.adminUserId -is [string]) -and (-not [string]::IsNullOrWhiteSpace($smokeData.adminUserId))
            $sAdminId = if ($sAdminValidRender) { $smokeData.adminUserId } else { 'unknown' }
            $sElapsedValidRender = $smokeData.PSObject.Properties['elapsedMs'] -and (& $isStrictInt $smokeData.elapsedMs) -and ([long]$smokeData.elapsedMs -ge 0L)
            $sElapsed = if ($sElapsedValidRender) { [string]$smokeData.elapsedMs } else { 'invalid' }
            $sTopErrInvalidRender = $smokeData.PSObject.Properties['error'] -and $null -ne $smokeData.error -and (($smokeData.error -isnot [string]) -or (-not [string]::IsNullOrWhiteSpace($smokeData.error)))
            $null = $sb.AppendLine('| Check | Result |')
            $null = $sb.AppendLine('| --- | --- |')
            $installedStrictOk = (& $isStrictTrue $smokeData.installed) -and $sAdminValidRender -and $sVersionValidRender -and $sElapsedValidRender -and (-not $sTopErrInvalidRender)
            $null = $sb.AppendLine("| Fresh Install (``install-app.php``) | $(if ($installedStrictOk) { 'PASS' } else { 'FAIL' }) (version=$(Escape-MdCell $sVersion), adminUserId=$(Escape-MdCell $sAdminId), elapsed=$(Escape-MdCell $sElapsed)ms) |")
            if ($smokeData.PSObject.Properties['httpProbes'] -and $null -ne $smokeData.httpProbes -and ($smokeData.httpProbes -is [System.Array]) -and $smokeData.httpProbes.Count -gt 0) {
                foreach ($p in $smokeData.httpProbes) {
                    if ($null -eq $p -or $p -isnot [PSCustomObject]) {
                        $null = $sb.AppendLine('| HTTP Probe (malformed entry) | FAIL (probe entry is null or not an object) |')
                        continue
                    }
                    $pUrlRaw = if ($p.PSObject.Properties['url'] -and $p.url -is [string] -and -not [string]::IsNullOrWhiteSpace($p.url)) { $p.url } else { '(missing url)' }
                    $pUrl = Protect-QaSecretText -Text $pUrlRaw -Secrets $RedactSecrets
                    $pNoBodyErrRender = (-not $p.PSObject.Properties['bodyError']) -or ($null -eq $p.bodyError) -or (($p.bodyError -is [string]) -and [string]::IsNullOrWhiteSpace($p.bodyError))
                    $pFieldsValid = $p.PSObject.Properties['url'] -and ($p.url -is [string]) -and (-not [string]::IsNullOrWhiteSpace($p.url)) `
                        -and $p.PSObject.Properties['statusCode'] -and (& $isStrictInt $p.statusCode) `
                        -and $p.PSObject.Properties['expected'] -and ($p.expected -is [string]) -and (-not [string]::IsNullOrWhiteSpace($p.expected)) `
                        -and (& $probeStatusMatchesExpected $p.statusCode $p.expected) `
                        -and $pNoBodyErrRender
                    $pOk = $pFieldsValid -and $p.PSObject.Properties['ok'] -and (& $isStrictTrue $p.ok)
                    $pStatusCode = if ($p.PSObject.Properties['statusCode'] -and $null -ne $p.statusCode) { [string]$p.statusCode } else { 'n/a' }
                    $pExpected = if ($p.PSObject.Properties['expected'] -and $null -ne $p.expected) { [string]$p.expected } else { 'n/a' }
                    $probeLabel = if ($p.PSObject.Properties['name'] -and -not [string]::IsNullOrWhiteSpace([string]$p.name)) {
                        $safeProbeName = Protect-QaSecretText -Text ([string]$p.name) -Secrets $RedactSecrets
                        "HTTP Probe ``$(Escape-MdCell $pUrl)`` ($(Escape-MdCell $safeProbeName))"
                    }
                    else {
                        "HTTP Probe ``$(Escape-MdCell $pUrl)``"
                    }
                    $bodyErrNote = if (-not $pNoBodyErrRender) {
                        $beText = if ($p.bodyError -is [string]) { Protect-QaSecretText -Text $p.bodyError -Secrets $RedactSecrets } else { "non-string bodyError ($($p.bodyError.GetType().Name))" }
                        "; $(Escape-MdCell $beText)"
                    }
                    else {
                        ''
                    }
                    $null = $sb.AppendLine("| $probeLabel | $(if ($pOk) { 'PASS' } else { 'FAIL' }) (HTTP $(Escape-MdCell $pStatusCode), expected $(Escape-MdCell $pExpected)$bodyErrNote) |")
                }
            }
            elseif (& $isStrictTrue $smokeData.installed) {
                $null = $sb.AppendLine('| HTTP Probes | FAIL (missing, non-array, or empty `httpProbes`) |')
            }
            $null = $sb.AppendLine('')
        }
        catch {
            $safeSmokeRenderErr = Protect-QaSecretText -Text $_.Exception.Message -Secrets $RedactSecrets
            $safeSmokePath = Protect-QaSecretText -Text ([string]$InstallSmokeJson) -Secrets $RedactSecrets
            $null = $sb.AppendLine("> Error: Failed to render install smoke JSON '$safeSmokePath': $safeSmokeRenderErr")
            $null = $sb.AppendLine('')
        }
    }
    else {
        $safeSmokeErrMsg = Protect-QaSecretText -Text ([string]$smokeErrorMsg) -Secrets $RedactSecrets
        $null = $sb.AppendLine("> Error: $safeSmokeErrMsg")
        $null = $sb.AppendLine('')
    }
}

# Suite Summary Table
$null = $sb.AppendLine('## Suite Summary')
$null = $sb.AppendLine('')
$null = $sb.AppendLine('| Suite | Passed | Failed | Errors | Skipped | Total | Time (s) | Status |')
$null = $sb.AppendLine('| --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |')
foreach ($s in $suites) {
    $safeSuiteName = Protect-QaSecretText -Text ([string]$s.Name) -Secrets $RedactSecrets
    $null = $sb.AppendLine(
        ("| {0} | {1} | {2} | {3} | {4} | {5} | {6} | {7} |" -f
            (Escape-MdCell $safeSuiteName), $s.Passed, $s.Failed, $s.Errors, $s.Skipped, $s.Total, (Format-QaSec $s.Time), $s.Status)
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
        $safePe = Protect-QaSecretText -Text ([string]$pe) -Secrets $RedactSecrets
        $null = $sb.AppendLine("- $safePe")
    }
    $null = $sb.AppendLine('')
}

# Slowest Top-N Cases
$null = $sb.AppendLine("## Slowest $SlowestCount Test Cases")
$null = $sb.AppendLine('')
if ($SlowestCount -gt 0 -and $totalCases -gt 0) {
    $null = $sb.AppendLine('| # | Test Case | Suite | Status | Time (s) |')
    $null = $sb.AppendLine('| ---: | --- | --- | --- | ---: |')
    $slowest = @($allCases | Sort-Object -Property Time -Descending | Select-Object -First $SlowestCount)
    $rank = 1
    foreach ($tc in $slowest) {
        $safeTcName = Protect-QaSecretText -Text ([string]$tc.FullName) -Secrets $RedactSecrets
        $safeTcSuite = Protect-QaSecretText -Text ([string]$tc.Suite) -Secrets $RedactSecrets
        $null = $sb.AppendLine(
            ("| {0} | ``{1}`` | {2} | {3} | {4} |" -f
                $rank, (Escape-MdCell $safeTcName), (Escape-MdCell $safeTcSuite), $tc.Status, (Format-QaSec $tc.Time))
        )
        $rank++
    }
}
elseif ($SlowestCount -eq 0) {
    $null = $sb.AppendLine('_Slowest test list disabled (`-SlowestCount 0`)._')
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
        $safeTcSuite = Protect-QaSecretText -Text ([string]$tc.Suite) -Secrets $RedactSecrets
        $safeTcName = Protect-QaSecretText -Text ([string]$tc.FullName) -Secrets $RedactSecrets
        $null = $sb.AppendLine(
            ("| {0} | ``{1}`` | {2} | {3} |" -f
                (Escape-MdCell $safeTcSuite), (Escape-MdCell $safeTcName), $tc.Status, (Format-QaSec $tc.Time))
        )
    }
}
else {
    $null = $sb.AppendLine('_No test cases recorded._')
}
$null = $sb.AppendLine('')

# Failure Details + EspoCRM Log Tail (includes SKIPPED cases since skipped tests fail overall gate)
$failedCases = @($allCases | Where-Object { $_.Status -in @('FAIL', 'ERROR', 'FAIL+ERROR', 'SKIPPED') })
$null = $sb.AppendLine('## Failure Details')
$null = $sb.AppendLine('')
if ($failedCases.Count -eq 0) {
    if ($overallStatus -eq 'FAIL') {
        $null = $sb.AppendLine('_No individual failing testcases were parsed, but the overall gate FAILED (see Report Input Errors, Install & HTTP Smoke, or Commit-Gate Proof in this report)._')
    }
    else {
        $null = $sb.AppendLine('_No failures, errors, or skipped tests._')
    }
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
        $safeFcName = Protect-QaSecretText -Text ([string]$fc.FullName) -Secrets $RedactSecrets
        $safeFcSuite = Protect-QaSecretText -Text ([string]$fc.Suite) -Secrets $RedactSecrets
        $safeLoc = Protect-QaSecretText -Text ([string]$loc) -Secrets $RedactSecrets
        $null = $sb.AppendLine("### [$($fc.Status)] ``$safeFcName``")
        $null = $sb.AppendLine('')
        $null = $sb.AppendLine("- **Suite**: $safeFcSuite")
        $null = $sb.AppendLine("- **Location**: ``$safeLoc``")
        $null = $sb.AppendLine("- **Duration**: $([string]::Format([System.Globalization.CultureInfo]::InvariantCulture, '{0:F3}s', $fc.Time))")
        if (-not [string]::IsNullOrWhiteSpace($fc.Type)) {
            $safeFcType = Protect-QaSecretText -Text ([string]$fc.Type) -Secrets $RedactSecrets
            $null = $sb.AppendLine("- **Type**: ``$safeFcType``")
        }
        if (-not [string]::IsNullOrWhiteSpace($fc.Message)) {
            $safeMsg = Protect-QaSecretText -Text $fc.Message -Secrets $RedactSecrets
            $singleLineMsg = ($safeMsg -replace "`r?`n", ' ').Trim()
            $null = $sb.AppendLine("- **Message**: $singleLineMsg")
        }
        if (-not [string]::IsNullOrWhiteSpace($fc.Trace)) {
            $null = $sb.AppendLine('')
            $safeTrace = Protect-QaSecretText -Text $fc.Trace -Secrets $RedactSecrets
            Append-MdCodeBlock -Builder $sb -Language 'text' -Text $safeTrace
        }
        $null = $sb.AppendLine('')
    }
}

if ($failedCases.Count -gt 0 -or $overallStatus -eq 'FAIL') {
    if (-not [string]::IsNullOrWhiteSpace($ArtifactDir)) {
        $null = $sb.AppendLine("- **Full Failure Artifacts Directory**: ``$safeArtifactDir``")
        $null = $sb.AppendLine('')
    }

    $logEntries = [System.Collections.Generic.List[object]]::new()
    if (-not [string]::IsNullOrWhiteSpace($ArtifactDir) -and (Test-Path -LiteralPath $ArtifactDir -PathType Container)) {
        $artRootNorm = [System.IO.Path]::GetFullPath($ArtifactDir).TrimEnd('\', '/')
        $allArtLogs = @(Get-ChildItem -LiteralPath $ArtifactDir -Recurse -Filter '*.log' -File -Force -ErrorAction SilentlyContinue |
            Where-Object {
                $_.Name -notmatch '^(console|mariadb-error|php-server-(stdout|stderr))(-\d+)?\.log$' -and
                $_.Name -notmatch '^worker-.*-(stdout|stderr)(-\d+)?\.log$' -and
                $_.Name -notmatch '^espocrm-qa-mariadb-\d+-(error|stderr|stdout|init)(-\d+)?\.log$'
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
    if ($LogTailLines -gt 0 -and $logEntries.Count -gt 0) {
        $null = $sb.AppendLine("### EspoCRM Log Excerpt (tail $LogTailLines lines)")
        $null = $sb.AppendLine('')
        foreach ($entry in $logEntries) {
            $tailText = Get-QaLogTailSafe -Path $entry.File.FullName -TailLines $LogTailLines
            $safeEntryLabel = Protect-QaSecretText -Text ([string]$entry.Label) -Secrets $RedactSecrets
            $null = $sb.AppendLine("#### ``$safeEntryLabel``")
            $null = $sb.AppendLine('')
            $logBody = if (-not [string]::IsNullOrWhiteSpace($tailText)) {
                Protect-QaSecretText -Text $tailText -Secrets $RedactSecrets
            }
            else {
                '(empty log file)'
            }
            Append-MdCodeBlock -Builder $sb -Language 'log' -Text $logBody
            $null = $sb.AppendLine('')
        }
    }
}

# Optional Commit-Gate Proof Section (unfixed FAIL vs fixed 3x PASS)
if ($parsedProofEntries.Count -gt 0) {
    $null = $sb.AppendLine('## Commit-Gate Proof (Unfixed Fail vs Fixed Consecutive Passes)')
    $null = $sb.AppendLine('')

    foreach ($pEntry in $parsedProofEntries) {
        $pf = $pEntry.Path
        if ($null -eq $pEntry.Data) {
            $safeProofErr = Protect-QaSecretText -Text ([string]$pEntry.Error) -Secrets $RedactSecrets
            $null = $sb.AppendLine("> Error: $safeProofErr")
            $null = $sb.AppendLine('')
            continue
        }

        try {
            $proof = $pEntry.Data
            $verdict = if ($pEntry.PSObject.Properties['EffectiveVerified'] -and [bool]$pEntry.EffectiveVerified) { 'VERIFIED' } else { 'FAILED' }
            $pFixShortSha = if ($proof.PSObject.Properties['fixShortSha']) { Protect-QaSecretText -Text ([string]$proof.fixShortSha) -Secrets $RedactSecrets } else { '' }
            $pSubject = if ($proof.PSObject.Properties['fixSubject']) { Protect-QaSecretText -Text ([string]$proof.fixSubject) -Secrets $RedactSecrets } else { '' }
            $pTestPath = if ($proof.PSObject.Properties['testPath']) { Protect-QaSecretText -Text ([string]$proof.testPath) -Secrets $RedactSecrets } else { '' }
            $pFilter = if ($proof.PSObject.Properties['filter']) { Protect-QaSecretText -Text ([string]$proof.filter) -Secrets $RedactSecrets } else { '' }
            $pParentCommit = if ($proof.PSObject.Properties['parentCommit']) { Protect-QaSecretText -Text ([string]$proof.parentCommit) -Secrets $RedactSecrets } else { '' }
            $pTouchedCount = if ($proof.PSObject.Properties['touchedApplicationFiles'] -and $null -ne $proof.touchedApplicationFiles) { @($proof.touchedApplicationFiles).Count } else { 0 }
            $pRepeatFixed = if ($proof.PSObject.Properties['repeatFixed']) { [string]$proof.repeatFixed } else { [string]@($proof.fixed.runs).Count }
            $null = $sb.AppendLine("### Fix Commit ``$(Escape-MdCell $pFixShortSha)`` — $(Escape-MdCell $pSubject) (**$verdict**)")
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine("- **Test Path**: ``$pTestPath``" + $(if (-not [string]::IsNullOrWhiteSpace($pFilter)) { " (filter: ``$pFilter``)" } else { '' }))
            $null = $sb.AppendLine("- **Parent Commit Tested (Unfixed)**: ``$pParentCommit``")
            $null = $sb.AppendLine("- **Touched ``application/`` Files**: $pTouchedCount")
            $null = $sb.AppendLine('')

            $null = $sb.AppendLine('#### Unfixed Version Result (Expected: FAIL)')
            $null = $sb.AppendLine('')
            $u = $proof.unfixed
            $null = $sb.AppendLine('| Exit Code | Total | Passed | Failed | Errors | Skipped | Duration (s) | Expectation Met |')
            $null = $sb.AppendLine('| ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |')
            $uSkippedDisp = if (-not $u.PSObject.Properties['skipped'] -or $null -eq $u.skipped) {
                0
            }
            elseif (& $isStrictInt $u.skipped) {
                $u.skipped
            }
            else {
                Escape-MdCell ([string]$u.skipped)
            }
            $uDurStr = if (& $isStrictNumber $u.durationSec) { Format-QaSec ([double]$u.durationSec) } else { 'INVALID' }
            $uExpectMet = if ($pEntry.PSObject.Properties['UnfixedValidFail'] -and [bool]$pEntry.UnfixedValidFail) { 'YES (Failed as expected)' } else { 'NO' }
            $null = $sb.AppendLine(
                ("| {0} | {1} | {2} | {3} | {4} | {5} | {6} | {7} |" -f
                    $u.exitCode, $u.total, $u.passed, $u.failed, $u.errors, $uSkippedDisp, $uDurStr, $uExpectMet)
            )
            $uExcerpt = if ($u.PSObject.Properties['outputExcerpt']) { [string]$u.outputExcerpt } else { '' }
            if (-not [string]::IsNullOrWhiteSpace($uExcerpt)) {
                $null = $sb.AppendLine('')
                $safeUExcerpt = Protect-QaSecretText -Text $uExcerpt.Trim() -Secrets $RedactSecrets
                Append-MdCodeBlock -Builder $sb -Language 'text' -Text $safeUExcerpt
            }
            $null = $sb.AppendLine('')

            $null = $sb.AppendLine("#### Fixed Version (HEAD) Consecutive Runs (x$pRepeatFixed)")
            $null = $sb.AppendLine('')
            $null = $sb.AppendLine('| Run | Exit Code | Total | Passed | Failed | Errors | Skipped | Duration (s) |')
            $null = $sb.AppendLine('| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |')
            foreach ($r in $proof.fixed.runs) {
                $rDurStr = if (& $isStrictNumber $r.durationSec) { Format-QaSec ([double]$r.durationSec) } else { 'INVALID' }
                $null = $sb.AppendLine(
                    ("| {0} | {1} | {2} | {3} | {4} | {5} | {6} | {7} |" -f
                        $r.run, $r.exitCode, $r.total, $r.passed, $r.failed, $r.errors, $r.skipped, $rDurStr)
                )
            }
            $null = $sb.AppendLine('')
            $fAllPassedDisp = if ($pEntry.PSObject.Properties['FixedAllGreen'] -and [bool]$pEntry.FixedAllGreen) { 'YES' } else { 'NO' }
            $fDeterministicDisp = if ($pEntry.PSObject.Properties['FixedDeterministic'] -and [bool]$pEntry.FixedDeterministic) { 'YES' } else { 'NO' }
            $null = $sb.AppendLine("- **All Passed**: $fAllPassedDisp")
            $null = $sb.AppendLine("- **Deterministic Across Runs**: $fDeterministicDisp")
            $fExcerpt = if ($proof.fixed.PSObject.Properties['outputExcerpt']) { [string]$proof.fixed.outputExcerpt } else { '' }
            if (-not [string]::IsNullOrWhiteSpace($fExcerpt)) {
                $null = $sb.AppendLine('')
                $safeFExcerpt = Protect-QaSecretText -Text $fExcerpt.Trim() -Secrets $RedactSecrets
                Append-MdCodeBlock -Builder $sb -Language 'text' -Text $safeFExcerpt
            }
            $null = $sb.AppendLine('')
        }
        catch {
            $safeProofRenderErr = Protect-QaSecretText -Text $_.Exception.Message -Secrets $RedactSecrets
            $safeProofPath = Protect-QaSecretText -Text ([string]$pf) -Secrets $RedactSecrets
            $null = $sb.AppendLine("> Failed to render proof JSON ``$safeProofPath``: $safeProofRenderErr")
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
