<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;

class MkvPropEditProcessor
{
    private readonly CommandRunner $execCommand;


    private bool $isDryRun = false;
    private bool $ignoreErrors = false;
    private bool $finalize = true;
    /**
     * Per-track mkvpropedit arguments, keyed by track UID then by property name
     * (title/language/default/force/enabled/hearing/visual/commentary/original) so
     * setting the same property twice replaces rather than duplicates it.
     *
     * Each entry is an argv fragment, such as `['--set', 'name=Director\'s Cut']`, and not
     * a pre-escaped string. A track name is copied out of the source file's metadata and is
     * as arbitrary as a filename: it has carried `$(…)`, and it can carry `%`, `!` and
     * quotes. As argv elements none of those are syntax to anyone.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $trackArguments = [];

    /**
     * The segment-info arguments (currently only `title`), keyed by property name for
     * the same reason as {@see $trackArguments}. Held apart from them because
     * mkvpropedit addresses it with `--edit info`, not `--edit track:=<uid>`.
     *
     * @var array<string, list<string>>
     */
    private array $containerArguments = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly FileInstaller   $fileInstaller,
        CommandRunner     $execCommand,
        private readonly ResultHandler   $resultHandler,
        private readonly ToolPathResolver $toolPaths,
        private readonly HardLinkGuard   $hardLinkGuard,
    ) {
        $this->execCommand = $execCommand;
    }

    // Public setters for existing properties.
    public function setIsDryRun(bool $isDryRun): void
    {
        $this->isDryRun = $isDryRun;
    }

    public function setIsIgnoreErrors(bool $ignoreErrors): void
    {
        $this->ignoreErrors = $ignoreErrors;
    }


    public function setFinalize(bool $finalize): void
    {
        $this->finalize = $finalize;
    }

    public function isDryRun(): bool
    {
        return $this->isDryRun;
    }

    public function isIgnoreErrors(): bool
    {
        return $this->ignoreErrors;
    }

    public function isFinalize(): bool
    {
        return $this->finalize;
    }

    /**
     * The container's own segment-info title, which MediaInfo calls the General title.
     *
     * An empty string deletes the property rather than setting it blank, which is what
     * mkvpropedit's `--delete` is for: a cleaned title that reduces to nothing means the
     * file should have no title, not a title of "".
     */
    public function setContainerTitle(string $title): self
    {
        $this->containerArguments['title'] = $title === ''
            ? ['--delete', 'title']
            : ['--set', 'title=' . $title];
        return $this;
    }

    // Track property setters.
    public function setTrackTitle(string $trackUId, string $title): self
    {
        $this->trackArguments[$trackUId]['title'] = ['--set', 'name=' . $title];
        return $this;
    }

    /** Removes the track's name, for a track that had none. */
    public function deleteTrackTitle(string $trackUId): self
    {
        $this->trackArguments[$trackUId]['title'] = ['--delete', 'name'];
        return $this;
    }

    public function setTrackLanguage(string $trackUId, string $language): self
    {
        $this->trackArguments[$trackUId]['language'] = ['--set', 'language=' . $language];
        return $this;
    }

    /**
     * Sets the BCP-47 language-ietf element, such as "en-US", which the legacy `language`
     * element cannot represent, since it stores only an ISO-639-2 code. Pair it with
     * {@see setTrackLanguage()} for the base code, so players that do not read IETF tags
     * still resolve the language.
     */
    public function setTrackLanguageIetf(string $trackUId, string $languageIetf): self
    {
        $this->trackArguments[$trackUId]['language_ietf'] = ['--set', 'language-ietf=' . $languageIetf];
        return $this;
    }

    /** Removes the track's BCP-47 language element, for a track that had none. */
    public function deleteTrackLanguageIetf(string $trackUId): self
    {
        $this->trackArguments[$trackUId]['language_ietf'] = ['--delete', 'language-ietf'];
        return $this;
    }

    public function setTrackDefault(string $trackUId, bool $default): self
    {
        $this->trackArguments[$trackUId]['default'] = ['--set', 'flag-default=' . ($default ? '1' : '0')];
        return $this;
    }

    public function setTrackForced(string $trackUId, bool $forced): self
    {
        $this->trackArguments[$trackUId]['force'] = ['--set', 'flag-forced=' . ($forced ? '1' : '0')];
        return $this;
    }

    public function setTrackEnabled(string $trackUId, bool $enabled): self
    {
        $this->trackArguments[$trackUId]['enabled'] = ['--set', 'flag-enabled=' . ($enabled ? '1' : '0')];
        return $this;
    }

    public function setTrackHearingImpaired(string $trackUId, bool $hearingImpaired): self
    {
        $this->trackArguments[$trackUId]['hearing'] = ['--set', 'flag-hearing-impaired=' . ($hearingImpaired ? '1' : '0')];
        return $this;
    }

    public function setTrackVisualImpaired(string $trackUId, bool $visualImpaired): self
    {
        $this->trackArguments[$trackUId]['visual'] = ['--set', 'flag-visual-impaired=' . ($visualImpaired ? '1' : '0')];
        return $this;
    }

    public function setTrackCommentary(string $trackUId, bool $commentary): self
    {
        $this->trackArguments[$trackUId]['commentary'] = ['--set', 'flag-commentary=' . ($commentary ? '1' : '0')];
        return $this;
    }

    public function setTrackOriginal(string $trackUId, bool $original): self
    {
        $this->trackArguments[$trackUId]['original'] = ['--set', 'flag-original=' . ($original ? '1' : '0')];
        return $this;
    }

    public function clearTrackArguments(): void
    {
        $this->trackArguments = [];
        $this->containerArguments = [];
    }

    /** @return Result<null> */

    public function applyTrackProperties(TaskRunFile $taskRunFile): Result
    {
        if (empty($this->trackArguments) && empty($this->containerArguments)) {
            return Result::noOp('No track properties to apply.', LogLevel::Debug);
        }

        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            $this->clearTrackArguments();
            return $planned;
        }

        $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->isDryRun)->log($this->resultHandler, __METHOD__);
        if ($linked->isFailureOrNoOp()) {
            $this->clearTrackArguments();
            return $linked;
        }

        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would apply track properties.');
        }

        $this->logger->verbose('Applying track properties...');

        $command = $this->toolPaths->commandLine(ExternalTool::MkvPropEdit)
            ->with($taskRunFile->getRealPath());

        // Segment info first: `--edit info` applies to everything up to the next --edit.
        if ($this->containerArguments !== []) {
            $command = $command->with('--edit', 'info');
            foreach ($this->containerArguments as $arg) {
                $command = $command->withAll($arg);
            }
        }

        foreach ($this->trackArguments as $trackUId => $properties) {
            $command = $command->with('--edit', 'track:=' . $trackUId);
            foreach ($properties as $arg) {
                $command = $command->withAll($arg);
            }
        }

        $this->logger->verbose('Command: ' . CommandRedactor::redact($command->render()));

        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);

        // The arguments have been spent on this file, so they are cleared the moment the
        // command has run, on every exit rather than one of them. This object is a
        // container singleton, so a path that returns before the clear leaves one file's
        // edits standing for the next one. A failed mkvpropedit and `finalize=false`, the
        // shape both TrackEdit tasks use, are two such paths.
        $this->clearTrackArguments();

        $interrupted = $this->execCommand->timedOut() || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            return Result::commandFailure('Applying track properties failed: ' . $execResult->getMessage());
        }

        if (!$this->finalize) {
            return Result::success();
        }

        $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);

        if ($finalizeResult->isFailure()) {
            return $finalizeResult;
        }

        return Result::success('Track properties applied.');
    }

    /** @return Result<null> */

    public function addTrackStatistics(TaskRunFile $taskRunFile): Result
    {
        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            $this->clearTrackArguments();
            return $planned;
        }

        $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->isDryRun)->log($this->resultHandler, __METHOD__);
        if ($linked->isFailureOrNoOp()) {
            $this->clearTrackArguments();
            return $linked;
        }

        $this->logger->verbose('Adding track statistics...');

        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would add track statistics.');
        }

        $command = $this->toolPaths->commandLine(ExternalTool::MkvPropEdit)
            ->with('--add-track-statistics-tags', $taskRunFile->getRealPath());

        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $interrupted = $this->execCommand->timedOut() || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            return Result::commandFailure('Adding track statistics failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }
        return Result::success('Track statistics added.');
    }

    /** @return Result<null> */

    public function finalize(TaskRunFile $taskRunFile): Result
    {
        // In-place metadata edit followed by a [CMvN] bump-rename. The install choke point
        // performs the rename, renames sidecars and records the transition on the item, so
        // the reconciler can follow the old file to the new one. Without that record a
        // rename breaks identity.
        $installResult = $this->fileInstaller->renameInPlace($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return $installResult;
        }

        $this->logger->verbose('Track statistics added.');

        return Result::success();
    }
}
