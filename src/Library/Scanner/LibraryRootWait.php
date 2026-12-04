<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogCategory;
use App\Library\Contracts\ScanProgressListener;
use App\Library\ValueObjects\ScanPhase;

/**
 * Holds a scan until every folder it is about to open answers or has been silent too long, and
 * puts the folder it waits for on the scan's progress line. {@see PathAnswerWait} does the
 * waiting, and {@see ScanScopeResolver} refuses a folder given up on without opening it.
 *
 * A folder that answers with an error, such as a stale handle, has answered. The scope
 * resolver then refuses it with its reason, {@see \App\Core\Utils\PathState::Unanswered}.
 */
final class LibraryRootWait
{
    private const string LOG_CATEGORY = self::class;

    /** The percent a waiting scan shows, the one its opening line set. */
    private const int WAITING_PERCENT = 1;

    /**
     * @param float $limitSeconds How long the roots may stay silent in all. A test passes a
     *        fraction of a second.
     * @param ?WalkSilenceCheck $serverCheck Asks the server of each root that answered, or null
     *        to ask nothing more.
     */
    public function __construct(
        private readonly PathAnswerWait $wait,
        private readonly float $limitSeconds = SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS,
        private readonly ?WalkSilenceCheck $serverCheck = null,
    ) {}

    /**
     * Returns once every root has answered or the roots' silences add up to
     * {@see SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS}, and returns the roots it gave
     * up on. The scan leaves those alone and keeps their rows. Without the limit a Windows SMB
     * client kept a lab scan here for 9,088 s on 2026-11-11, until its server was let through,
     * and one silent share held every folder asked after it.
     *
     * @param list<string> $roots
     * @return list<string>
     */
    public function await(array $roots, ScanProgressListener $listener): array
    {
        return $this->awaitRoots($roots, $listener)['givenUp'];
    }

    /**
     * {@see await()}, which also returns each root that answered after a silence of
     * {@see FileSearch::WAIT_SECONDS} or more with how long it was silent, so the scan's
     * closing line names a wait at its start as it names one during the walk.
     *
     * The roots that answered are then asked about their server, within what is left of the
     * same limit, because a Linux SMB client answers the stat and the open of a silent share's
     * root from its cache. Measured on Debian 13 on 2026-11-29, the walk's first call then waited
     * 4 minutes in the kernel before the scan could ask anything.
     *
     * @param list<string> $roots
     * @return array{givenUp: list<string>, waits: array<string, float>}
     */
    public function awaitRoots(array $roots, ScanProgressListener $listener): array
    {
        $onMessage = static function (string $message) use ($listener): void {
            $listener->onScanProgress(ScanPhase::reconcile(), self::WAITING_PERCENT, $message);
        };
        $category = LogCategory::forClass(self::LOG_CATEGORY);
        $wait = $this->wait->silenceWithin($roots, 'scan', $onMessage, $category, $this->limitSeconds);
        $givenUp = $wait['givenUp'];
        $silences = $wait['silences'];
        $answered = array_values(array_diff($roots, $givenUp));
        if ($this->serverCheck !== null && $answered !== []) {
            $server = $this->serverCheck->askAll($answered, $wait['silentSeconds'], $onMessage, $category);
            $givenUp = [...$givenUp, ...$server['givenUp']];
            foreach ($server['silences'] as $root => $seconds) {
                $silences[$root] = ($silences[$root] ?? 0.0) + $seconds;
            }
        }
        $waits = array_filter(
            array_diff_key($silences, array_flip($givenUp)),
            static fn(float $seconds): bool => $seconds >= FileSearch::WAIT_SECONDS,
        );

        return ['givenUp' => $givenUp, 'waits' => $waits];
    }
}
