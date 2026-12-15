<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrder;
use App\Web\Config\AppDestination;
use App\Web\Http\Request;

/**
 * What a request shows of New Subtitles: the status, the toolbar's Show, Origin, Language, and
 * Alerts filters, the search, the order of the titles, and one page of the rows that match, as
 * large as the page's menu says.
 *
 * The keys are the ones `NewSubtitleFilter::fromInput()` reads, so the page hands the same
 * request to the store. The status and the kind of alert open at Waiting and All on every visit.
 * Show, Origin, Language, and Sort are remembered in the browser by `app/new-subtitles`, which
 * sends them with the first request of a plain visit. An unknown filter reads as All, and an
 * unknown order as Title.
 */
final readonly class NewSubtitlesQuery
{
    public const string SHOW_MOVIES = 'movies';
    public const string SHOW_SHOWS = 'shows';
    public const string ORIGIN_EXTERNAL = 'external';
    public const string ORIGIN_EMBEDDED = 'embedded';

    /** The address of one page of the content, which the toolbar and the pager fetch. */
    public const string PARTIAL_PATH = '/partials/new-subtitles';

    /** The address of the Alerts menu with its counts, which the list asks for once it is drawn. */
    public const string ALERTS_PATH = '/partials/new-subtitles/alerts';

    /** The most languages a request names, which is far more than any list holds. */
    private const int MAX_LANGUAGES = 64;

    /**
     * @param string $show `movies`, `shows`, or empty for both.
     * @param string $origin `external`, `embedded`, or empty for both.
     * @param list<string> $languages Two-letter codes, with `none` for a subtitle that names no language, or empty for every language.
     * @param string $alert A kind of alert as `NewSubtitleAlertKind` names it, or empty for every row.
     */
    private function __construct(
        public NewSubtitlesView $status,
        public string $show,
        public string $origin,
        public array $languages,
        public string $search,
        public int $page,
        public int $perPage,
        public string $alert = '',
        public NewSubtitleOrder $order = NewSubtitleOrder::Title,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $input = static fn(string $name): string => trim($request->getStringInput($name));
        $languages = $request->getInputParam('languages', []);

        return self::of(
            NewSubtitlesView::fromQuery($input('status')),
            $input('show'),
            $input('origin'),
            is_array($languages) ? array_values(array_map(static fn(mixed $code): string => is_string($code) ? $code : '', $languages)) : [is_string($languages) ? $languages : ''],
            $input('q'),
            $request->getIntInput('page', 1),
            $request->getIntInput('per_page', SettingsRegistry::NEW_SUBTITLES_PAGE_SIZE),
            $input('alert'),
            NewSubtitleOrder::fromInput($input('sort')),
        );
    }

    /**
     * A size the page's menu does not offer reads as the usual one, so an address cannot ask for a
     * page of every subtitle at once.
     *
     * @param list<string> $languages
     */
    public static function of(NewSubtitlesView $status = NewSubtitlesView::Waiting, string $show = '', string $origin = '', array $languages = [], string $search = '', int $page = 1, int $perPage = SettingsRegistry::NEW_SUBTITLES_PAGE_SIZE, string $alert = '', NewSubtitleOrder $order = NewSubtitleOrder::Title): self
    {
        $codes = [];
        foreach ($languages as $code) {
            $code = strtolower(trim($code));
            if (preg_match('/^(?:[a-z]{2,3}|none)$/', $code) === 1 && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return new self(
            $status,
            in_array($show, [self::SHOW_MOVIES, self::SHOW_SHOWS], true) ? $show : '',
            in_array($origin, [self::ORIGIN_EXTERNAL, self::ORIGIN_EMBEDDED], true) ? $origin : '',
            array_slice($codes, 0, self::MAX_LANGUAGES),
            mb_substr($search, 0, 200),
            max(1, $page),
            in_array($perPage, SettingsRegistry::NEW_SUBTITLES_PAGE_SIZES, true) ? $perPage : SettingsRegistry::NEW_SUBTITLES_PAGE_SIZE,
            NewSubtitleAlertKind::tryFrom(strtolower(trim($alert)))->value ?? '',
            $order,
        );
    }

    public function withPage(int $page): self
    {
        return new self($this->status, $this->show, $this->origin, $this->languages, $this->search, max(1, $page), $this->perPage, $this->alert, $this->order);
    }

    public function withStatus(NewSubtitlesView $status): self
    {
        return new self($status, $this->show, $this->origin, $this->languages, $this->search, 1, $this->perPage, $this->alert, $this->order);
    }

    /** Whether the rows shown can be selected, which they cannot on Ignored and Checked alone. */
    public function isSelectable(): bool
    {
        return in_array($this->status, [NewSubtitlesView::Waiting, NewSubtitlesView::All], true);
    }

    /** Whether any filter or the search narrows the rows of the status. */
    public function isFiltered(): bool
    {
        return $this->show !== '' || $this->origin !== '' || $this->languages !== [] || $this->search !== '' || $this->alert !== '';
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * The fields of this view as a form posts them, which the pager and a selection named by
     * the filters send.
     *
     * @return array<string, string|list<string>>
     */
    public function fields(): array
    {
        return array_filter([
            'status' => $this->status->value,
            'show' => $this->show,
            'origin' => $this->origin,
            'languages' => $this->languages,
            'alert' => $this->alert,
            'q' => $this->search,
        ], static fn(string|array $value): bool => $value !== '' && $value !== []);
    }

    /**
     * The address of this view and page, of the whole page or of its content. The status is
     * left out when it is Waiting, so a plain visit opens at Waiting, the order when it is Title,
     * and the page size when it is the usual one.
     */
    public function url(bool $partial = false): string
    {
        $fields = $this->fields();
        if ($this->status === NewSubtitlesView::Waiting) {
            unset($fields['status']);
        }
        if ($this->order !== NewSubtitleOrder::Title) {
            $fields['sort'] = $this->order->value;
        }
        if ($this->page > 1) {
            $fields['page'] = (string) $this->page;
        }
        if ($this->perPage !== SettingsRegistry::NEW_SUBTITLES_PAGE_SIZE) {
            $fields['per_page'] = (string) $this->perPage;
        }
        $path = $partial ? self::PARTIAL_PATH : AppLink::url(AppDestination::NewSubtitles);

        return self::address($path, $fields);
    }

    /**
     * The address of the Alerts menu with its counts for this view's filters, which the page
     * does not change, so it holds no page number.
     */
    public function alertsUrl(): string
    {
        $fields = $this->fields();
        if ($this->status === NewSubtitlesView::Waiting) {
            unset($fields['status']);
        }

        return self::address(self::ALERTS_PATH, $fields);
    }

    /** @param array<string, string|list<string>> $fields */
    private static function address(string $path, array $fields): string
    {
        $pairs = [];
        foreach ($fields as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $pairs[] = (is_array($value) ? $name . '[]' : $name) . '=' . rawurlencode($one);
            }
        }

        // Each language is written as `languages[]`, as the filter form sends it, so the address
        // a person copies reads as the form's own.
        return $pairs === [] ? $path : $path . '?' . implode('&', $pairs);
    }
}
