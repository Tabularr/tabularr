<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

// Fixture for MutatingTaskMustClaimRule. FakeBatchProcessorBase and
// FakeTaskAttribute live in their own autoloadable files (the rule resolves
// them through the ReflectionProvider); this file holds the analyzed cases.

// OK: mutating task that claims inside processItem.
#[FakeTaskAttribute(id: 'good-mutator', mutatesFiles: true)]
class MutatingTaskWithClaim extends FakeBatchProcessorBase
{
    public function processItem(string $item): string
    {
        $claim = $this->claimFileForMutation($item);
        return $claim . ':renamed';
    }
}

// OK: the claim call may live in a private helper of the class.
#[FakeTaskAttribute(id: 'helper-mutator', mutatesFiles: true)]
class MutatingTaskWithClaimInHelper extends FakeBatchProcessorBase
{
    public function processItem(string $item): string
    {
        return $this->doMutate($item);
    }

    private function doMutate(string $item): string
    {
        return $this->claimFileForMutation($item) . ':muxed';
    }
}

// OK: file-safe task never claims.
#[FakeTaskAttribute(id: 'finder', mutatesFiles: false)]
class NonMutatingTask extends FakeBatchProcessorBase
{
    public function processItem(string $item): string
    {
        return 'found:' . $item;
    }
}

// OK: mutating task with no processItem of its own (batch-level renamer).
#[FakeTaskAttribute(id: 'dir-renamer', mutatesFiles: true)]
class MutatingTaskWithoutProcessItem extends FakeBatchProcessorBase
{
    public function beforeBatchWork(string $title): string
    {
        return 'renamed-dir:' . $title;
    }
}

// FLAGGED: mutating task with processItem and no claim call anywhere.
#[FakeTaskAttribute(id: 'bad-mutator', mutatesFiles: true)]
class MutatingTaskWithoutClaim extends FakeBatchProcessorBase
{
    public function processItem(string $item): string
    {
        return 'renamed-without-claim:' . $item;
    }
}

// FLAGGED: attribute omits mutatesFiles. The runtime default is fail-closed true.
#[FakeTaskAttribute(id: 'implicit-mutator')]
class ImplicitlyMutatingTaskWithoutClaim extends FakeBatchProcessorBase
{
    public function processItem(string $item): string
    {
        return 'edited-without-claim:' . $item;
    }
}
