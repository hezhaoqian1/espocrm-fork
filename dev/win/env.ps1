Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-EspoPaths {
    $repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
    $toolsRoot = if ($env:ESPO_TOOLS_ROOT) { $env:ESPO_TOOLS_ROOT } else { 'D:\learn-data\tools' }
    $tmpRoot = if ($env:ESPO_TMP_ROOT) { $env:ESPO_TMP_ROOT } else { 'D:\learn-data\.tmp' }
    $cacheRoot = if ($env:ESPO_CACHE_ROOT) { $env:ESPO_CACHE_ROOT } else { 'D:\learn-data\.cache' }

    $phpDir = Join-Path $toolsRoot 'php'
    $composerDir = Join-Path $toolsRoot 'composer'
    $mariaDbDir = Join-Path $toolsRoot 'mariadb'
    $nodeDir = Join-Path $toolsRoot 'node'

    $credentialsFile = if ($env:ESPO_CREDENTIALS_FILE) {
        $env:ESPO_CREDENTIALS_FILE
    } else {
        Join-Path $mariaDbDir 'dev-credentials.json'
    }

    return [pscustomobject]@{
        RepoRoot         = $repoRoot
        ToolsRoot        = $toolsRoot
        TmpDir           = $tmpRoot
        CacheDir         = $cacheRoot
        PhpDir           = $phpDir
        PhpExe           = Join-Path $phpDir 'php.exe'
        PhpIni           = Join-Path $phpDir 'php.ini'
        CaCertFile       = Join-Path $phpDir 'extras\ssl\cacert.pem'
        PhpSessionDir    = Join-Path $tmpRoot 'php-sessions'
        ComposerDir      = $composerDir
        ComposerPhar     = Join-Path $composerDir 'composer.phar'
        ComposerBat      = Join-Path $composerDir 'composer.bat'
        ComposerCacheDir = Join-Path $cacheRoot 'composer'
        ComposerHome     = Join-Path $cacheRoot 'composer-home'
        MariaDbDir       = $mariaDbDir
        MariaDbBinDir    = Join-Path $mariaDbDir 'bin'
        MariaDbDataDir   = Join-Path $mariaDbDir 'data'
        MariaDbIni       = Join-Path $mariaDbDir 'my.ini'
        MariaDbPidFile   = Join-Path $mariaDbDir 'mariadb.pid'
        MariaDbTmpDir    = Join-Path $tmpRoot 'mariadb'
        NodeDir          = $nodeDir
        NpmCacheDir      = Join-Path $cacheRoot 'npm'
        CredentialsFile  = $credentialsFile
    }
}

function Initialize-EspoToolEnv {
    param(
        [switch]$IncludeGitUnixBin
    )

    $paths = Get-EspoPaths

    foreach ($dir in @(
        $paths.TmpDir,
        $paths.CacheDir,
        $paths.PhpSessionDir,
        $paths.ComposerCacheDir,
        $paths.ComposerHome,
        $paths.NpmCacheDir,
        $paths.MariaDbTmpDir
    )) {
        if (-not (Test-Path -LiteralPath $dir)) {
            New-Item -ItemType Directory -Path $dir -Force | Out-Null
        }
    }

    $env:TEMP = $paths.TmpDir
    $env:TMP = $paths.TmpDir
    $env:COMPOSER_CACHE_DIR = $paths.ComposerCacheDir
    $env:COMPOSER_HOME = $paths.ComposerHome
    $env:npm_config_cache = $paths.NpmCacheDir

    $prependDirs = [System.Collections.Generic.List[string]]::new()

    foreach ($dir in @($paths.PhpDir, $paths.ComposerDir, $paths.MariaDbBinDir, $paths.NodeDir)) {
        if (Test-Path -LiteralPath $dir) {
            $prependDirs.Add($dir)
        }
    }

    if ($IncludeGitUnixBin) {
        $gitCmd = Get-Command git.exe -ErrorAction SilentlyContinue
        if ($gitCmd) {
            $gitRoot = Split-Path (Split-Path $gitCmd.Source -Parent) -Parent
            $gitUsrBin = Join-Path $gitRoot 'usr\bin'
            if (Test-Path -LiteralPath $gitUsrBin) {
                $prependDirs.Add($gitUsrBin)
            }
        }
    }

    $currentParts = @($env:PATH -split ';' | Where-Object { $_ -ne '' })
    $newParts = [System.Collections.Generic.List[string]]::new()

    foreach ($d in $prependDirs) {
        if (-not ($newParts -contains $d)) {
            $newParts.Add($d)
        }
    }
    foreach ($d in $currentParts) {
        if (-not ($newParts -contains $d)) {
            $newParts.Add($d)
        }
    }

    $env:PATH = ($newParts -join ';')
    return $paths
}

function New-EspoRandomToken {
    param(
        [int]$Length = 24
    )

    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'
    $chars = New-Object char[] $Length
    for ($i = 0; $i -lt $Length; $i++) {
        $idx = [System.Security.Cryptography.RandomNumberGenerator]::GetInt32(0, $alphabet.Length)
        $chars[$i] = $alphabet[$idx]
    }
    return -join $chars
}

function Get-EspoDevCredentials {
    param(
        [switch]$CreateIfMissing,
        [switch]$RequireAdmin,
        [switch]$RequireRoot,
        [Nullable[int]]$DefaultDbPort = $null
    )

    $paths = Get-EspoPaths
    $credFile = $paths.CredentialsFile
    $stored = $null

    if (Test-Path -LiteralPath $credFile) {
        $stored = Get-Content -LiteralPath $credFile -Raw -Encoding UTF8 | ConvertFrom-Json
    } elseif ($CreateIfMissing) {
        $credDir = Split-Path $credFile -Parent
        if (-not (Test-Path -LiteralPath $credDir)) {
            New-Item -ItemType Directory -Path $credDir -Force | Out-Null
        }

        $initEnvOrDefault = {
            param([string]$EnvName, $Fallback)
            $v = [System.Environment]::GetEnvironmentVariable($EnvName)
            if (-not [string]::IsNullOrEmpty($v)) { return $v }
            return $Fallback
        }

        $fallbackPort = if ($null -ne $DefaultDbPort) { [int]$DefaultDbPort } else { 3306 }
        $initDbPort = [int](& $initEnvOrDefault 'ESPO_DB_PORT' $fallbackPort)
        Assert-SafeCoreDbPort -Port $initDbPort

        $stored = [ordered]@{
            generatedAt    = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
            dbHost         = & $initEnvOrDefault 'ESPO_DB_HOST' '127.0.0.1'
            dbPort         = $initDbPort
            dbName         = & $initEnvOrDefault 'ESPO_DB_NAME' 'espocrm_core'
            dbTestName     = & $initEnvOrDefault 'ESPO_DB_TEST_NAME' 'espocrm_core_test'
            dbUser         = & $initEnvOrDefault 'ESPO_DB_USER' 'espocrm_dev'
            dbPassword     = & $initEnvOrDefault 'ESPO_DB_PASSWORD' (New-EspoRandomToken -Length 24)
            dbRootPassword = & $initEnvOrDefault 'ESPO_DB_ROOT_PASSWORD' (New-EspoRandomToken -Length 24)
            adminUser      = & $initEnvOrDefault 'ESPO_ADMIN_USER' 'admin'
            adminPassword  = & $initEnvOrDefault 'ESPO_ADMIN_PASSWORD' (New-EspoRandomToken -Length 20)
        }

        $json = $stored | ConvertTo-Json -Depth 3
        [System.IO.File]::WriteAllText($credFile, $json + "`n", [System.Text.UTF8Encoding]::new($false))

        # Best-effort user-only ACL restriction on local credentials file (Modify allows read/write/delete by owner)
        try {
            $currentUser = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
            & icacls.exe $credFile /inheritance:r /grant:r "${currentUser}:(M)" | Out-Null
        } catch {
            # Non-fatal on restricted filesystems
        }

        $stored = Get-Content -LiteralPath $credFile -Raw -Encoding UTF8 | ConvertFrom-Json
    }

    $getVal = {
        param([string]$EnvName, [string]$PropName, $DefaultVal)
        $envVal = [System.Environment]::GetEnvironmentVariable($EnvName)
        if (-not [string]::IsNullOrEmpty($envVal)) {
            return $envVal
        }
        if ($null -ne $stored -and $null -ne $stored.PSObject.Properties[$PropName]) {
            $propVal = $stored.$PropName
            if ($null -ne $propVal -and "$propVal" -ne '') {
                return $propVal
            }
        }
        return $DefaultVal
    }

    $dbHost = & $getVal 'ESPO_DB_HOST' 'dbHost' '127.0.0.1'
    $dbPort = [int](& $getVal 'ESPO_DB_PORT' 'dbPort' 3306)
    Assert-SafeCoreDbPort -Port $dbPort
    $dbName = & $getVal 'ESPO_DB_NAME' 'dbName' 'espocrm_core'
    $dbTestName = & $getVal 'ESPO_DB_TEST_NAME' 'dbTestName' 'espocrm_core_test'
    $dbUser = & $getVal 'ESPO_DB_USER' 'dbUser' 'espocrm_dev'
    $dbPassword = & $getVal 'ESPO_DB_PASSWORD' 'dbPassword' $null
    $dbRootPassword = & $getVal 'ESPO_DB_ROOT_PASSWORD' 'dbRootPassword' $null
    $adminUser = & $getVal 'ESPO_ADMIN_USER' 'adminUser' 'admin'
    $adminPassword = & $getVal 'ESPO_ADMIN_PASSWORD' 'adminPassword' $null

    if ($RequireRoot -and -not $dbRootPassword) {
        throw "Local DB root credentials not initialized at '$credFile'. Run 'dev/win/db.ps1 -Action init' or provide ESPO_DB_ROOT_PASSWORD."
    }
    if ((-not $RequireRoot) -and (-not $dbPassword)) {
        throw "Local DB credentials not initialized at '$credFile'. Run 'dev/win/db.ps1 -Action init' or provide ESPO_DB_PASSWORD."
    }
    if ($RequireAdmin -and -not $adminPassword) {
        throw "Local admin credentials not initialized at '$credFile'. Run 'dev/win/db.ps1 -Action init' or provide ESPO_ADMIN_PASSWORD."
    }

    return [pscustomobject]@{
        CredentialsFile = $credFile
        DbHost          = $dbHost
        DbPort          = $dbPort
        DbName          = $dbName
        DbTestName      = $dbTestName
        DbUser          = $dbUser
        DbPassword      = if ($null -ne $dbPassword) { [string]$dbPassword } else { '' }
        DbRootPassword  = if ($null -ne $dbRootPassword) { [string]$dbRootPassword } else { '' }
        AdminUser       = $adminUser
        AdminPassword   = if ($null -ne $adminPassword) { [string]$adminPassword } else { '' }
    }
}

function Assert-SqlIdentifier {
    param(
        [Parameter(Mandatory)]
        [string]$Name
    )

    if ($Name -notmatch '^[A-Za-z_][A-Za-z0-9_]{0,63}$') {
        throw "Invalid SQL identifier '$Name'. Only ASCII letters, digits, and underscores are allowed."
    }
}

function Assert-SafeCoreDbPort {
    param(
        [Parameter(Mandatory)]
        [int]$Port
    )

    if ($Port -eq 3307 -or $Port -eq 8081) {
        throw "Port $Port is reserved for crm-qa. crm-core must use its own MariaDB port (default 3306)."
    }
    if ($Port -lt 1024 -or $Port -gt 65535) {
        throw "Invalid MariaDB port $Port. Expected a non-privileged port between 1024 and 65535."
    }
}

function Assert-SafeCoreAppPort {
    param(
        [Parameter(Mandatory)]
        [int]$Port
    )

    if ($Port -eq 3307 -or $Port -eq 8081) {
        throw "Port $Port is reserved for crm-qa. crm-core must use its own HTTP port (default 8080)."
    }
    if ($Port -lt 1024 -or $Port -gt 65535) {
        throw "Invalid HTTP port $Port. Expected a non-privileged port between 1024 and 65535."
    }
}

function Resolve-EspoDbPort {
    param(
        [Nullable[int]]$ExplicitPort = $null
    )

    $resolved = $null

    if ($null -ne $ExplicitPort) {
        $resolved = [int]$ExplicitPort
    } elseif (-not [string]::IsNullOrEmpty($env:ESPO_DB_PORT)) {
        $resolved = [int]$env:ESPO_DB_PORT
    } else {
        $paths = Get-EspoPaths
        if (Test-Path -LiteralPath $paths.CredentialsFile) {
            try {
                $stored = Get-Content -LiteralPath $paths.CredentialsFile -Raw -Encoding UTF8 | ConvertFrom-Json
            } catch {
                throw "Failed to parse '$($paths.CredentialsFile)' while resolving dbPort: $_"
            }

            if ($null -ne $stored -and $null -ne $stored.PSObject.Properties['dbPort'] -and "$($stored.dbPort)" -ne '') {
                $resolved = [int]$stored.dbPort
            }
        }

        if ($null -eq $resolved) {
            $resolved = 3306
        }
    }

    Assert-SafeCoreDbPort -Port $resolved
    return $resolved
}
