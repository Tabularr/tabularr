<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

class PluginRegistry
{
    /** @var PluginInterface[] $plugins */
    private array $plugins = [];

    public function __construct(
        private readonly SubFixerOptions      $settings,
        private readonly ConsoleReportPrinter $printer,
        private readonly FixReportCollector   $reports,
        private readonly SubFixerTextTools    $utils,
        private readonly SrtLineFactory       $srtLineFactory,
    ) {}

    /**
     * @param string $pluginClass
     * @return Result<null>
     */
    public function registerPlugin(string $pluginClass): Result
    {
        if (!is_subclass_of($pluginClass, PluginInterface::class)) {
            return Result::invalidArgumentFailure(
                'Class ' . $pluginClass . ' must implement PluginInterface',
                LogLevel::Error,
            );
        }

        /** @var PluginInterface $plugin */
        $plugin = new $pluginClass($this->settings, $this->printer, $this->reports, $this->utils, $this->srtLineFactory);

        $shortClassName = basename(str_replace('\\', '/', $pluginClass));
        $this->plugins[$shortClassName] = $plugin;

        return Result::success('Registered plugin: ' . LogText::name($shortClassName), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param string $pluginClassName
     * @return PluginInterface|null
     */
    public function getPlugin(string $pluginClassName): ?PluginInterface
    {
        return $this->plugins[$pluginClassName] ?? null;
    }

    /**
     * @param SrtFile $srtFile
     * @param SubFixerStats $fileStats
     */
    public function initPlugins(SrtFile $srtFile, SubFixerStats $fileStats): void
    {
        foreach ($this->plugins as $shortClassName => $plugin) {
            $plugin->newFileInit($srtFile, $fileStats);
        }
    }

    /**
     * @param string $pluginClassName
     * @param array<string, mixed> $options
     */
    public function runPlugin(string $pluginClassName, array $options): void
    {
        $plugin = $this->getPlugin($pluginClassName);
        if ($plugin === null) {
            return;
        }
        $plugin->run($options);
    }
}
