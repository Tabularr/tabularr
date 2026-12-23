<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchDetail;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchLookup;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Support\UsualEpisodeLength;
use App\Web\Presenters\ReviewMatchDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One title searched and scored against two candidates of its name and year, one whose runtime
 * agrees with the files and one whose runtime is far off, and what Title Matching then shows for
 * each: the score and the Runtime row of its Details.
 */
final class RuntimeOfAMatchTest extends TestCase
{
    /** @return iterable<string, array{MediaKind, float|null, float|null, float|null, bool, list<string>, list<string>}> */
    public static function titles(): iterable
    {
        $minutes = static fn(int ...$each): ?float => UsualEpisodeLength::of(array_map(static fn(int $length): float => $length * 60.0, array_values($each)));

        yield 'a film' => [MediaKind::Movie, 7080.0, 7140.0, 3000.0, true, ['1h 58m', '1h 59m', '100%', 'same'], ['1h 58m', '50m', '0%', 'differs']];
        yield 'a series' => [MediaKind::Series, 1324.0, 1320.0, 2700.0, true, ['22m', '22m', '100%', 'same'], ['22m', '45m', '0%', 'differs']];
        yield 'an anime with episodes of two lengths' => [MediaKind::Series, $minutes(24, 24, 12, 12), $minutes(12, 24, 24, 12, 24, 12), $minutes(12, 12, 12, 24), true, ['24m', '24m', '100%', 'same'], ['24m', '12m', '0%', 'differs']];
        yield 'a title with no file read yet' => [MediaKind::Series, null, 1320.0, 2700.0, false, ['Unknown', '22m', 'Unknown', ''], ['Unknown', '45m', 'Unknown', '']];
        yield 'a candidate of no known runtime' => [MediaKind::Series, 1324.0, null, 2700.0, true, ['22m', 'Unknown', 'Unknown', ''], ['22m', '45m', '0%', 'differs']];
    }

    /**
     * @param list<string> $agreeing
     * @param list<string> $far
     */
    #[DataProvider('titles')]
    public function testTheCandidateWhoseRuntimeAgreesStandsFirstAndEachSaysItsRuntime(MediaKind $kind, ?float $onDisk, ?float $near, ?float $off, bool $decides, array $agreeing, array $far): void
    {
        $evidence = new MatchEvidence($kind === MediaKind::Series ? [1 => 6] : [], $onDisk, ['en']);
        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery($kind, 'The Amber Gate', 2005, $evidence)], $this->lookup($kind, $near, $off))[0];
        $byId = [];
        foreach ($verdict->candidates as $candidate) {
            $byId[$candidate->providerId] = $candidate;
        }
        self::assertSame(['far', 'near'], array_values(array_intersect(['far', 'near'], array_keys($byId))));

        $details = new ReviewMatchDetails('themoviedb', 'TMDB', $kind, $evidence, [], ['tmdb_id' => 'TMDB'], 'tmdb_id');
        self::assertSame($agreeing, self::runtimeRow($details, $byId['near']));
        self::assertSame($far, self::runtimeRow($details, $byId['far']));
        if ($decides) {
            self::assertSame('near', $verdict->top()?->providerId, 'The candidate far off is the first in the provider\'s answer, and the runtime sets it below.');
            self::assertGreaterThan($byId['far']->score, $byId['near']->score);
        } else {
            self::assertSame('far', $verdict->top()?->providerId, 'With no runtime known the provider\'s order stands.');
            self::assertLessThan(0.05, $byId['far']->score - $byId['near']->score, 'An unknown runtime counts neither for nor against a candidate.');
        }
    }

    /** @return list<string> */
    private static function runtimeRow(ReviewMatchDetails $details, MatchCandidate $candidate): array
    {
        $row = array_column($details->rows($candidate) ?? [], null, 'signal')['Runtime'] ?? null;
        self::assertIsArray($row);

        return [$row['title'], $row['candidate'], $row['match'], $row['state']];
    }

    /** The provider's answers: the candidate far off first, then the one that agrees, alike in all but the runtime. */
    private function lookup(MediaKind $kind, ?float $near, ?float $far): MatchLookup
    {
        return new class ($kind, ['far' => $far, 'near' => $near]) implements MatchLookup {
            /** @param array<string, float|null> $runtimes */
            public function __construct(private readonly MediaKind $kind, private readonly array $runtimes) {}

            public function retries(): array
            {
                return [];
            }

            public function search(array $requests): array
            {
                $found = array_map(fn(string $id): MetadataProviderCandidate => new MetadataProviderCandidate($id, $this->kind, 'The Amber Gate', 'The Amber Gate', 2005, 'en'), array_keys($this->runtimes));

                return array_map(static fn(array $request): array => $found, $requests);
            }

            public function details(array $requests): array
            {
                return array_map(fn(array $request): MatchDetail => new MatchDetail($request['id'], 'The Amber Gate', 'The Amber Gate', 2005, 'en', [], $this->runtimes[$request['id']] ?? null, $this->kind === MediaKind::Series ? [1 => 6] : []), $requests);
            }
        };
    }
}
