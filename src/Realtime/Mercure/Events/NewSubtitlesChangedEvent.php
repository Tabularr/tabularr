<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * The New Subtitles page changed: a subtitle arrived, a person marked one as checked or ignored
 * it, or a change put one back on the list. It carries the number that waits, so the top bar
 * link can settle without a read, and the rows a person marked as checked and those they
 * ignored, so a page that shows them draws each as checked or ignored at once, in its place,
 * without drawing its whole list again.
 */
final readonly class NewSubtitlesChangedEvent implements MercureEvent
{
    /**
     * @param list<int> $checked The rows a person marked as checked, or none.
     * @param list<int> $ignored The rows a person ignored, or none.
     */
    public function __construct(private int $count, private array $checked = [], private array $ignored = []) {}

    public function eventType(): string
    {
        return MercureEvents::NEW_SUBTITLES_CHANGED;
    }

    /** @return array{version: int, event_type: string, count: int, checked: list<int>, ignored: list<int>} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::NEW_SUBTITLES_CHANGED,
            'count'      => $this->count,
            'checked'    => $this->checked,
            'ignored'    => $this->ignored,
        ];
    }
}
