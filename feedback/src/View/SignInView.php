<?php

declare(strict_types=1);

namespace FeedbackSite\View;

use FeedbackSite\Inbox\SignInTrouble;

/** The Inbox to someone who is not signed in: one button, and why the last sign-in did not end well. */
final readonly class SignInView
{
    public function __construct(
        public ?SignInTrouble $trouble = null,
    ) {}
}
