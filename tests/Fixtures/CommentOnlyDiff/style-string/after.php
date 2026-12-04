<?php

declare(strict_types=1);

?>
<style>
    /* Single source of truth: MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX.
       CSS files use var(--table-row-height) instead of a hard-coded pixel value. */
    :root {
        --table-row-height: <?= 28 ?>px;
        --table-row-marker: "/* still not a comment */";
        --table-row-quote: "a \" b";
    }
</style>
