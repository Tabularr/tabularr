<?php

declare(strict_types=1);

namespace App\Library\Release;

/**
 * Corrects a row an older parser read, and keeps the facts a rename carried into it.
 *
 * A fact the present name lacks is wrong when an older parser read that very value from a name
 * the file had, every name of the file is known, and the present parser reads it from none of
 * them. Every other such fact stays, because a rename may have carried it.
 */
final readonly class ReleaseFactsCorrector
{
    public function __construct(private ReleaseFactsParser $parser) {}

    /**
     * The fields of `$stored` whose value the name disputes. They need the file's history.
     *
     * @return list<string>
     */
    public function disputedFields(ReleaseFacts $stored, string $filename): array
    {
        $read = $this->parser->parse($filename);

        return array_values(array_filter(
            self::nameFields($stored),
            static fn(string $field): bool => !self::isEmpty($stored->value($field))
                && $stored->value($field) !== $read->value($field),
        ));
    }

    /** The stored facts with the empty ones filled from the name and the wrong ones corrected. */
    public function correct(ReleaseFacts $stored, ReleaseNameHistory $history): ReleaseFacts
    {
        $read = $this->parser->parse($history->names[0]);
        $changed = [];
        foreach (self::nameFields($stored) as $field) {
            if (self::isEmpty($stored->value($field)) && !self::isEmpty($read->value($field))) {
                $changed[$field] = $read->value($field);
            }
        }
        foreach ($this->disputedFields($stored, $history->names[0]) as $field) {
            $changed[$field] = $this->settled($field, $stored->value($field), $history);
        }
        /** @var array{source?: ?string, resolution?: ?int, quality_name?: ?string, streaming_service?: ?string, release_group?: ?string, edition?: ?string, proper?: bool, repack?: bool, version?: ?string} $changed */
        return $stored->withChanged($changed, false);
    }

    private function settled(string $field, string|int|bool|null $stored, ReleaseNameHistory $history): string|int|bool|null
    {
        $misread = $this->misreadName($field, $stored, $history);
        if ($misread === null) {
            return $stored;
        }
        $read = $this->parser->parse($history->names[0])->value($field);
        if ($misread === $history->names[0] && !self::isEmpty($read)) {
            return $read;
        }
        if (!$history->complete || $this->isReadFromAName($field, $stored, $history)) {
            return $stored;
        }

        return self::isEmpty($read) ? $this->parser->parse($misread)->value($field) : $read;
    }

    /** The newest name an older parser read the stored value from, or null. */
    private function misreadName(string $field, string|int|bool|null $stored, ReleaseNameHistory $history): ?string
    {
        foreach ($history->names as $name) {
            if (in_array($stored, $this->parser->retiredReadings($name)[$field] ?? [], true)) {
                return $name;
            }
        }

        return null;
    }

    private function isReadFromAName(string $field, string|int|bool|null $stored, ReleaseNameHistory $history): bool
    {
        foreach ($history->names as $name) {
            if ($this->parser->parse($name)->value($field) === $stored) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields a name can give and no one overrode.
     *
     * @return list<string>
     */
    private static function nameFields(ReleaseFacts $stored): array
    {
        return array_values(array_diff(ReleaseFacts::FIELDS, ['notes', 'revision_real'], $stored->overrides));
    }

    private static function isEmpty(string|int|bool|null $value): bool
    {
        return $value === null || $value === false;
    }
}
