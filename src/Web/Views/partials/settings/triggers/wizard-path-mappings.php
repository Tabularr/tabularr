<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * The path mapping editor of the trigger wizard's create-token panel. The wizard renders the
 * panel behind its Create Token toggle, or as the whole of step 2 when no token may fire a
 * trigger, and includes this in whichever it renders. Mappings cannot be added after
 * minting, and a containerized app's token needs them.
 */
?>
<div class="field modal-form-row modal-form-row--full">
    <div class="modal-form-key">
        <span class="modal-form-label">Path Mappings</span>
        <p class="modal-form-desc">Paths from a container or remote host are rewritten before they are matched.</p>
    </div>
    <div class="modal-form-control">
        <div class="path-mapping-columns"><span>The calling app's path</span><span></span><span>Tabularr's path</span></div>
        <div id="wizard-path-mappings" class="path-mapping-rows"></div>
        <div class="settings-tools">
            <button id="wizard-add-mapping" class="btn btn--ghost btn--sm" type="button">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i>
                Add Mapping
            </button>
        </div>
    </div>
</div>
