<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Kind;
use PresetSite\Releases\ReleaseResult;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\VersionState;

/**
 * What the page of one of a person's own presets shows.
 */
final readonly class YourPresetView
{
    private FactsView $facts;

    /**
     * @param list<Submission> $versions Every version of it, the newest first.
     * @param array{result: ReleaseResult, notes: list<string>}|null $less How the release takes the public one, when not as it was.
     */
    public function __construct(
        public Submission $preset,
        public array $versions,
        public ?array $less,
        private Session $session,
        private Catalog $catalog,
        public bool $isReadOnly,
    ) {
        $this->facts = new FactsView($preset->facts, $catalog->files, $preset->kind);
    }

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    /** The version of Tabularr that drew the preview, with the app's name. */
    public function drawnWith(): string
    {
        return 'Tabularr ' . ($this->preset->drawnWith === '' ? $this->catalog->version : $this->preset->drawnWith);
    }

    /** Whether there is a drawing of it. A version that was refused, removed, or replaced has none. */
    public function isDrawn(): bool
    {
        return $this->preset->isPublic || $this->preset->state === VersionState::Waiting;
    }

    public function canWithdraw(): bool
    {
        return !$this->isReadOnly && in_array($this->preset->state, [VersionState::Waiting, VersionState::Refused], true);
    }

    /** Whether a new version of it can be sent: something of it is public, and none waits. */
    public function canReplace(): bool
    {
        return !$this->isReadOnly && $this->preset->hasPublic && !array_any($this->versions, static fn(Submission $version): bool => $version->state === VersionState::Waiting);
    }

    public function canDelete(): bool
    {
        return !$this->isReadOnly && array_any($this->versions, static fn(Submission $version): bool => $version->state === VersionState::Approved || $version->state === VersionState::Removed);
    }

    /** What became of it, with the reviewer's reason, or empty while it waits. */
    public function decision(): string
    {
        return match ($this->preset->state) {
            VersionState::Waiting  => '',
            VersionState::Approved => $this->preset->edited === [] ? '' : 'It was approved with edits: ' . implode(', ', $this->preset->edited) . '.',
            VersionState::Refused  => 'It was refused. ' . $this->preset->reason?->sentence(),
            VersionState::Removed  => 'It was removed. ' . $this->preset->reason?->sentence(),
        };
    }

    public function isStyle(): bool
    {
        return $this->preset->kind === Kind::Style;
    }

    public function matchText(): string
    {
        return $this->facts->matchText();
    }

    public function emptyText(): string
    {
        return $this->facts->emptyText();
    }

    public function marksHeight(): int
    {
        return $this->facts->marksHeight();
    }

    public function sent(): string
    {
        return $this->preset->sent();
    }
}
