<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Writing;

use App\Config\InstallationId;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoState;
use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A file says itself which Tabularr installation wrote it, until anybody changes a byte of it. */
final class NfoMarkTest extends TestCase
{
    private const string INSTALLATION = '0123456789abcdef';

    private const string BODY = "<movie>\n  <title>Alien</title>\n</movie>\n";

    private const string PLACE = '1111222233334444';

    /**
     * A file is the installation's whose home, the machine and the data folder, wrote it. A reinstall makes a
     * new name in the same home, and a copied database keeps the name in another.
     */
    public function testAFileIsTheInstallationsOfItsHome(): void
    {
        $bytes = NfoMark::marked(NfoXml::DECLARATION, self::BODY, self::INSTALLATION, self::PLACE);

        self::assertStringContainsString('installation 0123456789abcdef at 1111222233334444,', $bytes);
        self::assertSame([self::INSTALLATION, self::PLACE], [NfoMark::writer($bytes), NfoMark::place($bytes)]);
        self::assertTrue(NfoMark::holds($bytes, 'fedcba9876543210', self::PLACE), 'A reinstall on the same server and data folder.');
        self::assertFalse(NfoMark::holds($bytes, self::INSTALLATION, '5555666677778888'), 'A copied database on another machine, or a backup restored there.');
        self::assertFalse(NfoMark::holds($bytes, 'fedcba9876543210', '5555666677778888'), 'Another installation elsewhere.');
        self::assertFalse(NfoMark::holds($bytes, 'fedcba9876543210', ''));
        self::assertNull(NfoMark::writer(str_replace(self::PLACE, '1111222233334445', $bytes)), 'The place is part of what the hash holds.');
        $named = NfoMark::marked(NfoXml::DECLARATION, self::BODY, self::INSTALLATION);
        self::assertSame('', NfoMark::place($named), 'A mark of the name alone, as written before.');
        self::assertTrue(NfoMark::holds($named, self::INSTALLATION, self::PLACE), 'It is the named installation\'s.');
        self::assertFalse(NfoMark::holds($named, 'fedcba9876543210', self::PLACE));
    }

    public function testAHomeIsTheMachineAndTheDataFolder(): void
    {
        $home = InstallationId::homeOf('2c1f0e6b9d8a4b7c', '/var/lib/tabularr');

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $home);
        self::assertSame($home, InstallationId::homeOf('2c1f0e6b9d8a4b7c', '/var/lib/tabularr/'), 'A trailing slash names the same folder.');
        self::assertNotSame($home, InstallationId::homeOf('2c1f0e6b9d8a4b7d', '/var/lib/tabularr'), 'Another machine.');
        self::assertNotSame($home, InstallationId::homeOf('2c1f0e6b9d8a4b7c', '/srv/tabularr'), 'Another data folder.');
        self::assertSame('', InstallationId::homeOf('', '/var/lib/tabularr'), 'No machine, no home.');
    }

    public function testAMarkedFileIsTabularrsAndReadsAsAnyOther(): void
    {
        $bytes = NfoMark::marked(NfoXml::DECLARATION, self::BODY, self::INSTALLATION);

        self::assertTrue(NfoMark::holds($bytes, self::INSTALLATION));
        self::assertStringStartsWith(NfoXml::DECLARATION . "\n<!-- Written by Tabularr installation 0123456789abcdef, which", $bytes, 'Plex does not read a file whose declaration is not first.');
        $document = NfoParser::parse($bytes);
        self::assertSame(NfoState::Read, $document->state);
        self::assertSame('Alien', $document->blocks[0]->title);
    }

    #[DataProvider('changes')]
    public function testAnyChangeMakesItSomebodyElses(string $from, string $to): void
    {
        $bytes = NfoMark::marked(NfoXml::DECLARATION, self::BODY, self::INSTALLATION);
        $changed = str_replace($from, $to, $bytes);
        self::assertNotSame($bytes, $changed);

        self::assertNull(NfoMark::writer($changed));
    }

    /** @return \Iterator<string, array{string, string}> */
    public static function changes(): \Iterator
    {
        yield 'a value' => ['Alien', 'Aliens'];
        yield 'a line after it' => ["</movie>\n", "</movie>\nhttps://www.themoviedb.org/movie/348\n"];
        yield 'the declaration' => ['standalone="yes"', 'standalone="no"'];
        yield 'the line ends' => ["\n", "\r\n"];
        yield 'a byte order mark' => ['<?xml', "\xEF\xBB\xBF<?xml"];
        yield 'the mark itself' => ['Written by Tabularr', 'Written by Someone'];
        yield 'the installation' => ['0123456789abcdef', '0123456789abcdee'];
    }

    public function testAFileOfAnotherToolIsNone(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/Fixtures/Nfo/*.nfo') ?: [] as $file) {
            self::assertNull(NfoMark::writer((string) file_get_contents($file)), basename($file));
        }
        self::assertNull(NfoMark::writer(''));
    }
}
