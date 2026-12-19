<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\NfoWriteGate;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which paths are NFO files to the switch, and what it says when it refuses. */
final class NfoWriteGateTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function paths(): iterable
    {
        yield 'a movie file' => ['/media/Movies/Alien (1979)/movie.nfo', true];
        yield 'an episode file' => ['/media/TV/Show/Season 1/Show - S01E01.nfo', true];
        yield 'capitals' => ['C:\\Media\\Show\\TVSHOW.NFO', true];
        yield 'mixed case' => ['/m/Album/album.Nfo', true];
        yield 'dots Windows drops' => ['C:/Media/movie.nfo...', true];
        yield 'spaces Windows drops' => ['C:/Media/movie.nfo  ', true];
        yield 'a stream of the file' => ['C:/Media/movie.nfo:Zone.Identifier', true];
        yield 'its main stream' => ['C:/Media/movie.nfo::$DATA', true];
        yield 'a trailing slash' => ['/media/movie.nfo/', true];
        yield 'a name of its extension alone' => ['/media/.nfo', true];
        yield 'a text file' => ['/media/movie.nfo.txt', false];
        yield 'a folder named so' => ['/media/movie.nfo/poster.jpg', false];
        yield 'mediainfo' => ['/data/mediainfo', false];
        yield 'info' => ['/media/info', false];
        yield 'a video' => ['/media/Movie.mkv', false];
        yield 'an empty path' => ['', false];
        yield 'no extension but the letters' => ['/media/moviefnfo', false];
    }

    #[DataProvider('paths')]
    public function testItKnowsAnNfoFileByItsName(string $path, bool $nfo): void
    {
        self::assertSame($nfo, NfoWriteGate::names($path));
    }

    public function testTheSettingIsOnByDefaultSoNothingChangesForAPersonWhoWritesFiles(): void
    {
        self::assertTrue(SettingsRegistry::defaultBool(NfoWriteGate::SETTING));
    }

    public function testItRefusesOnlyAnNfoFileAndOnlyWhileTheSwitchIsOff(): void
    {
        $refusal = NfoWriteGate::refusal($this->config(false), '/media/movie.nfo');
        self::assertNotNull($refusal);
        self::assertSame(NameMark::fromStars("Tabularr did not change the NFO file, because *Allow Tabularr to Write NFO Files* is off in the *NFO Files* section of the *Settings\u{00A0}→\u{00A0}Scanning* page.") . "\n/media/movie.nfo", $refusal->getMessage());
        self::assertNull(NfoWriteGate::refusal($this->config(false), '/media/movie.mkv'));
        self::assertNull(NfoWriteGate::refusal($this->config(true), '/media/movie.nfo'));
    }

    public function testATaskIsRefusedByNameWithTheSettingAndItsPage(): void
    {
        self::assertSame(
            NameMark::fromStars("*Write NFO Files* cannot run, because *Allow Tabularr to Write NFO Files* is off in the *NFO Files* section of the *Settings\u{00A0}→\u{00A0}Scanning* page."),
            NfoWriteGate::taskRefusal('Write NFO Files'),
        );
    }

    private function config(bool $on): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === NfoWriteGate::SETTING ? $on : SettingsRegistry::defaultBool($key));

        return $config;
    }
}
