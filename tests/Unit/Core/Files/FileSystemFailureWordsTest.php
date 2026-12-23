<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileSystemFailureWords;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The transfer engine's failures read on an Events row in plain words: what the file system did,
 * and the folder or file it did it to, never the engine's step name or the system call.
 */
final class FileSystemFailureWordsTest extends TestCase
{
    /**
     * Each form the engine writes a failure in, with the system's reasons it passes on from Linux
     * and from Windows, and the sentence its Events row shows.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function engineFailures(): iterable
    {
        yield 'staging folder on a read-only drive' => [
            'archive-original: could not create the staging folder /srv/trash2/AcceptStagedOutput/Film (2020)/.tmp-tabularr. Could not create the folder /srv/trash2/AcceptStagedOutput/Film (2020)/.tmp-tabularr, because the system refused it: mkdir(): Read-only file system.',
            'The drive that holds the folder /srv/trash2/AcceptStagedOutput/Film (2020) is read-only.',
        ];
        yield 'staging folder where writing is not allowed' => [
            'trash: could not create the staging folder /srv/trash/MoveToTrash/.tmp-tabularr. Could not create the folder /srv/trash/MoveToTrash/.tmp-tabularr, because the system refused it: mkdir(): Permission denied.',
            'Tabularr is not allowed to write in the folder /srv/trash/MoveToTrash.',
        ];
        yield 'a folder on a full drive' => [
            'Could not create the folder /srv/trash/MoveToTrash/Film (2020), because the system refused it: mkdir(): No space left on device.',
            'The drive that holds the folder /srv/trash/MoveToTrash/Film (2020) is full.',
        ];
        yield 'a folder whose parent is gone' => [
            'Could not create the folder /srv/trash/MoveToTrash/Film (2020), because the system refused it: mkdir(): No such file or directory.',
            'The folder that would hold the folder /srv/trash/MoveToTrash/Film (2020) is no longer there.',
        ];
        yield 'a rename refused on an immutable folder' => [
            'install: rename failed on one filesystem: /media/Movies/Back to the Future (1985)/.tmp/out.mkv to /media/Movies/Back to the Future (1985)/Back to the Future (1985).mkv (rename(/media/Movies/Back to the Future (1985)/.tmp/out.mkv,/media/Movies/Back to the Future (1985)/Back to the Future (1985).mkv): Operation not permitted).',
            'Tabularr is not allowed to move the file /media/Movies/Back to the Future (1985)/.tmp/out.mkv to the folder /media/Movies/Back to the Future (1985).',
        ];
        yield 'a rename on Windows refused by a program that holds the file' => [
            'rename: rename failed: C:\\Media\\Film (2020)\\Film (2020).mkv to C:\\Media\\Film (2020)\\Film.mkv (rename(C:\\Media\\Film (2020)\\Film (2020).mkv,C:\\Media\\Film (2020)\\Film.mkv): The process cannot access the file because it is being used by another process (code: 32)).',
            'Another program is using the file C:\\Media\\Film (2020)\\Film (2020).mkv.',
        ];
        yield 'a rename on Windows that is denied' => [
            'trash: rename failed on one filesystem: C:\\Media\\Film.mkv to C:\\Media\\.trash\\Film.mkv.trashed (rename(C:\\Media\\Film.mkv,C:\\Media\\.trash\\Film.mkv.trashed): Access is denied (code: 5)).',
            'Tabularr is not allowed to move the file C:\\Media\\Film.mkv to the folder C:\\Media\\.trash.',
        ];
        yield 'a rename onto a share that stopped answering' => [
            'trash: rename failed on one filesystem: /mnt/nas/Film.mkv to /mnt/nas/.trash/Film.mkv.trashed (rename(/mnt/nas/Film.mkv,/mnt/nas/.trash/Film.mkv.trashed): Stale file handle).',
            'The share that holds the folder /mnt/nas/.trash stopped answering.',
        ];
        yield 'a rename the system gives an unknown reason for' => [
            'install: rename failed: /a/b.mkv to /a/c.mkv (rename(/a/b.mkv,/a/c.mkv): Value too large for defined data type).',
            'Tabularr could not move the file /a/b.mkv to the folder /a. The system said: Value too large for defined data type.',
        ];
        yield 'a write that could not take its name' => [
            'nfo: could not rename /m/F/.tmp/movie.nfo.x to /m/F/movie.nfo (rename(/m/F/.tmp/movie.nfo.x,/m/F/movie.nfo): Read-only file system).',
            'The drive that holds the folder /m/F is read-only.',
        ];
        yield 'a copy to a full drive after its tries' => [
            'trash: failed to copy /mnt/a/Film.mkv to /mnt/b/.trash/Film.mkv.trashed after 3 attempts: fwrite(): No space left on device.',
            'The drive that holds the folder /mnt/b/.trash is full.',
        ];
        yield 'a folder of Linux that holds a file with a backslash in its name' => [
            'nfo: could not rename /m/F/.tmp/x to /m/F/AC\\DC.nfo (rename(/m/F/.tmp/x,/m/F/AC\\DC.nfo): Read-only file system).',
            'The drive that holds the folder /m/F is read-only.',
        ];
        yield 'a delete that is not allowed' => [
            'file-cleanup: could not delete /m/F/old.srt (unlink(/m/F/old.srt): Permission denied).',
            'Tabularr is not allowed to delete the file /m/F/old.srt.',
        ];
        yield 'a source left after its copy' => [
            'trash: copied /mnt/a/Film.mkv to /mnt/b/Film.mkv but could not remove the source (unlink(/mnt/a/Film.mkv): Read-only file system).',
            'The file /mnt/a/Film.mkv was copied to /mnt/b/Film.mkv, but it could not be removed from its folder. The drive that holds the file /mnt/a/Film.mkv is read-only.',
        ];
        yield 'a destination folder that is gone' => [
            'install: destination folder does not exist: /m/Film (2020)',
            'The folder /m/Film (2020) is no longer there.',
        ];
        yield 'a destination that is taken, with the engine\'s own last sentence' => [
            'install: destination already exists: /m/Film (2020)/Film (2020).mkv. The original is untouched.',
            'A file already exists at /m/Film (2020)/Film (2020).mkv. The original is untouched.',
        ];
        yield 'a copy that did not arrive whole' => [
            'trash: the copy at /mnt/b/Film.mkv is not complete.',
            'The copy at /mnt/b/Film.mkv did not arrive whole.',
        ];
        yield 'a source that changed under its copy' => [
            'trash: /mnt/a/Film.mkv changed after it was copied to /mnt/b/Film.mkv: its size changed.',
            'The file /mnt/a/Film.mkv changed while it was copied, so it stays.',
        ];
        yield 'a copy that does not match' => [
            'trash: /mnt/b/Film.mkv does not hold the bytes of /mnt/a/Film.mkv, so both stay.',
            'The copy at /mnt/b/Film.mkv does not match the file /mnt/a/Film.mkv, so both stay.',
        ];
        yield 'a name past the drive\'s limit' => [
            'install: the name Film.mkv is 300 bytes, past the 255 a file name can hold, so nothing was written to /m/F.',
            'The file name Film.mkv is too long for the drive that holds /m/F.',
        ];
    }

    /**
     * The warnings and errors the engine logs on its own, each of which makes an Events row.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function engineWarnings(): iterable
    {
        yield 'a copy that is tried again' => [
            'trash: copy attempt 1 of 3 failed for /mnt/a/Film.mkv to /mnt/b/.trash/Film.mkv.trashed (fwrite(): Input/output error); retrying.',
            'Tabularr tries again to copy the file /mnt/a/Film.mkv, because try 1 of 3 failed. The drive that holds the folder /mnt/b/.trash reported an error while it read or wrote.',
        ];
        yield 'a copy that took more than one try' => [
            'trash: stream-copy /mnt/a/Film.mkv to /mnt/b/.trash/Film.mkv.trashed (734003200 bytes, attempt 2, verified full-hash, 61234 ms, same device: no).',
            'The file /mnt/a/Film.mkv was copied to /mnt/b/.trash/Film.mkv.trashed on try 2, because the tries before it failed.',
        ];
        yield 'a staging name left beside its file' => [
            'The staging name /m/F/.tmp/F.mkv.x1 stayed after the copy took the name /m/F/F.mkv (unlink(/m/F/.tmp/F.mkv.x1): Permission denied). It is a second name of that file, and Clean Up Tabularr Data removes it.',
            NameMark::fromStars('The file /m/F/F.mkv also has the name /m/F/.tmp/F.mkv.x1, which *Clean Up Tabularr Data* removes.'),
        ];
        yield 'an install whose original stayed in the trash' => [
            'Failed to install the new version AND could not restore the original from trash: original=/m/F/F.mkv trash=/m/.trash/F.mkv.trashed temp=/m/F/.tmp/o.mkv newVersion=/m/F/F.mkv.',
            'The new version of /m/F/F.mkv could not be put in place, and the original could not be brought back from the trash, where it is at /m/.trash/F.mkv.trashed.',
        ];
        yield 'a source left after a verified copy took its place' => [
            'install: /m/F/F.mkv was replaced by a verified copy of /mnt/s/o.mkv, but the source could not be removed (Read-only file system). The destination is correct; the source is a leftover duplicate.',
            'The file /mnt/s/o.mkv was copied to /m/F/F.mkv, but it could not be removed from its folder. The drive that holds the file /mnt/s/o.mkv is read-only.',
        ];
    }

    /**
     * A folder Tabularr found it cannot write, in the sentence a trash, backup, working, or
     * transcode folder check writes with the system's reason, and the sentence its Events row
     * shows, which keeps what follows the reason.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function folderChecks(): iterable
    {
        yield 'a trash folder on a read-only drive' => [
            'The trash folder cannot be written: /srv/trash2: Failed to open stream: Read-only file system. Nothing can be moved to the trash until that is fixed.',
            'The trash folder /srv/trash2 is read-only. Nothing can be moved to the trash until that is fixed.',
        ];
        yield 'a trash folder Tabularr is not allowed to write in' => [
            'The trash folder cannot be written: /srv/trash: Permission denied. Nothing can be moved to the trash until that is fixed.',
            'Tabularr is not allowed to write in the trash folder /srv/trash. Nothing can be moved to the trash until that is fixed.',
        ];
        yield 'a library\'s trash folder on a full drive' => [
            'The trash folder in /media/Movies cannot be written: No space left on device. Fix the ownership and permissions, or set a trash folder under Settings → Trash.',
            'The drive that holds the trash folder in /media/Movies is full. Fix the ownership and permissions, or set a trash folder under Settings → Trash.',
        ];
        yield 'a backup folder on Windows that is denied' => [
            'The backup folder cannot be written: D:\\Backups: Access is denied. No backup can be created until that is fixed.',
            'Tabularr is not allowed to write in the backup folder D:\\Backups. No backup can be created until that is fixed.',
        ];
        yield 'a working folder the system gives an unknown reason for' => [
            'The working folder cannot be written: /srv/work: Failed to open stream: Something odd happened. A task that produces a file has nowhere to put it.',
            'The working folder cannot be written: /srv/work: Something odd happened. A task that produces a file has nowhere to put it.',
        ];
        yield 'a folder whose reason Tabularr wrote itself' => [
            'The trash folder cannot be written: D:\\Trash: Windows does not let Tabularr open this folder or a folder above it. Nothing can be moved to the trash until that is fixed.',
            'The trash folder cannot be written: D:\\Trash: Windows does not let Tabularr open this folder or a folder above it. Nothing can be moved to the trash until that is fixed.',
        ];
        yield 'an app folder the startup check found read-only' => [
            'Tabularr cannot write to its folder /srv/trash2: Failed to open stream: Read-only file system.',
            'Tabularr cannot write to its folder /srv/trash2, because the folder is read-only.',
        ];
        yield 'an app folder on Windows the service is denied, with Setup\'s fix after it' => [
            'Tabularr cannot write to its folder C:\\ProgramData\\Tabularr\\logs: Failed to open stream: Permission denied. Run Setup again to give the service its folders.',
            'Tabularr cannot write to its folder C:\\ProgramData\\Tabularr\\logs, because it is not allowed to. Run Setup again to give the service its folders.',
        ];
        yield 'an app folder on a full drive' => [
            'Tabularr cannot write to its folder /var/lib/tabularr/temp: No space left on device.',
            'Tabularr cannot write to its folder /var/lib/tabularr/temp, because its drive is full.',
        ];
        yield 'a folder whose path holds a colon and a space' => [
            'The trash folder cannot be written: /srv/a: b: Permission denied. Nothing can be moved to the trash until that is fixed.',
            'Tabularr is not allowed to write in the trash folder /srv/a: b. Nothing can be moved to the trash until that is fixed.',
        ];
    }

    #[DataProvider('folderChecks')]
    public function testAFolderTabularrCannotWriteNamesTheReasonInPlainWords(string $check, string $plain): void
    {
        self::assertSame($plain, FileSystemFailureWords::inText($check));
    }

    #[DataProvider('engineWarnings')]
    public function testEachEngineWarningReadsInPlainWords(string $engine, string $plain): void
    {
        self::assertSame($plain, FileSystemFailureWords::plain($engine));
    }

    #[DataProvider('engineFailures')]
    public function testEachEngineFailureReadsInPlainWords(string $engine, string $plain): void
    {
        self::assertSame($plain, FileSystemFailureWords::plain($engine));
    }

    /** Text a person reads already, and text of no engine form, is left to the caller as it is. */
    #[\PHPUnit\Framework\Attributes\TestWith(['The trash could not take a file that Accept moves there.'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Lab Radarr did not answer.'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Back to the Future (1985): rename the file to match.'])]
    public function testTextOfNoEngineFormIsLeft(string $text): void
    {
        self::assertNull(FileSystemFailureWords::plain($text));
    }

    /**
     * A failure a sentence for a person leads into, as an installer writes "The output was not
     * installed..." before the engine's words, keeps that sentence and says the rest plainly.
     */
    public function testAnEngineFailureAfterAPersonsSentenceIsSaidPlainly(): void
    {
        self::assertSame(
            'The output was not installed, and the original stays where it is. Tabularr is not allowed to move the file /m/F/.tmp/o.mkv to the folder /m/F.',
            FileSystemFailureWords::inText('The output was not installed, and the original stays where it is. install: rename failed on one filesystem: /m/F/.tmp/o.mkv to /m/F/F.mkv (rename(/m/F/.tmp/o.mkv,/m/F/F.mkv): Operation not permitted).'),
        );
        self::assertSame(
            'The drive that holds the folder /m/.trash is read-only.',
            FileSystemFailureWords::inText('/m/F.mkv: archive-original: rename failed: /m/F.mkv to /m/.trash/F.mkv (rename(/m/F.mkv,/m/.trash/F.mkv): Read-only file system).'),
        );
        self::assertSame('Lab Radarr did not answer.', FileSystemFailureWords::inText('Lab Radarr did not answer.'));
    }
}
