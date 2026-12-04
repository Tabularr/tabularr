<?php

declare(strict_types=1);

namespace Site\Release;

/**
 * The checkout a tree is cut from, and the reasons it cannot be a release.
 *
 * A release is cut from `master` with a clean working tree and every shot present. A preview
 * tree is built anyway and carries its reasons in its stamp, so the upload plan can refuse it.
 *
 * @phpstan-type StampArray array{commit: string, branch: string, built: string, preview: bool, reasons: list<string>}
 */
final readonly class ReleaseState
{
    public const string BRANCH = 'master';

    /** The stamp a tree carries, written last, so a tree without it failed its checks. */
    public const string STAMP_FILE = 'data/release.json';

    /**
     * @param list<string> $changed      Each changed, untracked or ignored file, as `git status` lists it.
     * @param list<string> $missingShots Each shot a page shows that has no file, as `ShotChecker` words it.
     */
    public function __construct(
        public string $commit,
        public string $branch,
        public array $changed,
        public array $missingShots,
    ) {}

    /**
     * @return list<string> One line per reason, empty for a commit that can be released.
     */
    public function reasons(): array
    {
        $reasons = [];
        if ($this->branch !== self::BRANCH) {
            $reasons[] = sprintf('The checkout is on %s, and a release is cut from %s.', $this->branch, self::BRANCH);
        }
        if ($this->changed !== []) {
            $reasons[] = sprintf('The working tree has %d changed, untracked or ignored files, the first %s.', count($this->changed), trim($this->changed[0]));
        }

        return [...$reasons, ...$this->missingShots];
    }

    /**
     * @param string $built The time the tree was built, in ISO 8601.
     * @return StampArray
     */
    public function stamp(string $built): array
    {
        $reasons = $this->reasons();

        return [
            'commit'  => $this->commit,
            'branch'  => $this->branch,
            'built'   => $built,
            'preview' => $reasons !== [],
            'reasons' => $reasons,
        ];
    }
}
