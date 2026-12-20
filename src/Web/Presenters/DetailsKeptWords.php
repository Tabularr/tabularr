<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Core\Utils\ListWords;
use App\MetadataProvider\Support\MetadataProviderDetailFields;

/**
 * The words that explain {@see DetailsKept::SETTING}, which the connection dialog and the
 * Connections step of Setup both show, so a person reads the same explanation in both places.
 *
 * Setup lists the two choices under the field and the dialog describes them in the open menu,
 * because Setup draws a segmented control and the dialog a dropdown. The lists Detailed adds sit in a
 * section that stays closed until a person opens it, because most people choose without them. The list is built
 * from the labels of the provider's Details columns, so it names what Detailed really stores.
 * docs/METADATA_PROVIDERS.md and the manual say how much room the lists take and which
 * connection a title is read from.
 */
final class DetailsKeptWords
{
    /** The title of the closed section that lists what Detailed adds. */
    public const string ADDS_TITLE = 'What Detailed Adds';

    /**
     * What choosing Detailed or Standard later for a connection that already holds titles does, which only
     * the connection dialog says, because Setup chooses before the first scan fetches anything. The
     * dialog gives no number of days, because the manual says how the fetch is spread over them.
     */
    public const string LATER = 'Choosing Detailed later fills in the details in the background, and choosing Standard again deletes them.';

    /** What each choice does for one provider type, such as TMDB, as the option lines of Setup's row. */
    public static function choicesHtml(string $type): string
    {
        $lines = [];
        foreach (DetailsKept::cases() as $choice) {
            $lines[$choice->label()] = lcfirst(self::description($choice, $type));
        }

        return OptionLines::html('', $lines);
    }

    /**
     * The choices of each provider type that offers the setting, each with what it does, as the
     * connection dialog's menu shows them.
     *
     * @return array<string, list<array{value: string, label: string, description: string}>>
     */
    public static function optionsByType(): array
    {
        $options = [];
        foreach (ConnectionTypeCatalog::detailsTypes() as $type) {
            $options[$type] = array_map(
                static fn(DetailsKept $choice): array => ['value' => $choice->value, 'label' => $choice->label(), 'description' => self::description($choice, $type)],
                DetailsKept::cases(),
            );
        }

        return $options;
    }

    private static function description(DetailsKept $choice, string $type): string
    {
        return match ($choice) {
            DetailsKept::Standard => 'Stores the same core fields as every connection, such as titles, dates, genres, ratings, and episodes.',
            DetailsKept::Detailed => 'Also stores the lists that ' . self::label($type) . ' gives beyond what most users need.',
        };
    }

    /** The lists Detailed adds for one provider type, as plain text for the caller to escape. */
    public static function addsSentence(string $type): string
    {
        return DetailsKept::Detailed->label() . ' also stores the lists that ' . self::label($type) . ' gives beyond what most users need: '
            . ListWords::joined(array_map(MetadataProviderDetailFields::label(...), MetadataProviderDetailFields::fieldsFor($type))) . '.';
    }

    /**
     * The closed section that holds {@see addsSentence()}, whose text takes `$descClass`, the class
     * of the description beside it, so the opened list reads like the rest of the setting's help.
     */
    public static function addsHtml(string $type, string $descClass): string
    {
        return '<details class="reference-disclosure"><summary>' . ViewEscape::escape(self::ADDS_TITLE) . '</summary>'
            . '<p class="' . ViewEscape::escape($descClass) . '">' . ViewEscape::escape(self::addsSentence($type)) . '</p></details>';
    }

    private static function label(string $type): string
    {
        return ConnectionTypes::find($type)->label ?? $type;
    }
}
