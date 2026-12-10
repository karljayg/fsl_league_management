<?php
/**
 * Team Profile Page
 * Displays comprehensive team information including roster, statistics, and match history
 */

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Include database connection
require_once 'includes/db.php';
require_once 'includes/team_logo.php';
require_once 'includes/season_utils.php';
require_once 'includes/status_badge.php';

// Include the championship JSON processor
require_once 'includes/championship_json_processor.php';
require_once 'includes/statistics_utils.php';

// Get team name from URL parameter
$teamName = isset($_GET['name']) ? $_GET['name'] : '';

if (empty($teamName)) {
    die("Error: No team specified");
}

// Connect to database
try {
    $db = new PDO("mysql:host={$db_host};dbname={$db_name}", $db_user, $db_pass);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Get team information
$teamQuery = "
    SELECT 
        t.Team_ID,
        t.Team_Name,
        t.Captain_ID,
        t.Co_Captain_ID,
        COALESCE(t.Status, 'active') AS Status,
        t.TeamLeague_Championship_Record
    FROM Teams t
    WHERE t.Team_Name = :teamName
";

try {
    $stmt = $db->prepare($teamQuery);
    $stmt->execute(['teamName' => $teamName]);
    $team = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$team) {
        die("Error: Team not found");
    }
    
    // Get team captain name
    $captainName = 'Not assigned';
    if (!empty($team['Captain_ID'])) {
        $captainQuery = "SELECT Real_Name FROM Players WHERE Player_ID = :captainId";
        $stmt = $db->prepare($captainQuery);
        $stmt->execute(['captainId' => $team['Captain_ID']]);
        $captain = $stmt->fetch(PDO::FETCH_ASSOC);
        $captainName = $captain ? $captain['Real_Name'] : 'Unknown';
    }
    
    // Get co-captain name
    $coCaptainName = 'Not assigned';
    if (!empty($team['Co_Captain_ID'])) {
        $coCaptainQuery = "SELECT Real_Name FROM Players WHERE Player_ID = :coCaptainId";
        $stmt = $db->prepare($coCaptainQuery);
        $stmt->execute(['coCaptainId' => $team['Co_Captain_ID']]);
        $coCaptain = $stmt->fetch(PDO::FETCH_ASSOC);
        $coCaptainName = $coCaptain ? $coCaptain['Real_Name'] : 'Unknown';
    }
    
    // Get all players for dropdown
    $playersQuery = "SELECT Player_ID, Real_Name FROM Players WHERE Team_ID = :teamId ORDER BY Real_Name";
    $playersStmt = $db->prepare($playersQuery);
    $playersStmt->execute(['teamId' => $team['Team_ID']]);
    $allPlayers = $playersStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Team-scoped stats from fsl_matches (only matches where player was on this team)
    $teamStatsFromMatchesQuery = "
        SELECT
            COALESCE(SUM(CASE WHEN fm.winner_team_id = :teamId THEN fm.map_win WHEN fm.loser_team_id = :teamId THEN fm.map_loss ELSE 0 END), 0) AS totalMapsW,
            COALESCE(SUM(CASE WHEN fm.winner_team_id = :teamId THEN fm.map_loss WHEN fm.loser_team_id = :teamId THEN fm.map_win ELSE 0 END), 0) AS totalMapsL,
            COALESCE(SUM(CASE WHEN fm.winner_team_id = :teamId AND fm.is_tie = 0 THEN 1 ELSE 0 END), 0) AS totalSetsW,
            COALESCE(SUM(CASE WHEN fm.loser_team_id = :teamId AND fm.is_tie = 0 THEN 1 ELSE 0 END), 0) AS totalSetsL,
            COALESCE(SUM(CASE WHEN (fm.winner_team_id = :teamId OR fm.loser_team_id = :teamId) AND fm.is_tie = 1 THEN 1 ELSE 0 END), 0) AS totalSetsT
        FROM fsl_matches fm
        WHERE (fm.winner_team_id = :teamId2 OR fm.loser_team_id = :teamId3)
          AND " . fsl_match_played_sql('fm') . "
    ";
    $stmt = $db->prepare($teamStatsFromMatchesQuery);
    $stmt->execute(['teamId' => $team['Team_ID'], 'teamId2' => $team['Team_ID'], 'teamId3' => $team['Team_ID']]);
    $teamStatsFromMatches = $stmt->fetch(PDO::FETCH_ASSOC);

    // Per-player team-scoped stats (Maps/Sets while on this team) from fsl_matches
    $teamRosterStatsSubquery = "
        SELECT Player_ID, Team_ID, SUM(MapsW) AS MapsW, SUM(MapsL) AS MapsL, SUM(SetsW) AS SetsW, SUM(SetsL) AS SetsL, SUM(SetsT) AS SetsT
        FROM (
            SELECT winner_player_id AS Player_ID, winner_team_id AS Team_ID, SUM(map_win) AS MapsW, SUM(map_loss) AS MapsL,
                SUM(CASE WHEN is_tie = 0 THEN 1 ELSE 0 END) AS SetsW, 0 AS SetsL, SUM(CASE WHEN is_tie = 1 THEN 1 ELSE 0 END) AS SetsT
            FROM fsl_matches WHERE winner_team_id IS NOT NULL AND " . fsl_match_played_sql() . "
            GROUP BY winner_player_id, winner_team_id
            UNION ALL
            SELECT loser_player_id, loser_team_id, SUM(map_loss), SUM(map_win),
                0, SUM(CASE WHEN is_tie = 0 THEN 1 ELSE 0 END), SUM(CASE WHEN is_tie = 1 THEN 1 ELSE 0 END)
            FROM fsl_matches WHERE loser_team_id IS NOT NULL AND " . fsl_match_played_sql() . "
            GROUP BY loser_player_id, loser_team_id
        ) raw
        GROUP BY Player_ID, Team_ID
    ";
    // Get team roster with stats from fsl_matches (team-scoped), Division/Race from FSL_STATISTICS
    $rosterQuery = "
        SELECT 
            p.Player_ID,
            p.Real_Name,
            s.Division,
            s.Race,
            COALESCE(s.MapsW, 0) AS StatMapsW,
            COALESCE(s.MapsL, 0) AS StatMapsL,
            COALESCE(ts.MapsW, 0) AS MapsW,
            COALESCE(ts.MapsL, 0) AS MapsL,
            COALESCE(ts.SetsW, 0) AS SetsW,
            COALESCE(ts.SetsL, 0) AS SetsL,
            COALESCE(ts.SetsT, 0) AS SetsT,
            p.Status
        FROM Players p
        LEFT JOIN FSL_STATISTICS s ON p.Player_ID = s.Player_ID
        LEFT JOIN ($teamRosterStatsSubquery) ts ON ts.Player_ID = p.Player_ID AND ts.Team_ID = :teamId
        WHERE p.Team_ID = :teamId AND p.Status = 'active'
        ORDER BY 
            CASE WHEN p.Player_ID = :captainId THEN 1 
                 WHEN p.Player_ID = :coCaptainId THEN 2 
                 ELSE 3 END, 
            s.Division, p.Real_Name
    ";
    
    $stmt = $db->prepare($rosterQuery);
    $stmt->execute(['teamId' => $team['Team_ID'], 'captainId' => $team['Captain_ID'], 'coCaptainId' => $team['Co_Captain_ID']]);
    $roster = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get inactive players (team-scoped stats from fsl_matches)
    $inactiveQuery = "
        SELECT 
            p.Player_ID,
            p.Real_Name,
            s.Division,
            s.Race,
            COALESCE(s.MapsW, 0) AS StatMapsW,
            COALESCE(s.MapsL, 0) AS StatMapsL,
            COALESCE(ts.MapsW, 0) AS MapsW,
            COALESCE(ts.MapsL, 0) AS MapsL,
            COALESCE(ts.SetsW, 0) AS SetsW,
            COALESCE(ts.SetsL, 0) AS SetsL,
            COALESCE(ts.SetsT, 0) AS SetsT
        FROM Players p
        LEFT JOIN FSL_STATISTICS s ON p.Player_ID = s.Player_ID
        LEFT JOIN ($teamRosterStatsSubquery) ts ON ts.Player_ID = p.Player_ID AND ts.Team_ID = :teamId
        WHERE p.Team_ID = :teamId AND p.Status = 'inactive'
        ORDER BY s.Division, p.Real_Name
    ";
    
    $stmt = $db->prepare($inactiveQuery);
    $stmt->execute(['teamId' => $team['Team_ID']]);
    $inactivePlayers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get team match history (last 10 matches) — filter by team at time of match
    $matchesQuery = "
        SELECT 
            fm.fsl_match_id,
            fm.season,
            fm.season_extra_info,
            fm.map_win,
            fm.map_loss,
            fm.is_tie,
            p_w.Real_Name AS winner_name,
            fm.winner_team_id,
            t_w.Team_Name AS winner_team,
            fm.winner_race,
            p_l.Real_Name AS loser_name,
            fm.loser_team_id,
            t_l.Team_Name AS loser_team,
            fm.loser_race,
            fm.source,
            fm.vod
        FROM fsl_matches fm
        JOIN Players p_w ON fm.winner_player_id = p_w.Player_ID
        JOIN Players p_l ON fm.loser_player_id = p_l.Player_ID
        LEFT JOIN Teams t_w ON fm.winner_team_id = t_w.Team_ID
        LEFT JOIN Teams t_l ON fm.loser_team_id = t_l.Team_ID
        WHERE (fm.winner_team_id = :teamId OR fm.loser_team_id = :teamId)
          AND " . fsl_match_played_sql('fm') . "
        ORDER BY fm.fsl_match_id DESC
        LIMIT 10
    ";
    
    $stmt = $db->prepare($matchesQuery);
    $stmt->execute(['teamId' => $team['Team_ID']]);
    $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Team statistics from fsl_matches (team at time of match)
    $teamStats = [
        'totalMapsW' => (int) ($teamStatsFromMatches['totalMapsW'] ?? 0),
        'totalMapsL' => (int) ($teamStatsFromMatches['totalMapsL'] ?? 0),
        'totalSetsW' => (int) ($teamStatsFromMatches['totalSetsW'] ?? 0),
        'totalSetsL' => (int) ($teamStatsFromMatches['totalSetsL'] ?? 0),
        'totalSetsT' => (int) ($teamStatsFromMatches['totalSetsT'] ?? 0),
        'players' => count($roster) > 0
            ? count($roster)
            : count(array_unique(array_column($inactivePlayers, 'Player_ID')))
    ];
    
    $teamStats['mapWinRate'] = $teamStats['totalMapsW'] + $teamStats['totalMapsL'] > 0 
        ? round(($teamStats['totalMapsW'] / ($teamStats['totalMapsW'] + $teamStats['totalMapsL'])) * 100, 1) 
        : 0;
        
    $teamStats['setWinRate'] = $teamStats['totalSetsW'] + $teamStats['totalSetsL'] > 0 
        ? round(($teamStats['totalSetsW'] / ($teamStats['totalSetsW'] + $teamStats['totalSetsL'])) * 100, 1) 
        : 0;
    
    // Get current season
    $currentSeason = getCurrentSeason($db);
    $isActiveTeam = (($team['Status'] ?? 'active') === 'active');

    // Completed W-L by season (newest first)
    $seasonHistoryQuery = "
        SELECT
            season,
            SUM(CASE WHEN winner_team_id = :winTeam THEN 1 ELSE 0 END) AS wins,
            SUM(CASE WHEN winner_team_id IS NOT NULL AND winner_team_id != :lossTeam THEN 1 ELSE 0 END) AS losses
        FROM fsl_schedule
        WHERE status = 'completed'
          AND (team1_id = :team1 OR team2_id = :team2)
        GROUP BY season
        ORDER BY season DESC
    ";
    $stmt = $db->prepare($seasonHistoryQuery);
    $stmt->execute([
        'winTeam' => $team['Team_ID'],
        'lossTeam' => $team['Team_ID'],
        'team1' => $team['Team_ID'],
        'team2' => $team['Team_ID'],
    ]);
    $seasonHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $latestSeason = $currentSeason;
    if (!$isActiveTeam && !empty($seasonHistory)) {
        $latestSeason = (int) $seasonHistory[0]['season'];
    }

    $seasonWins = 0;
    $seasonLosses = 0;
    $previousSeasonRecords = [];
    foreach ($seasonHistory as $row) {
        $seasonNum = (int) $row['season'];
        if ($seasonNum === (int) $latestSeason) {
            $seasonWins = (int) ($row['wins'] ?? 0);
            $seasonLosses = (int) ($row['losses'] ?? 0);
        } elseif ($seasonNum < (int) $latestSeason) {
            $previousSeasonRecords[] = $row;
        }
    }
    
    // Get recent team matches (completed from fsl_schedule) for the displayed season
    $recentTeamMatchesQuery = "
        SELECT 
            s.schedule_id,
            s.week_number,
            s.match_date,
            s.team1_score,
            s.team2_score,
            s.winner_team_id,
            s.notes,
            COALESCE(t1.Team_Name, 'Unknown Team') as team1_name,
            COALESCE(t2.Team_Name, 'Unknown Team') as team2_name,
            COALESCE(tw.Team_Name, 'Unknown Team') as winner_name
        FROM fsl_schedule s
        LEFT JOIN Teams t1 ON s.team1_id = t1.Team_ID
        LEFT JOIN Teams t2 ON s.team2_id = t2.Team_ID
        LEFT JOIN Teams tw ON s.winner_team_id = tw.Team_ID
        WHERE s.season = :latestSeason 
        AND (s.team1_id = :teamId OR s.team2_id = :teamId)
        AND s.status = 'completed'
        ORDER BY s.week_number DESC
        LIMIT 5
    ";
    
    $stmt = $db->prepare($recentTeamMatchesQuery);
    $stmt->execute(['teamId' => $team['Team_ID'], 'latestSeason' => $latestSeason]);
    $recentTeamMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get upcoming team schedule (scheduled from fsl_schedule)
    $upcomingScheduleQuery = "
        SELECT 
            s.schedule_id,
            s.week_number,
            s.match_date,
            s.status,
            s.notes,
            COALESCE(t1.Team_Name, 'Unknown Team') as team1_name,
            COALESCE(t2.Team_Name, 'Unknown Team') as team2_name,
            CASE 
                WHEN s.team1_id = :teamId THEN COALESCE(t2.Team_Name, 'Unknown Team')
                ELSE COALESCE(t1.Team_Name, 'Unknown Team')
            END as opponent_name
        FROM fsl_schedule s
        LEFT JOIN Teams t1 ON s.team1_id = t1.Team_ID
        LEFT JOIN Teams t2 ON s.team2_id = t2.Team_ID
        WHERE s.season = :currentSeason 
        AND (s.team1_id = :teamId OR s.team2_id = :teamId)
        AND s.status IN ('scheduled', 'in_progress')
        ORDER BY s.week_number ASC
        LIMIT 5
    ";
    
    $stmt = $db->prepare($upcomingScheduleQuery);
    $stmt->execute(['teamId' => $team['Team_ID'], 'currentSeason' => $currentSeason]);
    $upcomingSchedule = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Handle form submission for updating captains
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Convert empty strings to NULL
        $newCaptainId = !empty($_POST['captain_id']) ? $_POST['captain_id'] : null;
        $newCoCaptainId = !empty($_POST['co_captain_id']) ? $_POST['co_captain_id'] : null;

        $updateQuery = "UPDATE Teams SET Captain_ID = :captainId, Co_Captain_ID = :coCaptainId WHERE Team_ID = :teamId";
        $updateStmt = $db->prepare($updateQuery);
        $updateStmt->execute(['captainId' => $newCaptainId, 'coCaptainId' => $newCoCaptainId, 'teamId' => $team['Team_ID']]);

        // Refresh the page to show updated data
        header("Location: view_team.php?name=" . urlencode($teamName));
        exit;
    }
    
} catch (PDOException $e) {
    die("Query failed: " . $e->getMessage());
}

// Set page title
$pageTitle = "Team Profile - " . htmlspecialchars($teamName);

// Include header
include 'includes/header.php';

// Check if the user has permission using the new RBAC system
$hasPermission = false;
if (isset($_SESSION['user_id'])) {
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) as cnt
            FROM ws_user_roles ur
            JOIN ws_role_permissions rp ON ur.role_id = rp.role_id
            JOIN ws_permissions p ON rp.permission_id = p.permission_id
            WHERE ur.user_id = ? AND p.permission_name = ?
        ");
        $stmt->execute([$_SESSION['user_id'], 'edit player, team, stats']);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($result && $result['cnt'] > 0) {
            $hasPermission = true;
        }
    } catch (PDOException $e) {
        // Silently fail, user won't have edit permissions
        error_log("Permission check failed in view_team.php: " . $e->getMessage());
    }
}

function fsl_division_rank($division): int {
    $order = ['S' => 0, 'A' => 1, 'B' => 2];
    $key = strtoupper(trim((string) $division));
    return $order[$key] ?? 99;
}

/**
 * One summary row per player: highest division, most-played race.
 * Extra division/race rows stay available for the expand control.
 * Map totals used to pick the race come from FSL_STATISTICS; duplicate
 * division/race rows keep the larger map total so they are not double-counted.
 */
function fsl_group_roster_by_player(array $rows, $captainId, $coCaptainId): array {
    $players = [];
    foreach ($rows as $row) {
        $id = $row['Player_ID'];
        if (!isset($players[$id])) {
            $players[$id] = [
                'Player_ID' => $id,
                'Real_Name' => $row['Real_Name'],
                'MapsW' => (int) ($row['MapsW'] ?? 0),
                'MapsL' => (int) ($row['MapsL'] ?? 0),
                'SetsW' => (int) ($row['SetsW'] ?? 0),
                'SetsL' => (int) ($row['SetsL'] ?? 0),
                'SetsT' => (int) ($row['SetsT'] ?? 0),
                'entries' => [],
            ];
        }
        $div = trim((string) ($row['Division'] ?? ''));
        $race = trim((string) ($row['Race'] ?? ''));
        if ($div === '' && $race === '') {
            continue;
        }
        $key = $div . '|' . $race;
        $maps = (int) ($row['StatMapsW'] ?? 0) + (int) ($row['StatMapsL'] ?? 0);
        if (!isset($players[$id]['entries'][$key]) || $maps > $players[$id]['entries'][$key]['maps']) {
            $players[$id]['entries'][$key] = [
                'Division' => $div,
                'Race' => $race,
                'maps' => $maps,
            ];
        }
    }

    foreach ($players as &$player) {
        $entries = array_values($player['entries']);
        $bestDiv = '';
        $bestDivRank = 999;
        $raceMaps = [];
        $raceBestDiv = [];
        foreach ($entries as $entry) {
            if ($entry['Division'] !== '') {
                $rank = fsl_division_rank($entry['Division']);
                if ($rank < $bestDivRank) {
                    $bestDivRank = $rank;
                    $bestDiv = $entry['Division'];
                }
            }
            if ($entry['Race'] === '') {
                continue;
            }
            $raceMaps[$entry['Race']] = ($raceMaps[$entry['Race']] ?? 0) + $entry['maps'];
            $rank = fsl_division_rank($entry['Division']);
            if (!isset($raceBestDiv[$entry['Race']]) || $rank < $raceBestDiv[$entry['Race']]) {
                $raceBestDiv[$entry['Race']] = $rank;
            }
        }

        $bestRace = '';
        $bestRaceMaps = -1;
        $bestRaceDiv = 999;
        foreach ($raceMaps as $race => $maps) {
            $divRank = $raceBestDiv[$race] ?? 999;
            $betterMaps = $maps > $bestRaceMaps;
            $sameMapsBetterDiv = $maps === $bestRaceMaps && $divRank < $bestRaceDiv;
            $sameTieAlpha = $maps === $bestRaceMaps && $divRank === $bestRaceDiv && ($bestRace === '' || strcmp($race, $bestRace) < 0);
            if ($betterMaps || $sameMapsBetterDiv || $sameTieAlpha) {
                $bestRace = $race;
                $bestRaceMaps = $maps;
                $bestRaceDiv = $divRank;
            }
        }

        $player['Division'] = $bestDiv;
        $player['Race'] = $bestRace;
        $matchedSummary = false;
        $extras = [];
        foreach ($entries as $entry) {
            if (!$matchedSummary && $bestDiv !== '' && $bestRace !== '' && $entry['Division'] === $bestDiv && $entry['Race'] === $bestRace) {
                $matchedSummary = true;
                continue;
            }
            $extras[] = $entry;
        }
        if (!$matchedSummary) {
            $extras = $entries;
        }
        usort($extras, function ($a, $b) {
            $byDiv = fsl_division_rank($a['Division']) <=> fsl_division_rank($b['Division']);
            if ($byDiv !== 0) {
                return $byDiv;
            }
            return strcmp($a['Race'], $b['Race']);
        });
        $player['extras'] = $extras;
        unset($player['entries']);
    }
    unset($player);

    $captainKey = trim((string) $captainId);
    $coCaptainKey = trim((string) $coCaptainId);
    $grouped = array_values($players);
    usort($grouped, function ($a, $b) use ($captainKey, $coCaptainKey) {
        $role = function ($id) use ($captainKey, $coCaptainKey) {
            $key = trim((string) $id);
            if ($captainKey !== '' && $key === $captainKey) {
                return 0;
            }
            if ($coCaptainKey !== '' && $key === $coCaptainKey) {
                return 1;
            }
            return 2;
        };
        $byRole = $role($a['Player_ID']) <=> $role($b['Player_ID']);
        if ($byRole !== 0) {
            return $byRole;
        }
        return strcasecmp((string) $a['Real_Name'], (string) $b['Real_Name']);
    });

    return $grouped;
}

$rosterPlayers = fsl_group_roster_by_player($roster, $team['Captain_ID'], $team['Co_Captain_ID']);
$rosterMemberCount = count($rosterPlayers);
$inactivePlayersGrouped = fsl_group_roster_by_player($inactivePlayers, $team['Captain_ID'], $team['Co_Captain_ID']);
$inactiveMemberCount = count($inactivePlayersGrouped);

// Add a helper function to extract domain name from URL
function getDomainFromUrl($url) {
    if (empty($url)) return '';
    
    // Parse the URL to get the host
    $parsedUrl = parse_url($url);
    
    if (isset($parsedUrl['host'])) {
        // Remove 'www.' if present
        $domain = preg_replace('/^www\./', '', $parsedUrl['host']);
        // Capitalize the first letter
        return ucfirst($domain);
    }
    
    return 'Link'; // Fallback
}

// Add helper functions for championship records
function formatTeamChampionshipRecord($jsonData, $outputMode = 2) {
    return processChampionshipJSON($jsonData, $outputMode);
}

$renderSeasonRecordRows = function () use ($latestSeason, $seasonWins, $seasonLosses, $previousSeasonRecords) {
    ?>
    <tr>
        <th><a href="fsl_schedule.php?season=<?= (int) $latestSeason ?>" style="color: inherit; text-decoration: none;">Season <?= (int) $latestSeason ?> Record:</a></th>
        <td><a href="fsl_schedule.php?season=<?= (int) $latestSeason ?>" style="color: inherit; text-decoration: none;"><?= (int) $seasonWins ?> - <?= (int) $seasonLosses ?></a></td>
    </tr>
    <?php if (!empty($previousSeasonRecords)): ?>
    <tr>
        <th>Previous seasons:</th>
        <td class="season-history">
            <?php foreach ($previousSeasonRecords as $i => $prev): ?>
                <?php if ($i > 0): ?><span class="text-muted px-1">·</span><?php endif; ?>
                <a href="fsl_schedule.php?season=<?= (int) $prev['season'] ?>" class="season-history-link"><?= 'S' . (int) $prev['season'] . ' ' . (int) $prev['wins'] . '–' . (int) $prev['losses'] ?></a>
            <?php endforeach; ?>
        </td>
    </tr>
    <?php endif;
};
?>

<div class="container mt-4">
    <?php $teamLogo = getTeamLogo($teamName); ?>
    <div class="team-header-container">
        <?php if ($teamLogo): ?>
        <img src="<?= htmlspecialchars($teamLogo) ?>" alt="<?= htmlspecialchars($teamName) ?>" class="team-header-logo">
        <?php endif; ?>
        <h1><?= htmlspecialchars($teamName) ?></h1>
    </div>
    
    <div class="team-profile-container">
        <!-- Team Information Card -->
        <div class="card mb-4">
            <div class="card-header bg-dark text-light">
                <h2>Team Information</h2>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-12">
                        <?php
                        // Display the form only if the user has the required permission
                        if ($hasPermission):
                            ?>
                            <form method="POST" action="">
                                <table class="table table-dark table-striped">
                                    <tr>
                                        <th>Status:</th>
                                        <td><?= fsl_status_badge($team['Status'] ?? 'active') ?></td>
                                    </tr>
                                    <tr>
                                        <th>Team Captain:</th>
                                        <td>
                                            <select name="captain_id" class="form-control">
                                                <option value="">Not assigned</option>
                                                <?php foreach ($allPlayers as $player): ?>
                                                    <option value="<?= $player['Player_ID'] ?>" <?= $player['Player_ID'] == $team['Captain_ID'] ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($player['Real_Name'] ?? 'Unknown Player') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Co-Captain:</th>
                                        <td>
                                            <select name="co_captain_id" class="form-control">
                                                <option value="">Not assigned</option>
                                                <?php foreach ($allPlayers as $player): ?>
                                                    <option value="<?= $player['Player_ID'] ?>" <?= $player['Player_ID'] == $team['Co_Captain_ID'] ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($player['Real_Name'] ?? 'Unknown Player') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td colspan="2" class="text-center">
                                            <button type="submit" class="btn btn-primary">Update Captains</button>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Total Players:</th>
                                        <td><?= $teamStats['players'] ?></td>
                                    </tr>
                                    <tr>
                                        <th>Maps W-L:</th>
                                        <td><?= $teamStats['totalMapsW'] ?>-<?= $teamStats['totalMapsL'] ?> (<?= $teamStats['mapWinRate'] ?>%)</td>
                                    </tr>
                                    <tr>
                                        <th>Sets W-L-T:</th>
                                        <td><?= fsl_set_record($teamStats['totalSetsW'], $teamStats['totalSetsL'], $teamStats['totalSetsT']) ?> (<?= $teamStats['setWinRate'] ?>%)</td>
                                    </tr>
                                    <?php $renderSeasonRecordRows(); ?>
                                </table>
                            </form>
                            <?php
                        else:
                            ?>
                            <table class="table table-dark table-striped">
                                <tr>
                                    <th>Status:</th>
                                    <td><?= fsl_status_badge($team['Status'] ?? 'active') ?></td>
                                </tr>
                                <tr>
                                    <th>Team Captain:</th>
                                    <td><?= htmlspecialchars($captainName) ?></td>
                                </tr>
                                <tr>
                                    <th>Co-Captain:</th>
                                    <td><?= htmlspecialchars($coCaptainName) ?></td>
                                </tr>
                                <tr>
                                    <th>Total Players:</th>
                                    <td><?= $teamStats['players'] ?></td>
                                </tr>
                                <tr>
                                    <th>Maps W-L:</th>
                                    <td><?= $teamStats['totalMapsW'] ?>-<?= $teamStats['totalMapsL'] ?> (<?= $teamStats['mapWinRate'] ?>%)</td>
                                </tr>
                                <tr>
                                    <th>Sets W-L-T:</th>
                                    <td><?= fsl_set_record($teamStats['totalSetsW'], $teamStats['totalSetsL'], $teamStats['totalSetsT']) ?> (<?= $teamStats['setWinRate'] ?>%)</td>
                                </tr>
                                <?php $renderSeasonRecordRows(); ?>
                            </table>
                            <?php
                        endif;
                        ?>
                        
                        <!-- Championship Records -->
                        <div class="championship-container mt-4">
                            <?php if (!empty($team['TeamLeague_Championship_Record']) && $team['TeamLeague_Championship_Record'] !== 'None' && $team['TeamLeague_Championship_Record'] !== 'null'): ?>
                            <div class="championship-record">
                                <label>Team Championship Record:</label>
                                <span><?= formatTeamChampionshipRecord($team['TeamLeague_Championship_Record']) ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Recent Team Matches Card -->
        <div class="card mb-4">
            <div class="card-header bg-dark text-light">
                <h2><?= (!$isActiveTeam && (int) $latestSeason !== (int) $currentSeason) ? ('Season ' . (int) $latestSeason . ' Matches') : 'Recent Team Matches' ?></h2>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover">
                        <thead>
                            <tr>
                                <th>Week</th>
                                <th>Date</th>
                                <th>Opponent</th>
                                <th>Score</th>
                                <th>Result</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentTeamMatches)): ?>
                            <tr>
                                <td colspan="6" class="text-center">No recent team matches found</td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($recentTeamMatches as $teamMatch): ?>
                                <?php 
                                    $isWin = $teamMatch['winner_team_id'] == $team['Team_ID'];
                                    $opponent = $teamMatch['team1_name'] == $teamName ? $teamMatch['team2_name'] : $teamMatch['team1_name'];
                                    $opponent = $opponent ?: 'Unknown Team';
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($teamMatch['week_number'] ?? 'N/A') ?></td>
                                    <td><?= htmlspecialchars($teamMatch['match_date'] ?? 'TBD') ?></td>
                                    <td><a href="view_team.php?name=<?= urlencode($opponent) ?>" class="player-link"><?= htmlspecialchars($opponent) ?></a></td>
                                    <td>
                                        <span class="<?= $isWin ? 'match-win' : 'match-loss' ?>">
                                            <?= htmlspecialchars($teamMatch['team1_score'] ?? 0) ?>-<?= htmlspecialchars($teamMatch['team2_score'] ?? 0) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="<?= $isWin ? 'match-win' : 'match-loss' ?>">
                                            <?= $isWin ? 'WIN' : 'LOSS' ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars($teamMatch['notes'] ?? '') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <?php if (!empty($upcomingSchedule)): ?>
        <!-- Upcoming Schedule Card -->
        <div class="card mb-4">
            <div class="card-header bg-dark text-light">
                <h2>Upcoming Schedule</h2>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover">
                        <thead>
                            <tr>
                                <th>Week</th>
                                <th>Date</th>
                                <th>Opponent</th>
                                <th>Status</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($upcomingSchedule)): ?>
                            <tr>
                                <td colspan="5" class="text-center">No upcoming matches scheduled</td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($upcomingSchedule as $upcoming): ?>
                                <tr>
                                    <td><?= htmlspecialchars($upcoming['week_number'] ?? 'N/A') ?></td>
                                    <td><?= htmlspecialchars($upcoming['match_date'] ?? 'TBD') ?></td>
                                    <td><a href="view_team.php?name=<?= urlencode($upcoming['opponent_name'] ?? 'Unknown Team') ?>" class="player-link"><?= htmlspecialchars($upcoming['opponent_name'] ?? 'Unknown Team') ?></a></td>
                                    <td>
                                        <span class="status-badge status-<?= htmlspecialchars($upcoming['status'] ?? 'unknown') ?>">
                                            <?= htmlspecialchars(ucfirst($upcoming['status'] ?? 'unknown')) ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars($upcoming['notes'] ?? '') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- Team Roster Card -->
        <div class="card mb-4">
            <div class="card-header bg-dark text-light">
                <h2>Team Roster <span class="roster-count">(<?= (int) $rosterMemberCount ?>)</span></h2>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover">
                        <thead>
                            <tr>
                                <th>Player</th>
                                <th>Division</th>
                                <th>Race</th>
                                <th>Maps W-L</th>
                                <th>Sets W-L</th>
                                <th>Win Rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rosterPlayers)): ?>
                            <tr>
                                <td colspan="6" class="text-center">No players found</td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($rosterPlayers as $player): ?>
                                <?php
                                    $mapWinRate = ($player['MapsW'] ?? 0) + ($player['MapsL'] ?? 0) > 0
                                        ? round((($player['MapsW'] ?? 0) / (($player['MapsW'] ?? 0) + ($player['MapsL'] ?? 0))) * 100, 1)
                                        : 0;
                                    $extras = $player['extras'] ?? [];
                                    $roleTitle = $player['Player_ID'] == $team['Captain_ID'] ? 'Captain' : ($player['Player_ID'] == $team['Co_Captain_ID'] ? 'Co-captain' : '');
                                ?>
                                <tr class="roster-player">
                                    <td>
                                        <?php if (!empty($extras)): ?>
                                        <button type="button" class="roster-toggle" aria-expanded="false" aria-label="Show other divisions and races">+</button>
                                        <?php else: ?>
                                        <span class="roster-toggle-spacer" aria-hidden="true"></span>
                                        <?php endif; ?>
                                        <a href="view_player.php?name=<?= urlencode($player['Real_Name'] ?? 'Unknown Player') ?>" class="player-link" title="<?= htmlspecialchars($roleTitle) ?>">
                                            <?= htmlspecialchars($player['Real_Name'] ?? 'Unknown Player') ?>
                                        </a>
                                    </td>
                                    <td>
                                        <div class="roster-line" title="Highest division">
                                            <?php if (!empty($player['Division'])): ?>
                                            <span class="division-badge division-<?= htmlspecialchars($player['Division']) ?>">
                                                <?= htmlspecialchars($player['Division']) ?>
                                            </span>
                                            <?php else: ?>
                                            N/A
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($extras)): ?>
                                        <div class="roster-more d-none">
                                            <?php foreach ($extras as $extra): ?>
                                            <div class="roster-line">
                                                <?php if (!empty($extra['Division'])): ?>
                                                <span class="division-badge division-<?= htmlspecialchars($extra['Division']) ?>">
                                                    <?= htmlspecialchars($extra['Division']) ?>
                                                </span>
                                                <?php else: ?>
                                                N/A
                                                <?php endif; ?>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="roster-line" title="Most played race">
                                            <?= htmlspecialchars($player['Race'] !== '' ? $player['Race'] : 'N/A') ?>
                                        </div>
                                        <?php if (!empty($extras)): ?>
                                        <div class="roster-more d-none">
                                            <?php foreach ($extras as $extra): ?>
                                            <div class="roster-line"><?= htmlspecialchars($extra['Race'] !== '' ? $extra['Race'] : 'N/A') ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= ($player['MapsW'] ?? 0) ?>-<?= ($player['MapsL'] ?? 0) ?></td>
                                    <td><?= fsl_set_record((int) ($player['SetsW'] ?? 0), (int) ($player['SetsL'] ?? 0), (int) ($player['SetsT'] ?? 0)) ?></td>
                                    <td><?= $mapWinRate ?>%</td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <!-- Inactive Players Card -->
        <div class="card mb-4">
            <div class="card-header bg-dark text-light">
                <h2>Inactive Players <span class="roster-count">(<?= (int) $inactiveMemberCount ?>)</span></h2>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover">
                        <thead>
                            <tr>
                                <th>Player</th>
                                <th>Division</th>
                                <th>Race</th>
                                <th>Maps W-L</th>
                                <th>Sets W-L</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($inactivePlayersGrouped)): ?>
                            <tr>
                                <td colspan="5" class="text-center">No inactive players found</td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($inactivePlayersGrouped as $player): ?>
                                <?php $extras = $player['extras'] ?? []; ?>
                                <tr class="roster-player">
                                    <td>
                                        <?php if (!empty($extras)): ?>
                                        <button type="button" class="roster-toggle" aria-expanded="false" aria-label="Show other divisions and races">+</button>
                                        <?php else: ?>
                                        <span class="roster-toggle-spacer" aria-hidden="true"></span>
                                        <?php endif; ?>
                                        <a href="view_player.php?name=<?= urlencode($player['Real_Name'] ?? 'Unknown Player') ?>" class="player-link">
                                            <?= htmlspecialchars($player['Real_Name'] ?? 'Unknown Player') ?>
                                        </a>
                                    </td>
                                    <td>
                                        <div class="roster-line" title="Highest division">
                                            <?php if (!empty($player['Division'])): ?>
                                            <span class="division-badge division-<?= htmlspecialchars($player['Division']) ?>">
                                                <?= htmlspecialchars($player['Division']) ?>
                                            </span>
                                            <?php else: ?>
                                            N/A
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($extras)): ?>
                                        <div class="roster-more d-none">
                                            <?php foreach ($extras as $extra): ?>
                                            <div class="roster-line">
                                                <?php if (!empty($extra['Division'])): ?>
                                                <span class="division-badge division-<?= htmlspecialchars($extra['Division']) ?>">
                                                    <?= htmlspecialchars($extra['Division']) ?>
                                                </span>
                                                <?php else: ?>
                                                N/A
                                                <?php endif; ?>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="roster-line" title="Most played race">
                                            <?= htmlspecialchars($player['Race'] !== '' ? $player['Race'] : 'N/A') ?>
                                        </div>
                                        <?php if (!empty($extras)): ?>
                                        <div class="roster-more d-none">
                                            <?php foreach ($extras as $extra): ?>
                                            <div class="roster-line"><?= htmlspecialchars($extra['Race'] !== '' ? $extra['Race'] : 'N/A') ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= ($player['MapsW'] ?? 0) ?>-<?= ($player['MapsL'] ?? 0) ?></td>
                                    <td><?= fsl_set_record((int) ($player['SetsW'] ?? 0), (int) ($player['SetsL'] ?? 0), (int) ($player['SetsT'] ?? 0)) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <!-- Recent Individual Matches Card -->
        <div class="card mb-4">
            <div class="card-header bg-dark text-light">
                <h2>Recent Individual Matches</h2>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover">
                        <thead>
                            <tr>
                                <th>Match ID</th>
                                <th>Season</th>
                                <th>Winner</th>
                                <th>Loser</th>
                                <th>Score</th>
                                <th>Links</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($matches)): ?>
                            <tr>
                                <td colspan="6" class="text-center">No matches found</td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($matches as $match): ?>
                                <tr>
                                    <td><?= htmlspecialchars($match['fsl_match_id'] ?? 'N/A') ?></td>
                                    <td><?= htmlspecialchars($match['season'] ?? 'N/A') ?> <?= htmlspecialchars($match['season_extra_info'] ?? '') ?></td>
                                    <td>
                                        <a href="view_player.php?name=<?= urlencode($match['winner_name'] ?? 'Unknown Player') ?>" class="player-link">
                                            <?= htmlspecialchars($match['winner_name'] ?? 'Unknown Player') ?>
                                        </a>
                                        <small>(<?= htmlspecialchars($match['winner_race'] ?? 'N/A') ?>)</small>
                                    </td>
                                    <td>
                                        <a href="view_player.php?name=<?= urlencode($match['loser_name'] ?? 'Unknown Player') ?>" class="player-link">
                                            <?= htmlspecialchars($match['loser_name'] ?? 'Unknown Player') ?>
                                        </a>
                                        <small>(<?= htmlspecialchars($match['loser_race'] ?? 'N/A') ?>)</small>
                                    </td>
                                    <td>
                                        <?php $seriesTie = fsl_match_is_tie($match); ?>
                                        <span class="<?= $seriesTie ? 'match-tie' : ($match['winner_team_id'] == $team['Team_ID'] ? 'match-win' : 'match-loss') ?>">
                                            <?= htmlspecialchars($match['map_win'] ?? 0) ?>-<?= htmlspecialchars($match['map_loss'] ?? 0) ?><?= $seriesTie ? ' tie' : '' ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if (!empty($match['source'])): ?>
                                        <a href="<?= htmlspecialchars($match['source']) ?>" target="_blank" class="btn btn-sm btn-primary">
                                            <?= htmlspecialchars(getDomainFromUrl($match['source'])) ?>
                                        </a>
                                        <?php endif; ?>
                                        <?php if (!empty($match['vod'])): ?>
                                        <a href="<?= htmlspecialchars($match['vod']) ?>" target="_blank" class="btn btn-sm btn-danger">
                                            <?= htmlspecialchars(getDomainFromUrl($match['vod'])) ?>
                                        </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
<?= fsl_status_badge_css() ?>
.team-header-container {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 20px;
    margin-bottom: 20px;
}

.team-header-logo {
    width: 120px;
    height: 120px;
    border-radius: 12px;
    object-fit: cover;
    border: 3px solid rgba(0, 212, 255, 0.5);
    box-shadow: 0 5px 20px rgba(0, 0, 0, 0.4);
}

.team-header-container h1 {
    margin: 0;
    color: #00d4ff;
    text-shadow: 0 0 15px #00d4ff;
}

.team-profile-container {
    background: rgba(0, 0, 0, 0.2);
    border-radius: 10px;
    padding: 20px;
    margin-bottom: 30px;
}

.card {
    background: rgba(30, 30, 40, 0.7);
    border: none;
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 5px 15px rgba(0, 0, 0, 0.3);
}

.card-header {
    background: rgba(0, 0, 0, 0.4) !important;
    border-bottom: 2px solid #00d4ff;
}

.card-header h2 {
    font-size: 1.5rem;
    margin: 0;
    color: #00d4ff;
}

.roster-count {
    font-size: 1rem;
    font-weight: 500;
    color: #cfd4dc;
}

.roster-toggle,
.roster-toggle-spacer {
    display: inline-block;
    width: 1.35rem;
    margin-right: 0.2rem;
    text-align: center;
    vertical-align: middle;
}

.roster-toggle {
    padding: 0;
    border: 0;
    background: transparent;
    color: #00d4ff;
    font-weight: 700;
    font-size: 1.15rem;
    line-height: 1;
}

.roster-toggle:hover,
.roster-toggle:focus {
    color: #ffffff;
    outline: none;
    text-decoration: none;
}

.roster-player td {
    vertical-align: top;
}

.roster-player td:first-child {
    white-space: nowrap;
}

.roster-line {
    min-height: 1.6rem;
    display: flex;
    align-items: center;
}

.roster-more .roster-line {
    margin-top: 0.35rem;
}

.player-link {
    color: #00d4ff;
    text-decoration: none;
    transition: all 0.3s ease;
}

.player-link:hover {
    color: #ffffff;
    text-shadow: 0 0 5px #00d4ff;
}

.division-badge {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 4px;
    font-size: 0.85em;
    font-weight: bold;
}

.division-S {
    background-color: #ff6f61;
    color: #fff;
}

.division-A {
    background-color: #ffcc00;
    color: #000;
}

.division-B {
    background-color: #00d4ff;
    color: #000;
}

/* Match win/loss indicator */
.match-win {
    color: #28a745;
    font-weight: bold;
}

.match-loss {
    color: #dc3545;
    font-weight: bold;
}

/* Status badges for upcoming matches */
.status-badge {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 4px;
    font-size: 0.85em;
    font-weight: bold;
}

.status-scheduled {
    background-color: #007bff;
    color: #fff;
}

.status-in_progress {
    background-color: #ffc107;
    color: #000;
}

.status-completed {
    background-color: #28a745;
    color: #fff;
}

.status-cancelled {
    background-color: #dc3545;
    color: #fff;
}

/* Table styling - consistent across all tables */
.table-dark {
    background-color: rgba(0, 0, 0, 0.2);
    color: #e0e0e0;
}

.table-dark.table-striped tbody tr:nth-of-type(odd) {
    background-color: rgba(255, 255, 255, 0.05);
}

.table-dark.table-hover tbody tr:hover {
    background-color: rgba(255, 255, 255, 0.1);
}

/* Match links styling */
.match-links {
    white-space: nowrap;
}

.btn-sm {
    padding: 0.25rem 0.5rem;
    font-size: 0.875rem;
    border-radius: 0.2rem;
    margin-right: 5px;
}

.btn-primary {
    background-color: #007bff;
    border-color: #007bff;
    color: white;
    text-decoration: none;
}

.btn-danger {
    background-color: #dc3545;
    border-color: #dc3545;
    color: white;
    text-decoration: none;
}

.btn-primary:hover, .btn-danger:hover {
    filter: brightness(1.2);
    transform: translateY(-1px);
    box-shadow: 0 2px 5px rgba(0, 0, 0, 0.2);
}

@media (max-width: 768px) {
    .team-header-container {
        flex-direction: column;
        gap: 15px;
    }
    
    .team-header-logo {
        width: 100px;
        height: 100px;
    }

    .team-profile-container {
        padding: 10px;
    }
    
    .card-body {
        padding: 10px;
    }
    
    .table th, .table td {
        padding: 0.5rem;
    }
}

/* Championship Records Styling */
.championship-container {
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
    margin-top: 20px;
}

.championship-record {
    flex: 1;
    min-width: 300px;
    max-width: calc(50% - 0.5rem);
    padding: 15px;
    background: rgba(0, 0, 0, 0.2);
    border-radius: 5px;
    margin-bottom: 10px;
}

.championship-record label {
    display: block;
    color: #00d4ff;
    font-weight: 600;
    margin-bottom: 5px;
}

.championship-record span {
    display: block;
    white-space: pre-line;
    color: #e0e0e0;
}

.season-history {
    line-height: 1.7;
}
.season-history-link {
    color: #cfd4dc;
    text-decoration: none;
    white-space: nowrap;
}
.season-history-link:hover {
    color: #00d4ff;
    text-decoration: none;
}

@media (max-width: 768px) {
    .championship-record {
        max-width: 100%;
    }
}
</style>

<script>
document.querySelectorAll('.roster-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var row = btn.closest('tr');
        var open = !row.classList.contains('is-open');
        row.classList.toggle('is-open', open);
        btn.textContent = open ? '\u2212' : '+';
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.setAttribute('aria-label', open ? 'Hide other divisions and races' : 'Show other divisions and races');
        row.querySelectorAll('.roster-more').forEach(function (el) {
            el.classList.toggle('d-none', !open);
        });
    });
});
</script>

<?php include 'includes/footer.php'; ?>