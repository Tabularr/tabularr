<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Keeps diagnostics from value readers inside a disposable data root for each test. */
trait PinsADataRootForDiagnostics
{
    use PinsATemporaryDataRoot;

    #[Before]
    protected function prepareDiagnosticDataRoot(): void
    {
        $this->pinTemporaryDataRoot();
    }

    #[After]
    protected function removeDiagnosticDataRoot(): void
    {
        $this->unpinTemporaryDataRoot();
    }
}
