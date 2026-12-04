<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\Config;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Health\AppFolderInLibraryHealthCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A folder set before Settings refused it keeps working, and Status says what is wrong with it. */
final class AppFolderInLibraryHealthCheckTest extends TestCase
{
    public function testAFolderInsideALibraryOrApartFromEveryOneIsNoWarning(): void
    {
        self::assertSame([], $this->issues([]));
        self::assertSame([], $this->issues([AppFolder::Temp->value => new AppFolderPlace(['/media/Movies/Work'])]));
    }

    public function testEachFolderThatIsOrHoldsALibraryIsAWarningOfItsOwn(): void
    {
        $issues = $this->issues([
            AppFolder::Temp->value => new AppFolderPlace(same: ['/media/Movies']),
            AppFolder::Trash->value => new AppFolderPlace(['/media/Movies/Bin']),
            AppFolder::Transcode->value => new AppFolderPlace(holds: ['/media/TV', '/media/Anime', '/media/Kids', '/media/Music']),
        ]);

        self::assertSame(
            ['library.app_folder_holds_library.temp_dir', 'library.app_folder_holds_library.transcode_dir'],
            array_map(static fn(HealthIssue $issue): string => $issue->key, $issues),
        );
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame("The Temp Directory is also a library's folder", $issues[0]->title);
        self::assertStringContainsString('the same folder as /media/Movies.', $issues[0]->message);
        self::assertStringEndsWith("Choose a folder that is not a library's folder or a work folder, and that holds neither.", $issues[0]->message);
        self::assertSame('/settings/tasks', $issues[0]->actionUrl);
        self::assertSame('The Transcode Directory holds a library', $issues[1]->title);
        self::assertStringContainsString('which holds /media/TV, /media/Anime, and /media/Kids, and more.', $issues[1]->message);
        self::assertSame('/settings/media-table', $issues[1]->actionUrl);
    }

    /**
     * A folder that is a library path under the same spelling is named once, because naming it
     * twice in "/media/Movies, the same folder as /media/Movies" reads as two folders. Another
     * spelling of the same folder, such as a second mount, is still named, because the reader
     * needs it to find the library.
     *
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function sameFolders(): iterable
    {
        yield 'the same spelling' => ['/media/Movies', ['/media/Movies'],
            'The Temp Directory is /media/Movies, which is also the path of a library or a work folder.'];
        yield 'another spelling' => ['/mnt/movies', ['/media/Movies'],
            'The Temp Directory is /mnt/movies, which is the same folder as /media/Movies.'];
        yield 'both spellings' => ['/media/Movies', ['/media/Movies', '/mnt/movies'],
            'The Temp Directory is /media/Movies, which is also the path of a library or a work folder, and the same folder as /mnt/movies.'];
    }

    /** @param list<string> $same */
    #[DataProvider('sameFolders')]
    public function testAFolderThatIsALibraryPathIsNamedOnce(string $configured, array $same, string $lead): void
    {
        $issues = $this->issues([AppFolder::Temp->value => new AppFolderPlace(same: $same)], $configured);

        self::assertCount(1, $issues);
        self::assertStringStartsWith($lead . ' Tabularr keeps using it', $issues[0]->message);
    }

    /**
     * @param array<string, AppFolderPlace> $places
     * @return list<HealthIssue>
     */
    private function issues(array $places, string $configured = '/media'): array
    {
        $known = self::createStub(AppFolderPlaces::class);
        $known->method('configured')->willReturn($places);
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn($configured);

        return (new AppFolderInLibraryHealthCheck($known, $config))->issues();
    }
}
