<?php

declare(strict_types=1);

namespace App\Core\Progress;

use App\Core\Utils\CountFormatter;

/**
 * How far a walk inside one unit of a phase has got, with the noun it counts, such as 149,000
 * of 296,000 tracks of a music library that a media server walks.
 *
 * A media server phase counts libraries, which is the right unit for the bar and a useless one
 * to read, so its walk sends this count beside its note. A listener with a count cell, the scan's
 * checklist, draws {@see figure()} there and {@see $label} as the message, and a listener with
 * only a line of text reads the note, which already holds the count.
 */
final readonly class ProgressCount
{
    /**
     * @param string $label What the message says beside the count, such as the library's name,
     *        or '' when the pass's own name says enough.
     * @param int $done The units read so far.
     * @param int $total The units the walk counts, or 0 when the server sent no count.
     * @param string $unit The plural noun of the units, such as `tracks`.
     */
    public function __construct(
        public string $label,
        public int    $done,
        public int    $total,
        public string $unit,
    ) {}

    /**
     * The count as the count cell shows it, `149,000 of 296,000 tracks`, or `500 tracks` with no
     * total. The units read are held to the total, because a walk counts by whole pages and its
     * last page passes the total.
     */
    public function figure(): string
    {
        $done = max(0, $this->done);

        return $this->total > 0
            ? CountFormatter::format(min($done, $this->total)) . ' of ' . CountFormatter::format($this->total) . ' ' . $this->unit
            : CountFormatter::format($done) . ' ' . $this->unit;
    }

    /** @return array{label: string, done: int, total: int, unit: string} */
    public function toArray(): array
    {
        return ['label' => $this->label, 'done' => $this->done, 'total' => $this->total, 'unit' => $this->unit];
    }

    /** The count a lane's event carried, or null when it carried none or one that is not whole. */
    public static function fromArray(mixed $raw): ?self
    {
        if (!is_array($raw) || !is_string($raw['unit'] ?? null) || $raw['unit'] === '' || !is_int($raw['done'] ?? null) || !is_int($raw['total'] ?? null)) {
            return null;
        }

        return new self(is_string($raw['label'] ?? null) ? $raw['label'] : '', $raw['done'], $raw['total'], $raw['unit']);
    }
}
