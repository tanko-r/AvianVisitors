<?php
// Run: php tests/test_species_per_day.php  (php-cli with sqlite3)
// The species card shows each day's highest-confidence recordings only. The
// cut must happen in SQL: a busy bird can log hundreds of detections a day, so
// filtering the newest page in the browser would hide every earlier day.
declare(strict_types=1);

define('AVIAN_BIRDNET_API_LIBRARY_ONLY', true);
require dirname(__DIR__) . '/avian/api/birdnet-api.php';

$checks = 0;
function checkPerDay(bool $condition, string $message): void {
    global $checks;
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE detections (detection_id INTEGER PRIMARY KEY, Date DATE, Time TIME,
    Sci_Name TEXT, Com_Name TEXT, Confidence FLOAT, File_Name TEXT)');
$insert = $db->prepare('INSERT INTO detections (Date, Time, Sci_Name, Com_Name, Confidence, File_Name)
    VALUES (:d, :t, :s, :c, :conf, :f)');
$add = function (string $date, string $time, float $conf, string $sci = 'Cyanocitta stelleri') use ($insert): void {
    $insert->reset();
    foreach ([':d' => $date, ':t' => $time, ':s' => $sci, ':c' => 'Bird', ':conf' => $conf,
              ':f' => "$sci-$date-$time.mp3"] as $key => $value) {
        $insert->bindValue($key, $value);
    }
    $insert->execute();
};
// Busy day: 600 detections, so the newest-500 page alone never reaches day one.
for ($i = 0; $i < 600; $i++) {
    $add('2026-11-30', sprintf('%02d:%02d:%02d', intdiv($i, 3600) + 6, intdiv($i, 60) % 60, $i % 60), 0.20 + ($i % 50) / 1000);
}
$add('2026-11-30', '12:00:00', 0.97);
$add('2026-11-30', '07:00:00', 0.95);
// Quiet earlier day with seven detections and one tie on confidence.
foreach ([['08:00:00', 0.40], ['09:00:00', 0.90], ['10:00:00', 0.30], ['11:00:00', 0.80],
          ['12:00:00', 0.70], ['13:00:00', 0.60], ['14:00:00', 0.60]] as [$time, $conf]) {
    $add('2026-11-29', $time, $conf);
}
$add('2026-11-29', '09:30:00', 0.99, 'Picoides pubescens');

$all = speciesDetections($db, 'Cyanocitta stelleri', 500, 0, null);
checkPerDay(count($all) === 500, 'without per_day the newest page is unchanged');
checkPerDay(!in_array('2026-11-29', array_column($all, 'd'), true), 'newest page alone misses the earlier day');

$best = speciesDetections($db, 'Cyanocitta stelleri', 500, 0, 5);
checkPerDay(count($best) === 10, 'five recordings for each of the two days');
$day = fn(string $date) => array_values(array_filter($best, fn($r) => $r['d'] === $date));
$latest = $day('2026-11-30');
$earlier = $day('2026-11-29');
checkPerDay(count($latest) === 5 && count($earlier) === 5, 'each day is capped at five');
checkPerDay(in_array(0.97, array_map('floatval', array_column($latest, 'conf')), true), 'busy day keeps its best recording');
checkPerDay(min(array_map('floatval', array_column($latest, 'conf'))) >= 0.2489, 'busy day keeps only its top five');
$earlierConf = array_map('floatval', array_column($earlier, 'conf'));
sort($earlierConf);
checkPerDay($earlierConf == [0.6, 0.6, 0.7, 0.8, 0.9], 'earlier day keeps its five most confident recordings');
checkPerDay(!in_array('10:00:00', array_column($earlier, 't'), true)
    && !in_array('08:00:00', array_column($earlier, 't'), true), 'earlier day drops its weakest recordings');
$order = array_map(fn($r) => $r['d'] . ' ' . $r['t'], $best);
$sorted = $order;
rsort($sorted);
checkPerDay($order === $sorted, 'result stays newest first');
checkPerDay(array_keys($best[0]) === ['detection_id', 'd', 't', 'file', 'conf'], 'row shape is unchanged');
checkPerDay(!in_array('Picoides pubescens-2026-11-29-09:30:00.mp3', array_column($best, 'file'), true), 'other species stay out');
checkPerDay(count(speciesDetections($db, 'Cyanocitta stelleri', 3, 0, 5)) === 3, 'limit still applies');
checkPerDay(speciesDetections($db, 'Cyanocitta stelleri', 500, 8, 5)[0]['d'] === '2026-11-29', 'offset pages the filtered list');

echo "species per-day tests passed ({$checks} checks)\n";
