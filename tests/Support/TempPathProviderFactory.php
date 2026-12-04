<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\TempPathProvider;

/**
 * Builds a real {@see TempPathProvider} rooted in a directory the test owns.
 *
 * It is real rather than stubbed, because what the collaborator is asked for is a writable
 * directory that exists. A stub would answer with a path nothing created, and every caller that
 * then hands that path to `proc_open()` would fail for a reason the test invented. The only
 * thing worth faking is the configured root, so `Config` is subclassed rather than constructed,
 * since a real one loads a real config.json and none of these tests are about that.
 *
 * The token defaults to a random one, so two tests running in the same temp root, or the same
 * test twice, can never read each other's leftovers.
 */
final class TempPathProviderFactory
{
    public static function under(string $root, ?string $token = null): TempPathProvider
    {
        $config = new class ($root) extends Config {
            /**
             * @noinspection PhpMissingParentConstructorInspection
             * A real Config loads a real config.json.
             */
            public function __construct(private readonly string $temp) {}

            public function getTempDir(): string
            {
                return $this->temp;
            }
        };

        $runtime = new RuntimeProcessContext();
        $runtime->setProcessToken($token ?? bin2hex(random_bytes(6)));

        return new TempPathProvider($config, $runtime, new DirectoryMaker());
    }
}
