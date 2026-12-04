<#
.SYNOPSIS
    Build or upload one of the three websites, tabularr.com, presets.tabularr.com, and
    feedback.tabularr.com, and show the command each step runs.

.DESCRIPTION
    The commands that build and upload the websites are easy to forget, so this asks which
    website and what to do, in whole sentences, and runs the one command that does it. It
    prints that command before it runs it, so the next time it can be typed by hand. It adds
    nothing of its own: every choice runs one of these, from the repository root, whatever
    folder this file was opened from.

      php site/bin/build-release.php --out=DIR [--preview]     builds tabularr.com
      php presets/bin/build.php --out=DIR [--preview]          builds presets.tabularr.com
      php feedback/bin/build.php --out=DIR [--preview]         builds feedback.tabularr.com
      php tools/upload-website.php WEBSITE [--dry-run]         uploads a website and makes it live
      php tools/upload-website.php WEBSITE status|check|rollback

    site/README.md describes them under "Building a release tree" and "Uploading the
    websites", with the forms this menu leaves out, such as --stage, switch, and probe.

    A build writes into a new folder under site/build/, named for the website, the date, and
    the time, because every builder refuses a folder that already holds files. site/build/ is
    ignored by git, so a build leaves the checkout clean.

    An upload and a rollback change the live website, so each waits for the answer yes and
    does nothing on any other answer. Before an upload or a release build, the checkout is
    shown when it has changed files or is not on master, because the build refuses a release
    from such a checkout before it writes or sends anything.

    The upload command reads each website's host from ~\.tabularr\website-upload.json, or from
    the file TABULARR_UPLOAD_CONFIG names. This passes it no other file.

.PARAMETER Website
    site, presets, or feedback. Omit it to be asked.

.PARAMETER Action
    build, dry-run, upload, status, check, or rollback. Omit it to be asked.

.PARAMETER Release
    With -Action build, builds a release, which the builder refuses from a checkout that has
    changed files or is not on master. Without it a build is a preview, which builds from any
    checkout and records in its data/release.json why it is not a release. The menu asks.

.PARAMETER DryRun
    Adds --dry-run to the upload command of the choice, so it prints each step and every remote
    command without connecting. A build connects to nothing, so it takes no -DryRun.

.EXAMPLE
    deploy\website.ps1
    Asks which website and what to do.

.EXAMPLE
    deploy\website.ps1 -Website presets -Action upload -DryRun

.NOTES
    Double-clicking deploy\website.cmd runs this with the menu and keeps the window open.
#>
[CmdletBinding()]
param(
    [ValidateSet('site', 'presets', 'feedback')]
    [string] $Website,
    [ValidateSet('build', 'dry-run', 'upload', 'status', 'check', 'rollback')]
    [string] $Action,
    [switch] $Release,
    [switch] $DryRun
)

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot

function Write-Say([string] $message) { Write-Host "  $message" }
function Write-Command([string] $message) { Write-Host "    $message" -ForegroundColor Cyan }
function Write-Warn([string] $message) { Write-Host "  $message" -ForegroundColor Yellow }
function Write-Bad([string] $message) { Write-Host "  $message" -ForegroundColor Red }

$titles = @{
    'site'     = 'tabularr.com'
    'presets'  = 'presets.tabularr.com'
    'feedback' = 'feedback.tabularr.com'
}
$builders = @{
    'site'     = 'site/bin/build-release.php'
    'presets'  = 'presets/bin/build.php'
    'feedback' = 'feedback/bin/build.php'
}

# A numbered question. The answer is the value of the line chosen, the first line when the
# answer is empty and -Default is given, and the script stops when the answer is no number shown.
function Read-Choice([string] $question, [object[]] $options, [switch] $Default) {
    Write-Host ''
    Write-Say $question
    Write-Host ''
    for ($i = 0; $i -lt $options.Count; $i++) {
        Write-Host "    $($i + 1)  $($options[$i].Text)"
    }
    Write-Host ''
    $prompt = '  Type its number and press Enter'
    if ($Default) { $prompt = '  Type its number and press Enter, or press Enter alone for 1' }
    $answer = "$(Read-Host $prompt)".Trim()
    if ($answer -eq '' -and $Default) { $answer = '1' }
    $number = 0
    if (-not [int]::TryParse($answer, [ref] $number) -or $number -lt 1 -or $number -gt $options.Count) {
        Write-Bad "'$answer' is not one of the numbers, so nothing was run."
        exit 2
    }
    return $options[$number - 1].Value
}

# The answer yes, whatever its case and the spaces around it, and nothing else, so an empty
# answer, the end of the input, and every other word stop the step.
function Read-Yes([string] $prompt) {
    $answer = Read-Host $prompt
    return ("$answer".Trim() -eq 'yes')
}

# Before an upload or a release build: the checkout's changed files and its branch, because the
# builder refuses a release from a checkout that has either.
# $what names the step, such as "this build", and $before says what the refusal comes before.
function Show-ReleaseCheckout([string] $what, [string] $before) {
    if (-not (Get-Command git -CommandType Application -ErrorAction SilentlyContinue)) {
        Write-Warn "git was not found on the PATH, so the checkout could not be read. The build reads the checkout with git as well, so install Git for Windows from https://git-scm.com/download/win."
        return
    }
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $changes = @(& git -C $repoRoot status --short 2>$null)
        $branch = "$(& git -C $repoRoot rev-parse --abbrev-ref HEAD 2>$null)".Trim()
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($changes.Count -gt 0) {
        Write-Host ''
        Write-Warn "The checkout has changed files, and the build refuses a release from a checkout with changed files, so $what would stop $before. Commit or undo these changes first:"
        Write-Host ''
        foreach ($line in $changes) { Write-Host "    $line" -ForegroundColor Yellow }
    }
    if ($branch -ne '' -and $branch -ne 'master') {
        Write-Host ''
        Write-Warn "The checkout is on the branch $branch, and a release is built only from master, so $what would stop as well."
    }
}

# Shows the command and the folder it runs from, then runs it there. The command's exit code is
# left in $LASTEXITCODE, and its output goes straight to the window. The error preference is
# Continue while it runs, because Windows PowerShell turns each line a native command writes to
# standard error into an error record when its own standard error is redirected, and Stop would
# end this script at the builder's first line of progress.
function Invoke-Php([string[]] $arguments) {
    Write-Host ''
    Write-Say "From the folder $repoRoot, this runs:"
    Write-Host ''
    Write-Command "php $($arguments -join ' ')"
    Write-Host ''
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & $script:php @arguments
    } finally {
        $ErrorActionPreference = $previous
    }
}

function Show-Result([int] $code) {
    Write-Host ''
    if ($code -eq 0) {
        Write-Say 'The command finished.'
    } else {
        Write-Bad "The command stopped with exit code $code, and the lines above this one say why."
    }
}

# php comes first, because every choice runs it.
$phpCommand = Get-Command php -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
if (-not $phpCommand) {
    Write-Bad 'php was not found on the PATH, and every choice here runs it. Install PHP 8.5 for Windows from https://windows.php.net/download, unpack it into a folder such as C:\php, and add that folder to the PATH.'
    exit 1
}
$script:php = $phpCommand.Source

if ([string]::IsNullOrWhiteSpace($Website)) {
    $Website = Read-Choice 'Which website?' @(
        @{ Text = 'tabularr.com, the project website'; Value = 'site' },
        @{ Text = 'presets.tabularr.com, the preset website'; Value = 'presets' },
        @{ Text = 'feedback.tabularr.com, the feedback website'; Value = 'feedback' }
    )
}
$title = $titles[$Website]

$askedForBuild = $false
if ([string]::IsNullOrWhiteSpace($Action)) {
    $Action = Read-Choice "What would you like to do with $($title)?" @(
        @{ Text = 'Build it only, to look at it. Nothing is uploaded.'; Value = 'build' },
        @{ Text = 'Show what an upload would do, without connecting to the host.'; Value = 'dry-run' },
        @{ Text = 'Upload it and make it live.'; Value = 'upload' },
        @{ Text = 'Show which upload is live, and which one a rollback goes back to.'; Value = 'status' },
        @{ Text = 'Check the live website.'; Value = 'check' },
        @{ Text = 'Go back to the upload that was live before the live one.'; Value = 'rollback' }
    )
    $askedForBuild = ($Action -eq 'build')
}

if ($Action -eq 'build' -and $DryRun) {
    Write-Bad 'A build connects to nothing, so it has no dry run. Leave -DryRun out.'
    exit 2
}

if ($askedForBuild) {
    $Release = Read-Choice 'Is this build meant to be a release?' -Default @(
        @{ Text = 'No, it is a preview to look at. It builds from any checkout, and its data/release.json says why it is not a release.'; Value = $false },
        @{ Text = 'Yes, it is a release. It builds only from master, with no changed files.'; Value = $true }
    )
}

Push-Location -LiteralPath $repoRoot
try {
    if ($Action -eq 'build') {
        $out = "site/build/$Website-$(Get-Date -Format 'yyyyMMdd-HHmmss')"
        $arguments = @($builders[$Website], "--out=$out")
        if ($Release) {
            Show-ReleaseCheckout 'this build' 'before it writes anything'
        } else {
            $arguments += '--preview'
        }
        Invoke-Php $arguments
        $code = $LASTEXITCODE
        Show-Result $code
        if ($code -eq 0) {
            $folder = Join-Path $repoRoot ($out -replace '/', '\')
            Write-Say "The build wrote $title into the folder $folder, and its web root, the folder a host serves, is $folder\public."
        } elseif ($Release) {
            Write-Say 'A preview builds from any checkout. To build one, answer 1 to the question whether the build is a release, or leave -Release out.'
        }
        exit $code
    }

    $hosts = $env:TABULARR_UPLOAD_CONFIG
    if ([string]::IsNullOrWhiteSpace($hosts)) {
        $hosts = Join-Path $env:USERPROFILE '.tabularr\website-upload.json'
    } else {
        Write-Host ''
        Write-Warn "TABULARR_UPLOAD_CONFIG is set, so the upload command reads the hosts from $hosts instead of the file in your user folder."
    }
    if (-not (Test-Path -LiteralPath $hosts -PathType Leaf)) {
        Write-Host ''
        Write-Bad "There is no file $hosts, which names each website's host, so nothing was run. site/README.md says how to write it, under ""First-time setup"" in ""Uploading the websites""."
        exit 1
    }

    $arguments = @('tools/upload-website.php', $Website)
    switch ($Action) {
        'dry-run' { $arguments += '--dry-run' }
        'upload' { }
        default { $arguments += $Action }
    }
    if ($DryRun -and $Action -ne 'dry-run') { $arguments += '--dry-run' }

    if ($Action -eq 'upload') {
        Show-ReleaseCheckout 'this upload' 'before anything is sent'
        Write-Host ''
        if ($DryRun) {
            Write-Say "This is a dry run of the upload of $title, so the command prints each step and every remote command, and connects to nothing."
        } else {
            Write-Say "This builds $title, sends it to its host, checks it there, and makes it the live website."
        }
        Write-Say "The command it runs is: php $($arguments -join ' ')"
        Write-Host ''
        if (-not (Read-Yes "  Type yes to upload $title and make it live")) {
            Write-Say 'Nothing was uploaded, because the answer was not yes.'
            exit 0
        }
    }
    if ($Action -eq 'rollback') {
        Write-Host ''
        if ($DryRun) {
            Write-Say "This is a dry run of the rollback of $title, so the command prints each step and every remote command, and connects to nothing."
        } else {
            Write-Say "This makes the upload that was live on $title before the live one live again, and sets the live one aside. The choice that shows which upload is live also shows which one this goes back to."
        }
        Write-Say "The command it runs is: php $($arguments -join ' ')"
        Write-Host ''
        if (-not (Read-Yes "  Type yes to go back to the earlier upload of $title")) {
            Write-Say 'Nothing was changed, because the answer was not yes.'
            exit 0
        }
    }

    Invoke-Php $arguments
    $code = $LASTEXITCODE
    Show-Result $code
    exit $code
} finally {
    Pop-Location
}
