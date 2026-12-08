<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\FileUse\MediaCompletenessInspector;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthRequirement;
use App\Web\Security\ClientAddress;
use App\Web\Security\NetworkAccess;
use PHPUnit\Framework\TestCase;

/**
 * Settings texts that say what Tabularr does, each held against the code that does it, so a
 * sentence that reads well never promises more or less than the code.
 *
 * Each test reads the sentence as a person reads it, with the tags taken out and the spaces
 * joined, and then checks the fact the sentence names in the class that owns it.
 */
final class SettingsTextClaimsTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/';

    /**
     * Check Copy Completeness on Settings → Tasks says that FFmpeg reads a video or an audio
     * file, because MediaCompletenessInspector reads only the extensions of those two groups and
     * answers that it cannot tell for any other file.
     */
    public function testCopyCompletenessNamesTheFilesFfmpegReads(): void
    {
        $text = $this->text('partials/settings/tasks/section-file-use-checks.php');

        self::assertStringContainsString('FFmpeg reads the last second of a recently modified video or audio file,', $text);
        $videoAndAudio = [...ExtensionGroupDefaults::BUILT_IN_GROUPS['video'], ...ExtensionGroupDefaults::BUILT_IN_GROUPS['audio']];
        self::assertSame([], array_values(array_diff(MediaCompletenessInspector::PROBEABLE_EXTENSIONS, $videoAndAudio)), 'Every extension the check reads is a video or an audio extension.');
    }

    /**
     * The callout under Authentication while sign-in is off says how to let local addresses in
     * without signing in, and AuthPolicy lets them in only while Network Access is Local Network
     * Only, so the callout names that condition too.
     */
    public function testTheWayToLetLocalAddressesInNamesNetworkAccess(): void
    {
        $text = $this->text('partials/settings/security/section-authentication.php');

        self::assertStringContainsString('set Authentication Required to ' . AuthRequirement::DisabledForLocalAddresses->label() . ' while Network Access is ' . NetworkAccess::LocalOnly->label() . '.', $text);
        $local = new ClientAddress('192.168.1.20', '192.168.1.20');
        $policy = static fn(NetworkAccess $access): AuthPolicy => new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0, 0, $access);
        self::assertTrue($policy(NetworkAccess::LocalOnly)->allowsWithoutCredentials($local));
        self::assertFalse($policy(NetworkAccess::Anywhere)->allowsWithoutCredentials($local));
    }

    /**
     * Settings → Title Tags lists only the connections that are turned on, so its message with
     * no card says what to do when a connection is there but off as well as when none is there.
     */
    public function testTitleTagsWithNoCardSaysToAddOrTurnOnAConnection(): void
    {
        $text = $this->text('partials/settings/tags/apps.php');

        self::assertStringContainsString('No Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is turned on.', $text);
        self::assertStringContainsString('or turn on a connection that is already there.', $text);
    }

    /** The view as a person reads it: no tags, no PHP, and one space wherever the source breaks a line. */
    private function text(string $view): string
    {
        $source = (string) file_get_contents(self::VIEWS . $view);
        $source = (string) preg_replace("/<\\?= OptionName::html\\('([^']+)'\\) \\?>/", '$1', $source);
        $source = (string) preg_replace('/<\?(?:php|=).*?\?>/s', '', $source);

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($source)));
    }
}
