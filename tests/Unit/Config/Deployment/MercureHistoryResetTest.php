<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\MercureHistoryReset;
use App\Core\Platform\HostPlatform;
use App\Realtime\Mercure\MercureTopics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Where an earlier version's hub kept its history, which the start deletes, and the files the
 * start leaves alone.
 */
final class MercureHistoryResetTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Caddy's data folder on each shape: XDG_DATA_HOME first, then the platform's own place.
     *
     * @param array<string, string> $environment
     */
    #[DataProvider('shapes')]
    public function testItFindsCaddysDataFolderAsCaddyDoes(HostPlatform $platform, string $dataRoot, array $environment, ?string $expected): void
    {
        $reset = new MercureHistoryReset($dataRoot, $dataRoot . '/runtime/mercure-history.db', $environment, $platform);

        self::assertSame($expected, $reset->defaultHistoryPath());
    }

    /** @return iterable<string, array{HostPlatform, string, array<string, string>, ?string}> */
    public static function shapes(): iterable
    {
        yield 'Debian and RPM, the account home is the data root' => [
            HostPlatform::Linux, '/var/lib/tabularr', ['HOME' => '/var/lib/tabularr'],
            '/var/lib/tabularr/.local/share/caddy/mercure.db',
        ];
        yield 'the container sets XDG_DATA_HOME under /data' => [
            HostPlatform::Linux, '/data', ['HOME' => '/root', 'XDG_DATA_HOME' => '/data/.local/share'],
            '/data/.local/share/caddy/mercure.db',
        ];
        yield 'Windows run-app.ps1 sets XDG_DATA_HOME to the runtime folder' => [
            HostPlatform::Windows, 'C:/ProgramData/Tabularr', ['AppData' => 'C:/Users/lab/AppData/Roaming', 'XDG_DATA_HOME' => 'C:/ProgramData/Tabularr/runtime'],
            'C:/ProgramData/Tabularr/runtime/caddy/mercure.db',
        ];
        yield 'Windows names one folder in two cases and two separators' => [
            HostPlatform::Windows, 'C:/ProgramData/Tabularr', ['XDG_DATA_HOME' => 'c:\programdata\tabularr\runtime'],
            'c:/programdata/tabularr/runtime/caddy/mercure.db',
        ];
        yield 'Linux names two folders in two cases' => [
            HostPlatform::Linux, '/srv/Data', ['HOME' => '/srv/data'],
            null,
        ];
        yield 'macOS without XDG_DATA_HOME uses Application Support, outside the data root' => [
            HostPlatform::MacOs, '/Users/lab/Library/Application Support/Tabularr', ['HOME' => '/Users/lab'],
            null,
        ];
        yield 'the Homebrew service sets XDG_DATA_HOME inside the data root' => [
            HostPlatform::MacOs, '/Users/lab/Library/Application Support/Tabularr', ['HOME' => '/Users/lab', 'XDG_DATA_HOME' => '/Users/lab/Library/Application Support/Tabularr/.local/share'],
            '/Users/lab/Library/Application Support/Tabularr/.local/share/caddy/mercure.db',
        ];
        yield 'a developer account keeps its own Caddy folder' => [
            HostPlatform::Windows, 'C:/dev/data', ['AppData' => 'C:/Users/dev/AppData/Roaming'],
            null,
        ];
        yield 'no home at all' => [
            HostPlatform::Linux, '/srv/data', [],
            null,
        ];
    }

    /**
     * Outside the data root, a file that names the app's topics but is not a Bolt database
     * stays, even at the server's own start after an earlier Caddyfile that named no history.
     */
    public function testAFileOutsideTheDataRootThatIsNotBoltStays(): void
    {
        $root = $this->createTemporaryDirectory('history-reset');
        mkdir($root . '/runtime');
        file_put_contents($root . '/runtime/Caddyfile', "# Rendered from Caddyfile.template by: render\n:7676 {\n\tmercure {\n\t\tsubscriptions\n\t}\n}\n");
        $home = $this->createTemporaryDirectory('history-home');
        mkdir($home . '/.local/share/caddy', 0o777, true);
        file_put_contents($home . '/.local/share/caddy/mercure.db', str_repeat('x', 64) . '"Topics":["' . MercureTopics::tasks() . '"]');

        $reset = new MercureHistoryReset($root, $root . '/runtime/mercure-history.db', ['HOME' => $home], HostPlatform::Linux, true, [MercureTopics::tasks()]);

        self::assertSame([], $reset->run());
        self::assertFileExists($home . '/.local/share/caddy/mercure.db');
    }

    /** A routine start deletes the history and says nothing; another program's file stays. */
    public function testARoutineStartDeletesTheHistoryQuietly(): void
    {
        $root = $this->createTemporaryDirectory('history-reset');
        mkdir($root . '/runtime');
        file_put_contents($root . '/runtime/mercure-history.db', 'run');
        $elsewhere = $this->createTemporaryDirectory('history-elsewhere');
        mkdir($elsewhere . '/caddy');
        file_put_contents($elsewhere . '/caddy/mercure.db', 'kept');

        $lines = (new MercureHistoryReset($root, $root . '/runtime/mercure-history.db', ['XDG_DATA_HOME' => $elsewhere], HostPlatform::Linux))->run();

        self::assertSame([], $lines);
        self::assertFileDoesNotExist($root . '/runtime/mercure-history.db');
        self::assertSame('kept', file_get_contents($elsewhere . '/caddy/mercure.db'));
    }
}
