<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\SubtitleApply\UploadSubtitlesPreflight;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Web\Controllers\SubtitleApplyController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\SubtitleManager\SubtitleTrashWaits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Tasks\TaskKeys;

final class SubtitleApplyControllerTest extends TestCase
{
    use BuildsSubtitlePreview;

    private const array BODY = ['sources' => [['key' => 'external:4:/tv/Show/S01E04.en.srt']]];

    private ?SubtitleApplyAction $routedAction = null;

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testCheckAnswersTheRoutingWithoutLaunching(): void
    {
        $route = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(CleanSubtitleFiles::class), 'Clean Subtitle Files', ['external:4:/tv/Show/S01E04.en.srt'], 1, []);
        $refused = [['key' => 'embedded:4:uid:5', 'reason' => 'Image-based subtitles have no text.']];
        $controller = $this->controller(route: new SubtitleApplyRouting([$route], $refused));

        $response = $controller->check($this->request('clean', self::BODY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(SubtitleApplyAction::Clean, $this->routedAction);
        $json = self::json($response);
        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class), self::at($json, 'data', 'routes', 0, 'task_key'));
        self::assertSame(1, self::at($json, 'data', 'routes', 0, 'target_count'));
        self::assertSame($refused, self::at($json, 'data', 'refused'));
    }

    public function testANameCheckListsTheSubtitlesItLeavesAsTheyAre(): void
    {
        $controller = $this->controller(route: new SubtitleApplyRouting([], [], ['external:4:/tv/Show/S01E04.en.srt']));

        $response = $controller->check($this->request('name', self::BODY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(SubtitleApplyAction::Name, $this->routedAction);
        self::assertSame(['external:4:/tv/Show/S01E04.en.srt'], self::at(self::json($response), 'data', 'unchanged'));
    }

    public function testApplyReturnsEveryLaunchedJob(): void
    {
        $route = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', ['a'], 1, []);
        $controller = $this->controller(apply: new SubtitleApplyRouting([$route->launched(['job_id' => 71])], []));

        $response = $controller->apply($this->request('fix', self::BODY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(SubtitleApplyAction::Fix, $this->routedAction);
        self::assertSame(['job_id' => 71], self::at(self::json($response), 'data', 'routes', 0, 'job'));
    }

    public function testAnApplyThatLaunchesNothingIsAnErrorWithTheRouting(): void
    {
        $refused = [['key' => 'a', 'reason' => 'Fix Subtitle Files works on SRT files.']];
        $controller = $this->controller(apply: new SubtitleApplyRouting([], $refused));

        $response = $controller->apply($this->request('fix', self::BODY));

        self::assertSame(422, $response->getStatusCode());
        $json = self::json($response);
        self::assertSame('None of the selected subtitles can be processed.', self::at($json, 'error', 'message'));
        self::assertSame($refused, self::at($json, 'error', 'meta', 'refused'));
    }

    public function testAFailedLaunchNamesTheTasksReason(): void
    {
        $route = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(CleanSubtitleFiles::class), 'Clean Subtitle Files', ['a'], 1, []);
        $controller = $this->controller(apply: new SubtitleApplyRouting([$route->failed('Clean Subtitle Files cannot run: read only.')], []));

        $response = $controller->apply($this->request('clean', self::BODY));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Clean Subtitle Files cannot run: read only.', self::at(self::json($response), 'error', 'message'));
    }

    public function testAnUnknownActionIsNotFound(): void
    {
        $response = $this->controller()->apply($this->request('unknown-action', self::BODY));

        self::assertSame(404, $response->getStatusCode());
        self::assertNull($this->routedAction);
    }

    public function testAnInvalidBodyIsRefusedBeforeRouting(): void
    {
        $response = $this->controller()->check($this->request('clean', ['sources' => []]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Select at least one subtitle.', self::at(self::json($response), 'error', 'message'));
        self::assertNull($this->routedAction);
    }

    public function testARoutingFailureIsAServerError(): void
    {
        $router = self::createStub(SubtitleApplyRouter::class);
        $router->method('route')->willReturn(Result::databaseFailure('locked'));
        $logger = new SpyLogger();

        $response = (new SubtitleApplyController($router, $this->unusedPreflight(), new ResultHandler($logger), $logger, self::createStub(SubtitleTrashWaits::class), self::createStub(\App\Web\Services\SubtitleManager\SubtitleChangedFiles::class), ...$this->followers()))->check($this->request('clean', self::BODY));

        self::assertSame(500, $response->getStatusCode());
    }

    private function controller(?SubtitleApplyRouting $route = null, ?SubtitleApplyRouting $apply = null): SubtitleApplyController
    {
        $router = self::createStub(SubtitleApplyRouter::class);
        $router->method('route')->willReturnCallback(function (SubtitleApplyAction $action, SubtitleApplyRequest $request) use ($route): Result {
            $this->routedAction = $action;

            return Result::successWithObject($route ?? new SubtitleApplyRouting([], []));
        });
        $router->method('apply')->willReturnCallback(function (SubtitleApplyAction $action, SubtitleApplyRequest $request) use ($apply): Result {
            $this->routedAction = $action;

            return Result::successWithObject($apply ?? new SubtitleApplyRouting([], []));
        });
        $logger = new SpyLogger();

        return new SubtitleApplyController($router, $this->unusedPreflight(), new ResultHandler($logger), $logger, self::createStub(SubtitleTrashWaits::class), self::createStub(\App\Web\Services\SubtitleManager\SubtitleChangedFiles::class), ...$this->followers());
    }

    /**
     * The library's own inventory, where an Apply without edits passes on as it is.
     *
     * @return array{\App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService, \App\Web\Services\SubtitleManager\SubtitleEditFit}
     */
    private function followers(): array
    {
        $this->buildLibrary();
        $languages = new \App\Core\Utils\LanguageUtils();
        $reader = (new \ReflectionClass(\App\Web\Services\SubtitleManager\SubtitleStepTextReader::class))->newInstanceWithoutConstructor();

        return [$this->inventoryService(), new \App\Web\Services\SubtitleManager\SubtitleEditFit($reader, new \App\Web\Services\SubtitleManager\SubtitleStepPresenter($languages, new \App\Web\ValueCatalogs\LanguageCatalog($languages)))];
    }

    private function unusedPreflight(): UploadSubtitlesPreflight
    {
        // The non-upload paths under test never call this required collaborator.
        return (new \ReflectionClass(UploadSubtitlesPreflight::class))->newInstanceWithoutConstructor();
    }

    /** @param array<string, mixed> $body */
    private function request(string $action, array $body): Request
    {
        return new Request('POST', '/ui/subtitles/apply/' . $action, [], ['Host' => 'media.example:8811'], $body, ['action' => $action]);
    }

    private static function json(Response $response): mixed
    {
        return json_decode($response->getBody(), true);
    }

    /** The value at a path through decoded JSON, failing when a step is missing. */
    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            self::assertIsArray($value);
            self::assertArrayHasKey($step, $value);
            $value = $value[$step];
        }

        return $value;
    }
}
