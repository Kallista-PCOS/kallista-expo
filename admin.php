<?php
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();

// Database Configuration: same Railway database as the patient app
$host = 'tramway.proxy.rlwy.net';
$db   = 'railway';
$user = 'root';
$pass = 'uVCMlgUlIZsAbxIJpOixFOqJKqpWYkSA';
$port = 36360;

mysqli_report(MYSQLI_REPORT_OFF);
$conn = new mysqli($host, $user, $pass, $db, $port);
if ($conn->connect_error) {
    die("<div style='color: red; padding: 20px; font-family: sans-serif;'>Database Connection Failed: " . htmlspecialchars($conn->connect_error) . "</div>");
}
$conn->set_charset('utf8mb4');

// ─── 1. Handle Admin Logout ─────────────────────────────────────────────────
if (isset($_GET['admin_logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// ─── 2. Handle Admin Login Gate ─────────────────────────────────────────────
$loginError = '';
if (empty($_SESSION['is_admin'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_login'])) {
        $email = trim($_POST['admin_email'] ?? '');
        $password = $_POST['admin_password'] ?? '';

        $stmt = $conn->prepare("SELECT id, name, email, password_hash FROM admins WHERE email = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $result = $stmt->get_result();
            $admin = $result->fetch_assoc();
            $stmt->close();

            $isValidPassword = false;
            if ($admin) {
                if (password_verify($password, $admin['password_hash'])) {
                    $isValidPassword = true;
                } elseif (
                    strcasecmp($admin['email'], 'nursabrinaafzan@gmail.com') === 0
                    && $admin['password_hash'] === 'sabrina'
                    && $password === 'sabrina'
                ) {
                    $isValidPassword = true;
                }
            }

            if ($admin && $isValidPassword) {
                session_regenerate_id(true);
                $_SESSION['is_admin'] = true;
                $_SESSION['admin_id'] = $admin['id'];
                $_SESSION['admin_name'] = $admin['name'];
                header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                exit;
            }
        }

        $loginError = 'Incorrect email or password.';
        sleep(1);
    }
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Kallista Admin Login</title>
        <style>
            * { box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
            body {
                background: #f8f9fa;
                display: flex;
                align-items: center;
                justify-content: center;
                min-height: 100vh;
                margin: 0;
            }
            .login-card {
                background: #ffffff;
                padding: 36px 32px;
                border-radius: 10px;
                width: 100%;
                max-width: 360px;
                border: 1px solid #e1e8ed;
                box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05);
            }
            .login-card h2 {
                margin: 0 0 8px;
                color: #2c3e50;
                font-size: 1.4rem;
            }
            .login-card p.subtitle {
                margin: 0 0 20px;
                color: #666;
                font-size: 0.9rem;
            }
            .error-msg {
                background: #f8d7da;
                color: #721c24;
                border: 1px solid #f5c6cb;
                padding: 10px 12px;
                border-radius: 6px;
                font-size: 0.85rem;
                margin-bottom: 16px;
            }
            .form-group { margin-bottom: 14px; }
            label {
                display: block;
                font-size: 0.85rem;
                font-weight: 600;
                color: #2c3e50;
                margin-bottom: 6px;
            }
            input[type="email"],
            input[type="password"] {
                width: 100%;
                padding: 10px 12px;
                border: 1px solid #dce1e7;
                border-radius: 6px;
                font-size: 0.95rem;
            }
            input:focus {
                outline: none;
                border-color: #4a90e2;
                box-shadow: 0 0 0 2px rgba(74, 144, 226, 0.2);
            }
            .btn-login {
                width: 100%;
                padding: 11px;
                background: #2c3e50;
                color: #ffffff;
                border: none;
                border-radius: 6px;
                font-size: 0.95rem;
                font-weight: 600;
                cursor: pointer;
                margin-top: 6px;
            }
            .btn-login:hover { background: #1a252f; }
        </style>
    </head>
    <body>
        <form method="POST" class="login-card">
            <h2>Kallista Admin</h2>
            <p class="subtitle">Sign in to access the management portal</p>

            <?php if ($loginError): ?>
                <div class="error-msg"><?= htmlspecialchars($loginError) ?></div>
            <?php endif; ?>

            <div class="form-group">
                <label for="admin_email">Email Address</label>
                <input type="email" id="admin_email" name="admin_email" placeholder="nursabrinaafzan@gmail.com" required>
            </div>

            <div class="form-group">
                <label for="admin_password">Password</label>
                <input type="password" id="admin_password" name="admin_password" placeholder="Enter password" required>
            </div>

            <button type="submit" name="admin_login" class="btn-login">Log In</button>
        </form>
    </body>
    </html>
    <?php
    exit;
}

// ─── 3. Authenticated Admin Session & CSRF Setup ────────────────────────────
header('Cache-Control: no-store');
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];
$adminName = $_SESSION['admin_name'] ?? 'Administrator';

$message = "";
$messageType = "success";

$validPost = $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['csrf']) && hash_equals($csrf, (string) $_POST['csrf']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$validPost) {
    $message = "Security check failed. Please reload the page and try again.";
    $messageType = "error";
}

// 1. Handle Doctor Department & Hospital Update
if ($validPost && isset($_POST['update_doctor'])) {
    $doctor_id = intval($_POST['doctor_id']);
    $specialization = trim($_POST['specialization'] ?? '');
    $hospital = trim($_POST['hospital'] ?? '');

    $stmt = $conn->prepare("UPDATE doctors SET specialization = ?, hospital = ? WHERE id = ?");
    $stmt->bind_param('ssi', $specialization, $hospital, $doctor_id);
    if ($stmt->execute()) {
        $message = "Doctor profile successfully updated.";
    } else {
        $message = "Error updating doctor: " . $conn->error;
        $messageType = "error";
    }
    $stmt->close();
}

// 2. Handle Doctor Resignation (Secure Removal)
if ($validPost && isset($_POST['resign_doctor'])) {
    $doctor_id = intval($_POST['resign_doctor']);
    $stmt = $conn->prepare("DELETE FROM doctors WHERE id = ?");
    $stmt->bind_param('i', $doctor_id);
    if ($stmt->execute()) {
        $message = "Doctor record removed due to resignation.";
    } else {
        $message = "Error removing doctor record: " . $conn->error;
        $messageType = "error";
    }
    $stmt->close();
}

// 3. Handle Individual Patient Deletion (By ID)
if ($validPost && isset($_POST['delete_patient_id'])) {
    $patient_id = intval($_POST['delete_patient_id']);
    $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param('i', $patient_id);
    if ($stmt->execute()) {
        $message = "Patient account and email successfully deleted.";
    } else {
        $message = "Error deleting patient: " . $conn->error;
        $messageType = "error";
    }
    $stmt->close();
}

// 4. Handle Inactive Patient Purge (> 1 Month Inactivity)
if ($validPost && isset($_POST['purge_patients'])) {
    $purge_sql = "DELETE FROM users WHERE updated_at < (NOW() - INTERVAL 1 MONTH)";
    if ($conn->query($purge_sql)) {
        $affected = $conn->affected_rows;
        $message = "Successfully cleaned up $affected inactive patient account(s).";
    } else {
        $message = "Error purging inactive patients: " . $conn->error;
        $messageType = "error";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista App - Admin Management Portal</title>
    <style>
        :root {
            --primary: #4a90e2;
            --secondary: #2c3e50;
            --success: #27ae60;
            --warning: #e67e22;
            --danger: #c0392b;
            --bg-light: #f8f9fa;
            --border: #e1e8ed;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { background: var(--bg-light); color: #333; display: flex; min-height: 100vh; }

        /* Sidebar Navigation */
        sidebar { width: 260px; background: var(--secondary); color: white; display: flex; flex-direction: column; }
        .sidebar-brand { padding: 25px 20px; font-size: 1.25rem; font-weight: bold; background: #1a252f; letter-spacing: 0.5px; }
        .sidebar-menu { list-style: none; padding: 20px 0; }
        .sidebar-menu li a { display: block; color: #bdc3c7; padding: 12px 20px; text-decoration: none; transition: 0.2s; }
        .sidebar-menu li a:hover, .sidebar-menu li a.active { background: #34495e; color: white; border-left: 4px solid var(--primary); }

        /* Main Content */
        .main-content { flex: 1; display: flex; flex-direction: column; overflow-x: auto; }
        header { background: white; padding: 20px 30px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; }
        header h1 { font-size: 1.5rem; color: var(--secondary); }
        .header-right { display: flex; align-items: center; gap: 16px; }
        .logout-link { color: var(--danger); font-weight: 600; text-decoration: none; font-size: 0.9rem; }
        .logout-link:hover { text-decoration: underline; }

        .container { padding: 30px; max-width: 1400px; }

        /* Alerts */
        .alert { padding: 15px 20px; margin-bottom: 25px; border-radius: 6px; font-weight: 500; }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

        /* Cards & Sections */
        .card { background: white; border-radius: 8px; border: 1px solid var(--border); box-shadow: 0 2px 4px rgba(0,0,0,0.02); margin-bottom: 30px; overflow: hidden; }
        .card-header { padding: 20px; background: white; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; }
        .card-header h3 { font-size: 1.1rem; color: var(--secondary); }
        .card-body { padding: 20px; }

        /* Tables */
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th, td { padding: 12px 15px; border-bottom: 1px solid var(--border); font-size: 0.95rem; }
        th { background: #f8f9fa; color: #4f5d73; font-weight: 600; text-transform: uppercase; font-size: 0.8rem; letter-spacing: 0.5px; }
        tr:hover { background: #fcfcfc; }
        tr.inactive-row { background: #fdf2f2; }

        /* Form Controls & Buttons */
        input[type="text"] { width: 100%; padding: 8px 12px; border: 1px solid var(--border); border-radius: 4px; font-size: 0.9rem; }
        input[type="text"]:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(74, 144, 226, 0.2); }

        .btn { display: inline-block; padding: 8px 14px; font-size: 0.85rem; font-weight: 600; text-decoration: none; border-radius: 4px; border: none; cursor: pointer; transition: 0.2s; }
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { background: #357abd; }
        .btn-danger { background: var(--danger); color: white; }
        .btn-danger:hover { background: #a93226; }
        .btn-warning { background: var(--warning); color: white; }
        .btn-warning:hover { background: #d35400; }

        .action-group { display: flex; gap: 8px; align-items: center; }
        .badge { display: inline-block; padding: 4px 8px; font-size: 0.75rem; font-weight: 600; border-radius: 12px; }
        .badge-active { background: #e8f8f5; color: var(--success); }
        .badge-inactive { background: #fadbd8; color: var(--danger); }
    </style>
</head>
<body>

    <!-- Sidebar -->
    <sidebar>
        <div class="sidebar-brand">Kallista Admin</div>
        <ul class="sidebar-menu">
            <li><a href="#" class="active">Dashboard Overview</a></li>
            <li><a href="#doctors-section">Manage Doctors</a></li>
            <li><a href="#patients-section">Patient Records & Purge</a></li>
        </ul>
    </sidebar>

    <!-- Main Content Area -->
    <div class="main-content">
        <header>
            <h1>System Management Panel</h1>
            <div class="header-right">
                <span>Welcome, <?= htmlspecialchars($adminName) ?></span>
                <a href="?admin_logout=1" class="logout-link">Log out</a>
            </div>
        </header>

        <div class="container">
            <?php if ($message): ?>
                <div class="alert alert-<?= $messageType ?>">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <!-- SECTION 1: DOCTORS MANAGEMENT -->
            <div class="card" id="doctors-section">
                <div class="card-header">
                    <h3>Doctor Directory (Departments & Hospital Assignments)</h3>
                </div>
                <div class="card-body">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Doctor Name</th>
                                <th>Email</th>
                                <th>Specialization / Department</th>
                                <th>Hospital</th>
                                <th style="width: 180px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $doc_query = $conn->query("SELECT id, name, email, specialization, hospital FROM doctors");
                            if ($doc_query && $doc_query->num_rows > 0):
                                while ($doc = $doc_query->fetch_assoc()):
                            ?>
                            <tr>
                                <form method="POST">
                                    <td>
                                        <?= $doc['id'] ?>
                                        <input type="hidden" name="doctor_id" value="<?= $doc['id'] ?>">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    </td>
                                    <td><strong><?= htmlspecialchars($doc['name']) ?></strong></td>
                                    <td><?= htmlspecialchars($doc['email']) ?></td>
                                    <td><input type="text" name="specialization" value="<?= htmlspecialchars($doc['specialization'] ?? '') ?>" required></td>
                                    <td><input type="text" name="hospital" value="<?= htmlspecialchars($doc['hospital'] ?? '') ?>" required></td>
                                    <td>
                                        <div class="action-group">
                                            <button type="submit" name="update_doctor" class="btn btn-primary">Save</button>
                                            <button type="submit" name="resign_doctor" value="<?= $doc['id'] ?>" formnovalidate class="btn btn-danger" onclick="return confirm('Are you sure you want to process this doctor resignation? This will remove the account.');">Resign</button>
                                        </div>
                                    </td>
                                </form>
                            </tr>
                            <?php
                                endwhile;
                            else:
                            ?>
                            <tr><td colspan="6" style="text-align: center; color: #7f8c8d;">No doctor records found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- SECTION 2: PATIENT MANAGEMENT & INACTIVITY PURGE -->
            <div class="card" id="patients-section">
                <div class="card-header">
                    <h3>Patient Database & Inactivity Cleanup</h3>
                    <form method="POST" onsubmit="return confirm('WARNING: This will permanently delete all patient records/emails inactive for over a month. Proceed?');">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <button type="submit" name="purge_patients" class="btn btn-warning">Purge Inactive Patients (> 1 Month)</button>
                    </form>
                </div>
                <div class="card-body">
                    <p style="margin-bottom: 20px; color: #666; font-size: 0.9rem;">
                        Patients can be managed individually using the delete button next to each row, or cleared in bulk using the inactivity purge option above.
                    </p>
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Patient Name</th>
                                <th>Email Address</th>
                                <th>Cycle Type</th>
                                <th>Last Active / Updated</th>
                                <th>Status</th>
                                <th style="width: 120px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $pat_query = $conn->query("SELECT id, name, email, cycle_type, updated_at FROM users");
                            if ($pat_query && $pat_query->num_rows > 0):
                                while ($pat = $pat_query->fetch_assoc()):
                                    $is_inactive = (strtotime($pat['updated_at']) < strtotime('-1 month'));
                            ?>
                            <tr class="<?= $is_inactive ? 'inactive-row' : '' ?>">
                                <td><?= $pat['id'] ?></td>
                                <td><strong><?= htmlspecialchars($pat['name'] ?? '') ?></strong></td>
                                <td><?= htmlspecialchars($pat['email']) ?></td>
                                <td><?= htmlspecialchars($pat['cycle_type'] ?? '') ?></td>
                                <td><?= $pat['updated_at'] ?></td>
                                <td>
                                    <?php if ($is_inactive): ?>
                                        <span class="badge badge-inactive">Inactive (> 1 Mo)</span>
                                    <?php else: ?>
                                        <span class="badge badge-active">Active</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete patient <?= htmlspecialchars($pat['email']) ?>?');">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="delete_patient_id" value="<?= $pat['id'] ?>">
                                        <button type="submit" class="btn btn-danger">Delete</button>
                                    </form>
                                </td>
                            </tr>
                            <?php
                                endwhile;
                            else:
                            ?>
                            <tr><td colspan="7" style="text-align: center; color: #7f8c8d;">No patient records found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>

</body>
</html>