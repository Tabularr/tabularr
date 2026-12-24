<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\ReadsFolders;

/**
 * The rules of the package repository's builder that need no package tool.
 *
 * Building a repository takes dpkg, rpm, createrepo_c, and a signing key, and the lab runs that.
 * What it offers, what it refuses, and the order it uploads are plain Python, so they run here.
 */
#[ReadsFolders('deploy/repository')]
final class PackageRepositoryBuilderTest extends TestCase
{
    /** Two published versions with one file each, and the helpers the cases share. */
    private const string PUBLISHED = <<<'PY'
        def entry(identity="one", **more):
            return {"published": "x", "files": {"deb/amd64": {"path": "p", "identity": identity}, "rpm/x86_64": {"path": "q", "identity": identity}}, **more}
        def both(identity="one"):
            return [("deb", "amd64", identity), ("rpm", "x86_64", identity)]
        state = {"schema": 1, "versions": {"0.1.0.10~beta": entry(), "0.1.0.11~beta": entry()}, "indexes": [], "recipe": ""}
        def refused(call, *arguments):
            try:
                call(*arguments)
            except repository.Refusal as refusal:
                return str(refusal)
            return "accepted"

        PY;

    private static ?string $interpreter = null;

    public function testVersionsSortAsDpkgAndRpmSortThem(): void
    {
        $ordered = ['0.1.0.9~beta', '0.1.0.10~beta', '0.1.0.10', '0.1.0.11~alpha', '0.1.0.11~beta', '0.1.0.11~beta2', '0.1.0.11', '0.2.0~rc1', '0.2.0', '1.0'];

        self::assertSame(
            array_reverse($ordered),
            $this->python('answer = repository.newest_first(json.loads(sys.argv[2]))', [json_encode($ordered, JSON_THROW_ON_ERROR)]),
        );
        self::assertSame(0, $this->python('answer = repository.compare_versions("0.1.0.010", "0.1.0.10")'));
    }

    public function testTheNewestThreeVersionsAreOfferedAndAnOlderOneNeverComesBack(): void
    {
        $answer = $this->python(self::PUBLISHED . <<<'PY'
            for build in (12, 13):
                state["versions"][f"0.1.0.{build}~beta"] = entry()
            before = repository.current_versions(state)
            repository.drop_oldest(state)
            repository.withdraw(state, "0.1.0.13~beta")
            answer = [before, repository.current_versions(state), bool(state["versions"]["0.1.0.10~beta"].get("dropped"))]
            PY);

        self::assertSame([
            ['0.1.0.13~beta', '0.1.0.12~beta', '0.1.0.11~beta'],
            ['0.1.0.12~beta', '0.1.0.11~beta'],
            true,
        ], $answer, 'Withdrawing a version brought back one whose packages are gone.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'a published version with other bytes' => ['repository.admit, state, "0.1.0.11~beta", both("two")', 'is already published for deb/amd64 with other bytes'];
        yield 'a version older than one that is out' => ['repository.admit, state, "0.1.0.9~beta", both()', 'is older than 0.1.0.11~beta'];
        yield 'a version with no .rpm' => ['repository.admit, state, "0.1.0.12~beta", both()[:1]', 'has no .rpm for x86_64 among the given packages'];
        yield 'a version with no package' => ['repository.admit, state, "0.1.0.12~beta", []', 'found no .deb and no .rpm'];
        yield 'a .deb and an .rpm of two architectures' => ['repository.admit, state, "0.1.0.12~beta", [("deb", "amd64", "one"), ("rpm", "aarch64", "one")]', 'has no .rpm for x86_64'];
        yield 'a later architecture of a version nobody is offered' => ['repository.admit, {"versions": {"0.1.0.11~beta": entry(dropped="x")}}, "0.1.0.11~beta", both() + [("deb", "arm64", "one")]', 'is no longer among the 3 offered'];
        yield 'a withdrawn version' => ['repository.admit, {"versions": {"0.1.0.11~beta": entry(withdrawn="x")}}, "0.1.0.11~beta", both()', 'was withdrawn'];
        yield 'withdrawing a version nobody published' => ['repository.withdraw, state, "0.1.0.12~beta"', 'was never published'];
        yield 'withdrawing the only version' => ['repository.withdraw, {"versions": {"0.1.0.11~beta": entry()}}, "0.1.0.11~beta"', 'is the only version offered'];
    }

    #[DataProvider('refusals')]
    public function testTheBuilderRefuses(string $call, string $reason): void
    {
        $answer = $this->python(self::PUBLISHED . "answer = refused({$call})");

        self::assertIsString($answer);
        self::assertStringContainsString($reason, $answer);
    }

    public function testTheSameBytesAndALaterArchitectureAreAccepted(): void
    {
        $answer = $this->python(self::PUBLISHED . <<<'PY'
            answer = [
                repository.admit(state, "0.1.0.11~beta", both()),
                repository.admit(state, "0.1.0.11~beta", both() + [("deb", "arm64", "three")]),
                repository.admit(state, "0.1.0.12~beta", both()),
            ]
            PY);

        self::assertSame([[], [['deb', 'arm64']], [['deb', 'amd64'], ['rpm', 'x86_64']]], $answer);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function uploadStages(): iterable
    {
        yield 'a .deb' => ['apt/pool/main/t/tabularr/tabularr_1_amd64.deb', '1-packages'];
        yield 'an .rpm' => ['rpm/x86_64/packages/tabularr-1-1.x86_64.rpm', '1-packages'];
        yield 'the cache rules' => ['.htaccess', '1-packages'];
        yield 'an index under its hash' => ['apt/dists/stable/main/binary-amd64/by-hash/SHA256/ab', '2-indexes'];
        yield 'an index under its name' => ['apt/dists/stable/main/binary-amd64/Packages.gz', '2-indexes'];
        yield 'the rpm metadata' => ['rpm/x86_64/repodata/ab-primary.xml.gz', '2-indexes'];
        yield 'the public key' => ['tabularr.gpg', '2-indexes'];
        yield 'what names the apt indexes' => ['apt/dists/stable/InRelease', '3-switch'];
        yield 'what names the rpm metadata' => ['rpm/x86_64/repodata/repomd.xml', '3-switch'];
        yield 'its signature' => ['rpm/x86_64/repodata/repomd.xml.asc', '3-switch'];
        yield 'what is published' => ['published.json', '3-switch'];
    }

    public function testAFileIsUploadedAfterEverythingItNames(): void
    {
        $cases = array_values(iterator_to_array(self::uploadStages()));

        self::assertSame(
            array_column($cases, 1),
            $this->python('answer = [repository.upload_stage(path) for path in sys.argv[2:]]', array_column($cases, 0)),
        );
    }

    public function testAPackageIsPublishedUnderItsIndexName(): void
    {
        self::assertSame([
            'apt/pool/main/t/tabularr/tabularr_0.1.0.12~beta_amd64.deb',
            'rpm/x86_64/packages/tabularr-0.1.0.12~beta-1.x86_64.rpm',
        ], $this->python('answer = [repository.published_path("deb", "0.1.0.12~beta", "amd64"), repository.published_path("rpm", "0.1.0.12~beta", "x86_64")]'));
    }

    /**
     * A run killed at any point of the switch leaves a whole folder, and the next run carries on.
     */
    public function testAKilledRunLeavesAWholeFolder(): void
    {
        $answer = $this->python(<<<'PY'
            import pathlib, tempfile
            def tree(folder):
                return sorted(path.relative_to(folder).as_posix() for path in folder.rglob("*") if path.is_file())
            def made(folder, text):
                (folder / "rpm").mkdir(parents=True)
                for name in ("a.deb", "published.json", "Packages"):
                    (folder / "rpm" / name).write_text(text)
            def held(output):
                return [path.name for path in sorted(output.iterdir())]
            repository.log = lambda message: None
            answer = []
            with tempfile.TemporaryDirectory() as scratch:
                output = pathlib.Path(scratch)
                made(output / ".previous", "old")
                made(output / ".next-x", "new")
                (output / ".upload-old").mkdir()
                repository.recover(output)
                answer.append(held(output) + [(output / "public/rpm/a.deb").read_text()])
                made(output / ".next-y", "new")
                repository.switch(output, output / ".next-y")
                answer.append(held(output) + [(output / "public/rpm/a.deb").read_text()])
                (output / "upload").mkdir()
                (output / "upload/stale").write_text("x")
                repository.write_upload(output)
                answer.append(tree(output / "upload"))
                answer.append(held(output))
            PY);

        self::assertSame([
            ['public', 'old'],
            ['public', 'new'],
            ['1-packages/rpm/a.deb', '2-indexes/rpm/Packages', '3-switch/rpm/published.json'],
            ['public', 'upload'],
        ], $answer);
    }

    /**
     * On 2026-12-23 a File Explorer window stood in the upload folder, and the build ended with a
     * Python traceback. Windows refuses to move the folder then, as each refused move here does.
     */
    public function testAFolderAnotherProgramHoldsOpenIsNamedAndTheOldLayoutStaysWhole(): void
    {
        $answer = $this->python(self::PUBLISHED . <<<'PY'
            import pathlib, tempfile
            real, held = pathlib.Path.rename, []
            def rename(folder, target):
                if folder.name in held:
                    raise PermissionError(13, "Permission denied", str(folder))
                return real(folder, target)
            pathlib.Path.rename = rename
            answer = []
            with tempfile.TemporaryDirectory() as scratch:
                output = pathlib.Path(scratch)
                (output / "public").mkdir()
                (output / "public/a.deb").write_text("new")
                (output / "upload/1-packages").mkdir(parents=True)
                (output / "upload/1-packages/a.deb").write_text("old")
                layout = lambda: [(output / "upload/1-packages/a.deb").read_text(), (output / ".upload-old").exists()]
                for folder in ("upload", ".upload-next"):
                    held[:] = [folder]
                    answer.append([refused(repository.write_upload, output).replace(str(output / folder), "the folder"), *layout()])
                held[:] = ["public"]
                (output / ".next-x").mkdir()
                answer.append([refused(repository.switch, output, output / ".next-x").replace(str(output / "public"), "the folder"), (output / "public/a.deb").read_text()])
                held[:] = []
                answer.append([refused(repository.write_upload, output), *layout()])
            PY);

        $says = 'another program, such as a File Explorer window, holds the folder open, so close its windows and run this command again, which is all that is needed';
        self::assertSame([[$says, 'old', false], [$says, 'old', false], [$says, 'new'], ['accepted', 'new', false]], $answer);
    }

    public function testAWithdrawnPackageHasToLeaveTheHost(): void
    {
        $answer = $this->python(self::PUBLISHED . <<<'PY'
            import check_live, pathlib, tempfile
            repository.withdraw(state, "0.1.0.11~beta")
            with tempfile.TemporaryDirectory() as folder:
                (pathlib.Path(folder) / "published.json").write_text(json.dumps(state))
                answer = check_live.withdrawn(pathlib.Path(folder))
            PY);

        self::assertSame(['p', 'q'], $answer);
    }

    public function testTheCheckWaitsOutTheHostsLimit(): void
    {
        $answer = $this->python(<<<'PY'
            import check_live, contextlib, io, urllib.error
            waited, calls = [], []
            class Response(io.BytesIO):
                headers = {"Server": "x"}
            def urlopen(request, timeout):
                calls.append(1)
                if len(calls) < 3:
                    raise urllib.error.HTTPError(request.full_url, 429, "", {}, None)
                return Response(b"ok")
            check_live.time.sleep = waited.append
            check_live.urllib.request.urlopen = urlopen
            with contextlib.redirect_stdout(io.StringIO()):
                body = check_live.fetch("https://host.test/Packages.xz", "agent")[1].decode()
            answer = [body, waited]
            PY);

        self::assertSame(['ok', [1.5, 60, 60]], $answer);
    }

    /**
     * Hostinger limits `.gz` and `.xz`, and dnf and zypper ask for the names the index gives.
     */
    public function testTheRpmIndexNamesPlainFilesByTheirHash(): void
    {
        $answer = $this->python('answer = repository.repomd("7", [("primary", "repodata/x-primary.xml", b"abc"), ("appstream-icons", "repodata/y.tar", b"")]).decode()');
        self::assertIsString($answer);
        $xml = simplexml_load_string($answer);
        self::assertNotFalse($xml);

        self::assertSame('7', (string) $xml->revision);
        self::assertSame(['primary', 'appstream-icons'], [(string) $xml->data[0]['type'], (string) $xml->data[1]['type']]);
        self::assertSame([hash('sha256', 'abc'), '3', 'repodata/x-primary.xml'], [(string) $xml->data[0]->checksum, (string) $xml->data[0]->size, (string) $xml->data[0]->location['href']]);
        self::assertSame(['.gz', '.xz'], $this->python('answer = repository.LIMITED_NAMES'));
    }

    /** A signing key and a package without rpm, dpkg, or gpg. A signature is one line before the payload. */
    private const string SIGNING = <<<'PY'
        import pathlib, tempfile
        scratch = tempfile.TemporaryDirectory()
        folder = pathlib.Path(scratch.name)
        package = folder / "tabularr-0.1.0.12~beta-1.x86_64.rpm"
        record = folder / (package.name + ".build.json")
        class Key:
            fingerprints = ["KEY"]
            public = folder / "public"
            times = 0
            def rpm_is_signed(self, path): return path.read_bytes().startswith(b"signed")
            def verify_rpm(self, database, path):
                if not path.read_bytes().startswith(b"signed by KEY"): raise repository.Refusal("does not verify")
            def trust_in_rpm(self, database): pass
            def sign_rpm(self, path):
                Key.times += 1
                path.write_bytes(b"signed by KEY %d\n" % Key.times + path.read_bytes())
        repository.describe = lambda path: ("rpm", "0.1.0.12~beta", "x86_64")
        repository.carries_keyring = lambda *given: True
        repository.rpm_content_sha256 = lambda path: path.read_bytes().split(b"\n")[-1]
        # Linux only, as the builder is.
        repository.os.sync = lambda: None
        repository.log = lambda message: None
        def build(content=b"payload"):
            package.write_bytes(content)
            record.write_text(json.dumps({"kind": "rpm", "sha256": repository.sha256(package), "size": len(content)}))
        def sign():
            try:
                repository.sign_package(package, "0.1.0.12~beta", Key())
            except repository.Refusal as refusal:
                return str(refusal)
            held = json.loads(record.read_text())
            return [held["sha256"] == repository.sha256(package), held["size"] == package.stat().st_size, held.get("signed_by"), Key.times, sorted(p.name for p in folder.glob("*.new"))]

        PY;

    public function testAnRpmIsSignedOnceAndItsRecordDescribesIt(): void
    {
        $answer = $this->python(self::SIGNING . <<<'PY'
            build()
            answer = [sign(), sign()]
            PY);

        self::assertSame([[true, true, 'KEY', 1, []], [true, true, 'KEY', 1, []]], $answer, 'A second signature is another file.');
    }

    public function testASigningThatStopsBetweenTheFileAndItsRecordGoesOn(): void
    {
        $answer = $this->python(self::SIGNING . <<<'PY'
            import os
            answer = []
            for stop in (package, record):
                build()
                Key.times = 0
                def replace(source, target, stop=stop):
                    if target == stop: raise KeyboardInterrupt
                    os.rename(source, target) if not pathlib.Path(target).exists() else (pathlib.Path(target).unlink(), os.rename(source, target))
                kept, repository.os.replace = repository.os.replace, replace
                try:
                    sign()
                except KeyboardInterrupt:
                    pass
                repository.os.replace = kept
                answer.append(sign())
            PY);

        self::assertIsArray($answer);
        self::assertSame([true, true, 'KEY', 2, []], $answer[0] ?? null, 'Nothing was in place yet, so it is signed again.');
        self::assertSame([true, true, 'KEY', 1, []], $answer[1] ?? null, 'The signed file was in place, so its record follows it.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsignable(): iterable
    {
        yield 'a record of another file' => ['package.write_bytes(b"other")', 'is not the file its build record describes'];
        yield 'a signed file and a record of another' => ['sign(); record.write_text(json.dumps({"sha256": "0", "size": 1}))', 'is signed and is not the file its build record describes'];
        yield 'another key' => ['package.write_bytes(b"signed by OTHER\npayload")', 'does not verify'];
        yield 'no record' => ['record.unlink()', 'has no build record beside it'];
        yield 'no public keys inside' => ['repository.carries_keyring = lambda *given: False', 'does not carry the public key files'];
        yield 'another version' => ['repository.describe = lambda path: ("rpm", "0.1.0.11~beta", "x86_64")', 'is not version 0.1.0.12~beta'];
    }

    #[DataProvider('unsignable')]
    public function testAnRpmThatCannotBeTheReleasesIsNotSigned(string $change, string $reason): void
    {
        $answer = $this->python(self::SIGNING . "build()\n{$change}\nanswer = sign()");

        self::assertIsString($answer);
        self::assertStringContainsString($reason, $answer);
    }

    /** A lab's key, and a file built or signed again, never reach a release. */
    public function testOnlyTheCommittedKeyAndTheReleasesOwnFilesArePublished(): void
    {
        $answer = $this->python(self::SIGNING . <<<'PY'
            def said(call, *given):
                try:
                    call(*given)
                except repository.Refusal as refusal:
                    return str(refusal)
                return "accepted"
            build()
            names = ("tabularr.gpg", "tabularr.asc", "superseded.txt")
            repository.HERE = folder / "deploy"
            for place in (Key.public, repository.HERE / "keys"):
                place.mkdir(parents=True)
            for name in names:
                (Key.public / name).write_bytes(b"mine")
            answer = [said(repository.refuse_other_keys, Key())]
            for name in names:
                (repository.HERE / "keys" / name).write_bytes(b"mine")
            answer.append(said(repository.refuse_other_keys, Key()))
            (Key.public / "tabularr.asc").write_bytes(b"lab")
            answer.append(said(repository.refuse_other_keys, Key()))
            answer.append(said(repository.refuse_other_files, folder, [package]))
            (folder / "upload").mkdir()
            (folder / "upload/SHA256SUMS").write_text(repository.sha256(package) + "  Tabularr.rpm\n")
            answer.append(said(repository.refuse_other_files, folder, [package]))
            package.write_bytes(b"built again")
            answer.append(said(repository.refuse_other_files, folder, [package]))
            PY);

        self::assertIsArray($answer);
        foreach (['public file', 'accepted', 'public file', 'SHA256SUMS is missing', 'accepted', 'is not a file of the release'] as $index => $expected) {
            self::assertIsString($answer[$index] ?? null);
            self::assertStringContainsString($expected, $answer[$index]);
        }
    }

    public function testAnRpmsIdentityLeavesOutItsSignature(): void
    {
        $answer = $this->python(<<<'PY'
            import pathlib, tempfile
            def rpm(signature, rest):
                header = b"\x8e\xad\xe8\x01" + bytes(4) + (1).to_bytes(4, "big") + len(signature).to_bytes(4, "big") + bytes(16) + signature
                return b"\xed\xab\xee\xdb" + bytes(92) + header + bytes(-len(header) % 8) + rest
            with tempfile.TemporaryDirectory() as folder:
                file = pathlib.Path(folder) / "a.rpm"
                found = []
                for signature, rest in ((b"none", b"payload"), (b"a much longer signature", b"payload"), (b"none", b"another")):
                    file.write_bytes(rpm(signature, rest))
                    found.append(repository.rpm_content_sha256(file))
            answer = [found[0] == found[1], found[0] == found[2]]
            PY);

        self::assertSame([true, false], $answer, 'A package signed twice would read as other bytes, or other bytes as the same.');
    }

    public function testTheStoreCatalogCarriesWhatAStoreShowsBeforeAnInstall(): void
    {
        $metainfo = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/com.tabularr.tabularr.metainfo.xml');
        $catalog  = $this->python('answer = repository.catalog_xml(sys.argv[2].encode(), [("https://example.test/a.jpg", "One"), ("https://example.test/b.jpg", "Two")]).decode()', [$metainfo]);
        self::assertIsString($catalog);
        $xml = simplexml_load_string($catalog);
        self::assertNotFalse($xml);

        self::assertSame('tabularr', (string) $xml['origin']);
        self::assertSame('tabularr', (string) $xml->component->pkgname);
        self::assertSame('AGPL-3.0-or-later', (string) $xml->component->project_license);
        self::assertNotSame('', trim((string) $xml->component->developer->name));
        self::assertSame(['cached', 'cached', 'cached', 'stock'], array_map(static fn(\SimpleXMLElement $icon): string => (string) $icon['type'], iterator_to_array($xml->component->icon, false)));
        self::assertCount(2, $xml->component->screenshots->screenshot);
        self::assertSame('https://example.test/a.jpg', (string) $xml->component->screenshots->screenshot[0]->image);
        self::assertCount(0, $xml->component->metadata_license);
        self::assertDoesNotMatchRegularExpression('/<p>[^<]*\n/', $catalog, 'A paragraph kept the line breaks of the file, which a store shows.');
    }

    public function testTheStoresScreenshotsExist(): void
    {
        $missing = $this->python('answer = [name for name, _ in repository.SCREENSHOTS if not (repository.SHOTS / f"{name}.jpg").is_file()]');

        self::assertSame([], $missing);
    }

    /**
     * The icon goes through every PNG filter the reader undoes, and a clear pixel's color must not
     * bleed into an edge.
     */
    public function testAStoreIconIsScaledWithItsOwnTransparency(): void
    {
        $answer = $this->python(<<<'PY'
            import struct, zlib, store_icons
            side = 16
            rows = [bytearray(b"".join((b"\xff\x00\x00\x00" if x < 8 else b"\x00\x80\xff\xff") for x in range(side))) for _ in range(side)]
            def encoded(kind):
                raw, above = b"", bytearray(side * 4)
                for row in rows:
                    line = bytearray()
                    for i, value in enumerate(row):
                        left, up, corner = (row[i - 4] if i >= 4 else 0), above[i], (above[i - 4] if i >= 4 else 0)
                        guess = left + up - corner
                        paeth = min((abs(guess - left), 0, left), (abs(guess - up), 1, up), (abs(guess - corner), 2, corner))[2]
                        line.append((value - (0, left, up, (left + up) // 2, paeth)[kind]) & 255)
                    raw, above = raw + bytes([kind]) + bytes(line), row
                def chunk(name, body):
                    return struct.pack(">I", len(body)) + name + body + struct.pack(">I", zlib.crc32(name + body))
                return store_icons.SIGNATURE + chunk(b"IHDR", struct.pack(">IIBBBBB", side, side, 8, 6, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b"")
            read = [store_icons.read_png(encoded(kind))[2] == rows for kind in range(5)]
            width, height, small = store_icons.read_png(store_icons.scaled(encoded(4), 4))
            answer = [read, width, height, small[1][3], list(small[1][12:16]), max(pixel for row in small for pixel in row[0::4])]
            PY);

        self::assertIsArray($answer);
        self::assertSame([[true, true, true, true, true], 4, 4, 0, [0, 128, 255, 255]], array_slice($answer, 0, 5));
        self::assertSame(0, $answer[5], 'The clear half is red, and its color bled into the opaque half.');
    }

    /**
     * Run Python with `deploy/repository` importable as `repository`, and return its `answer`.
     *
     * @param list<string> $arguments
     */
    private function python(string $code, array $arguments = []): mixed
    {
        $python = self::interpreter();
        if ($python === '') {
            self::markTestSkipped('No Python 3 on this host to run the repository builder with.');
        }

        $code = "import json, sys; sys.dont_write_bytecode = True; sys.path.insert(0, sys.argv[1]); import build_repository as repository\n"
            . $code . "\nprint(json.dumps(answer))";
        $process = new Process([$python, '-I', '-c', $code, dirname(__DIR__, 3) . '/deploy/repository', ...$arguments], null, ['PYTHONIOENCODING' => 'utf-8']);
        $process->setTimeout(300);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode($process->getOutput(), true, 64, JSON_THROW_ON_ERROR);
    }

    /** A Python 3 interpreter on PATH, or an empty string. */
    private static function interpreter(): string
    {
        if (self::$interpreter !== null) {
            return self::$interpreter;
        }
        foreach (['python3', 'python'] as $name) {
            $candidate = (new ExecutableFinder())->find($name);
            if ($candidate === null) {
                continue;
            }
            $probe = new Process([$candidate, '-c', 'import sys; print(sys.version_info[0])']);
            $probe->run();
            if ($probe->isSuccessful() && trim($probe->getOutput()) === '3') {
                return self::$interpreter = $candidate;
            }
        }

        return self::$interpreter = '';
    }
}
