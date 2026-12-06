<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\ServerProcessMemo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A `php -S` server keeps an answer from one request to its next, a new server starts with
 * nothing, and every other kind of process keeps nothing.
 */
final class ServerProcessMemoTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    public function testALaterRequestOfTheSameServerFindsTheAnswer(): void
    {
        $file = $this->createTemporaryDirectory('memo') . '/servers/100-8841.json';
        (new ServerProcessMemo('cli-server', $file))->put('answer', 'yes');

        self::assertSame('yes', (new ServerProcessMemo('cli-server', $file))->get('answer'), 'The next request is a new object reading the same file.');
        self::assertNull((new ServerProcessMemo('cli-server', dirname($file) . '/100-8842.json'))->get('answer'), 'Another server keeps its own answers.');
    }

    public function testAProcessThatIsNoPhpServerKeepsNothing(): void
    {
        $file = $this->createTemporaryDirectory('memo') . '/servers/100-0.json';
        foreach (['frankenphp', 'cli'] as $sapi) {
            $memo = new ServerProcessMemo($sapi, $file);
            $memo->put('answer', 'yes');

            self::assertFalse($memo->isActive());
            self::assertNull($memo->get('answer'));
        }
        self::assertFileDoesNotExist($file);
    }

    public function testTheFirstAnswerOfANewServerDeletesTheFilesOfServersGoneForADay(): void
    {
        $folder = $this->createTemporaryDirectory('memo');
        file_put_contents($folder . '/1-1.json', '{}');
        touch($folder . '/1-1.json', time() - 2 * 86400);
        file_put_contents($folder . '/2-2.json', '{}');

        (new ServerProcessMemo('cli-server', $folder . '/3-3.json'))->put('answer', 'yes');

        self::assertFileDoesNotExist($folder . '/1-1.json');
        self::assertFileExists($folder . '/2-2.json');
        self::assertFileExists($folder . '/3-3.json');
    }

    public function testAnUnreadableFileHoldsNothing(): void
    {
        $file = $this->createTemporaryDirectory('memo') . '/4-4.json';
        file_put_contents($file, 'not json');

        self::assertNull((new ServerProcessMemo('cli-server', $file))->get('answer'));
    }
}
