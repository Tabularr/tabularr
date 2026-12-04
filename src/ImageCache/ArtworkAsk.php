<?php

declare(strict_types=1);

namespace App\ImageCache;

/**
 * How one request may ask an image's source. A held image is served without waiting for the
 * answer, and the question goes into {@see later()}, which runs once the page has the image. A
 * question a request has to wait for may be held to {@see PosterFetchLane}, so the cards of a page
 * take one worker at most.
 */
final class ArtworkAsk
{
    private ?\Closure $question = null;

    private bool $refused = false;

    /** @var resource|false|null */
    private mixed $taken = null;

    /** @param bool $waits whether the request may wait for a source whoever else is asking one */
    public function __construct(private readonly PosterFetchLane $lane, private readonly bool $waits) {}

    /** Whether the request may wait for a source now. {@see leave()} follows the answer. */
    public function enter(): bool
    {
        if ($this->waits) {
            return true;
        }
        $this->taken = $this->lane->take();
        $this->refused = $this->taken === null;

        return !$this->refused;
    }

    public function leave(): void
    {
        if ($this->taken !== null) {
            $this->lane->leave($this->taken);
            $this->taken = null;
        }
    }

    /** Whether the request had to wait for a source and another request was asking one. */
    public function wasRefused(): bool
    {
        return $this->refused;
    }

    /** @param \Closure(): void $question */
    public function askLater(\Closure $question): void
    {
        $this->question = $question;
    }

    /**
     * The question to ask once the page has its image, or null. It takes the lane, and is left for
     * the next look while another request has it.
     *
     * @return (\Closure(): void)|null
     */
    public function later(): ?\Closure
    {
        $question = $this->question;
        if ($question === null) {
            return null;
        }

        return function () use ($question): void {
            $lane = $this->lane->take();
            if ($lane === null) {
                return;
            }
            try {
                $question();
            } finally {
                $this->lane->leave($lane);
            }
        };
    }
}
