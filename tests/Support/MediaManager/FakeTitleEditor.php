<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Models\Result;
use App\MediaManager\MediaManagerTitleEditor;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleRef;

/** Answers every form and every Save with one prepared result and records what it was asked. */
final class FakeTitleEditor implements MediaManagerTitleEditor
{
    /** @var Result<MediaManagerTitleEditOutcome> */
    public Result $answer;

    /** @var Result<MediaManagerTitleForm> */
    public Result $formAnswer;

    /** @var list<array{int, string, string}> */
    public array $refs = [];

    /** @var list<MediaManagerTitlePatch> */
    public array $patches = [];

    public function __construct()
    {
        $this->answer = Result::invalidArgumentFailure('No answer was prepared.');
        $this->formAnswer = Result::successWithObject(new MediaManagerTitleForm('Fake', []));
    }

    public function types(): array
    {
        return ['sonarr', 'radarr'];
    }

    public function form(MediaManagerTitleRef $ref): Result
    {
        $this->refs[] = [$ref->connectionId, $ref->type, $ref->remoteId];

        return $this->formAnswer;
    }

    public function save(MediaManagerTitleRef $ref, MediaManagerTitlePatch $patch): Result
    {
        $this->refs[] = [$ref->connectionId, $ref->type, $ref->remoteId];
        $this->patches[] = $patch;

        return $this->answer;
    }
}
