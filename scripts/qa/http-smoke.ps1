#Requires -Version 7.3
[CmdletBinding()]
param(
    [string]$BaseUrl = '',
    [ValidateRange(1, 65535)]
    [int]$HttpPort = 8081,
    [ValidateRange(1, 65535)]
    [int]$DbPort = 3307,
    [string]$DbHost = '127.0.0.1',
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [string]$InstallDbName = 'espocrm_qa_install',
    [switch]$UseExistingDb,
    [switch]$SkipBuild,
    [string]$AdminUser = 'admin',
    [string]$AdminPassword = 'QaAdmin123!',
    [string]$OutputJson = '',
    [string]$PhpBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'common.ps1')

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults -DbPort $DbPort -HttpPort $HttpPort
$runId = "$(Get-Date -Format 'yyyyMMdd-HHmmss')-p$PID-$([Guid]::NewGuid().ToString('N').Substring(0, 6))"
$runTagRaw = ($runId -replace '[^A-Za-z0-9]', '').ToLowerInvariant()
$runTag = if ($runTagRaw.Length -ge 8) { $runTagRaw.Substring($runTagRaw.Length - 8) } else { $runTagRaw }
$smokeAcctName = "QA Smoke Corp $runTag"
$smokeRoleName = "QA Smoke Restricted $runTag"
$lowUserName = "qa-smoke-low-$runTag"
$adminAcctName = "Admin Owned Smoke $runTag"
$lowOwnedAcctName = "Low Owned Smoke $runTag"
$lowDisposableAcctName = "Low Disposable Smoke $runTag"
$forbiddenAcctName = "Forbidden Acct $runTag"
$exportAcctName = "Smoke Export Safe $runTag"
$startedAt = Get-Date
$totalStopwatch = [System.Diagnostics.Stopwatch]::StartNew()

$isSelfHosted = [string]::IsNullOrWhiteSpace($BaseUrl)
$smokeDirBase = if ($HttpPort -eq 8081) { 'espocrm-qa-http-smoke' } else { "espocrm-qa-http-smoke-$HttpPort" }
$smokeDir = Join-Path $defaults.TmpRoot "$smokeDirBase-p$PID-$runId"
$runLogDir = Join-Path $defaults.RunsRoot "http-smoke-$runId"
$consoleLogPath = ''
$srvStdout = ''
$srvStderr = ''

function Test-QaSmokeDeniedResponse {
    param(
        [Parameter(Mandatory = $true)]$Response,
        [Parameter(Mandatory = $true)][int]$ExpectedStatus,
        [string[]]$ForbiddenPatterns = @(),
        [string[]]$ForbiddenLiterals = @(),
        [string]$SuccessMessage = ''
    )

    if ([int]$Response.StatusCode -ne $ExpectedStatus) {
        return [PSCustomObject]@{
            Passed = $false
            Detail = "Expected $ExpectedStatus, got $($Response.StatusCode)"
        }
    }

    $bodyStr = if ($null -eq $Response.Body) { '' } else { [string]$Response.Body }
    foreach ($pattern in @($ForbiddenPatterns)) {
        if ([string]::IsNullOrWhiteSpace($pattern)) { continue }
        if ($bodyStr -match $pattern) {
            return [PSCustomObject]@{
                Passed = $false
                Detail = "HTTP $ExpectedStatus response leaked forbidden pattern '$pattern'"
            }
        }
    }
    foreach ($lit in @($ForbiddenLiterals)) {
        if ([string]::IsNullOrWhiteSpace($lit)) { continue }
        if ($bodyStr.Contains($lit, [System.StringComparison]::OrdinalIgnoreCase)) {
            return [PSCustomObject]@{
                Passed = $false
                Detail = "HTTP $ExpectedStatus response leaked forbidden literal '$lit'"
            }
        }
    }

    return [PSCustomObject]@{
        Passed = $true
        Detail = if ([string]::IsNullOrWhiteSpace($SuccessMessage)) { "Rejected with HTTP $ExpectedStatus and no sensitive body leakage" } else { $SuccessMessage }
    }
}

function Test-QaSmokeEmptySearchResponse {
    param(
        [Parameter(Mandatory = $true)]$Response,
        [Parameter(Mandatory = $true)][string]$TargetLabel
    )

    if ([int]$Response.StatusCode -ne 200) {
        return [PSCustomObject]@{
            Passed = $false
            Detail = "Expected 200, got $($Response.StatusCode)"
        }
    }
    if ($null -eq $Response.Json) {
        return [PSCustomObject]@{
            Passed = $false
            Detail = "Expected JSON object for '$TargetLabel', got null"
        }
    }

    $listProp = $Response.Json.PSObject.Properties['list']
    if ($null -eq $listProp -or $null -eq $listProp.Value -or ($listProp.Value -is [string]) -or ($listProp.Value -isnot [System.Collections.IEnumerable])) {
        return [PSCustomObject]@{
            Passed = $false
            Detail = "Expected JSON array 'list' for '$TargetLabel'"
        }
    }
    $listItems = @($listProp.Value)
    $totalVal = Get-QaJsonProperty -Object $Response.Json -Name 'total'
    $totalInt = $null
    if ($null -ne $totalVal -and ($totalVal -is [int] -or $totalVal -is [long])) {
        $totalInt = [int]$totalVal
    }

    # EspoCRM returns total=0 normally and total=-2 (TOTAL_HAS_NO_MORE) when countDisabled=true.
    $ok = ($listItems.Count -eq 0) -and ($null -ne $totalInt) -and ($totalInt -in @(0, -2))
    return [PSCustomObject]@{
        Passed = $ok
        Detail = if ($ok) {
            "Verified 0 '$TargetLabel' records persisted in DB (list=0, total=$totalInt)"
        }
        else {
            "Expected empty list and total in (0, -2) for '$TargetLabel', got list=$($listItems.Count), total=$totalVal"
        }
    }
}

function Write-QaSmokeLog {
    param(
        [Parameter(Mandatory = $true)][string]$Message,
        [string]$Color = 'White'
    )

    $safeMessage = Protect-QaSecretText -Text $Message
    $line = "[$(Get-Date -Format 'HH:mm:ss')] $safeMessage"
    Write-Host $line -ForegroundColor $Color
    if (-not [string]::IsNullOrWhiteSpace($consoleLogPath)) {
        try {
            Add-Content -LiteralPath $consoleLogPath -Value $line -Encoding UTF8
        }
        catch {
            # Best-effort log append.
        }
    }
}

function ConvertTo-QaBasicToken {
    param(
        [Parameter(Mandatory = $true)][string]$UserName,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$Secret
    )

    return [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes("${UserName}:${Secret}"))
}

function Get-QaJsonProperty {
    param(
        $Object,
        [Parameter(Mandatory = $true)][string]$Name
    )

    if ($null -eq $Object) {
        return $null
    }

    if ($Object -is [System.Collections.IDictionary]) {
        if ($Object.Contains($Name)) {
            return $Object[$Name]
        }
        return $null
    }

    $prop = $Object.PSObject.Properties[$Name]
    if ($null -ne $prop) {
        return $prop.Value
    }

    return $null
}

function Get-QaHeaderValue {
    param(
        $Headers,
        [Parameter(Mandatory = $true)][string]$Name
    )

    if ($null -eq $Headers) {
        return ''
    }

    if ($Headers -is [System.Collections.IDictionary]) {
        if ($Headers.Contains($Name)) {
            return [string]$Headers[$Name]
        }
        foreach ($key in $Headers.Keys) {
            if ([string]$key -ieq $Name) {
                return [string]$Headers[$key]
            }
        }
    }

    return ''
}

$secretValues = [System.Collections.Generic.List[string]]::new()
$shortSecretValues = [System.Collections.Generic.List[string]]::new()

function Register-QaSecretValue {
    param(
        [AllowEmptyString()][string]$Value,
        [int]$MinLength = 4
    )

    if ([string]::IsNullOrEmpty($Value) -or $Value.Length -lt $MinLength) {
        return
    }
    if ($Value.Length -ge 4) {
        if (-not $secretValues.Contains($Value)) {
            $secretValues.Add($Value)
        }
    }
    else {
        if (-not $shortSecretValues.Contains($Value)) {
            $shortSecretValues.Add($Value)
        }
    }
}

function Protect-QaSecretText {
    param(
        [AllowEmptyString()][string]$Text = ''
    )

    if ([string]::IsNullOrEmpty($Text) -or ($secretValues.Count -eq 0 -and $shortSecretValues.Count -eq 0)) {
        return $Text
    }

    $sanitized = $Text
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
            # JS encodeURIComponent leaves ! ' ( ) * unencoded (unlike RFC 3986 Uri::EscapeDataString)
            $jsUriEsc = $uriEsc.Replace('%21', '!').Replace('%27', "'").Replace('%28', '(').Replace('%29', ')').Replace('%2A', '*')
            if (-not [string]::Equals($jsUriEsc, $uriEsc, [System.StringComparison]::Ordinal) -and (-not [string]::Equals($jsUriEsc, $Val, [System.StringComparison]::Ordinal))) {
                $urlForms.Add($jsUriEsc)
            }
        }
        # PHP RFC 1738 urlencode() encodes '~' -> '%7E' and ' ' -> '+'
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
    foreach ($secret in @($secretValues)) {
        if ([string]::IsNullOrEmpty($secret)) { continue }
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
    foreach ($secret in @($secretValues | Sort-Object -Property Length -Descending)) {
        if ([string]::IsNullOrEmpty($secret)) { continue }
        $jsonSubPat = & $buildJsonSubsetPattern $secret
        if (-not [string]::IsNullOrEmpty($jsonSubPat)) {
            $sanitized = [regex]::Replace($sanitized, $jsonSubPat, '[REDACTED]')
        }
    }
    foreach ($secret in @($longVariantsSet | Sort-Object -Property Length -Descending)) {
        if ([string]::IsNullOrEmpty($secret)) { continue }
        if ($sanitized.Contains($secret)) {
            $sanitized = $sanitized.Replace($secret, '[REDACTED]')
        }
        if ($secret.Contains('\u') -and [regex]::IsMatch($secret, '\\u[0-9a-fA-F]{4}')) {
            $hexCiPat = [regex]::Replace([regex]::Escape($secret), '(?<=\\\\u)[0-9a-fA-F]{4}', '(?i:$0)')
            $sanitized = [regex]::Replace($sanitized, $hexCiPat, '[REDACTED]')
        }
        if ($secret.Contains('%') -and [regex]::IsMatch($secret, '%[0-9a-fA-F]{2}')) {
            $pctCiPat = [regex]::Replace([regex]::Escape($secret), '%[0-9a-fA-F]{2}', { param($m) '(?i:' + $m.Value + ')' })
            $sanitized = [regex]::Replace($sanitized, $pctCiPat, '[REDACTED]')
        }
    }
    $shortVariantsSet = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    foreach ($shortSecret in @($shortSecretValues)) {
        if ([string]::IsNullOrEmpty($shortSecret)) { continue }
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
    foreach ($shortSecret in @($shortSecretValues | Sort-Object -Property Length -Descending)) {
        if ([string]::IsNullOrEmpty($shortSecret)) { continue }
        $shortJsonPat = & $buildJsonSubsetPattern $shortSecret
        if (-not [string]::IsNullOrEmpty($shortJsonPat)) {
            $shortRegexPatterns.Add($shortJsonPat)
        }
    }
    foreach ($esc in $shortRegexPatterns) {
        if ([string]::IsNullOrEmpty($esc)) {
            continue
        }
        $sanitized = [regex]::Replace(
            $sanitized,
            '(?i)(?<key>--?(?:admin-password|db-password)|ESPO_QA_(?:ADMIN|DB)_PASSWORD|MYSQL_PWD|(?:\\{0,3}["''])?(?:Espo-Authorization(?:-By-Token)?|X-Api-Key|password|adminPassword|dbPassword|apiKey|secret|token)(?:\\{0,3}["''])?)(?<sep>' + $qWs + '[:=]' + $qWs + ')(?:(?<q>\\{0,3}["''])(?<lead>' + $qWs + ')' + $esc + '(?<trail>' + $qWs + ')\k<q>|' + $esc + $trailBoundary + ')',
            {
                param($m)
                if ($m.Groups['q'].Success) {
                    $q = $m.Groups['q'].Value
                    return $m.Groups['key'].Value + $m.Groups['sep'].Value + $q + $m.Groups['lead'].Value + '[REDACTED]' + $m.Groups['trail'].Value + $q
                }
                return $m.Groups['key'].Value + $m.Groups['sep'].Value + '[REDACTED]'
            }
        )
        $sanitized = [regex]::Replace(
            $sanitized,
            '(?i)(?<flag>(?:--(?:admin-password|db-password)|-(?:AdminPassword|DbPassword))' + $qWsPlus + ')(?:(?<q>\\{0,3}["''])(?<lead>' + $qWs + ')' + $esc + '(?<trail>' + $qWs + ')\k<q>|' + $esc + $trailBoundary + ')',
            {
                param($m)
                if ($m.Groups['q'].Success) {
                    $q = $m.Groups['q'].Value
                    return $m.Groups['flag'].Value + $q + $m.Groups['lead'].Value + '[REDACTED]' + $m.Groups['trail'].Value + $q
                }
                return $m.Groups['flag'].Value + '[REDACTED]'
            }
        )
        $sanitized = [regex]::Replace(
            $sanitized,
            '(?i)(?<prefix>(?:\\{0,3}["''])?Authorization(?:\\{0,3}["''])?' + $qWs + '[:=]' + $qWs + ')(?:(?<q>\\{0,3}["''])(?<schemeQ>' + $qWs + '(?:Bearer|Basic)' + $qWsPlus + ')(?:(?<iq>\\{0,3}["''])(?<leadQ>' + $qWs + ')' + $esc + '(?<trailIQ>' + $qWs + ')\k<iq>(?<trailQ>' + $qWs + ')|' + $esc + '(?<trailQ>' + $qWs + '))\k<q>|(?<schemeU>(?:Bearer|Basic)' + $qWsPlus + ')(?:(?<tq>\\{0,3}["''])(?<leadU>' + $qWs + ')' + $esc + '(?<trailU>' + $qWs + ')\k<tq>|' + $esc + $trailBoundary + '))',
            {
                param($m)
                if ($m.Groups['q'].Success) {
                    $q = $m.Groups['q'].Value
                    if ($m.Groups['iq'].Success) {
                        $iq = $m.Groups['iq'].Value
                        return $m.Groups['prefix'].Value + $q + $m.Groups['schemeQ'].Value + $iq + $m.Groups['leadQ'].Value + '[REDACTED]' + $m.Groups['trailIQ'].Value + $iq + $m.Groups['trailQ'].Value + $q
                    }
                    return $m.Groups['prefix'].Value + $q + $m.Groups['schemeQ'].Value + '[REDACTED]' + $m.Groups['trailQ'].Value + $q
                }
                $tq = $m.Groups['tq'].Value
                $leadU = $m.Groups['leadU'].Value
                $trailU = $m.Groups['trailU'].Value
                return $m.Groups['prefix'].Value + $m.Groups['schemeU'].Value + $tq + $leadU + '[REDACTED]' + $trailU + $tq
            }
        )
        $sanitized = [regex]::Replace(
            $sanitized,
            '(?i)((?<![a-z0-9+.\-])[a-z][a-z0-9+.\-]*:(?:\\{0,3}/){2}[^/\\\s:@]+:)' + $esc + '(?=@)',
            {
                param($m)
                return $m.Groups[1].Value + '[REDACTED]'
            }
        )
    }

    return $sanitized
}

function Get-QaLogTailSafe {
    param(
        [Parameter(Mandatory = $true)][string]$Path,
        [int]$TailLines = 30
    )

    if ([string]::IsNullOrWhiteSpace($Path) -or -not (Test-Path -LiteralPath $Path -PathType Leaf)) {
        return ''
    }

    try {
        $share = [System.IO.FileShare]::ReadWrite -bor [System.IO.FileShare]::Delete
        $fs = [System.IO.File]::Open($Path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, $share)
        try {
            $sr = [System.IO.StreamReader]::new($fs, [System.Text.Encoding]::UTF8, $true)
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

        $lines = @($content -split "`r?`n")
        if ($lines.Count -gt $TailLines) {
            $lines = @($lines | Select-Object -Last $TailLines)
        }
        return ($lines -join "`n").Trim()
    }
    catch {
        return ''
    }
}

function Get-QaSafeBodySnippet {
    param(
        [AllowEmptyString()][string]$Body = '',
        [int]$MaxLength = 220
    )

    if ([string]::IsNullOrWhiteSpace($Body)) {
        return '(empty)'
    }

    $redactedBody = Protect-QaSecretText -Text $Body
    $singleLine = Protect-QaSecretText -Text (([regex]::Replace($redactedBody, '\s+', ' ')).Trim())
    if ($singleLine.Length -gt $MaxLength) {
        return $singleLine.Substring(0, $MaxLength) + '...'
    }

    return $singleLine
}

function Invoke-QaApiRequest {
    param(
        [Parameter(Mandatory = $true)][string]$Method,
        [Parameter(Mandatory = $true)][string]$Url,
        [hashtable]$Headers = @{},
        $Body = $null,
        [int]$TimeoutSeconds = 15
    )

    $uri = [System.Uri]::new($Url)
    $handler = $null
    $client = $null
    $req = $null
    $content = $null
    $resp = $null
    $sw = [System.Diagnostics.Stopwatch]::StartNew()

    try {
        $handler = [System.Net.Http.HttpClientHandler]::new()
        $handler.AllowAutoRedirect = $false
        $handler.UseCookies = $false
        if ($uri.IsLoopback) {
            $handler.UseProxy = $false
        }

        $client = [System.Net.Http.HttpClient]::new($handler)
        $client.Timeout = [TimeSpan]::FromSeconds($TimeoutSeconds)

        $httpMethod = [System.Net.Http.HttpMethod]::new($Method.ToUpperInvariant())
        $req = [System.Net.Http.HttpRequestMessage]::new($httpMethod, $uri)

        if ($null -ne $Headers) {
            foreach ($headerName in $Headers.Keys) {
                $req.Headers.TryAddWithoutValidation([string]$headerName, [string]$Headers[$headerName]) | Out-Null
            }
        }

        if ($null -ne $Body) {
            $jsonPayload = if ($Body -is [string]) {
                $Body
            }
            else {
                ConvertTo-Json -InputObject $Body -Depth 10 -Compress
            }
            $content = [System.Net.Http.StringContent]::new($jsonPayload, [System.Text.Encoding]::UTF8, 'application/json')
            $req.Content = $content
        }

        $resp = $client.SendAsync($req).GetAwaiter().GetResult()
        $statusCode = [int]$resp.StatusCode

        $headersMap = [System.Collections.Hashtable]::new([System.StringComparer]::OrdinalIgnoreCase)
        foreach ($h in $resp.Headers) {
            $headersMap[$h.Key] = (@($h.Value) -join ', ')
        }

        $bodyText = ''
        $contentType = ''
        if ($null -ne $resp.Content) {
            foreach ($ch in $resp.Content.Headers) {
                $headersMap[$ch.Key] = (@($ch.Value) -join ', ')
            }
            if ($null -ne $resp.Content.Headers.ContentType) {
                $contentType = $resp.Content.Headers.ContentType.ToString()
            }
            else {
                $contentType = Get-QaHeaderValue -Headers $headersMap -Name 'Content-Type'
            }
            $bodyText = $resp.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        }

        $sw.Stop()

        $parsedJson = $null
        $trimmedBody = if ($null -ne $bodyText) { $bodyText.Trim() } else { '' }
        $isJsonContentType = $contentType -match '(?i)(^|[\s;,/+])json($|[\s;+])'
        $isCsvContentType = $contentType -match '(?i)text/csv'
        $looksLikeJson = ($trimmedBody.StartsWith('{') -or $trimmedBody.StartsWith('['))

        if (-not [string]::IsNullOrEmpty($trimmedBody) -and ($isJsonContentType -or (-not $isCsvContentType -and $looksLikeJson))) {
            try {
                $parsedJson = $trimmedBody | ConvertFrom-Json -NoEnumerate
            }
            catch {
                $parsedJson = $null
            }
        }

        return [PSCustomObject]@{
            Method      = $Method.ToUpperInvariant()
            Url         = $Url
            StatusCode  = $statusCode
            Headers     = $headersMap
            ContentType = $contentType
            Body        = $bodyText
            Json        = $parsedJson
            ElapsedMs   = [int][Math]::Round($sw.Elapsed.TotalMilliseconds)
        }
    }
    finally {
        $sw.Stop()
        if ($null -ne $resp) {
            $resp.Dispose()
        }
        if ($null -ne $req) {
            $req.Dispose()
        }
        elseif ($null -ne $content) {
            $content.Dispose()
        }
        if ($null -ne $client) {
            $client.Dispose()
        }
        if ($null -ne $handler) {
            $handler.Dispose()
        }
    }
}

$checks = [System.Collections.Generic.List[object]]::new()

function Add-QaCheckRecord {
    param(
        [Parameter(Mandatory = $true)][string]$Id,
        [Parameter(Mandatory = $true)][string]$Scenario,
        [Parameter(Mandatory = $true)][string]$Name,
        [Parameter(Mandatory = $true)][string]$Method,
        [Parameter(Mandatory = $true)][string]$Path,
        [Parameter(Mandatory = $true)][string]$ExpectedStatus,
        [int]$StatusCode = 0,
        [int]$ElapsedMs = 0,
        [Parameter(Mandatory = $true)][bool]$Passed,
        [string]$Detail = ''
    )

    $safeDetail = Protect-QaSecretText -Text $Detail
    $record = [PSCustomObject]@{
        id             = $Id
        scenario       = $Scenario
        name           = $Name
        method         = $Method.ToUpperInvariant()
        path           = $Path
        expectedStatus = $ExpectedStatus
        statusCode     = $StatusCode
        elapsedMs      = $ElapsedMs
        passed         = $Passed
        detail         = $safeDetail
    }
    $checks.Add($record)

    $tag = if ($Passed) { '[PASS]' } else { '[FAIL]' }
    $color = if ($Passed) { 'Green' } else { 'Red' }
    $statusLabel = if ($StatusCode -gt 0) { "HTTP $StatusCode" } else { 'HTTP ERR' }
    $suffix = if (-not $Passed -and -not [string]::IsNullOrWhiteSpace($safeDetail)) { " :: $safeDetail" } else { '' }
    Write-QaSmokeLog ("{0} {1,-9} | {2,-8} (exp {3,-3}) | {4,5} ms | {5}{6}" -f $tag, $Id, $statusLabel, $ExpectedStatus, $ElapsedMs, $Name, $suffix) $color
}

function Invoke-QaSmokeCheck {
    param(
        [Parameter(Mandatory = $true)][string]$Id,
        [Parameter(Mandatory = $true)][string]$Scenario,
        [Parameter(Mandatory = $true)][string]$Name,
        [Parameter(Mandatory = $true)][string]$Method,
        [Parameter(Mandatory = $true)][string]$BaseUrlValue,
        [Parameter(Mandatory = $true)][string]$Path,
        [Parameter(Mandatory = $true)][string]$ExpectedStatus,
        [hashtable]$Headers = @{},
        $Body = $null,
        [int]$TimeoutSeconds = 15,
        [Parameter(Mandatory = $true)][scriptblock]$Assert
    )

    $fullUrl = "$BaseUrlValue$Path"
    $callSw = [System.Diagnostics.Stopwatch]::StartNew()
    $resp = $null

    try {
        $resp = Invoke-QaApiRequest -Method $Method -Url $fullUrl -Headers $Headers -Body $Body -TimeoutSeconds $TimeoutSeconds
        $callSw.Stop()

        $assertionResult = & $Assert $resp
        $passed = $false
        $detail = ''

        if ($assertionResult -is [bool]) {
            $passed = $assertionResult
            $detail = if ($passed) { "HTTP $($resp.StatusCode) verified" } else { "Assertion returned false (HTTP $($resp.StatusCode))" }
        }
        elseif ($null -ne $assertionResult) {
            $passedProp = Get-QaJsonProperty -Object $assertionResult -Name 'Passed'
            $detailProp = Get-QaJsonProperty -Object $assertionResult -Name 'Detail'
            $passed = [bool]$passedProp
            $detail = if ($null -ne $detailProp) { [string]$detailProp } else { '' }
        }

        Add-QaCheckRecord `
            -Id $Id `
            -Scenario $Scenario `
            -Name $Name `
            -Method $Method `
            -Path $Path `
            -ExpectedStatus $ExpectedStatus `
            -StatusCode $resp.StatusCode `
            -ElapsedMs $resp.ElapsedMs `
            -Passed $passed `
            -Detail $detail

        return $resp
    }
    catch {
        $callSw.Stop()
        $errEx = $_.Exception
        while ($null -ne $errEx.InnerException -and $errEx -is [System.Management.Automation.MethodInvocationException]) {
            $errEx = $errEx.InnerException
        }
        $errMsg = Protect-QaSecretText -Text $errEx.Message
        $statusCode = if ($null -ne $resp) { $resp.StatusCode } else { 0 }
        $elapsed = if ($null -ne $resp) { $resp.ElapsedMs } else { [int][Math]::Round($callSw.Elapsed.TotalMilliseconds) }

        Add-QaCheckRecord `
            -Id $Id `
            -Scenario $Scenario `
            -Name $Name `
            -Method $Method `
            -Path $Path `
            -ExpectedStatus $ExpectedStatus `
            -StatusCode $statusCode `
            -ElapsedMs $elapsed `
            -Passed $false `
            -Detail "Request/assertion exception: $errMsg"

        return $resp
    }
}

# Validate parameters up front before creating temp directories or starting processes.
if ([string]::IsNullOrWhiteSpace($AdminUser)) {
    throw 'Parameter -AdminUser must not be empty.'
}
if ($AdminUser -match '[:\r\n]') {
    throw 'Parameter -AdminUser must not contain colon (:) or newline characters.'
}
if ([string]::IsNullOrWhiteSpace($AdminPassword)) {
    throw 'Parameter -AdminPassword must not be empty or whitespace-only.'
}

$resolvedOutputJson = ''
if (-not [string]::IsNullOrWhiteSpace($OutputJson)) {
    $resolvedOutputJson = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputJson)
    if (Test-Path -LiteralPath $resolvedOutputJson -PathType Container) {
        throw "Parameter -OutputJson '$OutputJson' refers to an existing directory."
    }
}

$effectiveBaseUrl = ''
$effectiveDbHost = $DbHost.Trim()
if ($isSelfHosted) {
    $effectiveDbHost = Resolve-QaManagedDbHost -DbHost $DbHost -UseExistingDb:$UseExistingDb
    if ([string]::IsNullOrWhiteSpace($DbUser)) {
        throw 'Parameter -DbUser must not be empty.'
    }
    if ([string]::IsNullOrWhiteSpace($InstallDbName) -or $InstallDbName -notmatch '\A[A-Za-z0-9_]+\z') {
        throw "Invalid -InstallDbName '$InstallDbName'. Only [A-Za-z0-9_] characters are allowed."
    }
    $effectiveBaseUrl = "http://127.0.0.1:$HttpPort"
}
else {
    $trimmedBaseUrl = $BaseUrl.Trim().TrimEnd('/')
    $parsedUri = $null
    if (-not [System.Uri]::TryCreate($trimmedBaseUrl, [System.UriKind]::Absolute, [ref]$parsedUri) -or
        $parsedUri.Scheme -notin @('http', 'https') -or
        -not [string]::IsNullOrEmpty($parsedUri.Query) -or
        -not [string]::IsNullOrEmpty($parsedUri.Fragment) -or
        -not [string]::IsNullOrEmpty($parsedUri.UserInfo)) {
        throw 'Invalid -BaseUrl. Expected an absolute http:// or https:// base URL without query, fragment, or userinfo.'
    }
    $effectiveBaseUrl = $trimmedBaseUrl
}

Register-QaSecretValue -Value $AdminPassword -MinLength 1
Register-QaSecretValue -Value $DbPassword -MinLength 1

$envKeysToSave = @('ESPO_QA_DB_PASSWORD', 'ESPO_QA_ADMIN_PASSWORD', 'MYSQL_PWD')
$savedEnv = @{}
foreach ($envKey in $envKeysToSave) {
    $savedEnv[$envKey] = [Environment]::GetEnvironmentVariable($envKey, 'Process')
}

$toolchain = $null
$mariaDbHandle = $null
$mariaDbAttempted = $false
$phpServerProc = $null
$phpServerPid = $null
$dbReady = $false
$smokeDirCreated = $false
$espoVersion = ''
$installElapsedMs = 0
$artifactDir = ''
$overallFailed = $false
$failureReason = ''

# Track records created during scenarios for idempotent cleanup in -BaseUrl mode.
$createdAccountId = ''
$s2dDeleted = $false
$createdRoleId = ''
$createdLowUserId = ''
$createdAdminAcctId = ''
$createdLowOwnedAcctId = ''
$createdLowDisposableAcctId = ''
$s4fOwnDeleted = $false
$createdExportAcctId = ''
$createdAttachmentId = ''
$externalCleanupDone = $false
$script:externalCleanupFailures = [System.Collections.Generic.List[string]]::new()
$script:externalCleanupResult = $null
$adminHeaders = $null
$adminBasic = ''

function Invoke-QaExternalCleanupItems {
    param(
        [Parameter(Mandatory = $true)][string]$BaseUrlValue,
        [Parameter(Mandatory = $true)][AllowEmptyCollection()][object[]]$Items,
        [Parameter(Mandatory = $true)][hashtable]$Headers,
        [int]$TimeoutSeconds = 10,
        [scriptblock]$Requester = $null
    )

    $attempted = 0
    $succeeded = 0
    $failures = [System.Collections.Generic.List[string]]::new()
    $trimmedBase = $BaseUrlValue.TrimEnd('/')

    foreach ($item in @($Items)) {
        if ($null -eq $item) { continue }
        $type = [string]$item.Type
        $id = [string]$item.Id
        if ([string]::IsNullOrWhiteSpace($type) -or [string]::IsNullOrWhiteSpace($id)) { continue }
        $attempted++
        $url = "$trimmedBase/api/v1/$type/$id"
        try {
            $resp = if ($null -ne $Requester) {
                & $Requester -Method 'DELETE' -Url $url -Headers $Headers -TimeoutSeconds $TimeoutSeconds
            }
            else {
                Invoke-QaApiRequest -Method 'DELETE' -Url $url -Headers $Headers -TimeoutSeconds $TimeoutSeconds
            }
            $code = if ($null -ne $resp -and $null -ne $resp.StatusCode) { [int]$resp.StatusCode } else { 0 }
            if ($code -in @(200, 204, 404)) {
                $succeeded++
            }
            else {
                $rawBody = if ($null -ne $resp -and $null -ne $resp.Body) { [string]$resp.Body } else { '' }
                $detail = if ($null -ne (Get-Command -Name 'Get-QaSafeBodySnippet' -ErrorAction SilentlyContinue)) {
                    Get-QaSafeBodySnippet -Body $rawBody -MaxLength 160
                }
                else {
                    $fallbackDetail = if ([string]::IsNullOrWhiteSpace($rawBody)) { '(empty)' } else { ([regex]::Replace($rawBody, '\s+', ' ')).Trim() }
                    if ($fallbackDetail.Length -gt 160) { $fallbackDetail.Substring(0, 160) + '...' } else { $fallbackDetail }
                }
                $failures.Add("DELETE /api/v1/$type/$id -> HTTP $code ($detail)")
            }
        }
        catch {
            $rawErrMsg = $_.Exception.Message
            $errMsg = if ($null -ne (Get-Command -Name 'Protect-QaSecretText' -ErrorAction SilentlyContinue)) {
                Protect-QaSecretText -Text $rawErrMsg
            }
            else {
                $rawErrMsg
            }
            $failures.Add("DELETE /api/v1/$type/$id -> HTTP 0 ($errMsg)")
        }
    }

    return [PSCustomObject]@{
        Ok        = ($failures.Count -eq 0)
        Attempted = $attempted
        Succeeded = $succeeded
        Failures  = @($failures)
    }
}

function Invoke-QaExternalCleanup {
    param(
        [hashtable]$Headers
    )

    if ($isSelfHosted -or $externalCleanupDone) {
        return
    }
    $script:externalCleanupDone = $true

    $cleanupItems = [System.Collections.Generic.List[hashtable]]::new()
    if (-not [string]::IsNullOrWhiteSpace($createdAttachmentId)) {
        $cleanupItems.Add(@{ Type = 'Attachment'; Id = $createdAttachmentId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdExportAcctId)) {
        $cleanupItems.Add(@{ Type = 'Account'; Id = $createdExportAcctId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdLowOwnedAcctId)) {
        $cleanupItems.Add(@{ Type = 'Account'; Id = $createdLowOwnedAcctId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdLowDisposableAcctId) -and -not $s4fOwnDeleted) {
        $cleanupItems.Add(@{ Type = 'Account'; Id = $createdLowDisposableAcctId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdAdminAcctId)) {
        $cleanupItems.Add(@{ Type = 'Account'; Id = $createdAdminAcctId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdAccountId) -and -not $s2dDeleted) {
        $cleanupItems.Add(@{ Type = 'Account'; Id = $createdAccountId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdLowUserId)) {
        $cleanupItems.Add(@{ Type = 'User'; Id = $createdLowUserId })
    }
    if (-not [string]::IsNullOrWhiteSpace($createdRoleId)) {
        $cleanupItems.Add(@{ Type = 'Role'; Id = $createdRoleId })
    }

    if ($cleanupItems.Count -eq 0) {
        $script:externalCleanupResult = [PSCustomObject]@{
            Ok        = $true
            Attempted = 0
            Succeeded = 0
            Failures  = @()
        }
        return
    }

    $effectiveHeaders = $Headers
    if ($null -eq $effectiveHeaders -or $effectiveHeaders.Count -eq 0) {
        if (-not [string]::IsNullOrWhiteSpace($adminBasic)) {
            $effectiveHeaders = @{
                'Authorization'      = "Basic $adminBasic"
                'Espo-Authorization' = $adminBasic
            }
        }
        else {
            $msg = "External cleanup skipped for $($cleanupItems.Count) fixture(s): missing admin authorization headers."
            $script:externalCleanupFailures.Add($msg)
            Write-QaSmokeLog "[FAIL] $msg" 'Red'
            return
        }
    }

    $cleanupRes = Invoke-QaExternalCleanupItems `
        -BaseUrlValue $effectiveBaseUrl `
        -Items @($cleanupItems) `
        -Headers $effectiveHeaders `
        -TimeoutSeconds 10
    $script:externalCleanupResult = $cleanupRes

    if (-not $cleanupRes.Ok) {
        foreach ($cf in @($cleanupRes.Failures)) {
            $safeCf = Protect-QaSecretText -Text ([string]$cf)
            $script:externalCleanupFailures.Add($safeCf)
        }
        Write-QaSmokeLog ("[FAIL] External smoke fixture cleanup failed ({0}/{1}): {2}" -f $script:externalCleanupFailures.Count, $cleanupRes.Attempted, ($script:externalCleanupFailures -join '; ')) 'Red'
    }
}

try {
    if ($isSelfHosted) {
        New-Item -ItemType Directory -Path $runLogDir -Force | Out-Null
        $consoleLogPath = Join-Path $runLogDir 'console.log'
        $srvStdout = Join-Path $runLogDir 'php-server-stdout.log'
        $srvStderr = Join-Path $runLogDir 'php-server-stderr.log'
    }

    if ($isSelfHosted) {
        # Recover any leftover HEAD backup from a killed verify-repro/verify-change run (only in self-hosted mode so -BaseUrl never mutates local build/)
        $startupEspoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
        $recovery = Restore-QaInterruptedHeadBackup -RepoRoot $repoRoot -EspoVersion $startupEspoVersion
        if ($recovery.Recovered) {
            Write-QaSmokeLog "[RECOVERY] Restored interrupted HEAD backup '$($recovery.RestoredFrom)' into build/EspoCRM-$startupEspoVersion." 'Yellow'
        }
        if ($recovery.RemovedBackups.Count -gt 0) {
            Write-QaSmokeLog "[RECOVERY] Removed $($recovery.RemovedBackups.Count) stale/incomplete leftover backup(s): $($recovery.RemovedBackups -join ', ')" 'Yellow'
        }

        Write-QaSmokeLog "Starting EspoCRM HTTP smoke suite (mode=self-hosted, baseUrl=$effectiveBaseUrl, db=${effectiveDbHost}:${DbPort}/${InstallDbName})" 'Cyan'

        # 1. Resolve toolchain (fail fast if PHP or MariaDB binaries are missing).
        $toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -MariaDbBinDir $MariaDbBinDir
        if (-not $toolchain.PhpBin) {
            throw "PHP executable not found ($($toolchain.PhpSource)). Pass -PhpBin or run scripts/qa/check-env.ps1."
        }
        if (-not $toolchain.MariaDbClient) {
            throw 'MariaDB/MySQL client executable (mariadb.exe / mysql.exe) not found. Pass -MariaDbBinDir or run scripts/qa/check-env.ps1.'
        }
        if (-not $UseExistingDb -and -not $toolchain.MariaDbDaemon) {
            throw "MariaDB/MySQL daemon (mariadbd.exe / mysqld.exe) not found ($($toolchain.MariaDbSource)). Pass -MariaDbBinDir or -UseExistingDb."
        }

        $preflight = Assert-QaEnvironmentPreflight `
            -ScriptDir $PSScriptRoot `
            -NeedsDb $true `
            -CheckLiveDb:$UseExistingDb `
            -RequiredDbNames @($InstallDbName) `
            -RequireComposer $false `
            -RequireVendor $true `
            -DbHost $effectiveDbHost `
            -DbPort $DbPort `
            -DbUser $DbUser `
            -DbPassword $DbPassword `
            -HttpPort $HttpPort `
            -PhpBin $PhpBin `
            -MariaDbBinDir $MariaDbBinDir
        Write-QaSmokeLog "Environment preflight passed (PHP=$($preflight.PhpVersion))." 'Green'

        $routerPhp = Join-Path $PSScriptRoot 'router.php'
        $installScript = Join-Path $PSScriptRoot 'install-app.php'
        if (-not (Test-Path -LiteralPath $routerPhp -PathType Leaf)) {
            throw "Required QA router script not found: '$routerPhp'."
        }
        if (-not (Test-Path -LiteralPath $installScript -PathType Leaf)) {
            throw "Required QA install helper script not found: '$installScript'."
        }

        # 2. Ensure HTTP port is free before starting MariaDB / build / install.
        if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 400) {
            throw "Port 127.0.0.1:$HttpPort is already in use. Stop the existing listener or pass a different -HttpPort."
        }

        # 3. Start isolated QA MariaDB unless -UseExistingDb.
        if ($UseExistingDb) {
            $pingRows = Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT 1;' -DbHost $effectiveDbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw
            if ((@($pingRows) -join '').Trim() -ne '1') {
                throw "Existing database ping failed on ${effectiveDbHost}:${DbPort}."
            }
            $dbReq = Assert-QaDbRequirements -Toolchain $toolchain -DbHost $effectiveDbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -RequiredSchemas @($InstallDbName)
            $dbReady = $true
            Write-QaSmokeLog "Connected to existing MariaDB at ${effectiveDbHost}:${DbPort} (version=$($dbReq.Version), time_zone=$($dbReq.SessionTimeZone), charset=$($dbReq.CharacterSetServer), maxPacket=$($dbReq.MaxAllowedPacket), InnoDB=$($dbReq.InnoDbSupport))." 'Green'
        }
        else {
            $mariaDbAttempted = $true
            $mariaDbHandle = Start-QaMariaDb `
                -Toolchain $toolchain `
                -Port $DbPort `
                -DataDir $defaults.MariaDbDataDir `
                -TmpDir $defaults.MariaDbTmpDir `
                -DbUser $DbUser `
                -DbPassword $DbPassword
            $dbReady = $true
            Write-QaSmokeLog "Started isolated QA MariaDB (PID=$($mariaDbHandle.Pid), 127.0.0.1:$DbPort)." 'Green'
        }

        # 4. Reset clean smoke database.
        Reset-QaDatabase `
            -Toolchain $toolchain `
            -DatabaseName $InstallDbName `
            -DbHost $effectiveDbHost `
            -DbPort $DbPort `
            -DbUser $DbUser `
            -DbPassword $DbPassword
        Write-QaSmokeLog "Reset clean database '$InstallDbName'." 'DarkGray'

        # 5. Assemble clean build/EspoCRM-<version> unless -SkipBuild or existing package is verified up-to-date.
        $espoVersion = $startupEspoVersion
        $expectedPackageDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
        if ($SkipBuild) {
            if (-not (Test-Path -LiteralPath $expectedPackageDir -PathType Container)) {
                throw "Build package not found at '$expectedPackageDir' and -SkipBuild was specified. Omit -SkipBuild to assemble build/EspoCRM-$espoVersion."
            }
            $packageDir = (Resolve-Path -LiteralPath $expectedPackageDir).Path
            Write-QaSmokeLog "Reusing existing build package at $packageDir (-SkipBuild)." 'Yellow'
        }
        elseif ((Test-Path -LiteralPath $expectedPackageDir -PathType Container) -and -not (Test-QaBuildPackageStale -RepoRootPath $repoRoot -PackageDirPath $expectedPackageDir)) {
            $packageDir = (Resolve-Path -LiteralPath $expectedPackageDir).Path
            Write-QaSmokeLog "Reusing up-to-date build package at $packageDir (manifest & source freshness verified)." 'Green'
        }
        else {
            Write-QaSmokeLog "Assembling clean build/EspoCRM-$espoVersion..." 'Cyan'
            $packageDir = Build-QaEspoPackage -RepoRoot $repoRoot -Force
            Write-QaSmokeLog "Assembled package: $packageDir" 'Green'
        }

        Assert-QaBuildPackageIntegrity -PackageDir $packageDir -RejectOverlay

        # 6. Mirror clean build into isolated per-PID/runId smoke dir (espocrm-qa-http-smoke[-<HttpPort>]-p<PID>-<runId>) and run install-app.php.
        if (Test-Path -LiteralPath $smokeDir) {
            Remove-QaDirectorySafe -Path $smokeDir
        }
        $smokeDirCreated = $true
        Invoke-QaRobocopy -SourceDir $packageDir -DestinationDir $smokeDir -Mirror

        $installTmpDir = Join-Path $runLogDir 'install-tmp'
        New-Item -ItemType Directory -Path $installTmpDir -Force | Out-Null
        $installCall = Invoke-QaInstallerWithEnvCleanup `
            -PhpBin $toolchain.PhpBin `
            -InstallScript $installScript `
            -InstallerArgs @(
                "--target-dir=$smokeDir",
                "--db-host=$effectiveDbHost",
                "--db-port=$DbPort",
                "--db-name=$InstallDbName",
                "--db-user=$DbUser",
                "--site-url=$effectiveBaseUrl",
                "--admin-user=$AdminUser",
                '--timezone=UTC'
            ) `
            -DbPassword $DbPassword `
            -AdminPassword $AdminPassword `
            -TempDir $installTmpDir
        $installRaw = @($installCall.Output)
        $installExit = [int]$installCall.ExitCode

        $installStdout = (@($installRaw | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $installStderr = (@($installRaw | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { $_.ToString() }) -join "`n").Trim()
        $installCombined = Protect-QaSecretText -Text ((@($installStdout, $installStderr) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join "`n")
        if (-not [string]::IsNullOrWhiteSpace($consoleLogPath) -and -not [string]::IsNullOrWhiteSpace($installCombined)) {
            Add-Content -LiteralPath $consoleLogPath -Value $installCombined -Encoding UTF8
        }

        $jsonStart = $installStdout.IndexOf('{')
        $jsonEnd = $installStdout.LastIndexOf('}')
        $installJsonText = if ($jsonStart -ge 0 -and $jsonEnd -ge $jsonStart) {
            $installStdout.Substring($jsonStart, $jsonEnd - $jsonStart + 1)
        }
        else {
            $installStdout
        }

        $installResult = $null
        if (-not [string]::IsNullOrWhiteSpace($installJsonText)) {
            try {
                $installResult = $installJsonText | ConvertFrom-Json
            }
            catch {
                throw "install-app.php produced invalid JSON (exit $installExit): $installCombined"
            }
        }
        if ($null -eq $installResult) {
            throw "install-app.php produced no JSON output (exit $installExit): $installCombined"
        }

        $rawInstalledFlag = Get-QaJsonProperty -Object $installResult -Name 'installed'
        $installedFlag = ($rawInstalledFlag -is [bool]) -and $rawInstalledFlag
        $installedAdminId = [string](Get-QaJsonProperty -Object $installResult -Name 'adminUserId')
        $installElapsedMs = [int](Get-QaJsonProperty -Object $installResult -Name 'elapsedMs')
        if ($installExit -ne 0 -or -not $installedFlag -or [string]::IsNullOrWhiteSpace($installedAdminId)) {
            throw "Fresh install failed (exit $installExit): $installCombined"
        }

        Write-QaSmokeLog "Fresh install succeeded (version=$espoVersion, adminUserId=$installedAdminId, elapsed=${installElapsedMs}ms)." 'Green'

        # 7. Launch PHP built-in server on 127.0.0.1:$HttpPort and poll GET / until responsive (15s timeout).
        if (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 300) {
            throw "Port 127.0.0.1:$HttpPort became occupied before PHP smoke server startup."
        }

        $publicDir = Join-Path $smokeDir 'public'
        $phpSrvTmpDir = Join-Path $runLogDir 'php-srv-tmp'
        New-Item -ItemType Directory -Path $phpSrvTmpDir -Force | Out-Null
        $phpServerArgs = @(Get-QaPhpServerArgs -HttpPort $HttpPort -PublicDir $publicDir -RouterPhp $routerPhp -TempDir $phpSrvTmpDir)
        $savedSrvTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
        $savedSrvTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
        $savedSrvTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
        try {
            $env:TEMP = $phpSrvTmpDir
            $env:TMP = $phpSrvTmpDir
            $env:TMPDIR = $phpSrvTmpDir
            $phpServerProc = Start-Process `
                -FilePath $toolchain.PhpBin `
                -ArgumentList (Format-QaProcessArgumentList -Arguments $phpServerArgs) `
                -WorkingDirectory $smokeDir `
                -PassThru `
                -WindowStyle Hidden `
                -RedirectStandardOutput $srvStdout `
                -RedirectStandardError $srvStderr
            $phpServerPid = $phpServerProc.Id
        }
        finally {
            if ($null -eq $savedSrvTemp) { Remove-Item Env:TEMP -ErrorAction SilentlyContinue } else { $env:TEMP = $savedSrvTemp }
            if ($null -eq $savedSrvTmp) { Remove-Item Env:TMP -ErrorAction SilentlyContinue } else { $env:TMP = $savedSrvTmp }
            if ($null -eq $savedSrvTmpDir) { Remove-Item Env:TMPDIR -ErrorAction SilentlyContinue } else { $env:TMPDIR = $savedSrvTmpDir }
        }

        $readyDeadline = [DateTime]::UtcNow.AddSeconds(15)
        $serverReady = $false
        $lastReadyError = 'server socket not yet listening'

        while ([DateTime]::UtcNow -lt $readyDeadline) {
            if ($phpServerProc.get_HasExited()) {
                $phpServerProc.WaitForExit()
                $errTail = Get-QaLogTailSafe -Path $srvStderr -TailLines 30
                throw "PHP built-in server exited prematurely (exit $($phpServerProc.ExitCode)): $errTail"
            }

            if (-not (Test-TcpPortOpen -HostName '127.0.0.1' -Port $HttpPort -TimeoutMs 250)) {
                Start-Sleep -Milliseconds 150
                continue
            }

            $remainingSec = [int][Math]::Ceiling(($readyDeadline - [DateTime]::UtcNow).TotalSeconds)
            $probeTimeout = [Math]::Max(3, [Math]::Min(10, $remainingSec))
            try {
                $readyResp = Invoke-QaApiRequest -Method 'GET' -Url "$effectiveBaseUrl/" -TimeoutSeconds $probeTimeout
                if ($readyResp.StatusCode -eq 200) {
                    $serverReady = $true
                    break
                }
                $lastReadyError = "GET / returned HTTP $($readyResp.StatusCode)"
            }
            catch {
                $readyEx = $_.Exception
                while ($null -ne $readyEx.InnerException -and $readyEx -is [System.Management.Automation.MethodInvocationException]) {
                    $readyEx = $readyEx.InnerException
                }
                $lastReadyError = $readyEx.Message
            }

            Start-Sleep -Milliseconds 200
        }

        if (-not $serverReady) {
            $errTail = Get-QaLogTailSafe -Path $srvStderr -TailLines 30
            throw "Timed out after 15s waiting for PHP built-in server at $effectiveBaseUrl/ ($lastReadyError).`n$errTail"
        }

        Write-QaSmokeLog "PHP smoke server ready at $effectiveBaseUrl (PID=$($phpServerProc.Id))." 'Green'
    }
    else {
        Write-QaSmokeLog "Starting EspoCRM HTTP smoke suite (mode=external-base-url, baseUrl=$effectiveBaseUrl)" 'Cyan'
    }

    # =========================================================================
    # Scenario 1 — Auth 401 & Admin Login Token 200
    # =========================================================================
    $s1Name = 'Scenario 1: Auth 401 & Admin Login Token 200'
    $adminBasic = ConvertTo-QaBasicToken -UserName $AdminUser -Secret $AdminPassword
    $wrongBasic = ConvertTo-QaBasicToken -UserName $AdminUser -Secret "${AdminPassword}_WrongSmoke999!"
    Register-QaSecretValue -Value $adminBasic
    Register-QaSecretValue -Value $wrongBasic
    $adminToken = ''

    $null = Invoke-QaSmokeCheck `
        -Id 'S1a' `
        -Scenario $s1Name `
        -Name 'GET /api/v1/App/user (unauthenticated)' `
        -Method 'GET' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/App/user' `
        -ExpectedStatus '401' `
        -Assert {
            param($r)
            return Test-QaSmokeDeniedResponse `
                -Response $r `
                -ExpectedStatus 401 `
                -ForbiddenPatterns @('"userName"\s*:', '"token"\s*:', '"acl"\s*:') `
                -SuccessMessage 'Unauthenticated request rejected with 401 (no user/token body leak)'
        }

    $null = Invoke-QaSmokeCheck `
        -Id 'S1b' `
        -Scenario $s1Name `
        -Name 'GET /api/v1/App/user (wrong Basic password)' `
        -Method 'GET' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/App/user' `
        -ExpectedStatus '401' `
        -Headers @{
            'Authorization'      = "Basic $wrongBasic"
            'Espo-Authorization' = $wrongBasic
        } `
        -Assert {
            param($r)
            return Test-QaSmokeDeniedResponse `
                -Response $r `
                -ExpectedStatus 401 `
                -ForbiddenPatterns @('"userName"\s*:', '"token"\s*:', '"acl"\s*:') `
                -SuccessMessage 'Wrong Basic password rejected with 401 (no user/token body leak)'
        }

    # Explicitly omit Espo-Authorization-Create-Token-Secret so token is stateless for Scenario 6.
    $s1cResp = Invoke-QaSmokeCheck `
        -Id 'S1c' `
        -Scenario $s1Name `
        -Name 'GET /api/v1/App/user (admin login & token)' `
        -Method 'GET' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/App/user' `
        -ExpectedStatus '200' `
        -Headers @{
            'Authorization'      = "Basic $adminBasic"
            'Espo-Authorization' = $adminBasic
        } `
        -Assert {
            param($r)
            if ($r.StatusCode -ne 200) {
                return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode)" }
            }
            $userObj = Get-QaJsonProperty -Object $r.Json -Name 'user'
            $actualUser = [string](Get-QaJsonProperty -Object $userObj -Name 'userName')
            $tok = [string](Get-QaJsonProperty -Object $r.Json -Name 'token')
            $ok = ($actualUser -eq $AdminUser) -and (-not [string]::IsNullOrWhiteSpace($tok))
            return [PSCustomObject]@{
                Passed = $ok
                Detail = if ($ok) {
                    "Authenticated as '$actualUser'; stateless auth token acquired"
                }
                else {
                    "Expected user.userName='$AdminUser' and non-empty token; got userName='$actualUser', tokenPresent=$(-not [string]::IsNullOrWhiteSpace($tok))"
                }
            }
        }

    if ($null -ne $s1cResp -and $s1cResp.StatusCode -eq 200 -and $null -ne $s1cResp.Json) {
        $capturedToken = [string](Get-QaJsonProperty -Object $s1cResp.Json -Name 'token')
        if (-not [string]::IsNullOrWhiteSpace($capturedToken)) {
            $adminToken = $capturedToken
            Register-QaSecretValue -Value $adminToken -MinLength 1
        }
    }

    # Reuse the acquired stateless admin token across Scenarios 2-5 so we do not mint extra tokens
    # (and fall back to Basic password only if S1c failed to obtain a token).
    $adminHeaders = if (-not [string]::IsNullOrWhiteSpace($adminToken)) {
        $adminTokenBasic = ConvertTo-QaBasicToken -UserName $AdminUser -Secret $adminToken
        Register-QaSecretValue -Value $adminTokenBasic
        @{
            'Authorization'               = "Basic $adminTokenBasic"
            'Espo-Authorization'          = $adminTokenBasic
            'Espo-Authorization-By-Token' = 'true'
        }
    }
    else {
        @{
            'Authorization'      = "Basic $adminBasic"
            'Espo-Authorization' = $adminBasic
        }
    }

    # =========================================================================
    # Scenario 2 — Account CRUD Lifecycle & Post-Delete Verification
    # =========================================================================
    $s2Name = 'Scenario 2: Account CRUD Lifecycle & Post-Delete'
    $acctId = ''

    $s2aResp = Invoke-QaSmokeCheck `
        -Id 'S2a' `
        -Scenario $s2Name `
        -Name "POST /api/v1/Account (create $smokeAcctName)" `
        -Method 'POST' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/Account' `
        -ExpectedStatus '200' `
        -Headers $adminHeaders `
        -Body ([ordered]@{
            name = $smokeAcctName
            type = 'Customer'
        }) `
        -Assert {
            param($r)
            if ($r.StatusCode -ne 200) {
                return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
            }
            $idVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
            $nameVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'name')
            $typeVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'type')
            $ok = (-not [string]::IsNullOrWhiteSpace($idVal)) -and ($nameVal -eq $smokeAcctName) -and ($typeVal -eq 'Customer')
            return [PSCustomObject]@{
                Passed = $ok
                Detail = if ($ok) { "Created Account id=$idVal" } else { "Unexpected payload: id='$idVal', name='$nameVal', type='$typeVal'" }
            }
        }

    if ($null -ne $s2aResp -and $s2aResp.StatusCode -eq 200 -and $null -ne $s2aResp.Json) {
        $acctId = [string](Get-QaJsonProperty -Object $s2aResp.Json -Name 'id')
        $createdAccountId = $acctId
    }

    if ([string]::IsNullOrWhiteSpace($acctId)) {
        Add-QaCheckRecord -Id 'S2b' -Scenario $s2Name -Name 'GET /api/v1/Account/{id}' -Method 'GET' -Path '/api/v1/Account/{id}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S2a did not create Account.'
        Add-QaCheckRecord -Id 'S2c' -Scenario $s2Name -Name 'PUT /api/v1/Account/{id} (type=Partner)' -Method 'PUT' -Path '/api/v1/Account/{id}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S2a did not create Account.'
        Add-QaCheckRecord -Id 'S2d' -Scenario $s2Name -Name 'DELETE /api/v1/Account/{id}' -Method 'DELETE' -Path '/api/v1/Account/{id}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S2a did not create Account.'
        Add-QaCheckRecord -Id 'S2e' -Scenario $s2Name -Name 'GET /api/v1/Account/{id} (admin post-delete soft-deleted state)' -Method 'GET' -Path '/api/v1/Account/{id}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S2a did not create Account.'
        Add-QaCheckRecord -Id 'S2f' -Scenario $s2Name -Name 'DELETE /api/v1/Account/{id} (repeat delete -> 404)' -Method 'DELETE' -Path '/api/v1/Account/{id}' -ExpectedStatus '404' -Passed $false -Detail 'Skipped: prerequisite S2a did not create Account.'
    }
    else {
        $null = Invoke-QaSmokeCheck `
            -Id 'S2b' `
            -Scenario $s2Name `
            -Name 'GET /api/v1/Account/{id} (verify created)' `
            -Method 'GET' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path "/api/v1/Account/$acctId" `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Assert {
                param($r)
                if ($r.StatusCode -ne 200) {
                    return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode)" }
                }
                $nameVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'name')
                $ok = ($nameVal -eq $smokeAcctName)
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) { "Loaded Account name='$nameVal'" } else { "Expected name='$smokeAcctName', got '$nameVal'" }
                }
            }

        $null = Invoke-QaSmokeCheck `
            -Id 'S2c' `
            -Scenario $s2Name `
            -Name 'PUT /api/v1/Account/{id} (update type=Partner)' `
            -Method 'PUT' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path "/api/v1/Account/$acctId" `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Body ([ordered]@{ type = 'Partner' }) `
            -Assert {
                param($r)
                if ($r.StatusCode -ne 200) {
                    return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                }
                $typeVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'type')
                if ($typeVal -ne 'Partner') {
                    return [PSCustomObject]@{ Passed = $false; Detail = "Expected type='Partner', got '$typeVal'" }
                }
                $verifyGet = Invoke-QaApiRequest -Method 'GET' -Url "$effectiveBaseUrl/api/v1/Account/$acctId" -Headers $adminHeaders
                $persistedType = [string](Get-QaJsonProperty -Object $verifyGet.Json -Name 'type')
                $persistedName = [string](Get-QaJsonProperty -Object $verifyGet.Json -Name 'name')
                $ok = ($verifyGet.StatusCode -eq 200) -and ($persistedType -eq 'Partner') -and ($persistedName -eq $smokeAcctName)
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) { "Updated Account type='$typeVal' and verified persisted via follow-up GET" } else { "PUT returned Partner, but follow-up GET returned HTTP $($verifyGet.StatusCode) type='$persistedType' name='$persistedName'" }
                }
            }

        $s2dResp = Invoke-QaSmokeCheck `
            -Id 'S2d' `
            -Scenario $s2Name `
            -Name 'DELETE /api/v1/Account/{id}' `
            -Method 'DELETE' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path "/api/v1/Account/$acctId" `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Assert {
                param($r)
                $bodyTrim = if ($null -ne $r.Body) { $r.Body.Trim() } else { '' }
                $ok = ($r.StatusCode -eq 200) -and ($bodyTrim -ieq 'true')
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) { 'Account soft-deleted (HTTP 200, body=true)' } else { "Expected 200 with body 'true', got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                }
            }
        if ($null -ne $s2dResp -and $s2dResp.StatusCode -eq 200 -and ($s2dResp.Body.Trim() -ieq 'true')) {
            $s2dDeleted = $true
        }

        # Note on EspoCRM 10.x contract (application/Espo/Core/Record/Service.php:268-270 &
        # tests/integration/Espo/Record/RestoreDeletedTest.php): effective admins calling GET on a
        # soft-deleted record intentionally receive HTTP 200 with deleted=true (enabling restoreDeleted),
        # while repeat DELETE/PUT as admin (S2f) and GET as non-admin (S4d) return HTTP 404.
        $null = Invoke-QaSmokeCheck `
            -Id 'S2e' `
            -Scenario $s2Name `
            -Name 'GET /api/v1/Account/{id} (admin post-delete soft-deleted state)' `
            -Method 'GET' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path "/api/v1/Account/$acctId" `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Assert {
                param($r)
                if ($r.StatusCode -eq 200) {
                    $deletedVal = Get-QaJsonProperty -Object $r.Json -Name 'deleted'
                    $isDeleted = ($deletedVal -is [bool] -and $deletedVal)
                    return [PSCustomObject]@{
                        Passed = $isDeleted
                        Detail = if ($isDeleted) {
                            'Admin GET of soft-deleted Account returned HTTP 200 with deleted=true (EspoCRM restoreDeleted contract)'
                        }
                        else {
                            "Admin GET returned HTTP 200 but deleted='$deletedVal' (expected true)"
                        }
                    }
                }
                return [PSCustomObject]@{
                    Passed = $false
                    Detail = "Expected HTTP 200 with deleted=true for admin read of soft-deleted Account, got $($r.StatusCode)"
                }
            }

        $null = Invoke-QaSmokeCheck `
            -Id 'S2f' `
            -Scenario $s2Name `
            -Name 'DELETE /api/v1/Account/{id} (post-delete repeat delete -> 404)' `
            -Method 'DELETE' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path "/api/v1/Account/$acctId" `
            -ExpectedStatus '404' `
            -Headers $adminHeaders `
            -Assert {
                param($r)
                return Test-QaSmokeDeniedResponse `
                    -Response $r `
                    -ExpectedStatus 404 `
                    -ForbiddenPatterns @('"name"\s*:', '"deleted"\s*:') `
                    -ForbiddenLiterals @($smokeAcctName, $acctId) `
                    -SuccessMessage 'Repeat DELETE on soft-deleted Account returned 404 (no record leakage)'
            }
    }

    $null = Invoke-QaSmokeCheck `
        -Id 'S2g' `
        -Scenario $s2Name `
        -Name 'GET /api/v1/Account/nonexistent00000000 (missing record -> 404)' `
        -Method 'GET' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/Account/nonexistent00000000' `
        -ExpectedStatus '404' `
        -Headers $adminHeaders `
        -Assert {
            param($r)
            return Test-QaSmokeDeniedResponse `
                -Response $r `
                -ExpectedStatus 404 `
                -ForbiddenPatterns @('"id"\s*:', '"name"\s*:') `
                -SuccessMessage 'Non-existent Account GET returned 404 (no record leakage)'
        }

    # =========================================================================
    # Scenario 3 — Role Duplicate 409 & Referenced Role Delete 409
    # =========================================================================
    $s3Name = 'Scenario 3: Role Duplicate 409 & Referenced Role Delete 409'
    $rolePayload = [ordered]@{
        name             = $smokeRoleName
        exportPermission = 'no'
        data             = [ordered]@{
            Account = [ordered]@{
                create = 'no'
                read   = 'own'
                edit   = 'own'
                delete = 'own'
            }
        }
    }
    $roleId = ''
    $lowUserPassword = 'QaUser123!'
    Register-QaSecretValue -Value $lowUserPassword
    $lowUserId = ''

    $s3aResp = Invoke-QaSmokeCheck `
        -Id 'S3a' `
        -Scenario $s3Name `
        -Name "POST /api/v1/Role (create $smokeRoleName)" `
        -Method 'POST' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/Role' `
        -ExpectedStatus '200' `
        -Headers $adminHeaders `
        -Body $rolePayload `
        -Assert {
            param($r)
            if ($r.StatusCode -ne 200) {
                return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
            }
            $idVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
            $nameVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'name')
            $ok = (-not [string]::IsNullOrWhiteSpace($idVal)) -and ($nameVal -eq $smokeRoleName)
            return [PSCustomObject]@{
                Passed = $ok
                Detail = if ($ok) { "Created Role id=$idVal" } else { "Unexpected Role payload: id='$idVal', name='$nameVal'" }
            }
        }

    if ($null -ne $s3aResp -and $s3aResp.StatusCode -eq 200 -and $null -ne $s3aResp.Json) {
        $roleId = [string](Get-QaJsonProperty -Object $s3aResp.Json -Name 'id')
        $createdRoleId = $roleId
    }

    if ([string]::IsNullOrWhiteSpace($roleId)) {
        Add-QaCheckRecord -Id 'S3b' -Scenario $s3Name -Name 'POST /api/v1/Role (duplicate -> 409)' -Method 'POST' -Path '/api/v1/Role' -ExpectedStatus '409' -Passed $false -Detail 'Skipped: prerequisite S3a did not create Role.'
        Add-QaCheckRecord -Id 'S3c' -Scenario $s3Name -Name "POST /api/v1/User (create $lowUserName)" -Method 'POST' -Path '/api/v1/User' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S3a did not create Role.'
        Add-QaCheckRecord -Id 'S3d' -Scenario $s3Name -Name 'DELETE /api/v1/Role/{id} (referenced -> 409)' -Method 'DELETE' -Path '/api/v1/Role/{id}' -ExpectedStatus '409' -Passed $false -Detail 'Skipped: prerequisite S3a did not create Role.'
    }
    else {
        # Repeat identical POST /api/v1/Role WITHOUT X-Skip-Duplicate-Check.
        $null = Invoke-QaSmokeCheck `
            -Id 'S3b' `
            -Scenario $s3Name `
            -Name 'POST /api/v1/Role (duplicate check -> 409)' `
            -Method 'POST' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/Role' `
            -ExpectedStatus '409' `
            -Headers $adminHeaders `
            -Body $rolePayload `
            -Assert {
                param($r)
                if ($r.StatusCode -ne 409) {
                    return [PSCustomObject]@{ Passed = $false; Detail = "Expected 409, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                }
                $statusReason = Get-QaHeaderValue -Headers $r.Headers -Name 'X-Status-Reason'
                $reasonOk = ($statusReason -match '(?i)duplicate')
                $bodyStartsArray = ($null -ne $r.Body) -and $r.Body.TrimStart().StartsWith('[')
                $matchedIds = @()
                if ($bodyStartsArray -and $null -ne $r.Json) {
                    $matchedIds = @($r.Json | Where-Object { [string](Get-QaJsonProperty -Object $_ -Name 'id') -eq $roleId })
                }
                $containsRoleId = ($matchedIds.Count -ge 1)
                $ok = $reasonOk -and $bodyStartsArray -and $containsRoleId
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) {
                        "HTTP 409, X-Status-Reason='$statusReason', duplicate list contains roleId=$roleId"
                    }
                    else {
                        "X-Status-Reason='$statusReason', isJsonArray=$bodyStartsArray, containsRoleId=$containsRoleId, body=$(Get-QaSafeBodySnippet -Body $r.Body)"
                    }
                }
            }

        $s3cResp = Invoke-QaSmokeCheck `
            -Id 'S3c' `
            -Scenario $s3Name `
            -Name "POST /api/v1/User (create $lowUserName with restricted role)" `
            -Method 'POST' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/User' `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Body ([ordered]@{
                userName = $lowUserName
                lastName = 'Smoke'
                type     = 'regular'
                isActive = $true
                password = $lowUserPassword
                rolesIds = @($roleId)
            }) `
            -Assert {
                param($r)
                if ($r.StatusCode -ne 200) {
                    return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                }
                $idVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
                $uName = [string](Get-QaJsonProperty -Object $r.Json -Name 'userName')
                $ok = (-not [string]::IsNullOrWhiteSpace($idVal)) -and ($uName -eq $lowUserName)
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) { "Created User '$uName' id=$idVal" } else { "Unexpected User payload: id='$idVal', userName='$uName'" }
                }
            }

        if ($null -ne $s3cResp -and $s3cResp.StatusCode -eq 200 -and $null -ne $s3cResp.Json) {
            $lowUserId = [string](Get-QaJsonProperty -Object $s3cResp.Json -Name 'id')
            $createdLowUserId = $lowUserId
        }

        if ([string]::IsNullOrWhiteSpace($lowUserId)) {
            Add-QaCheckRecord -Id 'S3d' -Scenario $s3Name -Name 'DELETE /api/v1/Role/{id} (referenced -> 409)' -Method 'DELETE' -Path "/api/v1/Role/$roleId" -ExpectedStatus '409' -Passed $false -Detail "Skipped: prerequisite S3c did not create $lowUserName user."
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S3d' `
                -Scenario $s3Name `
                -Name 'DELETE /api/v1/Role/{id} (assigned to user -> 409)' `
                -Method 'DELETE' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Role/$roleId" `
                -ExpectedStatus '409' `
                -Headers $adminHeaders `
                -Assert {
                    param($r)
                    if ($r.StatusCode -ne 409) {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected 409, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                    }
                    $hasReason = ($null -ne $r.Body) -and $r.Body.Contains('cannotRemoveUsedByUsers')
                    if (-not $hasReason) {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected body to contain 'cannotRemoveUsedByUsers', got: $(Get-QaSafeBodySnippet -Body $r.Body)" }
                    }
                    $verifyRole = Invoke-QaApiRequest -Method 'GET' -Url "$effectiveBaseUrl/api/v1/Role/$roleId" -Headers $adminHeaders
                    $roleStillAlive = ($verifyRole.StatusCode -eq 200) `
                        -and ((Get-QaJsonProperty -Object $verifyRole.Json -Name 'id') -eq $roleId) `
                        -and ((Get-QaJsonProperty -Object $verifyRole.Json -Name 'deleted') -ne $true)
                    return [PSCustomObject]@{
                        Passed = $roleStillAlive
                        Detail = if ($roleStillAlive) {
                            'HTTP 409 with cannotRemoveUsedByUsers verified and Role confirmed active via follow-up GET'
                        }
                        else {
                            "HTTP 409 returned, but follow-up GET /api/v1/Role/$roleId failed persistence check (status=$($verifyRole.StatusCode), deleted=$(Get-QaJsonProperty -Object $verifyRole.Json -Name 'deleted'))"
                        }
                    }
                }
        }
    }

    # =========================================================================
    # Scenario 4 — Low-Priv User ACL 403 Enforcement & Record-Level own Controls
    # =========================================================================
    $s4Name = 'Scenario 4: Low-Priv User ACL 403 Enforcement'
    $adminAcctId = ''

    # Always create a fresh LIVE non-deleted Account owned by admin (never reuse Scenario 2's deleted Account).
    $s4SetupResp = Invoke-QaSmokeCheck `
        -Id 'S4-setup' `
        -Scenario $s4Name `
        -Name 'POST /api/v1/Account (admin creates live record for ACL test)' `
        -Method 'POST' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/Account' `
        -ExpectedStatus '200' `
        -Headers $adminHeaders `
        -Body ([ordered]@{ name = $adminAcctName }) `
        -Assert {
            param($r)
            if ($r.StatusCode -ne 200) {
                return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
            }
            $idVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
            $ok = -not [string]::IsNullOrWhiteSpace($idVal)
            return [PSCustomObject]@{
                Passed = $ok
                Detail = if ($ok) { "Created live admin Account id=$idVal" } else { 'Response JSON missing id' }
            }
        }

    if ($null -ne $s4SetupResp -and $s4SetupResp.StatusCode -eq 200 -and $null -ne $s4SetupResp.Json) {
        $adminAcctId = [string](Get-QaJsonProperty -Object $s4SetupResp.Json -Name 'id')
        $createdAdminAcctId = $adminAcctId
    }

    $lowHeaders = $null
    if ([string]::IsNullOrWhiteSpace($lowUserId)) {
        Add-QaCheckRecord -Id 'S4a' -Scenario $s4Name -Name 'POST /api/v1/Account (low-priv -> 403)' -Method 'POST' -Path '/api/v1/Account' -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4a-verify' -Scenario $s4Name -Name "GET /api/v1/Account?name=$forbiddenAcctName (verify denied POST did not persist)" -Method 'GET' -Path '/api/v1/Account' -ExpectedStatus '200' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4b' -Scenario $s4Name -Name 'GET /api/v1/Role (low-priv -> 403)' -Method 'GET' -Path '/api/v1/Role' -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4c' -Scenario $s4Name -Name 'GET /api/v1/Account/{adminAcctId} (low-priv -> 403)' -Method 'GET' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4c-own' -Scenario $s4Name -Name 'GET /api/v1/Account/{lowOwnedAcctId} (read=own positive control -> 200)' -Method 'GET' -Path '/api/v1/Account/{lowOwnedAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4d' -Scenario $s4Name -Name 'GET /api/v1/Account/{deletedAcctId} (low-priv -> 404)' -Method 'GET' -Path '/api/v1/Account/{deletedAcctId}' -ExpectedStatus '404' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4e' -Scenario $s4Name -Name 'PUT /api/v1/Account/{adminAcctId} (low-priv edit=own entity-level denied -> 403)' -Method 'PUT' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4e-verify' -Scenario $s4Name -Name 'GET /api/v1/Account/{adminAcctId} (verify denied PUT did not mutate DB)' -Method 'GET' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4e-own' -Scenario $s4Name -Name 'PUT /api/v1/Account/{lowOwnedAcctId} (edit=own positive control -> 200)' -Method 'PUT' -Path '/api/v1/Account/{lowOwnedAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4f' -Scenario $s4Name -Name 'DELETE /api/v1/Account/{adminAcctId} (low-priv delete=own entity-level denied -> 403)' -Method 'DELETE' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4f-verify' -Scenario $s4Name -Name 'GET /api/v1/Account/{adminAcctId} (verify denied DELETE left record active)' -Method 'GET' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4f-own' -Scenario $s4Name -Name 'DELETE /api/v1/Account/{lowDisposableAcctId} (delete=own positive control -> 200)' -Method 'DELETE' -Path '/api/v1/Account/{lowDisposableAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
        Add-QaCheckRecord -Id 'S4g' -Scenario $s4Name -Name 'POST /api/v1/Export (low-priv exportPermission=no -> 403)' -Method 'POST' -Path '/api/v1/Export' -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
    }
    else {
        $lowBasic = ConvertTo-QaBasicToken -UserName $lowUserName -Secret $lowUserPassword
        Register-QaSecretValue -Value $lowBasic
        $lowHeaders = @{
            'Authorization'      = "Basic $lowBasic"
            'Espo-Authorization' = $lowBasic
        }

        # Admin provisions two Accounts owned by $lowUserId so S4c-own / S4e-own / S4f-own verify record-level
        # `own` permissions positively while S4c / S4e / S4f verify entity-level 403 denial on $adminAcctId.
        $lowOwnedAcctId = ''
        $lowOwnedSetupErr = ''
        try {
            $lowOwnedSetupResp = Invoke-QaApiRequest `
                -Method 'POST' `
                -Url "$effectiveBaseUrl/api/v1/Account" `
                -Headers $adminHeaders `
                -Body ([ordered]@{
                    name           = $lowOwnedAcctName
                    assignedUserId = $lowUserId
                }) `
                -TimeoutSeconds 15
            if ($null -ne $lowOwnedSetupResp -and $lowOwnedSetupResp.StatusCode -eq 200 -and $null -ne $lowOwnedSetupResp.Json) {
                $lowOwnedAcctId = [string](Get-QaJsonProperty -Object $lowOwnedSetupResp.Json -Name 'id')
                $createdLowOwnedAcctId = $lowOwnedAcctId
            }
            else {
                $lowOwnedSetupErr = if ($null -ne $lowOwnedSetupResp) { "HTTP $($lowOwnedSetupResp.StatusCode): $(Get-QaSafeBodySnippet -Body $lowOwnedSetupResp.Body)" } else { 'no response' }
            }
        }
        catch {
            $lowOwnedSetupErr = Protect-QaSecretText -Text $_.Exception.Message
        }

        $lowDisposableAcctId = ''
        $lowDisposableSetupErr = ''
        try {
            $lowDisposableSetupResp = Invoke-QaApiRequest `
                -Method 'POST' `
                -Url "$effectiveBaseUrl/api/v1/Account" `
                -Headers $adminHeaders `
                -Body ([ordered]@{
                    name           = $lowDisposableAcctName
                    assignedUserId = $lowUserId
                }) `
                -TimeoutSeconds 15
            if ($null -ne $lowDisposableSetupResp -and $lowDisposableSetupResp.StatusCode -eq 200 -and $null -ne $lowDisposableSetupResp.Json) {
                $lowDisposableAcctId = [string](Get-QaJsonProperty -Object $lowDisposableSetupResp.Json -Name 'id')
                $createdLowDisposableAcctId = $lowDisposableAcctId
            }
            else {
                $lowDisposableSetupErr = if ($null -ne $lowDisposableSetupResp) { "HTTP $($lowDisposableSetupResp.StatusCode): $(Get-QaSafeBodySnippet -Body $lowDisposableSetupResp.Body)" } else { 'no response' }
            }
        }
        catch {
            $lowDisposableSetupErr = Protect-QaSecretText -Text $_.Exception.Message
        }

        $null = Invoke-QaSmokeCheck `
            -Id 'S4a' `
            -Scenario $s4Name `
            -Name 'POST /api/v1/Account (low-priv create denied -> 403)' `
            -Method 'POST' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/Account' `
            -ExpectedStatus '403' `
            -Headers $lowHeaders `
            -Body ([ordered]@{ name = $forbiddenAcctName }) `
            -Assert {
                param($r)
                return Test-QaSmokeDeniedResponse `
                    -Response $r `
                    -ExpectedStatus 403 `
                    -ForbiddenPatterns @('"id"\s*:') `
                    -ForbiddenLiterals @($forbiddenAcctName) `
                    -SuccessMessage 'Low-priv Account create denied with 403 (no record id/name leak)'
            }

        $escapedForbiddenName = [System.Uri]::EscapeDataString($forbiddenAcctName)
        $null = Invoke-QaSmokeCheck `
            -Id 'S4a-verify' `
            -Scenario $s4Name `
            -Name "GET /api/v1/Account?name=$forbiddenAcctName (verify denied POST did not persist)" `
            -Method 'GET' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path "/api/v1/Account?where[0][type]=equals&where[0][attribute]=name&where[0][value]=$escapedForbiddenName" `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Assert {
                param($r)
                return Test-QaSmokeEmptySearchResponse -Response $r -TargetLabel $forbiddenAcctName
            }

        $null = Invoke-QaSmokeCheck `
            -Id 'S4b' `
            -Scenario $s4Name `
            -Name 'GET /api/v1/Role (low-priv admin scope denied -> 403)' `
            -Method 'GET' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/Role' `
            -ExpectedStatus '403' `
            -Headers $lowHeaders `
            -Assert {
                param($r)
                return Test-QaSmokeDeniedResponse `
                    -Response $r `
                    -ExpectedStatus 403 `
                    -ForbiddenPatterns @('"list"\s*:', '"total"\s*:') `
                    -ForbiddenLiterals @($roleId) `
                    -SuccessMessage 'Low-priv Role listing denied with 403 (no list/role body leak)'
            }

        if ([string]::IsNullOrWhiteSpace($adminAcctId)) {
            Add-QaCheckRecord -Id 'S4c' -Scenario $s4Name -Name 'GET /api/v1/Account/{adminAcctId} (read=own isolation -> 403)' -Method 'GET' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '403' -Passed $false -Detail 'Skipped: prerequisite S4-setup did not create adminAcctId.'
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S4c' `
                -Scenario $s4Name `
                -Name 'GET /api/v1/Account/{adminAcctId} (read=own isolation -> 403)' `
                -Method 'GET' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$adminAcctId" `
                -ExpectedStatus '403' `
                -Headers $lowHeaders `
                -Assert {
                    param($r)
                    return Test-QaSmokeDeniedResponse `
                        -Response $r `
                        -ExpectedStatus 403 `
                        -ForbiddenPatterns @('"name"\s*:') `
                        -ForbiddenLiterals @($adminAcctId, $adminAcctName) `
                        -SuccessMessage 'Low-priv read of admin-owned Account denied with 403 (no record body leak)'
                }
        }

        if ([string]::IsNullOrWhiteSpace($lowOwnedAcctId)) {
            Add-QaCheckRecord -Id 'S4c-own' -Scenario $s4Name -Name 'GET /api/v1/Account/{lowOwnedAcctId} (read=own positive control -> 200)' -Method 'GET' -Path '/api/v1/Account/{lowOwnedAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: admin setup failed to create low-owned Account ($lowOwnedSetupErr)."
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S4c-own' `
                -Scenario $s4Name `
                -Name 'GET /api/v1/Account/{lowOwnedAcctId} (read=own positive control -> 200)' `
                -Method 'GET' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$lowOwnedAcctId" `
                -ExpectedStatus '200' `
                -Headers $lowHeaders `
                -Assert {
                    param($r)
                    if ($r.StatusCode -ne 200) {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                    }
                    $idVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
                    $nameVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'name')
                    $ok = ($idVal -eq $lowOwnedAcctId) -and ($nameVal -eq $lowOwnedAcctName)
                    return [PSCustomObject]@{
                        Passed = $ok
                        Detail = if ($ok) { "Low-priv read=own succeeded on own Account id=$idVal" } else { "Expected id='$lowOwnedAcctId' name='$lowOwnedAcctName', got id='$idVal' name='$nameVal'" }
                    }
                }
        }

        if ([string]::IsNullOrWhiteSpace($acctId) -or -not $s2dDeleted) {
            Add-QaCheckRecord -Id 'S4d' -Scenario $s4Name -Name 'GET /api/v1/Account/{deletedAcctId} (non-admin post-delete -> 404)' -Method 'GET' -Path '/api/v1/Account/{deletedAcctId}' -ExpectedStatus '404' -Passed $false -Detail 'Skipped: prerequisite S2a/S2d Account was not created and soft-deleted.'
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S4d' `
                -Scenario $s4Name `
                -Name 'GET /api/v1/Account/{deletedAcctId} (non-admin post-delete -> 404)' `
                -Method 'GET' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$acctId" `
                -ExpectedStatus '404' `
                -Headers $lowHeaders `
                -Assert {
                    param($r)
                    return Test-QaSmokeDeniedResponse `
                        -Response $r `
                        -ExpectedStatus 404 `
                        -ForbiddenPatterns @('"name"\s*:') `
                        -ForbiddenLiterals @($acctId, $smokeAcctName) `
                        -SuccessMessage 'Non-admin GET of soft-deleted Account returned 404 (no record body leak)'
                }
        }

        if ([string]::IsNullOrWhiteSpace($adminAcctId)) {
            Add-QaCheckRecord -Id 'S4e' -Scenario $s4Name -Name 'PUT /api/v1/Account/{adminAcctId} (low-priv edit=own entity-level denied -> 403)' -Method 'PUT' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '403' -Passed $false -Detail 'Skipped: prerequisite S4-setup did not create adminAcctId.'
            Add-QaCheckRecord -Id 'S4e-verify' -Scenario $s4Name -Name 'GET /api/v1/Account/{adminAcctId} (verify denied PUT did not mutate DB)' -Method 'GET' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S4-setup did not create adminAcctId.'
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S4e' `
                -Scenario $s4Name `
                -Name 'PUT /api/v1/Account/{adminAcctId} (low-priv edit=own entity-level denied -> 403)' `
                -Method 'PUT' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$adminAcctId" `
                -ExpectedStatus '403' `
                -Headers $lowHeaders `
                -Body ([ordered]@{ name = 'Tampered By Low Priv' }) `
                -Assert {
                    param($r)
                    return Test-QaSmokeDeniedResponse `
                        -Response $r `
                        -ExpectedStatus 403 `
                        -ForbiddenPatterns @('"name"\s*:') `
                        -ForbiddenLiterals @($adminAcctId, $adminAcctName, 'Tampered By Low Priv') `
                        -SuccessMessage 'Low-priv PUT of admin-owned Account denied at entity level (edit=own -> 403, no record body leak)'
                }

            $null = Invoke-QaSmokeCheck `
                -Id 'S4e-verify' `
                -Scenario $s4Name `
                -Name 'GET /api/v1/Account/{adminAcctId} (verify denied PUT did not mutate DB)' `
                -Method 'GET' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$adminAcctId" `
                -ExpectedStatus '200' `
                -Headers $adminHeaders `
                -Assert {
                    param($r)
                    $nameVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'name')
                    $ok = ($r.StatusCode -eq 200) -and ($nameVal -eq $adminAcctName)
                    return [PSCustomObject]@{
                        Passed = $ok
                        Detail = if ($ok) { "Confirmed denied PUT left Account name unchanged ($adminAcctName)" } else { "Expected 200 with name='$adminAcctName', got HTTP $($r.StatusCode) name='$nameVal'" }
                    }
                }
        }

        if ([string]::IsNullOrWhiteSpace($lowOwnedAcctId)) {
            Add-QaCheckRecord -Id 'S4e-own' -Scenario $s4Name -Name 'PUT /api/v1/Account/{lowOwnedAcctId} (edit=own positive control -> 200)' -Method 'PUT' -Path '/api/v1/Account/{lowOwnedAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: admin setup failed to create low-owned Account ($lowOwnedSetupErr)."
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S4e-own' `
                -Scenario $s4Name `
                -Name 'PUT /api/v1/Account/{lowOwnedAcctId} (edit=own positive control -> 200)' `
                -Method 'PUT' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$lowOwnedAcctId" `
                -ExpectedStatus '200' `
                -Headers $lowHeaders `
                -Body ([ordered]@{ description = 'Updated By Low Priv Own' }) `
                -Assert {
                    param($r)
                    if ($r.StatusCode -ne 200) {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                    }
                    $descVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'description')
                    if ($descVal -cne 'Updated By Low Priv Own') {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected description='Updated By Low Priv Own', got '$descVal'" }
                    }
                    $verifyOwnGet = Invoke-QaApiRequest -Method 'GET' -Url "$effectiveBaseUrl/api/v1/Account/$lowOwnedAcctId" -Headers $adminHeaders
                    $persistedDesc = [string](Get-QaJsonProperty -Object $verifyOwnGet.Json -Name 'description')
                    $ok = ($verifyOwnGet.StatusCode -eq 200) -and ($persistedDesc -ceq 'Updated By Low Priv Own')
                    return [PSCustomObject]@{
                        Passed = $ok
                        Detail = if ($ok) { 'Low-priv edit=own succeeded on own Account and persisted via follow-up admin GET' } else { "PUT returned updated description, but follow-up admin GET returned HTTP $($verifyOwnGet.StatusCode) description='$persistedDesc'" }
                    }
                }
        }

        if ([string]::IsNullOrWhiteSpace($adminAcctId)) {
            Add-QaCheckRecord -Id 'S4f' -Scenario $s4Name -Name 'DELETE /api/v1/Account/{adminAcctId} (low-priv delete=own entity-level denied -> 403)' -Method 'DELETE' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '403' -Passed $false -Detail 'Skipped: prerequisite S4-setup did not create adminAcctId.'
            Add-QaCheckRecord -Id 'S4f-verify' -Scenario $s4Name -Name 'GET /api/v1/Account/{adminAcctId} (verify denied DELETE left record active)' -Method 'GET' -Path '/api/v1/Account/{adminAcctId}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S4-setup did not create adminAcctId.'
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S4f' `
                -Scenario $s4Name `
                -Name 'DELETE /api/v1/Account/{adminAcctId} (low-priv delete=own entity-level denied -> 403)' `
                -Method 'DELETE' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$adminAcctId" `
                -ExpectedStatus '403' `
                -Headers $lowHeaders `
                -Assert {
                    param($r)
                    return Test-QaSmokeDeniedResponse `
                        -Response $r `
                        -ExpectedStatus 403 `
                        -ForbiddenPatterns @('"name"\s*:') `
                        -ForbiddenLiterals @($adminAcctId, $adminAcctName) `
                        -SuccessMessage 'Low-priv DELETE of admin-owned Account denied at entity level (delete=own -> 403, no record body leak)'
                }

            $null = Invoke-QaSmokeCheck `
                -Id 'S4f-verify' `
                -Scenario $s4Name `
                -Name 'GET /api/v1/Account/{adminAcctId} (verify denied DELETE left record active)' `
                -Method 'GET' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$adminAcctId" `
                -ExpectedStatus '200' `
                -Headers $adminHeaders `
                -Assert {
                    param($r)
                    $nameVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'name')
                    $delVal = Get-QaJsonProperty -Object $r.Json -Name 'deleted'
                    $ok = ($r.StatusCode -eq 200) -and ($nameVal -eq $adminAcctName) -and ($delVal -ne $true)
                    return [PSCustomObject]@{
                        Passed = $ok
                        Detail = if ($ok) { "Confirmed denied DELETE left Account active in DB ($adminAcctName)" } else { "Expected active 200 Account, got HTTP $($r.StatusCode) name='$nameVal' deleted='$delVal'" }
                    }
                }
        }

        if ([string]::IsNullOrWhiteSpace($lowDisposableAcctId)) {
            Add-QaCheckRecord -Id 'S4f-own' -Scenario $s4Name -Name 'DELETE /api/v1/Account/{lowDisposableAcctId} (delete=own positive control -> 200)' -Method 'DELETE' -Path '/api/v1/Account/{lowDisposableAcctId}' -ExpectedStatus '200' -Passed $false -Detail "Skipped: admin setup failed to create low-disposable Account ($lowDisposableSetupErr)."
        }
        else {
            $s4fOwnResp = Invoke-QaSmokeCheck `
                -Id 'S4f-own' `
                -Scenario $s4Name `
                -Name 'DELETE /api/v1/Account/{lowDisposableAcctId} (delete=own positive control -> 200)' `
                -Method 'DELETE' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Account/$lowDisposableAcctId" `
                -ExpectedStatus '200' `
                -Headers $lowHeaders `
                -Assert {
                    param($r)
                    $bodyTrim = if ($null -ne $r.Body) { $r.Body.Trim() } else { '' }
                    if (($r.StatusCode -ne 200) -or ($bodyTrim -ine 'true')) {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200 with body 'true', got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                    }
                    $verifyDelLow = Invoke-QaApiRequest -Method 'GET' -Url "$effectiveBaseUrl/api/v1/Account/$lowDisposableAcctId" -Headers $lowHeaders
                    $verifyDelAdmin = Invoke-QaApiRequest -Method 'GET' -Url "$effectiveBaseUrl/api/v1/Account/$lowDisposableAcctId" -Headers $adminHeaders
                    $adminDelVal = Get-QaJsonProperty -Object $verifyDelAdmin.Json -Name 'deleted'
                    $adminDeletedOk = ($verifyDelAdmin.StatusCode -eq 200) -and ($adminDelVal -is [bool] -and $adminDelVal)
                    $ok = ($verifyDelLow.StatusCode -eq 404) -and $adminDeletedOk
                    return [PSCustomObject]@{
                        Passed = $ok
                        Detail = if ($ok) { 'Low-priv delete=own succeeded on own Account (HTTP 200, body=true), follow-up low-priv GET returned 404, and admin GET confirmed deleted=true' } else { "DELETE returned 200 true, but persistence check failed: low-priv GET=$($verifyDelLow.StatusCode) (exp 404), admin GET=$($verifyDelAdmin.StatusCode) deleted='$adminDelVal' (exp 200/true)" }
                    }
                }
            if ($checks.Count -gt 0 -and $checks[$checks.Count - 1].id -eq 'S4f-own' -and $checks[$checks.Count - 1].passed) {
                $s4fOwnDeleted = $true
            }
        }

        $null = Invoke-QaSmokeCheck `
            -Id 'S4g' `
            -Scenario $s4Name `
            -Name 'POST /api/v1/Export (low-priv exportPermission=no denied -> 403)' `
            -Method 'POST' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/Export' `
            -ExpectedStatus '403' `
            -Headers $lowHeaders `
            -Body ([ordered]@{
                entityType    = 'Account'
                format        = 'csv'
                attributeList = @('id', 'name')
            }) `
            -Assert {
                param($r)
                return Test-QaSmokeDeniedResponse `
                    -Response $r `
                    -ExpectedStatus 403 `
                    -ForbiddenPatterns @('"id"\s*:') `
                    -SuccessMessage 'Low-priv Export denied with 403 (no attachment id returned)'
            }
    }

    # =========================================================================
    # Scenario 5 — CSV Export Formula Injection Sanitization Over Real HTTP
    # =========================================================================
    $s5Name = 'Scenario 5: CSV Export Formula Injection Sanitization'
    $formulaDescription = " =CMD|' /C calc'!A0"
    $expectedSanitized = "'" + $formulaDescription
    $exportAcctId = ''
    $attachmentId = ''

    $s5aResp = Invoke-QaSmokeCheck `
        -Id 'S5a' `
        -Scenario $s5Name `
        -Name 'POST /api/v1/Account (formula payload in text description)' `
        -Method 'POST' `
        -BaseUrlValue $effectiveBaseUrl `
        -Path '/api/v1/Account' `
        -ExpectedStatus '200' `
        -Headers $adminHeaders `
        -Body ([ordered]@{
            name        = $exportAcctName
            description = $formulaDescription
        }) `
        -Assert {
            param($r)
            if ($r.StatusCode -ne 200) {
                return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
            }
            $idVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
            $descVal = [string](Get-QaJsonProperty -Object $r.Json -Name 'description')
            $ok = (-not [string]::IsNullOrWhiteSpace($idVal)) -and ($descVal -ceq $formulaDescription)
            return [PSCustomObject]@{
                Passed = $ok
                Detail = if ($ok) {
                    "Created export Account id=$idVal with leading-whitespace formula preserved"
                }
                else {
                    "Expected id and unmodified description '$formulaDescription'; got id='$idVal', description='$descVal'"
                }
            }
        }

    if ($null -ne $s5aResp -and $s5aResp.StatusCode -eq 200 -and $null -ne $s5aResp.Json) {
        $exportAcctId = [string](Get-QaJsonProperty -Object $s5aResp.Json -Name 'id')
        $createdExportAcctId = $exportAcctId
    }

    if ([string]::IsNullOrWhiteSpace($exportAcctId)) {
        Add-QaCheckRecord -Id 'S5b' -Scenario $s5Name -Name 'POST /api/v1/Export (CSV export)' -Method 'POST' -Path '/api/v1/Export' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S5a did not create export Account.'
        Add-QaCheckRecord -Id 'S5c' -Scenario $s5Name -Name 'GET /api/v1/Attachment/file/{attachmentId} (verify CSV sanitization)' -Method 'GET' -Path '/api/v1/Attachment/file/{attachmentId}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S5a did not create export Account.'
        Add-QaCheckRecord -Id 'S5d' -Scenario $s5Name -Name 'GET /api/v1/Attachment/file/{attachmentId} (low-priv cross-user download denied -> 403)' -Method 'GET' -Path '/api/v1/Attachment/file/{attachmentId}' -ExpectedStatus '403' -Passed $false -Detail 'Skipped: prerequisite S5a did not create export Account.'
    }
    else {
        $s5bResp = Invoke-QaSmokeCheck `
            -Id 'S5b' `
            -Scenario $s5Name `
            -Name 'POST /api/v1/Export (Account CSV export)' `
            -Method 'POST' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/Export' `
            -ExpectedStatus '200' `
            -Headers $adminHeaders `
            -Body ([ordered]@{
                entityType    = 'Account'
                format        = 'csv'
                ids           = @($exportAcctId)
                attributeList = @('id', 'name', 'description')
            }) `
            -Assert {
                param($r)
                if ($r.StatusCode -ne 200) {
                    return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode): $(Get-QaSafeBodySnippet -Body $r.Body)" }
                }
                $attId = [string](Get-QaJsonProperty -Object $r.Json -Name 'id')
                $ok = -not [string]::IsNullOrWhiteSpace($attId)
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) { "Export completed synchronously; attachmentId=$attId" } else { "Export JSON missing 'id': $(Get-QaSafeBodySnippet -Body $r.Body)" }
                }
            }

        if ($null -ne $s5bResp -and $s5bResp.StatusCode -eq 200 -and $null -ne $s5bResp.Json) {
            $attachmentId = [string](Get-QaJsonProperty -Object $s5bResp.Json -Name 'id')
            $createdAttachmentId = $attachmentId
        }

        if ([string]::IsNullOrWhiteSpace($attachmentId)) {
            Add-QaCheckRecord -Id 'S5c' -Scenario $s5Name -Name 'GET /api/v1/Attachment/file/{attachmentId} (verify CSV sanitization)' -Method 'GET' -Path '/api/v1/Attachment/file/{attachmentId}' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S5b did not return attachmentId.'
            Add-QaCheckRecord -Id 'S5d' -Scenario $s5Name -Name 'GET /api/v1/Attachment/file/{attachmentId} (low-priv cross-user download denied -> 403)' -Method 'GET' -Path '/api/v1/Attachment/file/{attachmentId}' -ExpectedStatus '403' -Passed $false -Detail 'Skipped: prerequisite S5b did not return attachmentId.'
        }
        else {
            $null = Invoke-QaSmokeCheck `
                -Id 'S5c' `
                -Scenario $s5Name `
                -Name 'GET /api/v1/Attachment/file/{id} (CSV formula sanitized)' `
                -Method 'GET' `
                -BaseUrlValue $effectiveBaseUrl `
                -Path "/api/v1/Attachment/file/$attachmentId" `
                -ExpectedStatus '200' `
                -Headers $adminHeaders `
                -Assert {
                    param($r)
                    if ($r.StatusCode -ne 200) {
                        return [PSCustomObject]@{ Passed = $false; Detail = "Expected 200, got $($r.StatusCode)" }
                    }
                    $ctOk = ($r.ContentType -match '(?i)text/csv')
                    $hasSanitized = ($null -ne $r.Body) -and $r.Body.Contains($expectedSanitized)
                    $hasName = ($null -ne $r.Body) -and $r.Body.Contains($exportAcctName)
                    $csvCellOk = $false
                    if (-not [string]::IsNullOrWhiteSpace($r.Body)) {
                        try {
                            $csvBody = $r.Body.TrimStart([char]0xFEFF)
                            $csvLines = @($csvBody -split "`r?`n" | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
                            $csvDelimiter = ','
                            if ($csvLines.Count -ge 1) {
                                $hdrLine = $csvLines[0].Trim()
                                if ($hdrLine -match '^"?id"?;"?name"?;"?description"?$') {
                                    $csvDelimiter = ';'
                                }
                                elseif ($hdrLine -match "^`"?id`"?`t`"?name`"?`t`"?description`"?$") {
                                    $csvDelimiter = "`t"
                                }
                            }
                            $csvRows = @($csvLines | ConvertFrom-Csv -Delimiter $csvDelimiter)
                            if ($csvRows.Count -eq 1) {
                                $row = $csvRows[0]
                                $csvCellOk = ([string](Get-QaJsonProperty -Object $row -Name 'id') -eq $exportAcctId) -and
                                    ([string](Get-QaJsonProperty -Object $row -Name 'name') -eq $exportAcctName) -and
                                    ([string](Get-QaJsonProperty -Object $row -Name 'description') -ceq $expectedSanitized)
                            }
                        }
                        catch {
                            $csvCellOk = $false
                        }
                    }

                    $ok = $ctOk -and $hasSanitized -and $hasName -and $csvCellOk
                    return [PSCustomObject]@{
                        Passed = $ok
                        Detail = if ($ok) {
                            "Content-Type='$($r.ContentType)'; CSV cell sanitized with leading single quote"
                        }
                        else {
                            "Content-Type='$($r.ContentType)' (ok=$ctOk), hasSanitized=$hasSanitized, hasName=$hasName, csvCellOk=$csvCellOk, body=$(Get-QaSafeBodySnippet -Body $r.Body)"
                        }
                    }
                }

            if ($null -eq $lowHeaders) {
                Add-QaCheckRecord -Id 'S5d' -Scenario $s5Name -Name 'GET /api/v1/Attachment/file/{attachmentId} (low-priv cross-user download denied -> 403)' -Method 'GET' -Path "/api/v1/Attachment/file/$attachmentId" -ExpectedStatus '403' -Passed $false -Detail "Skipped: prerequisite $lowUserName user not created."
            }
            else {
                $null = Invoke-QaSmokeCheck `
                    -Id 'S5d' `
                    -Scenario $s5Name `
                    -Name 'GET /api/v1/Attachment/file/{id} (low-priv cross-user export attachment denied -> 403)' `
                    -Method 'GET' `
                    -BaseUrlValue $effectiveBaseUrl `
                    -Path "/api/v1/Attachment/file/$attachmentId" `
                    -ExpectedStatus '403' `
                    -Headers $lowHeaders `
                    -Assert {
                        param($r)
                        return Test-QaSmokeDeniedResponse `
                            -Response $r `
                            -ExpectedStatus 403 `
                            -ForbiddenLiterals @($exportAcctName, $formulaDescription, $expectedSanitized) `
                            -SuccessMessage 'Low-priv download of admin export Attachment denied with 403 (no CSV payload leak)'
                    }
            }
        }
    }

    # In -BaseUrl mode, clean up smoke entities BEFORE Scenario 6 destroys $adminToken so cleanup reuses
    # the active stateless token (works even when Authorization: Basic is stripped, mints zero extra tokens,
    # and keeps repeat -BaseUrl runs idempotent even if an earlier check failed).
    if (-not $isSelfHosted) {
        Invoke-QaExternalCleanup -Headers $adminHeaders
    }

    # =========================================================================
    # Scenario 6 — Auth Token Destroy & Revocation Verification
    # =========================================================================
    $s6Name = 'Scenario 6: Auth Token Destroy & Revocation'

    if ([string]::IsNullOrWhiteSpace($adminToken)) {
        Add-QaCheckRecord -Id 'S6a' -Scenario $s6Name -Name 'POST /api/v1/App/destroyAuthToken' -Method 'POST' -Path '/api/v1/App/destroyAuthToken' -ExpectedStatus '200' -Passed $false -Detail 'Skipped: prerequisite S1c did not capture adminToken.'
        Add-QaCheckRecord -Id 'S6b' -Scenario $s6Name -Name 'GET /api/v1/App/user (revoked token -> 401)' -Method 'GET' -Path '/api/v1/App/user' -ExpectedStatus '401' -Passed $false -Detail 'Skipped: prerequisite S1c did not capture adminToken.'
    }
    else {
        $tokenBasic = ConvertTo-QaBasicToken -UserName $AdminUser -Secret $adminToken
        $tokenHeaders = @{
            'Authorization'               = "Basic $tokenBasic"
            'Espo-Authorization'          = $tokenBasic
            'Espo-Authorization-By-Token' = 'true'
        }

        $null = Invoke-QaSmokeCheck `
            -Id 'S6a' `
            -Scenario $s6Name `
            -Name 'POST /api/v1/App/destroyAuthToken' `
            -Method 'POST' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/App/destroyAuthToken' `
            -ExpectedStatus '200' `
            -Headers $tokenHeaders `
            -Body ([ordered]@{ token = $adminToken }) `
            -Assert {
                param($r)
                $bodyTrim = if ($null -ne $r.Body) { $r.Body.Trim() } else { '' }
                $ok = ($r.StatusCode -eq 200) -and ($bodyTrim -ieq 'true')
                return [PSCustomObject]@{
                    Passed = $ok
                    Detail = if ($ok) {
                        'Auth token destroyed (HTTP 200, body=true)'
                    }
                    else {
                        "Expected HTTP 200 with body 'true', got HTTP $($r.StatusCode) body='$(Get-QaSafeBodySnippet -Body $r.Body)'"
                    }
                }
            }

        $null = Invoke-QaSmokeCheck `
            -Id 'S6b' `
            -Scenario $s6Name `
            -Name 'GET /api/v1/App/user (revoked token rejected -> 401)' `
            -Method 'GET' `
            -BaseUrlValue $effectiveBaseUrl `
            -Path '/api/v1/App/user' `
            -ExpectedStatus '401' `
            -Headers $tokenHeaders `
            -Assert {
                param($r)
                return Test-QaSmokeDeniedResponse `
                    -Response $r `
                    -ExpectedStatus 401 `
                    -ForbiddenPatterns @('"userName"\s*:', '"token"\s*:', '"acl"\s*:') `
                    -SuccessMessage 'Destroyed auth token rejected with 401 (no user/token body leak)'
            }
    }

    $failedChecksNow = @($checks | Where-Object { -not $_.passed })
    if ($failedChecksNow.Count -gt 0) {
        $overallFailed = $true
        $failedIds = (@($failedChecksNow | ForEach-Object { $_.id }) -join ', ')
        $failureReason = "$($failedChecksNow.Count) HTTP smoke check(s) failed: $failedIds"
    }
}
catch {
    $overallFailed = $true
    if ([string]::IsNullOrWhiteSpace($failureReason)) {
        $failureReason = Protect-QaSecretText -Text $_.Exception.Message
    }
    Write-QaSmokeLog "HTTP smoke suite error: $failureReason" 'Red'
}
finally {
    # 0. In -BaseUrl mode, ensure external test records are cleaned up even if an unhandled exception aborted before S6.
    if (-not $isSelfHosted -and -not $externalCleanupDone) {
        Invoke-QaExternalCleanup -Headers $adminHeaders
    }

    # 1. Always stop temporary PHP built-in server first so log files and smoke dir handles are released.
    if ($null -ne $phpServerProc -or $null -ne $phpServerPid) {
        try {
            $stoppedSrv = Stop-QaPhpServer -Process $phpServerProc -CachedPid $phpServerPid -WaitTimeoutMs 5000
            if ($stoppedSrv) {
                Write-QaSmokeLog "Stopped temporary PHP smoke server (PID=$phpServerPid)." 'DarkGray'
            }
        }
        catch {
            # Best-effort termination.
        }
        finally {
            $phpServerProc = $null
            $phpServerPid = $null
        }
    }

    # 2. On ANY failure in self-hosted mode, save logs & diagnostics BEFORE stopping MariaDB or tearing down.
    if ($overallFailed -and $isSelfHosted) {
        try {
            $extraFiles = [System.Collections.Generic.List[string]]::new()
            foreach ($logCandidate in @($srvStdout, $srvStderr)) {
                if (-not [string]::IsNullOrWhiteSpace($logCandidate) -and (Test-Path -LiteralPath $logCandidate -PathType Leaf)) {
                    $extraFiles.Add($logCandidate)
                }
            }

            $mariaErrLogPath = ''
            if ($null -ne $mariaDbHandle -and -not [string]::IsNullOrWhiteSpace([string]$mariaDbHandle.ErrorLog)) {
                $mariaErrLogPath = [string]$mariaDbHandle.ErrorLog
            }
            elseif ($mariaDbAttempted) {
                $fallbackMariaErr = Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$DbPort-error.log"
                if (Test-Path -LiteralPath $fallbackMariaErr -PathType Leaf) {
                    $mariaErrLogPath = $fallbackMariaErr
                }
                foreach ($mariaDiag in @(
                    (Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$DbPort-stderr.log"),
                    (Join-Path $defaults.TmpRoot "espocrm-qa-mariadb-$DbPort-init.log")
                )) {
                    if (Test-Path -LiteralPath $mariaDiag -PathType Leaf) {
                        $diagItem = Get-Item -LiteralPath $mariaDiag -ErrorAction SilentlyContinue
                        if ($null -ne $diagItem -and $diagItem.LastWriteTime -ge $startedAt.AddSeconds(-2)) {
                            $extraFiles.Add($mariaDiag)
                        }
                    }
                }
            }

            $artifactDir = Save-QaFailureArtifacts `
                -RepoRoot $repoRoot `
                -RunId "http-smoke-$runId" `
                -ConsoleLogPath $consoleLogPath `
                -MariaDbErrorLog $mariaErrLogPath `
                -InstallSmokeDir $(if ($smokeDirCreated) { $smokeDir } else { '' }) `
                -Toolchain $toolchain `
                -DbHost $effectiveDbHost `
                -DbPort $DbPort `
                -DbUser $DbUser `
                -DbPassword $DbPassword `
                -DumpDatabases $(if ($dbReady) { @($InstallDbName) } else { @() }) `
                -ExtraFiles @($extraFiles) `
                -Metadata @{
                    mode          = 'self-hosted'
                    baseUrl       = $effectiveBaseUrl
                    httpPort      = $HttpPort
                    dbHost        = $effectiveDbHost
                    dbPort        = $DbPort
                    installDbName = $InstallDbName
                    useExistingDb = [bool]$UseExistingDb
                    skipBuild     = [bool]$SkipBuild
                    failureReason = $failureReason
                }
            Write-QaSmokeLog "Failure artifacts preserved at: $artifactDir" 'Yellow'
        }
        catch {
            Write-Host "[WARN] Could not save all failure artifacts: $(Protect-QaSecretText -Text $_.Exception.Message)" -ForegroundColor Yellow
        }
    }

    # 3. Always stop managed isolated QA MariaDB.
    if ($null -ne $mariaDbHandle) {
        $stoppedDbPid = $null
        try {
            if ($mariaDbHandle.PSObject.Properties['Pid']) {
                $stoppedDbPid = $mariaDbHandle.Pid
            }
            Stop-QaMariaDb -Handle $mariaDbHandle
            Write-QaSmokeLog "Stopped isolated QA MariaDB (PID=$stoppedDbPid)." 'DarkGray'
        }
        catch {
            Write-Host "[WARN] Error stopping isolated QA MariaDB (PID=$stoppedDbPid): $(Protect-QaSecretText -Text $_.Exception.Message)" -ForegroundColor Yellow
        }
        finally {
            try {
                if ($mariaDbHandle.PSObject.Properties['Process'] -and $null -ne $mariaDbHandle.Process) {
                    $mariaDbHandle.Process.Dispose()
                }
            }
            catch {}
            $mariaDbHandle = $null
        }
    }

    # 4. Remove temporary smoke directory unless the run failed (preserve failed instance for debugging).
    if ($isSelfHosted -and $smokeDirCreated) {
        if (-not $overallFailed) {
            if (Test-Path -LiteralPath $smokeDir) {
                try {
                    Remove-QaDirectorySafe -Path $smokeDir
                    Write-QaSmokeLog "Removed temporary smoke directory: $smokeDir" 'DarkGray'
                }
                catch {
                    Write-Host "[WARN] Could not remove smoke directory '$smokeDir': $(Protect-QaSecretText -Text $_.Exception.Message)" -ForegroundColor Yellow
                }
            }
        }
        elseif (Test-Path -LiteralPath $smokeDir) {
            Write-QaSmokeLog "Preserved failed smoke directory for inspection: $smokeDir" 'Yellow'
        }
    }

    if ($isSelfHosted -and (Get-Variable -Name 'phpSrvTmpDir' -ErrorAction SilentlyContinue) -and -not [string]::IsNullOrWhiteSpace($phpSrvTmpDir) -and (Test-Path -LiteralPath $phpSrvTmpDir)) {
        try { Remove-QaDirectorySafe -Path $phpSrvTmpDir } catch { }
    }
    if ($isSelfHosted -and (Get-Variable -Name 'installTmpDir' -ErrorAction SilentlyContinue) -and -not [string]::IsNullOrWhiteSpace($installTmpDir) -and (Test-Path -LiteralPath $installTmpDir)) {
        try { Remove-QaDirectorySafe -Path $installTmpDir } catch { }
    }

    # 5. Always restore process environment variables.
    foreach ($envKey in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($envKey, $savedEnv[$envKey], 'Process')
    }
}

$totalStopwatch.Stop()
$finishedAt = Get-Date
$totalElapsedMs = [int][Math]::Round($totalStopwatch.Elapsed.TotalMilliseconds)

if (-not $isSelfHosted -and $script:externalCleanupFailures.Count -gt 0) {
    $hasCleanupCheck = (@($checks | Where-Object { $_.id -eq 'S-cleanup' }).Count -gt 0)
    if (-not $hasCleanupCheck) {
        Add-QaCheckRecord `
            -Id 'S-cleanup' `
            -Scenario 'External Fixture Cleanup' `
            -Name 'Cleanup external smoke fixtures' `
            -Method 'DELETE' `
            -Path '/api/v1/*' `
            -ExpectedStatus '200/204/404' `
            -Passed $false `
            -Detail ($script:externalCleanupFailures -join '; ')
    }
    $overallFailed = $true
    if ([string]::IsNullOrWhiteSpace($failureReason)) {
        $failureReason = "External smoke fixture cleanup failed ($($script:externalCleanupFailures.Count) error(s)): $($script:externalCleanupFailures -join '; ')"
    }
    elseif (-not $failureReason.Contains('S-cleanup')) {
        $failureReason = "$failureReason; S-cleanup failed ($($script:externalCleanupFailures.Count) error(s))"
    }
}

$totalCount = $checks.Count
$passedCount = @($checks | Where-Object { $_.passed }).Count
$failedCount = @($checks | Where-Object { -not $_.passed }).Count

if ($totalCount -eq 0 -and -not $overallFailed) {
    $overallFailed = $true
    $failureReason = 'No HTTP smoke checks executed.'
}

$overallStatus = if (-not $overallFailed -and $failedCount -eq 0 -and $totalCount -gt 0) { 'PASS' } else { 'FAIL' }

Write-Host ''
Write-Host ("=== EspoCRM HTTP Smoke Summary ({0} | {1}/{2} passed | {3} ms) ===" -f $overallStatus, $passedCount, $totalCount, $totalElapsedMs) -ForegroundColor $(if ($overallStatus -eq 'PASS') { 'Green' } else { 'Red' })
foreach ($chk in $checks) {
    $chkTag = if ($chk.passed) { '[PASS]' } else { '[FAIL]' }
    $chkColor = if ($chk.passed) { 'Green' } else { 'Red' }
    $chkStatus = if ($chk.statusCode -gt 0) { "HTTP $($chk.statusCode)" } else { 'HTTP ERR' }
    Write-Host ("  {0} {1,-9} | {2,-8} (exp {3,-3}) | {4,5} ms | {5}" -f $chkTag, $chk.id, $chkStatus, $chk.expectedStatus, $chk.elapsedMs, $chk.name) -ForegroundColor $chkColor
    if (-not $chk.passed -and -not [string]::IsNullOrWhiteSpace($chk.detail)) {
        Write-Host ("         -> {0}" -f $chk.detail) -ForegroundColor Red
    }
}
if ($overallStatus -eq 'FAIL' -and -not [string]::IsNullOrWhiteSpace($failureReason)) {
    Write-Host "Failure reason: $failureReason" -ForegroundColor Red
}

if (-not [string]::IsNullOrWhiteSpace($resolvedOutputJson)) {
    $outParent = Split-Path -Parent $resolvedOutputJson
    if (-not [string]::IsNullOrWhiteSpace($outParent)) {
        New-Item -ItemType Directory -Path $outParent -Force | Out-Null
    }

    $reportPayload = [ordered]@{
        status          = $overallStatus
        mode            = if ($isSelfHosted) { 'self-hosted' } else { 'external-base-url' }
        baseUrl         = $effectiveBaseUrl
        startedAt       = $startedAt.ToString('o')
        finishedAt      = $finishedAt.ToString('o')
        elapsedMs       = $totalElapsedMs
        summary         = [ordered]@{
            total  = $totalCount
            passed = $passedCount
            failed = $failedCount
        }
        lifecycle       = [ordered]@{
            espoVersion      = $espoVersion
            installElapsedMs = $installElapsedMs
            dbHost           = if ($isSelfHosted) { $effectiveDbHost } else { '' }
            dbPort           = if ($isSelfHosted) { $DbPort } else { 0 }
            installDbName    = if ($isSelfHosted) { $InstallDbName } else { '' }
            httpPort         = if ($isSelfHosted) { $HttpPort } else { 0 }
            useExistingDb    = [bool]$UseExistingDb
            skipBuild        = [bool]$SkipBuild
            artifactDir      = $artifactDir
        }
        failureReason   = $failureReason
        cleanupFailures = @($script:externalCleanupFailures)
        checks          = @($checks)
    }

    $jsonText = $reportPayload | ConvertTo-Json -Depth 8
    [System.IO.File]::WriteAllText($resolvedOutputJson, ($jsonText + "`n"), [System.Text.UTF8Encoding]::new($false))
    Write-Host "Wrote JSON smoke report: $resolvedOutputJson" -ForegroundColor DarkGray
}

if ($overallStatus -eq 'PASS') {
    exit 0
}

exit 1
