<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

/**
 * What one settings-bundle import did, as the post-import dialog renders it.
 *
 * The page reload waits for this report to be dismissed. Anything the import could not do
 * verbatim, such as a library path that does not exist on this machine or a connection
 * that arrived without its key, would otherwise reach only the log, and a reader would
 * next meet it as a `[Config] Library path does not exist` error from the task worker
 * hours later.
 *
 * It is not persisted, unlike {@see \App\Backup\RestoreOutcome}. A restore parks its outcome in the
 * runtime directory because its own response is thrown away, since the page reloads and
 * on Windows the whole process restarts before anything can render. An import replaces no
 * files and restarts nothing, so its response survives and carries the report. There is no
 * file, no dismissal endpoint, and nothing left behind if the browser is closed mid-read.
 *
 * {@see \App\Backup\SettingsBundle\SettingsBundleService::outcomeOf()} builds it and owns every
 * label in it.
 */
final readonly class ImportOutcome
{
    /**
     * @param string $headline the one-line summary, as the status banner also states it
     * @param list<array{label: string, count: int}> $counts what landed, per group, in
     *        display order, zeros included, because "0 schedules" is as often the answer a
     *        reader came for as a number is
     * @param string $tags the title-tag importer's own sentence, '' when the bundle carried
     *        none. It is a sentence rather than a count because that importer counts three
     *        things
     * @param list<string> $missingPaths library paths this machine does not have. They are
     *        imported anyway, because a bundle exists to seed a machine whose mounts are
     *        not attached yet, and named here because nothing else says so until a scan
     *        fails on them.
     * @param list<string> $keysNeeded connections that arrived without an API key and are
     *        therefore disabled until one is entered
     * @param list<array{name: string, oldPath: string, newPath: string}> $changedTriggerUrls
     *        triggers that answer at another URL than the file gave them, so each app that calls
     *        one needs its new URL. `oldPath` is '' for a file older than trigger numbers
     * @param list<string> $replacedPresets each saved preset here that a preset of the file
     *        replaced, because the two had the same name, such as `Column preset "Mine"`
     * @param list<string> $switchedOff each schedule, trigger, and tag rule the import left off, with why
     * @param list<string> $notes everything else the import held back or could not resolve
     * @param string $exportedAt when the bundle was written, from its own metadata; '' when
     *        it does not say
     * @param int $version the bundle format that was read
     */
    public function __construct(
        public string $headline,
        public array  $counts,
        public string $tags,
        public array  $missingPaths,
        public array  $keysNeeded,
        public array  $changedTriggerUrls,
        public array  $replacedPresets,
        public array  $switchedOff,
        public array  $notes,
        public string $exportedAt,
        public int    $version,
    ) {}

    /** Whether anything landed. A bundle can be valid and still carry nothing. */
    public function landedSomething(): bool
    {
        foreach ($this->counts as $row) {
            if ($row['count'] > 0) {
                return true;
            }
        }

        return $this->tags !== '';
    }

    /** Whether there is anything the reader has to act on. */
    public function needsAttention(): bool
    {
        return $this->missingPaths !== [] || $this->keysNeeded !== [] || $this->changedTriggerUrls !== [] || $this->replacedPresets !== [] || $this->switchedOff !== [] || $this->notes !== [];
    }
}
