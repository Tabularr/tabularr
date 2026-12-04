<?php

declare(strict_types=1);

namespace App\Core\Events;

/**
 * The seven groups an {@see EventType} belongs to.
 *
 * The list is static because it drives the Events page filter, which never runs a DISTINCT
 * over the table.
 */
enum EventDomain: string
{
    case Tasks = 'tasks';
    case Triggers = 'triggers';
    case Connections = 'connections';
    case Application = 'application';
    case Configuration = 'configuration';
    case Security = 'security';
    case Health = 'health';

    public function label(): string
    {
        return match ($this) {
            self::Tasks => 'Tasks',
            self::Triggers => 'Triggers',
            self::Connections => 'Connections',
            self::Application => 'Tabularr',
            self::Configuration => 'Configuration',
            self::Security => 'Security',
            self::Health => 'Health',
        };
    }

    /**
     * The types in this domain. A row carries a type and not a domain, so the repository
     * binds this list as the `type IN (...)` clause of a domain filter.
     *
     * @return list<EventType>
     */
    public function types(): array
    {
        $types = [];
        foreach (EventType::cases() as $type) {
            if ($type->domain() === $this) {
                $types[] = $type;
            }
        }

        return $types;
    }
}
