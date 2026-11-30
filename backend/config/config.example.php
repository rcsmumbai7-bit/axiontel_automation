<?php
// Copy to config.php OUTSIDE the web root and fill in. Never commit config.php.
return [
    'env' => 'production',                       // 'local' disables Secure cookies and the HTTPS requirement
    'app_url' => 'https://automation.axiontel.co',
    'allowed_origins' => ['https://automation.axiontel.co'],
    'app_key' => '',                             // php -r "echo base64_encode(random_bytes(32));"  Losing it makes stored tokens unreadable.
    'db' => ['host' => 'localhost', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => ''],
    // 'smtp' (recommended) or 'mail' (PHP mail()). 'log' only writes files to storage/mail and is for development. Test: php bin/test_mail.php you@example.com
    'mail' => ['driver' => 'smtp', 'from' => 'no-reply@axiontel.co', 'smtp' => ['host' => 'smtp.hostinger.com', 'port' => 465, 'user' => 'no-reply@axiontel.co', 'pass' => '']],
    'meta' => [                                  // a .env file beside this one overrides these; see .env.example
        'app_id' => '', 'app_secret' => '', 'verify_token' => '', 'config_id' => '',
        'access_token' => '', 'phone_number_id' => '', 'waba_id' => '', // optional: the operator's own account
        'graph_version' => 'v26.0',              // https://developers.facebook.com/docs/graph-api/changelog/versions
        'graph_base' => 'https://graph.facebook.com',
    ],
    'worker_seconds' => 50,                      // one cron worker polls the queue this long; 0 = one pass
    'campaign_batch' => 100,                     // recipients queued per pass
];
