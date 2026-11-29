#Requires -Version 7.3
<#
.SYNOPSIS
    Self-contained regression & contract test suite for EspoCRM QA harness scripts,
    environment checks, impact mapping, and Tester.php snapshot freshness.
.DESCRIPTION
    Executes fast (<5s), deterministic, zero-MariaDB checks guarding QA harness
    invariants discovered during Wave-3 strict quality audits:
      T1 (M9):  composer.lock hard ext-* parity in check-env.php
      T2 (M7):  check-env.ps1 / check-env.php ambient MYSQL_PWD isolation
      T3 (M10): verify-change.ps1 Resolve-VcImpactMapping coverage for ACL/Select/Config/Merge
      T4 (M5):  verify-change.ps1 -ProveNewTestsFailOnBase CountParity & 0-test-file fail gate
      T5 (M6):  verify-repro.ps1 TEST_INSTALL_PATH / TEST_CONFIG_PATH / MYSQL_PWD isolation
      T6 (M8):  run-live-repros.ps1 -SkipBuild -TargetRef stale-package headSha guard
      T7 (L4):  Tester.php buildCleanSnapshotKey() .qa-build-meta.json freshness sensitivity
#>
[CmdletBinding()]
param(
    [string]$PhpBin = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
. (Join-Path $PSScriptRoot 'common.ps1')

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

function Get-AstFunctionDefinition {
    param(
        [Parameter(Mandatory = $true)][string]$ScriptPath,
        [Parameter(Mandatory = $true)][string]$FunctionName
    )
    $tokens = $null
    $errors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile($ScriptPath, [ref]$tokens, [ref]$errors)
    if ($errors.Count -gt 0) {
        throw "Parse errors in ${ScriptPath}: $($errors[0].Message)"
    }
    $fnAst = $ast.FindAll({
        param($node)
        $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $FunctionName
    }, $true) | Select-Object -First 1
    return $fnAst
}

# ---------------------------------------------------------------------------
# T1 (M9): composer.lock hard ext-* parity in scripts/qa/check-env.php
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
    Add-HarnessTestResult `
        -Id 'T1-M9' `
        -Name 'composer.lock ext-* parity in check-env.php' `
        -Passed ($missing.Count -eq 0) `
        -Detail $(if ($missing.Count -eq 0) { "All $($required.Count) non-provided composer.lock extensions covered ($($checked.Count) checked)." } else { "Missing $($missing.Count) required composer.lock ext(s): $($missing -join ', ')" })
}
catch {
    Add-HarnessTestResult -Id 'T1-M9' -Name 'composer.lock ext-* parity in check-env.php' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T2 (M7): check-env.ps1 / check-env.php ambient MYSQL_PWD isolation
# ---------------------------------------------------------------------------
try {
    $checkEnvPs1 = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'check-env.ps1') -Raw
    $savesMysqlPwd = ($checkEnvPs1 -match 'MYSQL_PWD') -and ($checkEnvPs1 -match 'Remove-Item\s+Env:MYSQL_PWD')
    $passesExplicitEmpty = ($checkEnvPs1 -match '--no-db-password') -or ($checkEnvPs1 -match '--db-password=')

    $checkEnvPhp = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'check-env.php') -Raw
    $phpHandlesEmptyArg = ($checkEnvPhp -match 'no-db-password') -or ($checkEnvPhp -match '--db-password=')
    $ok = $savesMysqlPwd -and $passesExplicitEmpty -and $phpHandlesEmptyArg
    Add-HarnessTestResult `
        -Id 'T2-M7' `
        -Name 'check-env.ps1/php ambient MYSQL_PWD isolation' `
        -Passed $ok `
        -Detail "savesClearsMysqlPwd=$savesMysqlPwd, passesExplicitEmpty=$passesExplicitEmpty, phpHandlesEmptyArg=$phpHandlesEmptyArg"
}
catch {
    Add-HarnessTestResult -Id 'T2-M7' -Name 'check-env.ps1/php ambient MYSQL_PWD isolation' -Passed $false -Detail $_.Exception.Message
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
        -Detail $(if ($missingMappings.Count -eq 0) { 'All 5 ACL/Select/Config/Merge mapping cases covered.' } else { $missingMappings -join '; ' })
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
        Add-HarnessTestResult -Id 'T4-M5' -Name 'verify-change.ps1 BaseProof CountParity & 0-file gate' -Passed $false -Detail 'Helper Test-VcNewTestsBaseProofGate not found (CountParity still WARN-only and 0-test-files silently passes).'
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
# T5 (M6): verify-repro.ps1 TEST_INSTALL_PATH / TEST_CONFIG_PATH / MYSQL_PWD isolation
# ---------------------------------------------------------------------------
try {
    $vrSrc = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'verify-repro.ps1') -Raw
    $hasSaveKeys = ($vrSrc -match "'TEST_INSTALL_PATH'") -and ($vrSrc -match "'TEST_CONFIG_PATH'") -and ($vrSrc -match "'MYSQL_PWD'")
    $clearsVars = ($vrSrc -match 'Remove-Item\s+Env:TEST_INSTALL_PATH') `
        -and ($vrSrc -match 'Remove-Item\s+Env:TEST_CONFIG_PATH') `
        -and ($vrSrc -match 'Remove-Item\s+Env:MYSQL_PWD')
    $ok = $hasSaveKeys -and $clearsVars
    Add-HarnessTestResult `
        -Id 'T5-M6' `
        -Name 'verify-repro.ps1 env isolation (TEST_INSTALL_PATH/TEST_CONFIG_PATH/MYSQL_PWD)' `
        -Passed $ok `
        -Detail "hasSaveKeys=$hasSaveKeys, clearsVars=$clearsVars"
}
catch {
    Add-HarnessTestResult -Id 'T5-M6' -Name 'verify-repro.ps1 env isolation' -Passed $false -Detail $_.Exception.Message
}

# ---------------------------------------------------------------------------
# T6 (M8): run-live-repros.ps1 -SkipBuild -TargetRef stale-package headSha guard
# ---------------------------------------------------------------------------
try {
    $rlrPath = Join-Path $PSScriptRoot 'run-live-repros.ps1'
    $fnAst = Get-AstFunctionDefinition -ScriptPath $rlrPath -FunctionName 'Test-LiveReproSkipBuildPackageValid'
    if ($null -eq $fnAst) {
        Add-HarnessTestResult -Id 'T6-M8' -Name 'run-live-repros.ps1 -SkipBuild -TargetRef headSha guard' -Passed $false -Detail 'Helper Test-LiveReproSkipBuildPackageValid not found (-SkipBuild -TargetRef silently overlays onto stale HEAD package).'
    }
    else {
        Invoke-Expression $fnAst.Extent.Text
        $tmpDir = Join-Path $env:TEMP ("qa-harness-t6-" + [guid]::NewGuid().ToString('N'))
        New-Item -ItemType Directory -Path $tmpDir -Force | Out-Null
        try {
            $metaPath = Join-Path $tmpDir '.qa-build-meta.json'
            $curHead = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'

            # Case 1: mismatched headSha -> MUST fail
            (@{ headSha = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'; dirtyAppInstall = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMismatch = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            # Case 2: dirtyAppInstall = true (real Build-QaEspoPackage schema) -> MUST fail
            (@{ headSha = $curHead; dirtyAppInstall = $true } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            # Case 3: missing dirtyAppInstall -> MUST fail closed
            (@{ headSha = $curHead } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rMissingDirty = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            # Case 4: isOverlay = true -> MUST fail
            (@{ headSha = $curHead; dirtyAppInstall = $false; isOverlay = $true } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rOverlay = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            # Case 5: empty / null JSON -> MUST fail without unhandled exception
            'null' | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rNull = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            # Case 6: matching clean build -> MUST pass
            (@{ headSha = $curHead; dirtyAppInstall = $false } | ConvertTo-Json) | Set-Content -LiteralPath $metaPath -Encoding UTF8
            $rClean = Test-LiveReproSkipBuildPackageValid -PackageDir $tmpDir -CurrentHeadSha $curHead

            # Case 7: missing meta -> MUST fail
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
# T7 (L4): Tester::buildCleanSnapshotKey() .qa-build-meta.json freshness sensitivity
# ---------------------------------------------------------------------------
try {
    $tmpProbe = Join-Path $env:TEMP ("qa-harness-t7-" + [guid]::NewGuid().ToString('N') + '.php')
    $tmpPkg = Join-Path $env:TEMP ("qa-harness-t7-pkg-" + [guid]::NewGuid().ToString('N'))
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

$failed = @($results | Where-Object { $_.Status -ne 'PASS' })
Write-Host ""
Write-Host ("QA Harness Self-Test Summary: total={0}, passed={1}, failed={2}" -f $results.Count, ($results.Count - $failed.Count), $failed.Count) -ForegroundColor $(if ($failed.Count -eq 0) { 'Green' } else { 'Red' })
if ($failed.Count -gt 0) {
    exit 1
}
exit 0
