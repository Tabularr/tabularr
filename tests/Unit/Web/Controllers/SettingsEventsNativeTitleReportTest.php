<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsStoreReader;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Events\EventRepository;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\SettingsEventsController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The report app/tooltip sends for a native title a page drew outside a clipped value.
 *
 * In development mode it becomes a warning, which the Events page lists, so a browser check
 * sees a title that no source scan could read. Without development mode the route does not
 * exist, as every developer surface.
 */
final class SettingsEventsNativeTitleReportTest extends TestCase
{
    public function testAReportBecomesAWarningThatNamesThePageAndTheElement(): void
    {
        $logger = new SpyLogger();
        $response = $this->controller($logger, true)->reportNativeTitle(new Request('POST', '/settings/events/native-title', body: [
            'page' => '/settings/connections',
            'element' => '<button class="btn" title="Opens the connection">',
        ]));

        self::assertSame([200, '{"ok":true}'], [$response->getStatusCode(), $response->getBody()]);
        $warnings = array_values(array_filter($logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Warning));
        self::assertCount(1, $warnings);
        self::assertSame(
            'A page drew a native title outside a clipped value, which belongs in a data-tooltip or app/value-title: '
            . 'page=/settings/connections element=<button class="btn" title="Opens the connection">',
            $warnings[0]['message'],
        );
    }

    public function testALongElementIsCutSoOneReportCannotFillTheLog(): void
    {
        $logger = new SpyLogger();
        $this->controller($logger, true)->reportNativeTitle(new Request('POST', '/settings/events/native-title', body: [
            'page' => '/',
            'element' => '<span title="' . str_repeat('x', 2000) . '">',
        ]));

        $message = $logger->entries[0]['message'];
        self::assertIsString($message);
        self::assertLessThanOrEqual(600, strlen($message));
        self::assertStringEndsWith('…', $message);
    }

    public function testWithoutDevelopmentModeTheRouteIsNotFoundAndNothingIsWarned(): void
    {
        $logger = new SpyLogger();
        $response = $this->controller($logger, false)->reportNativeTitle(new Request('POST', '/settings/events/native-title', body: [
            'page' => '/',
            'element' => '<span title="x">',
        ]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], array_filter($logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Warning));
    }

    private function controller(SpyLogger $logger, bool $developmentMode): SettingsEventsController
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(static fn(string $key): bool => $key === 'development_mode' && $developmentMode);

        $handler = new ResultHandler($logger);

        return new SettingsEventsController(
            self::createStub(EventRepository::class),
            self::createStub(ViewRenderer::class),
            self::createStub(CsrfService::class),
            new MercureSettings('', null, null, true, '/.well-known/mercure'),
            $handler,
            $logger,
            $config,
            new SettingsStoreReader(self::createStub(AppSettingsRepository::class), new ConfigDocumentLoader(), $config, $handler),
            DatabaseDamageMarker::in(sys_get_temp_dir()),
        );
    }
}
