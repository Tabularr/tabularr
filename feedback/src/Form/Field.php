<?php

declare(strict_types=1);

namespace FeedbackSite\Form;

/** A field of the form a person types into, by its name in the form. */
enum Field: string
{
    case Message = 'message';
    case Reply   = 'reply';
    case App     = 'app';

    /** The most characters the field takes. */
    public function limit(): int
    {
        return $this === self::Message ? 5000 : 200;
    }
}
