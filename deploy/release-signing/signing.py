#!/usr/bin/env python3
"""Makes and replaces the key that signs a release, and signs one with it.

The maintainer runs it through signing.ps1, because it asks for passphrases nobody else should
know. The keys are OpenSSH Ed25519 keys, and ssh-keygen makes them and signs with them.

  key-new     --backup DIR             make the active key and the spare
  key-replace --backup DIR [--stolen]  the spare becomes active, and a new spare is made
  key-check   --backup DIR             open every key of a backup, such as a second copy of it
  key-restore --backup DIR             put the signing keys of a backup into an empty home
  key-show                             the keys and which of them sign
  sign        --release DIR --current FILE --keys FILE [--image-digest sha256:...]

The home is ~/.tabularr-release-signing unless --home names another. The spare's secret half is in
the backup alone. The backup takes a folder on a USB stick or another disk, and every step opens
what it wrote there before the home changes. A step that stops part way is run again and goes on
from the backup it wrote. Nothing is written outside the home, the named backup or release, and a
temporary folder of its own, whatever goes wrong.

docs/PACKAGING.md "The release signing key" says what each step changes for an install.
"""

import argparse
import base64
import getpass
import hashlib
import json
import os
import re
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import urllib.error
import urllib.request
from datetime import datetime, timedelta, timezone
from email.utils import parsedate_to_datetime
from pathlib import Path

IDENTITY = "releases@tabularr.com"
FEED = "tabularr-update-feed"
RELEASE = "tabularr-release"
BACKUP_NAME = "tabularr-release-key"
KEYS_FILE = "release-signing-keys.txt"
SIGNERS_FILE = "release-keys.txt"
CHECKSUMS = "SHA256SUMS"
IMAGE_DIGEST = "IMAGE-DIGEST"
SHORTEST_PASSPHRASE = 12
CLOCK_HOSTS = ("https://www.cloudflare.com/", "https://github.com/", "https://www.debian.org/")
CLOCK_TOLERANCE = timedelta(minutes=2)
TIME_FORMAT = "%Y-%m-%dT%H:%M:%SZ"

KEYS_HEADER = """\
# The public keys that sign the update feed and the downloads, from the oldest to the newest.
# The last is the spare. docs/PACKAGING.md "The release signing key" says how one is replaced.
"""
SIGNERS_HEADER = """\
# Tabularr's release keys, which "ssh-keygen -Y verify" reads to check a download.
# https://tabularr.com/guides/getting-started/check-a-download says how.
"""
BACKUP_NOTE = """\
This folder is the backup of the keys that sign Tabularr's releases and its update feed.

1, 2, ...     The keys themselves, each locked by its own passphrase. Without the passphrase a key
              is useless, so keep the passphrases somewhere else, such as a password manager.
*.pub         The public halves, which everybody may have.
state.json    Which key signs and which is the spare. The spare is in this folder alone.

To use it on another computer: signing.ps1 key-restore -Backup this-folder's-parent
"""


class Refusal(Exception):
    """Why a step stopped. Nothing it names was changed."""


# ---------------------------------------------------------------- where it may write

WRITE_FLAGS = os.O_WRONLY | os.O_RDWR | os.O_CREAT | os.O_TRUNC | os.O_APPEND
CHANGES = {"os.mkdir": 1, "os.remove": 1, "os.rmdir": 1, "os.rename": 2, "os.link": 2, "os.symlink": 2, "os.chmod": 1, "os.chown": 1, "os.truncate": 1, "os.utime": 1, "shutil.rmtree": 1}
# The terminal getpass asks on, and what subprocess opens in place of a stream.
DEVICES = ("/dev/tty", "/dev/null", "nul")
# What confine() judges a path with. A path nothing confines is not judged.
judges = []


def judge_all(path):
    for judge in judges:
        judge(path)


def confine(roots):
    """Refuses every write of this process outside the roots, and every program but ssh-keygen.

    It stands below every other check, so a step whose own check is wrong still changes nothing else.
    It cannot be taken off. A link out of a root is followed before the path is judged.
    """
    allowed = [os.path.realpath(root) for root in roots]

    def judge(path):
        if isinstance(path, int):
            return
        name = os.fspath(path)
        name = os.fsdecode(name)
        if name.lower() in DEVICES:
            return
        real = os.path.realpath(name)
        if not any(real == root or real.startswith(root.rstrip(os.sep) + os.sep) for root in allowed):
            raise Refusal("%s is outside the folders this step may write to, so it was not written" % name)

    def watch(event, arguments):
        if event == "open":
            path, mode, flags = arguments
            if (isinstance(mode, str) and set(mode) & set("wax+")) or (isinstance(flags, int) and flags & WRITE_FLAGS):
                judge(path)
        elif event in CHANGES:
            # A path beside a folder's descriptor lies in a tree shutil.rmtree was judged for.
            descriptor = arguments[-1] if event in ("os.remove", "os.rmdir") else -1
            for path in arguments[: CHANGES[event]] if descriptor == -1 else ():
                judge(path)
        elif event == "subprocess.Popen":
            # Windows hands the hook one string, and every other system a list.
            command = arguments[1]
            program = command.split()[0].strip('"') if isinstance(command, str) else os.fspath(command[0])
            if os.path.basename(program) != "ssh-keygen":
                raise Refusal("%s is not a program this step runs" % program)

    judges.append(judge)
    sys.addaudithook(watch)


# ---------------------------------------------------------------- what a test stands in for


def test_name():
    """The comment of a throwaway key, or an empty string for the real one."""
    name = os.environ.get("TABULARR_TEST_KEY_NAME", "")
    if IDENTITY in name:
        raise Refusal("a test key must not carry the real key's name")
    return name


def ask_passphrase(question, testing):
    """A passphrase typed into the terminal. A throwaway key's may come from the environment."""
    if testing:
        return os.environ["TABULARR_TEST_PASSPHRASE_" + question.split()[0].upper()]
    if not sys.stdin.isatty():
        raise Refusal("run this in a terminal, because it asks for a passphrase")
    return getpass.getpass("  %s: " % question)


def ssh_keygen(arguments, passphrase="", stdin=None):
    """Runs ssh-keygen, which takes a passphrase from a helper rather than from its arguments.

    It writes a key where -f says, and a signature beside the message, so those paths are judged here.
    """
    if "-t" in arguments:
        judge_all(arguments[arguments.index("-f") + 1])
    elif "sign" in arguments:
        judge_all(arguments[-1])
    with tempfile.TemporaryDirectory() as folder:
        helper = Path(folder) / "ask"
        helper.write_text("#!/bin/sh\nprintf '%s\\n' \"$TABULARR_PASSPHRASE\"\n", encoding="ascii")
        helper.chmod(0o700)
        return subprocess.run(
            ["ssh-keygen", *[str(argument) for argument in arguments]],
            input=stdin,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env={**os.environ, "SSH_ASKPASS": str(helper), "SSH_ASKPASS_REQUIRE": "force", "DISPLAY": ":0", "TABULARR_PASSPHRASE": passphrase},
        )


def network_times():
    """The time each host's answer carries, from the ones that answer. TLS says who answered."""
    times = []
    for host in CLOCK_HOSTS:
        try:
            with urllib.request.urlopen(urllib.request.Request(host, method="HEAD"), timeout=10) as answer:
                date = answer.headers.get("Date", "")
        except urllib.error.HTTPError as error:
            date = error.headers.get("Date", "")
        except OSError:
            continue
        try:
            times.append(parsedate_to_datetime(date))
        except (TypeError, ValueError):
            continue
    return times


def flush():
    """Waits until what was written reached the disk, a stick's included."""
    if hasattr(os, "sync"):
        os.sync()


def now():
    return datetime.now(timezone.utc)


# ---------------------------------------------------------------- keys


def key_blob(line):
    """The bytes of a public key on one line, or None."""
    parts = line.split()
    if len(parts) < 2 or parts[0] != "ssh-ed25519":
        return None
    try:
        return base64.b64decode(parts[1], validate=True)
    except ValueError:
        return None


def is_throwaway(line):
    """Whether a public key is a throwaway one. The real key carries its own name, whatever the environment says."""
    return line.split()[2:] != [IDENTITY]


def fingerprint(line):
    blob = key_blob(line)
    if blob is None:
        raise Refusal("%r is not an Ed25519 public key" % line)
    return "SHA256:" + base64.b64encode(hashlib.sha256(blob).digest()).decode().rstrip("=")


def make_key(path, passphrase):
    comment = test_name() or IDENTITY
    # The new key's two questions are the same one, so the helper answers both.
    result = ssh_keygen(["-q", "-t", "ed25519", "-a", "100", "-C", comment, "-f", path], passphrase)
    if result.returncode != 0 or not path.is_file():
        raise Refusal("ssh-keygen made no key: " + result.stderr.decode(errors="replace").strip())
    # ssh-keygen makes an unlocked key when it is given no passphrase at all.
    if ssh_keygen(["-y", "-P", "", "-f", path]).returncode == 0:
        raise Refusal("the new key has no passphrase, so it was not kept")


def opens(path, passphrase):
    """Whether a passphrase opens a key and the key is the one its public file names."""
    result = ssh_keygen(["-y", "-f", path], passphrase)
    public = Path(str(path) + ".pub")
    return result.returncode == 0 and public.is_file() and key_blob(result.stdout.decode()) == key_blob(public.read_text())


def sign_bytes(key, passphrase, namespace, message):
    """The armored signature of some bytes, checked against the key's public half."""
    with tempfile.TemporaryDirectory() as folder:
        file = Path(folder) / "message"
        file.write_bytes(message)
        result = ssh_keygen(["-q", "-Y", "sign", "-f", key, "-n", namespace, file], passphrase)
        signature = Path(str(file) + ".sig")
        if result.returncode != 0 or not signature.is_file():
            raise Refusal("ssh-keygen did not sign: " + result.stderr.decode(errors="replace").strip())
        signers = Path(folder) / "signers"
        signers.write_text("%s %s" % (IDENTITY, Path(str(key) + ".pub").read_text()), encoding="ascii")
        check = ssh_keygen(["-Y", "verify", "-f", signers, "-I", IDENTITY, "-n", namespace, "-s", signature], stdin=message)
        if check.returncode != 0:
            raise Refusal("the signature does not verify, so it was not kept")
        return signature.read_text(encoding="ascii")


def armor_to_base64(armored):
    return "".join(line for line in armored.split("\n") if line and not line.startswith("-----"))


def signer_of(signature):
    """The fingerprint of the key a base64 signature names, or an empty string."""
    try:
        data = base64.b64decode(signature, validate=True)
        size = int.from_bytes(data[10:14], "big")
        if data[:6] != b"SSHSIG" or len(data) < 14 + size:
            return ""
        return "SHA256:" + base64.b64encode(hashlib.sha256(data[14 : 14 + size]).digest()).decode().rstrip("=")
    except ValueError:
        return ""


# ---------------------------------------------------------------- the home and the backup


def empty_state():
    # `sign` from the oldest to the newest. `retired` keys sign no more and are not stolen. Each step
    # that changes a key raises `generation`, which says whether the home and a backup belong together.
    return {"generation": 0, "sign": [], "spare": 0, "retired": [], "issued": {}}


def load_state(folder):
    path = Path(folder) / "state.json"
    refuse_link(path)
    if not path.is_file():
        return empty_state()
    try:
        state = {**empty_state(), **json.loads(path.read_text(encoding="utf-8"))}
        sound = all(type(number) is int and number > 0 for number in [*state["sign"], *state["retired"], state["spare"], state["generation"]])
    except (ValueError, TypeError):
        sound = False
    if not sound:
        raise Refusal("%s is not one this script wrote" % path)
    return state


def numbers(state):
    return {*state["sign"], *state["retired"], state["spare"]}


def key_files(state):
    """The names of the files a home holds in `keys`: the secrets that sign, and every public half."""
    return {"%d" % number for number in state["sign"]} | {"%d.pub" % number for number in numbers(state)}


def write_text(path, text):
    """Replaces a file whole, so a step that stops part way leaves the old one."""
    part = Path(str(path) + ".part")
    part.write_text(text, encoding="utf-8", newline="\n")
    part.replace(path)


def public_files(state, lines):
    """The app's key list and the list a person checks a download with, from the public keys."""
    newest = state["sign"][-1]
    trusted = [lines[newest], lines[state["spare"]]]
    everybody = [lines[number] for number in sorted({*state["retired"], *state["sign"], state["spare"]})]
    signers = ["%s namespaces=\"%s\" %s" % (IDENTITY, RELEASE, " ".join(line.split()[:2])) for line in everybody]
    return {
        KEYS_FILE: KEYS_HEADER + "".join(line.strip() + "\n" for line in trusted),
        SIGNERS_FILE: SIGNERS_HEADER + "".join(line + "\n" for line in signers),
    }


def read_public(folder, state):
    return {number: (Path(folder) / ("%d.pub" % number)).read_text(encoding="utf-8") for number in numbers(state)}


def inside_repository(path):
    folder = Path(path).resolve()
    return any((parent / ".git").exists() for parent in [folder, *folder.parents])


def refuse_link(path):
    """A link would put the files somewhere other than where the name says."""
    if os.path.islink(str(path).rstrip("/")):
        raise Refusal("%s is a link. Name the folder it leads to" % path)


def refuse_link_above(path):
    """A link above a backup would put it on another drive than its name says."""
    folder = Path(os.path.abspath(path))
    for part in (folder, *folder.parents):
        refuse_link(part)


def refuse_bad_backup(path, home):
    refuse_link_above(path)
    folder = Path(path).resolve()
    if folder == Path(folder.anchor) or re.fullmatch(r"/mnt/[a-z]/*", str(path)) or re.fullmatch(r"/mnt/[a-z]", str(folder)):
        raise Refusal("the backup takes a folder, and %s is the root of a drive. Name a folder on it" % path)
    drive = re.match(r"/mnt/[a-z](?=/)", str(folder))
    if drive and not os.path.ismount(drive.group()):
        raise Refusal("there is no drive at %s. Plug the stick in, and start this through signing.ps1" % drive.group())
    if inside_repository(folder):
        raise Refusal("%s is inside a repository. Name a folder outside it" % path)
    if Path(home).resolve() in [folder, *folder.parents]:
        raise Refusal("%s is inside the key's own home, so it is no backup" % path)
    if not folder.parent.is_dir():
        raise Refusal("there is no folder %s to make %s in" % (folder.parent, folder.name))


def stage_folder():
    """A folder of this run's own temporary one, which is in memory where a computer offers that."""
    return tempfile.TemporaryDirectory()


def copy_file(source, target):
    """Copies a file whole, so a step that stops part way leaves the old one. A link is not read."""
    refuse_link(source)
    part = Path(str(target) + ".part")
    shutil.copyfile(source, part)
    part.chmod(stat.S_IRUSR | stat.S_IWUSR)
    part.replace(target)


def copy_key(source, target):
    copy_file(source, target)
    copy_file(str(source) + ".pub", str(target) + ".pub")


def copy_public(folder, stage, state):
    """The public halves the state names, and no other file that lies beside them."""
    for number in numbers(state):
        copy_file(folder / ("%d.pub" % number), Path(stage) / ("%d.pub" % number))


def settle_backup(backup):
    """Puts a backup folder back to one backup, after a step that stopped while it wrote one."""
    refuse_link_above(backup)
    folder, fresh, old = (Path(backup) / (BACKUP_NAME + end) for end in ("", ".new", ".old"))
    for path in (folder, fresh, old):
        refuse_link(path)
    if not folder.exists() and old.exists():
        old.rename(folder)
        print("[key] put the last whole backup back in %s" % folder)
    if fresh.exists():
        aside = Path(backup) / ("%s.unfinished-%s" % (BACKUP_NAME, now().strftime("%Y%m%d%H%M%S")))
        fresh.rename(aside)
        print("[key] a step stopped while it wrote %s. Nothing uses it, and it can be deleted" % aside)
    return folder


def write_backup(backup, stage, state, passphrases):
    """Writes the whole backup, and opens every key in it before the one before it goes."""
    folder, fresh, old = (Path(backup) / (BACKUP_NAME + end) for end in ("", ".new", ".old"))
    fresh.mkdir(parents=True)
    for file in sorted(Path(stage).iterdir()):
        shutil.copyfile(file, fresh / file.name)
    write_text(fresh / "state.json", json.dumps(state, indent=2) + "\n")
    write_text(fresh / "READ-ME.txt", BACKUP_NOTE)
    flush()
    open_backup(fresh, state, passphrases)
    if folder.exists():
        # This step opened the backup it replaces, so one an earlier step left behind is spare.
        if old.exists():
            shutil.rmtree(old)
        folder.rename(old)
    fresh.rename(folder)
    flush()
    if old.exists():
        try:
            shutil.rmtree(old)
        except OSError:
            print("[key] could not remove %s, the backup this one replaces. Delete it by hand" % old)
    flush()
    print("[key] the backup is in %s, and every key in it opened" % folder)


def refuse_other_keys(home, state, folder):
    """The numbers of two homes' keys are the same, so the keys themselves are compared."""
    for number in numbers(state):
        public, other = (Path(place) / ("%d.pub" % number) for place in (Path(home) / "keys", folder))
        if public.is_file() and other.is_file() and key_blob(other.read_text()) != key_blob(public.read_text()):
            raise Refusal("key %d in %s is another key than this computer's. It is the backup of another home" % (number, folder))


def refuse_strange_keys(home, known, folder=None):
    """Refuses a home that holds a file no step put there, which this one could write over or remove."""
    for file in sorted((Path(home) / "keys").iterdir()):
        if file.suffix == ".part":
            continue
        if file.name not in known:
            raise Refusal("%s is no key of the step this home is at, and it may be a key no backup has. Move it out of %s first" % (file, file.parent))
        if folder is not None and file.read_bytes() != (folder / file.name).read_bytes():
            raise Refusal("%s is another key than the backup's, and it may be a key no backup has. Move it out of %s first" % (file, file.parent))


def open_backup(folder, state, passphrases):
    """Opens each key as a computer that has only the backup would, and signs with it."""
    with stage_folder() as trial:
        for number in [*state["sign"], state["spare"]]:
            for name in ("%d" % number, "%d.pub" % number):
                if not (folder / name).is_file():
                    raise Refusal("the backup in %s lacks %s" % (folder, name))
            copy = Path(trial) / str(number)
            copy_key(folder / str(number), copy)
            if not opens(copy, passphrases[number]):
                raise Refusal("the backup of key %d in %s does not open with that passphrase" % (number, folder))
            sign_bytes(copy, passphrases[number], RELEASE, b"trial\n")


def new_passphrase(question, other=""):
    testing = test_name() != ""
    while True:
        passphrase = ask_passphrase(question, testing)
        problem = ""
        if len(passphrase) < SHORTEST_PASSPHRASE:
            problem = "it has fewer than %d characters" % SHORTEST_PASSPHRASE
        elif other and passphrase == other:
            problem = "it is the other key's passphrase, and the two must differ"
        elif not testing and ask_passphrase(question + ", once more", testing) != passphrase:
            problem = "the two differ"
        if problem == "":
            return passphrase
        if testing:
            raise Refusal("the passphrase was refused, because " + problem)
        print("[key] not that one, because %s" % problem)


def known_passphrase(question, key):
    testing = is_throwaway(Path(str(key) + ".pub").read_text())
    for _ in range(1 if testing else 3):
        passphrase = ask_passphrase(question, testing)
        if opens(key, passphrase):
            return passphrase
        print("[key] that does not open it")
    raise Refusal("the key was not opened, and nothing changed")


def open_home(home):
    refuse_link(home)
    if inside_repository(home):
        raise Refusal("%s is inside a repository. Name a folder outside it" % home)
    Path(home).mkdir(exist_ok=True)
    Path(home).chmod(0o700)
    (Path(home) / "keys").mkdir(exist_ok=True)
    (Path(home) / "public").mkdir(exist_ok=True)


def close_step(home, stage, state):
    """The home takes the signing keys, the public halves, and the public files. The spare stays out.

    state.json moves last, so a step that stops here is finished by the next run.
    """
    keys = Path(home) / "keys"
    for number in state["sign"]:
        copy_key(Path(stage) / str(number), keys / str(number))
    copy_public(Path(stage), keys, state)
    for name, text in public_files(state, read_public(stage, state)).items():
        write_text(Path(home) / "public" / name, text)
    for file in keys.iterdir():
        if re.fullmatch(r"[1-9][0-9]*(\.pub)?(\.part)?", file.name) and file.name not in key_files(state):
            file.unlink()
    write_text(Path(home) / "state.json", json.dumps(state, indent=2) + "\n")


def key_new(home, backup):
    refuse_bad_backup(backup, home)
    open_home(home)
    if load_state(home)["sign"]:
        raise Refusal("there is already a key in %s. key-replace makes the next one" % home)
    if any((Path(backup) / (BACKUP_NAME + end)).exists() for end in ("", ".new", ".old")):
        raise Refusal("%s already holds a backup, or part of one. key-restore puts it on this computer. Name another folder for a new key" % backup)
    refuse_strange_keys(home, set())
    print("[key] two keys are made, each with a passphrase of its own")
    with stage_folder() as stage:
        active = new_passphrase("Active key's passphrase")
        spare = new_passphrase("Spare key's passphrase", active)
        make_key(Path(stage) / "1", active)
        make_key(Path(stage) / "2", spare)
        state = {**empty_state(), "generation": 1, "sign": [1], "spare": 2}
        write_backup(backup, stage, state, {1: active, 2: spare})
        close_step(home, stage, state)
    key_show(home)


def key_replace(home, backup, stolen):
    refuse_bad_backup(backup, home)
    open_home(home)
    state = load_state(home)
    if not state["sign"]:
        raise Refusal("there is no key in %s. key-restore puts the backup's on this computer first" % home)
    folder = settle_backup(backup)
    kept = load_state(folder)
    if not kept["sign"]:
        raise Refusal("%s holds no backup, and the spare is nowhere else" % backup)
    refuse_other_keys(home, state, folder)
    if kept["generation"] == state["generation"] + 1:
        refuse_strange_keys(home, key_files(state) | key_files(kept))
        finish_step(home, folder, {**kept, "issued": state["issued"]})
        return
    if kept["generation"] != state["generation"]:
        raise Refusal("the backup is of step %d and this computer is at step %d. Use the newest backup" % (kept["generation"], state["generation"]))
    refuse_strange_keys(home, key_files(state))
    old = state["sign"][-1]
    number = state["spare"] + 1
    with stage_folder() as stage:
        stage = Path(stage)
        copy_public(folder, stage, state)
        copy_key(folder / str(state["spare"]), stage / str(state["spare"]))
        passphrases = {state["spare"]: known_passphrase("Spare key's passphrase, which becomes the active one", stage / str(state["spare"]))}
        if not stolen:
            copy_key(folder / str(old), stage / str(old))
            passphrases[old] = known_passphrase("Active key's passphrase", stage / str(old))
        passphrases[number] = new_passphrase("New spare's passphrase", passphrases[state["spare"]])
        make_key(stage / str(number), passphrases[number])
        # Every key that signs lies on this computer, so a theft takes all of them. A key that a
        # planned replacement ended signs no more and still checks the downloads it signed.
        gone = state["sign"] if stolen else [other for other in state["sign"] if other != old]
        replaced = {
            **state,
            "generation": state["generation"] + 1,
            "sign": [state["spare"]] if stolen else [old, state["spare"]],
            "spare": number,
            "retired": state["retired"] if stolen else sorted({*state["retired"], *gone}),
        }
        for other in gone if stolen else []:
            (stage / ("%d.pub" % other)).unlink()
        write_backup(backup, stage, replaced, passphrases)
        close_step(home, stage, replaced)
    finished(home)


def finish_step(home, folder, state):
    """Ends a replacement that stopped between its backup and this computer's home."""
    print("[key] an earlier run wrote this backup and stopped before this computer changed, so this run finishes it")
    with stage_folder() as stage:
        copy_public(folder, stage, state)
        passphrases = {}
        for number in [*state["sign"], state["spare"]]:
            copy_key(folder / str(number), Path(stage) / str(number))
            kind = "Spare" if number == state["spare"] else "Active"
            passphrases[number] = known_passphrase("%s key's passphrase (key %d)" % (kind, number), Path(stage) / str(number))
        open_backup(folder, state, passphrases)
        close_step(home, stage, state)
    finished(home)


def finished(home):
    key_show(home)
    print("[key] run key-publish, commit the two files, and build the next release with them")


def key_check(backup):
    folder = settle_backup(backup)
    state = load_state(folder)
    if not state["sign"]:
        raise Refusal("%s holds no backup" % backup)
    with stage_folder() as stage:
        passphrases = {}
        for number in [*state["sign"], state["spare"]]:
            kind = "Spare" if number == state["spare"] else "Active"
            copy_key(folder / str(number), Path(stage) / str(number))
            passphrases[number] = known_passphrase("%s key's passphrase (key %d)" % (kind, number), Path(stage) / str(number))
        open_backup(folder, state, passphrases)
    print("[key] every key in %s opened and signed" % folder)


def key_restore(home, backup):
    open_home(home)
    if load_state(home)["sign"]:
        raise Refusal("%s already holds a key. Restore into an empty home" % home)
    folder = settle_backup(backup)
    state = load_state(folder)
    if not state["sign"]:
        raise Refusal("%s holds no backup" % backup)
    refuse_strange_keys(home, key_files(state), folder)
    with stage_folder() as stage:
        copy_public(folder, stage, state)
        for number in state["sign"]:
            copy_key(folder / str(number), Path(stage) / str(number))
            known_passphrase("Active key's passphrase (key %d)" % number, Path(stage) / str(number))
        close_step(home, stage, state)
    key_show(home)


def key_show(home):
    state = load_state(home)
    if not state["sign"]:
        print("[key] there is no key in %s" % home)
        return
    lines = read_public(Path(home) / "keys", state)
    for number in sorted(lines):
        use = "signs" if number in state["sign"] else "the spare, in the backup alone" if number == state["spare"] else "retired"
        print("[key] key %d, %s: %s" % (number, use, fingerprint(lines[number])))


# ---------------------------------------------------------------- signing a release


def check_clock():
    times = network_times()
    if not times:
        raise Refusal("no network time could be read, so the clock is unchecked. Connect to the internet and run this again")
    for time in times:
        if abs(time - now()) > CLOCK_TOLERANCE:
            raise Refusal("this PC's clock reads %s and the network says %s. Correct the clock first" % (now().strftime(TIME_FORMAT), time.strftime(TIME_FORMAT)))


def issue_time(state, signers, current):
    """The time to sign with, or a refusal when it is not later than the last list one of these keys signed."""
    issued = now().strftime(TIME_FORMAT)
    for signer in signers:
        last = state["issued"].get(signer, "")
        if issued <= last:
            raise Refusal("the last list this key signed says %s, and the clock says %s. A later list needs a later time" % (last, issued))
    try:
        document = json.loads(current)
        served = json.loads(base64.b64decode(document["payload"], validate=True))["issued"]
        by = {signer_of(signature) for signature in document["signatures"]}
    except (ValueError, KeyError, TypeError) as error:
        raise Refusal("the feed the website serves now cannot be read: %s" % error)
    if by & set(signers) and issued <= served:
        raise Refusal("the feed the website serves now says %s, and the clock says %s. A later list needs a later time" % (served, issued))
    return issued


def payload_bytes(text, issued):
    payload = json.loads(text)
    if payload.get("issued") != "" or not isinstance(payload.get("channels"), dict):
        raise Refusal("the release list is not one tools/prepare-release.php wrote")
    payload["issued"] = issued
    return (json.dumps(payload, indent=4, ensure_ascii=False) + "\n").encode("utf-8")


def check_sums(upload):
    """Every file of the upload folder is listed with its own hash, and nothing else is. Answers the list."""
    listed = {}
    for line in (upload / CHECKSUMS).read_text(encoding="utf-8").splitlines():
        match = re.fullmatch(r"([0-9a-f]{64})  ([A-Za-z0-9._-]+)", line)
        if match is None:
            raise Refusal("%s has a line that is not a checksum: %r" % (CHECKSUMS, line))
        listed[match.group(2)] = match.group(1)
    made = {CHECKSUMS, CHECKSUMS + ".sig", IMAGE_DIGEST, IMAGE_DIGEST + ".sig"}
    present = {file.name for file in upload.iterdir()} - made
    if present != set(listed):
        raise Refusal("%s and the folder disagree about %s" % (CHECKSUMS, ", ".join(sorted(present ^ set(listed)))))
    for name, expected in listed.items():
        digest = hashlib.sha256()
        with open(upload / name, "rb") as file:
            for chunk in iter(lambda: file.read(1 << 20), b""):
                digest.update(chunk)
        if digest.hexdigest() != expected:
            raise Refusal("%s is not the file %s lists" % (name, CHECKSUMS))
    return listed


def check_payload(text, facts, listed, upload):
    """The list offers this release, and each file it names is the one in the upload folder."""
    offered = [entry for entry in json.loads(text)["channels"].values() if entry.get("version") == facts["version"]]
    if not offered:
        raise Refusal("the list to sign offers no %s" % facts["version"])
    for entry in offered:
        files = list((entry.get("files") or {}).values())
        if not files:
            raise Refusal("the list to sign names no file of %s" % facts["version"])
        for file in files:
            place, _, name = file["url"].rpartition("/")
            if listed.get(name) != file["sha256"] or (upload / name).stat().st_size != file["size"]:
                raise Refusal("the list to sign names another %s than the upload folder holds" % name)
            if not place.endswith("/v" + facts["release"]):
                raise Refusal("the list to sign offers %s from %s, which is not release %s" % (name, place, facts["release"]))


def show_payload(text):
    channels = json.loads(text)["channels"]
    for channel, entry in channels.items():
        print("[sign] channel %s offers %s" % (channel, entry.get("version")))
        for file in (entry.get("files") or {}).values():
            print("[sign]   %s  %s" % (file["sha256"], file["url"]))
    if not channels:
        print("[sign] no channel offers a release")


def image_lines(facts, digest):
    if re.fullmatch(r"sha256:[0-9a-f]{64}", digest) is None:
        raise Refusal("--image-digest takes the digest the registry shows, sha256: and 64 characters")
    return "image %s\nrelease %s\nversion %s\ndigest %s\n" % (facts["image"], facts["release"], facts["version"], digest)


def sign(home, release, current, keys, digest):
    refuse_link(release)
    release = Path(release)
    state = load_state(home)
    if not state["sign"]:
        raise Refusal("there is no key in %s" % home)
    lines = read_public(Path(home) / "keys", state)
    committed = Path(keys).read_text(encoding="utf-8")
    if committed != public_files(state, lines)[KEYS_FILE]:
        raise Refusal("%s is not the key list of this home. Run key-publish and commit it first" % keys)
    payload = release / "sign" / "updates-payload.json"
    if not payload.is_file():
        raise Refusal("%s is not a folder tools/prepare-release.php wrote" % release)
    dry = release / "DRY-RUN-do-not-upload"
    if dry.exists() and not all(is_throwaway(lines[number]) for number in state["sign"]):
        raise Refusal("%s is a dry run, and the real key signs no dry run" % release)
    upload = dry if dry.exists() else release / "upload"
    facts = {}
    if upload.exists():
        facts = json.loads((release / "sign" / "image.json").read_text(encoding="utf-8"))
        image = image_lines(facts, digest)
        check_payload(payload.read_text(encoding="utf-8"), facts, check_sums(upload), upload)
    elif digest:
        raise Refusal("%s has no files to upload, so it takes no --image-digest" % release)

    check_clock()
    signers = [fingerprint(lines[number]) for number in state["sign"]]
    issued = issue_time(state, signers, Path(current).read_text(encoding="utf-8"))
    feed = payload_bytes(payload.read_text(encoding="utf-8"), issued)
    show_payload(feed.decode("utf-8"))
    passphrases = {}
    for number in state["sign"]:
        passphrases[number] = known_passphrase("Active key's passphrase (key %d)" % number, Path(home) / "keys" / str(number))

    newest = state["sign"][-1]
    key = Path(home) / "keys" / str(newest)
    if upload.exists():
        write_text(upload / IMAGE_DIGEST, image)
        for name in (CHECKSUMS, IMAGE_DIGEST):
            write_text(upload / (name + ".sig"), sign_bytes(key, passphrases[newest], RELEASE, (upload / name).read_bytes()))
    signatures = [armor_to_base64(sign_bytes(Path(home) / "keys" / str(number), passphrases[number], FEED, feed)) for number in state["sign"]]
    # The time is recorded before the list exists, so a list nobody recorded is never published.
    state["issued"].update({signer: issued for signer in signers})
    write_text(Path(home) / "state.json", json.dumps(state, indent=2) + "\n")
    (release / "site" / "public").mkdir(parents=True, exist_ok=True)
    write_text(
        release / "site" / "public" / "updates.json",
        json.dumps({"payload": base64.b64encode(feed).decode(), "signatures": signatures}, indent=4) + "\n",
    )
    print("[sign] signed at %s with %s" % (issued, ", ".join(signers)))
    if (release / "STEPS.md").is_file():
        print("[sign] STEPS.md in %s has the next step" % release)
    else:
        print("[sign] copy the site folder of %s over the repository's, and commit it" % release)


def stop_on_signals():
    """A closed terminal or a stop ends the run as an error does, so the temporary folder goes with it."""

    def stop(number, frame):
        for name in names:
            signal.signal(name, signal.SIG_IGN)
        raise SystemExit("[key] stopped. Run the same step again")

    names = [getattr(signal, name) for name in ("SIGHUP", "SIGINT", "SIGTERM") if hasattr(signal, name)]
    for name in names:
        signal.signal(name, stop)


def main(arguments):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("action", choices=("key-new", "key-replace", "key-check", "key-restore", "key-show", "sign"))
    parser.add_argument("--home", default=str(Path.home() / ".tabularr-release-signing"))
    parser.add_argument("--backup")
    parser.add_argument("--stolen", action="store_true")
    parser.add_argument("--release")
    parser.add_argument("--current")
    parser.add_argument("--keys")
    parser.add_argument("--image-digest", default="")
    options = parser.parse_args(arguments)
    needed = {"key-show": (), "sign": ("release", "current", "keys")}.get(options.action, ("backup",))
    for name in needed:
        if not getattr(options, name):
            raise Refusal("%s needs --%s" % (options.action, name))
    if os.name == "nt":
        raise Refusal("run signing.ps1, which starts this inside WSL")
    sys.dont_write_bytecode = True
    os.umask(0o077)
    if options.action != "key-show" and not test_name() and not sys.stdin.isatty():
        raise Refusal("run this in a terminal, because it asks for a passphrase")
    stop_on_signals()
    # The spare's secret never reaches this PC's disk, because the temporary folder is in memory.
    with tempfile.TemporaryDirectory(prefix="release-signing-", dir="/dev/shm" if os.path.isdir("/dev/shm") else None) as own:
        tempfile.tempdir = own
        named = {"sign": (options.home, options.release), "key-show": (), "key-check": (options.backup,)}.get(options.action, (options.home, options.backup))
        confine([own, *named])
        run(options)


def run(options):
    if options.action == "key-new":
        key_new(options.home, options.backup)
    elif options.action == "key-replace":
        key_replace(options.home, options.backup, options.stolen)
    elif options.action == "key-check":
        key_check(options.backup)
    elif options.action == "key-restore":
        key_restore(options.home, options.backup)
    elif options.action == "key-show":
        key_show(options.home)
    else:
        sign(options.home, options.release, options.current, options.keys, options.image_digest)


if __name__ == "__main__":
    try:
        main(sys.argv[1:])
    except Refusal as refusal:
        print("[key] stopped: %s" % refusal, file=sys.stderr)
        sys.exit(1)
    except OSError as error:
        print("[key] stopped: %s. Run the same step again once that is solved" % error, file=sys.stderr)
        sys.exit(1)
