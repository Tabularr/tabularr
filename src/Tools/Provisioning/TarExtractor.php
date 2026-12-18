<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * Extraction with the system's own `tar`, on Linux and macOS.
 *
 * Every Linux and macOS system Tabularr runs on has a `tar`, and the downloads this catalog
 * offers there are a `.tar.gz` or a `.tar.bz2` for Linux and a `.zip` or a `.tar.bz2` for macOS.
 * GNU tar reads the compression of an archive from the file itself and runs the `bzip2` program
 * for a `.tar.bz2`, which a minimal Linux may lack, and macOS's tar, which is bsdtar, reads all of
 * them on its own, so one command line extracts each. Neither the development PHP nor the shipped runtime loads `ext-zip`,
 * and `PharData` would hold the archive in memory, so the system's program does it, as
 * {@see SevenZipExtractor} does on Windows.
 *
 * It drives `proc_open()` directly for the reason {@see SevenZipExtractor} gives: it has to work
 * from `bin/install-tool.php`, before any container exists. The argv is built with
 * {@see CommandLine}, so no shell reads it.
 */
final class TarExtractor implements ArchiveExtractor
{
    /** @param string $binary The `tar` program, found on PATH unless a test names another. */
    public function __construct(private readonly string $binary = 'tar') {}

    public function extract(string $archivePath, string $destinationDir): Result
    {
        if (!is_file($archivePath)) {
            return Result::fileNotFoundFailure('Archive to extract does not exist: ' . LogText::path($archivePath));
        }

        // `-x -f` extracts with the archive's own folders, and `-C` puts them in the destination.
        // `--no-same-owner` is left out, because macOS's tar does not know it and an unprivileged
        // extraction never takes the archive's owner anyway.
        $command = CommandLine::create($this->binary)->with('-x', '-f', $archivePath, '-C', $destinationDir);

        // Both streams share one pipe, as SevenZipExtractor's do, so neither can fill and stall
        // the other.
        $descriptors = [1 => ['redirect', 2], 2 => ['pipe', 'w']];
        $pipes = [];
        // @phpstan-ignore argument.type (the proc_open stub types a descriptor as list<string>, and PHP requires an int redirect target)
        $process = @proc_open($command->argv(), $descriptors, $pipes);
        if (!is_resource($process)) {
            return Result::commandFailure("Could not start the extractor: {$command->render()}");
        }

        $output = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            return self::failure($archivePath, $exitCode, $output);
        }

        return Result::success('Extracted ' . LogText::path($archivePath));
    }

    /**
     * The failure of a tar run that ended with `$exitCode` and said `$output`. GNU tar names the
     * program it could not start, so a `.bz2` download on a system without bzip2 is answered with
     * what to install, which is all the person can act on, and tar's own words go to the log as
     * the failure's cause. Any other failure keeps tar's exit code and words, because only they
     * say what went wrong.
     *
     * @return Result<never>
     */
    public static function failure(string $archivePath, int $exitCode, string $output): Result
    {
        $detail = trim($output);
        $tarSaid = Result::commandFailure(
            'Extracting ' . LogText::path($archivePath) . ' failed (tar exit ' . $exitCode . ')'
            . ($detail === '' ? '.' : ": {$detail}"),
        );
        if (!str_contains($detail, 'bzip2') || !str_ends_with(strtolower($archivePath), '.bz2')) {
            return $tarSaid;
        }

        return Result::commandFailure(
            'This system has no bzip2 program, which unpacks this download, so install bzip2 with the system\'s package manager and install the tool again.',
        )->withCause($tarSaid);
    }
}
