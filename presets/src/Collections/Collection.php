<?php

declare(strict_types=1);

namespace PresetSite\Collections;

use PresetSite\Catalog\GivenFile;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Slug;

/**
 * A named set of public presets, by an author or by the project, in the order its maker gave.
 */
final readonly class Collection
{
    public const string WAITING = 'waiting';
    public const string APPROVED = 'approved';
    public const string REFUSED = 'refused';

    /**
     * @param int|null     $author  The author's GitHub number, or null for the project's own.
     * @param string       $login   The author's login, or empty for the project's own and a former user's.
     * @param list<string>       $presets The ids of its presets, in order. Of a public collection, those still public.
     * @param array<string, int> $kinds   How many of its presets are of each kind, by the kind's value.
     */
    public function __construct(
        public string $id,
        public ?int $author,
        public string $login,
        public string $name,
        public string $description,
        public string $state,
        public string $madeAt,
        public string $decidedAt,
        public string $note,
        public array $presets,
        public array $kinds = [],
    ) {}

    /**
     * @param array<string, string|int|null> $row
     * @param list<string>                   $presets
     * @param array<string, int>             $kinds
     */
    public static function fromRow(array $row, array $presets, array $kinds = []): self
    {
        $text = static fn(string $key): string => (string) ($row[$key] ?? '');

        return new self(
            $text('id'),
            isset($row['author']) ? (int) $row['author'] : null,
            $text('login'),
            $text('name'),
            $text('description'),
            $text('state'),
            $text('made_at'),
            $text('decided_at'),
            $text('note'),
            $presets,
            $kinds,
        );
    }

    public function isProjects(): bool
    {
        return $this->author === null && $this->login === '';
    }

    /** Who made it, as a page names it: Tabularr for the project's own. */
    public function by(): string
    {
        return match (true) {
            $this->login !== ''  => $this->login,
            $this->author === null => GivenFile::OWN_AUTHOR,
            default              => GivenFile::FORMER,
        };
    }

    /** How many of each kind, such as "3 styles, 4 filters, and 1 column preset". */
    public function kindsText(): string
    {
        $parts = [];
        foreach (Kind::cases() as $kind) {
            $count = $this->kinds[$kind->value] ?? 0;
            if ($count > 0) {
                $noun    = match ($kind) {
                    Kind::Column => 'column preset',
                    Kind::TagSet => 'tag set',
                    default      => strtolower($kind->label()),
                };
                $parts[] = $count . ' ' . $noun . ($count === 1 ? '' : 's');
            }
        }
        $last = array_pop($parts);

        return $parts === [] ? (string) $last : implode(', ', $parts) . (count($parts) > 1 ? ', and ' : ' and ') . $last;
    }

    /** The address of its page on this host. */
    public function url(): string
    {
        return '/c/' . $this->id . '/' . Slug::of($this->name);
    }
}
