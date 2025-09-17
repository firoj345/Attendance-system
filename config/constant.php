<?php


define('MAX_BREAK_HOUR_TIMESTAMP',  1*60*60); // 1 hr
define('HOST_URL',  env('SESSION_DOMAIN'));
define('NO_REPLY_EMAIL',  env('NO_REPLY_EMAIL')??'noreply@klizos.com');
define('AUTO_LOGOUT_EMAIL',  env('AUTO_LOGOUT_EMAIL')??'autologout-notification@klizos.com');

define('MAX_TIME_FOR_NEW_SESSION_TIMESTAMP', 12*60*60);

return [
    'host' => env('HOST', 'default-host-value'),
];
