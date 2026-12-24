<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Runtime;

use App\Config\SettingsRegistry;
use App\Core\Utils\Json;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Runtime\SaveDuringCompactionGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Background\HeldWorkPause;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A save a person makes on a page during a long compaction is answered at once with what happens and
 * that nothing was saved, in the shape the page reads, and every other request goes on.
 */
final class SaveDuringCompactionGateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SENTENCE = 'Tabularr is compacting its database, so it cannot save a change or start a task until that has finished. Nothing was saved or started. Try again in a few minutes.';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('save-gate');
    }

    public function testASaveOfAPageIsAnsweredAtOnceInTheShapeItsSenderReads(): void
    {
        $started = hrtime(true);
        $htmx = $this->during(new Request('POST', '/settings/save', [], ['HX-Request' => 'true']));
        $script = $this->during(new Request('POST', '/ui/media/column-presets/save', [], ['Accept' => 'application/json']));
        $form = $this->during(new Request('POST', '/claim', [], ['Sec-Fetch-Mode' => 'navigate', 'Accept' => 'text/html']));

        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9, 'A save that waited would hold one of the few web workers.');
        foreach ([$htmx, $script, $form] as $answer) {
            self::assertSame(503, $answer?->getStatusCode());
            self::assertSame((string) SettingsRegistry::API_COMPACTION_RETRY_AFTER_SECONDS, $answer->getHeaders()['Retry-After'] ?? null);
            self::assertSame(SaveDuringCompactionGate::CODE, $answer->getHeaders()[SaveDuringCompactionGate::HEADER] ?? null);
        }
        self::assertSame(self::SENTENCE, $htmx?->getBody());
        self::assertSame(['ok' => false, 'error' => self::SENTENCE, 'code' => 'database_compaction'], Json::decodeObjectOrEmpty((string) $script?->getBody()));
        self::assertStringContainsString(self::SENTENCE, (string) $form?->getBody());
    }

    /** @return iterable<string, array{string, string}> */
    public static function requestsThatGoOn(): iterable
    {
        yield 'a page' => ['GET', '/media'];
        yield 'signing in, which has a wait of its own' => ['POST', '/login'];
        yield 'the power menu' => ['POST', '/ui/system/power/restart'];
        yield 'the video on the screen' => ['POST', '/ui/files/12/hls/0/alive'];
        yield 'a count of the selection' => ['POST', '/ui/media/selection/summary'];
        yield 'a stop of a task, which answers for itself' => ['POST', '/ui/tasks/7/cancel'];
        yield 'a preview in a dialog' => ['POST', '/partials/ctx-dialog/edit-tracks/preview'];
    }

    #[DataProvider('requestsThatGoOn')]
    public function testARequestThatSavesNothingGoesOn(string $method, string $path): void
    {
        self::assertNull($this->during(new Request($method, $path)));
    }

    /** @return iterable<string, array{string, string, bool}> The database that is held, the route, and whether the save is refused. */
    public static function savesByDatabase(): iterable
    {
        yield 'a setting, while runtime.db is compacted' => ['runtime', '/settings/save', false];
        yield 'a task that is started, while runtime.db is compacted' => ['runtime', '/ui/tasks/launch', false];
        yield 'a preset, while runtime.db is compacted' => ['runtime', '/ui/media/column-presets/save', false];
        yield 'a backup that is restored writes both' => ['runtime', '/ui/system/backups/restore', true];
        yield 'a tag locks both' => ['runtime', '/ui/tags/editor/12/merge', true];
        yield 'a tag of one title locks both' => ['runtime', '/ui/title/4/tags/hide', true];
        yield 'a setting, while the main database is compacted' => ['main', '/settings/save', true];
        yield 'a backup that is restored, between two steps' => ['', '/ui/system/backups/restore', false];
        yield 'a setting, between two steps' => ['', '/settings/save', false];
    }

    /** One database is compacted after the other, so a save is refused only while its own takes no write. */
    #[DataProvider('savesByDatabase')]
    public function testASaveIsRefusedOnlyWhileItsDatabaseTakesNoWrite(string $database, string $path, bool $refused): void
    {
        $answer = $this->during(new Request('POST', $path), $database);

        self::assertSame($refused ? 503 : null, $answer?->getStatusCode());
    }

    /** The compaction of a small database is over before anybody notices, and its save is made. */
    public function testASaveThatGetsItsTurnWithinTheFirstSecondsIsMade(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->folder, sinceSeconds: 0);
        $holder->end();

        self::assertNull((new SaveDuringCompactionGate($pause, new SpyLogger()))->answer(new Request('POST', '/settings/save')));
        self::assertNull((new SaveDuringCompactionGate(HeldWorkPause::none($this->folder), new SpyLogger()))->answer(new Request('POST', '/settings/save')));
    }

    /** A package that replaces the program keeps nobody from saving, because the database takes writes. */
    public function testASaveGoesOnWhileAPackageReplacesTheProgram(): void
    {
        self::assertNull((new SaveDuringCompactionGate(HeldWorkPause::replacing($this->folder), new SpyLogger()))->answer(new Request('POST', '/settings/save')));
    }

    private function during(Request $request, ?string $database = null): ?Response
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->folder, sinceSeconds: 60, database: $database);
        try {
            return (new SaveDuringCompactionGate($pause, new SpyLogger()))->answer($request);
        } finally {
            $holder->end();
        }
    }
}
