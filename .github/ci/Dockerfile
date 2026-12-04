# What the pull request checks run in. `.github/ci/run.sh` builds a stage and runs a command in it.
#
# No hosted runner has SQLite 3.50, which the query plan tests need, so the PHP stages build the
# release the app's own Linux runtime carries. `GithubChecksTest` holds the two to one version.

FROM docker.io/library/node:24-trixie@sha256:770709aad57b8fdddbad76e76ce88139b9f8411eff7339bb0d923558498550b4 AS node

# PHP with the extensions the tests use. PCRE2 is the one PHP bundles.
FROM docker.io/library/php:8.5-cli-trixie@sha256:dbf32b33595283b79fd1a37ebc1614bdf1b83d3750daad9a57d67dbb9b96ec16 AS php-base
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        git unzip libavif-dev libffi-dev libfreetype-dev libicu-dev libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-avif --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" ffi gd intl pcntl sockets \
    && rm -rf /var/lib/apt/lists/*
RUN curl -fsSLo /usr/local/bin/composer https://getcomposer.org/download/2.11.2/composer.phar \
    && echo "dd158c0afd41d15fac89e1b4e47b5d42911fe316c3687cd5edac98319b25d028  /usr/local/bin/composer" | sha256sum -c \
    && chmod 0755 /usr/local/bin/composer
# Debian builds SQLite 3.46 with other options. A copy in /usr/local/lib is the one PHP loads.
RUN curl -fsSLo /tmp/sqlite.tar.gz https://www.sqlite.org/2026/sqlite-autoconf-3540100.tar.gz \
    && echo "926ef8d3eab93fbf6e06011901273eec076b25594a4e1cdadd50c987f4f6d64e  /tmp/sqlite.tar.gz" | sha256sum -c \
    && tar -xzf /tmp/sqlite.tar.gz -C /tmp \
    && gcc -O2 -fPIC -shared -Wl,-soname,libsqlite3.so.0 \
        -DSQLITE_ENABLE_COLUMN_METADATA -DSQLITE_ENABLE_DBSTAT_VTAB -DSQLITE_ENABLE_FTS4 -DSQLITE_ENABLE_FTS5 \
        -DSQLITE_ENABLE_MATH_FUNCTIONS -DSQLITE_ENABLE_RTREE -DSQLITE_ENABLE_UNLOCK_NOTIFY \
        /tmp/sqlite-autoconf-3540100/sqlite3.c -o /usr/local/lib/libsqlite3.so.0 -lm \
    && ldconfig && rm -rf /tmp/sqlite* \
    && php -r 'exit(SQLite3::version()["versionString"] === "3.54.1" ? 0 : 1);'
# A test of a refused read proves nothing as root, so the checks run as whoever owns the checkout.
ARG RUN_UID=1000
ARG RUN_GID=1000
RUN groupadd -o -g "$RUN_GID" tester && useradd -o -m -u "$RUN_UID" -g "$RUN_GID" tester
USER tester
WORKDIR /checkout

# The JavaScript tests draw some pages with PHP.
FROM php-base AS javascript
USER root
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && npm --version
USER tester

# The programs the PHP suite runs. Some of its tests run the JavaScript tools.
FROM javascript AS php
USER root
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        ffmpeg inotify-tools iproute2 mediainfo mkvtoolnix procps python3 sqlite3 \
    && rm -rf /var/lib/apt/lists/*
USER tester
