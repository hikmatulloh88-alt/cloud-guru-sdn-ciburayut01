<?php
declare(strict_types=1);

/*
 * Salin menjadi config/database.local.php di server jika environment variable
 * CLOUD_DB_* belum disetel pada panel hosting. Jangan pernah commit database.local.php ke Git.
 */

return [
    'host'     => 'localhost',
    'database' => 'YOUR_CLOUD_DB_NAME',
    'username' => 'YOUR_CLOUD_DB_USER',
    'password' => 'YOUR_CLOUD_DB_PASSWORD',
];
