<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Config\AppDataRoot;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * What keeps the data root of a container, and what to do when nothing does.
 *
 * `deploy/docker/entrypoint.sh` reads the mount table at every start and exports {@see self::ENV},
 * replacing any value a Compose file set. Only that script sets it, so the server and everything
 * it starts read null outside a container alone, and a command of `docker exec` reads null too.
 * The script's last lines say the same to the log, with the same lines and commands. docs/PACKAGING.md "Where a container keeps its data" holds the shapes.
 */
enum ContainerData: string
{
    /** A folder or a named volume, which outlives the container. */
    case Kept = 'kept';

    /** A volume nobody named, which the image's own declaration makes. */
    case Anonymous = 'anonymous';

    /** The container's own layer. */
    case Unmounted = 'unmounted';

    /** Memory, as a tmpfs mount gives. */
    case Memory = 'memory';

    /** A start that could not read the mount table. */
    case Unknown = 'unknown';

    /** Exported by `deploy/docker/entrypoint.sh`. */
    public const string ENV = 'APP_CONTAINER_DATA';

    /** The folder beside compose.yaml that Docker Engine's guide mounts. */
    public const string FOLDER = './data';

    /** The volume of a quadlet and of Docker Desktop, whose folders on the host are slow. */
    public const string VOLUME = 'tabularr-data';

    /** What keeps this container's data root, or null outside a container. */
    public static function current(): ?self
    {
        $value = getenv(self::ENV);

        return $value === false ? null : self::tryFrom($value);
    }

    /** Whether the data root goes when the container does. */
    public function isLost(): bool
    {
        return match ($this) {
            self::Anonymous, self::Unmounted, self::Memory => true,
            self::Kept, self::Unknown => false,
        };
    }

    /** What is wrong, in one or two sentences. */
    public function problem(): string
    {
        $root = AppDataRoot::resolve();
        if ($this === self::Memory) {
            return "{$root} is kept in memory (tmpfs), so Tabularr's settings, its databases, and everything else it keeps there are lost when this container stops.";
        }

        // The image declares the data root a volume, so the engine makes one with no name for a
        // container that mounts nothing there, and only the container it was made for uses it.
        $problem = $this === self::Anonymous
            ? "{$root} is on a volume without a name, which " . self::engineName() . " made because this container was started with no volume for {$root}."
                . " A new container does not get this volume back, so Tabularr's settings, its databases, and everything else it keeps there are lost when this container is removed or replaced, as an update replaces it."
            : "No folder or volume is mounted at {$root}, so Tabularr's settings, its databases, and everything else it keeps there are lost when this container is removed.";

        // A container that `podman run` started outlives a stop, and only a quadlet's is removed. A
        // quadlet saved without TABULARR_QUADLET reads as `podman run`, so such a container is told
        // what a quadlet does too.
        if (!self::isPodman()) {
            return $problem;
        }

        return $problem . (StartedContainer::current() === null
            ? ' A quadlet removes it each time it stops, so a restart or a reboot loses them too.'
            : ' If a tabularr.container file starts it, it removes the container each time it stops, so a restart or a reboot loses them too.');
    }

    /** The name of the engine that runs this container, as a sentence names it. */
    private static function engineName(): string
    {
        return self::isPodman() ? 'Podman' : 'Docker';
    }

    /** The line that mounts $source at the data root, as a Compose file or a quadlet spells it. */
    public static function mountLine(string $source): string
    {
        return (self::isPodman() ? 'Volume=' : '- ') . $source . ':' . AppDataRoot::resolve();
    }

    /** The mount line for an install that holds nothing yet. */
    public static function freshLine(): string
    {
        return self::mountLine(self::isPodman() || self::isDockerDesktop() ? self::VOLUME : self::FOLDER);
    }

    /** How the line is put in place, such as "add this line under volumes in compose.yaml". */
    public function freshStep(): string
    {
        return ($this === self::Memory ? 'replace what mounts ' . AppDataRoot::resolve() . ' with this line ' : 'add this line ') . self::lineGoes();
    }

    /**
     * What an install that holds nothing yet does before it is set up, as the entrypoint's log says
     * it, each step a sentence and the lines or commands it names. A container from a plain run has
     * no file to add a line to, so it is removed with its volume without a name and started again
     * with a volume. A Podman one may come from a tabularr.container file saved without
     * {@see StartedContainer::QUADLET_LINE}, because Podman shows a container nothing of the file,
     * so it is also told the two lines such a file takes.
     *
     * @return non-empty-list<array{text: string, code: list<string>}>
     */
    public function freshSteps(): array
    {
        $started = StartedContainer::current();
        if ($started !== null && !$started->isFromDockerDesktop()) {
            $engine = $started->engine();
            $steps = [[
                'text' => "Before you set anything up, remove this container and its volume without a name with this command, and start Tabularr again with the {$engine} run command you started it with, with -v " . self::VOLUME . ':' . AppDataRoot::resolve() . ' added to it:',
                'code' => ["{$engine} rm -f -v {$started->id}"],
            ]];
            if ($engine === 'podman') {
                $steps[] = [
                    'text' => 'If a tabularr.container file starts this container, add these two lines under [Container] in that file instead, and then run the two commands after them:',
                    'code' => [self::freshLine(), StartedContainer::QUADLET_LINE, ...self::applyCommands()],
                ];
            }

            return $steps;
        }

        return [
            ['text' => 'Before you set anything up, ' . $this->freshStep() . ':', 'code' => [self::freshLine()]],
            ['text' => 'Then run:', 'code' => self::applyCommands()],
        ];
    }

    /** Where the line goes, in words. */
    public static function lineGoes(): string
    {
        if (self::isPodman()) {
            return 'under [Container] in tabularr.container';
        }

        return 'under volumes in compose.yaml'
            . (self::isDockerDesktop() ? ', with ' . self::VOLUME . ': under a volumes line of its own at the end' : '');
    }

    /**
     * The commands that take up an edited Compose file or quadlet.
     *
     * @return non-empty-list<string>
     */
    public static function applyCommands(): array
    {
        return self::isPodman()
            ? ['systemctl --user daemon-reload', 'systemctl --user restart tabularr']
            : ['docker compose up -d'];
    }

    /** How an install that holds data keeps it, in words. The commands are {@see self::moveCommands()}. */
    public function remedy(): string
    {
        $root = AppDataRoot::resolve();
        $started = StartedContainer::current();
        if ($this === self::Anonymous && $started !== null && !$started->isFromDockerDesktop()) {
            $engine = $started->engine();
            $removal = $started->volumeRemoval();
            // Podman shows a container nothing of the quadlet that started it, so a quadlet saved
            // without TABULARR_QUADLET reads as `podman run`. The three commands work for both, and
            // the file's two lines follow the run command.
            $podman = $engine === 'podman';
            $startedHow = $podman
                ? 'This container was started with podman run, or from a tabularr.container file without the line ' . StartedContainer::QUADLET_LINE . ','
                    . ' which tells Tabularr that the file starts it, because Podman shows a container nothing of the file. Move the data into a volume with a name before you change anything else.'
                : "This container was started with {$engine} run rather than from {$started->startedInsteadOf()}, so move the data into a volume with a name before you change anything else.";
            $quadlet = $podman
                ? ' If a tabularr.container file starts it, add the lines ' . self::mountLine(self::VOLUME) . ' and ' . StartedContainer::QUADLET_LINE . ' under [Container] in that file instead,'
                    . ' then run ' . implode(' and ', self::applyCommands()) . '.'
                : '';

            return $startedHow
                . ' The three commands below pause this container, copy everything it keeps into a new volume named ' . self::VOLUME . ', and remove the container.'
                . ' It is paused rather than stopped, because a container started with --rm removes its volume when it stops.'
                . " Then start Tabularr again with the {$engine} run command you started this container with, with -v " . self::VOLUME . ":{$root} added to it."
                . $quadlet
                . ' The new container opens with the same libraries, settings, task history, and sign-in.'
                . ($removal === null ? '' : ' Once it does, the last command deletes the volume without a name that this container used, if ' . self::engineName() . ' kept it.');
        }
        if ($this === self::Anonymous && $started !== null) {
            return "This container was started without compose.yaml, as Docker Desktop's Run button starts one, so move the data into a volume with a name before you change anything else."
                . " Open a terminal with the >_ button at the bottom right of Docker Desktop's window, choose Enable if Docker Desktop asks, and run the two commands below,"
                . ' which stop this container and copy everything it keeps into a new volume named ' . self::VOLUME . '.'
                . " Then start a new container from the Run button on Docker Desktop's Images page, and under Optional settings type " . self::VOLUME
                . " in the Host path field, {$root} in the Container path field, and a port such as 7676 in the Host port field."
                . ' The new container opens with the same libraries, settings, task history, and sign-in.'
                . " Once it does, delete this container on the Containers page, where its Container ID is {$started->id},"
                . ' and Docker Desktop deletes the volume without a name with it.';
        }
        if ($this === self::Memory) {
            return 'This container keeps the data only while it runs, so make a backup under ' . NameMark::of(SettingsPath::Backups->value) . ' first, so that the copy holds one,'
                . ' and copy the data out with the commands below before anything stops the container. They put the line "' . self::movedLine() . '" in place of what mounts '
                . $root . ' ' . self::lineGoes() . (self::isDockerDesktop() ? ', copy the data into the new volume,' : '') . ' and start the container again.'
                . ' The copy is taken while Tabularr runs, so if the new container reports a damaged database, restore that backup under ' . NameMark::of(SettingsPath::Backups->value) . '.';
        }

        return 'Copy the data out before you change anything else, then add the line "' . self::movedLine() . '" '
            . self::lineGoes() . (self::isDockerDesktop() ? ', copy the data into the new volume,' : '') . ' and start the container again.';
    }

    /**
     * The commands that move the data out, with the edit between them as a comment.
     *
     * A quadlet's container is paused rather than stopped, because a stop removes it and its data.
     * A paused copy is the one a power cut leaves, which SQLite opens. Memory goes with the
     * container, so its data is copied into the container's own disk while Tabularr runs and
     * taken out from there, because `docker cp` and `podman cp` do not read a tmpfs.
     *
     * @return list<string>
     */
    public function moveCommands(): array
    {
        $root = AppDataRoot::resolve();
        $started = StartedContainer::current();
        if ($this === self::Anonymous && $started !== null) {
            $removal = $started->volumeRemoval();
            $restart = '# Start Tabularr again with the ' . $started->engine() . ' run command you started this container with, with -v ' . self::VOLUME . ":{$root} added to it";

            return [
                ...$started->moveCommands($root, self::VOLUME),
                ...($started->isFromDockerDesktop() ? [] : ($removal === null ? [$restart] : [$restart . ', and once it opens:', $removal])),
            ];
        }

        $memory = $this === self::Memory;
        $edit = $memory
            ? '# Replace what mounts ' . $root . ' with "' . self::movedLine() . '" ' . self::lineGoes()
            : '# Add "' . self::movedLine() . '" ' . self::lineGoes();
        $staged = '/tmp/' . self::VOLUME;
        if (self::isPodman()) {
            $copyOut = $memory
                ? ["podman exec tabularr cp -a {$root}/. {$staged}", "podman cp tabularr:{$staged}/. ~/" . self::VOLUME]
                : ['podman pause tabularr', "podman cp tabularr:{$root}/. ~/" . self::VOLUME];

            return ['mkdir -p ~/' . self::VOLUME, ...$copyOut, $edit, ...self::applyCommands()];
        }

        // Docker Desktop's volume is filled through the new container, which is made but not started.
        $copyIn = self::isDockerDesktop()
            ? ['docker compose up --no-start', 'docker cp ' . self::FOLDER . "/. tabularr:{$root}"]
            : [];
        $copyOut = $memory
            ? ["docker exec tabularr cp -a {$root}/. {$staged}", "docker cp tabularr:{$staged}/. " . self::FOLDER]
            : ['docker compose stop', "docker cp tabularr:{$root}/. " . self::FOLDER];

        return [...$copyOut, $edit, ...$copyIn, ...self::applyCommands()];
    }

    /** The mount line for where the data is copied to. */
    private static function movedLine(): string
    {
        return self::isPodman() ? self::mountLine('%h/' . self::VOLUME) : self::freshLine();
    }

    private static function isDockerDesktop(): bool
    {
        return ContainerRuntime::current() === ContainerRuntime::DockerDesktop;
    }

    private static function isPodman(): bool
    {
        return ContainerRuntime::current()?->isPodman() ?? false;
    }
}
