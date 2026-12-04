<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Session;
use PresetSite\Catalog\Facts;
use PresetSite\Catalog\Kind;
use PresetSite\Drawings\DrawSeal;
use PresetSite\Submissions\About;
use PresetSite\Submissions\Draft;
use PresetSite\Submissions\SendRefusal;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\Submissions;
use PresetSite\Text\Counted;

/**
 * What the page that takes a preset shows: the text, its checks, how it looks, and the form that sends it.
 */
final readonly class SubmitView
{
    /**
     * @param list<string>          $categories    The categories the draft's kind has.
     * @param list<Submission>      $replaceable   The person's public presets of that kind.
     * @param string                $replaces      The id of the one it replaces, or empty.
     * @param int                   $files         How many files the previews' library holds.
     * @param string                $text          The text that was not taken, to show it again.
     * @param list<string>          $problems      Why it was not taken.
     * @param array<string, string> $aboutProblems What is wrong with the form, by its field.
     * @param int                   $sentToday     How many presets the person sent today.
     * @param bool                  $isNewAccount  Whether the person's GitHub account is younger than 30 days.
     */
    public function __construct(
        private Session $session,
        public ?Draft $draft,
        public array $categories,
        public array $replaceable,
        public string $replaces,
        private int $files,
        private string $text,
        public array $problems,
        private ?About $about,
        public array $aboutProblems,
        public ?SendRefusal $refusal,
        public bool $isReadOnly,
        private int $sentToday = 0,
        private bool $isNewAccount = false,
    ) {}

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    public function login(): string
    {
        return $this->session->person->login;
    }

    /** The text in the box: what was not taken, or the file Import kept. */
    public function text(): string
    {
        return $this->problems === [] && $this->draft !== null ? $this->draft->json : $this->text;
    }

    public function limit(): string
    {
        return intdiv(DrawSeal::MAX_BYTES, 1024) . ' KB';
    }

    /** What the form holds: what was sent before, what the preset it replaces says, or the preset's own name and nothing else. */
    public function about(): About
    {
        $replaced = array_find($this->replaceable, fn(Submission $preset): bool => $preset->id === $this->replaces);

        return $this->about ?? ($replaced === null
            ? new About(mb_substr($this->draft->name ?? '', 0, About::LENGTHS[About::NAME], 'UTF-8'), '', '', '')
            : new About($replaced->name, $replaced->category, $replaced->description, $replaced->words, $replaced->license));
    }

    /**
     * The limits on sending, said before Send for approval from the numbers the refusals use, so nobody learns of them
     * only from a refusal, and how many more can go today once the person has sent one.
     */
    public function limitsText(): string
    {
        $most    = Limit::Submission->most();
        $waiting = $this->isNewAccount
            ? 'while your GitHub account is younger than 30 days, one of yours can wait for approval at a time.'
            : Counted::word(Submissions::MOST_WAITING) . ' of yours can wait for approval at once.';
        $text = 'You can send ' . Counted::of($most, 'preset') . ' a day, and ' . $waiting;
        if ($this->sentToday === 0) {
            return $text;
        }
        $left = $most - $this->sentToday;

        return $text . ' You have sent ' . Counted::of($this->sentToday, 'preset') . ' today, so '
            . ($left > 0 ? Counted::word($left) . ' more can go before midnight UTC.' : 'the next one can go after midnight UTC.');
    }

    /** What is wrong with a field of the form, or empty. */
    public function problem(string $field): string
    {
        return $this->aboutProblems[$field] ?? '';
    }

    /**
     * What the checks found of a preset that is taken.
     *
     * @return list<string>
     */
    public function checks(): array
    {
        if ($this->draft === null) {
            return [];
        }
        $facts  = new FactsView($this->draft->facts(), $this->files, $this->draft->kind);
        $checks = [
            match ($this->draft->kind->value) {
                'column' => 'A column preset',
                'filter' => 'A filter preset',
                'tag_set' => 'A tag set, which holds no connection, link, send, safety policy, or library',
                default  => 'A style preset',
            } . ($this->draft->madeWith === '' ? '' : '. The file says it was made with ' . (str_starts_with($this->draft->madeWith, 'A ') ? lcfirst($this->draft->madeWith) : $this->draft->madeWith)),
            number_format((int) ceil(strlen($this->draft->json) / 1024)) . ' KB, and Import in Tabularr takes every part of it',
            'Its icons come with Tabularr, and its colors can be seen',
            'Nothing in its text is hidden, and no address is in it',
        ];
        $matches = $facts->matchText();
        if ($matches !== '') {
            $checks[] = $matches;
        }

        return $checks;
    }

    /** Whom the file says it is by, as a sentence, or empty. */
    public function saidByText(): string
    {
        $author = $this->draft?->facts()->saidBy ?? '';

        return $author === '' ? '' : 'This file says it is by ' . Facts::quoted($author) . '. Name them in the description if it is based on theirs.';
    }

    /** The columns the preview shows empty, as a sentence, or empty. */
    public function emptyText(): string
    {
        return $this->draft === null ? '' : (new FactsView($this->draft->facts(), $this->files, $this->draft->kind))->emptyText();
    }

    public function hasMarks(): bool
    {
        return $this->draft?->kind->value === 'style';
    }

    /** The height of the draft's preview frame, which is the height its page will give it once it is public. */
    public function previewHeight(): int
    {
        return $this->draft === null ? 0 : FactsView::frameHeight($this->draft->kind === Kind::TagSet, $this->draft->facts()->marks, $this->files);
    }

    public function marksHeight(): int
    {
        return $this->draft === null ? 0 : (new FactsView($this->draft->facts(), $this->files))->marksHeight();
    }
}
