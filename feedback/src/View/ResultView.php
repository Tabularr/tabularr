<?php

declare(strict_types=1);

namespace FeedbackSite\View;

/** A page that holds no form. */
final readonly class ResultView
{
    /**
     * @param string $back Where a page of the Inbox leads back to, or empty on a page of the form.
     */
    public function __construct(
        public string $title,
        public string $text,
        public bool $isEnd,
        public string $home,
        public string $back = '',
    ) {}
}
