<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\MediaManagerTitleEditors;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitleState;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Controllers\TitleActionController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\MediaTableService;
use App\Web\Services\TitleModalArt;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\FakeTitleEditor;
use Tests\Support\MediaManager\TitleEditDatabase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Drives Edit title's dialog and Save through the real service over an in-memory library, with
 * a fake editor standing in for Sonarr and Radarr.
 */
#[AllowMockObjectsWithoutExpectations]
final class TitleActionControllerEditTitleTest extends TestCase
{
    private const int TITLE = 10;
    private const int SONARR = 1;
    private const int RADARR = 3;

    private TitleEditDatabase $database;
    private FakeTitleEditor $editor;
    private MercurePublisher&MockObject $publisher;
    private bool $readOnly = false;
    /** @var array<string, mixed> What the title's artwork lookup answers. */
    private array $artwork = [];

    protected function setUp(): void
    {
        $this->database = new TitleEditDatabase();
        $this->database->seedTitle(self::TITLE, 'Some Show', '/media/some-show', [
            self::SONARR => ['Sonarr Main', 'sonarr', '101'],
            self::RADARR => ['Radarr', 'radarr', '301'],
        ]);
        $this->editor = new FakeTitleEditor();
        $this->publisher = $this->createMock(MercurePublisher::class);
    }

    public function testTheDialogRendersTheEditorsFormForTheTitleInTheConnection(): void
    {
        $this->editor->formAnswer = Result::successWithObject(new MediaManagerTitleForm('Sonarr Main', [
            new MediaManagerTitleField('monitored', 'Monitored', 'Sonarr searches for this series while it is monitored.', MediaManagerTitleFieldKind::Toggle, true),
        ]));

        $response = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::SONARR));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[self::SONARR, 'sonarr', '101']], $this->editor->refs);
        self::assertStringContainsString('Some Show in Sonarr Main', $response->getBody());
        self::assertStringContainsString('data-title-edit-field="monitored"', $response->getBody());
        self::assertStringContainsString('hx-post="/ui/title/10/edit?connection_id=1"', $response->getBody());
        self::assertStringContainsString('data-title-path="/media/some-show"', $response->getBody());
        self::assertStringNotContainsString('Auto tagging rules', $response->getBody());
    }

    public function testATitleWithArtworkDrawsTheArtHeaderWithItsNameAndConnection(): void
    {
        $this->editor->formAnswer = Result::successWithObject(new MediaManagerTitleForm('Sonarr Main', []));
        $this->artwork = ['release_year' => 2026, 'poster' => '/artwork/10/poster', 'fanart' => '/artwork/10/fanart', 'banner' => ''];

        $body = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::SONARR))->getBody();

        self::assertStringContainsString('<div class="modal-header modal-art">', $body);
        self::assertStringContainsString('background-image:url(/artwork/10/fanart)', $body);
        self::assertStringContainsString('<span class="media-panel-poster modal-art__poster" aria-hidden="true">', $body);
        self::assertStringContainsString('<img src="/artwork/10/poster" alt="" data-action-error="modal-art.poster-fallback">', $body);
        self::assertStringContainsString('<p class="modal-art__name"><bdi>Some Show</bdi></p>', $body);
        self::assertStringContainsString('<p class="modal-art__meta parts parts--cut"><span>2026</span> <span>Sonarr Main</span></p>', $body);
        self::assertStringContainsString('id="title-edit-dialog-heading"', $body);
        self::assertStringContainsString('data-title-edit-dialog-close', $body);
        self::assertStringNotContainsString('modal-header__subtitle', $body);
    }

    public function testATitleWithNoArtworkKeepsThePlainHeader(): void
    {
        $this->editor->formAnswer = Result::successWithObject(new MediaManagerTitleForm('Sonarr Main', []));
        $this->artwork = ['release_year' => 2026, 'poster' => '', 'fanart' => '', 'banner' => ''];

        $body = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::SONARR))->getBody();

        self::assertStringNotContainsString('modal-art', $body);
        self::assertStringContainsString('<p class="modal-header__subtitle">Some Show in Sonarr Main</p>', $body);
    }

    public function testTheDialogSaysWhenTheConnectionsRulesCanChangeTheTags(): void
    {
        $this->editor->formAnswer = Result::successWithObject(new MediaManagerTitleForm('Sonarr Main', [
            new MediaManagerTitleField('tags', 'Tags', 'Edit title tags changes the tags.', MediaManagerTitleFieldKind::Tags, []),
        ]));
        $this->database->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
            VALUES (1, 1, 'Anime titles', 0, '[44]')");

        $body = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::SONARR))->getBody();

        self::assertStringContainsString('Auto tagging rules in Sonarr Main can change this title&#039;s tags when you save.', $body);
    }

    public function testAnAppThatCannotBeReachedRendersTheDialogWithItsErrorLine(): void
    {
        $this->editor->formAnswer = Result::dependencyFailure('Radarr did not answer movie 301.');

        $response = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::RADARR));

        self::assertSame(200, $response->getStatusCode(), 'htmx swaps the dialog in only on a 2xx.');
        self::assertStringContainsString('Radarr did not answer movie 301.', $response->getBody());
        self::assertStringContainsString('Some Show in Radarr', $response->getBody());
        self::assertStringNotContainsString('data-title-edit-row', $response->getBody());
    }

    public function testAConnectionThatDoesNotHoldTheTitleRendersTheReasonWithNoConnectionName(): void
    {
        $response = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, 9));

        self::assertSame([], $this->editor->refs);
        self::assertStringContainsString('The connection is off or does not hold this title.', $response->getBody());
        self::assertStringContainsString('<p class="modal-header__subtitle">Some Show</p>', $response->getBody());
    }

    public function testTheDialogRefusesAMissingTitleOrConnection(): void
    {
        self::assertSame(400, $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, 0))->getStatusCode());
        self::assertSame(400, $this->controller()->editDialogPartial($this->dialogRequest(0, self::SONARR))->getStatusCode());
        self::assertSame(404, $this->controller()->editDialogPartial($this->dialogRequest(99, self::SONARR))->getStatusCode());
        self::assertSame([], $this->editor->refs);
    }

    public function testATitleTheDatabaseDoesNotAnswerForSaysSoAndAsksNoConnection(): void
    {
        $this->database->exec('PRAGMA legacy_alter_table = ON');
        $this->database->exec('ALTER TABLE media_titles RENAME TO media_titles_unread');

        $response = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::SONARR));

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('The database did not answer, so the title could not be read. Nothing was changed.', $response->getBody());
        self::assertStringNotContainsString('Title not found.', $response->getBody());
        self::assertSame([], $this->editor->refs);
    }

    public function testReadOnlyLibraryAccessDisablesMoveAndDeleteInTheDialog(): void
    {
        $this->readOnly = true;
        $this->editor->formAnswer = Result::successWithObject(new MediaManagerTitleForm('Sonarr Main', [
            new MediaManagerTitleField('path', 'Path', 'Sonarr keeps this series in this folder.', MediaManagerTitleFieldKind::Path, '/tv/Some Show'),
        ]));

        $body = $this->controller()->editDialogPartial($this->dialogRequest(self::TITLE, self::SONARR))->getBody();

        $refused = ' disabled data-tooltip="' . htmlspecialchars(NameMark::plain(WritePolicy::GLOBAL_READ_ONLY_MESSAGE), ENT_QUOTES) . '"';
        self::assertStringContainsString('data-title-edit-move' . $refused, $body);
        self::assertStringContainsString('data-title-edit-delete' . $refused, $body);
        self::assertStringContainsString('<span class="option-name">Library Access</span> is read only, so Move Title and Delete Title are off.', $body);
        self::assertStringContainsString('href="/settings/general?setting=library_read_only#safety"', $body);
    }

    public function testAnAcceptedSaveSendsTheTypedChangesAndRefreshesTheTitle(): void
    {
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::accepted(
            'Sonarr Main',
            ['monitored', 'qualityProfileId'],
            [],
            [],
            [],
            new MediaManagerTitleState(false, 'HD-1080p', null, null, null, 'standard', []),
        ));
        $this->publisher->expects(self::once())->method('publishEvent')
            ->with(MercureTopics::titleTags(), self::anything())
            ->willReturn(Result::success());

        $response = $this->controller()->editDialogPost($this->saveRequest(self::SONARR, '{"monitored":false,"qualityProfileId":"4"}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getBody());
        self::assertSame(['monitored' => false, 'qualityProfileId' => '4'], $this->editor->patches[0]->values);
        $trigger = $this->trigger($response);
        self::assertSame(['media_title_ids' => [self::TITLE], 'catalog_changed' => false], $trigger['titleTagsChanged']);
        self::assertIsArray($trigger['titleEditSaved']);
        self::assertTrue($trigger['titleEditSaved']['accepted']);
        self::assertTrue($trigger['titleEditSaved']['kept_everything']);
        self::assertSame(['monitored', 'qualityProfileId'], $trigger['titleEditSaved']['kept']);
        self::assertSame('Sonarr Main', $trigger['titleEditSaved']['connection_name']);
        self::assertSame(0, $this->database->db->querySingle('SELECT monitored FROM mediamanager_titles WHERE connection_id = 1'));
    }

    public function testARefusedSaveCarriesTheFieldErrorsAndRefreshesNothing(): void
    {
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::rejected(
            'Radarr',
            ['qualityProfileId' => ['Quality profile does not exist.']],
        ));
        $this->publisher->expects(self::never())->method('publishEvent');

        $response = $this->controller()->editDialogPost($this->saveRequest(self::RADARR, '{"qualityProfileId":"99"}'));

        self::assertSame(200, $response->getStatusCode());
        $trigger = $this->trigger($response);
        self::assertArrayNotHasKey('titleTagsChanged', $trigger);
        self::assertIsArray($trigger['titleEditSaved']);
        self::assertFalse($trigger['titleEditSaved']['accepted']);
        self::assertSame(['qualityProfileId' => ['Quality profile does not exist.']], $trigger['titleEditSaved']['field_errors']);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedChanges(): iterable
    {
        yield 'not JSON' => ['{monitored'];
        yield 'a list' => ['[true]'];
        yield 'a number' => ['{"qualityProfileId":4}'];
        yield 'a nested value' => ['{"monitored":{"value":true}}'];
        yield 'a scalar root' => ['true'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedChanges')]
    public function testMalformedChangesAreRefusedBeforeTheApp(string $changes): void
    {
        $this->publisher->expects(self::never())->method('publishEvent');

        $response = $this->controller()->editDialogPost($this->saveRequest(self::SONARR, $changes));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->editor->patches);
        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
    }

    public function testASaveTheAppCouldNotTakeAnswersItsReason(): void
    {
        $this->editor->answer = Result::dependencyFailure('Sonarr Main did not answer series 101.');

        $response = $this->controller()->editDialogPost($this->saveRequest(self::SONARR, '{"monitored":false}'));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Sonarr Main did not answer series 101.', $response->getBody());
        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
    }

    private function controller(): TitleActionController
    {
        $logger = self::createStub(LoggerInterface::class);
        $writePolicy = self::createStub(WritePolicy::class);
        $writePolicy->method('isReadOnly')->willReturn($this->readOnly);
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $titles = self::createStub(MediaTableService::class);
        $titles->method('fetchTitleArtwork')->willReturn(Result::successWithArray($this->artwork));

        return new TitleActionController(
            new MediaIdentityRepository($this->database->main, $logger, new SqliteRunnerFactory()),
            $csrf,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new ResultHandler($logger),
            $logger,
            $this->database->service(
                new MediaManagerTitleEditors(['sonarr' => $this->editor, 'radarr' => $this->editor]),
                self::createStub(VersionedCache::class),
            ),
            $writePolicy,
            $this->publisher,
            new TitleModalArt($titles, self::createStub(MediaIdentityRepository::class), new ResultHandler($logger)),
        );
    }

    private function dialogRequest(int $titleId, int $connectionId): Request
    {
        return new Request('GET', '/partials/title/' . $titleId . '/edit', ['connection_id' => (string) $connectionId], [], [], ['id' => (string) $titleId]);
    }

    private function saveRequest(int $connectionId, string $changes): Request
    {
        return new Request(
            'POST',
            '/ui/title/' . self::TITLE . '/edit',
            ['connection_id' => (string) $connectionId],
            [],
            ['changes' => $changes],
            ['id' => (string) self::TITLE],
        );
    }

    /** @return array<string, mixed> */
    private function trigger(Response $response): array
    {
        $decoded = Json::decodeValue($response->getHeaders()['HX-Trigger'] ?? '', $error);
        self::assertNull($error);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
