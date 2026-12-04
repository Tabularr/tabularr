<?php

declare(strict_types=1);

?>
<div id="panel"></div>
<script>
    // Two small quality-of-life touches, inline rather than a module because the whole
    // point of this page is that it pulls no module graph.
    document.addEventListener('DOMContentLoaded', function () {
        var panel = document.getElementById('panel');

        if (panel) {
            panel.textContent = 'ready';
        }
    });
</script>
