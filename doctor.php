<?php
/**
 * doctor.php — Doctor Portal API
 */

require_once "config.php";

session_start();

$pdo    = getDB();
$body   = getBody();
$action = $body["action"] ?? "";

// SECURITY FIX: doctor_id must come ONLY from the logged-in session, never
// from the request body. The previous version trusted a client-supplied
// doctor_id as a fallback, which meant anyone — including a non-subscribed
// patient, or any anonymous caller — could pass any doctor_id + any
// patient's user_id and pull that patient's full data, including the
// doctor's complete notes/feedback, completely bypassing the app's
// subscription paywall (and the doctor's own access control).
$doctor_id = intval($_SESSION['doctor_id'] ?? 0);

if (!$doctor_id) {
    respond(["success" => false, "message" => "Unauthorized. Please log in as a doctor."], 401);
}

/* ── LIST PATIENTS ── */
if ($action === "list_patients") {
    $stmt = $pdo->query(
        "SELECT
            u.id, u.email, u.age, u.cycle_type, u.cycle_length, u.period_duration, u.created_at,
            (SELECT COUNT(*) FROM period_logs pl WHERE pl.user_id = u.id) AS period_count,
            (SELECT COUNT(*) FROM symptom_logs sl WHERE sl.user_id = u.id
               AND (sl.symptoms != '[]' OR sl.mood != '[]')) AS symptom_count
         FROM users u
         ORDER BY u.id"
    );
    respond(["success" => true, "patients" => $stmt->fetchAll()]);
}

/* ── GET FULL PATIENT DATA ── */
if ($action === "get_patient") {
    $uid = intval($body["user_id"] ?? 0);
    if (!$uid) { respond(["success" => false, "message" => "user_id required"], 400); }

    $stmt = $pdo->prepare("SELECT id, email, age, cycle_type, cycle_length, period_duration, goals FROM users WHERE id=?");
    $stmt->execute([$uid]);
    $patient = $stmt->fetch();
    if (!$patient) { respond(["success" => false, "message" => "Patient not found"], 404); }

    // Period logs
    $stmt = $pdo->prepare("SELECT period_start, flow_level, notes FROM period_logs WHERE user_id=? ORDER BY period_start");
    $stmt->execute([$uid]);
    $patient["period_logs"] = $stmt->fetchAll();

    // Symptom logs
    $stmt = $pdo->prepare("SELECT log_date, symptoms, mood, notes FROM symptom_logs WHERE user_id=? ORDER BY log_date");
    $stmt->execute([$uid]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r["symptoms"] = json_decode($r["symptoms"] ?? "[]", true);
        $r["mood"]     = json_decode($r["mood"]     ?? "[]", true);
    }
    $patient["symptom_logs"] = $rows;

    // Doctor Note / Patient Feedback
    $stmt = $pdo->prepare("SELECT note, updated_at FROM doctor_notes WHERE patient_id=? AND doctor_id=? LIMIT 1");
    $stmt->execute([$uid, $doctor_id]);
    $note = $stmt->fetch();
    $patient["doctor_note"] = $note ? $note["note"] : "";

    $patient["goals"] = json_decode($patient["goals"] ?? "[]", true);

    respond(["success" => true, "patient" => $patient]);
}

/* ── SAVE DOCTOR NOTE / PATIENT FEEDBACK ── */
if ($action === "save_note") {
    $uid  = intval($body["user_id"] ?? 0);
    $note = trim($body["note"] ?? "");

    if (!$uid) { respond(["success" => false, "message" => "user_id required"], 400); }

    $stmt = $pdo->prepare(
        "INSERT INTO doctor_notes (patient_id, doctor_id, note)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE note=VALUES(note), updated_at=CURRENT_TIMESTAMP"
    );
    $stmt->execute([$uid, $doctor_id, $note]);

    respond(["success" => true, "message" => "Feedback saved successfully."]);
}

/* ── EXPORT REPORT ── */
if ($action === "export_report") {
    $uid = intval($body["user_id"] ?? 0);
    if (!$uid) { respond(["success" => false, "message" => "user_id required"], 400); }

    $stmt = $pdo->prepare("SELECT id, email, age, cycle_type, cycle_length, period_duration, goals FROM users WHERE id=?");
    $stmt->execute([$uid]);
    $patient = $stmt->fetch();

    $stmt = $pdo->prepare("SELECT period_start, flow_level, notes FROM period_logs WHERE user_id=? ORDER BY period_start");
    $stmt->execute([$uid]);
    $periodLogs = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT log_date, symptoms, mood, notes FROM symptom_logs WHERE user_id=? ORDER BY log_date");
    $stmt->execute([$uid]);
    $symptomLogs = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT note FROM doctor_notes WHERE patient_id=? AND doctor_id=? LIMIT 1");
    $stmt->execute([$uid, $doctor_id]);
    $docNote = $stmt->fetchColumn() ?: "(No notes recorded)";

    $goals = json_decode($patient["goals"] ?? "[]", true);

    $lines = [
        "KALLISTA HEALTH REPORT",
        "Generated: " . date("d F Y"),
        "",
        "PATIENT INFORMATION",
        "Email:           " . $patient["email"],
        "Age:             " . $patient["age"],
        "Cycle Type:      " . $patient["cycle_type"],
        "Cycle Length:    " . $patient["cycle_length"] . " days",
        "Period Duration: " . $patient["period_duration"] . " days",
        "Goals:           " . implode(", ", $goals),
        "",
        "MENSTRUAL TREND SUMMARY",
    ];
    foreach ($periodLogs as $l) {
        $lines[] = "  {$l['period_start']}  Flow: {$l['flow_level']}" . ($l["notes"] ? "  Notes: {$l['notes']}" : "");
    }
    $lines[] = "";
    $lines[] = "SYMPTOM HISTORY";
    foreach ($symptomLogs as $l) {
        $syms = implode(", ", json_decode($l["symptoms"] ?? "[]", true));
        $moods = implode(", ", json_decode($l["mood"] ?? "[]", true));
        $lines[] = "  {$l['log_date']}  Symptoms: " . ($syms ?: "None") . "  Mood: " . ($moods ?: "None") . ($l["notes"] ? "  Notes: {$l['notes']}" : "");
    }
    $lines[] = "";
    $lines[] = "DOCTOR'S NOTES / FEEDBACK";
    $lines[] = $docNote;
    $lines[] = "";
    $lines[] = str_repeat("-", 50);
    $lines[] = "Kallista Women's Health App  |  Confidential";

    $report = implode("\n", $lines);

    respond([
        "success"  => true,
        "filename" => "kallista_report_patient_{$uid}.txt",
        "content"  => base64_encode($report),
    ]);
}

respond(["success" => false, "message" => "Unknown action"], 400);