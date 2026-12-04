<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Notify;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNfoReader;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadTitle;
use App\MediaServer\Notify\MediaServerUpdateType;
use PHPUnit\Framework\TestCase;

/** Jellyfin and Emby are told of the folders of the written files, in one request, as of any changed file. */
final class JellyfinFamilyNfoReaderTest extends TestCase
{
    private bool $answers = true;

    public function testTheFoldersOfTheFilesAreToldOnceEach(): void
    {
        $sent = [];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('notifyLibraryUpdates')->willReturnCallback(function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $sent[] = array_map(static fn(array $update): string => $update['type']->value . ' ' . $update['path'], $updates);

            return $this->answers ? Result::success() : Result::runtimeFailure('Jellyfin did not answer.');
        });
        $reader = new JellyfinFamilyNfoReader($api, self::createStub(ResultHandler::class));
        $connection = new Connection('jf', 'Jellyfin', 'jellyfin', true, 'jf', 8096, false, '', 'key', '', [['local' => '/media/tv', 'remote' => '/data/tv']]);
        $title = new NfoReadTitle(1, MediaKind::Series, '/media/tv/Firefly', [
            '/media/tv/Firefly/tvshow.nfo',
            '/media/tv/Firefly/Season 01/S01E01.nfo',
            '/media/tv/Firefly/Season 01/S01E02.nfo',
        ], []);

        self::assertSame(['jellyfin', 'emby'], $reader->types());
        self::assertSame(NfoReadAnswer::Asked, $reader->read($connection, 'http://jf', $title)->getValue());
        $modified = MediaServerUpdateType::Modified->value;
        self::assertSame([[$modified . ' /data/tv/Firefly', $modified . ' /data/tv/Firefly/Season 01']], $sent);

        $this->answers = false;
        self::assertTrue($reader->read($connection, 'http://jf', $title)->isFailure());
    }
}
