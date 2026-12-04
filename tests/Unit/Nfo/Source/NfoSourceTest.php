<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Source;

use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Nfo\Source\NfoSource;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Logging\SpyLogger;

/**
 * Whether Tabularr wrote or filled NFO files is a read of the database, and its log line says what it
 * checked and the answer, so a person who reads the log of Rebuild Title Metadata does not take it for a
 * file that was written.
 */
final class NfoSourceTest extends LibraryMutationDatabaseTest
{
    public function testEachCheckSaysWhatItCheckedAndTheAnswer(): void
    {
        $logger = new SpyLogger();
        $source = new NfoSource(FixedLibraryRegistry::withPaths([]), $this->main, $logger, $this->factory, new ResultHandler($logger));

        self::assertFalse($source->isWritten());
        self::assertFalse($source->isFilled());
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (1, '/lib/Alien (1979)', 'Alien', 'movie', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (file_path, role_kind, media_title_id, file_size, file_mtime, filled_json, created_at, updated_at) VALUES ('/lib/Alien (1979)/movie.nfo', 'movie', 1, 10, 1, '{}', 'n', 'n')");
        self::assertTrue($source->isWritten());
        self::assertTrue($source->isFilled());

        self::assertSame([
            'Checked whether Tabularr wrote or filled any NFO file: no.',
            'Checked whether Tabularr filled tags into any NFO file: no.',
            'Checked whether Tabularr wrote or filled any NFO file: yes.',
            'Checked whether Tabularr filled tags into any NFO file: yes.',
        ], array_values(array_filter($logger->messagesAt(LogLevel::Debug), static fn(string $line): bool => str_contains($line, 'NFO'))));
    }
}
