<?php

return [

    // Only set in the "workload" container, which has its own database,
    // Redis databases and a mock upstream.
    'enabled' => (bool) env('WORKLOAD', false),

];
