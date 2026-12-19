<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Metadata\VersionTagPreview;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;

/**
 * View data for the version-tag section on the Settings, File Naming page.
 */
class VersionTagSettingsPresenter
{
    public function __construct(
        private readonly VersionTagPreview          $preview,
        private readonly VersionTagStyleFactory     $styleFactory,
        private readonly MediaManagerSatelliteRepository     $mediaManagerSatelliteRepository,
        private readonly ProviderAvailability       $providerAvailability,
        private readonly ResultHandler              $resultHandler,
    ) {}

    /**
     * @param array<string, string> $values
     * @return array{previewHtml: string, sampleHtml: string, warning: string, warningHtml: string, hasServarrConnection: bool}
     */
    public function viewData(array $values): array
    {
        $style = $this->styleFactory->fromPreviewFields($values);
        $names = $this->mediaManagerSatelliteRepository->listCustomFormatNames()
            ->log($this->resultHandler, __METHOD__);
        $existing = $names->isSuccess() ? $names->getValue() : [];

        $warningText = $this->warning($values, $existing);

        return [
            'previewHtml'          => $this->renderPreviewLines($this->preview->lines($style), $style),
            'sampleHtml'           => $this->renderPreviewLines($this->preview->lines($style, VersionTagPreview::SHORT_COUNT), $style),
            'warning'              => $warningText,
            'warningHtml'          => $warningText === '' ? '' : StatusCallout::html('warning', $warningText),
            'hasServarrConnection' => $this->hasServarrConnection(),
        ];
    }

    /**
     * Persistent warning callout for Settings → Tasks, or empty when none applies.
     *
     * @param array<string, string> $values
     */
    public function warningCalloutHtml(array $values): string
    {
        $names = $this->mediaManagerSatelliteRepository->listCustomFormatNames()
            ->log($this->resultHandler, __METHOD__);
        $existing = $names->isSuccess() ? $names->getValue() : [];
        $text = $this->warning($values, $existing);
        if ($text === '') {
            return '';
        }

        return StatusCallout::html('warning', $text);
    }

    /**
     * HTMX out-of-band swap so Save can refresh the warning without a reload.
     *
     * @param array<string, string> $values
     */
    public function warningOobHtml(array $values): string
    {
        return '<div id="version-tag-warning" class="version-tag-warning" hx-swap-oob="true">'
            . $this->warningCalloutHtml($values)
            . '</div>';
    }

    /**
     * Whether a Sonarr or Radarr this app can actually reach exists.
     *
     * It asks about those two types rather than {@see ProviderAvailability::hasMediaManager()},
     * which also answers yes to Lidarr. A version tag is pushed as a custom format, and
     * the shipped {@see \App\MediaManager\MediaManagerVersionTagFormatPusher} serves only Sonarr and
     * Radarr, so a Lidarr-only install offering the push would offer a button that reaches
     * nothing.
     *
     * The meaning of having one is shared. {@see ProviderAvailability} applies
     * {@see \App\Connections\Registry\Connection::isUsable()}, so this page cannot advertise a
     * push against a connection the rest of the app treats as unconfigured.
     */
    public function hasServarrConnection(): bool
    {
        return $this->providerAvailability->hasConnectionType('sonarr')
            || $this->providerAvailability->hasConnectionType('radarr');
    }

    /**
     * @param list<array{label: string, before: string, after: string}> $lines
     */
    public function renderPreviewLines(array $lines, VersionTagStyle $style): string
    {
        $stamp = $style->token(1);
        $html = '<dl class="version-tag-preview">';
        foreach ($lines as $line) {
            $html .= '<dt>' . ViewEscape::escape($line['label']) . '</dt>';
            $html .= '<dd><code>' . self::highlightAddition($line['after'], $stamp) . '</code></dd>';
        }
        $html .= '</dl>';

        return $html;
    }

    /**
     * @param array<string, string> $values
     * @param list<string> $existingNames
     */
    private function warning(array $values, array $existingNames): string
    {
        $enabled = in_array(strtolower(trim($values['tasks.version_tag.enabled'] ?? SettingsRegistry::defaultFor('tasks.version_tag.enabled'))), ['1', 'true', 'yes', 'on'], true);
        if (!$enabled || !$this->hasServarrConnection()) {
            return '';
        }

        $prefix = VersionTagStyleFactory::normalizePrefix($values['tasks.version_tag.prefix'] ?? '');
        $count = max(1, (int) ($values['tasks.version_tag.servarr_format_count'] ?? SettingsRegistry::defaultInt('tasks.version_tag.servarr_format_count')));
        $lower = array_map(static fn(string $n): string => strtolower($n), $existingNames);
        for ($n = 1; $n <= $count; $n++) {
            if (in_array(strtolower($prefix . 'v' . $n), $lower, true)) {
                return '';
            }
        }

        $first = $prefix . 'v1';
        $last = $prefix . 'v' . $count;

        return 'Sonarr and Radarr remove ' . $first . ' at their next rename unless matching '
            . 'custom formats exist. Create ' . $first . ' to ' . $last . NameMark::fromStars(' under *Custom Formats*.');
    }

    /**
     * Escape a preview filename and wrap the added `{prefix}vN` so the UI can color it.
     * A surrounding `[…]`, `(…)` or `.` is included when that is the whole addition.
     */
    public static function highlightAddition(string $filename, string $stamp): string
    {
        if ($stamp === '') {
            return ViewEscape::escape($filename);
        }

        $quoted = preg_quote($stamp, '/');
        $patterns = [
            '/\[' . $quoted . '\]/i',
            '/\(' . $quoted . '\)/i',
            '/\.' . $quoted . '\./i',
            '/\.' . $quoted . '/i',
            '/' . $quoted . '/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $filename, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $start = $m[0][1];
            $length = strlen($m[0][0]);

            return ViewEscape::escape(substr($filename, 0, $start))
                . '<span class="version-tag-preview-stamp">'
                . ViewEscape::escape($m[0][0])
                . '</span>'
                . ViewEscape::escape(substr($filename, $start + $length));
        }

        return ViewEscape::escape($filename);
    }
}
