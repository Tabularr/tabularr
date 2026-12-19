<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Extensions\ExtensionGroupUsageFinder;
use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Library\Extensions\OpeningRules\OpeningRulesService;
use App\Web\Controllers\OpeningRulesController;
use App\Web\Http\Request;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class OpeningRulesControllerTest extends TestCase
{
    /** @var MockObject&OpeningRulesService */
    private OpeningRulesService $service;
    /** @var Stub&ExtensionGroupService */
    private ExtensionGroupService $extensionGroupService;
    /** @var Stub&ExtensionGroupUsageFinder */
    private ExtensionGroupUsageFinder $usageFinder;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    /** @var MockObject&LoggerInterface */
    private LoggerInterface $logger;
    private OpeningRulesController $controller;

    protected function setUp(): void
    {
        $this->service = $this->createMock(OpeningRulesService::class);
        $this->extensionGroupService = self::createStub(ExtensionGroupService::class);
        $this->usageFinder = self::createStub(ExtensionGroupUsageFinder::class);
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->controller = new OpeningRulesController(
            $this->service,
            $this->extensionGroupService,
            $this->usageFinder,
            $this->viewRenderer,
            $this->resultHandler,
            $this->logger,
        );
    }

    private function choice(OpeningChoiceKind $kind, ?OpeningChoiceKind $fallback = null, string $userApp = ''): OpeningChoice
    {
        return OpeningChoice::validated($kind, $userApp, $fallback)->getValue();
    }

    /** @return list<OpeningRule> */
    private function twoRules(): array
    {
        return [
            new OpeningRule('r1', 'video', $this->choice(OpeningChoiceKind::Preview)),
            new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, $this->choice(OpeningChoiceKind::DefaultApp)),
        ];
    }

    // resolved()

    public function testResolvedReturnsTheResolvedRows(): void
    {
        $this->service->method('resolvedRows')->willReturn([
            ['rule' => $this->twoRules()[0], 'extensions' => ['mkv']],
            ['rule' => $this->twoRules()[1], 'extensions' => []],
        ]);

        $response = $this->controller->resolved(self::createStub(Request::class));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"mkv"', $response->getBody());
        self::assertStringContainsString('"everything_else":true', $response->getBody());
    }

    // openingRulesPartial()

    public function testTheCardIsGivenEveryGroupWithItsTitleAndWhatElseUsesIt(): void
    {
        $this->extensionGroupService->method('getMergedGroups')->willReturn(['video' => ['mkv'], 'my-photos' => ['jpg']]);
        $this->usageFinder->method('describeUsage')->willReturnCallback(static fn(string $group): array => $group === 'video' ? ['A Scanning field'] : []);
        $this->service->method('resolvedRows')->willReturn([]);

        $given = [];
        $this->viewRenderer->expects(self::once())->method('render')
            ->willReturnCallback(static function (string $view, array $data) use (&$given): string {
                $given = $data;
                return $view;
            });

        $response = $this->controller->openingRulesPartial(self::createStub(Request::class));

        self::assertSame('partials/opening-rules-settings.php', $response->getBody());
        self::assertSame([
            ['name' => 'video', 'title' => 'Video', 'extensions' => ['mkv'], 'usedBy' => ['A Scanning field']],
            ['name' => 'my-photos', 'title' => 'My-photos', 'extensions' => ['jpg'], 'usedBy' => []],
        ], $given['groups'] ?? null);
    }

    /** The page keeps the card and the dialog as they are, so a refusal is a message and no card. */
    public function testARefusedChangeAnswersWithAMessageAndNoCard(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(false);
        $request->method('getStringInput')->willReturnMap([['group', '', 'video'], ['kind', '', 'user_app'], ['user_app_name', '', '']]);
        $this->viewRenderer->expects(self::never())->method('render');
        $this->service->expects(self::never())->method('saveRules');

        $response = $this->controller->create($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString(NameMark::fromStars('Choose an app for One of *Your Apps*.'), $response->getBody());
    }

    // create()

    public function testCreateFailsWithAnEmptyGroup(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringInput')->willReturnMap([['group', '', '']]);

        $this->logger->expects(self::once())->method('log')->with(LogLevel::Notice, 'A rule needs a group of files.');

        $response = $this->controller->create($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('A rule needs a group of files', $response->getBody());
    }

    public function testCreateFailsWithAnUnknownChoiceKind(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringInput')->willReturnMap([['group', '', 'video'], ['kind', '', 'not-a-kind']]);

        $response = $this->controller->create($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Unknown choice', $response->getBody());
    }

    public function testCreateInsertsTheNewRuleBeforeEverythingElse(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringInput')->willReturnMap([['group', '', 'audio'], ['kind', '', 'preview'], ['user_app_name', '', '']]);
        $this->service->method('getRules')->willReturn($this->twoRules());
        $this->service->method('resolvedRows')->willReturn([]);

        $saved = null;
        $this->service->expects(self::once())->method('saveRules')
            ->with(self::callback(static function (array $rules) use (&$saved): bool {
                $saved = $rules;
                return true;
            }))
            ->willReturn(Result::success());

        $this->controller->create($request);

        self::assertNotNull($saved);
        self::assertContainsOnlyInstancesOf(OpeningRule::class, $saved);
        self::assertCount(3, $saved);
        self::assertSame('audio', $saved[1]->group);
        self::assertTrue($saved[2]->isEverythingElse(), 'Everything else must stay last.');
    }

    // update()

    public function testUpdateReturns404WhenTheRuleIsMissing(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringRoute')->willReturn('missing');
        $request->method('getStringInput')->willReturnMap([['group', '', 'video'], ['kind', '', 'preview'], ['user_app_name', '', '']]);
        $this->service->method('getRules')->willReturn($this->twoRules());

        $response = $this->controller->update($request);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testUpdateKeepsTheEverythingElseGroupEvenIfTheRequestNamesAnother(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringRoute')->willReturn(OpeningRule::EVERYTHING_ELSE);
        $request->method('getStringInput')->willReturnMap([['group', '', 'video'], ['kind', '', 'ask'], ['user_app_name', '', '']]);
        $this->service->method('getRules')->willReturn($this->twoRules());
        $this->service->method('resolvedRows')->willReturn([]);

        $saved = null;
        $this->service->expects(self::once())->method('saveRules')
            ->with(self::callback(static function (array $rules) use (&$saved): bool {
                $saved = $rules;
                return true;
            }))
            ->willReturn(Result::success());

        $this->controller->update($request);

        self::assertNotNull($saved);
        self::assertContainsOnlyInstancesOf(OpeningRule::class, $saved);
        self::assertSame(OpeningRule::EVERYTHING_ELSE, $saved[1]->group, 'The group must not change to "video".');
        self::assertSame(OpeningChoiceKind::Ask, $saved[1]->choice->kind);
    }

    // delete()

    public function testDeleteRefusesToRemoveEverythingElse(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringRoute')->willReturn(OpeningRule::EVERYTHING_ELSE);
        $this->service->method('getRules')->willReturn($this->twoRules());

        $this->service->expects(self::never())->method('saveRules');

        $response = $this->controller->delete($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('cannot be deleted', $response->getBody());
    }

    public function testDeleteRemovesTheNamedRule(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringRoute')->willReturn('r1');
        $this->service->method('getRules')->willReturn($this->twoRules());
        $this->service->method('resolvedRows')->willReturn([]);

        $saved = null;
        $this->service->expects(self::once())->method('saveRules')
            ->with(self::callback(static function (array $rules) use (&$saved): bool {
                $saved = $rules;
                return true;
            }))
            ->willReturn(Result::success());

        $this->controller->delete($request);

        self::assertNotNull($saved);
        self::assertContainsOnlyInstancesOf(OpeningRule::class, $saved);
        self::assertCount(1, $saved);
        self::assertTrue($saved[0]->isEverythingElse());
    }

    // reorder()

    public function testReorderKeepsEverythingElseLastEvenIfSentFirst(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getBodyParam')->willReturn([OpeningRule::EVERYTHING_ELSE, 'r1']);
        $this->service->method('getRules')->willReturn($this->twoRules());
        $this->service->method('resolvedRows')->willReturn([]);

        $saved = null;
        $this->service->expects(self::once())->method('saveRules')
            ->with(self::callback(static function (array $rules) use (&$saved): bool {
                $saved = $rules;
                return true;
            }))
            ->willReturn(Result::success());

        $this->controller->reorder($request);

        self::assertNotNull($saved);
        self::assertContainsOnlyInstancesOf(OpeningRule::class, $saved);
        self::assertSame('r1', $saved[0]->id);
        self::assertTrue($saved[1]->isEverythingElse());
    }

    public function testReorderIgnoresAnIdThatDoesNotExist(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getBodyParam')->willReturn(['ghost', 'r1']);
        $this->service->method('getRules')->willReturn($this->twoRules());
        $this->service->method('resolvedRows')->willReturn([]);

        $saved = null;
        $this->service->expects(self::once())->method('saveRules')
            ->with(self::callback(static function (array $rules) use (&$saved): bool {
                $saved = $rules;
                return true;
            }))
            ->willReturn(Result::success());

        $this->controller->reorder($request);

        self::assertNotNull($saved);
        self::assertContainsOnlyInstancesOf(OpeningRule::class, $saved);
        self::assertCount(2, $saved);
        self::assertSame('r1', $saved[0]->id);
    }

    public function testReorderFailsWhenOrderIsNotAList(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getBodyParam')->willReturn('not-a-list');

        $response = $this->controller->reorder($request);

        self::assertSame(422, $response->getStatusCode());
    }
}
