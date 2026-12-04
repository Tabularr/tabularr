<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * A container started without compose.yaml or a quadlet on a volume nobody named, by its ID.
 *
 * `deploy/docker/entrypoint.sh` exports {@see self::ID_ENV} for a container whose data root is on a
 * volume without a name and that was started from Docker Desktop's Run button, with a plain
 * `docker run`, or with a plain `podman run`. Under Docker such a container sits on Docker's default
 * network, because compose.yaml gives a container a network of its own, and under Podman it lacks the
 * `TABULARR_QUADLET` the shipped quadlet sets. Such a container has no file to add a line to and often
 * a name its engine made up, so {@see ContainerData} gives it steps that name it by its ID, which
 * Docker Desktop's Containers page shows as its Container ID. The script also exports the volume's
 * own name in {@see self::VOLUME_ENV}, so the steps of a plain run can delete it once the data has
 * moved. Docker Desktop's steps need no name for the volume, because deleting the container on its
 * Containers page deletes its volume without a name too. The script clears both on every start, and
 * a value that does not have the shape of an ID or a volume's name is no answer.
 */
final readonly class StartedContainer
{
    /** Exported by `deploy/docker/entrypoint.sh`: the container's 12-digit ID, which its engine gives it as its host name. */
    public const string ID_ENV = 'APP_CONTAINER_ID';

    /** Exported by `deploy/docker/entrypoint.sh`: the 64-digit name of the volume without a name that holds the data root. */
    public const string VOLUME_ENV = 'APP_CONTAINER_VOLUME';

    /**
     * The line of the shipped `tabularr.container` that tells Tabularr a quadlet starts it, because
     * Podman shows a container nothing of its quadlet. A file saved before the line was added lacks it.
     */
    public const string QUADLET_LINE = 'Environment=TABULARR_QUADLET=1';

    private function __construct(
        public string $id,
        public ?string $volume,
        private ?ContainerRuntime $runtime,
    ) {}

    /** The container this process runs in when the entrypoint found it started without compose.yaml or a quadlet, or null. */
    public static function current(): ?self
    {
        $id = getenv(self::ID_ENV);
        if (ContainerData::current() === null || !is_string($id) || preg_match('/^[0-9a-f]{12}$/D', $id) !== 1) {
            return null;
        }
        $volume = getenv(self::VOLUME_ENV);

        return new self($id, is_string($volume) && preg_match('/^[0-9a-f]{64}$/D', $volume) === 1 ? $volume : null, ContainerRuntime::current());
    }

    /** Whether Docker Desktop's Run button started it, whose steps use Docker Desktop's own pages. */
    public function isFromDockerDesktop(): bool
    {
        return $this->runtime === ContainerRuntime::DockerDesktop;
    }

    /** The command of its engine, `docker` or `podman`. */
    public function engine(): string
    {
        return ($this->runtime?->isPodman() ?? false) ? 'podman' : 'docker';
    }

    /** What started it in place of a file, as a sentence names it, such as "a quadlet". */
    public function startedInsteadOf(): string
    {
        return ($this->runtime?->isPodman() ?? false) ? 'a quadlet' : 'compose.yaml';
    }

    /**
     * The commands that copy this container's data root into the volume named $volume.
     *
     * The copy runs in a container of the same image, which `inspect` names, with the old container's
     * volumes mounted, so it needs no image from anywhere else, and `cp -a` keeps every file's owner
     * and mode. Docker Desktop's container stops first, so the databases are whole, because its Run
     * button never starts one that removes itself. A plain run may have been started with `--rm`, which
     * removes the volume without a name when the container stops, so that container is paused for the
     * copy instead, which leaves the databases as a power cut does and SQLite opens them so, and it is
     * removed after the copy, which keeps the volume unless `--rm` takes it.
     *
     * @return list<string>
     */
    public function moveCommands(string $root, string $volume): array
    {
        if ($this->isFromDockerDesktop()) {
            return [
                "docker stop {$this->id}",
                $this->copyCommand('docker', $root, $volume),
            ];
        }
        $engine = $this->engine();

        return [
            "{$engine} pause {$this->id}",
            $this->copyCommand($engine, $root, $volume),
            "{$engine} rm -f {$this->id}",
        ];
    }

    /** The command that deletes the volume without a name once the new container opens, or null when it is unknown. */
    public function volumeRemoval(): ?string
    {
        return $this->volume === null || $this->isFromDockerDesktop() ? null : $this->engine() . ' volume rm ' . $this->volume;
    }

    private function copyCommand(string $engine, string $root, string $volume): string
    {
        return "{$engine} run --rm --volumes-from {$this->id} -v {$volume}:/copy --entrypoint cp \$({$engine} inspect --format \"{{.Config.Image}}\" {$this->id}) -a {$root}/. /copy";
    }
}
