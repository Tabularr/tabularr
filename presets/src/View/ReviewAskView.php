<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Reviews\Reason;
use PresetSite\Reviews\ReviewRefusal;
use PresetSite\Reviews\Verdict;

/**
 * What the page shows that asks before a preset is removed or an account is blocked.
 */
final readonly class ReviewAskView
{
    /**
     * @param string $action      Where the form is sent.
     * @param string $back        The page it leads back to.
     * @param bool   $offersAll   Whether the form offers to remove the account's public presets as well.
     * @param bool   $isFresh     Whether the reviewer signed in a moment ago, which the form needs.
     */
    public function __construct(
        private Session $session,
        public string $title,
        public string $text,
        public string $label,
        public string $action,
        public string $back,
        public bool $offersAll,
        public bool $isFresh,
        public Verdict $verdict = new Verdict(null),
        private string $problem = '',
        private ?ReviewRefusal $refusal = null,
    ) {}

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    public function problem(): string
    {
        return $this->refusal === null ? $this->problem : $this->refusal->sentence();
    }

    /**
     * @return list<Reason>
     */
    public function reasons(): array
    {
        return Reason::choices();
    }
}
