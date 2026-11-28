[CmdletBinding()]
param(
    [ValidateSet('all', 'qa-regression', 'unit', 'integration')]
    [string]$Suite = 'all',
    [string]$Filter = '',
    [ValidateRange(1, 20)]
    [int]$Repeat = 1,
    [switch]$SkipInstallSmoke,
    [switch]$UseExistingDb,
    [switch]$SkipBuild,
    [string]$ReportPath = '',
    [string]$DbHost = '127.0.0.1',
    [int]$DbPort = 3307,
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [string]$TestDbName = 'espocrm_qa_test',
    [string]$InstallDbName = 'espocrm_qa_install',
    [int]$HttpPort = 8081,
    [string]$PhpBin = '',
    [string]$ComposerBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'common.ps1')

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults
$runId = Get-Date -Format 'yyyyMMdd-HHmmss'
$runDir = Join-Path $defaults.RunsRoot $runId
New-Item -ItemType Directory -Path $runDir -Force | Out-Null

$consoleLogPath = Join-Path $runDir 'console.log'
$installSmokeJsonPath = Join-Path $runDir 'install-smoke.json'

if ([string]::IsNullOrWhiteSpace($ReportPath)) {
    $ReportPath = Join-Path $repoRoot ("docs\qa-report-" + (Get-Date -Format 'yyyy-MM-dd') + '.md')
}

function Write-QaLog {
    param(
        [string]$Message,
        [string]$Color = 'White'
    )

    $line = "[$(Get-Date -Format 'HH:mm:ss')] $Message"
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
        if ($doc.DocumentElement.LocalName -notin @('testsuites', 'testsuite')) {
            throw "Unexpected JUnit XML root element '<$($doc.DocumentElement.LocalName)>' in '$JunitFile' (expected 'testsuites' or 'testsuite')."
        }

        $selected = $doc.SelectNodes('//testcase')
        $nodes = @()
        if ($null -ne $selected) {
            $nodes = @($selected)
        }
        $passed = 0
        $failed = 0
        $errors = 0
        $skipped = 0
        $parts = [System.Collections.Generic.List[string]]::new()

        foreach ($tc in $nodes) {
            $cls = if ($tc.Attributes['classname']) { [string]$tc.Attributes['classname'].Value } else { '' }
            $name = if ($tc.Attributes['name']) { [string]$tc.Attributes['name'].Value } else { '' }
            if ($null -ne $tc.SelectSingleNode('failure')) {
                $failed++
                $st = 'F'
            }
            elseif ($null -ne $tc.SelectSingleNode('error')) {
                $errors++
                $st = 'E'
            }
            elseif ($null -ne $tc.SelectSingleNode('skipped')) {
                $skipped++
                $st = 'S'
            }
            else {
                $passed++
                $st = 'P'
            }
            $parts.Add("${cls}::${name}=${st}")
        }

        $parts.Sort()
        return [PSCustomObject]@{
            Total             = $nodes.Count
            Passed            = $passed
            Failed            = $failed
            Errors            = $errors
            Skipped           = $skipped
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
            Signature         = 'parse-error'
            ParseError        = $true
            ParseErrorMessage = $_.Exception.Message
        }
    }
}

function Invoke-QaHttpProbe {
    param(
        [string]$Url,
        [int[]]$ExpectedStatusCodes,
        [hashtable]$Headers = @{}
    )

    $handler = $null
    $client = $null
    $req = $null
    $resp = $null
    try {
        $handler = [System.Net.Http.HttpClientHandler]::new()
        $handler.AllowAutoRedirect = $false
        $client = [System.Net.Http.HttpClient]::new($handler)
        $client.Timeout = [TimeSpan]::FromSeconds(15)
        $req = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::Get, $Url)
        foreach ($k in $Headers.Keys) {
            $req.Headers.TryAddWithoutValidation($k, [string]$Headers[$k]) | Out-Null
        }
        $resp = $client.SendAsync($req).GetAwaiter().GetResult()
        $code = [int]$resp.StatusCode
        $body = $resp.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        $ok = $ExpectedStatusCodes -contains $code

        return [PSCustomObject]@{
            url        = $Url
            statusCode = $code
            expected   = ($ExpectedStatusCodes -join '/')
            ok         = $ok
            bodySample = if ($body.Length -gt 300) { $body.Substring(0, 300) } else { $body }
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

$mariaDbHandle = $null
$dbReady = $false
$phpServerProc = $null
$srvStdout = ''
$srvStderr = ''
$artifactDir = ''
$junitFiles = [System.Collections.Generic.List[string]]::new()
$failedLogSnapshots = [System.Collections.Generic.List[string]]::new()
$pipelineFailed = $false
$failureReason = ''
$phpVersion = 'n/a'
$mariaDbVersion = 'n/a'
$toolchain = $null

$integrationConfigPath = Join-Path $repoRoot 'tests\integration\config.php'
$integrationConfigBackup = Join-Path $runDir 'integration-config.backup.php'
$hadPreExistingIntegrationConfig = $false
$managedIntegrationConfig = $false

$envKeysToSave = @(
    'PATH',
    'TEST_DATABASE_PLATFORM',
    'TEST_DATABASE_CHARSET',
    'TEST_DATABASE_HOST',
    'TEST_DATABASE_PORT',
    'TEST_DATABASE_NAME',
    'TEST_DATABASE_USER',
    'TEST_DATABASE_PASSWORD',
    'ESPO_QA_DB_PASSWORD',
    'ESPO_QA_ADMIN_PASSWORD',
    'MYSQL_PWD'
)
$savedEnv = @{}
foreach ($k in $envKeysToSave) {
    $savedEnv[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
}

$commandSummary = "pwsh -File scripts/qa/run-regression.ps1 -Suite $Suite"
if (-not [string]::IsNullOrWhiteSpace($Filter)) { $commandSummary += " -Filter $Filter" }
if ($Repeat -gt 1) { $commandSummary += " -Repeat $Repeat" }
if ($SkipInstallSmoke) { $commandSummary += ' -SkipInstallSmoke' }
if ($UseExistingDb) { $commandSummary += ' -UseExistingDb' }

try {
    Write-QaLog "Starting EspoCRM QA regression pipeline (RunId=$runId, Suite=$Suite, Repeat=$Repeat)" 'Cyan'

    # 1. Environment self-check
    Write-QaLog 'Step 1/7: Running environment self-check (check-env.ps1)...' 'Cyan'
    $toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -ComposerBin $ComposerBin -MariaDbBinDir $MariaDbBinDir

    $checkEnvArgs = @{
        Json          = $true
        DbHost        = $DbHost
        DbPort        = $DbPort
        DbUser        = $DbUser
        DbPassword    = $DbPassword
        HttpPort      = $HttpPort
        PhpBin        = $PhpBin
        ComposerBin   = $ComposerBin
        MariaDbBinDir = $MariaDbBinDir
    }
    if ($UseExistingDb -and $needsDb) {
        $checkEnvArgs['CheckLiveDb'] = $true
    }

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $envJsonRaw = & (Join-Path $PSScriptRoot 'check-env.ps1') @checkEnvArgs
        $envExit = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    $envReport = (@($envJsonRaw) | Out-String) | ConvertFrom-Json
    if ($envReport.php -and $envReport.php.version) {
        $phpVersion = [string]$envReport.php.version
    }

    $blockingFails = @($envReport.checks | Where-Object {
        $_.status -eq 'FAIL' -and ($needsDb -or $_.category -ne 'database')
    })

    if ($blockingFails.Count -gt 0) {
        Write-QaLog "Environment self-check failed ($($blockingFails.Count) blocking issue(s)):" 'Red'
        foreach ($bf in $blockingFails) {
            Write-QaLog "  [FAIL] $($bf.name): $($bf.value) -> $($bf.remediation)" 'Red'
        }
        $pipelineFailed = $true
        $failureReason = 'Environment self-check failed.'
        throw $failureReason
    }

    if ($envExit -ne 0 -and -not $needsDb) {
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
            Write-QaLog "Using existing MariaDB on ${DbHost}:$DbPort." 'Green'
        }
        else {
            $mariaDbHandle = Start-QaMariaDb `
                -Toolchain $toolchain `
                -Port $DbPort `
                -DataDir $defaults.MariaDbDataDir `
                -TmpDir $defaults.MariaDbTmpDir `
                -DbUser $DbUser `
                -DbPassword $DbPassword
            Write-QaLog "Started isolated QA MariaDB (PID=$($mariaDbHandle.Pid), 127.0.0.1:$DbPort, datadir=$($mariaDbHandle.DataDir))." 'Green'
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
        $espoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
        $expectedPackageDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
        if ($SkipBuild -and (Test-Path -LiteralPath $expectedPackageDir -PathType Container)) {
            $packageDir = (Resolve-Path -LiteralPath $expectedPackageDir).Path
            Write-QaLog "Step 4/7: Reusing existing build package at $packageDir (-SkipBuild)." 'Yellow'
        }
        else {
            Write-QaLog "Step 4/7: Assembling clean build/EspoCRM-$espoVersion (pure PowerShell, zero Grunt)..." 'Cyan'
            $packageDir = Build-QaEspoPackage -RepoRoot $repoRoot -Force
            Write-QaLog "Assembled package: $packageDir" 'Green'
        }
    }
    else {
        Write-QaLog 'Step 4/7: Skipping build assembly (unit-only run).' 'DarkGray'
    }

    # 5. Fresh install + HTTP smoke (unless -SkipInstallSmoke)
    if (-not $SkipInstallSmoke) {
        Write-QaLog "Step 5/7: Running fresh install smoke (DB=$InstallDbName, dir=$($defaults.InstallSmokeDir))..." 'Cyan'
        Reset-QaDatabase -Toolchain $toolchain -DatabaseName $InstallDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword

        $smokeDir = $defaults.InstallSmokeDir
        if (Test-Path -LiteralPath $smokeDir) {
            Remove-QaDirectorySafe -Path $smokeDir
        }
        Invoke-QaRobocopy -SourceDir $packageDir -DestinationDir $smokeDir -Mirror

        $smokeAdminUser = 'admin'
        $smokeAdminPass = 'QaAdmin123!'
        $siteUrl = "http://127.0.0.1:$HttpPort"

        $env:ESPO_QA_DB_PASSWORD = $DbPassword
        $env:ESPO_QA_ADMIN_PASSWORD = $smokeAdminPass

        $installScript = Join-Path $PSScriptRoot 'install-app.php'
        $prevNativePref = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $installRaw = @(& $toolchain.PhpBin '-d' 'memory_limit=1024M' $installScript `
                "--target-dir=$smokeDir" `
                "--db-host=$DbHost" `
                "--db-port=$DbPort" `
                "--db-name=$InstallDbName" `
                "--db-user=$DbUser" `
                "--site-url=$siteUrl" `
                "--admin-user=$smokeAdminUser" `
                '--timezone=UTC' 2>&1)
            $installExit = $LASTEXITCODE
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNativePref
        }

        $installStdout = (@($installRaw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $installStderr = (@($installRaw | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $installOutStr = (@($installStdout, $installStderr) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n"
        Add-Content -LiteralPath $consoleLogPath -Value $installOutStr -Encoding UTF8

        $jsonStart = $installStdout.IndexOf('{')
        $jsonEnd = $installStdout.LastIndexOf('}')
        $installJsonText = if ($jsonStart -ge 0 -and $jsonEnd -ge $jsonStart) {
            $installStdout.Substring($jsonStart, $jsonEnd - $jsonStart + 1)
        }
        else {
            $installStdout
        }
        $installResult = $null
        try {
            $installResult = $installJsonText | ConvertFrom-Json
        }
        catch {
            throw "install-app.php produced invalid JSON (exit $installExit): $installOutStr"
        }

        if ($installExit -ne 0 -or -not $installResult.installed -or [string]::IsNullOrWhiteSpace([string]$installResult.adminUserId)) {
            throw "Fresh install smoke failed (exit $installExit): $installOutStr"
        }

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
            $phpServerArgs = @('-d', 'memory_limit=512M', '-S', "127.0.0.1:$HttpPort", '-t', $publicDir, $routerPhp)
            $phpServerProc = Start-Process `
                -FilePath $toolchain.PhpBin `
                -ArgumentList (Format-QaProcessArgumentList -Arguments $phpServerArgs) `
                -PassThru `
                -WindowStyle Hidden `
                -RedirectStandardOutput $srvStdout `
                -RedirectStandardError $srvStderr

            $httpDeadline = [DateTime]::UtcNow.AddSeconds(10)
            while ([DateTime]::UtcNow -lt $httpDeadline) {
                if ($phpServerProc.HasExited) {
                    $errDetail = if (Test-Path -LiteralPath $srvStderr) { Get-Content -LiteralPath $srvStderr -Raw } else { '' }
                    throw "PHP smoke server exited early (code $($phpServerProc.ExitCode)): $errDetail"
                }
                if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 250) {
                    break
                }
                Start-Sleep -Milliseconds 150
            }

            if (-not (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 400)) {
                throw "Timed out waiting for PHP built-in server on 127.0.0.1:$HttpPort."
            }

            $probeRoot = Invoke-QaHttpProbe -Url "$siteUrl/" -ExpectedStatusCodes @(200)
            $httpProbes.Add($probeRoot)
            Write-QaLog "HTTP probe GET / -> $($probeRoot.statusCode) (expected 200)" $(if ($probeRoot.ok) { 'Green' } else { 'Red' })

            $probeApiUnauth = Invoke-QaHttpProbe -Url "$siteUrl/api/v1/App/user" -ExpectedStatusCodes @(401)
            $httpProbes.Add($probeApiUnauth)
            Write-QaLog "HTTP probe GET /api/v1/App/user (unauth) -> $($probeApiUnauth.statusCode) (expected 401)" $(if ($probeApiUnauth.ok) { 'Green' } else { 'Red' })

            $basicToken = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes("${smokeAdminUser}:${smokeAdminPass}"))
            $probeApiAuth = Invoke-QaHttpProbe -Url "$siteUrl/api/v1/App/user" -ExpectedStatusCodes @(200) -Headers @{
                'Authorization'      = "Basic $basicToken"
                'Espo-Authorization' = $basicToken
            }
            $httpProbes.Add($probeApiAuth)
            Write-QaLog "HTTP probe GET /api/v1/App/user (admin auth) -> $($probeApiAuth.statusCode) (expected 200)" $(if ($probeApiAuth.ok) { 'Green' } else { 'Red' })

            $failedProbes = @($httpProbes | Where-Object { -not $_.ok })
            $smokeSummary = [ordered]@{
                installed   = $installResult.installed
                version     = $installResult.version
                adminUserId = $installResult.adminUserId
                elapsedMs   = $installResult.elapsedMs
                siteUrl     = $siteUrl
                httpProbes  = @($httpProbes)
            }
            [System.IO.File]::WriteAllText($installSmokeJsonPath, ($smokeSummary | ConvertTo-Json -Depth 6), [System.Text.UTF8Encoding]::new($false))

            if ($failedProbes.Count -gt 0) {
                $detail = ($failedProbes | ForEach-Object { "$($_.url): got $($_.statusCode), expected $($_.expected)" }) -join '; '
                throw "HTTP smoke probe failed: $detail"
            }
        }
        finally {
            if ($null -ne $phpServerProc -and -not $phpServerProc.HasExited) {
                Stop-Process -Id $phpServerProc.Id -Force -ErrorAction SilentlyContinue
                $phpServerProc.WaitForExit(3000) | Out-Null
                Write-QaLog "Stopped temporary PHP smoke server (PID=$($phpServerProc.Id))." 'DarkGray'
            }
            $phpServerProc = $null
        }
    }
    else {
        Write-QaLog 'Step 5/7: Skipping fresh install & HTTP smoke (-SkipInstallSmoke).' 'DarkGray'
    }

    # 6. Run PHPUnit suites (sequential, with -Repeat determinism verification)
    Write-QaLog "Step 6/7: Executing PHPUnit suite '$Suite' (Repeat=$Repeat)..." 'Cyan'

    $suiteTargets = switch ($Suite) {
        'unit'          { @(@{ Name = 'unit'; Path = 'tests/unit'; NeedsDb = $false }) }
        'qa-regression' { @(@{ Name = 'qa-regression'; Path = 'tests/integration/Espo/QaRegression'; NeedsDb = $true }) }
        'integration'   { @(@{ Name = 'integration'; Path = 'tests/integration'; NeedsDb = $true }) }
        'all'           {
            @(
                @{ Name = 'unit'; Path = 'tests/unit'; NeedsDb = $false },
                @{ Name = 'integration'; Path = 'tests/integration'; NeedsDb = $true }
            )
        }
    }

    foreach ($st in $suiteTargets) {
        $fullSuitePath = Join-Path $repoRoot $st.Path
        if (-not (Test-Path -LiteralPath $fullSuitePath)) {
            throw "Suite target path '$($st.Path)' does not exist yet at '$fullSuitePath'."
        }
    }

    # Back up any pre-existing tests/integration/config.php so Tester.php strictly uses TEST_DATABASE_*
    $needsIntegrationConfigMgmt = (@($suiteTargets | Where-Object { $_.NeedsDb }).Count -gt 0)
    if ($needsIntegrationConfigMgmt) {
        if (Test-Path -LiteralPath $integrationConfigPath -PathType Leaf) {
            Copy-Item -LiteralPath $integrationConfigPath -Destination $integrationConfigBackup -Force
            $hadPreExistingIntegrationConfig = $true
        }
        $managedIntegrationConfig = $true
    }

    # Configure Windows Tester.php POSIX compatibility (see docs/WINDOWS.md)
    $extraPhpArgs = [System.Collections.Generic.List[string]]::new()
    if ($toolchain.PosixTools.Available) {
        if (-not $toolchain.PosixTools.InPath) {
            $env:PATH = "$env:PATH;$($toolchain.PosixTools.Dir)"
            Write-QaLog "Appended Git POSIX tools to PATH for Tester.php ($($toolchain.PosixTools.Dir))." 'DarkGray'
        }
    }
    else {
        $extraPhpArgs.Add('-d')
        $extraPhpArgs.Add('disable_functions=shell_exec')
        Write-QaLog 'POSIX rm/cp not found — using -d disable_functions=shell_exec fallback for Tester.php.' 'Yellow'
    }

    $env:TEST_DATABASE_PLATFORM = 'Mysql'
    $env:TEST_DATABASE_CHARSET = 'utf8mb4'
    $env:TEST_DATABASE_HOST = $DbHost
    $env:TEST_DATABASE_PORT = "$DbPort"
    $env:TEST_DATABASE_NAME = $TestDbName
    $env:TEST_DATABASE_USER = $DbUser
    $env:TEST_DATABASE_PASSWORD = $DbPassword

    $repeatOutcomes = @{}
    foreach ($st in $suiteTargets) {
        $repeatOutcomes[$st.Name] = [System.Collections.Generic.List[object]]::new()
    }

    for ($iter = 1; $iter -le $Repeat; $iter++) {
        foreach ($st in $suiteTargets) {
            $runLabel = if ($Repeat -gt 1) { "$($st.Name)-run$iter" } else { $st.Name }
            $junitPath = Join-Path $runDir "junit-$runLabel.xml"

            if ($st.NeedsDb) {
                Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
                if (Test-Path -LiteralPath $integrationConfigPath -PathType Leaf) {
                    Remove-Item -LiteralPath $integrationConfigPath -Force
                }
                $buildTestDir = Join-Path $repoRoot 'build\test'
                if (Test-Path -LiteralPath $buildTestDir) {
                    Remove-QaDirectorySafe -Path $buildTestDir
                }
            }

            $phpunitArgs = [System.Collections.Generic.List[string]]::new()
            $phpunitArgs.Add('-d')
            $phpunitArgs.Add('memory_limit=1024M')
            foreach ($ea in $extraPhpArgs) {
                $phpunitArgs.Add($ea)
            }
            $phpunitArgs.Add($phpunitBin)
            $phpunitArgs.Add('--configuration')
            $phpunitArgs.Add((Join-Path $repoRoot 'phpunit.xml'))
            $phpunitArgs.Add('--log-junit')
            $phpunitArgs.Add($junitPath)
            if (-not [string]::IsNullOrWhiteSpace($Filter)) {
                $phpunitArgs.Add('--filter')
                $phpunitArgs.Add($Filter)
            }
            $phpunitArgs.Add($st.Path)

            Write-QaLog "Running [$runLabel]: phpunit $($st.Path)$(if ($Filter) { " --filter $Filter" })" 'White'

            $prevNativePref = $PSNativeCommandUseErrorActionPreference
            Push-Location -LiteralPath $repoRoot
            try {
                $PSNativeCommandUseErrorActionPreference = $false
                & $toolchain.PhpBin @phpunitArgs 2>&1 | Tee-Object -FilePath $consoleLogPath -Append
                $puExit = $LASTEXITCODE
            }
            finally {
                Pop-Location
                $PSNativeCommandUseErrorActionPreference = $prevNativePref
            }

            if (Test-Path -LiteralPath $junitPath -PathType Leaf) {
                $junitFiles.Add($junitPath)
            }
            $summary = Get-JunitSummary -JunitFile $junitPath

            $repeatOutcomes[$st.Name].Add([PSCustomObject]@{
                Run        = $iter
                ExitCode   = $puExit
                Total      = $summary.Total
                Passed     = $summary.Passed
                Failed     = $summary.Failed
                Errors     = $summary.Errors
                Skipped    = $summary.Skipped
                Signature  = $summary.Signature
                ParseError = $summary.ParseError
            })

            if ($puExit -ne 0 -or $summary.Total -eq 0 -or $summary.ParseError) {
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
                        $failureReason = "PHPUnit suite '$runLabel' failed (exit $puExit, failed=$($summary.Failed), errors=$($summary.Errors))."
                    }
                    Write-QaLog "Suite [$runLabel] FAILED (exit=$puExit, passed=$($summary.Passed), failed=$($summary.Failed), errors=$($summary.Errors))." 'Red'
                }

                # Preserve failing iteration's EspoCRM logs immediately before any subsequent repeat wipes build/test
                if ($st.NeedsDb) {
                    $iterLogSrc = Join-Path $repoRoot 'build\test\data\logs'
                    if (Test-Path -LiteralPath $iterLogSrc -PathType Container) {
                        $iterLogFiles = @(Get-ChildItem -LiteralPath $iterLogSrc -File -ErrorAction SilentlyContinue)
                        if ($iterLogFiles.Count -gt 0) {
                            $snapDir = Join-Path $runDir "failed-logs-$runLabel"
                            New-Item -ItemType Directory -Path $snapDir -Force | Out-Null
                            foreach ($f in $iterLogFiles) {
                                Copy-Item -LiteralPath $f.FullName -Destination (Join-Path $snapDir $f.Name) -Force
                            }
                            $failedLogSnapshots.Add($snapDir)
                        }
                    }
                }
            }
            else {
                Write-QaLog "Suite [$runLabel] PASSED (total=$($summary.Total), passed=$($summary.Passed), skipped=$($summary.Skipped))." 'Green'
            }
        }
    }

    # Anti-flaky determinism check across repeats
    if ($Repeat -gt 1) {
        foreach ($st in $suiteTargets) {
            $runs = @($repeatOutcomes[$st.Name])
            if ($runs.Count -gt 1) {
                $baselineSig = $runs[0].Signature
                $baselineExit = $runs[0].ExitCode
                $inconsistent = @($runs | Where-Object { $_.Signature -ne $baselineSig -or $_.ExitCode -ne $baselineExit })
                if ($inconsistent.Count -gt 0) {
                    $pipelineFailed = $true
                    $failureReason = "Non-deterministic (flaky) test outcomes detected for suite '$($st.Name)' across $Repeat runs."
                    Write-QaLog $failureReason 'Red'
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
        $failureReason = $_.Exception.Message
    }
    Write-QaLog "Pipeline error: $failureReason" 'Red'
}
finally {
    # Always stop temporary PHP server if still running
    if ($null -ne $phpServerProc -and -not $phpServerProc.HasExited) {
        Stop-Process -Id $phpServerProc.Id -Force -ErrorAction SilentlyContinue
        $phpServerProc.WaitForExit(3000) | Out-Null
    }

    # Capture failure artifacts BEFORE stopping MariaDB (so schema dump succeeds)
    if ($pipelineFailed) {
        try {
            $dumpDbs = [System.Collections.Generic.List[string]]::new()
            if ($needsDb -and $dbReady) {
                $dumpDbs.Add($TestDbName)
                if (-not $SkipInstallSmoke) {
                    $dumpDbs.Add($InstallDbName)
                }
            }
            $extraArtifactFiles = [System.Collections.Generic.List[string]]::new()
            foreach ($srvLog in @($srvStdout, $srvStderr)) {
                if (-not [string]::IsNullOrWhiteSpace($srvLog) -and (Test-Path -LiteralPath $srvLog -PathType Leaf)) {
                    $extraArtifactFiles.Add($srvLog)
                }
            }
            $artifactDir = Save-QaFailureArtifacts `
                -RepoRoot $repoRoot `
                -RunId $runId `
                -JunitFiles @($junitFiles) `
                -ConsoleLogPath $consoleLogPath `
                -MariaDbErrorLog $(if ($mariaDbHandle) { $mariaDbHandle.ErrorLog } else { '' }) `
                -InstallSmokeDir $(if (-not $SkipInstallSmoke) { $defaults.InstallSmokeDir } else { '' }) `
                -Toolchain $toolchain `
                -DbHost $DbHost `
                -DbPort $DbPort `
                -DbUser $DbUser `
                -DbPassword $DbPassword `
                -DumpDatabases @($dumpDbs) `
                -ExtraLogDirs @($failedLogSnapshots) `
                -ExtraFiles @($extraArtifactFiles) `
                -Metadata @{
                    suite         = $Suite
                    filter        = $Filter
                    repeat        = $Repeat
                    failureReason = $failureReason
                }
            Write-QaLog "Failure artifacts preserved at: $artifactDir" 'Yellow'
        }
        catch {
            Write-Host "[WARN] Could not save all failure artifacts: $($_.Exception.Message)" -ForegroundColor Yellow
        }
    }

    # Always stop managed isolated MariaDB
    if ($null -ne $mariaDbHandle) {
        Stop-QaMariaDb -Handle $mariaDbHandle
        Write-QaLog "Stopped isolated QA MariaDB (PID=$($mariaDbHandle.Pid))." 'DarkGray'
    }

    # Restore or remove tests/integration/config.php ONLY if this run managed it
    if ($managedIntegrationConfig) {
        if ($hadPreExistingIntegrationConfig -and (Test-Path -LiteralPath $integrationConfigBackup -PathType Leaf)) {
            Copy-Item -LiteralPath $integrationConfigBackup -Destination $integrationConfigPath -Force
        }
        elseif (Test-Path -LiteralPath $integrationConfigPath -PathType Leaf) {
            Remove-Item -LiteralPath $integrationConfigPath -Force -ErrorAction SilentlyContinue
        }
    }

    # Restore process environment variables
    foreach ($k in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($k, $savedEnv[$k], 'Process')
    }
}

# Step 7: Always generate Markdown report when JUnit outputs or smoke results exist
if ($junitFiles.Count -gt 0 -or (Test-Path -LiteralPath $installSmokeJsonPath -PathType Leaf)) {
    Write-QaLog "Step 7/7: Generating QA report -> $ReportPath" 'Cyan'
    $reportArgs = @{
        JunitFiles     = @($junitFiles)
        OutputPath     = $ReportPath
        Command        = $commandSummary
        PhpVersion     = $phpVersion
        MariaDbVersion = $mariaDbVersion
        ArtifactDir    = $artifactDir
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
    Write-QaLog "QA Regression Pipeline FAILED: $failureReason" 'Red'
    exit 1
}

Write-QaLog 'QA Regression Pipeline PASSED.' 'Green'
exit 0
