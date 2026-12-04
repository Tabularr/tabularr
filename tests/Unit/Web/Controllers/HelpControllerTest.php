<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\HelpController;
use App\Web\Help\HelpPages;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The level a missing help folder is logged at.
 *
 * An install ships the folder, so its absence is an error and reaches Events. A checkout in
 * development mode has not built it yet, and logs a notice that stays off Events.
 */
final class HelpControllerTest extends TestCase
{
    /** @var list<Result<mixed>> */
    private array $logged = [];

    /** @return iterable<string, array{bool, LogLevel}> */
    public static function modes(): iterable
    {
        yield 'an install' => [false, LogLevel::Error];
        yield 'a checkout in development mode' => [true, LogLevel::Notice];
    }

    #[DataProvider('modes')]
    public function testTheHelpPageLogsAMissingFolderAtTheModesLevel(bool $developmentMode, LogLevel $level): void
    {
        $response = $this->controller($developmentMode)->home(new Request('GET', '/help'));

        self::assertSame(200, $response->getStatusCode());
        $this->assertLoggedOnce($level);
    }

    #[DataProvider('modes')]
    public function testThePageListLogsAMissingFolderAtTheModesLevel(bool $developmentMode, LogLevel $level): void
    {
        $this->controller($developmentMode)->pages(new Request('GET', '/help/pages'));

        $this->assertLoggedOnce($level);
    }

    #[DataProvider('modes')]
    public function testAPageLogsAMissingFolderAtTheModesLevel(bool $developmentMode, LogLevel $level): void
    {
        $request = new Request('GET', '/help/guides/your-library/add-a-library', routeParams: ['section' => 'guides', 'group' => 'your-library', 'page' => 'add-a-library']);

        $response = $this->controller($developmentMode)->page($request);

        self::assertSame(404, $response->getStatusCode());
        $this->assertLoggedOnce($level);
    }

    private function assertLoggedOnce(LogLevel $level): void
    {
        self::assertCount(1, $this->logged);
        self::assertTrue($this->logged[0]->isFileNotFoundFailure());
        self::assertSame($level, $this->logged[0]->getLogLevel());
    }

    private function controller(bool $developmentMode): HelpController
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log')->willReturnCallback(function (Result $result): void {
            $this->logged[] = $result;
        });

        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'development_mode' && $developmentMode,
        );

        $viewRenderer = self::createStub(ViewRenderer::class);
        $viewRenderer->method('render')->willReturn('<html></html>');

        return new HelpController(
            new HelpPages(sys_get_temp_dir() . '/tabularr-help-controller-test-' . bin2hex(random_bytes(4))),
            $viewRenderer,
            self::createStub(CsrfService::class),
            new MercureSettings('', null, null, false),
            $resultHandler,
            $config,
        );
    }
}
