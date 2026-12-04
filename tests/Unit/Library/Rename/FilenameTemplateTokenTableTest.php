<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Config\Model\MediaKind;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\FilenameTemplateTokenTable;
use App\Library\Rename\TemplateContext;
use App\MetadataProvider\Details\LinkSite;
use PHPUnit\Framework\TestCase;

/**
 * The template builder's catalog against the engine's own token list.
 *
 * A builder row the engine does not know inserts a chip that stays literal in the
 * preview and in the worker alike, so every assertion here closes that gap: the row's
 * key is an `ENTRIES` key, its insert string names that key, and the shared parity
 * fixture the JS half reads carries the same key.
 */
final class FilenameTemplateTokenTableTest extends TestCase
{
    public function testEveryBuilderRowNamesAnEngineToken(): void
    {
        $known = FilenameTemplateTokenTable::byKey();
        $fixtureKeys = array_flip(self::fixtureKnownKeys());

        foreach (self::builderRows() as $row) {
            $insert = $row['insert'];
            self::assertArrayHasKey($row['key'], $known, $insert . ' is not an engine token.');
            self::assertArrayHasKey($row['key'], $fixtureKeys, $insert . ' is missing from the JS parity fixture.');
            self::assertSame(
                $row['key'],
                FilenameTemplateTokenTable::simplify(explode(':', $insert, 2)[0]),
                $insert . ' does not simplify to its own key.',
            );
        }
    }

    public function testEveryBuilderRowCarriesASample(): void
    {
        foreach (self::builderRows() as $row) {
            self::assertNotSame('', $row['sample'], $row['insert'] . ' has no sample.');
            self::assertNotSame('', $row['blank'], $row['insert'] . ' has no reason for a blank sample.');
        }
    }

    /** One scope per kind, Series first, each named by its kind and holding rows. */
    public function testEveryKindHasAScopeWithNonEmptyCategories(): void
    {
        $scopes = FilenameTemplateTokenTable::builderScopes();
        $order = [MediaKind::Series, MediaKind::Movie, MediaKind::Music];
        self::assertSame(array_map(static fn(MediaKind $kind): string => $kind->value, $order), array_keys($scopes));
        self::assertEqualsCanonicalizing(MediaKind::cases(), $order);

        foreach ($order as $kind) {
            $scopeKey = $kind->value;
            $scope = $scopes[$scopeKey];
            self::assertSame($kind->label(), $scope['label'], $scopeKey . ' is not labeled by its kind.');
            self::assertNotSame([], $scope['categories'], $scopeKey . ' has no categories.');
            foreach ($scope['categories'] as $category) {
                self::assertNotSame([], $category['rows'], $scopeKey . '/' . $category['key'] . ' is empty.');
                self::assertNotSame('', $category['label'], $scopeKey . '/' . $category['key'] . ' has no label.');
            }
        }
    }

    /**
     * A category key appears once per scope, because the builder's tab strip addresses
     * a category by that key and a second tab of the same key is unreachable.
     */
    public function testCategoryKeysAreUniqueWithinAScope(): void
    {
        foreach (FilenameTemplateTokenTable::builderScopes() as $scopeKey => $scope) {
            $keys = array_map(static fn(array $category): string => $category['key'], $scope['categories']);
            self::assertSame(array_unique($keys), $keys, $scopeKey . ' repeats a category key.');
        }
    }

    /**
     * Every row's own insert renders through the engine rather than staying literal,
     * which is what the builder's sample column and its rendered preview both depend on.
     */
    public function testEveryBuilderRowRendersFromACannedContext(): void
    {
        foreach (self::builderRows() as $row) {
            if ($row['unfillable']) {
                // Paired with a token that resolves, because a template whose every
                // token came back empty is a skip rather than a name.
                $empty = FilenameTemplateEngine::render(
                    '{Series Title}{' . $row['insert'] . '}',
                    TemplateContext::fromArray(['seriestitle' => 'X']),
                );
                self::assertFalse($empty->isSkip(), $row['insert'] . ' skipped.');
                self::assertSame('X', $empty->stem, $row['insert'] . ' should render empty, not stay literal.');
                continue;
            }
            $context = TemplateContext::fromArray(self::contextFor($row['key'], $row['insert']));
            $rendered = FilenameTemplateEngine::render('zz{' . $row['insert'] . '}zz', $context);
            self::assertFalse($rendered->isSkip(), $row['insert'] . ' skipped.');
            self::assertNotSame('zzzz', $rendered->stem, $row['insert'] . ' rendered empty from its own context key.');
            self::assertStringNotContainsString('{', (string) $rendered->stem, $row['insert'] . ' stayed literal.');
        }
    }

    /**
     * The tokens a row offers to wrap or truncate are the ones the engine implements
     * for it. An option the engine ignores writes syntax into a name.
     */
    public function testModifiersAreOnesTheEngineImplements(): void
    {
        $allowed = ['wrap', 'truncate', 'name', 'edition', 'imdb', 'tmdb', 'tvdb'];
        foreach (self::builderRows() as $row) {
            self::assertContains('wrap', $row['modifiers'], $row['insert'] . ' does not offer wrapping.');
            foreach ($row['modifiers'] as $modifier) {
                self::assertContains($modifier, $allowed, $row['insert'] . ' offers the unknown modifier ' . $modifier . '.');
            }
            if (in_array('edition', $row['modifiers'], true)) {
                self::assertSame('editiontags', $row['key'], 'The edition wrap belongs to Edition Tags alone.');
            }
            foreach (['imdb', 'tmdb', 'tvdb'] as $tag) {
                if (in_array($tag, $row['modifiers'], true)) {
                    self::assertSame($tag . 'id', $row['key'], 'The ' . $tag . ' wrap belongs to its own id alone.');
                }
            }
        }
    }

    public function testTruncationAndWrappingProduceATemplateTheEngineParses(): void
    {
        $context = TemplateContext::fromArray(['seriestitle' => 'A Very Long Series Title Indeed']);

        self::assertSame(
            '[A Very Long Series Title Indeed]',
            FilenameTemplateEngine::render('{[Series Title]}', $context)->stem,
        );
        self::assertSame(
            'A Very Long...',
            FilenameTemplateEngine::render('{Series Title:14}', $context)->stem,
        );
        // Radarr writes the braces into the name, so the wrap keeps them.
        self::assertSame(
            '{edition-IMAX}',
            FilenameTemplateEngine::render(
                '{edition-{Edition Tags}}',
                TemplateContext::fromArray(['editiontags' => 'IMAX']),
            )->stem,
        );
        self::assertSame(
            '{imdb-tt12345}',
            FilenameTemplateEngine::render(
                '{imdb-{ImdbId}}',
                TemplateContext::fromArray(['imdbid' => 'tt12345']),
            )->stem,
        );
    }

    /** A series file needs its season and episode, and no other scope requires a number. */
    public function testOnlyTheSeriesScopeRequiresNumbers(): void
    {
        self::assertSame(['season', 'episode'], FilenameTemplateTokenTable::requiredKeys(MediaKind::Series));
        self::assertSame([], FilenameTemplateTokenTable::requiredKeys(MediaKind::Movie));
        self::assertSame([], FilenameTemplateTokenTable::requiredKeys(MediaKind::Music));
        self::assertSame([], FilenameTemplateTokenTable::requiredKeys(null));
        foreach (MediaKind::cases() as $kind) {
            self::assertSame(
                FilenameTemplateTokenTable::requiredKeys($kind),
                FilenameTemplateTokenTable::builderScopes()[$kind->value]['required'],
            );
        }
    }

    /** Lidarr's disc and track numbers pad like Sonarr's season and episode. */
    public function testMediumAndTrackPadLikeSeasonAndEpisode(): void
    {
        $context = TemplateContext::fromArray(['medium' => 2, 'track' => 3, 'tracktitle' => 'Hapag'], MediaKind::Music);

        self::assertSame('02-03 Hapag', FilenameTemplateEngine::render('{medium:00}-{track:00} {Track Title}', $context)->stem);
        self::assertSame('2-3', FilenameTemplateEngine::render('{medium:0}-{track:0}', $context)->stem);
    }

    /**
     * The canned context one row needs to print something.
     *
     * @return array<string, bool|float|int|string|null>
     */
    private static function contextFor(string $key, string $insert): array
    {
        if ($key === 'customformat') {
            return ['customformat:' . substr($insert, strlen('Custom Format:')) => 'X'];
        }
        if (in_array($key, [...FilenameTemplateTokenTable::NUMBER_KEYS, 'seriesyear', 'releaseyear', 'tvdbid', 'tmdbid'], true)) {
            return [$key => 1];
        }
        if (str_contains($insert, '.')) {
            return [$insert => 'X'];
        }

        return [$key => 'X'];
    }

    /**
     * @return list<string>
     */
    private static function fixtureKnownKeys(): array
    {
        $path = dirname(__DIR__, 3) . '/Fixtures/filename-template-parity.json';
        $json = file_get_contents($path);
        self::assertIsString($json, 'Could not read the filename-template parity fixture.');
        /** @var array{known_keys: list<string>} $data */
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);

        return $data['known_keys'];
    }
    /**
     * @return list<array{insert: string, key: string, sample: string, required: bool, unfillable: bool, blank: string, modifiers: list<string>}>
     */
    private static function builderRows(): array
    {
        $rows = [];
        foreach (FilenameTemplateTokenTable::builderScopes() as $scope) {
            foreach ($scope['categories'] as $category) {
                foreach ($category['rows'] as $row) {
                    $rows[] = $row;
                }
            }
        }
        return $rows;
    }

    /**
     * A provider's Details hold web addresses in the link fields, the trailers, and the sources
     * a title is based on, and a web address skips the file as the homepage does.
     */
    public function testEveryDetailsFieldThatHoldsAWebAddressSkipsTheFile(): void
    {
        $fields = [...array_map(static fn(LinkSite $site): string => $site->value, LinkSite::cases()), 'trailers', 'based_on'];
        foreach (['themoviedb_details', 'thetvdb_details'] as $group) {
            foreach ($fields as $field) {
                $key = $group . '.' . $field;
                self::assertTrue(FilenameTemplateTokenTable::isBlockedField($key), $key);
                self::assertSame('This template includes a web address, which a file name cannot hold.', FilenameTemplateTokenTable::blockedSkipReason($key), $key);
            }
        }
    }
}
