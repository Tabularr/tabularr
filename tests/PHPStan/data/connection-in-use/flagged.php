<?php

declare(strict_types=1);

namespace App\MediaServer\Fixture;

/** Flagged: each read spells a connection condition by hand. */
final class HandSpelledConnectionConditions
{
    public function inUseJoin(): string
    {
        return 'JOIN connections c ON c.id = s.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL';
    }

    public function inUseReversed(): string
    {
        return "SELECT id FROM connections WHERE deleted_at IS NULL AND enabled = 1";
    }

    public function canBeAsked(): string
    {
        return 'JOIN connections c ON c.id = lp.media_manager_connection_id AND c.api_key <> \'\'';
    }

    public function canBeAskedOtherOperator(string $alias): string
    {
        return "WHERE {$alias}.api_key != ''";
    }

    public function notInUse(): string
    {
        return 'CASE WHEN :enabled = 1 AND (enabled = 0 OR deleted_at IS NOT NULL) THEN CURRENT_TIMESTAMP END';
    }

    public function inUseNotZero(): string
    {
        return 'WHERE c.enabled <> 0 AND c.deleted_at IS NULL';
    }
}
