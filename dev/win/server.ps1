<#
.SYNOPSIS
    Manages the local PHP built-in development server strictly bound to 127.0.0.1.
#>
[CmdletBinding()]
param(
    [ValidateSet('start', 'stop', 'status')]
    [string]$Action = 'status',

    [int]$Port = 8080
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'env.ps1')
$paths = Initialize-EspoToolEnv

if ($Port -eq 3307) {
    throw 'Port 3307 is reserved for crm-qa.'
}
if ($Port -lt 1024 -or $Port -gt 65535) {
    throw "Invalid port $Port. Expected a non-privileged port between 1024 and 65535."
}

$bindHost = '127.0.0.1'
$pidFile = Join-Path $paths.TmpDir "espo-php-server-$Port.pid"
$outLog = Join-Path $paths.TmpDir "espo-php-server-$Port.out.log"
$errLog = Join-Path $paths.TmpDir "espo-php-server-$Port.err.log"
$routerPhp = Join-Path $PSScriptRoot 'router.php'

function Get-PhpServerProcess {
    if (Test-Path -LiteralPath $pidFile) {
        $pidText = Get-Content -LiteralPath $pidFile -Raw -ErrorAction SilentlyContinue
        if ($pidText -and $pidText.Trim() -match '^\d+$') {
            $procId = [int]$pidText.Trim()
            $proc = Get-Process -Id $procId -ErrorAction SilentlyContinue
            if ($proc -and $proc.ProcessName -eq 'php') {
                $cim = Get-CimInstance Win32_Process -Filter "ProcessId = $procId" -ErrorAction SilentlyContinue
                if (
                    $cim -and $cim.CommandLine `
                    -and $cim.CommandLine.IndexOf("${bindHost}:${Port}", [System.StringComparison]::OrdinalIgnoreCase) -ge 0 `
                    -and $cim.CommandLine.IndexOf($routerPhp, [System.StringComparison]::OrdinalIgnoreCase) -ge 0
                ) {
                    return $proc
                }
            }
        }
    }
    return $null
}

function Test-PortListening {
    param([int]$TargetPort)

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

function Start-PhpServer {
    if (-not (Test-Path -LiteralPath $paths.PhpExe)) {
        throw "PHP not found at '$($paths.PhpExe)'. Run 'dev/win/install-tools.ps1' first."
    }

    $existing = Get-PhpServerProcess
    if ($existing -and (Test-PortListening -TargetPort $Port)) {
        Write-Host "[Server] Already running (PID $($existing.Id)) at http://${bindHost}:${Port}"
        return
    }

    if (Test-PortListening -TargetPort $Port) {
        throw "Port ${bindHost}:${Port} is already in use by another process."
    }

    $serverArgs = @(
        '-S', "${bindHost}:${Port}",
        '-t', "`"$($paths.RepoRoot)`"",
        "`"$routerPhp`""
    )

    Write-Host "[Server] Starting PHP built-in server at http://${bindHost}:${Port}..."
    $proc = Start-Process -FilePath $paths.PhpExe `
        -ArgumentList $serverArgs `
        -WorkingDirectory $paths.RepoRoot `
        -RedirectStandardOutput $outLog `
        -RedirectStandardError $errLog `
        -WindowStyle Hidden `
        -PassThru

    [System.IO.File]::WriteAllText($pidFile, [string]$proc.Id, [System.Text.Encoding]::ASCII)

    $deadline = (Get-Date).AddSeconds(15)
    while ((Get-Date) -lt $deadline) {
        if ($proc.HasExited) {
            $errTail = if (Test-Path -LiteralPath $errLog) {
                (Get-Content -LiteralPath $errLog -Tail 20) -join "`n"
            } else {
                '(no error output)'
            }
            Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
            throw "PHP server exited prematurely (code $($proc.ExitCode)):`n$errTail"
        }

        if (Test-PortListening -TargetPort $Port) {
            Write-Host "[Server] Started (PID $($proc.Id)) at http://${bindHost}:${Port}"
            return
        }
        Start-Sleep -Milliseconds 200
    }

    if (-not $proc.HasExited) {
        Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
    }
    Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
    throw "Timed out waiting for PHP server on http://${bindHost}:${Port}."
}

function Stop-PhpServer {
    $proc = Get-PhpServerProcess
    if ($proc) {
        Write-Host "[Server] Stopping PHP server (PID $($proc.Id)) on ${bindHost}:${Port}..."
        Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
        $deadline = (Get-Date).AddSeconds(5)
        while ((Get-Date) -lt $deadline) {
            if (-not (Get-Process -Id $proc.Id -ErrorAction SilentlyContinue) -and -not (Test-PortListening -TargetPort $Port)) {
                break
            }
            Start-Sleep -Milliseconds 150
        }
        Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
        Write-Host '[Server] Stopped.'
        return
    }

    Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
    if (Test-PortListening -TargetPort $Port) {
        Write-Warning "[Server] No tracked PID file, but port ${bindHost}:${Port} is still listening."
    } else {
        Write-Host "[Server] Already stopped (port $Port)."
    }
}

function Show-PhpServerStatus {
    $proc = Get-PhpServerProcess
    $listening = Test-PortListening -TargetPort $Port

    if ($proc -and $listening) {
        $bindInfo = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue |
            Select-Object -ExpandProperty LocalAddress -Unique
        Write-Host "[Server] RUNNING (PID $($proc.Id)) on $($bindInfo -join ', '):$Port"
    } elseif ($listening) {
        Write-Host "[Server] LISTENING on ${bindHost}:${Port} (untracked PID)"
    } else {
        Write-Host "[Server] STOPPED (port $Port)"
    }
}

switch ($Action) {
    'start'  { Start-PhpServer }
    'stop'   { Stop-PhpServer }
    'status' { Show-PhpServerStatus }
}
