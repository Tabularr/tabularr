# Tabularr, packaged for the RPM family (Fedora, RHEL/Alma/Rocky, openSUSE).
#
# The RPM twin of deploy/debian/control plus the three maintainer scripts. It installs the
# staged payload the .deb installs: deploy/linux/stage-payload.sh builds it and
# deploy/rpm/build-rpm.sh passes the result in as %%{stagedir}.
# docs/PACKAGING.md "The Linux packages" describes this file.
#
# Every percent sign in prose here is doubled. rpm expands macros inside comments too, so a
# lone `%%{stagedir}` would be substituted before the parser saw the line, which rpmbuild
# reports as "Macro expanded in comment" and which can break the build outright for a macro
# that is undefined at parse time.
#
# Read deploy/debian/postinst before changing the scriptlets below. They are the same
# install sequence, in the same order, for the same reasons, and they are not a line-by-line
# translation. The differences are what the comments here are for.

# Everything rpmbuild would do to the payload is disabled.
#
# __os_install_post is rpm's post-install brp-* pipeline, which strips binaries, compresses
# man pages and generates build-ids. The payload is a 167 MB statically composed Go binary
# plus a PHP application. Stripping the binary is pointless at best and produces a runtime
# that no longer starts at worst, and nothing here wants rpmbuild rewriting files the .deb
# ships byte-identical.
%global __os_install_post %{nil}
%global debug_package %{nil}

# The payload compressor is named here rather than inherited, which is the second
# consequence of building off-distro. On Fedora, `redhat-rpm-config` sets %%_binary_payload
# to zstd. On the Debian build rig nothing sets it and rpm falls back to gzip. Measured on
# build 1907, the same payload came out 65.0 MB gzipped against the .deb's 46.7 MB, from the
# default alone, and nothing warns about it.
#
# xz rather than zstd, because it is the better ratio and every rpm since 4.8 reads it, so a
# package built here installs on openSUSE Leap and EL8 as readily as on current Fedora.
# Decompression speed is not the constraint for a once-per-upgrade install.
%define _binary_payload w7.xzdio

# AutoReqProv: no follows from building on Debian rather than from preference. rpm's
# automatic dependency generator shells out to an RPM distro's helper environment, the
# /usr/lib/rpm/*.prov scripts, the elf deps and the python and perl generators, and on the
# Debian build rig that is either absent or produces nonsense. The requirements below are
# declared by hand, and the Requires: comment says how the numbers were obtained.
AutoReqProv: no

Name:           tabularr
Version:        %{appversion}
Release:        1%{?dist}
Summary:        Library manager for movies, series, and music

# Every license of the files the package ships, as SPDX identifiers, Tabularr's own first.
# deploy/notices/build.py writes this line from the notices, and LicenseDeclarationTest fails
# when it names another set. `deploy/debian/copyright` states the first in Debian's vocabulary
# as AGPL-3.0+, and the AppStream metainfo repeats its spelling.
License:        AGPL-3.0-or-later AND 0BSD AND AGPL-3.0-only AND Apache-1.0 AND Apache-2.0 AND Bitstream-Vera AND blessing AND Brian-Gladman-3-Clause AND BSD-2-Clause AND BSD-3-Clause AND BSD-3-Clause WITH PCRE2-exception AND BSD-4-Clause-UC AND BSL-1.0 AND bzip2-1.0.6 AND CC-BY-4.0 AND CC-BY-SA-4.0 AND CC0-1.0 AND curl AND dtoa AND FTL AND GD AND GPL-3.0-only AND GPL-3.0-or-later WITH GCC-exception-3.1 AND HPND-sell-variant AND IJG AND ISC AND LGPL-2.1-or-later AND libpng-2.0 AND LicenseRef-Fedora-Public-Domain AND LicenseRef-NeuQuant AND MIT AND MIT-Modern-Variant AND MPL-1.1 AND MPL-2.0 AND OFL-1.1 AND OLDAP-2.8 AND TCL AND Unicode-3.0 AND Unlicense AND WordNet AND Zlib
URL:            https://tabularr.com
Packager:       Christian Malazarte <contact@tabularr.com>
# Deprecated on Fedora and dropped from its guidelines, and still expected by openSUSE and
# by rpmlint everywhere. It costs one line and silences a finding on every build.
Group:          Applications/Multimedia
BuildArch:      %{rpmarch}

# The runtime's own libraries, read off the shipped files.
#
# build-rpm.sh reads the newest GLIBC_ symbol version the bundled FrankenPHP needs with
# objdump and passes it as glibcfloor, the equivalent of what dpkg-shlibdeps computes
# for the .deb. A stale number fails at run time with a symbol error rather than at install
# time with a dependency error. FrankenPHP 1.13.6 needs GLIBC_2.28, which AlmaLinux and Rocky 8
# meet, and links libgcc_s and glibc's own libraries, with no libstdc++.
#
# libgcc_s is required by its soname, because the package that carries it has a different name
# per distribution: libgcc on Fedora and the EL family, libgcc_s1 on openSUSE, where nothing
# provides libgcc. The rpmarch is x86_64 or aarch64, so the soname is always the 64-bit one.
Requires:       glibc >= %{glibcfloor}
Requires:       libgcc_s.so.1()(64bit)

# The scriptlets' own tools, scoped to the scriptlet that runs them.
#
# Requires(pre): rather than plain Requires:, because the difference is ordering rather than
# strictness. A plain Requires promises only that the dependency is installed by the end of
# the transaction and constrains nothing about when within it. %%pre calls groupadd and
# useradd, so on a machine without shadow-utils, such as a minimal container image or a
# kickstart with a trimmed package set, rpm is free to run this %%pre first and the account
# creation fails with "command not found". A scriptlet-scoped dependency is what makes rpm
# order the two.
#
# The same reasoning splits systemd across the three slots that call systemctl. It is
# spelled out per slot because that is what rpm reads: each of Requires(post),
# Requires(preun) and Requires(postun) is its own ordering promise, and the teardown ones
# also survive the package being erased.
#
# %%post runs provisioning and the render as the service account with runuser, which is
# util-linux on Fedora 44, Rocky 9.8, openSUSE Leap 15.6 and 16.0 and Tumbleweed, measured
# with `rpm -qf` on lab guests.
#
# groupadd and useradd come from shadow-utils on Fedora and the EL family and from shadow on
# openSUSE, where Leap 15.6 has no shadow-utils. The rich dependency names both, which rpm
# reads since 4.13, and EL8 and Leap ship 4.14.
Requires(pre):    (shadow-utils or shadow)
Requires(post):   systemd
Requires(post):   util-linux
Requires(preun):  systemd
Requires(postun): systemd

# Weak dependencies: the media tools.
#
# This is the RPM counterpart of the .deb's `Recommends:`. dnf and zypper install these by
# default, and the app runs without them, because their paths are configurable in Settings,
# which is what `Recommends` means in every packager. openSUSE's cloud images set
# solver.onlyRequires, so zypper leaves them out there and the closing report names them.
#
# ffmpeg is absent from this list, and that absence is the one thing here that differs from
# the .deb rather than being spelled differently. On Fedora and EL a full ffmpeg lives in
# RPM Fusion rather than in the distribution, and on openSUSE in Packman, so naming it as a
# weak dependency on a stock box either resolves to nothing or pulls in `ffmpeg-free` on
# Fedora or openSUSE's own ffmpeg, which are built without the codecs this app's conversions
# need. Either way the operator gets a package
# that claims ffmpeg is handled while transcodes fail. It is named in the closing report
# instead, with the repository that carries it, which is how the .deb treats a host
# configured with APT::Install-Recommends "false".
Recommends:     mediainfo
Recommends:     mkvtoolnix
Recommends:     inotify-tools
# bzip2 unpacks the speech language model, which Settings, Media Tools installs as a .tar.bz2
# that the system's tar hands to it. A minimal cloud image may not have it.
Recommends:     bzip2

# Tesseract, which reads image-based subtitles as text, the counterpart of the .deb's
# tesseract-ocr. Fedora and Rocky name the package tesseract and openSUSE
# tesseract-ocr, so the rich dependency names both, and a system whose
# repositories carry neither skips it, as a weak dependency is.
Recommends:     (tesseract or tesseract-ocr)

# The desktop window's engine, the counterpart of the .deb's libwebkit2gtk-4.1-0. It is weak
# so a headless server leaves it out, and tabularr-ui then opens a browser. It is named by
# the soname the window links, which webkit2gtk4.1 provides on Fedora and libwebkit2gtk-4_1-0
# on openSUSE. RHEL 9 has no provider, so dnf skips it there and the launcher opens a browser
# too. docs/DESKTOP.md "Linux" records both.
Recommends:     libwebkit2gtk-4.1.so.0()(64bit)

# The window's tray icon and its Start Server and Stop Server, the counterparts of the .deb's
# libayatana-appindicator3-1 and pkexec. pkexec is part of polkit here. Both are weak for the
# reason above, and the window works without either: it shows no tray icon, and it names the
# systemctl command instead of asking polkit. The tray library is named by its soname, which
# libayatana-appindicator-gtk3 provides on Fedora and libayatana-appindicator3-1 on openSUSE.
Recommends:     libayatana-appindicator3.so.1()(64bit)
Recommends:     polkit

# Wrapped to under 80 columns. rpmlint reports description-line-too-long as an error, and
# it is one of the few of its complaints about this package worth obeying rather than
# answering, because `dnf info` renders the text in a terminal.
%description
Tabularr reads the MediaInfo of every track in your files and the data from
Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, and puts it all at your
fingertips. It runs tasks on the files, such as cleaning subtitles, editing
tracks, and converting.

It runs in the background. Open it from the Tabularr menu entry, or in a
web browser at http://localhost:7676. Open it right after the install,
because the first person who opens it sets up its sign-in in Setup.

mediainfo, mkvtoolnix, inotify-tools, and tesseract come with it, as do
the packages that give it a window, a tray icon, and a way to start and
stop it from them. Tabularr runs without any of them, and the menu entry
then opens your browser. ffmpeg, which converts files, comes from RPM Fusion on Fedora,
Rocky, and RHEL and from Packman on openSUSE, and the install ends with the
commands that add it.

Your database, settings, logs, backups, and the tools Tabularr downloaded
are in /var/lib/tabularr. Upgrading or removing the package keeps that folder.

%prep
# Nothing to unpack, because the payload is staged before rpmbuild is invoked.

%build
# Nothing to compile, because the runtime is bundled and PHP is not compiled.

%install
rm -rf %{buildroot}
mkdir -p %{buildroot}
# The staged tree already has the ownership-free, mode-normalized shape both packages want,
# so this is a straight copy. -a preserves the modes the stager set.
cp -a %{stagedir}/. %{buildroot}/

%files
# /var/lib/tabularr appears nowhere in this list, which is what makes the data root
# survive an erase. rpm removes what it owns, and a data root it never owned is not its
# business. The .deb reaches the same end with an explicit promise in postrm, because it has
# a remove and purge split to answer for and rpm does not.
#
# /opt/tabularr is listed once. A directory path in %%files claims the whole tree
# beneath it including the directory itself, so an extra `%%dir /opt/tabularr` above it
# is the same path twice, which rpmbuild reports as "File listed twice".
/opt/tabularr
/usr/lib/systemd/system/tabularr.service
/usr/lib/systemd/system/tabularr-update.path
/usr/lib/systemd/system/tabularr-update.service
# The unit's OOMPolicy= drop-in. %%post writes it only where systemd knows the directive, as its
# comment there says, so it is a ghost file, which an erase still removes.
%dir /usr/lib/systemd/system/tabularr.service.d
%ghost /usr/lib/systemd/system/tabularr.service.d/oom-policy.conf
%license /usr/share/licenses/tabularr/LICENSE
%license /usr/share/licenses/tabularr/NOTICE
%license /usr/share/licenses/tabularr/THIRD-PARTY-NOTICES.txt
%license /usr/share/licenses/tabularr/copyright
%doc /usr/share/doc/tabularr/CHANGELOG.md
# The package repository's public keys, which build-rpm.sh stages once they exist.
%if 0%{?keyring}
/usr/share/tabularr
%endif

# The files that make this an application in a software center and a menu, put there by
# deploy/linux/install-desktop-metadata.sh, which the .deb shares. They are listed one by
# one rather than by directory, because /usr/bin, /usr/share/applications and the hicolor
# theme belong to other packages, and claiming a directory this package does not own is how
# an erase takes somebody else's files with it.
#
# There is no icon-cache or desktop-database scriptlet here. Every RPM distro still
# receiving updates installs file triggers, from hicolor-icon-theme, gtk-update-icon-cache
# and desktop-file-utils, that fire on these paths, and Fedora's guidelines tell packagers
# to delete the old %%post and %%postun `touch` dance.
/usr/bin/tabularr-ui
/usr/share/polkit-1/actions/com.tabularr.tabularr.manage-service.policy
/usr/share/polkit-1/actions/com.tabularr.tabularr.claim.policy
/usr/share/applications/com.tabularr.tabularr.desktop
/usr/share/metainfo/com.tabularr.tabularr.metainfo.xml
/usr/share/icons/hicolor/16x16/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/22x22/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/24x24/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/32x32/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/48x48/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/64x64/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/96x96/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/128x128/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/256x256/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/512x512/apps/com.tabularr.tabularr.png
/usr/share/icons/hicolor/scalable/apps/com.tabularr.tabularr.svg

# Scriptlets.
#
# The argument convention is not a translation of dpkg's. dpkg passes words, `configure`,
# `remove` and `upgrade`, while rpm passes counts in $1, the number of instances of this
# package that will exist when the scriptlet is done. On an upgrade the two versions
# interleave, in this order: the new %%pre, the new files, the new %%post, the old %%preun, the
# old files' removal, the old %%postun, then %%posttrans.
#
# A port of prerm and postrm therefore stops and unregisters the service in the middle of
# every upgrade, because the old package's removal scriptlets run after the new one is in
# place. Every teardown below is guarded on `$1 == 0`, a real erase, rather than on the
# absence of an upgrade word.

%pre
# $1 == 1 is a fresh install and $1 >= 2 an upgrade. The service account is wanted in both
# cases and creating it is idempotent, so there is no branch here.
#
# It is a system account with no login shell and no home of its own. --home-dir points at
# the data root without creating it, so %%post creates it with the ownership this spec wants
# rather than useradd's.
getent group tabularr >/dev/null || groupadd --system tabularr
if ! getent passwd tabularr >/dev/null; then
    useradd --system --gid tabularr --no-create-home \
        --home-dir /var/lib/tabularr \
        --shell /sbin/nologin \
        --comment "Tabularr service account" tabularr
    echo "[tabularr] created the tabularr account, which runs the service"
fi
# The build this replaces, for %%post to tell a downgrade by. dnf and a store replace a newer
# version without a question, and rpm hands a scriptlet no old version.
mkdir -p /var/lib/rpm-state/tabularr
sed -n "s/.*const string BUILD = '\([0-9]*\)'.*/\1/p" /opt/tabularr/src/Core/AppVersion.php \
    >/var/lib/rpm-state/tabularr/previous-build 2>/dev/null || true
# Says that this package is about to replace the program, before rpm changes any file, so that the
# running server starts no run while half of each version is on the disk. %%post takes it back. The
# file holds the time in seconds and the process ID of the package manager, which runs the whole
# transaction, so a server knows when that has ended without %%post. Root writes it directly in /run,
# which only root can write in, so no link the tabularr account made is followed. See
# deploy/debian/preinst and App\Core\Process\ProgramReplacement.
if [ "$1" -ge 2 ] && [ -d /run/systemd/system ] && systemctl is-active --quiet tabularr.service 2>/dev/null; then
    echo "$(date +%s) $PPID" >/run/tabularr-replacing.new &&
        chmod 0644 /run/tabularr-replacing.new &&
        mv -f /run/tabularr-replacing.new /run/tabularr-replacing
    # A run that started a moment ago gets the time to load its classes.
    sleep 2
fi
exit 0

%post
APP_DIR=/opt/tabularr
DATA_ROOT=/var/lib/tabularr
FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"
# Every php-cli run below reads the php.ini that turns PHP's URL reads off, as the server
# does under run-app.sh. runuser passes it on to the account's runs.
export PHPRC="$APP_DIR/deploy/php.posix.ini"
STATE_DIR=/var/lib/rpm-state/tabularr

# Runs however this scriptlet ends.
#
# A step that failed leaves the old server running with its own program file replaced, so every task
# it starts fails. The service is restarted then too, and the scriptlet still ends with its error. See
# deploy/restart-after-failed-setup.sh.
#
# %%pre said that the program is being replaced, and the server starts no run until this is taken
# back, after the restart.
at_the_end() {
    STATUS=$?
    if [ "$STATUS" != 0 ]; then
        sh "$APP_DIR/deploy/restart-after-failed-setup.sh" rpm || true
    fi
    rm -f /run/tabularr-replacing
    exit "$STATUS"
}
trap at_the_end EXIT

log() { echo "[tabularr] $*"; }

# The copy of the deletion script that an earlier erase left, which belongs to no install that is
# there, so a later erase makes its own.
rm -rf /var/lib/tabularr-removed

# Says that the install is not set up, until the last step below succeeds. %%posttrans runs after
# a failed %%post too, and its report has to say so rather than name an address.
mkdir -p "$STATE_DIR"
: >"$STATE_DIR/not-set-up"
rm -f "$STATE_DIR/not-restarted"

# Owes the first setup its enablement until the block below has given it. A first install whose
# setup fails exits before that block, and the reinstall that finishes it counts as an upgrade.
[ "$1" -ne 1 ] || : >"$STATE_DIR/first-setup"

# The end of a setup step, with $1 what a first install adds to it. On an upgrade the old server
# may still run.
on_a_first_install() {
    [ ! -f "$STATE_DIR/first-setup" ] || echo "$1"
}

# Ends a step that could not set the install up. The cause is printed by the step itself. rpm
# reports a failed %%post and keeps the package, and installing it again runs this again. A package
# from the repository has no file to name, and one from a file is not in the repository.
not_set_up() {
    echo "Tabularr is installed but not set up$(on_a_first_install ', and it will not start')." >&2
    if command -v zypper >/dev/null 2>&1; then
        REINSTALL="zypper install --force"
    else
        REINSTALL="dnf reinstall"
    fi
    echo "Fix the cause above. If you installed it from the package repository, then run:" >&2
    echo "    sudo $REINSTALL tabularr" >&2
    echo "If you installed it from a downloaded file, run this instead:" >&2
    echo "    sudo $REINSTALL ./<the same tabularr package file>" >&2
    exit 1
}

# Runs a command as the service account, with the data root named.
#
# Everything under the data root belongs to the account, which can replace any entry there
# with a symbolic link. A root write, chown or chmod on such a path follows the link to a
# file anywhere on the host, so root writes nothing below the data root. run-app.sh does the
# same provisioning and rendering as the account on every start.
as_account() {
    runuser -u tabularr -- env TABULARR_DATA_DIR="$DATA_ROOT" TABULARR_CLAIM_CODE="${CLAIM_CODE_SWITCH:-}" "$@"
}

# The claim code's switch, which is off unless a person turned it on before the first install
# with the line TABULARR_CLAIM_CODE=1 in /etc/default/tabularr or /etc/sysconfig/tabularr, the
# files the service reads its environment from. Provisioning mints a code only on a first
# install, which is this script's, so this reads the same files in the order the service does,
# where the last line wins. A value given to the install command itself wins over both.
# App\Config\Deployment\ClaimCodeSwitch reads the value.
claim_code_switch() {
    if [ -n "${TABULARR_CLAIM_CODE:-}" ]; then
        echo "$TABULARR_CLAIM_CODE"
        return 0
    fi
    sed -n 's/^[[:space:]]*TABULARR_CLAIM_CODE=//p' /etc/default/tabularr /etc/sysconfig/tabularr 2>/dev/null |
        tail -n 1 | tr -d "\"' \t\r"
}
CLAIM_CODE_SWITCH="$(claim_code_switch)"

if [ ! -x "$FRANKENPHP" ]; then
    echo "This Tabularr package is incomplete: $FRANKENPHP is missing. Download the package again." >&2
    exit 1
fi

# The data root is 0750 rather than 0755. It holds both Mercure JWT signing keys in
# config.json, the login credential in the database's users table, and the auth policy,
# which is enough to forge hub tokens and subscribe to live task events. The Windows
# installer replaces the inherited ACL outright for the same reason, and
# deploy/debian/postinst makes the same decision.
#
# Root creates the data root alone, because /var/lib is root's and nothing the account
# controls lies on that path. The account creates the folders inside it.
[ -d "$DATA_ROOT" ] || CREATED_DATA_ROOT=1
install -d -o tabularr -g tabularr -m 0750 "$DATA_ROOT"
as_account mkdir -p -m 0750 "$DATA_ROOT/logs" "$DATA_ROOT/runtime"
[ -z "${CREATED_DATA_ROOT:-}" ] || log "created the data folder $DATA_ROOT"

# config.json is created here and never shipped. It lives inside the data root and is
# per-machine, and a shipped one carries one machine's db_dir onto another.
#
# There is no minting logic in this file. bin/provision.php is the single authority for it,
# shared with the Windows installer, the Debian postinst and the Docker entrypoint. It is
# idempotent, so an upgrade over an existing data root leaves live keys untouched.
#
# A task that this version retired still has its file here on an upgrade, because rpm removes the old
# package's files after this scriptlet, and the server that starts below would load it. So the file is
# emptied now, and stays until rpm removes it, which names each file it does not find. %%posttrans
# deletes the ones that belong to no package.
if ! "$FRANKENPHP" php-cli "$APP_DIR/bin/clean-retired-task-files.php" --empty; then
    not_set_up
fi
if ! as_account "$FRANKENPHP" php-cli "$APP_DIR/bin/provision.php"; then
    not_set_up
fi

CONFIG="$DATA_ROOT/config.json"
if [ ! -f "$CONFIG" ]; then
    echo "Tabularr could not create its settings file, $CONFIG." >&2
    not_set_up
fi
# 0640, like the Caddyfile beside it, set by the account that owns the file. A failure
# leaves the mode as it was and is not worth a failed install.
as_account chmod 0640 "$CONFIG" || log "could not limit who may read $CONFIG, so its permissions stay as they were"

# The Caddyfile is rendered on this machine because it embeds absolute paths, and before the
# service starts because the service is what reads it. It is rendered with the shipped
# frankenphp through its php-cli subcommand, because a freshly installed machine has no
# other PHP, and the renderer uses no extensions so it works on a bare bundle with no
# php.ini.
#
# The template is read from /opt and the rendered file is written under the data root, at
# App\Config\AppDataRoot::caddyfilePath(), which is what the TABULARR_DATA_DIR as_account names
# selects. /opt holds nothing the runtime writes.
CADDYFILE="$DATA_ROOT/runtime/Caddyfile"
if ! as_account "$FRANKENPHP" php-cli "$APP_DIR/bin/render-caddyfile.php" --write || [ ! -f "$CADDYFILE" ]; then
    echo "Tabularr could not create the web server's settings$(on_a_first_install ', so it cannot start')." >&2
    not_set_up
fi
rm -f "$STATE_DIR/not-set-up"
# The renderer makes it 0640, like config.json beside it, because it inlines both Mercure
# JWT keys. The service renders it again as User=tabularr on every start.

# The service.
#
# The rule is the Debian postinst's: decide from observable state rather than from whether there
# was a previous version. A remove-then-reinstall looks like an upgrade to the argument, and the
# service ends up installed, enabled and not running.
PREVIOUS_BUILD="$(cat "$STATE_DIR/previous-build" 2>/dev/null || true)"
BUILD="$(sed -n "s/.*const string BUILD = '\([0-9]*\)'.*/\1/p" "$APP_DIR/src/Core/AppVersion.php" 2>/dev/null || true)"
rm -f "$STATE_DIR/previous-build" "$STATE_DIR/was-enabled"

# The unit's OOMPolicy= drop-in goes in place before the reload below reads it, and only where
# systemd knows the directive, which came with systemd 243, because Rocky 8's systemd 239 warns
# about it on every reload. One package serves Fedora and Rocky 9 as well, whose systemd knows it.
# A host whose systemctl prints no version runs no systemd and gets no drop-in either, and a
# systemd too old for it loses the one it had. The lines written here are the directives of
# deploy/linux/tabularr.service.d/oom-policy.conf, which says why the policy is there, and the
# package does not carry that file, because the payload's deploy/ holds only what the supervisor
# runs. SystemdOomPolicyDropInTest keeps the two the same.
OOM_DROP_IN=/usr/lib/systemd/system/tabularr.service.d/oom-policy.conf
SYSTEMD_VERSION="$(systemctl --version 2>/dev/null | sed -n '1s/^systemd \([0-9][0-9]*\).*/\1/p')"
if [ -n "$SYSTEMD_VERSION" ] && [ "$SYSTEMD_VERSION" -ge 243 ]; then
    { echo '# Written by the tabularr package, where systemd knows OOMPolicy=.'; echo '[Service]'; echo 'OOMPolicy=continue'; } > "$OOM_DROP_IN" || true
else
    rm -f "$OOM_DROP_IN"
fi

if [ ! -d /run/systemd/system ]; then
    # A chroot, an image build or a container. That is not a fault, and the closing report
    # says it.
    :
else
    systemctl daemon-reload || true

    if [ -f "$STATE_DIR/first-setup" ]; then
        # Fresh install. systemd-rpm-macros would do this through %%systemd_post, and it
        # is spelled out because that macro is not available on the Debian build rig and a
        # macro that expands to nothing skips enablement without saying so.
        #
        # `preset` alone cannot enable this unit, and the `||` fallback below is not the
        # safety net it looks like. Fedora 44 ships
        # /usr/lib/systemd/system-preset/99-default-disable.preset containing `disable *`,
        # so for a package that ships no preset file of its own, which this is,
        # `systemctl preset` disables the unit and exits 0. `||` never fires, the unit is
        # left disabled, and SHOULD_RUN below reads that as administrator intent. The
        # install then ends with the app not running, not enabled, and not coming back after
        # a reboot, while the .deb on the same build starts it. Enablement is therefore
        # explicit and keyed off is-enabled rather than off preset's exit code, which says
        # nothing about the outcome.
        systemctl preset tabularr.service >/dev/null 2>&1 || true
        systemctl is-enabled --quiet tabularr.service 2>/dev/null || \
            systemctl enable tabularr.service >/dev/null 2>&1 || true
    fi

    # The root updater's watch, on every install and upgrade, because Install Update has nothing
    # to ask without it. Starting a running path unit changes nothing, and the one-shot service it
    # starts is never touched here, because an upgrade from the app runs inside it.
    systemctl enable --now tabularr-update.path >/dev/null 2>&1 || true

    SHOULD_RUN=1
    if ! systemctl is-enabled --quiet tabularr.service 2>/dev/null; then
        # On an upgrade an administrator turned it off. The answer is the enablement links'
        # own, which stay in place through an upgrade. On a fresh install the branch above has
        # already enabled it, so reaching here means enablement failed. Either way, do not
        # start something that will not survive a reboot.
        SHOULD_RUN=0
    fi

    if systemctl is-active --quiet tabularr.service; then
        # A live upgrade replaces the running server and does not touch enablement.
        #
        # There is no port pre-flight on this branch. The process holding server.port is
        # this app, the server about to be replaced, so a check here would report a conflict
        # on every upgrade.
        if [ -n "$PREVIOUS_BUILD" ] && [ -n "$BUILD" ] && [ "$PREVIOUS_BUILD" -gt "$BUILD" ]; then
            log "this is an older version than the one that was installed. If a newer version changed the data, the page offers the backup from before that update and changes nothing until you confirm."
        fi
        log "restarting the service"
        # A restart that the system refuses, as for a masked unit, leaves the old server running,
        # which %%posttrans says.
        systemctl try-restart tabularr.service || : >"$STATE_DIR/not-restarted"
    elif [ "$SHOULD_RUN" = 1 ]; then
        # The port pre-flight runs on the cold-start branch alone, for the reason above.
        # The app's own port is the one checked. Caddy's admin endpoint is a socket in the
        # data root's runtime folder, so it holds no port.
        #
        # The service is started whatever the check says, as the .deb does. run-app.sh waits
        # for a port another program holds and starts within a second of it being free.
        #
        # The check runs as root, because only root can name the process holding a port
        # another account opened. --no-log keeps its report on the console. Its log files
        # would land in logs/, which the account controls like the rest of the data root.
        PORT_CHECK_STATUS=0
        TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$APP_DIR/bin/check-port.php" \
            --wait-seconds=10 --no-log || PORT_CHECK_STATUS=$?

        # A check that could not ask the host has said so, and starts the service too.
        if [ "$PORT_CHECK_STATUS" = 3 ]; then
            log "starting the service, which waits until the port is free"
        else
            log "starting the service"
        fi
        systemctl start tabularr.service || true
    else
        # One word shorter than the .deb's, because dnf 5 puts four characters before it.
        log "the service is turned off here, so it was left stopped"
    fi
fi
rm -f "$STATE_DIR/first-setup"
rmdir "$STATE_DIR" 2>/dev/null || true

# A user who added the package repository holds its public keys in /etc/pki/rpm-gpg, where dnf
# reads them. This replaces that file when it is one the repository published earlier, as the
# .deb does with apt's. It never creates the file, and it leaves one it does not know alone.
KEYRING=/etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr
KEYRING_SHIPPED=/usr/share/tabularr/archive-keyring
if [ -f "$KEYRING" ] && [ ! -L "$KEYRING" ] && [ -f "$KEYRING_SHIPPED/tabularr.asc" ]; then
    KEYRING_HASH="$(sha256sum <"$KEYRING" | cut -d' ' -f1)"
    if grep -qxF "$KEYRING_HASH" "$KEYRING_SHIPPED/superseded.txt"; then
        if install -m 0644 "$KEYRING_SHIPPED/tabularr.asc" "$KEYRING.new" && mv -f "$KEYRING.new" "$KEYRING"; then
            log "refreshed the package repository's public keys in $KEYRING"
        fi
    fi
fi
exit 0

%preun
# $1 == 0 is a real erase. $1 >= 1 means this is the old package stepping aside during an
# upgrade, where the new version's files are installed and its %%post has run. Stopping the
# service here would take the app down on every upgrade, moments after %%post brought it back
# up.
#
# When the incoming version is older, its %%post has already stopped at a config.json this one
# wrote, because rpm runs it before any script of the package it replaces, so this puts back the
# copy kept from before the update, as the service account, because root writes nothing below the
# data root. The script is this package's own, which is still in place, and does nothing when the
# incoming version reads config.json. When it put the copy back, this sets the install up as that
# %%post could not, by starting the service, whose start provisions, says that the error the older
# %%post printed no longer applies, and %%posttrans then reports the install as it is. dnf still ends
# with exit status 1 for that %%post, which is why the manual keeps the hand step for the .rpm. See
# deploy/put-back-settings.php.
if [ "$1" -ge 1 ]; then
    APP_DIR=/opt/tabularr
    export PHPRC="$APP_DIR/deploy/php.posix.ini"
    PUT_BACK="$APP_DIR/deploy/put-back-settings.php"
    if [ -f "$PUT_BACK" ] && [ -x "$APP_DIR/runtime/frankenphp/frankenphp" ] && id tabularr >/dev/null 2>&1; then
        STATUS=0
        runuser -u tabularr -- env TABULARR_DATA_DIR=/var/lib/tabularr PHPRC="$PHPRC" \
            "$APP_DIR/runtime/frankenphp/frankenphp" php-cli "$PUT_BACK" "$APP_DIR" || STATUS=$?
        if [ "$STATUS" = 3 ] && [ -f /var/lib/rpm-state/tabularr/not-set-up ] && [ -d /run/systemd/system ]; then
            if systemctl is-enabled --quiet tabularr.service 2>/dev/null && systemctl restart tabularr.service; then
                rm -f /var/lib/rpm-state/tabularr/not-set-up
                echo "[tabularr] Tabularr started with the copy that was put back, so the error about config.json above no longer applies."
            fi
        fi
    fi
    exit 0
fi

# A real erase. The service is stopped before the files go, because removing frankenphp from
# under a running supervisor leaves systemd restarting a binary that no longer exists.
#
# The stop is the graceful path. systemd SIGTERMs run-app.sh, which forwards it to FrankenPHP
# and waits for in-flight requests to drain, and TimeoutStopSec in the unit is sized for that
# wait.
if [ -d /run/systemd/system ]; then
    systemctl --no-reload disable --now tabularr.service >/dev/null 2>&1 || true
    systemctl --no-reload disable --now tabularr-update.path >/dev/null 2>&1 || true
fi
# The script that deletes what Tabularr stored in the data root, copied out of the program folder
# before its files go, because the command %%postun names runs it from there.
if [ -f /opt/tabularr/deploy/delete-data-root.sh ]; then
    install -d -m 0755 /var/lib/tabularr-removed
    install -m 0644 /opt/tabularr/deploy/delete-data-root.sh /var/lib/tabularr-removed/delete-data-root.sh || true
fi
exit 0

%postun
# The data root is never deleted here.
#
# /var/lib/tabularr holds the library database, and deleting someone's library
# because they ran `dnf remove` is not recoverable. The Windows uninstaller and the .deb make
# the same promise. It is not listed in %%files, so rpm has no claim on it, and this says so.
#
# It carries the same guard as %%preun, for the same reason: on an upgrade this is the old
# package's scriptlet running after the new one is installed and started.
DATA_ROOT=/var/lib/tabularr
# The copy of deploy/delete-data-root.sh that %%preun made before the program files went.
DELETE_SCRIPT=/var/lib/tabularr-removed/delete-data-root.sh

if [ "$1" -ge 1 ]; then
    # Upgrade, where the unit file was just replaced by the new package's copy.
    if [ -d /run/systemd/system ]; then
        systemctl daemon-reload || true
    fi
    exit 0
fi

if [ -d /run/systemd/system ]; then
    systemctl daemon-reload || true
fi

# What %%pre and %%post keep between them, cleared on the way out. Left behind it is a stale
# answer about a package that is gone.
rm -rf /var/lib/rpm-state/tabularr

# What the root updater made, which exists only once an update ran from the app: its record of
# the feeds it accepted, its emptied download folder, and its outcome.
rm -rf /var/lib/tabularr-update /var/cache/tabularr-update /run/tabularr-update
rm -f /run/tabularr-replacing

# Nothing generated is left in /opt to delete. The rendered Caddyfile lives in the data root,
# which is kept. The rmdir stays, because rpm leaves the directory behind whenever anything
# remains in it and an empty one is litter.
rmdir /opt/tabularr 2>/dev/null || true

# The tabularr account is left in place. Deleting it would orphan every file under the
# data root, and a later reinstall would hand those files to whatever uid the name gets next.
if [ -d "$DATA_ROOT" ]; then
    echo "Tabularr was removed. Your library database, settings, logs, backups, and the"
    echo "tools Tabularr downloaded are still in $DATA_ROOT, so a later install"
    echo "picks them up again. Your media files were not touched."
    if [ -f "$DELETE_SCRIPT" ]; then
        echo "To delete the database, settings, logs, backups, and the tools Tabularr"
        echo "downloaded as well, which cannot be undone, run the command below. It deletes"
        echo "only what Tabularr made, so files you put in $DATA_ROOT yourself stay:"
        echo "    sudo bash $DELETE_SCRIPT"
    fi
fi
exit 0

%posttrans
# The closing report.
#
# %%posttrans is the last slot in the transaction, which is why the .deb registers a dpkg
# trigger to get one. rpm has the slot natively, so there is no trigger file here.
#
# Printed from %%post, the report lands in the middle of a dnf transaction and the operator's
# last fifteen lines are other packages being configured. Everything it says is re-derived
# here rather than carried from %%post, because by now the rest of the transaction has
# happened and a variable set earlier would be a claim about a moment that has passed.
APP_DIR=/opt/tabularr
DATA_ROOT=/var/lib/tabularr
FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"
# Every php-cli run below reads the php.ini that turns PHP's URL reads off, as the server
# does under run-app.sh. runuser passes it on to the account's runs.
export PHPRC="$APP_DIR/deploy/php.posix.ini"
SUMMARY="$APP_DIR/bin/install-summary.php"

# A signed-in desktop reloads its icons, so a new logo shows on its panel and menu now. See
# deploy/linux/refresh-icons.sh.
if [ -x "$APP_DIR/desktop/refresh-icons" ]; then
    "$APP_DIR/desktop/refresh-icons" || true
fi

# The weak dependencies, and whether they arrived.
#
# Naming a missing tool here is what makes it diagnosable. The app starts and indexes without
# them, so the only other symptom is every file staying unenriched with nothing pointing at
# why. A missing tool is a note rather than a failure, because it is a supported
# configuration. bin/tool-report.php names only the missing tools, and on EL8, EL9 and
# openSUSE the repositories and commands that install them. deploy/linux/verify-install.sh T17
# reads it.
TOOL_REPORT="$APP_DIR/bin/tool-report.php"
if [ ! -x "$FRANKENPHP" ]; then
    exit 0
fi
# The files of retired tasks that belong to no package, which %%post emptied. rpm has removed the old
# package's own by now.
"$FRANKENPHP" php-cli "$APP_DIR/bin/clean-retired-task-files.php" || true
if [ -f "$TOOL_REPORT" ]; then
    "$FRANKENPHP" php-cli "$TOOL_REPORT" || true
fi

# A payload missing the summary says nothing rather than ending the install with a PHP error
# about a file the operator has never heard of.
if [ ! -f "$SUMMARY" ]; then
    exit 0
fi

# A %%post that refused left this behind, and its reason is printed above.
if [ -f /var/lib/rpm-state/tabularr/not-set-up ]; then
    rm -f /var/lib/rpm-state/tabularr/not-set-up
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --state=not-set-up --service=tabularr || true
    exit 0
fi

if [ ! -d /run/systemd/system ]; then
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --state=no-systemd || true
    exit 0
fi

# %%post's restart was refused, so the old server may still run, and it would answer the probe below.
if [ -f /var/lib/rpm-state/tabularr/not-restarted ]; then
    rm -f /var/lib/rpm-state/tabularr/not-restarted
    rmdir /var/lib/rpm-state/tabularr 2>/dev/null || true
    if systemctl is-active --quiet tabularr.service 2>/dev/null; then
        TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --service=tabularr --state=restart-failed || true
        exit 0
    fi
fi

# `activating` counts as running. Type=exec settles quickly, and a unit caught mid-start is
# coming up rather than failed. The probe waits, so it has its answer either way.
#
# The state is read through a pipe, never a command substitution. zypper's post-transaction
# runner prints the shell trace of a substitution, `++ systemctl is-active tabularr.service`,
# into the operator's terminal, and no other trace line, measured on Leap 16.0 and Tumbleweed.
if systemctl is-active tabularr.service 2>/dev/null | grep -qx -e active -e activating; then
    # A non-zero exit means nothing answered, which the report has already said in words. A
    # package manager must not fail a good install over a health probe.
    # The startup issue is run-app.sh's, and says when the service waits for a port another
    # program holds.
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --service=tabularr \
        --startup-issue=/run/tabularr/startup-issue.txt --wait-seconds=20 || true
elif systemctl is-failed --quiet tabularr.service 2>/dev/null; then
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --service=tabularr --state=failed || true
elif systemctl is-enabled --quiet tabularr.service 2>/dev/null; then
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --service=tabularr --state=stopped || true
else
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --service=tabularr --state=turned-off || true
fi
exit 0

%changelog
* Tue Aug 18 2026 Christian Malazarte <contact@tabularr.com> - %{appversion}-1
- Packaged release. All changes: /opt/tabularr/CHANGELOG.md
