<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\Cast;

/**
 * What the toolbar of the New Subtitles page chooses: the status, Show, Origin, the languages,
 * the kind of alert, and the search. The page reads it from the request's query with {@see fromInput()}, and a
 * value the filter does not know falls back to that key's default, so a hand-made link never
 * fails.
 */
final readonly class NewSubtitleFilter
{
    /** The value of `languages[]` that keeps the subtitles that name no language. */
    public const string NO_LANGUAGE = 'none';

    /** The longest search the filter keeps, which no title or file name needs more of. */
    public const int SEARCH_MAX_LENGTH = 200;

    /**
     * @param NewSubtitleStatus|null $status Null is All.
     * @param list<string> $languages Uppercase two-letter codes and {@see NO_LANGUAGE}, and
     *        an empty list keeps every language.
     * @param NewSubtitleAlertKind|null $alert The kind of alert a row shows, or null for every row.
     */
    public function __construct(
        public ?NewSubtitleStatus $status = NewSubtitleStatus::Waiting,
        public NewSubtitleShow $show = NewSubtitleShow::All,
        public NewSubtitleOrigin $origin = NewSubtitleOrigin::All,
        public array $languages = [],
        public string $search = '',
        public ?NewSubtitleAlertKind $alert = null,
    ) {}

    /** The page's first view: Waiting, with every other choice at All. */
    public static function default(): self
    {
        return new self();
    }

    /**
     * Reads `status`, `show`, `origin`, `languages[]`, `alert`, and `q`.
     *
     * @param array<array-key, mixed> $input
     */
    public static function fromInput(array $input): self
    {
        $status = strtolower(trim(Cast::toString($input['status'] ?? '')));
        $languages = [];
        foreach ((array) ($input['languages'] ?? []) as $raw) {
            $code = self::languageCode(Cast::toString($raw));
            if ($code !== null && !in_array($code, $languages, true)) {
                $languages[] = $code;
            }
        }

        return new self(
            status: $status === 'all' ? null : (NewSubtitleStatus::tryFrom($status) ?? NewSubtitleStatus::Waiting),
            show: NewSubtitleShow::tryFrom(strtolower(trim(Cast::toString($input['show'] ?? '')))) ?? NewSubtitleShow::All,
            origin: NewSubtitleOrigin::tryFrom(strtolower(trim(Cast::toString($input['origin'] ?? '')))) ?? NewSubtitleOrigin::All,
            languages: $languages,
            search: mb_substr(trim(Cast::toString($input['q'] ?? '')), 0, self::SEARCH_MAX_LENGTH),
            alert: NewSubtitleAlertKind::tryFrom(strtolower(trim(Cast::toString($input['alert'] ?? '')))),
        );
    }

    public function withStatus(?NewSubtitleStatus $status): self
    {
        return new self($status, $this->show, $this->origin, $this->languages, $this->search, $this->alert);
    }

    /** @param list<string> $languages */
    public function withLanguages(array $languages): self
    {
        return new self($this->status, $this->show, $this->origin, $languages, $this->search, $this->alert);
    }

    public function withAlert(?NewSubtitleAlertKind $alert): self
    {
        return new self($this->status, $this->show, $this->origin, $this->languages, $this->search, $alert);
    }

    /**
     * The filter as the query keys {@see fromInput()} reads, with each default left out.
     *
     * @return array<string, string|list<string>>
     */
    public function toQuery(): array
    {
        $query = [];
        if ($this->status !== NewSubtitleStatus::Waiting) {
            $query['status'] = $this->status->value ?? 'all';
        }
        if ($this->show !== NewSubtitleShow::All) {
            $query['show'] = $this->show->value;
        }
        if ($this->origin !== NewSubtitleOrigin::All) {
            $query['origin'] = $this->origin->value;
        }
        if ($this->languages !== []) {
            $query['languages'] = array_map(static fn(string $code): string => $code === self::NO_LANGUAGE ? $code : strtolower($code), $this->languages);
        }
        if ($this->alert !== null) {
            $query['alert'] = $this->alert->value;
        }
        if ($this->search !== '') {
            $query['q'] = $this->search;
        }

        return $query;
    }

    /** An uppercase two-letter code, {@see NO_LANGUAGE}, or null for anything else. */
    private static function languageCode(string $raw): ?string
    {
        $value = strtolower(trim($raw));
        if ($value === self::NO_LANGUAGE) {
            return self::NO_LANGUAGE;
        }

        return preg_match('/^[a-z]{2}$/', $value) === 1 ? strtoupper($value) : null;
    }
}
