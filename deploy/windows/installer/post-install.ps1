<#
.SYNOPSIS
    Finish a Tabularr install: create the data root, render the Caddyfile, register
    whichever supervisor this install uses, open the firewall.

.DESCRIPTION
    Run by the Inno Setup installer after the files are in place, and safe to re-run by hand
    when any of it needs redoing.

    The order matters. Rendering the Caddyfile happens on this machine because it embeds
    absolute paths, and before the service starts because the service is what reads it.

    config.json is created here rather than shipped, which is the distinction the app makes
    at first boot: it lives inside the data root and is per-machine, and a shipped one
    carries one machine's db_dir onto another. This step triggers the app's own seeding from
    src\Config\.config.json.template.

    The Caddyfile serves the directory this code runs from, which CaddyfileSettingsFactory
    resolves at render time, so it points at {app} without the installer writing a path into
    a config file.

    It exits 0 on success and 3 when the install is complete but a port the app needs is held
    by another program. The installer reports exit 3 as a warning, because the supervisor is
    registered and the app starts once the port is free. Any other failure throws.

.PARAMETER AppDir
    Where the app was installed.

.PARAMETER DataDir
    The data root. The installer passes %ProgramData%\Tabularr.

.PARAMETER Port
    TCP port to open in the firewall when config.json names none this script can read. The rule
    follows server.port in config.json, so a port a person changed is the one opened, and the rule
    an earlier run added moves to it. The installer passes 7676, the default of server.port.

.PARAMETER Tools
    Comma-separated external-tool packages to download and install: ffmpeg, mediainfo and
    mkvtoolnix. Empty installs none. The installer passes whichever checkboxes were checked,
    and a hand re-run passes nothing and leaves the tools alone.

    This step is non-fatal and runs before the service is started. It is non-fatal because a
    machine with no internet during setup still has to finish with a working app, and the
    same tools are one click away in Settings. It runs before the service because
    App\Core\Process\ToolAvailability caches all six tool locations under
    CacheNamespace::CONFIG_GLOBAL, a namespace nothing bumps but a config.json write, so a
    running app that answers one request while the download is still going caches the tool
    as absent in a long-lived FrankenPHP worker and keeps reporting it.

    These are installed with --skip-system-provided, so a package the machine already
    provides is left alone. -ForceTools is the other half of that.

.PARAMETER ForceTools
    The same list, for packages to install EVEN IF this machine already provides them.

    The distinction is the user's explicit choice. -Tools carries --skip-system-provided
    because those checkboxes are checked by default, and a default that downloads 68 MB over
    three working tools, and then shadows them because discovery prefers a managed copy over
    anything on PATH, is not a default anyone chose. The wizard detects what is already here
    and unchecks it, so a box checked afterwards was checked on purpose, and passing that
    through -Tools would discard it.

.PARAMETER ToolReport
    A file that gets the name of every tool that did not install, one a line, for Setup's last
    page. Empty writes none.

.PARAMETER Shape
    How the Server is supervised on this machine.

    `service`, the default, registers the Windows service. It starts at boot, runs whether
    or not anyone is signed in, and lives in a logon session of its own, which is why it
    cannot see a mapped or virtual drive letter whichever account it runs as.

    `desktop` registers a per-user, triggerless scheduled task instead, so the Server runs
    inside that user's session and sees every drive and mount that session has, such as
    RaiDrive, an rclone mount or the Google Drive client. The task has no trigger, and the
    Startup shortcut -StartAtLogon writes is what starts the Server at sign-in. The user
    turns that off in Settings > Desktop. The trade is that the account gains access to the
    data root. See docs/NETWORK_STORAGE.md.

    docs/DESKTOP.md "Install shapes" describes the shapes, and deploy/windows/README.md argues
    the sign-in default under "Why on-by-default is right".

.PARAMETER LogonUser
    Required with `-Shape desktop`. It is the account whose session the Server runs in,
    qualified as MACHINE\user or DOMAIN\user, and it is the account the person signs in
    with rather than the one that approved the UAC prompt for this installer.

.PARAMETER ControlUser
    With `-Shape service`, the account granted the right to start, stop and query the service
    without elevation, so its tray icon works with no UAC prompt. setup.exe passes the user
    signed in to the session it runs in. install-service.ps1's -ControlUser says what the
    grant holds and how it survives an update.

.PARAMETER StartAtLogon
    Write that user's "start Tabularr Server when I sign in" Startup shortcut.

    A fresh Desktop install passes this, because the Server starts at sign-in unless the
    user says otherwise. So does the upgrade from the older logon mode, whose task carried a
    logon trigger, and the single upgrade from a build that predates the default. An
    existing Desktop install preserves the shortcut itself, including its absence when the
    user has turned the setting off.

.PARAMETER NewDesktopInstall
    The Desktop shape was not installed before this run, so writing the Startup shortcut also
    clears Windows' own switch for it. An update leaves that switch as the user set it.

.PARAMETER OpenFirstPage
    In the Desktop shape, start the Server once, ask it for its first page, and stop it again, so
    Microsoft Defender reads the new files that page needs while Setup's progress shows rather than in
    front of the person. setup.exe passes it for every Desktop Setup that Tabularr did not start
    itself, because an update Tabularr started starts the Server again and asks for the page itself.
    open-desktop-first-page.ps1 holds the step.

.PARAMETER SkipFirewall
    Do not touch the firewall.

.PARAMETER ClaimCode
    Make a new install ask for a claim code before anyone can use it, which provisioning mints
    only when it creates config.json. setup.exe passes it when it runs with /CLAIMCODE. Without
    it a new install asks for none, unless TABULARR_CLAIM_CODE is set in the environment, and the
    first person who opens Tabularr sets up its sign-in in Setup.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)] [string] $AppDir,
    [Parameter(Mandatory = $true)] [string] $DataDir,
    [int] $Port = 7676,
    [string] $Tools = '',
    [string] $ForceTools = '',
    [string] $ToolReport = '',
    [ValidateSet('service', 'desktop')] [string] $Shape = 'service',
    [string] $LogonUser = '',
    [string] $ControlUser = '',
    [switch] $StartAtLogon,
    [switch] $NewDesktopInstall,
    [switch] $OpenFirstPage,
    [switch] $SkipFirewall,
    [switch] $ClaimCode
)

$ErrorActionPreference = 'Stop'
. (Join-Path $AppDir 'deploy\windows\startup-issue.ps1')

function Write-Log([string] $message) {
    Write-Host "[post-install] $message"
}

# A step that fails ends the install with nothing registered to run the app. Its reason goes to
# startup-issue.txt, which Setup's dialog, the window, and the tray show. Before the folder for it is
# ready below, a failure has only Setup's log.
$script:issueFolderReady = $false
trap {
    $_ | Out-String | Write-Host
    if ($script:issueFolderReady) {
        Write-StartupIssue $DataDir $_.Exception.Message | Out-Null
    }
    try { Stop-Transcript | Out-Null } catch { }
    exit 1
}

# The arrow of a settings path in a log line. PowerShell 5.1 reads this file as ANSI, so the
# character cannot be written literally.
$settingsArrow = [char]0x2192

# The Desktop shape runs the Server as a named account, so it has to be told which. It is
# checked before anything is created, so a bad combination stops the run rather than leaving
# a configured machine with nothing supervising it.
$isDesktopShape = ($Shape -eq 'desktop')
if ($isDesktopShape -and [string]::IsNullOrWhiteSpace($LogonUser)) {
    throw "-LogonUser is required with -Shape desktop`: that shape runs the Server inside a named user's session, and nothing else can tell us whose."
}

$frankenPhp = Join-Path $AppDir 'runtime\frankenphp\frankenphp.exe'
# php.exe runs the background runner, the task workers, and the scans.
$php        = Join-Path $AppDir 'runtime\frankenphp\php.exe'
$winSw      = Join-Path $AppDir 'runtime\winsw\winsw.exe'
# The rendered Caddyfile goes to the data root, beside the rendered php.ini. It is generated
# per machine and re-rendered at every start, so the program directory under %ProgramFiles%
# holds nothing the runtime has to write.
$caddyfile  = Join-Path $DataDir 'runtime\Caddyfile'

foreach ($required in @($frankenPhp, $winSw)) {
    if (-not (Test-Path $required)) {
        throw "This Tabularr setup is incomplete: $required is missing. Download it again."
    }
}

# The data root.
foreach ($dir in @($DataDir, (Join-Path $DataDir 'logs'), (Join-Path $DataDir 'runtime'))) {
    if (-not (Test-Path $dir)) {
        New-Item -ItemType Directory -Path $dir -Force | Out-Null
    }
}

# Lock the data root down to SYSTEM and Administrators.
#
# It holds both Mercure JWT signing keys, in config.json, the login credential, in the
# database's users table, and the auth policy. %ProgramData%'s default ACL lets every local
# account read all of that, which is enough to forge hub tokens and subscribe to live task
# events, so the inherited ACL is replaced outright. install-service.ps1 grants the service's
# own account the root again when that is not LocalSystem, an admin can still edit
# config.json elevated, and nothing legitimate reads these files as a plain user.
# lock-data-root.ps1 says what it changes, and it never changes what a link in the data root
# names. It leaves a root an earlier close finished as it is, so it is told the Desktop shape's
# account, whose grant such a root carries. Re-running this script is the documented repair
# for a damaged data root ACL. A root that is damaged, or holds a damaged config.json or
# folder, does not read as finished.
#
# It runs before the transcript starts and the notes are replayed into it below. A damaged
# data root leaves install.log unopenable, so Start-Transcript would fail, be swallowed by its
# catch, and the one run that repaired the damage would be the run with no log of having
# done it.
$aclNotes = @()
$aclAccount = @()
if ($isDesktopShape) {
    $aclAccount = @('-Account', $LogonUser)
}
$aclReport = Join-Path ([System.IO.Path]::GetTempPath()) ('tabularr-data-root-' + [guid]::NewGuid().ToString('N') + '.txt')
& powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File (Join-Path $AppDir 'deploy\windows\installer\lock-data-root.ps1') -DataDir $DataDir -Close -Report $aclReport @aclAccount
$aclExit = $LASTEXITCODE
if (Test-Path -LiteralPath $aclReport) {
    $aclNotes = @(Get-Content -LiteralPath $aclReport -Encoding UTF8 | Where-Object { $_ -ne '' })
    Remove-Item -LiteralPath $aclReport -Force -ErrorAction SilentlyContinue
}
if ($aclExit -ne 0) {
    throw "Setup did not change the data root: $($aclNotes -join ' ')"
}

# This script owns its own log rather than having the caller redirect into one.
#
# Wrapping it in `powershell -Command "& powershell -File ... *> log"` to capture the output
# does not survive the outer parse: `C:\Program Files\...` splits at the space and
# PowerShell reports "Processing -File 'C:\Program' failed", so the step fails for a reason
# that has nothing to do with what it does. Owning the transcript keeps the caller's
# invocation to a plain -File with one quoted argument, which is the shape that works
# everywhere else in this deployment.
$transcript = Join-Path $DataDir 'logs\install.log'
try { Start-Transcript -Path $transcript -Force | Out-Null } catch { }

Write-Log "data root ready at $DataDir"
foreach ($note in $aclNotes) { Write-Log $note }

# The startup problem's folder, the one place in the data root local users may read. The close
# above reset its entry, and every later Write-StartupIssue writes into it.
foreach ($note in @(Initialize-StartupIssueFolder $DataDir)) { Write-Log $note }
$script:issueFolderReady = $true

# Program files of an earlier version. A class one of them declares is found where the new version
# has none, so they go before anything of the new version runs. An update is complete without it, so
# it never stops one.
Write-Log 'removing program files this version does not ship'
try {
    . (Join-Path $AppDir 'deploy\windows\installer\retired-program-files.ps1')
    foreach ($note in @(Remove-TabularrRetiredFiles $AppDir)) { Write-Log $note }
} catch {
    Write-Log "warning: the program files of an earlier version were not removed: $($_.Exception.Message)"
}

# Can the bundled runtime run?
#
# Test-Path above proves the file is there and not that Windows can load it, and those are
# different failures with the same appearance from here.
#
# Measured on a clean Windows 10 VM: every subsequent step failed with `exit -1073741515`
# and nothing else. That is 0xC0000135, STATUS_DLL_NOT_FOUND, where the loader could not
# resolve an import and the process died before main(). The message names no file, because
# at that point none of this app's code has run, so what the operator saw was
# "Provisioning failed (exit -1073741515)", pointing at an innocent step.
#
# Two things produce it and the check cannot tell them apart, so the message names both: a
# missing Visual C++ runtime, which build-installer.ps1 now ships app-local, and antivirus
# having quarantined frankenphp.exe or libwatcher-c.dll.
#
# `version` rather than a PHP script, because it is Caddy's own subcommand, needs no
# php.ini, no extensions and no arguments, and exits 0. The point is to get the image
# loaded.
#
# There is no `2>&1`. PowerShell 5.1 wraps a native command's redirected stderr in
# ErrorRecords, which are terminating under 'Stop', so the redirect would kill this script
# on any runtime that printed a warning. Unredirected stderr still reaches the transcript.
# PowerShellScriptsAreAsciiOutsideCommentsTest fails the build on this line. The preference
# is lowered anyway, because `frankenphp version` writing to stderr under 'Stop' was
# terminating for composer in build-installer.ps1 even unredirected.
Write-Log 'checking the bundled runtime loads'
$previousPreference = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
$runtimeBanner = & $frankenPhp version
$runtimeExit = $LASTEXITCODE
$ErrorActionPreference = $previousPreference

if ($runtimeExit -ne 0) {
    $runtimeProblem = Get-TabularrRuntimeProblem $runtimeExit $frankenPhp $AppDir
    if ($runtimeProblem -ne '') {
        throw $runtimeProblem
    }
    throw ("The bundled PHP runtime could not start (exit $runtimeExit). Output: " +
        ($runtimeBanner -join ' '))
}
Write-Log ("runtime OK - " + (($runtimeBanner | Select-Object -First 1) -replace '\s+$', ''))

# php.ini, before anything shells out to the runtime for real work.
#
# The bundle ships no compiled-in extensions and no CA store, so a `frankenphp php-cli` call
# with no PHPRC has no curl, no sqlite3 and no way to validate a certificate.
# bin\install-tool.php below would die on an undefined curl_init() and report it as an
# ordinary PHP fatal, which reads as an application bug rather than a missing ini.
#
# It is rendered here rather than left to the service's own supervisor, which does the same
# thing before every launch through the same shared function, because the tool install runs
# before the service exists. The two callers cannot drift, because there is one renderer, in
# deploy\render-php-ini.ps1.
#
# A failed render is not fatal here, but provisioning below needs the ini, because it folds paths
# through App\Core\Utils\UnicodeLower, which calls mbstring, and the bundle has no extension
# compiled in. Without the ini provisioning fails, and the install stops there with its reason in
# the transcript. port-held.ps1 renders the ini for the provisioning that Setup's Use Port button
# runs, for the same reason. A broken ini stops the service moments later, where the failure is
# legible.
#
# A missing extension file is the one exception, and it stops Setup here with a sentence naming
# the file, because the service could not start without it either.
. (Join-Path $AppDir 'deploy\render-php-ini.ps1')
$extensionProblem = Get-TabularrPhpExtensionProblem -FrankenPhpExe $frankenPhp -AppRoot $AppDir
if ($extensionProblem -ne '') {
    throw $extensionProblem
}
$phpRc = ''
try {
    $phpRc = Initialize-TabularrPhpIni -FrankenPhpExe $frankenPhp -DataDir $DataDir -AppRoot $AppDir
    $env:PHPRC = $phpRc
} catch {
    Write-Log "warning: could not render php.ini ($($_.Exception.Message)); continuing without extensions"
}

# config.json, and this installation's secrets.
#
# One command does both halves. It seeds config.json from the bundled template and mints the
# per-install Mercure keys the template ships empty. They are per-installation secrets, so
# the template cannot carry them: every install would share one, and the subscriber key is
# the hub's access gate.
#
# There is no minting logic in this script. bin\provision.php is the single authority,
# shared with the Debian package, the Docker entrypoint and manual installs, so the shapes
# cannot drift, and a tarball install has a supported way to get keys. It is idempotent, so
# a repair or an upgrade over an existing data root leaves live keys untouched. See
# docs\PACKAGING.md "Provisioning".
#
# Two things are not to be reintroduced here: a failing render that exists only to seed
# config.json, which provisioning does properly, and a PowerShell round-trip of the whole
# document through ConvertFrom-Json, ConvertTo-Json -Depth 30 and Set-Content -Encoding
# utf8, which rewrites formatting it has no business touching and on PS 5.1 writes a UTF-8
# BOM that only survives because ConfigDocumentLoader strips one on read.
$env:TABULARR_DATA_DIR = $DataDir
# The claim code's switch, which App\Config\Deployment\ClaimCodeSwitch reads. Provisioning keeps
# it in config.json while a code waits to be entered, so the service's later starts need no variable.
if ($ClaimCode) {
    $env:TABULARR_CLAIM_CODE = '1'
}
$provision = Join-Path $AppDir 'bin\provision.php'
$render = Join-Path $AppDir 'bin\render-caddyfile.php'
$checkPort = Join-Path $AppDir 'bin\check-port.php'

# A copy of Tabularr left running from the program folder is stopped first, with the sweep that
# removing the other supervisor below runs anyway, because it holds files the next steps change.
# Provisioning deletes the live updates history, which that copy holds open, and the port check
# below reported that copy as the port's holder, kept it in the log and startup-issue.txt, and by
# the time Setup showed the dialog the copy was gone.
. (Join-Path $AppDir 'deploy\windows\stop-install-processes.ps1')
Stop-TabularrInstallProcesses -AppRoot $AppDir -LogPrefix '[post-install]'

Write-Log 'removing retired task source files'
& $frankenPhp php-cli (Join-Path $AppDir 'bin\clean-retired-task-files.php')
if ($LASTEXITCODE -ne 0) {
    throw "Tabularr's program folder was changed by hand, so the upgrade stopped (exit $LASTEXITCODE). What is wrong is in $transcript, which an administrator can open."
}

Write-Log 'provisioning this installation'
& $frankenPhp php-cli $provision
if ($LASTEXITCODE -ne 0) {
    throw "Tabularr could not prepare its settings (exit $LASTEXITCODE). The reason is in $transcript, which an administrator can open."
}

$configPath = Join-Path $DataDir 'config.json'
if (-not (Test-Path $configPath)) {
    throw "Tabularr could not create its settings file, $configPath."
}

# Is the port free?
#
# The check runs after provisioning, so config.json's server.port exists to be read, and
# before the service is registered, so a clash is caught while nothing has been wired up.
# Caddy's admin endpoint is a socket in the data root's runtime folder, so it holds no port.
#
# A held port does not stop the install, because the server waits for it. PrepareToInstall in
# tabularr.iss has already unregistered the previous supervisor by the time this runs, so stopping
# here leaves a machine with no service and no task. The rest of the install goes ahead, the report
# goes to startup-issue.txt, which the tray, the window, and the wizard all read, and the script
# exits 3 at the end. A new service then starts by itself once the port is free, and in the Desktop
# shape opening Tabularr starts it. The scripts that register either do not check the port.
#
# No --web-port is passed. config.json holds the value the Caddyfile is rendered from and
# the server binds, while -Port is this script's firewall parameter and would be the wrong
# number on a reinstall over a data root whose server.port was changed.
#
# A copy of Tabularr left running from the program folder was stopped above, so the check does not
# report it as the port's holder.
Write-Log 'checking that the port Tabularr needs is free'
$checkOutput = @(& $frankenPhp php-cli $checkPort --wait-seconds=10)
$checkExit = $LASTEXITCODE
$checkOutput | Write-Host
$portHeld = ($checkExit -eq 3)
if ($portHeld) {
    Write-StartupIssue $DataDir (($checkOutput -join [Environment]::NewLine).Trim()) | Out-Null
    Write-Log 'a port Tabularr needs is held by another program; finishing the install, and Tabularr starts once the port is free'
} else {
    Clear-StartupIssue $DataDir
}
if ($checkExit -ne 0 -and -not $portHeld) {
    # Not being able to determine it is not the same as the port being taken, and must not
    # fail an otherwise good install. The checker has logged what it could not do.
    Write-Log "port check could not complete (exit $checkExit); continuing"
}

# The Caddyfile is rendered with the shipped frankenphp, through its php-cli subcommand,
# because a freshly installed machine has no other PHP and PHP_BINARY inside it is frankenphp
# itself. See App\Core\Process\PhpCliCommand. `-f` is not a form php-cli accepts, and the
# script path is positional.
Write-Log 'rendering Caddyfile for this machine'
& $frankenPhp php-cli $render --write
if ($LASTEXITCODE -ne 0) {
    throw "Tabularr could not create the web server's settings (exit $LASTEXITCODE), so it cannot start. The reason is in $transcript, which an administrator can open."
}
if (-not (Test-Path $caddyfile)) {
    throw "Tabularr could not create the web server's settings, so it cannot start."
}

# The external media tools.
#
# They are downloaded rather than carried in setup.exe, which keeps the installer at about
# 45 MB, leaves each project's security updates with the project, and redistributes nothing.
#
# This step runs after the data root's ACLs are set and before the service is started. Both
# ends of that window matter:
#
#   - After the ACL lockdown, so <data root>\tools is created underneath a root that has
#     the right inheritable ACEs rather than inheriting whatever an earlier directory got.
#   - Before the service, because the app caches all six tool locations under CONFIG_GLOBAL
#     and nothing bumps that namespace but a config.json write. A running app that serves
#     one request mid-download caches the tool as absent in a long-lived worker and goes on
#     reporting it, so a freshly checked tool looks like it never arrived. The in-app Install
#     button bumps the namespace itself, and this CLI has no database and cannot, which is
#     why it finishes first.
#
# It is non-fatal per package and quiet about it. An offline machine still ends up with a
# working app, and the finished page and Settings both offer the same install later. The
# reason lands in this transcript, and no --log= is passed, because Start-Transcript above is
# capturing this process's output and a second copy would double every line.
$notInstalled = @()
if ($Tools -ne '' -or $ForceTools -ne '') {
    $installTool = Join-Path $AppDir 'bin\install-tool.php'
    if (-not (Test-Path $installTool)) {
        Write-Log "warning: $installTool is missing; skipping the external tools"
        $notInstalled = @(($Tools + ',' + $ForceTools) -split ',')
    } elseif ($phpRc -eq '') {
        Write-Log 'skipping the external tools: no php.ini was rendered, so the runtime has no curl to download with'
        $notInstalled = @(($Tools + ',' + $ForceTools) -split ',')
    } else {
        # One list, each entry carrying whether the machine's own copy may win. -ForceTools
        # is added second and wins a duplicate, because an explicit request to install
        # anyway is a stronger statement than the checked box that put the same name in -Tools.
        $requested = [ordered]@{}
        foreach ($package in @($Tools -split ',' | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })) {
            $requested[$package] = $true
        }
        foreach ($package in @($ForceTools -split ',' | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })) {
            $requested[$package] = $false
        }
        Write-Log ("installing external tools: " + (@($requested.Keys) -join ', '))

        foreach ($package in @($requested.Keys)) {
            # One invocation per package rather than one for all of them, so a failed
            # MediaInfo does not take FFmpeg with it and each package gets a named line in
            # the log rather than one exit code for the set.
            #
            # --data-root explicitly rather than through TABULARR_DATA_DIR. The variable is set
            # above, and naming the destination is what makes this line correct read on its
            # own. An install that resolved <app>\data would put 68 MB somewhere under
            # Program Files that the service account cannot write and nothing looks for.
            #
            # --skip-system-provided, because these checkboxes are checked by default, so on
            # a machine that already has all three the passive path would fetch 68 MB and
            # then shadow them: discovery prefers a managed copy over anything on PATH, so
            # the user's own working tools would stop being the ones in use. The flag is
            # passed only here, and a hand-run install and the in-app per-row button still
            # install on request. Each skip is logged, because the one way this goes wrong,
            # a tool on the installing user's PATH but not the machine's, where the service
            # will not see it, is fixed by one click on Settings.
            #
            # The flag is dropped for anything in -ForceTools, where the wizard showed the
            # user that the machine has this tool and they checked it anyway.
            $arguments = @("--package=$package", "--data-root=$DataDir")
            if ($requested[$package]) {
                $arguments += '--skip-system-provided'
                Write-Log "  $package ..."
            } else {
                Write-Log "  $package (installing our own copy, as asked, over the one this machine already has) ..."
            }

            try {
                & $frankenPhp php-cli $installTool @arguments
                if ($LASTEXITCODE -ne 0) {
                    Write-Log "  $package did not install (exit $LASTEXITCODE) - install it later from Settings $settingsArrow Media Tools"
                    $notInstalled += $package
                }
            } catch {
                Write-Log "  $package did not install ($($_.Exception.Message)) - install it later from Settings $settingsArrow Media Tools"
                $notInstalled += $package
            }
        }
    }
}

# The names Setup's last page gives the tools that did not arrive, as its own rows name them.
if ($ToolReport -ne '') {
    $toolNames = [ordered]@{ 'ffmpeg' = 'FFmpeg'; 'mediainfo' = 'MediaInfo'; 'mkvtoolnix' = 'MKVToolNix' }
    $named = @($toolNames.Keys | Where-Object { $notInstalled -contains $_ } | ForEach-Object { $toolNames[$_] })
    try {
        Set-Content -LiteralPath $ToolReport -Value ($named -join [Environment]::NewLine) -Encoding ASCII
    } catch {
        Write-Log "could not tell Setup which tools did not install ($($_.Exception.Message))"
    }
}

# The supervisor: a Windows service, or a per-user task.
#
# The other mode is removed first, always, rather than only when switching. This script is
# re-runnable by hand and is the documented repair, so it cannot assume it starts from
# nothing, and two supervisors on one machine is two servers fighting over one port and one
# data root. Both removals do nothing when there is nothing there, which is why neither is
# conditional on having detected a switch.
#
# The removal is proven rather than assumed. Switching an existing install from the service
# to a per-user task left the service registered, so the machine had both supervisors, and
# every step of the switch reported success because nothing on this path asked. The removal
# was best effort at three layers: winsw's exit code went unchecked, the installer's
# PrepareToInstall discards exit codes, and the line below logged a failure and carried on.
# One silent failure anywhere produced the outcome above.
$installService = Join-Path $AppDir 'deploy\windows\install-service.ps1'
$installLogonTask = Join-Path $AppDir 'deploy\windows\install-logon-task.ps1'

# The account a new service runs as. A service setup.exe kept keeps its own.
$NewServiceAccount = 'NT AUTHORITY\NetworkService'

# Set-TabularrStartupShortcut, for the -StartAtLogon path. It is dot-sourced
# rather than reimplemented, because the Desktop app writes the same shortcut from Rust and a
# second spelling of its name or its target would leave the app reading one file and the
# installer writing another.
. (Join-Path $AppDir 'deploy\windows\startup-shortcut.ps1')

# Is the other supervisor gone? The question is put to the machine after the removal script
# has had its say, because the removal script's own report is the thing that is not
# trustworthy.
function Test-ServiceStillRegistered {
    return $null -ne (Get-Service -Name 'tabularr' -ErrorAction SilentlyContinue)
}

function Test-LogonTaskStillRegistered {
    try {
        return $null -ne (Get-ScheduledTask -TaskName 'Tabularr' -ErrorAction Stop)
    } catch {
        return $false
    }
}

if ($isDesktopShape) {
    Write-Log 'removing any Windows service registration (this install runs as a per-user task)'
    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $installService -Uninstall
    $serviceRemovalExit = $LASTEXITCODE

    # 4 is install-service.ps1's code for a service unregistered with its name held until a
    # reboot. It will not start again, so it is a note rather than a failure, and the name is
    # unusable until then, which is worth saying on a machine that may be switched back.
    if ($serviceRemovalExit -eq 4) {
        Write-Log 'the old service registration disappears at the next reboot; it will not start again'
    } elseif ($serviceRemovalExit -ne 0) {
        Write-Log "the service uninstall reported exit $serviceRemovalExit"
    }

    if ($serviceRemovalExit -ne 4 -and (Test-ServiceStillRegistered)) {
        throw ("Tabularr's old Windows service could not be removed, and two copies of Tabularr must " +
            "not run at once. Remove it in PowerShell opened as an administrator, then run Setup " +
            "again:" + [Environment]::NewLine +
            "    sc.exe stop tabularr" + [Environment]::NewLine +
            "    sc.exe delete tabularr")
    }

    # Nothing is started here. Finishing an install is not a request to launch the program,
    # and a Server left running by setup is one the user never asked for and has nothing on
    # screen representing. The task is registered and startable, and the user starts it from
    # the finish page, the Start menu, the tray, the window, or a sign-in once the shortcut
    # below exists. install-logon-task.ps1 enforces this itself, so -NoStart is the second
    # guard rather than the mechanism.
    Write-Log "registering the per-user task for $LogonUser"
    $taskArgs = @(
        '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $installLogonTask,
        '-FrankenPhp', $frankenPhp, '-Caddyfile', $caddyfile, '-DataDir', $DataDir,
        '-LogonUser', $LogonUser, '-NoStart'
    )
    & powershell.exe @taskArgs
    if ($LASTEXITCODE -ne 0) {
        throw "Registering the per-user task failed (exit $LASTEXITCODE). What it said is in $transcript, which an administrator can open."
    }

    # A Desktop installation starts the Server at sign-in unless the user has said
    # otherwise. The same flag carries the older logon mode's trigger across an upgrade.
    # Existing Desktop installs preserve the shortcut itself during PrepareToInstall,
    # including its absence once the user has turned the setting off.
    #
    # It is not fatal. A shortcut that could not be written is a preference the user can set
    # from inside the app in two clicks, and failing a finished install over it is the worse
    # trade.
    if ($StartAtLogon) {
        Write-Log "enabling 'start when I sign in' with a Startup shortcut"
        if (-not (Set-TabularrStartupShortcut -LogonUser $LogonUser -AppDir $AppDir -Enabled $true -NewInstall:$NewDesktopInstall -LogPrefix '[post-install]')) {
            Write-Log "  could not write it; the user can turn it back on in Settings $settingsArrow Desktop"
        }
    }
} else {
    Write-Log 'removing any logon-task registration (this install runs as a service)'
    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $installLogonTask -Uninstall
    if ($LASTEXITCODE -ne 0) {
        Write-Log "the logon-task uninstall reported exit $LASTEXITCODE"
    }

    # The same read-back, in the other direction. A surviving task is the worse half of the
    # pair, because it starts a second server at the next sign-in, long after the install
    # everyone watched was declared successful.
    if (Test-LogonTaskStillRegistered) {
        throw ("Tabularr's old scheduled task could not be removed, and two copies of Tabularr must " +
            "not run at once. Remove it in PowerShell opened as an administrator, then run Setup " +
            "again:" + [Environment]::NewLine +
            "    Unregister-ScheduledTask -TaskName 'Tabularr' -Confirm:`$false")
    }

    # A new service runs as NetworkService rather than LocalSystem, so the web server and
    # everything it starts hold no administrator rights. It reaches the network as the
    # machine account, as LocalSystem does.
    #
    # -KeepServiceAccount for a service setup.exe kept, because an update is not a request
    # to move a service off the account that reaches its library's share. The scrub above
    # took that account's grant away, and the script gives it back.
    #
    # -ControlUser only with a name. Windows PowerShell drops an empty argument on its way to
    # a native program, and the child would then read the next flag as the missing value.
    $accountArgs = @('-KeepServiceAccount')
    if (-not (Test-ServiceStillRegistered)) {
        $accountArgs = @('-ServiceAccount', $NewServiceAccount)
    }
    Write-Log "registering the Windows service ($($accountArgs -join ' '))"
    $registeredAt = [DateTime]::UtcNow
    $controlArgs = @()
    if (-not [string]::IsNullOrWhiteSpace($ControlUser)) {
        $controlArgs = @('-ControlUser', $ControlUser)
    }
    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $installService `
        -WinSw $winSw -FrankenPhp $frankenPhp -Caddyfile $caddyfile -DataDir $DataDir @accountArgs @controlArgs
    if ($LASTEXITCODE -ne 0) {
        throw "Registering the service failed (exit $LASTEXITCODE). What it said is in $transcript, which an administrator can open."
    }
}

# A Windows service whose account is not an administrator has no administrator prompt to show,
# so it asks the Tabularr tray icon of each person signed in to start an update's Setup. See
# src\Updates\WindowsTrayUpdate.php. Everyone signed in at this computer, INTERACTIVE, may read
# the update folder, where the service keeps the checked installer, and add a file of their own to
# its tray folder, where the request and the answers are, while only the service's account and
# administrators may change what is there. So the Setup a person allows comes from a folder that
# person cannot write. This comes after the data root is closed, which would take the grants away
# again, and a folder that is a link gets none.
if (-not $isDesktopShape) {
    $updatesFolder = Join-Path $DataDir 'runtime\updates'
    $trayFolder = Join-Path $updatesFolder 'tray'
    foreach ($folder in @($updatesFolder, $trayFolder)) {
        if (-not (Test-Path -LiteralPath $folder)) {
            New-Item -ItemType Directory -Path $folder | Out-Null
        }
    }
    $linked = @($updatesFolder, $trayFolder | Where-Object { ((Get-Item -LiteralPath $_ -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0 })
    if ($linked.Count -gt 0) {
        Write-Log "warning: $($linked -join ', ') is a link, so the tray icon cannot start the installer of an update"
    } else {
        & icacls.exe $updatesFolder /grant '*S-1-5-4:(OI)(CI)(RX)' /L /C /Q | Out-Null
        $readExit = $LASTEXITCODE
        & icacls.exe $trayFolder /grant '*S-1-5-4:(WD)' '*S-1-3-0:(OI)(IO)(M)' /L /C /Q | Out-Null
        if ($readExit -ne 0 -or $LASTEXITCODE -ne 0) {
            Write-Log "warning: the update folder could not be opened to the tray icon (icacls exit $readExit, $LASTEXITCODE), so updates hand over the checked installer"
        } else {
            Write-Log 'the tray icon of a signed-in person may read the update folder and answer in its tray folder'
        }
        # Setup has run, so a request there is over, whether a tray icon started this Setup or a person did.
        Get-ChildItem -LiteralPath $trayFolder -File -Force | Remove-Item -Force -ErrorAction SilentlyContinue
    }
}

# The firewall gets an inbound allow for the app's own port, which is server.port in config.json,
# so a person who changed the port and runs Setup again gets the rule on the new port, and one for
# frankenphp.exe on that port, so Windows does not ask about the Server at its first start and add
# rules that block it on Public networks. A third rule blocks connections from the network to
# php.exe, so Windows does not ask about it during the first scan either. Nothing here disables a
# profile or opens anything else, and it is skippable, because a machine that only browses to
# localhost does not need the rules.
# deploy\windows\firewall-rule.ps1 adds or moves them.
if (-not $SkipFirewall) {
    . (Join-Path $AppDir 'deploy\windows\app-port.ps1')
    . (Join-Path $AppDir 'deploy\windows\firewall-rule.ps1')
    $rulePort = Read-TabularrPort -DataDir $DataDir
    if ($rulePort -eq 0) {
        $rulePort = $Port
    }
    # The rules Windows added to block frankenphp.exe while it asked about an earlier install would
    # win over both allow rules on a Public network, so every inbound rule for the frankenphp.exe
    # this Setup installs goes first, except the Server's rule, which the call below moves.
    try {
        Write-Log (Remove-TabularrProgramFirewallRules -Program $frankenPhp -Keep $TabularrServerFirewallRuleName)
    } catch {
        Write-Log "could not remove the other firewall rules for frankenphp.exe ($($_.Exception.Message)); a rule that blocks it stays"
    }
    try {
        Write-Log (Set-TabularrFirewallRule -Port $rulePort)
    } catch {
        # Not fatal, because the app works on localhost regardless and a managed machine
        # may forbid this. Saying so beats failing an otherwise good install.
        Write-Log "could not add the firewall rule ($($_.Exception.Message)); reach Tabularr on localhost, or add it by hand"
    }
    try {
        Write-Log (Set-TabularrServerFirewallRule -Program $frankenPhp -Port $rulePort)
    } catch {
        # Not fatal either: without it Windows asks about frankenphp.exe at the Server's first start.
        Write-Log "could not add the firewall rule for the Server ($($_.Exception.Message)); allow frankenphp.exe when Windows asks"
    }
    # Windows added rules of its own for php.exe, named CLI, while it asked about it during the first
    # scan of an install from before the Tabularr PHP rule. That rule blocks and wins over them, but
    # they would stay until someone deletes them, so every other inbound rule for the php.exe this
    # Setup installs goes too, except Tabularr PHP, which the call below moves.
    try {
        Write-Log (Remove-TabularrProgramFirewallRules -Program $php -Keep $TabularrPhpFirewallRuleName)
    } catch {
        Write-Log "could not remove the other firewall rules for php.exe ($($_.Exception.Message)); a rule Windows added for it stays"
    }
    try {
        Write-Log (Set-TabularrPhpFirewallRule -Program $php)
    } catch {
        # Not fatal either: without it Windows asks about php.exe during the first scan.
        Write-Log "could not add the firewall rule for PHP ($($_.Exception.Message)); choose Cancel when Windows asks about php.exe"
    }
}

# The end of a finished install, in either shape.
#
# A held port exits 3 rather than 0, so the installer can say why the app does not answer and
# a silent install's caller sees a non-zero code. Everything is registered either way.
function Exit-PostInstall {
    $code = 0
    if ($portHeld) {
        Write-Log 'the install is complete, but a port Tabularr needs is held by another program:'
        (Read-StartupIssue $DataDir) -split '\r?\n' | ForEach-Object { Write-Log "  $_" }
        if ($isDesktopShape) {
            Write-Log 'close that program, then open Tabularr.'
        } else {
            Write-Log 'Tabularr starts by itself once the port is free.'
        }
        $code = 3
    }
    try { Stop-Transcript | Out-Null } catch { }
    exit $code
}

# Ask, before claiming it.
#
# A closing line that says the app should be answering, printed without asking, was once the
# last line of an install whose server had died eight seconds earlier on a PHP fatal. The
# transcript the user was pointed at ended by announcing an app that was not running, one
# line below a warning saying the task was 'Ready' rather than Running.
#
# A server that does not answer is not fatal here. A /VERYSILENT install with nobody signed
# in cannot start a task at all, because InteractiveToken has no session to borrow, and that
# is a correct install. The job here is to stop guessing rather than to start refusing.
#
# The Desktop shape is not asked, because the answer is no. Nothing was started, as above, so
# waiting 30 seconds and reporting that the app is not answering would spend half a minute
# manufacturing an alarm about the shape working as designed.
if ($isDesktopShape) {
    # A first page opened here costs Setup the Server's first start, and saves the person the same wait
    # when they open Tabularr. The script stops the Server again and always exits 0.
    if ($OpenFirstPage) {
        & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File (Join-Path $AppDir 'deploy\windows\open-desktop-first-page.ps1') -DataDir $DataDir |
            ForEach-Object { Write-Log $_ }
    }
    Write-Log 'done - nothing is running yet, which is correct for this shape.'
    Write-Log '  Open Tabularr from the Start menu when you want it.'
    if ($StartAtLogon) {
        Write-Log "  It will also start on its own at $LogonUser's next sign-in."
    }
    Exit-PostInstall
}

# A held port has its answer once the service's supervisor has one, since it removes the report above
# when it starts. The port may also have come free while the media tools were downloaded.
if ($portHeld) {
    $answer = Wait-StartupAnswer $DataDir $registeredAt 45
    if ($answer -ne 'served') {
        if ($answer -eq '') {
            Write-StartupIssue $DataDir (($checkOutput -join [Environment]::NewLine).Trim()) | Out-Null
        }
        Exit-PostInstall
    }
    $portHeld = $false
}

# The first request after new program files waits while Microsoft Defender reads each file the
# app opens, which took more than 5 seconds on a computer with two cores, so each request gets the
# time left of one limit rather than a few seconds of its own. A server that is not listening
# refuses at once, so the loop still asks again every 2 seconds until it is.
$answered = $false
$healthDeadline = (Get-Date).AddSeconds(90)
while (($left = [int][Math]::Floor(($healthDeadline - (Get-Date)).TotalSeconds)) -ge 1) {
    try {
        Invoke-WebRequest -Uri "http://127.0.0.1:$Port/" -UseBasicParsing -TimeoutSec $left | Out-Null
        $answered = $true
        break
    } catch {
        # Any HTTP status proves a server is there. The app redirects to /login and may
        # answer 401, and both land here as exceptions. Only a transport failure means
        # nothing is listening.
        if ($_.Exception.Response) {
            $answered = $true
            break
        }
    }
    Start-Sleep -Seconds 2
}

if ($answered) {
    # Setup's progress still shows here, so the first page is asked for now, while Defender reads
    # the new files it needs, and the person's own first page opens at a later start's speed.
    # open-first-page.ps1 stops at its own limit and always exits 0.
    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File (Join-Path $AppDir 'deploy\windows\open-first-page.ps1') -DataDir $DataDir -Port $Port |
        ForEach-Object { Write-Log $_ }
    Write-Log "done - Tabularr is answering on http://localhost:$Port"
} else {
    Write-Log "done, but nothing is answering on http://localhost:$Port yet."
    Write-Log "  The server did not stay up. What it said is in:"
    Write-Log "    $DataDir\logs\tabularr.server.err.log   (the server's own output)"
    Write-Log "    $DataDir\logs\tabularr.out.log          (the supervisor: how many starts it tried)"
}
Exit-PostInstall
