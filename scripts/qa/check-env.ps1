#Requires -Version 7.3
[CmdletBinding()]
param(
    [switch]$Json,
    [string]$DbHost = '127.0.0.1',
    [ValidateRange(1, 65535)][int]$DbPort = 3307,
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [switch]$CheckLiveDb,
    [string[]]$RequiredDbNames = @(),
    [ValidateRange(1, 65535)][int]$HttpPort = 8081,
    [string]$PhpBin = '',
    [string]$ComposerBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$dbHostValid = $false
if (-not [string]::IsNullOrWhiteSpace($DbHost) -and $DbHost -notmatch '[\r\n]') {
    if ($DbHost.StartsWith('[')) {
        if ($DbHost.EndsWith(']') -and $DbHost.Length -ge 4) {
            $innerV6 = $DbHost.Substring(1, $DbHost.Length - 2)
            [System.Net.IPAddress]$ipV6Obj = $null
            if ($innerV6 -cmatch '\A[0-9A-Fa-f:.]+\z' -and $innerV6.Contains(':') -and [System.Net.IPAddress]::TryParse($innerV6, [ref]$ipV6Obj) -and $ipV6Obj.AddressFamily -eq [System.Net.Sockets.AddressFamily]::InterNetworkV6) {
                $dbHostValid = $true
            }
        }
    }
    elseif ($DbHost.Contains(':')) {
        [System.Net.IPAddress]$ipV6Obj = $null
        if ($DbHost -cmatch '\A[0-9A-Fa-f:.]+\z' -and [System.Net.IPAddress]::TryParse($DbHost, [ref]$ipV6Obj) -and $ipV6Obj.AddressFamily -eq [System.Net.Sockets.AddressFamily]::InterNetworkV6) {
            $dbHostValid = $true
        }
    }
    elseif ($DbHost.Length -le 253 -and $DbHost -cmatch '\A[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*\z') {
        if ($DbHost -cmatch '(?:\A|\.)[0-9]+\z') {
            $dbHostValid = ($DbHost -cmatch '\A(?:0|[1-9][0-9]?|1[0-9]{2}|2[0-4][0-9]|25[0-5])(?:\.(?:0|[1-9][0-9]?|1[0-9]{2}|2[0-4][0-9]|25[0-5])){3}\z')
        }
        else {
            $dbHostValid = $true
        }
    }
}
if (-not $dbHostValid) {
    throw "Invalid -DbHost value '$DbHost': must be a valid RFC 1123 hostname, IPv4, or IPv6 address (without port)."
}

$validatedDbNames = [System.Collections.Generic.List[string]]::new()
if ($PSBoundParameters.ContainsKey('RequiredDbNames') -and $null -eq $RequiredDbNames) {
    throw 'Invalid -RequiredDbNames value: must not be null (expected schema name(s) matching [A-Za-z0-9_]+).'
}
if ($null -ne $RequiredDbNames -and $RequiredDbNames.Count -gt 0) {
    $seenDbNames = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($rawDb in @($RequiredDbNames)) {
        if ($null -eq $rawDb) {
            continue
        }
        if ($rawDb -match '[\r\n]') {
            throw 'Invalid -RequiredDbNames value: schema names must match [A-Za-z0-9_]+ without newlines.'
        }
        foreach ($tok in ($rawDb -split ',')) {
            $trimmed = $tok.Trim(' ', "`t")
            if ($trimmed -eq '') {
                continue
            }
            if ($trimmed -cnotmatch '\A[A-Za-z0-9_]+\z') {
                throw "Invalid -RequiredDbNames value '$trimmed': only ASCII [A-Za-z0-9_] characters are allowed."
            }
            if ($seenDbNames.Add($trimmed)) {
                $validatedDbNames.Add($trimmed)
            }
        }
    }
    if ($validatedDbNames.Count -eq 0) {
        throw 'Invalid -RequiredDbNames value: must contain at least one non-empty schema name matching [A-Za-z0-9_]+.'
    }
}

. (Join-Path $PSScriptRoot 'common.ps1')

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults
$toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -ComposerBin $ComposerBin -MariaDbBinDir $MariaDbBinDir

$checks = [System.Collections.Generic.List[object]]::new()

function Add-EnvCheck {
    param(
        [string]$Name,
        [string]$Category,
        [ValidateSet('PASS', 'WARN', 'FAIL')][string]$Status,
        [string]$Value,
        [string]$Required,
        [string]$Remediation = ''
    )

    $checks.Add([PSCustomObject]@{
        name        = $Name
        category    = $Category
        status      = $Status
        value       = $Value
        required    = $Required
        remediation = $Remediation
    })
}

function Test-QaDirWritable {
    param(
        [string]$Path,
        [switch]$AllowParentIfMissing
    )

    $target = $Path
    $existed = Test-Path -LiteralPath $target -PathType Container
    if (-not $existed) {
        if (-not $AllowParentIfMissing) {
            return [PSCustomObject]@{ Writable = $false; Detail = "Directory does not exist: $target" }
        }
        $parent = Split-Path -Parent $target
        while (-not [string]::IsNullOrWhiteSpace($parent) -and -not (Test-Path -LiteralPath $parent -PathType Container)) {
            $parent = Split-Path -Parent $parent
        }
        if ([string]::IsNullOrWhiteSpace($parent)) {
            return [PSCustomObject]@{ Writable = $false; Detail = "No writable parent found for: $target" }
        }
        $target = $parent
    }

    $probeFile = Join-Path $target (".qa-write-probe-" + [Guid]::NewGuid().ToString('N') + '.tmp')
    try {
        [System.IO.File]::WriteAllText($probeFile, 'ok')
        return [PSCustomObject]@{
            Writable = $true
            Detail   = if ($existed) { 'Writable' } else { "Not yet created (parent writable: $target)" }
        }
    }
    catch {
        return [PSCustomObject]@{ Writable = $false; Detail = $_.Exception.Message }
    }
    finally {
        if (Test-Path -LiteralPath $probeFile) {
            Remove-Item -LiteralPath $probeFile -Force -ErrorAction SilentlyContinue
        }
    }
}

$phpToolsHint = Join-Path $defaults.ToolsRoot 'php'
$composerToolsHint = Join-Path $defaults.ToolsRoot 'composer'
$mariaToolsHint = Join-Path $defaults.ToolsRoot 'mariadb'
$mariaBinHint = if ($toolchain.MariaDbBinDir) { $toolchain.MariaDbBinDir } else { Join-Path $mariaToolsHint 'bin' }

# 1. PHP binary & PHP runtime self-check via check-env.php
$phpMeta = $null
if (-not $toolchain.PhpBin) {
    Add-EnvCheck `
        -Name 'PHP Binary' `
        -Category 'toolchain' `
        -Status 'FAIL' `
        -Value "Missing ($($toolchain.PhpSource))" `
        -Required 'PHP >=8.4.0 <8.6.0 (64-bit)' `
        -Remediation "Install 64-bit PHP 8.4 into $phpToolsHint (or override via `$env:ESPO_QA_TOOLS_ROOT / `$env:ESPO_PHP_BIN / -PhpBin)."
}
else {
    Add-EnvCheck `
        -Name 'PHP Binary' `
        -Category 'toolchain' `
        -Status 'PASS' `
        -Value "$($toolchain.PhpBin) [$($toolchain.PhpSource)]" `
        -Required 'PHP >=8.4.0 <8.6.0 (64-bit)'

    $phpCheckScript = Join-Path $PSScriptRoot 'check-env.php'
    $phpArgs = [System.Collections.Generic.List[string]]::new()
    $phpArgs.Add($phpCheckScript)
    $phpArgs.Add("--tools-root=$($defaults.ToolsRoot)")
    if ($CheckLiveDb) {
        $phpArgs.Add('--check-live-db')
        $phpArgs.Add("--db-host=$DbHost")
        $phpArgs.Add("--db-port=$DbPort")
        $phpArgs.Add("--db-user=$DbUser")
        if ([string]::IsNullOrEmpty($DbPassword)) {
            $phpArgs.Add('--no-db-password')
        }
        if ($validatedDbNames.Count -gt 0) {
            $phpArgs.Add("--db-names=$($validatedDbNames -join ',')")
        }
    }

    $prevDbPwd = $env:ESPO_QA_DB_PASSWORD
    $prevMysqlPwd = $env:MYSQL_PWD
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
        if (-not [string]::IsNullOrEmpty($DbPassword)) {
            $env:ESPO_QA_DB_PASSWORD = $DbPassword
        }
        else {
            Remove-Item Env:ESPO_QA_DB_PASSWORD -ErrorAction SilentlyContinue
        }
        $PSNativeCommandUseErrorActionPreference = $false

        $rawPhpOut = @(& $toolchain.PhpBin @phpArgs 2>&1)
        $phpExit = $LASTEXITCODE
    }
    catch {
        $rawPhpOut = @($_.Exception.Message)
        $phpExit = 1
    }
    finally {
        if ($null -eq $prevDbPwd) {
            Remove-Item Env:ESPO_QA_DB_PASSWORD -ErrorAction SilentlyContinue
        }
        else {
            $env:ESPO_QA_DB_PASSWORD = $prevDbPwd
        }
        if ($null -eq $prevMysqlPwd) {
            Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
        }
        else {
            $env:MYSQL_PWD = $prevMysqlPwd
        }
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    $phpStdout = (@($rawPhpOut | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
    $phpStderr = (@($rawPhpOut | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()

    function ConvertFrom-QaCheckEnvOutput {
        param(
            [AllowEmptyString()][string]$StdoutText = '',
            [AllowEmptyString()][string]$StderrText = ''
        )

        $isCheckEnvObject = {
            param([object]$Obj)
            if ($null -eq $Obj -or $Obj -isnot [PSCustomObject]) {
                return $false
            }
            if (-not $Obj.PSObject.Properties['ok'] -or ($Obj.ok -isnot [bool])) {
                return $false
            }
            if (-not $Obj.PSObject.Properties['checks'] -or $null -eq $Obj.checks -or ($Obj.checks -isnot [System.Array]) -or ($Obj.checks.Count -eq 0)) {
                return $false
            }
            if ($Obj.PSObject.Properties['phpVersion']) {
                if (($Obj.phpVersion -isnot [string]) -or [string]::IsNullOrWhiteSpace($Obj.phpVersion)) {
                    return $false
                }
            }
            foreach ($item in $Obj.checks) {
                if ($null -eq $item -or $item -isnot [PSCustomObject]) {
                    return $false
                }
                if (-not $item.PSObject.Properties['name'] -or ($item.name -isnot [string]) -or [string]::IsNullOrWhiteSpace($item.name)) {
                    return $false
                }
                if (-not $item.PSObject.Properties['status'] -or ($item.status -isnot [string]) -or ($item.status -cnotin @('PASS', 'WARN', 'FAIL'))) {
                    return $false
                }
            }
            return $true
        }

        $effectiveStart = -1
        $effectiveEnd = -1
        $effectiveSlice = ''
        $reportCount = 0
        $lastAnyStart = -1

        if (-not [string]::IsNullOrWhiteSpace($StdoutText)) {
            $len = $StdoutText.Length
            $i = 0
            $lastReportStart = -1
            $lastReportEnd = -1
            $lastReportSlice = ''

            while ($i -lt $len) {
                if ($StdoutText[$i] -ne '{') {
                    $i++
                    continue
                }
                $depth = 0
                $inStr = $false
                $escaped = $false
                $spanEnd = -1
                for ($j = $i; $j -lt $len; $j++) {
                    $ch = $StdoutText[$j]
                    if ($inStr) {
                        if ($escaped) {
                            $escaped = $false
                        }
                        elseif ($ch -eq '\') {
                            $escaped = $true
                        }
                        elseif ($ch -eq '"') {
                            $inStr = $false
                        }
                        continue
                    }
                    if ($ch -eq '"') {
                        $inStr = $true
                    }
                    elseif ($ch -eq '{') {
                        $depth++
                    }
                    elseif ($ch -eq '}') {
                        $depth--
                        if ($depth -eq 0) {
                            $spanEnd = $j
                            break
                        }
                    }
                }
                if ($spanEnd -ge $i) {
                    $candSpan = $StdoutText.Substring($i, $spanEnd - $i + 1)
                    $parsedOk = $false
                    try {
                        $parsedSpan = $candSpan | ConvertFrom-Json -ErrorAction Stop
                        if ($null -ne $parsedSpan -and $parsedSpan -is [PSCustomObject]) {
                            $parsedOk = $true
                            $lastAnyStart = $i
                            if (& $isCheckEnvObject $parsedSpan) {
                                $reportCount++
                                $lastReportStart = $i
                                $lastReportEnd = $spanEnd
                                $lastReportSlice = $candSpan
                            }
                        }
                    }
                    catch {
                    }
                    if ($parsedOk) {
                        $i = $spanEnd + 1
                    }
                    else {
                        $i++
                    }
                }
                else {
                    $i++
                }
            }

            if ($reportCount -eq 1 -and $lastReportStart -ge 0) {
                $effectiveStart = $lastReportStart
                $effectiveEnd = $lastReportEnd
                $effectiveSlice = $lastReportSlice
            }
        }

        if ($reportCount -gt 1) {
            $multiMsg = "Multiple check-env JSON report objects detected on stdout ($reportCount); failing closed."
            $combinedNoise = (@($StderrText, $multiMsg) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join ' | '
            return [PSCustomObject]@{
                JsonSlice     = ''
                LeadingNoise  = ''
                TrailingNoise = ''
                StartupNoise  = $combinedNoise
                NoiseStatus   = 'FAIL'
            }
        }

        if ($reportCount -eq 0 -and $lastAnyStart -ge 0) {
            $schemaMsg = 'Stdout contained JSON object(s) failing check-env report schema; failing closed.'
            $combinedNoise = (@($StderrText, $schemaMsg) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join ' | '
            return [PSCustomObject]@{
                JsonSlice     = ''
                LeadingNoise  = ''
                TrailingNoise = ''
                StartupNoise  = $combinedNoise
                NoiseStatus   = 'FAIL'
            }
        }

        $leadingNoise = if ($effectiveStart -gt 0) { $StdoutText.Substring(0, $effectiveStart).Trim() } else { '' }
        $trailingNoise = if ($effectiveStart -ge 0 -and $effectiveEnd -ge $effectiveStart -and $effectiveEnd -lt ($StdoutText.Length - 1)) {
            $StdoutText.Substring($effectiveEnd + 1).Trim()
        }
        else { '' }
        $jsonSliceOut = if ($effectiveStart -ge 0 -and $effectiveEnd -ge $effectiveStart) {
            $effectiveSlice
        }
        else {
            $StdoutText
        }
        $combinedNoise = (@($StderrText, $leadingNoise, $trailingNoise) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join ' | '
        $status = 'NONE'
        if (-not [string]::IsNullOrWhiteSpace($combinedNoise)) {
            $fatalPattern = '(?i)(\b(?:Fatal error|Parse error|Core Error|Compile error|Unable to initialize module)\b|Allowed memory size of \d+ bytes exhausted|\bUncaught\s+[A-Za-z0-9_\\]+)'
            $status = if ($combinedNoise -match $fatalPattern) { 'FAIL' } else { 'WARN' }
        }

        return [PSCustomObject]@{
            JsonSlice     = $jsonSliceOut
            LeadingNoise  = $leadingNoise
            TrailingNoise = $trailingNoise
            StartupNoise  = $combinedNoise
            NoiseStatus   = $status
        }
    }

    $parsedEnvOut = ConvertFrom-QaCheckEnvOutput -StdoutText $phpStdout -StderrText $phpStderr
    $startupNoise = [string]$parsedEnvOut.StartupNoise
    $jsonSlice = [string]$parsedEnvOut.JsonSlice

    if (-not [string]::IsNullOrWhiteSpace($startupNoise)) {
        $noiseStatus = [string]$parsedEnvOut.NoiseStatus
        Add-EnvCheck `
            -Name 'PHP Startup Warnings' `
            -Category 'php-ini' `
            -Status $noiseStatus `
            -Value ($startupNoise -replace "`r?`n", ' | ') `
            -Required 'Zero PHP startup/shutdown warnings or fatal module errors' `
            -Remediation "Inspect php.ini loaded by $($toolchain.PhpBin) and fix invalid extension/directive entries."
    }

    try {
        $phpMeta = $jsonSlice | ConvertFrom-Json
        if ($null -eq $phpMeta -or $phpMeta -isnot [PSCustomObject]) {
            throw 'check-env.php returned null or non-object JSON.'
        }
        if (-not $phpMeta.PSObject.Properties['checks'] -or $null -eq $phpMeta.checks -or ($phpMeta.checks -isnot [System.Array])) {
            throw 'check-env.php returned missing or non-array checks field.'
        }
        if ($phpMeta.PSObject.Properties['phpVersion'] -and (($phpMeta.phpVersion -isnot [string]) -or [string]::IsNullOrWhiteSpace($phpMeta.phpVersion))) {
            throw 'check-env.php returned invalid non-string or blank phpVersion.'
        }
        $phpChecksArr = @($phpMeta.checks)
        $phpFailCount = 0
        foreach ($c in $phpChecksArr) {
            if ($null -eq $c -or $c -isnot [PSCustomObject]) {
                throw 'check-env.php returned non-object check entry.'
            }
            if (-not $c.PSObject.Properties['name'] -or ($c.name -isnot [string]) -or [string]::IsNullOrWhiteSpace($c.name)) {
                throw 'check-env.php returned missing or invalid non-string check name.'
            }
            $cStatus = if ($c.PSObject.Properties['status'] -and $c.status -is [string]) { $c.status } else { '' }
            if ($cStatus -cnotin @('PASS', 'WARN', 'FAIL')) {
                throw "check-env.php returned invalid check status '$cStatus'."
            }
            if ($cStatus -ceq 'FAIL') { $phpFailCount++ }
            Add-EnvCheck `
                -Name ([string]$c.name) `
                -Category ([string]$c.category) `
                -Status $cStatus `
                -Value ([string]$c.value) `
                -Required ([string]$c.required) `
                -Remediation ([string]$c.remediation)
        }
        $phpOkStrict = $phpMeta.PSObject.Properties['ok'] -and ($phpMeta.ok -is [bool]) -and $phpMeta.ok
        if ($phpChecksArr.Count -eq 0 -or (($phpExit -ne 0 -or -not $phpOkStrict) -and $phpFailCount -eq 0)) {
            $okDisplay = if ($phpMeta.PSObject.Properties['ok']) { [string]$phpMeta.ok } else { '<missing>' }
            Add-EnvCheck `
                -Name 'PHP Runtime Probe (check-env.php)' `
                -Category 'php' `
                -Status 'FAIL' `
                -Value "check-env.php reported failure or empty check set (exit=$phpExit, ok=$okDisplay, checks=$($phpChecksArr.Count))" `
                -Required 'check-env.php exit=0, ok=true, non-empty checks' `
                -Remediation "Run `"$($toolchain.PhpBin)`" `"$phpCheckScript`" directly to inspect PHP startup/runtime failures."
        }
    }
    catch {
        $combinedOut = (@($phpStdout, $phpStderr) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join ' | '
        Add-EnvCheck `
            -Name 'PHP Runtime Probe (check-env.php)' `
            -Category 'php' `
            -Status 'FAIL' `
            -Value "Failed to parse JSON output (exit $phpExit): $($combinedOut.Substring(0, [Math]::Min(200, $combinedOut.Length)))" `
            -Required 'Valid JSON from scripts/qa/check-env.php' `
            -Remediation "Run `"$($toolchain.PhpBin)`" `"$phpCheckScript`" directly to inspect PHP startup/ini errors."
    }
}

# 2. Composer & vendor/autoload.php
function Select-QaFirstOutputLine {
    param(
        [AllowNull()][object[]]$RawOutput,
        [AllowEmptyString()][string]$PreferredPattern = ''
    )

    $stdoutLines = [System.Collections.Generic.List[string]]::new()
    $stderrLines = [System.Collections.Generic.List[string]]::new()
    if ($null -ne $RawOutput) {
        foreach ($item in $RawOutput) {
            if ($null -eq $item) { continue }
            $txt = $item.ToString().Trim()
            if ([string]::IsNullOrWhiteSpace($txt)) { continue }
            if ($item -is [System.Management.Automation.ErrorRecord]) {
                $stderrLines.Add($txt)
            }
            else {
                $stdoutLines.Add($txt)
            }
        }
    }

    if (-not [string]::IsNullOrWhiteSpace($PreferredPattern)) {
        foreach ($line in $stdoutLines) {
            if ($line -match $PreferredPattern) { return $line }
        }
    }
    if ($stdoutLines.Count -gt 0) {
        return $stdoutLines[0]
    }
    if (-not [string]::IsNullOrWhiteSpace($PreferredPattern)) {
        foreach ($line in $stderrLines) {
            if ($line -match $PreferredPattern) { return $line }
        }
    }
    if ($stderrLines.Count -gt 0) {
        return $stderrLines[0]
    }
    return ''
}

function Test-QaDbClientVersionOutput {
    param(
        [Parameter(Mandatory = $true)][int]$ExitCode,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$OutputLine
    )

    $trimmed = $OutputLine.Trim()
    if ($ExitCode -ne 0) {
        return [PSCustomObject]@{
            Ok     = $false
            Reason = "exit code $ExitCode$(if ($trimmed) { ": $trimmed" })"
        }
    }
    if ([string]::IsNullOrWhiteSpace($trimmed)) {
        return [PSCustomObject]@{
            Ok     = $false
            Reason = 'binary produced empty --version output'
        }
    }
    return [PSCustomObject]@{
        Ok     = $true
        Reason = ''
    }
}

function Test-QaDbBinaryVersionOutput {
    param(
        [Parameter(Mandatory = $true)][int]$ExitCode,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$OutputLine
    )

    $trimmed = $OutputLine.Trim()
    if ($ExitCode -ne 0) {
        return [PSCustomObject]@{
            Ok      = $false
            Engine  = 'Unknown'
            Version = ''
            Reason  = "binary exited with code $ExitCode"
        }
    }
    if ([string]::IsNullOrWhiteSpace($trimmed)) {
        return [PSCustomObject]@{
            Ok      = $false
            Engine  = 'Unknown'
            Version = ''
            Reason  = 'binary produced empty --version output'
        }
    }

    $isMariaDb = $trimmed -match '(?i)mariadb'
    $engine = if ($isMariaDb) { 'MariaDB' } else { 'MySQL' }
    $minVerStr = if ($isMariaDb) { '10.6.0' } else { '8.0.0' }

    # Prefer version token after 'Ver ' if present (mariadbd/mysqld standard format), else first X.Y[.Z]
    $verMatch = [regex]::Match($trimmed, '(?i)\bVer\s+([0-9]+\.[0-9]+(?:\.[0-9]+)?)')
    if (-not $verMatch.Success) {
        $verMatch = [regex]::Match($trimmed, '\b([0-9]+\.[0-9]+(?:\.[0-9]+)?)')
    }
    if (-not $verMatch.Success) {
        return [PSCustomObject]@{
            Ok      = $false
            Engine  = $engine
            Version = ''
            Reason  = "could not parse version number from '$trimmed'"
        }
    }

    $verNumStr = $verMatch.Groups[1].Value
    $normVerStr = if ($verNumStr -match '^[0-9]+\.[0-9]+$') { "$verNumStr.0" } else { $verNumStr }
    $verObj = $null
    $verOk = [version]::TryParse($normVerStr, [ref]$verObj) -and ($verObj -ge [version]$minVerStr)

    return [PSCustomObject]@{
        Ok      = $verOk
        Engine  = $engine
        Version = $verNumStr
        Reason  = if ($verOk) { '' } else { "$engine $verNumStr is below required >= $minVerStr" }
    }
}

if (-not $toolchain.ComposerBin) {
    Add-EnvCheck `
        -Name 'Composer Binary' `
        -Category 'toolchain' `
        -Status 'FAIL' `
        -Value "Missing ($($toolchain.ComposerSource))" `
        -Required 'Composer 2.x (composer.phar / composer.bat)' `
        -Remediation "Install Composer into $composerToolsHint (or override via `$env:ESPO_QA_TOOLS_ROOT / `$env:ESPO_COMPOSER_BIN / -ComposerBin)."
}
else {
    $composerDetail = "$($toolchain.ComposerBin) [$($toolchain.ComposerSource)]"
    $composerOk = $false
    $composerErr = ''
    if (-not $toolchain.PhpBin -and ($toolchain.ComposerBin -match '(?i)\.phar$')) {
        $composerErr = 'PHP executable is required to run composer.phar'
    }
    else {
        $prevNativePref = $PSNativeCommandUseErrorActionPreference
        $prevPath = $env:PATH
        $prevCompTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
        $prevCompTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
        $prevCompTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
        $composerProbeTmp = Join-Path $defaults.TmpRoot ("check-env-composer-p$PID-" + [Guid]::NewGuid().ToString('N').Substring(0, 8))
        try {
            New-Item -ItemType Directory -Path $composerProbeTmp -Force | Out-Null
            $PSNativeCommandUseErrorActionPreference = $false
            if ($toolchain.PhpBin) {
                $env:PATH = "$(Split-Path -Parent $toolchain.PhpBin);$env:PATH"
            }
            [Environment]::SetEnvironmentVariable('TEMP', $composerProbeTmp, 'Process')
            [Environment]::SetEnvironmentVariable('TMP', $composerProbeTmp, 'Process')
            [Environment]::SetEnvironmentVariable('TMPDIR', $composerProbeTmp, 'Process')
            $cVer = if ($toolchain.ComposerBin -match '(?i)\.phar$') {
                @(& $toolchain.PhpBin '-d' 'opcache.enable_cli=0' '-d' 'opcache.restrict_api=' '-d' 'date.timezone=UTC' '-d' 'session.auto_start=0' '-d' 'display_errors=0' '-d' 'display_startup_errors=0' '-d' 'session.save_handler=files' '-d' "sys_temp_dir=$composerProbeTmp" '-d' "session.save_path=$composerProbeTmp" $toolchain.ComposerBin '--version' '--no-ansi' 2>&1)
            }
            else {
                @(& $toolchain.ComposerBin '--version' '--no-ansi' 2>&1)
            }
            $cExit = $LASTEXITCODE
            $firstLine = Select-QaFirstOutputLine -RawOutput $cVer -PreferredPattern '(?i)Composer\s+(?:version\s+)?[0-9]+\.[0-9]+'
            if ($cExit -ne 0) {
                $composerErr = "exit code $cExit$(if ($firstLine) { ": $firstLine" } else { ' (empty output)' })"
                $composerDetail = "Failed ($composerErr) ($($toolchain.ComposerBin))"
            }
            elseif ($firstLine -match '(?i)Composer\s+(?:version\s+)?([0-9]+)\.([0-9]+)') {
                $majorVer = [int]$Matches[1]
                $composerDetail = "$firstLine ($($toolchain.ComposerBin))"
                if ($majorVer -ge 2) {
                    $composerOk = $true
                }
                else {
                    $composerErr = "Composer $majorVer.$($Matches[2]) is unsupported (requires Composer 2.x)"
                }
            }
            else {
                $composerErr = "could not parse Composer 2.x version from output '$firstLine'"
                $composerDetail = "Unrecognized version output '$firstLine' ($($toolchain.ComposerBin))"
            }
        }
        catch {
            $composerErr = $_.Exception.Message
            $composerDetail = "Execution error ($composerErr) ($($toolchain.ComposerBin))"
        }
        finally {
            [Environment]::SetEnvironmentVariable('TEMP', $prevCompTemp, 'Process')
            [Environment]::SetEnvironmentVariable('TMP', $prevCompTmp, 'Process')
            [Environment]::SetEnvironmentVariable('TMPDIR', $prevCompTmpDir, 'Process')
            $env:PATH = $prevPath
            $PSNativeCommandUseErrorActionPreference = $prevNativePref
            if (Test-Path -LiteralPath $composerProbeTmp -PathType Container) {
                Remove-QaDirectorySafe -Path $composerProbeTmp
            }
        }
    }
    Add-EnvCheck `
        -Name 'Composer Binary' `
        -Category 'toolchain' `
        -Status $(if ($composerOk) { 'PASS' } else { 'FAIL' }) `
        -Value $composerDetail `
        -Required 'Composer 2.x' `
        -Remediation $(if ($composerOk) { '' } else { "Install a working Composer 2.x binary into $composerToolsHint ($composerErr; override via `$env:ESPO_COMPOSER_BIN / -ComposerBin)." })
}

$vendorAutoload = Join-Path $repoRoot 'vendor\autoload.php'
$phpunitBin = Join-Path $repoRoot 'vendor\bin\phpunit'
if ((Test-Path -LiteralPath $vendorAutoload -PathType Leaf) -and (Test-Path -LiteralPath $phpunitBin -PathType Leaf)) {
    Add-EnvCheck `
        -Name 'Composer Dependencies (vendor)' `
        -Category 'dependencies' `
        -Status 'PASS' `
        -Value 'vendor/autoload.php and vendor/bin/phpunit present' `
        -Required 'Installed via composer install'
}
else {
    $composerCmdHint = if ($toolchain.ComposerBin -and $toolchain.PhpBin -and $toolchain.ComposerBin -match '(?i)\.phar$') {
        "& `"$($toolchain.PhpBin)`" `"$($toolchain.ComposerBin)`" install --no-interaction"
    }
    elseif ($toolchain.ComposerBin) {
        "& `"$($toolchain.ComposerBin)`" install --no-interaction"
    }
    else {
        'composer install --no-interaction'
    }
    Add-EnvCheck `
        -Name 'Composer Dependencies (vendor)' `
        -Category 'dependencies' `
        -Status 'WARN' `
        -Value 'vendor/autoload.php or vendor/bin/phpunit missing' `
        -Required 'Installed via composer install' `
        -Remediation "`$env:COMPOSER_CACHE_DIR='$($defaults.ComposerCacheDir)'; `$env:COMPOSER_HOME='$($defaults.ComposerHomeDir)'; $composerCmdHint (run-regression.ps1 runs this automatically)."
}

# 3. MariaDB / MySQL Binaries
if (-not $toolchain.MariaDbDaemon) {
    if ($CheckLiveDb) {
        Add-EnvCheck `
            -Name 'MariaDB/MySQL Server Binary' `
            -Category 'database' `
            -Status 'WARN' `
            -Value 'Not found locally (optional when -CheckLiveDb / -UseExistingDb connects to an external server)' `
            -Required 'mariadbd.exe / mysqld.exe (optional when -CheckLiveDb / -UseExistingDb is set)' `
            -Remediation "Install MariaDB >=10.6 into $mariaToolsHint only if you want QA scripts to manage a local isolated DB instance without -UseExistingDb."
    }
    else {
        Add-EnvCheck `
            -Name 'MariaDB/MySQL Server Binary' `
            -Category 'database' `
            -Status 'FAIL' `
            -Value "Missing ($($toolchain.MariaDbSource))" `
            -Required 'mariadbd.exe / mysqld.exe (>=MariaDB 10.6 or MySQL 8.0)' `
            -Remediation "Install MariaDB >=10.6 into $mariaToolsHint (or override via `$env:ESPO_QA_TOOLS_ROOT / `$env:ESPO_MARIADB_BIN_DIR / -MariaDbBinDir)."
    }
}
else {
    $daemonDetail = "$($toolchain.MariaDbDaemon) [$($toolchain.MariaDbSource)]"
    $daemonOk = $false
    $daemonReason = ''
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $verOut = @(& $toolchain.MariaDbDaemon '--version' 2>&1)
        $verExit = $LASTEXITCODE
        $verLine = Select-QaFirstOutputLine -RawOutput $verOut -PreferredPattern '(?i)\bVer\s+[0-9]+\.[0-9]+|mariadb|mysql'
        $eval = Test-QaDbBinaryVersionOutput -ExitCode $verExit -OutputLine $verLine
        $daemonOk = [bool]$eval.Ok
        $daemonReason = [string]$eval.Reason
        if (-not [string]::IsNullOrWhiteSpace($verLine)) {
            $daemonDetail = "$verLine [$($toolchain.MariaDbSource)]"
        }
        else {
            $daemonDetail = "$($toolchain.MariaDbDaemon) ($daemonReason) [$($toolchain.MariaDbSource)]"
        }
    }
    catch {
        $daemonOk = $false
        $daemonReason = $_.Exception.Message
        $daemonDetail = "Execution error ($daemonReason) ($($toolchain.MariaDbDaemon))"
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    $daemonStatus = if ($daemonOk) { 'PASS' } elseif ($CheckLiveDb) { 'WARN' } else { 'FAIL' }
    $daemonRequired = if ($CheckLiveDb) {
        'mariadbd.exe / mysqld.exe (>=MariaDB 10.6.0 or MySQL 8.0.0; optional when -CheckLiveDb / -UseExistingDb connects to an external server)'
    }
    else {
        'mariadbd.exe / mysqld.exe (>=MariaDB 10.6.0 or MySQL 8.0.0)'
    }
    $daemonRemediation = if ($daemonOk) {
        ''
    }
    elseif ($CheckLiveDb) {
        "Local server binary is incompatible/unusable ($daemonReason), but optional under -CheckLiveDb / -UseExistingDb (live target DB version is checked by 'Live Database Version'). Install MariaDB >=10.6.0 or MySQL >=8.0.0 into $mariaToolsHint only if you need local managed DB runs."
    }
    else {
        "Install a working MariaDB >=10.6.0 or MySQL >=8.0.0 server binary into $mariaToolsHint ($daemonReason; override via `$env:ESPO_MARIADB_BIN_DIR / -MariaDbBinDir)."
    }
    Add-EnvCheck `
        -Name 'MariaDB/MySQL Server Binary' `
        -Category 'database' `
        -Status $daemonStatus `
        -Value $daemonDetail `
        -Required $daemonRequired `
        -Remediation $daemonRemediation
}

if (-not $toolchain.MariaDbClient) {
    Add-EnvCheck `
        -Name 'MariaDB/MySQL Client Binary' `
        -Category 'database' `
        -Status 'FAIL' `
        -Value 'Missing (mariadb.exe / mysql.exe)' `
        -Required 'mariadb.exe / mysql.exe' `
        -Remediation "Ensure MariaDB bin directory ($mariaBinHint) contains mariadb.exe or mysql.exe, or set `$env:ESPO_MARIADB_BIN_DIR / `$env:ESPO_QA_TOOLS_ROOT."
}
else {
    $clientDetail = $toolchain.MariaDbClient
    $clientOk = $false
    $clientReason = ''
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $cliVerOut = @(& $toolchain.MariaDbClient '--version' 2>&1)
        $cliVerExit = $LASTEXITCODE
        $cliVerLine = Select-QaFirstOutputLine -RawOutput $cliVerOut -PreferredPattern '(?i)mariadb|mysql|\bVer\s+[0-9]+\.[0-9]+'
        $cliEval = Test-QaDbClientVersionOutput -ExitCode $cliVerExit -OutputLine $cliVerLine
        if ($cliEval.Ok) {
            $clientOk = $true
            $clientDetail = "$cliVerLine ($($toolchain.MariaDbClient))"
        }
        else {
            $clientReason = [string]$cliEval.Reason
            $clientDetail = "Failed ($clientReason) ($($toolchain.MariaDbClient))"
        }
    }
    catch {
        $clientReason = $_.Exception.Message
        $clientDetail = "Execution error ($clientReason) ($($toolchain.MariaDbClient))"
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    Add-EnvCheck `
        -Name 'MariaDB/MySQL Client Binary' `
        -Category 'database' `
        -Status $(if ($clientOk) { 'PASS' } else { 'FAIL' }) `
        -Value $clientDetail `
        -Required 'mariadb.exe / mysql.exe' `
        -Remediation $(if ($clientOk) { '' } else { "Ensure a working mariadb.exe / mysql.exe binary exists in $mariaBinHint ($clientReason; override via `$env:ESPO_MARIADB_BIN_DIR / -MariaDbBinDir)." })
}

if ($toolchain.MariaDbInstallDb) {
    Add-EnvCheck `
        -Name 'MariaDB Init Tool' `
        -Category 'database' `
        -Status 'PASS' `
        -Value $toolchain.MariaDbInstallDb `
        -Required 'mariadb-install-db.exe / mysql_install_db.exe'
}
elseif ($toolchain.MariaDbDaemon) {
    $isMariaDaemon = Test-QaDaemonRequiresMariaDbInstallDb -DaemonPath $toolchain.MariaDbDaemon
    if (-not $CheckLiveDb -and $isMariaDaemon) {
        Add-EnvCheck `
            -Name 'MariaDB Init Tool' `
            -Category 'database' `
            -Status 'FAIL' `
            -Value 'Missing mariadb-install-db.exe (required for local MariaDB datadir init; mariadbd rejects --initialize-insecure)' `
            -Required 'mariadb-install-db.exe / mysql_install_db.exe' `
            -Remediation "Restore mariadb-install-db.exe in $mariaBinHint (or pass -CheckLiveDb when targeting an external DB server)."
    }
    else {
        Add-EnvCheck `
            -Name 'MariaDB Init Tool' `
            -Category 'database' `
            -Status 'WARN' `
            -Value $(if ($CheckLiveDb) { 'Not found (skipped for external -CheckLiveDb mode)' } else { 'mariadb-install-db not found (MySQL daemon will fall back to --initialize-insecure)' }) `
            -Required 'mariadb-install-db.exe / mysql_install_db.exe' `
            -Remediation "Verify mariadb-install-db.exe exists in $mariaBinHint if using local managed MariaDB (or set `$env:ESPO_MARIADB_BIN_DIR / `$env:ESPO_QA_TOOLS_ROOT)."
    }
}

$robocopyCmd = Get-Command -Name 'robocopy.exe' -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
if ($null -ne $robocopyCmd -and -not [string]::IsNullOrWhiteSpace($robocopyCmd.Source)) {
    Add-EnvCheck `
        -Name 'Windows Robocopy Utility' `
        -Category 'toolchain' `
        -Status 'PASS' `
        -Value $robocopyCmd.Source `
        -Required 'robocopy.exe (in System32 / PATH)'
}
else {
    Add-EnvCheck `
        -Name 'Windows Robocopy Utility' `
        -Category 'toolchain' `
        -Status 'FAIL' `
        -Value 'Missing (robocopy.exe not found in PATH)' `
        -Required 'robocopy.exe (in System32 / PATH)' `
        -Remediation 'Ensure C:\Windows\System32 is on PATH (required by Invoke-QaRobocopy and Windows Tester fast-path).'
}

$gitCmd = Get-Command -Name 'git.exe' -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
if ($null -eq $gitCmd) {
    $gitCmd = Get-Command -Name 'git' -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
}
$gitBinPath = if ($null -ne $gitCmd -and -not [string]::IsNullOrWhiteSpace($gitCmd.Source)) { $gitCmd.Source } else { $null }
if ($gitBinPath) {
    $gitDetail = $gitBinPath
    $gitStatus = 'PASS'
    $gitRemediation = ''
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $gitVerOut = @(& $gitBinPath '--version' 2>&1)
        $gitExit = $LASTEXITCODE
        if ($gitExit -eq 0) {
            $gitVerLine = (@($gitVerOut) | Where-Object { -not [string]::IsNullOrWhiteSpace($_.ToString()) } | Select-Object -First 1)
            if ($gitVerLine) {
                $gitDetail = "$($gitVerLine.ToString().Trim()) ($gitBinPath)"
            }
        }
        else {
            $gitStatus = 'FAIL'
            $gitDetail = "git --version failed (exit $gitExit) at $gitBinPath"
            $gitRemediation = 'Reinstall Git for Windows and ensure a working git.exe is on PATH.'
        }
    }
    catch {
        $gitStatus = 'FAIL'
        $gitDetail = "git --version error at ${gitBinPath}: $($_.Exception.Message)"
        $gitRemediation = 'Reinstall Git for Windows and ensure a working git.exe is on PATH.'
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    Add-EnvCheck `
        -Name 'Git Binary' `
        -Category 'toolchain' `
        -Status $gitStatus `
        -Value $gitDetail `
        -Required 'git.exe (in PATH)' `
        -Remediation $gitRemediation
}
else {
    Add-EnvCheck `
        -Name 'Git Binary' `
        -Category 'toolchain' `
        -Status 'FAIL' `
        -Value 'Missing (git.exe not found in PATH)' `
        -Required 'git.exe (in PATH)' `
        -Remediation 'Install Git for Windows and ensure git.exe (e.g. C:\Program Files\Git\cmd) is on PATH (required by verify-change.ps1, verify-repro.ps1, run-live-repros.ps1 -TargetRef, and generate-report.ps1).'
}

if ($toolchain.MariaDbDump) {
    Add-EnvCheck `
        -Name 'MariaDB Dump Tool' `
        -Category 'database' `
        -Status 'PASS' `
        -Value $toolchain.MariaDbDump `
        -Required 'mariadb-dump.exe / mysqldump.exe (failure artifacts)'
}
else {
    Add-EnvCheck `
        -Name 'MariaDB Dump Tool' `
        -Category 'database' `
        -Status 'WARN' `
        -Value 'Missing (failure schema dumps disabled)' `
        -Required 'mariadb-dump.exe / mysqldump.exe' `
        -Remediation "Ensure mariadb-dump.exe or mysqldump.exe is present in $mariaBinHint (or set `$env:ESPO_MARIADB_BIN_DIR / `$env:ESPO_QA_TOOLS_ROOT)."
}

if ($toolchain.MariaDbAdmin) {
    Add-EnvCheck `
        -Name 'MariaDB Admin Tool' `
        -Category 'database' `
        -Status 'PASS' `
        -Value $toolchain.MariaDbAdmin `
        -Required 'mariadb-admin.exe / mysqladmin.exe (graceful MariaDB shutdown)'
}
else {
    Add-EnvCheck `
        -Name 'MariaDB Admin Tool' `
        -Category 'database' `
        -Status 'WARN' `
        -Value 'Missing (graceful MariaDB shutdown disabled; falls back to Stop-Process)' `
        -Required 'mariadb-admin.exe / mysqladmin.exe' `
        -Remediation "Ensure mariadb-admin.exe or mysqladmin.exe is present in $mariaBinHint (or set `$env:ESPO_MARIADB_BIN_DIR / `$env:ESPO_QA_TOOLS_ROOT)."
}

# 4. Directory Writability (note: on Windows, Tester.php uses robocopy.exe /MIR /MT:8
#    with pure-PHP FileManager fallback and guards POSIX rm/cp behind DIRECTORY_SEPARATOR !== '\\',
#    so Git usr\bin rm.exe/cp.exe is no longer required).
$dirSpecs = @(
    @{ Label = 'data'; Path = (Join-Path $repoRoot 'data'); AllowParent = $false },
    @{ Label = 'custom/Espo/Custom'; Path = (Join-Path $repoRoot 'custom\Espo\Custom'); AllowParent = $false },
    @{ Label = 'client/custom'; Path = (Join-Path $repoRoot 'client\custom'); AllowParent = $false },
    @{ Label = 'build'; Path = (Join-Path $repoRoot 'build'); AllowParent = $true },
    @{ Label = $defaults.TmpRoot; Path = $defaults.TmpRoot; AllowParent = $true }
)

foreach ($ds in $dirSpecs) {
    $res = Test-QaDirWritable -Path $ds.Path -AllowParentIfMissing:$ds.AllowParent
    Add-EnvCheck `
        -Name "Writable Dir: $($ds.Label)" `
        -Category 'filesystem' `
        -Status $(if ($res.Writable) { 'PASS' } else { 'FAIL' }) `
        -Value $res.Detail `
        -Required 'Writable directory' `
        -Remediation $(if ($res.Writable) { '' } else { "Create or grant write permissions on '$($ds.Path)'." })
}

# 6. QA Isolated Ports (HTTP 8081, MariaDB 3307)
$httpOpen = Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 400
if ($httpOpen) {
    Add-EnvCheck `
        -Name "QA HTTP Port (127.0.0.1:$HttpPort)" `
        -Category 'network' `
        -Status 'WARN' `
        -Value "Port $HttpPort is currently in use" `
        -Required "Free port for QA install HTTP smoke (isolated from crm-core 8080)" `
        -Remediation "Stop the process listening on 127.0.0.1:$HttpPort (Get-NetTCPConnection -LocalPort $HttpPort) or pass -HttpPort <port>."
}
else {
    Add-EnvCheck `
        -Name "QA HTTP Port (127.0.0.1:$HttpPort)" `
        -Category 'network' `
        -Status 'PASS' `
        -Value "Available (127.0.0.1:$HttpPort)" `
        -Required 'Free port (isolated from 8080)'
}

$dbPortOpen = Test-TcpPortOpen -HostName $DbHost -Port $DbPort -TimeoutMs 400
if ($CheckLiveDb) {
    if ($dbPortOpen) {
        Add-EnvCheck `
            -Name "QA MariaDB Port (${DbHost}:$DbPort)" `
            -Category 'network' `
            -Status 'PASS' `
            -Value "Listening (${DbHost}:$DbPort)" `
            -Required 'Reachable live DB'
    }
    else {
        Add-EnvCheck `
            -Name "QA MariaDB Port (${DbHost}:$DbPort)" `
            -Category 'network' `
            -Status 'FAIL' `
            -Value "Nothing listening on ${DbHost}:$DbPort" `
            -Required 'Reachable live DB (-CheckLiveDb)' `
            -Remediation "Start MariaDB on ${DbHost}:$DbPort or re-run without -CheckLiveDb."
    }
}
else {
    if ($dbPortOpen) {
        Add-EnvCheck `
            -Name "QA MariaDB Port (${DbHost}:$DbPort)" `
            -Category 'network' `
            -Status 'WARN' `
            -Value "Port $DbPort is already in use" `
            -Required 'Free port for isolated QA MariaDB (isolated from 3306)' `
            -Remediation "Pass -UseExistingDb if this is your QA MariaDB, or stop the process on ${DbHost}:$DbPort / pass -DbPort <port>."
    }
    else {
        Add-EnvCheck `
            -Name "QA MariaDB Port (${DbHost}:$DbPort)" `
            -Category 'network' `
            -Status 'PASS' `
            -Value "Available (${DbHost}:$DbPort)" `
            -Required 'Free port (isolated from 3306)'
    }
}

$passCount = @($checks | Where-Object { $_.status -eq 'PASS' }).Count
$warnCount = @($checks | Where-Object { $_.status -eq 'WARN' }).Count
$failCount = @($checks | Where-Object { $_.status -eq 'FAIL' }).Count
$overallOk = ($failCount -eq 0)

$resultObj = [ordered]@{
    ok        = $overallOk
    timestamp = (Get-Date).ToString('o')
    repoRoot  = $repoRoot
    summary   = [ordered]@{
        pass  = $passCount
        warn  = $warnCount
        fail  = $failCount
        total = $checks.Count
    }
    toolchain = [ordered]@{
        phpBin           = $toolchain.PhpBin
        phpSource        = $toolchain.PhpSource
        composerBin      = $toolchain.ComposerBin
        composerSource   = $toolchain.ComposerSource
        mariaDbBinDir    = $toolchain.MariaDbBinDir
        mariaDbDaemon    = $toolchain.MariaDbDaemon
        mariaDbClient    = $toolchain.MariaDbClient
        mariaDbInstallDb = $toolchain.MariaDbInstallDb
        mariaDbDump      = $toolchain.MariaDbDump
        mariaDbAdmin     = $toolchain.MariaDbAdmin
        gitBin           = $gitBinPath
        posixToolsDir    = $toolchain.PosixTools.Dir
    }
    php       = if ($phpMeta -is [PSCustomObject]) {
        [ordered]@{
            version  = if ($phpMeta.PSObject.Properties['phpVersion']) { $phpMeta.phpVersion } else { $null }
            iniPath  = if ($phpMeta.PSObject.Properties['phpIniPath']) { $phpMeta.phpIniPath } else { $null }
            database = if ($phpMeta.PSObject.Properties['database']) { $phpMeta.database } else { $null }
        }
    }
    else {
        $null
    }
    checks    = @($checks)
}

if ($Json) {
    $resultObj | ConvertTo-Json -Depth 6
    exit $(if ($overallOk) { 0 } else { 1 })
}

Write-Host ''
Write-Host '=== EspoCRM QA Environment Self-Check ===' -ForegroundColor Cyan
Write-Host "Repo Root : $repoRoot"
Write-Host "QA Ports  : HTTP 127.0.0.1:$HttpPort | MariaDB ${DbHost}:$DbPort"
Write-Host ''

$nameWidth = [Math]::Max(34, (($checks | ForEach-Object { $_.name.Length } | Measure-Object -Maximum).Maximum + 2))
$header = "{0,-8} {1,-$nameWidth} {2}" -f 'STATUS', 'CHECK', 'DETAIL'
Write-Host $header -ForegroundColor White
Write-Host ('-' * ($nameWidth + 56)) -ForegroundColor DarkGray

foreach ($c in $checks) {
    $tag = "[$($c.status)]"
    $color = switch ($c.status) {
        'PASS' { 'Green' }
        'WARN' { 'Yellow' }
        'FAIL' { 'Red' }
    }
    Write-Host ("{0,-8} " -f $tag) -ForegroundColor $color -NoNewline
    Write-Host ("{0,-$nameWidth} {1}" -f $c.name, $c.value)
}

Write-Host ''
$summaryColor = if ($failCount -gt 0) { 'Red' } elseif ($warnCount -gt 0) { 'Yellow' } else { 'Green' }
Write-Host ("Summary: {0} PASS, {1} WARN, {2} FAIL (Total: {3})" -f $passCount, $warnCount, $failCount, $checks.Count) -ForegroundColor $summaryColor

$issues = @($checks | Where-Object { $_.status -ne 'PASS' -and -not [string]::IsNullOrWhiteSpace($_.remediation) })
if ($issues.Count -gt 0) {
    Write-Host ''
    Write-Host 'Actionable Remediations:' -ForegroundColor Yellow
    foreach ($item in $issues) {
        $prefixColor = if ($item.status -eq 'FAIL') { 'Red' } else { 'Yellow' }
        Write-Host ("  - [{0}] {1}: " -f $item.status, $item.name) -ForegroundColor $prefixColor -NoNewline
        Write-Host $item.remediation
    }
}

Write-Host ''
exit $(if ($overallOk) { 0 } else { 1 })
