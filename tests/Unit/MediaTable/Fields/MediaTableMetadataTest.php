<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Utils\Cast;
use App\Core\ValueCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\TestCase;

final class MediaTableMetadataTest extends TestCase
{
    /**
     * A media server's field of the tags on a title takes the server's own word, Labels for
     * Plex and Tags for Jellyfin and Emby, in the filter and the column alike, and a column a
     * preset saved as Labels shows the new name.
     */
    public function testEachMediaServerNamesItsTitleTagsWithItsOwnWord(): void
    {
        $fields = MediaTableMetadata::filterFields();
        $columns = MediaColumnReferenceCatalog::columns();

        self::assertSame(
            [['Labels', 'Labels'], ['Tags', 'Tags'], ['Tags', 'Tags']],
            array_map(
                static fn(string $key): array => [Cast::toString($fields[$key]['label'] ?? ''), Cast::toString($columns[$key]['label'] ?? '')],
                ['plex_title.labels', 'jellyfin_title.labels', 'emby_title.labels'],
            ),
        );
        self::assertSame(['Labels'], $columns['jellyfin_title.labels']['default_labels'] ?? null);
    }

    public function testCanonicalDatetimeFieldsFollowDbClockWriters(): void
    {
        $actual = [];
        foreach (MediaTableMetadata::filterFields() as $key => $field) {
            if (($field['datetime_canonical'] ?? false) === true) {
                $actual[] = $key;
            }
        }
        $expected = ['file.created_at', 'mediamanager_title.remote_added_at', 'mediamanager_file.remote_added_at'];
        foreach (['plex', 'jellyfin', 'emby'] as $service) {
            foreach (['title', 'volume', 'entry'] as $grain) {
                $expected[] = $service . '_' . $grain . '.remote_added_at';
            }
        }
        // A metadata provider's Last Fetched is the DbClock instant of its last answer.
        $expected[] = 'themoviedb_title.fetched_at';
        $expected[] = 'thetvdb_title.fetched_at';
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
    }

    public function testBuilderFieldsPreserveTheirIdentitiesAndComparisonAvailability(): void
    {
        $fields = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            self::assertArrayHasKey('label', $group);
            self::assertArrayHasKey('multi_track', $group);
            self::assertArrayHasKey('calculated', $group);
            self::assertIsArray($group['fields']);
            foreach ($group['fields'] as $field) {
                self::assertIsArray($field);
                $key = Cast::toString($field['key'] ?? '');
                self::assertSame(Cast::toString($group['group']) . '.' . Cast::toString($field['field'] ?? ''), $key);
                $fields[$key] = $field;
            }
        }
        self::assertGreaterThan(300, count($fields));
        self::assertSame(['domain' => 'bytes', 'kind' => 'number', 'percent' => true], $fields['file.file_size']['comparison'] ?? null);
        self::assertTrue($fields['title.artist']['hidden'] ?? false);
        self::assertArrayNotHasKey('hidden', $fields['title.title']);
        self::assertArrayNotHasKey('comparison', $fields['file.filename']);
        self::assertArrayNotHasKey('comparison', $fields['general.extra']);
    }

    /**
     * The labels a filter chip and the line under a rule read name a source as the builders' source
     * lists do, and a Yes or No field's 1 and 0 as its value list does, so a chip says
     * "Subtitle · No track · Forced ≠ Yes" and never "Text" or "1".
     */
    public function testConditionLabelsUseTheBuildersNames(): void
    {
        $groups = array_column(MediaTableMetadata::conditionLabels(), null, 'group');
        self::assertSame('Subtitle', $groups['text']['label']);
        self::assertSame('Release Info', $groups['release']['label']);
        self::assertSame('Video', $groups['video']['label']);

        $forced = array_column($groups['text']['fields'], null, 'field')['forced'];
        self::assertSame(['1' => 'Yes', '0' => 'No'], $forced['value_labels'] ?? null);
    }

    public function testFilterOperatorsKeepTextNumericBooleanAndLookupContracts(): void
    {
        $fields = MediaTableMetadata::filterFields();
        foreach ([
            'file.filename' => ['eq', 'neq', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_null', 'is_not_null'],
            'file.file_size' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'is_not_null'],
            'general.is_streamable' => ['eq', 'neq', 'is_null', 'is_not_null'],
            'file.library_id' => ['eq', 'neq', 'is_null', 'is_not_null'],
        ] as $key => $operators) {
            self::assertSame($operators, $fields[$key]['operators'], $key);
        }
        self::assertSame('general', $fields['general.duration']['source']);
        self::assertSame('duration', $fields['general.duration']['field']);
        self::assertSame('file.file_path', MediaTableMetadata::normalizeSortKey('unknown'));
        self::assertSame('size', MediaTableMetadata::normalizeSortKey(' FILE.FILE_SIZE '));
        self::assertSame('size', MediaTableMetadata::normalizeSortKey('size'));
        self::assertSame('filename', MediaTableMetadata::normalizeSortKey('filename'));
    }

    /**
     * A field's operators are the rows of the builder's operator menu, so an operator that a field
     * listed twice showed twice in that menu, which the numeric fields with known values did when
     * their list joined the equality operators to the numeric ones that already hold them.
     */
    public function testEveryFilterFieldListsEachOperatorOnce(): void
    {
        $doubled = [];
        foreach (MediaTableMetadata::filterFields() as $key => $field) {
            $operators = is_array($field['operators'] ?? null) ? array_map(static fn(mixed $operator): string => Cast::toString($operator), $field['operators']) : [];
            if (count($operators) !== count(array_unique($operators))) {
                $doubled[] = $key;
            }
        }
        self::assertSame([], $doubled);

        $fields = MediaTableMetadata::filterFields();
        $numeric = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'is_not_null'];
        foreach (['video.bit_depth', 'audio.channels', 'audio.sampling_rate', 'audio.bit_depth'] as $key) {
            self::assertSame($numeric, $fields[$key]['operators'] ?? null, $key);
        }
    }

    // Constants

    /**
     * A field with no operators is a column alone, such as Not Sent by Tabularr or Episode Order,
     * which is filled after the page is read, so no filter, rule, or value list may name it.
     */
    public function testAFieldWithNoOperatorsIsNoAllowedFilterField(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();

        foreach (['plex_title', 'plex_volume', 'plex_entry'] as $source) {
            self::assertNotContains('not_sent', $allowed[$source] ?? [], $source . '.not_sent is a column alone.');
        }
        self::assertNotContains('episode_order', $allowed['title'] ?? [], 'title.episode_order is a column alone.');
        self::assertContains('summary', $allowed['title'] ?? [], 'A field with operators stays allowed.');
    }

    public function testConstantsAreDefined(): void
    {
        self::assertSame('default', MediaTableMetadata::DEFAULT_COLUMN_PRESET_ID);
        self::assertSame('default', MediaTableMetadata::DEFAULT_FILTER_PRESET_ID);
        self::assertSame('__none__', MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID);
        self::assertSame('__none__', MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID);
    }

    // filterFields()

    public function testFilterFieldsReturnsFlatSourceFieldMap(): void
    {
        $fields = MediaTableMetadata::filterFields();

        // Every key should be in "source.field" format
        self::assertArrayHasKey('file.filename', $fields);
        self::assertArrayHasKey('file.file_extension', $fields);
        self::assertArrayHasKey('title.title', $fields);

        // Each entry should carry key, source, field metadata
        $entry = $fields['file.filename'];
        self::assertSame('file.filename', $entry['key']);
        self::assertSame('file', $entry['source']);
        self::assertSame('filename', $entry['field']);
        self::assertArrayHasKey('type', $entry);
        self::assertArrayHasKey('label', $entry);
        self::assertArrayHasKey('operators', $entry);
    }

    /**
     * The two fields that say whether an episode is at the same number in the order Tabularr uses
     * name that number, and keep their keys, so a saved preset or filter that names them still
     * finds them.
     */
    public function testTheSameNumberFieldsNameTheNumberAndKeepTheirKeys(): void
    {
        $fields = MediaTableMetadata::filterFields();

        self::assertSame('Next Episode at Same Number', $fields['title.next_episode_fit']['label'] ?? null);
        foreach (['themoviedb_title', 'thetvdb_title'] as $source) {
            self::assertSame('Newest Episode at Same Number', $fields[$source . '.newest_episode_fits']['label'] ?? null, $source);
        }
    }

    public function testFilterFieldsIncludesAllSources(): void
    {
        $fields = MediaTableMetadata::filterFields();

        // Check that known sources are present
        $sources = array_unique(array_map(static fn(array $f): string => Cast::toString($f['source']), array_values($fields)));
        self::assertContains('file', $sources);
        self::assertContains('title', $sources);
        self::assertContains('volume', $sources);
        self::assertContains('entry', $sources);
    }

    // filterBuilderCatalog()

    public function testFilterBuilderCatalogReturnsGroupedStructure(): void
    {
        $catalog = MediaTableMetadata::filterBuilderCatalog();

        self::assertNotEmpty($catalog);

        // First group should be 'file'
        $firstGroup = $catalog[0];
        self::assertArrayHasKey('group', $firstGroup);
        self::assertArrayHasKey('label', $firstGroup);
        self::assertArrayHasKey('fields', $firstGroup);

        // Each field in the group should have a key in "source.field" format
        /** @var array<int, array{key: string}> $fields */
        $fields = $firstGroup['fields'];
        foreach ($fields as $field) {
            self::assertArrayHasKey('key', $field);
            self::assertStringContainsString('.', $field['key']);
        }
    }

    // isEnumFilterField()

    public function testEachCatalogFieldNamesItsValueCatalog(): void
    {
        $fields = MediaTableMetadata::filterFields();
        $expected = [
            'file.file_extension'       => [ValueCatalog::Extension, null],
            'file.file_type'            => [ValueCatalog::FileType, null],
            'general.file_extension'    => [ValueCatalog::Extension, null],
            'video.language'            => [ValueCatalog::Language, null],
            'video.language_normalized' => [ValueCatalog::Language, 'iso2-upper'],
            'video.format_level'        => [ValueCatalog::VideoFormatLevel, null],
            'audio.language'            => [ValueCatalog::AudioLanguage, null],
            'audio.language_normalized' => [ValueCatalog::AudioLanguage, 'iso2-upper'],
            'audio.channel_layout'      => [ValueCatalog::ChannelLayout, null],
            'text.language'             => [ValueCatalog::SubtitleLanguage, null],
            'text.language_normalized'  => [ValueCatalog::SubtitleLanguage, 'iso2-upper'],
        ];

        foreach ($expected as $key => [$catalog, $form]) {
            self::assertSame($catalog->value, $fields[$key]['suggest'] ?? null, $key);
            self::assertSame($form, $fields[$key]['suggest_form'] ?? null, $key);
        }
        $named = array_keys(array_filter($fields, static fn(array $meta): bool => isset($meta['suggest'])));
        sort($named);
        $keys = array_keys($expected);
        sort($keys);
        self::assertSame($keys, $named);
    }

    /** Both File Extension fields take `@group` values, and no other field does. */
    public function testExtensionFieldsAreTheTwoFileExtensionFields(): void
    {
        $extensionFields = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            if (MediaTableMetadata::isExtensionFilterField(Cast::toString($meta['source']), Cast::toString($meta['field']))) {
                $extensionFields[] = $key;
            }
        }
        sort($extensionFields);

        self::assertSame(['file.file_extension', 'general.file_extension'], $extensionFields);
        self::assertFalse(MediaTableMetadata::isExtensionFilterField('title', 'file_extension'));
    }

    public function testEverySuggestedCatalogIsAValueCatalogCase(): void
    {
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            if (isset($meta['suggest'])) {
                self::assertNotNull(ValueCatalog::tryFrom(Cast::toString($meta['suggest'])), $key);
            }
        }
    }

    public function testIsEnumFilterFieldReturnsTrueForEnumField(): void
    {
        // file_extension is declared as enum (value_type = 'enum')
        self::assertTrue(MediaTableMetadata::isEnumFilterField('file', 'file_extension'));
    }

    public function testIsEnumFilterFieldReturnsFalseForFreeTextField(): void
    {
        // filename is declared as free text (value_type = 'free')
        self::assertFalse(MediaTableMetadata::isEnumFilterField('file', 'filename'));
    }

    public function testIsEnumFilterFieldReturnsFalseForUnknownSource(): void
    {
        self::assertFalse(MediaTableMetadata::isEnumFilterField('nonexistent', 'field'));
    }

    public function testIsEnumFilterFieldReturnsFalseForUnknownField(): void
    {
        self::assertFalse(MediaTableMetadata::isEnumFilterField('file', 'unknown_field'));
    }

    // isLookupFilterField()

    public function testIsLookupFilterFieldTrueForNameMapFields(): void
    {
        // Servarr tags / custom formats are name_map (value comes from the lookup pool).
        self::assertTrue(MediaTableMetadata::isLookupFilterField('mediamanager_title', 'tags'));
        self::assertTrue(MediaTableMetadata::isLookupFilterField('mediamanager_file', 'custom_formats'));
    }

    public function testIsLookupFilterFieldTrueForIdMapField(): void
    {
        // library_id stays id_map (local ids, unique).
        self::assertTrue(MediaTableMetadata::isLookupFilterField('file', 'library_id'));
    }

    public function testIsLookupFilterFieldFalseForEnumAndTextArrayFields(): void
    {
        // genres / languages are enum text arrays, served by the distinct-values endpoint.
        self::assertFalse(MediaTableMetadata::isLookupFilterField('title', 'genres'));
        self::assertFalse(MediaTableMetadata::isLookupFilterField('mediamanager_file', 'languages'));
        self::assertFalse(MediaTableMetadata::isLookupFilterField('file', 'file_extension'));
    }

    public function testIsLookupFilterFieldFalseForUnknownField(): void
    {
        self::assertFalse(MediaTableMetadata::isLookupFilterField('file', 'unknown_field'));
        self::assertFalse(MediaTableMetadata::isLookupFilterField('nonexistent', 'field'));
    }

    // allowedFilterFields()

    public function testAllowedFilterFieldsReturnsSourceToFieldListMap(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();

        self::assertArrayHasKey('file', $allowed);
        self::assertArrayHasKey('title', $allowed);
        self::assertArrayHasKey('volume', $allowed);
        self::assertArrayHasKey('entry', $allowed);

        // Each value should be a list of field names
        self::assertIsArray($allowed['file']);
        self::assertContains('filename', $allowed['file']);
        self::assertContains('file_extension', $allowed['file']);
    }

    public function testAllowedFilterFieldsHasNoDuplicateSources(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();
        $sources = array_keys($allowed);

        self::assertSame($sources, array_unique($sources));
    }

    // columns()

    public function testColumnsReturnsNonEmptyArray(): void
    {
        $columns = MediaTableMetadata::columns();

        self::assertNotEmpty($columns);
        self::assertArrayHasKey('file.filename', $columns);
    }

    // legacy (hidden) fields

    /**
     * The title-grain people fields were superseded by the unified `people` group. They
     * stay VALID (a saved preset must keep compiling) but are flagged `hidden`, which is
     * what the builders use to drop them from the field menu.
     */
    public function testLegacyTitlePeopleFieldsStayValidButAreFlaggedHidden(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();
        foreach (['person', 'actors', 'directors', 'writers', 'producers'] as $field) {
            self::assertContains($field, $allowed['title'], "title.{$field} must still validate.");
        }

        $hidden = [];
        $visible = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            /** @var array<int, array<string, mixed>> $fields */
            $fields = $group['fields'] ?? [];
            foreach ($fields as $field) {
                $key = Cast::toString($field['key'] ?? '');
                if (($field['hidden'] ?? false) === true) {
                    $hidden[] = $key;
                    continue;
                }
                $visible[] = $key;
            }
        }

        self::assertSame(
            ['title.artist', 'title.person', 'title.actors', 'title.directors', 'title.writers', 'title.producers', 'title.episode_order', 'plex_title.not_sent', 'plex_volume.not_sent', 'plex_entry.not_sent'],
            $hidden,
            'Only the superseded people fields, the developer-hidden artist, and the columns filled after the page is read, which no filter reads, may be hidden.',
        );
        // A hidden field keeps its metadata so an existing rule can still render.
        $fields = MediaTableMetadata::filterFields();
        self::assertArrayHasKey('title.actors', $fields);
        self::assertNotEmpty($fields['title.actors']['operators'] ?? []);
        // The replacements are visible.
        self::assertContains('people.actor', $visible);
        self::assertContains('people.person', $visible);
    }

    /**
     * Every role the tag normalizer writes must be filterable, and Music Tags must expose
     * the file's own MusicBrainz claim (that is the point of a raw per-source group).
     */
    public function testPeopleAndMusicFilterFieldsCoverRolesAndMusicBrainzIds(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();

        self::assertContains('mixer', $allowed['people']);
        self::assertContains('remixer', $allowed['people']);

        foreach ([
            'musicbrainz_artist_id', 'musicbrainz_album_artist_id', 'musicbrainz_release_id',
            'musicbrainz_release_group_id', 'musicbrainz_recording_id', 'musicbrainz_track_id',
            'musicbrainz_work_id', 'musicbrainz_disc_id', 'musicbrainz_original_artist_id',
            'musicbrainz_original_album_id', 'disc_subtitle',
        ] as $field) {
            self::assertContains($field, $allowed['music'], "music.{$field} must be filterable.");
        }

        // Tag dates are free-form strings. Typing them as timestamps would break range ops.
        $fields = MediaTableMetadata::filterFields();
        self::assertSame('text', $fields['music.recorded_date']['type'] ?? '');
        self::assertSame('text', $fields['music.original_released_date']['type'] ?? '');
    }

    /**
     * The canonical artist merges three source claims, so each source must be queryable
     * on its own. Plex's was stored (mediaserver_titles.artist_title) but never exposed.
     */
    public function testEveryArtistSourceClaimIsQueryable(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();

        self::assertContains('artist', $allowed['title'], 'canonical merged artist');
        self::assertContains('artist_title', $allowed['mediamanager_title'], 'Lidarr claim');
        self::assertContains('artist_title', $allowed['plex_title'], 'Plex claim');
        self::assertContains('album_performer', $allowed['music'], 'tag claim');
    }

    // Sort keys

    /**
     * normalizeSortKey() accepts two vocabularies. A real sort_key and a column key
     * that maps onto one. And answers from a memoized index rather than by scanning
     * all ~400 columns twice. These pin the behavior that index has to reproduce.
     *
     * The fallback is not cosmetic: an unrecognized sort resolves to 'file.file_path',
     * which in folder view forces an index that cannot seek a directory, so the
     * difference between a match and a miss is milliseconds vs. hundreds of them (see
     * the note on normalizeSortKey itself).
     */
    public function testNormalizeSortKeyAcceptsARealSortKeyUnchanged(): void
    {
        self::assertSame('filename', MediaTableMetadata::normalizeSortKey('filename'));
        self::assertSame('size', MediaTableMetadata::normalizeSortKey('size'));
        self::assertSame('filename', MediaTableMetadata::normalizeSortKey('  FileName  '), 'trimmed and lowercased');
    }

    public function testNormalizeSortKeyTranslatesAColumnKeyToItsSortKey(): void
    {
        $columns = MediaTableMetadata::columns();
        $sortKey = Cast::toString($columns['file.file_size']['sort_key'] ?? '');

        self::assertNotSame('', $sortKey, 'fixture assumption: file.file_size is sortable');
        self::assertSame($sortKey, MediaTableMetadata::normalizeSortKey('file.file_size'));
    }

    public function testNormalizeSortKeyPrefersASortKeyOverAColumnKeyOfTheSameName(): void
    {
        // Several catalog entries declare their own key as their sort_key (the file.*
        // family), so the two vocabularies overlap. Whichever wins, the answer must be
        // the sort_key. Feeding a column key back into ORDER BY would not resolve.
        $columns = MediaTableMetadata::columns();
        $overlapping = [];
        foreach ($columns as $key => $column) {
            if (Cast::toString($column['sort_key'] ?? '') === $key) {
                $overlapping[] = $key;
            }
        }

        self::assertNotEmpty($overlapping, 'fixture assumption: at least one key is its own sort_key');
        foreach ($overlapping as $key) {
            self::assertSame($key, MediaTableMetadata::normalizeSortKey($key));
        }
    }

    public function testNormalizeSortKeyFallsBackForEmptyAndUnknownInput(): void
    {
        self::assertSame('file.file_path', MediaTableMetadata::normalizeSortKey(''));
        self::assertSame('file.file_path', MediaTableMetadata::normalizeSortKey('   '));
        self::assertSame('file.file_path', MediaTableMetadata::normalizeSortKey('not.a.column'));
    }

    public function testNormalizeSortKeyKeepsTheLegacyCreatedAtShorthand(): void
    {
        self::assertSame('created_at', MediaTableMetadata::normalizeSortKey('created_at'));
    }

    /**
     * Every sortable column must round-trip: the catalog is what populates the sort
     * menu, so a column whose sort_key the normalizer rejects would silently sort the
     * table by file path instead.
     */
    public function testEverySortableColumnResolvesToItsOwnSortKey(): void
    {
        $unresolvable = [];
        foreach (MediaTableMetadata::columns() as $key => $column) {
            $sortKey = Cast::toString($column['sort_key'] ?? '');
            if ($sortKey === '') {
                continue;
            }
            if (MediaTableMetadata::normalizeSortKey($key) !== $sortKey) {
                $unresolvable[] = $key;
            }
        }

        self::assertSame([], $unresolvable, 'these sortable columns do not resolve to their own sort_key');
    }

    /** A header names what the value is, in the words the detail panel and the settings use. */
    public function testRatingsAndDatesOfAMediaServerHaveReadableLabels(): void
    {
        $expected = [
            'rating_rt_critic'        => 'Rotten Tomatoes Critics',
            'rating_rt_audience'      => 'Rotten Tomatoes Audience',
            'originally_available_at' => 'Originally Available',
        ];
        $checked = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            [$source, $field] = explode('.', (string) $key, 2);
            if (isset($expected[$field])) {
                self::assertSame($expected[$field], $meta['label'] ?? null, (string) $key);
                $checked[] = $source;
            }
        }

        foreach (['title', 'mediamanager_title', 'plex_title', 'jellyfin_title', 'emby_title', 'plex_entry'] as $source) {
            self::assertContains($source, $checked);
        }
    }
}
