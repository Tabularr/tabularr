# The image deploy/linux/build-desktop.sh compiles the Linux desktop binary in.
#
# It is debian:12 because the binary links the glibc it is built against, and Debian 12 ships
# 2.36. A binary built on a newer system does not start on Debian 12.
# docs/DESKTOP.md "Linux" records the choice.
#
# The packages are Tauri 2's Linux build prerequisites. The image holds no source, so a
# rebuild of the binary reuses this image unchanged. The base is pinned by digest. The apt
# packages are not, because Debian's archive keeps only each package's newest build, so a
# rebuild of this image takes that point release's current headers.
FROM docker.io/library/debian:12@sha256:268fb24c39bca92d326dd83ea3abebe4a3f7751c804ffef23bb6d857dd343ff8

RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        build-essential ca-certificates curl file pkg-config \
        libwebkit2gtk-4.1-dev libssl-dev librsvg2-dev libxdo-dev \
    && rm -rf /var/lib/apt/lists/*

# The toolchain is pinned, because build-desktop.sh refuses a warning in Tabularr's own crate and
# a new compiler can add one. The version is the channel desktop/rust-toolchain.toml names, which
# build-desktop.sh hands over, so the Windows, macOS, and Linux builds use one compiler. It has no
# default here, so a build that names none stops rather than taking another version.
ARG RUST_TOOLCHAIN
ENV RUSTUP_HOME=/usr/local/rustup \
    CARGO_HOME=/usr/local/cargo \
    PATH=/usr/local/cargo/bin:$PATH
# rustup-init is the installer the script at sh.rustup.rs downloads. It is taken for this image's
# architecture from rustup's archive of each release and compared with the SHA-256 that release
# publishes beside it, pinned here, so a file that is not the pinned one stops the build before it
# runs. A new rustup release changes the version and both checksums together.
RUN set -eu; \
    [ -n "${RUST_TOOLCHAIN:-}" ] || { echo "Name the Rust version with --build-arg RUST_TOOLCHAIN." >&2; exit 1; }; \
    rustup_version=1.29.3; \
    case "$(dpkg --print-architecture)" in \
        amd64) triple=x86_64-unknown-linux-gnu; sha256=b1c8cb14e30889e7e2999e6b69e62d9e9b9ffc0f4df8180564d306d9680e6c55 ;; \
        arm64) triple=aarch64-unknown-linux-gnu; sha256=9f608c142e0e38a78957d0661ba1dfaf0b6fb37184cfaa4b9a0aa57af6184282 ;; \
        *) echo "There is no pinned rustup-init for the architecture $(dpkg --print-architecture)." >&2; exit 1 ;; \
    esac; \
    curl --proto '=https' --tlsv1.2 -sSfo /tmp/rustup-init \
        "https://static.rust-lang.org/rustup/archive/$rustup_version/$triple/rustup-init"; \
    echo "$sha256 */tmp/rustup-init" | sha256sum --check --strict; \
    chmod +x /tmp/rustup-init; \
    /tmp/rustup-init -y --no-modify-path --profile minimal --default-toolchain "$RUST_TOOLCHAIN"; \
    rm /tmp/rustup-init; \
    rustc --version
