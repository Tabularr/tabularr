<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\FileTransfer;
use App\Core\Files\HoldingShare;
use App\Core\Files\MountTable;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use App\Core\Files\TransferFailure;
use App\Core\Files\TransferOptions;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\DirectoryMaker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A copy that fails because the share's server stopped answering says so in whole sentences,
 * with what the person can do, and keeps the system's own text for the log.
 *
 * The errors are the ones PHP reports for a CIFS mount whose server stopped, measured on
 * Debian 13 against Samba, and those Windows gives for a share that went away.
 */
final class FileTransferShareStoppedAnsweringTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $source;

    private string $destinationDir;

    private string $root = '';

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('share-stopped');
        $this->root = $root;
        mkdir($root . '/source');
        $this->destinationDir = $root . '/share/Show';
        mkdir($this->destinationDir, 0777, true);
        $this->source = $root . '/source/Show - S01E01.mkv';
        file_put_contents($this->source, str_repeat('x', 3000));
    }

    /** @return iterable<string, array{string}> */
    public static function lostShareErrors(): iterable
    {
        yield 'CIFS on Linux' => ['fwrite(): Write of 3000 bytes failed with errno=112 Host is down'];
        yield 'a server that is gone from the network' => ['fwrite(): Write of 3000 bytes failed with errno=113 No route to host'];
        yield 'a connection the server dropped' => ['fwrite(): Write of 3000 bytes failed with errno=104 Connection reset by peer'];
        yield 'Windows' => ['fwrite(): Write of 3000 bytes failed with errno=22 The specified network name is no longer available. (code: 64)'];
    }

    #[DataProvider('lostShareErrors')]
    public function testAShareThatStoppedAnsweringIsNamedInWholeSentences(string $error): void
    {
        $destination = $this->destinationDir . '/Show - S01E01.mkv';

        $result = $this->failingWith($error)->move($this->source, $destination, TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ShareStoppedAnswering, $result->getFailureReason());
        $lines = explode("\n", $result->getMessage(), 2);
        self::assertSame(
            'The share that holds ' . $this->destinationDir . ' stopped answering during the copy, so the file was not copied there, and the original is untouched. '
            . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again, which removes the partial copy and copies the file again.',
            $lines[0],
        );
        self::assertStringContainsString($error, $lines[1] ?? '', 'the system\'s own text stays for the log');
        self::assertFileExists($this->source);
        self::assertFileDoesNotExist($destination);
    }

    /** An install hop's source is a task's output, so the sentence makes no claim about an original. */
    public function testTheInstallHopSaysNothingAboutTheOriginal(): void
    {
        $result = $this->failingWith('fwrite(): Write of 3000 bytes failed with errno=112 Host is down')
            ->move($this->source, $this->destinationDir . '/Show - S01E01.mkv', TransferOptions::labeled(TransferOptions::INSTALL_LABEL));

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ShareStoppedAnswering, $result->getFailureReason());
        self::assertStringStartsWith('The share that holds ' . $this->destinationDir . ' stopped answering during the copy, so the file was not copied there. Check that', $result->getMessage());
    }

    /** A disk that fails on its own is no share that stopped answering, so its failure keeps its own words. */
    public function testAFailureThatNamesNoLostShareKeepsItsOwnWords(): void
    {
        $result = $this->failingWith('fwrite(): Write of 3000 bytes failed with errno=5 Input/output error')
            ->move($this->source, $this->destinationDir . '/Show - S01E01.mkv', TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertNull($result->getFailureReason());
        self::assertStringStartsWith('move-task: failed to copy', $result->getMessage());
    }

    /**
     * A file and a folder can be named for the very words a lost share gives, and a copy of one
     * that fails on a disk of the computer itself keeps the system's words and blames no share.
     */
    public function testAFileNamedForTheWordsOfALostShareKeepsTheSystemsWords(): void
    {
        $folder = $this->root . '/share/Host is down';
        mkdir($folder);
        $source = $this->root . '/source/Connection refused.mkv';
        file_put_contents($source, str_repeat('x', 3000));

        $result = $this->failingWith('fwrite(): Write of 3000 bytes failed with errno=5 Input/output error')
            ->move($source, $folder . '/Connection refused.mkv', TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertNull($result->getFailureReason());
        self::assertStringStartsWith('move-task: failed to copy', $result->getMessage());
    }

    /**
     * A destination folder on a share whose server stopped does not open, so creating it fails
     * with the same error, which is what the third file of a move to that share met on the guest.
     */
    public function testAFolderOnAShareThatStoppedAnsweringIsNamedInWholeSentences(): void
    {
        $folder = $this->destinationDir . '/Season 02';
        $transfer = FileTransferFactory::sameDeviceMakingFoldersWith(new DirectoryMaker(static fn(string $directory): string => 'Host is down'));

        $result = $transfer->createDirectory($folder);

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ShareStoppedAnswering, $result->getFailureReason());
        $lines = explode("\n", $result->getMessage(), 2);
        self::assertSame(
            'The share that holds ' . $folder . ' stopped answering, so the folder could not be opened or created there. '
            . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again.',
            $lines[0],
        );
        self::assertStringContainsString('Host is down', $lines[1] ?? '');
    }

    /**
     * Windows reports a folder it could not make on a share whose server stopped as "Invalid
     * argument", measured on Windows 11 against Samba 4.22 on 2026-11-27, so the share itself is
     * asked, and the sentence names it.
     */
    public function testAFolderThatFailsWithOrdinaryWordsOnAShareThatDoesNotAnswerNamesTheShare(): void
    {
        $folder = $this->destinationDir . '/Season 02';
        $transfer = FileTransferFactory::sameDeviceMakingFoldersWith(
            new DirectoryMaker(static fn(string $directory): string => 'the system refused it: Invalid argument'),
            $this->shareAt($this->root . '/share', answers: false),
        );

        $result = $transfer->createDirectory($folder);

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ShareStoppedAnswering, $result->getFailureReason());
        $lines = explode("\n", $result->getMessage(), 2);
        self::assertSame(
            'The share ' . $this->root . '/share does not answer, so the folder ' . $folder . ' could not be opened or created on it. '
            . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again.',
            $lines[0],
        );
        self::assertStringContainsString('Invalid argument', $lines[1] ?? '', 'the system\'s own text stays for the log');
    }

    /** A share that answers keeps the system's words, because then the folder itself is the trouble. */
    public function testAFolderThatFailsOnAShareThatAnswersKeepsItsOwnWords(): void
    {
        $transfer = FileTransferFactory::sameDeviceMakingFoldersWith(
            new DirectoryMaker(static fn(string $directory): string => 'the system refused it: Invalid argument'),
            $this->shareAt($this->root . '/share', answers: true),
        );

        $result = $transfer->createDirectory($this->destinationDir . '/Season 02');

        self::assertTrue($result->isFailure());
        self::assertNull($result->getFailureReason());
        self::assertStringStartsWith('Could not create the folder', $result->getMessage());
    }

    /** An error that already says a share went away names the share without asking it. */
    public function testAFolderOnAKnownShareThatStoppedAnsweringNamesTheShare(): void
    {
        $folder = $this->destinationDir . '/Season 02';
        $transfer = FileTransferFactory::sameDeviceMakingFoldersWith(
            new DirectoryMaker(static fn(string $directory): string => 'Host is down'),
            $this->shareAt($this->root . '/share', answers: true),
        );

        $result = $transfer->createDirectory($folder);

        self::assertSame(TransferFailure::ShareStoppedAnswering, $result->getFailureReason());
        self::assertStringStartsWith('The share ' . $this->root . '/share does not answer, so the folder ' . $folder . ' could not be opened', $result->getMessage());
    }

    /**
     * A copy to a share whose server stopped fails on Windows with "No such file or directory",
     * and one from it with "stat failed", which are the words of a missing file.
     *
     * @return iterable<string, array{string}>
     */
    public static function ordinaryErrorsOfAShareThatWentAway(): iterable
    {
        yield 'a staging file Windows would not open' => ['fopen(): Failed to open stream: No such file or directory'];
        yield 'a size Windows would not read' => ['filesize(): stat failed'];
    }

    #[DataProvider('ordinaryErrorsOfAShareThatWentAway')]
    public function testACopyThatFailsWithOrdinaryWordsOnAShareThatDoesNotAnswerNamesTheShare(string $error): void
    {
        $destination = $this->destinationDir . '/Show - S01E01.mkv';

        $result = $this->failingWith($error, $this->shareAt($this->root . '/share', answers: false))
            ->move($this->source, $destination, TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ShareStoppedAnswering, $result->getFailureReason());
        $lines = explode("\n", $result->getMessage(), 2);
        self::assertSame(
            'The share ' . $this->root . '/share stopped answering during the copy, so the file was not copied to ' . $this->destinationDir . ', and the original is untouched. '
            . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again, which removes the partial copy and copies the file again.',
            $lines[0],
        );
        self::assertStringContainsString($error, $lines[1] ?? '');
        self::assertFileExists($this->source);
        self::assertFileDoesNotExist($destination);
    }

    #[DataProvider('ordinaryErrorsOfAShareThatWentAway')]
    public function testACopyThatFailsOnAShareThatAnswersKeepsItsOwnWords(string $error): void
    {
        $result = $this->failingWith($error, $this->shareAt($this->root . '/share', answers: true))
            ->move($this->source, $this->destinationDir . '/Show - S01E01.mkv', TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertNull($result->getFailureReason());
        self::assertStringStartsWith('move-task: failed to copy', $result->getMessage());
    }

    private function failingWith(string $error, ?HoldingShare $share = null): FileTransfer
    {
        return FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use ($error): false {
            @trigger_error($error, E_USER_WARNING);

            return false;
        }, $share);
    }

    /** A share mounted at `$mountPoint`, as a Linux mount table lists it, that answers or does not. */
    private function shareAt(string $mountPoint, bool $answers): HoldingShare
    {
        $mounts = $this->root . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n//nas/share " . $mountPoint . " cifs rw 0 0\n");
        $table = new MountTable($mounts);
        $probe = new class ($answers) implements PathAnswerProbe {
            public function __construct(private readonly bool $answers) {}

            public function await(array $paths, float $patienceSeconds, \Closure $onSilence, float $startSeconds = SettingsRegistry::CHILD_START_SECONDS): PathAnswers
            {
                return $this->answers ? PathAnswers::answered() : PathAnswers::silent($paths);
            }
        };

        return new HoldingShare(
            new NetworkShareLookup($table, HostPlatform::Linux),
            $table,
            HostPlatform::Linux,
            static fn(): PathAnswerProbe => $probe,
            static fn(string $root): bool => $answers,
        );
    }
}
