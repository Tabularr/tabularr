<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Events\EventDomain;
use App\Core\Events\EventEntry;
use App\Core\Events\EventRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\SettingsEventsController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins event filters, paging, settings and the rendered history. */
final class SettingsEventsControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private EventRepository&Stub $repository;
    private Config&Stub $config;
    private ViewRenderer $views;
    private string|false $previousDataDir;
    private string $runtimeDir;
    /** @var array<mixed> */
    private array $server;
    /** @var array<string, array<string, mixed>> */
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('TABULARR_DATA_DIR');
        $root = $this->createTemporaryDirectory('events-controller-data');
        putenv('TABULARR_DATA_DIR=' . $root);
        file_put_contents($root . '/config.json', '{"global_config":{}}');
        $this->runtimeDir = $root . '/runtime';
        mkdir($this->runtimeDir);
        $this->server = $_SERVER;
        $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 4) . '/web';
        $this->repository = self::createStub(EventRepository::class);
        $this->config = self::createStub(Config::class);
        $this->config->method('getConfigJsonPath')->willReturn($root . '/config.json');
        $this->config->method('settingBool')->willReturn(true);
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->previousDataDir);
        $_SERVER = $this->server;
    }

    public function testIndexRendersHistoryAndRetentionSettingsInsideTheLayout(): void
    {
        $this->repository->method('page')->willReturn(Result::successWithArray(['rows' => [$this->entry()], 'total' => 1]));
        $response = $this->controller()->index(new Request('GET', '/settings/events'));
        $page = $this->rendered['pages/settings/events.php'];
        $layout = $this->rendered['layout.php'];
        self::assertSame(
            [200, 'text/html; charset=UTF-8', 'Events', 'events', 'csrf-events',
                '/.well-known/mercure?match=%2Ftasks&match=%2Fmem&match=%2Fevents', ['events.retention_days' => '17'],
                SettingsRegistry::SETTING_DEFAULTS, true],
            [$response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? '', $layout['pageTitle'], $layout['activeNav'],
                $layout['csrfToken'], $layout['mercureUrl'], $page['values'], $page['defaults'], $page['showAdvancedSettings']],
        );
        self::assertStringContainsString('<title>Events</title>', $response->getBody());
        self::assertStringContainsString('Saved &lt;library&gt;', $response->getBody());
    }

    /** @return iterable<string, array{array<string, string>, string, ?EventDomain, string, int, int, bool}> */
    public static function filters(): iterable
    {
        yield 'defaults' => [[], 'info', null, '', SettingsRegistry::EVENTS_DEFAULT_PER_PAGE, 0, false];
        yield 'lower bounds' => [['page' => '-2', 'per_page' => '0', 'domain' => 'bad', 'q' => ' '], 'info', null, ' ', SettingsRegistry::EVENTS_DEFAULT_PER_PAGE, 0, false];
        yield 'upper bound' => [['page' => '3', 'per_page' => '9999', 'domain' => 'tasks', 'level' => 'error', 'q' => ' <task> '], 'error', EventDomain::Tasks, ' <task> ', SettingsRegistry::EVENTS_MAX_PER_PAGE, 2 * SettingsRegistry::EVENTS_MAX_PER_PAGE, true];
        yield 'single row page' => [['per_page' => '1'], 'info', null, '', 1, 0, false];
        yield 'search' => [['q' => 'saved', 'per_page' => '2', 'page' => '2'], 'info', null, 'saved', 2, 2, true];
        yield 'level' => [['level' => 'warning'], 'warning', null, '', SettingsRegistry::EVENTS_DEFAULT_PER_PAGE, 0, true];
        yield 'domain' => [['domain' => 'security'], 'info', EventDomain::Security, '', SettingsRegistry::EVENTS_DEFAULT_PER_PAGE, 0, true];
    }

    /** @param array<string, string> $query */
    #[DataProvider('filters')]
    public function testTableCarriesFiltersAndClampsPageSizes(array $query, string $level, ?EventDomain $domain, string $search, int $limit, int $offset, bool $filtered): void
    {
        $this->repository = $this->createMock(EventRepository::class);
        $entry = $this->entry();
        $this->repository->expects(self::once())->method('page')->with($level, $domain, $search, $limit, $offset)
            ->willReturn(Result::successWithArray(['rows' => [$entry], 'total' => 7]));
        $response = $this->controller()->table(new Request('GET', '/', $query));
        self::assertSame(
            [200, ['rows' => [$entry], 'total' => 7, 'page' => intdiv($offset, $limit) + 1,
                'perPage' => $limit, 'totalPages' => (int) ceil(7 / $limit), 'minLevel' => $level,
                'domain' => $domain === null ? '' : $domain->value, 'search' => $search, 'filtered' => $filtered, 'readProblem' => '']],
            [$response->getStatusCode(), $this->rendered['partials/events-table.php']],
        );
        self::assertStringContainsString('Saved &lt;library&gt;', $response->getBody());
    }

    /** @return iterable<string, array{bool}> */
    public static function emptyHistory(): iterable
    {
        yield 'empty' => [false];
        yield 'empty filtered' => [true];
    }

    #[DataProvider('emptyHistory')]
    public function testAReadThatFoundNothingSaysSo(bool $filtered): void
    {
        $this->repository->method('page')->willReturn(Result::successWithArray(['rows' => [], 'total' => 0]));
        $response = $this->controller()->table(new Request('GET', '/', $filtered ? ['q' => 'missing'] : []));
        self::assertSame([200, 0, 1, [], ''], [$response->getStatusCode(), $this->rendered['partials/events-table.php']['total'],
            $this->rendered['partials/events-table.php']['totalPages'], $this->rendered['partials/events-table.php']['rows'],
            $this->rendered['partials/events-table.php']['readProblem']]);
        self::assertStringContainsString($filtered ? 'No events match these filters.' : 'No events yet.', $response->getBody());
        self::assertStringNotContainsString('could not be read', $response->getBody());
    }

    /**
     * The damage report a failed read finds, and what the sentence must and must not say.
     *
     * @return iterable<string, array{0: list<string>, 1: bool, 2: list<string>, 3: list<string>, 4?: bool}>
     */
    public static function failedReads(): iterable
    {
        $other = ['The events could not be read from runtime.db, the file that holds them, so this list does not show what the filters would find.',
            'The database reported an error. The log has the reason.', 'If the next search fails too, run Optimize Databases'];
        $both = ['SQLite reported damage in runtime.db, the file that holds them, or in tabularr.db, which shares its connection',
            'Run Optimize Databases on the', 'Database page, which checks each file by itself and names the damaged one.', 'When it names runtime.db, restart Tabularr'];
        $runtime = ['SQLite reported damage in runtime.db, the file that holds them', 'Restart Tabularr to repair it'];
        $bothChecked = ['Optimize Databases found damage in runtime.db, the file that holds them, and in tabularr.db',
            'Restore a recent backup on the', 'Backups page to repair tabularr.db, and restart Tabularr to repair runtime.db:',
            'the start sets the damaged runtime.db aside'];
        foreach ([false, true] as $filtered) {
            $suffix = $filtered ? ' filtered' : '';
            yield 'no report' . $suffix => [[], $filtered, $other, ['Restart Tabularr', 'reported damage', 'malformed']];
            yield 'both files' . $suffix => [['tabularr.db', 'runtime.db'], $filtered, $both, ['Restart Tabularr to repair it'], false];
            yield 'both files checked' . $suffix => [['tabularr.db', 'runtime.db'], $filtered, $bothChecked, ['Run Optimize Databases', 'names the damaged one', ' or in tabularr.db']];
            yield 'runtime.db alone' . $suffix => [['runtime.db'], $filtered, $runtime, ['Optimize Databases', 'tabularr.db']];
            yield 'the main database alone' . $suffix => [['tabularr.db'], $filtered, $other, ['Restart Tabularr', 'reported damage', 'malformed']];
        }
    }

    /**
     * A read that failed says so and what to do, because "No events match these filters."
     * would tell a person the search looked and found nothing. The advice follows the damage
     * report: a restart sets runtime.db aside only when the report names it alone, so a report
     * of a failed read that names both files asks for Optimize Databases first, which narrows it.
     * A report that Optimize Databases' check wrote names the damaged files, so when it names both
     * it says what repairs each.
     *
     * @param list<string> $damaged
     * @param list<string> $says
     * @param list<string> $never
     */
    #[DataProvider('failedReads')]
    public function testAFailedReadSaysTheEventsCouldNotBeReadAndWhatToDo(array $damaged, bool $filtered, array $says, array $never, bool $checked = true): void
    {
        $this->repository->method('page')->willReturn(Result::databaseFailure('step failed (11): database disk image is malformed'));
        if ($damaged !== []) {
            $paths = array_map(fn(string $name): string => $this->runtimeDir . '/../databases/' . $name, $damaged);
            $marker = DatabaseDamageMarker::in($this->runtimeDir);
            $checked
                ? $marker->narrow($paths, 'database disk image is malformed')
                : $marker->record($paths, 'database disk image is malformed');
        }
        $response = $this->controller()->table(new Request('GET', '/', $filtered ? ['q' => 'missing'] : []));
        // The page glues a short word to the next with a no-break space, which the needles spell as a space.
        $body = str_replace("\u{00A0}", ' ', html_entity_decode($response->getBody(), ENT_QUOTES | ENT_HTML5));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('No events match these filters.', $body);
        self::assertStringNotContainsString('No events yet.', $body);
        self::assertStringContainsString('The events could not be read', $body);
        self::assertStringContainsString('role="alert"', $body);
        foreach ($says as $text) {
            self::assertStringContainsString($text, $body);
        }
        foreach ($never as $text) {
            self::assertStringNotContainsString($text, $body);
        }
    }

    /** A read that waited out the busy timeout says the database is busy and to try again, and asks for no check. */
    public function testABusyReadSaysToTryAgain(): void
    {
        $this->repository->method('page')->willReturn(Result::databaseFailure('step failed (5): database is locked'));
        $body = str_replace("\u{00A0}", ' ', html_entity_decode($this->controller()->table(new Request('GET', '/', ['q' => 'saved']))->getBody(), ENT_QUOTES | ENT_HTML5));
        self::assertStringContainsString('The events could not be read from runtime.db', $body);
        self::assertStringContainsString('The database is busy with other work. Try again in a moment.', $body);
        self::assertStringNotContainsString('Optimize Databases', $body);
        self::assertStringNotContainsString('No events match these filters.', $body);
        self::assertStringNotContainsString('locked', $body);
    }

    /**
     * Failures that are not damage, each beside a damage report an earlier failure left, and
     * the sentence each must give.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function failuresBesideAnOldReport(): iterable
    {
        $busy = 'The database is busy with other work. Try again in a moment.';
        $error = 'The database reported an error. The log has the reason.';
        foreach ([['runtime.db'], ['runtime.db', 'tabularr.db']] as $damaged) {
            $suffix = ' beside a report naming ' . implode(' and ', $damaged);
            yield 'a busy read' . $suffix => ['step failed (5): database is locked', $damaged, [$busy]];
            yield 'a full disk' . $suffix => ['step failed (13): database or disk is full', $damaged, [ReaderMessage::DATABASE_DISK_FULL]];
            yield 'another error' . $suffix => ['step failed (1): no such table: events', $damaged, [$error, 'If the next search fails too, run Optimize Databases']];
        }
    }

    /**
     * A failure that is not damage says what it is, whatever an earlier failure left in the
     * damage report, because a report that outlives its damage, such as one a restore has not
     * cleared yet, would otherwise tell a person to restart Tabularr when the database was only
     * busy.
     *
     * @param list<string> $damaged
     * @param list<string> $says
     */
    #[DataProvider('failuresBesideAnOldReport')]
    public function testAFailureThatIsNotDamageIgnoresAnOldDamageReport(string $failure, array $damaged, array $says): void
    {
        $this->repository->method('page')->willReturn(Result::databaseFailure($failure));
        $paths = array_map(fn(string $name): string => $this->runtimeDir . '/../databases/' . $name, $damaged);
        DatabaseDamageMarker::in($this->runtimeDir)->narrow($paths, 'database disk image is malformed');
        $body = str_replace("\u{00A0}", ' ', html_entity_decode($this->controller()->table(new Request('GET', '/', []))->getBody(), ENT_QUOTES | ENT_HTML5));
        self::assertStringContainsString('The events could not be read from runtime.db, the file that holds them', $body);
        foreach ($says as $text) {
            self::assertStringContainsString($text, $body);
        }
        self::assertStringNotContainsString('Restart Tabularr', $body);
        self::assertStringNotContainsString('restart Tabularr', $body);
        self::assertStringNotContainsString('damage', $body);
    }

    private function entry(): EventEntry
    {
        return EventEntry::fromRow(['id' => 4, 'created_at' => '2026-10-06 12:00:00', 'level' => 'info', 'kind' => 'config-saved', 'message' => 'Saved <library>']);
    }

    /** @param array<string, mixed> $data */
    private function renderTemplate(string $template, array $data): string
    {
        $this->rendered[$template] = $data;
        return $this->views->render($template, $data);
    }

    /** Renders production templates with a temporary settings document. */
    private function controller(): SettingsEventsController
    {
        $this->views = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback($this->renderTemplate(...));
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('csrf-events');
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => '17']));
        return new SettingsEventsController(
            $this->repository,
            $renderer,
            $csrf,
            new MercureSettings('', null, null, true, '/.well-known/mercure'),
            $handler,
            $logger,
            $this->config,
            new SettingsStoreReader($settings, new ConfigDocumentLoader(), $this->config, $handler),
            DatabaseDamageMarker::in($this->runtimeDir),
        );
    }
}
