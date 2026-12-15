<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\ListWords;

/**
 * The connections a piece of work cannot do without: a task, a schedule, a feature, a
 * notification event, or a row of Setup. It is a list of groups of connection types, and the
 * need is met when each group has one usable connection.
 * {@see \App\Config\Registry\ProviderAvailability::meets()} answers whether it is met, and it is
 * the one place that does, so every page that offers such work says the same thing about it.
 *
 * A need of several roles is either one connection of any of them, as Get Recent Changes from
 * Managers and Servers asks a media manager or a media server, or one connection of each. A
 * task narrows a role to the types that serve it, such as Sonarr alone for a task of series,
 * which {@see \App\Tasks\Execution\TaskConnectionPreflight::needOf()} builds.
 */
final readonly class ConnectionNeed
{
    /**
     * @param list<ConnectionRole> $roles The roles the need names, in the order a sentence names them.
     * @param list<list<string>> $groups The connection types of each group, one of which must be usable.
     * @param bool $any Whether one usable connection of any group meets the need.
     */
    private function __construct(
        private array $roles,
        private array $groups,
        private bool $any,
    ) {}

    /** The need of work that asks a media manager or a media server, which most such work does. */
    public static function managerOrServer(): self
    {
        return self::anyOf(ConnectionRole::MediaManager, ConnectionRole::MediaServer);
    }

    /** The need of work that only a media server can do. */
    public static function server(): self
    {
        return self::anyOf(ConnectionRole::MediaServer);
    }

    /** A need that one usable connection of any of `$roles` meets. */
    public static function anyOf(ConnectionRole ...$roles): self
    {
        $roles = array_values($roles);

        return new self($roles, array_map(static fn(ConnectionRole $role): array => $role->types(), $roles), true);
    }

    /** A need that one usable connection of each of `$roles` meets. */
    public static function eachOf(ConnectionRole ...$roles): self
    {
        $roles = array_values($roles);

        return new self($roles, array_map(static fn(ConnectionRole $role): array => $role->types(), $roles), false);
    }

    /**
     * A need that one usable connection of any of `$types` meets, such as a source Run Task offers
     * in a task's option, which names the connection types that can answer it. Its roles, which only
     * its sentence reads, are those of the types in the order of {@see ConnectionRole}'s cases, and a
     * type no role knows is never met.
     *
     * @param list<string> $types
     */
    public static function anyOfTypes(array $types): self
    {
        $roles = array_values(array_filter(
            ConnectionRole::cases(),
            static fn(ConnectionRole $role): bool => array_intersect($types, $role->types()) !== [],
        ));

        return new self($roles, $types === [] ? [] : [array_values($types)], true);
    }

    /**
     * A need whose groups are narrowed to the types that serve it, one group for each role in
     * the same order.
     *
     * @param list<ConnectionRole> $roles
     * @param list<list<string>> $groups
     */
    public static function ofTypes(array $roles, array $groups, bool $any): self
    {
        return new self($roles, $groups, $any);
    }

    /** Whether the need names no connection at all, so it is always met. */
    public function isNone(): bool
    {
        return $this->groups === [];
    }

    /**
     * The groups of connection types the need asks for, one usable connection of each. A need
     * that any connection meets has one group of every type it names.
     *
     * @return list<list<string>>
     */
    public function typeGroups(): array
    {
        return $this->any && $this->groups !== [] ? [array_values(array_merge(...$this->groups))] : $this->groups;
    }

    /**
     * What the work needs, as a page says it where the work lives, such as "Needs a media
     * manager or media server". It names roles rather than apps, so it reads the same whatever
     * apps a person runs.
     */
    public function sentence(): string
    {
        $nouns = array_map(static fn(ConnectionRole $role): string => lcfirst($role->label()), $this->roles);
        if ($nouns === []) {
            return '';
        }
        if ($this->any) {
            return 'Needs ' . self::article($nouns[0]) . ' ' . ListWords::joined($nouns, 'or');
        }

        return 'Needs ' . ListWords::joined(array_map(static fn(string $noun): string => self::article($noun) . ' ' . $noun, $nouns));
    }

    private static function article(string $noun): string
    {
        return in_array($noun[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
    }
}
