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
# T13 (W7-2): Port-scoped MariaDB data/tmp/init dirs & http-smoke.ps1 port-scoped smokeDir
# ---------------------------------------------------------------------------
try {
    $defCmd = Get-Command -Name 'Get-QaDefaults' -ErrorAction Stop
    $hasDbPortParam = $defCmd.Parameters.ContainsKey('DbPort')
    $portIsolationOk = $false
    if ($hasDbPortParam) {
        $d3307 = Get-QaDefaults -DbPort 3307
        $d3308 = Get-QaDefaults -DbPort 3308
        $portIsolationOk = ($d3307.MariaDbDataDir -like '*espocrm-qa-mariadb-data') `
            -and ($d3308.MariaDbDataDir -like '*espocrm-qa-mariadb-data-3308') `
            -and ($d3307.MariaDbTmpDir -ne $d3308.MariaDbTmpDir) `
            -and ($d3308.MariaDbTmpDir -like '*espocrm-qa-mariadb-tmp-3308')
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
    $httpSmokeSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'http-smoke.ps1') -Raw -Encoding UTF8
    $smokeDirPortScoped = $httpSmokeSrc -match 'espocrm-qa-http-smoke-\$HttpPort'
    $legacyInitLogRefs = [System.Collections.Generic.List[string]]::new()
    foreach ($psFile in (Get-ChildItem -LiteralPath $PSScriptRoot -Filter '*.ps1' -File)) {
        if ($psFile.Name -ieq 'test-qa-harness.ps1') { continue }
        $psContent = Get-Content -LiteralPath $psFile.FullName -Raw -Encoding UTF8
        if ($psContent -match 'espocrm-qa-mariadb-init\.log') {
            $legacyInitLogRefs.Add($psFile.Name)
        }
    }

    $ok = $hasDbPortParam -and $portIsolationOk -and $startDbPortInitLog -and ($callersMissingPort.Count -eq 0) -and $smokeDirPortScoped -and ($legacyInitLogRefs.Count -eq 0)
    Add-HarnessTestResult `
        -Id 'T13-W7-2' `
        -Name 'Port-scoped MariaDB data/tmp/init dirs & http-smoke.ps1 smokeDir isolation' `
        -Passed $ok `
        -Detail "hasDbPortParam=$hasDbPortParam, portIsolationOk=$portIsolationOk, startDbPortInitLog=$startDbPortInitLog, missingCallers=[$($callersMissingPort -join ', ')], smokeDirPortScoped=$smokeDirPortScoped, legacyInitLogRefs=[$($legacyInitLogRefs -join ', ')]"
}
catch {
    Add-HarnessTestResult -Id 'T13-W7-2' -Name 'Port-scoped MariaDB data/tmp/init dirs & http-smoke.ps1 smokeDir isolation' -Passed $false -Detail $_.Exception.Message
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

    $ok = ($null -ne $fnAst) -and $helperOk -and ($wiredCount -ge 7) -and $hasS4aVerify
    Add-HarnessTestResult `
        -Id 'T15-W7-5' `
        -Name 'http-smoke.ps1 negative auth/ACL body non-leakage & S4a DB non-persistence' `
        -Passed $ok `
        -Detail "hasHelper=$($null -ne $fnAst), helperOk=$helperOk, wiredChecks=$wiredCount, hasS4aVerify=$hasS4aVerify"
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

$failed = @($results | Where-Object { $_.Status -ne 'PASS' })
Write-Host ""
Write-Host ("QA Harness Self-Test Summary: total={0}, passed={1}, failed={2}" -f $results.Count, ($results.Count - $failed.Count), $failed.Count) -ForegroundColor $(if ($failed.Count -eq 0) { 'Green' } else { 'Red' })
if ($failed.Count -gt 0) {
    exit 1
}
exit 0
