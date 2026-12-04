<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * What of a PHP file the words of other code reach.
 */
final class GateSourceTest extends TestCase
{
    private const string CODE = <<<'PHP'
        <?php
        namespace App\Config;
        use App\Core\Clock;
        use App\Core\Other as Renamed;
        /** Holds values. */
        final class Subject extends Base implements Thing
        {
            use SomeTrait;
            public const int LIMIT = 5;
            private const array TABLE = ['a' => 1, 'b' => [2, 3]];
            private string $name = 'x';
            public string $hooked { get => $this->name; }
            public function __construct(private readonly Clock $clock) {}
            #[\Override]
            public static function limit(): int { return self::LIMIT; }
            public function twice(): int { return 2 * self::limit(); }
            public function now(): int { return $this->clock->now(); }
            public function text(): string { return "{$this->name} ${x}"; }
            public function count(): int { return 1; }
            public function renamed(): Renamed { return new Renamed(); }
        }
        PHP;

    public function testWhatARuleReachesChangesWithTheMembersItNames(): void
    {
        $words = ['limit' => true];
        $before = \GateSource::reach(self::CODE, $words);

        self::assertSame($before, \GateSource::reach(str_replace('return 1;', 'return 2;', self::CODE), $words), 'a member it does not name');
        self::assertNotSame($before, \GateSource::reach(str_replace('LIMIT = 5', 'LIMIT = 6', self::CODE), $words), 'what the named member names');
        self::assertNotSame($before, \GateSource::reach(str_replace('extends Base', 'extends Other', self::CODE), $words));
    }

    public function testEveryClassOfTheAppIsReadInFull(): void
    {
        $root = dirname(__DIR__, 3);
        $parsed = new \ReflectionMethod(\GateSource::class, 'parse');
        foreach (['src/Config/SettingsRegistry.php', 'src/Web/WebKernel.php', 'src/Core/Models/Result.php', 'src/Config/Model/MediaKind.php'] as $path) {
            $code = (string) file_get_contents($root . '/' . $path);
            $read = $parsed->invoke(null, $code);
            self::assertIsArray($read);
            self::assertIsArray($read['members']);
            $declared = preg_match_all('/^    (?:(?:final|public|private|protected|static|abstract) )*(?:function|const)\b/m', $code);
            self::assertGreaterThanOrEqual($declared, count($read['members']), $path);
        }
    }
}
