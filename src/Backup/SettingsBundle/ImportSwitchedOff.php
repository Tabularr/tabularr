<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

/**
 * The schedules, triggers, and tag rules one import leaves off, each named once with its reason.
 *
 * A plain file starts no work by itself, so whatever it adds or changes arrives off. Import
 * Complete lists them, so a person can check each one and switch it on.
 *
 * @phpstan-type SwitchedOffRow array{kind: string, name: string, reason: string}
 */
final class ImportSwitchedOff
{
    public const string SCHEDULE = 'schedule';
    public const string TRIGGER = 'trigger';
    public const string TAG_RULE = 'tag_rule';

    /** The file adds it. */
    public const string REASON_NEW = 'new';
    /** The file changes what it does. */
    public const string REASON_CHANGED = 'changed';
    /** It uses a task preset whose options the file changes. */
    public const string REASON_PRESET = 'preset';
    /** It was on here, and the file turns it off. */
    public const string REASON_FILE = 'file';
    /**
     * It is a row of Add Release Group Tags that a file written before Add Locking Tags split in
     * two would leave adding release group tags it never added.
     */
    public const string REASON_ADDS_TAGS = 'adds_tags';

    /** @var array<string, SwitchedOffRow> keyed by kind and row id */
    private array $rows = [];

    /** Adds one, and keeps the first reason of a row added twice. */
    public function add(string $kind, int $id, string $name, string $reason): void
    {
        $this->rows[$kind . ':' . $id] ??= ['kind' => $kind, 'name' => $name, 'reason' => $reason];
    }

    /** @return list<SwitchedOffRow> */
    public function rows(): array
    {
        return array_values($this->rows);
    }

    /**
     * Why a schedule the file adds or changes is listed, or null when it is not: a file that
     * holds it off asked for that, unless it was on here.
     *
     * @param bool|null $wasOn whether it was on here, or null for a new one
     */
    public static function scheduleReason(bool $fileEnabled, ?bool $wasOn): ?string
    {
        return match (true) {
            $fileEnabled    => $wasOn === null ? self::REASON_NEW : self::REASON_CHANGED,
            $wasOn === true => self::REASON_FILE,
            default         => null,
        };
    }

    /** What Import Complete says about one row after its name, such as `new schedule`. */
    public static function describe(string $kind, string $reason): string
    {
        $noun = match ($kind) {
            self::TRIGGER  => 'trigger',
            self::TAG_RULE => 'tag rule',
            default        => 'schedule',
        };

        return match ($reason) {
            self::REASON_NEW    => 'new ' . $noun,
            self::REASON_PRESET => $noun . ' whose preset the file changes',
            self::REASON_FILE   => $noun . ' the file turns off',
            self::REASON_ADDS_TAGS => $noun . ' that would now add release group tags',
            default             => $noun . ' the file changes',
        };
    }
}
