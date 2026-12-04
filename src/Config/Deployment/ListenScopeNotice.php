<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The record that an upgrade moved this Desktop install to this computer alone.
 *
 * `bin/provision.php` writes it with the time of the move, and three readers tell the user
 * once each: the Desktop window in a dialog, the app in a dismissable notice, and the Events
 * page in one row. Each keeps the time it last told, so a later move is told again. It sits
 * in the runtime folder, because losing it loses a notice and nothing else.
 */
final class ListenScopeNotice
{
    public const string FILE_NAME = 'listen-scope-moved.txt';

    public function __construct(private readonly string $path) {}

    /** The notice of the active data root. */
    public static function atDataRoot(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Record a move made now, replacing an older one.
     *
     * @return Result<null>
     */
    public function record(DateTimeImmutable $movedAt): Result
    {
        $folder = dirname($this->path);
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            return Result::fileSystemFailure('Could not create ' . $folder . ' for the network notice.');
        }
        if (@file_put_contents($this->path, $movedAt->format(DateTimeInterface::ATOM) . "\n") === false) {
            return Result::fileSystemFailure('Could not write the network notice ' . $this->path . '.');
        }

        return Result::success('Recorded that this install now answers this computer only.', LogLevel::Debug);
    }

    /** When the last move happened, as written, or '' when no upgrade moved this install. */
    public function movedAt(): string
    {
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return '';
        }
        $contents = @file_get_contents($this->path);

        return $contents === false ? '' : trim($contents);
    }
}
