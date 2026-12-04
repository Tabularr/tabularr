<?php
declare(strict_types=1);

use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Sessions section of the Security settings page: how long a signed-in session lasts.
 * The three fields are named with their registry keys and posted by the one Save button,
 * and `SecurityController::save()` validates them with the policy rather than through
 * the scalar-page machinery, because this page is not a `SettingsPage`. All variables and
 * closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array{min: int, max: int} $sessionIdleBounds
 * @var array{min: int, max: int} $sessionMaxAgeBounds
 * @var array{min: int, max: int} $rememberMeBounds
 * @var int $sessionIdleMinutes
 * @var int $sessionMaxAgeDays
 * @var int $rememberMeDays
 */
?>
<section class="settings-section" id="security-sessions">
    <?= $sectionHead('security-sessions') ?>
    <div class="card">

        <div class="settings-row" id="row-session-idle">
            <div class="settings-row-key">
                <strong>Idle Timeout</strong>
                <span class="settings-row-desc">A session that has gone this long without a request is signed out. 0 is the default and disables it, so a long scan is never interrupted by a sign-in prompt.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" id="security_session_idle_minutes"
                           name="security.session_idle_minutes"
                           min="<?= ViewEscape::escape($sessionIdleBounds['min']) ?>"
                           max="<?= ViewEscape::escape($sessionIdleBounds['max']) ?>"
                           value="<?= ViewEscape::escape($sessionIdleMinutes) ?>"
                           inputmode="numeric" autocomplete="off">
                    <?= SettingsUnitChip::html('minutes') ?>
                </div>
            </div>
        </div>

        <div class="settings-row" id="row-session-max-age">
            <div class="settings-row-key">
                <strong>Maximum Session Age</strong>
                <span class="settings-row-desc">A session is signed out this long after it signed in, however busy it has been, which bounds how long a stolen cookie is worth having. 0 is the default and disables it.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" id="security_session_max_age_days"
                           name="security.session_max_age_days"
                           min="<?= ViewEscape::escape($sessionMaxAgeBounds['min']) ?>"
                           max="<?= ViewEscape::escape($sessionMaxAgeBounds['max']) ?>"
                           value="<?= ViewEscape::escape($sessionMaxAgeDays) ?>"
                           inputmode="numeric" autocomplete="off">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row" id="row-remember-me">
            <div class="settings-row-key">
                <strong>Remember Me Duration</strong>
                <span class="settings-row-desc">A session started with <span class="option-name">Remember Me</span> on the sign-in page ends this long after the sign-in, or sooner under the two limits above. A change applies from the next sign-in.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" id="security_remember_me_days"
                           name="security.remember_me_days"
                           min="<?= ViewEscape::escape($rememberMeBounds['min']) ?>"
                           max="<?= ViewEscape::escape($rememberMeBounds['max']) ?>"
                           value="<?= ViewEscape::escape($rememberMeDays) ?>"
                           inputmode="numeric" autocomplete="off">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

    </div>
</section>
