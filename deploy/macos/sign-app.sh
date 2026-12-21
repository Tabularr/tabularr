#!/usr/bin/env bash
#
# Signs Tabularr.app with a Developer ID and the hardened runtime, signs, notarizes and staples
# its disk image, and signs the Homebrew server tarball.
#
# It runs on the Linux build rig with rcodesign, so the private key never reaches a Mac. The Mac
# builds the app and the image around it with deploy/macos/build-app.sh:
#
#   on the Mac   deploy/macos/build-app.sh --payload <tarball> --app-only
#   on the rig   deploy/macos/sign-app.sh --app Tabularr-<version>.app.tar.gz
#   on the Mac   deploy/macos/build-app.sh --signed-app Tabularr-<version>.signed.tar.gz
#   on the rig   deploy/macos/sign-app.sh --image Tabularr-<version>.dmg
#
# The Homebrew tarball is signed on the rig alone, right after deploy/macos/stage-payload.sh packs
# it, and the app above is built from the signed tarball:
#
#   on the rig   deploy/macos/sign-app.sh --server tabularr-<version>-macos-arm64.tar.gz
#
# --app adds the server bundle deploy/run-app.sh would otherwise build on the user's Mac,
# because a Developer ID signature can only be made here. It signs every Mach-O file with the
# hardened runtime, the server's with deploy/macos/entitlements/server.plist, and packs the result
# as Tabularr-<version>.signed.tar.gz beside the input unless --out names another folder. The
# last line on stdout is `APP=<path>`.
#
# --server signs the tarball's frankenphp with the hardened runtime and the server's entitlements,
# adds the server bundle as deploy/macos/server-bundle/Tabularr.app with the tarball's version,
# signed the same way, and puts the signed tarball in place of the one given, or in the folder
# --out names. The Mac window opens only a Server that carries this signature, and
# deploy/run-app.sh runs the bundle as it is. The last two lines on stdout are `SHA256=<hash>` and
# `TARBALL=<path>`.
#
# --image signs the image in place, sends it to Apple's notary service, waits for the verdict and
# staples the ticket to it. A wait that fails, as when a poll of Apple's service drops, is asked
# again for the same submission. --no-notarize stops after the signature. The last line on stdout
# is `DMG=<path>`.
#
# The identity comes from a file outside every repository, named by --identity or by
# TABULARR_SIGNING_IDENTITY, of KEY=VALUE lines:
#
#   SIGN_KEY       the private key, PEM
#   SIGN_CERT      the Developer ID Application certificate, PEM or DER
#   SIGN_IDENTITY  the certificate's common name, Developer ID Application: <name> (<team>)
#   TEAM_ID        the Team ID the certificate carries
#   NOTARY_KEY     the App Store Connect API key as `rcodesign encode-app-store-connect-api-key`
#                  writes it, for --image
#
# A relative path resolves from the file's folder. The script checks the certificate against
# SIGN_IDENTITY and TEAM_ID and the key against the certificate, and prints none of them.
# rcodesign names the certificate as it signs, so its output is kept in a log and shown only
# after a failure, with every line that names the identity or the Team ID left out.
# RCODESIGN names rcodesign when it is not on PATH. NOTARY_RETRY_SECONDS is the pause before a
# failed wait is asked again, 30 by default.

set -euo pipefail

APP_INPUT=""
IMAGE=""
SERVER_INPUT=""
OUT=""
NOTARIZE=1
IDENTITY_FILE="${TABULARR_SIGNING_IDENTITY:-}"

while [ $# -gt 0 ]; do
    case "$1" in
    --app)
        APP_INPUT="$2"
        shift 2
        ;;
    --image)
        IMAGE="$2"
        shift 2
        ;;
    --server)
        SERVER_INPUT="$2"
        shift 2
        ;;
    --out)
        OUT="$2"
        shift 2
        ;;
    --identity)
        IDENTITY_FILE="$2"
        shift 2
        ;;
    --no-notarize)
        NOTARIZE=0
        shift
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

MACOS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RCODESIGN="${RCODESIGN:-rcodesign}"
SERVER_ENTITLEMENTS="$MACOS_DIR/entitlements/server.plist"

log() { echo "[sign-app] $*" >&2; }
WORK=""
trap '[ -z "$WORK" ] || rm -rf "$WORK"' EXIT
die() {
    echo "[sign-app] error: $*" >&2
    exit 1
}

# rcodesign on Windows matches a scoped setting against a path spelled with backslashes, so the
# nested code it signs there loses its hardened runtime and entitlements without an error.
[ "$(uname -s)" = Linux ] || die "this script runs on the Linux build rig, because rcodesign elsewhere drops the settings of nested code"
STEPS=0
for STEP in "$APP_INPUT" "$IMAGE" "$SERVER_INPUT"; do
    [ -z "$STEP" ] || STEPS=$((STEPS + 1))
done
[ "$STEPS" -le 1 ] || die "--app, --image and --server are separate steps, so give one"
[ -n "$APP_INPUT" ] || [ -n "$IMAGE" ] || [ -n "$SERVER_INPUT" ] \
    || die "--app names the app tarball from build-app.sh --app-only, --image names the disk image, or --server names the server tarball"
command -v "$RCODESIGN" >/dev/null || die "no rcodesign at $RCODESIGN; set RCODESIGN"
command -v openssl >/dev/null || die "openssl is not installed"

# The identity file's values. Only the five keys are read, and a value is never executed.
SIGN_KEY=""
SIGN_CERT=""
SIGN_IDENTITY=""
TEAM_ID=""
NOTARY_KEY=""

read_identity() {
    local file="$1" dir line key value
    [ -n "$file" ] || die "name the identity file with --identity or TABULARR_SIGNING_IDENTITY"
    [ -f "$file" ] || die "no identity file at $file"
    dir="$(cd "$(dirname "$file")" && pwd)"
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%$'\r'}"
        case "$line" in '' | '#'*) continue ;; esac
        key="${line%%=*}"
        value="${line#*=}"
        [ "$key" != "$line" ] || die "the identity file holds a line that is not KEY=VALUE"
        case "$value" in \"*\") value="${value:1:${#value}-2}" ;; \'*\') value="${value:1:${#value}-2}" ;; esac
        case "$key" in
        SIGN_KEY | SIGN_CERT | NOTARY_KEY)
            case "$value" in /*) ;; ?*) value="$dir/$value" ;; esac
            ;;
        SIGN_IDENTITY | TEAM_ID) ;;
        *) die "the identity file names $key, which is not one of SIGN_KEY, SIGN_CERT, SIGN_IDENTITY, TEAM_ID and NOTARY_KEY" ;;
        esac
        printf -v "$key" '%s' "$value"
    done < "$file"
}

# The certificate's subject field $2, one of CN and OU, read as PEM or as DER.
subject_field() {
    local subject
    subject="$(openssl x509 -in "$1" -noout -subject -nameopt multiline,utf8,-esc_msb 2>/dev/null \
        || openssl x509 -inform DER -in "$1" -noout -subject -nameopt multiline,utf8,-esc_msb 2>/dev/null)" || return 1
    case "$2" in
    CN) printf '%s\n' "$subject" | sed -n 's/^ *commonName *= *//p' | head -n 1 ;;
    OU) printf '%s\n' "$subject" | sed -n 's/^ *organizationalUnitName *= *//p' | head -n 1 ;;
    esac
}

public_key_of_certificate() {
    openssl x509 -in "$1" -noout -pubkey 2>/dev/null || openssl x509 -inform DER -in "$1" -noout -pubkey 2>/dev/null
}

# The rcodesign arguments that load the key and the certificate.
SIGNER=()

check_identity() {
    [ -f "$SIGN_KEY" ] || die "SIGN_KEY names no file"
    [ -f "$SIGN_CERT" ] || die "SIGN_CERT names no file"
    [ -n "$SIGN_IDENTITY" ] || die "the identity file sets no SIGN_IDENTITY"
    [[ "$TEAM_ID" =~ ^[A-Z0-9]{10}$ ]] || die "TEAM_ID is not ten capital letters and digits"
    case "$SIGN_IDENTITY" in
    "Developer ID Application: "*" ($TEAM_ID)") ;;
    *) die "SIGN_IDENTITY is not a Developer ID Application identity of TEAM_ID" ;;
    esac

    local cn ou
    cn="$(subject_field "$SIGN_CERT" CN)" || die "SIGN_CERT is not a certificate openssl can read"
    ou="$(subject_field "$SIGN_CERT" OU)"
    [ "$cn" = "$SIGN_IDENTITY" ] || die "the certificate's common name is not SIGN_IDENTITY"
    [ "$ou" = "$TEAM_ID" ] || die "the certificate's organizational unit is not TEAM_ID"
    openssl x509 -in "$SIGN_CERT" -noout -checkend 0 >/dev/null 2>&1 \
        || openssl x509 -inform DER -in "$SIGN_CERT" -noout -checkend 0 >/dev/null 2>&1 \
        || die "the certificate has expired"
    [ "$(public_key_of_certificate "$SIGN_CERT")" = "$(openssl pkey -in "$SIGN_KEY" -pubout 2>/dev/null)" ] \
        || die "SIGN_KEY is not the key of SIGN_CERT"

    SIGNER=(--pem-file "$SIGN_KEY")
    if grep -q -- '-----BEGIN CERTIFICATE-----' "$SIGN_CERT"; then
        SIGNER+=(--pem-file "$SIGN_CERT")
    else
        SIGNER+=(--certificate-der-file "$SIGN_CERT")
    fi
}

# Runs rcodesign with the arguments given, its output kept in $WORK/rcodesign.log. After a
# failure it prints that output, less every line that names the identity or the Team ID.
rcodesign_quietly() {
    "$RCODESIGN" "$@" > "$WORK/rcodesign.log" 2>&1 && return 0
    grep -vF -e "$SIGN_IDENTITY" -e "$TEAM_ID" "$WORK/rcodesign.log" >&2 || true
    return 1
}

# Succeeds for a Mach-O file: a 32 or 64 bit one, or a universal one, whose second word is a
# small slice count where a Java class file has its version.
is_macho() {
    local head
    head="$(od -An -tx1 -N8 "$1" 2>/dev/null | tr -d ' \n')"
    case "$head" in
    feedface* | feedfacf* | cefaedfe* | cffaedfe*) return 0 ;;
    cafebabe*) [ $((16#${head:8:8})) -lt 30 ] ;;
    *) return 1 ;;
    esac
}

# The value of a key in an XML property list, the string after <key>$2</key>.
plist_string() {
    sed -n "/<key>$2<\/key>/{n;s/.*<string>\(.*\)<\/string>.*/\1/p;q}" "$1"
}

# Writes the server bundle's Info.plist from the template $1 to $2 with the app's version, so each
# release's bundle has code of its own and a Mac shows its version. A Developer ID keeps every
# privacy answer across a version, which an ad-hoc signature does not.
stamp_server_plist() {
    awk -v short="$3" -v build="$4" '
        /<key>CFBundleShortVersionString<\/key>/ { print; getline; sub(/<string>[^<]*<\/string>/, "<string>" short "</string>"); print; next }
        /<key>CFBundleVersion<\/key>/ { print; getline; sub(/<string>[^<]*<\/string>/, "<string>" build "</string>"); print; next }
        { print }' "$1" > "$2"
    [ "$(plist_string "$2" CFBundleShortVersionString)" = "$3" ] && [ "$(plist_string "$2" CFBundleVersion)" = "$4" ] \
        || die "could not write the version into the server bundle's Info.plist"
}

# Adds the server bundle deploy/run-app.sh would build to the server folder $1, as
# deploy/macos/server-bundle/Tabularr.app, from the folder's own template, icon, and frankenphp,
# with the version $2 and the build number $3. A bundle already there is replaced.
add_server_bundle() {
    local template="$1/deploy/macos/server-bundle" bundle
    bundle="$template/Tabularr.app"
    [ -f "$template/Info.plist" ] && [ -f "$template/Tabularr.icns" ] && [ -f "$1/runtime/frankenphp/frankenphp" ] \
        || die "the server carries no server bundle template or no frankenphp"
    rm -rf "$bundle"
    mkdir -p "$bundle/Contents/MacOS" "$bundle/Contents/Resources"
    stamp_server_plist "$template/Info.plist" "$bundle/Contents/Info.plist" "$2" "$3"
    cp "$template/Tabularr.icns" "$bundle/Contents/Resources/Tabularr.icns"
    install -m 0755 "$1/runtime/frankenphp/frankenphp" "$bundle/Contents/MacOS/frankenphp"
    log "added the server bundle, version $2 ($3)"
}

sign_app() {
    local name version app server short build rel file
    [ -f "$APP_INPUT" ] || die "no app tarball at $APP_INPUT"
    name="$(basename "$APP_INPUT")"
    version="${name#Tabularr-}"
    version="${version%.app.tar.gz}"
    [ "$version" != "$name" ] && [ "$name" = "Tabularr-$version.app.tar.gz" ] \
        || die "the tarball's name is not Tabularr-<version>.app.tar.gz: $name"
    [ -f "$SERVER_ENTITLEMENTS" ] || die "no server entitlements at $SERVER_ENTITLEMENTS"
    OUT="${OUT:-$(cd "$(dirname "$APP_INPUT")" && pwd)}"

    tar -xzf "$APP_INPUT" -C "$WORK"
    app="$WORK/Tabularr.app"
    [ -f "$app/Contents/Info.plist" ] || die "the tarball holds no Tabularr.app"
    [ "$(plist_string "$app/Contents/Info.plist" CFBundleIdentifier)" = com.tabularr.tabularr ] \
        || die "the app is not com.tabularr.tabularr"

    # The server bundle, as deploy/run-app.sh builds it, here with the app's version.
    server="$app/Contents/Resources/server"
    short="$(plist_string "$app/Contents/Info.plist" CFBundleShortVersionString)"
    build="$(plist_string "$app/Contents/Info.plist" CFBundleVersion)"
    add_server_bundle "$server" "$short" "$build"

    # Every Mach-O file gets the hardened runtime. The window and the agent's launcher take no
    # entitlement, the server takes its own, and a Mach-O file anywhere else stops the build
    # until its needs are known.
    local args=(--code-signature-flags runtime)
    local count=0
    while IFS= read -r -d '' file; do
        is_macho "$file" || continue
        rel="${file#"$app"/}"
        count=$((count + 1))
        case "$rel" in
        Contents/MacOS/Tabularr) ;;
        Contents/Resources/server/deploy/macos/Tabularr)
            args+=(--code-signature-flags "$rel:runtime")
            ;;
        Contents/Resources/server/runtime/frankenphp/frankenphp)
            args+=(--code-signature-flags "$rel:runtime" --entitlements-xml-file "$rel:$SERVER_ENTITLEMENTS")
            ;;
        Contents/Resources/server/deploy/macos/server-bundle/Tabularr.app/Contents/MacOS/frankenphp)
            rel="Contents/Resources/server/deploy/macos/server-bundle/Tabularr.app"
            args+=(--code-signature-flags "$rel:runtime" --entitlements-xml-file "$rel:$SERVER_ENTITLEMENTS")
            ;;
        *) die "$rel is a Mach-O file this script has no entitlements for" ;;
        esac
    done < <(find "$app" -type f -print0)
    [ "$count" -eq 4 ] || die "found $count Mach-O files where the window, the agent's launcher and two frankenphp copies make 4"

    log "signing $count Mach-O files and the bundle"
    rcodesign_quietly sign "${SIGNER[@]}" --for-notarization "${args[@]}" "$app" \
        || die "rcodesign could not sign the app - see above"

    mkdir -p "$OUT"
    local signed="$OUT/Tabularr-$version.signed.tar.gz"
    tar -C "$WORK" --owner=0 --group=0 --numeric-owner -czf "$signed" Tabularr.app
    chmod 0644 "$signed"
    log "signed $signed"
    printf 'APP=%s\n' "$signed"
}

# Signs the Homebrew tarball: its frankenphp and the server bundle it gains, each with the
# hardened runtime and the server's entitlements. A Mach-O file anywhere else stops it before
# anything is signed, and the tarball given stays as it was until the signed one is whole.
sign_server() {
    local name version short build root rel file signed
    [ -f "$SERVER_INPUT" ] || die "no server tarball at $SERVER_INPUT"
    [ -f "$SERVER_ENTITLEMENTS" ] || die "no server entitlements at $SERVER_ENTITLEMENTS"
    name="$(basename "$SERVER_INPUT")"
    version="${name#tabularr-}"
    version="${version%-macos-arm64.tar.gz}"
    [ "$version" != "$name" ] && [ "$name" = "tabularr-$version-macos-arm64.tar.gz" ] \
        || die "the tarball's name is not tabularr-<version>-macos-arm64.tar.gz: $name"
    # The version's first three numbers and its build number, as build-app.sh writes them for the app.
    short="$(printf '%s' "$version" | sed -E 's/^([0-9]+\.[0-9]+\.[0-9]+).*/\1/')"
    build="$(printf '%s' "$version" | sed -E -n 's/^[0-9]+\.[0-9]+\.[0-9]+\.([0-9]+).*/\1/p')"
    OUT="${OUT:-$(cd "$(dirname "$SERVER_INPUT")" && pwd)}"

    mkdir -p "$WORK/server"
    tar -xzf "$SERVER_INPUT" -C "$WORK/server"
    root="$WORK/server/tabularr"
    [ -d "$root" ] || die "the tarball holds no tabularr folder"
    add_server_bundle "$root" "$short" "${build:-0}"

    while IFS= read -r -d '' file; do
        is_macho "$file" || continue
        rel="${file#"$WORK/server/"}"
        case "$rel" in
        tabularr/runtime/frankenphp/frankenphp | tabularr/deploy/macos/server-bundle/Tabularr.app/Contents/MacOS/frankenphp) ;;
        *) die "$rel is a Mach-O file this script has no entitlements for" ;;
        esac
    done < <(find "$root" -type f -print0)

    log "signing the server's frankenphp and its bundle"
    rcodesign_quietly sign "${SIGNER[@]}" --for-notarization --code-signature-flags runtime \
        --entitlements-xml-file "$SERVER_ENTITLEMENTS" "$root/runtime/frankenphp/frankenphp" \
        || die "rcodesign could not sign the server's frankenphp - see above"
    rcodesign_quietly sign "${SIGNER[@]}" --for-notarization --code-signature-flags runtime \
        --entitlements-xml-file "$SERVER_ENTITLEMENTS" "$root/deploy/macos/server-bundle/Tabularr.app" \
        || die "rcodesign could not sign the server bundle - see above"

    mkdir -p "$OUT"
    signed="$OUT/$name"
    tar -C "$WORK/server" --owner=0 --group=0 --numeric-owner -czf "$WORK/$name" tabularr
    chmod 0644 "$WORK/$name"
    mv -f "$WORK/$name" "$signed"
    log "signed $signed"
    printf 'SHA256=%s\n' "$(sha256sum "$signed" | cut -d' ' -f1)"
    printf 'TARBALL=%s\n' "$signed"
}

# Sends the image to Apple's notary service, waits for an Accepted verdict and staples the
# ticket. rcodesign's notary-wait succeeds whatever the verdict, so the verdict is read from the
# last state it polled.
notarize_image() {
    local id state="" attempt
    [ -f "$NOTARY_KEY" ] || die "NOTARY_KEY names no file, and notarizing needs it"
    log "sending the image to Apple's notary service"
    rcodesign_quietly notary-submit --api-key-file "$NOTARY_KEY" "$IMAGE" || die "the upload failed - see above"
    id="$(sed -n 's/.*created submission ID: \([0-9a-f-]\{36\}\).*/\1/p' "$WORK/rcodesign.log" | tail -n 1)"
    [ -n "$id" ] || die "rcodesign named no submission ID"
    log "waiting for Apple's verdict on submission $id"
    for attempt in 1 2 3 4 5 6; do
        if rcodesign_quietly notary-wait --api-key-file "$NOTARY_KEY" --max-wait-seconds 3600 "$id"; then
            state="$(sed -n 's/.*poll state after [0-9]*s: \([A-Za-z]*\).*/\1/p' "$WORK/rcodesign.log" | tail -n 1)"
            [ "$state" = InProgress ] || break
        fi
        log "the wait for submission $id did not end (attempt $attempt), so it is asked again"
        sleep "${NOTARY_RETRY_SECONDS:-30}"
    done
    [ "$state" = Accepted ] || die "Apple's verdict on submission $id is ${state:-unknown}; rcodesign notary-log $id says why"
    log "Apple accepted submission $id"
    rcodesign_quietly staple "$IMAGE" || die "could not staple the ticket - see above"
    log "stapled the ticket"
}

sign_image() {
    [ -f "$IMAGE" ] || die "no disk image at $IMAGE"
    case "$IMAGE" in *.dmg) ;; *) die "--image names a .dmg" ;; esac

    log "signing the image"
    rcodesign_quietly sign "${SIGNER[@]}" "$IMAGE" || die "rcodesign could not sign the image - see above"
    if [ "$NOTARIZE" -eq 1 ]; then
        notarize_image
    fi
    printf 'SHA256=%s\n' "$(sha256sum "$IMAGE" | cut -d' ' -f1)"
    printf 'DMG=%s\n' "$IMAGE"
}

read_identity "$IDENTITY_FILE"
check_identity
WORK="$(mktemp -d "${TMPDIR:-/tmp}/tabularr-sign.XXXXXX")"
if [ -n "$APP_INPUT" ]; then
    sign_app
elif [ -n "$SERVER_INPUT" ]; then
    sign_server
else
    sign_image
fi
