<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Models\Result;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * `fakemanager`, a media manager whose only task capability is the title rescan, for a test
 * that installs it beside no other module.
 *
 * It covers every path under {@see ROOT}, holds each title folder there as one title, and
 * records the titles it rescans.
 */
final class FakeManager implements MediaManagerPathContexts, MediaManagerTitleRescan
{
    public const string TYPE = 'fakemanager';

    public const string ROOT = '/fake';

    /** @var list<string> */
    public array $rescanned = [];

    public function types(): array
    {
        return [self::TYPE];
    }

    public function contextFor(string $titlePath): ?MediaManagerPathContext
    {
        return str_starts_with($titlePath, self::ROOT . '/') ? new MediaManagerPathContext(self::TYPE, 'Fake', true) : null;
    }

    public function libraryPathsOf(string $type): array
    {
        return $type === self::TYPE ? [self::ROOT] : [];
    }

    public function resolveTitle(string $titlePath): Result
    {
        return Result::successWithObject(new FakeManagerTitle($titlePath));
    }

    public function rescanAndWait(MediaManagerTitle $title, bool $mayAddTitles): Result
    {
        if (!$title instanceof FakeManagerTitle) {
            return Result::invalidArgumentFailure('Fake Manager did not resolve this title.');
        }
        $this->rescanned[] = $title->titlePath;

        return Result::success('Rescanned.');
    }
}
