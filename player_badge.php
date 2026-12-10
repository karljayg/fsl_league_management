<?php
/**
 * Permanent player signature image.
 * /fsl/player_badge.php?name=DarkMenace
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/team_logo.php';
require_once __DIR__ . '/includes/formatting_utils.php';
require_once __DIR__ . '/includes/season_utils.php';
require_once __DIR__ . '/includes/statistics_utils.php';
require_once __DIR__ . '/includes/player_badge_render.php';

$name = trim((string) ($_GET['name'] ?? ''));
$data = $name !== '' ? fsl_badge_load_player($db, $name) : null;

header('Content-Type: image/png');
if (!$data) {
    http_response_code(404);
    header('Cache-Control: no-store');
    fsl_badge_not_found();
    exit;
}

header('Cache-Control: public, max-age=120');
fsl_badge_render($data);
