<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Files\ProcessOwner;
use App\Core\Logging\ConsoleOutput;
use App\Core\Platform\HostPlatform;

/**
 * Runs a command that root started as the account that owns the data root.
 *
 * A file root creates there is one the app cannot write afterwards, such as a log, a lock, or a
 * restored database. The bundled runtime has no call to change its own account, so the command
 * starts itself again through `setpriv`, which every supported Linux system has.
 */
final class DataRootAccount
{
    private const array SETPRIV = ['/usr/bin/setpriv', '/bin/setpriv'];

    /** What `setpriv` exits with when it may not change the account. The script never does. */
    private const int REFUSED = 127;

    private function __construct() {}

    /**
     * Runs the script as that account and returns its exit code, or null when this process
     * already runs as the right one or may not change it, as in a container without that right.
     *
     * @param list<string> $scriptAndArguments
     */
    public static function runAsOwner(array $scriptAndArguments): ?int
    {
        $prefix = self::prefixFor(AppDataRoot::resolve(), AppDataRoot::runtimeDir(), ProcessOwner::effectiveUid(), (string) @file_get_contents('/etc/passwd'));
        if ($prefix === null) {
            return null;
        }
        // Its console is this command's own, so the lines are read there.
        // A relative data root is named whole, because the child starts in another folder.
        $dataRoot = getenv(AppDataRoot::ENV_VAR);
        $environment = ProcessEnvironment::forChild([
            ConsoleOutput::ENV_VAR => '0',
            ...(is_string($dataRoot) && $dataRoot !== '' ? [AppDataRoot::ENV_VAR => (string) (realpath($dataRoot) ?: $dataRoot)] : []),
        ]);
        if ($environment->isFailure()) {
            return null;
        }
        // The account may not enter the folder root started the command in.
        $process = @proc_open(
            [...$prefix, ...PhpCliCommand::prefix(), ...$scriptAndArguments],
            [STDIN, STDOUT, STDERR],
            $pipes,
            '/',
            $environment->getValue(),
        );

        $exitCode = $process === false ? self::REFUSED : proc_close($process);

        return $exitCode === self::REFUSED ? null : $exitCode;
    }

    /**
     * The command line that runs what follows it as the account that owns the data root, or null
     * when none is needed. Root keeps a data root of its own, as in a container that runs as root.
     *
     * @param string $accounts The contents of `/etc/passwd`, which say whether the account has groups.
     * @return list<string>|null
     */
    public static function prefixFor(string $dataRoot, string $runtimeDir, ?int $uid, string $accounts): ?array
    {
        if ($uid !== 0 || HostPlatform::current() !== HostPlatform::Linux) {
            return null;
        }
        $directory = is_dir($runtimeDir) ? $runtimeDir : $dataRoot;
        $owner = @fileowner($directory);
        $group = @filegroup($directory);
        $setpriv = array_find(self::SETPRIV, static fn(string $path): bool => is_executable($path));
        if ($owner === false || $owner === 0 || $group === false || $setpriv === null) {
            return null;
        }
        $named = preg_match('/^[^:\n]*:[^:\n]*:' . $owner . ':/m', $accounts) === 1;

        return [$setpriv, '--reuid=' . $owner, '--regid=' . $group, $named ? '--init-groups' : '--clear-groups', '--'];
    }
}
