<?php

declare(strict_types=1);

namespace Tests\Support\MetadataProvider;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\MetadataProviderEpisodes;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderSeason;

/**
 * A metadata provider's episode service that answers from arrays and records each order it was
 * asked for, keyed `id|order|orderId`.
 */
final class FakeMetadataProviderEpisodes implements MetadataProviderEpisodes
{
    /** @var array<string, list<MetadataProviderEpisode>> keyed `id|order|orderId` */
    public array $episodes = [];

    /** @var array<string, MetadataProviderFailure> keyed `id|order|orderId` */
    public array $failures = [];

    /** @var list<string> each request, `id|order|orderId` */
    public array $asked = [];

    /** @var list<string> the language each request was asked in */
    public array $languages = [];

    /** @var array<int, string> the plot each season answers, by number */
    public array $seasonPlots = [];

    /** @var array<int, float> The rating each season answers, by number. */
    public array $seasonRatings = [];

    /** The requests each list takes, as the pass counts them. */
    public int $answers = 0;

    /** @var list<int> how many lists each call asked for, in order */
    public array $batches = [];

    /** Runs at the start of each call, so a test can read what was saved before it. */
    public ?\Closure $beforeEachCall = null;

    public function types(): array
    {
        return [FakeMetadataProviderTitles::TYPE];
    }

    public function episodes(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $this->batches[] = count($requests);
        if ($this->beforeEachCall !== null) {
            ($this->beforeEachCall)();
        }
        $out = [];
        foreach ($requests as $index => $request) {
            $key = $request['id'] . '|' . $request['order']->order->value . '|' . $request['order']->id;
            $this->asked[] = $key;
            $this->languages[] = $request['locale']->language;
            for ($answer = 0; $answer < $this->answers; $answer++) {
                $pass->recordAnswer(200);
            }
            $failure = $this->failures[$key] ?? null;
            if ($failure !== null) {
                $out[$index] = Result::invalidArgumentFailure('The fake provider answered ' . $failure->name . '.', LogLevel::Debug, $failure)
                    ->withCategory(LogCategory::forClass(self::class));
                continue;
            }
            $episodes = $this->episodes[$key] ?? [];
            $seasons = [];
            foreach ($episodes as $episode) {
                $seasons[$episode->seasonNumber] = new MetadataProviderSeason($episode->seasonNumber, 'Season ' . $episode->seasonNumber, posterPath: '/season-' . $episode->seasonNumber . '.jpg', overview: $this->seasonPlots[$episode->seasonNumber] ?? '', rating: $this->seasonRatings[$episode->seasonNumber] ?? null);
            }
            ksort($seasons);
            $out[$index] = Result::successWithObject(new MetadataProviderEpisodeList($request['order'], array_values($seasons), $episodes), '', LogLevel::Debug);
        }

        return $out;
    }

    /** An episode with a name and a still, and a season with a poster. */
    public static function episode(int $season, int $number, string $name, ?int $absolute = null): MetadataProviderEpisode
    {
        return new MetadataProviderEpisode($season, $number, $absolute, (string) ($season * 1000 + $number), $name, '2026-01-0' . min(9, $number), 1800.0, '/still-' . $season . '-' . $number . '.jpg');
    }
}
