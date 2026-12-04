<?php

declare(strict_types=1);

?>
<script>
    // Strips the block comments before the payload is measured.
    function measure(text) {
        return text.replace(/\/\*[\s\S]*?\*\//g, ' ').length;
    }
</script>
