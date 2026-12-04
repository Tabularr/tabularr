<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Plans and writes NFO files, one title after another.
 *
 * It keeps the values of the last title, because a run's files come in path order and the episodes of a
 * series share them. {@see forget()} starts a run.
 */
class NfoWriter
{
    private ?int $titleId = null;

    private ?NfoSheet $sheet = null;

    private ?NfoWriteOptions $options = null;

    public function __construct(
        private readonly NfoSheetLoader $sheets,
        private readonly NfoPlanner $planner,
        private readonly NfoDisk $disk,
        private readonly NfoWrittenRepository $written,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Whether the file at the path is this installation's, or an earlier one's of its home, as its mark says. */
    public function isOwn(string $path): bool
    {
        $found = $this->disk->read($path)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && $found->getValue()->byTabularr();
    }

    public function forget(): void
    {
        $this->titleId = null;
        $this->sheet = null;
        $this->options = null;
    }

    /** @return Result<NfoPlan> */
    public function plan(NfoTarget $target, NfoWriteOptions $options): Result
    {
        if ($this->titleId !== $target->titleId || $this->options != $options) {
            $loaded = $this->sheets->load($target->titleId, $options->without, $options->posters);
            if ($loaded->isFailure()) {
                return Result::databaseFailure("The values of the title could not be read\n" . $loaded->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $this->titleId = $target->titleId;
            $this->sheet = $loaded->getValue();
            $this->options = $options;
        }

        return $this->sheet === null
            ? Result::successWithObject(new NfoPlan(NfoPlanKind::NoValues, $target), '', LogLevel::Debug)
            : $this->planner->plan($target, $this->sheet, $options);
    }

    /**
     * Writes what the plan says and records it. A file that says the same already is recorded too, which
     * finds a file whose record was lost.
     *
     * @return Result<string> The replaced file's path in the trash, or ''.
     */
    public function carryOut(NfoPlan $plan): Result
    {
        if ($plan->kind === NfoPlanKind::SomeoneElses && $plan->foundHash !== null) {
            $this->written->noteChanged($plan->target->path, $plan->foundHash)->log($this->resultHandler, __METHOD__);
        }
        if ($plan->kind === NfoPlanKind::Full) {
            // A tag somebody edited since is theirs, and the record says so.
            $this->written->recordFilled($plan)->log($this->resultHandler, __METHOD__);
        }
        if (!$plan->kind->writes() && $plan->kind !== NfoPlanKind::Same) {
            return Result::successWithString('', '', LogLevel::Debug);
        }
        if ($plan->kind === NfoPlanKind::Fill) {
            $written = $this->disk->write($plan)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
            $this->written->recordFilled($plan)->log($this->resultHandler, __METHOD__);

            return Result::successWithString($written->getValue(), '', LogLevel::Debug);
        }
        $trashFile = '';
        if ($plan->kind->writes()) {
            $written = $this->disk->write($plan)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
            $trashFile = $written->getValue();
        }
        // The file says itself that Tabularr wrote it, so one that could not be recorded is found again.
        $this->written->record($plan)->log($this->resultHandler, __METHOD__);

        return Result::successWithString($trashFile, '', LogLevel::Debug);
    }
}
