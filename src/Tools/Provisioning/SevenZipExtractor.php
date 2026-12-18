<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * Extraction via the bundled `7za.exe`.
 *
 * Two of the three upstream artifacts are `.7z`, which PHP cannot read, and taking the
 * `.zip` alternatives where they exist would turn a 68 MB install of all three into a
 * 204 MB one. A 7-Zip binary therefore ships anyway, and it handles the single `.zip` too,
 * so there is one code path rather than a second one through `ZipArchive`. Neither the dev
 * PHP nor the shipped FrankenPHP bundle loads `ext-zip`.
 *
 * `7za.exe` is the standalone console build from the 7-Zip Extra package, LGPL plus BSD-3
 * for parts, and its `License.txt` ships beside it. `build-installer.ps1` stages it into
 * `<program root>/runtime/7zip/`.
 *
 * This drives `proc_open()` directly rather than {@see \App\Core\Process\CommandRunner},
 * which needs a logger and a `ToolAvailability` from the container. This class has to work
 * from `bin/install-tool.php`, which runs during installation before config.json, the
 * database or any container exists. The argv is still built with {@see CommandLine}, so
 * `proc_open()` receives an array and no quoting is performed or required.
 */
final class SevenZipExtractor implements ArchiveExtractor
{
    /**
     * Environment override for the binary's location.
     *
     * Exists for the test suite and for running the CLI out of a source checkout, where
     * nothing has been staged into `runtime/`. It is not a supported deployment knob,
     * because the shipped layout is fixed by the build script.
     */
    public const string BINARY_ENV = 'TABULARR_7ZA';

    public function __construct(private readonly ?string $binaryPath = null) {}

    public function extract(string $archivePath, string $destinationDir): Result
    {
        $binary = $this->binary();
        if ($binary === null) {
            return Result::dependencyFailure(
                'The bundled 7-Zip extractor (7za.exe) was not found, so downloaded archives cannot be unpacked. '
                . 'Expected it under runtime/7zip/ in the installation folder.',
            );
        }

        if (!is_file($archivePath)) {
            return Result::fileNotFoundFailure("Archive to extract does not exist: " . LogText::path($archivePath));
        }

        // A compressed tar is two archives to 7-Zip: the first pass leaves the tar beside the
        // download, and the second unpacks the tar, which is then deleted.
        if (preg_match('/\.tar\.(bz2|gz|xz)$/i', $archivePath) === 1) {
            $tarFolder = dirname($archivePath);
            $unpacked = $this->run($binary, $archivePath, $tarFolder);
            if ($unpacked->isFailure()) {
                return $unpacked;
            }
            $tar = $tarFolder . DIRECTORY_SEPARATOR . (string) preg_replace('/\.(bz2|gz|xz)$/i', '', basename($archivePath));
            if (!is_file($tar)) {
                return Result::fileNotFoundFailure('7-Zip left no tar where it unpacked ' . LogText::path($archivePath) . '.');
            }
            $extracted = $this->run($binary, $tar, $destinationDir);
            @unlink($tar);

            return $extracted;
        }

        return $this->run($binary, $archivePath, $destinationDir);
    }

    /** @return Result<null> */
    private function run(string $binary, string $archivePath, string $destinationDir): Result
    {
        // `x` keeps the archive's directory structure, where `e` would flatten it and
        // strand every DLL beside a binary that expects it one level up. `-y` answers the
        // overwrite prompt a non-interactive process would hang on. `-bso0 -bsp0` silence
        // the file list and the progress redraw, leaving warnings and errors on the streams.
        $command = CommandLine::create($binary)
            ->with('x', $archivePath, '-o' . $destinationDir, '-y', '-bso0', '-bsp0');

        // Both streams share one pipe. With two, reading one to EOF before the other
        // deadlocks once the unread one outgrows its buffer, 4 KB on Windows, and a corrupt
        // archive prints an error per entry on stderr. The two cannot be read together
        // either, because stream_set_blocking() fails on a Windows proc_open() pipe.
        // `-bso0` leaves 7-Zip's errors as the only text it prints, so nothing is lost by
        // merging them.
        $descriptors = [1 => ['redirect', 2], 2 => ['pipe', 'w']];
        $pipes = [];

        // The argv array form bypasses the shell on Windows, which is the only way a path
        // containing `%` or `!` survives. cmd.exe eats both.
        // @phpstan-ignore argument.type (the proc_open stub types a descriptor as list<string>, and PHP requires an int redirect target)
        $process = @proc_open($command->argv(), $descriptors, $pipes);
        if (!is_resource($process)) {
            return Result::commandFailure("Could not start the extractor: {$command->render()}");
        }

        // Read to EOF before waiting, because a child blocked on a full pipe never exits.
        $output = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            // 7-Zip's own diagnosis carries more than the exit code, where 2 covers
            // everything from a truncated archive to an unwritable destination.
            $detail = trim($output);

            return Result::commandFailure(
                "Extracting " . LogText::path($archivePath) . " failed (7-Zip exit " . $exitCode . ")"
                . ($detail === '' ? '.' : ": {$detail}"),
            );
        }

        return Result::success("Extracted " . LogText::path($archivePath));
    }

    /**
     * The extractor binary, or null when it is not where it should be.
     *
     * Resolved per call rather than in the constructor, so a missing binary is reported by
     * the operation that needed it with a message naming what could not be unpacked. A
     * constructor would report it at container build time, on every request that will never
     * install anything.
     */
    private function binary(): ?string
    {
        // An explicitly constructed path is used as given, with no fallback, which is the
        // rule ToolLocator applies to configured tool paths. Falling through to the
        // environment or the shipped copy would mean a caller that named a binary got a
        // different one, and the run would succeed while proving nothing about the binary
        // it asked for.
        if ($this->binaryPath !== null) {
            return is_file($this->binaryPath) ? $this->binaryPath : null;
        }

        foreach ($this->candidates() as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function candidates(): array
    {
        $candidates = [];

        $fromEnv = getenv(self::BINARY_ENV);
        if (is_string($fromEnv) && $fromEnv !== '') {
            $candidates[] = $fromEnv;
        }

        $candidates[] = AppDataRoot::programRoot() . DIRECTORY_SEPARATOR . 'runtime'
            . DIRECTORY_SEPARATOR . '7zip' . DIRECTORY_SEPARATOR . '7za.exe';

        return $candidates;
    }
}
