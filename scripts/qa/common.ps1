Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-QaRepoRoot {
    return (Resolve-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))).Path
}

function Get-QaDefaults {
    return [PSCustomObject]@{
        HttpHost         = '127.0.0.1'
        HttpPort         = 8081
        DbHost           = '127.0.0.1'
        DbPort           = 3307
        DbUser           = 'root'
        DbPassword       = ''
        TestDbName       = 'espocrm_qa_test'
        InstallDbName    = 'espocrm_qa_install'
        TmpRoot          = 'D:\learn-data\.tmp'
        ToolsRoot        = 'D:\learn-data\tools'
        MariaDbDataDir   = 'D:\learn-data\.tmp\espocrm-qa-mariadb-data'
        MariaDbTmpDir    = 'D:\learn-data\.tmp\espocrm-qa-mariadb-tmp'
        ArtifactsRoot    = 'D:\learn-data\.tmp\espocrm-qa-artifacts'
        InstallSmokeDir  = 'D:\learn-data\.tmp\espocrm-qa-install-smoke'
        RunsRoot         = 'D:\learn-data\.tmp\espocrm-qa-runs'
        ComposerCacheDir = 'D:\learn-data\.cache\composer'
        ComposerHomeDir  = 'D:\learn-data\.cache\composer-home'
    }
}

function Get-QaEspoVersion {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot)
    )

    $packageJsonPath = Join-Path $RepoRoot 'package.json'
    if (-not (Test-Path -LiteralPath $packageJsonPath)) {
        throw "package.json not found at '$packageJsonPath'."
    }

    $pkg = Get-Content -LiteralPath $packageJsonPath -Raw -Encoding UTF8 | ConvertFrom-Json
    if ([string]::IsNullOrWhiteSpace($pkg.version)) {
        throw "Could not determine EspoCRM version from '$packageJsonPath'."
    }

    return [string]$pkg.version
}

function Get-QaDevEnvDocPaths {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot)
    )

    $result = @{
        PhpCandidates      = [System.Collections.Generic.List[string]]::new()
        ComposerCandidates = [System.Collections.Generic.List[string]]::new()
        MariaDbCandidates  = [System.Collections.Generic.List[string]]::new()
    }

    $devEnvPath = Join-Path $RepoRoot 'docs\DEV_ENV.md'
    if (-not (Test-Path -LiteralPath $devEnvPath)) {
        return $result
    }

    $content = Get-Content -LiteralPath $devEnvPath -Raw -Encoding UTF8
    $pathMatches = [regex]::Matches($content, '[A-Za-z]:\\[^`"\s''<>|*?\r\n]+')

    foreach ($m in $pathMatches) {
        $candidate = $m.Value.TrimEnd('.', ',', ';', ')', ']', ':')
        if ([string]::IsNullOrWhiteSpace($candidate)) {
            continue
        }

        if ($candidate -match '(?i)(^|\\)php\.exe$') {
            if (-not $result.PhpCandidates.Contains($candidate)) {
                $result.PhpCandidates.Add($candidate)
            }
        }
        elseif ($candidate -match '(?i)(^|\\)composer\.(phar|bat|exe|cmd)$') {
            if (-not $result.ComposerCandidates.Contains($candidate)) {
                $result.ComposerCandidates.Add($candidate)
            }
        }
        elseif ($candidate -match '(?i)(^|\\)(mariadbd|mysqld|mariadb|mysql)\.exe$') {
            $dir = Split-Path -Parent $candidate
            if (-not $result.MariaDbCandidates.Contains($dir)) {
                $result.MariaDbCandidates.Add($dir)
            }
        }
        elseif ($candidate -match '(?i)mariadb|mysql') {
            if (-not $result.MariaDbCandidates.Contains($candidate)) {
                $result.MariaDbCandidates.Add($candidate)
            }
        }
        elseif ($candidate -match '(?i)\\php(\\|$)') {
            $exe = Join-Path $candidate 'php.exe'
            if (-not $result.PhpCandidates.Contains($exe)) {
                $result.PhpCandidates.Add($exe)
            }
        }
        elseif ($candidate -match '(?i)\\composer(\\|$)') {
            foreach ($name in @('composer.phar', 'composer.bat', 'composer.exe')) {
                $exe = Join-Path $candidate $name
                if (-not $result.ComposerCandidates.Contains($exe)) {
                    $result.ComposerCandidates.Add($exe)
                }
            }
        }
    }

    return $result
}

function Find-QaExecutableInDir {
    param(
        [string]$BaseDir,
        [string[]]$FileNames
    )

    if ([string]::IsNullOrWhiteSpace($BaseDir) -or -not (Test-Path -LiteralPath $BaseDir)) {
        return $null
    }

    if (Test-Path -LiteralPath $BaseDir -PathType Leaf) {
        $leafName = Split-Path -Leaf $BaseDir
        foreach ($name in $FileNames) {
            if ($leafName -ieq $name) {
                return (Resolve-Path -LiteralPath $BaseDir).Path
            }
        }
        $BaseDir = Split-Path -Parent $BaseDir
    }

    $searchDirs = [System.Collections.Generic.List[string]]::new()
    $searchDirs.Add($BaseDir)
    $binSub = Join-Path $BaseDir 'bin'
    if (Test-Path -LiteralPath $binSub -PathType Container) {
        $searchDirs.Add($binSub)
    }

    $children = @(Get-ChildItem -LiteralPath $BaseDir -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending)
    foreach ($child in $children) {
        $searchDirs.Add($child.FullName)
        $childBin = Join-Path $child.FullName 'bin'
        if (Test-Path -LiteralPath $childBin -PathType Container) {
            $searchDirs.Add($childBin)
        }
    }

    foreach ($dir in $searchDirs) {
        foreach ($name in $FileNames) {
            $full = Join-Path $dir $name
            if (Test-Path -LiteralPath $full -PathType Leaf) {
                return (Resolve-Path -LiteralPath $full).Path
            }
        }
    }

    return $null
}

function Resolve-QaSingleTool {
    param(
        [string]$ExplicitPath,
        [string]$EnvPath,
        [string[]]$DocCandidates,
        [string[]]$ToolsDirs,
        [string[]]$FileNames,
        [string[]]$PathCommands
    )

    if (-not [string]::IsNullOrWhiteSpace($ExplicitPath)) {
        if (Test-Path -LiteralPath $ExplicitPath -PathType Leaf) {
            return [PSCustomObject]@{ Path = (Resolve-Path -LiteralPath $ExplicitPath).Path; Source = 'CLI parameter' }
        }
        $found = Find-QaExecutableInDir -BaseDir $ExplicitPath -FileNames $FileNames
        if ($found) {
            return [PSCustomObject]@{ Path = $found; Source = 'CLI parameter' }
        }
        return [PSCustomObject]@{ Path = $null; Source = "CLI parameter (not found: $ExplicitPath)" }
    }

    if (-not [string]::IsNullOrWhiteSpace($EnvPath)) {
        if (Test-Path -LiteralPath $EnvPath -PathType Leaf) {
            return [PSCustomObject]@{ Path = (Resolve-Path -LiteralPath $EnvPath).Path; Source = 'Environment variable' }
        }
        $found = Find-QaExecutableInDir -BaseDir $EnvPath -FileNames $FileNames
        if ($found) {
            return [PSCustomObject]@{ Path = $found; Source = 'Environment variable' }
        }
        return [PSCustomObject]@{ Path = $null; Source = "Environment variable (not found: $EnvPath)" }
    }

    foreach ($cand in @($DocCandidates)) {
        if ([string]::IsNullOrWhiteSpace($cand)) { continue }
        if (Test-Path -LiteralPath $cand -PathType Leaf) {
            return [PSCustomObject]@{ Path = (Resolve-Path -LiteralPath $cand).Path; Source = 'docs/DEV_ENV.md' }
        }
        $found = Find-QaExecutableInDir -BaseDir $cand -FileNames $FileNames
        if ($found) {
            return [PSCustomObject]@{ Path = $found; Source = 'docs/DEV_ENV.md' }
        }
    }

    foreach ($dir in @($ToolsDirs)) {
        $found = Find-QaExecutableInDir -BaseDir $dir -FileNames $FileNames
        if ($found) {
            return [PSCustomObject]@{ Path = $found; Source = $dir }
        }
    }

    foreach ($cmdName in @($PathCommands)) {
        $cmd = Get-Command -Name $cmdName -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($cmd -and (Test-Path -LiteralPath $cmd.Source -PathType Leaf)) {
            return [PSCustomObject]@{ Path = $cmd.Source; Source = 'PATH' }
        }
    }

    return [PSCustomObject]@{ Path = $null; Source = 'Not found' }
}

function Resolve-QaGitUsrBin {
    $rmCmd = Get-Command -Name 'rm' -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    $cpCmd = Get-Command -Name 'cp' -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($rmCmd -and $cpCmd) {
        return [PSCustomObject]@{
            Available = $true
            InPath    = $true
            Dir       = Split-Path -Parent $rmCmd.Source
        }
    }

    $candidates = [System.Collections.Generic.List[string]]::new()
    $gitCmd = Get-Command -Name 'git' -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($gitCmd) {
        $gitRoot = Split-Path -Parent (Split-Path -Parent $gitCmd.Source)
        $candidates.Add((Join-Path $gitRoot 'usr\bin'))
    }
    $candidates.Add('C:\Program Files\Git\usr\bin')
    $candidates.Add('C:\Program Files (x86)\Git\usr\bin')

    foreach ($dir in $candidates) {
        if ((Test-Path -LiteralPath (Join-Path $dir 'rm.exe') -PathType Leaf) -and
            (Test-Path -LiteralPath (Join-Path $dir 'cp.exe') -PathType Leaf)) {
            return [PSCustomObject]@{
                Available = $true
                InPath    = $false
                Dir       = (Resolve-Path -LiteralPath $dir).Path
            }
        }
    }

    return [PSCustomObject]@{
        Available = $false
        InPath    = $false
        Dir       = $null
    }
}

function Resolve-QaToolchain {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot),
        [string]$PhpBin = '',
        [string]$ComposerBin = '',
        [string]$MariaDbBinDir = ''
    )

    $defaults = Get-QaDefaults
    $docPaths = Get-QaDevEnvDocPaths -RepoRoot $RepoRoot

    $phpToolsDir = Join-Path $defaults.ToolsRoot 'php'
    $composerToolsDir = Join-Path $defaults.ToolsRoot 'composer'
    $mariaToolsDir = Join-Path $defaults.ToolsRoot 'mariadb'
    $mysqlToolsDir = Join-Path $defaults.ToolsRoot 'mysql'

    $phpRes = Resolve-QaSingleTool `
        -ExplicitPath $PhpBin `
        -EnvPath ([string]$env:ESPO_PHP_BIN) `
        -DocCandidates @($docPaths.PhpCandidates) `
        -ToolsDirs @($phpToolsDir) `
        -FileNames @('php.exe') `
        -PathCommands @('php')

    $composerRes = Resolve-QaSingleTool `
        -ExplicitPath $ComposerBin `
        -EnvPath ([string]$env:ESPO_COMPOSER_BIN) `
        -DocCandidates @($docPaths.ComposerCandidates) `
        -ToolsDirs @($composerToolsDir, $phpToolsDir) `
        -FileNames @('composer.phar', 'composer.bat', 'composer.exe', 'composer.cmd') `
        -PathCommands @('composer', 'composer.bat', 'composer.phar')

    $daemonRes = Resolve-QaSingleTool `
        -ExplicitPath $MariaDbBinDir `
        -EnvPath ([string]$env:ESPO_MARIADB_BIN_DIR) `
        -DocCandidates @($docPaths.MariaDbCandidates) `
        -ToolsDirs @($mariaToolsDir, $mysqlToolsDir) `
        -FileNames @('mariadbd.exe', 'mysqld.exe') `
        -PathCommands @('mariadbd', 'mysqld')

    $resolvedMariaBinDir = $null
    if ($daemonRes.Path) {
        $resolvedMariaBinDir = Split-Path -Parent $daemonRes.Path
    }
    elseif (-not [string]::IsNullOrWhiteSpace($MariaDbBinDir) -and (Test-Path -LiteralPath $MariaDbBinDir -PathType Container)) {
        $resolvedMariaBinDir = (Resolve-Path -LiteralPath $MariaDbBinDir).Path
    }

    $mariaSearchBase = if ($resolvedMariaBinDir) { $resolvedMariaBinDir } else { $MariaDbBinDir }

    $clientRes = Resolve-QaSingleTool `
        -ExplicitPath $mariaSearchBase `
        -EnvPath ([string]$env:ESPO_MARIADB_BIN_DIR) `
        -DocCandidates @($docPaths.MariaDbCandidates) `
        -ToolsDirs @($mariaToolsDir, $mysqlToolsDir) `
        -FileNames @('mariadb.exe', 'mysql.exe') `
        -PathCommands @('mariadb', 'mysql')

    if (-not $resolvedMariaBinDir -and $clientRes.Path) {
        $resolvedMariaBinDir = Split-Path -Parent $clientRes.Path
    }

    $installDbRes = Resolve-QaSingleTool `
        -ExplicitPath $mariaSearchBase `
        -EnvPath ([string]$env:ESPO_MARIADB_BIN_DIR) `
        -DocCandidates @($docPaths.MariaDbCandidates) `
        -ToolsDirs @($mariaToolsDir, $mysqlToolsDir) `
        -FileNames @('mariadb-install-db.exe', 'mysql_install_db.exe') `
        -PathCommands @('mariadb-install-db', 'mysql_install_db')

    $dumpRes = Resolve-QaSingleTool `
        -ExplicitPath $mariaSearchBase `
        -EnvPath ([string]$env:ESPO_MARIADB_BIN_DIR) `
        -DocCandidates @($docPaths.MariaDbCandidates) `
        -ToolsDirs @($mariaToolsDir, $mysqlToolsDir) `
        -FileNames @('mariadb-dump.exe', 'mysqldump.exe') `
        -PathCommands @('mariadb-dump', 'mysqldump')

    $adminRes = Resolve-QaSingleTool `
        -ExplicitPath $mariaSearchBase `
        -EnvPath ([string]$env:ESPO_MARIADB_BIN_DIR) `
        -DocCandidates @($docPaths.MariaDbCandidates) `
        -ToolsDirs @($mariaToolsDir, $mysqlToolsDir) `
        -FileNames @('mariadb-admin.exe', 'mysqladmin.exe') `
        -PathCommands @('mariadb-admin', 'mysqladmin')

    $gitUsrBin = Resolve-QaGitUsrBin

    return [PSCustomObject]@{
        PhpBin            = $phpRes.Path
        PhpSource         = $phpRes.Source
        ComposerBin       = $composerRes.Path
        ComposerSource    = $composerRes.Source
        MariaDbBinDir     = $resolvedMariaBinDir
        MariaDbDaemon     = $daemonRes.Path
        MariaDbSource     = $daemonRes.Source
        MariaDbClient     = $clientRes.Path
        MariaDbInstallDb  = $installDbRes.Path
        MariaDbDump       = $dumpRes.Path
        MariaDbAdmin      = $adminRes.Path
        PosixTools        = $gitUsrBin
    }
}

function Invoke-QaComposer {
    param(
        [Parameter(Mandatory = $true)]$Toolchain,
        [Parameter(Mandatory = $true)][string[]]$Arguments,
        [string]$WorkingDirectory = (Get-QaRepoRoot)
    )

    if (-not $Toolchain.ComposerBin) {
        throw 'Composer executable not found. Run scripts/qa/check-env.ps1 for remediation instructions.'
    }

    $defaults = Get-QaDefaults
    New-Item -ItemType Directory -Path $defaults.ComposerCacheDir -Force | Out-Null
    New-Item -ItemType Directory -Path $defaults.ComposerHomeDir -Force | Out-Null

    $prevCache = $env:COMPOSER_CACHE_DIR
    $prevHome = $env:COMPOSER_HOME
    $prevPath = $env:PATH
    $prevNativePref = $PSNativeCommandUseErrorActionPreference

    try {
        $env:COMPOSER_CACHE_DIR = $defaults.ComposerCacheDir
        $env:COMPOSER_HOME = $defaults.ComposerHomeDir
        if ($Toolchain.PhpBin) {
            $phpDir = Split-Path -Parent $Toolchain.PhpBin
            $env:PATH = "$phpDir;$env:PATH"
        }
        $PSNativeCommandUseErrorActionPreference = $false

        Push-Location -LiteralPath $WorkingDirectory
        try {
            if ($Toolchain.ComposerBin -match '(?i)\.phar$') {
                if (-not $Toolchain.PhpBin) {
                    throw 'PHP executable is required to run composer.phar.'
                }
                & $Toolchain.PhpBin '-d' 'memory_limit=1024M' $Toolchain.ComposerBin @Arguments
            }
            else {
                & $Toolchain.ComposerBin @Arguments
            }
            $exitCode = $LASTEXITCODE
        }
        finally {
            Pop-Location
        }

        if ($exitCode -ne 0) {
            throw "Composer failed with exit code $exitCode (args: $($Arguments -join ' '))."
        }
    }
    finally {
        $env:COMPOSER_CACHE_DIR = $prevCache
        $env:COMPOSER_HOME = $prevHome
        $env:PATH = $prevPath
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
}

function Test-TcpPortOpen {
    param(
        [string]$HostName = '127.0.0.1',
        [Parameter(Mandatory = $true)][int]$Port,
        [int]$TimeoutMs = 500
    )

    $client = [System.Net.Sockets.TcpClient]::new()
    try {
        $async = $client.ConnectAsync($HostName, $Port)
        $connected = $async.Wait($TimeoutMs)
        return ($connected -and $client.Connected)
    }
    catch {
        return $false
    }
    finally {
        $client.Dispose()
    }
}

function Get-QaMariaDbSslArgs {
    param(
        [string]$ExecutablePath
    )

    if (-not [string]::IsNullOrWhiteSpace($ExecutablePath)) {
        $leaf = Split-Path -Leaf $ExecutablePath
        if ($leaf -match '(?i)^mariadb') {
            return @('--skip-ssl')
        }
    }
    return @()
}

function Invoke-QaSql {
    param(
        [Parameter(Mandatory = $true)]$Toolchain,
        [Parameter(Mandatory = $true)][string]$Sql,
        [string]$DbHost = '127.0.0.1',
        [int]$DbPort = 3307,
        [string]$DbUser = 'root',
        [string]$DbPassword = '',
        [string]$Database = '',
        [switch]$Raw
    )

    if (-not $Toolchain.MariaDbClient) {
        throw 'MariaDB/MySQL client executable (mariadb.exe / mysql.exe) not found.'
    }

    $argList = [System.Collections.Generic.List[string]]::new()
    $argList.Add('--no-defaults')
    $argList.Add('--protocol=TCP')
    $argList.Add("--host=$DbHost")
    $argList.Add("--port=$DbPort")
    $argList.Add("--user=$DbUser")
    foreach ($sslArg in @(Get-QaMariaDbSslArgs -ExecutablePath $Toolchain.MariaDbClient)) {
        $argList.Add($sslArg)
    }
    $argList.Add('--default-character-set=utf8mb4')
    $argList.Add('--batch')
    if ($Raw) {
        $argList.Add('--skip-column-names')
    }
    if (-not [string]::IsNullOrWhiteSpace($Database)) {
        $argList.Add("--database=$Database")
    }
    $argList.Add("--execute=$Sql")

    $prevPwd = $env:MYSQL_PWD
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        if (-not [string]::IsNullOrEmpty($DbPassword)) {
            $env:MYSQL_PWD = $DbPassword
        }
        else {
            Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
        }
        $PSNativeCommandUseErrorActionPreference = $false

        $rawOutput = @(& $Toolchain.MariaDbClient @argList 2>&1)
        $exitCode = $LASTEXITCODE
    }
    finally {
        if ($null -eq $prevPwd) {
            Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
        }
        else {
            $env:MYSQL_PWD = $prevPwd
        }
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    $stdoutLines = @($rawOutput | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() })
    $stderrLines = @($rawOutput | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() })

    if ($exitCode -ne 0) {
        $msg = ((@($stderrLines) + @($stdoutLines)) -join "`n").Trim()
        throw "SQL execution failed (exit $exitCode) against ${DbHost}:${DbPort}: $msg"
    }

    return $stdoutLines
}

function Reset-QaDatabase {
    param(
        [Parameter(Mandatory = $true)]$Toolchain,
        [Parameter(Mandatory = $true)][string]$DatabaseName,
        [string]$DbHost = '127.0.0.1',
        [int]$DbPort = 3307,
        [string]$DbUser = 'root',
        [string]$DbPassword = ''
    )

    if ($DatabaseName -notmatch '^[A-Za-z0-9_]+$') {
        throw "Unsafe database name '$DatabaseName'. Only [A-Za-z0-9_] characters are allowed."
    }

    $sql = "DROP DATABASE IF EXISTS ``$DatabaseName``; CREATE DATABASE ``$DatabaseName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    Invoke-QaSql -Toolchain $Toolchain -Sql $sql -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw | Out-Null
}

function Format-QaProcessArgument {
    param(
        [Parameter(Mandatory = $true, Position = 0)]
        [AllowEmptyString()]
        [string]$Argument
    )

    if ($Argument.Length -eq 0) {
        return '""'
    }

    if ($Argument -notmatch '[\s"]') {
        return $Argument
    }

    # Windows CreateProcess / CommandLineToArgvW quoting rules:
    # - Double any backslashes immediately preceding a double-quote and escape the quote.
    # - Double any trailing backslashes immediately preceding the closing double-quote (\z avoids matching before trailing \n).
    $escaped = [regex]::Replace($Argument, '(\\*)"', '$1$1\"')
    $escaped = [regex]::Replace($escaped, '(\\+)\z', '$1$1')
    return '"{0}"' -f $escaped
}

function Format-QaProcessArgumentList {
    param(
        [Parameter(Mandatory = $true, Position = 0)]
        [AllowEmptyCollection()]
        [AllowEmptyString()]
        [string[]]$Arguments
    )

    if ($null -eq $Arguments -or $Arguments.Count -eq 0) {
        return ''
    }

    return (@($Arguments | ForEach-Object { Format-QaProcessArgument -Argument $_ }) -join ' ')
}

function Start-QaMariaDb {
    param(
        [Parameter(Mandatory = $true)]$Toolchain,
        [int]$Port = 3307,
        [string]$DataDir = (Get-QaDefaults).MariaDbDataDir,
        [string]$TmpDir = (Get-QaDefaults).MariaDbTmpDir,
        [string]$DbUser = 'root',
        [string]$DbPassword = '',
        [int]$StartupTimeoutSeconds = 30
    )

    if (-not $Toolchain.MariaDbDaemon) {
        throw 'MariaDB/MySQL daemon (mariadbd.exe / mysqld.exe) not found. Run scripts/qa/check-env.ps1 for details.'
    }
    if (-not $Toolchain.MariaDbClient) {
        throw 'MariaDB/MySQL client (mariadb.exe / mysql.exe) not found. Run scripts/qa/check-env.ps1 for details.'
    }

    if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $Port -TimeoutMs 500) {
        throw "Port 127.0.0.1:$Port is already in use. Stop the existing process or pass -UseExistingDb."
    }

    $defaults = Get-QaDefaults
    New-Item -ItemType Directory -Path $defaults.TmpRoot -Force | Out-Null
    New-Item -ItemType Directory -Path $TmpDir -Force | Out-Null

    $binDir = Split-Path -Parent $Toolchain.MariaDbDaemon
    $baseDir = if ((Split-Path -Leaf $binDir) -ieq 'bin') { Split-Path -Parent $binDir } else { $binDir }

    $mysqlSystemDir = Join-Path $DataDir 'mysql'
    if (-not (Test-Path -LiteralPath $mysqlSystemDir -PathType Container)) {
        if (Test-Path -LiteralPath $DataDir) {
            Remove-QaDirectorySafe -Path $DataDir
        }

        $initLog = Join-Path $defaults.TmpRoot 'espocrm-qa-mariadb-init.log'
        $prevNativePref = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            if ($Toolchain.MariaDbInstallDb) {
                $initArgs = @("--datadir=$DataDir")
                $initOut = & $Toolchain.MariaDbInstallDb @initArgs 2>&1
                $initCode = $LASTEXITCODE
            }
            else {
                New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
                $initArgs = @('--no-defaults', '--initialize-insecure', "--datadir=$DataDir")
                if (Test-Path -LiteralPath (Join-Path $baseDir 'share')) {
                    $initArgs += "--basedir=$baseDir"
                }
                $initOut = & $Toolchain.MariaDbDaemon @initArgs 2>&1
                $initCode = $LASTEXITCODE
            }
            (@($initOut) | Out-String) | Set-Content -LiteralPath $initLog -Encoding UTF8
            if ($initCode -ne 0) {
                $tail = (Get-Content -LiteralPath $initLog -Tail 30 -ErrorAction SilentlyContinue) -join "`n"
                throw "Failed to initialize MariaDB datadir '$DataDir' (exit $initCode). See $initLog`n$tail"
            }
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNativePref
        }
    }

    $errorLog = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$Port-error.log"
    $stdoutLog = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$Port-stdout.log"
    $stderrLog = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$Port-stderr.log"
    $pidFile = Join-Path $DataDir 'qa-mariadb.pid'
    $defaultsFile = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$Port.ini"

    Remove-Item -LiteralPath $errorLog, $stdoutLog, $stderrLog, $pidFile -Force -ErrorAction SilentlyContinue

    $toIniPath = {
        param([string]$PathValue)
        return $PathValue.Replace('\', '/')
    }

    $startAttempt = {
        param([bool]$IncludeTimezoneFlag)

        # Write a dedicated per-port defaults-file so 3307 can never inherit 3306's my.ini.
        $iniLines = [System.Collections.Generic.List[string]]::new()
        $iniLines.Add('[mysqld]')
        if (Test-Path -LiteralPath (Join-Path $baseDir 'share')) {
            $iniLines.Add("basedir=$(& $toIniPath $baseDir)")
        }
        $iniLines.Add("datadir=$(& $toIniPath $DataDir)")
        $iniLines.Add("tmpdir=$(& $toIniPath $TmpDir)")
        $iniLines.Add('bind-address=127.0.0.1')
        $iniLines.Add("port=$Port")
        $iniLines.Add('character-set-server=utf8mb4')
        $iniLines.Add('collation-server=utf8mb4_unicode_ci')
        if ($IncludeTimezoneFlag) {
            $iniLines.Add('default-time-zone=+00:00')
        }
        $iniLines.Add('max-allowed-packet=64M')
        $iniLines.Add("log-error=$(& $toIniPath $errorLog)")
        $iniLines.Add("pid-file=$(& $toIniPath $pidFile)")
        [System.IO.File]::WriteAllText($defaultsFile, (($iniLines -join "`r`n") + "`r`n"), [System.Text.UTF8Encoding]::new($false))

        # MariaDB requires --defaults-file to be the very first argument.
        $daemonArgs = [System.Collections.Generic.List[string]]::new()
        $daemonArgs.Add("--defaults-file=$defaultsFile")

        return Start-Process `
            -FilePath $Toolchain.MariaDbDaemon `
            -ArgumentList (Format-QaProcessArgumentList -Arguments $daemonArgs) `
            -PassThru `
            -WindowStyle Hidden `
            -RedirectStandardOutput $stdoutLog `
            -RedirectStandardError $stderrLog
    }

    $proc = & $startAttempt $true
    $retriedWithoutTz = $false
    $lastPingError = ''
    $deadline = [DateTime]::UtcNow.AddSeconds($StartupTimeoutSeconds)

    while ([DateTime]::UtcNow -lt $deadline) {
        if ($proc.HasExited) {
            $errText = ''
            if (Test-Path -LiteralPath $errorLog) {
                $errText = (Get-Content -LiteralPath $errorLog -Raw -ErrorAction SilentlyContinue)
            }
            if (-not $retriedWithoutTz -and $errText -match 'time.zone') {
                $retriedWithoutTz = $true
                $proc = & $startAttempt $false
                Start-Sleep -Milliseconds 300
                continue
            }
            $stderrText = if (Test-Path -LiteralPath $stderrLog) { Get-Content -LiteralPath $stderrLog -Raw -ErrorAction SilentlyContinue } else { '' }
            throw "MariaDB exited prematurely with code $($proc.ExitCode).`nError log ($errorLog):`n$errText`nStderr:`n$stderrText"
        }

        if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $Port -TimeoutMs 300) {
            try {
                $ping = Invoke-QaSql -Toolchain $Toolchain -Sql 'SELECT 1;' -DbHost '127.0.0.1' -DbPort $Port -DbUser $DbUser -DbPassword $DbPassword -Raw
                $pingText = (@($ping) -join '').Trim()
                if ($pingText -eq '1') {
                    return [PSCustomObject]@{
                        Process    = $proc
                        Pid        = $proc.Id
                        Host       = '127.0.0.1'
                        Port       = $Port
                        DataDir      = $DataDir
                        DefaultsFile = $defaultsFile
                        ErrorLog     = $errorLog
                        DbUser     = $DbUser
                        DbPassword = $DbPassword
                        Toolchain  = $Toolchain
                        Managed    = $true
                    }
                }
                $lastPingError = "Unexpected SELECT 1 response: '$pingText'"
            }
            catch {
                # Server socket is open but still finishing startup.
                $lastPingError = $_.Exception.Message
            }
        }

        Start-Sleep -Milliseconds 250
    }

    $handle = [PSCustomObject]@{
        Process    = $proc
        Pid        = $proc.Id
        Host       = '127.0.0.1'
        Port       = $Port
        DataDir    = $DataDir
        ErrorLog   = $errorLog
        DbUser     = $DbUser
        DbPassword = $DbPassword
        Toolchain  = $Toolchain
        Managed    = $true
    }
    Stop-QaMariaDb -Handle $handle

    $logTail = if (Test-Path -LiteralPath $errorLog) { (Get-Content -LiteralPath $errorLog -Tail 40 -ErrorAction SilentlyContinue) -join "`n" } else { '(no error log)' }
    $pingDiag = if (-not [string]::IsNullOrWhiteSpace($lastPingError)) { "`nLast SQL ping error: $lastPingError" } else { '' }
    throw "Timed out after ${StartupTimeoutSeconds}s waiting for MariaDB on 127.0.0.1:$Port.$pingDiag`n$logTail"
}

function Stop-QaMariaDb {
    param(
        $Handle
    )

    if ($null -eq $Handle) {
        return
    }
    if ($Handle.PSObject.Properties['Managed'] -and -not $Handle.Managed) {
        return
    }

    $proc = $Handle.Process
    if ($null -ne $proc -and -not $proc.HasExited) {
        # Try graceful shutdown first so InnoDB flushes cleanly.
        try {
            if ($Handle.Toolchain -and $Handle.Toolchain.MariaDbAdmin) {
                $prevPwd = $env:MYSQL_PWD
                $prevNativePref = $PSNativeCommandUseErrorActionPreference
                try {
                    if (-not [string]::IsNullOrEmpty($Handle.DbPassword)) {
                        $env:MYSQL_PWD = $Handle.DbPassword
                    }
                    else {
                        Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
                    }
                    $PSNativeCommandUseErrorActionPreference = $false
                    $adminArgs = [System.Collections.Generic.List[string]]::new()
                    $adminArgs.Add('--no-defaults')
                    $adminArgs.Add('--protocol=TCP')
                    $adminArgs.Add("--host=$($Handle.Host)")
                    $adminArgs.Add("--port=$($Handle.Port)")
                    $adminArgs.Add("--user=$($Handle.DbUser)")
                    foreach ($sslArg in @(Get-QaMariaDbSslArgs -ExecutablePath $Handle.Toolchain.MariaDbAdmin)) {
                        $adminArgs.Add($sslArg)
                    }
                    $adminArgs.Add('shutdown')
                    & $Handle.Toolchain.MariaDbAdmin @adminArgs 2>$null | Out-Null
                }
                finally {
                    if ($null -eq $prevPwd) {
                        Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
                    }
                    else {
                        $env:MYSQL_PWD = $prevPwd
                    }
                    $PSNativeCommandUseErrorActionPreference = $prevNativePref
                }
            }
            elseif ($Handle.Toolchain -and $Handle.Toolchain.MariaDbClient) {
                Invoke-QaSql -Toolchain $Handle.Toolchain -Sql 'SHUTDOWN;' -DbHost $Handle.Host -DbPort $Handle.Port -DbUser $Handle.DbUser -DbPassword $Handle.DbPassword -Raw 2>$null | Out-Null
            }
        }
        catch {
            # Fall back to process kill below.
        }

        if (-not $proc.WaitForExit(5000)) {
            try {
                Stop-Process -Id $Handle.Pid -Force -ErrorAction SilentlyContinue
                $proc.WaitForExit(5000) | Out-Null
            }
            catch {
                # Best effort cleanup.
            }
        }
    }
}

function Invoke-QaRobocopy {
    param(
        [Parameter(Mandatory = $true)][string]$SourceDir,
        [Parameter(Mandatory = $true)][string]$DestinationDir,
        [switch]$Mirror,
        [string[]]$ExcludeDirs = @('.git')
    )

    New-Item -ItemType Directory -Path $DestinationDir -Force | Out-Null

    $robocopyArgs = [System.Collections.Generic.List[string]]::new()
    $robocopyArgs.Add($SourceDir)
    $robocopyArgs.Add($DestinationDir)
    if ($Mirror) {
        $robocopyArgs.Add('/MIR')
    }
    else {
        $robocopyArgs.Add('/E')
    }
    $robocopyArgs.Add('/NFL')
    $robocopyArgs.Add('/NDL')
    $robocopyArgs.Add('/NJH')
    $robocopyArgs.Add('/NJS')
    $robocopyArgs.Add('/NP')
    $robocopyArgs.Add('/MT:8')
    $robocopyArgs.Add('/R:2')
    $robocopyArgs.Add('/W:1')

    if (@($ExcludeDirs).Count -gt 0) {
        $robocopyArgs.Add('/XD')
        foreach ($d in $ExcludeDirs) {
            $robocopyArgs.Add($d)
        }
    }

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $out = & robocopy.exe @robocopyArgs 2>&1
        $code = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    if ($code -ge 8) {
        $detail = (@($out) | Out-String).Trim()
        throw "robocopy failed (exit $code) from '$SourceDir' to '$DestinationDir': $detail"
    }
}

function Remove-QaDirectorySafe {
    param(
        [Parameter(Mandatory = $true)][string]$Path
    )

    if (-not (Test-Path -LiteralPath $Path)) {
        return
    }

    for ($attempt = 1; $attempt -le 4; $attempt++) {
        if (-not (Test-Path -LiteralPath $Path)) {
            return
        }
        try {
            [System.IO.Directory]::Delete($Path, $true)
            return
        }
        catch [System.IO.DirectoryNotFoundException] {
            return
        }
        catch {
            Start-Sleep -Milliseconds (250 * $attempt)
        }
    }

    if (Test-Path -LiteralPath $Path) {
        Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
    }
    if (Test-Path -LiteralPath $Path) {
        throw "Failed to remove directory '$Path' after retries (files may be locked by another process)."
    }
}

function Move-QaDirectorySafe {
    param(
        [Parameter(Mandatory = $true)][string]$SourceDir,
        [Parameter(Mandatory = $true)][string]$DestinationDir
    )

    if (-not (Test-Path -LiteralPath $SourceDir -PathType Container)) {
        throw "Source directory not found for move: '$SourceDir'"
    }

    if (Test-Path -LiteralPath $DestinationDir) {
        Remove-QaDirectorySafe -Path $DestinationDir
    }

    $destParent = Split-Path -Parent $DestinationDir
    if (-not [string]::IsNullOrWhiteSpace($destParent)) {
        New-Item -ItemType Directory -Path $destParent -Force | Out-Null
    }

    $srcRoot = [System.IO.Path]::GetPathRoot([System.IO.Path]::GetFullPath($SourceDir))
    $dstRoot = [System.IO.Path]::GetPathRoot([System.IO.Path]::GetFullPath($DestinationDir))
    $sameVolume = ($srcRoot -ieq $dstRoot)

    if ($sameVolume) {
        for ($attempt = 1; $attempt -le 4; $attempt++) {
            try {
                [System.IO.Directory]::Move($SourceDir, $DestinationDir)
                return
            }
            catch {
                Start-Sleep -Milliseconds (250 * $attempt)
            }
        }
    }

    # Cross-volume or locked-handle fallback via robocopy mirror + cleanup
    Invoke-QaRobocopy -SourceDir $SourceDir -DestinationDir $DestinationDir -Mirror -ExcludeDirs @()
    try {
        Remove-QaDirectorySafe -Path $SourceDir
    }
    catch {
        # SourceDir may have been partially deleted before hitting a locked handle while DestinationDir holds the full copy.
        # Best-effort restore missing files back into SourceDir (non-mirror) so callers are not left with a half-deleted source.
        try {
            Invoke-QaRobocopy -SourceDir $DestinationDir -DestinationDir $SourceDir -ExcludeDirs @()
        }
        catch {
            # Best-effort rollback; preserve original move error.
        }
        throw
    }
}

function Build-QaEspoPackage {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot),
        [string]$DestinationDir = '',
        [switch]$Force,
        [switch]$AllowMissingVendor
    )

    $version = Get-QaEspoVersion -RepoRoot $RepoRoot
    if ([string]::IsNullOrWhiteSpace($DestinationDir)) {
        $DestinationDir = Join-Path $RepoRoot "build\EspoCRM-$version"
    }

    $vendorAutoload = Join-Path $RepoRoot 'vendor\autoload.php'
    if (-not $AllowMissingVendor -and -not (Test-Path -LiteralPath $vendorAutoload -PathType Leaf)) {
        throw "vendor/autoload.php not found at '$vendorAutoload'. Run Composer install before assembling the EspoCRM package."
    }

    if ($Force -and (Test-Path -LiteralPath $DestinationDir)) {
        Remove-QaDirectorySafe -Path $DestinationDir
    }
    New-Item -ItemType Directory -Path $DestinationDir -Force | Out-Null

    # Match Gruntfile.js copy:backend directories
    $backendDirs = @('application', 'custom', 'vendor', 'html', 'public', 'install', 'bin')
    foreach ($relDir in $backendDirs) {
        $src = Join-Path $RepoRoot $relDir
        if (Test-Path -LiteralPath $src -PathType Container) {
            $dst = Join-Path $DestinationDir $relDir
            Invoke-QaRobocopy -SourceDir $src -DestinationDir $dst -Mirror -ExcludeDirs @('.git')
        }
    }

    # Match Gruntfile.js data/.data (clean data directory with only .data)
    $dstDataDir = Join-Path $DestinationDir 'data'
    if (Test-Path -LiteralPath $dstDataDir) {
        Remove-QaDirectorySafe -Path $dstDataDir
    }
    New-Item -ItemType Directory -Path $dstDataDir -Force | Out-Null
    $srcDataMarker = Join-Path $RepoRoot 'data\.data'
    if (Test-Path -LiteralPath $srcDataMarker -PathType Leaf) {
        Copy-Item -LiteralPath $srcDataMarker -Destination (Join-Path $dstDataDir '.data') -Force
    }

    # Match Gruntfile.js copy:backend root files
    $backendFiles = @(
        'bootstrap.php',
        'cron.php',
        'daemon.php',
        'rebuild.php',
        'clear_cache.php',
        'preload.php',
        'upgrade.php',
        'extension.php',
        'websocket.php',
        'command.php',
        'index.php',
        'LICENSE.txt',
        '.htaccess',
        'web.config'
    )
    foreach ($relFile in $backendFiles) {
        $srcFile = Join-Path $RepoRoot $relFile
        if (Test-Path -LiteralPath $srcFile -PathType Leaf) {
            Copy-Item -LiteralPath $srcFile -Destination (Join-Path $DestinationDir $relFile) -Force
        }
    }

    # Match Gruntfile.js copy:frontend subdirectories under client/
    $dstClientDir = Join-Path $DestinationDir 'client'
    New-Item -ItemType Directory -Path $dstClientDir -Force | Out-Null
    $frontendDirs = @('res', 'fonts', 'modules', 'img', 'css', 'sounds', 'custom', 'lib')
    foreach ($sub in $frontendDirs) {
        $srcSub = Join-Path $RepoRoot "client\$sub"
        if (Test-Path -LiteralPath $srcSub -PathType Container) {
            Invoke-QaRobocopy -SourceDir $srcSub -DestinationDir (Join-Path $dstClientDir $sub) -Mirror -ExcludeDirs @('.git')
        }
    }
    New-Item -ItemType Directory -Path (Join-Path $dstClientDir 'custom') -Force | Out-Null

    # Match Gruntfile.js clean:beforeFinalTest
    $dstCustomDir = Join-Path $DestinationDir 'custom\Espo\Custom'
    if (Test-Path -LiteralPath $dstCustomDir -PathType Container) {
        Get-ChildItem -LiteralPath $dstCustomDir -Force | Where-Object { $_.Name -ne '.htaccess' } | ForEach-Object {
            if ($_.PSIsContainer) {
                Remove-QaDirectorySafe -Path $_.FullName
            }
            else {
                Remove-Item -LiteralPath $_.FullName -Force
            }
        }
    }
    else {
        New-Item -ItemType Directory -Path $dstCustomDir -Force | Out-Null
    }

    $dstInstallConfig = Join-Path $DestinationDir 'install\config.php'
    if (Test-Path -LiteralPath $dstInstallConfig -PathType Leaf) {
        Remove-Item -LiteralPath $dstInstallConfig -Force
    }

    $dstClientCustomDir = Join-Path $dstClientDir 'custom'
    Get-ChildItem -LiteralPath $dstClientCustomDir -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne 'modules' } | ForEach-Object {
        if ($_.PSIsContainer) {
            Remove-QaDirectorySafe -Path $_.FullName
        }
        else {
            Remove-Item -LiteralPath $_.FullName -Force
        }
    }

    # Match Gruntfile.js replace:version in application/Espo/Resources/defaults/config.php
    $defaultConfigPath = Join-Path $DestinationDir 'application\Espo\Resources\defaults\config.php'
    if (-not (Test-Path -LiteralPath $defaultConfigPath -PathType Leaf)) {
        throw "Expected defaults config file not found at '$defaultConfigPath'."
    }
    $configContent = [System.IO.File]::ReadAllText($defaultConfigPath, [System.Text.Encoding]::UTF8)
    $updatedConfig = $configContent.Replace('@@version', $version)
    [System.IO.File]::WriteAllText($defaultConfigPath, $updatedConfig, [System.Text.UTF8Encoding]::new($false))

    # Match Gruntfile.js replace:dev in .htaccess
    $htaccessPath = Join-Path $DestinationDir '.htaccess'
    if (Test-Path -LiteralPath $htaccessPath -PathType Leaf) {
        $htContent = [System.IO.File]::ReadAllText($htaccessPath, [System.Text.Encoding]::UTF8)
        $updatedHt = [regex]::Replace($htContent, '(?s)# \{#dev\}.*?\{/dev\}', '')
        [System.IO.File]::WriteAllText($htaccessPath, $updatedHt, [System.Text.UTF8Encoding]::new($false))
    }

    # Touch application dir mtime so tests/integration/Core/Tester.php detects a fresh build.
    $dstAppDir = Join-Path $DestinationDir 'application'
    if (Test-Path -LiteralPath $dstAppDir -PathType Container) {
        (Get-Item -LiteralPath $dstAppDir).LastWriteTimeUtc = [DateTime]::UtcNow
    }

    return (Resolve-Path -LiteralPath $DestinationDir).Path
}

function Save-QaFailureArtifacts {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot),
        [string]$RunId = (Get-Date -Format 'yyyyMMdd-HHmmss'),
        [string]$ArtifactsRoot = (Get-QaDefaults).ArtifactsRoot,
        [string[]]$JunitFiles = @(),
        [string]$ConsoleLogPath = '',
        [string]$MariaDbErrorLog = '',
        [string]$InstallSmokeDir = '',
        $Toolchain = $null,
        [string]$DbHost = '127.0.0.1',
        [int]$DbPort = 3307,
        [string]$DbUser = 'root',
        [string]$DbPassword = '',
        [string[]]$DumpDatabases = @(),
        [string[]]$ExtraLogDirs = @(),
        [string[]]$ExtraFiles = @(),
        [hashtable]$Metadata = @{}
    )

    $artifactDir = Join-Path $ArtifactsRoot $RunId
    New-Item -ItemType Directory -Path $artifactDir -Force | Out-Null

    $collected = [System.Collections.Generic.List[string]]::new()
    $copyWarnings = [System.Collections.Generic.List[string]]::new()

    $copyArtifactFile = {
        param(
            [string]$SourcePath,
            [string]$DestPath,
            [string]$RelativeLabel
        )

        $destParent = Split-Path -Parent $DestPath
        if (-not [string]::IsNullOrWhiteSpace($destParent)) {
            New-Item -ItemType Directory -Path $destParent -Force | Out-Null
        }

        try {
            Copy-Item -LiteralPath $SourcePath -Destination $DestPath -Force
            $collected.Add($RelativeLabel)
            return
        }
        catch {
            # Fallback for files currently held open for writing (e.g., live MariaDB error log).
            try {
                $share = [System.IO.FileShare]::ReadWrite -bor [System.IO.FileShare]::Delete
                $inStream = [System.IO.File]::Open($SourcePath, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, $share)
                try {
                    $outStream = [System.IO.File]::Create($DestPath)
                    try {
                        $inStream.CopyTo($outStream)
                    }
                    finally {
                        $outStream.Dispose()
                    }
                }
                finally {
                    $inStream.Dispose()
                }
                $collected.Add($RelativeLabel)
                return
            }
            catch {
                $copyWarnings.Add("Failed to copy '$SourcePath' -> '$RelativeLabel': $($_.Exception.Message)")
            }
        }
    }

    # 1. EspoCRM integration test logs (build/test/data/logs)
    $testLogsSrc = Join-Path $RepoRoot 'build\test\data\logs'
    if (Test-Path -LiteralPath $testLogsSrc -PathType Container) {
        $testLogsDst = Join-Path $artifactDir 'espo-test-logs'
        Get-ChildItem -LiteralPath $testLogsSrc -File -ErrorAction SilentlyContinue | ForEach-Object {
            & $copyArtifactFile $_.FullName (Join-Path $testLogsDst $_.Name) "espo-test-logs/$($_.Name)"
        }
    }

    # 1b. Per-iteration failure log snapshots (prevents later repeats from wiping failing logs)
    foreach ($extraDir in @($ExtraLogDirs)) {
        if (-not [string]::IsNullOrWhiteSpace($extraDir) -and (Test-Path -LiteralPath $extraDir -PathType Container)) {
            $subName = Split-Path -Leaf $extraDir
            $extraDst = Join-Path $artifactDir $subName
            Get-ChildItem -LiteralPath $extraDir -File -ErrorAction SilentlyContinue | ForEach-Object {
                & $copyArtifactFile $_.FullName (Join-Path $extraDst $_.Name) "$subName/$($_.Name)"
            }
        }
    }

    # 2. Install smoke logs
    if (-not [string]::IsNullOrWhiteSpace($InstallSmokeDir)) {
        $installLogsSrc = Join-Path $InstallSmokeDir 'data\logs'
        if (Test-Path -LiteralPath $installLogsSrc -PathType Container) {
            $installLogsDst = Join-Path $artifactDir 'espo-install-logs'
            Get-ChildItem -LiteralPath $installLogsSrc -File -ErrorAction SilentlyContinue | ForEach-Object {
                & $copyArtifactFile $_.FullName (Join-Path $installLogsDst $_.Name) "espo-install-logs/$($_.Name)"
            }
        }
    }

    # 3. MariaDB error log
    if (-not [string]::IsNullOrWhiteSpace($MariaDbErrorLog) -and (Test-Path -LiteralPath $MariaDbErrorLog -PathType Leaf)) {
        & $copyArtifactFile $MariaDbErrorLog (Join-Path $artifactDir 'mariadb-error.log') 'mariadb-error.log'
    }

    # 4. JUnit XML files
    $junitDst = Join-Path $artifactDir 'junit'
    foreach ($jf in @($JunitFiles)) {
        if (-not [string]::IsNullOrWhiteSpace($jf) -and (Test-Path -LiteralPath $jf -PathType Leaf)) {
            $leaf = Split-Path -Leaf $jf
            & $copyArtifactFile $jf (Join-Path $junitDst $leaf) "junit/$leaf"
        }
    }

    # 5. Console stdout/stderr log
    if (-not [string]::IsNullOrWhiteSpace($ConsoleLogPath) -and (Test-Path -LiteralPath $ConsoleLogPath -PathType Leaf)) {
        & $copyArtifactFile $ConsoleLogPath (Join-Path $artifactDir 'console.log') 'console.log'
    }

    # 5b. Extra diagnostic files (e.g., PHP built-in server stdout/stderr logs)
    foreach ($extraFile in @($ExtraFiles)) {
        if (-not [string]::IsNullOrWhiteSpace($extraFile) -and (Test-Path -LiteralPath $extraFile -PathType Leaf)) {
            $leaf = Split-Path -Leaf $extraFile
            & $copyArtifactFile $extraFile (Join-Path $artifactDir $leaf) $leaf
        }
    }

    # 6. Optional DB schema dumps
    if ($Toolchain -and $Toolchain.MariaDbDump -and @($DumpDatabases).Count -gt 0) {
        $prevPwd = $env:MYSQL_PWD
        $prevNativePref = $PSNativeCommandUseErrorActionPreference
        try {
            if (-not [string]::IsNullOrEmpty($DbPassword)) {
                $env:MYSQL_PWD = $DbPassword
            }
            else {
                Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
            }
            $PSNativeCommandUseErrorActionPreference = $false

            foreach ($dbName in @($DumpDatabases)) {
                if ([string]::IsNullOrWhiteSpace($dbName) -or $dbName -notmatch '^[A-Za-z0-9_]+$') {
                    continue
                }
                $dumpFile = Join-Path $artifactDir "schema-$dbName.sql"
                try {
                    $dumpArgs = [System.Collections.Generic.List[string]]::new()
                    $dumpArgs.Add('--no-defaults')
                    $dumpArgs.Add('--no-data')
                    $dumpArgs.Add('--protocol=TCP')
                    $dumpArgs.Add("--host=$DbHost")
                    $dumpArgs.Add("--port=$DbPort")
                    $dumpArgs.Add("--user=$DbUser")
                    foreach ($sslArg in @(Get-QaMariaDbSslArgs -ExecutablePath $Toolchain.MariaDbDump)) {
                        $dumpArgs.Add($sslArg)
                    }
                    $dumpArgs.Add($dbName)
                    $dumpRaw = @(& $Toolchain.MariaDbDump @dumpArgs 2>&1)
                    if ($LASTEXITCODE -eq 0) {
                        $dumpStdout = @($dumpRaw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() })
                        [System.IO.File]::WriteAllText($dumpFile, (($dumpStdout -join "`n") + "`n"), [System.Text.UTF8Encoding]::new($false))
                        $collected.Add("schema-$dbName.sql")
                    }
                }
                catch {
                    # Best effort schema snapshot.
                }
            }
        }
        finally {
            if ($null -eq $prevPwd) {
                Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
            }
            else {
                $env:MYSQL_PWD = $prevPwd
            }
            $PSNativeCommandUseErrorActionPreference = $prevNativePref
        }
    }

    # 7. Manifest
    $manifest = [ordered]@{
        runId       = $RunId
        capturedAt  = (Get-Date).ToString('o')
        artifactDir = $artifactDir
        collected   = @($collected)
        warnings    = @($copyWarnings)
        metadata    = $Metadata
    }
    $manifestJson = $manifest | ConvertTo-Json -Depth 6
    [System.IO.File]::WriteAllText((Join-Path $artifactDir 'manifest.json'), $manifestJson, [System.Text.UTF8Encoding]::new($false))

    return $artifactDir
}
