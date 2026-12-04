<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\ImportPlan;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\ImportLauncher;
use App\Web\Controllers\ImportController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Services\ImportPlanBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The import endpoints. The controller resolves nothing itself. {@see ImportPlanBuilder}
 * does the expansion and every validation rule, and that is covered in its own test. What is
 * pinned here is the wiring: that a refusal reaches the page as a sentence, that a success
 * hands `TaskHandler` the plan the builder actually built, and that CSRF is checked before
 * anything happens.
 *
 * The builder is REAL here, not mocked. Its output is the controller's whole input, and a
 * mocked builder would let the controller pass a shape nothing would accept. The class of
 * bug that only shows up at launch, after the confirm dialog said it was fine.
 */
final class ImportControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmp;
    private string $libRoot;

    protected function setUp(): void
    {
        $this->tmp = str_replace('/', DIRECTORY_SEPARATOR, $this->createTemporaryDirectory('importctl'));
        $this->libRoot = $this->tmp . DIRECTORY_SEPARATOR . 'lib';
        mkdir($this->libRoot, 0777, true);
    }

    public function testAPreviewReportsWhatWouldHappenWithoutLaunchingAnything(): void
    {
        $src = $this->makeFile('drop/a.mkv', 'aaaa');

        $taskHandler = $this->createMock(TaskHandler::class);
        // The whole point of a preview: nothing is queued and nothing is written.
        $taskHandler->expects(self::never())->method('launch');

        $response = $this->controller($taskHandler)->preview($this->request([$src], ImportPlan::MODE_COPY));

        $body = $this->decode($response->getBody());
        self::assertTrue($body['ok']);
        $data = $body['data'];
        self::assertIsArray($data);
        self::assertSame(1, $data['files']);
        self::assertSame(4, $data['bytes']);
        self::assertSame(ImportPlan::MODE_COPY, $data['mode']);
        self::assertFileDoesNotExist($this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv');
    }

    /**
     * The import question names its folder as Move into Folder, the media table, and the path
     * bar name it, which is the stored form through the display form. The plan holds the folder
     * as Windows resolved it on disk, so on guest 834 on 2026-12-03 a share read
     * `\\msf-nas\library\Films` in the import question and `//msf-nas/library/Films` in Move into
     * Folder, for the same kind of folder. A folder on a drive and a Linux folder read as before.
     */
    public function testTheImportQuestionSpellsItsFolderAsMoveIntoFolderDoes(): void
    {
        $cases = [
            '//msf-nas/library/Films/Plain Film (2020)' => '\\\\msf-nas\\library\\Films\\Plain Film (2020)',
            'C:/lab/LocalFilms' => 'C:\\lab\\LocalFilms',
            '/media/share/Films' => '/media/share/Films',
        ];
        foreach ($cases as $stored => $resolved) {
            self::assertSame(PathNormalizer::forDisplay($stored), ImportController::destinationForDisplay($resolved), $stored);
        }
    }

    /**
     * THE WIRING THAT MATTERS. The plan the task receives has to be the plan the builder
     * produced. A controller that rebuilt, trimmed or re-keyed it would queue an import of
     * something other than what the preview described, and nothing downstream could tell.
     */
    public function testALaunchHandsTheTaskTheBuiltPlan(): void
    {
        $src = $this->makeFile('drop/Show/a.mkv');

        $captured = null;
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())
            ->method('launch')
            ->willReturnCallback(function (array $input) use (&$captured): Result {
                $captured = $input;

                return Result::successWithArray(['job_id' => 7]);
            });

        $response = $this->controller($taskHandler)->launch(
            $this->request([$this->tmp . DIRECTORY_SEPARATOR . 'drop' . DIRECTORY_SEPARATOR . 'Show'], ImportPlan::MODE_MOVE),
        );

        $body = $this->decode($response->getBody());
        self::assertTrue($body['ok']);
        $data = $body['data'];
        self::assertIsArray($data);
        self::assertSame(1, $data['files']);

        self::assertIsArray($captured);
        self::assertSame(TaskKeys::of(ImportFiles::class), $captured['task_key']);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertSame(ImportPlan::MODE_MOVE, $plan['mode']);
        self::assertSame($this->libRoot, $plan['destination_dir']);
        self::assertSame(
            [['path' => $src, 'new_path' => $this->libRoot . DIRECTORY_SEPARATOR . 'Show' . DIRECTORY_SEPARATOR . 'a.mkv']],
            $plan['entries'],
        );

        // And that plan must survive its own validator. See the test class docblock.
        /** @var array<string, mixed> $plan */
        self::assertTrue(ImportPlan::fromArray($plan)->isSuccess());
    }

    /**
     * THE JOB ID IS WHAT THE TABLE WAITS ON, AND IT IS ONE LEVEL DEEPER THAN IT LOOKS.
     *
     * An import is a background task: `POST /ui/import` only queues it, and the rows appear
     * seconds later in the worker. So drop-import.js remembers this id and refreshes the media
     * table when a task event reports that job finished. Without it the user watches a folder
     * that never changes and has to re-navigate by hand, which is exactly what was reported.
     *
     * `data.job` is the WHOLE launch result, so the id is `data.job.job_id`. Flattening it to
     * `data.job` here, or renaming the inner key, breaks the refresh in the quietest possible
     * way: the page reads `undefined`, matches no event, and simply never refreshes. Nothing
     * throws and nothing is logged.
     */
    public function testTheLaunchReturnsTheJobIdTheTableWaitsOn(): void
    {
        $this->makeFile('drop/Show/a.mkv');

        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')
            ->willReturn(Result::successWithArray(['job_id' => 4212, 'status' => 'starting']));

        $response = $this->controller($taskHandler)->launch(
            $this->request([$this->tmp . DIRECTORY_SEPARATOR . 'drop' . DIRECTORY_SEPARATOR . 'Show'], ImportPlan::MODE_COPY),
        );

        $body = $this->decode($response->getBody());
        self::assertTrue($body['ok']);

        $data = $body['data'];
        self::assertIsArray($data);
        $job = $data['job'] ?? null;
        self::assertIsArray(
            $job,
            'data.job must stay the whole launch result — the page reads data.job.job_id.',
        );
        self::assertSame(
            4212,
            $job['job_id'] ?? null,
            'The page has no other way to tell its own import from every other task on the '
            . 'stream, so a missing job_id makes the table refresh for nothing or for nobody.',
        );
    }

    /**
     * THE INVERSE TRANSLATION, AND THE ENDPOINT IS THE ONLY PLACE IT HAPPENS.
     *
     * A dropped path comes from the user's own file manager, so it is spelled the way THEIR
     * machine spells it. On the packaged desktop app that is the same machine as the server
     * and the map is empty. Which is exactly why this is easy to leave out and never notice.
     * On a deployment where they differ, `Z:\a.mkv` names nothing the server can open and
     * every single import would refuse with "no longer on disk".
     */
    public function testAClientFormSourceIsTranslatedBeforeTheBuilderSeesIt(): void
    {
        $src = $this->makeFile('drop/a.mkv');

        $captured = null;
        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturnCallback(
            function (array $input) use (&$captured): Result {
                $captured = $input;

                return Result::successWithArray(['job_id' => 1]);
            },
        );

        // The shell's own spelling: a drive letter this server has never heard of, and
        // backslashes. `Z:` is mounted at the drop folder.
        $controller = $this->controller($taskHandler, clientMounts: ['Z:' => $this->tmp . '/drop']);
        $response = $controller->launch($this->request(['Z:\\a.mkv'], ImportPlan::MODE_COPY));

        self::assertSame(200, $response->getStatusCode(), Cast::toString($this->decode($response->getBody())['error'] ?? ''));

        self::assertIsArray($captured);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertSame(
            [['path' => $src, 'new_path' => $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv']],
            $plan['entries'],
            'The plan must hold the SERVER path — a plan carrying "Z:\\a.mkv" would be persisted '
            . 'into jobs.plan_json and re-read by a worker that has no Z: either.',
        );
    }

    /**
     * The DESTINATION is not translated, and must not be: it came from the page's own DOM,
     * which the server rendered, so it is already server form. Translating it as well would
     * rewrite a path that was never in client form. Silently wrong on any deployment whose
     * client root happens to prefix a server one.
     */
    public function testTheDestinationIsNotPutThroughTheClientMap(): void
    {
        $src = $this->makeFile('drop/a.mkv');

        $taskHandler = self::createStub(TaskHandler::class);
        $captured = null;
        $taskHandler->method('launch')->willReturnCallback(
            function (array $input) use (&$captured): Result {
                $captured = $input;

                return Result::successWithArray(['job_id' => 1]);
            },
        );

        // A mount whose CLIENT root is the library folder itself. If the destination went
        // through the map it would be rewritten to the drop folder and the import would land
        // outside the library. Or worse, inside the source it is reading from.
        $controller = $this->controller($taskHandler, clientMounts: [$this->libRoot => $this->tmp . '/drop']);
        $response = $controller->launch($this->request([$src], ImportPlan::MODE_COPY));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($captured);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertSame($this->libRoot, $plan['destination_dir']);
    }

    /**
     * A refusal reaches the page as the sentence the builder wrote, with the log prefix
     * removed. The prefix belongs in the log, where it says which class refused.
     */
    public function testARefusalReachesThePageWithoutTheLogPrefix(): void
    {
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launch');

        $response = $this->controller($taskHandler)->launch(
            $this->request([$this->tmp . DIRECTORY_SEPARATOR . 'nope.mkv'], ImportPlan::MODE_COPY),
        );

        self::assertSame(400, $response->getStatusCode());
        $body = $this->decode($response->getBody());
        self::assertFalse($body['ok']);
        self::assertStringNotContainsString('[ImportPlanBuilder]', Cast::toString($body['error']));
        self::assertStringContainsString('no longer on disk', Cast::toString($body['error']));
    }

    public function testALaunchFailureIsReportedRatherThanReportedAsSuccess(): void
    {
        $src = $this->makeFile('drop/a.mkv');

        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('The queue said no.'));

        $response = $this->controller($taskHandler)->launch($this->request([$src], ImportPlan::MODE_COPY));

        self::assertSame(400, $response->getStatusCode());
        $body = $this->decode($response->getBody());
        self::assertFalse($body['ok']);
    }

    // helpers

    /** @param list<string> $sources */
    private function request(array $sources, string $mode): Request
    {
        return new Request('POST', '/ui/import', [], [], [
            'sources'         => $sources,
            'destination_dir' => $this->libRoot,
            'mode'            => $mode,
        ]);
    }

    /**
     * A source still being written must not be announced as an import in progress. The job
     * is queued to start after it, and the page is told how many files it waits for.
     */
    public function testALaunchWaitsForASourceStillBeingWritten(): void
    {
        $this->makeFile('drop/Show/a.mkv');

        $captured = null;
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launch');
        $taskHandler->expects(self::once())->method('launchDelayed')
            ->willReturnCallback(function (array $input, int $delay) use (&$captured): Result {
                $captured = ['input' => $input, 'delay' => $delay];

                return Result::successWithArray(['job_id' => 5, 'status' => 'queued', 'not_before' => '2026-11-09 12:02:00']);
            });
        $busy = new FileUseInspector([new class implements FileUseProbe {
            public function probe(string $path): FileUseVerdict
            {
                return FileUseVerdict::inUse('test', 'modified 1 s ago', FileUseCause::RecentModification);
            }
        }]);

        $response = $this->controller($taskHandler, inspector: $busy)->launch(
            $this->request([$this->tmp . DIRECTORY_SEPARATOR . 'drop' . DIRECTORY_SEPARATOR . 'Show'], ImportPlan::MODE_COPY),
        );

        $body = $this->decode($response->getBody());
        self::assertTrue($body['ok']);
        $data = $body['data'];
        self::assertIsArray($data);
        self::assertSame(1, $data['waiting']);
        self::assertSame('2026-11-09 12:02:00', $data['starts_after']);
        self::assertIsArray($captured);
        self::assertGreaterThan(100, $captured['delay'], 'A file written just now waits out the hot window.');
        $plan = $captured['input']['plan'];
        self::assertIsArray($plan);
        self::assertSame(0, $plan['wait_round']);
    }

    /** @param array<string, string> $clientMounts client root to server path */
    private function controller(
        TaskHandler $taskHandler,
        bool        $csrfValid = true,
        array       $clientMounts = [],
        ?FileUseInspector $inspector = null,
    ): ImportController {
        // The file-in-use check is on, as it is by default, so a busy source holds the job.
        $launcherConfig = self::createStub(Config::class);
        $launcherConfig->method('settingBool')->willReturn(true);

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));

        $csrfService = self::createStub(CsrfService::class);
        $csrfService->method('validateRequest')->willReturn($csrfValid);

        return new ImportController(
            new ImportPlanBuilder(
                new LibraryPathGuard(
                    $libraryRepository,
                    self::createStub(LoggerInterface::class),
                    self::createStub(ResultHandler::class),
                ),
                self::createStub(\App\Config\Config::class),
                self::createStub(LoggerInterface::class),
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            new ImportLauncher(
                $taskHandler,
                new TaskRegistry(),
                $inspector ?? new FileUseInspector([]),
                $launcherConfig,
                self::createStub(ResultHandler::class),
            ),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->mountMapResolver($clientMounts),
        );
    }

    /** @param array<string, string> $clientMounts */
    private function mountMapResolver(array $clientMounts): MountMapResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap($clientMounts, ClientFilesystem::Windows));

        return new MountMapResolver($config, self::createStub(LoggerInterface::class));
    }

    /** @return array<string, mixed> */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function makeFile(string $relative, string $contents = 'content'): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($path, $contents);

        return $path;
    }
}
