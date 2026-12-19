<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\DiskQuestions;
use Tests\Support\Logging\SpyLogger;

/**
 * A {@see DiskQuestions} that answers in this process, so a test of a caller needs no child. A
 * share {@see hold()} names gives no answer, as one whose server went silent gives none
 * within the patience. A watch waits until {@see release()} lets its share answer, so a mark
 * clears only when a test says the share is back. A share {@see slowStart()} names gives no
 * answer because its child had not started, and one {@see cannotStart()} names because no
 * child could be started. A share {@see answerFirst()} names answers part of a batch, as a busy
 * share does. `$asked` lists each share asked, in order, `$patiences` the patience each batch
 * was given, and `$watched` each new watch started.
 */
final class InProcessDiskQuestions extends DiskQuestions
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<string> */
    public array $watched = [];

    /** @var list<array{0: string, 1: string}> Each question an answering share was asked, as `[question, path]`, in order. */
    public array $questions = [];

    /** @var list<float|null> */
    public array $patiences = [];

    /** @var array<string, int> How many questions of a batch each busy share answers. */
    private array $partial = [];

    /**
     * Answers by path that stand in for the disk's, for a path no test can make.
     *
     * @var array<string, mixed>
     */
    public array $answers = [];

    /** @var array<string, true> */
    private array $held = [];

    /** @var array<string, float|null> How long each slow share's child had asked, null when it never started. */
    private array $slow = [];

    /** @var array<string, true> The shares no child could be started for. */
    private array $unstartable = [];

    /** @var array<string, list<HeldShareWatch>> */
    private array $watches = [];

    /** @var array<string, array<string, mixed>> share => answer by question */
    private array $heldReads = [];

    /** @var array<string, list<string>> share => the questions that wait */
    private array $heldReadWaits = [];

    public function __construct()
    {
        parent::__construct(new SpyLogger(), ['php']);
    }

    /** Leaves every question about `$share` unanswered, as a silent share does. */
    public function hold(string $share): void
    {
        $this->held[$share] = true;
    }

    /** Leaves every question about `$share` unanswered because its child had not started in time. */
    public function slowStart(string $share): void
    {
        $this->slow[$share] = null;
    }

    /** Leaves every question about `$share` unanswered because no child could be started for it. */
    public function cannotStart(string $share): void
    {
        $this->unstartable[$share] = true;
    }

    /** Answers the first `$count` questions of each batch about `$share` and leaves the rest unanswered. */
    public function answerFirst(string $share, int $count): void
    {
        $this->partial[$share] = $count;
    }

    /** Leaves every question about `$share` unanswered because its child started with only `$askedSeconds` left. */
    public function lateStart(string $share, float $askedSeconds): void
    {
        $this->slow[$share] = $askedSeconds;
    }

    /**
     * Answers questions about `$share` from `$answers` up to its first read and none after,
     * as a Mac's SMB client answers a stat from its cache and waits on an open. The child that
     * waits on the read stays as the watch until {@see release()}.
     *
     * `$waitsOn` names the questions that wait, the read of a file by default. An NFS client
     * answers a folder's stat from its cache and waits on the listing, which names
     * {@see DiskOps::LIST}. A realpath or final path answered `true` answers with the path as it
     * was asked.
     *
     * @param array<string, mixed> $answers The answer to each question, by {@see DiskOps} name.
     * @param list<string> $waitsOn The {@see DiskOps} names that wait.
     */
    public function holdReads(string $share, array $answers, array $waitsOn = [DiskOps::READ]): void
    {
        $this->heldReads[$share] = $answers;
        $this->heldReadWaits[$share] = $waitsOn;
    }

    /** Lets `$share` answer again, and finishes every watch of it. */
    public function release(string $share): void
    {
        unset($this->held[$share], $this->heldReads[$share]);
        foreach ($this->watches[$share] ?? [] as $watch) {
            $watch->answer();
        }
    }

    /**
     * The watches of `$share` handed out so far, in order.
     *
     * @return list<HeldShareWatch>
     */
    public function watchesOf(string $share): array
    {
        return $this->watches[$share] ?? [];
    }

    /** The watch with pid `$pid`, or null when none was handed out. */
    public function watchWithPid(int $pid): ?HeldShareWatch
    {
        foreach ($this->watches as $watches) {
            foreach ($watches as $watch) {
                if ($watch->pid === $pid) {
                    return $watch;
                }
            }
        }

        return null;
    }

    #[\Override]
    public function ask(array $groups, bool $keepUnfinished = false, ?float $patienceSeconds = null): array
    {
        $results = [];
        $this->patiences[] = $patienceSeconds;
        foreach ($groups as $share => $questions) {
            $this->asked[] = $share;
            if (isset($this->unstartable[$share])) {
                $results[$share] = ['answers' => [], 'finished' => false, 'askedSeconds' => null, 'couldNotStart' => true];
                continue;
            }
            if (array_key_exists($share, $this->slow)) {
                $results[$share] = ['answers' => [], 'finished' => false, 'askedSeconds' => $this->slow[$share]];
                if ($keepUnfinished) {
                    $results[$share]['watch'] = $this->newWatch($share);
                }
                continue;
            }
            if (isset($this->held[$share])) {
                $results[$share] = ['answers' => [], 'finished' => false];
                if ($keepUnfinished) {
                    $results[$share]['watch'] = $this->newWatch($share);
                }
                continue;
            }
            $answers = [];
            $finished = true;
            foreach ($questions as $index => $question) {
                if ($index >= ($this->partial[$share] ?? PHP_INT_MAX)) {
                    $finished = false;
                    break;
                }
                if (isset($this->heldReads[$share])) {
                    if (in_array($question[0], $this->heldReadWaits[$share] ?? [DiskOps::READ], true)) {
                        $finished = false;
                        break;
                    }
                    $answer = $this->heldReads[$share][$question[0]] ?? false;
                    $answers[$index] = match (true) {
                        $answer !== true => $answer,
                        $question[0] === DiskOps::REALPATH => $question[1],
                        // Windows names a final path with its own separator, as GetFinalPathNameByHandle does.
                        $question[0] === DiskOps::FINAL_PATH => str_replace('/', '\\', $question[1]),
                        default => $answer,
                    };
                    continue;
                }
                $this->questions[] = [$question[0], $question[1]];
                $answers[$index] = array_key_exists($question[1], $this->answers)
                    ? $this->answers[$question[1]]
                    : DiskOps::answer($question[0], $question[1], $question[2] ?? 0);
            }
            $results[$share] = ['answers' => $answers, 'finished' => $finished];
            if (!$finished && (isset($this->partial[$share]) || isset($this->heldReads[$share])) && $keepUnfinished) {
                $results[$share]['askedSeconds'] = $patienceSeconds ?? SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS;
                $results[$share]['watch'] = $this->newWatch($share);
            }
        }

        return $results;
    }

    #[\Override]
    public function watch(string $root, array $question): HeldShareWatch
    {
        $this->watched[] = $root;

        return $this->newWatch($root);
    }

    private function newWatch(string $share): HeldShareWatch
    {
        $watch = new HeldShareWatch();
        $this->watches[$share][] = $watch;

        return $watch;
    }
}
