<?php
/**
 * cycle_utils.php
 * ---------------
 * Computes cycle summary stats (average cycle length, average period
 * duration, current cycle day, next predicted period) from raw
 * `period_logs` rows.
 *
 * period_logs stores one row per logged day (a patient may log several
 * days in a row while on their period, e.g. Heavy → Medium → Light), not
 * one row per period episode. So a "period episode" here is reconstructed
 * by clustering log dates that are within 1 day of each other — a gap of
 * 2+ days means a new episode (new period) has started.
 */

function computeCycleSummary(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("SELECT DISTINCT period_start FROM period_logs WHERE user_id = ? ORDER BY period_start ASC");
    $stmt->execute([$userId]);
    $dates = array_map(fn($row) => $row['period_start'], $stmt->fetchAll());

    if (empty($dates)) {
        return [
            'has_data' => false,
            'avg_cycle_length' => null,
            'avg_period_duration' => null,
            'current_cycle_day' => null,
            'next_predicted_date' => null,
            'last_period_start' => null,
        ];
    }

    // Cluster consecutive/near-consecutive dates into episodes.
    $episodes = [];
    $current = [$dates[0]];
    for ($i = 1; $i < count($dates); $i++) {
        $prev = new DateTime($dates[$i - 1]);
        $curr = new DateTime($dates[$i]);
        $gapDays = (int)$prev->diff($curr)->format('%a');

        if ($gapDays <= 1) {
            $current[] = $dates[$i];
        } else {
            $episodes[] = $current;
            $current = [$dates[$i]];
        }
    }
    $episodes[] = $current;

    // Duration of each episode = distinct calendar days it spans.
    $durations = array_map(fn($ep) => count($ep), $episodes);

    // Cycle length = gap between the START of one episode and the START
    // of the next.
    $cycleLengths = [];
    for ($i = 1; $i < count($episodes); $i++) {
        $startPrev = new DateTime($episodes[$i - 1][0]);
        $startCurr = new DateTime($episodes[$i][0]);
        $cycleLengths[] = (int)$startPrev->diff($startCurr)->format('%a');
    }

    $avgCycleLength = $cycleLengths ? round(array_sum($cycleLengths) / count($cycleLengths)) : null;
    $avgPeriodDuration = round(array_sum($durations) / count($durations));

    $lastEpisodeStart = end($episodes)[0];
    $lastStartDate = new DateTime($lastEpisodeStart);
    $today = new DateTime('today');
    $currentCycleDay = (int)$lastStartDate->diff($today)->format('%a') + 1;

    $nextPredicted = null;
    if ($avgCycleLength) {
        $next = clone $lastStartDate;
        $next->modify("+$avgCycleLength days");
        $nextPredicted = $next->format('Y-m-d');
    }

    return [
        'has_data' => true,
        'avg_cycle_length' => $avgCycleLength,
        'avg_period_duration' => $avgPeriodDuration,
        'current_cycle_day' => $currentCycleDay,
        'next_predicted_date' => $nextPredicted,
        'last_period_start' => $lastEpisodeStart,
        'episodes_count' => count($episodes),
    ];
}
