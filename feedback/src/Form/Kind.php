<?php

declare(strict_types=1);

namespace FeedbackSite\Form;

/** What a message is about. The label is the one part of a message that reaches the mail's subject. */
enum Kind: string
{
    case Problem = 'problem';
    case Idea    = 'idea';
    case Other   = 'other';

    public function label(): string
    {
        return $this->name;
    }
}
