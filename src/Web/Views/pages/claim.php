<?php
declare(strict_types=1);

use App\Core\Lifecycle\ContainerData;
use App\Core\Utils\Cast;
use App\Web\Presenters\Brand;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ClaimCodePlace;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The claim form of a fresh install.
 *
 * Rendered inside layout-auth.php, with no app shell and no JS modules. The form posts
 * normally, as the sign-in form does, so it works with scripting disabled.
 *
 * @var string $error     One of ClaimController's fixed strings, or ''.
 * @var string $csrfToken
 * @var string $claimPath Where the form posts.
 * @var ClaimCodePlace $codePlace Where this visitor reads the code.
 * @var ContainerData|null $lostData What keeps a container's data when that goes with it.
 */

$error = Cast::toString($error ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');
$claimPath = Cast::toString($claimPath ?? '/claim');
$lostData ??= null;
?>

<div class="card card--lg card--raised auth-panel">
    <div class="auth-brand">
        <h1 class="auth-title"><?= Brand::logoHtml('auth-brand-logo'); ?></h1>
        <p class="auth-subtitle">Claim this install</p>
    </div>

    <?php if ($error !== ''): ?>
        <?= Callout::html(OptionName::marked($error), CalloutTone::Danger, attributes: ['role' => 'alert'], extra: 'auth-error') ?>
    <?php endif; ?>

    <?php if ($lostData !== null): ?>
        <?= Callout::open(CalloutTone::Danger, attributes: ['id' => 'claim-data-lost'], extra: 'auth-note') ?>
            <span>
                <?= ViewEscape::escape($lostData->problem()) ?>
                <?php foreach ($lostData->freshSteps() as $step): ?>
                    <?= ViewEscape::escape($step['text']) ?>
                    <?php foreach ($step['code'] as $line): ?>
                        <code class="auth-command"><?= ViewEscape::escape($line) ?></code>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                Then enter the code the new container prints.
            </span>
        <?= Callout::close() ?>
    <?php endif; ?>

    <?= Callout::open(extra: 'auth-note', tag: 'p') ?>
        <span>
            Tabularr opens once its claim code is entered, so only an administrator of the computer it runs on can set it up.
            <?= OptionName::marked($codePlace->sentence) ?>
            <?php if ($codePlace->command !== ''): ?>
                <code class="auth-command"><?= $codePlace->commandHtml() ?></code>
            <?php endif; ?>
        </span>
    <?= Callout::close('p') ?>

    <form class="auth-form" method="post" action="<?= ViewEscape::escape($claimPath) ?>" autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">

        <label class="auth-field">
            <span class="auth-label">Claim Code</span>
            <input
                    class="control auth-input"
                    type="text"
                    name="code"
                    autocapitalize="characters"
                    autocorrect="off"
                    spellcheck="false"
                    required
                    autofocus>
        </label>

        <button class="btn btn--primary auth-submit" type="submit">Claim</button>
    </form>
</div>
