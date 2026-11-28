<#
.SYNOPSIS
    Idempotent portable toolchain installer for EspoCRM on Windows (PHP 8.4, Composer 2, MariaDB 11.4 LTS).
#>
[CmdletBinding()]
param(
    [switch]$Force
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'env.ps1')
$paths = Initialize-EspoToolEnv

Add-Type -AssemblyName System.IO.Compression.FileSystem

function Invoke-CurlDownload {
    param(
        [Parameter(Mandatory)][string]$Url,
        [Parameter(Mandatory)][string]$OutFile
    )

    $outDir = Split-Path $OutFile -Parent
    if (-not (Test-Path -LiteralPath $outDir)) {
        New-Item -ItemType Directory -Path $outDir -Force | Out-Null
    }

    & curl.exe -fsSL --retry 3 --retry-delay 2 -A 'Mozilla/5.0' -o $OutFile $Url
    if ($LASTEXITCODE -ne 0) {
        throw "Failed to download '$Url' (curl exit code $LASTEXITCODE)."
    }
}

function Invoke-CurlText {
    param(
        [Parameter(Mandatory)][string]$Url
    )

    $out = & curl.exe -fsSL --retry 3 --retry-delay 2 -A 'Mozilla/5.0' $Url
    if ($LASTEXITCODE -ne 0) {
        throw "Failed to fetch '$Url' (curl exit code $LASTEXITCODE)."
    }
    return ($out -join "`n")
}

function Assert-Sha256 {
    param(
        [Parameter(Mandatory)][string]$FilePath,
        [Parameter(Mandatory)][string]$ExpectedHash
    )

    $actual = (Get-FileHash -LiteralPath $FilePath -Algorithm SHA256).Hash.ToLowerInvariant()
    $expected = $ExpectedHash.Trim().ToLowerInvariant()
    if ($actual -ne $expected) {
        throw "SHA256 mismatch for '$FilePath'. Expected '$expected', got '$actual'."
    }
}

function Assert-NoRunningBinariesInDir {
    param(
        [Parameter(Mandatory)][string]$TargetDir,
        [Parameter(Mandatory)][string[]]$ProcessNames
    )

    if (-not (Test-Path -LiteralPath $TargetDir)) {
        return
    }
    $normDir = (Resolve-Path -LiteralPath $TargetDir).Path.TrimEnd('\') + '\'
    $active = @()
    foreach ($name in $ProcessNames) {
        foreach ($proc in @(Get-Process -Name $name -ErrorAction SilentlyContinue)) {
            $exePath = $null
            try { $exePath = $proc.Path } catch { $exePath = $null }
            if ($exePath -and $exePath.StartsWith($normDir, [System.StringComparison]::OrdinalIgnoreCase)) {
                $active += "$($proc.ProcessName) (PID $($proc.Id))"
            }
        }
    }
    if ($active.Count -gt 0) {
        throw "Cannot overwrite '$TargetDir' while processes are running from it: $($active -join ', '). Stop them before running with -Force."
    }
}

function Move-DirectorySafe {
    param(
        [Parameter(Mandatory)][string]$SourceDir,
        [Parameter(Mandatory)][string]$DestinationDir
    )

    $srcRoot = [System.IO.Path]::GetPathRoot($SourceDir)
    $dstRoot = [System.IO.Path]::GetPathRoot($DestinationDir)
    if ($srcRoot -ieq $dstRoot) {
        Move-Item -LiteralPath $SourceDir -Destination $DestinationDir
    } else {
        Copy-Item -LiteralPath $SourceDir -Destination $DestinationDir -Recurse -Force
        Remove-Item -LiteralPath $SourceDir -Recurse -Force
    }
}

function Configure-PhpIni {
    param(
        [Parameter(Mandatory)]$Paths
    )

    $template = Join-Path $Paths.PhpDir 'php.ini-development'
    if (-not (Test-Path -LiteralPath $template)) {
        throw "PHP ini template not found at '$template'."
    }

    $lines = Get-Content -LiteralPath $template -Encoding UTF8
    $desiredExtensions = @(
        'openssl', 'zip', 'gd', 'mbstring', 'curl', 'exif',
        'pdo_mysql', 'mysqli', 'fileinfo', 'intl', 'bcmath', 'sockets',
        'sodium', 'gmp'
    )

    $availableDllExts = [System.Collections.Generic.List[string]]::new()
    foreach ($ext in $desiredExtensions) {
        $dllPath = Join-Path $Paths.PhpDir "ext\php_$ext.dll"
        if (Test-Path -LiteralPath $dllPath) {
            $availableDllExts.Add($ext)
        }
    }

    $caCertIni = $Paths.CaCertFile.Replace('\', '/')
    $tmpIni = $Paths.TmpDir.Replace('\', '/')
    $sessIni = $Paths.PhpSessionDir.Replace('\', '/')

    $customBlock = @(
        '',
        '; === EspoCRM Portable Windows Dev Configuration ===',
        'extension_dir = "ext"'
    )
    foreach ($ext in $availableDllExts) {
        $customBlock += "extension=$ext"
    }
    $customBlock += @(
        'memory_limit = 1024M',
        'max_execution_time = 180',
        'max_input_time = 180',
        'post_max_size = 50M',
        'upload_max_filesize = 50M',
        'date.timezone = UTC',
        'error_reporting = E_ALL',
        'display_errors = Off',
        'log_errors = On',
        "curl.cainfo = `"$caCertIni`"",
        "openssl.cafile = `"$caCertIni`"",
        "sys_temp_dir = `"$tmpIni`"",
        "upload_tmp_dir = `"$tmpIni`"",
        "session.save_path = `"$sessIni`""
    )

    $fullContent = ($lines -join "`r`n") + "`r`n" + ($customBlock -join "`r`n") + "`r`n"
    [System.IO.File]::WriteAllText($Paths.PhpIni, $fullContent, [System.Text.UTF8Encoding]::new($false))
    Write-Host "[PHP] Configured $($Paths.PhpIni) (DLL extensions: $($availableDllExts -join ', '))"
}

function Install-PortablePhp {
    param([Parameter(Mandatory)]$Paths, [switch]$ForceInstall)

    if ((Test-Path -LiteralPath $Paths.PhpExe) -and -not $ForceInstall) {
        Write-Host "[PHP] Already installed at $($Paths.PhpDir) (use -Force to reinstall)."
    } else {
        Write-Host '[PHP] Querying latest PHP 8.4 Windows x64 NTS release...'
        $relJson = Invoke-CurlText -Url 'https://windows.php.net/downloads/releases/releases.json' | ConvertFrom-Json
        $php84 = $relJson.'8.4'
        if (-not $php84 -or -not $php84.'nts-vs17-x64') {
            throw 'Could not locate PHP 8.4 nts-vs17-x64 release metadata.'
        }

        $zipName = $php84.'nts-vs17-x64'.zip.path
        $zipSha256 = $php84.'nts-vs17-x64'.zip.sha256
        $zipUrl = "https://windows.php.net/downloads/releases/$zipName"
        $zipPath = Join-Path $Paths.TmpDir $zipName
        $stageDir = Join-Path $Paths.TmpDir 'php-stage'

        Write-Host "[PHP] Downloading $zipName (PHP $($php84.version))..."
        Invoke-CurlDownload -Url $zipUrl -OutFile $zipPath
        Assert-Sha256 -FilePath $zipPath -ExpectedHash $zipSha256

        if (Test-Path -LiteralPath $stageDir) {
            Remove-Item -LiteralPath $stageDir -Recurse -Force
        }
        [System.IO.Compression.ZipFile]::ExtractToDirectory($zipPath, $stageDir)

        if (Test-Path -LiteralPath $Paths.PhpDir) {
            Assert-NoRunningBinariesInDir -TargetDir $Paths.PhpDir -ProcessNames @('php', 'php-cgi')
            Remove-Item -LiteralPath $Paths.PhpDir -Recurse -Force
        }
        New-Item -ItemType Directory -Path (Split-Path $Paths.PhpDir -Parent) -Force | Out-Null
        Move-DirectorySafe -SourceDir $stageDir -DestinationDir $Paths.PhpDir
        Remove-Item -LiteralPath $zipPath -Force -ErrorAction SilentlyContinue
        Write-Host "[PHP] Installed PHP $($php84.version) to $($Paths.PhpDir)"
    }

    if (-not (Test-Path -LiteralPath $Paths.CaCertFile) -or $ForceInstall) {
        Write-Host '[PHP] Downloading Mozilla CA bundle (cacert.pem)...'
        $caTmp = Join-Path $Paths.TmpDir 'cacert.pem'
        Invoke-CurlDownload -Url 'https://curl.se/ca/cacert.pem' -OutFile $caTmp
        $shaText = (Invoke-CurlText -Url 'https://curl.se/ca/cacert.pem.sha256').Trim()
        $expectedSha = ($shaText -split '\s+')[0]
        Assert-Sha256 -FilePath $caTmp -ExpectedHash $expectedSha

        $sslDir = Split-Path $Paths.CaCertFile -Parent
        if (-not (Test-Path -LiteralPath $sslDir)) {
            New-Item -ItemType Directory -Path $sslDir -Force | Out-Null
        }
        Move-Item -LiteralPath $caTmp -Destination $Paths.CaCertFile -Force
        Write-Host "[PHP] Installed CA bundle to $($Paths.CaCertFile)"
    }

    if (-not (Test-Path -LiteralPath $Paths.PhpIni) -or $ForceInstall) {
        Configure-PhpIni -Paths $Paths
    }
}

function Install-PortableComposer {
    param([Parameter(Mandatory)]$Paths, [switch]$ForceInstall)

    if (-not (Test-Path -LiteralPath $Paths.ComposerDir)) {
        New-Item -ItemType Directory -Path $Paths.ComposerDir -Force | Out-Null
    }

    if ((Test-Path -LiteralPath $Paths.ComposerPhar) -and (Test-Path -LiteralPath $Paths.ComposerBat) -and -not $ForceInstall) {
        Write-Host "[Composer] Already installed at $($Paths.ComposerDir) (use -Force to reinstall)."
        return
    }

    Write-Host '[Composer] Downloading latest Composer 2.x phar...'
    $pharTmp = Join-Path $Paths.TmpDir 'composer.phar'
    Invoke-CurlDownload -Url 'https://getcomposer.org/download/latest-2.x/composer.phar' -OutFile $pharTmp
    $shaText = (Invoke-CurlText -Url 'https://getcomposer.org/download/latest-2.x/composer.phar.sha256sum').Trim()
    $expectedSha = ($shaText -split '\s+')[0]
    Assert-Sha256 -FilePath $pharTmp -ExpectedHash $expectedSha

    Move-Item -LiteralPath $pharTmp -Destination $Paths.ComposerPhar -Force

    $batContent = "@echo off`r`n`"$($Paths.PhpExe)`" `"$($Paths.ComposerPhar)`" %*`r`n"
    [System.IO.File]::WriteAllText($Paths.ComposerBat, $batContent, [System.Text.Encoding]::ASCII)
    Write-Host "[Composer] Installed to $($Paths.ComposerDir)"
}

function Install-PortableMariaDb {
    param([Parameter(Mandatory)]$Paths, [switch]$ForceInstall)

    $mariadbdExe = Join-Path $Paths.MariaDbBinDir 'mariadbd.exe'
    if ((Test-Path -LiteralPath $mariadbdExe) -and -not $ForceInstall) {
        Write-Host "[MariaDB] Already installed at $($Paths.MariaDbDir) (use -Force to reinstall)."
        return
    }

    Write-Host '[MariaDB] Querying latest MariaDB 11.4 LTS Windows x64 zip...'
    $mdbJson = Invoke-CurlText -Url 'https://downloads.mariadb.org/rest-api/mariadb/11.4/' | ConvertFrom-Json
    $latestKey = ($mdbJson.releases.PSObject.Properties | Select-Object -First 1).Name
    $release = $mdbJson.releases.$latestKey
    $zipAsset = $release.files | Where-Object { $_.file_name -like '*winx64.zip' } | Select-Object -First 1
    if (-not $zipAsset) {
        throw "Could not locate winx64.zip asset for MariaDB $latestKey."
    }

    $zipName = $zipAsset.file_name
    $zipUrl = ($zipAsset.file_download_url -replace '^http://', 'https://')
    $zipSha256 = $zipAsset.checksum.sha256sum
    $zipPath = Join-Path $Paths.TmpDir $zipName
    $stageDir = Join-Path $Paths.TmpDir 'mariadb-stage'

    Write-Host "[MariaDB] Downloading $zipName (MariaDB $latestKey)..."
    Invoke-CurlDownload -Url $zipUrl -OutFile $zipPath
    Assert-Sha256 -FilePath $zipPath -ExpectedHash $zipSha256

    if (Test-Path -LiteralPath $stageDir) {
        Remove-Item -LiteralPath $stageDir -Recurse -Force
    }
    Write-Host "[MariaDB] Extracting $zipName..."
    [System.IO.Compression.ZipFile]::ExtractToDirectory($zipPath, $stageDir)

    $innerDirs = @(Get-ChildItem -LiteralPath $stageDir -Directory)
    $sourceRoot = if ($innerDirs.Count -eq 1) { $innerDirs[0].FullName } else { $stageDir }

    if (-not (Test-Path -LiteralPath $Paths.MariaDbDir)) {
        New-Item -ItemType Directory -Path $Paths.MariaDbDir -Force | Out-Null
    } else {
        Assert-NoRunningBinariesInDir -TargetDir $Paths.MariaDbDir -ProcessNames @('mariadbd', 'mysqld', 'mariadb', 'mysql')
    }

    # Preserve existing local data dir, my.ini, and dev-credentials.json on -Force reinstall
    $preserveNames = @('data', 'my.ini', 'dev-credentials.json', 'mariadb.pid')
    Get-ChildItem -LiteralPath $Paths.MariaDbDir -Force | Where-Object {
        $preserveNames -notcontains $_.Name
    } | Remove-Item -Recurse -Force

    Get-ChildItem -LiteralPath $sourceRoot -Force | Where-Object {
        $preserveNames -notcontains $_.Name
    } | ForEach-Object {
        $destChild = Join-Path $Paths.MariaDbDir $_.Name
        if ($_.PSIsContainer) {
            Move-DirectorySafe -SourceDir $_.FullName -DestinationDir $destChild
        } else {
            Move-Item -LiteralPath $_.FullName -Destination $destChild -Force
        }
    }

    Remove-Item -LiteralPath $stageDir -Recurse -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath $zipPath -Force -ErrorAction SilentlyContinue
    Write-Host "[MariaDB] Installed MariaDB $latestKey to $($Paths.MariaDbDir)"
}

Install-PortablePhp -Paths $paths -ForceInstall:$Force
Install-PortableComposer -Paths $paths -ForceInstall:$Force
Install-PortableMariaDb -Paths $paths -ForceInstall:$Force

# Refresh PATH with newly installed tool directories
$paths = Initialize-EspoToolEnv

Write-Host ''
Write-Host '=== Installed Toolchain Verification ==='
$phpVerOut = & $paths.PhpExe -v 2>&1
if ($LASTEXITCODE -ne 0) {
    throw "PHP verification failed (exit $LASTEXITCODE): $($phpVerOut -join ' ')"
}
$phpVerOut | ForEach-Object { Write-Host $_ }
if (($phpVerOut -join "`n") -match '(?i)PHP Warning:|Unable to load dynamic library') {
    throw "PHP reported startup warnings:`n$($phpVerOut -join "`n")"
}

$loadedModules = @(& $paths.PhpExe -m 2>&1 | ForEach-Object { $_.ToString().Trim() })
$expectedModules = @(
    'bcmath', 'ctype', 'curl', 'dom', 'exif', 'fileinfo', 'gd', 'gmp',
    'iconv', 'intl', 'json', 'mbstring', 'mysqli', 'openssl', 'PDO',
    'pdo_mysql', 'sockets', 'sodium', 'xml', 'xmlwriter', 'zip'
)
$missingModules = @($expectedModules | Where-Object { $loadedModules -notcontains $_ })
foreach ($mod in ($expectedModules | Where-Object { $loadedModules -contains $_ } | Sort-Object)) {
    Write-Host "  ext: $mod"
}
if ($missingModules.Count -gt 0) {
    throw "Missing required/expected PHP extension(s): $($missingModules -join ', ')"
}

& $paths.ComposerBat --version
if ($LASTEXITCODE -ne 0) { throw "Composer verification failed (exit $LASTEXITCODE)." }
& (Join-Path $paths.MariaDbBinDir 'mariadbd.exe') --version
if ($LASTEXITCODE -ne 0) { throw "MariaDB verification failed (exit $LASTEXITCODE)." }
