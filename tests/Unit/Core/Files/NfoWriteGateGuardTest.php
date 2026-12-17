<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Tasks\Contracts\WritesNfoFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * Every change Tabularr makes to the bytes of an NFO file passes {@see \App\Core\Files\NfoWriteGate}, so the
 * setting Allow Tabularr to Write NFO Files also stops code that is added later.
 *
 * Library files are written, moved, and copied through {@see \App\Core\Files\FileTransfer}, which
 * `FileCreationMustUseFileTransferRule` and `FileTransferMustBeUsedRule` hold, and FileTransfer asks the
 * gate, which `FileTransferNfoGateTest` holds. What is left is code that knows of NFO files and changes a
 * file with PHP's own calls, such as `unlink()`, `ftruncate()`, or `fopen()` in a mode that writes. This
 * test fails for each such file under `src/` that is not listed here with the reason it changes no NFO
 * file outside the gate, and for each task that uses the NFO writer without saying it writes NFO files.
 */
#[ReadsFolders('src/Tasks')]
final class NfoWriteGateGuardTest extends TestCase
{
    /** PHP's calls that write, truncate, replace, or delete a file. `fopen()` counts in any mode but reading. */
    private const array WRITING_CALLS = ['unlink', 'file_put_contents', 'ftruncate', 'touch', 'rename', 'copy', 'tempnam', 'fwrite', 'fputs', 'fputcsv', 'symlink', 'link', 'move_uploaded_file', 'fopen'];

    /** A text that says the file knows of NFO files: `NfoDisk`, `readsNfo`, `nfo_files`, `.nfo`, or `NFO`, but not `Info` or `INFO`. */
    private const string KNOWS_NFO = '/(?<![A-Z])Nfo(?![a-z])|(?<![A-Za-z])nfo(?![a-z])|(?<![A-Z])NFO/';

    /** The files that know of NFO files and call one of them, each with the reason it changes no NFO file outside the gate. */
    private const array ALLOWED = [
        'src/Core/Files/FileTransfer.php' => 'It is the engine that every library file goes through, and each of its methods that changes bytes asks the gate first.',
        'src/Nfo/Writing/NfoDisk.php' => 'It asks the gate before anything else, and deletes only the copy in the trash that it made a moment before, when the write it was made for failed.',
        'src/Tasks/Staging/StagedOutputInstaller.php' => 'It moves the NFO file of a split original to the trash through FileTransfer, and deletes only the copies of a join\'s parts that it made in the trash a moment before, which are videos and subtitle files.',
        'src/Tasks/User/Manage/RemoveEmptyTitleFolders.php' => 'It deletes only the files an operating system or a NAS writes by itself, such as Thumbs.db and .DS_Store, and the files in @eaDir and .AppleDouble, from a folder that holds no other file.',
        'src/MediaServer/NfoReads/NfoReadLedger.php' => 'It writes and deletes its own ledger file under the data folder, whose name ends in .ledger.',
        'src/MediaServer/NfoReads/NfoReadLedgers.php' => 'It creates and deletes the ledger files under the data folder, whose names end in .ledger.',
        'src/Backup/BackupStaging.php' => 'It knows the nfo_ tables only by name, to read their path columns in a backup, and copies a backup and its WAL into the staging copy beside the database and deletes only that copy.',
    ];

    public function testNoCodeThatKnowsNfoFilesChangesAFileOutsideTheGate(): void
    {
        $found = [];
        foreach ($this->sourceFiles() as $relative => $code) {
            $calls = self::writingCalls($code);
            if ($calls !== [] && preg_match(self::KNOWS_NFO, $code) === 1) {
                $found[$relative] = $calls;
            }
        }

        $unlisted = array_diff_key($found, self::ALLOWED);
        self::assertSame([], $unlisted, 'Each of these knows of NFO files and changes a file with PHP\'s own calls. Change it through FileTransfer, which asks NfoWriteGate, or list it in ALLOWED with the reason it can change no NFO file.');
        self::assertSame([], array_keys(array_diff_key(self::ALLOWED, $found)), 'An entry of ALLOWED no longer calls any of them, so it goes.');
    }

    /** The rule is seen to catch a file that deletes an NFO file with `unlink()`, and to pass one that only reads one. */
    public function testTheRuleCatchesARawDeleteAndPassesARead(): void
    {
        $deletes = '<?php class NfoCleaner { public function clean(string $nfo): void { @unlink($nfo); } }';
        $truncates = '<?php class NfoEditor { public function empty(string $nfo): void { $h = fopen($nfo, "r+b"); ftruncate($h, 0); } }';
        $writes = '<?php class Foo { /* writes movie.nfo */ public function w(string $p): void { \\file_put_contents($p, "x"); } }';
        $reads = '<?php class NfoPeek { public function peek(string $nfo): void { $h = @fopen($nfo, "rbn"); } private function rename(): void {} public function go(): void { $this->rename(); } }';

        self::assertSame(['unlink'], self::writingCalls($deletes));
        self::assertSame(['fopen', 'ftruncate'], self::writingCalls($truncates));
        self::assertSame(['file_put_contents'], self::writingCalls($writes));
        self::assertSame([], self::writingCalls($reads));
        self::assertSame(1, preg_match(self::KNOWS_NFO, $writes));
        self::assertSame(0, preg_match(self::KNOWS_NFO, '<?php LogLevel::INFO; $mediaInfo; conform();'));
    }

    /**
     * A task that uses the NFO writer says that it writes NFO files, so every door refuses it while the
     * switch is off, and Run Task shows why before a person presses Run.
     */
    public function testEveryTaskThatUsesTheNfoWriterSaysItWritesNfoFiles(): void
    {
        $writers = [];
        foreach ($this->sourceFiles() as $relative => $code) {
            if (str_starts_with($relative, 'src/Tasks/') && preg_match('/^use App\\\\Nfo\\\\Writing\\\\(NfoWriter|NfoDisk|NfoFiller);$/m', $code) === 1) {
                $writers[] = $relative;
            }
        }

        self::assertNotSame([], $writers);
        foreach ($writers as $relative) {
            $class = 'App\\' . str_replace('/', '\\', substr($relative, 4, -4));
            self::assertTrue(is_a($class, WritesNfoFiles::class, true), $relative . ' uses the NFO writer, so it implements WritesNfoFiles.');
        }
    }

    /** @return array<string, string> Each PHP file under `src/`, by its path from the repository root. */
    private function sourceFiles(): array
    {
        $root = dirname(__DIR__, 4);
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * The writing calls the code makes, in order, without repeats. A method of the same name, a call on
     * an object, and a name in a comment are none, and `fopen()` in a mode that only reads is none.
     *
     * @return list<string>
     */
    private static function writingCalls(string $code): array
    {
        $tokens = array_values(array_filter(token_get_all($code), static fn(mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $calls = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $name = strtolower(ltrim($token[1], '\\'));
            $before = $tokens[$index - 1] ?? null;
            $isMember = is_array($before) && in_array($before[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_CONST], true);
            if (!in_array($name, self::WRITING_CALLS, true) || $isMember || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            if ($name === 'fopen' && self::opensToRead($tokens, $index + 2)) {
                continue;
            }
            $calls[$name] = true;
        }

        return array_keys($calls);
    }

    /**
     * Whether the second argument of the call whose arguments start at `$start` is a literal mode that
     * only reads, such as `rb`. A mode that is no literal may write.
     *
     * @param list<mixed> $tokens
     */
    private static function opensToRead(array $tokens, int $start): bool
    {
        $depth = 0;
        for ($index = $start; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            if ($token === '(' || $token === '[') {
                $depth++;
            } elseif ($token === ')' || $token === ']') {
                if ($depth === 0) {
                    return false;
                }
                $depth--;
            } elseif ($token === ',' && $depth === 0) {
                $mode = $tokens[$index + 1] ?? null;

                return is_array($mode) && $mode[0] === T_CONSTANT_ENCAPSED_STRING && is_string($mode[1]) && preg_match('/^r[btne]*$/', trim($mode[1], '\'"')) === 1;
            }
        }

        return false;
    }
}
