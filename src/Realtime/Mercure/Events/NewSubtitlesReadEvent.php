<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Read New Subtitles read the subtitles of these New Subtitles rows and kept their alerts. An
 * open New Subtitles page draws those of them it shows again, so each row shows its alerts as
 * soon as they are known, with no read of the page's own. `checked` says that the rows are every
 * row of the videos whose check against the speech just ended, whose timing comparisons may have
 * changed with it, because a track a check found in sync is the reference of the other subtitles,
 * so the page draws every one of them again, those it read itself included.
 */
final readonly class NewSubtitlesReadEvent implements MercureEvent
{
    /** @param list<int> $newSubtitleIds the `media_new_subtitles` rows whose alerts are known now */
    public function __construct(private array $newSubtitleIds, private bool $checked = false) {}

    public function eventType(): string
    {
        return MercureEvents::NEW_SUBTITLES_READ;
    }

    /** @return array{version: int, event_type: string, rows: list<int>, checked: bool} */
    public function toArray(): array
    {
        return [
            'version'    => 2,
            'event_type' => MercureEvents::NEW_SUBTITLES_READ,
            'rows'       => $this->newSubtitleIds,
            'checked'    => $this->checked,
        ];
    }
}
