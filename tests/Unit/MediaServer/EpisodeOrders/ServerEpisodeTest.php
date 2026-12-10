<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\ServerEpisode;
use PHPUnit\Framework\TestCase;

final class ServerEpisodeTest extends TestCase
{
    /**
     * A file is named by the number the server gives it. Jellyfin and Emby give a file they match to
     * no episode no number, so it is named by the number in its file name, and by nothing where the
     * name holds none, never S00E00.
     */
    public function testAFileTheServerGivesNoNumberIsNamedByItsFileName(): void
    {
        $numbered = new ServerEpisode('1', 1, 8, 'tmdb://8', 'An Endangered Elephant', paths: ['/tv/Berlin/Season 01/Berlin - S01E09 - An Endangered Elephant.mkv']);
        $unnumbered = new ServerEpisode('2', 0, 0, 'local://2', 'An Endangered Elephant', paths: ['/tv/Berlin/Season 01/Berlin (2023) - s01e09 - An Endangered Elephant.mkv']);
        $nameless = new ServerEpisode('3', 0, 0, 'local://3', 'Extra', paths: ['/tv/Berlin/Extras/Behind the Scenes.mkv']);

        self::assertSame('S01E08', $numbered->fileCode(), 'The server\'s number comes first.');
        self::assertSame('S01E09', $unnumbered->fileCode());
        self::assertSame('', $nameless->fileCode());
        self::assertSame('', (new ServerEpisode('4', 0, 0, 'local://4', 'Extra'))->fileCode(), 'With no path either.');
    }
}
