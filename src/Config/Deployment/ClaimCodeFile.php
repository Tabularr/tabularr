<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use Closure;

/**
 * The one-time claim code a fresh install waits for, kept in a file in the data root.
 *
 * The install is unclaimed while the file exists. `bin/provision.php` mints it only when it
 * creates config.json, so an upgraded install never has one. Entering the code deletes it.
 * The file is 0600 and belongs to the account that runs provisioning, which is the server's
 * own account, so only that account and administrators can read the code.
 *
 * It stays extension-free, because provisioning runs on a bare bundle with no php.ini.
 */
final class ClaimCodeFile
{
    /** Thirty-two symbols with no 0, 1, I or O, so a code read aloud or retyped survives. */
    private const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** Sixteen symbols of five bits each, 80 bits in all. */
    private const int LENGTH = 16;

    /** The code is shown in groups of this many symbols. */
    private const int GROUP = 4;

    private readonly Closure $byteSource;

    /**
     * @param (Closure(positive-int): non-empty-string)|null $byteSource the randomness
     *        source, defaulting to `random_bytes`. A test passes one to be deterministic.
     */
    public function __construct(
        private readonly string $path,
        ?Closure $byteSource = null,
    ) {
        $this->byteSource = $byteSource ?? random_bytes(...);
    }

    /** The claim code file of the active data root. */
    public static function atDataRoot(): self
    {
        return new self(AppDataRoot::claimCodePath());
    }

    /** The file that holds the code. */
    public function path(): string
    {
        return $this->path;
    }

    /** Whether this install still waits to be claimed. */
    public function isPending(): bool
    {
        clearstatcache(true, $this->path);

        return is_file($this->path);
    }

    /**
     * Create the file with a new code, and return the code as it is shown.
     *
     * It refuses to replace an existing file, so a second provisioning run never changes a
     * code the user may already have copied.
     *
     * @return Result<string>
     */
    public function mint(): Result
    {
        $handle = @fopen($this->path, 'x');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not create the claim code file ' . LogText::path($this->path) . '.');
        }

        // The mode is set before the code is written, so the code is never in a file others can read.
        @chmod($this->path, 0600);
        $code = $this->newCode();
        $written = @fwrite($handle, $code . "\n");
        fclose($handle);
        if ($written === false) {
            @unlink($this->path);

            return Result::fileSystemFailure('Could not write the claim code file ' . LogText::path($this->path) . '.');
        }

        return Result::successWithString($code, 'Created the claim code file.');
    }

    /**
     * The code as it is shown, in groups of four.
     *
     * @return Result<string>
     */
    public function read(): Result
    {
        if (!$this->isPending()) {
            return Result::fileNotFoundFailure('This install has no claim code.', LogLevel::Debug);
        }

        $contents = @file_get_contents($this->path);
        if ($contents === false) {
            return Result::fileSystemFailure('Could not read the claim code file ' . LogText::path($this->path) . '.');
        }

        $code = self::normalize($contents);
        if (strlen($code) !== self::LENGTH) {
            return Result::unexpectedValueFailure('The claim code file ' . LogText::path($this->path) . ' does not hold a claim code.');
        }

        return Result::successWithString(self::group($code), 'Read the claim code.', LogLevel::Debug);
    }

    /** Whether the entered text is this install's code, ignoring case, spaces and dashes. */
    public function matches(#[\SensitiveParameter] string $entered): bool
    {
        $stored = $this->read();
        if ($stored->isFailure()) {
            return false;
        }
        $candidate = self::normalize($entered);
        if ($candidate === '') {
            return false;
        }

        return hash_equals(self::normalize($stored->getValue()), $candidate);
    }

    /**
     * Delete the file, which ends the claim state for every worker.
     *
     * @return Result<null>
     */
    public function complete(): Result
    {
        if (!$this->isPending()) {
            return Result::success('This install was already claimed.');
        }
        if (!@unlink($this->path)) {
            return Result::fileSystemFailure('Could not delete the claim code file ' . LogText::path($this->path) . '.');
        }
        clearstatcache(true, $this->path);

        return Result::success('Deleted the claim code file.');
    }

    /** The code with case folded and every character outside the alphabet removed. */
    public static function normalize(#[\SensitiveParameter] string $text): string
    {
        return (string) preg_replace('/[^' . self::ALPHABET . ']/', '', strtoupper($text));
    }

    private function newCode(): string
    {
        $bytes = ($this->byteSource)(self::LENGTH);
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[ord($bytes[$i]) & 31];
        }

        return self::group($code);
    }

    private static function group(string $code): string
    {
        return implode('-', str_split($code, self::GROUP));
    }
}
