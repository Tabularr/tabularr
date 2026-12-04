<?php

declare(strict_types=1);

?>
<script>
    // Returns the length the payload has once its block comments are gone.
    function measure(text) {
        return text.replace(/\/\*[\s\S]*?\*\//g, ' ').length;
    }
</script>
