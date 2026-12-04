<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Reports\ReportedPreset;
use PresetSite\Reviews\ReviewRefusal;

/**
 * What the reviewer's page of reports shows.
 */
final readonly class ReviewReportsView
{
    /**
     * @param list<ReportedPreset>                                $presets The one that waits longest first.
     * @param list<array{id: string, number: int, name: string}> $fine    The presets reports do not hide.
     */
    public function __construct(
        public ReviewTabs $tabs,
        private Session $session,
        public array $presets,
        public array $fine,
        public ?ReviewRefusal $refusal,
        public bool $isReadOnly,
    ) {}

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    public function dismissUrl(string $id): string
    {
        return ReviewTabs::REPORTS . '/' . $id . '/dismiss';
    }

    public function notFineUrl(string $id): string
    {
        return ReviewTabs::REPORTS . '/' . $id . '/not-fine';
    }
}
