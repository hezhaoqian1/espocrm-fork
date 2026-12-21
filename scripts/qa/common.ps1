#Requires -Version 7.3
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-QaRepoRoot {
    return (Resolve-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))).Path
}

function Get-QaDefaults {
    param(
        [int]$DbPort = 3307,
        [int]$HttpPort = 8081
    )

    $repoRoot = Get-QaRepoRoot
    $defaultBaseRoot = if (Test-Path -LiteralPath 'D:\learn-data' -PathType Container) {
        'D:\learn-data'
    }
    else {
        Join-Path $repoRoot 'build\.qa-local'
    }

    $tmpRoot = if (-not [string]::IsNullOrWhiteSpace($env:ESPO_QA_TMP_ROOT)) {
        $env:ESPO_QA_TMP_ROOT.Trim()
    }
    else {
        Join-Path $defaultBaseRoot '.tmp'
    }

    $toolsRoot = if (-not [string]::IsNullOrWhiteSpace($env:ESPO_QA_TOOLS_ROOT)) {
        $env:ESPO_QA_TOOLS_ROOT.Trim()
    }
    else {
        Join-Path $defaultBaseRoot 'tools'
    }

    $cacheRoot = if (-not [string]::IsNullOrWhiteSpace($env:ESPO_QA_CACHE_ROOT)) {
        $env:ESPO_QA_CACHE_ROOT.Trim()
    }
    else {
        Join-Path $defaultBaseRoot '.cache'
    }

    $composerCacheDir = if (-not [string]::IsNullOrWhiteSpace($env:COMPOSER_CACHE_DIR)) {
        $env:COMPOSER_CACHE_DIR.Trim()
    }
    else {
        Join-Path $cacheRoot 'composer'
    }

    $composerHomeDir = if (-not [string]::IsNullOrWhiteSpace($env:COMPOSER_HOME)) {
        $env:COMPOSER_HOME.Trim()
    }
    else {
        Join-Path $cacheRoot 'composer-home'
    }

    $portSuffix = if ($DbPort -eq 3307) { '' } else { "-$DbPort" }
    $httpSuffix = if ($HttpPort -eq 8081) { '' } else { "-$HttpPort" }

    return [PSCustomObject]@{
        DefaultBaseRoot  = $defaultBaseRoot
        HttpHost         = '127.0.0.1'
        HttpPort         = $HttpPort
        DbHost           = '127.0.0.1'
        DbPort           = $DbPort
        DbUser           = 'root'
        DbPassword       = ''
        TestDbName       = 'espocrm_qa_test'
        InstallDbName    = 'espocrm_qa_install'
        TmpRoot          = $tmpRoot
        ToolsRoot        = $toolsRoot
        MariaDbDataDir   = Join-Path $tmpRoot "espocrm-qa-mariadb-data$portSuffix"
        MariaDbTmpDir    = Join-Path $tmpRoot "espocrm-qa-mariadb-tmp$portSuffix"
        ArtifactsRoot    = Join-Path $tmpRoot 'espocrm-qa-artifacts'
        InstallSmokeDir  = Join-Path $tmpRoot "espocrm-qa-install-smoke$httpSuffix"
        RunsRoot         = Join-Path $tmpRoot 'espocrm-qa-runs'
        ComposerCacheDir = $composerCacheDir
        ComposerHomeDir  = $composerHomeDir
    }
}

function Test-QaSafeDbHost {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$DbHost
    )

    if ([string]::IsNullOrEmpty($DbHost) -or $DbHost -match '[\r\n]') {
        return $false
    }
    if ($DbHost.StartsWith('[')) {
        if (-not $DbHost.EndsWith(']') -or $DbHost.Length -lt 4) {
            return $false
        }
        $inner = $DbHost.Substring(1, $DbHost.Length - 2)
        if ($inner -cnotmatch '\A[0-9A-Fa-f:.]+\z' -or (-not $inner.Contains(':'))) {
            return $false
        }
        [System.Net.IPAddress]$parsedIp = $null
        return ([System.Net.IPAddress]::TryParse($inner, [ref]$parsedIp) -and $parsedIp.AddressFamily -eq [System.Net.Sockets.AddressFamily]::InterNetworkV6)
    }
    if ($DbHost.Contains(':')) {
        if ($DbHost -cnotmatch '\A[0-9A-Fa-f:.]+\z') {
            return $false
        }
        [System.Net.IPAddress]$parsedIp = $null
        return ([System.Net.IPAddress]::TryParse($DbHost, [ref]$parsedIp) -and $parsedIp.AddressFamily -eq [System.Net.Sockets.AddressFamily]::InterNetworkV6)
    }
    if ($DbHost.Length -gt 253 -or $DbHost -cnotmatch '\A[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*\z') {
        return $false
    }
    if ($DbHost -cmatch '(?:\A|\.)[0-9]+\z') {
        return ($DbHost -cmatch '\A(?:0|[1-9][0-9]?|1[0-9]{2}|2[0-4][0-9]|25[0-5])(?:\.(?:0|[1-9][0-9]?|1[0-9]{2}|2[0-4][0-9]|25[0-5])){3}\z')
    }
    return $true
}

function Resolve-QaManagedDbHost {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$DbHost,
        [switch]$UseExistingDb
    )

    if ($null -ne $DbHost -and $DbHost -match '[\r\n]') {
        throw "Invalid -DbHost '$DbHost'."
    }
    $trimmed = if ($null -eq $DbHost) { '' } else { $DbHost.Trim(' ', "`t") }
    if ([string]::IsNullOrWhiteSpace($trimmed)) {
        throw 'Parameter -DbHost must not be empty.'
    }
    if (-not (Test-QaSafeDbHost -DbHost $trimmed)) {
        throw "Invalid -DbHost '$DbHost'."
    }
    if (-not $UseExistingDb) {
        if ($trimmed -iin @('127.0.0.1', 'localhost')) {
            # Managed QA MariaDB binds IPv4 127.0.0.1 only; normalize 'localhost' to avoid Windows IPv6 ::1 resolution failures.
            return '127.0.0.1'
        }
        throw "Managed QA MariaDB binds to 127.0.0.1. Pass -UseExistingDb when targeting external -DbHost '$DbHost'."
    }
    return $trimmed
}

function Resolve-QaOutputFilePath {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$Path,
        [Parameter(Mandatory = $true)][string]$ParameterName
    )

    if ([string]::IsNullOrWhiteSpace($Path)) {
        return ''
    }
    $trimmed = $Path.Trim()
    $pathToValidate = $trimmed
    if ($trimmed -match '^(?<prov>[A-Za-z0-9_.\\]+)::(?<inner>.*)$') {
        $pathToValidate = $Matches['inner']
        if ([string]::IsNullOrWhiteSpace($pathToValidate)) {
            throw "Parameter -$ParameterName '$Path' must specify a file path, not an empty provider path."
        }
    }
    if ($pathToValidate.EndsWith('\') -or $pathToValidate.EndsWith('/') -or ($pathToValidate -match '(?:^|[\\/])\.\.?$')) {
        throw "Parameter -$ParameterName '$Path' must specify a file path, not a directory path or trailing separator."
    }
    if ([System.IO.Path]::IsPathRooted($pathToValidate) -and (-not [System.IO.Path]::IsPathFullyQualified($pathToValidate))) {
        throw "Parameter -$ParameterName '$Path' must be a relative or fully qualified filesystem path (drive-relative paths are not allowed)."
    }
    $provider = $null
    $drive = $null
    $resolved = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($trimmed, [ref]$provider, [ref]$drive)
    if ($null -eq $provider -or $provider.ImplementingType -ne [Microsoft.PowerShell.Commands.FileSystemProvider]) {
        $provName = if ($null -ne $provider) { $provider.Name } else { '<unknown>' }
        throw "Parameter -$ParameterName '$Path' must target the FileSystem provider (got provider '$provName')."
    }
    if (-not [System.IO.Path]::IsPathFullyQualified($resolved)) {
        throw "Parameter -$ParameterName '$Path' resolved to non-fully-qualified path '$resolved' (drive-relative paths are not allowed)."
    }
    if ($resolved.EndsWith('\') -or $resolved.EndsWith('/')) {
        throw "Parameter -$ParameterName '$resolved' must specify a file path, not a directory path."
    }
    if (Test-Path -LiteralPath $resolved -PathType Container) {
        throw "Parameter -$ParameterName '$resolved' refers to an existing directory."
    }
    return $resolved
}

function Test-QaSuiteSummaryPassed {
    param(
        [Parameter(Mandatory = $true)][int]$ExitCode,
        [Parameter(Mandatory = $true)][int]$Total,
        [Parameter(Mandatory = $true)][int]$Passed,
        [Parameter(Mandatory = $true)][int]$Failed,
        [Parameter(Mandatory = $true)][int]$Errors,
        [Parameter(Mandatory = $true)][int]$Skipped,
        [Parameter(Mandatory = $true)][bool]$ParseError
    )

    return ($ExitCode -eq 0) `
        -and (-not $ParseError) `
        -and ($Total -gt 0) `
        -and ($Passed -gt 0) `
        -and ($Failed -eq 0) `
        -and ($Errors -eq 0) `
        -and ($Skipped -eq 0)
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
        $mariaSearchBase = $resolvedMariaBinDir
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

function Get-QaPhpDisableShellExecArgs {
    param(
        [Parameter(Mandatory = $true)]$Toolchain
    )

    # On Windows, tests/integration/Core/Tester.php guards POSIX rm/cp behind
    # DIRECTORY_SEPARATOR !== '\\' and falls back directly from robocopy.exe to
    # pure-PHP FileManager without calling shell_exec(), so injecting
    # -d disable_functions=shell_exec is no longer required.
    return @()
}

function Invoke-QaInstallerWithEnvCleanup {
    param(
        [Parameter(Mandatory = $true)][string]$PhpBin,
        [Parameter(Mandatory = $true)][string]$InstallScript,
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][string[]]$InstallerArgs,
        [AllowEmptyString()][string]$DbPassword = '',
        [Parameter(Mandatory = $true)][string]$AdminPassword,
        [AllowEmptyString()][string]$TempDir = ''
    )

    $savedDbPwd = [Environment]::GetEnvironmentVariable('ESPO_QA_DB_PASSWORD', 'Process')
    $savedAdmPwd = [Environment]::GetEnvironmentVariable('ESPO_QA_ADMIN_PASSWORD', 'Process')
    $savedTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
    $savedTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
    $savedTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $env:ESPO_QA_DB_PASSWORD = $DbPassword
        $env:ESPO_QA_ADMIN_PASSWORD = $AdminPassword
        $phpFlags = [System.Collections.Generic.List[string]]::new()
        foreach ($fl in @('-d', 'memory_limit=1024M', '-d', 'opcache.enable_cli=0', '-d', 'opcache.restrict_api=', '-d', 'date.timezone=UTC', '-d', 'session.auto_start=0', '-d', 'display_errors=0', '-d', 'display_startup_errors=0')) {
            $phpFlags.Add($fl)
        }
        if (-not [string]::IsNullOrWhiteSpace($TempDir)) {
            if (-not (Test-Path -LiteralPath $TempDir -PathType Container)) {
                New-Item -ItemType Directory -Path $TempDir -Force | Out-Null
            }
            $phpFlags.Add('-d')
            $phpFlags.Add("sys_temp_dir=$TempDir")
            $phpFlags.Add('-d')
            $phpFlags.Add('session.save_handler=files')
            $phpFlags.Add('-d')
            $phpFlags.Add("session.save_path=$TempDir")
            $env:TEMP = $TempDir
            $env:TMP = $TempDir
            $env:TMPDIR = $TempDir
        }
        $PSNativeCommandUseErrorActionPreference = $false
        $rawOut = @(& $PhpBin @phpFlags $InstallScript @InstallerArgs 2>&1)
        $exitCode = $LASTEXITCODE
        return [PSCustomObject]@{
            Output   = $rawOut
            ExitCode = $exitCode
        }
    }
    finally {
        if ($null -eq $savedDbPwd) {
            Remove-Item Env:ESPO_QA_DB_PASSWORD -ErrorAction SilentlyContinue
        }
        else {
            $env:ESPO_QA_DB_PASSWORD = $savedDbPwd
        }
        if ($null -eq $savedAdmPwd) {
            Remove-Item Env:ESPO_QA_ADMIN_PASSWORD -ErrorAction SilentlyContinue
        }
        else {
            $env:ESPO_QA_ADMIN_PASSWORD = $savedAdmPwd
        }
        if ($null -eq $savedTemp) { Remove-Item Env:TEMP -ErrorAction SilentlyContinue } else { $env:TEMP = $savedTemp }
        if ($null -eq $savedTmp) { Remove-Item Env:TMP -ErrorAction SilentlyContinue } else { $env:TMP = $savedTmp }
        if ($null -eq $savedTmpDir) { Remove-Item Env:TMPDIR -ErrorAction SilentlyContinue } else { $env:TMPDIR = $savedTmpDir }
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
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
    $prevTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
    $prevTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
    $prevTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    $compTmpDir = Join-Path $defaults.RunsRoot ("composer-tmp-p$PID-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))

    try {
        New-Item -ItemType Directory -Path $compTmpDir -Force | Out-Null
        $env:TEMP = $compTmpDir
        $env:TMP = $compTmpDir
        $env:TMPDIR = $compTmpDir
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
                & $Toolchain.PhpBin `
                    '-d' 'memory_limit=1024M' `
                    '-d' 'opcache.enable_cli=0' `
                    '-d' 'opcache.restrict_api=' `
                    '-d' 'date.timezone=UTC' `
                    '-d' 'session.auto_start=0' `
                    '-d' 'display_errors=0' `
                    '-d' 'display_startup_errors=0' `
                    '-d' "sys_temp_dir=$compTmpDir" `
                    '-d' 'session.save_handler=files' `
                    '-d' "session.save_path=$compTmpDir" `
                    $Toolchain.ComposerBin @Arguments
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
        if ($null -eq $prevTemp) { Remove-Item Env:TEMP -ErrorAction SilentlyContinue } else { $env:TEMP = $prevTemp }
        if ($null -eq $prevTmp) { Remove-Item Env:TMP -ErrorAction SilentlyContinue } else { $env:TMP = $prevTmp }
        if ($null -eq $prevTmpDir) { Remove-Item Env:TMPDIR -ErrorAction SilentlyContinue } else { $env:TMPDIR = $prevTmpDir }
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
        if (Test-Path -LiteralPath $compTmpDir) {
            try { Remove-QaDirectorySafe -Path $compTmpDir } catch { }
        }
    }
}

function Test-QaRootHtmlReadyBody {
    param(
        [AllowEmptyString()][AllowNull()][string]$Body = '',
        [AllowEmptyString()][AllowNull()][string]$ContentType = '',
        [switch]$RequireContentType
    )

    $enforceCt = $RequireContentType -or $PSBoundParameters.ContainsKey('ContentType')
    if ($enforceCt) {
        if ([string]::IsNullOrWhiteSpace($ContentType)) {
            return 'Missing Content-Type header on / (expected text/html).'
        }
        if ($ContentType -notmatch '(?i)(?:^|[\s;,])text/html(?:[\s;]|$)') {
            return "Unexpected Content-Type '$ContentType' on / (expected text/html)."
        }
    }
    if ([string]::IsNullOrWhiteSpace($Body)) {
        return 'Empty HTML body on /.'
    }
    if ($Body -match '(?i)\b(Fatal error|Parse error|Uncaught\s+\w*Error|Uncaught\s+\w*Exception)\b') {
        return 'PHP fatal/error output detected in / response body.'
    }
    if ($Body -match '(?i)\b(?:Warning|Notice|Deprecated|Recoverable fatal error|Strict Standards)(?:\s*</(?:b|strong)>)?\s*:') {
        return 'PHP Warning/Notice/Deprecated output detected in / response body.'
    }
    if ($Body -match '(?i)You need to configure your webserver') {
        return 'Unconfigured webserver root index.php served on /.'
    }
    if ($Body -match '\{\{loaderParams\}\}') {
        return 'Unrendered HTML template placeholder ({{loaderParams}}) detected in / response body.'
    }
    if ($Body -notmatch '(?i)(?:<!doctype\s+html|<html\b)') {
        return 'HTML document shell (<!doctype html>/<html) missing from / response body.'
    }
    if ($Body -notmatch '(?i)(?:\bespo(?:crm)?\b|client/css/espo|data-name\s*=\s*[''"]loader-params[''"])') {
        return 'EspoCRM HTML shell marker missing from / response body.'
    }
    if ($Body -match '(?i)window\.location\.href\s*=\s*[''"]install/') {
        return 'Root / redirected to installer instead of installed EspoCRM app.'
    }
    return ''
}

function Wait-QaHttpRootReady {
    param(
        [Parameter(Mandatory = $true)][scriptblock]$ProbeScript,
        [scriptblock]$IsProcessExited = $null,
        [scriptblock]$BodyValidator = $null,
        [int]$TimeoutSeconds = 15,
        [int]$PollIntervalMs = 200
    )

    $deadline = [DateTime]::UtcNow.AddSeconds($TimeoutSeconds)
    $attempts = 0
    $lastError = 'HTTP root readiness probe not yet attempted'
    $lastResponse = $null

    while ([DateTime]::UtcNow -lt $deadline) {
        if ($null -ne $IsProcessExited -and [bool](& $IsProcessExited)) {
            return [PSCustomObject]@{
                Ready         = $false
                ProcessExited = $true
                Attempts      = $attempts
                LastError     = 'HTTP server process exited prematurely'
                LastResponse  = $lastResponse
            }
        }
        $attempts++
        try {
            $resp = & $ProbeScript
            $lastResponse = $resp
            if ($null -ne $resp) {
                $statusCode = if ($resp.PSObject.Properties['StatusCode']) { [int]$resp.StatusCode } elseif ($resp.PSObject.Properties['statusCode']) { [int]$resp.statusCode } else { 0 }
                $respBody = if ($resp.PSObject.Properties['Body']) { [string]$resp.Body } else { '' }
                $respCt = if ($resp.PSObject.Properties['ContentType']) { [string]$resp.ContentType } elseif ($resp.PSObject.Properties['contentType']) { [string]$resp.contentType } else { '' }
                if ($statusCode -eq 200) {
                    $bodyErr = if ($null -ne $BodyValidator) {
                        [string](& $BodyValidator $resp)
                    }
                    else {
                        Test-QaRootHtmlReadyBody -Body $respBody -ContentType $respCt -RequireContentType
                    }
                    if ([string]::IsNullOrWhiteSpace($bodyErr)) {
                        return [PSCustomObject]@{
                            Ready         = $true
                            ProcessExited = $false
                            Attempts      = $attempts
                            LastError     = ''
                            LastResponse  = $resp
                        }
                    }
                    $lastError = "GET / returned HTTP 200 with invalid body: $bodyErr"
                }
                else {
                    $lastError = "GET / returned HTTP $statusCode"
                }
            }
            else {
                $lastError = 'GET / probe returned null response'
            }
        }
        catch {
            $ex = $_.Exception
            while ($null -ne $ex.InnerException -and $ex -is [System.Management.Automation.MethodInvocationException]) {
                $ex = $ex.InnerException
            }
            $lastError = $ex.Message
        }
        if ([DateTime]::UtcNow -lt $deadline) {
            Start-Sleep -Milliseconds ([Math]::Max(1, $PollIntervalMs))
        }
    }

    $exitedAfterLoop = ($null -ne $IsProcessExited -and [bool](& $IsProcessExited))
    return [PSCustomObject]@{
        Ready         = $false
        ProcessExited = $exitedAfterLoop
        Attempts      = $attempts
        LastError     = if ($exitedAfterLoop) { 'HTTP server process exited prematurely' } else { $lastError }
        LastResponse  = $lastResponse
    }
}

function Test-TcpPortOpen {
    param(
        [string]$HostName = '127.0.0.1',
        [Parameter(Mandatory = $true)][ValidateRange(1, 65535)][int]$Port,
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

    if ($DatabaseName -notmatch '\A[A-Za-z0-9_]+\z') {
        throw "Unsafe database name '$DatabaseName'. Only [A-Za-z0-9_] characters are allowed."
    }

    $sql = "DROP DATABASE IF EXISTS ``$DatabaseName``; CREATE DATABASE ``$DatabaseName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    Invoke-QaSql -Toolchain $Toolchain -Sql $sql -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw | Out-Null
}

function Test-QaDbUtcTimeZone {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$SessionTimeZone,
        [AllowEmptyString()][string]$SystemTimeZone = '',
        [Parameter(Mandatory = $true)][int]$OffsetSeconds
    )

    $fixedUtcZones = @('UTC', '+00:00', 'Etc/UTC', 'Z')
    $tzTrim = $SessionTimeZone.Trim()
    $sysTzTrim = $SystemTimeZone.Trim()
    $zoneIsFixedUtc = ($tzTrim -iin $fixedUtcZones) `
        -or (($tzTrim -ieq 'SYSTEM') -and ($sysTzTrim -iin $fixedUtcZones))

    return ($zoneIsFixedUtc -and ($OffsetSeconds -eq 0))
}

function Assert-QaDbUtcTimeZone {
    param(
        [Parameter(Mandatory = $true)]$Toolchain,
        [string]$DbHost = '127.0.0.1',
        [int]$DbPort = 3307,
        [string]$DbUser = 'root',
        [string]$DbPassword = ''
    )

    $rows = @(Invoke-QaSql `
        -Toolchain $Toolchain `
        -Sql 'SELECT @@session.time_zone, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()), @@system_time_zone;' `
        -DbHost $DbHost `
        -DbPort $DbPort `
        -DbUser $DbUser `
        -DbPassword $DbPassword `
        -Raw)

    $firstLine = (@($rows | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) | Select-Object -First 1)
    if ([string]::IsNullOrWhiteSpace($firstLine)) {
        throw "Failed to query database time_zone on ${DbHost}:${DbPort} (empty result)."
    }

    $parts = $firstLine.TrimEnd("`r", "`n") -split "`t"
    if ($parts.Count -lt 3) {
        throw "Unexpected database time_zone query output on ${DbHost}:${DbPort}: '$firstLine'"
    }

    $sessionTz = $parts[0].Trim()
    $offsetRaw = $parts[1].Trim()
    $systemTz = $parts[2].Trim()
    $offsetSec = 0
    $parsedOffset = [int]::TryParse(
        $offsetRaw,
        [System.Globalization.NumberStyles]::Integer,
        [System.Globalization.CultureInfo]::InvariantCulture,
        [ref]$offsetSec
    )

    $isUtc = $parsedOffset -and (Test-QaDbUtcTimeZone -SessionTimeZone $sessionTz -SystemTimeZone $systemTz -OffsetSeconds $offsetSec)
    if (-not $isUtc) {
        throw "Database on ${DbHost}:${DbPort} is NOT running in fixed non-DST UTC (@@session.time_zone='$sessionTz', @@system_time_zone='$systemTz', offsetSeconds='$offsetRaw'). Start MariaDB/MySQL with --default-time-zone=+00:00 (or SET GLOBAL time_zone = '+00:00'), or omit -UseExistingDb so QA scripts manage an isolated UTC MariaDB instance."
    }

    return [PSCustomObject]@{
        SessionTimeZone = $sessionTz
        SystemTimeZone  = $systemTz
        OffsetSeconds   = $offsetSec
    }
}

function Resolve-QaRequiredDbSchemas {
    param(
        [AllowNull()][AllowEmptyCollection()][string[]]$RequiredSchemas = $null
    )

    $defaultSchemas = @(
        'espocrm_qa_test',
        'espocrm_qa_test_w1',
        'espocrm_qa_test_w2',
        'espocrm_qa_install',
        'espocrm_qa_repro'
    )

    $normalized = [System.Collections.Generic.List[string]]::new()
    $seen = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    if ($null -ne $RequiredSchemas) {
        foreach ($raw in @($RequiredSchemas)) {
            if ([string]::IsNullOrWhiteSpace($raw)) { continue }
            foreach ($tok in ($raw -split ',')) {
                $trimmed = $tok.Trim()
                if ([string]::IsNullOrWhiteSpace($trimmed)) { continue }
                if ($seen.Add($trimmed)) {
                    $normalized.Add($trimmed)
                }
            }
        }
    }

    if ($normalized.Count -eq 0) {
        return @($defaultSchemas)
    }

    return @($normalized)
}

function Test-QaDbCreateDropGrants {
    param(
        [AllowNull()][AllowEmptyCollection()][string[]]$GrantLines,
        [AllowNull()][AllowEmptyCollection()][string[]]$RequiredSchemas = @(
            'espocrm_qa_test',
            'espocrm_qa_test_w1',
            'espocrm_qa_test_w2',
            'espocrm_qa_install',
            'espocrm_qa_repro'
        )
    )

    $effectiveRequiredSchemas = @(Resolve-QaRequiredDbSchemas -RequiredSchemas $RequiredSchemas)
    $requiredPrivileges = @('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX')

    $coverage = @{}
    foreach ($schema in $effectiveRequiredSchemas) {
        $privMap = @{}
        foreach ($rp in $requiredPrivileges) {
            $privMap[$rp] = $false
        }
        $coverage[$schema] = $privMap
    }

    if ($null -eq $GrantLines) {
        return $false
    }

    foreach ($rawLine in @($GrantLines)) {
        if ([string]::IsNullOrWhiteSpace($rawLine)) { continue }
        $line = $rawLine.Trim()
        $isRevoke = $false
        $m = [regex]::Match($line, '^GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+', [System.Text.RegularExpressions.RegexOptions]::IgnoreCase)
        if (-not $m.Success) {
            $m = [regex]::Match($line, '^REVOKE\s+(.+?)\s+ON\s+(.+?)\s+FROM\s+', [System.Text.RegularExpressions.RegexOptions]::IgnoreCase)
            if (-not $m.Success) { continue }
            $isRevoke = $true
        }

        $privSection = [regex]::Replace($m.Groups[1].Value, '\([^)]*\)', '')
        $targetSection = $m.Groups[2].Value.Trim()

        $grantedPrivs = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        foreach ($rawTok in ($privSection -split ',')) {
            $tok = ([regex]::Replace($rawTok.Trim(), '\s+', ' ')).ToUpperInvariant()
            if ($tok -eq 'ALL PRIVILEGES' -or $tok -eq 'ALL') {
                foreach ($rp in $requiredPrivileges) {
                    [void]$grantedPrivs.Add($rp)
                }
            }
            elseif ($requiredPrivileges -contains $tok) {
                [void]$grantedPrivs.Add($tok)
            }
        }
        if ($grantedPrivs.Count -eq 0) { continue }

        $tm = [regex]::Match($targetSection, '^(?:`([^`]+)`|''([^'']+)''|([^\s.`'']+))\s*\.\s*(?:`([^`]+)`|''([^'']+)''|([^\s.`'']+))$')
        if (-not $tm.Success) { continue }

        $dbPattern = if ($tm.Groups[1].Success) { $tm.Groups[1].Value } elseif ($tm.Groups[2].Success) { $tm.Groups[2].Value } else { $tm.Groups[3].Value }
        $tablePart = if ($tm.Groups[4].Success) { $tm.Groups[4].Value } elseif ($tm.Groups[5].Success) { $tm.Groups[5].Value } else { $tm.Groups[6].Value }
        if ($tablePart -ne '*') { continue }

        $matchedSchemas = [System.Collections.Generic.List[string]]::new()
        if ($dbPattern -eq '*') {
            foreach ($schema in $effectiveRequiredSchemas) {
                $matchedSchemas.Add($schema)
            }
        }
        else {
            $sb = [System.Text.StringBuilder]::new('^')
            for ($idx = 0; $idx -lt $dbPattern.Length; $idx++) {
                $ch = $dbPattern[$idx]
                if ($ch -eq '\' -and ($idx + 1) -lt $dbPattern.Length) {
                    $nextCh = $dbPattern[$idx + 1]
                    if ($nextCh -eq '_' -or $nextCh -eq '%' -or $nextCh -eq '\') {
                        [void]$sb.Append([regex]::Escape([string]$nextCh))
                        $idx++
                        continue
                    }
                }
                if ($ch -eq '%') {
                    [void]$sb.Append('.*')
                }
                elseif ($ch -eq '_') {
                    [void]$sb.Append('.')
                }
                else {
                    [void]$sb.Append([regex]::Escape([string]$ch))
                }
            }
            [void]$sb.Append('$')
            $schemaRegex = [regex]::new($sb.ToString(), [System.Text.RegularExpressions.RegexOptions]::IgnoreCase)
            foreach ($schema in $effectiveRequiredSchemas) {
                if ($schemaRegex.IsMatch($schema)) {
                    $matchedSchemas.Add($schema)
                }
            }
        }

        foreach ($ms in $matchedSchemas) {
            foreach ($gp in $grantedPrivs) {
                $coverage[$ms][$gp] = (-not $isRevoke)
            }
        }
    }

    foreach ($schema in $effectiveRequiredSchemas) {
        foreach ($rp in $requiredPrivileges) {
            if (-not $coverage[$schema][$rp]) {
                return $false
            }
        }
    }

    return $true
}

function Resolve-QaDbTransactionIsolation {
    param(
        [AllowNull()][AllowEmptyCollection()][string[]]$VariableRows = @()
    )

    $found = @{}
    if ($null -ne $VariableRows) {
        foreach ($row in @($VariableRows)) {
            if ([string]::IsNullOrWhiteSpace($row)) { continue }
            $parts = $row.TrimEnd("`r", "`n") -split "`t", 2
            if ($parts.Count -lt 2) { continue }
            $name = $parts[0].Trim().ToLowerInvariant()
            $val = $parts[1].Trim()
            if (-not [string]::IsNullOrWhiteSpace($name) -and -not [string]::IsNullOrWhiteSpace($val)) {
                $found[$name] = $val
            }
        }
    }

    if ($found.ContainsKey('transaction_isolation')) {
        return [string]$found['transaction_isolation']
    }
    if ($found.ContainsKey('tx_isolation')) {
        return [string]$found['tx_isolation']
    }

    return ''
}

function Test-QaDbRequirementsValues {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$VersionRaw,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$SessionTimeZone,
        [Parameter(Mandatory = $true)][int]$OffsetSeconds,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$CharacterSetServer,
        [Parameter(Mandatory = $true)][long]$MaxAllowedPacket,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$InnoDbSupport,
        [AllowEmptyString()][string]$DefaultStorageEngine = '',
        [AllowEmptyString()][string]$TransactionIsolation = 'REPEATABLE-READ',
        [AllowEmptyString()][string]$SystemTimeZone = '',
        [AllowEmptyString()][string]$SqlMode = '',
        [AllowNull()][AllowEmptyCollection()][string[]]$GrantLines = $null,
        [AllowNull()][AllowEmptyCollection()][string[]]$RequiredSchemas = @(
            'espocrm_qa_test',
            'espocrm_qa_test_w1',
            'espocrm_qa_test_w2',
            'espocrm_qa_install',
            'espocrm_qa_repro'
        )
    )

    $effectiveRequiredSchemas = @(Resolve-QaRequiredDbSchemas -RequiredSchemas $RequiredSchemas)
    $failures = [System.Collections.Generic.List[string]]::new()

    $isMariaDb = $VersionRaw -match '(?i)mariadb'
    $engine = if ($isMariaDb) { 'MariaDB' } else { 'MySQL' }
    $minVerStr = if ($isMariaDb) { '10.6.0' } else { '8.0.0' }
    $verMatch = [regex]::Match($VersionRaw, '^([0-9]+\.[0-9]+(?:\.[0-9]+)?)')
    $verNumStr = if ($verMatch.Success) { $verMatch.Groups[1].Value } else { '0.0.0' }
    if ($verNumStr -match '^[0-9]+\.[0-9]+$') {
        $verNumStr += '.0'
    }
    $verObj = $null
    $minVerObj = [version]$minVerStr
    $verOk = [version]::TryParse($verNumStr, [ref]$verObj) -and ($verObj -ge $minVerObj)
    if (-not $verOk) {
        $failures.Add("version '$VersionRaw' is below required $engine >= $minVerStr")
    }

    $tzTrim = $SessionTimeZone.Trim()
    $sysTzTrim = $SystemTimeZone.Trim()
    $tzIsUtc = Test-QaDbUtcTimeZone -SessionTimeZone $tzTrim -SystemTimeZone $sysTzTrim -OffsetSeconds $OffsetSeconds
    if (-not $tzIsUtc) {
        $failures.Add("time_zone='$tzTrim' (system_time_zone='$sysTzTrim', offset=${OffsetSeconds}s) is not fixed non-DST UTC (+00:00)")
    }

    $csOk = $CharacterSetServer.Trim() -match '(?i)^utf8mb4'
    if (-not $csOk) {
        $failures.Add("character_set_server='$CharacterSetServer' must be utf8mb4")
    }

    $minPacketBytes = 16L * 1024L * 1024L
    if ($MaxAllowedPacket -lt $minPacketBytes) {
        $failures.Add("max_allowed_packet=$MaxAllowedPacket bytes (<16M / $minPacketBytes bytes)")
    }

    $innoNorm = $InnoDbSupport.Trim().ToUpperInvariant()
    $defEngineTrim = $DefaultStorageEngine.Trim()
    $defEngineOk = [string]::IsNullOrWhiteSpace($defEngineTrim) -or [string]::Equals($defEngineTrim, 'InnoDB', [System.StringComparison]::OrdinalIgnoreCase)
    if (-not [string]::Equals($innoNorm, 'DEFAULT', [System.StringComparison]::Ordinal) -or -not $defEngineOk) {
        $defNote = if (-not [string]::IsNullOrWhiteSpace($defEngineTrim)) { ", default_storage_engine='$defEngineTrim'" } else { '' }
        $failures.Add("InnoDB storage engine support='$innoNorm'$defNote (expected InnoDB=DEFAULT because EspoCRM Schema\\Builder omits ENGINE=InnoDB)")
    }

    $txIsoNorm = ($TransactionIsolation.Trim() -replace '\s+', '-').ToUpperInvariant()
    if (-not ([string]::Equals($txIsoNorm, 'REPEATABLE-READ', [System.StringComparison]::Ordinal) -or [string]::Equals($txIsoNorm, 'READ-COMMITTED', [System.StringComparison]::Ordinal))) {
        $isoLabel = if ([string]::IsNullOrWhiteSpace($txIsoNorm)) { '(empty)' } else { $txIsoNorm }
        $failures.Add("transaction_isolation='$isoLabel' (expected REPEATABLE-READ or READ-COMMITTED)")
    }

    $sqlModeTrim = $SqlMode.Trim()
    $sqlModeTokens = [System.Collections.Generic.List[string]]::new()
    foreach ($modePart in ($sqlModeTrim -split ',')) {
        $normMode = $modePart.Trim().ToUpperInvariant()
        if (-not [string]::IsNullOrWhiteSpace($normMode)) {
            $sqlModeTokens.Add($normMode)
        }
    }
    $badSqlModes = @('ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES' | Where-Object { $sqlModeTokens.Contains($_) })
    if ($badSqlModes.Count -gt 0) {
        $failures.Add("sql_mode='$sqlModeTrim' contains incompatible mode(s): $($badSqlModes -join ', ')")
    }
    $hasStrictSqlMode = @('STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL' | Where-Object { $sqlModeTokens.Contains($_) }).Count -gt 0
    if (-not $hasStrictSqlMode) {
        $modeLabel = if ([string]::IsNullOrWhiteSpace($sqlModeTrim)) { '(empty)' } else { $sqlModeTrim }
        $failures.Add("sql_mode='$modeLabel' lacks strict mode (expected STRICT_TRANS_TABLES, STRICT_ALL_TABLES, or TRADITIONAL)")
    }

    $hasCreateDropGrants = $true
    if ($null -ne $GrantLines) {
        $hasCreateDropGrants = Test-QaDbCreateDropGrants -GrantLines $GrantLines -RequiredSchemas $effectiveRequiredSchemas
        if (-not $hasCreateDropGrants) {
            $failures.Add("DB user lacks required DML/DDL privileges (ALL PRIVILEGES, or SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX) covering required schema(s): $($effectiveRequiredSchemas -join ', ')")
        }
    }

    return [PSCustomObject]@{
        Ok                  = ($failures.Count -eq 0)
        Engine              = $engine
        Version             = $VersionRaw
        SessionTimeZone     = $tzTrim
        SystemTimeZone      = $sysTzTrim
        OffsetSeconds       = $OffsetSeconds
        CharacterSetServer  = $CharacterSetServer
        MaxAllowedPacket     = $MaxAllowedPacket
        InnoDbSupport        = $innoNorm
        DefaultStorageEngine = $defEngineTrim
        TransactionIsolation = $txIsoNorm
        SqlMode              = $sqlModeTrim
        RequiredSchemas      = @($effectiveRequiredSchemas)
        HasCreateDropGrants  = $hasCreateDropGrants
        Failures             = @($failures)
    }
}

function Assert-QaDbRequirements {
    param(
        [Parameter(Mandatory = $true)]$Toolchain,
        [string]$DbHost = '127.0.0.1',
        [int]$DbPort = 3307,
        [string]$DbUser = 'root',
        [string]$DbPassword = '',
        [AllowNull()][AllowEmptyCollection()][string[]]$RequiredSchemas = @(
            'espocrm_qa_test',
            'espocrm_qa_test_w1',
            'espocrm_qa_test_w2',
            'espocrm_qa_install',
            'espocrm_qa_repro'
        )
    )

    $effectiveRequiredSchemas = @(Resolve-QaRequiredDbSchemas -RequiredSchemas $RequiredSchemas)

    $rows = @(Invoke-QaSql `
        -Toolchain $Toolchain `
        -Sql 'SELECT VERSION(), @@session.time_zone, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()), @@character_set_server, @@max_allowed_packet, @@session.sql_mode, @@system_time_zone, @@default_storage_engine;' `
        -DbHost $DbHost `
        -DbPort $DbPort `
        -DbUser $DbUser `
        -DbPassword $DbPassword `
        -Raw)

    $firstLine = (@($rows | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) | Select-Object -First 1)
    if ([string]::IsNullOrWhiteSpace($firstLine)) {
        throw "Failed to query database requirements on ${DbHost}:${DbPort} (empty result)."
    }

    $parts = $firstLine.TrimEnd("`r", "`n") -split "`t"
    if ($parts.Count -lt 8) {
        throw "Unexpected database requirements query output on ${DbHost}:${DbPort}: '$firstLine'"
    }

    $verRaw = $parts[0].Trim()
    $sessionTz = $parts[1].Trim()
    $parsedOffsetSec = 0
    $offsetParsed = [int]::TryParse($parts[2].Trim(), [System.Globalization.NumberStyles]::Integer, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedOffsetSec)
    $offsetSec = if ($offsetParsed) { $parsedOffsetSec } else { 999999 }
    $csRaw = $parts[3].Trim()
    $maxPkt = 0L
    [void][long]::TryParse($parts[4].Trim(), [System.Globalization.NumberStyles]::Integer, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$maxPkt)
    $sqlModeRaw = $parts[5].Trim()
    $sysTzRaw = $parts[6].Trim()
    $defaultEngineRaw = $parts[7].Trim()

    $txVarRows = @(Invoke-QaSql `
        -Toolchain $Toolchain `
        -Sql "SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation');" `
        -DbHost $DbHost `
        -DbPort $DbPort `
        -DbUser $DbUser `
        -DbPassword $DbPassword `
        -Raw)
    $txIsoRaw = Resolve-QaDbTransactionIsolation -VariableRows $txVarRows

    $innoSupport = 'MISSING'
    $engineRows = @(Invoke-QaSql -Toolchain $Toolchain -Sql 'SHOW ENGINES;' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw)
    foreach ($er in $engineRows) {
        if ([string]::IsNullOrWhiteSpace($er)) { continue }
        $ep = $er.Trim() -split "`t"
        if ($ep.Count -ge 2 -and $ep[0].Trim() -ieq 'InnoDB') {
            $innoSupport = $ep[1].Trim().ToUpperInvariant()
            break
        }
    }

    $grantRows = @(Invoke-QaSql -Toolchain $Toolchain -Sql 'SHOW GRANTS FOR CURRENT_USER();' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })

    $eval = Test-QaDbRequirementsValues `
        -VersionRaw $verRaw `
        -SessionTimeZone $sessionTz `
        -SystemTimeZone $sysTzRaw `
        -OffsetSeconds $offsetSec `
        -CharacterSetServer $csRaw `
        -MaxAllowedPacket $maxPkt `
        -InnoDbSupport $innoSupport `
        -DefaultStorageEngine $defaultEngineRaw `
        -TransactionIsolation $txIsoRaw `
        -SqlMode $sqlModeRaw `
        -GrantLines $grantRows `
        -RequiredSchemas $effectiveRequiredSchemas

    if (-not $eval.Ok) {
        throw "Database on ${DbHost}:${DbPort} failed QA requirements: $($eval.Failures -join '; '). Configure MariaDB >=10.6 / MySQL >=8.0 with --default-time-zone=+00:00, --character-set-server=utf8mb4, max_allowed_packet >=16M, default-storage-engine=InnoDB, transaction-isolation=REPEATABLE-READ (or READ-COMMITTED), strict compatible sql_mode (STRICT_TRANS_TABLES/STRICT_ALL_TABLES/TRADITIONAL and no ANSI_QUOTES/NO_BACKSLASH_ESCAPES), and ALL PRIVILEGES (or SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX) on required schema(s) ($($effectiveRequiredSchemas -join ', ')), or omit -UseExistingDb so QA scripts manage an isolated instance."
    }

    return $eval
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
        [string]$DataDir = '',
        [string]$TmpDir = '',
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

    $defaults = Get-QaDefaults -DbPort $Port
    if ([string]::IsNullOrWhiteSpace($DataDir)) {
        $DataDir = $defaults.MariaDbDataDir
    }
    if ([string]::IsNullOrWhiteSpace($TmpDir)) {
        $TmpDir = $defaults.MariaDbTmpDir
    }
    New-Item -ItemType Directory -Path $defaults.TmpRoot -Force | Out-Null
    New-Item -ItemType Directory -Path $TmpDir -Force | Out-Null

    $binDir = Split-Path -Parent $Toolchain.MariaDbDaemon
    $baseDir = if ((Split-Path -Leaf $binDir) -ieq 'bin') { Split-Path -Parent $binDir } else { $binDir }

    $mysqlSystemDir = Join-Path $DataDir 'mysql'
    if (-not (Test-Path -LiteralPath $mysqlSystemDir -PathType Container)) {
        if (Test-Path -LiteralPath $DataDir) {
            Remove-QaDirectorySafe -Path $DataDir
        }

        $initLog = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$Port-init.log"
        $prevNativePref = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            if ($Toolchain.MariaDbInstallDb) {
                $initArgs = @("--datadir=$DataDir")
                $initOut = & $Toolchain.MariaDbInstallDb @initArgs 2>&1
                $initCode = $LASTEXITCODE
            }
            else {
                if (Test-QaDaemonRequiresMariaDbInstallDb -DaemonPath $Toolchain.MariaDbDaemon) {
                    throw "Cannot initialize MariaDB datadir '$DataDir': mariadb-install-db.exe / mysql_install_db.exe was not found alongside '$($Toolchain.MariaDbDaemon)' (MariaDB does not support MySQL's --initialize-insecure option)."
                }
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
        if ([string]::IsNullOrWhiteSpace($PathValue)) {
            throw 'Unsafe MariaDB INI path value: path must not be empty.'
        }
        if ($PathValue -match '[\r\n"]') {
            throw "Unsafe MariaDB INI path value containing CR/LF or double-quote: '$PathValue'"
        }
        $normalized = $PathValue.Replace('\', '/')
        if ($normalized -match '[\s#;'']') {
            return '"{0}"' -f $normalized
        }
        return $normalized
    }

    $startAttempt = {
        param(
            [bool]$IncludeTimezoneFlag,
            [bool]$IncludePerfTuning
        )

        Remove-Item -LiteralPath $errorLog, $stdoutLog, $stderrLog, $pidFile -Force -ErrorAction SilentlyContinue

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
        $iniLines.Add('default-storage-engine=InnoDB')
        $iniLines.Add('transaction-isolation=REPEATABLE-READ')
        $iniLines.Add('sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION')
        if ($IncludePerfTuning) {
            # Ephemeral QA test-DB InnoDB tuning: 100% real MariaDB InnoDB SQL/DDL/transactions/locks/constraints,
            # skipping only power-loss disk fsyncs for disposable QA schemas dropped every run.
            $iniLines.Add('innodb-flush-log-at-trx-commit=0')
            $iniLines.Add('innodb-doublewrite=0')
            $iniLines.Add('innodb-flush-neighbors=0')
            $iniLines.Add('skip-log-bin')
            $iniLines.Add('innodb-buffer-pool-size=256M')
            $iniLines.Add('innodb-log-file-size=128M')
            $iniLines.Add('table-open-cache=1024')
            $iniLines.Add('table-definition-cache=1024')
        }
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

    $includeTz = $true
    $includePerfTuning = $true
    $proc = & $startAttempt $includeTz $includePerfTuning
    $retriedWithoutTz = $false
    $retriedWithoutTuning = $false
    $lastPingError = ''
    $deadline = [DateTime]::UtcNow.AddSeconds($StartupTimeoutSeconds)

    while ([DateTime]::UtcNow -lt $deadline) {
        if ($proc.HasExited) {
            $errText = if (Test-Path -LiteralPath $errorLog) { Get-Content -LiteralPath $errorLog -Raw -ErrorAction SilentlyContinue } else { '' }
            $stderrText = if (Test-Path -LiteralPath $stderrLog) { Get-Content -LiteralPath $stderrLog -Raw -ErrorAction SilentlyContinue } else { '' }
            $combinedErr = "$errText`n$stderrText"

            if (-not $retriedWithoutTz -and $combinedErr -match '(?i)unknown variable.*default-time-zone|default-time-zone') {
                $retriedWithoutTz = $true
                $includeTz = $false
                Write-Host '[WARN] Start-QaMariaDb: MariaDB rejected default-time-zone=+00:00; retrying startup and enforcing UTC/requirements via Assert-QaDbRequirements.' -ForegroundColor Yellow
                try { $proc.Dispose() } catch {}
                $proc = & $startAttempt $includeTz $includePerfTuning
                Start-Sleep -Milliseconds 300
                continue
            }
            if (-not $retriedWithoutTuning -and $combinedErr -match '(?i)(unknown variable|unknown option|ambiguous option|innodb|log[-_]bin|table[-_]open[-_]cache|table[-_]definition[-_]cache|ib_logfile)') {
                $retriedWithoutTuning = $true
                $includePerfTuning = $false
                try { $proc.Dispose() } catch {}
                $proc = & $startAttempt $includeTz $includePerfTuning
                Start-Sleep -Milliseconds 300
                continue
            }
            throw "MariaDB exited prematurely with code $($proc.ExitCode).`nError log ($errorLog):`n$errText`nStderr:`n$stderrText"
        }

        if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $Port -TimeoutMs 300) {
            $pingOk = $false
            try {
                $ping = Invoke-QaSql -Toolchain $Toolchain -Sql 'SELECT 1;' -DbHost '127.0.0.1' -DbPort $Port -DbUser $DbUser -DbPassword $DbPassword -Raw
                $pingText = (@($ping) -join '').Trim()
                if ($pingText -eq '1') {
                    $pingOk = $true
                }
                else {
                    $lastPingError = "Unexpected SELECT 1 response: '$pingText'"
                }
            }
            catch {
                # Server socket is open but still finishing startup.
                $lastPingError = $_.Exception.Message
            }

            if ($pingOk) {
                $readyHandle = [PSCustomObject]@{
                    Process           = $proc
                    Pid               = $proc.Id
                    Host              = '127.0.0.1'
                    Port              = $Port
                    DataDir           = $DataDir
                    DefaultsFile      = $defaultsFile
                    ErrorLog          = $errorLog
                    DbUser            = $DbUser
                    DbPassword        = $DbPassword
                    Toolchain         = $Toolchain
                    Managed           = $true
                    PerfTuningEnabled = $includePerfTuning
                }
                try {
                    $null = Assert-QaDbRequirements -Toolchain $Toolchain -DbHost '127.0.0.1' -DbPort $Port -DbUser $DbUser -DbPassword $DbPassword
                }
                catch {
                    try { Stop-QaMariaDb -Handle $readyHandle } catch {}
                    throw "Managed MariaDB on 127.0.0.1:$Port failed mandatory database requirements check: $($_.Exception.Message)"
                }
                return $readyHandle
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
    try { Stop-QaMariaDb -Handle $handle } catch {}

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

    $proc = if ($Handle.PSObject.Properties['Process']) { $Handle.Process } else { $null }
    if ($null -ne $proc) {
        try {
            $procRunning = $false
            $procCheckFailed = $false
            try {
                # Call get_HasExited() directly: PowerShell 7 ETS silently swallows InvalidOperationException
                # on .HasExited for disposed/detached Process objects and returns $null (-not $null === $true).
                $procRunning = -not $proc.get_HasExited()
            }
            catch {
                $procRunning = $false
                $procCheckFailed = $true
            }

            if ($procRunning) {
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

                $exitedCleanly = $false
                try {
                    $exitedCleanly = $proc.WaitForExit(5000)
                }
                catch {
                    $exitedCleanly = $false
                }

                if (-not $exitedCleanly) {
                    try {
                        try {
                            $proc.Kill($true)
                        }
                        catch {
                            if ($Handle.PSObject.Properties['Pid'] -and $null -ne $Handle.Pid) {
                                $cand = $null
                                try {
                                    $cand = Get-Process -Id $Handle.Pid -ErrorAction SilentlyContinue
                                    if ($null -ne $cand -and $cand.ProcessName -match '^(?:mariadbd|mysqld)$') {
                                        $cand.Kill($true)
                                        try { $cand.WaitForExit(5000) | Out-Null } catch {}
                                    }
                                }
                                finally {
                                    if ($null -ne $cand) { try { $cand.Dispose() } catch {} }
                                }
                            }
                        }
                        $proc.WaitForExit(5000) | Out-Null
                    }
                    catch {
                        # Best effort cleanup.
                    }
                }
            }
            elseif ($procCheckFailed -and $Handle.PSObject.Properties['Pid'] -and $null -ne $Handle.Pid) {
                # Handle may have been disposed/detached while the underlying MariaDB process still exists.
                $stillAlive = $null
                try {
                    $stillAlive = Get-Process -Id $Handle.Pid -ErrorAction SilentlyContinue
                    if ($null -ne $stillAlive -and $stillAlive.ProcessName -match '^(?:mariadbd|mysqld)$') {
                        $stillAlive.Kill($true)
                        try { $stillAlive.WaitForExit(5000) | Out-Null } catch {}
                    }
                }
                catch {
                    # Best effort cleanup.
                }
                finally {
                    if ($null -ne $stillAlive) { try { $stillAlive.Dispose() } catch {} }
                }
            }
        }
        finally {
            try { $proc.Dispose() } catch {}
            if ($Handle.PSObject.Properties['Process'] -and $Handle.PSObject.Properties['Process'].IsSettable) {
                try { $Handle.Process = $null } catch {}
            }
        }
    }
    elseif ($Handle.PSObject.Properties['Pid'] -and $null -ne $Handle.Pid) {
        $stillAlive = $null
        try {
            $stillAlive = Get-Process -Id $Handle.Pid -ErrorAction SilentlyContinue
            if ($null -ne $stillAlive -and $stillAlive.ProcessName -match '^(?:mariadbd|mysqld)$') {
                $stillAlive.Kill($true)
                try { $stillAlive.WaitForExit(5000) | Out-Null } catch {}
            }
        }
        catch {
            # Best effort cleanup.
        }
        finally {
            if ($null -ne $stillAlive) { try { $stillAlive.Dispose() } catch {} }
        }
    }
}

function Resolve-QaMariaDbFailureDiagLogs {
    <#
    .SYNOPSIS
        Resolves MariaDB diagnostic logs for failure artifact collection.
        Prefers $MariaDbHandle.ErrorLog when Start-QaMariaDb succeeded; otherwise, when
        $Attempted is $true, inspects fallback -error.log, -stderr.log, and -init.log
        under $TmpRoot and ONLY includes files whose LastWriteTimeUtc is within the
        current startup attempt window (preventing stale logs from prior runs).
    #>
    param(
        [Parameter(Mandatory = $true)][string]$TmpRoot,
        [Parameter(Mandatory = $true)][int]$DbPort,
        $MariaDbHandle = $null,
        [bool]$Attempted = $false,
        [Nullable[DateTime]]$AttemptedAtUtc = $null
    )

    $mariaErrPath = ''
    $mariaExtraFiles = [System.Collections.Generic.List[string]]::new()
    $cutoffUtc = if ($null -ne $AttemptedAtUtc) {
        $dtVal = [DateTime]$AttemptedAtUtc
        if ($dtVal.Kind -eq [System.DateTimeKind]::Local) { $dtVal.ToUniversalTime().AddSeconds(-2) } else { $dtVal.AddSeconds(-2) }
    }
    else { $null }
    if ($null -ne $MariaDbHandle -and $MariaDbHandle.PSObject.Properties['ErrorLog'] -and -not [string]::IsNullOrWhiteSpace([string]$MariaDbHandle.ErrorLog)) {
        $mariaErrPath = [string]$MariaDbHandle.ErrorLog
        # Also include fresh non-empty -stderr.log on mid-run crashes (e.g., InnoDB assertions / fatal signals).
        $midRunStderr = Join-Path $TmpRoot "espocrm-qa-mariadb-$DbPort-stderr.log"
        if (Test-Path -LiteralPath $midRunStderr -PathType Leaf) {
            $stderrItem = Get-Item -LiteralPath $midRunStderr -Force -ErrorAction SilentlyContinue
            $stderrFresh = ($null -eq $cutoffUtc -or ($null -ne $stderrItem -and $stderrItem.LastWriteTimeUtc -ge $cutoffUtc))
            $stderrLen = if ($null -ne $stderrItem) { [int64]$stderrItem.Length } else { [int64]0 }
            if ($stderrFresh -and $stderrLen -le 0) {
                # Windows NTFS lazily reports cached WIN32_FIND_DATA.Length == 0 while mariadbd.exe keeps -stderr.log open;
                # probe true EOF length via FileStream with ReadWrite|Delete sharing.
                try {
                    $stderrProbeShare = [System.IO.FileShare]::ReadWrite -bor [System.IO.FileShare]::Delete
                    $stderrProbeFs = [System.IO.File]::Open($midRunStderr, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, $stderrProbeShare)
                    try {
                        $stderrLen = [int64]$stderrProbeFs.Length
                    }
                    finally {
                        $stderrProbeFs.Dispose()
                    }
                }
                catch {
                    $stderrLen = [int64]0
                }
            }
            if ($stderrFresh -and $stderrLen -gt 0) {
                $mariaExtraFiles.Add($midRunStderr)
            }
        }
    }
    elseif ($Attempted) {
        $fallbackErr = Join-Path $TmpRoot "espocrm-qa-mariadb-$DbPort-error.log"
        if (Test-Path -LiteralPath $fallbackErr -PathType Leaf) {
            $errItem = Get-Item -LiteralPath $fallbackErr -Force -ErrorAction SilentlyContinue
            if ($null -ne $errItem -and ($null -eq $cutoffUtc -or $errItem.LastWriteTimeUtc -ge $cutoffUtc)) {
                $mariaErrPath = $fallbackErr
            }
        }
        foreach ($diagCandidate in @(
            (Join-Path $TmpRoot "espocrm-qa-mariadb-$DbPort-stderr.log"),
            (Join-Path $TmpRoot "espocrm-qa-mariadb-$DbPort-init.log")
        )) {
            if (Test-Path -LiteralPath $diagCandidate -PathType Leaf) {
                $diagItem = Get-Item -LiteralPath $diagCandidate -Force -ErrorAction SilentlyContinue
                if ($null -ne $diagItem -and ($null -eq $cutoffUtc -or $diagItem.LastWriteTimeUtc -ge $cutoffUtc)) {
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

function Stop-QaPhpServer {
    <#
    .SYNOPSIS
        Safely stops a temporary `php -S` Process handle (including child process tree on Windows)
        and falls back to a cached PID verified as `php` when the [Process] wrapper was disposed.
        Returns $true if a running PHP server process was stopped.
    #>
    param(
        $Process,
        [Nullable[int]]$CachedPid = $null,
        [int]$WaitTimeoutMs = 5000
    )

    $stopped = $false
    $targetPid = $CachedPid
    if ($null -ne $Process) {
        try {
            if ($null -eq $targetPid) {
                try { $targetPid = [int]$Process.get_Id() } catch { $targetPid = $null }
            }
            $isRunning = $false
            $checkFailed = $false
            try {
                # Use get_HasExited() directly so PowerShell 7 ETS does not turn a disposed handle into $null.
                $isRunning = -not $Process.get_HasExited()
            }
            catch {
                $isRunning = $false
                $checkFailed = $true
            }

            if ($isRunning) {
                $killedViaHandle = $false
                try {
                    $Process.Kill($true)
                    $killedViaHandle = $true
                    $stopped = $true
                }
                catch {
                    $killedViaHandle = $false
                }
                if (-not $killedViaHandle -and $null -ne $targetPid) {
                    $fallbackProc = $null
                    try {
                        $fallbackProc = Get-Process -Id $targetPid -ErrorAction SilentlyContinue
                        if ($null -ne $fallbackProc -and $fallbackProc.ProcessName -match '^php(?:\.exe)?$') {
                            $fallbackProc.Kill($true)
                            $stopped = $true
                            try { $fallbackProc.WaitForExit($WaitTimeoutMs) | Out-Null } catch {}
                        }
                    }
                    catch {}
                    finally {
                        if ($null -ne $fallbackProc) { try { $fallbackProc.Dispose() } catch {} }
                    }
                }
                try { $Process.WaitForExit($WaitTimeoutMs) | Out-Null } catch {}
            }
            elseif ($checkFailed -and $null -ne $targetPid) {
                $stillAlive = $null
                try {
                    $stillAlive = Get-Process -Id $targetPid -ErrorAction SilentlyContinue
                    if ($null -ne $stillAlive -and $stillAlive.ProcessName -match '^php(?:\.exe)?$') {
                        $stillAlive.Kill($true)
                        $stopped = $true
                        try { $stillAlive.WaitForExit($WaitTimeoutMs) | Out-Null } catch {}
                    }
                }
                catch {}
                finally {
                    if ($null -ne $stillAlive) { try { $stillAlive.Dispose() } catch {} }
                }
            }
        }
        finally {
            try { $Process.Dispose() } catch {}
        }
    }
    elseif ($null -ne $targetPid) {
        $stillAlive = $null
        try {
            $stillAlive = Get-Process -Id $targetPid -ErrorAction SilentlyContinue
            if ($null -ne $stillAlive -and $stillAlive.ProcessName -match '^php(?:\.exe)?$') {
                $stillAlive.Kill($true)
                $stopped = $true
                try { $stillAlive.WaitForExit($WaitTimeoutMs) | Out-Null } catch {}
            }
        }
        catch {}
        finally {
            if ($null -ne $stillAlive) { try { $stillAlive.Dispose() } catch {} }
        }
    }

    return $stopped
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

    $clearReadOnlyTree = {
        param([string]$RootPath)
        $clearMask = [System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System
        $dirStack = [System.Collections.Generic.Stack[System.IO.DirectoryInfo]]::new()
        try {
            $rootInfo = [System.IO.DirectoryInfo]::new($RootPath)
            if (-not $rootInfo.Exists) { return }
            $dirStack.Push($rootInfo)
        }
        catch {
            return
        }
        while ($dirStack.Count -gt 0) {
            $cur = $dirStack.Pop()
            try {
                $curAttrs = $cur.Attributes
                if (($curAttrs -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
                    continue
                }
                if (($curAttrs -band $clearMask) -ne 0) {
                    $newDirAttrs = $curAttrs -band (-bnot $clearMask)
                    $cur.Attributes = if ($newDirAttrs -eq 0) { [System.IO.FileAttributes]::Normal } else { $newDirAttrs }
                }
                foreach ($f in $cur.EnumerateFiles()) {
                    try {
                        $fa = $f.Attributes
                        if (($fa -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) { continue }
                        if (($fa -band $clearMask) -ne 0) {
                            $newFa = $fa -band (-bnot $clearMask)
                            $f.Attributes = if ($newFa -eq 0) { [System.IO.FileAttributes]::Normal } else { $newFa }
                        }
                    }
                    catch {}
                }
                foreach ($sd in $cur.EnumerateDirectories()) {
                    try {
                        if (($sd.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -eq 0) {
                            $dirStack.Push($sd)
                        }
                    }
                    catch {}
                }
            }
            catch {}
        }
    }

    & $clearReadOnlyTree $Path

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
            & $clearReadOnlyTree $Path
            Start-Sleep -Milliseconds (250 * $attempt)
        }
    }

    for ($fbAttempt = 1; $fbAttempt -le 2; $fbAttempt++) {
        if (-not (Test-Path -LiteralPath $Path)) {
            return
        }
        & $clearReadOnlyTree $Path
        Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
        if (-not (Test-Path -LiteralPath $Path)) {
            return
        }
        Start-Sleep -Milliseconds (250 * $fbAttempt)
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

    # Touch application dir mtime so tests/integration/Core/Tester.php detects a fresh build,
    # and write build manifest (.qa-build-meta.json) for accurate staleness detection.
    $builtAtUtc = [DateTime]::UtcNow
    $dstAppDir = Join-Path $DestinationDir 'application'
    if (Test-Path -LiteralPath $dstAppDir -PathType Container) {
        (Get-Item -LiteralPath $dstAppDir).LastWriteTimeUtc = $builtAtUtc
    }

    $fingerprint = Get-QaRepoBuildFingerprint -RepoRoot $RepoRoot
    $buildMeta = [ordered]@{
        headSha             = if ($fingerprint.GitAvailable) { $fingerprint.HeadSha } else { 'unknown' }
        treeHash            = if ($fingerprint.GitAvailable) { $fingerprint.TreeHash } else { 'unknown' }
        dirtyAppInstall     = [bool]$fingerprint.DirtyAppInstall
        dirtySignature      = [string]$fingerprint.DirtySignature
        composerLockHash    = [string]$fingerprint.ComposerLockHash
        vendorInstalledHash = [string]$fingerprint.VendorInstalledHash
        isOverlay           = $false
        builtAtUtc          = $builtAtUtc.ToString('o')
    }
    $metaPath = Join-Path $DestinationDir '.qa-build-meta.json'
    [System.IO.File]::WriteAllText($metaPath, ($buildMeta | ConvertTo-Json -Depth 4), [System.Text.UTF8Encoding]::new($false))

    return (Resolve-Path -LiteralPath $DestinationDir).Path
}

function Get-QaOverlayPathspecs {
    return @(
        'application/',
        'custom/Espo/Modules/',
        'install/',
        'public/',
        'html/',
        'bin/',
        'client/res/',
        'client/fonts/',
        'client/modules/',
        'client/img/',
        'client/css/',
        'client/sounds/',
        'client/custom/',
        'client/lib/',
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
}

function Test-QaOverlayPath {
    param(
        [Parameter(Mandatory = $true)][string]$Path
    )

    $p = $Path.Trim().Replace('\', '/')
    while ($p.StartsWith('./')) {
        $p = $p.Substring(2)
    }
    if ([string]::IsNullOrWhiteSpace($p)) {
        return $false
    }
    foreach ($spec in (Get-QaOverlayPathspecs)) {
        if ($spec.EndsWith('/')) {
            if ($p.StartsWith($spec, [System.StringComparison]::OrdinalIgnoreCase)) {
                return $true
            }
        }
        elseif ($p -ieq $spec) {
            return $true
        }
    }
    return $false
}

function Format-QaOverlayExportedFile {
    param(
        [Parameter(Mandatory = $true)][string]$RelativePath,
        [Parameter(Mandatory = $true)][string]$DestinationPath,
        [string]$EspoVersion = ''
    )

    if (-not (Test-Path -LiteralPath $DestinationPath -PathType Leaf)) {
        return
    }
    $norm = $RelativePath.Trim().Replace('\', '/')
    while ($norm.StartsWith('./')) {
        $norm = $norm.Substring(2)
    }
    if ($norm -ieq 'application/Espo/Resources/defaults/config.php' -and -not [string]::IsNullOrWhiteSpace($EspoVersion)) {
        $cfgText = [System.IO.File]::ReadAllText($DestinationPath, [System.Text.Encoding]::UTF8)
        $cfgText = $cfgText.Replace('@@version', $EspoVersion)
        [System.IO.File]::WriteAllText($DestinationPath, $cfgText, [System.Text.UTF8Encoding]::new($false))
    }
    elseif ($norm -ieq '.htaccess') {
        $htText = [System.IO.File]::ReadAllText($DestinationPath, [System.Text.Encoding]::UTF8)
        $htText = [regex]::Replace($htText, '(?s)# \{#dev\}.*?\{/dev\}', '')
        [System.IO.File]::WriteAllText($DestinationPath, $htText, [System.Text.UTF8Encoding]::new($false))
    }
}

function Assert-QaPathConfinedNoReparsePoint {
    param(
        [Parameter(Mandatory = $true)][string]$RootPath,
        [Parameter(Mandatory = $true)][string]$TargetPath,
        [string]$Context = 'export git blob',
        [string]$RootLabel = 'PackageRoot'
    )

    $sep = [System.IO.Path]::DirectorySeparatorChar
    $normRoot = [System.IO.Path]::GetFullPath($RootPath).TrimEnd('\', '/')
    $normTarget = [System.IO.Path]::GetFullPath($TargetPath).TrimEnd('\', '/')
    if (-not $normTarget.StartsWith($normRoot + $sep, [System.StringComparison]::OrdinalIgnoreCase)) {
        throw "Refusing to $Context outside ${RootLabel}: destination '$TargetPath' is outside '$RootPath'."
    }

    $cursor = $normTarget
    while (
        -not [string]::IsNullOrWhiteSpace($cursor) -and (
            $cursor.StartsWith($normRoot + $sep, [System.StringComparison]::OrdinalIgnoreCase) -or
            [string]::Equals($cursor, $normRoot, [System.StringComparison]::OrdinalIgnoreCase)
        )
    ) {
        try {
            $segAttrs = [System.IO.File]::GetAttributes($cursor)
            if (($segAttrs -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
                throw "Refusing to $Context through reparse point / symlink '$cursor' inside ${RootLabel} '$RootPath' (destination '$TargetPath')."
            }
        }
        catch [System.IO.FileNotFoundException], [System.IO.DirectoryNotFoundException] {
            # Segment does not exist yet (will be created fresh inside $normRoot).
        }
        $nextCursor = Split-Path -Parent $cursor
        if ([string]::IsNullOrWhiteSpace($nextCursor) -or $nextCursor -eq $cursor) {
            break
        }
        $cursor = $nextCursor.TrimEnd('\', '/')
    }

    return $normRoot
}

function Remove-QaOverlayFileAndPruneEmptyParents {
    param(
        [Parameter(Mandatory = $true)][string]$PackageDir,
        [Parameter(Mandatory = $true)][string]$FilePath
    )

    $pkgTrimmed = $PackageDir.Trim()
    $fileTrimmed = $FilePath.Trim()
    if (-not [System.IO.Path]::IsPathFullyQualified($pkgTrimmed)) {
        throw "Refusing to prune overlay using non-fully-qualified or drive-relative PackageDir: '$PackageDir'"
    }
    if (-not [System.IO.Path]::IsPathFullyQualified($fileTrimmed)) {
        throw "Refusing to remove overlay using non-fully-qualified or drive-relative FilePath: '$FilePath'"
    }

    $pkgFull = [System.IO.Path]::GetFullPath($pkgTrimmed).TrimEnd('\', '/')
    $pkgPrefix = $pkgFull + [System.IO.Path]::DirectorySeparatorChar
    $fileFull = [System.IO.Path]::GetFullPath($fileTrimmed)
    if (-not $fileFull.StartsWith($pkgPrefix, [System.StringComparison]::OrdinalIgnoreCase)) {
        throw "Refusing to remove overlay path outside package root '$pkgFull': $FilePath"
    }
    $null = Assert-QaPathConfinedNoReparsePoint -RootPath $pkgFull -TargetPath $fileFull -Context 'remove overlay path' -RootLabel 'PackageDir'

    $removed = $false
    if (Test-Path -LiteralPath $fileFull -PathType Leaf) {
        Remove-Item -LiteralPath $fileFull -Force
        $removed = $true
    }

    $protectedRoots = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($pr in @(
        'application',
        'application\Espo',
        'application\Espo\Modules',
        'application\Espo\Resources',
        'custom',
        'custom\Espo',
        'custom\Espo\Modules',
        'custom\Espo\Custom',
        'install',
        'public',
        'html',
        'bin',
        'client',
        'client\custom',
        'client\res',
        'client\fonts',
        'client\modules',
        'client\img',
        'client\css',
        'client\sounds',
        'client\lib',
        'tests',
        'tests\unit',
        'tests\integration',
        'tests\integration\testClasses'
    )) {
        [void]$protectedRoots.Add($pr)
    }

    $curDir = Split-Path -Parent $fileFull
    while (-not [string]::IsNullOrWhiteSpace($curDir)) {
        $curFull = [System.IO.Path]::GetFullPath($curDir).TrimEnd('\', '/')
        if ([string]::Equals($curFull, $pkgFull, [System.StringComparison]::OrdinalIgnoreCase)) {
            break
        }
        if (-not $curFull.StartsWith($pkgPrefix, [System.StringComparison]::OrdinalIgnoreCase)) {
            break
        }
        $relDir = $curFull.Substring($pkgPrefix.Length).Replace('/', '\')
        if ($protectedRoots.Contains($relDir)) {
            break
        }
        if (-not (Test-Path -LiteralPath $curFull -PathType Container)) {
            $curDir = Split-Path -Parent $curFull
            continue
        }
        try {
            $dirAttrs = [System.IO.File]::GetAttributes($curFull)
            if (($dirAttrs -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
                break
            }
        }
        catch {
            break
        }
        try {
            $children = @(Get-ChildItem -LiteralPath $curFull -Force -ErrorAction Stop)
        }
        catch {
            break
        }
        if ($children.Count -gt 0) {
            break
        }
        try {
            $rohsDirMask = [System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System
            if (($dirAttrs -band $rohsDirMask) -ne 0) {
                [System.IO.File]::SetAttributes($curFull, ($dirAttrs -band (-bnot $rohsDirMask)))
            }
            [System.IO.Directory]::Delete($curFull, $false)
        }
        catch {
            break
        }
        $curDir = Split-Path -Parent $curFull
    }

    return $removed
}

function Invoke-QaSecretRedaction {
    param(
        [AllowEmptyString()][string]$Text = '',
        [string[]]$Secrets = @(),
        [string[]]$ShortSecrets = @(),
        [string]$Replacement = '<REDACTED>',
        [switch]$RedactGenericPatterns
    )

    if ([string]::IsNullOrEmpty($Text)) {
        return $Text
    }

    $sanitized = $Text
    $regexRepl = $Replacement.Replace('$', '$$')

    if ($RedactGenericPatterns) {
        # Generic structured secret patterns (headers, CLI flags, env vars, JSON/escaped-JSON/PHP-array fields, URI credentials)
        $sanitized = [regex]::Replace($sanitized, '(?i)(\b(?:(?:Proxy-)?Authorization\s*:\s*(?:Basic|Bearer|Token|ApiKey)|Espo-Authorization(?:-By-Token|-Token-Secret)?\s*:|X-Api-Key\s*:)\s*)((?>[^\s"''`,;\r\n\\]|\\{1,3}/)+)', "`$1$regexRepl")
        $sanitized = [regex]::Replace($sanitized, '(?i)(\b(?:Proxy-)?Authorization\s*:\s*Digest\s+)((?>[A-Za-z0-9_.\-]+\s*=\s*(?:\\"(?![}\]\s]*(?:[}\]]\s*(?:"|\\(?!")|$)|(?:[}\]]\s*[{\[]|[,:])(?>(?:[\s,\[\]{}]+|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)*)\\"(?>(?:[^"\\\r\n]|\\\\(?:\\\\|\\"|[^"\\\r\n])|\\[^"\\rn\r\n])*)\\"\s*(?:[,:]\s*(?:\\"|[\{\[]|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]\r\n]|\s*$))|[}\]]\s*(?:[,}\]\s"\\]|$))))(?>[^"\\\r\n]|\\\\(?:\\\\|\\"|[^"\\\r\n])|\\[^"\\rn\r\n])*\\"(?=\s*[,;]|\\|["''`()\]\},<>|&?]|[.:!](?:\s|$|[,;)\]}''"`\\])|$|\s)|"(?![}\]\s]*(?:[}\]]\s*[{\[]|[,:])(?>(?:[\s,\[\]{}]+|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)*)"(?>(?:[^"\\\r\n]|\\.)*)"\s*(?:[,:]\s*(?:"|[\{\[]|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]\r\n]|\s*$))|[}\]]\s*(?:[,}\]\s]|$)))(?>[^"\\\r\n]|\\.)*"(?=\s*[,;]|[''`()\]\},<>|&?]|[.:!](?:\s|$|[,;)\]}''"`\\])|$|\s)|[^\s,"''`\r\n\\]*)(?:\s*,\s*)?)+)', "`$1$regexRepl")
        $sanitized = [regex]::Replace($sanitized, '(?i)(\b(?:Set-)?Cookie\s*:\s*)((?>[A-Za-z0-9_.\-]+=(?:\\"(?![}\]\s]*(?:[}\]]\s*(?:"|\\(?!")|$)|(?:[}\]]\s*[{\[]|[,:])(?>(?:[\s,\[\]{}]+|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)*)\\"(?>(?:[^"\\\r\n]|\\\\(?:\\\\|\\"|[^"\\\r\n])|\\[^"\\rn\r\n])*)\\"\s*(?:[,:]\s*(?:\\"|[\{\[]|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]\r\n]|\s*$))|[}\]]\s*(?:[,}\]\s"\\]|$))))(?>[^"\\\r\n;]|\\\\(?:\\\\|\\"|[^"\\\r\n;])|\\[^"\\rn\r\n;])*\\"(?=\s*[,;]|\\|["''`()\]\},<>|&?]|[.:!](?:\s|$|[,;)\]}''"`\\])|$|\s)|"(?![}\]\s]*(?:[}\]]\s*[{\[]|[,:])(?>(?:[\s,\[\]{}]+|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)*)"(?>(?:[^"\\\r\n]|\\.)*)"\s*(?:[,:]\s*(?:"|[\{\[]|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]\r\n]|\s*$))|[}\]]\s*(?:[,}\]\s]|$)))(?>[^"\\\r\n;`]|\\.)*"(?=\s*[,;]|[''`()\]\},<>|&?]|[.:!](?:\s|$|[,;)\]}''"`\\])|$|\s)|(?>[^\s;"''`\r\n\\]|\\{1,3}/)*)(?:\s*;\s*(?:Expires=[^;"''`\r\n\\]+|[A-Za-z0-9_.\-]+(?:=(?:\\"(?![}\]\s]*(?:[}\]]\s*(?:"|\\(?!")|$)|(?:[}\]]\s*[{\[]|[,:])(?>(?:[\s,\[\]{}]+|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)*)\\"(?>(?:[^"\\\r\n]|\\\\(?:\\\\|\\"|[^"\\\r\n])|\\[^"\\rn\r\n])*)\\"\s*(?:[,:]\s*(?:\\"|[\{\[]|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]\r\n]|\s*$))|[}\]]\s*(?:[,}\]\s"\\]|$))))(?>[^"\\\r\n;]|\\\\(?:\\\\|\\"|[^"\\\r\n;])|\\[^"\\rn\r\n;])*\\"(?=\s*[,;]|\\|["''`()\]\},<>|&?]|[.:!](?:\s|$|[,;)\]}''"`\\])|$|\s)|"(?![}\]\s]*(?:[}\]]\s*[{\[]|[,:])(?>(?:[\s,\[\]{}]+|true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)*)"(?>(?:[^"\\\r\n]|\\.)*)"\s*(?:[,:]\s*(?:"|[\{\[]|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]\r\n]|\s*$))|[}\]]\s*(?:[,}\]\s]|$)))(?>[^"\\\r\n;`]|\\.)*"(?=\s*[,;]|[''`()\]\},<>|&?]|[.:!](?:\s|$|[,;)\]}''"`\\])|$|\s)|(?>[^\s;"''`\r\n\\]|\\{1,3}/)*))?))*))', "`$1$regexRepl")
        $sanitized = [regex]::Replace($sanitized, '(?i)(--(?:(?:db|admin)-)?password(?:\s*=|\s+))(?:"[^"\\\r\n]*(?:\\.[^"\\\r\n]*)*"|''[^''\r\n]*''|[^\s"''`,;\r\n]+)', "`$1$regexRepl")
        $sanitized = [regex]::Replace($sanitized, '(?i)(-(?:DbPassword|AdminPassword)(?::|\s+))(?:"[^"\\\r\n]*(?:\\.[^"\\\r\n]*)*"|''[^''\r\n]*''|[^\s"''`,;\r\n]+)', "`$1$regexRepl")
        $sanitized = [regex]::Replace($sanitized, '(?i)(\b(?:ESPO_QA_DB_PASSWORD|ESPO_QA_ADMIN_PASSWORD|MYSQL_PWD|TEST_DATABASE_PASSWORD)=)(?:"[^"\\\r\n]*(?:\\.[^"\\\r\n]*)*"|''[^''\r\n]*''|[^\s"''`,;\r\n]+)', "`$1$regexRepl")
        $sanitized = [regex]::Replace($sanitized, '(?i)("(?:password|dbPassword|db_password|adminPassword|admin_password|token|accessToken|access_token|refreshToken|refresh_token|tokenSecret|token_secret|authToken|auth_token|apiKey|api_key|secretKey|secret_key|secret|clientSecret|client_secret|(?:Proxy-)?Authorization|Espo-Authorization(?:-By-Token|-Token-Secret)?|X-Api-Key|(?:Set-)?Cookie)"\s*:\s*")([^"\\]*(?:\\.[^"\\]*)*)(")', "`$1$regexRepl`$3")
        $sanitized = [regex]::Replace($sanitized, '(?i)(\\"(?:password|dbPassword|db_password|adminPassword|admin_password|token|accessToken|access_token|refreshToken|refresh_token|tokenSecret|token_secret|authToken|auth_token|apiKey|api_key|secretKey|secret_key|secret|clientSecret|client_secret|(?:Proxy-)?Authorization|Espo-Authorization(?:-By-Token|-Token-Secret)?|X-Api-Key|(?:Set-)?Cookie)\\"\s*:\s*\\")((?>[^\\"\r\n]|\\\\\\\\|\\\\\\"|\\\\|\\[^\\"\r\n])*)(\\")', "`$1$regexRepl`$3")
        $sanitized = [regex]::Replace($sanitized, '(?i)([''"](?:password|dbPassword|db_password|adminPassword|admin_password|token|accessToken|access_token|refreshToken|refresh_token|tokenSecret|token_secret|authToken|auth_token|apiKey|api_key|secretKey|secret_key|secret|clientSecret|client_secret|(?:Proxy-)?Authorization|Espo-Authorization(?:-By-Token|-Token-Secret)?|X-Api-Key|(?:Set-)?Cookie)[''"]\s*=>\s*'')([^''\\\r\n]*(?:\\.[^''\\\r\n]*)*)('')', "`$1$regexRepl`$3")
        $sanitized = [regex]::Replace($sanitized, '(?i)([''"](?:password|dbPassword|db_password|adminPassword|admin_password|token|accessToken|access_token|refreshToken|refresh_token|tokenSecret|token_secret|authToken|auth_token|apiKey|api_key|secretKey|secret_key|secret|clientSecret|client_secret|(?:Proxy-)?Authorization|Espo-Authorization(?:-By-Token|-Token-Secret)?|X-Api-Key|(?:Set-)?Cookie)[''"]\s*=>\s*")([^"\\\r\n]*(?:\\.[^"\\\r\n]*)*)(")', "`$1$regexRepl`$3")
        $uriSlashRepl = $Replacement
        if ($null -eq (Get-Variable -Name 'qaUriHostSlashAtRx' -Scope Script -ErrorAction SilentlyContinue)) {
            $script:qaUriPortHostAtRx = [regex]::new('@((?:(?>[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*\.?)|\[[0-9A-Fa-f:.]+\]):[0-9]{1,5})(?=[/,;)\]}]|\\{1,3}(?:[/,;)\]}"rnt]|$)|(?<![.:!])[.:!]+(?:[,;)\]}]|\\{1,3}(?:[/,;)\]}"rnt]|$)|$)|$)', [System.Text.RegularExpressions.RegexOptions]::RightToLeft -bor [System.Text.RegularExpressions.RegexOptions]::Compiled)
            $script:qaUriHostSlashAtRx = [regex]::new('@((?>[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*\.?)|\[[0-9A-Fa-f:.]+\])(?=(?:\\{0,3}/))', [System.Text.RegularExpressions.RegexOptions]::RightToLeft -bor [System.Text.RegularExpressions.RegexOptions]::Compiled)
            $script:qaUriHostOnlyAtRx = [regex]::new('@((?>[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*(?:\.(?=(?:\\{0,3}/)))?)|\[[0-9A-Fa-f:.]+\])(?=[/,;)\]}]|\\{1,3}(?:[/,;)\]}"rnt]|$)|(?<![.:!])[.:!]+(?:[,;)\]}]|\\{1,3}(?:[/,;)\]}"rnt]|$)|$)|$)', [System.Text.RegularExpressions.RegexOptions]::RightToLeft -bor [System.Text.RegularExpressions.RegexOptions]::Compiled)
        }
        $uriMatchInput = $sanitized
        $sanitized = [regex]::Replace(
            $uriMatchInput,
            '(?i)(\b[a-z][a-z0-9+.\-]{0,31}:(?:\\{0,3}/){2})([^/\s:@\[\]\\]+)(:)((?>[^\s?#"''`<>:,;]+|[,;](?![a-z][a-z0-9+.\-]{0,31}:(?:\\{0,3}/){2})|:(?!(?:\\{0,3}/){2}))+)',
            [System.Text.RegularExpressions.MatchEvaluator]{
                param([System.Text.RegularExpressions.Match]$m)
                $rest = $m.Groups[4].Value
                if (-not $rest.Contains('@')) {
                    return $m.Value
                }
                $schemePrefix = $m.Groups[1].Value
                $userOrHost = $m.Groups[2].Value
                $colon = $m.Groups[3].Value
                # True O(N) compiled RightToLeft fail-closed authority '@' resolution (zero PS loop, zero Substring allocs):
                # 1) Prefer the LAST '@' followed by host:port (handles IPv6 [::1]:port, '@'/'/'/punct inside
                #    passwords, JSON-escaped slashes \/, and emails later in the URL path).
                # 2) Otherwise fall back to the LAST '@' followed by a valid authority host before delimiter/end
                #    (fail-closed so passwords like 'a@b/secret@db.internal' never leak).
                # 3) Only for portless http(s)/ws(s) URIs whose trailing '@' matched an email domain (not followed
                #    by '/'), step back to an earlier qualified authority '@host/' (FQDN, localhost, or [ipv6])
                #    when separated from the email by a multi-segment path (/a/b/...).
                $mAuth = $script:qaUriPortHostAtRx.Match($rest)
                $fromHostOnly = $false
                if (-not $mAuth.Success) {
                    $mAuth = $script:qaUriHostOnlyAtRx.Match($rest)
                    $fromHostOnly = $mAuth.Success
                }
                if (-not $mAuth.Success -or $mAuth.Index -le 0) {
                    return $m.Value
                }
                $isHttpLikeScheme = $schemePrefix -match '^(?i)(?:https?|wss?):(?:\\{0,3}/){2}$'
                $atIdx = $mAuth.Index
                $hostLen = $mAuth.Groups[1].Length
                $tailStartIdx = $atIdx + 1 + $hostLen
                $afterHost = if ($tailStartIdx -lt $rest.Length) { $rest.Substring($tailStartIdx) } else { '' }
                $followedBySlash = $afterHost -match '^(?:\\{0,3}/)'
                if ($fromHostOnly -and $isHttpLikeScheme -and (-not $followedBySlash) -and ($mAuth.Groups[1].Value -match '^[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*\.[A-Za-z]{2,}$')) {
                    $mSlash = $script:qaUriHostSlashAtRx.Match($rest, $atIdx)
                    if ($mSlash.Success -and $mSlash.Index -gt 0) {
                        $slashHost = $mSlash.Groups[1].Value
                        if (($slashHost.TrimEnd('.') -ieq 'localhost') -or ($slashHost -match '^\[[0-9A-Fa-f:.]+\]$') -or ($slashHost.TrimEnd('.') -match '\.')) {
                            $spanStart = $mSlash.Index + 1 + $slashHost.Length
                            $normSpan = ($rest.Substring($spanStart, $atIdx - $spanStart)) -replace '\\{1,3}/', '/'
                            if ($normSpan -match '^/[^/\s=]+(?:/[^/\s=]+)+$') {
                                $mAuth = $mSlash
                                $atIdx = $mAuth.Index
                                $hostLen = $mAuth.Groups[1].Length
                                $tailStartIdx = $atIdx + 1 + $hostLen
                                $afterHost = if ($tailStartIdx -lt $rest.Length) { $rest.Substring($tailStartIdx) } else { '' }
                                $followedBySlash = $true
                            }
                        }
                    }
                }
                $passOrPortPath = $rest.Substring(0, $atIdx)
                $atHost = '@' + $mAuth.Groups[1].Value
                $atAndTail = $rest.Substring($atIdx)

                # Skip benign http(s)/ws(s)://host:<validPort 1..65535>/<path>/<emailLocal>@<emailDomain>[/subpath]
                # or comma/semicolon-delimited benign log lines https://host:port/path,email@domain
                # ONLY when $passOrPortPath contains no '@' (never skip passwords containing '@').
                if (-not $passOrPortPath.Contains('@')) {
                    $normPassOrPortPath = $passOrPortPath -replace '\\{1,3}/', '/'
                    $validPortWithSubPath = ($normPassOrPortPath -match '^([1-9][0-9]{0,4})/([^/\s=]+(?:/[^/\s=]+)+)$') -and ([int]$Matches[1] -le 65535)
                    $validPortWithCommaLog = ($normPassOrPortPath -match '^([1-9][0-9]{0,4})/(?:[^/\s,;@]+(?:/[^/\s,;@]+)*)[,;](?:[A-Za-z0-9_.\-]+=)?[A-Za-z0-9._%+\-]+$') -and ([int]$Matches[1] -le 65535)
                    $atHostHasPort = $atHost -match ':[0-9]{1,5}$'
                    $atHostIsEmailDomain = $atHost -match '^@[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*\.[A-Za-z]{2,}$'
                    $isLoopbackOrIpHost = ($userOrHost -ieq 'localhost') -or ($userOrHost -match '^(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\.(?:25[0-5]|2[0-4]\d|1?\d?\d)){3}$')
                    $isDottedHost = $userOrHost -match '\.'
                    if ($isHttpLikeScheme -and (-not $atHostHasPort) -and $atHostIsEmailDomain) {
                        if ($validPortWithCommaLog -and (-not $followedBySlash) -and ($isLoopbackOrIpHost -or $isDottedHost)) {
                            return $m.Value
                        }
                        if ($validPortWithSubPath) {
                            if ($isLoopbackOrIpHost) {
                                return $m.Value
                            }
                            if (-not $followedBySlash) {
                                $isHyphenHostWithDeepPath = ($userOrHost -match '^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)+$') -and ($normPassOrPortPath -match '^[1-9][0-9]{0,4}/[^/\s=]+/[^/\s=]+/[^/\s=]+')
                                if ($isDottedHost -or $isHyphenHostWithDeepPath) {
                                    return $m.Value
                                }
                            }
                        }
                    }
                }
                return ($schemePrefix + $userOrHost + $colon + $uriSlashRepl + $atAndTail)
            }
        )
    }

    $longList = @($Secrets | Where-Object { -not [string]::IsNullOrEmpty($_) } | Select-Object -Unique)
    $shortList = @($ShortSecrets | Where-Object { -not [string]::IsNullOrEmpty($_) } | Select-Object -Unique)
    if ($longList.Count -eq 0 -and $shortList.Count -eq 0) {
        return $sanitized
    }

    $escapeJsonInner = {
        param([string]$Val)
        return $Val.Replace('\', '\\').Replace('"', '\"').Replace("`b", '\b').Replace("`f", '\f').Replace("`r", '\r').Replace("`n", '\n').Replace("`t", '\t')
    }
    $escapeJsonAscii = {
        param([string]$Val)
        $sb = [System.Text.StringBuilder]::new($Val.Length + 16)
        foreach ($ch in $Val.ToCharArray()) {
            $cp = [int]$ch
            if ($ch -eq '\') { [void]$sb.Append('\\') }
            elseif ($ch -eq '"') { [void]$sb.Append('\"') }
            elseif ($cp -eq 0x08) { [void]$sb.Append('\b') }
            elseif ($cp -eq 0x0C) { [void]$sb.Append('\f') }
            elseif ($cp -eq 0x0D) { [void]$sb.Append('\r') }
            elseif ($cp -eq 0x0A) { [void]$sb.Append('\n') }
            elseif ($cp -eq 0x09) { [void]$sb.Append('\t') }
            elseif ($cp -lt 0x20 -or $cp -ge 0x80) { [void]$sb.Append(('\u{0:x4}' -f $cp)) }
            else { [void]$sb.Append($ch) }
        }
        return $sb.ToString()
    }
    $escapeJsonAsciiUpper = {
        param([string]$Val)
        $sb = [System.Text.StringBuilder]::new($Val.Length + 16)
        foreach ($ch in $Val.ToCharArray()) {
            $cp = [int]$ch
            if ($ch -eq '\') { [void]$sb.Append('\\') }
            elseif ($ch -eq '"') { [void]$sb.Append('\"') }
            elseif ($cp -eq 0x08) { [void]$sb.Append('\b') }
            elseif ($cp -eq 0x0C) { [void]$sb.Append('\f') }
            elseif ($cp -eq 0x0D) { [void]$sb.Append('\r') }
            elseif ($cp -eq 0x0A) { [void]$sb.Append('\n') }
            elseif ($cp -eq 0x09) { [void]$sb.Append('\t') }
            elseif ($cp -lt 0x20 -or $cp -ge 0x80) { [void]$sb.Append(('\u{0:X4}' -f $cp)) }
            else { [void]$sb.Append($ch) }
        }
        return $sb.ToString()
    }
    $escapeJsonHtmlHex = {
        param([string]$Val)
        $sb = [System.Text.StringBuilder]::new($Val.Length + 16)
        foreach ($ch in $Val.ToCharArray()) {
            $cp = [int]$ch
            if ($ch -eq '\') { [void]$sb.Append('\\') }
            elseif ($ch -eq '"') { [void]$sb.Append('\u0022') }
            elseif ($ch -eq "'") { [void]$sb.Append('\u0027') }
            elseif ($ch -eq '&') { [void]$sb.Append('\u0026') }
            elseif ($ch -eq '<') { [void]$sb.Append('\u003c') }
            elseif ($ch -eq '>') { [void]$sb.Append('\u003e') }
            elseif ($cp -eq 0x08) { [void]$sb.Append('\b') }
            elseif ($cp -eq 0x0C) { [void]$sb.Append('\f') }
            elseif ($cp -eq 0x0D) { [void]$sb.Append('\r') }
            elseif ($cp -eq 0x0A) { [void]$sb.Append('\n') }
            elseif ($cp -eq 0x09) { [void]$sb.Append('\t') }
            elseif ($cp -lt 0x20 -or $cp -ge 0x80) { [void]$sb.Append(('\u{0:x4}' -f $cp)) }
            else { [void]$sb.Append($ch) }
        }
        return $sb.ToString()
    }
    $addEscapedVariants = {
        param([System.Collections.Generic.HashSet[string]]$TargetSet, [string]$Val)
        $null = $TargetSet.Add($Val)
        $uriEsc = [System.Uri]::EscapeDataString($Val)
        $urlForms = [System.Collections.Generic.List[string]]::new()
        if (-not [string]::IsNullOrEmpty($uriEsc) -and (-not [string]::Equals($uriEsc, $Val, [System.StringComparison]::Ordinal))) {
            $urlForms.Add($uriEsc)
            if ($Val.Contains(' ')) {
                $urlForms.Add($uriEsc.Replace('%20', '+'))
            }
            $jsUriEsc = $uriEsc.Replace('%21', '!').Replace('%27', "'").Replace('%28', '(').Replace('%29', ')').Replace('%2A', '*')
            if (-not [string]::Equals($jsUriEsc, $uriEsc, [System.StringComparison]::Ordinal) -and (-not [string]::Equals($jsUriEsc, $Val, [System.StringComparison]::Ordinal))) {
                $urlForms.Add($jsUriEsc)
            }
        }
        if ($Val.Contains('~')) {
            $rfc1738Esc = $uriEsc.Replace('~', '%7E')
            $urlForms.Add($rfc1738Esc)
            if ($Val.Contains(' ')) {
                $urlForms.Add($rfc1738Esc.Replace('%20', '+'))
            }
        }
        foreach ($uf in $urlForms) {
            if ([string]::IsNullOrEmpty($uf)) { continue }
            $null = $TargetSet.Add($uf)
            $null = $TargetSet.Add([regex]::Replace($uf, '%[0-9A-F]{2}', { param($m) $m.Value.ToLowerInvariant() }))
        }
        if ($Val.IndexOfAny([char[]]@('&', '<', '>', '"', "'")) -ge 0) {
            $htmlNoQuotes = $Val.Replace('&', '&amp;').Replace('<', '&lt;').Replace('>', '&gt;')
            $htmlCompat = $htmlNoQuotes.Replace('"', '&quot;')
            $htmlQuotes039 = $htmlCompat.Replace("'", '&#039;')
            $htmlQuotes39 = $htmlCompat.Replace("'", '&#39;')
            $htmlQuotesApos = $htmlCompat.Replace("'", '&apos;')
            foreach ($hv in @($htmlNoQuotes, $htmlCompat, $htmlQuotes039, $htmlQuotes39, $htmlQuotesApos)) {
                if (-not [string]::IsNullOrEmpty($hv)) {
                    $null = $TargetSet.Add($hv)
                    $null = $TargetSet.Add((& $escapeJsonInner $hv))
                }
            }
        }
        foreach ($v1 in @((& $escapeJsonInner $Val), (& $escapeJsonAscii $Val), (& $escapeJsonAsciiUpper $Val), (& $escapeJsonHtmlHex $Val))) {
            if ([string]::IsNullOrEmpty($v1)) { continue }
            $null = $TargetSet.Add($v1)
            $null = $TargetSet.Add((& $escapeJsonInner $v1))
            if ($v1.Contains('/')) {
                $v1Slash = $v1.Replace('/', '\/')
                $null = $TargetSet.Add($v1Slash)
                $v1SlashDbl = & $escapeJsonInner $v1Slash
                $null = $TargetSet.Add($v1SlashDbl)
                $null = $TargetSet.Add($v1SlashDbl.Replace('/', '\/'))
            }
        }
    }
    $buildJsonSubsetPattern = {
        param([string]$Val)
        $needsPat = $false
        foreach ($ch in $Val.ToCharArray()) {
            $cp = [int]$ch
            if ($ch -eq '"' -or $ch -eq "'" -or $ch -eq '&' -or $ch -eq '<' -or $ch -eq '>' -or $ch -eq '/' -or $ch -eq '\' -or $cp -lt 0x20 -or $cp -ge 0x80) {
                $needsPat = $true
                break
            }
        }
        if (-not $needsPat) { return $null }
        $sb = [System.Text.StringBuilder]::new($Val.Length * 16)
        foreach ($ch in $Val.ToCharArray()) {
            $cp = [int]$ch
            if ($ch -eq '\') { [void]$sb.Append('(?:\\{2,4})') }
            elseif ($ch -eq '"') { [void]$sb.Append('(?:&quot;|\\{1,3}"|\\{1,3}u0022)') }
            elseif ($ch -eq "'") { [void]$sb.Append("(?:'|&#0?39;|&apos;|\\{1,2}u0027)") }
            elseif ($ch -eq '&') { [void]$sb.Append('(?:&amp;|&|\\{1,2}u0026)') }
            elseif ($ch -eq '<') { [void]$sb.Append('(?:&lt;|<|\\{1,2}u003[cC])') }
            elseif ($ch -eq '>') { [void]$sb.Append('(?:&gt;|>|\\{1,2}u003[eE])') }
            elseif ($ch -eq '/') { [void]$sb.Append('(?:/|\\{1,3}/|\\{1,2}u002[fF])') }
            elseif ($cp -eq 0x08) { [void]$sb.Append('(?:\\{1,2}b|\\{1,2}u0008)') }
            elseif ($cp -eq 0x0C) { [void]$sb.Append('(?:\\{1,2}f|\\{1,2}u000[cC])') }
            elseif ($cp -eq 0x0D) { [void]$sb.Append('(?:\\{1,2}r|\\{1,2}u000[dD])') }
            elseif ($cp -eq 0x0A) { [void]$sb.Append('(?:\\{1,2}n|\\{1,2}u000[aA])') }
            elseif ($cp -eq 0x09) { [void]$sb.Append('(?:\\{1,2}t|\\{1,2}u0009)') }
            elseif ($cp -lt 0x20 -or $cp -ge 0x80) {
                $hex = ('{0:x4}' -f $cp)
                [void]$sb.Append('(?:' + [regex]::Escape([string]$ch) + '|\\{1,2}u(?i:' + $hex + '))')
            }
            else { [void]$sb.Append([regex]::Escape([string]$ch)) }
        }
        return $sb.ToString()
    }

    $longVariantsSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    foreach ($secret in $longList) {
        & $addEscapedVariants $longVariantsSet $secret
        try {
            $cj = ($secret | ConvertTo-Json -Compress)
            if ($cj.Length -ge 2 -and $cj.StartsWith('"') -and $cj.EndsWith('"')) {
                $cjInner = $cj.Substring(1, $cj.Length - 2)
                if (-not [string]::IsNullOrEmpty($cjInner)) {
                    $null = $longVariantsSet.Add($cjInner)
                    $null = $longVariantsSet.Add((& $escapeJsonInner $cjInner))
                    if ($cjInner.Contains('/')) {
                        $cjSlash = $cjInner.Replace('/', '\/')
                        $null = $longVariantsSet.Add($cjSlash)
                        $null = $longVariantsSet.Add((& $escapeJsonInner $cjSlash))
                    }
                }
            }
        }
        catch {}
    }
    foreach ($secret in @($longList | Sort-Object -Property Length -Descending)) {
        $jsonSubPat = & $buildJsonSubsetPattern $secret
        if (-not [string]::IsNullOrEmpty($jsonSubPat)) {
            $sanitized = [regex]::Replace($sanitized, $jsonSubPat, $regexRepl)
        }
    }
    foreach ($secret in @($longVariantsSet | Sort-Object -Property Length -Descending)) {
        if ([string]::IsNullOrEmpty($secret)) { continue }
        if ($sanitized.Contains($secret, [System.StringComparison]::Ordinal)) {
            $sanitized = $sanitized.Replace($secret, $Replacement)
        }
        if ($secret.Contains('\u') -and [regex]::IsMatch($secret, '\\u[0-9a-fA-F]{4}')) {
            $hexCiPat = [regex]::Replace([regex]::Escape($secret), '(?<=\\\\u)[0-9a-fA-F]{4}', '(?i:$0)')
            $sanitized = [regex]::Replace($sanitized, $hexCiPat, $regexRepl)
        }
        if ($secret.Contains('%') -and [regex]::IsMatch($secret, '%[0-9a-fA-F]{2}')) {
            $pctCiPat = [regex]::Replace([regex]::Escape($secret), '%[0-9a-fA-F]{2}', { param($m) '(?i:' + $m.Value + ')' })
            $sanitized = [regex]::Replace($sanitized, $pctCiPat, $regexRepl)
        }
    }

    if ($shortList.Count -gt 0) {
        $shortVariantsSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        foreach ($shortSecret in $shortList) {
            & $addEscapedVariants $shortVariantsSet $shortSecret
        }
        $qWs = '(?:\s|\\{1,4}(?:[rntbf]|u00(?:0[89aAbBcCdD]|20)))*'
        $qWsPlus = '(?:\s|\\{1,4}(?:[rntbf]|u00(?:0[89aAbBcCdD]|20)))+'
        $trailBoundary = '(?=\z|[\s,;)\]}&:/#"' + "'" + '?\\<>|!`]|\.(?:\z|[\s,;)\]}' + "'" + '"\\<>|!`]))'
        $shortRegexPatterns = [System.Collections.Generic.List[string]]::new()
        foreach ($shortSecret in @($shortVariantsSet | Sort-Object -Property Length -Descending)) {
            if ([string]::IsNullOrEmpty($shortSecret)) { continue }
            $shortRegexPatterns.Add([regex]::Escape($shortSecret))
        }
        foreach ($shortSecret in @($shortList | Sort-Object -Property Length -Descending)) {
            $shortJsonPat = & $buildJsonSubsetPattern $shortSecret
            if (-not [string]::IsNullOrEmpty($shortJsonPat)) {
                $shortRegexPatterns.Add($shortJsonPat)
            }
        }
        foreach ($esc in $shortRegexPatterns) {
            if ([string]::IsNullOrEmpty($esc)) { continue }
            $sanitized = [regex]::Replace(
                $sanitized,
                '(?i)(?<key>--?(?:admin-password|db-password)|-(?:AdminPassword|DbPassword)|ESPO_QA_(?:ADMIN|DB)_PASSWORD|MYSQL_PWD|TEST_DATABASE_PASSWORD|(?:\\{0,3}["''])?(?:(?:Proxy-)?Authorization|Espo-Authorization(?:-By-Token|-Token-Secret)?|X-Api-Key|(?:Set-)?Cookie|password|adminPassword|admin_password|dbPassword|db_password|apiKey|api_key|secretKey|secret_key|secret|clientSecret|client_secret|accessToken|access_token|refreshToken|refresh_token|tokenSecret|token_secret|authToken|auth_token|token)(?:\\{0,3}["''])?)(?<sep>' + $qWs + '(?:=>|[:=])' + $qWs + ')(?:(?<q>\\{0,3}["''])(?<lead>' + $qWs + ')' + $esc + '(?<trail>' + $qWs + ')\k<q>|' + $esc + $trailBoundary + ')',
                {
                    param($m)
                    if ($m.Groups['q'].Success) {
                        $q = $m.Groups['q'].Value
                        return $m.Groups['key'].Value + $m.Groups['sep'].Value + $q + $m.Groups['lead'].Value + $Replacement + $m.Groups['trail'].Value + $q
                    }
                    return $m.Groups['key'].Value + $m.Groups['sep'].Value + $Replacement
                }
            )
            $sanitized = [regex]::Replace(
                $sanitized,
                '(?i)(?<flag>(?:--(?:admin-password|db-password)|-(?:AdminPassword|DbPassword))' + $qWsPlus + ')(?:(?<q>\\{0,3}["''])(?<lead>' + $qWs + ')' + $esc + '(?<trail>' + $qWs + ')\k<q>|' + $esc + $trailBoundary + ')',
                {
                    param($m)
                    if ($m.Groups['q'].Success) {
                        $q = $m.Groups['q'].Value
                        return $m.Groups['flag'].Value + $q + $m.Groups['lead'].Value + $Replacement + $m.Groups['trail'].Value + $q
                    }
                    return $m.Groups['flag'].Value + $Replacement
                }
            )
            $sanitized = [regex]::Replace(
                $sanitized,
                '(?i)(?<prefix>(?:\\{0,3}["''])?(?:Proxy-)?Authorization(?:\\{0,3}["''])?' + $qWs + '(?:=>|[:=])' + $qWs + ')(?:(?<q>\\{0,3}["''])(?<schemeQ>' + $qWs + '(?:Bearer|Basic|Token|ApiKey|Digest)' + $qWsPlus + ')(?:(?<iq>\\{0,3}["''])(?<leadQ>' + $qWs + ')' + $esc + '(?<trailIQ>' + $qWs + ')\k<iq>(?<trailQ>' + $qWs + ')|' + $esc + '(?<trailQ>' + $qWs + '))\k<q>|(?<schemeU>(?:Bearer|Basic|Token|ApiKey|Digest)' + $qWsPlus + ')(?:(?<tq>\\{0,3}["''])(?<leadU>' + $qWs + ')' + $esc + '(?<trailU>' + $qWs + ')\k<tq>|' + $esc + $trailBoundary + '))',
                {
                    param($m)
                    if ($m.Groups['q'].Success) {
                        $q = $m.Groups['q'].Value
                        if ($m.Groups['iq'].Success) {
                            $iq = $m.Groups['iq'].Value
                            return $m.Groups['prefix'].Value + $q + $m.Groups['schemeQ'].Value + $iq + $m.Groups['leadQ'].Value + $Replacement + $m.Groups['trailIQ'].Value + $iq + $m.Groups['trailQ'].Value + $q
                        }
                        return $m.Groups['prefix'].Value + $q + $m.Groups['schemeQ'].Value + $Replacement + $m.Groups['trailQ'].Value + $q
                    }
                    $tq = $m.Groups['tq'].Value
                    $leadU = $m.Groups['leadU'].Value
                    $trailU = $m.Groups['trailU'].Value
                    return $m.Groups['prefix'].Value + $m.Groups['schemeU'].Value + $tq + $leadU + $Replacement + $trailU + $tq
                }
            )
            $sanitized = [regex]::Replace(
                $sanitized,
                '(?i)((?<![a-z0-9+.\-])[a-z][a-z0-9+.\-]*:(?:\\{0,3}/){2}[^/\\\s:@]+:)' + $esc + '(?=@)',
                {
                    param($m)
                    return $m.Groups[1].Value + $Replacement
                }
            )
        }
    }

    return $sanitized
}

function Protect-QaSecretText {
    param(
        [AllowEmptyString()][string]$Text = '',
        [string[]]$Secrets = @(),
        [string]$Replacement = '<REDACTED>'
    )

    if ([string]::IsNullOrEmpty($Text)) {
        return $Text
    }

    $longVals = @($Secrets | Where-Object { -not [string]::IsNullOrEmpty($_) -and $_.Length -ge 4 })
    $shortVals = @($Secrets | Where-Object { -not [string]::IsNullOrEmpty($_) -and $_.Length -lt 4 })
    return Invoke-QaSecretRedaction -Text $Text -Secrets $longVals -ShortSecrets $shortVals -Replacement $Replacement -RedactGenericPatterns
}

function Protect-QaObjectSecrets {
    param(
        [AllowNull()]$InputObject,
        [string[]]$Secrets = @(),
        [int]$Depth = 0,
        [int]$MaxDepth = 16,
        [switch]$InsideSensitiveContext
    )

    if ($null -eq $InputObject) {
        return $null
    }
    if ($Depth -gt $MaxDepth) {
        return '<REDACTED_MAX_DEPTH>'
    }
    if ($InputObject -is [string]) {
        if ($InsideSensitiveContext) {
            if ([string]::IsNullOrEmpty($InputObject)) {
                return ''
            }
            return '<REDACTED>'
        }
        return Protect-QaSecretText -Text $InputObject -Secrets $Secrets
    }
    if ($InputObject.GetType().IsPrimitive -or $InputObject -is [decimal] -or $InputObject -is [datetime] -or $InputObject -is [datetimeoffset] -or $InputObject -is [guid] -or $InputObject -is [timespan] -or $InputObject -is [enum]) {
        return $InputObject
    }
    if ($InputObject -is [byte[]] -or $InputObject -is [char[]]) {
        if ($InsideSensitiveContext) {
            if ($InputObject.Length -eq 0) {
                return ,@()
            }
            return '<REDACTED>'
        }
    }
    if ($InputObject -is [System.Uri]) {
        if ($InsideSensitiveContext) { return '<REDACTED>' }
        return Protect-QaSecretText -Text $InputObject.OriginalString -Secrets $Secrets
    }
    if ($InputObject -is [System.IO.FileSystemInfo]) {
        if ($InsideSensitiveContext) { return '<REDACTED>' }
        return Protect-QaSecretText -Text $InputObject.FullName -Secrets $Secrets
    }
    if ($InputObject -is [System.Exception] -or $InputObject -is [System.Management.Automation.ErrorRecord]) {
        if ($InsideSensitiveContext) { return '<REDACTED>' }
        return Protect-QaSecretText -Text $InputObject.ToString() -Secrets $Secrets
    }
    $sensitiveKeyPattern = '^(?i)(?:password|dbPassword|db_password|adminPassword|admin_password|token|accessToken|access_token|refreshToken|refresh_token|tokenSecret|token_secret|authToken|auth_token|apiKey|api_key|secretKey|secret_key|secret|clientSecret|client_secret|(?:Proxy-)?Authorization|Espo-Authorization(?:-By-Token|-Token-Secret)?|X-Api-Key|Cookie|Set-Cookie)$'
    $redactSensitiveValue = $null
    $redactSensitiveValue = {
        param([string]$KeyName, $Val, [int]$ItemDepth)
        if ($null -eq $Val) {
            return $null
        }
        if ($ItemDepth -gt $MaxDepth) {
            return '<REDACTED_MAX_DEPTH>'
        }
        if ($Val -is [string]) {
            if ([string]::IsNullOrEmpty($Val)) {
                return ''
            }
            if ($KeyName -imatch '^(?:Proxy-)?Authorization$' -and $Val -match '^(?i)(Basic|Bearer|Token|ApiKey|Digest)\s+\S') {
                return ($Matches[1] + ' <REDACTED>')
            }
            return '<REDACTED>'
        }
        if ($Val -is [byte[]] -or $Val -is [char[]]) {
            if ($Val.Length -eq 0) {
                return ,@()
            }
            return '<REDACTED>'
        }
        if ($Val -is [System.Collections.IDictionary] -or $Val -is [PSCustomObject]) {
            return Protect-QaObjectSecrets -InputObject $Val -Secrets $Secrets -Depth $ItemDepth -MaxDepth $MaxDepth -InsideSensitiveContext
        }
        if ($Val -is [System.Collections.IEnumerable]) {
            $redactedList = [System.Collections.Generic.List[object]]::new()
            foreach ($item in $Val) {
                $redactedList.Add((& $redactSensitiveValue $KeyName $item ($ItemDepth + 1)))
            }
            return ,($redactedList.ToArray())
        }
        return '<REDACTED>'
    }
    $redactKeyValue = {
        param([string]$KeyName, $Val)
        if ($KeyName -match $sensitiveKeyPattern) {
            $redactedVal = & $redactSensitiveValue $KeyName $Val ($Depth + 1)
            if ($redactedVal -is [System.Array]) {
                return ,$redactedVal
            }
            return $redactedVal
        }
        $normalVal = Protect-QaObjectSecrets -InputObject $Val -Secrets $Secrets -Depth ($Depth + 1) -MaxDepth $MaxDepth -InsideSensitiveContext:$InsideSensitiveContext
        if ($normalVal -is [System.Array]) {
            return ,$normalVal
        }
        return $normalVal
    }

    if ($InputObject -is [System.Collections.IDictionary]) {
        $cloneDict = [ordered]@{}
        foreach ($key in $InputObject.Keys) {
            $safeKey = if ($key -is [string]) {
                Protect-QaSecretText -Text $key -Secrets $Secrets
            }
            else {
                Protect-QaObjectSecrets -InputObject $key -Secrets $Secrets -Depth ($Depth + 1) -MaxDepth $MaxDepth
            }
            $keyStr = if ($key -is [string]) { $key } else { [string]$key }
            $cloneDict[$safeKey] = & $redactKeyValue $keyStr $InputObject[$key]
        }
        return $cloneDict
    }
    if ($InputObject -is [System.Collections.IEnumerable]) {
        $cloneList = [System.Collections.Generic.List[object]]::new()
        foreach ($elem in $InputObject) {
            $cloneList.Add((Protect-QaObjectSecrets -InputObject $elem -Secrets $Secrets -Depth ($Depth + 1) -MaxDepth $MaxDepth -InsideSensitiveContext:$InsideSensitiveContext))
        }
        return ,($cloneList.ToArray())
    }
    if ($InputObject -is [PSCustomObject]) {
        $cloneObj = [ordered]@{}
        foreach ($prop in $InputObject.PSObject.Properties) {
            $rawPropName = [string]$prop.Name
            $safePropName = Protect-QaSecretText -Text $rawPropName -Secrets $Secrets
            $cloneObj[$safePropName] = & $redactKeyValue $rawPropName $prop.Value
        }
        return [PSCustomObject]$cloneObj
    }
    if ($InsideSensitiveContext) {
        return '<REDACTED>'
    }
    return Protect-QaSecretText -Text ([string]$InputObject) -Secrets $Secrets
}

function Get-QaLogTailSafe {
    param(
        [Parameter(Mandatory = $true)][string]$Path,
        [int]$TailLines = 30
    )

    if ($TailLines -lt 0) {
        throw "Parameter -TailLines must be >= 0 (got $TailLines)."
    }
    if ($TailLines -eq 0 -or [string]::IsNullOrWhiteSpace($Path) -or -not (Test-Path -LiteralPath $Path -PathType Leaf)) {
        return ''
    }

    try {
        $maxTailBytes = [int64]2097152
        $share = [System.IO.FileShare]::ReadWrite -bor [System.IO.FileShare]::Delete
        $fs = [System.IO.File]::Open($Path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, $share)
        try {
            $wasTruncated = ($fs.Length -gt $maxTailBytes)
            if ($wasTruncated) {
                $null = $fs.Seek(-$maxTailBytes, [System.IO.SeekOrigin]::End)
            }
            $sr = [System.IO.StreamReader]::new($fs, [System.Text.Encoding]::UTF8, (-not $wasTruncated))
            try {
                $content = $sr.ReadToEnd()
            }
            finally {
                $sr.Dispose()
            }
        }
        finally {
            $fs.Dispose()
        }

        if ([string]::IsNullOrEmpty($content)) {
            return ''
        }

        if ($wasTruncated) {
            $firstNl = $content.IndexOf("`n")
            if ($firstNl -ge 0 -and $firstNl -lt ($content.Length - 1)) {
                $content = $content.Substring($firstNl + 1)
            }
        }

        $trimmedTail = $content -replace "(?:`r?`n[ \t]*)+\z", ''
        if ([string]::IsNullOrWhiteSpace($trimmedTail)) {
            return ''
        }
        $lines = @($trimmedTail -split "`r?`n")
        if ($lines.Count -gt $TailLines) {
            $lines = @($lines | Select-Object -Last $TailLines)
        }
        return ($lines -join "`n").Trim()
    }
    catch {
        return ''
    }
}

function Get-QaRepoBuildFingerprint {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot)
    )

    $headSha = ''
    $treeHash = ''
    $dirtyLines = @()
    $headOk = $false
    $treeOk = $false
    $statusOk = $false
    $gitOk = $false

    $statusPathspecs = @(Get-QaOverlayPathspecs) + @('client/', 'composer.lock')

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $headOut = @(& git -C $RepoRoot rev-parse --verify 'HEAD^{commit}' 2>$null)
        if ($LASTEXITCODE -eq 0 -and $headOut.Count -gt 0) {
            $headSha = ([string]$headOut[0]).Trim()
            if (-not [string]::IsNullOrWhiteSpace($headSha)) {
                $headOk = $true
            }
        }
        $treeOut = @(& git -C $RepoRoot rev-parse --verify 'HEAD^{tree}' 2>$null)
        if ($LASTEXITCODE -eq 0 -and $treeOut.Count -gt 0) {
            $treeHash = ([string]$treeOut[0]).Trim()
            if (-not [string]::IsNullOrWhiteSpace($treeHash)) {
                $treeOk = $true
            }
        }
        $statusOut = @(& git -C $RepoRoot -c core.quotepath=false status --porcelain -uall -- @statusPathspecs 2>$null)
        if ($LASTEXITCODE -eq 0) {
            $statusOk = $true
            $dirtyLines = @($statusOut | ForEach-Object { $_.ToString() } | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Sort-Object)
        }
        $gitOk = $headOk -and $treeOk -and $statusOk
    }
    catch {
        $gitOk = $false
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    $getFileSha256 = {
        param([string]$FilePath)
        if (-not (Test-Path -LiteralPath $FilePath -PathType Leaf)) {
            return ''
        }
        $hasher = [System.Security.Cryptography.SHA256]::Create()
        $fs = [System.IO.File]::OpenRead($FilePath)
        try {
            return ([System.BitConverter]::ToString($hasher.ComputeHash($fs))).Replace('-', '').ToLowerInvariant()
        }
        finally {
            $fs.Dispose()
            $hasher.Dispose()
        }
    }

    $dirtyAppInstall = ($dirtyLines.Count -gt 0)
    $dirtySig = ''
    if ($dirtyAppInstall) {
        $dirtyDigestEntries = [System.Collections.Generic.List[string]]::new()
        foreach ($dl in $dirtyLines) {
            $relEntry = if ($dl.Length -ge 4) { $dl.Substring(3) } else { '' }
            if ($relEntry -match ' -> ') {
                $relEntry = ($relEntry -split ' -> ', 2)[1]
            }
            $relClean = $relEntry.Trim().Trim('"').Replace('/', '\')
            $contentTag = '<missing-path>'
            if (-not [string]::IsNullOrWhiteSpace($relClean)) {
                $absDirty = Join-Path $RepoRoot $relClean
                if (Test-Path -LiteralPath $absDirty -PathType Leaf) {
                    $contentTag = & $getFileSha256 $absDirty
                }
                elseif (Test-Path -LiteralPath $absDirty -PathType Container) {
                    $contentTag = '<dir>'
                }
                else {
                    $contentTag = '<deleted>'
                }
            }
            $dirtyDigestEntries.Add("${dl}|${contentTag}")
        }
        $sha = [System.Security.Cryptography.SHA256]::Create()
        try {
            $bytes = [System.Text.Encoding]::UTF8.GetBytes(($dirtyDigestEntries -join "`n"))
            $dirtySig = ([System.BitConverter]::ToString($sha.ComputeHash($bytes))).Replace('-', '').ToLowerInvariant()
        }
        finally {
            $sha.Dispose()
        }
    }

    $composerLockPath = Join-Path $RepoRoot 'composer.lock'
    $vendorInstalledPath = Join-Path $RepoRoot 'vendor\composer\installed.json'
    $composerLockHash = & $getFileSha256 $composerLockPath
    $vendorInstalledHash = & $getFileSha256 $vendorInstalledPath
    $composerLockMtimeUtc = if (Test-Path -LiteralPath $composerLockPath -PathType Leaf) {
        (Get-Item -LiteralPath $composerLockPath).LastWriteTimeUtc.ToString('o')
    } else { '' }
    $vendorInstalledMtimeUtc = if (Test-Path -LiteralPath $vendorInstalledPath -PathType Leaf) {
        (Get-Item -LiteralPath $vendorInstalledPath).LastWriteTimeUtc.ToString('o')
    } else { '' }

    return [PSCustomObject]@{
        GitAvailable            = $gitOk
        HeadSha                 = $headSha
        TreeHash                = $treeHash
        DirtyAppInstall         = $dirtyAppInstall
        DirtySignature          = $dirtySig
        DirtyPaths              = @($dirtyLines)
        ComposerLockHash        = $composerLockHash
        ComposerLockMtimeUtc    = $composerLockMtimeUtc
        VendorInstalledHash     = $vendorInstalledHash
        VendorInstalledMtimeUtc = $vendorInstalledMtimeUtc
    }
}

function Get-QaDirtyOverlayPaths {
    param(
        [string]$RepoRoot = (Get-QaRepoRoot)
    )

    $rawLines = [System.Collections.Generic.List[string]]::new()
    $relPaths = [System.Collections.Generic.List[string]]::new()
    $seen = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)

    $overlaySpecs = @(Get-QaOverlayPathspecs)
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    $gitOut = @()
    $gitExit = 0
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $gitOut = @(& git -C $RepoRoot -c core.quotepath=false status --porcelain -uall -- @overlaySpecs 2>&1)
        $gitExit = $LASTEXITCODE
    }
    catch {
        throw "Failed to inspect dirty overlay paths in '$RepoRoot' via git status: $($_.Exception.Message)"
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    if ($gitExit -ne 0) {
        $errDetail = (($gitOut | ForEach-Object { $_.ToString() }) -join ' ').Trim()
        throw "Failed to inspect dirty overlay paths in '$RepoRoot' via git status (exit=$gitExit): $errDetail"
    }

    foreach ($item in $gitOut) {
        if ($item -is [System.Management.Automation.ErrorRecord]) { continue }
        $line = $item.ToString()
        if ([string]::IsNullOrWhiteSpace($line) -or $line.Length -lt 4) { continue }
        $rawLines.Add($line)
        $pathPart = $line.Substring(3)
        $candidates = if ($pathPart -match ' -> ') { $pathPart -split ' -> ', 2 } else { @($pathPart) }
        foreach ($cand in $candidates) {
            $p = $cand.Trim().Trim('"').Replace('\', '/')
            if ([string]::IsNullOrWhiteSpace($p)) { continue }
            if (Test-QaOverlayPath -Path $p) {
                if ($seen.Add($p)) {
                    $relPaths.Add($p)
                }
            }
        }
    }

    return [PSCustomObject]@{
        HasDirty = ($relPaths.Count -gt 0)
        Paths    = @($relPaths)
        RawLines = @($rawLines)
    }
}

function Test-QaBuildPackageStale {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRootPath,
        [Parameter(Mandatory = $true)][string]$PackageDirPath
    )

    $pkgAppDir = Join-Path $PackageDirPath 'application'
    $requiredFiles = @(
        'bootstrap.php',
        'vendor\autoload.php',
        'install\core\Installer.php',
        'application\Espo\Resources\defaults\config.php',
        'public\api\v1\index.php'
    )
    if (-not (Test-Path -LiteralPath $pkgAppDir -PathType Container)) {
        return $true
    }
    foreach ($rel in $requiredFiles) {
        if (-not (Test-Path -LiteralPath (Join-Path $PackageDirPath $rel) -PathType Leaf)) {
            return $true
        }
    }

    $metaPath = Join-Path $PackageDirPath '.qa-build-meta.json'
    if (-not (Test-Path -LiteralPath $metaPath -PathType Leaf)) {
        return $true
    }

    $meta = $null
    try {
        $meta = Get-Content -LiteralPath $metaPath -Raw -Encoding UTF8 | ConvertFrom-Json
    }
    catch {
        return $true
    }

    if (
        $null -eq $meta -or
        -not $meta.PSObject.Properties['headSha'] -or
        -not $meta.PSObject.Properties['builtAtUtc'] -or
        -not $meta.PSObject.Properties['dirtyAppInstall'] -or
        ($meta.dirtyAppInstall -isnot [bool]) -or
        -not $meta.PSObject.Properties['isOverlay'] -or
        ($meta.isOverlay -isnot [bool]) -or
        $meta.isOverlay
    ) {
        return $true
    }

    $builtAtUtc = [DateTime]::MinValue
    $parsedTime = $false
    if ($meta.builtAtUtc -is [DateTime]) {
        $dtVal = [DateTime]$meta.builtAtUtc
        $builtAtUtc = if ($dtVal.Kind -eq [DateTimeKind]::Unspecified) {
            [DateTime]::SpecifyKind($dtVal, [DateTimeKind]::Utc)
        }
        else {
            $dtVal.ToUniversalTime()
        }
        $parsedTime = $true
    }
    else {
        $parsedTime = [DateTime]::TryParse(
            [string]$meta.builtAtUtc,
            [System.Globalization.CultureInfo]::InvariantCulture,
            [System.Globalization.DateTimeStyles]::RoundtripKind,
            [ref]$builtAtUtc
        )
        if ($parsedTime) {
            $builtAtUtc = $builtAtUtc.ToUniversalTime()
        }
    }
    if (-not $parsedTime) {
        return $true
    }

    $currentFp = Get-QaRepoBuildFingerprint -RepoRoot $RepoRootPath
    if ($currentFp.GitAvailable) {
        if ([string]$meta.headSha -ne $currentFp.HeadSha) {
            return $true
        }
        if (
            -not [string]::IsNullOrWhiteSpace($currentFp.TreeHash) -and
            (-not $meta.PSObject.Properties['treeHash'] -or ($meta.treeHash -isnot [string]) -or [string]$meta.treeHash -ne $currentFp.TreeHash)
        ) {
            return $true
        }
        if ([bool]$meta.dirtyAppInstall -ne $currentFp.DirtyAppInstall) {
            return $true
        }
        if (
            -not $meta.PSObject.Properties['dirtySignature'] -or
            ($meta.dirtySignature -isnot [string]) -or
            [string]$meta.dirtySignature -ne $currentFp.DirtySignature
        ) {
            return $true
        }
    }
    elseif ([string]$meta.headSha -ne 'unknown') {
        # Package was stamped from a git repo, but git fingerprinting failed now — fail closed and rebuild.
        return $true
    }

    if (
        -not $meta.PSObject.Properties['composerLockHash'] -or
        [string]$meta.composerLockHash -ne $currentFp.ComposerLockHash
    ) {
        return $true
    }
    if (
        -not $meta.PSObject.Properties['vendorInstalledHash'] -or
        [string]$meta.vendorInstalledHash -ne $currentFp.VendorInstalledHash
    ) {
        return $true
    }

    foreach ($srcRel in @('application', 'custom\Espo\Modules', 'install', 'public', 'client', 'html', 'bin')) {
        $srcDir = Join-Path $RepoRootPath $srcRel
        if (-not (Test-Path -LiteralPath $srcDir -PathType Container)) {
            continue
        }
        $newer = Get-ChildItem -LiteralPath $srcDir -Recurse -File -ErrorAction SilentlyContinue |
            Where-Object { $_.LastWriteTimeUtc -gt $builtAtUtc } |
            Select-Object -First 1
        if ($null -ne $newer) {
            return $true
        }
    }

    $watchedFiles = @(
        'composer.lock',
        'vendor\composer\installed.json'
    ) + @(Get-QaOverlayPathspecs | Where-Object { -not $_.EndsWith('/') })
    foreach ($relFile in $watchedFiles) {
        $fileSrc = Join-Path $RepoRootPath $relFile
        if (Test-Path -LiteralPath $fileSrc -PathType Leaf) {
            if ((Get-Item -LiteralPath $fileSrc).LastWriteTimeUtc -gt $builtAtUtc) {
                return $true
            }
        }
    }

    return $false
}

function Enter-QaLiveBuildLock {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$EspoVersion,
        [string]$CallerName = 'QA script',
        [string]$RunId = ''
    )

    $lockPath = Join-Path $RepoRoot "build\.qa-live-build-$EspoVersion.lock"
    $lockParent = Split-Path -Parent $lockPath
    if (-not [string]::IsNullOrWhiteSpace($lockParent) -and -not (Test-Path -LiteralPath $lockParent -PathType Container)) {
        New-Item -ItemType Directory -Path $lockParent -Force | Out-Null
    }

    $stream = $null
    try {
        $stream = [System.IO.File]::Open(
            $lockPath,
            [System.IO.FileMode]::OpenOrCreate,
            [System.IO.FileAccess]::ReadWrite,
            [System.IO.FileShare]::None
        )
        $lockBytes = [System.Text.Encoding]::UTF8.GetBytes("pid=$PID caller=$CallerName runId=$RunId`n")
        $stream.SetLength(0)
        $stream.Write($lockBytes, 0, $lockBytes.Length)
        $stream.Flush()
    }
    catch {
        if ($null -ne $stream) {
            try { $stream.Dispose() } catch {}
        }
        $ex = $_.Exception
        $innerEx = if ($null -ne $ex.InnerException) { $ex.InnerException } else { $ex }
        $isLockContention = ($innerEx -is [System.IO.IOException]) -and (
            ($innerEx.HResult -eq -2147024864) -or
            ($innerEx.HResult -eq -2147024863) -or
            ($innerEx.Message -match '(?i)being used by another process|sharing violation|lock violation|Resource temporarily unavailable')
        )
        if ($isLockContention) {
            throw "Another QA process holds the live build lock '$lockPath'. Wait for it to finish before running $CallerName ($($innerEx.Message))."
        }
        throw "Failed to acquire live build lock '$lockPath' for $CallerName ($($innerEx.GetType().Name): $($innerEx.Message))."
    }

    return [PSCustomObject]@{
        LockPath = $lockPath
        Stream   = $stream
    }
}

function Exit-QaLiveBuildLock {
    param(
        [AllowNull()]$LockHandle
    )

    if ($null -eq $LockHandle) {
        return
    }
    $stream = if ($LockHandle.PSObject.Properties['Stream']) { $LockHandle.Stream } else { $null }
    if ($null -ne $stream) {
        try {
            $relBytes = [System.Text.Encoding]::UTF8.GetBytes("released pid=$PID`n")
            $stream.SetLength(0)
            $stream.Write($relBytes, 0, $relBytes.Length)
            $stream.Flush()
        }
        catch {}
        try { $stream.Dispose() } catch {}
        $LockHandle.Stream = $null
    }
}

function Restore-QaInterruptedHeadBackup {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$EspoVersion,
        [int]$CurrentPid = $PID
    )

    $buildRoot = Join-Path $RepoRoot 'build'
    $liveBuildDir = Join-Path $buildRoot "EspoCRM-$EspoVersion"
    $restoredFrom = ''
    $removedBackups = [System.Collections.Generic.List[string]]::new()

    if (-not (Test-Path -LiteralPath $buildRoot -PathType Container)) {
        return [PSCustomObject]@{
            Recovered      = $false
            RestoredFrom   = ''
            RemovedBackups = @()
        }
    }

    $backups = @(Get-ChildItem -LiteralPath $buildRoot -Directory -Filter "EspoCRM-$EspoVersion.qa-head-backup-*" -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTimeUtc -Descending)

    # First pass: fail fast if any backup belongs to an active concurrent QA process so we never clobber an in-flight swap.
    foreach ($bDir in $backups) {
        $ownerPid = 0
        if ($bDir.Name -match '-p(\d+)-') {
            [void][int]::TryParse($Matches[1], [ref]$ownerPid)
        }
        if ($ownerPid -gt 0 -and $ownerPid -ne $CurrentPid) {
            $ownerProc = Get-Process -Id $ownerPid -ErrorAction SilentlyContinue
            if ($null -ne $ownerProc) {
                throw "Active QA build swap in progress by PID $ownerPid ('$($bDir.Name)'). Refusing to overwrite '$liveBuildDir' concurrently; wait for that run to finish."
            }
        }
    }

    foreach ($bDir in $backups) {
        $isValid = (Test-Path -LiteralPath (Join-Path $bDir.FullName 'bootstrap.php') -PathType Leaf) -and
            (Test-Path -LiteralPath (Join-Path $bDir.FullName 'application\Espo\Resources\defaults\config.php') -PathType Leaf)
        if ([string]::IsNullOrWhiteSpace($restoredFrom) -and $isValid) {
            if (Test-Path -LiteralPath $liveBuildDir) {
                Remove-QaDirectorySafe -Path $liveBuildDir
            }
            Move-QaDirectorySafe -SourceDir $bDir.FullName -DestinationDir $liveBuildDir
            $restoredFrom = $bDir.Name
        }
        else {
            Remove-QaDirectorySafe -Path $bDir.FullName
            $removedBackups.Add($bDir.Name)
        }
    }

    return [PSCustomObject]@{
        Recovered      = (-not [string]::IsNullOrWhiteSpace($restoredFrom))
        RestoredFrom   = $restoredFrom
        RemovedBackups = @($removedBackups)
    }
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
        [string[]]$RedactSecrets = @(),
        [string[]]$DumpDatabases = @(),
        [string[]]$ExtraLogDirs = @(),
        [string[]]$ExtraFiles = @(),
        [hashtable]$Metadata = @{},
        [switch]$IncludeLegacyBuildTestLogs,
        [ValidateRange(1, 2147483647)][int64]$MaxRedactBytes = 20971520
    )

    $artifactDir = Join-Path $ArtifactsRoot $RunId
    New-Item -ItemType Directory -Path $artifactDir -Force | Out-Null

    $collected = [System.Collections.Generic.List[string]]::new()
    $copyWarnings = [System.Collections.Generic.List[string]]::new()
    $artifactSecrets = @(@($DbPassword) + @($RedactSecrets) | Where-Object { -not [string]::IsNullOrEmpty($_) })
    $usedArtifactRelPaths = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    # Reserve manifest.json and top-level artifact subdirectories so ExtraFiles can never clobber them.
    foreach ($reservedRoot in @('manifest.json', 'junit', 'espo-test-logs', 'espo-install-logs')) {
        [void]$usedArtifactRelPaths.Add($reservedRoot)
    }

    $resolveUniqueArtifactTarget = {
        param(
            [string]$SubDir,
            [string]$FileName
        )

        $cleanSub = if ([string]::IsNullOrWhiteSpace($SubDir)) { '' } else { $SubDir.Trim('\', '/') }
        $stem = [System.IO.Path]::GetFileNameWithoutExtension($FileName)
        $ext = [System.IO.Path]::GetExtension($FileName)
        $candName = $FileName
        $candRel = if ($cleanSub -ne '') { "$cleanSub/$candName" } else { $candName }
        $suffixIdx = 2
        while (-not $usedArtifactRelPaths.Add($candRel)) {
            if ([string]::IsNullOrEmpty($stem) -and -not [string]::IsNullOrEmpty($ext)) {
                # Preserve dotfile extension (e.g., .env -> .2.env) so type/redaction detection never breaks.
                $candName = ".${suffixIdx}${ext}"
            }
            elseif ([string]::IsNullOrEmpty($stem)) {
                $candName = "${FileName}-${suffixIdx}"
            }
            else {
                $candName = "${stem}-${suffixIdx}${ext}"
            }
            $candRel = if ($cleanSub -ne '') { "$cleanSub/$candName" } else { $candName }
            $suffixIdx++
        }
        $destFull = if ($cleanSub -ne '') {
            Join-Path (Join-Path $artifactDir ($cleanSub -replace '/', '\')) $candName
        }
        else {
            Join-Path $artifactDir $candName
        }
        return [PSCustomObject]@{
            DestPath      = $destFull
            RelativeLabel = $candRel
        }
    }

    $textArtifactExtensions = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($tExt in @('.xml', '.log', '.txt', '.json', '.out', '.err', '.md', '.csv', '.sql', '.ini', '.conf', '.yml', '.yaml', '.env')) {
        [void]$textArtifactExtensions.Add($tExt)
    }

    $removeUnredactedFailClosed = {
        param([string]$TargetPath)
        for ($delTry = 0; $delTry -lt 2; $delTry++) {
            try {
                if (Test-Path -LiteralPath $TargetPath -PathType Leaf) {
                    [System.IO.File]::SetAttributes($TargetPath, [System.IO.FileAttributes]::Normal)
                }
            }
            catch {}
            Remove-Item -LiteralPath $TargetPath -Force -ErrorAction SilentlyContinue
            if (-not (Test-Path -LiteralPath $TargetPath -PathType Leaf)) {
                return $true
            }
            if ($delTry -eq 0) {
                Start-Sleep -Milliseconds 50
            }
        }
        return (-not (Test-Path -LiteralPath $TargetPath -PathType Leaf))
    }

    $redactCopiedArtifactFile = {
        param(
            [string]$DestPath,
            [string]$SourceExtension = ''
        )

        if (-not (Test-Path -LiteralPath $DestPath -PathType Leaf)) {
            return $false
        }
        $ext = if (-not [string]::IsNullOrEmpty($SourceExtension)) { $SourceExtension } else { [System.IO.Path]::GetExtension($DestPath) }
        if (-not $textArtifactExtensions.Contains($ext)) {
            return $true
        }
        $fileInfo = Get-Item -LiteralPath $DestPath -Force -ErrorAction SilentlyContinue
        if ($null -eq $fileInfo) {
            $deletedNullInfo = & $removeUnredactedFailClosed $DestPath
            if (-not $deletedNullInfo) {
                $copyWarnings.Add("CRITICAL: failed to inspect artifact '$DestPath' (Get-Item returned null) and could not delete potentially unredacted file; excluded from manifest.")
            }
            else {
                $copyWarnings.Add("Failed to inspect artifact '$DestPath' (Get-Item returned null); removed unredacted copy fail-closed.")
            }
            return $false
        }
        if ($fileInfo.Length -le 0) {
            return $true
        }
        if ($fileInfo.Length -gt $MaxRedactBytes) {
            # Fail-closed on oversized text artifacts: never leave >MaxRedactBytes raw unredacted bytes on disk.
            try {
                $tailBytesToRead = [int64][Math]::Min([int64]$MaxRedactBytes, [int64]262144)
                $rawTail = ''
                $didSeekMidFile = $false
                $fsOver = [System.IO.File]::Open($DestPath, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare]::ReadWrite)
                try {
                    if ($fsOver.Length -gt $tailBytesToRead) {
                        $null = $fsOver.Seek(-$tailBytesToRead, [System.IO.SeekOrigin]::End)
                        $didSeekMidFile = $true
                    }
                    $srOver = [System.IO.StreamReader]::new($fsOver, [System.Text.Encoding]::UTF8, $false)
                    try {
                        $rawTail = $srOver.ReadToEnd()
                    }
                    finally {
                        $srOver.Dispose()
                    }
                }
                finally {
                    $fsOver.Dispose()
                }
                if ($didSeekMidFile -and -not [string]::IsNullOrEmpty($rawTail)) {
                    # Drop the leading partial line after seeking into the middle of a file so neither
                    # split multi-byte UTF-8 sequences nor split key=secret/Bearer prefixes can leak.
                    $firstNl = $rawTail.IndexOf("`n")
                    if ($firstNl -ge 0 -and ($firstNl + 1) -lt $rawTail.Length) {
                        $rawTail = $rawTail.Substring($firstNl + 1)
                    }
                    else {
                        $rawTail = ''
                    }
                }
                $clearOverMask = [System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System
                if (($fileInfo.Attributes -band $clearOverMask) -ne 0) {
                    $newOverAttrs = $fileInfo.Attributes -band (-bnot $clearOverMask)
                    [System.IO.File]::SetAttributes($DestPath, $(if ($newOverAttrs -eq 0) { [System.IO.FileAttributes]::Normal } else { $newOverAttrs }))
                }
                if ($ext -ieq '.xml') {
                    $safeXmlTail = (Protect-QaSecretText -Text $rawTail -Secrets $artifactSecrets -Replacement '[REDACTED]') -replace '[\x00-\x08\x0B\x0C\x0E-\x1F]', ''
                    $stubDoc = [System.Xml.XmlDocument]::new()
                    $stubDoc.XmlResolver = $null
                    $stubDecl = $stubDoc.CreateXmlDeclaration('1.0', 'UTF-8', $null)
                    [void]$stubDoc.AppendChild($stubDecl)
                    $stubRoot = $stubDoc.CreateElement('truncatedArtifact')
                    $stubRoot.SetAttribute('originalBytes', [string]$fileInfo.Length)
                    $stubRoot.SetAttribute('maxRedactBytes', [string]$MaxRedactBytes)
                    $stubTailEl = $stubDoc.CreateElement('redactedTail')
                    $stubTailEl.InnerText = $safeXmlTail
                    [void]$stubRoot.AppendChild($stubTailEl)
                    [void]$stubDoc.AppendChild($stubRoot)
                    $msStub = [System.IO.MemoryStream]::new()
                    try {
                        $swStub = [System.IO.StreamWriter]::new($msStub, [System.Text.UTF8Encoding]::new($false))
                        try {
                            $stubDoc.Save($swStub)
                            $swStub.Flush()
                        }
                        finally { $swStub.Dispose() }
                        [System.IO.File]::WriteAllText($DestPath, [System.Text.Encoding]::UTF8.GetString($msStub.ToArray()), [System.Text.UTF8Encoding]::new($false))
                    }
                    finally { $msStub.Dispose() }
                }
                elseif ($ext -ieq '.json') {
                    $safeJsonTail = Protect-QaSecretText -Text $rawTail -Secrets $artifactSecrets
                    $stubJsonObj = [ordered]@{
                        truncated      = $true
                        reason         = 'oversized_artifact_redacted_fail_closed'
                        originalBytes  = [int64]$fileInfo.Length
                        maxRedactBytes = [int64]$MaxRedactBytes
                        redactedTail   = $safeJsonTail
                    }
                    [System.IO.File]::WriteAllText($DestPath, (ConvertTo-Json -InputObject $stubJsonObj -Depth 6), [System.Text.UTF8Encoding]::new($false))
                }
                else {
                    $safeTextTail = Protect-QaSecretText -Text $rawTail -Secrets $artifactSecrets
                    $stubText = "[TRUNCATED & REDACTED: original artifact ($($fileInfo.Length) bytes) exceeded $MaxRedactBytes byte limit]`n$safeTextTail"
                    [System.IO.File]::WriteAllText($DestPath, $stubText, [System.Text.UTF8Encoding]::new($false))
                }
                $copyWarnings.Add("Truncated and redacted oversized artifact '$DestPath' ($($fileInfo.Length) bytes > $MaxRedactBytes byte limit).")
                return $true
            }
            catch {
                $overDeleted = [bool](& $removeUnredactedFailClosed $DestPath)
                if ($overDeleted) {
                    $copyWarnings.Add("Removed oversized artifact '$DestPath' ($($fileInfo.Length) bytes > $MaxRedactBytes byte limit) after truncation redaction failed: $($_.Exception.Message)")
                }
                else {
                    $copyWarnings.Add("CRITICAL: failed to delete unredacted oversized artifact '$DestPath' ($($fileInfo.Length) bytes > $MaxRedactBytes byte limit) after redaction failed: $($_.Exception.Message)")
                }
                return $false
            }
        }
        try {
            $rawContent = [System.IO.File]::ReadAllText($DestPath, [System.Text.Encoding]::UTF8)
            if ([string]::IsNullOrEmpty($rawContent)) {
                return $true
            }
            $redactedContent = $null
            if ($ext -ieq '.json') {
                $parsedJson = $null
                $jsonOk = $false
                try {
                    $parsedJson = ConvertFrom-Json -InputObject $rawContent -NoEnumerate -ErrorAction Stop
                    $jsonOk = ($null -ne $parsedJson)
                }
                catch {
                    $jsonOk = $false
                }
                if ($jsonOk) {
                    $safeObj = Protect-QaObjectSecrets -InputObject $parsedJson -Secrets $artifactSecrets
                    $redactedContent = ConvertTo-Json -InputObject $safeObj -Depth 20
                }
                else {
                    $redactedContent = Protect-QaSecretText -Text $rawContent -Secrets $artifactSecrets
                }
            }
            elseif ($ext -ieq '.xml') {
                # Redact XML node values (attributes, text, CDATA, comments, PIs) via DOM so generic
                # secret regexes never eat closing tags (e.g., </failure>, ]]>) and break JUnit XML.
                $xmlDomOk = $false
                $xmlDomChanged = $false
                try {
                    $xmlDoc = [System.Xml.XmlDocument]::new()
                    $xmlDoc.PreserveWhitespace = $true
                    $xmlDoc.XmlResolver = $null
                    $xrSettings = [System.Xml.XmlReaderSettings]::new()
                    $xrSettings.DtdProcessing = [System.Xml.DtdProcessing]::Prohibit
                    $xrSettings.XmlResolver = $null
                    $sr = [System.IO.StringReader]::new($rawContent)
                    try {
                        $xr = [System.Xml.XmlReader]::Create($sr, $xrSettings)
                        try {
                            $xmlDoc.Load($xr)
                        }
                        finally {
                            $xr.Dispose()
                        }
                    }
                    finally {
                        $sr.Dispose()
                    }
                    $nodeStack = [System.Collections.Generic.Stack[System.Xml.XmlNode]]::new()
                    $nodeStack.Push($xmlDoc)
                    while ($nodeStack.Count -gt 0) {
                        $curNode = $nodeStack.Pop()
                        if ($curNode.NodeType -eq [System.Xml.XmlNodeType]::Element -and $null -ne $curNode.Attributes) {
                            foreach ($attr in $curNode.Attributes) {
                                $origVal = $attr.Value
                                $newVal = Protect-QaSecretText -Text $origVal -Secrets $artifactSecrets -Replacement '[REDACTED]'
                                if ($newVal -cne $origVal) {
                                    $attr.Value = $newVal
                                    $xmlDomChanged = $true
                                }
                            }
                        }
                        elseif (
                            $curNode.NodeType -eq [System.Xml.XmlNodeType]::Text -or
                            $curNode.NodeType -eq [System.Xml.XmlNodeType]::CDATA -or
                            $curNode.NodeType -eq [System.Xml.XmlNodeType]::Comment -or
                            $curNode.NodeType -eq [System.Xml.XmlNodeType]::ProcessingInstruction
                        ) {
                            $origVal = $curNode.Value
                            $newVal = Protect-QaSecretText -Text $origVal -Secrets $artifactSecrets -Replacement '[REDACTED]'
                            if ($newVal -cne $origVal) {
                                if ($curNode.NodeType -eq [System.Xml.XmlNodeType]::CDATA -and $newVal.Contains(']]>') -and $null -ne $curNode.ParentNode) {
                                    [void]$curNode.ParentNode.ReplaceChild($xmlDoc.CreateTextNode($newVal), $curNode)
                                }
                                else {
                                    $curNode.Value = $newVal
                                }
                                $xmlDomChanged = $true
                            }
                        }
                        if ($curNode.HasChildNodes) {
                            foreach ($childNode in $curNode.ChildNodes) {
                                $nodeStack.Push($childNode)
                            }
                        }
                    }
                    $xmlDomOk = $true
                    if ($xmlDomChanged) {
                        $msXml = [System.IO.MemoryStream]::new()
                        try {
                            $swXml = [System.IO.StreamWriter]::new($msXml, [System.Text.UTF8Encoding]::new($false))
                            try {
                                $xmlDoc.Save($swXml)
                                $swXml.Flush()
                            }
                            finally {
                                $swXml.Dispose()
                            }
                            $redactedContent = [System.Text.Encoding]::UTF8.GetString($msXml.ToArray())
                        }
                        finally {
                            $msXml.Dispose()
                        }
                    }
                }
                catch {
                    $xmlDomOk = $false
                }
                if (-not $xmlDomOk) {
                    $redactedContent = Protect-QaSecretText -Text $rawContent -Secrets $artifactSecrets -Replacement '[REDACTED]'
                }
            }
            else {
                $redactedContent = Protect-QaSecretText -Text $rawContent -Secrets $artifactSecrets
            }
            if ($null -ne $redactedContent -and $redactedContent -cne $rawContent) {
                $clearMask = [System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System
                if (($fileInfo.Attributes -band $clearMask) -ne 0) {
                    $newAttrs = $fileInfo.Attributes -band (-bnot $clearMask)
                    [System.IO.File]::SetAttributes($DestPath, $(if ($newAttrs -eq 0) { [System.IO.FileAttributes]::Normal } else { $newAttrs }))
                }
                [System.IO.File]::WriteAllText($DestPath, $redactedContent, [System.Text.UTF8Encoding]::new($false))
            }
            return $true
        }
        catch {
            $normDeleted = [bool](& $removeUnredactedFailClosed $DestPath)
            if ($normDeleted) {
                $copyWarnings.Add("Failed to redact artifact '$DestPath' (removed unredacted copy fail-closed): $($_.Exception.Message)")
            }
            else {
                $copyWarnings.Add("CRITICAL: failed to delete unredacted artifact '$DestPath' after redaction failed: $($_.Exception.Message)")
            }
            return $false
        }
    }

    $normalizeCopiedArtifactAttrs = {
        param([string]$FilePath)
        try {
            $fi = Get-Item -LiteralPath $FilePath -Force -ErrorAction SilentlyContinue
            if ($null -ne $fi) {
                $mask = [System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System
                if (($fi.Attributes -band $mask) -ne 0) {
                    $cleaned = $fi.Attributes -band (-bnot $mask)
                    [System.IO.File]::SetAttributes($FilePath, $(if ($cleaned -eq 0) { [System.IO.FileAttributes]::Normal } else { $cleaned }))
                }
            }
        }
        catch {}
    }

    $copyArtifactFile = {
        param(
            [string]$SourcePath,
            [string]$DestPath,
            [string]$RelativeLabel
        )

        $srcExt = [System.IO.Path]::GetExtension($SourcePath)
        $destParent = Split-Path -Parent $DestPath
        if (-not [string]::IsNullOrWhiteSpace($destParent)) {
            New-Item -ItemType Directory -Path $destParent -Force | Out-Null
        }

        try {
            Copy-Item -LiteralPath $SourcePath -Destination $DestPath -Force -ErrorAction Stop
            & $normalizeCopiedArtifactAttrs $DestPath
            $redactedOk = [bool](& $redactCopiedArtifactFile $DestPath $srcExt)
            if ($redactedOk -and (Test-Path -LiteralPath $DestPath -PathType Leaf)) {
                $collected.Add($RelativeLabel)
            }
            return
        }
        catch {
            # Fallback for files currently held open for writing (e.g., live MariaDB error log).
            try {
                if (Test-Path -LiteralPath $DestPath -PathType Leaf) {
                    try { [System.IO.File]::SetAttributes($DestPath, [System.IO.FileAttributes]::Normal) } catch {}
                }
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
                & $normalizeCopiedArtifactAttrs $DestPath
                $redactedOk = [bool](& $redactCopiedArtifactFile $DestPath $srcExt)
                if ($redactedOk -and (Test-Path -LiteralPath $DestPath -PathType Leaf)) {
                    $collected.Add($RelativeLabel)
                }
                return
            }
            catch {
                $copyErrMsg = $_.Exception.Message
                if (Test-Path -LiteralPath $DestPath -PathType Leaf) {
                    $cleanedPartial = & $removeUnredactedFailClosed $DestPath
                    if (-not $cleanedPartial) {
                        $copyWarnings.Add("CRITICAL: failed to copy '$SourcePath' -> '$RelativeLabel' ($copyErrMsg) and could not delete partial unredacted artifact '$DestPath'; excluded from manifest.")
                        return
                    }
                }
                $copyWarnings.Add("Failed to copy '$SourcePath' -> '$RelativeLabel': $copyErrMsg")
            }
        }
    }

    # 1. Optional legacy EspoCRM integration test logs (build/test/data/logs) — opt-in only so
    #    unrelated stale manual runs never pollute port/PID-isolated failure archives.
    if ($IncludeLegacyBuildTestLogs) {
        $testLogsSrc = Join-Path $RepoRoot 'build\test\data\logs'
        if (Test-Path -LiteralPath $testLogsSrc -PathType Container) {
            Get-ChildItem -LiteralPath $testLogsSrc -File -Force -ErrorAction SilentlyContinue | ForEach-Object {
                $t = & $resolveUniqueArtifactTarget 'espo-test-logs' $_.Name
                & $copyArtifactFile $_.FullName $t.DestPath $t.RelativeLabel
            }
        }
    }

    # 1b. Per-iteration / per-worker failure log snapshots (collision-free subdirectory naming)
    $usedExtraSubNames = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($reservedSub in @('junit', 'espo-test-logs', 'espo-install-logs', 'manifest.json', 'console.log', 'mariadb-error.log')) {
        [void]$usedExtraSubNames.Add($reservedSub)
    }
    foreach ($extraDir in @($ExtraLogDirs)) {
        if (-not [string]::IsNullOrWhiteSpace($extraDir) -and (Test-Path -LiteralPath $extraDir -PathType Container)) {
            $normExtra = $extraDir.TrimEnd('\', '/')
            $leafName = Split-Path -Leaf $normExtra
            $parentDir = Split-Path -Parent $normExtra
            $parentLeaf = if (-not [string]::IsNullOrWhiteSpace($parentDir)) { Split-Path -Leaf $parentDir } else { '' }
            $grandParentDir = if (-not [string]::IsNullOrWhiteSpace($parentDir)) { Split-Path -Parent $parentDir } else { '' }
            $grandParentLeaf = if (-not [string]::IsNullOrWhiteSpace($grandParentDir)) { Split-Path -Leaf $grandParentDir } else { '' }

            $baseSubName = if ($leafName -ieq 'logs' -and $parentLeaf -ieq 'data' -and -not [string]::IsNullOrWhiteSpace($grandParentLeaf)) {
                "failed-logs-$($grandParentLeaf -replace '[^A-Za-z0-9._-]', '_')"
            }
            else {
                $leafName
            }

            $subName = $baseSubName
            $dedupIdx = 2
            while ($usedArtifactRelPaths.Contains($subName) -or -not $usedExtraSubNames.Add($subName)) {
                $subName = "${baseSubName}-${dedupIdx}"
                $dedupIdx++
            }
            [void]$usedArtifactRelPaths.Add($subName)

            Get-ChildItem -LiteralPath $extraDir -File -Force -ErrorAction SilentlyContinue | ForEach-Object {
                $t = & $resolveUniqueArtifactTarget $subName $_.Name
                & $copyArtifactFile $_.FullName $t.DestPath $t.RelativeLabel
            }
        }
    }

    # 2. Install smoke logs
    if (-not [string]::IsNullOrWhiteSpace($InstallSmokeDir)) {
        $installLogsSrc = Join-Path $InstallSmokeDir 'data\logs'
        if (Test-Path -LiteralPath $installLogsSrc -PathType Container) {
            Get-ChildItem -LiteralPath $installLogsSrc -File -Force -ErrorAction SilentlyContinue | ForEach-Object {
                $t = & $resolveUniqueArtifactTarget 'espo-install-logs' $_.Name
                & $copyArtifactFile $_.FullName $t.DestPath $t.RelativeLabel
            }
        }
    }

    # 3. MariaDB error log
    if (-not [string]::IsNullOrWhiteSpace($MariaDbErrorLog) -and (Test-Path -LiteralPath $MariaDbErrorLog -PathType Leaf)) {
        $t = & $resolveUniqueArtifactTarget '' 'mariadb-error.log'
        & $copyArtifactFile $MariaDbErrorLog $t.DestPath $t.RelativeLabel
    }

    # 4. JUnit XML files (collision-free naming + XML-safe secret redaction)
    foreach ($jf in @($JunitFiles)) {
        if (-not [string]::IsNullOrWhiteSpace($jf) -and (Test-Path -LiteralPath $jf -PathType Leaf)) {
            $leaf = Split-Path -Leaf $jf
            $t = & $resolveUniqueArtifactTarget 'junit' $leaf
            & $copyArtifactFile $jf $t.DestPath $t.RelativeLabel
        }
    }

    # 5. Console stdout/stderr log
    if (-not [string]::IsNullOrWhiteSpace($ConsoleLogPath) -and (Test-Path -LiteralPath $ConsoleLogPath -PathType Leaf)) {
        $t = & $resolveUniqueArtifactTarget '' 'console.log'
        & $copyArtifactFile $ConsoleLogPath $t.DestPath $t.RelativeLabel
    }

    # 5b. Extra diagnostic files (collision-free naming; never clobbers console.log/mariadb-error.log/manifest.json)
    foreach ($extraFile in @($ExtraFiles)) {
        if (-not [string]::IsNullOrWhiteSpace($extraFile) -and (Test-Path -LiteralPath $extraFile -PathType Leaf)) {
            $leaf = Split-Path -Leaf $extraFile
            $t = & $resolveUniqueArtifactTarget '' $leaf
            & $copyArtifactFile $extraFile $t.DestPath $t.RelativeLabel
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
                if ([string]::IsNullOrWhiteSpace($dbName) -or $dbName -notmatch '\A[A-Za-z0-9_]+\z') {
                    continue
                }
                $dumpTarget = & $resolveUniqueArtifactTarget '' "schema-$dbName.sql"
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
                        $safeDumpText = Protect-QaSecretText -Text (($dumpStdout -join "`n") + "`n") -Secrets $artifactSecrets
                        [System.IO.File]::WriteAllText($dumpTarget.DestPath, $safeDumpText, [System.Text.UTF8Encoding]::new($false))
                        $collected.Add($dumpTarget.RelativeLabel)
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

    # 7. Manifest (recursively redact secrets before JSON serialization)
    $manifest = [ordered]@{
        runId       = $RunId
        capturedAt  = (Get-Date).ToString('o')
        artifactDir = $artifactDir
        collected   = @($collected)
        warnings    = @($copyWarnings)
        metadata    = $Metadata
    }
    $safeManifest = Protect-QaObjectSecrets -InputObject $manifest -Secrets $artifactSecrets
    $manifestJson = $safeManifest | ConvertTo-Json -Depth 6
    [System.IO.File]::WriteAllText((Join-Path $artifactDir 'manifest.json'), $manifestJson, [System.Text.UTF8Encoding]::new($false))

    return $artifactDir
}

function ConvertTo-QaRelativePathKey {
    param(
        [Parameter(Mandatory = $true)][string]$FilePath,
        [Parameter(Mandatory = $true)][string]$RepoRoot
    )

    $rootNorm = [System.IO.Path]::GetFullPath($RepoRoot).TrimEnd('\', '/').Replace('\', '/')
    $fileNorm = $FilePath.Replace('\', '/')

    if ($fileNorm.StartsWith($rootNorm + '/', [System.StringComparison]::OrdinalIgnoreCase)) {
        return $fileNorm.Substring($rootNorm.Length + 1).ToLowerInvariant()
    }

    $idx = $fileNorm.IndexOf('/tests/', [System.StringComparison]::OrdinalIgnoreCase)
    if ($idx -ge 0) {
        return $fileNorm.Substring($idx + 1).ToLowerInvariant()
    }
    if ($fileNorm.StartsWith('tests/', [System.StringComparison]::OrdinalIgnoreCase)) {
        return $fileNorm.ToLowerInvariant()
    }

    return $fileNorm.TrimStart('/').ToLowerInvariant()
}

function Get-QaDiscoveredTestFiles {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string[]]$TargetPaths
    )

    $seen = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    $entries = [System.Collections.Generic.List[object]]::new()

    foreach ($target in @($TargetPaths)) {
        if ([string]::IsNullOrWhiteSpace($target)) {
            continue
        }
        $targetTrimmed = $target.Trim()
        if ([System.IO.Path]::IsPathRooted($targetTrimmed) -and (-not [System.IO.Path]::IsPathFullyQualified($targetTrimmed))) {
            throw "Test target path '$target' must be a repository-relative or fully qualified path (drive-relative paths are not allowed)."
        }
        $fullPath = if ([System.IO.Path]::IsPathFullyQualified($targetTrimmed)) {
            [System.IO.Path]::GetFullPath($targetTrimmed)
        }
        else {
            [System.IO.Path]::GetFullPath((Join-Path $RepoRoot $targetTrimmed))
        }

        if (-not (Test-Path -LiteralPath $fullPath)) {
            throw "Test target path not found: '$target' (resolved to '$fullPath')."
        }

        if (Test-Path -LiteralPath $fullPath -PathType Leaf) {
            if ($seen.Add($fullPath)) {
                $entries.Add([PSCustomObject]@{
                    FullPath = $fullPath
                    RelKey   = ConvertTo-QaRelativePathKey -FilePath $fullPath -RepoRoot $RepoRoot
                })
            }
        }
        else {
            $found = @(Get-ChildItem -LiteralPath $fullPath -Recurse -File -Filter '*Test.php')
            foreach ($f in $found) {
                $norm = [System.IO.Path]::GetFullPath($f.FullName)
                if ($seen.Add($norm)) {
                    $entries.Add([PSCustomObject]@{
                        FullPath = $norm
                        RelKey   = ConvertTo-QaRelativePathKey -FilePath $norm -RepoRoot $RepoRoot
                    })
                }
            }
        }
    }

    $sorted = @($entries | Sort-Object -Property RelKey | ForEach-Object { $_.FullPath })
    return $sorted
}

function Resolve-QaLatestTimingBaselineJunit {
    param(
        [string]$ExplicitPath = '',
        [string]$RunsRoot = (Get-QaDefaults).RunsRoot,
        [string]$ExcludeDir = ''
    )

    if (-not [string]::IsNullOrWhiteSpace($ExplicitPath)) {
        if (Test-Path -LiteralPath $ExplicitPath -PathType Leaf) {
            return @((Resolve-Path -LiteralPath $ExplicitPath).Path)
        }
        if (Test-Path -LiteralPath $ExplicitPath -PathType Container) {
            $allDirFiles = @(Get-ChildItem -LiteralPath $ExplicitPath -File -Filter 'junit-*.xml' -ErrorAction SilentlyContinue |
                Where-Object { $_.Length -gt 0 } |
                Sort-Object Name)
            if ($allDirFiles.Count -eq 0) {
                throw "Timing baseline directory contains no non-empty junit-*.xml files: '$ExplicitPath'"
            }
            # Prioritize canonical integration JUnit files ahead of repeat/other files so first-wins merge is accurate.
            $ordered = [System.Collections.Generic.List[string]]::new()
            $seenExplicit = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
            foreach ($pred in @(
                { param($f) $f.Name -match '^junit-integration(?:-w\d+)?\.xml$' },
                { param($f) $f.Name -match '^junit-integration-run1(?:-w\d+)?\.xml$' },
                { param($f) $true }
            )) {
                foreach ($f in @($allDirFiles | Where-Object { & $pred $_ })) {
                    if ($seenExplicit.Add($f.FullName)) {
                        $ordered.Add($f.FullName)
                    }
                }
            }
            return @($ordered)
        }
        throw "Timing baseline JUnit path not found: '$ExplicitPath'"
    }

    if ([string]::IsNullOrWhiteSpace($RunsRoot) -or -not (Test-Path -LiteralPath $RunsRoot -PathType Container)) {
        return @()
    }

    $excludeNorm = if (-not [string]::IsNullOrWhiteSpace($ExcludeDir)) {
        [System.IO.Path]::GetFullPath($ExcludeDir).TrimEnd('\', '/')
    }
    else {
        ''
    }

    $candidates = @(Get-ChildItem -LiteralPath $RunsRoot -Recurse -File -Filter 'junit-integration*.xml' -ErrorAction SilentlyContinue |
        Where-Object {
            $_.Length -gt 0 -and (
                [string]::IsNullOrWhiteSpace($excludeNorm) -or
                -not ([System.IO.Path]::GetFullPath($_.DirectoryName).TrimEnd('\', '/') -ieq $excludeNorm)
            )
        })
    if ($candidates.Count -eq 0) {
        return @()
    }

    $groups = @($candidates | Group-Object -Property DirectoryName | Sort-Object -Descending -Property {
        ($_.Group | Measure-Object -Property LastWriteTimeUtc -Maximum).Maximum
    })

    $selectedFiles = [System.Collections.Generic.List[string]]::new()
    $maxGroupsToScan = 10
    $groupsScanned = 0

    foreach ($grp in $groups) {
        if ($groupsScanned -ge $maxGroupsToScan) {
            break
        }
        $groupsScanned++

        $files = @($grp.Group)
        $chosen = @($files | Where-Object { $_.Name -match '^junit-integration(?:-w\d+)?\.xml$' } | Sort-Object Name)
        if ($chosen.Count -eq 0) {
            $chosen = @($files | Where-Object { $_.Name -match '^junit-integration-run1(?:-w\d+)?\.xml$' } | Sort-Object Name)
        }
        if ($chosen.Count -eq 0) {
            $chosen = @($files | Sort-Object Name)
        }

        $validInGroup = [System.Collections.Generic.List[object]]::new()
        $groupDistinctKeys = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)

        foreach ($f in $chosen) {
            try {
                $rawXml = Get-Content -LiteralPath $f.FullName -Raw -Encoding UTF8
                if ([string]::IsNullOrWhiteSpace($rawXml)) {
                    continue
                }
                $doc = [System.Xml.XmlDocument]::new()
                $doc.XmlResolver = $null
                $doc.LoadXml($rawXml)
                if (
                    $null -eq $doc.DocumentElement -or -not (
                        [string]::Equals([string]$doc.DocumentElement.LocalName, 'testsuites', [System.StringComparison]::Ordinal) -or
                        [string]::Equals([string]$doc.DocumentElement.LocalName, 'testsuite', [System.StringComparison]::Ordinal)
                    )
                ) {
                    continue
                }
                $hasMixedCaseJunit = $false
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
                        $hasMixedCaseJunit = $true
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
                                    $hasMixedCaseJunit = $true
                                    break
                                }
                            }
                        }
                        if ($hasMixedCaseJunit) { break }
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
                                    $hasMixedCaseJunit = $true
                                    break
                                }
                            }
                        }
                        if ($hasMixedCaseJunit) { break }
                    }
                }
                if (
                    $hasMixedCaseJunit -or
                    @($doc.SelectNodes("//*[local-name()='testsuites'][parent::*]")).Count -gt 0 -or
                    @($doc.SelectNodes("//*[local-name()='testsuite'][ancestor::*[local-name()='testcase']]")).Count -gt 0 -or
                    @($doc.SelectNodes("//*[local-name()='testcase'][ancestor::*[local-name()='testcase']]")).Count -gt 0 -or
                    @($doc.SelectNodes("//*[local-name()='testcase'][*[local-name()='skipped'] and (*[local-name()='failure'] or *[local-name()='error'] or *[local-name()='warning'])]")).Count -gt 0 -or
                    @($doc.SelectNodes("//*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped'][not(parent::*[local-name()='testcase'])]")).Count -gt 0
                ) {
                    continue
                }
                $suiteNodesInvalid = $false
                $suiteNodesCheck = [System.Collections.Generic.List[System.Xml.XmlNode]]::new()
                if ([string]::Equals([string]$doc.DocumentElement.LocalName, 'testsuites', [System.StringComparison]::Ordinal)) {
                    $suiteNodesCheck.Add($doc.DocumentElement)
                }
                foreach ($tsNode in @($doc.SelectNodes("//*[local-name()='testsuite']"))) {
                    if ($null -ne $tsNode) { $suiteNodesCheck.Add($tsNode) }
                }
                foreach ($tsNode in $suiteNodesCheck) {
                    if ($tsNode.Attributes -and $tsNode.Attributes['time']) {
                        $rawTsT = ([string]$tsNode.Attributes['time'].Value).Trim()
                        if ($rawTsT -ne '') {
                            $parsedTsT = 0.0
                            if (-not ([double]::TryParse($rawTsT, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTsT) -and [double]::IsFinite($parsedTsT) -and $parsedTsT -ge 0.0)) {
                                $suiteNodesInvalid = $true
                                break
                            }
                        }
                    }
                    $actCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']")).Count
                    $actFailElems = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']/*[local-name()='failure']")).Count
                    $actFailCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='failure']]")).Count
                    $actErrElems = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']/*[local-name()='error']")).Count
                    $actErrCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='error']]")).Count
                    $actWarnElems = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']/*[local-name()='warning']")).Count
                    $actWarnCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='warning']]")).Count
                    $actSkipCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='skipped']]")).Count
                    foreach ($attrName in @('tests', 'failures', 'errors', 'warnings', 'skipped')) {
                        if ($tsNode.Attributes -and $tsNode.Attributes[$attrName]) {
                            $rawAttrV = ([string]$tsNode.Attributes[$attrName].Value).Trim()
                            $parsedAttrV = [long]0
                            if (-not [long]::TryParse($rawAttrV, [System.Globalization.NumberStyles]::None, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedAttrV)) {
                                $suiteNodesInvalid = $true
                                break
                            }
                            $attrMismatch = switch ($attrName) {
                                'tests' { $parsedAttrV -ne $actCases }
                                'failures' { ($parsedAttrV -gt $actFailElems) -or ($parsedAttrV -lt $actFailCases) }
                                'errors' { ($parsedAttrV -gt ($actErrElems + $actWarnElems)) -or ($parsedAttrV -lt $actErrCases) }
                                'warnings' { ($parsedAttrV -gt $actWarnElems) -or ($parsedAttrV -lt $actWarnCases) }
                                'skipped' { $parsedAttrV -ne $actSkipCases }
                            }
                            if ($attrMismatch) {
                                $suiteNodesInvalid = $true
                                break
                            }
                        }
                    }
                    if ($suiteNodesInvalid) { break }
                }
                if ($suiteNodesInvalid) {
                    continue
                }
                $tcNodes = @($doc.SelectNodes("//*[local-name()='testcase']"))
                if ($tcNodes.Count -eq 0) {
                    continue
                }
                $hasInvalidTcTime = $false
                $docDistinctKeys = [System.Collections.Generic.List[string]]::new()
                foreach ($tc in $tcNodes) {
                    if ($tc.Attributes['time']) {
                        $rawTcT = ([string]$tc.Attributes['time'].Value).Trim()
                        if ($rawTcT -ne '') {
                            $parsedTcT = 0.0
                            if (-not ([double]::TryParse($rawTcT, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTcT) -and [double]::IsFinite($parsedTcT) -and $parsedTcT -ge 0.0)) {
                                $hasInvalidTcTime = $true
                                break
                            }
                        }
                    }
                    $k = if ($tc.Attributes['file'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['file'].Value)) {
                        [string]$tc.Attributes['file'].Value
                    }
                    elseif ($tc.Attributes['classname'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['classname'].Value)) {
                        [string]$tc.Attributes['classname'].Value
                    }
                    elseif ($tc.Attributes['class'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['class'].Value)) {
                        [string]$tc.Attributes['class'].Value
                    }
                    else {
                        ''
                    }
                    if (-not [string]::IsNullOrWhiteSpace($k)) {
                        $docDistinctKeys.Add($k)
                    }
                }
                if ($hasInvalidTcTime) {
                    continue
                }
                foreach ($dk in $docDistinctKeys) {
                    $null = $groupDistinctKeys.Add($dk)
                }
                $validInGroup.Add($f)
            }
            catch {
                # Skip corrupt/partial XML so it cannot poison auto-discovered timing baselines.
                continue
            }
        }

        foreach ($vf in $validInGroup) {
            $selectedFiles.Add($vf.FullName)
        }

        # Stop once we have included a healthy, full-coverage integration run (neither a tiny filtered run
        # nor an incomplete 1-of-N shard run).
        $shardFilesInGroup = @($validInGroup | Where-Object { $_.Name -match '-w\d+\.xml$' })
        $isIncompleteShard = ($shardFilesInGroup.Count -eq 1 -and $validInGroup.Count -eq 1)
        if (-not $isIncompleteShard -and $groupDistinctKeys.Count -ge 50) {
            break
        }
    }

    return @($selectedFiles)
}

function Get-QaJunitFileTimings {
    param(
        [string[]]$JunitFiles = @(),
        [Parameter(Mandatory = $true)][string]$RepoRoot
    )

    $timings = @{}
    $parsedSources = [System.Collections.Generic.List[string]]::new()
    $warnings = [System.Collections.Generic.List[string]]::new()

    foreach ($jf in @($JunitFiles)) {
        if ([string]::IsNullOrWhiteSpace($jf) -or -not (Test-Path -LiteralPath $jf -PathType Leaf)) {
            continue
        }
        try {
            $rawXml = Get-Content -LiteralPath $jf -Raw -Encoding UTF8
            if ([string]::IsNullOrWhiteSpace($rawXml)) {
                $warnings.Add("Skipped empty baseline JUnit file '$jf'.")
                continue
            }

            $doc = [System.Xml.XmlDocument]::new()
            $doc.XmlResolver = $null
            $doc.LoadXml($rawXml)
            if (
                $null -eq $doc.DocumentElement -or -not (
                    [string]::Equals([string]$doc.DocumentElement.LocalName, 'testsuites', [System.StringComparison]::Ordinal) -or
                    [string]::Equals([string]$doc.DocumentElement.LocalName, 'testsuite', [System.StringComparison]::Ordinal)
                )
            ) {
                $warnings.Add("Skipped non-JUnit XML baseline file '$jf'.")
                continue
            }
            $mixedCaseTag = $null
            $badAttrMsg = $null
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
                    $mixedCaseTag = $elLn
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
                                $badAttrMsg = "non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'"
                                break
                            }
                        }
                    }
                    if ($null -ne $badAttrMsg) { break }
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
                                $badAttrMsg = "non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'"
                                break
                            }
                        }
                    }
                    if ($null -ne $badAttrMsg) { break }
                }
            }
            if ($null -ne $mixedCaseTag) {
                $warnings.Add("Skipped baseline JUnit file '$jf' with non-lowercase JUnit element '<$mixedCaseTag>'.")
                continue
            }
            if ($null -ne $badAttrMsg) {
                $warnings.Add("Skipped baseline JUnit file '$jf' with $badAttrMsg.")
                continue
            }
            if (@($doc.SelectNodes("//*[local-name()='testsuites'][parent::*]")).Count -gt 0) {
                $warnings.Add("Skipped baseline JUnit file '$jf' containing nested non-root <testsuites> element(s).")
                continue
            }
            if (@($doc.SelectNodes("//*[local-name()='testsuite'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
                $warnings.Add("Skipped baseline JUnit file '$jf' containing <testsuite> nested inside <testcase>.")
                continue
            }
            if (@($doc.SelectNodes("//*[local-name()='testcase'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
                $warnings.Add("Skipped baseline JUnit file '$jf' containing nested <testcase> element(s).")
                continue
            }
            if (@($doc.SelectNodes("//*[local-name()='testcase'][*[local-name()='skipped'] and (*[local-name()='failure'] or *[local-name()='error'] or *[local-name()='warning'])]")).Count -gt 0) {
                $warnings.Add("Skipped baseline JUnit file '$jf' containing <testcase> with conflicting <skipped> and fault children.")
                continue
            }
            if (@($doc.SelectNodes("//*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped'][not(parent::*[local-name()='testcase'])]")).Count -gt 0) {
                $warnings.Add("Skipped baseline JUnit file '$jf' containing suite-level or orphan <error>/<failure>/<warning>/<skipped> element(s) outside <testcase>.")
                continue
            }

            $suiteValidationErr = $null
            $suiteNodesCheck = [System.Collections.Generic.List[System.Xml.XmlNode]]::new()
            if ([string]::Equals([string]$doc.DocumentElement.LocalName, 'testsuites', [System.StringComparison]::Ordinal)) {
                $suiteNodesCheck.Add($doc.DocumentElement)
            }
            foreach ($tsNode in @($doc.SelectNodes("//*[local-name()='testsuite']"))) {
                if ($null -ne $tsNode) { $suiteNodesCheck.Add($tsNode) }
            }
            foreach ($tsNode in $suiteNodesCheck) {
                $tsLbl = if ($tsNode.Attributes -and $tsNode.Attributes['name']) { [string]$tsNode.Attributes['name'].Value } else { $tsNode.LocalName }
                if ($tsNode.Attributes -and $tsNode.Attributes['time']) {
                    $rawTsT = ([string]$tsNode.Attributes['time'].Value).Trim()
                    if ($rawTsT -ne '') {
                        $parsedTsT = 0.0
                        if (-not ([double]::TryParse($rawTsT, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTsT) -and [double]::IsFinite($parsedTsT) -and $parsedTsT -ge 0.0)) {
                            $suiteValidationErr = "suite '$tsLbl' has invalid non-finite or negative time='$rawTsT'"
                            break
                        }
                    }
                }
                $actCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']")).Count
                $actFailElems = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']/*[local-name()='failure']")).Count
                $actFailCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='failure']]")).Count
                $actErrElems = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']/*[local-name()='error']")).Count
                $actErrCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='error']]")).Count
                $actWarnElems = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase']/*[local-name()='warning']")).Count
                $actWarnCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='warning']]")).Count
                $actSkipCases = [long]@($tsNode.SelectNodes(".//*[local-name()='testcase'][*[local-name()='skipped']]")).Count
                foreach ($attrName in @('tests', 'failures', 'errors', 'warnings', 'skipped')) {
                    if ($tsNode.Attributes -and $tsNode.Attributes[$attrName]) {
                        $rawAttrV = ([string]$tsNode.Attributes[$attrName].Value).Trim()
                        $parsedAttrV = [long]0
                        if (-not [long]::TryParse($rawAttrV, [System.Globalization.NumberStyles]::None, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedAttrV)) {
                            $suiteValidationErr = "suite '$tsLbl' has invalid $attrName='$rawAttrV'"
                            break
                        }
                        $attrMismatch = switch ($attrName) {
                            'tests' { $parsedAttrV -ne $actCases }
                            'failures' { ($parsedAttrV -gt $actFailElems) -or ($parsedAttrV -lt $actFailCases) }
                            'errors' { ($parsedAttrV -gt ($actErrElems + $actWarnElems)) -or ($parsedAttrV -lt $actErrCases) }
                            'warnings' { ($parsedAttrV -gt $actWarnElems) -or ($parsedAttrV -lt $actWarnCases) }
                            'skipped' { $parsedAttrV -ne $actSkipCases }
                        }
                        if ($attrMismatch) {
                            $suiteValidationErr = "suite '$tsLbl' attribute $attrName=$parsedAttrV mismatches descendant counts"
                            break
                        }
                    }
                }
                if ($null -ne $suiteValidationErr) { break }
            }
            if ($null -ne $suiteValidationErr) {
                $warnings.Add("Skipped baseline JUnit file '$jf' ($suiteValidationErr).")
                continue
            }

            $fileTimingsInThisDoc = @{}
            $overflowedKeysInThisDoc = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
            $tcNodes = @($doc.SelectNodes("//*[local-name()='testcase']"))
            $docInvalidTimeErr = $null
            foreach ($tc in $tcNodes) {
                $tcTime = 0.0
                if ($tc.Attributes['time']) {
                    $rawTcTime = ([string]$tc.Attributes['time'].Value).Trim()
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
                    elseif ($rawTcTime -ne '') {
                        $docInvalidTimeErr = "invalid non-finite or negative testcase time='$rawTcTime'"
                        break
                    }
                }

                $relKey = ''
                $tcClassVal = if ($tc.Attributes['classname'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['classname'].Value)) {
                    [string]$tc.Attributes['classname'].Value
                }
                elseif ($tc.Attributes['class'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['class'].Value)) {
                    [string]$tc.Attributes['class'].Value
                }
                else {
                    ''
                }
                if ($tc.Attributes['file'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['file'].Value)) {
                    $relKey = ConvertTo-QaRelativePathKey -FilePath ([string]$tc.Attributes['file'].Value) -RepoRoot $RepoRoot
                }
                elseif ($null -ne $tc.ParentNode -and $tc.ParentNode.Attributes -and $tc.ParentNode.Attributes['file'] -and -not [string]::IsNullOrWhiteSpace($tc.ParentNode.Attributes['file'].Value)) {
                    $relKey = ConvertTo-QaRelativePathKey -FilePath ([string]$tc.ParentNode.Attributes['file'].Value) -RepoRoot $RepoRoot
                }
                elseif (-not [string]::IsNullOrWhiteSpace($tcClassVal)) {
                    $clsPath = $tcClassVal.Replace('.', '/').Replace('\', '/').TrimStart('/')
                    if ($clsPath.StartsWith('integration/', [System.StringComparison]::OrdinalIgnoreCase)) {
                        $clsPath = "tests/$clsPath"
                    }
                    $relKey = ($clsPath + '.php').ToLowerInvariant()
                }

                if (-not [string]::IsNullOrWhiteSpace($relKey) -and -not $overflowedKeysInThisDoc.Contains($relKey)) {
                    if ($fileTimingsInThisDoc.ContainsKey($relKey)) {
                        $nextSum = [double]$fileTimingsInThisDoc[$relKey] + $tcTime
                        if ([double]::IsFinite($nextSum) -and $nextSum -ge 0.0) {
                            $fileTimingsInThisDoc[$relKey] = $nextSum
                        }
                        else {
                            [void]$overflowedKeysInThisDoc.Add($relKey)
                            $fileTimingsInThisDoc.Remove($relKey)
                            $warnings.Add("Ignored non-finite testcase duration sum overflow for '$relKey' in '$jf'.")
                        }
                    }
                    else {
                        $fileTimingsInThisDoc[$relKey] = $tcTime
                    }
                }
            }
            if ($null -ne $docInvalidTimeErr) {
                $warnings.Add("Skipped baseline JUnit file '$jf' ($docInvalidTimeErr).")
                continue
            }

            foreach ($k in $fileTimingsInThisDoc.Keys) {
                # Prefer the first/latest value per file rather than summing duplicates across repeated files.
                $val = [double]$fileTimingsInThisDoc[$k]
                if (-not $timings.ContainsKey($k) -and [double]::IsFinite($val) -and $val -ge 0.0) {
                    $timings[$k] = $val
                }
            }
            $parsedSources.Add($jf)
        }
        catch {
            $warnings.Add("Failed to parse baseline JUnit file '$jf': $($_.Exception.Message)")
        }
    }

    return [PSCustomObject]@{
        Timings      = $timings
        MatchedFiles = $timings.Count
        SourceFiles  = @($parsedSources)
        Warnings     = @($warnings)
    }
}

function Measure-QaColdTestFileWeight {
    param(
        [Parameter(Mandatory = $true)][string]$FilePath,
        [Parameter(Mandatory = $true)][string]$RelKey
    )

    $bytes = 0L
    $methodCount = 1
    $hasHeavyMarker = $false

    try {
        $item = Get-Item -LiteralPath $FilePath -ErrorAction Stop
        $bytes = $item.Length
        $text = [System.IO.File]::ReadAllText($FilePath, [System.Text.Encoding]::UTF8)
        $methodMatches = [regex]::Matches($text, '(?m)\bfunction\s+test\w*\s*\(')
        if ($methodMatches.Count -gt 0) {
            $methodCount = $methodMatches.Count
        }
        if ($text -match '(NoTransaction|fullReset\s*\(|->rebuild\s*\()') {
            $hasHeavyMarker = $true
        }
    }
    catch {
        # Keep conservative fallback weight if file cannot be inspected.
    }

    $weight = ($methodCount * 1.1) + (($bytes / 4096.0) * 0.4)
    if ($hasHeavyMarker) {
        $weight += 3.0
    }
    if ($RelKey -match '(^|/)(upgrade|fulltextindex|database/fields|fieldmanager|globalsearch|account)/|(acltest|formulatest|fieldvalidationtest|linktest|importexportregressiontest|authenticationtest)\.php$') {
        $weight += 6.0
    }

    return [Math]::Max(0.5, [Math]::Round($weight, 3))
}

function Split-QaTestFilesLpt {
    param(
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][string[]]$TestFiles,
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [ValidateRange(1, 16)][int]$ShardCount = 2,
        [hashtable]$TimingMap = @{}
    )

    $weightedItems = [System.Collections.Generic.List[object]]::new()
    $baselineMatchedCount = 0
    $fallbackCount = 0

    foreach ($filePath in @($TestFiles)) {
        if ([string]::IsNullOrWhiteSpace($filePath)) { continue }
        $relKey = ConvertTo-QaRelativePathKey -FilePath $filePath -RepoRoot $RepoRoot
        if ($null -ne $TimingMap -and $TimingMap.ContainsKey($relKey) -and [double]::IsFinite([double]$TimingMap[$relKey]) -and [double]$TimingMap[$relKey] -gt 0.0) {
            $weight = [double]$TimingMap[$relKey]
            $source = 'baseline'
            $baselineMatchedCount++
        }
        else {
            $weight = Measure-QaColdTestFileWeight -FilePath $filePath -RelKey $relKey
            $source = 'heuristic'
            $fallbackCount++
        }

        $weightedItems.Add([PSCustomObject]@{
            FullPath = $filePath
            RelKey   = $relKey
            Weight   = $weight
            Source   = $source
        })
    }

    # LPT order: heaviest files first, deterministic alphabetical tie-breaker.
    $orderedItems = @($weightedItems | Sort-Object -Property @(
        @{ Expression = { $_.Weight }; Descending = $true },
        @{ Expression = { $_.RelKey }; Descending = $false }
    ))

    $buckets = [System.Collections.Generic.List[object]]::new()
    for ($i = 0; $i -lt $ShardCount; $i++) {
        $buckets.Add([PSCustomObject]@{
            Index                = ($i + 1)
            Entries              = [System.Collections.Generic.List[object]]::new()
            PredictedSeconds     = 0.0
            BaselineMatchedCount = 0
            FallbackCount        = 0
        })
    }

    foreach ($item in $orderedItems) {
        $targetIdx = 0
        $minWeight = $buckets[0].PredictedSeconds
        for ($i = 1; $i -lt $ShardCount; $i++) {
            if ($buckets[$i].PredictedSeconds -lt $minWeight) {
                $minWeight = $buckets[$i].PredictedSeconds
                $targetIdx = $i
            }
        }
        $buckets[$targetIdx].Entries.Add($item)
        $buckets[$targetIdx].PredictedSeconds += $item.Weight
        if ($item.Source -eq 'baseline') {
            $buckets[$targetIdx].BaselineMatchedCount++
        }
        else {
            $buckets[$targetIdx].FallbackCount++
        }
    }

    $shards = [System.Collections.Generic.List[object]]::new()
    $totalWeight = 0.0
    $maxWeight = 0.0
    $minWeightFinal = [double]::MaxValue

    foreach ($b in $buckets) {
        $sortedFiles = @($b.Entries | Sort-Object -Property RelKey | ForEach-Object { $_.FullPath })
        $pred = [Math]::Round($b.PredictedSeconds, 3)
        $totalWeight += $pred
        if ($pred -gt $maxWeight) { $maxWeight = $pred }
        if ($pred -lt $minWeightFinal) { $minWeightFinal = $pred }
        $shards.Add([PSCustomObject]@{
            Index                = $b.Index
            Files                = $sortedFiles
            FileCount            = $sortedFiles.Count
            PredictedSeconds     = $pred
            BaselineMatchedCount = $b.BaselineMatchedCount
            FallbackCount        = $b.FallbackCount
        })
    }

    if ($buckets.Count -eq 0) {
        $minWeightFinal = 0.0
    }
    $avgWeight = if ($ShardCount -gt 0) { $totalWeight / $ShardCount } else { 0.0 }
    $imbalancePct = if ($avgWeight -gt 0.0) { [Math]::Round((($maxWeight - $avgWeight) / $avgWeight) * 100.0, 2) } else { 0.0 }

    return [PSCustomObject]@{
        Shards                = @($shards)
        TotalFiles            = $orderedItems.Count
        TotalPredictedSeconds = [Math]::Round($totalWeight, 3)
        MaxPredictedSeconds   = [Math]::Round($maxWeight, 3)
        MinPredictedSeconds   = [Math]::Round($minWeightFinal, 3)
        ImbalancePercent      = $imbalancePct
        BaselineMatchedCount  = $baselineMatchedCount
        FallbackCount         = $fallbackCount
    }
}

function New-QaPhpUnitShardConfig {
    param(
        [Parameter(Mandatory = $true)][string]$OutputPath,
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$SuiteName,
        [Parameter(Mandatory = $true)][string[]]$TestFiles
    )

    $parentDir = Split-Path -Parent $OutputPath
    if (-not [string]::IsNullOrWhiteSpace($parentDir)) {
        New-Item -ItemType Directory -Path $parentDir -Force | Out-Null
    }

    $bootstrapPath = [System.IO.Path]::GetFullPath((Join-Path $RepoRoot 'vendor\autoload.php'))
    $settings = [System.Xml.XmlWriterSettings]::new()
    $settings.Indent = $true
    $settings.IndentChars = '  '
    $settings.Encoding = [System.Text.UTF8Encoding]::new($false)
    $settings.NewLineChars = "`n"

    $writer = [System.Xml.XmlWriter]::Create($OutputPath, $settings)
    try {
        $writer.WriteStartDocument()
        $writer.WriteStartElement('phpunit')
        $writer.WriteAttributeString('bootstrap', $bootstrapPath)
        $writer.WriteAttributeString('cacheResult', 'false')
        $writer.WriteStartElement('testsuites')
        $writer.WriteStartElement('testsuite')
        $writer.WriteAttributeString('name', $SuiteName)
        foreach ($tf in @($TestFiles)) {
            $writer.WriteElementString('file', [System.IO.Path]::GetFullPath($tf))
        }
        $writer.WriteEndElement() # testsuite
        $writer.WriteEndElement() # testsuites
        $writer.WriteEndElement() # phpunit
        $writer.WriteEndDocument()
    }
    finally {
        $writer.Dispose()
    }

    return $OutputPath
}

function Test-QaLiveReproGate {
    param(
        $Report,
        [Parameter(Mandatory = $true)][int]$PhpExitCode,
        [string[]]$ExpectedBugIds = @(),
        [switch]$ExpectAllReproduced,
        [switch]$ExpectAllFixed
    )

    $reasons = [System.Collections.Generic.List[string]]::new()
    $isStrictIntVal = {
        param($v)
        return ($null -ne $v) -and (($v -is [int]) -or ($v -is [long]))
    }

    if ($ExpectAllReproduced -and $ExpectAllFixed) {
        $reasons.Add('mutually exclusive flags: cannot specify both -ExpectAllReproduced and -ExpectAllFixed')
        return [PSCustomObject]@{
            RunnerClean    = $false
            GatePassed     = $false
            Total          = 0
            Reproduced     = 0
            Fixed          = 0
            Errors         = 1
            FailureReasons = @($reasons)
        }
    }
    if ($PhpExitCode -ne 0) {
        $reasons.Add("verify-live-bugs.php exited with code $PhpExitCode")
    }
    if ($null -eq $Report -or $Report -isnot [PSCustomObject]) {
        $reasons.Add('report is null or not a JSON object')
        return [PSCustomObject]@{
            RunnerClean    = $false
            GatePassed     = $false
            Total          = 0
            Reproduced     = 0
            Fixed          = 0
            Errors         = 1
            FailureReasons = @($reasons)
        }
    }

    $okPropValid = $Report.PSObject.Properties['ok'] -and ($Report.ok -is [bool]) -and $Report.ok
    if (-not $okPropValid) {
        $reasons.Add("report.ok is not strict boolean true")
    }
    if ($Report.PSObject.Properties['elapsedMs']) {
        if (-not ((& $isStrictIntVal $Report.elapsedMs) -and ([long]$Report.elapsedMs -ge 0L))) {
            $reasons.Add('report.elapsedMs must be a non-negative integer')
        }
    }

    if (-not $Report.PSObject.Properties['results'] -or $null -eq $Report.results -or ($Report.results -isnot [System.Array])) {
        $reasons.Add('report.results is missing or not an array')
        $resultsArr = @()
    }
    else {
        $resultsArr = @($Report.results)
    }

    $actualTotal = $resultsArr.Count
    $actualReproduced = 0
    $actualFixed = 0
    $actualErrors = 0
    $seenIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)

    foreach ($entry in $resultsArr) {
        if ($null -eq $entry -or $entry -isnot [PSCustomObject]) {
            $reasons.Add('report.results contains a non-object entry')
            $actualErrors++
            continue
        }
        $entryHasError = $false
        $rawBugId = if ($entry.PSObject.Properties['bugId'] -and ($entry.bugId -is [string])) { $entry.bugId } else { $null }
        $bugIdVal = if ($null -ne $rawBugId) { $rawBugId.Trim() } else { '' }
        if ([string]::IsNullOrWhiteSpace($bugIdVal)) {
            $reasons.Add('report.results contains an entry with missing/non-string bugId')
            $entryHasError = $true
        }
        elseif (-not [string]::Equals($rawBugId, $bugIdVal, [System.StringComparison]::Ordinal)) {
            $reasons.Add("report.results contains untrimmed bugId '$rawBugId'")
            $entryHasError = $true
        }
        elseif (-not $seenIds.Add($bugIdVal)) {
            $reasons.Add("duplicate bugId '$bugIdVal' in report.results")
            $entryHasError = $true
        }
        if ($entry.PSObject.Properties['elapsedMs']) {
            if (-not ((& $isStrictIntVal $entry.elapsedMs) -and ([long]$entry.elapsedMs -ge 0L))) {
                $reasons.Add("invalid elapsedMs for bugId '$bugIdVal' (expected non-negative integer)")
                $entryHasError = $true
            }
        }

        $statusVal = if ($entry.PSObject.Properties['status'] -and ($entry.status -is [string])) { $entry.status } else { '' }
        $isStatusReproduced = [string]::Equals($statusVal, 'REPRODUCED', [System.StringComparison]::Ordinal)
        $isStatusFixed = [string]::Equals($statusVal, 'FIXED', [System.StringComparison]::Ordinal)
        $isStatusError = [string]::Equals($statusVal, 'ERROR', [System.StringComparison]::Ordinal)
        if (-not ($isStatusReproduced -or $isStatusFixed -or $isStatusError)) {
            $reasons.Add("invalid status '$statusVal' for bugId '$bugIdVal' (expected REPRODUCED|FIXED|ERROR)")
            $entryHasError = $true
        }

        if ($entryHasError -or $isStatusError) {
            $actualErrors++
        }
        elseif ($isStatusReproduced) {
            $actualReproduced++
        }
        else {
            $actualFixed++
        }
    }

    if ($actualTotal -le 0) {
        $reasons.Add('report.results contains 0 bug entries')
    }
    if ($actualErrors -gt 0) {
        $reasons.Add("recomputed error count is $actualErrors")
    }

    if (-not $Report.PSObject.Properties['summary'] -or $null -eq $Report.summary -or $Report.summary -isnot [PSCustomObject]) {
        $reasons.Add('report.summary is missing or not an object')
    }
    else {
        $sumObj = $Report.summary
        $sumPropsValid = $sumObj.PSObject.Properties['total'] -and (& $isStrictIntVal $sumObj.total) `
            -and $sumObj.PSObject.Properties['reproduced'] -and (& $isStrictIntVal $sumObj.reproduced) `
            -and $sumObj.PSObject.Properties['fixed'] -and (& $isStrictIntVal $sumObj.fixed) `
            -and $sumObj.PSObject.Properties['errors'] -and (& $isStrictIntVal $sumObj.errors)
        if (-not $sumPropsValid) {
            $reasons.Add('report.summary has missing or non-integer total/reproduced/fixed/errors fields')
        }
        else {
            if ([long]$sumObj.total -ne [long]$actualTotal) {
                $reasons.Add("summary.total ($([long]$sumObj.total)) != results.Count ($actualTotal)")
            }
            if ([long]$sumObj.reproduced -ne [long]$actualReproduced) {
                $reasons.Add("summary.reproduced ($([long]$sumObj.reproduced)) != recomputed ($actualReproduced)")
            }
            if ([long]$sumObj.fixed -ne [long]$actualFixed) {
                $reasons.Add("summary.fixed ($([long]$sumObj.fixed)) != recomputed ($actualFixed)")
            }
            if ([long]$sumObj.errors -ne [long]$actualErrors) {
                $reasons.Add("summary.errors ($([long]$sumObj.errors)) != recomputed ($actualErrors)")
            }
            if (($actualReproduced + $actualFixed + $actualErrors) -ne $actualTotal) {
                $reasons.Add("status sum ($actualReproduced+$actualFixed+$actualErrors) != total ($actualTotal)")
            }
        }
    }

    $expectedSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    $expectedClean = [System.Collections.Generic.List[string]]::new()
    foreach ($rawEid in @($ExpectedBugIds)) {
        if (-not [string]::IsNullOrWhiteSpace($rawEid) -and $expectedSet.Add($rawEid)) {
            $expectedClean.Add($rawEid)
        }
    }
    if ($expectedClean.Count -gt 0) {
        $missingIds = @($expectedClean | Where-Object { -not $seenIds.Contains($_) })
        $unexpectedIds = @($seenIds | Where-Object { -not $expectedSet.Contains($_) })
        if ($missingIds.Count -gt 0) {
            $reasons.Add("missing expected bugId(s): $($missingIds -join ', ')")
        }
        if ($unexpectedIds.Count -gt 0) {
            $reasons.Add("unexpected bugId(s): $($unexpectedIds -join ', ')")
        }
        if ($actualTotal -ne $expectedClean.Count) {
            $reasons.Add("results.Count ($actualTotal) != expected bug count ($($expectedClean.Count))")
        }
    }

    $runnerClean = ($reasons.Count -eq 0)
    $gatePassed = $runnerClean
    if ($gatePassed -and $ExpectAllReproduced -and ($actualReproduced -ne $actualTotal)) {
        $gatePassed = $false
        $reasons.Add("ExpectAllReproduced failed: reproduced=$actualReproduced, total=$actualTotal")
    }
    elseif ($gatePassed -and $ExpectAllFixed -and ($actualFixed -ne $actualTotal)) {
        $gatePassed = $false
        $reasons.Add("ExpectAllFixed failed: fixed=$actualFixed, total=$actualTotal")
    }

    return [PSCustomObject]@{
        RunnerClean    = $runnerClean
        GatePassed     = $gatePassed
        Total          = $actualTotal
        Reproduced     = $actualReproduced
        Fixed          = $actualFixed
        Errors         = $actualErrors
        FailureReasons = @($reasons)
    }
}

function Write-QaOverlayBuildMeta {
    param(
        [Parameter(Mandatory = $true)][string]$PackageDir,
        [Parameter(Mandatory = $true)][string]$RefSha,
        [string]$Reason = 'overlay'
    )

    $metaPath = Join-Path $PackageDir '.qa-build-meta.json'
    $overlayMeta = [ordered]@{
        isOverlay  = $true
        overlayRef = $RefSha
        reason     = $Reason
        builtAtUtc = [DateTime]::UtcNow.ToString('o')
    }
    [System.IO.File]::WriteAllText($metaPath, ($overlayMeta | ConvertTo-Json -Depth 4), [System.Text.UTF8Encoding]::new($false))
}

function Assert-QaBuildPackageIntegrity {
    param(
        [Parameter(Mandatory = $true)][string]$PackageDir,
        [switch]$RejectOverlay
    )

    if ([string]::IsNullOrWhiteSpace($PackageDir) -or -not (Test-Path -LiteralPath $PackageDir -PathType Container)) {
        throw "Build package directory not found at '$PackageDir'."
    }

    $requiredPkgFiles = @(
        'bootstrap.php',
        'public\api\v1\index.php',
        'vendor\autoload.php',
        'install\core\Installer.php',
        'application\Espo\Resources\defaults\config.php'
    )
    $missingPkgFiles = @($requiredPkgFiles | Where-Object { -not (Test-Path -LiteralPath (Join-Path $PackageDir $_) -PathType Leaf) })
    if ($missingPkgFiles.Count -gt 0) {
        throw "Build package at '$PackageDir' is incomplete (missing: $($missingPkgFiles -join ', ')). Omit -SkipBuild to rebuild cleanly."
    }

    if ($RejectOverlay) {
        $metaPath = Join-Path $PackageDir '.qa-build-meta.json'
        if (-not (Test-Path -LiteralPath $metaPath -PathType Leaf)) {
            throw "Build package at '$PackageDir' is missing .qa-build-meta.json (possible overlay or unmanaged build). Omit -SkipBuild to rebuild cleanly."
        }
        $metaObj = $null
        try {
            $metaObj = Get-Content -LiteralPath $metaPath -Raw -Encoding UTF8 | ConvertFrom-Json
        }
        catch {
            throw "Build package at '$PackageDir' has invalid .qa-build-meta.json: $($_.Exception.Message)"
        }
        if ($null -eq $metaObj -or $metaObj -isnot [PSCustomObject]) {
            throw "Build package at '$PackageDir' has empty or non-object .qa-build-meta.json. Omit -SkipBuild to rebuild cleanly."
        }
        if (-not $metaObj.PSObject.Properties['isOverlay'] -or ($metaObj.isOverlay -isnot [bool]) -or $metaObj.isOverlay) {
            $ovlVal = if ($metaObj.PSObject.Properties['isOverlay']) { $metaObj.isOverlay } else { '<missing>' }
            throw "Build package at '$PackageDir' has missing, invalid, or overlay isOverlay flag in .qa-build-meta.json (isOverlay=$ovlVal). Omit -SkipBuild to rebuild cleanly."
        }
        if (-not $metaObj.PSObject.Properties['headSha'] -or ($metaObj.headSha -isnot [string]) -or [string]::IsNullOrWhiteSpace($metaObj.headSha)) {
            throw "Build package at '$PackageDir' is missing valid headSha in .qa-build-meta.json. Omit -SkipBuild to rebuild cleanly."
        }
        if (-not $metaObj.PSObject.Properties['dirtyAppInstall'] -or ($metaObj.dirtyAppInstall -isnot [bool])) {
            throw "Build package at '$PackageDir' is missing strict boolean dirtyAppInstall in .qa-build-meta.json. Omit -SkipBuild to rebuild cleanly."
        }
    }
}

function Test-QaDaemonRequiresMariaDbInstallDb {
    param(
        [Parameter(Mandatory = $true)][string]$DaemonPath
    )

    if ([string]::IsNullOrWhiteSpace($DaemonPath)) {
        return $false
    }
    $leafName = Split-Path -Leaf $DaemonPath
    if ($leafName -match '(?i)^mariadbd') {
        return $true
    }
    if (-not (Test-Path -LiteralPath $DaemonPath -PathType Leaf)) {
        return $false
    }

    $prevNative = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $verOut = (@(& $DaemonPath --version 2>&1) -join "`n")
        return ($verOut -match '(?i)mariadb')
    }
    catch {
        return $false
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNative
    }
}

function Get-QaPhpServerArgs {
    param(
        [Parameter(Mandatory = $true)][int]$HttpPort,
        [Parameter(Mandatory = $true)][string]$PublicDir,
        [Parameter(Mandatory = $true)][string]$RouterPhp,
        [string]$MemoryLimit = '512M',
        [string]$TempDir = ''
    )

    $argsList = [System.Collections.Generic.List[string]]::new()
    foreach ($a in @(
        '-d', "memory_limit=$MemoryLimit",
        '-d', 'opcache.enable=0',
        '-d', 'opcache.restrict_api=',
        '-d', 'date.timezone=UTC',
        '-d', 'session.auto_start=0',
        '-d', 'display_errors=0',
        '-d', 'display_startup_errors=0',
        '-d', 'file_uploads=1',
        '-d', 'max_file_uploads=20',
        '-d', 'enable_post_data_reading=1',
        '-d', 'post_max_size=50M',
        '-d', 'upload_max_filesize=50M',
        '-d', 'max_execution_time=180',
        '-d', 'max_input_time=180'
    )) {
        $argsList.Add($a)
    }
    if (-not [string]::IsNullOrWhiteSpace($TempDir)) {
        $argsList.Add('-d')
        $argsList.Add("sys_temp_dir=$TempDir")
        $argsList.Add('-d')
        $argsList.Add("upload_tmp_dir=$TempDir")
        $argsList.Add('-d')
        $argsList.Add('session.save_handler=files')
        $argsList.Add('-d')
        $argsList.Add("session.save_path=$TempDir")
    }
    foreach ($tail in @('-S', "127.0.0.1:$HttpPort", '-t', $PublicDir, $RouterPhp)) {
        $argsList.Add($tail)
    }

    return @($argsList)
}

function Assert-QaEnvironmentPreflight {
    param(
        [string]$ScriptDir = $PSScriptRoot,
        [bool]$NeedsDb = $true,
        [switch]$CheckLiveDb,
        [AllowEmptyCollection()][string[]]$RequiredDbNames = @(),
        [bool]$RequireComposer = $true,
        [bool]$RequireVendor = $false,
        [string]$DbHost = '127.0.0.1',
        [int]$DbPort = 3307,
        [string]$DbUser = 'root',
        [string]$DbPassword = '',
        [int]$HttpPort = 8081,
        [string]$PhpBin = '',
        [string]$ComposerBin = '',
        [string]$MariaDbBinDir = ''
    )

    $checkEnvScript = Join-Path $ScriptDir 'check-env.ps1'
    if (-not (Test-Path -LiteralPath $checkEnvScript -PathType Leaf)) {
        throw "QA environment preflight script not found: '$checkEnvScript'."
    }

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
    if ($CheckLiveDb -and $NeedsDb) {
        $checkEnvArgs['CheckLiveDb'] = $true
        $cleanSchemas = @($RequiredDbNames | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
        if ($cleanSchemas.Count -gt 0) {
            $checkEnvArgs['RequiredDbNames'] = $cleanSchemas
        }
    }

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $envJsonRaw = & $checkEnvScript @checkEnvArgs
        $envExit = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    $rawText = (@($envJsonRaw) | Out-String).Trim()
    if ([string]::IsNullOrEmpty($rawText) -or (-not $rawText.StartsWith('{')) -or (-not $rawText.EndsWith('}'))) {
        throw "QA environment preflight (check-env.ps1) produced non-JSON output or stray prefix/suffix noise (exit=$envExit)."
    }

    try {
        $envReport = $rawText | ConvertFrom-Json -ErrorAction Stop
    }
    catch {
        throw "QA environment preflight (check-env.ps1) emitted invalid JSON output (exit=$envExit): $($_.Exception.Message)"
    }
    if ($null -eq $envReport -or ($envReport -isnot [PSCustomObject]) -or -not $envReport.PSObject.Properties['checks'] -or $null -eq $envReport.checks -or ($envReport.checks -isnot [System.Array])) {
        throw "QA environment preflight (check-env.ps1) returned malformed JSON without an array 'checks' property (exit=$envExit)."
    }
    if (-not $envReport.PSObject.Properties['ok'] -or ($envReport.ok -isnot [bool])) {
        throw "QA environment preflight (check-env.ps1) returned malformed JSON without a strict boolean 'ok' property (exit=$envExit)."
    }
    $allChecks = @($envReport.checks)
    if ($allChecks.Count -eq 0) {
        throw "QA environment preflight (check-env.ps1) returned an empty 'checks' list (exit=$envExit)."
    }

    $allowedStatuses = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    foreach ($stName in @('PASS', 'WARN', 'FAIL', 'SKIP')) {
        $null = $allowedStatuses.Add($stName)
    }

    $phpVersion = 'unknown'
    if ($envReport.PSObject.Properties['php'] -and $envReport.php -and $envReport.php.PSObject.Properties['version'] -and -not [string]::IsNullOrWhiteSpace([string]$envReport.php.version)) {
        $phpVersion = [string]$envReport.php.version
    }

    $blockingFails = [System.Collections.Generic.List[object]]::new()
    $vendorCheckSeen = $false
    $ignoredFailCount = 0
    foreach ($chk in $allChecks) {
        $chkStatusValid = ($null -ne $chk) -and $chk.PSObject.Properties['status'] -and ($chk.status -is [string]) -and $allowedStatuses.Contains($chk.status)
        if (-not $chkStatusValid) {
            $rawSt = if ($null -ne $chk -and $chk.PSObject.Properties['status']) { [string]$chk.status } else { '<missing>' }
            $rawName = if ($null -ne $chk -and $chk.PSObject.Properties['name'] -and ($chk.name -is [string]) -and -not [string]::IsNullOrWhiteSpace($chk.name)) { $chk.name } else { '<unnamed>' }
            $blockingFails.Add([PSCustomObject]@{
                Tag         = 'FAIL/STATUS'
                name        = $rawName
                value       = "invalid status '$rawSt'"
                remediation = 'check-env.ps1 must emit exact uppercase PASS/WARN/FAIL/SKIP status values'
            })
            continue
        }

        $chkNameValid = $chk.PSObject.Properties['name'] -and ($chk.name -is [string]) -and (-not [string]::IsNullOrWhiteSpace($chk.name))
        if (-not $chkNameValid) {
            $blockingFails.Add([PSCustomObject]@{
                Tag         = 'FAIL/SCHEMA'
                name        = '<unnamed>'
                value       = 'missing or non-string check name'
                remediation = 'check-env.ps1 must emit a non-empty string name for every check'
            })
            continue
        }

        $chkName = $chk.name
        $chkCategory = if ($chk.PSObject.Properties['category'] -and ($chk.category -is [string])) { $chk.category } else { '' }
        $chkValue = if ($chk.PSObject.Properties['value'] -and $null -ne $chk.value) { [string]$chk.value } else { '' }
        $chkRemediation = if ($chk.PSObject.Properties['remediation'] -and $null -ne $chk.remediation) { [string]$chk.remediation } else { '' }

        if ($chkName -eq 'Composer Dependencies (vendor)') {
            $vendorCheckSeen = $true
        }

        if ($chk.status -ceq 'FAIL') {
            $isIgnoredDb = (-not $NeedsDb) -and ($chkCategory -eq 'database')
            $isIgnoredComposer = (-not $RequireComposer) -and ($chkName -eq 'Composer Binary')
            if ($isIgnoredDb -or $isIgnoredComposer) {
                $ignoredFailCount++
            }
            else {
                $blockingFails.Add([PSCustomObject]@{
                    Tag         = 'FAIL'
                    name        = $chkName
                    value       = $chkValue
                    remediation = $chkRemediation
                })
            }
        }
        elseif ($RequireVendor -and $chkName -eq 'Composer Dependencies (vendor)' -and $chk.status -cne 'PASS') {
            $blockingFails.Add([PSCustomObject]@{
                Tag         = 'FAIL/VENDOR'
                name        = $chkName
                value       = $chkValue
                remediation = $chkRemediation
            })
        }
    }

    if ($RequireVendor -and -not $vendorCheckSeen) {
        $blockingFails.Add([PSCustomObject]@{
            Tag         = 'FAIL/VENDOR'
            name        = 'Composer Dependencies (vendor)'
            value       = 'missing from check-env.ps1 report'
            remediation = 'Run composer install or ensure check-env.ps1 reports Composer Dependencies (vendor) as PASS'
        })
    }

    if ($blockingFails.Count -gt 0) {
        $detailLines = @($blockingFails | ForEach-Object {
            "  [$($_.Tag)] $($_.name): $($_.value) -> $($_.remediation)"
        })
        throw ("Environment self-check failed ($($blockingFails.Count) blocking issue(s)):`n" + ($detailLines -join "`n"))
    }

    if ($envExit -notin @(0, 1)) {
        throw "Environment self-check (check-env.ps1) exited with unexpected error code ($envExit)."
    }
    if ($envExit -eq 1 -and $ignoredFailCount -eq 0) {
        throw "Environment self-check (check-env.ps1) exited non-zero ($envExit) without any matching ignored non-blocking FAIL check."
    }
    if ((-not $envReport.ok) -and $ignoredFailCount -eq 0) {
        throw "Environment self-check (check-env.ps1) reported ok=false without any matching ignored non-blocking FAIL check."
    }

    return [PSCustomObject]@{
        Report     = $envReport
        PhpVersion = $phpVersion
        ExitCode   = $envExit
    }
}

function ConvertFrom-QaInstallAppOutput {
    param(
        [AllowEmptyString()][string]$StdoutText = '',
        [AllowEmptyString()][string]$StderrText = '',
        [int]$ExitCode = 0,
        [AllowEmptyString()][string]$SafeDetailText = '',
        [AllowEmptyString()][string]$ExpectedVersion = ''
    )

    $trimmedOut = $StdoutText.Trim()
    $trimmedErr = $StderrText.Trim()
    $detail = if (-not [string]::IsNullOrWhiteSpace($SafeDetailText)) {
        $SafeDetailText
    }
    else {
        (@($trimmedOut, $trimmedErr) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n"
    }

    if ($ExitCode -ne 0) {
        throw "install-app.php exited with code ${ExitCode}: $detail"
    }

    if (
        (-not [string]::IsNullOrWhiteSpace($trimmedErr)) -and
        ($trimmedErr -match '(?im)(?:\b(?:Fatal error|Parse error|Core Error|Core Warning|Compile error|Unable to initialize module|Allowed memory size of \d+ bytes exhausted)\b|\b(?:PHP Startup|PHP Warning|PHP Notice|PHP Deprecated):|^\s*(?:Warning|Notice|Deprecated):|\bUncaught\s+[A-Za-z_\\][A-Za-z0-9_\\]*)')
    ) {
        $errSource = if (-not [string]::IsNullOrWhiteSpace($SafeDetailText)) { $SafeDetailText } else { $trimmedErr }
        $errSnippet = if ($errSource.Length -gt 400) { $errSource.Substring(0, 400) + '...' } else { $errSource }
        throw "install-app.php emitted PHP startup/warning/fatal/uncaught error on stderr (exit $ExitCode): $errSnippet"
    }

    if ([string]::IsNullOrWhiteSpace($trimmedOut) -or (-not $trimmedOut.StartsWith('{')) -or (-not $trimmedOut.EndsWith('}'))) {
        throw "install-app.php emitted non-JSON stdout prefix/suffix or empty output (exit $ExitCode): $detail"
    }

    $parsed = $null
    try {
        $parsed = $trimmedOut | ConvertFrom-Json -ErrorAction Stop
    }
    catch {
        throw "install-app.php produced invalid JSON (exit $ExitCode): $detail"
    }
    if ($null -eq $parsed -or $parsed -isnot [PSCustomObject]) {
        throw "install-app.php returned non-object JSON (exit $ExitCode): $detail"
    }

    if (-not $parsed.PSObject.Properties['installed'] -or ($parsed.installed -isnot [bool]) -or (-not $parsed.installed)) {
        throw "Fresh install failed (installed != true, exit $ExitCode): $detail"
    }
    if ($parsed.PSObject.Properties['error'] -and $null -ne $parsed.error) {
        if (($parsed.error -isnot [string]) -or (-not [string]::IsNullOrWhiteSpace($parsed.error))) {
            throw "Fresh install reported top-level error alongside installed=true (exit $ExitCode): $detail"
        }
    }
    if (-not $parsed.PSObject.Properties['adminUserId'] -or ($parsed.adminUserId -isnot [string]) -or [string]::IsNullOrWhiteSpace($parsed.adminUserId)) {
        throw "Fresh install returned missing or non-string adminUserId (exit $ExitCode): $detail"
    }
    if (
        -not $parsed.PSObject.Properties['version'] -or
        ($parsed.version -isnot [string]) -or
        [string]::IsNullOrWhiteSpace($parsed.version) -or
        $parsed.version.Contains('@@')
    ) {
        throw "Fresh install returned missing, placeholder, or non-string version (exit $ExitCode): $detail"
    }
    if (-not [string]::IsNullOrWhiteSpace($ExpectedVersion)) {
        $trimmedVer = ([string]$parsed.version).Trim()
        $trimmedExp = $ExpectedVersion.Trim()
        if (-not [string]::Equals($trimmedVer, $trimmedExp, [System.StringComparison]::Ordinal)) {
            throw "Fresh install reported mismatched version '$trimmedVer' (expected '$trimmedExp', exit $ExitCode): $detail"
        }
    }
    if (
        -not $parsed.PSObject.Properties['elapsedMs'] -or
        $null -eq $parsed.elapsedMs -or
        ((-not ($parsed.elapsedMs -is [int])) -and (-not ($parsed.elapsedMs -is [long]))) -or
        ([long]$parsed.elapsedMs -lt 0L)
    ) {
        throw "Fresh install returned missing, negative, or non-integer elapsedMs (exit $ExitCode): $detail"
    }

    return $parsed
}
