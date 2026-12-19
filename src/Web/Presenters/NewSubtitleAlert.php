<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DurationFormatter;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * One alert in the Alerts column of New Subtitles: a short label in its tone, with its whole
 * sentence in the label's tooltip. A frame rate alert carries the Basic Sync speed that its
 * button opens Edit Subtitles with, and a timing comparison's alert the offset as well.
 *
 * An alert that a step of Edit Subtitles fixes names that step, such as Fix for Long lines, so a
 * click on the alert opens the dialog on the step and Review marks it in the dialog's bar. An
 * alert of a content check names the check, and Fix opens from Text errors or Long lines with
 * only the options that repair what the check counts, which
 * {@see SubtitleFixChecks::fixOptionsFor()} names. An alert that
 * opens Label may name the values its subtitle's row opens with, as a detected language sets the
 * row's language and May be forced its role, which nothing writes until Apply.
 */
final readonly class NewSubtitleAlert
{
    /**
     * @param int|null $offsetMs the Basic Sync offset the button fills in, in milliseconds, or null
     * @param SubtitleAction|null $step the step of Edit Subtitles that fixes what the alert found, or null when none does
     * @param bool $speech whether a check against the speech of the video found it, which the alert marks with a wave
     * @param SubtitleContentCheck|null $check the content check that found it, or null for an alert of another kind
     * @param array<string, string> $labelValues the values of Label's row of the subtitle that Label opens with, by field, such as language
     * @param string|null $inEditSubtitles the sentence as the strip of Edit Subtitles words it, which names no dialog, or null when it is the same sentence
     * @param list<SubtitleAction> $alsoSteps the other steps that fix what the alert found, when several checks found it, such as Sync to Audio for a speed the audio found too, which Review marks with `$step`
     */
    public function __construct(
        public string $label,
        public string $sentence,
        public BadgeTone $tone,
        public ?SubtitleSpeed $speed = null,
        public ?int $offsetMs = null,
        public ?SubtitleAction $step = null,
        public bool $speech = false,
        public ?SubtitleContentCheck $check = null,
        public array $labelValues = [],
        public ?string $inEditSubtitles = null,
        public array $alsoSteps = [],
    ) {}

    /**
     * The whole sentence for the strip of Edit Subtitles, which never names Edit Subtitles, because
     * the person is in it already, as Ads found's "Clean removes it." does.
     */
    public function sentenceInEditSubtitles(): string
    {
        return $this->inEditSubtitles ?? $this->sentence;
    }

    /**
     * The options the step opens with, which only Fix from Text errors sets, or none when the step
     * opens with its preset.
     *
     * @return array<string, mixed>
     */
    public function stepOptions(): array
    {
        return $this->step === SubtitleAction::Fix ? SubtitleFixChecks::fixOptionsFor($this->check) : [];
    }

    /** The sentence a click on the alert ends its tooltip with, which names the step it opens, or empty when no step fixes it. */
    public function stepSentence(): string
    {
        return $this->step === null ? '' : 'Click the alert to open ' . $this->step->label() . NameMark::fromStars(' in *Edit Subtitles*.');
    }

    /**
     * The same sentence for the alert in the strip of Edit Subtitles, which names only the step,
     * because the person is in Edit Subtitles already.
     */
    public function stepSentenceInEditSubtitles(): string
    {
        return $this->step === null ? '' : 'Click the alert to open ' . $this->step->label() . '.';
    }

    /**
     * Whether the alert is a check against the speech that found nothing to change, such as No
     * sync found, which the row of New Subtitles draws faded, because there is nothing to do and
     * the alert must not read as the Sync to Audio button of a row whose check found a change.
     * Such a check is the speech alert in the neutral color, as `NewSubtitleAlerts::of()` tones it.
     */
    public function isQuietSpeech(): bool
    {
        return $this->speech && $this->tone === BadgeTone::Neutral;
    }

    /** Whether the alert asks for a look, which every alert but a plain note in the neutral color does. */
    public function asksForALook(): bool
    {
        return $this->tone !== BadgeTone::Neutral;
    }

    /** Whether the alert has a Basic Sync button, which a speed or an offset gives it. */
    public function opensBasicSync(): bool
    {
        return $this->speed !== null || $this->offsetMs !== null;
    }

    /** What the alert's Basic Sync button says it does, a whole sentence for its tooltip. */
    public function basicSyncTooltip(): string
    {
        if ($this->offsetMs === null && $this->speed !== null) {
            return NameMark::fromStars('Open *Edit Subtitles* on *Basic Sync* with the speed ') . $this->speed->label() . ' chosen.';
        }
        $offset = $this->offsetMs === null || $this->offsetMs === 0 ? '' : 'the lines moved ' . DurationFormatter::offsetWords($this->offsetMs) . ($this->offsetMs < 0 ? ' earlier' : ' later');
        $speed = $this->speed === null || $this->speed === SubtitleSpeed::None ? '' : 'the speed ' . $this->speed->label();
        $filled = implode(' and ', array_filter([$speed, $offset], static fn(string $part): bool => $part !== ''));

        return NameMark::fromStars('Open *Edit Subtitles* on *Basic Sync* with ') . ($filled === '' ? 'no change' : $filled) . ' filled in.';
    }
}
