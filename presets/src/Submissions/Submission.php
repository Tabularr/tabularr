<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Accounts\People;
use PresetSite\Catalog\Facts;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Slug;
use PresetSite\Reviews\Reason;

/**
 * One version of a preset a person sent, with what was decided about it.
 */
final readonly class Submission
{
    /** What is read of it, from `presets p`, `versions v`, and its author as `a`, who may be gone. */
    public const string COLUMNS = self::FIRST . 'a.login' . self::REST;

    /** The same, with the login public files and lists show, which is empty for a former user. */
    public const string PUBLIC_COLUMNS = self::FIRST . People::SHOWN_LOGIN . ' AS login' . self::REST;
    public const string TABLES = 'presets p JOIN versions v ON v.preset = p.id LEFT JOIN people a ON a.github_id = p.author';

    private const string FIRST = 'p.id, p.kind, p.author, p.public_number, p.hidden_at, ';
    private const string REST = ', v.number, v.state, v.name, v.category, v.description, v.words, v.license, v.made_with, v.json, v.json_hash, v.facts, v.sent_at, v.drawn_with, v.decided_at, v.edited, v.reason, v.note, v.changes';

    /**
     * @param int|null     $author    The author's number, or null when the account is gone.
     * @param string       $login     The author's login, or empty when the account is gone.
     * @param bool         $isPublic  Whether it is the version the site shows.
     * @param bool         $hasPublic Whether the preset has a public version, this one or another.
     * @param bool         $isHidden  Whether reports hide the preset.
     * @param string       $madeWith  What the file says made it, as a page names it, or empty.
     * @param string       $drawnWith The release whose drawing process took it when it was sent.
     * @param string       $decidedAt When it was decided, or empty.
     * @param list<string> $edited    The fields that were edited when it was approved.
     * @param Reason|null  $reason    Why it was refused or removed.
     * @param string       $note      What the reviewer wrote to its author.
     * @param string       $changes   What it changes since the version before, in its author's words.
     */
    private function __construct(
        public string $id,
        public int $number,
        public Kind $kind,
        public ?int $author,
        public string $login,
        public VersionState $state,
        public bool $isPublic,
        public bool $hasPublic,
        public bool $isHidden,
        public string $name,
        public string $category,
        public string $description,
        public string $words,
        public License $license,
        public string $madeWith,
        public string $json,
        public string $jsonHash,
        public Facts $facts,
        public string $sentAt,
        public string $drawnWith,
        public string $decidedAt,
        public array $edited,
        public ?Reason $reason,
        public string $note,
        public string $changes = '',
    ) {}

    /**
     * @param array<string, string|int|null> $row
     */
    public static function fromRow(array $row): self
    {
        $text   = static fn(string $key): string => (string) ($row[$key] ?? '');
        $public = $row['public_number'] ?? null;

        return new self(
            $text('id'),
            (int) $text('number'),
            Kind::from($text('kind')),
            isset($row['author']) ? (int) $row['author'] : null,
            $text('login'),
            VersionState::from($text('state')),
            $public !== null && (int) $public === (int) $text('number'),
            $public !== null,
            isset($row['hidden_at']),
            $text('name'),
            $text('category'),
            $text('description'),
            $text('words'),
            License::from($text('license')),
            $text('made_with'),
            $text('json'),
            $text('json_hash'),
            Facts::fromJson($text('facts')),
            $text('sent_at'),
            $text('drawn_with'),
            $text('decided_at'),
            $text('edited') === '' ? [] : explode(', ', $text('edited')),
            Reason::tryFrom($text('reason')),
            $text('note'),
            $text('changes'),
        );
    }

    /** Its author's own page of the preset. */
    public function url(): string
    {
        return '/yours/' . $this->id;
    }

    /** The reviewer's page of this version. */
    public function reviewUrl(): string
    {
        return '/review/' . $this->id . '/' . $this->number;
    }

    /** The preset's public page. */
    public function publicUrl(): string
    {
        return '/p/' . $this->id . '/' . Slug::of($this->name);
    }

    /** The name of its file, as the app's own Export names it. */
    public function file(): string
    {
        return $this->kind->fileName(Slug::of($this->name));
    }

    /** What a form that decides about it carries, so that it decides about what its page showed and nothing else. */
    public function mark(): string
    {
        return hash('sha256', implode("\n", [$this->number, $this->state->value, $this->name, $this->category, $this->description, $this->words, $this->license->value, $this->json]));
    }

    /** Where it is, in words its author and the reviewer read. */
    public function stateText(): string
    {
        return match ($this->state) {
            VersionState::Waiting  => 'Waiting for approval',
            VersionState::Approved => match (true) {
                !$this->isPublic => 'Replaced',
                $this->isHidden  => 'Hidden for now',
                default          => 'Public',
            },
            VersionState::Refused  => 'Refused',
            VersionState::Removed  => 'Removed',
        };
    }

    public function sent(): string
    {
        return substr($this->sentAt, 0, 16) . ' UTC';
    }

    public function decided(): string
    {
        return $this->decidedAt === '' ? '' : substr($this->decidedAt, 0, 16) . ' UTC';
    }
}
