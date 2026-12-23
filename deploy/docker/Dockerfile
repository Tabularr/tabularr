# Tabularr container image.
#
# Build from the repository root, because the context needs src/, bin/ and web/:
#   docker build -f deploy/docker/Dockerfile -t tabularr:dev \
#       --build-arg BUILD_NUMBER="$(( $(git --no-replace-objects rev-list --count HEAD) + $(cat deploy/build-number-base) ))" \
#       --build-arg COMMIT_HASH="$(git rev-parse --short HEAD)" \
#       --build-context runtime=deploy/linux/dist \
#       --secret id=provider_keys,src="$TABULARR_PROVIDER_KEYS" \
#       --build-arg SECRET_READ="$(date +%s)" .
#
# Both build args are required and the build fails without them, so an artifact can name
# the commit it was cut from as on the other two shapes. The count carries the base offset
# from deploy/build-number-base, so an image built by hand reports the number the packaging
# scripts stamp. See docs/VERSIONING.md. `deploy/build.ps1 -Target docker` passes both.
#
# The provider_keys secret is required too. It is the JSON file holding the TMDB and TheTVDB
# project keys, which every released image carries, and it lives outside every repository.
# `--build-arg WITHOUT_PROVIDER_KEYS=1` in its place builds an image that carries neither key.
# Its TMDB and TheTVDB connections ask for the user's own keys, and no release takes it.
#
# SECRET_READ is any value that differs for each build. BuildKit's cache does not know a
# secret's contents, and a cached step would keep an earlier build's keys.
#
# The payload and the install-time sequence match the .deb. The amd64 image runs the runtime
# the .deb bundles, and the arm64 image the same recipe built on an arm64 machine. The
# entrypoint is PID 1 rather than something systemd starts. docs/PACKAGING.md "The container
# image" describes this file.
#
# The build reads the runtime from a named build context, which deploy/build.ps1 passes:
#   --build-context runtime=deploy/linux/dist
# deploy/linux/build-frankenphp.sh writes that folder, and .dockerignore keeps it out of the
# main context, so the 140 MB binary is never copied twice. An arm64 build reads
# frankenphp-linux-aarch64 there, which only an arm64 machine builds.

# The base image, pinned by digest.
#
# A digest names one image, so every build on any machine on any day starts from the same
# Debian, whatever the daemon has cached. The tag beside it is for the reader and is ignored
# when a digest is present. The digest is an index, and each architecture takes its own image
# from it.
#
# DEBIAN_IMAGE is Debian 13 slim as published on 2026-11-04. Moving it is a digest change and a
# run of the Docker and Podman columns of deploy/linux/verify-install.sh on both architectures.
# deploy/build.ps1 never passes it, and Tests\Unit\Deployment\DockerPayloadTest fails a
# reference without a digest.
ARG DEBIAN_IMAGE=debian:trixie-slim@sha256:a72b4433de1cf7d6bae0c4cee74d0547f58601a643b3375f070c51600d63b6b2

# Stage 0, the runtime, one per architecture.
#
# Each takes the static runtime deploy/linux/build-frankenphp.sh builds for it, with the
# extensions composer.json declares and nothing else, so the two differ only in the file.
FROM ${DEBIAN_IMAGE} AS runtime-amd64
ARG DEBIAN_IMAGE
LABEL org.opencontainers.image.base.name="${DEBIAN_IMAGE}"
COPY --from=runtime --chmod=0755 frankenphp-linux-x86_64 /usr/local/bin/frankenphp

FROM ${DEBIAN_IMAGE} AS runtime-arm64
ARG DEBIAN_IMAGE
LABEL org.opencontainers.image.base.name="${DEBIAN_IMAGE}"
COPY --from=runtime --chmod=0755 frankenphp-linux-aarch64 /usr/local/bin/frankenphp

# dovi_tool, which the Dolby Vision tasks run, is not a Debian package, so each architecture takes
# the static build its release publishes, checked against the SHA-256 the release's own `digest`
# field gives, the pin src/Tools/Provisioning/ToolDownloadCatalog.php holds for the same files.
# Only the program reaches the image.
FROM ${DEBIAN_IMAGE} AS dovi-tool-amd64
ADD --checksum=sha256:1844258e13c26607b32224bf1fa82b595d3b35949f5467405fda560daad32b3f \
    https://github.com/quietvoid/dovi_tool/releases/download/2.3.4/dovi_tool-2.3.4-x86_64-unknown-linux-musl.tar.gz /dovi_tool.tar.gz

FROM ${DEBIAN_IMAGE} AS dovi-tool-arm64
ADD --checksum=sha256:b4f22a7db56954efe4ed8d02276d0f991799e84602f3584711be6c9df950cb15 \
    https://github.com/quietvoid/dovi_tool/releases/download/2.3.4/dovi_tool-2.3.4-aarch64-unknown-linux-musl.tar.gz /dovi_tool.tar.gz

FROM dovi-tool-${TARGETARCH} AS dovi-tool
RUN mkdir /out && tar -xzf /dovi_tool.tar.gz -C /out && /out/dovi_tool --version

# The key file is checked in a stage of its own, which every later stage waits for, so a build
# without it stops before composer and apt run. Nothing of this stage reaches the image.
#
# The secret is not `required`, because BuildKit's own refusal names no build argument.
FROM runtime-${TARGETARCH} AS provider-keys
ARG WITHOUT_PROVIDER_KEYS=
ARG SECRET_READ=
COPY deploy/stamp-provider-keys.php /
RUN --mount=type=secret,id=provider_keys \
    case "$WITHOUT_PROVIDER_KEYS" in \
        "" | 1) ;; \
        *) echo "WITHOUT_PROVIDER_KEYS takes 1 or nothing" >&2; exit 1 ;; \
    esac; \
    if [ -z "$WITHOUT_PROVIDER_KEYS" ]; then \
        frankenphp php-cli /stamp-provider-keys.php --check --keys=/run/secrets/provider_keys \
            "--keys-option=Pass its path with --secret id=provider_keys,src=<path>." \
            "--without-option=--build-arg WITHOUT_PROVIDER_KEYS=1" || exit 1; \
    fi; \
    touch /checked

# BuildKit sets TARGETARCH for the platform being built. It stays undeclared, because a
# declared TARGETARCH reaches this line empty on Docker 26.1's BuildKit.
#
# The runtime's PHP has no `php` command, so a two-line wrapper gives composer's shebang and
# the help stage one. ca-certificates gives OpenSSL and curl the store they read under /etc/ssl.
FROM runtime-${TARGETARCH} AS base
RUN --mount=from=provider-keys,source=/checked,target=/run/provider-keys-checked \
    apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && printf '#!/bin/sh\nexec /usr/local/bin/frankenphp php-cli "$@"\n' > /usr/local/bin/php \
    && chmod 0755 /usr/local/bin/php

# Stage 1, vendor/.
#
# It is resolved against the image's PHP and never copied from the host, because a vendor/
# built on the Windows development host carries that host's platform assumptions. It is a
# stage of its own so a source-only change does not re-run composer, and so composer never
# reaches the final image.
FROM base AS vendor

# Pinned by digest for the reason the base is. Composer 2.10.3.
COPY --from=composer/composer:2.10.3-bin@sha256:206a6dc365fd66aac01e2744d8a6bc898108e802b1bcdde1cd782da788bf1db9 /composer /usr/bin/composer

# --prefer-dist downloads zipped archives and composer needs something to open them. Without
# this it stops with "The zip extension and unzip/7z commands are both missing". unzip comes
# from apt rather than the zip PHP extension because it is a fraction of the build time, and
# this stage is discarded, so the runtime image needs neither.
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /build
COPY composer.json composer.lock ./
# --no-scripts and --no-autoloader come first, because with only the two manifests present
# there is no source to autoload. The classmap is generated after the source arrives, below.
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY src ./src
COPY bin ./bin
# --classmap-authoritative stays because the image is rebuilt for every change and nothing
# syncs a checkout into a container, so the map is complete for the tree it ships with. A
# Linux package keeps PSR-4 as a fallback for that reason.
# Tests\Unit\Deployment\ShippedClassMapTest pins each shape's choice.
RUN composer dump-autoload --no-dev --classmap-authoritative

# A library's own tests, which Composer installs with it where its archive holds them, and which the
# app never runs.
RUN find vendor -mindepth 3 -maxdepth 3 -type d \( -name test -o -name tests \) -exec rm -rf {} +

# Stage 2, the help pages.
#
# tools/build-help.php renders the website's guide and manual pages into help/. It needs
# league/commonmark and symfony/yaml, which the shipped --no-dev vendor/ leaves out, so it runs
# on the site's own packages from site/composer.lock, installed here, and takes the vendor
# stage's autoloader for the App\ classes it links with. .dockerignore lets in only the parts of
# site/ the build reads, and this stage is discarded, so help/ is all of it the image gets.
# Tests\Unit\Deployment\DockerPayloadTest gates it. See docs/HELP_PAGES.md "The build".
FROM vendor AS help

WORKDIR /build/site
COPY site ./
RUN composer install --working-dir=/build/site --no-dev --no-scripts --no-interaction --prefer-dist

WORKDIR /build
COPY tools/build-help.php tools/build-help-core.php ./tools/
RUN php tools/build-help.php --out=/build/help --site=/build/site \
    --autoload=/build/vendor/autoload.php --autoload=/build/site/vendor/autoload.php

# Stage 3, the image.
#
# It inherits its base's org.opencontainers.image.base.name label, so `docker image inspect`
# answers which base an archive holds.
FROM base

# tini is PID 1. The app spawns scheduler, task and mediainfo workers, and a process that
# outlives its parent reparents to PID 1. Without a real init those become zombies, and
# without signal forwarding `docker stop` never reaches the supervisor.
#
# The media tools are installed here rather than left to the operator. The .deb makes them
# Recommends because the host may already have them and their paths are configurable. A
# container has no host to borrow from, so an image without them cannot do its job. They are
# most of the image's size.
#
# inotify-tools is here for the same reason and costs about 100 kB. It provides
# `inotifywait`, which the per-path "Monitor with inotify" option shells out to, and without
# it the option saves, reports itself inactive and watches nothing. It is a userspace
# package rather than the kernel's inotify, which is always present, so its absence is worth
# fixing here rather than reporting as an unsupported host.
#
# tesseract-ocr reads image-based subtitles as text for the task that converts them. Tabularr
# downloads the language models it reads with into the data folder, as it does on every system,
# so Debian's own English model that comes with the package is never read. bzip2 is here because
# the speech language model, which Settings, Media Tools installs only when a person presses its
# Install, comes from sherpa-onnx as a .tar.bz2, and GNU tar runs the bzip2 program to unpack it.
# It costs about 100 kB, and a container cannot keep a package a person installs in it by hand.
RUN apt-get update \
    && apt-get install -y --no-install-recommends tini ffmpeg mediainfo mkvtoolnix inotify-tools tesseract-ocr bzip2 \
    && rm -rf /var/lib/apt/lists/*
COPY --from=dovi-tool --chmod=755 /out/dovi_tool /usr/local/bin/dovi_tool

WORKDIR /app

# Every copy from the build context sets mode 755. The context keeps its own modes, and
# deploy/build.ps1 builds from a Windows folder that WSL shows as 0777 throughout, so a plain
# COPY would hand every file to anyone in the container, the app's own account included. A
# chmod in a later layer would store all of /app a second time. The RUN that creates the
# account fails the build if anything under /app is still writable by group or others.
COPY --chmod=755 src ./src
COPY --chmod=755 bin ./bin
COPY --chmod=755 deploy ./deploy
COPY --chmod=755 web ./web
COPY --chmod=755 api ./api
COPY --chmod=755 Caddyfile.template composer.json composer.lock README.md CHANGELOG.md LICENSE NOTICE THIRD-PARTY-NOTICES.txt ./
COPY --from=vendor /build/vendor ./vendor
COPY --from=help /build/help ./help

# The build number, stamped into the copy the image runs.
#
# An unstamped AppVersion reads `0.1.0-beta`, with no build number and no commit, beside an
# archive named for the version it was cut from. The .deb and the .rpm both treat an
# untraceable artifact as a fatal build error, and an unstamped version also cannot be
# compared against a release by the in-app update check.
#
# The numbers arrive as build args and cannot be computed here. `.git/` is excluded from the
# build context, because it is large and carries no runtime value, so there is no repository
# inside this build for `git rev-list` to count. deploy/build.ps1 has computed both on the
# Windows side, where git can read a worktree's .git pointer.
#
# ARG is declared immediately before its use rather than at the top of the stage. A build
# arg invalidates the layer cache from the point its value is read, and BUILD_NUMBER changes
# on every commit, so declaring it earlier would re-run the apt install and both COPYs on
# every build.
#
# The grep guards are why the failure is here rather than in a silent sed. sed reports
# success whether or not it substituted anything, so a renamed or reshaped constant would
# produce an image that looks stamped and is not. deploy/linux/stage-payload.sh carries the
# same guards, and the committed spelling they depend on is gated by
# Tests\Unit\Deployment\VersionStampTest.
ARG BUILD_NUMBER
ARG COMMIT_HASH
RUN set -eu; \
    if [ -z "${BUILD_NUMBER:-}" ] || [ -z "${COMMIT_HASH:-}" ]; then \
        echo "BUILD_NUMBER and COMMIT_HASH build args are required: an image that cannot name" >&2; \
        echo "the commit it was built from defeats the point of carrying a version at all." >&2; \
        echo "Use deploy/build.ps1 -Target docker, or pass both --build-arg values by hand" >&2; \
        echo "(see the header of this file)." >&2; \
        exit 1; \
    fi; \
    grep -q "const string BUILD = '';" src/Core/AppVersion.php \
        || { echo "no unstamped BUILD constant in src/Core/AppVersion.php" >&2; exit 1; }; \
    grep -q "const string COMMIT = '';" src/Core/AppVersion.php \
        || { echo "no unstamped COMMIT constant in src/Core/AppVersion.php" >&2; exit 1; }; \
    sed -i "s/const string BUILD = '';/const string BUILD = '${BUILD_NUMBER}';/" src/Core/AppVersion.php; \
    sed -i "s/const string COMMIT = '';/const string COMMIT = '${COMMIT_HASH}';/" src/Core/AppVersion.php

# What the image is, for a registry and for tools/prepare-release.php, which refuses an image of
# another version or commit. The source label links the package to its repository on GitHub.
#
# The last label is empty on an image that carries the provider keys.
ARG APP_VERSION=
ARG WITHOUT_PROVIDER_KEYS=
LABEL org.opencontainers.image.title="Tabularr" \
    org.opencontainers.image.description="Library manager for movies, series, and music" \
    org.opencontainers.image.licenses="AGPL-3.0-or-later" \
    org.opencontainers.image.url="https://tabularr.com" \
    org.opencontainers.image.documentation="https://tabularr.com/guides/getting-started/install-with-docker" \
    org.opencontainers.image.source="https://github.com/tabularr/tabularr" \
    org.opencontainers.image.vendor="Christian Malazarte" \
    org.opencontainers.image.version="${APP_VERSION}" \
    org.opencontainers.image.revision="${COMMIT_HASH}" \
    com.tabularr.without-provider-keys="${WITHOUT_PROVIDER_KEYS}"

# The metadata provider project keys, stamped into the copy the image runs, as the Linux
# stager stamps its stage.
#
# The key file arrives as a build secret rather than a build arg, because an arg's value is
# kept in the image's history and a secret is mounted for this one step only. The stamper
# refuses a missing key and never prints one. Tests\Unit\Deployment\ProviderKeyStampTest
# gates it.
ARG SECRET_READ=
RUN --mount=type=secret,id=provider_keys \
    if [ -z "$WITHOUT_PROVIDER_KEYS" ]; then \
        frankenphp php-cli deploy/stamp-provider-keys.php --keys=/run/secrets/provider_keys \
            --target=src/Connections/Registry/ProviderProjectKeys.php; \
    fi

# The image has to carry both signing keys, and its runtime has to check a signature with them.
RUN frankenphp php-cli deploy/check-update-keys.php

# Other shapes' build material has no business in the image, and shipping the Debian
# maintainer scripts here would put a second copy somewhere nobody updates.
#
# The Windows supervisor pair is named explicitly. run-app.ps1 and the php.windows.ini it
# renders live at the root of deploy/, so removing the deploy/windows directory walks past
# both. deploy/docker stays, because entrypoint.sh, healthcheck.php, and holds-data.php are in
# it and this image runs all three.
#
# deploy/docker/dist is removed even though deploy/docker stays, because it is where
# `docker save` writes an archive of this image. Left in place, the next build copies the
# previous image inside the new one and roughly doubles it. deploy/linux/, deploy/rpm/,
# deploy/arch/ and deploy/podman/ go because they are how the other shapes are built rather
# than part of any of them.
#
# This list is a second copy of the stager's trim list and has drifted from it before, so
# deploy/linux/verify-install.sh's artifact-hygiene row checks a built image against it.
#
# The contract is the same everywhere. An installed tree needs run-app.sh, php.posix.ini,
# check-runtime-extensions.php, and notify-status.php, plus deploy/docker/ on this shape for the
# entrypoint and the healthcheck. notify-status.php stays because run-app.sh names it, although
# the supervisor runs it only under a systemd unit, so every file a script in the image names is
# in the image. Everything else under deploy/ is build-time or another platform's.
RUN rm -rf ./deploy/windows ./deploy/debian ./deploy/rpm ./deploy/linux ./deploy/podman \
    ./deploy/arch ./deploy/lab ./deploy/macos ./deploy/homebrew ./deploy/repository ./deploy/release-signing ./deploy/notices \
    ./deploy/docker/dist ./deploy/run-app.ps1 ./deploy/php.windows.ini \
    ./deploy/render-php-ini.ps1 ./deploy/git-hooks ./deploy/build.ps1 ./deploy/build.cmd \
    ./deploy/website.ps1 ./deploy/website.cmd \
    ./deploy/build-number-base ./deploy/frankenphp.json ./deploy/check-frankenphp-pin.php \
    ./deploy/check-update-keys.php ./deploy/stamp-provider-keys.php ./deploy/tabularr-update.php ./deploy/put-back-settings.php \
    ./deploy/restart-after-failed-setup.sh ./deploy/delete-data-root.sh

# The extension gate runs against the runtime this image has, with the script the .deb
# build uses and the same source of truth in composer.json, suggestions included. A missing
# extension fails the build and names itself, rather than failing at run time somewhere that
# points nowhere near here.
RUN frankenphp php-cli deploy/check-runtime-extensions.php --with-suggested=all

# The base's Mercure passes the rule every start applies, or the build fails.
#
# This runs the entrypoint's provision and render against a throwaway data root, so it reads
# this image's frankenphp the way a start does. A Mercure the app cannot serve exits 78 with
# MercureModule's message naming the version and what to install, and the build stops
# there rather than at every container start. The mercure line it prints goes to the build
# log. The data root and its keys are removed in the same layer.
RUN set -eu; \
    root="$(mktemp -d)"; \
    TABULARR_DATA_DIR="$root" frankenphp php-cli bin/provision.php >/dev/null; \
    rendered="$(TABULARR_DATA_DIR="$root" frankenphp php-cli bin/render-caddyfile.php --write --details)"; \
    printf '%s\n' "$rendered" | grep 'mercure:'; \
    rm -rf "$root"

# The same gate, for the three programs the entrypoint's privileged prologue is built on.
# All three come from base packages, usermod and groupmod from shadow and setpriv from
# util-linux, and none is declared as a dependency anywhere. Without this a base-image change
# that dropped one fails at `docker run`, in the block that drops privileges, on somebody
# else's NAS. `--help` rather than `command -v`, because a program that is present and
# cannot run is the more interesting failure.
RUN set -eu; \
    for tool in setpriv usermod groupmod; do \
        command -v "$tool" >/dev/null 2>&1 \
            || { echo "$tool is missing: entrypoint.sh cannot adopt PUID/PGID without it" >&2; exit 1; }; \
    done; \
    setpriv --help >/dev/null

# No file in the image carries a capability, and the build refuses if one does.
#
# The official FrankenPHP image ships `frankenphp` with `cap_net_bind_service=ep`, and a base
# that does the same breaks every start. That xattr is
# incompatible with the empty capability bounding set the entrypoint drops into. execve()
# refuses a file whose permitted capabilities are not a subset of the caller's bounding set,
# with EPERM, which presents as `/usr/local/bin/frankenphp: Operation not permitted` and
# took 14 of 28 lab harness rows down at once.
#
# Removing the capability costs nothing. `--no-new-privs` is in the drop, and it already
# means file capabilities are never granted at exec, so the app cannot use this one. The app
# binds 7676 and Docker publishes ports, so nothing in this image binds below 1024.
#
# The check matters more than the strip. A base-image bump that reintroduces a capability
# anywhere would otherwise break every container start with a message naming neither
# capabilities nor this line.
RUN set -eu; \
    setcap -r /usr/local/bin/frankenphp 2>/dev/null || true; \
    remaining="$(getcap -r /usr /bin /sbin /app 2>/dev/null || true)"; \
    if [ -n "$remaining" ]; then \
        echo "file capabilities are present in this image and the entrypoint drops into an" >&2; \
        echo "empty bounding set, so execve() of these would fail with EPERM at every start:" >&2; \
        echo "$remaining" >&2; \
        exit 1; \
    fi

# The runtime user.
#
# The app runs as uid 1000 by default, and as PUID/PGID or `--user` for anything else. Port
# 7676 is above 1024, so nothing here needs a capability.
#
# /app is not chown'd to that user. Chowning it makes uid 1000 the only user this image can
# run as, and a NAS whose convention is a different uid, such as TrueNAS SCALE's 568, then
# gets a container that dies before anything the operator can see. The rendered Caddyfile
# goes to /data/runtime/Caddyfile, at App\Config\AppDataRoot::caddyfilePath(), so nothing
# writes into /app at run time and `user: 568:568` starts clean. See docs/PACKAGING.md "Run the
# container as whoever owns the data".
#
# /app stays root-owned and world-readable, which is what a program directory should be.
# Only /data changes hands.
#
# Caddy's own state, the certificate cache and the autosave, goes under /data through the
# XDG variables rather than into a home directory that is not persisted. The .deb gets this
# by pointing HOME at its data root, and a container without it writes to a layer that is
# discarded on every recreate.
#
# `--home-dir /nonexistent` does not conflict with the `HOME` of /data below, because
# everything that looks for a home reads the environment variable. The passwd entry is not
# the data root, because `usermod -u` chowns the tree at the user's passwd home recursively,
# following mounts, with none of the guards the entrypoint's own chown has. With /data as
# the passwd home, a PUID remap on a container whose operator bind-mounted media at
# /data/media would rewrite the ownership of that library from inside shadow, where
# entrypoint.sh could not stop it. /nonexistent has nothing to walk. See
# take_ownership_of_the_data_root() in deploy/docker/entrypoint.sh.
RUN groupadd --gid 1000 tabularr \
    && useradd --uid 1000 --gid 1000 --home-dir /nonexistent --no-create-home tabularr \
    && mkdir -p /data \
    && chown -R tabularr:tabularr /data \
    && chmod -R a+rX /app \
    && chmod 0755 /app/deploy/run-app.sh /app/deploy/docker/entrypoint.sh \
    && writable="$(find /app -perm /022 ! -type l | head -n 5)" \
    && if [ -n "$writable" ]; then \
        echo "these files under /app are writable by group or others, and the app must not be able to change its own code:" >&2; \
        echo "$writable" >&2; \
        exit 1; \
    fi

# PHPRC names the php.ini that turns off PHP's URL reads, for the server, its workers and a
# command run with `docker exec`. deploy/run-app.sh names the same file. LANG gives every
# process the UTF-8 locale, which Debian's image leaves unset, because a media tool under the
# POSIX locale reads nothing from a file whose path holds a character outside ASCII.
ENV TABULARR_DATA_DIR=/data \
    PHPRC=/app/deploy/php.posix.ini \
    HOME=/data \
    XDG_CONFIG_HOME=/data/.config \
    XDG_DATA_HOME=/data/.local/share \
    GOMEMLIMIT=64MiB \
    MALLOC_ARENA_MAX=2 \
    MALLOC_TRIM_THRESHOLD_=131072 \
    MALLOC_MMAP_THRESHOLD_=131072 \
    LANG=C.UTF-8

# There is no USER line, and the app still never runs as root.
#
# The absent `USER` is what lets the entrypoint adopt PUID/PGID, because remapping an
# account needs the privilege to do it and a container that has already dropped to uid 1000
# has none. `deploy/docker/entrypoint.sh` spends its first twenty lines as root, validating
# the ids, remapping the account, taking ownership of the data root and calling `setpriv`,
# then re-execs itself as that user. The app, the supervisor, the workers and every line of
# the entrypoint below its prologue are unprivileged.
# docs/PACKAGING.md "The container image" states the trade.
#
# Two consequences follow:
#
#   - tini, as PID 1, stays root for the life of the container. It forwards signals and
#     reaps zombies, and runs no application code.
#   - `docker exec` without `-u` lands as root. Anything that writes into /data through
#     `docker exec` passes `-u`, or it leaves root-owned files in a data root the app cannot
#     then rewrite. deploy/linux/verify-install.sh's `exec_as_app()` is the pattern to copy.
#
# `--user <uid>:<gid>` works and skips all of the above (T21). With no privilege to remap,
# the entrypoint says so and runs as whoever it was given.

# config.json, the databases and the logs. The one piece of state.
VOLUME ["/data"]

EXPOSE 7676

# The stop grace period is sized to outlast run-app.sh's own 30 s polite-stop timer.
# Docker's default is 10 s, which SIGKILLs the container mid-drain and reads as a clean stop
# until a half-finished job turns up. `docker run` does not read this, so pass
# `--stop-timeout 45` or use the compose file, which sets stop_grace_period.
STOPSIGNAL SIGTERM

# The healthcheck drops to the app's account, and besides the entrypoint it is the only
# thing in the image that has to.
#
# Docker runs HEALTHCHECK as the image's user rather than as whatever the entrypoint became,
# and this image declares no USER, so without the branch below it would run as root every 30
# seconds for the life of the deployment. Anything it created would be a root-owned file
# inside a data root owned by the app's uid, and the app would fail on it later somewhere
# naming neither root nor this check.
#
# `id -u tabularr` is the remapped uid, because the entrypoint's `usermod` rewrote
# /etc/passwd inside this container, so the passwd entry is the live answer whatever PUID
# said. The `else` arm covers `--user`, where there is no privilege to drop and none needed.
#
# One failure counts, because the check itself asks for 75 s before it reports silence, and the
# timeout leaves that room. A refused start is then unhealthy at the first check, where three
# failures 30 s apart left it at `health: starting` for 80 s. A start that is only slow keeps the
# first check waiting, so it is healthy as soon as the app answers. The start period
# makes Docker 25 and later check as it ends rather than 30 s after the start, and it is short
# because a failure of a check that began inside it does not count.
# docs/PROCESS_LIFECYCLE.md "The container's health" has what each state reads as.
#
# healthcheck.php stays read-only regardless, and
# Tests\Unit\Deployment\ContainerUidRemapTest asserts that, because a check that writes as
# the app user is less bad rather than good.
HEALTHCHECK --interval=30s --timeout=90s --start-period=1s --retries=1 \
    CMD if [ "$(id -u)" = 0 ]; then \
            exec setpriv --reuid "$(id -u tabularr)" --regid "$(id -g tabularr)" \
                --clear-groups --inh-caps=-all --bounding-set=-all --no-new-privs \
                frankenphp php-cli /app/deploy/docker/healthcheck.php; \
        else \
            exec frankenphp php-cli /app/deploy/docker/healthcheck.php; \
        fi

ENTRYPOINT ["/usr/bin/tini", "--", "/app/deploy/docker/entrypoint.sh"]
