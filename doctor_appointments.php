<?php
// doctor_appointments.php (doctor portal)
session_start();
// Stop the browser showing a cached copy of this page after logout (Back button).
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
if (!isset($_SESSION['doctor_id'])) {
    header("Location: login.php");
    exit;
}

require_once 'db.php';

$current_doctor_id = $_SESSION['doctor_id'];
$doctor_name = $_SESSION['doctor_name'];

// Preset reasons a doctor can pick from when declining a request
const DECLINE_REASONS = [
    "Doctor unavailable at that time",
    "Scheduling conflict with another patient",
    "Requires an in-person consultation first",
    "Incomplete or unclear appointment details",
    "Currently not accepting new requests",
    "Other (see note)",
];

$flash_error = null;
$flash_success = null;

// Confirm / decline / complete an appointment, or manage availability blocks
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if (in_array($action, ['confirm', 'decline', 'complete', 'save_feedback'])) {
        $apptId = intval($_POST['appointment_id'] ?? 0);
        $note = trim($_POST['note'] ?? '');

        if ($apptId > 0) {
            if ($action === 'confirm') {
                $newDate = $_POST['appointment_date'] ?? null;
                $newTime = $_POST['appointment_time'] ?? null;

                $conflictStmt = $pdo->prepare("
                    SELECT a.id, u.name AS patient_name
                    FROM appointments a
                    JOIN users u ON u.id = a.patient_id
                    WHERE a.doctor_id = ? AND a.appointment_date = ? AND a.appointment_time = ?
                      AND a.status = 'confirmed' AND a.id != ?
                ");
                $conflictStmt->execute([$current_doctor_id, $newDate, $newTime, $apptId]);
                $conflict = $conflictStmt->fetch();

                $blockStmt = $pdo->prepare("
                    SELECT start_time, end_time FROM doctor_unavailability
                    WHERE doctor_id = ? AND unavailable_date = ?
                ");
                $blockStmt->execute([$current_doctor_id, $newDate]);
                $blocks = $blockStmt->fetchAll();
                $blockedSlot = false;
                foreach ($blocks as $b) {
                    if ($b['start_time'] === null || $b['end_time'] === null) { $blockedSlot = true; break; }
                    if ($newTime >= $b['start_time'] && $newTime < $b['end_time']) { $blockedSlot = true; break; }
                }

                if ($conflict) {
                    $flash_error = "Can't confirm — you already have a confirmed appointment with "
                        . htmlspecialchars($conflict['patient_name']) . " at that date and time. Pick a different slot.";
                } elseif ($blockedSlot) {
                    $flash_error = "Can't confirm — that date/time overlaps with a slot you've marked yourself unavailable for.";
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE appointments
                        SET status = 'confirmed', appointment_date = ?, appointment_time = ?, doctor_response_note = ?
                        WHERE id = ? AND doctor_id = ?
                    ");
                    $stmt->execute([$newDate, $newTime, $note, $apptId, $current_doctor_id]);
                    $flash_success = "Appointment confirmed.";
                }
            } elseif ($action === 'decline') {
                $declineReason = trim($_POST['decline_reason'] ?? '');
                $fullNote = $declineReason && $declineReason !== 'Other (see note)'
                    ? $declineReason . ($note ? " — $note" : '')
                    : ($note ?: "No reason given.");
                $stmt = $pdo->prepare("UPDATE appointments SET status = 'declined', doctor_response_note = ? WHERE id = ? AND doctor_id = ?");
                $stmt->execute([$fullNote, $apptId, $current_doctor_id]);
                $flash_success = "Request declined.";
            } elseif ($action === 'complete') {
                $stmt = $pdo->prepare("UPDATE appointments SET status = 'completed' WHERE id = ? AND doctor_id = ?");
                $stmt->execute([$apptId, $current_doctor_id]);
                $flash_success = "Marked completed.";
            } elseif ($action === 'save_feedback') {
                // Unified single patient feedback note (accessible to all patients)
                $summary  = trim($_POST['feedback_summary'] ?? '');
                $tagsIn   = $_POST['audience_tags'] ?? [];
                $allowedTags = ['PCOS Management', 'Teens with PCOS', 'Trying to Conceive (TTC)'];
                $tags = array_values(array_intersect($tagsIn, $allowedTags));
                $tagsStr = $tags ? implode(',', $tags) : null;

                if ($summary === '') {
                    $flash_error = "Please write visit feedback for the patient.";
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE appointments
                        SET feedback_summary = ?, feedback_audience_tags = ?, feedback_given_at = NOW()
                        WHERE id = ? AND doctor_id = ? AND status = 'completed'
                    ");
                    $stmt->execute([$summary, $tagsStr, $apptId, $current_doctor_id]);
                    $flash_success = $stmt->rowCount() > 0
                        ? "Feedback saved — the patient can now view and download it in the app."
                        : "Could not save feedback for that appointment.";
                }
            }
        }
    } elseif ($action === 'add_unavailability') {
        $date = $_POST['unavailable_date'] ?? '';
        $allDay = isset($_POST['all_day']);
        $startTime = $allDay ? null : ($_POST['start_time'] ?? null);
        $endTime = $allDay ? null : ($_POST['end_time'] ?? null);
        $reason = trim($_POST['reason'] ?? '');

        if ($date) {
            if (!$allDay && (!$startTime || !$endTime || $endTime <= $startTime)) {
                $flash_error = "Please provide a valid start and end time, or mark it as all day.";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO doctor_unavailability (doctor_id, unavailable_date, start_time, end_time, reason)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([$current_doctor_id, $date, $startTime, $endTime, $reason]);
                $flash_success = "Availability updated.";
            }
        } else {
            $flash_error = "Please choose a date.";
        }
    } elseif ($action === 'delete_unavailability') {
        $blockId = intval($_POST['block_id'] ?? 0);
        if ($blockId > 0) {
            $stmt = $pdo->prepare("DELETE FROM doctor_unavailability WHERE id = ? AND doctor_id = ?");
            $stmt->execute([$blockId, $current_doctor_id]);
            $flash_success = "Removed.";
        }
    }

    $qs = [];
    if ($flash_error) $qs['error'] = $flash_error;
    if ($flash_success) $qs['success'] = $flash_success;
    header("Location: doctor_appointments.php" . (count($qs) ? "?" . http_build_query($qs) : ""));
    exit;
}

$flash_error = $_GET['error'] ?? null;
$flash_success = $_GET['success'] ?? null;

$stmt = $pdo->prepare("
    SELECT a.*, u.name AS patient_name, u.email AS patient_email
    FROM appointments a
    JOIN users u ON u.id = a.patient_id
    WHERE a.doctor_id = ?
    ORDER BY
        FIELD(a.status, 'pending', 'confirmed', 'completed', 'declined', 'cancelled'),
        a.appointment_date ASC, a.appointment_time ASC
");
$stmt->execute([$current_doctor_id]);
$appointments = $stmt->fetchAll();

$pending   = array_filter($appointments, fn($a) => $a['status'] === 'pending');
$upcoming  = array_filter($appointments, fn($a) => $a['status'] === 'confirmed');
$completed = array_filter($appointments, fn($a) => $a['status'] === 'completed');
$history   = array_filter($appointments, fn($a) => in_array($a['status'], ['declined', 'cancelled']));

$availStmt = $pdo->prepare("
    SELECT id, unavailable_date, start_time, end_time, reason
    FROM doctor_unavailability
    WHERE doctor_id = ? AND unavailable_date >= CURDATE()
    ORDER BY unavailable_date ASC, start_time ASC
");
$availStmt->execute([$current_doctor_id]);
$unavailability = $availStmt->fetchAll();

function findConflict($pdo, $doctorId, $date, $time, $excludeApptId) {
    $stmt = $pdo->prepare("
        SELECT u.name AS patient_name
        FROM appointments a
        JOIN users u ON u.id = a.patient_id
        WHERE a.doctor_id = ? AND a.appointment_date = ? AND a.appointment_time = ?
          AND a.status = 'confirmed' AND a.id != ?
    ");
    $stmt->execute([$doctorId, $date, $time, $excludeApptId]);
    return $stmt->fetch();
}

function fmtDate($d) { return date("j M Y", strtotime($d)); }
function fmtTime($t) { return date("g:i A", strtotime($t)); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Portal — Appointments</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="text-slate-800 font-sans min-h-screen flex flex-col" style="background-color: #FFEBEC;">

    <header class="shadow-sm px-6 py-4 flex justify-between items-center border-b border-rose-100 bg-white">
        <div>
            <h1 class="text-xl font-bold tracking-tight text-rose-950">Appointments</h1>
            <p class="text-xs text-rose-800/70 font-medium">Manage requests from your patients</p>
        </div>
        <div class="flex items-center gap-3">
            <a href="index.php" class="text-sm font-semibold text-rose-800 hover:underline">← Back to Dashboard</a>
            <a href="logout.php" class="bg-rose-950 text-white text-xs font-semibold px-3 py-1.5 rounded-lg hover:bg-rose-900 transition shadow-sm">Sign Out</a>
        </div>
    </header>

    <main class="flex-1 max-w-5xl w-full mx-auto p-6 space-y-8">

        <?php if ($flash_error): ?>
            <div class="bg-red-50 border border-red-200 text-red-800 text-sm font-semibold rounded-xl p-4">
                ⚠️ <?= htmlspecialchars($flash_error) ?>
            </div>
        <?php endif; ?>
        <?php if ($flash_success): ?>
            <div class="bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm font-semibold rounded-xl p-4">
                ✅ <?= htmlspecialchars($flash_success) ?>
            </div>
        <?php endif; ?>

        <!-- Manage Availability -->
        <section>
            <h2 class="text-sm font-bold text-slate-700 mb-3">Your Availability</h2>
            <div class="bg-white border border-rose-100 rounded-xl p-4 shadow-sm mb-4">
                <p class="text-xs text-slate-500 mb-3">
                    Block off dates or time windows when you're unavailable. Patients will see these
                    as unavailable when booking, and you'll be warned if a request conflicts with them.
                </p>
                <form method="POST" class="flex flex-wrap items-end gap-3" id="availForm">
                    <input type="hidden" name="action" value="add_unavailability">
                    <div>
                        <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Date</label>
                        <input type="date" name="unavailable_date" required class="text-xs p-2 border border-slate-200 rounded-lg">
                    </div>
                    <div class="flex items-center gap-1.5 pb-2">
                        <input type="checkbox" id="allDayCheck" name="all_day" onchange="document.getElementById('timeFields').style.display = this.checked ? 'none' : 'flex'">
                        <label for="allDayCheck" class="text-xs font-semibold text-slate-600">Whole day</label>
                    </div>
                    <div id="timeFields" class="flex items-end gap-3">
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">From</label>
                            <input type="time" name="start_time" class="text-xs p-2 border border-slate-200 rounded-lg">
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">To</label>
                            <input type="time" name="end_time" class="text-xs p-2 border border-slate-200 rounded-lg">
                        </div>
                    </div>
                    <div class="flex-1 min-w-[160px]">
                        <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Reason (optional)</label>
                        <input type="text" name="reason" placeholder="e.g. On leave, conference" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                    </div>
                    <button type="submit" class="bg-rose-950 text-white text-xs font-semibold px-4 py-2 rounded-lg hover:bg-rose-900 transition">Block this time</button>
                </form>
            </div>

            <?php if (empty($unavailability)): ?>
                <div class="bg-white border border-rose-100 rounded-xl p-6 text-center text-sm text-slate-400">
                    No upcoming unavailability set — patients can book any open slot.
                </div>
            <?php else: ?>
                <div class="bg-white border border-rose-100 rounded-xl divide-y divide-slate-100 overflow-hidden">
                    <?php foreach ($unavailability as $b): ?>
                        <div class="p-4 flex justify-between items-center text-sm">
                            <div>
                                <span class="font-semibold text-slate-800"><?= fmtDate($b['unavailable_date']) ?></span>
                                <span class="text-xs text-slate-500 ml-2">
                                    <?= $b['start_time'] ? (fmtTime($b['start_time']) . ' – ' . fmtTime($b['end_time'])) : 'All day' ?>
                                </span>
                                <?php if ($b['reason']): ?>
                                    <span class="text-xs text-slate-400 italic ml-2">"<?= htmlspecialchars($b['reason']) ?>"</span>
                                <?php endif; ?>
                            </div>
                            <form method="POST">
                                <input type="hidden" name="action" value="delete_unavailability">
                                <input type="hidden" name="block_id" value="<?= $b['id'] ?>">
                                <button type="submit" class="text-xs font-semibold text-red-600 hover:underline">Remove</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- Pending requests -->
        <section>
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-sm font-bold text-slate-700">
                    Pending Requests
                    <span id="pendingBadge">
                    <?php if (count($pending)): ?>
                        <span class="ml-1 bg-amber-100 text-amber-800 text-[11px] font-bold px-2 py-0.5 rounded-full"><?= count($pending) ?></span>
                    <?php endif; ?>
                    </span>
                </h2>
                <div class="flex items-center gap-2">
                    <span id="pollStatus" class="text-[11px] text-slate-400">Checking...</span>
                    <button type="button" onclick="pollAppointments()" class="text-[11px] font-semibold text-rose-800 hover:underline bg-transparent border-0 p-0 cursor-pointer">Sync now</button>
                </div>
            </div>

            <div id="pendingList">
            <?php if (empty($pending)): ?>
                <div class="bg-white border border-rose-100 rounded-xl p-6 text-center text-sm text-slate-400">
                    No pending appointment requests.
                </div>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($pending as $a): ?>
                        <?php $conflict = findConflict($pdo, $current_doctor_id, $a['appointment_date'], $a['appointment_time'], $a['id']); ?>
                        <div class="bg-white border <?= $conflict ? 'border-red-300' : 'border-amber-200' ?> rounded-xl p-4 shadow-sm">
                            <div class="flex justify-between items-start mb-2">
                                <div>
                                    <span class="font-bold text-slate-900"><?= htmlspecialchars($a['patient_name']) ?></span>
                                    <span class="text-xs text-slate-400 block"><?= htmlspecialchars($a['patient_email']) ?></span>
                                </div>
                                <span class="text-[11px] font-bold text-amber-700 bg-amber-100 px-2 py-0.5 rounded-full">Pending</span>
                            </div>
                            <p class="text-sm text-slate-600 mb-1">Requested: <strong><?= fmtDate($a['appointment_date']) ?> at <?= fmtTime($a['appointment_time']) ?></strong></p>
                            <?php if ($a['reason']): ?>
                                <p class="text-xs text-slate-500 italic mb-2">"<?= htmlspecialchars($a['reason']) ?>"</p>
                            <?php endif; ?>

                            <?php if ($conflict): ?>
                                <p class="text-xs font-bold text-red-600 bg-red-50 border border-red-200 rounded-lg px-3 py-2 mb-2">
                                    ⚠️ Conflicts with a confirmed appointment for <?= htmlspecialchars($conflict['patient_name']) ?> at this exact time. Change the date/time below before confirming, or decline this request.
                                </p>
                            <?php endif; ?>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3 pt-3 border-t border-slate-100">
                                <!-- CONFIRM panel -->
                                <form method="POST" class="bg-emerald-50/50 border border-emerald-200 rounded-lg p-3 space-y-2">
                                    <p class="text-[11px] font-bold text-emerald-800 uppercase tracking-wide">✓ Confirm this appointment</p>
                                    <input type="hidden" name="appointment_id" value="<?= $a['id'] ?>">
                                    <div class="flex gap-2">
                                        <div class="flex-1">
                                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Date</label>
                                            <input type="date" name="appointment_date" value="<?= $a['appointment_date'] ?>" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                                        </div>
                                        <div class="flex-1">
                                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Time</label>
                                            <input type="time" name="appointment_time" value="<?= substr($a['appointment_time'],0,5) ?>" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                                        </div>
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Note for patient (optional)</label>
                                        <input type="text" name="note" placeholder="e.g. Please bring previous test results" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                                    </div>
                                    <button type="submit" name="action" value="confirm" class="w-full bg-emerald-600 text-white text-xs font-bold px-3 py-2 rounded-lg hover:bg-emerald-700 transition">Confirm Appointment</button>
                                </form>

                                <!-- DECLINE panel -->
                                <form method="POST" class="bg-red-50/50 border border-red-200 rounded-lg p-3 space-y-2">
                                    <p class="text-[11px] font-bold text-red-800 uppercase tracking-wide">✕ Decline this request</p>
                                    <input type="hidden" name="appointment_id" value="<?= $a['id'] ?>">
                                    <div>
                                        <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Reason (shown to patient)</label>
                                        <select name="decline_reason" class="w-full text-xs p-2 border border-slate-200 rounded-lg bg-white">
                                            <?php foreach (DECLINE_REASONS as $r): ?>
                                                <option value="<?= htmlspecialchars($r) ?>"><?= htmlspecialchars($r) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Additional note (optional)</label>
                                        <input type="text" name="note" placeholder="Add more detail if helpful" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                                    </div>
                                    <button type="submit" name="action" value="decline" class="w-full bg-red-600 text-white text-xs font-bold px-3 py-2 rounded-lg hover:bg-red-700 transition">Decline Request</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </div>
        </section>

        <!-- Upcoming confirmed appointments -->
        <section>
            <h2 class="text-sm font-bold text-slate-700 mb-3">Upcoming (Confirmed)</h2>
            <?php if (empty($upcoming)): ?>
                <div class="bg-white border border-rose-100 rounded-xl p-6 text-center text-sm text-slate-400">
                    No confirmed appointments yet.
                </div>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($upcoming as $a): ?>
                        <div class="bg-white border border-emerald-200 rounded-xl p-4 shadow-sm flex justify-between items-center">
                            <div>
                                <span class="font-bold text-slate-900"><?= htmlspecialchars($a['patient_name']) ?></span>
                                <span class="text-xs text-slate-400 block"><?= htmlspecialchars($a['patient_email']) ?></span>
                                <p class="text-sm text-slate-600 mt-1"><?= fmtDate($a['appointment_date']) ?> at <?= fmtTime($a['appointment_time']) ?></p>
                                <?php if ($a['reason']): ?><p class="text-xs text-slate-400 italic mt-1">"<?= htmlspecialchars($a['reason']) ?>"</p><?php endif; ?>
                            </div>
                            <form method="POST">
                                <input type="hidden" name="appointment_id" value="<?= $a['id'] ?>">
                                <button type="submit" name="action" value="complete" class="text-xs font-semibold text-indigo-700 bg-indigo-50 border border-indigo-200 px-3 py-1.5 rounded-lg hover:bg-indigo-100 transition">Mark Completed</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- Completed visits — write/edit feedback for the patient -->
        <section>
            <h2 class="text-sm font-bold text-slate-700 mb-3">Completed Visits — Patient Feedback</h2>
            <?php if (empty($completed)): ?>
                <div class="bg-white border border-rose-100 rounded-xl p-6 text-center text-sm text-slate-400">
                    No completed visits yet.
                </div>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($completed as $a): ?>
                        <div class="bg-white border border-indigo-200 rounded-xl p-4 shadow-sm">
                            <div class="flex justify-between items-start mb-2">
                                <div>
                                    <button type="button" onclick="toggleFeedbackForm(<?= $a['id'] ?>)"
                                        class="font-bold text-slate-900 hover:text-indigo-700 hover:underline text-left cursor-pointer bg-transparent border-0 p-0">
                                        <?= htmlspecialchars($a['patient_name']) ?>
                                    </button>
                                    <span class="text-xs text-slate-400 block"><?= htmlspecialchars($a['patient_email']) ?></span>
                                    <span class="text-xs text-slate-400 block"><?= fmtDate($a['appointment_date']) ?> at <?= fmtTime($a['appointment_time']) ?></span>
                                </div>
                                <span class="text-[11px] font-bold text-indigo-700 bg-indigo-100 px-2 py-0.5 rounded-full">Completed</span>
                            </div>

                            <?php $hasFeedback = !empty($a['feedback_summary']); $tagList = $a['feedback_audience_tags'] ? explode(',', $a['feedback_audience_tags']) : []; ?>
                            <?php if ($hasFeedback): ?>
                                <div class="bg-indigo-50/50 border border-indigo-100 rounded-lg p-3 mb-3 space-y-2">
                                    <p class="text-[10px] font-bold text-indigo-700 uppercase mb-1">
                                        Feedback given <?= $a['feedback_given_at'] ? '· ' . date("j M Y, g:i A", strtotime($a['feedback_given_at'])) : '' ?>
                                    </p>
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-500 uppercase mb-0.5">Doctor's Visit Feedback &amp; Recommendations</p>
                                        <p class="text-sm text-slate-700 whitespace-pre-wrap"><?= htmlspecialchars($a['feedback_summary']) ?></p>
                                    </div>
                                    <?php if ($tagList): ?>
                                        <div class="flex flex-wrap gap-1 pt-1">
                                            <?php foreach ($tagList as $t): ?>
                                                <span class="text-[10px] font-bold bg-indigo-100 text-indigo-800 px-2 py-0.5 rounded-full"><?= htmlspecialchars($t) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <button type="button" onclick="toggleFeedbackForm(<?= $a['id'] ?>)"
                                    class="text-[11px] font-bold text-indigo-700 hover:underline mb-2 cursor-pointer bg-transparent border-0 p-0">
                                    Edit feedback for this patient
                                </button>
                            <?php endif; ?>

                            <form method="POST" class="space-y-2 <?= $hasFeedback ? 'hidden' : '' ?>" id="feedback-form-<?= $a['id'] ?>">
                                <input type="hidden" name="appointment_id" value="<?= $a['id'] ?>">

                                <label class="block text-[10px] font-bold text-slate-500 uppercase">
                                    Visit Feedback &amp; Recommendations (Visible and downloadable for the patient in-app)
                                </label>
                                <textarea name="feedback_summary" rows="4" required
                                    class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none"
                                    placeholder="Write consultation notes, findings, recommendations, and next steps..."><?= htmlspecialchars($a['feedback_summary'] ?? '') ?></textarea>

                                <label class="block text-[10px] font-bold text-slate-500 uppercase">
                                    Relates to (optional — links the patient to matching guide resources)
                                </label>
                                <div class="flex flex-wrap gap-3 text-xs text-slate-600">
                                    <?php foreach (['PCOS Management', 'Teens with PCOS', 'Trying to Conceive (TTC)'] as $tag): ?>
                                        <label class="flex items-center gap-1.5">
                                            <input type="checkbox" name="audience_tags[]" value="<?= htmlspecialchars($tag) ?>"
                                                <?= in_array($tag, $tagList) ? 'checked' : '' ?>>
                                            <?= htmlspecialchars($tag) ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>

                                <div class="flex gap-2 pt-1">
                                    <button type="submit" name="action" value="save_feedback" class="bg-indigo-700 text-white text-xs font-semibold px-4 py-2 rounded-lg hover:bg-indigo-800 transition">
                                        <?= $hasFeedback ? 'Update Feedback' : 'Save Feedback' ?>
                                    </button>
                                    <?php if ($hasFeedback): ?>
                                        <button type="button" onclick="toggleFeedbackForm(<?= $a['id'] ?>)"
                                            class="text-xs font-semibold text-slate-500 px-4 py-2 rounded-lg hover:bg-slate-50 transition">
                                            Cancel
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- History -->
        <section>
            <h2 class="text-sm font-bold text-slate-700 mb-3">History</h2>
            <?php if (empty($history)): ?>
                <div class="bg-white border border-rose-100 rounded-xl p-6 text-center text-sm text-slate-400">
                    Nothing here yet.
                </div>
            <?php else: ?>
                <div class="bg-white border border-rose-100 rounded-xl divide-y divide-slate-100 overflow-hidden">
                    <?php foreach ($history as $a): ?>
                        <?php
                            $badge = [
                                'completed' => 'bg-indigo-100 text-indigo-800',
                                'declined'  => 'bg-red-100 text-red-800',
                                'cancelled' => 'bg-slate-100 text-slate-600',
                            ][$a['status']];
                        ?>
                        <div class="p-4 flex justify-between items-center text-sm">
                            <div>
                                <span class="font-semibold text-slate-800"><?= htmlspecialchars($a['patient_name']) ?></span>
                                <span class="text-xs text-slate-400 ml-1">(<?= htmlspecialchars($a['patient_email']) ?>)</span>
                                <span class="text-xs text-slate-400 ml-2"><?= fmtDate($a['appointment_date']) ?> at <?= fmtTime($a['appointment_time']) ?></span>
                            </div>
                            <span class="text-[11px] font-bold px-2 py-0.5 rounded-full <?= $badge ?>"><?= ucfirst($a['status']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- Toast container for live "new request" notifications -->
    <div id="toastStack" class="fixed top-4 right-4 z-50 space-y-2 w-80"></div>

    <script>
    const DECLINE_REASONS = <?= json_encode(DECLINE_REASONS) ?>;
    let knownPendingIds = new Set(<?= json_encode(array_values(array_map(fn($a) => (int)$a['id'], $pending))) ?>);

    if (window.Notification && Notification.permission === 'default') {
        Notification.requestPermission();
    }

    function showToast(message) {
        const stack = document.getElementById('toastStack');
        const toast = document.createElement('div');
        toast.className = 'bg-rose-950 text-white text-sm font-semibold px-4 py-3 rounded-xl shadow-lg animate-pulse';
        toast.textContent = message;
        stack.appendChild(toast);
        setTimeout(() => toast.remove(), 6000);
    }

    function playBeep() {
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.frequency.value = 880;
            gain.gain.value = 0.12;
            osc.start();
            setTimeout(() => { osc.stop(); ctx.close(); }, 220);
        } catch (e) { /* audio not available — ignore */ }
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str ?? '';
        return div.innerHTML;
    }

    function toggleFeedbackForm(id) {
        const form = document.getElementById('feedback-form-' + id);
        if (form) form.classList.toggle('hidden');
    }

    function fmtDateJs(dateStr) {
        return new Date(dateStr + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
    }
    function fmtTimeJs(timeStr) {
        const [h, m] = timeStr.split(':');
        const d = new Date();
        d.setHours(parseInt(h), parseInt(m));
        return d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    }

    function renderPendingList(pending) {
        const container = document.getElementById('pendingList');
        const badge = document.getElementById('pendingBadge');
        badge.innerHTML = pending.length
            ? `<span class="ml-1 bg-amber-100 text-amber-800 text-[11px] font-bold px-2 py-0.5 rounded-full">${pending.length}</span>`
            : '';

        if (pending.length === 0) {
            container.innerHTML = `<div class="bg-white border border-rose-100 rounded-xl p-6 text-center text-sm text-slate-400">No pending appointment requests.</div>`;
            return;
        }

        const reasonOptions = DECLINE_REASONS.map(r => `<option value="${escapeHtml(r)}">${escapeHtml(r)}</option>`).join('');

        container.innerHTML = `<div class="space-y-3">` + pending.map(a => `
            <div class="bg-white border ${a.conflict_with ? 'border-red-300' : 'border-amber-200'} rounded-xl p-4 shadow-sm">
                <div class="flex justify-between items-start mb-2">
                    <div>
                        <span class="font-bold text-slate-900">${escapeHtml(a.patient_name)}</span>
                        <span class="text-xs text-slate-400 block">${escapeHtml(a.patient_email)}</span>
                    </div>
                    <span class="text-[11px] font-bold text-amber-700 bg-amber-100 px-2 py-0.5 rounded-full">Pending</span>
                </div>
                <p class="text-sm text-slate-600 mb-1">Requested: <strong>${fmtDateJs(a.appointment_date)} at ${fmtTimeJs(a.appointment_time)}</strong></p>
                ${a.reason ? `<p class="text-xs text-slate-500 italic mb-2">"${escapeHtml(a.reason)}"</p>` : ''}
                ${a.conflict_with ? `<p class="text-xs font-bold text-red-600 bg-red-50 border border-red-200 rounded-lg px-3 py-2 mb-2">⚠️ Conflicts with a confirmed appointment for ${escapeHtml(a.conflict_with)} at this exact time. Change the date/time below before confirming, or decline this request.</p>` : ''}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3 pt-3 border-t border-slate-100">
                    <form method="POST" class="bg-emerald-50/50 border border-emerald-200 rounded-lg p-3 space-y-2">
                        <p class="text-[11px] font-bold text-emerald-800 uppercase tracking-wide">✓ Confirm this appointment</p>
                        <input type="hidden" name="appointment_id" value="${a.id}">
                        <div class="flex gap-2">
                            <div class="flex-1">
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Date</label>
                                <input type="date" name="appointment_date" value="${a.appointment_date}" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                            </div>
                            <div class="flex-1">
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Time</label>
                                <input type="time" name="appointment_time" value="${a.appointment_time.substring(0,5)}" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                            </div>
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Note for patient (optional)</label>
                            <input type="text" name="note" placeholder="e.g. Please bring previous test results" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                        </div>
                        <button type="submit" name="action" value="confirm" class="w-full bg-emerald-600 text-white text-xs font-bold px-3 py-2 rounded-lg hover:bg-emerald-700 transition">Confirm Appointment</button>
                    </form>

                    <form method="POST" class="bg-red-50/50 border border-red-200 rounded-lg p-3 space-y-2">
                        <p class="text-[11px] font-bold text-red-800 uppercase tracking-wide">✕ Decline this request</p>
                        <input type="hidden" name="appointment_id" value="${a.id}">
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Reason (shown to patient)</label>
                            <select name="decline_reason" class="w-full text-xs p-2 border border-slate-200 rounded-lg bg-white">${reasonOptions}</select>
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Additional note (optional)</label>
                            <input type="text" name="note" placeholder="Add more detail if helpful" class="w-full text-xs p-2 border border-slate-200 rounded-lg">
                        </div>
                        <button type="submit" name="action" value="decline" class="w-full bg-red-600 text-white text-xs font-bold px-3 py-2 rounded-lg hover:bg-red-700 transition">Decline Request</button>
                    </form>
                </div>
            </div>
        `).join('') + `</div>`;
    }

    function fetchUpdatesJson() {
        return fetch('fetch_appointment_updates.php', { credentials: 'same-origin' })
            .then(async (res) => {
                const text = await res.text();
                let data;
                try {
                    data = JSON.parse(text);
                } catch {
                    throw new Error(`Invalid JSON (${res.status}): ${text.slice(0, 120)}`);
                }
                if (!res.ok) {
                    throw new Error(data.error || `HTTP ${res.status}`);
                }
                return data;
            });
    }

    function pollAppointments() {
        fetchUpdatesJson()
            .then(data => {
                const pendingList = Array.isArray(data.pending) ? data.pending : [];
                const newOnes = pendingList.filter(p => !knownPendingIds.has(Number(p.id)));
                if (newOnes.length > 0) {
                    newOnes.forEach(p => {
                        showToast(`🔔 New request from ${p.patient_name} — ${fmtDateJs(p.appointment_date)} at ${fmtTimeJs(p.appointment_time)}`);
                        if (window.Notification && Notification.permission === 'granted') {
                            new Notification('New appointment request', {
                                body: `${p.patient_name} — ${fmtDateJs(p.appointment_date)} at ${fmtTimeJs(p.appointment_time)}`,
                            });
                        }
                    });
                    playBeep();
                }
                knownPendingIds = new Set(pendingList.map(p => Number(p.id)));
                renderPendingList(pendingList);

                const statusEl = document.getElementById('pollStatus');
                if (statusEl) statusEl.textContent = `Synced ${data.server_time || new Date().toLocaleTimeString()}`;
            })
            .catch(err => {
                console.error("Could not poll appointments:", err);
                const statusEl = document.getElementById('pollStatus');
                if (statusEl) statusEl.textContent = 'Sync error';
            });
    }

    pollAppointments();
    setInterval(pollAppointments, 8000);
    </script>
</body>
</html>