<?php

declare(strict_types=1);

?>
<div id="panel"></div>
<script>
    // Fills the panel once the document is parsed.
    //
    // The code is inline because this page loads no module graph.
    document.addEventListener('DOMContentLoaded', function () {
        var panel = document.getElementById('panel');

        if (panel) {
            panel.textContent = 'ready';
        }
    });
</script>
