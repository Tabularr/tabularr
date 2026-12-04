<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions;

use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\FileTypeName;
use App\Library\Extensions\FileTypeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;

final class FileTypeNameTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'video'              => ['mkv', 'MKV Video'],
            'video in capitals'  => ['MP4', 'MP4 Video'],
            'subtitle'           => ['srt', 'SRT Subtitle'],
            'audio'              => ['flac', 'FLAC Audio'],
            'image'              => ['jpg', 'JPG Image'],
            'nfo'                => ['nfo', 'NFO File'],
            'unknown'            => ['xyz', 'XYZ File'],
            'disc image'         => ['iso', 'ISO File'],
            'no extension'       => ['', 'File'],
            'a dot left on it'   => ['.mkv', 'MKV Video'],
        ];
    }

    #[DataProvider('names')]
    public function testANameIsTheExtensionInCapitalsAndItsKind(string $extension, string $expected): void
    {
        self::assertSame($expected, FileTypeName::of($extension));
    }

    #[DataProvider('names')]
    public function testTheSqlNameIsThePhpName(string $extension, string $expected): void
    {
        self::assertSame($expected, $this->sqlName($extension));
    }

    public function testTheSqlNameOfNullIsTheNameOfNoExtension(): void
    {
        $db = new SQLite3(':memory:');
        self::assertSame('File', $db->querySingle('SELECT ' . FileTypeName::sql('NULL')));
    }

    /**
     * Every extension Tabularr's own code sorts into video, audio, subtitles, and images gets the
     * word of that kind, so the column never says one kind where the code reads another.
     */
    public function testEveryExtensionTheCodeKnowsTakesTheWordOfItsKind(): void
    {
        $words = ['video' => 'Video', 'audio' => 'Audio', 'subtitle' => 'Subtitle', 'image' => 'Image'];
        foreach ($words as $group => $word) {
            $extensions = array_unique([...ExtensionGroupDefaults::getBuiltInGroup($group), ...FileTypeService::extensionsIn($group)]);
            self::assertNotSame([], $extensions);
            foreach ($extensions as $extension) {
                $expected = strtoupper($extension) . ' ' . $word;
                self::assertSame($expected, FileTypeName::of($extension), $extension);
                self::assertSame($expected, $this->sqlName($extension), $extension);
            }
        }
    }

    private function sqlName(string $extension): string
    {
        $db = new SQLite3(':memory:');
        $statement = $db->prepare('SELECT ' . FileTypeName::sql(':extension'));
        self::assertNotFalse($statement);
        $statement->bindValue(':extension', $extension, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertIsArray($row);

        self::assertIsString($row[0]);

        return $row[0];
    }
}
