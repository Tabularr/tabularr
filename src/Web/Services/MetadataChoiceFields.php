<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Library\MetadataChoices\ResolvedMetadataChoices;
use App\MediaManager\MediaManagerTitleKinds;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Presenters\MetadataSourceName;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Repositories\MetadataChoiceTitle;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * The fields of the Metadata Choices dialog: what each offers, what it shows, and the line under it,
 * which names the default or says how many titles of a selection a change reaches.
 *
 * @phpstan-import-type ChoiceField from MetadataChoicesDialog
 */
final readonly class MetadataChoiceFields
{
    public const string YES = 'yes';
    public const string NO = 'no';

    public function __construct(
        private Config $config,
        private MetadataSourcePrecedence $precedence,
        private ProviderAvailability $availability,
        private ProviderLocaleCatalog $locales,
        private MetadataChoiceRequests $requests,
        private MetadataChoiceOrders $orders,
        private MetadataChoiceResolver $resolver,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The fields of the dialog. The Episode Order of one series is no field a person sets, because a
     * series' order is changed only on its card on Episode Matching: it shows the order Tabularr
     * numbers the series by as text, with the place of the card, which the dialog opens in place of a
     * list of orders. One series that a view of Episode Matching lists shows it although no provider
     * Tabularr can use offers an order of it, because the button depends on Episode Matching alone.
     * A selection of several titles keeps the field, which sets one order for all.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @param array<int, EpisodeOrderState> $orders
     * @param EpisodeMatchingPlace|null $place Where the card of the one series stands on Episode Matching, or null when it could not be read.
     * @return list<ChoiceField>
     */
    public function of(array $titles, array $current, array $orders, ?EpisodeMatchingPlace $place = null): array
    {
        $selection = count($titles) > 1;
        $parts = $this->parts($titles, $current, $orders);
        if (!$selection && $place?->listed() === true && !in_array(MetadataChoicePart::EpisodeOrder, $parts, true)) {
            array_splice($parts, 1, 0, [MetadataChoicePart::EpisodeOrder]);
        }
        $fields = [];
        foreach ($parts as $part) {
            $first = (int) array_key_first($titles);
            if (!$selection && $part === MetadataChoicePart::EpisodeOrder) {
                $fields[] = $this->orderShown($titles[$first], $orders[$first] ?? null, $current[$first] ?? new MetadataChoices(), $place);
                continue;
            }
            $options = [
                ...($selection ? [['value' => MetadataChoicesDialog::NO_CHANGE, 'label' => 'No Change']] : []),
                ['value' => MetadataChoicesDialog::NO_CHOICE, 'label' => 'Use Default'],
                ...($part === MetadataChoicePart::EpisodeOrder ? self::orderOptions() : $this->options($part, $titles, $current)),
            ];
            $value = $selection ? MetadataChoicesDialog::NO_CHANGE : self::value($part, $current[$first] ?? new MetadataChoices());
            $fields[] = [
                'part'        => $part->value,
                'label'       => $part->fieldLabel(),
                'description' => $selection ? '' : self::description($part, $titles[(int) array_key_first($titles)]->kind),
                'options'     => $options,
                'value'       => $value,
                'searchable'  => !in_array($part, [MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder, MetadataChoicePart::OriginalTitle], true),
                'segmented'   => !$selection && $part === MetadataChoicePart::OriginalTitle,
                'line'        => $this->line($part, $titles, $current, new MetadataChoicePatch([]), $orders),
            ];
        }

        return $fields;
    }

    /**
     * The line under a field.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @param array<int, EpisodeOrderState> $orders
     */
    public function line(MetadataChoicePart $part, array $titles, array $current, MetadataChoicePatch $patch, array $orders = []): string
    {
        if ($part === MetadataChoicePart::EpisodeOrder) {
            // One series shows its order as text, whose line is the one {@see orderShown()} draws once.
            return count($titles) === 1 ? '' : $this->ordersLine($titles, $current, $patch, $orders);
        }
        if (count($titles) === 1) {
            $title = $titles[(int) array_key_first($titles)];
            $chosen = $patch->applied($current[$title->id] ?? new MetadataChoices(), $title->kind);
            $default = $this->defaultOf($part, $title);

            return match (true) {
                self::value($part, $chosen) === MetadataChoicesDialog::NO_CHOICE => self::defaultInUse('The title', $default),
                $part === MetadataChoicePart::Language => 'The title, summary, tagline, ' . ($title->kind === MediaKind::Series ? 'genres, and episode titles' : 'and genres')
                    . ' come from a provider first. The other fields keep their order.',
                default => 'The default is ' . $default . '.',
            };
        }

        return $patch->sets($part) ? self::changesLine($part, $titles, $current, $patch) : $this->countsLine($part, $titles, $current);
    }

    /**
     * The line under a field left at Use Default, such as "The title uses the default, which
     * is No.", which names what follows the default so the line is a whole sentence. The default
     * is the name of an option of the field, set in semibold so a person sees it without reading
     * the sentence, and a default from the settings leaves out where it comes from, which the
     * dialog says once at its bottom. A field set to a value says "The default is …" instead.
     *
     * @param string $subject What follows the default, such as "The title" or "This path".
     * @param string $default The default's markup, as {@see installDefault()} builds it.
     */
    public static function defaultInUse(string $subject, string $default): string
    {
        return $subject . ' uses the default, which is ' . $default . '.';
    }

    /** The name of a chosen value. */
    public function valueName(MetadataChoicePart $part, string $value, ?MediaKind $kind): string
    {
        if ($part === MetadataChoicePart::FirstSource) {
            return MetadataSourceName::of($value, $kind);
        }
        if ($part === MetadataChoicePart::OriginalTitle) {
            return $value === self::YES ? 'Yes' : 'No';
        }
        $choice = $part === MetadataChoicePart::Language ? $this->locales->languageChoice($value) : $this->locales->countryChoice($value);
        $option = array_find($choice['options'], static fn(array $option): bool => $option['value'] === $choice['value']);

        return $option['label'] ?? $value;
    }

    /**
     * The sources that can come first for a title of the kind: the connected ones, highest first.
     *
     * @return list<string>
     */
    public function sources(?MediaKind $kind): array
    {
        $manager = $kind === null ? ConnectionRole::MediaManager->types() : MediaManagerTitleKinds::typesFor($kind);
        $sources = [];
        foreach ($this->precedence->resolve() as $source) {
            $usable = match (true) {
                $source->value === MetadataSource::MEDIAINFO => true,
                $source->value === MetadataSource::NFO       => $this->availability->has($source),
                $source->value === MetadataSource::SERVARR   => array_any($manager, fn(string $type): bool => $this->availability->usableConnections($type) !== []),
                default                                      => $this->availability->usableConnections($source->value) !== [],
            };
            if ($usable && MetadataChoicePatch::gives($source, $kind)) {
                $sources[] = $source->value;
            }
        }

        return $sources;
    }

    public static function value(MetadataChoicePart $part, MetadataChoices $choices): string
    {
        return match ($part) {
            MetadataChoicePart::FirstSource          => $choices->firstSource->value ?? '',
            MetadataChoicePart::Language             => $choices->providerLanguage ?? '',
            MetadataChoicePart::CertificationCountry => $choices->certificationCountry ?? '',
            MetadataChoicePart::OriginalTitle        => self::yesOrNo($choices->useOriginalTitle),
            default                                  => '',
        };
    }

    /** What a choice of Yes or No is posted as, and '' for the default. */
    public static function yesOrNo(?bool $choice): string
    {
        return $choice === null ? '' : ($choice ? self::YES : self::NO);
    }

    /**
     * The fields the titles have. The language and the country need a provider that serves the titles,
     * or a choice to take back. Any source may give an original title.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @param array<int, EpisodeOrderState> $orders
     * @return list<MetadataChoicePart>
     */
    public function parts(array $titles, array $current, array $orders): array
    {
        $order = $orders === [] ? [] : [MetadataChoicePart::EpisodeOrder];
        $provided = array_any($titles, static fn(MetadataChoiceTitle $title): bool => MetadataChoicePatch::isProvided($title->kind));
        $chosen = array_any($current, static fn(MetadataChoices $choices): bool => $choices->providerLanguage !== null || $choices->certificationCountry !== null);

        return match (true) {
            !$provided => [MetadataChoicePart::FirstSource],
            $chosen || $this->requests->services() !== [] => [MetadataChoicePart::FirstSource, ...$order, MetadataChoicePart::Language, MetadataChoicePart::CertificationCountry, MetadataChoicePart::OriginalTitle],
            default => [MetadataChoicePart::FirstSource, MetadataChoicePart::OriginalTitle],
        };
    }

    /**
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @return list<array{value: string, label: string, group?: string}>
     */
    private function options(MetadataChoicePart $part, array $titles, array $current): array
    {
        if ($part === MetadataChoicePart::OriginalTitle) {
            return self::yesAndNo();
        }
        $values = array_values(array_unique(array_filter(array_map(static fn(MetadataChoices $choices): string => self::value($part, $choices), $current))));
        if ($part !== MetadataChoicePart::FirstSource) {
            $options = $part === MetadataChoicePart::Language ? $this->locales->languageChoice('')['options'] : $this->locales->countryChoice('')['options'];
            foreach ($values as $value) {
                if (!in_array($value, array_column($options, 'value'), true)) {
                    array_unshift($options, ['value' => $value, 'label' => $value, 'group' => 'Current']);
                }
            }

            return $options;
        }
        $kinds = array_values(array_unique(array_map(static fn(MetadataChoiceTitle $title): string => $title->kind->value ?? '', $titles)));
        $kind = count($kinds) === 1 ? MediaKind::tryFrom($kinds[0]) : null;
        $offered = [];
        foreach ($kinds as $of) {
            $offered = [...$offered, ...$this->sources(MediaKind::tryFrom($of))];
        }
        $offered = array_values(array_unique([...array_intersect(MetadataSource::toValues($this->precedence->resolve()), $offered), ...$values]));

        return array_map(static fn(string $source): array => ['value' => $source, 'label' => MetadataSourceName::of($source, $kind)], $offered);
    }

    /** @return list<array{value: string, label: string}> */
    public static function yesAndNo(): array
    {
        return [['value' => self::YES, 'label' => 'Yes'], ['value' => self::NO, 'label' => 'No']];
    }

    private static function description(MetadataChoicePart $part, ?MediaKind $kind): string
    {
        return match ($part) {
            MetadataChoicePart::FirstSource => 'This source goes first for ' . match ($kind) {
                MediaKind::Series => 'the title, its seasons, and its episodes',
                MediaKind::Music  => 'the album and its tracks',
                default           => 'the title',
            } . '. The others fill what it leaves empty. The IDs never follow it.',
            MetadataChoicePart::EpisodeOrder         => 'The order the files are numbered in.',
            MetadataChoicePart::Language             => 'The providers answer in this language.',
            MetadataChoicePart::CertificationCountry => "The certification this country gives. Where it gives none, the next source's.",
            MetadataChoicePart::OriginalTitle        => 'The title uses the name it was released under in its own country, instead of the name in the chosen language.',
        };
    }

    private function resolvedFor(MetadataChoices $choices, string $titlePath): ResolvedMetadataChoices
    {
        return $this->resolver->resolved($choices->over($this->resolver->pathChoices($titlePath)));
    }

    /**
     * The orders any provider may have, which a selection's field offers.
     *
     * @return list<array{value: string, label: string}>
     */
    private static function orderOptions(): array
    {
        return array_map(static fn(EpisodeOrder $order): array => ['value' => $order->value, 'label' => $order->label()], [EpisodeOrder::Aired, EpisodeOrder::Dvd, EpisodeOrder::Absolute]);
    }

    /**
     * The Episode Order of one series: the order Tabularr numbers it by as text, the one a person
     * chose or else the one Tabularr chose itself, with where that came from in the words the tooltip
     * of Tabularr's icon on Episode Matching gives, and the place of the series' card there. Its
     * value is the chosen order, which the dialog does not post, and which Set in Tabularr on the
     * card reads to put the order back on Undo.
     *
     * @return ChoiceField
     */
    private function orderShown(MetadataChoiceTitle $title, ?EpisodeOrderState $state, MetadataChoices $choices, ?EpisodeMatchingPlace $place): array
    {
        $chosen = $state?->shown($this->orders->sources($this->resolvedFor($choices, $title->path)));

        return [
            'part'        => MetadataChoicePart::EpisodeOrder->value,
            'label'       => MetadataChoicePart::EpisodeOrder->fieldLabel(),
            'description' => self::description(MetadataChoicePart::EpisodeOrder, $title->kind),
            'options'     => [],
            'value'       => EpisodeOrderState::valueOf($chosen),
            'searchable'  => false,
            'segmented'   => false,
            'line'        => '',
            'shown'       => [
                ...$this->usedOrder($title, $state, $chosen, $choices),
                'url'     => $place->url ?? '',
                'tooltip' => $place->tooltip ?? '',
                'why'     => $place->why ?? '',
            ],
        ];
    }

    /**
     * The order Tabularr numbers one series by, named as the card on Episode Matching names it, such
     * as "TMDB Aired", with where it came from in `from`, such as "matches Sonarr", or '' for both
     * when Tabularr has no order of the series yet.
     *
     * @return array{name: string, from: string}
     */
    private function usedOrder(MetadataChoiceTitle $title, ?EpisodeOrderState $state, ?EpisodeOrderPick $chosen, MetadataChoices $choices): array
    {
        $sources = $this->orders->sources($this->resolvedFor($choices, $title->path));
        if ($chosen !== null) {
            return ['name' => MetadataSourceName::of($chosen->service, null) . ' ' . $chosen->order->name, 'from' => EpisodeOrderSource::User->tag()];
        }
        $automatic = $state === null ? null : $this->orders->automatic($title->id, $state, $sources)->log($this->resultHandler, __METHOD__);
        $order = $automatic?->isSuccess() === true ? $automatic->getValue() : null;
        if ($state === null || $order === null) {
            return ['name' => '', 'from' => ''];
        }
        $service = array_find($sources, static fn(string $source): bool => isset($state->offered[$source])) ?? '';
        $offered = MetadataProviderEpisodeOrder::select($state->offered[$service] ?? [], $order);
        $name = $offered->name ?? ($order->name !== '' ? $order->name : $order->order->label());

        return [
            'name' => ($service === '' ? '' : MetadataSourceName::of($service, null) . ' ') . $name,
            'from' => match ($order->source) {
                EpisodeOrderSource::User, EpisodeOrderSource::Default => '',
                default => $order->source->tag($order->providerOrderId !== '', MetadataSourceName::of(MetadataSource::SERVARR, $title->kind)),
            },
        ];
    }

    /**
     * The line of a selection's order field: what the series have, or how many a change reaches.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @param array<int, EpisodeOrderState> $orders
     */
    private function ordersLine(array $titles, array $current, MetadataChoicePatch $patch, array $orders): string
    {
        $series = array_filter($titles, static fn(MetadataChoiceTitle $title): bool => $title->kind === MediaKind::Series);
        $others = count($titles) - count($series);
        $without = $others === 0 ? '' : CountFormatter::withNoun($others, 'title has', 'titles have') . ' no episodes.';
        if (!$patch->sets(MetadataChoicePart::EpisodeOrder)) {
            $chosen = count(array_filter($orders, static fn(EpisodeOrderState $state): bool => $state->chosen !== []));
            $default = count($series) - $chosen;
            $said = [...($default > 0 ? [CountFormatter::withNoun($default, 'series uses', 'series use') . ' the default'] : []), ...($chosen > 0 ? [CountFormatter::format($chosen) . ($chosen === 1 ? ' has' : ' have') . ' an order'] : [])];

            return trim(ucfirst(ListWords::joined($said)) . '. ' . ucfirst($without));
        }
        $changes = 0;
        $same = 0;
        $lacking = 0;
        foreach ($series as $id => $title) {
            $state = $orders[$id] ?? null;
            $then = $patch->applied($current[$id] ?? new MetadataChoices(), $title->kind);
            $pick = $state?->pick($patch->episodeOrder ?? '', $this->orders->sources($this->resolvedFor($then, $title->path)));
            if ($patch->episodeOrder === null) {
                $state !== null && $state->chosen !== [] ? $changes++ : $same++;
            } elseif ($pick === null) {
                $lacking++;
            } else {
                $state !== null && $state->has($pick) ? $same++ : $changes++;
            }
        }
        $said = ['Changes ' . CountFormatter::withNoun($changes, 'series', 'series') . '.'];
        if ($same > 0) {
            $said[] = CountFormatter::format($same) . ($same === 1 ? ' already uses it.' : ' already use it.');
        }
        if ($lacking > 0) {
            $said[] = CountFormatter::format($lacking) . ($lacking === 1 ? ' has no such order and keeps its own.' : ' have no such order and keep their own.');
        }

        return implode(' ', [...$said, ...($without === '' ? [] : [ucfirst($without)])]);
    }

    /** The default of a field and where it comes from, as markup that follows "The default is". */
    private function defaultOf(MetadataChoicePart $part, MetadataChoiceTitle $title): string
    {
        $path = self::value($part, $this->resolver->pathChoices($title->path));
        if ($path !== '') {
            $name = $this->valueName($part, $path, $title->kind);

            return OptionName::html($name) . ', from the library path';
        }

        return $this->installDefault($part, $title->kind);
    }

    /**
     * The install's value of a field, as markup that follows "The default is". A first source says
     * it comes from Metadata Priority, which is also why the list of sources is in that order, and
     * every other value comes from Settings → Metadata, which the dialog says once at its bottom.
     */
    public function installDefault(MetadataChoicePart $part, ?MediaKind $kind): string
    {
        if ($part === MetadataChoicePart::FirstSource) {
            $first = $this->sources($kind)[0] ?? '';

            return $first === '' ? NameMark::fromStars('the order of *Metadata Priority*') : OptionName::html(MetadataSourceName::of($first, $kind)) . NameMark::fromStars(', from *Metadata Priority*');
        }
        if ($part === MetadataChoicePart::OriginalTitle) {
            return OptionName::html($this->valueName($part, $this->config->settingBool('metadata.use_original_title') ? self::YES : self::NO, $kind));
        }
        $setting = $part === MetadataChoicePart::Language ? 'metadata.provider_language' : 'metadata.certification_country';

        return OptionName::html($this->valueName($part, $this->config->settingString($setting), $kind));
    }

    /**
     * What the titles of a selection have now, such as "20 titles use the default and 4 use TheTVDB."
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     */
    private function countsLine(MetadataChoicePart $part, array $titles, array $current): string
    {
        $counts = [];
        foreach ($titles as $title) {
            $value = self::value($part, $current[$title->id] ?? new MetadataChoices());
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }
        arsort($counts);
        $default = $counts[''] ?? 0;
        unset($counts['']);
        $said = $default > 0 ? [CountFormatter::withNoun($default, 'title uses', 'titles use') . ' the default'] : [];
        $listed = array_slice($counts, 0, 3, true);
        foreach ($listed as $value => $count) {
            $said[] = ($said === [] ? CountFormatter::withNoun($count, 'title uses', 'titles use') : CountFormatter::format($count) . ($count === 1 ? ' uses ' : ' use '))
                . ($said === [] ? ' ' : '') . ViewEscape::escape($part === MetadataChoicePart::OriginalTitle ? ($value === self::YES ? 'the original title' : 'the usual title') : $this->valueName($part, (string) $value, null));
        }
        $rest = array_sum($counts) - array_sum($listed);
        if ($rest > 0) {
            $said[] = CountFormatter::format($rest) . ' use another';
        }

        return ListWords::joined($said) . '.';
    }

    /**
     * How many titles of a selection a change reaches.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     */
    private static function changesLine(MetadataChoicePart $part, array $titles, array $current, MetadataChoicePatch $patch): string
    {
        $changes = 0;
        $same = 0;
        $none = 0;
        foreach ($titles as $title) {
            $now = $current[$title->id] ?? new MetadataChoices();
            $then = self::value($part, $patch->applied($now, $title->kind));
            $takes = $part === MetadataChoicePart::FirstSource ? MetadataChoicePatch::gives($patch->firstSource, $title->kind) : MetadataChoicePatch::isProvided($title->kind);
            if (!$takes) {
                $none++;
            } elseif ($then === self::value($part, $now)) {
                $same++;
            } else {
                $changes++;
            }
        }
        $said = ['Changes ' . CountFormatter::withNoun($changes, 'title', 'titles') . '.'];
        if ($same > 0) {
            $said[] = CountFormatter::format($same) . ($same === 1 ? ' already has it.' : ' already have it.');
        }
        if ($none > 0) {
            $said[] = CountFormatter::format($none) . ($none === 1 ? ' cannot take it.' : ' cannot take it.');
        }

        return implode(' ', $said);
    }
}
