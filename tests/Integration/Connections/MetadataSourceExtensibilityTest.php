<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Config\AppSettingsRepository;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Presenters\MediaServerTypes;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A media server type declared by its module alone ranks in metadata precedence, shows in the
 * metadata priority list, joins the merge and reaches the browser's media server list.
 *
 * Each test installs `fakeserver` through {@see FakeConnectionModule} beside
 * `ConnectionsDefinitions::MODULES`, and restores the real catalog in `finally`.
 */
final class MetadataSourceExtensibilityTest extends TestCase
{
    private const string TYPE = 'fakeserver';

    /** The memoized folds of the catalog, which a test that changes the catalog must reset. */
    private const array MEMOIZED_CATALOGS = [
        MediaColumnReferenceCatalog::class,
        LibraryVocabulary::class,
        MediaTableMetadata::class,
        MetadataMergeService::class,
    ];

    public function testTheShippedOrderRanksTheTypeAfterTheMediaServersAndBeforeMediaInfo(): void
    {
        $this->withFakeServer(function (): void {
            self::assertSame(
                ['servarr', 'nfo', 'plex', 'jellyfin', 'emby', self::TYPE, 'thetvdb', 'themoviedb', 'mediainfo'],
                MetadataSource::toValues(MetadataSourcePrecedence::defaults($jsonProblem)),
            );
        });
    }

    /** A saved order keeps its own order, and the new type joins it after the listed media servers. */
    public function testASavedOrderKeepsItsOrderAndTakesTheTypeAfterItsMediaServers(): void
    {
        $this->withFakeServer(function (): void {
            self::assertSame(
                ['emby', 'servarr', 'nfo', 'plex', 'jellyfin', self::TYPE, 'thetvdb', 'themoviedb', 'mediainfo'],
                $this->resolving(['emby', 'servarr', 'plex', 'jellyfin', 'mediainfo']),
            );
            self::assertSame(
                ['servarr', 'nfo', 'plex', 'jellyfin', 'emby', self::TYPE, 'thetvdb', 'themoviedb', 'mediainfo'],
                $this->resolving(['servarr', 'plex']),
            );
            self::assertSame(
                ['mediainfo', 'jellyfin', 'plex', 'servarr', 'nfo', 'emby', self::TYPE, 'thetvdb', 'themoviedb'],
                $this->resolving(['mediainfo', 'jellyfin', 'plex', 'servarr', 'emby']),
            );
        });
    }

    public function testThePriorityListRendersTheTypeWithItsLabelAndTheLetterTile(): void
    {
        $this->withFakeServer(function (): void {
            $counts = [];
            foreach (MetadataSource::cases() as $source) {
                $counts[$source->value] = 1;
            }
            $html = (new CheckedViewRenderer(dirname(__DIR__, 3) . '/src/Web/Views'))->render('partials/settings/metadata/priority-list.php', [
                'metadata_precedence'    => MetadataSourcePrecedence::defaults($jsonProblem),
                'metadata_source_counts' => $counts,
            ]);

            preg_match_all('/data-metadata-source="([a-z0-9]+)"/', $html, $rows);
            self::assertSame(['servarr', 'nfo', 'plex', 'jellyfin', 'emby', self::TYPE, 'thetvdb', 'themoviedb', 'mediainfo'], $rows[1]);
            self::assertStringContainsString('<span class="metadata-priority-name">FakeServer</span>', $html);
            self::assertStringContainsString('Titles, release dates, content ratings, genres, studio, original titles, taglines, and summaries come from FakeServer.', $html);
            self::assertStringContainsString('<span class="settings-mark settings-mark--letter" aria-hidden="true">F</span>', $html);
        });
    }

    public function testTheMergeReadsTheTypeUnderItsOwnPrefix(): void
    {
        $this->withFakeServer(function (): void {
            $titleFields = self::fieldMap('titleFieldMap');
            self::assertSame(self::TYPE . '_title', $titleFields['title'][self::TYPE] ?? null);
            self::assertSame(self::TYPE . '_studio', $titleFields['studio'][self::TYPE] ?? null);
            self::assertSame(self::TYPE . '_title', self::fieldMap('memberFieldMap')['name'][self::TYPE] ?? null);
            self::assertSame(self::TYPE . '_title', self::fieldMap('groupFieldMap')['name'][self::TYPE] ?? null);
        });
    }

    public function testTheBrowserListOffersTheType(): void
    {
        $this->withFakeServer(function (): void {
            self::assertSame(
                ['type' => self::TYPE, 'label' => 'FakeServer', 'logo' => null, 'incrementalWalk' => false],
                MediaServerTypes::forBrowser()[3] ?? null,
            );
        });
    }

    /** Runs `$test` with `fakeserver` installed, and restores the real catalog after it. */
    private function withFakeServer(\Closure $test): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor(self::TYPE, ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
        self::resetMemoizedCatalogs();
        try {
            $test();
        } finally {
            FakeConnectionModule::$descriptors = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            self::resetMemoizedCatalogs();
        }
    }

    /**
     * @param list<string> $saved
     * @return list<string>
     */
    private function resolving(array $saved): array
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => $saved]));

        return (new MetadataSourcePrecedence($settings, new ResultHandler(self::createStub(LoggerInterface::class))))->resolveValues();
    }

    /** @return array<string, array<string, string>> */
    private static function fieldMap(string $method): array
    {
        /** @var array<string, array<string, string>> */
        return (new \ReflectionMethod(MetadataMergeService::class, $method))->invoke(null);
    }

    private static function resetMemoizedCatalogs(): void
    {
        foreach (self::MEMOIZED_CATALOGS as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                if (str_ends_with($property->getName(), 'Memo')) {
                    $property->setValue(null, null);
                }
            }
        }
    }
}
