<?php

declare(strict_types=1);

namespace App\Library\References;

use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\VisibleText;

/**
 * What a file says in place of a row id.
 *
 * A settings file holds the config key of a library or a connection, which is how it matches both.
 * A file that leaves the installation on its own holds the name alone. A row that is gone holds
 * neither, so nothing matches it. `isShared` marks a name two rows had where the file was written.
 */
final readonly class PortableReference
{
    /** The longest key or name an import reads. */
    private const int MAX_LENGTH = 500;

    public function __construct(
        public RowReference $kind,
        public string $key,
        public string $name,
        public string $type = '',
        public bool $isShared = false,
    ) {}

    /** @return array<string, string|bool> */
    public function toArray(): array
    {
        return array_filter([
            'key'    => $this->key,
            'name'   => $this->name,
            'type'   => $this->type,
            'shared' => $this->isShared,
        ], static fn(string|bool $part): bool => $part !== '' && $part !== false);
    }

    /** The reference an entry of a file holds. One that is not an entry matches nothing. */
    public static function fromFile(RowReference $kind, mixed $entry): self
    {
        $entry = is_array($entry) ? $entry : [];
        // The cut is cleaned again, because it can end at a space or a joiner that the next reading of the file would take.
        $text = static fn(string $part): string => VisibleText::clean(mb_substr(VisibleText::clean(Cast::toString($entry[$part] ?? '')), 0, self::MAX_LENGTH));

        return new self($kind, $text('key'), $text('name'), strtolower($text('type')), ($entry['shared'] ?? false) === true);
    }

    /** What a report calls it, such as `the library “Movies”`. */
    public function label(): string
    {
        if ($this->kind === RowReference::Record) {
            return 'a record';
        }
        $word = $this->name !== '' ? $this->name : $this->key;

        return $word === ''
            ? 'a ' . $this->kind->noun() . ' that was already gone where the file was written'
            : 'the ' . $this->kind->noun() . ' “' . $word . '”';
    }
}
