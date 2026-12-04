<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Core\Platform\HostPlatform;

/**
 * Whether this process's Windows token holds the Administrators group, which an installer that
 * needs administrator rights requires of the process that starts it.
 *
 * Setup started from a token without the group asks Windows for elevation, and a service in
 * session 0 cannot be given it, so Setup exits without installing while its start succeeded.
 * Measured on Windows 11 with a service on a scoped account: Setup exited 1 within a second
 * and wrote no log, and the app reported the installer launched.
 *
 * Membership is asked rather than the token's elevation, because a service's token reports
 * itself elevated whatever its account. The scoped account's service token read
 * TokenElevation 1 at High integrity while not holding the group, and LocalSystem's read 1
 * holding it. A service on LocalSystem or on an administrator's account holds the group. A
 * service on a scoped account, the way docs/NETWORK_STORAGE.md sets one up for a share,
 * does not, and neither does the Desktop shape's filtered token.
 *
 * The answer is read once per process, because a token does not change while the process
 * lives. Null means unknown: a POSIX host, or a PHP whose FFI cannot reach advapi32, and a
 * caller carries on as it did before asking.
 */
final class AdministratorToken
{
    /** `SECURITY_NT_AUTHORITY`, the authority that issues the built-in groups' SIDs. */
    private const int NT_AUTHORITY = 5;

    /** `SECURITY_BUILTIN_DOMAIN_RID`, then `DOMAIN_ALIAS_RID_ADMINS`: S-1-5-32-544. */
    private const int BUILTIN_DOMAIN = 32;

    private const int ADMINISTRATORS = 544;

    private bool $read = false;

    private ?bool $administrator = null;

    /** @param (\Closure(): ?bool)|null $reader A test passes the answer; null reads the token. */
    public function __construct(private readonly ?\Closure $reader = null) {}

    /** True when the token holds the Administrators group, false when not, null when unknown. */
    public function isAdministrator(): ?bool
    {
        if (!$this->read) {
            $this->administrator = $this->reader !== null ? ($this->reader)() : self::readToken();
            $this->read = true;
        }

        return $this->administrator;
    }

    /**
     * `CheckTokenMembership` of BUILTIN\Administrators through FFI, or null when FFI cannot be
     * used.
     *
     * A null token makes Windows check the calling thread's own token. Every FFI call is
     * `@`-suppressed as well as wrapped in a catch, for the reason
     * {@see \App\Core\Diagnostics\FilesystemTypeReader} gives: a CLI entry point's error handler
     * exits on a warning before a catch can run.
     */
    private static function readToken(): ?bool
    {
        if (HostPlatform::current()->isPosix() || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $advapi32 = @\FFI::cdef(
                'int AllocateAndInitializeSid(void *authority, unsigned char count, unsigned long s0, unsigned long s1,'
                . ' unsigned long s2, unsigned long s3, unsigned long s4, unsigned long s5, unsigned long s6,'
                . ' unsigned long s7, void **sid);'
                . ' int CheckTokenMembership(void *token, void *sid, int *member);'
                . ' void *FreeSid(void *sid);',
                'advapi32.dll',
            );
            $authority = @$advapi32->new('unsigned char[6]');
            @\FFI::memcpy($authority, "\0\0\0\0\0" . chr(self::NT_AUTHORITY), 6);
            $sid = @$advapi32->new('void *');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $allocated = @$advapi32->AllocateAndInitializeSid(\FFI::addr($authority), 2, self::BUILTIN_DOMAIN, self::ADMINISTRATORS, 0, 0, 0, 0, 0, 0, \FFI::addr($sid));
            if ($allocated === 0) {
                return null;
            }
            $member = @$advapi32->new('int');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $checked = @$advapi32->CheckTokenMembership(null, $sid, \FFI::addr($member));
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            @$advapi32->FreeSid($sid);

            // @phpstan-ignore property.notFound (FFI\CData exposes cdata at runtime)
            return $checked === 0 ? null : $member->cdata !== 0;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A token that cannot be read leaves the caller where it was before it asked.
            return null;
        }
    }
}
