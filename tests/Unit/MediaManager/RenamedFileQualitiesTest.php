<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\MediaManagerReleaseEditor;
use App\MediaManager\MediaManagerReleaseEditors;
use App\MediaManager\MediaManagerReleases;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;
use App\MediaManager\RenamedFileQualities;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;

/**
 * Rename from MediaInfo gives a renamed file its new quality in Sonarr only when the connection
 * allows it, asks Sonarr nothing while the permission is off, and says in the dry run why a quality
 * will not be set, whether Sonarr does not answer or has no quality of that name.
 */
final class RenamedFileQualitiesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const int FILE = 7;

    private const string PATH = '/tv/Show/Season 01/Show - S01E01 [HDTV-720p].mkv';

    /** With Allow Changing File Qualities off, the plan says so and Sonarr is never asked. */
    public function testWithThePermissionOffSonarrIsNeverAsked(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::never())->method('inspect');
        $editor->expects(self::never())->method('prepare');
        $editor->expects(self::never())->method('update');

        $plan = $this->qualities($editor, allowed: false)->plan(self::FILE, self::PATH, 'SDTV');

        self::assertNotNull($plan);
        self::assertFalse($plan->settable());
        self::assertStringContainsString('Allow Changing File Qualities is off', (string) $plan->refusal);
        self::assertFalse($this->qualities($editor, allowed: false)->set($plan)->isSuccess());
    }

    /**
     * With the permission off the file name keeps the quality Sonarr holds, and the sentence says
     * so and why, without asking Sonarr. With it on, the name may follow MediaInfo.
     */
    public function testWithThePermissionOffTheNameKeepsTheQualitySonarrHolds(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::never())->method('inspect');

        $kept = $this->qualities($editor, allowed: false)->kept(self::FILE, 'HDTV-720p');

        self::assertNotNull($kept);
        self::assertSame(['Sonarr', 'HDTV-720p', 'HDTV-720p'], [$kept->service, $kept->from, $kept->to]);
        self::assertSame(
            "The quality stays HDTV-720p in the file name, as Sonarr holds it, because Allow Changing File Qualities is off in Tabularr's Sonarr connection, and Sonarr reads the quality from the file name when it reads the renamed file again. Turn it on under Sonarr Permissions in " . SettingsPath::Connections->value . '.',
            $kept->refusal,
        );
        self::assertNull($this->qualities($editor)->kept(self::FILE));
        self::assertNull($this->qualities($editor, allowed: false)->kept(null));
    }

    /** A quality Sonarr holds already, by any spelling of its case, is no plan. */
    public function testAQualitySonarrHoldsAlreadyIsNoPlan(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::never())->method('inspect');

        self::assertNull($this->qualities($editor, held: 'sdtv')->plan(self::FILE, self::PATH, 'SDTV'));
    }

    /** A Sonarr that does not answer leaves the quality as it is and says why, in the dry run too. */
    public function testASonarrThatDoesNotAnswerKeepsTheQuality(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->method('inspect')->willReturn(new MediaManagerReleaseSelection([], [self::FILE => 'Sonarr did not answer in 30 seconds.']));
        $editor->expects(self::never())->method('update');

        $plan = $this->qualities($editor)->plan(self::FILE, self::PATH, 'SDTV');

        self::assertNotNull($plan);
        self::assertFalse($plan->settable());
        self::assertSame('Sonarr did not answer in 30 seconds.', $plan->refusal);
    }

    /**
     * A quality the Sonarr has no definition of is refused when it is planned, so the dry run says
     * the quality stays rather than promise a change the run would be refused.
     */
    public function testAQualitySonarrDoesNotHaveIsRefusedInThePlan(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->method('inspect')->willReturn(new MediaManagerReleaseSelection([self::FILE => $this->target('HDTV-720p')], [], [self::FILE]));
        $editor->method('prepare')->willReturn(Result::invalidArgumentFailure("The selected quality is unavailable in 'Sonarr'."));
        $editor->expects(self::never())->method('update');

        $plan = $this->qualities($editor)->plan(self::FILE, self::PATH, 'SDTV');

        self::assertNotNull($plan);
        self::assertFalse($plan->settable());
        self::assertSame('HDTV-720p', $plan->from);
        self::assertSame("The selected quality is unavailable in 'Sonarr'.", $plan->refusal);
    }

    /** A quality Sonarr has is set, and a Sonarr that refuses the change leaves the reason. */
    public function testASettableQualityIsSetOrTheRefusalSaysWhy(): void
    {
        foreach ([[[self::FILE], []], [[], [self::FILE => 'Sonarr answered 500.']]] as [$updated, $failed]) {
            $editor = $this->createMock(MediaManagerReleaseEditor::class);
            $editor->method('inspect')->willReturn(new MediaManagerReleaseSelection([self::FILE => $this->target('HDTV-720p')], [], [self::FILE]));
            $editor->method('prepare')->willReturn(Result::successWithObject(new MediaManagerReleaseChange(['quality' => 'SDTV'], ['quality_name'], ReleaseFacts::empty())));
            $editor->expects(self::once())->method('update')->willReturn(['updated' => $updated, 'failed' => $failed]);
            $qualities = $this->qualities($editor);

            $plan = $qualities->plan(self::FILE, self::PATH, 'SDTV');
            self::assertNotNull($plan);
            self::assertTrue($plan->settable());
            $set = $qualities->set($plan);

            self::assertSame($failed === [], $set->isSuccess());
            if ($failed !== []) {
                self::assertStringContainsString('Sonarr answered 500.', $set->getMessage());
            }
        }
    }

    private function qualities(MediaManagerReleaseEditor $editor, bool $allowed = true, string $held = 'HDTV-720p'): RenamedFileQualities
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findFileByMediaFileId')->willReturn(self::assertSucceeded(MediaManagerFileRecord::fromRow([
            'media_file_id' => self::FILE, 'connection_id' => 3, 'service' => 'sonarr', 'quality_name' => $held,
        ])));

        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT)');
        $db->exec("INSERT INTO connections (id, config_key, type) VALUES (3, 'sonarr_lab', 'sonarr')");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $connections = new ConnectionRepository(
            $main,
            new SqliteRunnerFactory(),
            $logger,
            self::createStub(ConnectionTypeChangePurge::class),
            new ConnectionDataClearRepository($main, $logger, new SqliteRunnerFactory()),
        );
        $connection = new Connection('sonarr_lab', 'Sonarr', 'sonarr', true, 'host', 1, false, '', 'key', '', allowedChanges: $allowed ? [ConnectionChange::FileQualities] : []);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $id === 'sonarr_lab' ? $connection : null);

        return new RenamedFileQualities(
            $satellites,
            new MediaManagerReleases(new MediaManagerReleaseEditors(['sonarr' => $editor]), $satellites),
            $connections,
            $registry,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(ResultHandler::class),
        );
    }

    private function target(string $quality): MediaManagerReleaseTarget
    {
        $target = self::createStub(MediaManagerReleaseTarget::class);
        $target->method('type')->willReturn('sonarr');
        $target->method('facts')->willReturn(ReleaseFacts::empty()->withChanged(['quality_name' => $quality], false));

        return $target;
    }
}
