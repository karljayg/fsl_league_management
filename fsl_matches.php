<?php
/**
 * FSL Matches Page
 * Displays all FSL matches with sorting functionality
 * Uses file-based caching (15 min TTL) to reduce database load
 */

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();
require_once __DIR__ . '/includes/statistics_utils.php';

// Cache configuration
define('CACHE_FILE', __DIR__ . '/cache/fsl_matches.json');
define('CACHE_TTL', 900); // 15 minutes

// Check for valid cached data
$matches = null;
$cacheStatus = '';
$cacheTime = '';

if (file_exists(CACHE_FILE)) {
    $cacheTime = date('Y-m-d H:i:s', filemtime(CACHE_FILE));
    $cacheAge = time() - filemtime(CACHE_FILE);
    
    if ($cacheAge < CACHE_TTL) {
        $matches = json_decode(file_get_contents(CACHE_FILE), true);
        $cacheStatus = "CACHE_FRESH (age: {$cacheAge}s, created: {$cacheTime})";
    }
}

// Drop a cache built before order_number existed, once that column is present.
if (is_array($matches) && $matches !== [] && !array_key_exists('order_number', $matches[0])) {
    require_once 'includes/db.php';
    try {
        $probe = new PDO("mysql:host={$db_host};dbname={$db_name}", $db_user, $db_pass);
        $probe->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($probe->query("SHOW COLUMNS FROM fsl_matches LIKE 'order_number'")->fetch(PDO::FETCH_ASSOC)) {
            $matches = null;
            $cacheStatus = '';
        }
    } catch (PDOException $e) {
        // Keep the existing cache if the probe fails.
    }
}

if ($matches === null) {
    // Include database connection
    require_once 'includes/db.php';

    try {
        // Connect to database
        $db = new PDO("mysql:host={$db_host};dbname={$db_name}", $db_user, $db_pass);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Get FSL matches (default sort - will be re-sorted client-side or via URL params)
        // winner_team_id/loser_team_id are set for Team League matches; null for others
        $hasOrderNumber = (bool) $db->query("SHOW COLUMNS FROM fsl_matches LIKE 'order_number'")->fetch(PDO::FETCH_ASSOC);
        $orderSelect = $hasOrderNumber ? "COALESCE(fm.order_number, fm.fsl_match_id) AS order_number," : "";
        $orderBy = $hasOrderNumber
            ? "ORDER BY COALESCE(fm.order_number, fm.fsl_match_id) DESC, fm.fsl_match_id DESC"
            : "ORDER BY fm.fsl_match_id DESC";

        $query = "SELECT 
            fm.fsl_match_id,
            $orderSelect
            fm.season,
            fm.season_extra_info,
            fm.notes,
            fm.t_code,
            fm.best_of,
            fm.map_win,
            fm.map_loss,
            fm.is_tie,
            fm.winner_race,
            fm.loser_race,
            fm.source,
            fm.vod,
            p_w.Real_Name AS winner_name,
            p_l.Real_Name AS loser_name,
            t_w.Team_Name AS winner_team,
            t_l.Team_Name AS loser_team
        FROM fsl_matches fm
        JOIN Players p_w 
            ON fm.winner_player_id = p_w.Player_ID
        JOIN Players p_l 
            ON fm.loser_player_id = p_l.Player_ID
        LEFT JOIN Teams t_w ON fm.winner_team_id = t_w.Team_ID
        LEFT JOIN Teams t_l ON fm.loser_team_id = t_l.Team_ID
        LEFT JOIN users u_w 
            ON p_w.User_ID = u_w.id
        LEFT JOIN users u_l 
            ON p_l.User_ID = u_l.id
        $orderBy";

        $matches = $db->query($query)->fetchAll(PDO::FETCH_ASSOC);
        
        // Save to cache
        if (!is_dir(dirname(CACHE_FILE))) {
            mkdir(dirname(CACHE_FILE), 0755, true);
        }
        file_put_contents(CACHE_FILE, json_encode($matches));
        $cacheStatus = "DB_LIVE (cache refreshed: " . date('Y-m-d H:i:s') . ")";
        
    } catch (PDOException $e) {
        // DB failed - try stale cache as fallback
        if (file_exists(CACHE_FILE)) {
            $matches = json_decode(file_get_contents(CACHE_FILE), true);
            $cacheStatus = "CACHE_STALE_FALLBACK (DB unreachable, using cache from: {$cacheTime})";
        } else {
            die("Database unavailable and no cache exists: " . $e->getMessage());
        }
    }
}

// Get URL parameters for sorting (applied to cached data)
$defaultSort = (is_array($matches) && $matches !== [] && array_key_exists('order_number', $matches[0])) ? 'order_number' : 'fsl_match_id';
$sortField = isset($_GET['sort']) ? htmlspecialchars($_GET['sort']) : $defaultSort;
$sortDirection = isset($_GET['dir']) ? htmlspecialchars($_GET['dir']) : 'desc';

// Get URL parameters for filtering
$playerFilter = isset($_GET['player']) ? htmlspecialchars($_GET['player']) : '';
$seasonFilter = isset($_GET['season']) ? htmlspecialchars($_GET['season']) : 'all';
$raceFilter = isset($_GET['race']) ? htmlspecialchars($_GET['race']) : 'all';

// Validate sort field
$validSortFields = ['fsl_match_id', 'order_number', 'season', 'winner_name', 'loser_name', 'winner_race', 'loser_race', 'map_win', 'map_loss'];
if (!in_array($sortField, $validSortFields)) {
    $sortField = $defaultSort;
}

// Public page sorts by play order; Order column stays admin-only on the editor.
$showPlayOrder = false;

// Sort cached data in PHP
usort($matches, function($a, $b) use ($sortField, $sortDirection) {
    $aVal = $a[$sortField] ?? '';
    $bVal = $b[$sortField] ?? '';
    if ($sortField === 'order_number') {
        $aVal = $a['order_number'] ?? $a['fsl_match_id'];
        $bVal = $b['order_number'] ?? $b['fsl_match_id'];
    }
    $cmp = is_numeric($aVal) && is_numeric($bVal) ? $aVal <=> $bVal : strcasecmp((string) $aVal, (string) $bVal);
    if ($cmp === 0) {
        $cmp = ($a['fsl_match_id'] <=> $b['fsl_match_id']);
    }
    return $sortDirection === 'desc' ? -$cmp : $cmp;
});

// Set page title
$pageTitle = "FSL Matches";

// Include header
include 'includes/header.php';
echo "<!-- Data: $cacheStatus -->\n";

// Function to get sort URL
function getSortUrl($field) {
    global $sortField, $sortDirection;
    $newDirection = ($field === $sortField && $sortDirection === 'asc') ? 'desc' : 'asc';
    return "?sort={$field}&dir={$newDirection}";
}

// Function to get sort class
function getSortClass($field) {
    global $sortField, $sortDirection;
    return ($field === $sortField) ? $sortDirection : '';
}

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
?>

<div class="container mt-4">
    <h1>FSL Matches</h1>
    
    <div class="stats-container">
        <div class="filters">
            <div class="filter-group">
                <label for="season-filter">Season:</label>
                <select id="season-filter">
                    <option value="all" <?= $seasonFilter === 'all' ? 'selected' : '' ?>>All Seasons</option>
                    <?php
                    // Get unique seasons
                    $seasons = [];
                    foreach ($matches as $match) {
                        if (!empty($match['season']) && !in_array($match['season'], $seasons)) {
                            $seasons[] = $match['season'];
                        }
                    }
                    sort($seasons);
                    foreach ($seasons as $season) {
                        $selected = ($seasonFilter === $season) ? 'selected' : '';
                        echo '<option value="' . htmlspecialchars($season) . '" ' . $selected . '>' . htmlspecialchars($season) . '</option>';
                    }
                    ?>
                </select>
            </div>
            <div class="filter-group">
                <label for="race-filter">Race:</label>
                <select id="race-filter">
                    <option value="all" <?= $raceFilter === 'all' ? 'selected' : '' ?>>All Races</option>
                    <option value="T" <?= $raceFilter === 'T' ? 'selected' : '' ?>>Terran</option>
                    <option value="P" <?= $raceFilter === 'P' ? 'selected' : '' ?>>Protoss</option>
                    <option value="Z" <?= $raceFilter === 'Z' ? 'selected' : '' ?>>Zerg</option>
                    <option value="R" <?= $raceFilter === 'R' ? 'selected' : '' ?>>Random</option>
                </select>
            </div>
            <div class="filter-group">
                <label for="player-search">Search Player:</label>
                <input type="text" id="player-search" placeholder="Enter player name..." value="<?= $playerFilter ?>">
            </div>
            <div class="filter-actions">
                <button id="clear-filters" class="btn btn-clear">Clear Filters</button>
            </div>
        </div>
        
        <div class="table-responsive">
            <table id="fsl-matches-table">
                <thead>
                    <tr>
                        <th class="sortable <?= getSortClass('fsl_match_id') ?>" data-sort="fsl_match_id">
                            <a href="<?= getSortUrl('fsl_match_id') ?>">ID</a>
                        </th>
                        <?php if ($showPlayOrder): ?>
                        <th class="sortable <?= getSortClass('order_number') ?>" data-sort="order_number">
                            <a href="<?= getSortUrl('order_number') ?>">Order</a>
                        </th>
                        <?php endif; ?>
                        <th class="sortable <?= getSortClass('season') ?>" data-sort="season">
                            <a href="<?= getSortUrl('season') ?>">Season</a>
                        </th>
                        <th>Extra Info</th>
                        <th>Notes</th>
                        <th>Tournament Code</th>
                        <th>Best Of</th>
                        <th class="sortable <?= getSortClass('winner_name') ?>" data-sort="winner_name">
                            <a href="<?= getSortUrl('winner_name') ?>">Winner</a>
                        </th>
                        <th class="sortable <?= getSortClass('winner_race') ?>" data-sort="winner_race">
                            <a href="<?= getSortUrl('winner_race') ?>">Winner Race</a>
                        </th>
                        <th>Winner Team</th>
                        <th class="sortable <?= getSortClass('loser_name') ?>" data-sort="loser_name">
                            <a href="<?= getSortUrl('loser_name') ?>">Loser</a>
                        </th>
                        <th class="sortable <?= getSortClass('loser_race') ?>" data-sort="loser_race">
                            <a href="<?= getSortUrl('loser_race') ?>">Loser Race</a>
                        </th>
                        <th>Loser Team</th>
                        <th class="sortable <?= getSortClass('map_win') ?>" data-sort="map_win">
                            <a href="<?= getSortUrl('map_win') ?>">Score</a>
                        </th>
                        <th>Source</th>
                        <th>VOD</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($matches as $match): ?>
                        <tr>
                            <td><a href="view_match.php?id=<?= urlencode($match['fsl_match_id']) ?>" class="match-id-link"><?= htmlspecialchars($match['fsl_match_id']) ?></a></td>
                            <?php if ($showPlayOrder): ?>
                            <td><?= htmlspecialchars($match['order_number']) ?></td>
                            <?php endif; ?>
                            <td><?= htmlspecialchars($match['season']) ?></td>
                            <td><?= htmlspecialchars($match['season_extra_info'] ?? '') ?></td>
                            <td><?= htmlspecialchars($match['notes'] ?? '') ?></td>
                            <td><?= htmlspecialchars($match['t_code'] ?? '') ?></td>
                            <td><?= htmlspecialchars($match['best_of']) ?></td>
                            <td><a href="view_player.php?name=<?= urlencode($match['winner_name']) ?>" class="player-link"><?= htmlspecialchars($match['winner_name']) ?></a></td>
                            <td><?= htmlspecialchars($match['winner_race']) ?></td>
                            <td><?= !empty($match['winner_team']) ? htmlspecialchars($match['winner_team']) : '—' ?></td>
                            <td><a href="view_player.php?name=<?= urlencode($match['loser_name']) ?>" class="player-link"><?= htmlspecialchars($match['loser_name']) ?></a></td>
                            <td><?= htmlspecialchars($match['loser_race']) ?></td>
                            <td><?= !empty($match['loser_team']) ? htmlspecialchars($match['loser_team']) : '—' ?></td>
                            <td><?= fsl_match_is_played($match) ? ($match['map_win'] . '-' . $match['map_loss'] . (!empty($match['is_tie']) ? ' tie' : '')) : 'vs' ?></td>
                            <td>
                                <?php if (!empty($match['source'])): ?>
                                    <a href="<?= htmlspecialchars($match['source']) ?>" target="_blank" class="match-link">
                                        <?= htmlspecialchars(getDomainFromUrl($match['source'])) ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($match['vod'])): ?>
                                    <a href="<?= htmlspecialchars($match['vod']) ?>" target="_blank" class="match-link">
                                        <?= htmlspecialchars(getDomainFromUrl($match['vod'])) ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <nav id="matches-pagination" class="matches-pagination" aria-label="Match pages"></nav>
    </div>
</div>

<style>
    body {
        font-family: 'Inter', sans-serif;
        background: linear-gradient(135deg, #0f0c29, #302b63, #24243e);
        color: #e0e0e0;
        margin: 0;
        padding: 0;
        line-height: 1.4;
    }
    
    .container {
        max-width: 100%;
        margin: 20px auto;
        padding: 20px;
        overflow-x: auto;
    }
    
    h1 {
        text-align: center;
        color: #00d4ff;
        text-shadow: 0 0 15px #00d4ff;
        font-size: 2.4em;
        margin-bottom: 30px;
    }
    
    #fsl-matches-table {
        min-width: 900px;
        width: 100%;
        border-collapse: collapse;
        background: rgba(255, 255, 255, 0.1);
        border-radius: 10px;
        overflow: hidden;
        margin-bottom: 20px;
    }
    
    #fsl-matches-table th,
    #fsl-matches-table td {
        padding: 12px 15px;
        text-align: left;
        border-bottom: 1px solid rgba(255, 255, 255, 0.1);
    }
    
    #fsl-matches-table th {
        background: rgba(0, 0, 0, 0.2);
        color: #00d4ff;
        font-weight: 600;
    }
    
    #fsl-matches-table th a {
        color: #00d4ff;
        text-decoration: none;
    }
    
    #fsl-matches-table th a:hover {
        color: #ffffff;
    }
    
    #fsl-matches-table tr:hover {
        background: rgba(0, 212, 255, 0.1);
    }
    
    .sortable {
        cursor: pointer;
        position: relative;
    }
    
    .sortable.asc::after {
        content: ' ↑';
        color: #00d4ff;
    }
    
    .sortable.desc::after {
        content: ' ↓';
        color: #00d4ff;
    }
    
    .table-responsive {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        margin-bottom: 1rem;
        box-shadow: 0 5px 20px rgba(0, 0, 0, 0.4);
        border-radius: 10px;
    }
    
    @media (max-width: 768px) {
        .container {
            padding: 10px;
        }
        
        #fsl-matches-table th,
        #fsl-matches-table td {
            padding: 8px 10px;
            font-size: 14px;
        }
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
        background: #00d4ff;
        color: #0f0c29;
        text-decoration: none;
    }
    
    .filters {
        display: flex;
        flex-wrap: wrap;
        gap: 15px;
        margin-bottom: 20px;
        padding: 15px;
        background: rgba(0, 0, 0, 0.2);
        border-radius: 8px;
    }
    
    .filter-group {
        display: flex;
        flex-direction: column;
    }
    
    .filter-group label {
        margin-bottom: 5px;
        font-weight: 600;
        color: #00d4ff;
    }
    
    .filter-group select,
    .filter-group input {
        padding: 8px 12px;
        border-radius: 4px;
        border: 1px solid rgba(255, 255, 255, 0.2);
        background: rgba(0, 0, 0, 0.3);
        color: #e0e0e0;
    }
    
    .filter-actions {
        display: flex;
        align-items: flex-end;
        gap: 10px;
    }
    
    .btn {
        padding: 8px 16px;
        border-radius: 4px;
        border: none;
        cursor: pointer;
        font-weight: 600;
        transition: all 0.3s ease;
    }
    
    .btn-clear {
        background-color: #ff6f61;
        color: white;
    }
    
    .btn-clear:hover {
        background-color: #ff5a4a;
    }
    
    .stats-container {
        background: rgba(255, 255, 255, 0.1);
        border-radius: 10px;
        padding: 20px;
        margin-bottom: 25px;
        box-shadow: 0 5px 20px rgba(0, 0, 0, 0.4);
    }
    
    @media (max-width: 768px) {
        .filters {
            flex-direction: column;
        }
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

    .match-id-link {
        color: #00d4ff;
        text-decoration: none;
        transition: all 0.3s ease;
    }
    
    .match-id-link:hover {
        color: #ffffff;
        text-shadow: 0 0 5px #00d4ff;
    }

    #fsl-matches-table tbody tr {
        display: none;
    }

    .matches-pagination {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: center;
        gap: 12px 20px;
        margin-top: 18px;
    }

    .matches-page-summary {
        width: 100%;
        text-align: center;
        color: #cfd4dc;
        margin: 0;
    }

    .matches-pagination .pagination {
        margin: 0;
    }

    .matches-pagination .page-link {
        background: rgba(0, 0, 0, 0.35);
        border: 1px solid rgba(255, 255, 255, 0.2);
        color: #00d4ff;
        min-width: 2.5rem;
        text-align: center;
    }

    .matches-pagination .page-link:hover {
        background: rgba(0, 212, 255, 0.15);
        color: #ffffff;
        border-color: #00d4ff;
    }

    .matches-pagination .page-item.active .page-link {
        background: #00d4ff;
        border-color: #00d4ff;
        color: #0f0c29;
    }

    .matches-pagination .page-item.disabled .page-link {
        background: rgba(0, 0, 0, 0.2);
        border-color: rgba(255, 255, 255, 0.1);
        color: #777777;
    }

    .page-jump {
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 0;
    }

    .page-jump label,
    .page-jump span {
        margin: 0;
        color: #cfd4dc;
    }

    .page-jump input {
        width: 4.5rem;
        padding: 6px 8px;
        border-radius: 4px;
        border: 1px solid rgba(255, 255, 255, 0.2);
        background: rgba(0, 0, 0, 0.3);
        color: #e0e0e0;
    }

    .page-jump-btn {
        background: #00d4ff;
        color: #0f0c29;
        border: 0;
        border-radius: 4px;
        padding: 6px 12px;
        font-weight: 600;
        cursor: pointer;
    }

    .page-jump-btn:hover {
        filter: brightness(1.1);
    }
</style>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Filter functions
        const seasonFilter = document.getElementById('season-filter');
        const raceFilter = document.getElementById('race-filter');
        const playerSearch = document.getElementById('player-search');
        const clearFiltersBtn = document.getElementById('clear-filters');
        const matchRows = document.querySelectorAll('#fsl-matches-table tbody tr');
        const orderColOffset = <?= $showPlayOrder ? 1 : 0 ?>;
        const pagination = document.getElementById('matches-pagination');
        const pageSize = 20;
        const initialPage = parseInt(new URL(window.location).searchParams.get('page') || '1', 10);
        let currentPage = Number.isFinite(initialPage) && initialPage > 0 ? initialPage : 1;

        function matchingRows() {
            return Array.prototype.filter.call(matchRows, function (row) {
                return row.dataset.match === '1';
            });
        }

        function totalPagesFor(count) {
            return Math.max(1, Math.ceil(count / pageSize));
        }

        function applyFilters(resetPage) {
            const seasonValue = seasonFilter.value;
            const raceValue = raceFilter.value;
            const searchValue = playerSearch.value.toLowerCase();

            if (resetPage) {
                currentPage = 1;
            }
            
            matchRows.forEach(row => {
                const season = row.children[1 + orderColOffset].textContent; // Season column
                const winnerName = row.children[6 + orderColOffset].textContent.toLowerCase(); // Winner column
                const winnerRace = row.children[7 + orderColOffset].textContent; // Winner Race column
                const loserName = row.children[9 + orderColOffset].textContent.toLowerCase(); // Loser column
                const loserRace = row.children[10 + orderColOffset].textContent; // Loser Race column
                
                const seasonMatch = seasonValue === 'all' || season === seasonValue;
                const raceMatch = raceValue === 'all' || winnerRace === raceValue || loserRace === raceValue;
                const searchMatch = searchValue === '' || 
                    winnerName.includes(searchValue) || 
                    loserName.includes(searchValue);

                row.dataset.match = (seasonMatch && raceMatch && searchMatch) ? '1' : '0';
                row.style.display = 'none';
            });

            const totalPages = totalPagesFor(matchingRows().length);
            if (currentPage > totalPages) {
                currentPage = totalPages;
            }
            
            renderPage(false);
            updateURL();
        }

        function renderPage(scrollToTable) {
            const rows = matchingRows();
            const totalPages = totalPagesFor(rows.length);
            if (currentPage > totalPages) {
                currentPage = totalPages;
            }
            if (currentPage < 1) {
                currentPage = 1;
            }

            const start = (currentPage - 1) * pageSize;
            const end = Math.min(start + pageSize, rows.length);
            rows.forEach(function (row, index) {
                row.style.display = (index >= start && index < end) ? 'table-row' : 'none';
            });

            renderPager(rows.length, totalPages, start, end);

            if (scrollToTable) {
                document.getElementById('fsl-matches-table').scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        function pageWindow(totalPages) {
            if (totalPages <= 7) {
                return Array.from({ length: totalPages }, function (_, i) { return i + 1; });
            }
            const pages = [1];
            const left = Math.max(2, currentPage - 1);
            const right = Math.min(totalPages - 1, currentPage + 1);
            if (left > 2) {
                pages.push('…');
            }
            for (let page = left; page <= right; page++) {
                pages.push(page);
            }
            if (right < totalPages - 1) {
                pages.push('…');
            }
            pages.push(totalPages);
            return pages;
        }

        function renderPager(total, totalPages, start, end) {
            const summary = total === 0
                ? 'No matches found'
                : 'Showing ' + (start + 1) + '–' + end + ' of ' + total;

            const items = pageWindow(totalPages).map(function (page) {
                if (page === '…') {
                    return '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
                const active = page === currentPage ? ' active' : '';
                const current = page === currentPage ? ' aria-current="page"' : '';
                return '<li class="page-item' + active + '"><button type="button" class="page-link" data-page="' + page + '"' + current + '>' + page + '</button></li>';
            }).join('');

            const prevDisabled = currentPage <= 1 ? ' disabled' : '';
            const nextDisabled = currentPage >= totalPages ? ' disabled' : '';

            pagination.innerHTML =
                '<p class="matches-page-summary">' + summary + '</p>' +
                '<ul class="pagination">' +
                    '<li class="page-item' + prevDisabled + '"><button type="button" class="page-link" data-page="prev"' + (prevDisabled ? ' disabled' : '') + '>Previous</button></li>' +
                    items +
                    '<li class="page-item' + nextDisabled + '"><button type="button" class="page-link" data-page="next"' + (nextDisabled ? ' disabled' : '') + '>Next</button></li>' +
                '</ul>' +
                '<form class="page-jump" id="page-jump-form">' +
                    '<label for="page-jump-input">Page</label>' +
                    '<input id="page-jump-input" type="number" min="1" max="' + totalPages + '" value="' + currentPage + '" inputmode="numeric" aria-label="Page number">' +
                    '<span>of ' + totalPages + '</span>' +
                    '<button type="submit" class="page-jump-btn">Go</button>' +
                '</form>';
        }

        function goToPage(page, scrollToTable) {
            const totalPages = totalPagesFor(matchingRows().length);
            page = parseInt(page, 10);
            if (!Number.isFinite(page)) {
                return;
            }
            currentPage = Math.min(Math.max(1, page), totalPages);
            renderPage(scrollToTable);
            updateURL();
        }
        
        function updateURL() {
            const url = new URL(window.location);
            
            // Clear existing filter parameters
            url.searchParams.delete('player');
            url.searchParams.delete('season');
            url.searchParams.delete('race');
            
            // Add current filter values
            if (playerSearch.value) {
                url.searchParams.set('player', playerSearch.value);
            }
            
            if (seasonFilter.value !== 'all') {
                url.searchParams.set('season', seasonFilter.value);
            }
            
            if (raceFilter.value !== 'all') {
                url.searchParams.set('race', raceFilter.value);
            }
            
            // Preserve sort parameters
            const currentSort = url.searchParams.get('sort');
            const currentDir = url.searchParams.get('dir');
            
            if (currentSort) {
                url.searchParams.set('sort', currentSort);
            }
            
            if (currentDir) {
                url.searchParams.set('dir', currentDir);
            }

            url.searchParams.delete('page');
            if (currentPage > 1) {
                url.searchParams.set('page', String(currentPage));
            }
            
            window.history.replaceState({}, '', url);
        }
        
        function clearFilters() {
            seasonFilter.value = 'all';
            raceFilter.value = 'all';
            playerSearch.value = '';
            
            const url = new URL(window.location);
            const currentSort = url.searchParams.get('sort');
            const currentDir = url.searchParams.get('dir');
            
            url.search = '';
            
            if (currentSort) {
                url.searchParams.set('sort', currentSort);
            }
            
            if (currentDir) {
                url.searchParams.set('dir', currentDir);
            }
            
            window.location.href = url.toString();
        }
        
        // Add event listeners
        seasonFilter.addEventListener('change', function () { applyFilters(true); });
        raceFilter.addEventListener('change', function () { applyFilters(true); });
        playerSearch.addEventListener('input', function () { applyFilters(true); });
        clearFiltersBtn.addEventListener('click', clearFilters);

        pagination.addEventListener('click', function (event) {
            const button = event.target.closest('[data-page]');
            if (!button || button.disabled) {
                return;
            }
            const target = button.dataset.page;
            if (target === 'prev') {
                goToPage(currentPage - 1, true);
            } else if (target === 'next') {
                goToPage(currentPage + 1, true);
            } else {
                goToPage(target, true);
            }
        });

        pagination.addEventListener('submit', function (event) {
            if (event.target.id !== 'page-jump-form') {
                return;
            }
            event.preventDefault();
            const input = document.getElementById('page-jump-input');
            goToPage(input.value, true);
        });
        
        // Initial filter application
        applyFilters(false);
    });
</script>

<?php include 'includes/footer.php'; ?> 