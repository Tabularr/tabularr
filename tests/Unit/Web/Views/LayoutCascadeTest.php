<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

final class LayoutCascadeTest extends TestCase
{
    public function testStylesheetsUseTheDeclaredCascadeOrder(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');
            $html = $renderer->render('layout.php', [
                'activeNav' => 'none',
                'contentHtml' => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Cascade test',
                'theme' => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }

        self::assertStringContainsString(
            '@layer vendor, tokens, base, components, features, states, overrides;',
            $html,
        );
        self::assertStringNotContainsString('<link rel="stylesheet"', $html);

        // Everything below is about the CASCADE, so it is asserted against the
        // cascade block alone. The same hrefs also appear above it as
        // <link rel="preload"> hints. They carry no layer and decide no order,
        // they only let the preload scanner see sheets that @import hides from it.
        // The tag carries a CSP nonce before its id, so the attributes are matched loosely
        // rather than by the one spelling the layout happened to use.
        if (preg_match('~<style[^>]*id="app-cascade"[^>]*>(.*?)</style>~s', $html, $block) !== 1) {
            self::fail('The layout emitted no <style id="app-cascade"> block.');
        }
        $html = $block[1];

        $vendorPosition = strpos($html, 'layer(vendor)');
        $tokensPosition = strpos($html, '/assets/css/app/tokens.css');
        $basePosition = strpos($html, '/assets/css/app/base.css');
        $componentsPosition = strpos($html, '/assets/css/app/buttons.css');
        $featuresPosition = strpos($html, '/assets/css/app/task-picker.css');
        $statesPosition = strpos($html, '/assets/css/app/interaction-states.css');
        $themePosition = strpos($html, '/assets/css/themes/light.css');

        self::assertNotFalse($vendorPosition);
        self::assertNotFalse($tokensPosition);
        self::assertNotFalse($basePosition);
        self::assertNotFalse($componentsPosition);
        self::assertNotFalse($featuresPosition);
        self::assertNotFalse($statesPosition);
        self::assertNotFalse($themePosition);
        self::assertLessThan($tokensPosition, $vendorPosition);
        self::assertLessThan($basePosition, $tokensPosition);
        self::assertLessThan($componentsPosition, $basePosition);
        self::assertLessThan($featuresPosition, $componentsPosition);
        self::assertLessThan($statesPosition, $featuresPosition);
        self::assertLessThan($themePosition, $statesPosition);
        self::assertStringContainsString('layer(tokens);', substr($html, $themePosition, 140));

        // The media panel frame is a component, and the two panel views that use it are
        // features, so the frame loads first and each view is imported into the features layer.
        foreach (['library-stats-panel', 'media-detail-panel'] as $panel) {
            self::assertMatchesRegularExpression(
                '~/assets/css/app/' . $panel . '\.css\?v=\d+"\) layer\(features\);~',
                $html,
                "$panel must be imported into the features layer",
            );
        }

        $splitModules = [
            'media-panel',
            'library-stats-panel',
            'media-detail-panel',
            'edit-tracks',
            'edit-tracks-bulk',
            'edit-tracks-presets',
            'settings',
            'settings-connections',
            'settings-libraries',
            'settings-security',
            'settings-schedules',
        ];
        $previousPosition = -1;
        foreach ($splitModules as $module) {
            $assetPath = "/assets/css/app/$module.css";
            self::assertSame(1, substr_count($html, $assetPath), "$module must be loaded exactly once");

            $position = strpos($html, $assetPath);
            self::assertNotFalse($position);
            self::assertGreaterThan($previousPosition, $position, "$module is out of ownership order");
            $previousPosition = $position;
        }
    }
}
