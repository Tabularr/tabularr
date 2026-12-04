<?php

declare(strict_types=1);

namespace FeedbackSite\View;

use SensitiveParameter;

/** What every page of the signed-in Inbox shows of the session: when it ends, and Sign Out. */
final readonly class SessionBar
{
    /** The field the sign-out form carries. */
    public const string FORM = 'form';

    public function __construct(
        #[SensitiveParameter]
        public string $formToken,
        private int $endsAt,
    ) {}

    public function ends(): string
    {
        return gmdate('Y-m-d H:i', $this->endsAt) . ' UTC';
    }
}
