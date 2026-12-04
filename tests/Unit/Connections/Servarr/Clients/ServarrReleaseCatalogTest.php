<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ReleaseEditFixtureFactory;

final class ServarrReleaseCatalogTest extends TestCase
{
    public function testCatalogUsesNestedQualityIdsIncludingUnknownAndCustomDisplayNames(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with('http://sonarr/api/v3/qualitydefinition', ['X-Api-Key: test-key'])
            ->willReturn(['ok' => true, 'status' => 200, 'error' => null,
                'body' => json_encode([['id' => 77, 'title' => 'My Remux', 'quality' => ['id' => 20, 'name' => 'Bluray-1080p Remux']],
                    ['id' => 78, 'title' => 'Unknown', 'quality' => ['id' => 0, 'name' => 'Unknown']]], JSON_THROW_ON_ERROR)]);
        $client = new ServarrQualityDefinitionClient(self::createStub(LoggerInterface::class), $http, new ServarrFetchFailureTracker());
        $result = $client->choices(ReleaseEditFixtureFactory::target()->context);
        self::assertTrue($result->isSuccess());
        self::assertSame('My Remux', $result->getValue()['remux-1080p']->label);
        self::assertSame(20, $result->getValue()['remux-1080p']->quality['id']);
        self::assertSame(0, $result->getValue()['unknown']->quality['id']);
    }

    public function testSelectedFileReadsRepeatQueryIdsAndBypassTheTitleCache(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')->with('http://radarr/api/v3/moviefile?movieFileIds=101&movieFileIds=102', ['X-Api-Key: test-key'])
            ->willReturn(['ok' => true, 'status' => 200, 'error' => null,
                'body' => '[{"id":101,"movieId":8,"path":"/media/1.mkv"},{"id":102,"movieId":8,"path":"/media/2.mkv"}]']);
        $client = new ServarrFilesClient(self::createStub(LoggerInterface::class), $http, new ServarrFetchFailureTracker());
        $context = ReleaseEditFixtureFactory::target('radarr')->context;
        foreach ([1, 2] as $read) {
            $result = $client->getFilesByIds($context, [101, 102]);
            self::assertTrue($result->isSuccess());
            self::assertSame([101, 102], array_column($result->getValue(), 'id'));
        }
    }
}
