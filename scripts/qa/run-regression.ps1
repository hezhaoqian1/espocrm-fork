#Requires -Version 7.3
[CmdletBinding()]
param(
    [ValidateSet('all', 'qa-regression', 'unit', 'integration', 'fast', 'slow')]
    [string]$Suite = 'all',
    [string[]]$Module = @(),
    [string]$Filter = '',
    [ValidateRange(1, 20)]
    [int]$Repeat = 1,
    [ValidateRange(1, 2)]
    [int]$Workers = 1,
    [string]$TimingBaselineJunit = '',
    [switch]$SkipInstallSmoke,
    [switch]$UseExistingDb,
    [switch]$SkipBuild,
    [string]$ReportPath = '',
    [string]$DbHost = '127.0.0.1',
    [ValidateRange(1, 65535)][int]$DbPort = 3307,
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [string]$TestDbName = 'espocrm_qa_test',
    [string]$InstallDbName = 'espocrm_qa_install',
    [ValidateRange(1, 65535)][int]$HttpPort = 8081,
    [string]$PhpBin = '',
    [string]$ComposerBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ($TestDbName -cnotmatch '\A[A-Za-z0-9_]+\z') {
    throw "Invalid -TestDbName '$TestDbName': only [A-Za-z0-9_] characters are allowed."
}
if ($InstallDbName -cnotmatch '\A[A-Za-z0-9_]+\z') {
    throw "Invalid -InstallDbName '$InstallDbName': only [A-Za-z0-9_] characters are allowed."
}

. (Join-Path $PSScriptRoot 'common.ps1')

if (-not [string]::IsNullOrWhiteSpace($ReportPath)) {
    $ReportPath = Resolve-QaOutputFilePath -Path $ReportPath -ParameterName 'ReportPath'
}

$DbHost = Resolve-QaManagedDbHost -DbHost $DbHost -UseExistingDb:$UseExistingDb

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults -DbPort $DbPort -HttpPort $HttpPort
$runId = "$(Get-Date -Format 'yyyyMMdd-HHmmss')-p$PID-$([Guid]::NewGuid().ToString('N').Substring(0, 6))"
$runDir = Join-Path $defaults.RunsRoot $runId
New-Item -ItemType Directory -Path $runDir -Force | Out-Null

$consoleLogPath = Join-Path $runDir 'console.log'
$installSmokeJsonPath = Join-Path $runDir 'install-smoke.json'

if ([string]::IsNullOrWhiteSpace($ReportPath)) {
    $ReportPath = Join-Path $repoRoot ("docs\qa-report-" + (Get-Date -Format 'yyyy-MM-dd') + '.md')
}

$script:qaRedactionSecrets = [System.Collections.Generic.List[string]]::new()
if (-not [string]::IsNullOrEmpty($DbPassword)) {
    [void]$script:qaRedactionSecrets.Add($DbPassword)
}

function Write-QaLog {
    param(
        [string]$Message,
        [string]$Color = 'White'
    )

    $safeMessage = Protect-QaSecretText -Text $Message -Secrets @($script:qaRedactionSecrets)
    $line = "[$(Get-Date -Format 'HH:mm:ss')] $safeMessage"
    Write-Host $line -ForegroundColor $Color
    Add-Content -LiteralPath $consoleLogPath -Value $line -Encoding UTF8
}

function Get-JunitSummary {
    param([string]$JunitFile)

    if ([string]::IsNullOrWhiteSpace($JunitFile)) {
        return [PSCustomObject]@{
            Total             = 0
            Passed            = 0
            Failed            = 0
            Errors            = 0
            Skipped           = 0
            Parts             = @()
            TestOutcomes      = @()
            Signature         = 'parse-error'
            ParseError        = $true
            ParseErrorMessage = 'JUnit XML file path is empty.'
        }
    }

    if (-not (Test-Path -LiteralPath $JunitFile -PathType Leaf)) {
        return [PSCustomObject]@{
            Total             = 0
            Passed            = 0
            Failed            = 0
            Errors            = 0
            Skipped           = 0
            Parts             = @()
            TestOutcomes      = @()
            Signature         = 'parse-error'
            ParseError        = $true
            ParseErrorMessage = "JUnit XML file not found: '$JunitFile'."
        }
    }

    try {
        $rawXml = Get-Content -LiteralPath $JunitFile -Raw -Encoding UTF8
        if ([string]::IsNullOrWhiteSpace($rawXml)) {
            return [PSCustomObject]@{
                Total             = 0
                Passed            = 0
                Failed            = 0
                Errors            = 0
                Skipped           = 0
                Parts             = @()
                TestOutcomes      = @()
                Signature         = 'parse-error'
                ParseError        = $true
                ParseErrorMessage = "JUnit XML file '$JunitFile' is empty."
            }
        }

        $doc = [System.Xml.XmlDocument]::new()
        $doc.XmlResolver = $null
        $doc.LoadXml($rawXml)
        if ($null -eq $doc.DocumentElement) {
            throw "JUnit XML file '$JunitFile' has no root element."
        }
        $rootLocalName = [string]$doc.DocumentElement.LocalName
        $isRootTestsuites = [string]::Equals($rootLocalName, 'testsuites', [System.StringComparison]::Ordinal)
        $isRootTestsuite = [string]::Equals($rootLocalName, 'testsuite', [System.StringComparison]::Ordinal)
        if (-not ($isRootTestsuites -or $isRootTestsuite)) {
            throw "Unexpected JUnit XML root element '<$rootLocalName>' in '$JunitFile' (expected exact lowercase 'testsuites' or 'testsuite')."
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
                throw "JUnit XML '$JunitFile' contains non-lowercase JUnit element '<$elLn>'."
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
                            throw "JUnit XML '$JunitFile' contains non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'."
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
                            throw "JUnit XML '$JunitFile' contains non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'."
                        }
                    }
                }
            }
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuites'][parent::*]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains nested non-root <testsuites> element(s)."
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuite'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains <testsuite> element(s) nested inside <testcase>."
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains nested <testcase> element(s) inside another <testcase>."
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][*[local-name()='skipped'] and (*[local-name()='failure'] or *[local-name()='error'] or *[local-name()='warning'])]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains <testcase> element(s) with conflicting <skipped> and <failure>/<error>/<warning> children."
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

        $selected = $doc.SelectNodes("//*[local-name()='testcase']")
        $nodes = @()
        if ($null -ne $selected) {
            $nodes = @($selected)
        }
        $passed = 0
        $failed = 0
        $errors = 0
        $skipped = 0
        $duration = 0.0
        $parts = [System.Collections.Generic.List[string]]::new()
        $outcomes = [System.Collections.Generic.List[object]]::new()

        foreach ($tc in $nodes) {
            $cls = if ($tc.Attributes['classname'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['classname'].Value)) { [string]$tc.Attributes['classname'].Value } elseif ($tc.Attributes['class'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['class'].Value)) { [string]$tc.Attributes['class'].Value } else { '' }
            $name = if ($tc.Attributes['name']) { [string]$tc.Attributes['name'].Value } else { '' }
            $t = 0.0
            if ($tc.Attributes['time']) {
                $rawTcTime = ([string]$tc.Attributes['time'].Value).Trim()
                if ($rawTcTime -ne '') {
                    $parsedTcTime = 0.0
                    if (-not ([double]::TryParse($rawTcTime, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTcTime) -and [double]::IsFinite($parsedTcTime) -and $parsedTcTime -ge 0.0)) {
                        throw "Testcase '${cls}::${name}' has invalid non-finite or negative time='$rawTcTime' attribute."
                    }
                    $t = $parsedTcTime
                }
            }
            $duration += $t
            if (-not [double]::IsFinite($duration)) {
                throw 'JUnit XML testcase durations overflowed to a non-finite sum.'
            }
            $hasFailure = @($tc.SelectNodes("*[local-name()='failure']")).Count -gt 0
            $hasError = (@($tc.SelectNodes("*[local-name()='error']")).Count -gt 0) -or (@($tc.SelectNodes("*[local-name()='warning']")).Count -gt 0)
            if ($hasFailure) {
                $failed++
            }
            if ($hasError) {
                $errors++
            }
            if ($hasFailure -and $hasError) {
                $st = 'FE'
            }
            elseif ($hasFailure) {
                $st = 'F'
            }
            elseif ($hasError) {
                $st = 'E'
            }
            elseif ($null -ne $tc.SelectSingleNode("*[local-name()='skipped']")) {
                $skipped++
                $st = 'S'
            }
            else {
                $passed++
                $st = 'P'
            }
            $parts.Add("${cls}::${name}=${st}")
            $outcomes.Add([PSCustomObject]@{
                class  = $cls
                name   = $name
                status = $st
            })
        }

        $parts.Sort([System.StringComparer]::Ordinal)
        $outcomes.Sort([System.Comparison[object]]{
            param($a, $b)
            $c = [System.StringComparer]::Ordinal.Compare([string]$a.class, [string]$b.class)
            if ($c -ne 0) { return $c }
            $c = [System.StringComparer]::Ordinal.Compare([string]$a.name, [string]$b.name)
            if ($c -ne 0) { return $c }
            return [System.StringComparer]::Ordinal.Compare([string]$a.status, [string]$b.status)
        })
        return [PSCustomObject]@{
            Total             = $nodes.Count
            Passed            = $passed
            Failed            = $failed
            Errors            = $errors
            Skipped           = $skipped
            Parts             = @($parts)
            TestOutcomes      = @($outcomes)
            Signature         = ($parts -join ';')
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
            Parts             = @()
            TestOutcomes      = @()
            Signature         = 'parse-error'
            ParseError        = $true
            ParseErrorMessage = $_.Exception.Message
        }
    }
}

function Test-QaRepeatOutcomesDeterministic {
    param(
        [Parameter(Mandatory = $false)][AllowNull()][AllowEmptyCollection()][object[]]$Runs
    )

    if ($null -eq $Runs -or $Runs.Count -eq 0) {
        return $false
    }

    $isStrictInt = {
        param($val)
        return ($null -ne $val) -and (($val -is [int]) -or ($val -is [long]))
    }

    $validateAndExtractRun = {
        param($runObj)
        if ($null -eq $runObj) {
            return $null
        }
        $reqProps = @('ExitCode', 'Total', 'Passed', 'Failed', 'Errors', 'Skipped', 'Signature', 'TestOutcomes', 'ParseError')
        foreach ($p in $reqProps) {
            if ($null -eq $runObj.PSObject.Properties[$p]) {
                return $null
            }
        }
        if (($runObj.ParseError -isnot [bool]) -or $runObj.ParseError) {
            return $null
        }
        if (
            (-not (& $isStrictInt $runObj.ExitCode)) -or
            (-not (& $isStrictInt $runObj.Total)) -or
            (-not (& $isStrictInt $runObj.Passed)) -or
            (-not (& $isStrictInt $runObj.Failed)) -or
            (-not (& $isStrictInt $runObj.Errors)) -or
            (-not (& $isStrictInt $runObj.Skipped))
        ) {
            return $null
        }
        $rTotal = [long]$runObj.Total
        $rPassed = [long]$runObj.Passed
        $rFailed = [long]$runObj.Failed
        $rErrors = [long]$runObj.Errors
        $rSkipped = [long]$runObj.Skipped
        if ($rTotal -le 0L -or $rPassed -lt 0L -or $rFailed -lt 0L -or $rErrors -lt 0L -or $rSkipped -lt 0L) {
            return $null
        }
        if (
            $null -eq $runObj.Signature -or
            ($runObj.Signature -isnot [string]) -or
            [string]::IsNullOrWhiteSpace([string]$runObj.Signature) -or
            [string]::Equals([string]$runObj.Signature, 'parse-error', [System.StringComparison]::Ordinal)
        ) {
            return $null
        }
        $rawOutcomes = $runObj.TestOutcomes
        if ($null -eq $rawOutcomes -or ($rawOutcomes -is [string])) {
            return $null
        }
        $outcomesArr = @($rawOutcomes)
        if ($outcomesArr.Count -le 0 -or [long]$outcomesArr.Count -ne $rTotal) {
            return $null
        }

        $ocPassed = 0L
        $ocFailed = 0L
        $ocErrors = 0L
        $ocSkipped = 0L
        $sigParts = [System.Collections.Generic.List[string]]::new()
        foreach ($oc in $outcomesArr) {
            if ($null -eq $oc) {
                return $null
            }
            $cProp = $oc.PSObject.Properties['class']
            $nProp = $oc.PSObject.Properties['name']
            $sProp = $oc.PSObject.Properties['status']
            if (
                $null -eq $cProp -or ($cProp.Value -isnot [string]) -or [string]::IsNullOrWhiteSpace($cProp.Value) -or
                $null -eq $nProp -or ($nProp.Value -isnot [string]) -or [string]::IsNullOrWhiteSpace($nProp.Value) -or
                $null -eq $sProp -or ($sProp.Value -isnot [string])
            ) {
                return $null
            }
            switch -Exact -CaseSensitive ($sProp.Value) {
                'P'  { $ocPassed++ }
                'F'  { $ocFailed++ }
                'E'  { $ocErrors++ }
                'FE' { $ocFailed++; $ocErrors++ }
                'S'  { $ocSkipped++ }
                default { return $null }
            }
            $sigParts.Add("$($cProp.Value)::$($nProp.Value)=$($sProp.Value)")
        }
        if ($ocPassed -ne $rPassed -or $ocFailed -ne $rFailed -or $ocErrors -ne $rErrors -or $ocSkipped -ne $rSkipped) {
            return $null
        }
        $sigParts.Sort([System.StringComparer]::Ordinal)
        $expectedSig = ($sigParts -join ';')
        if (-not [string]::Equals([string]$runObj.Signature, $expectedSig, [System.StringComparison]::Ordinal)) {
            return $null
        }
        if (($rFailed -gt 0L -or $rErrors -gt 0L) -and [long]$runObj.ExitCode -eq 0L) {
            return $null
        }
        if ($rFailed -eq 0L -and $rErrors -eq 0L -and $rSkipped -eq 0L -and [long]$runObj.ExitCode -ne 0L) {
            return $null
        }
        if ($rFailed -eq 0L -and $rErrors -eq 0L -and $rSkipped -gt 0L -and ([long]$runObj.ExitCode -ne 0L -and [long]$runObj.ExitCode -ne 1L)) {
            return $null
        }

        $hasWec = $null -ne $runObj.PSObject.Properties['WorkerExitCodes']
        $wecArr = $null
        if ($hasWec) {
            $rawWec = $runObj.WorkerExitCodes
            if ($null -eq $rawWec -or ($rawWec -is [string])) {
                return $null
            }
            $wecArr = @($rawWec)
            if ($wecArr.Count -eq 0) {
                return $null
            }
            $anyWorkerNonZero = $false
            foreach ($code in $wecArr) {
                if (-not (& $isStrictInt $code)) {
                    return $null
                }
                if ([long]$code -ne 0L) {
                    $anyWorkerNonZero = $true
                }
                if ($rFailed -eq 0L -and $rErrors -eq 0L -and $rSkipped -gt 0L -and ([long]$code -ne 0L -and [long]$code -ne 1L)) {
                    return $null
                }
            }
            if (([long]$runObj.ExitCode -eq 0L) -eq $anyWorkerNonZero) {
                return $null
            }
        }

        return [PSCustomObject]@{
            ExitCode        = [long]$runObj.ExitCode
            Total           = $rTotal
            Passed          = $rPassed
            Failed          = $rFailed
            Errors          = $rErrors
            Skipped         = $rSkipped
            Signature       = [string]$runObj.Signature
            TestOutcomes    = $outcomesArr
            HasWorkerCodes  = $hasWec
            WorkerExitCodes = $wecArr
        }
    }

    $base = & $validateAndExtractRun $Runs[0]
    if ($null -eq $base) {
        return $false
    }
    if ($Runs.Count -eq 1) {
        return $true
    }

    for ($i = 1; $i -lt $Runs.Count; $i++) {
        $cur = & $validateAndExtractRun $Runs[$i]
        if ($null -eq $cur) {
            return $false
        }
        if (
            ($cur.ExitCode -ne $base.ExitCode) -or
            ($cur.Total -ne $base.Total) -or
            ($cur.Passed -ne $base.Passed) -or
            ($cur.Failed -ne $base.Failed) -or
            ($cur.Errors -ne $base.Errors) -or
            ($cur.Skipped -ne $base.Skipped) -or
            (-not [string]::Equals($cur.Signature, $base.Signature, [System.StringComparison]::Ordinal))
        ) {
            return $false
        }

        if ($base.HasWorkerCodes -ne $cur.HasWorkerCodes) {
            return $false
        }
        if ($base.HasWorkerCodes) {
            if ($base.WorkerExitCodes.Count -ne $cur.WorkerExitCodes.Count) {
                return $false
            }
            for ($w = 0; $w -lt $base.WorkerExitCodes.Count; $w++) {
                if ([long]$base.WorkerExitCodes[$w] -ne [long]$cur.WorkerExitCodes[$w]) {
                    return $false
                }
            }
        }

        if ($base.TestOutcomes.Count -ne $cur.TestOutcomes.Count) {
            return $false
        }
        for ($j = 0; $j -lt $base.TestOutcomes.Count; $j++) {
            $bo = $base.TestOutcomes[$j]
            $co = $cur.TestOutcomes[$j]
            if (
                (-not [string]::Equals([string]$bo.class, [string]$co.class, [System.StringComparison]::Ordinal)) -or
                (-not [string]::Equals([string]$bo.name, [string]$co.name, [System.StringComparison]::Ordinal)) -or
                (-not [string]::Equals([string]$bo.status, [string]$co.status, [System.StringComparison]::Ordinal))
            ) {
                return $false
            }
        }
    }

    return $true
}

function Invoke-QaHttpProbe {
    param(
        [string]$Url,
        [int[]]$ExpectedStatusCodes,
        [hashtable]$Headers = @{},
        [string]$Name = '',
        [scriptblock]$BodyValidator = $null
    )

    $handler = $null
    $client = $null
    $req = $null
    $resp = $null
    try {
        $uri = [System.Uri]::new($Url)
        $handler = [System.Net.Http.HttpClientHandler]::new()
        $handler.AllowAutoRedirect = $false
        $handler.UseCookies = $false
        if ($uri.IsLoopback) {
            $handler.UseProxy = $false
        }
        $client = [System.Net.Http.HttpClient]::new($handler)
        $client.Timeout = [TimeSpan]::FromSeconds(15)
        $req = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::Get, $uri)
        foreach ($k in $Headers.Keys) {
            $req.Headers.TryAddWithoutValidation($k, [string]$Headers[$k]) | Out-Null
        }
        $resp = $client.SendAsync($req).GetAwaiter().GetResult()
        $code = [int]$resp.StatusCode
        $contentType = if ($null -ne $resp.Content -and $null -ne $resp.Content.Headers.ContentType) {
            [string]$resp.Content.Headers.ContentType.MediaType
        }
        else {
            ''
        }
        $body = $resp.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        $statusOk = $ExpectedStatusCodes -contains $code
        $bodyError = ''
        if ($statusOk -and $null -ne $BodyValidator) {
            $validationResult = & $BodyValidator $body $contentType
            if (-not [string]::IsNullOrWhiteSpace([string]$validationResult)) {
                $bodyError = [string]$validationResult
            }
        }
        $ok = $statusOk -and [string]::IsNullOrWhiteSpace($bodyError)

        $probeSecretsVar = Get-Variable -Scope Script -Name 'qaRedactionSecrets' -ErrorAction SilentlyContinue
        $probeSecrets = if ($null -ne $probeSecretsVar -and $null -ne $probeSecretsVar.Value) { @($probeSecretsVar.Value) } else { @() }
        $safeBodyFull = Protect-QaSecretText -Text $body -Secrets $probeSecrets
        $safeBodySample = if ($safeBodyFull.Length -gt 300) { $safeBodyFull.Substring(0, 300) } else { $safeBodyFull }
        $safeBodyError = Protect-QaSecretText -Text $bodyError -Secrets $probeSecrets

        return [PSCustomObject]@{
            name        = $Name
            url         = (Protect-QaSecretText -Text $Url -Secrets $probeSecrets)
            statusCode  = $code
            expected    = ($ExpectedStatusCodes -join '/')
            contentType = $contentType
            ok          = $ok
            bodyError   = $safeBodyError
            bodySample  = $safeBodySample
        }
    }
    finally {
        if ($null -ne $resp) {
            $resp.Dispose()
        }
        if ($null -ne $req) {
            $req.Dispose()
        }
        if ($null -ne $client) {
            $client.Dispose()
        }
        if ($null -ne $handler) {
            $handler.Dispose()
        }
    }
}

$needsDb = (-not $SkipInstallSmoke) -or ($Suite -ne 'unit')

$pipelineStopwatch = [System.Diagnostics.Stopwatch]::StartNew()
$mariaDbHandle = $null
$dbReady = $false
$phpServerProc = $null
$phpServerPid = $null
$srvStdout = ''
$srvStderr = ''
$artifactDir = ''
$junitFiles = [System.Collections.Generic.List[string]]::new()
$failedLogSnapshots = [System.Collections.Generic.List[string]]::new()
$activeWorkerProcs = [System.Collections.Generic.List[object]]::new()
$usedWorkerDbs = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
$usedWorkerInstallDirs = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
$usedWorkerTempDirs = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
$snapshottedLogSources = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
$workerExtraArtifactFiles = [System.Collections.Generic.List[string]]::new()
$usedDefaultTestDb = $false
$pipelineFailed = $false
$failureReason = ''
$phpVersion = 'n/a'
$mariaDbVersion = 'n/a'
$toolchain = $null

$envKeysToSave = @(
    'PATH',
    'TEMP',
    'TMP',
    'TMPDIR',
    'TEST_DATABASE_PLATFORM',
    'TEST_DATABASE_CHARSET',
    'TEST_DATABASE_HOST',
    'TEST_DATABASE_PORT',
    'TEST_DATABASE_NAME',
    'TEST_DATABASE_USER',
    'TEST_DATABASE_PASSWORD',
    'TEST_INSTALL_PATH',
    'TEST_CONFIG_PATH',
    'TEST_DISABLE_CLEAN_SNAPSHOT',
    'ESPO_QA_DB_PASSWORD',
    'ESPO_QA_ADMIN_PASSWORD',
    'MYSQL_PWD'
)
$savedEnv = @{}
foreach ($k in $envKeysToSave) {
    $savedEnv[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
}

$requestedModules = [System.Collections.Generic.List[string]]::new()
foreach ($rawMod in @($Module)) {
    if ([string]::IsNullOrWhiteSpace($rawMod)) {
        continue
    }
    foreach ($tok in ($rawMod -split ',')) {
        $trimmed = $tok.Trim()
        if (-not [string]::IsNullOrWhiteSpace($trimmed)) {
            $requestedModules.Add($trimmed)
        }
    }
}

$resolvedModules = [System.Collections.Generic.List[string]]::new()
if ($requestedModules.Count -gt 0) {
    if ($Suite -notin @('all', 'integration')) {
        throw "-Module can only be used with -Suite integration or -Suite all (got -Suite '$Suite')."
    }
    $integrationEspoRoot = Join-Path $repoRoot 'tests\integration\Espo'
    $availableModuleMap = @{}
    foreach ($dir in @(Get-ChildItem -LiteralPath $integrationEspoRoot -Directory -ErrorAction Stop | Sort-Object Name)) {
        $availableModuleMap[$dir.Name.ToLowerInvariant()] = $dir.Name
    }
    $seenMods = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($reqMod in $requestedModules) {
        if ($reqMod -notmatch '^[A-Za-z0-9_-]+$') {
            throw "Invalid -Module name '$reqMod'. Must match an integration module directory under tests/integration/Espo/."
        }
        $key = $reqMod.ToLowerInvariant()
        if (-not $availableModuleMap.ContainsKey($key)) {
            $availList = (@($availableModuleMap.Values) | Sort-Object) -join ', '
            throw "Unknown integration module '$reqMod'. Available modules: $availList"
        }
        $canonicalMod = $availableModuleMap[$key]
        if ($seenMods.Add($canonicalMod)) {
            $resolvedModules.Add($canonicalMod)
        }
    }
}

$commandSummary = "pwsh -File scripts/qa/run-regression.ps1 -Suite $Suite"
if ($resolvedModules.Count -gt 0) { $commandSummary += " -Module $($resolvedModules -join ',')" }
if (-not [string]::IsNullOrWhiteSpace($Filter)) { $commandSummary += " -Filter $Filter" }
if ($Workers -gt 1) { $commandSummary += " -Workers $Workers" }
if (-not [string]::IsNullOrWhiteSpace($TimingBaselineJunit)) { $commandSummary += " -TimingBaselineJunit $TimingBaselineJunit" }
if ($Repeat -gt 1) { $commandSummary += " -Repeat $Repeat" }
if ($SkipInstallSmoke) { $commandSummary += ' -SkipInstallSmoke' }
if ($UseExistingDb) { $commandSummary += ' -UseExistingDb' }
if ($SkipBuild) { $commandSummary += ' -SkipBuild' }

$smokeDir = ''
$smokeDirCreated = $false
$liveBuildLock = $null
$mariaDbAttempted = $false
$mariaDbAttemptedAtUtc = $null

$resolveMariaDbDiagLogs = {
    $mariaErrPath = ''
    $mariaExtraFiles = [System.Collections.Generic.List[string]]::new()
    if ($null -ne $mariaDbHandle -and -not [string]::IsNullOrWhiteSpace([string]$mariaDbHandle.ErrorLog)) {
        $mariaErrPath = [string]$mariaDbHandle.ErrorLog
    }
    elseif ($mariaDbAttempted) {
        $fallbackErr = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$DbPort-error.log"
        if (Test-Path -LiteralPath $fallbackErr -PathType Leaf) {
            $errItem = Get-Item -LiteralPath $fallbackErr -ErrorAction SilentlyContinue
            if ($null -ne $errItem -and ($null -eq $mariaDbAttemptedAtUtc -or $errItem.LastWriteTimeUtc -ge $mariaDbAttemptedAtUtc.AddSeconds(-2))) {
                $mariaErrPath = $fallbackErr
            }
        }
        foreach ($diagCandidate in @(
            (Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$DbPort-stderr.log"),
            (Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$DbPort-init.log")
        )) {
            if (Test-Path -LiteralPath $diagCandidate -PathType Leaf) {
                $diagItem = Get-Item -LiteralPath $diagCandidate -ErrorAction SilentlyContinue
                if ($null -ne $diagItem -and ($null -eq $mariaDbAttemptedAtUtc -or $diagItem.LastWriteTimeUtc -ge $mariaDbAttemptedAtUtc.AddSeconds(-2))) {
                    $mariaExtraFiles.Add($diagCandidate)
                }
            }
        }
    }
    return [PSCustomObject]@{
        ErrorLog   = $mariaErrPath
        ExtraFiles = @($mariaExtraFiles)
    }
}

try {
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
    Write-QaLog "Starting EspoCRM QA regression pipeline (RunId=$runId, Suite=$Suite, Workers=$Workers, Repeat=$Repeat)" 'Cyan'

    # Acquire cross-process live-build lock & unconditionally recover any leftover HEAD backup (even with -SkipBuild)
    $espoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
    $liveBuildLock = Enter-QaLiveBuildLock -RepoRoot $repoRoot -EspoVersion $espoVersion -CallerName 'run-regression.ps1' -RunId $runId
    $recovery = Restore-QaInterruptedHeadBackup -RepoRoot $repoRoot -EspoVersion $espoVersion
    if ($recovery.Recovered) {
        Write-QaLog "[RECOVERY] Restored interrupted HEAD backup '$($recovery.RestoredFrom)' into build/EspoCRM-$espoVersion." 'Yellow'
    }
    if ($recovery.RemovedBackups.Count -gt 0) {
        Write-QaLog "[RECOVERY] Removed $($recovery.RemovedBackups.Count) stale/incomplete leftover backup(s): $($recovery.RemovedBackups -join ', ')" 'Yellow'
    }

    # Compute active suite targets & exact required DB schemas up front (single source of truth for Step 1, Step 3, and Step 6)
    $slowSuitePaths = @(
        'tests/integration/Espo/Upgrade',
        'tests/integration/Espo/Core/Utils/Database/FulltextIndex',
        'tests/integration/Espo/Core/Utils/Database/Fields',
        'tests/integration/Espo/Tools/FieldManager',
        'tests/integration/Espo/GlobalSearch',
        'tests/integration/Espo/Account',
        'tests/integration/Espo/User/AclTest.php',
        'tests/integration/Espo/Core/Formula/FormulaTest.php',
        'tests/integration/Espo/Record/FieldValidationTest.php',
        'tests/integration/Espo/Record/LinkTest.php'
    )

function Resolve-QaSuiteTargets {
    param(
        [Parameter(Mandatory = $true)][string]$Suite,
        [AllowEmptyCollection()][string[]]$ResolvedModules = @(),
        [AllowEmptyCollection()][string[]]$SlowSuitePaths = @()
    )

    $modList = @($ResolvedModules | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
    [string[]]$integrationTargetPaths = if ($modList.Count -gt 0) {
        @($modList | ForEach-Object { "tests/integration/Espo/$_" })
    }
    else {
        @('tests/integration')
    }
    $integrationSuiteName = if ($modList.Count -gt 0 -and $modList.Count -le 3) {
        'integration-' + ((@($modList | ForEach-Object { $_.ToLowerInvariant() })) -join '-')
    }
    elseif ($modList.Count -gt 3) {
        "integration-modules-$($modList.Count)"
    }
    else {
        'integration'
    }
    [string[]]$slowPaths = @($SlowSuitePaths)

    switch ($Suite) {
        'unit'          { return @(@{ Name = 'unit'; Paths = [string[]]@('tests/unit'); NeedsDb = $false; CanShard = $false }) }
        'qa-regression' { return @(@{ Name = 'qa-regression'; Paths = [string[]]@('tests/integration/Espo/QaRegression'); NeedsDb = $true; CanShard = $true }) }
        'integration'   { return @(@{ Name = $integrationSuiteName; Paths = [string[]]@($integrationTargetPaths); NeedsDb = $true; CanShard = $true }) }
        'fast'          {
            return @(
                @{ Name = 'unit'; Paths = [string[]]@('tests/unit'); NeedsDb = $false; CanShard = $false },
                @{ Name = 'qa-regression'; Paths = [string[]]@('tests/integration/Espo/QaRegression'); NeedsDb = $true; CanShard = $true }
            )
        }
        'slow'          { return @(@{ Name = 'slow'; Paths = [string[]]@($slowPaths); NeedsDb = $true; CanShard = $true }) }
        'all'           {
            return @(
                @{ Name = 'unit'; Paths = [string[]]@('tests/unit'); NeedsDb = $false; CanShard = $false },
                @{ Name = $integrationSuiteName; Paths = [string[]]@($integrationTargetPaths); NeedsDb = $true; CanShard = $true }
            )
        }
        default         { throw "Unsupported suite '$Suite'." }
    }
}

function Clear-QaSingleWorkerNonDbEnv {
    Remove-Item Env:TEST_INSTALL_PATH -ErrorAction SilentlyContinue
    Remove-Item Env:TEST_CONFIG_PATH -ErrorAction SilentlyContinue
    Remove-Item Env:TEST_DISABLE_CLEAN_SNAPSHOT -ErrorAction SilentlyContinue
}

    $suiteTargets = @(Resolve-QaSuiteTargets -Suite $Suite -ResolvedModules @($resolvedModules) -SlowSuitePaths $slowSuitePaths)

    $requiredDbSchemaList = [System.Collections.Generic.List[string]]::new()
    $seenRequiredDbSchemas = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $addRequiredDbSchema = {
        param([string]$SchemaName)
        if (-not [string]::IsNullOrWhiteSpace($SchemaName) -and $seenRequiredDbSchemas.Add($SchemaName)) {
            $requiredDbSchemaList.Add($SchemaName)
        }
    }
    foreach ($st in $suiteTargets) {
        if (-not $st.NeedsDb) { continue }
        $willShard = $false
        if ($st.CanShard -and $Workers -gt 1 -and [string]::IsNullOrWhiteSpace($Filter)) {
            $existingTargetPaths = @($st.Paths | Where-Object { Test-Path -LiteralPath (Join-Path $repoRoot $_) })
            if ($existingTargetPaths.Count -gt 0) {
                $discoveredForSchemas = @(Get-QaDiscoveredTestFiles -RepoRoot $repoRoot -TargetPaths $existingTargetPaths)
                if ($discoveredForSchemas.Count -ge 2) {
                    $willShard = $true
                }
            }
        }
        if ($willShard) {
            for ($wIdx = 1; $wIdx -le $Workers; $wIdx++) {
                & $addRequiredDbSchema "${TestDbName}_w${wIdx}"
            }
        }
        else {
            & $addRequiredDbSchema $TestDbName
        }
    }
    if (-not $SkipInstallSmoke) {
        & $addRequiredDbSchema $InstallDbName
    }
    $requiredDbSchemas = @($requiredDbSchemaList)

    # 1. Environment self-check
    Write-QaLog 'Step 1/7: Running environment self-check (check-env.ps1)...' 'Cyan'
    $toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -ComposerBin $ComposerBin -MariaDbBinDir $MariaDbBinDir

    try {
        $preflight = Assert-QaEnvironmentPreflight `
            -ScriptDir $PSScriptRoot `
            -NeedsDb $needsDb `
            -CheckLiveDb:($UseExistingDb -and $needsDb) `
            -RequiredDbNames @($requiredDbSchemas) `
            -RequireComposer $true `
            -DbHost $DbHost `
            -DbPort $DbPort `
            -DbUser $DbUser `
            -DbPassword $DbPassword `
            -HttpPort $HttpPort `
            -PhpBin $PhpBin `
            -ComposerBin $ComposerBin `
            -MariaDbBinDir $MariaDbBinDir
    }
    catch {
        Write-QaLog $_.Exception.Message 'Red'
        $pipelineFailed = $true
        $failureReason = 'Environment self-check failed.'
        throw $failureReason
    }

    $phpVersion = $preflight.PhpVersion
    if ($preflight.ExitCode -ne 0 -and -not $needsDb) {
        Write-QaLog 'Non-blocking database warnings ignored because -Suite unit -SkipInstallSmoke does not require MariaDB.' 'Yellow'
    }
    else {
        Write-QaLog "Environment self-check passed (PHP=$phpVersion)." 'Green'
    }

    # 2. Ensure vendor/autoload.php
    Write-QaLog 'Step 2/7: Verifying Composer dependencies (vendor/autoload.php)...' 'Cyan'
    $vendorAutoload = Join-Path $repoRoot 'vendor\autoload.php'
    $phpunitBin = Join-Path $repoRoot 'vendor\bin\phpunit'
    if (-not (Test-Path -LiteralPath $vendorAutoload -PathType Leaf) -or -not (Test-Path -LiteralPath $phpunitBin -PathType Leaf)) {
        Write-QaLog 'vendor/ missing — running composer install --no-interaction...' 'Yellow'
        Invoke-QaComposer -Toolchain $toolchain -WorkingDirectory $repoRoot -Arguments @('install', '--no-interaction', '--prefer-dist')
    }
    if (-not (Test-Path -LiteralPath $vendorAutoload -PathType Leaf) -or -not (Test-Path -LiteralPath $phpunitBin -PathType Leaf)) {
        throw 'vendor/autoload.php or vendor/bin/phpunit still missing after composer install.'
    }
    Write-QaLog 'Composer dependencies ready.' 'Green'

    # 3. Start isolated MariaDB (if needed)
    if ($needsDb) {
        Write-QaLog "Step 3/7: Preparing isolated QA MariaDB (${DbHost}:$DbPort)..." 'Cyan'
        if ($UseExistingDb) {
            $ping = Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT 1;' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw
            if ((@($ping) -join '').Trim() -ne '1') {
                throw "Existing DB check failed on ${DbHost}:$DbPort."
            }
            $dbReq = Assert-QaDbRequirements -Toolchain $toolchain -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -RequiredSchemas @($requiredDbSchemas)
            Write-QaLog "Using existing MariaDB on ${DbHost}:$DbPort (version=$($dbReq.Version), time_zone=$($dbReq.SessionTimeZone), charset=$($dbReq.CharacterSetServer), maxPacket=$($dbReq.MaxAllowedPacket), InnoDB=$($dbReq.InnoDbSupport))." 'Green'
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
            Write-QaLog "Started isolated QA MariaDB (PID=$($mariaDbHandle.Pid), 127.0.0.1:$DbPort, datadir=$($mariaDbHandle.DataDir), perfTuning=$($mariaDbHandle.PerfTuningEnabled))." 'Green'
        }

        $verRows = Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT VERSION();' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw
        $mariaDbVersion = (@($verRows) -join '').Trim()
        $dbReady = $true
        Write-QaLog "Connected database version: $mariaDbVersion" 'Green'
    }
    else {
        Write-QaLog 'Step 3/7: Skipping MariaDB startup (unit-only run with -SkipInstallSmoke).' 'DarkGray'
    }

    # 4. Assemble clean build/EspoCRM-<version>
    $packageDir = ''
    if ($needsDb) {
        $expectedPackageDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
        if ($SkipBuild) {
            if (-not (Test-Path -LiteralPath $expectedPackageDir -PathType Container)) {
                throw "Build package not found at '$expectedPackageDir' and -SkipBuild was specified. Omit -SkipBuild to assemble build/EspoCRM-$espoVersion."
            }
            $packageDir = (Resolve-Path -LiteralPath $expectedPackageDir).Path
            Write-QaLog "Step 4/7: Reusing existing build package at $packageDir (-SkipBuild)." 'Yellow'
        }
        elseif ((Test-Path -LiteralPath $expectedPackageDir -PathType Container) -and -not (Test-QaBuildPackageStale -RepoRootPath $repoRoot -PackageDirPath $expectedPackageDir)) {
            $packageDir = (Resolve-Path -LiteralPath $expectedPackageDir).Path
            Write-QaLog "Step 4/7: Reusing up-to-date build package at $packageDir (manifest & source freshness verified)." 'Green'
        }
        else {
            Write-QaLog "Step 4/7: Assembling clean build/EspoCRM-$espoVersion (pure PowerShell, zero Grunt)..." 'Cyan'
            $packageDir = Build-QaEspoPackage -RepoRoot $repoRoot -Force
            Write-QaLog "Assembled package: $packageDir" 'Green'
        }

        Assert-QaBuildPackageIntegrity -PackageDir $packageDir -RejectOverlay
    }
    else {
        Write-QaLog 'Step 4/7: Skipping build assembly (unit-only run).' 'DarkGray'
    }

    # 5. Fresh install + HTTP smoke (unless -SkipInstallSmoke)
    if (-not $SkipInstallSmoke) {
        $smokeDir = "$($defaults.InstallSmokeDir)-p$PID-$runId"
        Write-QaLog "Step 5/7: Running fresh install smoke (DB=$InstallDbName, dir=$smokeDir)..." 'Cyan'
        if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 400) {
            throw "Cannot start QA HTTP smoke server: 127.0.0.1:$HttpPort is already in use (aborting before modifying database '$InstallDbName' or smoke dir '$smokeDir')."
        }

        Reset-QaDatabase -Toolchain $toolchain -DatabaseName $InstallDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword

        $smokeDirCreated = $true
        if (Test-Path -LiteralPath $smokeDir) {
            Remove-QaDirectorySafe -Path $smokeDir
        }
        Invoke-QaRobocopy -SourceDir $packageDir -DestinationDir $smokeDir -Mirror

        $smokeAdminUser = 'admin'
        $smokeAdminPass = 'QaAdmin123!'
        if (-not $script:qaRedactionSecrets.Contains($smokeAdminPass)) {
            [void]$script:qaRedactionSecrets.Add($smokeAdminPass)
        }
        $siteUrl = "http://127.0.0.1:$HttpPort"

        $installScript = Join-Path $PSScriptRoot 'install-app.php'
        $installTmpDir = Join-Path $runDir 'install-tmp'
        New-Item -ItemType Directory -Path $installTmpDir -Force | Out-Null
        $null = $usedWorkerTempDirs.Add($installTmpDir)
        $installResult = Invoke-QaInstallerWithEnvCleanup `
            -PhpBin $toolchain.PhpBin `
            -InstallScript $installScript `
            -InstallerArgs @(
                "--target-dir=$smokeDir",
                "--db-host=$DbHost",
                "--db-port=$DbPort",
                "--db-name=$InstallDbName",
                "--db-user=$DbUser",
                "--site-url=$siteUrl",
                "--admin-user=$smokeAdminUser",
                '--timezone=UTC'
            ) `
            -DbPassword $DbPassword `
            -AdminPassword $smokeAdminPass `
            -TempDir $installTmpDir
        $installRaw = @($installResult.Output)
        $installExit = [int]$installResult.ExitCode

        $installStdout = (@($installRaw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $installStderr = (@($installRaw | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $installOutRaw = (@($installStdout, $installStderr) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n"
        $installOutSafe = Protect-QaSecretText -Text $installOutRaw -Secrets @($script:qaRedactionSecrets)
        Add-Content -LiteralPath $consoleLogPath -Value $installOutSafe -Encoding UTF8

        $installResult = ConvertFrom-QaInstallAppOutput -StdoutText $installStdout -StderrText $installStderr -ExitCode $installExit -SafeDetailText $installOutSafe -ExpectedVersion $espoVersion

        Write-QaLog "Fresh install succeeded (version=$($installResult.version), adminUserId=$($installResult.adminUserId), elapsed=$($installResult.elapsedMs)ms)." 'Green'

        # Briefly launch PHP built-in server, probe HTTP endpoints, then stop immediately!
        $httpProbes = [System.Collections.Generic.List[object]]::new()
        $publicDir = Join-Path $smokeDir 'public'
        $routerPhp = Join-Path $PSScriptRoot 'router.php'
        $srvStdout = Join-Path $runDir 'php-server-stdout.log'
        $srvStderr = Join-Path $runDir 'php-server-stderr.log'

        if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 400) {
            throw "Cannot start QA HTTP smoke server: 127.0.0.1:$HttpPort is already in use."
        }

        try {
            $phpSrvTmpDir = Join-Path $runDir 'php-srv-tmp'
            New-Item -ItemType Directory -Path $phpSrvTmpDir -Force | Out-Null
            $null = $usedWorkerTempDirs.Add($phpSrvTmpDir)
            $phpServerArgs = @(Get-QaPhpServerArgs -HttpPort $HttpPort -PublicDir $publicDir -RouterPhp $routerPhp -TempDir $phpSrvTmpDir)
            $savedSrvTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
            $savedSrvTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
            $savedSrvTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
            try {
                $env:TEMP = $phpSrvTmpDir
                $env:TMP = $phpSrvTmpDir
                $env:TMPDIR = $phpSrvTmpDir
                $phpServerProc = Start-Process `
                    -FilePath $toolchain.PhpBin `
                    -ArgumentList (Format-QaProcessArgumentList -Arguments $phpServerArgs) `
                    -WorkingDirectory $smokeDir `
                    -PassThru `
                    -WindowStyle Hidden `
                    -RedirectStandardOutput $srvStdout `
                    -RedirectStandardError $srvStderr
                $phpServerPid = $phpServerProc.Id
            }
            finally {
                if ($null -eq $savedSrvTemp) { Remove-Item Env:TEMP -ErrorAction SilentlyContinue } else { $env:TEMP = $savedSrvTemp }
                if ($null -eq $savedSrvTmp) { Remove-Item Env:TMP -ErrorAction SilentlyContinue } else { $env:TMP = $savedSrvTmp }
                if ($null -eq $savedSrvTmpDir) { Remove-Item Env:TMPDIR -ErrorAction SilentlyContinue } else { $env:TMPDIR = $savedSrvTmpDir }
            }

            $httpDeadline = [DateTime]::UtcNow.AddSeconds(10)
            while ([DateTime]::UtcNow -lt $httpDeadline) {
                if ($phpServerProc.get_HasExited()) {
                    try { $null = $phpServerProc.WaitForExit(2000) } catch {}
                    $errDetail = Protect-QaSecretText -Text (Get-QaLogTailSafe -Path $srvStderr -TailLines 80) -Secrets @($script:qaRedactionSecrets)
                    throw "PHP smoke server exited early (code $($phpServerProc.ExitCode)): $errDetail"
                }
                if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 250) {
                    break
                }
                Start-Sleep -Milliseconds 150
            }

            if (-not (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 400)) {
                $timeoutErrDetail = Protect-QaSecretText -Text (Get-QaLogTailSafe -Path $srvStderr -TailLines 80) -Secrets @($script:qaRedactionSecrets)
                $timeoutSuffix = if ([string]::IsNullOrWhiteSpace($timeoutErrDetail)) { '' } else { " Stderr tail: $timeoutErrDetail" }
                throw "Timed out waiting for PHP built-in server on 127.0.0.1:$HttpPort.$timeoutSuffix"
            }

            $probeRoot = Invoke-QaHttpProbe -Url "$siteUrl/" -ExpectedStatusCodes @(200) -Name 'root' -BodyValidator {
                param($body, $ct)
                if ([string]::IsNullOrWhiteSpace($body)) { return 'Empty HTML body on /.' }
                if ($body -match '(?i)\b(Fatal error|Parse error|Uncaught\s+\w*Error|Uncaught\s+\w*Exception)\b') {
                    return 'PHP fatal/error output detected in / response body.'
                }
                if ($body -notmatch '(?i)espo') {
                    return 'EspoCRM HTML shell marker missing from / response body.'
                }
                if ($body -match '(?i)window\.location\.href\s*=\s*[''"]install/') {
                    return 'Root / redirected to installer instead of installed EspoCRM app.'
                }
                return ''
            }
            $httpProbes.Add($probeRoot)
            Write-QaLog "HTTP probe GET / -> $($probeRoot.statusCode) (expected 200$(if (-not [string]::IsNullOrWhiteSpace($probeRoot.bodyError)) { "; BODY ERROR: $($probeRoot.bodyError)" }))" $(if ($probeRoot.ok) { 'Green' } else { 'Red' })

            $probeApiUnauth = Invoke-QaHttpProbe -Url "$siteUrl/api/v1/App/user" -ExpectedStatusCodes @(401) -Name 'unauth' -BodyValidator {
                param($body, $ct)
                if ($body -match '"userName"\s*:' -or $body -match '"token"\s*:') {
                    return 'Unauthenticated 401 response unexpectedly leaked userName/token fields.'
                }
                return ''
            }
            $httpProbes.Add($probeApiUnauth)
            Write-QaLog "HTTP probe GET /api/v1/App/user (unauth) -> $($probeApiUnauth.statusCode) (expected 401$(if (-not [string]::IsNullOrWhiteSpace($probeApiUnauth.bodyError)) { "; BODY ERROR: $($probeApiUnauth.bodyError)" }))" $(if ($probeApiUnauth.ok) { 'Green' } else { 'Red' })

            $basicToken = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes("${smokeAdminUser}:${smokeAdminPass}"))
            if (-not $script:qaRedactionSecrets.Contains($basicToken)) {
                [void]$script:qaRedactionSecrets.Add($basicToken)
            }
            $expectedAdminUser = $smokeAdminUser
            $probeApiAuth = Invoke-QaHttpProbe -Url "$siteUrl/api/v1/App/user" -ExpectedStatusCodes @(200) -Name 'admin auth' -Headers @{
                'Authorization'      = "Basic $basicToken"
                'Espo-Authorization' = $basicToken
            } -BodyValidator {
                param($body, $ct)
                if ([string]::IsNullOrWhiteSpace($body)) { return 'Empty JSON body on authenticated /api/v1/App/user.' }
                try {
                    $parsed = $body | ConvertFrom-Json
                }
                catch {
                    return "Invalid JSON on authenticated /api/v1/App/user: $($_.Exception.Message)"
                }
                if ($null -eq $parsed -or $parsed -isnot [PSCustomObject]) {
                    return 'Authenticated /api/v1/App/user did not return a JSON object.'
                }
                if ($parsed.PSObject.Properties['token'] -and -not [string]::IsNullOrWhiteSpace([string]$parsed.token)) {
                    $liveAuthToken = [string]$parsed.token
                    if (-not $script:qaRedactionSecrets.Contains($liveAuthToken)) {
                        [void]$script:qaRedactionSecrets.Add($liveAuthToken)
                    }
                }
                if (
                    -not $parsed.PSObject.Properties['user'] -or
                    $null -eq $parsed.user -or
                    $parsed.user -isnot [PSCustomObject] -or
                    -not $parsed.user.PSObject.Properties['userName'] -or
                    [string]$parsed.user.userName -ne $expectedAdminUser
                ) {
                    return "Authenticated /api/v1/App/user did not return expected user.userName='$expectedAdminUser'."
                }
                if (-not $parsed.PSObject.Properties['token'] -or [string]::IsNullOrWhiteSpace([string]$parsed.token)) {
                    return 'Authenticated /api/v1/App/user missing non-empty auth token.'
                }
                return ''
            }
            $httpProbes.Add($probeApiAuth)
            Write-QaLog "HTTP probe GET /api/v1/App/user (admin auth) -> $($probeApiAuth.statusCode) (expected 200$(if (-not [string]::IsNullOrWhiteSpace($probeApiAuth.bodyError)) { "; BODY ERROR: $($probeApiAuth.bodyError)" }))" $(if ($probeApiAuth.ok) { 'Green' } else { 'Red' })

            $failedProbes = @($httpProbes | Where-Object { -not $_.ok })
            $smokeSummary = [ordered]@{
                installed   = $installResult.installed
                version     = $installResult.version
                adminUserId = $installResult.adminUserId
                elapsedMs   = $installResult.elapsedMs
                siteUrl     = $siteUrl
                httpProbes  = @($httpProbes)
            }
            $safeSmokeSummary = Protect-QaObjectSecrets -InputObject $smokeSummary -Secrets @($script:qaRedactionSecrets)
            [System.IO.File]::WriteAllText($installSmokeJsonPath, ($safeSmokeSummary | ConvertTo-Json -Depth 6), [System.Text.UTF8Encoding]::new($false))

            if ($failedProbes.Count -gt 0) {
                $detail = ($failedProbes | ForEach-Object { "$($_.url): got $($_.statusCode), expected $($_.expected)$(if (-not [string]::IsNullOrWhiteSpace($_.bodyError)) { " [$($_.bodyError)]" })" }) -join '; '
                throw "HTTP smoke probe failed: $detail"
            }
        }
        finally {
            if ($null -ne $phpServerProc -or $null -ne $phpServerPid) {
                try {
                    $stoppedSrv = Stop-QaPhpServer -Process $phpServerProc -CachedPid $phpServerPid -WaitTimeoutMs 3000
                    if ($stoppedSrv) {
                        Write-QaLog "Stopped temporary PHP smoke server (PID=$phpServerPid)." 'DarkGray'
                    }
                }
                catch {
                    Write-Host "[WARN] Could not stop temporary PHP smoke server cleanly: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
                }
                finally {
                    $phpServerProc = $null
                    $phpServerPid = $null
                }
            }
        }
    }
    else {
        Write-QaLog 'Step 5/7: Skipping fresh install & HTTP smoke (-SkipInstallSmoke).' 'DarkGray'
    }

    # 6. Run PHPUnit suites (1 worker sequential or 2 workers LPT-balanced parallel, with -Repeat determinism verification)
    Write-QaLog "Step 6/7: Executing PHPUnit suite '$Suite' (Workers=$Workers, Repeat=$Repeat)..." 'Cyan'

    foreach ($st in $suiteTargets) {
        foreach ($relTargetPath in @($st.Paths)) {
            $fullSuitePath = Join-Path $repoRoot $relTargetPath
            if (-not (Test-Path -LiteralPath $fullSuitePath)) {
                throw "Suite target path '$relTargetPath' does not exist yet at '$fullSuitePath'."
            }
        }
    }

    # Integration PHPUnit runs rely strictly on per-run TEST_CONFIG_PATH; never touch repo-root tests/integration/config.php.
    # Tester.php handles Windows resets natively via robocopy.exe /MIR /MT:8 with pure-PHP FileManager fallback
    $extraPhpArgs = [System.Collections.Generic.List[string]]::new()
    foreach ($ea in @(Get-QaPhpDisableShellExecArgs -Toolchain $toolchain)) {
        if (-not [string]::IsNullOrWhiteSpace($ea)) {
            $extraPhpArgs.Add($ea)
        }
    }

    $env:TEST_DATABASE_PLATFORM = 'Mysql'
    $env:TEST_DATABASE_CHARSET = 'utf8mb4'
    $env:TEST_DATABASE_HOST = $DbHost
    $env:TEST_DATABASE_PORT = "$DbPort"
    $env:TEST_DATABASE_NAME = $TestDbName
    $env:TEST_DATABASE_USER = $DbUser
    $env:TEST_DATABASE_PASSWORD = $DbPassword
    Remove-Item Env:TEST_INSTALL_PATH -ErrorAction SilentlyContinue
    Remove-Item Env:TEST_CONFIG_PATH -ErrorAction SilentlyContinue
    Remove-Item Env:TEST_DISABLE_CLEAN_SNAPSHOT -ErrorAction SilentlyContinue

    # Load historical JUnit timing baseline once when parallel sharding may be used
    $timingMap = @{}
    $hasShardableTarget = (@($suiteTargets | Where-Object { $_.CanShard }).Count -gt 0)
    if ($Workers -gt 1 -and $hasShardableTarget) {
        $baselineJunitFiles = @(Resolve-QaLatestTimingBaselineJunit -ExplicitPath $TimingBaselineJunit -RunsRoot $defaults.RunsRoot -ExcludeDir $runDir)
        if ($baselineJunitFiles.Count -gt 0) {
            $timingInfo = Get-QaJunitFileTimings -JunitFiles $baselineJunitFiles -RepoRoot $repoRoot
            $timingMap = $timingInfo.Timings
            foreach ($tw in @($timingInfo.Warnings)) {
                Write-QaLog "Timing baseline warning: $tw" 'Yellow'
            }
            Write-QaLog "Loaded LPT timing baseline from $($timingInfo.SourceFiles.Count) JUnit file(s) ($($timingInfo.MatchedFiles) test files mapped)." 'DarkGray'
        }
        else {
            Write-QaLog 'No prior integration JUnit baseline found; LPT sharding will use cold file-weight heuristics.' 'DarkGray'
        }
    }

    $snapshotLogDir = {
        param([string]$SourceDir, [string]$SnapName)
        if (Test-Path -LiteralPath $SourceDir -PathType Container) {
            $iterLogFiles = @(Get-ChildItem -LiteralPath $SourceDir -File -ErrorAction SilentlyContinue)
            if ($iterLogFiles.Count -gt 0) {
                $snapDir = Join-Path $runDir $SnapName
                New-Item -ItemType Directory -Path $snapDir -Force | Out-Null
                foreach ($f in $iterLogFiles) {
                    Copy-Item -LiteralPath $f.FullName -Destination (Join-Path $snapDir $f.Name) -Force
                }
                if (-not $failedLogSnapshots.Contains($snapDir)) {
                    $failedLogSnapshots.Add($snapDir)
                }
                $null = $snapshottedLogSources.Add($SourceDir)
            }
        }
    }

    $repeatOutcomes = @{}
    foreach ($st in $suiteTargets) {
        $repeatOutcomes[$st.Name] = [System.Collections.Generic.List[object]]::new()
    }

    for ($iter = 1; $iter -le $Repeat; $iter++) {
        foreach ($st in $suiteTargets) {
            $runLabel = if ($Repeat -gt 1) { "$($st.Name)-run$iter" } else { $st.Name }

            $useParallel = $false
            $discoveredFiles = @()
            if ($st.CanShard -and $Workers -gt 1) {
                if (-not [string]::IsNullOrWhiteSpace($Filter)) {
                    Write-QaLog "Suite [$runLabel]: -Filter '$Filter' is active; running on 1 worker to prevent empty shards." 'Yellow'
                }
                else {
                    $discoveredFiles = @(Get-QaDiscoveredTestFiles -RepoRoot $repoRoot -TargetPaths $st.Paths)
                    if ($discoveredFiles.Count -ge 2) {
                        $useParallel = $true
                    }
                    else {
                        Write-QaLog "Suite [$runLabel]: discovered $($discoveredFiles.Count) test file(s); running on 1 worker." 'DarkGray'
                    }
                }
            }

            if ($useParallel) {
                $shardPlan = Split-QaTestFilesLpt -TestFiles $discoveredFiles -RepoRoot $repoRoot -ShardCount $Workers -TimingMap $timingMap
                $shardDesc = (@($shardPlan.Shards | ForEach-Object {
                    "w$($_.Index)=$($_.FileCount) files (~$([Math]::Round($_.PredictedSeconds, 1))s)"
                }) -join ', ')
                Write-QaLog "LPT shard plan [$runLabel]: $($shardPlan.TotalFiles) files (baseline=$($shardPlan.BaselineMatchedCount), heuristic=$($shardPlan.FallbackCount)), $shardDesc, imbalance=$($shardPlan.ImbalancePercent)%" 'Cyan'

                $workerSpecs = [System.Collections.Generic.List[object]]::new()
                foreach ($shard in $shardPlan.Shards) {
                    $wIdx = $shard.Index
                    $workerLabel = "${runLabel}-w${wIdx}"
                    $workerDbName = "${TestDbName}_w${wIdx}"
                    $workerInstallRel = "build/test-$DbPort-p$PID-w${wIdx}"
                    $workerInstallAbs = Join-Path $repoRoot "build\test-$DbPort-p$PID-w${wIdx}"
                    $workerConfigPath = Join-Path $repoRoot 'tests\integration\config-env.php'
                    $workerXmlPath = Join-Path $runDir "phpunit-${runLabel}-shard-${wIdx}.xml"
                    $workerJunitPath = Join-Path $runDir "junit-${workerLabel}.xml"
                    $workerStdoutLog = Join-Path $runDir "worker-${workerLabel}-stdout.log"
                    $workerStderrLog = Join-Path $runDir "worker-${workerLabel}-stderr.log"
                    $workerTmpDir = Join-Path $runDir "php-tmp-${workerLabel}"
                    New-Item -ItemType Directory -Path $workerTmpDir -Force | Out-Null

                    $null = $usedWorkerDbs.Add($workerDbName)
                    $null = $usedWorkerInstallDirs.Add($workerInstallAbs)
                    $null = $usedWorkerTempDirs.Add($workerTmpDir)

                    Reset-QaDatabase -Toolchain $toolchain -DatabaseName $workerDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
                    $null = $snapshottedLogSources.Remove((Join-Path $workerInstallAbs 'data\logs'))
                    if (Test-Path -LiteralPath $workerInstallAbs) {
                        Remove-QaDirectorySafe -Path $workerInstallAbs
                    }
                    New-QaPhpUnitShardConfig -OutputPath $workerXmlPath -RepoRoot $repoRoot -SuiteName $workerLabel -TestFiles $shard.Files | Out-Null

                    $workerSpecs.Add([PSCustomObject]@{
                        Index          = $wIdx
                        Label          = $workerLabel
                        DbName         = $workerDbName
                        InstallRelPath = $workerInstallRel
                        InstallAbsPath = $workerInstallAbs
                        ConfigPath     = $workerConfigPath
                        XmlPath        = $workerXmlPath
                        JunitPath      = $workerJunitPath
                        StdoutLog      = $workerStdoutLog
                        StderrLog      = $workerStderrLog
                        TmpDir         = $workerTmpDir
                        FileCount      = $shard.FileCount
                    })
                }

                $workerStates = [System.Collections.Generic.List[object]]::new()
                $wallStopwatch = [System.Diagnostics.Stopwatch]::StartNew()
                try {
                    foreach ($spec in $workerSpecs) {
                        $workerPhpArgs = [System.Collections.Generic.List[string]]::new()
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('memory_limit=1024M')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('opcache.enable_cli=0')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('opcache.restrict_api=')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('date.timezone=UTC')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('session.auto_start=0')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('display_errors=0')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('display_startup_errors=0')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add("sys_temp_dir=$($spec.TmpDir)")
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add('session.save_handler=files')
                        $workerPhpArgs.Add('-d')
                        $workerPhpArgs.Add("session.save_path=$($spec.TmpDir)")
                        foreach ($ea in $extraPhpArgs) {
                            $workerPhpArgs.Add($ea)
                        }
                        $workerPhpArgs.Add($phpunitBin)
                        $workerPhpArgs.Add('--configuration')
                        $workerPhpArgs.Add($spec.XmlPath)
                        $workerPhpArgs.Add('--do-not-cache-result')
                        $workerPhpArgs.Add('--log-junit')
                        $workerPhpArgs.Add($spec.JunitPath)

                        $psi = [System.Diagnostics.ProcessStartInfo]::new()
                        $psi.FileName = $toolchain.PhpBin
                        $psi.WorkingDirectory = $repoRoot
                        $psi.UseShellExecute = $false
                        $psi.CreateNoWindow = $true
                        $psi.RedirectStandardOutput = $true
                        $psi.RedirectStandardError = $true
                        foreach ($argItem in $workerPhpArgs) {
                            $psi.ArgumentList.Add($argItem)
                        }
                        $psi.Environment['TEMP'] = $spec.TmpDir
                        $psi.Environment['TMP'] = $spec.TmpDir
                        $psi.Environment['TMPDIR'] = $spec.TmpDir
                        $psi.Environment['TEST_DATABASE_PLATFORM'] = 'Mysql'
                        $psi.Environment['TEST_DATABASE_CHARSET'] = 'utf8mb4'
                        $psi.Environment['TEST_DATABASE_HOST'] = $DbHost
                        $psi.Environment['TEST_DATABASE_PORT'] = "$DbPort"
                        $psi.Environment['TEST_DATABASE_NAME'] = $spec.DbName
                        $psi.Environment['TEST_DATABASE_USER'] = $DbUser
                        $psi.Environment['TEST_DATABASE_PASSWORD'] = $DbPassword
                        $psi.Environment['TEST_INSTALL_PATH'] = $spec.InstallRelPath
                        $psi.Environment['TEST_CONFIG_PATH'] = $spec.ConfigPath
                        [void]$psi.Environment.Remove('TEST_DISABLE_CLEAN_SNAPSHOT')
                        [void]$psi.Environment.Remove('MYSQL_PWD')

                        $stdoutFs = [System.IO.File]::Create($spec.StdoutLog)
                        $stderrFs = [System.IO.File]::Create($spec.StderrLog)
                        if (-not $workerExtraArtifactFiles.Contains($spec.StdoutLog)) {
                            $workerExtraArtifactFiles.Add($spec.StdoutLog)
                        }
                        if (-not $workerExtraArtifactFiles.Contains($spec.StderrLog)) {
                            $workerExtraArtifactFiles.Add($spec.StderrLog)
                        }
                        $proc = [System.Diagnostics.Process]::new()
                        $proc.StartInfo = $psi

                        $startedWorkerPid = $null
                        try {
                            $null = $proc.Start()
                            try { $startedWorkerPid = [int]$proc.Id } catch { $startedWorkerPid = $null }
                            $stdoutTask = $proc.StandardOutput.BaseStream.CopyToAsync($stdoutFs)
                            $stderrTask = $proc.StandardError.BaseStream.CopyToAsync($stderrFs)
                        }
                        catch {
                            try { $null = Stop-QaPhpServer -Process $proc -CachedPid $startedWorkerPid -WaitTimeoutMs 3000 } catch {}
                            try { $stdoutFs.Dispose() } catch {}
                            try { $stderrFs.Dispose() } catch {}
                            throw
                        }

                        $state = [PSCustomObject]@{
                            Spec         = $spec
                            Label        = $spec.Label
                            Pid          = $proc.Id
                            Process      = $proc
                            StdoutStream = $stdoutFs
                            StderrStream = $stderrFs
                            StdoutTask   = $stdoutTask
                            StderrTask   = $stderrTask
                            Stopwatch    = [System.Diagnostics.Stopwatch]::StartNew()
                            Finished     = $false
                            ExitCode     = -1
                        }
                        $workerStates.Add($state)
                        $activeWorkerProcs.Add($state)
                        Write-QaLog "Launched worker [$($spec.Label)] (PID=$($proc.Id), db=$($spec.DbName), dir=$($spec.InstallRelPath), files=$($spec.FileCount))." 'White'
                    }

                    $lastHeartbeat = [DateTime]::UtcNow
                    while (@($workerStates | Where-Object { -not $_.Finished }).Count -gt 0) {
                        foreach ($ws in $workerStates) {
                            if (-not $ws.Finished -and $ws.Process.get_HasExited()) {
                                $ws.Stopwatch.Stop()
                                $ws.Process.WaitForExit()
                                $ws.ExitCode = $ws.Process.ExitCode
                                try { $null = $ws.StdoutTask.Wait(15000) } catch {}
                                try { $null = $ws.StderrTask.Wait(15000) } catch {}
                                try { $ws.StdoutStream.Dispose() } catch {}
                                try { $ws.StderrStream.Dispose() } catch {}
                                $ws.StdoutStream = $null
                                $ws.StderrStream = $null
                                $ws.Finished = $true
                                $wSec = [Math]::Round($ws.Stopwatch.Elapsed.TotalSeconds, 2)
                                Write-QaLog "Worker [$($ws.Label)] finished (exit=$($ws.ExitCode), elapsed=${wSec}s)." $(if ($ws.ExitCode -eq 0) { 'DarkGray' } else { 'Red' })
                            }
                        }

                        if (@($workerStates | Where-Object { -not $_.Finished }).Count -gt 0) {
                            if (([DateTime]::UtcNow - $lastHeartbeat).TotalSeconds -ge 60) {
                                $runningLabels = (@($workerStates | Where-Object { -not $_.Finished } | ForEach-Object { $_.Label }) -join ', ')
                                $elapsedSoFar = [Math]::Round($wallStopwatch.Elapsed.TotalSeconds, 1)
                                Write-QaLog "Parallel [$runLabel] heartbeat (${elapsedSoFar}s elapsed; still running: $runningLabels)..." 'DarkGray'
                                $lastHeartbeat = [DateTime]::UtcNow
                            }
                            Start-Sleep -Milliseconds 250
                        }
                    }
                }
                finally {
                    $wallStopwatch.Stop()
                    foreach ($ws in $workerStates) {
                        if ($ws.Finished) {
                            $null = $activeWorkerProcs.Remove($ws)
                            try { $ws.Process.Dispose() } catch {}
                        }
                    }
                }

                $combinedParts = [System.Collections.Generic.List[string]]::new()
                $combinedOutcomes = [System.Collections.Generic.List[object]]::new()
                $combTotal = 0
                $combPassed = 0
                $combFailed = 0
                $combErrors = 0
                $combSkipped = 0
                $combExit = 0
                $combParseError = $false
                $workerTimingsDesc = [System.Collections.Generic.List[string]]::new()
                $workerExitCodes = [System.Collections.Generic.List[int]]::new()

                foreach ($ws in $workerStates) {
                    $spec = $ws.Spec
                    $wSec = [Math]::Round($ws.Stopwatch.Elapsed.TotalSeconds, 3)
                    $workerTimingsDesc.Add("w$($spec.Index)=${wSec}s")
                    $workerExitCodes.Add([int]$ws.ExitCode)

                    $wRedSecrets = @($script:qaRedactionSecrets)
                    $wStdoutRaw = if (Test-Path -LiteralPath $spec.StdoutLog -PathType Leaf) { Get-Content -LiteralPath $spec.StdoutLog -Raw -Encoding UTF8 -ErrorAction SilentlyContinue } else { '' }
                    $wStderrRaw = if (Test-Path -LiteralPath $spec.StderrLog -PathType Leaf) { Get-Content -LiteralPath $spec.StderrLog -Raw -Encoding UTF8 -ErrorAction SilentlyContinue } else { '' }
                    $wStdoutText = Protect-QaSecretText -Text ([string]$wStdoutRaw) -Secrets $wRedSecrets
                    $wStderrText = Protect-QaSecretText -Text ([string]$wStderrRaw) -Secrets $wRedSecrets
                    if (Test-Path -LiteralPath $spec.StdoutLog -PathType Leaf) {
                        [System.IO.File]::WriteAllText($spec.StdoutLog, $wStdoutText, [System.Text.UTF8Encoding]::new($false))
                    }
                    if (Test-Path -LiteralPath $spec.StderrLog -PathType Leaf) {
                        [System.IO.File]::WriteAllText($spec.StderrLog, $wStderrText, [System.Text.UTF8Encoding]::new($false))
                    }
                    Add-Content -LiteralPath $consoleLogPath -Value "`n--- Worker [$($spec.Label)] stdout (exit=$($ws.ExitCode), elapsed=${wSec}s) ---`n$wStdoutText" -Encoding UTF8
                    if (-not [string]::IsNullOrWhiteSpace($wStderrText)) {
                        Add-Content -LiteralPath $consoleLogPath -Value "`n--- Worker [$($spec.Label)] stderr ---`n$wStderrText" -Encoding UTF8
                    }

                    if (Test-Path -LiteralPath $spec.JunitPath -PathType Leaf) {
                        $junitFiles.Add($spec.JunitPath)
                    }
                    $wSummary = Get-JunitSummary -JunitFile $spec.JunitPath

                    $combTotal += $wSummary.Total
                    $combPassed += $wSummary.Passed
                    $combFailed += $wSummary.Failed
                    $combErrors += $wSummary.Errors
                    $combSkipped += $wSummary.Skipped
                    if ($ws.ExitCode -ne 0 -and $combExit -eq 0) {
                        $combExit = $ws.ExitCode
                    }
                    if ($wSummary.ParseError) {
                        $combParseError = $true
                    }
                    foreach ($pt in @($wSummary.Parts)) {
                        $combinedParts.Add($pt)
                    }
                    foreach ($oc in @($wSummary.TestOutcomes)) {
                        $combinedOutcomes.Add($oc)
                    }

                    $workerPassedAll = Test-QaSuiteSummaryPassed `
                        -ExitCode $ws.ExitCode `
                        -Total $wSummary.Total `
                        -Passed $wSummary.Passed `
                        -Failed $wSummary.Failed `
                        -Errors $wSummary.Errors `
                        -Skipped $wSummary.Skipped `
                        -ParseError ([bool]$wSummary.ParseError)
                    if (-not $workerPassedAll) {
                        $pipelineFailed = $true
                        if ($wSummary.ParseError) {
                            if ([string]::IsNullOrWhiteSpace($failureReason)) {
                                $failureReason = "PHPUnit worker '$($spec.Label)' failed to parse JUnit XML (exit $($ws.ExitCode)): $($wSummary.ParseErrorMessage)"
                            }
                            Write-QaLog "Worker [$($spec.Label)] FAILED (exit=$($ws.ExitCode), JUnit XML parse error: $($wSummary.ParseErrorMessage))." 'Red'
                        }
                        elseif ($ws.ExitCode -eq 0 -and $wSummary.Total -eq 0) {
                            if ([string]::IsNullOrWhiteSpace($failureReason)) {
                                $failureReason = "PHPUnit worker '$($spec.Label)' executed 0 tests."
                            }
                            Write-QaLog "Worker [$($spec.Label)] FAILED (0 tests executed)." 'Red'
                        }
                        else {
                            if ([string]::IsNullOrWhiteSpace($failureReason)) {
                                $failureReason = "PHPUnit worker '$($spec.Label)' failed (exit $($ws.ExitCode), passed=$($wSummary.Passed), failed=$($wSummary.Failed), errors=$($wSummary.Errors), skipped=$($wSummary.Skipped))."
                            }
                            Write-QaLog "Worker [$($spec.Label)] FAILED (exit=$($ws.ExitCode), passed=$($wSummary.Passed), failed=$($wSummary.Failed), errors=$($wSummary.Errors), skipped=$($wSummary.Skipped), elapsed=${wSec}s)." 'Red'
                        }

                        if (-not [string]::IsNullOrWhiteSpace($wStdoutText)) {
                            $tailLines = @(($wStdoutText -split "`r?`n") | Select-Object -Last 25) -join "`n"
                            Write-Host $tailLines
                        }
                        if (-not [string]::IsNullOrWhiteSpace($wStderrText)) {
                            Write-Host $wStderrText -ForegroundColor Red
                        }

                        & $snapshotLogDir (Join-Path $spec.InstallAbsPath 'data\logs') "failed-logs-$($spec.Label)"
                    }
                    else {
                        Write-QaLog "Worker [$($spec.Label)] PASSED (total=$($wSummary.Total), passed=$($wSummary.Passed), skipped=$($wSummary.Skipped), elapsed=${wSec}s)." 'Green'
                        $null = $snapshottedLogSources.Add((Join-Path $spec.InstallAbsPath 'data\logs'))
                    }
                }

                $combinedParts.Sort([System.StringComparer]::Ordinal)
                $combinedOutcomes.Sort([System.Comparison[object]]{
                    param($a, $b)
                    $c = [System.StringComparer]::Ordinal.Compare([string]$a.class, [string]$b.class)
                    if ($c -ne 0) { return $c }
                    $c = [System.StringComparer]::Ordinal.Compare([string]$a.name, [string]$b.name)
                    if ($c -ne 0) { return $c }
                    return [System.StringComparer]::Ordinal.Compare([string]$a.status, [string]$b.status)
                })
                $combinedSignature = if ($combParseError) { 'parse-error' } else { ($combinedParts -join ';') }
                $repeatOutcomes[$st.Name].Add([PSCustomObject]@{
                    Run             = $iter
                    ExitCode        = $combExit
                    WorkerExitCodes = @($workerExitCodes)
                    Total           = $combTotal
                    Passed          = $combPassed
                    Failed          = $combFailed
                    Errors          = $combErrors
                    Skipped         = $combSkipped
                    Signature       = $combinedSignature
                    TestOutcomes    = if ($combParseError) { @() } else { @($combinedOutcomes) }
                    ParseError      = $combParseError
                })

                $wallSec = [Math]::Round($wallStopwatch.Elapsed.TotalSeconds, 3)
                $batchOk = Test-QaSuiteSummaryPassed `
                    -ExitCode $combExit `
                    -Total $combTotal `
                    -Passed $combPassed `
                    -Failed $combFailed `
                    -Errors $combErrors `
                    -Skipped $combSkipped `
                    -ParseError ([bool]$combParseError)
                Write-QaLog "Suite [$runLabel] parallel summary ($Workers workers): total=$combTotal, passed=$combPassed, failed=$combFailed, errors=$combErrors, skipped=$combSkipped, wall=${wallSec}s ($($workerTimingsDesc -join ', '))." $(if ($batchOk) { 'Green' } else { 'Red' })
            }
            else {
                $junitPath = Join-Path $runDir "junit-$runLabel.xml"

                if ($st.NeedsDb) {
                    $usedDefaultTestDb = $true
                    Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
                    $singleInstallRel = "build/test-$DbPort-p$PID"
                    $singleInstallAbs = Join-Path $repoRoot "build\test-$DbPort-p$PID"
                    $singleConfigPath = Join-Path $repoRoot 'tests\integration\config-env.php'
                    $null = $usedWorkerInstallDirs.Add($singleInstallAbs)
                    $null = $snapshottedLogSources.Remove((Join-Path $singleInstallAbs 'data\logs'))
                    if (Test-Path -LiteralPath $singleInstallAbs) {
                        Remove-QaDirectorySafe -Path $singleInstallAbs
                    }
                    $env:TEST_INSTALL_PATH = $singleInstallRel
                    $env:TEST_CONFIG_PATH = $singleConfigPath
                }
                else {
                    Clear-QaSingleWorkerNonDbEnv
                }

                $singleTmpDir = Join-Path $runDir "php-tmp-$runLabel"
                New-Item -ItemType Directory -Path $singleTmpDir -Force | Out-Null
                $null = $usedWorkerTempDirs.Add($singleTmpDir)

                $phpunitArgs = [System.Collections.Generic.List[string]]::new()
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('memory_limit=1024M')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('opcache.enable_cli=0')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('opcache.restrict_api=')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('date.timezone=UTC')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('session.auto_start=0')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('display_errors=0')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('display_startup_errors=0')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add("sys_temp_dir=$singleTmpDir")
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add('session.save_handler=files')
                $phpunitArgs.Add('-d')
                $phpunitArgs.Add("session.save_path=$singleTmpDir")
                foreach ($ea in $extraPhpArgs) {
                    $phpunitArgs.Add($ea)
                }
                $phpunitArgs.Add($phpunitBin)

                if (@($st.Paths).Count -gt 1) {
                    $singleFiles = @(Get-QaDiscoveredTestFiles -RepoRoot $repoRoot -TargetPaths $st.Paths)
                    if ($singleFiles.Count -eq 0) {
                        throw "No test files discovered for suite '$runLabel'."
                    }
                    $singleXmlPath = Join-Path $runDir "phpunit-$runLabel.xml"
                    New-QaPhpUnitShardConfig -OutputPath $singleXmlPath -RepoRoot $repoRoot -SuiteName $runLabel -TestFiles $singleFiles | Out-Null
                    $phpunitArgs.Add('--configuration')
                    $phpunitArgs.Add($singleXmlPath)
                    $phpunitArgs.Add('--log-junit')
                    $phpunitArgs.Add($junitPath)
                    if (-not [string]::IsNullOrWhiteSpace($Filter)) {
                        $phpunitArgs.Add('--filter')
                        $phpunitArgs.Add($Filter)
                    }
                    $runTargetDesc = "$($singleFiles.Count) files via $singleXmlPath"
                }
                else {
                    $phpunitArgs.Add('--configuration')
                    $phpunitArgs.Add((Join-Path $repoRoot 'phpunit.xml'))
                    $phpunitArgs.Add('--log-junit')
                    $phpunitArgs.Add($junitPath)
                    if (-not [string]::IsNullOrWhiteSpace($Filter)) {
                        $phpunitArgs.Add('--filter')
                        $phpunitArgs.Add($Filter)
                    }
                    $singleTargetPath = [string](@($st.Paths)[0])
                    $phpunitArgs.Add($singleTargetPath)
                    $runTargetDesc = $singleTargetPath
                }

                Write-QaLog "Running [$runLabel]: phpunit $runTargetDesc$(if ($Filter) { " --filter $Filter" })" 'White'

                $singleSw = [System.Diagnostics.Stopwatch]::StartNew()
                $prevNativePref = $PSNativeCommandUseErrorActionPreference
                $prevSingleTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
                $prevSingleTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
                $prevSingleTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
                Push-Location -LiteralPath $repoRoot
                try {
                    $env:TEMP = $singleTmpDir
                    $env:TMP = $singleTmpDir
                    $env:TMPDIR = $singleTmpDir
                    $PSNativeCommandUseErrorActionPreference = $false
                    $singleRedSecrets = @($script:qaRedactionSecrets)
                    & $toolchain.PhpBin @phpunitArgs 2>&1 | ForEach-Object {
                        $safeLine = Protect-QaSecretText -Text $_.ToString() -Secrets $singleRedSecrets
                        Write-Host $safeLine
                        Add-Content -LiteralPath $consoleLogPath -Value $safeLine -Encoding UTF8
                    }
                    $puExit = $LASTEXITCODE
                }
                finally {
                    $singleSw.Stop()
                    Pop-Location
                    [Environment]::SetEnvironmentVariable('TEMP', $prevSingleTemp, 'Process')
                    [Environment]::SetEnvironmentVariable('TMP', $prevSingleTmp, 'Process')
                    [Environment]::SetEnvironmentVariable('TMPDIR', $prevSingleTmpDir, 'Process')
                    $PSNativeCommandUseErrorActionPreference = $prevNativePref
                }

                if (Test-Path -LiteralPath $junitPath -PathType Leaf) {
                    $junitFiles.Add($junitPath)
                }
                $summary = Get-JunitSummary -JunitFile $junitPath

                $repeatOutcomes[$st.Name].Add([PSCustomObject]@{
                    Run             = $iter
                    ExitCode        = $puExit
                    WorkerExitCodes = @([int]$puExit)
                    Total           = $summary.Total
                    Passed          = $summary.Passed
                    Failed          = $summary.Failed
                    Errors          = $summary.Errors
                    Skipped         = $summary.Skipped
                    Signature       = $summary.Signature
                    TestOutcomes    = @($summary.TestOutcomes)
                    ParseError      = $summary.ParseError
                })

                $singleSec = [Math]::Round($singleSw.Elapsed.TotalSeconds, 3)
                $singlePassedAll = Test-QaSuiteSummaryPassed `
                    -ExitCode $puExit `
                    -Total $summary.Total `
                    -Passed $summary.Passed `
                    -Failed $summary.Failed `
                    -Errors $summary.Errors `
                    -Skipped $summary.Skipped `
                    -ParseError ([bool]$summary.ParseError)
                if (-not $singlePassedAll) {
                    $pipelineFailed = $true
                    if ($summary.ParseError) {
                        if ([string]::IsNullOrWhiteSpace($failureReason)) {
                            $failureReason = "PHPUnit suite '$runLabel' failed to parse JUnit XML (exit $puExit): $($summary.ParseErrorMessage)"
                        }
                        Write-QaLog "Suite [$runLabel] FAILED (exit=$puExit, JUnit XML parse error: $($summary.ParseErrorMessage))." 'Red'
                    }
                    elseif ($puExit -eq 0 -and $summary.Total -eq 0) {
                        if ([string]::IsNullOrWhiteSpace($failureReason)) {
                            $failureReason = "PHPUnit suite '$runLabel' executed 0 tests (check -Filter or suite path)."
                        }
                        Write-QaLog "Suite [$runLabel] FAILED (0 tests executed; check -Filter or suite path)." 'Red'
                    }
                    else {
                        if ([string]::IsNullOrWhiteSpace($failureReason)) {
                            $failureReason = "PHPUnit suite '$runLabel' failed (exit $puExit, passed=$($summary.Passed), failed=$($summary.Failed), errors=$($summary.Errors), skipped=$($summary.Skipped))."
                        }
                        Write-QaLog "Suite [$runLabel] FAILED (exit=$puExit, passed=$($summary.Passed), failed=$($summary.Failed), errors=$($summary.Errors), skipped=$($summary.Skipped), elapsed=${singleSec}s)." 'Red'
                    }

                    # Preserve failing iteration's EspoCRM logs immediately before any subsequent repeat wipes build/test
                    if ($st.NeedsDb) {
                        & $snapshotLogDir (Join-Path $singleInstallAbs 'data\logs') "failed-logs-$runLabel"
                    }
                }
                else {
                    Write-QaLog "Suite [$runLabel] PASSED (total=$($summary.Total), passed=$($summary.Passed), skipped=$($summary.Skipped), elapsed=${singleSec}s)." 'Green'
                    if ($st.NeedsDb) {
                        $null = $snapshottedLogSources.Add((Join-Path $singleInstallAbs 'data\logs'))
                    }
                }
            }
        }
    }

    # Anti-flaky determinism check across repeats
    if ($Repeat -gt 1) {
        foreach ($st in $suiteTargets) {
            $runs = @($repeatOutcomes[$st.Name])
            if ($runs.Count -gt 1) {
                $isDeterministic = Test-QaRepeatOutcomesDeterministic -Runs $runs
                if (-not $isDeterministic) {
                    $pipelineFailed = $true
                    $flakyMsg = "Non-deterministic (flaky) test outcomes detected for suite '$($st.Name)' across $Repeat runs."
                    if ([string]::IsNullOrWhiteSpace($failureReason)) {
                        $failureReason = $flakyMsg
                    }
                    else {
                        $failureReason = "$failureReason; $flakyMsg"
                    }
                    Write-QaLog $flakyMsg 'Red'
                }
                else {
                    Write-QaLog "Determinism verified for '$($st.Name)': all $Repeat runs produced identical results." 'Green'
                }
            }
        }
    }
}
catch {
    $pipelineFailed = $true
    if ([string]::IsNullOrWhiteSpace($failureReason)) {
        $failureReason = Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets)
    }
    Write-QaLog "Pipeline error: $failureReason" 'Red'
}
finally {
    # Always terminate any lingering parallel PHPUnit worker process trees first so file handles are released
    foreach ($wp in @($activeWorkerProcs)) {
        try {
            $wpProc = if ($null -ne $wp.PSObject.Properties['Process']) { $wp.Process } else { $null }
            $wpPid = if ($null -ne $wp.PSObject.Properties['Pid']) { $wp.Pid } else { $null }
            if (Stop-QaPhpServer -Process $wpProc -CachedPid $wpPid -WaitTimeoutMs 3000) {
                Write-QaLog "Terminated lingering worker process [$($wp.Label)] (PID=$wpPid)." 'Yellow'
            }
        }
        catch {
            # Best-effort worker termination.
        }
        foreach ($task in @($wp.StdoutTask, $wp.StderrTask)) {
            if ($null -ne $task) {
                try { $null = $task.Wait(2000) } catch {}
            }
        }
        foreach ($stream in @($wp.StdoutStream, $wp.StderrStream)) {
            if ($null -ne $stream) {
                try { $stream.Dispose() } catch {}
            }
        }
        if ($null -ne $wp.Process) {
            try { $wp.Process.Dispose() } catch {}
        }
    }
    $activeWorkerProcs.Clear()

    # Always stop temporary PHP server if still running
    if ($null -ne $phpServerProc -or $null -ne $phpServerPid) {
        try {
            [void](Stop-QaPhpServer -Process $phpServerProc -CachedPid $phpServerPid -WaitTimeoutMs 3000)
        }
        catch {
            Write-Host "[WARN] Could not stop temporary PHP server cleanly: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
        }
        finally {
            $phpServerProc = $null
            $phpServerPid = $null
        }
    }

    # Capture failure artifacts BEFORE stopping MariaDB (so schema dump succeeds) and BEFORE wiping worker dirs
    if ($pipelineFailed) {
        try {
            # Snapshot any worker logs that weren't already snapshotted (e.g., if aborted mid-run)
            foreach ($wDir in @($usedWorkerInstallDirs)) {
                $wLogsSrc = Join-Path $wDir 'data\logs'
                $wLeaf = Split-Path -Leaf $wDir
                if ((Test-Path -LiteralPath $wLogsSrc -PathType Container) -and -not $snapshottedLogSources.Contains($wLogsSrc)) {
                    $wLogFiles = @(Get-ChildItem -LiteralPath $wLogsSrc -File -ErrorAction SilentlyContinue)
                    if ($wLogFiles.Count -gt 0) {
                        $snapDir = Join-Path $runDir "failed-logs-$wLeaf"
                        New-Item -ItemType Directory -Path $snapDir -Force | Out-Null
                        foreach ($f in $wLogFiles) {
                            Copy-Item -LiteralPath $f.FullName -Destination (Join-Path $snapDir $f.Name) -Force
                        }
                        if (-not $failedLogSnapshots.Contains($snapDir)) {
                            $failedLogSnapshots.Add($snapDir)
                        }
                    }
                }
            }

            $dumpDbSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
            $dumpDbs = [System.Collections.Generic.List[string]]::new()
            if ($needsDb -and $dbReady) {
                if (($usedDefaultTestDb -or $usedWorkerDbs.Count -eq 0) -and $dumpDbSet.Add($TestDbName)) {
                    $dumpDbs.Add($TestDbName)
                }
                foreach ($wDb in @($usedWorkerDbs)) {
                    if ($dumpDbSet.Add($wDb)) {
                        $dumpDbs.Add($wDb)
                    }
                }
                if (-not $SkipInstallSmoke -and $dumpDbSet.Add($InstallDbName)) {
                    $dumpDbs.Add($InstallDbName)
                }
            }
            $extraArtifactFiles = [System.Collections.Generic.List[string]]::new()
            foreach ($srvLog in (@($srvStdout, $srvStderr) + @($workerExtraArtifactFiles))) {
                if (-not [string]::IsNullOrWhiteSpace($srvLog) -and (Test-Path -LiteralPath $srvLog -PathType Leaf)) {
                    $extraArtifactFiles.Add($srvLog)
                }
            }
            $mariaDiagInfo = & $resolveMariaDbDiagLogs
            $mariaErrLogPath = [string]$mariaDiagInfo.ErrorLog
            foreach ($mariaExtra in @($mariaDiagInfo.ExtraFiles)) {
                if (-not [string]::IsNullOrWhiteSpace($mariaExtra) -and -not $extraArtifactFiles.Contains($mariaExtra)) {
                    $extraArtifactFiles.Add($mariaExtra)
                }
            }
            $artifactDir = Save-QaFailureArtifacts `
                -RepoRoot $repoRoot `
                -RunId $runId `
                -JunitFiles @($junitFiles) `
                -ConsoleLogPath $consoleLogPath `
                -MariaDbErrorLog $mariaErrLogPath `
                -InstallSmokeDir $(if ($smokeDirCreated) { $smokeDir } else { '' }) `
                -Toolchain $toolchain `
                -DbHost $DbHost `
                -DbPort $DbPort `
                -DbUser $DbUser `
                -DbPassword $DbPassword `
                -RedactSecrets @($script:qaRedactionSecrets) `
                -DumpDatabases @($dumpDbs) `
                -ExtraLogDirs @($failedLogSnapshots) `
                -ExtraFiles @($extraArtifactFiles) `
                -Metadata @{
                    suite         = $Suite
                    modules       = @($resolvedModules)
                    filter        = $Filter
                    workers       = $Workers
                    repeat        = $Repeat
                    failureReason = $failureReason
                }
            Write-QaLog "Failure artifacts preserved at: $artifactDir" 'Yellow'
        }
        catch {
            Write-Host "[WARN] Could not save all failure artifacts: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
        }
    }

    # Always stop managed isolated MariaDB
    if ($null -ne $mariaDbHandle) {
        try {
            Stop-QaMariaDb -Handle $mariaDbHandle
            $stoppedMariaPid = if ($null -ne $mariaDbHandle.PSObject.Properties['Pid']) { $mariaDbHandle.Pid } else { $null }
            Write-QaLog "Stopped isolated QA MariaDB (PID=$stoppedMariaPid)." 'DarkGray'
        }
        catch {
            Write-Host "[WARN] Could not stop isolated QA MariaDB cleanly: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
        }
    }

    # Always clean up isolated install smoke directory (after failure artifacts already snapshotted its logs)
    if ($smokeDirCreated -and -not [string]::IsNullOrWhiteSpace($smokeDir) -and (Test-Path -LiteralPath $smokeDir)) {
        try {
            Remove-QaDirectorySafe -Path $smokeDir
        }
        catch {
            Write-Host "[WARN] Could not remove install smoke directory '$smokeDir': $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
        }
    }

    # Always clean up isolated worker install directories (build/test-w1, build/test-w2)
    foreach ($wDir in @($usedWorkerInstallDirs)) {
        if (Test-Path -LiteralPath $wDir) {
            try {
                Remove-QaDirectorySafe -Path $wDir
            }
            catch {
                Write-Host "[WARN] Could not remove worker directory '$wDir': $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
            }
        }
    }

    # Always clean up per-worker isolated PHP temp directories
    foreach ($tDir in @($usedWorkerTempDirs)) {
        if (Test-Path -LiteralPath $tDir) {
            try {
                Remove-QaDirectorySafe -Path $tDir
            }
            catch {
                Write-Host "[WARN] Could not remove worker temp directory '$tDir': $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($script:qaRedactionSecrets))" -ForegroundColor Yellow
            }
        }
    }

    if ($null -ne $liveBuildLock) {
        Exit-QaLiveBuildLock -LockHandle $liveBuildLock
        $liveBuildLock = $null
    }

    # Restore process environment variables
    foreach ($k in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($k, $savedEnv[$k], 'Process')
    }
}

$pipelineStopwatch.Stop()
$wallClockTotalSec = [Math]::Round($pipelineStopwatch.Elapsed.TotalSeconds, 3)

# Step 7: Always generate Markdown report when JUnit outputs or smoke results exist
if ($junitFiles.Count -gt 0 -or (Test-Path -LiteralPath $installSmokeJsonPath -PathType Leaf)) {
    Write-QaLog "Step 7/7: Generating QA report -> $ReportPath" 'Cyan'
    $reportArgs = @{
        JunitFiles       = @($junitFiles)
        OutputPath       = $ReportPath
        Command          = $commandSummary
        PhpVersion       = $phpVersion
        MariaDbVersion   = $mariaDbVersion
        ArtifactDir      = $artifactDir
        Workers          = $Workers
        WallClockSeconds = $wallClockTotalSec
        RedactSecrets    = @($script:qaRedactionSecrets)
    }
    if (Test-Path -LiteralPath $installSmokeJsonPath -PathType Leaf) {
        $reportArgs['InstallSmokeJson'] = $installSmokeJsonPath
    }
    if ($pipelineFailed) {
        $reportArgs['OverallStatusOverride'] = 'FAIL'
    }
    & (Join-Path $PSScriptRoot 'generate-report.ps1') @reportArgs
}

if ($pipelineFailed) {
    Write-QaLog "QA Regression Pipeline FAILED (wall=${wallClockTotalSec}s): $failureReason" 'Red'
    exit 1
}

Write-QaLog "QA Regression Pipeline PASSED (wall=${wallClockTotalSec}s)." 'Green'
exit 0
