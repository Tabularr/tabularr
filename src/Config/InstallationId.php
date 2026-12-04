<?php

declare(strict_types=1);

namespace App\Config;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * The name and the home of this installation, which the NFO files it writes carry. A file is the
 * installation's whose home wrote it. See docs/NFO_FILES.md "Whose a file is".
 *
 * The name is made once at random and kept in the library database. The home is the machine and the
 * data folder: a reinstall on the same server keeps it, and a copied database or a settings file
 * imported on another machine has another.
 */
class InstallationId
{
    public const string KEY = 'app.install_id';

    private const string PATTERN = '~\A[0-9a-f]{16}\z~';

    public function __construct(
        private readonly Config $config,
        private readonly AppSettingsRepository $settings,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Where Linux keeps the machine's own id, which a reinstall of the app and a new host name keep. */
    private const array MACHINE_ID_FILES = ['/etc/machine-id', '/var/lib/dbus/machine-id'];

    /** What says the app runs in a container, whose machine id and host name each new container makes anew. */
    private const array CONTAINER_MARKERS = ['/.dockerenv', '/run/.containerenv'];

    /** Whether the text is an installation's name. */
    public static function isValid(string $id): bool
    {
        return preg_match(self::PATTERN, $id) === 1;
    }

    /**
     * This installation's name, made on the first call. Of two processes that make one at once, the
     * first to store it wins and both answer its name.
     *
     * @return Result<string>
     */
    public function value(): Result
    {
        $cached = $this->config->settingString(self::KEY);
        if (self::isValid($cached)) {
            return Result::successWithString($cached, '', LogLevel::Debug);
        }
        $stored = $this->stored();
        if ($stored->isFailure() || self::isValid($stored->getValue())) {
            return $stored;
        }
        $made = $this->settings->compareAndSetString(self::KEY, $stored->getValue(), bin2hex(random_bytes(8)))->log($this->resultHandler, __METHOD__);
        if ($made->isFailure()) {
            return $made;
        }
        $named = $this->stored();
        if ($named->isFailure() || self::isValid($named->getValue())) {
            return $named;
        }

        return Result::databaseFailure('This installation could not keep its name in the library database.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * This installation's home, 16 hex characters, or '' where the machine names nothing. A container
     * keeps its data folder in a volume that outlives it, so its home is the folder and the name.
     */
    public function place(): string
    {
        $container = array_any(self::CONTAINER_MARKERS, static fn(string $marker): bool => @file_exists($marker));
        if ($container) {
            $named = $this->value();

            return $named->isFailure() ? '' : self::homeOf('container:' . $named->getValue(), AppDataRoot::resolve());
        }
        foreach (HostPlatform::current() === HostPlatform::Linux ? self::MACHINE_ID_FILES : [] as $file) {
            $id = trim((string) @file_get_contents($file, length: 128));
            if ($id !== '') {
                return self::homeOf('machine:' . $id, AppDataRoot::resolve());
            }
        }
        $host = gethostname();

        return self::homeOf($host === false ? '' : 'host:' . mb_strtolower($host, 'UTF-8'), AppDataRoot::resolve());
    }

    /** The home of a machine and a data folder, or '' without a machine. */
    public static function homeOf(string $machine, string $dataRoot): string
    {
        return $machine === '' ? '' : substr(hash('xxh128', $machine . "\0" . PathNormalizer::onDiskKey($dataRoot)), 0, 16);
    }

    /** @return Result<string> */
    private function stored(): Result
    {
        $row = $this->settings->getByKey(self::KEY)->log($this->resultHandler, __METHOD__);
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithString(Cast::toString($row->getValue()['value'] ?? ''), '', LogLevel::Debug);
    }
}
