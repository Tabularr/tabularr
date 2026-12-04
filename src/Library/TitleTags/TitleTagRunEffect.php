<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

/** What a run does to the files it reaches, which decides the safety policies that refuse it. */
final readonly class TitleTagRunEffect
{
    /**
     * @param bool $changesFiles Whether the run changes, renames, moves, or removes a file it is given.
     * @param bool $removesFiles Whether it takes the file away and puts nothing made from it in its place.
     */
    public function __construct(
        public bool $changesFiles,
        public bool $removesFiles = false,
        public bool $dryRun = false,
    ) {}

    /**
     * A write that takes an existing file's name. The file leaves the library and the new one
     * is not made from it, so every policy type refuses it.
     */
    public static function replacement(): self
    {
        return new self(changesFiles: true, removesFiles: true);
    }

    /** Whether a policy of this type refuses the change. */
    public function isRefusedBy(string $policyType): bool
    {
        return $this->changesFiles && match ($policyType) {
            TitleTagPolicyService::BLOCK_MUTATION      => true,
            TitleTagPolicyService::PROTECT_DESTRUCTIVE => $this->removesFiles,
            TitleTagPolicyService::REQUIRE_DRY_RUN     => !$this->dryRun,
            // A stored type this version does not know protects as the strictest one does.
            default                                    => true,
        };
    }
}
