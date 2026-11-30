<?php
// GitHub Actions only. Every value is made up and the database is thrown away after the run.
return ['env' => 'local', 'app_url' => 'http://localhost:8095', 'allowed_origins' => ['http://localhost:8095'], 'app_key' => base64_encode(str_repeat('k', 32)),
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'axiontel_test', 'user' => 'root', 'pass' => 'ci'], 'mail' => ['driver' => 'log', 'from' => 'x@example.com'],
    'meta' => ['app_id' => '111', 'app_secret' => 'shh', 'verify_token' => 'vt', 'config_id' => '', 'graph_version' => 'v26.0', 'graph_base' => 'http://127.0.0.1:8098'], 'worker_seconds' => 0, 'campaign_batch' => 100];
