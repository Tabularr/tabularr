<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathReachability;

/**
 * Holds a run until every folder it is about to open answers, and says which folder it is
 * waiting for while it waits.
 *
 * A folder on a hard NFS mount whose server has gone does not fail. The first call that
 * opens it waits in the kernel until the server is back, and the run says nothing for that
 * long. This asks first through a {@see PathAnswerProbe}, so the wait happens where the run
 * can still talk. A folder silent for {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS}
 * becomes the run's message and one notice in the log, and the wait goes on, because the
 * share coming back is what finishes the run. Stop ends the worker, and the probe's child
 * with it.
 *
 * A probe whose child did not start within {@see SettingsRegistry::CHILD_START_SECONDS} asked
 * nothing. That is one notice, and the run goes on to its own calls, as it does on a machine
 * with no child, because a slow start says nothing about the folders.
 */
final class PathAnswerWait
{
    public function __construct(
        private readonly PathAnswerProbe $probe,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns once every path has answered, and returns whether any path was silent.
     *
     * @param list<string> $paths
     * @param string $work What goes on once the paths answer, such as "scan" or "task".
     * @param \Closure(string): void $onMessage Receives the waiting line each time it reads differently.
     */
    public function await(array $paths, string $work, \Closure $onMessage, string $category): bool
    {
        $announced = [];
        $lastMessage = '';
        $answers = $this->probe->await(
            $paths,
            SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
            $this->onSilence($work, $onMessage, $category, $announced, $lastMessage),
        );
        $this->noteUnchecked($answers, $work, $category);

        if ($announced === []) {
            return false;
        }
        $this->logger->debug(sprintf('Every folder answered. The %s goes on.', $work), $category);

        return true;
    }

    /**
     * Returns once every path has answered or the paths' silences add up to `$limitSeconds`,
     * and returns the paths it gave up on.
     *
     * A path given up on is left alone from then on, and the paths after it are asked in a
     * new probe. Once the limit is spent, each further silent path gets one patience, so a
     * server holding several roots costs the run the limit once.
     *
     * @param list<string> $paths
     * @param \Closure(string): void $onMessage Receives the waiting line each time it reads differently.
     * @return list<string>
     */
    public function awaitWithin(array $paths, string $work, \Closure $onMessage, string $category, float $limitSeconds): array
    {
        return $this->silenceWithin($paths, $work, $onMessage, $category, $limitSeconds)['givenUp'];
    }

    /**
     * {@see awaitWithin()}, which also returns how long the paths were silent in all, so a
     * caller that spreads one limit over several waits can charge each its silence. A wait in
     * which every path answered within the patience was silent for 0 s.
     *
     * `$alreadySilentSeconds` is silence the caller met before it asked, such as a stat the
     * system held until it failed. It counts toward the limit and in the lines once the paths
     * are silent too, and is not part of the silence returned.
     *
     * `silences` holds each path that was silent with its longest silence, given up or not, so a
     * caller can name the wait of a path that answered.
     *
     * @param list<string> $paths
     * @param \Closure(string): void $onMessage
     * @return array{givenUp: list<string>, silentSeconds: float, silences: array<string, float>}
     */
    public function silenceWithin(array $paths, string $work, \Closure $onMessage, string $category, float $limitSeconds, float $alreadySilentSeconds = 0.0): array
    {
        $already = max(0.0, $alreadySilentSeconds);
        $announced = [];
        $lastMessage = '';
        $givenUp = [];
        /** @var array<string, float> $silence Each path's longest silence so far. */
        $silence = [];
        $report = $this->onSilence($work, $onMessage, $category, $announced, $lastMessage);
        // The limit is one budget for the whole wait. Several roots on one server that went
        // silent would otherwise cost the limit each, one after another.
        $withinBudget = static function (string $path, float $silentSeconds) use (&$silence, $report, $limitSeconds, $already): bool {
            $report($path, $silentSeconds + $already);
            $silence[$path] = $silentSeconds;

            return array_sum($silence) + $already < $limitSeconds;
        };
        $remaining = $paths;
        while ($remaining !== []) {
            $answers = $this->probe->await($remaining, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS, $withinBudget);
            $this->noteUnchecked($answers, $work, $category);
            $unanswered = $answers->unanswered;
            if ($unanswered === []) {
                break;
            }
            $silent = array_shift($unanswered);
            $givenUp[] = $silent;
            $this->logger->notice(sprintf(
                '%s has not answered for %s, so the %s goes on without it.',
                $silent,
                self::elapsed(isset($silence[$silent]) ? $silence[$silent] + $already : $limitSeconds),
                $work,
            ), $category);
            $remaining = $unanswered;
        }

        if ($announced !== [] && $givenUp === []) {
            $this->logger->debug(sprintf('Every folder answered. The %s goes on.', $work), $category);
        }

        return ['givenUp' => $givenUp, 'silentSeconds' => (float) array_sum($silence), 'silences' => $silence];
    }

    /**
     * Asks each path in turn, and once one has been silent for a patience, returns it and the
     * paths after it without waiting longer. Returns an empty list when every path answered,
     * or when the child did not start and asked nothing. Only that start is logged, so a
     * caller that waits on the silent path says so itself.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function firstSilent(array $paths, string $work, string $category): array
    {
        $answers = $this->probe->await($paths, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS, static fn(): bool => false);
        $this->noteUnchecked($answers, $work, $category);

        return $answers->unanswered;
    }

    /**
     * Why a folder the run gave up on was left out, for the run's own sentence. A folder an
     * unanswered macOS privacy prompt may hold says where to answer it.
     */
    public static function givenUpReason(string $path, float $limitSeconds, ?HostPlatform $platform = null): string
    {
        return 'It did not answer within the ' . self::elapsed($limitSeconds) . ' the scan waits for silent folders,'
            . ' so the scan went on without it and nothing indexed there was treated as deleted.'
            . self::promptSuffix($path, $platform) . ' Scan again once it answers.';
    }

    /**
     * The probe's silence callback: one notice per path and the waiting line when it reads
     * differently. It always keeps waiting.
     *
     * @param \Closure(string): void $onMessage
     * @param array<string, true> $announced
     * @return \Closure(string, float): bool
     */
    private function onSilence(
        string   $work,
        \Closure $onMessage,
        string   $category,
        array    &$announced,
        string   &$lastMessage,
    ): \Closure {
        return function (string $path, float $silentSeconds) use (&$announced, &$lastMessage, $work, $onMessage, $category): bool {
            if (!isset($announced[$path])) {
                $announced[$path] = true;
                $this->logger->notice(sprintf(
                    'Waiting for %s to answer. It has been silent for %s, and the %s goes on when it answers.%s',
                    LogText::path($path),
                    DurationFormatter::words((int) $silentSeconds),
                    $work,
                    self::promptSuffix($path),
                ), $category);
            }

            $message = self::waitingMessage($path, $silentSeconds);
            if ($message !== $lastMessage) {
                $lastMessage = $message;
                $onMessage($message);
            }

            return true;
        };
    }

    /**
     * Logs one notice when the probe's child did not start in time and asked nothing. It names
     * the first few paths and counts the rest, because the media info pass asks hundreds at once.
     */
    private function noteUnchecked(PathAnswers $answers, string $work, string $category): void
    {
        if ($answers->unchecked === []) {
            return;
        }
        $this->logger->notice(sprintf(
            'The process that asks whether %s %s did not start within %s, so the %s goes on without asking first.',
            ListWords::firstAndMore($answers->unchecked),
            count($answers->unchecked) === 1 ? 'answers' : 'answer',
            DurationFormatter::words((int) SettingsRegistry::CHILD_START_SECONDS),
            $work,
        ), $category);
    }

    /** A duration as the waiting line words it, see {@see DurationFormatter::waitingWords()}. */
    public static function elapsed(float $seconds): string
    {
        return DurationFormatter::waitingWords($seconds);
    }

    /**
     * The run's line while a folder is silent. It leads with the folder, because the task
     * list shows about the first 45 characters.
     */
    public static function waitingMessage(string $path, float $silentSeconds, ?HostPlatform $platform = null): string
    {
        return sprintf('Waiting for %s to answer, silent for %s.%s', $path, self::elapsed($silentSeconds), self::promptSuffix($path, $platform));
    }

    /**
     * The sentences that send a person to an unanswered macOS privacy prompt and say a share
     * that is down looks the same, after a space, or nothing for a folder no prompt guards.
     * See {@see PathReachability::privacyPromptHint()}.
     */
    public static function promptSuffix(string $path, ?HostPlatform $platform = null): string
    {
        $prompt = PathReachability::privacyPromptHint($path, $platform);

        return $prompt !== null ? ' ' . $prompt : '';
    }
}
