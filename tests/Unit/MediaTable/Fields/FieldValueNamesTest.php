<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tvdb\TvdbTitleMapper;
use App\Core\Utils\Cast;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\Display\ServiceKind;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the one place that names the codes of a fixed set, and that the catalog serves from it. */
final class FieldValueNamesTest extends TestCase
{
    #[DataProvider('namedValues')]
    public function testAStoredCodeReadsByItsName(string $key, string $code, string $name): void
    {
        self::assertSame($name, FieldValueNames::nameOf($key, $code));
        self::assertArrayHasKey($key, MediaColumnReferenceCatalog::columns(), 'A named field is a column.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function namedValues(): iterable
    {
        $cases = [
            ['title.kind', 'movie', 'Movie'],
            ['title.status', 'inCinemas', 'In Cinemas'],
            ['mediamanager_title.status', 'continuing', 'Continuing'],
            ['mediamanager_title.episode_order', 'official', 'Aired'],
            ['mediamanager_title.episode_order', 'dvd', 'DVD'],
            ['mediamanager_file.quality_source', 'blurayRaw', 'Bluray Remux'],
            ['mediamanager_file.quality_source', 'webRip', 'WEBRip'],
            ['release.source', 'webdl', 'WEBDL'],
            ['release.streaming_service', 'nf', 'Netflix'],
            ['music.release_status', 'pseudo-release', 'Pseudo-Release'],
            ['audio.service_kind', 'CM', 'Complete Main'],
            ['audio.service_kind', 'CM HI', 'Complete Main, Hearing Impaired'],
            ['text.service_kind', 'C', 'Commentary'],
            ['themoviedb_title.match_method', 'source_id', 'Source ID'],
            ['thetvdb_title.match_source', 'servarr', 'Media Manager'],
            ['thetvdb_title.match_source', 'plex', 'Plex'],
            ['themoviedb_title.match_source', 'folder', 'Folder Name'],
            ['themoviedb_title.status', 'released', 'Released'],
            ['thetvdb_title.episode_order', 'aired', 'Aired'],
            ['themoviedb_match.state', 'person', 'Confirmed'],
            ['plex_entry.chapter_source', 'media', 'Media'],
            ['emby_entry.chapter_source', 'agent', 'Agent'],
            // Plex's episode order is stored as Tabularr's own code, as a provider's is.
            ['plex_title.episode_order', 'absolute', 'Absolute'],
            ['plex_title.episode_order', 'alternate', 'Alternate'],
        ];
        foreach ($cases as $case) {
            yield $case[0] . ' ' . $case[1] => $case;
        }
    }

    public function testACodeWithNoNameIsItsOwnName(): void
    {
        self::assertSame('rumored', FieldValueNames::nameOf('title.status', 'rumored'));
        self::assertSame('CM XX', FieldValueNames::nameOf('audio.service_kind', 'CM XX'));
        self::assertSame('', FieldValueNames::nameOf('title.status', ''));
        self::assertSame('movie', FieldValueNames::nameOf('title.title', 'movie'), 'A field that stores no code has no names.');
        self::assertSame('x', FieldValueNames::nameOf('no.such_field', 'x'));
    }

    /** The builders list what the cells show, from the catalog that both read. */
    public function testTheCatalogCarriesTheNamesForTheBuildersAndTheChips(): void
    {
        $named = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            $names = FieldValueNames::of(Cast::toString($meta['source']), Cast::toString($meta['field']));
            if ($names !== []) {
                self::assertSame($names, $meta['value_labels'] ?? null, $key);
                $named[] = $key;
            }
        }
        self::assertContains('title.status', $named);
        self::assertContains('themoviedb_title.match_state', $named);

        $chips = [];
        foreach (MediaTableMetadata::conditionLabels() as $group) {
            foreach ($group['fields'] as $field) {
                if (isset($field['value_labels'])) {
                    $chips[$group['group'] . '.' . $field['field']] = $field['value_labels'];
                }
            }
        }
        self::assertSame([], array_diff($named, array_keys($chips)));
        self::assertSame(['linked' => 'Linked', 'missing' => 'Missing'], $chips['mediamanager_title.linked'] ?? null, 'A presence field names its own values.');
    }

    /** A vocabulary another class owns is named whole, so a new value there arrives with a name here. */
    public function testEveryValueOfAVocabularyHasAName(): void
    {
        $status = static fn(\ReflectionClass $mapper): array => array_map(
            Cast::toString(...),
            [...array_values((array) $mapper->getConstant('SERIES_STATUS')), ...($mapper->hasConstant('MOVIE_STATUS') ? array_values((array) $mapper->getConstant('MOVIE_STATUS')) : [])],
        );
        $vocabularies = [
            'title.kind'                     => array_map(static fn(MediaKind $kind): string => $kind->titleKind(), MediaKind::cases()),
            'themoviedb_title.status'        => $status(new \ReflectionClass(TmdbTitleMapper::class)),
            'thetvdb_title.status'           => [...$status(new \ReflectionClass(TvdbTitleMapper::class)), 'released', 'announced'],
            'themoviedb_title.match_method'  => array_column(MetadataProviderMatchKind::cases(), 'value'),
            'themoviedb_title.match_source'  => array_diff(array_map(static fn(MetadataSource $source): string => $source->value, MetadataSource::cases()), [MetadataSource::MEDIAINFO]),
            'themoviedb_title.episode_order' => array_column(EpisodeOrder::cases(), 'value'),
            'themoviedb_match.state'         => array_column(EpisodeMatchState::cases(), 'value'),
            'release.streaming_service'      => SettingsRegistry::RELEASE_STREAMING_SERVICES,
            'audio.service_kind'             => array_keys(ServiceKind::MAP),
        ];
        foreach ($vocabularies as $key => $values) {
            self::assertNotSame([], $values, $key);
            [$source, $field] = explode('.', $key, 2);
            self::assertSame([], array_diff($values, array_keys(FieldValueNames::of($source, $field))), $key);
        }

        $patterns = (array) new \ReflectionClass(ReleaseFactsParser::class)->getConstant('SOURCE_PATTERNS');
        self::assertSame(array_keys($patterns), array_keys(ReleaseFactsParser::SOURCE_NAMES));
    }
}
