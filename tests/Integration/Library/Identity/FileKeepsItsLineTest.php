<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Identity\RenumberedItems;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Web\Repositories\FileHistoryRepository;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Library\LiveFileCounts;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A file keeps its line of versions through every rename, move, swap, upgrade, and return that a
 * library scan finds on the disk, as docs/MEDIA_IDENTITY.md "A line per file" says. Each case is a list
 * of steps on the disk with a library scan after each step, and it names the physical files F1, F2, and
 * so on in the order it makes them, so a fault says whose versions stand on which line.
 */
final class FileKeepsItsLineTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string S = 'Shows/Show/Season 01/Show - ';
    private const string O = 'Shows/Other/Season 01/Other - ';
    private const string M = 'Movies/Film (2001)/';

    /**
     * A file that is renamed to another episode and given other bytes between two scans, where nothing
     * shows that it is the same file, so it starts a line as a new file does.
     */
    private const array UNSEEN = ['R25' => ['F1 is on lines 13 and 15', 'History of F1 lacks its own rows 13']];

    /** The bytes of a database of the current schema, made once, because making the schema takes longer than a case. */
    private static string $emptyDatabase = '';

    private string $root = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;
    private int $serial = 0;
    private int $made = 0;

    /** @var array<string, string> The physical file at each path. */
    private array $physical = [];

    /** @var array<int, string> The physical file each row is a version of. */
    private array $owner = [];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
    }

    protected function tearDown(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            LiveFileCounts::assertKeptWhereCounted($this->db);
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * Each step is a list of commands, `new <path>`, `upg <path>` for new bytes at a path, `copyof
     * <path> <bytes>`, `mv <from> <to>`, `swap <a> <b>`, and `rm <path>`, and a library scan follows it.
     *
     * @return array<string, list<list<list<string>>>>
     */
    private static function steps(): array
    {
        $s = self::S;
        $o = self::O;
        $m = self::M;
        $z = 'Shows/Show/Season 02/Show - ';

        return [
            'R01 rename E02 to E03, nothing on E03' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv'], ['mv', $s . 'S01E02 - A.en.srt', $s . 'S01E03 - A.en.srt']],
            ],
            'R02 rename E02 to E03 whose own file left in an earlier scan' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt'], ['new', $s . 'S01E03 - B.mkv'], ['new', $s . 'S01E03 - B.en.srt']],
                [['rm', $s . 'S01E03 - B.mkv'], ['rm', $s . 'S01E03 - B.en.srt']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv'], ['mv', $s . 'S01E02 - A.en.srt', $s . 'S01E03 - A.en.srt']],
            ],
            'R03 rename E02 to E03 whose own file left in the same scan' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv']],
                [['rm', $s . 'S01E03 - B.mkv'], ['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv']],
            ],
            'R04 rename E02 to E03, then a new file of E02 in a later scan' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv'], ['mv', $s . 'S01E02 - A.en.srt', $s . 'S01E03 - A.en.srt']],
                [['new', $s . 'S01E02 - C.mkv'], ['new', $s . 'S01E02 - C.en.srt']],
            ],
            'R05 rename E02 to E03 and a new file of E02 in one scan' => [
                [['new', $s . 'S01E02 - A.mkv']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv'], ['new', $s . 'S01E02 - C.mkv']],
            ],
            'R06 rename E02 to E03 whose own file left, then a new file of E02' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv']],
                [['rm', $s . 'S01E03 - B.mkv']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv']],
                [['new', $s . 'S01E02 - C.mkv']],
            ],
            'R07 a file of two episodes E02-E03 to E04-E05, then a new file of E02-E03' => [
                [['new', $s . 'S01E02-E03 - A.mkv'], ['new', $s . 'S01E02-E03 - A.en.srt']],
                [['mv', $s . 'S01E02-E03 - A.mkv', $s . 'S01E04-E05 - A.mkv'], ['mv', $s . 'S01E02-E03 - A.en.srt', $s . 'S01E04-E05 - A.en.srt']],
                [['new', $s . 'S01E02-E03 - C.mkv']],
            ],
            'R08 a file of one episode renamed to two' => [
                [['new', $s . 'S01E02 - A.mkv']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E02-E03 - A.mkv']],
            ],
            'R09 two files swap their numbers and keep their titles' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt'], ['new', $s . 'S01E03 - B.mkv'], ['new', $s . 'S01E03 - B.en.srt']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv'], ['mv', $s . 'S01E02 - A.en.srt', $s . 'S01E03 - A.en.srt'], ['mv', $s . 'S01E03 - B.mkv', $s . 'S01E02 - B.mkv'], ['mv', $s . 'S01E03 - B.en.srt', $s . 'S01E02 - B.en.srt']],
            ],
            'R10 two files swap their whole names' => [
                [['new', $s . 'S01E02.mkv'], ['new', $s . 'S01E03.mkv']],
                [['swap', $s . 'S01E02.mkv', $s . 'S01E03.mkv']],
            ],
            'R11 three files shift by one' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv'], ['new', $s . 'S01E04 - C.mkv']],
                [['mv', $s . 'S01E04 - C.mkv', $s . 'S01E05 - C.mkv'], ['mv', $s . 'S01E03 - B.mkv', $s . 'S01E04 - B.mkv'], ['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv']],
            ],
            'R12 one of two copies renamed to another episode' => [
                [['new', $s . 'S01E02 - 720p.mkv'], ['new', $s . 'S01E02 - 1080p.mkv']],
                [['mv', $s . 'S01E02 - 720p.mkv', $s . 'S01E03 - 720p.mkv']],
            ],
            'R13 renamed there and back in two scans' => [
                [['new', $s . 'S01E02 - A.mkv']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv']],
                [['mv', $s . 'S01E03 - A.mkv', $s . 'S01E02 - A.mkv']],
            ],
            'R14 moved by hand to another title whose episode left' => [
                [['new', $s . 'S01E01 - A1.mkv'], ['new', $s . 'S01E02 - A.mkv'], ['new', $o . 'S01E01 - O1.mkv'], ['new', $o . 'S01E02 - O.mkv']],
                [['rm', $o . 'S01E02 - O.mkv']],
                [['mv', $s . 'S01E02 - A.mkv', $o . 'S01E02 - A.mkv']],
                [['new', $s . 'S01E02 - C.mkv']],
            ],
            'R15 moved by hand to another title without the episode, then a new file' => [
                [['new', $s . 'S01E01 - A1.mkv'], ['new', $s . 'S01E02 - A.mkv'], ['new', $o . 'S01E01 - O1.mkv']],
                [['mv', $s . 'S01E02 - A.mkv', $o . 'S01E02 - A.mkv']],
                [['new', $s . 'S01E02 - C.mkv']],
            ],
            'R16 a film renamed inside its folder with its subtitle' => [
                [['new', $m . 'Film (2001) - 1080p.mkv'], ['new', $m . 'Film (2001) - 1080p.en.srt']],
                [['mv', $m . 'Film (2001) - 1080p.mkv', $m . 'Film (2001) - WEB.mkv'], ['mv', $m . 'Film (2001) - 1080p.en.srt', $m . 'Film (2001) - WEB.en.srt']],
            ],
            'R17 a film copy renamed after the other copy left, then a new copy' => [
                [['new', $m . 'Film (2001) - 1080p.mkv'], ['new', $m . 'Film (2001) - 2160p.mkv']],
                [['rm', $m . 'Film (2001) - 1080p.mkv']],
                [['mv', $m . 'Film (2001) - 2160p.mkv', $m . 'Film (2001) - WEB.mkv']],
                [['new', $m . 'Film (2001) - 720p.mkv']],
            ],
            'R18 a film copy renamed to a second part beside the first' => [
                [['new', $m . 'Film (2001) cd1.mkv'], ['new', $m . 'Film (2001) other.mkv']],
                [['mv', $m . 'Film (2001) other.mkv', $m . 'Film (2001) cd2.mkv']],
            ],
            'R18b a film copy renamed to the second part that left' => [
                [['new', $m . 'Film (2001) cd1.mkv'], ['new', $m . 'Film (2001) cd2.mkv'], ['new', $m . 'Film (2001) other.mkv']],
                [['rm', $m . 'Film (2001) cd2.mkv']],
                [['mv', $m . 'Film (2001) other.mkv', $m . 'Film (2001) cd2.mkv']],
            ],
            'R19 an extra renamed, then a new extra at the old name' => [
                [['new', $m . 'Film (2001).mkv'], ['new', $m . 'Trailers/Teaser.mkv']],
                [['mv', $m . 'Trailers/Teaser.mkv', $m . 'Trailers/Teaser Two.mkv']],
                [['new', $m . 'Trailers/Teaser.mkv']],
            ],
            'R20 an extra renamed onto the name of an extra that left' => [
                [['new', $m . 'Film (2001).mkv'], ['new', $m . 'Trailers/One.mkv'], ['new', $m . 'Trailers/Two.mkv']],
                [['rm', $m . 'Trailers/Two.mkv']],
                [['mv', $m . 'Trailers/One.mkv', $m . 'Trailers/Two.mkv']],
                [['new', $m . 'Trailers/One.mkv']],
            ],
            'R21 an extra moved out to be a film copy' => [
                [['new', $m . 'Film (2001).mkv'], ['new', $m . 'Trailers/Cut.mkv']],
                [['mv', $m . 'Trailers/Cut.mkv', $m . 'Film (2001) - Cut.mkv']],
            ],
            'R22 a film moved by hand to a film whose file left' => [
                [['new', $m . 'Film (2001).mkv'], ['new', 'Movies/Other (2002)/Other (2002).mkv']],
                [['rm', 'Movies/Other (2002)/Other (2002).mkv']],
                [['mv', $m . 'Film (2001).mkv', 'Movies/Other (2002)/Other (2002) - A.mkv']],
            ],
            'R23 a subtitle alone renamed to another episode' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt'], ['new', $s . 'S01E03 - B.mkv']],
                [['mv', $s . 'S01E02 - A.en.srt', $s . 'S01E03 - B.en.srt']],
            ],
            'R24 the same subtitle bytes beside two episodes, all renamed in one scan' => [
                [['new', $s . 'S01E02 - A.mkv'], ['copyof', $s . 'S01E02 - A.en.srt', 'same'], ['new', $s . 'S01E03 - B.mkv'], ['copyof', $s . 'S01E03 - B.en.srt', 'same']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E04 - A.mkv'], ['mv', $s . 'S01E02 - A.en.srt', $s . 'S01E04 - A.en.srt'], ['mv', $s . 'S01E03 - B.mkv', $s . 'S01E05 - B.mkv'], ['mv', $s . 'S01E03 - B.en.srt', $s . 'S01E05 - B.en.srt']],
            ],
            'R25 renamed to another episode with new bytes in one scan' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt']],
                [['mv', $s . 'S01E02 - A.mkv', $s . 'S01E03 - A.mkv'], ['upg', $s . 'S01E03 - A.mkv']],
            ],
            'N01 rename E02 to E03 while a new file takes its exact old name' => [
                [['new', $s . 'S01E02.mkv'], ['new', $s . 'S01E02.en.srt']],
                [['mv', $s . 'S01E02.mkv', $s . 'S01E03.mkv'], ['mv', $s . 'S01E02.en.srt', $s . 'S01E03.en.srt'], ['new', $s . 'S01E02.mkv'], ['new', $s . 'S01E02.en.srt']],
            ],
            'N02 rename E03 to E02 while a new file takes its exact old name' => [
                [['new', $s . 'S01E03.mkv'], ['new', $s . 'S01E03.en.srt']],
                [['mv', $s . 'S01E03.mkv', $s . 'S01E02.mkv'], ['mv', $s . 'S01E03.en.srt', $s . 'S01E02.en.srt'], ['new', $s . 'S01E03.mkv'], ['new', $s . 'S01E03.en.srt']],
            ],
            'N03 two files swap their whole names and two scans read one each' => [
                [['new', $s . 'S01E02.mkv'], ['new', $z . 'S02E05.mkv']],
                [['swap', $s . 'S01E02.mkv', $z . 'S02E05.mkv'], ['only', 'Shows/Show/Season 01']],
                [['only', 'Shows/Show/Season 02']],
            ],
            'N04 a file leaves, another takes its line and is renamed, and the first comes back' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E02 - A.en.srt']],
                [['rmkeep', $s . 'S01E02 - A.mkv'], ['rmkeep', $s . 'S01E02 - A.en.srt']],
                [['new', $s . 'S01E02 - B.mkv']],
                [['mv', $s . 'S01E02 - B.mkv', $s . 'S01E03 - B.mkv']],
                [['back', $s . 'S01E02 - A.mkv'], ['back', $s . 'S01E02 - A.en.srt']],
            ],
            'N05 two videos swap their whole names with their subtitles' => [
                [['new', $s . 'S01E02.mkv'], ['new', $s . 'S01E02.en.srt'], ['new', $s . 'S01E03.mkv'], ['new', $s . 'S01E03.en.srt']],
                [['swap', $s . 'S01E02.mkv', $s . 'S01E03.mkv'], ['swap', $s . 'S01E02.en.srt', $s . 'S01E03.en.srt']],
            ],
            'N06 three files trade their whole names in a ring' => [
                [['new', $s . 'S01E02.mkv'], ['new', $s . 'S01E03.mkv'], ['new', $s . 'S01E04.mkv']],
                [['swap', $s . 'S01E02.mkv', $s . 'S01E03.mkv'], ['swap', $s . 'S01E03.mkv', $s . 'S01E04.mkv']],
            ],
            'N07 a file leaves, another takes its line and moves to another title, and the first comes back' => [
                [['new', $s . 'S01E01 - A1.mkv'], ['new', $s . 'S01E02 - A.mkv'], ['new', $o . 'S01E01 - O1.mkv']],
                [['rmkeep', $s . 'S01E02 - A.mkv']],
                [['new', $s . 'S01E02 - B.mkv']],
                [['mv', $s . 'S01E02 - B.mkv', $o . 'S01E02 - B.mkv']],
                [['back', $s . 'S01E02 - A.mkv']],
            ],
            'N08 a film leaves, another takes its line and moves to another film, and the first comes back' => [
                [['new', $m . 'Film (2001).mkv'], ['new', $m . 'Film (2001) - Two.mkv'], ['new', 'Movies/Other (2002)/Other (2002).mkv']],
                [['rmkeep', $m . 'Film (2001).mkv']],
                [['new', $m . 'Film (2001) - B.mkv']],
                [['mv', $m . 'Film (2001) - B.mkv', 'Movies/Other (2002)/Other (2002) - B.mkv']],
                [['back', $m . 'Film (2001).mkv']],
            ],
            'U01 an upgrade under a new name in one scan' => [
                [['new', $s . 'S01E02 - 720p.mkv'], ['new', $s . 'S01E02 - 720p.en.srt']],
                [['rm', $s . 'S01E02 - 720p.mkv'], ['rm', $s . 'S01E02 - 720p.en.srt'], ['new', $s . 'S01E02 - 1080p.mkv']],
            ],
            'U02 an upgrade under the same name' => [
                [['new', $s . 'S01E02 - A.mkv']],
                [['upg', $s . 'S01E02 - A.mkv']],
            ],
            'U03 one of two copies left, then a third arrives' => [
                [['new', $s . 'S01E02 - 720p.mkv'], ['new', $s . 'S01E02 - 1080p.mkv']],
                [['rm', $s . 'S01E02 - 720p.mkv']],
                [['new', $s . 'S01E02 - 2160p.mkv']],
            ],
            'U04 a file leaves, another takes its line, and the first comes back' => [
                [['new', $s . 'S01E02 - A.mkv']],
                [['rmkeep', $s . 'S01E02 - A.mkv']],
                [['new', $s . 'S01E02 - B.mkv']],
                [['back', $s . 'S01E02 - A.mkv']],
            ],
            'P01 a file named for two episodes that Sonarr placed on the first alone' => [
                [['new', $s . 'S01E02E03 - D.mkv']],
                [['place', $s . 'S01E02E03 - D.mkv', '2']],
                [['new', $s . 'S01E09 - Z.mkv']],
                [['place', $s . 'S01E02E03 - D.mkv', '2']],
                [['new', $s . 'S01E10 - Z.mkv']],
            ],
            'M04 a double replaced by both singles, then one single leaves' => [
                [['new', $s . 'S01E02-E03 - D.mkv'], ['new', $s . 'S01E02-E03 - D.en.srt']],
                [['rm', $s . 'S01E02-E03 - D.mkv'], ['rm', $s . 'S01E02-E03 - D.en.srt'], ['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv']],
                [['rm', $s . 'S01E03 - B.mkv']],
            ],
            'K01 both parts of a film left, then new files of part 2 and of part 1' => [
                [['new', $m . 'Film (2001) - A cd1.mkv'], ['new', $m . 'Film (2001) - A cd2.mkv']],
                [['rm', $m . 'Film (2001) - A cd1.mkv'], ['rm', $m . 'Film (2001) - A cd2.mkv']],
                [['new', $m . 'Film (2001) - B cd2.mkv']],
                [['new', $m . 'Film (2001) - B cd1.mkv']],
            ],
            'K02 both parts of an episode left, then new files of part 2 and of part 1' => [
                [['new', $s . 'S01E02 - A pt1.mkv'], ['new', $s . 'S01E02 - A pt2.mkv']],
                [['rm', $s . 'S01E02 - A pt1.mkv'], ['rm', $s . 'S01E02 - A pt2.mkv']],
                [['new', $s . 'S01E02 - B pt2.mkv']],
                [['new', $s . 'S01E02 - B pt1.mkv']],
            ],
            'K03 part 2 of a film and its subtitle come back new before part 1' => [
                [['new', $m . 'Film (2001) - A cd1.mkv'], ['new', $m . 'Film (2001) - A cd2.mkv'], ['new', $m . 'Film (2001) - A cd2.en.srt']],
                [['rm', $m . 'Film (2001) - A cd1.mkv'], ['rm', $m . 'Film (2001) - A cd2.mkv'], ['rm', $m . 'Film (2001) - A cd2.en.srt']],
                [['new', $m . 'Film (2001) - B cd2.mkv'], ['new', $m . 'Film (2001) - B cd2.en.srt']],
                [['new', $m . 'Film (2001) - B cd1.mkv']],
            ],
            'M05 a double beside the singles of its episodes' => [
                [['new', $s . 'S01E02-E03 - D.mkv'], ['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv']],
            ],
            'M06 a file of ten episodes' => [
                [['new', $s . 'S01E01-E10 - T.mkv']],
            ],
            'M01 a double replaced by singles, then the singles by a double' => [
                [['new', $s . 'S01E02-E03 - D.mkv']],
                [['rm', $s . 'S01E02-E03 - D.mkv'], ['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv']],
                [['rm', $s . 'S01E02 - A.mkv'], ['rm', $s . 'S01E03 - B.mkv'], ['new', $s . 'S01E02-E03 - R.mkv']],
            ],
            'M02 a double replaced by one single' => [
                [['new', $s . 'S01E02-E03 - D.mkv']],
                [['rm', $s . 'S01E02-E03 - D.mkv'], ['new', $s . 'S01E02 - A.mkv']],
            ],
            'M03 two singles replaced by a double' => [
                [['new', $s . 'S01E02 - A.mkv'], ['new', $s . 'S01E03 - B.mkv']],
                [['rm', $s . 'S01E02 - A.mkv'], ['rm', $s . 'S01E03 - B.mkv'], ['new', $s . 'S01E02-E03 - D.mkv']],
            ],
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        foreach (array_keys(self::steps()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('cases')]
    public function testCase(string $name): void
    {
        $steps = self::steps()[$name];
        $this->openLibrary();
        foreach (['Shows/Filler/Season 01/Filler - S01E%02d.mkv', 'Shows/Filler/Season 02/Filler - S02E%02d.mkv'] as $pattern) {
            for ($n = 1; $n <= 6; $n++) {
                $path = $this->root . '/' . sprintf($pattern, $n);
                $this->folderOf($path);
                $this->write($path, $path . str_repeat('f', 70 + $n));
            }
        }
        foreach ($steps as $index => $commands) {
            foreach ($commands as $command) {
                $this->apply($command);
            }
            $this->scan();
            if ($index === 0) {
                $this->markChecks();
            }
        }

        self::assertSame(self::UNSEEN[strtok($name, ' ')] ?? [], $this->faults());
    }

    /** @var array<string, array{string, int, string}> */
    private array $kept = [];

    /** @param list<string> $command */
    private function apply(array $command): void
    {
        $from = $this->root . '/' . $command[1];
        $to = isset($command[2]) && $command[0] !== 'place' ? $this->root . '/' . $command[2] : '';
        if ($command[0] !== 'only') {
            $this->folderOf($from);
        }
        switch ($command[0]) {
            case 'new':
            case 'upg':
            case 'copyof':
                $bytes = $command[0] === 'copyof' ? $command[2] . str_repeat('=', 90) : $command[1] . '#' . (++$this->serial) . str_repeat('.', 64 + $this->serial);
                $this->write($from, $bytes);
                if ($command[0] !== 'upg') {
                    $this->physical[$from] = 'F' . (++$this->made);
                }
                break;
            case 'mv':
                $this->folderOf($to);
                self::assertTrue(rename($from, $to));
                $this->physical[$to] = $this->physical[$from];
                unset($this->physical[$from]);
                break;
            case 'swap':
                rename($from, $from . '.t');
                rename($to, $from);
                rename($from . '.t', $to);
                [$this->physical[$from], $this->physical[$to]] = [$this->physical[$to], $this->physical[$from]];
                break;
            case 'place':
                $row = $this->rows("SELECT id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . $from . "'");
                $items = $this->container()->get(RenumberedItems::class);
                self::assertInstanceOf(RenumberedItems::class, $items);
                self::assertTrue($items->place(Cast::toInt($row[0]['id']), 1, array_map(intval(...), explode(',', $command[2])))->isSuccess());
                break;
            case 'only':
                $this->only = [$from];
                break;
            case 'rmkeep':
                $this->kept[$from] = [(string) file_get_contents($from), (int) filemtime($from), $this->physical[$from]];
                // The file is removed as any other.
                // no break
            case 'rm':
                self::assertTrue(unlink($from));
                unset($this->physical[$from]);
                break;
            case 'back':
                [$bytes, $mtime, $this->physical[$from]] = $this->kept[$from];
                file_put_contents($from, $bytes);
                touch($from, $mtime);
                break;
        }
        clearstatcache();
    }

    /** @var list<string> The folders the next scan reads, or none for the whole library. */
    private array $only = [];

    /** Writes a file that was last changed two hours ago, so the scan asks no media tool whether it is still being written. */
    private function write(string $path, string $bytes): void
    {
        file_put_contents($path, $bytes);
        touch($path, time() - 7200);
    }

    private function folderOf(string $path): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
    }

    private function scan(): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => $this->only, 'files' => [], 'run_all' => $this->only === []]);
        $this->only = [];
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ($this->rows('SELECT id, file_path FROM media_files WHERE deleted_at IS NULL') as $row) {
            $this->owner[Cast::toInt($row['id'])] = $this->physical[Cast::toString($row['file_path'])] ?? '?';
        }
    }

    /** A person marks every subtitle of the first scan checked, as New Subtitles does. */
    private function markChecks(): void
    {
        $checks = $this->container()->get(SubtitleChecks::class);
        self::assertInstanceOf(SubtitleChecks::class, $checks);
        $listed = $checks->listLibrary(1);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $ids = array_map(static fn(array $r): int => Cast::toInt($r['id']), $this->rows('SELECT id FROM media_new_subtitles'));
        if ($ids !== []) {
            $marked = $checks->markChecked($ids, SubtitleCheckKind::Marked);
            self::assertTrue($marked->isSuccess(), $marked->getMessage());
        }
    }

    /** @return array<int, list<int>> The rows that each live file's History lists as its own versions. */
    private function histories(): array
    {
        $history = $this->container()->get(FileHistoryRepository::class);
        self::assertInstanceOf(FileHistoryRepository::class, $history);
        $all = [];
        foreach ($this->rows("SELECT id FROM media_files WHERE deleted_at IS NULL AND media_item_id IS NOT NULL AND filename NOT LIKE 'Filler%' ORDER BY id") as $row) {
            $read = $history->fetchFileHistoryByMediaFileId(Cast::toInt($row['id']));
            self::assertTrue($read->isSuccess(), $read->getMessage());
            $own = array_column(array_filter($read->getValue()['files'], static fn(array $file): bool => $file['line'] === 'own'), 'id');
            sort($own);
            $all[Cast::toInt($row['id'])] = $own;
        }

        return $all;
    }

    /**
     * What breaks the rule that a line holds the versions of one file and that a file keeps its line.
     *
     * @return list<string>
     */
    private function faults(): array
    {
        $faults = [];
        $lines = [];
        $of = [];
        foreach ($this->rows("SELECT id, media_item_id FROM media_files WHERE filename NOT LIKE 'Filler%' ORDER BY id") as $r) {
            $file = $this->owner[Cast::toInt($r['id'])] ?? '?';
            $lines[Cast::toInt($r['media_item_id'])][$file] = true;
            $of[$file][Cast::toInt($r['media_item_id'])] = true;
        }
        $live = [];
        foreach ($this->rows('SELECT id, media_item_id FROM media_files WHERE deleted_at IS NULL') as $r) {
            $live[$this->owner[Cast::toInt($r['id'])] ?? '?'] = Cast::toInt($r['media_item_id']);
        }
        // A file may continue the line of one file that is gone, as an upgrade does, when neither has
        // a row on another line and only one of them is there.
        $upgrade = [];
        foreach ($lines as $line => $files) {
            $alone = array_filter(array_keys($files), static fn(string $f): bool => count($of[$f]) > 1);
            $there = array_filter(array_keys($files), static fn(string $f): bool => isset($live[$f]));
            if (count($files) > 1 && $alone === [] && count($there) < 2) {
                foreach (array_keys($files) as $f) {
                    $upgrade[$f] = array_keys($files);
                }
            }
            if (count($files) > 1 && !isset($upgrade[array_key_first($files)])) {
                $faults[] = 'line ' . $line . ' holds ' . implode(' and ', array_keys($files));
            }
        }
        foreach ($of as $file => $on) {
            if (count($on) > 1) {
                $faults[] = $file . ' is on lines ' . implode(' and ', array_keys($on));
            }
        }
        foreach ($this->histories() as $id => $read) {
            $mine = $this->owner[$id];
            $foreign = [];
            foreach ($read as $o) {
                if (($this->owner[$o] ?? '?') !== $mine && !in_array($this->owner[$o] ?? '?', $upgrade[$mine] ?? [], true)) {
                    $foreign[$this->owner[$o] ?? '?'] = true;
                }
            }
            if ($foreign !== []) {
                $faults[] = "History of $mine lists " . implode(' and ', array_keys($foreign)) . ' as its own';
            }
            $missing = array_diff(array_keys($this->owner, $mine, true), $read);
            if ($missing !== []) {
                $faults[] = "History of $mine lacks its own rows " . implode(' ', $missing);
            }
        }
        foreach ($this->rows('SELECT f.id, n.media_item_id AS line, COALESCE(i.video_item_id, i.id) AS should FROM media_new_subtitles n
            JOIN media_files f ON f.id = n.media_file_id JOIN media_items i ON i.id = f.media_item_id WHERE n.media_item_id <> COALESCE(i.video_item_id, i.id)') as $r) {
            $faults[] = sprintf('the New Subtitles row of row %d is on line %d, not %d', Cast::toInt($r['id']), Cast::toInt($r['line']), Cast::toInt($r['should']));
        }

        return $faults;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('file-line'));
        foreach (['Shows', 'Movies', 'Music', 'trash'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        if (self::$emptyDatabase !== '') {
            file_put_contents($this->root . '/tabularr.db', self::$emptyDatabase);
        }
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $logger = new SpyLogger();
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            $logger,
            new RuntimeDatabase($logger, $this->root),
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        if (self::$emptyDatabase === '') {
            $this->db->exec("VACUUM INTO '" . $this->root . "/empty.db'");
            self::$emptyDatabase = (string) file_get_contents($this->root . '/empty.db');
        }
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $paths = [
            new LibraryPath($this->root . '/Shows', 'series', 1, null, false),
            new LibraryPath($this->root . '/Movies', 'movie', 1, null, false),
            new LibraryPath($this->root . '/Music', 'music', 2, null, false),
        ];
        foreach ($paths as $path) {
            $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $path->path . "', '" . $path->mediaType . "', " . $path->titleDepth . ')');
        }
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class        => $this->mainDatabase(),
            Config::class              => new Config([], $this->root . '/config.json'),
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => new RuntimeDatabase($logger, $this->root),
            CacheSchema::class         => new CacheSchema($logger),
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths($paths),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
    }

    private function mainDatabase(): MainDatabase
    {
        self::assertNotNull($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');

        return $main;
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
