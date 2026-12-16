<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * What the gate's programs run in, whatever shell started the gate.
 */
#[RequiresOperatingSystemFamily('Windows')]
#[RequiresPhpExtension('ffi')]
final class GateEnvironmentTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Enables a privilege Git Bash enables and one PowerShell enables, as far as this token has them. */
    private const string ENABLE = <<<'PHP'
        $k = FFI::cdef('void *GetCurrentProcess(void); uint32_t SetErrorMode(uint32_t mode); uint32_t GetErrorMode(void);', 'kernel32.dll');
        $a = FFI::cdef('int OpenProcessToken(void *process, uint32_t access, void **token); int LookupPrivilegeValueA(const char *system, const char *name, uint32_t *value); int AdjustTokenPrivileges(void *token, int all, void *state, uint32_t length, void *previous, uint32_t *returned);', 'advapi32.dll');
        $token = $a->new('void *');
        $a->OpenProcessToken($a->cast('void *', $k->GetCurrentProcess()), 0x28, FFI::addr($token));
        foreach (['SeBackupPrivilege', 'SeRestorePrivilege', 'SeDebugPrivilege'] as $name) {
            $state = $a->new('uint32_t[4]');
            $a->LookupPrivilegeValueA(null, $name, FFI::addr($state[1]));
            $state[0] = 1;
            $state[3] = 2;
            $a->AdjustTokenPrivileges($token, 0, $state, 0, null, null);
        }
        $k->SetErrorMode(1);
        PHP;

    private const string PRIVILEGES = 'preg_match_all("/^(Se\w+) .*Enabled/m", (string) shell_exec("%SystemRoot%\\\\System32\\\\whoami.exe /priv"), $on);';

    public function testEveryShellGivesTheSameEnvironment(): void
    {
        $plain = $this->asked('echo json_encode(GateEnvironment::base());', []);
        $other = $this->asked('echo json_encode(GateEnvironment::base());', [
            'PATH' => getenv('PATH') . ';C:\\elsewhere', 'MSYSTEM' => 'UCRT64', 'GIT_EDITOR' => 'vim', 'PHP_INI_SCAN_DIR' => 'C:\\elsewhere', 'A_SHELLS_OWN' => 'x',
        ]);

        self::assertSame($plain, $other);
        self::assertIsArray($plain);
        self::assertArrayHasKey('PATH', $plain);
        self::assertArrayNotHasKey('A_SHELLS_OWN', $plain);
        self::assertSame('true', $plain['GIT_EDITOR']);
        self::assertIsString($plain['PATH']);
        self::assertStringNotContainsString('C:\\elsewhere', $plain['PATH']);
        self::assertStringContainsString('\\usr\\bin', explode(';', $plain['PATH'])[1]);
    }

    /**
     * Git for Windows 2.56 moved its programs from mingw64 to ucrt64 and keeps a mingw64 folder that
     * holds only a stand-in for the credential manager, and Git Bash puts only the folder of its own
     * git.exe before its Unix tools.
     */
    public function testGitsProgramsComeFromTheFolderThatHoldsItsGit(): void
    {
        $git = $this->createTemporaryDirectory('gate-git');
        foreach (['bin', 'usr/bin', 'ucrt64/bin', 'mingw64/bin'] as $folder) {
            mkdir($git . '/' . $folder, 0o777, true);
        }
        touch($git . '/ucrt64/bin/git.exe');
        touch($git . '/mingw64/bin/git-credential-manager.exe');
        $windows = str_replace('/', '\\', $git);

        self::assertSame([$windows . '\\ucrt64\\bin', $windows . '\\usr\\bin'], \GateEnvironment::programFolders($git));

        unlink($git . '/ucrt64/bin/git.exe');
        rmdir($git . '/ucrt64/bin');
        touch($git . '/mingw64/bin/git.exe');

        self::assertSame([$windows . '\\mingw64\\bin', $windows . '\\usr\\bin'], \GateEnvironment::programFolders($git));
    }

    public function testOnlyThePrivilegesOfALogonStayEnabled(): void
    {
        $asked = $this->asked(
            self::ENABLE . self::PRIVILEGES . ' $before = $on[1]; GateEnvironment::settle(); ' . self::PRIVILEGES
            . ' echo json_encode(["before" => $before, "after" => $on[1], "mode" => $k->GetErrorMode()]);',
            [],
        );

        self::assertIsArray($asked);
        self::assertIsArray($asked['after']);
        if (self::among($asked['before']) === []) {
            self::markTestSkipped('This account has none of the privileges.');
        }
        self::assertContains('SeChangeNotifyPrivilege', $asked['after']);
        self::assertSame([], self::among($asked['after']));
        self::assertSame(0x8003, $asked['mode']);
    }

    /** @return list<string> the privileges a shell enables that are among those named */
    private static function among(mixed $named): array
    {
        self::assertIsArray($named);

        return array_values(array_filter(['SeBackupPrivilege', 'SeRestorePrivilege', 'SeDebugPrivilege'], static fn(string $name): bool => in_array($name, $named, true)));
    }

    /**
     * What PHP code says in a process of its own.
     *
     * @param array<string,string> $environment
     */
    private function asked(string $code, array $environment): mixed
    {
        $root = $this->createTemporaryDirectory('gate-environment');
        file_put_contents($root . '/ask.php', '<?php require ' . var_export(dirname(__DIR__, 3) . '/tools/gate/load.php', true) . ';' . $code);
        $inherited = [];
        foreach (getenv() as $name => $value) {
            // Windows refuses a digit-only name.
            if (preg_match('/^\d+$/', (string) $name) !== 1) {
                $inherited[$name] = $value;
            }
        }
        $process = proc_open(
            [PHP_BINARY, $root . '/ask.php'],
            [1 => ['file', $root . '/out', 'w'], 2 => ['file', $root . '/err', 'w']],
            $pipes,
            $root,
            $environment + $inherited,
        );
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process), (string) file_get_contents($root . '/err'));

        return json_decode((string) file_get_contents($root . '/out'), true, 16, JSON_THROW_ON_ERROR);
    }
}
