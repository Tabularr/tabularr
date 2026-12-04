<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * Turns WebVTT cue text into SubRip text: the italic, bold, and underline tags stay, the voice,
 * class, language, ruby, and timestamp tags go, and an entity such as `&amp;` becomes its character.
 */
class VttToSrtPolicy implements SubtitleConversionPolicy
{
    /** A WebVTT tag that SubRip has no form of, opening or closing. */
    private const string WEBVTT_TAG = '/<\/?(?:v|c|lang|ruby|rt)(?:[.\s][^>\n]*)?>|<\d{1,4}(?::\d{2}){1,2}\.\d{3}>/i';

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

        foreach ($subtitleFile->getLines() as $line) {
            $text = $line->getText();
            $this->processText($line);
            if ($line->getText() !== $text) {
                $subtitleFile->markModified(SubtitleChangeReason::CueTextRewritten);
            }

        }
        return Result::success();
    }

    /**
     * @param SubtitleLine $line
     * @return void
     */
    private function processText(SubtitleLine $line): void
    {
        $text = preg_replace("/\n+/", "\n", $line->getText()) ?? $line->getText();
        $text = preg_replace(self::WEBVTT_TAG, '', $text) ?? $text;
        $line->setText(mb_trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
