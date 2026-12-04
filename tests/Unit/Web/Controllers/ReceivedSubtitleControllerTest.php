<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppDataRoot;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\Web\Controllers\ReceivedSubtitleController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

final class ReceivedSubtitleControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $previousSessionId;
    private string|false $previousDataDir;
    private string|false $previousDbPath;
    private ReceivedSubtitleStaging $staging;

    protected function setUp(): void
    {
        $this->previousSessionId = session_id() ?: '';
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->previousDbPath = getenv('TABULARR_DB_PATH');
        session_id('received-subtitle-test');
    }

    protected function tearDown(): void
    {
        unset($this->staging);
        gc_collect_cycles();
        session_id($this->previousSessionId);
        AppDataRoot::resetForTests();
        putenv($this->previousDbPath === false ? 'TABULARR_DB_PATH' : 'TABULARR_DB_PATH=' . $this->previousDbPath);
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
    }

    public function testReceiveCreatesSessionStagingAndDiscardRemovesIt(): void
    {
        $controller = $this->controller();
        $received = $controller->receive(new Request('POST', '/ui/subtitles/received', [], [], [
            'name' => 'Episode.en.srt',
            'size' => 10,
        ]));
        $id = self::receivedId($received);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);

        $discarded = $controller->discard(new Request('DELETE', '/ui/subtitles/received/' . $id, [], [], [], [
            'id' => $id,
        ]));
        self::assertTrue(self::payload($discarded)['ok'] === true);
    }

    public function testModalDiscardRemovesOnlyTheFilesItNames(): void
    {
        $controller = $this->controller();
        $first = self::receivedId($controller->receive(new Request('POST', '/ui/subtitles/received', [], [], [
            'name' => 'First.en.srt', 'size' => 10,
        ])));
        $second = self::receivedId($controller->receive(new Request('POST', '/ui/subtitles/received', [], [], [
            'name' => 'Second.en.srt', 'size' => 10,
        ])));

        $discarded = $controller->discardSelected(new Request('POST', '/ui/subtitles/received/discard', [], [], [
            'ids' => [$first],
        ]));

        self::assertTrue(self::payload($discarded)['ok'] === true);
        $firstResponse = $controller->discard(new Request('DELETE', '/ui/subtitles/received/' . $first, [], [], [], ['id' => $first]));
        self::assertSame(404, $firstResponse->getStatusCode());
        $secondResponse = $controller->discard(new Request('DELETE', '/ui/subtitles/received/' . $second, [], [], [], ['id' => $second]));
        self::assertTrue(self::payload($secondResponse)['ok'] === true);
    }

    public function testReceivedRowEscapesTheDroppedName(): void
    {
        $renderer = new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views');
        $html = $renderer->render('partials/subtitle-received-row.php', [
            'analysis' => [
                'id' => str_repeat('a', 32), 'name' => '<img src=x>.srt',
                'video_id' => null, 'match_reason' => 'No episode number in the name.',
            ],
        ]);

        self::assertStringContainsString('&lt;img src=x&gt;.srt', $html);
        self::assertStringNotContainsString('<img src=x>', $html);
        self::assertStringContainsString('sm-received-picker', $html);
    }

    public function testAReceivedRowShowsTheTextLanguageOnlyWhenTheDetectorIsSure(): void
    {
        $renderer = new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views');
        $row = static fn(bool $reliable): string => $renderer->render('partials/subtitle-received-row.php', [
            'analysis' => [
                'id' => str_repeat('a', 32), 'name' => 'subs_final.srt', 'video_id' => 9,
                'name_language' => '', 'text_language' => 'pt', 'text_language_name' => 'Portuguese',
                'text_language_reliable' => $reliable, 'match_reason' => 'Placed by you',
            ],
        ]);

        self::assertStringContainsString('<span class="sm-lc sm-lc--plain">pt</span>', $row(true));
        self::assertStringContainsString('<span class="sm-lc sm-lc--plain">??</span>', $row(false), 'An unsure guess is not the name the file is saved under.');
    }

    private function controller(): ReceivedSubtitleController
    {
        $root = $this->createTemporaryDirectory('received-controller');
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
        $logger = self::createStub(LoggerInterface::class);
        $this->staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);

        return new ReceivedSubtitleController(
            $this->staging,
            self::unused(ReceivedSubtitleAnalysis::class),
            self::unused(SubtitleInventoryService::class),
            self::unused(LibraryPathGuard::class),
            self::unused(LanguageUtils::class),
            new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views'),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** @return array<mixed> */
    private static function payload(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function receivedId(Response $response): string
    {
        $payload = self::payload($response);
        self::assertTrue($payload['ok'] === true);
        $data = $payload['data'];
        self::assertIsArray($data);
        $id = $data['id'];
        self::assertIsString($id);

        return $id;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function unused(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
