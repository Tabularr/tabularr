<?php

declare(strict_types=1);

?>
<script type="application/json" id="panel-config">
    {"label": "https://example.test//still-not-a-comment", "rows": 3}
</script>
<script type="module">
    // Reads the configuration the server rendered above, because a module cannot be
    // handed a value any other way without an inline script the page would have to trust.
    const config = JSON.parse(document.getElementById('panel-config').textContent);

    document.title = config.label;
</script>
