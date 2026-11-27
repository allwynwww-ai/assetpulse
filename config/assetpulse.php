<?php

return [
    /*
     | Shared secret for the daily-jobs trigger endpoint (GET/POST /cron/daily).
     | Leave empty to disable the endpoint (404). Send it as the X-Cron-Token header or ?token=.
     */
    'cron_token' => env('CRON_TOKEN'),
];
