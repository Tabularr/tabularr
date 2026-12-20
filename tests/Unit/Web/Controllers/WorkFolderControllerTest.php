<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\WorkFolderSummary;
use App\Library\Libraries\WorkFolderSummaryRepository;
use App\Library\Services\WorkFolderService;
use App\Web\Controllers\WorkFolderController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Work folders section of Settings, Libraries, its Remove, and the check the task picker
 * makes on a folder outside every library before it launches there.
 */
#[AllowMockObjectsWithoutExpectations]
final class WorkFolderControllerTest extends TestCase
{
    private const string FOLDER = '/downloads/Shows';

    // check()

    /** The picker asks with no path when its folder step opens, and hears whether outside tasks are allowed. */
    public function testACheckWithNoPathAnswersWhetherOutsideTasksAreAllowed(): void
    {
        self::assertSame(
            ['ok' => false, 'allowed' => true, 'status' => 'empty', 'message' => ''],
            self::json($this->controller(allowed: true)->check(self::checkRequest(''))),
        );
        self::assertFalse(self::json($this->controller(allowed: false)->check(self::checkRequest('')))['allowed']);
    }

    public function testACheckWhileRefusedNamesTheSettingAndPlansNothing(): void
    {
        $service = $this->createMock(WorkFolderService::class);
        $service->expects(self::never())->method('preview');

        $answer = self::json($this->controller(allowed: false, service: $service)->check(self::checkRequest(self::FOLDER)));

        self::assertFalse($answer['ok']);
        self::assertSame(NameMark::fromStars('*Tasks Outside Libraries* is *Refused* in ') . NameMark::of(SettingsPath::General->value) . '.', $answer['message']);
    }

    /** Each status is one sentence naming what the launch would run in. */
    public function testACheckNamesWhatTheLaunchWouldRunIn(): void
    {
        $cases = [
            'create'      => 'Creates the work folder "Shows" at ' . self::FOLDER . '.',
            'work_folder' => 'Runs in the work folder "Shows".',
            'library'     => 'Runs in the library "Shows".',
        ];
        foreach ($cases as $status => $sentence) {
            $service = self::createStub(WorkFolderService::class);
            $service->method('preview')->willReturn(Result::successWithArray(['status' => $status, 'name' => 'Shows', 'path' => self::FOLDER]));

            self::assertSame(
                ['ok' => true, 'allowed' => true, 'status' => $status, 'message' => $sentence],
                self::json($this->controller(allowed: true, service: $service)->check(self::checkRequest(self::FOLDER))),
                $status,
            );
        }
    }

    public function testARefusedCheckCarriesTheRefusal(): void
    {
        $service = self::createStub(WorkFolderService::class);
        $service->method('preview')->willReturn(Result::invalidArgumentFailure('A task cannot run on /, because it is the root of a filesystem.'));

        $answer = self::json($this->controller(allowed: true, service: $service)->check(self::checkRequest('/')));

        self::assertSame(['ok' => false, 'allowed' => true, 'status' => 'refused', 'message' => 'A task cannot run on /, because it is the root of a filesystem.'], $answer);
    }

    // sectionHtml()

    /** With nothing to list and nothing able to create one, the section is absent. */
    public function testTheSectionIsAbsentWithNoWorkFolderWhileRefused(): void
    {
        $html = $this->controller(allowed: false)->sectionHtml();

        self::assertSame('<section id="work-folders" hidden></section>', trim($html));
    }

    public function testTheSectionSaysHowOneIsCreatedWhileAllowedAndEmpty(): void
    {
        $html = $this->controller(allowed: true)->sectionHtml();

        self::assertStringContainsString('<h2>Work Folders</h2>', $html);
        self::assertStringContainsString('No work folders yet. A task run on a folder outside every library creates one.', $html);
    }

    /** A work folder that exists is listed while refused, because it still runs. */
    public function testEachWorkFolderIsListedWithItsFilesLinkAndItsRemoval(): void
    {
        $html = $this->controller(allowed: false, summaries: [
            new WorkFolderSummary(13, 'dirty', 'dirty "subs"', '/work/dirty', 1279, null),
        ])->sectionHtml();

        self::assertStringContainsString('href="/media?work_folder_id=13"', $html);
        self::assertStringContainsString('1,279', $html);
        self::assertStringContainsString('Never', $html);
        self::assertStringContainsString(
            'data-confirm-question="This removes the work folder &quot;dirty &quot;subs&quot;&quot; and permanently deletes the scanned data of its 1,279 files. The files on disk stay."',
            $html,
        );
        self::assertStringContainsString('data-action="libraries.remove-work-folder"', $html);
        self::assertStringContainsString('data-work-folder-id="dirty"', $html);
    }

    // remove()

    /** Remove queues the purge of the work folder's rows, which removes it afterwards, and answers the job. */
    public function testRemoveQueuesThePurgeThatRemovesTheWorkFolderAndAnswersItsJob(): void
    {
        $service = $this->createMock(WorkFolderService::class);
        $service->expects(self::once())->method('removalPath')->with('dirty')->willReturn(Result::successWithString('/work/dirty'));
        $service->expects(self::never())->method('forget');
        $tasks = $this->createMock(\App\Tasks\Execution\TaskHandler::class);
        $tasks->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $launch): bool => $launch['options'] === [
                'purge_path' => '/work/dirty', 'then_remove' => 'work-folder', 'remove_key' => 'dirty',
            ]))
            ->willReturn(Result::successWithArray(['job_id' => 41]));

        $response = $this->controller(allowed: true, service: $service, tasks: $tasks)->remove(self::removeRequest('dirty'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'message' => NameMark::fromStars('*Purge Scanned Data* queued.'), 'data' => ['job_id' => 41]], self::json($response));
    }

    public function testAFailedRemovalSaysSo(): void
    {
        $service = self::createStub(WorkFolderService::class);
        $service->method('removalPath')->willReturn(Result::invalidArgumentFailure('No work folder has the ID dirty.'));

        $response = $this->controller(allowed: true, service: $service)->remove(self::removeRequest('dirty'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('The work folder was not removed. No work folder has the ID dirty.', self::json($response)['error']);
    }

    public function testARemovalWithNoIdRemovesNothing(): void
    {
        $service = $this->createMock(WorkFolderService::class);
        $service->expects(self::never())->method('removalPath');

        $response = $this->controller(allowed: true, service: $service)->remove(self::removeRequest(''));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testChecksTrimPathsAndCarryTheDisabledSetting(): void
    {
        $service = $this->createMock(WorkFolderService::class);
        $service->expects(self::once())->method('preview')->with(self::FOLDER)
            ->willReturn(Result::successWithArray(['status' => 'library', 'name' => 'Shows', 'path' => self::FOLDER]));
        self::assertTrue(self::json($this->controller(allowed: true, service: $service)->check(self::checkRequest('  ' . self::FOLDER . '  ')))['ok']);
        $answer = self::json($this->controller(allowed: false)->check(self::checkRequest(self::FOLDER)));
        self::assertSame([false, false, 'refused'], [$answer['ok'], $answer['allowed'], $answer['status']]);
        self::assertSame('empty', self::json($this->controller(allowed: true)->check(self::checkRequest('  ')))['status']);
    }

    public function testRemovalTrimsTheId(): void
    {
        $service = $this->createMock(WorkFolderService::class);
        $service->expects(self::once())->method('removalPath')->with('dirty')->willReturn(Result::successWithString('/work/dirty'));
        $tasks = self::createStub(\App\Tasks\Execution\TaskHandler::class);
        $tasks->method('launch')->willReturn(Result::successWithArray(['job_id' => 42]));
        self::assertSame(200, $this->controller(allowed: true, service: $service, tasks: $tasks)->remove(self::removeRequest('  dirty  '))->getStatusCode());
    }

    public function testFailedSummaryReadKeepsTheExistingErrorOrReportsTheReadFailure(): void
    {
        $logger = new SpyLogger();
        $repository = self::createStub(WorkFolderSummaryRepository::class);
        $repository->method('listSummaries')->willReturn(Result::databaseFailure('Read unavailable.'));
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::exactly(2))->method('render')->willReturnCallback(
            static function (string $template, array $data): string {
                self::assertSame('partials/settings/libraries/work-folders.php', $template);
                self::assertSame([], $data['work_folders']);
                self::assertFalse($data['tasks_outside_allowed']);
                self::assertIsString($data['work_folder_error']);
                return $data['work_folder_error'];
            },
        );
        $controller = new WorkFolderController(
            self::createStub(WorkFolderService::class),
            $repository,
            self::createStub(Config::class),
            $renderer,
            new ResultHandler($logger),
            $logger,
            new \App\Tasks\System\PurgeScannedDataLauncher(self::createStub(\App\Tasks\Execution\TaskHandler::class), new \App\Tasks\Execution\TaskRegistry(), new ResultHandler($logger)),
        );

        self::assertSame('The work folders could not be read. ' . ReaderMessage::DATABASE_ERROR, $controller->sectionHtml());
        self::assertSame('Removal refused.', $controller->sectionHtml('Removal refused.'));
    }

    /** @param list<WorkFolderSummary> $summaries */
    private function controller(bool $allowed, ?WorkFolderService $service = null, array $summaries = [], ?\App\Tasks\Execution\TaskHandler $tasks = null): WorkFolderController
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'tasks_outside_libraries' && $allowed,
        );
        $repository = self::createStub(WorkFolderSummaryRepository::class);
        $repository->method('listSummaries')->willReturn(Result::successWithArray($summaries));

        return new WorkFolderController(
            $service ?? self::createStub(WorkFolderService::class),
            $repository,
            $config,
            new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views'),
            new ResultHandler($logger),
            $logger,
            new \App\Tasks\System\PurgeScannedDataLauncher($tasks ?? self::createStub(\App\Tasks\Execution\TaskHandler::class), new \App\Tasks\Execution\TaskRegistry(), new ResultHandler($logger)),
        );
    }

    private static function checkRequest(string $path): Request
    {
        return new Request('GET', '/ui/work-folders/check', ['path' => $path]);
    }

    private static function removeRequest(string $id): Request
    {
        return new Request('POST', '/settings/libraries/work-folders/remove', [], [], ['id' => $id]);
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
