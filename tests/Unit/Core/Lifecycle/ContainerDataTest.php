<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Config\AppDataRoot;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Lifecycle\StartedContainer;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins what `deploy/docker/entrypoint.sh` exports, and that the app gives the same lines and commands. */
final class ContainerDataTest extends TestCase
{
    /** The name a volume without a name has, as Docker and Podman give it. */
    private const string VOLUME = '0d3b5c4f8a1e2d7c9b6a5f4e3d2c1b0a9f8e7d6c5b4a3f2e1d0c9b8a7f6e5d4c';

    protected function tearDown(): void
    {
        putenv(ContainerData::ENV);
        putenv(ContainerRuntime::ENV);
        putenv(StartedContainer::ID_ENV);
        putenv(StartedContainer::VOLUME_ENV);
    }

    public function testNothingExportedIsNoContainer(): void
    {
        putenv(ContainerData::ENV);

        self::assertNull(ContainerData::current());
    }

    public function testAnUnknownValueIsNoAnswer(): void
    {
        putenv(ContainerData::ENV . '=something-later');

        self::assertNull(ContainerData::current());
    }

    /** @return iterable<string, array{ContainerData, bool}> */
    public static function kinds(): iterable
    {
        yield 'a mount' => [ContainerData::Kept, false];
        yield 'a volume nobody named' => [ContainerData::Anonymous, true];
        yield "the container's own layer" => [ContainerData::Unmounted, true];
        yield 'memory' => [ContainerData::Memory, true];
        yield 'a table it could not read' => [ContainerData::Unknown, false];
    }

    #[DataProvider('kinds')]
    public function testTheEntrypointExportsEveryKind(ContainerData $kind, bool $isLost): void
    {
        putenv(ContainerData::ENV . '=' . $kind->value);

        self::assertSame($kind, ContainerData::current());
        self::assertSame($isLost, $kind->isLost());
        self::assertMatchesRegularExpression(
            $kind === ContainerData::Kept ? '/' . ContainerData::ENV . '=kept\b/' : '/\bdata_kind=' . $kind->value . '\b/',
            self::entrypoint(),
        );
    }

    /**
     * A volume nobody named holds the data until the container goes, so it is named for what it is,
     * with the engine that made it, rather than as nothing mounted.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function engines(): iterable
    {
        yield 'Docker Engine' => ['', 'Docker'];
        yield 'Docker Desktop' => ['=docker-desktop', 'Docker'];
        yield 'Podman' => ['=podman', 'Podman'];
    }

    #[DataProvider('engines')]
    public function testAVolumeWithoutANameIsNamedForWhatItIs(string $runtime, string $engine): void
    {
        putenv(ContainerRuntime::ENV . $runtime);
        $root = AppDataRoot::resolve();

        $problem = ContainerData::Anonymous->problem();

        self::assertStringStartsWith("{$root} is on a volume without a name, which {$engine} made because this container was started with no volume for {$root}.", $problem);
        self::assertStringContainsString('A new container does not get this volume back', $problem);
        self::assertStringNotContainsString('No folder or volume is mounted', $problem);
        self::assertStringStartsWith("No folder or volume is mounted at {$root}", ContainerData::Unmounted->problem());
    }

    /** The log and the app give a user the same commands. */
    public function testTheEntrypointPrintsTheSameCommands(): void
    {
        foreach (['' => 'Docker', '=docker-desktop' => 'Docker', '=podman' => 'Podman', '=podman-slirp4netns' => 'Podman'] as $runtime => $engine) {
            $entrypoint = str_replace(['$TABULARR_DATA_DIR', '$engine_name'], [AppDataRoot::resolve(), $engine], self::entrypoint());
            putenv(ContainerRuntime::ENV . $runtime);
            foreach ([ContainerData::Anonymous->moveCommands(), ContainerData::applyCommands()] as $commands) {
                foreach ($commands as $command) {
                    if (!str_starts_with($command, '#')) {
                        self::assertStringContainsString($command, $entrypoint);
                    }
                }
            }
            self::assertStringContainsString('fresh_line="' . ContainerData::freshLine() . '"', $entrypoint);
            self::assertStringContainsString('line_goes="' . ContainerData::lineGoes() . '"', $entrypoint);
            $moved = array_values(array_filter(ContainerData::Anonymous->moveCommands(), static fn(string $command): bool => str_starts_with($command, '#')));
            self::assertCount(1, $moved);
            self::assertMatchesRegularExpression('/^# Add "(.+)" under /', $moved[0]);
            $line = (string) preg_replace('/^# Add "(.+?)" under .*$/', '$1', $moved[0]);
            self::assertTrue(
                str_contains($entrypoint, 'moved_line="' . $line . '"') || $line === ContainerData::freshLine(),
                'The entrypoint gives another line than ' . $line,
            );
            foreach ([ContainerData::Anonymous, ContainerData::Unmounted, ContainerData::Memory] as $kind) {
                // The log's sentence starts in lower case after its WARNING.
                self::assertStringContainsStringIgnoringCase(strstr($kind->problem(), ' A quadlet', true) ?: $kind->problem(), $entrypoint);
            }
            self::assertStringContainsString('add this line ' . ContainerData::lineGoes(), ContainerData::Anonymous->freshStep());
            self::assertStringStartsWith('replace what mounts', ContainerData::Memory->freshStep());
        }
    }

    /**
     * An install that holds nothing yet gets the steps the log gives it: a container from a plain
     * run is removed with its volume and started again with a volume, a Podman one may come from a
     * tabularr.container file without the quadlet's line and gets both lines for it, and any other
     * container adds the line to its file.
     */
    public function testAnInstallThatHoldsNothingGetsTheStepsTheLogGives(): void
    {
        $root = AppDataRoot::resolve();
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . '=podman');
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');
        $entrypoint = str_replace(['$TABULARR_DATA_DIR', '$engine', '$APP_CONTAINER_ID'], [$root, 'podman', '6349f15d0ae8'], self::entrypoint());

        $steps = ContainerData::Anonymous->freshSteps();

        self::assertSame([
            ['text' => "Before you set anything up, remove this container and its volume without a name with this command, and start Tabularr again with the podman run command you started it with, with -v tabularr-data:{$root} added to it:", 'code' => ['podman rm -f -v 6349f15d0ae8']],
            ['text' => 'If a tabularr.container file starts this container, add these two lines under [Container] in that file instead, and then run the two commands after them:', 'code' => ["Volume=tabularr-data:{$root}", StartedContainer::QUADLET_LINE, 'systemctl --user daemon-reload', 'systemctl --user restart tabularr']],
        ], $steps);
        foreach ($steps as $step) {
            self::assertStringContainsString($step['text'], $entrypoint);
        }

        putenv(ContainerRuntime::ENV);
        self::assertSame('docker rm -f -v 6349f15d0ae8', ContainerData::Anonymous->freshSteps()[0]['code'][0]);
        self::assertCount(1, ContainerData::Anonymous->freshSteps(), 'Docker has no file that starts a container without saying so.');

        putenv(StartedContainer::ID_ENV);
        self::assertSame([
            ['text' => 'Before you set anything up, add this line under volumes in compose.yaml:', 'code' => ["- ./data:{$root}"]],
            ['text' => 'Then run:', 'code' => ['docker compose up -d']],
        ], ContainerData::Anonymous->freshSteps());
        self::assertStringStartsWith('Before you set anything up, replace what mounts', ContainerData::Memory->freshSteps()[0]['text']);
    }

    /** A folder on the host is slow under Docker Desktop, so its data moves into a volume. */
    public function testDockerDesktopMovesIntoAVolume(): void
    {
        putenv(ContainerRuntime::ENV . '=docker-desktop');

        self::assertStringStartsWith('- tabularr-data:', ContainerData::freshLine());
        self::assertContains('docker compose up --no-start', ContainerData::Anonymous->moveCommands());
    }

    public function testDockerStopsBeforeItCopiesAndPodmanPauses(): void
    {
        putenv(ContainerRuntime::ENV);
        $docker = ContainerData::Anonymous->moveCommands();
        self::assertSame('docker compose stop', $docker[0]);
        self::assertSame('docker compose up -d', $docker[count($docker) - 1]);
        self::assertStringNotContainsString('quadlet', ContainerData::Anonymous->problem());

        putenv(ContainerRuntime::ENV . '=podman');
        $podman = ContainerData::Unmounted->moveCommands();
        self::assertContains('podman pause tabularr', $podman);
        self::assertStringContainsString('A quadlet removes it each time it stops', ContainerData::Unmounted->problem());
        self::assertStringStartsWith('Volume=tabularr-data:', ContainerData::freshLine());
    }

    /**
     * Memory goes with the container, so the data is copied into the container's own disk while
     * Tabularr runs and out from there, after a backup that the copy then holds. Nothing asks to
     * download a backup, which Tabularr cannot do.
     */
    public function testMemoryIsCopiedWhileTabularrRuns(): void
    {
        $root = AppDataRoot::resolve();
        putenv(ContainerRuntime::ENV);
        self::assertSame([
            "docker exec tabularr cp -a {$root}/. /tmp/tabularr-data",
            'docker cp tabularr:/tmp/tabularr-data/. ./data',
            "# Replace what mounts {$root} with \"- ./data:{$root}\" under volumes in compose.yaml",
            'docker compose up -d',
        ], ContainerData::Memory->moveCommands());
        $remedy = ContainerData::Memory->remedy();
        self::assertStringContainsString('make a backup under ' . NameMark::of(SettingsPath::Backups->value) . ' first', $remedy);
        self::assertStringContainsString('restore that backup under ' . NameMark::of(SettingsPath::Backups->value), $remedy);
        self::assertStringNotContainsString('download', $remedy);
        self::assertStringContainsString('lost when this container stops', ContainerData::Memory->problem());

        putenv(ContainerRuntime::ENV . '=docker-desktop');
        $desktop = ContainerData::Memory->moveCommands();
        self::assertSame("docker exec tabularr cp -a {$root}/. /tmp/tabularr-data", $desktop[0]);
        self::assertContains('docker compose up --no-start', $desktop);
        self::assertNotContains('docker compose stop', $desktop);

        putenv(ContainerRuntime::ENV . '=podman');
        self::assertSame([
            'mkdir -p ~/tabularr-data',
            "podman exec tabularr cp -a {$root}/. /tmp/tabularr-data",
            'podman cp tabularr:/tmp/tabularr-data/. ~/tabularr-data',
        ], array_slice(ContainerData::Memory->moveCommands(), 0, 3));
        self::assertNotContains('podman pause tabularr', ContainerData::Memory->moveCommands());
    }

    /**
     * A container from Docker Desktop's Run button is named by its ID and moved into a volume with a
     * name, because it has no compose.yaml and a name Docker made up.
     */
    public function testARunButtonContainerIsMovedByItsId(): void
    {
        $root = AppDataRoot::resolve();
        $this->startedFromTheRunButton();

        self::assertSame([
            'docker stop 6349f15d0ae8',
            'docker run --rm --volumes-from 6349f15d0ae8 -v tabularr-data:/copy --entrypoint cp $(docker inspect --format "{{.Config.Image}}" 6349f15d0ae8) -a ' . $root . '/. /copy',
        ], ContainerData::Anonymous->moveCommands());
        $remedy = ContainerData::Anonymous->remedy();
        self::assertStringContainsString("started without compose.yaml, as Docker Desktop's Run button starts one", $remedy);
        self::assertStringContainsString("type tabularr-data in the Host path field, {$root} in the Container path field", $remedy);
        self::assertStringContainsString('where its Container ID is 6349f15d0ae8, and Docker Desktop deletes the volume without a name with it.', $remedy);
        self::assertStringNotContainsString('Volumes page', $remedy);
        self::assertStringNotContainsString('under volumes in compose.yaml', $remedy);
        // The container's own layer and memory have no volume to copy, so they keep their own steps.
        self::assertContains('docker compose stop', ContainerData::Unmounted->moveCommands());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function plainRuns(): iterable
    {
        yield 'docker run on Docker Engine' => ['', 'docker', 'compose.yaml'];
        yield 'podman run' => ['=podman', 'podman', 'a quadlet'];
        yield 'podman run on slirp4netns' => ['=podman-slirp4netns', 'podman', 'a quadlet'];
    }

    /**
     * A container that a plain `docker run` or `podman run` started is named by its ID in its engine's
     * own words. It is paused rather than stopped, because one started with --rm removes its volume when
     * it stops, removed after the copy, and started again with the run command and the volume, and the
     * volume without a name is deleted once the new container opens.
     */
    #[DataProvider('plainRuns')]
    public function testAPlainRunIsMovedByItsIdInItsEnginesWords(string $runtime, string $engine, string $instead): void
    {
        $root = AppDataRoot::resolve();
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . $runtime);
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');
        putenv(StartedContainer::VOLUME_ENV . '=' . self::VOLUME);

        self::assertSame([
            "{$engine} pause 6349f15d0ae8",
            "{$engine} run --rm --volumes-from 6349f15d0ae8 -v tabularr-data:/copy --entrypoint cp \$({$engine} inspect --format \"{{.Config.Image}}\" 6349f15d0ae8) -a {$root}/. /copy",
            "{$engine} rm -f 6349f15d0ae8",
            "# Start Tabularr again with the {$engine} run command you started this container with, with -v tabularr-data:{$root} added to it, and once it opens:",
            "{$engine} volume rm " . self::VOLUME,
        ], ContainerData::Anonymous->moveCommands());
        $remedy = ContainerData::Anonymous->remedy();
        self::assertStringContainsString('It is paused rather than stopped, because a container started with --rm removes its volume when it stops.', $remedy);
        self::assertStringContainsString("with -v tabularr-data:{$root} added to it.", $remedy);
        self::assertStringNotContainsString('Docker Desktop', $remedy);
        self::assertStringNotContainsString('compose.yaml:', $remedy);
        self::assertStringNotContainsString('A quadlet removes it', ContainerData::Anonymous->problem());
        if ($engine === 'docker') {
            self::assertStringStartsWith("This container was started with {$engine} run rather than from {$instead}, so move the data into a volume with a name", $remedy);
            self::assertStringNotContainsString('tabularr.container', $remedy . ContainerData::Anonymous->problem());
        }
    }

    /**
     * Podman shows a container nothing of the quadlet that started it, so a container from a
     * tabularr.container saved before the file had `Environment=TABULARR_QUADLET=1` reads as one
     * that `podman run` started. Its steps therefore give both: the commands that move the data,
     * which work for either, then the podman run command or the two lines of the quadlet, and the
     * problem says that a quadlet's restart loses the data.
     */
    public function testAPodmanContainerWithoutTheQuadletsLineGetsTheStepsOfBoth(): void
    {
        $root = AppDataRoot::resolve();
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . '=podman');
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');
        putenv(StartedContainer::VOLUME_ENV . '=' . self::VOLUME);

        $remedy = ContainerData::Anonymous->remedy();

        self::assertStringStartsWith(
            'This container was started with podman run, or from a tabularr.container file without the line Environment=TABULARR_QUADLET=1,'
            . ' which tells Tabularr that the file starts it, because Podman shows a container nothing of the file. Move the data into a volume with a name',
            $remedy,
        );
        self::assertStringContainsString("Then start Tabularr again with the podman run command you started this container with, with -v tabularr-data:{$root} added to it.", $remedy);
        self::assertStringContainsString(
            "If a tabularr.container file starts it, add the lines Volume=tabularr-data:{$root} and Environment=TABULARR_QUADLET=1 under [Container] in that file instead,"
            . ' then run systemctl --user daemon-reload and systemctl --user restart tabularr.',
            $remedy,
        );
        self::assertStringEndsWith(
            'If a tabularr.container file starts it, it removes the container each time it stops, so a restart or a reboot loses them too.',
            ContainerData::Anonymous->problem(),
        );
        self::assertContains('podman pause 6349f15d0ae8', ContainerData::Anonymous->moveCommands());
    }

    /** Without the volume's name the steps end with the start, and delete nothing. */
    public function testAPlainRunWithoutTheVolumesNameDeletesNothing(): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');

        $commands = ContainerData::Anonymous->moveCommands();

        self::assertStringStartsWith('# Start Tabularr again', $commands[count($commands) - 1]);
        self::assertStringNotContainsString('volume rm', implode("\n", $commands));
    }

    /** @return iterable<string, array{string, string}> */
    public static function notAStartedContainer(): iterable
    {
        yield 'an ID one digit short' => ['=docker-desktop', '6349f15d0ae'];
        yield 'a host name of its own' => ['=docker-desktop', 'tabularr'];
    }

    /** A value that does not have the shape of an ID keeps the steps for compose.yaml. */
    #[DataProvider('notAStartedContainer')]
    public function testAnythingElseKeepsTheComposeSteps(string $runtime, string $id): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . $runtime);
        putenv(StartedContainer::ID_ENV . '=' . $id);

        self::assertNull(StartedContainer::current());
        self::assertNotContains('docker stop ' . $id, ContainerData::Anonymous->moveCommands());
    }

    /** Outside a container nothing was started without compose.yaml, whatever the environment says. */
    public function testOutsideAContainerNothingIsAStartedContainer(): void
    {
        putenv(ContainerData::ENV);
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');

        self::assertNull(StartedContainer::current());
    }

    /** The log and Settings → Status give the same commands for a plain run, with the same ID, volume, and data root. */
    #[DataProvider('plainRuns')]
    public function testTheEntrypointBuildsTheSamePlainRunCommands(string $runtime, string $engine, string $instead): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . $runtime);
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');
        putenv(StartedContainer::VOLUME_ENV . '=' . self::VOLUME);
        $entrypoint = str_replace(
            ['$APP_CONTAINER_ID', '$APP_CONTAINER_VOLUME', '$TABULARR_DATA_DIR', '$engine', '\\$(', '\\"'],
            ['6349f15d0ae8', self::VOLUME, AppDataRoot::resolve(), $engine, '$(', '"'],
            self::entrypoint(),
        );

        foreach (ContainerData::Anonymous->moveCommands() as $command) {
            if (!str_starts_with($command, '#')) {
                self::assertStringContainsString($command, $entrypoint);
            }
        }
    }

    /** The log and Settings → Status give the same two commands, with the same ID and data root. */
    public function testTheEntrypointBuildsTheSameRunButtonCommands(): void
    {
        $this->startedFromTheRunButton();
        $entrypoint = str_replace(
            ['$APP_CONTAINER_ID', '$TABULARR_DATA_DIR', '\\$(docker inspect --format \\"{{.Config.Image}}\\"'],
            ['6349f15d0ae8', AppDataRoot::resolve(), '$(docker inspect --format "{{.Config.Image}}"'],
            self::entrypoint(),
        );

        foreach (ContainerData::Anonymous->moveCommands() as $command) {
            self::assertStringContainsString($command, $entrypoint);
        }
    }

    private function startedFromTheRunButton(): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . '=docker-desktop');
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');
    }

    private static function entrypoint(): string
    {
        $entrypoint = file_get_contents(dirname(__DIR__, 4) . '/deploy/docker/entrypoint.sh');
        self::assertIsString($entrypoint);

        return $entrypoint;
    }
}
