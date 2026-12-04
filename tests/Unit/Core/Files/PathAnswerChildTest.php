<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PathAnswerChild;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The question a POSIX child asks of each path.
 *
 * A Mac's SMB client answers the stat and the open of a folder from its cache after the
 * server goes silent, and only the statfs that `opendir()` makes goes to the server, so the
 * Mac's question ends with that statfs.
 */
final class PathAnswerChildTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAMacAsksForTheStatfsEveryOpendirMakesThere(): void
    {
        self::assertSame(PathAnswerChild::MACOS_SCRIPT, PathAnswerChild::posixScriptFor(HostPlatform::MacOs));
        self::assertStringContainsString('true < "$p" && /bin/df -P "$p"', PathAnswerChild::MACOS_SCRIPT);
    }

    public function testLinuxKeepsTheStatAndTheOpen(): void
    {
        self::assertSame(PathAnswerChild::POSIX_SCRIPT, PathAnswerChild::posixScriptFor(HostPlatform::Linux));
        self::assertStringNotContainsString('df', PathAnswerChild::POSIX_SCRIPT);
    }

    /**
     * Each path still gets its line when the folder is missing or `df` fails, because the
     * caller counts lines to know which path it waits on.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheMacScriptPrintsOneLinePerPathWhateverEachAnswers(): void
    {
        $root = $this->createTemporaryDirectory('path-answer-child');
        $command = ['/bin/sh', '-c', PathAnswerChild::MACOS_SCRIPT, 'sh', $root, $root . '/missing', $root];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame("\n\n\n", $output);
    }

    /**
     * The question about a library path's server prints one line per path once its statfs
     * answers, and a missing path answers at once, so the caller counts lines as it does for
     * the other scripts.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheServerQuestionPrintsOneLinePerPathOnceEachAnswers(): void
    {
        $root = $this->createTemporaryDirectory('path-answer-server');
        $command = ['/bin/sh', '-c', PathAnswerChild::POSIX_SERVER_SCRIPT, 'sh', $root, $root . '/missing', $root];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame("\n\n\n", $output);
    }

    /**
     * A Mac has no `findmnt` and no `timeout`, so it finds the share in `/sbin/mount`'s list and
     * connects with `nc -G`. Before this, the Linux question answered every path at once there,
     * and a walk on a silent share waited the old way.
     */
    public function testAMacAsksItsOwnQuestionAboutAServer(): void
    {
        self::assertSame(PathAnswerChild::MACOS_SERVER_SCRIPT, PathAnswerChild::serverScriptFor(HostPlatform::MacOs));
        self::assertSame(PathAnswerChild::POSIX_SERVER_SCRIPT, PathAnswerChild::serverScriptFor(HostPlatform::Linux));
        self::assertStringContainsString('/sbin/mount', PathAnswerChild::MACOS_SERVER_SCRIPT);
        self::assertStringContainsString('/usr/bin/nc -z -G 3', PathAnswerChild::MACOS_SERVER_SCRIPT);
        self::assertStringNotContainsString('findmnt', PathAnswerChild::MACOS_SERVER_SCRIPT);
    }

    /**
     * The Mac's question reads each line of the mount list as macOS prints it, picks the longest
     * mount point that holds the path, and connects to an SMB server on 445 and an NFS server on
     * 2049, a mount point whose name holds a space, " on ", or a parenthesis included. A path on
     * a local disk asks nothing.
     */
    public function testTheMacQuestionFindsEachPathsServerInTheMountList(): void
    {
        $bash = self::bashOrSkip();
        $root = $this->createTemporaryDirectory('path-answer-mac-server');
        $answers = self::macServerRun($bash, $root, ['0'], [
            '/Volumes/Media/Films/A (2001)',
            '/Users/me/My Shows on NAS (old)/Show/Season 1',
            '/Users/me/Movies',
            '/Volumes/Media2/Films',
        ]);

        self::assertSame("\n\n\n\n", $answers['output']);
        self::assertSame(['10.0.0.5:445', '10.0.0.6:2049', 'fd00::7:445'], $answers['connects']);
    }

    /**
     * A connect that fails after 2 s or more is silence, so the path waits with a space a try,
     * and one that is refused at once is an answer, because the host replied.
     */
    public function testTheMacQuestionWaitsWhileTheServerIsSilentAndNotWhenItRefuses(): void
    {
        $bash = self::bashOrSkip();
        $root = $this->createTemporaryDirectory('path-answer-mac-silent');
        $silent = self::macServerRun($bash, $root, ['silent', 'silent', '0'], ['/Volumes/Media/Films']);
        $refused = self::macServerRun($bash, $root, ['1'], ['/Volumes/Media/Films']);

        self::assertSame("  \n", $silent['output']);
        self::assertCount(3, $silent['connects']);
        self::assertSame("\n", $refused['output']);
        self::assertCount(1, $refused['connects']);
    }

    /**
     * Runs the Mac's server question under bash for `$paths`, with a stand-in for `/sbin/mount`
     * that prints a list in macOS's format and one for `nc` that records each connect and answers
     * with the next of `$results`: an exit code, or `silent` for a failure after 2 s. Its
     * arguments are nc's, so `$4` and `$5` are the host and the port.
     *
     * @param non-empty-list<string> $results
     * @param non-empty-list<string> $paths
     * @return array{output: string, connects: list<string>}
     */
    private static function macServerRun(string $bash, string $root, array $results, array $paths): array
    {
        $mounts = $root . '/mounts.txt';
        file_put_contents($mounts, implode("\n", [
            '/dev/disk3s1s1 on / (apfs, sealed, local, read-only, journaled)',
            '/dev/disk3s5 on /System/Volumes/Data (apfs, local, journaled, nobrowse, protect, root data)',
            '//guest:@10.0.0.5/media on /Volumes/Media (smbfs, nodev, nosuid, mounted by me)',
            '10.0.0.6:/srv/shows on /Users/me/My Shows on NAS (old) (nfs, nodev, nosuid, mounted by me)',
            '//me@[fd00::7]/media2 on /Volumes/Media2 (smbfs, nodev, nosuid, mounted by me)',
            '//me@10.0.0.8/other on /Volumes/Media (old) (smbfs, nodev, nosuid, mounted by me)',
        ]) . "\n");
        file_put_contents($root . '/results.txt', implode("\n", $results) . "\n");
        $log = $root . '/connects.txt';
        @unlink($log);
        $fake = 'fake_nc() { echo "$4:$5" >> ' . escapeshellarg($log) . ';'
            . ' r=$(head -n 1 ' . escapeshellarg($root . '/results.txt') . ');'
            . ' tail -n +2 ' . escapeshellarg($root . '/results.txt') . ' > ' . escapeshellarg($root . '/rest.txt') . ';'
            . ' mv ' . escapeshellarg($root . '/rest.txt') . ' ' . escapeshellarg($root . '/results.txt') . ';'
            . ' if [ "$r" = silent ]; then sleep 2; return 1; fi; return "$r"; }; ';
        $script = str_replace(
            ['/sbin/mount', '/usr/bin/nc -z -G 3'],
            ['cat ' . escapeshellarg($mounts), 'fake_nc -z -G 3'],
            PathAnswerChild::MACOS_SERVER_SCRIPT,
        );
        self::assertNotSame(PathAnswerChild::MACOS_SERVER_SCRIPT, $script);
        $process = proc_open([$bash, '-c', $fake . $script, 'sh', ...$paths], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $connects = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
        self::assertIsArray($connects);

        return ['output' => $output, 'connects' => $connects];
    }

    /**
     * An SMB server whose Samba service hangs still accepts a connection, because the kernel
     * completes it before the service would take it, so the Linux question also asks the server
     * to begin an SMB session and waits for its reply. A server that takes connections and never
     * replies is silence until it replies.
     */
    public function testTheLinuxQuestionWaitsOnAnSmbServerThatAcceptsAConnectionAndNeverReplies(): void
    {
        $run = $this->linuxServerRun('silent, then replies');

        self::assertMatchesRegularExpression('/^ +\n$/', $run['output']);
        self::assertStringStartsWith("\x00\x00\x00\x6c\xfeSMB", $run['received']);
    }

    /** A server that replies at once, or closes the connection at once, answers. */
    public function testTheLinuxQuestionTakesAnSmbServersReplyOrItsCloseAsAnAnswer(): void
    {
        self::assertSame("\n", $this->linuxServerRun('replies')['output']);
        self::assertSame("\n", $this->linuxServerRun('closes')['output']);
    }

    /**
     * Runs the Linux question about a path on an SMB share whose server is a listener on this
     * host, with a stand-in for `findmnt` and the listener's port for 445. `$server` is how the
     * listener behaves: it `replies` to each connection with the start of an SMB reply, `closes`
     * each one, or is `silent, then replies`, taking no connection until the question has waited
     * a try and replying from then on.
     *
     * @return array{output: string, received: string}
     */
    private function linuxServerRun(string $server): array
    {
        $bash = self::bashOrSkip(true);
        $root = $this->createTemporaryDirectory('path-answer-linux-server');
        $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertIsResource($listener, (string) $message);
        stream_set_blocking($listener, false);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
        $mounts = $root . '/mounts.txt';
        file_put_contents($mounts, "/ ext4 /dev/sda1\n/media/share cifs //127.0.0.1/library\n");
        $script = str_replace(
            ['findmnt -rn -o TARGET,FSTYPE,SOURCE', 'o=445'],
            ['cat ' . escapeshellarg($mounts), 'o=' . $port],
            PathAnswerChild::POSIX_SERVER_SCRIPT,
        );
        self::assertSame(2, substr_count($script, $mounts) + substr_count($script, 'o=' . $port));
        // The output goes to a file, because a read of a pipe on Windows waits for the child.
        $written = $root . '/output.txt';
        $process = proc_open([$bash, '-c', $script, 'sh', '/media/share/Films'], [1 => ['file', $written, 'w'], 2 => ['file', $root . '/errors.txt', 'w']], $pipes);
        self::assertIsResource($process);
        $output = '';
        $received = '';
        $connections = [];
        $accepting = $server !== 'silent, then replies';
        $deadline = hrtime(true) + 20_000_000_000;
        while (!str_contains($output, "\n") && hrtime(true) < $deadline) {
            $output = (string) file_get_contents($written);
            $accepting = $accepting || str_contains($output, ' ');
            $connection = $accepting ? @stream_socket_accept($listener, 0) : false;
            if ($connection === false) {
                usleep(20_000);
                continue;
            }
            if ($server === 'closes') {
                fclose($connection);
                continue;
            }
            stream_set_timeout($connection, 0, 500_000);
            $received = $received !== '' ? $received : (string) fread($connection, 108);
            @fwrite($connection, "\x00\x00\x00\x40\xfeSMB");
            $connections[] = $connection;
        }
        proc_terminate($process);
        array_map(fclose(...), $connections);
        proc_close($process);
        fclose($listener);

        return ['output' => $output, 'received' => $received];
    }

    private static function bashOrSkip(bool $gitBashOnWindows = false): string
    {
        $bash = ProcessUtils::bashPath();
        if ($bash === '' && $gitBashOnWindows && PHP_OS_FAMILY === 'Windows') {
            // <git>/mingw64/libexec/git-core is three levels below the install, whose bash has
            // `timeout` and connects to `/dev/tcp` as a Linux bash does.
            $exec = trim((string) shell_exec('git --exec-path'));
            $candidate = dirname($exec, 3) . '/bin/bash.exe';
            $bash = $exec !== '' && is_file($candidate) ? $candidate : '';
        }
        if ($bash === '') {
            self::markTestSkipped('The question runs under bash, which this host does not run it with.');
        }

        return $bash;
    }

    /**
     * The child closes what it inherited before it asks anything: every descriptor past 2 under
     * bash, and 3 to 9 under a shell that cannot name a multi-digit one. It then says it has
     * started, before its first path.
     */
    public function testTheChildClosesInheritedDescriptorsBeforeItAsks(): void
    {
        self::assertSame(
            ['/usr/bin/bash', '-c', ProcessUtils::descriptorCleanup('/usr/bin/bash', HostPlatform::Linux) . "printf ' '; " . PathAnswerChild::POSIX_SCRIPT, 'sh'],
            self::prefixOf(PathAnswerChild::posix('/usr/bin/bash', platform: HostPlatform::Linux)),
        );
        self::assertSame(
            ['/bin/sh', '-c', ProcessUtils::descriptorCleanup('', HostPlatform::MacOs) . "printf ' '; " . PathAnswerChild::MACOS_SCRIPT, 'sh'],
            self::prefixOf(PathAnswerChild::posix('/bin/sh', platform: HostPlatform::MacOs)),
        );
    }

    /**
     * A child holds none of the files this process had open while it waits on a share, so a
     * film another thread serves can unmount meanwhile.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testABashChildHoldsNoDescriptorThisProcessHadOpen(): void
    {
        $bash = ProcessUtils::bashPath();
        if ($bash === '') {
            self::markTestSkipped('No bash on this host.');
        }
        $file = $this->createTemporaryFile('path-answer-held', 'held.mkv');
        $handles = [];
        for ($i = 0; $i < 12; $i++) {
            $handle = fopen($file, 'r');
            self::assertIsResource($handle);
            $handles[] = $handle;
        }

        $child = PathAnswerChild::posix($bash, 'for p do ls -l /proc/self/fd; done')->start(['/']);
        self::assertNotNull($child);
        $output = '';
        $deadline = hrtime(true) + 5_000_000_000;
        while (!feof($child['output']) && hrtime(true) < $deadline) {
            $read = [$child['output']];
            $none = null;
            if (@stream_select($read, $none, $none, 0, 50_000) === 1) {
                $output .= (string) fread($child['output'], 65536);
            }
        }
        PathAnswerChild::end([$child]);
        foreach ($handles as $handle) {
            fclose($handle);
        }

        self::assertStringContainsString('/proc/', $output, 'The child listed nothing: ' . $output);
        self::assertStringNotContainsString('held.mkv', $output);
    }

    /** @return list<string> */
    private static function prefixOf(PathAnswerChild $child): array
    {
        $prefix = (new \ReflectionProperty(PathAnswerChild::class, 'prefix'))->getValue($child);
        self::assertIsArray($prefix);

        /** @var list<string> */
        return $prefix;
    }
}
