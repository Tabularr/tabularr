<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Catalog\Facts;
use PresetSite\Catalog\Kind;
use PresetSite\Releases\ReleaseResult;
use PresetSite\Reviews\Author;
use PresetSite\Reviews\FileWords;
use PresetSite\Reviews\LineDiff;
use PresetSite\Reviews\Reason;
use PresetSite\Reviews\ReviewRefusal;
use PresetSite\Reviews\Verdict;
use PresetSite\Submissions\About;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\Submissions;
use PresetSite\Submissions\VersionState;

/**
 * What the reviewer's page of one version shows.
 */
final readonly class ReviewVersionView
{
    private FactsView $facts;

    /**
     * @param Submission|null       $public        The public version it would replace.
     * @param Author|null           $author        Its author, or null when the account is gone.
     * @param list<string>          $categories    The categories of its kind.
     * @param int                   $files         How many files the previews' library holds.
     * @param string                $uploaded      The release of the upload.
     * @param array{result: ReleaseResult, notes: list<string>}|null $seen How that release takes it, when an earlier one took it.
     * @param array<string, string> $aboutProblems What is wrong with what visitors would read, by its field.
     * @param string                $problem       What is wrong with a refusal.
     */
    public function __construct(
        public ReviewTabs $tabs,
        private Session $session,
        public Submission $version,
        public ?Submission $public,
        public ?Author $author,
        public array $categories,
        private int $files,
        private string $uploaded,
        private ?array $seen,
        public bool $isReadOnly,
        private ?About $about = null,
        public array $aboutProblems = [],
        public Verdict $verdict = new Verdict(null),
        public string $problem = '',
        public ?ReviewRefusal $refusal = null,
    ) {
        $this->facts = new FactsView($version->facts, $files, $version->kind);
    }

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    public function isWaiting(): bool
    {
        return $this->version->state === VersionState::Waiting;
    }

    public function canRemove(): bool
    {
        return !$this->isReadOnly && $this->version->hasPublic;
    }

    public function removeUrl(): string
    {
        return '/review/' . $this->version->id . '/remove';
    }

    /** What visitors would read, as the reviewer left it. */
    public function about(): About
    {
        return $this->about ?? About::of($this->version);
    }

    public function aboutProblem(string $field): string
    {
        return $this->aboutProblems[$field] ?? '';
    }

    /**
     * The versions whose previews are shown, the public one first.
     *
     * @return list<array{label: string, version: Submission, hasMarks: bool, marksHeight: int}>
     */
    public function previews(): array
    {
        $previews = [];
        foreach ([$this->public, $this->version] as $version) {
            // A version that was refused, removed, or replaced has no drawing any more.
            if ($version !== null && ($version->isPublic || $version->state === VersionState::Waiting)) {
                $previews[] = [
                    'label'       => ($version->isPublic ? 'Public, version ' : 'Waiting, version ') . $version->number,
                    'version'     => $version,
                    'hasMarks'    => $version->kind === Kind::Style,
                    'marksHeight' => (new FactsView($version->facts, $this->files))->marksHeight(),
                ];
            }
        }

        return $previews;
    }

    /**
     * What visitors read that differs from the public version, by its name.
     *
     * @return array<string, array{before: string, after: string}>
     */
    public function changes(): array
    {
        if ($this->public === null) {
            return [];
        }
        $changes = [];
        foreach ([
            'Name'         => [$this->public->name, $this->version->name],
            'Category'     => [$this->public->category, $this->version->category],
            'Description'  => [$this->public->description, $this->version->description],
            'Search words' => [$this->public->words, $this->version->words],
            'License'      => [$this->public->license->label(), $this->version->license->label()],
        ] as $name => [$before, $after]) {
            if ($before !== $after) {
                $changes[$name] = ['before' => $before, 'after' => $after];
            }
        }

        return $changes;
    }

    /**
     * The lines of the file that differ from the public version's, without the ids each import makes up.
     *
     * @return list<array{mark: string, text: string}>
     */
    public function diff(): array
    {
        return $this->public === null ? [] : LineDiff::of(self::lines($this->public->json), self::lines($this->version->json));
    }

    /**
     * What the checks said, and what the upload's release says of it.
     *
     * @return list<array{class: string, text: string}>
     */
    public function checks(): array
    {
        $good   = static fn(string $text): array => ['class' => 'ps-ok', 'text' => $text];
        $look   = static fn(string $text): array => ['class' => 'ps-warn', 'text' => $text];
        $checks = [$good(($this->version->drawnWith === '' ? 'An earlier release' : 'Tabularr ' . $this->version->drawnWith) . ' took every part of it when it was sent, with no hidden character, no address, and no word of two alphabets')];
        $saidBy = $this->version->facts->saidBy;
        if ($saidBy !== '') {
            $checks[] = $look('The file says it is by ' . Facts::quoted($saidBy) . ($this->version->facts->saidLicense === '' ? '' : ', ' . Facts::quoted($this->version->facts->saidLicense)) . '. Nobody checked that, and whoever sent it is its author here');
        }
        if ($this->version->drawnWith !== $this->uploaded) {
            $checks[] = match ($this->seen['result'] ?? null) {
                ReleaseResult::Same    => $good("Tabularr {$this->uploaded} takes every part of it"),
                ReleaseResult::Loses   => $look("Tabularr {$this->uploaded} leaves a part of it out. " . implode(' ', $this->seen['notes'] ?? [])),
                ReleaseResult::Refused => $look("Tabularr {$this->uploaded} refuses it. " . implode(' ', $this->seen['notes'] ?? [])),
                default                => $look("Tabularr {$this->uploaded} has not seen it yet"),
            };
        }
        $checks[] = $good($this->version->madeWith === '' ? 'The file names no version that made it' : 'The file says it was made with ' . $this->version->madeWith);
        foreach ([$this->facts->matchText(), $this->facts->emptyText()] as $text) {
            if ($text !== '') {
                $checks[] = $look($text);
            }
        }

        return $checks;
    }

    /**
     * Every text of the file, by the name of its place.
     *
     * @return array<string, list<string>>
     */
    public function words(): array
    {
        return FileWords::of($this->version->json);
    }

    /**
     * @return list<Reason>
     */
    public function reasons(): array
    {
        return Reason::choices();
    }

    private static function lines(string $json): string
    {
        return json_encode(Submissions::withoutIds(json_decode($json, true, 512)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
