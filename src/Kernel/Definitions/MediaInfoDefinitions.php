<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Core\Process\CommandExecutor;
use App\Core\Process\ExecCommandExecutor;
use App\MediaInfo\Worker\FfprobeCommandRunner;
use App\MediaInfo\Worker\MediaInfoReadCommand;

use function DI\autowire;

/**
 * The DI definitions for the {@see \App\MediaInfo} domain.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Every
 * entry is a plain {@see autowire()} whose all-class constructor resolves by type, and each
 * is registered so the container smoke test covers it. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 */
final class MediaInfoDefinitions
{
    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            CommandExecutor::class      => autowire(ExecCommandExecutor::class),
            FfprobeCommandRunner::class => autowire(),
            MediaInfoReadCommand::class => autowire(),
        ];
    }
}
