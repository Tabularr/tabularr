<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/** What an artist's NFO file says, for one artist of an album. The texts are plain, and a view escapes them. */
final readonly class ArtistText
{
    /** @param list<string> $genres the genres, then the styles that are no genre too */
    public function __construct(
        public string $name,
        public string $biography,
        public array $genres,
        public string $born,
        public string $formed,
        public string $died,
        public string $disbanded,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $genres = [];
        foreach (['genres_json', 'styles_json'] as $column) {
            foreach (Cast::toUniqueTrimmedNonEmptyStringList(Json::decodeArrayOrEmpty(RowCast::string($row[$column] ?? null))) as $genre) {
                $genres[mb_strtolower($genre)] ??= $genre;
            }
        }

        return new self(
            RowCast::string($row['person_name'] ?? null),
            RowCast::string($row['biography'] ?? null),
            array_values($genres),
            self::date($row['born_on'] ?? null),
            self::date($row['formed_on'] ?? null),
            self::date($row['died_on'] ?? null),
            self::date($row['disbanded_on'] ?? null),
        );
    }

    /**
     * The dates as the file says them. One with a birth or a death is a person, who was never formed.
     *
     * @return list<string>
     */
    public function dates(): array
    {
        $person = $this->born !== '' || $this->died !== '';
        $dates = [];
        foreach (['Born' => $this->born, 'Formed' => $person ? '' : $this->formed, 'Died' => $this->died, 'Disbanded' => $this->disbanded] as $word => $date) {
            if ($date !== '') {
                $dates[] = $word . ' ' . $date;
            }
        }

        return $dates;
    }

    /** Whether the file says anything of the artist beside a name. */
    public function saysAnything(): bool
    {
        return $this->biography !== '' || $this->genres !== [] || $this->dates() !== [];
    }

    /** A date can carry a midnight time, which says nothing. */
    private static function date(mixed $value): string
    {
        $text = trim(RowCast::string($value));

        return preg_match('/^(\d{4}-\d{2}-\d{2})[T ]00:00/', $text, $match) === 1 ? $match[1] : $text;
    }
}
