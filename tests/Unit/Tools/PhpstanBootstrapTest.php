<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A PHPStan run over some files changes nothing a later run says of the others. */
final class PhpstanBootstrapTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testARunOverOneFileLeavesTheDocCommentsOfAnotherToTheNextRun(): void
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('phpstan-bootstrap'));
        file_put_contents($root . '/Factory.php', <<<'PHP'
            <?php

            class Transfer
            {
                /** @var list<string> */
                protected array $held = [];
            }

            class Factory
            {
                /** @return list<string> */
                public static function names(): array
                {
                    return [];
                }

                public static function refusing(string ...$paths): Transfer
                {
                    return new class (array_values($paths)) extends Transfer {
                        /** @param list<string> $paths */
                        public function __construct(array $paths)
                        {
                            $this->held = $paths;
                        }
                    };
                }
            }
            PHP);
        file_put_contents($root . '/User.php', "<?php\n\nrequire_once __DIR__ . '/Factory.php';\n\nfunction first(): string\n{\n    return Factory::names()[0] ?? '';\n}\n");
        file_put_contents($root . '/phpstan.neon', "parameters:\n    level: max\n    tmpDir: {$root}/tmp\n    scanFiles:\n        - Factory.php\n    bootstrapFiles:\n        - " . str_replace('\\', '/', dirname(__DIR__, 3)) . "/tools/phpstan-bootstrap.php\n");

        self::assertSame('', $this->analyze($root, 'User.php'));
        self::assertSame('', $this->analyze($root, 'Factory.php'));
    }

    private function analyze(string $root, string $file): string
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/vendor/bin/phpstan', 'analyse', '-c', $root . '/phpstan.neon', '--no-progress', '--memory-limit=1G', '--error-format=raw', $root . '/' . $file], $root, timeout: 300);
        $process->run();

        return $process->getExitCode() === 0 ? '' : $process->getOutput() . $process->getErrorOutput();
    }
}
