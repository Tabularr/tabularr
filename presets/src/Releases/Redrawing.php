<?php

declare(strict_types=1);

namespace PresetSite\Releases;

use Closure;
use PresetSite\Catalog\Drawing;
use PresetSite\Database\Database;
use PresetSite\Drawings\DrawClient;
use PresetSite\Drawings\DrawFault;
use PresetSite\Drawings\DrawMode;
use PresetSite\Drawings\DrawnPreset;
use PresetSite\Drawings\DrawRefusal;
use PresetSite\Submissions\VersionState;

/**
 * The job of a new release: has every public preset and every one that waits drawn by it, and keeps how
 * the release takes each. Nothing a visitor sees changes by it.
 */
final readonly class Redrawing
{
    /** A drawing failed, and is tried again after this long. */
    private const int AGAIN_SECONDS = 3_000;

    public function __construct(
        private Database $database,
        private ShownRelease $release,
        private int $now,
    ) {}

    /** How many presets the upload's release has not seen. */
    public function left(): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found ' . self::from('r.preset IS NULL'), $this->values())['found'] ?? 0);
    }

    /**
     * How many presets the upload's release takes in which way, by the result's value.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->database->rows('SELECT result, COUNT(*) AS found FROM release_results WHERE drawn_with = ? GROUP BY result', [$this->release->uploaded()]) as $row) {
            $counts[(string) $row['result']] = (int) $row['found'];
        }

        return $counts;
    }

    /**
     * The presets the upload's release does not take as they were.
     *
     * @return list<array{id: string, number: int, name: string, isPublic: bool, result: ReleaseResult, notes: list<string>}>
     */
    public function changed(int $most): array
    {
        $rows = $this->database->rows(
            'SELECT v.preset, v.number, v.name, p.public_number, r.result, r.notes FROM release_results r JOIN versions v ON v.preset = r.preset AND v.number = r.number JOIN presets p ON p.id = v.preset
             WHERE r.drawn_with = ? AND r.result <> ? ORDER BY r.result, v.name, v.preset LIMIT ' . max(1, $most),
            [$this->release->uploaded(), ReleaseResult::Same->value],
        );

        return array_map(static fn(array $row): array => [
            'id'       => (string) $row['preset'],
            'number'   => (int) $row['number'],
            'name'     => (string) $row['name'],
            'isPublic' => $row['public_number'] !== null && (int) $row['public_number'] === (int) $row['number'],
            'result'   => ReleaseResult::from((string) $row['result']),
            'notes'    => self::notes((string) $row['notes']),
        ], $rows);
    }

    /**
     * Draws the presets the upload's release has not seen, and those it could not draw an hour ago, until
     * the time is up or the drawing process is busy.
     *
     * @param Closure(): bool $hasTime
     * @return int How many were drawn.
     */
    public function run(DrawClient $client, Closure $hasTime): int
    {
        $this->release->begin();
        $done = 0;
        $todo = $this->database->rows(
            'SELECT v.preset, v.number ' . self::from('(r.preset IS NULL OR (r.result = ? AND r.made_at < ?))') . ' ORDER BY v.sent_at, v.preset, v.number',
            [...$this->values(), ReleaseResult::Broken->value, gmdate('Y-m-d H:i:s', $this->now - self::AGAIN_SECONDS)],
        );
        foreach ($todo as $row) {
            if (!$hasTime()) {
                break;
            }
            $id      = (string) $row['preset'];
            $number  = (int) $row['number'];
            $version = $this->database->row('SELECT json FROM versions WHERE preset = ? AND number = ?', [$id, $number]);
            if ($version === null) {
                continue;
            }
            $drawn = $client->draw((string) $version['json'], DrawMode::Part);
            if ($drawn instanceof DrawRefusal && $drawn->fault === DrawFault::Busy) {
                break;
            }
            $this->keep($id, $number, $drawn);
            $done++;
        }

        return $done;
    }

    /**
     * @return list<string>
     */
    public static function notes(string $json): array
    {
        $notes = json_decode($json, true, 4);

        return array_values(array_filter(is_array($notes) ? $notes : [], is_string(...)));
    }

    private function keep(string $id, int $number, DrawnPreset|DrawRefusal $drawn): void
    {
        $result = match (true) {
            $drawn instanceof DrawnPreset => $drawn->notes === [] ? ReleaseResult::Same : ReleaseResult::Loses,
            $drawn->fault !== null        => ReleaseResult::Broken,
            default                       => ReleaseResult::Refused,
        };
        $notes = json_encode($drawn instanceof DrawnPreset ? $drawn->notes : $drawn->sentences, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->database->together(function () use ($id, $number, $drawn, $result, $notes): void {
            // A version that was deleted, refused, or removed while it was drawn has nothing to keep.
            if ($this->database->row('SELECT 1 AS found FROM versions WHERE preset = ? AND number = ? AND state IN (?, ?) FOR UPDATE', [$id, $number, VersionState::Waiting->value, VersionState::Approved->value]) === null) {
                return;
            }
            $this->database->change(
                'INSERT INTO release_results (preset, number, drawn_with, result, notes, facts, made_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE result = VALUES(result), notes = VALUES(notes), facts = VALUES(facts), made_at = VALUES(made_at)',
                [$id, $number, $this->release->uploaded(), $result->value, $notes, $drawn instanceof DrawnPreset ? $drawn->factsJson() : '', gmdate('Y-m-d H:i:s', $this->now)],
            );
            $this->database->change('DELETE FROM drawings WHERE preset = ? AND number = ? AND drawn_with = ?', [$id, $number, $this->release->uploaded()]);
            foreach ($drawn instanceof DrawnPreset ? $drawn->drawings : [] as $name => $html) {
                $this->database->change('INSERT INTO drawings (preset, number, drawn_with, name, html) VALUES (?, ?, ?, ?, ?)', [$id, $number, $this->release->uploaded(), Drawing::from($name)->value, $html]);
            }
        });
    }

    private static function from(string $where): string
    {
        return 'FROM versions v JOIN presets p ON p.id = v.preset LEFT JOIN release_results r ON r.preset = v.preset AND r.number = v.number AND r.drawn_with = ?
                WHERE v.drawn_with <> ? AND (v.number = p.public_number OR v.state = ?) AND ' . $where;
    }

    /**
     * @return list<string>
     */
    private function values(): array
    {
        return [$this->release->uploaded(), $this->release->uploaded(), VersionState::Waiting->value];
    }
}
