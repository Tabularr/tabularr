<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplySelection;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Brings what an open Edit Subtitles dialog sends to the files as they are now, before step 2 is
 * drawn and before an Apply starts.
 *
 * A run can write a video again, or a program a subtitle file, while the dialog is open. An edit
 * belongs to the text the person saw, which the request names. Where that text is still there, as
 * in a track the run left alone, the edit is dated by the new file and saves into it. Where another
 * text is there, or none, the edit is lost: it is taken out of the request and named, and the page
 * shows it to the person to copy. A choice about a cue, such as Keep, stays, because it names its
 * cue and does nothing where that cue is gone.
 */
final readonly class SubtitleEditFit
{
    /** What an Apply answers while a track of a new video is not read yet, so nobody knows whether its edit fits. */
    public const string BEING_READ = 'The video was replaced, and its subtitles are still being read. Apply again once they are.';

    public function __construct(
        private SubtitleStepTextReader $textReader,
        private SubtitleStepPresenter  $names,
    ) {}

    /**
     * The request for the files as they are now, with each subtitle under the key it has now and the
     * edits that fit none of them taken out. `renamed` names the new key of each subtitle that has one,
     * by the key the page sent, and `waits` says that an edit's text is still being read out of its video.
     *
     * @param bool $applies Whether the request starts the tasks. A step that is only drawn previews
     *     a changed subtitle again, so nothing dates it.
     * @return array{request: SubtitleApplyRequest, lost: list<array{key: string, reason: string}>, waits: bool, renamed: array<string, string>}
     */
    public function bring(SubtitleApplyRequest $request, SubtitleInventory $inventory, bool $applies): array
    {
        $videos = [];
        foreach ($inventory->videos as $video) {
            $videos[$video->videoId] = $video;
        }
        $selections = $lost = $renamed = [];
        $waits = false;
        foreach ($request->selections as $sent) {
            $selection = $sent->withKey($inventory->keyNow($sent->key));
            if ($selection->key !== $sent->key) {
                $renamed[$sent->key] = $selection->key;
            }
            $source = $inventory->find($selection->key);
            $video = $source === null ? null : ($videos[$source->videoId] ?? null);
            if ($source === null || $video === null) {
                if ($selection->holdsEdits()) {
                    $lost[] = ['key' => $selection->key, 'reason' => SubtitleStepPresenter::nameOfKey($selection->key) . ' is gone, so Tabularr cannot save your edits to it.'];
                }
                $selections[] = $selection->withoutEdits();
                continue;
            }
            $held = $selection->holdsEdits();
            // The size and the time tell a video's tracks, whose text is kept under them, and not a small
            // file's, whose text can change within a second and keep its size.
            if (!($held && $source->isExternal()) && self::isDatedNow($selection, $source)) {
                $selections[] = $selection;
                continue;
            }
            if (!$held && !$applies) {
                $selections[] = $selection->datedBy(null);
                continue;
            }
            if ($selection->readText === null || (!$held && $source->isExternal())) {
                $selections[] = $selection;
                continue;
            }
            $read = $this->textReader->read($video, $source);
            if ($read->state === SubtitlePreviewState::Pending) {
                // A drawn step gives it no date, so it stays in the step, and the page goes on with the
                // old date, because the new one would say that the text was compared.
                $waits = $waits || $held;
                $selections[] = $applies ? $selection : $selection->datedBy(null);
                continue;
            }
            if (!$read->isRead() || $read->fingerprint === null) {
                $selections[] = $selection;
                continue;
            }
            if ($read->fingerprint->text === $selection->readText) {
                $selections[] = $selection->datedBy($read->fingerprint);
                continue;
            }
            if (!$held) {
                $selections[] = $selection;
                continue;
            }
            $lost[] = ['key' => $selection->key, 'reason' => $this->nameOf($video, $source) . ' changed after you edited it, so Tabularr does not save your edits to it.'];
            $selections[] = $selection->withoutEdits()->datedBy(null);
        }

        return ['request' => $request->withSelections($selections), 'lost' => $lost, 'waits' => $waits, 'renamed' => $renamed];
    }

    private static function isDatedNow(SubtitleApplySelection $selection, SubtitleSource $source): bool
    {
        $seen = $selection->fingerprint();

        return $seen === null || $source->fingerprint === null || $seen->equals($source->fingerprint);
    }

    /** A track's name alone, such as "English", does not say which video it is in. */
    private function nameOf(VideoSubtitles $video, SubtitleSource $source): string
    {
        return $source->isExternal() ? $source->fileName : SubtitleStepPresenter::codeOf($video) . ', ' . $this->names->label($source) . ',';
    }
}
