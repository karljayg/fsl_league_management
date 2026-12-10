<?php
/**
 * CLI: generate player thumbnails from Intro_Url (ffmpeg) for players missing
 * images/player_thumbnails/{sanitize(Real_Name)}.png|.jpg
 *
 * Requirements: PHP CLI, ffmpeg/ffprobe on PATH, DB credentials in config.php
 *
 * Usage:
 *   php generate_missing_player_thumbnails.php [--dry-run] [--limit=N]
 *
 * Examples:
 *   php generate_missing_player_thumbnails.php --dry-run > thumb_plan.txt 2>&1
 *   php generate_missing_player_thumbnails.php --limit=3 > thumb_run.txt 2>&1
 *   php generate_missing_player_thumbnails.php > thumb_run.txt 2>&1
 */
if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only. Run: php generate_missing_player_thumbnails.php [--dry-run] [--limit=N]\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv, true);
$limit = null;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    }
}

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/player_thumbnail.php';

$stmt = $db->query(
    'SELECT Player_ID, Real_Name, Intro_Url FROM Players ORDER BY Player_ID'
);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
if ($limit !== null && $limit > 0) {
    $rows = array_slice($rows, 0, $limit);
}

$existingLower = [];
foreach (glob(THUMBNAIL_DIR . '/*.{png,jpg,jpeg}', GLOB_BRACE) ?: [] as $f) {
    $base = pathinfo($f, PATHINFO_FILENAME);
    $existingLower[strtolower((string) $base)] = basename($f);
}

$counts = [
    'exact_exists' => 0,
    'case_exists' => 0,
    'no_intro' => 0,
    'empty_name' => 0,
    'dry_run' => 0,
    'ok' => 0,
    'fail' => 0,
];

foreach ($rows as $row) {
    $id = (int) $row['Player_ID'];
    $name = trim((string) ($row['Real_Name'] ?? ''));
    if ($name === '') {
        fwrite(STDERR, "EMPTY_NAME id={$id}\n");
        $counts['empty_name']++;
        continue;
    }

    $filename = sanitizeFilename($name);
    $pngFs = THUMBNAIL_DIR . '/' . $filename . '.png';
    $jpgFs = THUMBNAIL_DIR . '/' . $filename . '.jpg';
    $pngIsPlaceholder = file_exists($pngFs) && thumbnailIsPlaceholder($pngFs);
    if ((file_exists($pngFs) || file_exists($jpgFs)) && !$pngIsPlaceholder) {
        $counts['exact_exists']++;
        continue;
    }

    $key = strtolower($filename);
    if (isset($existingLower[$key])) {
        fwrite(
            STDERR,
            "CASE_MATCH id={$id} name=" . $name . " existing_file=" . $existingLower[$key] . " (expected {$filename}.png|.jpg)\n"
        );
        $counts['case_exists']++;
        continue;
    }

    $intro = trim((string) ($row['Intro_Url'] ?? ''));
    if ($intro === '') {
        fwrite(STDERR, "NO_INTRO id={$id} name=" . $name . "\n");
        $counts['no_intro']++;
        continue;
    }

    if ($dryRun) {
        echo "DRY_RUN id={$id} name=" . $name . " file={$filename}.png\n";
        $counts['dry_run']++;
        continue;
    }

    $path = getPlayerThumbnail($id, $intro, null, $name);
    if ($path !== null && $path !== '') {
        echo "OK id={$id} name=" . $name . " path=" . $path . "\n";
        $counts['ok']++;
        $existingLower[$key] = basename($path);
    } else {
        fwrite(STDERR, "FAIL id={$id} name=" . $name . " (ffmpeg/url issue; check PHP error_log)\n");
        $counts['fail']++;
    }
}

echo 'SUMMARY ' . json_encode($counts, JSON_UNESCAPED_SLASHES) . PHP_EOL;
