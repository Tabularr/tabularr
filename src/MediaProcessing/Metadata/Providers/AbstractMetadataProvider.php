<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Providers;

use App\Config\Config;
use App\Core\Exceptions\FileNotFoundException;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\Contracts\MetadataProviderInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

abstract class AbstractMetadataProvider implements MetadataProviderInterface
{
    protected Config $config;
    protected LoggerInterface $logger;
    protected ResultHandler $resultHandler;
    protected WritePolicy $writePolicy;

    /** @return Result<string> */
    abstract protected function generateJson(TaskRunFile $taskRunFile): Result;

    abstract protected function getDbCacheObject(): MkvMergeMetadataCache;


    /**
     * Legacy array API kept for existing callers.
     *
     * @param TaskRunFile $taskRunFile
     * @return array<string, mixed>
     */
    public function getMetadata(TaskRunFile $taskRunFile): array
    {
        $getResult = $this->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($getResult->isFailure()) {
            return [];
        }

        /** @var array<string, mixed> $value */
        $value = $getResult->getValue();
        return $value;
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<array<mixed>>
     */
    public function getMetadataResult(TaskRunFile $taskRunFile): Result
    {
        try {
            if ($this->checkAndCorrectFileDate($taskRunFile->getRealPath())) {
                // The app changed the date itself, so the install must not read it as another file.
                $taskRunFile->noteOwnChange();
            }

            $cache = $this->getCache($taskRunFile);
            if ($cache) {
                $jsonStr = $cache;
            } else {
                $generateResult = $this->generateJson($taskRunFile)->log($this->resultHandler, __METHOD__);
                if ($generateResult->isFailure()) {
                    return Result::commandFailure($generateResult->getMessage())->withCause($generateResult);
                }
                $jsonStr = $generateResult->getValue();
            }

            return $this->convertJsonToArray($jsonStr);
        } catch (FileNotFoundException $exception) {
            return Result::fileNotFoundFailure(
                'Metadata source is unavailable: ' . $exception->getMessage(),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return string
     */
    private function getCache(TaskRunFile $taskRunFile): string
    {
        $db = $this->getDbCacheObject();
        $cacheResult = $db->getCache($taskRunFile);
        if ($cacheResult->isFailure()) {
            $cacheResult->log($this->resultHandler, __METHOD__);
            return '';
        }
        /** @var array{modified: int, json: string}|null $cacheData */
        $cacheData = $cacheResult->getValue();

        if ($cacheData && $cacheData['modified'] === $taskRunFile->getModifiedTime()) {
            return $cacheData['json'];
        }
        return '';
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return bool
     */
    public function hasCache(TaskRunFile $taskRunFile): bool
    {
        return (bool) $this->getCache($taskRunFile);
    }

    /**
     * Converts JSON data to an array.
     *
     * @param string|null $jsonData The JSON data
     * @return Result<array<mixed>>
     */
    private function convertJsonToArray(?string $jsonData): Result
    {
        if (empty($jsonData)) {
            return Result::invalidJsonFailure('Invalid JSON data.');
        }

        $data = Json::decodeValue($jsonData, $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure($jsonError);
        }

        if (!$data || !is_array($data)) {
            return Result::invalidJsonFailure('Invalid JSON data.');
        }

        return Result::successWithArray($data);
    }

    /**
     * Sets a file's modified date to now when it sits in the future and the app may edit the
     * file where it stands. `touch()` reaches the file a link names, so the in-place verdict
     * decides, and a refused file keeps its date. The value says whether the date was set.
     */
    public function checkAndCorrectFileDate(string $filePath): bool
    {
        if (!file_exists(WindowsLongPath::forPhp($filePath))) {
            return false;
        }

        $currentTime = time();
        $fileModifiedTime = @filemtime(WindowsLongPath::forPhp($filePath));
        if ($fileModifiedTime === false || $fileModifiedTime <= $currentTime) {
            return false;
        }

        $verdict = $this->writePolicy->inPlaceVerdictFor($filePath);
        if ($verdict->isRefused()) {
            $this->logger->verbose('The modified date is in the future and stays, because ' . $verdict->message);
            return false;
        }
        if (@touch(WindowsLongPath::forPhp($filePath))) {
            $this->logger->notice('The modified date was in the future, so it is set to now.');
            return true;
        }
        $this->logger->verbose('The modified date is in the future and stays, because this account may not set it.');

        return false;
    }

}
