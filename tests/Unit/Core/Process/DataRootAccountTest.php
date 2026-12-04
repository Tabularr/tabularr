<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\DataRootAccount;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A command root starts runs again as the account that owns the data root. */
final class DataRootAccountTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testNoOtherAccountThanRootStartsAgain(): void
    {
        $root = $this->createTemporaryDirectory('data-root-account');

        self::assertNull(DataRootAccount::prefixFor($root, $root . '/runtime', 1000, ''));
        self::assertNull(DataRootAccount::prefixFor($root, $root . '/runtime', null, ''));
        if (HostPlatform::current() !== HostPlatform::Linux) {
            self::assertNull(DataRootAccount::prefixFor($root, $root . '/runtime', 0, ''), 'only Linux has setpriv');
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testRootStartsAgainAsTheOwnerOfTheRuntimeFolder(): void
    {
        $root = $this->createTemporaryDirectory('data-root-account');
        $owner = fileowner($root);
        if ($owner === 0 || !is_executable('/usr/bin/setpriv')) {
            self::assertNull(DataRootAccount::prefixFor($root, $root . '/runtime', 0, ''));

            return;
        }
        $ids = ['/usr/bin/setpriv', '--reuid=' . $owner, '--regid=' . filegroup($root)];

        self::assertSame([...$ids, '--clear-groups', '--'], DataRootAccount::prefixFor($root, $root . '/runtime', 0, ''));
        self::assertSame(
            [...$ids, '--init-groups', '--'],
            DataRootAccount::prefixFor($root, $root . '/runtime', 0, "root:x:0:0::/:/bin/sh\ntabularr:x:" . $owner . ":1::/:/bin/sh\n"),
        );
    }
}
