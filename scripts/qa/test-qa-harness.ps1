#Requires -Version 7.3
<#
.SYNOPSIS
    Self-contained regression & contract test suite for EspoCRM QA harness scripts,
    environment checks, impact mapping, bootstrap overrides, and Tester.php snapshot freshness.
.DESCRIPTION
    Executes fast (<8s), deterministic, zero-MariaDB checks guarding QA harness
    invariants discovered during Wave-3 and Wave-4 strict quality audits:
      T1  (M9/W4-4): composer.json + composer.lock hard ext-* parity in check-env.php
      T2  (M7/W4-4): check-env.ps1 / check-env.php real ambient MYSQL_PWD isolation + AST ordering
      T3  (M10):     verify-change.ps1 Resolve-VcImpactMapping coverage for ACL/Select/Config/Merge
      T4  (M5):      verify-change.ps1 -ProveNewTestsFailOnBase CountParity & 0-test-file fail gate
      T5  (M6/W4-4): verify-repro.ps1 AST-verified env isolation (TEST_INSTALL_PATH/TEST_CONFIG_PATH/MYSQL_PWD)
      T6  (M8/W4-4): run-live-repros.ps1 -SkipBuild -TargetRef stale-package guard (using QA TmpRoot)
      T7  (L4/W4-4): Tester.php buildCleanSnapshotKey() .qa-build-meta.json freshness (using QA TmpRoot)
      T8  (W4-5):    verify-change.ps1 Resolve-VcImpactMapping CRM/Meeting/Case/LinkCheck/UserSecurity coverage
      T9  (W4-6):    verify-change.ps1 non-*Test.php integration support export + repro-bootstrap.php override
      T10 (W4-8):    Tester::shouldSkipFullReset() missing-installPath guard + docs/QA.md -SkipBuild accuracy
      T11 (W5-1/W6/W7): check-env.php real bcmath (bcadd/bcsub/bcmul/bcdiv/bccomp) + GD FreeType/PNG enforcement
      T12 (W7-1):       Skipped-test vacuous PASS rejection in generate-report.ps1, run-regression.ps1 & verify-change.ps1
      T13 (W7-2):       Port-scoped MariaDB data/tmp/init dirs in common.ps1 + callers & http-smoke.ps1 port-scoped smokeDir
      T14 (W7-4):       MultiProcessConcurrentWriteRegressionTest PSR-4 ConcurrentWorker resolution under TargetRef overlay
      T15 (W7-5):       http-smoke.ps1 negative auth/ACL response body non-leakage & S4a DB non-persistence check
      T16 (W7-6):       verify-change.ps1 Parse-VcJunitXml XML root-element validation (rejects non-JUnit XML)
#>
[CmdletBinding()]
param(
    [string]$PhpBin = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
. (Join-Path $PSScriptRoot 'common.ps1')

$defaults = Get-QaDefaults
$tmpRoot = $defaults.TmpRoot
if (-not (Test-Path -LiteralPath $tmpRoot -PathType Container)) {
    New-Item -ItemType Directory -Path $tmpRoot -Force | Out-Null
}

$toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin
if (-not $toolchain.PhpBin) {
    throw 'PHP executable not found.'
}

$results = [System.Collections.Generic.List[object]]::new()

function Add-HarnessTestResult {
    param(
        [Parameter(Mandatory = $true)][string]$Id,
        [Parameter(Mandatory = $true)][string]$Name,
        [Parameter(Mandatory = $true)][bool]$Passed,
        [Parameter(Mandatory = $true)][string]$Detail
    )
    $results.Add([PSCustomObject]@{
        Id     = $Id
        Name   = $Name
        Status = if ($Passed) { 'PASS' } else { 'FAIL' }
        Detail = $Detail
    })
    $color = if ($Passed) { 'Green' } else { 'Red' }
    Write-Host ("[{0}] {1} ({2}): {3}" -f $(if ($Passed) { 'PASS' } else { 'FAIL' }), $Id, $Name, $Detail) -ForegroundColor $color
}

function Parse-PowerShellAst {
    param([Parameter(Mandatory = $true)][string]$ScriptPath)
    $tokens = $null
    $errors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile($ScriptPath, [ref]$tokens, [ref]$errors)
    if ($errors.Count -gt 0) {
        throw "Parse errors in ${ScriptPath}: $($errors[0].Message)"
    }
    return $ast
}

function Get-AstFunctionDefinition {
    param(
        [Parameter(Mandatory = $true)][string]$ScriptPath,
        [Parameter(Mandatory = $true)][string]$FunctionName
    )
    $ast = Parse-PowerShellAst -ScriptPath $ScriptPath
    $fnAst = $ast.FindAll({
        param($node)
        $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $FunctionName
    }, $true) | Select-Object -First 1
    return $fnAst
}

function Find-RemoveEnvCommandOffset {
    param(
        [Parameter(Mandatory = $true)][System.Management.Automation.Language.Ast]$BlockAst,
        [Parameter(Mandatory = $true)][string]$EnvVarName
    )
    $expectedArg = "Env:$EnvVarName"
    $cmds = @($BlockAst.FindAll({
        param($node)
        $node -is [System.Management.Automation.Language.CommandAst] -and
        $node.GetCommandName() -ieq 'Remove-Item'
    }, $true))
    foreach ($cmd in $cmds) {
        foreach ($el in $cmd.CommandElements) {
            if ($el -is [System.Management.Automation.Language.StringConstantExpressionAst] -and $el.Value -ieq $expectedArg) {
                return [int]$cmd.Extent.StartOffset
            }
        }
    }
    return -1
}

# ---------------------------------------------------------------------------
# T1 (M9 / W4-4): composer.json + composer.lock hard ext-* parity in check-env.php
# ---------------------------------------------------------------------------
try {
    $lockJson = Get-Content -LiteralPath (Join-Path $repoRoot 'composer.lock') -Raw | ConvertFrom-Json
    $provided = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $required = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)

    $rootJson = Get-Content -LiteralPath (Join-Path $repoRoot 'composer.json') -Raw | ConvertFrom-Json
    $rootProvProp = $rootJson.PSObject.Properties['provide']
    if ($null -ne $rootProvProp -and $null -ne $rootProvProp.Value) {
        foreach ($p in $rootProvProp.Value.PSObject.Properties) {
            if ($p.Name -match '^ext-(.+)$') { [void]$provided.Add($Matches[1].ToLowerInvariant()) }
        }
    }

    foreach ($section in @('packages', 'packages-dev')) {
        foreach ($pkg in @($lockJson.$section)) {
            $provProp = $pkg.PSObject.Properties['provide']
            if ($null -ne $provProp -and $null -ne $provProp.Value) {
                foreach ($p in $provProp.Value.PSObject.Properties) {
                    if ($p.Name -match '^ext-(.+)$') { [void]$provided.Add($Matches[1].ToLowerInvariant()) }
                }
            }
        }
    }

    foreach ($rootReqSection in @('require', 'require-dev')) {
        $rootReqProp = $rootJson.PSObject.Properties[$rootReqSection]
        if ($null -ne $rootReqProp -and $null -ne $rootReqProp.Value) {
            foreach ($r in $rootReqProp.Value.PSObject.Properties) {
                if ($r.Name -match '^ext-(.+)$') {
                    $extName = $Matches[1].ToLowerInvariant()
                    if (-not $provided.Contains($extName)) {
                        [void]$required.Add($extName)
                    }
                }
            }
        }
    }

    foreach ($section in @('packages', 'packages-dev')) {
        foreach ($pkg in @($lockJson.$section)) {
            $reqProp = $pkg.PSObject.Properties['require']
            if ($null -ne $reqProp -and $null -ne $reqProp.Value) {
                foreach ($r in $reqProp.Value.PSObject.Properties) {
                    if ($r.Name -match '^ext-(.+)$') {
                        $extName = $Matches[1].ToLowerInvariant()
                        if (-not $provided.Contains($extName)) {
                            [void]$required.Add($extName)
                        }
                    }
                }
            }
        }
    }

    $checkEnvPhp = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'check-env.php') -Raw
    if ($checkEnvPhp -notmatch '\$requiredExtensions\s*=\s*\[(?<body>[^\]]+)\]') {
        throw 'Could not locate $requiredExtensions array in check-env.php.'
    }
    $checked = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($m in [regex]::Matches($Matches['body'], "'([^']+)'")) {
        [void]$checked.Add($m.Groups[1].Value.ToLowerInvariant())
    }
    $missing = @($required | Where-Object { -not $checked.Contains($_) } | Sort-Object)
    $rootCorePresent = $required.Contains('curl') -and $required.Contains('exif') -and $required.Contains('pdo')
    $bcmathRequired = $checked.Contains('bcmath')
    $ok = ($missing.Count -eq 0) -and $rootCorePresent -and $bcmathRequired
    Add-HarnessTestResult `
        -Id 'T1-M9' `
        -Name 'composer.json + composer.lock + bcmath ext-* parity in check-env.php' `
        -Passed $ok `
        -Detail $(if ($ok) { "All $($required.Count) non-provided root+lock extensions + bcmath covered ($($checked.Count) checked; curl/exif/pdo/bcmath included)." } else { "rootCorePresent=$rootCorePresent; bcmathRequired=$bcmathRequired; missing=$($missing -join ', ')" })
}
catch {
    Add-HarnessTestResult -Id 'T1-M9' -Name 'composer.json + composer.lock + bcmath ext-* parity in check-env.php' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T2 (M7 / W4-4): check-env.ps1 / check-env.php real ambient MYSQL_PWD isolation + AST ordering
# ---------------------------------------------------------------------------
try {
    $checkEnvPs1Path = Join-Path $PSScriptRoot 'check-env.ps1'
    $checkEnvPhpPath = Join-Path $PSScriptRoot 'check-env.php'

    # Part A: PowerShell AST ordering verification (comments cannot fool AST!)
    $ps1Ast = Parse-PowerShellAst -ScriptPath $checkEnvPs1Path
    $tryStatements = @($ps1Ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.TryStatementAst] }, $true))
    $astClearBeforePhp = $false
    $astRestoresInFinally = $false
    foreach ($ts in $tryStatements) {
        $clearOffset = Find-RemoveEnvCommandOffset -BlockAst $ts.Body -EnvVarName 'MYSQL_PWD'
        if ($clearOffset -lt 0) { continue }
        $phpCall = $ts.Body.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.Extent.Text -match 'PhpBin' -and
            $n.Extent.Text -match 'phpArgs'
        }, $true) | Select-Object -First 1
        if ($null -ne $phpCall -and $clearOffset -lt $phpCall.Extent.StartOffset) {
            $astClearBeforePhp = $true
            if ($null -ne $ts.Finally) {
                $restoresAssign = $ts.Finally.FindAll({
                    param($n)
                    $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and
                    $n.Left.Extent.Text -ieq '$env:MYSQL_PWD'
                }, $true) | Select-Object -First 1
                $restoresRemove = (Find-RemoveEnvCommandOffset -BlockAst $ts.Finally -EnvVarName 'MYSQL_PWD') -ge 0
                if ($null -ne $restoresAssign -and $restoresRemove) {
                    $astRestoresInFinally = $true
                }
            }
        }
    }

    # Verify flag parity: check-env.ps1 passes '--no-db-password' AND check-env.php accepts it.
    $ps1PassesNoPwdFlag = ($ps1Ast.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.StringConstantExpressionAst] -and $n.Value -eq '--no-db-password'
    }, $true) | Measure-Object).Count -gt 0
    $phpSrc = Get-Content -LiteralPath $checkEnvPhpPath -Raw
    $phpHandlesNoPwdFlag = ($phpSrc -match "'no-db-password'") -and ($phpSrc -match 'array_key_exists\(''no-db-password'',\s*\$options\)')

    # Part B: Real execution of check-env.php & check-env.ps1 under poisoned MYSQL_PWD + ESPO_QA_DB_PASSWORD
    $prevMysqlPwd = $env:MYSQL_PWD
    $prevQaDbPwd = $env:ESPO_QA_DB_PASSWORD
    $phpExecOk = $false
    $ps1ExecOk = $false
    $envRestoredOk = $false
    try {
        $env:MYSQL_PWD = 'qa-poison-mysql-pwd-t2'
        $env:ESPO_QA_DB_PASSWORD = 'qa-poison-qa-pwd-t2'

        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $phpOut = @(& $toolchain.PhpBin $checkEnvPhpPath --no-db-password "--tools-root=$($defaults.ToolsRoot)" 2>&1)
            $phpExit = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }
        $phpJsonText = ($phpOut | ForEach-Object { $_.ToString() }) -join "`n"
        $phpParsed = $phpJsonText | ConvertFrom-Json
        $phpExecOk = ($phpExit -eq 0) -and ($null -ne $phpParsed) -and ([bool]$phpParsed.ok)

        $prevNative2 = $PSNativeCommandUseErrorActionPreference
        $pwshExe = (Get-Process -Id $PID).Path
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $ps1Out = @(& $pwshExe -NoProfile -File $checkEnvPs1Path -Json -PhpBin $toolchain.PhpBin 2>&1)
            $ps1Exit = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative2
        }
        $ps1Text = ($ps1Out | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n"
        $jStart = $ps1Text.IndexOf('{')
        $jEnd = $ps1Text.LastIndexOf('}')
        if ($jStart -ge 0 -and $jEnd -gt $jStart) {
            $ps1Parsed = $ps1Text.Substring($jStart, $jEnd - $jStart + 1) | ConvertFrom-Json
            $ps1ExecOk = ($ps1Exit -eq 0) -and ([bool]$ps1Parsed.ok)
        }
        $envRestoredOk = ($env:MYSQL_PWD -eq 'qa-poison-mysql-pwd-t2')
    }
    finally {
        if ($null -eq $prevMysqlPwd) { Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue } else { $env:MYSQL_PWD = $prevMysqlPwd }
        if ($null -eq $prevQaDbPwd) { Remove-Item Env:ESPO_QA_DB_PASSWORD -ErrorAction SilentlyContinue } else { $env:ESPO_QA_DB_PASSWORD = $prevQaDbPwd }
    }

    # W7-7: ensure test-qa-harness.ps1 invokes current PowerShell executable rather than bare 'pwsh' on PATH
    $selfAst = Parse-PowerShellAst -ScriptPath $PSCommandPath
    $barePwshCalls = @($selfAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -ieq 'pwsh'
    }, $true))
    $noBarePwsh = ($barePwshCalls.Count -eq 0)

    $ok = $astClearBeforePhp -and $astRestoresInFinally -and $ps1PassesNoPwdFlag -and $phpHandlesNoPwdFlag -and $phpExecOk -and $ps1ExecOk -and $envRestoredOk -and $noBarePwsh
    Add-HarnessTestResult `
        -Id 'T2-M7' `
        -Name 'check-env.ps1/php real MYSQL_PWD isolation & AST ordering' `
        -Passed $ok `
        -Detail "astClearBeforePhp=$astClearBeforePhp, astFinallyRestores=$astRestoresInFinally, flagParity=$($ps1PassesNoPwdFlag -and $phpHandlesNoPwdFlag), phpExec=$phpExecOk, ps1Exec=$ps1ExecOk, noBarePwsh=$noBarePwsh"
}
catch {
    Add-HarnessTestResult -Id 'T2-M7' -Name 'check-env.ps1/php real MYSQL_PWD isolation & AST ordering' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T3 (M10): verify-change.ps1 Resolve-VcImpactMapping coverage
# ---------------------------------------------------------------------------
try {
    $vcPath = Join-Path $PSScriptRoot 'verify-change.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Resolve-VcImpactMapping'
    if ($null -eq $fnAst) { throw 'Resolve-VcImpactMapping not found.' }
    Invoke-Expression $fnAst.Extent.Text

    $cases = @(
        @{
            Changed = @('application/Espo/Core/Select/AccessControl/Filters/OnlyTeam.php')
            MustContain = @('AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Select/Text/Applier.php')
            MustContain = @('AclPermissionRegressionTest.php', 'GlobalSearch\GlobalSearchTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Acl/Table/DefaultTable.php')
            MustContain = @('Core\Acl\AclTest.php', 'Role\ServiceTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Utils/Config.php')
            MustContain = @('Settings\AccessTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Action/Actions/Merge/Merger.php')
            MustContain = @('DuplicateMergeRegressionTest.php', 'Tools\Merge\MergeTest.php', 'Actions\MassActionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Portal/AclManager.php')
            MustContain = @('Portal\AclTest.php', 'Core\Acl\AclTest.php', 'Role\ServiceTest.php', 'User\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/AclManager.php')
            MustContain = @('Core\Acl\AclTest.php', 'Role\ServiceTest.php', 'User\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Classes/AclPortal/Attachment/AccessChecker.php')
            MustContain = @('Attachment\RemoveDuplicateTest.php', 'Portal\AclTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Tools/Notification/RecordService.php')
            MustContain = @('Tools\Notification\RecordServiceTest.php', 'Core\Notification\AssignmentNotificatorTest.php', 'Portal\AclTest.php')
        },
        @{
            Changed = @('application/Espo/EntryPoints/Avatar.php')
            MustContain = @('Core\EntryPoint\EntryPointTest.php', 'Portal\AclTest.php', 'Attachment\RemoveDuplicateTest.php')
        },
        @{
            Changed = @('application/Espo/Hooks/Note/WebSocketSubmit.php')
            MustContain = @('Note\AclTest.php', 'Stream\RecordTest.php', 'StreamPortalAndEmailFolderRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Classes/Jobs/SendScheduledEmails.php')
            MustContain = @('Email\EmailEntityTest.php', 'Core\Job\JobTest.php', 'BackgroundJobsAndRestoreRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Tools/Calendar/Api/GetBusyRanges.php')
            MustContain = @('Event\EventTest.php', 'Tools\Activities\ComposeEmailAddressListTest.php', 'Portal\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Classes/FieldValidators/LinkMultipleType.php')
            MustContain = @('Record\FieldValidationTest.php')
        },
        @{
            Changed = @('application/Espo/ORM/Mapper/BaseMapper.php')
            MustContain = @('ORM\MapperTest.php', 'ORM\EntityManagerTest.php')
        },
        @{
            Changed = @('application/Espo/Core/ORM/EntityManager.php')
            MustContain = @('ORM\EntityManagerTest.php', 'ORM\MapperTest.php', 'Core\ORM\CoreEntityTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Webhook/Queue.php')
            MustContain = @('Webhook\ProcessingTest.php', 'Webhook\AclTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Classes/AclPortal/Case/AccessChecker.php')
            MustContain = @('Portal\AclTest.php', 'Core\Acl\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Record/Exceptions/DuplicateConflict.php')
            MustContain = @('DuplicateMergeRegressionTest.php', 'Tools\Merge\MergeTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Console/Commands/AclCheck.php')
            MustContain = @('Commands\AppCheckTest.php')
        }
    )

    $missingMappings = [System.Collections.Generic.List[string]]::new()
    foreach ($c in $cases) {
        $res = Resolve-VcImpactMapping -ChangedAppFiles $c.Changed -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $joinedFiles = @($res.Files) -join "`n"
        foreach ($needle in $c.MustContain) {
            if ($joinedFiles -notlike "*$needle*") {
                $missingMappings.Add("$($c.Changed[0]) -> missing '$needle'")
            }
        }
    }
    Add-HarnessTestResult `
        -Id 'T3-M10' `
        -Name 'verify-change.ps1 Resolve-VcImpactMapping coverage' `
        -Passed ($missingMappings.Count -eq 0) `
        -Detail $(if ($missingMappings.Count -eq 0) { "All $($cases.Count) ACL/Select/Config/Merge/Wave-6 security mapping cases covered." } else { $missingMappings -join '; ' })
}
catch {
    Add-HarnessTestResult -Id 'T3-M10' -Name 'verify-change.ps1 Resolve-VcImpactMapping coverage' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T4 (M5): verify-change.ps1 -ProveNewTestsFailOnBase CountParity & 0-test gate
# ---------------------------------------------------------------------------
try {
    $vcPath = Join-Path $PSScriptRoot 'verify-change.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Test-VcNewTestsBaseProofGate'
    if ($null -eq $fnAst) {
        Add-HarnessTestResult -Id 'T4-M5' -Name 'verify-change.ps1 BaseProof CountParity & 0-file gate' -Passed $false -Detail 'Helper Test-VcNewTestsBaseProofGate not found.'
    }
    else {
        Invoke-Expression $fnAst.Extent.Text
        $rZero = Test-VcNewTestsBaseProofGate -BaseResults @() -AllowUnfixedError $false
        $rMismatch = Test-VcNewTestsBaseProofGate -BaseResults @([PSCustomObject]@{
            File                = 'tests/unit/DummyTest.php'
            FailedOnBase        = $true
            ParseError          = $false
            ErrorsOnlyOnBase    = $false
            ErrorPatternMatched = $false
            HasUnexpectedErrors = $false
            CountParity         = $false
            Total               = 1
            TargetTotal         = 20
        }) -AllowUnfixedError $false
        $rGood = Test-VcNewTestsBaseProofGate -BaseResults @([PSCustomObject]@{
            File                = 'tests/unit/DummyTest.php'
            FailedOnBase        = $true
            ParseError          = $false
            ErrorsOnlyOnBase    = $false
            ErrorPatternMatched = $false
            HasUnexpectedErrors = $false
            CountParity         = $true
            Total               = 20
            TargetTotal         = 20
        }) -AllowUnfixedError $false

        $vcSrc = Get-Content -LiteralPath $vcPath -Raw
        $handlesZeroOutsideOverlay = $vcSrc -match 'if\s*\(\s*\$ProveNewTestsFailOnBase\s*-and\s*\$newTestsBaseResults\.Count\s*-eq\s*0'
        $countsFlagInReproStatus = $vcSrc -match '\$hasAnyReproItem\s*=.*\$ProveNewTestsFailOnBase'

        $ok = (-not $rZero.Passed) -and (-not $rMismatch.Passed) -and $rGood.Passed -and $handlesZeroOutsideOverlay -and $countsFlagInReproStatus
        Add-HarnessTestResult `
            -Id 'T4-M5' `
            -Name 'verify-change.ps1 BaseProof CountParity & 0-file gate' `
            -Passed $ok `
            -Detail "zeroFilesPass=$($rZero.Passed), countMismatchPass=$($rMismatch.Passed), validPass=$($rGood.Passed), zeroCallerWired=$handlesZeroOutsideOverlay, reproStatusWired=$countsFlagInReproStatus"
    }
}
catch {
    Add-HarnessTestResult -Id 'T4-M5' -Name 'verify-change.ps1 BaseProof CountParity & 0-file gate' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T5 (M6 / W4-4): verify-repro.ps1 AST-verified env isolation (ordering & finally restore)
# ---------------------------------------------------------------------------
try {
    $vrPath = Join-Path $PSScriptRoot 'verify-repro.ps1'
    $vrAst = Parse-PowerShellAst -ScriptPath $vrPath

    # 1. Verify $envKeysToSave assignment AST contains all 5 env var names as string literals.
    $saveAssign = $vrAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and
        $n.Left.Extent.Text -eq '$envKeysToSave'
    }, $true) | Select-Object -First 1
    $savedKeys = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    if ($null -ne $saveAssign) {
        foreach ($s in $saveAssign.Right.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] }, $true)) {
            [void]$savedKeys.Add($s.Value)
        }
    }
    $hasSaveKeys = $savedKeys.Contains('TEST_INSTALL_PATH') `
        -and $savedKeys.Contains('TEST_CONFIG_PATH') `
        -and $savedKeys.Contains('MYSQL_PWD') `
        -and $savedKeys.Contains('ESPO_QA_OVERRIDE_APP_DIR') `
        -and $savedKeys.Contains('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR')

    # 2. Verify inside the main TryStatementAst that Remove-Item Env:* commands execute BEFORE Start-QaMariaDb and Invoke-ReproPhpUnit,
    #    and Finally restores $envKeysToSave via SetEnvironmentVariable.
    $astClearOrderOk = $false
    $astFinallyRestoresOk = $false
    foreach ($ts in @($vrAst.FindAll({ param($n) $n -is [System.Management.Automation.Language.TryStatementAst] }, $true))) {
        $phpunitCall = $ts.Body.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-ReproPhpUnit'
        }, $true) | Select-Object -First 1
        if ($null -eq $phpunitCall) { continue }

        $startDbCall = $ts.Body.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Start-QaMariaDb'
        }, $true) | Select-Object -First 1
        $firstSinkOffset = if ($null -ne $startDbCall -and $startDbCall.Extent.StartOffset -lt $phpunitCall.Extent.StartOffset) {
            [int]$startDbCall.Extent.StartOffset
        } else {
            [int]$phpunitCall.Extent.StartOffset
        }

        $offInstall = Find-RemoveEnvCommandOffset -BlockAst $ts.Body -EnvVarName 'TEST_INSTALL_PATH'
        $offConfig = Find-RemoveEnvCommandOffset -BlockAst $ts.Body -EnvVarName 'TEST_CONFIG_PATH'
        $offMysql = Find-RemoveEnvCommandOffset -BlockAst $ts.Body -EnvVarName 'MYSQL_PWD'
        $offInteg = Find-RemoveEnvCommandOffset -BlockAst $ts.Body -EnvVarName 'ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR'

        if ($offInstall -ge 0 -and $offConfig -ge 0 -and $offMysql -ge 0 -and $offInteg -ge 0 -and
            $offInstall -lt $firstSinkOffset -and $offConfig -lt $firstSinkOffset -and $offMysql -lt $firstSinkOffset -and $offInteg -lt $firstSinkOffset) {
            $astClearOrderOk = $true
        }

        if ($null -ne $ts.Finally) {
            $restoreLoop = $ts.Finally.FindAll({
                param($n)
                $n -is [System.Management.Automation.Language.ForEachStatementAst] -and
                $n.Condition.Extent.Text -eq '$envKeysToSave' -and
                $n.Body.Extent.Text -match 'SetEnvironmentVariable'
            }, $true) | Select-Object -First 1
            if ($null -ne $restoreLoop) {
                $astFinallyRestoresOk = $true
            }
        }
    }

    # 3. Also verify verify-change.ps1 Invoke-VcIntegrationParallel explicitly removes ESPO_QA_OVERRIDE_APP_DIR
    #    when OverrideAppDir is empty (preventing ambient env leakage into parallel workers).
    $vcParallelFn = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcIntegrationParallel'
    $vcParallelClearsAppOverride = ($null -ne $vcParallelFn) -and ($vcParallelFn.Extent.Text -match "Environment\.Remove\(\s*'ESPO_QA_OVERRIDE_APP_DIR'\s*\)")

    $ok = $hasSaveKeys -and $astClearOrderOk -and $astFinallyRestoresOk -and $vcParallelClearsAppOverride
    Add-HarnessTestResult `
        -Id 'T5-M6' `
        -Name 'verify-repro.ps1 & verify-change.ps1 AST env isolation & restore ordering' `
        -Passed $ok `
        -Detail "hasSaveKeys=$hasSaveKeys, astClearBeforeDbAndPhpUnit=$astClearOrderOk, astFinallyRestores=$astFinallyRestoresOk, vcParallelClearsAppOverride=$vcParallelClearsAppOverride"
}
catch {
    Add-HarnessTestResult -Id 'T5-M6' -Name 'verify-repro.ps1 & verify-change.ps1 AST env isolation & restore ordering' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T6 (M8 / W4-4): run-live-repros.ps1 -SkipBuild -TargetRef guard (uses QA TmpRoot)
# ---------------------------------------------------------------------------
try {
    $rlrPath = Join-Path $PSScriptRoot 'run-live-repros.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $rlrPath -FunctionName 'Test-LiveReproSkipBuildPackageValid'
    if ($null -eq $fnAst) {
        Add-HarnessTestResult -Id 'T6-M8' -Name 'run-live-repros.ps1 -SkipBuild -TargetRef headSha guard' -Passed $false -Detail 'Helper Test-LiveReproSkipBuildPackageValid not found.'
    }
    else {
        Invoke-Expression $fnAst.Extent.Text
        $tmpDir = Join-Path $tmpRoot ("qa-harness-t6-" + [guid]::NewGuid().ToString('N'))
        New-Item -ItemType Directory -Path $tmpDir -Force | Out-Null
        try {
            $metaPath = Join-Path $tmpDir '.qa-build-meta.json'
            $curHead = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'

            (@{ headSha = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'; dirtyAppInstall = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMismatch = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $true } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMissingDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $false; isOverlay = $true } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rOverlay = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            'null' | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rNull = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rClean = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            Remove-Item -LiteralPath $metaPath -Force
            $rMissing = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            $ok = (-not $rMismatch.Valid) -and (-not $rDirty.Valid) -and (-not $rMissingDirty.Valid) -and (-not $rOverlay.Valid) -and (-not $rNull.Valid) -and $rClean.Valid -and (-not $rMissing.Valid)
            Add-HarnessTestResult `
                -Id 'T6-M8' `
                -Name 'run-live-repros.ps1 -SkipBuild -TargetRef headSha/dirtyAppInstall guard' `
                -Passed $ok `
                -Detail "mismatch=$($rMismatch.Valid), dirty=$($rDirty.Valid), missingDirty=$($rMissingDirty.Valid), overlay=$($rOverlay.Valid), nullJson=$($rNull.Valid), clean=$($rClean.Valid), missing=$($rMissing.Valid)"
        }
        finally {
            Remove-Item -LiteralPath $tmpDir -Recurse -Force -ErrorAction SilentlyContinue
        }
    }
}
catch {
    Add-HarnessTestResult -Id 'T6-M8' -Name 'run-live-repros.ps1 -SkipBuild -TargetRef headSha guard' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T7 (L4 / W4-4): Tester::buildCleanSnapshotKey() .qa-build-meta.json freshness (uses QA TmpRoot)
# ---------------------------------------------------------------------------
try {
    $tmpProbe = Join-Path $tmpRoot ("qa-harness-t7-" + [guid]::NewGuid().ToString('N') + '.php')
    $tmpPkg = Join-Path $tmpRoot ("qa-harness-t7-pkg-" + [guid]::NewGuid().ToString('N'))
    try {
        New-Item -ItemType Directory -Path (Join-Path $tmpPkg 'application') -Force | Out-Null

        $probePhp = @'
<?php
declare(strict_types=1);
require $argv[1] . '/vendor/autoload.php';

$pkgDir = $argv[2];
$appDir = $pkgDir . '/application';
$metaPath = $pkgDir . '/.qa-build-meta.json';
$fixedMtime = 1700000000;

file_put_contents($metaPath, json_encode(['headSha' => '1111111111', 'version' => '10.1.4']));
touch($appDir, $fixedMtime);
clearstatcache(true, $appDir);
clearstatcache(true, $metaPath);

$refClass = new ReflectionClass(tests\integration\Core\Tester::class);
$tester = $refClass->newInstanceWithoutConstructor();
$prop = $refClass->getProperty('installPath');
$prop->setValue($tester, 'build/test-t7');

$mKey = $refClass->getMethod('buildCleanSnapshotKey');
$k1 = $mKey->invoke($tester, $pkgDir, ['database' => ['dbname' => 't7']]);

// Mutate .qa-build-meta.json while keeping application/ directory mtime identical!
file_put_contents($metaPath, json_encode(['headSha' => '2222222222', 'version' => '10.1.4']));
touch($appDir, $fixedMtime);
clearstatcache(true, $appDir);
clearstatcache(true, $metaPath);

$k2 = $mKey->invoke($tester, $pkgDir, ['database' => ['dbname' => 't7']]);

echo json_encode(['k1' => $k1, 'k2' => $k2, 'changed' => ($k1 !== $k2)]);
'@
        [System.IO.File]::WriteAllText($tmpProbe, $probePhp, [System.Text.UTF8Encoding]::new($false))
        $out = (& $toolchain.PhpBin $tmpProbe $repoRoot $tmpPkg) -join ''
        $parsed = $out | ConvertFrom-Json
        $ok = [bool]$parsed.changed
        Add-HarnessTestResult `
            -Id 'T7-L4' `
            -Name 'Tester::buildCleanSnapshotKey() .qa-build-meta.json freshness' `
            -Passed $ok `
            -Detail "changed=$($parsed.changed) (k1=$($parsed.k1.Substring(0,12)), k2=$($parsed.k2.Substring(0,12)))"
    }
    finally {
        Remove-Item -LiteralPath $tmpProbe -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath $tmpPkg -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T7-L4' -Name 'Tester::buildCleanSnapshotKey() freshness' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T8 (W4-5): verify-change.ps1 Resolve-VcImpactMapping CRM/Meeting/Case/LinkCheck/UserSecurity coverage
# ---------------------------------------------------------------------------
try {
    $vcPath = Join-Path $PSScriptRoot 'verify-change.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Resolve-VcImpactMapping'
    if ($null -eq $fnAst) { throw 'Resolve-VcImpactMapping not found.' }
    Invoke-Expression $fnAst.Extent.Text

    $w4Cases = @(
        @{
            Changed = @('application/Espo/Modules/Crm/Tools/Meeting/Service.php')
            MustContain = @('Event\EventTest.php', 'Tools\Activities\', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Tools/Case/Service.php')
            MustContain = @('UserWorkflowSequenceRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Core/Record/Access/LinkCheck.php')
            MustContain = @('Core\Acl\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Tools/UserSecurity/Password/Service.php')
            MustContain = @('Tools\UserSecurity\PasswordRecoveryTest.php', 'UserSecurity\RevokeAuthenticationTokensTest.php', 'Password\', 'User\', 'Tools\OAuthServer\', 'AclPermissionRegressionTest.php')
        }
    )

    $missingW4 = [System.Collections.Generic.List[string]]::new()
    foreach ($c in $w4Cases) {
        $res = Resolve-VcImpactMapping -ChangedAppFiles $c.Changed -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $joinedFiles = @($res.Files) -join "`n"
        foreach ($needle in $c.MustContain) {
            if ($joinedFiles -notlike "*$needle*") {
                $missingW4.Add("$($c.Changed[0]) -> missing '$needle'")
            }
        }
    }
    Add-HarnessTestResult `
        -Id 'T8-W4-5' `
        -Name 'verify-change.ps1 CRM/Meeting/Case/LinkCheck/UserSecurity impact mapping' `
        -Passed ($missingW4.Count -eq 0) `
        -Detail $(if ($missingW4.Count -eq 0) { 'All 4 Wave-4 CRM/ACL/LinkCheck/UserSecurity impact mappings covered.' } else { $missingW4 -join '; ' })
}
catch {
    Add-HarnessTestResult -Id 'T8-W4-5' -Name 'verify-change.ps1 CRM/Meeting/Case/LinkCheck/UserSecurity impact mapping' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T9 (W4-6): verify-change.ps1 non-*Test.php integration support export + repro-bootstrap.php override
# ---------------------------------------------------------------------------
try {
    $vcPath = Join-Path $PSScriptRoot 'verify-change.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Get-VcTargetIntegrationSupportPaths'
    $helperOk = $false
    $helperDetail = 'Helper Get-VcTargetIntegrationSupportPaths not found'
    if ($null -ne $fnAst) {
        Invoke-Expression $fnAst.Extent.Text
        $sample = @(
            'tests/integration/testClasses/CustomHelper.php',
            'tests/integration/testData/CustomCase/data.json',
            'tests/integration/Espo/Core/Utils/Database/Fields/Base.php',
            'tests/integration/Espo/Record/LinkTest.php',
            'tests/integration/config.php',
            'tests/integration/config-env.php',
            'tests/integration/Core/Tester.php',
            'tests/integration/Core/Registry.php',
            'tests/integration/Core/BaseTestCase.php',
            'tests/unit/Espo/SomeHelper.php'
        )
        $picked = @(Get-VcTargetIntegrationSupportPaths -RelativePaths $sample)
        $helperOk = ($picked -contains 'tests/integration/testClasses/CustomHelper.php') `
            -and ($picked -contains 'tests/integration/testData/CustomCase/data.json') `
            -and ($picked -contains 'tests/integration/Espo/Core/Utils/Database/Fields/Base.php') `
            -and ($picked -notcontains 'tests/integration/Espo/Record/LinkTest.php') `
            -and ($picked -notcontains 'tests/integration/config.php') `
            -and ($picked -notcontains 'tests/integration/config-env.php') `
            -and ($picked -notcontains 'tests/integration/Core/Tester.php') `
            -and ($picked -notcontains 'tests/integration/Core/Registry.php') `
            -and ($picked -notcontains 'tests/integration/Core/BaseTestCase.php') `
            -and ($picked -notcontains 'tests/unit/Espo/SomeHelper.php')
        $helperDetail = "picked=[$($picked -join ', ')]"
    }

    # Real PHP execution test for repro-bootstrap.php ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR
    # verifying BOTH PSR-4 prefixes (`tests\integration\` & `tests\integration\Espo\`) plus repo fallback.
    $tmpOverlayDir = Join-Path $tmpRoot ("qa-harness-t9-" + [guid]::NewGuid().ToString('N'))
    $tmpProbe = Join-Path $tmpRoot ("qa-harness-t9-probe-" + [guid]::NewGuid().ToString('N') + '.php')
    $bootstrapOk = $false
    $bootstrapDetail = ''
    try {
        $probeClassDir = Join-Path $tmpOverlayDir 'testClasses'
        $probeEspoDir = Join-Path $tmpOverlayDir 'Espo\QaProbe'
        New-Item -ItemType Directory -Path $probeClassDir -Force | Out-Null
        New-Item -ItemType Directory -Path $probeEspoDir -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $probeClassDir 'QaWave4OverlayProbe.php'), @'
<?php
declare(strict_types=1);
namespace tests\integration\testClasses;
final class QaWave4OverlayProbe {
    public static function token(): string { return 'w4-overlay-loaded'; }
}
'@, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $probeEspoDir 'QaWave4EspoProbe.php'), @'
<?php
declare(strict_types=1);
namespace tests\integration\Espo\QaProbe;
final class QaWave4EspoProbe {
    public static function token(): string { return 'w4-espo-overlay-loaded'; }
}
'@, [System.Text.UTF8Encoding]::new($false))

        [System.IO.File]::WriteAllText($tmpProbe, @'
<?php
declare(strict_types=1);
require $argv[1] . '/scripts/qa/repro-bootstrap.php';
$exists1 = class_exists(\tests\integration\testClasses\QaWave4OverlayProbe::class);
$token1 = $exists1 ? \tests\integration\testClasses\QaWave4OverlayProbe::token() : '';
$exists2 = class_exists(\tests\integration\Espo\QaProbe\QaWave4EspoProbe::class);
$token2 = $exists2 ? \tests\integration\Espo\QaProbe\QaWave4EspoProbe::token() : '';
$fallbackReg = class_exists(\tests\integration\Core\Registry::class)
    && property_exists(\tests\integration\Core\Registry::class, 'cleanSnapshot');
echo json_encode([
    'exists1' => $exists1,
    'token1' => $token1,
    'exists2' => $exists2,
    'token2' => $token2,
    'fallbackReg' => $fallbackReg,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevIntegOverride = $env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR
        try {
            $env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR = $tmpOverlayDir
            $out = (& $toolchain.PhpBin $tmpProbe $repoRoot) -join ''
            $parsed = $out | ConvertFrom-Json
            $bootstrapOk = [bool]$parsed.exists1 -and ($parsed.token1 -eq 'w4-overlay-loaded') `
                -and [bool]$parsed.exists2 -and ($parsed.token2 -eq 'w4-espo-overlay-loaded') `
                -and [bool]$parsed.fallbackReg
            $bootstrapDetail = "root=$($parsed.token1), espo=$($parsed.token2), fallbackReg=$($parsed.fallbackReg)"
        }
        finally {
            if ($null -eq $prevIntegOverride) { Remove-Item Env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR -ErrorAction SilentlyContinue } else { $env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR = $prevIntegOverride }
        }
    }
    finally {
        Remove-Item -LiteralPath $tmpOverlayDir -Recurse -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath $tmpProbe -Force -ErrorAction SilentlyContinue
    }

    $ok = $helperOk -and $bootstrapOk
    Add-HarnessTestResult `
        -Id 'T9-W4-6' `
        -Name 'verify-change.ps1 non-*Test.php support export & repro-bootstrap override' `
        -Passed $ok `
        -Detail "helperOk=$helperOk ($helperDetail); bootstrapOk=$bootstrapOk ($bootstrapDetail)"
}
catch {
    Add-HarnessTestResult -Id 'T9-W4-6' -Name 'verify-change.ps1 non-*Test.php support export & repro-bootstrap override' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T10 (W4-8): Tester::shouldSkipFullReset() missing installPath guard + docs/QA.md -SkipBuild doc parity
# ---------------------------------------------------------------------------
try {
    $tmpProbe = Join-Path $tmpRoot ("qa-harness-t10-" + [guid]::NewGuid().ToString('N') + '.php')
    $tmpInstall = Join-Path $tmpRoot ("qa-harness-t10-install-" + [guid]::NewGuid().ToString('N'))
    $testerOk = $false
    $testerDetail = ''
    try {
        $probePhp = @'
<?php
declare(strict_types=1);
require $argv[1] . '/vendor/autoload.php';

$installDir = $argv[2];
$refClass = new ReflectionClass(tests\integration\Core\Tester::class);
if (!$refClass->hasMethod('shouldSkipFullReset')) {
    echo json_encode(['hasMethod' => false]);
    exit(0);
}
$tester = $refClass->newInstanceWithoutConstructor();
$propInstall = $refClass->getProperty('installPath');
$propInstall->setValue($tester, $installDir);
$propParams = $refClass->getProperty('params');
$propParams->setValue($tester, []);

$m = $refClass->getMethod('shouldSkipFullReset');
$cfg = ['lastModifiedTime' => 1700000000, 'lastBuildToken' => 'tok-abc'];

// Case 1: installPath does NOT exist -> MUST return false (force fullReset)
$skipWhenMissing = $m->invoke($tester, $cfg, 1700000000, 'tok-abc');

// Case 2: installPath exists with bootstrap.php + application/ -> MUST return true
mkdir($installDir . '/application', 0777, true);
file_put_contents($installDir . '/bootstrap.php', "<?php\n");
$skipWhenPresent = $m->invoke($tester, $cfg, 1700000000, 'tok-abc');

// Case 3: bootstrap.php deleted while dir remains -> MUST return false
unlink($installDir . '/bootstrap.php');
$skipWhenNoBootstrap = $m->invoke($tester, $cfg, 1700000000, 'tok-abc');

echo json_encode([
    'hasMethod' => true,
    'skipWhenMissing' => $skipWhenMissing,
    'skipWhenPresent' => $skipWhenPresent,
    'skipWhenNoBootstrap' => $skipWhenNoBootstrap,
]);
'@
        [System.IO.File]::WriteAllText($tmpProbe, $probePhp, [System.Text.UTF8Encoding]::new($false))
        $out = (& $toolchain.PhpBin $tmpProbe $repoRoot $tmpInstall) -join ''
        $parsed = $out | ConvertFrom-Json
        if (-not [bool]$parsed.hasMethod) {
            $testerOk = $false
            $testerDetail = 'Tester::shouldSkipFullReset() not found (reset() skips fullReset even when build/test is missing)'
        }
        else {
            $testerOk = (-not [bool]$parsed.skipWhenMissing) -and [bool]$parsed.skipWhenPresent -and (-not [bool]$parsed.skipWhenNoBootstrap)
            $testerDetail = "missing=$($parsed.skipWhenMissing), present=$($parsed.skipWhenPresent), noBootstrap=$($parsed.skipWhenNoBootstrap)"
        }
    }
    finally {
        Remove-Item -LiteralPath $tmpProbe -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath $tmpInstall -Recurse -Force -ErrorAction SilentlyContinue
    }

    $qaDoc = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw
    $skipBuildLines = @($qaDoc -split "`r?`n" | Where-Object { $_.TrimStart().StartsWith('- `-SkipBuild`') })
    $liveReproSkipLine = $skipBuildLines | Where-Object { $_ -match 'TargetRef' } | Select-Object -First 1
    $hasStaleSkipClaim = ($qaDoc -match '跳过构建新鲜度校验直接复用')
    $docAccurate = (-not [string]::IsNullOrWhiteSpace($liveReproSkipLine)) `
        -and (-not $hasStaleSkipClaim) `
        -and ($liveReproSkipLine -match '\.qa-build-meta\.json') `
        -and ($liveReproSkipLine -match 'dirtyAppInstall') `
        -and ($liveReproSkipLine -match 'headSha')

    $ok = $testerOk -and $docAccurate
    Add-HarnessTestResult `
        -Id 'T10-W4-8' `
        -Name 'Tester missing-installPath fullReset guard & docs/QA.md -SkipBuild accuracy' `
        -Passed $ok `
        -Detail "testerOk=$testerOk ($testerDetail); docAccurate=$docAccurate"
}
catch {
    Add-HarnessTestResult -Id 'T10-W4-8' -Name 'Tester missing-installPath fullReset guard & docs/QA.md -SkipBuild accuracy' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T11 (W5-1 / W6-6 / W6-8): check-env.php real bcdiv + GD FreeType (imagettftext) + GD PNG (imagepng) enforcement
# ---------------------------------------------------------------------------
try {
    $checkEnvPhpPath = Join-Path $PSScriptRoot 'check-env.php'
    $invokeCheckEnvJson = {
        param([string[]]$PhpExtraArgs)
        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw = @(& $toolchain.PhpBin @PhpExtraArgs $checkEnvPhpPath 2>&1)
            $code = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }
        $stdoutText = (@($raw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
        $sIdx = $stdoutText.IndexOf('{')
        $eIdx = $stdoutText.LastIndexOf('}')
        if ($sIdx -lt 0 -or $eIdx -le $sIdx) {
            throw "check-env.php produced no parseable JSON payload (exit=$code)."
        }
        $parsed = $stdoutText.Substring($sIdx, $eIdx - $sIdx + 1) | ConvertFrom-Json
        return [PSCustomObject]@{ ExitCode = $code; Json = $parsed }
    }

    $normRes = & $invokeCheckEnvJson @()
    $noBcRes = & $invokeCheckEnvJson @('-d', 'disable_functions=bcdiv')
    $noBcFullRes = & $invokeCheckEnvJson @('-d', 'disable_functions=bcadd,bcsub,bccomp')
    $noFtRes = & $invokeCheckEnvJson @('-d', 'disable_functions=imagettftext')
    $noPngRes = & $invokeCheckEnvJson @('-d', 'disable_functions=imagepng')

    $normCap = @($normRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noBcCap = @($noBcRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noBcFullCap = @($noBcFullRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noFtCap = @($noFtRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noPngCap = @($noPngRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1

    $normOk = ($normRes.ExitCode -eq 0) -and [bool]$normRes.Json.ok -and ($null -ne $normCap) -and ($normCap.status -eq 'PASS')
    $noBcFailed = ($noBcRes.ExitCode -ne 0) -and (-not [bool]$noBcRes.Json.ok) -and ($null -ne $noBcCap) -and ($noBcCap.status -eq 'FAIL') -and ($noBcCap.value -match 'bcdiv')
    $noBcFullFailed = ($noBcFullRes.ExitCode -ne 0) -and (-not [bool]$noBcFullRes.Json.ok) -and ($null -ne $noBcFullCap) -and ($noBcFullCap.status -eq 'FAIL') -and ($noBcFullCap.value -match 'bcadd') -and ($noBcFullCap.value -match 'bcsub') -and ($noBcFullCap.value -match 'bccomp')
    $noFtFailed = ($noFtRes.ExitCode -ne 0) -and (-not [bool]$noFtRes.Json.ok) -and ($null -ne $noFtCap) -and ($noFtCap.status -eq 'FAIL') -and ($noFtCap.value -match 'imagettftext')
    $noPngFailed = ($noPngRes.ExitCode -ne 0) -and (-not [bool]$noPngRes.Json.ok) -and ($null -ne $noPngCap) -and ($noPngCap.status -eq 'FAIL') -and ($noPngCap.value -match 'imagepng')

    $ok = $normOk -and $noBcFailed -and $noBcFullFailed -and $noFtFailed -and $noPngFailed
    Add-HarnessTestResult `
        -Id 'T11-W5-1' `
        -Name 'check-env.php real bcmath (5 funcs) + GD FreeType/PNG capability enforcement' `
        -Passed $ok `
        -Detail "normalOk=$normOk, disabledBcdivFails=$noBcFailed, disabledBcaddSubCompFails=$noBcFullFailed, disabledImagettftextFails=$noFtFailed, disabledImagepngFails=$noPngFailed"
}
catch {
    Add-HarnessTestResult -Id 'T11-W5-1' -Name 'check-env.php real bcmath (5 funcs) + GD FreeType/PNG capability enforcement' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T12 (W7-1): Skipped-test vacuous PASS rejection (generate-report, run-regression, verify-change)
# ---------------------------------------------------------------------------
try {
    $t12Dir = Join-Path $tmpRoot ("qa-harness-t12-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t12Dir -Force | Out-Null
    try {
        $allSkipXml = Join-Path $t12Dir 'all-skipped.xml'
        $partSkipXml = Join-Path $t12Dir 'part-skipped.xml'
        $allSkipMd = Join-Path $t12Dir 'all-skipped.md'
        $partSkipMd = Join-Path $t12Dir 'part-skipped.md'
        @'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites><testsuite name="all-skip" tests="2" assertions="0" errors="0" failures="0" skipped="2" time="0.01"><testcase classname="T" name="testA" time="0.005"><skipped message="env missing"/></testcase><testcase classname="T" name="testB" time="0.005"><skipped message="env missing"/></testcase></testsuite></testsuites>
'@ | Set-Content -LiteralPath $allSkipXml -Encoding UTF8
        @'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites><testsuite name="part-skip" tests="2" assertions="1" errors="0" failures="0" skipped="1" time="0.01"><testcase classname="T" name="testA" assertions="1" time="0.005"/><testcase classname="T" name="testB" time="0.005"><skipped message="env missing"/></testcase></testsuite></testsuites>
'@ | Set-Content -LiteralPath $partSkipXml -Encoding UTF8

        $genReportPath = Join-Path $PSScriptRoot 'generate-report.ps1'
        & $genReportPath -JunitFiles @($allSkipXml) -OutputPath $allSkipMd | Out-Null
        & $genReportPath -JunitFiles @($partSkipXml) -OutputPath $partSkipMd | Out-Null
        $allSkipReport = Get-Content -LiteralPath $allSkipMd -Raw -Encoding UTF8
        $partSkipReport = Get-Content -LiteralPath $partSkipMd -Raw -Encoding UTF8

        $repAllSkipFails = ($allSkipReport -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($allSkipReport -match '\|\s*all-skip\s*\|[^|]+\|[^|]+\|[^|]+\|[^|]+\|[^|]+\|[^|]+\|\s*FAIL\s*\|')
        $repPartSkipFails = ($partSkipReport -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($partSkipReport -match '\|\s*part-skip\s*\|[^|]+\|[^|]+\|[^|]+\|[^|]+\|[^|]+\|[^|]+\|\s*FAIL\s*\|')

        $hasGateHelper = $null -ne (Get-Command -Name 'Test-QaSuiteSummaryPassed' -ErrorAction SilentlyContinue)
        $gateHelperOk = $false
        if ($hasGateHelper) {
            $gAllSkip = Test-QaSuiteSummaryPassed -ExitCode 0 -Total 2 -Passed 0 -Failed 0 -Errors 0 -Skipped 2 -ParseError $false
            $gPartSkip = Test-QaSuiteSummaryPassed -ExitCode 0 -Total 2 -Passed 1 -Failed 0 -Errors 0 -Skipped 1 -ParseError $false
            $gClean = Test-QaSuiteSummaryPassed -ExitCode 0 -Total 2 -Passed 2 -Failed 0 -Errors 0 -Skipped 0 -ParseError $false
            $gateHelperOk = (-not $gAllSkip) -and (-not $gPartSkip) -and $gClean
        }

        $rrSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8
        $vcSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-change.ps1') -Raw -Encoding UTF8
        $rrWired = ([regex]::Matches($rrSrc, 'Test-QaSuiteSummaryPassed').Count -ge 3)
        $vcUnitWired = ($vcSrc -match '\$unitOk\s*=\s*Test-QaSuiteSummaryPassed')

        $ok = $repAllSkipFails -and $repPartSkipFails -and $gateHelperOk -and $rrWired -and $vcUnitWired
        Add-HarnessTestResult `
            -Id 'T12-W7-1' `
            -Name 'Skipped-test vacuous PASS rejection across generate-report, run-regression & verify-change' `
            -Passed $ok `
            -Detail "repAllSkipFails=$repAllSkipFails, repPartSkipFails=$repPartSkipFails, gateHelperOk=$gateHelperOk, rrWired=$rrWired, vcUnitWired=$vcUnitWired"
    }
    finally {
        Remove-Item -LiteralPath $t12Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T12-W7-1' -Name 'Skipped-test vacuous PASS rejection across generate-report, run-regression & verify-change' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T13 (W7-2 / W8-2): Port- & run-scoped MariaDB, smoke, and repro scratch dirs
# ---------------------------------------------------------------------------
try {
    $defCmd = Get-Command -Name 'Get-QaDefaults' -ErrorAction Stop
    $hasDbPortParam = $defCmd.Parameters.ContainsKey('DbPort')
    $hasHttpPortParam = $defCmd.Parameters.ContainsKey('HttpPort')
    $portIsolationOk = $false
    $httpSmokeIsolationOk = $false
    if ($hasDbPortParam) {
        $d3307 = Get-QaDefaults -DbPort 3307
        $d3308 = Get-QaDefaults -DbPort 3308
        $portIsolationOk = ($d3307.MariaDbDataDir -like '*espocrm-qa-mariadb-data') `
            -and ($d3308.MariaDbDataDir -like '*espocrm-qa-mariadb-data-3308') `
            -and ($d3307.MariaDbTmpDir -ne $d3308.MariaDbTmpDir) `
            -and ($d3308.MariaDbTmpDir -like '*espocrm-qa-mariadb-tmp-3308')
    }
    if ($hasDbPortParam -and $hasHttpPortParam) {
        $dHttp8081 = Get-QaDefaults -DbPort 3307 -HttpPort 8081
        $dHttp8082 = Get-QaDefaults -DbPort 3308 -HttpPort 8082
        $httpSmokeIsolationOk = ($dHttp8081.HttpPort -eq 8081) `
            -and ($dHttp8082.HttpPort -eq 8082) `
            -and ($dHttp8081.InstallSmokeDir -like '*espocrm-qa-install-smoke') `
            -and ($dHttp8082.InstallSmokeDir -like '*espocrm-qa-install-smoke-8082') `
            -and ($dHttp8081.InstallSmokeDir -ne $dHttp8082.InstallSmokeDir)
    }

    $startDbAst = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'common.ps1') -FunctionName 'Start-QaMariaDb'
    $startDbPortInitLog = ($null -ne $startDbAst) -and ($startDbAst.Extent.Text -match 'espocrm-qa-mariadb-\$Port-init\.log') -and ($startDbAst.Extent.Text -match 'Get-QaDefaults\s+-DbPort\s+\$Port')

    $callersMissingPort = [System.Collections.Generic.List[string]]::new()
    foreach ($scriptName in @('run-regression.ps1', 'http-smoke.ps1', 'verify-change.ps1', 'verify-repro.ps1', 'run-live-repros.ps1')) {
        $src = Get-Content -LiteralPath (Join-Path $PSScriptRoot $scriptName) -Raw -Encoding UTF8
        if ($src -notmatch 'Get-QaDefaults\s+-DbPort\s+\$DbPort') {
            $callersMissingPort.Add($scriptName)
        }
    }
    $rrSrcT13 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8
    $rrPassesHttpPort = $rrSrcT13 -match 'Get-QaDefaults\s+-DbPort\s+\$DbPort\s+-HttpPort\s+\$HttpPort'

    $httpSmokeSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'http-smoke.ps1') -Raw -Encoding UTF8
    $smokeDirPortScoped = $httpSmokeSrc -match 'espocrm-qa-http-smoke-\$HttpPort'

    $rlrSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-live-repros.ps1') -Raw -Encoding UTF8
    $rlrDirScoped = ($rlrSrc -match 'build\\repro-live-\$DbPort-p\$PID') -and ($rlrSrc -notmatch "Join-Path\s+\`$repoRoot\s+'build\\repro-live'")

    $vrSrcT13 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw -Encoding UTF8
    $vrUnfixedScoped = $vrSrcT13 -match 'espocrm-qa-unfixed-\$shortSha-\$runId'

    $vcReproFnAst = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcLiveBugReproOnPackage'
    $vcReproDirScoped = ($null -ne $vcReproFnAst) -and ($vcReproFnAst.Extent.Text -match 'build\\repro-vc-\$RefLabel-\$')

    $legacyInitLogRefs = [System.Collections.Generic.List[string]]::new()
    foreach ($psFile in (Get-ChildItem -LiteralPath $PSScriptRoot -Filter '*.ps1' -File)) {
        if ($psFile.Name -ieq 'test-qa-harness.ps1') { continue }
        $psContent = Get-Content -LiteralPath $psFile.FullName -Raw -Encoding UTF8
        if ($psContent -match 'espocrm-qa-mariadb-init\.log') {
            $legacyInitLogRefs.Add($psFile.Name)
        }
    }

    $ok = $hasDbPortParam -and $hasHttpPortParam -and $portIsolationOk -and $httpSmokeIsolationOk `
        -and $startDbPortInitLog -and ($callersMissingPort.Count -eq 0) -and $rrPassesHttpPort `
        -and $smokeDirPortScoped -and $rlrDirScoped -and $vrUnfixedScoped -and $vcReproDirScoped `
        -and ($legacyInitLogRefs.Count -eq 0)
    Add-HarnessTestResult `
        -Id 'T13-W7-2' `
        -Name 'Port- & run-scoped MariaDB, smoke, and repro scratch dir isolation' `
        -Passed $ok `
        -Detail "hasDbPort=$hasDbPortParam, hasHttpPort=$hasHttpPortParam, portIso=$portIsolationOk, httpIso=$httpSmokeIsolationOk, rrHttpPort=$rrPassesHttpPort, rlrScoped=$rlrDirScoped, vrScoped=$vrUnfixedScoped, vcReproScoped=$vcReproDirScoped, missingCallers=[$($callersMissingPort -join ', ')], legacyInit=[$($legacyInitLogRefs -join ', ')]"
}
catch {
    Add-HarnessTestResult -Id 'T13-W7-2' -Name 'Port- & run-scoped MariaDB, smoke, and repro scratch dir isolation' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T14 (W7-4): MultiProcessConcurrentWriteRegressionTest PSR-4 ConcurrentWorker resolution
# ---------------------------------------------------------------------------
try {
    $t14Dir = Join-Path $tmpRoot ("qa-harness-t14-" + [guid]::NewGuid().ToString('N'))
    $exportedTestDir = Join-Path $t14Dir 'target-tests\tests\integration\Espo\QaRegression'
    $overrideIntegDir = Join-Path $t14Dir 'override-integ'
    $overrideWorkerDir = Join-Path $overrideIntegDir 'testClasses\Qa'
    New-Item -ItemType Directory -Path $exportedTestDir, $overrideWorkerDir -Force | Out-Null
    try {
        $origTestPath = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\MultiProcessConcurrentWriteRegressionTest.php'
        $exportedTestPath = Join-Path $exportedTestDir 'MultiProcessConcurrentWriteRegressionTest.php'
        Copy-Item -LiteralPath $origTestPath -Destination $exportedTestPath -Force

        $overrideWorkerPath = Join-Path $overrideWorkerDir 'ConcurrentWorker.php'
        @'
<?php
declare(strict_types=1);
namespace tests\integration\testClasses\Qa;
final class ConcurrentWorker {}
'@ | Set-Content -LiteralPath $overrideWorkerPath -Encoding UTF8

        $probePhp = Join-Path $t14Dir 'probe-w7-4.php'
        @'
<?php
declare(strict_types=1);
require $argv[1];
require $argv[2];
$cls = \tests\integration\Espo\QaRegression\MultiProcessConcurrentWriteRegressionTest::class;
if (!method_exists($cls, 'resolveWorkerScriptPath')) {
    echo json_encode(['hasMethod' => false, 'path' => null]);
    exit(0);
}
echo json_encode(['hasMethod' => true, 'path' => $cls::resolveWorkerScriptPath()]);
'@ | Set-Content -LiteralPath $probePhp -Encoding UTF8

        $bootstrapPath = Join-Path $PSScriptRoot 'repro-bootstrap.php'
        $expectedRepoWorker = (Resolve-Path (Join-Path $repoRoot 'tests\integration\testClasses\Qa\ConcurrentWorker.php')).Path
        $expectedOverrideWorker = (Resolve-Path $overrideWorkerPath).Path

        $prevIntegEnv = [Environment]::GetEnvironmentVariable('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR', 'Process')
        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            Remove-Item Env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR -ErrorAction SilentlyContinue
            $outRepo = (@(& $toolchain.PhpBin $probePhp $bootstrapPath $exportedTestPath 2>&1) -join "`n").Trim()
            $codeRepo = $LASTEXITCODE

            $env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR = $overrideIntegDir
            $outOver = (@(& $toolchain.PhpBin $probePhp $bootstrapPath $exportedTestPath 2>&1) -join "`n").Trim()
            $codeOver = $LASTEXITCODE
        }
        finally {
            [Environment]::SetEnvironmentVariable('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR', $prevIntegEnv, 'Process')
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }

        $resRepo = if ($codeRepo -eq 0) { $outRepo | ConvertFrom-Json } else { $null }
        $resOver = if ($codeOver -eq 0) { $outOver | ConvertFrom-Json } else { $null }

        $repoResolvedOk = ($null -ne $resRepo) -and [bool]$resRepo.hasMethod -and ([string]$resRepo.path -ieq $expectedRepoWorker)
        $overrideResolvedOk = ($null -ne $resOver) -and [bool]$resOver.hasMethod -and ([string]$resOver.path -ieq $expectedOverrideWorker)

        $gotRepoPath = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['path']) { [string]$resRepo.path } else { "<exit=$codeRepo>" }
        $gotOverPath = if ($null -ne $resOver -and $null -ne $resOver.PSObject.Properties['path']) { [string]$resOver.path } else { "<exit=$codeOver>" }
        $ok = $repoResolvedOk -and $overrideResolvedOk
        Add-HarnessTestResult `
            -Id 'T14-W7-4' `
            -Name 'MultiProcessConcurrentWriteRegressionTest PSR-4 ConcurrentWorker overlay resolution' `
            -Passed $ok `
            -Detail "repoResolvedOk=$repoResolvedOk (got=$gotRepoPath), overrideResolvedOk=$overrideResolvedOk (got=$gotOverPath)"
    }
    finally {
        Remove-Item -LiteralPath $t14Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T14-W7-4' -Name 'MultiProcessConcurrentWriteRegressionTest PSR-4 ConcurrentWorker overlay resolution' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T15 (W7-5): http-smoke.ps1 negative auth/ACL body non-leakage & S4a DB non-persistence
# ---------------------------------------------------------------------------
try {
    $httpSmokePath = Join-Path $PSScriptRoot 'http-smoke.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $httpSmokePath -FunctionName 'Test-QaSmokeDeniedResponse'
    $helperOk = $false
    if ($null -ne $fnAst) {
        Invoke-Expression $fnAst.Extent.Text
        $r401Leak = Test-QaSmokeDeniedResponse -Response ([PSCustomObject]@{ StatusCode = 401; Body = '{"user":{"userName":"admin"},"token":"secret"}' }) -ExpectedStatus 401 -ForbiddenPatterns @('"userName"\s*:', '"token"\s*:')
        $r401Clean = Test-QaSmokeDeniedResponse -Response ([PSCustomObject]@{ StatusCode = 401; Body = '' }) -ExpectedStatus 401 -ForbiddenPatterns @('"userName"\s*:', '"token"\s*:')
        $r403Leak = Test-QaSmokeDeniedResponse -Response ([PSCustomObject]@{ StatusCode = 403; Body = '{"id":"leaked-id","name":"Admin Owned Smoke"}' }) -ExpectedStatus 403 -ForbiddenLiterals @('Admin Owned Smoke', 'leaked-id')
        $r403Clean = Test-QaSmokeDeniedResponse -Response ([PSCustomObject]@{ StatusCode = 403; Body = '{"message":"Forbidden"}' }) -ExpectedStatus 403 -ForbiddenLiterals @('Admin Owned Smoke', 'leaked-id')
        $helperOk = (-not $r401Leak.Passed) -and $r401Clean.Passed -and (-not $r403Leak.Passed) -and $r403Clean.Passed
    }

    $httpSmokeAst = Parse-PowerShellAst -ScriptPath $httpSmokePath
    $wiredCalls = @($httpSmokeAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Test-QaSmokeDeniedResponse'
    }, $true))
    $wiredCount = $wiredCalls.Count
    $httpSmokeSrc = Get-Content -LiteralPath $httpSmokePath -Raw -Encoding UTF8
    $hasS4aVerify = ($httpSmokeSrc -match 'S4a-verify') -and ($httpSmokeSrc -match 'Forbidden%20Acct')
    $s4dChecksRealName = ($httpSmokeSrc -match "-ForbiddenLiterals\s+@\(\`$acctId,\s*'QA Smoke Corp'\)") -and ($httpSmokeSrc -notmatch "'Smoke Updated'")

    $ok = ($null -ne $fnAst) -and $helperOk -and ($wiredCount -ge 7) -and $hasS4aVerify -and $s4dChecksRealName
    Add-HarnessTestResult `
        -Id 'T15-W7-5' `
        -Name 'http-smoke.ps1 negative auth/ACL body non-leakage, S4d literal & S4a DB check' `
        -Passed $ok `
        -Detail "hasHelper=$($null -ne $fnAst), helperOk=$helperOk, wiredChecks=$wiredCount, hasS4aVerify=$hasS4aVerify, s4dChecksRealName=$s4dChecksRealName"
}
catch {
    Add-HarnessTestResult -Id 'T15-W7-5' -Name 'http-smoke.ps1 negative auth/ACL body non-leakage & S4a DB non-persistence' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T16 (W7-6): verify-change.ps1 Parse-VcJunitXml XML root-element validation
# ---------------------------------------------------------------------------
try {
    $t16Dir = Join-Path $tmpRoot ("qa-harness-t16-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t16Dir -Force | Out-Null
    try {
        $vcPath = Join-Path $PSScriptRoot 'verify-change.ps1'
        $parseFnAst = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Parse-VcJunitXml'
        if ($null -eq $parseFnAst) { throw 'Parse-VcJunitXml not found.' }
        Invoke-Expression $parseFnAst.Extent.Text

        $badErrXml = Join-Path $t16Dir 'bad-error.xml'
        $badHtmlXml = Join-Path $t16Dir 'bad-html.xml'
        $goodXml = Join-Path $t16Dir 'good.xml'
        '<error><msg>crash</msg></error>' | Set-Content -LiteralPath $badErrXml -Encoding UTF8
        '<html><body><testcase classname="Fake" name="testX"><failure>boom</failure></testcase></body></html>' | Set-Content -LiteralPath $badHtmlXml -Encoding UTF8
        '<testsuites><testsuite name="ok" tests="1"><testcase classname="T" name="testOk"/></testsuite></testsuites>' | Set-Content -LiteralPath $goodXml -Encoding UTF8

        $rBadErr = Parse-VcJunitXml -Path $badErrXml
        $rBadHtml = Parse-VcJunitXml -Path $badHtmlXml
        $rGood = Parse-VcJunitXml -Path $goodXml

        $ok = [bool]$rBadErr.ParseError -and [bool]$rBadHtml.ParseError -and (-not [bool]$rGood.ParseError) -and ($rGood.Total -eq 1)
        Add-HarnessTestResult `
            -Id 'T16-W7-6' `
            -Name 'verify-change.ps1 Parse-VcJunitXml XML root-element validation' `
            -Passed $ok `
            -Detail "badErrParseError=$($rBadErr.ParseError), badHtmlParseError=$($rBadHtml.ParseError), goodParseError=$($rGood.ParseError) (total=$($rGood.Total))"
    }
    finally {
        Remove-Item -LiteralPath $t16Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T16-W7-6' -Name 'verify-change.ps1 Parse-VcJunitXml XML root-element validation' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T17 (W8-3): verify-change.ps1 ref-isolation (unit dirty-tree scrub & Check-3 deleted-test exclusion)
# ---------------------------------------------------------------------------
try {
    $t17Dir = Join-Path $tmpRoot ("qa-harness-t17-" + [guid]::NewGuid().ToString('N'))
    $fakeRepo = Join-Path $t17Dir 'repo'
    $fakePkg = Join-Path $t17Dir 'pkg'
    $fakeDest = Join-Path $t17Dir 'unit-work'
    New-Item -ItemType Directory -Path $fakeRepo, $fakePkg, $fakeDest -Force | Out-Null
    try {
        $vcPath = Join-Path $PSScriptRoot 'verify-change.ps1'

        # Part A: Real git repo dirty-tree scrub test for Initialize-VcUnitWorkDir
        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $null = & git -C $fakeRepo init -q 2>&1
            $null = & git -C $fakeRepo config user.email 'qa@example.test' 2>&1
            $null = & git -C $fakeRepo config user.name 'QA Harness' 2>&1
            New-Item -ItemType Directory -Path (Join-Path $fakeRepo 'tests\unit'), (Join-Path $fakeRepo 'tests\integration\testClasses') -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'tests\unit\TrackedTest.php'), "<?php // COMMITTED_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'tests\integration\testClasses\Helper.php'), "<?php // HELPER_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'phpunit.xml'), "<phpunit/>`n", [System.Text.UTF8Encoding]::new($false))
            $null = & git -C $fakeRepo add -A 2>&1
            $null = & git -C $fakeRepo commit -q -m 'v1' 2>&1
            $headShaFake = ((& git -C $fakeRepo rev-parse HEAD 2>&1) -join '').Trim()
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }

        # Introduce dirty local edit + untracked leak + preserved local repro test in working tree
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'tests\unit\TrackedTest.php'), "<?php // DIRTY_LOCAL_EDIT`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'tests\integration\testClasses\Helper.php'), "<?php // DIRTY_HELPER_EDIT`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'tests\unit\UntrackedLeakTest.php'), "<?php // UNTRACKED_LEAK`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo 'tests\unit\LocalReproTest.php'), "<?php // PRESERVED_LOCAL_REPRO`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakePkg 'marker.txt'), "pkg`n", [System.Text.UTF8Encoding]::new($false))

        # Run Initialize-VcUnitWorkDir in a clean child scope bound to $fakeRepo
        $fnInvokeGit = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Invoke-VcGit'
        $fnExportBlob = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Export-VcGitBlob'
        $fnTestObj = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Test-VcGitObjectExists'
        $fnInitUnit = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Initialize-VcUnitWorkDir'
        if ($null -eq $fnInvokeGit -or $null -eq $fnExportBlob -or $null -eq $fnTestObj -or $null -eq $fnInitUnit) {
            throw 'Required verify-change.ps1 unit-workdir helper functions not found.'
        }

        $unitScrubResult = & {
            $repoRoot = $fakeRepo
            function Write-VcLog { param([string]$Message, [string]$Color = 'White') }
            Invoke-Expression $fnInvokeGit.Extent.Text
            Invoke-Expression $fnExportBlob.Extent.Text
            Invoke-Expression $fnTestObj.Extent.Text
            Invoke-Expression $fnInitUnit.Extent.Text
            Initialize-VcUnitWorkDir `
                -PackageSourceDir $fakePkg `
                -DestinationDir $fakeDest `
                -RefSha $headShaFake `
                -HeadSha $headShaFake `
                -PreserveRelPath 'tests/unit/LocalReproTest.php'
            $trackedOut = Get-Content -LiteralPath (Join-Path $fakeDest 'tests\unit\TrackedTest.php') -Raw -Encoding UTF8
            $helperOut = Get-Content -LiteralPath (Join-Path $fakeDest 'tests\integration\testClasses\Helper.php') -Raw -Encoding UTF8
            $untrackedPresent = Test-Path -LiteralPath (Join-Path $fakeDest 'tests\unit\UntrackedLeakTest.php')
            $preservedPresent = Test-Path -LiteralPath (Join-Path $fakeDest 'tests\unit\LocalReproTest.php')
            return [PSCustomObject]@{
                TrackedClean     = ($trackedOut -match 'COMMITTED_V1') -and ($trackedOut -notmatch 'DIRTY_LOCAL_EDIT')
                HelperClean      = ($helperOut -match 'HELPER_V1') -and ($helperOut -notmatch 'DIRTY_HELPER_EDIT')
                UntrackedRemoved = (-not $untrackedPresent)
                ReproPreserved   = $preservedPresent
            }
        }
        $partAOk = $unitScrubResult.TrackedClean -and $unitScrubResult.HelperClean -and $unitScrubResult.UntrackedRemoved -and $unitScrubResult.ReproPreserved

        # Part B: Check-3 deleted integration test exclusion when TargetRef != HEAD
        $fnSelectCheck3 = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Select-VcCheck3IntegrationFiles'
        $partBOk = $false
        $partBDetail = 'Select-VcCheck3IntegrationFiles not found'
        if ($null -ne $fnSelectCheck3) {
            Invoke-Expression $fnSelectCheck3.Extent.Text
            $impKeep = Join-Path $repoRoot 'tests\integration\Espo\Core\KeepTest.php'
            $impMod = Join-Path $repoRoot 'tests\integration\Espo\Core\ModTest.php'
            $impDel = Join-Path $repoRoot 'tests\integration\Espo\Core\DeletedInTargetTest.php'
            $impDup = Join-Path $repoRoot 'tests\integration\Espo\Core\AlreadyRunTest.php'
            $impQaReg = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\AclPermissionRegressionTest.php'
            $sel = Select-VcCheck3IntegrationFiles `
                -ImpactFiles @($impKeep, $impMod, $impDel, $impDup, $impQaReg) `
                -RepoRootPath $repoRoot `
                -AlreadyRunRelPaths @('tests/integration/Espo/Core/AlreadyRunTest.php') `
                -NeedsTargetOverlay $true `
                -HeadToTargetModifiedRelPaths @('tests/integration/Espo/Core/ModTest.php') `
                -HeadToTargetDeletedRelPaths @('tests/integration/Espo/Core/DeletedInTargetTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php')
            $vcSrcT17 = Get-Content -LiteralPath $vcPath -Raw -Encoding UTF8
            $wiredDiffD = ($vcSrcT17 -match '--diff-filter=D') -and ($vcSrcT17 -match 'Select-VcCheck3IntegrationFiles')
            $qaRegPreserved = ($sel.LocalFiles -contains $impQaReg) -and ($sel.SkippedDeletedRelPaths -notcontains 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php')
            $partBOk = ($sel.LocalFiles.Count -eq 2) -and ($sel.LocalFiles -contains $impKeep) -and $qaRegPreserved `
                -and ($sel.ExportRelPaths.Count -eq 1) -and ($sel.ExportRelPaths[0] -eq 'tests/integration/Espo/Core/ModTest.php') `
                -and ($sel.SkippedDeletedRelPaths.Count -eq 1) -and ($sel.SkippedDeletedRelPaths[0] -eq 'tests/integration/Espo/Core/DeletedInTargetTest.php') `
                -and $wiredDiffD
            $partBDetail = "local=$($sel.LocalFiles.Count), qaRegPreserved=$qaRegPreserved, export=$($sel.ExportRelPaths.Count), skippedDel=$($sel.SkippedDeletedRelPaths.Count), wiredDiffD=$wiredDiffD"
        }

        $ok = $partAOk -and $partBOk
        Add-HarnessTestResult `
            -Id 'T17-W8-3' `
            -Name 'verify-change.ps1 unit dirty-tree scrub & Check-3 deleted-test exclusion' `
            -Passed $ok `
            -Detail "partA(trackedClean=$($unitScrubResult.TrackedClean), helperClean=$($unitScrubResult.HelperClean), untrackedRemoved=$($unitScrubResult.UntrackedRemoved), reproPreserved=$($unitScrubResult.ReproPreserved)); partB($partBDetail)"
    }
    finally {
        Remove-Item -LiteralPath $t17Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T17-W8-3' -Name 'verify-change.ps1 unit dirty-tree scrub & Check-3 deleted-test exclusion' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T18 (W8-4): Shared Resolve-QaManagedDbHost validation & localhost->127.0.0.1 normalization across all 5 scripts
# ---------------------------------------------------------------------------
try {
    $hasHelper = $null -ne (Get-Command -Name 'Resolve-QaManagedDbHost' -ErrorAction SilentlyContinue)
    $behaviorOk = $false
    $behaviorDetail = 'Resolve-QaManagedDbHost not found'
    if ($hasHelper) {
        $normLocal = Resolve-QaManagedDbHost -DbHost 'localhost'
        $normUpper = Resolve-QaManagedDbHost -DbHost '  LOCALHOST  '
        $normIp = Resolve-QaManagedDbHost -DbHost '127.0.0.1'
        $extAllowed = Resolve-QaManagedDbHost -DbHost 'db.internal.test' -UseExistingDb
        $extRejected = $false
        try {
            $null = Resolve-QaManagedDbHost -DbHost '10.0.0.5'
        }
        catch {
            $extRejected = ($_.Exception.Message -match 'UseExistingDb')
        }
        $emptyRejected = $false
        try {
            $null = Resolve-QaManagedDbHost -DbHost '   '
        }
        catch {
            $emptyRejected = $true
        }
        $behaviorOk = ($normLocal -eq '127.0.0.1') -and ($normUpper -eq '127.0.0.1') -and ($normIp -eq '127.0.0.1') `
            -and ($extAllowed -eq 'db.internal.test') -and $extRejected -and $emptyRejected
        $behaviorDetail = "local=$normLocal, upper=$normUpper, ip=$normIp, extAllowed=$extAllowed, extRejected=$extRejected, emptyRejected=$emptyRejected"
    }

    $missingCallers = [System.Collections.Generic.List[string]]::new()
    foreach ($scriptName in @('run-regression.ps1', 'verify-repro.ps1', 'http-smoke.ps1', 'verify-change.ps1', 'run-live-repros.ps1')) {
        $astObj = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $scriptName)
        $calls = @($astObj.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Resolve-QaManagedDbHost'
        }, $true))
        if ($calls.Count -lt 1) {
            $missingCallers.Add($scriptName)
        }
    }

    $ok = $hasHelper -and $behaviorOk -and ($missingCallers.Count -eq 0)
    Add-HarnessTestResult `
        -Id 'T18-W8-4' `
        -Name 'Resolve-QaManagedDbHost validation & localhost normalization across all 5 scripts' `
        -Passed $ok `
        -Detail "$behaviorDetail; missingCallers=[$($missingCallers -join ', ')]"
}
catch {
    Add-HarnessTestResult -Id 'T18-W8-4' -Name 'Resolve-QaManagedDbHost validation & localhost normalization across all 5 scripts' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T19 (W8-6): check-env.php non-UTC date.timezone WARN, strict -CheckLiveDb checks & docs parity
# ---------------------------------------------------------------------------
try {
    $checkEnvPhpPath = Join-Path $PSScriptRoot 'check-env.php'
    $invokeCheckEnvTz = {
        param([string[]]$PhpExtraArgs)
        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw = @(& $toolchain.PhpBin @PhpExtraArgs $checkEnvPhpPath 2>&1)
            $code = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }
        $stdoutText = (@($raw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
        $sIdx = $stdoutText.IndexOf('{')
        $eIdx = $stdoutText.LastIndexOf('}')
        if ($sIdx -lt 0 -or $eIdx -le $sIdx) {
            throw "check-env.php ($($PhpExtraArgs -join ' ')) produced no parseable JSON (exit=$code)."
        }
        $parsed = $stdoutText.Substring($sIdx, $eIdx - $sIdx + 1) | ConvertFrom-Json
        $tzCheck = @($parsed.checks | Where-Object { $_.name -eq 'PHP date.timezone' }) | Select-Object -First 1
        return [PSCustomObject]@{ ExitCode = $code; Ok = [bool]$parsed.ok; Check = $tzCheck }
    }

    $rUtc = & $invokeCheckEnvTz @('-d', 'date.timezone=UTC')
    $rEtcUtc = & $invokeCheckEnvTz @('-d', 'date.timezone=Etc/UTC')
    $rNonUtcAsia = & $invokeCheckEnvTz @('-d', 'date.timezone=Asia/Shanghai')
    $rNonUtcNy = & $invokeCheckEnvTz @('-d', 'date.timezone=America/New_York')

    $utcOk = ($rUtc.ExitCode -eq 0) -and ($null -ne $rUtc.Check) -and ($rUtc.Check.status -eq 'PASS') `
        -and ($rEtcUtc.ExitCode -eq 0) -and ($null -ne $rEtcUtc.Check) -and ($rEtcUtc.Check.status -eq 'PASS')
    $nonUtcWarns = ($rNonUtcAsia.ExitCode -eq 0) -and ($null -ne $rNonUtcAsia.Check) -and ($rNonUtcAsia.Check.status -eq 'WARN') -and ($rNonUtcAsia.Check.remediation -match 'UTC') `
        -and ($rNonUtcNy.ExitCode -eq 0) -and ($null -ne $rNonUtcNy.Check) -and ($rNonUtcNy.Check.status -eq 'WARN') -and ($rNonUtcNy.Check.value -match 'non-UTC')

    $checkEnvSrc = Get-Content -LiteralPath $checkEnvPhpPath -Raw -Encoding UTF8
    $charsetStrictFail = $checkEnvSrc -match '''name''\s*=>\s*''Live Database Charset''[\s\S]{0,200}''status''\s*=>\s*\$csOk\s*\?\s*''PASS''\s*:\s*''FAIL'''
    $hasMaxPacketCheck = ($checkEnvSrc -match '@@max_allowed_packet') -and ($checkEnvSrc -match 'Live Database Max Allowed Packet')
    $hasInnoDbCheck = ($checkEnvSrc -match 'SHOW ENGINES') -and ($checkEnvSrc -match 'Live Database InnoDB Engine')

    $qaDocT19 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
    $winDocT19 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
    $docsAligned = ($qaDocT19 -match 'max_allowed_packet') -and ($qaDocT19 -match 'InnoDB') `
        -and ($winDocT19 -match 'max_allowed_packet') -and ($winDocT19 -match 'InnoDB')

    $ok = $utcOk -and $nonUtcWarns -and $charsetStrictFail -and $hasMaxPacketCheck -and $hasInnoDbCheck -and $docsAligned
    Add-HarnessTestResult `
        -Id 'T19-W8-6' `
        -Name 'check-env.php non-UTC date.timezone WARN, strict -CheckLiveDb & docs parity' `
        -Passed $ok `
        -Detail "utcOk=$utcOk, nonUtcWarns=$nonUtcWarns (asia=$($rNonUtcAsia.Check.status), ny=$($rNonUtcNy.Check.status)), charsetFail=$charsetStrictFail, maxPacket=$hasMaxPacketCheck, innoDb=$hasInnoDbCheck, docsAligned=$docsAligned"
}
catch {
    Add-HarnessTestResult -Id 'T19-W8-6' -Name 'check-env.php non-UTC date.timezone WARN, strict -CheckLiveDb & docs parity' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T20 (W9-1): Port/PID-scoped TEST_INSTALL_PATH & per-run TEST_CONFIG_PATH across run-regression, verify-change & verify-repro
# ---------------------------------------------------------------------------
try {
    $rrSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8
    $vcSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-change.ps1') -Raw -Encoding UTF8
    $vrSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw -Encoding UTF8

    $rrScoped = ($rrSrc -match 'build/test-\$DbPort-p\$PID') -and ($rrSrc -match 'build/test-\$DbPort-p\$PID-w\$\{wIdx\}') `
        -and ($rrSrc -notmatch "Join-Path\s+\`$repoRoot\s+'build\\test(?:\\|')") `
        -and ($rrSrc -notmatch '"build/test-w\$\{wIdx\}"') `
        -and ($rrSrc -match 'snapshotLogDir\s+\(Join-Path\s+\$singleInstallAbs') `
        -and ($rrSrc -match '\$env:TEST_INSTALL_PATH\s*=') -and ($rrSrc -match '\$env:TEST_CONFIG_PATH\s*=')
    $vcScoped = ($vcSrc -match 'build/test-\$DbPort-p\$PID') -and ($vcSrc -match 'build/test-\$DbPort-p\$PID-w\$\{wIdx\}') `
        -and ($vcSrc -notmatch "-InstallPathForRun\s+'build/test'") `
        -and ($vcSrc -notmatch '"build/test-w\$\{wIdx\}"') `
        -and ($vcSrc -notmatch "Join-Path\s+\`$repoRoot\s+'build\\test(?:\\|')")
    $vrScoped = ($vrSrc -match 'build/test-\$DbPort-p\$PID') `
        -and ($vrSrc -notmatch "Join-Path\s+\`$repoRoot\s+'build\\test(?:\\|')") `
        -and ($vrSrc -match '-ExtraLogDirs\s+@\(\(Join-Path\s+\$buildTestDir') `
        -and ($vrSrc -match '\$env:TEST_INSTALL_PATH\s*=') -and ($vrSrc -match '\$env:TEST_CONFIG_PATH\s*=')

    $ok = $rrScoped -and $vcScoped -and $vrScoped
    Add-HarnessTestResult `
        -Id 'T20-W9-1' `
        -Name 'Port/PID-scoped TEST_INSTALL_PATH & per-run TEST_CONFIG_PATH across 3 runners' `
        -Passed $ok `
        -Detail "runRegression=$rrScoped, verifyChange=$vcScoped, verifyRepro=$vrScoped"
}
catch {
    Add-HarnessTestResult -Id 'T20-W9-1' -Name 'Port/PID-scoped TEST_INSTALL_PATH & per-run TEST_CONFIG_PATH across 3 runners' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T21 (W9-2): Restore-QaInterruptedHeadBackup refuses to clobber active swap owned by live PID
# ---------------------------------------------------------------------------
try {
    $t21Dir = Join-Path $tmpRoot ("qa-harness-t21-" + [guid]::NewGuid().ToString('N'))
    $fakeBuildRoot = Join-Path $t21Dir 'build'
    $fakeLive = Join-Path $fakeBuildRoot 'EspoCRM-10.1.4'
    $fakeActiveBak = Join-Path $fakeBuildRoot "EspoCRM-10.1.4.qa-head-backup-20260101-000000-p$PID-abc123"
    $fakeDeadBak = Join-Path $fakeBuildRoot 'EspoCRM-10.1.4.qa-head-backup-20260101-000000-p999998-dead00'
    New-Item -ItemType Directory -Path (Join-Path $fakeLive 'application\Espo\Resources\defaults'), (Join-Path $fakeActiveBak 'application\Espo\Resources\defaults') -Force | Out-Null
    try {
        [System.IO.File]::WriteAllText((Join-Path $fakeLive 'bootstrap.php'), "<?php // SWAPPED_IN_FLIGHT`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeLive 'application\Espo\Resources\defaults\config.php'), "<?php return [];`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeActiveBak 'bootstrap.php'), "<?php // HEAD_BACKUP`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeActiveBak 'application\Espo\Resources\defaults\config.php'), "<?php return [];`n", [System.Text.UTF8Encoding]::new($false))

        $restoreCmd = Get-Command -Name 'Restore-QaInterruptedHeadBackup' -ErrorAction Stop
        $hasCurrentPidParam = $restoreCmd.Parameters.ContainsKey('CurrentPid')

        $activeBlocked = $false
        $livePreserved = $false
        if ($hasCurrentPidParam) {
            try {
                $null = Restore-QaInterruptedHeadBackup -RepoRoot $t21Dir -EspoVersion '10.1.4' -CurrentPid 999999
            }
            catch {
                $activeBlocked = ($_.Exception.Message -match "PID\s+$PID")
            }
            $liveContent = if (Test-Path -LiteralPath (Join-Path $fakeLive 'bootstrap.php')) { Get-Content -LiteralPath (Join-Path $fakeLive 'bootstrap.php') -Raw } else { '' }
            $livePreserved = ($liveContent -match 'SWAPPED_IN_FLIGHT') -and (Test-Path -LiteralPath $fakeActiveBak -PathType Container)
        }

        # Now replace active backup with dead-PID backup and confirm recovery succeeds cleanly.
        Remove-Item -LiteralPath $fakeActiveBak -Recurse -Force -ErrorAction SilentlyContinue
        New-Item -ItemType Directory -Path (Join-Path $fakeDeadBak 'application\Espo\Resources\defaults') -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $fakeDeadBak 'bootstrap.php'), "<?php // RECOVERED_FROM_DEAD_PID`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeDeadBak 'application\Espo\Resources\defaults\config.php'), "<?php return [];`n", [System.Text.UTF8Encoding]::new($false))
        $deadRec = Restore-QaInterruptedHeadBackup -RepoRoot $t21Dir -EspoVersion '10.1.4'
        $recoveredContent = if (Test-Path -LiteralPath (Join-Path $fakeLive 'bootstrap.php')) { Get-Content -LiteralPath (Join-Path $fakeLive 'bootstrap.php') -Raw } else { '' }
        $deadRecoveredOk = [bool]$deadRec.Recovered -and ($recoveredContent -match 'RECOVERED_FROM_DEAD_PID')

        $ok = $hasCurrentPidParam -and $activeBlocked -and $livePreserved -and $deadRecoveredOk
        Add-HarnessTestResult `
            -Id 'T21-W9-2' `
            -Name 'Restore-QaInterruptedHeadBackup owner-PID lock prevents clobbering active swap' `
            -Passed $ok `
            -Detail "hasCurrentPidParam=$hasCurrentPidParam, activeBlocked=$activeBlocked, livePreserved=$livePreserved, deadRecoveredOk=$deadRecoveredOk"
    }
    finally {
        Remove-Item -LiteralPath $t21Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T21-W9-2' -Name 'Restore-QaInterruptedHeadBackup owner-PID lock prevents clobbering active swap' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T22 (W9-3): repro-bootstrap.php prepended autoloader beats eager class-aliases.php & optimized classmap
# ---------------------------------------------------------------------------
try {
    $t22Dir = Join-Path $tmpRoot ("qa-harness-t22-" + [guid]::NewGuid().ToString('N'))
    $overrideApp = Join-Path $t22Dir 'override-app\Espo'
    $decoyDir = Join-Path $t22Dir 'decoy'
    New-Item -ItemType Directory -Path (Join-Path $overrideApp 'ORM\Repository\Option'), (Join-Path $overrideApp 'QaProbeW9'), $decoyDir -Force | Out-Null
    try {
        $origSaveCtx = Join-Path $repoRoot 'application\Espo\ORM\Repository\Option\SaveContext.php'
        Copy-Item -LiteralPath $origSaveCtx -Destination (Join-Path $overrideApp 'ORM\Repository\Option\SaveContext.php') -Force
        [System.IO.File]::WriteAllText((Join-Path $overrideApp 'QaProbeW9\ClassMapTarget.php'), @'
<?php
declare(strict_types=1);
namespace Espo\QaProbeW9;
final class ClassMapTarget { public static function source(): string { return 'OVERRIDE_APP'; } }
'@, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $decoyDir 'ClassMapTarget.php'), @'
<?php
declare(strict_types=1);
namespace Espo\QaProbeW9;
final class ClassMapTarget { public static function source(): string { return 'DECOY_CLASSMAP'; } }
'@, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $decoyDir 'AbsentOnlyInRepo.php'), @'
<?php
declare(strict_types=1);
namespace Espo\QaProbeW9;
final class AbsentOnlyInRepo { public static function source(): string { return 'LEAKED_FROM_REPO'; } }
'@, [System.Text.UTF8Encoding]::new($false))

        $probePhp = Join-Path $t22Dir 'probe-w9-3.php'
        @'
<?php
declare(strict_types=1);
$bootstrap = $argv[1];
$decoyFile = $argv[2];
require $bootstrap;

// 1. SaveContext was eagerly loaded by class-aliases.php during require vendor/autoload.php!
$saveCtxFile = (new ReflectionClass(\Espo\ORM\Repository\Option\SaveContext::class))->getFileName();

// 2. Simulate an optimized Composer classmap (-o / --classmap-authoritative) pointing to a decoy file!
foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
    $loader->addClassMap([\Espo\QaProbeW9\ClassMapTarget::class => $decoyFile]);
}
$targetSrc = \Espo\QaProbeW9\ClassMapTarget::source();
$targetFile = (new ReflectionClass(\Espo\QaProbeW9\ClassMapTarget::class))->getFileName();

echo json_encode([
    'saveCtxFile' => $saveCtxFile,
    'targetSrc' => $targetSrc,
    'targetFile' => $targetFile,
]);
'@ | Set-Content -LiteralPath $probePhp -Encoding UTF8

        $probeClassMapPhp = Join-Path $t22Dir 'probe-w9-3-classmap.php'
        @'
<?php
declare(strict_types=1);
$vendorAutoload = $argv[1];
$bootstrap = $argv[2];
$decoyTarget = $argv[3];
$decoyAbsent = $argv[4];

$warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    $warnings[] = $message;
    return true;
});

// Pre-seed Composer's ClassLoader with an authoritative optimized classmap BEFORE requiring repro-bootstrap.php
$loader = require $vendorAutoload;
$loader->addClassMap([
    'Espo\\QaProbeW9\\ClassMapTarget' => $decoyTarget,
    'Espo\\QaProbeW9\\AbsentOnlyInRepo' => $decoyAbsent,
]);
$loader->setClassMapAuthoritative(true);

require $bootstrap;

$cm = $loader->getClassMap();
$remappedTargetPath = $cm['Espo\\QaProbeW9\\ClassMapTarget'] ?? null;
$absentRemovedFromMap = !array_key_exists('Espo\\QaProbeW9\\AbsentOnlyInRepo', $cm);
$absentExists = class_exists('Espo\\QaProbeW9\\AbsentOnlyInRepo');
$targetSrc = \Espo\QaProbeW9\ClassMapTarget::source();

echo json_encode([
    'targetSrc' => $targetSrc,
    'remappedTargetPath' => $remappedTargetPath,
    'absentRemovedFromMap' => $absentRemovedFromMap,
    'absentExists' => $absentExists,
    'warnings' => $warnings,
]);
'@ | Set-Content -LiteralPath $probeClassMapPhp -Encoding UTF8

        $bootstrapPath = Join-Path $PSScriptRoot 'repro-bootstrap.php'
        $vendorAutoloadPath = Join-Path $repoRoot 'vendor\autoload.php'
        $expectedSaveCtx = (Resolve-Path (Join-Path $overrideApp 'ORM\Repository\Option\SaveContext.php')).Path
        $expectedTarget = (Resolve-Path (Join-Path $overrideApp 'QaProbeW9\ClassMapTarget.php')).Path

        $prevAppEnv = [Environment]::GetEnvironmentVariable('ESPO_QA_OVERRIDE_APP_DIR', 'Process')
        $prevIntegEnv = [Environment]::GetEnvironmentVariable('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR', 'Process')
        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $env:ESPO_QA_OVERRIDE_APP_DIR = $overrideApp
            Remove-Item Env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR -ErrorAction SilentlyContinue
            $raw = (@(& $toolchain.PhpBin $probePhp $bootstrapPath (Join-Path $decoyDir 'ClassMapTarget.php') 2>&1) -join "`n").Trim()
            $code = $LASTEXITCODE
            $rawCm = (@(& $toolchain.PhpBin $probeClassMapPhp $vendorAutoloadPath $bootstrapPath (Join-Path $decoyDir 'ClassMapTarget.php') (Join-Path $decoyDir 'AbsentOnlyInRepo.php') 2>&1) -join "`n").Trim()
            $codeCm = $LASTEXITCODE
        }
        finally {
            [Environment]::SetEnvironmentVariable('ESPO_QA_OVERRIDE_APP_DIR', $prevAppEnv, 'Process')
            [Environment]::SetEnvironmentVariable('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR', $prevIntegEnv, 'Process')
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }

        $parsed = if ($code -eq 0) { $raw | ConvertFrom-Json } else { $null }
        $parsedCm = if ($codeCm -eq 0) { $rawCm | ConvertFrom-Json } else { $null }
        $saveCtxOk = ($null -ne $parsed) -and ([string]$parsed.saveCtxFile -ieq $expectedSaveCtx)
        $classMapOk = ($null -ne $parsed) -and ([string]$parsed.targetSrc -eq 'OVERRIDE_APP') -and ([string]$parsed.targetFile -ieq $expectedTarget)
        $absentCleanOk = ($null -ne $parsedCm) `
            -and ([string]$parsedCm.targetSrc -eq 'OVERRIDE_APP') `
            -and ([string]$parsedCm.remappedTargetPath -ieq $expectedTarget) `
            -and ([bool]$parsedCm.absentRemovedFromMap) `
            -and (-not [bool]$parsedCm.absentExists) `
            -and (@($parsedCm.warnings).Count -eq 0)
        $ok = $saveCtxOk -and $classMapOk -and $absentCleanOk
        Add-HarnessTestResult `
            -Id 'T22-W9-3' `
            -Name 'repro-bootstrap.php beats eager class-aliases.php & Composer optimized classmap (incl. absent classes)' `
            -Passed $ok `
            -Detail "saveCtxFromOverride=$saveCtxOk, classMapBeaten=$classMapOk, absentClassClean=$absentCleanOk (warnings=$(@($parsedCm.warnings).Count))"
    }
    finally {
        Remove-Item -LiteralPath $t22Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T22-W9-3' -Name 'repro-bootstrap.php beats eager class-aliases.php & Composer optimized classmap' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T23 (W9-4): generate-report.ps1 rejects empty suites, failing/missing/corrupt smoke/proof JSON & lists skipped details
# ---------------------------------------------------------------------------
try {
    $t23Dir = Join-Path $tmpRoot ("qa-harness-t23-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t23Dir -Force | Out-Null
    try {
        $genReportPath = Join-Path $PSScriptRoot 'generate-report.ps1'
        $passXml = Join-Path $t23Dir 'pass.xml'
        $emptyXml = Join-Path $t23Dir 'empty.xml'
        $skipXml = Join-Path $t23Dir 'skip.xml'
        '<testsuites><testsuite name="good" tests="1" assertions="1" errors="0" failures="0" skipped="0" time="0.01"><testcase classname="Good" name="testOk" assertions="1" time="0.01"/></testsuite></testsuites>' | Set-Content -LiteralPath $passXml -Encoding UTF8
        '<testsuites><testsuite name="emptySuite" tests="0" assertions="0" errors="0" failures="0" skipped="0" time="0.0"></testsuite></testsuites>' | Set-Content -LiteralPath $emptyXml -Encoding UTF8
        '<testsuites><testsuite name="skipSuite" tests="1" assertions="0" errors="0" failures="0" skipped="1" time="0.01"><testcase classname="Skip" name="testSkippedOne" time="0.01"><skipped message="db missing"/></testcase></testsuite></testsuites>' | Set-Content -LiteralPath $skipXml -Encoding UTF8

        $failSmokeJson = Join-Path $t23Dir 'smoke-fail.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"name":"root","url":"http://127.0.0.1:8081/","statusCode":500,"expected":"200","ok":false}]}' | Set-Content -LiteralPath $failSmokeJson -Encoding UTF8
        $corruptJson = Join-Path $t23Dir 'corrupt.json'
        '{not-valid-json' | Set-Content -LiteralPath $corruptJson -Encoding UTF8
        $emptyObjJson = Join-Path $t23Dir 'empty-obj.json'
        '{}' | Set-Content -LiteralPath $emptyObjJson -Encoding UTF8
        $nullJson = Join-Path $t23Dir 'null.json'
        'null' | Set-Content -LiteralPath $nullJson -Encoding UTF8
        $partialSmokeJson = Join-Path $t23Dir 'partial-smoke.json'
        '{"installed":true,"httpProbes":[{}]}' | Set-Content -LiteralPath $partialSmokeJson -Encoding UTF8
        $partialProofEmptyJson = Join-Path $t23Dir 'partial-proof-empty.json'
        '{"verified":true,"fixShortSha":"abc1234","unfixed":{},"fixed":{}}' | Set-Content -LiteralPath $partialProofEmptyJson -Encoding UTF8
        $partialProofNullJson = Join-Path $t23Dir 'partial-proof-null.json'
        '{"verified":true,"fixShortSha":"abc1234","unfixed":null,"fixed":null}' | Set-Content -LiteralPath $partialProofNullJson -Encoding UTF8
        $failProofJson = Join-Path $t23Dir 'proof-fail.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":false,"unfixed":{"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"durationSec":0.1,"actualFailed":false,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $failProofJson -Encoding UTF8

        $mdEmpty = Join-Path $t23Dir 'out-empty.md'
        $mdSmokeFail = Join-Path $t23Dir 'out-smoke-fail.md'
        $mdSmokeMiss = Join-Path $t23Dir 'out-smoke-miss.md'
        $mdSmokeEmptyObj = Join-Path $t23Dir 'out-smoke-empty-obj.md'
        $mdSmokeNull = Join-Path $t23Dir 'out-smoke-null.md'
        $mdSmokePartial = Join-Path $t23Dir 'out-smoke-partial.md'
        $mdProofFail = Join-Path $t23Dir 'out-proof-fail.md'
        $mdProofCorrupt = Join-Path $t23Dir 'out-proof-corrupt.md'
        $mdProofEmptyObj = Join-Path $t23Dir 'out-proof-empty-obj.md'
        $mdProofNull = Join-Path $t23Dir 'out-proof-null.md'
        $mdProofPartialEmpty = Join-Path $t23Dir 'out-proof-partial-empty.md'
        $mdProofPartialNull = Join-Path $t23Dir 'out-proof-partial-null.md'
        $mdSkip = Join-Path $t23Dir 'out-skip.md'

        & $genReportPath -JunitFiles @($passXml, $emptyXml) -OutputPath $mdEmpty | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $failSmokeJson -OutputPath $mdSmokeFail | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson (Join-Path $t23Dir 'missing-smoke.json') -OutputPath $mdSmokeMiss | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $emptyObjJson -OutputPath $mdSmokeEmptyObj | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $nullJson -OutputPath $mdSmokeNull | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $partialSmokeJson -OutputPath $mdSmokePartial | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($failProofJson) -OutputPath $mdProofFail | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($corruptJson) -OutputPath $mdProofCorrupt | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($emptyObjJson) -OutputPath $mdProofEmptyObj | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($nullJson) -OutputPath $mdProofNull | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($partialProofEmptyJson) -OutputPath $mdProofPartialEmpty | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($partialProofNullJson) -OutputPath $mdProofPartialNull | Out-Null
        & $genReportPath -JunitFiles @($skipXml) -OutputPath $mdSkip | Out-Null

        $cEmpty = (Get-Content -LiteralPath $mdEmpty -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cSmokeFail = (Get-Content -LiteralPath $mdSmokeFail -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cSmokeMiss = (Get-Content -LiteralPath $mdSmokeMiss -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $tSmokeEmptyObj = Get-Content -LiteralPath $mdSmokeEmptyObj -Raw
        $cSmokeEmptyObj = ($tSmokeEmptyObj -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeEmptyObj -match '> Error: \S+')
        $tSmokeNull = Get-Content -LiteralPath $mdSmokeNull -Raw
        $cSmokeNull = ($tSmokeNull -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeNull -match '> Error: \S+')
        $cSmokePartial = (Get-Content -LiteralPath $mdSmokePartial -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cProofFail = (Get-Content -LiteralPath $mdProofFail -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cProofCorrupt = (Get-Content -LiteralPath $mdProofCorrupt -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $tProofEmptyObj = Get-Content -LiteralPath $mdProofEmptyObj -Raw
        $cProofEmptyObj = ($tProofEmptyObj -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofEmptyObj -match '> Error: \S+')
        $tProofNull = Get-Content -LiteralPath $mdProofNull -Raw
        $cProofNull = ($tProofNull -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofNull -match '> Error: \S+')
        $tProofPartialEmpty = Get-Content -LiteralPath $mdProofPartialEmpty -Raw
        $cProofPartialEmpty = ($tProofPartialEmpty -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofPartialEmpty -match '> Error: \S+')
        $tProofPartialNull = Get-Content -LiteralPath $mdProofPartialNull -Raw
        $cProofPartialNull = ($tProofPartialNull -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofPartialNull -match '> Error: \S+')
        $skipText = Get-Content -LiteralPath $mdSkip -Raw
        $cSkipDetail = ($skipText -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($skipText -match '### \[SKIPPED\] `Skip::testSkippedOne`') `
            -and ($skipText -match 'db missing') `
            -and ($skipText -notmatch '_No failures, errors, or skipped tests\._')

        $ok = $cEmpty -and $cSmokeFail -and $cSmokeMiss -and $cSmokeEmptyObj -and $cSmokeNull -and $cSmokePartial -and $cProofFail -and $cProofCorrupt -and $cProofEmptyObj -and $cProofNull -and $cProofPartialEmpty -and $cProofPartialNull -and $cSkipDetail
        Add-HarnessTestResult `
            -Id 'T23-W9-4' `
            -Name 'generate-report.ps1 rejects empty suites, bad/partial/empty/null smoke/proof JSON & lists skipped details' `
            -Passed $ok `
            -Detail "empty=$cEmpty, smoke(fail=$cSmokeFail,miss=$cSmokeMiss,emptyObj=$cSmokeEmptyObj,null=$cSmokeNull,partial=$cSmokePartial), proof(fail=$cProofFail,corrupt=$cProofCorrupt,emptyObj=$cProofEmptyObj,null=$cProofNull,partEmpty=$cProofPartialEmpty,partNull=$cProofPartialNull), skip=$cSkipDetail"
    }
    finally {
        Remove-Item -LiteralPath $t23Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T23-W9-4' -Name 'generate-report.ps1 rejects empty suites, bad smoke/proof JSON & lists skipped details' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T24 (W9-5): Assert-QaDbRequirements & Test-QaDbRequirementsValues wired across all 5 MariaDB scripts
# ---------------------------------------------------------------------------
try {
    $hasReqFn = $null -ne (Get-Command -Name 'Assert-QaDbRequirements' -ErrorAction SilentlyContinue)
    $hasValFn = $null -ne (Get-Command -Name 'Test-QaDbRequirementsValues' -ErrorAction SilentlyContinue)
    $valOk = $false
    $valDetail = 'Test-QaDbRequirementsValues not found'
    if ($hasValFn) {
        $vGoodMaria = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT'
        $vGoodMaria2Part = Test-QaDbRequirementsValues -VersionRaw '10.6-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT'
        $vGoodMysql = Test-QaDbRequirementsValues -VersionRaw '8.0.36' -SessionTimeZone 'UTC' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 16777216 -InnoDbSupport 'YES'
        $vGoodMysql2Part = Test-QaDbRequirementsValues -VersionRaw '8.0' -SessionTimeZone 'UTC' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 16777216 -InnoDbSupport 'YES'
        $vOldVer = Test-QaDbRequirementsValues -VersionRaw '10.5.9-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT'
        $vNonUtc = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+08:00' -OffsetSeconds 28800 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT'
        $vLatin1 = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'latin1' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT'
        $vSmallPkt = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 4194304 -InnoDbSupport 'DEFAULT'
        $vNoInno = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'NO'
        $valOk = $vGoodMaria.Ok -and $vGoodMaria2Part.Ok -and $vGoodMysql.Ok -and $vGoodMysql2Part.Ok -and (-not $vOldVer.Ok) -and (-not $vNonUtc.Ok) -and (-not $vLatin1.Ok) -and (-not $vSmallPkt.Ok) -and (-not $vNoInno.Ok)
        $valDetail = "maria=$($vGoodMaria.Ok), maria2Part=$($vGoodMaria2Part.Ok), mysql=$($vGoodMysql.Ok), mysql2Part=$($vGoodMysql2Part.Ok), oldVerFail=$(-not $vOldVer.Ok), nonUtcFail=$(-not $vNonUtc.Ok), latin1Fail=$(-not $vLatin1.Ok), smallPktFail=$(-not $vSmallPkt.Ok), noInnoFail=$(-not $vNoInno.Ok)"
    }

    $missingReqCallers = [System.Collections.Generic.List[string]]::new()
    foreach ($scriptName in @('run-regression.ps1', 'http-smoke.ps1', 'run-live-repros.ps1', 'verify-repro.ps1', 'verify-change.ps1')) {
        $astObj = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $scriptName)
        $calls = @($astObj.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Assert-QaDbRequirements'
        }, $true))
        if ($calls.Count -lt 1) {
            $missingReqCallers.Add($scriptName)
        }
    }

    $ok = $hasReqFn -and $hasValFn -and $valOk -and ($missingReqCallers.Count -eq 0)
    Add-HarnessTestResult `
        -Id 'T24-W9-5' `
        -Name 'Assert-QaDbRequirements enforced on -UseExistingDb across all 5 MariaDB scripts' `
        -Passed $ok `
        -Detail "$valDetail; missingCallers=[$($missingReqCallers -join ', ')]"
}
catch {
    Add-HarnessTestResult -Id 'T24-W9-5' -Name 'Assert-QaDbRequirements enforced on -UseExistingDb across all 5 MariaDB scripts' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T25 (W9-6): router.php (/client 404, /oauth & /.well-known dispatch, web.config/.htaccess 403) & install-app.php negative contract
# ---------------------------------------------------------------------------
try {
    $t25Dir = Join-Path $tmpRoot ("qa-harness-t25-" + [guid]::NewGuid().ToString('N'))
    $docRoot = Join-Path $t25Dir 'public'
    New-Item -ItemType Directory -Path (Join-Path $docRoot 'oauth'), (Join-Path $docRoot '.well-known'), (Join-Path $t25Dir 'client') -Force | Out-Null
    try {
        [System.IO.File]::WriteAllText((Join-Path $docRoot 'index.php'), "<?php echo 'INDEX_FALLBACK';", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $docRoot 'web.config'), "<configuration/>", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $docRoot '.htaccess'), "Deny from all", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $docRoot 'oauth\index.php'), "<?php echo 'OAUTH_DISPATCHED';", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $docRoot '.well-known\index.php'), "<?php echo 'WELLKNOWN_DISPATCHED';", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $t25Dir 'client\ok.js'), "console.log('ok');", [System.Text.UTF8Encoding]::new($false))

        $routerProbe = Join-Path $t25Dir 'probe-router.php'
        @'
<?php
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = $argv[2];
$_SERVER['REQUEST_URI'] = $argv[3];
http_response_code(200);
ob_start();
$ret = require $argv[1];
$body = ob_get_clean();
echo json_encode(['status' => http_response_code(), 'returned' => $ret, 'body' => $body]);
'@ | Set-Content -LiteralPath $routerProbe -Encoding UTF8

        $routerScript = Join-Path $PSScriptRoot 'router.php'
        $callRouter = {
            param([string]$Uri)
            $out = (@(& $toolchain.PhpBin $routerProbe $routerScript $docRoot $Uri) -join "`n").Trim()
            return ($out | ConvertFrom-Json)
        }

        $rTraversal = & $callRouter '/client/../public/index.php'
        $rClientMiss = & $callRouter '/client/does-not-exist.js'
        $rClientOk = & $callRouter '/client/ok.js'
        $rWebCfg = & $callRouter '/web.config'
        $rHtaccess = & $callRouter '/.htaccess'
        $rOauth = & $callRouter '/oauth/token'
        $rWellKnown = & $callRouter '/.well-known/oauth-authorization-server'

        $routerOk = ($rTraversal.status -eq 400) `
            -and ($rClientMiss.status -eq 404) -and ($rClientMiss.body -notmatch 'INDEX_FALLBACK') `
            -and ($rClientOk.status -eq 200) -and ($rClientOk.body -match 'console\.log') `
            -and ($rWebCfg.status -eq 403) `
            -and ($rHtaccess.status -eq 403) `
            -and ($rOauth.status -eq 200) -and ($rOauth.body -eq 'OAUTH_DISPATCHED') `
            -and ($rWellKnown.status -eq 200) -and ($rWellKnown.body -eq 'WELLKNOWN_DISPATCHED')

        # install-app.php negative contract: non-existent --target-dir -> exit 1 + valid JSON installed=false
        $installScript = Join-Path $PSScriptRoot 'install-app.php'
        $prevNative = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $instRaw = @(& $toolchain.PhpBin $installScript "--target-dir=$(Join-Path $t25Dir 'nonexistent-target')" 2>&1)
            $instCode = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative
        }
        $instStdout = (@($instRaw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
        $instJson = $instStdout | ConvertFrom-Json
        $installNegOk = ($instCode -ne 0) -and (-not [bool]$instJson.installed) -and (-not [string]::IsNullOrWhiteSpace([string]$instJson.error))

        $ok = $routerOk -and $installNegOk
        Add-HarnessTestResult `
            -Id 'T25-W9-6' `
            -Name 'router.php (/client 404, /oauth & /.well-known, 403 config) & install-app.php negative contract' `
            -Passed $ok `
            -Detail "trav=$($rTraversal.status), clientMiss=$($rClientMiss.status), clientOk=$($rClientOk.status), webCfg=$($rWebCfg.status), ht=$($rHtaccess.status), oauth=$($rOauth.body), wk=$($rWellKnown.body), installNeg=$installNegOk"
    }
    finally {
        Remove-Item -LiteralPath $t25Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T25-W9-6' -Name 'router.php (/client 404, /oauth & /.well-known, 403 config) & install-app.php negative contract' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T26 (W9-8): verify-change.ps1 live-repro exit-code/error propagation & run-regression.ps1 install-app credential env cleanup
# ---------------------------------------------------------------------------
try {
    $vcSrcT26 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-change.ps1') -Raw -Encoding UTF8
    $vcLiveFn = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcLiveBugReproOnPackage'
    $vcStateFn = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Get-VcLiveReproRunnerState'
    $vcStateBehOk = $false
    if ($null -ne $vcStateFn) {
        Invoke-Expression $vcStateFn.Extent.Text
        $stPass = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 0; ok = $true; results = @([PSCustomObject]@{ bugId = 'BUG-1'; status = 'FIXED' }) }) -RefDescription 'TargetRef(abc)'
        $stMixed = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = $false; results = @([PSCustomObject]@{ bugId = 'BUG-1'; status = 'FIXED' }, [PSCustomObject]@{ bugId = 'BUG-2'; status = 'ERROR' }) }) -RefDescription 'TargetRef(abc)'
        $stCrash = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = $false; results = @([PSCustomObject]@{ bugId = 'BUG-1'; status = 'FIXED' }) }) -RefDescription 'TargetRef(abc)'
        $stTopErr = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = $false; error = 'fatal boot'; results = @() }) -RefDescription 'BaseRef(def)'
        $stNoRes = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = $false; error = 'missing results' }) -RefDescription 'BaseRef(def)'
        $stNullRes = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = $false; results = $null }) -RefDescription 'BaseRef(def)'
        $vcStateBehOk = ([string]::IsNullOrWhiteSpace($stPass.RunnerError) -and (-not $stPass.HasFailureSignal)) `
            -and ([string]::IsNullOrWhiteSpace($stMixed.RunnerError) -and $stMixed.HasFailureSignal -and ($stMixed.BugErrorCount -eq 1)) `
            -and (-not [string]::IsNullOrWhiteSpace($stCrash.RunnerError) -and $stCrash.HasFailureSignal) `
            -and (-not [string]::IsNullOrWhiteSpace($stTopErr.RunnerError) -and ($stTopErr.RunnerError -match 'fatal boot')) `
            -and (-not [string]::IsNullOrWhiteSpace($stNoRes.RunnerError) -and ($stNoRes.ResultCount -eq 0)) `
            -and (-not [string]::IsNullOrWhiteSpace($stNullRes.RunnerError) -and ($stNullRes.ResultCount -eq 0))
    }
    $vcPropagatesExit = ($null -ne $vcLiveFn) -and ($vcLiveFn.Extent.Text -match '_exitCode') `
        -and $vcStateBehOk -and ($vcSrcT26 -match 'Get-VcLiveReproRunnerState') -and ($vcSrcT26 -match 'liveBaseError') -and ($vcSrcT26 -match 'liveTargetError')

    $rrAstT26 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-regression.ps1')
    $installCleanupOk = $false
    foreach ($ts in @($rrAstT26.FindAll({ param($n) $n -is [System.Management.Automation.Language.TryStatementAst] }, $true))) {
        if ($ts.Body.Extent.Text -match '\$installScript' -and $null -ne $ts.Finally) {
            $finTxt = $ts.Finally.Extent.Text
            if ($finTxt -match 'ESPO_QA_DB_PASSWORD' -and $finTxt -match 'ESPO_QA_ADMIN_PASSWORD') {
                $installCleanupOk = $true
                break
            }
        }
    }

    $ok = $vcPropagatesExit -and $installCleanupOk
    Add-HarnessTestResult `
        -Id 'T26-W9-8' `
        -Name 'verify-change.ps1 live-repro exit/error propagation & run-regression.ps1 credential cleanup' `
        -Passed $ok `
        -Detail "vcPropagatesExit=$vcPropagatesExit, installCleanupOk=$installCleanupOk"
}
catch {
    Add-HarnessTestResult -Id 'T26-W9-8' -Name 'verify-change.ps1 live-repro exit/error propagation & run-regression.ps1 credential cleanup' -Passed $false -Detail $_.Exception.Message
}

$failed = @($results | Where-Object { $_.Status -ne 'PASS' })
Write-Host ""
Write-Host ("QA Harness Self-Test Summary: total={0}, passed={1}, failed={2}" -f $results.Count, ($results.Count - $failed.Count), $failed.Count) -ForegroundColor $(if ($failed.Count -eq 0) { 'Green' } else { 'Red' })
if ($failed.Count -gt 0) {
    exit 1
}
exit 0
