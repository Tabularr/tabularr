<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\MetadataLocks\LockTargetRepository;
use App\MediaServer\MetadataLocks\TitleLocks;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\LockUndoLauncher;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use App\Web\Controllers\MetadataLockController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\CheckedViewRenderer;

/** The sentence on the Sources tab, its Unlock, and the undo of a lock run, over the real view. */
final class MetadataLockControllerTest extends TestCase
{
    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    private bool $refuses = false;

    public function testNothingShowsWhereTheAppLockedNothingOrAnotherServerDid(): void
    {
        self::assertSame('', $this->controller([])->block($this->request('plex'))->getBody());
        self::assertSame('', $this->controller([self::locks()])->block($this->request('jellyfin'))->getBody());
        self::assertSame(400, $this->controller([])->block(new Request('GET', '/x', [], [], [], []))->getStatusCode());
    }

    public function testOneSentenceSaysWhatIsLockedAndOffersUnlock(): void
    {
        $body = $this->controller([self::locks()])->block($this->request('plex'))->getBody();

        self::assertStringContainsString('Tabularr locked the titles and summaries of 34 episodes', $body);
        self::assertStringContainsString('/ui/title/1/metadata-locks/unlock?source=plex', $body);
        self::assertSame(1, substr_count($body, 'inline-status__text'));
    }

    public function testTwoServersAreNamedAndUnlockedTogether(): void
    {
        $body = $this->controller([self::locks('Attic'), self::locks('<Cellar>')])->block($this->request('plex'))->getBody();

        self::assertStringContainsString('Attic: Tabularr locked', $body);
        self::assertStringContainsString('&lt;Cellar&gt;: Tabularr locked', $body);
        self::assertSame(1, substr_count($body, 'hx-post='));
    }

    public function testUnlockQueuesTheTaskForTheTitleFolder(): void
    {
        $body = $this->controller([self::locks()])->unlock($this->request('plex'))->getBody();

        self::assertStringContainsString('<span class="option-name">Unlock Titles and Summaries in Media Servers</span> is queued for this series or movie.', $body);
        self::assertSame([['task_key' => (new TaskRegistry())->keyFor(UnlockMetadataInPlex::class), 'target_paths' => ['/tv/Some Show'], 'trigger_source' => 'manual']], $this->launched);
    }

    public function testARefusedLaunchIsSaid(): void
    {
        $this->refuses = true;
        self::assertStringContainsString('It may not run.', $this->controller([self::locks()])->unlock($this->request('plex'))->getBody());
        self::assertStringContainsString('could not be read', $this->controller([self::locks()], '')->unlock($this->request('plex'))->getBody());
        self::assertSame(400, $this->controller([])->unlock(new Request('GET', '/x', [], [], [], []))->getStatusCode());
    }

    public function testUndoAnswersWithTheRunItLaunchedOrWhyNot(): void
    {
        $undone = $this->controller([])->undo($this->request('plex'));
        self::assertSame([200, 7], [$undone->getStatusCode(), self::data($undone)['job_id'] ?? null]);

        $this->refuses = true;
        self::assertSame(400, $this->controller([])->undo($this->request('plex'))->getStatusCode());
    }

    /** @return array<array-key, mixed> */
    private static function data(Response $response): array
    {
        $body = json_decode($response->getBody(), true);

        return is_array($body) && is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    private static function locks(string $connection = 'Attic'): TitleLocks
    {
        return new TitleLocks('plex', $connection, '2026-11-24 12:00:00', 34, 34, 34, 0, false);
    }

    private function request(string $source): Request
    {
        return new Request('GET', '/x', ['source' => $source], [], [], ['id' => '1']);
    }

    /** @param list<TitleLocks> $locks */
    private function controller(array $locks, string $folder = '/tv/Some Show'): MetadataLockController
    {
        $logger = new SpyLogger();
        $records = self::createStub(FieldLockRepository::class);
        $records->method('ofTitle')->willReturn(Result::successWithArray($locks));
        $targets = self::createStub(LockTargetRepository::class);
        $targets->method('titlePath')->willReturn(Result::successWithString($folder));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return $this->refuses ? Result::invalidArgumentFailure('It may not run.') : Result::successWithArray(['job_id' => 7]);
        });
        $undo = self::createStub(LockUndoLauncher::class);
        $undo->method('launch')->willReturnCallback(fn(): Result => $this->refuses ? Result::invalidArgumentFailure('No.') : Result::successWithArray(['job_id' => 7]));

        return new MetadataLockController($records, $targets, $handler, new TaskRegistry(), $undo, new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'), new ResultHandler($logger), $logger);
    }
}
