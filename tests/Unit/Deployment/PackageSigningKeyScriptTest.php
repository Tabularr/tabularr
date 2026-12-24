<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The script that makes the package repository's signing key, run on throwaway keys.
 */
final class PackageSigningKeyScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * @return iterable<string, array{array<string, string>, list<string>, string}>
     */
    public static function keyRefusals(): iterable
    {
        yield 'a test key with the real address' => [['TABULARR_TEST_KEY_NAME' => 'Lab <contact@tabularr.com>'], ['new', '--home', 'home', '--backup', 'backup'], "must not carry the real key's address"];
        yield 'the real key with nobody at a terminal' => [[], ['new', '--home', 'home', '--backup', 'backup'], 'run this in a terminal'];
        yield 'a home inside a repository' => [['TABULARR_TEST_KEY_NAME' => 'Lab <lab@lab.test>'], ['new', '--home', 'repository/home', '--backup', 'backup'], 'is inside a repository'];
        yield 'a backup inside a repository' => [['TABULARR_TEST_KEY_NAME' => 'Lab <lab@lab.test>'], ['new', '--home', 'home', '--backup', 'repository/backup'], 'is inside a repository'];
        yield 'a key with no backup' => [['TABULARR_TEST_KEY_NAME' => 'Lab <lab@lab.test>'], ['new', '--home', 'home'], '--backup is required'];
        yield 'dropping a key that still signs' => [['TABULARR_TEST_KEY_NAME' => 'Lab <lab@lab.test>'], ['drop', 'ABCD', '--home', 'home', '--backup', 'backup'], 'no retired key has the fingerprint'];
    }

    /**
     * @param array<string, string> $environment
     * @param list<string> $arguments
     */
    #[DataProvider('keyRefusals')]
    public function testTheKeyScriptRefuses(array $environment, array $arguments, string $reason): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host.');
        }
        $folder = $this->createTemporaryDirectory('signing-key');
        mkdir($folder . '/repository/.git', 0o777, true);
        $script  = str_replace('\\', '/', dirname(__DIR__, 3)) . '/deploy/repository/make-key.sh';
        $process = new Process(
            [$bash, '-c', 'command -v gpg >/dev/null || { echo no-gpg; exit 0; }; exec bash "$@"', 'bash', $script, ...$arguments],
            $folder,
            ['TABULARR_TEST_KEY_NAME' => false, ...$environment],
        );
        $process->setTimeout(60);
        $process->run();
        if (trim($process->getOutput()) === 'no-gpg') {
            self::markTestSkipped('No gpg on this host.');
        }

        self::assertNotSame(0, $process->getExitCode(), 'The script went on.');
        self::assertStringContainsString($reason, $process->getErrorOutput());
        self::assertSame([], glob($folder . '/home/gnupg/private-keys-v1.d/*.key') ?: [], 'The script made a key before it refused.');
    }

    /**
     * A gpg with the same commands and no cryptography. The real one waits for its agent, which
     * takes minutes on a busy Windows machine, and the lab runs the script with it. It reads what it
     * signs, as the real one does, because the script's `echo` into it otherwise fails with a broken
     * pipe on a busy machine, where the stand-in can end before the `echo` writes.
     */
    private const string GPG = <<<'SH'
        #!/bin/bash
        store="$GNUPGHOME/keys" action="" out=/dev/stdout armor=0
        keys=()
        while [ $# -gt 0 ]; do
            case "$1" in
            --output) out="$2"; shift ;;
            --export-options | --pinentry-mode | --passphrase | --keyid-format | --faked-system-time) shift ;;
            --local-user) keys+=("$2"); shift ;;
            --quick-generate-key | --list-secret-keys | --list-keys | --export | --export-secret-keys | --import | --import-ownertrust | --detach-sign) action="$1" ;;
            --*) ;;
            *) keys+=("$1") ;;
            esac
            shift
        done
        [ -f "$store" ] || : >"$store"
        mapfile -t held <"$store"
        case "$action" in
        --quick-generate-key) printf '%040d\n' "$((${#held[@]} + 1))" >>"$store" ;;
        --list-secret-keys) [ "${#held[@]}" -eq 0 ] || printf 'sec:\nfpr:::::::::%s:\n' "${held[@]}" ;;
        --export) printf 'PUBLIC %s\n' "${keys[@]}" >"$out" ;;
        --export-secret-keys) printf 'SECRET %s\n' "${keys[@]}" >"$out" ;;
        --import) sed -n 's/^SECRET //p' "${keys[@]}" >>"$store" ;;
        --detach-sign) cat >/dev/null; [[ " ${held[*]} " == *" ${keys[0]} "* ]] ;;
        esac
        SH;

    /**
     * A second copy of a backup is opened as a computer that has only the copy would.
     */
    public function testACopyOfTheBackupIsOpenedAndAnOlderOrDamagedOneIsRefused(): void
    {
        $said = $this->withStandInGpg(<<<'SH'
            check() { bash "$key" check --from "$1" --home home >check.txt 2>&1; echo "$? $(tail -1 check.txt)"; }
            mkdir -p home stick/key
            printf 'SECRET %s\n' ONE >stick/key/secret-ONE.asc
            printf 'SECRET %s\n' TWO >stick/key/secret-TWO.asc
            echo TWO >stick/key/sign-with
            echo ONE >stick/key/verify-with
            : >stick/key/dropped
            check stick/key
            cp stick/key/sign-with stick/key/verify-with stick/key/dropped home/
            check stick/key
            echo THREE >>home/sign-with
            check stick/key
            rm home/*
            : >stick/key/secret-ONE.asc
            check stick/key
            : >stick/key/secret-TWO.asc
            check stick/key
            SH);

        self::assertSame(<<<'OUT'
            0 [key] every key in stick/key opened and signed
            0 [key] every key in stick/key opened and signed
            1 [key] stopped: the backup in stick/key is another one than this computer's key, such as an older copy. Copy the newest again
            1 [key] stopped: the backup of ONE does not open. Copy the newest backup again, and check that copy
            1 [key] stopped: the backup of TWO does not sign. Copy the newest backup again, and check that copy
            OUT, $said);
    }

    /**
     * A key through its whole life, with each step's effect on the files.
     */
    public function testAKeyIsReplacedRetiredDroppedKeptAndRestored(): void
    {
        $said = $this->withStandInGpg(<<<'SH'
            run() { bash "$key" "$@" --home home; }
            count() { mapfile -t lines <"home/$1"; printf %s "${#lines[@]}"; }
            public() { count public/tabularr.gpg; }
            say() { echo "$1: signs $(count sign-with), retired $(count verify-with), dropped $(count dropped), published $(public)"; }
            # The trial of the backup has nowhere to go, so the first run stops before it changes the home.
            TMPDIR="$PWD/nowhere" run new --backup stick >/dev/null 2>&1 && echo "new went on without a tried backup"
            echo "after a failed backup: signs $(count sign-with)"
            run new --backup stick >new.txt
            grep -q 'goes on with it' new.txt && say new
            [ "$(count gnupg/keys)" = 1 ] && echo "one key"
            first="$(cat home/sign-with)"
            run replace --backup stick >/dev/null
            say replace
            second="$(tail -1 home/sign-with)"
            [ "$(head -1 home/sign-with)" = "$first" ] && echo "the older key comes first"
            before="$(cksum <home/public/tabularr.gpg)"
            run retire "$first" --backup stick >/dev/null
            say retire
            [ "$(cksum <home/public/tabularr.gpg)" = "$before" ] && echo "the public files did not change"
            run drop "$first" --backup stick >/dev/null
            say drop
            run keep "$first" --backup stick >/dev/null
            say keep
            mv home gone
            run restore --from stick/tabularr-signing-key >/dev/null 2>restore.txt
            say restore
            [ "$(cat home/sign-with)" = "$second" ] && echo "the new key signs after the restore"
            cmp home/public/superseded.txt gone/public/superseded.txt && cmp home/public/tabularr.asc gone/public/tabularr.asc && echo "the same public files"
            run restore --from stick/tabularr-signing-key >/dev/null 2>&1 || echo "a second restore is refused"
            ls -d home/.step-* gone/.step-* 2>/dev/null
            exit 0
            SH);

        self::assertSame(<<<'OUT'
            after a failed backup: signs 0
            new: signs 1, retired 0, dropped 0, published 1
            one key
            replace: signs 2, retired 0, dropped 0, published 2
            the older key comes first
            retire: signs 1, retired 1, dropped 0, published 2
            the public files did not change
            drop: signs 1, retired 0, dropped 1, published 1
            keep: signs 1, retired 1, dropped 0, published 2
            restore: signs 1, retired 1, dropped 0, published 2
            the new key signs after the restore
            the same public files
            a second restore is refused
            OUT, $said);
    }

    /** Runs a script beside the key script's stand-in for gpg, and answers what it printed. */
    private function withStandInGpg(string $script): string
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host.');
        }
        $folder = $this->createTemporaryDirectory('key-life');
        mkdir($folder . '/bin');
        file_put_contents($folder . '/bin/gpg', self::GPG);
        file_put_contents($folder . '/bin/gpgconf', "#!/bin/bash\n");
        chmod($folder . '/bin/gpg', 0o755);
        chmod($folder . '/bin/gpgconf', 0o755);
        $script  = "key=\"\$1\"\ncd \"\$2\"\nexport PATH=\"\$PWD/bin:\$PATH\"\n" . $script;
        $key     = str_replace('\\', '/', dirname(__DIR__, 3)) . '/deploy/repository/make-key.sh';
        $process = new Process([$bash, '-c', $script, 'bash', $key, str_replace('\\', '/', $folder)], $folder, ['TABULARR_TEST_KEY_NAME' => 'Lab <lab@lab.test>']);
        $process->setTimeout(240);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return trim(str_replace("\r", '', $process->getOutput()));
    }

    /** Git for Windows' bash on Windows, and the system bash elsewhere. */
    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }

        $git = new Process(['git', '--exec-path']);
        // The limit of the script's own runs above, because a busy computer once took over a minute to start Git.
        $git->setTimeout(240);
        $git->run();
        if (!$git->isSuccessful()) {
            return null;
        }
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
