<?php
/**
 * doctor_auth.php
 * Handles authentication for Doctor accounts.
 *
 * POST ?action=signup  — create a new doctor account
 * POST ?action=login   — authenticate and return doctor record
 *
 * Doctors are stored in a separate `doctors` table, never mixed with patients.
 */

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");

require_once "config.php";

$action = $_GET['action'] ?? '';
$body   = json_decode(file_get_contents("php://input"), true) ?? [];

// ── helper ───────────────────────────────────────────────────────────────────
function respond_doc(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

// ── SIGN UP ──────────────────────────────────────────────────────────────────
if ($action === 'signup') {
    $name           = trim($body['name']           ?? '');
    $email          = trim($body['email']          ?? '');
    $password       = trim($body['password']       ?? '');
    $phone          = trim($body['phone']          ?? '');
    $specialization = trim($body['specialization'] ?? 'General Practitioner');
    $licence        = trim($body['licence_number'] ?? '');
    $hospital       = trim($body['hospital']       ?? '');

    // Validation
    if (!$name || !$email || !$password || !$phone || !$licence) {
        respond_doc(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond_doc(['success' => false, 'message' => 'Invalid email address.'], 400);
    }
    if (strlen($password) < 6) {
        respond_doc(['success' => false, 'message' => 'Password must be at least 6 characters.'], 400);
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO doctors (name, email, password_hash, phone, specialization, licence_number, hospital)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$name, $email, $hash, $phone, $specialization, $licence, $hospital]);
        $id = $pdo->lastInsertId();

        respond_doc([
            'success' => true,
            'message' => 'Doctor account created.',
            'doctor'  => [
                'id'             => $id,
                'name'           => $name,
                'email'          => $email,
                'phone'          => $phone,
                'specialization' => $specialization,
                'hospital'       => $hospital,
            ],
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            respond_doc(['success' => false, 'message' => 'An account with this email already exists.'], 409);
        }
        respond_doc(['success' => false, 'message' => 'Could not create account. Please try again.'], 500);
    }
}

// ── LOGIN ─────────────────────────────────────────────────────────────────────
if ($action === 'login') {
    $email    = trim($body['email']    ?? '');
    $password = trim($body['password'] ?? '');

    if (!$email || !$password) {
        respond_doc(['success' => false, 'message' => 'Email and password are required.'], 400);
    }

    $stmt = $pdo->prepare(
        "SELECT id, name, email, phone, specialization, hospital, password_hash
         FROM doctors WHERE email = ?"
    );
    $stmt->execute([$email]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc || !password_verify($password, $doc['password_hash'])) {
        respond_doc(['success' => false, 'message' => 'Incorrect email or password.'], 401);
    }

    unset($doc['password_hash']); // never send hash to client

    respond_doc([
        'success' => true,
        'message' => 'Login successful.',
        'doctor'  => $doc,
    ]);
}

respond_doc(['success' => false, 'message' => 'Unknown action.'], 400);