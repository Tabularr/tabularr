<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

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
 */
final readonly class NewSubtitleAlerts
{
    /**
     * @param list<NewSubtitleAlert> $alerts What the column shows, in its order: why the row waits again first, when it does.
     * @param string $measured What was measured, the check's tooltip when no alert is shown.
     * @param bool $read Whether the subtitle's cues were read, which a row that says Not read yet was not.
     * @param string $reason The whole sentence of why the row waits again, or empty for a new subtitle.
     */
    private function __construct(
        public array $alerts,
        public string $measured,
        public bool $read,
        public string $reason = '',
    ) {}

    public static function of(NewSubtitleReason $reason, SubtitleRowFacts $facts): self
    {
        $alerts = [];
        $reasonSentence = NewSubtitleRowText::reasonSentence($reason);
        if ($reasonSentence !== '') {
            $alerts[] = new NewSubtitleAlert(NewSubtitleRowText::reasonLabel($reason), $reasonSentence, BadgeTone::Warning);
        }
        $sentences = [];
        $linedUp = '';
        foreach ($facts->facts() as $fact) {
            $sentences[] = $fact['sentence'];
            if ($fact['kind'] === SubtitleRowFacts::CLEAN_KIND || str_starts_with($fact['kind'], SubtitleRowFacts::CHECK_KIND_PREFIX)) {
                if ($fact['warns']) {
                    $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Info);
                }
            } elseif ($fact['warns']) {
                $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Warning, SubtitleSpeed::tryFrom((string) $fact['speed']), $fact['offset']);
            } elseif ($fact['pending']) {
                $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Muted);
            } elseif ($fact['notes']) {
                $alerts[] = new NewSubtitleAlert($fact['label'], $fact['sentence'], BadgeTone::Neutral);
            } elseif ($fact['kind'] === SubtitleRowFacts::COMPARE_KIND) {
                $linedUp = $fact['sentence'];
            }
        }

        return new self(self::withLinedUp($alerts, $linedUp, $reasonSentence !== ''), implode(' ', $sentences), $facts->read, $reasonSentence);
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
     * a row such as one whose subtitle ends late would not say that its lines match another
     * subtitle of the video.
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
                $alerts[$i] = new NewSubtitleAlert($alert->label, $alert->sentence . ' ' . $linedUp, $alert->tone, $alert->speed, $alert->offsetMs);
                break;
            }
        }

        return $alerts;
    }

    /**
     * Whether the column shows the green check, because nothing asks for a look. A plain note,
     * such as a timing comparison that is not sure, shows beside the check.
     */
    public function isQuiet(): bool
    {
        foreach ($this->alerts as $alert) {
            if ($alert->asksForALook()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an alert found the subtitle's timing off from another subtitle of the video, which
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
