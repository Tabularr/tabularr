<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaTracks;

/**
 * Sets again what a track of an FFmpeg copy of a Matroska file lost: the region of its language, such
 * as the 419 of `es-419`, and that it is not enabled. FFmpeg reads neither, and it copies the title, the
 * language without its region, and the other flags, which are compared as well, so a copy that loses
 * one of those gets it back too.
 *
 * The two files are compared by their own headers, so a copy that lost nothing starts no tool, and
 * mkvpropedit writes only what differs. Tabularr splits a file on a machine that has FFmpeg alone, so a
 * property that cannot be set again is logged as a warning and the copy is kept.
 *
 * mkvpropedit writes into the copy itself, and it takes the old list of tracks out before it writes the
 * new one. On a full disk that left a file with no track, as a lab guest measured (the private
 * verify/review-exact-cuts-2026-12-22), so after an edit that failed the copy's tracks are read again,
 * and a copy that lost them is a failure. An edit that a time limit or a Stop ended is a failure
 * whatever the copy holds, because the run ends there and the original stays where it was.
 */
class MatroskaTrackProperties
{
    /** mkvpropedit's name of each flag, with the value Matroska gives a track that says nothing of it. */
    private const array FLAGS = [
        MatroskaTracks::ID_ENABLED => ['flag-enabled', 1],
        MatroskaTracks::ID_PLAYED_UNLESS_CHOSEN => ['flag-default', 1],
        MatroskaTracks::ID_FORCED => ['flag-forced', 0],
        MatroskaTracks::ID_HEARING_IMPAIRED => ['flag-hearing-impaired', 0],
        MatroskaTracks::ID_VISUAL_IMPAIRED => ['flag-visual-impaired', 0],
        MatroskaTracks::ID_TEXT_DESCRIPTIONS => ['flag-text-descriptions', 0],
        MatroskaTracks::ID_ORIGINAL => ['flag-original', 0],
        MatroskaTracks::ID_COMMENTARY => ['flag-commentary', 0],
    ];

    /** The language Matroska gives a track that names none. */
    private const string NO_LANGUAGE_SAID = 'eng';

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Gives each track of `$copy` what the track in the same place of `$source` has. A failure is a
     * copy the caller does not keep: one an edit broke, or one whose edit a time limit or a Stop ended,
     * which is the failure's reason.
     *
     * @return Result<null>
     */
    public function restore(string $source, string $copy): Result
    {
        $before = MatroskaTracks::read($copy)->log($this->resultHandler, __METHOD__);
        $restored = $this->setDifferences($source, $copy);
        if ($restored->isFailure()) {
            $stop = WorkStops::in($restored);
            if ($stop !== null) {
                return WorkStops::mark($restored, $stop);
            }
            $after = MatroskaTracks::read($copy)->log($this->resultHandler, __METHOD__);
            if ($before->isSuccess() && ($after->isFailure() || count($after->getValue()) !== count($before->getValue()))) {
                return Result::fileSystemFailure('mkvpropedit left a copy without its tracks')->withCause($restored);
            }
            $this->logger->warning(
                'Could not set again what FFmpeg leaves out of a copy, the regions of its tracks\' languages and which tracks are not enabled: '
                . LogText::path($copy) . "\n" . $restored->getMessage(),
                LogCategory::forClass(self::class),
            );
        }

        return Result::success('', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function setDifferences(string $source, string $copy): Result
    {
        $wanted = MatroskaTracks::read($source)->log($this->resultHandler, __METHOD__);
        $written = $wanted->isFailure() ? $wanted : MatroskaTracks::read($copy)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $written;
        }
        $has = count($written->getValue());
        $had = count($wanted->getValue());
        if ($has !== $had) {
            return Result::logicFailure('The copy has ' . CountFormatter::withNoun($has, 'track', 'tracks') . ' and the source ' . CountFormatter::withNoun($had, 'track', 'tracks'));
        }
        $edits = [];
        foreach ($wanted->getValue() as $place => $track) {
            $changes = self::changes($track, $written->getValue()[$place] ?? []);
            if ($changes !== []) {
                array_push($edits, '--edit', 'track:' . ($place + 1), ...$changes);
            }
        }
        if ($edits === []) {
            return Result::success('', LogLevel::Debug);
        }
        $ran = $this->runner->run($this->toolPaths->commandLine(ExternalTool::MkvPropEdit)->with($copy)->withAll($edits))->log($this->resultHandler, __METHOD__);

        return $ran->isFailureOrNoOp() ? Result::commandFailure($ran->getMessage())->withCause($ran) : Result::success('', LogLevel::Debug);
    }

    /**
     * The mkvpropedit options that give a track what another has, none when they are alike.
     *
     * @param array<int, string> $wanted
     * @param array<int, string> $written
     * @return list<string>
     */
    private static function changes(array $wanted, array $written): array
    {
        $text = self::text(...);
        $changes = [];
        $name = $text($wanted, MatroskaTracks::ID_NAME);
        if ($name !== $text($written, MatroskaTracks::ID_NAME)) {
            array_push($changes, ...($name === '' ? ['--delete', 'name'] : ['--set', 'name=' . $name]));
        }
        $language = $text($wanted, MatroskaTracks::ID_LANGUAGE, self::NO_LANGUAGE_SAID);
        $region = $text($wanted, MatroskaTracks::ID_LANGUAGE_BCP47);
        $changesLanguage = $language !== $text($written, MatroskaTracks::ID_LANGUAGE, self::NO_LANGUAGE_SAID);
        // mkvpropedit writes both fields for `language`, so the field with the region is set after it.
        if ($changesLanguage) {
            array_push($changes, '--set', 'language=' . $language);
        }
        if ($region !== '' && ($changesLanguage || $region !== $text($written, MatroskaTracks::ID_LANGUAGE_BCP47))) {
            array_push($changes, '--set', 'language-ietf=' . $region);
        }
        foreach (self::FLAGS as $id => [$option, $unsaid]) {
            $flag = isset($wanted[$id]) ? EbmlReader::unsignedInt($wanted[$id]) : $unsaid;
            if ($flag !== (isset($written[$id]) ? EbmlReader::unsignedInt($written[$id]) : $unsaid)) {
                array_push($changes, '--set', $option . '=' . $flag);
            }
        }

        return $changes;
    }

    /**
     * A text field of a track, without the zero bytes a writer may end it with, or `$unsaid`.
     *
     * @param array<int, string> $track
     */
    private static function text(array $track, int $id, string $unsaid = ''): string
    {
        return isset($track[$id]) ? rtrim($track[$id], "\0") : $unsaid;
    }
}
