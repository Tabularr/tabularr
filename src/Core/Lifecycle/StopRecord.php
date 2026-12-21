<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Config\AppDataRoot;
use DateTimeImmutable;
use DateTimeZone;

/**
 * When the supervisor last stopped the server because someone asked it to.
 *
 * deploy/run-app.sh writes the UTC time to this file when a stop signal or a power intent
 * stops the server, deploy/run-app.ps1 when a power intent does, and
 * deploy/windows/stop-service.ps1 when the Windows service stops. A task whose worker is gone
 * and that started before that time was ended by the stop, not by a fault. `StopRecordTest`
 * pins the file name in all three scripts.
 */
final readonly class StopRecord
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::STOP_RECORD;

    public function __construct(
        private string $path,
    ) {}

    /** The record of the install whose data root this process resolves. */
    public static function forThisInstall(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /** The Unix time of the last requested stop, or null when none is recorded or it is unreadable. */
    public function requestedAt(): ?int
    {
        if (!is_file($this->path)) {
            return null;
        }
        $text = @file_get_contents($this->path);
        if (!is_string($text)) {
            return null;
        }

        $firstLine = trim(explode("\n", $text, 2)[0]);
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $firstLine, new DateTimeZone('UTC'));

        return $time === false ? null : $time->getTimestamp();
    }
}
