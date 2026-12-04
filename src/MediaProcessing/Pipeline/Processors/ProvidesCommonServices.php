<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;

trait ProvidesCommonServices
{
    /**
     * The configuration shared by processors that use this trait.
     *
     * It carries installation-scoped values only, such as paths, log levels and settings.
     * Anything about this run, including dry_run, delay and the filter lists, is on
     * {@see $runOptions}.
     */
    protected Config $config;

    /**
     * The per-run master options, taken from {@see Config}.
     *
     * Hold the object and call the getter where the value is needed. Latching a value out of
     * it in a constructor freezes the first job's answer for the life of the process, because
     * ContainerTaskInstantiator memoizes processors and one worker drains many jobs.
     */
    protected RunOptions $runOptions;

    /**
     * The logger shared by processors that use this trait.
     */
    protected LoggerInterface $logger;

    /**
     * Initialize the shared services. Call this from your constructor.
     */
    public function initCommonServices(Config $config, LoggerInterface $logger): void
    {
        $this->config = $config;
        $this->runOptions = $config->runOptions();
        $this->logger = $logger;
    }

    protected function getConfig(): Config
    {
        return $this->config;
    }

    protected function getLogger(): LoggerInterface
    {
        return $this->logger;
    }
}
