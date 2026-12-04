<?php

declare(strict_types=1);

namespace Tests\Integration\Connections\Servarr;

use App\Connections\Servarr\ServarrWebhookReader;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Replays upgrade webhooks recorded from disposable Sonarr and Radarr clones. */
final class ServarrUpgradeWebhookTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function downloads(): iterable
    {
        yield 'Sonarr 4.0.20.3012' => ['sonarr', 'sonarr'];
        yield 'Sonarr 5.0.0.2742' => ['sonarr', 'sonarr5'];
        yield 'Radarr 6.3.0.10514' => ['radarr', 'radarr'];
    }

    /** @return iterable<string, array{string}> */
    public static function apps(): iterable
    {
        yield 'Sonarr 4.0.20.3012' => ['sonarr'];
        yield 'Radarr 6.3.0.10514' => ['radarr'];
    }

    /** The deleted file's id lets the cleanup trash a renamed twin that carries the deleted file's manager row. */
    #[DataProvider('downloads')]
    public function testRecordedDownloadNamesTheFileTheUpgradeReplaced(string $app, string $recording): void
    {
        $body = $this->payload($recording);
        $reader = new ServarrWebhookReader();
        $titleRow = $body[$app === 'sonarr' ? 'series' : 'movie'];
        $fileRow = $body[$app === 'sonarr' ? 'episodeFile' : 'movieFile'];
        self::assertIsArray($titleRow);
        self::assertIsArray($fileRow);
        self::assertIsArray($body['deletedFiles']);
        self::assertIsArray($body['deletedFiles'][0]);
        $title = $titleRow[$app === 'sonarr' ? 'path' : 'folderPath'];
        $current = $fileRow['path'];
        $deletedId = Cast::toString($body['deletedFiles'][0]['id'] ?? null);
        self::assertNotSame('', $deletedId);
        self::assertSame([[
            'file' => $body['deletedFiles'][0]['path'],
            'title' => $title,
            'upgrade' => $current,
            'id' => $deletedId,
        ]], $reader->upgrades($app, $body));
        self::assertSame([$current], $reader->filePaths($app, $body));
    }

    #[DataProvider('downloads')]
    public function testAnOrdinaryImportKeepsItsCurrentPathAndHasNoReplacement(string $app, string $recording): void
    {
        $body = $this->payload($recording);
        $body['isUpgrade'] = false;
        $reader = new ServarrWebhookReader();
        self::assertSame([], $reader->upgrades($app, $body));
        $fileRow = $body[$app === 'sonarr' ? 'episodeFile' : 'movieFile'];
        self::assertIsArray($fileRow);
        self::assertSame([$fileRow['path']], $reader->filePaths($app, $body));
    }

    #[DataProvider('apps')]
    public function testRecordedDeleteForUpgradeStillLaunchesNoWork(string $app): void
    {
        $raw = file_get_contents(__DIR__ . '/../../../Fixtures/Webhooks/' . $app . '-upgrade-delete.json');
        self::assertIsString($raw);
        $body = Json::decodeObjectOrEmpty($raw);
        $reader = new ServarrWebhookReader();
        self::assertSame('upgrade', $body['deleteReason']);
        self::assertSame([], $reader->upgrades($app, $body));
        self::assertSame([], $reader->filePaths($app, $body));
        self::assertSame([], $reader->missingFiles($app, $body));
    }

    public function testMalformedAndUnrelatedPayloadsYieldNoReplacement(): void
    {
        $reader = new ServarrWebhookReader();
        $body = $this->payload('sonarr');
        foreach ([[], ['isUpgrade' => 'true'], ['eventType' => 'Grab'], ['deletedFiles' => 'bad'],
            ['deletedFiles' => [null, ['path' => []], ['path' => '']]], ['series' => null], ['episodeFile' => null]] as $changes) {
            $candidate = $changes === [] ? [] : array_replace($body, $changes);
            self::assertSame([], $reader->upgrades('sonarr', $candidate));
        }
        self::assertSame([], $reader->upgrades('lidarr', $body));
    }

    /** @return array<string, mixed> */
    private function payload(string $recording): array
    {
        $raw = file_get_contents(__DIR__ . '/../../../Fixtures/Webhooks/' . $recording . '-upgrade-download.json');
        self::assertIsString($raw);
        return Json::decodeObjectOrEmpty($raw);
    }
}
