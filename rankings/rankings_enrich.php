<?php

require_once __DIR__ . '/../includes/team_logo.php';
require_once __DIR__ . '/../includes/statistics_utils.php';

/**
 * Enrich rankings with current season and all-time games (maps) and sets W-L-T from DB.
 *
 * @param array<int,array<string,mixed>> $rankings
 * @return array<int,array<string,mixed>>
 */
function enrich_rankings_with_records(array $rankings, PDO $db): array
{
    if (empty($rankings)) {
        return $rankings;
    }
    $currentSeason = null;
    try {
        $row = $db->query('SELECT MAX(season) as s FROM fsl_matches')->fetch(PDO::FETCH_ASSOC);
        $currentSeason = $row && isset($row['s']) ? (int) $row['s'] : null;
    } catch (PDOException $e) {
        $currentSeason = null;
    }
    $names = array_unique(array_filter(array_map(static function ($p) {
        return trim((string) ($p['name'] ?? ''));
    }, $rankings)));
    $defaults = ['season_gw' => 0, 'season_gl' => 0, 'season_sw' => 0, 'season_sl' => 0, 'season_st' => 0, 'alltime_gw' => 0, 'alltime_gl' => 0, 'alltime_sw' => 0, 'alltime_sl' => 0, 'alltime_st' => 0];
    $records = [];
    $nameToRace = [];
    if (!empty($names)) {
        $racePlaceholders = implode(',', array_fill(0, count($names), '?'));
        $raceStmt = $db->prepare("
            SELECT p.Real_Name, fs.Race
            FROM Players p
            JOIN FSL_STATISTICS fs ON p.Player_ID = fs.Player_ID
            WHERE p.Real_Name IN ($racePlaceholders)
            ORDER BY p.Real_Name, (fs.MapsW + fs.MapsL) DESC, FIELD(fs.Division, 'S', 'A', 'B')
        ");
        $raceStmt->execute(array_values($names));
        while ($row = $raceStmt->fetch(PDO::FETCH_ASSOC)) {
            $realName = trim((string) ($row['Real_Name'] ?? ''));
            if ($realName === '' || isset($nameToRace[$realName])) {
                continue;
            }
            $race = trim((string) ($row['Race'] ?? ''));
            if ($race !== '') {
                $nameToRace[$realName] = $race;
                $nameToRace[strtolower($realName)] = $race;
            }
        }
    }
    // Team acronym per player, from the same Players -> Teams source fsl_teams.php uses.
    // Players row missing entirely => 'Null'; player with no Team_ID => 'FA'.
    $nameToTeam = [];
    if (!empty($names)) {
        $teamPlaceholders = implode(',', array_fill(0, count($names), '?'));
        $teamStmt = $db->prepare("
            SELECT p.Real_Name, p.Team_ID, t.Team_Name
            FROM Players p
            LEFT JOIN Teams t ON p.Team_ID = t.Team_ID
            WHERE p.Real_Name IN ($teamPlaceholders)
        ");
        $teamStmt->execute(array_values($names));
        while ($row = $teamStmt->fetch(PDO::FETCH_ASSOC)) {
            $realName = trim((string) ($row['Real_Name'] ?? ''));
            if ($realName === '' || isset($nameToTeam[$realName])) {
                continue;
            }
            $teamName = trim((string) ($row['Team_Name'] ?? ''));
            if (empty($row['Team_ID']) || $teamName === '') {
                $acronym = 'FA';
            } else {
                $acronym = getTeamAcronym($teamName) ?? 'FA';
            }
            $nameToTeam[$realName] = $acronym;
            $nameToTeam[strtolower($realName)] = $acronym;
        }
    }
    $resolveTeam = static function (string $name) use ($nameToTeam): string {
        return $nameToTeam[$name] ?? $nameToTeam[strtolower($name)] ?? 'Null';
    };
    if (empty($names) || $currentSeason === null) {
        foreach ($rankings as $i => $p) {
            foreach ($defaults as $k => $v) {
                $rankings[$i][$k] = $v;
            }
            $name = trim((string) ($p['name'] ?? ''));
            $race = $nameToRace[$name] ?? $nameToRace[strtolower($name)] ?? null;
            if ($race !== null) {
                $rankings[$i]['race'] = $race;
            }
            $rankings[$i]['team'] = $resolveTeam($name);
            $rank = (int) ($rankings[$i]['rank'] ?? $i + 1);
            $rankings[$i]['group'] = (int) ceil($rank / 4);
        }

        return $rankings;
    }
    $placeholders = implode(',', array_fill(0, count($names), '?'));
    $stmt = $db->prepare("SELECT Player_ID, Real_Name FROM Players WHERE Real_Name IN ($placeholders)");
    $stmt->execute(array_values($names));
    $nameToPid = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $nameToPid[trim($row['Real_Name'])] = (int) $row['Player_ID'];
        $nameToPid[strtolower(trim($row['Real_Name']))] = (int) $row['Player_ID'];
    }
    foreach ($names as $name) {
        $pid = $nameToPid[$name] ?? $nameToPid[strtolower($name)] ?? null;
        $rec = $defaults;
        if ($pid !== null) {
            $stmt = $db->prepare('
                SELECT
                    COALESCE(SUM(CASE WHEN winner_player_id = ? AND is_tie = 0 THEN 1 ELSE 0 END), 0) as sw,
                    COALESCE(SUM(CASE WHEN loser_player_id = ? AND is_tie = 0 THEN 1 ELSE 0 END), 0) as sl,
                    COALESCE(SUM(CASE WHEN is_tie = 1 THEN 1 ELSE 0 END), 0) as st,
                    COALESCE(SUM(CASE WHEN winner_player_id = ? THEN map_win ELSE map_loss END), 0) as gw,
                    COALESCE(SUM(CASE WHEN winner_player_id = ? THEN map_loss ELSE map_win END), 0) as gl
                FROM fsl_matches WHERE season = ? AND (winner_player_id = ? OR loser_player_id = ?)
                  AND ' . fsl_match_played_sql() . '
            ');
            $stmt->execute([$pid, $pid, $pid, $pid, $currentSeason, $pid, $pid]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            $rec['season_sw'] = (int) ($r['sw'] ?? 0);
            $rec['season_sl'] = (int) ($r['sl'] ?? 0);
            $rec['season_st'] = (int) ($r['st'] ?? 0);
            $rec['season_gw'] = (int) ($r['gw'] ?? 0);
            $rec['season_gl'] = (int) ($r['gl'] ?? 0);
            $stmt = $db->prepare('
                SELECT
                    COALESCE(SUM(CASE WHEN winner_player_id = ? AND is_tie = 0 THEN 1 ELSE 0 END), 0) as sw,
                    COALESCE(SUM(CASE WHEN loser_player_id = ? AND is_tie = 0 THEN 1 ELSE 0 END), 0) as sl,
                    COALESCE(SUM(CASE WHEN is_tie = 1 THEN 1 ELSE 0 END), 0) as st,
                    COALESCE(SUM(CASE WHEN winner_player_id = ? THEN map_win ELSE map_loss END), 0) as gw,
                    COALESCE(SUM(CASE WHEN winner_player_id = ? THEN map_loss ELSE map_win END), 0) as gl
                FROM fsl_matches WHERE (winner_player_id = ? OR loser_player_id = ?)
                  AND ' . fsl_match_played_sql() . '
            ');
            $stmt->execute([$pid, $pid, $pid, $pid, $pid, $pid]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            $rec['alltime_sw'] = (int) ($r['sw'] ?? 0);
            $rec['alltime_sl'] = (int) ($r['sl'] ?? 0);
            $rec['alltime_st'] = (int) ($r['st'] ?? 0);
            $rec['alltime_gw'] = (int) ($r['gw'] ?? 0);
            $rec['alltime_gl'] = (int) ($r['gl'] ?? 0);
        }
        $records[$name] = $rec;
        $records[strtolower($name)] = $rec;
    }
    foreach ($rankings as $i => $p) {
        $name = trim((string) ($p['name'] ?? ''));
        $rec = $records[$name] ?? $records[strtolower($name)] ?? $defaults;
        foreach ($defaults as $k => $v) {
            $rankings[$i][$k] = $rec[$k];
        }
        $race = $nameToRace[$name] ?? $nameToRace[strtolower($name)] ?? null;
        if ($race !== null) {
            $rankings[$i]['race'] = $race;
        }
        $rankings[$i]['team'] = $resolveTeam($name);
        $rank = (int) ($rankings[$i]['rank'] ?? $i + 1);
        $rankings[$i]['group'] = (int) ceil($rank / 4);
    }

    return $rankings;
}
