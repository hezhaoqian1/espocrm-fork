#Requires -Version 7.3
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$FixCommit,
    [Parameter(Mandatory = $true)][string]$TestPath,
    [string]$Filter = '',
    [ValidateRange(1, 20)][int]$RepeatFixed = 3,
    [switch]$AllowUnfixedError,
    [string]$ExpectedErrorPattern = '',
    [string]$OutputJson = '',
    [string]$ReportPath = '',
    [switch]$UseExistingDb,
    [string]$DbHost = '127.0.0.1',
    [ValidateRange(1, 65535)][int]$DbPort = 3307,
    [string]$DbUser = 'root',
    [string]$DbPassword = '',
    [string]$TestDbName = 'espocrm_qa_test',
    [string]$PhpBin = '',
    [string]$ComposerBin = '',
    [string]$MariaDbBinDir = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ($TestDbName -cnotmatch '\A[A-Za-z0-9_]+\z') {
    throw "Invalid -TestDbName '$TestDbName': only [A-Za-z0-9_] characters are allowed."
}

if ($AllowUnfixedError) {
    if ([string]::IsNullOrWhiteSpace($ExpectedErrorPattern)) {
        throw '-AllowUnfixedError requires a non-empty -ExpectedErrorPattern regex matching the expected unfixed exception/message.'
    }
    try {
        [void][regex]::new($ExpectedErrorPattern)
    }
    catch {
        throw "Invalid -ExpectedErrorPattern regex '$ExpectedErrorPattern': $($_.Exception.Message)"
    }
}
elseif (-not [string]::IsNullOrEmpty($ExpectedErrorPattern)) {
    throw '-ExpectedErrorPattern cannot be used without -AllowUnfixedError.'
}

. (Join-Path $PSScriptRoot 'common.ps1')

$DbHost = Resolve-QaManagedDbHost -DbHost $DbHost -UseExistingDb:$UseExistingDb

$repoRoot = Get-QaRepoRoot
$defaults = Get-QaDefaults -DbPort $DbPort
$runId = "$(Get-Date -Format 'yyyyMMdd-HHmmss')-p$PID-$([Guid]::NewGuid().ToString('N').Substring(0, 6))"

function Invoke-GitCapture {
    param([string[]]$GitArgs)
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $out = & git -C $repoRoot @GitArgs 2>&1
        $code = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    if ($code -ne 0) {
        throw "git $($GitArgs -join ' ') failed (exit $code): $((@($out) | Out-String).Trim())"
    }
    return @($out | ForEach-Object { $_.ToString() })
}

function Export-GitBlobToFile {
    param(
        [string]$GitSpec,
        [string]$DestinationPath,
        [string]$PackageRoot = ''
    )

    $normPkgRoot = ''
    if (-not [string]::IsNullOrWhiteSpace($PackageRoot)) {
        $normPkgRoot = [System.IO.Path]::GetFullPath($PackageRoot).TrimEnd('\', '/')
        $normDest = [System.IO.Path]::GetFullPath($DestinationPath).TrimEnd('\', '/')
        if (-not $normDest.StartsWith($normPkgRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
            throw "Refusing to export git blob outside PackageRoot: destination '$DestinationPath' is outside '$PackageRoot'."
        }
    }
    if (Test-Path -LiteralPath $DestinationPath -PathType Container) {
        Remove-QaDirectorySafe -Path $DestinationPath
    }
    $parent = Split-Path -Parent $DestinationPath
    if (-not [string]::IsNullOrWhiteSpace($parent)) {
        $cursor = [System.IO.Path]::GetFullPath($parent).TrimEnd('\', '/')
        while (-not [string]::IsNullOrWhiteSpace($cursor)) {
            if (-not [string]::IsNullOrWhiteSpace($normPkgRoot)) {
                if (
                    [string]::Equals($cursor, $normPkgRoot, [System.StringComparison]::OrdinalIgnoreCase) -or
                    (-not $cursor.StartsWith($normPkgRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase))
                ) {
                    break
                }
            }
            if (Test-Path -LiteralPath $cursor -PathType Container) {
                break
            }
            if (Test-Path -LiteralPath $cursor -PathType Leaf) {
                try {
                    $cAttrs = [System.IO.File]::GetAttributes($cursor)
                    if (($cAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                        [System.IO.File]::SetAttributes($cursor, [System.IO.FileAttributes]::Normal)
                    }
                }
                catch {}
                Remove-Item -LiteralPath $cursor -Force -ErrorAction Stop
                break
            }
            $nextCursor = Split-Path -Parent $cursor
            if ($nextCursor -eq $cursor) { break }
            $cursor = $nextCursor
        }
        New-Item -ItemType Directory -Path $parent -Force | Out-Null
    }

    if (Test-Path -LiteralPath $DestinationPath -PathType Leaf) {
        try {
            $existingAttrs = [System.IO.File]::GetAttributes($DestinationPath)
            if (($existingAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                [System.IO.File]::SetAttributes($DestinationPath, [System.IO.FileAttributes]::Normal)
            }
        }
        catch {
            # Best effort before File::Create; File::Create will surface any real permission failure.
        }
    }

    $psi = [System.Diagnostics.ProcessStartInfo]::new()
    $psi.FileName = 'git'
    $psi.ArgumentList.Add('-C')
    $psi.ArgumentList.Add($repoRoot)
    $psi.ArgumentList.Add('show')
    $psi.ArgumentList.Add($GitSpec)
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true

    $proc = [System.Diagnostics.Process]::Start($psi)
    try {
        $stderrTask = $proc.StandardError.ReadToEndAsync()
        $fs = [System.IO.File]::Create($DestinationPath)
        try {
            $proc.StandardOutput.BaseStream.CopyTo($fs)
        }
        finally {
            $fs.Dispose()
        }
        $proc.WaitForExit()
        $stderr = $stderrTask.GetAwaiter().GetResult()
        if ($proc.ExitCode -ne 0) {
            Remove-Item -LiteralPath $DestinationPath -Force -ErrorAction SilentlyContinue
            throw "git show '$GitSpec' failed (exit $($proc.ExitCode)): $($stderr.Trim())"
        }
    }
    finally {
        $proc.Dispose()
    }
}

function Get-QaReproTouchedEntries {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$FullSha
    )

    $overlayPathspecs = @(Get-QaOverlayPathspecs)
    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $diffRaw = @(& git -C $RepoRoot -c core.quotepath=false diff --name-status --no-renames "${FullSha}~1" $FullSha -- @overlayPathspecs 2>&1)
        $code = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }
    if ($code -ne 0) {
        throw "git diff --name-status failed (exit $code): $((@($diffRaw) | Out-String).Trim())"
    }

    $entries = [System.Collections.Generic.List[object]]::new()
    foreach ($item in $diffRaw) {
        $dl = $item.ToString()
        if ([string]::IsNullOrWhiteSpace($dl)) { continue }
        $cols = $dl -split "`t", 2
        if ($cols.Count -ne 2) { continue }
        $entries.Add([PSCustomObject]@{
            Status = $cols[0].Trim()
            Path   = $cols[1].Trim().Replace('\', '/')
        })
    }
    return @($entries)
}

function Sync-QaReproOverlayDir {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$TargetDir,
        [Parameter(Mandatory = $true)][string]$RefSha,
        [string]$EspoVersion = ''
    )

    $dirtyInfo = Get-QaDirtyOverlayPaths -RepoRoot $RepoRoot
    if (-not $dirtyInfo.HasDirty) {
        return [PSCustomObject]@{
            HasDirty      = $false
            DirtyPaths    = @()
            RestoredPaths = @()
            RemovedPaths  = @()
        }
    }

    $restored = [System.Collections.Generic.List[string]]::new()
    $removed = [System.Collections.Generic.List[string]]::new()
    $blobPaths = [System.Collections.Generic.List[string]]::new()
    $nonBlobPaths = [System.Collections.Generic.List[string]]::new()

    foreach ($relPath in @($dirtyInfo.Paths)) {
        if ([string]::IsNullOrWhiteSpace($relPath)) { continue }

        $prevNativePref = $PSNativeCommandUseErrorActionPreference
        try {
            $PSNativeCommandUseErrorActionPreference = $false
            $objTypeOut = & git -C $RepoRoot cat-file -t "${RefSha}:${relPath}" 2>$null
            $objType = if ($LASTEXITCODE -eq 0 -and $null -ne $objTypeOut) { (@($objTypeOut) -join '').Trim() } else { '' }
            $isBlobInRef = ($LASTEXITCODE -eq 0 -and $objType -ceq 'blob')
        }
        finally {
            $PSNativeCommandUseErrorActionPreference = $prevNativePref
        }

        if ($isBlobInRef) {
            $blobPaths.Add($relPath)
        }
        else {
            $nonBlobPaths.Add($relPath)
        }
    }

    # Entry-level TargetDir confinement check before any deletion or write in Pass 1 / Pass 2
    $normTargetRoot = [System.IO.Path]::GetFullPath($TargetDir).TrimEnd('\', '/')
    foreach ($checkRel in (@($nonBlobPaths) + @($blobPaths))) {
        $candDest = Join-Path $TargetDir ($checkRel.Replace('/', '\'))
        $normCand = [System.IO.Path]::GetFullPath($candDest).TrimEnd('\', '/')
        if (-not $normCand.StartsWith($normTargetRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
            throw "Refusing to sync overlay path outside TargetDir '$TargetDir': $checkRel"
        }
    }

    # Pass 1: Remove all non-blob dirty entries (incl. untracked files or dirty files colliding with HEAD tree dirs)
    foreach ($relPath in $nonBlobPaths) {
        $destFile = Join-Path $TargetDir ($relPath.Replace('/', '\'))
        if (Remove-QaOverlayFileAndPruneEmptyParents -PackageDir $TargetDir -FilePath $destFile) {
            $removed.Add($relPath)
        }
    }

    # Pass 2: Restore all HEAD blobs (clearing any obstructing container at dest or obstructing leaf file along parent segments first)
    foreach ($relPath in $blobPaths) {
        $destFile = Join-Path $TargetDir ($relPath.Replace('/', '\'))
        $normDest = [System.IO.Path]::GetFullPath($destFile).TrimEnd('\', '/')
        if (-not $normDest.StartsWith($normTargetRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
            throw "Refusing to sync overlay path outside TargetDir '$TargetDir': $relPath"
        }
        if (Test-Path -LiteralPath $destFile -PathType Container) {
            Remove-QaDirectorySafe -Path $destFile
        }
        $parent = Split-Path -Parent $destFile
        if (-not [string]::IsNullOrWhiteSpace($parent)) {
            $cursor = [System.IO.Path]::GetFullPath($parent).TrimEnd('\', '/')
            while (
                -not [string]::IsNullOrWhiteSpace($cursor) -and
                -not [string]::Equals($cursor.TrimEnd('\', '/'), $normTargetRoot, [System.StringComparison]::OrdinalIgnoreCase) -and
                $cursor.StartsWith($normTargetRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)
            ) {
                if (Test-Path -LiteralPath $cursor -PathType Container) {
                    break
                }
                if (Test-Path -LiteralPath $cursor -PathType Leaf) {
                    try {
                        $cAttrs = [System.IO.File]::GetAttributes($cursor)
                        if (($cAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                            [System.IO.File]::SetAttributes($cursor, [System.IO.FileAttributes]::Normal)
                        }
                    }
                    catch {}
                    Remove-Item -LiteralPath $cursor -Force -ErrorAction Stop
                    break
                }
                $cursor = Split-Path -Parent $cursor
            }
            New-Item -ItemType Directory -Path $parent -Force | Out-Null
        }

        if (Test-Path -LiteralPath $destFile -PathType Leaf) {
            try {
                $existingAttrs = [System.IO.File]::GetAttributes($destFile)
                if (($existingAttrs -band ([System.IO.FileAttributes]::ReadOnly -bor [System.IO.FileAttributes]::Hidden -bor [System.IO.FileAttributes]::System)) -ne 0) {
                    [System.IO.File]::SetAttributes($destFile, [System.IO.FileAttributes]::Normal)
                }
            }
            catch {
                # Best effort before File::Create; File::Create will surface any real permission failure.
            }
        }

        $psi = [System.Diagnostics.ProcessStartInfo]::new()
        $psi.FileName = 'git'
        $psi.ArgumentList.Add('-C')
        $psi.ArgumentList.Add($RepoRoot)
        $psi.ArgumentList.Add('show')
        $psi.ArgumentList.Add("${RefSha}:${relPath}")
        $psi.UseShellExecute = $false
        $psi.RedirectStandardOutput = $true
        $psi.RedirectStandardError = $true
        $psi.CreateNoWindow = $true

        $proc = [System.Diagnostics.Process]::Start($psi)
        try {
            $stderrTask = $proc.StandardError.ReadToEndAsync()
            $fs = [System.IO.File]::Create($destFile)
            try {
                $proc.StandardOutput.BaseStream.CopyTo($fs)
            }
            finally {
                $fs.Dispose()
            }
            $proc.WaitForExit()
            $stderr = $stderrTask.GetAwaiter().GetResult()
            if ($proc.ExitCode -ne 0) {
                Remove-Item -LiteralPath $destFile -Force -ErrorAction SilentlyContinue
                throw "git show '${RefSha}:${relPath}' failed (exit $($proc.ExitCode)): $($stderr.Trim())"
            }
        }
        finally {
            $proc.Dispose()
        }

        Format-QaOverlayExportedFile -RelativePath $relPath -DestinationPath $destFile -EspoVersion $EspoVersion
        $restored.Add($relPath)
    }

    Write-QaOverlayBuildMeta -PackageDir $TargetDir -RefSha $RefSha -Reason 'verify-repro-scrub'

    return [PSCustomObject]@{
        HasDirty      = $true
        DirtyPaths    = @($dirtyInfo.Paths)
        RestoredPaths = @($restored)
        RemovedPaths  = @($removed)
    }
}

function Test-QaFixedRunsDeterministic {
    param(
        [Parameter(Mandatory = $true)][AllowNull()][AllowEmptyCollection()][object[]]$FixedRuns
    )

    if ($null -eq $FixedRuns -or $FixedRuns.Count -eq 0) {
        return $false
    }
    $strictStructuredTestIdPat = '\A(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^\r\n]*"))?\z'
    $isStrictInt = {
        param($val)
        return ($null -ne $val) -and (($val -is [int]) -or ($val -is [long]))
    }
    $isRunShapeValid = {
        param($runObj)
        if ($null -eq $runObj) { return $false }
        foreach ($reqProp in @('parseError', 'signature', 'exitCode', 'total', 'passed', 'failed', 'errors', 'skipped')) {
            if (-not $runObj.PSObject.Properties[$reqProp]) { return $false }
        }
        if (($runObj.parseError -isnot [bool]) -or $runObj.parseError) { return $false }
        if ($null -eq $runObj.signature -or $runObj.signature -isnot [string]) { return $false }
        $sig = $runObj.signature
        if ([string]::IsNullOrWhiteSpace($sig) -or (-not [string]::Equals($sig, $sig.Trim(), [System.StringComparison]::Ordinal)) -or $sig -match '[\r\n]' -or $sig -ieq 'parse-error') {
            return $false
        }
        if (-not (& $isStrictInt $runObj.exitCode)) { return $false }
        if ((-not (& $isStrictInt $runObj.total)) -or ([long]$runObj.total -le 0)) { return $false }
        foreach ($cntProp in @('passed', 'failed', 'errors', 'skipped')) {
            $cv = $runObj.$cntProp
            if ((-not (& $isStrictInt $cv)) -or ([long]$cv -lt 0)) { return $false }
        }
        $t = [long]$runObj.total
        $p = [long]$runObj.passed
        $f = [long]$runObj.failed
        $e = [long]$runObj.errors
        $s = [long]$runObj.skipped
        $ec = [long]$runObj.exitCode
        if ($p -gt $t -or $f -gt $t -or $e -gt $t -or $s -gt $t) { return $false }
        $rem = $t - $p
        if ($s -gt $rem) { return $false }
        $faultSlots = $rem - $s
        if ($f -gt $faultSlots -or $e -gt $faultSlots -or $f -lt ($faultSlots - $e)) { return $false }
        if (($f -gt 0L -or $e -gt 0L) -and $ec -eq 0L) { return $false }
        if ($f -eq 0L -and $e -eq 0L -and $s -eq 0L -and $ec -ne 0L) { return $false }
        if ($f -eq 0L -and $e -eq 0L -and $s -gt 0L -and ($ec -ne 0L -and $ec -ne 1L)) { return $false }
        return $true
    }

    $base = $FixedRuns[0]
    if (-not (& $isRunShapeValid $base)) {
        return $false
    }
    $baselineSig = [string]$base.signature
    $hasAnyOutcomesProp = @($FixedRuns | Where-Object { $null -ne $_ -and $_.PSObject.Properties['testOutcomes'] }).Count -gt 0
    if (-not $hasAnyOutcomesProp) {
        $legacyIdCorePat = '(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"(?<ds>(?:(?!;[^;:"\r\n]*::[^;:"\r\n]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^";\r\n]*"))?\s*=)[^"\r\n]|"(?!\s*=(?:(?:P|F|E|FE|S)(?![A-Za-z0-9_])|[^;"\r\n]*;[^;:"\r\n]*::|[^;"\r\n]*\z)))*)"))?'
        $legacyDsNestedPrefixPat = ';[^;:"\r\n]*::[^;:"\r\n]* with data set "'
        $legacySigEntryPat = '(?:\A|(?!\A)\G;)(?<id>' + $legacyIdCorePat + ')=(?<st>FE|P|F|E|S)'
        $legacyMatches = [regex]::Matches($baselineSig, $legacySigEntryPat, [System.Text.RegularExpressions.RegexOptions]::None)
        if ([long]$legacyMatches.Count -ne [long]$base.total -or $legacyMatches.Count -eq 0) {
            return $false
        }
        $lastLegacyMatch = $legacyMatches[$legacyMatches.Count - 1]
        if (($lastLegacyMatch.Index + $lastLegacyMatch.Length) -ne $baselineSig.Length) {
            return $false
        }
        $seenLegacyIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $lP = [long]0; $lF = [long]0; $lE = [long]0; $lS = [long]0
        foreach ($lm in $legacyMatches) {
            if ($lm.Groups['ds'].Success) {
                $lds = $lm.Groups['ds'].Value
                $lpm = [regex]::Match($lds, $legacyDsNestedPrefixPat)
                if ($lpm.Success -and [regex]::IsMatch($lds.Substring($lpm.Index + $lpm.Length), '"\s*=')) {
                    return $false
                }
            }
            if (-not $seenLegacyIds.Add($lm.Groups['id'].Value)) {
                return $false
            }
            $lst = $lm.Groups['st'].Value
            if ([string]::Equals($lst, 'P', [System.StringComparison]::Ordinal)) { $lP++ }
            elseif ([string]::Equals($lst, 'F', [System.StringComparison]::Ordinal)) { $lF++ }
            elseif ([string]::Equals($lst, 'E', [System.StringComparison]::Ordinal)) { $lE++ }
            elseif ([string]::Equals($lst, 'FE', [System.StringComparison]::Ordinal)) { $lF++; $lE++ }
            elseif ([string]::Equals($lst, 'S', [System.StringComparison]::Ordinal)) { $lS++ }
            else { return $false }
        }
        if ($lP -ne [long]$base.passed -or $lF -ne [long]$base.failed -or $lE -ne [long]$base.errors -or $lS -ne [long]$base.skipped) {
            return $false
        }
    }
    $buildOutcomesKey = {
        param($runObj)
        if ($null -eq $runObj -or -not $runObj.PSObject.Properties['testOutcomes'] -or $null -eq $runObj.testOutcomes) {
            return $null
        }
        if ($runObj.testOutcomes -isnot [System.Array]) {
            return $null
        }
        $arr = $runObj.testOutcomes
        if ($arr.Count -eq 0 -or [long]$arr.Count -ne [long]$runObj.total) {
            return $null
        }
        $seenIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
        $rebuiltSigParts = [System.Collections.Generic.List[string]]::new()
        $canonParts = [System.Collections.Generic.List[string]]::new()
        $cntP = [long]0; $cntF = [long]0; $cntE = [long]0; $cntS = [long]0
        foreach ($item in $arr) {
            if ($null -eq $item -or $item -isnot [PSCustomObject]) { return $null }
            if (-not ($item.PSObject.Properties['test'] -and ($item.test -is [string]))) { return $null }
            if (-not ($item.PSObject.Properties['status'] -and ($item.status -is [string]))) { return $null }
            $oTest = $item.test
            $oStatus = $item.status
            if ($oTest -cnotmatch $strictStructuredTestIdPat) { return $null }
            if ($oStatus -cnotmatch '\A(?:P|F|E|FE|S)\z') { return $null }
            if (-not $seenIds.Add($oTest)) { return $null }
            if ([string]::Equals($oStatus, 'P', [System.StringComparison]::Ordinal)) { $cntP++ }
            elseif ([string]::Equals($oStatus, 'F', [System.StringComparison]::Ordinal)) { $cntF++ }
            elseif ([string]::Equals($oStatus, 'E', [System.StringComparison]::Ordinal)) { $cntE++ }
            elseif ([string]::Equals($oStatus, 'FE', [System.StringComparison]::Ordinal)) { $cntF++; $cntE++ }
            elseif ([string]::Equals($oStatus, 'S', [System.StringComparison]::Ordinal)) { $cntS++ }
            else { return $null }
            $rebuiltSigParts.Add("${oTest}=${oStatus}")
            $canonParts.Add("$($oTest.Length):${oTest}=${oStatus}")
        }
        if ($cntP -ne [long]$runObj.passed -or $cntF -ne [long]$runObj.failed -or $cntE -ne [long]$runObj.errors -or $cntS -ne [long]$runObj.skipped) {
            return $null
        }
        if (-not [string]::Equals(($rebuiltSigParts -join ';'), [string]$runObj.signature, [System.StringComparison]::Ordinal)) {
            return $null
        }
        return ($canonParts -join '|')
    }
    $baselineOutcomesKey = $null
    if ($hasAnyOutcomesProp) {
        $baselineOutcomesKey = & $buildOutcomesKey $base
        if ($null -eq $baselineOutcomesKey) {
            return $false
        }
    }
    foreach ($runItem in $FixedRuns) {
        if (-not (& $isRunShapeValid $runItem)) {
            return $false
        }
        if (-not [string]::Equals([string]$runItem.signature, $baselineSig, [System.StringComparison]::Ordinal)) {
            return $false
        }
        if (
            ([long]$runItem.exitCode -ne [long]$base.exitCode) -or
            ([long]$runItem.total -ne [long]$base.total) -or
            ([long]$runItem.passed -ne [long]$base.passed) -or
            ([long]$runItem.failed -ne [long]$base.failed) -or
            ([long]$runItem.errors -ne [long]$base.errors) -or
            ([long]$runItem.skipped -ne [long]$base.skipped)
        ) {
            return $false
        }
        if ($hasAnyOutcomesProp) {
            $curKey = & $buildOutcomesKey $runItem
            if ($null -eq $curKey -or (-not [string]::Equals($curKey, $baselineOutcomesKey, [System.StringComparison]::Ordinal))) {
                return $false
            }
        }
    }
    return $true
}

function Test-QaUnfixedFaultsCoveredByFixed {
    param(
        [Parameter(Mandatory = $true)][AllowNull()][AllowEmptyCollection()][object[]]$UnfixedFailures,
        [Parameter(Mandatory = $true)][AllowEmptyString()][string]$FixedSignature,
        [AllowNull()][AllowEmptyCollection()][object[]]$FixedTestOutcomes = $null
    )

    if ($null -eq $UnfixedFailures) {
        return $false
    }
    $failArr = @($UnfixedFailures)
    if ($failArr.Count -eq 0 -or [string]::IsNullOrWhiteSpace($FixedSignature)) {
        return $false
    }
    if ((-not [string]::Equals($FixedSignature, $FixedSignature.Trim(), [System.StringComparison]::Ordinal)) -or $FixedSignature -match '[\r\n]' -or $FixedSignature -ieq 'parse-error') {
        return $false
    }

    $strictStructuredTestIdPat = '\A(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^\r\n]*"))?\z'
    $idCorePat = '(?:\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)::[A-Za-z_][A-Za-z0-9_]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"(?<ds>(?:(?!;[^;:"\r\n]*::[^;:"\r\n]*(?: with data set (?:#(?:0|-?[1-9][0-9]*)|"[^";\r\n]*"))?\s*=)[^"\r\n]|"(?!\s*=(?:(?:P|F|E|FE|S)(?![A-Za-z0-9_])|[^;"\r\n]*;[^;:"\r\n]*::|[^;"\r\n]*\z)))*)"))?'
    $dsNestedPrefixPat = ';[^;:"\r\n]*::[^;:"\r\n]* with data set "'
    $hasNestedDatasetSmuggle = {
        param([System.Text.RegularExpressions.Match]$MatchObj)
        if (-not $MatchObj.Groups['ds'].Success) { return $false }
        $dsVal = $MatchObj.Groups['ds'].Value
        $pM = [regex]::Match($dsVal, $dsNestedPrefixPat)
        return ($pM.Success -and [regex]::IsMatch($dsVal.Substring($pM.Index + $pM.Length), '"\s*='))
    }
    $strictFailTestIdPat = '\A' + $idCorePat + '\z'
    $sigEntryPat = '(?:\A|(?!\A)\G;)(?<id>' + $idCorePat + ')=P'

    $fixedIds = [System.Collections.Generic.HashSet[string]]::new([System.StringComparer]::Ordinal)
    $useStructuredOutcomes = $PSBoundParameters.ContainsKey('FixedTestOutcomes') -and ($null -ne $FixedTestOutcomes)
    if ($useStructuredOutcomes) {
        $outcomesArr = @($FixedTestOutcomes)
        if ($outcomesArr.Count -eq 0) {
            return $false
        }
        $rebuiltParts = [System.Collections.Generic.List[string]]::new()
        foreach ($item in $outcomesArr) {
            if ($null -eq $item -or $item -isnot [PSCustomObject]) {
                return $false
            }
            $oTest = if ($item.PSObject.Properties['test'] -and ($item.test -is [string])) { $item.test } else { '' }
            $oStatus = if ($item.PSObject.Properties['status'] -and ($item.status -is [string])) { $item.status } else { '' }
            if ((-not [string]::Equals($oStatus, 'P', [System.StringComparison]::Ordinal)) -or $oTest -cnotmatch $strictStructuredTestIdPat) {
                return $false
            }
            if (-not $fixedIds.Add($oTest)) {
                return $false
            }
            $rebuiltParts.Add("${oTest}=${oStatus}")
        }
        if (-not [string]::Equals(($rebuiltParts -join ';'), $FixedSignature, [System.StringComparison]::Ordinal)) {
            return $false
        }
    }
    else {
        $sigMatches = [regex]::Matches($FixedSignature, $sigEntryPat, [System.Text.RegularExpressions.RegexOptions]::None)
        if ($sigMatches.Count -eq 0) {
            return $false
        }
        $lastMatch = $sigMatches[$sigMatches.Count - 1]
        if (($lastMatch.Index + $lastMatch.Length) -ne $FixedSignature.Length) {
            return $false
        }

        foreach ($m in $sigMatches) {
            if (& $hasNestedDatasetSmuggle $m) {
                return $false
            }
            if (-not $fixedIds.Add($m.Groups['id'].Value)) {
                return $false
            }
        }
    }

    $checkedCount = 0
    foreach ($fr in $failArr) {
        if ($null -eq $fr -or $fr -isnot [PSCustomObject]) {
            return $false
        }
        $frKind = if ($fr.PSObject.Properties['kind'] -and ($fr.kind -is [string])) { $fr.kind } else { '' }
        $frTest = if ($fr.PSObject.Properties['test'] -and ($fr.test -is [string])) { $fr.test } else { '' }
        if (-not ([string]::Equals($frKind, 'failure', [System.StringComparison]::Ordinal) -or [string]::Equals($frKind, 'error', [System.StringComparison]::Ordinal))) {
            return $false
        }
        if ($useStructuredOutcomes) {
            if ($frTest -cnotmatch $strictStructuredTestIdPat) {
                return $false
            }
        }
        else {
            $frMatch = [regex]::Match($frTest, $strictFailTestIdPat)
            if (-not $frMatch.Success -or (& $hasNestedDatasetSmuggle $frMatch)) {
                return $false
            }
        }
        if (-not $fixedIds.Contains($frTest)) {
            return $false
        }
        $checkedCount++
    }

    return ($checkedCount -gt 0)
}

function Parse-QaJunitFile {
    param([string]$JunitFile)

    if ([string]::IsNullOrWhiteSpace($JunitFile)) {
        return [PSCustomObject]@{
            Total             = 0
            Passed            = 0
            Failed            = 0
            Errors            = 0
            Skipped           = 0
            DurationSec       = 0.0
            Failures          = @()
            Signature         = 'parse-error'
            TestOutcomes      = @()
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
            DurationSec       = 0.0
            Failures          = @()
            Signature         = 'parse-error'
            TestOutcomes      = @()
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
                DurationSec       = 0.0
                Failures          = @()
                Signature         = 'parse-error'
                TestOutcomes      = @()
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
        $rootLocalName = [string]$doc.DocumentElement.LocalName
        $isRootTestsuites = [string]::Equals($rootLocalName, 'testsuites', [System.StringComparison]::Ordinal)
        $isRootTestsuite = [string]::Equals($rootLocalName, 'testsuite', [System.StringComparison]::Ordinal)
        if (-not ($isRootTestsuites -or $isRootTestsuite)) {
            throw "Unexpected JUnit XML root element '<$rootLocalName>' in '$JunitFile' (expected exact lowercase 'testsuites' or 'testsuite')."
        }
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
                throw "JUnit XML '$JunitFile' contains non-lowercase JUnit element '<$elLn>'."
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
                            throw "JUnit XML '$JunitFile' contains non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'."
                        }
                    }
                }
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
                            throw "JUnit XML '$JunitFile' contains non-lowercase or namespace-prefixed JUnit attribute '$($aNode.Name)' on '<$elLn>'."
                        }
                    }
                }
            }
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuites'][parent::*]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains nested non-root <testsuites> element(s)."
        }
        if (@($doc.SelectNodes("//*[local-name()='testsuite'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains <testsuite> element(s) nested inside <testcase>."
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][ancestor::*[local-name()='testcase']]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains nested <testcase> element(s) inside another <testcase>."
        }
        if (@($doc.SelectNodes("//*[local-name()='testcase'][*[local-name()='skipped'] and (*[local-name()='failure'] or *[local-name()='error'] or *[local-name()='warning'])]")).Count -gt 0) {
            throw "JUnit XML '$JunitFile' contains <testcase> element(s) with conflicting <skipped> and <failure>/<error>/<warning> children."
        }

        $suiteNodesToValidate = [System.Collections.Generic.List[System.Xml.XmlNode]]::new()
        if ($isRootTestsuites) {
            $suiteNodesToValidate.Add($doc.DocumentElement)
        }
        foreach ($tsCheck in @($doc.SelectNodes("//*[local-name()='testsuite']"))) {
            if ($null -ne $tsCheck) { $suiteNodesToValidate.Add($tsCheck) }
        }
        foreach ($tsCheck in $suiteNodesToValidate) {
            $tsLabel = if ($tsCheck.Attributes -and $tsCheck.Attributes['name']) { [string]$tsCheck.Attributes['name'].Value } else { $tsCheck.LocalName }
            $directFaults = @($tsCheck.SelectNodes("./*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped']"))
            if ($directFaults.Count -gt 0) {
                throw "Suite '$tsLabel' contains $($directFaults.Count) suite-level <error>/<failure>/<warning>/<skipped> element(s)."
            }
            if ($tsCheck.Attributes -and $tsCheck.Attributes['time']) {
                $rawTsTime = ([string]$tsCheck.Attributes['time'].Value).Trim()
                if ($rawTsTime -ne '') {
                    $parsedTsTime = 0.0
                    if (-not ([double]::TryParse($rawTsTime, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTsTime) -and [double]::IsFinite($parsedTsTime) -and $parsedTsTime -ge 0.0)) {
                        throw "Suite '$tsLabel' has invalid non-finite or negative time='$rawTsTime' attribute."
                    }
                }
            }
            $actCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase']")).Count
            $actFailElems = @($tsCheck.SelectNodes(".//*[local-name()='testcase']/*[local-name()='failure']")).Count
            $actFailCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='failure']]")).Count
            $actErrElems = @($tsCheck.SelectNodes(".//*[local-name()='testcase']/*[local-name()='error']")).Count
            $actErrCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='error']]")).Count
            $actWarnElems = @($tsCheck.SelectNodes(".//*[local-name()='testcase']/*[local-name()='warning']")).Count
            $actWarnCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='warning']]")).Count
            $actSkipCases = @($tsCheck.SelectNodes(".//*[local-name()='testcase'][*[local-name()='skipped']]")).Count
            foreach ($attrName in @('tests', 'failures', 'errors', 'warnings', 'skipped')) {
                if ($tsCheck.Attributes -and $tsCheck.Attributes[$attrName]) {
                    $rawAttrVal = ([string]$tsCheck.Attributes[$attrName].Value).Trim()
                    $parsedAttrVal = 0
                    if (-not [int]::TryParse($rawAttrVal, [System.Globalization.NumberStyles]::None, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedAttrVal)) {
                        throw "Suite '$tsLabel' has invalid $attrName='$rawAttrVal' attribute."
                    }
                    $mismatch = switch ($attrName) {
                        'tests' { $parsedAttrVal -ne $actCases }
                        'failures' { ($parsedAttrVal -gt $actFailElems) -or ($parsedAttrVal -lt $actFailCases) }
                        'errors' { ($parsedAttrVal -gt ($actErrElems + $actWarnElems)) -or ($parsedAttrVal -lt $actErrCases) }
                        'warnings' { ($parsedAttrVal -gt $actWarnElems) -or ($parsedAttrVal -lt $actWarnCases) }
                        'skipped' { $parsedAttrVal -ne $actSkipCases }
                    }
                    if ($mismatch) {
                        throw "Suite '$tsLabel' attribute $attrName=$parsedAttrVal does not match descendant testcase counts (cases=$actCases, fail=$actFailCases/$actFailElems, err=$actErrCases/$actErrElems, warn=$actWarnCases/$actWarnElems, skip=$actSkipCases)."
                    }
                }
            }
        }

        $orphanFaults = @($doc.SelectNodes("//*[local-name()='error' or local-name()='failure' or local-name()='warning' or local-name()='skipped'][not(parent::*[local-name()='testcase']) and not(parent::*[local-name()='testsuite']) and not(parent::*[local-name()='testsuites'])]"))
        if ($orphanFaults.Count -gt 0) {
            throw "JUnit XML contains $($orphanFaults.Count) wrapper-level <error>/<failure>/<warning>/<skipped> element(s) outside <testcase>/<testsuite>."
        }

        $selected = $doc.SelectNodes("//*[local-name()='testcase']")
        $nodes = @()
        if ($null -ne $selected) {
            $nodes = @($selected)
        }
        $passed = 0
        $failed = 0
        $errors = 0
        $skipped = 0
        $duration = 0.0
        $failures = [System.Collections.Generic.List[object]]::new()
        $rawOutcomes = [System.Collections.Generic.List[object]]::new()

        foreach ($tc in $nodes) {
            $cls = if ($tc.Attributes['classname'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['classname'].Value)) { [string]$tc.Attributes['classname'].Value } elseif ($tc.Attributes['class'] -and -not [string]::IsNullOrWhiteSpace($tc.Attributes['class'].Value)) { [string]$tc.Attributes['class'].Value } else { '' }
            $name = if ($tc.Attributes['name']) { [string]$tc.Attributes['name'].Value } else { '' }
            $t = 0.0
            if ($tc.Attributes['time']) {
                $rawTcTime = ([string]$tc.Attributes['time'].Value).Trim()
                if ($rawTcTime -ne '') {
                    $parsedTcTime = 0.0
                    if (-not ([double]::TryParse($rawTcTime, [System.Globalization.NumberStyles]::Float, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$parsedTcTime) -and [double]::IsFinite($parsedTcTime) -and $parsedTcTime -ge 0.0)) {
                        throw "Testcase '${cls}::${name}' has invalid non-finite or negative time='$rawTcTime' attribute."
                    }
                    $t = $parsedTcTime
                }
            }
            $duration += $t
            if (-not [double]::IsFinite($duration)) {
                throw 'JUnit XML testcase durations overflowed to a non-finite sum.'
            }

            $fNodes = @($tc.SelectNodes("*[local-name()='failure']"))
            $eNodes = @($tc.SelectNodes("*[local-name()='error']"))
            $wNodes = @($tc.SelectNodes("*[local-name()='warning']"))
            $sNode = $tc.SelectSingleNode("*[local-name()='skipped']")

            $formatFaultMsg = {
                param($faultNode)
                $attrMsg = if ($faultNode.Attributes -and $faultNode.Attributes['message']) { ([string]$faultNode.Attributes['message'].Value).Trim() } else { '' }
                $bodyMsg = ([string]$faultNode.InnerText).Trim()
                if ($attrMsg -ne '' -and $bodyMsg -ne '' -and (-not [string]::Equals($attrMsg, $bodyMsg, [System.StringComparison]::Ordinal))) {
                    return "$attrMsg`n$bodyMsg"
                }
                if ($attrMsg -ne '') { return $attrMsg }
                return $bodyMsg
            }
            if ($fNodes.Count -gt 0) {
                $failed++
                foreach ($fNode in $fNodes) {
                    $failures.Add([PSCustomObject]@{
                        test    = "${cls}::${name}"
                        kind    = 'failure'
                        type    = if ($fNode.Attributes['type']) { [string]$fNode.Attributes['type'].Value } else { '' }
                        message = (& $formatFaultMsg $fNode)
                    })
                }
            }
            if ($eNodes.Count -gt 0 -or $wNodes.Count -gt 0) {
                $errors++
                foreach ($eNode in $eNodes) {
                    $failures.Add([PSCustomObject]@{
                        test    = "${cls}::${name}"
                        kind    = 'error'
                        type    = if ($eNode.Attributes['type']) { [string]$eNode.Attributes['type'].Value } else { '' }
                        message = (& $formatFaultMsg $eNode)
                    })
                }
                foreach ($wNode in $wNodes) {
                    $failures.Add([PSCustomObject]@{
                        test    = "${cls}::${name}"
                        kind    = 'error'
                        type    = if ($wNode.Attributes['type']) { [string]$wNode.Attributes['type'].Value } else { 'Warning' }
                        message = (& $formatFaultMsg $wNode)
                    })
                }
            }

            if ($fNodes.Count -gt 0 -and ($eNodes.Count -gt 0 -or $wNodes.Count -gt 0)) {
                $st = 'FE'
            }
            elseif ($fNodes.Count -gt 0) {
                $st = 'F'
            }
            elseif ($eNodes.Count -gt 0 -or $wNodes.Count -gt 0) {
                $st = 'E'
            }
            elseif ($null -ne $sNode) {
                $skipped++
                $st = 'S'
            }
            else {
                $passed++
                $st = 'P'
            }
            $rawOutcomes.Add([PSCustomObject]@{
                key    = "${cls}::${name}=${st}"
                test   = "${cls}::${name}"
                status = $st
            })
        }

        $rawOutcomes.Sort([System.Comparison[object]]{
            param($a, $b)
            return [System.StringComparer]::Ordinal.Compare([string]$a.key, [string]$b.key)
        })
        $sortedOutcomes = [System.Collections.Generic.List[object]]::new()
        $sigParts = [System.Collections.Generic.List[string]]::new()
        foreach ($ro in $rawOutcomes) {
            $sortedOutcomes.Add([PSCustomObject]@{
                test   = $ro.test
                status = $ro.status
            })
            $sigParts.Add("$($ro.test)=$($ro.status)")
        }
        return [PSCustomObject]@{
            Total             = $nodes.Count
            Passed            = $passed
            Failed            = $failed
            Errors            = $errors
            Skipped           = $skipped
            DurationSec       = [Math]::Round($duration, 3)
            Failures          = @($failures)
            Signature         = ($sigParts -join ';')
            TestOutcomes      = @($sortedOutcomes)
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
            DurationSec       = 0.0
            Failures          = @()
            Signature         = 'parse-error'
            TestOutcomes      = @()
            ParseError        = $true
            ParseErrorMessage = $_.Exception.Message
        }
    }
}

function Test-QaCommitIsAncestor {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$AncestorRef,
        [Parameter(Mandatory = $true)][string]$DescendantRef
    )

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        & git -C $RepoRoot merge-base --is-ancestor $AncestorRef $DescendantRef 2>&1 | Out-Null
        $ec = $LASTEXITCODE
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    if ($ec -eq 0) {
        return $true
    }
    if ($ec -eq 1) {
        return $false
    }
    throw "git merge-base --is-ancestor '$AncestorRef' '$DescendantRef' failed with exit code $ec."
}

function Test-QaReproIntegrationTestPath {
    param(
        [Parameter(Mandatory = $true)][string]$RepoRoot,
        [Parameter(Mandatory = $true)][string]$TestPath
    )

    if ([string]::IsNullOrWhiteSpace($TestPath)) {
        return $false
    }
    $trimmedPath = $TestPath.Trim()
    if ([System.IO.Path]::IsPathRooted($trimmedPath) -and -not [System.IO.Path]::IsPathFullyQualified($trimmedPath)) {
        return $false
    }
    $sep = [System.IO.Path]::DirectorySeparatorChar
    $integRoot = [System.IO.Path]::GetFullPath((Join-Path $RepoRoot 'tests\integration')).TrimEnd('\', '/')
    $candidateRaw = if ([System.IO.Path]::IsPathFullyQualified($trimmedPath)) { $trimmedPath } else { Join-Path $RepoRoot $trimmedPath }
    $resolvedFull = [System.IO.Path]::GetFullPath($candidateRaw).TrimEnd('\', '/')
    if ([string]::Equals($resolvedFull, $integRoot, [System.StringComparison]::OrdinalIgnoreCase)) {
        return $true
    }
    return $resolvedFull.StartsWith($integRoot + $sep, [System.StringComparison]::OrdinalIgnoreCase)
}

# Validate TestPath is an integration test strictly under tests/integration/ (swapping build/EspoCRM-<version> does not affect tests/unit).
$TestPath = $TestPath.Trim()
if (-not (Test-QaReproIntegrationTestPath -RepoRoot $repoRoot -TestPath $TestPath)) {
    throw "verify-repro.ps1 swaps build/EspoCRM-<version> without modifying repo application/ and therefore applies strictly to integration tests under tests/integration/. Got: '$TestPath'."
}
$resolvedTestFull = [System.IO.Path]::GetFullPath($(if ([System.IO.Path]::IsPathFullyQualified($TestPath)) { $TestPath } else { Join-Path $repoRoot $TestPath }))
if (-not (Test-Path -LiteralPath $resolvedTestFull)) {
    throw "TestPath not found: '$TestPath' (resolved: '$resolvedTestFull')."
}
$canonicalTestPath = [System.IO.Path]::GetRelativePath($repoRoot, $resolvedTestFull).Replace('\', '/')

if (-not [string]::IsNullOrWhiteSpace($OutputJson)) {
    $OutputJson = Resolve-QaOutputFilePath -Path $OutputJson -ParameterName 'OutputJson'
}
if (-not [string]::IsNullOrWhiteSpace($ReportPath)) {
    $ReportPath = Resolve-QaOutputFilePath -Path $ReportPath -ParameterName 'ReportPath'
}

# Resolve fix commit metadata & touched overlay files (application/, install/, bootstrap.php)
$headSha = (@(Invoke-GitCapture -GitArgs @('rev-parse', '--verify', 'HEAD^{commit}'))[0]).Trim()
$fullSha = (@(Invoke-GitCapture -GitArgs @('rev-parse', '--verify', "${FixCommit}^{commit}"))[0]).Trim()
$shortSha = (@(Invoke-GitCapture -GitArgs @('rev-parse', '--short', $fullSha))[0]).Trim()
if (-not (Test-QaCommitIsAncestor -RepoRoot $repoRoot -AncestorRef $fullSha -DescendantRef $headSha)) {
    throw "FixCommit '$FixCommit' ($shortSha) is not an ancestor of current HEAD ($headSha). Checkout a branch/commit containing $shortSha (or use scripts/qa/verify-change.ps1 -TargetRef $shortSha for cross-branch verification)."
}
$parentSha = (@(Invoke-GitCapture -GitArgs @('rev-parse', '--verify', "${fullSha}~1^{commit}"))[0]).Trim()
$fixSubject = (@(Invoke-GitCapture -GitArgs @('show', '-s', '--format=%s', $fullSha))[0]).Trim()

$touchedEntries = @(Get-QaReproTouchedEntries -RepoRoot $repoRoot -FullSha $fullSha)
if ($touchedEntries.Count -eq 0) {
    throw "Commit $shortSha does not modify any files under runtime overlay paths. Cannot construct an unfixed build overlay."
}

$runDir = Join-Path $defaults.RunsRoot "repro-$shortSha-$runId"
New-Item -ItemType Directory -Path $runDir -Force | Out-Null
$consoleLogPath = Join-Path $runDir 'console.log'

if ([string]::IsNullOrWhiteSpace($OutputJson)) {
    New-Item -ItemType Directory -Path $defaults.ArtifactsRoot -Force | Out-Null
    $OutputJson = Join-Path $defaults.ArtifactsRoot "repro-$shortSha-$runId.json"
}
else {
    $OutputJson = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputJson)
}

$toolchain = Resolve-QaToolchain -RepoRoot $repoRoot -PhpBin $PhpBin -ComposerBin $ComposerBin -MariaDbBinDir $MariaDbBinDir
if (-not $toolchain.PhpBin) {
    throw 'PHP executable not found. Run scripts/qa/check-env.ps1 first.'
}
if (-not $toolchain.MariaDbClient -or (-not $UseExistingDb -and -not $toolchain.MariaDbDaemon)) {
    throw 'MariaDB binaries not found. Run scripts/qa/check-env.ps1 first.'
}

$null = Assert-QaEnvironmentPreflight `
    -ScriptDir $PSScriptRoot `
    -NeedsDb $true `
    -CheckLiveDb:$UseExistingDb `
    -RequiredDbNames @($TestDbName) `
    -RequireComposer $false `
    -RequireVendor $true `
    -DbHost $DbHost `
    -DbPort $DbPort `
    -DbUser $DbUser `
    -DbPassword $DbPassword `
    -PhpBin $PhpBin `
    -ComposerBin $ComposerBin `
    -MariaDbBinDir $MariaDbBinDir

$vendorAutoload = Join-Path $repoRoot 'vendor\autoload.php'
$phpunitBin = Join-Path $repoRoot 'vendor\bin\phpunit'
if (-not (Test-Path -LiteralPath $vendorAutoload -PathType Leaf) -or -not (Test-Path -LiteralPath $phpunitBin -PathType Leaf)) {
    throw 'vendor/autoload.php or vendor/bin/phpunit missing. Run composer install first.'
}

$espoVersion = Get-QaEspoVersion -RepoRoot $repoRoot
$liveBuildDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion"
$buildTestRel = "build/test-$DbPort-p$PID"
$buildTestDir = Join-Path $repoRoot "build\test-$DbPort-p$PID"
$unfixedDir = Join-Path $defaults.TmpRoot "espocrm-qa-unfixed-$shortSha-$runId"
$cleanHeadDir = Join-Path $defaults.TmpRoot "espocrm-qa-cleanhead-$shortSha-$runId"
$headBackupDir = Join-Path $repoRoot "build\EspoCRM-$espoVersion.qa-head-backup-$runId"

$envKeysToSave = @(
    'PATH',
    'TEMP',
    'TMP',
    'TMPDIR',
    'ESPO_QA_OVERRIDE_APP_DIR',
    'ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR',
    'ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS',
    'TEST_INSTALL_PATH',
    'TEST_CONFIG_PATH',
    'TEST_DISABLE_CLEAN_SNAPSHOT',
    'MYSQL_PWD',
    'TEST_DATABASE_PLATFORM',
    'TEST_DATABASE_CHARSET',
    'TEST_DATABASE_HOST',
    'TEST_DATABASE_PORT',
    'TEST_DATABASE_NAME',
    'TEST_DATABASE_USER',
    'TEST_DATABASE_PASSWORD'
)
$savedEnv = @{}
foreach ($k in $envKeysToSave) {
    $savedEnv[$k] = [Environment]::GetEnvironmentVariable($k, 'Process')
}

$mariaDbHandle = $null
$mariaDbAttempted = $false
$mariaDbAttemptedAtUtc = $null
$liveBuildLock = $null
$dbReady = $false
$verified = $false
$artifactsSaved = $false
$savedArtifactDir = ''
$headBackedUp = $false
$phpVersion = 'n/a'
$mariaDbVersion = 'n/a'
$fixedJunitFiles = [System.Collections.Generic.List[string]]::new()
$reproSnapshotLogDirs = [System.Collections.Generic.List[string]]::new()

$snapshotReproLogs = {
    param([string]$Tag)
    $srcLogs = Join-Path $buildTestDir 'data\logs'
    if (-not (Test-Path -LiteralPath $srcLogs -PathType Container)) {
        return ''
    }
    $logFiles = @(Get-ChildItem -LiteralPath $srcLogs -File -ErrorAction SilentlyContinue)
    if ($logFiles.Count -eq 0) {
        return ''
    }
    $safeTag = $Tag -replace '[^A-Za-z0-9._-]', '_'
    $dstDir = Join-Path $runDir "failed-logs-$safeTag"
    New-Item -ItemType Directory -Path $dstDir -Force | Out-Null
    foreach ($lf in $logFiles) {
        Copy-Item -LiteralPath $lf.FullName -Destination (Join-Path $dstDir $lf.Name) -Force -ErrorAction SilentlyContinue
    }
    return $dstDir
}
$allJunitFiles = [System.Collections.Generic.List[string]]::new()
$reproBootstrapPath = Join-Path $PSScriptRoot 'repro-bootstrap.php'

function Invoke-ReproPhpUnit {
    param(
        [string]$Label,
        [string]$JunitPath,
        [string[]]$ExtraPhpArgs,
        [string]$OverrideAppDir = ''
    )

    Reset-QaDatabase -Toolchain $toolchain -DatabaseName $TestDbName -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword
    $safeLabel = $Label -replace '[^A-Za-z0-9._-]', '_'
    $runConfigPath = Join-Path $repoRoot 'tests\integration\config-env.php'
    if (Test-Path -LiteralPath $buildTestDir) {
        Remove-QaDirectorySafe -Path $buildTestDir
    }

    $reproTmpDir = Join-Path $runDir "php-tmp-$safeLabel"

    $phpunitArgs = [System.Collections.Generic.List[string]]::new()
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('memory_limit=1024M')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('opcache.enable_cli=0')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('opcache.restrict_api=')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('date.timezone=UTC')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('session.auto_start=0')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('display_errors=0')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('display_startup_errors=0')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add("sys_temp_dir=$reproTmpDir")
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add('session.save_handler=files')
    $phpunitArgs.Add('-d')
    $phpunitArgs.Add("session.save_path=$reproTmpDir")
    if (-not [string]::IsNullOrWhiteSpace($OverrideAppDir)) {
        $phpunitArgs.Add('-d')
        $phpunitArgs.Add("auto_prepend_file=$reproBootstrapPath")
    }
    foreach ($ea in @($ExtraPhpArgs)) {
        $phpunitArgs.Add($ea)
    }
    $phpunitArgs.Add($phpunitBin)
    $phpunitArgs.Add('--configuration')
    $phpunitArgs.Add((Join-Path $repoRoot 'phpunit.xml'))
    if (-not [string]::IsNullOrWhiteSpace($OverrideAppDir)) {
        $phpunitArgs.Add('--bootstrap')
        $phpunitArgs.Add($reproBootstrapPath)
    }
    $phpunitArgs.Add('--log-junit')
    $phpunitArgs.Add($JunitPath)
    if (-not [string]::IsNullOrWhiteSpace($Filter)) {
        $phpunitArgs.Add('--filter')
        $phpunitArgs.Add($Filter)
    }
    $effectiveTestPath = if ((Get-Variable -Name 'canonicalTestPath' -ErrorAction SilentlyContinue) -and -not [string]::IsNullOrWhiteSpace([string]$canonicalTestPath)) { [string]$canonicalTestPath } else { $TestPath }
    $phpunitArgs.Add($effectiveTestPath)

    Write-Host "[$Label] phpunit $effectiveTestPath$(if ($Filter) { " --filter $Filter" })" -ForegroundColor Cyan

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    $prevOverrideApp = [Environment]::GetEnvironmentVariable('ESPO_QA_OVERRIDE_APP_DIR', 'Process')
    $prevOverrideInteg = [Environment]::GetEnvironmentVariable('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR', 'Process')
    $prevDenyInteg = [Environment]::GetEnvironmentVariable('ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS', 'Process')
    $prevTestInstall = [Environment]::GetEnvironmentVariable('TEST_INSTALL_PATH', 'Process')
    $prevTestConfig = [Environment]::GetEnvironmentVariable('TEST_CONFIG_PATH', 'Process')
    $prevTemp = [Environment]::GetEnvironmentVariable('TEMP', 'Process')
    $prevTmp = [Environment]::GetEnvironmentVariable('TMP', 'Process')
    $prevTmpDir = [Environment]::GetEnvironmentVariable('TMPDIR', 'Process')
    Push-Location -LiteralPath $repoRoot
    try {
        New-Item -ItemType Directory -Path $reproTmpDir -Force | Out-Null
        $env:TEMP = $reproTmpDir
        $env:TMP = $reproTmpDir
        $env:TMPDIR = $reproTmpDir
        $env:TEST_INSTALL_PATH = $buildTestRel
        $env:TEST_CONFIG_PATH = $runConfigPath
        $PSNativeCommandUseErrorActionPreference = $false
        if (-not [string]::IsNullOrWhiteSpace($OverrideAppDir)) {
            $env:ESPO_QA_OVERRIDE_APP_DIR = $OverrideAppDir
        }
        else {
            Remove-Item Env:ESPO_QA_OVERRIDE_APP_DIR -ErrorAction SilentlyContinue
        }
        Remove-Item Env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR -ErrorAction SilentlyContinue
        Remove-Item Env:ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS -ErrorAction SilentlyContinue
        $rawOut = & $toolchain.PhpBin @phpunitArgs 2>&1
        $exitCode = $LASTEXITCODE
    }
    finally {
        [Environment]::SetEnvironmentVariable('ESPO_QA_OVERRIDE_APP_DIR', $prevOverrideApp, 'Process')
        [Environment]::SetEnvironmentVariable('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR', $prevOverrideInteg, 'Process')
        [Environment]::SetEnvironmentVariable('ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS', $prevDenyInteg, 'Process')
        [Environment]::SetEnvironmentVariable('TEST_INSTALL_PATH', $prevTestInstall, 'Process')
        [Environment]::SetEnvironmentVariable('TEST_CONFIG_PATH', $prevTestConfig, 'Process')
        [Environment]::SetEnvironmentVariable('TEMP', $prevTemp, 'Process')
        [Environment]::SetEnvironmentVariable('TMP', $prevTmp, 'Process')
        [Environment]::SetEnvironmentVariable('TMPDIR', $prevTmpDir, 'Process')
        Pop-Location
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
        if (Test-Path -LiteralPath $reproTmpDir) {
            try { Remove-QaDirectorySafe -Path $reproTmpDir } catch { }
        }
    }

    $outText = Protect-QaSecretText -Text (@($rawOut) | Out-String) -Secrets @($DbPassword)
    Add-Content -LiteralPath $consoleLogPath -Value "=== [$Label] (exit=$exitCode) ===`n$outText" -Encoding UTF8

    $parsed = Parse-QaJunitFile -JunitFile $JunitPath
    $excerptLines = @($outText -split "`r?`n" | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Select-Object -Last 35)

    return [PSCustomObject]@{
        ExitCode      = $exitCode
        Parsed        = $parsed
        OutputExcerpt = ($excerptLines -join "`n")
    }
}

try {
    # Immediately isolate ambient shell env vars before any DB or Tester operations
    Remove-Item Env:TEST_INSTALL_PATH -ErrorAction SilentlyContinue
    Remove-Item Env:TEST_CONFIG_PATH -ErrorAction SilentlyContinue
    Remove-Item Env:TEST_DISABLE_CLEAN_SNAPSHOT -ErrorAction SilentlyContinue
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
    Remove-Item Env:ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR -ErrorAction SilentlyContinue
    Remove-Item Env:ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS -ErrorAction SilentlyContinue

    # Acquire cross-process exclusive lock around repo-global build/EspoCRM-<version> recovery, build, and swap window
    $liveBuildLock = Enter-QaLiveBuildLock -RepoRoot $repoRoot -EspoVersion $espoVersion -CallerName 'verify-repro.ps1' -RunId $runId

    # Recover any leftover HEAD backup from an interrupted verify-repro/verify-change run BEFORE checking/building package
    $recovery = Restore-QaInterruptedHeadBackup -RepoRoot $repoRoot -EspoVersion $espoVersion
    if ($recovery.Recovered) {
        Write-Host "[RECOVERY] Restored interrupted HEAD backup '$($recovery.RestoredFrom)' into '$liveBuildDir'." -ForegroundColor Yellow
    }
    if ($recovery.RemovedBackups.Count -gt 0) {
        Write-Host "[RECOVERY] Removed $($recovery.RemovedBackups.Count) stale/incomplete leftover backup(s): $($recovery.RemovedBackups -join ', ')" -ForegroundColor Yellow
    }

    $prevNativePref = $PSNativeCommandUseErrorActionPreference
    try {
        $PSNativeCommandUseErrorActionPreference = $false
        $phpVersion = ((& $toolchain.PhpBin -r 'echo PHP_VERSION;' 2>$null) -join '').Trim()
    }
    finally {
        $PSNativeCommandUseErrorActionPreference = $prevNativePref
    }

    # Start isolated QA MariaDB (or verify existing + enforce UTC timezone)
    if ($UseExistingDb) {
        $ping = Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT 1;' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw
        if ((@($ping) -join '').Trim() -ne '1') {
            throw "Could not query existing MariaDB on ${DbHost}:$DbPort."
        }
        $dbReq = Assert-QaDbRequirements -Toolchain $toolchain -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -RequiredSchemas @($TestDbName)
        Write-Host "Using existing MariaDB on ${DbHost}:$DbPort (version=$($dbReq.Version), time_zone=$($dbReq.SessionTimeZone), charset=$($dbReq.CharacterSetServer), maxPacket=$($dbReq.MaxAllowedPacket), InnoDB=$($dbReq.InnoDbSupport))." -ForegroundColor Green
    }
    else {
        $mariaDbAttempted = $true
        $mariaDbAttemptedAtUtc = [DateTime]::UtcNow
        $mariaDbHandle = Start-QaMariaDb `
            -Toolchain $toolchain `
            -Port $DbPort `
            -DataDir $defaults.MariaDbDataDir `
            -TmpDir $defaults.MariaDbTmpDir `
            -DbUser $DbUser `
            -DbPassword $DbPassword
    }
    $mariaDbVersion = (@(Invoke-QaSql -Toolchain $toolchain -Sql 'SELECT VERSION();' -DbHost $DbHost -DbPort $DbPort -DbUser $DbUser -DbPassword $DbPassword -Raw) -join '').Trim()
    $dbReady = $true

    # Configure Windows Tester.php compatibility & TEST_DATABASE_* env vars (isolated via per-run TEST_CONFIG_PATH; never touches repo tests/integration/config.php)
    $extraPhpArgs = @(Get-QaPhpDisableShellExecArgs -Toolchain $toolchain)

    $env:TEST_DATABASE_PLATFORM = 'Mysql'
    $env:TEST_DATABASE_CHARSET = 'utf8mb4'
    $env:TEST_DATABASE_HOST = $DbHost
    $env:TEST_DATABASE_PORT = "$DbPort"
    $env:TEST_DATABASE_NAME = $TestDbName
    $env:TEST_DATABASE_USER = $DbUser
    $env:TEST_DATABASE_PASSWORD = $DbPassword

    # Build pristine package in build/EspoCRM-<version> (never stamp isOverlay onto $liveBuildDir).
    # If uncommitted dirty edits exist under runtime overlay paths, construct a scrubbed clean-HEAD copy in
    # $cleanHeadDir under $defaults.TmpRoot so Phase A ($unfixedDir) and Phase B ($cleanHeadDir) are both
    # isolated from dirty working-tree files while $liveBuildDir is restored untouched in finally.
    Write-Host "Building HEAD package: build/EspoCRM-$espoVersion..." -ForegroundColor Cyan
    Build-QaEspoPackage -RepoRoot $repoRoot -DestinationDir $liveBuildDir -Force | Out-Null

    $dirtyOverlayInfo = Get-QaDirtyOverlayPaths -RepoRoot $repoRoot
    $useCleanHeadOverlay = $dirtyOverlayInfo.HasDirty
    $cleanSourceDir = $liveBuildDir
    if ($useCleanHeadOverlay) {
        if (Test-Path -LiteralPath $cleanHeadDir) {
            Remove-QaDirectorySafe -Path $cleanHeadDir
        }
        Invoke-QaRobocopy -SourceDir $liveBuildDir -DestinationDir $cleanHeadDir -Mirror
        $scrubRes = Sync-QaReproOverlayDir -RepoRoot $repoRoot -TargetDir $cleanHeadDir -RefSha $headSha -EspoVersion $espoVersion
        $dirtyPreview = (@($scrubRes.DirtyPaths | Select-Object -First 8) -join ', ')
        if ($scrubRes.DirtyPaths.Count -gt 8) { $dirtyPreview += ", ... (+$($scrubRes.DirtyPaths.Count - 8) more)" }
        Write-Host "[WARN] Dirty working tree detected under runtime overlay paths ($($scrubRes.DirtyPaths.Count) path(s): $dirtyPreview). Constructed isolated scrubbed HEAD copy in '$cleanHeadDir' ($($headSha.Substring(0, 10))) without mutating build/EspoCRM-$espoVersion." -ForegroundColor Yellow
        $cleanAppDir = Join-Path $cleanHeadDir 'application'
        if (Test-Path -LiteralPath $cleanAppDir -PathType Container) {
            (Get-Item -LiteralPath $cleanAppDir).LastWriteTimeUtc = [DateTime]::UtcNow
        }
        $cleanSourceDir = $cleanHeadDir
    }

    # Construct unfixed package in D:\learn-data\.tmp\espocrm-qa-unfixed-<shortSha>
    Write-Host "Constructing unfixed package for $shortSha ($($touchedEntries.Count) overlay file(s) from ${shortSha}~1 under runtime overlay paths)..." -ForegroundColor Cyan
    if (Test-Path -LiteralPath $unfixedDir) {
        Remove-QaDirectorySafe -Path $unfixedDir
    }
    Invoke-QaRobocopy -SourceDir $cleanSourceDir -DestinationDir $unfixedDir -Mirror

    foreach ($entry in $touchedEntries) {
        if ($entry.Status -eq 'A') {
            $targetFile = Join-Path $unfixedDir ($entry.Path.Replace('/', '\'))
            $null = Remove-QaOverlayFileAndPruneEmptyParents -PackageDir $unfixedDir -FilePath $targetFile
        }
    }
    foreach ($entry in $touchedEntries) {
        if ($entry.Status -ne 'A') {
            $targetFile = Join-Path $unfixedDir ($entry.Path.Replace('/', '\'))
            # M or D in fix commit: restore pre-fix content from <FixCommit>~1
            Export-GitBlobToFile -GitSpec "${fullSha}~1:$($entry.Path)" -DestinationPath $targetFile -PackageRoot $unfixedDir
            Format-QaOverlayExportedFile -RelativePath $entry.Path -DestinationPath $targetFile -EspoVersion $espoVersion
        }
    }
    Write-QaOverlayBuildMeta -PackageDir $unfixedDir -RefSha "${fullSha}~1" -Reason 'verify-repro-unfixed'
    (Get-Item -LiteralPath (Join-Path $unfixedDir 'application')).LastWriteTimeUtc = [DateTime]::UtcNow

    # Phase A & B: Back up untouched $liveBuildDir -> $headBackupDir first; swap $unfixedDir for Phase A,
    # then swap $cleanHeadDir (when dirty) or restore $headBackupDir (when clean) for Phase B, and ALWAYS
    # restore the untouched non-overlay $headBackupDir into $liveBuildDir in finally.
    $unfixedJunit = Join-Path $runDir "junit-unfixed-$shortSha.xml"
    $headBackedUp = $false
    $unfixedRun = $null
    $liveOverrideAppDir = Join-Path $liveBuildDir 'application\Espo'
    $fixedRuns = [System.Collections.Generic.List[object]]::new()
    $lastFixedExcerpt = ''

    try {
        if (Test-Path -LiteralPath $headBackupDir) {
            Remove-QaDirectorySafe -Path $headBackupDir
        }
        Move-QaDirectorySafe -SourceDir $liveBuildDir -DestinationDir $headBackupDir
        $headBackedUp = $true

        Move-QaDirectorySafe -SourceDir $unfixedDir -DestinationDir $liveBuildDir

        (Get-Item -LiteralPath (Join-Path $liveBuildDir 'application')).LastWriteTimeUtc = [DateTime]::UtcNow
        $unfixedRun = Invoke-ReproPhpUnit -Label "UNFIXED ${shortSha}~1" -JunitPath $unfixedJunit -ExtraPhpArgs @($extraPhpArgs) -OverrideAppDir $liveOverrideAppDir
        if (Test-Path -LiteralPath $unfixedJunit -PathType Leaf) {
            $allJunitFiles.Add($unfixedJunit)
        }
        $unfixedLogSnapDir = & $snapshotReproLogs "unfixed-$shortSha"

        if (Test-Path -LiteralPath $liveBuildDir) {
            Remove-QaDirectorySafe -Path $liveBuildDir
        }
        if (Test-Path -LiteralPath $buildTestDir) {
            try {
                Remove-QaDirectorySafe -Path $buildTestDir
            }
            catch {
                # Best-effort cleanup of build/test after unfixed run.
            }
        }

        if ($useCleanHeadOverlay) {
            Move-QaDirectorySafe -SourceDir $cleanHeadDir -DestinationDir $liveBuildDir
            (Get-Item -LiteralPath (Join-Path $liveBuildDir 'application')).LastWriteTimeUtc = [DateTime]::UtcNow
        }
        else {
            Move-QaDirectorySafe -SourceDir $headBackupDir -DestinationDir $liveBuildDir
            $headBackedUp = $false
        }

        if ($unfixedRun.Parsed.ParseError) {
            Write-Host "WARNING: Failed to parse unfixed JUnit XML ('$unfixedJunit'): $($unfixedRun.Parsed.ParseErrorMessage)" -ForegroundColor Red
        }
        elseif ($unfixedRun.Parsed.Total -eq 0 -and $unfixedRun.ExitCode -eq 0) {
            Write-Host "WARNING: 0 tests executed for TestPath='$TestPath' Filter='$Filter'. Check test method name!" -ForegroundColor Red
        }

        $unfixedErrorRecords = @($unfixedRun.Parsed.Failures | Where-Object { $_.kind -eq 'error' })
        $unfixedErrorPatternMatched = $false
        if ($AllowUnfixedError -and -not [string]::IsNullOrWhiteSpace($ExpectedErrorPattern) -and $unfixedRun.Parsed.Errors -gt 0) {
            if ($unfixedErrorRecords.Count -gt 0) {
                $allErrorsMatched = $true
                foreach ($eItem in $unfixedErrorRecords) {
                    $haystack = "$($eItem.type) $($eItem.message)"
                    if ($haystack -notmatch $ExpectedErrorPattern) {
                        $allErrorsMatched = $false
                        break
                    }
                }
                $unfixedErrorPatternMatched = $allErrorsMatched
            }
        }

        # Strict default: unfixed run MUST fail via assertion failure (Failed > 0, Errors == 0) so
        # fatal/bootstrap/undefined-method crashes cannot masquerade as valid reproductions.
        # For bugs whose unfixed behavior is genuinely an uncaught exception, require explicit
        # -AllowUnfixedError + -ExpectedErrorPattern matching EVERY structured error record.
        $unfixedFailureModeValid = if ($AllowUnfixedError) {
            ($unfixedRun.Parsed.Errors -gt 0) -and $unfixedErrorPatternMatched
        }
        else {
            ($unfixedRun.Parsed.Failed -gt 0) -and ($unfixedRun.Parsed.Errors -eq 0)
        }
        $unfixedFailed = (-not $unfixedRun.Parsed.ParseError) -and ($unfixedRun.ExitCode -ne 0) -and ($unfixedRun.Parsed.Total -gt 0) -and ($unfixedRun.Parsed.Skipped -eq 0) -and $unfixedFailureModeValid
        $unfixedLabel = if ($unfixedFailed) {
            if ($unfixedRun.Parsed.Errors -gt 0) { 'FAILED AS EXPECTED (all error records matched pattern)' } else { 'FAILED AS EXPECTED (assertion failure)' }
        }
        elseif ($unfixedRun.Parsed.Skipped -gt 0) {
            'REJECTED (one or more tests were skipped on unfixed version)'
        }
        elseif ($unfixedRun.Parsed.Errors -gt 0 -and -not $AllowUnfixedError) {
            'REJECTED (unexpected PHPUnit error; pass -AllowUnfixedError -ExpectedErrorPattern if uncaught exception is the bug)'
        }
        elseif ((-not $unfixedRun.Parsed.ParseError) -and $AllowUnfixedError -and $unfixedRun.Parsed.Errors -eq 0) {
            'REJECTED (-AllowUnfixedError was requested, but unfixed run produced 0 PHPUnit error records)'
        }
        elseif ($unfixedRun.Parsed.Errors -gt 0 -and $AllowUnfixedError -and -not $unfixedErrorPatternMatched) {
            'REJECTED (one or more PHPUnit error records did not match -ExpectedErrorPattern)'
        }
        else {
            'UNEXPECTED RESULT'
        }
        Write-Host "Unfixed (${shortSha}~1): exit=$($unfixedRun.ExitCode), total=$($unfixedRun.Parsed.Total), failed=$($unfixedRun.Parsed.Failed), errors=$($unfixedRun.Parsed.Errors), skipped=$($unfixedRun.Parsed.Skipped) -> $unfixedLabel" -ForegroundColor $(if ($unfixedFailed) { 'Green' } else { 'Red' })
        if (-not $unfixedFailed -and -not [string]::IsNullOrWhiteSpace($unfixedLogSnapDir)) {
            $reproSnapshotLogDirs.Add($unfixedLogSnapDir)
        }

        # Phase B: Run against clean HEAD package $RepeatFixed consecutive times
        for ($i = 1; $i -le $RepeatFixed; $i++) {
            $fJunit = Join-Path $runDir "junit-fixed-run$i.xml"
            $fRun = Invoke-ReproPhpUnit -Label "FIXED HEAD run $i/$RepeatFixed" -JunitPath $fJunit -ExtraPhpArgs @($extraPhpArgs) -OverrideAppDir $liveOverrideAppDir
            if (Test-Path -LiteralPath $fJunit -PathType Leaf) {
                $fixedJunitFiles.Add($fJunit)
                $allJunitFiles.Add($fJunit)
            }
            $fRunCleanPass = ($fRun.ExitCode -eq 0 -and $fRun.Parsed.Failed -eq 0 -and $fRun.Parsed.Errors -eq 0 -and $fRun.Parsed.Skipped -eq 0 -and $fRun.Parsed.Passed -gt 0 -and -not $fRun.Parsed.ParseError)
            if (-not $fRunCleanPass) {
                $fSnap = & $snapshotReproLogs "fixed-run$i"
                if (-not [string]::IsNullOrWhiteSpace($fSnap)) {
                    $reproSnapshotLogDirs.Add($fSnap)
                }
            }
            $lastFixedExcerpt = $fRun.OutputExcerpt
            $fixedRuns.Add([PSCustomObject]@{
                run               = $i
                exitCode          = $fRun.ExitCode
                total             = $fRun.Parsed.Total
                passed            = $fRun.Parsed.Passed
                failed            = $fRun.Parsed.Failed
                errors            = $fRun.Parsed.Errors
                skipped           = $fRun.Parsed.Skipped
                durationSec       = $fRun.Parsed.DurationSec
                junitFile         = $fJunit
                signature         = $fRun.Parsed.Signature
                testOutcomes      = @($fRun.Parsed.TestOutcomes)
                parseError        = $fRun.Parsed.ParseError
                parseErrorMessage = $fRun.Parsed.ParseErrorMessage
            })

            if ($fRun.Parsed.ParseError) {
                Write-Host "WARNING: Failed to parse fixed run $i JUnit XML ('$fJunit'): $($fRun.Parsed.ParseErrorMessage)" -ForegroundColor Red
            }
            $runColor = if ($fRun.ExitCode -eq 0 -and $fRun.Parsed.Failed -eq 0 -and $fRun.Parsed.Errors -eq 0 -and $fRun.Parsed.Skipped -eq 0 -and $fRun.Parsed.Passed -gt 0 -and -not $fRun.Parsed.ParseError) { 'Green' } else { 'Red' }
            Write-Host ("Fixed HEAD run $i/$RepeatFixed : exit=$($fRun.ExitCode), total=$($fRun.Parsed.Total), passed=$($fRun.Parsed.Passed), failed=$($fRun.Parsed.Failed), errors=$($fRun.Parsed.Errors), skipped=$($fRun.Parsed.Skipped), time=$($fRun.Parsed.DurationSec)s") -ForegroundColor $runColor
        }
    }
    finally {
        if ($headBackedUp -and (Test-Path -LiteralPath $headBackupDir)) {
            try {
                if (Test-Path -LiteralPath $liveBuildDir) {
                    Remove-QaDirectorySafe -Path $liveBuildDir
                }
            }
            catch {
                # Best-effort clear of overlay/partial build dir before restoring pristine HEAD backup.
            }

            Move-QaDirectorySafe -SourceDir $headBackupDir -DestinationDir $liveBuildDir
            $headBackedUp = $false
        }
    }

    $allFixedPassed = ($fixedRuns.Count -gt 0) -and (@($fixedRuns | Where-Object { $_.exitCode -ne 0 -or $_.failed -gt 0 -or $_.errors -gt 0 -or $_.skipped -gt 0 -or $_.passed -le 0 -or $_.parseError }).Count -eq 0)
    $fixedDeterministic = Test-QaFixedRunsDeterministic -FixedRuns @($fixedRuns)
    $testCountParity = ($unfixedRun.Parsed.Total -gt 0) -and ($fixedRuns.Count -gt 0) -and ($unfixedRun.Parsed.Total -eq $fixedRuns[0].total)
    if (-not $testCountParity) {
        Write-Host "WARNING: Test count mismatch between unfixed ($($unfixedRun.Parsed.Total)) and fixed ($($fixedRuns[0].total)) runs." -ForegroundColor Red
    }
    $firstFixedSig = if ($fixedRuns.Count -gt 0 -and $null -ne $fixedRuns[0].signature) { [string]$fixedRuns[0].signature } else { '' }
    $firstFixedOutcomes = @(if ($fixedRuns.Count -gt 0 -and $null -ne $fixedRuns[0].testOutcomes) { @($fixedRuns[0].testOutcomes) })
    $unfixedFaultsCovered = Test-QaUnfixedFaultsCoveredByFixed -UnfixedFailures @($unfixedRun.Parsed.Failures) -FixedSignature $firstFixedSig -FixedTestOutcomes $firstFixedOutcomes
    if (-not $unfixedFaultsCovered) {
        Write-Host 'WARNING: One or more unfixed failure/error test IDs are not covered by passing tests in fixed run 1.' -ForegroundColor Red
    }
    $verified = $unfixedFailed -and $testCountParity -and $allFixedPassed -and $fixedDeterministic -and $unfixedFaultsCovered

    $proofObj = [ordered]@{
        verified                = $verified
        timestamp               = (Get-Date).ToString('o')
        fixCommit               = $fullSha
        fixShortSha             = $shortSha
        fixSubject              = $fixSubject
        parentCommit            = $parentSha
        touchedApplicationFiles = @($touchedEntries | ForEach-Object { "$($_.Status) $($_.Path)" })
        testPath                = $TestPath
        filter                  = $Filter
        repeatFixed             = $RepeatFixed
        allowUnfixedError       = [bool]$AllowUnfixedError
        expectedErrorPattern    = $ExpectedErrorPattern
        testCountParity         = $testCountParity
        unfixedFaultsCovered    = $unfixedFaultsCovered
        phpVersion              = $phpVersion
        mariaDbVersion          = $mariaDbVersion
        unfixed                 = [ordered]@{
            exitCode            = $unfixedRun.ExitCode
            expectedFailure     = $true
            actualFailed        = $unfixedFailed
            errorPatternMatched = $unfixedErrorPatternMatched
            total               = $unfixedRun.Parsed.Total
            passed              = $unfixedRun.Parsed.Passed
            failed              = $unfixedRun.Parsed.Failed
            errors              = $unfixedRun.Parsed.Errors
            skipped             = $unfixedRun.Parsed.Skipped
            durationSec         = $unfixedRun.Parsed.DurationSec
            junitFile           = $unfixedJunit
            parseError          = $unfixedRun.Parsed.ParseError
            parseErrorMessage   = $unfixedRun.Parsed.ParseErrorMessage
            failures            = @($unfixedRun.Parsed.Failures)
            outputExcerpt       = $unfixedRun.OutputExcerpt
        }
        fixed                   = [ordered]@{
            allPassed     = $allFixedPassed
            deterministic = $fixedDeterministic
            runs          = @($fixedRuns | ForEach-Object {
                [ordered]@{
                    run               = $_.run
                    exitCode          = $_.exitCode
                    total             = $_.total
                    passed            = $_.passed
                    failed            = $_.failed
                    errors            = $_.errors
                    skipped           = $_.skipped
                    durationSec       = $_.durationSec
                    signature         = $_.signature
                    testOutcomes      = @($_.testOutcomes)
                    junitFile         = $_.junitFile
                    parseError        = $_.parseError
                    parseErrorMessage = $_.parseErrorMessage
                }
            })
            outputExcerpt = $lastFixedExcerpt
        }
    }

    $outParent = Split-Path -Parent $OutputJson
    if (-not [string]::IsNullOrWhiteSpace($outParent)) {
        New-Item -ItemType Directory -Path $outParent -Force | Out-Null
    }
    $safeProofObj = Protect-QaObjectSecrets -InputObject $proofObj -Secrets @($DbPassword)
    $safeProofJson = $safeProofObj | ConvertTo-Json -Depth 8
    [System.IO.File]::WriteAllText($OutputJson, $safeProofJson, [System.Text.UTF8Encoding]::new($false))
    Write-Host "Proof JSON written: $OutputJson" -ForegroundColor Cyan

    if (-not $verified) {
        try {
            $dumpList = if ($dbReady) { @($TestDbName) } else { @() }
            $mariaDiagInfo = Resolve-QaMariaDbFailureDiagLogs -TmpRoot $defaults.TmpRoot -DbPort $DbPort -MariaDbHandle $mariaDbHandle -Attempted $mariaDbAttempted -AttemptedAtUtc $mariaDbAttemptedAtUtc
            $savedArtifactDir = Save-QaFailureArtifacts `
                -RepoRoot $repoRoot `
                -RunId "repro-$shortSha-$runId" `
                -JunitFiles @($allJunitFiles) `
                -ConsoleLogPath $consoleLogPath `
                -MariaDbErrorLog $mariaDiagInfo.ErrorLog `
                -ExtraFiles @($mariaDiagInfo.ExtraFiles) `
                -ExtraLogDirs $(if ($reproSnapshotLogDirs.Count -gt 0) { @($reproSnapshotLogDirs) } else { @((Join-Path $buildTestDir 'data\logs')) }) `
                -Toolchain $toolchain `
                -DbHost $DbHost `
                -DbPort $DbPort `
                -DbUser $DbUser `
                -DbPassword $DbPassword `
                -RedactSecrets @($DbPassword) `
                -DumpDatabases $dumpList `
                -Metadata @{ fixCommit = $fullSha; testPath = $TestPath; filter = $Filter }
            $artifactsSaved = $true
            Write-Host "Failure artifacts saved: $savedArtifactDir" -ForegroundColor Yellow
        }
        catch {
            # Best effort artifact capture.
        }
    }

    if (-not [string]::IsNullOrWhiteSpace($ReportPath)) {
        $allowErrFlags = if ($AllowUnfixedError) {
            " -AllowUnfixedError -ExpectedErrorPattern '$($ExpectedErrorPattern -replace "'", "''")'"
        }
        else {
            ''
        }
        $reportParams = @{
            JunitFiles     = @($fixedJunitFiles)
            ProofJson      = @($OutputJson)
            OutputPath     = $ReportPath
            Command        = "pwsh -File scripts/qa/verify-repro.ps1 -FixCommit $shortSha -TestPath $TestPath$(if ($Filter) { " -Filter $Filter" })$allowErrFlags -RepeatFixed $RepeatFixed"
            PhpVersion     = $phpVersion
            MariaDbVersion = $mariaDbVersion
            RedactSecrets  = @($DbPassword)
        }
        if (-not [string]::IsNullOrWhiteSpace($savedArtifactDir)) {
            $reportParams.ArtifactDir = $savedArtifactDir
        }
        if (-not $verified) {
            $reportParams.OverallStatusOverride = 'FAIL'
        }
        & (Join-Path $PSScriptRoot 'generate-report.ps1') @reportParams
    }

    Write-Host ''
    Write-Host ("Commit-Gate Proof Verdict for $shortSha : " + $(if ($verified) { "VERIFIED (Unfixed FAILED, Fixed ${RepeatFixed}x PASS deterministic)" } else { 'FAILED' })) -ForegroundColor $(if ($verified) { 'Green' } else { 'Red' })
}
finally {
    if (-not $verified -and -not $artifactsSaved) {
        try {
            $dumpList = if ($dbReady) { @($TestDbName) } else { @() }
            $mariaDiagInfo = Resolve-QaMariaDbFailureDiagLogs -TmpRoot $defaults.TmpRoot -DbPort $DbPort -MariaDbHandle $mariaDbHandle -Attempted $mariaDbAttempted -AttemptedAtUtc $mariaDbAttemptedAtUtc
            $art = Save-QaFailureArtifacts `
                -RepoRoot $repoRoot `
                -RunId "repro-$shortSha-$runId" `
                -JunitFiles @($allJunitFiles) `
                -ConsoleLogPath $consoleLogPath `
                -MariaDbErrorLog $mariaDiagInfo.ErrorLog `
                -ExtraFiles @($mariaDiagInfo.ExtraFiles) `
                -ExtraLogDirs $(if ($reproSnapshotLogDirs.Count -gt 0) { @($reproSnapshotLogDirs) } else { @((Join-Path $buildTestDir 'data\logs')) }) `
                -Toolchain $toolchain `
                -DbHost $DbHost `
                -DbPort $DbPort `
                -DbUser $DbUser `
                -DbPassword $DbPassword `
                -RedactSecrets @($DbPassword) `
                -DumpDatabases $dumpList `
                -Metadata @{ fixCommit = $fullSha; testPath = $TestPath; filter = $Filter }
            Write-Host "Failure artifacts saved: $art" -ForegroundColor Yellow
        }
        catch {
            # Best effort artifact capture.
        }
    }

    if ($null -ne $mariaDbHandle) {
        try {
            Stop-QaMariaDb -Handle $mariaDbHandle
        }
        catch {
            Write-Host "[WARN] Could not stop isolated QA MariaDB cleanly: $(Protect-QaSecretText -Text $_.Exception.Message -Secrets @($DbPassword))" -ForegroundColor Yellow
        }
    }

    if (Test-Path -LiteralPath $unfixedDir) {
        try {
            Remove-QaDirectorySafe -Path $unfixedDir
        }
        catch {
            # Best-effort cleanup of temporary unfixed directory.
        }
    }
    if (Test-Path -LiteralPath $cleanHeadDir) {
        try {
            Remove-QaDirectorySafe -Path $cleanHeadDir
        }
        catch {
            # Best-effort cleanup of temporary scrubbed clean-HEAD directory.
        }
    }
    if (Test-Path -LiteralPath $buildTestDir) {
        try {
            Remove-QaDirectorySafe -Path $buildTestDir
        }
        catch {
            # Best-effort cleanup of run-scoped build/test directory.
        }
    }
    if (-not $headBackedUp -and (Test-Path -LiteralPath $headBackupDir)) {
        try {
            Remove-QaDirectorySafe -Path $headBackupDir
        }
        catch {
            # Best-effort cleanup of temporary HEAD backup directory.
        }
    }
    elseif ($headBackedUp -and (Test-Path -LiteralPath $headBackupDir)) {
        Write-Host "[WARN] Preserved HEAD build backup because restoration did not complete: $headBackupDir" -ForegroundColor Yellow
    }

    if ($null -ne $liveBuildLock) {
        Exit-QaLiveBuildLock -LockHandle $liveBuildLock
        $liveBuildLock = $null
    }

    foreach ($k in $envKeysToSave) {
        [Environment]::SetEnvironmentVariable($k, $savedEnv[$k], 'Process')
    }
}

exit $(if ($verified) { 0 } else { 1 })
