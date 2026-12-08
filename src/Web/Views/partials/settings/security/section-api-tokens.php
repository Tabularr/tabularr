<?php
declare(strict_types=1);

use App\Auth\ApiToken;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * API Tokens section of the Security settings page: one card per token in a flush body,
 * with New Token in the section header. It carries
 * `data-settings-form-exclude`, because its buttons post on their own and its status
 * words are not fields. All variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<ApiToken> $tokens
 * @var list<ApiToken> $activeRows
 * @var list<ApiToken> $revokedRows
 * @var array<string, string> $scopeLabels
 * @var \App\Core\Utils\DateFormatter|null $dateFormatter
 */

/** @var string $headerActionsHtml The New Token button of the section header, built below. */

// Render one token as a card. Active and revoked differ only in the status pill, the
// revoke button's presence, and the dimmed wrapper. $scopeLabels is captured rather than
// passed so its concrete type (array<string, string>) survives. Passing it as an `array`
// param would erode its values to mixed, which PHPStan refuses where they are printed.
$renderTokenCard = static function (#[SensitiveParameter] ApiToken $token, bool $isActive) use ($scopeLabels, $dateFormatter): string {
    // Revoked outranks expired on the pill. Both stop the token, and a token that was
    // revoked and then reached its date was stopped by the person.
    $inactiveLabel = $token->isRevoked() ? 'Revoked' : 'Expired';
    $cardClasses = 'api-token-item' . ($isActive ? '' : ' api-token-item--revoked api-token-row--revoked api-token-row--hidden');
    ob_start();
    ?>
    <div id="api-token-<?= (int) $token->id ?>" class="<?= $cardClasses ?>"<?= $isActive ? '' : ' hidden' ?>>
        <div class="api-token-item-head">
            <div class="api-token-item-name">
                <i class="fa-solid fa-key api-token-item-name-icon" aria-hidden="true"></i>
                <span><?= ViewEscape::escape($token->label) ?></span>
            </div>
            <div class="api-token-item-actions">
                <?php if ($isActive): ?>
                    <?= Badge::html('Active', BadgeTone::Accent, dot: true) ?>
                    <?php // Quiet danger: revoking is the one irreversible thing on this card, and
                    // a filled red button beside every token reads as an instruction. It states
                    // its intent on hover instead.?>
                    <button type="button" class="btn btn--danger-quiet btn--sm js-api-token-revoke"
                            data-token-id="<?= (int) $token->id ?>"
                            data-token-label="<?= ViewEscape::escape($token->label) ?>">
                        <i class="fa-solid fa-ban" aria-hidden="true"></i>
                        Revoke
                    </button>
                <?php else: ?>
                    <?= Badge::html($inactiveLabel, BadgeTone::Muted) ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="api-token-item-body">
            <div class="api-token-item-row">
                <span class="api-token-item-row-label">Token</span>
                <div class="api-token-item-row-value">
                    <?php
                    // The card carries the mask and the token's id, never the token. Show and
                    // Copy ask /ui/settings/api-tokens/{id}/reveal for one token when they are
                    // pressed, so the page source holds none of them. See docs/SECURITY.md
                    // "Stored secrets are absent until an explicit reveal".
                    $tokenMask = $token->displayPrefix() . str_repeat('•', 16);
                    ?>
                    <div class="control-join has-end api-token-reveal" data-token-id="<?= (int) $token->id ?>">
                        <code class="control control--mono control--static api-token-code"
                              data-mask="<?= ViewEscape::escape($tokenMask) ?>"><?= ViewEscape::escape($tokenMask) ?></code>
                        <button type="button" class="btn btn--icon control-join__end js-token-reveal"
                                data-tooltip="Show token" aria-pressed="false" aria-label="Show token">
                            <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn--icon control-join__end js-token-copy"
                                data-tooltip="Copy to clipboard" aria-label="Copy to clipboard">
                            <i class="<?= Icon::CopyAction->classes() ?>" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </div>
            <div class="api-token-item-row">
                <span class="api-token-item-row-label">Scopes</span>
                <div class="api-token-item-row-value api-token-item-scopes">
                    <?php if ($token->scopes === []): ?>
                        <?= Badge::html('None', BadgeTone::Muted) ?>
                    <?php else: ?>
                        <?php foreach ($token->scopes as $scopeId): ?>
                            <?php $scopeLabel = $scopeLabels[$scopeId] ?? $scopeId; ?>
                            <?= Badge::html($scopeLabel, BadgeTone::Accent, small: true) ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php
            // Only rendered when the token carries rules. Mappings are routing config rather
            // than a secret, and they are set once at mint time and never editable afterwards,
            // so seeing them here is the only way to tell a mistranslating token from one that
            // has no rules at all. Both look identical from the outside: the task launches and
            // matches nothing.
            ?>
            <?php if ($token->pathMappings !== []): ?>
                <div class="api-token-item-row">
                    <span class="api-token-item-row-label">Paths</span>
                    <div class="api-token-item-row-value api-token-item-mappings">
                        <?php foreach ($token->pathMappings as $mapping): ?>
                            <?= Badge::open(small: true, mono: true, wrap: true) ?><?= ViewEscape::escape($mapping['remote']) ?><i class="fa-solid fa-right-long" aria-hidden="true"></i><?= ViewEscape::escape($mapping['local']) ?><?= Badge::close() ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php
            // Only rendered when the token has a date. A token with none is the default and
            // the majority, and a row reading "Never" on every card would be a column of the
            // same word.
            ?>
            <?php if ($token->expiresAt !== null): ?>
                <div class="api-token-item-row api-token-item-meta">
                    <span class="api-token-item-row-label"><?= $token->isExpired() ? 'Expired' : 'Expires' ?></span>
                    <span class="api-token-item-row-value"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($token->expiresAt) : ViewEscape::escape($token->expiresAt) ?></span>
                </div>
            <?php endif; ?>
            <div class="api-token-item-row api-token-item-meta">
                <span class="api-token-item-row-label">Last Used</span>
                <span class="api-token-item-row-value"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($token->lastUsedAt) : ViewEscape::escape($token->lastUsedAt ?? '—') ?></span>
            </div>
        </div>
    </div>
    <?php
    $html = ob_get_clean();
    return is_string($html) ? $html : '';
};

$headerActionsHtml = '<button type="button" id="api-token-create-open" class="btn btn--sm" data-setting-key="security.new_token" data-setting-section="api-tokens">'
    . '<i class="' . Icon::AddItem->classes() . '" aria-hidden="true"></i> New Token</button>';
?>
<section class="settings-section" id="api-tokens" data-settings-form-exclude>
    <?= $sectionHead('api-tokens', $headerActionsHtml) ?>
    <div class="card card--flush">

        <?php if ($tokens === []): ?>
            <div class="table-empty">No API tokens yet. Create one with <?= OptionName::html('New Token') ?>, or while adding a trigger.</div>
        <?php else: ?>
            <div class="api-token-list" id="api-token-table">
                <?php foreach ($activeRows as $token): ?>
                    <?= $renderTokenCard($token, isActive: true) ?>
                <?php endforeach; ?>
                <?php foreach ($revokedRows as $token): ?>
                    <?= $renderTokenCard($token, isActive: false) ?>
                <?php endforeach; ?>
            </div>

            <?php if ($revokedRows !== []): ?>
                <div class="api-token-revoked-toggle">
                    <button type="button" id="api-token-show-revoked" class="btn btn--xs btn--ghost"
                            aria-expanded="false" aria-controls="api-token-table">
                        <i class="<?= Icon::RevealHidden->classes() ?> api-token-revoked-toggle-icon" aria-hidden="true"></i>
                        <span class="api-token-revoked-toggle-label">Show Revoked and Expired Tokens</span>
                        <span class="btn-count-badge"><?= ViewEscape::escape(CountFormatter::format(count($revokedRows))) ?></span>
                    </button>
                </div>
            <?php endif; ?>
        <?php endif; ?>

    </div>
</section>
