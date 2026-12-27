<?php
// index.php
session_start();
// Stop the browser showing a cached copy of this page after logout (Back button).
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

if (!isset($_SESSION['doctor_id'])) {
    header("Location: login.php");
    exit;
}

require_once 'db.php';
require_once 'cycle_utils.php';

$current_doctor_id = $_SESSION['doctor_id'];
$doctor_name = $_SESSION['doctor_name'];
$doctor_specialty = $_SESSION['doctor_specialization'] ?? ($_SESSION['doctor_specialty'] ?? 'Medical Practitioner');

const HYDRATION_GOAL_GLASSES = 8;

function fetchLatestDistress(PDO $pdo, int $patientId) {
    $stmt = $pdo->prepare("
        SELECT total_score, risk_level, screen_date, flagged
        FROM distress_screenings
        WHERE user_id = ?
        ORDER BY screen_date DESC, logged_at DESC, id DESC
        LIMIT 1
    ");
    $stmt->execute([$patientId]);
    return $stmt->fetch() ?: null;
}

function buildDoctorHydrationSummary(PDO $pdo, int $patientId, int $goal = HYDRATION_GOAL_GLASSES): array {
    $uStmt = $pdo->prepare("SELECT cycle_type, goals FROM users WHERE id = ?");
    $uStmt->execute([$patientId]);
    $uRow = $uStmt->fetch() ?: [];
    $cycleType = $uRow['cycle_type'] ?? 'irregular';
    $mentionsPcosGoal = stripos($uRow['goals'] ?? '', 'PCOS') !== false;

    $todayStmt = $pdo->prepare("SELECT water_count FROM health_logs WHERE user_id = ? AND log_date = CURDATE()");
    $todayStmt->execute([$patientId]);
    $todayRow = $todayStmt->fetch();
    $todayCount = $todayRow ? (int)$todayRow['water_count'] : 0;

    $histStmt = $pdo->prepare("
        SELECT log_date, water_count
        FROM health_logs
        WHERE user_id = ? AND log_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
        ORDER BY log_date DESC
    ");
    $histStmt->execute([$patientId]);
    $history = $histStmt->fetchAll() ?: [];

    $sum = 0;
    $metGoalDays = 0;
    foreach ($history as $h) {
        $wc = (int)$h['water_count'];
        $sum += $wc;
        if ($wc >= $goal) $metGoalDays++;
    }
    $loggedDays = count($history);
    $avg7d = $loggedDays > 0 ? round($sum / $loggedDays, 1) : 0.0;

    $symStmt = $pdo->prepare("
        SELECT symptoms FROM symptom_logs
        WHERE user_id = ? AND log_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
        ORDER BY log_date DESC LIMIT 10
    ");
    $symStmt->execute([$patientId]);
    $symJson = json_encode($symStmt->fetchAll() ?: []);
    $hasOverlapSymptoms = (
        stripos($symJson, 'Fatigue') !== false ||
        stripos($symJson, 'Bloating') !== false ||
        stripos($symJson, 'Headache') !== false
    );

    $pcosContext = ($mentionsPcosGoal || $cycleType !== 'regular')
        ? 'Supportive PCOS context (hydration does not cause or cure PCOS, but affects overlapping symptoms).'
        : 'General wellness context.';

    if ($todayCount >= 14) {
        $note = 'High intake logged today — verify whether patient reports polydipsia/polyuria or metabolic concerns.';
        $badge = ['label' => 'High intake', 'class' => 'bg-amber-100 text-amber-800 border-amber-200'];
    } elseif ($todayCount >= $goal) {
        $note = 'Goal met today; supportive for digestion and energy alongside cycle management.';
        $badge = ['label' => 'Goal met', 'class' => 'bg-emerald-100 text-emerald-800 border-emerald-200'];
    } elseif ($hasOverlapSymptoms && $cycleType !== 'regular') {
        $note = 'Below target with recent fatigue/bloating/headache logs — dehydration can worsen overlapping symptoms.';
        $badge = ['label' => 'Low + symptoms', 'class' => 'bg-orange-100 text-orange-800 border-orange-200'];
    } else {
        $note = 'Below daily target — gentle reminder to pair hydration with nutrition and cycle follow-up.';
        $badge = ['label' => 'Below target', 'class' => 'bg-slate-100 text-slate-700 border-slate-200'];
    }

    return [
        'today_count' => $todayCount,
        'goal' => $goal,
        'avg_7d' => $avg7d,
        'met_goal_days_7d' => $metGoalDays,
        'logged_days_7d' => $loggedDays,
        'pcos_context' => $pcosContext,
        'note' => $note,
        'badge' => $badge,
    ];
}

// Save a new case review log entry
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_note') {
    $patient_id = intval($_POST['patient_id'] ?? 0);
    $note_text = trim($_POST['note'] ?? '');
    $distress_commentary = trim($_POST['distress_commentary'] ?? '');

    if ($patient_id > 0 && $note_text !== '') {
        $snapshot = fetchLatestDistress($pdo, $patient_id);

        $stmt = $pdo->prepare("
            INSERT INTO doctor_notes
                (patient_id, doctor_id, note, distress_commentary,
                 distress_score, distress_risk_level, distress_flagged, distress_screen_date)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $patient_id,
            $current_doctor_id,
            $note_text,
            ($snapshot && $distress_commentary !== '') ? $distress_commentary : null,
            $snapshot['total_score'] ?? null,
            $snapshot['risk_level'] ?? null,
            $snapshot ? (int)$snapshot['flagged'] : null,
            $snapshot['screen_date'] ?? null,
        ]);

        header("Location: index.php?selected_patient=" . $patient_id . "&success=1");
        exit;
    }
}

// Top summary stats
$totalPatients = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$irregularCycles = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE cycle_type = 'irregular'")->fetchColumn();
$hydratedTodayStmt = $pdo->prepare("SELECT COUNT(*) FROM health_logs WHERE log_date = CURDATE() AND water_count >= ?");
$hydratedTodayStmt->execute([HYDRATION_GOAL_GLASSES]);
$hydratedToday = (int)$hydratedTodayStmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT u.id, u.name, u.email, u.age, u.cycle_type, u.cycle_length,
           COALESCE(hl.water_count, 0) AS today_water,
           (SELECT MAX(dn.updated_at) FROM doctor_notes dn
             WHERE dn.patient_id = u.id AND dn.doctor_id = ?) AS reviewed_at,
           (SELECT dn2.distress_flagged FROM doctor_notes dn2
             WHERE dn2.patient_id = u.id AND dn2.doctor_id = ?
             ORDER BY dn2.updated_at DESC, dn2.id DESC LIMIT 1) AS review_flagged
    FROM users u
    LEFT JOIN health_logs hl
           ON hl.user_id = u.id AND hl.log_date = CURDATE()
    ORDER BY u.name ASC
");
$stmt->execute([$current_doctor_id, $current_doctor_id]);
$patients = $stmt->fetchAll();

$riskBands = [
    'minimal'  => ['bg' => 'bg-emerald-50', 'border' => 'border-emerald-200', 'text' => 'text-emerald-700'],
    'mild'     => ['bg' => 'bg-amber-50',   'border' => 'border-amber-200',   'text' => 'text-amber-700'],
    'moderate' => ['bg' => 'bg-orange-50',  'border' => 'border-orange-200',  'text' => 'text-orange-700'],
    'high'     => ['bg' => 'bg-red-50',     'border' => 'border-red-200',     'text' => 'text-red-700'],
];

$selected_patient_id = isset($_GET['selected_patient']) ? intval($_GET['selected_patient']) : null;
$patient_data = null;
$cycle_summary = null;
$latest_distress = null;
$hydration_summary = null;
$doctor_notes_history = [];
$next_appointment = null;

if ($selected_patient_id) {
    $pStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $pStmt->execute([$selected_patient_id]);
    $patient_data = $pStmt->fetch();

    if ($patient_data) {
        $nStmt = $pdo->prepare("
            SELECT id, note, distress_commentary, distress_score, distress_risk_level,
                   distress_flagged, distress_screen_date, updated_at
            FROM doctor_notes
            WHERE patient_id = ? AND doctor_id = ?
            ORDER BY updated_at DESC
        ");
        $nStmt->execute([$selected_patient_id, $current_doctor_id]);
        $doctor_notes_history = $nStmt->fetchAll() ?: [];

        $cycle_summary = computeCycleSummary($pdo, $selected_patient_id);
        $latest_distress = fetchLatestDistress($pdo, $selected_patient_id);
        $hydration_summary = buildDoctorHydrationSummary($pdo, $selected_patient_id, HYDRATION_GOAL_GLASSES);

        $apptStmt = $pdo->prepare("
            SELECT appointment_date, appointment_time, status FROM appointments
            WHERE patient_id = ? AND doctor_id = ? AND status IN ('pending','confirmed')
              AND appointment_date >= CURDATE()
            ORDER BY appointment_date ASC, appointment_time ASC LIMIT 1
        ");
        $apptStmt->execute([$selected_patient_id, $current_doctor_id]);
        $next_appointment = $apptStmt->fetch();
    }
}

function friendlyDate($dateStr) {
    if (!$dateStr) return "—";
    return date("j F Y", strtotime($dateStr));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Portal — Doctor Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="text-slate-800 font-sans min-h-screen flex flex-col" style="background-color: #FFEBEC;">

    <header class="shadow-sm px-6 py-4 flex justify-between items-center border-b border-rose-100 bg-white">
        <div>
            <h1 class="text-xl font-bold tracking-tight text-rose-950">Kallista Doctor Portal</h1>
            <p class="text-xs text-rose-800/70 font-medium">Your patients' cycle, hydration, and symptom data, in one place</p>
        </div>
        <div class="text-right flex items-center space-x-4">
            <div>
                <span class="block text-sm font-bold text-rose-950"><?= htmlspecialchars($doctor_name) ?></span>
                <span class="inline-block bg-rose-100 text-rose-900 text-[11px] font-bold px-2 py-0.5 rounded-full border border-rose-200"><?= htmlspecialchars($doctor_specialty) ?></span>
            </div>
            <a href="doctor_appointments.php" id="apptBellLink" class="relative text-sm font-semibold text-rose-800 hover:underline">
                🔔 Appointments
                <span id="apptBellBadge" class="hidden absolute -top-2 -right-3 bg-red-600 text-white text-[10px] font-bold rounded-full px-1.5 py-0.5"></span>
            </a>
            <a href="logout.php" class="bg-rose-950 text-white text-xs font-semibold px-3 py-1.5 rounded-lg hover:bg-rose-900 transition shadow-sm">Sign Out</a>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto p-6 grid grid-cols-1 lg:grid-cols-3 gap-6">

        <section class="lg:col-span-1 space-y-6">
            <div class="grid grid-cols-3 gap-2">
                <div class="bg-white p-3 rounded-xl border border-rose-100 shadow-sm text-center">
                    <span class="block text-[10px] uppercase font-bold text-slate-400 tracking-wider">Patients</span>
                    <span class="text-xl font-black text-slate-800 mt-1 block"><?= $totalPatients ?></span>
                </div>
                <div class="bg-white p-3 rounded-xl border border-rose-100 shadow-sm text-center">
                    <span class="block text-[10px] uppercase font-bold text-slate-400 tracking-wider">Irregular</span>
                    <span class="text-xl font-black text-amber-600 mt-1 block"><?= $irregularCycles ?></span>
                </div>
                <div class="bg-white p-3 rounded-xl border border-rose-100 shadow-sm text-center">
                    <span class="block text-[10px] uppercase font-bold text-slate-400 tracking-wider">Hydrated</span>
                    <span class="text-xl font-black text-sky-600 mt-1 block"><?= $hydratedToday ?></span>
                </div>
            </div>

            <div class="bg-white rounded-xl border border-rose-100 shadow-sm overflow-hidden">
                <div class="p-4 bg-rose-50/60 border-b border-rose-100">
                    <h2 class="text-sm font-bold text-slate-700">Your Patients</h2>
                </div>
                <div class="divide-y divide-slate-100 max-h-[500px] overflow-y-auto">
                    <?php foreach ($patients as $p): ?>
                        <a href="?selected_patient=<?= $p['id'] ?>"
                           class="block p-4 hover:bg-rose-50/50 transition <?php echo ($selected_patient_id == $p['id']) ? 'bg-rose-50 border-l-4 border-rose-600' : ''; ?>">
                            <div class="flex justify-between items-center">
                                <span class="font-semibold text-sm text-slate-900"><?= htmlspecialchars($p['name']) ?></span>
                                <span class="text-[10px] px-2 py-0.5 rounded-full uppercase tracking-wider font-extrabold
                                    <?= $p['cycle_type'] === 'regular' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' ?>">
                                    <?= htmlspecialchars($p['cycle_type']) ?>
                                </span>
                            </div>
                            <div class="flex justify-between text-xs text-slate-400 mt-1.5 font-medium">
                                <span>Age <?= $p['age'] ?></span>
                                <span>~<?= $p['cycle_length'] ?> day cycle</span>
                                <span class="text-sky-700 font-semibold">💧 <?= (int)$p['today_water'] ?>/<?= HYDRATION_GOAL_GLASSES ?></span>
                            </div>
                            <?php if ($p['reviewed_at']): ?>
                                <div class="flex items-center gap-2 mt-2">
                                    <span class="text-[10px] font-bold text-indigo-700 bg-indigo-50 border border-indigo-100 px-2 py-0.5 rounded-full">
                                        Reviewed <?= date("j M Y", strtotime($p['reviewed_at'])) ?>
                                    </span>
                                    <?php if ($p['review_flagged']): ?>
                                        <span class="text-[10px] font-bold text-red-700 bg-red-100 px-2 py-0.5 rounded-full">⚠ Flagged</span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="lg:col-span-2 space-y-6">
            <?php if ($patient_data): ?>

                <div class="bg-white p-6 rounded-xl border border-rose-100 shadow-sm flex justify-between items-center">
                    <div>
                        <h2 class="text-2xl font-black text-slate-900"><?= htmlspecialchars($patient_data['name']) ?></h2>
                        <p class="text-sm text-slate-500 font-medium mt-0.5"><?= htmlspecialchars($patient_data['email']) ?></p>
                    </div>
                    <div class="flex items-center space-x-2 bg-emerald-50 text-emerald-800 px-3 py-1.5 rounded-lg border border-emerald-200 text-xs font-semibold select-none">
                        <span class="relative flex h-2 w-2">
                          <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                          <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                        </span>
                        <span>Live updates</span>
                    </div>
                </div>

                <?php if ($next_appointment): ?>
                    <div class="bg-white border border-indigo-200 rounded-xl p-4 shadow-sm flex items-center gap-3">
                        <span class="text-xl">🩺</span>
                        <div>
                            <span class="text-[11px] font-bold uppercase text-slate-400 block">Next Appointment</span>
                            <span class="text-sm font-bold text-slate-800">
                                <?= date("j M Y", strtotime($next_appointment['appointment_date'])) ?>
                                at <?= date("g:i A", strtotime($next_appointment['appointment_time'])) ?>
                                <?= $next_appointment['status'] === 'pending' ? '<span class="text-amber-600 font-semibold">(awaiting your confirmation)</span>' : '' ?>
                            </span>
                        </div>
                        <a href="doctor_appointments.php" class="ml-auto text-xs font-semibold text-indigo-700 hover:underline">Manage →</a>
                    </div>
                <?php endif; ?>

                <!-- Cycle Summary -->
                <div class="bg-white rounded-xl border border-rose-100 shadow-sm overflow-hidden">
                    <div class="p-4 bg-rose-50/60 border-b border-rose-100 flex justify-between items-center">
                        <h3 class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Cycle Summary</h3>
                    </div>
                    <div id="cycle-summary" class="p-4 grid grid-cols-2 md:grid-cols-4 gap-3">
                        <?php if (!$cycle_summary['has_data']): ?>
                            <p class="col-span-4 text-xs text-slate-400 italic">This patient hasn't logged any period data yet.</p>
                        <?php else: ?>
                            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">Current Cycle Day</span>
                                <span class="block text-lg font-black text-rose-900 mt-1">Day <?= $cycle_summary['current_cycle_day'] ?></span>
                            </div>
                            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">Next Predicted Period</span>
                                <span class="block text-sm font-black text-rose-900 mt-1"><?= friendlyDate($cycle_summary['next_predicted_date']) ?></span>
                            </div>
                            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">Avg. Cycle Length</span>
                                <span class="block text-lg font-black text-rose-900 mt-1"><?= $cycle_summary['avg_cycle_length'] ?? '—' ?> days</span>
                            </div>
                            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">Avg. Period Duration</span>
                                <span class="block text-lg font-black text-rose-900 mt-1"><?= $cycle_summary['avg_period_duration'] ?> days</span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Hydration & PCOS Context -->
                <?php if ($hydration_summary): ?>
                <div class="bg-white rounded-xl border border-rose-100 shadow-sm overflow-hidden">
                    <div class="p-4 bg-rose-50/60 border-b border-rose-100 flex justify-between items-center">
                        <h3 class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Hydration &amp; PCOS Context</h3>
                        <span class="text-[10px] font-bold px-2 py-0.5 rounded-full border <?= $hydration_summary['badge']['class'] ?>">
                            <?= htmlspecialchars($hydration_summary['badge']['label']) ?>
                        </span>
                    </div>
                    <div class="p-4 space-y-3">
                        <div class="grid grid-cols-3 gap-3">
                            <div class="bg-sky-50/60 rounded-lg p-3 text-center border border-sky-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">Today</span>
                                <span class="block text-lg font-black text-sky-700 mt-1"><?= $hydration_summary['today_count'] ?> / <?= $hydration_summary['goal'] ?></span>
                                <span class="block text-[10px] text-slate-400 mt-0.5">daily target</span>
                            </div>
                            <div class="bg-sky-50/60 rounded-lg p-3 text-center border border-sky-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">7-Day Avg</span>
                                <span class="block text-lg font-black text-sky-700 mt-1"><?= $hydration_summary['avg_7d'] ?> glasses</span>
                                <span class="block text-[10px] text-slate-400 mt-0.5">
                                    over <?= $hydration_summary['logged_days_7d'] ?> logged <?= $hydration_summary['logged_days_7d'] === 1 ? 'day' : 'days' ?> (goal: <?= $hydration_summary['goal'] ?>)
                                </span>
                            </div>
                            <div class="bg-sky-50/60 rounded-lg p-3 text-center border border-sky-100">
                                <span class="block text-[10px] uppercase font-bold text-slate-400">Goal Met (7d)</span>
                                <span class="block text-lg font-black text-sky-700 mt-1"><?= $hydration_summary['met_goal_days_7d'] ?> / <?= $hydration_summary['logged_days_7d'] ?></span>
                                <span class="block text-[10px] text-slate-400 mt-0.5">logged days in window</span>
                            </div>
                        </div>
                        <p class="text-xs text-slate-700 font-medium"><?= htmlspecialchars($hydration_summary['note']) ?></p>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars($hydration_summary['pcos_context']) ?></p>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Patient Feedback Summary -->
                <div class="bg-white rounded-xl border border-rose-100 shadow-sm overflow-hidden">
                    <div class="p-4 bg-rose-50/60 border-b border-rose-100">
                        <h3 class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Patient Feedback Summary</h3>
                    </div>
                    <div class="p-4">
                        <?php if (!$latest_distress): ?>
                            <p class="text-xs text-slate-400 italic">This patient hasn't completed a distress screening check-in yet.</p>
                        <?php else: ?>
                            <?php
                                $bandColors = $riskBands[$latest_distress['risk_level']] ?? $riskBands['minimal'];
                            ?>
                            <div class="flex items-center justify-between <?= $bandColors['bg'] ?> border <?= $bandColors['border'] ?> rounded-lg p-4">
                                <div>
                                    <span class="text-[10px] uppercase font-bold text-slate-400 block mb-1">Distress Screening Score</span>
                                    <span class="text-2xl font-black <?= $bandColors['text'] ?>"><?= $latest_distress['total_score'] ?> / 21</span>
                                    <span class="block text-xs font-semibold <?= $bandColors['text'] ?> mt-1"><?= ucfirst($latest_distress['risk_level']) ?> impact</span>
                                </div>
                                <div class="text-right">
                                    <span class="text-[10px] uppercase font-bold text-slate-400 block">Completed</span>
                                    <span class="text-xs font-semibold text-slate-600"><?= friendlyDate($latest_distress['screen_date']) ?></span>
                                    <?php if ($latest_distress['flagged']): ?>
                                        <span class="block mt-2 text-[10px] font-bold text-red-700 bg-red-100 px-2 py-0.5 rounded-full">⚠ Flagged for follow-up</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <!-- Cycle Log History -->
                    <div class="bg-white border border-rose-100 rounded-xl shadow-sm flex flex-col overflow-hidden">
                        <div class="p-4 bg-rose-50/60 border-b border-rose-100">
                            <h3 class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Cycle Log History</h3>
                        </div>
                        <div id="live-periods" class="p-4 flex-1 max-h-[320px] overflow-y-auto space-y-3">
                            <p class="text-xs text-slate-400 italic">Loading...</p>
                        </div>
                    </div>

                    <!-- Symptom & Mood Log -->
                    <div class="bg-white border border-rose-100 rounded-xl shadow-sm flex flex-col overflow-hidden">
                        <div class="p-4 bg-rose-50/60 border-b border-rose-100">
                            <h3 class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Symptom &amp; Mood Log</h3>
                        </div>
                        <div id="live-symptoms" class="p-4 flex-1 max-h-[320px] overflow-y-auto space-y-3">
                            <p class="text-xs text-slate-400 italic">Loading...</p>
                        </div>
                    </div>
                </div>

                <!-- Patient History & Past Clinical Notes -->
                <div class="bg-white rounded-xl border border-rose-100 shadow-sm overflow-hidden">
                    <div class="p-4 bg-rose-50/60 border-b border-rose-100 flex justify-between items-center">
                        <h3 class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Patient History &amp; Past Clinical Notes</h3>
                        <span class="text-xs font-semibold text-slate-500"><?= count($doctor_notes_history) ?> entries</span>
                    </div>
                    <div class="p-4 max-h-[400px] overflow-y-auto space-y-4">
                        <?php if (empty($doctor_notes_history)): ?>
                            <p class="text-xs text-slate-400 italic text-center py-4">No clinical history notes recorded for this patient yet.</p>
                        <?php else: ?>
                            <?php foreach ($doctor_notes_history as $hist): ?>
                                <div class="bg-rose-50/30 border border-rose-100 rounded-xl p-4 space-y-3">
                                    <div class="flex justify-between items-center border-b border-rose-100 pb-2">
                                        <span class="text-xs font-bold text-rose-950">Recorded on <?= date("j M Y, g:i A", strtotime($hist['updated_at'])) ?></span>
                                    </div>
                                    <div>
                                        <span class="text-[10px] uppercase font-bold text-slate-400 block mb-1">Clinical note</span>
                                        <p class="text-sm text-slate-700 whitespace-pre-wrap"><?= htmlspecialchars($hist['note']) ?></p>
                                    </div>

                                    <?php if ($hist['distress_score'] !== null && isset($riskBands[$hist['distress_risk_level']])): ?>
                                        <?php $rb = $riskBands[$hist['distress_risk_level']]; ?>
                                        <div>
                                            <span class="text-[10px] uppercase font-bold text-slate-400 block mb-1">Distress screening logged with this review</span>
                                            <div class="flex items-center justify-between <?= $rb['bg'] ?> border <?= $rb['border'] ?> rounded-lg p-3">
                                                <div>
                                                    <span class="text-sm font-black <?= $rb['text'] ?>"><?= (int)$hist['distress_score'] ?> / 21</span>
                                                    <span class="text-xs font-semibold <?= $rb['text'] ?> ml-1">· <?= htmlspecialchars(ucfirst($hist['distress_risk_level'])) ?> impact</span>
                                                    <span class="block text-[11px] text-slate-500 mt-0.5">Screened <?= friendlyDate($hist['distress_screen_date']) ?></span>
                                                </div>
                                                <?php if ($hist['distress_flagged']): ?>
                                                    <span class="text-[10px] font-bold text-red-700 bg-red-100 px-2 py-0.5 rounded-full">⚠ Flagged for follow-up</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($hist['distress_commentary'])): ?>
                                                <span class="text-[10px] uppercase font-bold text-slate-400 block mt-2 mb-1">Your commentary</span>
                                                <p class="text-sm text-slate-700 whitespace-pre-wrap"><?= htmlspecialchars($hist['distress_commentary']) ?></p>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Add New Clinical Note Form -->
                <div class="bg-white p-6 rounded-xl border border-rose-100 shadow-sm">
                    <h3 class="text-sm font-bold text-slate-800 mb-0.5">Add New Clinical Note</h3>
                    <p class="text-xs text-slate-400 font-medium mb-4">Private notes only visible to you, saved against this patient.</p>

                    <?php if (isset($_GET['success'])): ?>
                        <div class="mb-4 p-3 bg-emerald-50 text-emerald-800 border border-emerald-200 rounded-lg text-xs font-semibold">
                            Review saved successfully.
                        </div>
                    <?php endif; ?>

                    <form method="POST">
                        <input type="hidden" name="action" value="save_note">
                        <input type="hidden" name="patient_id" value="<?= $patient_data['id'] ?>">
                        <textarea name="note" rows="4" required class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none bg-rose-50/20" placeholder="Add an observation, plan, or note about this patient..."></textarea>

                        <?php if ($latest_distress): ?>
                            <?php $bandColors = $riskBands[$latest_distress['risk_level']] ?? $riskBands['minimal']; ?>
                            <div class="mt-5 pt-4 border-t border-rose-100">
                                <h4 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Distress Screening Review</h4>
                                <p class="text-xs text-slate-400 font-medium mb-3">
                                    Saving logs this result with your review. The analytics and your commentary below are for you only and are never sent to the patient app.
                                </p>

                                <div class="flex items-center justify-between <?= $bandColors['bg'] ?> border <?= $bandColors['border'] ?> rounded-lg p-3 mb-2">
                                    <div>
                                        <span class="text-sm font-black <?= $bandColors['text'] ?>"><?= (int)$latest_distress['total_score'] ?> / 21</span>
                                        <span class="text-xs font-semibold <?= $bandColors['text'] ?> ml-1">· <?= htmlspecialchars(ucfirst($latest_distress['risk_level'])) ?> impact</span>
                                        <span class="block text-[11px] text-slate-500 mt-0.5">Screened <?= friendlyDate($latest_distress['screen_date']) ?></span>
                                    </div>
                                    <?php if ($latest_distress['flagged']): ?>
                                        <span class="text-[10px] font-bold text-red-700 bg-red-100 px-2 py-0.5 rounded-full">⚠ Flagged for follow-up</span>
                                    <?php endif; ?>
                                </div>

                                <textarea name="distress_commentary" rows="3" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none bg-rose-50/20" placeholder="Your interpretation of this screening — what's driving the score, follow-up plan, any referral..."></textarea>
                            </div>
                        <?php endif; ?>

                        <button type="submit" class="mt-3 bg-rose-950 text-white font-medium text-xs px-4 py-2 rounded-lg hover:bg-rose-900 transition shadow-sm">Save Review</button>
                    </form>
                </div>

            <?php else: ?>
                <div class="bg-white border-2 border-dashed border-rose-100 rounded-xl p-12 text-center text-slate-400 my-auto flex flex-col justify-center items-center min-h-[400px]">
                    <h3 class="text-sm font-bold text-slate-700 mb-1">No patient selected</h3>
                    <p class="text-xs max-w-xs text-slate-400 font-medium leading-relaxed">Choose a patient from the list on the left to see their cycle summary, hydration, symptom logs, and notes.</p>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script>
    const activePatientId = <?php echo json_encode($selected_patient_id); ?>;

    function pollPatientLiveInputs() {
        if (!activePatientId) return;
        fetch(`fetch_live_updates.php?patient_id=${activePatientId}`, { credentials: 'same-origin' })
            .then(res => res.json())
            .then(data => {
                renderPeriods(data.periods);
                renderSymptoms(data.symptoms);
                renderCycleSummary(data.cycle_summary);
            })
            .catch(err => console.error("Live update failed:", err));
    }

    function renderCycleSummary(summary) {
        const target = document.getElementById('cycle-summary');
        if (!target || !summary) return;
        if (!summary.has_data) {
            target.innerHTML = `<p class="col-span-4 text-xs text-slate-400 italic">This patient hasn't logged any period data yet.</p>`;
            return;
        }
        const nextDate = summary.next_predicted_date
            ? new Date(summary.next_predicted_date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' })
            : '—';
        target.innerHTML = `
            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                <span class="block text-[10px] uppercase font-bold text-slate-400">Current Cycle Day</span>
                <span class="block text-lg font-black text-rose-900 mt-1">Day ${summary.current_cycle_day}</span>
            </div>
            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                <span class="block text-[10px] uppercase font-bold text-slate-400">Next Predicted Period</span>
                <span class="block text-sm font-black text-rose-900 mt-1">${nextDate}</span>
            </div>
            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                <span class="block text-[10px] uppercase font-bold text-slate-400">Avg. Cycle Length</span>
                <span class="block text-lg font-black text-rose-900 mt-1">${summary.avg_cycle_length ?? '—'} days</span>
            </div>
            <div class="bg-rose-50/50 rounded-lg p-3 text-center border border-rose-100">
                <span class="block text-[10px] uppercase font-bold text-slate-400">Avg. Period Duration</span>
                <span class="block text-lg font-black text-rose-900 mt-1">${summary.avg_period_duration} days</span>
            </div>
        `;
    }

    function renderPeriods(periods) {
        const target = document.getElementById('live-periods');
        if (!target) return;
        if (periods.length === 0) {
            target.innerHTML = `<p class="text-xs text-slate-400 italic">No period logs yet.</p>`;
            return;
        }
        target.innerHTML = periods.map(p => {
            let color = 'border-slate-400 bg-slate-50';
            if (p.flow_level === 'Heavy') color = 'border-rose-500 bg-rose-50/70';
            if (p.flow_level === 'Medium') color = 'border-orange-400 bg-orange-50/70';
            if (p.flow_level === 'Light') color = 'border-amber-300 bg-amber-50/70';
            return `
                <div class="border-l-4 p-2.5 text-xs rounded shadow-sm ${color}">
                    <div class="flex justify-between font-bold">
                        <span class="text-slate-800">${p.period_start}</span>
                        <span class="text-slate-900">${p.flow_level}</span>
                    </div>
                    ${p.notes ? `<p class="text-slate-600 mt-1 italic font-serif">"${p.notes}"</p>` : ''}
                </div>`;
        }).join('');
    }

    function renderSymptoms(symptoms) {
        const target = document.getElementById('live-symptoms');
        if (!target) return;
        if (symptoms.length === 0) {
            target.innerHTML = `<p class="text-xs text-slate-400 italic">No symptom or mood logs yet.</p>`;
            return;
        }
        target.innerHTML = symptoms.map(s => {
            let symBadges = s.s_decoded.map(i => `<span class="bg-rose-100 text-rose-900 border border-rose-200 rounded px-1.5 py-0.5 text-[10px] font-semibold">${i}</span>`).join(' ');
            let moodBadges = s.m_decoded.map(i => `<span class="bg-blue-100 text-blue-900 border border-blue-200 rounded px-1.5 py-0.5 text-[10px] font-semibold">${i}</span>`).join(' ');
            return `
                <div class="p-3 bg-rose-50/40 border border-rose-100 rounded-lg text-xs shadow-sm">
                    <span class="text-[10px] text-slate-400 block font-mono font-bold mb-1.5">${s.log_date}</span>
                    <div class="space-y-1.5">
                        <div class="flex flex-wrap gap-1 items-center"><span class="text-[10px] font-bold text-slate-500 uppercase w-16">Symptoms:</span> ${symBadges || '<span class="text-slate-400 italic">None</span>'}</div>
                        <div class="flex flex-wrap gap-1 items-center"><span class="text-[10px] font-bold text-slate-500 uppercase w-16">Mood:</span> ${moodBadges || '<span class="text-slate-400 italic">None</span>'}</div>
                    </div>
                    ${s.notes ? `<p class="text-slate-600 mt-2 bg-white p-1.5 rounded border border-rose-100 italic font-serif">"${s.notes}"</p>` : ''}
                </div>`;
        }).join('');
    }

    if (activePatientId) {
        pollPatientLiveInputs();
        setInterval(pollPatientLiveInputs, 4000);
    }

    let knownPendingIds = null;

    if (window.Notification && Notification.permission === 'default') {
        Notification.requestPermission();
    }

    function showApptToast(message) {
        let stack = document.getElementById('apptToastStack');
        if (!stack) {
            stack = document.createElement('div');
            stack.id = 'apptToastStack';
            stack.className = 'fixed top-4 right-4 z-50 space-y-2 w-80';
            document.body.appendChild(stack);
        }
        const toast = document.createElement('div');
        toast.className = 'bg-rose-950 text-white text-sm font-semibold px-4 py-3 rounded-xl shadow-lg';
        toast.textContent = message;
        stack.appendChild(toast);
        setTimeout(() => toast.remove(), 6000);
    }

    function playApptBeep() {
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
        } catch (e) { /* audio not available */ }
    }

    function pollApptBell() {
        fetch('fetch_appointment_updates.php', { credentials: 'same-origin' })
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
            })
            .then(data => {
                const pendingList = Array.isArray(data.pending) ? data.pending : [];
                const badge = document.getElementById('apptBellBadge');
                const count = Number(data.pending_count || 0);
                if (count > 0) {
                    badge.textContent = count;
                    badge.classList.remove('hidden');
                } else {
                    badge.classList.add('hidden');
                }

                const currentIds = new Set(pendingList.map(p => Number(p.id)));
                if (knownPendingIds !== null) {
                    const newOnes = pendingList.filter(p => !knownPendingIds.has(Number(p.id)));
                    newOnes.forEach(p => {
                        showApptToast(`🔔 New appointment request from ${p.patient_name}`);
                        if (window.Notification && Notification.permission === 'granted') {
                            new Notification('New appointment request', { body: p.patient_name });
                        }
                    });
                    if (newOnes.length > 0) playApptBeep();
                }
                knownPendingIds = currentIds;
            })
            .catch(err => console.error("Could not poll appointment bell:", err));
    }

    pollApptBell();
    setInterval(pollApptBell, 8000);
    </script>
</body>
</html>
