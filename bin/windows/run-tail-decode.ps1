<#
.SYNOPSIS
    Runs one bounded ffmpeg tail-decode probe and prints its combined output.

.DESCRIPTION
    The Windows watchdog for App\Library\FileUse\MediaCompletenessInspector.
    Windows has no timeout(1), and this probe's input is BY DEFINITION a file that
    may be damaged — a broken container can park a demuxer indefinitely, and one
    stuck probe holds a batch item.

    ffmpeg reports the decoded-bytes summary and the empty-output marker on
    stderr, so this script keeps it, and ffmpeg takes arguments on both sides of -i.

    Prints stdout and stderr together, because the caller reads them as one
    stream. On timeout it prints $TimeoutMarker and exits 124, matching the POSIX
    branch's timeout(1) convention.
#>
param(
    [Parameter(Mandatory = $true)][string]$Binary,
    [Parameter(Mandatory = $true)][string]$TargetPath,
    # The formats ffmpeg may read the file as, which App\Core\Process\ToolInputFormats lists.
    [Parameter(Mandatory = $true)][string]$Formats,
    [int]$TimeoutSeconds = 20,
    [string]$TimeoutMarker = '__TAIL_DECODE_TIMEOUT__',
    # Seconds after the start of the file's clock to decode from, in place of the last second,
    # for an MKV whose length counts from 0 of a clock that starts far from it.
    [string]$SeekSeconds = ''
)

$ErrorActionPreference = 'Stop'

<#
    Hand the caller UTF-8, whatever codepage this machine's console runs. ffmpeg writes UTF-8, and
    this script echoes it through PowerShell's stdout, which encodes with
    [Console]::OutputEncoding (OEM 437 on a stock install). Non-ASCII in a media
    path or a stream title would otherwise reach PHP as lone high bytes.

    Guarded: a host with no console can refuse the assignment, and a probe that
    still runs beats one that dies over an encoding.
#>
try {
    $utf8NoBom = New-Object System.Text.UTF8Encoding $false
    [Console]::OutputEncoding = $utf8NoBom
    $OutputEncoding = $utf8NoBom
} catch {
}

<#
    Windows command-line quoting, per the CommandLineToArgvW rules: a run of
    backslashes is doubled only when it precedes the closing quote or an embedded
    quote. Media paths routinely contain spaces, brackets and apostrophes, and one
    mis-quoted path silently probes the wrong file — or no file, which would read
    as "incomplete" and defer a perfectly good file forever.
#>
function ConvertTo-QuotedArgument {
    param([string]$Value)

    $quoted = '"'
    $pendingBackslashes = 0

    foreach ($char in $Value.ToCharArray()) {
        if ($char -eq '\') {
            $pendingBackslashes++
            continue
        }
        if ($char -eq '"') {
            $quoted += '\' * ($pendingBackslashes * 2 + 1) + '"'
            $pendingBackslashes = 0
            continue
        }
        $quoted += '\' * $pendingBackslashes + $char
        $pendingBackslashes = 0
    }

    $quoted += '\' * ($pendingBackslashes * 2)

    return $quoted + '"'
}

# Start-Process cannot capture output without files, and the two streams need
# separate handles — redirecting both to one path fails on Windows PowerShell.
$outFile = [System.IO.Path]::GetTempFileName()
$errFile = [System.IO.Path]::GetTempFileName()

try {
    # The backwards seek the whole design rests on: cost tracks process
    # startup rather than file size, unlike a forward scan to an offset.
    $seek = if ($SeekSeconds -eq '') { @('-sseof', '-1') } else { @('-ss', $SeekSeconds) }
    $argv = (@(
        '-hide_banner',
        # ffmpeg reads the parent's stdin unless told not to; a probe launched
        # from a worker would otherwise block on it forever.
        '-nostdin'
    ) + $seek + @(
        '-format_whitelist', $Formats,
        '-i', (ConvertTo-QuotedArgument $TargetPath),
        '-f', 'null', '-'
    )) -join ' '

    $proc = Start-Process -FilePath $Binary -ArgumentList $argv -PassThru -NoNewWindow `
                          -RedirectStandardOutput $outFile -RedirectStandardError $errFile

    if (-not $proc.WaitForExit($TimeoutSeconds * 1000)) {
        <#
            taskkill /T /F rather than $proc.Kill($true): the tree-killing overload
            is .NET Core 3.0+, and Windows PowerShell 5.1 runs on .NET Framework,
            where it throws. A swallowed throw here is the worst outcome — this
            script would report the timeout while the process kept running and held
            the redirected handles open, blocking the caller for the full natural
            runtime. A timeout that reports success and hangs anyway is worse than
            no timeout at all.
        #>
        try {
            & taskkill.exe /PID $proc.Id /T /F 2>$null | Out-Null
        } catch {
            try { $proc.Kill() } catch { }
        }

        Write-Output $TimeoutMarker
        exit 124
    }

    # stderr second: the caller scans the combined text for markers, so order is
    # immaterial, but keeping stdout first matches the POSIX `2>&1` branch.
    # -Encoding UTF8 on both, because ffmpeg writes UTF-8 and Get-Content's default
    # on Windows PowerShell 5.1 is the ANSI codepage — which would mojibake a
    # Japanese stream title before it ever reached the encoding fix above.
    # -Tail, because a damaged file can bring a warning per packet, and the summary comes last.
    if (Test-Path $outFile) { Get-Content -LiteralPath $outFile -Tail 500 -Encoding UTF8 -ErrorAction SilentlyContinue }
    if (Test-Path $errFile) { Get-Content -LiteralPath $errFile -Tail 500 -Encoding UTF8 -ErrorAction SilentlyContinue }

    exit $proc.ExitCode
}
finally {
    foreach ($f in @($outFile, $errFile)) {
        if (Test-Path $f) { Remove-Item -LiteralPath $f -Force -ErrorAction SilentlyContinue }
    }
}
