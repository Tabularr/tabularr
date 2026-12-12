<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications\Script;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\Script\ScriptChangedHealthCheck;
use App\Notifications\Script\ScriptTargetModule;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The warning fires for a Script target the sender switched off because its file changed,
 * stays quiet for one the user switched off or one that is on, names every such target in one
 * issue, and clears when the target is switched on again.
 */
final class ScriptChangedHealthCheckTest extends ControllerDatabaseTest
{
    use AssertsNotChecked;

    private const string SHA256 = 'f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0';

    private ScriptChangedHealthCheck $check;

    protected function setUp(): void
    {
        parent::setUp();
        $this->check = new ScriptChangedHealthCheck($this->service(NotificationTargetRepository::class), new ResultHandler(new SpyLogger()));
    }

    public function testATargetSwitchedOffForAChangedScriptRaisesTheWarningUntilItIsSwitchedOn(): void
    {
        $target = $this->script('Home Script', 'notify.sh');
        self::assertSame([], $this->check->issues(), 'A Script target that is on raised the warning.');

        self::assertTrue($this->repository()->switchOffChangedScript($target, self::SHA256)->getValue());
        $issues = $this->check->issues();
        self::assertCount(1, $issues);
        self::assertSame(ScriptChangedHealthCheck::KEY, $issues[0]->key);
        self::assertSame('Home Script was switched off because its script, notify.sh, changed.', $issues[0]->title);
        self::assertSame('Switch it on again to run the new version.', $issues[0]->message);
        self::assertSame('/settings/notifications', $issues[0]->actionUrl);

        self::assertTrue($this->repository()->setScriptEnabled($target, true, str_repeat('1', 64))->isSuccess());
        self::assertSame([], $this->check->issues());
    }

    public function testATargetTheUserSwitchedOffStaysQuiet(): void
    {
        $target = $this->script('Home Script', 'notify.sh');

        self::assertTrue($this->repository()->setScriptEnabled($target, false, null)->isSuccess());

        self::assertSame([], $this->check->issues());
    }

    public function testTwoChangedScriptsShareOneWarning(): void
    {
        foreach (['Alpha' => 'a.sh', 'Beta' => 'b.sh'] as $name => $file) {
            self::assertTrue($this->repository()->switchOffChangedScript($this->script($name, $file), self::SHA256)->getValue());
        }

        $issues = $this->check->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 targets were switched off because their scripts changed.', $issues[0]->title);
        self::assertSame('Alpha was switched off because its script, a.sh, changed. Beta was switched off because its script, b.sh, changed. Switch a target on again to run its new version.', $issues[0]->message);
    }

    /** Targets that cannot be read give the muted row, because a script may have been turned off. */
    public function testUnreadableTargetsSayTheScriptsWereNotChecked(): void
    {
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('all')->willReturn(Result::databaseFailure('notification_targets is unreadable'));
        $check = new ScriptChangedHealthCheck($targets, new ResultHandler(new SpyLogger()));

        self::assertNotChecked($check->issues(), ScriptChangedHealthCheck::KEY);
    }

    private function script(string $name, string $file): int
    {
        $created = $this->repository()->create($name, ScriptTargetModule::KIND, true, [], [], [], $file, self::SHA256);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    private function repository(): NotificationTargetRepository
    {
        return $this->service(NotificationTargetRepository::class);
    }
}
