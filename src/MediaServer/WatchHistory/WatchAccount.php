<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/**
 * One account of a media server, with the access that reads and writes its watch history.
 *
 * The access belongs to a person. It lives in memory for the run that asked for it, and no file,
 * row, log line, or dump holds it.
 */
final readonly class WatchAccount
{
    /**
     * @param string $person Who it is, where the id is one every server of the type uses, and '' where
     *                       the id says it or nobody could be asked.
     * @param string $unchecked Why nobody could be asked who it is, as a sentence a person reads, and ''
     *                          when it was asked or the id says it.
     */
    public function __construct(
        public string $id,
        public string $name,
        public WatchAccountKind $kind,
        #[\SensitiveParameter]
        private string $access,
        public string $person = '',
        public string $unchecked = '',
    ) {}

    /**
     * Whether a save of this id is this person's, as far as both say who it is. A save that names a
     * person is nobody's while nobody could be asked who this account is, because the access may be
     * another person's by now.
     */
    public function isPerson(string $saved): bool
    {
        return $saved === '' || ($this->unchecked === '' && ($this->person === '' || $saved === $this->person));
    }

    /** The same account under another name, such as the one a save gave it. */
    public function named(string $name): self
    {
        return new self($this->id, $name, $this->kind, $this->access, $this->person, $this->unchecked);
    }

    /** The credential the server takes for this account. */
    public function access(): string
    {
        return $this->access;
    }

    /** @return array<string, string> the account without its access, for a dump */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'kind' => $this->kind->value];
    }

    /** @return array<string, string> the account without its access, so a serialized one opens nothing */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }
}
