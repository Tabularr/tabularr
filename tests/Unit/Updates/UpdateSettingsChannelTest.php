<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\Config;
use App\Core\AppVersion;
use App\Updates\UpdateSettings;
use PHPUnit\Framework\TestCase;

/**
 * The channel vocabulary the Status page's picker is built from.
 *
 * It lives here rather than in the view for one reason: the empty pin and the resolved
 * channel are different answers, and every surface that confuses them ships the same bug.
 * An unpinned install that shows `beta` selected and turns the next save into a real pin
 * nobody asked for, which then survives the day `beta` stops being published.
 */
final class UpdateSettingsChannelTest extends TestCase
{
    private function settings(string $pin): UpdateSettings
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'updates.channel' ? $pin : '',
        );

        return new UpdateSettings($config);
    }

    private function feed(string $configured, ?bool $packaged): UpdateSettings
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn($configured);

        return new UpdateSettings($config, $packaged);
    }

    /** A packaged build follows the website's feed, and a source tree and a test run follow none. */
    public function testOnlyAPackagedBuildFollowsTheWebsitesFeed(): void
    {
        self::assertSame(AppVersion::UPDATE_FEED_URL, $this->feed('', true)->feedUrl());
        self::assertSame(AppVersion::WEBSITE, 'https://' . $this->feed('', true)->feedHost());
        self::assertSame('', $this->feed('', false)->feedUrl());
        self::assertSame('', $this->feed('', null)->feedUrl(), 'A test run is never packaged.');
        self::assertFalse($this->feed('', null)->isConfigured());
        self::assertSame('', $this->feed('', null)->feedHost());
        self::assertFalse(AppVersion::isPackaged());
    }

    /** A configured URL is followed anywhere, and `off` stops every check anywhere. */
    public function testAConfiguredFeedWinsAndOffStopsEveryCheck(): void
    {
        foreach ([true, false] as $packaged) {
            self::assertSame('https://example.test/feed.json', $this->feed(' https://example.test/feed.json ', $packaged)->feedUrl());
            foreach (['off', ' OFF '] as $off) {
                self::assertSame('', $this->feed($off, $packaged)->feedUrl());
                self::assertTrue($this->feed($off, $packaged)->isTurnedOff());
            }
            self::assertFalse($this->feed('', $packaged)->isTurnedOff());
        }
    }

    /** An unpinned install: the pin is empty, the resolved channel is this build's. */
    public function testAnUnpinnedInstallReportsAnEmptyPinAndItsOwnChannel(): void
    {
        $settings = $this->settings('');

        self::assertSame('', $settings->pin());
        self::assertSame(AppVersion::channelKey(), $settings->channel());
    }

    /** A pin overrides the build's channel. That is what the setting is for. */
    public function testAPinOverridesTheBuildChannel(): void
    {
        $settings = $this->settings(' stable ');

        self::assertSame('stable', $settings->pin(), 'the stored value is trimmed');
        self::assertSame('stable', $settings->channel());
    }

    /**
     * Automatic first, then this build's own channel. The channel is not written out here: it
     * comes from AppVersion, so this stays true after CHANNEL is emptied at 1.0, when
     * channelKey() answers STABLE_CHANNEL.
     */
    public function testTheChoicesAreAutomaticPlusTheChannelsTheAppKnows(): void
    {
        $choices = $this->settings('')->channelChoices();
        $values = array_column($choices, 'value');

        self::assertSame('', $values[0], 'Automatic must stay first — it is the recommended state');
        self::assertSame(['', AppVersion::channelKey()], $values);
        self::assertSame(array_values(array_unique($values)), $values, 'no channel is offered twice');

        self::assertSame('Automatic', $choices[0]['label'], 'an option is a name, with no dash or parenthesis');
        self::assertSame(
            'Follows the ' . ucfirst(AppVersion::channelKey()) . ' channel, which this build of Tabularr came from.',
            $choices[0]['description'] ?? null,
            'the Automatic option says on its second line which channel it follows',
        );
        foreach ($choices as $choice) {
            self::assertNotSame('', trim($choice['label']), 'every option needs a label');
        }
    }

    /**
 * A pin this build has no name for is kept, not dropped. Someone following a channel
 * the app does not know about is making a deliberate choice; a picker that omitted it
 * would show a different channel as selected and replace their pin on the next save.
 */
    public function testAnUnknownPinIsStillOffered(): void
    {
        $values = array_column($this->settings('nightly')->channelChoices(), 'value');

        self::assertContains('nightly', $values);
        self::assertSame(array_values(array_unique($values)), $values);
    }

    /**
     * One channel is published until 1.0, so a beta build offers Automatic and its own channel,
     * and no Stable, which would publish nothing and leave the install hearing of no update. A
     * stable build offers Stable, and a pin to Stable that a beta build finds stays offered, so
     * opening the page never replaces a choice a person made.
     */
    public function testABetaBuildOffersNoStableChannel(): void
    {
        self::assertSame(['', 'beta'], array_column(UpdateSettings::choicesFor('beta', ''), 'value'));
        self::assertSame(['', 'beta'], array_column(UpdateSettings::choicesFor('beta', 'beta'), 'value'));
        self::assertSame(['', 'beta', 'stable'], array_column(UpdateSettings::choicesFor('beta', 'stable'), 'value'));
        self::assertSame(['', 'stable'], array_column(UpdateSettings::choicesFor(AppVersion::STABLE_CHANNEL, ''), 'value'));
        self::assertSame(UpdateSettings::choicesFor(AppVersion::channelKey(), ''), $this->settings('')->channelChoices());
    }

    /**
     * The open menu describes every channel or none, so the channel named for this build and a
     * pinned channel the build has no name for each say what they follow, as Automatic does.
     */
    public function testEveryChannelChoiceHasADescription(): void
    {
        self::assertSame(
            [
                'Follows the Beta channel, which this build of Tabularr came from.',
                'Follows the Beta channel by its name, even after this build of Tabularr stops coming from it.',
                'Follows the Nightly channel, which this build of Tabularr has no name for.',
            ],
            array_column(UpdateSettings::choicesFor('beta', 'nightly'), 'description'),
        );
    }

    /** Verifies channel labels and unique choices for known and custom pins. */
    public function testEveryNamedChannelHasOneCapitalizedChoice(): void
    {
        foreach (['', AppVersion::channelKey(), AppVersion::STABLE_CHANNEL, 'nightly'] as $pin) {
            $choices = $this->settings($pin)->channelChoices();
            $values = array_column($choices, 'value');
            self::assertSame(array_values(array_unique($values)), $values);
            foreach ($choices as $choice) {
                if ($choice['value'] !== '') {
                    self::assertSame(ucfirst($choice['value']), $choice['label']);
                }
            }
        }
    }

}
