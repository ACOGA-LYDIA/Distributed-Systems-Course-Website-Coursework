<?php
require_once __DIR__ . '/functions.php';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Database setup | CivicPermit</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="setup-body"><main class="setup-card"><a class="brand setup-brand" href="index.php"><span class="brand-mark">C</span><span>Civic<span class="brand-light">Permit</span></span></a><span class="eyebrow">GETTING STARTED</span><h1>Connect your database</h1><p class="muted">CivicPermit couldn't connect to the configured MySQL database. Create the database tables, then refresh this page.</p>
    <ol class="setup-steps"><li><span>1</span><div><strong>Start MySQL in XAMPP</strong><p>Open the XAMPP Control Panel and start the MySQL service.</p></div></li><li><span>2</span><div><strong>Import the database schema</strong><p>In phpMyAdmin, select <strong>Import</strong> and choose <code>database/schema.sql</code> from this project.</p></div></li><li><span>3</span><div><strong>Check your connection settings</strong><p>Defaults are database <code>permitting_licensing</code>, user <code>root</code>, and no password. Override with <code>PLS_DB_HOST</code>, <code>PLS_DB_PORT</code>, <code>PLS_DB_NAME</code>, <code>PLS_DB_USER</code>, and <code>PLS_DB_PASS</code>.</p></div></li></ol>
    <details class="error-detail"><summary>Connection details</summary><code><?= htmlspecialchars($dbError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></code></details><a class="button button-primary button-wide" href="index.php">Try again <span>→</span></a>
</main></body></html>

