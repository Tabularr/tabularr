#!/usr/bin/env python3
"""Build the signed apt and rpm repositories as one static folder to upload.

    python3 deploy/repository/build_repository.py --version 0.1.0.1850~beta \\
        --packages deploy/debian/dist --packages deploy/rpm/dist --output ~/tabularr-repository

It takes the .deb and the .rpm of one version, adds them to what is already published, keeps the
last three versions, and writes `public/`, which is what the web host holds, and `upload/`, which
is the same files in the order to upload them. docs/PACKAGING.md "The package repository" has the
layout and the reasons.

    --sign                 sign the .rpm of --version where it lies, before a release is prepared
    --withdraw VERSION     take a version out of both repositories and delete its packages
    (no --version)         rebuild the indexes from what is published, for a key change

It runs on the Linux build rig, with dpkg, rpm, createrepo_c, appstreamcli, and gpg. The signing
key stays in the home make-key.sh made for it, and gpg's own pinentry asks for the passphrase.
"""
import argparse
import datetime
import functools
import gzip
import hashlib
import io
import json
import lzma
import os
import pathlib
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import xml.etree.ElementTree as ET

HERE = pathlib.Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import store_icons  # noqa: E402  the folder is added above

TEMPLATES = HERE / "templates"
# The website's pictures, and the caption a store shows under each.
SHOTS = HERE.parents[1] / "site/public/shots/light"
SCREENSHOTS = (
    ("hero", "The Media Table, grouped by show and season"),
    ("column-builder", "Choosing the columns of a view"),
    ("monitor-run", "A task at work on a set of files"),
)
BASE_URL = "https://packages.tabularr.com"
APPSTREAM_ID = "com.tabularr.tabularr"
PACKAGE = "tabularr"
SUITE = "stable"
KEEP = 3
# The spec builds each version once, so its release never counts.
RPM_RELEASE = "1"
# The architectures every index names, as deb and rpm spell them. An arm64 computer that adds the
# repository today reads an empty index, and finds packages the day they are built.
ARCHITECTURES = {"amd64": "x86_64", "arm64": "aarch64"}
RPM_TO_DEB = {rpm: deb for deb, rpm in ARCHITECTURES.items()}
ICON_SIZES = ("48x48", "64x64", "128x128")
ICON_SOURCE = "512x512"
# The web host answers 429 to an address that reads many of these, so no client is sent to one.
# apt asks for an index by its hash, which has no ending, and dnf and zypper by the name in repomd.xml.
LIMITED_NAMES = (".gz", ".xz")
KEYRING_FOLDER = "usr/share/tabularr/archive-keyring"
# What a package ships of the public key files, which refreshes the copy a user holds.
KEYRINGS = {"deb": ("tabularr.gpg", "superseded.txt"), "rpm": ("tabularr.asc", "superseded.txt")}
STATE = "published.json"
VERSION_PATTERN = re.compile(r"^[0-9][0-9A-Za-z.~]*$")
TOOLS = ("dpkg-deb", "rpm", "rpmsign", "rpmkeys", "createrepo_c", "appstreamcli", "gpg", "gpgv")


class Refusal(Exception):
    """A reason to stop that the person running this can act on."""


def log(message):
    print(f"[repository] {message}", flush=True)


def run(command, **options):
    """Run a tool and return its standard output, or refuse with what it said."""
    result = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, **options)
    if result.returncode != 0:
        detail = result.stderr.decode("utf-8", "replace").strip() or result.stdout.decode("utf-8", "replace").strip()
        raise Refusal(f"{command[0]} failed: {detail}")
    return result.stdout


def sha256(path):
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def rpm_content_sha256(path):
    """The hash of an .rpm without its signature, which a second signing would change."""
    with open(path, "rb") as handle:
        data = handle.read()
    if data[:4] != b"\xed\xab\xee\xdb" or data[96:99] != b"\x8e\xad\xe8":
        raise Refusal(f"{path} is not an .rpm")
    count = int.from_bytes(data[104:108], "big")
    size = int.from_bytes(data[108:112], "big")
    end = 96 + 16 + 16 * count + size
    end += -end % 8
    return hashlib.sha256(data[end:]).hexdigest()


def now():
    return datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def grouped(fingerprint):
    return " ".join(fingerprint[start:start + 4] for start in range(0, len(fingerprint), 4))


# The versions, and which of them an index names.


def _order(character):
    if character == "~":
        return -1
    return ord(character) if character.isalpha() else ord(character) + 256


def compare_versions(left, right):
    """Debian's version order. rpm's gives the same order for every version this project builds."""
    a, b = left, right
    while a or b:
        while (a and not a[0].isdigit()) or (b and not b[0].isdigit()):
            first = _order(a[0]) if a and not a[0].isdigit() else 0
            second = _order(b[0]) if b and not b[0].isdigit() else 0
            if first != second:
                return -1 if first < second else 1
            a, b = a[1:], b[1:]
        first, second = (re.match(r"[0-9]*", text).group(0) for text in (a, b))
        if int(first or "0") != int(second or "0"):
            return -1 if int(first or "0") < int(second or "0") else 1
        a, b = a[len(first):], b[len(second):]
    return 0


def newest_first(versions):
    return sorted(versions, key=functools.cmp_to_key(compare_versions), reverse=True)


def current_versions(state):
    """The versions the indexes name: the newest three that were neither withdrawn nor dropped."""
    offered = [version for version, entry in state["versions"].items() if not entry.get("withdrawn") and not entry.get("dropped")]
    return newest_first(offered)[:KEEP]


def drop_oldest(state):
    """Mark the versions that fell out of the newest three. Their packages are gone with the next
    build, so a later withdrawal cannot bring one back."""
    kept = current_versions(state)
    for version, entry in state["versions"].items():
        if version not in kept and not entry.get("withdrawn") and not entry.get("dropped"):
            entry["dropped"] = now()


def empty_state():
    return {"schema": 1, "versions": {}, "indexes": [], "recipe": ""}


def admit(state, version, described):
    """Refuse a set of packages the repository must not publish, before anything is written.

    `described` holds (family, architecture, identity hash) for each file. Returns the ones that
    are new, which is none when every file is already published with the same bytes.
    """
    given = {(family, architecture) for family, architecture, _ in described}
    if not given:
        raise Refusal(f"found no .deb and no .rpm of version {version}")
    entry = state["versions"].get(version)
    missing = [pair for pair in (("deb", "amd64"), ("rpm", "x86_64")) if pair not in given]
    if entry is None and missing:
        raise Refusal(f"version {version} has no .{missing[0][0]} for {missing[0][1]} among the given packages, and a version is published for both families at once")
    if entry and entry.get("withdrawn"):
        raise Refusal(f"version {version} was withdrawn. Build a newer version instead of publishing it again")
    if entry is None:
        newer = [other for other in state["versions"] if compare_versions(other, version) > 0]
        if newer:
            raise Refusal(f"version {version} is older than {newest_first(newer)[0]}, which is already published, so nobody would get it")
    fresh = []
    for family, architecture, identity in described:
        known = (entry or {"files": {}})["files"].get(f"{family}/{architecture}")
        if known is None:
            fresh.append((family, architecture))
        elif known["identity"] != identity:
            raise Refusal(
                f"version {version} is already published for {family}/{architecture} with other bytes. "
                "A computer that has it would never take the new file, so build a newer version"
            )
    if fresh and entry and entry.get("dropped"):
        raise Refusal(f"version {version} is no longer among the {KEEP} offered, so nobody would get {fresh[0][1]}")
    return fresh


def withdraw(state, version):
    """Mark a version withdrawn. Returns whether that changed anything."""
    entry = state["versions"].get(version)
    if entry is None:
        raise Refusal(f"version {version} was never published")
    if entry.get("withdrawn"):
        return False
    if current_versions(state) in ([version], []):
        raise Refusal(f"{version} is the only version offered. Publish a newer one first, then withdraw it")
    entry["withdrawn"] = now()
    return True


# Reading the built packages.


def package_files(sources, version):
    """The .deb and .rpm files of one version among the given files and folders."""
    found = []
    for source in sources:
        path = pathlib.Path(source)
        if path.is_dir():
            found += sorted(path.glob(f"{PACKAGE}_{version}_*.deb")) + sorted(path.glob(f"{PACKAGE}-{version}-*.rpm"))
        elif path.is_file():
            found.append(path)
        else:
            raise Refusal(f"no such file or folder: {path}")
    return found


def describe(path):
    """A package file's family, version, and architecture, read from inside it."""
    if path.suffix == ".deb":
        name, version, architecture = (
            run(["dpkg-deb", "-f", str(path), field]).decode().strip() for field in ("Package", "Version", "Architecture")
        )
        family, known = "deb", ARCHITECTURES
    elif path.suffix == ".rpm":
        query = run(["rpm", "-qp", "--nosignature", "--qf", "%{NAME}\n%{VERSION}\n%{ARCH}\n%{RELEASE}", str(path)])
        name, version, architecture, release = query.decode().split("\n")
        if release != RPM_RELEASE:
            raise Refusal(f"{path} is release {release}. A changed package takes a new version")
        family, known = "rpm", RPM_TO_DEB
    else:
        raise Refusal(f"{path} is neither a .deb nor an .rpm")
    if name != PACKAGE:
        raise Refusal(f"{path} holds the package {name}, not {PACKAGE}")
    if not VERSION_PATTERN.match(version):
        raise Refusal(f"{path} has the version {version}, which no index takes")
    if architecture not in known:
        raise Refusal(f"{path} is for {architecture}, which the repository does not carry")
    return family, version, architecture


def deb_members(deb):
    """Each file of a .deb, as (path, content)."""
    with subprocess.Popen(["dpkg-deb", "--fsys-tarfile", str(deb)], stdout=subprocess.PIPE) as process:
        with tarfile.open(fileobj=process.stdout, mode="r|") as archive:
            for member in archive:
                if member.isfile():
                    yield member.name.removeprefix("./"), archive.extractfile(member)


def carries_keyring(family, package, public):
    """Whether a package ships the public key files as they are, which is how a replaced key reaches its users."""
    wanted = {f"{KEYRING_FOLDER}/{name}": sha256(public / name) for name in KEYRINGS[family]}
    if family == "deb":
        held = {name: hashlib.sha256(content.read()).hexdigest() for name, content in deb_members(package) if name in wanted}
    else:
        listed = run(["rpm", "-qp", "--nosignature", "--qf", "[%{FILENAMES} %{FILEDIGESTS}\n]", str(package)]).decode()
        held = dict(line.lstrip("/").rsplit(" ", 1) for line in listed.splitlines())
    return all(held.get(name) == digest for name, digest in wanted.items())


# The signing keys.


class Signer:
    """The keys in make-key.sh's home, the oldest first.

    While a key is being replaced there are two. Both sign apt's index, so a computer that trusts
    either one reads it. The rpm index takes one signature, because Fedora 44's dnf refuses a file
    with two, and so does an .rpm. The older key makes both, because it is the one every computer
    trusts until an upgrade has brought it the new one.
    """

    def __init__(self, home):
        self.home = pathlib.Path(home).expanduser().resolve()
        listing = self.home / "sign-with"
        if not listing.is_file():
            raise Refusal(f"no signing key at {self.home}. make-key.sh makes one")
        for folder in (self.home, *self.home.parents):
            if (folder / ".git").exists():
                raise Refusal(f"the signing key at {self.home} is inside a repository, {folder}. Move it out first")
        self.fingerprints = listing.read_text().split()
        if not self.fingerprints:
            raise Refusal(f"{listing} names no key")
        retired = self.home / "verify-with"
        self.retired = retired.read_text().split() if retired.is_file() else []
        self.environment = dict(os.environ, GNUPGHOME=str(self.home / "gnupg"), LC_ALL="C")
        # The output of gpg and rpmsign is read here, so each is told which terminal asks for the
        # passphrase.
        if "GPG_TTY" not in os.environ and sys.stderr.isatty():
            self.environment["GPG_TTY"] = os.ttyname(sys.stderr.fileno())
        self.public = self.home / "public"
        for name in ("tabularr.gpg", "tabularr.asc", "superseded.txt"):
            if not (self.public / name).is_file():
                raise Refusal(f"the public key file {self.public / name} is missing. make-key.sh writes it")
        listed = self._gpg("--list-secret-keys", "--with-colons").decode()
        held = {line.split(":")[9] for line in listed.splitlines() if line.startswith("fpr:")}
        missing = [key for key in self.fingerprints if key not in held]
        if missing:
            raise Refusal(f"{listing} names the key {missing[0]}, whose secret half is not in {self.home / 'gnupg'}")

    def _gpg(self, *arguments):
        return run(["gpg", "--batch", "--yes", *arguments], env=self.environment)

    def _sign(self, users, *arguments):
        chosen = [part for key in users for part in ("--local-user", key)]
        self._gpg("--digest-algo", "SHA512", *chosen, *arguments)

    def sign_release(self, folder):
        self._sign(self.fingerprints, "--output", str(folder / "InRelease"), "--clearsign", str(folder / "Release"))
        self._sign(self.fingerprints, "--output", str(folder / "Release.gpg"), "--armor", "--detach-sign", str(folder / "Release"))

    def sign_repomd(self, folder):
        self._sign(self.fingerprints[:1], "--output", str(folder / "repomd.xml.asc"), "--armor", "--detach-sign", str(folder / "repomd.xml"))

    def sign_rpm(self, path):
        run(["rpmsign", "--define", f"_gpg_path {self.home / 'gnupg'}", "--define", f"_gpg_name {self.fingerprints[0]}", "--resign", str(path)], env=self.environment)

    def verify_signature(self, *arguments):
        run(["gpgv", "--keyring", str(self.public / "tabularr.gpg"), *map(str, arguments)], env=self.environment)

    def trust_in_rpm(self, database):
        """Make an rpm database that trusts the public key file and nothing else."""
        run(["rpmkeys", "--dbpath", str(database), "--import", str(self.public / "tabularr.asc")], env=self.environment)

    def rpm_is_signed(self, path):
        """Whether an .rpm carries a signature of any key."""
        return run(["rpm", "-qp", "--nosignature", "--qf", "%|RSAHEADER?{signed}:{%|DSAHEADER?{signed}:{}|}|", str(path)], env=self.environment) == b"signed"

    def verify_rpm(self, database, path):
        command = ["rpmkeys", "--dbpath", str(database), "--define", "_pkgverify_level all", "--checksig", str(path)]
        said = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, env=self.environment).stdout
        if b"signatures OK" not in said:
            raise Refusal(
                f"the signature on {path.name} does not verify with the public keys: {said.decode('utf-8', 'replace').strip()}. "
                "A version a dropped key signed has to be withdrawn, or the key kept until no offered version needs it"
            )


# The store's catalog, which Discover and GNOME Software show before an install.


def read_store_data(deb, folder):
    """Take a .deb's AppStream metainfo into a folder, and its icon at each size a store reads."""
    wanted = {
        f"usr/share/icons/hicolor/{ICON_SOURCE}/apps/{APPSTREAM_ID}.png": "icon.png",
        f"usr/share/metainfo/{APPSTREAM_ID}.metainfo.xml": "metainfo.xml",
    }
    for name, content in deb_members(deb):
        if name in wanted:
            (folder / wanted[name]).write_bytes(content.read())
    for name, file in wanted.items():
        if not (folder / file).is_file():
            raise Refusal(f"{deb.name} carries no {name} for the store")
    for size in ICON_SIZES:
        (folder / f"{size}.png").write_bytes(store_icons.scaled((folder / "icon.png").read_bytes(), int(size.split("x")[0])))


def write_screenshots(root):
    """Store the screenshots under names that hold their hash. Returns each path with its caption."""
    stored = []
    for name, caption in SCREENSHOTS:
        source = SHOTS / f"{name}.jpg"
        if not source.is_file():
            raise Refusal(f"the store's screenshot {source} is missing")
        path = f"store/{sha256(source)}-{name}.jpg"
        write(root, path, source.read_bytes())
        stored.append((path, caption))
    return stored


def catalog_xml(metainfo, screenshots):
    """The metainfo as an AppStream catalog, with the package's name, icons, and screenshots put in.

    `screenshots` holds (address, caption). Debian's store shows a broken picture without one.
    """
    component = ET.fromstring(metainfo)
    for tag in ("icon", "metadata_license", "pkgname", "developer_name", "screenshots"):
        for element in component.findall(tag):
            component.remove(element)
    package = ET.Element("pkgname")
    package.text = PACKAGE
    component.insert(list(component).index(component.find("id")) + 1, package)
    # A paragraph's line breaks are how the file is written, and a store would show them.
    for paragraph in component.iter("p"):
        paragraph.text = " ".join((paragraph.text or "").split())
    for size in ICON_SIZES:
        width, height = size.split("x")
        ET.SubElement(component, "icon", {"type": "cached", "width": width, "height": height}).text = f"{PACKAGE}_{APPSTREAM_ID}.png"
    ET.SubElement(component, "icon", {"type": "stock"}).text = APPSTREAM_ID
    pictures = ET.SubElement(component, "screenshots")
    for index, (address, caption) in enumerate(screenshots):
        picture = ET.SubElement(pictures, "screenshot", {"type": "default"} if index == 0 else {})
        ET.SubElement(picture, "caption").text = caption
        ET.SubElement(picture, "image", {"type": "source"}).text = address
    root = ET.Element("components", {"version": "1.0", "origin": PACKAGE})
    root.append(component)
    return b'<?xml version="1.0" encoding="UTF-8"?>\n' + ET.tostring(root, encoding="utf-8") + b"\n"


def dep11_yaml(xml, folder):
    """The same catalog in the form apt fetches."""
    source, target = folder / "catalog.xml", folder / "catalog.yml"
    source.write_bytes(xml)
    run(["appstreamcli", "convert", "--no-color", str(source), str(target)])
    text = target.read_text("utf-8")
    # AppStream before 1.0, which Debian 12 has, reads the author from this older key.
    author = re.search(r"^Developer:\n(?:  .*\n)*?  name:\n    C: (.*)\n", text, re.M)
    if author is None:
        raise Refusal("the store's catalog names no author")
    return text[: author.start()] + f"DeveloperName:\n  C: {author.group(1)}\n" + text[author.start():]


def icon_archive(folder, sizes, in_folders):
    """A tar of the cached icons. apt's holds one size, and the rpm family's a folder for each."""
    buffer = io.BytesIO()
    with tarfile.open(fileobj=buffer, mode="w", format=tarfile.USTAR_FORMAT) as archive:
        for size in sizes:
            data = (folder / f"{size}.png").read_bytes()
            entry = tarfile.TarInfo((f"{size}/" if in_folders else "") + f"{PACKAGE}_{APPSTREAM_ID}.png")
            entry.size = len(data)
            archive.addfile(entry, io.BytesIO(data))
    return buffer.getvalue()


def packed(data):
    return gzip.compress(data, 9, mtime=0)


# The indexes.


def write(root, path, data):
    """Write a file. An existing one is replaced and never rewritten, because it may be a link to a published file."""
    target = root / path
    target.parent.mkdir(parents=True, exist_ok=True)
    target.unlink(missing_ok=True)
    target.write_bytes(data if isinstance(data, bytes) else data.encode("utf-8"))


def published_path(family, version, architecture):
    """Where a package goes, under the name its own index gives it, whatever the built file is called."""
    if family == "deb":
        return f"apt/pool/main/t/{PACKAGE}/{PACKAGE}_{version}_{architecture}.deb"
    return f"rpm/{architecture}/packages/{PACKAGE}-{version}-{RPM_RELEASE}.{architecture}.rpm"


def files_of(state, family, architecture):
    """The published paths of one family and architecture, newest version first."""
    key = f"{family}/{architecture}"
    entries = (state["versions"][version]["files"].get(key) for version in current_versions(state))
    return [entry["path"] for entry in entries if entry]


def apt_index(root, paths):
    """One architecture's Packages file."""
    stanzas = []
    for path in paths:
        control = run(["dpkg-deb", "-f", str(root / path)]).decode("utf-8").strip("\n")
        file = root / path
        stanzas.append(f"{control}\nFilename: {path.removeprefix('apt/')}\nSize: {file.stat().st_size}\nSHA256: {sha256(file)}\n")
    return "\n".join(stanzas).encode("utf-8")


def write_apt(root, state, store, signer, date):
    """The apt indexes, each stored under its name and its hash, and the signed Release."""
    base = f"apt/dists/{SUITE}"
    contents = {}
    header, separator, component = store["yaml"].partition("\n---\n")
    for architecture in ARCHITECTURES:
        paths = files_of(state, "deb", architecture)
        catalog = header + separator + component if paths else header + "\n"
        for name, data in (
            (f"main/binary-{architecture}/Packages", apt_index(root, paths)),
            (f"main/dep11/Components-{architecture}.yml", catalog.encode("utf-8")),
        ):
            contents.update({name: data, f"{name}.gz": packed(data), f"{name}.xz": lzma.compress(data)})
    for size in ICON_SIZES:
        archive = icon_archive(store["folder"], (size,), False)
        contents.update({f"main/dep11/icons-{size}.tar": archive, f"main/dep11/icons-{size}.tar.gz": packed(archive)})

    listing, hashed = [], []
    for name, data in sorted(contents.items()):
        digest = hashlib.sha256(data).hexdigest()
        listing.append(f" {digest} {len(data):>9} {name}")
        by_hash = f"{base}/{os.path.dirname(name)}/by-hash/SHA256/{digest}"
        write(root, f"{base}/{name}", data)
        write(root, by_hash, data)
        hashed.append(by_hash)
    write(
        root,
        f"{base}/Release",
        f"Origin: Tabularr\nLabel: Tabularr\nSuite: {SUITE}\nCodename: {SUITE}\n"
        f"Date: {date.strftime('%a, %d %b %Y %H:%M:%S UTC')}\n"
        f"Architectures: {' '.join(ARCHITECTURES)}\nComponents: main\n"
        "Description: The released versions of Tabularr\n"
        "Acquire-By-Hash: yes\nNo-Support-for-Architecture-all: Packages\nSHA256:\n" + "\n".join(listing) + "\n",
    )
    signer.sign_release(root / base)
    return hashed


def repomd(revision, files):
    """The rpm index that names each metadata file, given as (type, path, data). None is compressed."""
    repo, rpm = "http://linux.duke.edu/metadata/repo", "http://linux.duke.edu/metadata/rpm"
    root = ET.Element("repomd", {"xmlns": repo, "xmlns:rpm": rpm})
    ET.SubElement(root, "revision").text = revision
    for kind, path, data in files:
        element = ET.SubElement(root, "data", {"type": kind})
        ET.SubElement(element, "checksum", {"type": "sha256"}).text = hashlib.sha256(data).hexdigest()
        ET.SubElement(element, "location", {"href": path})
        ET.SubElement(element, "timestamp").text = revision
        ET.SubElement(element, "size").text = str(len(data))
    return b'<?xml version="1.0" encoding="UTF-8"?>\n' + ET.tostring(root, encoding="utf-8") + b"\n"


def createrepo_metadata(scratch, base, paths, revision):
    """What createrepo_c says about the packages, as (type, name, data) without its compression."""
    # The list names the packages, because the folder may also hold one that the last index named
    # and this one does not.
    names, output = scratch / "names", scratch / "created"
    names.write_text("".join(f"{path}\n" for path in paths))
    output.mkdir()
    run([
        "createrepo_c", "--quiet", "--checksum", "sha256", "--general-compress-type", "gz", "--no-database",
        "--revision", revision, "--set-timestamp-to-revision", "--pkglist", str(names), "--outputdir", str(output), str(base),
    ])
    repo, found = "{http://linux.duke.edu/metadata/repo}", []
    for data in ET.parse(output / "repodata/repomd.xml").getroot().findall(f"{repo}data"):
        kind = data.get("type")
        found.append((kind, f"{kind}.xml", gzip.decompress((output / data.find(f"{repo}location").get("href")).read_bytes())))
    if {kind for kind, _, _ in found} != {"primary", "filelists", "other"}:
        raise Refusal(f"createrepo_c wrote {sorted(kind for kind, _, _ in found)}, not the three indexes it should")
    return found


def write_rpm(root, state, store, signer, date):
    """One rpm repository for each architecture, with the store's catalog in its metadata."""
    hashed = []
    revision = str(int(date.timestamp()))
    icons = icon_archive(store["folder"], ICON_SIZES, True)
    for architecture in ARCHITECTURES.values():
        base = root / "rpm" / architecture
        (base / "packages").mkdir(parents=True, exist_ok=True)
        paths = files_of(state, "rpm", architecture)
        with tempfile.TemporaryDirectory() as scratch:
            contents = createrepo_metadata(pathlib.Path(scratch), base, [path.removeprefix(f"rpm/{architecture}/") for path in paths], revision)
        if paths:
            # Fedora's and EL's PackageKit read the first pair, and openSUSE's zypper the second.
            for prefix in ("appstream", "appdata"):
                contents += [(prefix, f"{prefix}.xml", store["xml"]), (f"{prefix}-icons", f"{prefix}-icons.tar", icons)]
        files = [(kind, f"repodata/{hashlib.sha256(data).hexdigest()}-{name}", data) for kind, name, data in contents]
        for _, path, data in files:
            write(base, path, data)
        write(base, "repodata/repomd.xml", repomd(revision, files))
        metadata = base / "repodata"
        signer.sign_repomd(metadata)
        shutil.copyfile(signer.public / "tabularr.asc", metadata / "repomd.xml.key")
        hashed += sorted(f"rpm/{architecture}/{path}" for _, path, _ in files)
    return hashed


# The check every build passes before its folder replaces the last one.


def verify(root, signer):
    """Read the finished folder as a client would, and refuse anything a client would refuse."""
    base = root / "apt/dists" / SUITE
    signer.verify_signature(base / "InRelease")
    signer.verify_signature(base / "Release.gpg", base / "Release")
    for line in (base / "Release").read_text().split("SHA256:\n")[1].splitlines():
        digest, size, name = line.split()
        for file in (base / name, base / os.path.dirname(name) / "by-hash/SHA256" / digest):
            if not file.is_file() or file.stat().st_size != int(size) or sha256(file) != digest:
                raise Refusal(f"the Release file and {file.relative_to(root)} disagree")
    for architecture in ARCHITECTURES:
        index = (base / f"main/binary-{architecture}/Packages").read_text("utf-8")
        for stanza in filter(None, index.split("\n\n")):
            fields = dict(line.split(": ", 1) for line in stanza.splitlines() if ": " in line and not line.startswith(" "))
            file = root / "apt" / fields["Filename"]
            if not file.is_file() or str(file.stat().st_size) != fields["Size"] or sha256(file) != fields["SHA256"]:
                raise Refusal(f"the {architecture} index names {fields['Filename']}, which does not match it")
    repo, common = "{http://linux.duke.edu/metadata/repo}", "{http://linux.duke.edu/metadata/common}"
    with tempfile.TemporaryDirectory() as database:
        signer.trust_in_rpm(database)
        for architecture in ARCHITECTURES.values():
            folder = root / "rpm" / architecture
            signer.verify_signature(folder / "repodata/repomd.xml.asc", folder / "repodata/repomd.xml")
            for data in ET.parse(folder / "repodata/repomd.xml").getroot().findall(f"{repo}data"):
                file = folder / data.find(f"{repo}location").get("href")
                if file.suffix in LIMITED_NAMES:
                    raise Refusal(f"dnf and zypper would ask for {file.name}, a name the web host limits")
                if not file.is_file() or sha256(file) != data.find(f"{repo}checksum").text:
                    raise Refusal(f"repomd.xml and {file.relative_to(root)} disagree")
                if data.get("type") != "primary":
                    continue
                for package in ET.fromstring(file.read_bytes()).findall(f"{common}package"):
                    package_file = folder / package.find(f"{common}location").get("href")
                    if not package_file.is_file() or sha256(package_file) != package.find(f"{common}checksum").text:
                        raise Refusal(f"the {architecture} index names {package_file.name}, which does not match it")
                    signer.verify_rpm(database, package_file)


# The folder on disk.


def link(source, target):
    """Place a file without copying it, where the disk allows that."""
    target.parent.mkdir(parents=True, exist_ok=True)
    try:
        os.link(source, target)
    except OSError:
        shutil.copy2(source, target)


def held_open(folder, error):
    """The refusal for a folder that Windows did not let go of, or the error when that is not why.

    The output folder is on a Windows drive, which the rig reaches from Linux, and Windows moves and
    deletes no folder that a program has open, as a File Explorer window has the one it shows.
    """
    if not os.access(folder.parent, os.W_OK):
        return error
    return Refusal(f"another program, such as a File Explorer window, holds {folder} open, so close its windows and run this command again, which is all that is needed")


def move(folder, target):
    try:
        folder.rename(target)
    except PermissionError as error:
        raise held_open(folder, error) from error


def delete(folder):
    try:
        shutil.rmtree(folder)
    except PermissionError as error:
        raise held_open(folder, error) from error


def recover(output):
    """Put the last finished folder back after a run that was killed between its two renames."""
    public, previous = output / "public", output / ".previous"
    if previous.exists() and not public.exists():
        move(previous, public)
        log("the last run was stopped while it switched folders, so the folder from before it is back")
    for leftover in (previous, output / ".upload-next", output / ".upload-old", *output.glob(".next-*")):
        if leftover.exists():
            delete(leftover)


def switch(output, finished):
    public, previous = output / "public", output / ".previous"
    if public.exists():
        move(public, previous)
    move(finished, public)
    if previous.exists():
        delete(previous)


def upload_stage(path):
    """Which upload folder a file belongs to: the packages, the indexes, then what names the indexes."""
    name = os.path.basename(path)
    if name.endswith((".deb", ".rpm")) or path == ".htaccess":
        return "1-packages"
    if name in ("InRelease", "Release", "Release.gpg", "repomd.xml", "repomd.xml.asc", STATE):
        return "3-switch"
    return "2-indexes"


def write_upload(output):
    """Lay the finished folder out again in upload order, as links to the same files.

    The old layout is moved away whole before it is deleted, so a run that is killed here leaves
    no half of one. A layout that another program holds open stays where it is, whole, and the run
    says which folder that is. upload.sh refuses a layout that is older than the folder.
    """
    public, target, fresh, old = output / "public", output / "upload", output / ".upload-next", output / ".upload-old"
    for leftover in (fresh, old):
        if leftover.exists():
            delete(leftover)
    for file in sorted(path for path in public.rglob("*") if path.is_file()):
        relative = file.relative_to(public).as_posix()
        link(file, fresh / upload_stage(relative) / relative)
    if target.exists():
        move(target, old)
    try:
        move(fresh, target)
    except (Refusal, OSError):
        if old.exists():
            old.rename(target)
        raise
    if old.exists():
        delete(old)


def load_state(output):
    file = output / "public" / STATE
    if not file.is_file():
        if (output / "public").exists():
            raise Refusal(f"{output / 'public'} has no {STATE}, so nothing says what is published. Restore the folder from the web host")
        return empty_state()
    state = json.loads(file.read_text("utf-8"))
    if state.get("schema") != 1:
        raise Refusal(f"{file} was written by another version of this tool")
    return state


def recipe(state, signer, base_url):
    """A hash of everything the indexes are made from, so a run that would change nothing writes nothing."""
    digest = hashlib.sha256()
    pictures = [SHOTS / f"{name}.jpg" for name, _ in SCREENSHOTS if (SHOTS / f"{name}.jpg").is_file()]
    for file in (*sorted(TEMPLATES.iterdir()), *pictures, HERE / "build_repository.py", HERE / "store_icons.py", signer.public / "tabularr.gpg", signer.public / "tabularr.asc"):
        digest.update(file.name.encode() + b"\0" + file.read_bytes())
    digest.update(json.dumps([current_versions(state), state["versions"], signer.fingerprints, base_url], sort_keys=True).encode())
    return digest.hexdigest()


def check_tools():
    for tool in TOOLS:
        if shutil.which(tool) is None:
            raise Refusal(f"{tool} is not installed. On Debian: apt-get install dpkg-dev rpm createrepo-c appstream gnupg gpgv")


def build(arguments):
    import fcntl  # Linux only, and the unit tests import this file on Windows.

    output = pathlib.Path(arguments.output).expanduser().resolve()
    output.mkdir(parents=True, exist_ok=True)
    with open(output / ".lock", "w") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            raise Refusal(f"another run is writing {output}") from None
        recover(output)
        build_locked(arguments, output)


def refuse_other_keys(signer):
    """A package everybody gets is signed with the key whose public half the packages carry."""
    for name in ("tabularr.gpg", "tabularr.asc", "superseded.txt"):
        committed = HERE / "keys" / name
        if not committed.is_file() or committed.read_bytes() != (signer.public / name).read_bytes():
            raise Refusal(f"{committed} is not this signing key's public file. repository.ps1 key-publish copies it, and it is committed before the packages are built")


def refuse_other_files(release, sources):
    """The repository holds the files of the release, with one SHA-256 each."""
    listing = pathlib.Path(release) / "upload" / "SHA256SUMS"
    if not listing.is_file():
        raise Refusal(f"{listing} is missing. Name the folder tools/prepare-release.php wrote")
    released = {line.split()[0] for line in listing.read_text("utf-8").splitlines() if line.strip()}
    for path in sources:
        if sha256(path) not in released:
            raise Refusal(f"{path.name} is not a file of the release in {release}. Publish the file the release was prepared from")


def sign_packages(arguments):
    """Sign each .rpm of a version where the build left it, with the build record beside it.

    The file is signed once, so GitHub, the feed, and the repository hold one file with one hash. A
    run that stopped part way is run again and goes on.
    """
    signer = Signer(arguments.key_home)
    refuse_other_keys(signer)
    packages = [path for path in package_files(arguments.packages, arguments.version) if path.suffix == ".rpm"]
    if not packages:
        raise Refusal(f"found no .rpm of version {arguments.version}")
    for path in packages:
        sign_package(path, arguments.version, signer)


def sign_package(path, version, signer):
    if describe(path)[1] != version:
        raise Refusal(f"{path} is not version {version}")
    if not carries_keyring("rpm", path, signer.public):
        raise Refusal(
            f"{path.name} does not carry the public key files of this signing key. Copy the files of {signer.public} "
            "to deploy/repository/keys, commit them, and build the package again"
        )
    record_path = pathlib.Path(f"{path}.build.json")
    waiting = pathlib.Path(f"{record_path}.new")
    if not record_path.is_file():
        raise Refusal(f"{path.name} has no build record beside it. Build it with deploy/build.ps1")
    with tempfile.TemporaryDirectory() as scratch:
        database = pathlib.Path(scratch) / "trusted"
        database.mkdir()
        signer.trust_in_rpm(database)
        if signer.rpm_is_signed(path):
            signer.verify_rpm(database, path)
            if sha256(path) == json.loads(record_path.read_text("utf-8")).get("sha256"):
                log(f"{path.name} is already signed, nothing changed")
                return
            if not waiting.is_file() or sha256(path) != json.loads(waiting.read_text("utf-8")).get("sha256"):
                raise Refusal(f"{path.name} is signed and is not the file its build record describes. Build it again")
            os.replace(waiting, record_path)
            log(f"{path.name} was signed by a run that stopped, and its build record now describes it")
            return
        record = json.loads(record_path.read_text("utf-8"))
        if (sha256(path), path.stat().st_size) != (record.get("sha256"), record.get("size")):
            raise Refusal(f"{path.name} is not the file its build record describes. Build it again")
        signed = pathlib.Path(scratch) / path.name
        shutil.copyfile(path, signed)
        signer.sign_rpm(signed)
        if rpm_content_sha256(signed) != rpm_content_sha256(path):
            raise Refusal(f"signing changed more of {path.name} than its signature")
        signer.verify_rpm(database, signed)
        # The signed file takes the place of the built one by a rename, so no reader meets half of it.
        beside = path.with_name(f"{path.name}.new")
        shutil.copyfile(signed, beside)
        waiting.write_text(json.dumps({**record, "sha256": sha256(beside), "size": beside.stat().st_size, "signed_by": signer.fingerprints[0]}, indent=4) + "\n", "utf-8")
        os.sync()
        os.replace(beside, path)
        os.replace(waiting, record_path)
    log(f"signed {path.name}, SHA-256 {sha256(path)}")


def take_packages(arguments, state, signer):
    """Read the given packages into the state. Returns where each new one is."""
    sources, described = {}, []
    for path in package_files(arguments.packages, arguments.version):
        family, version, architecture = describe(path)
        if version != arguments.version:
            raise Refusal(f"{path} is version {version}, not {arguments.version}")
        if (family, architecture) in sources:
            raise Refusal(f"two packages are {family}/{architecture}: {sources[(family, architecture)]} and {path}")
        sources[(family, architecture)] = path
        described.append((family, architecture, sha256(path)))
    if arguments.release:
        refuse_other_files(arguments.release, sources.values())
    fresh = admit(state, arguments.version, described)
    identities = {(family, architecture): identity for family, architecture, identity in described}
    new = {}
    for family, architecture in fresh:
        path = sources[(family, architecture)]
        if family == "rpm" and not signer.rpm_is_signed(path):
            raise Refusal(f"{path.name} is not signed. repository.ps1 sign signs it, before tools/prepare-release.php reads it")
        if not carries_keyring(family, path, signer.public):
            raise Refusal(
                f"{path.name} does not carry the public key files of this signing key. Copy the files of {signer.public} "
                "to deploy/repository/keys, commit them, and build the package again"
            )
        entry = state["versions"].setdefault(arguments.version, {"published": now(), "files": {}})
        target = published_path(family, arguments.version, architecture)
        entry["files"][f"{family}/{architecture}"] = {"path": target, "identity": identities[(family, architecture)]}
        new[target] = path
    return new


def place_packages(root, public, state, signer, new):
    """Put every package the indexes name into the new folder, as it was built and signed."""
    for version in current_versions(state):
        for file in state["versions"][version]["files"].values():
            target = root / file["path"]
            if file["path"] in new:
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(new[file["path"]], target)
                file["sha256"], file["size"] = sha256(target), target.stat().st_size
                continue
            if not target.is_file():
                if not (public / file["path"]).is_file():
                    raise Refusal(f"{file['path']} is published, and {public} does not have it. Restore it from the web host")
                link(public / file["path"], target)
            if sha256(target) != file["sha256"]:
                raise Refusal(f"{file['path']} in {public} is not the file that was published. Restore it from the web host")


def build_locked(arguments, output):
    signer = Signer(arguments.key_home)
    state = load_state(output)
    public = output / "public"
    new = take_packages(arguments, state, signer) if arguments.version else {}
    for version in arguments.withdraw:
        if withdraw(state, version):
            log(f"withdrawing {version}")
    if not current_versions(state):
        raise Refusal("nothing is published yet, so --version is needed")
    drop_oldest(state)
    if state["recipe"] == recipe(state, signer, arguments.base_url):
        write_upload(output)
        log("already up to date, nothing changed")
        return

    date = datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0)
    with tempfile.TemporaryDirectory(prefix=".next-", dir=output) as scratch:
        root = pathlib.Path(scratch) / "public"
        root.mkdir()
        # A client may have read the last index a moment before an upload, so every file that
        # index named stays for one more build. A withdrawn version's packages go at once.
        withdrawn = {file["path"] for entry in state["versions"].values() if entry.get("withdrawn") for file in entry["files"].values()}
        carried = [path for path in state["indexes"] if path not in withdrawn and (public / path).is_file()]
        place_packages(root, public, state, signer, new)

        store_folder = pathlib.Path(scratch) / "store"
        store_folder.mkdir()
        read_store_data(root / files_of(state, "deb", "amd64")[0], store_folder)
        screenshots = write_screenshots(root)
        xml = catalog_xml((store_folder / "metainfo.xml").read_bytes(), [(f"{arguments.base_url}/{path}", caption) for path, caption in screenshots])
        store = {"folder": store_folder, "xml": xml, "yaml": dep11_yaml(xml, store_folder)}
        named = [file["path"] for version in current_versions(state) for file in state["versions"][version]["files"].values()]
        pictures = [path for path, _ in screenshots]
        state["indexes"] = sorted({*named, *pictures, *write_apt(root, state, store, signer, date), *write_rpm(root, state, store, signer, date)})
        for path in carried:
            if not (root / path).exists():
                link(public / path, root / path)

        fill = {"{{BASE_URL}}": arguments.base_url, "{{FINGERPRINTS}}": "\n".join(grouped(key) for key in (*signer.retired, *signer.fingerprints))}
        for template, target in (("htaccess", ".htaccess"), ("index.html", "index.html"), ("tabularr.sources", "tabularr.sources"), ("tabularr.repo", "tabularr.repo"), ("tabularr-opensuse.repo", "tabularr-opensuse.repo")):
            text = (TEMPLATES / template).read_text("utf-8")
            for mark, value in fill.items():
                text = text.replace(mark, value)
            write(root, target, text)
        for name in ("tabularr.gpg", "tabularr.asc"):
            shutil.copyfile(signer.public / name, root / name)
        state["recipe"] = recipe(state, signer, arguments.base_url)
        write(root, STATE, json.dumps(state, indent=2, sort_keys=True) + "\n")
        verify(root, signer)
        log("every index, package, and signature checks out")
        os.sync()
        switch(output, root)
    write_upload(output)
    log(f"offers {', '.join(current_versions(state))}")
    log(f"upload the three folders of {output / 'upload'} in the order of their numbers")


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--version", help="the version to publish, such as 0.1.0.1850~beta")
    parser.add_argument("--packages", action="append", default=[], help="a folder of built packages, or one package file; repeatable")
    parser.add_argument("--sign", action="store_true", help="sign the .rpm of --version where it lies, and publish nothing")
    parser.add_argument("--release", help="the folder tools/prepare-release.php wrote, whose files the packages have to be")
    parser.add_argument("--output", help="the folder that holds public/ and upload/")
    parser.add_argument("--key-home", default="~/.tabularr-signing", help="where make-key.sh put the signing key")
    parser.add_argument("--base-url", default=BASE_URL)
    parser.add_argument("--withdraw", action="append", default=[], metavar="VERSION")
    arguments = parser.parse_args()
    if arguments.sign and not arguments.version:
        parser.error("--sign needs --version")
    if not arguments.sign and not arguments.output:
        parser.error("--output is required")
    try:
        check_tools()
        if arguments.sign:
            sign_packages(arguments)
        else:
            build(arguments)
    except Refusal as refusal:
        sys.exit(f"[repository] stopped: {refusal}")


if __name__ == "__main__":
    main()
