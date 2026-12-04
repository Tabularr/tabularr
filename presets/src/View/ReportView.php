<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\CommunityPages;
use PresetSite\Reports\Report;
use PresetSite\Reports\ReportReason;

/**
 * What the page shows that reports a preset.
 */
final readonly class ReportView
{
    /**
     * @param string $id      The preset's id.
     * @param string $name    Its name.
     * @param string $problem What is wrong with the report that was sent, or empty.
     * @param string $privacy The address of the page that says what is kept.
     */
    public function __construct(
        private string $id,
        public string $name,
        public Report $report,
        public string $problem,
        public string $privacy,
        private ?Session $session,
        public bool $isReadOnly,
    ) {}

    public function url(): string
    {
        return CommunityPages::REPORT . $this->id;
    }

    public function back(): string
    {
        return '/p/' . $this->id;
    }

    public function formToken(): string
    {
        return $this->session === null ? '' : $this->session->formToken();
    }

    /**
     * @return list<ReportReason>
     */
    public function reasons(): array
    {
        return ReportReason::cases();
    }
}
