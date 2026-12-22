<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use UploadArchive;
use UploadConfig;
use UploadHost;
use UploadSite;

require_once __DIR__ . '/../../../tools/prepare-release-core.php';
require_once __DIR__ . '/../../../tools/upload-website-core.php';

/**
 * The host's half of `tools/upload-website.php`, run in a home folder of its own.
 *
 * It needs Linux, where links and renames behave as on a web host, so it is skipped elsewhere.
 */
final class UploadWebsiteRemoteTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = __DIR__ . '/../../../tools/upload-website-remote.sh';

    /** The run that sends a runtime in these tests, as the command names each of its runs. */
    private const string RUN = 'c0ffee00';

    private string $home = '';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('The host script runs on Linux.');
        }
        $this->home = $this->createTemporaryDirectory('upload-home');
        mkdir($this->home . '/domains/example.com/public_html', 0o755, true);
        file_put_contents($this->home . '/domains/example.com/public_html/default.php', 'host page');
        file_put_contents($this->home . '/domains/example.com/DO_NOT_UPLOAD_HERE', 'host file');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield 'by a link' => ['symlink'];
        yield 'by renames' => ['rename'];
    }

    #[DataProvider('modes')]
    public function testAnUploadGoesLiveKeepsTheKeptFolderAndGoesBackInOneStep(string $mode): void
    {
        mkdir($this->home . '/domains/example.com/private', 0o700);
        file_put_contents($this->home . '/domains/example.com/private/config.json', 'secret');
        $first  = $this->stage($mode, '20261201T000000Z-a', 'A');
        $second = $this->stage($mode, '20261201T000100Z-b', 'B');

        self::assertSame(0, $this->remote($mode, 'switch', [$first, '3'])['code']);
        self::assertSame('A', $this->served());
        // The web server walks through the uploads folder to the tree, as a user other than its owner.
        self::assertSame(0o755, fileperms($this->home . '/domains/example.com.uploads') & 0o777);
        self::assertSame(0o644, fileperms($this->home . '/domains/example.com/public_html/index.html') & 0o777);
        self::assertSame(0, $this->remote($mode, 'switch', [$second, '3'])['code']);
        self::assertSame('B', $this->served());
        self::assertSame('secret', file_get_contents($this->home . '/domains/example.com/private/config.json'));
        self::assertSame('host file', file_get_contents($this->home . '/domains/example.com/DO_NOT_UPLOAD_HERE'));

        $status = $this->remote($mode, 'status')['lines'];
        self::assertContains("live: {$second}", $status);
        self::assertContains("upload: {$first} older", $status);
        self::assertContains("upload: {$second} live", $status);

        self::assertSame(0, $this->remote($mode, 'switch', [$first, '3'])['code']);
        self::assertSame('A', $this->served());
        self::assertSame('secret', file_get_contents($this->home . '/domains/example.com/private/config.json'));
        self::assertContains("upload: {$second} newer", $this->remote($mode, 'status')['lines']);
    }

    #[DataProvider('modes')]
    public function testTheHandUploadIsKeptSoTheFirstSwitchCanBeTakenBack(string $mode): void
    {
        $id = $this->stage($mode, '20261201T000000Z-a', 'A');

        self::assertSame(0, $this->remote($mode, 'switch', [$id, '3'])['code']);
        $before = array_values(array_filter($this->remote($mode, 'status')['lines'], static fn(string $line): bool => str_starts_with($line, 'upload: 0-before-')));
        self::assertCount(1, $before);
        // The folder before held no kept folder, and the check before a switch back takes it all the same.
        $checked = $this->remote($mode, 'verify', [explode(' ', $before[0])[1]]);
        self::assertSame(0, $checked['code'], implode("\n", $checked['lines']));
        self::assertSame(0, $this->remote($mode, 'switch', [explode(' ', $before[0])[1], '3', 'back'])['code']);

        self::assertSame('host page', file_get_contents($this->home . '/domains/example.com/public_html/default.php'));
        // The upload that was left keeps its own link to what the host keeps, so it can go live again.
        $again = $this->remote($mode, 'verify', [$id]);
        self::assertSame(0, $again['code'], implode("\n", $again['lines']));
        self::assertSame(0, $this->remote($mode, 'switch', [$id, '3'])['code']);
        self::assertSame('A', $this->served());
        // A switch by renames keeps the host's folder in the uploads folder and links to it from the live folder. A
        // switch by links keeps it in the website folder, and each upload links to it there.
        if ($mode === 'rename') {
            self::assertTrue(is_link($this->home . '/domains/example.com/private'), 'The live folder has no link to what the host keeps.');
        } else {
            self::assertTrue(is_dir($this->home . '/domains/example.com/private') && !is_link($this->home . '/domains/example.com/private'), 'The website folder does not hold what the host keeps.');
            self::assertTrue(is_link($this->home . '/domains/example.com.uploads/' . $id . '/private'), 'The live upload has no link to what the host keeps.');
        }
    }

    /**
     * A folder that an earlier version of the script set aside at the first switch by renames holds no link
     * to a kept folder it never had, and a rollback to it is checked and switched all the same.
     */
    public function testAFolderSetAsideWithoutItsKeptLinkIsStillGoneBackTo(): void
    {
        $id = $this->stage('rename', '20261201T000000Z-a', 'A');
        self::assertSame(0, $this->remote('rename', 'switch', [$id, '3'])['code']);
        $before = explode(' ', array_values(array_filter($this->remote('rename', 'status')['lines'], static fn(string $line): bool => str_starts_with($line, 'upload: 0-before-')))[0])[1];
        unlink($this->home . '/domains/example.com.uploads/' . $before . '/private');

        $checked = $this->remote('rename', 'verify', [$before]);
        self::assertSame(0, $checked['code'], implode("\n", $checked['lines']));
        self::assertSame(0, $this->remote('rename', 'switch', [$before, '3', 'back'])['code']);
        self::assertTrue(is_link($this->home . '/domains/example.com/private'), 'The folder gone back to has no link to what the host keeps.');
        self::assertTrue(is_link($this->home . '/domains/example.com.uploads/' . $id . '/private'), 'The upload that was left lost its link to what the host keeps.');

        mkdir($this->home . '/domains/example.com.uploads/' . $id . '-x');
        self::assertSame(1, $this->remote('rename', 'verify', [$id . '-x'])['code'], 'An upload that is no folder set aside was taken without its link.');
    }

    public function testAChangedArchiveIsRefusedAndNothingChanges(): void
    {
        $archive = $this->archive('20261201T000000Z-a', 'A');
        file_put_contents($archive['path'], 'x', FILE_APPEND);

        $result = $this->remote('symlink', 'stage', ['20261201T000000Z-a', $archive['sha256'], (string) ($archive['size'] + 1)]);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('arrived changed', implode("\n", $result['lines']));
        self::assertFileDoesNotExist($this->home . '/domains/example.com.uploads/20261201T000000Z-a');
        self::assertSame('host page', file_get_contents($this->home . '/domains/example.com/public_html/default.php'));
    }

    public function testACutArchiveIsRefused(): void
    {
        $archive = $this->archive('20261201T000000Z-a', 'A');
        file_put_contents($archive['path'], substr((string) file_get_contents($archive['path']), 0, 100));

        $result = $this->remote('symlink', 'stage', ['20261201T000000Z-a', $archive['sha256'], (string) $archive['size']]);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('the connection broke', implode("\n", $result['lines']));
    }

    public function testAPreviewNeverGoesLive(): void
    {
        $id = $this->stage('symlink', '20261201T000000Z-a-preview', 'A', true);

        $result = $this->remote('symlink', 'switch', [$id, '3']);

        self::assertSame(1, $result['code']);
        self::assertSame('host page', file_get_contents($this->home . '/domains/example.com/public_html/default.php'));
    }

    /** `switch --allow-preview` passes preview, which alone puts a preview build live, for a closed test. */
    #[DataProvider('modes')]
    public function testAPreviewGoesLiveOnlyWhenTheSwitchSaysPreview(string $mode): void
    {
        $id = $this->stage($mode, '20261201T000000Z-a-preview', 'A', true);

        self::assertSame(1, $this->remote($mode, 'switch', [$id, '3', 'later'])['code']);
        $result = $this->remote($mode, 'switch', [$id, '3', 'preview']);

        self::assertSame(0, $result['code'], implode("\n", $result['lines']));
        self::assertSame('A', $this->served());
        self::assertContains("upload: {$id} live preview", $this->remote($mode, 'status')['lines']);
        $release = $this->stage($mode, '20261201T000100Z-b', 'B');
        self::assertSame(0, $this->remote($mode, 'switch', [$release, '3'])['code'], 'The release takes the preview\'s place with a plain switch.');
        self::assertSame('B', $this->served());
    }

    public function testALockWhoseRunIsGoneIsTakenOver(): void
    {
        mkdir($this->home . '/domains/example.com.uploads', 0o755, true);
        symlink('999999999-2026-12-01T00:00:00Z', $this->home . '/domains/example.com.uploads/.lock');

        $id = $this->stage('symlink', '20261201T000000Z-a', 'A');

        self::assertDirectoryExists($this->home . '/domains/example.com.uploads/' . $id);
        self::assertFalse(is_link($this->home . '/domains/example.com.uploads/.lock'), 'The run kept its lock after it ended.');
    }

    public function testALockARunningRunHoldsIsNeverTaken(): void
    {
        mkdir($this->home . '/domains/example.com.uploads', 0o755, true);
        symlink(getmypid() . '-2026-12-01T00:00:00Z', $this->home . '/domains/example.com.uploads/.lock');

        $result = $this->remote('symlink', 'switch', ['nothing', '3']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('another upload of this website runs since 2026-12-01T00:00:00Z', implode("\n", $result['lines']));
    }

    public function testRunsStartedAtOnceNeverShareTheLock(): void
    {
        $taken = 0;
        for ($round = 0; $round < 15; $round++) {
            $runs = [];
            for ($i = 0; $i < 8; $i++) {
                $runs[] = $this->start('symlink', 'switch', ["nothing-{$i}", '3']);
            }
            foreach ($runs as $run) {
                $taken += substr_count($this->finish($run)['output'], 'taken away');
            }
        }

        self::assertSame(0, $taken, 'A run took the lock of a run that was still going.');
    }

    public function testALinkAStoppedSwitchLeftNeverDecidesWhatGoesLive(): void
    {
        $first  = $this->stage('symlink', '20261201T000000Z-a', 'A');
        $second = $this->stage('symlink', '20261201T000100Z-b', 'B');
        self::assertSame(0, $this->remote('symlink', 'switch', [$second, '3'])['code']);
        // A kill between making the new link and putting it in place leaves the new link behind.
        symlink($second, $this->home . '/domains/example.com.uploads/.live.new');
        symlink('../../domains/example.com.uploads/live/src', $this->home . '/domains/example.com/.public_html.new');

        self::assertSame(0, $this->remote('symlink', 'switch', [$first, '3'])['code']);

        self::assertSame($first, readlink($this->home . '/domains/example.com.uploads/live'));
        self::assertSame('A', $this->served());
        self::assertSame([], glob($this->home . '/domains/example.com.uploads/*/2026*') ?: []);
    }

    public function testAFirstSwitchThatFailsPartwayPutsTheWebsiteBack(): void
    {
        // A folder of the hand upload that cannot be moved stops the switch after public_html moved.
        mkdir($this->home . '/domains/example.com/src', 0o755);
        file_put_contents($this->home . '/domains/example.com/src/App.php', 'hand source');
        $id = $this->stage('symlink', '20261201T000000Z-a', 'A');
        chmod($this->home . '/domains/example.com/src', 0o555);

        try {
            $result = $this->remote('symlink', 'switch', [$id, '3']);
        } finally {
            chmod($this->home . '/domains/example.com/src', 0o755);
        }

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('the live website is as it was', implode("\n", $result['lines']));
        self::assertFalse(is_link($this->home . '/domains/example.com/public_html'));
        self::assertSame('host page', file_get_contents($this->home . '/domains/example.com/public_html/default.php'));
        self::assertSame('hand source', file_get_contents($this->home . '/domains/example.com/src/App.php'));
        self::assertFalse(is_link($this->home . '/domains/example.com.uploads/live'));
        self::assertSame([], glob($this->home . '/domains/example.com.uploads/0-before-*') ?: []);
    }

    #[DataProvider('modes')]
    public function testASwitchAKillStoppedIsFinishedByTheNextRun(string $mode): void
    {
        $first  = $this->stage($mode, '20261201T000000Z-a', 'A');
        $second = $this->stage($mode, '20261201T000100Z-b', 'B');
        self::assertSame(0, $this->remote($mode, 'switch', [$first, '3'])['code']);
        $uploads = $this->home . '/domains/example.com.uploads';
        // What a kill in the middle of the switch to the second upload leaves behind.
        file_put_contents($uploads . '/.switching', "{$second} {$first}\n");
        if ($mode === 'rename') {
            rename($this->home . '/domains/example.com', $uploads . '/' . $first);
        } else {
            // The live link moved on, and a name of the folder had yet to get its link.
            unlink($this->home . '/domains/example.com/public_html');
            unlink($uploads . '/live');
            symlink($second, $uploads . '/live');
        }

        $status = $this->remote($mode, 'status')['lines'];

        self::assertContains("live: {$second}", $status);
        self::assertSame('B', $this->served());
        self::assertFileDoesNotExist($uploads . '/.switching');
        self::assertContains("before: {$first}", $status);
    }

    public function testAKeptFolderAKillLeftWithoutItsLinkIsLinkedAgainByTheNextRun(): void
    {
        mkdir($this->home . '/domains/example.com/private', 0o700);
        file_put_contents($this->home . '/domains/example.com/private/config.json', 'secret');
        // A kill between the kept folder's move to uploads/kept and its link, at the first switch by renames.
        mkdir($this->home . '/domains/example.com.uploads/kept', 0o755, true);
        rename($this->home . '/domains/example.com/private', $this->home . '/domains/example.com.uploads/kept/private');

        $this->remote('rename', 'status');

        self::assertSame('secret', file_get_contents($this->home . '/domains/example.com/private/config.json'));
    }

    #[DataProvider('modes')]
    public function testRollbackGoesToTheUploadThatWasLiveBeforeNotTheOneItLeft(string $mode): void
    {
        $a = $this->stage($mode, '20261201T000000Z-a', 'A');
        $b = $this->stage($mode, '20261201T000100Z-b', 'B');
        self::assertSame(0, $this->remote($mode, 'switch', [$a, '3'])['code']);
        self::assertSame(0, $this->remote($mode, 'switch', [$b, '3'])['code']);
        self::assertSame(0, $this->remote($mode, 'switch', [$a, '3', 'back'])['code']);
        $c = $this->stage($mode, '20261201T000200Z-c', 'C');
        self::assertSame(0, $this->remote($mode, 'switch', [$c, '3'])['code']);

        $status = $this->remote($mode, 'status')['lines'];

        self::assertContains("before: {$a}", $status, 'A rollback from C would go to B, which a rollback left.');
        self::assertContains("upload: {$b} older set-aside", $status);
        self::assertSame(0, $this->remote($mode, 'switch', [$a, '3', 'back'])['code']);
        self::assertSame('A', $this->served());
        self::assertContains("upload: {$c} newer set-aside", $this->remote($mode, 'status')['lines']);
    }

    #[DataProvider('modes')]
    public function testAnUploadThatServedMayHoldWhatTheHostWroteThereAndStillGoLiveAgain(string $mode): void
    {
        $a = $this->stage($mode, '20261201T000000Z-a', 'A');
        $b = $this->stage($mode, '20261201T000100Z-b', 'B');
        self::assertSame(0, $this->remote($mode, 'switch', [$a, '3'])['code']);
        // A certificate's challenge, written into the web root while A was live.
        mkdir($this->home . '/domains/example.com/public_html/.well-known/acme-challenge', 0o700, true);
        file_put_contents($this->home . '/domains/example.com/public_html/.well-known/acme-challenge/token', 'x');
        self::assertSame(0, $this->remote($mode, 'switch', [$b, '3'])['code']);

        $verify = $this->remote($mode, 'verify', [$a]);

        self::assertSame(0, $verify['code'], implode("\n", $verify['lines']));
        self::assertStringContainsString('acme-challenge/token', implode("\n", $verify['lines']));
        self::assertSame(0, $this->remote($mode, 'switch', [$a, '3', 'back'])['code']);
        self::assertSame('A', $this->served());
    }

    public function testAnUploadThatServedIsStillRefusedWhenAFileItWasSentLostItsMode(): void
    {
        $a = $this->stage('symlink', '20261201T000000Z-a', 'A');
        $b = $this->stage('symlink', '20261201T000100Z-b', 'B');
        self::assertSame(0, $this->remote('symlink', 'switch', [$a, '3'])['code']);
        self::assertSame(0, $this->remote('symlink', 'switch', [$b, '3'])['code']);
        chmod($this->home . '/domains/example.com.uploads/' . $a . '/public_html/index.html', 0o600);

        $verify = $this->remote('symlink', 'verify', [$a]);

        self::assertSame(1, $verify['code']);
        self::assertStringContainsString('public_html/index.html', implode("\n", $verify['lines']));
    }

    public function testAnUploadThatNeverServedIsRefusedWithAFileThatWasNotSent(): void
    {
        $id = $this->stage('symlink', '20261201T000000Z-a', 'A');
        file_put_contents($this->home . '/domains/example.com.uploads/' . $id . '/public_html/extra.php', '<?php');

        self::assertSame(1, $this->remote('symlink', 'verify', [$id])['code']);
    }

    #[DataProvider('modes')]
    public function testATopNameWithASpaceStaysOneName(string $mode): void
    {
        $id = $this->stage($mode, '20261201T000000Z-a', 'A', false, ['odd top/a.txt' => 'odd']);

        self::assertSame(0, $this->remote($mode, 'switch', [$id, '3'])['code']);

        self::assertSame('odd', file_get_contents($this->home . '/domains/example.com/odd top/a.txt'));
        self::assertFalse(is_link($this->home . '/domains/example.com/odd'));
    }

    public function testAStageThatStopsShortLeavesNothingBehind(): void
    {
        $incoming = $this->home . '/domains/example.com.uploads/.incoming';
        mkdir($incoming, 0o700, true);
        // The right size and hash of bytes that are no archive, as a full disk leaves them unpackable.
        $path = $incoming . '/20261201T000000Z-a.tgz.part';
        file_put_contents($path, str_repeat('x', 2048));

        $result = $this->remote('symlink', 'stage', ['20261201T000000Z-a', (string) hash_file('sha256', $path), '2048']);

        self::assertSame(1, $result['code']);
        self::assertFileDoesNotExist($path);
        self::assertDirectoryDoesNotExist($this->home . '/domains/example.com.uploads/20261201T000000Z-a.part');
    }

    public function testASendRemovesWhatEarlierBrokenSendsLeft(): void
    {
        $incoming = $this->home . '/domains/example.com.uploads/.incoming';
        mkdir($incoming, 0o700, true);
        file_put_contents($incoming . '/20261130T000000Z-old.tgz.part', str_repeat('x', 4096));
        touch($incoming . '/20261130T000000Z-old.tgz.part', time() - 600);
        file_put_contents($incoming . '/20261201T000000Z-busy.tgz.part', 'a send that is still writing');
        // A runtime is hundreds of megabytes, so what a broken send of one left goes too.
        file_put_contents($incoming . '/runtime-' . hash('sha256', 'the mac runtime') . '-0badc0de.part', str_repeat('x', 4096));
        touch($incoming . '/runtime-' . hash('sha256', 'the mac runtime') . '-0badc0de.part', time() - 600);
        file_put_contents($incoming . '/runtime-' . hash('sha256', 'the mac runtime') . '-5e0d1e55.part', 'a runtime that is still arriving');
        $archive = $this->createTemporaryDirectory('upload-send') . '/a.tgz';
        file_put_contents($archive, 'archive');
        $config = UploadConfig::fromArray(UploadSite::Presets, ['host' => 'example.com', 'user' => 'u1', 'folder' => 'domains/example.com', 'url' => 'https://example.com'], []);
        self::assertInstanceOf(UploadConfig::class, $config);

        $process = proc_open(['sh', '-c', (new UploadHost($config, true))->sendCommand('domains/example.com.uploads/.incoming/20261201T000100Z-a.tgz.part')], [0 => ['file', $archive, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->home, ['HOME' => $this->home, 'PATH' => (string) getenv('PATH')]);
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $said);

        self::assertFileDoesNotExist($incoming . '/20261130T000000Z-old.tgz.part');
        self::assertFileExists($incoming . '/20261201T000000Z-busy.tgz.part');
        self::assertFileDoesNotExist($incoming . '/runtime-' . hash('sha256', 'the mac runtime') . '-0badc0de.part');
        self::assertFileExists($incoming . '/runtime-' . hash('sha256', 'the mac runtime') . '-5e0d1e55.part');
        self::assertSame('archive', file_get_contents($incoming . '/20261201T000100Z-a.tgz.part'));
    }

    public function testOldUploadsBeyondKeepAreDeletedAndNewerOnesWait(): void
    {
        $ids = [];
        foreach (['a', 'b', 'c', 'd'] as $i => $name) {
            $ids[] = $this->stage('symlink', "20261201T00000{$i}Z-{$name}", strtoupper($name));
        }
        $waiting = $this->stage('symlink', '20261201T000009Z-z', 'Z');
        foreach ($ids as $id) {
            self::assertSame(0, $this->remote('symlink', 'switch', [$id, '1'])['code']);
        }

        $status = $this->remote('symlink', 'status')['lines'];

        self::assertContains("upload: {$ids[2]} older", $status);
        self::assertContains("upload: {$ids[3]} live", $status);
        self::assertContains("upload: {$waiting} newer", $status);
        self::assertCount(3, array_filter($status, static fn(string $line): bool => str_starts_with($line, 'upload: ')));
    }

    /** A runtime is kept only when it arrived as the pinned file, and one that arrived changed is removed. */
    public function testARuntimeIsKeptOnlyWhenItArrivedAsThePinnedFile(): void
    {
        $pin  = hash('sha256', 'the mac runtime') . '/frankenphp-9.9.9-tabularr-mac-arm64';
        $part = $this->arrive('the mac runtime', 'a runtime cut short');

        $refused = $this->remote('symlink', 'runtime', [$pin, self::RUN]);
        self::assertSame(1, $refused['code']);
        self::assertStringContainsString('frankenphp-9.9.9-tabularr-mac-arm64 arrived as another file (sha256 ' . hash('sha256', 'a runtime cut short') . '), so nothing was kept', implode("\n", $refused['lines']));
        self::assertFileDoesNotExist($part);
        self::assertFileDoesNotExist($this->home . '/domains/example.com.uploads/runtime/' . $pin);

        $this->arrive('the mac runtime', 'the mac runtime');
        $kept = $this->remote('symlink', 'runtime', [$pin, self::RUN]);
        self::assertSame(0, $kept['code'], implode("\n", $kept['lines']));
        self::assertContains("runtime: {$pin} kept", $kept['lines']);
        self::assertSame('the mac runtime', file_get_contents($this->home . '/domains/example.com.uploads/runtime/' . $pin));
        self::assertSame(0o644, fileperms($this->home . '/domains/example.com.uploads/runtime/' . $pin) & 0o777);
        self::assertSame(1, $this->remote('symlink', 'runtime', ['../../x/frankenphp', self::RUN])['code'], 'A word that is no pin named a path.');
        $this->arrive('the mac runtime', 'the mac runtime');
        self::assertSame(1, $this->remote('symlink', 'runtime', [$pin, '../../x'])['code'], 'A word that is no run named a path.');
    }

    /**
     * The website serves every kept runtime through the link in each web root, before and after a switch, and
     * a later pin is kept beside an older one, which no switch or deletion of uploads takes away.
     */
    #[DataProvider('modes')]
    public function testEveryWebRootServesTheRuntimesAndNoUploadTakesThemAway(string $mode): void
    {
        $first = $this->stage($mode, '20261201T000000Z-a', 'A');
        self::assertSame(0, $this->remote($mode, 'switch', [$first, '1'])['code']);
        $old = hash('sha256', 'the old zip') . '/frankenphp-9.9.9-windows-x86_64.zip';
        $new = hash('sha256', 'the rebuilt zip') . '/frankenphp-9.9.9-windows-x86_64.zip';

        $listed = $this->remote($mode, 'runtimes', [$old]);
        self::assertSame(0, $listed['code'], implode("\n", $listed['lines']));
        self::assertContains("runtime: {$old} missing", $listed['lines']);
        $this->arrive('the old zip', 'the old zip');
        self::assertSame(0, $this->remote($mode, 'runtime', [$old, self::RUN])['code']);
        self::assertContains("runtime: {$old} there", $this->remote($mode, 'runtimes', [$old])['lines']);
        // PHP remembers that the web root was a folder before the switch made it a link, as a web server's PHP does.
        clearstatcache(true);
        self::assertSame('the old zip', file_get_contents($this->home . '/domains/example.com/public_html/runtime/' . $old));

        foreach (['20261201T000100Z-b', '20261201T000200Z-c', '20261201T000300Z-d'] as $id) {
            $this->stage($mode, $id, $id);
            $this->remote($mode, 'runtimes');
            self::assertSame(0, $this->remote($mode, 'switch', [$id, '1'])['code']);
        }
        $this->arrive('the rebuilt zip', 'the rebuilt zip');
        self::assertSame(0, $this->remote($mode, 'runtime', [$new, self::RUN])['code']);

        clearstatcache(true);
        self::assertSame('20261201T000300Z-d', $this->served());
        self::assertSame('the old zip', file_get_contents($this->home . '/domains/example.com/public_html/runtime/' . $old));
        self::assertSame('the rebuilt zip', file_get_contents($this->home . '/domains/example.com/public_html/runtime/' . $new));
        self::assertTrue(is_link($this->home . '/domains/example.com/public_html/runtime'));
        $status = $this->remote($mode, 'status')['lines'];
        self::assertNotContains('upload: runtime older', $status);
        $checked = $this->remote($mode, 'verify', ['20261201T000200Z-c']);
        self::assertSame(0, $checked['code'], 'The link to the runtimes made an upload fail its check: ' . implode("\n", $checked['lines']));

        // A rollback puts back an upload whose web root got its link before, so the runtimes stay served.
        $back = $this->remote($mode, 'switch', ['20261201T000200Z-c', '1', 'back']);
        self::assertSame(0, $back['code'], implode("\n", $back['lines']));
        clearstatcache(true);
        self::assertSame('20261201T000200Z-c', $this->served());
        self::assertSame('the old zip', file_get_contents($this->home . '/domains/example.com/public_html/runtime/' . $old));
        self::assertSame('the rebuilt zip', file_get_contents($this->home . '/domains/example.com/public_html/runtime/' . $new));
    }

    /** A web root that holds a folder named runtime is never given the link in its place. */
    public function testAWebRootThatHoldsAFolderOfTheNameIsRefused(): void
    {
        $id = $this->stage('symlink', '20261201T000000Z-a', 'A', more: ['public_html/runtime/x.zip' => 'x']);

        $result = $this->remote('symlink', 'runtimes');

        self::assertSame(1, $result['code']);
        self::assertStringContainsString("domains/example.com.uploads/{$id}/public_html/runtime is there, and only the link to domains/example.com.uploads/runtime may be", implode("\n", $result['lines']));
        self::assertSame('x', file_get_contents($this->home . '/domains/example.com.uploads/' . $id . '/public_html/runtime/x.zip'));
    }

    /**
     * A runtime is kept from the file its own run sent. A second run that sends the same pin at the same time
     * writes into a file of its own, so the file the first run checks and keeps is never the one the second
     * still writes, and the second run's file is left to it.
     */
    public function testARuntimeIsKeptFromTheFileItsOwnRunSent(): void
    {
        $pin    = hash('sha256', 'the mac runtime') . '/frankenphp-9.9.9-tabularr-mac-arm64';
        $mine   = $this->arrive('the mac runtime', 'the mac runtime', 'a1a1a1a1');
        $theirs = $this->arrive('the mac runtime', 'the mac run', 'b2b2b2b2');

        $kept = $this->remote('symlink', 'runtime', [$pin, 'a1a1a1a1']);

        self::assertSame(0, $kept['code'], implode("\n", $kept['lines']));
        self::assertSame('the mac runtime', file_get_contents($this->home . '/domains/example.com.uploads/runtime/' . $pin));
        self::assertFileDoesNotExist($mine);
        self::assertSame('the mac run', file_get_contents($theirs), 'The file another run still writes was taken.');
    }

    /** Writes what arrived of a runtime sent for the pin of `$pinned` by the run `$run`, as the command's send leaves it. */
    private function arrive(string $pinned, string $content, string $run = self::RUN): string
    {
        $incoming = $this->home . '/domains/example.com.uploads/.incoming';
        @mkdir($incoming, 0o700, true);
        $part = $incoming . '/runtime-' . hash('sha256', $pinned) . '-' . $run . '.part';
        file_put_contents($part, $content);
        chmod($part, 0o600);

        return $part;
    }

    /**
     * Builds a tree whose home page says `$mark`, sends it as the command would, and stages it.
     *
     * @param array<string, string> $more Further files by their path in the tree.
     */
    private function stage(string $mode, string $id, string $mark, bool $preview = false, array $more = []): string
    {
        $archive = $this->archive($id, $mark, $preview, $more);
        $result  = $this->remote($mode, 'stage', [$id, $archive['sha256'], (string) $archive['size']]);
        self::assertSame(0, $result['code'], implode("\n", $result['lines']));
        self::assertTrue(is_link($this->home . '/domains/example.com.uploads/' . $id . '/private'), 'The tree has no link to what the host keeps.');

        return $id;
    }

    /**
     * @param array<string, string> $more
     * @return array{path: string, sha256: string, size: int}
     */
    private function archive(string $id, string $mark, bool $preview = false, array $more = []): array
    {
        $tree = $this->createTemporaryDirectory('upload-tree');
        mkdir($tree . '/public_html');
        mkdir($tree . '/src');
        file_put_contents($tree . '/public_html/.htaccess', "Options -Indexes\n");
        file_put_contents($tree . '/public_html/index.html', $mark);
        file_put_contents($tree . '/src/App.php', "<?php\n");
        foreach ($more as $path => $content) {
            @mkdir(dirname($tree . '/' . $path), 0o755, true);
            file_put_contents($tree . '/' . $path, $content);
        }
        $incoming = $this->home . '/domains/example.com.uploads/.incoming';
        @mkdir($incoming, 0o700, true);
        $path = $incoming . '/' . $id . '.tgz.part';
        $sent = UploadArchive::write($tree, $path, ['id' => $id, 'preview' => $preview]);

        return ['path' => $path, 'sha256' => $sent['sha256'], 'size' => $sent['size']];
    }

    private function served(): string
    {
        return (string) file_get_contents($this->home . '/domains/example.com/public_html/index.html');
    }

    /**
     * @param list<string> $arguments
     * @return array{code: int, lines: list<string>}
     */
    private function remote(string $mode, string $action, array $arguments = []): array
    {
        $result = $this->finish($this->start($mode, $action, $arguments));

        return ['code' => $result['code'], 'lines' => array_values(array_filter(explode("\n", $result['output'])))];
    }

    /**
     * Starts one subcommand of the host's script, as `remote()` runs it, without waiting for it.
     *
     * @param list<string> $arguments
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function start(string $mode, string $action, array $arguments = []): array
    {
        $command = ['sh', '-s', '--', $action, 'domains/example.com', 'domains/example.com.uploads', 'public_html', $mode, 'private', ...$arguments];
        $process = proc_open($command, [0 => ['file', self::SCRIPT, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->home, ['HOME' => $this->home, 'PATH' => (string) getenv('PATH')]);
        self::assertIsResource($process);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $run
     * @return array{code: int, output: string}
     */
    private function finish(array $run): array
    {
        $output = (string) stream_get_contents($run['pipes'][1]) . (string) stream_get_contents($run['pipes'][2]);
        fclose($run['pipes'][1]);
        fclose($run['pipes'][2]);

        return ['code' => proc_close($run['process']), 'output' => $output];
    }
}
