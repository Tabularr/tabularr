<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\MediaManager\MediaManagerUpdateOptionsResolver;

/**
 * Resolves the Ask Connections to Rescan box of a dialog, and the boxes that follow it.
 *
 * The box is live when a media manager or a media server takes this app's changes for the
 * paths, and `names` says which. One that is dead carries the reason each kind gave, because a
 * gray box with no sentence is a dead end. `reason` is empty exactly when `enabled` is true.
 *
 * @phpstan-import-type Answer from MediaManagerUpdateOptionsResolver
 * @phpstan-type AskAnswer = array{enabled: bool, label: string, reason: string, names: list<string>}
 */
final readonly class AskConnectionsOptionsResolver
{
    /** The option's name, the same in a dialog, the Run Task panel and the task monitor. */
    public const string LABEL = 'Ask Connections to Rescan';

    /**
     * The same words in a dialog's line of what follows the action. They name no connection,
     * because one request reaches every connection that covers the paths.
     */
    public const string SUMMARY = 'ask connections to rescan';

    public function __construct(
        private MediaManagerUpdateOptionsResolver $mediaManagers,
        private MediaServerNotifyOptionsResolver  $mediaServers,
    ) {}

    /**
     * @param list<string> $paths file and folder paths to consider
     * @return AskAnswer
     */
    public function resolve(array $paths): array
    {
        return $this->merge($this->mediaManagers->resolve($paths), $paths);
    }

    /**
     * The box and the Rename in Media Managers box that depends on it. The rename needs a media
     * manager that takes this app's changes and suggests file names, so a selection only a
     * media server covers offers none.
     *
     * @param list<string> $paths
     * @return array{ask: AskAnswer, rename: Answer}
     */
    public function resolveWithRename(array $paths): array
    {
        $answers = $this->mediaManagers->resolveUpdateAndRename($paths);

        return ['ask' => $this->merge($answers['update'], $paths), 'rename' => $answers['rename']];
    }

    /**
     * The box and the Delete dialog's unmonitor box, from one pass over the paths.
     *
     * @param list<string> $paths
     * @return array{ask: AskAnswer, unmonitor: Answer}
     */
    public function resolveWithUnmonitor(array $paths): array
    {
        $answers = $this->mediaManagers->resolveUpdateAndUnmonitor($paths);

        return ['ask' => $this->merge($answers['update'], $paths), 'unmonitor' => $answers['unmonitor']];
    }

    /**
     * The box of a dialog whose task tells the media manager itself, so it asks the media
     * servers alone.
     *
     * @param list<string> $paths
     * @return AskAnswer
     */
    public function resolveMediaServers(array $paths): array
    {
        $servers = $this->mediaServers->resolve($paths);

        return self::answer($servers['names'], $servers['reason']);
    }

    /**
     * @param array{names: list<string>, reason: string, ...} $managers
     * @param list<string> $paths
     * @return AskAnswer
     */
    private function merge(array $managers, array $paths): array
    {
        $servers = $this->mediaServers->resolve($paths);

        return self::answer(
            array_values(array_unique([...$managers['names'], ...$servers['names']])),
            trim($managers['reason'] . ' ' . $servers['reason']),
        );
    }

    /**
     * @param list<string> $names
     * @return AskAnswer
     */
    private static function answer(array $names, string $reason): array
    {
        return [
            'enabled' => $names !== [],
            'label'   => self::LABEL,
            'reason'  => $names === [] ? $reason : '',
            'names'   => $names,
        ];
    }
}
