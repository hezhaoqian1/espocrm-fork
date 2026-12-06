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
      T17..T28:         Wave-8..10 ref-isolation, DB requirements, router/install contracts, BUG_SOURCE_FILES parity
      T29 (W11-1):      http-smoke.ps1 own-level ACL controls, run-scoped names & non-silent external cleanup
      T30 (W11-2):      verify-repro.ps1 application/install/bootstrap overlay + dirty scrub & verify-change.ps1 phpunit.xml/install sync
      T31 (W13-1):      Tester.php zero config.php credential leak, post-copy freshness & per-installPath .qa-install-state.json scoping
      T32 (W14-1/W15/W16): check-env.php validates PHP TLS CA bundle (missing, 0-byte, non-PEM, corrupt PEM, non-PEM dir, valid X.509 PEM/dir & default)
      T33 (W15-1):      verify-change.ps1 Check-3 branch-only TargetRef integration test discovery & export routing
      T34 (W16-1,2):    verify-change.ps1 preserves pre-existing config.php on early failure & scrubs dirty/untracked tests/integration/ on TargetRef != HEAD
      T35 (W18-1):      check-env.php validates PHP temp directories (sys_temp_dir / upload_tmp_dir)
      T36 (W19-2,5,7):  check-env.php allow_url_fopen=On, 4-table physical sweep, AST zero shared config.php mutation & QA/WINDOWS doc contract parity
      T37 (W20/W21):    AST QaRegression parity & impact mapping, #[NoTransaction] disk unlink, OAuth2/resetDashboard/deployToTeam & BUG-49/50 guards
      T38 (W22-1..10):  Wave-22 impact mapping (TransactionManager/User/Email/Note/FieldDuplicators/FieldProcessing/TwoFactor), AuthUpload Step 8 disk/job, Test-QaLiveReproGate, -SkipBuild fail-fast & BUG-05 try/finally
      T39 (AUDIT-R8/9/10/12): Dual failure+error across all 4 JUnit parsers + zero OutputExcerpt fallback + proof.json dual bounds, non-poisoned verify-repro liveBuildDir & Phase B DurationSec/log retention, fail-closed dirty-HEAD isolation & non-vacuous Export OAuth ACL assertion
      T40 (AUDIT-R7/R11/f897): Shared Assert-QaEnvironmentPreflight across all 5 entrypoints, shared Get-QaPhpServerArgs explicit php -S INI overrides, check-env.php max_execution_time/max_input_time evaluator, 8 latest-core impact-mapping rules & f897dbf6d9/2bdf763099 WINDOWS.md pitfall parity
      T41 (AUDIT-1658 #1-#5): Save-QaFailureArtifacts stale-log isolation & ExtraLogDirs dedup, verify-repro/verify-change log snapshotting & report ordering, BUG-51 narrow catches, strict sql_mode enforcement, Tester OPcache realpath/clearstatcache invalidation & QA.md cleanHead sync
      T42 (AUDIT-1815 #1-#6): JobRunner Log::pushHandler exception capture (ImportExport/BUG-08/BUG-12), verify-change single-integ phpunit.xml isolation, UploadUrlService Options/ACL/streaming/Portal Dompdf coverage, BUG-51/52 tightening, runtime Sync/INI/preflight harness & max_input_time fallback semantics
      T43 (AUDIT-2037A):      repro-bootstrap auto_prepend_file SaveContext/classMap override, InlineAttachment/ORM/DataPrivacy impact mapping, InnoDB=DEFAULT/transaction_isolation, Dom\HTMLDocument/finfo/GD/getmypid/escapeshellarg/CLI OPcache preflight & Tester::reset OPcache invalidation
      T44 (AUDIT-2037B):      verify-change failure-artifact order/DB-dump/worker-logs, verify-repro/run-regression passing-log exclusion, run-live-repros -SkipBuild hash parity & failure artifacts, http-smoke S3d/S4a-verify/S2f/S2g tightening
      T45 (AUDIT-2150A):      MariaDB 10.6-11.0 tx_isolation fallback, OPcache restrict_api/file_cache_only FAIL + CLI opcache.enable_cli=0, 0-testcase failure report logs & MySQL 8 partial_revokes REVOKE handling
      T46 (AUDIT-2240A):      Get-QaPhpServerArgs -d opcache.enable=0 & per-callsite CLI OPcache checks, verify-change live-repro log snapshotting before cleanup, check-env -CheckLiveDb old local daemon WARN & QA/WINDOWS doc parity (incl. dd12c8ac10)
      T47 (AUDIT-2240B):      Real Export/MassAction Process::run() inner-exception spy (no fabricated $previous), UploadUrlService SendException/headerless/param-MIME, buildWorkerCommand conf.d + opcache.enable_cli=0, QueueUtil active-period unconfounded check, Erasor IMAGE/BC, Merge boundaries & BUG-45/51/OAuth-sweep tightening
      T48 (AUDIT-0045B):      Strict inner-exception precedence + runtime regex negative/positive probes (ImportExport/BUG-08/12), BUG-51 ext-fileinfo ERROR guard, DuplicateMerge HTTP/TypeError/Note invariants, raw SQL attachment counts + SSRF/field-ACL/Portal probes & DataPrivacy User.avatar edit=own field-ACL guard
      T49 (AUDIT-0316A):      BUG-45 $runRecordServiceLinkWhere strict Forbidden-chain/plain-BadRequest guard (M2), Attachment UploadUrlService exact Case scope message + Forbidden::class exact-class guard (M3), T42/45/47 $LASTEXITCODE gating + token-aware PHP brace extractor + real php -n BUG-51 ext-fileinfo guard + real non-Forbidden inner-exception precedence runtime proof (M4) & 5003cd9314 QA.md pitfalls
      T50 (AUDIT-0316B):      BUG-53 H1 idle Import\Jobs\RunIdle system-container oracle + anti-contamination purge + Import/RunIdle impact mapping, H2 unconfounded ConvertService VC2a (read=yes,edit=no) & VC2b (id suppression), M1 Vector B write-only DB persistence + PB1 email non-leak + DuplicateWhereBuilders\Name (PB4/VB4) + Contact updateDuplicateCheck (PB5/VB5) & QA.md 50-check parity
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
    $sessionRequired = $checked.Contains('session')
    $ok = ($missing.Count -eq 0) -and $rootCorePresent -and $bcmathRequired -and $sessionRequired
    Add-HarnessTestResult `
        -Id 'T1-M9' `
        -Name 'composer.json + composer.lock + bcmath + session ext-* parity in check-env.php' `
        -Passed $ok `
        -Detail $(if ($ok) { "All $($required.Count) non-provided root+lock extensions + bcmath + session covered ($($checked.Count) checked; curl/exif/pdo/bcmath/session included)." } else { "rootCorePresent=$rootCorePresent; bcmathRequired=$bcmathRequired; sessionRequired=$sessionRequired; missing=$($missing -join ', ')" })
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
        },
        @{
            Changed = @('application/Espo/Tools/App/PreferencesService.php')
            MustContain = @('Tools\App\LanguageTest.php', 'User\AclTest.php', 'Portal\AclTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-44-preferences-body-id-cross-user-overwrite')
        },
        @{
            Changed = @('application/Espo/Core/Select/Where/Checker.php')
            MustContain = @('Core\Select\SelectBuilderTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-45-where-dotted-relation-acl-and-field-bypass')
        },
        @{
            Changed = @('application/Espo/Tools/Email/ImportEmlService.php')
            MustContain = @('Core\Mail\ParentFinderTest.php', 'Email\EmailEntityTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-46-import-eml-secret-parent-and-acl-bypass')
        },
        @{
            Changed = @('application/Espo/Controllers/Note.php')
            MustContain = @('Note\AclTest.php', 'Stream\RecordTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-47-note-export-list-and-portal-acl-bypass')
        },
        @{
            Changed = @('application/Espo/Tools/Attachment/UploadService.php')
            MustContain = @('Attachment\RemoveDuplicateTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php')
            MustDetectBugs = @('BUG-48-email-attachment-mutation-and-link-acl-bypass')
        },
        @{
            Changed = @('application/Espo/Controllers/DashboardTemplate.php')
            MustContain = @('Core\Acl\AclTest.php', 'User\AclAdminTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-50-dashboard-template-scoped-admin-acl-bypass')
        },
        @{
            Changed = @('application/Espo/Hooks/Attachment/RemoveFile.php')
            MustContain = @('Attachment\RemoveDuplicateTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/UserSecurity.php')
            MustContain = @('UserSecurity\RevokeAuthenticationTokensTest.php', 'User\AclAdminTest.php', 'Password\RecoveryTest.php', 'Tools\OAuthServer\RevokeServiceTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-30-user-security-skips-admin-password-and-superadmin-2fa')
        },
        @{
            Changed = @('application/Espo/Controllers/TwoFactorEmail.php')
            MustContain = @('UserSecurity\RevokeAuthenticationTokensTest.php', 'User\AclAdminTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-30-user-security-skips-admin-password-and-superadmin-2fa')
        },
        @{
            Changed = @('application/Espo/Services/ExternalAccount.php')
            MustContain = @('User\AclAdminTest.php', 'Settings\AccessTest.php', 'Tools\OAuthServer\RevokeServiceTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-49-external-account-integration-acl-and-token-theft')
        },
        @{
            Changed = @('application/Espo/Tools/ExternalAccount/Service.php')
            MustContain = @('User\AclAdminTest.php', 'Settings\AccessTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-49-external-account-integration-acl-and-token-theft')
        },
        @{
            Changed = @('application/Espo/Services/Integration.php')
            MustContain = @('User\AclAdminTest.php', 'Settings\AccessTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-49-external-account-integration-acl-and-token-theft')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Tools/MassEmail/SendingProcessor.php')
            MustContain = @('Email\EmailEntityTest.php', 'Stream\RecordTest.php', 'AclPermissionRegressionTest.php')
            MustDetectBugs = @('BUG-24-mass-email-acl-bypass-and-forbidden-field-exfil')
        },
        @{
            Changed = @('application/Espo/Services/User.php')
            MustContain = @('User\AclAdminTest.php', 'User\LoginTest.php')
            MustDetectBugs = @('BUG-27-password-change-leaves-oauth-tokens-active', 'BUG-28-oauth-refresh-and-deactivation-token-retention')
        },
        @{
            Changed = @('application/Espo/Controllers/AuthToken.php')
            MustContain = @('Core\Authentication\AuthToken\AuthTokenManagerTest.php', 'UserSecurity\RevokeAuthenticationTokensTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Export.php')
            MustContain = @('Export\ExportTest.php', 'ImportExportRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Import.php')
            MustContain = @('Tools\Import\ImportTest.php', 'ImportExportRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Webhook.php')
            MustContain = @('Webhook\AclTest.php', 'Webhook\ProcessingTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Portal.php')
            MustContain = @('Portal\AclTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Settings.php')
            MustContain = @('Settings\AccessTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Role.php')
            MustContain = @('Role\ServiceTest.php', 'Core\Acl\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Team.php')
            MustContain = @('Core\Acl\AclTest.php', 'Role\ServiceTest.php', 'User\AclTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Email.php')
            MustContain = @('Email\EmailEntityTest.php', 'Tools\Email\GroupFolderApplierTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Attachment.php')
            MustContain = @('Attachment\RemoveDuplicateTest.php', 'AttachmentAndSettingsSecurityRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/Pdf.php')
            MustContain = @('Tools\Pdf\InlineAttachmentAclTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/EmailTemplate.php')
            MustContain = @('Tools\EmailTemplate\ProcessorTest.php')
        },
        @{
            Changed = @('application/Espo/Tools/EntityManager/EntityManager.php')
            MustContain = @('Tools\EntityTypeManager\EntityTypeManagerTest.php')
        },
        @{
            Changed = @('application/Espo/Controllers/EntityManager.php')
            MustContain = @('Tools\EntityTypeManager\EntityTypeManagerTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Controllers/Account.php')
            MustContain = @('Account\CreateTest.php', 'CascadeDeleteOrphanRegressionTest.php', 'UserWorkflowSequenceRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Entities/Account.php')
            MustContain = @('Account\ChangeFieldsTest.php', 'CascadeDeleteOrphanRegressionTest.php', 'UserWorkflowSequenceRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Controllers/Contact.php')
            MustContain = @('CascadeDeleteOrphanRegressionTest.php', 'UserWorkflowSequenceRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Controllers/Meeting.php')
            MustContain = @('Event\EventTest.php', 'Tools\Activities\ComposeEmailAddressListTest.php', 'TimezoneDateFilterRegressionTest.php', 'AclPermissionRegressionTest.php')
        },
        @{
            Changed = @('application/Espo/Modules/Crm/Controllers/Activities.php')
            MustContain = @('Event\EventTest.php', 'Tools\Activities\ComposeEmailAddressListTest.php', 'AclPermissionRegressionTest.php')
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
        if ($c.ContainsKey('MustDetectBugs')) {
            foreach ($bugIdNeedle in @($c.MustDetectBugs)) {
                if (@($res.AutoDetectedBugIds) -notcontains $bugIdNeedle) {
                    $missingMappings.Add("$($c.Changed[0]) -> missing bug '$bugIdNeedle'")
                }
            }
        }
    }
    Add-HarnessTestResult `
        -Id 'T3-M10' `
        -Name 'verify-change.ps1 Resolve-VcImpactMapping coverage' `
        -Passed ($missingMappings.Count -eq 0) `
        -Detail $(if ($missingMappings.Count -eq 0) { "All $($cases.Count) ACL/Select/Config/Merge/Wave-6/Wave-12A security mapping cases covered." } else { $missingMappings -join '; ' })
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
        $fnBaseProofAst = Get-AstFunctionDefinition -ScriptPath $vcPath -FunctionName 'Test-VcBaseFailureProof'
        if ($null -eq $fnBaseProofAst) { throw 'Helper Test-VcBaseFailureProof not found.' }
        Invoke-Expression $fnBaseProofAst.Extent.Text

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

        # W27-6: Skipped tests on BaseRef / unfixed version MUST be rejected in verify-change.ps1 & verify-repro.ps1
        $rBaseSkippedProof = Test-VcBaseFailureProof -RunResult ([PSCustomObject]@{
            ExitCode      = 1
            OutputExcerpt = ''
            Parsed        = [PSCustomObject]@{
                ParseError = $false
                Total      = 2
                Passed     = 0
                Failed     = 1
                Errors     = 0
                Skipped    = 1
                Failures   = @([PSCustomObject]@{ kind = 'failure'; type = 'AssertionFailedError'; message = 'fail' })
            }
        }) -AllowError $false
        $rGateSkipped = Test-VcNewTestsBaseProofGate -BaseResults @(
            [PSCustomObject]@{
                File                = 'tests/unit/GoodFailTest.php'
                FailedOnBase        = $true
                ParseError          = $false
                ErrorsOnlyOnBase    = $false
                HasUnexpectedErrors = $false
                ErrorPatternMatched = $false
                CountParity         = $true
                Skipped             = 0
                Total               = 2
                TargetTotal         = 2
            },
            [PSCustomObject]@{
                File                = 'tests/unit/SkippedOnBaseTest.php'
                FailedOnBase        = $false
                ParseError          = $false
                ErrorsOnlyOnBase    = $false
                HasUnexpectedErrors = $false
                ErrorPatternMatched = $false
                CountParity         = $true
                Skipped             = 1
                Total               = 2
                TargetTotal         = 2
            }
        ) -AllowUnfixedError $false
        $vrSrcT4 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw
        $vrRejectsUnfixedSkip = ($vrSrcT4 -match '\$unfixedFailed\s*=[^\r\n]*\$unfixedRun\.Parsed\.Skipped\s*-eq\s*0')

        $vcSrc = Get-Content -LiteralPath $vcPath -Raw
        $handlesZeroOutsideOverlay = $vcSrc -match 'if\s*\(\s*\$ProveNewTestsFailOnBase\s*-and\s*\$newTestsBaseResults\.Count\s*-eq\s*0'
        $countsFlagInReproStatus = $vcSrc -match '\$hasAnyReproItem\s*=.*\$ProveNewTestsFailOnBase'

        $ok = (-not $rZero.Passed) -and (-not $rMismatch.Passed) -and $rGood.Passed `
            -and (-not $rBaseSkippedProof.ValidBaseFailure) -and (-not $rGateSkipped.Passed) -and $vrRejectsUnfixedSkip `
            -and $handlesZeroOutsideOverlay -and $countsFlagInReproStatus
        Add-HarnessTestResult `
            -Id 'T4-M5' `
            -Name 'verify-change.ps1 & verify-repro.ps1 BaseProof CountParity, 0-file & 0-skipped gate' `
            -Passed $ok `
            -Detail "zeroFilesPass=$($rZero.Passed), countMismatchPass=$($rMismatch.Passed), validPass=$($rGood.Passed), baseSkipProofValid=$($rBaseSkippedProof.ValidBaseFailure), gateSkipPass=$($rGateSkipped.Passed), vrRejectsSkip=$vrRejectsUnfixedSkip, zeroCallerWired=$handlesZeroOutsideOverlay, reproStatusWired=$countsFlagInReproStatus"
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

            (@{ headSha = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'; dirtyAppInstall = $false; isOverlay = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMismatch = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $true; isOverlay = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; isOverlay = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMissingDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = 0; isOverlay = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rZeroDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $false; isOverlay = $true } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rOverlay = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMissingOverlay = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $false; isOverlay = 'false' } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rStrOverlay = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            'null' | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rNull = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            (@{ headSha = $curHead; dirtyAppInstall = $false; isOverlay = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rClean = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            Remove-Item -LiteralPath $metaPath -Force
            $rMissing = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            $ok = (-not $rMismatch.Valid) -and (-not $rDirty.Valid) -and (-not $rMissingDirty.Valid) -and (-not $rZeroDirty.Valid) -and (-not $rOverlay.Valid) -and (-not $rMissingOverlay.Valid) -and (-not $rStrOverlay.Valid) -and (-not $rNull.Valid) -and $rClean.Valid -and (-not $rMissing.Valid)
            Add-HarnessTestResult `
                -Id 'T6-M8' `
                -Name 'run-live-repros.ps1 -SkipBuild -TargetRef headSha/dirtyAppInstall/isOverlay strict guard' `
                -Passed $ok `
                -Detail "mismatch=$($rMismatch.Valid), dirty=$($rDirty.Valid), missingDirty=$($rMissingDirty.Valid), zeroDirty=$($rZeroDirty.Valid), overlay=$($rOverlay.Valid), missingOverlay=$($rMissingOverlay.Valid), strOverlay=$($rStrOverlay.Valid), nullJson=$($rNull.Valid), clean=$($rClean.Valid), missing=$($rMissing.Valid)"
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
$mWrite = $refClass->getMethod('writeInstallState');

// Case 1: installPath does NOT exist -> MUST return false (force fullReset)
$skipWhenMissing = $m->invoke($tester, 1700000000, 'tok-abc');

// Case 2: installPath exists with bootstrap.php + application/ + matching .qa-install-state.json -> MUST return true
mkdir($installDir . '/application', 0777, true);
file_put_contents($installDir . '/bootstrap.php', "<?php\n");
$mWrite->invoke($tester, 1700000000, 'tok-abc');
$skipWhenPresent = $m->invoke($tester, 1700000000, 'tok-abc');

// Case 3: bootstrap.php deleted while dir + state remain -> MUST return false
unlink($installDir . '/bootstrap.php');
$skipWhenNoBootstrap = $m->invoke($tester, 1700000000, 'tok-abc');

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
    $noCurlExecRes = & $invokeCheckEnvJson @('-d', 'disable_functions=curl_exec')
    $noCurlInitRes = & $invokeCheckEnvJson @('-d', 'disable_functions=curl_init')
    $noSessStartRes = & $invokeCheckEnvJson @('-d', 'disable_functions=session_start')
    $noSessStatusRes = & $invokeCheckEnvJson @('-d', 'disable_functions=session_status')
    $noSessUnsetRes = & $invokeCheckEnvJson @('-d', 'disable_functions=session_unset')
    $noSessLimiterRes = & $invokeCheckEnvJson @('-d', 'disable_functions=session_cache_limiter')
    $noSessExpireRes = & $invokeCheckEnvJson @('-d', 'disable_functions=session_cache_expire')

    $normCap = @($normRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noBcCap = @($noBcRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noBcFullCap = @($noBcFullRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noFtCap = @($noFtRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noPngCap = @($noPngRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noCurlExecCap = @($noCurlExecRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noCurlInitCap = @($noCurlInitRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noSessStartCap = @($noSessStartRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noSessStatusCap = @($noSessStatusRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noSessUnsetCap = @($noSessUnsetRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noSessLimiterCap = @($noSessLimiterRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1
    $noSessExpireCap = @($noSessExpireRes.Json.checks | Where-Object { $_.name -like '*BCMath + GD FreeType*' }) | Select-Object -First 1

    $normOk = ($normRes.ExitCode -eq 0) -and [bool]$normRes.Json.ok -and ($null -ne $normCap) -and ($normCap.status -eq 'PASS')
    $noBcFailed = ($noBcRes.ExitCode -ne 0) -and (-not [bool]$noBcRes.Json.ok) -and ($null -ne $noBcCap) -and ($noBcCap.status -eq 'FAIL') -and ($noBcCap.value -match 'bcdiv')
    $noBcFullFailed = ($noBcFullRes.ExitCode -ne 0) -and (-not [bool]$noBcFullRes.Json.ok) -and ($null -ne $noBcFullCap) -and ($noBcFullCap.status -eq 'FAIL') -and ($noBcFullCap.value -match 'bcadd') -and ($noBcFullCap.value -match 'bcsub') -and ($noBcFullCap.value -match 'bccomp')
    $noFtFailed = ($noFtRes.ExitCode -ne 0) -and (-not [bool]$noFtRes.Json.ok) -and ($null -ne $noFtCap) -and ($noFtCap.status -eq 'FAIL') -and ($noFtCap.value -match 'imagettftext')
    $noPngFailed = ($noPngRes.ExitCode -ne 0) -and (-not [bool]$noPngRes.Json.ok) -and ($null -ne $noPngCap) -and ($noPngCap.status -eq 'FAIL') -and ($noPngCap.value -match 'imagepng')
    $noCurlExecFailed = ($noCurlExecRes.ExitCode -ne 0) -and (-not [bool]$noCurlExecRes.Json.ok) -and ($null -ne $noCurlExecCap) -and ($noCurlExecCap.status -eq 'FAIL') -and ($noCurlExecCap.value -match 'curl_exec')
    $noCurlInitFailed = ($noCurlInitRes.ExitCode -ne 0) -and (-not [bool]$noCurlInitRes.Json.ok) -and ($null -ne $noCurlInitCap) -and ($noCurlInitCap.status -eq 'FAIL') -and ($noCurlInitCap.value -match 'curl_init')
    $noSessStartFailed = ($noSessStartRes.ExitCode -ne 0) -and (-not [bool]$noSessStartRes.Json.ok) -and ($null -ne $noSessStartCap) -and ($noSessStartCap.status -eq 'FAIL') -and ($noSessStartCap.value -match 'session_start')
    $noSessStatusFailed = ($noSessStatusRes.ExitCode -ne 0) -and (-not [bool]$noSessStatusRes.Json.ok) -and ($null -ne $noSessStatusCap) -and ($noSessStatusCap.status -eq 'FAIL') -and ($noSessStatusCap.value -match 'session_status')
    $noSessUnsetFailed = ($noSessUnsetRes.ExitCode -ne 0) -and (-not [bool]$noSessUnsetRes.Json.ok) -and ($null -ne $noSessUnsetCap) -and ($noSessUnsetCap.status -eq 'FAIL') -and ($noSessUnsetCap.value -match 'session_unset')
    $noSessLimiterFailed = ($noSessLimiterRes.ExitCode -ne 0) -and (-not [bool]$noSessLimiterRes.Json.ok) -and ($null -ne $noSessLimiterCap) -and ($noSessLimiterCap.status -eq 'FAIL') -and ($noSessLimiterCap.value -match 'session_cache_limiter')
    $noSessExpireFailed = ($noSessExpireRes.ExitCode -ne 0) -and (-not [bool]$noSessExpireRes.Json.ok) -and ($null -ne $noSessExpireCap) -and ($noSessExpireCap.status -eq 'FAIL') -and ($noSessExpireCap.value -match 'session_cache_expire')

    $ok = $normOk -and $noBcFailed -and $noBcFullFailed -and $noFtFailed -and $noPngFailed -and $noCurlExecFailed -and $noCurlInitFailed -and $noSessStartFailed -and $noSessStatusFailed -and $noSessUnsetFailed -and $noSessLimiterFailed -and $noSessExpireFailed
    Add-HarnessTestResult `
        -Id 'T11-W5-1' `
        -Name 'check-env.php real bcmath (5 funcs) + GD FreeType/PNG + cURL + session (5 funcs) capability enforcement' `
        -Passed $ok `
        -Detail "normalOk=$normOk, disabledBcdivFails=$noBcFailed, disabledBcaddSubCompFails=$noBcFullFailed, disabledImagettftextFails=$noFtFailed, disabledImagepngFails=$noPngFailed, disabledCurlExecFails=$noCurlExecFailed, disabledCurlInitFails=$noCurlInitFailed, disabledSessionFails(start=$noSessStartFailed,status=$noSessStatusFailed,unset=$noSessUnsetFailed,limiter=$noSessLimiterFailed,expire=$noSessExpireFailed)"
}
catch {
    Add-HarnessTestResult -Id 'T11-W5-1' -Name 'check-env.php real bcmath (5 funcs) + GD FreeType/PNG + cURL capability enforcement' -Passed $false -Detail $_.Exception.Message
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
        $vcParseRuntimeOk = $false
        if ($hasGateHelper) {
            $gAllSkip = Test-QaSuiteSummaryPassed -ExitCode 0 -Total 2 -Passed 0 -Failed 0 -Errors 0 -Skipped 2 -ParseError $false
            $gPartSkip = Test-QaSuiteSummaryPassed -ExitCode 0 -Total 2 -Passed 1 -Failed 0 -Errors 0 -Skipped 1 -ParseError $false
            $gClean = Test-QaSuiteSummaryPassed -ExitCode 0 -Total 2 -Passed 2 -Failed 0 -Errors 0 -Skipped 0 -ParseError $false
            $gateHelperOk = (-not $gAllSkip) -and (-not $gPartSkip) -and $gClean

            $vcParseFn = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Parse-VcJunitXml'
            if ($null -ne $vcParseFn) {
                Invoke-Expression $vcParseFn.Extent.Text
                $pAll = Parse-VcJunitXml -Path $allSkipXml
                $pPart = Parse-VcJunitXml -Path $partSkipXml
                $gVcAll = Test-QaSuiteSummaryPassed -ExitCode 0 -Total $pAll.Total -Passed $pAll.Passed -Failed $pAll.Failed -Errors $pAll.Errors -Skipped $pAll.Skipped -ParseError $pAll.ParseError
                $gVcPart = Test-QaSuiteSummaryPassed -ExitCode 0 -Total $pPart.Total -Passed $pPart.Passed -Failed $pPart.Failed -Errors $pPart.Errors -Skipped $pPart.Skipped -ParseError $pPart.ParseError
                $vcParseRuntimeOk = (-not $pAll.ParseError) -and ($pAll.Skipped -eq 2) -and (-not $gVcAll) `
                    -and (-not $pPart.ParseError) -and ($pPart.Skipped -eq 1) -and (-not $gVcPart)
            }
        }

        $rrSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8
        $vcSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-change.ps1') -Raw -Encoding UTF8
        $rrWired = ([regex]::Matches($rrSrc, 'Test-QaSuiteSummaryPassed').Count -ge 3)
        $vcUnitWired = ($vcSrc -match '\$unitOk\s*=\s*Test-QaSuiteSummaryPassed')

        $ok = $repAllSkipFails -and $repPartSkipFails -and $gateHelperOk -and $vcParseRuntimeOk -and $rrWired -and $vcUnitWired
        Add-HarnessTestResult `
            -Id 'T12-W7-1' `
            -Name 'Skipped-test vacuous PASS rejection across generate-report, run-regression & verify-change' `
            -Passed $ok `
            -Detail "repAllSkipFails=$repAllSkipFails, repPartSkipFails=$repPartSkipFails, gateHelperOk=$gateHelperOk, vcParseRuntimeOk=$vcParseRuntimeOk, rrWired=$rrWired, vcUnitWired=$vcUnitWired"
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
    $startDbGetDefCalls = @(if ($null -ne $startDbAst) {
        $startDbAst.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Get-QaDefaults'
        }, $true)
    })
    $startDbInitLogAssigns = @(if ($null -ne $startDbAst) {
        $startDbAst.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -match 'espocrm-qa-mariadb-\$Port-init\.log'
        }, $true)
    })
    $startDbPortInitLog = ($startDbInitLogAssigns.Count -ge 1) -and (@($startDbGetDefCalls | Where-Object { $_.Extent.Text -match '-DbPort\s+\$Port' }).Count -ge 1)

    $callersMissingPort = [System.Collections.Generic.List[string]]::new()
    foreach ($scriptName in @('run-regression.ps1', 'http-smoke.ps1', 'verify-change.ps1', 'verify-repro.ps1', 'run-live-repros.ps1')) {
        $astScript = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $scriptName)
        $getDefCalls = @($astScript.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Get-QaDefaults' -and ($n.Extent.Text -match '-DbPort\s+\$DbPort')
        }, $true))
        if ($getDefCalls.Count -lt 1) {
            $callersMissingPort.Add($scriptName)
        }
    }
    $rrAstT13 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-regression.ps1')
    $rrPassesHttpPort = @($rrAstT13.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Get-QaDefaults' -and ($n.Extent.Text -match '-DbPort\s+\$DbPort') -and ($n.Extent.Text -match '-HttpPort\s+\$HttpPort')
    }, $true)).Count -ge 1

    $httpSmokeAstT13 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'http-smoke.ps1')
    $smokeDirPortScoped = @($httpSmokeAstT13.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and ($n.Value -match 'espocrm-qa-http-smoke-\$HttpPort')
    }, $true)).Count -ge 1

    $rlrAstT13 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-live-repros.ps1')
    $rlrScopedExprs = @($rlrAstT13.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and ($n.Value -match 'build\\repro-live-\$DbPort-p\$PID')
    }, $true))
    $rlrLegacyStrs = @($rlrAstT13.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.StringConstantExpressionAst] -and ($n.Value -eq 'build\repro-live')
    }, $true))
    $rlrDirScoped = ($rlrScopedExprs.Count -ge 1) -and ($rlrLegacyStrs.Count -eq 0)

    $vrAstT13 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'verify-repro.ps1')
    $vrUnfixedScoped = @($vrAstT13.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and ($n.Value -match 'espocrm-qa-unfixed-\$shortSha-\$runId')
    }, $true)).Count -ge 1

    $vcReproFnAst = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcLiveBugReproOnPackage'
    $vcReproDirScoped = ($null -ne $vcReproFnAst) -and (@($vcReproFnAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and ($n.Value -match 'build\\repro-vc-\$RefLabel-\$')
    }, $true)).Count -ge 1)

    $legacyInitLogRefs = [System.Collections.Generic.List[string]]::new()
    foreach ($psFile in (Get-ChildItem -LiteralPath $PSScriptRoot -Filter '*.ps1' -File)) {
        if ($psFile.Name -ieq 'test-qa-harness.ps1') { continue }
        $psAstFile = Parse-PowerShellAst -ScriptPath $psFile.FullName
        $badStrs = @($psAstFile.FindAll({
            param($n)
            ($n -is [System.Management.Automation.Language.StringConstantExpressionAst] -or $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst]) `
                -and ($n.Value -match 'espocrm-qa-mariadb-init\.log')
        }, $true))
        if ($badStrs.Count -gt 0) {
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
$hasBuildCmd = method_exists($cls, 'buildWorkerCommand');
$cmdWithIni = $hasBuildCmd ? $cls::buildWorkerCommand('/w.php', '/j.json', 'C:/qa/custom.ini', false) : [];
$cmdBothIni = $hasBuildCmd ? $cls::buildWorkerCommand('/w.php', '/j.json', 'C:/qa/custom.ini', '/etc/php/conf.d/x.ini') : [];
$cmdScannedOnly = $hasBuildCmd ? $cls::buildWorkerCommand('/w.php', '/j.json', false, '/usr/local/etc/php/conf.d/docker-php-ext-pdo_mysql.ini') : [];
$cmdNoIni = $hasBuildCmd ? $cls::buildWorkerCommand('/w.php', '/j.json', false, false) : [];
$cmdEmptyIni = $hasBuildCmd ? $cls::buildWorkerCommand('/w.php', '/j.json', '', '') : [];
$src = file_get_contents($argv[2]) ?: '';
$procUsesBuilder = substr_count($src, 'self::buildWorkerCommand(') >= 2;
echo json_encode([
    'hasMethod' => true,
    'path' => $cls::resolveWorkerScriptPath(),
    'hasBuildCmd' => $hasBuildCmd,
    'cmdWithIni' => $cmdWithIni,
    'cmdBothIni' => $cmdBothIni,
    'cmdScannedOnly' => $cmdScannedOnly,
    'cmdNoIni' => $cmdNoIni,
    'cmdEmptyIni' => $cmdEmptyIni,
    'procUsesBuilder' => $procUsesBuilder,
]);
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
        $cmdWithIniArr = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['cmdWithIni']) { @($resRepo.cmdWithIni) } else { @() }
        $cmdBothIniArr = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['cmdBothIni']) { @($resRepo.cmdBothIni) } else { @() }
        $cmdScannedArr = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['cmdScannedOnly']) { @($resRepo.cmdScannedOnly) } else { @() }
        $cmdNoIniArr = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['cmdNoIni']) { @($resRepo.cmdNoIni) } else { @() }
        $cmdEmptyIniArr = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['cmdEmptyIni']) { @($resRepo.cmdEmptyIni) } else { @() }
        $hasOrderedDFlag = {
            param([object[]]$Arr, [string]$Val)
            $scriptIdx = [Array]::IndexOf($Arr, '/w.php')
            if ($scriptIdx -lt 2) { return $false }
            for ($k = 1; $k -lt ($scriptIdx - 1); $k++) {
                if ([string]$Arr[$k] -eq '-d' -and [string]$Arr[$k + 1] -eq $Val) { return $true }
            }
            return $false
        }
        $allWorkerCmdsOpOk = $true
        foreach ($wArr in @($cmdWithIniArr, $cmdBothIniArr, $cmdScannedArr, $cmdNoIniArr, $cmdEmptyIniArr)) {
            if (-not (& $hasOrderedDFlag $wArr 'opcache.enable_cli=0') -or -not (& $hasOrderedDFlag $wArr 'opcache.restrict_api=')) {
                $allWorkerCmdsOpOk = $false
            }
        }
        $iniIdx = if ($cmdWithIniArr.Count -gt 0) { [Array]::IndexOf([object[]]$cmdWithIniArr, '-c') } else { -1 }
        $bothIniIdx = if ($cmdBothIniArr.Count -gt 0) { [Array]::IndexOf([object[]]$cmdBothIniArr, '-c') } else { -1 }
        $iniForwardOk = ($null -ne $resRepo) -and [bool]$resRepo.hasBuildCmd -and [bool]$resRepo.procUsesBuilder -and $allWorkerCmdsOpOk `
            -and ($iniIdx -ge 1) -and ($iniIdx + 1 -lt $cmdWithIniArr.Count) -and ($cmdWithIniArr[$iniIdx + 1] -eq 'C:/qa/custom.ini') `
            -and ($bothIniIdx -ge 1) -and ($bothIniIdx + 1 -lt $cmdBothIniArr.Count) -and ($cmdBothIniArr[$bothIniIdx + 1] -eq 'C:/qa/custom.ini') -and ($cmdBothIniArr -notcontains '-n') `
            -and ($cmdScannedArr -notcontains '-n') -and ($cmdScannedArr -notcontains '-c') `
            -and ($cmdNoIniArr -contains '-n') -and ($cmdNoIniArr -notcontains '-c') `
            -and ($cmdEmptyIniArr -contains '-n') -and ($cmdEmptyIniArr -notcontains '-c')

        $gotRepoPath = if ($null -ne $resRepo -and $null -ne $resRepo.PSObject.Properties['path']) { [string]$resRepo.path } else { "<exit=$codeRepo>" }
        $gotOverPath = if ($null -ne $resOver -and $null -ne $resOver.PSObject.Properties['path']) { [string]$resOver.path } else { "<exit=$codeOver>" }
        $ok = $repoResolvedOk -and $overrideResolvedOk -and $iniForwardOk
        Add-HarnessTestResult `
            -Id 'T14-W7-4' `
            -Name 'MultiProcessConcurrentWriteRegressionTest PSR-4 ConcurrentWorker overlay resolution & PHP INI forwarding' `
            -Passed $ok `
            -Detail "repoResolvedOk=$repoResolvedOk (got=$gotRepoPath), overrideResolvedOk=$overrideResolvedOk (got=$gotOverPath), iniForwardOk=$iniForwardOk"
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
    $smokeCalls = @($httpSmokeAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaSmokeCheck'
    }, $true))
    $smokeCallTexts = @($smokeCalls | ForEach-Object { $_.Extent.Text })
    $hasS4aVerify = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4a-verify'" -and ($_ -match 'forbiddenAcctName' -or $_ -match 'Forbidden%20Acct') }).Count -ge 1
    $hasS4ePutDeny = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4e'" -and $_ -match "-Method\s+'PUT'" -and $_ -match 'Test-QaSmokeDeniedResponse' }).Count -ge 1
    $hasS4eVerify = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4e-verify'" -and ($_ -match '\$adminAcctName' -or $_ -match 'Admin Owned Smoke') }).Count -ge 1
    $hasS4fDelDeny = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4f'" -and $_ -match "-Method\s+'DELETE'" -and $_ -match 'Test-QaSmokeDeniedResponse' }).Count -ge 1
    $hasS4fVerify = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4f-verify'" -and ($_ -match '\$adminAcctName' -or $_ -match 'Admin Owned Smoke') }).Count -ge 1
    $hasS4gExportDeny = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4g'" -and $_ -match '/api/v1/Export' -and $_ -match 'Test-QaSmokeDeniedResponse' }).Count -ge 1
    $hasS5dFileDeny = @($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S5d'" -and $_ -match '/api/v1/Attachment/file/' -and $_ -match 'Test-QaSmokeDeniedResponse' }).Count -ge 1
    $s4dChecksRealName = (@($smokeCallTexts | Where-Object { $_ -match "-Id\s+'S4d'" -and $_ -match "-ForbiddenLiterals\s+@\(\`$acctId,\s*(\`$smokeAcctName|'QA Smoke Corp')\)" }).Count -ge 1) `
        -and (@($httpSmokeAst.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] -and $n.Value -eq 'Smoke Updated' }, $true)).Count -eq 0)

    $ok = ($null -ne $fnAst) -and $helperOk -and ($wiredCount -ge 11) -and $hasS4aVerify -and $s4dChecksRealName `
        -and $hasS4ePutDeny -and $hasS4eVerify -and $hasS4fDelDeny -and $hasS4fVerify -and $hasS4gExportDeny -and $hasS5dFileDeny
    Add-HarnessTestResult `
        -Id 'T15-W7-5' `
        -Name 'http-smoke.ps1 negative auth/ACL body non-leakage, PUT/DELETE/Export/Attachment deny & DB checks' `
        -Passed $ok `
        -Detail "hasHelper=$($null -ne $fnAst), helperOk=$helperOk, wiredChecks=$wiredCount, s4aV=$hasS4aVerify, s4d=$s4dChecksRealName, s4e=$hasS4ePutDeny/$hasS4eVerify, s4f=$hasS4fDelDeny/$hasS4fVerify, s4g=$hasS4gExportDeny, s5d=$hasS5dFileDeny"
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

    # Directly execute check-env.php's live DB requirement evaluator on real probe vectors (no static regex bypass)
    $t19Dir = Join-Path $tmpRoot ("qa-harness-t19-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t19Dir -Force | Out-Null
    $liveDbEvalOk = $false
    $liveDbDetail = 'evaluateLiveDbRequirements not found'
    try {
        $probeDbEvalPhp = Join-Path $t19Dir 'probe-check-env-db.php'
        @'
<?php
declare(strict_types=1);
require $argv[1];
if (!function_exists('evaluateLiveDbRequirements')) {
    echo json_encode(['exists' => false]);
    exit(0);
}
$base = [
    'ver' => '11.4.14-MariaDB',
    'tz' => '+00:00',
    'global_tz' => '+00:00',
    'sys_tz' => 'UTC',
    'tz_diff' => '00:00:00',
    'tz_offset_sec' => 0,
    'cs' => 'utf8mb4',
    'col' => 'utf8mb4_unicode_ci',
    'max_packet' => 67108864,
    'innoDbSupport' => 'DEFAULT',
    'default_storage_engine' => 'InnoDB',
    'transaction_isolation' => 'REPEATABLE-READ',
    'sql_mode' => 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION',
    'grants' => ["GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION"],
];
$run = static function (array $override, ?array $reqSchemas = null) use ($base): array {
    $res = $reqSchemas === null
        ? evaluateLiveDbRequirements(array_merge($base, $override), 'D:\\tools\\mariadb')
        : evaluateLiveDbRequirements(array_merge($base, $override), 'D:\\tools\\mariadb', $reqSchemas);
    $map = [];
    foreach ($res['checks'] as $c) {
        $map[$c['name']] = $c['status'];
    }
    return $map;
};
$runCheckDetail = static function (array $override, ?array $reqSchemas = null) use ($base): array {
    $res = $reqSchemas === null
        ? evaluateLiveDbRequirements(array_merge($base, $override), 'D:\\tools\\mariadb')
        : evaluateLiveDbRequirements(array_merge($base, $override), 'D:\\tools\\mariadb', $reqSchemas);
    $out = [];
    foreach ($res['checks'] as $c) {
        if ($c['name'] === 'Live Database CREATE/DROP Privileges') {
            $out = $c;
            break;
        }
    }
    return $out;
};
echo json_encode([
    'exists' => true,
    'goodMaria' => $run([]),
    'goodMaria2Part' => $run(['ver' => '10.6-MariaDB']),
    'goodMysql' => $run(['ver' => '8.0.36', 'tz' => 'UTC', 'max_packet' => 16777216, 'innoDbSupport' => 'DEFAULT']),
    'goodMysql2Part' => $run(['ver' => '8.0', 'tz' => 'UTC', 'max_packet' => 16777216, 'innoDbSupport' => 'DEFAULT']),
    'oldMaria' => $run(['ver' => '10.5.25-MariaDB']),
    'oldMysql' => $run(['ver' => '5.7.44']),
    'latin1' => $run(['cs' => 'latin1', 'col' => 'latin1_swedish_ci']),
    'nonUtc' => $run(['tz' => '+08:00', 'tz_diff' => '08:00:00', 'tz_offset_sec' => 28800]),
    'nonUtcEmptyOffset' => $run(['tz' => '+08:00', 'tz_diff' => '08:00:00', 'tz_offset_sec' => '']),
    'dstLondonZeroOffset' => $run(['tz' => 'Europe/London', 'sys_tz' => 'GMT', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 0]),
    'dstSystemGmtZeroOffset' => $run(['tz' => 'SYSTEM', 'sys_tz' => 'GMT Standard Time', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 0]),
    'systemEmptyZeroOffset' => $run(['tz' => 'SYSTEM', 'sys_tz' => '', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 0]),
    'utcNonZeroOffset' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '01:00:00', 'tz_offset_sec' => 3600]),
    'utcZeroOffBadDiff' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '01:00:00', 'tz_offset_sec' => 0]),
    'utcBadOffZeroDiff' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 3600]),
    'utcMissingOffAndDiff' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '', 'tz_offset_sec' => '']),
    'utcMalformedOffStr' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 'abc']),
    'utcFractionalOffStr' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '', 'tz_offset_sec' => '0.5']),
    'utcFractionalOffFloat' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '', 'tz_offset_sec' => 0.5]),
    'utcStringZeroOff' => $run(['tz' => 'UTC', 'sys_tz' => 'UTC', 'tz_diff' => '00:00:00', 'tz_offset_sec' => '0']),
    'systemUtcZeroOffset' => $run(['tz' => 'SYSTEM', 'sys_tz' => 'UTC', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 0]),
    'plusZeroHostCst' => $run(['tz' => '+00:00', 'sys_tz' => 'China Standard Time', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 0]),
    'etcUtcZeroOffset' => $run(['tz' => 'Etc/UTC', 'sys_tz' => 'CST', 'tz_diff' => '00:00:00', 'tz_offset_sec' => 0]),
    'smallPkt' => $run(['max_packet' => 4194304]),
    'noInno' => $run(['innoDbSupport' => 'NO']),
    'ansiQuotes' => $run(['sql_mode' => 'STRICT_TRANS_TABLES,ANSI_QUOTES']),
    'noBackslash' => $run(['sql_mode' => 'NO_BACKSLASH_ESCAPES']),
    'goodSqlMode' => $run(['sql_mode' => 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION']),
    'grantSelectOnly' => $run(['grants' => ["GRANT SELECT ON *.* TO 'qa'@'localhost'"]]),
    'grantCreateUser' => $run(['grants' => ["GRANT CREATE USER ON *.* TO 'qa'@'localhost'"]]),
    'grantSplitCreateDrop' => $run(['grants' => ["GRANT CREATE ON *.* TO 'qa'@'localhost'", "GRANT DROP ON *.* TO 'qa'@'localhost'"]]),
    'grantMissingAlter' => $run(['grants' => ["GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX ON *.* TO 'qa'@'localhost'"]]),
    'grantFullExplicit' => $run(['grants' => ["GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX ON *.* TO 'qa'@'localhost'"]]),
    'grantWildcardQa' => $run(['grants' => ["GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO 'qa'@'localhost'"]]),
    'grantOtherDb' => $run(['grants' => ["GRANT ALL PRIVILEGES ON `other_db`.* TO 'qa'@'localhost'"]]),
    'grantEmpty' => $run(['grants' => []]),
    'grantCustomCiPass' => $runCheckDetail(['grants' => ["GRANT ALL PRIVILEGES ON `custom_ci`.* TO 'ci'@'localhost'"]], ['custom_ci']),
    'grantCustomCiQaWildcardFail' => $runCheckDetail(['grants' => ["GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO 'qa'@'localhost'"]], ['custom_ci']),
    'grantCustomProbeKeyPass' => $runCheckDetail(['requiredSchemas' => ['custom_probe_db'], 'grants' => ["GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX ON `custom_probe_db`.* TO 'ci'@'localhost'"]]),
    'grantCustomProbeKeyCreateDropOnlyFail' => $runCheckDetail(['requiredSchemas' => ['custom_probe_db'], 'grants' => ["GRANT CREATE, DROP ON `custom_probe_db`.* TO 'ci'@'localhost'"]]),
    'grantCustomProbeKeyFail' => $runCheckDetail(['requiredSchemas' => ['custom_probe_db'], 'grants' => ["GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO 'qa'@'localhost'"]]),
]);
'@ | Set-Content -LiteralPath $probeDbEvalPhp -Encoding UTF8

        $prevNative19 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw19 = (@(& $toolchain.PhpBin $probeDbEvalPhp $checkEnvPhpPath 2>&1) -join "`n").Trim()
            $code19 = $LASTEXITCODE
            $rawCliDbNames = (@(& $toolchain.PhpBin $checkEnvPhpPath '--db-names=custom_ci,custom_ci_w2' 2>&1) -join "`n").Trim()
            $codeCliDbNames = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative19
        }
        $cliDbNamesOk = $false
        if ($codeCliDbNames -eq 0 -and -not [string]::IsNullOrWhiteSpace($rawCliDbNames)) {
            $sc19 = $rawCliDbNames.IndexOf('{'); $ec19 = $rawCliDbNames.LastIndexOf('}')
            if ($sc19 -ge 0 -and $ec19 -gt $sc19) {
                $cliObj19 = $rawCliDbNames.Substring($sc19, $ec19 - $sc19 + 1) | ConvertFrom-Json
                if ($cliObj19.PSObject.Properties['requiredDbSchemas']) {
                    $cliSchemas = @($cliObj19.requiredDbSchemas)
                    $cliDbNamesOk = ($cliSchemas.Count -eq 2) -and ($cliSchemas[0] -eq 'custom_ci') -and ($cliSchemas[1] -eq 'custom_ci_w2')
                }
            }
        }
        $checkEnvPs1Ast19 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'check-env.ps1')
        $ps1HasReqDbNames = (@($checkEnvPs1Ast19.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.ParameterAst] -and $n.Name.VariablePath.UserPath -eq 'RequiredDbNames'
        }, $true)).Count -ge 1) -and (@($checkEnvPs1Ast19.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -match '^--db-names='
        }, $true)).Count -ge 1)

        if ($code19 -eq 0 -and -not [string]::IsNullOrWhiteSpace($raw19)) {
            $s19 = $raw19.IndexOf('{'); $e19 = $raw19.LastIndexOf('}')
            if ($s19 -ge 0 -and $e19 -gt $s19) {
                $dbRes19 = $raw19.Substring($s19, $e19 - $s19 + 1) | ConvertFrom-Json
                if ($dbRes19.PSObject.Properties['exists'] -and [bool]$dbRes19.exists) {
                    $getMapVal = {
                        param($obj, [string]$key)
                        if ($null -ne $obj -and $obj.PSObject.Properties[$key]) { return [string]$obj.$key }
                        return ''
                    }
                    $allGoodMaria = (& $getMapVal $dbRes19.goodMaria 'Live Database Version') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMaria 'Live Database Charset') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMaria 'Live Database Timezone') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMaria 'Live Database Max Allowed Packet') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMaria 'Live Database InnoDB Engine') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMaria 'Live Database SQL Mode') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMaria 'Live Database CREATE/DROP Privileges') -eq 'PASS'
                    $allGoodMysql = (& $getMapVal $dbRes19.goodMysql 'Live Database Version') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMysql 'Live Database Max Allowed Packet') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMysql 'Live Database InnoDB Engine') -eq 'PASS'
                    $good2PartOk = (& $getMapVal $dbRes19.goodMaria2Part 'Live Database Version') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.goodMysql2Part 'Live Database Version') -eq 'PASS'
                    $oldMariaFail = (& $getMapVal $dbRes19.oldMaria 'Live Database Version') -eq 'FAIL'
                    $oldMysqlFail = (& $getMapVal $dbRes19.oldMysql 'Live Database Version') -eq 'FAIL'
                    $latin1Fail = (& $getMapVal $dbRes19.latin1 'Live Database Charset') -eq 'FAIL'
                    $nonUtcFail = (& $getMapVal $dbRes19.nonUtc 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.nonUtcEmptyOffset 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.dstLondonZeroOffset 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.dstSystemGmtZeroOffset 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.systemEmptyZeroOffset 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcNonZeroOffset 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcZeroOffBadDiff 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcBadOffZeroDiff 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcMissingOffAndDiff 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcMalformedOffStr 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcFractionalOffStr 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcFractionalOffFloat 'Live Database Timezone') -eq 'FAIL' `
                        -and (& $getMapVal $dbRes19.utcStringZeroOff 'Live Database Timezone') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.systemUtcZeroOffset 'Live Database Timezone') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.plusZeroHostCst 'Live Database Timezone') -eq 'PASS' `
                        -and (& $getMapVal $dbRes19.etcUtcZeroOffset 'Live Database Timezone') -eq 'PASS'
                    $smallPktFail = (& $getMapVal $dbRes19.smallPkt 'Live Database Max Allowed Packet') -eq 'FAIL'
                    $noInnoFail = (& $getMapVal $dbRes19.noInno 'Live Database InnoDB Engine') -eq 'FAIL'
                    $sqlModeOk = ((& $getMapVal $dbRes19.ansiQuotes 'Live Database SQL Mode') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.noBackslash 'Live Database SQL Mode') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.goodSqlMode 'Live Database SQL Mode') -eq 'PASS')
                    $grantsOk = ((& $getMapVal $dbRes19.grantSelectOnly 'Live Database CREATE/DROP Privileges') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.grantCreateUser 'Live Database CREATE/DROP Privileges') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.grantSplitCreateDrop 'Live Database CREATE/DROP Privileges') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.grantMissingAlter 'Live Database CREATE/DROP Privileges') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.grantFullExplicit 'Live Database CREATE/DROP Privileges') -eq 'PASS') `
                        -and ((& $getMapVal $dbRes19.grantWildcardQa 'Live Database CREATE/DROP Privileges') -eq 'PASS') `
                        -and ((& $getMapVal $dbRes19.grantOtherDb 'Live Database CREATE/DROP Privileges') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.grantEmpty 'Live Database CREATE/DROP Privileges') -eq 'FAIL')
                    $customCiPass = ($null -ne $dbRes19.grantCustomCiPass) -and ((& $getMapVal $dbRes19.grantCustomCiPass 'status') -eq 'PASS') `
                        -and ((& $getMapVal $dbRes19.grantCustomCiPass 'required') -match 'custom_ci')
                    $customCiQaFail = ($null -ne $dbRes19.grantCustomCiQaWildcardFail) -and ((& $getMapVal $dbRes19.grantCustomCiQaWildcardFail 'status') -eq 'FAIL') `
                        -and ((& $getMapVal $dbRes19.grantCustomCiQaWildcardFail 'remediation') -match 'custom_ci')
                    $customProbePass = ($null -ne $dbRes19.grantCustomProbeKeyPass) -and ((& $getMapVal $dbRes19.grantCustomProbeKeyPass 'status') -eq 'PASS')
                    $customProbeCreateDropOnlyFail = ($null -ne $dbRes19.grantCustomProbeKeyCreateDropOnlyFail) -and ((& $getMapVal $dbRes19.grantCustomProbeKeyCreateDropOnlyFail 'status') -eq 'FAIL')
                    $customProbeFail = ($null -ne $dbRes19.grantCustomProbeKeyFail) -and ((& $getMapVal $dbRes19.grantCustomProbeKeyFail 'status') -eq 'FAIL')
                    $customSchemaOk = $customCiPass -and $customCiQaFail -and $customProbePass -and $customProbeCreateDropOnlyFail -and $customProbeFail -and $cliDbNamesOk -and $ps1HasReqDbNames
                    $liveDbEvalOk = $allGoodMaria -and $allGoodMysql -and $good2PartOk -and $oldMariaFail -and $oldMysqlFail -and $latin1Fail -and $nonUtcFail -and $smallPktFail -and $noInnoFail -and $sqlModeOk -and $grantsOk -and $customSchemaOk
                    $liveDbDetail = "goodMaria=$allGoodMaria, goodMysql=$allGoodMysql, good2Part=$good2PartOk, oldMariaFail=$oldMariaFail, oldMysqlFail=$oldMysqlFail, latin1Fail=$latin1Fail, nonUtcFail=$nonUtcFail, smallPktFail=$smallPktFail, noInnoFail=$noInnoFail, sqlMode=$sqlModeOk, grants=$grantsOk, customSchema=$customSchemaOk(ciPass=$customCiPass,ciQaFail=$customCiQaFail,probePass=$customProbePass,probeFail=$customProbeFail,cliDbNames=$cliDbNamesOk,ps1ReqDbNames=$ps1HasReqDbNames)"
                }
            }
        }
    }
    finally {
        Remove-Item -LiteralPath $t19Dir -Recurse -Force -ErrorAction SilentlyContinue
    }

    $qaDocT19 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
    $winDocT19 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
    $docsAligned = ($qaDocT19 -match 'max_allowed_packet') -and ($qaDocT19 -match 'InnoDB') `
        -and ($winDocT19 -match 'max_allowed_packet') -and ($winDocT19 -match 'InnoDB') `
        -and ($qaDocT19 -match 'ANSI_QUOTES') -and ($qaDocT19 -match 'NO_BACKSLASH_ESCAPES') `
        -and ($winDocT19 -match 'ANSI_QUOTES') -and ($winDocT19 -match 'NO_BACKSLASH_ESCAPES') `
        -and ($qaDocT19 -match 'curl_exec') -and ($winDocT19 -match 'curl_exec') `
        -and ($qaDocT19 -match 'Assert-QaDbRequirements') -and ($qaDocT19 -notmatch 'Assert-QaDbUtcTimeZone') `
        -and ($winDocT19 -match 'Assert-QaDbRequirements') -and ($winDocT19 -notmatch 'Assert-QaDbUtcTimeZone') `
        -and ($qaDocT19 -match 'build/test-<DbPort>-p<PID>') -and ($qaDocT19 -match 'build/repro-live-<DbPort>-p<PID>') `
        -and ($qaDocT19 -match 'espocrm-qa-mariadb-data\[-<DbPort>\]') `
        -and ($winDocT19 -match 'build/test-<DbPort>-p<PID>') -and ($winDocT19 -match 'espocrm-qa-mariadb-data\[-<DbPort>\]') `
        -and ($qaDocT19 -match '-RequiredDbNames') -and ($qaDocT19 -match '--db-names') `
        -and ($winDocT19 -match '-RequiredDbNames') -and ($winDocT19 -match '--db-names')

    $ok = $utcOk -and $nonUtcWarns -and $liveDbEvalOk -and $docsAligned
    Add-HarnessTestResult `
        -Id 'T19-W8-6' `
        -Name 'check-env.php non-UTC WARN, live DB evaluator vectors & QA/WINDOWS docs parity' `
        -Passed $ok `
        -Detail "utcOk=$utcOk, nonUtcWarns=$nonUtcWarns, dbEval($liveDbDetail), docsAligned=$docsAligned"
}
catch {
    Add-HarnessTestResult -Id 'T19-W8-6' -Name 'check-env.php non-UTC date.timezone WARN, strict -CheckLiveDb & docs parity' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T20 (W9-1 / W10-3): AST-verified port/PID-scoped TEST_INSTALL_PATH & per-run TEST_CONFIG_PATH ordering across 3 runners
# ---------------------------------------------------------------------------
try {
    $hasNoLegacyBuildTestStr = {
        param([System.Management.Automation.Language.Ast]$AstNode)
        $bad = @($AstNode.FindAll({
            param($n)
            ($n -is [System.Management.Automation.Language.StringConstantExpressionAst] -and ($n.Value -match '^build[/\\]test(?:[/\\]|$)')) `
                -or ($n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and ($n.Value -match '^build[/\\]test-w\$\{wIdx\}$'))
        }, $true))
        return ($bad.Count -eq 0)
    }

    $rrAst20 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-regression.ps1')
    $rrInstAssign = @($rrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] `
            -and $n.Left.Extent.Text -eq '$env:TEST_INSTALL_PATH' `
            -and $n.Right.Extent.Text -match 'singleInstallRel'
    }, $true))
    $rrCfgAssign = @($rrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] `
            -and $n.Left.Extent.Text -eq '$env:TEST_CONFIG_PATH' `
            -and $n.Right.Extent.Text -match 'singleConfigPath'
    }, $true))
    $rrPhpUnitCall = @($rrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.Extent.Text -match '\$toolchain\.PhpBin\s+@phpunitArgs'
    }, $true))
    $rrSingleScopedStr = @($rrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -eq 'build/test-$DbPort-p$PID'
    }, $true))
    $rrWorkerScopedStr = @($rrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -eq 'build/test-$DbPort-p$PID-w${wIdx}'
    }, $true))
    $rrSnapSingle = @($rrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.Extent.Text -match '\$snapshotLogDir' -and $n.Extent.Text -match '\$singleInstallAbs'
    }, $true))
    $rrOrderOk = ($rrInstAssign.Count -ge 1) -and ($rrCfgAssign.Count -ge 1) -and ($rrPhpUnitCall.Count -ge 1) `
        -and ($rrInstAssign[0].Extent.StartOffset -lt $rrPhpUnitCall[0].Extent.StartOffset) `
        -and ($rrCfgAssign[0].Extent.StartOffset -lt $rrPhpUnitCall[0].Extent.StartOffset)
    $rrScoped = $rrOrderOk -and ($rrSingleScopedStr.Count -ge 1) -and ($rrWorkerScopedStr.Count -ge 1) -and ($rrSnapSingle.Count -ge 1) -and (& $hasNoLegacyBuildTestStr $rrAst20)

    $vcAst20 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1')
    $vcSingleScopedStr = @($vcAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -eq 'build/test-$DbPort-p$PID'
    }, $true))
    $vcWorkerScopedStr = @($vcAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -eq 'build/test-$DbPort-p$PID-w${wIdx}'
    }, $true))
    $vcSingleFnAst = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcPhpUnitSingle'
    $vcInstAssign = @($vcSingleFnAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$env:TEST_INSTALL_PATH'
    }, $true))
    $vcCfgAssign = @($vcSingleFnAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$env:TEST_CONFIG_PATH'
    }, $true))
    $vcPhpCall = @($vcSingleFnAst.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.Extent.Text -match '\$PhpExe\s+@phpArgs'
    }, $true))
    $vcOrderOk = ($vcInstAssign.Count -ge 1) -and ($vcCfgAssign.Count -ge 1) -and ($vcPhpCall.Count -ge 1) `
        -and ($vcInstAssign[0].Extent.StartOffset -lt $vcPhpCall[0].Extent.StartOffset) `
        -and ($vcCfgAssign[0].Extent.StartOffset -lt $vcPhpCall[0].Extent.StartOffset)
    $vcScoped = $vcOrderOk -and ($vcSingleScopedStr.Count -ge 1) -and ($vcWorkerScopedStr.Count -ge 1) -and (& $hasNoLegacyBuildTestStr $vcAst20)

    $vrAst20 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'verify-repro.ps1')
    $vrSingleScopedStr = @($vrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] -and $n.Value -eq 'build/test-$DbPort-p$PID'
    }, $true))
    $vrInstAssign = @($vrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$env:TEST_INSTALL_PATH'
    }, $true))
    $vrCfgAssign = @($vrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$env:TEST_CONFIG_PATH'
    }, $true))
    $vrPhpCall = @($vrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.Extent.Text -match '\$toolchain\.PhpBin\s+@phpunitArgs'
    }, $true))
    $vrArtCall = @($vrAst20.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Save-QaFailureArtifacts' -and $n.Extent.Text -match '-ExtraLogDirs' -and $n.Extent.Text -match '\$buildTestDir'
    }, $true))
    $vrOrderOk = ($vrInstAssign.Count -ge 1) -and ($vrCfgAssign.Count -ge 1) -and ($vrPhpCall.Count -ge 1) `
        -and ($vrInstAssign[0].Extent.StartOffset -lt $vrPhpCall[0].Extent.StartOffset) `
        -and ($vrCfgAssign[0].Extent.StartOffset -lt $vrPhpCall[0].Extent.StartOffset)
    $vrScoped = $vrOrderOk -and ($vrSingleScopedStr.Count -ge 1) -and ($vrArtCall.Count -ge 1) -and (& $hasNoLegacyBuildTestStr $vrAst20)

    $ok = $rrScoped -and $vcScoped -and $vrScoped
    Add-HarnessTestResult `
        -Id 'T20-W9-1' `
        -Name 'AST-verified port/PID-scoped TEST_INSTALL_PATH & TEST_CONFIG_PATH ordering across 3 runners' `
        -Passed $ok `
        -Detail "runRegression=$rrScoped (order=$rrOrderOk), verifyChange=$vcScoped (order=$vcOrderOk), verifyRepro=$vrScoped (order=$vrOrderOk)"
}
catch {
    Add-HarnessTestResult -Id 'T20-W9-1' -Name 'AST-verified port/PID-scoped TEST_INSTALL_PATH & TEST_CONFIG_PATH ordering across 3 runners' -Passed $false -Detail $_.Exception.Message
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
    New-Item -ItemType Directory -Path (Join-Path $overrideApp 'ORM\Repository\Option'), (Join-Path $overrideApp 'Resources\defaults'), (Join-Path $overrideApp 'QaProbeW9'), $decoyDir -Force | Out-Null
    try {
        $origSaveCtx = Join-Path $repoRoot 'application\Espo\ORM\Repository\Option\SaveContext.php'
        Copy-Item -LiteralPath $origSaveCtx -Destination (Join-Path $overrideApp 'ORM\Repository\Option\SaveContext.php') -Force
        Copy-Item -LiteralPath (Join-Path $repoRoot 'application\Espo\Resources\defaults\class-aliases.php') -Destination (Join-Path $overrideApp 'Resources\defaults\class-aliases.php') -Force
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
        $missingProbesSmokeJson = Join-Path $t23Dir 'smoke-missing-probes.json'
        '{"installed":true}' | Set-Content -LiteralPath $missingProbesSmokeJson -Encoding UTF8
        $emptyProbesSmokeJson = Join-Path $t23Dir 'smoke-empty-probes.json'
        '{"installed":true,"httpProbes":[]}' | Set-Content -LiteralPath $emptyProbesSmokeJson -Encoding UTF8
        $nullProbesSmokeJson = Join-Path $t23Dir 'smoke-null-probes.json'
        '{"installed":true,"httpProbes":null}' | Set-Content -LiteralPath $nullProbesSmokeJson -Encoding UTF8
        $strFalseInstalledSmokeJson = Join-Path $t23Dir 'smoke-str-false-installed.json'
        '{"installed":"false","version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"name":"root","url":"http://127.0.0.1:8081/","statusCode":200,"expected":"200","ok":true}]}' | Set-Content -LiteralPath $strFalseInstalledSmokeJson -Encoding UTF8
        $strFalseProbeOkSmokeJson = Join-Path $t23Dir 'smoke-str-false-ok.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"name":"root","url":"http://127.0.0.1:8081/","statusCode":200,"expected":"200","ok":"false"}]}' | Set-Content -LiteralPath $strFalseProbeOkSmokeJson -Encoding UTF8
        $statusMismatchSmokeJson = Join-Path $t23Dir 'smoke-status-mismatch.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"name":"root","url":"http://127.0.0.1:8081/","statusCode":500,"expected":"200","ok":true}]}' | Set-Content -LiteralPath $statusMismatchSmokeJson -Encoding UTF8
        $bodyErrSmokeJson = Join-Path $t23Dir 'smoke-body-err.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"name":"root","url":"http://127.0.0.1:8081/","statusCode":200,"expected":"200","ok":true,"bodyError":"Fatal error detected"}]}' | Set-Content -LiteralPath $bodyErrSmokeJson -Encoding UTF8
        $objProbesSmokeJson = Join-Path $t23Dir 'smoke-obj-probes.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":{"name":"root","url":"http://127.0.0.1:8081/","statusCode":200,"expected":"200","ok":true}}' | Set-Content -LiteralPath $objProbesSmokeJson -Encoding UTF8
        $missingProbeFieldsSmokeJson = Join-Path $t23Dir 'smoke-missing-probe-fields.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"ok":true}]}' | Set-Content -LiteralPath $missingProbeFieldsSmokeJson -Encoding UTF8
        $validSmokeJson = Join-Path $t23Dir 'smoke-valid.json'
        '{"installed":true,"version":"10.1.4","adminUserId":"1","elapsedMs":100,"httpProbes":[{"name":"root","url":"http://127.0.0.1:8081/","statusCode":200,"expected":"200","ok":true}]}' | Set-Content -LiteralPath $validSmokeJson -Encoding UTF8
        $strFalseActualFailedProofJson = Join-Path $t23Dir 'proof-str-false-actualfailed.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":"false","outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $strFalseActualFailedProofJson -Encoding UTF8
        $strFalseAllPassedProofJson = Join-Path $t23Dir 'proof-str-false-allpassed.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":"false","deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $strFalseAllPassedProofJson -Encoding UTF8
        $strFalseDetProofJson = Join-Path $t23Dir 'proof-str-false-det.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":"false","outputExcerpt":""}}' | Set-Content -LiteralPath $strFalseDetProofJson -Encoding UTF8
        $partialProofEmptyJson = Join-Path $t23Dir 'partial-proof-empty.json'
        '{"verified":true,"fixShortSha":"abc1234","unfixed":{},"fixed":{}}' | Set-Content -LiteralPath $partialProofEmptyJson -Encoding UTF8
        $partialProofNullJson = Join-Path $t23Dir 'partial-proof-null.json'
        '{"verified":true,"fixShortSha":"abc1234","unfixed":null,"fixed":null}' | Set-Content -LiteralPath $partialProofNullJson -Encoding UTF8
        $failProofJson = Join-Path $t23Dir 'proof-fail.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":false,"unfixed":{"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"durationSec":0.1,"actualFailed":false,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $failProofJson -Encoding UTF8
        $emptyRunsProofJson = Join-Path $t23Dir 'proof-empty-runs.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":0,"fixed":{"runs":[],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $emptyRunsProofJson -Encoding UTF8
        $objRunsProofJson = Join-Path $t23Dir 'proof-obj-runs.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1},"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $objRunsProofJson -Encoding UTF8
        $unfixedNoFailProofJson = Join-Path $t23Dir 'proof-unfixed-no-fail.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"durationSec":0.1,"actualFailed":false,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $unfixedNoFailProofJson -Encoding UTF8
        $nonDetProofJson = Join-Path $t23Dir 'proof-non-det.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":false,"outputExcerpt":""}}' | Set-Content -LiteralPath $nonDetProofJson -Encoding UTF8
        $badRunProofJson = Join-Path $t23Dir 'proof-bad-run.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":0,"failed":0,"errors":0,"skipped":1,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $badRunProofJson -Encoding UTF8
        $passedNeTotalProofJson = Join-Path $t23Dir 'proof-passed-ne-total.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":2,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $passedNeTotalProofJson -Encoding UTF8
        $strFalseProofJson = Join-Path $t23Dir 'proof-str-false.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":"false","unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $strFalseProofJson -Encoding UTF8
        $nullExitProofJson = Join-Path $t23Dir 'proof-null-exit.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":null,"total":1,"passed":1,"failed":null,"errors":null,"skipped":null,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $nullExitProofJson -Encoding UTF8
        $allPassedFalseProofJson = Join-Path $t23Dir 'proof-allpassed-false.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":false,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $allPassedFalseProofJson -Encoding UTF8
        $errOnlyProofJson = Join-Path $t23Dir 'proof-err-only.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"allowUnfixedError":false,"testCountParity":true,"unfixed":{"exitCode":2,"total":1,"passed":0,"failed":0,"errors":1,"durationSec":0.1,"actualFailed":true,"parseError":false,"errorPatternMatched":false,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"parseError":false,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $errOnlyProofJson -Encoding UTF8
        $parityMismatchProofJson = Join-Path $t23Dir 'proof-parity-mismatch.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"allowUnfixedError":false,"testCountParity":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"parseError":false,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":2,"passed":2,"failed":0,"errors":0,"skipped":0,"parseError":false,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $parityMismatchProofJson -Encoding UTF8
        $repeatShortProofJson = Join-Path $t23Dir 'proof-repeat-short.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"allowUnfixedError":false,"testCountParity":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"parseError":false,"outputExcerpt":""},"repeatFixed":3,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"parseError":false,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $repeatShortProofJson -Encoding UTF8
        $parseErrProofJson = Join-Path $t23Dir 'proof-parse-err.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"allowUnfixedError":false,"testCountParity":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"parseError":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"parseError":false,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $parseErrProofJson -Encoding UTF8
        $badDurProofJson = Join-Path $t23Dir 'proof-bad-duration.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":"bad","actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $badDurProofJson -Encoding UTF8
        $badRunIdProofJson = Join-Path $t23Dir 'proof-bad-run-id.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":null,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $badRunIdProofJson -Encoding UTF8
        $badRunDurProofJson = Join-Path $t23Dir 'proof-bad-run-dur.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":null}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $badRunDurProofJson -Encoding UTF8
        $dupRunIdProofJson = Join-Path $t23Dir 'proof-dup-run-id.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":2,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1},{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $dupRunIdProofJson -Encoding UTF8
        $badSumProofJson = Join-Path $t23Dir 'proof-unfixed-bad-sum.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":1,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $badSumProofJson -Encoding UTF8
        $unfixedUnaccountedProofJson = Join-Path $t23Dir 'proof-unfixed-unaccounted.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":3,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":3,"passed":3,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $unfixedUnaccountedProofJson -Encoding UTF8
        $repeatExcessProofJson = Join-Path $t23Dir 'proof-repeat-excess.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1},{"run":2,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $repeatExcessProofJson -Encoding UTF8
        $sigMismatchProofJson = Join-Path $t23Dir 'proof-sig-mismatch.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":2,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1,"signature":"CaseA:PASS"},{"run":2,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1,"signature":"CaseB:PASS"}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $sigMismatchProofJson -Encoding UTF8
        $allowErrNoPatternProofJson = Join-Path $t23Dir 'proof-allow-err-nopat.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"allowUnfixedError":true,"expectedErrorPattern":"","testCountParity":true,"unfixed":{"exitCode":2,"total":1,"passed":0,"failed":0,"errors":1,"durationSec":0.1,"actualFailed":true,"parseError":false,"errorPatternMatched":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"parseError":false,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $allowErrNoPatternProofJson -Encoding UTF8
        $unfixedExpFailFalseProofJson = Join-Path $t23Dir 'proof-unfixed-expfail-false.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"expectedFailure":false,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $unfixedExpFailFalseProofJson -Encoding UTF8
        $allowErrValidProofJson = Join-Path $t23Dir 'proof-allow-err-valid.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"allowUnfixedError":true,"expectedErrorPattern":"PDOException","testCountParity":true,"unfixed":{"exitCode":2,"total":1,"passed":0,"failed":0,"errors":1,"durationSec":0.1,"expectedFailure":true,"actualFailed":true,"parseError":false,"errorPatternMatched":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"parseError":false,"durationSec":0.1,"signature":"CaseA:PASS"}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $allowErrValidProofJson -Encoding UTF8
        $unfixedSkippedProofJson = Join-Path $t23Dir 'proof-unfixed-skipped.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":2,"passed":0,"failed":1,"errors":0,"skipped":1,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":2,"passed":2,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $unfixedSkippedProofJson -Encoding UTF8
        $mixedRunsProofJson = Join-Path $t23Dir 'proof-mixed-runs.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":2,"fixed":{"runs":[{"run":1,"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"skipped":0,"durationSec":0.1},{"run":2,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $mixedRunsProofJson -Encoding UTF8
        $validProofJson = Join-Path $t23Dir 'proof-valid.json'
        '{"fixShortSha":"abc1234","fixSubject":"Test","testPath":"t.php","filter":"","parentCommit":"abc1234~1","touchedApplicationFiles":["a.php"],"verified":true,"unfixed":{"exitCode":1,"total":1,"passed":0,"failed":1,"errors":0,"durationSec":0.1,"actualFailed":true,"outputExcerpt":""},"repeatFixed":1,"fixed":{"runs":[{"run":1,"exitCode":0,"total":1,"passed":1,"failed":0,"errors":0,"skipped":0,"durationSec":0.1}],"allPassed":true,"deterministic":true,"outputExcerpt":""}}' | Set-Content -LiteralPath $validProofJson -Encoding UTF8

        $mdEmpty = Join-Path $t23Dir 'out-empty.md'
        $mdSmokeFail = Join-Path $t23Dir 'out-smoke-fail.md'
        $mdSmokeMiss = Join-Path $t23Dir 'out-smoke-miss.md'
        $mdSmokeEmptyObj = Join-Path $t23Dir 'out-smoke-empty-obj.md'
        $mdSmokeNull = Join-Path $t23Dir 'out-smoke-null.md'
        $mdSmokePartial = Join-Path $t23Dir 'out-smoke-partial.md'
        $mdSmokeMissingProbes = Join-Path $t23Dir 'out-smoke-missing-probes.md'
        $mdSmokeEmptyProbes = Join-Path $t23Dir 'out-smoke-empty-probes.md'
        $mdSmokeNullProbes = Join-Path $t23Dir 'out-smoke-null-probes.md'
        $mdSmokeStrFalseInst = Join-Path $t23Dir 'out-smoke-str-false-inst.md'
        $mdSmokeStrFalseOk = Join-Path $t23Dir 'out-smoke-str-false-ok.md'
        $mdSmokeStatusMismatch = Join-Path $t23Dir 'out-smoke-status-mismatch.md'
        $mdSmokeBodyErr = Join-Path $t23Dir 'out-smoke-body-err.md'
        $mdSmokeObjProbes = Join-Path $t23Dir 'out-smoke-obj-probes.md'
        $mdSmokeMissFields = Join-Path $t23Dir 'out-smoke-miss-fields.md'
        $mdSmokeValid = Join-Path $t23Dir 'out-smoke-valid.md'
        $mdProofStrFalseActualFailed = Join-Path $t23Dir 'out-proof-str-false-actualfailed.md'
        $mdProofStrFalseAllPassed = Join-Path $t23Dir 'out-proof-str-false-allpassed.md'
        $mdProofStrFalseDet = Join-Path $t23Dir 'out-proof-str-false-det.md'
        $mdProofFail = Join-Path $t23Dir 'out-proof-fail.md'
        $mdProofCorrupt = Join-Path $t23Dir 'out-proof-corrupt.md'
        $mdProofEmptyObj = Join-Path $t23Dir 'out-proof-empty-obj.md'
        $mdProofNull = Join-Path $t23Dir 'out-proof-null.md'
        $mdProofPartialEmpty = Join-Path $t23Dir 'out-proof-partial-empty.md'
        $mdProofPartialNull = Join-Path $t23Dir 'out-proof-partial-null.md'
        $mdProofEmptyRuns = Join-Path $t23Dir 'out-proof-empty-runs.md'
        $mdProofObjRuns = Join-Path $t23Dir 'out-proof-obj-runs.md'
        $mdProofUnfixedNoFail = Join-Path $t23Dir 'out-proof-unfixed-no-fail.md'
        $mdProofNonDet = Join-Path $t23Dir 'out-proof-non-det.md'
        $mdProofBadRun = Join-Path $t23Dir 'out-proof-bad-run.md'
        $mdProofPassedNeTotal = Join-Path $t23Dir 'out-proof-passed-ne-total.md'
        $mdProofStrFalse = Join-Path $t23Dir 'out-proof-str-false.md'
        $mdProofNullExit = Join-Path $t23Dir 'out-proof-null-exit.md'
        $mdProofAllPassedFalse = Join-Path $t23Dir 'out-proof-allpassed-false.md'
        $mdProofErrOnly = Join-Path $t23Dir 'out-proof-err-only.md'
        $mdProofParityMismatch = Join-Path $t23Dir 'out-proof-parity-mismatch.md'
        $mdProofRepeatShort = Join-Path $t23Dir 'out-proof-repeat-short.md'
        $mdProofParseErr = Join-Path $t23Dir 'out-proof-parse-err.md'
        $mdProofBadDur = Join-Path $t23Dir 'out-proof-bad-dur.md'
        $mdProofBadRunId = Join-Path $t23Dir 'out-proof-bad-run-id.md'
        $mdProofBadRunDur = Join-Path $t23Dir 'out-proof-bad-run-dur.md'
        $mdProofDupRunId = Join-Path $t23Dir 'out-proof-dup-run-id.md'
        $mdProofBadSum = Join-Path $t23Dir 'out-proof-bad-sum.md'
        $mdProofUnfixedUnaccounted = Join-Path $t23Dir 'out-proof-unfixed-unaccounted.md'
        $mdProofRepeatExcess = Join-Path $t23Dir 'out-proof-repeat-excess.md'
        $mdProofSigMismatch = Join-Path $t23Dir 'out-proof-sig-mismatch.md'
        $mdProofAllowErrNoPat = Join-Path $t23Dir 'out-proof-allow-err-nopat.md'
        $mdProofUnfixedExpFailFalse = Join-Path $t23Dir 'out-proof-unfixed-expfail-false.md'
        $mdProofAllowErrValid = Join-Path $t23Dir 'out-proof-allow-err-valid.md'
        $mdProofUnfixedSkipped = Join-Path $t23Dir 'out-proof-unfixed-skipped.md'
        $mdProofMixedRuns = Join-Path $t23Dir 'out-proof-mixed-runs.md'
        $mdProofValid = Join-Path $t23Dir 'out-proof-valid.md'
        $mdSkip = Join-Path $t23Dir 'out-skip.md'
        $mdOverrideSkipPass = Join-Path $t23Dir 'out-override-skip-pass.md'
        $mdOverrideProofFailPass = Join-Path $t23Dir 'out-override-proof-fail-pass.md'
        $mdOverrideEmptyPass = Join-Path $t23Dir 'out-override-empty-pass.md'
        $mdOverrideDowngradeFail = Join-Path $t23Dir 'out-override-downgrade-fail.md'
        $mdOverridePadPass = Join-Path $t23Dir 'out-override-pad-pass.md'
        $mdOverridePadFail = Join-Path $t23Dir 'out-override-pad-fail.md'
        $mdOverrideWarnLower = Join-Path $t23Dir 'out-override-warn-lower.md'
        $mdOverrideInvalidOk = Join-Path $t23Dir 'out-override-invalid-ok.md'
        $mdOverrideInvalidInject = Join-Path $t23Dir 'out-override-invalid-inject.md'

        & $genReportPath -JunitFiles @($passXml, $emptyXml) -OutputPath $mdEmpty | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $failSmokeJson -OutputPath $mdSmokeFail | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson (Join-Path $t23Dir 'missing-smoke.json') -OutputPath $mdSmokeMiss | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $emptyObjJson -OutputPath $mdSmokeEmptyObj | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $nullJson -OutputPath $mdSmokeNull | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $partialSmokeJson -OutputPath $mdSmokePartial | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $missingProbesSmokeJson -OutputPath $mdSmokeMissingProbes | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $emptyProbesSmokeJson -OutputPath $mdSmokeEmptyProbes | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $nullProbesSmokeJson -OutputPath $mdSmokeNullProbes | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $strFalseInstalledSmokeJson -OutputPath $mdSmokeStrFalseInst | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $strFalseProbeOkSmokeJson -OutputPath $mdSmokeStrFalseOk | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $statusMismatchSmokeJson -OutputPath $mdSmokeStatusMismatch | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $bodyErrSmokeJson -OutputPath $mdSmokeBodyErr | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $objProbesSmokeJson -OutputPath $mdSmokeObjProbes | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $missingProbeFieldsSmokeJson -OutputPath $mdSmokeMissFields | Out-Null
        & $genReportPath -JunitFiles @($passXml) -InstallSmokeJson $validSmokeJson -OutputPath $mdSmokeValid | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($strFalseActualFailedProofJson) -OutputPath $mdProofStrFalseActualFailed | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($strFalseAllPassedProofJson) -OutputPath $mdProofStrFalseAllPassed | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($strFalseDetProofJson) -OutputPath $mdProofStrFalseDet | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($failProofJson) -OutputPath $mdProofFail | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($corruptJson) -OutputPath $mdProofCorrupt | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($emptyObjJson) -OutputPath $mdProofEmptyObj | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($nullJson) -OutputPath $mdProofNull | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($partialProofEmptyJson) -OutputPath $mdProofPartialEmpty | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($partialProofNullJson) -OutputPath $mdProofPartialNull | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($emptyRunsProofJson) -OutputPath $mdProofEmptyRuns | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($objRunsProofJson) -OutputPath $mdProofObjRuns | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($unfixedNoFailProofJson) -OutputPath $mdProofUnfixedNoFail | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($nonDetProofJson) -OutputPath $mdProofNonDet | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($badRunProofJson) -OutputPath $mdProofBadRun | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($passedNeTotalProofJson) -OutputPath $mdProofPassedNeTotal | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($strFalseProofJson) -OutputPath $mdProofStrFalse | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($nullExitProofJson) -OutputPath $mdProofNullExit | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($allPassedFalseProofJson) -OutputPath $mdProofAllPassedFalse | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($errOnlyProofJson) -OutputPath $mdProofErrOnly | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($parityMismatchProofJson) -OutputPath $mdProofParityMismatch | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($repeatShortProofJson) -OutputPath $mdProofRepeatShort | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($parseErrProofJson) -OutputPath $mdProofParseErr | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($badDurProofJson) -OutputPath $mdProofBadDur | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($badRunIdProofJson) -OutputPath $mdProofBadRunId | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($badRunDurProofJson) -OutputPath $mdProofBadRunDur | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($dupRunIdProofJson) -OutputPath $mdProofDupRunId | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($badSumProofJson) -OutputPath $mdProofBadSum | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($unfixedUnaccountedProofJson) -OutputPath $mdProofUnfixedUnaccounted | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($repeatExcessProofJson) -OutputPath $mdProofRepeatExcess | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($sigMismatchProofJson) -OutputPath $mdProofSigMismatch | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($allowErrNoPatternProofJson) -OutputPath $mdProofAllowErrNoPat | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($unfixedExpFailFalseProofJson) -OutputPath $mdProofUnfixedExpFailFalse | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($allowErrValidProofJson) -OutputPath $mdProofAllowErrValid | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($unfixedSkippedProofJson) -OutputPath $mdProofUnfixedSkipped | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($mixedRunsProofJson) -OutputPath $mdProofMixedRuns | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($validProofJson) -OutputPath $mdProofValid | Out-Null
        & $genReportPath -JunitFiles @($skipXml) -OutputPath $mdSkip | Out-Null
        & $genReportPath -JunitFiles @($skipXml) -OutputPath $mdOverrideSkipPass -OverallStatusOverride 'PASS' | Out-Null
        & $genReportPath -JunitFiles @($passXml) -ProofJson @($failProofJson) -OutputPath $mdOverrideProofFailPass -OverallStatusOverride 'PASS' | Out-Null
        & $genReportPath -JunitFiles @() -OutputPath $mdOverrideEmptyPass -OverallStatusOverride 'PASS' | Out-Null
        & $genReportPath -JunitFiles @($passXml) -OutputPath $mdOverrideDowngradeFail -OverallStatusOverride 'FAIL' | Out-Null
        & $genReportPath -JunitFiles @($passXml) -OutputPath $mdOverridePadPass -OverallStatusOverride '  PASS  ' | Out-Null
        & $genReportPath -JunitFiles @($passXml) -OutputPath $mdOverridePadFail -OverallStatusOverride '  FAIL  ' | Out-Null
        & $genReportPath -JunitFiles @($passXml) -OutputPath $mdOverrideWarnLower -OverallStatusOverride '  warn  ' | Out-Null
        $ovInvalidOkThrew = $false
        try { & $genReportPath -JunitFiles @($passXml) -OutputPath $mdOverrideInvalidOk -OverallStatusOverride 'OK' | Out-Null } catch { $ovInvalidOkThrew = $true }
        $ovInvalidInjectThrew = $false
        try { & $genReportPath -JunitFiles @($passXml) -OutputPath $mdOverrideInvalidInject -OverallStatusOverride 'WARN | **INJECT**' | Out-Null } catch { $ovInvalidInjectThrew = $true }

        $cEmpty = (Get-Content -LiteralPath $mdEmpty -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cSmokeFail = (Get-Content -LiteralPath $mdSmokeFail -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cSmokeMiss = (Get-Content -LiteralPath $mdSmokeMiss -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $tSmokeEmptyObj = Get-Content -LiteralPath $mdSmokeEmptyObj -Raw
        $cSmokeEmptyObj = ($tSmokeEmptyObj -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeEmptyObj -match '> Error: \S+')
        $tSmokeNull = Get-Content -LiteralPath $mdSmokeNull -Raw
        $cSmokeNull = ($tSmokeNull -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeNull -match '> Error: \S+')
        $cSmokePartial = (Get-Content -LiteralPath $mdSmokePartial -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $tSmokeMissingProbes = Get-Content -LiteralPath $mdSmokeMissingProbes -Raw
        $cSmokeMissingProbes = ($tSmokeMissingProbes -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeMissingProbes -match 'httpProbes')
        $tSmokeEmptyProbes = Get-Content -LiteralPath $mdSmokeEmptyProbes -Raw
        $cSmokeEmptyProbes = ($tSmokeEmptyProbes -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeEmptyProbes -match 'httpProbes')
        $tSmokeNullProbes = Get-Content -LiteralPath $mdSmokeNullProbes -Raw
        $cSmokeNullProbes = ($tSmokeNullProbes -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeNullProbes -match 'httpProbes')
        $tSmokeStrFalseInst = Get-Content -LiteralPath $mdSmokeStrFalseInst -Raw
        $cSmokeStrFalseInst = ($tSmokeStrFalseInst -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeStrFalseInst -match 'Fresh Install.*\|\s*FAIL')
        $tSmokeStrFalseOk = Get-Content -LiteralPath $mdSmokeStrFalseOk -Raw
        $cSmokeStrFalseOk = ($tSmokeStrFalseOk -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeStrFalseOk -match 'HTTP Probe.*\|\s*FAIL')
        $tSmokeStatusMismatch = Get-Content -LiteralPath $mdSmokeStatusMismatch -Raw
        $cSmokeStatusMismatch = ($tSmokeStatusMismatch -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeStatusMismatch -match 'HTTP Probe.*\|\s*FAIL')
        $tSmokeBodyErr = Get-Content -LiteralPath $mdSmokeBodyErr -Raw
        $cSmokeBodyErr = ($tSmokeBodyErr -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeBodyErr -match 'HTTP Probe.*\|\s*FAIL')
        $tSmokeObjProbes = Get-Content -LiteralPath $mdSmokeObjProbes -Raw
        $cSmokeObjProbes = ($tSmokeObjProbes -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeObjProbes -match 'httpProbes')
        $tSmokeMissFields = Get-Content -LiteralPath $mdSmokeMissFields -Raw
        $cSmokeMissFields = ($tSmokeMissFields -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tSmokeMissFields -match 'HTTP Probe.*\|\s*FAIL')
        $cSmokeValidPass = (Get-Content -LiteralPath $mdSmokeValid -Raw) -match 'Overall Status\s*\|\s*\*\*PASS\*\*'
        $tProofStrFalseActualFailed = Get-Content -LiteralPath $mdProofStrFalseActualFailed -Raw
        $cProofStrFalseActualFailed = ($tProofStrFalseActualFailed -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofStrFalseActualFailed -match '\|\s*NO\s*\|') -and ($tProofStrFalseActualFailed -match '\(\*\*FAILED\*\*\)')
        $tProofStrFalseAllPassed = Get-Content -LiteralPath $mdProofStrFalseAllPassed -Raw
        $cProofStrFalseAllPassed = ($tProofStrFalseAllPassed -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofStrFalseAllPassed -match '\*\*All Passed\*\*:\s*NO') -and ($tProofStrFalseAllPassed -match '\(\*\*FAILED\*\*\)')
        $tProofStrFalseDet = Get-Content -LiteralPath $mdProofStrFalseDet -Raw
        $cProofStrFalseDet = ($tProofStrFalseDet -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofStrFalseDet -match '\*\*Deterministic Across Runs\*\*:\s*NO') -and ($tProofStrFalseDet -match '\(\*\*FAILED\*\*\)')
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
        $tProofEmptyRuns = Get-Content -LiteralPath $mdProofEmptyRuns -Raw
        $cProofEmptyRuns = ($tProofEmptyRuns -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofEmptyRuns -match 'fixed\.runs')
        $tProofObjRuns = Get-Content -LiteralPath $mdProofObjRuns -Raw
        $cProofObjRuns = ($tProofObjRuns -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofObjRuns -match 'fixed\.runs')
        $tProofUnfixedNoFail = Get-Content -LiteralPath $mdProofUnfixedNoFail -Raw
        $cProofUnfixedNoFail = ($tProofUnfixedNoFail -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofUnfixedNoFail -match '\(\*\*FAILED\*\*\)')
        $tProofNonDet = Get-Content -LiteralPath $mdProofNonDet -Raw
        $cProofNonDet = ($tProofNonDet -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofNonDet -match '\(\*\*FAILED\*\*\)')
        $tProofBadRun = Get-Content -LiteralPath $mdProofBadRun -Raw
        $cProofBadRun = ($tProofBadRun -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($tProofBadRun -match '\(\*\*FAILED\*\*\)') `
            -and ($tProofBadRun -match '\*\*All Passed\*\*:\s*NO')
        $tProofPassedNeTotal = Get-Content -LiteralPath $mdProofPassedNeTotal -Raw
        $cProofPassedNeTotal = ($tProofPassedNeTotal -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofPassedNeTotal -match '\(\*\*FAILED\*\*\)')
        $tProofStrFalse = Get-Content -LiteralPath $mdProofStrFalse -Raw
        $cProofStrFalse = ($tProofStrFalse -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofStrFalse -match '\(\*\*FAILED\*\*\)')
        $tProofNullExit = Get-Content -LiteralPath $mdProofNullExit -Raw
        $cProofNullExit = ($tProofNullExit -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofNullExit -match '\(\*\*FAILED\*\*\)')
        $tProofAllPassedFalse = Get-Content -LiteralPath $mdProofAllPassedFalse -Raw
        $cProofAllPassedFalse = ($tProofAllPassedFalse -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofAllPassedFalse -match '\(\*\*FAILED\*\*\)')
        $tProofErrOnly = Get-Content -LiteralPath $mdProofErrOnly -Raw
        $cProofErrOnly = ($tProofErrOnly -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($tProofErrOnly -match '\(\*\*FAILED\*\*\)') `
            -and ($tProofErrOnly -notmatch 'YES \(Failed as expected\)')
        $tProofParityMismatch = Get-Content -LiteralPath $mdProofParityMismatch -Raw
        $cProofParityMismatch = ($tProofParityMismatch -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofParityMismatch -match '\(\*\*FAILED\*\*\)')
        $tProofRepeatShort = Get-Content -LiteralPath $mdProofRepeatShort -Raw
        $cProofRepeatShort = ($tProofRepeatShort -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($tProofRepeatShort -match '\(\*\*FAILED\*\*\)') `
            -and ($tProofRepeatShort -match '\*\*All Passed\*\*:\s*NO') `
            -and ($tProofRepeatShort -match '\*\*Deterministic Across Runs\*\*:\s*NO')
        $tProofParseErr = Get-Content -LiteralPath $mdProofParseErr -Raw
        $cProofParseErr = ($tProofParseErr -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofParseErr -match '\(\*\*FAILED\*\*\)')
        $tProofBadDur = Get-Content -LiteralPath $mdProofBadDur -Raw
        $cProofBadDur = ($tProofBadDur -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofBadDur -notmatch 'Failed to render proof JSON')
        $tProofBadRunId = Get-Content -LiteralPath $mdProofBadRunId -Raw
        $cProofBadRunId = ($tProofBadRunId -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofBadRunId -notmatch 'Failed to render proof JSON')
        $tProofBadRunDur = Get-Content -LiteralPath $mdProofBadRunDur -Raw
        $cProofBadRunDur = ($tProofBadRunDur -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofBadRunDur -notmatch 'Failed to render proof JSON')
        $tProofDupRunId = Get-Content -LiteralPath $mdProofDupRunId -Raw
        $cProofDupRunId = ($tProofDupRunId -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofDupRunId -match '\(\*\*FAILED\*\*\)')
        $tProofBadSum = Get-Content -LiteralPath $mdProofBadSum -Raw
        $cProofBadSum = ($tProofBadSum -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofBadSum -match '\(\*\*FAILED\*\*\)')
        $tProofUnfixedUnaccounted = Get-Content -LiteralPath $mdProofUnfixedUnaccounted -Raw
        $cProofUnfixedUnaccounted = ($tProofUnfixedUnaccounted -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofUnfixedUnaccounted -match '\(\*\*FAILED\*\*\)')
        $tProofRepeatExcess = Get-Content -LiteralPath $mdProofRepeatExcess -Raw
        $cProofRepeatExcess = ($tProofRepeatExcess -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofRepeatExcess -match '\(\*\*FAILED\*\*\)')
        $tProofSigMismatch = Get-Content -LiteralPath $mdProofSigMismatch -Raw
        $cProofSigMismatch = ($tProofSigMismatch -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($tProofSigMismatch -match '\(\*\*FAILED\*\*\)') `
            -and ($tProofSigMismatch -match '\*\*Deterministic Across Runs\*\*:\s*NO')
        $tProofAllowErrNoPat = Get-Content -LiteralPath $mdProofAllowErrNoPat -Raw
        $cProofAllowErrNoPat = ($tProofAllowErrNoPat -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofAllowErrNoPat -match '\(\*\*FAILED\*\*\)')
        $tProofUnfixedExpFailFalse = Get-Content -LiteralPath $mdProofUnfixedExpFailFalse -Raw
        $cProofUnfixedExpFailFalse = ($tProofUnfixedExpFailFalse -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') -and ($tProofUnfixedExpFailFalse -match '\(\*\*FAILED\*\*\)')
        $vrEmitsSignature23 = (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw -Encoding UTF8) -match 'signature\s*=\s*\$_\.signature'
        $tProofAllowErrValid = Get-Content -LiteralPath $mdProofAllowErrValid -Raw
        $cProofAllowErrValid = ($tProofAllowErrValid -match 'Overall Status\s*\|\s*\*\*PASS\*\*') -and ($tProofAllowErrValid -match '\(\*\*VERIFIED\*\*\)')
        $tProofUnfixedSkipped = Get-Content -LiteralPath $mdProofUnfixedSkipped -Raw
        $cProofUnfixedSkipped = ($tProofUnfixedSkipped -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($tProofUnfixedSkipped -match '\(\*\*FAILED\*\*\)') `
            -and ($tProofUnfixedSkipped -notmatch 'YES \(Failed as expected\)') `
            -and ($tProofUnfixedSkipped -match '(?s)Unfixed Version Result.*?\|\s*Errors\s*\|\s*Skipped\s*\|\s*Duration.*?\|\s*1\s*\|\s*2\s*\|\s*0\s*\|\s*1\s*\|\s*0\s*\|\s*1\s*\|\s*0\.100\s*\|\s*NO\b.*?Fixed Version')
        $tProofMixedRuns = Get-Content -LiteralPath $mdProofMixedRuns -Raw
        $cProofMixedRuns = ($tProofMixedRuns -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($tProofMixedRuns -match '\(\*\*FAILED\*\*\)') `
            -and ($tProofMixedRuns -match '\*\*All Passed\*\*:\s*NO') `
            -and ($tProofMixedRuns -match '\*\*Deterministic Across Runs\*\*:\s*NO')
        $tProofValid = Get-Content -LiteralPath $mdProofValid -Raw
        $cProofValid = ($tProofValid -match 'Overall Status\s*\|\s*\*\*PASS\*\*') `
            -and ($tProofValid -match '\(\*\*VERIFIED\*\*\)') `
            -and ($tProofValid -match '(?s)Unfixed Version Result.*?\|\s*Errors\s*\|\s*Skipped\s*\|\s*Duration.*?\|\s*1\s*\|\s*1\s*\|\s*0\s*\|\s*1\s*\|\s*0\s*\|\s*0\s*\|\s*0\.100\s*\|\s*YES \(Failed as expected\)\s*\|.*?Fixed Version') `
            -and ($tProofValid -match '\*\*All Passed\*\*:\s*YES') `
            -and ($tProofValid -match '\*\*Deterministic Across Runs\*\*:\s*YES')
        $skipText = Get-Content -LiteralPath $mdSkip -Raw
        $cSkipDetail = ($skipText -match 'Overall Status\s*\|\s*\*\*FAIL\*\*') `
            -and ($skipText -match '### \[SKIPPED\] `Skip::testSkippedOne`') `
            -and ($skipText -match 'db missing') `
            -and ($skipText -notmatch '_No failures, errors, or skipped tests\._')

        # W24-2 + W27-6: -OverallStatusOverride must be strictly allowlisted (PASS/WARN/FAIL) & downgrade-only
        # (PASS cannot mask FAIL or EMPTY; arbitrary/markdown-injecting values must throw),
        # and verify-repro.ps1 must only pass -OverallStatusOverride 'FAIL' when -not $verified.
        $cOvSkipPass = (Get-Content -LiteralPath $mdOverrideSkipPass -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cOvProofFailPass = (Get-Content -LiteralPath $mdOverrideProofFailPass -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cOvEmptyPass = (Get-Content -LiteralPath $mdOverrideEmptyPass -Raw) -match 'Overall Status\s*\|\s*\*\*EMPTY\*\*'
        $cOvDowngradeFail = (Get-Content -LiteralPath $mdOverrideDowngradeFail -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cOvPadPass = (Get-Content -LiteralPath $mdOverridePadPass -Raw) -match 'Overall Status\s*\|\s*\*\*PASS\*\*'
        $cOvPadFail = (Get-Content -LiteralPath $mdOverridePadFail -Raw) -match 'Overall Status\s*\|\s*\*\*FAIL\*\*'
        $cOvWarnNorm = (Get-Content -LiteralPath $mdOverrideWarnLower -Raw) -match 'Overall Status\s*\|\s*\*\*WARN\*\*'
        $vrSrc23 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw -Encoding UTF8
        $vrNoPassOverride23 = ($vrSrc23 -notmatch '(?i)-OverallStatusOverride\s+[''"]?PASS[''"]?') `
            -and ($vrSrc23 -notmatch '(?i)-OverallStatusOverride\s+\$\([^)]*PASS') `
            -and ($vrSrc23 -notmatch '(?i)OverallStatusOverride\s*=\s*[''"]PASS[''"]')
        $cOverrideDowngradeOnly = $cOvSkipPass -and $cOvProofFailPass -and $cOvEmptyPass -and $cOvDowngradeFail -and $cOvPadPass -and $cOvPadFail -and $cOvWarnNorm -and $ovInvalidOkThrew -and $ovInvalidInjectThrew -and $vrNoPassOverride23

        $ok = $cEmpty -and $cSmokeFail -and $cSmokeMiss -and $cSmokeEmptyObj -and $cSmokeNull -and $cSmokePartial -and $cSmokeMissingProbes -and $cSmokeEmptyProbes -and $cSmokeNullProbes -and $cSmokeStrFalseInst -and $cSmokeStrFalseOk -and $cSmokeStatusMismatch -and $cSmokeBodyErr -and $cSmokeObjProbes -and $cSmokeMissFields -and $cSmokeValidPass `
            -and $cProofFail -and $cProofCorrupt -and $cProofEmptyObj -and $cProofNull -and $cProofPartialEmpty -and $cProofPartialNull `
            -and $cProofEmptyRuns -and $cProofObjRuns -and $cProofUnfixedNoFail -and $cProofNonDet -and $cProofBadRun -and $cProofPassedNeTotal -and $cProofStrFalse -and $cProofStrFalseActualFailed -and $cProofStrFalseAllPassed -and $cProofStrFalseDet -and $cProofNullExit -and $cProofAllPassedFalse `
            -and $cProofErrOnly -and $cProofParityMismatch -and $cProofRepeatShort -and $cProofRepeatExcess -and $cProofSigMismatch -and $cProofAllowErrNoPat -and $cProofUnfixedExpFailFalse -and $cProofUnfixedSkipped -and $cProofMixedRuns -and $vrEmitsSignature23 -and $cProofParseErr -and $cProofBadDur -and $cProofBadRunId -and $cProofBadRunDur -and $cProofDupRunId -and $cProofBadSum -and $cProofUnfixedUnaccounted -and $cProofAllowErrValid -and $cProofValid -and $cSkipDetail -and $cOverrideDowngradeOnly
        Add-HarnessTestResult `
            -Id 'T23-W9-4' `
            -Name 'generate-report.ps1 rejects empty suites, bad/partial/contradictory smoke/proof JSON, downgrade-only allowlisted override & skipped details' `
            -Passed $ok `
            -Detail "empty=$cEmpty, smoke(fail=$cSmokeFail,miss=$cSmokeMiss,emptyObj=$cSmokeEmptyObj,null=$cSmokeNull,partial=$cSmokePartial,missProbes=$cSmokeMissingProbes,emptyProbes=$cSmokeEmptyProbes,nullProbes=$cSmokeNullProbes,strInst=$cSmokeStrFalseInst,strOk=$cSmokeStrFalseOk,statusMismatch=$cSmokeStatusMismatch,bodyErr=$cSmokeBodyErr,objProbes=$cSmokeObjProbes,missFields=$cSmokeMissFields,validPass=$cSmokeValidPass), proof(fail=$cProofFail,corrupt=$cProofCorrupt,emptyObj=$cProofEmptyObj,null=$cProofNull,partEmpty=$cProofPartialEmpty,partNull=$cProofPartialNull,emptyRuns=$cProofEmptyRuns,objRuns=$cProofObjRuns,unfixNoFail=$cProofUnfixedNoFail,nonDet=$cProofNonDet,badRun=$cProofBadRun,passNeTot=$cProofPassedNeTotal,strFalse=$cProofStrFalse,strActualFail=$cProofStrFalseActualFailed,strAllPass=$cProofStrFalseAllPassed,strDet=$cProofStrFalseDet,nullExit=$cProofNullExit,allPassFalse=$cProofAllPassedFalse,errOnly=$cProofErrOnly,parity=$cProofParityMismatch,repShort=$cProofRepeatShort,repExcess=$cProofRepeatExcess,sigMis=$cProofSigMismatch,allowNoPat=$cProofAllowErrNoPat,expFailFalse=$cProofUnfixedExpFailFalse,unfixSkip=$cProofUnfixedSkipped,mixedRuns=$cProofMixedRuns,vrSig=$vrEmitsSignature23,parseErr=$cProofParseErr,badDur=$cProofBadDur,badRunId=$cProofBadRunId,badRunDur=$cProofBadRunDur,dupRunId=$cProofDupRunId,badSum=$cProofBadSum,unacc=$cProofUnfixedUnaccounted,allowErrOk=$cProofAllowErrValid,validPass=$cProofValid), skip=$cSkipDetail, ovDowngrade(skip=$cOvSkipPass,proofFail=$cOvProofFailPass,empty=$cOvEmptyPass,downFail=$cOvDowngradeFail,warnNorm=$cOvWarnNorm,invOkThrew=$ovInvalidOkThrew,invInjThrew=$ovInvalidInjectThrew,vrNoPass=$vrNoPassOverride23)"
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
    $hasGrantFn = $null -ne (Get-Command -Name 'Test-QaDbCreateDropGrants' -ErrorAction SilentlyContinue)
    $valOk = $false
    $grantOk = $false
    $valDetail = 'Test-QaDbRequirementsValues not found'
    if ($hasValFn) {
        $valCmd = Get-Command -Name 'Test-QaDbRequirementsValues' -ErrorAction Stop
        $hasSqlModeParam = $valCmd.Parameters.ContainsKey('SqlMode')
        $hasGrantLinesParam = $valCmd.Parameters.ContainsKey('GrantLines')

        $strictMode24 = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'
        $vGoodMaria = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vGoodMaria2Part = Test-QaDbRequirementsValues -VersionRaw '10.6-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vGoodMysql = Test-QaDbRequirementsValues -VersionRaw '8.0.36' -SessionTimeZone 'UTC' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 16777216 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vGoodMysql2Part = Test-QaDbRequirementsValues -VersionRaw '8.0' -SessionTimeZone 'UTC' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 16777216 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vOldVer = Test-QaDbRequirementsValues -VersionRaw '10.5.9-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vNonUtc = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+08:00' -OffsetSeconds 28800 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $hasSysTzParam = $valCmd.Parameters.ContainsKey('SystemTimeZone')
        $vDstTzOk = $false
        if ($hasSysTzParam) {
            $vLondonZero = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone 'Europe/London' -SystemTimeZone 'GMT' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $vSysGmtZero = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone 'SYSTEM' -SystemTimeZone 'GMT Standard Time' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $vSysEmptyZero = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone 'SYSTEM' -SystemTimeZone '' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $vUtcBadOff = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone 'UTC' -SystemTimeZone 'UTC' -OffsetSeconds 3600 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $vSysUtcZero = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone 'SYSTEM' -SystemTimeZone 'UTC' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $vPlusZeroCst = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -SystemTimeZone 'China Standard Time' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $vEtcUtcZero = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone 'Etc/UTC' -SystemTimeZone 'CST' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
            $hasUtcHelper = $null -ne (Get-Command -Name 'Test-QaDbUtcTimeZone' -ErrorAction SilentlyContinue)
            $utcHelperOk = $hasUtcHelper `
                -and (Test-QaDbUtcTimeZone -SessionTimeZone 'Z' -SystemTimeZone 'CST' -OffsetSeconds 0) `
                -and (Test-QaDbUtcTimeZone -SessionTimeZone 'SYSTEM' -SystemTimeZone '+00:00' -OffsetSeconds 0) `
                -and (Test-QaDbUtcTimeZone -SessionTimeZone 'SYSTEM' -SystemTimeZone 'Etc/UTC' -OffsetSeconds 0) `
                -and (Test-QaDbUtcTimeZone -SessionTimeZone 'SYSTEM' -SystemTimeZone 'Z' -OffsetSeconds 0) `
                -and (-not (Test-QaDbUtcTimeZone -SessionTimeZone 'SYSTEM' -SystemTimeZone 'GMT' -OffsetSeconds 0)) `
                -and (-not (Test-QaDbUtcTimeZone -SessionTimeZone 'Europe/London' -SystemTimeZone 'GMT' -OffsetSeconds 0)) `
                -and (-not (Test-QaDbUtcTimeZone -SessionTimeZone 'UTC' -SystemTimeZone 'UTC' -OffsetSeconds 1))
            $vDstTzOk = (-not $vLondonZero.Ok) -and (-not $vSysGmtZero.Ok) -and (-not $vSysEmptyZero.Ok) -and (-not $vUtcBadOff.Ok) -and $vSysUtcZero.Ok -and $vPlusZeroCst.Ok -and $vEtcUtcZero.Ok -and $utcHelperOk
        }
        $vLatin1 = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'latin1' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vSmallPkt = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 4194304 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24
        $vNoInno = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'NO' -SqlMode $strictMode24

        $sqlModeGrantOk = $false
        $customReqSchemasOk = $false
        $hasReqSchemasParamVal = $valCmd.Parameters.ContainsKey('RequiredSchemas')
        if ($hasSqlModeParam -and $hasGrantLinesParam) {
            $vGoodModeGrant = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24 -GrantLines @("GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION")
            $vAnsiQuotes = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'STRICT_TRANS_TABLES,ANSI_QUOTES'
            $vNoBackslash = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'NO_BACKSLASH_ESCAPES'
            $vSelectOnly = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24 -GrantLines @("GRANT SELECT ON *.* TO 'qa'@'localhost'")
            $sqlModeGrantOk = $vGoodModeGrant.Ok -and (-not $vAnsiQuotes.Ok) -and (-not $vNoBackslash.Ok) -and (-not $vSelectOnly.Ok)
            if ($hasReqSchemasParamVal) {
                $vCustomPass = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24 -GrantLines @('GRANT ALL PRIVILEGES ON `custom_ci`.* TO ''ci''@''localhost''') -RequiredSchemas @('custom_ci')
                $vCustomFail = Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode $strictMode24 -GrantLines @('GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO ''qa''@''localhost''') -RequiredSchemas @('custom_ci')
                $vCustomFailMsg = (@($vCustomFail.Failures) -join '; ')
                $customReqSchemasOk = $vCustomPass.Ok -and (-not $vCustomFail.Ok) -and ($vCustomFailMsg -match 'custom_ci')
            }
        }

        $valOk = $vGoodMaria.Ok -and $vGoodMaria2Part.Ok -and $vGoodMysql.Ok -and $vGoodMysql2Part.Ok -and (-not $vOldVer.Ok) -and (-not $vNonUtc.Ok) -and $vDstTzOk -and (-not $vLatin1.Ok) -and (-not $vSmallPkt.Ok) -and (-not $vNoInno.Ok) -and $sqlModeGrantOk -and $customReqSchemasOk
        $valDetail = "maria=$($vGoodMaria.Ok), maria2Part=$($vGoodMaria2Part.Ok), mysql=$($vGoodMysql.Ok), mysql2Part=$($vGoodMysql2Part.Ok), oldVerFail=$(-not $vOldVer.Ok), nonUtcFail=$(-not $vNonUtc.Ok), dstTzStrict=$vDstTzOk(hasSysTzParam=$hasSysTzParam), latin1Fail=$(-not $vLatin1.Ok), smallPktFail=$(-not $vSmallPkt.Ok), noInnoFail=$(-not $vNoInno.Ok), sqlModeGrant=$sqlModeGrantOk, customReqSchemas=$customReqSchemasOk"
    }
    if ($hasGrantFn) {
        $grantCmd = Get-Command -Name 'Test-QaDbCreateDropGrants' -ErrorAction Stop
        $hasGrantReqSchemasParam = $grantCmd.Parameters.ContainsKey('RequiredSchemas')
        $gAll = Test-QaDbCreateDropGrants -GrantLines @("GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION")
        $gSelect = Test-QaDbCreateDropGrants -GrantLines @("GRANT SELECT ON *.* TO 'qa'@'localhost'")
        $gCreateUser = Test-QaDbCreateDropGrants -GrantLines @("GRANT CREATE USER ON *.* TO 'qa'@'localhost'")
        $gSplit = Test-QaDbCreateDropGrants -GrantLines @("GRANT CREATE ON *.* TO 'qa'@'localhost'", "GRANT DROP ON *.* TO 'qa'@'localhost'")
        $gMissingUpdate = Test-QaDbCreateDropGrants -GrantLines @("GRANT SELECT, INSERT, DELETE, CREATE, DROP, ALTER, INDEX ON *.* TO 'qa'@'localhost'")
        $gFullExplicit = Test-QaDbCreateDropGrants -GrantLines @("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX ON *.* TO 'qa'@'localhost'")
        $gWild = Test-QaDbCreateDropGrants -GrantLines @('GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO ''qa''@''localhost''')
        $gOther = Test-QaDbCreateDropGrants -GrantLines @('GRANT ALL PRIVILEGES ON `other_db`.* TO ''qa''@''localhost''')
        $gEmpty = Test-QaDbCreateDropGrants -GrantLines @()
        $gCustomOk = $false
        if ($hasGrantReqSchemasParam) {
            $gCustomPass = Test-QaDbCreateDropGrants -GrantLines @('GRANT ALL PRIVILEGES ON `custom_ci`.* TO ''ci''@''localhost''') -RequiredSchemas @('custom_ci')
            $gCustomQaWildFail = Test-QaDbCreateDropGrants -GrantLines @('GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO ''qa''@''localhost''') -RequiredSchemas @('custom_ci')
            $gFallbackDefault = Test-QaDbCreateDropGrants -GrantLines @('GRANT ALL PRIVILEGES ON `espocrm_qa_%`.* TO ''qa''@''localhost''') -RequiredSchemas @()
            $gCustomOk = $gCustomPass -and (-not $gCustomQaWildFail) -and $gFallbackDefault
        }
        $grantOk = $gAll -and (-not $gSelect) -and (-not $gCreateUser) -and (-not $gSplit) -and (-not $gMissingUpdate) -and $gFullExplicit -and $gWild -and (-not $gOther) -and (-not $gEmpty) -and $gCustomOk
    }

    $assertHasReqSchemasParam = $hasReqFn -and (Get-Command -Name 'Assert-QaDbRequirements' -ErrorAction Stop).Parameters.ContainsKey('RequiredSchemas')
    $missingReqCallers = [System.Collections.Generic.List[string]]::new()
    $missingTargetSchemaCallers = [System.Collections.Generic.List[string]]::new()
    foreach ($scriptName in @('run-regression.ps1', 'http-smoke.ps1', 'run-live-repros.ps1', 'verify-repro.ps1', 'verify-change.ps1')) {
        $astObj = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $scriptName)
        $calls = @($astObj.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Assert-QaDbRequirements'
        }, $true))
        if ($calls.Count -lt 1) {
            $missingReqCallers.Add($scriptName)
        }
        elseif (@($calls | Where-Object { $_.Extent.Text -notmatch '-RequiredSchemas\b' }).Count -gt 0) {
            $missingTargetSchemaCallers.Add($scriptName)
        }
    }
    $rrAst24 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-regression.ps1')
    $commonAst24 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'common.ps1')
    $rrCallsPreflightReqDb24 = (@($rrAst24.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and
        $n.GetCommandName() -eq 'Assert-QaEnvironmentPreflight' -and
        ($n.Extent.Text -match '-RequiredDbNames\b')
    }, $true)).Count -ge 1)
    $commonPreflightFnAst24 = @($commonAst24.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Assert-QaEnvironmentPreflight'
    }, $true) | Select-Object -First 1)
    $commonForwardsReqDb24 = ($commonPreflightFnAst24.Count -eq 1) -and ($commonPreflightFnAst24[0].Extent.Text -match "'RequiredDbNames'")
    $rrForwardsReqDbNames = $rrCallsPreflightReqDb24 -and $commonForwardsReqDb24
    $utcFnAst24 = @($commonAst24.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Assert-QaDbUtcTimeZone'
    }, $true) | Select-Object -First 1)
    $reqFnAst24 = @($commonAst24.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Assert-QaDbRequirements'
    }, $true) | Select-Object -First 1)
    $queriesSysTz24 = ($utcFnAst24.Count -eq 1) -and ($utcFnAst24[0].Extent.Text -match '@@system_time_zone') `
        -and ($utcFnAst24[0].Extent.Text -notmatch '-or\s*\(\s*\$parsedOffset\s*-and\s*\$offsetSec\s*-eq\s*0\s*\)') `
        -and ($reqFnAst24.Count -eq 1) -and ($reqFnAst24[0].Extent.Text -match '@@system_time_zone') `
        -and ($reqFnAst24[0].Extent.Text -notmatch '\[void\]\[int\]::TryParse')

    $ok = $hasReqFn -and $assertHasReqSchemasParam -and $hasValFn -and $hasGrantFn -and $valOk -and $grantOk -and $queriesSysTz24 -and ($missingReqCallers.Count -eq 0) -and ($missingTargetSchemaCallers.Count -eq 0) -and $rrForwardsReqDbNames
    Add-HarnessTestResult `
        -Id 'T24-W9-5' `
        -Name 'Assert-QaDbRequirements (incl. strict non-DST UTC, sql_mode & target-schema CREATE/DROP grants) enforced across all 5 MariaDB scripts' `
        -Passed $ok `
        -Detail "$valDetail, grantHelper=$grantOk, queriesSysTz=$queriesSysTz24, assertHasParam=$assertHasReqSchemasParam, rrReqDbNames=$rrForwardsReqDbNames; missingCallers=[$($missingReqCallers -join ', ')]; missingRequiredSchemas=[$($missingTargetSchemaCallers -join ', ')]"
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

        # install-app.php negative contract: non-existent dir, invalid --db-port, invalid --timezone,
        # explicit empty --admin-password=, already-installed target, unmet PHP req, and invalid UTF-8 exception.
        $installScript = Join-Path $PSScriptRoot 'install-app.php'
        $invokeInstallNeg = {
            param([string[]]$ExtraArgs)
            $prevNative = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $raw = @(& $toolchain.PhpBin $installScript @ExtraArgs 2>&1)
                $code = $LASTEXITCODE
            }
            finally {
                $PSNativeCommandUseErrorActionPreference = $prevNative
            }
            $stdout = (@($raw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
            $parsed = $null
            if (-not [string]::IsNullOrWhiteSpace($stdout)) {
                try { $parsed = $stdout | ConvertFrom-Json } catch { $parsed = $null }
            }
            return [PSCustomObject]@{
                ExitCode = $code
                Json     = $parsed
                Error    = if ($null -ne $parsed -and $null -ne $parsed.PSObject.Properties['error']) { [string]$parsed.error } else { '' }
                Installed = if ($null -ne $parsed -and $null -ne $parsed.PSObject.Properties['installed']) { [bool]$parsed.installed } else { $true }
            }
        }

        $stubTarget = Join-Path $t25Dir 'stub-target'
        New-Item -ItemType Directory -Path (Join-Path $stubTarget 'install\core') -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $stubTarget 'bootstrap.php'), "<?php namespace Espo\Core\Application; class ApplicationParams { public function __construct(public bool `$noErrorHandler = false) {} }", [System.Text.UTF8Encoding]::new($false))
        $writeStubInstaller = {
            param([string]$Body)
            [System.IO.File]::WriteAllText((Join-Path $stubTarget 'install\core\Installer.php'), $Body, [System.Text.UTF8Encoding]::new($false))
        }

        $rMiss = & $invokeInstallNeg @("--target-dir=$(Join-Path $t25Dir 'nonexistent-target')")
        $installMissOk = ($rMiss.ExitCode -ne 0) -and ($null -ne $rMiss.Json) -and (-not $rMiss.Installed) -and (-not [string]::IsNullOrWhiteSpace($rMiss.Error))

        $rBadPort = & $invokeInstallNeg @("--target-dir=$stubTarget", '--db-port=abc')
        $installBadPortOk = ($rBadPort.ExitCode -ne 0) -and ($null -ne $rBadPort.Json) -and (-not $rBadPort.Installed) -and ($rBadPort.Error -match 'db-port')

        $rEmptyPort = & $invokeInstallNeg @("--target-dir=$stubTarget", '--db-port=')
        $installEmptyPortOk = ($rEmptyPort.ExitCode -ne 0) -and ($null -ne $rEmptyPort.Json) -and (-not $rEmptyPort.Installed) -and ($rEmptyPort.Error -match 'db-port') -and ($rEmptyPort.Error -match 'empty') -and ($rEmptyPort.Error -notmatch '3307')

        $rBadTz = & $invokeInstallNeg @("--target-dir=$stubTarget", '--timezone=Mars/Invalid')
        $installBadTzOk = ($rBadTz.ExitCode -ne 0) -and ($null -ne $rBadTz.Json) -and (-not $rBadTz.Installed) -and ($rBadTz.Error -match 'timezone')

        $rEmptyPass = & $invokeInstallNeg @("--target-dir=$stubTarget", '--admin-password=')
        $installEmptyPassOk = ($rEmptyPass.ExitCode -ne 0) -and ($null -ne $rEmptyPass.Json) -and (-not $rEmptyPass.Installed) -and ($rEmptyPass.Error -match 'admin-password')

        & $writeStubInstaller @'
<?php
class Installer {
    public function __construct(mixed $params = null) {}
    public function isInstalled(): bool { return true; }
}
'@
        $rInstalled = & $invokeInstallNeg @("--target-dir=$stubTarget")
        $installAlreadyOk = ($rInstalled.ExitCode -ne 0) -and ($null -ne $rInstalled.Json) -and (-not $rInstalled.Installed) -and ($rInstalled.Error -match 'already installed')

        & $writeStubInstaller @'
<?php
class Installer {
    public function __construct(mixed $params = null) {}
    public function isInstalled(): bool { return false; }
    public function getSystemRequirementList(string $type, bool $requiredOnly = false, ?array $additionalData = null): array {
        return ['ext-fake-missing' => ['type' => 'lib', 'acceptable' => false, 'actual' => 'Off']];
    }
}
'@
        $rPhpReq = & $invokeInstallNeg @("--target-dir=$stubTarget")
        $installPhpReqOk = ($rPhpReq.ExitCode -ne 0) -and ($null -ne $rPhpReq.Json) -and (-not $rPhpReq.Installed) -and ($rPhpReq.Error -match 'ext-fake-missing')

        & $writeStubInstaller @'
<?php
class Installer {
    public function __construct(mixed $params = null) {
        throw new RuntimeException("Localized\xC3\x28Failure");
    }
}
'@
        $rBadUtf8 = & $invokeInstallNeg @("--target-dir=$stubTarget")
        $installBadUtf8Ok = ($rBadUtf8.ExitCode -ne 0) -and ($null -ne $rBadUtf8.Json) -and (-not $rBadUtf8.Installed) -and ($rBadUtf8.Error -match 'Localized')

        $installNegOk = $installMissOk -and $installBadPortOk -and $installEmptyPortOk -and $installBadTzOk -and $installEmptyPassOk -and $installAlreadyOk -and $installPhpReqOk -and $installBadUtf8Ok

        $ok = $routerOk -and $installNegOk
        Add-HarnessTestResult `
            -Id 'T25-W9-6' `
            -Name 'router.php (/client 404, /oauth & /.well-known, 403 config) & install-app.php negative/hardening contract' `
            -Passed $ok `
            -Detail "trav=$($rTraversal.status), clientMiss=$($rClientMiss.status), clientOk=$($rClientOk.status), webCfg=$($rWebCfg.status), ht=$($rHtaccess.status), oauth=$($rOauth.body), wk=$($rWellKnown.body), installNeg(miss=$installMissOk,port=$installBadPortOk,emptyPort=$installEmptyPortOk,tz=$installBadTzOk,emptyPass=$installEmptyPassOk,already=$installAlreadyOk,phpReq=$installPhpReqOk,utf8=$installBadUtf8Ok)"
    }
    finally {
        Remove-Item -LiteralPath $t25Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T25-W9-6' -Name 'router.php (/client 404, /oauth & /.well-known, 403 config) & install-app.php negative contract' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T26 (W9-8 / W14-5 / W15-3,5): Runtime execution of verify-change.ps1 Invoke-VcLiveBugReproOnPackage,
# shared common.ps1 Invoke-QaInstallerWithEnvCleanup (used by BOTH run-regression.ps1 & http-smoke.ps1),
# and Windows Tester.php zero-shell_exec-hack contract
# ---------------------------------------------------------------------------
try {
    $t26Dir = Join-Path $tmpRoot ("qa-harness-t26-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t26Dir -Force | Out-Null
    try {
        $vcPathT26 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $rrPathT26 = Join-Path $PSScriptRoot 'run-regression.ps1'
        $hsPathT26 = Join-Path $PSScriptRoot 'http-smoke.ps1'
        $cmPathT26 = Join-Path $PSScriptRoot 'common.ps1'
        $cePathT26 = Join-Path $PSScriptRoot 'check-env.ps1'
        $pwshExeT26 = (Get-Process -Id $PID).Path
        $vcSrcT26 = Get-Content -LiteralPath $vcPathT26 -Raw -Encoding UTF8
        $vcLiveFn = Get-AstFunctionDefinition -ScriptPath $vcPathT26 -FunctionName 'Invoke-VcLiveBugReproOnPackage'
        $vcStateFn = Get-AstFunctionDefinition -ScriptPath $vcPathT26 -FunctionName 'Get-VcLiveReproRunnerState'
        $cmGateFn = Get-AstFunctionDefinition -ScriptPath $cmPathT26 -FunctionName 'Test-QaLiveReproGate'
        $cmInstallFn = Get-AstFunctionDefinition -ScriptPath $cmPathT26 -FunctionName 'Invoke-QaInstallerWithEnvCleanup'
        $rrDupInstallFn = Get-AstFunctionDefinition -ScriptPath $rrPathT26 -FunctionName 'Invoke-QaInstallerWithEnvCleanup'

        # 1. Runtime execution of Invoke-VcLiveBugReproOnPackage + Get-VcLiveReproRunnerState
        $vcStateBehOk = $false
        $vcRuntimeExitOk = $false
        $vcEnvRestoredOk = $false
        if ($null -ne $vcLiveFn -and $null -ne $vcStateFn -and $null -ne $cmGateFn) {
            $stubLivePhp = Join-Path $t26Dir 'stub-live.php'
            @'
<?php
$exitCode = (int) (getenv('QA_T26_STUB_EXIT') ?: '0');
$dbPwd = getenv('ESPO_QA_DB_PASSWORD');
$admPwd = getenv('ESPO_QA_ADMIN_PASSWORD');
echo json_encode([
    'ok' => ($exitCode === 0),
    'seenDbPwd' => ($dbPwd === false ? null : $dbPwd),
    'seenAdmPwd' => ($admPwd === false ? null : $admPwd),
    'summary' => ['total' => 1, 'reproduced' => 0, 'fixed' => 1, 'errors' => 0],
    'results' => [
        ['bugId' => 'BUG-1', 'status' => 'FIXED'],
    ],
]);
exit($exitCode);
'@ | Set-Content -LiteralPath $stubLivePhp -Encoding UTF8

            $pkgStubDir = Join-Path $t26Dir 'pkg'
            New-Item -ItemType Directory -Path $pkgStubDir -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $pkgStubDir 'marker.txt') -Value 'ok' -Encoding UTF8

            $psVcRunner = Join-Path $t26Dir 'run-vc-live.ps1'
            $vcHelperCode = @"
Set-StrictMode -Version Latest
`$ErrorActionPreference = 'Stop'
`$repoRoot = '$($t26Dir -replace "'", "''")'
`$ReproDbName = 'espocrm_qa_repro_t26'
`$DbHost = '127.0.0.1'
`$DbPort = 3307
`$DbUser = 'root'
`$DbPassword = 'vc-secret-db-pwd'
function Reset-QaDatabase { param(`$Toolchain, `$DatabaseName, `$DbHost, `$DbPort, `$DbUser, `$DbPassword) }
function Remove-QaDirectorySafe { param([string]`$Path) if (Test-Path -LiteralPath `$Path) { Remove-Item -LiteralPath `$Path -Recurse -Force -ErrorAction SilentlyContinue } }
function Invoke-QaRobocopy { param([string]`$SourceDir, [string]`$DestinationDir, [switch]`$Mirror) New-Item -ItemType Directory -Path `$DestinationDir -Force | Out-Null }
$($cmGateFn.Extent.Text)
$($vcStateFn.Extent.Text)
$($vcLiveFn.Extent.Text)

`$tcObj = [PSCustomObject]@{ PhpBin = '$($toolchain.PhpBin -replace "'", "''")' }
`$env:ESPO_QA_DB_PASSWORD = 'prior-vc-db'
Remove-Item Env:ESPO_QA_ADMIN_PASSWORD -ErrorAction SilentlyContinue

`$env:QA_T26_STUB_EXIT = '1'
`$repFail = Invoke-VcLiveBugReproOnPackage -RefLabel 't26-fail' -PackageDirPath '$($pkgStubDir -replace "'", "''")' -BugIds @('BUG-1') -ToolchainObj `$tcObj -VerifyLiveScript '$($stubLivePhp -replace "'", "''")' -RunTag 'fail1'
`$dbAfterFail = [Environment]::GetEnvironmentVariable('ESPO_QA_DB_PASSWORD', 'Process')
`$admAfterFail = [Environment]::GetEnvironmentVariable('ESPO_QA_ADMIN_PASSWORD', 'Process')
`$stFail = Get-VcLiveReproRunnerState -Report `$repFail -RefDescription 'TargetRef(t26)' -ExpectedBugIds @('BUG-1')

`$env:QA_T26_STUB_EXIT = '0'
`$repPass = Invoke-VcLiveBugReproOnPackage -RefLabel 't26-pass' -PackageDirPath '$($pkgStubDir -replace "'", "''")' -BugIds @('BUG-1') -ToolchainObj `$tcObj -VerifyLiveScript '$($stubLivePhp -replace "'", "''")' -RunTag 'pass0'
`$stPass = Get-VcLiveReproRunnerState -Report `$repPass -RefDescription 'TargetRef(t26)' -ExpectedBugIds @('BUG-1')

`$stMixed = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = `$false; summary = [PSCustomObject]@{ total = 2; reproduced = 0; fixed = 1; errors = 1 }; results = @([PSCustomObject]@{ bugId = 'BUG-1'; status = 'FIXED' }, [PSCustomObject]@{ bugId = 'BUG-2'; status = 'ERROR' }) }) -RefDescription 'TargetRef(abc)' -ExpectedBugIds @('BUG-1', 'BUG-2')
`$stTopErr = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = `$false; error = 'fatal boot'; results = @() }) -RefDescription 'BaseRef(def)'
`$stNullRes = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 1; ok = `$false; results = `$null }) -RefDescription 'BaseRef(def)'
`$stStrFalseOk = Get-VcLiveReproRunnerState -Report ([PSCustomObject]@{ _exitCode = 0; ok = 'false'; summary = [PSCustomObject]@{ total = 1; reproduced = 1; fixed = 0; errors = 0 }; results = @([PSCustomObject]@{ bugId = 'BUG-1'; status = 'REPRODUCED' }) }) -RefDescription 'TargetRef(str)'

[PSCustomObject]@{
    failExit       = `$repFail._exitCode
    passExit       = `$repPass._exitCode
    failRunnerErr  = (-not [string]::IsNullOrWhiteSpace(`$stFail.RunnerError))
    failHasSignal  = [bool]`$stFail.HasFailureSignal
    passClean      = ([string]::IsNullOrWhiteSpace(`$stPass.RunnerError) -and (-not `$stPass.HasFailureSignal))
    seenDbPwd      = (`$repFail.seenDbPwd -eq 'vc-secret-db-pwd')
    seenAdmPwd     = (`$repFail.seenAdmPwd -eq 'QaRepro123!')
    envRestored    = (`$dbAfterFail -eq 'prior-vc-db' -and `$null -eq `$admAfterFail)
    stateExtraOk   = ([string]::IsNullOrWhiteSpace(`$stMixed.RunnerError) -and `$stMixed.HasFailureSignal -and (`$stMixed.BugErrorCount -eq 1) -and (-not [string]::IsNullOrWhiteSpace(`$stTopErr.RunnerError)) -and (`$stTopErr.RunnerError -match 'fatal boot') -and (-not [string]::IsNullOrWhiteSpace(`$stNullRes.RunnerError)) -and (`$stNullRes.ResultCount -eq 0) -and (-not [string]::IsNullOrWhiteSpace(`$stStrFalseOk.RunnerError)) -and `$stStrFalseOk.HasFailureSignal)
} | ConvertTo-Json -Compress
"@
            [System.IO.File]::WriteAllText($psVcRunner, $vcHelperCode, [System.Text.UTF8Encoding]::new($false))
            $rawVc26 = (@(& $pwshExeT26 -NoProfile -File $psVcRunner 2>&1) -join "`n").Trim()
            $vcRes = $null
            if ($LASTEXITCODE -eq 0 -and $rawVc26.IndexOf('{') -ge 0) {
                $vcRes = $rawVc26.Substring($rawVc26.IndexOf('{')) | ConvertFrom-Json
                $vcRuntimeExitOk = ([int]$vcRes.failExit -eq 1) -and ([int]$vcRes.passExit -eq 0) -and [bool]$vcRes.failRunnerErr -and [bool]$vcRes.failHasSignal -and [bool]$vcRes.passClean
                $vcEnvRestoredOk = [bool]$vcRes.seenDbPwd -and [bool]$vcRes.seenAdmPwd -and [bool]$vcRes.envRestored
                $vcStateBehOk = [bool]$vcRes.stateExtraOk
            }
        }
        $vcPropagatesExit = $vcRuntimeExitOk -and $vcEnvRestoredOk -and $vcStateBehOk `
            -and ($vcSrcT26 -match 'Get-VcLiveReproRunnerState') -and ($vcSrcT26 -match 'liveBaseError') -and ($vcSrcT26 -match 'liveTargetError')

        # 2. Runtime execution of shared common.ps1 Invoke-QaInstallerWithEnvCleanup (success + throwing failure)
        #    and AST verification that BOTH run-regression.ps1 & http-smoke.ps1 delegate to it (no direct env clobber)
        $installCleanupOk = $false
        $hsCallsHelper = $false
        $rrCallsHelper = $false
        $noDirectEnvWrite = $false
        if ($null -ne $cmInstallFn -and $null -eq $rrDupInstallFn) {
            $stubInstPhp = Join-Path $t26Dir 'stub-install.php'
            @'
<?php
$dbPwd = getenv('ESPO_QA_DB_PASSWORD');
$admPwd = getenv('ESPO_QA_ADMIN_PASSWORD');
echo json_encode(['seenDb' => $dbPwd, 'seenAdm' => $admPwd]);
exit(0);
'@ | Set-Content -LiteralPath $stubInstPhp -Encoding UTF8

            $psRrRunner = Join-Path $t26Dir 'run-rr-inst.ps1'
            $rrHelperCode = @"
Set-StrictMode -Version Latest
`$ErrorActionPreference = 'Stop'
$($cmInstallFn.Extent.Text)

# Case A: Normal run restores prior Process env values (db='orig-db', adm=unset)
`$env:ESPO_QA_DB_PASSWORD = 'orig-db'
Remove-Item Env:ESPO_QA_ADMIN_PASSWORD -ErrorAction SilentlyContinue
`$resOk = Invoke-QaInstallerWithEnvCleanup -PhpBin '$($toolchain.PhpBin -replace "'", "''")' -InstallScript '$($stubInstPhp -replace "'", "''")' -InstallerArgs @() -DbPassword 'secret-db-t26' -AdminPassword 'secret-adm-t26'
`$dbAfterOk = [Environment]::GetEnvironmentVariable('ESPO_QA_DB_PASSWORD', 'Process')
`$admAfterOk = [Environment]::GetEnvironmentVariable('ESPO_QA_ADMIN_PASSWORD', 'Process')
`$stdoutOk = (@(`$resOk.Output | ForEach-Object { `$_.ToString() }) -join "`n").Trim()
`$seenObj = `$stdoutOk | ConvertFrom-Json

# Case B: Missing PhpBin triggers exception -> finally MUST still restore/clear both Process env vars!
`$env:ESPO_QA_DB_PASSWORD = 'orig-db-2'
Remove-Item Env:ESPO_QA_ADMIN_PASSWORD -ErrorAction SilentlyContinue
`$threwOnBadBin = `$false
try {
    `$null = Invoke-QaInstallerWithEnvCleanup -PhpBin 'Z:\nonexistent-qa-php\php.exe' -InstallScript '$($stubInstPhp -replace "'", "''")' -InstallerArgs @() -DbPassword 'leaked-db' -AdminPassword 'leaked-adm'
}
catch {
    `$threwOnBadBin = `$true
}
`$dbAfterThrow = [Environment]::GetEnvironmentVariable('ESPO_QA_DB_PASSWORD', 'Process')
`$admAfterThrow = [Environment]::GetEnvironmentVariable('ESPO_QA_ADMIN_PASSWORD', 'Process')

[PSCustomObject]@{
    okExit       = (`$resOk.ExitCode -eq 0)
    seenBoth     = (`$seenObj.seenDb -eq 'secret-db-t26' -and `$seenObj.seenAdm -eq 'secret-adm-t26')
    restoredOk   = (`$dbAfterOk -eq 'orig-db' -and `$null -eq `$admAfterOk)
    threwBadBin  = `$threwOnBadBin
    restoredFail = (`$dbAfterThrow -eq 'orig-db-2' -and `$null -eq `$admAfterThrow)
} | ConvertTo-Json -Compress
"@
            [System.IO.File]::WriteAllText($psRrRunner, $rrHelperCode, [System.Text.UTF8Encoding]::new($false))
            $rawRr26 = (@(& $pwshExeT26 -NoProfile -File $psRrRunner 2>&1) -join "`n").Trim()
            $rrAst26 = Parse-PowerShellAst -ScriptPath $rrPathT26
            $hsAst26 = Parse-PowerShellAst -ScriptPath $hsPathT26
            $rrCallsHelper = @($rrAst26.FindAll({
                param($n)
                $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaInstallerWithEnvCleanup'
            }, $true)).Count -ge 1
            $hsCallsHelper = @($hsAst26.FindAll({
                param($n)
                $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaInstallerWithEnvCleanup'
            }, $true)).Count -ge 1
            $hsSrc26 = Get-Content -LiteralPath $hsPathT26 -Raw -Encoding UTF8
            $rrSrc26 = Get-Content -LiteralPath $rrPathT26 -Raw -Encoding UTF8
            $noDirectEnvWrite = ($hsSrc26 -notmatch '\$env:ESPO_QA_(DB|ADMIN)_PASSWORD\s*=') -and ($rrSrc26 -notmatch '\$env:ESPO_QA_(DB|ADMIN)_PASSWORD\s*=')
            if ($LASTEXITCODE -eq 0 -and $rawRr26.IndexOf('{') -ge 0) {
                $rrRes = $rawRr26.Substring($rawRr26.IndexOf('{')) | ConvertFrom-Json
                $installCleanupOk = $rrCallsHelper -and $hsCallsHelper -and $noDirectEnvWrite -and [bool]$rrRes.okExit -and [bool]$rrRes.seenBoth -and [bool]$rrRes.restoredOk -and [bool]$rrRes.threwBadBin -and [bool]$rrRes.restoredFail
            }
        }

        # 3. Wave-15 Finding 3: No obsolete Windows POSIX rm/cp warning or -d disable_functions=shell_exec injection
        $noShellHackArgs = @(Get-QaPhpDisableShellExecArgs -Toolchain ([PSCustomObject]@{ PosixTools = [PSCustomObject]@{ Available = $false; InPath = $false; Dir = '' } }))
        $ceSrc26 = Get-Content -LiteralPath $cePathT26 -Raw -Encoding UTF8
        $rrSrcNoHack = Get-Content -LiteralPath $rrPathT26 -Raw -Encoding UTF8
        $winPosixDriftFixed = ($noShellHackArgs.Count -eq 0) -and ($ceSrc26 -notmatch 'Windows POSIX rm/cp') -and ($rrSrcNoHack -notmatch 'disable_functions=shell_exec')

        $ok = $vcPropagatesExit -and $installCleanupOk -and $winPosixDriftFixed
        $envDbg = if ($null -ne $vcRes) { "db=$($vcRes.seenDbPwd)/adm=$($vcRes.seenAdmPwd)/rest=$($vcRes.envRestored)" } else { "rawErr" }
        Add-HarnessTestResult `
            -Id 'T26-W9-8' `
            -Name 'verify-change.ps1 live-repro exit propagation, shared common.ps1 installer env cleanup & zero Windows shell_exec hack' `
            -Passed $ok `
            -Detail "vcPropagatesExit=$vcPropagatesExit(runExit=$vcRuntimeExitOk,env=$vcEnvRestoredOk[$envDbg],state=$vcStateBehOk), installCleanupOk=$installCleanupOk(inCommon=$($null -ne $cmInstallFn),rr=$rrCallsHelper,hs=$hsCallsHelper,noDirect=$noDirectEnvWrite), winPosixDriftFixed=$winPosixDriftFixed(args=$($noShellHackArgs.Count))"
    }
    finally {
        Remove-Item -LiteralPath $t26Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T26-W9-8' -Name 'verify-change.ps1 live-repro exit propagation, shared common.ps1 installer env cleanup & zero Windows shell_exec hack' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T27 (W10-1): check-env.ps1 rejects Composer 1.x / MariaDB <10.6 / MySQL <8.0 / failing binaries & Start-QaMariaDb uses Assert-QaDbRequirements
# ---------------------------------------------------------------------------
try {
    $t27Dir = Join-Path $tmpRoot ("qa-harness-t27-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t27Dir -Force | Out-Null
    try {
        $pwshExeT27 = (Get-Process -Id $PID).Path
        $comp1Cmd = Join-Path $t27Dir 'composer-v1.cmd'
        "@echo off`r`necho Composer version 1.10.26 2022-04-13 16:39:56`r`nexit /b 0`r`n" | Set-Content -LiteralPath $comp1Cmd -Encoding ASCII
        $compBrokenCmd = Join-Path $t27Dir 'composer-broken.cmd'
        "@echo off`r`necho fatal broken composer 1>&2`r`nexit /b 1`r`n" | Set-Content -LiteralPath $compBrokenCmd -Encoding ASCII
        $compEmptyCmd = Join-Path $t27Dir 'composer-empty.cmd'
        "@echo off`r`nexit /b 0`r`n" | Set-Content -LiteralPath $compEmptyCmd -Encoding ASCII
        $compWarnV2Cmd = Join-Path $t27Dir 'composer-warn-v2.cmd'
        "@echo off`r`necho PHP Warning: benign startup warning 1>&2`r`necho Composer version 2.8.1 2026-01-01 00:00:00`r`nexit /b 0`r`n" | Set-Content -LiteralPath $compWarnV2Cmd -Encoding ASCII

        $checkEnvPs1Path = Join-Path $PSScriptRoot 'check-env.ps1'

        # 1. Real subprocess execution of check-env.ps1 -Json across Composer 1.x, exit-1, empty-output, and stderr-warning+2.x shims
        $runCheckEnvJson = {
            param([string]$ComposerArg)
            $prevNative27 = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $raw27 = @(& $pwshExeT27 -NoProfile -File $checkEnvPs1Path -Json -PhpBin $toolchain.PhpBin -ComposerBin $ComposerArg 2>&1)
                $code27 = $LASTEXITCODE
            }
            finally {
                $PSNativeCommandUseErrorActionPreference = $prevNative27
            }
            $txt27 = (@($raw27 | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
            $s27 = $txt27.IndexOf('{'); $e27 = $txt27.LastIndexOf('}')
            $obj27 = if ($s27 -ge 0 -and $e27 -gt $s27) { $txt27.Substring($s27, $e27 - $s27 + 1) | ConvertFrom-Json } else { $null }
            return [PSCustomObject]@{ ExitCode = $code27; Obj = $obj27 }
        }

        $rComp1 = & $runCheckEnvJson $comp1Cmd
        $rCompBroken = & $runCheckEnvJson $compBrokenCmd
        $rCompEmpty = & $runCheckEnvJson $compEmptyCmd
        $rCompWarnV2 = & $runCheckEnvJson $compWarnV2Cmd
        $c1Check = if ($null -ne $rComp1.Obj) { @($rComp1.Obj.checks | Where-Object { $_.name -eq 'Composer Binary' }) | Select-Object -First 1 } else { $null }
        $cBrokenCheck = if ($null -ne $rCompBroken.Obj) { @($rCompBroken.Obj.checks | Where-Object { $_.name -eq 'Composer Binary' }) | Select-Object -First 1 } else { $null }
        $cEmptyCheck = if ($null -ne $rCompEmpty.Obj) { @($rCompEmpty.Obj.checks | Where-Object { $_.name -eq 'Composer Binary' }) | Select-Object -First 1 } else { $null }
        $cWarnV2Check = if ($null -ne $rCompWarnV2.Obj) { @($rCompWarnV2.Obj.checks | Where-Object { $_.name -eq 'Composer Binary' }) | Select-Object -First 1 } else { $null }
        $composer1Fails = ($rComp1.ExitCode -ne 0) -and ($null -ne $c1Check) -and ($c1Check.status -eq 'FAIL')
        $composerBrokenFails = ($rCompBroken.ExitCode -ne 0) -and ($null -ne $cBrokenCheck) -and ($cBrokenCheck.status -eq 'FAIL')
        $composerEmptyFails = ($rCompEmpty.ExitCode -ne 0) -and ($null -ne $cEmptyCheck) -and ($cEmptyCheck.status -eq 'FAIL') -and ($cEmptyCheck.value -notmatch 'null-valued')
        $composerWarnV2Passes = ($null -ne $cWarnV2Check) -and ($cWarnV2Check.status -eq 'PASS') -and ($cWarnV2Check.value -match 'Composer version 2\.8\.1')

        # 2. Test pure version/exit evaluator helpers in check-env.ps1 for MariaDB/MySQL server & client binaries
        $dbVerFnAst = Get-AstFunctionDefinition -ScriptPath $checkEnvPs1Path -FunctionName 'Test-QaDbBinaryVersionOutput'
        $dbCliFnAst = Get-AstFunctionDefinition -ScriptPath $checkEnvPs1Path -FunctionName 'Test-QaDbClientVersionOutput'
        $dbBinEvalOk = $false
        $dbCliEvalOk = $false
        $dbBinDetail = 'Test-QaDbBinaryVersionOutput not found'
        if ($null -ne $dbVerFnAst) {
            Invoke-Expression $dbVerFnAst.Extent.Text
            $dGoodMaria = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mariadbd.exe  Ver 11.4.14-MariaDB for Win64 on AMD64'
            $dGoodMaria2Part = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mariadbd Ver 10.6-MariaDB'
            $dGoodMysql = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mysqld  Ver 8.0.36 for Win64 on x86_64 (MySQL Community Server - GPL)'
            $dOldMaria = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mariadbd.exe  Ver 10.5.25-MariaDB for Win64 on AMD64'
            $dOldMysql = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mysqld  Ver 5.7.44 for Win64 on x86_64'
            $dBrokenExit = Test-QaDbBinaryVersionOutput -ExitCode 1 -OutputLine 'mariadbd.exe  Ver 11.4.14-MariaDB'
            $dEmptyOut = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine ''
            $dbBinEvalOk = $dGoodMaria.Ok -and $dGoodMaria2Part.Ok -and $dGoodMysql.Ok `
                -and (-not $dOldMaria.Ok) -and (-not $dOldMysql.Ok) -and (-not $dBrokenExit.Ok) -and (-not $dEmptyOut.Ok)
            $dbBinDetail = "goodMaria=$($dGoodMaria.Ok), goodMaria2P=$($dGoodMaria2Part.Ok), goodMysql=$($dGoodMysql.Ok), oldMariaFail=$(-not $dOldMaria.Ok), oldMysqlFail=$(-not $dOldMysql.Ok), brokenFail=$(-not $dBrokenExit.Ok), emptyFail=$(-not $dEmptyOut.Ok)"
        }
        if ($null -ne $dbCliFnAst) {
            Invoke-Expression $dbCliFnAst.Extent.Text
            $cliGood = Test-QaDbClientVersionOutput -ExitCode 0 -OutputLine 'mariadb.exe from 11.4.14-MariaDB'
            $cliFailExit = Test-QaDbClientVersionOutput -ExitCode 1 -OutputLine 'mariadb.exe error'
            $cliFailEmpty = Test-QaDbClientVersionOutput -ExitCode 0 -OutputLine ''
            $dbCliEvalOk = $cliGood.Ok -and (-not $cliFailExit.Ok) -and (-not $cliFailEmpty.Ok)
        }

        # 3. Verify check-env.ps1 invokes MariaDbClient with --version AND wires Test-QaDbClientVersionOutput into PASS/FAIL
        $checkEnvAst27 = Parse-PowerShellAst -ScriptPath $checkEnvPs1Path
        $clientVerProbed = (@($checkEnvAst27.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.Extent.Text -match '\$toolchain\.MariaDbClient' -and $n.Extent.Text -match '--version'
        }, $true)).Count -ge 1) -and (@($checkEnvAst27.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Test-QaDbClientVersionOutput'
        }, $true)).Count -ge 1)

        # 4. Verify Start-QaMariaDb in common.ps1 calls Assert-QaDbRequirements (full 7-gate DB check)
        $startDbAst27 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'common.ps1') -FunctionName 'Start-QaMariaDb'
        $startDbUsesReq = ($null -ne $startDbAst27) -and (@($startDbAst27.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Assert-QaDbRequirements'
        }, $true)).Count -ge 1)

        # 5. Client-only MariaDB bin dir (mariadb.exe present, mariadbd.exe absent):
        #    managed mode (no -CheckLiveDb) MUST report FAIL for MariaDB/MySQL Server Binary;
        #    -CheckLiveDb mode MUST report WARN (non-blocking) for MariaDB/MySQL Server Binary while keeping Client Binary PASS and live DB checks FAIL.
        $clientOnlyBinDir = Join-Path $t27Dir 'mariadb-client-only'
        $emptyDbBinDir = Join-Path $t27Dir 'mariadb-empty'
        New-Item -ItemType Directory -Path $clientOnlyBinDir, $emptyDbBinDir -Force | Out-Null
        if (-not $toolchain.MariaDbClient -or -not (Test-Path -LiteralPath $toolchain.MariaDbClient -PathType Leaf)) {
            throw 'Real MariaDB client executable required for client-only check-env.ps1 test.'
        }
        $clientLeaf = Split-Path -Leaf $toolchain.MariaDbClient
        Copy-Item -LiteralPath $toolchain.MariaDbClient -Destination (Join-Path $clientOnlyBinDir $clientLeaf) -Force
        $realMariaBinParent = Split-Path -Parent $toolchain.MariaDbClient
        foreach ($dllFile in @(Get-ChildItem -LiteralPath $realMariaBinParent -Filter '*.dll' -File -ErrorAction SilentlyContinue)) {
            if ($dllFile.Name -ieq 'server.dll') { continue }
            Copy-Item -LiteralPath $dllFile.FullName -Destination (Join-Path $clientOnlyBinDir $dllFile.Name) -Force
        }

        $runCheckEnvCustom = {
            param([string[]]$ExtraArgs)
            $prevNativeC = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $rawC = @(& $pwshExeT27 -NoProfile -File $checkEnvPs1Path -Json -PhpBin $toolchain.PhpBin @ExtraArgs 2>&1)
                $codeC = $LASTEXITCODE
            }
            finally {
                $PSNativeCommandUseErrorActionPreference = $prevNativeC
            }
            $txtC = (@($rawC | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
            $sC = $txtC.IndexOf('{'); $eC = $txtC.LastIndexOf('}')
            $objC = if ($sC -ge 0 -and $eC -gt $sC) { $txtC.Substring($sC, $eC - $sC + 1) | ConvertFrom-Json } else { $null }
            return [PSCustomObject]@{ ExitCode = $codeC; Obj = $objC }
        }

        $rClientOnlyManaged = & $runCheckEnvCustom @('-MariaDbBinDir', $clientOnlyBinDir)
        $rClientOnlyLive = & $runCheckEnvCustom @('-MariaDbBinDir', $clientOnlyBinDir, '-CheckLiveDb', '-DbPort', '65431')
        $rEmptyLive = & $runCheckEnvCustom @('-MariaDbBinDir', $emptyDbBinDir, '-CheckLiveDb', '-DbPort', '65431')

        $getCheck27 = {
            param($obj, [string]$chkName)
            if ($null -eq $obj) { return $null }
            return (@($obj.checks | Where-Object { $_.name -eq $chkName }) | Select-Object -First 1)
        }
        $coManagedSrv = & $getCheck27 $rClientOnlyManaged.Obj 'MariaDB/MySQL Server Binary'
        $coManagedCli = & $getCheck27 $rClientOnlyManaged.Obj 'MariaDB/MySQL Client Binary'
        $coLiveSrv = & $getCheck27 $rClientOnlyLive.Obj 'MariaDB/MySQL Server Binary'
        $coLiveCli = & $getCheck27 $rClientOnlyLive.Obj 'MariaDB/MySQL Client Binary'
        $coLiveInit = & $getCheck27 $rClientOnlyLive.Obj 'MariaDB Init Tool'
        $coLiveConn = & $getCheck27 $rClientOnlyLive.Obj 'Live Database Connection'
        $emptyLiveCli = & $getCheck27 $rEmptyLive.Obj 'MariaDB/MySQL Client Binary'

        $clientOnlyManagedFails = ($rClientOnlyManaged.ExitCode -ne 0) -and ($null -ne $coManagedSrv) -and ($coManagedSrv.status -eq 'FAIL') `
            -and ($null -ne $coManagedCli) -and ($coManagedCli.status -eq 'PASS')
        $clientOnlyLiveWarns = ($null -ne $coLiveSrv) -and ($coLiveSrv.status -eq 'WARN') `
            -and ($null -ne $coLiveCli) -and ($coLiveCli.status -eq 'PASS') `
            -and ($null -eq $coLiveInit -or $coLiveInit.status -ne 'FAIL') `
            -and ($null -ne $coLiveConn) -and ($coLiveConn.status -eq 'FAIL')
        $emptyLiveCliStillFails = ($null -ne $emptyLiveCli) -and ($emptyLiveCli.status -eq 'FAIL')

        # 6. W19-4: MariaDB daemon present WITHOUT mariadb-install-db.exe MUST FAIL in managed mode (mariadbd rejects --initialize-insecure with exit 2!)
        $mariaNoInitBinDir = Join-Path $t27Dir 'mariadb-no-init'
        New-Item -ItemType Directory -Path $mariaNoInitBinDir -Force | Out-Null
        if ($toolchain.MariaDbDaemon -and (Test-Path -LiteralPath $toolchain.MariaDbDaemon -PathType Leaf)) {
            Copy-Item -LiteralPath $toolchain.MariaDbDaemon -Destination (Join-Path $mariaNoInitBinDir (Split-Path -Leaf $toolchain.MariaDbDaemon)) -Force
            Copy-Item -LiteralPath $toolchain.MariaDbClient -Destination (Join-Path $mariaNoInitBinDir $clientLeaf) -Force
            foreach ($dllFile2 in @(Get-ChildItem -LiteralPath $realMariaBinParent -Filter '*.dll' -File -ErrorAction SilentlyContinue)) {
                Copy-Item -LiteralPath $dllFile2.FullName -Destination (Join-Path $mariaNoInitBinDir $dllFile2.Name) -Force
            }
        }
        $rMariaNoInitManaged = & $runCheckEnvCustom @('-MariaDbBinDir', $mariaNoInitBinDir)
        $rMariaNoInitLive = & $runCheckEnvCustom @('-MariaDbBinDir', $mariaNoInitBinDir, '-CheckLiveDb', '-DbPort', '65431')
        $mniInitManaged = & $getCheck27 $rMariaNoInitManaged.Obj 'MariaDB Init Tool'
        $mniInitLive = & $getCheck27 $rMariaNoInitLive.Obj 'MariaDB Init Tool'
        $mariaNoInitManagedFails = ($rMariaNoInitManaged.ExitCode -ne 0) -and ($null -ne $mniInitManaged) -and ($mniInitManaged.status -eq 'FAIL')
        $mariaNoInitLiveNotFail = ($null -ne $mniInitLive) -and ($mniInitLive.status -eq 'WARN')

        # 6b. W23-6 + W24-4: MariaDB mysqld.exe (10.6-10.11 naming) MUST be detected via shared Test-QaDaemonRequiresMariaDbInstallDb
        # AND verified end-to-end by executing real check-env.ps1 -Json against a real MariaDB daemon copied as mysqld.exe without mariadb-install-db.exe
        $mariaMysqldShim = Join-Path $t27Dir 'mysqld-mariadb.cmd'
        "@echo off`r`necho mysqld  Ver 10.11.8-MariaDB for Win64 on AMD64`r`nexit /b 0`r`n" | Set-Content -LiteralPath $mariaMysqldShim -Encoding ASCII
        $mysqlMysqldShim = Join-Path $t27Dir 'mysqld-mysql.cmd'
        "@echo off`r`necho mysqld  Ver 8.0.36 for Win64 on x86_64 (MySQL Community Server - GPL)`r`nexit /b 0`r`n" | Set-Content -LiteralPath $mysqlMysqldShim -Encoding ASCII
        $mariaMysqldRequiresInit = [bool](Test-QaDaemonRequiresMariaDbInstallDb -DaemonPath $mariaMysqldShim)
        $mysqlMysqldNoMariaInit = -not [bool](Test-QaDaemonRequiresMariaDbInstallDb -DaemonPath $mysqlMysqldShim)

        $checkEnvAst27 = Parse-PowerShellAst -ScriptPath $checkEnvPs1Path
        $checkEnvCallsSharedDaemonHelper27 = (@($checkEnvAst27.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Test-QaDaemonRequiresMariaDbInstallDb'
        }, $true)).Count -ge 1)

        $mariaMysqldNoInitBinDir = Join-Path $t27Dir 'mariadb-mysqld-no-init'
        New-Item -ItemType Directory -Path $mariaMysqldNoInitBinDir -Force | Out-Null
        if ($toolchain.MariaDbDaemon -and (Test-Path -LiteralPath $toolchain.MariaDbDaemon -PathType Leaf)) {
            Copy-Item -LiteralPath $toolchain.MariaDbDaemon -Destination (Join-Path $mariaMysqldNoInitBinDir 'mysqld.exe') -Force
            Copy-Item -LiteralPath $toolchain.MariaDbClient -Destination (Join-Path $mariaMysqldNoInitBinDir $clientLeaf) -Force
            foreach ($dllFile3 in @(Get-ChildItem -LiteralPath $realMariaBinParent -Filter '*.dll' -File -ErrorAction SilentlyContinue)) {
                Copy-Item -LiteralPath $dllFile3.FullName -Destination (Join-Path $mariaMysqldNoInitBinDir $dllFile3.Name) -Force
            }
        }
        $rMysqldMariaNoInit = & $runCheckEnvCustom @('-MariaDbBinDir', $mariaMysqldNoInitBinDir)
        $mysqldMariaInitChk = & $getCheck27 $rMysqldMariaNoInit.Obj 'MariaDB Init Tool'
        $checkEnvMysqldMariaNoInitFails = ($rMysqldMariaNoInit.ExitCode -ne 0) -and ($null -ne $mysqldMariaInitChk) -and ($mysqldMariaInitChk.status -eq 'FAIL')
        $daemonInitParityOk = $mariaMysqldRequiresInit -and $mysqlMysqldNoMariaInit -and $checkEnvCallsSharedDaemonHelper27 -and $checkEnvMysqldMariaNoInitFails

        $clientOnlyOk = $clientOnlyManagedFails -and $clientOnlyLiveWarns -and $emptyLiveCliStillFails -and $mariaNoInitManagedFails -and $mariaNoInitLiveNotFail -and $daemonInitParityOk

        $ok = $composer1Fails -and $composerBrokenFails -and $composerEmptyFails -and $composerWarnV2Passes -and $dbBinEvalOk -and $dbCliEvalOk -and $clientVerProbed -and $startDbUsesReq -and $clientOnlyOk
        Add-HarnessTestResult `
            -Id 'T27-W10-1' `
            -Name 'check-env.ps1 validates Composer 2.x / MariaDB>=10.6 / client --version / MariaDB init tool, client-only -CheckLiveDb WARN & Start-QaMariaDb Assert-QaDbRequirements' `
            -Passed $ok `
            -Detail "comp(1xFail=$composer1Fails,brokenFail=$composerBrokenFails,emptyFail=$composerEmptyFails,warnV2Pass=$composerWarnV2Passes), dbBin($dbBinDetail), dbCli=$dbCliEvalOk, clientProbe=$clientVerProbed, startDbReq=$startDbUsesReq, clientOnly(managedFail=$clientOnlyManagedFails,liveWarn=$clientOnlyLiveWarns,emptyCliFail=$emptyLiveCliStillFails,mariaNoInitFail=$mariaNoInitManagedFails,mariaNoInitLiveOk=$mariaNoInitLiveNotFail,mysqldMariaInit=$daemonInitParityOk[wired=$checkEnvCallsSharedDaemonHelper27,e2e=$checkEnvMysqldMariaNoInitFails])"
    }
    finally {
        Remove-Item -LiteralPath $t27Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T27-W10-1' -Name 'check-env.ps1 validates Composer 2.x / MariaDB>=10.6 / client --version & Start-QaMariaDb enforces Assert-QaDbRequirements' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T28 (W10-4): 100% parity between verify-live-bugs.php BUG_SOURCE_FILES and verify-change.ps1 Resolve-VcImpactMapping
# ---------------------------------------------------------------------------
try {
    $t28Dir = Join-Path $tmpRoot ("qa-harness-t28-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t28Dir -Force | Out-Null
    try {
        $verifyLivePath = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
        $extractPhp = Join-Path $t28Dir 'extract-bug-sources.php'
        @'
<?php
declare(strict_types=1);
$src = file_get_contents($argv[1]);
if ($src === false) { exit(1); }
// Extract BUG_*_ID string constants and BUG_SOURCE_FILES map without running the CLI script
$consts = [];
if (preg_match_all("/const\s+(BUG_[0-9]+_ID)\s*=\s*'([^']+)'/", $src, $cm, PREG_SET_ORDER)) {
    foreach ($cm as $m) {
        $consts[$m[1]] = $m[2];
    }
}
$pos = strpos($src, 'const BUG_SOURCE_FILES = [');
if ($pos === false) { exit(2); }
$end = strpos($src, '];', $pos);
if ($end === false) { exit(3); }
$block = substr($src, $pos, $end - $pos + 2);
$map = [];
$currentBug = null;
foreach (preg_split("/\r?\n/", $block) ?: [] as $line) {
    if (preg_match('/(BUG_[0-9]+_ID)\s*=>/', $line, $bm)) {
        $currentBug = $consts[$bm[1]] ?? null;
        if ($currentBug !== null && !isset($map[$currentBug])) {
            $map[$currentBug] = [];
        }
    }
    if ($currentBug !== null && preg_match_all('/(application\/[^\s:;\'"]+\.(?:php|json))/', $line, $fm)) {
        foreach ($fm[1] as $srcFile) {
            if (!in_array($srcFile, $map[$currentBug], true)) {
                $map[$currentBug][] = $srcFile;
            }
        }
    }
}
echo json_encode($map);
'@ | Set-Content -LiteralPath $extractPhp -Encoding UTF8

        $prevNative28 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw28Arr = @(& $toolchain.PhpBin $extractPhp $verifyLivePath 2>&1)
            $code28 = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative28
        }
        if ($code28 -ne 0) { throw "Failed to parse BUG_SOURCE_FILES (exit=$code28)" }
        $txt28 = (@($raw28Arr | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] }) -join "`n").Trim()
        $s28 = $txt28.IndexOf('{'); $e28 = $txt28.LastIndexOf('}')
        if ($s28 -lt 0 -or $e28 -le $s28) { throw 'BUG_SOURCE_FILES extractor produced no parseable JSON.' }
        $bugSrcMap = $txt28.Substring($s28, $e28 - $s28 + 1) | ConvertFrom-Json

        $vcPath28 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolveImpact28 = Get-AstFunctionDefinition -ScriptPath $vcPath28 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolveImpact28) { throw 'Resolve-VcImpactMapping not found.' }
        Invoke-Expression $fnResolveImpact28.Extent.Text

        $totalBugs = 0
        $totalFiles = 0
        $emptyBugs = [System.Collections.Generic.List[string]]::new()
        $blindSpots = [System.Collections.Generic.List[string]]::new()
        $fallbackFiles = [System.Collections.Generic.List[string]]::new()
        foreach ($prop in $bugSrcMap.PSObject.Properties) {
            $bugId = [string]$prop.Name
            $totalBugs++
            $srcFilesForBug = @($prop.Value)
            if ($srcFilesForBug.Count -lt 1) {
                $emptyBugs.Add($bugId)
                continue
            }
            foreach ($srcFile in $srcFilesForBug) {
                $totalFiles++
                $imp = Resolve-VcImpactMapping -ChangedAppFiles @([string]$srcFile) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
                if (@($imp.AutoDetectedBugIds) -notcontains $bugId) {
                    $blindSpots.Add("${bugId}:${srcFile}")
                }
                if (@($imp.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -gt 0) {
                    $fallbackFiles.Add("${bugId}:${srcFile}")
                }
            }
        }

        $ok = ($totalBugs -ge 53) -and ($totalFiles -gt 0) -and ($emptyBugs.Count -eq 0) -and ($blindSpots.Count -eq 0) -and ($fallbackFiles.Count -eq 0)
        Add-HarnessTestResult `
            -Id 'T28-W10-4' `
            -Name '100% parity (auto-detect + zero safety-fallback) between verify-live-bugs.php BUG_SOURCE_FILES and verify-change.ps1 Resolve-VcImpactMapping' `
            -Passed $ok `
            -Detail "bugs=$totalBugs, sourceFiles=$totalFiles, emptyBugs=[$($emptyBugs -join ', ')], blindSpots=[$($blindSpots -join ', ')], fallbackFiles=[$($fallbackFiles -join ', ')]"
    }
    finally {
        Remove-Item -LiteralPath $t28Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T28-W10-4' -Name '100% parity between verify-live-bugs.php BUG_SOURCE_FILES and verify-change.ps1 Resolve-VcImpactMapping' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T29 (W11-1): http-smoke.ps1 non-silent external cleanup (real HttpListener), own-level ACL & run-scoped names
# ---------------------------------------------------------------------------
try {
    $httpSmokePath29 = Join-Path $PSScriptRoot 'http-smoke.ps1'
    $fnCleanupItems = Get-AstFunctionDefinition -ScriptPath $httpSmokePath29 -FunctionName 'Invoke-QaExternalCleanupItems'
    $fnApiReq = Get-AstFunctionDefinition -ScriptPath $httpSmokePath29 -FunctionName 'Invoke-QaApiRequest'
    $fnHdrVal = Get-AstFunctionDefinition -ScriptPath $httpSmokePath29 -FunctionName 'Get-QaHeaderValue'

    $cleanupHttpOk = $false
    $cleanupHttpDetail = 'Invoke-QaExternalCleanupItems not found'
    if ($null -ne $fnCleanupItems -and $null -ne $fnApiReq -and $null -ne $fnHdrVal) {
        $tcpProbe = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 0)
        $tcpProbe.Start()
        $freePort = ([System.Net.IPEndPoint]$tcpProbe.LocalEndpoint).Port
        $tcpProbe.Stop()

        $listener = [System.Net.HttpListener]::new()
        $listener.Prefixes.Add("http://127.0.0.1:$freePort/")
        $listener.Start()

        $bgPs = [powershell]::Create()
        $bgHandle = $null
        try {
            $null = $bgPs.AddScript({
                param([System.Net.HttpListener]$Srv)
                for ($i = 0; $i -lt 4; $i++) {
                    $ctx = $Srv.GetContext()
                    $path = $ctx.Request.Url.AbsolutePath
                    $status = 200
                    $body = 'true'
                    if ($path -like '*/gone-404') {
                        $status = 404
                        $body = 'Not Found'
                    }
                    elseif ($path -like '*/conflict-409') {
                        $status = 409
                        $body = 'cannotRemoveUsedByUsers'
                    }
                    elseif ($path -like '*/err-500') {
                        $status = 500
                        $body = 'Internal Server Error'
                    }
                    $bytes = [System.Text.Encoding]::UTF8.GetBytes($body)
                    $ctx.Response.StatusCode = $status
                    $ctx.Response.ContentType = 'text/plain; charset=utf-8'
                    $ctx.Response.ContentLength64 = $bytes.Length
                    $ctx.Response.OutputStream.Write($bytes, 0, $bytes.Length)
                    $ctx.Response.OutputStream.Close()
                    $ctx.Response.Close()
                }
            }).AddArgument($listener)
            $bgHandle = $bgPs.BeginInvoke()

            $cleanupEval = & {
                Invoke-Expression $fnHdrVal.Extent.Text
                Invoke-Expression $fnApiReq.Extent.Text
                Invoke-Expression $fnCleanupItems.Extent.Text

                $base = "http://127.0.0.1:$freePort"
                $hdrs = @{ 'Authorization' = 'Basic dGVzdDp0ZXN0' }
                $rPass = Invoke-QaExternalCleanupItems -BaseUrlValue $base -Items @(
                    @{ Type = 'Account'; Id = 'ok-200' },
                    @{ Type = 'Account'; Id = 'gone-404' }
                ) -Headers $hdrs -TimeoutSeconds 5
                $rFail = Invoke-QaExternalCleanupItems -BaseUrlValue $base -Items @(
                    @{ Type = 'Role'; Id = 'conflict-409' },
                    @{ Type = 'User'; Id = 'err-500' }
                ) -Headers $hdrs -TimeoutSeconds 5
                return [PSCustomObject]@{ Pass = $rPass; Fail = $rFail }
            }

            $null = $bgHandle.AsyncWaitHandle.WaitOne(5000)
            $passOk = [bool]$cleanupEval.Pass.Ok -and ($cleanupEval.Pass.Attempted -eq 2) -and ($cleanupEval.Pass.Succeeded -eq 2) -and (@($cleanupEval.Pass.Failures).Count -eq 0)
            $failJoined = @($cleanupEval.Fail.Failures) -join '; '
            $failOk = (-not [bool]$cleanupEval.Fail.Ok) -and ($cleanupEval.Fail.Attempted -eq 2) -and ($cleanupEval.Fail.Succeeded -eq 0) -and (@($cleanupEval.Fail.Failures).Count -eq 2) `
                -and ($failJoined -match 'HTTP 409') -and ($failJoined -match 'HTTP 500')
            $cleanupHttpOk = $passOk -and $failOk
            $cleanupHttpDetail = "passOk=$passOk (att=$($cleanupEval.Pass.Attempted)/ok=$($cleanupEval.Pass.Succeeded)), failOk=$failOk (fails=$(@($cleanupEval.Fail.Failures).Count))"
        }
        finally {
            try { if ($listener.IsListening) { $listener.Stop() } } catch {}
            try { $listener.Close() } catch {}
            try {
                if ($null -ne $bgHandle -and $bgHandle.IsCompleted) {
                    $null = $bgPs.EndInvoke($bgHandle)
                }
            }
            catch {}
            try { $bgPs.Dispose() } catch {}
        }
    }

    $httpAst29 = Parse-PowerShellAst -ScriptPath $httpSmokePath29
    $httpSrc29 = Get-Content -LiteralPath $httpSmokePath29 -Raw -Encoding UTF8
    $smokeCalls29 = @($httpAst29.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaSmokeCheck'
    }, $true) | ForEach-Object { $_.Extent.Text })

    $hasS4cOwn = @($smokeCalls29 | Where-Object { $_ -match "-Id\s+'S4c-own'" -and $_ -match "-Method\s+'GET'" }).Count -ge 1
    $hasS4eOwn = @($smokeCalls29 | Where-Object { $_ -match "-Id\s+'S4e-own'" -and $_ -match "-Method\s+'PUT'" }).Count -ge 1
    $hasS4fOwn = @($smokeCalls29 | Where-Object { $_ -match "-Id\s+'S4f-own'" -and $_ -match "-Method\s+'DELETE'" }).Count -ge 1
    # W22-8: Positive write/delete checks (S2c, S4e-own, S4f-own) must perform follow-up GET persistence verification
    $s2cPersists = @($smokeCalls29 | Where-Object { $_ -match "-Id\s+'S2c'" -and $_ -match "Invoke-QaApiRequest" -and $_ -match "-Method\s+'GET'" }).Count -ge 1
    $s4eOwnPersists = @($smokeCalls29 | Where-Object { $_ -match "-Id\s+'S4e-own'" -and $_ -match "Invoke-QaApiRequest" -and $_ -match "-Method\s+'GET'" }).Count -ge 1
    $s4fOwnPersists = @($smokeCalls29 | Where-Object { $_ -match "-Id\s+'S4f-own'" -and $_ -match "Invoke-QaApiRequest" -and $_ -match "-Method\s+'GET'" -and $_ -match '404' }).Count -ge 1
    $writePersistsOk29 = $s2cPersists -and $s4eOwnPersists -and $s4fOwnPersists
    $roleHasOwnAcl = ($httpSrc29 -match "edit\s*=\s*'own'") -and ($httpSrc29 -match "delete\s*=\s*'own'") -and ($httpSrc29 -notmatch "edit\s*=\s*'no'") -and ($httpSrc29 -notmatch "delete\s*=\s*'no'")
    $hasRunScopedNames = ($httpSrc29 -match '\$runTag\s*=') -and ($httpSrc29 -match '\$smokeAcctName\s*=') -and ($httpSrc29 -match '\$smokeRoleName\s*=') -and ($httpSrc29 -match '\$adminAcctName\s*=') -and ($httpSrc29 -match '\$lowOwnedAcctName\s*=') -and ($httpSrc29 -match '\$lowDisposableAcctName\s*=') -and ($httpSrc29 -match '\$exportAcctName\s*=')
    $cleanupCalls29 = @($httpAst29.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaExternalCleanup'
    }, $true))
    $reportAssign29 = $httpAst29.FindAll({
        param($n)
        $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$reportPayload'
    }, $true) | Select-Object -First 1
    $cleanupBeforeReport = ($cleanupCalls29.Count -ge 2) -and ($null -ne $reportAssign29) -and ($cleanupCalls29[0].Extent.StartOffset -lt $reportAssign29.Extent.StartOffset)
    $hasCleanupReportGate = ($httpSrc29 -match "'S-cleanup'") -and ($httpSrc29 -match 'cleanupFailures\s*=')
    # W26-6: Get-QaEspoVersion & Restore-QaInterruptedHeadBackup in http-smoke.ps1 must stay strictly inside `if ($isSelfHosted)`
    $isCommandInsideSelfHostedIf = {
        param([string]$CmdName)
        $calls = @($httpAst29.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq $CmdName
        }, $true))
        if ($calls.Count -lt 1) { return $false }
        foreach ($call in $calls) {
            $inside = $false
            $cur = $call.Parent
            while ($null -ne $cur) {
                if ($cur -is [System.Management.Automation.Language.IfStatementAst]) {
                    foreach ($cl in $cur.Clauses) {
                        if ($cl.Item1.Extent.Text.Trim() -eq '$isSelfHosted' `
                            -and $call.Extent.StartOffset -ge $cl.Item2.Extent.StartOffset `
                            -and $call.Extent.EndOffset -le $cl.Item2.Extent.EndOffset) {
                            $inside = $true
                            break
                        }
                    }
                    if ($inside) { break }
                }
                $cur = $cur.Parent
            }
            if (-not $inside) { return $false }
        }
        return $true
    }
    $selfHostedRecoveryGated = (& $isCommandInsideSelfHostedIf 'Restore-QaInterruptedHeadBackup') -and (& $isCommandInsideSelfHostedIf 'Get-QaEspoVersion')

    $ok = $cleanupHttpOk -and $hasS4cOwn -and $hasS4eOwn -and $hasS4fOwn -and $writePersistsOk29 -and $roleHasOwnAcl -and $hasRunScopedNames -and $cleanupBeforeReport -and $hasCleanupReportGate -and $selfHostedRecoveryGated
    Add-HarnessTestResult `
        -Id 'T29-W11-1' `
        -Name 'http-smoke.ps1 real HttpListener non-silent cleanup, own-level ACL controls, GET write persistence, self-hosted recovery gate & run-scoped names' `
        -Passed $ok `
        -Detail "$cleanupHttpDetail, ownChecks=$hasS4cOwn/$hasS4eOwn/$hasS4fOwn, writePersists=$s2cPersists/$s4eOwnPersists/$s4fOwnPersists, roleOwn=$roleHasOwnAcl, runScoped=$hasRunScopedNames, cleanupBeforeReport=$cleanupBeforeReport, cleanupGate=$hasCleanupReportGate, selfHostedRecoveryGated=$selfHostedRecoveryGated"
}
catch {
    Add-HarnessTestResult -Id 'T29-W11-1' -Name 'http-smoke.ps1 real HttpListener non-silent cleanup, own-level ACL controls & run-scoped names' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T30 (W11-2): verify-repro.ps1 application/install/bootstrap overlay + dirty scrub & verify-change.ps1 phpunit.xml/install sync
# ---------------------------------------------------------------------------
try {
    $t30Dir = Join-Path $tmpRoot ("qa-harness-t30-" + [guid]::NewGuid().ToString('N'))
    $fakeRepo30 = Join-Path $t30Dir 'repo'
    $fakePkg30 = Join-Path $t30Dir 'pkg'
    $fakeUnitDest30 = Join-Path $t30Dir 'unit-work'
    New-Item -ItemType Directory -Path $fakeRepo30, $fakePkg30, $fakeUnitDest30 -Force | Out-Null
    try {
        $prevNative30 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $null = & git -C $fakeRepo30 init -q 2>&1
            $null = & git -C $fakeRepo30 config user.email 'qa@example.test' 2>&1
            $null = & git -C $fakeRepo30 config user.name 'QA Harness' 2>&1

            New-Item -ItemType Directory -Path (Join-Path $fakeRepo30 'application\Espo\Resources\defaults'), (Join-Path $fakeRepo30 'install\core'), (Join-Path $fakeRepo30 'tests\unit'), (Join-Path $fakeRepo30 'tests\integration\testClasses') -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'application\a.php'), "<?php // APP_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'application\Espo\Resources\defaults\config.php'), "<?php return ['version' => '@@version'];`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'install\core\Installer.php'), "<?php // INSTALLER_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'bootstrap.php'), "<?php // BOOTSTRAP_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'phpunit.xml'), "<phpunit name='V1'/>`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'tests\unit\SampleTest.php'), "<?php // UNIT_V1`n", [System.Text.UTF8Encoding]::new($false))
            $null = & git -C $fakeRepo30 add -A 2>&1
            $null = & git -C $fakeRepo30 commit -q -m 'c1' 2>&1
            $c1Sha = ((& git -C $fakeRepo30 rev-parse HEAD 2>&1) -join '').Trim()

            # Commit 2 modifies ONLY install/core/Installer.php, bootstrap.php, and phpunit.xml (NO application/ changes!)
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'install\core\Installer.php'), "<?php // INSTALLER_V2`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'bootstrap.php'), "<?php // BOOTSTRAP_V2`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'phpunit.xml'), "<phpunit name='V2'/>`n", [System.Text.UTF8Encoding]::new($false))
            $null = & git -C $fakeRepo30 add -A 2>&1
            $null = & git -C $fakeRepo30 commit -q -m 'c2 install+bootstrap+phpunit' 2>&1
            $c2Sha = ((& git -C $fakeRepo30 rev-parse HEAD 2>&1) -join '').Trim()
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative30
        }

        # Introduce dirty tracked edits + untracked file in working tree
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'install\core\Installer.php'), "<?php // DIRTY_INSTALL_EDIT`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'application\Espo\Resources\defaults\config.php'), "<?php // DIRTY_CFG_EDIT`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo30 'install\untracked-leak.php'), "<?php // UNTRACKED_LEAK`n", [System.Text.UTF8Encoding]::new($false))

        # Mirror dirty working tree into fake package dir (simulating Build-QaEspoPackage on dirty tree)
        $null = Invoke-QaRobocopy -SourceDir (Join-Path $fakeRepo30 'application') -DestinationDir (Join-Path $fakePkg30 'application') -Mirror
        $null = Invoke-QaRobocopy -SourceDir (Join-Path $fakeRepo30 'install') -DestinationDir (Join-Path $fakePkg30 'install') -Mirror
        Copy-Item -LiteralPath (Join-Path $fakeRepo30 'bootstrap.php') -Destination (Join-Path $fakePkg30 'bootstrap.php') -Force
        [System.IO.File]::WriteAllText((Join-Path $fakePkg30 '.qa-build-meta.json'), '{"headSha":"stale"}', [System.Text.UTF8Encoding]::new($false))

        $vrPath30 = Join-Path $PSScriptRoot 'verify-repro.ps1'
        $fnTouched30 = Get-AstFunctionDefinition -ScriptPath $vrPath30 -FunctionName 'Get-QaReproTouchedEntries'
        $fnScrub30 = Get-AstFunctionDefinition -ScriptPath $vrPath30 -FunctionName 'Sync-QaReproOverlayDir'

        $reproTouchedOk = $false
        $reproScrubOk = $false
        $reproDetail = 'helpers missing'
        if ($null -ne $fnTouched30 -and $null -ne $fnScrub30) {
            $reproEval = & {
                Invoke-Expression $fnTouched30.Extent.Text
                Invoke-Expression $fnScrub30.Extent.Text
                $entries = @(Get-QaReproTouchedEntries -RepoRoot $fakeRepo30 -FullSha $c2Sha)
                $scrub = Sync-QaReproOverlayDir -RepoRoot $fakeRepo30 -TargetDir $fakePkg30 -RefSha $c2Sha -EspoVersion '10.1.4'
                return [PSCustomObject]@{ Entries = $entries; Scrub = $scrub }
            }
            $entryPaths = @($reproEval.Entries | ForEach-Object { $_.Path })
            $reproTouchedOk = ($entryPaths.Count -eq 2) -and ($entryPaths -contains 'install/core/Installer.php') -and ($entryPaths -contains 'bootstrap.php')

            $instText = Get-Content -LiteralPath (Join-Path $fakePkg30 'install\core\Installer.php') -Raw -Encoding UTF8
            $cfgText = Get-Content -LiteralPath (Join-Path $fakePkg30 'application\Espo\Resources\defaults\config.php') -Raw -Encoding UTF8
            $leakExists = Test-Path -LiteralPath (Join-Path $fakePkg30 'install\untracked-leak.php')
            $metaPath30 = Join-Path $fakePkg30 '.qa-build-meta.json'
            $metaExists = Test-Path -LiteralPath $metaPath30 -PathType Leaf
            $metaOverlayMarked30 = $false
            if ($metaExists) {
                try {
                    $metaObj30 = Get-Content -LiteralPath $metaPath30 -Raw -Encoding UTF8 | ConvertFrom-Json
                    $metaOverlayMarked30 = ($null -ne $metaObj30) -and $metaObj30.PSObject.Properties['isOverlay'] -and ($metaObj30.isOverlay -is [bool]) -and $metaObj30.isOverlay
                }
                catch { $metaOverlayMarked30 = $false }
            }
            $reproScrubOk = [bool]$reproEval.Scrub.HasDirty `
                -and ($instText -match 'INSTALLER_V2') -and ($instText -notmatch 'DIRTY_INSTALL_EDIT') `
                -and ($cfgText -match '10\.1\.4') -and ($cfgText -notmatch 'DIRTY_CFG_EDIT') -and ($cfgText -notmatch '@@version') `
                -and (-not $leakExists) -and $metaOverlayMarked30
            $reproDetail = "touched=[$($entryPaths -join ', ')], scrubClean=$reproScrubOk(overlayMeta=$metaOverlayMarked30)"
        }

        # Verify verify-change.ps1 Initialize-VcUnitWorkDir syncs phpunit.xml when ref != HEAD and BaseRef resync mirrors install/
        $vcPath30 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnVcGit30 = Get-AstFunctionDefinition -ScriptPath $vcPath30 -FunctionName 'Invoke-VcGit'
        $fnVcBlob30 = Get-AstFunctionDefinition -ScriptPath $vcPath30 -FunctionName 'Export-VcGitBlob'
        $fnVcExists30 = Get-AstFunctionDefinition -ScriptPath $vcPath30 -FunctionName 'Test-VcGitObjectExists'
        $fnVcInitUnit30 = Get-AstFunctionDefinition -ScriptPath $vcPath30 -FunctionName 'Initialize-VcUnitWorkDir'

        $vcPhpunitSynced = $false
        if ($null -ne $fnVcGit30 -and $null -ne $fnVcBlob30 -and $null -ne $fnVcExists30 -and $null -ne $fnVcInitUnit30) {
            $vcPhpunitSynced = & {
                $repoRoot = $fakeRepo30
                function Write-VcLog { param([string]$Message, [string]$Color = 'White') }
                Invoke-Expression $fnVcGit30.Extent.Text
                Invoke-Expression $fnVcBlob30.Extent.Text
                Invoke-Expression $fnVcExists30.Extent.Text
                Invoke-Expression $fnVcInitUnit30.Extent.Text
                Initialize-VcUnitWorkDir `
                    -PackageSourceDir $fakePkg30 `
                    -DestinationDir $fakeUnitDest30 `
                    -RefSha $c1Sha `
                    -HeadSha $c2Sha
                $xmlOut = Get-Content -LiteralPath (Join-Path $fakeUnitDest30 'phpunit.xml') -Raw -Encoding UTF8
                return (($xmlOut -match "name='V1'") -and ($xmlOut -notmatch "name='V2'"))
            }
        }

        # Verify verify-change.ps1 Sync-VcUnitWorkDirAppOverlay runtime execution & AST wiring
        $fnVcSyncOverlay30 = Get-AstFunctionDefinition -ScriptPath $vcPath30 -FunctionName 'Sync-VcUnitWorkDirAppOverlay'
        $vcAst30 = Parse-PowerShellAst -ScriptPath $vcPath30
        $vcCallsSyncOverlay = (@($vcAst30.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Sync-VcUnitWorkDirAppOverlay'
        }, $true)).Count -ge 1)

        $vcSyncRuntimeOk = $false
        $vcSyncDetail = 'Sync-VcUnitWorkDirAppOverlay not found'
        if ($null -ne $fnVcSyncOverlay30) {
            $fakeBasePkg30 = Join-Path $t30Dir 'base-pkg'
            $fakeSyncUnit30 = Join-Path $t30Dir 'sync-unit-work'
            New-Item -ItemType Directory -Path `
                (Join-Path $fakeBasePkg30 'application'), `
                (Join-Path $fakeBasePkg30 'install\core'), `
                (Join-Path $fakeSyncUnit30 'application'), `
                (Join-Path $fakeSyncUnit30 'install\core') -Force | Out-Null

            [System.IO.File]::WriteAllText((Join-Path $fakeBasePkg30 'application\a.php'), "<?php // APP_BASE_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeBasePkg30 'install\core\Installer.php'), "<?php // INSTALLER_BASE_V1`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeBasePkg30 'bootstrap.php'), "<?php // BOOTSTRAP_BASE_V1`n", [System.Text.UTF8Encoding]::new($false))

            [System.IO.File]::WriteAllText((Join-Path $fakeSyncUnit30 'application\a.php'), "<?php // APP_TARGET_V2`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeSyncUnit30 'install\core\Installer.php'), "<?php // INSTALLER_TARGET_V2`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeSyncUnit30 'install\extra-v2.php'), "<?php // TARGET_ONLY_EXTRA`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeSyncUnit30 'bootstrap.php'), "<?php // BOOTSTRAP_TARGET_V2`n", [System.Text.UTF8Encoding]::new($false))

            $syncEval = & {
                Invoke-Expression $fnVcSyncOverlay30.Extent.Text
                Sync-VcUnitWorkDirAppOverlay -SourcePackageDir $fakeBasePkg30 -UnitWorkDir $fakeSyncUnit30
                $appAfter = Get-Content -LiteralPath (Join-Path $fakeSyncUnit30 'application\a.php') -Raw -Encoding UTF8
                $instAfter = Get-Content -LiteralPath (Join-Path $fakeSyncUnit30 'install\core\Installer.php') -Raw -Encoding UTF8
                $bootAfter = Get-Content -LiteralPath (Join-Path $fakeSyncUnit30 'bootstrap.php') -Raw -Encoding UTF8
                $extraExists = Test-Path -LiteralPath (Join-Path $fakeSyncUnit30 'install\extra-v2.php')
                return [PSCustomObject]@{
                    AppReverted   = ($appAfter -match 'APP_BASE_V1') -and ($appAfter -notmatch 'APP_TARGET_V2')
                    InstReverted  = ($instAfter -match 'INSTALLER_BASE_V1') -and ($instAfter -notmatch 'INSTALLER_TARGET_V2')
                    BootReverted  = ($bootAfter -match 'BOOTSTRAP_BASE_V1') -and ($bootAfter -notmatch 'BOOTSTRAP_TARGET_V2')
                    ExtraDeleted  = (-not $extraExists)
                }
            }
            $vcSyncRuntimeOk = $syncEval.AppReverted -and $syncEval.InstReverted -and $syncEval.BootReverted -and $syncEval.ExtraDeleted
            $vcSyncDetail = "app=$($syncEval.AppReverted), inst=$($syncEval.InstReverted), boot=$($syncEval.BootReverted), extraDel=$($syncEval.ExtraDeleted)"
        }

        $ok = $reproTouchedOk -and $reproScrubOk -and $vcPhpunitSynced -and $vcSyncRuntimeOk -and $vcCallsSyncOverlay
        Add-HarnessTestResult `
            -Id 'T30-W11-2' `
            -Name 'verify-repro.ps1 application/install/bootstrap overlay + dirty scrub & verify-change.ps1 phpunit.xml/Sync-VcUnitWorkDirAppOverlay' `
            -Passed $ok `
            -Detail "$reproDetail, vcPhpunitSynced=$vcPhpunitSynced, vcSyncRuntime=$vcSyncRuntimeOk($vcSyncDetail), vcCallsSync=$vcCallsSyncOverlay"
    }
    finally {
        Remove-Item -LiteralPath $t30Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T30-W11-2' -Name 'verify-repro.ps1 application/install/bootstrap overlay + dirty scrub & verify-change.ps1 phpunit.xml/install sync' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T31 (W13-1): Tester.php zero config.php hijacking/credential leak, post-copy freshness & per-installPath scoping
# ---------------------------------------------------------------------------
try {
    $t31Dir = Join-Path $tmpRoot ("qa-harness-t31-" + [guid]::NewGuid().ToString('N'))
    $tmpPkg31 = Join-Path $t31Dir 'pkg'
    $tmpInstallA31 = Join-Path $t31Dir 'install-a'
    $tmpInstallB31 = Join-Path $t31Dir 'install-b'
    $tmpInstallAbort31 = Join-Path $t31Dir 'install-abort'
    $tmpConfigEnv31 = Join-Path $t31Dir 'env-mode-config.php'
    $tmpSharedConfig31 = Join-Path $t31Dir 'shared-config.php'
    $probeMain31 = Join-Path $t31Dir 'probe-main.php'
    $probeAbort31 = Join-Path $t31Dir 'probe-abort.php'
    New-Item -ItemType Directory -Path (Join-Path $tmpPkg31 'application'), $tmpInstallB31, $tmpInstallAbort31 -Force | Out-Null

    try {
        [System.IO.File]::WriteAllText((Join-Path $tmpPkg31 'bootstrap.php'), "<?php\n// t31 bootstrap\n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $tmpPkg31 'application\marker.txt'), "t31-app\n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $tmpPkg31 '.qa-build-meta.json'), '{"headSha":"t31-sha-1","version":"10.1.4"}', [System.Text.UTF8Encoding]::new($false))

        # Stale install-b already has bootstrap.php + application/ (no fresh .qa-install-state.json)
        New-Item -ItemType Directory -Path (Join-Path $tmpInstallB31 'application') -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $tmpInstallB31 'bootstrap.php'), "<?php\n// stale b\n", [System.Text.UTF8Encoding]::new($false))

        $probeMainPhp = @'
<?php
declare(strict_types=1);

$repoRoot = $argv[1];
$pkgDir = $argv[2];
$installA = $argv[3];
$installB = $argv[4];
$envCfgPath = $argv[5];
$sharedCfgPath = $argv[6];

chdir($repoRoot);
require $repoRoot . '/vendor/autoload.php';

use Espo\Core\Utils\File\Manager as FileManager;
use tests\integration\Core\Tester;

$refClass = new ReflectionClass(Tester::class);
$propInstall = $refClass->getProperty('installPath');
$mGetCfg = $refClass->getMethod('getTestConfigData');
$mToken = $refClass->getMethod('computeBuildFreshnessToken');
$mSkip = $refClass->getMethod('shouldSkipFullReset');
$mReset = $refClass->getMethod('reset');

$invokeSkip = static function (Tester $t, array $cfg, int $mtime, string $token) use ($mSkip): bool {
    if ($mSkip->getNumberOfRequiredParameters() >= 3) {
        return (bool) $mSkip->invoke($t, $cfg, $mtime, $token);
    }
    return (bool) $mSkip->invoke($t, $mtime, $token);
};

// Part 1: Env-var mode with nonexistent TEST_CONFIG_PATH -> reset() MUST NOT create config.php or leak credentials!
putenv('TEST_DATABASE_NAME=espocrm_qa_t31');
putenv('TEST_DATABASE_PASSWORD=super-secret-qa-pass');
putenv('TEST_DATABASE_HOST=127.0.0.1');
putenv('TEST_DATABASE_PORT=3307');
putenv('TEST_DATABASE_USER=root');
putenv('TEST_CONFIG_PATH=' . $envCfgPath);
putenv('TEST_INSTALL_PATH=build/qa-t31-virtual');

$testerA = new Tester(['className' => 'tests\\integration\\Espo\\QaT31ProbeTest']);
$propInstall->setValue($testerA, $installA);

$loadedCfg = $mGetCfg->invoke($testerA);
$envPasswordLoaded = is_array($loadedCfg) && (($loadedCfg['database']['password'] ?? null) === 'super-secret-qa-pass');

$appDir = $pkgDir . '/application';
clearstatcache(true, $appDir);
$rawMtime = (int) filemtime($appDir);
$buildToken = (string) $mToken->invoke($testerA, $pkgDir);

$mReset->invoke($testerA, new FileManager(), $pkgDir);

$configNotCreated = !file_exists($envCfgPath);
$noSecretLeaked = $configNotCreated || !str_contains((string) @file_get_contents($envCfgPath), 'super-secret-qa-pass');

$statePathA = rtrim($installA, "/\\") . '/.qa-install-state.json';
$stateFileCreated = is_file($statePathA);
$stateNoSecret = !$stateFileCreated || !str_contains((string) @file_get_contents($statePathA), 'super-secret-qa-pass');

$cfgForSkip = file_exists($envCfgPath) ? (array) include($envCfgPath) : $loadedCfg;
$skipAAfterReset = $invokeSkip($testerA, $cfgForSkip, $rawMtime, $buildToken);
$sigZeroConfigDep = ($mSkip->getNumberOfRequiredParameters() === 2);

// Part 4 (inline with env-mode): terminate() with fullReset=true clears install state without creating config.php
$testerA->setParam('fullReset', true);
$testerA->terminate();
$testerA->setParam('fullReset', false);
$terminateNoConfigLeak = !file_exists($envCfgPath);
$terminateClearedState = !file_exists($statePathA);
$skipAAfterTerminate = $invokeSkip($testerA, $cfgForSkip, $rawMtime, $buildToken);

// Re-run reset on installA so installA is fresh again for Part 3 scoping check
$mReset->invoke($testerA, new FileManager(), $pkgDir);
$skipAFreshAgain = $invokeSkip($testerA, $cfgForSkip, $rawMtime, $buildToken);

// Part 3: Per-installPath scoping even when sharing the exact same TEST_CONFIG_PATH containing matching keys
$sharedConfigContent = "<?php\nreturn " . var_export([
    'database' => ['dbname' => 'espocrm_qa_t31'],
    'lastModifiedTime' => $rawMtime,
    'lastBuildToken' => $buildToken,
], true) . ";\n";
file_put_contents($sharedCfgPath, $sharedConfigContent);
$sharedCfgBefore = file_get_contents($sharedCfgPath);

putenv('TEST_CONFIG_PATH=' . $sharedCfgPath);
$testerSharedA = new Tester(['className' => 'tests\\integration\\Espo\\QaT31ProbeTest']);
$propInstall->setValue($testerSharedA, $installA);
$mReset->invoke($testerSharedA, new FileManager(), $pkgDir);

$testerSharedB = new Tester(['className' => 'tests\\integration\\Espo\\QaT31ProbeTest']);
$propInstall->setValue($testerSharedB, $installB);
$sharedCfgArr = (array) include($sharedCfgPath);

$skipAShared = $invokeSkip($testerSharedA, $sharedCfgArr, $rawMtime, $buildToken);
$skipBMissingState = $invokeSkip($testerSharedB, $sharedCfgArr, $rawMtime, $buildToken);

// Stale state in installB -> MUST still return false
$statePathB = rtrim($installB, "/\\") . '/.qa-install-state.json';
file_put_contents($statePathB, json_encode(['lastModifiedTime' => $rawMtime - 10, 'lastBuildToken' => 'stale-token']));
$skipBStaleState = $invokeSkip($testerSharedB, $sharedCfgArr, $rawMtime, $buildToken);

// Corrupt JSON in installB -> MUST return false safely
file_put_contents($statePathB, '{corrupt-json');
$skipBCorruptState = $invokeSkip($testerSharedB, $sharedCfgArr, $rawMtime, $buildToken);

$sharedCfgUntouched = (file_get_contents($sharedCfgPath) === $sharedCfgBefore);

// Static PHP token-level check on Tester.php:
// - no putPhpContents() call anywhere in Tester.php
// - in reset(), clearInstallState runs BEFORE mirrorWithWindowsRobocopy/copy, and writeInstallState runs AFTER copy
$testerSrc = (string) file_get_contents($repoRoot . '/tests/integration/Core/Tester.php');
$tokens = token_get_all($testerSrc);
$hasPutPhpContents = false;
$inReset = false;
$braceDepth = 0;
$seenResetBrace = false;
$resetCalls = [];

for ($i = 0, $n = count($tokens); $i < $n; $i++) {
    $tok = $tokens[$i];
    if (is_array($tok) && $tok[0] === T_STRING && $tok[1] === 'putPhpContents') {
        $hasPutPhpContents = true;
    }
    if (is_array($tok) && $tok[0] === T_FUNCTION) {
        for ($j = $i + 1; $j < $n; $j++) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                continue;
            }
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === 'reset') {
                $inReset = true;
                $braceDepth = 0;
                $seenResetBrace = false;
            }
            break;
        }
    }
    if ($inReset) {
        if ($tok === '{') {
            $braceDepth++;
            $seenResetBrace = true;
        } elseif ($tok === '}') {
            $braceDepth--;
            if ($seenResetBrace && $braceDepth === 0) {
                $inReset = false;
            }
        } elseif (is_array($tok) && $tok[0] === T_STRING) {
            if (in_array($tok[1], ['clearInstallState', 'mirrorWithWindowsRobocopy', 'copy', 'writeInstallState'], true)) {
                $resetCalls[$tok[1]][] = $i;
            }
        }
    }
}

$orderCheckOk = !$hasPutPhpContents
    && !empty($resetCalls['clearInstallState'])
    && !empty($resetCalls['mirrorWithWindowsRobocopy'])
    && !empty($resetCalls['copy'])
    && !empty($resetCalls['writeInstallState'])
    && min($resetCalls['clearInstallState']) < min($resetCalls['mirrorWithWindowsRobocopy'])
    && max($resetCalls['mirrorWithWindowsRobocopy']) < min($resetCalls['writeInstallState'])
    && max($resetCalls['copy']) < min($resetCalls['writeInstallState']);

echo json_encode([
    'envPasswordLoaded' => $envPasswordLoaded,
    'configNotCreated' => $configNotCreated,
    'noSecretLeaked' => $noSecretLeaked,
    'stateFileCreated' => $stateFileCreated,
    'stateNoSecret' => $stateNoSecret,
    'skipAAfterReset' => $skipAAfterReset,
    'sigZeroConfigDep' => $sigZeroConfigDep,
    'terminateNoConfigLeak' => $terminateNoConfigLeak,
    'terminateClearedState' => $terminateClearedState,
    'skipAAfterTerminate' => $skipAAfterTerminate,
    'skipAFreshAgain' => $skipAFreshAgain,
    'skipAShared' => $skipAShared,
    'skipBMissingState' => $skipBMissingState,
    'skipBStaleState' => $skipBStaleState,
    'skipBCorruptState' => $skipBCorruptState,
    'sharedCfgUntouched' => $sharedCfgUntouched,
    'orderCheckOk' => $orderCheckOk,
]);
'@

        $probeAbortPhp = @'
<?php
declare(strict_types=1);

$repoRoot = $argv[1];
$pkgDir = $argv[2];
$installAbort = $argv[3];
$abortCfgPath = $argv[4];

chdir($repoRoot);
require $repoRoot . '/vendor/autoload.php';

use Espo\Core\Utils\File\Manager as FileManager;
use tests\integration\Core\Tester;

putenv('TEST_DATABASE_NAME=espocrm_qa_t31_abort');
putenv('TEST_DATABASE_PASSWORD=super-secret-abort-pass');
putenv('TEST_CONFIG_PATH=' . $abortCfgPath);
putenv('TEST_INSTALL_PATH=build/qa-t31-abort-virtual');

$refClass = new ReflectionClass(Tester::class);
$propInstall = $refClass->getProperty('installPath');
$mToken = $refClass->getMethod('computeBuildFreshnessToken');
$mSkip = $refClass->getMethod('shouldSkipFullReset');
$mReset = $refClass->getMethod('reset');

$invokeSkip = static function (Tester $t, array $cfg, int $mtime, string $token) use ($mSkip): bool {
    if ($mSkip->getNumberOfRequiredParameters() >= 3) {
        return (bool) $mSkip->invoke($t, $cfg, $mtime, $token);
    }
    return (bool) $mSkip->invoke($t, $mtime, $token);
};

$tester = new Tester(['className' => 'tests\\integration\\Espo\\QaT31AbortTest']);
$propInstall->setValue($tester, $installAbort);

$appDir = $pkgDir . '/application';
clearstatcache(true, $appDir);
$rawMtime = (int) filemtime($appDir);
$buildToken = (string) $mToken->invoke($tester, $pkgDir);

// Seed a previously-fresh install with matching .qa-install-state.json + fullReset=true,
// then abort mid-copy AFTER bootstrap.php + application/ exist in installAbort.
mkdir($installAbort . '/application', 0777, true);
file_put_contents($installAbort . '/bootstrap.php', "<?php\n// pre-existing\n");
$statePath = rtrim($installAbort, "/\\") . '/.qa-install-state.json';
file_put_contents($statePath, json_encode(['lastModifiedTime' => $rawMtime, 'lastBuildToken' => $buildToken]));

$throwingFm = new class extends FileManager {
    public function removeInDir(string $path, bool $removeWithDir = false): bool
    {
        return true;
    }

    public function copy(
        string $sourcePath,
        string $destPath,
        bool $recursively = false,
        ?array $fileList = null,
        bool $copyOnlyFiles = false
    ): bool {
        if (!is_dir($destPath . '/application')) {
            mkdir($destPath . '/application', 0777, true);
        }
        file_put_contents($destPath . '/bootstrap.php', "<?php\n// half-copied\n");
        throw new \RuntimeException('simulated mid-copy abort');
    }
};

$tester->setParam('fullReset', true);
$threwOnAbort = false;
try {
    $mReset->invoke($tester, $throwingFm, $pkgDir);
} catch (\RuntimeException $e) {
    $threwOnAbort = str_contains($e->getMessage(), 'simulated mid-copy abort');
}
$tester->setParam('fullReset', false);

$cfgAfterAbort = file_exists($abortCfgPath) ? (array) include($abortCfgPath) : [];
$stateClearedOnAbort = !file_exists($statePath);
$skipAfterAbort = $invokeSkip($tester, $cfgAfterAbort, $rawMtime, $buildToken);

// Case 2b: FileManager::copy() returns false (non-throwing failure) -> MUST throw & NOT mark fresh!
$falseFm = new class extends FileManager {
    public function removeInDir(string $path, bool $removeWithDir = false): bool
    {
        return true;
    }

    public function copy(
        string $sourcePath,
        string $destPath,
        bool $recursively = false,
        ?array $fileList = null,
        bool $copyOnlyFiles = false
    ): bool {
        return false;
    }
};

$threwOnFalse = false;
try {
    $mReset->invoke($tester, $falseFm, $pkgDir);
} catch (\RuntimeException $e) {
    $threwOnFalse = true;
}
$cfgAfterFalse = file_exists($abortCfgPath) ? (array) include($abortCfgPath) : [];
$stateAbsentOnFalse = !file_exists($statePath);
$skipAfterFalse = $invokeSkip($tester, $cfgAfterFalse, $rawMtime, $buildToken);
$abortConfigNotCreated = !file_exists($abortCfgPath);

// Case 2c (W14 Finding 3): Incremental reset ($fullReset = false) where removeInDir('.../data') returns false
// MUST throw RuntimeException and clear .qa-install-state.json so stale data/ cannot leak into the next test.
if (!is_dir($installAbort . '/data')) {
    mkdir($installAbort . '/data', 0777, true);
}
if (!is_dir($installAbort . '/install')) {
    mkdir($installAbort . '/install', 0777, true);
}
file_put_contents($installAbort . '/data/config.php', "<?php return ['stale' => true];\n");
file_put_contents($installAbort . '/install/config.php', "<?php return ['installed' => true];\n");
file_put_contents($statePath, json_encode(['lastModifiedTime' => $rawMtime, 'lastBuildToken' => $buildToken]));

$incFailDirFm = new class extends FileManager {
    public function removeInDir(string $path, bool $removeWithDir = false): bool
    {
        return !str_ends_with(str_replace('\\', '/', $path), '/data');
    }
    public function unlink($filePaths): bool
    {
        return true;
    }
};

$tester->setParam('fullReset', false);
$threwOnIncDirFail = false;
try {
    $mReset->invoke($tester, $incFailDirFm, $pkgDir);
} catch (\RuntimeException $e) {
    $threwOnIncDirFail = true;
}
$stateClearedOnIncDirFail = !file_exists($statePath);

// Case 2d (W14 Finding 3): Incremental reset ($fullReset = false) where unlink('.../install/config.php') returns false
// MUST throw RuntimeException and clear .qa-install-state.json.
file_put_contents($statePath, json_encode(['lastModifiedTime' => $rawMtime, 'lastBuildToken' => $buildToken]));
$incFailUnlinkFm = new class extends FileManager {
    public function removeInDir(string $path, bool $removeWithDir = false): bool
    {
        return true;
    }
    public function unlink($filePaths): bool
    {
        return false;
    }
};
$threwOnIncUnlinkFail = false;
try {
    $mReset->invoke($tester, $incFailUnlinkFm, $pkgDir);
} catch (\RuntimeException $e) {
    $threwOnIncUnlinkFail = true;
}
$stateClearedOnIncUnlinkFail = !file_exists($statePath);

echo json_encode([
    'threwOnAbort' => $threwOnAbort,
    'stateClearedOnAbort' => $stateClearedOnAbort,
    'skipAfterAbort' => $skipAfterAbort,
    'threwOnFalse' => $threwOnFalse,
    'stateAbsentOnFalse' => $stateAbsentOnFalse,
    'skipAfterFalse' => $skipAfterFalse,
    'abortConfigNotCreated' => $abortConfigNotCreated,
    'threwOnIncDirFail' => $threwOnIncDirFail,
    'stateClearedOnIncDirFail' => $stateClearedOnIncDirFail,
    'threwOnIncUnlinkFail' => $threwOnIncUnlinkFail,
    'stateClearedOnIncUnlinkFail' => $stateClearedOnIncUnlinkFail,
]);
'@

        # Case 6 (W14 Finding 6): Real Windows robocopy failure WITHOUT disable_functions MUST fall back to FileManager
        # (never POSIX rm -rf / cp -r), clear .qa-install-state.json, and throw RuntimeException when FileManager copy fails.
        $probeWinFallback31 = Join-Path $t31Dir 'probe-win-fallback.php'
        $tmpInstallWin31 = Join-Path $t31Dir 'install-win-fallback'
        $probeWinFallbackPhp = @'
<?php
declare(strict_types=1);

$repoRoot = $argv[1];
$missingPkgDir = $argv[2];
$installWin = $argv[3];
$winCfgPath = $argv[4];

chdir($repoRoot);
require $repoRoot . '/vendor/autoload.php';

use Espo\Core\Utils\File\Manager as FileManager;
use tests\integration\Core\Tester;

putenv('TEST_DATABASE_NAME=espocrm_qa_t31_winfb');
putenv('TEST_DATABASE_PASSWORD=super-secret-winfb');
putenv('TEST_CONFIG_PATH=' . $winCfgPath);
putenv('TEST_INSTALL_PATH=build/qa-t31-winfb-virtual');

$refClass = new ReflectionClass(Tester::class);
$propInstall = $refClass->getProperty('installPath');
$mReset = $refClass->getMethod('reset');

$tester = new Tester(['className' => 'tests\\integration\\Espo\\QaT31WinFallbackTest']);
$propInstall->setValue($tester, $installWin);

mkdir($installWin, 0777, true);
$statePath = rtrim($installWin, "/\\") . '/.qa-install-state.json';
file_put_contents($statePath, json_encode(['lastModifiedTime' => 12345, 'lastBuildToken' => 'stale']));

$recorder = new stdClass();
$recorder->removeCalled = false;
$recorder->copyCalled = false;

$fallbackFm = new class($recorder) extends FileManager {
    public function __construct(private stdClass $recorder) {}
    public function removeInDir(string $path, bool $removeWithDir = false): bool
    {
        $this->recorder->removeCalled = true;
        return true;
    }
    public function copy(
        string $sourcePath,
        string $destPath,
        bool $recursively = false,
        ?array $fileList = null,
        bool $copyOnlyFiles = false
    ): bool {
        $this->recorder->copyCalled = true;
        return false;
    }
};

$tester->setParam('fullReset', true);
$threw = false;
try {
    // Nonexistent source forces real Windows robocopy.exe exit code 16 -> false (NO disable_functions!).
    $mReset->invoke($tester, $fallbackFm, $missingPkgDir);
} catch (\RuntimeException $e) {
    $threw = true;
}

echo json_encode([
    'isWindows' => DIRECTORY_SEPARATOR === '\\',
    'fmRemoveCalled' => $recorder->removeCalled,
    'fmCopyCalled' => $recorder->copyCalled,
    'threw' => $threw,
    'stateCleared' => !file_exists($statePath),
]);
'@

        [System.IO.File]::WriteAllText($probeMain31, $probeMainPhp, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText($probeAbort31, $probeAbortPhp, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText($probeWinFallback31, $probeWinFallbackPhp, [System.Text.UTF8Encoding]::new($false))

        $prevNative31 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $rawMain31 = (@(& $toolchain.PhpBin $probeMain31 $repoRoot $tmpPkg31 $tmpInstallA31 $tmpInstallB31 $tmpConfigEnv31 $tmpSharedConfig31 2>&1) -join "`n").Trim()
            $codeMain31 = $LASTEXITCODE
            $rawAbort31 = (@(& $toolchain.PhpBin -d 'disable_functions=proc_open,shell_exec' $probeAbort31 $repoRoot $tmpPkg31 $tmpInstallAbort31 (Join-Path $t31Dir 'abort-config.php') 2>&1) -join "`n").Trim()
            $codeAbort31 = $LASTEXITCODE
            $missingPkg31 = Join-Path $t31Dir 'nonexistent-source-pkg'
            $rawWin31 = (@(& $toolchain.PhpBin $probeWinFallback31 $repoRoot $missingPkg31 $tmpInstallWin31 (Join-Path $t31Dir 'winfb-config.php') 2>&1) -join "`n").Trim()
            $codeWin31 = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative31
        }

        if ($codeMain31 -ne 0) { throw "probe-main failed (exit=$codeMain31): $rawMain31" }
        if ($codeAbort31 -ne 0) { throw "probe-abort failed (exit=$codeAbort31): $rawAbort31" }
        if ($codeWin31 -ne 0) { throw "probe-win-fallback failed (exit=$codeWin31): $rawWin31" }

        $sM = $rawMain31.IndexOf('{'); $eM = $rawMain31.LastIndexOf('}')
        $resMain = $rawMain31.Substring($sM, $eM - $sM + 1) | ConvertFrom-Json
        $sA = $rawAbort31.IndexOf('{'); $eA = $rawAbort31.LastIndexOf('}')
        $resAbort = $rawAbort31.Substring($sA, $eA - $sA + 1) | ConvertFrom-Json
        $sW = $rawWin31.IndexOf('{'); $eW = $rawWin31.LastIndexOf('}')
        $resWin = $rawWin31.Substring($sW, $eW - $sW + 1) | ConvertFrom-Json

        $part1Ok = [bool]$resMain.envPasswordLoaded -and [bool]$resMain.configNotCreated -and [bool]$resMain.noSecretLeaked `
            -and [bool]$resMain.stateFileCreated -and [bool]$resMain.stateNoSecret -and [bool]$resMain.skipAAfterReset -and [bool]$resMain.sigZeroConfigDep
        $part2Ok = [bool]$resAbort.threwOnAbort -and [bool]$resAbort.stateClearedOnAbort -and (-not [bool]$resAbort.skipAfterAbort) `
            -and [bool]$resAbort.threwOnFalse -and [bool]$resAbort.stateAbsentOnFalse -and (-not [bool]$resAbort.skipAfterFalse) `
            -and [bool]$resAbort.abortConfigNotCreated -and [bool]$resMain.orderCheckOk
        $part3Ok = [bool]$resMain.skipAShared -and (-not [bool]$resMain.skipBMissingState) -and (-not [bool]$resMain.skipBStaleState) `
            -and (-not [bool]$resMain.skipBCorruptState) -and [bool]$resMain.sharedCfgUntouched
        $part4Ok = [bool]$resMain.terminateNoConfigLeak -and [bool]$resMain.terminateClearedState `
            -and (-not [bool]$resMain.skipAAfterTerminate) -and [bool]$resMain.skipAFreshAgain
        $part5Ok = [bool]$resAbort.threwOnIncDirFail -and [bool]$resAbort.stateClearedOnIncDirFail `
            -and [bool]$resAbort.threwOnIncUnlinkFail -and [bool]$resAbort.stateClearedOnIncUnlinkFail
        $part6Ok = [bool]$resWin.threw -and [bool]$resWin.stateCleared -and ((-not [bool]$resWin.isWindows) -or ([bool]$resWin.fmRemoveCalled -and [bool]$resWin.fmCopyCalled))

        $ok = $part1Ok -and $part2Ok -and $part3Ok -and $part4Ok -and $part5Ok -and $part6Ok
        Add-HarnessTestResult `
            -Id 'T31-W13-1' `
            -Name 'Tester.php zero config.php leak, post-copy/incremental fail-safe, per-install state & Windows robocopy fallback' `
            -Passed $ok `
            -Detail "noCfgLeak=$part1Ok, postCopyFailSafe=$part2Ok, perInstallScope=$part3Ok, terminateOk=$part4Ok, incFailSafe=$part5Ok(dir=$($resAbort.threwOnIncDirFail)/$($resAbort.stateClearedOnIncDirFail),unlink=$($resAbort.threwOnIncUnlinkFail)/$($resAbort.stateClearedOnIncUnlinkFail)), winFallback=$part6Ok(fm=$($resWin.fmRemoveCalled)/$($resWin.fmCopyCalled),threw=$($resWin.threw),stateClr=$($resWin.stateCleared))"
    }
    finally {
        Remove-Item -LiteralPath $t31Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T31-W13-1' -Name 'Tester.php zero config.php leak, post-copy/incremental fail-safe, per-install state & Windows robocopy fallback' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T32 (W14-1/W15/W16): check-env.php validates PHP TLS CA bundle (openssl.cafile / curl.cainfo / SSL_CERT_FILE / SSL_CERT_DIR / default_cert_dir)
# ---------------------------------------------------------------------------
try {
    $checkEnvPhp = Join-Path $PSScriptRoot 'check-env.php'
    $prevSslCertFile = [Environment]::GetEnvironmentVariable('SSL_CERT_FILE', 'Process')
    $prevSslCertDir = [Environment]::GetEnvironmentVariable('SSL_CERT_DIR', 'Process')
    $prevNative32 = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        Remove-Item Env:SSL_CERT_FILE -ErrorAction SilentlyContinue
        Remove-Item Env:SSL_CERT_DIR -ErrorAction SilentlyContinue

        # Probe whether this host ships a valid compiled OpenSSL default CA file/dir so Case A is host-agnostic
        # Mirrors check-env.php's OpenSSL X509_LOOKUP_hash_dir (<8-hex>.0 + matching subject hash) rule verbatim.
        $hostDefaultCaProbeCode = @'
$hasValid = false;
if (extension_loaded('openssl') && function_exists('openssl_get_cert_locations')) {
    $loc = openssl_get_cert_locations();
    $f = is_string($loc['default_cert_file'] ?? null) ? $loc['default_cert_file'] : '';
    if ($f !== '' && is_file($f) && is_readable($f) && @filesize($f) > 0) {
        $raw = (string) @file_get_contents($f);
        if (preg_match('/-----BEGIN CERTIFICATE-----[\s\S]+?-----END CERTIFICATE-----/', $raw, $m) && @openssl_x509_read($m[0]) !== false) {
            $hasValid = true;
        }
    }
    $d = is_string($loc['default_cert_dir'] ?? null) ? $loc['default_cert_dir'] : '';
    if (!$hasValid && $d !== '' && is_dir($d) && is_readable($d)) {
        $hasOpenSslParse = function_exists('openssl_x509_parse');
        $hashPattern = PHP_OS_FAMILY === 'Windows' ? '/^([0-9a-f]{8})\.0$/i' : '/^([0-9a-f]{8})\.0$/';
        foreach ((@scandir($d) ?: []) as $e) {
            if ($e === '.' || $e === '..') continue;
            if (!preg_match($hashPattern, $e, $hm)) continue;
            $p = $d . DIRECTORY_SEPARATOR . $e;
            if (!is_file($p) || !is_readable($p) || @filesize($p) <= 0) continue;
            $raw = (string) @file_get_contents($p);
            if (!preg_match_all('/-----BEGIN CERTIFICATE-----[\s\S]+?-----END CERTIFICATE-----/', $raw, $cms)) continue;
            $validPem = false;
            foreach ($cms[0] as $pemBlock) {
                if (@openssl_x509_read($pemBlock) === false) continue;
                if ($hasOpenSslParse) {
                    $parsed = @openssl_x509_parse($pemBlock);
                    $subjectHash = is_array($parsed) && is_string($parsed['hash'] ?? null) ? $parsed['hash'] : '';
                    if ($subjectHash === '' || strtolower($subjectHash) !== strtolower($hm[1])) continue;
                }
                $validPem = true;
                break;
            }
            if ($validPem) {
                $hasValid = true;
                break;
            }
        }
    }
}
echo $hasValid ? '1' : '0';
'@
        $hostHasDefaultCa = ((@(& $toolchain.PhpBin -r $hostDefaultCaProbeCode 2>$null) -join '').Trim() -eq '1')

        # Case A: Both openssl.cafile and curl.cainfo empty -> FAIL with cacert.pem remediation on hosts without system CA, or PASS with default=/default_dir= on hosts with valid system CA
        $rawMissing = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
        $codeMissing = $LASTEXITCODE
        $objMissing = $rawMissing.Substring($rawMissing.IndexOf('{')) | ConvertFrom-Json
        $caCheckMissing = @($objMissing.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
        $missingFails = if ($hostHasDefaultCa) {
            ($codeMissing -eq 0) -and ($null -ne $caCheckMissing) -and ($caCheckMissing.status -eq 'PASS') -and ($caCheckMissing.value -match 'default(_dir)?=')
        } else {
            ($codeMissing -ne 0) -and ($null -ne $caCheckMissing) -and ($caCheckMissing.status -eq 'FAIL') `
                -and ($caCheckMissing.remediation -match 'cacert\.pem') -and ($caCheckMissing.remediation -match 'openssl\.cafile')
        }

        # Case B: Nonexistent openssl.cafile -> MUST FAIL
        $rawBadOpenSsl = (@(& $toolchain.PhpBin -d 'openssl.cafile=D:/nonexistent-qa-ca-t32/cacert.pem' $checkEnvPhp --json 2>&1) -join "`n").Trim()
        $codeBadOpenSsl = $LASTEXITCODE
        $objBadOpenSsl = $rawBadOpenSsl.Substring($rawBadOpenSsl.IndexOf('{')) | ConvertFrom-Json
        $caCheckBadOpenSsl = @($objBadOpenSsl.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
        $badOpenSslFails = ($codeBadOpenSsl -ne 0) -and ($null -ne $caCheckBadOpenSsl) -and ($caCheckBadOpenSsl.status -eq 'FAIL')

        # Case C: Nonexistent curl.cainfo -> MUST FAIL
        $rawBadCurl = (@(& $toolchain.PhpBin -d 'curl.cainfo=D:/nonexistent-qa-ca-t32/cacert.pem' $checkEnvPhp --json 2>&1) -join "`n").Trim()
        $codeBadCurl = $LASTEXITCODE
        $objBadCurl = $rawBadCurl.Substring($rawBadCurl.IndexOf('{')) | ConvertFrom-Json
        $caCheckBadCurl = @($objBadCurl.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
        $badCurlFails = ($codeBadCurl -ne 0) -and ($null -ne $caCheckBadCurl) -and ($caCheckBadCurl.status -eq 'FAIL')

        # Case C2: Nonexistent SSL_CERT_FILE -> MUST FAIL
        $env:SSL_CERT_FILE = 'D:/nonexistent-qa-ca-t32/env-cacert.pem'
        $rawBadEnvCa = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
        $codeBadEnvCa = $LASTEXITCODE
        $objBadEnvCa = $rawBadEnvCa.Substring($rawBadEnvCa.IndexOf('{')) | ConvertFrom-Json
        $caCheckBadEnvCa = @($objBadEnvCa.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
        $badEnvCaFails = ($codeBadEnvCa -ne 0) -and ($null -ne $caCheckBadEnvCa) -and ($caCheckBadEnvCa.status -eq 'FAIL')

        # Cases C0a/C0b/C0c (W15 Finding 4): 0-byte, non-PEM HTML page, and corrupt fake PEM MUST ALL FAIL!
        $t32TmpDir = Join-Path $tmpRoot ("qa-harness-t32-" + [guid]::NewGuid().ToString('N'))
        New-Item -ItemType Directory -Path $t32TmpDir -Force | Out-Null
        $emptyCaFails = $false
        $htmlCaFails = $false
        $corruptPemFails = $false
        $goodEnvCaPasses = $false
        try {
            $emptyCaPath = Join-Path $t32TmpDir 'empty.pem'
            [System.IO.File]::WriteAllBytes($emptyCaPath, [byte[]]@())
            Remove-Item Env:SSL_CERT_FILE -ErrorAction SilentlyContinue
            $rawEmptyCa = (@(& $toolchain.PhpBin -d "openssl.cafile=$emptyCaPath" -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeEmptyCa = $LASTEXITCODE
            $objEmptyCa = $rawEmptyCa.Substring($rawEmptyCa.IndexOf('{')) | ConvertFrom-Json
            $chkEmptyCa = @($objEmptyCa.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $emptyCaFails = ($codeEmptyCa -ne 0) -and ($null -ne $chkEmptyCa) -and ($chkEmptyCa.status -eq 'FAIL')

            $htmlCaPath = Join-Path $t32TmpDir 'error.html'
            [System.IO.File]::WriteAllText($htmlCaPath, "<!DOCTYPE html><html><body>404 Not Found</body></html>`n", [System.Text.UTF8Encoding]::new($false))
            # Keep default valid openssl.cafile so Case C0b isolates curl.cainfo rejection specifically
            $rawHtmlCa = (@(& $toolchain.PhpBin -d "curl.cainfo=$htmlCaPath" $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeHtmlCa = $LASTEXITCODE
            $objHtmlCa = $rawHtmlCa.Substring($rawHtmlCa.IndexOf('{')) | ConvertFrom-Json
            $chkHtmlCa = @($objHtmlCa.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $htmlCaFails = ($codeHtmlCa -ne 0) -and ($null -ne $chkHtmlCa) -and ($chkHtmlCa.status -eq 'FAIL') -and ($chkHtmlCa.value -match 'curl\.cainfo=')

            $corruptPemPath = Join-Path $t32TmpDir 'corrupt.pem'
            [System.IO.File]::WriteAllText($corruptPemPath, "-----BEGIN CERTIFICATE-----`nMIIB`n-----END CERTIFICATE-----`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_FILE = $corruptPemPath
            $rawCorruptCa = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeCorruptCa = $LASTEXITCODE
            $objCorruptCa = $rawCorruptCa.Substring($rawCorruptCa.IndexOf('{')) | ConvertFrom-Json
            $chkCorruptCa = @($objCorruptCa.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $corruptPemFails = ($codeCorruptCa -ne 0) -and ($null -ne $chkCorruptCa) -and ($chkCorruptCa.status -eq 'FAIL')

            # Case C3: Valid parseable X.509 PEM certificate via SSL_CERT_FILE with empty php.ini directives -> MUST PASS
            $validPemPath = Join-Path $t32TmpDir 'valid-x509.pem'
            $extractCode = @'
$candidates = [
    trim((string) ini_get('openssl.cafile')),
    trim((string) ini_get('curl.cainfo')),
    trim((string) ($argv[1] ?? '')),
    (string) (openssl_get_cert_locations()['default_cert_file'] ?? ''),
];
foreach ($candidates as $c) {
    if ($c !== '' && is_file($c) && is_readable($c)) {
        $raw = (string) file_get_contents($c);
        if (preg_match('/-----BEGIN CERTIFICATE-----[\s\S]+?-----END CERTIFICATE-----/', $raw, $m)) {
            if (@openssl_x509_read($m[0]) !== false) {
                echo $m[0] . "\n";
                exit(0);
            }
        }
    }
}
exit(1);
'@
            $prevCaArg = if ($null -ne $prevSslCertFile) { $prevSslCertFile } else { '' }
            $realCertPem = (@(& $toolchain.PhpBin -r $extractCode -- $prevCaArg 2>&1) -join "`n").Trim()
            if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($realCertPem)) {
                throw 'Could not extract a real parseable X.509 PEM certificate from local PHP TLS CA bundle for T32 Case C3.'
            }
            [System.IO.File]::WriteAllText($validPemPath, "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_FILE = $validPemPath
            $rawGoodEnvCa = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeGoodEnvCa = $LASTEXITCODE
            $objGoodEnvCa = $rawGoodEnvCa.Substring($rawGoodEnvCa.IndexOf('{')) | ConvertFrom-Json
            $caCheckGoodEnvCa = @($objGoodEnvCa.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $goodEnvCaPasses = ($codeGoodEnvCa -eq 0) -and ($null -ne $caCheckGoodEnvCa) -and ($caCheckGoodEnvCa.status -eq 'PASS') `
                -and ($caCheckGoodEnvCa.value -match 'SSL_CERT_FILE=')

            # Cases C4 & C5 (W16 Finding 4): CA directory validation (SSL_CERT_DIR / default_cert_dir)
            # C4: Directory containing only non-PEM README.txt & 0-byte empty.pem MUST FAIL!
            Remove-Item Env:SSL_CERT_FILE -ErrorAction SilentlyContinue
            $badCaDir = Join-Path $t32TmpDir 'ca-dir-nonpem'
            New-Item -ItemType Directory -Path $badCaDir -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $badCaDir 'README.txt'), "not a certificate`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllBytes((Join-Path $badCaDir 'empty.pem'), [byte[]]@())
            $env:SSL_CERT_DIR = $badCaDir
            $rawBadCaDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeBadCaDir = $LASTEXITCODE
            $objBadCaDir = $rawBadCaDir.Substring($rawBadCaDir.IndexOf('{')) | ConvertFrom-Json
            $chkBadCaDir = @($objBadCaDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $badCaDirFails = ($codeBadCaDir -ne 0) -and ($null -ne $chkBadCaDir) -and ($chkBadCaDir.status -eq 'FAIL') -and ($chkBadCaDir.value -match 'SSL_CERT_DIR=')

            # C4b: Directory containing ONLY a nested subdirectory with a valid PEM MUST FAIL (OpenSSL cert_dir is non-recursive)
            $subOnlyCaDir = Join-Path $t32TmpDir 'ca-dir-subonly'
            $nestedSubCaDir = Join-Path $subOnlyCaDir 'nested'
            New-Item -ItemType Directory -Path $nestedSubCaDir -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $nestedSubCaDir 'nested.pem'), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_DIR = $subOnlyCaDir
            $rawSubOnlyCaDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeSubOnlyCaDir = $LASTEXITCODE
            $objSubOnlyCaDir = $rawSubOnlyCaDir.Substring($rawSubOnlyCaDir.IndexOf('{')) | ConvertFrom-Json
            $chkSubOnlyCaDir = @($objSubOnlyCaDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $subOnlyCaDirFails = ($codeSubOnlyCaDir -ne 0) -and ($null -ne $chkSubOnlyCaDir) -and ($chkSubOnlyCaDir.status -eq 'FAIL')

            # C4c (W17 Finding 1): Unhashed PEM filename (root.pem) in SSL_CERT_DIR MUST FAIL (OpenSSL X509_LOOKUP_hash_dir ignores arbitrary filenames!)
            $unhashedCaDir = Join-Path $t32TmpDir 'ca-dir-unhashed'
            New-Item -ItemType Directory -Path $unhashedCaDir -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $unhashedCaDir 'root.pem'), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_DIR = $unhashedCaDir
            $rawUnhashedDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeUnhashedDir = $LASTEXITCODE
            $objUnhashedDir = $rawUnhashedDir.Substring($rawUnhashedDir.IndexOf('{')) | ConvertFrom-Json
            $chkUnhashedDir = @($objUnhashedDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $unhashedCaDirFails = ($codeUnhashedDir -ne 0) -and ($null -ne $chkUnhashedDir) -and ($chkUnhashedDir.status -eq 'FAIL')

            # Compute real 8-hex OpenSSL subject hash + extract a second distinct-hash cert for multi-cert <hash>.0 testing
            $certHash32 = ((@(& $toolchain.PhpBin -r '$p = openssl_x509_parse(file_get_contents($argv[1])); echo (string)($p["hash"] ?? "");' -- $validPemPath 2>&1) -join '').Trim())
            if ($certHash32 -notmatch '^[0-9a-f]{8}$') {
                throw "Failed to compute 8-hex OpenSSL subject hash for T32 valid PEM (got '$certHash32')."
            }
            $wrongHash32 = if ($certHash32 -ieq 'deadbeef') { 'cafebabe' } else { 'deadbeef' }

            # C4d (W17 Finding 1): Wrong subject-hash filename (<wrongHash>.0) MUST FAIL!
            $wrongHashCaDir = Join-Path $t32TmpDir 'ca-dir-wronghash'
            New-Item -ItemType Directory -Path $wrongHashCaDir -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $wrongHashCaDir "$wrongHash32.0"), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_DIR = $wrongHashCaDir
            $rawWrongHashDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeWrongHashDir = $LASTEXITCODE
            $objWrongHashDir = $rawWrongHashDir.Substring($rawWrongHashDir.IndexOf('{')) | ConvertFrom-Json
            $chkWrongHashDir = @($objWrongHashDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $wrongHashCaDirFails = ($codeWrongHashDir -ne 0) -and ($null -ne $chkWrongHashDir) -and ($chkWrongHashDir.status -eq 'FAIL')

            # C4e (W17 R2 Blocker 1): Non-zero index (<hash>.1 without .0) and zero-padded (<hash>.00) MUST FAIL (OpenSSL by_dir.c stops when .0 is missing!)
            $dotOneOnlyCaDir = Join-Path $t32TmpDir 'ca-dir-dotone-only'
            New-Item -ItemType Directory -Path $dotOneOnlyCaDir -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $dotOneOnlyCaDir "$certHash32.1"), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $dotOneOnlyCaDir "$certHash32.00"), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_DIR = $dotOneOnlyCaDir
            $rawDotOneDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeDotOneDir = $LASTEXITCODE
            $objDotOneDir = $rawDotOneDir.Substring($rawDotOneDir.IndexOf('{')) | ConvertFrom-Json
            $chkDotOneDir = @($objDotOneDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $dotOneOnlyDirFails = ($codeDotOneDir -ne 0) -and ($null -ne $chkDotOneDir) -and ($chkDotOneDir.status -eq 'FAIL')

            # C5: Directory containing a real OpenSSL subject-hashed X.509 PEM (<8-hex>.0) verified by openssl_x509_checkpurpose MUST PASS!
            $goodCaDir = Join-Path $t32TmpDir 'ca-dir-valid'
            $goodCaDir2 = Join-Path $t32TmpDir 'ca-dir-valid-2'
            New-Item -ItemType Directory -Path $goodCaDir, $goodCaDir2 -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $goodCaDir "$certHash32.0"), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $goodCaDir2 "$certHash32.0"), "$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $checkPurposeRealOk = ((@(& $toolchain.PhpBin -r 'echo openssl_x509_checkpurpose(file_get_contents($argv[1]), X509_PURPOSE_ANY, [$argv[2]]) === true ? "1" : "0";' -- $validPemPath $goodCaDir 2>$null) -join '').Trim() -eq '1')
            $env:SSL_CERT_DIR = $goodCaDir
            $rawGoodCaDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeGoodCaDir = $LASTEXITCODE
            $objGoodCaDir = $rawGoodCaDir.Substring($rawGoodCaDir.IndexOf('{')) | ConvertFrom-Json
            $chkGoodCaDir = @($objGoodCaDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $goodCaDirPasses = $checkPurposeRealOk -and ($codeGoodCaDir -eq 0) -and ($null -ne $chkGoodCaDir) -and ($chkGoodCaDir.status -eq 'PASS') -and ($chkGoodCaDir.value -match 'SSL_CERT_DIR=')

            # C5c (W17 R2 Blocker 2): Multi-cert <hash>.0 where matching cert is the 2nd PEM block MUST PASS!
            $extractSecondCode = @'
$targetHash = strtolower((string) ($argv[1] ?? ''));
$candidates = [
    trim((string) ini_get('openssl.cafile')),
    trim((string) ini_get('curl.cainfo')),
    trim((string) ($argv[2] ?? '')),
    (string) (openssl_get_cert_locations()['default_cert_file'] ?? ''),
];
foreach ($candidates as $c) {
    if ($c !== '' && is_file($c) && is_readable($c)) {
        $raw = (string) file_get_contents($c);
        if (preg_match_all('/-----BEGIN CERTIFICATE-----[\s\S]+?-----END CERTIFICATE-----/', $raw, $ms)) {
            foreach ($ms[0] as $pem) {
                $p = @openssl_x509_parse($pem);
                $h = is_array($p) && is_string($p['hash'] ?? null) ? strtolower($p['hash']) : '';
                if ($h !== '' && $h !== $targetHash) {
                    echo $pem . "\n";
                    exit(0);
                }
            }
        }
    }
}
exit(1);
'@
            $otherCertPem = (@(& $toolchain.PhpBin -r $extractSecondCode -- $certHash32 $prevCaArg 2>&1) -join "`n").Trim()
            if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($otherCertPem)) {
                throw 'Could not extract a second distinct-hash X.509 PEM certificate for T32 Case C5c.'
            }
            $multiCertCaDir = Join-Path $t32TmpDir 'ca-dir-multicert'
            New-Item -ItemType Directory -Path $multiCertCaDir -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $multiCertCaDir "$certHash32.0"), "$otherCertPem`n$realCertPem`n", [System.Text.UTF8Encoding]::new($false))
            $env:SSL_CERT_DIR = $multiCertCaDir
            $rawMultiCertDir = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeMultiCertDir = $LASTEXITCODE
            $objMultiCertDir = $rawMultiCertDir.Substring($rawMultiCertDir.IndexOf('{')) | ConvertFrom-Json
            $chkMultiCertDir = @($objMultiCertDir.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $multiCertHashedDirPasses = ($codeMultiCertDir -eq 0) -and ($null -ne $chkMultiCertDir) -and ($chkMultiCertDir.status -eq 'PASS')

            # C5b: PATH_SEPARATOR multi-directory SSL_CERT_DIR (both valid hashed -> PASS; mixed valid+invalid -> FAIL)
            $pathSep32 = [System.IO.Path]::PathSeparator
            $env:SSL_CERT_DIR = "$goodCaDir$pathSep32$goodCaDir2"
            $rawMultiGood = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeMultiGood = $LASTEXITCODE
            $objMultiGood = $rawMultiGood.Substring($rawMultiGood.IndexOf('{')) | ConvertFrom-Json
            $chkMultiGood = @($objMultiGood.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $multiGoodDirPasses = ($codeMultiGood -eq 0) -and ($null -ne $chkMultiGood) -and ($chkMultiGood.status -eq 'PASS')

            $env:SSL_CERT_DIR = "$goodCaDir$pathSep32$badCaDir"
            $rawMultiBad = (@(& $toolchain.PhpBin -d 'openssl.cafile=' -d 'curl.cainfo=' $checkEnvPhp --json 2>&1) -join "`n").Trim()
            $codeMultiBad = $LASTEXITCODE
            $objMultiBad = $rawMultiBad.Substring($rawMultiBad.IndexOf('{')) | ConvertFrom-Json
            $chkMultiBad = @($objMultiBad.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
            $multiBadDirFails = ($codeMultiBad -ne 0) -and ($null -ne $chkMultiBad) -and ($chkMultiBad.status -eq 'FAIL')
            Remove-Item Env:SSL_CERT_DIR -ErrorAction SilentlyContinue

            # Verify check-env.php also uses the shared PEM-dir validator for default_cert_dir (not mere non-emptiness)
            $cePhpSrc32 = Get-Content -LiteralPath $checkEnvPhp -Raw -Encoding UTF8
            $defaultDirValidatesPem = ($cePhpSrc32 -match '\$validatePemCaBundleDir\(\$defaultCaDir\)') -and ($cePhpSrc32 -notmatch 'count\(array_diff\(\$dirEntries')

            # W22-2: Verify T32's own $hostDefaultCaProbeCode matches check-env.php's OpenSSL <8-hex>.0 + subject-hash rules
            # by running it with an explicit default_cert_dir override against unhashed, wrong-hash, .1-only, and valid dirs.
            $probeDirCode32 = $hostDefaultCaProbeCode.Replace(
                '$loc = openssl_get_cert_locations();',
                '$loc = ["default_cert_file" => "", "default_cert_dir" => (string) ($argv[1] ?? "")];'
            )
            $probeRejUnhashed = ((@(& $toolchain.PhpBin -r $probeDirCode32 -- $unhashedCaDir 2>$null) -join '').Trim() -eq '0')
            $probeRejWrongHash = ((@(& $toolchain.PhpBin -r $probeDirCode32 -- $wrongHashCaDir 2>$null) -join '').Trim() -eq '0')
            $probeRejDotOne = ((@(& $toolchain.PhpBin -r $probeDirCode32 -- $dotOneOnlyCaDir 2>$null) -join '').Trim() -eq '0')
            $probeAccValid = ((@(& $toolchain.PhpBin -r $probeDirCode32 -- $goodCaDir 2>$null) -join '').Trim() -eq '1')
            $probeAccMulti = ((@(& $toolchain.PhpBin -r $probeDirCode32 -- $multiCertCaDir 2>$null) -join '').Trim() -eq '1')
            $hostProbeParityOk = $probeRejUnhashed -and $probeRejWrongHash -and $probeRejDotOne -and $probeAccValid -and $probeAccMulti
        }
        finally {
            Remove-Item -LiteralPath $t32TmpDir -Recurse -Force -ErrorAction SilentlyContinue
        }

        # Restore original SSL_CERT_FILE & SSL_CERT_DIR BEFORE running Case D so hosts configured via env pass faithfully.
        if ($null -eq $prevSslCertFile) {
            Remove-Item Env:SSL_CERT_FILE -ErrorAction SilentlyContinue
        }
        else {
            $env:SSL_CERT_FILE = $prevSslCertFile
        }
        if ($null -eq $prevSslCertDir) {
            Remove-Item Env:SSL_CERT_DIR -ErrorAction SilentlyContinue
        }
        else {
            $env:SSL_CERT_DIR = $prevSslCertDir
        }

        # Case D: Default local PHP configuration -> MUST PASS
        $rawDefault = (@(& $toolchain.PhpBin $checkEnvPhp --json 2>&1) -join "`n").Trim()
        $codeDefault = $LASTEXITCODE
        $objDefault = $rawDefault.Substring($rawDefault.IndexOf('{')) | ConvertFrom-Json
        $caCheckDefault = @($objDefault.checks | Where-Object { $_.name -eq 'PHP TLS CA Bundle' }) | Select-Object -First 1
        $defaultPasses = ($codeDefault -eq 0) -and ($null -ne $caCheckDefault) -and ($caCheckDefault.status -eq 'PASS')

        $ok = $missingFails -and $badOpenSslFails -and $badCurlFails -and $badEnvCaFails -and $emptyCaFails -and $htmlCaFails -and $corruptPemFails -and $goodEnvCaPasses -and $badCaDirFails -and $subOnlyCaDirFails -and $unhashedCaDirFails -and $wrongHashCaDirFails -and $dotOneOnlyDirFails -and $goodCaDirPasses -and $multiCertHashedDirPasses -and $multiGoodDirPasses -and $multiBadDirFails -and $defaultDirValidatesPem -and $hostProbeParityOk -and $defaultPasses
        Add-HarnessTestResult `
            -Id 'T32-W14-1' `
            -Name 'check-env.php validates PHP TLS CA bundle (missing, broken, 0-byte, non-PEM, corrupt PEM, unhashed/wrong-hash/dot1-only/sub-only/multi dir, valid & multi-cert hashed X.509 dir, hostProbeParity & default)' `
            -Passed $ok `
            -Detail "caseA(hostHasDef=$hostHasDefaultCa,ok=$missingFails), badOpenSsl=$badOpenSslFails, badCurl=$badCurlFails, badEnv=$badEnvCaFails, contentReject(empty=$emptyCaFails,html=$htmlCaFails,corruptPem=$corruptPemFails), validX509Env=$goodEnvCaPasses, caDir(badFail=$badCaDirFails,subOnlyFail=$subOnlyCaDirFails,unhashedFail=$unhashedCaDirFails,wrongHashFail=$wrongHashCaDirFails,dotOneFail=$dotOneOnlyDirFails,goodHashedPass=$goodCaDirPasses,multiCertPass=$multiCertHashedDirPasses,multiGood=$multiGoodDirPasses,multiBadFail=$multiBadDirFails,defUsesPem=$defaultDirValidatesPem,hostProbeParity=$hostProbeParityOk[unh=$probeRejUnhashed,wh=$probeRejWrongHash,d1=$probeRejDotOne,ok=$probeAccValid,mc=$probeAccMulti]), defaultPasses=$defaultPasses"
    }
    finally {
        if ($null -eq $prevSslCertFile) {
            Remove-Item Env:SSL_CERT_FILE -ErrorAction SilentlyContinue
        }
        else {
            $env:SSL_CERT_FILE = $prevSslCertFile
        }
        if ($null -eq $prevSslCertDir) {
            Remove-Item Env:SSL_CERT_DIR -ErrorAction SilentlyContinue
        }
        else {
            $env:SSL_CERT_DIR = $prevSslCertDir
        }
        $PSNativeCommandUseErrorActionPreference = $prevNative32
    }
}
catch {
    Add-HarnessTestResult -Id 'T32-W14-1' -Name 'check-env.php validates PHP TLS CA bundle (missing, broken, 0-byte, non-PEM, corrupt PEM, valid X.509 PEM & default)' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T33 (W15-1): verify-change.ps1 Check-3 discovers & exports branch-only TargetRef integration tests
# ---------------------------------------------------------------------------
try {
    $vcPath33 = Join-Path $PSScriptRoot 'verify-change.ps1'
    $fnResolve33 = Get-AstFunctionDefinition -ScriptPath $vcPath33 -FunctionName 'Resolve-VcImpactMapping'
    $fnSelect33 = Get-AstFunctionDefinition -ScriptPath $vcPath33 -FunctionName 'Select-VcCheck3IntegrationFiles'
    if ($null -eq $fnResolve33 -or $null -eq $fnSelect33) {
        throw 'Required verify-change.ps1 Check-3 functions not found.'
    }
    Invoke-Expression $fnResolve33.Extent.Text
    Invoke-Expression $fnSelect33.Extent.Text

    $branchOnlyPaths = @(
        'tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php',
        'tests/integration/Espo/User/PreferencesTest.php',
        'tests/integration/Espo/Tools/Pdf/PdfAclHardeningTest.php',
        'tests/integration/Espo/Modules/Crm/MassEmailAndFollowersAclTest.php',
        'tests/integration/Espo/BrandNewModule/BrandNewTest.php'
    )
    $imp33 = Resolve-VcImpactMapping `
        -ChangedAppFiles @(
            'application/Espo/Tools/UserSecurity/Service.php',
            'application/Espo/Tools/App/PreferencesService.php',
            'application/Espo/Tools/Pdf/Service.php',
            'application/Espo/Modules/Crm/Tools/MassEmail/SendingProcessor.php'
        ) `
        -ChangedTestFiles @() `
        -ExtraModuleNames @() `
        -RepoRootPath $repoRoot `
        -TargetIntegrationRelPaths $branchOnlyPaths

    $mappedRel33 = @($imp33.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
    $foundUserSec = $mappedRel33 -contains 'tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php'
    $foundPrefs = $mappedRel33 -contains 'tests/integration/Espo/User/PreferencesTest.php'
    $foundPdf = $mappedRel33 -contains 'tests/integration/Espo/Tools/Pdf/PdfAclHardeningTest.php'
    $foundMassEmail = $mappedRel33 -contains 'tests/integration/Espo/Modules/Crm/MassEmailAndFollowersAclTest.php'
    $excludedUnrelated = $mappedRel33 -notcontains 'tests/integration/Espo/BrandNewModule/BrandNewTest.php'
    $targetOnlyPropOk = ($imp33.TargetOnlyRelPaths -contains 'tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php') `
        -and ($imp33.TargetOnlyRelPaths -contains 'tests/integration/Espo/User/PreferencesTest.php') `
        -and ($imp33.TargetOnlyRelPaths -contains 'tests/integration/Espo/Tools/Pdf/PdfAclHardeningTest.php') `
        -and ($imp33.TargetOnlyRelPaths -contains 'tests/integration/Espo/Modules/Crm/MassEmailAndFollowersAclTest.php') `
        -and ($imp33.TargetOnlyRelPaths -notcontains 'tests/integration/Espo/BrandNewModule/BrandNewTest.php')

    # Pass EMPTY -HeadToTargetModifiedRelPaths so -TargetOnlyRelPaths drives ExportRelPaths unshadowed,
    # and include a duplicate entry in -ImpactFiles to verify deduplication.
    $dupImpact33 = @($imp33.Files) + @((Join-Path $repoRoot 'tests\integration\Espo\UserSecurity\UserSecurityHardeningTest.php'))
    $sel33 = Select-VcCheck3IntegrationFiles `
        -ImpactFiles $dupImpact33 `
        -RepoRootPath $repoRoot `
        -AlreadyRunRelPaths @('tests/integration/Espo/User/PreferencesTest.php') `
        -NeedsTargetOverlay $true `
        -HeadToTargetModifiedRelPaths @() `
        -HeadToTargetDeletedRelPaths @() `
        -TargetOnlyRelPaths @($imp33.TargetOnlyRelPaths)

    $expUserSec = (@($sel33.ExportRelPaths | Where-Object { $_ -eq 'tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php' }).Count -eq 1)
    $expPdf = $sel33.ExportRelPaths -contains 'tests/integration/Espo/Tools/Pdf/PdfAclHardeningTest.php'
    $expMassEmail = $sel33.ExportRelPaths -contains 'tests/integration/Espo/Modules/Crm/MassEmailAndFollowersAclTest.php'
    $alreadyExcluded = ($sel33.ExportRelPaths -notcontains 'tests/integration/Espo/User/PreferencesTest.php') -and ($sel33.LocalFiles -notcontains (Join-Path $repoRoot 'tests\integration\Espo\User\PreferencesTest.php'))
    $notInLocal = ($sel33.LocalFiles -notcontains (Join-Path $repoRoot 'tests\integration\Espo\UserSecurity\UserSecurityHardeningTest.php'))

    # When NeedsTargetOverlay is $false, nonexistent TargetOnlyRelPaths MUST NOT leak into LocalFiles or ExportRelPaths!
    $selNoOverlay33 = Select-VcCheck3IntegrationFiles `
        -ImpactFiles @($imp33.Files) `
        -RepoRootPath $repoRoot `
        -AlreadyRunRelPaths @() `
        -NeedsTargetOverlay $false `
        -HeadToTargetModifiedRelPaths @() `
        -HeadToTargetDeletedRelPaths @() `
        -TargetOnlyRelPaths @($imp33.TargetOnlyRelPaths)
    $noOverlayNoLeak = ($selNoOverlay33.ExportRelPaths.Count -eq 0) `
        -and ($selNoOverlay33.LocalFiles -notcontains (Join-Path $repoRoot 'tests\integration\Espo\UserSecurity\UserSecurityHardeningTest.php')) `
        -and ($selNoOverlay33.LocalFiles -notcontains (Join-Path $repoRoot 'tests\integration\Espo\Tools\Pdf\PdfAclHardeningTest.php'))

    # Verify no $addDirFiles prefix collision: Preferences maps 'User/' but must NOT pull in 'UserSecurity/'!
    $impPrefix33 = Resolve-VcImpactMapping `
        -ChangedAppFiles @('application/Espo/Tools/App/PreferencesService.php') `
        -ChangedTestFiles @() `
        -ExtraModuleNames @() `
        -RepoRootPath $repoRoot `
        -TargetIntegrationRelPaths $branchOnlyPaths
    $prefixRel33 = @($impPrefix33.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
    $noPrefixCollision = ($prefixRel33 -contains 'tests/integration/Espo/User/PreferencesTest.php') `
        -and ($prefixRel33 -notcontains 'tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php')

    # ExtraModules against a branch-only directory (including leading slash normalization) must also succeed
    $impExtra33 = Resolve-VcImpactMapping `
        -ChangedAppFiles @() `
        -ChangedTestFiles @() `
        -ExtraModuleNames @('/BrandNewModule/') `
        -RepoRootPath $repoRoot `
        -TargetIntegrationRelPaths $branchOnlyPaths
    $extraMappedOk = (@($impExtra33.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') }) -contains 'tests/integration/Espo/BrandNewModule/BrandNewTest.php')

    $vcSrc33 = Get-Content -LiteralPath $vcPath33 -Raw -Encoding UTF8
    $wiredLsTree = ($vcSrc33 -match 'ls-tree') -and ($vcSrc33 -match '-TargetIntegrationRelPaths') -and ($vcSrc33 -match '-TargetOnlyRelPaths')

    $ok33 = $foundUserSec -and $foundPrefs -and $foundPdf -and $foundMassEmail -and $excludedUnrelated -and $targetOnlyPropOk `
        -and $expUserSec -and $expPdf -and $expMassEmail -and $alreadyExcluded -and $notInLocal -and $noOverlayNoLeak -and $noPrefixCollision -and $extraMappedOk -and $wiredLsTree
    Add-HarnessTestResult `
        -Id 'T33-W15-1' `
        -Name 'verify-change.ps1 Check-3 discovers & exports branch-only TargetRef integration tests' `
        -Passed $ok33 `
        -Detail "discovered(userSec=$foundUserSec,prefs=$foundPrefs,pdf=$foundPdf,massEmail=$foundMassEmail,noUnrelated=$excludedUnrelated,prop=$targetOnlyPropOk), exportedUnshadowed(userSec=$expUserSec,pdf=$expPdf,massEmail=$expMassEmail,alreadyExcl=$alreadyExcluded,notLocal=$notInLocal), noOverlayLeak=$noOverlayNoLeak, noPrefixColl=$noPrefixCollision, extraBranchDir=$extraMappedOk, wiredLsTree=$wiredLsTree"
}
catch {
    Add-HarnessTestResult -Id 'T33-W15-1' -Name 'verify-change.ps1 Check-3 discovers & exports branch-only TargetRef integration tests' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T34 (W16-1,2): verify-change.ps1 preserves pre-existing config.php on early failure
#                & isolates dirty/untracked tests/integration/ files on TargetRef != HEAD
# ---------------------------------------------------------------------------
try {
    $t34Dir = Join-Path $tmpRoot ("qa-harness-t34-" + [guid]::NewGuid().ToString('N'))
    $fakeRepo34 = Join-Path $t34Dir 'repo'
    New-Item -ItemType Directory -Path $fakeRepo34 -Force | Out-Null
    try {
        $vcPath34 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $cmPath34 = Join-Path $PSScriptRoot 'common.ps1'
        $pwshExe34 = (Get-Process -Id $PID).Path

        # Part A (W16 Finding 1): Real verify-change.ps1 early failure MUST NOT delete pre-existing tests/integration/config.php
        New-Item -ItemType Directory -Path (Join-Path $fakeRepo34 'scripts\qa'), (Join-Path $fakeRepo34 'vendor\bin'), (Join-Path $fakeRepo34 'tests\integration\Espo\Record'), (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression'), (Join-Path $fakeRepo34 'tests\integration\testClasses') -Force | Out-Null
        Copy-Item -LiteralPath $vcPath34 -Destination (Join-Path $fakeRepo34 'scripts\qa\verify-change.ps1') -Force
        Copy-Item -LiteralPath $cmPath34 -Destination (Join-Path $fakeRepo34 'scripts\qa\common.ps1') -Force
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'vendor\bin\phpunit'), "<?php // stub`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\Record\TrackedTest.php'), "<?php // V1`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\Record\DeletedLocallyTest.php'), "<?php // DEL_LOCALLY_V1`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\testClasses\Helper.php'), "<?php // HELPER_V1`n", [System.Text.UTF8Encoding]::new($false))

        $prevTmpRoot34 = [Environment]::GetEnvironmentVariable('ESPO_QA_TMP_ROOT', 'Process')
        $prevNative34 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $env:ESPO_QA_TMP_ROOT = (Join-Path $t34Dir 'tmp')
            $null = & git -C $fakeRepo34 init -q 2>&1
            $null = & git -C $fakeRepo34 config user.email 'qa@example.test' 2>&1
            $null = & git -C $fakeRepo34 config user.name 'QA Harness' 2>&1
            $null = & git -C $fakeRepo34 add -A 2>&1
            $null = & git -C $fakeRepo34 commit -q -m 'c1' 2>&1
            $c1Sha = ((& git -C $fakeRepo34 rev-parse HEAD 2>&1) -join '').Trim()

            # Second commit c2 so c1 != HEAD; commit QaTest.php, DirtyQaTest.php & HeadOnlyWorker.php ONLY in c2 so HEAD-only isolation is truly exercised!
            New-Item -ItemType Directory -Path (Join-Path $fakeRepo34 'tests\integration\testClasses\Qa') -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\Record\HeadOnlyTest.php'), "<?php // HEAD_ONLY`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\QaTest.php'), "<?php // QA_HEAD_ONLY_CLEAN`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\DirtyQaTest.php'), "<?php // DIRTY_QA_HEAD_CLEAN`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\testClasses\Qa\ConcurrentWorker.php'), "<?php // WORKER_HEAD_CLEAN`n", [System.Text.UTF8Encoding]::new($false))
            $null = & git -C $fakeRepo34 add -A 2>&1
            $null = & git -C $fakeRepo34 commit -q -m 'c2' 2>&1
            $c2Sha = ((& git -C $fakeRepo34 rev-parse HEAD 2>&1) -join '').Trim()

            # Seed pre-existing developer tests/integration/config.php (untracked)
            $devConfigPath34 = Join-Path $fakeRepo34 'tests\integration\config.php'
            $devConfigSentinel = "<?php return ['sentinel' => 'preserve-me-t34'];`n"
            [System.IO.File]::WriteAllText($devConfigPath34, $devConfigSentinel, [System.Text.UTF8Encoding]::new($false))

            $earlyOut34 = (@(& $pwshExe34 -NoProfile -File (Join-Path $fakeRepo34 'scripts\qa\verify-change.ps1') -BaseRef 'nonexistent-ref-t34' -TargetRef 'HEAD' -PhpBin $toolchain.PhpBin 2>&1) -join "`n")
            $earlyExit34 = $LASTEXITCODE
        }
        finally {
            if ($null -eq $prevTmpRoot34) {
                Remove-Item Env:ESPO_QA_TMP_ROOT -ErrorAction SilentlyContinue
            }
            else {
                $env:ESPO_QA_TMP_ROOT = $prevTmpRoot34
            }
            $PSNativeCommandUseErrorActionPreference = $prevNative34
        }

        $earlyHitRefFail34 = ($earlyOut34 -match 'nonexistent-ref-t34')
        $cfgPreserved34 = (Test-Path -LiteralPath $devConfigPath34 -PathType Leaf) -and ((Get-Content -LiteralPath $devConfigPath34 -Raw -Encoding UTF8) -eq $devConfigSentinel)
        $partA34Ok = ($earlyExit34 -ne 0) -and $earlyHitRefFail34 -and $cfgPreserved34

        # Part B (W16 Finding 2 + W17 Finding 4): Dirty tracked, locally-deleted, staged-new, untracked & dirty HEAD-only QaRegression/support files MUST be isolated when TargetRef != HEAD
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\Record\TrackedTest.php'), "<?php // DIRTY_LOCAL_EDIT`n", [System.Text.UTF8Encoding]::new($false))
        Remove-Item -LiteralPath (Join-Path $fakeRepo34 'tests\integration\Espo\Record\DeletedLocallyTest.php') -Force
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\testClasses\Helper.php'), "<?php // DIRTY_HELPER_EDIT`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\Record\HeadOnlyTest.php'), "<?php // DIRTY_HEAD_ONLY`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\DirtyQaTest.php'), "<?php // DIRTY_QA_UNCOMMITTED`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\testClasses\Qa\ConcurrentWorker.php'), "<?php // DIRTY_WORKER_UNCOMMITTED`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\Record\UntrackedScratchTest.php'), "<?php // UNTRACKED_SCRATCH`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\UntrackedQaScratchTest.php'), "<?php // UNTRACKED_QA`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\StagedNewQaTest.php'), "<?php // STAGED_NEW_QA`n", [System.Text.UTF8Encoding]::new($false))
        $prevNative34b = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $null = & git -C $fakeRepo34 add -- 'tests/integration/Espo/QaRegression/StagedNewQaTest.php' 2>&1
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative34b
        }

        $fnInvokeGit34 = Get-AstFunctionDefinition -ScriptPath $vcPath34 -FunctionName 'Invoke-VcGit'
        $fnDirtyAdj34 = Get-AstFunctionDefinition -ScriptPath $vcPath34 -FunctionName 'Get-VcDirtyIntegrationOverlayAdjustments'
        $fnSelect34 = Get-AstFunctionDefinition -ScriptPath $vcPath34 -FunctionName 'Select-VcCheck3IntegrationFiles'
        $fnSupport34 = Get-AstFunctionDefinition -ScriptPath $vcPath34 -FunctionName 'Get-VcTargetIntegrationSupportPaths'

        $partB34Ok = $false
        $partB34Detail = 'Get-VcDirtyIntegrationOverlayAdjustments not found'
        if ($null -ne $fnInvokeGit34 -and $null -ne $fnDirtyAdj34 -and $null -ne $fnSelect34 -and $null -ne $fnSupport34) {
            $bRes34 = & {
                $repoRoot = $fakeRepo34
                Invoke-Expression $fnInvokeGit34.Extent.Text
                Invoke-Expression $fnDirtyAdj34.Extent.Text
                Invoke-Expression $fnSelect34.Extent.Text
                Invoke-Expression $fnSupport34.Extent.Text

                $targetTreeAll = @(Invoke-VcGit -GitArgs @('ls-tree', '-r', '--name-only', $c1Sha, '--', 'tests/integration/') | ForEach-Object { $_.Trim().Replace('\', '/') } | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
                $headTreeAll = @(Invoke-VcGit -GitArgs @('ls-tree', '-r', '--name-only', $c2Sha, '--', 'tests/integration/') | ForEach-Object { $_.Trim().Replace('\', '/') } | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
                $adj = Get-VcDirtyIntegrationOverlayAdjustments -TargetAllIntegrationRelPaths $targetTreeAll -HeadAllIntegrationRelPaths $headTreeAll

                $impList = @(
                    (Join-Path $fakeRepo34 'tests\integration\Espo\Record\TrackedTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\Record\DeletedLocallyTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\Record\HeadOnlyTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\Record\UntrackedScratchTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\QaTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\DirtyQaTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\UntrackedQaScratchTest.php'),
                    (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\StagedNewQaTest.php')
                )
                $sel = Select-VcCheck3IntegrationFiles `
                    -ImpactFiles $impList `
                    -RepoRootPath $fakeRepo34 `
                    -AlreadyRunRelPaths @() `
                    -NeedsTargetOverlay $true `
                    -HeadToTargetModifiedRelPaths @($adj.ForceExportRelPaths) `
                    -HeadToTargetDeletedRelPaths (@($adj.ForceDeletedRelPaths) + @('tests/integration/Espo/QaRegression/QaTest.php', 'tests/integration/Espo/QaRegression/DirtyQaTest.php')) `
                    -ExcludedUntrackedRelPaths @($adj.UntrackedRelPaths) `
                    -HeadExportRelPaths @($adj.ForceExportFromHeadRelPaths)

                $sup = @(Get-VcTargetIntegrationSupportPaths -RelativePaths @($adj.ForceExportRelPaths))
                $headSup = @(Get-VcTargetIntegrationSupportPaths -RelativePaths @($adj.ForceExportFromHeadRelPaths))
                return [PSCustomObject]@{
                    TrackedExported    = ($sel.ExportRelPaths -contains 'tests/integration/Espo/Record/TrackedTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\Record\TrackedTest.php'))
                    DeletedLocExported = ($sel.ExportRelPaths -contains 'tests/integration/Espo/Record/DeletedLocallyTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\Record\DeletedLocallyTest.php'))
                    HelperExported     = ($sup -contains 'tests/integration/testClasses/Helper.php')
                    DirtyQaFromHead    = ($sel.ExportFromHeadRelPaths -contains 'tests/integration/Espo/QaRegression/DirtyQaTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\DirtyQaTest.php'))
                    HeadWorkerFromHead = ($headSup -contains 'tests/integration/testClasses/Qa/ConcurrentWorker.php')
                    HeadOnlyExcluded   = ($sel.SkippedDeletedRelPaths -contains 'tests/integration/Espo/Record/HeadOnlyTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\Record\HeadOnlyTest.php'))
                    UntrackedExcluded  = ($sel.SkippedUntrackedRelPaths -contains 'tests/integration/Espo/Record/UntrackedScratchTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\Record\UntrackedScratchTest.php')) -and ($sel.ExportRelPaths -notcontains 'tests/integration/Espo/Record/UntrackedScratchTest.php')
                    UntrackedQaExcl    = ($sel.SkippedUntrackedRelPaths -contains 'tests/integration/Espo/QaRegression/UntrackedQaScratchTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\UntrackedQaScratchTest.php')) -and ($sel.ExportRelPaths -notcontains 'tests/integration/Espo/QaRegression/UntrackedQaScratchTest.php')
                    StagedNewQaExcl    = ($sel.SkippedUntrackedRelPaths -contains 'tests/integration/Espo/QaRegression/StagedNewQaTest.php') -and ($sel.LocalFiles -notcontains (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\StagedNewQaTest.php')) -and ($sel.ExportRelPaths -notcontains 'tests/integration/Espo/QaRegression/StagedNewQaTest.php')
                    CommittedQaKept    = ($sel.LocalFiles -contains (Join-Path $fakeRepo34 'tests\integration\Espo\QaRegression\QaTest.php')) -and ($sel.SkippedDeletedRelPaths -notcontains 'tests/integration/Espo/QaRegression/QaTest.php')
                    ConfigNotFlagged   = ($adj.UntrackedRelPaths -notcontains 'tests/integration/config.php') -and ($adj.ForceExportRelPaths -notcontains 'tests/integration/config.php')
                }
            }
            $vcSrc34 = Get-Content -LiteralPath $vcPath34 -Raw -Encoding UTF8
            $wired34 = ($vcSrc34 -match 'Get-VcDirtyIntegrationOverlayAdjustments') -and ($vcSrc34 -match '-ExcludedUntrackedRelPaths') -and ($vcSrc34 -match '-HeadExportRelPaths') -and ($vcSrc34 -match 'ExportFromHeadRelPaths')
            $partB34Ok = $bRes34.TrackedExported -and $bRes34.DeletedLocExported -and $bRes34.HelperExported -and $bRes34.DirtyQaFromHead -and $bRes34.HeadWorkerFromHead -and $bRes34.HeadOnlyExcluded -and $bRes34.UntrackedExcluded -and $bRes34.UntrackedQaExcl -and $bRes34.StagedNewQaExcl -and $bRes34.CommittedQaKept -and $bRes34.ConfigNotFlagged -and $wired34
            $partB34Detail = "trackedExp=$($bRes34.TrackedExported), delLocExp=$($bRes34.DeletedLocExported), helperExp=$($bRes34.HelperExported), dirtyQaHead=$($bRes34.DirtyQaFromHead), headWorkerHead=$($bRes34.HeadWorkerFromHead), headOnlyExcl=$($bRes34.HeadOnlyExcluded), untrackedExcl=$($bRes34.UntrackedExcluded), untrackedQaExcl=$($bRes34.UntrackedQaExcl), stagedNewQaExcl=$($bRes34.StagedNewQaExcl), committedQaKept=$($bRes34.CommittedQaKept), cfgIgnored=$($bRes34.ConfigNotFlagged), wired=$wired34"
        }

        $ok34 = $partA34Ok -and $partB34Ok
        Add-HarnessTestResult `
            -Id 'T34-W16-1' `
            -Name 'verify-change.ps1 preserves pre-existing config.php on early failure & isolates dirty/staged/untracked tests/integration/ on TargetRef != HEAD' `
            -Passed $ok34 `
            -Detail "partA(earlyExit=$earlyExit34, refFail=$earlyHitRefFail34, cfgPreserved=$cfgPreserved34); partB($partB34Detail)"
    }
    finally {
        Remove-Item -LiteralPath $t34Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T34-W16-1' -Name 'verify-change.ps1 preserves pre-existing config.php on early failure & isolates dirty/untracked tests/integration/ on TargetRef != HEAD' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T35 (W18-1): check-env.php validates PHP temp directories (sys_temp_dir / upload_tmp_dir)
# ---------------------------------------------------------------------------
try {
    $checkEnvPhp35 = Join-Path $PSScriptRoot 'check-env.php'
    $t35Dir = Join-Path $defaults.TmpRoot ("qa-harness-t35-" + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $t35Dir -Force | Out-Null
    $prevNative35 = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $missingTmp35 = Join-Path $t35Dir 'does-not-exist-tmp'
        $fileNotDir35 = Join-Path $t35Dir 'not-a-dir.txt'
        [System.IO.File]::WriteAllText($fileNotDir35, "not a directory`n", [System.Text.UTF8Encoding]::new($false))
        $goodTmp35 = Join-Path $t35Dir 'good-sys-tmp'
        $goodUpload35 = Join-Path $t35Dir 'good-upload-tmp'
        New-Item -ItemType Directory -Path $goodTmp35, $goodUpload35 -Force | Out-Null

        # Case A: Missing sys_temp_dir -> MUST FAIL
        $rawMissSys = (@(& $toolchain.PhpBin -d "sys_temp_dir=$missingTmp35" -d "upload_tmp_dir=" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeMissSys = $LASTEXITCODE
        $objMissSys = $rawMissSys.Substring($rawMissSys.IndexOf('{')) | ConvertFrom-Json
        $chkMissSys = @($objMissSys.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $missSysFails = ($codeMissSys -ne 0) -and ($null -ne $chkMissSys) -and ($chkMissSys.status -eq 'FAIL')

        # Case B: sys_temp_dir pointing to a regular file -> MUST FAIL
        $rawFileSys = (@(& $toolchain.PhpBin -d "sys_temp_dir=$fileNotDir35" -d "upload_tmp_dir=" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeFileSys = $LASTEXITCODE
        $objFileSys = $rawFileSys.Substring($rawFileSys.IndexOf('{')) | ConvertFrom-Json
        $chkFileSys = @($objFileSys.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $fileSysFails = ($codeFileSys -ne 0) -and ($null -ne $chkFileSys) -and ($chkFileSys.status -eq 'FAIL')

        # Case C: Missing upload_tmp_dir (even with valid sys_temp_dir) -> MUST FAIL
        $rawMissUp = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$missingTmp35" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeMissUp = $LASTEXITCODE
        $objMissUp = $rawMissUp.Substring($rawMissUp.IndexOf('{')) | ConvertFrom-Json
        $chkMissUp = @($objMissUp.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $missUpFails = ($codeMissUp -ne 0) -and ($null -ne $chkMissUp) -and ($chkMissUp.status -eq 'FAIL')

        # Case D: Valid writable explicit sys_temp_dir + upload_tmp_dir + session.save_path -> MUST PASS & leave 0 probe files
        $goodSess35 = Join-Path $t35Dir 'good-sess-tmp'
        New-Item -ItemType Directory -Path $goodSess35 -Force | Out-Null
        $rawGoodTmp = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=files" -d "session.save_path=$goodSess35" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeGoodTmp = $LASTEXITCODE
        $objGoodTmp = $rawGoodTmp.Substring($rawGoodTmp.IndexOf('{')) | ConvertFrom-Json
        $chkGoodTmp = @($objGoodTmp.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $leftoverSys35 = @(Get-ChildItem -LiteralPath $goodTmp35 -ErrorAction SilentlyContinue).Count
        $leftoverUp35 = @(Get-ChildItem -LiteralPath $goodUpload35 -ErrorAction SilentlyContinue).Count
        $leftoverSess35 = @(Get-ChildItem -LiteralPath $goodSess35 -ErrorAction SilentlyContinue).Count
        $goodTmpPasses = ($codeGoodTmp -eq 0) -and ($null -ne $chkGoodTmp) -and ($chkGoodTmp.status -eq 'PASS') -and ($leftoverSys35 -eq 0) -and ($leftoverUp35 -eq 0) -and ($leftoverSess35 -eq 0)

        # Case D2 (W23-6): Missing session.save_path (plain & N;MODE; prefixed) under files handler -> MUST FAIL (with stripped prefix),
        #                  and valid N;MODE; prefixed session.save_path -> MUST PASS (proving prefix stripping at runtime!)
        $rawMissSess = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=files" -d "session.save_path=$missingTmp35" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeMissSess = $LASTEXITCODE
        $objMissSess = $rawMissSess.Substring($rawMissSess.IndexOf('{')) | ConvertFrom-Json
        $chkMissSess = @($objMissSess.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $missSessFails = ($codeMissSess -ne 0) -and ($null -ne $chkMissSess) -and ($chkMissSess.status -eq 'FAIL') -and ($chkMissSess.value -match 'session\.save_path')

        # Note: PHP's INI parser treats an unquoted ';' in -d values as a comment, so wrap N;MODE;path in quotes with forward slashes.
        $missingSessFwd35 = $missingTmp35.Replace('\', '/')
        $goodSessFwd35 = $goodSess35.Replace('\', '/')
        $rawMissSessPref = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=files" -d "session.save_path=`"0;0600;$missingSessFwd35`"" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeMissSessPref = $LASTEXITCODE
        $objMissSessPref = $rawMissSessPref.Substring($rawMissSessPref.IndexOf('{')) | ConvertFrom-Json
        $chkMissSessPref = @($objMissSessPref.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $missSessPrefFails = ($codeMissSessPref -ne 0) -and ($null -ne $chkMissSessPref) -and ($chkMissSessPref.status -eq 'FAIL') `
            -and ($chkMissSessPref.value -match 'session\.save_path') -and ($chkMissSessPref.value -match [regex]::Escape($missingSessFwd35)) -and ($chkMissSessPref.value -notmatch '0;0600;')

        $rawGoodSessPref = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=files" -d "session.save_path=`"0;0600;$goodSessFwd35`"" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeGoodSessPref = $LASTEXITCODE
        $objGoodSessPref = $rawGoodSessPref.Substring($rawGoodSessPref.IndexOf('{')) | ConvertFrom-Json
        $chkGoodSessPref = @($objGoodSessPref.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $chkGoodSessRt = @($objGoodSessPref.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1
        $leftoverSessPref35 = @(Get-ChildItem -LiteralPath $goodSess35 -ErrorAction SilentlyContinue).Count
        $goodSessPrefPasses = ($codeGoodSessPref -eq 0) -and ($null -ne $chkGoodSessPref) -and ($chkGoodSessPref.status -eq 'PASS') `
            -and ($null -ne $chkGoodSessRt) -and ($chkGoodSessRt.status -eq 'PASS') `
            -and ($chkGoodSessPref.value -match ('session\.save_path=' + [regex]::Escape($goodSessFwd35))) -and ($chkGoodSessPref.value -notmatch '0;0600;') -and ($leftoverSessPref35 -eq 0)

        # Case D2b (W25-5): Invalid/unloaded session.save_handler AND uninitialized depth N>0 session.save_path MUST FAIL via real PHP Session Runtime probe
        $rawBadHandler = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=nonexistent_qa_handler" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeBadHandler = $LASTEXITCODE
        $objBadHandler = $rawBadHandler.Substring($rawBadHandler.IndexOf('{')) | ConvertFrom-Json
        $chkBadHandler = @($objBadHandler.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1
        $badSessHandlerFails = ($codeBadHandler -ne 0) -and (-not [bool]$objBadHandler.ok) -and ($null -ne $chkBadHandler) -and ($chkBadHandler.status -eq 'FAIL')

        $rawUninitDepth = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=files" -d "session.save_path=`"2;0600;$goodSessFwd35`"" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeUninitDepth = $LASTEXITCODE
        $objUninitDepth = $rawUninitDepth.Substring($rawUninitDepth.IndexOf('{')) | ConvertFrom-Json
        $chkUninitDepth = @($objUninitDepth.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1
        $uninitDepthSessFails = ($codeUninitDepth -ne 0) -and (-not [bool]$objUninitDepth.ok) -and ($null -ne $chkUninitDepth) -and ($chkUninitDepth.status -eq 'FAIL')

        # Positive control for initialized N>0 session.save_path (0..9, a..f hex subdirs): MUST PASS with 0 leftover session files
        $initDepthSess35 = Join-Path $t35Dir 'init-depth1-sess'
        New-Item -ItemType Directory -Path $initDepthSess35 -Force | Out-Null
        foreach ($hexCh in @('0','1','2','3','4','5','6','7','8','9','a','b','c','d','e','f')) {
            New-Item -ItemType Directory -Path (Join-Path $initDepthSess35 $hexCh) -Force | Out-Null
        }
        $initDepthSessFwd35 = $initDepthSess35.Replace('\', '/')
        $rawInitDepth = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.save_handler=files" -d "session.save_path=`"1;0600;$initDepthSessFwd35`"" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeInitDepth = $LASTEXITCODE
        $objInitDepth = $rawInitDepth.Substring($rawInitDepth.IndexOf('{')) | ConvertFrom-Json
        $chkInitDepth = @($objInitDepth.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1
        $initDepthLeftover35 = @(Get-ChildItem -LiteralPath $initDepthSess35 -Recurse -File -ErrorAction SilentlyContinue).Count
        $initDepthSessPasses = ($codeInitDepth -eq 0) -and [bool]$objInitDepth.ok -and ($null -ne $chkInitDepth) -and ($chkInitDepth.status -eq 'PASS') -and ($initDepthLeftover35 -eq 0)

        # Case D2c (W25-5 + W27-3/9):
        #  1. check-env.php under session.auto_start=1 MUST PASS with 0 leftover sess_* files and 0 use_only_cookies deprecations,
        #     and must truly write/close/reopen/readback/destroy a probe key.
        $autoStartSess35 = Join-Path $t35Dir 'autostart-sess'
        New-Item -ItemType Directory -Path $autoStartSess35 -Force | Out-Null
        $rawAutoStart = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.auto_start=1" -d "session.save_handler=files" -d "session.save_path=$autoStartSess35" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeAutoStart = $LASTEXITCODE
        $sAs35 = $rawAutoStart.IndexOf('{'); $eAs35 = $rawAutoStart.LastIndexOf('}')
        $objAutoStart = if ($sAs35 -ge 0 -and $eAs35 -gt $sAs35) { $rawAutoStart.Substring($sAs35, $eAs35 - $sAs35 + 1) | ConvertFrom-Json } else { $null }
        $chkAutoStart = if ($null -ne $objAutoStart) { @($objAutoStart.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1 } else { $null }
        $autoStartLeftover35 = @(Get-ChildItem -LiteralPath $autoStartSess35 -Recurse -File -ErrorAction SilentlyContinue).Count
        $checkEnvSrc35 = Get-Content -LiteralPath $checkEnvPhp35 -Raw -Encoding UTF8
        $sessRoundTripOk35 = ($checkEnvSrc35 -notmatch 'use_only_cookies') -and ($checkEnvSrc35 -match '__qa_probe') -and ($checkEnvSrc35 -match 'session_write_close\(\)\s*===\s*true')
        $autoStartCleanOk = ($codeAutoStart -eq 0) -and ($null -ne $objAutoStart) -and [bool]$objAutoStart.ok -and ($null -ne $chkAutoStart) -and ($chkAutoStart.status -eq 'PASS') -and ($autoStartLeftover35 -eq 0) -and ($rawAutoStart -notmatch 'Deprecated') -and $sessRoundTripOk35

        #  1b. Hardened session.use_strict_mode=1 (alone and combined with session.auto_start=1) MUST PASS with 0 leaked sess_* files
        $strictModeSess35 = Join-Path $t35Dir 'strict-mode-sess'
        New-Item -ItemType Directory -Path $strictModeSess35 -Force | Out-Null
        $rawStrictMode = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.use_strict_mode=1" -d "session.save_handler=files" -d "session.save_path=$strictModeSess35" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeStrictMode = $LASTEXITCODE
        $sSm35 = $rawStrictMode.IndexOf('{'); $eSm35 = $rawStrictMode.LastIndexOf('}')
        $objStrictMode = if ($sSm35 -ge 0 -and $eSm35 -gt $sSm35) { $rawStrictMode.Substring($sSm35, $eSm35 - $sSm35 + 1) | ConvertFrom-Json } else { $null }
        $chkStrictMode = if ($null -ne $objStrictMode) { @($objStrictMode.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1 } else { $null }
        $strictModeLeftover35 = @(Get-ChildItem -LiteralPath $strictModeSess35 -Recurse -File -ErrorAction SilentlyContinue).Count

        $rawStrictAuto = (@(& $toolchain.PhpBin -d "sys_temp_dir=$goodTmp35" -d "upload_tmp_dir=$goodUpload35" -d "session.use_strict_mode=1" -d "session.auto_start=1" -d "session.save_handler=files" -d "session.save_path=$strictModeSess35" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeStrictAuto = $LASTEXITCODE
        $sSa35 = $rawStrictAuto.IndexOf('{'); $eSa35 = $rawStrictAuto.LastIndexOf('}')
        $objStrictAuto = if ($sSa35 -ge 0 -and $eSa35 -gt $sSa35) { $rawStrictAuto.Substring($sSa35, $eSa35 - $sSa35 + 1) | ConvertFrom-Json } else { $null }
        $chkStrictAuto = if ($null -ne $objStrictAuto) { @($objStrictAuto.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1 } else { $null }
        $strictAutoLeftover35 = @(Get-ChildItem -LiteralPath $strictModeSess35 -Recurse -File -ErrorAction SilentlyContinue).Count

        $strictModeCleanOk = ($codeStrictMode -eq 0) -and ($null -ne $objStrictMode) -and [bool]$objStrictMode.ok -and ($null -ne $chkStrictMode) -and ($chkStrictMode.status -eq 'PASS') -and ($strictModeLeftover35 -eq 0) `
            -and ($codeStrictAuto -eq 0) -and ($null -ne $objStrictAuto) -and [bool]$objStrictAuto.ok -and ($null -ne $chkStrictAuto) -and ($chkStrictAuto.status -eq 'PASS') -and ($strictAutoLeftover35 -eq 0)

        #  2. check-env.ps1 MUST fail closed when check-env.php exits non-zero with ok=false and empty checks=[],
        #     capture trailing stdout noise after JSON, and escalate Fatal/Parse/Unable-to-initialize-module noise to FAIL.
        $fakePhpEmptyFail35 = Join-Path $t35Dir 'fake-php-empty-fail.cmd'
        "@echo off`r`necho {`"ok`":false,`"checks`":[]}`r`nexit /b 1`r`n" | Set-Content -LiteralPath $fakePhpEmptyFail35 -Encoding ASCII
        $pwshExe35 = (Get-Process -Id $PID).Path
        $rawPs1EmptyFail = (@(& $pwshExe35 -NoProfile -File (Join-Path $PSScriptRoot 'check-env.ps1') -Json -PhpBin $fakePhpEmptyFail35 2>&1) -join "`n").Trim()
        $codePs1EmptyFail = $LASTEXITCODE
        $s35 = $rawPs1EmptyFail.IndexOf('{'); $e35 = $rawPs1EmptyFail.LastIndexOf('}')
        $objPs1EmptyFail = if ($s35 -ge 0 -and $e35 -gt $s35) { $rawPs1EmptyFail.Substring($s35, $e35 - $s35 + 1) | ConvertFrom-Json } else { $null }
        $chkPs1EmptyFail = if ($null -ne $objPs1EmptyFail) { @($objPs1EmptyFail.checks | Where-Object { $_.name -eq 'PHP Runtime Probe (check-env.php)' -and $_.status -eq 'FAIL' }) | Select-Object -First 1 } else { $null }
        $ps1EmptyFailCaught = ($codePs1EmptyFail -ne 0) -and ($null -ne $objPs1EmptyFail) -and (-not [bool]$objPs1EmptyFail.ok) -and ($null -ne $chkPs1EmptyFail)

        $fakePhpTrailNoise35 = Join-Path $t35Dir 'fake-php-trail-noise.cmd'
        "@echo off`r`necho {`"ok`":true,`"checks`":[{`"name`":`"Dummy`",`"category`":`"php`",`"status`":`"PASS`",`"value`":`"ok`",`"required`":`"ok`",`"remediation`":`"`"}]}`r`necho PHP Warning: Trailing shutdown noise`r`nexit /b 0`r`n" | Set-Content -LiteralPath $fakePhpTrailNoise35 -Encoding ASCII
        $rawPs1TrailNoise = (@(& $pwshExe35 -NoProfile -File (Join-Path $PSScriptRoot 'check-env.ps1') -Json -PhpBin $fakePhpTrailNoise35 2>&1) -join "`n").Trim()
        $sTr35 = $rawPs1TrailNoise.IndexOf('{'); $eTr35 = $rawPs1TrailNoise.LastIndexOf('}')
        $objPs1TrailNoise = if ($sTr35 -ge 0 -and $eTr35 -gt $sTr35) { $rawPs1TrailNoise.Substring($sTr35, $eTr35 - $sTr35 + 1) | ConvertFrom-Json } else { $null }
        $chkPs1TrailNoise = if ($null -ne $objPs1TrailNoise) { @($objPs1TrailNoise.checks | Where-Object { $_.name -eq 'PHP Startup Warnings' -and $_.status -eq 'WARN' -and $_.value -match 'Trailing shutdown noise' }) | Select-Object -First 1 } else { $null }
        $ps1TrailNoiseCaught = ($null -ne $chkPs1TrailNoise)

        $fakePhpFatalNoise35 = Join-Path $t35Dir 'fake-php-fatal-noise.cmd'
        "@echo off`r`necho PHP Warning: PHP Startup: Unable to initialize module`r`necho {`"ok`":true,`"checks`":[{`"name`":`"Dummy`",`"category`":`"php`",`"status`":`"PASS`",`"value`":`"ok`",`"required`":`"ok`",`"remediation`":`"`"}]}`r`nexit /b 0`r`n" | Set-Content -LiteralPath $fakePhpFatalNoise35 -Encoding ASCII
        $rawPs1FatalNoise = (@(& $pwshExe35 -NoProfile -File (Join-Path $PSScriptRoot 'check-env.ps1') -Json -PhpBin $fakePhpFatalNoise35 2>&1) -join "`n").Trim()
        $codePs1FatalNoise = $LASTEXITCODE
        $sFt35 = $rawPs1FatalNoise.IndexOf('{'); $eFt35 = $rawPs1FatalNoise.LastIndexOf('}')
        $objPs1FatalNoise = if ($sFt35 -ge 0 -and $eFt35 -gt $sFt35) { $rawPs1FatalNoise.Substring($sFt35, $eFt35 - $sFt35 + 1) | ConvertFrom-Json } else { $null }
        $chkPs1FatalNoise = if ($null -ne $objPs1FatalNoise) { @($objPs1FatalNoise.checks | Where-Object { $_.name -eq 'PHP Startup Warnings' -and $_.status -eq 'FAIL' -and $_.value -match 'Unable to initialize module' }) | Select-Object -First 1 } else { $null }
        $ps1FatalNoiseFails = ($codePs1FatalNoise -ne 0) -and ($null -ne $objPs1FatalNoise) -and (-not [bool]$objPs1FatalNoise.ok) -and ($null -ne $chkPs1FatalNoise)

        # Case D3 (W23-6): file_uploads=0 MUST FAIL, file_uploads=1 MUST PASS
        $rawUpOff = (@(& $toolchain.PhpBin -d "file_uploads=0" $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeUpOff = $LASTEXITCODE
        $objUpOff = $rawUpOff.Substring($rawUpOff.IndexOf('{')) | ConvertFrom-Json
        $chkUpOff = @($objUpOff.checks | Where-Object { $_.name -eq 'PHP file_uploads' }) | Select-Object -First 1
        $fileUploadsOffFails = ($codeUpOff -ne 0) -and ($null -ne $chkUpOff) -and ($chkUpOff.status -eq 'FAIL')

        # Case E: Host default configuration -> MUST PASS
        $rawDefTmp = (@(& $toolchain.PhpBin $checkEnvPhp35 --json 2>&1) -join "`n").Trim()
        $codeDefTmp = $LASTEXITCODE
        $objDefTmp = $rawDefTmp.Substring($rawDefTmp.IndexOf('{')) | ConvertFrom-Json
        $chkDefTmp = @($objDefTmp.checks | Where-Object { $_.name -eq 'PHP Temp Directory' }) | Select-Object -First 1
        $chkDefUp = @($objDefTmp.checks | Where-Object { $_.name -eq 'PHP file_uploads' }) | Select-Object -First 1
        $chkDefSessRt = @($objDefTmp.checks | Where-Object { $_.name -eq 'PHP Session Runtime' }) | Select-Object -First 1
        $defTmpPasses = ($codeDefTmp -eq 0) -and ($null -ne $chkDefTmp) -and ($chkDefTmp.status -eq 'PASS') -and ($null -ne $chkDefUp) -and ($chkDefUp.status -eq 'PASS') -and ($null -ne $chkDefSessRt) -and ($chkDefSessRt.status -eq 'PASS')

        $ok35 = $missSysFails -and $fileSysFails -and $missUpFails -and $missSessFails -and $missSessPrefFails -and $goodSessPrefPasses -and $badSessHandlerFails -and $uninitDepthSessFails -and $initDepthSessPasses -and $autoStartCleanOk -and $strictModeCleanOk -and $ps1EmptyFailCaught -and $ps1TrailNoiseCaught -and $ps1FatalNoiseFails -and $fileUploadsOffFails -and $goodTmpPasses -and $defTmpPasses
        Add-HarnessTestResult `
            -Id 'T35-W18-1' `
            -Name 'check-env.php/ps1 validates PHP temp/session runtime (auto_start + use_strict_mode clean, round-trip, trailing/fatal startup noise), file_uploads=On & fail-closed probe' `
            -Passed $ok35 `
            -Detail "missSysFail=$missSysFails, fileSysFail=$fileSysFails, missUploadFail=$missUpFails, missSessFail=$missSessFails, missSessPrefFail=$missSessPrefFails, goodSessPrefPass=$goodSessPrefPasses, badHandlerFail=$badSessHandlerFails, uninitDepthFail=$uninitDepthSessFails, initDepthPass=$initDepthSessPasses(left=$initDepthLeftover35), autoStartClean=$autoStartCleanOk(left=$autoStartLeftover35,rt=$sessRoundTripOk35), strictModeClean=$strictModeCleanOk(left=$strictModeLeftover35/$strictAutoLeftover35), ps1(emptyFail=$ps1EmptyFailCaught,trailNoise=$ps1TrailNoiseCaught,fatalFail=$ps1FatalNoiseFails), fileUploadsOffFail=$fileUploadsOffFails, goodTmpPass=$goodTmpPasses (leftover=$leftoverSys35/$leftoverUp35/$leftoverSess35), defaultPass=$defTmpPasses"
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNative35
        Remove-Item -LiteralPath $t35Dir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
catch {
    Add-HarnessTestResult -Id 'T35-W18-1' -Name 'check-env.php validates PHP temp directories (sys_temp_dir / upload_tmp_dir)' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T36 (W19-2,5,7): check-env.php enforces allow_url_fopen=On, verify-live-bugs.php sweeps AuthLogRecord/WebhookEventQueueItem/CampaignLogRecord & verify-repro.ps1 never mutates repo tests/integration/config.php
# ---------------------------------------------------------------------------
try {
    $checkEnvPhp36 = Join-Path $PSScriptRoot 'check-env.php'
    $prevNative36 = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $rawFopenOff = (@(& $toolchain.PhpBin -d 'allow_url_fopen=0' $checkEnvPhp36 --json 2>&1) -join "`n").Trim()
        $codeFopenOff = $LASTEXITCODE
        $objFopenOff = $rawFopenOff.Substring($rawFopenOff.IndexOf('{')) | ConvertFrom-Json
        $chkFopenOff = @($objFopenOff.checks | Where-Object { $_.name -eq 'PHP allow_url_fopen' }) | Select-Object -First 1
        $fopenOffFails = ($codeFopenOff -ne 0) -and ($null -ne $chkFopenOff) -and ($chkFopenOff.status -eq 'FAIL')

        $rawFopenOn = (@(& $toolchain.PhpBin -d 'allow_url_fopen=1' $checkEnvPhp36 --json 2>&1) -join "`n").Trim()
        $codeFopenOn = $LASTEXITCODE
        $objFopenOn = $rawFopenOn.Substring($rawFopenOn.IndexOf('{')) | ConvertFrom-Json
        $chkFopenOn = @($objFopenOn.checks | Where-Object { $_.name -eq 'PHP allow_url_fopen' }) | Select-Object -First 1
        $fopenOnPasses = ($codeFopenOn -eq 0) -and ($null -ne $chkFopenOn) -and ($chkFopenOn.status -eq 'PASS')
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNative36
    }

    # W19-2 + W20-6: Parse verify-live-bugs.php via real PHP tokenizer (comment-free) to verify ALL 4 leaf log/queue tables
    # (AuthLogRecord, ActionHistoryRecord, WebhookEventQueueItem, CampaignLogRecord) are in reproSweepableDomainEntityTypes(),
    # physically deleted via $deleteByAttr($entityType, 'id', $newIds), and ActionHistoryRecord is in $userAuxTables.
    $vlbPath36 = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
    $sweepProbePhp36 = @'
$src = file_get_contents($argv[1]);
$tokens = token_get_all($src);
$clean = '';
foreach ($tokens as $t) {
    if (is_array($t)) {
        if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
            continue;
        }
        $clean .= $t[1];
    } else {
        $clean .= $t;
    }
}
$extractFn = static function (string $code, string $fnName): string {
    $pos = strpos($code, 'function ' . $fnName . '(');
    if ($pos === false) { return ''; }
    $brace = strpos($code, '{', $pos);
    if ($brace === false) { return ''; }
    $depth = 0; $len = strlen($code);
    for ($i = $brace; $i < $len; $i++) {
        if ($code[$i] === '{') { $depth++; }
        elseif ($code[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($code, $brace, $i - $brace + 1); }
        }
    }
    return '';
};
$domainFn = $extractFn($clean, 'reproSweepableDomainEntityTypes');
$sweepFn = $extractFn($clean, 'reproSweepNewEntities');
$needed = ['AuthLogRecord', 'ActionHistoryRecord', 'WebhookEventQueueItem', 'CampaignLogRecord'];
$inDomain = [];
foreach ($needed as $e) {
    $inDomain[$e] = str_contains($domainFn, $e . '::ENTITY_TYPE');
}
$physBlock = '';
if (preg_match('/if\s*\(([^)]*AuthLogRecord::ENTITY_TYPE[^)]*)\)\s*\{([^}]+)\}/s', $sweepFn, $m)) {
    $physBlock = $m[1] . "\n" . $m[2];
}
$inPhys = [];
$callsDeleteByAttr = str_contains($physBlock, '$deleteByAttr($entityType, \'id\', $newIds)');
foreach ($needed as $e) {
    $inPhys[$e] = $callsDeleteByAttr && str_contains($physBlock, $e . '::ENTITY_TYPE');
}
$auxHasActionHistory = (bool) preg_match('/\$userAuxTables\s*=\s*\[(?:[^;]*?)\[\s*ActionHistoryRecord::ENTITY_TYPE\s*,\s*\'userId\'\s*\]/s', $sweepFn);
echo json_encode(['inDomain' => $inDomain, 'inPhys' => $inPhys, 'auxHasActionHistory' => $auxHasActionHistory]);
'@
    $sweepProbeRaw36 = (@(& $toolchain.PhpBin -r $sweepProbePhp36 -- $vlbPath36 2>&1) -join "`n").Trim()
    $sweepProbe36 = $sweepProbeRaw36 | ConvertFrom-Json
    $sweepDomainOk36 = $sweepProbe36.inDomain.AuthLogRecord -and $sweepProbe36.inDomain.ActionHistoryRecord -and $sweepProbe36.inDomain.WebhookEventQueueItem -and $sweepProbe36.inDomain.CampaignLogRecord
    $sweepPhysOk36 = $sweepProbe36.inPhys.AuthLogRecord -and $sweepProbe36.inPhys.ActionHistoryRecord -and $sweepProbe36.inPhys.WebhookEventQueueItem -and $sweepProbe36.inPhys.CampaignLogRecord
    $sweepAuxOk36 = [bool]$sweepProbe36.auxHasActionHistory

    # W19-7 + W20-5 + W21-2: PowerShell AST check across ALL 3 integration runners: zero mutating/path-building commands
    # referencing repo-root tests/integration/config.php under ANY variable name, while TEST_CONFIG_PATH is actively assigned.
    $checkRunnerNoSharedCfg36 = {
        param([string]$ScriptPath)
        $t36 = $null; $e36 = $null
        $ast36 = [System.Management.Automation.Language.Parser]::ParseFile($ScriptPath, [ref]$t36, [ref]$e36)
        if ($e36.Count -gt 0) { return $false }
        $cmdNodes = $ast36.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] }, $true)
        $mutatingCfgCmds = @($cmdNodes | Where-Object {
            ($_.GetCommandName() -in @('Join-Path', 'Copy-Item', 'Remove-Item', 'Move-Item', 'Set-Content', 'Out-File')) -and
            ($_.Extent.Text -match 'tests[/\\]integration[/\\]config\.php')
        })
        $strNodes = $ast36.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] -or $n -is [System.Management.Automation.Language.ExpandableStringExpressionAst] }, $true)
        $setsTestCfg = @($ast36.FindAll({ param($n) $n -is [System.Management.Automation.Language.VariableExpressionAst] -and $n.VariablePath.UserPath -eq 'env:TEST_CONFIG_PATH' }, $true)).Count -gt 0 `
            -or (@($strNodes | Where-Object { $_.Extent.Text -match 'TEST_CONFIG_PATH' }).Count -gt 0)
        return ($mutatingCfgCmds.Count -eq 0) -and $setsTestCfg
    }
    $vrNoSharedCfg36 = & $checkRunnerNoSharedCfg36 (Join-Path $PSScriptRoot 'verify-repro.ps1')
    $vcNoSharedCfg36 = & $checkRunnerNoSharedCfg36 (Join-Path $PSScriptRoot 'verify-change.ps1')
    $rrNoSharedCfg36 = & $checkRunnerNoSharedCfg36 (Join-Path $PSScriptRoot 'run-regression.ps1')
    $allNoSharedCfg36 = $vrNoSharedCfg36 -and $vcNoSharedCfg36 -and $rrNoSharedCfg36

    # W21-6 + W22-10 + W24-5 + AUDIT-R7..R12 + AUDIT-1658 + AUDIT-1815: docs/QA.md & docs/WINDOWS.md contract drift guard (8-privilege DML/DDL, zero shared config.php backup/restore, 42 harness tests, 27 ext incl. session, file_uploads=On, session.save_path auto-create caveat, mysqld.exe MariaDB init, 1b276bf584 NoTransaction/addAfterCommitCallback)
    $qaDoc36 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
    $winDoc36 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
    $docsNoStalePriv36 = ($qaDoc36 -notmatch 'CREATE.?/?.?DROP DATABASE') -and ($winDoc36 -notmatch 'CREATE.?/?.?DROP DATABASE')
    $docsNoStaleCfgBackup36 = ($qaDoc36 -notmatch '备份/清理|备份/还原|清理遗留\s*`?tests/integration/config\.php') `
        -and ($winDoc36 -notmatch '备份/还原遗留\s*`?tests/integration/config\.php')
    $docsHarnessCountOk36 = ($qaDoc36 -match '67\s*项\s*`?T1\.\.T67`?') -and ($qaDoc36 -notmatch '66\s*项\s*`?T1\.\.T66`?') -and ($qaDoc36 -notmatch '65\s*项\s*`?T1\.\.T65`?') -and ($qaDoc36 -notmatch '64\s*项\s*`?T1\.\.T64`?') -and ($qaDoc36 -notmatch '63\s*项\s*`?T1\.\.T63`?') -and ($qaDoc36 -notmatch '62\s*项\s*`?T1\.\.T62`?') -and ($qaDoc36 -notmatch '61\s*项\s*`?T1\.\.T61`?') -and ($qaDoc36 -notmatch '60\s*项\s*`?T1\.\.T60`?') -and ($qaDoc36 -notmatch '59\s*项\s*`?T1\.\.T59`?') -and ($qaDoc36 -notmatch '58\s*项\s*`?T1\.\.T58`?') -and ($qaDoc36 -notmatch '57\s*项\s*`?T1\.\.T57`?') -and ($qaDoc36 -notmatch '56\s*项\s*`?T1\.\.T56`?') -and ($qaDoc36 -notmatch '55\s*项\s*`?T1\.\.T55`?') -and ($qaDoc36 -notmatch '54\s*项\s*`?T1\.\.T54`?') -and ($qaDoc36 -notmatch '53\s*项\s*`?T1\.\.T53`?')
    $docsExt27AndSession36 = ($qaDoc36 -match '27\s*项') -and ($qaDoc36 -match 'session') -and ($winDoc36 -match '27\s*项') -and ($winDoc36 -match 'session')
    $docsIniAndDbParity36 = ($winDoc36 -match 'file_uploads\s*=\s*On') -and ($qaDoc36 -match 'file_uploads\s*=\s*On') `
        -and ($winDoc36 -match 'sys_temp_dir[^\r\n]*upload_tmp_dir[^\r\n]*session\.save_path') `
        -and ($qaDoc36 -match 'sys_temp_dir[^\r\n]*upload_tmp_dir[^\r\n]*session\.save_path') `
        -and ($winDoc36 -match 'mysqld\.exe') -and ($winDoc36 -match 'NoTransaction') -and ($winDoc36 -match 'addAfterCommitCallback') `
        -and ($qaDoc36 -notmatch '同时移除\s*`?\.qa-build-meta\.json') `
        -and ($qaDoc36 -match 'vendorInstalledHash[^\r\n]*isOverlay') -and ($winDoc36 -match 'vendorInstalledHash[^\r\n]*isOverlay') `
        -and ($winDoc36 -match 'DefaultSession::__construct') -and ($qaDoc36 -match 'session\.save_handler') -and ($winDoc36 -match 'session\.save_handler') `
        -and ($qaDoc36 -match 'session_unset') -and ($qaDoc36 -match 'session_cache_limiter') -and ($qaDoc36 -match 'session_cache_expire') `
        -and ($winDoc36 -match 'session_unset') -and ($winDoc36 -match 'session_cache_limiter') -and ($winDoc36 -match 'session_cache_expire') `
        -and ($qaDoc36 -match 'espocrm-qa-install-smoke\[-<HttpPort>\]-p<PID>-<runId>') `
        -and ($winDoc36 -match 'espocrm-qa-install-smoke\[-<HttpPort>\]-p<PID>-<runId>') `
        -and ($qaDoc36 -match 'espocrm-qa-http-smoke\[-<HttpPort>\]-p<PID>-<runId>') `
        -and ($winDoc36 -match 'espocrm-qa-http-smoke\[-<HttpPort>\]-p<PID>-<runId>') `
        -and ($qaDoc36 -match 'Get-QaOverlayPathspecs') `
        -and ($qaDoc36 -match 'Errors == 0 && Skipped == 0') `
        -and ($winDoc36 -match '--bootstrap') `
        -and ($winDoc36 -match 'Espo\\ORM\\Repository\\Option\\SaveOptions') `
        -and ($winDoc36 -match 'SaveOptions::fromAssoc') `
        -and ($winDoc36 -match 'Repositories\\Integration::getById') `
        -and ($winDoc36 -match 'withDeleted\(\)->build\(\)') `
        -and ($winDoc36 -match 'Permission::getRequiredPermissions') `
        -and ($winDoc36 -match 'git diff --output=') `
        -and ($winDoc36 -match 'authenticate\(\$username\)')
    $docsContractOk36 = $docsNoStalePriv36 -and $docsNoStaleCfgBackup36 -and $docsHarnessCountOk36 -and $docsExt27AndSession36 -and $docsIniAndDbParity36

    $ok36 = $fopenOffFails -and $fopenOnPasses -and $sweepDomainOk36 -and $sweepPhysOk36 -and $sweepAuxOk36 -and $allNoSharedCfg36 -and $docsContractOk36
    Add-HarnessTestResult `
        -Id 'T36-W19-1' `
        -Name 'check-env allow_url_fopen=On, 4 leaf log/queue physical sweep, AST zero shared config.php mutation & QA/WINDOWS doc contract parity' `
        -Passed $ok36 `
        -Detail "fopen(offFail=$fopenOffFails,onPass=$fopenOnPasses), sweep(domain=$sweepDomainOk36,phys=$sweepPhysOk36,auxActHist=$sweepAuxOk36), noSharedCfgAst(vr=$vrNoSharedCfg36,vc=$vcNoSharedCfg36,rr=$rrNoSharedCfg36), docs(noStalePriv=$docsNoStalePriv36,noStaleCfg=$docsNoStaleCfgBackup36,t42Count=$docsHarnessCountOk36,ext27=$docsExt27AndSession36,iniDbNt=$docsIniAndDbParity36)"
}
catch {
    Add-HarnessTestResult -Id 'T36-W19-1' -Name 'Wave-19/20/21 allow_url_fopen, 4-table physical sweep, AST zero shared config.php & doc parity' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T37 (W20-1..8 & W21-1,2,4,5): AuthUploadAndDataPrivacyRegressionTest full + sibling impact mapping & AST QaRegression parity,
#                               #[NoTransaction] + physical disk unlink, real OAuth2 Authorize/AuthorizeComplete/ConsentDeny/
#                               CrossClient/Access+RefreshRevoke, unconditional ext-fileinfo & resetDashboard DB check,
#                               admin DashboardTemplate deployToTeam/append, BUG-49 canonical/C2 & BUG-50 deployTemplateToTeam
# ---------------------------------------------------------------------------
try {
    $vcPath37 = Join-Path $PSScriptRoot 'verify-change.ps1'

    # W20-2a + W21-2: PowerShell AST check — every QaRegression/*RegressionTest.php must appear as a real StringConstant literal in verify-change.ps1
    $vcTok37 = $null; $vcErr37 = $null
    $vcAst37 = [System.Management.Automation.Language.Parser]::ParseFile($vcPath37, [ref]$vcTok37, [ref]$vcErr37)
    $vcStrValues37 = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($sn in $vcAst37.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] }, $true)) {
        [void]$vcStrValues37.Add($sn.Value)
    }
    $qaRegFiles37 = @(Get-ChildItem -LiteralPath (Join-Path $repoRoot 'tests\integration\Espo\QaRegression') -Filter '*RegressionTest.php' -File | ForEach-Object { $_.Name })
    $unmappedQaReg37 = @($qaRegFiles37 | Where-Object { -not $vcStrValues37.Contains($_) })
    $qaRegParityOk37 = ($vcErr37.Count -eq 0) -and ($qaRegFiles37.Count -ge 14) -and ($unmappedQaReg37.Count -eq 0)

    # W20-2b + W21-2 + W27D: Resolve-VcImpactMapping must directly map AuthUploadAndDataPrivacyRegressionTest.php
    # (and OAuthServer/Preferences/Integration/entityAcl suites) across all 20 primary & sibling paths with 0 safety fallback
    $f2Specs37 = @(
        @{ Path = 'application/Espo/Tools/Attachment/UploadService.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
        @{ Path = 'application/Espo/Services/Attachment.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
        @{ Path = 'application/Espo/Controllers/Attachment.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
        @{ Path = 'application/Espo/Classes/MassAction/Attachment/MassDelete.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
        @{ Path = 'application/Espo/Tools/OAuthServer/EntryPoints/Token.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/Tools/OAuthServer/AuthorizationServerTest.php') },
        @{ Path = 'application/Espo/Controllers/OAuthAccessToken.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/Tools/OAuthServer/AuthorizationServerTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/recordDefs/OAuthClient.json'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/Tools/OAuthServer/AuthorizationServerTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/entityDefs/OAuthClient.json'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/Tools/OAuthServer/AuthorizationServerTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/authenticationMethods/OAuth.json'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/Tools/OAuthServer/AuthorizationServerTest.php') },
        @{ Path = 'application/Espo/Tools/DataPrivacy/Erasor.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
        @{ Path = 'application/Espo/Controllers/DataPrivacy.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
        @{ Path = 'application/Espo/Controllers/Preferences.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/entityDefs/Preferences.json'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
        @{ Path = 'application/Espo/Classes/Acl/Preferences/AccessChecker.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php', 'tests/integration/Espo/User/AclAdminTest.php') },
        @{ Path = 'application/Espo/Controllers/DashboardTemplate.php'; Must = @('tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
        @{ Path = 'application/Espo/Modules/Crm/Business/Event/Invitations.php'; Must = @('tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php', 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
        @{ Path = 'application/Espo/Hooks/Integration/GoogleMaps.php'; Must = @('tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/entityAcl/InboundEmail.json'; Must = @('tests/integration/Espo/Core/Formula/FormulaTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/entityAcl/AppSecret.json'; Must = @('tests/integration/Espo/Core/Formula/FormulaTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php') },
        @{ Path = 'application/Espo/Resources/metadata/entityAcl/CurrencyRecord.json'; Must = @('tests/integration/Espo/Core/Formula/FormulaTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php', 'tests/integration/Espo/QaRegression/MultiProcessConcurrentWriteRegressionTest.php') }
    )
    $f2Missing37 = [System.Collections.Generic.List[string]]::new()
    foreach ($spec37 in $f2Specs37) {
        $inPath37 = $spec37.Path
        $imp37 = Resolve-VcImpactMapping -ChangedAppFiles @($inPath37) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $relFiles37 = @($imp37.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
        $fallbackCount37 = @($imp37.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count
        $missMust37 = @($spec37.Must | Where-Object { $relFiles37 -notcontains $_ })
        if ($missMust37.Count -gt 0 -or $fallbackCount37 -ne 0) {
            $f2Missing37.Add("$inPath37(miss=[$($missMust37 -join ',')],fallback=$fallbackCount37)")
        }
    }
    $f2ImpactOk37 = ($f2Missing37.Count -eq 0)

    # W20-1,3,4,8 + W21-1,4,5: Comment-free PHP tokenizer verification
    $authRegPath37 = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\AuthUploadAndDataPrivacyRegressionTest.php'
    $vlbPath37 = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
    $astProbePhp37 = @'
$strip = static function (string $path): string {
    $tokens = token_get_all(file_get_contents($path));
    $out = '';
    foreach ($tokens as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
};
$extractFn = static function (string $code, string $fnName): string {
    $pos = strpos($code, 'function ' . $fnName . '(');
    if ($pos === false) { return ''; }
    $brace = strpos($code, '{', $pos);
    if ($brace === false) { return ''; }
    $depth = 0; $len = strlen($code);
    for ($i = $brace; $i < $len; $i++) {
        if ($code[$i] === '{') { $depth++; }
        elseif ($code[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($code, $brace, $i - $brace + 1); }
        }
    }
    return '';
};
$authCode = $strip($argv[1]);
$vlbCode = $strip($argv[2]);
$bug27Fn = $extractFn($vlbCode, 'runBug27PasswordChangeLeavesOAuthTokensActive');
$bug49Fn = $extractFn($vlbCode, 'runBug49ExternalAccountIntegrationAclAndTokenTheft');
$bug50Fn = $extractFn($vlbCode, 'runBug50DashboardTemplateScopedAdminAclBypass');
$reproIssueAuthCodeFn = $extractFn($vlbCode, 'reproIssueOAuthAuthCode');
$reproCallOAuthTokenFn = $extractFn($vlbCode, 'reproCallOAuthToken');
$reproBootBearerFn = $extractFn($vlbCode, 'reproBootBearerOAuthApp');
$reproTryBearerFn = $extractFn($vlbCode, 'reproTryBearerOAuthLogin');
$uploadFn = $extractFn($authCode, 'testChunkedAttachmentUploadAssemblyIntegrityAndRejectionBoundaries');
$oauthFn = $extractFn($authCode, 'testOAuth2PkceEnforcementCodeReplayScopedAclAndTokenRevocation');
$oauthGuardFn = $extractFn($authCode, 'testOAuth2ExpiryClientDeactivationAndAuthorizeCompleteUserGuards');
$dataPrivacyFn = $extractFn($authCode, 'testDataPrivacyEraserPersistsClearedPiiAndEnforcesPermissionsAndFieldAcl');
$prefFn = $extractFn($authCode, 'testPreferencesOwnLifecycleResetAndDashboardTemplateControllerAcl');

$f3UsesAuthorize = str_contains($oauthFn, 'Authorize::class') && str_contains($oauthFn, 'AuthorizeComplete::class');
$f3NoDirectAuthSrvShortcut = !str_contains($oauthFn, 'completeAuthorizationRequest(');
$f3RefreshAndRevoke = str_contains($oauthFn, "'refresh_token'")
    && (bool) preg_match('/[\'"]token_type_hint[\'"]\s*=>\s*[\'"]refresh_token[\'"]/', $oauthFn);
$f8NoSilentFinfoSkip = !(bool) preg_match('/if\s*\(\s*class_exists\s*\(\s*[\'"]\\\\?finfo[\'"]\s*\)/', $uploadFn)
    && (bool) preg_match('/assertTrue\s*\(\s*class_exists\s*\(\s*[\'"]\\\\?finfo[\'"]\s*\)/', $uploadFn);

// W21-1: #[NoTransaction] on upload test + physical !is_file($spoofedPath) assertion before finally
$w21UploadNoTx = (bool) preg_match('/#\[NoTransaction\]\s*public\s+function\s+testChunkedAttachmentUploadAssemblyIntegrityAndRejectionBoundaries/', $authCode);
$spoofUnlinkMatched = (bool) preg_match('/assertFalse\s*\(\s*is_file\s*\(\s*\$spoofedPath\s*\)/', $uploadFn, $mUnlink, PREG_OFFSET_CAPTURE);
$uploadFinallyPos = strpos($uploadFn, 'finally');
$w21SpoofDiskUnlink = $spoofUnlinkMatched && $uploadFinallyPos !== false && $mUnlink[0][1] < $uploadFinallyPos;

// W21-4: Unconditional dashletsOptions check on both HTTP response AND MariaDB raw preferences.data
$w21ResetDashNoSilentIf = !(bool) preg_match('/if\s*\(\s*\$resetDashBody->dashletsOptions\s+instanceof\s+stdClass\s*\)/', $prefFn);
$w21ResetDashDbCheck = str_contains($prefFn, '$ownerRawAfterResetDash->dashletsOptions');

// W21-5: Consent denial, cross-client revoke, valid TokenRevoke access_token, admin deployToTeam + append merge
$w21ConsentDeny = (bool) preg_match('/[\'"]approved[\'"]\s*=>\s*[\'"]false[\'"]/', $oauthFn) && str_contains($oauthFn, 'access_denied');
$w21ValidAccessRevoke = preg_match_all('/[\'"]token_type_hint[\'"]\s*=>\s*[\'"]access_token[\'"]/', $oauthFn) >= 3
    && str_contains($oauthFn, 'crossClient');
$w21AdminDeployTeamAppend = (bool) preg_match('/action:\s*[\'"]deployToTeam[\'"]/', $prefFn)
    && (bool) preg_match('/[\'"]append[\'"]\s*=>\s*true/', $prefFn);

// W25-3: BUG-50 authenticates via real OAuth2 Bearer login (no in-memory ->setScopes()),
// and verify-live-bugs.php issues auth codes via real Authorize/AuthorizeComplete (no direct completeAuthorizationRequest()).
$w25Bug50NoSetScopes = !str_contains($bug50Fn, '->setScopes(')
    && str_contains($bug50Fn, 'reproBootBearerOAuthApp(');
$w25VlbNoDirectCompleteAuth = !str_contains($vlbCode, 'completeAuthorizationRequest(')
    && str_contains($reproIssueAuthCodeFn, 'OAuthAuthorizeEntryPoint::class')
    && str_contains($reproIssueAuthCodeFn, 'OAuthAuthorizeCompleteEntryPoint::class');

// W25-4 + W24 nits + Document.file relatedType alignment
$w25OAuthGuardBoundaries = str_contains($oauthGuardFn, 'Date::createToday()')
    && str_contains($oauthGuardFn, 'setExpirationDate(')
    && str_contains($oauthGuardFn, 'ClientSecret::STATUS_REVOKED')
    && str_contains($oauthGuardFn, 'OAuthServerControl::class')
    && str_contains($oauthGuardFn, 'AuthorizationCodeRepository::class')
    && str_contains($oauthGuardFn, 'RefreshTokenRepository::class')
    && str_contains($oauthGuardFn, 'User::TYPE_ADMIN')
    && str_contains($oauthGuardFn, 'checkAdmin()')
    && str_contains($oauthGuardFn, 'isPortal()')
    && str_contains($oauthGuardFn, "'Duplicate scopes.'");
$w25DocFileRelatedType = (bool) preg_match('/[\'"]relatedType[\'"]\s*=>\s*Document::ENTITY_TYPE/', $dataPrivacyFn)
    && !(bool) preg_match('/[\'"]parentType[\'"]\s*=>\s*Document::ENTITY_TYPE/', $dataPrivacyFn);

// W27-4,5,7,8b: Real OAuth EntryPoints\Token + AuthBuilderFactory Bearer dispatch (no withMethod('OAuth')),
// BUG-27 pre-change auth codes on Paths B & C, OAuthServerControl all-4-entity expiration (incl. ClientSecret & AccessToken),
// ClientType::Public secretless PKCE + bogus secret + Confidential omitted/empty secret + cross-client /oauth/token + inactive client /oauth/token/revoke.
$w27VlbRealOAuth = str_contains($reproCallOAuthTokenFn, 'OAuthTokenEntryPoint::class')
    && str_contains($reproCallOAuthTokenFn, 'new Application($applicationParams)')
    && str_contains($reproCallOAuthTokenFn, 'setupSystemUser()')
    && !str_contains($reproCallOAuthTokenFn, 'OAuthAuthorizationService')
    && str_contains($reproBootBearerFn, 'AuthBuilderFactory::class')
    && str_contains($reproBootBearerFn, '->process(')
    && !str_contains($reproBootBearerFn, "withMethod('OAuth')")
    && str_contains($reproTryBearerFn, 'AuthBuilderFactory::class')
    && str_contains($reproTryBearerFn, '->process(')
    && !str_contains($reproTryBearerFn, "withMethod('OAuth')");
$w27Bug27AllPreCodes = str_contains($bug27Fn, '$selfPreCodeStillWorks')
    && str_contains($bug27Fn, '$adminPreCodeStillWorks')
    && str_contains($bug27Fn, '$genPreCodeStillWorks');
$w27OAuthControlAll4 = str_contains($oauthGuardFn, '$reloadedExpSecret->isExpired()')
    && str_contains($oauthGuardFn, '$reloadedExpAccess->isExpired()')
    && str_contains($oauthGuardFn, '$reloadedExpAuthCode->isExpired()')
    && str_contains($oauthGuardFn, '$reloadedExpRefresh->isExpired()');
$w27OAuthBoundaries = str_contains($oauthGuardFn, 'ClientType::Public')
    && str_contains($oauthGuardFn, '$inactiveRevokeResp')
    && str_contains($oauthGuardFn, '$crossCodeResp')
    && str_contains($oauthGuardFn, '$crossRefreshResp')
    && str_contains($oauthGuardFn, '$omittedSecretTokenResp')
    && str_contains($oauthGuardFn, '$emptySecretRevokeResp');

$badReqHits = preg_match_all('/catch\s*\(\s*Forbidden\s*\|\s*BadRequest\s*\)|instanceof\s+BadRequest\b/', $bug49Fn);
$f1CatchesBadRequest = $badReqHits >= 3;
$c2Pos = strpos($bug49Fn, '$attackerErasor->erase(ExternalAccount::ENTITY_TYPE');
$a1Pos = strpos($bug49Fn, "'id' => \$superAdminEaId, 'enabled' => false");
$f1C2BeforeA1 = $c2Pos !== false && $a1Pos !== false && $c2Pos < $a1Pos;
$f4HasTeamDeploy = str_contains($bug50Fn, 'deployTemplateToTeam(')
    && str_contains($bug50Fn, 'postActionDeployToTeam(');

echo json_encode([
    'f3UsesAuthorize' => $f3UsesAuthorize,
    'f3NoDirectAuthSrvShortcut' => $f3NoDirectAuthSrvShortcut,
    'f3RefreshAndRevoke' => $f3RefreshAndRevoke,
    'f8NoSilentFinfoSkip' => $f8NoSilentFinfoSkip,
    'w21UploadNoTx' => $w21UploadNoTx,
    'w21SpoofDiskUnlink' => $w21SpoofDiskUnlink,
    'w21ResetDashNoSilentIf' => $w21ResetDashNoSilentIf,
    'w21ResetDashDbCheck' => $w21ResetDashDbCheck,
    'w21ConsentDeny' => $w21ConsentDeny,
    'w21ValidAccessRevoke' => $w21ValidAccessRevoke,
    'w21AdminDeployTeamAppend' => $w21AdminDeployTeamAppend,
    'w25Bug50NoSetScopes' => $w25Bug50NoSetScopes,
    'w25VlbNoDirectCompleteAuth' => $w25VlbNoDirectCompleteAuth,
    'w25OAuthGuardBoundaries' => $w25OAuthGuardBoundaries,
    'w25DocFileRelatedType' => $w25DocFileRelatedType,
    'w27VlbRealOAuth' => $w27VlbRealOAuth,
    'w27Bug27AllPreCodes' => $w27Bug27AllPreCodes,
    'w27OAuthControlAll4' => $w27OAuthControlAll4,
    'w27OAuthBoundaries' => $w27OAuthBoundaries,
    'f1CatchesBadRequest' => $f1CatchesBadRequest,
    'f1C2BeforeA1' => $f1C2BeforeA1,
    'f4HasTeamDeploy' => $f4HasTeamDeploy,
]);
'@
    $astProbeRaw37 = (@(& $toolchain.PhpBin -r $astProbePhp37 -- $authRegPath37 $vlbPath37 2>&1) -join "`n").Trim()
    $ast37 = $astProbeRaw37 | ConvertFrom-Json

    $ok37 = $qaRegParityOk37 -and $f2ImpactOk37 `
        -and [bool]$ast37.f3UsesAuthorize -and [bool]$ast37.f3NoDirectAuthSrvShortcut -and [bool]$ast37.f3RefreshAndRevoke `
        -and [bool]$ast37.f8NoSilentFinfoSkip `
        -and [bool]$ast37.w21UploadNoTx -and [bool]$ast37.w21SpoofDiskUnlink `
        -and [bool]$ast37.w21ResetDashNoSilentIf -and [bool]$ast37.w21ResetDashDbCheck `
        -and [bool]$ast37.w21ConsentDeny -and [bool]$ast37.w21ValidAccessRevoke -and [bool]$ast37.w21AdminDeployTeamAppend `
        -and [bool]$ast37.w25Bug50NoSetScopes -and [bool]$ast37.w25VlbNoDirectCompleteAuth `
        -and [bool]$ast37.w25OAuthGuardBoundaries -and [bool]$ast37.w25DocFileRelatedType `
        -and [bool]$ast37.w27VlbRealOAuth -and [bool]$ast37.w27Bug27AllPreCodes `
        -and [bool]$ast37.w27OAuthControlAll4 -and [bool]$ast37.w27OAuthBoundaries `
        -and [bool]$ast37.f1CatchesBadRequest -and [bool]$ast37.f1C2BeforeA1 `
        -and [bool]$ast37.f4HasTeamDeploy

    Add-HarnessTestResult `
        -Id 'T37-W20-1' `
        -Name 'Wave-20/21/25/27 AST impact mapping/parity, #[NoTransaction] disk unlink, real OAuth2/resetDashboard/deployToTeam & BUG-27/49/50 guards' `
        -Passed $ok37 `
        -Detail "qaRegAstParity=$qaRegParityOk37(unmapped=[$($unmappedQaReg37 -join ',')]), f2Impact=$f2ImpactOk37(miss=[$($f2Missing37 -join ';')]), w21(noTx=$($ast37.w21UploadNoTx),diskUnlink=$($ast37.w21SpoofDiskUnlink),resetDashNoIf=$($ast37.w21ResetDashNoSilentIf),resetDashDb=$($ast37.w21ResetDashDbCheck),consentDeny=$($ast37.w21ConsentDeny),accRevoke=$($ast37.w21ValidAccessRevoke),teamAppend=$($ast37.w21AdminDeployTeamAppend)), w25(bug50OAuth=$($ast37.w25Bug50NoSetScopes),vlbAuthEp=$($ast37.w25VlbNoDirectCompleteAuth),oauthGuards=$($ast37.w25OAuthGuardBoundaries),docRelType=$($ast37.w25DocFileRelatedType)), w27(vlbRealOAuth=$($ast37.w27VlbRealOAuth),bug27PreCodes=$($ast37.w27Bug27AllPreCodes),oauthCtrl4=$($ast37.w27OAuthControlAll4),oauthBounds=$($ast37.w27OAuthBoundaries)), f3(authEp=$($ast37.f3UsesAuthorize),noShortcut=$($ast37.f3NoDirectAuthSrvShortcut),refreshRevoke=$($ast37.f3RefreshAndRevoke)), f8NoFinfoSkip=$($ast37.f8NoSilentFinfoSkip), f1(badReq=$($ast37.f1CatchesBadRequest),c2BeforeA1=$($ast37.f1C2BeforeA1)), f4TeamDeploy=$($ast37.f4HasTeamDeploy)"
}
catch {
    Add-HarnessTestResult -Id 'T37-W20-1' -Name 'Wave-20/21/25/27 AST impact mapping/parity, #[NoTransaction] disk unlink, real OAuth2/resetDashboard/deployToTeam & BUG-27/49/50 guards' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T38 (W22-1,5,6,7,9): Wave-22 impact mapping (TransactionManager/User/Email/Note/FieldDuplicators/FieldProcessing/TwoFactor),
#                      AuthUpload Step 8 disk/job invariant, Test-QaLiveReproGate integrity evaluator,
#                      run-regression/http-smoke -SkipBuild fail-fast + package integrity, and BUG-05 try/finally hygiene
# ---------------------------------------------------------------------------
try {
    # W22-1 + W23-3: Resolve-VcImpactMapping coverage across 16 real ai-lab/hardening application paths with 0 safety fallback
    $w22Specs38 = @(
        @{
            Path = 'application/Espo/ORM/TransactionManager.php'
            Must = @(
                'tests/integration/Espo/QaRegression/ConcurrentWriteRegressionTest.php',
                'tests/integration/Espo/QaRegression/MultiProcessConcurrentWriteRegressionTest.php',
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Services/User.php'
            Must = @(
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php',
                'tests/integration/Espo/QaRegression/BackgroundJobsAndRestoreRegressionTest.php',
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Services/Email.php'
            Must = @(
                'tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Repositories/Email.php'
            Must = @(
                'tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Hooks/Email/Notifications.php'
            Must = @(
                'tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Services/Note.php'
            Must = @(
                'tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php',
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Entities/Note.php'
            Must = @(
                'tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php',
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Classes/FieldDuplicators/AttachmentMultiple.php'
            Must = @(
                'tests/integration/Espo/Attachment/RemoveDuplicateTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php',
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Classes/Record/Attachment/UpdateInputFilter.php'
            Must = @(
                'tests/integration/Espo/Attachment/RemoveDuplicateTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php',
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Classes/RecordHooks/Attachment/BeforeCreate.php'
            Must = @(
                'tests/integration/Espo/Attachment/RemoveDuplicateTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php',
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Core/FieldProcessing/File/Saver.php'
            Must = @(
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php',
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Core/FieldProcessing/EmailAddress/Saver.php'
            Must = @(
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php',
                'tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Core/Authentication/TwoFactor/Totp/TotpUserSetup.php'
            Must = @(
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php',
                'tests/integration/Espo/UserSecurity/RevokeAuthenticationTokensTest.php'
            )
        },
        @{
            Path = 'application/Espo/Tools/Email/SendService.php'
            Must = @(
                'tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php',
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Tools/EmailTemplate/Processor.php'
            Must = @(
                'tests/integration/Espo/Tools/EmailTemplate/ProcessorTest.php',
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php',
                'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php'
            )
        },
        @{
            Path = 'application/Espo/Core/Authentication/Authentication.php'
            Must = @(
                'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php',
                'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php'
            )
        }
    )
    $w22Missing38 = [System.Collections.Generic.List[string]]::new()
    foreach ($spec38 in $w22Specs38) {
        $imp38 = Resolve-VcImpactMapping -ChangedAppFiles @($spec38.Path) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $rel38 = @($imp38.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
        $fb38 = @($imp38.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count
        $miss38 = @($spec38.Must | Where-Object { $rel38 -notcontains $_ })
        if ($miss38.Count -gt 0 -or $fb38 -ne 0) {
            $w22Missing38.Add("$($spec38.Path)(miss=[$($miss38 -join ',')],fb=$fb38)")
        }
    }
    $w22ImpactOk38 = ($w22Missing38.Count -eq 0)

    # W22-6: Test-QaLiveReproGate pure evaluator + AST wiring in run-live-repros.ps1
    $hasGateFn38 = $null -ne (Get-Command -Name 'Test-QaLiveReproGate' -ErrorAction SilentlyContinue)
    $gateTestsOk38 = $false
    $gateDetail38 = 'missing'
    if ($hasGateFn38) {
        $gPass = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01', 'BUG-02') -ExpectAllReproduced -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 2; reproduced = 2; fixed = 0; errors = 0 }
            results = @(
                [PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' },
                [PSCustomObject]@{ bugId = 'BUG-02'; status = 'REPRODUCED' }
            )
        })
        $gFixedPass = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01') -ExpectAllFixed -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 1; reproduced = 0; fixed = 1; errors = 0 }
            results = @([PSCustomObject]@{ bugId = 'BUG-01'; status = 'FIXED' })
        })
        $gFixedFail = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01') -ExpectAllFixed -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 1; reproduced = 1; fixed = 0; errors = 0 }
            results = @([PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' })
        })
        $gSummaryMismatch = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01', 'BUG-02') -ExpectAllReproduced -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 2; reproduced = 2; fixed = 0; errors = 0 }
            results = @(
                [PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' },
                [PSCustomObject]@{ bugId = 'BUG-02'; status = 'FIXED' }
            )
        })
        $gBadStatus = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01') -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 1; reproduced = 0; fixed = 0; errors = 0 }
            results = @([PSCustomObject]@{ bugId = 'BUG-01'; status = 'SKIPPED' })
        })
        $gLowerStatus = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01') -ExpectAllReproduced -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 1; reproduced = 1; fixed = 0; errors = 0 }
            results = @([PSCustomObject]@{ bugId = 'BUG-01'; status = 'reproduced' })
        })
        $gMissingId = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01', 'BUG-02') -ExpectAllReproduced -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 1; reproduced = 1; fixed = 0; errors = 0 }
            results = @([PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' })
        })
        $gDupId = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01', 'BUG-02') -ExpectAllReproduced -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 2; reproduced = 2; fixed = 0; errors = 0 }
            results = @(
                [PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' },
                [PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' }
            )
        })
        $gUnexpectedId = Test-QaLiveReproGate -PhpExitCode 0 -ExpectedBugIds @('BUG-01') -ExpectAllReproduced -Report ([PSCustomObject]@{
            ok      = $true
            summary = [PSCustomObject]@{ total = 2; reproduced = 2; fixed = 0; errors = 0 }
            results = @(
                [PSCustomObject]@{ bugId = 'BUG-01'; status = 'REPRODUCED' },
                [PSCustomObject]@{ bugId = 'BUG-99'; status = 'REPRODUCED' }
            )
        })

        $rlrAst38 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-live-repros.ps1')
        $rlrCallsGate38 = @($rlrAst38.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Test-QaLiveReproGate'
        }, $true)).Count -ge 1

        # W23-1: verify-change.ps1 also routes through Test-QaLiveReproGate & Resolve-VcLiveBugTransition (fail-closed on corrupted/lowercase/dup statuses)
        $vcPath38 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $vcAst38 = Parse-PowerShellAst -ScriptPath $vcPath38
        $vcCallsGate38 = @($vcAst38.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Test-QaLiveReproGate'
        }, $true)).Count -ge 1
        $vcStateFn38 = Get-AstFunctionDefinition -ScriptPath $vcPath38 -FunctionName 'Get-VcLiveReproRunnerState'
        $vcTransFn38 = Get-AstFunctionDefinition -ScriptPath $vcPath38 -FunctionName 'Resolve-VcLiveBugTransition'
        $vcGateRuntimeOk38 = $false
        if ($null -ne $vcStateFn38 -and $null -ne $vcTransFn38) {
            $vcEval38 = & {
                Invoke-Expression $vcStateFn38.Extent.Text
                Invoke-Expression $vcTransFn38.Extent.Text
                $stSkipped = Get-VcLiveReproRunnerState -ExpectedBugIds @('BUG-48') -RefDescription 'TargetRef(t)' -Report ([PSCustomObject]@{
                    _exitCode = 0; ok = $true
                    summary = [PSCustomObject]@{ total = 1; reproduced = 0; fixed = 0; errors = 0 }
                    results = @([PSCustomObject]@{ bugId = 'BUG-48'; status = 'SKIPPED' })
                })
                $stDup = Get-VcLiveReproRunnerState -ExpectedBugIds @('BUG-48') -RefDescription 'TargetRef(t)' -Report ([PSCustomObject]@{
                    _exitCode = 0; ok = $true
                    summary = [PSCustomObject]@{ total = 2; reproduced = 1; fixed = 1; errors = 0 }
                    results = @(
                        [PSCustomObject]@{ bugId = 'BUG-48'; status = 'REPRODUCED' },
                        [PSCustomObject]@{ bugId = 'BUG-48'; status = 'FIXED' }
                    )
                })
                $stLower = Get-VcLiveReproRunnerState -ExpectedBugIds @('BUG-48') -RefDescription 'TargetRef(t)' -Report ([PSCustomObject]@{
                    _exitCode = 0; ok = $true
                    summary = [PSCustomObject]@{ total = 1; reproduced = 0; fixed = 1; errors = 0 }
                    results = @([PSCustomObject]@{ bugId = 'BUG-48'; status = 'fixed' })
                })
                $stSumDrift = Get-VcLiveReproRunnerState -ExpectedBugIds @('BUG-48') -RefDescription 'TargetRef(t)' -Report ([PSCustomObject]@{
                    _exitCode = 0; ok = $true
                    summary = [PSCustomObject]@{ total = 1; reproduced = 0; fixed = 1; errors = 0 }
                    results = @([PSCustomObject]@{ bugId = 'BUG-48'; status = 'REPRODUCED' })
                })
                $trSkip = Resolve-VcLiveBugTransition -BaseStatus 'FIXED' -TargetStatus 'SKIPPED' -IsExplicitBug $false
                $trLower = Resolve-VcLiveBugTransition -BaseStatus 'FIXED' -TargetStatus 'fixed' -IsExplicitBug $false
                $trStillOpenAuto = Resolve-VcLiveBugTransition -BaseStatus 'REPRODUCED' -TargetStatus 'REPRODUCED' -IsExplicitBug $false
                $trStillOpenExpl = Resolve-VcLiveBugTransition -BaseStatus 'REPRODUCED' -TargetStatus 'REPRODUCED' -IsExplicitBug $true
                return [PSCustomObject]@{
                    SkipErr      = (-not [string]::IsNullOrWhiteSpace($stSkipped.RunnerError)) -and $stSkipped.HasFailureSignal
                    DupErr       = (-not [string]::IsNullOrWhiteSpace($stDup.RunnerError)) -and $stDup.HasFailureSignal
                    LowerErr     = (-not [string]::IsNullOrWhiteSpace($stLower.RunnerError)) -and $stLower.HasFailureSignal
                    SumDriftErr  = (-not [string]::IsNullOrWhiteSpace($stSumDrift.RunnerError)) -and $stSumDrift.HasFailureSignal
                    TrSkipFail   = ($trSkip.Verdict -ceq 'ERROR') -and (-not $trSkip.TransitionOk)
                    TrLowerFail  = ($trLower.Verdict -ceq 'ERROR') -and (-not $trLower.TransitionOk)
                    TrAutoOpenOk = ($trStillOpenAuto.Verdict -ceq 'STILL_OPEN') -and $trStillOpenAuto.TransitionOk
                    TrExplFail   = ($trStillOpenExpl.Verdict -ceq 'NOT_FIXED') -and (-not $trStillOpenExpl.TransitionOk)
                }
            }
            $vcGateRuntimeOk38 = $vcEval38.SkipErr -and $vcEval38.DupErr -and $vcEval38.LowerErr -and $vcEval38.SumDriftErr `
                -and $vcEval38.TrSkipFail -and $vcEval38.TrLowerFail -and $vcEval38.TrAutoOpenOk -and $vcEval38.TrExplFail
        }

        $gateTestsOk38 = $gPass.RunnerClean -and $gPass.GatePassed `
            -and $gFixedPass.RunnerClean -and $gFixedPass.GatePassed `
            -and $gFixedFail.RunnerClean -and (-not $gFixedFail.GatePassed) `
            -and (-not $gSummaryMismatch.RunnerClean) -and (-not $gSummaryMismatch.GatePassed) `
            -and (-not $gBadStatus.RunnerClean) -and (-not $gBadStatus.GatePassed) `
            -and (-not $gLowerStatus.RunnerClean) -and (-not $gLowerStatus.GatePassed) `
            -and (-not $gMissingId.RunnerClean) -and (-not $gMissingId.GatePassed) `
            -and (-not $gDupId.RunnerClean) -and (-not $gDupId.GatePassed) `
            -and (-not $gUnexpectedId.RunnerClean) -and (-not $gUnexpectedId.GatePassed) `
            -and $rlrCallsGate38 -and $vcCallsGate38 -and $vcGateRuntimeOk38
        $gateDetail38 = "pass=$($gPass.GatePassed),fixPass=$($gFixedPass.GatePassed),fixFail=$(-not $gFixedFail.GatePassed),sumMis=$(-not $gSummaryMismatch.RunnerClean),badSt=$(-not $gBadStatus.RunnerClean),lowerSt=$(-not $gLowerStatus.RunnerClean),missId=$(-not $gMissingId.RunnerClean),dupId=$(-not $gDupId.RunnerClean),unexpId=$(-not $gUnexpectedId.RunnerClean),rlrWired=$rlrCallsGate38,vcWired=$vcCallsGate38,vcRt=$vcGateRuntimeOk38"
    }

    # W22-7 + W23-2: Runtime tests of shared Assert-QaBuildPackageIntegrity (missing dir, each of 5 files missing, isOverlay=true, corrupt meta, valid pkg)
    # + AST wiring across run-regression.ps1, http-smoke.ps1, and run-live-repros.ps1
    $t38PkgTmp = Join-Path $tmpRoot ("qa-harness-t38-pkg-" + [guid]::NewGuid().ToString('N'))
    $pkgRtOk38 = $false
    $pkgRtDetail38 = ''
    try {
        New-Item -ItemType Directory -Path $t38PkgTmp -Force | Out-Null
        $reqFiles38 = @(
            'bootstrap.php',
            'public\api\v1\index.php',
            'vendor\autoload.php',
            'install\core\Installer.php',
            'application\Espo\Resources\defaults\config.php'
        )
        $validPkgDir38 = Join-Path $t38PkgTmp 'valid-pkg'
        foreach ($rf in $reqFiles38) {
            $dst = Join-Path $validPkgDir38 $rf
            New-Item -ItemType Directory -Path (Split-Path -Parent $dst) -Force | Out-Null
            Set-Content -LiteralPath $dst -Value '<?php' -Encoding UTF8
        }
        [System.IO.File]::WriteAllText((Join-Path $validPkgDir38 '.qa-build-meta.json'), '{"headSha":"abc","dirtyAppInstall":false,"isOverlay":false,"builtAtUtc":"2026-11-30T00:00:00Z"}', [System.Text.UTF8Encoding]::new($false))

        $missingDirThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir (Join-Path $t38PkgTmp 'no-such-dir') -RejectOverlay } catch { $missingDirThrew38 = $true }

        $eachFileMissThrew38 = $true
        foreach ($rf in $reqFiles38) {
            $subDir = Join-Path $t38PkgTmp ("miss-" + ($rf -replace '[\\/.]', '_'))
            foreach ($rf2 in $reqFiles38) {
                if ($rf2 -eq $rf) { continue }
                $dst2 = Join-Path $subDir $rf2
                New-Item -ItemType Directory -Path (Split-Path -Parent $dst2) -Force | Out-Null
                Set-Content -LiteralPath $dst2 -Value '<?php' -Encoding UTF8
            }
            $threwThis = $false
            try { Assert-QaBuildPackageIntegrity -PackageDir $subDir -RejectOverlay } catch { $threwThis = ($_.Exception.Message -like "*$rf*") }
            if (-not $threwThis) { $eachFileMissThrew38 = $false }
        }

        $overlayPkgDir38 = Join-Path $t38PkgTmp 'overlay-pkg'
        foreach ($rf in $reqFiles38) {
            $dst3 = Join-Path $overlayPkgDir38 $rf
            New-Item -ItemType Directory -Path (Split-Path -Parent $dst3) -Force | Out-Null
            Set-Content -LiteralPath $dst3 -Value '<?php' -Encoding UTF8
        }
        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{"headSha":"abc","isOverlay":true}', [System.Text.UTF8Encoding]::new($false))
        $overlayThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $overlayThrew38 = ($_.Exception.Message -like '*isOverlay*') }

        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{"headSha":"abc","isOverlay":"true"}', [System.Text.UTF8Encoding]::new($false))
        $overlayStrThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $overlayStrThrew38 = ($_.Exception.Message -like '*isOverlay*') }

        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{not-json', [System.Text.UTF8Encoding]::new($false))
        $corruptMetaThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $corruptMetaThrew38 = $true }

        # W24-1 + W25-2: Missing .qa-build-meta.json, empty {}, omitted isOverlay, blank headSha, or non-bool dirtyAppInstall MUST ALL fail closed under -RejectOverlay
        Remove-Item -LiteralPath (Join-Path $overlayPkgDir38 '.qa-build-meta.json') -Force
        $missingMetaThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $missingMetaThrew38 = ($_.Exception.Message -like '*.qa-build-meta.json*') }

        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{}', [System.Text.UTF8Encoding]::new($false))
        $emptyMetaObjThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $emptyMetaObjThrew38 = ($_.Exception.Message -like '*isOverlay*') }

        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{"headSha":"abc","dirtyAppInstall":false}', [System.Text.UTF8Encoding]::new($false))
        $omittedOverlayThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $omittedOverlayThrew38 = ($_.Exception.Message -like '*isOverlay*') }

        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{"headSha":"","dirtyAppInstall":false,"isOverlay":false}', [System.Text.UTF8Encoding]::new($false))
        $emptyHeadThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $emptyHeadThrew38 = ($_.Exception.Message -like '*headSha*') }

        [System.IO.File]::WriteAllText((Join-Path $overlayPkgDir38 '.qa-build-meta.json'), '{"headSha":"abc","dirtyAppInstall":0,"isOverlay":false}', [System.Text.UTF8Encoding]::new($false))
        $badDirtyTypeThrew38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $overlayPkgDir38 -RejectOverlay } catch { $badDirtyTypeThrew38 = ($_.Exception.Message -like '*dirtyAppInstall*') }

        $w25MetaFailClosedOk38 = $emptyMetaObjThrew38 -and $omittedOverlayThrew38 -and $emptyHeadThrew38 -and $badDirtyTypeThrew38

        # W24-1b: Shared Write-QaOverlayBuildMeta + real Build-VcOverlayPackage (RefSha != HeadSha AND dirty-tree RefSha == HeadSha) must stamp isOverlay=true and fail Assert-QaBuildPackageIntegrity -RejectOverlay
        $hasOverlayWriter38 = $null -ne (Get-Command -Name 'Write-QaOverlayBuildMeta' -ErrorAction SilentlyContinue)
        $vcOverlayMarkedOk38 = $false
        $producersWired38 = $false
        if ($hasOverlayWriter38) {
            $ovlRepo38 = Join-Path $t38PkgTmp 'ovl-repo'
            $ovlBasePkg38 = Join-Path $t38PkgTmp 'ovl-base-pkg'
            $ovlDestDiff38 = Join-Path $t38PkgTmp 'ovl-dest-diff'
            $ovlDestDirty38 = Join-Path $t38PkgTmp 'ovl-dest-dirty'
            New-Item -ItemType Directory -Path (Join-Path $ovlRepo38 'application\Espo\Resources\defaults'), (Join-Path $ovlRepo38 'install\core'), (Join-Path $ovlRepo38 'public\api\v1') -Force | Out-Null
            $prevNativeOvl38 = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $null = & git -C $ovlRepo38 init -q 2>&1
                $null = & git -C $ovlRepo38 config user.email 'qa@test.local' 2>&1
                $null = & git -C $ovlRepo38 config user.name 'QA' 2>&1
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'bootstrap.php'), "<?php // V1`n", [System.Text.UTF8Encoding]::new($false))
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'index.php'), "<?php // IDX_V1`n", [System.Text.UTF8Encoding]::new($false))
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'public\api\v1\index.php'), "<?php // PUB_V1`n", [System.Text.UTF8Encoding]::new($false))
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'install\core\Installer.php'), "<?php // I1`n", [System.Text.UTF8Encoding]::new($false))
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'application\Espo\Resources\defaults\config.php'), "<?php return ['version'=>'@@version'];`n", [System.Text.UTF8Encoding]::new($false))
                $null = & git -C $ovlRepo38 add -A 2>&1
                $null = & git -C $ovlRepo38 commit -q -m 'v1' 2>&1
                $ovlSha1 = ((& git -C $ovlRepo38 rev-parse HEAD 2>&1) -join '').Trim()
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'bootstrap.php'), "<?php // V2`n", [System.Text.UTF8Encoding]::new($false))
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'index.php'), "<?php // IDX_V2`n", [System.Text.UTF8Encoding]::new($false))
                [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'public\api\v1\index.php'), "<?php // PUB_V2`n", [System.Text.UTF8Encoding]::new($false))
                $null = & git -C $ovlRepo38 add -A 2>&1
                $null = & git -C $ovlRepo38 commit -q -m 'v2' 2>&1
                $ovlSha2 = ((& git -C $ovlRepo38 rev-parse HEAD 2>&1) -join '').Trim()
            }
            finally {
                $PSNativeCommandUseErrorActionPreference = $prevNativeOvl38
            }

            foreach ($rf in $reqFiles38) {
                $dstB = Join-Path $ovlBasePkg38 $rf
                New-Item -ItemType Directory -Path (Split-Path -Parent $dstB) -Force | Out-Null
                Set-Content -LiteralPath $dstB -Value '<?php' -Encoding UTF8
            }
            [System.IO.File]::WriteAllText((Join-Path $ovlBasePkg38 'index.php'), "<?php // IDX_V2`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $ovlBasePkg38 'public\api\v1\index.php'), "<?php // PUB_V2`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $ovlBasePkg38 '.qa-build-meta.json'), "{`"headSha`":`"$ovlSha2`",`"isOverlay`":false}", [System.Text.UTF8Encoding]::new($false))

            $fnVcGit38 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcGit'
            $fnVcBlob38 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Export-VcGitBlob'
            $fnVcObj38 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Test-VcGitObjectExists'
            $fnVcBuildOvl38 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Build-VcOverlayPackage'
            if ($fnVcGit38 -and $fnVcBlob38 -and $fnVcObj38 -and $fnVcBuildOvl38) {
                $ovlTest38 = & {
                    $repoRoot = $ovlRepo38
                    function Write-VcLog { param([string]$Message, [string]$Color = 'White') }
                    Invoke-Expression $fnVcGit38.Extent.Text
                    Invoke-Expression $fnVcBlob38.Extent.Text
                    Invoke-Expression $fnVcObj38.Extent.Text
                    Invoke-Expression $fnVcBuildOvl38.Extent.Text

                    # Case A: RefSha != HeadSha on clean tree -> must write isOverlay=true, overlay public/ & index.php, & fail -RejectOverlay
                    Build-VcOverlayPackage -RefSha $ovlSha1 -HeadSha $ovlSha2 -BasePackageDir $ovlBasePkg38 -DestinationDir $ovlDestDiff38 -EspoVersion '10.1.4'
                    $diffMeta = Get-Content -LiteralPath (Join-Path $ovlDestDiff38 '.qa-build-meta.json') -Raw -Encoding UTF8 | ConvertFrom-Json
                    $diffRejected = $false
                    try { Assert-QaBuildPackageIntegrity -PackageDir $ovlDestDiff38 -RejectOverlay } catch { $diffRejected = ($_.Exception.Message -like '*isOverlay*') }
                    $diffPubOverlaid = ((Get-Content -LiteralPath (Join-Path $ovlDestDiff38 'public\api\v1\index.php') -Raw) -match 'PUB_V1') `
                        -and ((Get-Content -LiteralPath (Join-Path $ovlDestDiff38 'index.php') -Raw) -match 'IDX_V1')

                    # Case B: RefSha == HeadSha on DIRTY public/api/v1/index.php -> must scrub back to PUB_V2, write isOverlay=true, & fail -RejectOverlay
                    [System.IO.File]::WriteAllText((Join-Path $ovlRepo38 'public\api\v1\index.php'), "<?php // PUB_DIRTY`n", [System.Text.UTF8Encoding]::new($false))
                    [System.IO.File]::WriteAllText((Join-Path $ovlBasePkg38 'public\api\v1\index.php'), "<?php // PUB_DIRTY`n", [System.Text.UTF8Encoding]::new($false))
                    Build-VcOverlayPackage -RefSha $ovlSha2 -HeadSha $ovlSha2 -BasePackageDir $ovlBasePkg38 -DestinationDir $ovlDestDirty38 -EspoVersion '10.1.4'
                    $dirtyMeta = Get-Content -LiteralPath (Join-Path $ovlDestDirty38 '.qa-build-meta.json') -Raw -Encoding UTF8 | ConvertFrom-Json
                    $dirtyRejected = $false
                    try { Assert-QaBuildPackageIntegrity -PackageDir $ovlDestDirty38 -RejectOverlay } catch { $dirtyRejected = ($_.Exception.Message -like '*isOverlay*') }
                    $dirtyPubScrubbed = ((Get-Content -LiteralPath (Join-Path $ovlDestDirty38 'public\api\v1\index.php') -Raw) -match 'PUB_V2')

                    return [PSCustomObject]@{
                        DiffOk  = ($diffMeta.isOverlay -is [bool]) -and $diffMeta.isOverlay -and $diffRejected -and $diffPubOverlaid
                        DirtyOk = ($dirtyMeta.isOverlay -is [bool]) -and $dirtyMeta.isOverlay -and $dirtyRejected -and $dirtyPubScrubbed
                    }
                }
                $vcOverlayMarkedOk38 = $ovlTest38.DiffOk -and $ovlTest38.DirtyOk
            }

            $checkOverlayWriterAst38 = {
                param([string]$ScriptPath, [int]$MinCalls)
                $astW = Parse-PowerShellAst -ScriptPath $ScriptPath
                return (@($astW.FindAll({
                    param($n)
                    $n -is [System.Management.Automation.Language.CommandAst] -and
                    $n.GetCommandName() -eq 'Write-QaOverlayBuildMeta'
                }, $true)).Count -ge $MinCalls)
            }
            $producersWired38 = (& $checkOverlayWriterAst38 (Join-Path $PSScriptRoot 'verify-change.ps1') 1) `
                -and (& $checkOverlayWriterAst38 (Join-Path $PSScriptRoot 'verify-repro.ps1') 2) `
                -and (& $checkOverlayWriterAst38 (Join-Path $PSScriptRoot 'run-live-repros.ps1') 2)
        }

        $validPkgPassed38 = $false
        try { Assert-QaBuildPackageIntegrity -PackageDir $validPkgDir38 -RejectOverlay; $validPkgPassed38 = $true } catch { $validPkgPassed38 = $false }

        # W25-1: run-regression.ps1 Step 5 must check occupied $HttpPort BEFORE Reset-QaDatabase($InstallDbName) and $smokeDir wipe/copy,
        # and its finally block must clean up $smokeDir via Remove-QaDirectorySafe
        $rrAst38 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'run-regression.ps1')
        $rrCmds38 = @($rrAst38.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] }, $true))
        $rrPortCheckOffset38 = (@($rrCmds38 | Where-Object { $_.GetCommandName() -eq 'Test-TcpPortOpen' -and ($_.Extent.Text -match '\$HttpPort') } | ForEach-Object { [int]$_.Extent.StartOffset } | Sort-Object) | Select-Object -First 1)
        $rrInstallResetOffset38 = (@($rrCmds38 | Where-Object { $_.GetCommandName() -eq 'Reset-QaDatabase' -and ($_.Extent.Text -match '\$InstallDbName') } | ForEach-Object { [int]$_.Extent.StartOffset } | Sort-Object) | Select-Object -First 1)
        $rrSmokeMirrorOffset38 = (@($rrCmds38 | Where-Object { $_.GetCommandName() -eq 'Invoke-QaRobocopy' -and ($_.Extent.Text -match '\$smokeDir') } | ForEach-Object { [int]$_.Extent.StartOffset } | Sort-Object) | Select-Object -First 1)
        $rrTryBlocks38 = @($rrAst38.FindAll({ param($n) $n -is [System.Management.Automation.Language.TryStatementAst] -and $null -ne $n.Finally }, $true))
        $rrFinallyCleansSmoke38 = $false
        foreach ($tb38 in $rrTryBlocks38) {
            $finRem38 = @($tb38.Finally.FindAll({
                param($n)
                $n -is [System.Management.Automation.Language.CommandAst] -and
                $n.GetCommandName() -eq 'Remove-QaDirectorySafe' -and
                ($n.Extent.Text -match '\$smokeDir')
            }, $true))
            if ($finRem38.Count -ge 1) { $rrFinallyCleansSmoke38 = $true }
        }
        $rrPortOrderOk38 = ($null -ne $rrPortCheckOffset38) -and ($null -ne $rrInstallResetOffset38) -and ($null -ne $rrSmokeMirrorOffset38) `
            -and ($rrPortCheckOffset38 -lt $rrInstallResetOffset38) -and ($rrPortCheckOffset38 -lt $rrSmokeMirrorOffset38)
        # W27-1 + AUDIT-02: BOTH run-regression.ps1 AND http-smoke.ps1 must isolate $smokeDir per PID + runId
        $rrSmokeAssign38 = @($rrAst38.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$smokeDir'
        }, $true))
        $rrSmokeIsolated38 = ($rrSmokeAssign38.Count -ge 1) -and (@($rrSmokeAssign38 | Where-Object { $_.Right.Extent.Text -match '\$PID' -and $_.Right.Extent.Text -match '\$runId' }).Count -ge 1)
        $hsAst38 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'http-smoke.ps1')
        $hsSmokeAssign38 = @($hsAst38.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$smokeDir'
        }, $true))
        $hsSmokeIsolated38 = ($hsSmokeAssign38.Count -ge 1) -and (@($hsSmokeAssign38 | Where-Object { $_.Right.Extent.Text -match '\$PID' -and $_.Right.Extent.Text -match '\$runId' }).Count -ge 1)
        $rrSmokeHygieneOk38 = $rrPortOrderOk38 -and $rrFinallyCleansSmoke38 -and $rrSmokeIsolated38 -and $hsSmokeIsolated38

        # W27-2: Shared Get-QaOverlayPathspecs + Test-QaOverlayPath across all 4 scripts & fail-closed Get-QaRepoBuildFingerprint
        $hasOverlaySpecFn38 = ($null -ne (Get-Command -Name 'Get-QaOverlayPathspecs' -ErrorAction SilentlyContinue)) -and ($null -ne (Get-Command -Name 'Test-QaOverlayPath' -ErrorAction SilentlyContinue))
        $overlaySpecOk38 = $false
        if ($hasOverlaySpecFn38) {
            $specs38 = @(Get-QaOverlayPathspecs)
            $overlaySpecOk38 = ($specs38 -contains 'public/') -and ($specs38 -contains 'index.php') -and ($specs38 -contains '.htaccess') -and ($specs38 -contains 'web.config') `
                -and (Test-QaOverlayPath -Path 'public/api/v1/index.php') `
                -and (Test-QaOverlayPath -Path 'index.php') `
                -and (Test-QaOverlayPath -Path '.htaccess') `
                -and (Test-QaOverlayPath -Path 'web.config') `
                -and (Test-QaOverlayPath -Path 'client/res/templates/record.tpl') `
                -and (Test-QaOverlayPath -Path 'html/main.html') `
                -and (Test-QaOverlayPath -Path 'bin/command') `
                -and (Test-QaOverlayPath -Path 'application/Espo/Core/Application.php') `
                -and (-not (Test-QaOverlayPath -Path 'tests/unit/DummyTest.php')) `
                -and (-not (Test-QaOverlayPath -Path 'docs/QA.md')) `
                -and (-not (Test-QaOverlayPath -Path 'client/src/views/main.js')) `
                -and (-not (Test-QaOverlayPath -Path 'composer.lock'))
        }
        $fpFailClosedOk38 = $false
        $corruptGitDir38 = Join-Path $t38PkgTmp 'corrupt-git'
        New-Item -ItemType Directory -Path (Join-Path $corruptGitDir38 'application\Espo\Resources\defaults'), (Join-Path $corruptGitDir38 'install\core'), (Join-Path $corruptGitDir38 'public\api\v1'), (Join-Path $corruptGitDir38 'vendor\composer') -Force | Out-Null
        $prevNativeFp38 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $null = & git -C $corruptGitDir38 init -q 2>&1
            $null = & git -C $corruptGitDir38 config user.email 'qa@test.local' 2>&1
            $null = & git -C $corruptGitDir38 config user.name 'QA' 2>&1
            [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'bootstrap.php'), "<?php`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'install\core\Installer.php'), "<?php`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'application\Espo\Resources\defaults\config.php'), "<?php return ['version'=>'@@version'];`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'public\api\v1\index.php'), "<?php`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 '.htaccess'), "KeepMe`n# {#dev}`nDevOnly`n# {/dev}`nEndMe`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'composer.lock'), '{}', [System.Text.UTF8Encoding]::new($false))
            $null = & git -C $corruptGitDir38 add -A 2>&1
            $null = & git -C $corruptGitDir38 commit -q -m 'init' 2>&1
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNativeFp38
        }
        [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'vendor\autoload.php'), "<?php`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $corruptGitDir38 'vendor\composer\installed.json'), '{}', [System.Text.UTF8Encoding]::new($false))
        $fpGood38 = Get-QaRepoBuildFingerprint -RepoRoot $corruptGitDir38

        # Build a clean matching synthetic package + meta so we can test both .htaccess mtime staleness AND git-status failure fail-closed!
        $fpPkg38 = Join-Path $t38PkgTmp 'fp-pkg'
        foreach ($rf in $reqFiles38) {
            $dstFp = Join-Path $fpPkg38 $rf
            New-Item -ItemType Directory -Path (Split-Path -Parent $dstFp) -Force | Out-Null
            Set-Content -LiteralPath $dstFp -Value '<?php' -Encoding UTF8
        }
        $fpBuiltUtc38 = [DateTime]::UtcNow.AddSeconds(5)
        $fpMetaObj38 = [ordered]@{
            headSha             = $fpGood38.HeadSha
            treeHash            = $fpGood38.TreeHash
            dirtyAppInstall     = $false
            dirtySignature      = ''
            composerLockHash    = $fpGood38.ComposerLockHash
            vendorInstalledHash = $fpGood38.VendorInstalledHash
            isOverlay           = $false
            builtAtUtc          = $fpBuiltUtc38.ToString('o')
        }
        [System.IO.File]::WriteAllText((Join-Path $fpPkg38 '.qa-build-meta.json'), ($fpMetaObj38 | ConvertTo-Json -Depth 4), [System.Text.UTF8Encoding]::new($false))
        $staleBefore38 = Test-QaBuildPackageStale -RepoRootPath $corruptGitDir38 -PackageDirPath $fpPkg38
        # Touch .htaccess newer than builtAtUtc -> MUST detect staleness even without git dirty delta!
        (Get-Item -LiteralPath (Join-Path $corruptGitDir38 '.htaccess')).LastWriteTimeUtc = $fpBuiltUtc38.AddSeconds(10)
        $staleAfterHtMtime38 = Test-QaBuildPackageStale -RepoRootPath $corruptGitDir38 -PackageDirPath $fpPkg38
        (Get-Item -LiteralPath (Join-Path $corruptGitDir38 '.htaccess')).LastWriteTimeUtc = $fpBuiltUtc38.AddSeconds(-30)
        # Corrupt .git/index so rev-parse HEAD^{commit} & HEAD^{tree} SUCCEED while git status --porcelain FAILS!
        [System.IO.File]::WriteAllBytes((Join-Path $corruptGitDir38 '.git\index'), [byte[]]@(0xFF, 0x00, 0xDE, 0xAD, 0xBE, 0xEF))
        $fpStatusFail38 = Get-QaRepoBuildFingerprint -RepoRoot $corruptGitDir38
        $staleOnGitFail38 = Test-QaBuildPackageStale -RepoRootPath $corruptGitDir38 -PackageDirPath $fpPkg38
        $dirtyOverlayThrew38 = $false
        try {
            $null = Get-QaDirtyOverlayPaths -RepoRoot $corruptGitDir38
        }
        catch {
            $dirtyOverlayThrew38 = $true
        }

        # Also test Format-QaOverlayExportedFile with leading './.htaccess' strips # {#dev}...{/dev} cleanly
        $htFmtFile38 = Join-Path $t38PkgTmp 'fmt-htaccess'
        [System.IO.File]::WriteAllText($htFmtFile38, "Line1`n# {#dev}`nSecretDevRule`n# {/dev}`nLine2`n", [System.Text.UTF8Encoding]::new($false))
        Format-QaOverlayExportedFile -RelativePath './.htaccess' -DestinationPath $htFmtFile38 -EspoVersion '10.1.4'
        $htFmtOut38 = Get-Content -LiteralPath $htFmtFile38 -Raw -Encoding UTF8
        $htFmtOk38 = ($htFmtOut38 -match 'Line1') -and ($htFmtOut38 -match 'Line2') -and ($htFmtOut38 -notmatch 'SecretDevRule')

        # Also test Sync-VcUnitWorkDirAppOverlay mirrors client/res + LICENSE.txt AND deletes TargetRef-only public/ & web.config
        $fnVcSync38 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Sync-VcUnitWorkDirAppOverlay'
        $vcSyncOvlOk38 = $false
        if ($null -ne $fnVcSync38) {
            $syncSrc38 = Join-Path $t38PkgTmp 'sync-src'
            $syncDst38 = Join-Path $t38PkgTmp 'sync-dst'
            New-Item -ItemType Directory -Path (Join-Path $syncSrc38 'application'), (Join-Path $syncSrc38 'client\res') -Force | Out-Null
            New-Item -ItemType Directory -Path (Join-Path $syncDst38 'application'), (Join-Path $syncDst38 'public\extra') -Force | Out-Null
            [System.IO.File]::WriteAllText((Join-Path $syncSrc38 'application\a.php'), "<?php // A`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncSrc38 'client\res\t.tpl'), "TPL_BASE", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncSrc38 'LICENSE.txt'), "LIC_BASE", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncDst38 'public\extra\target-only.php'), "<?php // LEAK`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncDst38 'web.config'), "<target-only/>", [System.Text.UTF8Encoding]::new($false))
            & {
                Invoke-Expression $fnVcSync38.Extent.Text
                Sync-VcUnitWorkDirAppOverlay -SourcePackageDir $syncSrc38 -UnitWorkDir $syncDst38
            }
            $vcSyncOvlOk38 = (Test-Path -LiteralPath (Join-Path $syncDst38 'client\res\t.tpl') -PathType Leaf) `
                -and (Test-Path -LiteralPath (Join-Path $syncDst38 'LICENSE.txt') -PathType Leaf) `
                -and (-not (Test-Path -LiteralPath (Join-Path $syncDst38 'public'))) `
                -and (-not (Test-Path -LiteralPath (Join-Path $syncDst38 'web.config')))
        }

        $fpFailClosedOk38 = $fpGood38.GitAvailable -and (-not $staleBefore38) -and $staleAfterHtMtime38 `
            -and (-not [bool]$fpStatusFail38.GitAvailable) -and $staleOnGitFail38 -and $dirtyOverlayThrew38 -and $htFmtOk38 -and $vcSyncOvlOk38

        $overlayWiredAll38 = $true
        foreach ($ovScript in @('common.ps1', 'verify-change.ps1', 'run-live-repros.ps1', 'verify-repro.ps1')) {
            $ovAst = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $ovScript)
            $usesSpec = @($ovAst.FindAll({
                param($n)
                $n -is [System.Management.Automation.Language.CommandAst] -and ($n.GetCommandName() -in @('Get-QaOverlayPathspecs', 'Test-QaOverlayPath'))
            }, $true)).Count -ge 1
            if (-not $usesSpec) { $overlayWiredAll38 = $false }
        }

        $pkgRtOk38 = $missingDirThrew38 -and $eachFileMissThrew38 -and $overlayThrew38 -and $overlayStrThrew38 -and $corruptMetaThrew38 -and $missingMetaThrew38 -and $w25MetaFailClosedOk38 -and $vcOverlayMarkedOk38 -and $producersWired38 -and $validPkgPassed38 -and $rrSmokeHygieneOk38 -and $overlaySpecOk38 -and $fpFailClosedOk38 -and $overlayWiredAll38
        $pkgRtDetail38 = "missDir=$missingDirThrew38,miss5=$eachFileMissThrew38,ovl=$overlayThrew38,ovlStr=$overlayStrThrew38,corrupt=$corruptMetaThrew38,missMeta=$missingMetaThrew38,strictMeta=$w25MetaFailClosedOk38,vcOvl=$vcOverlayMarkedOk38,prodWired=$producersWired38,rrSmoke=$rrSmokeHygieneOk38(ord=$rrPortOrderOk38,fin=$rrFinallyCleansSmoke38,rrIso=$rrSmokeIsolated38,hsIso=$hsSmokeIsolated38),ovlSpec=$overlaySpecOk38,fpFailClosed=$fpFailClosedOk38(dirtyThrow=$dirtyOverlayThrew38),ovlWired=$overlayWiredAll38,valid=$validPkgPassed38"
    }
    finally {
        Remove-Item -LiteralPath $t38PkgTmp -Recurse -Force -ErrorAction SilentlyContinue
    }

    $checkSkipBuildAst38 = {
        param([string]$ScriptPath, [bool]$RequireOuterSkipIf)
        $ast = Parse-PowerShellAst -ScriptPath $ScriptPath
        $callsAssertIntegrity = @($ast.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Assert-QaBuildPackageIntegrity' -and
            ($n.Extent.Text -match '-RejectOverlay')
        }, $true)).Count -ge 1
        if (-not $RequireOuterSkipIf) { return $callsAssertIntegrity }

        $ifNodes = @($ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.IfStatementAst] }, $true))
        $hasOuterSkipBuildNegThrow = $false
        $hasSilentFallback = $false
        foreach ($ifNode in $ifNodes) {
            if ($ifNode.Clauses.Count -gt 0) {
                $cond0 = $ifNode.Clauses[0].Item1.Extent.Text.Trim()
                if ($cond0 -match '^\$SkipBuild\s+-and\s+.*Test-Path') {
                    $hasSilentFallback = $true
                }
                if ($cond0 -eq '$SkipBuild') {
                    $nestedIfs = @($ifNode.Clauses[0].Item2.FindAll({ param($n) $n -is [System.Management.Automation.Language.IfStatementAst] }, $true))
                    foreach ($nif in $nestedIfs) {
                        $nCond = $nif.Clauses[0].Item1.Extent.Text.Trim()
                        $nBody = $nif.Clauses[0].Item2.Extent.Text
                        if ($nCond -match '^-not\s*\(\s*Test-Path\b' -and $nBody -match '\bthrow\b') {
                            $hasOuterSkipBuildNegThrow = $true
                        }
                    }
                }
            }
        }
        return ($hasOuterSkipBuildNegThrow -and (-not $hasSilentFallback) -and $callsAssertIntegrity)
    }
    $rrSkipBuildOk38 = & $checkSkipBuildAst38 (Join-Path $PSScriptRoot 'run-regression.ps1') $true
    $hsSkipBuildOk38 = & $checkSkipBuildAst38 (Join-Path $PSScriptRoot 'http-smoke.ps1') $true
    $rlrPkgIntegrityOk38 = & $checkSkipBuildAst38 (Join-Path $PSScriptRoot 'run-live-repros.ps1') $false
    $skipBuildOk38 = $pkgRtOk38 -and $rrSkipBuildOk38 -and $hsSkipBuildOk38 -and $rlrPkgIntegrityOk38

    # W22-5 & W22-9: Comment-free PHP tokenizer check for AuthUpload Step 8 disk/job invariant & BUG-05 try/finally ordering
    $authRegPath38 = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\AuthUploadAndDataPrivacyRegressionTest.php'
    $vlbPath38 = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
    $phpProbe38 = @'
$strip = static function (string $path): string {
    $tokens = token_get_all(file_get_contents($path));
    $out = '';
    foreach ($tokens as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
};
$extractFn = static function (string $code, string $fnName): string {
    $pos = strpos($code, 'function ' . $fnName . '(');
    if ($pos === false) { return ''; }
    $brace = strpos($code, '{', $pos);
    if ($brace === false) { return ''; }
    $depth = 0; $len = strlen($code);
    for ($i = $brace; $i < $len; $i++) {
        if ($code[$i] === '{') { $depth++; }
        elseif ($code[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($code, $brace, $i - $brace + 1); }
        }
    }
    return '';
};
$authCode = $strip($argv[1]);
$vlbCode = $strip($argv[2]);
$uploadFn = $extractFn($authCode, 'testChunkedAttachmentUploadAssemblyIntegrityAndRejectionBoundaries');
$bug05Fn = $extractFn($vlbCode, 'runBug05TargetListCancelOptOutWrongHookName');

// W22-5: Step 8 overflow disk state + 0 MoveToStorage jobs
$w22OverflowDisk = str_contains($uploadFn, 'clearstatcache(true, $overflowPath)')
    && str_contains($uploadFn, 'assertFileExists($overflowPath)')
    && str_contains($uploadFn, 'filesize($overflowPath)')
    && str_contains($uploadFn, 'file_get_contents($overflowPath)');
$w22OverflowNoJob = (bool) preg_match('/ATTR_TARGET_ID\s*=>\s*\$overflowId/', $uploadFn)
    && (bool) preg_match('/assertNull\s*\(\s*\$overflowMoveJob/', $uploadFn);

// W22-9: BUG-05 hookDir/hookFile/require_once/dataManager all inside try { ... } finally
$tryPos = strpos($bug05Fn, 'try {');
if ($tryPos === false) { $tryPos = strpos($bug05Fn, "try\n"); }
if ($tryPos === false) { $tryPos = strpos($bug05Fn, "try\r\n"); }
$mkdirPos = strpos($bug05Fn, 'mkdir($hookDir');
$putPos = strpos($bug05Fn, 'file_put_contents($hookFile');
$reqPos = strpos($bug05Fn, 'require_once $hookFile');
$dmInitBeforeTry = (bool) preg_match('/\$dataManager\s*=\s*null;/', substr($bug05Fn, 0, $tryPos !== false ? $tryPos : 0));
$w22Bug05TryHygiene = $tryPos !== false
    && $mkdirPos !== false && $tryPos < $mkdirPos
    && $putPos !== false && $tryPos < $putPos
    && $reqPos !== false && $tryPos < $reqPos
    && $dmInitBeforeTry;

echo json_encode([
    'w22OverflowDisk' => $w22OverflowDisk,
    'w22OverflowNoJob' => $w22OverflowNoJob,
    'w22Bug05TryHygiene' => $w22Bug05TryHygiene,
]);
'@
    $probeRaw38 = (@(& $toolchain.PhpBin -r $phpProbe38 -- $authRegPath38 $vlbPath38 2>&1) -join "`n").Trim()
    $probe38 = $probeRaw38 | ConvertFrom-Json
    $ok38 = $w22ImpactOk38 -and $gateTestsOk38 -and $skipBuildOk38 `
        -and [bool]$probe38.w22OverflowDisk -and [bool]$probe38.w22OverflowNoJob -and [bool]$probe38.w22Bug05TryHygiene

    Add-HarnessTestResult `
        -Id 'T38-W22-1' `
        -Name 'Wave-22/23 impact mapping, Test-QaLiveReproGate + verify-change gate/transition, Assert-QaBuildPackageIntegrity runtime, AuthUpload Step 8 disk/job & BUG-05 try/finally' `
        -Passed $ok38 `
        -Detail "impact=$w22ImpactOk38(miss=[$($w22Missing38 -join ';')]), gate=$gateTestsOk38($gateDetail38), pkgIntegrity($pkgRtDetail38;rr=$rrSkipBuildOk38,hs=$hsSkipBuildOk38,rlr=$rlrPkgIntegrityOk38), overflowDisk=$($probe38.w22OverflowDisk), overflowNoJob=$($probe38.w22OverflowNoJob), bug05Try=$($probe38.w22Bug05TryHygiene)"
}
catch {
    Add-HarnessTestResult -Id 'T38-W22-1' -Name 'Wave-22 impact mapping, live-repro gate, -SkipBuild fail-fast, Step 8 disk/job & BUG-05 try/finally' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T39 (AUDIT-R8, R9, R10, R12): Dual failure+error JUnit parsing across all 4 parsers + zero OutputExcerpt fallback,
# verify-repro.ps1 non-poisoned liveBuildDir, verify-change.ps1 fail-closed git status & dirty-HEAD target isolation,
# and ImportExportRegressionTest removal of vacuous bare 'Export job error:' loophole
# ---------------------------------------------------------------------------
try {
    $t39TmpDir = Join-Path $defaults.TmpRoot ("qa-harness-t39-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t39TmpDir -Force | Out-Null
    try {
        $dualXmlPath39 = Join-Path $t39TmpDir 'junit-dual.xml'
        $dualXml39 = @'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="DualSuite" tests="3" assertions="2" errors="3" failures="1" skipped="0" time="0.5">
    <testcase name="testDualFailAndError" classname="Espo.Tests.DualTest" file="tests/unit/DualTest.php" line="10" time="0.2">
      <failure type="PHPUnit\Framework\ExpectationFailedException" message="assert fail">Failed asserting false is true</failure>
      <error type="RuntimeException" message="tearDown crash">RuntimeException: tearDown crash trace</error>
    </testcase>
    <testcase name="testMultiError" classname="Espo.Tests.DualTest" file="tests/unit/DualTest.php" line="25" time="0.2">
      <error type="DomainError" message="expected domain error">DomainError: expected domain error</error>
      <error type="TypeError" message="unexpected teardown typeerror">TypeError: unexpected teardown typeerror</error>
    </testcase>
    <testcase name="testCleanPass" classname="Espo.Tests.DualTest" file="tests/unit/DualTest.php" line="40" time="0.1"/>
  </testsuite>
</testsuites>
'@
        [System.IO.File]::WriteAllText($dualXmlPath39, $dualXml39, [System.Text.UTF8Encoding]::new($false))

        $vcPath39 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $vrPath39 = Join-Path $PSScriptRoot 'verify-repro.ps1'
        $rrPath39 = Join-Path $PSScriptRoot 'run-regression.ps1'
        $grPath39 = Join-Path $PSScriptRoot 'generate-report.ps1'

        # 1a. verify-change.ps1: Parse-VcJunitXml & Test-VcBaseFailureProof
        $vcParseFn39 = Get-AstFunctionDefinition -ScriptPath $vcPath39 -FunctionName 'Parse-VcJunitXml'
        $vcProofFn39 = Get-AstFunctionDefinition -ScriptPath $vcPath39 -FunctionName 'Test-VcBaseFailureProof'
        $vcJunitOk39 = $false
        $vcJunitDetail39 = 'missing-fn'
        if ($null -ne $vcParseFn39 -and $null -ne $vcProofFn39) {
            $vcEval39 = & {
                Invoke-Expression $vcParseFn39.Extent.Text
                Invoke-Expression $vcProofFn39.Extent.Text
                $p = Parse-VcJunitXml -Path $dualXmlPath39
                $failRecs = @($p.Failures | Where-Object { $_.kind -eq 'failure' })
                $errRecs = @($p.Failures | Where-Object { $_.kind -eq 'error' })

                $dualOnlyXml = Join-Path $t39TmpDir 'junit-dual-only.xml'
                [System.IO.File]::WriteAllText($dualOnlyXml, @'
<?xml version="1.0" encoding="UTF-8"?>
<testsuite name="SingleDual" tests="1">
  <testcase name="testDual" classname="Dual" time="0.1">
    <failure type="ExpectationFailedException">assert fail</failure>
    <error type="RuntimeException">tearDown crash</error>
  </testcase>
</testsuite>
'@, [System.Text.UTF8Encoding]::new($false))
                $pDual = Parse-VcJunitXml -Path $dualOnlyXml
                $proofDual = Test-VcBaseFailureProof -RunResult ([PSCustomObject]@{ ExitCode = 1; Parsed = $pDual; OutputExcerpt = 'assert fail' }) -AllowError $false -ErrorPattern ''
                $proofMultiErr = Test-VcBaseFailureProof -RunResult ([PSCustomObject]@{ ExitCode = 2; Parsed = $p; OutputExcerpt = 'expected domain error' }) -AllowError $true -ErrorPattern 'expected domain error'
                $proofExcerptBypass = Test-VcBaseFailureProof -RunResult ([PSCustomObject]@{
                    ExitCode      = 2
                    Parsed        = [PSCustomObject]@{ Total = 1; Passed = 0; Failed = 0; Errors = 1; Skipped = 0; Failures = @(); ParseError = $false }
                    OutputExcerpt = 'expected domain error'
                }) -AllowError $true -ErrorPattern 'expected domain error'
                return [PSCustomObject]@{
                    CountsOk      = ($p.Total -eq 3 -and $p.Passed -eq 1 -and $p.Failed -eq 1 -and $p.Errors -eq 2 -and $failRecs.Count -eq 1 -and $errRecs.Count -eq 3)
                    DualRejected  = (-not $proofDual.ValidBaseFailure) -and $proofDual.HasUnexpectedErrors
                    MultiErrRej   = (-not $proofMultiErr.ErrorPatternMatched) -and (-not $proofMultiErr.ValidBaseFailure) -and $proofMultiErr.HasUnexpectedErrors
                    NoExcerptFall = (-not $proofExcerptBypass.ErrorPatternMatched) -and (-not $proofExcerptBypass.ValidBaseFailure) -and $proofExcerptBypass.HasUnexpectedErrors
                    Detail        = "tot=$($p.Total),p=$($p.Passed),f=$($p.Failed),e=$($p.Errors),fRec=$($failRecs.Count),eRec=$($errRecs.Count),dualRej=$(-not $proofDual.ValidBaseFailure),multiRej=$(-not $proofMultiErr.ErrorPatternMatched),noEx=$(-not $proofExcerptBypass.ErrorPatternMatched)"
                }
            }
            $vcJunitOk39 = $vcEval39.CountsOk -and $vcEval39.DualRejected -and $vcEval39.MultiErrRej -and $vcEval39.NoExcerptFall
            $vcJunitDetail39 = $vcEval39.Detail
        }

        # 1b. verify-repro.ps1: Parse-QaJunitFile & zero OutputExcerpt -match fallback
        $vrParseFn39 = Get-AstFunctionDefinition -ScriptPath $vrPath39 -FunctionName 'Parse-QaJunitFile'
        $vrAst39 = Parse-PowerShellAst -ScriptPath $vrPath39
        $vrNoExcerptFallback39 = @($vrAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.BinaryExpressionAst] -and
            ($n.Operator -in @([System.Management.Automation.Language.TokenKind]::Imatch, [System.Management.Automation.Language.TokenKind]::Cmatch)) -and
            ($n.Left.Extent.Text -match 'OutputExcerpt')
        }, $true)).Count -eq 0
        $vrJunitOk39 = $false
        $vrJunitDetail39 = 'missing-fn'
        if ($null -ne $vrParseFn39) {
            $vrEval39 = & {
                Invoke-Expression $vrParseFn39.Extent.Text
                $p = Parse-QaJunitFile -JunitFile $dualXmlPath39
                $failRecs = @($p.Failures | Where-Object { $_.kind -eq 'failure' })
                $errRecs = @($p.Failures | Where-Object { $_.kind -eq 'error' })
                return [PSCustomObject]@{
                    Ok     = ($p.Total -eq 3 -and $p.Passed -eq 1 -and $p.Failed -eq 1 -and $p.Errors -eq 2 -and $failRecs.Count -eq 1 -and $errRecs.Count -eq 3 -and ($p.Signature -match 'testDualFailAndError=FE'))
                    Detail = "tot=$($p.Total),f=$($p.Failed),e=$($p.Errors),eRec=$($errRecs.Count),sig=$($p.Signature)"
                }
            }
            $vrJunitOk39 = $vrEval39.Ok -and $vrNoExcerptFallback39
            $vrJunitDetail39 = "$($vrEval39.Detail),noExcerptFallback=$vrNoExcerptFallback39"
        }

        # 1c. run-regression.ps1: Get-JunitSummary
        $rrParseFn39 = Get-AstFunctionDefinition -ScriptPath $rrPath39 -FunctionName 'Get-JunitSummary'
        $rrJunitOk39 = $false
        $rrJunitDetail39 = 'missing-fn'
        if ($null -ne $rrParseFn39) {
            $rrEval39 = & {
                Invoke-Expression $rrParseFn39.Extent.Text
                $p = Get-JunitSummary -JunitFile $dualXmlPath39
                return [PSCustomObject]@{
                    Ok     = ($p.Total -eq 3 -and $p.Passed -eq 1 -and $p.Failed -eq 1 -and $p.Errors -eq 2 -and ($p.Signature -match 'testDualFailAndError=FE'))
                    Detail = "tot=$($p.Total),f=$($p.Failed),e=$($p.Errors),sig=$($p.Signature)"
                }
            }
            $rrJunitOk39 = $rrEval39.Ok
            $rrJunitDetail39 = $rrEval39.Detail
        }

        # 1d. generate-report.ps1: end-to-end dual failure+error rendering & counts + dual allowUnfixedError proof.json bounds
        $grOutPath39 = Join-Path $t39TmpDir 'dual-report.md'
        $dualProofPath39 = Join-Path $t39TmpDir 'dual-proof.json'
        $badSumProofPath39 = Join-Path $t39TmpDir 'badsum-proof.json'
        $dualProofMdPath39 = Join-Path $t39TmpDir 'dual-proof-report.md'
        $badSumProofMdPath39 = Join-Path $t39TmpDir 'badsum-proof-report.md'
        $dualProofObj39 = [ordered]@{
            verified             = $true
            fixCommit            = '1111111111111111111111111111111111111111'
            fixShortSha          = '1111111111'
            fixSubject           = 'Dual failure+error unfixed proof'
            testPath             = 'tests/unit/DualTest.php'
            repeatFixed          = 1
            allowUnfixedError    = $true
            expectedErrorPattern = 'tearDown crash'
            testCountParity      = $true
            unfixed              = [ordered]@{
                exitCode            = 2
                expectedFailure     = $true
                actualFailed        = $true
                errorPatternMatched = $true
                total               = 1
                passed              = 0
                failed              = 1
                errors              = 1
                skipped             = 0
                durationSec         = 0.2
                parseError          = $false
            }
            fixed                = [ordered]@{
                allPassed     = $true
                deterministic = $true
                runs          = @(
                    [ordered]@{
                        run         = 1
                        exitCode    = 0
                        total       = 1
                        passed      = 1
                        failed      = 0
                        errors      = 0
                        skipped     = 0
                        durationSec = 0.1
                        signature   = 'Dual::testDual=P'
                        parseError  = $false
                    }
                )
            }
        }
        [System.IO.File]::WriteAllText($dualProofPath39, ($dualProofObj39 | ConvertTo-Json -Depth 6), [System.Text.UTF8Encoding]::new($false))
        $badSumProofObj39 = ($dualProofObj39 | ConvertTo-Json -Depth 6 | ConvertFrom-Json)
        $badSumProofObj39.unfixed.passed = 1
        $badSumProofObj39.unfixed.errors = 0
        [System.IO.File]::WriteAllText($badSumProofPath39, ($badSumProofObj39 | ConvertTo-Json -Depth 6), [System.Text.UTF8Encoding]::new($false))

        $prevNative39 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            & $grPath39 -JunitFiles @($dualXmlPath39) -OutputPath $grOutPath39 -PhpVersion '8.4.28' -MariaDbVersion '11.4.14' *> $null
            & $grPath39 -ProofJson @($dualProofPath39) -OutputPath $dualProofMdPath39 -PhpVersion '8.4.28' -MariaDbVersion '11.4.14' *> $null
            & $grPath39 -ProofJson @($badSumProofPath39) -OutputPath $badSumProofMdPath39 -PhpVersion '8.4.28' -MariaDbVersion '11.4.14' *> $null
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative39
        }
        $grMd39 = if (Test-Path -LiteralPath $grOutPath39) { Get-Content -LiteralPath $grOutPath39 -Raw -Encoding UTF8 } else { '' }
        $dualProofMd39 = if (Test-Path -LiteralPath $dualProofMdPath39) { Get-Content -LiteralPath $dualProofMdPath39 -Raw -Encoding UTF8 } else { '' }
        $badSumProofMd39 = if (Test-Path -LiteralPath $badSumProofMdPath39) { Get-Content -LiteralPath $badSumProofMdPath39 -Raw -Encoding UTF8 } else { '' }
        $grDualProofOk39 = ($dualProofMd39 -match '\|\s*Overall Status\s*\|\s*\*\*PASS\*\*\s*\|') `
            -and ($badSumProofMd39 -match '\|\s*Overall Status\s*\|\s*\*\*FAIL\*\*\s*\|')
        $grJunitOk39 = ($grMd39 -match 'FAIL\+ERROR') `
            -and ($grMd39 -match 'tearDown crash trace') `
            -and ($grMd39 -match 'unexpected teardown typeerror') `
            -and ($grMd39 -match '\|\s*junit-dual \(DualSuite\)\s*\|\s*1\s*\|\s*1\s*\|\s*2\s*\|\s*0\s*\|\s*3\s*\|') `
            -and ($grMd39 -match '\|\s*\*\*Total\*\*\s*\|\s*\*\*1\*\*\s*\|\s*\*\*1\*\*\s*\|\s*\*\*2\*\*\s*\|\s*\*\*0\*\*\s*\|\s*\*\*3\*\*\s*\|') `
            -and $grDualProofOk39

        # 2. AUDIT-R9: verify-repro.ps1 NEVER calls Sync-QaReproOverlayDir with -TargetDir $liveBuildDir,
        # uses $fRun.Parsed.DurationSec (never nonexistent $fRun.ElapsedSec), and preserves $buildTestDir until outer finally
        $vrSyncCmds39 = @($vrAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Sync-QaReproOverlayDir'
        }, $true))
        $vrSyncHitsLiveDir39 = @($vrSyncCmds39 | Where-Object { $_.Extent.Text -match '-TargetDir\s+\$liveBuildDir\b' }).Count -gt 0
        $vrSyncUsesCleanHeadDir39 = @($vrSyncCmds39 | Where-Object { $_.Extent.Text -match '-TargetDir\s+\$cleanHeadDir\b' }).Count -ge 1
        $vrBadElapsedSec39 = @($vrAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.MemberExpressionAst] -and
            ($n.Extent.Text -match '\$fRun\.ElapsedSec\b')
        }, $true)).Count
        $vrUsesParsedDuration39 = @($vrAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.MemberExpressionAst] -and
            ($n.Extent.Text -match '\$fRun\.Parsed\.DurationSec\b')
        }, $true)).Count -ge 2
        $vrInnerFinallyDeletesBuildTest39 = @($vrAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.TryStatementAst] -and
            $null -ne $n.Finally -and
            ($n.Finally.Extent.Text -match 'Move-QaDirectorySafe\s+-SourceDir\s+\$headBackupDir') -and
            ($n.Finally.Extent.Text -match 'Remove-QaDirectorySafe\s+-Path\s+\$buildTestDir')
        }, $true)).Count
        $vrNonPoisonOk39 = (-not $vrSyncHitsLiveDir39) -and $vrSyncUsesCleanHeadDir39 -and ($vrBadElapsedSec39 -eq 0) -and $vrUsesParsedDuration39 -and ($vrInnerFinallyDeletesBuildTest39 -eq 0)

        # 3. AUDIT-R8: verify-change.ps1 fail-closed git status (zero 2>$null on git status) + Test-VcDirtyPathsRequireTargetIsolation
        $vcAst39 = Parse-PowerShellAst -ScriptPath $vcPath39
        $vcSilentGitStatus39 = @($vcAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'git' -and
            ($n.Extent.Text -match '\bstatus\b') -and
            ($n.Extent.Text -match '2>\s*\$null')
        }, $true)).Count
        $vcDirtyIsoFn39 = Get-AstFunctionDefinition -ScriptPath $vcPath39 -FunctionName 'Test-VcDirtyPathsRequireTargetIsolation'
        $vcCallsDirtyIso39 = @($vcAst39.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Test-VcDirtyPathsRequireTargetIsolation'
        }, $true)).Count -ge 1
        $vcDirtyIsoRtOk39 = $false
        if ($null -ne $vcDirtyIsoFn39) {
            $vcDirtyEval39 = & {
                Invoke-Expression $vcDirtyIsoFn39.Extent.Text
                $rApp = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @(' M application/Espo/Core/Foo.php')
                $rUntrackedApp = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @('?? application/Espo/New.php')
                $rUnit = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @(' M tests/unit/Espo/FooTest.php')
                $rInteg = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @(' M tests/integration/Espo/FooTest.php')
                $rPhpunit = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @(' M phpunit.xml')
                $rRenameUnit = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @('R  docs/QA.md -> tests/unit/Espo/RenamedTest.php')
                $rDocsOnly = Test-VcDirtyPathsRequireTargetIsolation -StatusPorcelainLines @(' M docs/QA.md', ' M scripts/qa/repros/verify-live-bugs.php')
                return ($rApp -and $rUntrackedApp -and $rUnit -and $rInteg -and $rPhpunit -and $rRenameUnit -and (-not $rDocsOnly))
            }
            $vcDirtyIsoRtOk39 = [bool]$vcDirtyEval39
        }
        $vcAuditR8Ok39 = ($vcSilentGitStatus39 -eq 0) -and $vcCallsDirtyIso39 -and $vcDirtyIsoRtOk39

        # 4. AUDIT-R12: ImportExportRegressionTest removes vacuous bare `trim($narrowErrMsg) === 'Export job error:'` loophole
        $ieRegPath39 = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\ImportExportRegressionTest.php'
        $ieProbePhp39 = @'
$tokens = token_get_all(file_get_contents($argv[1]));
$clean = '';
foreach ($tokens as $t) {
    if (is_array($t)) {
        if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }
        $clean .= $t[1];
    } else {
        $clean .= $t;
    }
}
$hasVacuousBareExportErr = (bool) preg_match('/trim\s*\(\s*\$narrowErrMsg\s*\)\s*===\s*[\'"]Export job error:[\'"]/', $clean);
$hasStrictAclCheck = str_contains($clean, '$isAclDenial') && str_contains($clean, 'export\\s+permission');
echo json_encode(['hasVacuous' => $hasVacuousBareExportErr, 'hasStrict' => $hasStrictAclCheck]);
'@
        $ieProbeRaw39 = (@(& $toolchain.PhpBin -r $ieProbePhp39 -- $ieRegPath39 2>&1) -join "`n").Trim()
        $ieProbe39 = $ieProbeRaw39 | ConvertFrom-Json
        $ieAuditR12Ok39 = (-not [bool]$ieProbe39.hasVacuous) -and [bool]$ieProbe39.hasStrict

        $ok39 = $vcJunitOk39 -and $vrJunitOk39 -and $rrJunitOk39 -and $grJunitOk39 -and $vrNonPoisonOk39 -and $vcAuditR8Ok39 -and $ieAuditR12Ok39
        Add-HarnessTestResult `
            -Id 'T39-AUDIT-R8-R10-R12' `
            -Name 'AUDIT-R8/R9/R10/R12: dual failure+error across all 4 JUnit parsers & zero OutputExcerpt fallback, non-poisoned verify-repro liveBuildDir, fail-closed dirty-HEAD isolation & non-vacuous Export OAuth ACL assertion' `
            -Passed $ok39 `
            -Detail "vcJunit=$vcJunitOk39($vcJunitDetail39), vrJunit=$vrJunitOk39($vrJunitDetail39), rrJunit=$rrJunitOk39($rrJunitDetail39), grJunit=$grJunitOk39, vrNonPoison=$vrNonPoisonOk39(hitLive=$vrSyncHitsLiveDir39,useClean=$vrSyncUsesCleanHeadDir39), vcR8=$vcAuditR8Ok39(silentGit=$vcSilentGitStatus39,calls=$vcCallsDirtyIso39,rt=$vcDirtyIsoRtOk39), ieR12=$ieAuditR12Ok39"
    }
    finally {
        if (Test-Path -LiteralPath $t39TmpDir) {
            Remove-QaDirectorySafe -Path $t39TmpDir
        }
    }
}
catch {
    Add-HarnessTestResult -Id 'T39-AUDIT-R8-R10-R12' -Name 'AUDIT-R8/R9/R10/R12 harness regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T40 (AUDIT-R7, R11, f897dbf6d9, latest-core impact mapping):
#   1. Shared Assert-QaEnvironmentPreflight wired across ALL 5 standalone QA entrypoints
#   2. Shared Get-QaPhpServerArgs with explicit php -S INI overrides wired in run-regression.ps1 & http-smoke.ps1
#   3. check-env.php evaluatePhpWebTimeoutIni() vector matrix (0/-1/180 PASS; 30/false-exec/invalid WARN)
#   4. 8 latest-core Resolve-VcImpactMapping rules & auto-detect BUG-17/BUG-43 expansion
#   5. docs/WINDOWS.md & docs/QA.md f897dbf6d9 / preflight / php -S INI parity
# ---------------------------------------------------------------------------
try {
    $hasPreflightFn40 = $null -ne (Get-Command -Name 'Assert-QaEnvironmentPreflight' -ErrorAction SilentlyContinue)
    $hasServerArgsFn40 = $null -ne (Get-Command -Name 'Get-QaPhpServerArgs' -ErrorAction SilentlyContinue)

    $entrypoints40 = @(
        'run-regression.ps1',
        'verify-change.ps1',
        'verify-repro.ps1',
        'http-smoke.ps1',
        'run-live-repros.ps1'
    )
    $preflightMissing40 = [System.Collections.Generic.List[string]]::new()
    foreach ($ep in $entrypoints40) {
        $epAst = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $ep)
        $callsPf = @($epAst.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Assert-QaEnvironmentPreflight'
        }, $true)).Count -ge 1
        if (-not $callsPf) { $preflightMissing40.Add($ep) }
    }
    $preflightWiredOk40 = $hasPreflightFn40 -and ($preflightMissing40.Count -eq 0)

    # Runtime fail-closed verification of Assert-QaEnvironmentPreflight (stub check-env.ps1 under TmpRoot)
    $preflightRtOk40 = $false
    if ($hasPreflightFn40) {
        $pfStubDir40 = Join-Path $defaults.TmpRoot ("qa-harness-t40-pf-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
        New-Item -ItemType Directory -Path $pfStubDir40 -Force | Out-Null
        try {
            $pfStubScript40 = Join-Path $pfStubDir40 'check-env.ps1'
            # Case A: empty checks + exit 1 with -RequireComposer $false -> MUST throw
            [System.IO.File]::WriteAllText($pfStubScript40, "param([switch]`$Json)`nWrite-Output '{""ok"":false,""checks"":[]}'`nexit 1`n", [System.Text.UTF8Encoding]::new($false))
            $pfEmptyThrew40 = $false
            try { $null = Assert-QaEnvironmentPreflight -ScriptDir $pfStubDir40 -NeedsDb $true -RequireComposer $false } catch { $pfEmptyThrew40 = $true }

            # Case B: non-empty PASS-only checks + exit 1 with -RequireComposer $false -> MUST throw (fail-closed)
            [System.IO.File]::WriteAllText($pfStubScript40, "param([switch]`$Json)`nWrite-Output '{""ok"":true,""php"":{""version"":""8.4.28""},""checks"":[{""name"":""PHP Binary"",""category"":""toolchain"",""status"":""PASS"",""value"":""ok"",""remediation"":""""}]}'`nexit 1`n", [System.Text.UTF8Encoding]::new($false))
            $pfSilentExitThrew40 = $false
            try { $null = Assert-QaEnvironmentPreflight -ScriptDir $pfStubDir40 -NeedsDb $true -RequireComposer $false } catch { $pfSilentExitThrew40 = $true }

            # Case C: ignored Composer Binary FAIL + exit 1 with -RequireComposer $false -> MUST pass; with -RequireComposer $true -> MUST throw
            [System.IO.File]::WriteAllText($pfStubScript40, "param([switch]`$Json)`nWrite-Output '{""ok"":false,""php"":{""version"":""8.4.28""},""checks"":[{""name"":""Composer Binary"",""category"":""toolchain"",""status"":""FAIL"",""value"":""missing"",""remediation"":""install""}]}'`nexit 1`n", [System.Text.UTF8Encoding]::new($false))
            $pfIgnoredCompPass40 = $false
            try {
                $pfRes40 = Assert-QaEnvironmentPreflight -ScriptDir $pfStubDir40 -NeedsDb $true -RequireComposer $false
                $pfIgnoredCompPass40 = ($pfRes40.PhpVersion -eq '8.4.28')
            } catch { $pfIgnoredCompPass40 = $false }
            $pfReqCompThrew40 = $false
            try { $null = Assert-QaEnvironmentPreflight -ScriptDir $pfStubDir40 -NeedsDb $true -RequireComposer $true } catch { $pfReqCompThrew40 = $true }

            # Case D: blocking PHP FAIL + exit 1 even with -RequireComposer $false -> MUST throw
            [System.IO.File]::WriteAllText($pfStubScript40, "param([switch]`$Json)`nWrite-Output '{""ok"":false,""php"":{""version"":""8.4.28""},""checks"":[{""name"":""PHP file_uploads"",""category"":""php-ini"",""status"":""FAIL"",""value"":""Off"",""remediation"":""On""}]}'`nexit 1`n", [System.Text.UTF8Encoding]::new($false))
            $pfBlockPhpThrew40 = $false
            try { $null = Assert-QaEnvironmentPreflight -ScriptDir $pfStubDir40 -NeedsDb $true -RequireComposer $false } catch { $pfBlockPhpThrew40 = $true }

            $preflightRtOk40 = $pfEmptyThrew40 -and $pfSilentExitThrew40 -and $pfIgnoredCompPass40 -and $pfReqCompThrew40 -and $pfBlockPhpThrew40
        }
        finally {
            if (Test-Path -LiteralPath $pfStubDir40) { Remove-QaDirectorySafe -Path $pfStubDir40 }
        }
    }
    $preflightWiredOk40 = $preflightWiredOk40 -and $preflightRtOk40

    # Check Get-QaPhpServerArgs runtime output + AST wiring in run-regression.ps1 & http-smoke.ps1
    $srvArgsRtOk40 = $false
    if ($hasServerArgsFn40) {
        $argsList40 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\router.php')
        $joined40 = $argsList40 -join ' '
        $srvArgsRtOk40 = ($joined40 -match '-d memory_limit=512M') `
            -and ($joined40 -match '-d date\.timezone=UTC') `
            -and ($joined40 -match '-d file_uploads=1') `
            -and ($joined40 -match '-d post_max_size=50M') `
            -and ($joined40 -match '-d upload_max_filesize=50M') `
            -and ($joined40 -match '-d max_execution_time=180') `
            -and ($joined40 -match '-d max_input_time=180') `
            -and ($joined40 -match '-S 127\.0\.0\.1:8081')
    }
    $srvArgsWiredOk40 = $true
    foreach ($epSrv in @('run-regression.ps1', 'http-smoke.ps1')) {
        $srvAst = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $epSrv)
        $callsSrv = @($srvAst.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Get-QaPhpServerArgs'
        }, $true)).Count -ge 1
        if (-not $callsSrv) { $srvArgsWiredOk40 = $false }
    }
    $phpServerIniOk40 = $srvArgsRtOk40 -and $srvArgsWiredOk40

    # Check check-env.php evaluatePhpWebTimeoutIni() pure evaluator + live CLI JSON checks
    $checkEnvPhp40 = Join-Path $PSScriptRoot 'check-env.php'
    $timeoutProbePhp40 = @'
require $argv[1];
if (!function_exists('evaluatePhpWebTimeoutIni')) {
    echo json_encode(['exists' => false]);
    exit(0);
}
$ex30 = evaluatePhpWebTimeoutIni('30', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true);
$ex180 = evaluatePhpWebTimeoutIni('180', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true);
$cases = [
    'execZero'     => evaluatePhpWebTimeoutIni('0', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true)['status'] === 'PASS',
    'execNegOneW'  => ($rNeg1 = evaluatePhpWebTimeoutIni('-1', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true))['status'] === 'WARN' && str_contains($rNeg1['value'], 'invalid'),
    'exec180'      => $ex180['status'] === 'PASS',
    'exec30Warn'   => $ex30['status'] === 'WARN',
    'execUnsetW'   => evaluatePhpWebTimeoutIni(false, 'PHP max_execution_time (php.ini)', 180, 'php.ini', true)['status'] === 'WARN',
    'execBadWarn'  => evaluatePhpWebTimeoutIni('abc', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true)['status'] === 'WARN',
    'execNeg2Warn' => ($r = evaluatePhpWebTimeoutIni('-2', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true))['status'] === 'WARN' && str_contains($r['value'], 'invalid'),
    'inputUnsetP'  => evaluatePhpWebTimeoutIni(false, 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex180)['status'] === 'PASS',
    'inputUnsetW'  => evaluatePhpWebTimeoutIni(false, 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex30)['status'] === 'WARN',
    'input60Warn'  => evaluatePhpWebTimeoutIni('60', 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex180)['status'] === 'WARN',
    'input180Pass' => evaluatePhpWebTimeoutIni('180', 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex30)['status'] === 'PASS',
];
echo json_encode(['exists' => true, 'cases' => $cases, 'allOk' => !in_array(false, $cases, true)]);
'@
    $prevNative40 = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $t40EvalRaw = (@(& $toolchain.PhpBin -r $timeoutProbePhp40 -- $checkEnvPhp40 2>&1) -join "`n").Trim()
        $t40CliRaw = (@(& $toolchain.PhpBin $checkEnvPhp40 --json 2>&1) -join "`n").Trim()
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNative40
    }
    $t40EvalObj = $t40EvalRaw.Substring($t40EvalRaw.IndexOf('{')) | ConvertFrom-Json
    $t40CliObj = $t40CliRaw.Substring($t40CliRaw.IndexOf('{')) | ConvertFrom-Json
    $hasExecCli40 = @($t40CliObj.checks | Where-Object { $_.name -eq 'PHP max_execution_time (php.ini)' }).Count -eq 1
    $hasInputCli40 = @($t40CliObj.checks | Where-Object { $_.name -eq 'PHP max_input_time (php.ini)' }).Count -eq 1
    $timeoutIniOk40 = [bool]$t40EvalObj.exists -and [bool]$t40EvalObj.allOk -and $hasExecCli40 -and $hasInputCli40

    # Check 8 latest-core Resolve-VcImpactMapping rules + BUG-17 / BUG-43 auto-detect expansion
    $targetHardeningInteg40 = @(
        'tests/integration/Espo/Core/Security/ConfigWriterAndGoogleMapsRollbackTest.php',
        'tests/integration/Espo/Core/Security/EmailPhoneAccessCheckerHardeningTest.php',
        'tests/integration/Espo/Core/Security/ClearAttributeHardeningTest.php',
        'tests/integration/Espo/Currency/CurrencyConversionHardeningTest.php',
        'tests/integration/Espo/Tools/Pdf/InlineAttachmentAclTest.php',
        'tests/integration/Espo/User/ExternalAccountTest.php',
        'tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php'
    )
    $impactSpecs40 = @(
        @{
            Path = 'application/Espo/Core/Utils/Config/ConfigWriterFileManager.php'
            Must = @('tests/integration/Espo/Core/Security/ConfigWriterAndGoogleMapsRollbackTest.php', 'tests/integration/Espo/User/ExternalAccountTest.php')
            Bugs = @()
        },
        @{
            Path = 'application/Espo/Core/Currency/CalculatorUtil.php'
            Must = @('tests/integration/Espo/Currency/CurrencyConversionHardeningTest.php', 'tests/integration/Espo/Actions/ActionTest.php', 'tests/integration/Espo/Core/Field/ValueObjectTest.php', 'tests/integration/Espo/Core/Utils/Database/Fields/CurrencyFieldTest.php')
            Bugs = @('BUG-43-currency-convert-scientific-negative-and-mass-continue')
        },
        @{
            Path = 'application/Espo/Core/Field/Currency/CurrencyAttributeExtractor.php'
            Must = @('tests/integration/Espo/Currency/CurrencyConversionHardeningTest.php', 'tests/integration/Espo/Core/Field/ValueObjectTest.php')
            Bugs = @('BUG-43-currency-convert-scientific-negative-and-mass-continue')
        },
        @{
            Path = 'application/Espo/ORM/BaseEntity.php'
            Must = @('tests/integration/Espo/Currency/CurrencyConversionHardeningTest.php', 'tests/integration/Espo/Core/Field/ValueObjectTest.php', 'tests/integration/Espo/Core/Utils/Database/Fields/CurrencyFieldTest.php')
            Bugs = @()
        },
        @{
            Path = 'application/Espo/Modules/Crm/Tools/TargetList/OptOutService.php'
            Must = @('tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php')
            Bugs = @()
        },
        @{
            Path = 'application/Espo/Tools/DataPrivacy/Erasor.php'
            Must = @('tests/integration/Espo/UserSecurity/UserSecurityHardeningTest.php', 'tests/integration/Espo/Core/Security/EmailPhoneAccessCheckerHardeningTest.php')
            Bugs = @('BUG-52-dataprivacy-erasor-composite-field-edit-acl-bypass')
        },
        @{
            Path = 'application/Espo/Core/Record/Access/LinkCheck/WysiwygCheck.php'
            Must = @('tests/integration/Espo/Tools/Pdf/InlineAttachmentAclTest.php', 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php')
            Bugs = @()
        },
        @{
            Path = 'application/Espo/Tools/Pdf/Util/Validation.php'
            Must = @('tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php')
            Bugs = @()
        },
        @{
            Path = 'application/Espo/Tools/Attachment/UploadUrlService.php'
            Must = @('tests/integration/Espo/Tools/Pdf/InlineAttachmentAclTest.php', 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php')
            Bugs = @('BUG-51-upload-url-raw-filename-copy-dompdf-and-varchar-overflow')
        },
        @{
            Path = 'application/Espo/Core/FieldProcessing/EmailAddress/AccessChecker.php'
            Must = @('tests/integration/Espo/Core/Security/EmailPhoneAccessCheckerHardeningTest.php', 'tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php')
            Bugs = @('BUG-17-email-phone-scalar-wipe-and-acl-bypass')
        },
        @{
            Path = 'application/Espo/Core/Acl/SystemRestriction.php'
            Must = @('tests/integration/Espo/Core/Formula/FormulaTest.php', 'tests/integration/Espo/Core/Security/ClearAttributeHardeningTest.php')
            Bugs = @()
        },
        @{
            Path = 'application/Espo/Core/Duplicate/Finder.php'
            Must = @('tests/integration/Espo/Record/DuplicateFindTest.php', 'tests/integration/Espo/Tools/Import/ImportTest.php', 'tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php')
            Bugs = @('BUG-53-duplicate-check-acl-bypass-and-read-no-exfil')
        },
        @{
            Path = 'application/Espo/Classes/DuplicateWhereBuilders/General.php'
            Must = @('tests/integration/Espo/Record/DuplicateFindTest.php', 'tests/integration/Espo/Tools/Import/ImportTest.php', 'tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php')
            Bugs = @('BUG-53-duplicate-check-acl-bypass-and-read-no-exfil')
        },
        @{
            Path = 'application/Espo/Modules/Crm/Tools/Lead/ConvertService.php'
            Must = @('tests/integration/Espo/Record/DuplicateFindTest.php', 'tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php', 'tests/integration/Espo/QaRegression/AclPermissionRegressionTest.php', 'tests/integration/Espo/QaRegression/UserWorkflowSequenceRegressionTest.php')
            Bugs = @('BUG-38-lead-convert-hijacks-unrelated-activities-and-edit-no-acl', 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil')
        }
    )
    $impactMiss40 = [System.Collections.Generic.List[string]]::new()
    foreach ($sp40 in $impactSpecs40) {
        $imp40 = Resolve-VcImpactMapping -ChangedAppFiles @($sp40.Path) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot -TargetIntegrationRelPaths $targetHardeningInteg40
        $rel40 = @($imp40.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
        $mFiles = @($sp40.Must | Where-Object { $rel40 -notcontains $_ })
        $mBugs = @($sp40.Bugs | Where-Object { @($imp40.AutoDetectedBugIds) -notcontains $_ })
        if ($mFiles.Count -gt 0 -or $mBugs.Count -gt 0) {
            $impactMiss40.Add("$($sp40.Path)(files=[$($mFiles -join ',')],bugs=[$($mBugs -join ',')])")
        }
    }
    $impactOk40 = ($impactMiss40.Count -eq 0)

    # Check docs/WINDOWS.md & docs/QA.md f897dbf6d9 + 2bdf763099 + AUDIT-R7/R11 parity
    $winDoc40 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
    $qaDoc40 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
    $docsF897Ok40 = ($winDoc40 -match 'Hooks\\Common\\InlineAttachment') `
        -and ($winDoc40 -match 'KnowledgeBaseArticle\.isHtml') `
        -and ($winDoc40 -match 'get_object_vars') `
        -and ($winDoc40 -match 'clearstatcache\(true\)') `
        -and ($winDoc40 -match 'set_include_path\(dirname\(__FILE__\)\)') `
        -and ($winDoc40 -match 'opcache\.file_update_protection') `
        -and ($winDoc40 -match 'ctype_alpha') `
        -and ($winDoc40 -match 'pcre\.backtrack_limit') `
        -and ($winDoc40 -match '\\Dom\\HTMLDocument') `
        -and ($qaDoc40 -match 'Assert-QaEnvironmentPreflight') `
        -and ($qaDoc40 -match 'Get-QaPhpServerArgs') `
        -and ($qaDoc40 -match 'max_execution_time')

    $ok40 = $preflightWiredOk40 -and $phpServerIniOk40 -and $timeoutIniOk40 -and $impactOk40 -and $docsF897Ok40
    Add-HarnessTestResult `
        -Id 'T40-AUDIT-R7-R11-IMPACT' `
        -Name 'AUDIT-R7/R11, f897dbf6d9/2bdf763099 docs parity & latest-core Resolve-VcImpactMapping coverage' `
        -Passed $ok40 `
        -Detail "preflight=$preflightWiredOk40(fn=$hasPreflightFn40,miss=[$($preflightMissing40 -join ',')]), phpSrv=$phpServerIniOk40(rt=$srvArgsRtOk40,wired=$srvArgsWiredOk40), timeoutIni=$timeoutIniOk40(exists=$($t40EvalObj.exists),execCli=$hasExecCli40,inputCli=$hasInputCli40), impact=$impactOk40(missCount=$($impactMiss40.Count)), docs=$docsF897Ok40"
}
catch {
    Add-HarnessTestResult -Id 'T40-AUDIT-R7-R11-IMPACT' -Name 'AUDIT-R7/R11, f897dbf6d9/2bdf763099 & impact mapping' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T41 (AUDIT-1658 Findings #1-#5):
#   1. Save-QaFailureArtifacts omits stale build\test\data\logs by default, deduplicates colliding
#      ...\data\logs ExtraLogDirs into failed-logs-<parent>, verify-repro.ps1 snapshots per-run
#      logs & archives before generate-report.ps1 (-ArtifactDir), verify-change.ps1 snapshots & archives
#   2. BUG-51 narrows catch blocks (zero bare catch (Throwable in V1-V5 upload/copy) so crashes -> ERROR
#   3. Strict sql_mode (STRICT_TRANS_TABLES/STRICT_ALL_TABLES/TRADITIONAL) enforced in check-env.php,
#      Test-QaDbRequirementsValues, Start-QaMariaDb INI, docs/QA.md & docs/WINDOWS.md
#   4. Tester::restoreCleanSnapshot() calls clearstatcache(true) + realpath() opcache_invalidate()
#      (verified via real PHP 8.4 CLI OPcache subprocess)
#   5. docs/QA.md:181 reflects verify-repro.ps1 isolated cleanHeadDir without poisoning build/EspoCRM-<ver>
# ---------------------------------------------------------------------------
try {
    $t41Dir = Join-Path $defaults.TmpRoot ("qa-harness-t41-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t41Dir -Force | Out-Null
    try {
        # 1. Save-QaFailureArtifacts runtime check (no stale build\test leak, no ...\data\logs leaf collision, opt-in works)
        $fakeRepo41 = Join-Path $t41Dir 'repo'
        $artRoot41 = Join-Path $t41Dir 'artifacts'
        $staleDir41 = Join-Path $fakeRepo41 'build\test\data\logs'
        $w1Logs41 = Join-Path $fakeRepo41 'build\test-3307-p100-w1\data\logs'
        $w2Logs41 = Join-Path $fakeRepo41 'build\test-3307-p100-w2\data\logs'
        New-Item -ItemType Directory -Path $staleDir41, $w1Logs41, $w2Logs41, $artRoot41 -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $staleDir41 'stale.log'), 'STALE_LOG', [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $w1Logs41 'espo.log'), 'W1_REAL_ERR', [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $w2Logs41 'espo.log'), 'W2_REAL_ERR', [System.Text.UTF8Encoding]::new($false))

        $saveArtCmd41 = Get-Command -Name 'Save-QaFailureArtifacts' -ErrorAction Stop
        $hasLegacySwitch41 = $saveArtCmd41.Parameters.ContainsKey('IncludeLegacyBuildTestLogs')

        $artDirDefault41 = Save-QaFailureArtifacts `
            -RepoRoot $fakeRepo41 `
            -RunId 'default-run' `
            -ArtifactsRoot $artRoot41 `
            -ExtraLogDirs @($w1Logs41, $w2Logs41)

        $staleLeaked41 = Test-Path -LiteralPath (Join-Path $artDirDefault41 'espo-test-logs\stale.log')
        $w1Snap41 = Join-Path $artDirDefault41 'failed-logs-test-3307-p100-w1\espo.log'
        $w2Snap41 = Join-Path $artDirDefault41 'failed-logs-test-3307-p100-w2\espo.log'
        $w1Preserved41 = (Test-Path -LiteralPath $w1Snap41) -and ((Get-Content -LiteralPath $w1Snap41 -Raw) -eq 'W1_REAL_ERR')
        $w2Preserved41 = (Test-Path -LiteralPath $w2Snap41) -and ((Get-Content -LiteralPath $w2Snap41 -Raw) -eq 'W2_REAL_ERR')

        $optInLegacyOk41 = $false
        if ($hasLegacySwitch41) {
            $artDirLegacy41 = Save-QaFailureArtifacts `
                -RepoRoot $fakeRepo41 `
                -RunId 'legacy-run' `
                -ArtifactsRoot $artRoot41 `
                -IncludeLegacyBuildTestLogs
            $optInLegacyOk41 = Test-Path -LiteralPath (Join-Path $artDirLegacy41 'espo-test-logs\stale.log')
        }

        $vrSrc41 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw -Encoding UTF8
        $vrAst41 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'verify-repro.ps1')
        $vrArtCalls41 = @($vrAst41.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Save-QaFailureArtifacts' }, $true))
        $vrGenCalls41 = @($vrAst41.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.Extent.Text -match 'generate-report\.ps1' }, $true))
        $vrOrderBeforeReport41 = ($vrArtCalls41.Count -ge 1) -and ($vrGenCalls41.Count -ge 1) -and ($vrArtCalls41[0].Extent.StartOffset -lt $vrGenCalls41[0].Extent.StartOffset)
        $vrPassesArtifactDir41 = ($vrSrc41 -match 'ArtifactDir\s*=') -and ($vrSrc41 -match 'failed-logs-')

        $vcAst41 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1')
        $vcSrc41 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-change.ps1') -Raw -Encoding UTF8
        $vcCallsSaveArt41 = @($vcAst41.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Save-QaFailureArtifacts' }, $true)).Count -ge 1
        $vcParFn41 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName 'Invoke-VcIntegrationParallel'
        $vcSingleW1Snap41 = ($null -ne $vcParFn41) -and ($vcParFn41.Extent.Text -match 'singleFailedLogDirs') -and ($vcParFn41.Extent.Text -match 'failed-logs-\$safeSingleName')
        $vcAllSingleSnaps41 = ($vcSrc41 -match 'snapshotVcBuildTestLogs\s+"new-integ-\$label"') `
            -and ($vcSrc41 -match "snapshotVcBuildTestLogs\s+'repro-target'") `
            -and ($vcSrc41 -match "snapshotVcBuildTestLogs\s+'repro-base'") `
            -and ($vcSrc41 -match 'snapshotVcBuildTestLogs\s+"base-integ-\$lbl"')
        $vcSnapshotsLogs41 = $vcSingleW1Snap41 -and $vcAllSingleSnaps41 -and ($vcSrc41 -match 'failed-logs-')

        $f1ArtifactsOk41 = $hasLegacySwitch41 -and (-not $staleLeaked41) -and $w1Preserved41 -and $w2Preserved41 -and $optInLegacyOk41 `
            -and $vrOrderBeforeReport41 -and $vrPassesArtifactDir41 -and $vcCallsSaveArt41 -and $vcSnapshotsLogs41

        # 2. BUG-51 narrow catches (zero bare catch (Throwable in V1-V5 probes; only P0 control may catch Throwable)
        $vlbPath41 = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
        $bug51ProbePhp41 = @'
$src = file_get_contents($argv[1]);
$start = strpos($src, 'function runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow(');
$end = strpos($src, 'function runBug52DataPrivacyErasorCompositeFieldEditAclBypass(');
if ($start === false || $end === false || $end <= $start) { echo json_encode(['ok' => false, 'reason' => 'bounds']); exit(0); }
$fnSrc = "<?php\n" . substr($src, $start, $end - $start);
$tokens = token_get_all($fnSrc);
$clean = '';
foreach ($tokens as $t) {
    if (is_array($t)) {
        if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }
        $clean .= $t[1];
    } else {
        $clean .= $t;
    }
}
$catchThrowableCount = preg_match_all('/catch\s*\(\s*\\\\?Throwable\b/', $clean);
$hasPdo22001 = str_contains($clean, 'PDOException') && (str_contains($clean, '22001') || str_contains($clean, '1406'));
$hasNarrowUploadCatch = (bool) preg_match('/catch\s*\(\s*EspoErrorSilent\b/', $clean);
$hasNarrowCopyCatch = (bool) preg_match('/catch\s*\(\s*Forbidden\s*\|\s*EspoErrorSilent\s*\|\s*BadRequest/', $clean);
echo json_encode([
    'ok' => ($catchThrowableCount === 1 && $hasPdo22001 && $hasNarrowUploadCatch && $hasNarrowCopyCatch),
    'catchThrowableCount' => $catchThrowableCount,
    'hasPdo22001' => $hasPdo22001,
    'hasNarrowUploadCatch' => $hasNarrowUploadCatch,
    'hasNarrowCopyCatch' => $hasNarrowCopyCatch,
]);
'@
        $prevNative41 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $b51Raw41 = (@(& $toolchain.PhpBin -r $bug51ProbePhp41 -- $vlbPath41 2>&1) -join "`n").Trim()
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative41
        }
        $b51Obj41 = $b51Raw41.Substring($b51Raw41.IndexOf('{')) | ConvertFrom-Json
        $f2Bug51Ok41 = [bool]$b51Obj41.ok

        # 3. Strict sql_mode enforced in check-env.php, Test-QaDbRequirementsValues, Start-QaMariaDb INI, docs
        $checkEnvPhp41 = Join-Path $PSScriptRoot 'check-env.php'
        $sqlModePhp41 = @'
require $argv[1];
$mk = static function (string $mode): array {
    return evaluateLiveDbRequirements([
        'ver' => '11.4.14-MariaDB',
        'tz' => '+00:00',
        'global_tz' => '+00:00',
        'sys_tz' => 'UTC',
        'tz_diff' => '00:00:00',
        'tz_offset_sec' => 0,
        'cs' => 'utf8mb4',
        'col' => 'utf8mb4_unicode_ci',
        'max_packet' => 67108864,
        'innoDbSupport' => 'DEFAULT',
        'default_storage_engine' => 'InnoDB',
        'transaction_isolation' => 'REPEATABLE-READ',
        'sql_mode' => $mode,
        'grants' => ["GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION"],
    ], 'D:\\learn-data\\tools\\mariadb\\bin');
};
$getSt = static function (array $res, string $name = 'Live Database SQL Mode'): string {
    foreach ($res['checks'] as $c) {
        if ($c['name'] === $name) { return (string) $c['status']; }
    }
    return 'MISSING';
};
$goodProbe = $mk('STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION');
$cases = [
    'probeVerPass'    => $getSt($goodProbe, 'Live Database Version') === 'PASS',
    'probeCsPass'     => $getSt($goodProbe, 'Live Database Charset') === 'PASS',
    'emptyFail'       => $getSt($mk('')) === 'FAIL',
    'nonStrictFail'   => $getSt($mk('NO_ENGINE_SUBSTITUTION')) === 'FAIL',
    'strictTransPass' => $getSt($goodProbe) === 'PASS',
    'strictAllPass'   => $getSt($mk('STRICT_ALL_TABLES')) === 'PASS',
    'tradPass'        => $getSt($mk('TRADITIONAL')) === 'PASS',
    'tradAnsiFail'    => $getSt($mk('TRADITIONAL,ANSI_QUOTES')) === 'FAIL',
];
echo json_encode(['allOk' => !in_array(false, $cases, true), 'cases' => $cases]);
'@
        $prevNative41b = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $sqlRaw41 = (@(& $toolchain.PhpBin -r $sqlModePhp41 -- $checkEnvPhp41 2>&1) -join "`n").Trim()
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative41b
        }
        $sqlObj41 = $sqlRaw41.Substring($sqlRaw41.IndexOf('{')) | ConvertFrom-Json
        $psEmptyModeFail41 = -not (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode '').Ok
        $psNonStrictFail41 = -not (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'NO_ENGINE_SUBSTITUTION').Ok
        $psStrictAllPass41 = (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'STRICT_ALL_TABLES').Ok
        $psTradPass41 = (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'TRADITIONAL').Ok
        $startDbAst41 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'common.ps1') -FunctionName 'Start-QaMariaDb'
        $startDbPinsSqlMode41 = ($null -ne $startDbAst41) -and ($startDbAst41.Extent.Text -match 'sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION')
        $qaDoc41 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc41 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docsStrictMode41 = ($qaDoc41 -match 'STRICT_TRANS_TABLES') -and ($winDoc41 -match 'STRICT_TRANS_TABLES')
        $f3SqlModeOk41 = [bool]$sqlObj41.allOk -and $psEmptyModeFail41 -and $psNonStrictFail41 -and $psStrictAllPass41 -and $psTradPass41 -and $startDbPinsSqlMode41 -and $docsStrictMode41

        # 4. Tester::restoreCleanSnapshot() clearstatcache(true) + realpath() opcache_invalidate() (real PHP 8.4 CLI OPcache)
        $testerPath41 = Join-Path $repoRoot 'tests\integration\Core\Tester.php'
        $testerSrc41 = Get-Content -LiteralPath $testerPath41 -Raw -Encoding UTF8
        $testerStaticOk41 = ($testerSrc41 -match 'function restoreCleanSnapshot[\s\S]{0,1800}invalidateInstallOpcache\s*\(') `
            -and ($testerSrc41 -match 'function invalidateInstallOpcache[\s\S]{0,4000}clearstatcache\s*\(\s*true\s*\)') `
            -and ($testerSrc41 -match 'function invalidateInstallOpcache[\s\S]{0,4000}realpath\s*\(')
        $opWorkDir41 = Join-Path $t41Dir 'opcache-tester'
        New-Item -ItemType Directory -Path (Join-Path $opWorkDir41 'sub\data'), (Join-Path $opWorkDir41 'sub\custom\Espo\Custom'), (Join-Path $opWorkDir41 'sub\client\custom') -Force | Out-Null
        $opProbeScript41 = Join-Path $t41Dir 'probe-tester-opcache.php'
        $opProbeCode41 = @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$workDir = $argv[2];
require $repoRoot . '/vendor/autoload.php';
require $repoRoot . '/tests/integration/Core/Tester.php';
chdir($workDir);
file_put_contents('sub/data/config.php', "<?php return ['v' => 'mutated'];\n");
$before = include 'sub/data/config.php';
$cachedBefore = function_exists('opcache_is_script_cached') && opcache_is_script_cached('sub/data/config.php');

$rc = new ReflectionClass(\tests\integration\Core\Tester::class);
$tester = $rc->newInstanceWithoutConstructor();
$prop = $rc->getProperty('installPath');
$prop->setValue($tester, 'sub');
$meth = $rc->getMethod('restoreCleanSnapshot');
$fm = new \Espo\Core\Utils\File\Manager();
$ok = $meth->invoke($tester, $fm, ['data/config.php' => "<?php return ['v' => 'restored'];\n"]);
$after = include 'sub/data/config.php';
echo json_encode([
    'opcacheLoaded' => extension_loaded('Zend OPcache'),
    'cachedBefore'  => $cachedBefore,
    'before'        => $before['v'] ?? null,
    'restoreOk'     => $ok,
    'after'         => $after['v'] ?? null,
]);
'@
        [System.IO.File]::WriteAllText($opProbeScript41, $opProbeCode41, [System.Text.UTF8Encoding]::new($false))
        $prevNative41c = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $hasOpcache41 = ((@(& $toolchain.PhpBin -r "echo extension_loaded('Zend OPcache') ? '1' : '0';" 2>&1) -join '').Trim() -eq '1')
            $opArgs41 = [System.Collections.Generic.List[string]]::new()
            if (-not $hasOpcache41) { $opArgs41.Add('-d'); $opArgs41.Add('zend_extension=opcache') }
            $opArgs41.Add('-d'); $opArgs41.Add('opcache.enable=1')
            $opArgs41.Add('-d'); $opArgs41.Add('opcache.enable_cli=1')
            $opArgs41.Add('-d'); $opArgs41.Add('opcache.restrict_api=')
            $opArgs41.Add('-d'); $opArgs41.Add('opcache.file_update_protection=0')
            $opArgs41.Add('-d'); $opArgs41.Add('opcache.validate_timestamps=0')
            $opArgs41.Add($opProbeScript41)
            $opArgs41.Add($repoRoot)
            $opArgs41.Add($opWorkDir41)
            $opRaw41 = (@(& $toolchain.PhpBin @opArgs41 2>&1) -join "`n").Trim()
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative41c
        }
        $opObj41 = $opRaw41.Substring($opRaw41.IndexOf('{')) | ConvertFrom-Json
        $f4TesterOpcacheOk41 = $testerStaticOk41 -and [bool]$opObj41.opcacheLoaded -and [bool]$opObj41.cachedBefore `
            -and ($opObj41.before -eq 'mutated') -and [bool]$opObj41.restoreOk -and ($opObj41.after -eq 'restored')

        # 5. docs/QA.md:181 reflects isolated cleanHeadDir without poisoning build/EspoCRM-<version>
        $f5DocsSyncOk41 = ($qaDoc41 -notmatch '将 `build/EspoCRM-<version>` 清洗回干净 `HEAD`') `
            -and ($qaDoc41 -match 'espocrm-qa-cleanhead-')

        $ok41 = $f1ArtifactsOk41 -and $f2Bug51Ok41 -and $f3SqlModeOk41 -and $f4TesterOpcacheOk41 -and $f5DocsSyncOk41
        Add-HarnessTestResult `
            -Id 'T41-AUDIT-1658' `
            -Name 'AUDIT-1658 #1-#5: failure log isolation/order, BUG-51 narrow catches, strict sql_mode, Tester OPcache invalidation & QA.md cleanHead sync' `
            -Passed $ok41 `
            -Detail "f1Art=$f1ArtifactsOk41(legSw=$hasLegacySwitch41,noStale=$(-not $staleLeaked41),w1=$w1Preserved41,w2=$w2Preserved41,optIn=$optInLegacyOk41,vrOrd=$vrOrderBeforeReport41,vrArt=$vrPassesArtifactDir41,vcArt=$vcCallsSaveArt41,vcSnap=$vcSnapshotsLogs41), f2Bug51=$f2Bug51Ok41(catchTh=$($b51Obj41.catchThrowableCount),pdo=$($b51Obj41.hasPdo22001),up=$($b51Obj41.hasNarrowUploadCatch),cp=$($b51Obj41.hasNarrowCopyCatch)), f3Sql=$f3SqlModeOk41(php=$($sqlObj41.allOk),psEmpty=$psEmptyModeFail41,psNonStr=$psNonStrictFail41,psAll=$psStrictAllPass41,psTrad=$psTradPass41,ini=$startDbPinsSqlMode41,docs=$docsStrictMode41), f4Opcache=$f4TesterOpcacheOk41(static=$testerStaticOk41,loaded=$($opObj41.opcacheLoaded),cached=$($opObj41.cachedBefore),after=$($opObj41.after)), f5Doc=$f5DocsSyncOk41"
    }
    finally {
        if (Test-Path -LiteralPath $t41Dir) {
            Remove-QaDirectorySafe -Path $t41Dir
        }
    }
}
catch {
    Add-HarnessTestResult -Id 'T41-AUDIT-1658' -Name 'AUDIT-1658 #1-#5 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T42 (AUDIT-1815 #1-#6):
#   1. JobRunner::runThrowingException() Log::pushHandler() captures unstripped Forbidden previous;
#      zero dead `$e->getPrevious() instanceof Forbidden` or vacuous bare job error loopholes in ImportExport/BUG-08/BUG-12
#   2. verify-change.ps1 isolates single-file integration runs (new-integ, repro-target, repro-base, base-integ)
#      from dirty $repoRoot\phpunit.xml via New-QaPhpUnitShardConfig (-c) (AST + runtime poisoned phpunit.xml proof)
#   3. UploadUrlService fake HttpClientFactory asserts HttpClientOptions SSRF/stream invariants in both
#      AttachmentAndSettingsSecurityRegressionTest & BUG-51; regular-user ACL, empty/404/streaming-maxSize,
#      data/upload disk invariance & Portal Dompdf ACL covered
#   4. BUG-51 narrow per-vector upload catches + V5 ErrorSilent/disk check + Checker.php impact/auto-detect;
#      BUG-52 multi-field atomicity & sibling attribute invariance
#   5. Runtime execution of Sync-QaReproOverlayDir (non-poisoning liveBuildDir), Get-QaPhpServerArgs -d INI probe,
#      and Assert-QaEnvironmentPreflight AST parameter binding across all 5 entrypoints
#   6. check-env.php evaluatePhpWebTimeoutIni() max_input_time=-1/unset inherits max_execution_time and
#      max_execution_time=-1 is WARN (only 0 is unlimited)
# ---------------------------------------------------------------------------
try {
    $t42Dir = Join-Path $tmpRoot ("qa-harness-t42-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t42Dir -Force | Out-Null
    try {
        $vlbPath42 = Join-Path $PSScriptRoot 'repros\verify-live-bugs.php'
        $iePath42 = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\ImportExportRegressionTest.php'
        $attPath42 = Join-Path $repoRoot 'tests\integration\Espo\QaRegression\AttachmentAndSettingsSecurityRegressionTest.php'
        $vcPath42 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $vrPath42 = Join-Path $PSScriptRoot 'verify-repro.ps1'
        $cePath42 = Join-Path $PSScriptRoot 'check-env.php'

        # 1 + 3 + 4: PHP runtime + token-stripped verification
        $probeScript42 = Join-Path $t42Dir 'probe42.php'
        $probeCode42 = @'
<?php
declare(strict_types=1);
require $argv[1] . '/vendor/autoload.php';

$strip = static function (string $path): string {
    $tokens = token_get_all((string) file_get_contents($path));
    $out = '';
    foreach ($tokens as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
};
$extractFn = static function (string $code, string $fnName): string {
    $tokens = token_get_all($code);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

$vlbCode = $strip($argv[2]);
$ieCode = $strip($argv[3]);
$attCode = $strip($argv[4]);

// #1: Runtime proof executing the REAL `reproRunJobCapturingLoggedException()` extracted from
//     `verify-live-bugs.php` against REAL `Export\Jobs\Process::run()`, REAL `MassAction\Jobs\Process::run()`,
//     and REAL `JobRunner::runThrowingException()` — proving (a) production jobs strip `$previous`,
//     (b) the real transparent delegate spies capture & rethrow message-less `ForbiddenSilent`,
//     (c) `JobRunner` logs & rethrows `RuntimeException`, and (d) the pushed `Log` handler is deactivated in `finally`!
$evalJobHelperOk = false;
$helperDef = $extractFn($vlbCode, 'reproRunJobCapturingLoggedException');
if ($helperDef !== '') {
    $nsCode = <<<'PHP_NS'
namespace QaT42RealHelper;
use Espo\Core\Application;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Job\Job as JobInterface;
use Espo\Core\Job\JobDataLess as JobDataLessInterface;
use Espo\Core\Job\JobFactory;
use Espo\Core\Job\JobRunner;
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\MassAction as MassActionInterface;
use Espo\Core\MassAction\MassActionFactory;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\MassAction\Result as MassActionResult;
use Espo\Core\Utils\Log;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\User;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Entity;
use Espo\Tools\Export\Export as ExportTool;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Result as ExportResult;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;
PHP_NS;
    eval($nsCode . "\n" . $helperDef);
    $evalJobHelperOk = function_exists('\\QaT42RealHelper\\reproRunJobCapturingLoggedException');
}

$makeProcessProbe = static function (string $kind) use ($evalJobHelperOk): bool {
    if (!$evalJobHelperOk) {
        return false;
    }

    $em = new class ($kind) extends \Espo\Core\ORM\EntityManager {
        public function __construct(private string $kind) {}
        public function getRDBRepositoryByClass(string $className): \Espo\ORM\Repository\RDBRepository
        {
            $kind = $this->kind;
            return new class ($kind, $className) extends \Espo\ORM\Repository\RDBRepository {
                public function __construct(private string $kind, private string $className) {}
                public function getById(string $id): ?\Espo\ORM\Entity
                {
                    if ($this->className === \Espo\Entities\User::class) {
                        return new class () extends \Espo\Entities\User {
                            public function __construct() {}
                            public function getId(): string { return 'u1'; }
                            public function getUserName(): ?string { return 'u1'; }
                        };
                    }
                    if ($this->kind === 'export') {
                        return new class () extends \Espo\Entities\Export {
                            public function __construct() {}
                            public function getId(): string { return 'e1'; }
                            public function getCreatedBy(): \Espo\Core\Field\Link { return \Espo\Core\Field\Link::create('u1'); }
                            public function getParams(): \Espo\Tools\Export\Params { return \Espo\Tools\Export\Params::create('Contact'); }
                            public function setStatus(string $status): self { return $this; }
                        };
                    }
                    return new class () extends \Espo\Entities\MassAction {
                        public function __construct() {}
                        public function getId(): string { return 'm1'; }
                        public function getAction(): string { return 'update'; }
                        public function getCreatedBy(): \Espo\Core\Field\Link { return \Espo\Core\Field\Link::create('u1'); }
                        public function getParams(): \Espo\Core\MassAction\Params { return \Espo\Core\MassAction\Params::createWithIds('Note', ['n1']); }
                        public function getData(): \Espo\Core\MassAction\Data { return \Espo\Core\MassAction\Data::fromRaw((object) []); }
                        public function setStatus(string $status): self { return $this; }
                    };
                }
            };
        }
        public function getEntityById(string $entityType, string $id): ?\Espo\ORM\Entity
        {
            return new class () extends \Espo\Entities\User {
                public function __construct() {}
                public function getId(): string { return 'u1'; }
                public function getUserName(): ?string { return 'u1'; }
            };
        }
        public function saveEntity(\Espo\ORM\Entity $entity, array $options = []): void {}
    };
    $lang = (new \ReflectionClass(\Espo\Core\Utils\Language::class))->newInstanceWithoutConstructor();
    $scheduleUtil = (new \ReflectionClass(\Espo\Core\Job\ScheduleUtil::class))->newInstanceWithoutConstructor();

    $delegateExportFactory = new class () extends \Espo\Tools\Export\Factory {
        public function __construct() {}
        public function createForUser(\Espo\Entities\User $user): \Espo\Tools\Export\Export
        {
            return new class () extends \Espo\Tools\Export\Export {
                public function __construct() {}
                public function setParams(\Espo\Tools\Export\Params $params): self { return $this; }
                public function run(): \Espo\Tools\Export\Result
                {
                    throw new \Espo\Core\Exceptions\ForbiddenSilent();
                }
            };
        }
    };
    $delegateMassActionFactory = new class () extends \Espo\Core\MassAction\MassActionFactory {
        public function __construct() {}
        public function createForUser(string $action, string $entityType, \Espo\Entities\User $user): \Espo\Core\MassAction\MassAction
        {
            return new class () implements \Espo\Core\MassAction\MassAction {
                public function process(\Espo\Core\MassAction\Params $params, \Espo\Core\MassAction\Data $data): \Espo\Core\MassAction\Result
                {
                    throw new \Espo\Core\Exceptions\ForbiddenSilent();
                }
            };
        }
    };
    $delegateJobFactory = (new \ReflectionClass(\Espo\Core\Job\JobFactory::class))->newInstanceWithoutConstructor();

    $log = new class () extends \Espo\Core\Utils\Log {
        /** @var list<\Monolog\Handler\HandlerInterface> */
        public array $pushed = [];
        public function __construct()
        {
            parent::__construct('t42');
        }
        public function pushHandler(\Monolog\Handler\HandlerInterface $handler): \Espo\Core\Utils\Log
        {
            $this->pushed[] = $handler;
            return parent::pushHandler($handler);
        }
    };

    $injectableFactory = new class (
        $em,
        $lang,
        $scheduleUtil,
        $log,
        $delegateExportFactory,
        $delegateMassActionFactory,
        $delegateJobFactory,
    ) extends \Espo\Core\InjectableFactory {
        public function __construct(
            private \Espo\Core\ORM\EntityManager $em,
            private \Espo\Core\Utils\Language $lang,
            private \Espo\Core\Job\ScheduleUtil $scheduleUtil,
            private \Espo\Core\Utils\Log $log,
            private \Espo\Tools\Export\Factory $exportFactory,
            private \Espo\Core\MassAction\MassActionFactory $massActionFactory,
            private \Espo\Core\Job\JobFactory $jobFactory,
        ) {}

        public function create(string $className): object
        {
            return match ($className) {
                \Espo\Tools\Export\Factory::class => $this->exportFactory,
                \Espo\Core\MassAction\MassActionFactory::class => $this->massActionFactory,
                \Espo\Core\Job\JobFactory::class => $this->jobFactory,
                default => throw new \RuntimeException('Unexpected create: ' . $className),
            };
        }

        public function createWithBinding(string $className, \Espo\Core\Binding\BindingContainer $bindingContainer): object
        {
            $getBound = static function (\Espo\Core\Binding\BindingContainer $bc, string $iface): object {
                return $bc->getByInterface($iface)->getValue();
            };
            if ($className === \Espo\Core\Job\JobRunner::class) {
                $jf = $getBound($bindingContainer, \Espo\Core\Job\JobFactory::class);
                return new \Espo\Core\Job\JobRunner($jf, $this->scheduleUtil, $this->em, $this->log);
            }
            if ($className === \Espo\Tools\Export\Jobs\Process::class) {
                $ef = $getBound($bindingContainer, \Espo\Tools\Export\Factory::class);
                return new \Espo\Tools\Export\Jobs\Process($this->em, $ef, $this->lang);
            }
            if ($className === \Espo\Core\MassAction\Jobs\Process::class) {
                $mf = $getBound($bindingContainer, \Espo\Core\MassAction\MassActionFactory::class);
                return new \Espo\Core\MassAction\Jobs\Process($this->em, $mf, $this->lang);
            }
            throw new \RuntimeException('Unexpected createWithBinding: ' . $className);
        }
    };

    $container = new class ($log) extends \Espo\Core\Container {
        public function __construct(private \Espo\Core\Utils\Log $log) {}
        public function get(string $name): object { return $this->log; }
        public function has(string $name): bool { return true; }
        public function getByClass(string $className): object { return $this->log; }
    };

    $fakeApp = new class ($injectableFactory, $container) extends \Espo\Core\Application {
        public function __construct(
            private \Espo\Core\InjectableFactory $inf,
            private \Espo\Core\Container $cnt,
        ) {}
        public function getInjectableFactory(): \Espo\Core\InjectableFactory { return $this->inf; }
        public function getContainer(): \Espo\Core\Container { return $this->cnt; }
    };

    $jobClass = $kind === 'export'
        ? \Espo\Tools\Export\Jobs\Process::class
        : \Espo\Core\MassAction\Jobs\Process::class;
    $targetId = $kind === 'export' ? 'e1' : 'm1';
    $fakeJob = new class ($jobClass, $targetId) extends \Espo\Entities\Job {
        private string $status = \Espo\Core\Job\Job\Status::PENDING;
        public function __construct(private string $cls, private string $tid) {}
        public function hasId(): bool { return true; }
        public function getId(): string { return 'j1'; }
        public function getStatus(): string { return $this->status; }
        public function setStatus(string $status): self { $this->status = $status; return $this; }
        public function setPid(?int $pid): self { return $this; }
        public function setStartedAtNow(): self { return $this; }
        public function setExecutedAtNow(): self { return $this; }
        public function getScheduledJobId(): ?string { return null; }
        public function getJob(): ?string { return null; }
        public function getClassName(): ?string { return $this->cls; }
        public function getTargetId(): ?string { return $this->tid; }
        public function getTargetType(): ?string { return null; }
        public function getData(): \stdClass { return (object) []; }
    };

    $res = \QaT42RealHelper\reproRunJobCapturingLoggedException($fakeApp, $fakeJob);
    $expectedPrefix = $kind === 'export' ? 'Export job error: ' : 'Mass action job error: ';
    $handlerInactiveAfter = count($log->pushed) === 1
        && property_exists($log->pushed[0], 'active')
        && $log->pushed[0]->active === false;

    return ($res['rethrown'] instanceof \RuntimeException)
        && ($res['rethrown']->getMessage() === $expectedPrefix)
        && ($res['rethrown']->getPrevious() === null)
        && ($res['logged'] instanceof \RuntimeException)
        && ($res['inner'] instanceof \Espo\Core\Exceptions\ForbiddenSilent)
        && $handlerInactiveAfter
        && ($injectableFactory->create(\Espo\Tools\Export\Factory::class) === $delegateExportFactory)
        && ($injectableFactory->create(\Espo\Core\MassAction\MassActionFactory::class) === $delegateMassActionFactory);
};
$rtLogCaptureOk = $makeProcessProbe('export') && $makeProcessProbe('massAction');

$bug08Fn = $extractFn($vlbCode, 'runBug08ExportJobDeactivatedUserAcl');
$bug12Fn = $extractFn($vlbCode, 'runBug12MassActionIdleBypassAndInactiveUser');
$ieExportFn = $extractFn($ieCode, 'testIdleExportServiceLifecycleEnforcesOwnerIdorFieldAclExportDisabledAndPortalGuards');
$hasJobLogHelper = str_contains($vlbCode, 'function reproRunJobCapturingLoggedException(')
    && str_contains($vlbCode, 'ExportFactory::class, $spyExportFactory')
    && str_contains($vlbCode, 'MassActionFactory::class, $spyMassActionFactory')
    && str_contains($vlbCode, 'JobFactory::class, $spyJobFactory');

$ieNoDeadPrev = !str_contains($ieExportFn, '$e->getPrevious() instanceof Forbidden');
$ieUsesLogCapture = str_contains($ieExportFn, 'pushHandler(')
    && str_contains($ieExportFn, 'context[\'exception\']')
    && str_contains($ieExportFn, 'ExportFactory::class, $spyExportFactory')
    && str_contains($ieExportFn, 'JobFactory::class, $spyJobFactory');
$b08NoDeadPrev = !str_contains($bug08Fn, '$e->getPrevious() instanceof Forbidden');
$b08NoBareLoophole = !(bool) preg_match('/trim\s*\(\s*\$rawMsg\s*\)\s*===\s*[\'"]Export job error:[\'"]/', $bug08Fn);
$b08UsesHelper = str_contains($bug08Fn, 'reproRunJobCapturingLoggedException(') && str_contains($bug08Fn, '$jobRun[\'inner\']');
$b12NoDeadPrev = !str_contains($bug12Fn, '$e->getPrevious() instanceof Forbidden');
$b12NoBareLoophole = !(bool) preg_match('/trim\s*\(\s*\$e->getMessage\(\)\s*\)\s*===\s*[\'"]Mass action job error:[\'"]/', $bug12Fn);
$b12UsesHelper = str_contains($bug12Fn, 'reproRunJobCapturingLoggedException(') && str_contains($bug12Fn, '$delJobRun[\'inner\']') && str_contains($bug12Fn, '$idleJobRun[\'inner\']');

// #3: UploadUrlService HttpClientOptions invariants + regular-user/streaming/Portal/SendException/fallback coverage
$attUploadFn = $extractFn($attCode, 'testUploadUrlServicePositiveFlowCopyAndDompdfImageSourceProviderAcl');
$bug51Fn = $extractFn($vlbCode, 'runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow');

$attChecksOpts = str_contains($attUploadFn, 'redirect->allow')
    && str_contains($attUploadFn, 'internalHostRestriction->restrict')
    && str_contains($attUploadFn, '->stream')
    && str_contains($attUploadFn, '->protocols');
$b51ChecksOpts = str_contains($bug51Fn, 'redirect->allow')
    && str_contains($bug51Fn, 'internalHostRestriction->restrict')
    && str_contains($bug51Fn, '->stream')
    && str_contains($bug51Fn, '->protocols');
$attRegUserAndBounds = str_contains($attUploadFn, 'Image size should not exceed')
    && str_contains($attUploadFn, 'emptyBodyUrl')
    && str_contains($attUploadFn, 'HttpClientSendException')
    && str_contains($attUploadFn, 'noHeaderQueryUrl')
    && str_contains($attUploadFn, 'paramMimeUrl')
    && !str_contains($attUploadFn, 'notFoundUrl')
    && str_contains($attUploadFn, 'portalImageProvider')
    && str_contains($attUploadFn, "'attachmentUploadMaxSize'")
    && str_contains($attUploadFn, 'assertLessThan')
    && str_contains($attUploadFn, "'relatedType'")
    && (substr_count($attUploadFn, '->uploadImage(') >= 10);

// #4: BUG-51 narrow per-vector upload catches + V5 ErrorSilent/disk check + Checker.php source;
//     BUG-52 multi-field atomicity & sibling attributes
$b51NarrowProbe = str_contains($bug51Fn, 'allowBadImageUploadError')
    && str_contains($bug51Fn, 'allowPdoOverflow')
    && !(bool) preg_match('/catch\s*\(\s*EspoError\s*\|\s*Forbidden\s+\$e\s*\)/', $bug51Fn)
    && str_contains($bug51Fn, 'v5NewUploadFiles')
    && str_contains($vlbCode, 'application/Espo/Tools/Attachment/Checker.php');

$bug52Fn = $extractFn($vlbCode, 'runBug52DataPrivacyErasorCompositeFieldEditAclBypass');
$b52Atomicity = (bool) preg_match("/\['description',\s*'lastName'\]/", $bug52Fn)
    && (bool) preg_match("/\['description',\s*'address'\]/", $bug52Fn)
    && str_contains($bug52Fn, "'firstName'")
    && str_contains($bug52Fn, "'addressCity'");

// #6: check-env.php evaluatePhpWebTimeoutIni()
require $argv[5];
$exNeg1 = evaluatePhpWebTimeoutIni('-1', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true);
$exZero = evaluatePhpWebTimeoutIni('0', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true);
$ex30   = evaluatePhpWebTimeoutIni('30', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true);
$ex180  = evaluatePhpWebTimeoutIni('180', 'PHP max_execution_time (php.ini)', 180, 'php.ini', true);
$inUnsetWith30  = evaluatePhpWebTimeoutIni(false, 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex30);
$inNeg1With30   = evaluatePhpWebTimeoutIni('-1', 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex30);
$inUnsetWith180 = evaluatePhpWebTimeoutIni(false, 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex180);
$inNeg1With0    = evaluatePhpWebTimeoutIni('-1', 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $exZero);
$inZeroWith30   = evaluatePhpWebTimeoutIni('0', 'PHP max_input_time (php.ini)', 180, 'php.ini', false, $ex30);

$f6Ok = ($exNeg1['status'] === 'WARN')
    && ($exZero['status'] === 'PASS')
    && ($ex30['status'] === 'WARN')
    && ($ex180['status'] === 'PASS')
    && ($inUnsetWith30['status'] === 'WARN') && str_contains($inUnsetWith30['value'], 'inherits')
    && ($inNeg1With30['status'] === 'WARN') && str_contains($inNeg1With30['value'], 'inherits')
    && ($inUnsetWith180['status'] === 'PASS') && str_contains($inUnsetWith180['value'], 'inherits')
    && ($inNeg1With0['status'] === 'PASS') && str_contains($inNeg1With0['value'], 'inherits')
    && ($inZeroWith30['status'] === 'PASS');

echo json_encode([
    'f1' => [
        'ok' => $rtLogCaptureOk && $hasJobLogHelper && $ieNoDeadPrev && $ieUsesLogCapture
            && $b08NoDeadPrev && $b08NoBareLoophole && $b08UsesHelper
            && $b12NoDeadPrev && $b12NoBareLoophole && $b12UsesHelper,
        'rt' => $rtLogCaptureOk,
        'hlp' => $hasJobLogHelper,
        'ie' => $ieNoDeadPrev && $ieUsesLogCapture,
        'b08' => $b08NoDeadPrev && $b08NoBareLoophole && $b08UsesHelper,
        'b12' => $b12NoDeadPrev && $b12NoBareLoophole && $b12UsesHelper,
    ],
    'f3' => [
        'ok' => $attChecksOpts && $b51ChecksOpts && $attRegUserAndBounds,
        'attOpts' => $attChecksOpts,
        'b51Opts' => $b51ChecksOpts,
        'attBounds' => $attRegUserAndBounds,
    ],
    'f4' => [
        'ok' => $b51NarrowProbe && $b52Atomicity,
        'b51' => $b51NarrowProbe,
        'b52' => $b52Atomicity,
    ],
    'f6' => [
        'ok' => $f6Ok,
        'exNeg1' => $exNeg1['status'],
        'inUnset30' => $inUnsetWith30['status'],
        'inNeg1_30' => $inNeg1With30['status'],
        'inNeg1_0' => $inNeg1With0['status'],
    ],
]);
'@
        [System.IO.File]::WriteAllText($probeScript42, $probeCode42, [System.Text.UTF8Encoding]::new($false))
        $prevNative42 = $PSNativeCommandUseErrorActionPreference
        $exit42 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $p42Raw = (@(& $toolchain.PhpBin $probeScript42 $repoRoot $vlbPath42 $iePath42 $attPath42 $cePath42 2>&1) -join "`n").Trim()
            $exit42 = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNative42
        }
        $p42Obj = if ($exit42 -eq 0 -and $p42Raw.Contains('{')) { $p42Raw.Substring($p42Raw.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $f1Ok42 = ($exit42 -eq 0) -and ($null -ne $p42Obj) -and [bool]$p42Obj.f1.ok
        $f3Ok42 = ($exit42 -eq 0) -and ($null -ne $p42Obj) -and [bool]$p42Obj.f3.ok

        # #4b: verify-change.ps1 BUG-51 auto-detect includes Tools/Attachment/Checker.php
        $vcSrc42 = Get-Content -LiteralPath $vcPath42 -Raw -Encoding UTF8
        $b51CheckerTrigger42 = ($vcSrc42 -match 'Tools/Attachment/Checker\\\.php\$[^\r\n]*\r?\n[^\r\n]*BUG-51-upload-url') `
            -or ($vcSrc42 -match 'UploadUrlService[^\r\n]*Checker[^\r\n]*\r?\n[^\r\n]*BUG-51-upload-url')
        $f4Ok42 = ($exit42 -eq 0) -and ($null -ne $p42Obj) -and [bool]$p42Obj.f4.ok -and $b51CheckerTrigger42

        # #2: verify-change.ps1 single-file integration runs isolate via New-QaPhpUnitShardConfig (-c)
        #     + repo-root anchoring for relative -ReproTestPath + --no-configuration fallback
        #     + runtime proof running PHPUnit with -c <shardCfg> from a directory containing a broken phpunit.xml
        $vcAst42 = Parse-PowerShellAst -ScriptPath $vcPath42
        $vcSingleShardCalls42 = @($vcAst42.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'New-QaPhpUnitShardConfig'
        }, $true))
        $vcShardSuiteNames42 = @($vcSingleShardCalls42 | ForEach-Object { $_.Extent.Text })
        $hasShardNewInteg42 = @($vcShardSuiteNames42 | Where-Object { $_ -match '\$newIntegPhpUnitCfg\b' }).Count -ge 1
        $hasShardReproTarget42 = @($vcShardSuiteNames42 | Where-Object { $_ -match '\$reproTargetPhpUnitCfg\b' }).Count -ge 1
        $hasShardReproBase42 = @($vcShardSuiteNames42 | Where-Object { $_ -match '\$reproBasePhpUnitCfg\b' }).Count -ge 1
        $hasShardBaseInteg42 = @($vcShardSuiteNames42 | Where-Object { $_ -match '\$baseIntegPhpUnitCfg\b' }).Count -ge 1
        $hasReproAnchored42 = ($vcSrc42 -match 'repoAnchoredRepro') -and ($vcSrc42 -match 'GetUnresolvedProviderPathFromPSPath')
        $hasNoConfigFallback42 = ([regex]::Matches($vcSrc42, '--no-configuration')).Count -ge 2
        $vcSingleIsoAstOk42 = ($vcSingleShardCalls42.Count -ge 6) `
            -and $hasShardNewInteg42 -and $hasShardReproTarget42 -and $hasShardReproBase42 -and $hasShardBaseInteg42 `
            -and $hasReproAnchored42 -and $hasNoConfigFallback42

        $poisonDir42 = Join-Path $t42Dir 'poison-cwd'
        New-Item -ItemType Directory -Path $poisonDir42 -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $poisonDir42 'phpunit.xml'), '<broken-xml-must-not-be-loaded', [System.Text.UTF8Encoding]::new($false))
        $miniTest42 = Join-Path $t42Dir 'T42IsolatedDummyTest.php'
        [System.IO.File]::WriteAllText($miniTest42, "<?php`nuse PHPUnit\Framework\TestCase;`nfinal class T42IsolatedDummyTest extends TestCase { public function testOk(): void { `$this->assertTrue(true); } }`n", [System.Text.UTF8Encoding]::new($false))
        $shardCfg42 = Join-Path $t42Dir 'phpunit-isolated-t42.xml'
        $null = New-QaPhpUnitShardConfig -OutputPath $shardCfg42 -RepoRoot $repoRoot -SuiteName 't42-iso' -TestFiles @($miniTest42)
        $phpunitBin42 = Join-Path $repoRoot 'vendor\bin\phpunit'
        $prevNative42b = $PSNativeCommandUseErrorActionPreference
        $isoPoisonExit42 = -1
        $unisoPoisonExit42 = 0
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            Push-Location $poisonDir42
            try {
                $null = & $toolchain.PhpBin $phpunitBin42 -c $shardCfg42 --no-progress 2>&1
                $isoPoisonExit42 = $LASTEXITCODE
                $null = & $toolchain.PhpBin $phpunitBin42 $miniTest42 --no-progress 2>&1
                $unisoPoisonExit42 = $LASTEXITCODE
            }
            finally { Pop-Location }
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative42b }
        $f2RtOk42 = ($isoPoisonExit42 -eq 0) -and ($unisoPoisonExit42 -ne 0)
        $f2Ok42 = $vcSingleIsoAstOk42 -and $f2RtOk42

        # #5: Runtime execution of Sync-QaReproOverlayDir + Get-QaPhpServerArgs -d INI probe + Assert-QaEnvironmentPreflight args
        $fnSync42 = Get-AstFunctionDefinition -ScriptPath $vrPath42 -FunctionName 'Sync-QaReproOverlayDir'
        if ($null -eq $fnSync42) { throw 'Sync-QaReproOverlayDir not found in verify-repro.ps1.' }
        Invoke-Expression $fnSync42.Extent.Text
        $syncRepo42 = Join-Path $t42Dir 'sync-repo'
        $syncLive42 = Join-Path $t42Dir 'sync-live'
        $syncClean42 = Join-Path $t42Dir 'sync-clean'
        New-Item -ItemType Directory -Path (Join-Path $syncRepo42 'application\Espo\Core'), (Join-Path $syncLive42 'application\Espo\Core') -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $syncRepo42 'application\Espo\Core\Sample.php'), "<?php // HEAD_CLEAN`n", [System.Text.UTF8Encoding]::new($false))
        $prevNative42c = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $null = & git -C $syncRepo42 init -q 2>&1
            $null = & git -C $syncRepo42 config user.email 'qa@example.test' 2>&1
            $null = & git -C $syncRepo42 config user.name 'QA' 2>&1
            $null = & git -C $syncRepo42 add -A 2>&1
            $null = & git -C $syncRepo42 commit -q -m 'init' 2>&1
            $syncHeadSha42 = ((& git -C $syncRepo42 rev-parse HEAD 2>&1) -join '').Trim()
            # Mutate tracked file + add untracked dirty file in fake repo & live build dir
            [System.IO.File]::WriteAllText((Join-Path $syncRepo42 'application\Espo\Core\Sample.php'), "<?php // DIRTY_WORKTREE`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncRepo42 'application\Espo\Core\UntrackedDirty.php'), "<?php // UNTRACKED`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncLive42 'application\Espo\Core\Sample.php'), "<?php // DIRTY_WORKTREE`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncLive42 'application\Espo\Core\UntrackedDirty.php'), "<?php // UNTRACKED`n", [System.Text.UTF8Encoding]::new($false))
            [System.IO.File]::WriteAllText((Join-Path $syncLive42 '.qa-build-meta.json'), '{"version":"10.1.4","headSha":"' + $syncHeadSha42 + '","isOverlay":false,"dirtyAppInstall":0}', [System.Text.UTF8Encoding]::new($false))
            Copy-Item -LiteralPath $syncLive42 -Destination $syncClean42 -Recurse -Force
            $syncRes42 = Sync-QaReproOverlayDir -RepoRoot $syncRepo42 -TargetDir $syncClean42 -RefSha $syncHeadSha42 -EspoVersion '10.1.4'
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative42c }
        $liveMetaAfter42 = Get-Content -LiteralPath (Join-Path $syncLive42 '.qa-build-meta.json') -Raw | ConvertFrom-Json
        $cleanMetaAfter42 = Get-Content -LiteralPath (Join-Path $syncClean42 '.qa-build-meta.json') -Raw | ConvertFrom-Json
        $cleanSample42 = Get-Content -LiteralPath (Join-Path $syncClean42 'application\Espo\Core\Sample.php') -Raw
        $syncRtOk42 = (-not [bool]$liveMetaAfter42.isOverlay) `
            -and (Test-Path -LiteralPath (Join-Path $syncLive42 'application\Espo\Core\UntrackedDirty.php')) `
            -and [bool]$cleanMetaAfter42.isOverlay `
            -and ($cleanSample42 -match 'HEAD_CLEAN') `
            -and (-not (Test-Path -LiteralPath (Join-Path $syncClean42 'application\Espo\Core\UntrackedDirty.php')))

        # Runtime PHP subprocess using -d slice from Get-QaPhpServerArgs
        $rawSrvArgs42 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\router.php')
        $dArgs42 = [System.Collections.Generic.List[string]]::new()
        for ($di = 0; $di -lt $rawSrvArgs42.Count - 1; $di++) {
            if ($rawSrvArgs42[$di] -eq '-d') {
                $dArgs42.Add('-d')
                $dArgs42.Add($rawSrvArgs42[$di + 1])
                $di++
            }
        }
        $dArgs42.Add('-r')
        $dArgs42.Add('echo json_encode(["mem"=>ini_get("memory_limit"),"tz"=>ini_get("date.timezone"),"fu"=>ini_get("file_uploads"),"pm"=>ini_get("post_max_size"),"um"=>ini_get("upload_max_filesize"),"met"=>ini_get("max_execution_time"),"mit"=>ini_get("max_input_time")]);')
        $prevNative42d = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $iniOut42 = (@(& $toolchain.PhpBin @dArgs42 2>&1) -join "`n").Trim()
            $iniExit42 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative42d }
        $iniObj42 = if ($iniExit42 -eq 0 -and $iniOut42.StartsWith('{')) { $iniOut42 | ConvertFrom-Json } else { $null }
        $srvIniRtOk42 = ($iniExit42 -eq 0) -and ($null -ne $iniObj42) `
            -and ($iniObj42.mem -eq '512M') -and ($iniObj42.tz -eq 'UTC') `
            -and ($iniObj42.fu -eq '1') -and ($iniObj42.pm -eq '50M') -and ($iniObj42.um -eq '50M') `
            -and ($iniObj42.met -eq '180') -and ($iniObj42.mit -eq '180')

        # AST bound parameters on Assert-QaEnvironmentPreflight across all 5 entrypoints
        $pfParamOk42 = $true
        foreach ($epName42 in @('run-regression.ps1', 'verify-change.ps1', 'verify-repro.ps1', 'http-smoke.ps1', 'run-live-repros.ps1')) {
            $epAst42 = Parse-PowerShellAst -ScriptPath (Join-Path $PSScriptRoot $epName42)
            $pfCmd42 = @($epAst42.FindAll({
                param($n)
                $n -is [System.Management.Automation.Language.CommandAst] -and
                $n.GetCommandName() -eq 'Assert-QaEnvironmentPreflight'
            }, $true)) | Select-Object -First 1
            if ($null -eq $pfCmd42) { $pfParamOk42 = $false; continue }
            $pfParams42 = @($pfCmd42.CommandElements | Where-Object { $_ -is [System.Management.Automation.Language.CommandParameterAst] } | ForEach-Object { $_.ParameterName })
            if ($pfParams42 -notcontains 'NeedsDb' -or $pfParams42 -notcontains 'CheckLiveDb' -or $pfParams42 -notcontains 'RequiredDbNames') {
                $pfParamOk42 = $false
            }
        }
        $f5Ok42 = $syncRtOk42 -and $srvIniRtOk42 -and $pfParamOk42
        $f6Ok42 = ($exit42 -eq 0) -and ($null -ne $p42Obj) -and [bool]$p42Obj.f6.ok

        $ok42 = ($exit42 -eq 0) -and $f1Ok42 -and $f2Ok42 -and $f3Ok42 -and $f4Ok42 -and $f5Ok42 -and $f6Ok42
        Add-HarnessTestResult `
            -Id 'T42-AUDIT-1815' `
            -Name 'AUDIT-1815 #1-#6: JobRunner Log::pushHandler capture, single-integ phpunit.xml isolation, UploadUrlService Options/ACL/bounds, BUG-51/52 tightening, runtime harness & max_input_time fallback' `
            -Passed $ok42 `
            -Detail "exit=$exit42, f1JobLog=$f1Ok42(rt=$($null -ne $p42Obj -and $p42Obj.f1.rt),hlp=$($null -ne $p42Obj -and $p42Obj.f1.hlp),ie=$($null -ne $p42Obj -and $p42Obj.f1.ie),b08=$($null -ne $p42Obj -and $p42Obj.f1.b08),b12=$($null -ne $p42Obj -and $p42Obj.f1.b12)), f2SingleIso=$f2Ok42(ast=$vcSingleIsoAstOk42,rt=$f2RtOk42), f3UploadOpts=$f3Ok42(att=$($null -ne $p42Obj -and $p42Obj.f3.attOpts),b51=$($null -ne $p42Obj -and $p42Obj.f3.b51Opts),bounds=$($null -ne $p42Obj -and $p42Obj.f3.attBounds)), f4Bug51_52=$f4Ok42(b51=$($null -ne $p42Obj -and $p42Obj.f4.b51),b52=$($null -ne $p42Obj -and $p42Obj.f4.b52),chk=$b51CheckerTrigger42), f5Runtime=$f5Ok42(sync=$syncRtOk42,ini=$srvIniRtOk42,pf=$pfParamOk42), f6TimeoutIni=$f6Ok42(exNeg1=$(if ($null -ne $p42Obj) { $p42Obj.f6.exNeg1 } else { 'null' }),inUnset30=$(if ($null -ne $p42Obj) { $p42Obj.f6.inUnset30 } else { 'null' }),inNeg1_30=$(if ($null -ne $p42Obj) { $p42Obj.f6.inNeg1_30 } else { 'null' }))"
    }
    finally {
        if (Test-Path -LiteralPath $t42Dir) { Remove-QaDirectorySafe -Path $t42Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T42-AUDIT-1815' -Name 'AUDIT-1815 #1-#6 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T43 (AUDIT-2037A):
#   1. repro-bootstrap.php auto_prepend_file beats vendor/bin/phpunit class-aliases.php race (real SaveContext override),
#      ESPO_QA_REPRO_BOOTSTRAPPED idempotency, require_once, trait/enum guards, and tests\integration\ classMap rewrite;
#      verify-change.ps1 & verify-repro.ps1 pass -d auto_prepend_file=<repro-bootstrap.php> when overriding
#   2. Resolve-VcImpactMapping covers InlineAttachmentUtil & ORM concurrency (BaseEntity/RDBRelations/RDBRepository/Database)
#   3. Live DB preflight (check-env.php + common.ps1 + Start-QaMariaDb) requires InnoDB=DEFAULT & valid transaction_isolation
#   4. check-env.php probes Dom\HTMLDocument, finfo, GD JPG/GIF/WEBP, getmypid/escapeshellarg, and PHP CLI OPcache
#   5. Tester::reset() force-invalidates OPcache (real PHP 8.4 CLI OPcache validate_timestamps=0 proof)
# ---------------------------------------------------------------------------
try {
    $t43Dir = Join-Path $tmpRoot ("qa-harness-t43-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t43Dir -Force | Out-Null
    try {
        $reproBoot43 = Join-Path $PSScriptRoot 'repro-bootstrap.php'
        $vcPath43 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $vrPath43 = Join-Path $PSScriptRoot 'verify-repro.ps1'
        $cePath43 = Join-Path $PSScriptRoot 'check-env.php'
        $commonPath43 = Join-Path $PSScriptRoot 'common.ps1'
        $phpunitBin43 = Join-Path $repoRoot 'vendor\bin\phpunit'

        # 1a. Real PHPUnit runtime proof: modified SaveContext in ESPO_QA_OVERRIDE_APP_DIR beats class-aliases.php via auto_prepend_file
        $ovApp43 = Join-Path $t43Dir 'ov-app'
        $ovSaveCtxPath43 = Join-Path $ovApp43 'ORM\Repository\Option\SaveContext.php'
        New-Item -ItemType Directory -Path (Split-Path -Parent $ovSaveCtxPath43), (Join-Path $ovApp43 'Resources\defaults') -Force | Out-Null
        $origSaveCtx43 = Get-Content -LiteralPath (Join-Path $repoRoot 'application\Espo\ORM\Repository\Option\SaveContext.php') -Raw -Encoding UTF8
        $modSaveCtx43 = $origSaveCtx43 -replace '\}\s*$', "`n    public static function qaT43OverrideMarker(): string { return 'FROM_OVERRIDE'; }`n}`n"
        [System.IO.File]::WriteAllText($ovSaveCtxPath43, $modSaveCtx43, [System.Text.UTF8Encoding]::new($false))
        Copy-Item -LiteralPath (Join-Path $repoRoot 'application\Espo\Resources\defaults\class-aliases.php') -Destination (Join-Path $ovApp43 'Resources\defaults\class-aliases.php') -Force

        $miniTest43 = Join-Path $t43Dir 'T43SaveContextPrependTest.php'
        [System.IO.File]::WriteAllText($miniTest43, @"
<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
final class T43SaveContextPrependTest extends TestCase {
    public function testSaveContextLoadedFromOverride(): void {
        `$this->assertTrue(defined('ESPO_QA_REPRO_BOOTSTRAPPED'));
        `$this->assertTrue(class_exists('Espo\Core\ORM\Repository\Option\SaveContext', false));
        `$this->assertTrue(method_exists(\Espo\ORM\Repository\Option\SaveContext::class, 'qaT43OverrideMarker'));
        `$this->assertSame('FROM_OVERRIDE', \Espo\ORM\Repository\Option\SaveContext::qaT43OverrideMarker());
    }
}
"@, [System.Text.UTF8Encoding]::new($false))
        $shardCfg43 = Join-Path $t43Dir 'phpunit-t43.xml'
        $null = New-QaPhpUnitShardConfig -OutputPath $shardCfg43 -RepoRoot $repoRoot -SuiteName 't43-prepend' -TestFiles @($miniTest43)

        $prevNative43 = $PSNativeCommandUseErrorActionPreference
        $prevOv43 = [Environment]::GetEnvironmentVariable('ESPO_QA_OVERRIDE_APP_DIR', 'Process')
        $prependPassExit43 = -1
        $noPrependFailExit43 = 0
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $env:ESPO_QA_OVERRIDE_APP_DIR = $ovApp43
            $null = & $toolchain.PhpBin -d "auto_prepend_file=$reproBoot43" $phpunitBin43 --bootstrap $reproBoot43 -c $shardCfg43 --no-progress 2>&1
            $prependPassExit43 = $LASTEXITCODE
            $null = & $toolchain.PhpBin $phpunitBin43 --bootstrap $reproBoot43 -c $shardCfg43 --no-progress 2>&1
            $noPrependFailExit43 = $LASTEXITCODE

            # 1a2. When override dir lacks SaveContext.php (simulating BaseRef missing a new HEAD class),
            #      repro-bootstrap.php MUST NOT leak HEAD's SaveContext via repo class-aliases.php before setPsr4!
            $ovMissingDir43 = Join-Path $t43Dir 'ov-missing-savectx\application\Espo'
            New-Item -ItemType Directory -Path (Join-Path $ovMissingDir43 'Resources\defaults') -Force | Out-Null
            Copy-Item -LiteralPath (Join-Path $repoRoot 'application\Espo\Resources\defaults\class-aliases.php') -Destination (Join-Path $ovMissingDir43 'Resources\defaults\class-aliases.php') -Force
            $missingLeakScript43 = Join-Path $t43Dir 'check-missing-leak43.php'
            [System.IO.File]::WriteAllText($missingLeakScript43, "<?php echo class_exists('Espo\\ORM\\Repository\\Option\\SaveContext', false) ? 'LEAKED' : 'CLEAN';`n", [System.Text.UTF8Encoding]::new($false))
            $env:ESPO_QA_OVERRIDE_APP_DIR = $ovMissingDir43
            $missingLeakOut43 = (@(& $toolchain.PhpBin -d "auto_prepend_file=$reproBoot43" $missingLeakScript43 2>&1) -join "`n").Trim()
            $missingLeakExit43 = $LASTEXITCODE
        }
        finally {
            [Environment]::SetEnvironmentVariable('ESPO_QA_OVERRIDE_APP_DIR', $prevOv43, 'Process')
            $PSNativeCommandUseErrorActionPreference = $prevNative43
        }
        $prependRtOk43 = ($prependPassExit43 -eq 0) -and ($noPrependFailExit43 -ne 0) -and ($missingLeakExit43 -eq 0) -and ($missingLeakOut43 -eq 'CLEAN')

        # 1b. Optimized Composer ClassLoader::$classMap rewrite for tests\integration\ + static checks
        $ovInteg43 = Join-Path $t43Dir 'ov-integ'
        $ovIntegClsFile43 = Join-Path $ovInteg43 'Espo\T43ClassMapProbe.php'
        New-Item -ItemType Directory -Path (Split-Path -Parent $ovIntegClsFile43) -Force | Out-Null
        [System.IO.File]::WriteAllText($ovIntegClsFile43, "<?php namespace tests\integration\Espo; final class T43ClassMapProbe {}`n", [System.Text.UTF8Encoding]::new($false))
        $cmProbeScript43 = Join-Path $t43Dir 'probe-cm43.php'
        [System.IO.File]::WriteAllText($cmProbeScript43, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$reproBoot = $argv[2];
$ovInteg = $argv[3];
/** @var \Composer\Autoload\ClassLoader $loader */
$loader = require $repoRoot . '/vendor/autoload.php';
$loader->addClassMap([
    'tests\\integration\\Espo\\T43ClassMapProbe' => $repoRoot . '/tests/integration/Espo/T43ClassMapProbe.php',
]);
putenv('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR=' . $ovInteg);
require $reproBoot;
$found = $loader->findFile('tests\\integration\\Espo\\T43ClassMapProbe');
$expected = realpath($ovInteg . '/Espo/T43ClassMapProbe.php');
$foundReal = is_string($found) ? realpath($found) : false;
echo json_encode([
    'found' => $found,
    'expected' => $expected,
    'matched' => ($foundReal !== false && $expected !== false && strtolower($foundReal) === strtolower($expected)),
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $prevNative43b = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $cmRaw43 = (@(& $toolchain.PhpBin $cmProbeScript43 $repoRoot $reproBoot43 $ovInteg43 2>&1) -join "`n").Trim()
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative43b }
        $cmObj43 = if ($cmRaw43.Contains('{')) { $cmRaw43.Substring($cmRaw43.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $reproBootSrc43 = Get-Content -LiteralPath $reproBoot43 -Raw -Encoding UTF8
        $bootStaticOk43 = ($reproBootSrc43 -match 'ESPO_QA_REPRO_BOOTSTRAPPED') `
            -and ($reproBootSrc43 -notmatch '(?m)^\s*require\s+\$candidate\s*;') `
            -and ($reproBootSrc43 -match 'require_once\s+\$candidate\s*;') `
            -and ($reproBootSrc43 -match 'trait_exists') -and ($reproBootSrc43 -match 'enum_exists')
        $vcSrc43 = Get-Content -LiteralPath $vcPath43 -Raw -Encoding UTF8
        $vrSrc43 = Get-Content -LiteralPath $vrPath43 -Raw -Encoding UTF8
        $vcPrependWired43 = ([regex]::Matches($vcSrc43, 'auto_prepend_file=')).Count -ge 2
        $vrPrependWired43 = ([regex]::Matches($vrSrc43, 'auto_prepend_file=')).Count -ge 1
        $f1Ok43 = $prependRtOk43 -and ($null -ne $cmObj43) -and [bool]$cmObj43.matched -and $bootStaticOk43 -and $vcPrependWired43 -and $vrPrependWired43

        # 2. Resolve-VcImpactMapping: InlineAttachmentUtil & ORM concurrency (BaseEntity/RDBRelations/RDBRepository/Database)
        $fnResolve43 = Get-AstFunctionDefinition -ScriptPath $vcPath43 -FunctionName 'Resolve-VcImpactMapping'
        Invoke-Expression $fnResolve43.Extent.Text
        $impHtml43 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Utils/InlineAttachment/InlineAttachmentUtil.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $impHtmlPaths43 = @($impHtml43.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
        $impHtmlFallback43 = @($impHtml43.MappingReasons | Where-Object { $_.Reason -like '*Safety fallback*' }).Count
        $impHtmlOk43 = ($impHtmlFallback43 -eq 0) `
            -and ($impHtmlPaths43 -contains 'tests/integration/Espo/Record/WysiwygInlineAttachmentTest.php') `
            -and ($impHtmlPaths43 -contains 'tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') `
            -and (@($impHtmlPaths43 | Where-Object { $_ -like 'tests/integration/Espo/Email/*' }).Count -gt 0) `
            -and (@($impHtmlPaths43 | Where-Object { $_ -like 'tests/integration/Espo/Tools/Pdf/*' }).Count -gt 0) `
            -and (@($impHtmlPaths43 | Where-Object { $_ -like 'tests/integration/Espo/Attachment/*' }).Count -gt 0)

        $ormTargets43 = @(
            'application/Espo/ORM/BaseEntity.php',
            'application/Espo/ORM/Relation/RDBRelations.php',
            'application/Espo/ORM/Repository/RDBRepository.php',
            'application/Espo/Core/Repositories/Database.php'
        )
        $impOrmOk43 = $true
        foreach ($ormSrc43 in $ormTargets43) {
            $impOrm43 = Resolve-VcImpactMapping -ChangedAppFiles @($ormSrc43) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            $ormPaths43 = @($impOrm43.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
            $ormFb43 = @($impOrm43.MappingReasons | Where-Object { $_.Reason -like '*Safety fallback*' }).Count
            if (
                $ormFb43 -ne 0 -or
                ($ormPaths43 -notcontains 'tests/integration/Espo/QaRegression/ConcurrentWriteRegressionTest.php') -or
                ($ormPaths43 -notcontains 'tests/integration/Espo/QaRegression/MultiProcessConcurrentWriteRegressionTest.php') -or
                (@($ormPaths43 | Where-Object { $_ -like 'tests/integration/Espo/Core/ORM/*' }).Count -eq 0)
            ) {
                $impOrmOk43 = $false
            }
        }
        $impDp43 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/DataPrivacy/Erasor.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot -TargetIntegrationRelPaths @('tests/integration/Espo/User/ExternalAccountTest.php')
        $dpPaths43 = @($impDp43.Files | ForEach-Object { [System.IO.Path]::GetRelativePath($repoRoot, $_).Replace('\', '/') })
        $impDpOk43 = ($dpPaths43 -contains 'tests/integration/Espo/Core/Job/JobTest.php') `
            -and ($dpPaths43 -contains 'tests/integration/Espo/User/ExternalAccountTest.php')
        $f2Ok43 = $impHtmlOk43 -and $impOrmOk43 -and $impDpOk43

        # 3. Live DB strict InnoDB=DEFAULT + transaction_isolation (check-env.php + common.ps1 + Start-QaMariaDb)
        $dbProbeScript43 = Join-Path $t43Dir 'probe-db43.php'
        [System.IO.File]::WriteAllText($dbProbeScript43, @'
<?php
declare(strict_types=1);
require $argv[1];
$base = [
    'ver' => '11.4.14-MariaDB',
    'tz' => '+00:00',
    'global_tz' => '+00:00',
    'sys_tz' => 'UTC',
    'tz_diff' => '00:00:00',
    'tz_offset_sec' => 0,
    'cs' => 'utf8mb4',
    'col' => 'utf8mb4_unicode_ci',
    'max_packet' => 67108864,
    'innoDbSupport' => 'DEFAULT',
    'default_storage_engine' => 'InnoDB',
    'transaction_isolation' => 'REPEATABLE-READ',
    'sql_mode' => 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION',
    'grants' => ["GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION"],
];
$eval = static function (array $ov) use ($base): array {
    $r = evaluateLiveDbRequirements(array_merge($base, $ov), 'D:\\tools\\mariadb');
    $m = [];
    foreach ($r['checks'] as $c) { $m[$c['name']] = $c['status']; }
    return $m;
};
$yesNonDef = $eval(['innoDbSupport' => 'YES']);
$myisamDef = $eval(['innoDbSupport' => 'DEFAULT', 'default_storage_engine' => 'MyISAM']);
$isoSer = $eval(['transaction_isolation' => 'SERIALIZABLE']);
$isoUncomm = $eval(['transaction_isolation' => 'READ-UNCOMMITTED']);
$isoEmpty = $eval(['transaction_isolation' => '']);
$isoRr = $eval(['transaction_isolation' => 'REPEATABLE-READ']);
$isoRrSpace = $eval(['transaction_isolation' => 'REPEATABLE READ']);
$isoRc = $eval(['transaction_isolation' => 'READ-COMMITTED']);
echo json_encode([
    'yesNonDefFail' => ($yesNonDef['Live Database InnoDB Engine'] ?? '') === 'FAIL',
    'myisamDefFail' => ($myisamDef['Live Database InnoDB Engine'] ?? '') === 'FAIL',
    'isoSerFail' => ($isoSer['Live Database Transaction Isolation'] ?? '') === 'FAIL',
    'isoUncommFail' => ($isoUncomm['Live Database Transaction Isolation'] ?? '') === 'FAIL',
    'isoEmptyFail' => ($isoEmpty['Live Database Transaction Isolation'] ?? '') === 'FAIL',
    'isoRrPass' => ($isoRr['Live Database Transaction Isolation'] ?? '') === 'PASS',
    'isoRrSpacePass' => ($isoRrSpace['Live Database Transaction Isolation'] ?? '') === 'PASS',
    'isoRcPass' => ($isoRc['Live Database Transaction Isolation'] ?? '') === 'PASS',
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $prevNative43c = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $db43Raw = (@(& $toolchain.PhpBin $dbProbeScript43 $cePath43 2>&1) -join "`n").Trim()
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative43c }
        $db43Obj = if ($db43Raw.Contains('{')) { $db43Raw.Substring($db43Raw.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $phpDbStrictOk43 = ($null -ne $db43Obj) -and [bool]$db43Obj.yesNonDefFail -and [bool]$db43Obj.myisamDefFail `
            -and [bool]$db43Obj.isoSerFail -and [bool]$db43Obj.isoUncommFail -and [bool]$db43Obj.isoEmptyFail `
            -and [bool]$db43Obj.isoRrPass -and [bool]$db43Obj.isoRrSpacePass -and [bool]$db43Obj.isoRcPass

        $valCmd43 = Get-Command -Name 'Test-QaDbRequirementsValues' -ErrorAction Stop
        $psHasIsoParam43 = $valCmd43.Parameters.ContainsKey('TransactionIsolation')
        $psDbStrictOk43 = $false
        if ($psHasIsoParam43) {
            $psYesFail43 = -not (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'YES' -SqlMode 'STRICT_TRANS_TABLES').Ok
            $psSerFail43 = -not (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'STRICT_TRANS_TABLES' -TransactionIsolation 'SERIALIZABLE').Ok
            $psRuFail43 = -not (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'STRICT_TRANS_TABLES' -TransactionIsolation 'READ-UNCOMMITTED').Ok
            $psEmptyIsoFail43 = -not (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'STRICT_TRANS_TABLES' -TransactionIsolation '').Ok
            $psRcPass43 = (Test-QaDbRequirementsValues -VersionRaw '11.4.14-MariaDB' -SessionTimeZone '+00:00' -OffsetSeconds 0 -CharacterSetServer 'utf8mb4' -MaxAllowedPacket 67108864 -InnoDbSupport 'DEFAULT' -SqlMode 'STRICT_TRANS_TABLES' -TransactionIsolation 'READ-COMMITTED').Ok
            $psDbStrictOk43 = $psYesFail43 -and $psSerFail43 -and $psRuFail43 -and $psEmptyIsoFail43 -and $psRcPass43
        }
        $commonSrc43 = Get-Content -LiteralPath $commonPath43 -Raw -Encoding UTF8
        $startDbPinsEngineIso43 = ($commonSrc43 -match 'default-storage-engine=InnoDB') -and ($commonSrc43 -match 'transaction-isolation=REPEATABLE-READ')
        $f3Ok43 = $phpDbStrictOk43 -and $psDbStrictOk43 -and $startDbPinsEngineIso43

        # 4. check-env.php probes Dom\HTMLDocument, finfo, GD JPG/GIF/WEBP, getmypid/escapeshellarg, and PHP CLI OPcache
        $prevNative43d = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $ceNormRaw43 = (@(& $toolchain.PhpBin $cePath43 2>&1) -join "`n").Trim()
            $ceNormExit43 = $LASTEXITCODE
            $ceDisRaw43 = (@(& $toolchain.PhpBin -d 'disable_functions=getmypid,escapeshellarg' $cePath43 2>&1) -join "`n").Trim()
            $ceDisExit43 = $LASTEXITCODE
            $hasOpcache43 = ((@(& $toolchain.PhpBin -r "echo extension_loaded('Zend OPcache') ? '1' : '0';" 2>&1) -join '').Trim() -eq '1')
            $opCheckArgs43 = [System.Collections.Generic.List[string]]::new()
            if (-not $hasOpcache43) { $opCheckArgs43.Add('-d'); $opCheckArgs43.Add('zend_extension=opcache') }
            $opCheckArgs43.Add('-d'); $opCheckArgs43.Add('opcache.enable=1')
            $opCheckArgs43.Add('-d'); $opCheckArgs43.Add('opcache.enable_cli=1')
            $opCheckArgs43.Add('-d'); $opCheckArgs43.Add('opcache.validate_timestamps=0')
            $opCheckArgs43.Add('-d'); $opCheckArgs43.Add('opcache.restrict_api=')
            $opCheckArgs43.Add('-d'); $opCheckArgs43.Add('opcache.file_cache_only=0')
            $opCheckArgs43.Add($cePath43)
            $ceOpFailRaw43 = (@(& $toolchain.PhpBin @opCheckArgs43 2>&1) -join "`n").Trim()
            $ceOpFailExit43 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative43d }
        $ceNormObj43 = if ($ceNormRaw43.Contains('{')) { $ceNormRaw43.Substring($ceNormRaw43.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $ceDisObj43 = if ($ceDisRaw43.Contains('{')) { $ceDisRaw43.Substring($ceDisRaw43.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $ceOpFailObj43 = if ($ceOpFailRaw43.Contains('{')) { $ceOpFailRaw43.Substring($ceOpFailRaw43.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $capChk43 = if ($null -ne $ceNormObj43) { @($ceNormObj43.checks | Where-Object { $_.name -like 'PHP Extension Capabilities*' }) | Select-Object -First 1 } else { $null }
        $capHasAll43 = ($null -ne $capChk43) -and ($capChk43.status -eq 'PASS') `
            -and ($capChk43.value -match 'HTMLDocument') -and ($capChk43.value -match 'finfo') -and ($capChk43.value -match 'JPG/GIF/WEBP')
        $procChkDis43 = if ($null -ne $ceDisObj43) { @($ceDisObj43.checks | Where-Object { $_.name -like 'PHP Process Functions*' }) | Select-Object -First 1 } else { $null }
        $disFails43 = ($ceDisExit43 -ne 0) -and ($null -ne $procChkDis43) -and ($procChkDis43.status -eq 'FAIL') `
            -and ($procChkDis43.value -match 'getmypid') -and ($procChkDis43.value -match 'escapeshellarg')
        $opChkFail43 = if ($null -ne $ceOpFailObj43) { @($ceOpFailObj43.checks | Where-Object { $_.name -eq 'PHP CLI OPcache' }) | Select-Object -First 1 } else { $null }
        $opCliFail43 = ($ceOpFailExit43 -ne 0) -and ($null -ne $opChkFail43) -and ($opChkFail43.status -eq 'FAIL') -and ($opChkFail43.value -match 'validate_timestamps=Off')
        $f4Ok43 = ($ceNormExit43 -eq 0) -and $capHasAll43 -and $disFails43 -and $opCliFail43

        # 5. Tester::reset() fullReset branch (Windows robocopy /MIR) force-invalidates OPcache (real PHP 8.4 CLI OPcache validate_timestamps=0 proof)
        $resetWork43 = Join-Path $t43Dir 'reset-opcache'
        $resetPkg43 = Join-Path $resetWork43 'pkg'
        $resetSub43 = Join-Path $resetWork43 'sub'
        New-Item -ItemType Directory -Path (Join-Path $resetPkg43 'application'), (Join-Path $resetPkg43 'data'), (Join-Path $resetSub43 'application'), (Join-Path $resetSub43 'data') -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $resetPkg43 'bootstrap.php'), "<?php`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $resetPkg43 'data\config.php'), "<?php return ['v' => 'new_after_full_reset'];`n", [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText((Join-Path $resetSub43 'bootstrap.php'), "<?php`n", [System.Text.UTF8Encoding]::new($false))
        $resetProbe43 = Join-Path $t43Dir 'probe-reset-opcache43.php'
        [System.IO.File]::WriteAllText($resetProbe43, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$workDir = $argv[2];
require $repoRoot . '/vendor/autoload.php';
require $repoRoot . '/tests/integration/Core/Tester.php';
chdir($workDir);
file_put_contents('sub/data/config.php', "<?php return ['v' => 'old_before_full_reset'];\n");
$before = include 'sub/data/config.php';
$cachedBefore = function_exists('opcache_is_script_cached') && opcache_is_script_cached('sub/data/config.php');

$rc = new ReflectionClass(\tests\integration\Core\Tester::class);
$tester = $rc->newInstanceWithoutConstructor();
$rc->getProperty('installPath')->setValue($tester, 'sub');
$rc->getProperty('params')->setValue($tester, ['fullReset' => true]);

$fm = new \Espo\Core\Utils\File\Manager();
$rc->getMethod('reset')->invoke($tester, $fm, 'pkg');
$after = include 'sub/data/config.php';
echo json_encode([
    'opcacheLoaded' => extension_loaded('Zend OPcache'),
    'cachedBefore'  => $cachedBefore,
    'before'        => $before['v'] ?? null,
    'after'         => $after['v'] ?? null,
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $prevNative43e = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $resetOpArgs43 = [System.Collections.Generic.List[string]]::new()
            if (-not $hasOpcache43) { $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('zend_extension=opcache') }
            $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('opcache.enable=1')
            $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('opcache.enable_cli=1')
            $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('opcache.restrict_api=')
            $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('opcache.file_cache_only=0')
            $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('opcache.file_update_protection=0')
            $resetOpArgs43.Add('-d'); $resetOpArgs43.Add('opcache.validate_timestamps=0')
            $resetOpArgs43.Add($resetProbe43)
            $resetOpArgs43.Add($repoRoot)
            $resetOpArgs43.Add($resetWork43)
            $resetOpRaw43 = (@(& $toolchain.PhpBin @resetOpArgs43 2>&1) -join "`n").Trim()
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative43e }
        $resetOpObj43 = if ($resetOpRaw43.Contains('{')) { $resetOpRaw43.Substring($resetOpRaw43.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $f5Ok43 = ($null -ne $resetOpObj43) -and [bool]$resetOpObj43.opcacheLoaded -and [bool]$resetOpObj43.cachedBefore `
            -and ($resetOpObj43.before -eq 'old_before_full_reset') -and ($resetOpObj43.after -eq 'new_after_full_reset')

        $ok43 = $f1Ok43 -and $f2Ok43 -and $f3Ok43 -and $f4Ok43 -and $f5Ok43
        Add-HarnessTestResult `
            -Id 'T43-AUDIT-2037A' `
            -Name 'AUDIT-2037A: auto_prepend_file SaveContext/classMap override, InlineAttachment/ORM mapping, InnoDB=DEFAULT/tx_isolation, PHP caps/OPcache, Tester::reset OPcache' `
            -Passed $ok43 `
            -Detail "f1Prepend=$f1Ok43(rt=$prependRtOk43[pass=$prependPassExit43,noPrepend=$noPrependFailExit43],cm=$($null -ne $cmObj43 -and $cmObj43.matched),static=$bootStaticOk43,vc=$vcPrependWired43,vr=$vrPrependWired43), f2Impact=$f2Ok43(html=$impHtmlOk43,orm=$impOrmOk43,dp=$impDpOk43), f3Db=$f3Ok43(php=$phpDbStrictOk43,ps=$psDbStrictOk43,ini=$startDbPinsEngineIso43), f4Php=$f4Ok43(norm=$ceNormExit43,caps=$capHasAll43,dis=$disFails43,opCli=$opCliFail43), f5ResetOp=$f5Ok43(after=$($resetOpObj43.after))"
    }
    finally {
        if (Test-Path -LiteralPath $t43Dir) { Remove-QaDirectorySafe -Path $t43Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T43-AUDIT-2037A' -Name 'AUDIT-2037A regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T44 (AUDIT-2037B — SpotCheck2015 #2, #3, #6, #7):
#   1. verify-change.ps1 calls Save-QaFailureArtifacts BEFORE report/JSON emission (with finally fallback),
#      passes -DumpDatabases, -Toolchain, -ExtraFiles (worker stdout/stderr), emits artifactDir in report & JSON,
#      and only falls back to $buildTestDir\data\logs when $vcFailureLogDirs.Count -eq 0
#   2. verify-repro.ps1 & run-regression.ps1 never let passing-run logs overwrite/outrank failing-run logs
#   3. run-live-repros.ps1 Test-LiveReproSkipBuildPackageValid validates treeHash/composerLockHash/vendorInstalledHash
#      and calls Save-QaFailureArtifacts in finally BEFORE Stop-QaMariaDb / Remove-QaDirectorySafe
#   4. http-smoke.ps1 S3d verifies Role persistence via GET, S4a-verify handles countDisabled (total=-2, list=[])
#      and rejects non-empty list via Test-QaSmokeEmptySearchResponse, S2f/S2g route through Test-QaSmokeDeniedResponse
# ---------------------------------------------------------------------------
try {
    $t44Dir = Join-Path $tmpRoot ("qa-harness-t44-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t44Dir -Force | Out-Null
    try {
        # 1. verify-change.ps1 failure-artifact ordering, DB dump, worker logs, conditional fallback, artifactDir
        $vcPath44 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $vcSrc44 = Get-Content -LiteralPath $vcPath44 -Raw -Encoding UTF8
        $vcAst44 = Parse-PowerShellAst -ScriptPath $vcPath44
        $vcSaveArtCalls44 = @($vcAst44.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] -and
            $n.GetCommandName() -eq 'Save-QaFailureArtifacts'
        }, $true))
        $vcWriteReportIdx44 = $vcSrc44.IndexOf('[System.IO.File]::WriteAllText($resolvedReportPath')
        $vcSaveClosureInvokeIdx44 = $vcSrc44.IndexOf('& $saveVcFailureArtifacts')
        $vcSaveClosureLastIdx44 = $vcSrc44.LastIndexOf('& $saveVcFailureArtifacts')
        $vcBeforeReport44 = ($vcWriteReportIdx44 -gt 0) `
            -and ($vcSaveClosureInvokeIdx44 -gt 0) `
            -and ($vcSaveClosureInvokeIdx44 -lt $vcWriteReportIdx44) `
            -and ($vcSaveClosureLastIdx44 -gt $vcWriteReportIdx44)
        $vcHasDumpAndFiles44 = ($vcSaveArtCalls44.Count -ge 1) `
            -and (@($vcSaveArtCalls44 | Where-Object { $_.Extent.Text -match '-DumpDatabases\b' -and $_.Extent.Text -match '-Toolchain\b' -and $_.Extent.Text -match '-ExtraFiles\b' }).Count -ge 1)
        $vcHasArtifactDir44 = ($vcSrc44 -match 'artifactDir\s*=') -and ($vcSrc44 -match 'Failure Artifacts') -and ($vcSrc44 -match 'vcArtifactsSaved')
        $vcBuildLogAddCount44 = ([regex]::Matches($vcSrc44, '\$vcExtraDirs\.Add\(\(Join-Path \$buildTestDir ''data\\logs''\)\)')).Count
        $vcCondFallback44 = ($vcBuildLogAddCount44 -eq 1) `
            -and ($vcSrc44 -match 'if\s*\(\s*\$vcFailureLogDirs\.Count\s*-eq\s*0\s*\)\s*\{\s*\$vcExtraDirs\.Add\(\(Join-Path \$buildTestDir ''data\\logs''\)\)')
        $vcWorkerLogsTracked44 = ($vcSrc44 -match 'worker-\*-stdout\.log') -and ($vcSrc44 -match 'worker-\*-stderr\.log')
        $f1VcArtOk44 = $vcBeforeReport44 -and $vcHasDumpAndFiles44 -and $vcHasArtifactDir44 -and $vcCondFallback44 -and $vcWorkerLogsTracked44

        # 2. verify-repro.ps1 & run-regression.ps1 passing-log exclusion + real Save-QaFailureArtifacts + generate-report.ps1 check
        $vrPath44 = Join-Path $PSScriptRoot 'verify-repro.ps1'
        $rrPath44 = Join-Path $PSScriptRoot 'run-regression.ps1'
        $vrSrc44 = Get-Content -LiteralPath $vrPath44 -Raw -Encoding UTF8
        $rrSrc44 = Get-Content -LiteralPath $rrPath44 -Raw -Encoding UTF8
        $vrNoUncondPassLog44 = ($vrSrc44 -notmatch '\(\@\(\$reproSnapshotLogDirs\)\s*\+\s*\@\(\(Join-Path \$buildTestDir ''data\\logs''\)\)\)') `
            -and ([regex]::Matches($vrSrc44, 'reproSnapshotLogDirs\.Count\s*-gt\s*0')).Count -ge 2
        $rrMarksPassWorkers44 = ($rrSrc44 -match 'Worker \[\$\(\$spec\.Label\)\] PASSED[\s\S]{0,400}snapshottedLogSources\.Add\(\(Join-Path \$spec\.InstallAbsPath ''data\\logs''\)\)') `
            -and ($rrSrc44 -match 'Suite \[\$runLabel\] PASSED[\s\S]{0,400}snapshottedLogSources\.Add\(\(Join-Path \$singleInstallAbs ''data\\logs''\)\)')

        # Runtime check: failing snapshot preserved & ranked without passing log noise
        $artRoot44 = Join-Path $t44Dir 'art'
        $failSnap44 = Join-Path $t44Dir 'failed-logs-qa-run1'
        $passDir44 = Join-Path $t44Dir 'test-3307-p1\data\logs'
        New-Item -ItemType Directory -Path $failSnap44, $passDir44 -Force | Out-Null
        $failLog44 = Join-Path $failSnap44 'espo-2026-12-01.log'
        $passLog44 = Join-Path $passDir44 'espo-2026-12-01.log'
        [System.IO.File]::WriteAllText($failLog44, "[2026-12-01 10:00:00] ERROR: REAL_FAIL_MARKER_T44`n", [System.Text.UTF8Encoding]::new($false))
        (Get-Item -LiteralPath $failLog44).LastWriteTimeUtc = [DateTime]::UtcNow.AddMinutes(-10)
        [System.IO.File]::WriteAllText($passLog44, "[2026-12-01 10:05:00] INFO: PASSING_ITER2_NOISE_T44`n", [System.Text.UTF8Encoding]::new($false))
        $junitFail44 = Join-Path $t44Dir 'junit-fail.xml'
        [System.IO.File]::WriteAllText($junitFail44, '<testsuites><testsuite name="s" tests="1" failures="1" errors="0" skipped="0" time="0.1"><testcase classname="C" name="testX" time="0.1"><failure type="F">boom</failure></testcase></testsuite></testsuites>', [System.Text.UTF8Encoding]::new($false))
        $savedArt44 = Save-QaFailureArtifacts -RepoRoot $repoRoot -RunId 't44-iso' -ArtifactsRoot $artRoot44 -JunitFiles @($junitFail44) -ExtraLogDirs @($failSnap44)
        $repOut44 = Join-Path $t44Dir 'rep44.md'
        & (Join-Path $PSScriptRoot 'generate-report.ps1') -JunitFiles @($junitFail44) -OutputPath $repOut44 -ArtifactDir $savedArt44 -Command 't44' -PhpVersion '8.4' -MariaDbVersion '11.4' | Out-Null
        $repTxt44 = Get-Content -LiteralPath $repOut44 -Raw -Encoding UTF8
        $passLogRtOk44 = ($repTxt44 -match 'REAL_FAIL_MARKER_T44') -and ($repTxt44 -notmatch 'PASSING_ITER2_NOISE_T44')
        $f2PassLogOk44 = $vrNoUncondPassLog44 -and $rrMarksPassWorkers44 -and $passLogRtOk44

        # 3. run-live-repros.ps1 -SkipBuild hash parity (treeHash/composerLockHash/vendorInstalledHash) + failure artifacts in finally
        $rlrPath44 = Join-Path $PSScriptRoot 'run-live-repros.ps1'
        $rlrSrc44 = Get-Content -LiteralPath $rlrPath44 -Raw -Encoding UTF8
        $rlrAst44 = Parse-PowerShellAst -ScriptPath $rlrPath44
        $fnSkip44 = Get-AstFunctionDefinition -ScriptPath $rlrPath44 -FunctionName 'Test-LiveReproSkipBuildPackageValid'
        $rlrHashRtOk44 = $false
        if ($null -ne $fnSkip44) {
            $rlrPkg44 = Join-Path $t44Dir 'rlr-pkg'
            New-Item -ItemType Directory -Path $rlrPkg44 -Force | Out-Null
            $rlrEval44 = & {
                Invoke-Expression $fnSkip44.Extent.Text
                $cmdSkip44 = Get-Command -Name 'Test-LiveReproSkipBuildPackageValid' -ErrorAction Stop
                if (-not $cmdSkip44.Parameters.ContainsKey('ExpectedFingerprint')) {
                    return [PSCustomObject]@{ Supported = $false }
                }
                $expFp = [PSCustomObject]@{
                    GitAvailable        = $true
                    HeadSha             = 'a' * 40
                    TreeHash            = 'b' * 40
                    DirtyAppInstall     = $false
                    DirtySignature      = ''
                    ComposerLockHash    = 'c' * 64
                    VendorInstalledHash = 'd' * 64
                }
                $metaPath44 = Join-Path $rlrPkg44 '.qa-build-meta.json'
                $writeM = {
                    param($obj)
                    [System.IO.File]::WriteAllText($metaPath44, ($obj | ConvertTo-Json -Depth 4), [System.Text.UTF8Encoding]::new($false))
                }
                & $writeM @{ headSha = ('a' * 40); treeHash = ('b' * 40); isOverlay = $false; dirtyAppInstall = $false; composerLockHash = ('c' * 64); vendorInstalledHash = ('d' * 64) }
                $okMatch = (Test-LiveReproSkipBuildPackageValid -PackageDir $rlrPkg44 -CurrentHeadSha ('a' * 40) -ExpectedFingerprint $expFp).Valid
                & $writeM @{ headSha = ('a' * 40); treeHash = ('e' * 40); isOverlay = $false; dirtyAppInstall = $false; composerLockHash = ('c' * 64); vendorInstalledHash = ('d' * 64) }
                $badTree = -not (Test-LiveReproSkipBuildPackageValid -PackageDir $rlrPkg44 -CurrentHeadSha ('a' * 40) -ExpectedFingerprint $expFp).Valid
                & $writeM @{ headSha = ('a' * 40); treeHash = ('b' * 40); isOverlay = $false; dirtyAppInstall = $false; composerLockHash = ('f' * 64); vendorInstalledHash = ('d' * 64) }
                $badLock = -not (Test-LiveReproSkipBuildPackageValid -PackageDir $rlrPkg44 -CurrentHeadSha ('a' * 40) -ExpectedFingerprint $expFp).Valid
                & $writeM @{ headSha = ('a' * 40); treeHash = ('b' * 40); isOverlay = $false; dirtyAppInstall = $false; composerLockHash = ('c' * 64); vendorInstalledHash = ('0' * 64) }
                $badVendor = -not (Test-LiveReproSkipBuildPackageValid -PackageDir $rlrPkg44 -CurrentHeadSha ('a' * 40) -ExpectedFingerprint $expFp).Valid
                & $writeM @{ headSha = ('a' * 40); isOverlay = $false; dirtyAppInstall = $false }
                $missingHashes = -not (Test-LiveReproSkipBuildPackageValid -PackageDir $rlrPkg44 -CurrentHeadSha ('a' * 40) -ExpectedFingerprint $expFp).Valid
                return [PSCustomObject]@{ Supported = $true; All = ($okMatch -and $badTree -and $badLock -and $badVendor -and $missingHashes) }
            }
            $rlrHashRtOk44 = [bool]$rlrEval44.Supported -and [bool]$rlrEval44.All
        }
        $rlrPassesRepoRoot44 = ($rlrSrc44 -match 'Test-LiveReproSkipBuildPackageValid[^\r\n]*-RepoRootPath\s+\$repoRoot') `
            -and (([regex]::Matches($rlrSrc44, '\$resolvedOutputJson\s*=\s*''''')).Count -eq 1)
        $rlrSaveCalls44 = @($rlrAst44.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Save-QaFailureArtifacts' }, $true))
        $rlrStopDbCalls44 = @($rlrAst44.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Stop-QaMariaDb' }, $true))
        $rlrArtBeforeStop44 = ($rlrSaveCalls44.Count -ge 1) -and ($rlrStopDbCalls44.Count -ge 1) `
            -and ($rlrSaveCalls44[0].Extent.StartOffset -lt $rlrStopDbCalls44[0].Extent.StartOffset) `
            -and ($rlrSaveCalls44[0].Extent.Text -match '-DumpDatabases\b') -and ($rlrSaveCalls44[0].Extent.Text -match '-ExtraLogDirs\b')
        $f3LiveReproOk44 = $rlrHashRtOk44 -and $rlrPassesRepoRoot44 -and $rlrArtBeforeStop44

        # 4. http-smoke.ps1 S3d Role GET persistence, S4a-verify countDisabled/non-empty list, S2f/S2g denied response check
        $hsPath44 = Join-Path $PSScriptRoot 'http-smoke.ps1'
        $hsSrc44 = Get-Content -LiteralPath $hsPath44 -Raw -Encoding UTF8
        $hsAst44 = Parse-PowerShellAst -ScriptPath $hsPath44
        $fnEmpty44 = Get-AstFunctionDefinition -ScriptPath $hsPath44 -FunctionName 'Test-QaSmokeEmptySearchResponse'
        $fnJsonProp44 = Get-AstFunctionDefinition -ScriptPath $hsPath44 -FunctionName 'Get-QaJsonProperty'
        $hsEmptyRtOk44 = $false
        if ($null -ne $fnEmpty44 -and $null -ne $fnJsonProp44) {
            $hsEval44 = & {
                Invoke-Expression $fnJsonProp44.Extent.Text
                Invoke-Expression $fnEmpty44.Extent.Text
                $cZeroEmpty = (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = 0; list = @() }) }) -TargetLabel 'x').Passed
                $cCountDis = (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = -2; list = @() }) }) -TargetLabel 'x').Passed
                $cLieList = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = 0; list = @([PSCustomObject]@{ id = 'a1' }) }) }) -TargetLabel 'x').Passed
                $cNonZeroTotal = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = 1; list = @() }) }) -TargetLabel 'x').Passed
                $cMissingList = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = 0 }) }) -TargetLabel 'x').Passed
                $cBoolTotal = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = $false; list = @() }) }) -TargetLabel 'x').Passed
                $cEmptyStrTotal = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = ''; list = @() }) }) -TargetLabel 'x').Passed
                $cFloatTotal = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = 0.4; list = @() }) }) -TargetLabel 'x').Passed
                $cStrList = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 200; Json = ([PSCustomObject]@{ total = 0; list = '' }) }) -TargetLabel 'x').Passed
                $cStatus500 = -not (Test-QaSmokeEmptySearchResponse -Response ([PSCustomObject]@{ StatusCode = 500; Json = ([PSCustomObject]@{ total = 0; list = @() }) }) -TargetLabel 'x').Passed
                return ($cZeroEmpty -and $cCountDis -and $cLieList -and $cNonZeroTotal -and $cMissingList -and $cBoolTotal -and $cEmptyStrTotal -and $cFloatTotal -and $cStrList -and $cStatus500)
            }
            $hsEmptyRtOk44 = [bool]$hsEval44
        }
        $hsSmokeCalls44 = @($hsAst44.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaSmokeCheck' }, $true) | ForEach-Object { $_.Extent.Text })
        $hsS3dPersists44 = @($hsSmokeCalls44 | Where-Object { $_ -match "-Id\s+'S3d'" -and $_ -match 'Invoke-QaApiRequest' -and $_ -match '/api/v1/Role/\$roleId' -and $_ -match 'deleted' }).Count -ge 1
        $hsS4aUsesHelper44 = @($hsSmokeCalls44 | Where-Object { $_ -match "-Id\s+'S4a-verify'" -and $_ -match 'Test-QaSmokeEmptySearchResponse' }).Count -ge 1
        $hsS2fDenied44 = @($hsSmokeCalls44 | Where-Object { $_ -match "-Id\s+'S2f'" -and $_ -match 'Test-QaSmokeDeniedResponse' }).Count -ge 1
        $hsS2gDenied44 = @($hsSmokeCalls44 | Where-Object { $_ -match "-Id\s+'S2g'" -and $_ -match 'Test-QaSmokeDeniedResponse' }).Count -ge 1
        $f4HttpSmokeOk44 = $hsEmptyRtOk44 -and $hsS3dPersists44 -and $hsS4aUsesHelper44 -and $hsS2fDenied44 -and $hsS2gDenied44

        $ok44 = $f1VcArtOk44 -and $f2PassLogOk44 -and $f3LiveReproOk44 -and $f4HttpSmokeOk44
        Add-HarnessTestResult `
            -Id 'T44-AUDIT-2037B' `
            -Name 'AUDIT-2037B: verify-change artifact order/DB-dump/worker-logs, verify-repro/run-regression passing-log exclusion, run-live-repros SkipBuild hashes/artifacts & http-smoke S3d/S4a/S2f/S2g' `
            -Passed $ok44 `
            -Detail "f1VcArt=$f1VcArtOk44(ord=$vcBeforeReport44,dump=$vcHasDumpAndFiles44,dir=$vcHasArtifactDir44,cond=$vcCondFallback44,wlog=$vcWorkerLogsTracked44), f2PassLog=$f2PassLogOk44(vr=$vrNoUncondPassLog44,rr=$rrMarksPassWorkers44,rt=$passLogRtOk44), f3LiveRepro=$f3LiveReproOk44(hash=$rlrHashRtOk44,wired=$rlrPassesRepoRoot44,art=$rlrArtBeforeStop44), f4HttpSmoke=$f4HttpSmokeOk44(rt=$hsEmptyRtOk44,s3d=$hsS3dPersists44,s4a=$hsS4aUsesHelper44,s2f=$hsS2fDenied44,s2g=$hsS2gDenied44)"
    }
    finally {
        if (Test-Path -LiteralPath $t44Dir) { Remove-QaDirectorySafe -Path $t44Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T44-AUDIT-2037B' -Name 'AUDIT-2037B regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T45 (AUDIT-2150A — QualityAudit2130 #1, #3, #6, #9):
#   1. MariaDB 10.6-11.0 compatibility: SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')
#      (no hardcoded @@session.transaction_isolation in SELECT), plus pure resolvers in check-env.php & common.ps1
#   2. check-env.php fails PHP CLI OPcache when enable_cli=1 and restrict_api != '' or file_cache_only=1;
#      CLI runners pass -d opcache.enable_cli=0
#   3. generate-report.ps1 renders Full Failure Artifacts Directory & EspoCRM Log Excerpt when overallStatus=FAIL even with 0 failed testcases
#   4. SHOW GRANTS evaluators (check-env.php & common.ps1) honor MySQL 8.0 partial_revokes REVOKE lines
# ---------------------------------------------------------------------------
try {
    $t45Dir = Join-Path $tmpRoot ("qa-harness-t45-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t45Dir -Force | Out-Null
    try {
        $cePath45 = Join-Path $PSScriptRoot 'check-env.php'
        $commonPath45 = Join-Path $PSScriptRoot 'common.ps1'
        $ceSrc45 = Get-Content -LiteralPath $cePath45 -Raw -Encoding UTF8
        $commonSrc45 = Get-Content -LiteralPath $commonPath45 -Raw -Encoding UTF8

        # 1. MariaDB 10.6-11.0 tx_isolation fallback
        $noHardcodedSql45 = ($ceSrc45 -notmatch '@@session\.transaction_isolation') `
            -and ($commonSrc45 -notmatch '@@session\.transaction_isolation') `
            -and ($ceSrc45 -match "SHOW SESSION VARIABLES WHERE Variable_name IN \('transaction_isolation',\s*'tx_isolation'\)") `
            -and ($commonSrc45 -match "SHOW SESSION VARIABLES WHERE Variable_name IN \('transaction_isolation',\s*'tx_isolation'\)")
        $txPhpScript45 = Join-Path $t45Dir 'probe-tx45.php'
        [System.IO.File]::WriteAllText($txPhpScript45, @'
<?php
declare(strict_types=1);
require $argv[1];
$hasFn = function_exists('resolveDbTransactionIsolation');
$txOk = false;
if ($hasFn) {
    $m106 = resolveDbTransactionIsolation([['Variable_name' => 'tx_isolation', 'Value' => 'REPEATABLE-READ']]);
    $m111 = resolveDbTransactionIsolation([
        ['Variable_name' => 'tx_isolation', 'Value' => 'SERIALIZABLE'],
        ['Variable_name' => 'transaction_isolation', 'Value' => 'READ-COMMITTED'],
    ]);
    $empty = resolveDbTransactionIsolation([]);
    $txOk = ($m106 === 'REPEATABLE-READ') && ($m111 === 'READ-COMMITTED') && ($empty === '');
}
$revDropFail = !evaluateDbCreateDropGrants([
    "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
    "REVOKE DROP ON `espocrm_qa_test`.* FROM 'qa'@'localhost'",
], ['espocrm_qa_test']);
$revOtherPass = evaluateDbCreateDropGrants([
    "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
    "REVOKE DROP ON `espocrm_qa_test`.* FROM 'qa'@'localhost'",
], ['espocrm_qa_install']);
$revWildFail = !evaluateDbCreateDropGrants([
    "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
    "REVOKE ALL PRIVILEGES ON `espocrm_qa_%`.* FROM 'qa'@'localhost'",
], ['espocrm_qa_test']);
$revRegrantPass = evaluateDbCreateDropGrants([
    "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
    "REVOKE DROP ON `espocrm_qa_test`.* FROM 'qa'@'localhost'",
    "GRANT DROP ON `espocrm_qa_test`.* TO 'qa'@'localhost'",
], ['espocrm_qa_test']);
$revEscUnderscoreFail = !evaluateDbCreateDropGrants([
    "GRANT ALL PRIVILEGES ON *.* TO `qa`@`localhost`",
    "REVOKE REFERENCES, DROP ON `espocrm\_qa\_test`.* FROM `qa`@`localhost`",
], ['espocrm_qa_test']);
$revTableLevelPass = evaluateDbCreateDropGrants([
    "GRANT ALL PRIVILEGES ON *.* TO `qa`@`localhost`",
    "REVOKE DROP ON `espocrm_qa_test`.`account` FROM `qa`@`localhost`",
], ['espocrm_qa_test']);
echo json_encode([
    'hasTxFn' => $hasFn,
    'txOk' => $txOk,
    'revOk' => ($revDropFail && $revOtherPass && $revWildFail && $revRegrantPass && $revEscUnderscoreFail && $revTableLevelPass),
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $prevNative45 = $PSNativeCommandUseErrorActionPreference
        $exit45 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $txRaw45 = (@(& $toolchain.PhpBin $txPhpScript45 $cePath45 2>&1) -join "`n").Trim()
            $exit45 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative45 }
        $txObj45 = if ($exit45 -eq 0 -and $txRaw45.Contains('{')) { $txRaw45.Substring($txRaw45.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $psHasTxFn45 = $null -ne (Get-Command -Name 'Resolve-QaDbTransactionIsolation' -ErrorAction SilentlyContinue)
        $psTxOk45 = $false
        if ($psHasTxFn45) {
            $p106 = Resolve-QaDbTransactionIsolation -VariableRows @("tx_isolation`tREPEATABLE-READ")
            $p111 = Resolve-QaDbTransactionIsolation -VariableRows @("tx_isolation`tSERIALIZABLE", "transaction_isolation`tREAD-COMMITTED")
            $pEmp = Resolve-QaDbTransactionIsolation -VariableRows @()
            $psTxOk45 = ($p106 -eq 'REPEATABLE-READ') -and ($p111 -eq 'READ-COMMITTED') -and ($pEmp -eq '')
        }
        $f1TxIsoOk45 = ($exit45 -eq 0) -and $noHardcodedSql45 -and ($null -ne $txObj45) -and [bool]$txObj45.hasTxFn -and [bool]$txObj45.txOk -and $psTxOk45

        # 2. OPcache restrict_api / file_cache_only FAIL + CLI runners pass -d opcache.enable_cli=0
        $prevNative45b = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $hasOpcache45 = ((@(& $toolchain.PhpBin -r "echo extension_loaded('Zend OPcache') ? '1' : '0';" 2>&1) -join '').Trim() -eq '1')
            $runOpCheck45 = {
                param([string[]]$ExtraD)
                $argsL = [System.Collections.Generic.List[string]]::new()
                if (-not $hasOpcache45) { $argsL.Add('-d'); $argsL.Add('zend_extension=opcache') }
                $argsL.Add('-d'); $argsL.Add('opcache.enable=1')
                $argsL.Add('-d'); $argsL.Add('opcache.enable_cli=1')
                $argsL.Add('-d'); $argsL.Add('opcache.validate_timestamps=1')
                foreach ($ed in $ExtraD) { $argsL.Add('-d'); $argsL.Add($ed) }
                $argsL.Add($cePath45)
                $raw = (@(& $toolchain.PhpBin @argsL 2>&1) -join "`n").Trim()
                $ec = $LASTEXITCODE
                $obj = if ($raw.Contains('{')) { $raw.Substring($raw.IndexOf('{')) | ConvertFrom-Json } else { $null }
                $chk = if ($null -ne $obj) { @($obj.checks | Where-Object { $_.name -eq 'PHP CLI OPcache' }) | Select-Object -First 1 } else { $null }
                return [PSCustomObject]@{ ExitCode = $ec; Status = if ($null -ne $chk) { [string]$chk.status } else { '' }; Value = if ($null -ne $chk) { [string]$chk.value } else { '' } }
            }
            $opRestrict45 = & $runOpCheck45 @('opcache.restrict_api=C:\qa-nonexistent-restrict', 'opcache.file_cache_only=0')
            $fcoDir45 = Join-Path $t45Dir 'opcache-fco'
            New-Item -ItemType Directory -Path $fcoDir45 -Force | Out-Null
            $opFileCacheOnly45 = & $runOpCheck45 @('opcache.restrict_api=', "opcache.file_cache=$fcoDir45", 'opcache.file_cache_only=1')
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative45b }
        $opRestrictFail45 = ($opRestrict45.ExitCode -ne 0) -and ($opRestrict45.Status -eq 'FAIL') -and ($opRestrict45.Value -match 'restrict_api=')
        $opFileCacheFail45 = ($opFileCacheOnly45.ExitCode -ne 0) -and ($opFileCacheOnly45.Status -eq 'FAIL') -and ($opFileCacheOnly45.Value -match 'file_cache_only=On')
        $cliOpOffWired45 = $true
        foreach ($scName45 in @('run-regression.ps1', 'verify-repro.ps1', 'verify-change.ps1', 'run-live-repros.ps1', 'common.ps1')) {
            $scTxt45 = Get-Content -LiteralPath (Join-Path $PSScriptRoot $scName45) -Raw -Encoding UTF8
            if ($scTxt45 -notmatch 'opcache\.enable_cli=0') { $cliOpOffWired45 = $false }
        }
        $f2OpcacheOk45 = $opRestrictFail45 -and $opFileCacheFail45 -and $cliOpOffWired45

        # 3. generate-report.ps1 renders Failure Artifacts Directory & EspoCRM Log Excerpt when overallStatus=FAIL and 0 failed testcases
        #    (both missing-JUnit parseError=1 AND -OverallStatusOverride FAIL with a passing JUnit), while PASS omits them!
        $artDir45 = Join-Path $t45Dir 'art45'
        $crashLogDir45 = Join-Path $artDir45 'failed-logs-crash'
        New-Item -ItemType Directory -Path $crashLogDir45 -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $crashLogDir45 'espo-crash.log'), "[2026-12-01 22:00:00] CRITICAL: CRASH_MARKER_T45`n", [System.Text.UTF8Encoding]::new($false))
        $missingJunit45 = Join-Path $t45Dir 'does-not-exist-junit.xml'
        $repOut45 = Join-Path $t45Dir 'report45.md'
        & (Join-Path $PSScriptRoot 'generate-report.ps1') -JunitFiles @($missingJunit45) -OutputPath $repOut45 -ArtifactDir $artDir45 -Command 't45-crash' -PhpVersion '8.4' -MariaDbVersion '11.4' | Out-Null
        $repTxt45 = Get-Content -LiteralPath $repOut45 -Raw -Encoding UTF8
        $passJunit45 = Join-Path $t45Dir 'pass-junit45.xml'
        [System.IO.File]::WriteAllText($passJunit45, '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="t45" tests="1" assertions="1" errors="0" failures="0" skipped="0" time="0.1"><testcase name="testOk" class="Espo.T45" time="0.1"/></testsuite></testsuites>', [System.Text.UTF8Encoding]::new($false))
        $repOvFail45 = Join-Path $t45Dir 'report45-ovfail.md'
        & (Join-Path $PSScriptRoot 'generate-report.ps1') -JunitFiles @($passJunit45) -OutputPath $repOvFail45 -ArtifactDir $artDir45 -OverallStatusOverride 'FAIL' -Command 't45-ovfail' -PhpVersion '8.4' -MariaDbVersion '11.4' | Out-Null
        $repOvFailTxt45 = Get-Content -LiteralPath $repOvFail45 -Raw -Encoding UTF8
        $repPass45 = Join-Path $t45Dir 'report45-pass.md'
        & (Join-Path $PSScriptRoot 'generate-report.ps1') -JunitFiles @($passJunit45) -OutputPath $repPass45 -ArtifactDir $artDir45 -Command 't45-pass' -PhpVersion '8.4' -MariaDbVersion '11.4' | Out-Null
        $repPassTxt45 = Get-Content -LiteralPath $repPass45 -Raw -Encoding UTF8
        $f3ReportOk45 = ($repTxt45 -match 'Full Failure Artifacts Directory') `
            -and ($repTxt45 -match '### EspoCRM Log Excerpt') `
            -and ($repTxt45 -match 'CRASH_MARKER_T45') `
            -and ($repTxt45 -notmatch '_No failures, errors, or skipped tests\._') `
            -and ($repOvFailTxt45 -match 'Full Failure Artifacts Directory') `
            -and ($repOvFailTxt45 -match '### EspoCRM Log Excerpt') `
            -and ($repOvFailTxt45 -match 'CRASH_MARKER_T45') `
            -and ($repPassTxt45 -notmatch 'Full Failure Artifacts Directory') `
            -and ($repPassTxt45 -notmatch '### EspoCRM Log Excerpt')

        # 4. MySQL 8.0 partial_revokes REVOKE handling in both check-env.php & common.ps1
        $psRevDropFail45 = -not (Test-QaDbCreateDropGrants -GrantLines @(
            "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
            'REVOKE DROP ON `espocrm_qa_test`.* FROM ''qa''@''localhost'''
        ) -RequiredSchemas @('espocrm_qa_test'))
        $psRevOtherPass45 = (Test-QaDbCreateDropGrants -GrantLines @(
            "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
            'REVOKE DROP ON `espocrm_qa_test`.* FROM ''qa''@''localhost'''
        ) -RequiredSchemas @('espocrm_qa_install'))
        $psRevWildFail45 = -not (Test-QaDbCreateDropGrants -GrantLines @(
            "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
            'REVOKE ALL PRIVILEGES ON `espocrm_qa_%`.* FROM ''qa''@''localhost'''
        ) -RequiredSchemas @('espocrm_qa_test'))
        $psRevRegrantPass45 = (Test-QaDbCreateDropGrants -GrantLines @(
            "GRANT ALL PRIVILEGES ON *.* TO 'qa'@'localhost'",
            'REVOKE DROP ON `espocrm_qa_test`.* FROM ''qa''@''localhost''',
            'GRANT DROP ON `espocrm_qa_test`.* TO ''qa''@''localhost'''
        ) -RequiredSchemas @('espocrm_qa_test'))
        $psRevEscUnderscoreFail45 = -not (Test-QaDbCreateDropGrants -GrantLines @(
            'GRANT ALL PRIVILEGES ON *.* TO `qa`@`localhost`',
            'REVOKE REFERENCES, DROP ON `espocrm\_qa\_test`.* FROM `qa`@`localhost`'
        ) -RequiredSchemas @('espocrm_qa_test'))
        $psRevTableLevelPass45 = (Test-QaDbCreateDropGrants -GrantLines @(
            'GRANT ALL PRIVILEGES ON *.* TO `qa`@`localhost`',
            'REVOKE DROP ON `espocrm_qa_test`.`account` FROM `qa`@`localhost`'
        ) -RequiredSchemas @('espocrm_qa_test'))
        $f4RevokeOk45 = ($exit45 -eq 0) -and ($null -ne $txObj45) -and [bool]$txObj45.revOk -and $psRevDropFail45 -and $psRevOtherPass45 -and $psRevWildFail45 -and $psRevRegrantPass45 -and $psRevEscUnderscoreFail45 -and $psRevTableLevelPass45

        $ok45 = ($exit45 -eq 0) -and $f1TxIsoOk45 -and $f2OpcacheOk45 -and $f3ReportOk45 -and $f4RevokeOk45
        Add-HarnessTestResult `
            -Id 'T45-AUDIT-2150A' `
            -Name 'AUDIT-2150A: MariaDB 10.6-11.0 tx_isolation fallback, OPcache restrict_api/file_cache_only FAIL + CLI opcache off, 0-testcase failure report logs & MySQL 8 partial_revokes' `
            -Passed $ok45 `
            -Detail "exit=$exit45, f1TxIso=$f1TxIsoOk45(sql=$noHardcodedSql45,php=$($null -ne $txObj45 -and $txObj45.txOk),ps=$psTxOk45), f2Opcache=$f2OpcacheOk45(restrict=$opRestrictFail45,fco=$opFileCacheFail45,cli=$cliOpOffWired45), f3Report0Tc=$f3ReportOk45, f4Revoke=$f4RevokeOk45(php=$($null -ne $txObj45 -and $txObj45.revOk),ps=$($psRevDropFail45 -and $psRevOtherPass45 -and $psRevWildFail45 -and $psRevRegrantPass45))"
    }
    finally {
        if (Test-Path -LiteralPath $t45Dir) { Remove-QaDirectorySafe -Path $t45Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T45-AUDIT-2150A' -Name 'AUDIT-2150A regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T46 (AUDIT-2240A — StrictQualityAuditor2240 #3, #4, #5, #6 + dd12c8ac10 sync):
#   1. OPcache hardening: Get-QaPhpServerArgs injects -d opcache.enable=0; check-env.php warns on
#      opcache.enable=1 + enable_cli=0 + unsafe validate_timestamps/restrict_api/file_cache_only;
#      per-callsite opcache.enable_cli=0 parity across all 5 QA CLI runner scripts
#   2. verify-change.ps1 Invoke-VcLiveBugReproOnPackage snapshots $installDir\data\logs & runner output
#      before deleting $installDir in finally (even on thrown crash), and callers add snapshots to $vcFailureLogDirs on failure
#   3. check-env.ps1 -CheckLiveDb downgrades an unusable/old local mysqld.exe/mariadbd.exe to WARN (not FAIL),
#      while keeping FAIL when -CheckLiveDb is NOT passed
#   4. Docs parity: docs/QA.md & docs/WINDOWS.md do not claim max_execution_time=-1 is valid; docs/WINDOWS.md
#      synced with ef824fef52 (restrict_api/file_cache_only/opcache.enable=0/tx_isolation/partial_revokes) & dd12c8ac10 (git archive tar pipe)
# ---------------------------------------------------------------------------
try {
    $t46Dir = Join-Path $tmpRoot ("qa-harness-t46-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t46Dir -Force | Out-Null
    try {
        # 1. OPcache: Get-QaPhpServerArgs -d opcache.enable=0 + -d opcache.restrict_api= (live PHP zero-warning check)
        #    + check-env.php unconditional restrict_api FAIL (even when enable=0/enable_cli=0), enable=Off text, web-OPcache WARN,
        #    and PowerShell Parser non-comment AST token check for BOTH opcache.enable_cli=0 AND opcache.restrict_api= across all 9 CLI callsites.
        $srvArgs46 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\r.php')
        $srvOpOff46 = $false
        $srvRestrictOff46 = $false
        $srvDFlags46 = [System.Collections.Generic.List[string]]::new()
        for ($i46 = 0; $i46 -lt ($srvArgs46.Count - 1); $i46++) {
            if ($srvArgs46[$i46] -eq '-d') {
                $srvDFlags46.Add('-d')
                $srvDFlags46.Add([string]$srvArgs46[$i46 + 1])
                if ($srvArgs46[$i46 + 1] -eq 'opcache.enable=0') { $srvOpOff46 = $true }
                if ($srvArgs46[$i46 + 1] -eq 'opcache.restrict_api=') { $srvRestrictOff46 = $true }
            }
        }
        $cePath46 = Join-Path $PSScriptRoot 'check-env.php'
        $prevNative46 = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $hasOp46 = ((@(& $toolchain.PhpBin -r "echo extension_loaded('Zend OPcache') ? '1' : '0';" 2>&1) -join '').Trim() -eq '1')
            $runCeOp46 = {
                param([string[]]$DFlags)
                $a = [System.Collections.Generic.List[string]]::new()
                if (-not $hasOp46) { $a.Add('-d'); $a.Add('zend_extension=opcache') }
                foreach ($df in $DFlags) { $a.Add('-d'); $a.Add($df) }
                $a.Add($cePath46)
                $raw = (@(& $toolchain.PhpBin @a 2>&1) -join "`n").Trim()
                $ec = $LASTEXITCODE
                $obj = if ($raw.Contains('{')) { $raw.Substring($raw.IndexOf('{')) | ConvertFrom-Json } else { $null }
                $chk = if ($null -ne $obj) { @($obj.checks | Where-Object { $_.name -eq 'PHP CLI OPcache' }) | Select-Object -First 1 } else { $null }
                return [PSCustomObject]@{ ExitCode = $ec; Status = if ($null -ne $chk) { [string]$chk.status } else { '' }; Value = if ($null -ne $chk) { [string]$chk.value } else { '' } }
            }
            $webOpChk46 = & $runCeOp46 @('opcache.enable=1', 'opcache.enable_cli=0', 'opcache.validate_timestamps=0', 'opcache.restrict_api=', 'opcache.file_cache_only=0')
            $restrictAllOff46 = & $runCeOp46 @('opcache.enable=0', 'opcache.enable_cli=0', 'opcache.restrict_api=C:\qa-restrict-off')
            $restrictOffCliOn46 = & $runCeOp46 @('opcache.enable=0', 'opcache.enable_cli=1', 'opcache.restrict_api=C:\qa-restrict-off-cli')
            $restrictWebOnly46 = & $runCeOp46 @('opcache.enable=1', 'opcache.enable_cli=0', 'opcache.validate_timestamps=1', 'opcache.file_cache_only=0', 'opcache.restrict_api=C:\qa-restrict-web')
            $enableOffCliOn46 = & $runCeOp46 @('opcache.enable=0', 'opcache.enable_cli=1', 'opcache.restrict_api=')

            # Live PHP runtime check: server -d flags silence opcache_invalidate() warning even when php.ini had restrict_api set
            $srvRtArgs46 = [System.Collections.Generic.List[string]]::new()
            if (-not $hasOp46) { $srvRtArgs46.Add('-d'); $srvRtArgs46.Add('zend_extension=opcache') }
            $srvRtArgs46.Add('-d'); $srvRtArgs46.Add('opcache.enable=1')
            $srvRtArgs46.Add('-d'); $srvRtArgs46.Add('opcache.restrict_api=C:\qa-restrict-rt')
            foreach ($sf in $srvDFlags46) { $srvRtArgs46.Add($sf) }
            $srvRtArgs46.Add('-r')
            $srvRtArgs46.Add("opcache_invalidate(__FILE__, true); echo json_encode(['en'=>ini_get('opcache.enable'),'ra'=>ini_get('opcache.restrict_api')]);")
            $srvRtRaw46 = (@(& $toolchain.PhpBin @srvRtArgs46 2>&1) -join "`n").Trim()
            $srvRtExit46 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative46 }
        $webOpWarn46 = ($webOpChk46.Status -eq 'WARN') -and ($webOpChk46.Value -match 'validate_timestamps=Off')
        $restrictUncondFail46 = ($restrictAllOff46.ExitCode -ne 0) -and ($restrictAllOff46.Status -eq 'FAIL') -and ($restrictAllOff46.Value -match 'enable=Off, enable_cli=Off') -and ($restrictAllOff46.Value -match 'restrict_api=') `
            -and ($restrictOffCliOn46.ExitCode -ne 0) -and ($restrictOffCliOn46.Status -eq 'FAIL') -and ($restrictOffCliOn46.Value -match 'enable=Off, enable_cli=On') -and ($restrictOffCliOn46.Value -match 'restrict_api=') `
            -and ($restrictWebOnly46.ExitCode -ne 0) -and ($restrictWebOnly46.Status -eq 'FAIL') -and ($restrictWebOnly46.Value -match 'restrict_api=')
        $enableOffText46 = ($enableOffCliOn46.Status -eq 'PASS') -and ($enableOffCliOn46.Value -match 'enable=Off')
        $srvRtNoWarn46 = ($srvRtExit46 -eq 0) -and ($srvRtRaw46 -notmatch 'Warning|restrict_api') -and ($srvRtRaw46 -match '"en":"0"') -and ($srvRtRaw46 -match '"ra":""')

        $perCallsiteExpect46 = @{
            'common.ps1'          = 2
            'run-regression.ps1'  = 2
            'verify-repro.ps1'    = 1
            'verify-change.ps1'   = 3
            'run-live-repros.ps1' = 1
        }
        $perCallsiteOk46 = $true
        foreach ($kv46 in $perCallsiteExpect46.GetEnumerator()) {
            $toks46 = $null; $errs46 = $null
            $null = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot $kv46.Key), [ref]$toks46, [ref]$errs46)
            $strVals46 = @($toks46 | Where-Object { $_.Kind -in @('StringLiteral', 'StringExpandable') } | ForEach-Object { $_.Value })
            $cntCli46 = @($strVals46 | Where-Object { $_ -eq 'opcache.enable_cli=0' }).Count
            $cntRes46 = @($strVals46 | Where-Object { $_ -eq 'opcache.restrict_api=' }).Count
            $expectRes46 = if ($kv46.Key -eq 'common.ps1') { $kv46.Value + 1 } else { $kv46.Value } # +1 for Get-QaPhpServerArgs
            if ($cntCli46 -lt $kv46.Value -or $cntRes46 -lt $expectRes46) { $perCallsiteOk46 = $false }
        }
        $f1Opcache46 = $srvOpOff46 -and $srvRestrictOff46 -and $srvRtNoWarn46 -and $webOpWarn46 -and $restrictUncondFail46 -and $enableOffText46 -and $perCallsiteOk46

        # 2. verify-change.ps1 Invoke-VcLiveBugReproOnPackage snapshots logs before deleting $installDir (both return-error & throw,
        #    INCLUDING wildcard bracket paths like `[1]`!) and AST-verified caller wiring into $vcFailureLogDirs.
        $vcPath46 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $vcAst46 = [System.Management.Automation.Language.Parser]::ParseFile($vcPath46, [ref]$null, [ref]$null)
        $fnVcLive46 = Get-AstFunctionDefinition -ScriptPath $vcPath46 -FunctionName 'Invoke-VcLiveBugReproOnPackage'
        $vcLiveSnapRtOk46 = $false
        if ($null -ne $fnVcLive46 -and $fnVcLive46.Extent.Text -match 'LogSnapshotDir') {
            $t46BracketDir = Join-Path $t46Dir 'vc-[1]-bracket'
            New-Item -ItemType Directory -Path $t46BracketDir -Force | Out-Null
            $stubLive46 = Join-Path $t46Dir 'stub-live46.php'
            [System.IO.File]::WriteAllText($stubLive46, @'
<?php
$targetDir = '';
foreach ($argv as $a) {
    if (str_starts_with($a, '--target-dir=')) {
        $targetDir = substr($a, strlen('--target-dir='));
    }
}
$logDir = $targetDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'logs';
if (!is_dir($logDir)) { mkdir($logDir, 0777, true); }
file_put_contents($logDir . DIRECTORY_SEPARATOR . 'espo-live46.log', "[2026-12-01 23:00:00] ERROR: LIVE_REPRO_MARKER_T46\n");
if (getenv('QA_T46_CRASH') === '1') {
    fwrite(STDERR, "FATAL_CRASH_T46\n");
    exit(1);
}
echo json_encode(['ok' => false, 'summary' => ['total' => 1, 'reproduced' => 0, 'fixed' => 0, 'errors' => 1], 'results' => [['bugId' => 'BUG-1', 'status' => 'ERROR']]]);
exit(1);
'@, [System.Text.UTF8Encoding]::new($false))
            $pkg46 = Join-Path $t46BracketDir 'pkg46'
            New-Item -ItemType Directory -Path $pkg46 -Force | Out-Null
            $snapErr46 = Join-Path $t46BracketDir 'snap-err'
            $snapCrash46 = Join-Path $t46BracketDir 'snap-crash'
            $prevT46Crash = [Environment]::GetEnvironmentVariable('QA_T46_CRASH', 'Process')
            try {
                $evalLive46 = & {
                    $repoRoot = $t46BracketDir
                    $ReproDbName = 'espocrm_qa_repro_t46'
                    $DbHost = '127.0.0.1'; $DbPort = 3307; $DbUser = 'root'; $DbPassword = ''
                    function Reset-QaDatabase { param($Toolchain, $DatabaseName, $DbHost, $DbPort, $DbUser, $DbPassword) }
                    function Remove-QaDirectorySafe { param([string]$Path) if (Test-Path -LiteralPath $Path) { Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue } }
                    function Invoke-QaRobocopy { param([string]$SourceDir, [string]$DestinationDir, [switch]$Mirror) New-Item -ItemType Directory -Path $DestinationDir -Force | Out-Null }
                    Invoke-Expression $fnVcLive46.Extent.Text
                    $tc46 = [PSCustomObject]@{ PhpBin = $toolchain.PhpBin }
                    $env:QA_T46_CRASH = '0'
                    $rErr = Invoke-VcLiveBugReproOnPackage -RefLabel 't46err' -PackageDirPath $pkg46 -BugIds @('BUG-1') -ToolchainObj $tc46 -VerifyLiveScript $stubLive46 -RunTag 'r1' -LogSnapshotDir $snapErr46
                    $instErrGone = -not (Test-Path -LiteralPath (Join-Path $t46BracketDir 'build\repro-vc-t46err-r1'))
                    $errLogFile = Join-Path $snapErr46 'espo-live46.log'
                    $errLogOk = (Test-Path -LiteralPath $errLogFile -PathType Leaf) -and ((Get-Content -LiteralPath $errLogFile -Raw -Encoding UTF8) -match 'LIVE_REPRO_MARKER_T46')
                    $env:QA_T46_CRASH = '1'
                    $threwCrash = $false
                    try {
                        $null = Invoke-VcLiveBugReproOnPackage -RefLabel 't46crash' -PackageDirPath $pkg46 -BugIds @('BUG-1') -ToolchainObj $tc46 -VerifyLiveScript $stubLive46 -RunTag 'r2' -LogSnapshotDir $snapCrash46
                    }
                    catch { $threwCrash = $true }
                    $instCrashGone = -not (Test-Path -LiteralPath (Join-Path $t46BracketDir 'build\repro-vc-t46crash-r2'))
                    $crashLogFile = Join-Path $snapCrash46 'espo-live46.log'
                    $crashOutFile = Join-Path $snapCrash46 'runner-output.log'
                    $crashLogOk = $threwCrash -and $instCrashGone `
                        -and (Test-Path -LiteralPath $crashLogFile -PathType Leaf) -and ((Get-Content -LiteralPath $crashLogFile -Raw -Encoding UTF8) -match 'LIVE_REPRO_MARKER_T46') `
                        -and (Test-Path -LiteralPath $crashOutFile -PathType Leaf) -and ((Get-Content -LiteralPath $crashOutFile -Raw -Encoding UTF8) -match 'FATAL_CRASH_T46')
                    return ($instErrGone -and $errLogOk -and $crashLogOk)
                }
                $vcLiveSnapRtOk46 = [bool]$evalLive46
            }
            finally {
                [Environment]::SetEnvironmentVariable('QA_T46_CRASH', $prevT46Crash, 'Process')
            }
        }
        $vcLiveSnapParamCalls46 = @($vcAst46.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.CommandAst] `
                -and $n.GetCommandName() -eq 'Invoke-VcLiveBugReproOnPackage' `
                -and ($n.Extent.Text -match '-LogSnapshotDir\b')
        }, $true)).Count
        $vcLiveFailDirAddCalls46 = @($vcAst46.FindAll({
            param($n)
            $n -is [System.Management.Automation.Language.InvokeMemberExpressionAst] `
                -and $n.Expression.Extent.Text -eq '$vcFailureLogDirs' `
                -and $n.Member.Extent.Text -eq 'Add' `
                -and ($n.Extent.Text -match 'live(Target|Base)LogSnapDir')
        }, $true)).Count
        $vcLiveSnapWired46 = ($vcLiveSnapParamCalls46 -ge 2) -and ($vcLiveFailDirAddCalls46 -ge 4)
        $f2VcLiveLogs46 = $vcLiveSnapRtOk46 -and $vcLiveSnapWired46

        # 3. check-env.ps1 -CheckLiveDb downgrades old/unusable local mysqld.exe/mariadbd.exe & missing mariadb-install-db.exe
        #    to WARN (while keeping FAIL without -CheckLiveDb), using dynamic free port + real old-version unit checks
        $freeTcp46 = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 0)
        $freeTcp46.Start()
        $unusedDbPort46 = ([System.Net.IPEndPoint]$freeTcp46.LocalEndpoint).Port
        $freeTcp46.Stop()

        $fakeDbBin46 = Join-Path $t46Dir 'fake-old-db'
        $fakeMariaBin46 = Join-Path $t46Dir 'fake-maria-noinit'
        New-Item -ItemType Directory -Path $fakeDbBin46, $fakeMariaBin46 -Force | Out-Null
        $fakeExeSrc46 = Join-Path $env:SystemRoot 'System32\hostname.exe'
        Copy-Item -LiteralPath $fakeExeSrc46 -Destination (Join-Path $fakeDbBin46 'mysqld.exe') -Force
        Copy-Item -LiteralPath $fakeExeSrc46 -Destination (Join-Path $fakeMariaBin46 'mariadbd.exe') -Force
        if (-not [string]::IsNullOrWhiteSpace($toolchain.MariaDbClient) -and (Test-Path -LiteralPath $toolchain.MariaDbClient -PathType Leaf)) {
            $cliSrcDir46 = Split-Path -Parent $toolchain.MariaDbClient
            $cliLeaf46 = Split-Path -Leaf $toolchain.MariaDbClient
            foreach ($dstBin46 in @($fakeDbBin46, $fakeMariaBin46)) {
                Copy-Item -LiteralPath $toolchain.MariaDbClient -Destination (Join-Path $dstBin46 $cliLeaf46) -Force
                foreach ($dll46 in @(Get-ChildItem -LiteralPath $cliSrcDir46 -Filter '*.dll' -File -ErrorAction SilentlyContinue)) {
                    Copy-Item -LiteralPath $dll46.FullName -Destination (Join-Path $dstBin46 $dll46.Name) -Force
                }
            }
        }
        $cePsPath46 = Join-Path $PSScriptRoot 'check-env.ps1'
        $pwshExe46 = (Get-Process -Id $PID).Path
        $prevNative46c = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $rawNoLive46 = (@(& $pwshExe46 -NoProfile -File $cePsPath46 -Json -MariaDbBinDir $fakeDbBin46 2>&1) -join "`n").Trim()
            $rawLive46 = (@(& $pwshExe46 -NoProfile -File $cePsPath46 -Json -CheckLiveDb -DbPort $unusedDbPort46 -MariaDbBinDir $fakeDbBin46 2>&1) -join "`n").Trim()
            $rawMariaLive46 = (@(& $pwshExe46 -NoProfile -File $cePsPath46 -Json -CheckLiveDb -DbPort $unusedDbPort46 -MariaDbBinDir $fakeMariaBin46 2>&1) -join "`n").Trim()
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative46c }
        $objNoLive46 = if ($rawNoLive46.Contains('{')) { $rawNoLive46.Substring($rawNoLive46.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $objLive46 = if ($rawLive46.Contains('{')) { $rawLive46.Substring($rawLive46.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $objMariaLive46 = if ($rawMariaLive46.Contains('{')) { $rawMariaLive46.Substring($rawMariaLive46.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $srvNoLive46 = if ($null -ne $objNoLive46) { @($objNoLive46.checks | Where-Object { $_.name -eq 'MariaDB/MySQL Server Binary' }) | Select-Object -First 1 } else { $null }
        $srvLive46 = if ($null -ne $objLive46) { @($objLive46.checks | Where-Object { $_.name -eq 'MariaDB/MySQL Server Binary' }) | Select-Object -First 1 } else { $null }
        $mariaSrvLive46 = if ($null -ne $objMariaLive46) { @($objMariaLive46.checks | Where-Object { $_.name -eq 'MariaDB/MySQL Server Binary' }) | Select-Object -First 1 } else { $null }
        $mariaInitLive46 = if ($null -ne $objMariaLive46) { @($objMariaLive46.checks | Where-Object { $_.name -eq 'MariaDB Init Tool' }) | Select-Object -First 1 } else { $null }
        $fnBinVer46 = Get-AstFunctionDefinition -ScriptPath $cePsPath46 -FunctionName 'Test-QaDbBinaryVersionOutput'
        $oldVerEval46 = $false
        if ($null -ne $fnBinVer46) {
            $oldVerEval46 = & {
                Invoke-Expression $fnBinVer46.Extent.Text
                $r57 = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mysqld Ver 5.7.44'
                $r105 = Test-QaDbBinaryVersionOutput -ExitCode 0 -OutputLine 'mariadbd Ver 10.5.25-MariaDB'
                return (-not [bool]$r57.Ok) -and (-not [bool]$r105.Ok)
            }
        }
        $f3CheckLiveDbDaemon46 = ($null -ne $srvNoLive46) -and ([string]$srvNoLive46.status -eq 'FAIL') `
            -and ($null -ne $srvLive46) -and ([string]$srvLive46.status -eq 'WARN') `
            -and ($null -ne $mariaSrvLive46) -and ([string]$mariaSrvLive46.status -eq 'WARN') `
            -and ($null -ne $mariaInitLive46) -and ([string]$mariaInitLive46.status -eq 'WARN') `
            -and $oldVerEval46

        # 4. Docs parity: max_execution_time != -1, both OPcache WARN rules + unconditional restrict_api FAIL,
        #    -CheckLiveDb missing/old daemon WARN in BOTH docs, ef824fef52 & dd12c8ac10 sync, generate-report wording
        $qaDoc46 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc46 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $grSrc46 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'generate-report.ps1') -Raw -Encoding UTF8
        $qaNoExecNeg1 = $qaDoc46 -notmatch 'max_execution_time`\s*与\s*`max_input_time`\s*为\s*`0`/`-1`'
        $winNoExecNeg1 = $winDoc46 -notmatch 'max_execution_time\s*=\s*180`（或\s*`0`/`-1`'
        $opDocsSynced46 = ($qaDoc46 -match 'opcache\.restrict_api=') `
            -and ($winDoc46 -match 'opcache\.restrict_api=') `
            -and ($winDoc46 -notmatch '仅\s*`opcache\.enable=1`\s*\+\s*`enable_cli=0`') `
            -and ($qaDoc46 -notmatch '仅\s*`validate_timestamps\s*=\s*1`\s*报\s*`WARN`') `
            -and ($qaDoc46 -match '缺失或旧版/不兼容本地\s*`mariadbd\.exe`/`mysqld\.exe`') `
            -and ($winDoc46 -match '缺失或旧版/不兼容本地\s*`mariadbd\.exe`/`mysqld\.exe`')
        $winSyncedEf82 = ($winDoc46 -match 'restrict_api') -and ($winDoc46 -match 'file_cache_only') -and ($winDoc46 -match 'opcache\.enable_cli=0') -and ($winDoc46 -match 'opcache\.enable=0') -and ($winDoc46 -match 'tx_isolation') -and ($winDoc46 -match 'partial_revokes')
        $winSyncedDd12 = ($winDoc46 -match 'dd12c8ac10') -and ($winDoc46 -match 'git archive') -and ($winDoc46 -match 'tape0')
        $grWording46 = $grSrc46 -notmatch 'Commit-Gate Proof above'
        $f4Docs46 = $qaNoExecNeg1 -and $winNoExecNeg1 -and $opDocsSynced46 -and $winSyncedEf82 -and $winSyncedDd12 -and $grWording46

        $ok46 = $f1Opcache46 -and $f2VcLiveLogs46 -and $f3CheckLiveDbDaemon46 -and $f4Docs46
        Add-HarnessTestResult `
            -Id 'T46-AUDIT-2240A' `
            -Name 'AUDIT-2240A/0045A: OPcache restrict_api FAIL+clear, verify-change bracket-safe live-repro logs, -CheckLiveDb old daemon/init WARN & QA/WINDOWS doc parity' `
            -Passed $ok46 `
            -Detail "f1Op=$f1Opcache46(srv=$srvOpOff46,srvRes=$srvRestrictOff46,srvRt=$srvRtNoWarn46,webWarn=$webOpWarn46,resFail=$restrictUncondFail46,enOff=$enableOffText46,cnt=$perCallsiteOk46), f2VcLive=$f2VcLiveLogs46(rt=$vcLiveSnapRtOk46,wired=$vcLiveSnapWired46[p=$vcLiveSnapParamCalls46,add=$vcLiveFailDirAddCalls46]), f3OldDaemon=$f3CheckLiveDbDaemon46(noLive=$(if($srvNoLive46){$srvNoLive46.status}else{''}),live=$(if($srvLive46){$srvLive46.status}else{''}),mInit=$(if($mariaInitLive46){$mariaInitLive46.status}else{''}),oldVer=$oldVerEval46), f4Docs=$f4Docs46(qaEx=$qaNoExecNeg1,winEx=$winNoExecNeg1,opSync=$opDocsSynced46,ef82=$winSyncedEf82,dd12=$winSyncedDd12,gr=$grWording46)"
    }
    finally {
        if (Test-Path -LiteralPath $t46Dir) { Remove-QaDirectorySafe -Path $t46Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T46-AUDIT-2240A' -Name 'AUDIT-2240A regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T47 (AUDIT-2240B/0045A — comment-stripped token_get_all() function-scoped AST + PHP runtime checks):
#   1. QueueUtil unconfounded Windows markJobsFailedByPeriod(true) sub-phase (inputs + assertions inside target method)
#   2. AuthUploadAndDataPrivacyRegressionTest nonExistentPiiField 10.1.4/3fe0b6fc6b BC + FieldType::IMAGE (User.avatar) assertions
#   3. DuplicateMergeRegressionTest boundary sourceIdList cases + rollback assertions inside target method
#   4. verify-live-bugs.php BUG-45 posCtrlDottedDesc & narrow BadRequest, BUG-51 V5 raw SELECT COUNT(*) inside runBug51,
#      and LIVE PHP invocation of reproSweepableDomainEntityTypes() returning OAuthAccessToken/RefreshToken/AuthorizationCode
# ---------------------------------------------------------------------------
try {
    $t47Dir = Join-Path $tmpRoot ("qa-harness-t47-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t47Dir -Force | Out-Null
    try {
        $probe47 = Join-Path $t47Dir 'probe-t47.php'
        [System.IO.File]::WriteAllText($probe47, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
require $repoRoot . '/vendor/autoload.php';

$strip = static function (string $path): string {
    $src = file_get_contents($path);
    if ($src === false) { return ''; }
    $out = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok)) {
            if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                $out .= str_repeat("\n", substr_count($tok[1], "\n"));
            } else {
                $out .= $tok[1];
            }
        } else {
            $out .= $tok;
        }
    }
    return $out;
};

$extractFn = static function (string $code, string $fnName): string {
    $tokens = token_get_all($code);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

$bgCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/BackgroundJobsAndRestoreRegressionTest.php');
$auCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php');
$dmCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');
$vlbCode = $strip($repoRoot . '/scripts/qa/repros/verify-live-bugs.php');

$bgFn = $extractFn($bgCode, 'testQueueUtilDuplicateGuardsMarkJobsFailedAndAuthTokenControlPortalPolicies');
$auFn = $extractFn($auCode, 'testDataPrivacyEraserPersistsClearedPiiAndEnforcesPermissionsAndFieldAcl');
$dmFn = $extractFn($dmCode, 'testMergeActionEntrypointEnforcesEditScopePayloadValidationFieldAclAssignmentAndMultiSource');
$b45Fn = $extractFn($vlbCode, 'runBug45WhereDottedRelationAclAndFieldBypass');
$b51Fn = $extractFn($vlbCode, 'runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow');
$sweepFn = $extractFn($vlbCode, 'reproSweepableDomainEntityTypes');

$f1Bg = ($bgFn !== '')
    && (bool) preg_match("/'jobPeriod',\s*72000/", $bgFn)
    && (bool) preg_match("/'jobPeriodForActiveProcess',\s*3600/", $bgFn)
    && (bool) preg_match('/time\(\)\s*-\s*5400/', $bgFn)
    && (bool) preg_match('/time\(\)\s*-\s*1800/', $bgFn)
    && str_contains($bgFn, '->markJobsFailed()')
    && (bool) preg_match('/assertSame\s*\(\s*JobStatus::FAILED\b/', $bgFn)
    && (bool) preg_match('/assertSame\s*\(\s*JobStatus::RUNNING\b/', $bgFn);

$f2Dp = ($auFn !== '')
    && str_contains($auFn, 'Invalid field')
    && str_contains($auFn, 'qa-dp-avatar-target')
    && (bool) preg_match("/'fieldList'\s*=>\s*\['avatar'\]/", $auFn)
    && str_contains($auFn, 'assertNull(')
    && str_contains($auFn, 'fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $avatarAttId)');

$f3Merge = ($dmFn !== '')
    && (bool) preg_match("/'sourceIdList'\s*=>\s*\[\]/", $dmFn)
    && (bool) preg_match('/\[\$fieldSourceId,\s*\$fieldSourceId\]/', $dmFn)
    && (bool) preg_match('/\[\$fieldTargetId\]/', $dmFn)
    && (bool) preg_match("/'sourceIdList'\s*=>\s*\[123\]/", $dmFn)
    && str_contains($dmFn, 'assertNotNull($dupSourceEx')
    && str_contains($dmFn, 'assertNotNull($selfMergeEx')
    && str_contains($dmFn, 'assertNotNull($nonScalarSourceEx')
    && str_contains($dmFn, 'assertNotNull($intSourceEx');

$b45Ok = ($b45Fn !== '')
    && str_contains($b45Fn, '$posCtrlDottedDesc')
    && (bool) preg_match('/catch\s*\(BadRequest\s+\$e\)[\s\S]{0,120}reproExceptionChainHasForbidden\(\$e\)/', $b45Fn);
$b51Ok = ($b51Fn !== '')
    && str_contains($b51Fn, 'SELECT COUNT(*) FROM attachment');

$oauthSweepRtOk = false;
if ($sweepFn !== '') {
    $hdrEnd = strpos($vlbCode, 'const BUG_01_ID');
    $vlbHdr = $hdrEnd !== false ? substr($vlbCode, 0, $hdrEnd) : '';
    $nsSweep = "namespace QaT47Sweep;\n";
    if ($vlbHdr !== '' && preg_match_all('/^use\s+[^;]+;/m', $vlbHdr, $um)) {
        $nsSweep .= implode("\n", $um[0]) . "\n";
    }
    eval($nsSweep . $sweepFn);
    if (function_exists('\\QaT47Sweep\\reproSweepableDomainEntityTypes')) {
        $types = \QaT47Sweep\reproSweepableDomainEntityTypes();
        $oauthSweepRtOk = is_array($types)
            && in_array(\Espo\Tools\OAuthServer\Entities\AccessToken::ENTITY_TYPE, $types, true)
            && in_array(\Espo\Tools\OAuthServer\Entities\RefreshToken::ENTITY_TYPE, $types, true)
            && in_array(\Espo\Tools\OAuthServer\Entities\AuthorizationCode::ENTITY_TYPE, $types, true);
    }
}

echo json_encode([
    'f1Bg' => $f1Bg,
    'f2Dp' => $f2Dp,
    'f3Merge' => $f3Merge,
    'b45Ok' => $b45Ok,
    'b51Ok' => $b51Ok,
    'oauthSweepRtOk' => $oauthSweepRtOk,
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $prevNative47 = $PSNativeCommandUseErrorActionPreference
        $exit47 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw47 = (@(& $toolchain.PhpBin $probe47 $repoRoot 2>&1) -join "`n").Trim()
            $exit47 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative47 }
        $obj47 = if ($exit47 -eq 0 -and $raw47.Contains('{')) { $raw47.Substring($raw47.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $f1BgActive47 = ($exit47 -eq 0) -and ($null -ne $obj47) -and [bool]$obj47.f1Bg
        $f2DpImage47 = ($exit47 -eq 0) -and ($null -ne $obj47) -and [bool]$obj47.f2Dp
        $f3MergeBound47 = ($exit47 -eq 0) -and ($null -ne $obj47) -and [bool]$obj47.f3Merge
        $f4Vlb47 = ($exit47 -eq 0) -and ($null -ne $obj47) -and [bool]$obj47.b45Ok -and [bool]$obj47.b51Ok -and [bool]$obj47.oauthSweepRtOk

        $ok47 = ($exit47 -eq 0) -and $f1BgActive47 -and $f2DpImage47 -and $f3MergeBound47 -and $f4Vlb47
        Add-HarnessTestResult `
            -Id 'T47-AUDIT-2240B' `
            -Name 'AUDIT-2240B/0045A: Token-stripped function-scoped QueueUtil/DataPrivacy/Merge/BUG-45/51 & live PHP OAuth-sweep checks' `
            -Passed $ok47 `
            -Detail "exit=$exit47, f1BgActive=$f1BgActive47, f2DpImage=$f2DpImage47, f3MergeBound=$f3MergeBound47, f4Vlb=$f4Vlb47(b45=$($null -ne $obj47 -and $obj47.b45Ok),b51=$($null -ne $obj47 -and $obj47.b51Ok),oauthRt=$($null -ne $obj47 -and $obj47.oauthSweepRtOk))"
    }
    finally {
        if (Test-Path -LiteralPath $t47Dir) { Remove-QaDirectorySafe -Path $t47Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T47-AUDIT-2240B' -Name 'AUDIT-2240B regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T48 (AUDIT-0045B — StrictQualityAuditor0045A #3, #4, #5, #7, #8):
#   1. A#3: ImportExportRegressionTest catches direct Forbidden AND in ImportExport/BUG-08/BUG-12,
#      when $capturedInner !== null, message regex CANNOT override a known non-Forbidden inner exception
#      (and bare \bscope\b / \bdisabled\b are tightened).
#   2. A#4: BUG-51 has upfront ext-fileinfo runtime guard (extension_loaded('fileinfo') / \finfo / FILEINFO_MIME_TYPE)
#      returning status=ERROR instead of silent false REPRODUCED when ext-fileinfo is absent.
#   3. A#5: DuplicateMergeRegressionTest asserts exact HTTP 400/404 codes & TypeError origin signature,
#      checks DB invariance immediately after non-scalar probe, tests edit=no description in empty sourceIdList,
#      and verifies linked Note parent_id rollback on duplicate-ID & self-merge failures.
#   4. A#7: AttachmentAndSettingsSecurityRegressionTest & BUG-51 P0_ssrf/P0_fieldAcl use raw SQL SELECT COUNT(*)
#      FROM attachment (catching soft-deleted rows), setConfigParams inside try, plus 169.254.169.254 / file://
#      SSRF, field-level Task.attachments edit=no ACL, and Portal UploadUrlService negative ACL probes.
#   5. A#8: AuthUploadAndDataPrivacyRegressionTest asserts User.avatarId invariance immediately after 403 denial
#      AND adds field-level User.avatar edit=no officer denial check.
# ---------------------------------------------------------------------------
try {
    $t48Dir = Join-Path $tmpRoot ("qa-harness-t48-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t48Dir -Force | Out-Null
    try {
        $probe48 = Join-Path $t48Dir 'probe-t48.php'
        [System.IO.File]::WriteAllText($probe48, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$strip = static function (string $path): string {
    $src = file_get_contents($path);
    if ($src === false) { return ''; }
    $out = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok)) {
            if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                $out .= str_repeat("\n", substr_count($tok[1], "\n"));
            } else {
                $out .= $tok[1];
            }
        } else {
            $out .= $tok;
        }
    }
    return $out;
};

$extractFn = static function (string $code, string $fnName): string {
    $tokens = token_get_all($code);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

$ieCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/ImportExportRegressionTest.php');
$vlbCode = $strip($repoRoot . '/scripts/qa/repros/verify-live-bugs.php');
$dmCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');
$attCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$auCode = $strip($repoRoot . '/tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php');

$ieFn = $extractFn($ieCode, 'testIdleExportServiceLifecycleEnforcesOwnerIdorFieldAclExportDisabledAndPortalGuards');
$b08Fn = $extractFn($vlbCode, 'runBug08ExportJobDeactivatedUserAcl');
$b12Fn = $extractFn($vlbCode, 'runBug12MassActionIdleBypassAndInactiveUser');
$b51Fn = $extractFn($vlbCode, 'runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow');
$dmFn = $extractFn($dmCode, 'testMergeActionEntrypointEnforcesEditScopePayloadValidationFieldAclAssignmentAndMultiSource');
$attFn = $extractFn($attCode, 'testUploadUrlServicePositiveFlowCopyAndDompdfImageSourceProviderAcl');
$auFn = $extractFn($auCode, 'testDataPrivacyEraserPersistsClearedPiiAndEnforcesPermissionsAndFieldAcl');

// A#3: direct Forbidden catch in ImportExport + strict inner-exception precedence (non-null inner branch uses Forbidden chain ONLY without regex fallback) + runtime regex tests on extracted patterns
$extractSingleQuoted = static function (string $code, string $pattern): string {
    if (!preg_match($pattern, $code, $m)) {
        return '';
    }
    $raw = $m[1];
    return str_replace(["\\\\", "\\'"], ["\\", "'"], $raw);
};
$ieRegex = '';
if (preg_match('/preg_match\(\s*"([^"]+)",\s*\$narrowErrMsg/', $ieFn, $mIe)) {
    $ieRegex = str_replace(['\\\\', '\\"'], ['\\', '"'], $mIe[1]);
}
$b08Regex = $extractSingleQuoted($b08Fn, '/\$domainRejectionPattern\s*=\s*\'((?:\\\\.|[^\'\\\\])*)\'/');
$b12Regex = $extractSingleQuoted($b12Fn, '/\$domainRejectionPattern\s*=\s*\'((?:\\\\.|[^\'\\\\])*)\'/');

$a3IeRuntimeOk = ($ieRegex !== '')
    && (@preg_match($ieRegex, 'Invalid scope parameter') === 0)
    && (@preg_match($ieRegex, 'Cache is disabled') === 0)
    && (@preg_match($ieRegex, 'Database connection timeout') === 0)
    && (@preg_match($ieRegex, 'OAuth scope denied') === 1)
    && (@preg_match($ieRegex, 'Export permission denied') === 1);
$a3B08RuntimeOk = ($b08Regex !== '')
    && (@preg_match($b08Regex, 'Cache is disabled') === 0)
    && (@preg_match($b08Regex, 'Feature disabled in config') === 0)
    && (@preg_match($b08Regex, 'User is inactive') === 1)
    && (@preg_match($b08Regex, 'User is disabled') === 1)
    && (@preg_match($b08Regex, 'Export permission denied') === 1);
$a3B12RuntimeOk = ($b12Regex !== '')
    && (@preg_match($b12Regex, 'Cache is disabled') === 0)
    && (@preg_match($b12Regex, 'Feature disabled in config') === 0)
    && (@preg_match($b12Regex, 'User is inactive') === 1)
    && (@preg_match($b12Regex, "Mass action 'update' is disabled for 'Note'") === 1);

$a3IeOk = ($ieFn !== '')
    && (bool) preg_match('/catch\s*\(\s*Forbidden\b/', $ieFn)
    && (bool) preg_match('/if\s*\(\s*\$capturedExportInner\s*!==\s*null\s*\)\s*\{\s*\$isAclDenial\s*=\s*\$hasForbiddenInChain\(\$capturedExportInner\)\s*;\s*\}\s*else\s*\{/', $ieFn)
    && !str_contains($ieFn, '|scope|')
    && $a3IeRuntimeOk;
$a3B08Ok = ($b08Fn !== '')
    && (bool) preg_match('/\$innerEx\s*!==\s*null\s*\?\s*reproExceptionChainHasForbidden\(\$innerEx\)\s*:\s*\(/', $b08Fn)
    && !str_contains($b08Fn, '|\bdisabled\b|')
    && $a3B08RuntimeOk;
$a3B12Ok = ($b12Fn !== '')
    && (bool) preg_match('/\$delInner\s*!==\s*null\s*\?\s*reproExceptionChainHasForbidden\(\$delInner\)\s*:\s*\(/', $b12Fn)
    && (bool) preg_match('/\$idleInner\s*!==\s*null\s*\?\s*reproExceptionChainHasForbidden\(\$idleInner\)\s*:\s*\(/', $b12Fn)
    && !str_contains($b12Fn, '|\bdisabled\b|')
    && $a3B12RuntimeOk;

// A#4: BUG-51 ext-fileinfo runtime guard returning status => 'ERROR'
$a4FileinfoOk = ($b51Fn !== '')
    && (bool) preg_match('/extension_loaded\(\'fileinfo\'\)[\s\S]{0,400}\'status\'\s*=>\s*\'ERROR\'[\s\S]{0,400}extFileinfoLoaded/', $b51Fn)
    && str_contains($b51Fn, 'FILEINFO_MIME_TYPE');

// A#5: DuplicateMerge exact HTTP 400/404 codes, tightened TypeError origin regexes (no bare |string or |int), immediate post-non-scalar DB/Note check, empty-source forbidden description & Note rollback/move positive control
$a5MergeOk = ($dmFn !== '')
    && str_contains($dmFn, 'ForbiddenEmptySourceDesc')
    && str_contains($dmFn, 'Original Protected Description')
    && str_contains($dmFn, 'Note::ENTITY_TYPE')
    && str_contains($dmFn, 'SELECT parent_id, deleted FROM note')
    && str_contains($dmFn, 'assertSame(400, $nonScalarSourceEx->getCode())')
    && str_contains($dmFn, 'assertSame(400, $intSourceEx->getCode())')
    && str_contains($dmFn, 'assertSame(404, $intSourceEx->getCode())')
    && str_contains($dmFn, '\bstdClass\b')
    && str_contains($dmFn, 'must be of type string,\s*int given')
    && !str_contains($dmFn, 'stdClass|string')
    && !str_contains($dmFn, '|int|string')
    && str_contains($dmFn, '$intNoteRow')
    && str_contains($dmFn, '$mergedNoteRow')
    && (bool) preg_match('/assertNotNull\(\$nonScalarSourceEx[\s\S]{0,1500}SELECT first_name FROM contact[\s\S]{0,600}\$intSourceEx\s*=\s*null;/', $dmFn);

// A#7: raw SELECT COUNT(*) FROM attachment (0 ORM Attachment::class ->count() in attFn & b51Fn), setConfigParams inside try, 169.254.169.254 / file://, Task.attachments edit=no message, Portal UploadUrlService
$a7AttRawSql = ($attFn !== '')
    && !str_contains($attFn, 'getRDBRepositoryByClass(Attachment::class)->count()')
    && str_contains($attFn, 'SELECT COUNT(*) FROM attachment');
$a7B51RawSql = ($b51Fn !== '')
    && !str_contains($b51Fn, 'getRDBRepositoryByClass(Attachment::class)->count()')
    && str_contains($b51Fn, 'SELECT COUNT(*) FROM attachment')
    && (substr_count($b51Fn, '$countAllAttachments()') >= 6);
$a7TryCfg = ($attFn !== '')
    && (bool) preg_match('/try\s*\{[\s\S]{0,200}setConfigParams\(\[\'attachmentUploadMaxSize\'\s*=>\s*1\]\)/', $attFn);
$a7Probes = ($attFn !== '')
    && str_contains($attFn, 'http://169.254.169.254/latest/meta-data/')
    && str_contains($attFn, 'file:///etc/passwd')
    && str_contains($attFn, 'url-upload-field-denied')
    && str_contains($attFn, "No access to field 'attachments'.")
    && str_contains($attFn, 'portalUploadUrlService');

// A#8: User.avatarId invariance after 403 + real field-level User.avatar edit=no on own User (User edit=own -> hits Erasor.php:100)
$a8AvatarOk = ($auFn !== '')
    && str_contains($auFn, 'qa-dp-avatar-field-denied')
    && str_contains($auFn, 'Table::LEVEL_OWN')
    && str_contains($auFn, 'No edit access.')
    && str_contains($auFn, "Field 'avatar' is forbidden to edit.")
    && str_contains($auFn, '$ownAvatarAttId')
    && (substr_count($auFn, "get('avatarId')") >= 5);

echo json_encode([
    'a3Ie' => $a3IeOk,
    'a3B08' => $a3B08Ok,
    'a3B12' => $a3B12Ok,
    'a4Fileinfo' => $a4FileinfoOk,
    'a5Merge' => $a5MergeOk,
    'a7AttSql' => $a7AttRawSql,
    'a7B51Sql' => $a7B51RawSql,
    'a7TryCfg' => $a7TryCfg,
    'a7Probes' => $a7Probes,
    'a8Avatar' => $a8AvatarOk,
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $prevNative48 = $PSNativeCommandUseErrorActionPreference
        $exit48 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw48 = (@(& $toolchain.PhpBin $probe48 $repoRoot 2>&1) -join "`n").Trim()
            $exit48 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative48 }
        $obj48 = if ($exit48 -eq 0 -and $raw48.Contains('{')) { $raw48.Substring($raw48.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $f1A3 = ($exit48 -eq 0) -and ($null -ne $obj48) -and [bool]$obj48.a3Ie -and [bool]$obj48.a3B08 -and [bool]$obj48.a3B12
        $f2A4 = ($exit48 -eq 0) -and ($null -ne $obj48) -and [bool]$obj48.a4Fileinfo
        $f3A5 = ($exit48 -eq 0) -and ($null -ne $obj48) -and [bool]$obj48.a5Merge
        $f4A7 = ($exit48 -eq 0) -and ($null -ne $obj48) -and [bool]$obj48.a7AttSql -and [bool]$obj48.a7B51Sql -and [bool]$obj48.a7TryCfg -and [bool]$obj48.a7Probes
        $f5A8 = ($exit48 -eq 0) -and ($null -ne $obj48) -and [bool]$obj48.a8Avatar
        $ok48 = $f1A3 -and $f2A4 -and $f3A5 -and $f4A7 -and $f5A8
        Add-HarnessTestResult `
            -Id 'T48-AUDIT-0045B' `
            -Name 'AUDIT-0045B: Strict Export/MassAction inner-exception precedence, BUG-51 ext-fileinfo guard, Merge Note rollback/HTTP codes, Attachment raw SQL/field-ACL/Portal/SSRF & DataPrivacy avatarId field-ACL' `
            -Passed $ok48 `
            -Detail "exit=$exit48, a3=$f1A3(ie=$($null -ne $obj48 -and $obj48.a3Ie),b08=$($null -ne $obj48 -and $obj48.a3B08),b12=$($null -ne $obj48 -and $obj48.a3B12)), a4Fileinfo=$f2A4, a5Merge=$f3A5, a7Att=$f4A7(attSql=$($null -ne $obj48 -and $obj48.a7AttSql),b51Sql=$($null -ne $obj48 -and $obj48.a7B51Sql),tryCfg=$($null -ne $obj48 -and $obj48.a7TryCfg),probes=$($null -ne $obj48 -and $obj48.a7Probes)), a8Avatar=$f5A8"
    }
    finally {
        if (Test-Path -LiteralPath $t48Dir) { Remove-QaDirectorySafe -Path $t48Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T48-AUDIT-0045B' -Name 'AUDIT-0045B regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T49 (AUDIT-0316A — StrictQualityAuditor0316 M2, M3, M4 + 5003cd9314 QA.md pitfalls):
#   1. M2: BUG-45 $runRecordServiceLinkWhere uses reproExceptionChainHasForbidden($e), accepts optional
#      bool $allowPlainBadRequest = false (true ONLY on vecA1c), rethrows non-Forbidden BadRequest when
#      !$allowPlainBadRequest, and returns 'blocked' => $forbidden (never $forbidden || $badRequest).
#   2. M3: AttachmentAndSettingsSecurityRegressionTest UploadUrlService scope-ACL denials (regular + Portal)
#      assert exact "No access to Case." + exact Forbidden::class (excluding ForbiddenSilent from UrlCheck).
#   3. M4: test-qa-harness.ps1 T42/T45/T47 gate PHP probes on $LASTEXITCODE -eq 0; zero string-unaware
#      char-scan brace loops remain in T42/T47/T48 (replaced by token_get_all() brace extractor verified
#      against an unmatched '}' inside a PHP string); real `php -n` execution of extracted BUG-51 guard
#      returns status=ERROR with extFileinfoLoaded=false; real runtime proof that non-Forbidden captured
#      inner exception is rejected even when message matches fallback regex.
#   4. Docs: docs/QA.md reflects 49 项 T1..T49 and records 5003cd9314 InjectableFactory nullable-DI &
#      ORM\Defs vs Metadata pitfalls.
# ---------------------------------------------------------------------------
try {
    $t49Dir = Join-Path $tmpRoot ("qa-harness-t49-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t49Dir -Force | Out-Null
    try {
        $probe49 = Join-Path $t49Dir 'probe-t49.php'
        [System.IO.File]::WriteAllText($probe49, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$tmpDir = $argv[2];

$extractFnTokens = static function (string $path, string $fnName): string {
    $src = (string) file_get_contents($path);
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            $out .= str_repeat("\n", substr_count($text, "\n"));
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

// M4a: Token-aware brace extractor runtime proof against unmatched '}' inside string/regex/heredoc
$braceFixture = $tmpDir . '/brace-fixture.php';
file_put_contents($braceFixture, <<<'FIX_PHP'
<?php
function trickyBraceFn(): string {
    $a = "unmatched } close brace in double-quoted string";
    $b = 'unmatched } close brace in single-quoted string';
    $c = "{$a} and bare } after interpolation";
    $d = <<<'EOT'
unmatched } inside nowdoc
EOT;
    return 'TAIL_MARKER_PRESERVED';
}
function afterFn(): void {}
FIX_PHP);
$extractedTricky = $extractFnTokens($braceFixture, 'trickyBraceFn');
$tokenExtractorRtOk = str_contains($extractedTricky, 'TAIL_MARKER_PRESERVED')
    && !str_contains($extractedTricky, 'afterFn');

$vlbPath = $repoRoot . '/scripts/qa/repros/verify-live-bugs.php';
$attPath = $repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php';
$iePath = $repoRoot . '/tests/integration/Espo/QaRegression/ImportExportRegressionTest.php';

$b45Fn = $extractFnTokens($vlbPath, 'runBug45WhereDottedRelationAclAndFieldBypass');
$b51Fn = $extractFnTokens($vlbPath, 'runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow');
$b08Fn = $extractFnTokens($vlbPath, 'runBug08ExportJobDeactivatedUserAcl');
$b12Fn = $extractFnTokens($vlbPath, 'runBug12MassActionIdleBypassAndInactiveUser');
$attFn = $extractFnTokens($attPath, 'testUploadUrlServicePositiveFlowCopyAndDompdfImageSourceProviderAcl');
$attHelperFn = $extractFnTokens($attPath, 'assertForbiddenThrown');
$ieFn = $extractFnTokens($iePath, 'testIdleExportServiceLifecycleEnforcesOwnerIdorFieldAclExportDisabledAndPortalGuards');

// M2: BUG-45 $runRecordServiceLinkWhere strict Forbidden-chain & allowPlainBadRequest=false (true ONLY on vecA1c)
$m2Sig = str_contains($b45Fn, 'bool $allowPlainBadRequest = false');
$m2NoOldPrev = !str_contains($b45Fn, '$e->getPrevious() instanceof Forbidden');
$m2NoLooseBlocked = !str_contains($b45Fn, "'blocked' => \$forbidden || \$badRequest");
$m2StrictBlocked = str_contains($b45Fn, "'blocked' => \$forbidden,");
$m2ChainAndRethrow = (bool) preg_match(
    '/reproExceptionChainHasForbidden\(\$e\)[\s\S]{0,250}!\$forbidden\s*&&\s*!\$allowPlainBadRequest[\s\S]{0,80}throw\s+\$e;/',
    $b45Fn
);
$m2OnlyA1cTrue = (substr_count($b45Fn, 'allowPlainBadRequest: true') === 1)
    && (bool) preg_match('/\$vecA1c\s*=\s*\$runRecordServiceLinkWhere\([\s\S]{0,260}allowPlainBadRequest:\s*true/', $b45Fn);
$m2Ok = ($b45Fn !== '') && $m2Sig && $m2NoOldPrev && $m2NoLooseBlocked && $m2StrictBlocked && $m2ChainAndRethrow && $m2OnlyA1cTrue;

// M3: UploadUrlService regular + Portal scope denials assert exact "No access to Case." + exactClass=true
$m3NoEmptyMsg = !preg_match('/\$regularUploadUrlService->uploadImage\([\s\S]{0,250}\'\'\s*,?\s*\);/', $attFn)
    && !preg_match('/\$portalUploadUrlService->uploadImage\([\s\S]{0,250}\'\'\s*,?\s*\);/', $attFn);
$m3ExactCaseMsg = (substr_count($attFn, '"No access to Case."') + substr_count($attFn, "'No access to Case.'")) >= 2;
$m3ExactClassHelper = str_contains($attHelperFn, 'bool $exactClass = false')
    && str_contains($attHelperFn, '$caught::class');
$m3ExactClassCalls = substr_count($attFn, 'exactClass: true') >= 3;
$m3Ok = ($attFn !== '') && ($attHelperFn !== '') && $m3NoEmptyMsg && $m3ExactCaseMsg && $m3ExactClassHelper && $m3ExactClassCalls;

// M4d: REAL runtime eval proof of extracted reproExceptionChainHasForbidden() + extracted precedence blocks
//      from ImportExportRegressionTest.php, BUG-08, and BUG-12 (zero hand-written duplicate closures!).
$precRtOk = false;
$chainHelperFn = $extractFnTokens($vlbPath, 'reproExceptionChainHasForbidden');
$extractSingleQuoted = static function (string $code, string $pattern): string {
    if (!preg_match($pattern, $code, $m)) { return ''; }
    return str_replace(["\\\\", "\\'"], ["\\", "'"], $m[1]);
};
$b08Regex = $extractSingleQuoted($b08Fn, '/\$domainRejectionPattern\s*=\s*\'((?:\\\\.|[^\'\\\\])*)\'/');
$b12Regex = $extractSingleQuoted($b12Fn, '/\$domainRejectionPattern\s*=\s*\'((?:\\\\.|[^\'\\\\])*)\'/');

// 1. ImportExport: extract verbatim from `$hasForbiddenInChain =` up to `$this->assertTrue(...$isAclDenial`
$ieBlock = '';
if (preg_match('/(\$hasForbiddenInChain\s*=[\s\S]+?)\$this->assertTrue\s*\(\s*\$isAclDenial\b/', $ieFn, $mIeBlk)) {
    $ieBlock = $mIeBlk[1];
}

// 2. BUG-08: extract token-balanced `elseif (...)` condition containing `$innerEx !== null`
$b08Cond = '';
if ($b08Fn !== '') {
    $b08Toks = token_get_all("<?php\n" . $b08Fn);
    $b08Cnt = count($b08Toks);
    for ($ti = 0; $ti < $b08Cnt; $ti++) {
        if (is_array($b08Toks[$ti]) && $b08Toks[$ti][0] === T_ELSEIF) {
            $tj = $ti + 1;
            while ($tj < $b08Cnt && $b08Toks[$tj] !== '(') { $tj++; }
            if ($tj >= $b08Cnt) { continue; }
            $pDepth = 0;
            $condBuf = '';
            for ($tk = $tj; $tk < $b08Cnt; $tk++) {
                $tkText = is_array($b08Toks[$tk]) ? $b08Toks[$tk][1] : $b08Toks[$tk];
                if ($b08Toks[$tk] === '(') {
                    $pDepth++;
                    if ($pDepth > 1) { $condBuf .= $tkText; }
                } elseif ($b08Toks[$tk] === ')') {
                    $pDepth--;
                    if ($pDepth === 0) { break; }
                    $condBuf .= $tkText;
                } else {
                    $condBuf .= $tkText;
                }
            }
            if (str_contains($condBuf, '$innerEx !== null')) {
                $b08Cond = $condBuf;
                break;
            }
        }
    }
}

// 3. BUG-12: extract verbatim from `$delIsDomainRejection =` to `if ($delIsDomainRejection)`
//    and from `$idleIsDomainRejection =` to `if ($idleIsDomainRejection)`
$b12DelBlock = '';
if (preg_match('/(\$delIsDomainRejection\s*=[\s\S]+?)if\s*\(\s*\$delIsDomainRejection\s*\)/', $b12Fn, $mDelBlk)) {
    $b12DelBlock = $mDelBlk[1];
}
$b12IdleBlock = '';
if (preg_match('/(\$idleIsDomainRejection\s*=[\s\S]+?)if\s*\(\s*\$idleIsDomainRejection\s*\)/', $b12Fn, $mIdleBlk)) {
    $b12IdleBlock = $mIdleBlk[1];
}

if (
    $chainHelperFn !== ''
    && $ieBlock !== ''
    && $b08Cond !== ''
    && $b12DelBlock !== ''
    && $b12IdleBlock !== ''
    && $b08Regex !== ''
    && $b12Regex !== ''
) {
    require_once $repoRoot . '/vendor/autoload.php';
    $evalNs = "namespace QaT49Prec;\n"
        . "use Espo\\Core\\Exceptions\\Forbidden;\n"
        . "use RuntimeException;\n"
        . "use Throwable;\n"
        . $chainHelperFn . "\n"
        . "function evalIe(?Throwable \$capturedExportInner, object \$logCaptureHandler, string \$narrowErrMsg): bool {\n"
        . $ieBlock . "\n"
        . "    return (bool) \$isAclDenial;\n"
        . "}\n"
        . "function evalB08(?Throwable \$innerEx, ?Throwable \$loggedEx, string \$rawMsg, string \$domainRejectionPattern): bool {\n"
        . "    return (bool) (" . $b08Cond . ");\n"
        . "}\n"
        . "function evalB12Del(?Throwable \$delInner, ?Throwable \$delLogged, RuntimeException \$delEx, string \$domainRejectionPattern): bool {\n"
        . $b12DelBlock . "\n"
        . "    return (bool) \$delIsDomainRejection;\n"
        . "}\n"
        . "function evalB12Idle(?Throwable \$idleInner, ?Throwable \$idleLogged, RuntimeException \$idleEx, string \$domainRejectionPattern): bool {\n"
        . $b12IdleBlock . "\n"
        . "    return (bool) \$idleIsDomainRejection;\n"
        . "}\n";
    eval($evalNs);

    $fakeNonAclInner = new \RuntimeException('Export permission denied');
    $loggedForb = new \Espo\Core\Exceptions\Forbidden('logged forbidden');
    $wrappedForbSilentInner = new \RuntimeException('outer wrap', 0, new \Espo\Core\Exceptions\ForbiddenSilent());
    $rawMsgMatchesAll = 'Export job error: Export permission denied; User is inactive';
    $exMatchesAll = new \RuntimeException($rawMsgMatchesAll);
    $exGeneric = new \RuntimeException('Cache is disabled');
    $exInactive = new \RuntimeException('Mass action job error: User is inactive');
    $exDisabledNote = new \RuntimeException("Mass action 'update' is disabled for 'Note'");

    $logWithForb = (object) ['captured' => $loggedForb];
    $logNull = (object) ['captured' => null];

    $precRtOk =
        // When non-Forbidden inner is captured, ALL 4 real blocks MUST return false even when logged=Forbidden & msg matches fallback regex!
        (\QaT49Prec\evalIe($fakeNonAclInner, $logWithForb, $rawMsgMatchesAll) === false)
        && (\QaT49Prec\evalB08($fakeNonAclInner, $loggedForb, $rawMsgMatchesAll, $b08Regex) === false)
        && (\QaT49Prec\evalB12Del($fakeNonAclInner, $loggedForb, $exMatchesAll, $b12Regex) === false)
        && (\QaT49Prec\evalB12Idle($fakeNonAclInner, $loggedForb, $exMatchesAll, $b12Regex) === false)
        // When wrapped ForbiddenSilent inner is captured, ALL 4 real blocks MUST return true even with non-matching msg!
        && (\QaT49Prec\evalIe($wrappedForbSilentInner, $logNull, 'opaque error') === true)
        && (\QaT49Prec\evalB08($wrappedForbSilentInner, null, 'opaque error', $b08Regex) === true)
        && (\QaT49Prec\evalB12Del($wrappedForbSilentInner, null, $exGeneric, $b12Regex) === true)
        && (\QaT49Prec\evalB12Idle($wrappedForbSilentInner, null, $exGeneric, $b12Regex) === true)
        // When inner === null & logged === null, matching domain messages return true and non-matching return false!
        && (\QaT49Prec\evalIe(null, $logNull, 'Export job error: OAuth scope denied') === true)
        && (\QaT49Prec\evalIe(null, $logNull, 'Cache is disabled') === false)
        && (\QaT49Prec\evalB08(null, null, 'Export job error: User is inactive', $b08Regex) === true)
        && (\QaT49Prec\evalB08(null, null, 'Cache is disabled', $b08Regex) === false)
        && (\QaT49Prec\evalB12Del(null, null, $exInactive, $b12Regex) === true)
        && (\QaT49Prec\evalB12Del(null, null, $exGeneric, $b12Regex) === false)
        && (\QaT49Prec\evalB12Idle(null, null, $exDisabledNote, $b12Regex) === true)
        && (\QaT49Prec\evalB12Idle(null, null, $exGeneric, $b12Regex) === false);
}

// Extract reproHasFileinfoSupport() truth-table proof + write standalone BUG-51 ext-fileinfo probe script for `php -n`
$fiHelperFn = $extractFnTokens($vlbPath, 'reproHasFileinfoSupport');
$fiHelperRtOk = false;
if ($fiHelperFn !== '') {
    eval('namespace QaT49Fi; ' . $fiHelperFn);
    $fiHelperRtOk = true;
    foreach ([false, true] as $fiExt) {
        foreach ([false, true] as $fiCls) {
            foreach ([false, true] as $fiConst) {
                if (\QaT49Fi\reproHasFileinfoSupport($fiExt, $fiCls, $fiConst) !== ($fiExt && $fiCls && $fiConst)) {
                    $fiHelperRtOk = false;
                }
            }
        }
    }
}
$b51NoFileinfoScript = $tmpDir . '/probe-b51-no-fileinfo.php';
if ($b51Fn !== '' && $fiHelperFn !== '') {
    $stubPrefix = <<<'B51_PREFIX'
<?php
declare(strict_types=1);
namespace Espo\Core {
    class Application {}
    class ApplicationParams {}
}
namespace {
    use Espo\Core\Application;
    use Espo\Core\ApplicationParams;
    const BUG_51_ID = 'BUG-51-upload-url-raw-filename-copy-dompdf-and-varchar-overflow';
    const BUG_SOURCE_FILES = [BUG_51_ID => 'stub-source'];
B51_PREFIX;
    $stubSuffix = <<<'B51_SUFFIX'

    $res = runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow(
        new Application(),
        new ApplicationParams(),
        'admin',
        'pass'
    );
    echo json_encode([
        'fileinfoLoadedInRuntime' => extension_loaded('fileinfo'),
        'status' => $res['status'] ?? null,
        'bugId' => $res['bugId'] ?? null,
        'extFileinfoLoaded' => $res['evidence']['extFileinfoLoaded'] ?? null,
        'finfoClassExists' => $res['evidence']['finfoClassExists'] ?? null,
        'fileinfoConstDefined' => $res['evidence']['fileinfoConstDefined'] ?? null,
    ]);
}
B51_SUFFIX;
    file_put_contents($b51NoFileinfoScript, $stubPrefix . "\n" . $fiHelperFn . "\n" . $b51Fn . "\n" . $stubSuffix);
}

echo json_encode([
    'tokenExtractorRt' => $tokenExtractorRtOk,
    'm2' => $m2Ok,
    'm2Detail' => ['sig' => $m2Sig, 'noPrev' => $m2NoOldPrev, 'noLoose' => $m2NoLooseBlocked, 'strict' => $m2StrictBlocked, 'chain' => $m2ChainAndRethrow, 'a1c' => $m2OnlyA1cTrue],
    'm3' => $m3Ok,
    'm3Detail' => ['noEmpty' => $m3NoEmptyMsg, 'caseMsg' => $m3ExactCaseMsg, 'helper' => $m3ExactClassHelper, 'calls' => $m3ExactClassCalls],
    'precRt' => $precRtOk,
    'fiHelperRt' => $fiHelperRtOk,
    'b51ScriptReady' => is_file($b51NoFileinfoScript),
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative49 = $PSNativeCommandUseErrorActionPreference
        $exit49 = -1
        $exit49Fileinfo = -1
        $raw49Fileinfo = ''
        $phpNUnloadsFileinfo = $false
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw49 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe49 $repoRoot $t49Dir 2>&1) -join "`n").Trim()
            $exit49 = $LASTEXITCODE
            $fiCheck49 = (@(& $toolchain.PhpBin -n -r "echo extension_loaded('fileinfo') ? '1' : '0';" 2>&1) -join "`n").Trim()
            $phpNUnloadsFileinfo = ($LASTEXITCODE -eq 0) -and ($fiCheck49 -eq '0')
            $b51ProbePath49 = Join-Path $t49Dir 'probe-b51-no-fileinfo.php'
            if ($phpNUnloadsFileinfo -and (Test-Path -LiteralPath $b51ProbePath49)) {
                $raw49Fileinfo = (@(& $toolchain.PhpBin -n $b51ProbePath49 2>&1) -join "`n").Trim()
                $exit49Fileinfo = $LASTEXITCODE
            }
            elseif (-not $phpNUnloadsFileinfo) {
                $exit49Fileinfo = 0
            }
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative49 }

        $obj49 = if ($exit49 -eq 0 -and $raw49.Contains('{')) { $raw49.Substring($raw49.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $obj49Fi = if ($phpNUnloadsFileinfo -and $exit49Fileinfo -eq 0 -and $raw49Fileinfo.Contains('{')) { $raw49Fileinfo.Substring($raw49Fileinfo.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $fiHelperOk49 = ($null -ne $obj49) -and [bool]$obj49.fiHelperRt
        if ($phpNUnloadsFileinfo) {
            $b51NoFiRtOk = $fiHelperOk49 `
                -and ($exit49Fileinfo -eq 0) -and ($null -ne $obj49Fi) `
                -and (-not [bool]$obj49Fi.fileinfoLoadedInRuntime) `
                -and ($obj49Fi.status -eq 'ERROR') `
                -and ($obj49Fi.bugId -eq 'BUG-51-upload-url-raw-filename-copy-dompdf-and-varchar-overflow') `
                -and (-not [bool]$obj49Fi.extFileinfoLoaded) `
                -and (-not [bool]$obj49Fi.finfoClassExists) `
                -and (-not [bool]$obj49Fi.fileinfoConstDefined)
        }
        else {
            # Statically compiled ext-fileinfo (--enable-fileinfo on Linux/Docker php:8.4-cli) cannot be unloaded via `php -n`;
            # reproHasFileinfoSupport() 8-case truth table + live guard call in T51 prove the guard deterministically without crashing.
            $b51NoFiRtOk = $fiHelperOk49 -and ($null -ne $obj49) -and [bool]$obj49.b51ScriptReady
        }

        # M4b/M4c: Inspect test-qa-harness.ps1 for $LASTEXITCODE gating in T42/T45/T47 & zero char-scan brace loops in T42/T47/T48
        $harnessSrc49 = Get-Content -LiteralPath $PSCommandPath -Raw -Encoding UTF8
        $idxT42 = $harnessSrc49.IndexOf('# T42 (AUDIT-1815')
        $idxT43 = $harnessSrc49.IndexOf('# T43 (AUDIT-2037A')
        $idxT45 = $harnessSrc49.IndexOf('# T45 (AUDIT-2150A')
        $idxT46 = $harnessSrc49.IndexOf('# T46 (AUDIT-2240A')
        $idxT47 = $harnessSrc49.IndexOf('# T47 (AUDIT-2240B')
        $idxT48 = $harnessSrc49.IndexOf('# T48 (AUDIT-0045B')
        $idxT49 = $harnessSrc49.IndexOf('# T49 (AUDIT-0316A')
        $secT42 = if ($idxT42 -ge 0 -and $idxT43 -gt $idxT42) { $harnessSrc49.Substring($idxT42, $idxT43 - $idxT42) } else { '' }
        $secT45 = if ($idxT45 -ge 0 -and $idxT46 -gt $idxT45) { $harnessSrc49.Substring($idxT45, $idxT46 - $idxT45) } else { '' }
        $secT47 = if ($idxT47 -ge 0 -and $idxT48 -gt $idxT47) { $harnessSrc49.Substring($idxT47, $idxT48 - $idxT47) } else { '' }
        $secT48 = if ($idxT48 -ge 0 -and $idxT49 -gt $idxT48) { $harnessSrc49.Substring($idxT48, $idxT49 - $idxT48) } else { '' }

        $t42ExitGated = ($secT42 -match '\$exit42\s*=\s*\$LASTEXITCODE') -and ($secT42 -match '\$exit42\s*-eq\s*0') -and ($secT42 -match '\$p42Raw\.Contains\(''\{''\)')
        $t45ExitGated = ($secT45 -match '\$exit45\s*=\s*\$LASTEXITCODE') -and ($secT45 -match '\$exit45\s*-eq\s*0')
        $t47ExitGated = ($secT47 -match '\$exit47\s*=\s*\$LASTEXITCODE') -and ($secT47 -match '\$exit47\s*-eq\s*0')
        $noCharScan42 = ($secT42 -notmatch 'for\s*\(\s*\$h?i\s*=\s*\$h?brace') -and ($secT42 -match 'T_CURLY_OPEN')
        $noCharScan47 = ($secT47 -notmatch 'for\s*\(\s*\$i\s*=\s*\$braceStart') -and ($secT47 -match 'T_CURLY_OPEN')
        $noCharScan48 = ($secT48 -notmatch 'for\s*\(\s*\$i\s*=\s*\$braceStart') -and ($secT48 -match 'T_CURLY_OPEN')

        $qaDoc49 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $docs5003Ok = ($qaDoc49 -match 'InjectableFactory') -and ($qaDoc49 -match 'Di\\\*Aware|Aware') `
            -and ($qaDoc49 -match 'ormMetadata\.php') -and ($qaDoc49 -match 'Metadata')

        $fM2 = ($exit49 -eq 0) -and ($null -ne $obj49) -and [bool]$obj49.m2
        $fM3 = ($exit49 -eq 0) -and ($null -ne $obj49) -and [bool]$obj49.m3
        $fM4 = ($exit49 -eq 0) -and ($null -ne $obj49) -and [bool]$obj49.tokenExtractorRt -and [bool]$obj49.precRt `
            -and $b51NoFiRtOk -and $t42ExitGated -and $t45ExitGated -and $t47ExitGated `
            -and $noCharScan42 -and $noCharScan47 -and $noCharScan48
        $ok49 = $fM2 -and $fM3 -and $fM4 -and $docs5003Ok
        Add-HarnessTestResult `
            -Id 'T49-AUDIT-0316A' `
            -Name 'AUDIT-0316A: BUG-45 Forbidden-chain/plain-BadRequest guard, UploadUrlService exact Case/Forbidden::class, T42/45/47 exit-code & token brace extractor, real php -n BUG-51 ext-fileinfo & inner-exception precedence runtime proofs, and 5003cd9314 QA.md pitfalls' `
            -Passed $ok49 `
            -Detail "exit=$exit49/$exit49Fileinfo, m2=$fM2, m3=$fM3, m4=$fM4(tokRt=$($null -ne $obj49 -and $obj49.tokenExtractorRt),precRt=$($null -ne $obj49 -and $obj49.precRt),b51NoFi=$b51NoFiRtOk,ex42=$t42ExitGated,ex45=$t45ExitGated,ex47=$t47ExitGated,nc42=$noCharScan42,nc47=$noCharScan47,nc48=$noCharScan48), docs5003=$docs5003Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t49Dir) { Remove-QaDirectorySafe -Path $t49Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T49-AUDIT-0316A' -Name 'AUDIT-0316A regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T50 (AUDIT-0316B — StrictQualityAuditor0316 H1, H2, M1 on BUG-53):
#   1. H1: BUG-53 covers idle Import\Jobs\RunIdle via system-user cron Application + JobRunner (VA3a/VA3b +
#      VA3a positive control), purges imported Contacts between probes so VA1 cannot contaminate VA3a, and
#      maps Tools/Import/Import.php & Tools/Import/Jobs/RunIdle.php in BUG_SOURCE_FILES & verify-change.ps1.
#   2. H2: BUG-53 VC2a uses emailAddress read=yes, edit=no (unconfounded with General read=no) and checks
#      stripped persistence on fixed builds; VC2b tests authorized 'id' => $secretAccountC->getId() duplicate
#      suppression proving ConvertService::processDuplicateCheck() calls filterCreateInput().
#   3. M1: BUG-53 Vector B checks write-only DB persistence + output redaction on create, PB1 asserts
#      secret email non-leak, PB4/VB4 cover DuplicateWhereBuilders\Name via real Record\Service ->
#      Core\Duplicate\Finder (`recordDefs.Task.duplicateWhereBuilderClassName`), and PB5/VB5 cover
#      Contact updateDuplicateCheck with guaranteed finally metadata restore.
#   4. Docs: docs/QA.md documents BUG-53 RunIdle / Name / updateDuplicateCheck (test count parity checked in T51).
# ---------------------------------------------------------------------------
try {
    $t50Dir = Join-Path $tmpRoot ("qa-harness-t50-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t50Dir -Force | Out-Null
    try {
        $probe50 = Join-Path $t50Dir 'probe-t50.php'
        [System.IO.File]::WriteAllText($probe50, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$vlbPath = $repoRoot . '/scripts/qa/repros/verify-live-bugs.php';
$vlbSrc = (string) file_get_contents($vlbPath);

$extractFnTokens = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            $out .= str_repeat("\n", substr_count($text, "\n"));
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

$b53Fn = $extractFnTokens($vlbSrc, 'runBug53DuplicateCheckAclBypassAndReadNoExfil');
$b53SrcMap = '';
if (preg_match('/BUG_53_ID\s*=>[\s\S]{0,1200}?(?=\r?\n\s*\];|\r?\n\s*BUG_)/', $vlbSrc, $mSrc)) {
    $b53SrcMap = $mSrc[0];
}

// H1: RunIdle via setupSystemUser + JobRunner + anti-contamination purge + BUG_SOURCE_FILES
$h1RunIdle = ($b53Fn !== '')
    && str_contains($b53Fn, 'withIdleMode(true)')
    && str_contains($b53Fn, 'ImportRunIdleJob::class')
    && str_contains($b53Fn, 'setupSystemUser()')
    && str_contains($b53Fn, 'JobRunner::class')
    && str_contains($b53Fn, '$purgeImportedContacts')
    && str_contains($b53Fn, '$va3aControlOk')
    && str_contains($b53Fn, '$va3aBypassed')
    && str_contains($b53Fn, '$va3bBypassed')
    && str_contains($b53Fn, '$va3bPersistedEmail');
$h1SrcMap = str_contains($b53SrcMap, 'Tools/Import/Import.php')
    && str_contains($b53SrcMap, 'Tools/Import/Jobs/RunIdle.php')
    && str_contains($b53SrcMap, 'Classes/DuplicateWhereBuilders/Name.php');

// H2: VC2a unconfounded (read=yes, edit=no) + VC2b authorized 'id' => $secretAccountC->getId()
$h2Vc2a = ($b53Fn !== '')
    && (bool) preg_match("/repro_bug53_actor_c2[\s\S]{0,2000}'emailAddress'\s*=>\s*\(object\)\s*\[\s*Table::ACTION_READ\s*=>\s*Table::LEVEL_YES,\s*Table::ACTION_EDIT\s*=>\s*Table::LEVEL_NO/", $b53Fn)
    && str_contains($b53Fn, '$vc2aStrippedEmails')
    && str_contains($b53Fn, '$vc2aBypassed');
$h2Vc2b = ($b53Fn !== '')
    && (bool) preg_match("/'id'\s*=>\s*\\\$secretAccountC->getId\(\)/", $b53Fn)
    && str_contains($b53Fn, '$vc2bThrewConflict')
    && str_contains($b53Fn, '$vc2bCreatedDistinctId')
    && str_contains($b53Fn, '$vc2bBypassed');

// M1: Vector B write-only DB persistence + output redaction + PB1 email non-leak + Name builder (PB4/VB4) + Contact updateDuplicateCheck (PB5/VB5)
$m1WritePersist = ($b53Fn !== '')
    && str_contains($b53Fn, '$expectedDbValues')
    && str_contains($b53Fn, '$expectedRedactedAttrs')
    && str_contains($b53Fn, '$writePersisted')
    && str_contains($b53Fn, '$outputRedacted');
$m1Pb1NonLeak = ($b53Fn !== '')
    && (bool) preg_match('/\$pb1ControlOk\s*=\s*str_contains\(\$pb1Body,\s*\$targetContactB1a->getId\(\)\)[\s\S]{0,140}!\s*str_contains\(\$pb1Body,\s*\'bug53-secret-b1a@example\.test\'\)/', $b53Fn);
$m1NameBuilder = ($b53Fn !== '')
    && str_contains($b53Fn, "'duplicateWhereBuilderClassName' => DuplicateWhereBuilderName::class")
    && str_contains($b53Fn, '$taskRecordDefsPath')
    && str_contains($b53Fn, '$b3TaskSvc')
    && str_contains($b53Fn, '$pb4ControlOk')
    && str_contains($b53Fn, "\$vb4 = \$runCreateOracleProbe(")
    && !str_contains($b53Fn, '->create(DuplicateWhereBuilderName::class)');
$m1UpdateDup = ($b53Fn !== '')
    && str_contains($b53Fn, "'updateDuplicateCheck' => true")
    && str_contains($b53Fn, 'UpdateParams::create()')
    && str_contains($b53Fn, '$pb5ControlOk')
    && str_contains($b53Fn, '$vb5Bypassed')
    && str_contains($b53Fn, '$vb5WritePersisted')
    && str_contains($b53Fn, '$contactRecordDefsPath')
    && str_contains($b53Fn, '$rootMetadata->clearChanges()')
    && (strpos($b53Fn, '$pb5ControlOk') < strpos($b53Fn, '$vb1a ='));

echo json_encode([
    'h1RunIdle' => $h1RunIdle,
    'h1SrcMap' => $h1SrcMap,
    'h2Vc2a' => $h2Vc2a,
    'h2Vc2b' => $h2Vc2b,
    'm1Write' => $m1WritePersist,
    'm1Pb1' => $m1Pb1NonLeak,
    'm1Name' => $m1NameBuilder,
    'm1Upd' => $m1UpdateDup,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative50 = $PSNativeCommandUseErrorActionPreference
        $exit50 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw50 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe50 $repoRoot 2>&1) -join "`n").Trim()
            $exit50 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative50 }
        $obj50 = if ($exit50 -eq 0 -and $raw50.Contains('{')) { $raw50.Substring($raw50.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $vcPath50 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve50 = Get-AstFunctionDefinition -ScriptPath $vcPath50 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve50) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve50.Extent.Text
        $mapImp50 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/Import/Import.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mapIdle50 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/Import/Jobs/RunIdle.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $vcImportBug53 = (@($mapImp50.AutoDetectedBugIds) -contains 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil') `
            -and (@($mapIdle50.AutoDetectedBugIds) -contains 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil')

        $qaDoc50 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $docs50Ok = ($qaDoc50 -match 'RunIdle') -and ($qaDoc50 -match 'updateDuplicateCheck') -and ($qaDoc50 -match 'DuplicateWhereBuilders\\Name')

        $fH1 = ($exit50 -eq 0) -and ($null -ne $obj50) -and [bool]$obj50.h1RunIdle -and [bool]$obj50.h1SrcMap -and $vcImportBug53
        $fH2 = ($exit50 -eq 0) -and ($null -ne $obj50) -and [bool]$obj50.h2Vc2a -and [bool]$obj50.h2Vc2b
        $fM1 = ($exit50 -eq 0) -and ($null -ne $obj50) -and [bool]$obj50.m1Write -and [bool]$obj50.m1Pb1 -and [bool]$obj50.m1Name -and [bool]$obj50.m1Upd
        $ok50 = $fH1 -and $fH2 -and $fM1 -and $docs50Ok
        Add-HarnessTestResult `
            -Id 'T50-AUDIT-0316B' `
            -Name 'AUDIT-0316B: BUG-53 idle RunIdle system-container oracle (H1), unconfounded ConvertService VC2a/VC2b (H2), Vector B write-only persistence/PB1/Name/updateDuplicateCheck (M1) & real Resolve-VcImpactMapping parity' `
            -Passed $ok50 `
            -Detail "exit=$exit50, h1=$fH1(idle=$($null -ne $obj50 -and $obj50.h1RunIdle),src=$($null -ne $obj50 -and $obj50.h1SrcMap),vc=$vcImportBug53), h2=$fH2(vc2a=$($null -ne $obj50 -and $obj50.h2Vc2a),vc2b=$($null -ne $obj50 -and $obj50.h2Vc2b)), m1=$fM1(wr=$($null -ne $obj50 -and $obj50.m1Write),pb1=$($null -ne $obj50 -and $obj50.m1Pb1),name=$($null -ne $obj50 -and $obj50.m1Name),upd=$($null -ne $obj50 -and $obj50.m1Upd)), docs50=$docs50Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t50Dir) { Remove-QaDirectorySafe -Path $t50Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T50-AUDIT-0316B' -Name 'AUDIT-0316B regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T51 (AUDIT-0617 — StrictQualityAuditor0617B QA-01..QA-05 + BUG-53 cleanup safety):
#   1. QA-01 (HIGH): Pure reproHasFileinfoSupport() predicate in verify-live-bugs.php verified across all
#      8 truth-table combinations via real PHP eval(); T49 probes `php -n` dynamically before running
#      probe-b51-no-fileinfo.php so static `--enable-fileinfo` Linux/Docker PHP never crashes exit 255;
#      docs/QA.md & docs/WINDOWS.md document static vs dynamic ext-fileinfo packaging.
#   2. QA-02 (MEDIUM): BUG-53 Vector C exercises Opportunity across PC, VC1a, VC1b, VC2a, and VC2b via
#      scopes.Opportunity.duplicateCheckFieldList=['leadSource'], and all 3 custom metadata backup/restore
#      blocks guard $existed without unlinking pre-existing files on read failure.
#   3. QA-03 (MEDIUM): Real Resolve-VcImpactMapping invocation confirms Core/Duplicate & DuplicateWhereBuilders
#      map ImportExportRegressionTest.php, Tools/Import maps DuplicateFindTest + AclPermissionRegressionTest,
#      Controllers/DataPrivacy.php queues BUG-52, and AuthUploadAndDataPrivacyRegressionTest verifies direct
#      composite personName ('name') & address ('address') edit=no 403 + authorized erasure persistence.
#   4. QA-04 (MEDIUM): AttachmentAndSettingsSecurityRegressionTest::testAttachmentMultipleDuplicatorChecksActualFieldAclNotHardcodedAttachments
#      declares #[NoTransaction] and wraps Task entityDefs mutation in try/finally cleanup.
#   5. QA-05 (LOW): T50 comment aligns with Record\Service->Finder->DuplicateWhereBuilders\Name and calls
#      Resolve-VcImpactMapping directly; docs/QA.md updated to 51 项 T1..T51.
# ---------------------------------------------------------------------------
try {
    $t51Dir = Join-Path $tmpRoot ("qa-harness-t51-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t51Dir -Force | Out-Null
    try {
        $probe51 = Join-Path $t51Dir 'probe-t51.php'
        [System.IO.File]::WriteAllText($probe51, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$vlbSrc = (string) file_get_contents($repoRoot . '/scripts/qa/repros/verify-live-bugs.php');
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$dpSrc  = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AuthUploadAndDataPrivacyRegressionTest.php');

$extractFnTokens = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            $out .= str_repeat("\n", substr_count($text, "\n"));
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

// QA-01: Extract & eval real reproHasFileinfoSupport() across all 8 boolean combinations + verify BUG-51 calls it
$fiHelperFn = $extractFnTokens($vlbSrc, 'reproHasFileinfoSupport');
$b51Fn = $extractFnTokens($vlbSrc, 'runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow');
$fiTruthTableOk = false;
if ($fiHelperFn !== '') {
    eval('namespace QaT51Fi; ' . $fiHelperFn);
    $allPass = true;
    foreach ([false, true] as $e) {
        foreach ([false, true] as $c) {
            foreach ([false, true] as $d) {
                $expected = $e && $c && $d;
                if (\QaT51Fi\reproHasFileinfoSupport($e, $c, $d) !== $expected) {
                    $allPass = false;
                }
            }
        }
    }
    $fiTruthTableOk = $allPass;
}
$qa01PhpOk = $fiTruthTableOk
    && ($b51Fn !== '')
    && str_contains($b51Fn, 'reproHasFileinfoSupport(');

// QA-02: BUG-53 Opportunity across PC/VC1a/VC1b/VC2a/VC2b + safe metadata backup/restore (never unlink when $existed)
$b53Fn = $extractFnTokens($vlbSrc, 'runBug53DuplicateCheckAclBypassAndReadNoExfil');
$qa02OppConfigured = ($b53Fn !== '')
    && str_contains($b53Fn, "'recordDefs', Opportunity::ENTITY_TYPE")
    && str_contains($b53Fn, "'duplicateWhereBuilderClassName' => DuplicateWhereBuilderGeneral::class")
    && str_contains($b53Fn, 'custom/Espo/Custom/Resources/metadata/recordDefs/Opportunity.json')
    && str_contains($b53Fn, "'scopes', Opportunity::ENTITY_TYPE")
    && str_contains($b53Fn, "'duplicateCheckFieldList' => ['leadSource']")
    && str_contains($b53Fn, 'custom/Espo/Custom/Resources/metadata/scopes/Opportunity.json')
    && str_contains($b53Fn, '$createdOpportunityIds');
$qa02OppProbes = ($b53Fn !== '')
    && str_contains($b53Fn, '$secretOpportunityC')
    && str_contains($b53Fn, '$vc1aOpportunity')
    && str_contains($b53Fn, '$foundOppDup')
    && str_contains($b53Fn, '$vc1bLeakedOppName')
    && str_contains($b53Fn, '$oppLeadSourceNull')
    && str_contains($b53Fn, '$vc2bOpp');
// Safe restore: must NOT have flat `if ($...Existed && is_string($...Bytes)) { ... } elseif (is_file(...)) { unlink(...); }`
$qa02SafeRestore = ($b53Fn !== '')
    && !preg_match('/if\s*\(\s*\$\w+Existed\s*&&\s*is_string\(\$\w+OriginalBytes\)\s*\)\s*\{[^}]*\}\s*elseif\s*\(\s*is_file\(/', $b53Fn)
    && (preg_match_all('/if\s*\(\s*\$\w+Existed\s*&&\s*!is_string\(\$\w+OriginalBytes\)\s*\)\s*\{\s*throw\s+new\s+RuntimeException\(/', $b53Fn) >= 4);

// QA-03 (PHPUnit composite DataPrivacy baseline)
$dpFn = $extractFnTokens($dpSrc, 'testDataPrivacyEraserPersistsClearedPiiAndEnforcesPermissionsAndFieldAcl');
$qa03DpComposite = ($dpFn !== '')
    && str_contains($dpFn, "Field 'name' is forbidden to edit.")
    && str_contains($dpFn, "Field 'address' is forbidden to edit.")
    && str_contains($dpFn, "'fieldList' => ['name', 'address']")
    && str_contains($dpFn, "'firstName'")
    && str_contains($dpFn, "'addressStreet'");

// QA-04: #[NoTransaction] + try/finally cleanup around Task entityDefs custom metadata mutation
$attFn = $extractFnTokens($attSrc, 'testAttachmentMultipleDuplicatorChecksActualFieldAclNotHardcodedAttachments');
$qa04NoTxAttr = (bool) preg_match('/#\[NoTransaction\]\s*(?:\/\*[\s\S]*?\*\/\s*)?public\s+function\s+testAttachmentMultipleDuplicatorChecksActualFieldAclNotHardcodedAttachments\s*\(/', $attSrc);
$qa04TryFinally = ($attFn !== '')
    && str_contains($attFn, 'try {')
    && str_contains($attFn, '} finally {')
    && (bool) preg_match('/finally\s*\{[\s\S]*delete\(\'entityDefs\',\s*Task::ENTITY_TYPE,\s*\[\'fields\.cDocuments\'\]\)[\s\S]*clearCache\(\)/', $attFn);

echo json_encode([
    'qa01Php' => $qa01PhpOk,
    'qa01Truth' => $fiTruthTableOk,
    'qa02OppCfg' => $qa02OppConfigured,
    'qa02OppProbes' => $qa02OppProbes,
    'qa02SafeRestore' => $qa02SafeRestore,
    'qa03DpComp' => $qa03DpComposite,
    'qa04NoTx' => $qa04NoTxAttr,
    'qa04Finally' => $qa04TryFinally,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative51 = $PSNativeCommandUseErrorActionPreference
        $exit51 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw51 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe51 $repoRoot 2>&1) -join "`n").Trim()
            $exit51 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative51 }
        $obj51 = if ($exit51 -eq 0 -and $raw51.Contains('{')) { $raw51.Substring($raw51.IndexOf('{')) | ConvertFrom-Json } else { $null }

        # QA-01: T49 must dynamically check whether `php -n` unloads ext-fileinfo before asserting exit 0 on probe-b51-no-fileinfo.php
        $harnessSrc51 = Get-Content -LiteralPath $PSCommandPath -Raw -Encoding UTF8
        $idxT49_51 = $harnessSrc51.IndexOf('# T49 (AUDIT-0316A')
        $idxT50_51 = $harnessSrc51.IndexOf('# T50 (AUDIT-0316B')
        $idxT51_51 = $harnessSrc51.IndexOf('# T51 (AUDIT-0617')
        $secT49_51 = if ($idxT49_51 -ge 0 -and $idxT50_51 -gt $idxT49_51) { $harnessSrc51.Substring($idxT49_51, $idxT50_51 - $idxT49_51) } else { '' }
        $secT50_51 = if ($idxT50_51 -ge 0 -and $idxT51_51 -gt $idxT50_51) { $harnessSrc51.Substring($idxT50_51, $idxT51_51 - $idxT50_51) } else { '' }
        $qa01T49StaticSafe = ($secT49_51 -match "extension_loaded\('fileinfo'\)") -and ($secT49_51 -match 'reproHasFileinfoSupport') -and ($secT49_51 -match '\$phpNUnloadsFileinfo')

        $qaDoc51 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc51 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $qa01Docs = ($qaDoc51 -match '--enable-fileinfo') -and ($winDoc51 -match '--enable-fileinfo')

        # QA-03: Real Resolve-VcImpactMapping calls (zero raw regex over verify-change.ps1)
        $vcPath51 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve51 = Get-AstFunctionDefinition -ScriptPath $vcPath51 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve51) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve51.Extent.Text

        $mapFinder51 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Duplicate/Finder.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mapName51   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/DuplicateWhereBuilders/Name.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mapImport51 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/Import/Import.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mapIdle51   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/Import/Jobs/RunIdle.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mapDpCtrl51 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Controllers/DataPrivacy.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot

        $hasMappedFile51 = {
            param($mapObj, [string]$suffix)
            @($mapObj.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0
        }
        $hasNoFallback51 = {
            param($mapObj)
            @($mapObj.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0
        }

        $qa03VcOk = (& $hasNoFallback51 $mapFinder51) `
            -and (& $hasMappedFile51 $mapFinder51 'QaRegression/ImportExportRegressionTest.php') `
            -and (@($mapFinder51.AutoDetectedBugIds) -contains 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil') `
            -and (& $hasNoFallback51 $mapName51) `
            -and (& $hasMappedFile51 $mapName51 'QaRegression/ImportExportRegressionTest.php') `
            -and (@($mapName51.AutoDetectedBugIds) -contains 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil') `
            -and (& $hasNoFallback51 $mapImport51) `
            -and (& $hasMappedFile51 $mapImport51 'Record/DuplicateFindTest.php') `
            -and (& $hasMappedFile51 $mapImport51 'QaRegression/AclPermissionRegressionTest.php') `
            -and (@($mapImport51.AutoDetectedBugIds) -contains 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil') `
            -and (& $hasNoFallback51 $mapIdle51) `
            -and (& $hasMappedFile51 $mapIdle51 'Record/DuplicateFindTest.php') `
            -and (& $hasMappedFile51 $mapIdle51 'QaRegression/AclPermissionRegressionTest.php') `
            -and (@($mapIdle51.AutoDetectedBugIds) -contains 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil') `
            -and (& $hasNoFallback51 $mapDpCtrl51) `
            -and (@($mapDpCtrl51.AutoDetectedBugIds) -contains 'BUG-52-dataprivacy-erasor-composite-field-edit-acl-bypass') `
            -and (& $hasMappedFile51 $mapDpCtrl51 'QaRegression/AuthUploadAndDataPrivacyRegressionTest.php')

        # QA-05: T50 comment fixed + T50 invokes Resolve-VcImpactMapping directly (52-check parity checked in T52)
        $qa05Ok = (-not ($secT50_51 -match 'DuplicateWhereBuilders\\Name via InjectableFactory')) `
            -and ($secT50_51 -match 'Resolve-VcImpactMapping') `
            -and (-not ($secT50_51 -match '\$vcSrc50\s*-match'))

        $fQa01 = ($exit51 -eq 0) -and ($null -ne $obj51) -and [bool]$obj51.qa01Php -and $qa01T49StaticSafe -and $qa01Docs
        $fQa02 = ($exit51 -eq 0) -and ($null -ne $obj51) -and [bool]$obj51.qa02OppCfg -and [bool]$obj51.qa02OppProbes -and [bool]$obj51.qa02SafeRestore
        $fQa03 = ($exit51 -eq 0) -and ($null -ne $obj51) -and [bool]$obj51.qa03DpComp -and $qa03VcOk
        $fQa04 = ($exit51 -eq 0) -and ($null -ne $obj51) -and [bool]$obj51.qa04NoTx -and [bool]$obj51.qa04Finally
        $ok51 = $fQa01 -and $fQa02 -and $fQa03 -and $fQa04 -and $qa05Ok
        Add-HarnessTestResult `
            -Id 'T51-AUDIT-0617' `
            -Name 'AUDIT-0617: static ext-fileinfo safe T49+reproHasFileinfoSupport (QA-01), BUG-53 Opportunity & safe restore (QA-02), Duplicate/Import/DataPrivacy impact & composite ACL (QA-03), Task #[NoTransaction]+finally (QA-04) & T50 real Resolve-VcImpactMapping (QA-05)' `
            -Passed $ok51 `
            -Detail "exit=$exit51, qa01=$fQa01(php=$($null -ne $obj51 -and $obj51.qa01Php),t49=$qa01T49StaticSafe,docs=$qa01Docs), qa02=$fQa02(cfg=$($null -ne $obj51 -and $obj51.qa02OppCfg),probes=$($null -ne $obj51 -and $obj51.qa02OppProbes),safe=$($null -ne $obj51 -and $obj51.qa02SafeRestore)), qa03=$fQa03(vc=$qa03VcOk,dp=$($null -ne $obj51 -and $obj51.qa03DpComp)), qa04=$fQa04(noTx=$($null -ne $obj51 -and $obj51.qa04NoTx),fin=$($null -ne $obj51 -and $obj51.qa04Finally)), qa05=$qa05Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t51Dir) { Remove-QaDirectorySafe -Path $t51Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T51-AUDIT-0617' -Name 'AUDIT-0617 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T52 (AUDIT-0717 — StrictQualityAuditor0717 NQA-02..NQA-05 + 519c706744 QA.md pitfalls):
#   1. NQA-02 (HIGH): Real Resolve-VcImpactMapping maps Role/PortalRole BeforeDelete, entities, and
#      recordDefs to CascadeDeleteRegressionTest.php (fallback=0), and Core/HttpClient + UrlCheck/HostCheck
#      to AttachmentAndSettingsSecurityRegressionTest.php (fallback=0).
#   2. NQA-03 (HIGH): AttachmentAndSettingsSecurityRegressionTest exercises REAL Espo\Core\HttpClient\Client::send(),
#      internalHostRestriction, 2-step DNS-rebinding getCurlResolve()/validateCurlResolveNotInternal(), and real
#      Guzzle RedirectMiddleware without overriding Client::send().
#   3. NQA-04 (MEDIUM): Assert-QaEnvironmentPreflight supports -RequireVendor $true (real runtime proof against
#      stubbed check-env.ps1 returning vendor=WARN throws before DB start; -RequireVendor $false allows
#      run-regression.ps1), all 4 non-installing entrypoints pass -RequireVendor $true, and QA.md/WINDOWS.md
#      document clean-checkout vendor/ prerequisite.
#   4. NQA-05 (MEDIUM): StreamPortalAndEmailFolderRegressionTest covers AclPortal\Attachment\AccessChecker
#      checkEntityReadNoteParent() across Note.isInternal, TARGET_PORTALS, TARGET_USERS, cross-tenant Case & stream=no.
#   5. Docs: docs/QA.md updated to 52 项 T1..T52 and synced with 519c706744 createUser() & BaseMapper multi-word pitfalls.
# ---------------------------------------------------------------------------
try {
    $t52Dir = Join-Path $tmpRoot ("qa-harness-t52-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t52Dir -Force | Out-Null
    try {
        # NQA-02: Real Resolve-VcImpactMapping verification
        $vcPath52 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve52 = Get-AstFunctionDefinition -ScriptPath $vcPath52 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve52) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve52.Extent.Text

        $hasMapped52 = {
            param($m, [string]$suffix)
            @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0
        }
        $noFb52 = {
            param($m)
            @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0
        }

        $mRoleHook52   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/RecordHooks/Role/BeforeDelete.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mRoleEnt52    = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Entities/Role.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mPRoleHook52  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/RecordHooks/PortalRole/BeforeDelete.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mRoleMeta52   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Resources/metadata/recordDefs/Role.json') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mHttpCli52    = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/HttpClient/Client.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mUrlChk52     = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Utils/Security/UrlCheck.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot

        $nqa02Ok = (& $noFb52 $mRoleHook52) -and (& $hasMapped52 $mRoleHook52 'QaRegression/CascadeDeleteRegressionTest.php') `
            -and (& $noFb52 $mRoleEnt52) -and (& $hasMapped52 $mRoleEnt52 'QaRegression/CascadeDeleteRegressionTest.php') `
            -and (& $noFb52 $mPRoleHook52) -and (& $hasMapped52 $mPRoleHook52 'QaRegression/CascadeDeleteRegressionTest.php') `
            -and (& $noFb52 $mRoleMeta52) -and (& $hasMapped52 $mRoleMeta52 'QaRegression/CascadeDeleteRegressionTest.php') `
            -and (& $noFb52 $mHttpCli52) -and (& $hasMapped52 $mHttpCli52 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') `
            -and (& $noFb52 $mUrlChk52) -and (& $hasMapped52 $mUrlChk52 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php')

        # NQA-03 & NQA-05: Token-aware PHP method extraction
        $probe52 = Join-Path $t52Dir 'probe-t52.php'
        [System.IO.File]::WriteAllText($probe52, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$strSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php');

$extractFnTokens = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            $out .= str_repeat("\n", substr_count($text, "\n"));
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

$httpFn = $extractFnTokens($attSrc, 'testHttpClientRealSendEnforcesInternalHostRestrictionCurlResolveAndNoRedirects');
$nqa03Ok = ($httpFn !== '')
    && !str_contains($httpFn, 'extends HttpClientInstance')
    && str_contains($httpFn, 'NotAllowedInternalHost')
    && str_contains($httpFn, 'validateCurlResolveNotInternal')
    && str_contains($httpFn, 'getHostIpAddresses')
    && str_contains($httpFn, '->send(')
    && str_contains($httpFn, '127.0.0.1')
    && str_contains($httpFn, '169.254.169.254');

$portalAttFn = $extractFnTokens($strSrc, 'testPortalNoteAttachmentAccessEnforcesInternalFlagPortalsUsersAndCrossTenantAcl');
$nqa05Ok = ($portalAttFn !== '')
    && (str_contains($portalAttFn, 'Attachment::ENTITY_TYPE') || str_contains($portalAttFn, 'Attachment::class'))
    && str_contains($portalAttFn, "'isInternal'")
    && str_contains($portalAttFn, 'Note::TARGET_PORTALS')
    && str_contains($portalAttFn, 'Note::TARGET_USERS')
    && str_contains($portalAttFn, 'checkEntityRead')
    && str_contains($portalAttFn, 'assertForbiddenThrown');

echo json_encode([
    'nqa03' => $nqa03Ok,
    'nqa05' => $nqa05Ok,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative52 = $PSNativeCommandUseErrorActionPreference
        $exit52 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw52 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe52 $repoRoot 2>&1) -join "`n").Trim()
            $exit52 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative52 }
        $obj52 = if ($exit52 -eq 0 -and $raw52.Contains('{')) { $raw52.Substring($raw52.IndexOf('{')) | ConvertFrom-Json } else { $null }

        # NQA-04: Real runtime execution of Assert-QaEnvironmentPreflight against stubbed check-env.ps1 returning vendor=WARN
        $stubCheckEnv52 = Join-Path $t52Dir 'check-env.ps1'
        [System.IO.File]::WriteAllText($stubCheckEnv52, @'
param([switch]$Json, [switch]$CheckLiveDb, [string[]]$RequiredDbNames = @(), [string]$DbHost = '', [int]$DbPort = 3307, [string]$DbUser = '', [string]$DbPassword = '', [int]$HttpPort = 8081, [string]$PhpBin = '', [string]$ComposerBin = '', [string]$MariaDbBinDir = '')
Write-Output '{"ok":true,"php":{"version":"8.4.28"},"checks":[{"category":"php","name":"PHP Version","status":"PASS","value":"8.4.28","remediation":""},{"category":"composer","name":"Composer Dependencies (vendor)","status":"WARN","value":"vendor/autoload.php missing","remediation":"Run composer install"}]}'
exit 0
'@, [System.Text.UTF8Encoding]::new($false))

        $nqa04AllowsWhenFalse = $false
        $nqa04BlocksWhenTrue = $false
        $hasRequireVendorParam52 = (Get-Command Assert-QaEnvironmentPreflight).Parameters.ContainsKey('RequireVendor')
        if ($hasRequireVendorParam52) {
            try {
                $resFalse52 = Assert-QaEnvironmentPreflight -ScriptDir $t52Dir -NeedsDb $false -RequireComposer $false -RequireVendor $false
                $nqa04AllowsWhenFalse = ($null -ne $resFalse52)
            }
            catch { $nqa04AllowsWhenFalse = $false }
            try {
                $null = Assert-QaEnvironmentPreflight -ScriptDir $t52Dir -NeedsDb $false -RequireComposer $false -RequireVendor $true
                $nqa04BlocksWhenTrue = $false
            }
            catch {
                $nqa04BlocksWhenTrue = ($_.Exception.Message -match 'Composer Dependencies \(vendor\)') -and ($_.Exception.Message -match 'composer install')
            }
        }

        $nqa04Wired4 = $true
        foreach ($ep52 in @('http-smoke.ps1', 'verify-change.ps1', 'verify-repro.ps1', 'run-live-repros.ps1')) {
            $epSrc52 = Get-Content -LiteralPath (Join-Path $PSScriptRoot $ep52) -Raw -Encoding UTF8
            if (-not ($epSrc52 -match 'Assert-QaEnvironmentPreflight[\s\S]{0,600}-RequireVendor\s+\$true')) {
                $nqa04Wired4 = $false
            }
        }
        $qaDoc52 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc52 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $nqa04Docs = ($qaDoc52 -match '-RequireVendor') -and ($winDoc52 -match 'composer install') -and ($winDoc52 -match 'http-smoke\.ps1[\s\S]{0,160}vendor/')
        $nqa04Ok = $hasRequireVendorParam52 -and $nqa04AllowsWhenFalse -and $nqa04BlocksWhenTrue -and $nqa04Wired4 -and $nqa04Docs

        # Docs: 519c706744 pitfalls synced to docs/QA.md (53-check parity checked in T36 & T53)
        $docs519cOk = ($qaDoc52 -match 'createUser\(') -and ($qaDoc52 -match 'isFetched\(\)') `
            -and ($qaDoc52 -match 'addFromAliasToSelectQuery')

        $fNqa03 = ($exit52 -eq 0) -and ($null -ne $obj52) -and [bool]$obj52.nqa03
        $fNqa05 = ($exit52 -eq 0) -and ($null -ne $obj52) -and [bool]$obj52.nqa05
        $ok52 = $nqa02Ok -and $fNqa03 -and $nqa04Ok -and $fNqa05 -and $docs519cOk
        Add-HarnessTestResult `
            -Id 'T52-AUDIT-0717' `
            -Name 'AUDIT-0717: Role/HttpClient/UrlCheck impact (NQA-02), real HttpClient::send+UrlCheck SSRF/redirect/rebind (NQA-03), -RequireVendor preflight gate+docs (NQA-04), Portal Note-Attachment ACL (NQA-05) & 519c706744 QA.md sync' `
            -Passed $ok52 `
            -Detail "exit=$exit52, nqa02=$nqa02Ok, nqa03=$fNqa03, nqa04=$nqa04Ok(param=$hasRequireVendorParam52,f=$nqa04AllowsWhenFalse,t=$nqa04BlocksWhenTrue,w4=$nqa04Wired4,docs=$nqa04Docs), nqa05=$fNqa05, docs519c=$docs519cOk"
    }
    finally {
        if (Test-Path -LiteralPath $t52Dir) { Remove-QaDirectorySafe -Path $t52Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T52-AUDIT-0717' -Name 'AUDIT-0717 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T53 (AUDIT-0817 — Strict QA Quality Auditor QA08-01..QA08-04):
#   1. QA08-01 (HIGH): Real Resolve-VcImpactMapping maps Classes/AclPortal/Attachment/AccessChecker.php
#      and generic Classes/AclPortal/ files to StreamPortalAndEmailFolderRegressionTest.php (fallback=0).
#   2. QA08-02 & QA08-04 (HIGH + MEDIUM): Executable PHP behavioral probe (zero MariaDB) drives REAL
#      Espo\Core\HttpClient\Client::send() against an ephemeral local loopback php -S server with
#      InternalHostRestriction(restrict: true, allowed: ["127.0.0.1:<port>"]) across 200 OK,
#      Redirect(allow: false)->302, Redirect(allow: true)->200, TooManyRedirectsException, SSRF redirect
#      NotAllowedInternalHost, and ConnectException(Timeout); AND AttachmentAndSettingsSecurityRegressionTest
#      uses zero ReflectionMethod/MockHandler/GuzzleClient transport bypasses.
#   3. QA08-03 (MEDIUM): StreamPortalAndEmailFolderRegressionTest Portal Note-Attachment ACL test persists
#      real contents via setContents(), verifies real GetFile::process() downloads, and covers
#      isInternal=true on TARGET_PORTALS & TARGET_USERS, Note::TARGET_ALL, and relatedType/relatedId fallback.
# ---------------------------------------------------------------------------
try {
    $t53Dir = Join-Path $tmpRoot ("qa-harness-t53-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t53Dir -Force | Out-Null
    try {
        # QA08-01: Real Resolve-VcImpactMapping checks
        $vcPath53 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve53 = Get-AstFunctionDefinition -ScriptPath $vcPath53 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve53) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve53.Extent.Text

        $hasMapped53 = {
            param($m, [string]$suffix)
            @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0
        }
        $noFb53 = {
            param($m)
            @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0
        }

        $mAclPortalAtt53 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/AclPortal/Attachment/AccessChecker.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mAclPortalGen53 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/AclPortal/CaseObj/AccessChecker.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot

        $qa0801Ok = (& $noFb53 $mAclPortalAtt53) `
            -and (& $hasMapped53 $mAclPortalAtt53 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') `
            -and (& $hasMapped53 $mAclPortalAtt53 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') `
            -and (& $noFb53 $mAclPortalGen53) `
            -and (& $hasMapped53 $mAclPortalGen53 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') `
            -and (& $hasMapped53 $mAclPortalGen53 'QaRegression/AclPermissionRegressionTest.php')

        # QA08-02, QA08-03 & QA08-04: Real executable HttpClient::send() behavioral probe + AST/token structural checks
        $probe53 = Join-Path $t53Dir 'probe-t53.php'
        [System.IO.File]::WriteAllText($probe53, @'
<?php
declare(strict_types=1);

$repoRoot = $argv[1];
require $repoRoot . '/vendor/autoload.php';

use Espo\Core\HttpClient\Client as HttpClientInstance;
use Espo\Core\HttpClient\ConnectErrorReason;
use Espo\Core\HttpClient\Exceptions\ConnectException as HttpClientConnectException;
use Espo\Core\HttpClient\Exceptions\NotAllowedInternalHost;
use Espo\Core\HttpClient\Exceptions\TooManyRedirectsException;
use Espo\Core\HttpClient\Options as HttpClientOptions;
use Espo\Core\HttpClient\Options\InternalHostRestriction;
use Espo\Core\HttpClient\Options\Redirect as HttpClientRedirect;
use Espo\Core\HttpClient\Protocol as HttpClientProtocol;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use GuzzleHttp\Psr7\Request as GuzzlePsr7Request;
use Symfony\Component\Process\Process;

$prevNoProxy = getenv('NO_PROXY');
$prevNoProxyLower = getenv('no_proxy');
$routerFile = null;
$server = null;

$rt200 = false;
$rtNoRedir = false;
$rtFollowRedir = false;
$rtTooMany = false;
$rtSsrfRedir = false;
$rtTimeout = false;
$rtDirectSsrf = false;

try {
    putenv('NO_PROXY=127.0.0.1,localhost');
    putenv('no_proxy=127.0.0.1,localhost');

    $reservePort = static function (): int {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($sock)) {
            throw new RuntimeException("Could not reserve loopback port: {$errstr}");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if (!is_string($name) || !str_contains($name, ':')) {
            throw new RuntimeException('Could not parse reserved loopback port.');
        }
        return (int) substr($name, strrpos($name, ':') + 1);
    };

    $port = 0;
    $blockedPort = 0;
    $ready = false;
    $lastStartErr = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $attemptErr = '';
        $probeToken = bin2hex(random_bytes(8));
        $port = $reservePort();
        $blockedPort = $reservePort();
        $guardTries = 0;
        while ($blockedPort === $port && $guardTries < 5) {
            $blockedPort = $reservePort();
            $guardTries++;
        }

        if ($routerFile !== null && is_file($routerFile)) {
            @unlink($routerFile);
        }
        $routerFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa-t53-http-router-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($routerFile, <<<PHP
<?php
\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (\$path === '/__qa_health') {
    http_response_code(200);
    header('Content-Type: text/plain');
    echo 'QA_HEALTH_{$probeToken}';
    return true;
}
if (\$path === '/ok') {
    http_response_code(200);
    header('Content-Type: text/plain');
    echo 'QA_T53_REAL_HTTP_OK';
    return true;
}
if (\$path === '/redirect-ok') {
    http_response_code(302);
    header('Location: http://127.0.0.1:{$port}/ok');
    return true;
}
if (\$path === '/redirect-loop') {
    http_response_code(302);
    header('Location: http://127.0.0.1:{$port}/redirect-loop');
    return true;
}
if (\$path === '/redirect-ssrf') {
    http_response_code(302);
    header('Location: http://127.0.0.1:{$blockedPort}/secret');
    return true;
}
if (\$path === '/slow') {
    usleep(1_700_000);
    http_response_code(200);
    echo 'LATE';
    return true;
}
http_response_code(404);
echo 'NOT_FOUND';
return true;
PHP);

        $server = new Process([
            PHP_BINARY,
            '-d', 'opcache.enable=0',
            '-d', 'opcache.restrict_api=',
            '-S', "127.0.0.1:{$port}",
            $routerFile,
        ]);
        $server->setTimeout(null);
        $server->start();

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            if (!$server->isRunning()) {
                $attemptErr = sprintf(
                    'attempt %d exited early on 127.0.0.1:%d (code=%s, stderr=%s, stdout=%s)',
                    $attempt,
                    $port,
                    (string) ($server->getExitCode() ?? 'null'),
                    trim($server->getErrorOutput()),
                    trim($server->getOutput()),
                );
                break;
            }
            $probeSock = @fsockopen('127.0.0.1', $port, $eNo, $eStr, 0.2);
            if (is_resource($probeSock)) {
                stream_set_timeout($probeSock, 0, 300_000);
                @fwrite($probeSock, "GET /__qa_health HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                $probeResp = (string) @stream_get_contents($probeSock);
                fclose($probeSock);
                if (str_contains($probeResp, "QA_HEALTH_{$probeToken}") && $server->isRunning()) {
                    $ready = true;
                    break;
                }
            }
            usleep(50_000);
        }

        if ($ready) {
            break;
        }
        $lastStartErr = $attemptErr !== ''
            ? $attemptErr
            : "attempt {$attempt} timed out waiting for verified /__qa_health on 127.0.0.1:{$port}";
        $server->stop(1);
    }
    if (!$ready) {
        throw new RuntimeException("Loopback php -S did not start after 3 attempts: {$lastStartErr}");
    }

    $urlCheck = new UrlCheck(new HostCheck());
    $allowed = ["127.0.0.1:{$port}"];

    // Direct SSRF without allowlist
    $strictClient = new HttpClientInstance(
        new HttpClientOptions(
            protocols: [HttpClientProtocol::http, HttpClientProtocol::https],
            redirect: new HttpClientRedirect(allow: false),
            internalHostRestriction: new InternalHostRestriction(restrict: true),
        ),
        $urlCheck,
    );
    try {
        $strictClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/ok"));
    } catch (NotAllowedInternalHost) {
        $rtDirectSsrf = true;
    }

    // Allowed loopback: 200 OK + Redirect(allow: false) returns 302
    $noRedirClient = new HttpClientInstance(
        new HttpClientOptions(
            protocols: [HttpClientProtocol::http],
            redirect: new HttpClientRedirect(allow: false),
            timeout: 5,
            connectTimeout: 3,
            internalHostRestriction: new InternalHostRestriction(restrict: true, allowed: $allowed),
        ),
        $urlCheck,
    );
    $r200 = $noRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/ok"));
    $rt200 = ($r200->getStatusCode() === 200) && ((string) $r200->getBody() === 'QA_T53_REAL_HTTP_OK');

    $r302 = $noRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-ok"));
    $rtNoRedir = ($r302->getStatusCode() === 302) && ($r302->getHeaderLine('Location') === "http://127.0.0.1:{$port}/ok");

    // Allowed loopback: Redirect(allow: true, maxNumber: 1) -> follow to 200, TooManyRedirectsException on loop, NotAllowedInternalHost on SSRF redirect
    $redirClient = new HttpClientInstance(
        new HttpClientOptions(
            protocols: [HttpClientProtocol::http],
            redirect: new HttpClientRedirect(allow: true, protocols: [HttpClientProtocol::http], maxNumber: 1),
            timeout: 5,
            connectTimeout: 3,
            internalHostRestriction: new InternalHostRestriction(restrict: true, allowed: $allowed),
        ),
        $urlCheck,
    );
    $rFollowed = $redirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-ok"));
    $rtFollowRedir = ($rFollowed->getStatusCode() === 200) && ((string) $rFollowed->getBody() === 'QA_T53_REAL_HTTP_OK');

    try {
        $redirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-loop"));
    } catch (TooManyRedirectsException) {
        $rtTooMany = true;
    }

    try {
        $redirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-ssrf"));
    } catch (NotAllowedInternalHost) {
        $rtSsrfRedir = true;
    }

    // Timeout -> ConnectException(ConnectErrorReason::Timeout) (run LAST before stopping php -S)
    $timeoutClient = new HttpClientInstance(
        new HttpClientOptions(
            protocols: [HttpClientProtocol::http],
            redirect: new HttpClientRedirect(allow: false),
            timeout: 1,
            connectTimeout: 1,
            internalHostRestriction: new InternalHostRestriction(restrict: true, allowed: $allowed),
        ),
        $urlCheck,
    );
    try {
        $timeoutClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/slow"));
    } catch (HttpClientConnectException $e) {
        $rtTimeout = ($e->getReason() === ConnectErrorReason::Timeout);
    }
} finally {
    if ($server !== null) {
        $server->stop(1);
    }
    if ($routerFile !== null && is_file($routerFile)) {
        @unlink($routerFile);
    }
    if (function_exists('putenv')) {
        putenv($prevNoProxy === false ? 'NO_PROXY' : "NO_PROXY={$prevNoProxy}");
        putenv($prevNoProxyLower === false ? 'no_proxy' : "no_proxy={$prevNoProxyLower}");
    }
}

$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$strSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php');

$extractFnTokens = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false;
    $startedBody = false;
    $depth = 0;
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) {
                        $j++;
                        continue;
                    }
                    if ($nt === '&') {
                        $j++;
                        continue;
                    }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) {
                        $inFn = true;
                    }
                    break;
                }
            }
            if ($inFn) {
                $out .= $text;
            }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            $out .= str_repeat("\n", substr_count($text, "\n"));
            continue;
        }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            $startedBody = true;
        } elseif ($tok === '}') {
            $depth--;
            if ($startedBody && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
};

$httpFn = $extractFnTokens($attSrc, 'testHttpClientRealSendEnforcesInternalHostRestrictionCurlResolveAndNoRedirects');
$qa0802StructOk = ($httpFn !== '')
    && !preg_match('/(?:GuzzleHttp\\\\Client|GuzzleClient|MockHandler|Reflection(?:Method|Function|Object|Class))/', $httpFn)
    && str_contains($httpFn, 'TooManyRedirectsException')
    && str_contains($httpFn, 'ConnectErrorReason::Timeout')
    && str_contains($httpFn, 'NotAllowedInternalHost')
    && str_contains($httpFn, 'InternalHostRestriction')
    && str_contains($httpFn, '->send(');

$portalFn = $extractFnTokens($strSrc, 'testPortalNoteAttachmentAccessEnforcesInternalFlagPortalsUsersAndCrossTenantAcl');
$qa0803StructOk = ($portalFn !== '')
    && str_contains($portalFn, 'setContents(')
    && str_contains($portalFn, 'GetFile::class')
    && str_contains($portalFn, 'Note::TARGET_ALL')
    && str_contains($portalFn, "'relatedType'")
    && str_contains($portalFn, "'relatedId'")
    && (bool) preg_match("/Note::TARGET_PORTALS[^;]{0,300}'isInternal'\s*=>\s*true/", $portalFn)
    && (bool) preg_match("/Note::TARGET_USERS[^;]{0,300}'isInternal'\s*=>\s*true/", $portalFn);

echo json_encode([
    'rtDirectSsrf' => $rtDirectSsrf,
    'rt200' => $rt200,
    'rtNoRedir' => $rtNoRedir,
    'rtFollowRedir' => $rtFollowRedir,
    'rtTooMany' => $rtTooMany,
    'rtSsrfRedir' => $rtSsrfRedir,
    'rtTimeout' => $rtTimeout,
    'qa0802Struct' => $qa0802StructOk,
    'qa0803Struct' => $qa0803StructOk,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative53 = $PSNativeCommandUseErrorActionPreference
        $exit53 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw53 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe53 $repoRoot 2>&1) -join "`n").Trim()
            $exit53 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative53 }
        $obj53 = if ($exit53 -eq 0 -and $raw53.Contains('{')) { $raw53.Substring($raw53.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $rtAllOk53 = ($exit53 -eq 0) -and ($null -ne $obj53) `
            -and [bool]$obj53.rtDirectSsrf -and [bool]$obj53.rt200 -and [bool]$obj53.rtNoRedir `
            -and [bool]$obj53.rtFollowRedir -and [bool]$obj53.rtTooMany -and [bool]$obj53.rtSsrfRedir -and [bool]$obj53.rtTimeout
        $qa0802Ok = $rtAllOk53 -and [bool]$obj53.qa0802Struct
        $qa0803Ok = ($exit53 -eq 0) -and ($null -ne $obj53) -and [bool]$obj53.qa0803Struct

        $ok53 = $qa0801Ok -and $qa0802Ok -and $qa0803Ok
        Add-HarnessTestResult `
            -Id 'T53-AUDIT-0817' `
            -Name 'AUDIT-0817: AclPortal/Attachment->StreamPortal mapping (QA08-01), real loopback HttpClient::send()+exceptions with zero Reflection/MockHandler (QA08-02/04) & Portal Note-Attachment GetFile/isInternal+TARGET_PORTALS+USERS/TARGET_ALL/relatedType (QA08-03)' `
            -Passed $ok53 `
            -Detail "exit=$exit53, qa0801=$qa0801Ok, qa0802=$qa0802Ok(rt=$rtAllOk53,struct=$($null -ne $obj53 -and $obj53.qa0802Struct)), qa0803=$qa0803Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t53Dir) { Remove-QaDirectorySafe -Path $t53Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T53-AUDIT-0817' -Name 'AUDIT-0817 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T54 (WAVE-C1 + AUDIT-0918 — OrmSelectAndAliasRegressionTest + Settings/Pdf/Event/Notification baselines +
#      verify-change.ps1 precision + check-env loopback socket probe + block-scoped finally & non-happy-path):
#   1. Q09-01: Real Resolve-VcImpactMapping maps multi-word/Select(Where|Order|Applier|SelectBuilder)/(Core/)?ORM/QueryComposer/
#      CategoryTree -> OrmSelectAndAliasRegressionTest.php, Core/Repositories/Event.php -> Event/ & ReminderTest & TimezoneDateFilter,
#      Core/Field/DateTime(Optional).php -> Core/Field/ & Event/ & TimezoneDateFilter, Currency/CurrencyRate/DatabasePopulator ->
#      BUG-43 + OrmSelectAndAlias, Tools/Currency/SyncManager -> Settings + AttachmentAndSettingsSecurity, real existing
#      FieldValidators/Settings/AuthIpAddressWhitelist/Valid.php & Settings.json -> Settings & FieldValidation & AttachmentAndSettingsSecurity,
#      Formula PdfGroup -> Tools/Pdf & AttachmentAndSettingsSecurity, Tools/Notification/ -> Acl & StreamPortal,
#      Modules/Crm/Tools/Reminder/ -> Core/FieldProcessing/ReminderTest.php & Event/ (while preserving Modules\Crm for TargetRef branch-only discovery).
#   2. Q09-02: Real runtime check-env.php negative test with disable_functions=stream_socket_server,fsockopen returns ok=false
#      and a FAIL check citing stream_socket_server & fsockopen; docs/QA.md & docs/WINDOWS.md document stream_socket_server,
#      stream_socket_get_name, fsockopen, and NO_PROXY.
#   3. Q09-03/04/05: Token-aware PHP checks confirm OrmSelectAndAliasRegressionTest.php (5 methods), Settings currency deactivation
#      (STATUS_INACTIVE) + BadRequest + Forbidden non-happy-paths, loopback php -S early-exit isRunning() + bind-retry,
#      Pdf/Event/Notification baselines, and cleanup calls verified strictly INSIDE finally { ... } blocks.
#   4. Docs parity: docs/QA.md updated to 54 项 T1..T54.
# ---------------------------------------------------------------------------
try {
    $t54Dir = Join-Path $tmpRoot ("qa-harness-t54-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t54Dir -Force | Out-Null
    try {
        $vcPath54 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve54 = Get-AstFunctionDefinition -ScriptPath $vcPath54 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve54) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve54.Extent.Text

        $hasMapped54 = {
            param($m, [string]$suffix)
            @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0
        }
        $noFb54 = {
            param($m)
            @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0
        }

        $mWhere54    = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Select/Where/ItemGeneralConverter.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mApplier54  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Select/Applier/Appliers/Additional.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mSelBld54   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Select/SelectBuilder.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mComposer54 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/ORM/QueryComposer/MysqlQueryComposer.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCoreQc54   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/ORM/QueryComposer/Part/FunctionConverters/Abs.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCatTree54  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Repositories/CategoryTree.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mEvent54    = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Repositories/Event.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mDateTime54 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Field/DateTime.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCurrency54 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Field/Currency.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCurRate54  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/ORM/QueryComposer/Part/FunctionConverters/CurrencyRate.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mDbPop54    = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Utils/Currency/DatabasePopulator.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCurSync54  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/Currency/SyncManager.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $realSetValRel54 = 'application/Espo/Classes/FieldValidators/Settings/AuthIpAddressWhitelist/Valid.php'
        $realSetValExists54 = Test-Path -LiteralPath (Join-Path $repoRoot ($realSetValRel54 -replace '/', '\')) -PathType Leaf
        $mSetVal54   = Resolve-VcImpactMapping -ChangedAppFiles @($realSetValRel54) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mSetMeta54  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Resources/metadata/entityDefs/Settings.json') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mPdfForm54  = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Formula/Functions/ExtGroup/PdfGroup/GenerateType.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mNotif54    = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/Notification/Service.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mRem54      = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Modules/Crm/Tools/Reminder/Sender/EmailReminder.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mArrVal54   = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Repositories/ArrayValue.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot

        $vcMap54Ok = $realSetValExists54 `
            -and (& $noFb54 $mWhere54) -and (& $hasMapped54 $mWhere54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mApplier54) -and (& $hasMapped54 $mApplier54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mSelBld54) -and (& $hasMapped54 $mSelBld54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mComposer54) -and (& $hasMapped54 $mComposer54 'QaRegression/OrmSelectAndAliasRegressionTest.php') -and (& $hasMapped54 $mComposer54 'QaRegression/CascadeDeleteRegressionTest.php') `
            -and (& $noFb54 $mCoreQc54) -and (& $hasMapped54 $mCoreQc54 'Core/Select/SelectBuilderTest.php') -and (& $hasMapped54 $mCoreQc54 'QaRegression/OrmSelectAndAliasRegressionTest.php') -and (& $hasMapped54 $mCoreQc54 'QaRegression/CascadeDeleteRegressionTest.php') `
            -and (& $noFb54 $mCatTree54) -and (& $hasMapped54 $mCatTree54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mEvent54) -and (& $hasMapped54 $mEvent54 'Event/EventTest.php') -and (& $hasMapped54 $mEvent54 'Core/FieldProcessing/ReminderTest.php') -and (& $hasMapped54 $mEvent54 'QaRegression/TimezoneDateFilterRegressionTest.php') `
            -and (& $noFb54 $mDateTime54) -and (& $hasMapped54 $mDateTime54 'Event/EventTest.php') -and (& $hasMapped54 $mDateTime54 'QaRegression/TimezoneDateFilterRegressionTest.php') `
            -and (& $noFb54 $mCurrency54) -and (@($mCurrency54.AutoDetectedBugIds) -contains 'BUG-43-currency-convert-scientific-negative-and-mass-continue') -and (& $hasMapped54 $mCurrency54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mCurRate54) -and (@($mCurRate54.AutoDetectedBugIds) -contains 'BUG-43-currency-convert-scientific-negative-and-mass-continue') -and (& $hasMapped54 $mCurRate54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mDbPop54) -and (@($mDbPop54.AutoDetectedBugIds) -contains 'BUG-43-currency-convert-scientific-negative-and-mass-continue') -and (& $hasMapped54 $mDbPop54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mCurSync54) -and (& $hasMapped54 $mCurSync54 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') -and (& $hasMapped54 $mCurSync54 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb54 $mSetVal54) -and (& $hasMapped54 $mSetVal54 'Record/FieldValidationTest.php') -and (& $hasMapped54 $mSetVal54 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') `
            -and (& $noFb54 $mSetMeta54) -and (& $hasMapped54 $mSetMeta54 'Record/FieldValidationTest.php') -and (& $hasMapped54 $mSetMeta54 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') `
            -and (& $noFb54 $mPdfForm54) -and (& $hasMapped54 $mPdfForm54 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') `
            -and (& $noFb54 $mNotif54) -and (& $hasMapped54 $mNotif54 'QaRegression/AclPermissionRegressionTest.php') -and (& $hasMapped54 $mNotif54 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') `
            -and (& $noFb54 $mRem54) -and (& $hasMapped54 $mRem54 'Core/FieldProcessing/ReminderTest.php') -and (& $hasMapped54 $mRem54 'Event/EventTest.php') `
            -and (& $noFb54 $mArrVal54) -and (& $hasMapped54 $mArrVal54 'ORM/EntityManagerTest.php') -and (& $hasMapped54 $mArrVal54 'Core/ORM/CoreEntityTest.php') -and (& $hasMapped54 $mArrVal54 'Core/Select/SelectBuilderTest.php') -and (& $hasMapped54 $mArrVal54 'QaRegression/OrmSelectAndAliasRegressionTest.php')

        # Q09-02: Real runtime check-env.php negative check when loopback socket functions are disabled
        $cePath54 = Join-Path $PSScriptRoot 'check-env.php'
        $prevNative54Ce = $PSNativeCommandUseErrorActionPreference
        $ceDisExit54 = -1
        $ceDisRaw54 = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $ceDisRaw54 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= -d 'disable_functions=stream_socket_server,fsockopen' $cePath54 2>&1) -join "`n").Trim()
            $ceDisExit54 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative54Ce }
        $ceDisObj54 = if ($ceDisRaw54.Contains('{')) { $ceDisRaw54.Substring($ceDisRaw54.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $lbChkDis54 = if ($null -ne $ceDisObj54) {
            @($ceDisObj54.checks | Where-Object { $_.name -like '*Loopback Socket*' }) | Select-Object -First 1
        } else { $null }
        $ceLoopbackFailOk54 = ($ceDisExit54 -ne 0) -and ($null -ne $ceDisObj54) -and (-not [bool]$ceDisObj54.ok) `
            -and ($null -ne $lbChkDis54) -and ($lbChkDis54.status -eq 'FAIL') `
            -and ($lbChkDis54.value -match 'stream_socket_server') -and ($lbChkDis54.value -match 'fsockopen')

        $probe54 = Join-Path $t54Dir 'probe-t54.php'
        [System.IO.File]::WriteAllText($probe54, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$ormPath = $repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php';
$ormSrc = is_file($ormPath) ? (string) file_get_contents($ormPath) : '';
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$tzSrc  = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/TimezoneDateFilterRegressionTest.php');
$strSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php');

$extractFnTokens = static function (string $src, string $fnName): string {
    if ($src === '') { return ''; }
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false; $startedBody = false; $depth = 0; $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) { $j++; continue; }
                    if ($nt === '&') { $j++; continue; }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) { $inFn = true; }
                    break;
                }
            }
            if ($inFn) { $out .= $text; }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) { $out .= str_repeat("\n", substr_count($text, "\n")); continue; }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $startedBody = true; }
        elseif ($tok === '}') { $depth--; if ($startedBody && $depth === 0) { return $out; } }
    }
    return '';
};

$extractFinallyBlocks = static function (string $fnSrc): array {
    if ($fnSrc === '') { return []; }
    $tokens = token_get_all('<?php ' . $fnSrc);
    $count = count($tokens);
    $blocks = [];
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        if (!is_array($tok) || $tok[0] !== T_FINALLY) { continue; }
        $depth = 0; $started = false; $rawBlock = ''; $codeOnlyBlock = '';
        for ($j = $i + 1; $j < $count; $j++) {
            $t = $tokens[$j];
            $id = is_array($t) ? $t[0] : null;
            $text = is_array($t) ? $t[1] : $t;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT) { continue; }
            $rawBlock .= $text;
            $codeOnlyBlock .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $text;
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $started = true; }
            elseif ($t === '}') { $depth--; if ($started && $depth === 0) { $blocks[] = ['raw' => $rawBlock, 'code' => $codeOnlyBlock]; $i = $j; break; } }
        }
    }
    return $blocks;
};

$anyFinallyHasAll = static function (array $blocks, array $codeNeedles, array $rawNeedles = []): bool {
    foreach ($blocks as $b) {
        $ok = true;
        foreach ($codeNeedles as $n) { if (!str_contains($b['code'], $n)) { $ok = false; break; } }
        if ($ok) {
            foreach ($rawNeedles as $n) { if (!str_contains($b['raw'], $n)) { $ok = false; break; } }
        }
        if ($ok) { return true; }
    }
    return false;
};

$fnMulti = $extractFnTokens($ormSrc, 'testMultiWordEntityCorrelatedSubqueriesAndFromAliasConsistency');
$fnWhere = $extractFnTokens($ormSrc, 'testWhereCheckerColonInLiteralOrderByListAndNoBackslashEscapes');
$fnWeek  = $extractFnTokens($ormSrc, 'testMariaDbIsoWeekYearBoundaryGroundTruth');
$fnCur   = $extractFnTokens($ormSrc, 'testCurrencyRateSqlDatabasePopulatorAndCurrencyValueObjectBaselines');
$fnTeam  = $extractFnTokens($ormSrc, 'testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl');

$finWhere = $extractFinallyBlocks($fnWhere);
$finCur   = $extractFinallyBlocks($fnCur);

$ormOk = ($fnMulti !== '') && str_contains($fnMulti, 'DocumentFolder::ENTITY_TYPE') && str_contains($fnMulti, 'EmailFilter::ENTITY_TYPE') && str_contains($fnMulti, 'distinct()')
    && ($fnWhere !== '') && str_contains($fnWhere, 'NO_BACKSLASH_ESCAPES') && $anyFinallyHasAll($finWhere, ['->execute('], ['SET SESSION sql_mode']) && str_contains($fnWhere, 'LIST:') && str_contains($fnWhere, 'withWherePermissionCheck')
    && ($fnWeek !== '') && str_contains($fnWeek, 'WEEK_0:') && str_contains($fnWeek, 'WEEK_1:') && str_contains($fnWeek, '2025-12-29')
    && ($fnCur !== '') && str_contains($fnCur, 'CURRENCY_RATE:') && str_contains($fnCur, 'DatabasePopulator::class') && $anyFinallyHasAll($finCur, ['setConfigParams(', 'DatabasePopulator::class'])
    && ($fnTeam !== '') && str_contains($fnTeam, 'isUserFromTeams') && str_contains($fnTeam, 'withWherePermissionCheck');

$fnHttp   = $extractFnTokens($attSrc, 'testHttpClientRealSendEnforcesInternalHostRestrictionCurlResolveAndNoRedirects');
$fnSetCur = $extractFnTokens($attSrc, 'testSettingsCurrencyListIso4217AndBtcRoundTrip');
$fnPdf    = $extractFnTokens($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');

$finHttp   = $extractFinallyBlocks($fnHttp);
$finSetCur = $extractFinallyBlocks($fnSetCur);
$finPdf    = $extractFinallyBlocks($fnPdf);

$httpRetryOk = ($fnHttp !== '')
    && str_contains($fnHttp, '->isRunning()')
    && str_contains($fnHttp, 'for ($attempt = 1')
    && $anyFinallyHasAll($finHttp, ['->stop(', 'unlink(', 'putenv('], ['NO_PROXY']);

$attOk = $httpRetryOk
    && ($fnSetCur !== '') && str_contains($fnSetCur, "'BTC'") && str_contains($fnSetCur, 'SettingsService::class')
    && str_contains($fnSetCur, 'STATUS_INACTIVE') && str_contains($fnSetCur, 'BadRequest::class') && str_contains($fnSetCur, 'Forbidden::class')
    && $anyFinallyHasAll($finSetCur, ['setConfigParams(', 'DatabasePopulator::class'])
    && ($fnPdf !== '') && str_contains($fnPdf, 'PdfService::class') && str_contains($fnPdf, 'PdfMassService::class') && str_contains($fnPdf, 'HtmlizerFactory::class') && str_contains($fnPdf, 'pdf\\\\generate')
    && $anyFinallyHasAll($finPdf, ['$fileStorageManager->unlink(', '->removeEntity(']);

$fnTzEvt = $extractFnTokens($tzSrc, 'testAllDayEventNonDstTimezoneConversionAndDateTimeValueObjectBaselines');
$finTzEvt = $extractFinallyBlocks($fnTzEvt);
$tzOk = ($fnTzEvt !== '') && str_contains($fnTzEvt, 'America/New_York') && str_contains($fnTzEvt, 'Asia/Tokyo') && str_contains($fnTzEvt, 'DateTimeOptional::fromDateTime') && str_contains($fnTzEvt, 'assertSame(') && $anyFinallyHasAll($finTzEvt, ['setConfigParams(']);

$fnNotif = $extractFnTokens($strSrc, 'testNotificationServiceNotifyAboutNoteEnforcesScopeInactiveSelfAndPortalBoundaries');
$strOk = ($fnNotif !== '')
    && str_contains($fnNotif, 'notifyAboutNote(')
    && (str_contains($fnNotif, 'Notification::class') || str_contains($fnNotif, 'Notification::ENTITY_TYPE'))
    && str_contains($fnNotif, 'User::ATTR_IS_ACTIVE')
    && str_contains($fnNotif, 'Table::ACTION_STREAM => Table::LEVEL_ALL')
    && str_contains($fnNotif, 'Email::ENTITY_TYPE =>')
    && str_contains($fnNotif, "'usersIds'")
    && str_contains($fnNotif, 'assertSame(0,');

echo json_encode([
    'orm' => $ormOk,
    'att' => $attOk,
    'httpRetry' => $httpRetryOk,
    'tz'  => $tzOk,
    'str' => $strOk,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative54 = $PSNativeCommandUseErrorActionPreference
        $exit54 = -1
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw54 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe54 $repoRoot 2>&1) -join "`n").Trim()
            $exit54 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative54 }
        $obj54 = if ($exit54 -eq 0 -and $raw54.Contains('{')) { $raw54.Substring($raw54.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $qaDoc54 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc54 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docs54Ok = ($qaDoc54 -match 'stream_socket_server') -and ($qaDoc54 -match 'stream_socket_get_name') -and ($qaDoc54 -match 'fsockopen') -and ($qaDoc54 -match 'NO_PROXY') `
            -and ($winDoc54 -match 'stream_socket_server') -and ($winDoc54 -match 'stream_socket_get_name') -and ($winDoc54 -match 'fsockopen') -and ($winDoc54 -match 'NO_PROXY')
        $phpOk54 = ($exit54 -eq 0) -and ($null -ne $obj54) -and [bool]$obj54.orm -and [bool]$obj54.att -and [bool]$obj54.tz -and [bool]$obj54.str

        $ok54 = $vcMap54Ok -and $ceLoopbackFailOk54 -and $phpOk54 -and $docs54Ok
        Add-HarnessTestResult `
            -Id 'T54-WAVE-C1' `
            -Name 'WAVE-C1 + AUDIT-0918: OrmSelect/Settings(BTC+deact+400+403)/Pdf/Event/Notification baselines, (Core/)?ORM/QueryComposer/Applier/SyncManager/ReminderTest/ArrayValue mapping, check-env loopback socket gate, block-scoped finally & docs parity' `
            -Passed $ok54 `
            -Detail "exit=$exit54, vcMap=$vcMap54Ok, ceLbFail=$ceLoopbackFailOk54, orm=$($null -ne $obj54 -and $obj54.orm), att=$($null -ne $obj54 -and $obj54.att)(httpRetry=$($null -ne $obj54 -and $obj54.httpRetry)), tz=$($null -ne $obj54 -and $obj54.tz), str=$($null -ne $obj54 -and $obj54.str), docs54=$docs54Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t54Dir) { Remove-QaDirectorySafe -Path $t54Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T54-WAVE-C1' -Name 'WAVE-C1 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T55 (AUDIT-1018 Q10-01..Q10-08):
#   1. Q10-01: PdfMassService Zipper temp-file leak snapshot & cleanup strictly inside outer finally.
#   2. Q10-02: Real runtime foreign-TCP-listener TOCTOU negative test proving /__qa_health nonce
#      readiness check rejects a stolen port on attempt 1 and succeeds on attempt 2; per-attempt
#      $attemptError reset & while ($blockedPort === $port) loop in AttachmentAndSettingsSecurityRegressionTest.
#   3. Q10-03: PdfMassService dual-ID ACL filtering (assertSame(1, $zip->numFiles)), Htmlizer/TemplateRenderer/
#      prepareFilename field-level read=no redaction + skipAcl: true control, Pdf\Service/MassService
#      NotFound/Error/Forbidden & ext\pdf\generate FunctionRuntimeError coverage.
#   4. Q10-04/06: Real runtime check-env.php negative checks for disable_functions=stream_socket_get_name
#      AND disable_functions=putenv; guarded function_exists('putenv') in finally; docs/QA.md &
#      docs/WINDOWS.md (incl. L556/L586 checklists) document putenv + loopback socket functions + 55 项 T1..T55.
#   5. Q10-05: OrmSelect (amountConverted, Currency/RateService/isUserFromTeams negative checks,
#      NO_BACKSLASH_ESCAPES Order::createByPositionInList), Notification (Email self-suppression,
#      relatedType scope=no, non-Case portal denial, persisted Notification fields), Event/DateTime
#      (multi-day, isAllDay=false, Held reminders, invalid date/TZ/DateTime exceptions).
#   6. Q10-07: Real Resolve-VcImpactMapping maps ORM/Query/Part/(Expression|Order|Condition).php &
#      ORM/Query/SelectBuilder.php -> Core/Select/SelectBuilderTest.php + OrmSelectAndAliasRegressionTest.php.
#   7. Q10-08: ImportExportRegressionTest::createImportAttachment() uses 'Import File' (zero Import::FILE_ROLE)
#      for backward-compatible unfixed repro on 4473dc9565~1 and a782f4443a~1.
# ---------------------------------------------------------------------------
try {
    $t55Dir = Join-Path $tmpRoot ("qa-harness-t55-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t55Dir -Force | Out-Null
    try {
        # Q10-07: Real Resolve-VcImpactMapping for ORM/Query/Part/*.php and ORM/Query/SelectBuilder.php
        $vcPath55 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve55 = Get-AstFunctionDefinition -ScriptPath $vcPath55 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve55) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve55.Extent.Text

        $hasMapped55 = {
            param($m, [string]$suffix)
            @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0
        }
        $noFb55 = {
            param($m)
            @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0
        }

        $q1007Ok = $true
        foreach ($qFile55 in @(
            'application/Espo/ORM/Query/Part/Expression.php',
            'application/Espo/ORM/Query/Part/Order.php',
            'application/Espo/ORM/Query/Part/Condition.php',
            'application/Espo/ORM/Query/SelectBuilder.php'
        )) {
            $mQ55 = Resolve-VcImpactMapping -ChangedAppFiles @($qFile55) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            if (-not ((& $noFb55 $mQ55) -and (& $hasMapped55 $mQ55 'Core/Select/SelectBuilderTest.php') -and (& $hasMapped55 $mQ55 'QaRegression/OrmSelectAndAliasRegressionTest.php'))) {
                $q1007Ok = $false
            }
        }

        # Q10-04 + Q10-06: Real runtime check-env.php negative checks for stream_socket_get_name alone AND putenv alone
        $cePath55 = Join-Path $PSScriptRoot 'check-env.php'
        $prevNative55 = $PSNativeCommandUseErrorActionPreference
        $ceGetNameExit55 = -1; $ceGetNameRaw55 = ''
        $cePutenvExit55  = -1; $cePutenvRaw55  = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $ceGetNameRaw55 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= -d 'disable_functions=stream_socket_get_name' $cePath55 2>&1) -join "`n").Trim()
            $ceGetNameExit55 = $LASTEXITCODE
            $cePutenvRaw55 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= -d 'disable_functions=putenv' $cePath55 2>&1) -join "`n").Trim()
            $cePutenvExit55 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative55 }

        $ceGetNameObj55 = if ($ceGetNameRaw55.Contains('{')) { $ceGetNameRaw55.Substring($ceGetNameRaw55.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $ceGetNameChk55 = if ($null -ne $ceGetNameObj55) { @($ceGetNameObj55.checks | Where-Object { $_.name -like '*Loopback Socket*' }) | Select-Object -First 1 } else { $null }
        $ceGetNameFail55 = ($ceGetNameExit55 -ne 0) -and ($null -ne $ceGetNameObj55) -and (-not [bool]$ceGetNameObj55.ok) `
            -and ($null -ne $ceGetNameChk55) -and ($ceGetNameChk55.status -eq 'FAIL') -and ($ceGetNameChk55.value -match 'stream_socket_get_name')

        $cePutenvObj55 = if ($cePutenvRaw55.Contains('{')) { $cePutenvRaw55.Substring($cePutenvRaw55.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $cePutenvChk55 = if ($null -ne $cePutenvObj55) { @($cePutenvObj55.checks | Where-Object { $_.name -like 'PHP Process Functions*' }) | Select-Object -First 1 } else { $null }
        $cePutenvFail55 = ($cePutenvExit55 -ne 0) -and ($null -ne $cePutenvObj55) -and (-not [bool]$cePutenvObj55.ok) `
            -and ($null -ne $cePutenvChk55) -and ($cePutenvChk55.status -eq 'FAIL') -and ($cePutenvChk55.value -match 'putenv')

        # Q10-02 runtime foreign-listener TOCTOU negative test + Q10-01/02/03/05/08 token checks
        $probe55 = Join-Path $t55Dir 'probe-t55.php'
        [System.IO.File]::WriteAllText($probe55, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
require $repoRoot . '/vendor/autoload.php';

use Symfony\Component\Process\Process;

// Runtime Q10-02/Q12-03 TOCTOU proof: live foreign HTTP 200 OK responder occupies attempt 1's port ->
// nonce /__qa_health actually receives FOREIGN_LISTENER_BODY, rejects it, and succeeds on attempt 2.
$toctouOk = false;
$foreignRouter = null;
$foreignSrv = null;
$router55 = null;
$srv55 = null;
try {
    $reservePort = static function (): int {
        $s = @stream_socket_server('tcp://127.0.0.1:0', $e1, $e2);
        if (!is_resource($s)) { throw new RuntimeException('reserve failed'); }
        $n = stream_socket_get_name($s, false);
        fclose($s);
        return (int) substr((string) $n, strrpos((string) $n, ':') + 1);
    };

    $foreignPort = $reservePort();
    $foreignRouter = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa-t55-foreign-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($foreignRouter, "<?php http_response_code(200); echo 'FOREIGN_LISTENER_BODY'; return true;");
    $foreignSrv = new Process([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.restrict_api=', '-S', "127.0.0.1:{$foreignPort}", $foreignRouter]);
    $foreignSrv->setTimeout(null);
    $foreignSrv->start();

    $foreignReady = false;
    $fDeadline = microtime(true) + 3.0;
    while (microtime(true) < $fDeadline) {
        if (!$foreignSrv->isRunning()) { break; }
        $fs = @fsockopen('127.0.0.1', $foreignPort, $fe, $fes, 0.2);
        if (is_resource($fs)) {
            stream_set_timeout($fs, 0, 200_000);
            @fwrite($fs, "GET /__qa_health HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $fBody = (string) @stream_get_contents($fs);
            fclose($fs);
            if (str_contains($fBody, 'FOREIGN_LISTENER_BODY')) {
                $foreignReady = true;
                break;
            }
        }
        usleep(40_000);
    }
    if (!$foreignReady) {
        throw new RuntimeException('Foreign HTTP 200 test responder did not become ready');
    }

    $foreignRespSeen = false;
    $attempt1Rejected = false;
    $attempt2Ready = false;
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $probeToken = bin2hex(random_bytes(8));
        $port = ($attempt === 1) ? $foreignPort : $reservePort();
        if ($router55 !== null && is_file($router55)) { @unlink($router55); }
        $router55 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa-t55-toctou-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($router55, "<?php if ((\$_SERVER['REQUEST_URI'] ?? '') === '/__qa_health') { echo 'QA_HEALTH_{$probeToken}'; return true; } return false;");
        $srv55 = new Process([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.restrict_api=', '-S', "127.0.0.1:{$port}", $router55]);
        $srv55->setTimeout(null);
        $srv55->start();

        $ready = false;
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $ps = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
            if (is_resource($ps)) {
                stream_set_timeout($ps, 0, 200_000);
                @fwrite($ps, "GET /__qa_health HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                $resp = (string) @stream_get_contents($ps);
                fclose($ps);
                if ($attempt === 1 && str_contains($resp, 'FOREIGN_LISTENER_BODY')) {
                    $foreignRespSeen = true;
                }
                if (str_contains($resp, "QA_HEALTH_{$probeToken}") && $srv55->isRunning()) {
                    $ready = true;
                    break;
                }
            }
            if (!$srv55->isRunning()) { break; }
            usleep(40_000);
        }
        if ($attempt === 1) {
            $attempt1Rejected = !$ready && $foreignRespSeen;
            $srv55->stop(1);
        } else {
            $attempt2Ready = $ready;
            $srv55->stop(1);
        }
    }
    $toctouOk = $attempt1Rejected && $attempt2Ready;
} finally {
    if ($srv55 !== null) { $srv55->stop(1); }
    if ($foreignSrv !== null) { $foreignSrv->stop(1); }
    if ($router55 !== null && is_file($router55)) { @unlink($router55); }
    if ($foreignRouter !== null && is_file($foreignRouter)) { @unlink($foreignRouter); }
}

$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$strSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/StreamPortalAndEmailFolderRegressionTest.php');
$tzSrc  = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/TimezoneDateFilterRegressionTest.php');
$impSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/ImportExportRegressionTest.php');

$extractFnTokens = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false; $startedBody = false; $depth = 0; $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) { $j++; continue; }
                    if ($nt === '&') { $j++; continue; }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) { $inFn = true; }
                    break;
                }
            }
            if ($inFn) { $out .= $text; }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) { $out .= str_repeat("\n", substr_count($text, "\n")); continue; }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $startedBody = true; }
        elseif ($tok === '}') { $depth--; if ($startedBody && $depth === 0) { return $out; } }
    }
    return '';
};

$extractFinallyBlocks = static function (string $fnSrc): array {
    $tokens = token_get_all('<?php ' . $fnSrc);
    $count = count($tokens);
    $blocks = [];
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        if (!is_array($tok) || $tok[0] !== T_FINALLY) { continue; }
        $depth = 0; $started = false; $raw = ''; $code = '';
        for ($j = $i + 1; $j < $count; $j++) {
            $t = $tokens[$j];
            $id = is_array($t) ? $t[0] : null;
            $text = is_array($t) ? $t[1] : $t;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT) { continue; }
            $raw .= $text;
            $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $text;
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $started = true; }
            elseif ($t === '}') { $depth--; if ($started && $depth === 0) { $blocks[] = ['raw' => $raw, 'code' => $code]; $i = $j; break; } }
        }
    }
    return $blocks;
};

$fnPdf  = $extractFnTokens($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');
$fnHttp = $extractFnTokens($attSrc, 'testHttpClientRealSendEnforcesInternalHostRestrictionCurlResolveAndNoRedirects');
$fnOrmW = $extractFnTokens($ormSrc, 'testWhereCheckerColonInLiteralOrderByListAndNoBackslashEscapes');
$fnOrmC = $extractFnTokens($ormSrc, 'testCurrencyRateSqlDatabasePopulatorAndCurrencyValueObjectBaselines');
$fnOrmT = $extractFnTokens($ormSrc, 'testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl');
$fnNot  = $extractFnTokens($strSrc, 'testNotificationServiceNotifyAboutNoteEnforcesScopeInactiveSelfAndPortalBoundaries');
$fnTz   = $extractFnTokens($tzSrc,  'testAllDayEventNonDstTimezoneConversionAndDateTimeValueObjectBaselines');
$fnImp  = $extractFnTokens($impSrc, 'createImportAttachment');

$finPdfBlocks = $extractFinallyBlocks($fnPdf);
$q1001Ok = false;
foreach ($finPdfBlocks as $b) {
    if (str_contains($b['code'], '$fileStorageManager->unlink(') && str_contains($b['code'], '->removeEntity(') && str_contains($b['code'], '@unlink(') && str_contains($b['code'], '$listZipperCandidates(') && str_contains($b['raw'], 'PK')) {
        $q1001Ok = true;
        break;
    }
}

$finHttpBlocks = $extractFinallyBlocks($fnHttp);
$httpPutenvGuarded = false;
foreach ($finHttpBlocks as $b) {
    if (str_contains($b['code'], 'function_exists(') && str_contains($b['code'], 'putenv(') && str_contains($b['raw'], "'putenv'")) {
        $httpPutenvGuarded = true;
        break;
    }
}
$q1002StructOk = str_contains($fnHttp, '/__qa_health')
    && str_contains($fnHttp, 'random_bytes(')
    && str_contains($fnHttp, 'stream_set_timeout(')
    && str_contains($fnHttp, 'stream_get_contents(')
    && str_contains($fnHttp, 'QA_HEALTH_')
    && str_contains($fnHttp, '$attemptError')
    && str_contains($fnHttp, 'while ($blockedPort === $port')
    && $httpPutenvGuarded;

$q1003Ok = str_contains($fnPdf, 'Role::FIELD_FIELD_DATA')
    && str_contains($fnPdf, '[$ownAccount->getId(), $foreignAccount->getId()]')
    && str_contains($fnPdf, 'assertSame(1, $zip->numFiles')
    && str_contains($fnPdf, 'skipAcl: true')
    && str_contains($fnPdf, 'NotFound::class')
    && str_contains($fnPdf, 'FormulaError::class')
    && str_contains($fnPdf, 'instanceof FunctionRuntimeError')
    && str_contains($fnPdf, 'massPrintPdfMaxCount');

$q1005OrmOk = str_contains($fnOrmW, 'Order::createByPositionInList(') && str_contains($fnOrmW, '$accQuote->getId()')
    && str_contains($fnOrmC, 'amountConverted') && str_contains($fnOrmC, 'InvalidArgumentException::class') && str_contains($fnOrmC, 'RuntimeException::class')
    && str_contains($fnOrmT, 'BadRequest::class') && str_contains($fnOrmT, 'Table::LEVEL_OWN');

$q1005NotifOk = str_contains($fnNot, 'Notification::TYPE_NOTE')
    && str_contains($fnNot, 'relatedParentType')
    && str_contains($fnNot, 'sentById')
    && str_contains($fnNot, 'relatedType');

$q1005TzOk = str_contains($fnTz, 'Meeting::STATUS_HELD')
    && str_contains($fnTz, 'Meeting::FIELD_IS_ALL_DAY => false')
    && str_contains($fnTz, 'InvalidArgumentException::class')
    && str_contains($fnTz, 'RuntimeException::class');

$q1008Ok = ($fnImp !== '') && str_contains($fnImp, "'Import File'") && !str_contains($fnImp, 'Import::FILE_ROLE');

echo json_encode([
    'toctou' => $toctouOk,
    'q1001' => $q1001Ok,
    'q1002Struct' => $q1002StructOk,
    'q1003' => $q1003Ok,
    'q1005Orm' => $q1005OrmOk,
    'q1005Notif' => $q1005NotifOk,
    'q1005Tz' => $q1005TzOk,
    'q1008' => $q1008Ok,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNative55p = $PSNativeCommandUseErrorActionPreference
        $exit55 = -1; $raw55 = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw55 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe55 $repoRoot 2>&1) -join "`n").Trim()
            $exit55 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNative55p }
        $obj55 = if ($exit55 -eq 0 -and $raw55.Contains('{')) { $raw55.Substring($raw55.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $qaDoc55 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc55Raw = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $winDoc55Sec54Match = [regex]::Match($winDoc55Raw, '(?s)### 5\.4\b.*$')
        $winDoc55SummaryTail = if ($winDoc55Sec54Match.Success) { $winDoc55Sec54Match.Value } else { '' }
        $docs55Ok = ($qaDoc55 -match '(?:5[5-9]|[6-9][0-9])\s*项\s*`?T1\.\.T(?:5[5-9]|[6-9][0-9])`?') -and ($qaDoc55 -match 'putenv') `
            -and ($winDoc55SummaryTail -match 'putenv') -and ($winDoc55SummaryTail -match 'stream_socket_server') -and ($winDoc55SummaryTail -match 'fsockopen')

        $phpOk55 = ($exit55 -eq 0) -and ($null -ne $obj55) -and [bool]$obj55.toctou -and [bool]$obj55.q1001 -and [bool]$obj55.q1002Struct `
            -and [bool]$obj55.q1003 -and [bool]$obj55.q1005Orm -and [bool]$obj55.q1005Notif -and [bool]$obj55.q1005Tz -and [bool]$obj55.q1008

        $ok55 = $q1007Ok -and $ceGetNameFail55 -and $cePutenvFail55 -and $phpOk55 -and $docs55Ok
        Add-HarnessTestResult `
            -Id 'T55-AUDIT-1018' `
            -Name 'AUDIT-1018 Q10-01..Q10-08: Zipper temp cleanup, /__qa_health TOCTOU nonce retry, Pdf/MassService/Htmlizer ACL+negatives, stream_socket_get_name+putenv check-env gates, Orm/Notif/Event negatives, ORM/Query/Part mapping & Import::FILE_ROLE compat' `
            -Passed $ok55 `
            -Detail "exit=$exit55, q1007=$q1007Ok, ceGetName=$ceGetNameFail55, cePutenv=$cePutenvFail55, toctou=$($null -ne $obj55 -and $obj55.toctou), q1001=$($null -ne $obj55 -and $obj55.q1001), q1002S=$($null -ne $obj55 -and $obj55.q1002Struct), q1003=$($null -ne $obj55 -and $obj55.q1003), q1005(orm=$($null -ne $obj55 -and $obj55.q1005Orm),notif=$($null -ne $obj55 -and $obj55.q1005Notif),tz=$($null -ne $obj55 -and $obj55.q1005Tz)), q1008=$($null -ne $obj55 -and $obj55.q1008), docs55=$docs55Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t55Dir) { Remove-QaDirectorySafe -Path $t55Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T55-AUDIT-1018' -Name 'AUDIT-1018 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T56: AUDIT-1218 regression gate (Q12-01..Q12-06)
# ---------------------------------------------------------------------------
try {
    $t56Dir = Join-Path $tmpRoot ("t56-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t56Dir -Force | Out-Null
    try {
        $checkEnvPhp56 = Join-Path $PSScriptRoot 'check-env.php'
        $runDisabledCheck56 = {
            param([string]$FnName)
            $prevNat56 = $PSNativeCommandUseErrorActionPreference
            $exit56c = -1; $raw56c = ''
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $raw56c = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= -d "disable_functions=$FnName" $checkEnvPhp56 --json --repo-root=$repoRoot 2>&1) -join "`n").Trim()
                $exit56c = $LASTEXITCODE
            }
            finally { $PSNativeCommandUseErrorActionPreference = $prevNat56 }
            $parsed56 = $null
            if ($raw56c.Contains('{')) {
                try { $parsed56 = $raw56c.Substring($raw56c.IndexOf('{')) | ConvertFrom-Json } catch { $parsed56 = $null }
            }
            return ($exit56c -ne 0) -and ($null -ne $parsed56) -and ($parsed56.ok -eq $false) -and (@($parsed56.checks | Where-Object { $_.status -eq 'FAIL' -and ($_.value -match [regex]::Escape($FnName) -or $_.remediation -match [regex]::Escape($FnName)) }).Count -ge 1)
        }

        # Q12-04: check-env.php runtime negative gates for stream_set_timeout, stream_get_contents, and tempnam
        $ceTimeoutFail56 = & $runDisabledCheck56 'stream_set_timeout'
        $ceGetContentsFail56 = & $runDisabledCheck56 'stream_get_contents'
        $ceTempnamFail56 = & $runDisabledCheck56 'tempnam'

        # Q12-01 / Q13-02: Verify BOTH single-worker AND multi-worker sys_temp_dir + TEMP/TMP/TMPDIR isolation via AST/section slices
        $rrSrc56 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8
        $vcAst56 = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot 'verify-change.ps1'), [ref]$null, [ref]$null)
        $vcSingleAst56 = $vcAst56.Find({ param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Invoke-VcPhpUnitSingle' }, $true)
        $vcParAst56 = $vcAst56.Find({ param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Invoke-VcIntegrationParallel' }, $true)
        $vcSingleTxt56 = if ($null -ne $vcSingleAst56) { $vcSingleAst56.Extent.Text } else { '' }
        $vcParTxt56 = if ($null -ne $vcParAst56) { $vcParAst56.Extent.Text } else { '' }

        $rrSingleIdx56 = $rrSrc56.IndexOf('$singleTmpDir =')
        $rrParSlice56 = if ($rrSingleIdx56 -gt 0) { $rrSrc56.Substring(0, $rrSingleIdx56) } else { '' }
        $rrSingleSlice56 = if ($rrSingleIdx56 -gt 0) { $rrSrc56.Substring($rrSingleIdx56) } else { '' }

        $q1201ScriptsOk = ($rrParSlice56 -match 'sys_temp_dir=') -and ($rrParSlice56 -match "Environment\['TEMP'\]") -and ($rrParSlice56 -match "Environment\['TMP'\]") -and ($rrParSlice56 -match "Environment\['TMPDIR'\]") `
            -and ($rrSingleSlice56 -match 'sys_temp_dir=') -and ($rrSingleSlice56 -match 'env:TEMP') -and ($rrSingleSlice56 -match 'env:TMP\b') -and ($rrSingleSlice56 -match 'env:TMPDIR') `
            -and ($vcSingleTxt56 -match 'sys_temp_dir=') -and ($vcSingleTxt56 -match 'env:TEMP') -and ($vcSingleTxt56 -match 'env:TMP\b') -and ($vcSingleTxt56 -match 'env:TMPDIR') `
            -and ($vcParTxt56 -match 'sys_temp_dir=') -and ($vcParTxt56 -match "Environment\['TEMP'\]") -and ($vcParTxt56 -match "Environment\['TMP'\]") -and ($vcParTxt56 -match "Environment\['TMPDIR'\]")

        # Q12-03 / Q13-02: Slice STRICTLY to T54 & T55 sections (before '# T56:') to prevent self-matching literals inside T56
        $hFull56 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx54s56 = $hFull56.IndexOf('# T54 (')
        $idx55s56 = $hFull56.IndexOf('# T55 (')
        $idx56s56 = $hFull56.IndexOf('# T56:')
        $hSec54 = if ($idx54s56 -ge 0 -and $idx55s56 -gt $idx54s56) { $hFull56.Substring($idx54s56, $idx55s56 - $idx54s56) } else { '' }
        $hSec55 = if ($idx55s56 -ge 0 -and $idx56s56 -gt $idx55s56) { $hFull56.Substring($idx55s56, $idx56s56 - $idx55s56) } else { '' }

        $t54And55InterpSafe = ($hSec54 -match 'T_ENCAPSED_AND_WHITESPACE') `
            -and ($hSec55 -match 'T_ENCAPSED_AND_WHITESPACE') `
            -and (-not ($hSec55 -match 'Select-Object\s+-Skip\s+550')) `
            -and ($hSec55 -match 'FOREIGN_LISTENER_BODY') `
            -and ($hSec55 -match 'foreignRespSeen') `
            -and ($hSec55 -match 'str_contains\(\$fnHttp,\s*''random_bytes\(''\)') `
            -and ($hSec55 -match 'str_contains\(\$fnHttp,\s*''stream_get_contents\(''\)') `
            -and ($hSec55 -match 'str_contains\(\$fnHttp,\s*''QA_HEALTH_''\)')

        # Runtime PHP probe for Q12-01 isolation, Q12-02 DB Reminder assertions, Q12-03 T_ENCAPSED_AND_WHITESPACE token guard, Q12-05 HtmlComposer/MassService, Q12-06 OrmSelect controls
        $probe56 = Join-Path $t56Dir 'probe-t56.php'
        $w1Tmp56 = Join-Path $t56Dir 'php-tmp-w1'
        $w2Tmp56 = Join-Path $t56Dir 'php-tmp-w2'
        New-Item -ItemType Directory -Path $w1Tmp56 -Force | Out-Null
        New-Item -ItemType Directory -Path $w2Tmp56 -Force | Out-Null

        [System.IO.File]::WriteAllText($probe56, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$w1Tmp = $argv[2];
$w2Tmp = $argv[3];
require $repoRoot . '/vendor/autoload.php';

use Symfony\Component\Process\Process;

// 1. Q12-01 runtime cross-worker temp isolation proof (w1 sweep of PK\x03\x04 / PK\x05\x06 never deletes w2's file)
$w2Seed = new Process(
    [PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=', '-d', "sys_temp_dir={$w2Tmp}", '-r', '$f = tempnam(sys_get_temp_dir(), "espo-export"); file_put_contents($f, "PK\x03\x04XLSX"); echo $f;'],
    null,
    ['TEMP' => $w2Tmp, 'TMP' => $w2Tmp, 'TMPDIR' => $w2Tmp]
);
$w2Seed->mustRun();
$w2File = trim($w2Seed->getOutput());

$w1Sweep = new Process(
    [PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=', '-d', "sys_temp_dir={$w1Tmp}", '-r', '
        $dir = sys_get_temp_dir();
        $f1 = tempnam($dir, "espo-pdf-zip");
        file_put_contents($f1, "PK\x05\x06EMPTY");
        foreach ((array) scandir($dir) as $n) {
            if (preg_match("/^(?:espo-pdf-zip|esp[0-9a-f]{1,4}\\.tmp$)/i", (string) $n) === 1) {
                $p = $dir . DIRECTORY_SEPARATOR . $n;
                $h = @file_get_contents($p, false, null, 0, 5);
                if (is_string($h) && (str_starts_with($h, "%PDF-") || str_starts_with($h, "PK\x03\x04") || str_starts_with($h, "PK\x05\x06"))) {
                    @unlink($p);
                }
            }
        }
        echo json_encode(["w1Exists" => is_file($f1), "dir" => $dir]);
    '],
    null,
    ['TEMP' => $w1Tmp, 'TMP' => $w1Tmp, 'TMPDIR' => $w1Tmp]
);
$w1Sweep->mustRun();
$w1Res = json_decode(trim($w1Sweep->getOutput()), true);
$q1201RuntimeOk = is_array($w1Res) && ($w1Res['w1Exists'] === false) && ($w2File !== '') && is_file($w2File);

// 2. Q12-03 runtime token masking proof for T_ENCAPSED_AND_WHITESPACE (interpolated string in finally must NOT satisfy code-only check)
$syntheticFin = '<?php function f() { try {} finally { $s = "$a ->stop( unlink( putenv("; $h = <<<TXT
->stop( $a unlink(
TXT;
} }';
$toks = token_get_all($syntheticFin);
$codeOnly = '';
foreach ($toks as $t) {
    $id = is_array($t) ? $t[0] : null;
    $tx = is_array($t) ? $t[1] : $t;
    if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
        $codeOnly .= "''";
    } else {
        $codeOnly .= $tx;
    }
}
$q1203TokenOk = !str_contains($codeOnly, '->stop(') && !str_contains($codeOnly, 'unlink(') && !str_contains($codeOnly, 'putenv(');

$extractFn = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false; $started = false; $depth = 0; $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count) {
                    $nt = $tokens[$j];
                    if (is_array($nt) && ($nt[0] === T_WHITESPACE || $nt[0] === T_COMMENT || $nt[0] === T_DOC_COMMENT)) { $j++; continue; }
                    if ($nt === '&') { $j++; continue; }
                    if (is_array($nt) && $nt[0] === T_STRING && $nt[1] === $fnName) { $inFn = true; }
                    break;
                }
            }
            if ($inFn) { $out .= $text; }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) { continue; }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $started = true; }
        elseif ($tok === '}') { $depth--; if ($started && $depth === 0) { return $out; } }
    }
    return '';
};

$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$tzSrc  = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/TimezoneDateFilterRegressionTest.php');
$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$ceSrc  = (string) file_get_contents($repoRoot . '/scripts/qa/check-env.php');

$fnPdf  = $extractFn($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');
$fnTz   = $extractFn($tzSrc,  'testAllDayEventNonDstTimezoneConversionAndDateTimeValueObjectBaselines');
$fnOrmM = $extractFn($ormSrc, 'testMultiWordEntityCorrelatedSubqueriesAndFromAliasConsistency');
$fnOrmC = $extractFn($ormSrc, 'testCurrencyRateSqlDatabasePopulatorAndCurrencyValueObjectBaselines');
$fnOrmT = $extractFn($ormSrc, 'testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl');

$q1201SweepEocd = str_contains($fnPdf, 'PK\\x05\\x06');

// Q12-02 / Q13-02: real DB Reminder rows (usersIds + future dateStart + strict assertSame(1/0) DB Reminder count on Held & removeEntity)
$q1202Ok = str_contains($fnTz, 'Reminder::ENTITY_TYPE')
    && str_contains($fnTz, "'usersIds'")
    && str_contains($fnTz, "modify('+1 day')")
    && preg_match('/assertSame\(\s*1\s*,/', $fnTz) === 1
    && preg_match('/assertSame\(\s*0\s*,/', $fnTz) === 1
    && str_contains($fnTz, '->count()')
    && str_contains($fnTz, '->removeEntity(');

// Q12-04: check-env.php checks stream_set_timeout, stream_get_contents, loopback fsockopen, and guards tempnam
$q1204CeOk = str_contains($ceSrc, "'stream_set_timeout'")
    && str_contains($ceSrc, "'stream_get_contents'")
    && str_contains($ceSrc, "function_exists('tempnam')")
    && str_contains($ceSrc, '@fsockopen(');

// Q12-05: Dompdf\HtmlComposer composeMain + composeHeaderFooter ACL + MassService withAcl=false (2 files) + scope Forbidden
$q1205Ok = str_contains($fnPdf, 'HtmlComposer::class')
    && str_contains($fnPdf, 'composeMain(')
    && str_contains($fnPdf, 'composeHeaderFooter(')
    && str_contains($fnPdf, 'assertSame(2, $zipNoAcl->numFiles')
    && str_contains($fnPdf, 'pdf-baseline-noacc');

// Q12-06: OrmSelectAndAliasRegressionTest expanded controls
$q1206Ok = str_contains($fnOrmT, "'teamsIds' => [\$team1->getId()]")
    && str_contains($fnOrmT, 'Role::FIELD_FIELD_DATA')
    && str_contains($fnOrmT, "'attribute' => 'teams'")
    && str_contains($fnOrmC, '-0.5')
    && str_contains($fnOrmC, '->get()')
    && str_contains($fnOrmM, "'df'")
    && str_contains($fnOrmM, 'withAccessControlFilter()');

echo json_encode([
    'q1201Runtime' => $q1201RuntimeOk,
    'q1201Eocd' => $q1201SweepEocd,
    'q1202' => $q1202Ok,
    'q1203Token' => $q1203TokenOk,
    'q1204Ce' => $q1204CeOk,
    'q1205' => $q1205Ok,
    'q1206' => $q1206Ok,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat56p = $PSNativeCommandUseErrorActionPreference
        $exit56 = -1; $raw56 = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw56 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe56 $repoRoot $w1Tmp56 $w2Tmp56 2>&1) -join "`n").Trim()
            $exit56 = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat56p }
        $obj56 = if ($exit56 -eq 0 -and $raw56.Contains('{')) { $raw56.Substring($raw56.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $qaDoc56 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc56 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $winSec54Match = [regex]::Match($winDoc56, '(?s)### 5\.4\b.*$')
        $winSec54Text = if ($winSec54Match.Success) { $winSec54Match.Value } else { '' }
        $docs56Ok = ($qaDoc56 -match '(?:5[6-9]|[6-9][0-9])\s*项\s*`?T1\.\.T(?:5[6-9]|[6-9][0-9])`?') `
            -and ($qaDoc56 -match 'stream_set_timeout') -and ($qaDoc56 -match 'stream_get_contents') `
            -and ($winSec54Text -match 'stream_set_timeout') -and ($winSec54Text -match 'stream_get_contents')

        $phpOk56 = ($exit56 -eq 0) -and ($null -ne $obj56) -and [bool]$obj56.q1201Runtime -and [bool]$obj56.q1201Eocd `
            -and [bool]$obj56.q1202 -and [bool]$obj56.q1203Token -and [bool]$obj56.q1204Ce -and [bool]$obj56.q1205 -and [bool]$obj56.q1206

        $ok56 = $ceTimeoutFail56 -and $ceGetContentsFail56 -and $ceTempnamFail56 -and $q1201ScriptsOk -and $t54And55InterpSafe -and $phpOk56 -and $docs56Ok
        Add-HarnessTestResult `
            -Id 'T56-AUDIT-1218' `
            -Name 'AUDIT-1218 Q12-01..Q12-06: Per-worker sys_temp_dir isolation, Event DB Reminder count/afterRemove, live HTTP 200 TOCTOU + T_ENCAPSED_AND_WHITESPACE guard, stream_set_timeout/stream_get_contents/tempnam check-env gates, HtmlComposer/MassService & OrmSelect controls' `
            -Passed $ok56 `
            -Detail "exit=$exit56, ce(to=$ceTimeoutFail56,gc=$ceGetContentsFail56,tn=$ceTempnamFail56), q1201(scr=$q1201ScriptsOk,rt=$($null -ne $obj56 -and $obj56.q1201Runtime),eocd=$($null -ne $obj56 -and $obj56.q1201Eocd)), q1202=$($null -ne $obj56 -and $obj56.q1202), q1203(h=$t54And55InterpSafe,tok=$($null -ne $obj56 -and $obj56.q1203Token)), q1204Ce=$($null -ne $obj56 -and $obj56.q1204Ce), q1205=$($null -ne $obj56 -and $obj56.q1205), q1206=$($null -ne $obj56 -and $obj56.q1206), docs56=$docs56Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t56Dir) { Remove-QaDirectorySafe -Path $t56Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T56-AUDIT-1218' -Name 'AUDIT-1218 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T57: AUDIT-1318 regression gate (Q13-01..Q13-06)
# ---------------------------------------------------------------------------
try {
    $t57Dir = Join-Path $tmpRoot ("t57-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t57Dir -Force | Out-Null
    try {
        $getFnAstText57 = {
            param([string]$FilePath, [string]$FnName)
            $ast57 = [System.Management.Automation.Language.Parser]::ParseFile($FilePath, [ref]$null, [ref]$null)
            $fn57 = $ast57.Find({
                param($node)
                $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $FnName
            }, $true)
            if ($null -eq $fn57) { return '' }
            return $fn57.Extent.Text
        }

        # Q13-01: Per-run sys_temp_dir + TEMP/TMP/TMPDIR isolation across verify-repro, run-live-repros, verify-change live-repro, and Get-QaPhpServerArgs
        $vrFn57 = & $getFnAstText57 (Join-Path $PSScriptRoot 'verify-repro.ps1') 'Invoke-ReproPhpUnit'
        $vcLiveFn57 = & $getFnAstText57 (Join-Path $PSScriptRoot 'verify-change.ps1') 'Invoke-VcLiveBugReproOnPackage'
        $vcSingleFn57 = & $getFnAstText57 (Join-Path $PSScriptRoot 'verify-change.ps1') 'Invoke-VcPhpUnitSingle'
        $vcParFn57 = & $getFnAstText57 (Join-Path $PSScriptRoot 'verify-change.ps1') 'Invoke-VcIntegrationParallel'
        $rlrSrc57 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-live-repros.ps1') -Raw -Encoding UTF8
        $hsSrc57  = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'http-smoke.ps1') -Raw -Encoding UTF8
        $rrSrc57  = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8

        $srvTmpArgsOk57 = $false
        try {
            $srvArgsWithTmp57 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\r.php' -TempDir 'C:\qa-srv-tmp')
            $srvTmpArgsOk57 = ($srvArgsWithTmp57 -contains 'sys_temp_dir=C:\qa-srv-tmp') -and ($srvArgsWithTmp57 -contains 'upload_tmp_dir=C:\qa-srv-tmp')
        }
        catch { $srvTmpArgsOk57 = $false }
        $testSrvCallerTempDirAst57 = {
            param([string]$ScriptPath)
            $astCaller57 = [System.Management.Automation.Language.Parser]::ParseFile($ScriptPath, [ref]$null, [ref]$null)
            $cmds57 = @($astCaller57.FindAll({
                param($node)
                $node -is [System.Management.Automation.Language.CommandAst] -and $node.GetCommandName() -eq 'Get-QaPhpServerArgs'
            }, $true))
            if ($cmds57.Count -eq 0) { return $false }
            foreach ($cmd57 in $cmds57) {
                $elems57 = @($cmd57.CommandElements)
                $boundNonEmpty = $false
                for ($ei = 0; $ei -lt $elems57.Count; $ei++) {
                    if ($elems57[$ei] -is [System.Management.Automation.Language.CommandParameterAst] -and $elems57[$ei].ParameterName -eq 'TempDir') {
                        $valAst = if ($null -ne $elems57[$ei].Argument) { $elems57[$ei].Argument } elseif (($ei + 1) -lt $elems57.Count -and -not ($elems57[$ei + 1] -is [System.Management.Automation.Language.CommandParameterAst])) { $elems57[$ei + 1] } else { $null }
                        if ($null -ne $valAst) {
                            if ($valAst -is [System.Management.Automation.Language.StringConstantExpressionAst]) {
                                if (-not [string]::IsNullOrWhiteSpace($valAst.Value)) { $boundNonEmpty = $true }
                            }
                            elseif ($valAst -is [System.Management.Automation.Language.VariableExpressionAst]) {
                                if ($valAst.VariablePath.UserPath -ne 'null') { $boundNonEmpty = $true }
                            }
                            elseif ($valAst -is [System.Management.Automation.Language.ExpandableStringExpressionAst]) {
                                if (-not [string]::IsNullOrWhiteSpace($valAst.Value)) { $boundNonEmpty = $true }
                            }
                            else {
                                $boundNonEmpty = $true
                            }
                        }
                    }
                }
                if (-not $boundNonEmpty) { return $false }
            }
            return $true
        }
        $srvCallersWired57 = (& $testSrvCallerTempDirAst57 (Join-Path $PSScriptRoot 'http-smoke.ps1')) -and (& $testSrvCallerTempDirAst57 (Join-Path $PSScriptRoot 'run-regression.ps1'))

        $stripPsComments57 = {
            param([string]$Code)
            $toks57 = $null; $errs57 = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Code, [ref]$toks57, [ref]$errs57)
            $sb57 = [System.Text.StringBuilder]::new()
            foreach ($tk in $toks57) {
                if ($tk.Kind -ne [System.Management.Automation.Language.TokenKind]::Comment) {
                    [void]$sb57.Append($tk.Text)
                    [void]$sb57.Append(' ')
                }
            }
            return $sb57.ToString()
        }
        $vrFnCode57 = & $stripPsComments57 $vrFn57
        $vcLiveCode57 = & $stripPsComments57 $vcLiveFn57
        $vcSingleCode57 = & $stripPsComments57 $vcSingleFn57
        $vcParCode57 = & $stripPsComments57 $vcParFn57
        $rlrCode57 = & $stripPsComments57 $rlrSrc57

        $q1301Ok = ($vrFnCode57 -match 'sys_temp_dir=') -and ($vrFnCode57 -match 'env:TEMP') -and ($vrFnCode57 -match 'env:TMP\b') -and ($vrFnCode57 -match 'env:TMPDIR') `
            -and ($vcLiveCode57 -match 'sys_temp_dir=') -and ($vcLiveCode57 -match 'env:TEMP') -and ($vcLiveCode57 -match 'env:TMP\b') -and ($vcLiveCode57 -match 'env:TMPDIR') `
            -and ($vcSingleCode57 -match 'sys_temp_dir=') -and ($vcParCode57 -match 'sys_temp_dir=') `
            -and ($rlrCode57 -match 'sys_temp_dir=') -and ($rlrCode57 -match 'env:TEMP') -and ($rlrCode57 -match 'env:TMP\b') -and ($rlrCode57 -match 'env:TMPDIR') `
            -and $srvTmpArgsOk57 -and $srvCallersWired57

        # Q13-02: Zero self-matching in T56 + execute ACTUAL $extractFinallyBlocks from T54 and T55 against interpolated-string payload
        $hRaw57 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx54Start = $hRaw57.IndexOf('# T54 (')
        $idx55Start = $hRaw57.IndexOf('# T55 (')
        $idx56Start = $hRaw57.IndexOf('# T56:')
        $idx57Start = $hRaw57.IndexOf('# T57:')
        $sec54 = if ($idx54Start -ge 0 -and $idx55Start -gt $idx54Start) { $hRaw57.Substring($idx54Start, $idx55Start - $idx54Start) } else { '' }
        $sec55 = if ($idx55Start -ge 0 -and $idx56Start -gt $idx55Start) { $hRaw57.Substring($idx55Start, $idx56Start - $idx55Start) } else { '' }
        $sec56 = if ($idx56Start -ge 0 -and $idx57Start -gt $idx56Start) { $hRaw57.Substring($idx56Start, $idx57Start - $idx56Start) } else { '' }

        $t56NoSelfMatch57 = ($sec56 -match 'Substring\(') -and ($sec56 -match 'assertSame\\\(\\s\*1') -and ($sec56 -match 'assertSame\\\(\\s\*0') `
            -and ($sec56 -match 'Invoke-VcPhpUnitSingle') -and ($sec56 -match 'Invoke-VcIntegrationParallel')

        $probe57 = Join-Path $t57Dir 'probe-t57.php'
        $sec54Path = Join-Path $t57Dir 'sec54.txt'
        $sec55Path = Join-Path $t57Dir 'sec55.txt'
        [System.IO.File]::WriteAllText($sec54Path, $sec54, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText($sec55Path, $sec55, [System.Text.UTF8Encoding]::new($false))

        [System.IO.File]::WriteAllText($probe57, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$sec54 = (string) file_get_contents($argv[2]);
$sec55 = (string) file_get_contents($argv[3]);

$testActualFinallyClosure = static function (string $secSrc): bool {
    if (preg_match('/(\$extractFinallyBlocks\s*=\s*static function.*?return \$blocks;\s*\};)/s', $secSrc, $m) !== 1) {
        return false;
    }
    $fn = eval($m[1] . ' return $extractFinallyBlocks;');
    if (!is_callable($fn)) {
        return false;
    }
    $synthetic = 'function f() { try {} finally { $s = "$a ->stop( unlink( putenv("; $h = <<<TXT' . "\n" . '->stop( $a unlink( putenv(' . "\n" . 'TXT;' . "\n" . '} }';
    $blocks = $fn($synthetic);
    if (!is_array($blocks) || count($blocks) !== 1 || !isset($blocks[0]['code'])) {
        return false;
    }
    $code = (string) $blocks[0]['code'];
    return !str_contains($code, '->stop(') && !str_contains($code, 'unlink(') && !str_contains($code, 'putenv(');
};

$t54ActualFinOk = $testActualFinallyClosure($sec54);
$t55ActualFinOk = $testActualFinallyClosure($sec55);

$extractFnCode57 = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $count = count($tokens);
    $inFn = false; $started = false; $depth = 0; $out = '';
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
                if ($j < $count && $tokens[$j] === '&') { $j++; }
                if ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $fnName) { $inFn = true; }
            }
            if ($inFn) { $out .= $text; }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) { continue; }
        $out .= $text;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $started = true; }
        elseif ($tok === '}') { $depth--; if ($started && $depth === 0) { return $out; } }
    }
    return '';
};

// Q13-04: AttachmentAndSettingsSecurityRegressionTest all-denied foreign-only Pdf\MassService boundary check (comment-stripped method body)
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$fnPdf57 = $extractFnCode57($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');
$q1304Ok = ($fnPdf57 !== '')
    && str_contains($fnPdf57, '[$foreignAccount->getId()]')
    && str_contains($fnPdf57, '$attCountBeforeForeignOnly')
    && str_contains($fnPdf57, 'Foreign-only Pdf\\\\MassService');

// Q13-05: CascadeDeleteRegressionTest uses 'cascadeRemoval' string literal (comment-stripped method bodies, zero RelationParam::CASCADE_REMOVAL)
$casSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/CascadeDeleteRegressionTest.php');
$fnCas1 = $extractFnCode57($casSrc, 'testMultiLevelCascadeRemovalSiblingIsolationSoftDeletedJoinsAndRestore');
$fnCas2 = $extractFnCode57($casSrc, 'testNonAdminDeleteAndUnlinkEnforceRolePortalRoleAndAccountAcl');
$q1305Ok = ($fnCas1 !== '') && ($fnCas2 !== '')
    && str_contains($fnCas1, "'cascadeRemoval' => true")
    && str_contains($fnCas2, "'cascadeRemoval' => true")
    && !str_contains($fnCas1, 'RelationParam::CASCADE_REMOVAL')
    && !str_contains($fnCas2, 'RelationParam::CASCADE_REMOVAL');

echo json_encode([
    't54Fin' => $t54ActualFinOk,
    't55Fin' => $t55ActualFinOk,
    'q1304' => $q1304Ok,
    'q1305' => $q1305Ok,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat57 = $PSNativeCommandUseErrorActionPreference
        $exit57p = -1; $raw57p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw57p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe57 $repoRoot $sec54Path $sec55Path 2>&1) -join "`n").Trim()
            $exit57p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat57 }
        $obj57 = if ($exit57p -eq 0 -and $raw57p.Contains('{')) { $raw57p.Substring($raw57p.IndexOf('{')) | ConvertFrom-Json } else { $null }

        # Q13-03: check-env.php runtime negative checks for curl_setopt, curl_getinfo, curl_reset
        $checkEnvPhp57 = Join-Path $PSScriptRoot 'check-env.php'
        $runCurlDisabled57 = {
            param([string]$FnName)
            $prevN = $PSNativeCommandUseErrorActionPreference
            $ec = -1; $ro = ''
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $ro = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= -d "disable_functions=$FnName" $checkEnvPhp57 --json --repo-root=$repoRoot 2>&1) -join "`n").Trim()
                $ec = $LASTEXITCODE
            }
            finally { $PSNativeCommandUseErrorActionPreference = $prevN }
            $p = if ($ro.Contains('{')) { try { $ro.Substring($ro.IndexOf('{')) | ConvertFrom-Json } catch { $null } } else { $null }
            return ($ec -ne 0) -and ($null -ne $p) -and ($p.ok -eq $false) -and (@($p.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like 'PHP Extension Capabilities*' -and $_.value -match [regex]::Escape($FnName) }).Count -ge 1)
        }
        $ceCurlSetoptFail57 = & $runCurlDisabled57 'curl_setopt'
        $ceCurlGetinfoFail57 = & $runCurlDisabled57 'curl_getinfo'
        $ceCurlResetFail57 = & $runCurlDisabled57 'curl_reset'
        $q1303RtOk = $ceCurlSetoptFail57 -and $ceCurlGetinfoFail57 -and $ceCurlResetFail57

        # Q13-06: Zero UTF-8 BOM across all QA PowerShell & PHP scripts and QaRegression tests
        $bomCount57 = 0
        $bomTargets57 = @(Get-ChildItem -LiteralPath $PSScriptRoot -Include '*.ps1','*.php' -Recurse -File) + @(Get-ChildItem -LiteralPath (Join-Path $repoRoot 'tests\integration\Espo\QaRegression') -Filter '*.php' -File)
        foreach ($bt57 in $bomTargets57) {
            $b57 = [System.IO.File]::ReadAllBytes($bt57.FullName)
            if ($b57.Length -ge 3 -and $b57[0] -eq 0xEF -and $b57[1] -eq 0xBB -and $b57[2] -eq 0xBF) { $bomCount57++ }
        }
        $q1306BomOk = ($bomCount57 -eq 0)

        $qaDoc57 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc57 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $winSec54m57 = [regex]::Match($winDoc57, '(?s)### 5\.4\b.*$')
        $winSec54t57 = if ($winSec54m57.Success) { $winSec54m57.Value } else { '' }
        $docs57Ok = ($qaDoc57 -match '(?:5[7-9]|[6-9][0-9])\s*项\s*`?T1\.\.T(?:5[7-9]|[6-9][0-9])`?') `
            -and ($qaDoc57 -match 'curl_setopt') -and ($qaDoc57 -match 'curl_getinfo') `
            -and ($winSec54t57 -match 'curl_setopt') -and ($winSec54t57 -match 'curl_getinfo')

        $phpOk57 = ($exit57p -eq 0) -and ($null -ne $obj57) -and [bool]$obj57.t54Fin -and [bool]$obj57.t55Fin -and [bool]$obj57.q1304 -and [bool]$obj57.q1305
        $ok57 = $q1301Ok -and $t56NoSelfMatch57 -and $phpOk57 -and $q1303RtOk -and $q1306BomOk -and $docs57Ok
        Add-HarnessTestResult `
            -Id 'T57-AUDIT-1318' `
            -Name 'AUDIT-1318 Q13-01..Q13-06: Per-run sys_temp_dir across all QA entrypoints, zero self-match T56 + live T54/T55 closure check, full curl_* check-env gates, foreign-only MassService boundary, RelationParam::CASCADE_REMOVAL compat & zero BOM' `
            -Passed $ok57 `
            -Detail "exit=$exit57p, q1301=$q1301Ok(srv=$srvTmpArgsOk57,wired=$srvCallersWired57), q1302(t56=$t56NoSelfMatch57,t54F=$($null -ne $obj57 -and $obj57.t54Fin),t55F=$($null -ne $obj57 -and $obj57.t55Fin)), q1303(setopt=$ceCurlSetoptFail57,getinfo=$ceCurlGetinfoFail57,reset=$ceCurlResetFail57), q1304=$($null -ne $obj57 -and $obj57.q1304), q1305=$($null -ne $obj57 -and $obj57.q1305), q1306Bom0=$q1306BomOk(bom=$bomCount57), docs57=$docs57Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t57Dir) { Remove-QaDirectorySafe -Path $t57Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T57-AUDIT-1318' -Name 'AUDIT-1318 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T58: AUDIT-1518 Q15-01..Q15-04 + #112 cross-branch & zero-fallback mapping + #109 DEV_ENV docs parity
# ---------------------------------------------------------------------------
try {
    $t58Dir = Join-Path $tmpRoot ("t58-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t58Dir -Force | Out-Null
    try {
        # Q15-04: check-env.php runtime negative gates for ZipArchive (disable_classes) & imagecreatetruecolor (disable_functions)
        $checkEnvPhp58 = Join-Path $PSScriptRoot 'check-env.php'
        $runCeNeg58 = {
            param([string]$IniKey, [string]$Val)
            $prevN58 = $PSNativeCommandUseErrorActionPreference
            $ec58 = -1; $ro58 = ''
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $ro58 = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= -d "$IniKey=$Val" $checkEnvPhp58 --json --repo-root=$repoRoot 2>&1) -join "`n").Trim()
                $ec58 = $LASTEXITCODE
            }
            finally { $PSNativeCommandUseErrorActionPreference = $prevN58 }
            $p58 = if ($ro58.Contains('{')) { try { $ro58.Substring($ro58.IndexOf('{')) | ConvertFrom-Json } catch { $null } } else { $null }
            return ($ec58 -ne 0) -and ($null -ne $p58) -and ($p58.ok -eq $false) -and (@($p58.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like 'PHP Extension Capabilities*' -and $_.value -match [regex]::Escape($Val) }).Count -ge 1)
        }
        $ceZipFail58 = & $runCeNeg58 'disable_classes' 'ZipArchive'
        $ceImgCreateFail58 = & $runCeNeg58 'disable_functions' 'imagecreatetruecolor'
        $q1504RtOk = $ceZipFail58 -and $ceImgCreateFail58

        # Q15-01 (live child process sys_temp_dir inheritance) + Q15-02 (AST metadata->save() #[NoTransaction] + finally cleanup) + Q15-03 (T55/T57 bypass rejection)
        $iniTmp58 = Join-Path $t58Dir 'ini-tmp'
        $wrkTmp58 = Join-Path $t58Dir 'worker-tmp'
        New-Item -ItemType Directory -Path $iniTmp58 -Force | Out-Null
        New-Item -ItemType Directory -Path $wrkTmp58 -Force | Out-Null
        $customIni58 = Join-Path $t58Dir 'custom.ini'
        $iniTmpSlash = $iniTmp58.Replace('\', '/')
        [System.IO.File]::WriteAllText($customIni58, "sys_temp_dir = `"$iniTmpSlash`"`n", [System.Text.UTF8Encoding]::new($false))

        $hRaw58 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx55s58 = $hRaw58.IndexOf('# T55 (')
        $idx56s58 = $hRaw58.IndexOf('# T56:')
        $idx57s58 = $hRaw58.IndexOf('# T57:')
        $idx58s58 = $hRaw58.IndexOf('# T58:')
        $sec55_58 = if ($idx55s58 -ge 0 -and $idx56s58 -gt $idx55s58) { $hRaw58.Substring($idx55s58, $idx56s58 - $idx55s58) } else { '' }
        $sec57_58 = if ($idx57s58 -ge 0 -and $idx58s58 -gt $idx57s58) { $hRaw58.Substring($idx57s58, $idx58s58 - $idx57s58) } else { '' }
        $sec55Path58 = Join-Path $t58Dir 'sec55.txt'
        $sec57Path58 = Join-Path $t58Dir 'sec57.txt'
        [System.IO.File]::WriteAllText($sec55Path58, $sec55_58, [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText($sec57Path58, $sec57_58, [System.Text.UTF8Encoding]::new($false))

        # Q15-03 PS AST check on T57: strip PS comments via Parser::ParseInput before verifying CommandAst & token_get_all
        $toks58c = $null; $errs58c = $null
        $null = [System.Management.Automation.Language.Parser]::ParseInput($sec57_58, [ref]$toks58c, [ref]$errs58c)
        $sb58c = [System.Text.StringBuilder]::new()
        foreach ($tk in $toks58c) {
            if ($tk.Kind -ne [System.Management.Automation.Language.TokenKind]::Comment) {
                [void]$sb58c.Append($tk.Text)
                [void]$sb58c.Append(' ')
            }
        }
        $sec57Code58 = $sb58c.ToString()
        $t57AstWiredOk58 = ($sec57Code58 -match 'CommandAst') -and (-not ($sec57Code58 -match 'Get-QaPhpServerArgs\[\\\^\\r\\n\]\*-TempDir')) -and ($sec57Code58 -match 'token_get_all')

        $probe58 = Join-Path $t58Dir 'probe-t58.php'
        $childEcho58 = Join-Path $t58Dir 'child-echo.php'
        [System.IO.File]::WriteAllText($childEcho58, '<?php echo sys_get_temp_dir();', [System.Text.UTF8Encoding]::new($false))
        [System.IO.File]::WriteAllText($probe58, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$customIni = $argv[2];
$workerTmp = $argv[3];
$childEcho = $argv[4];
$sec55 = (string) file_get_contents($argv[5]);
$sec57 = (string) file_get_contents($argv[6]);

require $repoRoot . '/vendor/autoload.php';
use Symfony\Component\Process\Process;

// 1. Q15-01 runtime proof: parent with -c customIni -d sys_temp_dir=workerTmp calls buildWorkerCommand() -> child sys_get_temp_dir() MUST equal workerTmp
$parentSnippet = sprintf(
    'require %s; $cmd = tests\integration\Espo\QaRegression\MultiProcessConcurrentWriteRegressionTest::buildWorkerCommand(%s, %s); $p = new Symfony\Component\Process\Process($cmd); $p->mustRun(); echo trim($p->getOutput());',
    var_export($repoRoot . '/vendor/autoload.php', true),
    var_export($childEcho, true),
    var_export($childEcho, true)
);
$parentProc = new Process([
    PHP_BINARY, '-c', $customIni,
    '-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=',
    '-d', 'sys_temp_dir=' . $workerTmp,
    '-r', $parentSnippet,
]);
$parentProc->run();
$childTmpRaw = $parentProc->isSuccessful() ? trim($parentProc->getOutput()) : '';
$normPath = static fn (string $p): string => strtolower(rtrim(str_replace('\\', '/', $p), '/'));
$q1501Ok = $parentProc->isSuccessful() && $childTmpRaw !== '' && ($normPath($childTmpRaw) === $normPath($workerTmp));

// 2. Q15-02 AST/token check across ALL QaRegression/*.php tests that call $metadata->save() (directly or via helper)
$q1502Violations = [];
$qaDir = $repoRoot . '/tests/integration/Espo/QaRegression';
foreach (glob($qaDir . '/*.php') ?: [] as $file) {
    $src = (string) file_get_contents($file);
    $tokens = token_get_all($src);
    $n = count($tokens);
    $methods = [];
    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];
        if (!is_array($tok) || $tok[0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
            continue;
        }
        $fnName = $tokens[$j][1];
        // Scan backwards for visibility & #[NoTransaction] attribute on this method
        $hasNoTx = false;
        $isPublic = false;
        $k = $i - 1;
        while ($k >= 0) {
            $bt = $tokens[$k];
            if (is_array($bt)) {
                if ($bt[0] === T_PUBLIC) { $isPublic = true; $k--; continue; }
                if (in_array($bt[0], [T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $k--; continue; }
                if ($bt[0] === T_STRING && $bt[1] === 'NoTransaction') { $hasNoTx = true; $k--; continue; }
                if ($bt[0] === T_ATTRIBUTE) { $k--; continue; }
                if (in_array($bt[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && str_ends_with($bt[1], 'NoTransaction')) { $hasNoTx = true; $k--; continue; }
                break;
            }
            if ($bt === ']' || $bt === '[' || $bt === '(' || $bt === ')') { $k--; continue; }
            break;
        }
        // Extract method body (code-only & code+strings, comments stripped) and associate each try block with its finally
        $body = '';
        $codeOnly = '';
        $started = false;
        $depth = 0;
        $tryFinPairs = [];
        $p = $j;
        while ($p < $n) {
            $t = $tokens[$p];
            $id = is_array($t) ? $t[0] : null;
            $tx = is_array($t) ? $t[1] : $t;
            if (!$started) {
                if ($t === '{') { $started = true; $depth = 1; }
                elseif ($t === ';') { break; }
                $p++;
                continue;
            }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $body .= $tx;
                $codeOnly .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($id === T_TRY) {
                // Capture this try block's codeOnly and its directly matching finally block (if any)
                $q = $p + 1;
                while ($q < $n && $tokens[$q] !== '{') { $q++; }
                if ($q < $n) {
                    $td = 0; $tc = '';
                    for (; $q < $n; $q++) {
                        $tt = $tokens[$q];
                        $tid = is_array($tt) ? $tt[0] : null;
                        $ttx = is_array($tt) ? $tt[1] : $tt;
                        if ($tt === '{' || $tid === T_CURLY_OPEN || $tid === T_DOLLAR_OPEN_CURLY_BRACES) { $td++; }
                        elseif ($tt === '}') { $td--; }
                        if ($tid !== T_COMMENT && $tid !== T_DOC_COMMENT) {
                            $tc .= ($tid === T_CONSTANT_ENCAPSED_STRING || $tid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ttx;
                        }
                        if ($td === 0) { $q++; break; }
                    }
                    // Skip any catch (...) { ... } clauses attached to this try
                    while ($q < $n) {
                        while ($q < $n && is_array($tokens[$q]) && in_array($tokens[$q][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $q++; }
                        if ($q < $n && is_array($tokens[$q]) && $tokens[$q][0] === T_CATCH) {
                            while ($q < $n && $tokens[$q] !== '{') { $q++; }
                            $cd = 0;
                            for (; $q < $n; $q++) {
                                $ct = $tokens[$q];
                                $cid = is_array($ct) ? $ct[0] : null;
                                if ($ct === '{' || $cid === T_CURLY_OPEN || $cid === T_DOLLAR_OPEN_CURLY_BRACES) { $cd++; }
                                elseif ($ct === '}') { $cd--; }
                                if ($cd === 0) { $q++; break; }
                            }
                            continue;
                        }
                        break;
                    }
                    if ($q < $n && is_array($tokens[$q]) && $tokens[$q][0] === T_FINALLY) {
                        while ($q < $n && $tokens[$q] !== '{') { $q++; }
                        if ($q < $n) {
                            $fd = 0; $fc = '';
                            for (; $q < $n; $q++) {
                                $ft = $tokens[$q];
                                $fid = is_array($ft) ? $ft[0] : null;
                                $ftx = is_array($ft) ? $ft[1] : $ft;
                                if ($ft === '{' || $fid === T_CURLY_OPEN || $fid === T_DOLLAR_OPEN_CURLY_BRACES) { $fd++; }
                                elseif ($ft === '}') { $fd--; }
                                if ($fid !== T_COMMENT && $fid !== T_DOC_COMMENT) {
                                    $fc .= ($fid === T_CONSTANT_ENCAPSED_STRING || $fid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ftx;
                                }
                                if ($fd === 0) { break; }
                            }
                            $tryFinPairs[] = ['try' => $tc, 'finally' => $fc];
                        }
                    }
                }
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
            $p++;
        }
        $methods[$fnName] = [
            'isPublic' => $isPublic,
            'hasNoTx' => $hasNoTx,
            'codeOnly' => $codeOnly,
            'body' => $body,
            'tryFinPairs' => $tryFinPairs,
        ];
    }
    $metaHelpers = [];
    foreach ($methods as $mName => $mInfo) {
        $savesMeta = (preg_match('/\$(?:metadata|meta|cleanupMeta)\s*->\s*(?:save|saveCustom)\s*\(/', $mInfo['codeOnly']) === 1)
            || (preg_match('/getMetadata\s*\(\s*\)\s*->\s*(?:save|saveCustom)\s*\(/', $mInfo['codeOnly']) === 1);
        if (!$mInfo['isPublic'] && $savesMeta && str_contains($mInfo['codeOnly'], '->set(')) {
            $metaHelpers[$mName] = preg_match('/reCreateApplication\s*\((?![^)]*reuse\s*:\s*true)/', $mInfo['codeOnly']) === 1;
        }
    }
    foreach ($methods as $mName => $mInfo) {
        if (!$mInfo['isPublic'] || !str_starts_with($mName, 'test')) {
            continue;
        }
        $directMetaSave = (preg_match('/\$(?:metadata|meta)\s*->\s*(?:save|saveCustom)\s*\(/', $mInfo['codeOnly']) === 1)
            || (preg_match('/getMetadata\s*\(\s*\)\s*->\s*(?:save|saveCustom)\s*\(/', $mInfo['codeOnly']) === 1);
        $helperMetaSave = false;
        $helperReCreate = false;
        $matchedHelperNames = [];
        foreach ($metaHelpers as $hName => $hReCreate) {
            if (str_contains($mInfo['codeOnly'], '->' . $hName . '(')) {
                $helperMetaSave = true;
                $matchedHelperNames[] = $hName;
                if ($hReCreate) { $helperReCreate = true; }
            }
        }
        if (!$directMetaSave && !$helperMetaSave) {
            continue;
        }
        $callsReCreate = (preg_match('/reCreateApplication\s*\((?![^)]*reuse\s*:\s*true)/', $mInfo['codeOnly']) === 1) || $helperReCreate;
        if ($callsReCreate && !$mInfo['hasNoTx']) {
            $q1502Violations[] = basename($file) . '::' . $mName . ':missing-NoTransaction';
        }
        $outerFinBlocks = [];
        foreach ($mInfo['tryFinPairs'] as $pair) {
            $tryHasSave = (preg_match('/\$(?:metadata|meta)\s*->\s*(?:save|saveCustom)\s*\(/', $pair['try']) === 1)
                || (preg_match('/getMetadata\s*\(\s*\)\s*->\s*(?:save|saveCustom)\s*\(/', $pair['try']) === 1);
            if (!$tryHasSave) {
                foreach ($matchedHelperNames as $hName) {
                    if (str_contains($pair['try'], '->' . $hName . '(')) {
                        $tryHasSave = true;
                        break;
                    }
                }
            }
            if ($tryHasSave) {
                $outerFinBlocks[] = $pair['finally'];
            }
        }
        $hasCleanupFin = false;
        foreach ($outerFinBlocks as $fc) {
            $hasDirectCleanup = str_contains($fc, '->delete(') && str_contains($fc, '->save(') && str_contains($fc, 'clearCache(');
            $hasHelperCleanup = str_contains($fc, 'disableCascadeRemoval(');
            if ($hasDirectCleanup || $hasHelperCleanup) {
                $hasCleanupFin = true;
                break;
            }
        }
        if (!$hasCleanupFin) {
            $q1502Violations[] = basename($file) . '::' . $mName . ':missing-finally-metadata-cleanup';
        }
    }
}
$q1502Ok = count($q1502Violations) === 0;

// 3. Q15-03: T55 $httpPutenvGuarded must require putenv( in $b['code'], and T57 q1304/q1305 must strip comments via token_get_all
$t55PutenvStrict = str_contains($sec55, "str_contains(\$b['code'], 'putenv(')");
$t57TokenStrict = str_contains($sec57, 'T_COMMENT') && str_contains($sec57, 'T_DOC_COMMENT') && !str_contains($sec57, "str_contains(\$attSrc, 'foreign-only')");

// 4. Cross-branch alignment checks scoped strictly to comment-stripped target test methods
$extractMethod58 = static function (string $src, string $fnName): string {
    $toks = token_get_all($src);
    $cnt = count($toks);
    $in = false; $st = false; $dp = 0; $out = '';
    for ($i = 0; $i < $cnt; $i++) {
        $tk = $toks[$i];
        $tid = is_array($tk) ? $tk[0] : null;
        $ttx = is_array($tk) ? $tk[1] : $tk;
        if (!$in) {
            if ($tid === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $cnt && is_array($toks[$j]) && in_array($toks[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
                if ($j < $cnt && $toks[$j] === '&') { $j++; }
                if ($j < $cnt && is_array($toks[$j]) && $toks[$j][0] === T_STRING && $toks[$j][1] === $fnName) { $in = true; }
            }
            if ($in) { $out .= $ttx; }
            continue;
        }
        if ($tid === T_COMMENT || $tid === T_DOC_COMMENT) { continue; }
        $out .= $ttx;
        if ($tk === '{' || $tid === T_CURLY_OPEN || $tid === T_DOLLAR_OPEN_CURLY_BRACES) { $dp++; $st = true; }
        elseif ($tk === '}') { $dp--; if ($st && $dp === 0) { return $out; } }
    }
    return '';
};
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$dupSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');
$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$fnAtt58 = $extractMethod58($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');
$fnDup58 = $extractMethod58($dupSrc, 'testMergeActionEntrypointEnforcesEditScopePayloadValidationFieldAclAssignmentAndMultiSource');
$fnOrm58 = $extractMethod58($ormSrc, 'testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl');
$crossBranchOk = ($fnAtt58 !== '') && ($fnDup58 !== '') && ($fnOrm58 !== '')
    && (preg_match('/catch\s*\(\s*(?:RuntimeException\s*\|\s*NotFound|NotFound\s*\|\s*RuntimeException)\s+\$e\s*\)/', $fnAtt58) === 1)
    && (substr_count($fnDup58, 'Table::ACTION_STREAM => Table::LEVEL_ALL') >= 2)
    && (preg_match('/catch\s*\(\s*(?:BadRequest\s*\|\s*Forbidden|Forbidden\s*\|\s*BadRequest)\s+\$e\s*\)/', $fnOrm58) === 1);

echo json_encode([
    'q1501' => $q1501Ok,
    'childTmp' => $childTmpRaw,
    'q1502' => $q1502Ok,
    'q1502Violations' => $q1502Violations,
    't55PutenvStrict' => $t55PutenvStrict,
    't57TokenStrict' => $t57TokenStrict,
    'crossBranch' => $crossBranchOk,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat58p = $PSNativeCommandUseErrorActionPreference
        $exit58p = -1; $raw58p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw58p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe58 $repoRoot $customIni58 $wrkTmp58 $childEcho58 $sec55Path58 $sec57Path58 2>&1) -join "`n").Trim()
            $exit58p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat58p }
        $obj58 = if ($exit58p -eq 0 -and $raw58p.Contains('{')) { $raw58p.Substring($raw58p.IndexOf('{')) | ConvertFrom-Json } else { $null }

        # Zero-fallback impact mappings for Merge.php, RecordTree/CategoryTree, GlobalSearch
        $vcPath58 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve58 = Get-AstFunctionDefinition -ScriptPath $vcPath58 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve58) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve58.Extent.Text
        $hasMapped58 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb58 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mMerge58 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Action/Actions/Merge.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mTree1_58 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Services/RecordTree.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mTree2_58 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Controllers/RecordTree.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mGs58 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/GlobalSearch/Service.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot

        $vcMapOk58 = (& $noFb58 $mMerge58) -and (& $hasMapped58 $mMerge58 'QaRegression/DuplicateMergeRegressionTest.php') `
            -and (& $noFb58 $mTree1_58) -and (& $hasMapped58 $mTree1_58 'QaRegression/OrmSelectAndAliasRegressionTest.php') -and (& $hasMapped58 $mTree1_58 'QaRegression/AclPermissionRegressionTest.php') `
            -and (& $noFb58 $mTree2_58) -and (& $hasMapped58 $mTree2_58 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb58 $mGs58) -and (& $hasMapped58 $mGs58 'QaRegression/OrmSelectAndAliasRegressionTest.php')

        $qaDoc58 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc58 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $winSec54m58 = [regex]::Match($winDoc58, '(?s)### 5\.4\b.*$')
        $winSec54t58 = if ($winSec54m58.Success) { $winSec54m58.Value } else { '' }
        $docs58Ok = ($qaDoc58 -match '(?:5[8-9]|[6-9][0-9])\s*项\s*`?T1\.\.T(?:5[8-9]|[6-9][0-9])`?') `
            -and ($qaDoc58 -match 'ZipArchive') -and ($qaDoc58 -match 'imagecreatetruecolor') `
            -and ($qaDoc58 -match 'FULLTEXT') -and ($qaDoc58 -match 'NoTransaction') `
            -and ($winSec54t58 -match 'ZipArchive') -and ($winSec54t58 -match 'imagecreatetruecolor') `
            -and ($winDoc58 -match '34602222fa') -and ($winDoc58 -match 'FULLTEXT') -and ($winDoc58 -match '\$startLevel') -and ($winDoc58 -match 'PDO::FETCH_ASSOC')

        $phpOk58 = ($exit58p -eq 0) -and ($null -ne $obj58) -and [bool]$obj58.q1501 -and [bool]$obj58.q1502 `
            -and [bool]$obj58.t55PutenvStrict -and [bool]$obj58.t57TokenStrict -and [bool]$obj58.crossBranch
        $ok58 = $q1504RtOk -and $t57AstWiredOk58 -and $phpOk58 -and $vcMapOk58 -and $docs58Ok
        $violStr = if ($null -ne $obj58 -and $null -ne $obj58.q1502Violations) { (@($obj58.q1502Violations) -join ';') } else { 'n/a' }
        Add-HarnessTestResult `
            -Id 'T58-AUDIT-1518' `
            -Name 'AUDIT-1518 Q15-01..Q15-04 + #112 cross-branch/zero-fallback mapping + #109 DEV_ENV docs parity' `
            -Passed $ok58 `
            -Detail "exit=$exit58p, q1501=$($null -ne $obj58 -and $obj58.q1501), q1502=$($null -ne $obj58 -and $obj58.q1502)[$violStr], q1503(t55=$($null -ne $obj58 -and $obj58.t55PutenvStrict),t57Ast=$t57AstWiredOk58,t57Tok=$($null -ne $obj58 -and $obj58.t57TokenStrict)), q1504(zip=$ceZipFail58,img=$ceImgCreateFail58), crossBranch=$($null -ne $obj58 -and $obj58.crossBranch), vcMap=$vcMapOk58, docs58=$docs58Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t58Dir) { Remove-QaDirectorySafe -Path $t58Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T58-AUDIT-1518' -Name 'AUDIT-1518 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T59: AUDIT-2152 Q21-01..Q21-05 + #114 fields/*.json & Email/TextFilter->GlobalSearch zero-fallback mapping
# ---------------------------------------------------------------------------
try {
    $t59Dir = Join-Path $tmpRoot ("t59-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t59Dir -Force | Out-Null
    try {
        $stripPsComments59 = {
            param([string]$Code)
            $toks59 = $null; $errs59 = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Code, [ref]$toks59, [ref]$errs59)
            $sb59 = [System.Text.StringBuilder]::new()
            foreach ($tk in $toks59) {
                if ($tk.Kind -ne [System.Management.Automation.Language.TokenKind]::Comment) {
                    [void]$sb59.Append($tk.Text)
                    [void]$sb59.Append(' ')
                }
            }
            return $sb59.ToString()
        }

        $hRaw59 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx57s59 = $hRaw59.IndexOf('# T57:')
        $idx58s59 = $hRaw59.IndexOf('# T58:')
        $idx59s59 = $hRaw59.IndexOf('# T59:')
        $sec57_59 = if ($idx57s59 -ge 0 -and $idx58s59 -gt $idx57s59) { $hRaw59.Substring($idx57s59, $idx58s59 - $idx57s59) } else { '' }
        $sec58_59 = if ($idx58s59 -ge 0 -and $idx59s59 -gt $idx58s59) { $hRaw59.Substring($idx58s59, $idx59s59 - $idx58s59) } else { '' }
        $sec57Code59 = & $stripPsComments59 $sec57_59
        $sec58Code59 = & $stripPsComments59 $sec58_59

        # Q21-03: T57 $q1301Ok and T58 $t57AstWiredOk58 must strip PS comments via Parser::ParseInput; -TempDir AST must reject $null
        $q2103Ok = ($sec57Code59 -match 'ParseInput') -and ($sec57Code59 -match 'TokenKind\s*\]\s*::\s*Comment') `
            -and ($sec57Code59 -match 'VariableExpressionAst') `
            -and ($sec58Code59 -match 'ParseInput') -and ($sec58Code59 -match 'TokenKind\s*\]\s*::\s*Comment')

        $sec58Path59 = Join-Path $t59Dir 'sec58.txt'
        [System.IO.File]::WriteAllText($sec58Path59, $sec58Code59, [System.Text.UTF8Encoding]::new($false))

        $probe59 = Join-Path $t59Dir 'probe-t59.php'
        [System.IO.File]::WriteAllText($probe59, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$sec58 = (string) file_get_contents($argv[2]);

$extractFnCode = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $n = count($tokens);
    $inFn = false; $started = false; $depth = 0; $out = '';
    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $tx = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
                if ($j < $n && $tokens[$j] === '&') { $j++; }
                if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $fnName) { $inFn = true; }
            }
            if ($inFn) { $out .= $tx; }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) { continue; }
        $out .= $tx;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $started = true; }
        elseif ($tok === '}') { $depth--; if ($started && $depth === 0) { return $out; } }
    }
    return '';
};

// Q21-01: T58 Q15-02 requires ->save( inside finally, outer try enclosing metadata save, and getMetadata()->save( / saveCustom( helpers
$q2101Ok = str_contains($sec58, "str_contains(\$fc, '->save(')")
    && str_contains($sec58, 'saveCustom')
    && str_contains($sec58, 'outerFinBlocks');

// Q21-02: T58 $crossBranchOk uses comment-stripped per-method extraction (no raw file-wide $attSrc/$dupSrc/$ormSrc checks)
$q2102Ok = !str_contains($sec58, 'substr_count($dupSrc,')
    && str_contains($sec58, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines')
    && str_contains($sec58, 'testMergeActionEntrypointEnforcesEditScopePayloadValidationFieldAclAssignmentAndMultiSource')
    && str_contains($sec58, 'testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl');

// Q21-04: Exact exception message verification in AttachmentAndSettingsSecurityRegressionTest & OrmSelectAndAliasRegressionTest
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$fnAtt = $extractFnCode($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');
$fnOrm = $extractFnCode($ormSrc, 'testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl');
$q2104Ok = ($fnAtt !== '') && ($fnOrm !== '')
    && str_contains($fnAtt, "'Could not open'")
    && str_contains($fnAtt, "'No records found'")
    && str_contains($fnOrm, "Not supported link 'teams' in where item.")
    && str_contains($fnOrm, "Bad relation 'teams' in where.");

// Q21-05 + Q23-01: Dynamically scan ALL QaRegression/*.php methods using $metadataSaved so $metadataSaved = true MUST precede $metadata->save(), and CascadeDeleteOrphan unconditionally cleans up in finally
$q2105Bad = [];
$q2105Scanned = 0;
foreach (glob($repoRoot . '/tests/integration/Espo/QaRegression/*.php') ?: [] as $qrPath) {
    $bn = basename($qrPath);
    $src = (string) file_get_contents($qrPath);
    $toks = token_get_all($src);
    $cnt = count($toks);
    for ($ti = 0; $ti < $cnt; $ti++) {
        if (!is_array($toks[$ti]) || $toks[$ti][0] !== T_FUNCTION) { continue; }
        $tj = $ti + 1;
        while ($tj < $cnt && is_array($toks[$tj]) && in_array($toks[$tj][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $tj++; }
        if ($tj < $cnt && $toks[$tj] === '&') { $tj++; }
        if ($tj >= $cnt || !is_array($toks[$tj]) || $toks[$tj][0] !== T_STRING) { continue; }
        $mName = $toks[$tj][1];
        $fn = $extractFnCode($src, $mName);
        if (!str_contains($fn, '$metadataSaved')) { continue; }
        $q2105Scanned++;
        $saveOffset = 0;
        $saveCount = 0;
        $methodBad = false;
        while (($posSave = strpos($fn, '$metadata->save(', $saveOffset)) !== false) {
            $saveCount++;
            $beforeSave = substr($fn, 0, $posSave);
            $lastTrue = strrpos($beforeSave, '$metadataSaved = true;');
            $lastFalse = strrpos($beforeSave, '$metadataSaved = false;');
            if ($lastTrue === false || ($lastFalse !== false && $lastFalse > $lastTrue)) {
                $methodBad = true;
                break;
            }
            $saveOffset = $posSave + 16;
        }
        if ($saveCount === 0 || $methodBad) {
            $q2105Bad[] = $bn . '::' . $mName;
        }
    }
}
if ($q2105Scanned < 7) {
    $q2105Bad[] = 'scanned_too_few:' . $q2105Scanned;
}
$orphanSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/CascadeDeleteOrphanRegressionTest.php');
foreach ([
    'testMultiLevelCascadeDeleteAndRawSqlAuditOfChildAndJunctionTables',
    'testRestoreDeletedIsolatesPreviouslyDeletedChildrenAndResetsDeleteId',
    'testHardDeleteFromDbAndCleanupJobPurgeOrphansCleanly',
    'testUnauthorizedNonAdminDeleteIsBlockedWithoutPartialCascadeOrOrphans',
    'testCleanupJobDoesNotPurgeAgedSoftDeletedRecordsWhenCleanupDeletedRecordsDisabled',
    'testCascadeDiamondAndMutualCycleGraphsTerminateCleanlyWithoutPartialDelete',
] as $orphanMethod) {
    $fn = $extractFnCode($orphanSrc, $orphanMethod);
    if (!str_contains($fn, 'finally') || !str_contains($fn, 'disableCascadeRemoval(') || str_contains($fn, '$cascadeSaved')) {
        $q2105Bad[] = 'CascadeDeleteOrphanRegressionTest.php::' . $orphanMethod;
    }
}
$q2105Ok = count($q2105Bad) === 0;

echo json_encode([
    'q2101' => $q2101Ok,
    'q2102' => $q2102Ok,
    'q2104' => $q2104Ok,
    'q2105' => $q2105Ok,
    'q2105Bad' => $q2105Bad,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat59p = $PSNativeCommandUseErrorActionPreference
        $exit59p = -1; $raw59p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw59p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe59 $repoRoot $sec58Path59 2>&1) -join "`n").Trim()
            $exit59p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat59p }
        $obj59 = if ($exit59p -eq 0 -and $raw59p.Contains('{')) { $raw59p.Substring($raw59p.IndexOf('{')) | ConvertFrom-Json } else { $null }

        # #114 zero-fallback impact mappings: Resources/metadata/fields/*.json & Classes/Select/Email/ -> GlobalSearch
        $vcPath59 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve59 = Get-AstFunctionDefinition -ScriptPath $vcPath59 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve59) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve59.Extent.Text
        $hasMapped59 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb59 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mPhone59 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Resources/metadata/fields/phone.json') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mEmailTf59 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/Select/Email/TextFilter.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $vcMapOk59 = (& $noFb59 $mPhone59) `
            -and (& $hasMapped59 $mPhone59 'Core/Select/SelectBuilderTest.php') `
            -and (& $hasMapped59 $mPhone59 'GlobalSearch/GlobalSearchTest.php') `
            -and (& $hasMapped59 $mPhone59 'QaRegression/AclPermissionRegressionTest.php') `
            -and (& $hasMapped59 $mPhone59 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $noFb59 $mEmailTf59) `
            -and (& $hasMapped59 $mEmailTf59 'GlobalSearch/GlobalSearchTest.php')

        $qaDoc59 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $docs59Ok = ($qaDoc59 -match '(?:59|[6-9][0-9])\s*项\s*`?T1\.\.T(?:59|[6-9][0-9])`?')

        $phpOk59 = ($exit59p -eq 0) -and ($null -ne $obj59) -and [bool]$obj59.q2101 -and [bool]$obj59.q2102 -and [bool]$obj59.q2104 -and [bool]$obj59.q2105
        $ok59 = $q2103Ok -and $phpOk59 -and $vcMapOk59 -and $docs59Ok
        $bad2105Str = if ($null -ne $obj59 -and $null -ne $obj59.q2105Bad) { (@($obj59.q2105Bad) -join ';') } else { 'n/a' }
        Add-HarnessTestResult `
            -Id 'T59-AUDIT-2152' `
            -Name 'AUDIT-2152 Q21-01..Q21-05 (outer try/finally ->save(), tokenized crossBranch & PS comment stripping, exact exception messages, pre-save flag) + #114 fields/*.json & Email/TextFilter->GlobalSearch mapping' `
            -Passed $ok59 `
            -Detail "exit=$exit59p, q2101=$($null -ne $obj59 -and $obj59.q2101), q2102=$($null -ne $obj59 -and $obj59.q2102), q2103=$q2103Ok, q2104=$($null -ne $obj59 -and $obj59.q2104), q2105=$($null -ne $obj59 -and $obj59.q2105)[$bad2105Str], vcMap=$vcMapOk59, docs59=$docs59Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t59Dir) { Remove-QaDirectorySafe -Path $t59Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T59-AUDIT-2152' -Name 'AUDIT-2152 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T60: AUDIT-2252 (BUG-53 $rootMetadata->init() reload) + Wave-D real MariaDB baselines (RecordTree, ArrayValue, GlobalSearch, Merge) + #116 DEV_ENV docs parity
# ---------------------------------------------------------------------------
try {
    $t60Dir = Join-Path $tmpRoot ("t60-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t60Dir -Force | Out-Null
    try {
        $probe60 = Join-Path $t60Dir 'probe-t60.php'
        [System.IO.File]::WriteAllText($probe60, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$extractFnInfo = static function (string $src, string $fnName): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];
        if (!is_array($tok) || $tok[0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $fnName) { continue; }
        $hasNoTx = false;
        $k = $i - 1;
        while ($k >= 0) {
            $bt = $tokens[$k];
            if (is_array($bt)) {
                if (in_array($bt[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ATTRIBUTE], true)) { $k--; continue; }
                if (($bt[0] === T_STRING && $bt[1] === 'NoTransaction') || (in_array($bt[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && str_ends_with($bt[1], 'NoTransaction'))) { $hasNoTx = true; $k--; continue; }
                break;
            }
            if ($bt === ']' || $bt === '[' || $bt === '(' || $bt === ')') { $k--; continue; }
            break;
        }
        $out = ''; $codeOnly = ''; $finBlocks = []; $outerFinBlocks = []; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p];
            $id = is_array($t) ? $t[0] : null;
            $tx = is_array($t) ? $t[1] : $t;
            if (!$started) {
                if ($t === '{') { $started = true; $depth = 1; }
                elseif ($t === ';') { break; }
                continue;
            }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $out .= $tx;
                $codeOnly .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($id === T_TRY) {
                $q = $p + 1;
                while ($q < $n && $tokens[$q] !== '{') { $q++; }
                if ($q < $n) {
                    $td = 0; $tryCode = '';
                    for (; $q < $n; $q++) {
                        $tt = $tokens[$q]; $tid = is_array($tt) ? $tt[0] : null; $ttx = is_array($tt) ? $tt[1] : $tt;
                        if ($tt === '{' || $tid === T_CURLY_OPEN || $tid === T_DOLLAR_OPEN_CURLY_BRACES) { $td++; }
                        elseif ($tt === '}') { $td--; }
                        if ($tid !== T_COMMENT && $tid !== T_DOC_COMMENT) {
                            $tryCode .= ($tid === T_CONSTANT_ENCAPSED_STRING || $tid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ttx;
                        }
                        if ($td === 0) { break; }
                    }
                    $r = $q + 1;
                    while ($r < $n) {
                        while ($r < $n && is_array($tokens[$r]) && in_array($tokens[$r][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $r++; }
                        if ($r < $n && is_array($tokens[$r]) && $tokens[$r][0] === T_CATCH) {
                            while ($r < $n && $tokens[$r] !== '{') { $r++; }
                            $cd = 0;
                            for (; $r < $n; $r++) {
                                $ct = $tokens[$r]; $cid = is_array($ct) ? $ct[0] : null;
                                if ($ct === '{' || $cid === T_CURLY_OPEN || $cid === T_DOLLAR_OPEN_CURLY_BRACES) { $cd++; }
                                elseif ($ct === '}') { $cd--; if ($cd === 0) { $r++; break; } }
                            }
                            continue;
                        }
                        break;
                    }
                    if ($r < $n && is_array($tokens[$r]) && $tokens[$r][0] === T_FINALLY) {
                        while ($r < $n && $tokens[$r] !== '{') { $r++; }
                        if ($r < $n) {
                            $fd = 0; $fc = ''; $fr = '';
                            for (; $r < $n; $r++) {
                                $ft = $tokens[$r]; $fid = is_array($ft) ? $ft[0] : null; $ftx = is_array($ft) ? $ft[1] : $ft;
                                if ($ft === '{' || $fid === T_CURLY_OPEN || $fid === T_DOLLAR_OPEN_CURLY_BRACES) { $fd++; }
                                elseif ($ft === '}') { $fd--; }
                                if ($fid !== T_COMMENT && $fid !== T_DOC_COMMENT) {
                                    $fr .= $ftx;
                                    $fc .= ($fid === T_CONSTANT_ENCAPSED_STRING || $fid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ftx;
                                }
                                if ($fd === 0) { break; }
                            }
                            $outerFinBlocks[] = ['tryCode' => $tryCode, 'finCode' => $fc, 'finRaw' => $fr];
                        }
                    }
                }
            }
            if ($id === T_FINALLY) {
                $q = $p + 1;
                while ($q < $n && $tokens[$q] !== '{') { $q++; }
                if ($q < $n) {
                    $fd = 0; $fc = ''; $fr = '';
                    for (; $q < $n; $q++) {
                        $ft = $tokens[$q];
                        $fid = is_array($ft) ? $ft[0] : null;
                        $ftx = is_array($ft) ? $ft[1] : $ft;
                        if ($ft === '{' || $fid === T_CURLY_OPEN || $fid === T_DOLLAR_OPEN_CURLY_BRACES) { $fd++; }
                        elseif ($ft === '}') { $fd--; }
                        if ($fid !== T_COMMENT && $fid !== T_DOC_COMMENT) {
                            $fr .= $ftx;
                            $fc .= ($fid === T_CONSTANT_ENCAPSED_STRING || $fid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ftx;
                        }
                        if ($fd === 0) { break; }
                    }
                    $finBlocks[] = ['code' => $fc, 'raw' => $fr];
                }
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        return ['found' => true, 'hasNoTx' => $hasNoTx, 'body' => $out, 'codeOnly' => $codeOnly, 'finBlocks' => $finBlocks, 'outerFinBlocks' => $outerFinBlocks];
    }
    return ['found' => false, 'hasNoTx' => false, 'body' => '', 'codeOnly' => '', 'finBlocks' => [], 'outerFinBlocks' => []];
};

// 1. AUDIT-2252: BUG-53 finally MUST call $rootMetadata->init() after $rootMetadata->clearChanges()
$vlbSrc = (string) file_get_contents($repoRoot . '/scripts/qa/repros/verify-live-bugs.php');
$b53Info = $extractFnInfo($vlbSrc, 'runBug53DuplicateCheckAclBypassAndReadNoExfil');
$b53FinInitOk = false;
if ($b53Info['found']) {
    foreach ($b53Info['finBlocks'] as $fb) {
        $fc = $fb['code'];
        $posClear = strpos($fc, '$rootMetadata->clearChanges();');
        $posInit = $posClear !== false ? strpos($fc, '$rootMetadata->init();', $posClear) : false;
        if ($posClear !== false && $posInit !== false && $posInit > $posClear) {
            $b53FinInitOk = true;
            break;
        }
    }
}

// 2. Wave-D real MariaDB baselines: RecordTree, ArrayValue, GlobalSearch (#[NoTransaction] + outer try/finally), Merge M:M/HAS_CHILDREN
$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$dupSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');

$rtInfo = $extractFnInfo($ormSrc, 'testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines');
$avInfo = $extractFnInfo($ormSrc, 'testArrayValuePersistenceDiffTruncationAndArrayFilterOperators');
$gsInfo = $extractFnInfo($ormSrc, 'testGlobalSearchRealFulltextMultiEntityScopeOwnAndFieldAclOutputBaselines');
$mgInfo = $extractFnInfo($dupSrc, 'testMergePreservesManyManyAndHasChildrenLinksAndRejectsDeletedOrMissingSources');

$rtOk = $rtInfo['found']
    && str_contains($rtInfo['codeOnly'], 'ReadTreeParams')
    && str_contains($rtInfo['codeOnly'], 'MoveService::class')
    && str_contains($rtInfo['codeOnly'], 'MoveParams::TYPE_INTO')
    && str_contains($rtInfo['codeOnly'], 'MoveParams::TYPE_AFTER')
    && str_contains($rtInfo['codeOnly'], 'getTreeItemPath(')
    && str_contains($rtInfo['codeOnly'], 'getCategoryData(')
    && str_contains($rtInfo['codeOnly'], 'NotFound::class')
    && str_contains($rtInfo['codeOnly'], 'Forbidden::class');

$avOk = $avInfo['found']
    && str_contains($avInfo['body'], 'array_value')
    && str_contains($avInfo['codeOnly'], 'WhereType::ARRAY_ANY_OF')
    && str_contains($avInfo['codeOnly'], 'WhereType::ARRAY_ALL_OF')
    && str_contains($avInfo['codeOnly'], 'WhereType::ARRAY_NONE_OF')
    && str_contains($avInfo['codeOnly'], 'WhereType::ARRAY_IS_EMPTY')
    && str_contains($avInfo['codeOnly'], 'WhereType::ARRAY_IS_NOT_EMPTY');

$gsFinOk = false;
foreach ($gsInfo['outerFinBlocks'] as $blk) {
    $fc = $blk['finCode'];
    $fr = $blk['finRaw'];
    if (
        str_contains($blk['tryCode'], 'setConfigParams(')
        && str_contains($fc, 'setConfigParams(')
        && str_contains($fc, '->prepare(')
        && str_contains($fc, '->execute(')
        && str_contains($fr, 'DELETE FROM')
    ) {
        $gsFinOk = true;
        break;
    }
}
$gsOk = $gsInfo['found'] && $gsInfo['hasNoTx'] && $gsFinOk
    && str_contains($gsInfo['codeOnly'], 'GlobalSearchService::class')
    && str_contains($gsInfo['body'], 'globalSearchEntityList')
    && str_contains($gsInfo['codeOnly'], 'Role::FIELD_FIELD_DATA');

$mgOk = $mgInfo['found']
    && str_contains($mgInfo['body'], 'contact_target_list')
    && str_contains($mgInfo['body'], 'entity_collaborator')
    && str_contains($mgInfo['body'], 'account_contact')
    && str_contains($mgInfo['body'], 'contact_meeting')
    && str_contains($mgInfo['codeOnly'], 'NotFound::class');

echo json_encode([
    'b53FinInit' => $b53FinInitOk,
    'rt' => $rtOk,
    'av' => $avOk,
    'gs' => $gsOk,
    'mg' => $mgOk,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat60 = $PSNativeCommandUseErrorActionPreference
        $exit60p = -1; $raw60p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw60p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe60 $repoRoot 2>&1) -join "`n").Trim()
            $exit60p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat60 }
        $obj60 = if ($exit60p -eq 0 -and $raw60p.Contains('{')) { $raw60p.Substring($raw60p.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $qaDoc60 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc60 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docs60Ok = ($qaDoc60 -match '(?:60|6[1-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:60|6[1-9]|[7-9][0-9])`?') `
            -and ($qaDoc60 -match '941b1c58a5') -and ($qaDoc60 -match 'GlobalRestriction') `
            -and ($winDoc60 -match '941b1c58a5') -and ($winDoc60 -match 'setPsr4') -and ($winDoc60 -match 'ConfigSetter') -and ($winDoc60 -match 'GlobalRestriction')

        $phpOk60 = ($exit60p -eq 0) -and ($null -ne $obj60) -and [bool]$obj60.b53FinInit -and [bool]$obj60.rt -and [bool]$obj60.av -and [bool]$obj60.gs -and [bool]$obj60.mg
        $ok60 = $phpOk60 -and $docs60Ok
        Add-HarnessTestResult `
            -Id 'T60-AUDIT-2252-WAVE-D' `
            -Name 'AUDIT-2252 (BUG-53 $rootMetadata->init()) + Wave-D real MariaDB baselines (RecordTree, ArrayValue, GlobalSearch, Merge M:M/HAS_CHILDREN) + #116 DEV_ENV docs parity' `
            -Passed $ok60 `
            -Detail "exit=$exit60p, b53FinInit=$($null -ne $obj60 -and $obj60.b53FinInit), rt=$($null -ne $obj60 -and $obj60.rt), av=$($null -ne $obj60 -and $obj60.av), gs=$($null -ne $obj60 -and $obj60.gs), mg=$($null -ne $obj60 -and $obj60.mg), docs60=$docs60Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t60Dir) { Remove-QaDirectorySafe -Path $t60Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T60-AUDIT-2252-WAVE-D' -Name 'AUDIT-2252 + Wave-D regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T61: AUDIT-2353 Q23-01..Q23-05 (all QaRegression $metadataSaved pre-save ordering, CRM Case/Lead & CategoryTree zero-fallback mappings, GlobalSearch Case.status positive control & role cleanup, RecordTree stale closure cleanup & exact exception checks, T59 comment-stripped sec58 & T60 codeOnly + outer try/finally)
# ---------------------------------------------------------------------------
try {
    $t61Dir = Join-Path $tmpRoot ("t61-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t61Dir -Force | Out-Null
    try {
        $stripPsComments61 = {
            param([string]$Code)
            $toks61 = $null; $errs61 = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Code, [ref]$toks61, [ref]$errs61)
            $sb61 = [System.Text.StringBuilder]::new()
            foreach ($tk in $toks61) {
                if ($tk.Kind -ne [System.Management.Automation.Language.TokenKind]::Comment) {
                    [void]$sb61.Append($tk.Text)
                    [void]$sb61.Append(' ')
                }
            }
            return $sb61.ToString()
        }

        $hRaw61 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx59s61 = $hRaw61.IndexOf('# T59:')
        $idx60s61 = $hRaw61.IndexOf('# T60:')
        $idx61s61 = $hRaw61.IndexOf('# T61:')
        $sec59_61 = if ($idx59s61 -ge 0 -and $idx60s61 -gt $idx59s61) { $hRaw61.Substring($idx59s61, $idx60s61 - $idx59s61) } else { '' }
        $sec60_61 = if ($idx60s61 -ge 0 -and $idx61s61 -gt $idx60s61) { $hRaw61.Substring($idx60s61, $idx61s61 - $idx60s61) } else { '' }
        $sec59Code61 = & $stripPsComments61 $sec59_61
        $sec60Code61 = & $stripPsComments61 $sec60_61

        # Q23-01 harness side: T59 dynamically scans QaRegression/*.php via glob( instead of hardcoded 3-entry $q2105Targets
        $q2301T59Dyn = ($sec59Code61 -match 'glob\s*\(') -and ($sec59Code61 -notmatch '\$q2105Targets\s*=')
        # Q23-05: T59 writes comment-stripped $sec58Code59 to sec58.txt; T60 uses codeOnly + outerFinBlocks
        $q2305T59Strip = ($sec59Code61 -match 'WriteAllText\s*\(\s*\$sec58Path59\s*,\s*\$sec58Code59\b') `
            -and ($sec59Code61 -notmatch 'WriteAllText\s*\(\s*\$sec58Path59\s*,\s*\$sec58_59\b')
        $q2305T60CodeOnly = ($sec60Code61 -match "rtInfo\['codeOnly'\]") `
            -and ($sec60Code61 -match "avInfo\['codeOnly'\]") `
            -and ($sec60Code61 -match "gsInfo\['codeOnly'\]") `
            -and ($sec60Code61 -match "mgInfo\['codeOnly'\]") `
            -and ($sec60Code61 -match 'outerFinBlocks')

        # Q23-02: Real Resolve-VcImpactMapping zero-fallback & domain coverage for CRM Case/CaseObj/Lead & CategoryTree entities/metadata
        $vcPath61 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve61 = Get-AstFunctionDefinition -ScriptPath $vcPath61 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve61) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve61.Extent.Text
        $hasMapped61 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb61 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mCaseAcl61 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Modules/Crm/Classes/Select/Case/AccessControlFilters/Mandatory.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCaseSvc61 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Modules/Crm/Services/CaseObj.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mLeadSvc61 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Modules/Crm/Services/Lead.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mLeadHookTl61 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Modules/Crm/Hooks/Lead/TargetList.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $caseOk61 = (& $noFb61 $mCaseAcl61) -and (& $noFb61 $mCaseSvc61) `
            -and (& $hasMapped61 $mCaseAcl61 'GlobalSearch/GlobalSearchTest.php') `
            -and (& $hasMapped61 $mCaseAcl61 'QaRegression/AclPermissionRegressionTest.php') `
            -and (& $hasMapped61 $mCaseAcl61 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
            -and (& $hasMapped61 $mCaseAcl61 'QaRegression/DuplicateMergeRegressionTest.php') `
            -and (& $hasMapped61 $mCaseSvc61 'GlobalSearch/GlobalSearchTest.php') `
            -and (& $hasMapped61 $mCaseSvc61 'QaRegression/AclPermissionRegressionTest.php')
        $leadOk61 = (& $noFb61 $mLeadSvc61) -and (& $noFb61 $mLeadHookTl61) `
            -and (& $hasMapped61 $mLeadSvc61 'Record/DuplicateFindTest.php') `
            -and (& $hasMapped61 $mLeadSvc61 'QaRegression/AclPermissionRegressionTest.php') `
            -and (& $hasMapped61 $mLeadSvc61 'QaRegression/DuplicateMergeRegressionTest.php') `
            -and (& $hasMapped61 $mLeadSvc61 'QaRegression/UserWorkflowSequenceRegressionTest.php') `
            -and (& $hasMapped61 $mLeadHookTl61 'Record/DuplicateFindTest.php') `
            -and (& $hasMapped61 $mLeadHookTl61 'QaRegression/DuplicateMergeRegressionTest.php')

        $catTreePaths61 = @(
            'application/Espo/Modules/Crm/Resources/metadata/entityDefs/KnowledgeBaseCategory.json',
            'application/Espo/Modules/Crm/Resources/metadata/entityDefs/DocumentFolder.json',
            'application/Espo/Modules/Crm/Controllers/DocumentFolder.php',
            'application/Espo/Resources/metadata/entityDefs/EmailTemplateCategory.json',
            'application/Espo/Resources/metadata/clientDefs/EmailTemplateCategory.json',
            'application/Espo/Controllers/EmailTemplateCategory.php',
            'application/Espo/Entities/EmailTemplateCategory.php',
            'application/Espo/Modules/Crm/Resources/metadata/entityDefs/TargetListCategory.json',
            'application/Espo/Core/Templates/Entities/CategoryTree.php',
            'application/Espo/Core/Entities/CategoryTreeItem.php',
            'application/Espo/Core/Templates/Metadata/CategoryTree/entityDefs.json'
        )
        $catTreeBad61 = @()
        foreach ($ctp in $catTreePaths61) {
            $mCt = Resolve-VcImpactMapping -ChangedAppFiles @($ctp) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            $ctOk = (& $noFb61 $mCt) `
                -and (& $hasMapped61 $mCt 'Core/Select/SelectBuilderTest.php') `
                -and (& $hasMapped61 $mCt 'ORM/EntityManagerTest.php') `
                -and (& $hasMapped61 $mCt 'Record/DuplicateFindTest.php') `
                -and (& $hasMapped61 $mCt 'QaRegression/OrmSelectAndAliasRegressionTest.php') `
                -and (& $hasMapped61 $mCt 'QaRegression/AclPermissionRegressionTest.php')
            if (-not $ctOk) { $catTreeBad61 += $ctp }
        }
        $q2302Ok = $caseOk61 -and $leadOk61 -and ($catTreeBad61.Count -eq 0)

        $probe61 = Join-Path $t61Dir 'probe-t61.php'
        [System.IO.File]::WriteAllText($probe61, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$extractAllMethods = static function (string $src): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    $methods = [];
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) { continue; }
        $fnName = $tokens[$j][1];
        $raw = ''; $code = ''; $outerFinBlocks = []; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p];
            $id = is_array($t) ? $t[0] : null;
            $tx = is_array($t) ? $t[1] : $t;
            if (!$started) {
                if ($t === '{') { $started = true; $depth = 1; }
                elseif ($t === ';') { break; }
                continue;
            }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $raw .= $tx;
                $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($id === T_TRY) {
                $q = $p + 1;
                while ($q < $n && $tokens[$q] !== '{') { $q++; }
                if ($q < $n) {
                    $td = 0; $tryCode = '';
                    for (; $q < $n; $q++) {
                        $tt = $tokens[$q]; $tid = is_array($tt) ? $tt[0] : null; $ttx = is_array($tt) ? $tt[1] : $tt;
                        if ($tt === '{' || $tid === T_CURLY_OPEN || $tid === T_DOLLAR_OPEN_CURLY_BRACES) { $td++; }
                        elseif ($tt === '}') { $td--; }
                        if ($tid !== T_COMMENT && $tid !== T_DOC_COMMENT) {
                            $tryCode .= ($tid === T_CONSTANT_ENCAPSED_STRING || $tid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ttx;
                        }
                        if ($td === 0) { break; }
                    }
                    $r = $q + 1;
                    while ($r < $n) {
                        while ($r < $n && is_array($tokens[$r]) && in_array($tokens[$r][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $r++; }
                        if ($r < $n && is_array($tokens[$r]) && $tokens[$r][0] === T_CATCH) {
                            while ($r < $n && $tokens[$r] !== '{') { $r++; }
                            $cd = 0;
                            for (; $r < $n; $r++) {
                                $ct = $tokens[$r]; $cid = is_array($ct) ? $ct[0] : null;
                                if ($ct === '{' || $cid === T_CURLY_OPEN || $cid === T_DOLLAR_OPEN_CURLY_BRACES) { $cd++; }
                                elseif ($ct === '}') { $cd--; if ($cd === 0) { $r++; break; } }
                            }
                            continue;
                        }
                        break;
                    }
                    if ($r < $n && is_array($tokens[$r]) && $tokens[$r][0] === T_FINALLY) {
                        while ($r < $n && $tokens[$r] !== '{') { $r++; }
                        if ($r < $n) {
                            $fd = 0; $fc = ''; $fr = '';
                            for (; $r < $n; $r++) {
                                $ft = $tokens[$r]; $fid = is_array($ft) ? $ft[0] : null; $ftx = is_array($ft) ? $ft[1] : $ft;
                                if ($ft === '{' || $fid === T_CURLY_OPEN || $fid === T_DOLLAR_OPEN_CURLY_BRACES) { $fd++; }
                                elseif ($ft === '}') { $fd--; }
                                if ($fid !== T_COMMENT && $fid !== T_DOC_COMMENT) {
                                    $fr .= $ftx;
                                    $fc .= ($fid === T_CONSTANT_ENCAPSED_STRING || $fid === T_ENCAPSED_AND_WHITESPACE) ? "''" : $ftx;
                                }
                                if ($fd === 0) { break; }
                            }
                            $outerFinBlocks[] = ['tryCode' => $tryCode, 'finCode' => $fc, 'finRaw' => $fr];
                        }
                    }
                }
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        $methods[$fnName] = ['raw' => $raw, 'code' => $code, 'outerFinBlocks' => $outerFinBlocks];
    }
    return $methods;
};

// Q23-01: Dynamic scan across ALL QaRegression/*.php methods using $metadataSaved
$q2301Bad = [];
$q2301Scanned = 0;
foreach (glob($repoRoot . '/tests/integration/Espo/QaRegression/*.php') ?: [] as $fPath) {
    $bn = basename($fPath);
    $methods = $extractAllMethods((string) file_get_contents($fPath));
    foreach ($methods as $mName => $info) {
        if (!str_contains($info['code'], '$metadataSaved')) { continue; }
        $q2301Scanned++;
        $posFlag = strpos($info['code'], '$metadataSaved = true;');
        $posSave = strpos($info['code'], '$metadata->save(');
        if ($posFlag === false || $posSave === false || $posFlag >= $posSave) {
            $q2301Bad[] = $bn . '::' . $mName;
        }
    }
}
$q2301PhpOk = ($q2301Scanned >= 7) && (count($q2301Bad) === 0);

$ormMethods = $extractAllMethods((string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php'));

// Q23-03: GlobalSearch Case.status positive control in Step 1 + exact IDs in Step 4 + role/role_user cleanup in outer try/finally
$gs = $ormMethods['testGlobalSearchRealFulltextMultiEntityScopeOwnAndFieldAclOutputBaselines'] ?? null;
$q2303PosCtrl = false;
$q2303Step4Ids = false;
$q2303RoleClean = false;
if ($gs !== null) {
    $posStep4 = strpos($gs['raw'], 'qa-gs-status-hidden');
    $posStep4Auth = $posStep4 !== false ? strpos($gs['raw'], "authenticate('qa-gs-status-hidden')") : false;
    $preStep4 = $posStep4Auth !== false ? substr($gs['raw'], 0, $posStep4Auth) : '';
    $postStep4 = $posStep4Auth !== false ? substr($gs['raw'], $posStep4Auth) : '';
    $q2303PosCtrl = str_contains($preStep4, "get('status')")
        && str_contains($preStep4, "'Assigned'")
        && str_contains($preStep4, "'New'")
        && (substr_count($preStep4, 'assertSame(') >= 2);
    $q2303Step4Ids = str_contains($postStep4, 'assertEqualsCanonicalizing(')
        && str_contains($postStep4, '$ownCase->getId()')
        && str_contains($postStep4, '$foreignCase->getId()');
    foreach ($gs['outerFinBlocks'] as $blk) {
        if (
            str_contains($blk['tryCode'], 'setConfigParams(')
            && str_contains($blk['finCode'], 'setConfigParams(')
            && str_contains($blk['finRaw'], 'role_user')
            && str_contains($blk['finRaw'], 'DELETE FROM `role`')
        ) {
            $q2303RoleClean = true;
            break;
        }
    }
}
$q2303Ok = $q2303PosCtrl && $q2303Step4Ids && $q2303RoleClean;

// Q23-04: RecordTree stale closure-table ancestor cleanup + getTreeItemPath post-move + exact exception messages/codes
$rt = $ormMethods['testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines'] ?? null;
$q2304StaleClose = false;
$q2304ExMsgs = false;
if ($rt !== null) {
    $movePos = strpos($rt['code'], '$moveService->move($leafA,');
    $postMoveCode = $movePos !== false ? substr($rt['code'], $movePos) : '';
    $q2304StaleClose = ($postMoveCode !== '')
        && (bool) preg_match('/\$rootA->getId\(\)[^;]{0,160};\s*\$this->assertSame\(\s*0\b/', $postMoveCode)
        && (bool) preg_match('/\$midA->getId\(\)[^;]{0,160};\s*\$this->assertSame\(\s*0\b/', $postMoveCode)
        && (bool) preg_match('/\[\s*\$rootB->getId\(\)\s*,\s*\$leafA->getId\(\)\s*\][\s\S]{0,120}->getTreeItemPath\(\s*\$leafA->getId\(\)\s*\)/', $postMoveCode);
    $q2304ExMsgs = str_contains($rt['raw'], "'Order not supported.'")
        && str_contains($rt['raw'], "'Cannot move. Circle reference.'")
        && str_contains($rt['raw'], "'No reference record found.'")
        && str_contains($rt['code'], '->getMessage()')
        && str_contains($rt['code'], '->getCode()');
}
$q2304Ok = $q2304StaleClose && $q2304ExMsgs;

echo json_encode([
    'q2301Php' => $q2301PhpOk,
    'q2301Scanned' => $q2301Scanned,
    'q2301Bad' => $q2301Bad,
    'q2303' => $q2303Ok,
    'q2303Detail' => ['pos' => $q2303PosCtrl, 'ids' => $q2303Step4Ids, 'role' => $q2303RoleClean],
    'q2304' => $q2304Ok,
    'q2304Detail' => ['stale' => $q2304StaleClose, 'ex' => $q2304ExMsgs],
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat61 = $PSNativeCommandUseErrorActionPreference
        $exit61p = -1; $raw61p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw61p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe61 $repoRoot 2>&1) -join "`n").Trim()
            $exit61p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat61 }
        $obj61 = if ($exit61p -eq 0 -and $raw61p.Contains('{')) { $raw61p.Substring($raw61p.IndexOf('{')) | ConvertFrom-Json } else { $null }

        $qaDoc61 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $docs61Ok = ($qaDoc61 -match '(?:61|6[2-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:61|6[2-9]|[7-9][0-9])`?')

        $q2301Ok = ($exit61p -eq 0) -and ($null -ne $obj61) -and [bool]$obj61.q2301Php -and $q2301T59Dyn
        $q2303Ok = ($exit61p -eq 0) -and ($null -ne $obj61) -and [bool]$obj61.q2303
        $q2304Ok = ($exit61p -eq 0) -and ($null -ne $obj61) -and [bool]$obj61.q2304
        $q2305Ok = $q2305T59Strip -and $q2305T60CodeOnly
        $ok61 = $q2301Ok -and $q2302Ok -and $q2303Ok -and $q2304Ok -and $q2305Ok -and $docs61Ok
        $bad2301Str = if ($null -ne $obj61 -and $null -ne $obj61.q2301Bad) { (@($obj61.q2301Bad) -join ';') } else { 'n/a' }
        Add-HarnessTestResult `
            -Id 'T61-AUDIT-2353' `
            -Name 'AUDIT-2353 Q23-01..Q23-05 (all-QaRegression $metadataSaved pre-save ordering, CRM Case/Lead & CategoryTree zero-fallback mapping, GlobalSearch status positive control & role cleanup, RecordTree stale closure & exception checks, T59 stripped sec58 & T60 codeOnly+outer try/finally)' `
            -Passed $ok61 `
            -Detail "exit=$exit61p, q2301=$q2301Ok(php=$($null -ne $obj61 -and $obj61.q2301Php)[$bad2301Str],t59Dyn=$q2301T59Dyn), q2302=$q2302Ok(case=$caseOk61,lead=$leadOk61,catBad=$($catTreeBad61.Count)), q2303=$q2303Ok, q2304=$q2304Ok, q2305=$q2305Ok(t59=$q2305T59Strip,t60=$q2305T60CodeOnly), docs61=$docs61Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t61Dir) { Remove-QaDirectorySafe -Path $t61Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T61-AUDIT-2353' -Name 'AUDIT-2353 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T62: AUDIT-2401 Q24-01..Q24-04 (FieldUtil/AclCheck, Classes/Select/Note, CRM Calendar, Core/Select/Order->AclPermission impact mappings; EmailQueueItem physical sweep; disable_classes docs parity)
# ---------------------------------------------------------------------------
try {
    $t62Dir = Join-Path $tmpRoot ("t62-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t62Dir -Force | Out-Null
    try {
        $vcPath62 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve62 = Get-AstFunctionDefinition -ScriptPath $vcPath62 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve62) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve62.Extent.Text
        $hasMapped62 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb62 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        # Q24-01: FieldUtil & AclCheck impact mappings (zero fallback + Core/Acl + QaRegression)
        $mFu62 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Utils/FieldUtil.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mAc62 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Console/Commands/AclCheck.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $q2401Fu = (& $noFb62 $mFu62) `
            -and (& $hasMapped62 $mFu62 'Core/Acl/AclTest.php') `
            -and (& $hasMapped62 $mFu62 'Record/FieldValidationTest.php') `
            -and (& $hasMapped62 $mFu62 'QaRegression/AclPermissionRegressionTest.php') `
            -and (& $hasMapped62 $mFu62 'QaRegression/AuthUploadAndDataPrivacyRegressionTest.php')
        $q2401Ac = (& $noFb62 $mAc62) `
            -and (& $hasMapped62 $mAc62 'Core/Acl/AclTest.php') `
            -and (& $hasMapped62 $mAc62 'Role/ServiceTest.php') `
            -and (& $hasMapped62 $mAc62 'QaRegression/AclPermissionRegressionTest.php')
        $q2401Ok = $q2401Fu -and $q2401Ac

        # Q24-02 (+ #118 Core/Select/Order -> AclPermission): Classes/Select/Note, CRM Calendar->TimezoneDateFilter, Core/Select/Order->AclPermission
        $mNoteSel62 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/Select/Note/PrimaryFilters/All.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mCal62 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Modules/Crm/Tools/Calendar/Service.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mOrd62 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Core/Select/Order/Applier.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $q2402Note = (& $noFb62 $mNoteSel62) `
            -and (& $hasMapped62 $mNoteSel62 'Stream/NoteListAccessTest.php') `
            -and (& $hasMapped62 $mNoteSel62 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') `
            -and (& $hasMapped62 $mNoteSel62 'QaRegression/AclPermissionRegressionTest.php')
        $q2402Cal = (& $noFb62 $mCal62) `
            -and (& $hasMapped62 $mCal62 'QaRegression/TimezoneDateFilterRegressionTest.php') `
            -and (& $hasMapped62 $mCal62 'QaRegression/AclPermissionRegressionTest.php')
        $q2402Ord = (& $noFb62 $mOrd62) `
            -and (& $hasMapped62 $mOrd62 'QaRegression/AclPermissionRegressionTest.php') `
            -and (& $hasMapped62 $mOrd62 'QaRegression/OrmSelectAndAliasRegressionTest.php')
        $q2402Ok = $q2402Note -and $q2402Cal -and $q2402Ord

        # Q24-03: verify-live-bugs.php sweeps EmailQueueItem before MassEmail and physically deletes EmailQueueItem rows
        $probe62 = Join-Path $t62Dir 'probe-t62.php'
        [System.IO.File]::WriteAllText($probe62, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
$vlbSrc = (string) file_get_contents($repoRoot . '/scripts/qa/repros/verify-live-bugs.php');

$extractFnCode = static function (string $src, string $fnName): string {
    $tokens = token_get_all($src);
    $n = count($tokens);
    $inFn = false; $started = false; $depth = 0; $out = '';
    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];
        $id = is_array($tok) ? $tok[0] : null;
        $tx = is_array($tok) ? $tok[1] : $tok;
        if (!$inFn) {
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
                if ($j < $n && $tokens[$j] === '&') { $j++; }
                if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $fnName) { $inFn = true; }
            }
            if ($inFn) { $out .= $tx; }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) { continue; }
        $out .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
        if ($tok === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $started = true; }
        elseif ($tok === '}') { $depth--; if ($started && $depth === 0) { return $out; } }
    }
    return '';
};

$domFn = $extractFnCode($vlbSrc, 'reproSweepableDomainEntityTypes');
$sweepFn = $extractFnCode($vlbSrc, 'reproSweepNewEntities');
$posEqi = strpos($domFn, 'EmailQueueItem::ENTITY_TYPE');
$posMe = strpos($domFn, 'MassEmail::ENTITY_TYPE');
$domOk = ($posEqi !== false) && ($posMe !== false) && ($posEqi < $posMe);
$physOk = ($sweepFn !== '') && (bool) preg_match(
    '/if\s*\([^)]*\$entityType\s*===\s*EmailQueueItem::ENTITY_TYPE[^)]*\)\s*\{\s*\$deleteByAttr\(\$entityType\s*,\s*\'\'\s*,\s*\$newIds\);/',
    $sweepFn
);

echo json_encode(['dom' => $domOk, 'phys' => $physOk]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat62 = $PSNativeCommandUseErrorActionPreference
        $exit62p = -1; $raw62p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw62p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe62 $repoRoot 2>&1) -join "`n").Trim()
            $exit62p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat62 }
        $obj62 = if ($exit62p -eq 0 -and $raw62p.Contains('{')) { $raw62p.Substring($raw62p.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $q2403Ok = ($exit62p -eq 0) -and ($null -ne $obj62) -and [bool]$obj62.dom -and [bool]$obj62.phys

        # Q24-04: docs/QA.md line 47 & docs/WINDOWS.md document disable_classes (ZipArchive, finfo, Dom\HTMLDocument) + 62 项 T1..T62
        $qaDoc62 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc62 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $qaCheckEnvLine62 = (@($qaDoc62 -split "`r?`n") | Where-Object { $_ -match 'check-env\.ps1.*check-env\.php' } | Select-Object -First 1)
        $q2404Qa = ($null -ne $qaCheckEnvLine62) -and ($qaCheckEnvLine62 -match 'disable_classes') `
            -and ($qaCheckEnvLine62 -match 'ZipArchive') -and ($qaCheckEnvLine62 -match 'finfo') -and ($qaCheckEnvLine62 -match 'HTMLDocument')
        $q2404Win = ($winDoc62 -match 'disable_classes') -and ($winDoc62 -match 'disable_classes[^\r\n]*ZipArchive') `
            -and ($winDoc62 -match 'disable_classes[^\r\n]*finfo') -and ($winDoc62 -match 'disable_classes[^\r\n]*HTMLDocument')
        $docs62CountOk = ($qaDoc62 -match '(?:62|6[3-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:62|6[3-9]|[7-9][0-9])`?')
        $q2404Ok = $q2404Qa -and $q2404Win -and $docs62CountOk

        $ok62 = $q2401Ok -and $q2402Ok -and $q2403Ok -and $q2404Ok
        Add-HarnessTestResult `
            -Id 'T62-AUDIT-2401' `
            -Name 'AUDIT-2401 Q24-01..Q24-04 (FieldUtil/AclCheck, Classes/Select/Note, CRM Calendar, Core/Select/Order->AclPermission mappings; EmailQueueItem physical sweep; disable_classes docs parity)' `
            -Passed $ok62 `
            -Detail "exit=$exit62p, q2401=$q2401Ok(fu=$q2401Fu,ac=$q2401Ac), q2402=$q2402Ok(note=$q2402Note,cal=$q2402Cal,ord=$q2402Ord), q2403=$q2403Ok(dom=$($null -ne $obj62 -and $obj62.dom),phys=$($null -ne $obj62 -and $obj62.phys)), q2404=$q2404Ok(qa=$q2404Qa,win=$q2404Win,cnt=$docs62CountOk)"
    }
    finally {
        if (Test-Path -LiteralPath $t62Dir) { Remove-QaDirectorySafe -Path $t62Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T62-AUDIT-2401' -Name 'AUDIT-2401 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T63: AUDIT-2501 Q25-01..Q25-05 (zero Safety Fallback on all AutoDetectedBugIds app files, strict T61/T62 code checks, Wave-D RecordTree/ArrayValue/GlobalSearch negative+boundary checks, Invoke-QaInstallerWithEnvCleanup & php -S temp/session isolation, Merge overlapping M:M + deleted-target NotFound)
# ---------------------------------------------------------------------------
try {
    $t63Dir = Join-Path $tmpRoot ("t63-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t63Dir -Force | Out-Null
    try {
        $stripPsComments63 = {
            param([string]$Code)
            $toks63 = $null; $errs63 = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Code, [ref]$toks63, [ref]$errs63)
            $sb63 = [System.Text.StringBuilder]::new()
            foreach ($tk in $toks63) {
                if ($tk.Kind -ne [System.Management.Automation.Language.TokenKind]::Comment) {
                    [void]$sb63.Append($tk.Text)
                    [void]$sb63.Append(' ')
                }
            }
            return $sb63.ToString()
        }

        # Q25-01: EVERY real file under application/Espo/ matched by AutoDetectedBugIds MUST have ZERO Safety Fallback
        $vcPath63 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve63 = Get-AstFunctionDefinition -ScriptPath $vcPath63 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve63) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve63.Extent.Text
        $hasMapped63 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb63 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $appEspoRoot63 = Join-Path $repoRoot 'application\Espo'
        $allAppFiles63 = @(Get-ChildItem -LiteralPath $appEspoRoot63 -Recurse -File | Where-Object { $_.Extension -in @('.php', '.json') })
        $autoBugFbFiles63 = [System.Collections.Generic.List[string]]::new()
        $autoBugChecked63 = 0
        $repoPrefixLen63 = $repoRoot.TrimEnd('\', '/').Length + 1
        foreach ($af in $allAppFiles63) {
            $rel = $af.FullName.Substring($repoPrefixLen63).Replace('\', '/')
            $m = Resolve-VcImpactMapping -ChangedAppFiles @($rel) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            if (@($m.AutoDetectedBugIds).Count -gt 0) {
                $autoBugChecked63++
                if (-not (& $noFb63 $m)) {
                    $autoBugFbFiles63.Add($rel)
                }
            }
        }
        $mNoteJson63 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Resources/metadata/recordDefs/Note.json') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mUserJson63 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Resources/metadata/entityDefs/User.json') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mUserData63 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Repositories/UserData.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mPcrEnt63 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Entities/PasswordChangeRequest.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $mPipeHk63 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/Record/Hooks/Pipeline/AfterDelete.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        $q2501DomainOk = (& $hasMapped63 $mNoteJson63 'Stream/NoteListAccessTest.php') -and (& $hasMapped63 $mNoteJson63 'Note/AclTest.php') `
            -and (& $hasMapped63 $mUserJson63 'User/AclTest.php') -and (& $hasMapped63 $mUserJson63 'UserSecurity/RevokeAuthenticationTokensTest.php') `
            -and (& $hasMapped63 $mUserData63 'User/AclTest.php') -and (& $hasMapped63 $mUserData63 'UserSecurity/RevokeAuthenticationTokensTest.php') `
            -and (& $hasMapped63 $mPcrEnt63 'Password/RecoveryTest.php') -and (& $hasMapped63 $mPcrEnt63 'UserSecurity/RevokeAuthenticationTokensTest.php') `
            -and (& $hasMapped63 $mPipeHk63 'QaRegression/CascadeDeleteOrphanRegressionTest.php') -and (& $hasMapped63 $mPipeHk63 'QaRegression/BackgroundJobsAndRestoreRegressionTest.php')
        $q2501Ok = ($autoBugChecked63 -ge 80) -and ($autoBugFbFiles63.Count -eq 0) -and $q2501DomainOk

        # Q25-02: T61 uses $rt['code'] sliced after moveService->move($leafA + T62 verifies EmailQueueItem inside physical-delete if branch
        $hRaw63 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx61s63 = $hRaw63.IndexOf('# T61:')
        $idx62s63 = $hRaw63.IndexOf('# T62:')
        $idx63s63 = $hRaw63.IndexOf('# T63:')
        $sec61Code63 = & $stripPsComments63 ($hRaw63.Substring($idx61s63, $idx62s63 - $idx61s63))
        $sec62Code63 = & $stripPsComments63 ($hRaw63.Substring($idx62s63, $idx63s63 - $idx62s63))
        $q2502T61 = ($sec61Code63 -match 'postMoveCode') -and ($sec61Code63 -notmatch "assertSame\\\(\\s\*0\\b\[\\s\\S\]\{0,220\}rootA") `
            -and ($sec61Code63 -match 'rootA->getId') -and ($sec61Code63 -match 'midA->getId')
        $q2502T62 = ($sec62Code63 -match 'EmailQueueItem::ENTITY_TYPE[\s\S]{0,100}deleteByAttr')
        $q2502Ok = $q2502T61 -and $q2502T62

        # Q25-03 & Q25-05: Tokenized PHP verification of Wave-D OrmSelect & DuplicateMerge enhancements
        $probe63 = Join-Path $t63Dir 'probe-t63.php'
        [System.IO.File]::WriteAllText($probe63, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$extractFn = static function (string $src, string $fnName): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $fnName) { continue; }
        $raw = ''; $code = ''; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p]; $id = is_array($t) ? $t[0] : null; $tx = is_array($t) ? $t[1] : $t;
            if (!$started) { if ($t === '{') { $started = true; $depth = 1; } elseif ($t === ';') { break; } continue; }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $raw .= $tx;
                $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        return ['found' => true, 'raw' => $raw, 'code' => $code];
    }
    return ['found' => false, 'raw' => '', 'code' => ''];
};

$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$dupSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');

$rt = $extractFn($ormSrc, 'testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines');
$av = $extractFn($ormSrc, 'testArrayValuePersistenceDiffTruncationAndArrayFilterOperators');
$gs = $extractFn($ormSrc, 'testGlobalSearchRealFulltextMultiEntityScopeOwnAndFieldAclOutputBaselines');
$mg = $extractFn($dupSrc, 'testMergePreservesManyManyAndHasChildrenLinksAndRejectsDeletedOrMissingSources');

// Q25-03a RecordTree: denied move checks 403/message/DB invariance + Section 8 delete/update Forbidden, code, message, and DB invariance
$rtMovePos = strpos($rt['code'], '$teamAMoveService->move(');
$rtSec8Pos = strpos($rt['code'], '$adminFolderService->delete(');
$rtPostDeny = ($rtMovePos !== false && $rtSec8Pos !== false && $rtSec8Pos > $rtMovePos)
    ? substr($rt['code'], $rtMovePos, $rtSec8Pos - $rtMovePos)
    : '';
$rtPostDenyRaw = ($rtMovePos !== false && $rtSec8Pos !== false)
    ? substr($rt['raw'], strpos($rt['raw'], '$teamAMoveService->move('), strpos($rt['raw'], '$adminFolderService->delete(') - strpos($rt['raw'], '$teamAMoveService->move('))
    : '';
$rtSec8 = $rtSec8Pos !== false ? substr($rt['code'], $rtSec8Pos) : '';
$rtSec8Raw = $rtSec8Pos !== false ? substr($rt['raw'], strpos($rt['raw'], '$adminFolderService->delete(')) : '';
$q2503Rt = $rt['found']
    && str_contains($rtPostDeny, '->getCode()')
    && str_contains($rtPostDeny, '->getMessage()')
    && str_contains($rtPostDenyRaw, 'No edit access to target category.')
    && str_contains($rtPostDeny, '$rootB->getId()')
    && str_contains($rtPostDeny, 'assertSame(0,')
    && str_contains($rtSec8Raw, 'cannotRemoveCategoryWithChildCategory')
    && str_contains($rtSec8Raw, 'cannotRemoveNotEmptyCategory')
    && str_contains($rtSec8, 'Forbidden::class')
    && str_contains($rtSec8, '->getCode()')
    && str_contains($rtSec8, '->getMessage()')
    && str_contains($rtSec8, '->delete(')
    && str_contains($rtSec8, '->update(')
    && str_contains($rtSec8Raw, 'SELECT deleted');

// Q25-03b ArrayValue: clear to [] + multi-byte UTF-8 truncation + non-admin withWherePermissionCheck Forbidden
$q2503Av = $av['found']
    && str_contains($av['code'], 'mb_strlen(')
    && str_contains($av['code'], 'mb_check_encoding(')
    && str_contains($av['code'], 'withWherePermissionCheck()')
    && str_contains($av['code'], 'Forbidden::class')
    && str_contains($av['code'], '->set(\'\', [])');

// Q25-03c GlobalSearch: all-scopes-denied + non-matching query + pagination offset/maxSize & disjoint/union assertions
$gsPagePos = strpos($gs['code'], '->find($token, 2, 2)');
$gsPostPage = $gsPagePos !== false ? substr($gs['code'], $gsPagePos) : '';
$q2503Gs = $gs['found']
    && str_contains($gs['raw'], 'qa-gs-no-access')
    && str_contains($gs['code'], '->find($token, 0, 2)')
    && ($gsPagePos !== false)
    && str_contains($gsPostPage, '->find($token, 4, 2)')
    && str_contains($gsPostPage, 'array_intersect(')
    && (bool) preg_match('/assertCount\(\s*0\s*,/', $gs['code']);

// Q25-05 Merge: overlapping shared M:M TargetList dedup + soft-deleted/missing target throws NotFound 404
$q2505Mg = $mg['found']
    && str_contains($mg['code'], '$tlShared')
    && (bool) preg_match('/assertSame\(\s*3\s*,/', $mg['code'])
    && (
        (bool) preg_match('/new\s+ActionParams\s*\(\s*Contact::ENTITY_TYPE\s*,\s*\$deletedSource->getId\(\)\s*\)/', $mg['code'])
        || (bool) preg_match('/foreach\s*\(\s*\[\s*\$deletedSource->getId\(\)[^\]]*\]\s+as\s+\$badTargetId\s*\)[\s\S]{0,220}new\s+ActionParams\s*\(\s*Contact::ENTITY_TYPE\s*,\s*\$badTargetId\s*\)/', $mg['code'])
    );

echo json_encode([
    'q2503Rt' => $q2503Rt,
    'q2503Av' => $q2503Av,
    'q2503Gs' => $q2503Gs,
    'q2505Mg' => $q2505Mg,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat63 = $PSNativeCommandUseErrorActionPreference
        $exit63p = -1; $raw63p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw63p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe63 $repoRoot 2>&1) -join "`n").Trim()
            $exit63p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat63 }
        $obj63 = if ($exit63p -eq 0 -and $raw63p.Contains('{')) { $raw63p.Substring($raw63p.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $q2503Ok = ($exit63p -eq 0) -and ($null -ne $obj63) -and [bool]$obj63.q2503Rt -and [bool]$obj63.q2503Av -and [bool]$obj63.q2503Gs
        $q2505Ok = ($exit63p -eq 0) -and ($null -ne $obj63) -and [bool]$obj63.q2505Mg

        # Q25-04: Invoke-QaInstallerWithEnvCleanup runtime (-TempDir + date.timezone=UTC + TEMP/TMP/TMPDIR save/restore)
        #         + Get-QaPhpServerArgs -d session.save_path=$TempDir + http-smoke/run-regression AST wiring
        $instTmp63 = Join-Path $t63Dir 'inst-tmp'
        New-Item -ItemType Directory -Path $instTmp63 -Force | Out-Null
        $stubInst63 = Join-Path $t63Dir 'stub-inst63.php'
        [System.IO.File]::WriteAllText($stubInst63, @'
<?php
echo json_encode([
    'tz' => ini_get('date.timezone'),
    'sysTmp' => ini_get('sys_temp_dir'),
    'TEMP' => getenv('TEMP'),
    'TMP' => getenv('TMP'),
    'TMPDIR' => getenv('TMPDIR'),
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $origTemp63 = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
        $origTmp63 = [Environment]::GetEnvironmentVariable('TMP', 'Process')
        $origTmpDir63 = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
        $instCall63 = $null
        try {
            $instCall63 = Invoke-QaInstallerWithEnvCleanup -PhpBin $toolchain.PhpBin -InstallScript $stubInst63 -InstallerArgs @() -DbPassword '' -AdminPassword 'pass' -TempDir $instTmp63
        }
        catch {
            $instCall63 = $null
        }
        $instJson63 = if ($null -ne $instCall63 -and $instCall63.ExitCode -eq 0) {
            $rawI = (@($instCall63.Output) -join "`n").Trim()
            if ($rawI.Contains('{')) { $rawI.Substring($rawI.IndexOf('{')) | ConvertFrom-Json } else { $null }
        } else { $null }
        $q2504InstRt = ($null -ne $instJson63) -and ($instJson63.tz -eq 'UTC') `
            -and ($instJson63.sysTmp -eq $instTmp63) `
            -and ($instJson63.TEMP -eq $instTmp63) -and ($instJson63.TMP -eq $instTmp63) -and ($instJson63.TMPDIR -eq $instTmp63) `
            -and ([Environment]::GetEnvironmentVariable('TEMP', 'Process') -eq $origTemp63) `
            -and ([Environment]::GetEnvironmentVariable('TMP', 'Process') -eq $origTmp63) `
            -and ([Environment]::GetEnvironmentVariable('TMPDIR', 'Process') -eq $origTmpDir63)

        $srvArgs63 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\r.php' -TempDir $instTmp63)
        $q2504SrvSess = ($srvArgs63 -contains "session.save_path=$instTmp63") -and ($srvArgs63 -contains "sys_temp_dir=$instTmp63") -and ($srvArgs63 -contains "upload_tmp_dir=$instTmp63")

        $checkScriptWired63 = {
            param([string]$ScriptName)
            $p = Join-Path $PSScriptRoot $ScriptName
            $toks = $null; $errs = $null
            $ast = [System.Management.Automation.Language.Parser]::ParseFile($p, [ref]$toks, [ref]$errs)
            $instCmds = @($ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] -and $n.GetCommandName() -eq 'Invoke-QaInstallerWithEnvCleanup' }, $true))
            $hasInstTemp = ($instCmds.Count -gt 0) -and (@($instCmds | Where-Object { $_.Extent.Text -match '-TempDir\b' }).Count -eq $instCmds.Count)
            $codeNoComments = & $stripPsComments63 (Get-Content -LiteralPath $p -Raw -Encoding UTF8)
            $hasSrvTempEnv = ($codeNoComments -match '\$env:TEMP\s*=\s*\$phpSrvTmpDir') -and ($codeNoComments -match '\$env:TMP\s*=\s*\$phpSrvTmpDir') -and ($codeNoComments -match '\$env:TMPDIR\s*=\s*\$phpSrvTmpDir')
            return ($hasInstTemp -and $hasSrvTempEnv)
        }
        $q2504Hs = & $checkScriptWired63 'http-smoke.ps1'
        $q2504Rr = & $checkScriptWired63 'run-regression.ps1'
        $q2504Ok = $q2504InstRt -and $q2504SrvSess -and $q2504Hs -and $q2504Rr

        $qaDoc63 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $docs63Ok = ($qaDoc63 -match '(?:63|6[4-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:63|6[4-9]|[7-9][0-9])`?')

        $ok63 = $q2501Ok -and $q2502Ok -and $q2503Ok -and $q2504Ok -and $q2505Ok -and $docs63Ok
        $fbList63 = ($autoBugFbFiles63 -join ';')
        Add-HarnessTestResult `
            -Id 'T63-AUDIT-2501' `
            -Name 'AUDIT-2501 Q25-01..Q25-05 (zero Safety Fallback on all AutoDetectedBugIds app files, strict T61/T62 code checks, Wave-D negative/boundary checks, installer & php -S temp/session isolation, Merge shared M:M + deleted target)' `
            -Passed $ok63 `
            -Detail "exit=$exit63p, q2501=$q2501Ok(chk=$autoBugChecked63,fb=$($autoBugFbFiles63.Count)[$fbList63],dom=$q2501DomainOk), q2502=$q2502Ok(t61=$q2502T61,t62=$q2502T62), q2503=$q2503Ok(rt=$($null -ne $obj63 -and $obj63.q2503Rt),av=$($null -ne $obj63 -and $obj63.q2503Av),gs=$($null -ne $obj63 -and $obj63.q2503Gs)), q2504=$q2504Ok(inst=$q2504InstRt,srv=$q2504SrvSess,hs=$q2504Hs,rr=$q2504Rr), q2505=$q2505Ok, docs63=$docs63Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t63Dir) { Remove-QaDirectorySafe -Path $t63Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T63-AUDIT-2501' -Name 'AUDIT-2501 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T64: AUDIT-2601 Q26-01..Q26-05 (session.save_handler=files + session.auto_start=0 + date.timezone=UTC across Get-QaPhpServerArgs, Invoke-QaInstallerWithEnvCleanup & all 6 PHP CLI/loopback runners; http-smoke $installTmpDir cleanup; Resolve-VcImpactMapping Core/Action, Classes/Record+MassAction+FieldProcessing, Tools/EmailFolder, Core/Api, EmailFilter/EmailAccount, app/acl+entityAcl+aclDefs & WorkingTime BUG-02 auto-detect; Wave-D RecordTree multi-hop LoopReferenceChecker + cross-team delete + DB invariance, ArrayValue exact UTF-8 + complement ACL, GlobalSearch 4-page union + empty boundary; strict coupled T63 probes)
# ---------------------------------------------------------------------------
try {
    $t64Dir = Join-Path $tmpRoot ("harness-t64-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t64Dir -Force | Out-Null
    try {
        $stripPsComments64 = {
            param([string]$Src)
            $toks = $null; $errs = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Src, [ref]$toks, [ref]$errs)
            $sb = [System.Text.StringBuilder]::new($Src.Length)
            $pos = 0
            foreach ($tk in @($toks | Where-Object { $_.Kind -eq [System.Management.Automation.Language.TokenKind]::Comment } | Sort-Object { $_.Extent.StartOffset })) {
                $s = $tk.Extent.StartOffset; $e = $tk.Extent.EndOffset
                if ($s -ge $pos) { [void]$sb.Append($Src.Substring($pos, $s - $pos)); $pos = $e }
            }
            if ($pos -lt $Src.Length) { [void]$sb.Append($Src.Substring($pos)) }
            return $sb.ToString()
        }

        # Q26-01: Get-QaPhpServerArgs, Invoke-QaInstallerWithEnvCleanup, 4 PS CLI runners, MultiProcess buildWorkerCommand, and Attachment loopback php -S
        $tmp64 = Join-Path $t64Dir 'php-iso-tmp'
        New-Item -ItemType Directory -Path $tmp64 -Force | Out-Null
        $srvWithTmp64 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\r.php' -TempDir $tmp64)
        $srvNoTmp64 = @(Get-QaPhpServerArgs -HttpPort 8081 -PublicDir 'C:\pub' -RouterPhp 'C:\r.php')
        $q2601Srv = ($srvWithTmp64 -contains 'date.timezone=UTC') `
            -and ($srvWithTmp64 -contains 'session.auto_start=0') `
            -and ($srvWithTmp64 -contains 'session.save_handler=files') `
            -and ($srvWithTmp64 -contains "session.save_path=$tmp64") `
            -and ($srvWithTmp64 -contains "sys_temp_dir=$tmp64") `
            -and ($srvNoTmp64 -contains 'date.timezone=UTC') `
            -and ($srvNoTmp64 -contains 'session.auto_start=0') `
            -and (@($srvNoTmp64 | Where-Object { $_ -like 'session.save_path=*' }).Count -eq 0)

        $stubInst64 = Join-Path $t64Dir 'stub-inst64.php'
        [System.IO.File]::WriteAllText($stubInst64, @'
<?php
echo json_encode([
    'tz' => ini_get('date.timezone'),
    'autoStart' => ini_get('session.auto_start'),
    'handler' => ini_get('session.save_handler'),
    'savePath' => ini_get('session.save_path'),
    'sysTmp' => ini_get('sys_temp_dir'),
]);
'@, [System.Text.UTF8Encoding]::new($false))
        $instCall64 = Invoke-QaInstallerWithEnvCleanup -PhpBin $toolchain.PhpBin -InstallScript $stubInst64 -InstallerArgs @() -DbPassword '' -AdminPassword 'pass' -TempDir $tmp64
        $instJson64 = if ($null -ne $instCall64 -and $instCall64.ExitCode -eq 0) {
            $rawI64 = (@($instCall64.Output) -join "`n").Trim()
            if ($rawI64.Contains('{')) { $rawI64.Substring($rawI64.IndexOf('{')) | ConvertFrom-Json } else { $null }
        } else { $null }
        $q2601Inst = ($null -ne $instJson64) -and ($instJson64.tz -eq 'UTC') `
            -and ($instJson64.autoStart -eq '0') -and ($instJson64.handler -eq 'files') `
            -and ($instJson64.savePath -eq $tmp64) -and ($instJson64.sysTmp -eq $tmp64)

        $checkPhpBlock64 = {
            param([string]$BlockSrc, [string]$Label)
            $bCode = & $stripPsComments64 $BlockSrc
            $okB = ($bCode -match 'sys_temp_dir=') -and ($bCode -match 'date\.timezone=UTC') `
                -and ($bCode -match 'session\.auto_start=0') -and ($bCode -match 'session\.save_handler=files') `
                -and ($bCode -match 'session\.save_path=')
            if (-not $okB) { $runnerFail64.Add($Label) }
            return $okB
        }
        $q2601Runners = $true
        $runnerFail64 = [System.Collections.Generic.List[string]]::new()
        $rrRaw64 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-regression.ps1') -Raw -Encoding UTF8
        $rrWIdx64 = $rrRaw64.IndexOf('$workerPhpArgs =')
        $rrSIdx64 = $rrRaw64.IndexOf('$phpunitArgs =')
        if ($rrWIdx64 -lt 0 -or $rrSIdx64 -lt 0) { $q2601Runners = $false; $runnerFail64.Add('run-regression:missing-blocks') }
        else {
            if (-not (& $checkPhpBlock64 $rrRaw64.Substring($rrWIdx64, [Math]::Min(1200, $rrRaw64.Length - $rrWIdx64)) 'run-regression:worker')) { $q2601Runners = $false }
            if (-not (& $checkPhpBlock64 $rrRaw64.Substring($rrSIdx64, [Math]::Min(1200, $rrRaw64.Length - $rrSIdx64)) 'run-regression:single')) { $q2601Runners = $false }
        }
        foreach ($vcFnName64 in @('Invoke-VcPhpUnitSingle', 'Invoke-VcIntegrationParallel', 'Invoke-VcLiveBugReproOnPackage')) {
            $fnAst64 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-change.ps1') -FunctionName $vcFnName64
            if ($null -eq $fnAst64 -or -not (& $checkPhpBlock64 $fnAst64.Extent.Text "verify-change:$vcFnName64")) { $q2601Runners = $false }
        }
        $vrFn64 = Get-AstFunctionDefinition -ScriptPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -FunctionName 'Invoke-ReproPhpUnit'
        if ($null -eq $vrFn64 -or -not (& $checkPhpBlock64 $vrFn64.Extent.Text 'verify-repro:Invoke-ReproPhpUnit')) { $q2601Runners = $false }
        $rlrRaw64 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'run-live-repros.ps1') -Raw -Encoding UTF8
        $rlrIdx64 = $rlrRaw64.IndexOf('$phpArgs = [System.Collections.Generic.List[string]]::new()')
        if ($rlrIdx64 -lt 0 -or -not (& $checkPhpBlock64 $rlrRaw64.Substring($rlrIdx64, [Math]::Min(1200, $rlrRaw64.Length - $rlrIdx64)) 'run-live-repros:live')) { $q2601Runners = $false }

        # Q26-02: http-smoke.ps1 cleans up $installTmpDir in finally block
        $hsCode64 = & $stripPsComments64 (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'http-smoke.ps1') -Raw -Encoding UTF8)
        $hsFinIdx64 = $hsCode64.LastIndexOf('finally')
        $hsFin64 = if ($hsFinIdx64 -ge 0) { $hsCode64.Substring($hsFinIdx64) } else { '' }
        $q2602Ok = ($hsFin64 -match 'Remove-QaDirectorySafe\s+-Path\s+\$phpSrvTmpDir') `
            -and ($hsFin64 -match 'Remove-QaDirectorySafe\s+-Path\s+\$installTmpDir')

        # Q26-03: Resolve-VcImpactMapping upstream blind spots + Classes/FieldProcessing/Email + WorkingTime BUG-02
        $vcPath64 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve64 = Get-AstFunctionDefinition -ScriptPath $vcPath64 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve64) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve64.Extent.Text
        $hasMapped64 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb64 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mapChecks64 = @(
            @{ Path = 'application/Espo/Core/Action/Service.php'; Must = @('Actions/ActionTest.php') },
            @{ Path = 'application/Espo/Classes/Record/User/InputFilter.php'; Must = @('User/AclTest.php', 'Record/DuplicateFindTest.php') },
            @{ Path = 'application/Espo/Classes/MassAction/User/MassDelete.php'; Must = @('User/AclTest.php', 'Actions/MassActionTest.php') },
            @{ Path = 'application/Espo/Tools/EmailFolder/GroupFolderService.php'; Must = @('Email/EmailEntityTest.php', 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') },
            @{ Path = 'application/Espo/Classes/FieldProcessing/Email/AddressDataLoader.php'; Must = @('Email/EmailEntityTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Resources/metadata/app/acl.json'; Must = @('Core/Acl/AclTest.php', 'Role/ServiceTest.php', 'Portal/AclTest.php') },
            @{ Path = 'application/Espo/Resources/metadata/entityAcl/Attachment.json'; Must = @('Core/Acl/AclTest.php', 'Attachment/RemoveDuplicateTest.php') },
            @{ Path = 'application/Espo/Resources/metadata/aclDefs/AuthToken.json'; Must = @('Core/Acl/AclTest.php', 'Role/ServiceTest.php') },
            @{ Path = 'application/Espo/Core/Api/Auth.php'; Must = @('Core/Authentication/AuthenticationTest.php', 'UserSecurity/RevokeAuthenticationTokensTest.php') },
            @{ Path = 'application/Espo/Classes/Select/EmailFilter/AccessControlFilters/OnlyOwn.php'; Must = @('Core/Select/SelectBuilderTest.php', 'Email/EmailEntityTest.php') }
        )
        $q2603Fail = [System.Collections.Generic.List[string]]::new()
        foreach ($mc in $mapChecks64) {
            $resM = Resolve-VcImpactMapping -ChangedAppFiles @($mc.Path) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            if (-not (& $noFb64 $resM)) { $q2603Fail.Add("fb:$($mc.Path)") }
            foreach ($ms in $mc.Must) {
                if (-not (& $hasMapped64 $resM $ms)) { $q2603Fail.Add("miss:$($mc.Path)->$ms") }
            }
        }
        $mWtCal64 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Tools/WorkingTime/Calendar.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        if (-not (& $noFb64 $mWtCal64)) { $q2603Fail.Add('fb:WorkingTime/Calendar.php') }
        if (@($mWtCal64.AutoDetectedBugIds) -notcontains 'BUG-02-workingtime-coupled-double-bug') { $q2603Fail.Add('bug02:WorkingTime/Calendar.php') }
        $q2603Ok = ($q2603Fail.Count -eq 0)

        # Q26-01 (PHP runners) + Q26-04 (Wave-D OrmSelectAndAliasRegressionTest) tokenized & runtime PHP probe
        $probe64 = Join-Path $t64Dir 'probe-t64.php'
        [System.IO.File]::WriteAllText($probe64, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
require $repoRoot . '/vendor/autoload.php';

$cmdMp = tests\integration\Espo\QaRegression\MultiProcessConcurrentWriteRegressionTest::buildWorkerCommand('/w.php', '/j.json', false, false, 'C:/qa/t64');
$q2601Mp = in_array('date.timezone=UTC', $cmdMp, true)
    && in_array('session.auto_start=0', $cmdMp, true)
    && in_array('session.save_handler=files', $cmdMp, true)
    && in_array('session.save_path=C:/qa/t64', $cmdMp, true)
    && in_array('sys_temp_dir=C:/qa/t64', $cmdMp, true);

$extractFn = static function (string $src, string $fnName): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $fnName) { continue; }
        $raw = ''; $code = ''; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p]; $id = is_array($t) ? $t[0] : null; $tx = is_array($t) ? $t[1] : $t;
            if (!$started) { if ($t === '{') { $started = true; $depth = 1; } elseif ($t === ';') { break; } continue; }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $raw .= $tx;
                $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        return ['found' => true, 'raw' => $raw, 'code' => $code];
    }
    return ['found' => false, 'raw' => '', 'code' => ''];
};

$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');
$attFn = $extractFn($attSrc, 'testHttpClientRealSendEnforcesInternalHostRestrictionCurlResolveAndNoRedirects');
$lbCmd64 = method_exists(tests\integration\Espo\QaRegression\AttachmentAndSettingsSecurityRegressionTest::class, 'buildLoopbackServerCommand')
    ? tests\integration\Espo\QaRegression\AttachmentAndSettingsSecurityRegressionTest::buildLoopbackServerCommand(18998, 'C:/qa/t64/router.php')
    : [];
$q2601Att = $attFn['found']
    && str_contains($attFn['code'], 'new Process(self::buildLoopbackServerCommand(')
    && in_array('date.timezone=UTC', $lbCmd64, true)
    && in_array('session.auto_start=0', $lbCmd64, true)
    && in_array('sys_temp_dir=C:/qa/t64', $lbCmd64, true)
    && in_array('session.save_handler=files', $lbCmd64, true)
    && in_array('session.save_path=C:/qa/t64', $lbCmd64, true);

$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$rt = $extractFn($ormSrc, 'testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines');
$av = $extractFn($ormSrc, 'testArrayValuePersistenceDiffTruncationAndArrayFilterOperators');
$gs = $extractFn($ormSrc, 'testGlobalSearchRealFulltextMultiEntityScopeOwnAndFieldAclOutputBaselines');

// Q26-04a RecordTree Section 8: coupled multi-hop LoopReferenceChecker cycle, cross-team delete denial, and MariaDB DB invariance
$sec8Pos = strpos($rt['code'], '$adminFolderService->delete(');
$sec8Code = $sec8Pos !== false ? substr($rt['code'], $sec8Pos) : '';
$sec8Raw = $sec8Pos !== false ? substr($rt['raw'], strpos($rt['raw'], '$adminFolderService->delete(')) : '';
$q2604Rt = $rt['found'] && ($sec8Pos !== false)
    && (bool) preg_match('/\$adminFolderService->update\(\s*\$rootA->getId\(\)[\s\S]{0,200}\$grandChildA->getId\(\)[\s\S]{0,500}assertInstanceOf\(\s*Forbidden::class\s*,\s*\$multiHopCycleEx[\s\S]{0,750}\$stmtPath->execute\(/', $sec8Code)
    && (bool) preg_match('/Cannot move\. Circle reference\./', $sec8Raw)
    && (bool) preg_match('/\$teamAFolderService->delete\(\s*\$rootB->getId\(\)[\s\S]{0,500}assertInstanceOf\(\s*Forbidden::class\s*,\s*\$crossTeamDelEx[\s\S]{0,500}\$stmtFolderDel->execute\(/', $sec8Code)
    && (bool) preg_match('/SELECT\s+deleted\s+FROM\s+`document_folder`/i', $sec8Raw)
    && (bool) preg_match('/SELECT\s+deleted\s+FROM\s+`knowledge_base_category`/i', $sec8Raw);

// Q26-04b ArrayValue: exact UTF-8 string match + complement operators (ARRAY_ANY_OF, ARRAY_NONE_OF, ARRAY_IS_EMPTY) under read=no
$avPosAcl = strpos($av['code'], '$avNoReadUser');
$avAclCode = $avPosAcl !== false ? substr($av['code'], $avPosAcl) : '';
$q2604Av = $av['found'] && ($avPosAcl !== false)
    && (bool) preg_match('/assertSame\(\s*str_repeat\(\s*\'\'\s*,\s*100\s*\)\s*,\s*\$utf8Rows\[0\]/', $av['code'])
    && str_contains($avAclCode, 'WhereType::ARRAY_ANY_OF')
    && str_contains($avAclCode, 'WhereType::ARRAY_NONE_OF')
    && str_contains($avAclCode, 'WhereType::ARRAY_IS_EMPTY');

// Q26-04c GlobalSearch: 4 pages (0,2 / 2,2 / 4,2 / 6,2), empty page4, exact 6-ID union, empty/whitespace query boundary
$gsPagePos = strpos($gs['code'], '->find($token, 0, 2)');
$gsPageCode = $gsPagePos !== false ? substr($gs['code'], $gsPagePos) : '';
$gsPageRaw = $gsPagePos !== false ? substr($gs['raw'], strpos($gs['raw'], '->find($token, 0, 2)')) : '';
$q2604Gs = $gs['found'] && ($gsPagePos !== false)
    && str_contains($gsPageCode, '->find($token, 2, 2)')
    && str_contains($gsPageCode, '->find($token, 4, 2)')
    && str_contains($gsPageCode, '->find($token, 6, 2)')
    && str_contains($gsPageCode, 'assertEqualsCanonicalizing(')
    && (bool) preg_match('/->find\(\s*\'\'\s*,\s*0\s*,\s*20\s*\)/', $gsPageRaw)
    && (bool) preg_match('/->find\(\s*\'   \'\s*,\s*0\s*,\s*20\s*\)/', $gsPageRaw);

echo json_encode([
    'q2601Mp' => $q2601Mp,
    'q2601Att' => $q2601Att,
    'q2604Rt' => $q2604Rt,
    'q2604Av' => $q2604Av,
    'q2604Gs' => $q2604Gs,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat64 = $PSNativeCommandUseErrorActionPreference
        $exit64p = -1; $raw64p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw64p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe64 $repoRoot 2>&1) -join "`n").Trim()
            $exit64p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat64 }
        $obj64 = if ($exit64p -eq 0 -and $raw64p.Contains('{')) { $raw64p.Substring($raw64p.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $q2601Ok = $q2601Srv -and $q2601Inst -and $q2601Runners -and ($exit64p -eq 0) -and ($null -ne $obj64) -and [bool]$obj64.q2601Mp -and [bool]$obj64.q2601Att
        $q2604Ok = ($exit64p -eq 0) -and ($null -ne $obj64) -and [bool]$obj64.q2604Rt -and [bool]$obj64.q2604Av -and [bool]$obj64.q2604Gs

        # Q26-05: T63 probes strictly coupled (T62 EmailQueueItem+deleteByAttr coupled, RecordTree Sec 8 scoped, GlobalSearch pagination asserted)
        $hRaw64 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx63s64 = $hRaw64.IndexOf('# T63:')
        $idx64s64 = $hRaw64.IndexOf('# T64:')
        $sec63Code64 = & $stripPsComments64 ($hRaw64.Substring($idx63s64, $idx64s64 - $idx63s64))
        $q2605T62 = ($sec63Code64 -match 'EmailQueueItem::ENTITY_TYPE[\s\S]{0,120}deleteByAttr') -and ($sec63Code64 -notmatch '\(\$sec62Code63\s*-match\s*''deleteByAttr''\)\s*-and\s*\(\$sec62Code63\s*-match\s*''EmailQueueItem::ENTITY_TYPE''\)')
        $q2605Rt = ($sec63Code64 -match 'str_contains\(\$rtSec8,\s*''Forbidden::class''\)')
        $q2605Gs = ($sec63Code64 -match 'str_contains\(\$gsPostPage,\s*''array_intersect\(''\)')
        $q2605Ok = $q2605T62 -and $q2605Rt -and $q2605Gs

        # Docs parity: session.auto_start=0 & session.save_handler=files & 64 项 T1..T64
        $qaDoc64 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc64 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docs64Ok = ($qaDoc64 -match 'session\.auto_start=0') -and ($qaDoc64 -match 'session\.save_handler=files') `
            -and ($winDoc64 -match 'session\.auto_start') -and ($winDoc64 -match 'session\.save_handler=files') `
            -and ($qaDoc64 -match '(?:64|6[5-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:64|6[5-9]|[7-9][0-9])`?')

        $ok64 = $q2601Ok -and $q2602Ok -and $q2603Ok -and $q2604Ok -and $q2605Ok -and $docs64Ok
        Add-HarnessTestResult `
            -Id 'T64-AUDIT-2601' `
            -Name 'AUDIT-2601 Q26-01..Q26-05 (session.save_handler=files + session.auto_start=0 + date.timezone=UTC across all runners, http-smoke installTmpDir cleanup, Resolve-VcImpactMapping blind spots & WorkingTime BUG-02, Wave-D LoopReferenceChecker/invariance/exact-UTF8/complement-ACL/4-page-union, coupled T63 probes)' `
            -Passed $ok64 `
            -Detail "exit=$exit64p, q2601=$q2601Ok(srv=$q2601Srv,inst=$q2601Inst,run=$q2601Runners[$($runnerFail64 -join ';')],mp=$($null -ne $obj64 -and $obj64.q2601Mp),att=$($null -ne $obj64 -and $obj64.q2601Att)), q2602=$q2602Ok, q2603=$q2603Ok([$($q2603Fail -join ';')]), q2604=$q2604Ok(rt=$($null -ne $obj64 -and $obj64.q2604Rt),av=$($null -ne $obj64 -and $obj64.q2604Av),gs=$($null -ne $obj64 -and $obj64.q2604Gs)), q2605=$q2605Ok(t62=$q2605T62,rt=$q2605Rt,gs=$q2605Gs), docs64=$docs64Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t64Dir) { Remove-QaDirectorySafe -Path $t64Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T64-AUDIT-2601' -Name 'AUDIT-2601 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T65: AUDIT-2701 Q27-01..Q27-05 (check-env.php PDO/DOMDocument/SimpleXMLElement disable_classes + dns_get_record/openssl_*/curl_setopt_array/curl_version/GD codecs + open_basedir JSON-clean & auto_prepend_file/auto_append_file gates; Resolve-VcImpactMapping app/aclPortal.json, Classes/Select/* incl. Event/Todays BUG-01, Hooks/Common/*, Core/FileStorage, Core/Upgrades, Classes/Cleanup, Tools/MassUpdate, FieldSanitize & Core/Hook; strict T64 & T59 multi-save guards; Invoke-QaComposer & check-env.ps1 Composer INI/session isolation; Wave-D MoveService null/KB-ACL, ArrayValue 5-op ACL + removeEntity cleanup, GlobalSearch getTotal() -1/-2/0, DuplicateMerge missing-target/empty/self-merge boundaries)
# ---------------------------------------------------------------------------
try {
    $t65Dir = Join-Path $tmpRoot ("harness-t65-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t65Dir -Force | Out-Null
    try {
        $stripPsComments65 = {
            param([string]$Src)
            $toks = $null; $errs = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Src, [ref]$toks, [ref]$errs)
            $sb = [System.Text.StringBuilder]::new($Src.Length)
            $pos = 0
            foreach ($tk in @($toks | Where-Object { $_.Kind -eq [System.Management.Automation.Language.TokenKind]::Comment } | Sort-Object { $_.Extent.StartOffset })) {
                $s = $tk.Extent.StartOffset; $e = $tk.Extent.EndOffset
                if ($s -ge $pos) { [void]$sb.Append($Src.Substring($pos, $s - $pos)); $pos = $e }
            }
            if ($pos -lt $Src.Length) { [void]$sb.Append($Src.Substring($pos)) }
            return $sb.ToString()
        }

        # Q27-01: Live check-env.php --json negative gates (all 3 classes, all 13 functions, portable open_basedir FAIL+WARN, auto_prepend/append)
        $cePhp65 = Join-Path $PSScriptRoot 'check-env.php'
        $runCeNeg65 = {
            param([string[]]$IniPairs)
            $prevNat = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $cliArgs = @('-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=')
                foreach ($pair in $IniPairs) {
                    $cliArgs += @('-d', $pair)
                }
                $cliArgs += @($cePhp65, '--json')
                $raw = (@(& $toolchain.PhpBin @cliArgs 2>&1) -join "`n").Trim()
                $ec = $LASTEXITCODE
            }
            finally { $PSNativeCommandUseErrorActionPreference = $prevNat }
            $jsonOk = $raw.StartsWith('{')
            $obj = if ($jsonOk) { try { $raw | ConvertFrom-Json } catch { $null } } else { $null }
            return [PSCustomObject]@{ ExitCode = $ec; Raw = $raw; JsonClean = $jsonOk; Obj = $obj }
        }

        $q2701Fail = [System.Collections.Generic.List[string]]::new()
        foreach ($clsName in @('PDO', 'DOMDocument', 'SimpleXMLElement')) {
            $r = & $runCeNeg65 @("disable_classes=$clsName")
            $capHit = if ($null -ne $r.Obj) { @($r.Obj.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like 'PHP Extension Capabilities*' -and $_.value -match [regex]::Escape($clsName) }).Count -ge 1 } else { $false }
            if ($r.ExitCode -ne 1 -or -not $r.JsonClean -or $null -eq $r.Obj -or [bool]$r.Obj.ok -or -not $capHit) {
                $q2701Fail.Add("dc:$clsName(ec=$($r.ExitCode),clean=$($r.JsonClean),cap=$capHit)")
            }
        }
        $q2701Funcs = @(
            'dns_get_record',
            'openssl_encrypt', 'openssl_decrypt', 'openssl_random_pseudo_bytes',
            'curl_setopt_array', 'curl_version',
            'imagecreatefrompng', 'imagecreatefromjpeg', 'imagecreatefromgif', 'imagecreatefromwebp',
            'imagejpeg', 'imagegif', 'imagewebp'
        )
        foreach ($fnName in $q2701Funcs) {
            $r = & $runCeNeg65 @("disable_functions=$fnName")
            $capHit = if ($null -ne $r.Obj) { @($r.Obj.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like 'PHP Extension Capabilities*' -and $_.value -match [regex]::Escape($fnName) }).Count -ge 1 } else { $false }
            if ($r.ExitCode -ne 1 -or -not $r.JsonClean -or $null -eq $r.Obj -or [bool]$r.Obj.ok -or -not $capHit) {
                $q2701Fail.Add("df:$fnName(ec=$($r.ExitCode),clean=$($r.JsonClean),cap=$capHit)")
            }
        }
        # Portable open_basedir FAIL (restricting to $PSScriptRoot blocks repo root) & WARN (allowing repoRoot + t65Dir)
        $rObFail = & $runCeNeg65 @("open_basedir=`"$PSScriptRoot`"")
        $obFailChk = if ($null -ne $rObFail.Obj) { @($rObFail.Obj.checks | Where-Object { $_.name -eq 'PHP open_basedir' }) } else { @() }
        if ($rObFail.ExitCode -ne 1 -or -not $rObFail.JsonClean -or $null -eq $rObFail.Obj -or [bool]$rObFail.Obj.ok -or @($obFailChk).Count -eq 0 -or @($obFailChk)[0].status -ne 'FAIL') {
            $q2701Fail.Add("open_basedir_fail(ec=$($rObFail.ExitCode),clean=$($rObFail.JsonClean),chk=$(@($obFailChk).Count))")
        }
        $pathSep65 = [System.IO.Path]::PathSeparator
        $rObWarn = & $runCeNeg65 @("sys_temp_dir=$t65Dir", "open_basedir=`"$repoRoot$pathSep65$t65Dir`"")
        $obWarnChk = if ($null -ne $rObWarn.Obj) { @($rObWarn.Obj.checks | Where-Object { $_.name -eq 'PHP open_basedir' }) } else { @() }
        if (-not $rObWarn.JsonClean -or $null -eq $rObWarn.Obj -or @($obWarnChk).Count -eq 0 -or @($obWarnChk)[0].status -ne 'WARN') {
            $q2701Fail.Add("open_basedir_warn(clean=$($rObWarn.JsonClean),chk=$(@($obWarnChk).Count))")
        }
        $emptyStub65 = Join-Path $t65Dir 'empty-auto-stub.php'
        [System.IO.File]::WriteAllText($emptyStub65, "<?php`n", [System.Text.UTF8Encoding]::new($false))
        foreach ($autoKey in @('auto_prepend_file', 'auto_append_file')) {
            $rA = & $runCeNeg65 @("$autoKey=$emptyStub65")
            $aChk = if ($null -ne $rA.Obj) { @($rA.Obj.checks | Where-Object { $_.name -eq 'PHP Auto Prepend/Append' }) } else { @() }
            if ($rA.ExitCode -ne 1 -or -not $rA.JsonClean -or $null -eq $rA.Obj -or [bool]$rA.Obj.ok -or @($aChk).Count -eq 0 -or @($aChk)[0].status -ne 'FAIL') {
                $q2701Fail.Add("$autoKey(ec=$($rA.ExitCode),clean=$($rA.JsonClean),chk=$(@($aChk).Count))")
            }
        }
        $q2701Ok = ($q2701Fail.Count -eq 0)

        # Q27-02: Resolve-VcImpactMapping blind spots
        $vcPath65 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve65 = Get-AstFunctionDefinition -ScriptPath $vcPath65 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve65) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve65.Extent.Text
        $hasMapped65 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb65 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mapChecks65 = @(
            @{ Path = 'application/Espo/Resources/metadata/app/aclPortal.json'; Must = @('Portal/AclTest.php', 'Core/Acl/AclTest.php', 'Role/ServiceTest.php') },
            @{ Path = 'application/Espo/Classes/Select/Event/PrimaryFilters/Todays.php'; Must = @('Core/Select/SelectBuilderTest.php', 'QaRegression/TimezoneDateFilterRegressionTest.php') },
            @{ Path = 'application/Espo/Classes/Select/EmailFolder/AccessControlFilters/Mandatory.php'; Must = @('Core/Select/SelectBuilderTest.php', 'Email/EmailEntityTest.php', 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') },
            @{ Path = 'application/Espo/Hooks/Common/StreamNotesAcl.php'; Must = @('Stream/NoteListAccessTest.php', 'Core/Acl/AclTest.php') },
            @{ Path = 'application/Espo/Hooks/Common/DeleteId.php'; Must = @('Record/DuplicateFindTest.php', 'QaRegression/CascadeDeleteOrphanRegressionTest.php') },
            @{ Path = 'application/Espo/Core/FileStorage/Attachment.php'; Must = @('Attachment/RemoveDuplicateTest.php', 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
            @{ Path = 'application/Espo/Core/Upgrades/UpgradeManager.php'; Must = @('Upgrade/GeneralTest.php', 'Extension/GeneralTest.php') },
            @{ Path = 'application/Espo/Classes/Cleanup/PasswordChangeRequests.php'; Must = @('Core/Job/JobTest.php', 'Password/RecoveryTest.php', 'UserSecurity/RevokeAuthenticationTokensTest.php') },
            @{ Path = 'application/Espo/Tools/MassUpdate/MassUpdate.php'; Must = @('Actions/MassActionTest.php', 'Record/DuplicateFindTest.php') },
            @{ Path = 'application/Espo/Core/FieldSanitize/Sanitizer.php'; Must = @('Record/DuplicateFindTest.php', 'Core/FieldProcessing/ReminderTest.php') }
        )
        $q2702Fail = [System.Collections.Generic.List[string]]::new()
        foreach ($mc in $mapChecks65) {
            $resM = Resolve-VcImpactMapping -ChangedAppFiles @($mc.Path) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            if (-not (& $noFb65 $resM)) { $q2702Fail.Add("fb:$($mc.Path)") }
            foreach ($ms in $mc.Must) {
                if (-not (& $hasMapped65 $resM $ms)) { $q2702Fail.Add("miss:$($mc.Path)->$ms") }
            }
        }
        $mTodays65 = Resolve-VcImpactMapping -ChangedAppFiles @('application/Espo/Classes/Select/Event/PrimaryFilters/Todays.php') -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
        if (@($mTodays65.AutoDetectedBugIds) -notcontains 'BUG-01-timezone-allday-date-filter') {
            $q2702Fail.Add('bug01:Event/PrimaryFilters/Todays.php')
        }
        $q2702Ok = ($q2702Fail.Count -eq 0)

        # Q27-03: Strict T64 & T59 multi-save guards
        $hRaw65 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx59s65 = $hRaw65.IndexOf('# T59:')
        $idx60s65 = $hRaw65.IndexOf('# T60:')
        $idx64s65 = $hRaw65.IndexOf('# T64:')
        $idx65s65 = $hRaw65.IndexOf('# T65:')
        $sec59Code65 = & $stripPsComments65 ($hRaw65.Substring($idx59s65, $idx60s65 - $idx59s65))
        $sec64Code65 = & $stripPsComments65 ($hRaw65.Substring($idx64s65, $idx65s65 - $idx64s65))
        $q2703T64Att = ($sec64Code65 -notmatch 'substr\(\$attSrc,\s*\$lbPos') -and ($sec64Code65 -match 'buildLoopbackServerCommand')
        $q2703T64Run = ($sec64Code65 -match 'Get-AstFunctionDefinition|ParseInput') -and ($sec64Code65 -notmatch '\[regex\]::Matches\(\$rCode,\s*''sys_temp_dir=''\)')
        $q2703T64Rt = ($sec64Code65 -match 'multiHopCycleEx') -and ($sec64Code65 -match 'crossTeamDelEx')
        $q2703T64Q2605 = ($sec64Code65 -match 'str_contains\\\(\\\$rtSec8') -and ($sec64Code65 -match 'str_contains\\\(\\\$gsPostPage')
        $q2703T59Multi = ($sec59Code65 -match 'while\s*\(\(\$posSave\s*=\s*strpos\(\$fn,\s*''\$metadata->save\('',\s*\$saveOffset\)\)')
        $q2703Ok = $q2703T64Att -and $q2703T64Run -and $q2703T64Rt -and $q2703T64Q2605 -and $q2703T59Multi

        # Q27-04: Invoke-QaComposer runtime INI/temp isolation & check-env.ps1 Composer .phar flags
        $stubComp65 = Join-Path $t65Dir 'stub-composer.phar'
        $compOut65 = Join-Path $t65Dir 'comp-out.json'
        [System.IO.File]::WriteAllText($stubComp65, (@'
<?php
file_put_contents($argv[1], json_encode([
    'tz' => ini_get('date.timezone'),
    'autoStart' => ini_get('session.auto_start'),
    'handler' => ini_get('session.save_handler'),
    'savePath' => ini_get('session.save_path'),
    'sysTmp' => ini_get('sys_temp_dir'),
    'TEMP' => getenv('TEMP'),
    'TMP' => getenv('TMP'),
    'TMPDIR' => getenv('TMPDIR'),
]));
'@), [System.Text.UTF8Encoding]::new($false))
        $origTemp65 = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
        $origTmp65 = [Environment]::GetEnvironmentVariable('TMP', 'Process')
        $origTmpDir65 = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
        $fakeTc65 = [PSCustomObject]@{ PhpBin = $toolchain.PhpBin; ComposerBin = $stubComp65 }
        $compCallOk65 = $false
        try {
            Invoke-QaComposer -Toolchain $fakeTc65 -WorkingDirectory $t65Dir -Arguments @($compOut65) | Out-Null
            $compCallOk65 = Test-Path -LiteralPath $compOut65 -PathType Leaf
        }
        catch {
            $compCallOk65 = $false
        }
        $compJson65 = if ($compCallOk65) { (Get-Content -LiteralPath $compOut65 -Raw -Encoding UTF8) | ConvertFrom-Json } else { $null }
        $q2704CompRt = ($null -ne $compJson65) `
            -and ($compJson65.tz -eq 'UTC') `
            -and ($compJson65.autoStart -eq '0') `
            -and ($compJson65.handler -eq 'files') `
            -and (-not [string]::IsNullOrWhiteSpace([string]$compJson65.sysTmp)) `
            -and ($compJson65.savePath -eq $compJson65.sysTmp) `
            -and ($compJson65.TEMP -eq $compJson65.sysTmp) `
            -and ($compJson65.TMP -eq $compJson65.sysTmp) `
            -and ($compJson65.TMPDIR -eq $compJson65.sysTmp) `
            -and (-not (Test-Path -LiteralPath ([string]$compJson65.sysTmp))) `
            -and ([Environment]::GetEnvironmentVariable('TEMP', 'Process') -eq $origTemp65) `
            -and ([Environment]::GetEnvironmentVariable('TMP', 'Process') -eq $origTmp65) `
            -and ([Environment]::GetEnvironmentVariable('TMPDIR', 'Process') -eq $origTmpDir65)

        $cePsCode65 = & $stripPsComments65 (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'check-env.ps1') -Raw -Encoding UTF8)
        $q2704CePs = ($cePsCode65 -match 'opcache\.enable_cli=0[^\r\n]*opcache\.restrict_api=[^\r\n]*session\.auto_start=0[^\r\n]*session\.save_handler=files[^\r\n]*\$toolchain\.ComposerBin')
        $q2704Ok = $q2704CompRt -and $q2704CePs

        # Q27-05: Wave-D OrmSelectAndAliasRegressionTest & DuplicateMergeRegressionTest boundary checks
        $probe65 = Join-Path $t65Dir 'probe-t65.php'
        [System.IO.File]::WriteAllText($probe65, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];
require $repoRoot . '/vendor/autoload.php';

$hasLbBuilder = method_exists(tests\integration\Espo\QaRegression\AttachmentAndSettingsSecurityRegressionTest::class, 'buildLoopbackServerCommand');
$lbCmd = $hasLbBuilder
    ? tests\integration\Espo\QaRegression\AttachmentAndSettingsSecurityRegressionTest::buildLoopbackServerCommand(18999, 'C:/qa/t65/router.php')
    : [];
$lbBuilderOk = $hasLbBuilder
    && in_array('opcache.enable=0', $lbCmd, true)
    && in_array('opcache.restrict_api=', $lbCmd, true)
    && in_array('date.timezone=UTC', $lbCmd, true)
    && in_array('session.auto_start=0', $lbCmd, true)
    && in_array('session.save_handler=files', $lbCmd, true)
    && in_array('sys_temp_dir=C:/qa/t65', $lbCmd, true)
    && in_array('session.save_path=C:/qa/t65', $lbCmd, true);

$extractFn = static function (string $src, string $fnName): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $fnName) { continue; }
        $raw = ''; $code = ''; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p]; $id = is_array($t) ? $t[0] : null; $tx = is_array($t) ? $t[1] : $t;
            if (!$started) { if ($t === '{') { $started = true; $depth = 1; } elseif ($t === ';') { break; } continue; }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $raw .= $tx;
                $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        return ['found' => true, 'raw' => $raw, 'code' => $code];
    }
    return ['found' => false, 'raw' => '', 'code' => ''];
};

$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$dupSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');

$rt = $extractFn($ormSrc, 'testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines');
$av = $extractFn($ormSrc, 'testArrayValuePersistenceDiffTruncationAndArrayFilterOperators');
$gs = $extractFn($ormSrc, 'testGlobalSearchRealFulltextMultiEntityScopeOwnAndFieldAclOutputBaselines');
$mg = $extractFn($dupSrc, 'testMergePreservesManyManyAndHasChildrenLinksAndRejectsDeletedOrMissingSources');

$q2705Rt = $rt['found']
    && (bool) preg_match('/\$moveService->move\([^;]*new\s+MoveParams\(\s*MoveParams::TYPE_INTO\s*,\s*null\s*\)\)/', $rt['code'])
    && (bool) preg_match('/\$moveService->move\([^;]*new\s+MoveParams\(\s*MoveParams::TYPE_BEFORE\s*,\s*null\s*\)\)[\s\S]{0,450}assertSame\(\s*\'No reference\.\'/', $rt['raw'])
    && (bool) preg_match('/\$moveService->move\(\s*\$kb1Reloaded\s*,\s*new\s+MoveParams\(\s*MoveParams::TYPE_BEFORE\s*,\s*\$kbGrandChild->getId\(\)\s*\)\s*\)[\s\S]{0,500}assertSame\(\s*\'Cannot move\. Circle reference\.\'/', $rt['raw'])
    && (bool) preg_match('/\$nonAdminKbMoveService->move\(\s*\$kb2Reloaded\s*,\s*new\s+MoveParams\(\s*MoveParams::TYPE_BEFORE\s*,\s*\$kbChild->getId\(\)\s*\)\s*\)[\s\S]{0,400}assertInstanceOf\(\s*Forbidden::class\s*,\s*\$kbNonAdminBeforeEx/', $rt['code']);

$avPosAcl = strpos($av['code'], '$avNoReadUser');
$avAclCode = $avPosAcl !== false ? substr($av['code'], $avPosAcl) : '';
$q2705Av = $av['found'] && ($avPosAcl !== false)
    && (bool) preg_match('/WhereType::ARRAY_ANY_OF[\s\S]{0,500}WhereType::ARRAY_ALL_OF[\s\S]{0,500}WhereType::ARRAY_NONE_OF[\s\S]{0,500}WhereType::ARRAY_IS_EMPTY[\s\S]{0,500}WhereType::ARRAY_IS_NOT_EMPTY/', $avAclCode)
    && (bool) preg_match('/\$em->removeEntity\(\s*\$fUtf8\s*\)[\s\S]{0,700}deleteEntityAttribute\(\s*\$fUtf8/', $av['code']);

$q2705Gs = $gs['found']
    && (bool) preg_match('/assertSame\(\s*0\s*,\s*\$\w+->getTotal\(\)/', $gs['code'])
    && (bool) preg_match('/assertSame\(\s*(?:Record)?Collection::TOTAL_HAS_MORE\s*,\s*\$\w+->getTotal\(\)/', $gs['code'])
    && (bool) preg_match('/assertSame\(\s*(?:Record)?Collection::TOTAL_HAS_NO_MORE\s*,\s*\$\w+->getTotal\(\)/', $gs['code']);

$q2705Mg = $mg['found']
    && (bool) preg_match('/\$merger->process\(\s*new\s+ActionParams\(\s*Contact::ENTITY_TYPE\s*,\s*\$badTargetId\s*\)[\s\S]{0,450}assertInstanceOf\(\s*NotFound::class\s*,\s*\$badTargetEx/', $mg['code'])
    && (bool) preg_match('/\$merger->process\(\s*new\s+ActionParams\(\s*Contact::ENTITY_TYPE\s*,\s*\$emptyTargetId\s*\)\s*,\s*\[\s*\]/', $mg['code'])
    && (bool) preg_match('/\$merger->process\(\s*new\s+ActionParams\(\s*Contact::ENTITY_TYPE\s*,\s*\$selfTargetId\s*\)\s*,\s*\[\s*\$selfTargetId\s*\][\s\S]{0,450}assertNotNull\(\s*\$selfMergeEx/', $mg['code']);

echo json_encode([
    'lbBuilderOk' => $lbBuilderOk,
    'q2705Rt' => $q2705Rt,
    'q2705Av' => $q2705Av,
    'q2705Gs' => $q2705Gs,
    'q2705Mg' => $q2705Mg,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat65 = $PSNativeCommandUseErrorActionPreference
        $exit65p = -1; $raw65p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw65p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe65 $repoRoot 2>&1) -join "`n").Trim()
            $exit65p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat65 }
        $obj65 = if ($exit65p -eq 0 -and $raw65p.Contains('{')) { $raw65p.Substring($raw65p.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $q2703Ok = $q2703Ok -and ($exit65p -eq 0) -and ($null -ne $obj65) -and [bool]$obj65.lbBuilderOk
        $q2705Ok = ($exit65p -eq 0) -and ($null -ne $obj65) -and [bool]$obj65.q2705Rt -and [bool]$obj65.q2705Av -and [bool]$obj65.q2705Gs -and [bool]$obj65.q2705Mg

        $qaDoc65 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc65 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docs65Ok = ($qaDoc65 -match 'open_basedir') -and ($qaDoc65 -match 'auto_prepend_file') `
            -and ($qaDoc65 -match 'dns_get_record') -and ($qaDoc65 -match 'openssl_encrypt') `
            -and ($qaDoc65 -match 'DOMDocument') -and ($qaDoc65 -match 'SimpleXMLElement') `
            -and ($winDoc65 -match 'open_basedir') -and ($winDoc65 -match 'auto_prepend_file') `
            -and ($qaDoc65 -match '(?:65|6[6-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:65|6[6-9]|[7-9][0-9])`?')

        $ok65 = $q2701Ok -and $q2702Ok -and $q2703Ok -and $q2704Ok -and $q2705Ok -and $docs65Ok
        Add-HarnessTestResult `
            -Id 'T65-AUDIT-2701' `
            -Name 'AUDIT-2701 Q27-01..Q27-05 (check-env PDO/DOMDocument/SimpleXMLElement/dns/openssl/curl/GD/open_basedir/auto_prepend_append gates, Resolve-VcImpactMapping aclPortal/Select/Hooks-Common/FileStorage/Upgrades/Cleanup/MassUpdate/FieldSanitize, strict T64+T59 probes, Invoke-QaComposer & check-env.ps1 isolation, Wave-D MoveService/ArrayValue/GlobalSearch-total/Merge boundaries)' `
            -Passed $ok65 `
            -Detail "exit=$exit65p, q2701=$q2701Ok([$($q2701Fail -join ';')]), q2702=$q2702Ok([$($q2702Fail -join ';')]), q2703=$q2703Ok(att=$q2703T64Att,run=$q2703T64Run,rt=$q2703T64Rt,q2605=$q2703T64Q2605,t59=$q2703T59Multi,lb=$($null -ne $obj65 -and $obj65.lbBuilderOk)), q2704=$q2704Ok(comp=$q2704CompRt,ce=$q2704CePs), q2705=$q2705Ok(rt=$($null -ne $obj65 -and $obj65.q2705Rt),av=$($null -ne $obj65 -and $obj65.q2705Av),gs=$($null -ne $obj65 -and $obj65.q2705Gs),mg=$($null -ne $obj65 -and $obj65.q2705Mg)), docs65=$docs65Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t65Dir) { Remove-QaDirectorySafe -Path $t65Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T65-AUDIT-2701' -Name 'AUDIT-2701 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T66: AUDIT-2801 Q28-01..Q28-05 (OrmSelectAndAlias ArrayValue positive-control & non-vacuous removeEntity check; portable T65 open_basedir FAIL+WARN, full 3-class/13-func capability assertions & coupled Q27-05 probes; Resolve-VcImpactMapping security/auth/ACL/controllers/templates/session/loaders/routes/OAuth/Cleanup/FieldDuplicators/HookManager/DataManager/Formula/ExportCustom/LinkManager/Email/Phone/defaults zero-fallback coverage; Wave-D Merge self-merge unconditional rollback + empty-source distinct payload & KB cycle/non-admin DB invariance; check-env DateTimeZone disable_classes crash guard + Phar/XMLWriter/DOMXPath/DateTimeZone/DateTimeImmutable + inet/password/random/openssl_pkey/sign/verify + updated value/required + docs contradiction removal & c8ea41dfe0 6-pitfall sync)
# ---------------------------------------------------------------------------
try {
    $t66Dir = Join-Path $tmpRoot ("harness-t66-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t66Dir -Force | Out-Null
    try {
        $stripPsComments66 = {
            param([string]$Src)
            $toks = $null; $errs = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Src, [ref]$toks, [ref]$errs)
            $sb = [System.Text.StringBuilder]::new($Src.Length)
            $pos = 0
            foreach ($tk in @($toks | Where-Object { $_.Kind -eq [System.Management.Automation.Language.TokenKind]::Comment } | Sort-Object { $_.Extent.StartOffset })) {
                $s = $tk.Extent.StartOffset; $e = $tk.Extent.EndOffset
                if ($s -ge $pos) { [void]$sb.Append($Src.Substring($pos, $s - $pos)); $pos = $e }
            }
            if ($pos -lt $Src.Length) { [void]$sb.Append($Src.Substring($pos)) }
            return $sb.ToString()
        }

        # Q28-01 & Q28-04: PHP token-level AST/code coupling verification on OrmSelectAndAliasRegressionTest & DuplicateMergeRegressionTest
        $probe66 = Join-Path $t66Dir 'probe-t66.php'
        [System.IO.File]::WriteAllText($probe66, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$extractFn = static function (string $src, string $fnName): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $fnName) { continue; }
        $raw = ''; $code = ''; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p]; $id = is_array($t) ? $t[0] : null; $tx = is_array($t) ? $t[1] : $t;
            if (!$started) { if ($t === '{') { $started = true; $depth = 1; } elseif ($t === ';') { break; } continue; }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $raw .= $tx;
                $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        return ['found' => true, 'raw' => $raw, 'code' => $code];
    }
    return ['found' => false, 'raw' => '', 'code' => ''];
};

$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$dupSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/DuplicateMergeRegressionTest.php');

$av = $extractFn($ormSrc, 'testArrayValuePersistenceDiffTruncationAndArrayFilterOperators');
$rt = $extractFn($ormSrc, 'testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines');
$mg = $extractFn($dupSrc, 'testMergePreservesManyManyAndHasChildrenLinksAndRejectsDeletedOrMissingSources');

// Q28-01: $runFilter accepts optional ?array candidate IDs and tests positive control BEFORE removeEntity($fUtf8) + [] AFTER
$q2801Sig = $av['found']
    && (bool) preg_match('/\$runFilter\s*=\s*static\s+function\s*\(\s*array\s+\$\w+\s*,\s*\?array\s+\$(\w+)\s*=\s*null\s*\)/', $av['code'], $mRun)
    && (bool) preg_match('/\$' . preg_quote($mRun[1] ?? '__missing__', '/') . '\s*\?\?\s*\$poolIds/', $av['code']);
$posRemoveUtf8 = strpos($av['code'], '$em->removeEntity($fUtf8)');
$preRemoveUtf8 = $posRemoveUtf8 !== false ? substr($av['code'], 0, $posRemoveUtf8) : '';
$postRemoveUtf8 = $posRemoveUtf8 !== false ? substr($av['code'], $posRemoveUtf8, 600) : '';
$q2801Pre = ($posRemoveUtf8 !== false)
    && (bool) preg_match('/assertSame\(\s*\[\s*\$fUtf8Id\s*\]\s*,\s*\$runFilter\([^;]*\$fUtf8Id\s*\]\s*\)/', $preRemoveUtf8);
$q2801Post = ($posRemoveUtf8 !== false)
    && (bool) preg_match('/assertSame\(\s*\[\s*\]\s*,\s*\$runFilter\([^;]*\$fUtf8Id\s*\]\s*\)/', $postRemoveUtf8)
    && !str_contains($postRemoveUtf8, 'assertNotContains($fUtf8Id');
$q2801Ok = $q2801Sig && $q2801Pre && $q2801Post;

// Q28-04a: DuplicateMerge empty sourceIdList distinct payload + unconditional self-merge DB rollback check
$posEmpty = strpos($mg['raw'], 'MergeEmptySrcTarget');
$emptySec = $posEmpty !== false ? substr($mg['raw'], $posEmpty, 1500) : '';
$q2804Empty = ($posEmpty !== false)
    && str_contains($emptySec, 'MergeEmptySrcUpdated')
    && (bool) preg_match('/last_name[\s\S]{0,350}MergeEmptySrcTarget[\s\S]{0,350}MergeEmptySrcUpdated/', $emptySec);

$posSelf = strpos($mg['raw'], 'MergeSelfTarget');
$selfSec = $posSelf !== false ? substr($mg['raw'], $posSelf) : '';
$posElseSelf = strpos($selfSec, '} else {');
$postElseSelf = $posElseSelf !== false ? substr($selfSec, $posElseSelf) : '';
$q2804Self = ($posSelf !== false) && ($posElseSelf !== false)
    && (bool) preg_match('/assertSame\(\s*404\s*,\s*\$selfMergeEx->getCode\(\)\s*\)\s*;\s*\}\s*[\s\S]{0,600}fetchDeletedFlag\(\s*\'contact\'\s*,\s*\$selfTargetId\s*\)/', $postElseSelf)
    && (bool) preg_match('/assertSame\(\s*404\s*,\s*\$selfMergeEx->getCode\(\)\s*\)\s*;\s*\}\s*[\s\S]{0,900}MergeSelfTarget/', $postElseSelf);

// Q28-04b: OrmSelectAndAlias Section 9 KB cycle DB invariance + non-admin Forbidden message & DB invariance
$posKbCycle = strpos($rt['raw'], '$kbBeforeCycleEx');
$kbSec = $posKbCycle !== false ? substr($rt['raw'], $posKbCycle) : '';
$posKbNonAdmin = strpos($kbSec, '$kbNonAdminBeforeEx');
$kbCycleOnly = $posKbNonAdmin !== false ? substr($kbSec, 0, $posKbNonAdmin) : '';
$kbNonAdminOnly = $posKbNonAdmin !== false ? substr($kbSec, $posKbNonAdmin) : '';
$q2804KbCycle = ($posKbCycle !== false) && ($posKbNonAdmin !== false)
    && str_contains($kbCycleOnly, 'knowledge_base_category_path')
    && (bool) preg_match('/assertNull\([^;]*get\(\s*\'parentId\'\s*\)/', $kbCycleOnly)
    && (bool) preg_match('/\$kbGrandChild->getId\(\)[\s\S]{0,200}\$kb1->getId\(\)/', $kbCycleOnly);
$q2804KbNonAdmin = ($posKbNonAdmin !== false)
    && (bool) preg_match('/assertContains\(\s*\$kbNonAdminBeforeEx->getMessage\(\)\s*,\s*\[\s*\'No edit access to target category\.\'/', $kbNonAdminOnly)
    && (bool) preg_match('/getById\(\s*\$kb2->getId\(\)\s*\)[\s\S]{0,450}assertNull\([^;]*get\(\s*\'parentId\'\s*\)/', $kbNonAdminOnly)
    && (bool) preg_match('/getById\(\s*\$kb2->getId\(\)\s*\)[\s\S]{0,650}get\(\s*\'order\'\s*\)/', $kbNonAdminOnly);

echo json_encode([
    'q2801Ok' => $q2801Ok,
    'q2801Sig' => $q2801Sig,
    'q2801Pre' => $q2801Pre,
    'q2801Post' => $q2801Post,
    'q2804Empty' => $q2804Empty,
    'q2804Self' => $q2804Self,
    'q2804KbCycle' => $q2804KbCycle,
    'q2804KbNonAdmin' => $q2804KbNonAdmin,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat66 = $PSNativeCommandUseErrorActionPreference
        $exit66p = -1; $raw66p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw66p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe66 $repoRoot 2>&1) -join "`n").Trim()
            $exit66p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat66 }
        $obj66 = if ($exit66p -eq 0 -and $raw66p.Contains('{')) { $raw66p.Substring($raw66p.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $q2801Ok = ($exit66p -eq 0) -and ($null -ne $obj66) -and [bool]$obj66.q2801Ok
        $q2804Ok = ($exit66p -eq 0) -and ($null -ne $obj66) -and [bool]$obj66.q2804Empty -and [bool]$obj66.q2804Self -and [bool]$obj66.q2804KbCycle -and [bool]$obj66.q2804KbNonAdmin

        # Q28-02: T65 portability (no hardcoded D:\learn-data), open_basedir FAIL+WARN, full 3-class/13-func capability checks & coupled Q27-05 probes
        $hRaw66 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx65s66 = $hRaw66.IndexOf('# T65:')
        $idx66s66 = $hRaw66.IndexOf('# T66:')
        $sec65Code66 = & $stripPsComments66 ($hRaw66.Substring($idx65s66, $idx66s66 - $idx65s66))
        $q2802NoHardcodedPath = ($sec65Code66 -notmatch 'D:\\learn-data')
        $q2802ObFailWarn = ($sec65Code66 -match "status\s*-ne\s*'FAIL'") -and ($sec65Code66 -match "status\s*-ne\s*'WARN'") -and ($sec65Code66 -match '\$PSScriptRoot')
        $q2802AllFuncs = ($sec65Code66 -match 'PHP Extension Capabilities\*') `
            -and ($sec65Code66 -match 'openssl_decrypt') -and ($sec65Code66 -match 'openssl_random_pseudo_bytes') `
            -and ($sec65Code66 -match 'imagecreatefromjpeg') -and ($sec65Code66 -match 'imagecreatefromgif') -and ($sec65Code66 -match 'imagecreatefromwebp') `
            -and ($sec65Code66 -match 'imagegif') -and ($sec65Code66 -match 'imagewebp')
        $q2802Coupled = ($sec65Code66 -notmatch 'str_contains\(\$mg\[''raw''\],\s*''MergeSelfTarget''\)') `
            -and ($sec65Code66 -notmatch 'str_contains\(\$rt\[''raw''\],\s*''kbChild''\)') `
            -and ($sec65Code66 -match 'moveService->move\\?\(') `
            -and ($sec65Code66 -match 'merger->process\\?\(')
        $q2802Ok = $q2802NoHardcodedPath -and $q2802ObFailWarn -and $q2802AllFuncs -and $q2802Coupled

        # Q28-03: Resolve-VcImpactMapping security/auth/ACL/core/tools blind spots (0 Safety Fallback)
        $vcPath66 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve66 = Get-AstFunctionDefinition -ScriptPath $vcPath66 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve66) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve66.Extent.Text
        $hasMapped66 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb66 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mapChecks66 = @(
            @{ Path = 'application/Espo/Core/Acl.php'; Must = @('Core/Acl/AclTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Core/Controllers/Record.php'; Must = @('Record/DuplicateFindTest.php', 'Core/Acl/AclTest.php') },
            @{ Path = 'application/Espo/Core/Templates/Controllers/Base.php'; Must = @('Record/DuplicateFindTest.php', 'Core/Acl/AclTest.php') },
            @{ Path = 'application/Espo/Core/ApplicationRunners/Api.php'; Must = @('Core/Authentication/AuthenticationTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Core/ApplicationUser.php'; Must = @('Core/Acl/AclTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Core/Session/DefaultSession.php'; Must = @('Core/Authentication/AuthenticationTest.php', 'QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
            @{ Path = 'application/Espo/Core/Loaders/Acl.php'; Must = @('Core/Acl/AclTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Resources/routes.json'; Must = @('Core/Authentication/AuthenticationTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Tools/OAuth/ConnectionService.php'; Must = @('Tools/OAuthServer/AuthorizationServerTest.php', 'QaRegression/AuthUploadAndDataPrivacyRegressionTest.php') },
            @{ Path = 'application/Espo/Tools/Oidc/Service.php'; Must = @('Core/Authentication/AuthenticationTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Core/ExternalAccount/ClientManager.php'; Must = @('User/AccessTest.php', 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
            @{ Path = 'application/Espo/Controllers/Admin.php'; Must = @('Settings/AccessTest.php', 'Core/Rebuild/CorrectSettingsLinksTest.php') },
            @{ Path = 'application/Espo/Controllers/InboundEmail.php'; Must = @('Email/EmailEntityTest.php', 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
            @{ Path = 'application/Espo/Controllers/EmailFolder.php'; Must = @('Email/EmailEntityTest.php', 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') },
            @{ Path = 'application/Espo/Core/Cleanup/Cleanup.php'; Must = @('Core/Job/JobTest.php', 'QaRegression/BackgroundJobsAndRestoreRegressionTest.php') },
            @{ Path = 'application/Espo/Classes/FieldDuplicators/Wysiwyg.php'; Must = @('Record/DuplicateFindTest.php', 'QaRegression/AttachmentAndSettingsSecurityRegressionTest.php') },
            @{ Path = 'application/Espo/Core/HookManager.php'; Must = @('Core/Rebuild/CorrectSettingsLinksTest.php', 'Record/DuplicateFindTest.php') },
            @{ Path = 'application/Espo/Core/DataManager.php'; Must = @('Core/Rebuild/CorrectSettingsLinksTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Tools/Formula/Service.php'; Must = @('Core/Formula/FormulaTest.php') },
            @{ Path = 'application/Espo/Tools/ExportCustom/ExportCustom.php'; Must = @('Export/ExportTest.php', 'QaRegression/ImportExportRegressionTest.php') },
            @{ Path = 'application/Espo/Tools/LinkManager/LinkManager.php'; Must = @('Tools/EntityTypeManager/EntityTypeManagerTest.php', 'Tools/FieldManager/FieldManagerTest.php') },
            @{ Path = 'application/Espo/Repositories/EmailAddress.php'; Must = @('Email/EmailEntityTest.php', 'QaRegression/DuplicateMergeRegressionTest.php') },
            @{ Path = 'application/Espo/Resources/defaults/config.php'; Must = @('Settings/AccessTest.php', 'Core/Rebuild/CorrectSettingsLinksTest.php') }
        )
        $q2803Fail = [System.Collections.Generic.List[string]]::new()
        foreach ($mc66 in $mapChecks66) {
            $resM66 = Resolve-VcImpactMapping -ChangedAppFiles @($mc66.Path) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            if (-not (& $noFb66 $resM66)) { $q2803Fail.Add("fb:$($mc66.Path)") }
            foreach ($ms66 in $mc66.Must) {
                if (-not (& $hasMapped66 $resM66 $ms66)) { $q2803Fail.Add("miss:$($mc66.Path)->$ms66") }
            }
        }
        $q2803Ok = ($q2803Fail.Count -eq 0)

        # Q28-05: check-env.php DateTimeZone crash guard, missing classes/funcs, updated value/required, docs contradiction & c8ea41dfe0 6-pitfall sync
        $cePhp66 = Join-Path $PSScriptRoot 'check-env.php'
        $runCe66 = {
            param([string[]]$ExtraArgs)
            $prevNat = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $args66 = @('-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=') + $ExtraArgs + @($cePhp66, '--json')
                $raw = (@(& $toolchain.PhpBin @args66 2>&1) -join "`n").Trim()
                $ec = $LASTEXITCODE
            }
            finally { $PSNativeCommandUseErrorActionPreference = $prevNat }
            $jsonOk = $raw.StartsWith('{')
            $obj = if ($jsonOk) { try { $raw | ConvertFrom-Json } catch { $null } } else { $null }
            return [PSCustomObject]@{ ExitCode = $ec; Raw = $raw; JsonClean = $jsonOk; Obj = $obj }
        }

        $q2805Fail = [System.Collections.Generic.List[string]]::new()
        foreach ($cls66 in @('Phar', 'XMLWriter', 'DOMXPath', 'DateTimeZone', 'DateTimeImmutable')) {
            $r66 = & $runCe66 @('-d', "disable_classes=$cls66")
            $capHit66 = if ($null -ne $r66.Obj) { @($r66.Obj.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like 'PHP Extension Capabilities*' -and $_.value -match [regex]::Escape($cls66) }).Count -ge 1 } else { $false }
            if ($r66.ExitCode -ne 1 -or -not $r66.JsonClean -or $null -eq $r66.Obj -or [bool]$r66.Obj.ok -or -not $capHit66) {
                $q2805Fail.Add("dc:$cls66(ec=$($r66.ExitCode),clean=$($r66.JsonClean),cap=$capHit66)")
            }
        }
        foreach ($fn66 in @('inet_pton', 'inet_ntop', 'password_hash', 'password_verify', 'random_bytes', 'random_int', 'openssl_pkey_get_private', 'openssl_pkey_get_public', 'openssl_pkey_get_details', 'openssl_sign', 'openssl_verify')) {
            $r66 = & $runCe66 @('-d', "disable_functions=$fn66")
            $capHit66 = if ($null -ne $r66.Obj) { @($r66.Obj.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like 'PHP Extension Capabilities*' -and $_.value -match [regex]::Escape($fn66) }).Count -ge 1 } else { $false }
            if ($r66.ExitCode -ne 1 -or -not $r66.JsonClean -or $null -eq $r66.Obj -or [bool]$r66.Obj.ok -or -not $capHit66) {
                $q2805Fail.Add("df:$fn66(ec=$($r66.ExitCode),clean=$($r66.JsonClean),cap=$capHit66)")
            }
        }
        $rNorm66 = & $runCe66 @()
        $capNorm66 = if ($null -ne $rNorm66.Obj) { @($rNorm66.Obj.checks | Where-Object { $_.name -like 'PHP Extension Capabilities*' }) | Select-Object -First 1 } else { $null }
        foreach ($tok66 in @('PDO', 'DOMDocument', 'SimpleXMLElement', 'Phar', 'XMLWriter', 'DOMXPath', 'DateTimeZone', 'DateTimeImmutable', 'dns_get_record', 'openssl_encrypt', 'password_hash', 'random_bytes', 'inet_pton')) {
            if ($null -eq $capNorm66 -or ($capNorm66.value -notmatch [regex]::Escape($tok66)) -or ($capNorm66.required -notmatch [regex]::Escape($tok66))) {
                $q2805Fail.Add("capStr:$tok66")
            }
        }
        $q2805Ok = ($q2805Fail.Count -eq 0)

        $qaDoc66 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc66 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docs66Ok = ($winDoc66 -notmatch '三者均不可被') `
            -and ($winDoc66 -match 'c8ea41dfe0') `
            -and ($winDoc66 -match 'captureSetData') `
            -and ($winDoc66 -match 'getOwnStorableAttributeList') `
            -and ($winDoc66 -match 'FieldType::CURRENCY_CONVERTED') `
            -and ($winDoc66 -match 'getEntityByAddressId') `
            -and ($winDoc66 -match 'AccountContact') `
            -and ($winDoc66 -match 'assertArrayHasKey') `
            -and ($qaDoc66 -match 'DateTimeZone') -and ($qaDoc66 -match 'password_hash') -and ($qaDoc66 -match 'inet_pton') `
            -and ($qaDoc66 -match '(?:66|6[7-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:66|6[7-9]|[7-9][0-9])`?')

        $ok66 = $q2801Ok -and $q2802Ok -and $q2803Ok -and $q2804Ok -and $q2805Ok -and $docs66Ok
        Add-HarnessTestResult `
            -Id 'T66-AUDIT-2801' `
            -Name 'AUDIT-2801 Q28-01..Q28-05 (ArrayValue non-vacuous removeEntity + positive control, portable T65 open_basedir FAIL+WARN & full capability/coupled probes, Resolve-VcImpactMapping 23 security/core/tool blind spots, Merge/KB DB rollback invariance, check-env DateTimeZone crash guard + 5 classes/11 funcs & c8ea41dfe0 6-pitfall docs sync)' `
            -Passed $ok66 `
            -Detail "exit=$exit66p, q2801=$q2801Ok(sig=$($null -ne $obj66 -and $obj66.q2801Sig),pre=$($null -ne $obj66 -and $obj66.q2801Pre),post=$($null -ne $obj66 -and $obj66.q2801Post)), q2802=$q2802Ok(noPath=$q2802NoHardcodedPath,obFW=$q2802ObFailWarn,funcs=$q2802AllFuncs,coupled=$q2802Coupled), q2803=$q2803Ok([$($q2803Fail -join ';')]), q2804=$q2804Ok(empty=$($null -ne $obj66 -and $obj66.q2804Empty),self=$($null -ne $obj66 -and $obj66.q2804Self),kbCyc=$($null -ne $obj66 -and $obj66.q2804KbCycle),kbAdm=$($null -ne $obj66 -and $obj66.q2804KbNonAdmin)), q2805=$q2805Ok([$($q2805Fail -join ';')]), docs66=$docs66Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t66Dir) { Remove-QaDirectorySafe -Path $t66Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T66-AUDIT-2801' -Name 'AUDIT-2801 regression' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T67: AUDIT-2901 Q29-01..Q29-05 (check-env.php variables_order without S zero-byte silent exit=0 fix, register_argc_argv=0 getopt TypeError crash fix, default_charset/arg_separator.output/precision/serialize_precision gates & dynamic tmpRootHint; Resolve-VcImpactMapping Modules/Crm/Resources/metadata ACL + Modules/Crm/Classes/Select + CRM entities/ConsoleCommands/Core-Console/Layout/Controllers/Core-Container/Application zero-fallback coverage; CascadeDelete baselineRoleId orig capture inside try/finally & OrmSelect assertForbiddenThrown HTTP 403 code check; T65 quoted open_basedir & T66 coupled KB non-admin assertion; Attachment ZIP file_put_contents inside try/finally + assertNotFalse; docs parity)
# ---------------------------------------------------------------------------
try {
    $t67Dir = Join-Path $tmpRoot ("harness-t67-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    New-Item -ItemType Directory -Path $t67Dir -Force | Out-Null
    try {
        $stripPsComments67 = {
            param([string]$Src)
            $toks = $null; $errs = $null
            $null = [System.Management.Automation.Language.Parser]::ParseInput($Src, [ref]$toks, [ref]$errs)
            $sb = [System.Text.StringBuilder]::new($Src.Length)
            $pos = 0
            foreach ($tk in @($toks | Where-Object { $_.Kind -eq [System.Management.Automation.Language.TokenKind]::Comment } | Sort-Object { $_.Extent.StartOffset })) {
                $s = $tk.Extent.StartOffset; $e = $tk.Extent.EndOffset
                if ($s -ge $pos) { [void]$sb.Append($Src.Substring($pos, $s - $pos)); $pos = $e }
            }
            if ($pos -lt $Src.Length) { [void]$sb.Append($Src.Substring($pos)) }
            return $sb.ToString()
        }

        # Q29-01: Live check-env.php --json gates for variables_order, register_argc_argv, default_charset, arg_separator.output, precision, serialize_precision
        $cePhp67 = Join-Path $PSScriptRoot 'check-env.php'
        $runCe67 = {
            param([string[]]$ExtraArgs)
            $prevNat = $PSNativeCommandUseErrorActionPreference
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                $args67 = @('-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=') + $ExtraArgs + @($cePhp67, '--json')
                $raw = (@(& $toolchain.PhpBin @args67 2>&1) -join "`n").Trim()
                $ec = $LASTEXITCODE
            }
            finally { $PSNativeCommandUseErrorActionPreference = $prevNat }
            $jsonOk = $raw.StartsWith('{')
            $obj = if ($jsonOk) { try { $raw | ConvertFrom-Json } catch { $null } } else { $null }
            return [PSCustomObject]@{ ExitCode = $ec; Raw = $raw; JsonClean = $jsonOk; Obj = $obj }
        }

        $q2901Fail = [System.Collections.Generic.List[string]]::new()
        $iniNegCases67 = @(
            @{ Flag = 'variables_order=GPCE'; CheckLike = 'PHP CLI Runtime INI*'; Token = 'variables_order' },
            @{ Flag = 'variables_order=GPC'; CheckLike = 'PHP CLI Runtime INI*'; Token = 'variables_order' },
            @{ Flag = 'variables_order=S'; CheckLike = 'PHP CLI Runtime INI*'; Token = 'variables_order' },
            @{ Flag = 'register_argc_argv=0'; CheckLike = 'PHP CLI Runtime INI*'; Token = 'register_argc_argv' },
            @{ Flag = 'default_charset=ISO-8859-1'; CheckLike = 'PHP Charset*'; Token = 'default_charset' },
            @{ Flag = 'arg_separator.output=&amp;'; CheckLike = 'PHP Charset*'; Token = 'arg_separator' },
            @{ Flag = 'precision=4'; CheckLike = 'PHP Float Precision*'; Token = 'precision' },
            @{ Flag = 'serialize_precision=4'; CheckLike = 'PHP Float Precision*'; Token = 'serialize_precision' }
        )
        foreach ($nc in $iniNegCases67) {
            $r67 = & $runCe67 @('-d', $nc.Flag)
            $hit = if ($null -ne $r67.Obj) { @($r67.Obj.checks | Where-Object { $_.status -eq 'FAIL' -and $_.name -like $nc.CheckLike -and $_.value -match [regex]::Escape($nc.Token) }).Count -ge 1 } else { $false }
            if ($r67.ExitCode -ne 1 -or -not $r67.JsonClean -or $null -eq $r67.Obj -or [bool]$r67.Obj.ok -or -not $hit) {
                $q2901Fail.Add("$($nc.Flag)(ec=$($r67.ExitCode),clean=$($r67.JsonClean),hit=$hit)")
            }
        }
        $ceSrc67 = Get-Content -LiteralPath $cePhp67 -Raw -Encoding UTF8
        if ($ceSrc67 -match 'e\.g\.\s*D:/learn-data/\.tmp|include the repo root,\s*D:/learn-data/\.tmp') {
            $q2901Fail.Add('hardcoded-tmp-remediation')
        }
        $q2901Ok = ($q2901Fail.Count -eq 0)

        # Q29-02: Resolve-VcImpactMapping Modules/Crm/Resources/metadata ACL + Modules/Crm/Classes/Select + CRM entities + ConsoleCommands + Layout + Controllers + Core/Container/Application zero-fallback coverage
        $vcPath67 = Join-Path $PSScriptRoot 'verify-change.ps1'
        $fnResolve67 = Get-AstFunctionDefinition -ScriptPath $vcPath67 -FunctionName 'Resolve-VcImpactMapping'
        if ($null -eq $fnResolve67) { throw 'Resolve-VcImpactMapping not found in verify-change.ps1' }
        Invoke-Expression $fnResolve67.Extent.Text
        $hasMapped67 = { param($m, [string]$suffix) @($m.Files | Where-Object { ([string]$_).Replace('\', '/') -like "*$suffix" }).Count -gt 0 }
        $noFb67 = { param($m) @($m.MappingReasons | Where-Object { $_ -like '*Safety fallback*' }).Count -eq 0 }

        $mapChecks67 = @(
            @{ Path = 'application/Espo/Modules/Crm/Resources/metadata/app/acl.json'; Must = @('Core/Acl/AclTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Resources/metadata/app/aclPortal.json'; Must = @('Portal/AclTest.php', 'Core/Acl/AclTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Resources/metadata/aclDefs/Document.json'; Must = @('Core/Acl/AclTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Resources/metadata/aclDefs/KnowledgeBaseArticle.json'; Must = @('Core/Acl/AclTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Classes/Select/KnowledgeBaseArticle/AccessControlFilters/Mandatory.php'; Must = @('Core/Select/SelectBuilderTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Classes/Select/CampaignLogRecord/AccessControlFilters/OnlyOwn.php'; Must = @('Core/Select/SelectBuilderTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Controllers/Document.php'; Must = @('Record/DuplicateFindTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Tools/KnowledgeBase/Service.php'; Must = @('Record/DuplicateFindTest.php', 'QaRegression/OrmSelectAndAliasRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Tools/Campaign/MailMergeService.php'; Must = @('Tools/Pdf/', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/EntryPoints/Unsubscribe.php'; Must = @('UserSecurity/', 'QaRegression/StreamPortalAndEmailFolderRegressionTest.php') },
            @{ Path = 'application/Espo/Classes/ConsoleCommands/CronRun.php'; Must = @('Commands/', 'Core/Job/JobTest.php') },
            @{ Path = 'application/Espo/Classes/ConsoleCommands/Import.php'; Must = @('Commands/', 'Tools/Import/ImportTest.php') },
            @{ Path = 'application/Espo/Classes/ConsoleCommands/RebuildCategoryPaths.php'; Must = @('Commands/', 'QaRegression/OrmSelectAndAliasRegressionTest.php') },
            @{ Path = 'application/Espo/Core/Console/CommandManager.php'; Must = @('Commands/') },
            @{ Path = 'application/Espo/Tools/Layout/Service.php'; Must = @('Record/DuplicateFindTest.php', 'QaRegression/AclPermissionRegressionTest.php') },
            @{ Path = 'application/Espo/Controllers/ScheduledJob.php'; Must = @('Core/Job/JobTest.php', 'QaRegression/BackgroundJobsAndRestoreRegressionTest.php') },
            @{ Path = 'application/Espo/Controllers/Formula.php'; Must = @('Core/Formula/FormulaTest.php') },
            @{ Path = 'application/Espo/Core/Application.php'; Must = @('Core/Rebuild/CorrectSettingsLinksTest.php', 'Core/Acl/AclTest.php') },
            @{ Path = 'application/Espo/Core/Container/Container.php'; Must = @('Core/Binding/') },
            @{ Path = 'application/Espo/Modules/Crm/Classes/FieldValidators/Meeting/ExternalService/Valid.php'; Must = @('Event/EventTest.php', 'Record/FieldValidationTest.php', 'QaRegression/TimezoneDateFilterRegressionTest.php') },
            @{ Path = 'application/Espo/Modules/Crm/Classes/Select/Account/PrimaryFilters/Customers.php'; Must = @('Account/SearchTest.php', 'Core/Select/SelectBuilderTest.php', 'QaRegression/CascadeDeleteOrphanRegressionTest.php') }
        )
        $q2902Fail = [System.Collections.Generic.List[string]]::new()
        foreach ($mc67 in $mapChecks67) {
            $resM67 = Resolve-VcImpactMapping -ChangedAppFiles @($mc67.Path) -ChangedTestFiles @() -ExtraModuleNames @() -RepoRootPath $repoRoot
            if (-not (& $noFb67 $resM67)) { $q2902Fail.Add("fb:$($mc67.Path)") }
            foreach ($ms67 in $mc67.Must) {
                $msPat67 = if ($ms67.EndsWith('/')) { "*$ms67*" } else { "*$ms67" }
                $hit67 = @($resM67.Files | Where-Object { ([string]$_).Replace('\', '/') -like $msPat67 }).Count -gt 0
                if (-not $hit67) { $q2902Fail.Add("miss:$($mc67.Path)->$ms67") }
            }
        }
        $q2902Ok = ($q2902Fail.Count -eq 0)

        # Q29-03 & Q29-05: PHP token-level checks on CascadeDeleteRegressionTest, OrmSelectAndAliasRegressionTest & AttachmentAndSettingsSecurityRegressionTest
        $probe67 = Join-Path $t67Dir 'probe-t67.php'
        [System.IO.File]::WriteAllText($probe67, @'
<?php
declare(strict_types=1);
$repoRoot = $argv[1];

$extractFn = static function (string $src, string $fnName): array {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; }
        if ($j < $n && $tokens[$j] === '&') { $j++; }
        if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $fnName) { continue; }
        $raw = ''; $code = ''; $started = false; $depth = 0;
        for ($p = $j; $p < $n; $p++) {
            $t = $tokens[$p]; $id = is_array($t) ? $t[0] : null; $tx = is_array($t) ? $t[1] : $t;
            if (!$started) { if ($t === '{') { $started = true; $depth = 1; } elseif ($t === ';') { break; } continue; }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $raw .= $tx;
                $code .= ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) ? "''" : $tx;
            }
            if ($t === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t === '}') { $depth--; if ($depth === 0) { break; } }
        }
        return ['found' => true, 'raw' => $raw, 'code' => $code];
    }
    return ['found' => false, 'raw' => '', 'code' => ''];
};

$cdSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/CascadeDeleteRegressionTest.php');
$ormSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/OrmSelectAndAliasRegressionTest.php');
$attSrc = (string) file_get_contents($repoRoot . '/tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php');

$cdRole = $extractFn($cdSrc, 'testReferencedRoleDeletionBlockedUntilUnreferenced');
$q2903Cd = $cdRole['found']
    && (bool) preg_match('/\$origBaselineRoleId\s*=\s*\$this->getConfig\(\)->get\(\s*\'baselineRoleId\'\s*\)/', $cdRole['raw'])
    && (bool) preg_match('/try\s*\{\s*\$this->setConfigParams\(\s*\[\s*\'baselineRoleId\'\s*=>\s*\$role->getId\(\)\s*\]\s*\)/', $cdRole['raw'])
    && (bool) preg_match('/finally\s*\{\s*\$this->setConfigParams\(\s*\[\s*\'baselineRoleId\'\s*=>\s*\$origBaselineRoleId\s*\]\s*\)/', $cdRole['raw']);

$ormForb = $extractFn($ormSrc, 'assertForbiddenThrown');
$q2903Orm = $ormForb['found']
    && (bool) preg_match('/assertSame\(\s*403\s*,\s*\$caught->getCode\(\)/', $ormForb['code']);

$attPdf = $extractFn($attSrc, 'testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines');
$q2905Zip = $attPdf['found']
    && (bool) preg_match('/try\s*\{\s*\$this->assertNotFalse\(\s*file_put_contents\(\s*\$tmpZip\b/', $attPdf['code'])
    && (bool) preg_match('/try\s*\{\s*\$this->assertNotFalse\(\s*file_put_contents\(\s*\$tmpZipNoAcl\b/', $attPdf['code'])
    && (bool) preg_match('/try\s*\{\s*\$this->assertNotFalse\(\s*file_put_contents\(\s*\$tmpZipEmpty\b/', $attPdf['code']);

echo json_encode([
    'q2903Cd' => $q2903Cd,
    'q2903Orm' => $q2903Orm,
    'q2905Zip' => $q2905Zip,
]);
'@, [System.Text.UTF8Encoding]::new($false))

        $prevNat67 = $PSNativeCommandUseErrorActionPreference
        $exit67p = -1; $raw67p = ''
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $raw67p = (@(& $toolchain.PhpBin -d opcache.enable_cli=0 -d opcache.restrict_api= $probe67 $repoRoot 2>&1) -join "`n").Trim()
            $exit67p = $LASTEXITCODE
        }
        finally { $PSNativeCommandUseErrorActionPreference = $prevNat67 }
        $obj67 = if ($exit67p -eq 0 -and $raw67p.Contains('{')) { $raw67p.Substring($raw67p.IndexOf('{')) | ConvertFrom-Json } else { $null }
        $q2903Ok = ($exit67p -eq 0) -and ($null -ne $obj67) -and [bool]$obj67.q2903Cd -and [bool]$obj67.q2903Orm
        $q2905Ok = ($exit67p -eq 0) -and ($null -ne $obj67) -and [bool]$obj67.q2905Zip

        # Q29-04: T65 quoted open_basedir=$PSScriptRoot & T66 coupled KB non-admin assertion
        $hRaw67 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'test-qa-harness.ps1') -Raw -Encoding UTF8
        $idx65s67 = $hRaw67.IndexOf('# T65:')
        $idx66s67 = $hRaw67.IndexOf('# T66:')
        $idx67s67 = $hRaw67.IndexOf('# T67:')
        $sec65Code67 = & $stripPsComments67 ($hRaw67.Substring($idx65s67, $idx66s67 - $idx65s67))
        $sec66Code67 = & $stripPsComments67 ($hRaw67.Substring($idx66s67, $idx67s67 - $idx66s67))
        $q2904T65Quote = ($sec65Code67 -match 'open_basedir=`"\$PSScriptRoot`"')
        $q2904T66Coupled = ($sec66Code67 -notmatch 'str_contains\(\$kbNonAdminOnly,\s*''No edit access to target category\.''\)') `
            -and ($sec66Code67 -match 'assertContains\\?\([^)]*kbNonAdminBeforeEx')
        $q2904Ok = $q2904T65Quote -and $q2904T66Coupled

        $qaDoc67 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\QA.md') -Raw -Encoding UTF8
        $winDoc67 = Get-Content -LiteralPath (Join-Path $repoRoot 'docs\WINDOWS.md') -Raw -Encoding UTF8
        $docs67Ok = ($qaDoc67 -match 'variables_order') -and ($qaDoc67 -match 'register_argc_argv') `
            -and ($qaDoc67 -match 'default_charset') -and ($qaDoc67 -match 'arg_separator\.output') `
            -and ($qaDoc67 -match 'serialize_precision') `
            -and ($winDoc67 -match 'variables_order') -and ($winDoc67 -match 'register_argc_argv') `
            -and ($winDoc67 -match 'default_charset') -and ($winDoc67 -match 'arg_separator\.output') `
            -and ($winDoc67 -match 'serialize_precision') `
            -and ($qaDoc67 -match '(?:67|6[8-9]|[7-9][0-9])\s*项\s*`?T1\.\.T(?:67|6[8-9]|[7-9][0-9])`?')

        $ok67 = $q2901Ok -and $q2902Ok -and $q2903Ok -and $q2904Ok -and $q2905Ok -and $docs67Ok
        Add-HarnessTestResult `
            -Id 'T67-AUDIT-2901' `
            -Name 'AUDIT-2901 Q29-01..Q29-05 (check-env variables_order/register_argc_argv silent-exit & TypeError fixes + default_charset/arg_separator/precision/serialize_precision gates, Resolve-VcImpactMapping Modules/Crm ACL+Select+CRM entities+ConsoleCommands+Layout+Core zero-fallback, CascadeDelete baselineRoleId try/finally & OrmSelect 403 check, T65/T66 hardening, Attachment ZIP try/finally & docs parity)' `
            -Passed $ok67 `
            -Detail "exit=$exit67p, q2901=$q2901Ok([$($q2901Fail -join ';')]), q2902=$q2902Ok([$($q2902Fail -join ';')]), q2903=$q2903Ok(cd=$($null -ne $obj67 -and $obj67.q2903Cd),orm=$($null -ne $obj67 -and $obj67.q2903Orm)), q2904=$q2904Ok(t65Q=$q2904T65Quote,t66C=$q2904T66Coupled), q2905=$q2905Ok(zip=$($null -ne $obj67 -and $obj67.q2905Zip)), docs67=$docs67Ok"
    }
    finally {
        if (Test-Path -LiteralPath $t67Dir) { Remove-QaDirectorySafe -Path $t67Dir }
    }
}
catch {
    Add-HarnessTestResult -Id 'T67-AUDIT-2901' -Name 'AUDIT-2901 regression' -Passed $false -Detail $_.Exception.Message
}

$failed = @($results | Where-Object { $_.Status -ne 'PASS' })
Write-Host ""
Write-Host ("QA Harness Self-Test Summary: total={0}, passed={1}, failed={2}" -f $results.Count, ($results.Count - $failed.Count), $failed.Count) -ForegroundColor $(if ($failed.Count -eq 0) { 'Green' } else { 'Red' })
if ($failed.Count -gt 0) {
    exit 1
}
exit 0
