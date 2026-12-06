<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Core\Utils\ListWords;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\MetadataProvider\Models\EpisodeOrder;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Presenters\MetadataSourceName;
use App\Web\Presenters\OptionName;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * The Metadata fields of the path dialog: what each offers for the path's media type, what it shows,
 * and the line under it, which names the default.
 *
 * @phpstan-import-type ChoiceField from MetadataChoicesDialog
 */
final readonly class LibraryPathMetadataFields
{
    /** What a path's metadata summary says of a path that reads its NFO files. */
    public const string READS_NFO = 'Reads NFO files';

    /** The config.json key of each part, which is also the field the dialog posts. */
    public const array KEYS = [
        'first_source'          => 'metadata_source',
        'episode_order'         => 'episode_order',
        'language'              => 'provider_language',
        'certification_country' => 'certification_country',
        'original_title'        => 'use_original_title',
    ];

    /** The value a field of several paths shows when they do not share one, which keeps each path's own. */
    public const string DIFFERS = 'differs-by-path';

    public function __construct(
        private MetadataChoiceFields $fields,
        private MetadataChoiceRequests $requests,
        private MetadataSourcePrecedence $precedence,
        private ProviderLocaleCatalog $locales,
    ) {}

    /**
     * @param bool $several Whether the field is one of several selected paths, which its description says.
     * @return list<ChoiceField>
     */
    public function of(LibraryPath $path, bool $several = false): array
    {
        return array_map(fn(MetadataChoicePart $part): array => [
            'part'        => $part->value,
            'label'       => $part->fieldLabel(),
            'description' => self::description($part, $path->kind(), $several),
            'options'     => [['value' => MetadataChoicesDialog::NO_CHOICE, 'label' => 'Use Default'], ...$this->options($part, $path)],
            'value'       => self::value($part, $path),
            'searchable'  => !in_array($part, [MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder, MetadataChoicePart::OriginalTitle], true),
            'segmented'   => $part === MetadataChoicePart::OriginalTitle,
            'line'        => $this->line($part, $path),
        ], $this->parts($path));
    }

    /**
     * The fields a path of the media type has. Music has a first source alone, and an episode order is
     * for series. The order, the language, and the country need a provider, or a choice to take back.
     *
     * @return list<MetadataChoicePart>
     */
    public function parts(LibraryPath $path): array
    {
        $provided = $this->requests->services() !== [];

        return array_values(array_filter(
            self::partsOfKind($path->kind()),
            static fn(MetadataChoicePart $part): bool => $provided || in_array($part, [MetadataChoicePart::FirstSource, MetadataChoicePart::OriginalTitle], true) || self::value($part, $path) !== '',
        ));
    }

    /**
     * The fields a media type can have at all. A save of several paths gives each path only these.
     *
     * @return list<MetadataChoicePart>
     */
    public static function partsOfKind(?MediaKind $kind): array
    {
        return array_values(array_filter(MetadataChoicePart::cases(), static fn(MetadataChoicePart $part): bool => match ($part) {
            MetadataChoicePart::FirstSource   => true,
            MetadataChoicePart::EpisodeOrder  => $kind !== MediaKind::Music && $kind !== MediaKind::Movie,
            MetadataChoicePart::Language,
            MetadataChoicePart::CertificationCountry,
            MetadataChoicePart::OriginalTitle => $kind !== MediaKind::Music,
        }));
    }

    /**
     * The fields of several paths: those every path has, each offering the values every path offers. A
     * field whose paths hold different values shows {@see DIFFERS}, which keeps each path's own value.
     *
     * @param non-empty-list<LibraryPath> $paths
     * @return list<ChoiceField>
     */
    public function several(array $paths): array
    {
        /** @var list<array<string, ChoiceField>> $byPath */
        $byPath = array_map(fn(LibraryPath $path): array => array_column($this->of($path, true), null, 'part'), $paths);
        $fields = [];
        foreach ($byPath[0] as $part => $field) {
            $ofEach = array_column($byPath, $part);
            if (count($ofEach) !== count($paths)) {
                continue;
            }
            $offered = array_map(static fn(array $each): array => array_column($each['options'], 'value'), $ofEach);
            $common = count($offered) === 1 ? $offered[0] : array_intersect(...$offered);
            // A value may have a name for each media type, such as the media manager's, so it carries them all.
            $names = [];
            foreach ($ofEach as $each) {
                foreach ($each['options'] as $option) {
                    $names[$option['value']][$option['label']] = $option['label'];
                }
            }
            $field['options'] = array_values(array_map(
                static fn(array $option): array => ['label' => ListWords::joined(array_values($names[$option['value']] ?? [$option['label']]))] + $option,
                array_filter($field['options'], static fn(array $option): bool => in_array($option['value'], $common, true)),
            ));
            $values = array_values(array_unique(array_column($ofEach, 'value')));
            $lines = array_values(array_unique(array_column($ofEach, 'line')));
            if (count($values) > 1) {
                $field['value'] = self::DIFFERS;
                array_unshift($field['options'], ['value' => self::DIFFERS, 'label' => 'Differs by Path']);
                $field['line'] = 'Each selected path keeps its own ' . self::noun(MetadataChoicePart::from($part)) . ' until you choose one here.';
            } elseif (count($lines) > 1) {
                $field['line'] = 'Each media type of the selected paths has its own default.';
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /** A field's value as the line of a differing field names it. */
    private static function noun(MetadataChoicePart $part): string
    {
        return match ($part) {
            MetadataChoicePart::FirstSource          => 'first source',
            MetadataChoicePart::EpisodeOrder         => 'episode order',
            MetadataChoicePart::Language             => 'language',
            MetadataChoicePart::CertificationCountry => 'certification country',
            MetadataChoicePart::OriginalTitle        => 'choice of the original title',
        };
    }

    /** The line under a field: the default, whether it is in use or not. */
    public function line(MetadataChoicePart $part, LibraryPath $path): string
    {
        $default = $part === MetadataChoicePart::EpisodeOrder ? OptionName::html(EpisodeOrder::Aired->label()) : $this->fields->installDefault($part, $path->kind());

        return self::value($part, $path) === '' ? MetadataChoiceFields::defaultInUse('This path', $default) : 'The default is ' . $default . '.';
    }

    /**
     * Each field's line, by part.
     *
     * @return array<string, string>
     */
    public function lines(LibraryPath $path): array
    {
        $lines = [];
        foreach ($this->parts($path) as $part) {
            $lines[$part->value] = $this->line($part, $path);
        }

        return $lines;
    }

    /** What the path chose, as the dialog's row says it, such as "First Source: TMDB, and Reads NFO files". */
    public function summary(LibraryPath $path): string
    {
        $said = [];
        foreach ($this->parts($path) as $part) {
            $value = self::value($part, $path);
            if ($value === '' || ($part === MetadataChoicePart::FirstSource && LibraryPathChoices::of($path)->firstSource === null)) {
                continue;
            }
            $said[] = $part->fieldLabel() . ': ' . $this->valueName($part, $value, $path->kind());
        }
        if ($path->readsNfo()) {
            $said[] = self::READS_NFO;
        }

        return $said === [] ? 'Follows the defaults' : ListWords::joined($said);
    }

    /** The name of a chosen value. */
    public function valueName(MetadataChoicePart $part, string $value, ?MediaKind $kind): string
    {
        return $part === MetadataChoicePart::EpisodeOrder
            ? EpisodeOrder::tryFrom($value)?->label() ?? $value
            : $this->fields->valueName($part, $value, $kind);
    }

    public static function value(MetadataChoicePart $part, LibraryPath $path): string
    {
        return match ($part) {
            MetadataChoicePart::FirstSource          => $path->metadataSource,
            MetadataChoicePart::EpisodeOrder         => $path->episodeOrder,
            MetadataChoicePart::Language             => $path->providerLanguage,
            MetadataChoicePart::CertificationCountry => $path->certificationCountry,
            MetadataChoicePart::OriginalTitle        => MetadataChoiceFields::yesOrNo($path->useOriginalTitle),
        };
    }

    /** @return list<array{value: string, label: string, group?: string}> */
    private function options(MetadataChoicePart $part, LibraryPath $path): array
    {
        return match ($part) {
            MetadataChoicePart::FirstSource          => array_map(
                static fn(string $source): array => ['value' => $source, 'label' => MetadataSourceName::of($source, $path->kind())],
                $this->sources($path),
            ),
            MetadataChoicePart::EpisodeOrder         => array_map(
                static fn(EpisodeOrder $order): array => ['value' => $order->value, 'label' => $order->label()],
                array_values(array_filter(EpisodeOrder::cases(), static fn(EpisodeOrder $order): bool => $order->isLibraryChoice())),
            ),
            MetadataChoicePart::Language             => $this->locales->languageChoice($path->providerLanguage)['options'],
            MetadataChoicePart::CertificationCountry => $this->locales->countryChoice($path->certificationCountry)['options'],
            MetadataChoicePart::OriginalTitle        => MetadataChoiceFields::yesAndNo(),
        };
    }

    /**
     * The sources that can come first, highest first, with the chosen one where it is no longer connected.
     * A path of no media type holds titles of any.
     *
     * @return list<string>
     */
    private function sources(LibraryPath $path): array
    {
        $offered = [];
        foreach ($path->kind() === null ? MediaKind::cases() : [$path->kind()] as $kind) {
            $offered = [...$offered, ...$this->fields->sources($kind)];
        }

        return array_values(array_unique([
            ...array_intersect(MetadataSource::toValues($this->precedence->resolve()), $offered),
            ...($path->metadataSource === '' ? [] : [$path->metadataSource]),
        ]));
    }

    private static function description(MetadataChoicePart $part, ?MediaKind $kind, bool $several): string
    {
        return match ($part) {
            MetadataChoicePart::FirstSource          => 'This source goes first for ' . ($kind === MediaKind::Music ? 'albums' : 'titles') . ($several ? ' under the selected paths.' : ' under this path.') . ' The others fill what it leaves empty.',
            MetadataChoicePart::EpisodeOrder         => 'Applies where neither Sonarr nor a media server names an order.',
            MetadataChoicePart::Language             => 'The providers answer in this language.',
            MetadataChoicePart::CertificationCountry => 'The certification this country gives.',
            MetadataChoicePart::OriginalTitle        => 'Titles use the name they were released under in their own country, instead of the name in the chosen language.',
        };
    }
}
