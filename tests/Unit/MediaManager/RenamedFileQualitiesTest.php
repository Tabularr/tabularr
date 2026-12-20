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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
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
        self::assertStringContainsString(NameMark::fromStars('*Allow Changing File Qualities* is off'), (string) $plan->refusal);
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
        // The sentence names the connection by the name the person gave it, and the page by its name.
        self::assertSame(
            NameMark::fromStars('The quality stays HDTV-720p in the file name, as Lab Sonarr holds it, because *Allow Changing File Qualities* is off in Tabularr\'s Lab Sonarr connection, and Lab Sonarr reads the quality from the file name when it reads the renamed file again. Open Lab Sonarr on the *Connections* page of *Settings*, and turn on *Allow Changing File Qualities* under *Sonarr Permissions*.'),
            $kept->refusal,
        );
        self::assertSame('Lab Sonarr', $kept->connection);
        self::assertNull($this->qualities($editor)->kept(self::FILE));
        self::assertNull($this->qualities($editor, allowed: false)->kept(null));
    }

    /**
     * When Sonarr or Radarr holds another quality than the one the file name carries, the sentence
     * says the name keeps its own quality, which one the media manager holds, and that the media
     * manager can take the name's quality when it reads the renamed file, rather than say the name
     * keeps the quality the media manager holds.
     */
    public function testWithThePermissionOffANameWhoseQualityDiffersKeepsItsOwnAndSaysWhatTheManagerHolds(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::never())->method('inspect');
        foreach (['sonarr' => ['Lab Sonarr', 'Sonarr'], 'radarr' => ['Radarr 4K', 'Radarr']] as $type => [$name, $label]) {
            $kept = $this->qualities($editor, allowed: false, held: 'WEBDL-1080p', type: $type, name: $name)->kept(self::FILE, 'WEBDL-720p');

            self::assertNotNull($kept);
            self::assertSame(['WEBDL-1080p', 'WEBDL-720p', $name], [$kept->from, $kept->to, $kept->connection]);
            self::assertSame(
                NameMark::fromStars("The quality stays WEBDL-720p in the file name, because *Allow Changing File Qualities* is off in Tabularr's {$name} connection, and {$name} reads the quality from the file name when it reads the renamed file again. {$name} holds WEBDL-1080p, not the WEBDL-720p in the name, so its quality can change to WEBDL-720p when it reads the renamed file. Open {$name} on the *Connections* page of *Settings*, and turn on *Allow Changing File Qualities* under *{$label} Permissions*."),
                $kept->refusal,
            );
        }
    }

    /**
     * A file that keeps its name because only its quality would change is not read again, so its
     * sentences say only what holds for it: the name keeps its quality, the media manager keeps its
     * own, and where the permission is. On develop 528e928e9 Rename from MediaInfo's dry run listed
     * such a file as Unchanged under four sentences about what Lab Sonarr does "when it reads the
     * renamed file".
     */
    public function testAFileThatKeepsItsNameSaysOnlyWhatHoldsForIt(): void
    {
        $editor = $this->createMock(MediaManagerReleaseEditor::class);
        $editor->expects(self::never())->method('inspect');
        $pointer = NameMark::fromStars('Open Lab Sonarr on the *Connections* page of *Settings*, and turn on *Allow Changing File Qualities* under *Sonarr Permissions*.');

        $other = $this->qualities($editor, allowed: false, held: 'WEBDL-1080p', name: 'Lab Sonarr')->kept(self::FILE, 'WEBDL-720p');
        $same = $this->qualities($editor, allowed: false, name: 'Lab Sonarr')->kept(self::FILE, 'HDTV-720p');
        self::assertNotNull($other);
        self::assertNotNull($same);

        self::assertSame(
            NameMark::fromStars("The file keeps its name, with WEBDL-720p in it, and Lab Sonarr keeps WEBDL-1080p, because *Allow Changing File Qualities* is off in Tabularr's Lab Sonarr connection. ") . $pointer,
            $other->nameKept,
        );
        self::assertSame(
            NameMark::fromStars("The file keeps its name, with HDTV-720p in it, and Lab Sonarr keeps HDTV-720p, because *Allow Changing File Qualities* is off in Tabularr's Lab Sonarr connection. ") . $pointer,
            $same->nameKept,
        );
        self::assertStringNotContainsString('renamed', $other->nameKept);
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

    private function qualities(MediaManagerReleaseEditor $editor, bool $allowed = true, string $held = 'HDTV-720p', string $type = 'sonarr', string $name = 'Lab Sonarr'): RenamedFileQualities
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findFileByMediaFileId')->willReturn(self::assertSucceeded(MediaManagerFileRecord::fromRow([
            'media_file_id' => self::FILE, 'connection_id' => 3, 'service' => $type, 'quality_name' => $held,
        ])));

        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT)');
        $db->exec("INSERT INTO connections (id, config_key, type) VALUES (3, 'sonarr_lab', '" . $type . "')");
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
        $connection = new Connection('sonarr_lab', $name, $type, true, 'host', 1, false, '', 'key', '', allowedChanges: $allowed ? [ConnectionChange::FileQualities] : []);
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
