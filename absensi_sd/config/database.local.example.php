<?php
declare(strict_types=1);

/*
 * Salin menjadi absensi_sd/config/database.local.php di server jika environment variable
 * ABSENSI_DB_* belum disetel pada panel hosting. Jangan pernah commit database.local.php ke Git.
 */

return [
    'host'     => 'localhost',
    'database' => 'YOUR_ABSENSI_DB_NAME',
    'username' => 'YOUR_ABSENSI_DB_USER',
    'password' => 'YOUR_ABSENSI_DB_PASSWORD',
];
