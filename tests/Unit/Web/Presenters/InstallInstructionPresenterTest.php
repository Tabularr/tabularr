<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tools\Provisioning\InstallInstruction;
use App\Web\Presenters\InstallInstructionPresenter;
use PHPUnit\Framework\TestCase;

/** An install instruction drawn inline, each command in `<code>` and every value escaped. */
final class InstallInstructionPresenterTest extends TestCase
{
    public function testCommandsFollowTheLeadInOrderWithTheNotesAfter(): void
    {
        $html = InstallInstructionPresenter::html(new InstallInstruction(
            'Install it with',
            ['sudo dnf install epel-release', 'sudo dnf install inotify-tools'],
            'unused',
            ['A key note.'],
        ));

        self::assertSame(
            'Install it with <code>sudo dnf install epel-release</code>, then <code>sudo dnf install inotify-tools</code>. A key note.',
            $html,
        );
    }

    public function testAHostWithNoCommandsReadsTheOtherSentence(): void
    {
        self::assertSame(
            'Pull the new image tag and recreate the container.',
            InstallInstructionPresenter::html(new InstallInstruction('Install it with', [], 'Pull the new image tag and recreate the container')),
        );
    }

    public function testEveryValueIsEscaped(): void
    {
        $html = InstallInstructionPresenter::html(new InstallInstruction(
            'Install <it>',
            ['sudo apt install ./tabularr_<version>_amd64.deb'],
            '',
            ['"quoted" & <b>'],
        ));

        self::assertSame(
            'Install &lt;it&gt; <code>sudo apt install ./tabularr_&lt;version&gt;_amd64.deb</code>. &quot;quoted&quot; &amp; &lt;b&gt;',
            $html,
        );
    }
}
