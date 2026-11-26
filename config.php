<?php
/**
 * Local XAMPP settings. Change credentials on a deployed server.
 * Import database.sql in phpMyAdmin before opening the app.
 */
return [
    'db_host' => getenv('MASSIFY_DB_HOST') ?: '127.0.0.1',
    'db_port' => getenv('MASSIFY_DB_PORT') ?: '3306',
    'db_name' => getenv('MASSIFY_DB_NAME') ?: 'misa_proof',
    'db_user' => getenv('MASSIFY_DB_USER') ?: 'root',
    'db_pass' => getenv('MASSIFY_DB_PASS') !== false ? getenv('MASSIFY_DB_PASS') : '',
    'timezone' => 'Asia/Manila',
    'require_https' => getenv('MASSIFY_REQUIRE_HTTPS') === '1',
    'app_name' => 'Massify',
    'academic_year' => '2026–2027',
];
