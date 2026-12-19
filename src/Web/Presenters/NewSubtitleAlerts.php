<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * What the Alerts column of one New Subtitles row says, which the strip of Edit Subtitles
 * repeats for the row it opened from.
 *
 * Whatever asks for a look is a short label in the warning color, what Tabularr has not
 * measured yet is a label in the muted color, a note such as a timing comparison that is not
 * sure is a label in the neutral color, and what a check of the content found,
 * such as Ads found or Long lines, is a label in the info color, each with its whole sentence in
 * its tooltip and nowhere else. A subtitle with nothing to say shows a check, whose tooltip holds
 * what was measured. The labels and sentences are {@see SubtitleRowFacts}'s and
 * {@see NewSubtitleRowText}'s own words, and every label follows CODING_STANDARDS "Alert labels".
 *
 * Each alert names the step of Edit Subtitles that fixes what it found, through {@see stepOf()}:
 * Basic Sync for the timing, Label for the language and for a subtitle that may be forced, Clean
 * for ads, and Fix for long lines and text errors. An alert that no step fixes, such as Not read
 * yet, File replaced, or Lines missing, names none.
 *
 * What a check against the speech of the video found is one more alert, marked with a wave, which
 * opens Sync to Audio: a change to write in the warning color, and a check that could not line
 * the lines up as a note in the neutral color, which takes the green check away, because such a
 * check confirmed nothing. It stands after the timing alerts and before the others, in the order
 * the Alerts filter lists the kinds. A subtitle the speech found in sync says so in the check's
 * tooltip. A check that waits shows no alert, because the row says that it waits, but it takes
 * the green check away, because it may still find a change. A check that found no change shows
 * none beside May be forced, which already says that the subtitle has too few lines.
 *
 * A row that no check against the audio has checked shows Audio not checked, a label in the
 * muted color whose tooltip says why, in place of the green check, because the green check says
 * that every check ran and found nothing, the check against the audio included.
 *
 * Where two or three of the checks of the timing, the end of the last cue, the comparison with
 * a track inside the video, and the check against the audio, find the same speed change, the row shows
 * it once, as {@see withSameSpeedShared()} draws it, and the Alerts filter still finds the row
 * under each kind of check that found it.
 */
final readonly class NewSubtitleAlerts
{
    /** The check of the end of the last cue against the length of the video. */
    private const string BY_LENGTH = 'length';

    /** The comparison with a track inside the video. */
    private const string BY_COMPARISON = 'comparison';

    /** The check against the audio of the video. */
    private const string BY_SPEECH = 'speech';

    /**
     * @param list<NewSubtitleAlert> $alerts What the column shows, in its order: why the row waits again first, when it does.
     * @param string $measured What was measured, the check's tooltip when no alert is shown.
     * @param bool $read Whether the subtitle's cues were read, which a row that says Not read yet was not.
     * @param string $reason The whole sentence of why the row waits again, or empty for a new subtitle.
     * @param int $kinds The kinds of alert the row shows, as the bits {@see NewSubtitleAlertKind::maskOf()} gives, which the Alerts filter finds the row by.
     * @param bool $speechWaits Whether the row's check against the audio waits, which keeps the green check away.
     */
    private function __construct(
        public array $alerts,
        public string $measured,
        public bool $read,
        public string $reason = '',
        public int $kinds = 0,
        public bool $speechWaits = false,
    ) {}

    /** The label of a row that no check against the audio has checked yet. */
    public const string AUDIO_NOT_CHECKED = 'Audio not checked';

    /**
     * @param SpeechCheckSetting $setting Check New Subtitles Against the Audio, which says why a row has no check against the audio
     * @param bool $checkable Whether Tabularr can check the subtitle against the audio, which it cannot for a subtitle whose line times it cannot read
     * @param bool $hasVideo Whether the library holds a video for the subtitle, without which nothing can check it against the audio
     */
    public static function of(NewSubtitleReason $reason, SubtitleRowFacts $facts, ?SpeechCheck $speech = null, SpeechCheckSetting $setting = SpeechCheckSetting::EveryNewSubtitle, bool $checkable = true, bool $hasVideo = true): self
    {
        $alerts = [];
        $reasonSentence = NewSubtitleRowText::reasonSentence($reason);
        if ($reasonSentence !== '') {
            $alerts[] = new NewSubtitleAlert(NewSubtitleRowText::reasonLabel($reason), $reasonSentence, BadgeTone::Warning, step: $reason === NewSubtitleReason::SubtitleReplaced ? null : SubtitleAction::Sync);
        }
        $sentences = [];
        $linedUp = '';
        // The check that found each timing and speech alert, by the alert's place in the list,
        // so alerts that name the same speed change can share one chip.
        $foundBy = [];
        $kind = $speech?->kind();
        $speechAlert = $speech !== null && $kind !== null && NewSubtitleAlertKind::speechShows($facts, $speech)
            ? new NewSubtitleAlert(SpeechCheckWords::label($speech), self::speechSentence($speech), $kind->hasChange() ? BadgeTone::Warning : BadgeTone::Neutral, step: SubtitleAction::SpeechSync, speech: true)
            : null;
        foreach ($facts->facts() as $fact) {
            $sentences[] = $fact['sentence'];
            // The speech alert stands with the timing alerts, before the alerts about the lines
            // and the text, in the order the Alerts filter lists the kinds.
            if ($speechAlert !== null && !self::isTiming($fact['kind'])) {
                $foundBy[count($alerts)] = self::BY_SPEECH;
                $alerts[] = $speechAlert;
                $speechAlert = null;
            }
            $step = $fact['pending'] ? null : self::stepOf($fact['kind']);
            if ($fact['kind'] === SubtitleRowFacts::CLEAN_KIND || str_starts_with($fact['kind'], SubtitleRowFacts::CHECK_KIND_PREFIX)) {
                if ($fact['warns']) {
                    $check = str_starts_with($fact['kind'], SubtitleRowFacts::CHECK_KIND_PREFIX)
                        ? SubtitleContentCheck::tryFrom(substr($fact['kind'], strlen(SubtitleRowFacts::CHECK_KIND_PREFIX)))
                        : null;
                    // The strip of Edit Subtitles words the sentence without the dialog's name.
                    $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Info, step: $step, check: $check, inEditSubtitles: $facts->sentenceInEditSubtitles($fact['kind']));
                }
            } elseif ($fact['warns']) {
                if (self::isTiming($fact['kind'])) {
                    $foundBy[count($alerts)] = $fact['kind'] === SubtitleRowFacts::COMPARE_KIND ? self::BY_COMPARISON : self::BY_LENGTH;
                }
                $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Warning, SubtitleSpeed::tryFrom((string) $fact['speed']), $fact['offset'], $step, labelValues: self::labelValuesOf($fact['kind'], $facts), inEditSubtitles: $facts->sentenceInEditSubtitles($fact['kind']));
            } elseif ($fact['pending']) {
                $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Muted);
            } elseif ($fact['notes']) {
                // A note fixes nothing unless it is about the language, which Label sets.
                $alerts[] = $fact['kind'] === SubtitleRowFacts::LANGUAGE_KIND
                    ? new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Neutral, step: $step, labelValues: self::labelValuesOf($fact['kind'], $facts))
                    : new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Neutral);
            } elseif ($fact['kind'] === SubtitleRowFacts::COMPARE_KIND) {
                $linedUp = $fact['sentence'];
            }
        }
        if ($speechAlert !== null) {
            $foundBy[count($alerts)] = self::BY_SPEECH;
            $alerts[] = $speechAlert;
        }
        // A row that the audio has not checked says so in place of the green check, which says
        // that every check ran and found nothing. A row not read yet says that already, and a
        // check that waits shows that it waits.
        $notChecked = $speech === null && $facts->read
            ? new NewSubtitleAlert(self::AUDIO_NOT_CHECKED, self::notCheckedSentence($setting, $checkable, $hasVideo), BadgeTone::Muted, speech: true)
            : null;
        $alerts = self::withSameSpeedShared($alerts, $foundBy, $facts, $speech);
        if ($speech !== null && $kind !== null && $kind !== SpeechCheckKind::Waiting) {
            $sentences[] = self::speechSentence($speech);
        }

        if ($notChecked !== null) {
            $alerts[] = $notChecked;
        }
        $alerts = self::withLinedUp($alerts, $linedUp, $reasonSentence !== '');

        return new self($alerts, implode(' ', $sentences), $facts->read, $reasonSentence, NewSubtitleAlertKind::maskOf($reason, $facts, $speech), $kind === SpeechCheckKind::Waiting);
    }

    /**
     * What the check against the audio found, and, for a subtitle it found in sync, that Sync to
     * Audio leaves lines less than a quarter of a second early as they are, which the person reads
     * before opening it.
     */
    private static function speechSentence(SpeechCheck $speech): string
    {
        return trim(SpeechCheckWords::sentence($speech) . ' ' . SpeechCheckWords::syncLeavesIt($speech));
    }

    /**
     * The alerts with every set of timing and speech alerts that name the same speed change, such
     * as Speed 23.976 to 25 from the end of the last cue, the comparison, and the audio, drawn as
     * one alert where the first of them stands. Its tooltip names each check that found the
     * change in one sentence. It opens the step the first check that is not the audio's opens,
     * which is Basic Sync, with the speed and offset of the first of them that fills one in, and
     * it keeps Sync to Audio among its steps when the audio found the change, so Review marks
     * both. Alerts that name different changes keep a chip each.
     *
     * @param list<NewSubtitleAlert> $alerts
     * @param array<int, string> $foundBy the check that found each timing and speech alert, by its place in `$alerts`
     * @return list<NewSubtitleAlert>
     */
    private static function withSameSpeedShared(array $alerts, array $foundBy, SubtitleRowFacts $facts, ?SpeechCheck $speech): array
    {
        $bySpeed = [];
        foreach ($foundBy as $i => $check) {
            $speed = self::speedNamedBy($alerts[$i]);
            if ($speed !== null) {
                $bySpeed[$speed->value][] = $i;
            }
        }
        foreach ($bySpeed as $value => $places) {
            if (count($places) < 2) {
                continue;
            }
            $rates = SubtitleSpeed::from($value)->rates() ?? ['', ''];
            $checks = [];
            $step = null;
            $steps = [];
            $sync = null;
            foreach ($places as $i) {
                $alert = $alerts[$i];
                $checks[] = match ($foundBy[$i]) {
                    self::BY_LENGTH => 'where its last cue ends',
                    self::BY_COMPARISON => 'a comparison with ' . ($facts->comparison->referenceName ?? 'the subtitle track inside the video'),
                    default => 'a check against the speech in ' . ($speech === null ? 'the audio' : SpeechCheckWords::audio($speech)),
                };
                if ($foundBy[$i] !== self::BY_SPEECH) {
                    $step ??= $alert->step;
                }
                if ($alert->step !== null) {
                    $steps[] = $alert->step;
                }
                if ($sync === null && $alert->opensBasicSync()) {
                    $sync = $alert;
                }
            }
            $also = array_values(array_unique(array_filter($steps, static fn(SubtitleAction $other): bool => $other !== $step), SORT_REGULAR));
            $sentence = (count($checks) === 2 ? 'Two' : 'Three') . ' checks find that this subtitle was timed for ' . $rates[0] . ' frames per second while the video runs at ' . $rates[1] . ': ' . ListWords::joined($checks) . '.';
            $alerts[$places[0]] = new NewSubtitleAlert($alerts[$places[0]]->label, $sentence, BadgeTone::Warning, $sync?->speed, $sync?->offsetMs, $step, alsoSteps: $also);
            foreach (array_slice($places, 1) as $i) {
                unset($alerts[$i]);
            }
        }

        return array_values($alerts);
    }

    /** The speed change a warning alert's label names, as Speed 23.976 to 25 names 23.976 to 25, or null for any other alert. */
    private static function speedNamedBy(NewSubtitleAlert $alert): ?SubtitleSpeed
    {
        if ($alert->tone !== BadgeTone::Warning) {
            return null;
        }
        foreach (SubtitleSpeed::cases() as $speed) {
            if ($speed->rates() !== null && $alert->label === 'Speed ' . $speed->label()) {
                return $speed;
            }
        }

        return null;
    }

    /**
     * Why no check against the audio has checked the subtitle, in one sentence: it cannot be
     * checked, or Check New Subtitles Against the Audio is Off or When Asked, or Tabularr has not
     * come to it yet.
     */
    private static function notCheckedSentence(SpeechCheckSetting $setting, bool $checkable, bool $hasVideo): string
    {
        if (!$hasVideo) {
            return 'Tabularr cannot check this subtitle against the audio, because the library holds no video for it.';
        }
        if (!$checkable) {
            return 'Tabularr cannot check this subtitle against the audio, because it cannot read when the lines of this subtitle show.';
        }

        return match ($setting) {
            SpeechCheckSetting::Off => NameMark::fromStars('Tabularr does not check new subtitles against the audio, because *Check New Subtitles Against the Audio* is *Off*.'),
            SpeechCheckSetting::WhenAsked => NameMark::fromStars('Tabularr checks a subtitle against the audio when you ask, because *Check New Subtitles Against the Audio* is When Asked.'),
            SpeechCheckSetting::EveryNewSubtitle => 'Tabularr has not checked this subtitle against the audio yet, and checks it in the background.',
        };
    }

    /** Whether a fact of the kind is about the timing: the timing against the video, or a comparison with a track inside it. */
    private static function isTiming(string $kind): bool
    {
        return $kind === SubtitleRowFacts::COMPARE_KIND || SubtitleTimingKind::tryFrom($kind) !== null;
    }

    /**
     * The step of Edit Subtitles that fixes what a fact of the kind found, or null when none does:
     * Clean removes ads, Fix wraps long lines and repairs text errors, Label sets the language
     * tag, and Basic Sync moves the cues of a subtitle whose timing does not fit its video. A
     * subtitle with no cues, or one whose cues cannot be read, has nothing a step can fix.
     */
    private static function stepOf(string $kind): ?SubtitleAction
    {
        return match ($kind) {
            SubtitleRowFacts::CLEAN_KIND => SubtitleAction::Clean,
            SubtitleRowFacts::CHECK_KIND_PREFIX . SubtitleContentCheck::LongLines->value,
            SubtitleRowFacts::CHECK_KIND_PREFIX . SubtitleContentCheck::TextErrors->value => SubtitleAction::Fix,
            SubtitleRowFacts::LANGUAGE_KIND,
            SubtitleRowFacts::FORCED_KIND => SubtitleAction::Label,
            SubtitleRowFacts::COMPARE_KIND,
            SubtitleTimingKind::EndsAfterVideo->value,
            SubtitleTimingKind::StartsAfterVideo->value,
            SubtitleTimingKind::EndsEarly->value => SubtitleAction::Sync,
            default => null,
        };
    }

    /**
     * The values Label's row of the subtitle opens with from an alert of the kind: the language
     * the text reads as for a language alert, and the Forced role for May be forced, or none.
     *
     * @return array<string, string>
     */
    private static function labelValuesOf(string $kind, SubtitleRowFacts $facts): array
    {
        $code = $facts->language->readsAsCode ?? '';

        return match (true) {
            $kind === SubtitleRowFacts::LANGUAGE_KIND && preg_match('/^[a-z]{2}$/', $code) === 1 => ['language' => $code],
            $kind === SubtitleRowFacts::FORCED_KIND => ['role' => 'forced'],
            default => [],
        };
    }

    /**
     * Every step that fixes one of the alerts, once each, in the order the bar of Edit Subtitles
     * lists its steps, which Review marks there.
     *
     * @return list<SubtitleAction>
     */
    public function steps(): array
    {
        $named = [];
        foreach ($this->alerts as $alert) {
            $named = [...$named, $alert->step, ...$alert->alsoSteps];
        }

        return array_values(array_filter(SubtitleAction::cases(), static fn(SubtitleAction $action): bool => in_array($action, $named, true)));
    }

    /**
     * The alerts the strip of Edit Subtitles shows as labels: whatever asks for a look, without
     * the alert of why the row waits again, which the strip writes as its sentence.
     *
     * @return list<NewSubtitleAlert>
     */
    public function asking(): array
    {
        $alerts = $this->reason === '' ? $this->alerts : array_slice($this->alerts, 1);

        return array_values(array_filter($alerts, static fn(NewSubtitleAlert $alert): bool => $alert->asksForALook()));
    }

    /**
     * The alerts with the sentence of a timing comparison that lined the subtitle up added to the
     * tooltip of the first alert that asks for a look. That sentence is no alert of its own and
     * lives in the green check's tooltip, which a row with an alert does not show, so without this
     * a row such as one whose subtitle ends late would not say that its lines match a
     * track inside the video.
     *
     * @param list<NewSubtitleAlert> $alerts
     * @param bool $leadsWithReason whether the first alert says why the row waits again, whose sentence stays as it is
     * @return list<NewSubtitleAlert>
     */
    private static function withLinedUp(array $alerts, string $linedUp, bool $leadsWithReason): array
    {
        if ($linedUp === '') {
            return $alerts;
        }
        foreach ($alerts as $i => $alert) {
            if ($i === 0 && $leadsWithReason) {
                continue;
            }
            if ($alert->asksForALook()) {
                $alerts[$i] = new NewSubtitleAlert($alert->label, $alert->sentence . ' ' . $linedUp, $alert->tone, $alert->speed, $alert->offsetMs, $alert->step, $alert->speech, $alert->check, $alert->labelValues, $alert->inEditSubtitles === null ? null : $alert->inEditSubtitles . ' ' . $linedUp, $alert->alsoSteps);
                break;
            }
        }

        return $alerts;
    }

    /**
     * Whether the column shows the green check, because nothing asks for a look. A plain note,
     * such as a timing comparison that is not sure, shows beside the check, but a note of a check
     * against the speech does not, because a check that could not line the lines up confirmed
     * nothing, and neither does a check that waits, because it may still find a change.
     */
    public function isQuiet(): bool
    {
        if ($this->speechWaits) {
            return false;
        }
        foreach ($this->alerts as $alert) {
            if ($alert->asksForALook() || $alert->speech) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an alert found the subtitle's timing off from a track inside the video, which
     * opens Basic Sync, so the row also offers to ask the subtitle manager to sync it.
     */
    public function opensBasicSync(): bool
    {
        foreach ($this->alerts as $alert) {
            if ($alert->opensBasicSync()) {
                return true;
            }
        }

        return false;
    }
}
