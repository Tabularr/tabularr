<?php

declare(strict_types=1);

/**
 * What the gate's programs run in, which is the same from every shell.
 *
 * On Windows their environment is the one Windows gives a new logon, with Git's own programs first
 * on `PATH`, and their privileges are the ones a logon enables. Without that, Git Bash starts them
 * with privileges to read every file, and PowerShell finds another `sh` than Git Bash does.
 */
final class GateEnvironment
{
    /** What a shell off Windows may hand on. */
    private const string KEPT = '/^(?:PATH|HOME|USER|LOGNAME|LANG|TMPDIR|TZ|SHELL|(?:HTTPS?|NO|ALL)_PROXY|(?:LC|XDG|GATE|TABULARR|COMPOSER|NPM_CONFIG|NVM|SSL|LD|DYLD)_.*)$/i';

    private const int TOKEN_PRIVILEGES = 3;
    private const int ENABLED_BY_DEFAULT = 1;
    private const int ENABLED = 2;

    /** @var array<string,string>|null */
    private static ?array $base = null;

    /**
     * The environment every program of a run starts from.
     *
     * @return array<string,string>
     */
    public static function base(): array
    {
        return self::$base ??= self::build();
    }

    /** One of its variables, or an empty string. */
    public static function value(string $name): string
    {
        foreach (self::base() as $known => $value) {
            if (strcasecmp($known, $name) === 0) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Gives this process, and what it starts, the privileges and the error mode a new logon has.
     *
     * A program that crashes then ends, where a shell's own mode can leave it waiting in a dialog.
     */
    public static function settle(): void
    {
        $windows = DIRECTORY_SEPARATOR === '\\' ? self::windows() : null;
        if ($windows === null) {
            return;
        }
        [$kernel32, $advapi32] = $windows;
        // SEM_FAILCRITICALERRORS, SEM_NOGPFAULTERRORBOX, and SEM_NOOPENFILEERRORBOX.
        $kernel32->SetErrorMode(0x8003);
        $token = self::token($windows);
        $length = $advapi32->new('uint32_t');
        if ($token === null) {
            return;
        }
        $advapi32->GetTokenInformation($token, self::TOKEN_PRIVILEGES, null, 0, FFI::addr($length));
        $bytes = $advapi32->new('uint32_t[' . max(1, intdiv($length->cdata + 3, 4)) . ']');
        if ($advapi32->GetTokenInformation($token, self::TOKEN_PRIVILEGES, $bytes, $length->cdata, FFI::addr($length)) !== 0) {
            // A count, and then a low and a high identifier with the flags of each privilege.
            for ($index = 0; $index < $bytes[0]; $index++) {
                $flags = $bytes[$index * 3 + 3];
                $bytes[$index * 3 + 3] = ($flags & self::ENABLED_BY_DEFAULT) !== 0 ? self::ENABLED : 0;
            }
            $advapi32->AdjustTokenPrivileges($token, 0, $bytes, 0, null, null);
        }
        $kernel32->CloseHandle($token);
    }

    /**
     * The folders of Git's own programs that Git Bash puts first on its path: the one folder of the
     * platform that holds its git.exe, and then its Unix tools.
     *
     * Git Bash puts only the folder of its own platform there. Git for Windows 2.56 moved its
     * programs from mingw64 to ucrt64 and keeps a mingw64 folder that holds only a stand-in for the
     * credential manager, so a folder counts only when it holds git.exe. An install in which none
     * does gives the first platform folder that is there.
     *
     * @return list<string>
     */
    public static function programFolders(string $git): array
    {
        $platforms = array_values(array_filter(['ucrt64', 'mingw64', 'clangarm64'], static fn(string $part): bool => is_dir($git . '/' . $part . '/bin')));
        $withGit = array_values(array_filter($platforms, static fn(string $part): bool => is_file($git . '/' . $part . '/bin/git.exe')));
        $parts = [...array_slice($withGit === [] ? $platforms : $withGit, 0, 1), ...(is_dir($git . '/usr/bin') ? ['usr'] : [])];

        return array_map(static fn(string $part): string => str_replace('/', '\\', $git . '/' . $part . '/bin'), $parts);
    }

    /** The folder of the Git for Windows a path finds first, or null. */
    public static function git(string $path): ?string
    {
        $program = GateProcess::find('git', $path);
        for ($folder = $program === null ? '' : dirname(str_replace('\\', '/', $program)); strlen($folder) > 3; $folder = dirname($folder)) {
            if (is_file($folder . '/bin/sh.exe') && is_dir($folder . '/usr/bin')) {
                return $folder;
            }
        }

        return null;
    }

    /** @return array<string,string> */
    private static function build(): array
    {
        $inherited = [];
        foreach (getenv() as $name => $value) {
            // A digit-only name comes as an int key, and Windows refuses the whole block over it.
            if (is_string($name)) {
                $inherited[$name] = $value;
            }
        }
        $windows = DIRECTORY_SEPARATOR === '\\';
        $logon = $windows ? self::logon() : array_filter(
            $inherited,
            static fn(string $name): bool => preg_match(self::KEPT, $name) === 1,
            ARRAY_FILTER_USE_KEY,
        );
        $base = $logon ?? $inherited;
        // An editor or a password prompt would wait for a person who is not there.
        $base = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_EDITOR' => 'true', 'XDEBUG_MODE' => 'off'] + $base;
        if ($windows && $logon !== null) {
            $base = self::withGitFirst($base, (string) getenv('PATH'));
        }

        return $base;
    }

    /**
     * Puts the folders of Git's own programs first on the path, as Git Bash does.
     *
     * @param array<string,string> $base
     * @param string $shells the path of the shell, which is asked when a logon's finds no Git
     * @return array<string,string>
     */
    private static function withGitFirst(array $base, string $shells): array
    {
        $git = null;
        $folders = [];
        foreach ($base as $name => $value) {
            $git ??= strcasecmp($name, 'PATH') === 0 ? self::git($value) : null;
        }
        $git ??= self::git($shells);
        $folders = $git === null ? [] : self::programFolders($git);
        foreach ($base as $name => $value) {
            if (strcasecmp($name, 'PATH') === 0) {
                unset($base[$name]);
                array_push($folders, ...explode(';', $value));
            }
        }
        $base['PATH'] = implode(';', array_values(array_unique(array_filter($folders, static fn(string $folder): bool => $folder !== ''))));

        return $base;
    }

    /**
     * The environment a new logon of this user gets, or null when Windows does not say.
     *
     * @return array<string,string>|null
     */
    private static function logon(): ?array
    {
        $windows = self::windows();
        $token = $windows === null ? null : self::token($windows);
        if ($windows === null || $token === null) {
            return null;
        }
        [$kernel32, , $userenv] = $windows;
        $block = $userenv->new('uint16_t *');
        $made = $userenv->CreateEnvironmentBlock(FFI::addr($block), $token, 0);
        $kernel32->CloseHandle($token);
        if ($made === 0) {
            return null;
        }
        $environment = [];
        for ($at = 0; $block[$at] !== 0; $at++) {
            $line = '';
            for (; $block[$at] !== 0; $at++) {
                $line .= pack('v', $block[$at]);
            }
            // A value that is no UTF-16 text is left out.
            $line = (string) @iconv('UTF-16LE', 'UTF-8', $line);
            $equals = strlen($line) > 1 ? strpos($line, '=', 1) : false;
            if ($equals !== false && !ctype_digit(substr($line, 0, $equals))) {
                $environment[substr($line, 0, $equals)] = substr($line, $equals + 1);
            }
        }
        $userenv->DestroyEnvironmentBlock($block);

        return $environment;
    }

    /** @param array{FFI, FFI, FFI} $windows */
    private static function token(array $windows): ?FFI\CData
    {
        [$kernel32, $advapi32] = $windows;
        $token = $advapi32->new('void *');
        // TOKEN_DUPLICATE, TOKEN_QUERY, and TOKEN_ADJUST_PRIVILEGES.
        $opened = $advapi32->OpenProcessToken($advapi32->cast('void *', $kernel32->GetCurrentProcess()), 0x2 | 0x8 | 0x20, FFI::addr($token));

        return $opened === 0 ? null : $token;
    }

    /** @return array{FFI, FFI, FFI}|null */
    private static function windows(): ?array
    {
        if (!extension_loaded('ffi')) {
            return null;
        }
        try {
            return [
                FFI::cdef('void *GetCurrentProcess(void); int CloseHandle(void *handle); uint32_t SetErrorMode(uint32_t mode);', 'kernel32.dll'),
                FFI::cdef(
                    'int OpenProcessToken(void *process, uint32_t access, void **token);
                     int GetTokenInformation(void *token, int cls, void *info, uint32_t length, uint32_t *returned);
                     int AdjustTokenPrivileges(void *token, int disableAll, void *state, uint32_t length, void *previous, uint32_t *returned);',
                    'advapi32.dll',
                ),
                FFI::cdef('int CreateEnvironmentBlock(uint16_t **block, void *token, int inherit); int DestroyEnvironmentBlock(uint16_t *block);', 'userenv.dll'),
            ];
        } catch (FFI\Exception) {
            return null;
        }
    }
}
