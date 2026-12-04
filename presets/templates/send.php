<?php

declare(strict_types=1);

use Site\View\Html;

/**
 * Send to My Tabularr, which `preset.php` and `collection.php` require: a button and the box that asks for the
 * visitor's own Tabularr. `presets.js` keeps the address in the browser and opens `<address>/presets/import/<path>`.
 *
 * @var string $sendPath What follows /presets/import/ in the app: a preset's id, or collection/ and a collection's.
 * @var string $sendName  What is sent, as the box names it.
 * @var string $sendLabel The button's name.
 */
?>
            <span class="ps-send-anchor">
                <button class="btn" type="button" data-send-open aria-expanded="false" aria-controls="ps-send" hidden><?= Html::e($sendLabel) ?></button>
                <div class="ps-send" id="ps-send" role="dialog" aria-label="Send to My Tabularr" data-send="<?= Html::e($sendPath) ?>" hidden>
                    <b>Send to My Tabularr</b>
                    <label for="ps-send-address">Your Tabularr’s address</label>
                    <input id="ps-send-address" type="url" placeholder="http://192.168.1.20:7676" autocomplete="off" spellcheck="false">
                    <p class="ps-send-problem" role="alert" hidden></p>
                    <p>Opens <?= Html::e($sendName) ?> in your Tabularr, which asks for it itself and shows it before saving. The address stays in this browser. The website never sees it.</p>
                    <div class="ps-row"><button class="btn primary small" type="button" data-send-go>Send</button><button class="ps-text-btn" type="button" data-send-forget>Forget this address</button></div>
                </div>
            </span>
