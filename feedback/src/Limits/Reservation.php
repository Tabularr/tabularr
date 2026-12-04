<?php

declare(strict_types=1);

namespace FeedbackSite\Limits;

/** A message the counts hold a place for, until its mail is taken or refused. */
final readonly class Reservation
{
    /**
     * @param list<string> $senders  What the message counts under.
     * @param int          $formEnds When the form can be sent no longer, so its id need not be kept.
     */
    public function __construct(
        public int $time,
        public string $day,
        public array $senders,
        public string $form,
        public int $formEnds,
    ) {}
}
