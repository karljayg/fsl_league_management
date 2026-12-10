<?php
$cliConfirm = PHP_SAPI === 'cli' && in_array('--confirm', $argv ?? [], true);

if (!$cliConfirm) {
    session_start();
    $required_permission = 'edit player, team, stats';
    include 'includes/check_permission_updated.php';
    include('includes/header.php');
}

require_once('includes/db.php'); // Load database connection
require_once('includes/statistics_utils.php');

// -------------------------------------------------------
// Establish DB connection
// -------------------------------------------------------
try {
    $conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($conn->connect_error) {
        throw new Exception("Connection failed: " . $conn->connect_error);
    }
} catch (Exception $e) {
    echo "<div class='error'><strong>Connection failed:</strong> " . $e->getMessage() . "</div>";
    include('includes/footer.php');
    exit;
}

echo "<div class='content'>";
echo "<h1>FSL Statistics Update Process</h1>";

// Check if the form has been submitted
$confirmed = $cliConfirm || (isset($_POST['confirm']) && $_POST['confirm'] === 'yes');

if (!$confirmed) {
    // Display explanation and confirmation form
    ?>
    <div class="explanation-box">
        <h2>Process Explanation</h2>
        <p>This script will update the FSL_STATISTICS table with cumulative statistics from all matches in the fsl_matches table.</p>
        
        <h3>The process will:</h3>
        <ol>
            <li><strong>Reset all statistics</strong> - All MapsW, MapsL, SetsW, SetsL, and SetsT values will be set to zero to avoid double-counting.</li>
            <li><strong>Process each match</strong> - Each match from the fsl_matches table will be processed individually.</li>
            <li><strong>Update winner statistics</strong> - For each match, the winner's statistics will be updated with:
                <ul>
                    <li>Maps Won: Incremented by the map_win value</li>
                    <li>Maps Lost: Incremented by the map_loss value</li>
                    <li>Sets Won: Incremented by 1, unless the series is a tie</li>
                    <li>Sets Tied: Incremented by 1 when the series is a tie</li>
                </ul>
            </li>
            <li><strong>Update the other player</strong> - For each match, the other player's statistics will be updated with:
                <ul>
                    <li>Maps Won: Incremented by the map_loss value (maps that player actually won)</li>
                    <li>Maps Lost: Incremented by the map_win value</li>
                    <li>Sets Lost: Incremented by 1, unless the series is a tie</li>
                    <li>Sets Tied: Incremented by 1 when the series is a tie</li>
                </ul>
            </li>
            <li><strong>Handle divisions</strong> - The division will be determined from the t_code field in the match data.</li>
            <li><strong>Handle aliases</strong> - The appropriate Alias_ID will be used for each player.</li>
        </ol>
        
        <h3>Important Notes:</h3>
        <ul>
            <li>This process will <strong>completely rebuild</strong> all statistics from the match data.</li>
            <li>Any manual adjustments to statistics will be lost.</li>
            <li>This process may take some time depending on the number of matches.</li>
        </ul>
        
        <form method="post" onsubmit="return confirm('Are you sure you want to proceed with the statistics update?');">
            <input type="hidden" name="confirm" value="yes">
            <button type="submit" class="btn btn-primary">Proceed with Update</button>
            <a href="index.php" class="btn btn-secondary">Cancel</a>
        </form>
    </div>
    <style>
        .explanation-box {
            background-color: #000000;
            border: 1px solid #ddd;
            border-radius: 5px;
            padding: 20px;
            margin-bottom: 20px;
        }
        .explanation-box h3 {
            margin-top: 15px;
        }
        .explanation-box ul, .explanation-box ol {
            margin-bottom: 15px;
        }
        .btn {
            display: inline-block;
            font-weight: 400;
            text-align: center;
            white-space: nowrap;
            vertical-align: middle;
            user-select: none;
            border: 1px solid transparent;
            padding: .375rem .75rem;
            font-size: 1rem;
            line-height: 1.5;
            border-radius: .25rem;
            transition: color .15s ease-in-out,background-color .15s ease-in-out,border-color .15s ease-in-out,box-shadow .15s ease-in-out;
            margin-right: 10px;
        }
        .btn-primary {
            color: #fff;
            background-color: #007bff;
            border-color: #007bff;
        }
        .btn-secondary {
            color: #fff;
            background-color: #6c757d;
            border-color: #6c757d;
        }
    </style>
    <?php
    // Include footer and exit
    include('includes/footer.php');
    exit;
}

// If we get here, the user has confirmed the update.
// One transaction so an hourly run never leaves career stats at zero.

$conn->begin_transaction();

// First, reset all statistics to zero to avoid double-counting
$resetQuery = "UPDATE FSL_STATISTICS SET MapsW = 0, MapsL = 0, SetsW = 0, SetsL = 0, SetsT = 0";
echo "<h2>Resetting All Statistics</h2>";
echo "<pre>" . htmlspecialchars($resetQuery) . "</pre>";

if ($conn->query($resetQuery) === TRUE) {
    echo "<p class='success'><strong>Statistics reset successful.</strong> Rows affected: " . $conn->affected_rows . "</p>";
} else {
    echo "<p class='error'><strong>Error resetting statistics:</strong> " . $conn->error . "</p>";
    $conn->rollback();
    $conn->close();
    if ($cliConfirm) {
        exit(1);
    }
    include('includes/footer.php');
    exit;
}

// ------------------------------------------------------------------
// 1. Get all matches and prepare for processing
// ------------------------------------------------------------------
echo "<h2>Processing Match Data</h2>";

$matchesQuery = "SELECT 
    m.fsl_match_id,
    m.season,
    m.t_code,
    m.winner_player_id,
    m.winner_race,
    m.map_win,
    m.map_loss,
    m.is_tie,
    m.notes,
    m.season_extra_info,
    m.loser_player_id,
    m.loser_race,
    (SELECT MIN(pa.Alias_ID) FROM Player_Aliases pa WHERE pa.Player_ID = m.winner_player_id) AS winner_alias_id,
    (SELECT MIN(pa.Alias_ID) FROM Player_Aliases pa WHERE pa.Player_ID = m.loser_player_id) AS loser_alias_id,
    CASE 
        WHEN m.t_code LIKE '%S%' THEN 'S'
        WHEN m.t_code LIKE '%A%' THEN 'A'
        WHEN m.t_code LIKE '%B%' THEN 'B'
        WHEN m.t_code LIKE '%C%' THEN 'C'
        ELSE 'A' -- Default to 'A' if no division is found
    END AS division
FROM 
    fsl_matches m";

$matches = $conn->query($matchesQuery);

if (!$matches) {
    echo "<p class='error'><strong>Error retrieving matches:</strong> " . $conn->error . "</p>";
    $conn->rollback();
    $conn->close();
    if (!$cliConfirm) {
        include('includes/footer.php');
    }
    exit(1);
}

$processedCount = 0;
$errorCount = 0;

// Process each match and update statistics
while ($match = $matches->fetch_assoc()) {
    if (!fsl_match_is_played($match)) {
        continue;
    }
    $isTie = (int) ($match['is_tie'] ?? 0) === 1;
    $setWin = $isTie ? 0 : 1;
    $setLoss = $isTie ? 0 : 1;
    $setTie = $isTie ? 1 : 0;

    // Process winner statistics
    $updateWinnerQuery = "INSERT INTO FSL_STATISTICS 
        (Player_ID, Alias_ID, Division, Race, MapsW, MapsL, SetsW, SetsL, SetsT) 
    VALUES 
        (?, ?, ?, ?, ?, ?, ?, 0, ?)
    ON DUPLICATE KEY UPDATE 
        MapsW = MapsW + ?, 
        MapsL = MapsL + ?, 
        SetsW = SetsW + ?,
        SetsT = SetsT + ?";
    
    $winnerStmt = $conn->prepare($updateWinnerQuery);
    $winnerStmt->bind_param(
        "iissiiiiiiii", 
        $match['winner_player_id'], 
        $match['winner_alias_id'], 
        $match['division'], 
        $match['winner_race'], 
        $match['map_win'], 
        $match['map_loss'],
        $setWin,
        $setTie,
        $match['map_win'],
        $match['map_loss'],
        $setWin,
        $setTie
    );
    
    if (!$winnerStmt->execute()) {
        echo "<p class='error'><strong>Error updating winner statistics for match {$match['fsl_match_id']}:</strong> " . $winnerStmt->error . "</p>";
        $errorCount++;
    }
    $winnerStmt->close();
    
    // Process loser statistics
    $updateLoserQuery = "INSERT INTO FSL_STATISTICS 
        (Player_ID, Alias_ID, Division, Race, MapsW, MapsL, SetsW, SetsL, SetsT) 
    VALUES 
        (?, ?, ?, ?, ?, ?, 0, ?, ?)
    ON DUPLICATE KEY UPDATE 
        MapsW = MapsW + ?, 
        MapsL = MapsL + ?, 
        SetsL = SetsL + ?,
        SetsT = SetsT + ?";
    
    $loserStmt = $conn->prepare($updateLoserQuery);
    $loserStmt->bind_param(
        "iissiiiiiiii", 
        $match['loser_player_id'], 
        $match['loser_alias_id'], 
        $match['division'], 
        $match['loser_race'], 
        $match['map_loss'], 
        $match['map_win'],
        $setLoss,
        $setTie,
        $match['map_loss'],
        $match['map_win'],
        $setLoss,
        $setTie
    );
    
    if (!$loserStmt->execute()) {
        echo "<p class='error'><strong>Error updating loser statistics for match {$match['fsl_match_id']}:</strong> " . $loserStmt->error . "</p>";
        $errorCount++;
    }
    $loserStmt->close();
    
    $processedCount++;
}

echo "<p class='info'>Processed $processedCount matches with $errorCount errors.</p>";

if ($errorCount > 0) {
    $conn->rollback();
    echo "<p class='error'><strong>Rolled back.</strong> Career stats were left unchanged.</p>";
} else {
    $conn->commit();
    echo "<p class='success'><strong>Career stats saved.</strong></p>";
}

// -------------------------------------------------------
// Refresh rankings/rankings.json (season_* / alltime_* from fsl_matches, same as rankings admin)
// -------------------------------------------------------
$rankingsJsonNote = '';
$rankingsFile = __DIR__ . '/rankings/rankings.json';
if (!is_readable($rankingsFile)) {
    $rankingsJsonNote = '<p class="info"><strong>rankings.json:</strong> File not readable; skipped refresh.</p>';
} else {
    require_once __DIR__ . '/rankings/rankings_enrich.php';
    $raw = file_get_contents($rankingsFile);
    $rankings = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($rankings) || $rankings === []) {
        $rankingsJsonNote = '<p class="info"><strong>rankings.json:</strong> Empty or invalid JSON; skipped refresh.</p>';
    } else {
        try {
            $rankings = enrich_rankings_with_records($rankings, $db);
            $written = @file_put_contents($rankingsFile, json_encode($rankings, JSON_PRETTY_PRINT), LOCK_EX);
            if ($written === false) {
                $rankingsJsonNote = '<p class="error"><strong>rankings.json:</strong> Could not write file (check permissions).</p>';
            } else {
                $rankingsJsonNote = '<p class="success"><strong>rankings.json:</strong> Refreshed season and all-time map/set counts from <code>fsl_matches</code>.</p>';
            }
        } catch (Throwable $e) {
            $rankingsJsonNote = '<p class="error"><strong>rankings.json refresh failed:</strong> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        }
    }
}
echo $rankingsJsonNote;

// -------------------------------------------------------
// Close connection and complete
// -------------------------------------------------------
$conn->close();
echo "<h3>Update process complete.</h3>";
echo "<p><a href='index.php' class='btn btn-primary'>Return to Home</a></p>";
echo "</div>";

// -------------------------------------------------------
// Include Footer (contains closing HTML tags, etc.)
// -------------------------------------------------------
if (!$cliConfirm) {
    include('includes/footer.php');
}
?>
