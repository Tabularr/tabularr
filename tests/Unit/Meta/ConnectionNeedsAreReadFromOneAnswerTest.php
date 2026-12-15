<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionRole;
use App\Notifications\NotificationEventType;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RecentChangesSyncSystemTask;
use App\Web\Config\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\PHPStan\Rules\ConnectionNeedMustUseAuthorityRule;
use Tests\Support\StubConnectionRegistry;

/**
 * Every place that offers work a connection must serve reads `ProviderAvailability` for whether it
 * is connected, and shows `ProviderAvailability::unmetSentence()` while it is not: Run Task, the
 * schedules on System Schedules and the scheduler that passes over them, the Metadata Matches card
 * of Media Server Matching, the notification event a media server sends, the Sync Title Tags run,
 * and Setup's Connections, Libraries, Automation, Features, First Scan, and Summary, and its rail. A place that
 * decided it by itself would drift from the others, which is how Setup asked for a media server
 * one step after it counted the files. `ConnectionNeedMustUseAuthorityRule` keeps the sentence in
 * `ConnectionNeed`, and this test keeps each place on the answer. Run Task offers a source in a
 * task's option, such as Write Artwork Files' Artwork Source, on the same answer.
 */
final class ConnectionNeedsAreReadFromOneAnswerTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** @return iterable<string, array{0: string, 1: string}> each place, and the call through which it reads the answer */
    public static function surfaces(): iterable
    {
        yield 'Run Task' => ['src/Tasks/Execution/TaskConnectionPreflight.php', '$this->providerAvailability->unservedTypes(self::needOf($definition))'];
        yield 'a source Run Task offers in a task option' => ['src/Tasks/Execution/TaskConnectionPreflight.php', '$this->providerAvailability->meets(ConnectionNeed::anyOfTypes($types))'];
        yield 'a schedule of a task that needs a connection' => ['src/Scheduling/UnschedulableTaskSchedules.php', '$this->providerAvailability->unmetSentence(TaskConnectionPreflight::needOf($definition))'];
        yield 'the scheduler passing over such a schedule' => ['src/Scheduling/SchedulingDuty.php', '$this->unschedulable->connectionReason($schedule)'];
        yield 'the row on System Schedules' => ['src/Web/Controllers/ScheduleController.php', '$this->unschedulable->connectionReasons($schedules)'];
        yield 'Setup, Automation' => ['src/Web/Setup/SetupSchedules.php', '$this->unschedulable->connectionReason($recent)'];
        yield 'Setup, Summary' => ['src/Web/Setup/SetupChecklist.php', '$this->unschedulable->connectionReason($recent)'];
        yield 'Setup, Features' => ['src/Web/Setup/SetupFeaturesStep.php', '$this->providerAvailability->unmetSentence($need)'];
        yield 'Setup, the rail and Summary of Features' => ['src/Web/Setup/SetupChecklist.php', '$this->providerAvailability->unmetSentence($need)'];
        yield 'Setup, Connections, Libraries, and First Scan' => ['src/Web/Controllers/SetupController.php', '$this->providerAvailability->unmetSentence(ConnectionNeed::managerOrServer())'];
        yield 'a notification event' => ['src/Web/Controllers/NotificationController.php', '$this->providerAvailability->unmetSentence($need)'];
        yield 'the Media Server Matching card' => ['src/Web/Services/MatchesOverview.php', '$this->providerAvailability->unmetSentence(ConnectionNeed::server())'];
        yield 'Sync Title Tags' => ['src/Tasks/System/SyncTitleTagsSystemTask.php', '$this->providerAvailability->unmetSentence(ConnectionNeed::managerOrServer())'];
    }

    #[DataProvider('surfaces')]
    public function testEachPlaceReadsTheOneAnswer(string $file, string $call): void
    {
        $source = (string) file_get_contents(self::ROOT . '/' . $file);

        self::assertStringContainsString($call, $source, $file . ' decides by itself whether its work has the connection it needs.');
    }

    /** The views show what the answer said and decide nothing about connections themselves. */
    public function testTheViewsShowTheAnswerTheyAreGiven(): void
    {
        $views = [
            'src/Web/Views/partials/setup/connections.php' => '$appsNeeded',
            'src/Web/Views/partials/setup/libraries.php' => '$appsNeeded',
            'src/Web/Views/partials/setup/first-scan.php' => '$appsNeeded',
            'src/Web/Views/partials/setup/automation.php' => "\$schedules['recentChangesNeeds']",
            'src/Web/Views/partials/setup/features.php' => "\$entry['needs']",
            'src/Web/Views/partials/settings/notifications/target-modal.php' => "\$event['needs']",
            'src/Web/Views/partials/review-matches-overview.php' => '$step->needs',
        ];
        foreach ($views as $file => $answer) {
            $source = (string) file_get_contents(self::ROOT . '/' . $file);
            self::assertStringContainsString($answer, $source, $file);
            self::assertDoesNotMatchRegularExpression('/ProviderAvailability|ConnectionRegistry|ConnectionRole::/', $source, $file . ' reads the connections itself.');
        }
    }

    /**
     * A script never words a need either, because `ConnectionNeedMustUseAuthorityRule` reads only
     * PHP, and a page that wrote "Needs a media server" in its script would decide by itself when
     * to say it. A script shows the sentence the page gave it.
     */
    public function testNoScriptWordsANeed(): void
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/web/assets/js', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'js') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match(ConnectionNeedMustUseAuthorityRule::NEED, $line) === 1) {
                    $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT) + 1)) . ':' . ($number + 1);
                }
            }
        }

        self::assertSame([], $found, 'A script words what a piece of work needs. Show the sentence the page gives it, from ProviderAvailability::unmetSentence().');
    }

    /**
     * A schedules list says what a row's task needs, so it reads the answer again when a
     * connection is saved in any tab, which the save announces with `ConnectionsChangedEvent`.
     * Without it, a row went on saying "Needs a media manager or media server" after a Sonarr was
     * added in another tab, until its first run.
     */
    public function testTheSchedulesListsReadTheAnswerAgainWhenAConnectionChanges(): void
    {
        foreach (['src/Web/Views/pages/settings/system-schedules.php', 'src/Web/Views/pages/settings/schedules.php'] as $file) {
            self::assertMatchesRegularExpression('/hx-trigger="[^"]*\\bconnections-changed from:body\\b/', (string) file_get_contents(self::ROOT . '/' . $file), $file);
        }
        self::assertStringContainsString('"connections-changed"', (string) file_get_contents(self::ROOT . '/web/assets/js/app/mercure.js'));
    }

    public function testEachPlaceDeclaresWhatItNeeds(): void
    {
        $definition = (new TaskRegistry())->get((new TaskRegistry())->keyFor(RecentChangesSyncSystemTask::class));
        self::assertNotNull($definition);
        self::assertSame('Needs a media manager or media server', TaskConnectionPreflight::needOf($definition)->sentence());

        self::assertEquals(ConnectionNeed::server(), Feature::WrongEpisodes->connectionNeed());
        foreach ([Feature::NewSubtitles, Feature::TitleMatching, Feature::OnlinePresets] as $feature) {
            self::assertNull($feature->connectionNeed(), $feature->label() . ' works with no connection.');
        }
        self::assertEquals(ConnectionNeed::server(), NotificationEventType::EpisodeMismatch->connectionNeed());
        foreach (NotificationEventType::cases() as $type) {
            if ($type !== NotificationEventType::EpisodeMismatch) {
                self::assertNull($type->connectionNeed(), $type->value . ' is sent by any install.');
            }
        }
    }

    /** The answer follows the usable connections: the metadata providers alone meet neither need. */
    public function testTheAnswerFollowsTheConnections(): void
    {
        $providersOnly = StubConnectionRegistry::withTypes('tmdb', 'tvdb')->providers();
        self::assertSame('Needs a media manager or media server', $providersOnly->unmetSentence(ConnectionNeed::managerOrServer()));
        self::assertSame('Needs a media server', $providersOnly->unmetSentence(ConnectionNeed::server()));

        $sonarr = StubConnectionRegistry::withTypes('tmdb', 'sonarr')->providers();
        self::assertSame('', $sonarr->unmetSentence(ConnectionNeed::managerOrServer()));
        self::assertSame('Needs a media server', $sonarr->unmetSentence(ConnectionNeed::server()));

        $plex = StubConnectionRegistry::withTypes('plex')->providers();
        self::assertTrue($plex->meets(ConnectionNeed::managerOrServer()));
        self::assertTrue($plex->meets(ConnectionNeed::server()));
        self::assertTrue($plex->meets(ConnectionNeed::anyOfTypes(['lidarr', 'plex'])), 'A source that names Lidarr and Plex is offered with Plex alone.');
        self::assertFalse($plex->meets(ConnectionNeed::anyOfTypes(['themoviedb'])), 'A TMDB source is not offered without TMDB.');
        self::assertSame('Needs a media manager or media server', ConnectionNeed::anyOfTypes(['lidarr', 'plex'])->sentence());

        $keyless = StubConnectionRegistry::of([StubConnectionRegistry::connection('plex', apiKey: '')])->providers();
        self::assertFalse($keyless->meets(ConnectionNeed::server()), 'A server Tabularr cannot ask does not serve the need.');
    }

    public function testTheSentenceNamesTheRolesOnce(): void
    {
        self::assertSame('Needs a media manager and a media server', ConnectionNeed::eachOf(ConnectionRole::MediaManager, ConnectionRole::MediaServer)->sentence());
        self::assertSame('Needs an encoder', ConnectionNeed::anyOf(ConnectionRole::Processing)->sentence());
        self::assertSame('', ConnectionNeed::anyOf()->sentence());
        self::assertTrue(StubConnectionRegistry::empty()->providers()->meets(ConnectionNeed::anyOf()), 'A need of nothing is met.');
    }
}
