<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrCustomFormatProcessor;
use PHPUnit\Framework\TestCase;

final class ServarrCustomFormatProcessorTest extends TestCase
{
    public function testGetItemFilesCustomFormatScoresUsesArrFileModels(): void
    {
        $file = ServarrApiFile::fromApiData([
            'path'              => '/media/Videos/movie.mkv',
            'customFormatScore' => 5100,
            'customFormats'     => [
                ['id' => 87, 'name' => 'AAC'],
                ['id' => 95, 'name' => '5.1 Surround'],
            ],
        ], 'movieId');

        $itemProvider = self::createStub(ServarrItemClient::class);
        $itemProvider->method('getItem')->willReturn(['qualityProfileId' => 42]);

        $qualityProfileProvider = self::createStub(ServarrQualityProfileClient::class);
        $qualityProfileProvider->method('getFormatScores')->willReturn([
            95 => 5000,
            87 => 100,
        ]);

        $filesProvider = self::createStub(ServarrFilesClient::class);
        $filesProvider->method('getFiles')->willReturn([$file]);

        $processor = new ServarrCustomFormatProcessor($itemProvider, $qualityProfileProvider, $filesProvider);
        /* @phpstan-ignore argument.type */
        $context = new ServarrContext(ServarrTypeMeta::forType('radarr'), '/tmp/title', 'http://radarr', 'api-key');

        $result = $processor->getItemFilesCustomFormatScores($context, 14630);

        $this->assertSame([
            '/media/Videos/movie.mkv' => [
                'totalScore' => 5100,
                'breakdown'  => [
                    ['id' => 95, 'name' => '5.1 Surround', 'score' => 5000],
                    ['id' => 87, 'name' => 'AAC', 'score' => 100],
                ],
            ],
        ], $result);
    }
}
