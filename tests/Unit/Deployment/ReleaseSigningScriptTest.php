<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The script that makes the release keys and signs with them, with a stand-in for ssh-keygen.
 *
 * The stand-in keeps a key as its passphrase and its public half, so what the script makes,
 * refuses, and keeps is plain Python. The real program runs in the build distribution, and
 * UpdateSigningKeysTest reads a signature it made.
 */
final class ReleaseSigningScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string STAND_IN = <<<'PY'
        import base64, datetime, hashlib, importlib.util, json, os, pathlib, sys
        spec = importlib.util.spec_from_file_location("signing", sys.argv[1])
        signing = importlib.util.module_from_spec(spec)
        sys.dont_write_bytecode = True
        spec.loader.exec_module(signing)
        Path = pathlib.Path

        # Every case runs in a folder of its own, and the script's own guard keeps it there.
        import tempfile
        os.makedirs("tmp")
        tempfile.tempdir = os.path.abspath("tmp")
        signing.confine([os.getcwd()])

        class Done:
            def __init__(self, code=0, out=b""):
                self.returncode, self.stdout, self.stderr = code, out, b""

        made = []
        def field(value):
            return len(value).to_bytes(4, "big") + value
        def ssh_keygen(arguments, passphrase="", stdin=None):
            arguments = [str(argument) for argument in arguments]
            after = lambda name: arguments[arguments.index(name) + 1]
            if "-t" in arguments:
                blob = field(b"ssh-ed25519") + field(hashlib.sha256(b"key %d" % len(made)).digest())
                made.append(blob)
                public = "ssh-ed25519 " + base64.b64encode(blob).decode() + " " + after("-C")
                Path(after("-f")).write_text(passphrase + "\n" + public, newline="\n")
                Path(after("-f") + ".pub").write_text(public + "\n", newline="\n")
                return Done()
            if "-y" in arguments:
                locked, public = Path(after("-f")).read_text().split("\n", 1)
                given = after("-P") if "-P" in arguments else passphrase
                return Done(0, public.encode()) if given == locked else Done(1)
            if "sign" in arguments:
                locked, public = Path(after("-f")).read_text().split("\n", 1)
                if passphrase != locked:
                    return Done(1)
                blob = base64.b64decode(public.split()[1])
                body = base64.b64encode(b"SSHSIG\0\0\0\1" + field(blob) + after("-n").encode() + Path(arguments[-1]).read_bytes()).decode()
                Path(arguments[-1] + ".sig").write_text("-----BEGIN SSH SIGNATURE-----\n" + body + "\n-----END SSH SIGNATURE-----\n", newline="\n")
                return Done()
            return Done()

        signing.ssh_keygen_real = signing.ssh_keygen
        signing.ssh_keygen = ssh_keygen
        clock = datetime.datetime(2026, 12, 1, 10, 0, 0, tzinfo=datetime.timezone.utc)
        signing.now = lambda: clock
        signing.network_times = lambda: [clock]
        answers = {"ACTIVE": "the first passphrase", "SPARE": "the second passphrase", "NEW": "the third passphrase"}
        signing.ask_passphrase = lambda question, testing: answers[question.split()[0].upper()]
        os.environ["TABULARR_TEST_KEY_NAME"] = "throwaway"
        os.makedirs("stick", exist_ok=True)

        def refused(call, *arguments):
            try:
                call(*arguments)
            except signing.Refusal as refusal:
                return str(refusal)
            return "accepted"
        def secrets(folder):
            return sorted(path.name for path in Path(folder).iterdir() if path.suffix == "" and path.is_file())
        def state():
            return signing.load_state("home")
        def release(name="release", channels=None, issued=""):
            folder = Path(name)
            (folder / "sign").mkdir(parents=True)
            (folder / "sign" / "updates-payload.json").write_text(json.dumps({"schema": 1, "issued": issued, "channels": channels or {}}))
            return folder
        def upload(folder, where="upload", **changes):
            file = {"url": "https://h/v0.2.0-beta/a.deb", "sha256": hashlib.sha256(b"deb").hexdigest(), "size": 3, **changes}
            (folder / "sign" / "updates-payload.json").write_text(json.dumps({"schema": 1, "issued": "", "channels": {"beta": {"version": "0.2.0.1-beta", "files": {"deb": file}}}}))
            (folder / where).mkdir()
            (folder / where / "a.deb").write_bytes(b"deb")
            (folder / where / "SHA256SUMS").write_bytes((hashlib.sha256(b"deb").hexdigest() + "  a.deb\n").encode())
            (folder / "sign" / "image.json").write_text(json.dumps({"image": "ghcr.io/t/t", "release": "0.2.0-beta", "version": "0.2.0.1-beta"}))
            return folder
        def served(issued, signatures):
            Path("current.json").write_text(json.dumps({"payload": base64.b64encode(json.dumps({"issued": issued}).encode()).decode(), "signatures": signatures}))
        def signature_of(number):
            return base64.b64encode(b"SSHSIG\0\0\0\1" + field(made[number - 1])).decode()
        def sign(folder, digest="", keys="home/public/release-signing-keys.txt"):
            return refused(signing.sign, "home", str(folder), "current.json", keys, digest)
        DIGEST = "sha256:" + "a" * 64
        served("", [])

        PY;

    private static ?string $interpreter = null;

    public function testANewPairKeepsTheSpareInTheBackupAlone(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            lines = Path("home/public/release-signing-keys.txt").read_text().splitlines()
            signers = Path("home/public/release-keys.txt").read_text().splitlines()
            answer = {
                "home": secrets("home/keys"), "backup": secrets("stick/tabularr-release-key"),
                "keys": [line for line in lines if not line.startswith("#")] == [Path("home/keys/%d.pub" % n).read_text().strip() for n in (1, 2)],
                "signers": [line.split(" ssh-ed25519")[0] for line in signers if not line.startswith("#")],
                "again": refused(signing.key_new, "home", "stick"),
                "elsewhere": refused(signing.key_new, "other-home", "stick"),
                "check": refused(signing.key_check, "stick"),
            }
            PY);

        self::assertSame(['1'], $answer['home']);
        self::assertSame(['1', '2'], $answer['backup']);
        self::assertTrue($answer['keys'], 'The app would trust other keys, or in another order.');
        self::assertSame(array_fill(0, 2, 'releases@tabularr.com namespaces="tabularr-release"'), $answer['signers']);
        self::assertStringContainsString('there is already a key', self::text($answer, 'again'));
        self::assertStringContainsString('already holds a backup', self::text($answer, 'elsewhere'));
        self::assertSame('accepted', $answer['check']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function newKeyRefusals(): iterable
    {
        yield 'one passphrase for both' => ['answers["SPARE"] = answers["ACTIVE"]', 'the two must differ'];
        yield 'a short passphrase' => ['answers["ACTIVE"] = "short"', 'fewer than 12 characters'];
        yield 'the root of a drive' => ['where = "/mnt/e"', 'is the root of a drive'];
        yield 'the root of this drive' => ['where = os.path.abspath(os.sep)', 'is the root of a drive'];
        yield 'a backup inside a repository' => ['os.makedirs("stick/.git")', 'is inside a repository'];
        yield 'a drive that is not there' => ['where = "/mnt/q/x"; signing.Path = lambda p, real=signing.Path: real(p); signing.os.path.ismount = lambda p: False; Path.resolve = lambda self: self; signing.re.match = lambda pattern, text, real=signing.re.match: real(pattern, text.replace(os.sep, "/"))', 'there is no drive at /mnt/q'];
        yield 'a folder whose own folder is not there' => ['where = "stick/a/b"', 'there is no folder'];
        yield 'a backup inside the home' => ['where = "home/backup"', "inside the key's own home"];
        yield 'a home inside a repository' => ['os.makedirs("home/.git")', 'is inside a repository'];
        yield 'a key that stayed unlocked' => ['real = signing.ssh_keygen; signing.ssh_keygen = lambda a, p="", s=None: real(a, "" if "-t" in a else p, s)', 'has no passphrase'];
        yield 'a backup that does not open' => ['real = signing.copy_key; signing.copy_key = lambda a, b: (real(a, b), b.write_text("broken\n")) if "tabularr-release-key" in str(a) else real(a, b)', 'does not open'];
        yield 'a backup that lost a file' => ['signing.flush = lambda: [path.unlink() for path in Path("stick").rglob("2")]', 'lacks 2'];
    }

    /** Nothing is made that could not be used, and nothing is kept on this computer before its backup opened. */
    #[DataProvider('newKeyRefusals')]
    public function testAPairIsRefused(string $change, string $reason): void
    {
        $answer = $this->python('where = "stick"' . "\n" . $change . "\n" . <<<'PY'
            answer = [refused(signing.key_new, "home", where), os.path.exists("home/state.json")]
            PY);

        self::assertStringContainsString($reason, self::text($answer, 0));
        self::assertFalse($answer[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function escapes(): iterable
    {
        yield 'the root of this drive' => ['os.path.join(os.path.abspath(os.sep), "tabularr-escape")'];
        yield 'a folder WSL mounts drives in' => ['"/mnt/e"'];
        yield 'the folder above' => ['os.path.join("..", "tabularr-escape-" + os.path.basename(os.getcwd()))'];
        yield 'the folder for temporary files' => ['os.path.join(os.environ["OUTSIDE"], "tabularr-escape-" + os.path.basename(os.getcwd()))'];
    }

    /**
     * With every check of the backup off, the guard below them still lets nothing out, for a
     * backup, a home, or a release.
     */
    #[DataProvider('escapes')]
    public function testNothingIsWrittenOutsideEvenWhenEveryCheckIsOff(string $where): void
    {
        $answer = $this->python("where = {$where}\n" . <<<'PY'
            before = os.path.exists(where)
            signing.refuse_bad_backup = lambda *a: None
            signing.inside_repository = lambda *a: False
            backup = refused(signing.key_new, "home", where)
            home = refused(signing.key_new, where, "stick")
            signing.key_new("home2", "stick2") if os.mkdir("stick2") is None else None
            def attempt(call):
                try:
                    call()
                except signing.Refusal as refusal:
                    return str(refusal)
                except FileNotFoundError:
                    return "not there"
                return "written"
            answer = [backup, home, attempt(lambda: Path(where).mkdir()), attempt(lambda: open(where, "w")), attempt(lambda: os.open(where, os.O_WRONLY | os.O_CREAT)),
                attempt(lambda: os.rename("stick2", where)), attempt(lambda: signing.ssh_keygen_real(["-q", "-t", "ed25519", "-f", where])),
                before, os.path.exists(where)]
            PY);

        foreach (range(0, 5) as $attempt) {
            self::assertStringContainsString('is outside the folders this step may write to', self::text($answer, $attempt));
        }
        self::assertStringContainsString('outside the folders', self::text($answer, 6));
        self::assertSame([false, false], array_slice($answer, 7));
    }

    /** A backup, a home, or a release that is a link is refused, because its name is not where it leads. */
    public function testALinkIsNamedByWhereItLeads(): void
    {
        $answer = $this->python(<<<'PY'
            signing.os.path.islink = lambda path: str(path).endswith("linked")
            answer = [refused(signing.key_new, "home", "linked"), refused(signing.key_new, "linked", "stick"), refused(signing.key_check, "linked"),
                refused(signing.sign, "home", "linked", "current.json", "x", ""), os.path.exists("linked")]
            PY);

        foreach (range(0, 3) as $step) {
            self::assertStringContainsString('is a link. Name the folder it leads to', self::text($answer, $step));
        }
        self::assertFalse($answer[4]);
    }

    /** A link inside the backup that leads out of it is no way out. */
    public function testALinkInsideTheBackupLeadsNowhere(): void
    {
        $outside = $this->createTemporaryDirectory('outside');
        $answer = $this->python(<<<'PY'
            try:
                os.symlink(os.environ["OUTSIDE"], "stick/tabularr-release-key.new", target_is_directory=True)
                answer = ["linked"]
            except signing.Refusal:
                answer = ["refused"]
            except OSError:
                answer = ["refused"]
            PY);

        // Making the link is refused too, because its other end lies outside.
        self::assertSame(['refused'], $answer);
        self::assertSame([], array_diff((array) scandir($outside), ['.', '..']));
    }

    /** It runs no program but ssh-keygen, and on Windows nothing but its launcher starts it. */
    public function testItRunsNothingElse(): void
    {
        $answer = $this->python(<<<'PY'
            import subprocess
            def attempt(command):
                try:
                    subprocess.run(command)
                except signing.Refusal as refusal:
                    return str(refusal)
                return "ran"
            answer = [attempt([sys.executable, "--version"]), refused(signing.main, ["key-show", "--home", "home"]) if os.name == "nt" else "run signing.ps1", os.path.exists("home")]
            PY);

        self::assertStringContainsString('is not a program this step runs', self::text($answer, 0));
        self::assertStringContainsString('run signing.ps1', self::text($answer, 1));
        self::assertFalse($answer[2]);
    }

    public function testATestKeyNeverCarriesTheRealName(): void
    {
        $answer = $this->python('os.environ["TABULARR_TEST_KEY_NAME"] = "x <releases@tabularr.com>"' . "\n" . 'answer = refused(signing.key_new, "home", "stick")');

        self::assertStringContainsString("must not carry the real key's name", self::text($answer, 0));
    }

    public function testAReplacedKeyStillSignsAndAStolenOneIsGone(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            signing.key_replace("home", "stick", False)
            first = [state()["sign"], state()["spare"], secrets("home/keys"), secrets("stick/tabularr-release-key"), Path("home/public/release-signing-keys.txt").read_text()]
            answers["SPARE"], answers["NEW"] = "the third passphrase", "the fourth passphrase"
            answers["ACTIVE"] = "the second passphrase"
            signing.key_replace("home", "stick", True)
            public = [Path("home/keys/%d.pub" % n).read_text().strip() for n in (3, 4)]
            everybody = Path("home/public/release-keys.txt").read_text()
            answer = {
                "first": first[:4],
                "after": [state()["sign"], state()["spare"], state()["retired"], secrets("home/keys"), secrets("stick/tabularr-release-key")],
                "trusted": [line for line in Path("home/public/release-signing-keys.txt").read_text().splitlines() if not line.startswith("#")] == public,
                "listed": [base64.b64encode(blob).decode() in everybody for blob in made],
                "check": refused(signing.key_check, "stick"),
            }
            PY);

        self::assertSame([[1, 2], 3, ['1', '2'], ['1', '2', '3']], $answer['first']);
        self::assertSame([[3], 4, [], ['3'], ['3', '4']], $answer['after']);
        self::assertTrue($answer['trusted']);
        self::assertSame([false, false, true, true], $answer['listed'], 'A theft takes every key that signed on this computer.');
    }

    /** A key a planned replacement ended still checks the downloads it signed. */
    public function testAnEndedKeyStillChecksOlderDownloads(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            signing.key_replace("home", "stick", False)
            answers.update(ACTIVE="the second passphrase", SPARE="the third passphrase", NEW="the fourth passphrase")
            signing.key_replace("home", "stick", False)
            everybody = Path("home/public/release-keys.txt").read_text()
            answer = [state()["sign"], state()["retired"], secrets("home/keys"), [base64.b64encode(blob).decode() in everybody for blob in made]]
            PY);

        self::assertSame([[2, 3], [1], ['2', '3'], [true, true, true, true]], $answer);
    }

    /** @return iterable<string, array{string, string}> */
    public static function stops(): iterable
    {
        foreach (['False', 'True'] as $stolen) {
            yield "before the home changed, stolen {$stolen}" => ['real = signing.close_step; signing.close_step = lambda *a: (_ for _ in ()).throw(OSError("full"))', $stolen];
            yield "inside the home, stolen {$stolen}" => ['real = signing.read_public; signing.read_public = lambda *a: (_ for _ in ()).throw(OSError("full"))', $stolen];
        }
    }

    /** A replacement that stops after its backup is finished by the next run, and makes no second key. */
    #[DataProvider('stops')]
    public function testAStoppedReplacementIsFinishedByTheNextRun(string $stop, string $stolen): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            keep = {"close_step": signing.close_step, "read_public": signing.read_public}
            PY . "\n" . $stop . "\n" . <<<PY
            try:
                signing.key_replace("home", "stick", {$stolen})
            except OSError:
                pass
            for name, function in keep.items():
                setattr(signing, name, function)
            between = [state()["sign"], refused(signing.key_show, "home")]
            answers.update(ACTIVE=answers["SPARE"], SPARE=answers["NEW"])
            signing.known_passphrase = lambda question, key: {"1": "the first passphrase", "2": "the second passphrase", "3": "the third passphrase"}[Path(key).name]
            answer = [between, refused(signing.key_replace, "home", "stick", {$stolen}), state()["sign"], state()["spare"], len(made), secrets("stick/tabularr-release-key")]
            PY);

        $signs = $stolen === 'True' ? [2] : [1, 2];
        self::assertSame([[[1], 'accepted'], 'accepted', $signs, 3, 3, $stolen === 'True' ? ['2', '3'] : ['1', '2', '3']], $answer);
    }

    /** The state moves last, so a stop anywhere before it ends in the same replacement and spends no second key. */
    #[DataProvider('stolenOrNot')]
    public function testAStopBeforeTheStateMovesSpendsNoSecondKey(string $stolen): void
    {
        $answer = $this->python(<<<PY
            signing.key_new("home", "stick")
            real = signing.write_text
            def write_text(path, text):
                if str(path) == os.path.join("home", "state.json"):
                    raise OSError("full")
                real(path, text)
            signing.write_text = write_text
            try:
                signing.key_replace("home", "stick", {$stolen})
            except OSError:
                pass
            signing.write_text = real
            between = state()["generation"]
            signing.known_passphrase = lambda question, key: {"1": "the first passphrase", "2": "the second passphrase", "3": "the third passphrase"}[Path(key).name]
            answer = [between, refused(signing.key_replace, "home", "stick", {$stolen}), state()["generation"], len(made), secrets("home/keys")]
            PY);

        self::assertSame([1, 'accepted', 2, 3, $stolen === 'True' ? ['2'] : ['1', '2']], $answer);
    }

    /** @return iterable<string, array{string}> */
    public static function stolenOrNot(): iterable
    {
        yield 'planned' => ['False'];
        yield 'stolen' => ['True'];
    }

    /** A stick that was in a Mac holds a `._1.pub` beside the keys, which is no key. */
    public function testAFileBesideTheKeysOfABackupIsNoKey(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            Path("stick/tabularr-release-key/._1.pub").write_bytes(b"\x00\x05\x16\x07\xff")
            Path("stick/tabularr-release-key/9.pub").write_text("another file")
            answer = [refused(signing.key_restore, "other", "stick"), refused(signing.key_replace, "home", "stick", False), state()["generation"],
                sorted(path.name for path in Path("home/keys").iterdir()), sorted(path.name for path in Path("other/keys").iterdir()),
                sorted(path.name for path in Path("stick/tabularr-release-key").iterdir())]
            PY);

        self::assertSame(['accepted', 'accepted', 2], array_slice($answer, 0, 3));
        self::assertSame([['1', '1.pub', '2', '2.pub', '3.pub'], ['1', '1.pub', '2.pub']], array_slice($answer, 3, 2));
        self::assertSame(['1', '1.pub', '2', '2.pub', '3', '3.pub', 'READ-ME.txt', 'state.json'], $answer[5]);
    }

    /** @return iterable<string, array{string}> */
    public static function linksInABackup(): iterable
    {
        yield 'a public half' => ['2.pub'];
        yield 'a secret half' => ['2'];
        yield 'the state' => ['state.json'];
        yield 'the folder' => ['tabularr-release-key'];
        yield 'a folder above it' => ['above'];
    }

    /** What a link leads to is never copied to the stick or to the home. */
    #[DataProvider('linksInABackup')]
    public function testALinkInABackupIsNotRead(string $name): void
    {
        $answer = $this->python("name = '{$name}'\n" . <<<'PY'
            os.makedirs("above/stick")
            signing.key_new("home", "above/stick")
            signing.os.path.islink = lambda path: "above" in str(path) and os.path.basename(str(path)) == name
            before = sorted(path.name for path in Path("above/stick").rglob("*"))
            answer = [refused(signing.key_replace, "home", "above/stick", False), state()["generation"], before == sorted(path.name for path in Path("above/stick").rglob("*")), refused(signing.key_check, "above/stick")]
            PY);

        self::assertStringContainsString('is a link. Name the folder it leads to', self::text($answer, 0));
        self::assertSame([1, true], array_slice($answer, 1, 2));
        self::assertStringContainsString('is a link. Name the folder it leads to', self::text($answer, 3));
    }

    /** @return iterable<string, array{string, string}> */
    public static function homesWithAKeyNobodyMade(): iterable
    {
        yield 'a new pair over a home that lost its state' => ['os.remove("home/state.json"); call = lambda: signing.key_new("home", "other-stick")', '1'];
        yield 'a restore over another key' => ['os.remove("home/state.json"); signing.key_new("other", "other-stick"); call = lambda: signing.key_restore("home", "other-stick")', '1'];
        yield 'a replacement beside a key of the maintainer' => ['Path("home/keys/77").write_text("mine"); call = lambda: signing.key_replace("home", "stick", False)', '77'];
        yield 'a replacement whose next key has a name that is taken' => ['Path("home/keys/2").write_text("mine"); call = lambda: signing.key_replace("home", "stick", False)', '2'];
    }

    /** A key a step did not put there may be the only one, so it is neither written over nor removed. */
    #[DataProvider('homesWithAKeyNobodyMade')]
    public function testAKeyTheScriptDidNotMakeStays(string $change, string $file): void
    {
        $answer = $this->python("file = 'home/keys/{$file}'\n" . <<<'PY'
            signing.key_new("home", "stick")
            os.makedirs("other-stick")
            PY . "\n" . $change . "\n" . <<<'PY'
            before = [Path(file).read_text(), len(made)]
            answer = [refused(call), [Path(file).read_text(), len(made)] == before]
            PY);

        self::assertStringContainsString('it may be a key no backup has', self::text($answer, 0));
        self::assertTrue($answer[1]);
    }

    /** A restore that stopped part way is run again over what it copied. */
    public function testAStoppedRestoreIsRunAgain(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            real = signing.public_files
            signing.public_files = lambda *a: (_ for _ in ()).throw(OSError("full"))
            try:
                signing.key_restore("second", "stick")
            except OSError:
                pass
            signing.public_files = real
            Path("second/keys/1.part").write_text("half")
            answer = [secrets("second/keys"), refused(signing.key_restore, "second", "stick"), sorted(path.name for path in Path("second/keys").iterdir())]
            PY);

        self::assertSame([['1'], 'accepted', ['1', '1.pub', '2.pub']], $answer);
    }

    public function testAStateNoStepWroteIsRefused(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            said = []
            for text in ('{"sign": ["../../x"]}', '[1]', '', '{"sign": 1}', '{"spare": true}'):
                Path("stick/tabularr-release-key/state.json").write_text(text)
                said.append(refused(signing.key_replace, "home", "stick", False))
            answer = said
            PY);

        foreach (range(0, 4) as $text) {
            self::assertStringContainsString('is not one this script wrote', self::text($answer, $text));
        }
    }

    /** A closed terminal ends the run as an error does, so no secret half stays in the temporary folder. */
    public function testASignalTakesTheTemporaryFolderWithIt(): void
    {
        $answer = $this->python(<<<'PY'
            import signal
            signing.stop_on_signals()
            own, said = "", ""
            try:
                with tempfile.TemporaryDirectory() as own:
                    Path(own, "2").write_text("secret")
                    signal.raise_signal(signal.SIGTERM)
            except SystemExit as stopped:
                said = str(stopped)
            answer = [said, own != "" and not os.path.exists(own)]
            PY);

        self::assertSame(['[key] stopped. Run the same step again', true], $answer);
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/release-signing/signing.py');
        self::assertStringContainsString('"SIGHUP", "SIGINT", "SIGTERM"', $script);
        self::assertLessThan((int) strpos($script, 'prefix="release-signing-"'), (int) strpos($script, "\n    stop_on_signals()\n"));
    }

    /** A backup that is mid-way is put back, and key-new never takes its place. */
    public function testAHalfWrittenBackupIsPutBackAndNeverWrittenOver(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            Path("stick/tabularr-release-key").rename("stick/tabularr-release-key.old")
            os.makedirs("stick/tabularr-release-key.new")
            new = refused(signing.key_new, "other", "stick")
            check = refused(signing.key_check, "stick")
            answer = [new, check, sorted(path.name.split("-2")[0] for path in Path("stick").iterdir()), secrets("stick/tabularr-release-key")]
            PY);

        self::assertStringContainsString('already holds a backup, or part of one', self::text($answer, 0));
        self::assertSame(['accepted', ['tabularr-release-key', 'tabularr-release-key.unfinished'], ['1', '2']], array_slice($answer, 1));
    }

    /** Two homes number their keys alike, so a backup of another home is told apart by its keys. */
    public function testAnotherHomesBackupIsRefused(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            signing.key_new("other", "other-stick")
            before = Path("home/keys/1").read_text()
            answer = [refused(signing.key_replace, "home", "other-stick", False), Path("home/keys/1").read_text() == before]
            PY);

        self::assertStringContainsString('It is the backup of another home', self::text($answer, 0));
        self::assertTrue($answer[1]);
    }

    /** The real key never takes its passphrase from the environment. */
    public function testTheRealKeyIsNoThrowawayOneWhateverTheEnvironmentSays(): void
    {
        $answer = $this->python(<<<'PY'
            answer = [signing.is_throwaway("ssh-ed25519 AAAA releases@tabularr.com\n"), signing.is_throwaway("ssh-ed25519 AAAA throwaway\n"), signing.is_throwaway("ssh-ed25519 AAAA x releases@tabularr.com\n")]
            PY);

        self::assertSame([false, true, true], $answer);
    }

    public function testAReplacementTakesTheNewestBackupOnly(): void
    {
        $answer = $this->python(<<<'PY'
            import shutil
            signing.key_new("home", "stick")
            shutil.copytree("stick", "older")
            signing.key_replace("home", "stick", False)
            answer = [refused(signing.key_replace, "home", "older", False), refused(signing.key_replace, "home", "nowhere", False)]
            PY);

        self::assertStringContainsString('the backup is of step 1 and this computer is at step 2', self::text($answer, 0));
        self::assertStringContainsString('holds no backup', self::text($answer, 1));
    }

    public function testALostComputerIsRestoredFromTheBackup(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            public = Path("home/public/release-signing-keys.txt").read_text()
            signing.key_restore("second", "stick")
            answer = [Path("second/public/release-signing-keys.txt").read_text() == public, secrets("second/keys"), refused(signing.key_restore, "second", "stick")]
            PY);

        self::assertSame([true, ['1']], array_slice($answer, 0, 2));
        self::assertStringContainsString('already holds a key', self::text($answer, 2));
    }

    public function testASignedReleaseHoldsTheListTheSumsAndTheImage(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            folder = upload(release())
            said = sign(folder, DIGEST)
            feed = json.loads((folder / "site/public/updates.json").read_text())
            answer = {
                "said": said,
                "payload": json.loads(base64.b64decode(feed["payload"])),
                "signers": [signing.signer_of(signature) for signature in feed["signatures"]],
                "expected": signing.fingerprint(Path("home/keys/1.pub").read_text()),
                "image": (folder / "upload/IMAGE-DIGEST").read_text(),
                "files": sorted(path.name for path in (folder / "upload").iterdir()),
                "issued": list(state()["issued"].values()),
            }
            PY);

        self::assertSame('accepted', $answer['said']);
        self::assertSame(['schema' => 1, 'issued' => '2026-12-01T10:00:00Z', 'channels' => ['beta' => ['version' => '0.2.0.1-beta', 'files' => ['deb' => ['url' => 'https://h/v0.2.0-beta/a.deb', 'sha256' => hash('sha256', 'deb'), 'size' => 3]]]]], $answer['payload']);
        self::assertSame([$answer['expected']], $answer['signers']);
        self::assertSame("image ghcr.io/t/t\nrelease 0.2.0-beta\nversion 0.2.0.1-beta\ndigest sha256:" . str_repeat('a', 64) . "\n", $answer['image']);
        self::assertSame(['IMAGE-DIGEST', 'IMAGE-DIGEST.sig', 'SHA256SUMS', 'SHA256SUMS.sig', 'a.deb'], $answer['files']);
        self::assertSame(['2026-12-01T10:00:00Z'], $answer['issued']);
    }

    /** Both keys sign the list while one is replaced, and a withdrawal signs no download. */
    public function testAWithdrawalDuringAReplacementIsSignedByBothKeys(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            signing.key_replace("home", "stick", False)
            real = signing.known_passphrase
            signing.known_passphrase = lambda question, key: answers["ACTIVE" if "key 1" in question else "SPARE"]
            folder = release()
            said = sign(folder)
            feed = json.loads((folder / "site/public/updates.json").read_text())
            answer = [said, [signing.signer_of(signature) for signature in feed["signatures"]] == [signing.fingerprint(Path("home/keys/%d.pub" % n).read_text()) for n in (1, 2)], (folder / "upload").exists()]
            PY);

        self::assertSame(['accepted', true, false], $answer);
    }

    /** @return iterable<string, array{string, string}> */
    public static function signingRefusals(): iterable
    {
        yield 'no key' => ['signing.load_state = lambda folder: signing.empty_state()', 'there is no key'];
        yield 'another key list in the repository' => ['Path("home/public/release-signing-keys.txt").write_text("# other\n")', 'is not the key list of this home'];
        yield 'a folder nobody prepared' => ['folder = Path("empty"); folder.mkdir()', 'is not a folder tools/prepare-release.php wrote'];
        yield 'a list that was signed before' => ['folder = release("again", issued="2026-01-01T00:00:00Z")', 'is not one tools/prepare-release.php wrote'];
        yield 'no network time' => ['signing.network_times = lambda: []', 'no network time could be read'];
        yield 'a clock ahead' => ['signing.network_times = lambda: [clock - datetime.timedelta(minutes=3)]', "this PC's clock reads"];
        yield 'a clock behind one host' => ['signing.network_times = lambda: [clock, clock + datetime.timedelta(days=1)]', "this PC's clock reads"];
        yield 'the time of the last list' => ['sign(release("first"))', 'the last list this key signed says 2026-12-01T10:00:00Z'];
        yield 'a time before the served list' => ['served("2026-12-02T00:00:00Z", [signature_of(1)])', 'the feed the website serves now says 2026-12-02T00:00:00Z'];
        yield 'a served feed nobody can read' => ['Path("current.json").write_text("<<<<<<< HEAD")', 'cannot be read'];
        yield 'an upload with no digest' => ['upload(folder)', 'takes the digest the registry shows'];
        yield 'a digest with no upload' => ['digest = DIGEST', 'takes no --image-digest'];
        yield 'a digest that is none' => ['upload(folder); digest = "sha256:abc"', 'takes the digest the registry shows'];
        yield 'a changed file' => ['upload(folder); digest = DIGEST; (folder / "upload/a.deb").write_bytes(b"other")', 'is not the file SHA256SUMS lists'];
        yield 'a file the sums do not list' => ['upload(folder); digest = DIGEST; (folder / "upload/b.rpm").write_bytes(b"x")', 'disagree about b.rpm'];
        yield 'the real key and a dry run' => ['upload(folder, "DRY-RUN-do-not-upload"); digest = DIGEST; signing.is_throwaway = lambda line: False', 'the real key signs no dry run'];
        yield 'a list of another hash' => ['upload(folder, sha256="0" * 64); digest = DIGEST', 'names another a.deb than the upload folder holds'];
        yield 'a list of another size' => ['upload(folder, size=4); digest = DIGEST', 'names another a.deb than the upload folder holds'];
        yield 'a list of a file nobody uploads' => ['upload(folder, url="https://h/v0.2.0-beta/b.deb"); digest = DIGEST', 'names another b.deb than the upload folder holds'];
        yield 'a list that points at another release' => ['upload(folder, url="https://h/v0.1.0-beta/a.deb"); digest = DIGEST', 'which is not release 0.2.0-beta'];
        yield 'a list of another version' => ['upload(folder); digest = DIGEST; (folder / "sign/image.json").write_text(json.dumps({"image": "i", "release": "0.2.0-beta", "version": "0.2.0.2-beta"}))', 'the list to sign offers no 0.2.0.2-beta'];
        yield 'the wrong passphrase' => ['answers["ACTIVE"] = "another passphrase"', 'the key was not opened'];
    }

    #[DataProvider('signingRefusals')]
    public function testASignatureIsRefused(string $change, string $reason): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            folder, digest = release(), ""
            PY . "\n" . $change . "\n" . <<<'PY'
            answer = [sign(folder, digest), (folder / "site/public/updates.json").exists()]
            PY);

        self::assertStringContainsString($reason, self::text($answer, 0));
        self::assertFalse($answer[1], 'A refused step left a list to publish.');
    }

    /** A list another key signed, such as a stolen one with a date far ahead, sets no limit. */
    public function testAnotherKeysFarDateDoesNotBlockTheNextKey(): void
    {
        $answer = $this->python(<<<'PY'
            signing.key_new("home", "stick")
            sign(release("first"))
            signing.key_replace("home", "stick", True)
            answers["ACTIVE"] = answers["SPARE"]
            served("2099-01-01T00:00:00Z", [signature_of(1)])
            answer = sign(release("second"))
            PY);

        self::assertSame(['accepted'], $answer);
    }

    public function testTheLauncherComparesWhatWindowsReadsFromTheStick(): void
    {
        $launcher = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/release-signing/signing.ps1');

        self::assertStringContainsString('(Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ne $hash) {', $launcher);
        self::assertStringContainsString('$Backup = Resolve-GivenPath $Backup', $launcher);
    }

    /** @return array<array-key, mixed> What the code put in `answer`, a list or a map. */
    private function python(string $code): array
    {
        $python = self::$interpreter ??= (new ExecutableFinder()->find('python3') ?? new ExecutableFinder()->find('python') ?? '');
        if ($python === '') {
            self::markTestSkipped('No Python on this host.');
        }
        $process = new Process(
            [$python, '-c', self::STAND_IN . $code . "\nprint('ANSWER' + json.dumps(answer))", dirname(__DIR__, 3) . '/deploy/release-signing/signing.py'],
            $this->createTemporaryDirectory('release-signing'),
            ['PYTHONDONTWRITEBYTECODE' => '1', 'OUTSIDE' => sys_get_temp_dir()],
        );
        $process->setTimeout(300);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $position = strrpos($process->getOutput(), 'ANSWER');
        self::assertIsInt($position);

        $answer = json_decode(substr($process->getOutput(), $position + 6), true, flags: JSON_THROW_ON_ERROR);

        return is_array($answer) ? $answer : [$answer];
    }

    /** @param array<array-key, mixed> $answer */
    private static function text(array $answer, int|string $key): string
    {
        self::assertIsString($answer[$key] ?? null);

        return $answer[$key];
    }
}
