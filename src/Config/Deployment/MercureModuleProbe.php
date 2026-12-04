<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * Reads the {@see MercureModule} of the FrankenPHP binary that loads the rendered Caddyfile.
 *
 * It runs under `bin/render-caddyfile.php`, which has no container and may run on a bundle
 * with no php.ini, so it spawns through {@see CommandOutputReader} rather than
 * `CommandRunner`. One `frankenphp build-info` costs 0.1 s on the development machine.
 */
final class MercureModuleProbe
{
    public function __construct(private readonly CommandOutputReader $reader) {}

    /**
     * The binary that loads the file: the one named on the command line, else this PHP when it is
     * FrankenPHP's `php-cli`, else null. Every launcher and installer renders through `php-cli`.
     */
    public static function binaryFor(?string $named, string $phpBinary): ?string
    {
        if ($named !== null && trim($named) !== '') {
            return trim($named);
        }

        $name = basename(str_replace('\\', '/', $phpBinary));

        return preg_match('/^frankenphp(\.exe)?$/i', $name) === 1 ? $phpBinary : null;
    }

    /**
     * The executable running this PHP, given `PHP_BINARY`. FrankenPHP's `php-cli` leaves
     * `PHP_BINARY` empty on Linux, measured on 1.12.7, and `/proc/self/exe` names it there.
     */
    public static function runningBinary(string $phpBinary, string $selfExecutableLink = '/proc/self/exe'): string
    {
        if ($phpBinary !== '') {
            return $phpBinary;
        }
        $executable = @readlink($selfExecutableLink);

        return is_string($executable) ? $executable : '';
    }

    /**
     * The module the binary reports, or a failure when `build-info` did not run.
     *
     * @return Result<MercureModule>
     */
    public function probe(string $binary): Result
    {
        $buildInfo = $this->reader->read(CommandLine::create($binary)->with('build-info'));
        if ($buildInfo->isFailure()) {
            return Result::commandFailure(sprintf('Could not read the Mercure version from %s build-info.', $binary))
                ->withCause($buildInfo)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(MercureModule::fromBuildInfo($binary, $buildInfo->getValue()))
            ->withCategory(LogCategory::forClass(self::class));
    }
}
