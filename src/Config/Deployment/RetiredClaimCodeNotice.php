<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The record that `bin/provision.php` removed a claim code nobody had entered, because the claim
 * code was off when the install started.
 *
 * Provisioning runs before the app has a database, so it cannot write the Events row itself. It
 * writes the time of the removal here, and the first web worker that boots takes the file and
 * writes one Info row on the Events page, through {@see \App\Web\Security\RetiredClaimCodeEvent}.
 * The file sits in the runtime folder, because losing it loses that row and nothing else.
 *
 * It stays extension-free, because provisioning runs on a bare bundle with no php.ini.
 */
final readonly class RetiredClaimCodeNotice
{
    public const string FILE_NAME = 'claim-code-removed.txt';

    public function __construct(private string $path) {}

    /** The notice of the active data root. */
    public static function atDataRoot(): self
    {
        return self::atPath(AppDataRoot::runtimeDir());
    }

    /** The notice in the given runtime folder. */
    public static function atPath(string $runtimeDir): self
    {
        return new self($runtimeDir . '/' . self::FILE_NAME);
    }

    /**
     * Record a removal made now.
     *
     * @return Result<null>
     */
    public function record(DateTimeImmutable $removedAt): Result
    {
        $folder = dirname($this->path);
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            return Result::fileSystemFailure('Could not create ' . $folder . ' for the notice that the claim code was removed.');
        }
        if (@file_put_contents($this->path, $removedAt->format(DateTimeInterface::ATOM) . "\n") === false) {
            return Result::fileSystemFailure('Could not write the notice that the claim code was removed, ' . $this->path . '.');
        }

        return Result::success('Recorded that the claim code nobody entered was removed.', LogLevel::Debug);
    }

    /** When the removal happened, as written, or '' when no removal waits to be told. */
    public function retiredAt(): string
    {
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return '';
        }
        $contents = @file_get_contents($this->path);

        return $contents === false ? '' : trim($contents);
    }

    /**
     * Take the notice, which deletes it, and return when the removal happened, or '' when there
     * is none or another worker took it first. Only one worker's delete succeeds, so only one
     * writes the Events row.
     */
    public function take(): string
    {
        $retiredAt = $this->retiredAt();
        if ($retiredAt === '' || !@unlink($this->path)) {
            return '';
        }
        clearstatcache(true, $this->path);

        return $retiredAt;
    }
}
