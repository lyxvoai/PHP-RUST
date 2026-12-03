<?php

declare(strict_types=1);

use Lyxvo\Config\Env;

// Lyxvo Realtime: chat, presence, live location, calls and push.
// Create an app at https://lyxvo.ai/studio/realtime/ to get these values.
return [
    'app_id' => Env::string('LYXVO_REALTIME_APP_ID'),
    'secret' => Env::string('LYXVO_REALTIME_SECRET'),
    'webhook_secret' => Env::string('LYXVO_REALTIME_WEBHOOK_SECRET'),
];
