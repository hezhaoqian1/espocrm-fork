<#
.SYNOPSIS
    Manages the local portable MariaDB 11.4 instance for crm-core (strictly bound to 127.0.0.1:3306).
#>
[CmdletBinding()]
param(
    [ValidateSet('start', 'stop', 'status', 'init', 'reset-db')]
    [string]$Action = 'status',

    [string]$Database = '',

    [int]$Port = 3306,

    [switch]$ForceReinit
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'env.ps1')
$paths = Initialize-EspoToolEnv

$explicitPort = if ($PSBoundParameters.ContainsKey('Port')) { $Port } else { $null }
$Port = Resolve-EspoDbPort -ExplicitPort $explicitPort

$bindHost = '127.0.0.1'
$mariadbdExe = Join-Path $paths.MariaDbBinDir 'mariadbd.exe'
$mariadbExe = Join-Path $paths.MariaDbBinDir 'mariadb.exe'
$mariadbAdminExe = Join-Path $paths.MariaDbBinDir 'mariadb-admin.exe'
$mariadbInstallDbExe = Join-Path $paths.MariaDbBinDir 'mariadb-install-db.exe'
$errorLogPath = Join-Path $paths.MariaDbDataDir 'mariadb-error.log'

if (-not (Test-Path -LiteralPath $mariadbdExe)) {
    throw "MariaDB binaries not found at '$($paths.MariaDbBinDir)'. Run 'dev/win/install-tools.ps1' first."
}

function ConvertTo-MySqlStringLiteral {
    param([Parameter(Mandatory)][AllowEmptyString()][string]$Value)
    return "'" + $Value.Replace('\', '\\').Replace("'", "''") + "'"
}

function New-TempClientCnf {
    param(
        [Parameter(Mandatory)][string]$User,
        [AllowEmptyString()][string]$Secret = '',
        [int]$TargetPort = 3306
    )

    if ($User -match '[\r\n]' -or $Secret -match '[\r\n]') {
        throw 'Database user and password must not contain CR/LF control characters.'
    }

    $tmpFile = Join-Path $paths.TmpDir ("mdb-cli-" + [Guid]::NewGuid().ToString('N') + '.cnf')
    $escapedSecret = $Secret.Replace('\', '\\').Replace('"', '\"')
    $lines = @(
        '[client]',
        "host=$bindHost",
        "port=$TargetPort",
        "user=$User",
        'default-character-set=utf8mb4'
    )
    if ($Secret -ne '') {
        $lines += "password=`"$escapedSecret`""
    }
    [System.IO.File]::WriteAllText($tmpFile, ($lines -join "`r`n") + "`r`n", [System.Text.UTF8Encoding]::new($false))
    try {
        $currentUser = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
        & icacls.exe $tmpFile /inheritance:r /grant:r "${currentUser}:(M)" | Out-Null
    } catch {
        # Non-fatal on restricted filesystems
    }
    return $tmpFile
}

function Invoke-MariaDbSql {
    param(
        [Parameter(Mandatory)][string]$Sql,
        [Parameter(Mandatory)][string]$User,
        [AllowEmptyString()][string]$Secret = '',
        [int]$TargetPort = 3306
    )

    $cnf = New-TempClientCnf -User $User -Secret $Secret -TargetPort $TargetPort
    try {
        $Sql | & $mariadbExe "--defaults-file=$cnf" --protocol=TCP --batch --raw
        if ($LASTEXITCODE -ne 0) {
            throw "mariadb.exe exited with code $LASTEXITCODE."
        }
    } finally {
        Remove-Item -LiteralPath $cnf -Force -ErrorAction SilentlyContinue
    }
}

function Test-MariaDbListening {
    param([int]$TargetPort = 3306)

    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect($bindHost, $TargetPort, $null, $null)
        if ($iar.AsyncWaitHandle.WaitOne(500)) {
            $client.EndConnect($iar)
            return $true
        }
        return $false
    } catch {
        return $false
    } finally {
        $client.Dispose()
    }
}

function Test-MariaDbAuth {
    param(
        [string]$User = 'root',
        [AllowEmptyString()][string]$Secret = '',
        [int]$TargetPort = 3306
    )

    $cnf = New-TempClientCnf -User $User -Secret $Secret -TargetPort $TargetPort
    try {
        & $mariadbExe "--defaults-file=$cnf" --protocol=TCP --batch --skip-column-names -e 'SELECT 1' 2>$null | Out-Null
        return ($LASTEXITCODE -eq 0)
    } finally {
        Remove-Item -LiteralPath $cnf -Force -ErrorAction SilentlyContinue
    }
}

function Get-MariaDbProcess {
    if (Test-Path -LiteralPath $paths.MariaDbPidFile) {
        $pidText = (Get-Content -LiteralPath $paths.MariaDbPidFile -Raw -ErrorAction SilentlyContinue)
        if ($pidText -and $pidText.Trim() -match '^\d+$') {
            $procId = [int]$pidText.Trim()
            $proc = Get-Process -Id $procId -ErrorAction SilentlyContinue
            if ($proc -and $proc.ProcessName -match '^(mariadbd|mysqld)$') {
                $cim = Get-CimInstance Win32_Process -Filter "ProcessId = $procId" -ErrorAction SilentlyContinue
                if ($cim -and $cim.CommandLine -and $cim.CommandLine.IndexOf($paths.MariaDbIni, [System.StringComparison]::OrdinalIgnoreCase) -ge 0) {
                    return $proc
                }
            }
        }
    }
    return $null
}

function Write-MariaDbConfig {
    param([int]$TargetPort = 3306)

    $baseDirIni = $paths.MariaDbDir.Replace('\', '/')
    $dataDirIni = $paths.MariaDbDataDir.Replace('\', '/')
    $tmpDirIni = $paths.MariaDbTmpDir.Replace('\', '/')
    $pidFileIni = $paths.MariaDbPidFile.Replace('\', '/')
    $errLogIni = $errorLogPath.Replace('\', '/')

    $content = @(
        '[mysqld]',
        "basedir=$baseDirIni",
        "datadir=$dataDirIni",
        "tmpdir=$tmpDirIni",
        "bind-address=$bindHost",
        "port=$TargetPort",
        'character-set-server=utf8mb4',
        'collation-server=utf8mb4_unicode_ci',
        'max_allowed_packet=64M',
        'innodb_buffer_pool_size=256M',
        'innodb_log_file_size=64M',
        'max_connections=150',
        "pid-file=$pidFileIni",
        "log-error=$errLogIni",
        'skip-name-resolve',
        '',
        '[client]',
        "host=$bindHost",
        "port=$TargetPort",
        'default-character-set=utf8mb4',
        ''
    ) -join "`r`n"

    [System.IO.File]::WriteAllText($paths.MariaDbIni, $content, [System.Text.UTF8Encoding]::new($false))
}

function Start-MariaDbServer {
    param([int]$TargetPort = 3306)

    $existing = Get-MariaDbProcess
    if ($existing) {
        if (Test-MariaDbListening -TargetPort $TargetPort) {
            Write-Host "[MariaDB] Already running (PID $($existing.Id)) on ${bindHost}:${TargetPort}."
            return
        }
        throw "Managed MariaDB (PID $($existing.Id)) is already running on data directory '$($paths.MariaDbDataDir)' using a different port than $TargetPort. Stop it first ('dev/win/db.ps1 -Action stop') before starting on port $TargetPort."
    }

    if (Test-MariaDbListening -TargetPort $TargetPort) {
        throw "Port ${bindHost}:${TargetPort} is already in use by another process."
    }

    if (-not (Test-Path -LiteralPath (Join-Path $paths.MariaDbDataDir 'mysql'))) {
        throw "MariaDB data directory is not initialized at '$($paths.MariaDbDataDir)'. Run 'dev/win/db.ps1 -Action init' first."
    }

    Write-MariaDbConfig -TargetPort $TargetPort

    $startArgs = @(
        "`"--defaults-file=$($paths.MariaDbIni)`"",
        "--bind-address=$bindHost",
        "--port=$TargetPort"
    )

    Write-Host "[MariaDB] Starting on ${bindHost}:${TargetPort}..."
    $proc = Start-Process -FilePath $mariadbdExe -ArgumentList $startArgs -WindowStyle Hidden -PassThru

    $deadline = (Get-Date).AddSeconds(30)
    while ((Get-Date) -lt $deadline) {
        if ($proc.HasExited) {
            $errTail = if (Test-Path -LiteralPath $errorLogPath) {
                (Get-Content -LiteralPath $errorLogPath -Tail 30) -join "`n"
            } else {
                '(no error log found)'
            }
            throw "mariadbd.exe exited prematurely (code $($proc.ExitCode)). Error log:`n$errTail"
        }

        if (Test-MariaDbListening -TargetPort $TargetPort) {
            Start-Sleep -Milliseconds 300
            Write-Host "[MariaDB] Started (PID $($proc.Id)) on ${bindHost}:${TargetPort}."
            return
        }

        Start-Sleep -Milliseconds 250
    }

    if (-not $proc.HasExited) {
        Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
    }
    Remove-Item -LiteralPath $paths.MariaDbPidFile -Force -ErrorAction SilentlyContinue
    throw "Timed out waiting for MariaDB to listen on ${bindHost}:${TargetPort}."
}

function Stop-MariaDbServer {
    param([int]$TargetPort = 3306)

    $proc = Get-MariaDbProcess
    $stopPort = $TargetPort
    if ($proc -and -not (Test-MariaDbListening -TargetPort $stopPort)) {
        $cim = Get-CimInstance Win32_Process -Filter "ProcessId = $($proc.Id)" -ErrorAction SilentlyContinue
        if ($cim -and $cim.CommandLine -and $cim.CommandLine -match '--port=(\d+)') {
            $detectedPort = [int]$Matches[1]
            if ($detectedPort -ne 3307 -and $detectedPort -ne 8081 -and (Test-MariaDbListening -TargetPort $detectedPort)) {
                $stopPort = $detectedPort
            }
        }
    }
    $listening = Test-MariaDbListening -TargetPort $stopPort

    if (-not $proc -and -not $listening) {
        Remove-Item -LiteralPath $paths.MariaDbPidFile -Force -ErrorAction SilentlyContinue
        Write-Host "[MariaDB] Already stopped."
        return
    }

    Write-Host "[MariaDB] Stopping server on ${bindHost}:${stopPort}..."
    $shutdownRequested = $false

    try {
        $creds = Get-EspoDevCredentials -RequireRoot
        if ($creds.DbRootPassword) {
            $cnf = New-TempClientCnf -User 'root' -Secret $creds.DbRootPassword -TargetPort $stopPort
            try {
                & $mariadbAdminExe "--defaults-file=$cnf" --protocol=TCP shutdown 2>$null
                if ($LASTEXITCODE -eq 0) {
                    $shutdownRequested = $true
                }
            } finally {
                Remove-Item -LiteralPath $cnf -Force -ErrorAction SilentlyContinue
            }
        }
    } catch {
        # Fall back to passwordless shutdown attempt only if we own the tracked PID
    }

    if (-not $shutdownRequested -and $null -ne $proc) {
        $cnfEmpty = New-TempClientCnf -User 'root' -Secret '' -TargetPort $stopPort
        try {
            & $mariadbAdminExe "--defaults-file=$cnfEmpty" --protocol=TCP shutdown 2>$null
            if ($LASTEXITCODE -eq 0) {
                $shutdownRequested = $true
            }
        } finally {
            Remove-Item -LiteralPath $cnfEmpty -Force -ErrorAction SilentlyContinue
        }
    }

    $deadline = (Get-Date).AddSeconds(20)
    while ((Get-Date) -lt $deadline) {
        $stillRunning = Get-MariaDbProcess
        if (-not $stillRunning -and -not (Test-MariaDbListening -TargetPort $stopPort)) {
            Remove-Item -LiteralPath $paths.MariaDbPidFile -Force -ErrorAction SilentlyContinue
            Write-Host '[MariaDB] Stopped cleanly.'
            return
        }
        Start-Sleep -Milliseconds 250
    }

    $proc = Get-MariaDbProcess
    if ($proc) {
        Write-Warning "[MariaDB] Graceful shutdown timed out; stopping PID $($proc.Id)."
        Stop-Process -Id $proc.Id -Force
        Start-Sleep -Seconds 1
    }
    Remove-Item -LiteralPath $paths.MariaDbPidFile -Force -ErrorAction SilentlyContinue
    if (Test-MariaDbListening -TargetPort $stopPort) {
        throw "Failed to stop MariaDB: port ${bindHost}:${stopPort} is still listening."
    }
    Write-Host '[MariaDB] Stopped.'
}

function Initialize-MariaDb {
    param([int]$TargetPort = 3306, [switch]$Reinit)

    $creds = Get-EspoDevCredentials -CreateIfMissing -RequireRoot -DefaultDbPort $TargetPort
    if (-not $creds.DbRootPassword -or -not $creds.DbPassword) {
        throw 'Database root/dev credentials missing; ensure dev-credentials.json exists or ESPO_DB_ROOT_PASSWORD and ESPO_DB_PASSWORD are set.'
    }
    if ($creds.DbRootPassword -match '[\r\n\0]' -or $creds.DbPassword -match '[\r\n\0]') {
        throw 'Database passwords must not contain CR, LF, or NUL control characters.'
    }

    $mysqlSystemDir = Join-Path $paths.MariaDbDataDir 'mysql'
    if ($Reinit -and (Test-Path -LiteralPath $paths.MariaDbDataDir)) {
        Stop-MariaDbServer -TargetPort $TargetPort
        Remove-Item -LiteralPath $paths.MariaDbDataDir -Recurse -Force
    }

    $freshDataDir = -not (Test-Path -LiteralPath $mysqlSystemDir)
    if ($freshDataDir) {
        Write-Host "[MariaDB] Initializing data directory at '$($paths.MariaDbDataDir)'..."
        if (-not (Test-Path -LiteralPath $paths.MariaDbDataDir)) {
            New-Item -ItemType Directory -Path $paths.MariaDbDataDir -Force | Out-Null
        }
        & $mariadbInstallDbExe "--datadir=$($paths.MariaDbDataDir)" "--port=$TargetPort"
        if ($LASTEXITCODE -ne 0) {
            throw "mariadb-install-db.exe failed with exit code $LASTEXITCODE."
        }
        # Remove default my.ini dropped inside data dir so top-level my.ini is single source of truth
        Remove-Item -LiteralPath (Join-Path $paths.MariaDbDataDir 'my.ini') -Force -ErrorAction SilentlyContinue
    } else {
        Write-Host "[MariaDB] Data directory already exists at '$($paths.MariaDbDataDir)'."
    }

    Start-MariaDbServer -TargetPort $TargetPort

    # Determine whether root already has our configured password or is freshly passwordless
    $activeRootSecret = $null
    if (Test-MariaDbAuth -User 'root' -Secret $creds.DbRootPassword -TargetPort $TargetPort) {
        $activeRootSecret = $creds.DbRootPassword
    } elseif (Test-MariaDbAuth -User 'root' -Secret '' -TargetPort $TargetPort) {
        $activeRootSecret = ''
    } else {
        throw "Unable to authenticate as 'root' on ${bindHost}:${TargetPort} with credentials from '$($creds.CredentialsFile)'."
    }

    Assert-SqlIdentifier -Name $creds.DbUser
    Assert-SqlIdentifier -Name $creds.DbName
    Assert-SqlIdentifier -Name $creds.DbTestName

    $rootPwdLit = ConvertTo-MySqlStringLiteral -Value $creds.DbRootPassword
    $devUserLit = ConvertTo-MySqlStringLiteral -Value $creds.DbUser
    $devPwdLit = ConvertTo-MySqlStringLiteral -Value $creds.DbPassword
    $coreDb = $creds.DbName
    $coreTestDb = $creds.DbTestName

    $setupSql = @"
DELETE FROM mysql.global_priv WHERE User='';
DELETE FROM mysql.global_priv WHERE User='root' AND Host NOT IN ('localhost', '127.0.0.1');
DELETE FROM mysql.proxies_priv WHERE User='root' AND Host NOT IN ('localhost', '127.0.0.1');
FLUSH PRIVILEGES;
CREATE USER IF NOT EXISTS 'root'@'localhost' IDENTIFIED BY $rootPwdLit;
GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION;
CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY $rootPwdLit;
GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;
ALTER USER 'root'@'localhost' IDENTIFIED BY $rootPwdLit;
ALTER USER 'root'@'127.0.0.1' IDENTIFIED BY $rootPwdLit;
CREATE DATABASE IF NOT EXISTS ``$coreDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS ``$coreTestDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS $devUserLit@'127.0.0.1' IDENTIFIED BY $devPwdLit;
CREATE USER IF NOT EXISTS $devUserLit@'localhost' IDENTIFIED BY $devPwdLit;
ALTER USER $devUserLit@'127.0.0.1' IDENTIFIED BY $devPwdLit;
ALTER USER $devUserLit@'localhost' IDENTIFIED BY $devPwdLit;
GRANT ALL PRIVILEGES ON ``$coreDb``.* TO $devUserLit@'127.0.0.1';
GRANT ALL PRIVILEGES ON ``$coreDb``.* TO $devUserLit@'localhost';
GRANT ALL PRIVILEGES ON ``$coreTestDb``.* TO $devUserLit@'127.0.0.1';
GRANT ALL PRIVILEGES ON ``$coreTestDb``.* TO $devUserLit@'localhost';
FLUSH PRIVILEGES;
"@

    Write-Host "[MariaDB] Configuring local accounts and schemas ($coreDb, $coreTestDb)..."
    Invoke-MariaDbSql -Sql $setupSql -User 'root' -Secret $activeRootSecret -TargetPort $TargetPort

    # Verify dev user connection
    if (-not (Test-MariaDbAuth -User $creds.DbUser -Secret $creds.DbPassword -TargetPort $TargetPort)) {
        throw "Verification failed: '$($creds.DbUser)' cannot authenticate to ${bindHost}:${TargetPort}."
    }

    Write-Host "[MariaDB] Init complete. Credentials file: $($creds.CredentialsFile)"
    Write-Host "[MariaDB] Schemas ready on ${bindHost}:${TargetPort}: $coreDb, $coreTestDb (user: $($creds.DbUser))"
}

function Reset-MariaDbSchema {
    param([string]$TargetDb, [int]$TargetPort = 3306)

    $creds = Get-EspoDevCredentials -RequireRoot
    if (-not $creds.DbRootPassword) {
        throw 'Root credential missing; ensure dev-credentials.json exists or ESPO_DB_ROOT_PASSWORD is set.'
    }

    $dbName = if ($TargetDb) { $TargetDb } else { $creds.DbName }
    Assert-SqlIdentifier -Name $dbName
    Assert-SqlIdentifier -Name $creds.DbUser

    if (-not (Test-MariaDbListening -TargetPort $TargetPort)) {
        Start-MariaDbServer -TargetPort $TargetPort
    }

    $devUserLit = ConvertTo-MySqlStringLiteral -Value $creds.DbUser
    $sql = @"
DROP DATABASE IF EXISTS ``$dbName``;
CREATE DATABASE ``$dbName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON ``$dbName``.* TO $devUserLit@'127.0.0.1';
GRANT ALL PRIVILEGES ON ``$dbName``.* TO $devUserLit@'localhost';
FLUSH PRIVILEGES;
"@

    Invoke-MariaDbSql -Sql $sql -User 'root' -Secret $creds.DbRootPassword -TargetPort $TargetPort
    Write-Host "[MariaDB] Reset database '$dbName' cleanly on ${bindHost}:${TargetPort}."
}

function Show-MariaDbStatus {
    param([int]$TargetPort = 3306)

    $proc = Get-MariaDbProcess
    $listening = Test-MariaDbListening -TargetPort $TargetPort

    if ($proc -and $listening) {
        $bindInfo = Get-NetTCPConnection -LocalPort $TargetPort -State Listen -ErrorAction SilentlyContinue |
            Select-Object -ExpandProperty LocalAddress -Unique
        Write-Host "[MariaDB] RUNNING (PID $($proc.Id)) on $($bindInfo -join ', '):$TargetPort"
    } elseif ($listening) {
        Write-Host "[MariaDB] LISTENING on ${bindHost}:${TargetPort} (no matching PID file at $($paths.MariaDbPidFile))"
    } else {
        Write-Host "[MariaDB] STOPPED (port $TargetPort)"
    }
}

switch ($Action) {
    'init'     { Initialize-MariaDb -TargetPort $Port -Reinit:$ForceReinit }
    'start'    { Start-MariaDbServer -TargetPort $Port }
    'stop'     { Stop-MariaDbServer -TargetPort $Port }
    'status'   { Show-MariaDbStatus -TargetPort $Port }
    'reset-db' { Reset-MariaDbSchema -TargetDb $Database -TargetPort $Port }
}
