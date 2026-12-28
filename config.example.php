<?php
// Copy to config.local.php on the server (ignored by git)
return [
    'db_host' => '127.0.0.1',
    'db_name' => 'nxir360_connect',
    'db_user' => 'nxir_api',
    'db_pass' => 'CHANGE_ME',
    'allowed_origins' => [
        'https://your-frontend-domain.com',
    ],
];
