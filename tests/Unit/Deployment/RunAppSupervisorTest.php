<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `deploy/run-app.sh` under bash against a fake `frankenphp`, for the start paths a lab
 * sweep changed.
 *
 * The fake answers `php-cli provision.php` and `php-cli render-caddyfile.php` with the exit
 * codes a case asks for, and a render given FAKE_RENDER_ROOT writes the Caddyfile on the port that
 * config.json names, as the real render does. FAKE_RENDER_ERROR fails every render from the
 * FAKE_RENDER_ERROR_FROM-th one on with FAKE_RENDER_EXIT. `run` either exits at once or writes the
 * next intent from `<data root>/intents`, else a shutdown, and waits for the supervisor's SIGTERM.
 * Before it writes the intent it moves `config-saved-before-intent.json` over config.json, as a
 * person who saves a setting and then chooses Restart does. Every run is
 * recorded in `<data root>/runs`, so a case can assert how many servers were started. A look at
 * the port that runs its whole time is recorded in `checks-waited-out`, and one that a stop ends
 * in `checks-ended`. Each look is in `checks-ready` once a stop can end it. A server told to end
 * after it was seen listening waits for the supervisor to say that it saw it. The wait in `run`
 * ends itself after 1,200 naps of 0.1 seconds, because a case that times out kills only the
 * Windows process tree, and Git for Windows' bash leaves a background fake outside it.
 * Exported functions stand in for macOS's `uname` and `launchctl`, because Git for Windows'
 * bash puts its own folders before a PATH it is given, and the fake `launchctl` names the
 * supervisor as its service's pid unless a case says otherwise. On Windows the bash is Git
 * for Windows', never the WSL launcher in System32.
 */
final class RunAppSupervisorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * How long a case waits for the supervisor before it calls it hung. A start runs dozens of
     * small processes, so a case that takes 5 seconds on a quiet machine took 107 seconds while a
     * landing ran beside other test runs, and one that takes 16 seconds ran past 120.
     */
    private const int WAIT_SECONDS = 300;

    /**
     * How long the supervisor waits in the cases whose launcher ends during the wait. One that
     * missed its launcher's end is still waiting when this has passed, or has started again.
     */
    private const int LAUNCHERS_WAIT_SECONDS = 60;

    private const string FAKE_FRANKENPHP = <<<'BASH'
        #!/bin/bash
        idle() {
            naps=0
            while [ "$naps" -lt 1200 ]; do sleep 0.1; naps=$((naps + 1)); done
            echo idled >> "$TABULARR_DATA_DIR/holds-idled"
            exit 0
        }
        echo "$PPID" > "$TABULARR_DATA_DIR/fake-parent"
        case "$1" in
            php-cli)
                case "$2" in
                    */provision.php)
                        echo "provision" >> "$TABULARR_DATA_DIR/provisions"
                        echo "${NOTIFY_SOCKET:-none}" >> "$TABULARR_DATA_DIR/sockets-seen"
                        [ -z "${FAKE_PROVISION_SAYS:-}" ] || echo "$FAKE_PROVISION_SAYS" >&2
                        exit "${FAKE_PROVISION_EXIT:-0}"
                        ;;
                    */notify-status.php)
                        echo "php $3 on ${NOTIFY_SOCKET:-none}" >> "$TABULARR_DATA_DIR/statuses"
                        exit 0
                        ;;
                    */render-caddyfile.php)
                        echo attempt >> "$TABULARR_DATA_DIR/render-attempts"
                        if [ -n "${FAKE_RENDER_ERROR:-}" ] && [ "$(wc -l < "$TABULARR_DATA_DIR/render-attempts")" -ge "${FAKE_RENDER_ERROR_FROM:-1}" ]; then
                            echo "$FAKE_RENDER_ERROR" >&2
                            exit "${FAKE_RENDER_EXIT:-1}"
                        fi
                        if [ -n "${FAKE_RENDER_ROOT:-}" ]; then
                            port="$(sed -nE 's/.*"server[.]port"[[:space:]]*:[[:space:]]*([0-9]+).*/\1/p' "$TABULARR_DATA_DIR/config.json" | head -n 1)"
                            printf '{\n\tadmin 127.0.0.1:2019\n}\n:%s {\n\troot * "%s"\n\tphp_server {\n\t\troot "%s"\n\t}\n}\n' \
                                "${port:-7676}" "$FAKE_RENDER_ROOT" "$FAKE_RENDER_ROOT" > "$TABULARR_DATA_DIR/runtime/Caddyfile"
                            echo "render ${port:-7676}" >> "$TABULARR_DATA_DIR/renders"
                        fi
                        exit 0
                        ;;
                    */check-port.php)
                        shift 2
                        echo "check $*" >> "$TABULARR_DATA_DIR/port-checks"
                        cat "$TABULARR_DATA_DIR/runtime/startup/startup-issue.txt" >> "$TABULARR_DATA_DIR/issues-seen" 2>/dev/null
                        cat "${RUNTIME_DIRECTORY:-/nonexistent}/startup-issue.txt" >> "$TABULARR_DATA_DIR/public-issues-seen" 2>/dev/null
                        checks="$(wc -l < "$TABULARR_DATA_DIR/port-checks" | tr -d ' ')"
                        [ "$checks" -le "${FAKE_PORT_HELD_CHECKS:-0}" ] || exit 0
                        if [ "$checks" -eq "${FAKE_STOP_AT_CHECK:-0}" ]; then
                            (sleep 1; kill -TERM "$PPID") < /dev/null > /dev/null 2>&1 &
                        fi
                        case "${FAKE_CHECK_ON_STOP:-}" in
                            ignore) trap '' TERM ;;
                            *) trap 'sleep "${FAKE_CHECK_ON_STOP:-0}"; echo ended >> "$TABULARR_DATA_DIR/checks-ended"; exit 143' TERM ;;
                        esac
                        echo ready >> "$TABULARR_DATA_DIR/checks-ready"
                        options="$*"
                        case "$options" in
                            *--wait-seconds=*)
                                naps=0
                                wait_seconds="${options##*--wait-seconds=}"
                                while [ "$naps" -lt $((wait_seconds * 10)) ]; do sleep 0.1 > /dev/null; naps=$((naps + 1)); done
                                echo "waited" >> "$TABULARR_DATA_DIR/checks-waited-out"
                                ;;
                        esac
                        echo "Port 7676 is already in use, so this app cannot start."
                        echo "  held by a stand-in, check $checks"
                        exit 3
                        ;;
                esac
                ;;
            run)
                echo "run $0" >> "$TABULARR_DATA_DIR/runs"
                echo "${NOTIFY_SOCKET:-none}" >> "$TABULARR_DATA_DIR/sockets-seen"
                if [ -n "${FAKE_RUNNER:-}" ] && [ ! -s "$TABULARR_DATA_DIR/group-pids" ]; then
                    sleep 300 < /dev/null > /dev/null 2>&1 &
                    echo "$!" > "$TABULARR_DATA_DIR/group-pids"
                fi
                if [ -n "${FAKE_HOLD:-}" ]; then
                    trap 'echo ended >> "$TABULARR_DATA_DIR/holds-ended"; exit 0' TERM
                    echo ready >> "$TABULARR_DATA_DIR/holds-ready"
                    if [ -n "${FAKE_STOP_SUPERVISOR:-}" ]; then
                        (sleep 1; kill -TERM "$PPID") < /dev/null > /dev/null 2>&1 &
                    fi
                    idle
                fi
                if [ -n "${FAKE_END_ONCE_SEEN:-}" ] && [ "$(wc -l < "$TABULARR_DATA_DIR/runs")" -eq 1 ]; then
                    cp "$APP_LIFECYCLE_TCP_TABLES" "$TABULARR_DATA_DIR/not-listening" 2>/dev/null
                    cp "$TABULARR_DATA_DIR/listening" "$APP_LIFECYCLE_TCP_TABLES" 2>/dev/null
                    listener=""
                    if [ -n "${FAKE_LISTEN_PORT:-}" ]; then
                        "$FAKE_PHP" ${FAKE_PHP_CLI:+"$FAKE_PHP_CLI"} -r '$s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]); while ($s && ($c = @stream_socket_accept($s, 30))) { fclose($c); }' \
                            "$FAKE_LISTEN_PORT" < /dev/null > /dev/null 2>&1 &
                        listener=$!
                    fi
                    naps=0
                    until grep -qs "Running on port" "$TABULARR_DATA_DIR/statuses" "$TABULARR_DATA_DIR/lsof" || [ "$naps" -ge "${FAKE_SEEN_NAPS:-600}" ]; do
                        sleep 0.1
                        naps=$((naps + 1))
                    done
                    [ -z "$listener" ] || kill "$listener" 2>/dev/null
                    [ -n "${FAKE_ANOTHER_LISTENER:-}" ] || cp "$TABULARR_DATA_DIR/not-listening" "$APP_LIFECYCLE_TCP_TABLES" 2>/dev/null
                    exit 3
                fi
                if [ -n "${FAKE_RUN_EXIT:-}" ] && [ "$(wc -l < "$TABULARR_DATA_DIR/runs")" -le "${FAKE_RUN_EXIT_RUNS:-1000}" ]; then
                    exit "$FAKE_RUN_EXIT"
                fi
                if [ -n "${FAKE_LISTENS:-}" ]; then
                    cp "$TABULARR_DATA_DIR/listening" "$APP_LIFECYCLE_TCP_TABLES"
                    sleep 2
                fi
                if [ -n "${FAKE_WATCH:-}" ]; then
                    { kill -0 "$FAKE_WATCH" 2>/dev/null && echo alive || echo gone; } >> "$TABULARR_DATA_DIR/watch"
                fi
                next=shutdown
                if [ -s "$TABULARR_DATA_DIR/intents" ]; then
                    next="$(head -n 1 "$TABULARR_DATA_DIR/intents")"
                    tail -n +2 "$TABULARR_DATA_DIR/intents" > "$TABULARR_DATA_DIR/intents.rest"
                    mv "$TABULARR_DATA_DIR/intents.rest" "$TABULARR_DATA_DIR/intents"
                fi
                # A person who saved a setting and then chose Restart in the power menu.
                [ ! -f "$TABULARR_DATA_DIR/config-saved-before-intent.json" ] \
                    || mv -f "$TABULARR_DATA_DIR/config-saved-before-intent.json" "$TABULARR_DATA_DIR/config.json"
                printf '%s\n' "$next" > "$TABULARR_DATA_DIR/runtime/power-intent"
                trap 'exit 0' TERM
                idle
                ;;
        esac
        exit 0

        BASH;

    private const string FAKE_LAUNCHCTL = <<<'BASH'
        #!/bin/bash
        echo "$*" >> "$TABULARR_DATA_DIR/launchctl"
        if [ "$1" = print ]; then
            printf '\tstate = running\n\tpid = %s\n' "${FAKE_LAUNCHD_PID:-$(cat "$TABULARR_DATA_DIR/supervisor.pid")}"
        fi
        exit 0

        BASH;

    /**
     * Records its arguments and signs nothing, or fails with a reason when a case asks it to.
     * FAKE_CODESIGN_VERIFY_EXIT fails a check alone, FAKE_CODESIGN_REJECTS fails the check of a
     * path that holds its text, and FAKE_CODESIGN_EXIT fails every call.
     */
    private const string FAKE_CODESIGN = 'codesign() { echo "$*" >> "$TABULARR_DATA_DIR/codesign"; '
        . 'if [ "$1" = --verify ] && [ -n "${FAKE_CODESIGN_VERIFY_EXIT:-}" ]; then echo "the fake codesign rejects it" >&2; return "$FAKE_CODESIGN_VERIFY_EXIT"; fi; '
        . 'if [ "$1" = --verify ] && [ -n "${FAKE_CODESIGN_REJECTS:-}" ] && [[ "$*" == *"$FAKE_CODESIGN_REJECTS"* ]]; then echo "the fake codesign rejects it" >&2; return 1; fi; '
        . '[ -z "${FAKE_CODESIGN_EXIT:-}" ] || echo "the fake codesign refused" >&2; return "${FAKE_CODESIGN_EXIT:-0}"; }; ';

    /**
     * Reports the supervisor as the leader of its process group, as launchd starts a job, with
     * the pids in `group-pids` as the group's other members, and the "PID PGID COMMAND" lines
     * in `ps` as other processes. Asked for commands alone, it gives those of `ps`.
     */
    private const string FAKE_PS = 'ps() { case "$*" in *" -p "*) echo "$$" ;; *"pid="*) echo "$$ $$ bash run-app.sh"; '
        . 'sed "s/\$/ $$ sleep 300/" "$TABULARR_DATA_DIR/group-pids" 2>/dev/null; cat "$TABULARR_DATA_DIR/ps" 2>/dev/null ;; '
        . '*) cut -d " " -f 3- "$TABULARR_DATA_DIR/ps" 2>/dev/null ;; esac; }; ';

    private string $bash;
    private string $launchctl;
    private string $dataDir;
    private string $frankenphp;
    private string $caddyfile;
    private string $programRoot;

    protected function tearDown(): void
    {
        unset($_ENV['APP_LIFECYCLE_PROBE_ADDRESSES']);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/run-app.sh with.');
        }
        $this->bash = $bash;
        // A test asks no address of this host, where another program may listen on the port. A
        // test that holds a listener of its own names the address in its environment.
        $_ENV['APP_LIFECYCLE_PROBE_ADDRESSES'] = '';

        $root = $this->createTemporaryDirectory('run-app-supervisor');
        $this->dataDir = $root . '/data';
        mkdir($this->dataDir . '/runtime', 0o777, true);
        mkdir($root . '/bin');
        $this->launchctl = $root . '/bin/launchctl';
        file_put_contents($this->launchctl, self::FAKE_LAUNCHCTL);
        chmod($this->launchctl, 0o755);
        $this->frankenphp = $root . '/bin/frankenphp';
        file_put_contents($this->frankenphp, self::FAKE_FRANKENPHP);
        chmod($this->frankenphp, 0o755);
        $this->caddyfile = $this->dataDir . '/runtime/Caddyfile';
        $this->programRoot = $root . '/program';
    }

    public function testAFailedRenderDoesNotStartOnAnotherInstallsCaddyfile(): void
    {
        $this->writeCaddyfile('/home/lab/scripts/web');

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'mercure_publisher_jwt_key and mercure_subscriber_jwt_key must both be set in config.json.']);

        self::assertSame(78, $exit, $output);
        self::assertSame(0, $this->recorded('runs'), 'No server may start on a Caddyfile that serves another folder.');
        self::assertStringContainsString('serve /home/lab/scripts/web rather than this install\'s ', $output);
        self::assertStringContainsString('/web, so the server is not started', $output);
        self::assertStringContainsString(
            'The render said: mercure_publisher_jwt_key and mercure_subscriber_jwt_key must both be set in config.json.',
            $output,
        );
    }

    public function testAFailedRenderStartsOnThisInstallsPreviousCaddyfile(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'refused']);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertStringContainsString('starting on the previous ones at ', $output);
    }

    /**
     * The file hand-off's `root` is a placeholder for the folder of each file the app checked,
     * so a previous Caddyfile that carries it still serves only this install and is a fallback.
     */
    public function testAFailedRenderStartsOnAPreviousCaddyfileThatHandsOffFiles(): void
    {
        $handoff = self::handoffRootLine();
        file_put_contents(
            $this->caddyfile,
            ":7676 {
	root * \"" . self::ownWebRoot() . "\"
	intercept {
		handle_response {
			file_server {
" . $handoff . "
			}
		}
	}
	php_server {
		root \"" . self::ownWebRoot() . "\"
	}
}
",
        );

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'refused']);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertStringContainsString('starting on the previous ones at ', $output);
    }

    public function testACaddyfileServingThisInstallAndAnotherFolderIsRefused(): void
    {
        file_put_contents(
            $this->caddyfile,
            ":7676 {\n\troot * \"" . self::ownWebRoot() . "\"\n\tphp_server {\n\t\troot /srv/other/web\n\t}\n}\n",
        );

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'refused']);

        self::assertSame(78, $exit, $output);
        self::assertStringContainsString('serve /srv/other/web rather than', $output);
    }

    public function testAFailedRenderWithNoPreviousCaddyfileIsRefused(): void
    {
        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'refused']);

        self::assertSame(78, $exit, $output);
        self::assertSame(0, $this->recorded('runs'));
        self::assertStringContainsString('does not exist', $output);
    }

    /**
     * A restart from the power menu starts the server on what config.json says now, so a setting
     * whose text says it takes effect when Tabularr restarts does, as on Windows.
     */
    public function testARestartFromThePowerMenuRendersTheCaddyfileBeforeTheServerStartsAgain(): void
    {
        $this->writePortSetting(7676);
        $this->savePortSettingBeforeTheRestart(7677);
        file_put_contents($this->dataDir . '/intents', "restart\nshutdown\n");

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ROOT' => self::ownWebRoot()]);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertSame(2, $this->recorded('provisions'), 'The restart did not provision before the server started again. ' . $output);
        self::assertSame(['render 7676', 'render 7677'], $this->recordedLines('renders'), 'The restart started the server on the old Caddyfile. ' . $output);
        self::assertStringContainsString(":7677 {\n", (string) file_get_contents($this->caddyfile));
    }

    /**
     * A container's entrypoint provisions and renders before the first launch, so the supervisor
     * does not do it again then, and does it before every launch after a restart.
     */
    public function testInAContainerARestartRendersWhileTheFirstLaunchKeepsTheEntrypointsRender(): void
    {
        $this->writePortSetting(7676);
        $this->writeCaddyfile(self::ownWebRoot());
        $this->savePortSettingBeforeTheRestart(7677);
        file_put_contents($this->dataDir . '/intents', "restart\nshutdown\n");

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ROOT' => self::ownWebRoot(), 'APP_LIFECYCLE_PROVISIONED' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertSame(1, $this->recorded('provisions'), 'The first launch repeated the entrypoint\'s provisioning, or the restart skipped it. ' . $output);
        self::assertSame(['render 7677'], $this->recordedLines('renders'), 'The restart started the server on the old Caddyfile. ' . $output);
    }

    /** A render that fails at a restart starts the server on this install's previous Caddyfile, as at the first start. */
    public function testARenderThatFailsAtARestartStartsOnThisInstallsPreviousCaddyfile(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        file_put_contents($this->dataDir . '/intents', "restart\nshutdown\n");

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'refused', 'FAKE_RENDER_ERROR_FROM' => '2']);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->recorded('render-attempts'), 'The restart did not render. ' . $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertStringContainsString('starting on the previous ones at ', $output);
    }

    /** A render that exits 78 at a restart stops the supervisor, as at the first start. */
    public function testARenderThatRefusesAtARestartStaysDown(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        file_put_contents($this->dataDir . '/intents', "restart\nshutdown\n");

        [$exit, $output] = $this->runApp(['FAKE_RENDER_ERROR' => 'no Mercure', 'FAKE_RENDER_ERROR_FROM' => '2', 'FAKE_RENDER_EXIT' => '78']);

        self::assertSame(78, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertStringContainsString('Mercure cannot serve Tabularr (exit 78), so the server is not started', $output);
    }

    public function testAServerThatKeepsExitingAtOnceIsRetriedWithADoublingWaitThenGivenUp(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '3',
            'APP_LIFECYCLE_FAILED_START_WAIT'  => '1',
        ]);

        self::assertSame(69, $exit, $output);
        self::assertSame(3, $this->recorded('runs'), $output);
        self::assertStringContainsString('starting it again in 1s (failed start 1 of 3)', $output);
        self::assertStringContainsString('starting it again in 2s (failed start 2 of 3)', $output);
        self::assertStringContainsString(', 3 times in a row, so it stays stopped (exit 69). Fix the cause above, then start Tabularr again', $output);
    }

    public function testAServerWhosePortIsHeldStartsOnceThePortIsFreeAndNeverGivesUp(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_RUN_EXIT_RUNS'               => '1',
            'FAKE_PORT_HELD_CHECKS'            => '3',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '1',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '0',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertSame(
            ['check ', 'check --no-log --wait-seconds=0', 'check --no-log --wait-seconds=0', 'check --no-log --wait-seconds=0'],
            $this->recordedLines('port-checks'),
            'The first look logs the report once, and the looks after it log nothing.',
        );
        self::assertStringContainsString('another program is using the port, so the server waits and starts once the port is free', $output);
        self::assertStringContainsString('held by a stand-in, check 1', $output);
        self::assertStringNotContainsString('check 2', $output, 'A port that stays held is not printed again.');
        self::assertStringContainsString('the port is free after', $output);
        self::assertStringNotContainsString('gives up', $output);
        self::assertSame(
            [
                'Port 7676 is already in use, so this app cannot start.',
                '  held by a stand-in, check 1',
                'Tabularr Server is waiting, and starts by itself once the port is free.',
                'Port 7676 is already in use, so this app cannot start.',
                '  held by a stand-in, check 2',
                'Tabularr Server is waiting, and starts by itself once the port is free.',
                'Port 7676 is already in use, so this app cannot start.',
                '  held by a stand-in, check 3',
                'Tabularr Server is waiting, and starts by itself once the port is free.',
            ],
            $this->recordedLines('issues-seen'),
            'The startup issue names the holder while the port is held, rewritten at every look.',
        );
        self::assertFileDoesNotExist($this->dataDir . '/runtime/startup/startup-issue.txt');
    }

    /**
     * The message about a held port tells a person to set server.port to a free one, and the server
     * starts on it within seconds of the edit, as on Windows. The supervisor read the setting only at
     * the end of each 30-second look at the port, and then started the server on the port the last
     * render had named, which was still held.
     *
     * A look at the port takes four minutes here and records when it was waited out, so a server that
     * starts with no such record started because of the edit, however long a busy computer took.
     */
    public function testAServerPortChangedDuringTheWaitStartsTheServerOnTheNewPortWithinSeconds(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $this->writePortSetting(7676);
        $process = new Process(
            [$this->bash, self::repoRoot() . '/deploy/run-app.sh', $this->frankenphp, 'run', '--config', $this->caddyfile],
            null,
            [
                'TABULARR_DATA_DIR'                => $this->dataDir,
                'FAKE_RUN_EXIT'                    => '1',
                'FAKE_RUN_EXIT_RUNS'               => '1',
                'FAKE_PORT_HELD_CHECKS'            => '1000',
                'FAKE_RENDER_ROOT'                 => self::ownWebRoot(),
                'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '240',
                'APP_LIFECYCLE_TCP_TABLES'         => $this->dataDir . '/no-tcp-table',
            ],
        );
        $process->setTimeout(self::WAIT_SECONDS);
        $process->start();
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while ($this->recorded('checks-ready') < 2 && $process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        self::assertSame(2, $this->recorded('checks-ready'), 'The supervisor never began to wait for the port. ' . $process->getOutput() . $process->getErrorOutput());

        $this->writePortSetting(7677);
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while ($this->recorded('runs') < 2 && $this->recorded('checks-waited-out') < 1 && $process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        if ($process->isRunning() && $this->recorded('runs') < 2) {
            $process->stop(1);
        }
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(2, $this->recorded('runs'), 'The server did not start again after the edit. ' . $output);
        self::assertSame(0, $this->recorded('checks-waited-out'), 'The look at the old port was waited out before the server started. ' . $output);
        self::assertStringContainsString('server.port is now 7677, so the wait for port 7676 ends and the server starts on port 7677 once it is free', $output);
        self::assertSame(['render 7676', 'render 7677'], $this->recordedLines('renders'), 'The new port was not rendered before the start.');
        self::assertStringContainsString(":7677 {\n", (string) file_get_contents($this->caddyfile));
        self::assertSame(1, $this->recorded('checks-ended'), 'The look at the old port went on after the edit.');
        self::assertSame(0, $process->getExitCode(), $output);
    }

    /** A server.port that already differed when the wait began is one the last start could not use, so it does not end the wait. */
    public function testAServerPortThatDifferedBeforeTheWaitDoesNotEndIt(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $this->writePortSetting(7690);

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_RUN_EXIT_RUNS'               => '1',
            'FAKE_PORT_HELD_CHECKS'            => '3',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '2',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '1',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('server.port is now', $output);
        self::assertStringContainsString('the port is free after', $output);
        self::assertSame(2, $this->recorded('runs'), $output);
    }

    /**
     * The web server's own bind error, a line of raw JSON, is only ever printed by a server that
     * was started on a held port.
     */
    public function testAPortSomebodyListensOnIsWaitedOutBeforeAServerIsStarted(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_PORT_HELD_CHECKS'            => '2',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '0',
            'APP_LIFECYCLE_TCP_TABLES'         => $this->writeTcpTable('1DFC', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), 'A server was started while the port was held.');
        self::assertSame(3, $this->recorded('port-checks'));
        $report = strpos($output, 'Port 7676 is already in use');
        $start = strpos($output, '[run-app] starting: ');
        self::assertIsInt($report);
        self::assertIsInt($start);
        self::assertLessThan($start, $report, 'The report comes after the launch, and so after the web server\'s own error.');
        self::assertSame(1, substr_count($output, '[run-app] starting: '));
    }

    /**
     * Where there are no kernel tables, as on macOS, a program that accepts connections on the port
     * is waited out before a server is started. A listener on the IPv4 wildcard alone let the server
     * bind the IPv6 wildcard beside it, so the server started and requests to 127.0.0.1 reached the
     * other program, measured on macOS 27.
     */
    public function testAPortThatAcceptsConnectionsIsWaitedOutWhereThereAreNoTables(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($listener, (string) $error);
        $this->writeCaddyfileOnPort($this->portOf($listener));

        try {
            [$exit, $output] = $this->runApp([
                'FAKE_PORT_HELD_CHECKS'            => '2',
                'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '0',
                'APP_LIFECYCLE_PROBE_ADDRESSES'    => '127.0.0.1',
            ]);
        } finally {
            fclose($listener);
        }

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), 'A server was started while the port took connections.');
        self::assertSame(3, $this->recorded('port-checks'), $output);
    }

    /** Where there are no tables, a port that refuses connections costs no look before a start. */
    public function testAPortThatRefusesConnectionsIsNotAskedAboutWhereThereAreNoTables(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($listener, (string) $error);
        $port = $this->portOf($listener);
        fclose($listener);
        $this->writeCaddyfileOnPort($port);

        [$exit, $output] = $this->runApp(['APP_LIFECYCLE_PROBE_ADDRESSES' => '127.0.0.1']);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertSame(0, $this->recorded('port-checks'), 'A clean start paid for a look at the port.');
    }

    /** @param resource $listener */
    private function portOf($listener): int
    {
        $name = (string) stream_socket_get_name($listener, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** The Caddyfile writeCaddyfile writes, serving this test's web root on the given port. */
    private function writeCaddyfileOnPort(int $port): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        file_put_contents($this->caddyfile, str_replace(":7676 {
", ":{$port} {
", (string) file_get_contents($this->caddyfile)));
        self::assertStringContainsString(":{$port} {
", (string) file_get_contents($this->caddyfile));
    }

    /** @return iterable<string, array{string, string}> */
    public static function portsNobodyListensOn(): iterable
    {
        yield 'another port' => ['1DFD', '0A'];
        yield 'a connection to the port, not a listener' => ['1DFC', '01'];
        yield 'a port whose hex starts the same' => ['1DFC0', '0A'];
    }

    #[DataProvider('portsNobodyListensOn')]
    public function testAPortNobodyListensOnIsNotAskedAbout(string $port, string $state): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp(['APP_LIFECYCLE_TCP_TABLES' => $this->writeTcpTable($port, $state)]);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertSame(0, $this->recorded('port-checks'), 'A clean start pays for a look at the port.');
    }

    /** The packages' data root is closed to the window's account, which reads this file instead. */
    public function testTheReasonForAWaitIsLeftWhereTheWindowsAccountReadsIt(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $public = $this->publicDir();

        [$exit, $output] = $this->runApp([
            'RUNTIME_DIRECTORY'                => $public,
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_RUN_EXIT_RUNS'               => '1',
            'FAKE_PORT_HELD_CHECKS'            => '2',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '0',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(
            [
                'Port 7676 is already in use, so this app cannot start.',
                '  held by a stand-in, check 1',
                'Tabularr Server is waiting, and starts by itself once the port is free.',
                'Port 7676 is already in use, so this app cannot start.',
                '  held by a stand-in, check 2',
                'Tabularr Server is waiting, and starts by itself once the port is free.',
            ],
            $this->recordedLines('public-issues-seen'),
        );
        self::assertSame([], glob($public . '/*'), 'A server that started leaves no reason it has not.');
    }

    /** @return iterable<string, array{array<string, string>, int, string}> */
    public static function startsThatStayDown(): iterable
    {
        yield 'given up' => [
            ['FAKE_RUN_EXIT' => '1', 'APP_LIFECYCLE_FAILED_START_LIMIT' => '2', 'APP_LIFECYCLE_FAILED_START_WAIT' => '0'],
            69,
            'Tabularr Server could not start after 2 attempts, so it stays stopped.',
        ];
        yield 'refused' => [
            ['FAKE_PROVISION_EXIT' => '78', 'FAKE_PROVISION_SAYS' => 'provision: FATAL: //user:hunter2@nas/databases'],
            78,
            'Tabularr Server was not started, for a reason trying again cannot fix.',
        ];
    }

    /**
     * Any account on the computer reads the file, so it holds this script's own sentences and
     * never what another program printed.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('startsThatStayDown')]
    public function testAStartThatStaysDownLeavesItsOwnWordsAndNothingItWasTold(array $env, int $status, string $sentence): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $public = $this->publicDir();

        [$exit, $output] = $this->runApp($env + ['RUNTIME_DIRECTORY' => $public]);

        self::assertSame($status, $exit, $output);
        self::assertSame([$public . '/startup-issue.txt'], glob($public . '/*'));
        self::assertSame(
            $sentence . " This shows its log:\nsudo journalctl -u tabularr -n 50 --no-pager\n",
            (string) file_get_contents($public . '/startup-issue.txt'),
        );
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o644, fileperms($public . '/startup-issue.txt') & 0o777, 'The unit\'s UMask keeps other accounts out.');
        }
    }

    public function testAStartClearsTheReasonTheLastOneLeft(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $public = $this->publicDir();
        file_put_contents($public . '/startup-issue.txt', "An earlier start gave up.\n");

        [$exit, $output] = $this->runApp(['RUNTIME_DIRECTORY' => $public]);

        self::assertSame(0, $exit, $output);
        self::assertSame([], glob($public . '/*'));
    }

    /** systemctl status tells a wait, a retry, and a running server apart by this line. */
    public function testTheUnitsStatusLineFollowsTheStart(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                        => $this->systemdNotify(),
            'NOTIFY_SOCKET'                   => '/run/systemd/notify',
            'FAKE_RUN_EXIT'                   => '1',
            'FAKE_RUN_EXIT_RUNS'              => '2',
            'FAKE_LISTENS'                    => '1',
            'FAKE_PORT_HELD_CHECKS'           => '0',
            'APP_LIFECYCLE_FAILED_START_WAIT' => '0',
            'APP_LIFECYCLE_POLL_SECONDS'      => '0.1',
            'APP_LIFECYCLE_TCP_TABLES'        => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(
            [
                '--status=Starting',
                '--status=Start 1 of 6 failed; trying again in 0s',
                '--status=Starting',
                '--status=Start 2 of 6 failed; trying again in 0s',
                '--status=Starting',
                '--status=Running on port 7676',
                '--status=Stopping',
                '--status=Stopped',
            ],
            array_map(
                static fn(string $line): string => str_replace(' on /run/systemd/notify', '', $line),
                $this->recordedLines('statuses'),
            ),
        );
    }

    /**
     * systemd 239, which Rocky 8 runs, drops a status line whose sender has already ended, and its
     * `systemd-notify` ends as soon as it has sent the line, so the Status: line stayed at
     * "Starting". Where `systemd-notify` does not wait for systemd, the bundled PHP sends each line
     * through deploy/notify-status.php, which stays until systemd has read it.
     */
    public function testOnASystemdWhoseNotifyDoesNotWaitTheBundledPhpSendsTheStatusLine(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                 => $this->systemdNotify(false),
            'NOTIFY_SOCKET'            => '/run/systemd/notify',
            'FAKE_LISTENS'             => '1',
            'APP_LIFECYCLE_POLL_SECONDS' => '0.1',
            'APP_LIFECYCLE_TCP_TABLES' => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(
            [
                'php Starting on /run/systemd/notify',
                'php Running on port 7676 on /run/systemd/notify',
                'php Stopping on /run/systemd/notify',
                'php Stopped on /run/systemd/notify',
            ],
            $this->recordedLines('statuses'),
        );
    }

    /**
     * A `systemd-notify` that cannot be run at all, so its help cannot be read, counts as one that
     * does not wait, and the bundled PHP sends the lines, because the unit's socket is there to
     * take them either way.
     */
    public function testWhenSystemdNotifyCannotBeRunTheBundledPhpSendsTheStatusLine(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        // A Linux host with systemd has a `systemd-notify` of its own, so a stand-in that cannot
        // run takes its place, as on a host without one.
        $missing = $this->dataDir . '/no-systemd-notify.sh';
        file_put_contents($missing, "systemd-notify() { return 127; }\n");

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                 => $missing,
            'NOTIFY_SOCKET'            => '/run/systemd/notify',
            'FAKE_LISTENS'             => '1',
            'APP_LIFECYCLE_POLL_SECONDS' => '0.1',
            'APP_LIFECYCLE_TCP_TABLES' => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(
            [
                'php Starting on /run/systemd/notify',
                'php Running on port 7676 on /run/systemd/notify',
                'php Stopping on /run/systemd/notify',
                'php Stopped on /run/systemd/notify',
            ],
            $this->recordedLines('statuses'),
        );
    }

    /**
     * The server starts its background runner again only on its boot and on a request, so a
     * runner that stopped while nobody opened a page stayed down. While the server serves, the
     * supervisor asks it for /api/health once a minute, which is a request, and so the server
     * starts a runner that has stopped. A stand-in listens on the served port and answers.
     */
    public function testWhileTheServerServesTheSupervisorAsksItForHealthSoItsRunnerIsStartedAgain(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertNotFalse($listener, $errorMessage ?? 'The stand-in could not listen.');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
        file_put_contents(
            $this->caddyfile,
            "{
	admin 127.0.0.1:2019
}
:{$port} {
	root * \"" . self::ownWebRoot() . "\"
	php_server {
		root \"" . self::ownWebRoot() . "\"
	}
}
",
        );

        $process = new Process(
            [$this->bash, self::repoRoot() . '/deploy/run-app.sh', $this->frankenphp, 'run', '--config', $this->caddyfile],
            null,
            [
                'TABULARR_DATA_DIR'                  => $this->dataDir,
                'FAKE_HOLD'                          => '1',
                'APP_LIFECYCLE_POLL_SECONDS'         => '0.1',
                'APP_LIFECYCLE_RUNNER_CHECK_SECONDS' => '1',
                'APP_LIFECYCLE_TCP_TABLES'           => $this->writeTcpTable(sprintf('%04X', $port), '0A'),
            ],
        );
        $process->setTimeout(self::WAIT_SECONDS);
        $process->start();

        $requests = [];
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (count($requests) < 2 && microtime(true) < $deadline && $process->isRunning()) {
            $connection = @stream_socket_accept($listener, 1);
            if ($connection === false) {
                continue;
            }
            stream_set_timeout($connection, 5);
            $requests[] = trim((string) fgets($connection));
            fwrite($connection, "HTTP/1.0 200 OK
Content-Type: application/json

{\"status\":\"ok\"}");
            fclose($connection);
        }
        file_put_contents($this->dataDir . '/runtime/power-intent', "shutdown
");
        $process->wait();
        fclose($listener);

        $output = $process->getOutput() . $process->getErrorOutput();
        self::assertSame(['GET /api/health HTTP/1.0', 'GET /api/health HTTP/1.0'], $requests, $output);
        self::assertSame(0, $process->getExitCode(), $output);
        self::assertSame(1, $this->recorded('runs'));
    }

    /** systemd keeps the last line it was given after the process has gone. */
    public function testACrashDoesNotLeaveTheStatusLineSayingItRuns(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                      => $this->systemdNotify(),
            'NOTIFY_SOCKET'                 => '/run/systemd/notify',
            'FAKE_RUN_EXIT'                 => '3',
            'APP_LIFECYCLE_STARTED_SECONDS' => '0',
        ]);

        self::assertSame(3, $exit, $output);
        $statuses = $this->recordedLines('statuses');
        self::assertSame('--status=Stopped: the server ended by itself with status 3 on /run/systemd/notify', end($statuses));
    }

    public function testTheStatusLineNamesAHeldPort(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                         => $this->systemdNotify(),
            'NOTIFY_SOCKET'                    => '/run/systemd/notify',
            'FAKE_PORT_HELD_CHECKS'            => '2',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '0',
            'APP_LIFECYCLE_TCP_TABLES'         => $this->writeTcpTable('1DFC', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertContains(
            '--status=Waiting for port 7676, which another program is using on /run/systemd/notify',
            $this->recordedLines('statuses'),
        );
    }

    /**
     * Caddy sends STOPPING=1 on every in-app Restart to a socket it is given, and the unit then
     * sits in `deactivating` until systemd kills it.
     */
    public function testNothingTheSupervisorStartsHoldsTheNotificationSocket(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'      => $this->systemdNotify(),
            'NOTIFY_SOCKET' => '/run/systemd/notify',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(['none', 'none'], $this->recordedLines('sockets-seen'), 'Provisioning and the server each start without it.');
        self::assertNotSame([], $this->recordedLines('statuses'));
    }

    public function testAStartThatFailedWithThePortFreeCountsTowardGivingUp(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '2',
            'APP_LIFECYCLE_FAILED_START_WAIT'  => '0',
        ]);

        self::assertSame(69, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertSame(2, $this->recorded('port-checks'), 'Each failed start asks about the port once.');
        self::assertStringNotContainsString('another program is using the port', $output);
    }

    public function testAStopSignalEndsTheWaitForAHeldPortAtOnce(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_PORT_HELD_CHECKS'            => '1000',
            'FAKE_STOP_AT_CHECK'               => '2',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '40',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(0, $this->recorded('checks-waited-out'), 'The stop waited for the look at the port to run its whole time.');
        self::assertSame(1, $this->recorded('checks-ended'), 'The stop did not end the look at the port.');
        self::assertStringContainsString('supervisor received a stop signal', $output);
        self::assertSame(1, $this->recorded('runs'));
        self::assertFileDoesNotExist($this->dataDir . '/runtime/startup/startup-issue.txt', 'A stopped supervisor leaves no reason it is waiting.');
        self::assertSame([], glob($this->dataDir . '/runtime/port-check.*'), 'A stopped supervisor leaves no port report behind.');
    }

    public function testAStopSignalWaitsForTheLookAtAHeldPortToEnd(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_PORT_HELD_CHECKS'            => '1000',
            'FAKE_STOP_AT_CHECK'               => '2',
            'FAKE_CHECK_ON_STOP'               => '2',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '40',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('checks-ended'), 'The supervisor exited while its look at the port was still running.');
        self::assertSame(0, $this->recorded('checks-waited-out'), 'The look ran its whole time instead of ending at the stop.');
        self::assertSame([], glob($this->dataDir . '/runtime/port-check.*'));
    }

    public function testAStopSignalKillsALookAtAHeldPortThatDoesNotEnd(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_PORT_HELD_CHECKS'            => '1000',
            'FAKE_STOP_AT_CHECK'               => '2',
            'FAKE_CHECK_ON_STOP'               => 'ignore',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '40',
            'APP_LIFECYCLE_STOP_TIMEOUT'       => '1',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(0, $this->recorded('checks-waited-out'), 'The stop waited for the look at the port to run its whole time.');
        self::assertMatchesRegularExpression('/process \d+ did not stop within 1s; sending SIGKILL/', $output);
        self::assertSame([], glob($this->dataDir . '/runtime/port-check.*'));
    }

    /**
     * The signal here lands between the look's start and the line that records its pid, where
     * bash runs a trap too. Without that pid the look outlived the supervisor for as long as it
     * waits, with the report file open.
     */
    public function testAStopSignalBeforeTheLookIsNamedEndsIt(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $early = $this->dataDir . '/signal-early.sh';
        file_put_contents($early, <<<'BASH'
            set -o functrace
            named=0
            trap 'if [ "$BASH_COMMAND" = "WAIT_PID=\$!" ]; then named=$((named + 1)); if [ "$named" -eq 2 ]; then until [ "$(wc -l < "$TABULARR_DATA_DIR/checks-ready")" -ge 2 ]; do sleep 0.1; done; kill -TERM $$; fi; fi' DEBUG

            BASH);

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_PORT_HELD_CHECKS'            => '1000',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '40',
            'BASH_ENV'                         => $early,
        ]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('supervisor received a stop signal', $output);
        self::assertSame(1, $this->recorded('checks-ended'), 'The stop left the look at the port running.');
        self::assertSame(0, $this->recorded('checks-waited-out'));
        self::assertSame([], glob($this->dataDir . '/runtime/port-check.*'));
    }

    /** The server has the same gap, between its start and the line that records its pid. */
    public function testAStopSignalBeforeTheServerIsNamedEndsIt(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $early = $this->dataDir . '/signal-early.sh';
        file_put_contents($early, <<<'BASH'
            set -o functrace
            trap 'if [ "$BASH_COMMAND" = "SERVER_PID=\$!" ]; then until [ -s "$TABULARR_DATA_DIR/holds-ready" ]; do sleep 0.1; done; kill -TERM $$; fi' DEBUG

            BASH);

        [$exit, $output] = $this->runApp(['FAKE_HOLD' => '1', 'BASH_ENV' => $early]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('supervisor received a stop signal', $output);
        self::assertSame(1, $this->recorded('holds-ended'), 'The stop left the server running.');
    }

    public function testAProvisioningFailureIsRetriedThenGivenUp(): void
    {
        [$exit, $output] = $this->runApp([
            'FAKE_PROVISION_EXIT'              => '1',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '3',
            'APP_LIFECYCLE_FAILED_START_WAIT'  => '0',
        ]);

        self::assertSame(69, $exit, $output);
        self::assertSame(3, $this->recorded('provisions'));
        self::assertSame(0, $this->recorded('runs'));
    }

    public function testAProvisioningRefusalStopsAtTheFirstAttempt(): void
    {
        [$exit, $output] = $this->runApp(['FAKE_PROVISION_EXIT' => '78']);

        self::assertSame(78, $exit, $output);
        self::assertSame(1, $this->recorded('provisions'));
        self::assertSame(0, $this->recorded('runs'));
    }

    public function testAServerThatHadStartedLeavesTheRestartToTheServiceManager(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp(['FAKE_RUN_EXIT' => '3', 'APP_LIFECYCLE_STARTED_SECONDS' => '0']);

        self::assertSame(3, $exit, $output);
        self::assertSame(1, $this->recorded('runs'));
        self::assertStringContainsString('supervisor exiting', $output);
    }

    /** The time since the launch says nothing about a server that never opened its port. */
    public function testAServerThatNeverListenedFailedToStartHoweverLongItTook(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'FAKE_RUN_EXIT'                    => '3',
            'APP_LIFECYCLE_STARTED_SECONDS'    => '0',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '2',
            'APP_LIFECYCLE_FAILED_START_WAIT'  => '0',
            'APP_LIFECYCLE_TCP_TABLES'         => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(69, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertSame(2, $this->recorded('port-checks'), 'A port taken meanwhile is not looked for.');
    }

    public function testAServerThatListenedAndDiedLeavesTheRestartToTheServiceManager(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                      => $this->systemdNotify(),
            'NOTIFY_SOCKET'                 => '/run/systemd/notify',
            'FAKE_END_ONCE_SEEN'            => '1',
            'APP_LIFECYCLE_STARTED_SECONDS' => '0',
            'APP_LIFECYCLE_TCP_TABLES'      => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(3, $exit, $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertStringContainsString('supervisor exiting', $output);
    }

    /** The 60 seconds count from the first look that sees the port, and not from the launch. */
    public function testAServerThatListenedOnlyBrieflyAfterALongStartFailedToStart(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $clock = $this->systemdNotify();
        file_put_contents($clock, <<<'BASH'

            trap 'if [ "$BASH_COMMAND" = "serving_since=\$SECONDS" ]; then SECONDS=$((SECONDS + 10000)); fi' DEBUG

            BASH, FILE_APPEND);

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                        => $clock,
            'NOTIFY_SOCKET'                   => '/run/systemd/notify',
            'FAKE_END_ONCE_SEEN'              => '1',
            'APP_LIFECYCLE_STARTED_SECONDS'   => '5000',
            'APP_LIFECYCLE_FAILED_START_WAIT' => '0',
            'APP_LIFECYCLE_TCP_TABLES'        => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertMatchesRegularExpression('/the server stopped by itself \(status 3\) after 100\d\ds; starting it again/', $output);
    }

    /** The tables name no process, so a listener that outlives the server was not the server's. */
    public function testAPortAnotherProgramTookDuringASlowStartIsWaitedOut(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([
            'BASH_ENV'                         => $this->systemdNotify(),
            'NOTIFY_SOCKET'                    => '/run/systemd/notify',
            'FAKE_END_ONCE_SEEN'               => '1',
            'FAKE_ANOTHER_LISTENER'            => '1',
            'FAKE_PORT_HELD_CHECKS'            => '1',
            'APP_LIFECYCLE_STARTED_SECONDS'    => '0',
            'APP_LIFECYCLE_FAILED_START_LIMIT' => '1',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => '0',
            'APP_LIFECYCLE_TCP_TABLES'         => $this->writeTcpTable('1DFD', '0A'),
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->recorded('runs'), $output);
        self::assertStringContainsString('another program is using the port, so the server waits', $output);
    }

    /** @return iterable<string, array{bool, int, int}> */
    public static function whetherTheServerListens(): iterable
    {
        yield 'the server listens' => [true, 3, 1];
        yield 'the server does not listen' => [false, 0, 2];
    }

    /**
     * A Mac has no tables, so a connection to the server's port tells whether it listens, and
     * `lsof` is never asked. `lsof` reads every open file of the account, and one on a share
     * whose server went silent holds it until macOS unmounts the share, ten minutes later.
     *
     * The fake server ends once the supervisor's status line says that it runs, which the
     * supervisor writes only when its own connection succeeded. A connection the listener
     * accepted is not enough, because on Windows a connection begun just before the listener
     * binds is retried and accepted while Git Bash reports it refused, so a server that ended on
     * that connection had never been seen, and the supervisor rightly counted a failed start.
     */
    #[DataProvider('whetherTheServerListens')]
    public function testAMacAsksTheServersPortWhetherTheServerListenedAndNeverLsof(bool $listens, int $status, int $runs): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($free, (string) $error);
        $port = $this->portOf($free);
        fclose($free);
        $this->writeCaddyfileOnPort($port);

        [$exit, $output] = $this->runAppUnderLaunchd([
            'BASH_ENV'                        => $this->systemdNotify(),
            'NOTIFY_SOCKET'                   => '/run/systemd/notify',
            'FAKE_END_ONCE_SEEN'              => '1',
            'FAKE_SEEN_NAPS'                  => '40',
            'FAKE_PHP'                        => PhpCliCommand::prefix()[0],
            'FAKE_PHP_CLI'                    => PhpCliCommand::prefix()[1] ?? '',
            'APP_LIFECYCLE_STARTED_SECONDS'   => '0',
            'APP_LIFECYCLE_FAILED_START_WAIT' => '0',
            'APP_LIFECYCLE_PROBE_ADDRESSES'   => '127.0.0.1',
            'APP_LIFECYCLE_TCP_TABLES'        => str_replace('\\', '/', $this->dataDir) . '/no-tcp-table',
        ] + ($listens ? ['FAKE_LISTEN_PORT' => (string) $port] : []));

        self::assertSame($status, $exit, $output);
        self::assertSame($runs, $this->recorded('runs'), $output);
        self::assertFileDoesNotExist($this->dataDir . '/lsof', 'The supervisor asked lsof.');
    }

    public function testAShutdownUnderLaunchdUnloadsItsOwnAgent(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runAppUnderLaunchd(['XPC_SERVICE_NAME' => 'com.tabularr.test']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('shutting down; supervisor exiting', $output);
        self::assertStringContainsString('unloading the launch agent com.tabularr.test', $output);
        self::assertMatchesRegularExpression('~^bootout gui/\d+/com\.tabularr\.test$~m', $this->launchctlCalls(), $output);
    }

    public function testARefusalUnderLaunchdUnloadsItsOwnAgentAndExitsZero(): void
    {
        [$exit, $output] = $this->runAppUnderLaunchd([
            'XPC_SERVICE_NAME'             => 'com.tabularr.test',
            'FAKE_PROVISION_EXIT'          => '78',
            'APP_LIFECYCLE_STAY_DOWN_EXIT' => '0',
        ]);

        self::assertSame(0, $exit, $output);
        self::assertSame(0, $this->recorded('runs'));
        self::assertMatchesRegularExpression('~^bootout gui/\d+/com\.tabularr\.test$~m', $this->launchctlCalls(), $output);
    }

    /** The Mac app's compiled launcher is the service's pid and runs this script as its child. */
    public function testAShutdownUnderTheMacAppsLauncherUnloadsItsAgent(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runAppUnderLaunchd(['XPC_SERVICE_NAME' => 'com.tabularr.test'], asChild: true);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('unloading the launch agent com.tabularr.test', $output);
        self::assertMatchesRegularExpression('~^bootout gui/\d+/com\.tabularr\.test$~m', $this->launchctlCalls(), $output);
    }

    /**
     * The Mac app's launcher passes every stop signal on, but a SIGKILL ends it alone. launchd then
     * starts the agent again, and a supervisor left running beside the new one kept its own server,
     * so two servers ran, measured on macOS 27.
     *
     * The stand-in server records a stop it was asked for, and records in another place when it ended
     * by itself after two minutes, as it does under a supervisor that missed its launcher's end. So
     * the two records tell whether the supervisor stopped it, whatever a busy computer makes of the
     * time that took.
     */
    public function testTheSupervisorStopsOnceTheMacAppsLauncherEnds(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $process = $this->launchdProcess(['XPC_SERVICE_NAME' => 'com.tabularr.test', 'FAKE_HOLD' => '1'], asChild: true);
        $process->setTimeout(self::WAIT_SECONDS);
        $process->start();
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while ($this->recorded('holds-ready') < 1 && $process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        self::assertSame(1, $this->recorded('holds-ready'), 'The server never started. ' . $process->getOutput() . $process->getErrorOutput());

        $kill = new Process([$this->bash, '-c', 'kill -9 "$(cat "$TABULARR_DATA_DIR/supervisor.pid")"'], null, ['TABULARR_DATA_DIR' => $this->dataDir]);
        $kill->run();
        self::assertSame(0, $kill->getExitCode(), $kill->getErrorOutput());
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while ($this->recorded('holds-ended') + $this->recorded('holds-idled') < 1 && microtime(true) < $deadline) {
            $this->reap($process);
            usleep(100_000);
        }
        // The SIGKILL ended the stand-in launcher, which is this process itself, and outside Windows
        // wait() throws for a process a signal ended, so the test waits on its status instead.
        while ($process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }

        self::assertSame(0, $this->recorded('holds-idled'), 'The server ran on after its launcher ended.');
        self::assertSame(1, $this->recorded('holds-ended'), 'The supervisor never stopped its server.');
        self::assertStringNotContainsString('bootout', $this->launchctlCalls(), 'A supervisor whose launcher ended leaves the agent loaded, because launchd starts it again.');
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function waitsTheLauncherCanEndIn(): iterable
    {
        // The server stopped at once, and the port check says another program holds the port.
        yield 'the wait for a held port' => [[
            'FAKE_RUN_EXIT'                    => '1',
            'FAKE_RUN_EXIT_RUNS'               => '1',
            'FAKE_PORT_HELD_CHECKS'            => '1000',
            'APP_LIFECYCLE_PORT_CHECK_SECONDS' => (string) self::LAUNCHERS_WAIT_SECONDS,
        ]];
        // The server stopped at once with the port free, so the supervisor waits before it tries again.
        yield 'the wait after a failed start' => [[
            'FAKE_RUN_EXIT'                    => '1',
            'APP_LIFECYCLE_FAILED_START_WAIT'  => (string) self::LAUNCHERS_WAIT_SECONDS,
        ]];
    }

    /**
     * The launcher can end while the supervisor waits rather than runs a server, and launchd then
     * starts a second supervisor beside it, which waited for the port the first one would take.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('waitsTheLauncherCanEndIn')]
    public function testTheSupervisorStopsOnceTheMacAppsLauncherEndsWhileItWaits(array $env): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $process = $this->launchdProcess(['XPC_SERVICE_NAME' => 'com.tabularr.test'] + $env, asChild: true);
        $process->setTimeout(self::WAIT_SECONDS);
        $process->start();
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (!str_contains($process->getOutput() . $process->getErrorOutput(), 'starting it again in ' . self::LAUNCHERS_WAIT_SECONDS . 's')
            && !str_contains($process->getOutput() . $process->getErrorOutput(), 'another program is using the port')
            && $process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        $waitBegan = microtime(true);
        usleep(1_000_000);
        $supervisor = trim((string) @file_get_contents($this->dataDir . '/fake-parent'));
        self::assertMatchesRegularExpression('~^\d+$~', $supervisor, 'The supervisor never reached its wait. ' . $process->getOutput() . $process->getErrorOutput());

        $kill = new Process([$this->bash, '-c', 'kill -9 "$(cat "$TABULARR_DATA_DIR/supervisor.pid")"'], null, ['TABULARR_DATA_DIR' => $this->dataDir]);
        $kill->run();
        self::assertSame(0, $kill->getExitCode(), $kill->getErrorOutput());
        $killed = microtime(true);
        // The supervisor is given until its own wait would have ended, and never less than 15 s,
        // because the stop after the launcher's end runs a dozen small processes, which outlasted
        // 15 s on a busy machine. One that missed the launcher's end is still waiting then.
        $stopBy = max($killed + 15, $waitBegan + self::LAUNCHERS_WAIT_SECONDS);
        while ($this->isAlive($supervisor) && microtime(true) < $stopBy) {
            $this->reap($process);
            usleep(200_000);
        }
        $alive = $this->isAlive($supervisor);
        if ($alive) {
            new Process([$this->bash, '-c', 'kill -9 "$1"', $this->bash, $supervisor])->run();
        }
        $process->stop(1);

        self::assertFalse($alive, 'The supervisor went on waiting after its launcher ended.');
        self::assertSame(1, $this->recorded('runs'), 'A supervisor whose launcher ended started a server again.');
    }

    /**
     * Collects the stand-in launcher's exit once it is killed, as launchd collects the real one at
     * once. Until its parent asks for its status, a killed process on a Mac or Linux still answers
     * `kill -0`, so the supervisor would go on seeing its launcher alive.
     */
    private function reap(Process $process): void
    {
        $process->isRunning();
    }

    /** Whether a process of this bash's own numbering still runs. */
    private function isAlive(string $pid): bool
    {
        $probe = new Process([$this->bash, '-c', 'kill -0 "$1" 2>/dev/null', $this->bash, $pid]);
        $probe->run();

        return $probe->getExitCode() === 0;
    }

    /** A supervisor whose parent is not the agent's pid watches nothing, as in a terminal. */
    public function testASupervisorOutsideTheLauncherWatchesNoParent(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runAppUnderLaunchd(['XPC_SERVICE_NAME' => 'com.tabularr.test', 'FAKE_LAUNCHD_PID' => '999999'], asChild: true);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('shutting down; supervisor exiting', $output);
        self::assertStringNotContainsString('that runs this supervisor ended', $output);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function notTheAgent(): iterable
    {
        yield 'a process launchd does not name as the service' => [['XPC_SERVICE_NAME' => 'com.tabularr.test', 'FAKE_LAUNCHD_PID' => '999999']];
        yield 'a shell with the placeholder service name' => [['XPC_SERVICE_NAME' => '0']];
        yield 'a shell with no service name' => [[]];
    }

    /** @param array<string, string> $env */
    #[DataProvider('notTheAgent')]
    public function testAShutdownOutsideTheAgentUnloadsNothing(array $env): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runAppUnderLaunchd($env);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('shutting down; supervisor exiting', $output);
        self::assertStringNotContainsString('bootout', $this->launchctlCalls(), $output);
        self::assertStringNotContainsString('unloading the launch agent', $output);
    }

    public function testWhenTheProgramLinkMovesTheSupervisorHandsOverToTheNewVersion(): void
    {
        $this->programLinkTo('v1');

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl]);
        $process->start();
        $this->waitFor(static fn(self $test): bool => $test->recorded('runs') === 1, $process);
        $this->programLinkTo('v2');
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(0, $process->getExitCode(), $output);
        // A third run means that the first server ended before the link moved, and the records say how.
        self::assertSame(2, $this->recorded('runs'), $output . "\nThe first server was asked to stop " . $this->recorded('holds-ended')
            . ' times, and ended by itself after two minutes ' . $this->recorded('holds-idled') . ' times.');
        self::assertStringContainsString('as after an upgrade; stopping server', $output);
        self::assertStringContainsString('handing over to the new version at ', $output);
        self::assertStringEndsWith('/v2', trim((string) preg_replace('/^.*handing over to the new version at (\S+).*$/s', '$1', $output)));
        self::assertFileExists($this->dataDir . '/runtime/stop-requested', 'A stop for an upgrade is recorded, so its tasks read as stopped.');
    }

    public function testUnderALinkOnAMacTheServerRunsATabularrBundleThatAnUpgradeRefreshes(): void
    {
        $this->programLinkTo('v1');

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl], mac: true);
        $process->start();
        $this->waitFor(static fn(self $test): bool => $test->recorded('runs') === 1, $process);
        [$first] = $this->bundleExecutables();
        self::assertFileEquals($this->programRoot . '/v1/runtime/frankenphp/frankenphp', $first);
        $this->programLinkTo('v2');
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();
        [$second] = $this->bundleExecutables();

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertSame(["run {$first}", "run {$second}"], $this->recordedLines('runs'), $output);
        self::assertFileEquals($this->programRoot . '/v2/runtime/frankenphp/frankenphp', $second);
        self::assertFileDoesNotExist($first, 'The bundle of the version before the upgrade is removed.');
        self::assertSame(2, substr_count($output, 'which the server runs'), $output);
    }

    /**
     * The agent's first program, deploy/macos/Tabularr, runs run-app.sh in the same process,
     * which launchd watches, under the path it was started by, so the opt link stays in it.
     */
    public function testTheLauncherNamedTabularrRunsRunAppInItsPlace(): void
    {
        $program = $this->programRoot . '/opt/libexec';
        mkdir($program . '/deploy/macos', 0o777, true);
        copy(self::repoRoot() . '/deploy/macos/Tabularr', $program . '/deploy/macos/Tabularr');
        file_put_contents($program . '/deploy/run-app.sh', "#!/bin/sh\n" . 'echo "$0|$$|$*"' . "\n");
        chmod($program . '/deploy/run-app.sh', 0o755);
        chmod($program . '/deploy/macos/Tabularr', 0o755);
        $launcher = $this->bashPath($program) . '/deploy/macos/Tabularr';

        $process = new Process([$this->bash, '-c', 'echo "$$"; exec "$1" frankenphp run "a b"', $this->bash, $launcher]);
        $process->run();
        [$pid, $line] = array_pad(explode("\n", trim($process->getOutput())), 2, '');
        [$script, $runPid, $arguments] = array_pad(explode('|', $line), 3, '');

        self::assertSame($this->bashPath($program) . '/deploy/run-app.sh', $script, $process->getErrorOutput());
        self::assertSame($pid, $runPid, 'run-app.sh runs in the process launchd started.');
        self::assertSame('frankenphp run a b', $arguments);
    }

    /** @return iterable<string, array{string}> */
    public static function relativeLaunchers(): iterable
    {
        yield 'a path in the current folder' => ['exec ./Tabularr frankenphp run'];
        yield 'a bare name given to sh' => ['exec sh Tabularr frankenphp run'];
    }

    /** A start from a shell in the launcher's own folder still reaches run-app.sh. */
    #[DataProvider('relativeLaunchers')]
    public function testTheLauncherNamedTabularrRunsRunAppFromARelativePath(string $command): void
    {
        $program = $this->programRoot . '/libexec';
        mkdir($program . '/deploy/macos', 0o777, true);
        copy(self::repoRoot() . '/deploy/macos/Tabularr', $program . '/deploy/macos/Tabularr');
        file_put_contents($program . '/deploy/run-app.sh', "#!/bin/sh\n" . 'echo "ran $*"' . "\n");
        chmod($program . '/deploy/run-app.sh', 0o755);
        chmod($program . '/deploy/macos/Tabularr', 0o755);

        $process = new Process([$this->bash, '-c', $command], $program . '/deploy/macos');
        $process->run();

        self::assertSame('ran frankenphp run', trim($process->getOutput()), $process->getErrorOutput());
    }

    /**
     * The background runner and the workers share the launchd job's process group, and a
     * handover keeps the job, so the old version's processes are stopped before the new
     * run-app.sh starts, or the runner would go on with the removed folder's code.
     */
    public function testAHandoverStopsTheOldVersionsOtherProcesses(): void
    {
        $this->programLinkTo('v1');

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl, 'FAKE_RUNNER' => '1'], mac: true);
        $process->start();
        // The fake records the run before it starts the runner, so the wait is for the runner's pid.
        $this->waitFor(static fn(self $test): bool => $test->runnerPid() !== '', $process);
        $runner = $this->runnerPid();
        self::assertTrue($this->bashPidAlive($runner), 'The stand-in runner is running before the upgrade.');
        $this->programLinkTo('v2');
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();

        try {
            self::assertSame(0, $process->getExitCode(), $output);
            self::assertStringContainsString("stopping the old version's other processes: {$runner}", $output);
            self::assertFalse($this->bashPidAlive($runner), 'The old runner outlived the handover. ' . $output);
            self::assertLessThan(
                strpos($output, 'handing over to the new version'),
                strpos($output, "stopping the old version's other processes"),
                'The old processes stop before the new version starts.',
            );
        } finally {
            (new Process([$this->bash, '-c', 'kill -KILL ' . escapeshellarg($runner) . ' 2>/dev/null']))->run();
        }
    }

    /**
     * A task worker leads a process group of its own, which takes it out of launchd's stop, so
     * on a Mac the supervisor stops it at a handover. Left running, it goes on with code from
     * the folder Homebrew removes and fails at the first class it had not loaded.
     */
    public function testAHandoverStopsTheOldVersionsTaskWorkers(): void
    {
        $this->programLinkTo('v1');
        [$worker, $survivors] = $this->taskWorkers($this->bashPath($this->programRoot . '/v1'));

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl], mac: true);
        $process->start();
        $this->waitFor(static fn(self $test): bool => $test->recorded('runs') === 1, $process);
        $this->programLinkTo('v2');
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();

        try {
            self::assertSame(0, $process->getExitCode(), $output);
            self::assertStringContainsString("stopping the old version's other processes: -{$worker}", $output);
            self::assertFalse($this->bashPidAlive($worker), 'The old task worker outlived the handover. ' . $output);
            foreach ($survivors as $pid) {
                self::assertTrue($this->bashPidAlive($pid), "Process {$pid} is not this install's task worker. " . $output);
            }
        } finally {
            $this->killPids([$worker, ...$survivors]);
        }
    }

    /**
     * `brew services stop` sends SIGTERM to the supervisor, and the task workers stop with it.
     * The held server sends it a second after it starts, once the supervisor knows its pid.
     */
    public function testAStopSignalOnAMacStopsTheTaskWorkers(): void
    {
        $this->programLinkTo('v1');
        [$worker, $survivors] = $this->taskWorkers($this->bashPath($this->programRoot . '/v1'));

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl, 'FAKE_STOP_SUPERVISOR' => '1'], mac: true);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        try {
            self::assertSame(0, $process->getExitCode(), $output);
            self::assertStringContainsString("stopping this install's other processes: -{$worker}", $output);
            self::assertFalse($this->bashPidAlive($worker), 'The task worker outlived the stop. ' . $output);
            foreach ($survivors as $pid) {
                self::assertTrue($this->bashPidAlive($pid), "Process {$pid} is not this install's task worker. " . $output);
            }
        } finally {
            $this->killPids([$worker, ...$survivors]);
        }
    }

    /**
     * In a container `docker stop` signals only the supervisor, and the container's end kills every
     * process still running, so a task worker or the background runner that holds a database open
     * leaves its WAL file behind. The supervisor stops them first, so the server, which it stops
     * last, closes the databases last, and it says that Tabularr stopped.
     */
    public function testAStopSignalInAContainerStopsTheOtherProcessesBeforeTheServer(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        [$worker, $survivors] = $this->taskWorkers($this->bashPath(self::repoRoot()));
        $process = new Process(
            // A container runs Linux, so a run on a Mac says so, or the supervisor builds the Mac bundle.
            [$this->bash, '-c', self::FAKE_PS . 'uname() { echo Linux; }; export -f ps uname; exec "$BASH" "$@"', $this->bash, self::repoRoot() . '/deploy/run-app.sh', $this->frankenphp, 'run', '--config', $this->caddyfile],
            null,
            [
                'TABULARR_DATA_DIR' => $this->dataDir,
                'APP_CONTAINER_DATA' => 'kept',
                'FAKE_HOLD' => '1',
                'FAKE_RUNNER' => '1',
                'FAKE_STOP_SUPERVISOR' => '1',
                'APP_LIFECYCLE_TCP_TABLES' => $this->dataDir . '/no-tcp-table',
            ],
        );
        $process->setTimeout(2.0 * self::WAIT_SECONDS);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        $runner = trim((string) @file_get_contents($this->dataDir . '/group-pids'));

        try {
            self::assertSame(0, $process->getExitCode(), $output);
            self::assertNotSame('', $runner, $output);
            self::assertStringContainsString("stopping this install's other processes: {$runner} -{$worker}", $output);
            self::assertFalse($this->bashPidAlive($runner), 'The background runner outlived the stop. ' . $output);
            self::assertFalse($this->bashPidAlive($worker), 'The task worker outlived the stop. ' . $output);
            foreach ($survivors as $pid) {
                self::assertTrue($this->bashPidAlive($pid), "Process {$pid} is not this install's task worker. " . $output);
            }
            self::assertSame(['ended'], $this->recordedLines('holds-ended'), $output);
            self::assertLessThan(
                (int) strpos($output, 'stopped after about'),
                (int) strpos($output, "stopping this install's other processes"),
                'The other processes stop before the server, so the server closes the databases last. ' . $output,
            );
            self::assertStringEndsWith('Tabularr stopped.', trim($output));
        } finally {
            $this->killPids([$runner, $worker, ...$survivors]);
        }
    }

    /**
     * The container image has no `ps`, so the supervisor reads the processes from /proc, and the
     * background runner, which shares its process group, still stops before the server.
     */
    public function testAStopSignalInAContainerWithoutPsStopsTheRunnerFromProc(): void
    {
        if (!is_dir('/proc') && !$this->bashHasProc()) {
            self::markTestSkipped('This host has no /proc to read processes from.');
        }
        $this->writeCaddyfile(self::ownWebRoot());
        // In a container tini starts the supervisor as the leader of a process group of its own,
        // and the supervisor counts that group's processes as its own only while it leads it. On
        // Linux this test would start it inside PHPUnit's group, so `setsid` makes it a leader as
        // tini does.
        $leader = PHP_OS_FAMILY === 'Linux' ? 'exec setsid "$BASH" "$@"' : 'exec "$BASH" "$@"';
        $process = new Process(
            [$this->bash, '-c', 'ps() { return 127; }; export -f ps; ' . $leader, $this->bash, self::repoRoot() . '/deploy/run-app.sh', $this->frankenphp, 'run', '--config', $this->caddyfile],
            null,
            [
                'TABULARR_DATA_DIR' => $this->dataDir,
                'APP_CONTAINER_DATA' => 'kept',
                'FAKE_HOLD' => '1',
                'FAKE_RUNNER' => '1',
                'FAKE_STOP_SUPERVISOR' => '1',
                'APP_LIFECYCLE_TCP_TABLES' => $this->dataDir . '/no-tcp-table',
            ],
        );
        $process->setTimeout(2.0 * self::WAIT_SECONDS);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        $runner = trim((string) @file_get_contents($this->dataDir . '/group-pids'));

        try {
            self::assertSame(0, $process->getExitCode(), $output);
            self::assertNotSame('', $runner, $output);
            self::assertStringContainsString("stopping this install's other processes: {$runner}", $output);
            self::assertFalse($this->bashPidAlive($runner), 'The background runner outlived the stop. ' . $output);
        } finally {
            $this->killPids([$runner]);
        }
    }

    /** Whether the bash these tests run has a /proc, as Git for Windows' bash has. */
    private function bashHasProc(): bool
    {
        $probe = new Process([$this->bash, '-c', 'test -r "/proc/$$/stat"']);
        $probe->run();

        return $probe->getExitCode() === 0;
    }

    public function testAShutdownOnAMacStopsTheTaskWorkers(): void
    {
        $this->programLinkTo('v2');
        [$worker, $survivors] = $this->taskWorkers($this->bashPath($this->programRoot . '/v2'));

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl], mac: true);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        try {
            self::assertSame(0, $process->getExitCode(), $output);
            self::assertStringContainsString('shutting down; supervisor exiting', $output);
            self::assertFalse($this->bashPidAlive($worker), 'The task worker outlived the shutdown. ' . $output);
            self::assertTrue($this->bashPidAlive($survivors[0]), $output);
        } finally {
            $this->killPids([$worker, ...$survivors]);
        }
    }

    /** A restart keeps every task running, on a Mac as on Linux. */
    public function testARestartOnAMacLeavesTheTaskWorkersRunning(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        [$worker, $survivors] = $this->taskWorkers($this->bashPath(self::repoRoot()));
        file_put_contents($this->dataDir . '/intents', "restart\nshutdown\n");

        try {
            [$exit, $output] = $this->runAppUnderLaunchd(['FAKE_WATCH' => $worker]);

            self::assertSame(0, $exit, $output);
            self::assertSame(['alive', 'alive'], $this->recordedLines('watch'), 'The task worker runs on through the restart. ' . $output);
            self::assertFalse($this->bashPidAlive($worker), 'The shutdown after it stops the task worker. ' . $output);
        } finally {
            $this->killPids([$worker, ...$survivors]);
        }
    }

    public function testABundleARunningProcessUsesIsKept(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $folder = $this->dataDir . '/runtime/frankenphp';
        mkdir($folder . '/in-use/Tabularr.app/Contents/MacOS', 0o777, true);
        mkdir($folder . '/unused/Tabularr.app/Contents/MacOS', 0o777, true);
        file_put_contents($this->dataDir . '/ps', "77 77 {$folder}/in-use/Tabularr.app/Contents/MacOS/frankenphp run --config x\n");

        [$exit, $output] = $this->runAppUnderLaunchd([]);
        [$executable] = $this->bundleExecutables();

        self::assertSame(0, $exit, $output);
        self::assertDirectoryExists($folder . '/in-use', $output);
        self::assertDirectoryDoesNotExist($folder . '/unused', $output);
        self::assertStringContainsString('/in-use, which a running process uses', $output);
        self::assertSame(["run {$executable}"], $this->recordedLines('runs'), $output);
    }

    public function testAKeysFolderWithNoExecutableIsBuiltAgain(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $key = new Process([$this->bash, '-c', 'cat "$1" "$2" | cksum | tr -s " " "-"', $this->bash, $this->frankenphp, self::repoRoot() . '/deploy/macos/server-bundle/Info.plist']);
        $key->mustRun();
        $broken = $this->dataDir . '/runtime/frankenphp/' . trim($key->getOutput()) . '.noindex/Tabularr.app/Contents';
        mkdir($broken, 0o777, true);
        file_put_contents($broken . '/Info.plist', 'what an interrupted removal left');

        [$exit, $output] = $this->runAppUnderLaunchd([]);

        self::assertSame(0, $exit, $output);
        self::assertSame(["run {$broken}/MacOS/frankenphp"], $this->recordedLines('runs'), $output);
        self::assertFileEquals(self::repoRoot() . '/deploy/macos/server-bundle/Info.plist', $broken . '/Info.plist');
    }

    public function testAnUnchangedFrankenphpIsNotCopiedAgain(): void
    {
        $this->programLinkTo('v2');
        $env = ['FAKE_LAUNCHCTL' => $this->launchctl];

        $first = $this->linkedProcess($env, mac: true);
        $first->run();
        $second = $this->linkedProcess($env, mac: true);
        $second->run();

        self::assertStringContainsString('which the server runs', $first->getOutput() . $first->getErrorOutput());
        self::assertStringNotContainsString('which the server runs', $second->getOutput() . $second->getErrorOutput());
        self::assertSame(2, $this->recorded('runs'));
        self::assertCount(1, $this->bundleExecutables());
        self::assertSame(1, substr_count($this->codesignCalls(), '--sign -'), 'An unchanged bundle is signed once.');
    }

    public function testAProgramFolderThatDisappearsLeavesTheServerStopped(): void
    {
        $this->programLinkTo('v1');

        $process = $this->linkedProcess(['APP_LIFECYCLE_HANDOVER_WAIT' => '1']);
        $process->start();
        $this->waitFor(static fn(self $test): bool => $test->recorded('runs') === 1, $process);
        $this->removeProgramLink();
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(69, $process->getExitCode(), $output);
        self::assertSame(1, $this->recorded('runs'), $output);
        self::assertStringContainsString('holds no deploy/run-app.sh after 1s, so the server stays stopped', $output);
    }

    /**
     * `brew uninstall` with the service running leaves its plist, and launchd retried the
     * missing program every 10 s from the next sign-in, measured on macOS 27. The supervisor
     * removes the agents that name the folder and leaves every other one.
     */
    public function testAnUninstallRemovesTheAgentsThatNameTheProgramFolder(): void
    {
        $this->programLinkTo('v1');
        $agents = $this->programRoot . '/home/Library/LaunchAgents';
        mkdir($agents, 0o777, true);
        $plist = static fn(string $program): string => "<plist><dict><key>ProgramArguments</key><array><string>{$program}</string></array></dict></plist>\n";
        $program = $this->bashPath($this->programRoot, physical: false);
        file_put_contents($agents . '/com.tabularr.tabularr.server.plist', $plist($program . '/opt/deploy/macos/Tabularr'));
        file_put_contents($agents . '/com.tabularr.tabularr.window.plist', $plist('/Applications/Tabularr.app/Contents/MacOS/Tabularr'));
        file_put_contents($agents . '/com.tabularr.tabularr.other.plist', $plist($program . '/opt-other/deploy/macos/Tabularr'));
        file_put_contents($agents . '/com.tabularr.soak.plist', $plist($program . '/opt/soak.sh'));

        $process = $this->linkedProcess(['APP_LIFECYCLE_HANDOVER_WAIT' => '1', 'HOME' => $this->programRoot . '/home']);
        $process->start();
        $this->waitFor(static fn(self $test): bool => $test->recorded('runs') === 1, $process);
        $this->removeProgramLink();
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(69, $process->getExitCode(), $output);
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.server.plist', $output);
        self::assertStringContainsString('com.tabularr.tabularr.server.plist, which names the uninstalled program', $output);
        self::assertFileExists($agents . '/com.tabularr.tabularr.window.plist');
        self::assertFileExists($agents . '/com.tabularr.tabularr.other.plist', 'A folder whose name only starts with the same text stays.');
        self::assertFileExists($agents . '/com.tabularr.soak.plist', 'Only the app\'s own agents are looked at.');
    }

    public function testOffAMacAProgramFolderReachedDirectlyRunsTheBundledFrankenphp(): void
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            self::markTestSkipped('On a Mac run-app.sh runs the server from the bundle it builds, which the Mac tests check.');
        }
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runApp([]);

        self::assertSame(0, $exit, $output);
        self::assertSame(["run {$this->frankenphp}"], $this->recordedLines('runs'), $output);
        self::assertDirectoryDoesNotExist($this->dataDir . '/runtime/frankenphp');
    }

    public function testOnAMacAProgramFolderReachedDirectlyRunsATabularrBundle(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runAppUnderLaunchd([]);
        [$executable] = $this->bundleExecutables();
        $contents = dirname($executable, 2);

        self::assertSame(0, $exit, $output);
        self::assertSame(["run {$executable}"], $this->recordedLines('runs'), $output);
        self::assertFileEquals($this->frankenphp, $executable);
        self::assertFileEquals(self::repoRoot() . '/deploy/macos/server-bundle/Info.plist', $contents . '/Info.plist');
        self::assertStringEndsWith('/Tabularr.app/Contents/MacOS/frankenphp', $executable);
        self::assertStringEndsWith('.noindex', dirname($executable, 4), 'Spotlight skips the folder, so its answer to "Tabularr" is the app rather than this bundle.');
        self::assertMatchesRegularExpression('~^--force --sign - --timestamp=none \S+/runtime/frankenphp/\.partial\.\w+/Tabularr\.app$~m', $this->codesignCalls(), 'The bundle is signed before it is renamed into place.');
    }

    public function testABundleIsBuiltBesideTheOldOnesAndReplacesTheBareCopy(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());
        $folder = $this->dataDir . '/runtime/frankenphp';
        mkdir($folder . '/old-key/Tabularr.app/Contents/MacOS', 0o777, true);
        file_put_contents($folder . '/frankenphp', "#!/bin/bash\necho the bare copy an earlier release ran\n");
        $lsregister = $this->dataDir . '/lsregister';
        file_put_contents($lsregister, "#!/bin/bash\necho \"\$1 \${2##*/runtime/frankenphp/}\" >> \"\$TABULARR_DATA_DIR/lsregister-calls\"\n");
        chmod($lsregister, 0o755);

        [$exit, $output] = $this->runAppUnderLaunchd(['APP_LIFECYCLE_LSREGISTER' => $this->bashPath($this->dataDir) . '/lsregister']);
        [$executable] = $this->bundleExecutables();
        $key = basename(dirname($executable, 4));

        self::assertSame(0, $exit, $output);
        self::assertSame([$key], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])), $output);
        self::assertSame(
            "-u old-key/Tabularr.app\n-f {$key}/Tabularr.app\n",
            (string) @file_get_contents($this->dataDir . '/lsregister-calls'),
            'An old bundle is forgotten before it is removed, and the one the server runs is registered, so tccutil finds its identifier.',
        );
    }

    /**
     * A Developer ID build ships the server bundle signed on the build rig. It is copied byte
     * for byte, checked and never signed again here, because an ad-hoc signature would drop the
     * Team ID every privacy answer is keyed to.
     */
    public function testASignedBundleIsCopiedAsItIsAndNeverSignedAgain(): void
    {
        $this->programLinkTo('v2');
        $signed = $this->addSignedBundle($this->programRoot . '/v2', '10500');

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl], mac: true);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        [$executable] = $this->bundleExecutables();
        $copy = dirname($executable, 3);

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertSame(["run {$executable}"], $this->recordedLines('runs'), $output);
        self::assertStringStartsWith('signed-', basename(dirname($copy)), $output);
        self::assertStringEndsWith('.noindex', basename(dirname($copy)));
        foreach (['Contents/Info.plist', 'Contents/MacOS/frankenphp', 'Contents/Resources/Tabularr.icns', 'Contents/_CodeSignature/CodeResources'] as $file) {
            self::assertFileEquals($signed . '/' . $file, $copy . '/' . $file, $file);
        }
        self::assertStringContainsString('copied ', $output);
        self::assertStringContainsString('which the server runs', $output);
        self::assertMatchesRegularExpression('~^--verify --strict \S+/runtime/frankenphp/\.partial\.\w+/Tabularr\.app$~m', $this->codesignCalls(), 'The copy is checked before it is renamed into place.');
        self::assertStringNotContainsString('--sign', $this->codesignCalls(), 'A signed bundle is never signed again.');
    }

    /** An unchanged signed bundle is not copied again, and a new one replaces it at the next start. */
    public function testASignedBundleIsCopiedOncePerVersion(): void
    {
        $this->programLinkTo('v2');
        $this->addSignedBundle($this->programRoot . '/v2', '10500');
        $env = ['FAKE_LAUNCHCTL' => $this->launchctl];

        $first = $this->linkedProcess($env, mac: true);
        $first->run();
        [$before] = $this->bundleExecutables();
        $second = $this->linkedProcess($env, mac: true);
        $second->run();
        $this->addSignedBundle($this->programRoot . '/v2', '10501');
        $third = $this->linkedProcess($env, mac: true);
        $third->run();
        $output = $third->getOutput() . $third->getErrorOutput();
        $after = $this->bundleExecutables();

        self::assertStringContainsString('which the server runs', $first->getOutput() . $first->getErrorOutput());
        self::assertStringNotContainsString('which the server runs', $second->getOutput() . $second->getErrorOutput());
        self::assertStringContainsString('which the server runs', $output);
        self::assertCount(1, $after, $output);
        self::assertNotSame($before, $after[0], 'A new version is a new bundle folder.');
        self::assertFileDoesNotExist($before, 'The earlier version\'s bundle is removed.');
        self::assertSame(3, $this->recorded('runs'));
    }

    /**
     * A signed bundle whose copy codesign rejects runs where it is, once codesign accepts it there,
     * because an ad-hoc copy carries no Team ID, and the Mac window opens no Server without one.
     */
    public function testASignedBundleWhoseCopyDoesNotVerifyRunsWhereItIs(): void
    {
        $this->programLinkTo('v2');
        $this->addSignedBundle($this->programRoot . '/v2', '10500');

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl, 'FAKE_CODESIGN_REJECTS' => '/.partial.'], mac: true);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        $runs = $this->recordedLines('runs');

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertCount(1, $runs, $output);
        self::assertStringEndsWith('/deploy/macos/server-bundle/Tabularr.app/Contents/MacOS/frankenphp', $runs[0]);
        self::assertStringNotContainsString($this->dataDir, $runs[0], 'The shipped bundle runs, not a copy in the data root.');
        self::assertStringContainsString('codesign does not accept the copy of ', $output);
        self::assertStringContainsString('so the server runs the signed bundle where it is: ', $output);
        self::assertMatchesRegularExpression('~^--verify --strict \S+/deploy/macos/server-bundle/Tabularr\.app$~m', $this->codesignCalls(), 'The shipped bundle is checked before it runs.');
        self::assertStringNotContainsString('--sign', $this->codesignCalls(), 'A signed bundle is never signed again, and no ad-hoc one is made.');
        self::assertSame([], $this->bundleExecutables(), 'Nothing of the rejected copy is left.');
    }

    /** A signed bundle that codesign rejects even where it is gives way to an ad-hoc one. */
    public function testASignedBundleThatDoesNotVerifyGivesWayToAnAdHocOne(): void
    {
        $this->programLinkTo('v2');
        $this->addSignedBundle($this->programRoot . '/v2', '10500');

        $process = $this->linkedProcess(['FAKE_LAUNCHCTL' => $this->launchctl, 'FAKE_CODESIGN_VERIFY_EXIT' => '1'], mac: true);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        [$executable] = $this->bundleExecutables();

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertSame(["run {$executable}"], $this->recordedLines('runs'), $output);
        self::assertStringNotContainsString('signed-', $executable);
        self::assertFileEquals($this->programRoot . '/v2/deploy/macos/server-bundle/Info.plist', dirname($executable, 2) . '/Info.plist');
        self::assertStringContainsString('codesign does not accept the copy of ', $output);
        self::assertStringContainsString(': the fake codesign rejects it', $output);
        self::assertStringContainsString('so the server signs one of its own', $output);
        self::assertMatchesRegularExpression('~^--force --sign - ~m', $this->codesignCalls());
        self::assertCount(1, glob($this->dataDir . '/runtime/frankenphp/*') ?: [], 'Nothing of the rejected copy is left.');
    }

    public function testAFailedSignatureRunsTheBundledFrankenphp(): void
    {
        $this->writeCaddyfile(self::ownWebRoot());

        [$exit, $output] = $this->runAppUnderLaunchd(['FAKE_CODESIGN_EXIT' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertSame(["run {$this->frankenphp}"], $this->recordedLines('runs'), $output);
        self::assertStringContainsString('could not build ', $output);
        self::assertStringContainsString('could not sign ', $output);
        self::assertStringContainsString(': the fake codesign refused', $output, 'The log says why the build failed.');
        self::assertSame([], $this->bundleExecutables());
        self::assertSame([], glob($this->dataDir . '/runtime/frankenphp/.partial.*') ?: [], 'A failed build leaves nothing behind.');
    }

    /**
     * Makes `<program root>/opt` name the version folder given, as Homebrew's opt link names a
     * Cellar folder. Each version holds a copy of run-app.sh and a fake frankenphp. v1's server
     * runs until it is stopped, and v2's asks for a shutdown, which ends a case.
     */
    private function programLinkTo(string $version): void
    {
        foreach (['v1' => "FAKE_HOLD=1\n", 'v2' => ''] as $name => $hold) {
            $folder = $this->programRoot . '/' . $name;
            if (is_dir($folder)) {
                continue;
            }
            mkdir($folder . '/deploy', 0o777, true);
            mkdir($folder . '/runtime/frankenphp', 0o777, true);
            copy(self::repoRoot() . '/deploy/run-app.sh', $folder . '/deploy/run-app.sh');
            chmod($folder . '/deploy/run-app.sh', 0o755);
            $this->addBundleTemplate($folder);
            file_put_contents(
                $folder . '/runtime/frankenphp/frankenphp',
                str_replace("#!/bin/bash\n", "#!/bin/bash\n" . $hold, self::FAKE_FRANKENPHP),
            );
            chmod($folder . '/runtime/frankenphp/frankenphp', 0o755);
        }
        $this->removeProgramLink();
        if (!@symlink($this->programRoot . '/' . $version, $this->programRoot . '/opt')) {
            self::markTestSkipped('This host cannot make a folder symlink to stand in for Homebrew\'s opt link.');
        }
    }

    private function removeProgramLink(): void
    {
        $link = $this->programRoot . '/opt';
        if (is_link($link)) {
            PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
        }
    }

    public function testACopyWhoseAppIsInTheTrashStaysDownAndRemovesTheAgentsThatNameIt(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        $this->fileId($this->programRoot . '/home/.Trash/Tabularr.app', '5 42');

        $output = $this->runCopy($copy, 0);

        self::assertStringContainsString("Tabularr.app at {$app}, which this server came from, is trashed", $output);
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.server.plist');
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.window.plist');
        self::assertFileExists($agents . '/com.tabularr.tabularr.brew.plist', 'An agent that names neither the copy nor the app stays.');
        self::assertFileExists($agents . '/com.tabularr.tabularr.other.plist', 'An app whose path only starts with the same text stays.');
        self::assertFileExists($agents . '/com.tabularr.soak.plist');
        self::assertMatchesRegularExpression('~^bootout gui/\d+/com\.tabularr\.tabularr\.server$~m', $this->launchctlCalls(), $output);
        self::assertDirectoryDoesNotExist($copy, 'The server copy goes with its app, which copies a new one when it opens again.');
        self::assertDirectoryExists($this->dataDir . '/runtime', 'The data root stays.');
    }

    public function testACopyWhoseAppIsDeletedStaysDown(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        mkdir($this->programRoot . '/vol/5/1', 0o777, true);

        $output = $this->runCopy($copy, 0);

        self::assertStringContainsString("Tabularr.app at {$app}, which this server came from, is deleted", $output);
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.server.plist');
        self::assertDirectoryDoesNotExist($copy);
    }

    public function testACopyWhoseAppIsInstalledStartsFromATabularrBundle(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        mkdir($app . '/Contents/MacOS', 0o777, true);

        $output = $this->runCopy($copy, 1);

        self::assertSame(['run ' . $this->bundleExecutables()[0]], $this->recordedLines('runs'), $output);
        self::assertFileExists($agents . '/com.tabularr.tabularr.server.plist');
        self::assertFileExists($agents . '/com.tabularr.tabularr.window.plist');
        self::assertFileExists($copy . '/deploy/run-app.sh');
    }

    /**
     * The window writes `&` as `&amp;` in its sign-in agent, and a raw `&` makes the plist one
     * launchd refuses, so the window would not open at sign-in.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function namesThatNeedEscaping(): iterable
    {
        yield 'renamed to a name with an ampersand' => ['Tabularr.app', 'Tabularr & Co.app'];
        yield 'renamed from a name with an ampersand' => ['Tabularr & Co.app', 'Tabularr.app'];
    }

    #[DataProvider('namesThatNeedEscaping')]
    public function testACopyFollowsItsAppAcrossANameThatNeedsEscaping(string $from, string $to): void
    {
        [$copy, $app, $agents] = $this->macAppCopy($from);
        $moved = $this->programRoot . '/elsewhere/' . $to;
        mkdir($moved . '/Contents/MacOS', 0o777, true);
        mkdir($this->programRoot . '/vol/5', 0o777, true);
        if (!@symlink($moved, $this->programRoot . '/vol/5/42')) {
            self::markTestSkipped('This host cannot make a folder symlink to stand in for /.vol.');
        }
        $this->fileId($moved, '5 42');

        $output = $this->runCopy($copy, 1);
        $window = (string) file_get_contents($agents . '/com.tabularr.tabularr.window.plist');

        self::assertStringContainsString("moved from {$app} to ", $output);
        self::assertStringContainsString('<string>' . self::xmlText($this->bashPath($moved)) . '/Contents/MacOS/Tabularr</string>', $window, $output);
        self::assertStringNotContainsString('& ', $window, 'A raw ampersand makes the plist invalid.');
    }

    public function testACopyWhoseAppWithAnAmpersandIsInTheTrashRemovesItsAgents(): void
    {
        [$copy, , $agents] = $this->macAppCopy('Tabularr & Co.app');
        $this->fileId($this->programRoot . '/home/.Trash/Tabularr & Co.app', '5 42');

        $output = $this->runCopy($copy, 0);

        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.window.plist', $output);
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.server.plist', $output);
    }

    public function testACopyFollowsItsAppWhenItIsRenamedOrMoved(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        $moved = $this->programRoot . '/elsewhere/Tabularr 2.app';
        mkdir($moved . '/Contents/MacOS', 0o777, true);
        mkdir($this->programRoot . '/vol/5', 0o777, true);
        if (!@symlink($moved, $this->programRoot . '/vol/5/42')) {
            self::markTestSkipped('This host cannot make a folder symlink to stand in for /.vol.');
        }
        $this->fileId($moved, '5 42');

        $output = $this->runCopy($copy, 1);
        $now = $this->bashPath($moved);

        self::assertStringContainsString("moved from {$app} to {$now}, so the server follows it", $output);
        self::assertSame("{$now}\n5 42\n", file_get_contents($copy . '/app-location'));
        self::assertStringContainsString("<string>{$now}/Contents/MacOS/Tabularr</string>", (string) file_get_contents($agents . '/com.tabularr.tabularr.window.plist'));
        self::assertFileExists($agents . '/com.tabularr.tabularr.server.plist');
    }

    /**
     * A deleted app is followed only to a copy the window would run from that holds the copy's
     * own build. Spotlight lists the others first, so each would be taken if it counted.
     */
    public function testADeletedAppIsFollowedOnlyToACopyOfTheSameBuild(): void
    {
        [$copy, $app] = $this->macAppCopy();
        mkdir($this->programRoot . '/vol/5/1', 0o777, true);
        $found = [
            $this->appWithBuild('/External/.Trashes/501/Tabularr.app', 'build 1'),
            $this->appWithBuild('/Downloads/AppTranslocation/1/d/Tabularr.app', 'build 1'),
            $this->appWithBuild('/Downloads/Tabularr.app', 'build 0'),
            $this->appWithBuild('/Users/me/Applications/Tabularr.app', 'build 1'),
        ];
        file_put_contents($this->programRoot . '/mdfind', "/Volumes/Tabularr/Tabularr.app\n" . implode("\n", $found) . "\n");

        $output = $this->runCopy($copy, 1, ['FAKE_MDFIND' => $this->programRoot . '/mdfind']);

        self::assertStringContainsString("moved from {$app} to {$found[3]}, so the server follows it", $output);
    }

    public function testADeletedAppWithOnlyAnotherBuildElsewhereStaysDown(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        mkdir($this->programRoot . '/vol/5/1', 0o777, true);
        file_put_contents($this->programRoot . '/mdfind', $this->appWithBuild('/Downloads/Tabularr.app', 'build 0') . "\n");

        $output = $this->runCopy($copy, 0, ['FAKE_MDFIND' => $this->programRoot . '/mdfind']);

        self::assertStringContainsString("Tabularr.app at {$app}, which this server came from, is deleted", $output);
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.server.plist');
    }

    /** Dragging the app to the Trash removes it even while another copy of it is installed. */
    public function testAnAppInTheTrashIsNeverFollowedToAnotherCopy(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        $this->fileId($this->programRoot . '/home/.Trash/Tabularr.app', '5 42');
        file_put_contents($this->programRoot . '/mdfind', $this->appWithBuild('/Users/me/Applications/Tabularr.app', 'build 1') . "\n");

        $output = $this->runCopy($copy, 0, ['FAKE_MDFIND' => $this->programRoot . '/mdfind']);

        self::assertStringContainsString("Tabularr.app at {$app}, which this server came from, is trashed", $output);
        self::assertStringNotContainsString('follows it', $output);
        self::assertFileDoesNotExist($agents . '/com.tabularr.tabularr.server.plist');
        self::assertDirectoryDoesNotExist($copy);
    }

    /**
     * On a volume that cannot swap two folders in one step, update-app.sh moves the old app aside
     * and the new one into its place, and a Mac that restarts between the two leaves no app.
     */
    public function testAnUpdateStoppedBetweenItsRenamesPutsTheOldAppBack(): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        $aside = $this->hiddenApp('.Tabularr.app.old-4711', 'old');
        $this->fileId($aside, '5 42');
        $this->hiddenApp('.Tabularr.app.update-4711', 'new');

        $output = $this->runCopy($copy, 1);

        self::assertStringEqualsFile($app . '/Contents/MacOS/Tabularr', 'old', $output);
        self::assertSame([basename($app)], $this->appsIn(dirname($app)), $output);
        self::assertSame($app . "\n5 42\n", file_get_contents($copy . '/app-location'), 'The server goes on naming the app where it was.');
        self::assertFileExists($agents . '/com.tabularr.tabularr.window.plist');
    }

    public function testWhatAStoppedUpdateLeftBesideTheAppIsDeleted(): void
    {
        [$copy, $app] = $this->macAppCopy();
        mkdir($app . '/Contents/MacOS', 0o777, true);
        $this->hiddenApp('.Tabularr.app.update-4711', 'new');
        $this->hiddenApp('.Tabularr.app.old-4712', 'old');

        $output = $this->runCopy($copy, 1);

        self::assertSame([basename($app)], $this->appsIn(dirname($app)), $output);
    }

    /**
     * The app of another account of the Mac cannot be deleted by this one, so the log says that it
     * is still there, and the start goes on.
     */
    public function testAnOldAppThatCannotBeDeletedIsNotSaidToBeDeleted(): void
    {
        [$copy, $app] = $this->macAppCopy();
        mkdir($app . '/Contents/MacOS', 0o777, true);
        $left = $this->hiddenApp('.Tabularr.app.old-4712', 'old');

        $output = $this->runCopy($copy, 1, ['FAKE_NOT_MINE' => '.Tabularr.app.old-4712']);

        self::assertDirectoryExists($left, $output);
        self::assertStringContainsString('.Tabularr.app.old-4712, an earlier Tabularr.app that this account may not delete', $output);
        self::assertStringNotContainsString('.Tabularr.app.old-4712, which a stopped update left', $output);
    }

    public function testAnUpdateThatIsRunningKeepsItsFolders(): void
    {
        [$copy, $app] = $this->macAppCopy();
        mkdir($app . '/Contents/MacOS', 0o777, true);
        $this->hiddenApp('.Tabularr.app.update-4711', 'new');
        file_put_contents($this->dataDir . '/ps', "4711 4711 /bin/bash {$copy}/deploy/macos/update-app.sh --image x.dmg\n");

        $output = $this->runCopy($copy, 1);

        self::assertSame(['.Tabularr.app.update-4711', basename($app)], $this->appsIn(dirname($app)), $output);
    }

    /** One of the hidden folders update-app.sh keeps beside the app while it works. */
    private function hiddenApp(string $name, string $program): string
    {
        $folder = $this->programRoot . '/Applications/' . $name;
        mkdir($folder . '/Contents/MacOS', 0o777, true);
        file_put_contents($folder . '/Contents/MacOS/Tabularr', $program);

        return $folder;
    }

    /** @return list<string> */
    private function appsIn(string $folder): array
    {
        return array_values(array_filter(scandir($folder) ?: [], static fn(string $name): bool => str_contains($name, '.app')));
    }

    /** An app under the test root whose server payload carries the stamped build `$build`. */
    private function appWithBuild(string $relative, string $build): string
    {
        $app = $this->programRoot . $relative;
        mkdir($app . '/Contents/MacOS', 0o777, true);
        mkdir($app . '/Contents/Resources/server/src/Core', 0o777, true);
        file_put_contents($app . '/Contents/Resources/server/src/Core/AppVersion.php', $build);

        return $app;
    }

    /**
     * Each case the check cannot settle starts the server: a record with no inode, a volume
     * whose number changed, and a volume /.vol does not answer for, as when it is not mounted.
     *
     * @return iterable<string, array{?string, bool}>
     */
    public static function unsettledApps(): iterable
    {
        yield 'a record with no inode' => [null, true];
        yield 'a renumbered volume' => ['9 1', true];
        yield 'a volume /.vol does not answer for' => ['5 1', false];
    }

    #[DataProvider('unsettledApps')]
    public function testACopyWhoseAppCannotBeFoundStillStarts(?string $parentId, bool $mounted): void
    {
        [$copy, $app, $agents] = $this->macAppCopy();
        if ($parentId === null) {
            file_put_contents($copy . '/app-location', $app . "\n");
        } else {
            $this->fileId($this->programRoot . '/Applications', $parentId);
        }
        if ($mounted) {
            mkdir($this->programRoot . '/vol/5/1', 0o777, true);
        }

        $output = $this->runCopy($copy, 1);

        self::assertStringNotContainsString('stays down', $output);
        self::assertFileExists($agents . '/com.tabularr.tabularr.server.plist');
        self::assertFileExists($agents . '/com.tabularr.tabularr.window.plist');
    }

    /**
     * Runs a Mac app copy's run-app.sh, and asserts it exits 0 having started the server
     * `$runs` times.
     *
     * @param array<string, string> $env
     */
    private function runCopy(string $copy, int $runs, array $env = []): string
    {
        $process = $this->programProcess($copy, $env + $this->macEnv(), mac: true);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertSame($runs, $this->recorded('runs'), $output);

        return $output;
    }

    /** The payload's server bundle template, with a stand-in icon, under a program folder. */
    private function addBundleTemplate(string $program): void
    {
        mkdir($program . '/deploy/macos/server-bundle', 0o777, true);
        copy(self::repoRoot() . '/deploy/macos/server-bundle/Info.plist', $program . '/deploy/macos/server-bundle/Info.plist');
        file_put_contents($program . '/deploy/macos/server-bundle/Tabularr.icns', 'icns');
    }

    /**
     * The signed server bundle a Developer ID build ships, with the program's own fake
     * frankenphp, an Info.plist carrying build `$build` and a stand-in seal.
     */
    private function addSignedBundle(string $program, string $build): string
    {
        $bundle = $program . '/deploy/macos/server-bundle/Tabularr.app';
        foreach (['MacOS', 'Resources', '_CodeSignature'] as $folder) {
            if (!is_dir($bundle . '/Contents/' . $folder)) {
                mkdir($bundle . '/Contents/' . $folder, 0o777, true);
            }
        }
        $plist = (string) file_get_contents($program . '/deploy/macos/server-bundle/Info.plist');
        file_put_contents($bundle . '/Contents/Info.plist', (string) preg_replace('~(<key>CFBundleVersion</key>\s*<string>)1(</string>)~', '${1}' . $build . '${2}', $plist));
        file_put_contents($bundle . '/Contents/Resources/Tabularr.icns', 'icns');
        file_put_contents($bundle . '/Contents/_CodeSignature/CodeResources', 'seal of ' . $build);
        copy($program . '/runtime/frankenphp/frankenphp', $bundle . '/Contents/MacOS/frankenphp');
        chmod($bundle . '/Contents/MacOS/frankenphp', 0o755);

        return $bundle;
    }

    /** @return list<string> Each built bundle's executable, as run-app.sh names it. */
    private function bundleExecutables(): array
    {
        $found = glob($this->dataDir . '/runtime/frankenphp/*/Tabularr.app/Contents/MacOS/frankenphp') ?: [];

        return array_map(static fn(string $path): string => str_replace('\\', '/', $path), $found);
    }

    /**
     * Starts three stand-ins that each lead a process group: this install's task worker, a
     * process that only names its script, and another install's task worker, and lists them in
     * the fake `ps` as such.
     *
     * @return array{string, list<string>} The task worker's pid, and the other two.
     */
    private function taskWorkers(string $program): array
    {
        $pids = [];
        for ($i = 0; $i < 3; $i++) {
            $sleeper = new Process([$this->bash, '-c', 'sleep 300 < /dev/null > /dev/null 2>&1 & echo "$!"']);
            $sleeper->mustRun();
            $pids[] = trim($sleeper->getOutput());
        }
        [$worker, $reader, $other] = $pids;
        file_put_contents(
            $this->dataDir . '/ps',
            "{$worker} {$worker} /x/Tabularr.app/Contents/MacOS/frankenphp php-cli {$program}/bin/task-worker.php 7\n"
            . "{$reader} {$reader} less {$program}/bin/task-worker.php\n"
            . "{$other} {$other} /x/frankenphp php-cli {$program}-other/bin/task-worker.php 8\n",
        );

        return [$worker, [$reader, $other]];
    }

    /** @param list<string> $pids */
    private function killPids(array $pids): void
    {
        (new Process([$this->bash, '-c', 'kill -KILL "$@" 2>/dev/null; exit 0', $this->bash, ...$pids]))->run();
    }

    private function bashPidAlive(string $pid): bool
    {
        $probe = new Process([$this->bash, '-c', 'kill -0 "$1" 2>/dev/null', $this->bash, $pid]);
        $probe->run();

        return $probe->getExitCode() === 0;
    }

    private function codesignCalls(): string
    {
        $path = $this->dataDir . '/codesign';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** Gives a folder the "DEVICE INODE" the fake `stat` reports for it. */
    private function fileId(string $folder, string $id): void
    {
        if (!is_dir($folder)) {
            mkdir($folder, 0o777, true);
        }
        file_put_contents($folder . '/.fake-id', $id);
    }

    /**
     * tabularr-agent.sh writes the app-location the check above reads, when the Mac app is the
     * process that runs it, and writes nothing for a shell.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function agentCallers(): iterable
    {
        yield 'the Mac app' => ['@APP@/Contents/MacOS/Tabularr', true];
        yield 'a shell' => ['-zsh', false];
        yield 'another app' => ['/Applications/Utilities/Terminal.app/Contents/MacOS/Terminal', false];
        yield 'a translocated copy' => ['@APP@/AppTranslocation/1/d/Tabularr.app/Contents/MacOS/Tabularr', false];
    }

    #[DataProvider('agentCallers')]
    public function testTheAgentScriptRecordsTheAppThatRegistersIt(string $caller, bool $recorded): void
    {
        $home = $this->programRoot . '/home';
        $copy = $home . '/Library/Application Support/com.tabularr.tabularr.shell/server/0.1.0-1-abc';
        mkdir($copy . '/deploy/macos', 0o777, true);
        mkdir($copy . '/runtime/frankenphp', 0o777, true);
        foreach (['tabularr-agent.sh', 'com.tabularr.tabularr.server.plist'] as $file) {
            copy(self::repoRoot() . '/deploy/macos/' . $file, $copy . '/deploy/macos/' . $file);
        }
        file_put_contents($copy . '/runtime/frankenphp/frankenphp', self::FAKE_FRANKENPHP);
        chmod($copy . '/runtime/frankenphp/frankenphp', 0o755);
        $app = $this->bashPath($this->programRoot) . '/Applications/Tabularr.app';
        mkdir($this->programRoot . '/Applications/Tabularr.app/Contents/Resources/server', 0o777, true);
        mkdir($this->programRoot . '/Applications/Tabularr.app/AppTranslocation/1/d/Tabularr.app/Contents/Resources/server', 0o777, true);

        $process = new Process(
            [
                $this->bash,
                '-c',
                'ps() { echo "$FAKE_CALLER"; }; plutil() { return 0; }; launchctl() { [ "$1" != print ]; }; '
                . 'stat() { echo "5 42"; }; export -f ps plutil launchctl stat; exec "$BASH" "$@"',
                $this->bash,
                $copy . '/deploy/macos/tabularr-agent.sh',
                'install',
            ],
            null,
            ['HOME' => $home, 'FAKE_CALLER' => str_replace('@APP@', $app, $caller), 'TABULARR_DATA_DIR' => $this->dataDir],
        );
        $process->setTimeout(self::WAIT_SECONDS);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(0, $process->getExitCode(), $output);
        if ($recorded) {
            self::assertSame($app . "\n5 42\n", file_get_contents($copy . '/app-location'), $output);
        } else {
            self::assertFileDoesNotExist($copy . '/app-location', $output);
        }
    }

    /**
     * A program folder as the Mac app copies it, with an app-location naming an app under
     * `<root>/Applications`, which a case creates or leaves missing, and a LaunchAgents folder
     * under a fake home holding the copy's agent, the app's sign-in agent, another install's
     * agent and the soak's.
     *
     * @return array{string, string, string}
     */
    private function macAppCopy(string $appName = 'Tabularr.app'): array
    {
        $copy = $this->programRoot . '/com.tabularr.tabularr.shell/server/0.1.0-1-abc';
        mkdir($copy . '/deploy', 0o777, true);
        mkdir($copy . '/runtime/frankenphp', 0o777, true);
        mkdir($copy . '/src/Core', 0o777, true);
        file_put_contents($copy . '/src/Core/AppVersion.php', 'build 1');
        copy(self::repoRoot() . '/deploy/run-app.sh', $copy . '/deploy/run-app.sh');
        chmod($copy . '/deploy/run-app.sh', 0o755);
        $this->addBundleTemplate($copy);
        file_put_contents($copy . '/runtime/frankenphp/frankenphp', self::FAKE_FRANKENPHP);
        chmod($copy . '/runtime/frankenphp/frankenphp', 0o755);
        $app = $this->programRoot . '/Applications/' . $appName;
        file_put_contents($copy . '/app-location', $app . "\n5 42\n");
        $this->fileId($this->programRoot . '/Applications', '5 1');

        $agents = $this->programRoot . '/home/Library/LaunchAgents';
        mkdir($agents, 0o777, true);
        $plist = static fn(string $program): string => '<plist><dict><key>ProgramArguments</key><array><string>'
            . self::xmlText($program) . "</string></array></dict></plist>\n";
        file_put_contents($agents . '/com.tabularr.tabularr.server.plist', $plist($this->bashPath($copy) . '/deploy/macos/Tabularr'));
        file_put_contents($agents . '/com.tabularr.tabularr.window.plist', $plist($app . '/Contents/MacOS/Tabularr'));
        file_put_contents($agents . '/com.tabularr.tabularr.other.plist', $plist($app . '.old/Contents/MacOS/Tabularr'));
        file_put_contents($agents . '/com.tabularr.tabularr.brew.plist', $plist('/opt/homebrew/opt/tabularr/libexec/deploy/macos/Tabularr'));
        file_put_contents($agents . '/com.tabularr.soak.plist', $plist($copy . '/soak.sh'));
        $this->writeCaddyfile(self::ownWebRoot());

        return [$copy, $app, $agents];
    }

    /** @return array<string, string> */
    private function macEnv(): array
    {
        return [
            'FAKE_LAUNCHCTL'               => $this->launchctl,
            'HOME'                         => $this->programRoot . '/home',
            'XPC_SERVICE_NAME'             => 'com.tabularr.tabularr.server',
            'APP_LIFECYCLE_STAY_DOWN_EXIT'  => '0',
            'APP_LIFECYCLE_VOLFS'           => $this->programRoot . '/vol',
            'APP_LIFECYCLE_REMOVED_RECHECK' => '0',
        ];
    }

    /**
     * The folder as bash's `pwd -P` names it, which is how run-app.sh compares it, or as `pwd`
     * names it when `$physical` is false. That is the name run-app.sh gives its own program
     * folder, and the name Homebrew's plist starts it by, which on a Mac keeps a temporary
     * folder under /var where `pwd -P` names it under /private/var.
     */
    private function bashPath(string $folder, bool $physical = true): string
    {
        $process = new Process([$this->bash, '-c', 'cd "$1" && pwd ' . ($physical ? '-P' : '-L'), $this->bash, $folder]);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /**
     * run-app.sh started through the opt link, as Homebrew's service starts it, on a fake
     * macOS when `$mac` is true.
     *
     * @param array<string, string> $env
     */
    private function linkedProcess(array $env, bool $mac = false): Process
    {
        return $this->programProcess($this->programRoot . '/opt', $env, $mac);
    }

    /**
     * The run-app.sh in a program folder, started with that folder's frankenphp. On a fake
     * macOS the supervisor's pid is recorded for the fake `launchctl`, as runAppUnderLaunchd does.
     *
     * @param array<string, string> $env
     */
    private function programProcess(string $program, array $env, bool $mac = false): Process
    {
        $command = [$program . '/deploy/run-app.sh', $program . '/runtime/frankenphp/frankenphp', 'run', '--config', $this->caddyfile];
        $prefix = $mac
            ? 'echo $$ > "$TABULARR_DATA_DIR/supervisor.pid"; uname() { echo Darwin; }; '
                . 'launchctl() { "$BASH" "$FAKE_LAUNCHCTL" "$@"; }; '
                . 'rm() { [ -n "${FAKE_NOT_MINE:-}" ] && case "$*" in *"$FAKE_NOT_MINE"*) return 1 ;; esac; command rm "$@"; }; '
                . 'stat() { cat "$3/.fake-id" 2>/dev/null; }; mdfind() { cat "${FAKE_MDFIND:-/nonexistent}" 2>/dev/null; }; '
                . self::FAKE_CODESIGN . self::FAKE_PS . 'export -f uname launchctl rm stat mdfind codesign ps; '
            : '';
        $process = new Process(
            [$this->bash, '-c', $prefix . 'exec "$BASH" "$@"', $this->bash, ...$command],
            null,
            // Not this host's own tables, which may list a listener on the port.
            ['TABULARR_DATA_DIR' => $this->dataDir] + $env + ['APP_LIFECYCLE_TCP_TABLES' => $this->dataDir . '/no-tcp-table'],
        );
        $process->setTimeout(2.0 * self::WAIT_SECONDS);

        return $process;
    }

    /** @param callable(self): bool $ready */
    private function waitFor(callable $ready, Process $process): void
    {
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (!$ready($this)) {
            if (!$process->isRunning() || microtime(true) > $deadline) {
                self::fail('The supervisor did not reach the expected state. ' . $process->getOutput() . $process->getErrorOutput());
            }
            usleep(50_000);
        }
    }

    /** @return list<string> */
    private function recordedLines(string $record): array
    {
        $path = $this->dataDir . '/' . $record;
        $lines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];

        return array_map(static fn(string $line): string => str_replace('\\', '/', $line), $lines);
    }

    /** The template's own `root` line of the file hand-off, so the fixture follows the template. */
    public static function handoffRootLine(): string
    {
        $template = (string) file_get_contents(__DIR__ . '/../../../Caddyfile.template');
        $found = preg_match('/^[ 	]*root \{resp\.header\.X-Tabularr-File-Root\}[ 	]*$/m', $template, $matches) === 1 ? $matches[0] : null;
        self::assertNotNull($found, 'The template hands off files with a placeholder root.');

        return $found;
    }

    private function writeCaddyfile(string $root): void
    {
        file_put_contents(
            $this->caddyfile,
            "{\n\tadmin 127.0.0.1:2019\n}\n:7676 {\n\troot * \"{$root}\"\n\tphp_server {\n\t\troot \"{$root}\"\n\t}\n}\n",
        );
    }

    /** A config.json that names this server.port, written as the app writes it, one setting a line. */
    private function writePortSetting(int $port): void
    {
        file_put_contents($this->dataDir . '/config.json', "{\n    \"global_config\": {\n        \"server.port\": $port\n    }\n}\n");
    }

    /** The config.json the fake moves into place before it asks for the next intent, with this server.port. */
    private function savePortSettingBeforeTheRestart(int $port): void
    {
        file_put_contents($this->dataDir . '/config-saved-before-intent.json', "{\n    \"global_config\": {\n        \"server.port\": $port\n    }\n}\n");
    }

    /** A kernel listener table with one row, for the port in hex and the state given. */
    private function writeTcpTable(string $port, string $state): string
    {
        $head = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n";
        $row = "   0: 00000000:%s 00000000:0000 %s 00000000:00000000 00:00000000 00000000  1000        0 31 1\n";
        file_put_contents($this->dataDir . '/listening', $head . sprintf($row, '1DFC', '0A'));
        $table = str_replace('\\', '/', $this->dataDir) . '/tcp';
        file_put_contents($table, $head . sprintf($row, $port, $state));

        return $table;
    }

    /** The folder systemd makes from the unit's RuntimeDirectory=. */
    private function publicDir(): string
    {
        $public = str_replace('\\', '/', $this->dataDir) . '/public';
        mkdir($public);

        return $public;
    }

    /**
     * A file bash reads at its start, with a `systemd-notify` that records what it was told and
     * where. Its `--help` names `--no-block`, as the one of systemd 246 and newer does, which waits
     * until systemd has read the line. With $waits false it is systemd 239's, which does not wait.
     */
    private function systemdNotify(bool $waits = true): string
    {
        $file = $this->dataDir . '/systemd-notify.sh';
        $help = $waits ? '  --no-block        Do not wait until operation finished' : '  --booted          Check if the system was booted up with systemd';
        file_put_contents($file, "systemd-notify() { if [ \"\$1\" = --help ]; then echo '{$help}'; return 0; fi; echo \"\$* on \$NOTIFY_SOCKET\" >> \"\$TABULARR_DATA_DIR/statuses\"; }
");

        return $file;
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function runApp(array $env): array
    {
        $process = new Process(
            [
                $this->bash,
                self::repoRoot() . '/deploy/run-app.sh',
                $this->frankenphp,
                'run',
                '--config',
                $this->caddyfile,
            ],
            null,
            // Not this host's own tables, which may list a listener on the port.
            ['TABULARR_DATA_DIR' => $this->dataDir] + $env + ['APP_LIFECYCLE_TCP_TABLES' => $this->dataDir . '/no-tcp-table'],
        );
        $process->setTimeout(self::WAIT_SECONDS);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * run-app.sh on a fake macOS, started by `exec "$BASH"` so the pid the fake `launchctl`
     * reports is the supervisor's own. Git for Windows' launcher would start a new pid, and
     * exported functions reach the child bash ahead of PATH. `$asChild` starts it as a child
     * instead, so the reported pid is its parent's, as under the Mac app's launcher. On a real
     * Mac that child is started through `env`, because Apple's bash 3.2 sets XPC_SERVICE_NAME to
     * 0 for every program it starts, even one named after an assignment of its own, while the
     * real launcher's posix_spawn hands the agent's name on unchanged.
     *
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function runAppUnderLaunchd(array $env, bool $asChild = false): array
    {
        $process = $this->launchdProcess($env, $asChild);
        $process->setTimeout(self::WAIT_SECONDS);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * The process runAppUnderLaunchd runs, for a test that acts on it while it runs.
     *
     * @param array<string, string> $env
     */
    private function launchdProcess(array $env, bool $asChild): Process
    {
        $child = PHP_OS_FAMILY === 'Darwin'
            ? '/usr/bin/env XPC_SERVICE_NAME="${XPC_SERVICE_NAME:-0}" "$BASH" "$@"; exit $?'
            : '"$BASH" "$@"; exit $?';

        return new Process(
            [
                $this->bash,
                '-c',
                'echo $$ > "$TABULARR_DATA_DIR/supervisor.pid"; uname() { echo Darwin; }; '
                . 'launchctl() { "$BASH" "$FAKE_LAUNCHCTL" "$@"; }; ' . self::FAKE_CODESIGN . self::FAKE_PS
                . 'lsof() { echo "$*" >> "$TABULARR_DATA_DIR/lsof"; return "${FAKE_LSOF_EXIT:-1}"; }; '
                . 'export -f uname launchctl codesign ps lsof; ' . ($asChild ? $child : 'exec "$BASH" "$@"'),
                $this->bash,
                self::repoRoot() . '/deploy/run-app.sh',
                $this->frankenphp,
                'run',
                '--config',
                $this->caddyfile,
            ],
            null,
            // Not this host's own tables, which may list a listener on the port.
            ['TABULARR_DATA_DIR' => $this->dataDir, 'FAKE_LAUNCHCTL' => $this->launchctl] + $env + ['APP_LIFECYCLE_TCP_TABLES' => $this->dataDir . '/no-tcp-table'],
        );
    }

    private function launchctlCalls(): string
    {
        $path = $this->dataDir . '/launchctl';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * The stand-in runner's pid once the fake has written it in full, else an empty string.
     */
    private function runnerPid(): string
    {
        $path = $this->dataDir . '/group-pids';
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        return str_ends_with($contents, "\n") ? trim($contents) : '';
    }

    private function recorded(string $record): int
    {
        $path = $this->dataDir . '/' . $record;

        return is_file($path) ? count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : 0;
    }

    /** A path as the window and tabularr-agent.sh write it into a plist. */
    private static function xmlText(string $path): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $path);
    }

    private static function repoRoot(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 3));
    }

    private static function ownWebRoot(): string
    {
        return self::repoRoot() . '/web';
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
        $git->run();
        if (!$git->isSuccessful()) {
            return null;
        }
        // <git>/mingw64/libexec/git-core, three levels below the install.
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
