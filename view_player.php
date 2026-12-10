<?php
/**
 * Player Profile View Page
 * Displays player information and recent matches
 */

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Include database connection first
require_once 'includes/db.php';
require_once 'config.php';
require_once 'includes/team_logo.php';
require_once 'includes/status_badge.php';
require_once 'includes/statistics_utils.php';

// No permission required - this page is public

// Get spider chart configuration
$chart_min = $config['spider_chart']['chart_min'] ?? 2;
$chart_max = $config['spider_chart']['chart_max'] ?? 10;

// Include the new JSON processing file
require_once 'includes/championship_json_processor.php';

// Connect to database
try {
    $db = new PDO("mysql:host={$db_host};dbname={$db_name}", $db_user, $db_pass);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Get player name from URL parameter
$playerName = isset($_GET['name']) ? trim($_GET['name']) : '';
$playerNotFound = false;
$playerNotFoundMessage = '';

$showPlayerSearch = ($playerName === '');
if ($showPlayerSearch) {
    $playerNotFound = true;
}

// Initialize variables
$playerInfo = [];
$allAliases = [];
$recentMatches = [];
$spiderChartData = null;
$voteStats = null;
$availableDivisions = [];
$selectedDivision = null;
$playerId = null;

if (!$playerNotFound) {
    // Check if the name is an alias and redirect to the canonical Real_Name
    $aliasCheckQuery = "SELECT p.Real_Name 
        FROM Players p 
        JOIN Player_Aliases pa ON p.Player_ID = pa.Player_ID 
        WHERE pa.Alias_Name = :aliasName AND p.Real_Name != :aliasName";
    try {
        $stmt = $db->prepare($aliasCheckQuery);
        $stmt->execute(['aliasName' => $playerName]);
        $realNameResult = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($realNameResult) {
            // Redirect to the canonical Real_Name URL
            header("Location: view_player.php?name=" . urlencode($realNameResult['Real_Name']));
            exit;
        }
    } catch (PDOException $e) {
        // Continue with original name if alias check fails
    }

    // Sanitize for display after alias check
    $playerName = htmlspecialchars($playerName);

    // Get player information
    $playerQuery = "SELECT 
        p.Player_ID,
        p.Real_Name,
        p.Intro_Url,
        u.username,
        u.email,
        u.avatar_url,
        fs.Division,
        fs.Race,
        fs.MapsW,
        fs.MapsL,
        fs.SetsW,
        fs.SetsL,
        fs.SetsT,
        pa.Alias_Name,
        t.Team_ID,
        t.Team_Name,
        p.Championship_Record,
        p.TeamLeague_Championship_Record,
        p.Teams_History,
        p.Status,
        CASE 
            WHEN t.Captain_ID = p.Player_ID THEN 'Captain'
            WHEN t.Co_Captain_ID = p.Player_ID THEN 'Co-Captain'
            ELSE NULL
        END AS Team_Role
    FROM
        Players p
            LEFT JOIN
        users u ON p.User_ID = u.id
            LEFT JOIN
        FSL_STATISTICS fs ON p.Player_ID = fs.Player_ID
            LEFT JOIN
        Player_Aliases pa ON fs.Alias_ID = pa.Alias_ID
            LEFT JOIN
        Teams t ON p.Team_ID = t.Team_ID
    WHERE
        p.Real_Name = :playerName
    ORDER BY (fs.MapsW + fs.MapsL) DESC, FIELD(fs.Division, 'S', 'A', 'B')";

    try {
        $stmt = $db->prepare($playerQuery);
        $stmt->execute(['playerName' => $playerName]);
        $playerInfo = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $playerNotFound = true;
        $playerNotFoundMessage = 'Database error occurred';
    }

    if (empty($playerInfo)) {
        $playerNotFound = true;
        $playerNotFoundMessage = 'Player not found (yet) in our FSL Database';
    }
}

if (!$playerNotFound) {
    // Get ALL aliases for this player (directly from Player_Aliases table)
    $playerId = $playerInfo[0]['Player_ID'];
    $aliasQuery = "SELECT Alias_Name FROM Player_Aliases WHERE Player_ID = :playerId AND Alias_Name != :realName ORDER BY Alias_Name";
    try {
        $stmt = $db->prepare($aliasQuery);
        $stmt->execute(['playerId' => $playerId, 'realName' => $playerInfo[0]['Real_Name']]);
        $allAliases = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        $allAliases = [];
    }
}

if (!$playerNotFound) {
    // Get recent matches
    $matchesQuery = "SELECT 
        fm.*,
        p_w.Real_Name AS winner_name,
        p_l.Real_Name AS loser_name
    FROM fsl_matches fm
    JOIN Players p_w ON fm.winner_player_id = p_w.Player_ID
    JOIN Players p_l ON fm.loser_player_id = p_l.Player_ID
    WHERE (winner_player_id = (SELECT Player_ID FROM Players WHERE Real_Name = :playerName)
       OR loser_player_id = (SELECT Player_ID FROM Players WHERE Real_Name = :playerName))
      AND " . fsl_match_played_sql('fm') . "
    ORDER BY fsl_match_id DESC
    LIMIT 5";

    try {
        $stmt = $db->prepare($matchesQuery);
        $stmt->execute(['playerName' => $playerName]);
        $recentMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $recentMatches = [];
    }

    try {
    // Get all available divisions for this player with reviewed match counts
    $divisionsQuery = "
        SELECT 
            fm.t_code as division,
            COUNT(DISTINCT pav.fsl_match_id) as match_count,
            COUNT(DISTINCT pav.id) as vote_count
        FROM Player_Attribute_Votes pav
        JOIN fsl_matches fm ON pav.fsl_match_id = fm.fsl_match_id
        WHERE (pav.player1_id = ? OR pav.player2_id = ?)
        GROUP BY fm.t_code
        ORDER BY match_count DESC, vote_count DESC
    ";
    $stmt = $db->prepare($divisionsQuery);
    $stmt->execute([$playerId, $playerId]);
    $availableDivisions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Determine selected division (URL parameter or most active)
    $requestedDivision = $_GET['division'] ?? null;
    if ($requestedDivision && in_array($requestedDivision, array_column($availableDivisions, 'division'))) {
        $selectedDivision = $requestedDivision;
    } elseif (!empty($availableDivisions)) {
        $selectedDivision = $availableDivisions[0]['division']; // Most active division
    }
    
    if ($selectedDivision) {
        // Get player attributes for selected division
        $attributesQuery = "SELECT * FROM Player_Attributes WHERE player_id = ? AND division = ?";
        $stmt = $db->prepare($attributesQuery);
        $stmt->execute([$playerId, $selectedDivision]);
        $spiderChartData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($spiderChartData) {
            // Get voting statistics for selected division
            $voteStatsQuery = "
                SELECT 
                    COUNT(DISTINCT pav.id) as total_votes,
                    COUNT(DISTINCT pav.reviewer_id) as unique_reviewers,
                    COUNT(DISTINCT pav.fsl_match_id) as matches_voted_on
                FROM Player_Attribute_Votes pav
                JOIN fsl_matches fm ON pav.fsl_match_id = fm.fsl_match_id
                WHERE (pav.player1_id = ? OR pav.player2_id = ?) 
                AND fm.t_code = ?
            ";
            $stmt = $db->prepare($voteStatsQuery);
            $stmt->execute([$playerId, $playerId, $selectedDivision]);
            $voteStats = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    }
    } catch (PDOException $e) {
        // Silently fail - spider chart data is optional
        error_log("Spider chart query failed: " . $e->getMessage());
    }
} // End if (!$playerNotFound)

// Calculate total statistics
$totalMapsW = 0;
$totalMapsL = 0;
$totalSetsW = 0;
$totalSetsL = 0;
$totalSetsT = 0;

if (!$playerNotFound) {
    foreach ($playerInfo as $stat) {
        $totalMapsW += $stat['MapsW'] ?? 0;
        $totalMapsL += $stat['MapsL'] ?? 0;
        $totalSetsW += $stat['SetsW'] ?? 0;
        $totalSetsL += $stat['SetsL'] ?? 0;
        $totalSetsT += $stat['SetsT'] ?? 0;
    }
}

$mapWinRate = $totalMapsW + $totalMapsL > 0 ? round(($totalMapsW / ($totalMapsW + $totalMapsL)) * 100, 1) : 0;
$setWinRate = $totalSetsW + $totalSetsL > 0 ? round(($totalSetsW / ($totalSetsW + $totalSetsL)) * 100, 1) : 0;

// Division, Rank, Group from rankings.json + rankings_config.json
$displayDivision = null;
$playerRank = null;
$playerGroup = null;
if (!$playerNotFound && !empty($playerInfo[0])) {
    $displayDivision = $playerInfo[0]['Division'] ?? null;
    $rankingsPath = __DIR__ . '/rankings/rankings.json';
    $configPath = __DIR__ . '/rankings/rankings_config.json';
    if (file_exists($rankingsPath) && file_exists($configPath)) {
        $rankings = json_decode(file_get_contents($rankingsPath), true);
        $config = json_decode(file_get_contents($configPath), true);
        if (is_array($rankings) && is_array($config)) {
            foreach ($rankings as $rankEntry) {
                if (isset($rankEntry['name']) && strcasecmp(trim($rankEntry['name']), $playerInfo[0]['Real_Name']) === 0) {
                    $rank = (int)($rankEntry['rank'] ?? 0);
                    $playerRank = $rank;
                    $playerGroup = (int) ceil($rank / 4);
                    foreach (['codeS' => 'S', 'codeA' => 'A', 'codeB' => 'B'] as $code => $letter) {
                        $r = $config[$code] ?? null;
                        if ($r && $rank >= (int)$r['minRank'] && $rank <= (int)$r['maxRank']) {
                            $displayDivision = $letter;
                            break 2;
                        }
                    }
                    break;
                }
            }
        }
    }
}

// Set page title
if ($showPlayerSearch) {
    $pageTitle = 'Find a Player';
} elseif ($playerNotFound) {
    $pageTitle = 'Player Not Found';
} else {
    $pageTitle = 'Player Profile - ' . htmlspecialchars($playerName);
}

// Include header
include 'includes/header.php';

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
function formatChampionshipRecord($jsonData, $outputMode = 2) {
    return processChampionshipJSON($jsonData, $outputMode);
}

function formatTeamChampionshipRecord($jsonData, $outputMode = 2) {
    return processChampionshipJSON($jsonData, $outputMode);
}

// Add helper function for team history (shows only PREVIOUS teams, not current)
function formatTeamsHistory($jsonData, $currentTeamId = null) {
    global $db;
    
    if (empty($jsonData) || $jsonData === 'null' || $jsonData === 'None') {
        return 'No previous teams';
    }
    
    try {
        // Try to decode the JSON
        $data = json_decode($jsonData, true);
        
        // If it's valid JSON, format it nicely
        if (json_last_error() === JSON_ERROR_NONE && !empty($data)) {
            
            $output = '';
            $hasPreviousTeams = false;
            
            // Handle three different JSON formats:
            // Format 1: {"8": "Team Name", "7": "Previous Team"}
            // Format 2: [{"season":8,"team_id":"1"}]
            // Format 3: {"history": [{"season": 8, "team_id": "1"}]}
            
            // Check for Format 3 first
            if (isset($data['history']) && is_array($data['history'])) {
                // Format 3: Object with "history" key containing array
                $historyData = $data['history'];
                
                // Sort by season ascending (oldest first)
                usort($historyData, function($a, $b) {
                    return ($a['season'] ?? 0) - ($b['season'] ?? 0);
                });
                
                foreach ($historyData as $record) {
                    $season = $record['season'];
                    $teamId = $record['team_id'];
                    
                    // Skip if this is the current team
                    if ($currentTeamId && $teamId == $currentTeamId) {
                        continue;
                    }
                    
                    $hasPreviousTeams = true;
                    
                    // Look up team name
                    $teamQuery = "SELECT Team_Name FROM Teams WHERE Team_ID = :teamId";
                    $stmt = $db->prepare($teamQuery);
                    $stmt->execute(['teamId' => $teamId]);
                    $teamResult = $stmt->fetch(PDO::FETCH_ASSOC);
                    $teamName = $teamResult ? $teamResult['Team_Name'] : 'Unknown Team';
                    
                    $output .= "S" . $season . ": ";
                    $output .= "<a href='view_team.php?name=" . urlencode($teamName) . "' class='team-link'>" . htmlspecialchars($teamName) . "</a>";
                    $output .= "\n";
                }
            } elseif (is_array($data) && isset($data[0]['season'])) {
                // Format 2: Array of objects with season and team_id
                // Sort by season ascending (oldest first)
                usort($data, function($a, $b) {
                    return ($a['season'] ?? 0) - ($b['season'] ?? 0);
                });
                
                foreach ($data as $record) {
                    $season = $record['season'];
                    $teamId = $record['team_id'];
                    
                    // Skip if this is the current team
                    if ($currentTeamId && $teamId == $currentTeamId) {
                        continue;
                    }
                    
                    $hasPreviousTeams = true;
                    
                    // Look up team name
                    $teamQuery = "SELECT Team_Name FROM Teams WHERE Team_ID = :teamId";
                    $stmt = $db->prepare($teamQuery);
                    $stmt->execute(['teamId' => $teamId]);
                    $teamResult = $stmt->fetch(PDO::FETCH_ASSOC);
                    $teamName = $teamResult ? $teamResult['Team_Name'] : 'Unknown Team';
                    
                    $output .= "S" . $season . ": ";
                    $output .= "<a href='view_team.php?name=" . urlencode($teamName) . "' class='team-link'>" . htmlspecialchars($teamName) . "</a>";
                    $output .= "\n";
                }
            } else {
                // Format 1: Object with season as key and team name as value
                // Sort by season number ascending (oldest first)
                ksort($data);
                
                foreach ($data as $season => $team) {
                    if (is_array($team)) {
                        if (isset($team['name'])) {
                            $teamName = $team['name'];
                        } else {
                            $teamName = json_encode($team);
                        }
                    } else {
                        $teamName = $team;
                    }
                    
                    $hasPreviousTeams = true;
                    $output .= "S" . $season . ": ";
                    $output .= "<a href='view_team.php?name=" . urlencode($teamName) . "' class='team-link'>" . htmlspecialchars($teamName) . "</a>";
                    $output .= "\n";
                }
            }
            
            // Return "No previous teams" if all entries were current team
            if (!$hasPreviousTeams || empty(trim($output))) {
                return 'No previous teams';
            }
            
            return nl2br(trim($output));
        }
        
        // If it's not valid JSON, clean up the raw string
        $cleaned = $jsonData;
        $cleaned = str_replace(['{', '}', '"', '[', ']'], '', $cleaned);
        $cleaned = preg_replace('/,\s*/', "\n", $cleaned);
        $cleaned = preg_replace('/:/', ': ', $cleaned);
        
        return nl2br(trim($cleaned));
    } catch (Exception $e) {
        // If any error occurs, clean up the raw string
        $cleaned = $jsonData;
        $cleaned = str_replace(['{', '}', '"', '[', ']'], '', $cleaned);
        $cleaned = preg_replace('/,\s*/', "\n", $cleaned);
        $cleaned = preg_replace('/:/', ': ', $cleaned);
        
        return nl2br(trim($cleaned));
    }
}

function getRaceIconFromCode($raceCode) {
    switch ($raceCode) {
        case 'T': return 'images/terran_icon.png';
        case 'P': return 'images/protoss_icon.png';
        case 'Z': return 'images/zerg_icon.png';
        case 'R': return 'images/random_icon.png';
        default: return '';
    }
}
?>

<div class="container mt-4">
<?php if ($showPlayerSearch): ?>
    <?php
    $pickerRows = $db->query("SELECT Real_Name FROM Players WHERE Real_Name IS NOT NULL AND Real_Name <> '' ORDER BY Real_Name")->fetchAll(PDO::FETCH_COLUMN);
    $aliasRows = $db->query(
        "SELECT pa.Alias_Name, p.Real_Name
         FROM Player_Aliases pa
         JOIN Players p ON p.Player_ID = pa.Player_ID
         WHERE pa.Alias_Name IS NOT NULL AND pa.Alias_Name <> '' AND pa.Alias_Name <> p.Real_Name"
    )->fetchAll(PDO::FETCH_ASSOC);
    $pickerPlayers = [];
    foreach ($pickerRows as $realName) {
        $pickerPlayers[] = ['n' => $realName, 'a' => ''];
    }
    foreach ($aliasRows as $aliasRow) {
        $pickerPlayers[] = ['n' => $aliasRow['Real_Name'], 'a' => $aliasRow['Alias_Name']];
    }
    ?>
    <div class="player-search-wrap">
        <h1>Find a player</h1>
        <form class="player-search-form" action="view_player.php" method="get" autocomplete="off">
            <label class="sr-only" for="player-name-search">Player name</label>
            <input id="player-name-search" class="form-control form-control-lg" type="text" name="name" placeholder="Type a player name" autofocus>
            <div id="player-name-suggest" class="player-name-suggest" hidden></div>
        </form>
    </div>
    <style>
        .player-search-wrap {
            max-width: 520px;
            margin: 3.5rem auto 2rem;
        }
        .player-search-wrap h1 {
            color: #e8e8e8;
            font-size: 1.6rem;
            margin-bottom: 1rem;
        }
        .player-search-form {
            position: relative;
        }
        .player-search-form .form-control {
            background: #14142a;
            color: #fff;
            border: 1px solid rgba(0, 212, 255, 0.55);
        }
        .player-search-form .form-control:focus {
            background: #14142a;
            color: #fff;
            border-color: #00d4ff;
            box-shadow: 0 0 0 0.2rem rgba(0, 212, 255, 0.2);
        }
        .player-name-suggest {
            position: absolute;
            z-index: 5;
            left: 0;
            right: 0;
            top: 100%;
            margin-top: 4px;
            background: #14142a;
            border: 1px solid rgba(0, 212, 255, 0.45);
            border-radius: 8px;
            max-height: 280px;
            overflow-y: auto;
        }
        .player-name-suggest button {
            display: block;
            width: 100%;
            text-align: left;
            background: transparent;
            border: 0;
            color: #e8e8e8;
            padding: 0.55rem 0.9rem;
        }
        .player-name-suggest button.active,
        .player-name-suggest button:hover {
            background: rgba(0, 212, 255, 0.15);
            color: #fff;
        }
        .player-name-suggest .alias {
            color: #8b93a7;
        }
        .player-name-suggest .empty {
            color: #8b93a7;
            padding: 0.55rem 0.9rem;
        }
    </style>
    <script>
    (function () {
        const players = <?= json_encode($pickerPlayers, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const input = document.getElementById('player-name-search');
        const box = document.getElementById('player-name-suggest');
        const form = input.form;
        let active = -1;
        let matches = [];

        function render() {
            const q = input.value.trim().toLowerCase();
            box.innerHTML = '';
            active = -1;
            matches = [];
            if (q.length < 3) {
                box.hidden = true;
                return;
            }
            players.forEach(function (player) {
                const name = String(player.n).toLowerCase();
                const alias = String(player.a || '').toLowerCase();
                const nameHit = name.indexOf(q) !== -1;
                const aliasHit = alias !== '' && alias.indexOf(q) !== -1;
                if (!nameHit && !aliasHit) {
                    return;
                }
                const rank = name.indexOf(q) === 0 ? 0 : (alias.indexOf(q) === 0 ? 1 : 2);
                matches.push({ rank: rank, name: player.n, alias: aliasHit && !nameHit ? player.a : '' });
            });
            matches.sort(function (a, b) {
                return a.rank - b.rank || a.name.localeCompare(b.name);
            });
            const seen = {};
            matches = matches.filter(function (match) {
                const key = match.name + '|' + match.alias;
                if (seen[key]) {
                    return false;
                }
                seen[key] = true;
                return true;
            }).slice(0, 10);
            if (!matches.length) {
                box.hidden = false;
                box.innerHTML = '<div class="empty">No matching players</div>';
                return;
            }
            matches.forEach(function (match, index) {
                const button = document.createElement('button');
                button.type = 'button';
                if (match.alias) {
                    button.appendChild(document.createTextNode(match.alias));
                    const note = document.createElement('span');
                    note.className = 'alias';
                    note.textContent = ' — ' + match.name;
                    button.appendChild(note);
                } else {
                    button.textContent = match.name;
                }
                button.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    go(match.name);
                });
                button.dataset.index = String(index);
                box.appendChild(button);
            });
            box.hidden = false;
        }

        function mark() {
            box.querySelectorAll('button').forEach(function (button, index) {
                button.classList.toggle('active', index === active);
            });
        }

        function go(name) {
            window.location.href = 'view_player.php?name=' + encodeURIComponent(name);
        }

        input.addEventListener('input', render);
        input.addEventListener('keydown', function (event) {
            if (box.hidden || !matches.length) {
                return;
            }
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                active = Math.min(active + 1, matches.length - 1);
                mark();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                active = Math.max(active - 1, 0);
                mark();
            } else if (event.key === 'Enter' && active >= 0) {
                event.preventDefault();
                go(matches[active].name);
            } else if (event.key === 'Escape') {
                box.hidden = true;
            }
        });
        form.addEventListener('submit', function () {
            if (active >= 0 && matches[active]) {
                input.value = matches[active].name;
            }
        });
        document.addEventListener('click', function (event) {
            if (!form.contains(event.target)) {
                box.hidden = true;
            }
        });
    })();
    </script>
<?php elseif ($playerNotFound): ?>
    <div class="player-not-found">
        <h1><center><?= htmlspecialchars($playerName ?: 'Unknown Player') ?></center></h1>
        <div class="not-found-message">
            <i class="fas fa-user-slash"></i>
            <h2><?= htmlspecialchars($playerNotFoundMessage) ?></h2>
            <p>The player you're looking for may not have participated in FSL yet, or the name might be spelled differently.</p>
            <div class="not-found-actions">
                <a href="fsl_roster.php" class="btn-primary">Browse All Players</a>
            </div>
        </div>
    </div>
    <style>
        .player-not-found {
            text-align: center;
            padding: 40px 20px;
        }
        .not-found-message {
            background: rgba(255, 255, 255, 0.1);
            border-radius: 10px;
            padding: 40px;
            margin-top: 30px;
            box-shadow: 0 5px 20px rgba(0, 0, 0, 0.4);
        }
        .not-found-message i {
            font-size: 4em;
            color: #ff6f61;
            margin-bottom: 20px;
        }
        .not-found-message h2 {
            color: #00d4ff;
            margin-bottom: 15px;
            font-size: 1.8em;
        }
        .not-found-message p {
            color: #e0e0e0;
            font-size: 1.1em;
            margin-bottom: 30px;
        }
        .not-found-actions {
            display: flex;
            gap: 15px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .not-found-actions a {
            padding: 12px 24px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        .not-found-actions .btn-primary {
            background: linear-gradient(135deg, #00d4ff, #0099cc);
            color: #000;
        }
        .not-found-actions .btn-primary:hover {
            box-shadow: 0 4px 20px rgba(0, 212, 255, 0.4);
            transform: translateY(-2px);
        }
        .not-found-actions .btn-secondary {
            background: rgba(255, 255, 255, 0.1);
            color: #00d4ff;
            border: 1px solid #00d4ff;
        }
        .not-found-actions .btn-secondary:hover {
            background: rgba(0, 212, 255, 0.2);
        }
    </style>
<?php else: ?>
    <h1 class="sr-only"><?= htmlspecialchars($playerName) ?></h1>
    <?php
    $badgeName = (string) ($playerInfo[0]['Real_Name'] ?? '');
    $badgeUrl = 'player_badge.php?name=' . rawurlencode($badgeName);
    $badgeDownload = preg_replace('/[^A-Za-z0-9._-]+/', '-', $badgeName) . '-fsl-badge.png';
    $heroTeamHistory = '';
    if (!empty($playerInfo[0]['Teams_History']) && $playerInfo[0]['Teams_History'] !== 'None' && $playerInfo[0]['Teams_History'] !== 'null') {
        $heroTeamHistory = formatTeamsHistory($playerInfo[0]['Teams_History'], $playerInfo[0]['Team_ID']);
        if ($heroTeamHistory === 'No previous teams') {
            $heroTeamHistory = '';
        }
    }
    ?>
    <figure class="player-hero">
        <figcaption id="player-record" class="sr-only">
            <?php
            $raceCode = $playerInfo[0]['Race'] ?? '';
            $raceNames = ['T' => 'Terran', 'P' => 'Protoss', 'Z' => 'Zerg', 'R' => 'Random'];
            $raceLabel = $raceNames[$raceCode] ?? ($raceCode !== '' ? $raceCode : 'N/A');
            $champText = '';
            $teamChampText = '';
            if (!empty($playerInfo[0]['Championship_Record']) && $playerInfo[0]['Championship_Record'] !== 'None' && $playerInfo[0]['Championship_Record'] !== 'null') {
                $champText = trim(formatChampionshipRecord($playerInfo[0]['Championship_Record'], 1));
            }
            if (!empty($playerInfo[0]['TeamLeague_Championship_Record']) && $playerInfo[0]['TeamLeague_Championship_Record'] !== 'None' && $playerInfo[0]['TeamLeague_Championship_Record'] !== 'null') {
                $teamChampText = trim(formatTeamChampionshipRecord($playerInfo[0]['TeamLeague_Championship_Record'], 1));
            }
            ?>
            <h2>Player information</h2>
            <dl>
                <dt>Name</dt>
                <dd><?= htmlspecialchars($badgeName) ?></dd>
                <dt>Current team</dt>
                <dd><?= !empty($playerInfo[0]['Team_Name']) ? htmlspecialchars($playerInfo[0]['Team_Name']) : 'None' ?><?php if (!empty($playerInfo[0]['Team_Role'])): ?>, <?= htmlspecialchars($playerInfo[0]['Team_Role']) ?><?php endif; ?></dd>
                <dt>Division</dt>
                <dd><?= !empty($displayDivision) ? 'Code ' . htmlspecialchars($displayDivision) : 'N/A' ?></dd>
                <dt>Rank</dt>
                <dd><?= $playerRank !== null ? (int) $playerRank : 'Unranked' ?></dd>
                <dt>Group</dt>
                <dd><?= $playerGroup !== null ? 'G' . (int) $playerGroup : 'N/A' ?></dd>
                <?php if (!empty($playerInfo[0]['Status'])): ?>
                <dt>Status</dt>
                <dd><?= htmlspecialchars($playerInfo[0]['Status']) ?></dd>
                <?php endif; ?>
                <dt>Race</dt>
                <dd><?= htmlspecialchars($raceLabel) ?></dd>
                <dt>Total games (maps)</dt>
                <dd><?= (int) $totalMapsW ?>-<?= (int) $totalMapsL ?> (<?= htmlspecialchars((string) $mapWinRate) ?>%)</dd>
                <dt>Total sets</dt>
                <dd><?= htmlspecialchars(fsl_set_record((int) $totalSetsW, (int) $totalSetsL, (int) $totalSetsT)) ?> (<?= htmlspecialchars((string) $setWinRate) ?>%)</dd>
                <?php if ($champText !== ''): ?>
                <dt>Championship record</dt>
                <dd><?= htmlspecialchars($champText) ?></dd>
                <?php endif; ?>
                <?php if ($teamChampText !== ''): ?>
                <dt>Team championship record</dt>
                <dd><?= htmlspecialchars($teamChampText) ?></dd>
                <?php endif; ?>
                <?php if (!empty($allAliases)): ?>
                <dt>Aliases</dt>
                <dd><?= htmlspecialchars(implode(', ', $allAliases)) ?></dd>
                <?php endif; ?>
                <?php if ($heroTeamHistory !== ''): ?>
                <dt>Previous teams</dt>
                <dd><?= $heroTeamHistory ?></dd>
                <?php endif; ?>
                <?php if (!empty($playerInfo[0]['username'])): ?>
                <dt>Profile</dt>
                <dd><?= htmlspecialchars((string) $playerInfo[0]['username']) ?></dd>
                <?php endif; ?>
            </dl>
        </figcaption>
        <img src="<?= htmlspecialchars($badgeUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($badgeName, ENT_QUOTES, 'UTF-8') ?> FSL player card" class="img-fluid player-badge-img" width="1200">
        <div class="player-hero-bar">
            <div class="player-hero-facts">
                <?php if (!empty($playerInfo[0]['Team_Name'])): ?>
                    <?php $playerTeamLogo = getTeamLogo($playerInfo[0]['Team_Name']); ?>
                    <span class="team-display">
                        <?php if ($playerTeamLogo): ?>
                        <a href="view_team.php?name=<?= urlencode($playerInfo[0]['Team_Name']) ?>">
                            <img src="<?= htmlspecialchars($playerTeamLogo) ?>" alt="" class="player-team-logo" width="36" height="36">
                        </a>
                        <?php endif; ?>
                        <a href="view_team.php?name=<?= urlencode($playerInfo[0]['Team_Name']) ?>" class="team-link">
                            <?= htmlspecialchars($playerInfo[0]['Team_Name']) ?>
                        </a>
                        <?php if (!empty($playerInfo[0]['Team_Role'])): ?>
                            <span class="team-role-badge <?= strtolower($playerInfo[0]['Team_Role']) ?>">
                                <?= htmlspecialchars($playerInfo[0]['Team_Role']) ?>
                            </span>
                        <?php endif; ?>
                    </span>
                <?php endif; ?>
                <?php if (!empty($playerInfo[0]['Status'])): ?>
                    <?= fsl_status_badge($playerInfo[0]['Status']) ?>
                <?php endif; ?>
                <?php if (!empty($playerInfo[0]['username'])): ?>
                    <?php
                    $linkedProfileUser = (string) $playerInfo[0]['username'];
                    $linkedAvatar = !empty($playerInfo[0]['avatar_url'])
                        ? (string) $playerInfo[0]['avatar_url']
                        : 'images/default-avatar-silhouette.svg';
                    $linkedProfileUrl = 'profile.php?user=' . rawurlencode($linkedProfileUser);
                    ?>
                    <a href="<?= htmlspecialchars($linkedProfileUrl, ENT_QUOTES, 'UTF-8') ?>" class="view-player-profile-link">
                        <img src="<?= htmlspecialchars($linkedAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="" class="view-player-profile-avatar" width="32" height="32">
                        <span class="view-player-profile-name"><?= htmlspecialchars($linkedProfileUser, ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                <?php endif; ?>
                <?php if (!empty($allAliases)): ?>
                    <span class="player-hero-note"><span class="fact-label">Aliases</span><?= htmlspecialchars(implode(', ', $allAliases)) ?></span>
                <?php endif; ?>
                <?php if ($heroTeamHistory !== ''): ?>
                    <span class="player-hero-note"><span class="fact-label">Previous</span><?= $heroTeamHistory ?></span>
                <?php endif; ?>
            </div>
            <div class="player-badge-share">
                <span class="player-badge-share-label">share this badge</span>
                <div class="btn-group btn-group-sm" role="group" aria-label="Share this badge">
                    <button type="button" class="btn btn-outline-info" id="player-badge-copy" title="Copy image" aria-label="Copy image">
                        <i class="fas fa-copy" aria-hidden="true"></i>
                    </button>
                    <a class="btn btn-outline-info" id="player-badge-link" href="<?= htmlspecialchars($badgeUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" title="Copy badge link" aria-label="Copy badge link">
                        <i class="fas fa-link" aria-hidden="true"></i>
                    </a>
                    <a class="btn btn-outline-info" href="<?= htmlspecialchars($badgeUrl, ENT_QUOTES, 'UTF-8') ?>" download="<?= htmlspecialchars($badgeDownload, ENT_QUOTES, 'UTF-8') ?>" title="Save image" aria-label="Save image">
                        <i class="fas fa-download" aria-hidden="true"></i>
                    </a>
                </div>
            </div>
        </div>
    </figure>
    <div class="player-intro-slot">
        <?php
        $introPlayerName = $playerInfo[0]['Real_Name'] ?? $playerName;
        $introPlayerId = (int)($playerInfo[0]['Player_ID'] ?? 0);
        $introVideoUrl = $playerInfo[0]['Intro_Url'] ?? null;
        include 'view_player_intro.php';
        ?>
    </div>

    <div class="profile-container">
        <!-- Spider Chart Section -->
        <?php if ($spiderChartData): ?>
        <div class="spider-chart-section">
            <div class="spider-chart-header">
                <div class="header-left">
                    <h2>Player Attributes Analysis</h2>
                    <a href="voting_guide.php" target="_blank" class="whats-this-link">What's this?</a>
                </div>
                <?php if (count($availableDivisions) > 1): ?>
                <div class="division-selector">
                    <label for="divisionSelect">Division:</label>
                    <select id="divisionSelect" onchange="changeDivision(this.value)">
                        <?php foreach ($availableDivisions as $divData): ?>
                            <option value="<?= htmlspecialchars($divData['division']) ?>" 
                                    <?= $selectedDivision === $divData['division'] ? 'selected' : '' ?>>
                                Code <?= htmlspecialchars($divData['division']) ?> 
                                (<?= $divData['match_count'] ?> reviewed)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <div class="spider-chart-container">
                <div class="chart-wrapper">
                    <canvas id="spiderChart" width="400" height="400"></canvas>
                </div>
                <div class="chart-stats">
                    <div class="stats-grid">
                        <div class="stat-item">
                            <label>Division:</label>
                            <span class="stat-value">Code <?= htmlspecialchars($selectedDivision) ?></span>
                        </div>
                        <div class="stat-item">
                            <label>Total Votes:</label>
                            <span class="stat-value"><?= $voteStats['total_votes'] ?? 0 ?></span>
                        </div>
                        <div class="stat-item">
                            <label>Reviewers:</label>
                            <span class="stat-value"><?= $voteStats['unique_reviewers'] ?? 0 ?></span>
                        </div>
                        <div class="stat-item">
                            <label>Matches Analyzed:</label>
                            <span class="stat-value"><?= $voteStats['matches_voted_on'] ?? 0 ?></span>
                        </div>
                        <div class="stat-item">
                            <label>Last Updated:</label>
                            <span class="stat-value"><?= date('M j, Y', strtotime($spiderChartData['last_updated'])) ?></span>
                        </div>
                    </div>
                    <?php if (!empty($voteStats['reviewer_names'])): ?>
                    <div class="reviewers-list">
                        <label>Reviewers:</label>
                        <span class="reviewer-names"><?= htmlspecialchars($voteStats['reviewer_names']) ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="attribute-scores">
                <h3>Attribute Scores</h3>
                <div class="scores-grid">
                    <div class="score-item">
                        <span class="attribute-name">Micro</span>
                        <span class="score-value"><?= number_format($spiderChartData['micro'], 1) ?>/10</span>
                    </div>
                    <div class="score-item">
                        <span class="attribute-name">Macro</span>
                        <span class="score-value"><?= number_format($spiderChartData['macro'], 1) ?>/10</span>
                    </div>
                    <div class="score-item">
                        <span class="attribute-name">Clutch</span>
                        <span class="score-value"><?= number_format($spiderChartData['clutch'], 1) ?>/10</span>
                    </div>
                    <div class="score-item">
                        <span class="attribute-name">Creativity</span>
                        <span class="score-value"><?= number_format($spiderChartData['creativity'], 1) ?>/10</span>
                    </div>
                    <div class="score-item">
                        <span class="attribute-name">Aggression</span>
                        <span class="score-value"><?= number_format($spiderChartData['aggression'], 1) ?>/10</span>
                    </div>
                    <div class="score-item">
                        <span class="attribute-name">Strategy</span>
                        <span class="score-value"><?= number_format($spiderChartData['strategy'], 1) ?>/10</span>
                    </div>
                </div>
            </div>
        </div>
        <?php else: ?>
            <?php if (!empty($availableDivisions)): ?>
                <!-- Show message for divisions without current data -->
                <div class="spider-chart-section">
                    <div class="spider-chart-header">
                        <div class="header-left">
                            <h2>Player Attributes Analysis</h2>
                            <a href="voting_guide.php" target="_blank" class="whats-this-link">What's this?</a>
                        </div>
                        <div class="division-selector">
                            <label for="divisionSelect">Division:</label>
                            <select id="divisionSelect" onchange="changeDivision(this.value)">
                                <?php foreach ($availableDivisions as $divData): ?>
                                    <option value="<?= htmlspecialchars($divData['division']) ?>" 
                                            <?= $selectedDivision === $divData['division'] ? 'selected' : '' ?>>
                                        Code <?= htmlspecialchars($divData['division']) ?> 
                                        (<?= $divData['match_count'] ?> reviewed)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="no-spider-data">
                        <h3>No Analysis Data Available</h3>
                        <p><?= htmlspecialchars($playerName) ?> has not been analyzed in Division <?= htmlspecialchars($selectedDivision) ?> yet, or there are no completed votes for this division.</p>
                        <?php if (count($availableDivisions) > 1): ?>
                            <p>Try selecting a different division above to view available analysis data.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <!-- Recent Matches -->
        <div class="recent-matches">
            <h2>Recent Matches</h2>
            <div class="matches-grid">
                <?php foreach ($recentMatches as $match): ?>
                    <div class="match-card">
                        <div class="match-header">
                            <span class="season">Season <?= htmlspecialchars($match['season']) ?></span>
                            <a href="view_match.php?id=<?= htmlspecialchars($match['fsl_match_id']) ?>" class="match-id-link">
                                #<?= htmlspecialchars($match['fsl_match_id']) ?>
                            </a>
                            <?php if (!empty($match['notes'])): ?>
                            <div class="match-notes-subtitle"><?= htmlspecialchars($match['notes']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="match-content">
                            <?php
                            $isTie = fsl_match_is_tie($match);
                            $onWinnerSide = $match['winner_name'] === $playerName;
                            $isWinner = !$isTie && $onWinnerSide;
                            
                            // Set current player's info
                            $playerMatchInfo = [
                                'name' => $playerName,
                                'race' => $onWinnerSide ? $match['winner_race'] : $match['loser_race'],
                                'score' => $onWinnerSide ? $match['map_win'] : $match['map_loss']
                            ];
                            
                            // Set opponent's info
                            $opponentInfo = [
                                'name' => $onWinnerSide ? $match['loser_name'] : $match['winner_name'],
                                'race' => $onWinnerSide ? $match['loser_race'] : $match['winner_race'],
                                'score' => $onWinnerSide ? $match['map_loss'] : $match['map_win']
                            ];
                            ?>
                            <div class="player <?= $isTie ? 'tie' : ($isWinner ? 'winner' : 'loser') ?> highlight">
                                <a href="view_player.php?name=<?= urlencode($playerMatchInfo['name']) ?>" class="player-link">
                                    <span class="name"><?= htmlspecialchars($playerMatchInfo['name']) ?></span>
                                </a>
                                <span class="race">
                                    <?php
                                    $mRace = $playerMatchInfo['race'] ?? null;
                                    if ($mRace && ($mIcon = getRaceIconFromCode($mRace))): ?>
                                        <img src="<?= htmlspecialchars($mIcon) ?>" alt="<?= htmlspecialchars($mRace) ?>" class="race-icon" title="<?= htmlspecialchars($mRace) ?>">
                                    <?php else: ?>
                                        <?= htmlspecialchars($mRace ?? '') ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="score">
                                <?= $playerMatchInfo['score'] ?>-<?= $opponentInfo['score'] ?>
                            </div>
                            <div class="player <?= $isTie ? 'tie' : ($isWinner ? 'loser' : 'winner') ?>">
                                <a href="view_player.php?name=<?= urlencode($opponentInfo['name']) ?>" class="player-link">
                                    <span class="name"><?= htmlspecialchars($opponentInfo['name']) ?></span>
                                </a>
                                <span class="race">
                                    <?php
                                    $oRace = $opponentInfo['race'] ?? null;
                                    if ($oRace && ($oIcon = getRaceIconFromCode($oRace))): ?>
                                        <img src="<?= htmlspecialchars($oIcon) ?>" alt="<?= htmlspecialchars($oRace) ?>" class="race-icon" title="<?= htmlspecialchars($oRace) ?>">
                                    <?php else: ?>
                                        <?= htmlspecialchars($oRace ?? '') ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                        </div>
                        <div class="match-footer">
                            <?php if (!empty($match['source'])): ?>
                                <a href="<?= htmlspecialchars($match['source']) ?>" target="_blank" class="match-link">
                                    <?= htmlspecialchars(getDomainFromUrl($match['source'])) ?>
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($match['vod'])): ?>
                                <a href="<?= htmlspecialchars($match['vod']) ?>" target="_blank" class="match-link">
                                    <?= htmlspecialchars(getDomainFromUrl($match['vod'])) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            
            <!-- View All Matches Link -->
            <div class="view-all-matches">
                <a href="fsl_matches.php?player=<?= urlencode($playerName) ?>" class="view-all-link">
                    View All Matches for <?= htmlspecialchars($playerName) ?>
                </a>
            </div>
        </div>
    </div>
<?php endif; // End else (!$playerNotFound) ?>
</div>

<style>
    .profile-container {
        display: grid;
        gap: 1.25rem;
        max-width: 1200px;
        margin: 0 auto;
        padding: 0;
    }

    .player-info, .recent-matches {
        background: rgba(255, 255, 255, 0.1);
        border-radius: 10px;
        padding: 20px;
        box-shadow: 0 5px 20px rgba(0, 0, 0, 0.4);
    }

    /* Spider Chart Section Styles */
    .spider-chart-section {
        background: rgba(255, 255, 255, 0.1);
        border-radius: 10px;
        padding: 20px;
        box-shadow: 0 5px 20px rgba(0, 0, 0, 0.4);
    }

    .spider-chart-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 20px;
    }

    .header-left {
        display: flex;
        align-items: center;
        gap: 15px;
    }

    .spider-chart-header h2 {
        margin: 0;
        color: #00d4ff;
        font-size: 1.8em;
    }

    .whats-this-link {
        color: #00d4ff;
        text-decoration: none;
        font-size: 0.9em;
        padding: 4px 8px;
        border: 1px solid #00d4ff;
        border-radius: 4px;
        transition: all 0.3s ease;
        background: rgba(0, 212, 255, 0.1);
    }

    .whats-this-link:hover {
        background: rgba(0, 212, 255, 0.2);
        color: #ffffff;
        text-shadow: 0 0 5px #00d4ff;
    }

    .division-selector {
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .division-selector label {
        color: #00d4ff;
        font-weight: 600;
        font-size: 1.1em;
    }

    .division-selector select {
        padding: 8px 12px;
        border: 1px solid rgba(0, 212, 255, 0.5);
        border-radius: 5px;
        background: rgba(0, 0, 0, 0.3);
        color: #e0e0e0;
        font-size: 1em;
        cursor: pointer;
        transition: all 0.3s ease;
    }

    .division-selector select:hover {
        border-color: #00d4ff;
        background: rgba(0, 212, 255, 0.1);
    }

    .division-selector select:focus {
        outline: none;
        border-color: #00d4ff;
        box-shadow: 0 0 5px rgba(0, 212, 255, 0.5);
    }

    .no-spider-data {
        text-align: center;
        padding: 40px 20px;
        background: rgba(0, 0, 0, 0.2);
        border-radius: 10px;
        border: 1px solid rgba(255, 255, 255, 0.1);
    }

    .no-spider-data h3 {
        color: #00d4ff;
        margin-bottom: 15px;
        font-size: 1.5em;
    }

    .no-spider-data p {
        color: #e0e0e0;
        margin: 10px 0;
        font-size: 1.1em;
        line-height: 1.5;
    }

    .spider-chart-container {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 2rem;
        margin-bottom: 2rem;
    }

    .chart-wrapper {
        display: flex;
        justify-content: center;
        align-items: center;
        background: rgba(0, 0, 0, 0.2);
        border-radius: 10px;
        padding: 20px;
        min-height: 400px;
    }

    .chart-stats {
        display: flex;
        flex-direction: column;
        gap: 1rem;
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: 1rem;
    }

    .stat-item {
        padding: 10px;
        background: rgba(0, 0, 0, 0.2);
        border-radius: 8px;
        border-left: 3px solid #00d4ff;
    }

    .stat-item label {
        display: block;
        color: #00d4ff;
        font-weight: 600;
        margin-bottom: 5px;
        font-size: 0.9em;
    }

    .stat-value {
        color: #e0e0e0;
        font-size: 1.1em;
        font-weight: 600;
    }

    .reviewers-list {
        padding: 15px;
        background: rgba(0, 0, 0, 0.2);
        border-radius: 8px;
        border-left: 3px solid #00d4ff;
    }

    .reviewers-list label {
        display: block;
        color: #00d4ff;
        font-weight: 600;
        margin-bottom: 8px;
    }

    .reviewer-names {
        color: #e0e0e0;
        font-size: 0.95em;
        line-height: 1.4;
    }

    .attribute-scores {
        background: rgba(0, 0, 0, 0.2);
        border-radius: 8px;
        padding: 20px;
    }

    .attribute-scores h3 {
        color: #00d4ff;
        margin-bottom: 15px;
        text-align: center;
        font-size: 1.4em;
    }

    .scores-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: 1rem;
    }

    .score-item {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 12px 15px;
        background: rgba(255, 255, 255, 0.05);
        border-radius: 6px;
        border: 1px solid rgba(255, 255, 255, 0.1);
        transition: all 0.2s ease;
    }

    .score-item:hover {
        background: rgba(0, 212, 255, 0.1);
        border-color: #00d4ff;
        transform: translateX(3px);
    }

    .attribute-name {
        color: #00d4ff;
        font-weight: 600;
        font-size: 1em;
    }

    .score-value {
        color: #e0e0e0;
        font-weight: 700;
        font-size: 1.1em;
    }

    h2 {
        color: #00d4ff;
        margin-bottom: 20px;
        font-size: 1.8em;
    }

    .info-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
        gap: 1rem;
    }

    .info-item {
        padding: 10px;
        background: rgba(0, 0, 0, 0.2);
        border-radius: 8px;
    }

    .info-item label {
        display: block;
        color: #00d4ff;
        font-weight: 600;
        margin-bottom: 5px;
    }

    .team-info-item {
        grid-column: 1 / -1;
    }

    .view-player-profile-team-line {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.75rem 1.75rem;
    }

    .view-player-profile-team-segment {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px 12px;
    }

    .team-info-item .view-player-profile-team-segment > label {
        display: inline;
        margin-bottom: 0;
        margin-right: 4px;
    }

    .stats-row {
        grid-column: 1 / -1;
        display: flex;
        align-items: center;
        gap: 1.5rem;
        flex-wrap: wrap;
    }

    .stats-row-division,
    .stats-row-race,
    .stats-row-maps {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }

    .stats-row-division label,
    .stats-row-race label,
    .stats-row-maps label {
        display: inline;
        margin-bottom: 0;
        margin-right: 4px;
    }

    .stats-row-race {
        flex-shrink: 0;
    }

    .stats-row-maps {
        flex: 1;
        min-width: 0;
    }

    .team-display {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
    }

    .div-status-sep {
        color: rgba(255, 255, 255, 0.4);
        font-weight: normal;
    }

    .maps-sets-sep {
        color: rgba(255, 255, 255, 0.4);
        font-weight: normal;
    }

    .race-icon {
        width: 24px;
        height: 24px;
        vertical-align: middle;
    }

    .player-team-logo {
        width: 48px;
        height: 48px;
        border-radius: 8px;
        object-fit: cover;
        border: 2px solid rgba(255, 111, 97, 0.5);
        transition: all 0.3s ease;
    }

    .player-team-logo:hover {
        border-color: #00d4ff;
        box-shadow: 0 0 10px rgba(0, 212, 255, 0.5);
        transform: scale(1.05);
    }

    .view-player-profile-link {
        display: inline-flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        text-decoration: none;
        color: #ff6f61;
        font-weight: 600;
        transition: color 0.2s ease, text-shadow 0.2s ease;
    }

    .view-player-profile-link:hover {
        color: #ff8577;
        text-shadow: 0 0 8px rgba(255, 111, 97, 0.45);
    }

    .view-player-profile-avatar {
        width: 48px;
        height: 48px;
        border-radius: 50%;
        object-fit: cover;
        border: 2px solid rgba(0, 212, 255, 0.45);
        flex-shrink: 0;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
    }

    .view-player-profile-link:hover .view-player-profile-avatar {
        border-color: #00d4ff;
        box-shadow: 0 0 12px rgba(0, 212, 255, 0.45);
        transform: scale(1.04);
    }

    .view-player-profile-name {
        color: inherit;
        font-size: 1.05em;
    }

    .matches-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
        gap: 1rem;
    }

    .match-card {
        background: rgba(0, 0, 0, 0.2);
        border-radius: 8px;
        overflow: hidden;
    }

    .match-header {
        background: rgba(0, 0, 0, 0.3);
        padding: 10px;
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 4px;
    }

    .match-notes-subtitle {
        width: 100%;
        font-size: 0.8em;
        opacity: 0.85;
        color: #b0b0b0;
        margin-top: 4px;
        line-height: 1.3;
    }

    .match-content {
        padding: 15px;
        display: grid;
        grid-template-columns: 1fr auto 1fr;
        gap: 1rem;
        align-items: center;
    }

    .player {
        display: flex;
        flex-direction: column;
        align-items: center;
    }

    .player.highlight {
        color: #00d4ff;
        font-weight: bold;
    }

    .score {
        font-size: 1.2em;
        font-weight: bold;
        color: #00d4ff;
    }

    .match-footer {
        padding: 10px;
        display: flex;
        gap: 10px;
        justify-content: flex-end;
        border-top: 1px solid rgba(255, 255, 255, 0.1);
    }

    .match-link {
        color: #00d4ff;
        text-decoration: none;
        padding: 4px 8px;
        border: 1px solid #00d4ff;
        border-radius: 4px;
        transition: all 0.3s ease;
    }

    .match-link:hover {
        background-color: rgba(255, 255, 255, 0.2);
    }

    .team-link {
        color: #ff6f61;
        text-decoration: none;
        transition: all 0.3s ease;
    }
    
    .team-link:hover {
        color: #ff8577;
        text-shadow: 0 0 5px #ff6f61;
    }

    .player-link {
        color: #e0e0e0;
        text-decoration: none;
        transition: all 0.3s ease;
    }
    
    .player-link:hover {
        color: #00d4ff;
        text-shadow: 0 0 5px #00d4ff;
    }

    .match-card .player-link {
        display: inline-block;
        margin-bottom: 4px;
    }

    .match-card .highlight .player-link {
        color: #00d4ff;
    }

    .match-card .player .race {
        display: block;
        font-size: 0.9em;
        opacity: 0.8;
    }

    .match-card .race-icon {
        width: 20px;
        height: 20px;
    }

    .match-id-link {
        color: #00d4ff;
        text-decoration: none;
        transition: all 0.3s ease;
    }
    
    .match-id-link:hover {
        color: #ffffff;
        text-shadow: 0 0 5px #00d4ff;
    }

    @media (max-width: 768px) {
        .profile-container {
            padding: 10px;
        }

        .info-grid {
            grid-template-columns: 1fr;
        }

        .matches-grid {
            grid-template-columns: 1fr;
        }

        .spider-chart-header {
            flex-direction: column;
            align-items: stretch;
            gap: 15px;
        }

        .header-left {
            flex-direction: column;
            align-items: center;
            gap: 10px;
        }

        .spider-chart-header h2 {
            text-align: center;
            font-size: 1.5em;
        }

        .division-selector {
            justify-content: center;
        }

        .division-selector select {
            flex: 1;
            max-width: 300px;
        }

        .no-spider-data {
            padding: 30px 15px;
        }

        .no-spider-data h3 {
            font-size: 1.3em;
        }

        .no-spider-data p {
            font-size: 1em;
        }
    }

    <?= fsl_status_badge_css() ?>

    /* Team Role Badge Styles */
    .team-role-badge {
        display: inline-block;
        padding: 3px 8px;
        margin-left: 8px;
        border-radius: 4px;
        font-size: 0.8em;
        font-weight: bold;
        color: white;
    }
    
    .team-role-badge.captain {
        background-color: #ffc107; /* Gold for Captain */
        color: #000;
    }
    
    .team-role-badge.co-captain {
        background-color: #6c757d; /* Silver for Co-Captain */
    }
    
    /* Make the badge in the title larger */
    h1 .team-role-badge {
        font-size: 0.5em;
        vertical-align: middle;
        padding: 5px 10px;
    }

    .championship-container {
        grid-column: 1 / -1;
        display: flex;
        gap: 1rem;
        flex-wrap: wrap;
    }

    .championship-record {
        flex: 1;
        min-width: 300px;
        max-width: calc(50% - 0.5rem);
        padding: 15px;
        font-size: 0.9em;
        line-height: 1.4;
        white-space: normal;
        overflow-wrap: break-word;
        background-color: rgba(0, 0, 0, 0.2);
        border-radius: 5px;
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
    }

    @media (max-width: 768px) {
        .championship-record {
            max-width: 100%;
        }
    }

    /* View All Matches Link Styles */
    .view-all-matches {
        margin-top: 20px;
        text-align: center;
        padding-top: 15px;
        border-top: 1px solid rgba(255, 255, 255, 0.1);
    }

    .view-all-link {
        display: inline-block;
        color: #00d4ff;
        text-decoration: none;
        padding: 12px 24px;
        border: 2px solid #00d4ff;
        border-radius: 8px;
        font-weight: 600;
        font-size: 1.1em;
        transition: all 0.3s ease;
        background: rgba(0, 212, 255, 0.1);
        box-shadow: 0 2px 10px rgba(0, 212, 255, 0.2);
    }

    .view-all-link:hover {
        background: rgba(0, 212, 255, 0.2);
        color: #ffffff;
        text-shadow: 0 0 8px #00d4ff;
        box-shadow: 0 4px 20px rgba(0, 212, 255, 0.4);
        transform: translateY(-1px);
    }

    /* Team History Styles */
    .team-history {
        grid-column: 1 / -1;
    }

    .team-history span {
        display: block;
        font-size: 0.95em;
        line-height: 1.5;
        margin-top: 5px;
    }

    figure.player-hero {
        max-width: 1200px;
        margin: 0 auto 1rem;
    }

    .player-badge-img {
        width: 100%;
        height: auto;
        display: block;
        border-radius: 12px 12px 0 0;
    }

    .player-hero-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem 1.25rem;
        padding: 0.7rem 1rem;
        background: #14142a;
        border-radius: 0 0 12px 12px;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
    }

    .player-hero-facts {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.55rem 1.15rem;
        min-width: 0;
    }

    .player-hero-bar .player-team-logo {
        width: 36px;
        height: 36px;
    }

    .player-hero-bar .view-player-profile-avatar {
        width: 32px;
        height: 32px;
    }

    .player-hero-note {
        color: #d5d8e2;
        font-size: 0.95rem;
    }

    .fact-label {
        color: #8b93a7;
        font-size: 0.72rem;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        margin-right: 0.4rem;
    }

    .player-badge-share {
        display: flex;
        align-items: center;
        gap: 0.55rem;
        flex: 0 0 auto;
    }

    .player-badge-share-label {
        margin: 0;
        font-style: italic;
        font-size: 0.82rem;
        color: #8b93a7;
        white-space: nowrap;
    }

    .player-intro-slot {
        max-width: 1200px;
        height: 150px;
        margin: 0 auto 1.25rem;
        background: #000;
        border-radius: 12px;
        overflow: hidden;
    }

    /* Mobile Responsive for Spider Chart */
    @media (max-width: 768px) {
        .spider-chart-container {
            grid-template-columns: 1fr;
            gap: 1rem;
        }
        
        .chart-wrapper {
            min-height: 300px;
        }
        
        .stats-grid {
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
        }
        
        .scores-grid {
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
        }
    }
</style>

<?php if (!$playerNotFound && $spiderChartData): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const ctx = document.getElementById('spiderChart').getContext('2d');
    
    const data = {
        labels: ['Micro', 'Macro', 'Clutch', 'Creativity', 'Aggression', 'Strategy'],
        datasets: [{
            label: '<?= htmlspecialchars($playerName) ?>',
            data: [
                <?= $spiderChartData['micro'] ?>,
                <?= $spiderChartData['macro'] ?>,
                <?= $spiderChartData['clutch'] ?>,
                <?= $spiderChartData['creativity'] ?>,
                <?= $spiderChartData['aggression'] ?>,
                <?= $spiderChartData['strategy'] ?>
            ],
            backgroundColor: 'rgba(0, 212, 255, 0.2)',
            borderColor: '#00d4ff',
            borderWidth: 3,
            pointBackgroundColor: '#00d4ff',
            pointBorderColor: '#ffffff',
            pointBorderWidth: 2,
            pointRadius: 6
        }]
    };
    
    const config = {
        type: 'radar',
        data: data,
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                r: {
                    beginAtZero: false,
                    max: <?= $chart_max ?>,
                    min: <?= $chart_min ?>,
                    ticks: {
                        stepSize: 2,
                        color: '#000000',
                        font: {
                            weight: 'bold'
                        }
                    },
                    grid: {
                        color: 'rgba(255, 255, 255, 0.1)'
                    },
                    angleLines: {
                        color: 'rgba(255, 255, 255, 0.1)'
                    },
                    pointLabels: {
                        color: '#00d4ff',
                        font: {
                            size: 14,
                            weight: 'bold'
                        }
                    }
                }
            },
            plugins: {
                legend: {
                    labels: {
                        color: '#e0e0e0',
                        font: {
                            size: 16,
                            weight: 'bold'
                        }
                    }
                }
            }
        }
    };
    
    new Chart(ctx, config);
});
</script>
<?php endif; ?>

<?php if (!$playerNotFound): ?>
<script>
// Division selector function (available for all cases)
function changeDivision(division) {
    const currentUrl = new URL(window.location);
    currentUrl.searchParams.set('division', division);
    window.location.href = currentUrl.toString();
}

function flashBadgeShare(button, iconClass, okTitle, restoreTitle) {
    const icon = button.querySelector('i');
    icon.className = 'fas fa-check';
    button.title = okTitle;
    button.setAttribute('aria-label', okTitle);
    setTimeout(function () {
        icon.className = iconClass;
        button.title = restoreTitle;
        button.setAttribute('aria-label', restoreTitle);
    }, 1600);
}

document.getElementById('player-badge-copy')?.addEventListener('click', async function () {
    const button = this;
    const img = document.querySelector('.player-badge-img');
    const icon = button.querySelector('i');
    try {
        const response = await fetch(img.src, { cache: 'no-store' });
        const blob = await response.blob();
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
        flashBadgeShare(button, 'fas fa-copy', 'Image copied', 'Copy image');
    } catch (e) {
        icon.className = 'fas fa-exclamation';
        button.title = 'Copy blocked. Use save.';
        setTimeout(function () {
            icon.className = 'fas fa-copy';
            button.title = 'Copy image';
            button.setAttribute('aria-label', 'Copy image');
        }, 1600);
    }
});

document.getElementById('player-badge-link')?.addEventListener('click', async function (event) {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
        return;
    }
    event.preventDefault();
    const button = this;
    const icon = button.querySelector('i');
    try {
        await navigator.clipboard.writeText(button.href);
        flashBadgeShare(button, 'fas fa-link', 'Link copied', 'Copy badge link');
    } catch (e) {
        icon.className = 'fas fa-exclamation';
        button.title = 'Copy blocked. Right-click the link.';
        setTimeout(function () {
            icon.className = 'fas fa-link';
            button.title = 'Copy badge link';
            button.setAttribute('aria-label', 'Copy badge link');
        }, 1600);
    }
});
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?> 
