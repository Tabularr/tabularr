<?php

declare(strict_types=1);

namespace FeedbackSite\Store;

use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;

/** Where the form keeps a message until the operator reads it and for 12 months at most. */
interface MessageStore
{
    /**
     * The most messages kept at once. Each is 5,000 characters at most, so the table stays under about
     * 430 MB even when every character takes four bytes, and a flood cannot fill the host's database.
     */
    public const int MOST = 20_000;

    /**
     * Keeps a message with the random id of its form, and answers why it could not, or null once it is
     * kept. No internet address is kept with it.
     */
    public function keep(Submission $sent, string $form, int $now): ?Refusal;
}
