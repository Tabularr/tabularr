<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

/**
 * The source of one change of a tag on a title: its kind, the id of the person, connection, or
 * rule as text, empty when there is none, and the connection whose section of Edit Title Tags a
 * person made the change in.
 */
final readonly class TitleTagSource
{
    public function __construct(
        public TitleTagSourceKind $kind,
        public string $key = '',
        public ?int $viaConnectionId = null,
    ) {}

    /** A person here, by user id when the request names one, and in an app's section when `$via` names it. */
    public static function person(?int $userId = null, ?int $via = null): self
    {
        return new self(TitleTagSourceKind::Person, $userId !== null && $userId > 0 ? (string) $userId : '', $via);
    }

    public static function connection(int $connectionId): self
    {
        return new self(TitleTagSourceKind::Connection, (string) $connectionId);
    }

    public static function rule(int $ruleId): self
    {
        return new self(TitleTagSourceKind::Rule, (string) $ruleId);
    }

    public static function tabularr(): self
    {
        return new self(TitleTagSourceKind::Tabularr);
    }

    /** Whether a removal from this source keeps the Auto Tagging rules that give the tag off the title. */
    public function excludesRules(): bool
    {
        return $this->kind === TitleTagSourceKind::Person || $this->kind === TitleTagSourceKind::Connection;
    }
}
