<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * The version of each kind of preset's shape, and what brings an older config to it.
 *
 * A preset file carries the version beside its config. Every kind is at version 1 in the first
 * release, and a {@see PresetShapeChange} moves one.
 */
final readonly class PresetShapes
{
    /** The shape of the first release. */
    public const int FIRST = 1;

    /** @var list<PresetShapeChange> */
    private array $changes;

    /** @param list<PresetShapeChange>|null $changes Every change, or null for the app's own. */
    public function __construct(?array $changes = null)
    {
        $this->changes = $changes ?? self::registered();
    }

    /**
     * Every change of a released shape, each kind's in order of its version.
     *
     * @return list<PresetShapeChange>
     */
    public static function registered(): array
    {
        return [];
    }

    /** The version of a kind's shape in this version of the app. */
    public function version(string $kind): int
    {
        $version = self::FIRST;
        foreach ($this->changes as $change) {
            if ($change->kind() === $kind) {
                $version = max($version, $change->version());
            }
        }

        return $version;
    }

    /**
     * A config of an earlier version in the present shape.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public function converted(string $kind, array $config, int $from): array
    {
        foreach ($this->changes as $change) {
            if ($change->kind() === $kind && $change->version() > $from) {
                $config = $change->convert($config);
            }
        }

        return $config;
    }
}
