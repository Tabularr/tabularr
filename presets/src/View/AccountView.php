<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Reviews\Reason;

/**
 * What the account page and the page that deletes the account show.
 */
final readonly class AccountView
{
    /**
     * @param int  $sessions   In how many browsers the person is signed in.
     * @param int  $presets    How many presets the person sent.
     * @param int  $public     How many of them are public.
     * @param array{madeAt: string, reason: Reason|null, note: string}|null $block Why the person can send none, or null.
     * @param bool $isReadOnly Whether nothing can be changed at the moment.
     * @param list<array{preset: string, name: string, stars: int, ratedAt: string}> $ratings What the person rated, the newest first.
     * @param string|null $void When the operator voided the person's ratings, or null.
     * @param string $privacy The address of the page that says what is kept.
     */
    public function __construct(
        public Session $session,
        public int $sessions,
        public int $presets,
        public int $public,
        public ?array $block,
        public bool $isReadOnly,
        public array $ratings,
        public ?string $void,
        public string $privacy,
    ) {}

    /** Why the person's ratings do not count, as a sentence. */
    public function voidText(): string
    {
        return $this->void === null ? '' : 'Since ' . substr($this->void, 0, 10) . ' the ratings of this account do not count, because they look as if they were made to raise or lower a score.';
    }

    /** A day as the page writes it, such as "2026-11-24". */
    public function expires(): string
    {
        return gmdate('Y-m-d H:i', $this->session->expiresAt) . ' UTC';
    }

    public function browsers(): string
    {
        return $this->sessions === 1 ? 'this browser' : number_format($this->sessions) . ' browsers';
    }

    public function formToken(): string
    {
        return $this->session->formToken();
    }
}
