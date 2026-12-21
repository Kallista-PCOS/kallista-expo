<?php
// ─── db_connection.php ───────────────────────────────────────────────────────
// Thin shim: mock_checkout.php was written expecting `require_once
// 'db_connection.php'` to hand it a ready `$pdo`. Rather than duplicating
// DB credentials/connection logic in a second place, this just borrows the
// same getDB() the rest of the backend already uses from config.php.

require_once __DIR__ . '/config.php';

$pdo = getDB();
