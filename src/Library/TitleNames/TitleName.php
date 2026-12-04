<?php

declare(strict_types=1);

namespace App\Library\TitleNames;

use App\Core\Utils\RowCast;

/**
 * One name a source gives a title besides its main title, as a `media_title_names` row holds it.
 */
final readonly class TitleName
{
    /**
     * @param string|null $language The language the source gives, such as `German` or TheTVDB's
     *                              code `deu`, or null where the source names none.
     * @param string|null $country The ISO 3166-1 alpha-2 codes of the countries TMDB uses the name
     *                             in, joined by commas, such as `AR,MX`, or null where the source
     *                             names none.
     * @param string|null $type What the name is in the source's words, such as TMDB's `working
     *                          title` or TheTVDB's `alias`, or null where the source says nothing.
     */
    public function __construct(
        public TitleNameKind $kind,
        public string $name,
        public ?string $language = null,
        public ?string $country = null,
        public ?string $type = null,
    ) {}

    /**
     * A `media_title_names` row. The table's CHECK holds `kind` to the enum's values.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            TitleNameKind::from(RowCast::string($row['kind'] ?? null)),
            RowCast::string($row['name'] ?? null),
            RowCast::nullableString($row['language'] ?? null),
            RowCast::nullableString($row['country'] ?? null),
            RowCast::nullableString($row['name_kind'] ?? null),
        );
    }

    /**
     * The names with blanks, case-insensitive repeats and the main title removed.
     *
     * The first spelling of a name wins, so a caller lists the kind it prefers first. A
     * source repeats names freely: Sonarr lists one alternate per scene mapping, and TVDB
     * gives Haruhi two identical Chinese translations and a Portuguese one that is the
     * English title.
     *
     * @param list<TitleName> $names
     * @return list<TitleName>
     */
    public static function distinct(array $names, ?string $mainTitle): array
    {
        $seen = [];
        $main = trim((string) $mainTitle);
        if ($main !== '') {
            $seen[mb_strtolower($main)] = true;
        }

        $distinct = [];
        foreach ($names as $name) {
            $text = trim($name->name);
            $key = mb_strtolower($text);
            if ($text === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $distinct[] = new self($name->kind, $text, self::blankIsNull($name->language), self::blankIsNull($name->country), self::blankIsNull($name->type));
        }

        return $distinct;
    }

    private static function blankIsNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
