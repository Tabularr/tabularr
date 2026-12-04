<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Turns a video track's frames, in decode order, into its keyframe list.
 *
 * Each keyframe stays open until a frame shows after it or 64 frames have followed it.
 * Until then every following frame that shows at or before it counts as a leading frame,
 * and the first following frame gives the next frame size. Keyframes leave in decode order.
 */
final class MatroskaKeyframeCollector
{
    /** The most frames read after a keyframe while counting its leading frames. */
    private const int MAX_FRAMES_AFTER_KEYFRAME = 64;

    private readonly MatroskaKeyframeList $list;

    /** @var list<array{ticks: int, bytes: int, next: int|null, leading: int, earliest: int, after: int, closed: bool}> */
    private array $open = [];

    public function __construct()
    {
        $this->list = new MatroskaKeyframeList();
    }

    /** Takes the next frame of the track in decode order. */
    public function add(int $ticks, int $bytes, bool $keyframe): void
    {
        foreach ($this->open as $position => $entry) {
            if ($entry['closed']) {
                continue;
            }
            $entry['next'] ??= $bytes;
            if ($ticks > $entry['ticks'] || ++$entry['after'] >= self::MAX_FRAMES_AFTER_KEYFRAME) {
                $entry['closed'] = true;
            } else {
                $entry['leading']++;
                $entry['earliest'] = min($entry['earliest'], $ticks);
            }
            $this->open[$position] = $entry;
        }
        while ($this->open !== [] && $this->open[0]['closed']) {
            $this->emit(array_shift($this->open));
        }
        if ($keyframe) {
            $this->open[] = ['ticks' => $ticks, 'bytes' => $bytes, 'next' => null, 'leading' => 0, 'earliest' => $ticks, 'after' => 0, 'closed' => false];
        }
    }

    /** The keyframes taken so far, with any still open closed by the end of the track. */
    public function finish(): MatroskaKeyframeList
    {
        foreach ($this->open as $entry) {
            $this->emit($entry);
        }
        $this->open = [];

        return $this->list;
    }

    /** @param array{ticks: int, bytes: int, next: int|null, leading: int, earliest: int, after: int, closed: bool} $entry */
    private function emit(array $entry): void
    {
        $this->list->add(new MatroskaKeyframeFrame($entry['ticks'], $entry['bytes'], $entry['next'] ?? 0, $entry['leading'], $entry['earliest']));
    }
}
