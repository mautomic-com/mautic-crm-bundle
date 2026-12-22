<?php

declare(strict_types=1);

$file = 'config/local.php';
if (!is_file($file)) {
    fwrite(STDERR, "config/local.php not found: run this from the Mautic root after mautic:install.\n");
    exit(1);
}

$parameters = [];
include $file;

// Used by harness/reset.sh after mautic:install, which rewrites config/local.php: enables the API
// (with basic auth, for API smoke tests) and points the mailer at DDEV's Mailpit. Run from the Mautic root.

$parameters['api_enabled']           = true;
$parameters['api_enable_basic_auth'] = true;
$parameters['mailer_dsn']            = 'smtp://localhost:1025';
$parameters['mailer_from_email']     = 'mautic@ddev.local';
$parameters['mailer_from_name']      = 'DDEV';

file_put_contents($file, "<?php\n\$parameters = ".var_export($parameters, true).";\n");
echo "config/local.php: API and mailer enabled\n";
