<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ToolPathTrust;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins that a tool folder which takes new files counts as one the account can change, so a
 * program in it is not trusted on that folder's word, whatever step of the write probe failed
 * after the file was made.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ToolPathTrustRefusedDeleteTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFolderThatTakesNewFilesAndRefusesTheirDeleteCanBeChanged(): void
    {
        require_once __DIR__ . '/../../../Support/Files/IsWritableSaysNo.php';
        require_once __DIR__ . '/../../../Support/Files/ProbeDeleteRefused.php';
        $folder = $this->createTemporaryDirectory('tool-nodelete');
        $canChange = new \ReflectionMethod(ToolPathTrust::class, 'canChange');

        self::assertTrue($canChange->invoke(null, $folder));
    }

    public function testAFolderThatTakesNewFilesAndRefusesToReadThemBackCanBeChanged(): void
    {
        require_once __DIR__ . '/../../../Support/Files/IsWritableSaysNo.php';
        require_once __DIR__ . '/../../../Support/Files/ProbeReadBackRefused.php';
        $folder = $this->createTemporaryDirectory('tool-noread');
        $canChange = new \ReflectionMethod(ToolPathTrust::class, 'canChange');

        self::assertTrue($canChange->invoke(null, $folder));
    }
}
