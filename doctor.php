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
            u.is_subscribed, u.subscription_end_date,
            (SELECT COUNT(*) FROM period_logs pl WHERE pl.user_id = u.id) AS period_count,
            (SELECT COUNT(*) FROM symptom_logs sl WHERE sl.user_id = u.id
               AND (sl.symptoms != '[]' OR sl.mood != '[]')) AS symptom_count
         FROM users u
         ORDER BY u.id"
    );
    $patients = $stmt->fetchAll();

    // Same "active" rule as subscription.php's status check — is_subscribed=1
    // AND the subscription hasn't actually expired yet (so an unrenewed
    // mock subscription correctly shows as Free once its month is up,
    // even if nothing has run to flip the flag back to 0 yet).
    foreach ($patients as &$p) {
        $p['is_subscribed'] = (int)$p['is_subscribed'] === 1
            && (empty($p['subscription_end_date']) || strtotime($p['subscription_end_date']) >= time());
    }
    unset($p);

    respond(["success" => true, "patients" => $patients]);
}

/* ── GET FULL PATIENT DATA ── */
if ($action === "get_patient") {
    $uid = intval($body["user_id"] ?? 0);
    if (!$uid) { respond(["success" => false, "message" => "user_id required"], 400); }

    $stmt = $pdo->prepare("SELECT id, email, age, cycle_type, cycle_length, period_duration, goals, is_subscribed, subscription_end_date FROM users WHERE id=?");
    $stmt->execute([$uid]);
    $patient = $stmt->fetch();
    if (!$patient) { respond(["success" => false, "message" => "Patient not found"], 404); }

    // Same "active" rule as subscription.php's status check and list_patients above.
    $patient['is_subscribed'] = (int)$patient['is_subscribed'] === 1
        && (empty($patient['subscription_end_date']) || strtotime($patient['subscription_end_date']) >= time());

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
    $stmt = $pdo->prepare("SELECT note, recommended_meal_plan, updated_at FROM doctor_notes WHERE patient_id=? AND doctor_id=? LIMIT 1");
    $stmt->execute([$uid, $doctor_id]);
    $note = $stmt->fetch();
    $patient["doctor_note"] = $note ? $note["note"] : "";
    $patient["recommended_meal_plan"] = $note ? ($note["recommended_meal_plan"] ?? "") : "";

    $patient["goals"] = json_decode($patient["goals"] ?? "[]", true);

    respond(["success" => true, "patient" => $patient]);
}

/* ── SAVE DOCTOR NOTE / PATIENT FEEDBACK ── */
if ($action === "save_note") {
    $uid  = intval($body["user_id"] ?? 0);
    $note = trim($body["note"] ?? "");

    // Must match one of the audience names in mealPlans.js (PCOS Management /
    // Teens with PCOS / Trying to Conceive (TTC)), or be empty for "no
    // recommendation". Validated here so a typo on the frontend can't
    // silently store a recommendation the app won't recognize.
    $validMealPlans = ["PCOS Management", "Teens with PCOS", "Trying to Conceive (TTC)"];
    $recommendedMealPlan = trim($body["recommended_meal_plan"] ?? "");
    if ($recommendedMealPlan !== "" && !in_array($recommendedMealPlan, $validMealPlans, true)) {
        respond(["success" => false, "message" => "Invalid recommended_meal_plan value."], 400);
    }

    if (!$uid) { respond(["success" => false, "message" => "user_id required"], 400); }

    $stmt = $pdo->prepare(
        "INSERT INTO doctor_notes (patient_id, doctor_id, note, recommended_meal_plan)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           note = VALUES(note),
           recommended_meal_plan = VALUES(recommended_meal_plan),
           updated_at = CURRENT_TIMESTAMP"
    );
    $stmt->execute([$uid, $doctor_id, $note, $recommendedMealPlan ?: null]);

    respond(["success" => true, "message" => "Feedback saved successfully."]);
}

/* ── EXPORT REPORT ── */
if ($action === "export_report") {
    $uid = intval($body["user_id"] ?? 0);
    if (!$uid) { respond(["success" => false, "message" => "user_id required"], 400); }

    $stmt = $pdo->prepare("SELECT id, email, age, cycle_type, cycle_length, period_duration, goals, is_subscribed, subscription_end_date FROM users WHERE id=?");
    $stmt->execute([$uid]);
    $patient = $stmt->fetch();

    $planActive = (int)($patient['is_subscribed'] ?? 0) === 1
        && (empty($patient['subscription_end_date']) || strtotime($patient['subscription_end_date']) >= time());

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
        "Plan:            " . ($planActive ? "Premium" : "Free"),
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