# Third-party notices

`build.py` writes `THIRD-PARTY-NOTICES.txt` at the repository root, the file every package
carries beside LICENSE and NOTICE and Settings → About serves. It lists every project a package
bundles with the license text its license asks a copy to carry. `ThirdPartyNoticesTest` fails
when an input moved and the file did not, and when the file is not what `build` writes from its
inputs, as after a hand edit. Change `components.json` or another input, never the file.

## What it reads

| Input | Holds |
|---|---|
| `components.json` | The projects no package manager lists, section by section: the front end, the runtime, the static libraries inside FrankenPHP, the Windows extras, and the media tools |
| `texts/` | The upstream license files `components.json` names, each as the project publishes it at the version a package ships |
| `spdx/` | The canonical text of each license an entry names without a file of its own, from SPDX license-list-data v3.29.0 |
| `composer.lock` and `vendor/` | The PHP packages and their license files |
| `frankenphp-go-modules.txt` | The Go modules linked into the pinned FrankenPHP binaries |
| `frankenphp-go-modules-linux.txt` | The Go modules of the x86_64 Linux runtime the .rpm carries, for its License tag |
| `cargo metadata` in `desktop/` | The desktop window's crates and their license files |

## The RPM's License tag

`build` also writes the `License:` line of `deploy/rpm/tabularr.spec`: Tabularr's license and
then every license of the sections whose `rpm` is true, sorted. A component gives its license
as the SPDX expression its `license` opens with, up to the first comma. One whose `license`
opens with prose names its licenses in `spdx`, joined by `AND`, and a trademark gives `""`. A
component with `"rpm": false` sits in a section the RPM carries and is not in its runtime. Go
modules and crates take the licenses printed under each group, which come from pkg.go.dev and
`cargo metadata`, and a Go group counts only when the Linux runtime links one of its modules.
PHP's `spdx` names the licenses of the code PHP bundles for the extensions the Linux runtime
builds, and the entries after PHP's name the parts README.REDIST.BINS leaves out. A public-domain
part takes `LicenseRef-Fedora-Public-Domain`, the id Fedora gives public-domain code, with its
notice as the entry's text.
`LicenseDeclarationTest` reads the same inputs and fails when the tag differs.

## Rebuild the file

Run both steps from the repository root, after `composer install`.

```bash
python deploy/notices/build.py collect-go
python deploy/notices/build.py build
```

`python deploy/notices/build.py check` writes nothing, and says whether `THIRD-PARTY-NOTICES.txt` and
the spec's License tag are what `build` would write. `ThirdPartyNoticesTest` runs it where Python,
cargo, and the Go cache are there, and is skipped with the reason where one is missing.

`collect-go` fetches each Go module's license texts from pkg.go.dev and its NOTICE files from
proxy.golang.org into a cache in the temporary folder, and skips the modules the cache holds.
`build` needs no network once cargo has every crate.

## When to rebuild

- A composer package, a desktop crate, or a vendored front-end library changes.
- `deploy/frankenphp.json` pins a new FrankenPHP. List its Go modules again first, as below,
  and update the versions of FrankenPHP, PHP, and the static libraries in `components.json`. List the
  sources of its GPL and LGPL parts in `runtime-sources.json` and run `runtime-sources.py --pin`.
  docs/PACKAGING.md "The Windows and macOS runtime files" says where the versions come from.
  When Mercure or Vulcain moves, read its `COPYRIGHT` file again from
  `https://proxy.golang.org/github.com/dunglas/<project>/@v/<version>.zip` into
  `texts/<project>.COPYRIGHT`, and set its version in `components.json`, because the file holds a
  statement under section 7(b) of the AGPL that every copy keeps.
- `deploy/linux/frankenphp-build.json` changes a library's version. Its entry in the Linux
  runtime's section takes the same version, and its license file is read again from the source
  archive that build keeps.
- An extension joins or leaves the Linux runtime, or PHP's version changes. Read
  README.REDIST.BINS and the headers of the code the extension compiles, and update PHP's
  `spdx`, the entries after PHP's, and `PHP_EXTENSIONS_READ` and `PHP_PARTS` in
  `LicenseDeclarationTest`, which fails until the extension is listed there.
- The certificate list of the Windows package is pinned again. `pin-cacert.py` writes its date here
  and in the notices, so it needs no rebuild.
- A project joins or leaves a package. Add or remove its entry in `components.json`, and its
  credit in `App\Web\About\ProjectCredits` when Settings → About should thank it.

## List FrankenPHP's Go modules

Each binary records the modules it links. `frankenphp build-info` prints them where the binary
runs. The aarch64 and macOS ones do not run on an x86_64 machine, so their records are read from
their strings.

```bash
for bin in frankenphp-linux-x86_64 frankenphp.exe; do "./$bin" build-info; done | awk -F'\t' '$1 == "dep" {print $2 "@" $3}'
for bin in frankenphp-linux-aarch64 frankenphp-mac-arm64; do strings -n 4 "$bin"; done | awk -F'\t' '$1 == "dep" {print $2 "@" $3}'
```

`frankenphp-go-modules.txt` is the sorted union of the four, under a first line that names the
FrankenPHP version.

`frankenphp-go-modules-linux.txt` is the x86_64 Linux runtime's list alone, under the same kind of
first line. The .rpm carries that runtime and no other, so its License tag counts a Go module only
when this list names it. A module only the Windows or macOS binary links, such as one that reads
Apple property lists, adds nothing to the tag.

```bash
./frankenphp-linux-x86_64 build-info | awk -F'\t' '$1 == "dep" {print $2 "@" $3}' | sort
```

## Version the static libraries

The Linux runtime's libraries are the ones its recipe pins, and each entry in their section
takes the version from `deploy/linux/frankenphp-build.json`, which is the same for the x86_64 and
the aarch64 runtime. The build keeps every source in `frankenphp-linux-<arch>-sources.tar`, so a
license file is read from the archive the runtime was built from.

The macOS release binary's static libraries are on its `CGO_LDFLAGS` line, which
`build-info` and `strings` show. Upstream publishes no list of their versions: StaticPHP
downloads the newest release of most libraries when the binary is built, and builds libaom,
libjxl, QDBM, Argon2, and FastLZ from a branch. So each version comes from the binary first and
from the release dates second.

- `phpinfo()` and `curl_version()` under `frankenphp php-cli` report about half of them.
- `strings` finds more beside their own names, such as `LIBTIFF, Version`, `libjpeg-turbo version`
  with its build date, `KRB5_BRAND`, and the bare version string next to `nghttp2_http.c` or
  `heic:depth-image`.
- For the rest, the version is the newest release before the build date that libjpeg-turbo's
  string carries, from StaticPHP's `config/pkg/lib/*.yml` source for that library. A branch
  build is named by the branch's commit on the day before.

Each entry then prints the license file StaticPHP's metadata names for that library, fetched at
that version into `texts/`. A license file that is only the license, as a GNU library's
`COPYING` is, gets the copyright lines from the library's own header or README instead, above
the canonical text from `spdx/`. `ThirdPartyNoticesTest` fails on an entry with no version or
no copyright.
