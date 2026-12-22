<?php
declare(strict_types=1);

/**
 * The two dialogs of the Watch History section on Settings → Backups, empty until one opens.
 * `app/settings-watch-history` loads each one's content when it opens it. The layout draws them
 * on every page, because Edit Options on a dry run of Restore Watch History opens the Restore
 * dialog wherever its Task Monitor is.
 */
?>
<div id="watch-history-save-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="watch-history-save-title"></div>
</div>
<div id="watch-history-restore-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="watch-history-restore-title"></div>
</div>
