<?php

declare(strict_types=1);

namespace PresetSite\View;

/**
 * What the sign-in page shows.
 */
final readonly class SignInView
{
    /**
     * @param bool   $isOpen  Whether everyone can sign in, or the operator alone.
     * @param string $leadsTo The path of this site the sign-in leads to.
     * @param string $privacy The address of the page that says what is kept.
     */
    public function __construct(
        public bool $isOpen,
        public string $leadsTo,
        public string $privacy,
    ) {}
}
