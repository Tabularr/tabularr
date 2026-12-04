<?php

declare(strict_types=1);

?>
<script>
    // The endpoint is absolute, so a page served under a sub-path still reaches it.
    var endpoint = 'https://example.test//api/v1/status';

    fetch(endpoint).then(function (response) {
        return response.json();
    });
</script>
