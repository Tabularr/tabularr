<?php

declare(strict_types=1);

namespace FeedbackSite\View;

use FeedbackSite\Form\Field;
use FeedbackSite\Form\Kind;
use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;
use Site\View\SiteUrls;

/** What the form's page shows: the values, the refusal, and the proof of when it was drawn. */
final readonly class FormView
{
    public const string ISSUES = SiteUrls::GITHUB . '/issues';

    public const string SECURITY = SiteUrls::GITHUB . '/security/advisories/new';

    /**
     * @param int $wait How many seconds until the form takes a message again, where the refusal is a limit.
     */
    public function __construct(
        public Submission $values,
        public string $token,
        private int $wait = 0,
        public ?Refusal $refusal = null,
    ) {}

    /** @return list<Kind> */
    public function kinds(): array
    {
        return Kind::cases();
    }

    public function refusalTitle(): string
    {
        return $this->refusal === Refusal::Unavailable && $this->values->message === '' ? 'The form is not working' : 'The message was not sent';
    }

    /** What the person is told, without its last full stop. */
    public function refusalText(): string
    {
        return $this->refusal?->sentence($this->waitText()) ?? '';
    }

    public function isWrong(Field $field): bool
    {
        return $this->refusal?->field() === $field;
    }

    private function waitText(): string
    {
        $hours = max(1, (int) ceil($this->wait / 3600));

        return $hours === 1 ? 'in about an hour' : "in about {$hours} hours";
    }
}
