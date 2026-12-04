<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Stand-in for App\Tasks\Batch\Processors\AbstractBatchProcessor in the
 * MutatingTaskMustClaimRule fixture. Autoloadable (own PSR-4 file) because the
 * rule walks getParentClassesNames() on the fixture task classes, which needs
 * the parent resolvable through the ReflectionProvider.
 */
abstract class FakeBatchProcessorBase
{
    public function processItem(string $item): string
    {
        return 'noop';
    }

    protected function claimFileForMutation(string $item): string
    {
        return 'claimed';
    }
}
