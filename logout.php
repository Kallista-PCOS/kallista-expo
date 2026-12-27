<?php
// logout.php
session_start();

// 1. Unset all session variables
session_unset();

// 2. Destroy the session cookie parameters on the server
session_destroy();

// 3. Clear the browser cookie if it exists
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// 4. Redirect back to the secure login hub
header("Location: login.php");
exit;