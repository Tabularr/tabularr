<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;

/**
 * The `Fields=` incident: asking Jellyfin or Emby for a field is not being given it.
 *
 * The incident
 *
 * `/Items` takes a `Fields=` list, answers HTTP 200, and quietly omits some of what was
 * asked for. There is no error and no marker. The key is simply not on the item. Every
 * consequence looks like a bug somewhere else: a column that stays null forever, a mapper
 * that seems to have stopped reading, a "the server does not have that data" conclusion
 * that is wrong. And which fields are dropped depends on the product, the grain
 * and, for two of them, whether a user context was supplied. So no single sentence
 * describes it and no reasonable person guesses it right.
 *
 * What this file does
 *
 * Every recording keeps the request's own `Fields=` list beside the response. For each one
 * the test computes *requested minus delivered* and compares it against the set measured
 * when the fixture was recorded. That makes the omissions an explicit, reviewable table
 * instead of folklore, and it cuts both ways:
 *
 * - a field that STOPS being delivered fails here, instead of turning one column null;
 * - a field that STARTS being delivered fails here too, which is the signal to go and
 * read it, since something the app wanted has just become available.
 *
 * A field counts as delivered when any sampled item on that page carries it: these are
 * per-item optional keys, and a movie with no critic score legitimately has no
 * `CriticRating` while the next one does.
 *
 * Do not "fix" a failure here by trimming the requested list. The request is what the
 * client asks for and the response is what a server chose to give; this file records the
 * gap between them at a known version. It is evidence, not configuration.
 */
final class JellyfinRequestedFieldsContractTest extends TestCase
{
    /**
     * Requested-but-not-delivered, measured 2026-09-01 against Jellyfin 12.0.0 and
     * Emby 4.9.5.0.
     *
     * Reading the table:
     *
     * - `ChildCount` / `RecursiveItemCount` are absent on movies on both servers, and
     * present on albums. A movie has no children, so this is the servers being right.
     * - `TagItems` is absent on Jellyfin and `Tags` is absent on Emby: the two products
     * carry free text under different keys, which is why the mapper merges both.
     * - `MediaSources` is absent on albums on both, so an album's file link comes from
     * the item-level `Path`, and Emby omits that too, which is the case the mapper's
     * fallback cannot rescue.
     * - `CriticRating` and `Trickplay` are Jellyfin-only fields Emby simply does not have.
     *
     * @return list<array{string, string, list<string>}> product, case, absent fields
     */
    public static function requestedFieldOmissions(): array
    {
        return [
            ['jellyfin', 'items-movies-page-1', ['DateModified', 'TagItems', 'PresentationUniqueKey', 'ChildCount', 'RecursiveItemCount']],
            ['jellyfin', 'items-by-ids-movies', ['DateModified', 'TagItems', 'PresentationUniqueKey', 'ChildCount', 'RecursiveItemCount']],
            ['jellyfin', 'items-albums-page-1', ['MediaSources', 'DateModified', 'TagItems', 'PresentationUniqueKey']],
            ['jellyfin', 'items-by-ids-albums', ['MediaSources', 'DateModified', 'TagItems', 'PresentationUniqueKey']],
            ['emby', 'items-movies-page-1', ['CriticRating', 'Tags', 'Trickplay', 'ChildCount', 'RecursiveItemCount']],
            ['emby', 'items-by-ids-movies', ['CriticRating', 'Tags', 'Trickplay', 'ChildCount', 'RecursiveItemCount']],
            ['emby', 'items-albums-page-1', ['Path', 'MediaSources', 'Tags', 'Chapters']],
            ['emby', 'items-by-ids-albums-2', ['Path', 'MediaSources', 'Tags', 'Chapters', 'ChildCount', 'RecursiveItemCount']],
        ];
    }

    /**
     * @param list<string> $expectedAbsent
     */
    #[DataProvider('requestedFieldOmissions')]
    public function testTheServerDeliversEverythingItWasAskedForExceptTheseFields(
        string $product,
        string $case,
        array  $expectedAbsent,
    ): void {
        $fixture = self::fixture($product, $case);
        $requested = self::requestedFields($fixture);
        self::assertNotSame([], $requested, $case . ' recorded no Fields= list to compare against.');

        $delivered = self::deliveredKeys($fixture);
        self::assertNotSame([], $delivered, $case . ' recorded no items.');

        self::assertSame(
            $expectedAbsent,
            array_values(array_diff($requested, $delivered)),
            $product . ' changed what it answers a Fields= request with. A field that vanished '
            . 'turns a column null with no error; a field that appeared is now worth reading.',
        );
    }

    /**
     * The Emby `MusicAlbum` request that returns nothing under a user context is the
     * same incident one level up: not a field omitted, but every item.
     *
     * Recorded as a pair, the empty answer and the retry that works, so the difference is
     * a fixture, not a claim.
     */
    public function testEmbyAnswersAUserScopedAlbumFetchWithZeroItemsAndNoError(): void
    {
        $withUser = self::fixture('emby', 'items-by-ids-albums');
        $withoutUser = self::fixture('emby', 'items-by-ids-albums-2');

        self::assertSame(200, $withUser->status, 'HTTP 200 — nothing about the response says it failed.');
        self::assertTrue($withUser->hasQuery('UserId'));
        self::assertSame(0, Cast::toInt($withUser->bodyArray()['TotalRecordCount'] ?? -1));
        self::assertSame([], $withUser->bodyArray()['Items'] ?? null);

        self::assertFalse($withoutUser->hasQuery('UserId'), 'The retry drops exactly one parameter.');
        self::assertSame(
            $withUser->queryValue('Ids'),
            $withoutUser->queryValue('Ids'),
            'Same ids, same fields — the user context is the only difference.',
        );
        self::assertGreaterThan(0, Cast::toInt($withoutUser->bodyArray()['TotalRecordCount'] ?? 0));
    }

    /**
     * Jellyfin answers the same album request under a user context, so the retry is Emby's
     * problem alone and the client must not pay for it everywhere.
     */
    public function testJellyfinAnswersTheSameAlbumFetchUnderAUserContext(): void
    {
        $fixture = self::fixture('jellyfin', 'items-by-ids-albums');

        self::assertTrue($fixture->hasQuery('UserId'));
        self::assertGreaterThan(0, Cast::toInt($fixture->bodyArray()['TotalRecordCount'] ?? 0));
    }

    /**
     * What the omissions cost, made concrete on the album grain.
     *
     * `MediaSources` is absent from an album listing on both servers, so the mapper falls
     * back to the item-level `Path`. Jellyfin sends one and the album still links to its
     * folder; Emby omits that too, and the honest result is an empty list rather than an
     * invented entry.
     */
    public function testAnAlbumWithoutMediaSourcesFallsBackToItsItemPathWhereThereIsOne(): void
    {
        $jellyfinAlbum = self::firstItem(self::fixture('jellyfin', 'items-albums-page-1'));
        $embyAlbum = self::firstItem(self::fixture('emby', 'items-albums-page-1'));

        self::assertArrayNotHasKey('MediaSources', $jellyfinAlbum);
        self::assertArrayNotHasKey('MediaSources', $embyAlbum);

        $jellyfinSources = JellyfinFamilyItemMapper::mediaSources($jellyfinAlbum);
        self::assertCount(1, $jellyfinSources, 'The item-level Path is the fallback source.');
        self::assertStringStartsWith(ContractFixtureLibrary::MEDIA_ROOT, $jellyfinSources[0]['path']);
        self::assertSame(Cast::toString($jellyfinAlbum['Id'] ?? ''), $jellyfinSources[0]['id']);

        self::assertSame(
            [],
            JellyfinFamilyItemMapper::mediaSources($embyAlbum),
            'Emby sends neither MediaSources nor Path on an album; an invented source would be worse than none.',
        );
    }

    /**
     * `CriticRating` is requested on every video walk and Emby never answers it, so the
     * mapper has to yield null rather than a zero that would sit in the same column
     * Jellyfin fills with a real 0-10 value.
     */
    public function testACriticRatingEmbyNeverSendsMapsToNullRatherThanZero(): void
    {
        $embyMovie = self::firstItem(self::fixture('emby', 'items-movies-page-1'));

        self::assertArrayNotHasKey('CriticRating', $embyMovie);
        self::assertNull(JellyfinFamilyItemMapper::criticRating($embyMovie['CriticRating'] ?? null));
    }

    /**
     * And where Jellyfin does answer it, the 0-100 scale is divided down to the family's
     * canonical 0-10. The conversion that keeps one column from holding two units.
     */
    public function testJellyfinsHundredPointCriticRatingIsNormalizedToTheCanonicalScale(): void
    {
        $raw = null;
        $items = self::fixture('jellyfin', 'items-movies-page-1')->bodyArray()['Items'] ?? null;
        self::assertIsArray($items);
        foreach ($items as $item) {
            if (is_array($item) && isset($item['CriticRating'])) {
                $raw = $item['CriticRating'];
                break;
            }
        }

        // The recorder leads the page with movies that HAVE a critic rating, so this
        // normally asserts. A library where none of the sampled titles does skips naming
        // the property rather than failing on the user's data.
        if ($raw === null) {
            self::markTestSkipped('No recorded Jellyfin movie carries CriticRating; the 0-100 conversion cannot be shown.');
        }

        $normalized = JellyfinFamilyItemMapper::criticRating($raw);

        self::assertNotNull($normalized);
        self::assertSame(Cast::toFloat($raw) / 10.0, $normalized);
        self::assertLessThanOrEqual(10.0, $normalized);
    }

    // Fixture plumbing

    /**
     * @return list<string>
     */
    private static function requestedFields(ContractFixture $fixture): array
    {
        $fields = $fixture->queryValue('Fields');

        return $fields === '' ? [] : explode(',', $fields);
    }

    /**
     * Every key ANY sampled item carries. A field is optional per item. A movie with no
     * critic score has no `CriticRating` while the next one does. So "delivered" is a
     * property of the page, not of its first record.
     *
     * @return list<string>
     */
    private static function deliveredKeys(ContractFixture $fixture): array
    {
        $items = $fixture->bodyArray()['Items'] ?? null;
        if (!is_array($items)) {
            return [];
        }

        $keys = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach (array_keys($item) as $key) {
                $keys[Cast::toString($key)] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function firstItem(ContractFixture $fixture): array
    {
        $items = $fixture->bodyArray()['Items'] ?? null;
        self::assertIsArray($items);
        $first = $items[0] ?? null;
        self::assertIsArray($first, $fixture->case . ' holds no item.');

        return $first;
    }

    private static function fixture(string $product, string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $fixture, is_string($fixture) ? $fixture : '');

        return $fixture;
    }
}
