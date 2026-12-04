<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use SensitiveParameter;

/**
 * A signed-in browser.
 */
final readonly class Session
{
    /** The field every form of a session carries. */
    public const string FORM = 'form';

    /**
     * @param bool $isOperator Whether the person is the one the config file names.
     */
    public function __construct(
        #[SensitiveParameter]
        private string $token,
        public Person $person,
        public int $signedInAt,
        public int $expiresAt,
        public bool $isOperator,
    ) {}

    /** What every form of this session carries, so that only a page of this session can send one. */
    public function formToken(): string
    {
        return hash_hmac('sha256', 'form', $this->token);
    }

    public function accepts(#[SensitiveParameter] string $formToken): bool
    {
        return hash_equals($this->formToken(), $formToken);
    }
}
