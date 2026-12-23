<?php

declare(strict_types=1);

namespace Tests\Support\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;
use Tests\Support\ThrowingOperation;

/**
 * A metadata provider that answers from arrays and records every request it was asked, so a
 * test reads how many calls a pass made.
 */
final class FakeMetadataProviderTitles implements MetadataProviderTitles
{
    public const string TYPE = 'themoviedb';

    /** @var array<string, MetadataProviderTitle> keyed `kind:id` */
    public array $titles = [];

    /** @var array<string, MetadataProviderTitle> keyed `kind:id:language`, an answer in that language alone */
    public array $inLanguage = [];

    /** @var array<string, string> keyed `kind:scheme:id`, the provider id each converts to */
    public array $conversions = [];

    /** @var array<string, list<string>|null> keyed `kind:day`, null for a day too large to list */
    public array $changes = [];

    /** @var array<string, MetadataProviderFailure> keyed `kind:day`, a failure the feed read answers */
    public array $changeFailures = [];

    /** @var array<string, int> keyed `kind:day`, the pages a feed read answers, one when unset */
    public array $changePages = [];

    /** @var array<string, MetadataProviderFailure> keyed `kind:id`, a failure the fetch answers */
    public array $failures = [];

    /** @var array<string, MetadataProviderFailure> keyed `kind:scheme:id`, a failure a conversion answers */
    public array $conversionFailures = [];

    /**
     * @var array<string, list<int>> keyed `kind:id`, the statuses the provider answered before
     *      the final answer, such as the 429s a retry outlasted
     */
    public array $statuses = [];

    /** @var list<string> each fetched `kind:id` */
    public array $fetched = [];

    /**
     * A real title service that answers every fetch instead of the arrays, such as TMDB's own
     * adapter replaying recorded answers, so a test sees what a pass does with the failures a
     * provider really answers. The fetches are still recorded in `$fetched`.
     */
    public ?MetadataProviderTitles $answering = null;

    /** A `kind:id` whose fetch stops the process, as a restart or a kill would. */
    public ?string $dieOn = null;

    /** The number of fetches after which the next one stops the process, whichever title it is. */
    public ?int $dieAfter = null;

    /** @var list<string> each fetched `kind:id` whose request asked for credits */
    public array $creditRequests = [];

    /** @var list<string> each fetched `kind:id` whose request asked for the lengths of its episodes */
    public array $episodeLengthRequests = [];

    /** @var list<string> each converted `kind:scheme:id` */
    public array $converted = [];

    /** @var array<string, string> Ids by `kind:address`. */
    public array $addresses = [];

    /** @var array<string, list<MetadataProviderCandidate>> keyed `kind|name|year`, a blank year for none */
    public array $searchAnswers = [];

    /** @var array<string, MetadataProviderFailure> keyed `kind|name|year`, a failure the search answers */
    public array $searchFailures = [];

    /** @var list<string> each searched `kind|name|year` */
    public array $searched = [];

    /** @var list<string> each feed read `kind:day` */
    public array $feedReads = [];

    /**
     * @var array<string, bool|MetadataProviderFailure> the answer a title's own change list gives,
     *      keyed `kind:id:first..last` for one window or `kind:id` for every window, false when unset
     */
    public array $dayChanges = [];

    /** Whether the provider keeps a change list per title, as TMDB does and TheTVDB does not. */
    public bool $keepsTitleChanges = true;

    /**
     * @var array<string, int|null> by kind, the most days one ask of a title's change list covers, or
     *      null for a kind whose titles are fetched again with no ask, as TMDB's movies are
     */
    public array $askWindowDays = ['movie' => null, 'series' => 14];

    /** @var list<string> each title asked about days, `kind:id:first..last` */
    public array $dayChecks = [];

    public ?MetadataProviderLocale $locale = null;

    /** The provider's own id scheme, TMDB unless a test stands in for TheTVDB. */
    public ExternalIdScheme $scheme = ExternalIdScheme::Tmdb;

    public function types(): array
    {
        return [self::TYPE];
    }

    /** @var list<MatchQueryForm> */
    public array $retries = [];

    public function searchRetries(): array
    {
        return $this->retries;
    }

    public function idScheme(): ExternalIdScheme
    {
        return $this->scheme;
    }

    public function titles(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        if ($this->answering !== null) {
            foreach ($requests as $request) {
                $this->fetched[] = $request['kind']->value . ':' . $request['id'];
            }

            return $this->answering->titles($connection, $requests, $pass);
        }
        $out = [];
        foreach ($requests as $index => $request) {
            if ($pass->isOver()) {
                $out[$index] = self::failure(MetadataProviderFailure::PassEnded);
                continue;
            }
            $key = $request['kind']->value . ':' . $request['id'];
            if ($key === $this->dieOn || ($this->dieAfter !== null && count($this->fetched) >= $this->dieAfter)) {
                (new ThrowingOperation())();
            }
            $this->fetched[] = $key;
            $this->locale = $request['locale'];
            if ($request['credits'] ?? false) {
                $this->creditRequests[] = $key;
            }
            if ($request['episodeLengths'] ?? false) {
                $this->episodeLengthRequests[] = $key;
            }
            $failure = $this->failures[$key] ?? null;
            $title = $this->inLanguage[$key . ':' . $request['locale']->language] ?? $this->titles[$key] ?? null;
            self::recordOnPass($pass, $this->statuses[$key] ?? [], $failure ?? ($title === null ? MetadataProviderFailure::NotFound : null));
            $out[$index] = $failure === null && $title !== null
                ? Result::successWithObject($title, '', LogLevel::Debug)
                : self::failure($failure ?? MetadataProviderFailure::NotFound);
        }

        return $out;
    }

    public function convert(Connection $connection, MediaKind $kind, ExternalIdScheme $scheme, string $externalId, MetadataProviderPass $pass): Result
    {
        $key = $kind->value . ':' . $scheme->value . ':' . $externalId;
        $this->converted[] = $key;
        $pass->recordAnswer(200);
        if (isset($this->conversionFailures[$key])) {
            return self::failure($this->conversionFailures[$key]);
        }

        return Result::successWithString($this->conversions[$key] ?? '', '', LogLevel::Debug);
    }

    public function addressId(Connection $connection, MediaKind $kind, string $address, MetadataProviderPass $pass): Result
    {
        return Result::successWithString($this->addresses[$kind->value . ':' . trim($address)] ?? '', '', LogLevel::Debug);
    }

    public function searches(Connection $connection, array $requests, MetadataProviderLocale $locale, MetadataProviderPass $pass): array
    {
        $out = [];
        foreach ($requests as $index => $request) {
            $key = self::searchKey($request['kind'], $request['name'], $request['year']);
            $this->searched[] = $key;
            $out[$index] = isset($this->searchFailures[$key])
                ? self::failure($this->searchFailures[$key])
                : Result::successWithArray($this->searchAnswers[$key] ?? [], '', LogLevel::Debug);
        }

        return $out;
    }

    /** The key {@see $searchAnswers} and {@see $searched} use for one search. */
    public static function searchKey(MediaKind $kind, string $name, ?int $year): string
    {
        return $kind->value . '|' . $name . '|' . ($year ?? '');
    }

    public function changedIds(Connection $connection, MediaKind $kind, string $day, MetadataProviderPass $pass): Result
    {
        $key = $kind->value . ':' . $day;
        $this->feedReads[] = $key;
        $ids = array_key_exists($key, $this->changes) ? $this->changes[$key] : [];
        if (isset($this->changeFailures[$key])) {
            return self::failure($this->changeFailures[$key]);
        }
        for ($page = 0; $page < ($this->changePages[$key] ?? 1); $page++) {
            $pass->recordAnswer(200);
        }

        return $ids === null
            ? self::failure(MetadataProviderFailure::FeedDayUnlisted)
            : Result::successWithArray($ids, '', LogLevel::Debug);
    }

    public function titleChangeWindowDays(MediaKind $kind): ?int
    {
        return $this->keepsTitleChanges ? $this->askWindowDays[$kind->value] ?? null : null;
    }

    public function changedBetween(Connection $connection, MediaKind $kind, array $providerIds, string $firstDay, string $lastDay, MetadataProviderPass $pass): array
    {
        $out = [];
        foreach ($providerIds as $index => $id) {
            if ($pass->isOver()) {
                $out[$index] = self::failure(MetadataProviderFailure::PassEnded);
                continue;
            }
            $key = $kind->value . ':' . $id . ':' . $firstDay . '..' . $lastDay;
            $this->dayChecks[] = $key;
            // A span past the kind's window is refused, as TMDB answers 422 for 15 days.
            $span = intdiv((int) strtotime($lastDay . ' UTC') - (int) strtotime($firstDay . ' UTC'), 86400) + 1;
            $answer = $span > ($this->askWindowDays[$kind->value] ?? 0)
                ? MetadataProviderFailure::BadAnswer
                : $this->dayChanges[$key] ?? $this->dayChanges[$kind->value . ':' . $id] ?? false;
            self::recordOnPass($pass, [], $answer instanceof MetadataProviderFailure ? $answer : null);
            $out[$index] = $answer instanceof MetadataProviderFailure
                ? self::failure($answer)
                : Result::successWithBool($answer, '', LogLevel::Debug);
        }

        return $out;
    }

    /**
     * A title with the given id, kind and fields, the rest left empty. `$links` adds the ids the
     * record links by scheme, beside its own TMDB id.
     *
     * @param array<value-of<ExternalIdScheme>, string> $links
     */
    public static function title(string $id, MediaKind $kind, string $name, string $language = 'en', ?int $year = 2026, array $links = [], ?string $original = null): MetadataProviderTitle
    {
        return new MetadataProviderTitle(
            $id,
            $kind,
            $name,
            $original ?? $name,
            $year,
            $language,
            externalIds: [ExternalIdScheme::Tmdb->value => $id, ...$links],
        );
    }

    /**
     * Records one request on the pass as an adapter does: each earlier status, then the final
     * answer that `$failure` means, or a 200 when it is null.
     *
     * @param list<int> $earlier
     */
    private static function recordOnPass(MetadataProviderPass $pass, array $earlier, ?MetadataProviderFailure $failure): void
    {
        foreach ($earlier as $status) {
            $pass->recordAnswer($status);
        }
        match ($failure) {
            null                                 => $pass->recordAnswer(200),
            MetadataProviderFailure::Unreachable => $pass->recordNetworkFailure(),
            MetadataProviderFailure::RateLimited => self::rateLimited($pass),
            MetadataProviderFailure::KeyRefused  => self::keyRefused($pass),
            MetadataProviderFailure::NotFound    => $pass->recordAnswer(404),
            default                              => $pass->recordAnswer(500),
        };
    }

    private static function rateLimited(MetadataProviderPass $pass): void
    {
        $pass->recordAnswer(429);
        $pass->recordRateLimited();
    }

    private static function keyRefused(MetadataProviderPass $pass): void
    {
        $pass->recordAnswer(401);
        $pass->recordKeyRefused();
    }

    /** @return Result<never> */
    private static function failure(MetadataProviderFailure $reason): Result
    {
        return Result::invalidArgumentFailure('The fake provider answered ' . $reason->name . '.', LogLevel::Debug, $reason)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
