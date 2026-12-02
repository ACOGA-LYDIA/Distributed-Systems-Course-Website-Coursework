<?php
declare(strict_types=1);

define('DB_HOST', getenv('PLS_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('PLS_DB_PORT') ?: '3306');
define('DB_NAME', getenv('PLS_DB_NAME') ?: 'permitting_licensing');
define('DB_USER', getenv('PLS_DB_USER') ?: 'root');
define('DB_PASS', getenv('PLS_DB_PASS') ?: '');

