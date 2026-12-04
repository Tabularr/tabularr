<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;

class AssToSrtPolicy implements SubtitleConversionPolicy
{
    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<null>
     * @phpstan-assert !empty $subtitleFile->getLines()
     */
    #[\Override]
    public function convertTextLines(SubtitleFile $subtitleFile): Result
    {
        if (empty($subtitleFile->getLines())) {
            return Result::parsingFailure("No dialogues found to convert.");
        }

        $this->dropCommentEvents($subtitleFile);
        if ($subtitleFile->getLines() === []) {
            return Result::parsingFailure("No dialogues found to convert.");
        }
        $this->mergeDuplicateTimes($subtitleFile);

        $styles = AssStyleSheet::fromHeader($subtitleFile->getHeader());
        foreach ($subtitleFile->getLines() as $line) {
            $text = $line->getText();
            $line->setText($this->processText($line->getText(), $styles, $line->getStyle()));
            if ($line->getText() !== $text) {
                $subtitleFile->markModified(SubtitleChangeReason::CueTextRewritten);
            }
        }
        // An event that held only a drawing or override tags has no words left to show.
        $subtitleFile->setLines(array_values(array_filter(
            $subtitleFile->getLines(),
            static fn($line): bool => $line->getText() !== '',
        )));

        $this->stripFontTags($subtitleFile);
        $this->stripReturnTags($subtitleFile);
        return Result::success();
    }

    /**
     * A `Comment:` event is an authoring note, such as a chapter name, that no player shows.
     * An SRT cue has no comment form, so the note would become text on screen.
     */
    private function dropCommentEvents(SubtitleFile $subtitleFile): void
    {
        $kept = array_values(array_filter(
            $subtitleFile->getLines(),
            static fn($line): bool => !str_starts_with(ltrim($line->getFullLine()), 'Comment:'),
        ));
        if (count($kept) !== count($subtitleFile->getLines())) {
            $subtitleFile->setLines($kept);
            $subtitleFile->markModified(SubtitleChangeReason::CueTextRewritten);
        }
    }

    // ASS needs this because of effects, where text is animated repeatedly.

    /**
     * @param SubtitleFile $subtitleFile
     * @return void
     */
    private function mergeDuplicateTimes(SubtitleFile $subtitleFile): void
    {
        if (empty($subtitleFile->getLines())) {
            return;
        }

        $merged = [];
        $lines = $subtitleFile->getLines();
        $current = $lines[0];

        for ($i = 1, $iMax = count($lines); $i < $iMax; $i++) {

            $next = $lines[$i];
            $currentText = preg_replace('/\{[^}]*}/m', '', $current->getText());
            $nextText = preg_replace('/\{[^}]*}/m', '', $next->getText());

            if ($currentText === $nextText && $current->getEndTime() === $next->getStartTime()) {
                $current->setEndTime($next->getEndTime());
                $current->setOriginalEndTime($next->getOriginalEndTime());
                $subtitleFile->markModified(SubtitleChangeReason::DuplicateCuesMerged);
            } else {
                $merged[] = $current;
                $current = $next;
            }

        }
        $merged[] = $current;
        $subtitleFile->setLines($merged);
    }

    /**
     * @param string $text
     * @return string
     */
    private function processText(string $text, AssStyleSheet $styles, string $styleName): string
    {
        $text = str_replace('\N', "\n", $text);
        // `\h` is ASS's hard space. SRT has no escape for it, so a player would print it,
        // and a run of them is typesetting that one space stands for.
        $text = preg_replace('/(?:\\\\h)+/', ' ', $text) ?? $text;
        $text = str_replace("''", "'", $text);

        $text = $this->processFormatting($text, $styles, $styleName);
        return mb_trim(preg_replace("/\n+/m", "\n", $text) ?? $text);
    }

    /**
     * Rewrites override blocks as SRT markup. A run starts in its event's style, so italics
     * and a top alignment set by a style survive as well as inline ones. The first
     * alignment tag of an event wins, as in libass. Text drawn in `\p` mode is a vector
     * shape rather than words, so it is dropped.
     */
    private function processFormatting(string $text, AssStyleSheet $styles, string $styleName): string
    {
        $result = '';
        $base = $styles->get($styleName);
        $inItalics = $base['italic'];
        $inBold = false;
        $top = $base['top'];
        $alignmentSet = false;
        $drawing = false;

        foreach (AssOverrideBlocks::parts($text) as $partData) {
            $part = $partData['text'];
            if ($partData['block'] !== null) {
                foreach (explode('\\', $partData['block']) as $tag) {
                    if (preg_match('/^an(\d)$/', $tag, $m) || preg_match('/^a(\d+)$/', $tag, $m)) {
                        if (!$alignmentSet) {
                            $top = str_starts_with($tag, 'an')
                                ? AssStyleSheet::isTopNumpad((int) $m[1])
                                : AssStyleSheet::isTopLegacy((int) $m[1]);
                            $alignmentSet = true;
                        }
                    } elseif (preg_match('/^i(\d+)$/', $tag, $m)) {
                        $inItalics = $m[1] !== '0';
                    } elseif (preg_match('/^b(\d+)$/', $tag, $m)) {
                        $inBold = $m[1] !== '0';
                    } elseif (preg_match('/^p(\d+)$/', $tag, $m)) {
                        $drawing = $m[1] !== '0';
                    } elseif (preg_match('/^r(.*)$/', $tag, $m)) {
                        $reset = $styles->get(trim($m[1]) === '' ? $styleName : trim($m[1]));
                        $inItalics = $reset['italic'];
                        $inBold = false;
                    }
                }
            } elseif (!$drawing) {
                $result .= ($inItalics ? '<i>' : '') . ($inBold ? '<b>' : '') . $part
                    . ($inBold ? '</b>' : '') . ($inItalics ? '</i>' : '');
            }
        }
        $result = mb_trim($result);

        return ($top && $result !== '' ? '{\an8}' : '') . $result;
    }


    /**
     * @param SubtitleFile $subtitleFile
     * @param string $regex
     * @param string $replacement
     * @return void
     */
    private function stripFromSrt(SubtitleFile $subtitleFile, string $regex, string $replacement = ''): void
    {
        foreach ($subtitleFile->getLines() as $line) {
            $line->setText(preg_replace($regex, $replacement, $line->getText()) ?? '');
        }
    }

    /**
     * @param SubtitleFile $subtitleFile
     * @return void
     */
    private function stripFontTags(SubtitleFile $subtitleFile): void
    {
        $this->stripFromSrt($subtitleFile, '/<font[^>]*>|<\/font>/im');
    }

    /**
     * @param SubtitleFile $subtitleFile
     * @return void
     */
    private function stripReturnTags(SubtitleFile $subtitleFile): void
    {
        $this->stripFromSrt($subtitleFile, '/\\\\r\\\\n/im', "\n");
    }
}
