<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\ViewSecretScanner;

/**
 * What the view-secret checker still REPORTS.
 *
 * {@see ViewsCarryNoStoredSecretTest} says the views hold no credential, and that is worth
 * nothing unless the checker can still be made to complain. A name-based scanner is easy to
 * quieten by accident: one careless exemption, one regex that reads a container as the
 * value inside it, and it passes everything.
 *
 * So each case plants one view and asserts whether it is reported. Half of them assert that
 * a plausible-looking thing is NOT a finding, because a checker that cries about
 * `$token->label` is a checker somebody switches off.
 */
#[ReadsFolders('src/Web/Views')]
final class ViewSecretScannerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('view-secret-scanner');
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function cases(): iterable
    {
        // Reported.
        yield 'the connection key in a data attribute' => [
            '<span data-conn-api-key="<?= $apiKey ?>"></span>',
            true,
        ];

        yield 'the connection key read straight out of the row' => [
            '<span data-x="<?= $esc($conn["api_key"]) ?>"></span>',
            true,
        ];

        yield 'escaping does not make a credential safe to print' => [
            '<?= htmlspecialchars($apiKey, ENT_QUOTES, "UTF-8") ?>',
            true,
        ];

        yield 'a token read off its model' => [
            '<?= $esc($row->token) ?>',
            true,
        ];

        yield 'a key laundered through a local variable' => [
            '<?php $value = $conn["api_key"]; ?><?= $esc($value) ?>',
            true,
        ];

        yield 'a key laundered through two local variables' => [
            '<?php $first = $conn["api_key"]; $second = $first; ?><?= $esc($second) ?>',
            true,
        ];

        yield 'a key inside an encoded payload' => [
            '<?php $config = ["key" => $conn["api_key"]]; ?>'
            . '<span data-c="<?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>"></span>',
            true,
        ];

        yield 'a password read off a model' => [
            '<?= $esc($user->passwordHash) ?>',
            true,
        ];

        yield 'a Mercure publisher key' => [
            '<?= $esc($mercureJwt) ?>',
            true,
        ];

        // Not reported.
        yield 'a label read off a token model' => [
            '<?= $esc($token->label) ?>',
            false,
        ];

        yield 'the display prefix rather than the token' => [
            '<?= $esc($token->displayPrefix()) ?>',
            false,
        ];

        yield 'a flag saying a key exists' => [
            '<span data-conn-has-api-key="<?= $hasApiKey ? "1" : "0" ?>"></span>',
            false,
        ];

        yield 'the CSRF token the page exists to hand back' => [
            '<input type="hidden" name="_csrf" value="<?= $esc($csrfToken) ?>">',
            false,
        ];

        yield 'a bound cast to an integer' => [
            '<?= (int) $passwordMax ?>',
            false,
        ];

        yield 'a count of rows' => [
            '<?php $tokenRows = [1, 2]; ?><?= count($tokenRows) ?>',
            false,
        ];

        yield 'a loop key is not an assignment' => [
            '<?php $attrs = ["data-a" => "secret_thing"]; foreach ($attrs as $attr => $key): ?>'
            . '<?= $esc($attr) ?><?php endforeach; ?>',
            false,
        ];

        yield 'a container is not the value taken out of it' => [
            '<?= $esc($titleTokens["codec"] ?? "") ?>',
            false,
        ];
    }

    #[DataProvider('cases')]
    public function testOnePlantedView(string $view, bool $expectedReported): void
    {
        file_put_contents($this->dir . '/view.php', "<?php declare(strict_types=1); ?>\n" . $view . "\n");

        $findings = ViewSecretScanner::scan($this->dir);

        self::assertSame(
            $expectedReported,
            $findings !== [],
            $expectedReported
                ? 'the planted view discloses a credential and should be reported'
                : 'the planted view discloses nothing, and reporting it is how a checker gets switched off: '
                  . implode(', ', array_column($findings, 'name')),
        );
    }

    /**
     * Every exemption is holding something back.
     *
     * Each one is removed in turn and the real views are rescanned. An entry whose removal
     * changes nothing excuses nothing, and it is the shape an allowlist rots into: names
     * added defensively, none of them load bearing, and nobody able to tell which ones
     * still are. Removal rather than the name pattern, because `csrfEsc` is not a name the
     * pattern matches and is exempt anyway: it is assigned from `$csrfToken`, and without
     * the entry the taint rule would carry the verdict onto it.
     */
    public function testEveryExemptionWouldOtherwiseHaveBeenReported(): void
    {
        $viewsDir = __DIR__ . '/../../../../src/Web/Views';

        foreach (array_keys(ViewSecretScanner::ALLOWED) as $entry) {
            $without = ViewSecretScanner::ALLOWED;
            unset($without[$entry]);

            self::assertNotSame(
                [],
                ViewSecretScanner::scan($viewsDir, $without),
                'exemption "' . $entry . '" holds nothing back, so it exempts nothing',
            );
        }
    }

    /**
     * Every exemption gives a reason, in a sentence rather than a word.
     */
    public function testEveryExemptionCarriesAReason(): void
    {
        foreach (ViewSecretScanner::ALLOWED as $entry => $reason) {
            self::assertGreaterThan(
                30,
                strlen($reason),
                'exemption "' . $entry . '" needs a reason that says why the name is not a credential',
            );
        }
    }
}
