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
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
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
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * 825-WHAT-IS-LEFT-OF-ONE-IDENTITY-DISCOVERY, evidence that never lands: each case is a list of steps
 * on the disk with a real library scan after each step, and the lines, the links, the subtitle checks,
 * the New Subtitles rows, and the History after each, written to the folder TABULARR_825_OUT names.
 * A physical file is named F1, F2, and so on, in the order the case makes them, so the dump says whose
 * version each row is.
 */
final class LeftOfOneIdentityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string S = 'Shows/Show/Season 01/Show - ';
    private const string O = 'Shows/Other/Season 01/Other - ';
    private const string M = 'Movies/Film (2001)/';

    private string $root = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;
    private int $serial = 0;
    private int $made = 0;
    private string $out = '';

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
                file_put_contents($path, $path . str_repeat('f', 70 + $n));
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
            $words = array_map(static fn(array $c): string => implode(' ', array_map(basename(...), $c)), $commands);
            $this->dump('step ' . ($index + 1) . ': ' . implode('; ', $words), $index === count($steps) - 1);
        }
        $faults = $this->faults();
        $this->out .= "\nJUDGED: " . ($faults === [] ? 'no fault' : implode(' | ', $faults)) . "\n";
        $folder = getenv('TABULARR_825_OUT');
        if ($folder !== false && $folder !== '') {
            file_put_contents($folder . '/' . trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-') . '.txt', "CASE $name\n" . $this->out);
            file_put_contents($folder . '/judged.tsv', $name . "\t" . ($faults === [] ? 'no fault' : implode(' | ', $faults)) . "\n", FILE_APPEND);
        }
        self::assertNotSame('', $this->out);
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
                file_put_contents($from, $bytes);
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
                $items = $this->container()->get(\App\Library\Identity\RenumberedItems::class);
                self::assertTrue($items->place((int) $row[0]['id'], 1, array_map(intval(...), explode(',', $command[2])))->isSuccess());
                $this->dump('placed by Sonarr', false);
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
        $this->scanStarted = gmdate('Y-m-d H:i:s');
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ($this->rows('SELECT id, file_path FROM media_files WHERE deleted_at IS NULL') as $row) {
            $this->owner[(int) $row['id']] = $this->physical[(string) $row['file_path']] ?? '?';
        }
        // The rows of two scans never share a second, as two scans of a person never do.
        usleep(1_100_000);
    }

    /** A person marks every subtitle of the first scan checked, as New Subtitles does. */
    private function markChecks(): void
    {
        $checks = $this->container()->get(SubtitleChecks::class);
        self::assertInstanceOf(SubtitleChecks::class, $checks);
        $listed = $checks->listLibrary(1);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $ids = array_map(static fn(array $r): int => (int) $r['id'], $this->rows('SELECT id FROM media_new_subtitles'));
        if ($ids !== []) {
            $marked = $checks->markChecked($ids, SubtitleCheckKind::Marked);
            self::assertTrue($marked->isSuccess(), $marked->getMessage());
        }
    }

    private function dump(string $label, bool $history): void
    {
        $this->out .= "\n== $label\n";
        $numbers = static fn(string $table): string => "(SELECT group_concat('S' || v.number || 'E' || e.number, '+') FROM (SELECT * FROM {$table} x WHERE x.media_item_id = i.id ORDER BY x.position) l
            JOIN media_entries e ON e.id = l.media_entry_id JOIN media_volumes v ON v.id = e.media_volume_id)";
        $rows = $this->rows("SELECT f.id, CASE WHEN f.deleted_at IS NULL THEN 'live' ELSE f.deleted_reason END AS state, f.media_item_id AS line, i.kind, i.video_item_id AS video,
                i.part_number AS part, i.extra_key, {$numbers('media_entry_items')} AS entries, {$numbers('media_entry_item_spans')} AS held, t.title, f.filename
            FROM media_files f LEFT JOIN media_items i ON i.id = f.media_item_id LEFT JOIN media_titles t ON t.id = i.media_title_id WHERE f.filename NOT LIKE 'Filler%' ORDER BY f.id");
        foreach ($rows as $r) {
            $this->out .= sprintf(
                "  row %-3s %-3s %-8s line %-3s %-9s video %-3s part %s holds %-12s held %-10s %s | %s%s\n",
                $r['id'],
                $this->owner[(int) $r['id']] ?? '?',
                $r['state'],
                $r['line'],
                $r['kind'],
                $r['video'] ?? '-',
                $r['part'],
                $r['entries'] ?? '-',
                $r['held'] ?? '-',
                $r['title'],
                $r['filename'],
                $r['extra_key'] !== null ? ' | extra ' . $r['extra_key'] : '',
            );
        }
        foreach ($this->rows('SELECT id, media_item_id, check_kind, subtitle_hash FROM media_subtitle_checks ORDER BY id') as $r) {
            $this->out .= "  check {$r['id']} {$r['check_kind']} of {$r['subtitle_hash']} on line {$r['media_item_id']}\n";
        }
        foreach ($this->rows('SELECT id, media_item_id, media_file_id, checked_at IS NOT NULL AS checked, media_subtitle_check_id AS c FROM media_new_subtitles ORDER BY id') as $r) {
            $this->out .= "  new subtitle {$r['id']} of row {$r['media_file_id']} on line {$r['media_item_id']}, " . ((int) $r['checked'] === 1 ? 'checked' : 'waiting') . ', check ' . ($r['c'] ?? '-') . "\n";
        }
        if (!$history) {
            return;
        }
        $this->readers();
        $named = fn(array $ids): string => implode(', ', array_map(fn(int $id): string => $id . ' ' . ($this->owner[$id] ?? '?'), $ids));
        foreach ($this->histories() as $id => $read) {
            $this->out .= '  History of row ' . $id . ' (' . $this->owner[$id] . '): its own versions ' . $named($read['own']) . "\n";
            foreach ($read['others'] as $key => $files) {
                $this->out .= '      ' . $key . ': ' . $named($files) . "\n";
            }
        }
    }

    /** What each reader that asks about episodes says now. */
    private string $scanStarted = '2000-01-01 00:00:00';

    private function readers(): void
    {
        $this->db?->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) SELECT f.id, f.file_mtime, f.file_size FROM media_files f WHERE f.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM mediainfo_general_tracks g WHERE g.media_file_id = f.id)');
        $this->db?->exec('UPDATE mediainfo_general_tracks SET duration = 20 * MAX(1, (SELECT COUNT(*) FROM media_entry_items l JOIN media_files f ON f.media_item_id = l.media_item_id WHERE f.id = mediainfo_general_tracks.media_file_id))');
        $history = $this->container()->get(\App\Library\History\LibraryHistoryRepository::class);
        $removed = [];
        $history->streamRemovedAfter(null, \App\Library\History\HistoryScope::everyLibrary(), static function ($f) use (&$removed): bool {
            $removed[] = $f->filename . ' (' . $f->removal?->reason . ')';

            return true;
        });
        $this->out .= '  List Library Files says removed: ' . ($removed === [] ? 'none' : implode(', ', $removed)) . "\n";
        $missing = $this->container()->get(\App\Library\Files\RecentlyMissingFileRepository::class)->countStillMissing($this->scanStarted, '2100-01-01 00:00:00', static fn(string $a, string $b): bool => !str_contains($b, 'Filler'));
        $this->out .= '  the missing files guard counts missing: ' . $missing->getValue() . "\n";
        $files = $this->rows("SELECT id, media_item_id, filename, file_path FROM media_files WHERE deleted_at IS NULL AND media_item_id IS NOT NULL AND filename NOT LIKE 'Filler%' ORDER BY id");
        $repository = $this->container()->get(\App\Library\Files\MediaFileRepository::class);
        foreach ($files as $f) {
            $same = array_map(static fn(array $o): string => basename($o['file_path']), array_filter($repository->findLiveFilesOfIdentity((int) $f['media_item_id'])->getValue(), static fn(array $o): bool => $o['id'] !== (int) $f['id']));
            $values = [];
            foreach (['calc_file.item_file_count' => 'Files on This Item', 'calc_title.item_count' => 'Items in Title', 'calc_title.total_duration' => 'Title Total Duration', 'calc_volume.total_file_size' => 'Season / Disc Total Size', 'calc_volume.avg_duration' => 'Season / Disc Avg Duration', 'calc_entry.media_file_count' => 'Media Files on This Entry'] as $key => $label) {
                $values[] = $label . ' ' . $this->calculated($key, (int) $f['id']);
            }
            $this->out .= '  ' . $f['filename'] . ': other files of its episodes ' . ($same === [] ? 'none' : implode(', ', $same)) . ' | ' . implode(' | ', $values) . "\n";
        }
        $this->out .= '  season size by its files: ' . $this->rows("SELECT SUM(file_size) AS s FROM media_files f WHERE f.deleted_at IS NULL AND f.media_item_id IN (SELECT l.media_item_id FROM media_entry_items l JOIN media_entries e ON e.id = l.media_entry_id JOIN media_titles t ON t.id = e.media_title_id WHERE t.title = 'Show')")[0]['s'] . "\n";
    }

    private function calculated(string $key, int $fileId): string
    {
        [$source, $field] = explode('.', $key);
        $sql = \App\MediaTable\Fields\CalculatedFieldCatalog::expression($source, $field);
        $joins = \App\MediaTable\Fields\CalculatedFieldCatalog::derivedJoins(\App\MediaTable\Fields\CalculatedFieldCatalog::derivedTablesFor($source, $field));
        $row = $this->rows('SELECT ' . $sql . ' AS v FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1 LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id ' . implode(' ', $joins) . ' WHERE mf.id = ' . $fileId);

        return (string) ($row[0]['v'] ?? '-');
    }

    /** @return array<int, array{own: list<int>, others: array<string, list<int>>}> */
    private function histories(): array
    {
        $history = $this->container()->get(FileHistoryRepository::class);
        self::assertInstanceOf(FileHistoryRepository::class, $history);
        $all = [];
        foreach ($this->rows('SELECT id FROM media_files WHERE deleted_at IS NULL AND media_item_id IS NOT NULL AND filename NOT LIKE \'Filler%\' ORDER BY id') as $row) {
            $read = $history->fetchFileHistoryByMediaFileId((int) $row['id'])->getValue();
            $own = [];
            foreach ($read['files'] as $file) {
                if ($file['line'] === 'own') {
                    $own[] = $file['id'];
                }
            }
            $others = [];
            foreach ($read['identities'] as $identity) {
                $others[$identity['kind'] . ' ' . ($identity['volume'] ?? '') . 'x' . ($identity['number'] ?? '') . ($identity['held_before'] ? ' held before' : '')] = $identity['file_ids'];
            }
            sort($own);
            $all[(int) $row['id']] = ['own' => $own, 'others' => $others];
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
            $file = $this->owner[(int) $r['id']] ?? '?';
            $lines[(int) $r['media_item_id']][$file] = true;
            $of[$file][(int) $r['media_item_id']] = true;
        }
        $live = [];
        foreach ($this->rows('SELECT id, media_item_id FROM media_files WHERE deleted_at IS NULL') as $r) {
            $live[$this->owner[(int) $r['id']] ?? '?'] = (int) $r['media_item_id'];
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
            foreach ($read['own'] as $o) {
                if (($this->owner[$o] ?? '?') !== $mine && !in_array($this->owner[$o] ?? '?', $upgrade[$mine] ?? [], true)) {
                    $foreign[$this->owner[$o] ?? '?'] = true;
                }
            }
            if ($foreign !== []) {
                $faults[] = "History of $mine lists " . implode(' and ', array_keys($foreign)) . ' as its own';
            }
            $missing = array_diff(array_keys($this->owner, $mine, true), $read['own']);
            if ($missing !== []) {
                $faults[] = "History of $mine lacks its own rows " . implode(' ', $missing);
            }
        }
        foreach ($this->rows('SELECT f.id, n.media_item_id AS line, COALESCE(i.video_item_id, i.id) AS should FROM media_new_subtitles n
            JOIN media_files f ON f.id = n.media_file_id JOIN media_items i ON i.id = f.media_item_id WHERE n.media_item_id <> COALESCE(i.video_item_id, i.id)') as $r) {
            $faults[] = "the New Subtitles row of row {$r['id']} is on line {$r['line']}, not {$r['should']}";
        }

        return $faults;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('left-of-one'));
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
