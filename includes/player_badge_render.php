<?php
/**
 * On-the-fly FSL player signature card.
 * Career totals match view_player.php (FSL_STATISTICS). Season totals come from fsl_matches.
 * Barlow Condensed is bundled under includes/fonts (SIL Open Font License).
 */

function fsl_badge_font(bool $bold = true): string
{
    $file = $bold ? 'BarlowCondensed-Bold.ttf' : 'BarlowCondensed-Medium.ttf';
    return __DIR__ . '/fonts/' . $file;
}

function fsl_badge_load(string $path)
{
    if (!is_file($path)) {
        return null;
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $im = match ($ext) {
        'png' => @imagecreatefrompng($path),
        'jpg', 'jpeg' => @imagecreatefromjpeg($path),
        'gif' => @imagecreatefromgif($path),
        'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        default => false,
    };
    if (!$im) {
        return null;
    }
    if (!imageistruecolor($im)) {
        $tc = imagecreatetruecolor(imagesx($im), imagesy($im));
        imagealphablending($tc, false);
        imagesavealpha($tc, true);
        imagecopy($tc, $im, 0, 0, 0, 0, imagesx($im), imagesy($im));
        imagedestroy($im);
        $im = $tc;
    }
    imagealphablending($im, false);
    imagesavealpha($im, true);
    return $im;
}

function fsl_badge_rgb(int $color): array
{
    return [($color >> 16) & 255, ($color >> 8) & 255, $color & 255, ($color >> 24) & 127];
}

function fsl_badge_blit($dst, $src, int $dx, int $dy, int $dw, int $dh, int $sx = 0, int $sy = 0, ?int $sw = null, ?int $sh = null): void
{
    $sw = $sw ?? imagesx($src);
    $sh = $sh ?? imagesy($src);
    if ($sw < 1 || $sh < 1 || $dw < 1 || $dh < 1) {
        return;
    }
    $tmp = imagecreatetruecolor($dw, $dh);
    imagealphablending($tmp, false);
    imagesavealpha($tmp, true);
    $clear = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
    imagefilledrectangle($tmp, 0, 0, $dw, $dh, $clear);
    imagecopyresampled($tmp, $src, 0, 0, $sx, $sy, $dw, $dh, $sw, $sh);

    $dw = imagesx($tmp);
    $dh = imagesy($tmp);
    for ($y = 0; $y < $dh; $y++) {
        $dyy = $dy + $y;
        if ($dyy < 0 || $dyy >= imagesy($dst)) {
            continue;
        }
        for ($x = 0; $x < $dw; $x++) {
            $dxx = $dx + $x;
            if ($dxx < 0 || $dxx >= imagesx($dst)) {
                continue;
            }
            [$sr, $sg, $sb, $sa] = fsl_badge_rgb(imagecolorat($tmp, $x, $y));
            $opacity = 1 - ($sa / 127);
            if ($opacity <= 0.02) {
                continue;
            }
            [$dr, $dg, $db] = fsl_badge_rgb(imagecolorat($dst, $dxx, $dyy));
            $r = (int) round($sr * $opacity + $dr * (1 - $opacity));
            $g = (int) round($sg * $opacity + $dg * (1 - $opacity));
            $b = (int) round($sb * $opacity + $db * (1 - $opacity));
            imagesetpixel($dst, $dxx, $dyy, ($r << 16) | ($g << 8) | $b);
        }
    }
    imagedestroy($tmp);
}

function fsl_badge_text($im, string $font, float $size, int $x, int $yTop, int $color, string $text, string $align = 'left'): array
{
    if ($text === '') {
        return [0, 0];
    }
    $box = imagettfbbox($size, 0, $font, $text);
    $minX = min($box[0], $box[2], $box[4], $box[6]);
    $maxX = max($box[0], $box[2], $box[4], $box[6]);
    $minY = min($box[1], $box[3], $box[5], $box[7]);
    $maxY = max($box[1], $box[3], $box[5], $box[7]);
    $w = (int) round($maxX - $minX);
    $h = (int) round($maxY - $minY);
    $drawX = (int) round($x - $minX);
    if ($align === 'center') {
        $drawX = (int) round($x - ($w / 2) - $minX);
    } elseif ($align === 'right') {
        $drawX = (int) round($x - $w - $minX);
    }
    imagettftext($im, $size, 0, $drawX, (int) round($yTop - $minY), $color, $font, $text);
    return [$w, $h];
}

function fsl_badge_text_size(string $font, float $size, string $text): array
{
    $box = imagettfbbox($size, 0, $font, $text);
    $minX = min($box[0], $box[2], $box[4], $box[6]);
    $maxX = max($box[0], $box[2], $box[4], $box[6]);
    $minY = min($box[1], $box[3], $box[5], $box[7]);
    $maxY = max($box[1], $box[3], $box[5], $box[7]);
    return [(int) round($maxX - $minX), (int) round($maxY - $minY)];
}

function fsl_badge_text_width(string $font, float $size, string $text): int
{
    return fsl_badge_text_size($font, $size, $text)[0];
}

function fsl_badge_fit(string $font, string $text, int $maxWidth, int $start, int $min): int
{
    for ($size = $start; $size >= $min; $size--) {
        if (fsl_badge_text_width($font, $size, $text) <= $maxWidth) {
            return $size;
        }
    }
    return $min;
}

function fsl_badge_round_fill($im, int $x, int $y, int $w, int $h, int $r, int $color): void
{
    if ($r < 1) {
        imagefilledrectangle($im, $x, $y, $x + $w - 1, $y + $h - 1, $color);
        return;
    }
    imagefilledrectangle($im, $x + $r, $y, $x + $w - $r, $y + $h, $color);
    imagefilledrectangle($im, $x, $y + $r, $x + $w, $y + $h - $r, $color);
    imagefilledellipse($im, $x + $r, $y + $r, $r * 2, $r * 2, $color);
    imagefilledellipse($im, $x + $w - $r, $y + $r, $r * 2, $r * 2, $color);
    imagefilledellipse($im, $x + $r, $y + $h - $r, $r * 2, $r * 2, $color);
    imagefilledellipse($im, $x + $w - $r, $y + $h - $r, $r * 2, $r * 2, $color);
}

function fsl_badge_corners_green($im): bool
{
    $w = imagesx($im);
    $h = imagesy($im);
    $points = [[1, 1], [$w - 2, 1], [1, $h - 2], [$w - 2, $h - 2]];
    $green = 0;
    foreach ($points as [$x, $y]) {
        if ($x < 0 || $y < 0) {
            continue;
        }
        [$r, $g, $b] = fsl_badge_rgb(imagecolorat($im, $x, $y));
        if ($g > 80 && $g > $r + 30 && $g > $b + 30) {
            $green++;
        }
    }
    return $green >= 3;
}

function fsl_badge_key_green($im): void
{
    if (!fsl_badge_corners_green($im)) {
        return;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            [$r, $g, $b, $a] = fsl_badge_rgb(imagecolorat($im, $x, $y));
            $delta = $g - max($r, $b);
            if ($g > 70 && $delta > 28) {
                $a = 127;
                $r = $g = $b = 0;
            } elseif ($delta > 12 && $g > 40) {
                $a = min(127, $a + $delta * 3);
                $g = (int) (($r + $b) / 2);
            }
            imagesetpixel($im, $x, $y, ($a << 24) | ($r << 16) | ($g << 8) | $b);
        }
    }
}

function fsl_badge_pct(int $wins, int $losses): string
{
    $total = $wins + $losses;
    if ($total <= 0) {
        return '';
    }
    $pct = round(($wins / $total) * 100, 1);
    $text = abs($pct - round($pct)) < 0.05 ? (string) (int) round($pct) : number_format($pct, 1);
    return $text . '%';
}

function fsl_badge_record(int $wins, int $losses, int $ties = 0): string
{
    return $ties > 0 ? $wins . '-' . $losses . '-' . $ties : $wins . '-' . $losses;
}

function fsl_badge_stat_line(string $kind, int $wins, int $losses, int $ties = 0): string
{
    if ($wins + $losses === 0 && $ties > 0) {
        return $kind . '  ·  ' . $ties . ($ties === 1 ? ' TIE' : ' TIES');
    }
    $pct = fsl_badge_pct($wins, $losses);
    return $pct === '' ? $kind : $kind . '  ·  ' . $pct;
}

function fsl_badge_medals(?string $json): array
{
    $data = json_decode((string) $json, true);
    if (!is_array($data) || empty($data['records']) || !is_array($data['records'])) {
        return [];
    }
    $records = $data['records'];
    usort($records, function ($a, $b) {
        return ($a['season'] ?? 0) <=> ($b['season'] ?? 0);
    });
    $medals = [];
    foreach ($records as $record) {
        if (!isset($record['result'], $record['season'])) {
            continue;
        }
        $result = (int) $record['result'];
        if ($result < 1 || $result > 3) {
            continue;
        }
        $division = trim((string) ($record['division'] ?? ''));
        $medals[] = [
            'icon' => [1 => 'gold', 2 => 'silver', 3 => 'bronze'][$result],
            'label' => 'S' . $record['season'] . ($division !== '' ? ' ' . $division : ''),
        ];
    }
    return $medals;
}

function fsl_badge_portrait_path(int $playerId, string $name, ?string $introUrl = null): ?string
{
    $dir = dirname(__DIR__) . '/images/player_thumbnails';
    $safe = str_replace(['/', '\\'], '', $name);
    $existing = null;
    foreach ([$safe . '.png', $safe . '.jpg', $playerId . '.png', $playerId . '.jpg'] as $file) {
        $path = $dir . '/' . $file;
        if (is_file($path)) {
            $existing = $path;
            break;
        }
    }
    if ($existing === null && is_dir($dir)) {
        foreach (scandir($dir) as $file) {
            if (strcasecmp(pathinfo($file, PATHINFO_FILENAME), $name) === 0 && is_file($dir . '/' . $file)) {
                $existing = $dir . '/' . $file;
                break;
            }
        }
    }

    require_once __DIR__ . '/player_thumbnail.php';
    $introUrl = trim((string) $introUrl);
    if ($introUrl !== '' && ($existing === null || thumbnailIsPlaceholder($existing))) {
        $web = getPlayerThumbnail($playerId, $introUrl, null, $name);
        if ($web) {
            $full = dirname(__DIR__) . '/' . ltrim($web, '/');
            if (is_file($full)) {
                return $full;
            }
        }
    }
    return $existing;
}

function fsl_badge_public_file(?string $webPath): ?string
{
    if ($webPath === null || $webPath === '') {
        return null;
    }
    $webPath = (string) strtok($webPath, '?');
    $full = dirname(__DIR__) . '/' . ltrim($webPath, '/');
    return is_file($full) ? $full : null;
}

function fsl_badge_fetch(PDO $db, string $name): ?array
{
    $stmt = $db->prepare(
        'SELECT p.Player_ID, p.Real_Name, p.Intro_Url, p.Championship_Record, p.TeamLeague_Championship_Record,
                t.Team_Name, fs.Division, fs.Race, fs.MapsW, fs.MapsL, fs.SetsW, fs.SetsL, fs.SetsT
         FROM Players p
         LEFT JOIN Teams t ON p.Team_ID = t.Team_ID
         LEFT JOIN FSL_STATISTICS fs ON p.Player_ID = fs.Player_ID
         WHERE p.Real_Name = ?
         ORDER BY (fs.MapsW + fs.MapsL) DESC'
    );
    $stmt->execute([$name]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return null;
    }

    $mapsW = $mapsL = $setsW = $setsL = $setsT = 0;
    foreach ($rows as $row) {
        $mapsW += (int) ($row['MapsW'] ?? 0);
        $mapsL += (int) ($row['MapsL'] ?? 0);
        $setsW += (int) ($row['SetsW'] ?? 0);
        $setsL += (int) ($row['SetsL'] ?? 0);
        $setsT += (int) ($row['SetsT'] ?? 0);
    }

    $playerId = (int) $rows[0]['Player_ID'];
    $season = getCurrentSeason($db);
    $matchStmt = $db->prepare(
        'SELECT winner_player_id, map_win, map_loss, is_tie, notes, season_extra_info
         FROM fsl_matches
         WHERE season = ? AND (winner_player_id = ? OR loser_player_id = ?)
           AND ' . fsl_match_played_sql()
    );
    $matchStmt->execute([$season, $playerId, $playerId]);
    $seasonSetsW = $seasonSetsL = $seasonTies = $seasonMapsW = $seasonMapsL = 0;
    foreach ($matchStmt as $match) {
        $won = (int) $match['winner_player_id'] === $playerId;
        $for = $won ? (int) $match['map_win'] : (int) $match['map_loss'];
        $against = $won ? (int) $match['map_loss'] : (int) $match['map_win'];
        $seasonMapsW += $for;
        $seasonMapsL += $against;
        if (fsl_match_is_tie($match)) {
            $seasonTies++;
        } elseif ($won) {
            $seasonSetsW++;
        } else {
            $seasonSetsL++;
        }
    }

    $spanStmt = $db->prepare(
        'SELECT MIN(season) AS first_season, COUNT(DISTINCT season) AS season_count
         FROM fsl_matches
         WHERE (winner_player_id = ? OR loser_player_id = ?)
           AND ' . fsl_match_played_sql()
    );
    $spanStmt->execute([$playerId, $playerId]);
    $span = $spanStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $rank = null;
    $group = null;
    $division = $rows[0]['Division'] ?? null;
    $rankingsPath = dirname(__DIR__) . '/rankings/rankings.json';
    $configPath = dirname(__DIR__) . '/rankings/rankings_config.json';
    if (is_file($rankingsPath) && is_file($configPath)) {
        $rankings = json_decode((string) file_get_contents($rankingsPath), true);
        $config = json_decode((string) file_get_contents($configPath), true);
        if (is_array($rankings) && is_array($config)) {
            foreach ($rankings as $entry) {
                if (!isset($entry['name']) || strcasecmp(trim((string) $entry['name']), $rows[0]['Real_Name']) !== 0) {
                    continue;
                }
                $rank = (int) ($entry['rank'] ?? 0);
                $group = (int) ceil($rank / 4);
                foreach (['codeS' => 'S', 'codeA' => 'A', 'codeB' => 'B'] as $code => $letter) {
                    $range = $config[$code] ?? null;
                    if ($range && $rank >= (int) $range['minRank'] && $rank <= (int) $range['maxRank']) {
                        $division = $letter;
                        break;
                    }
                }
                break;
            }
        }
    }

    $race = $rows[0]['Race'] ?? null;
    $teamName = $rows[0]['Team_Name'] ?? null;

    return [
        'id' => $playerId,
        'name' => $rows[0]['Real_Name'],
        'team' => $teamName ?: null,
        'team_logo' => fsl_badge_public_file($teamName ? getTeamLogo($teamName) : null),
        'race' => $race,
        'race_icon' => fsl_badge_public_file($race ? getRaceIconFromCode($race) : null),
        'race_name' => $race ? getRaceNameFromCode($race) : null,
        'division' => $division ?: null,
        'rank' => $rank,
        'group' => $group,
        'season' => $season,
        'first_season' => isset($span['first_season']) ? (int) $span['first_season'] : null,
        'season_count' => (int) ($span['season_count'] ?? 0),
        'season_sets' => [$seasonSetsW, $seasonSetsL, $seasonTies],
        'season_maps' => [$seasonMapsW, $seasonMapsL],
        'career_sets' => [$setsW, $setsL, $setsT],
        'career_maps' => [$mapsW, $mapsL],
        'championships' => fsl_badge_medals($rows[0]['Championship_Record'] ?? null),
        'team_championships' => fsl_badge_medals($rows[0]['TeamLeague_Championship_Record'] ?? null),
        'portrait' => fsl_badge_portrait_path($playerId, $rows[0]['Real_Name'], $rows[0]['Intro_Url'] ?? null),
        'fsl_logo' => fsl_badge_public_file('images/fsl_sc2_logo.png'),
    ];
}

function fsl_badge_load_player(PDO $db, string $name): ?array
{
    $name = trim($name);
    if ($name === '' || strlen($name) > 255) {
        return null;
    }
    $player = fsl_badge_fetch($db, $name);
    if ($player) {
        return $player;
    }
    $stmt = $db->prepare(
        'SELECT p.Real_Name
         FROM Players p
         JOIN Player_Aliases pa ON p.Player_ID = pa.Player_ID
         WHERE pa.Alias_Name = ?
         LIMIT 1'
    );
    $stmt->execute([$name]);
    $real = $stmt->fetchColumn();
    return $real ? fsl_badge_fetch($db, (string) $real) : null;
}

function fsl_badge_draw_portrait($im, array $data, int $x, int $y, int $w, int $h, int $borderColor, int $fill): void
{
    $radius = 16;
    $border = 4;
    fsl_badge_round_fill($im, $x, $y, $w, $h, $radius, $borderColor);
    $ix = $x + $border;
    $iy = $y + $border;
    $iw = $w - ($border * 2);
    $ih = $h - ($border * 2);
    $ir = $radius - $border;
    fsl_badge_round_fill($im, $ix, $iy, $iw, $ih, $ir, $fill);

    $photo = $data['portrait'] ? fsl_badge_load($data['portrait']) : null;
    if (!$photo && !empty($data['race_icon'])) {
        $photo = fsl_badge_load($data['race_icon']);
    }
    if (!$photo) {
        return;
    }
    fsl_badge_key_green($photo);
    imagefilter($photo, IMG_FILTER_BRIGHTNESS, 16);
    $sw = imagesx($photo);
    $sh = imagesy($photo);
    $scale = max($iw / $sw, $ih / $sh);
    $cropW = (int) round($iw / $scale);
    $cropH = (int) round($ih / $scale);
    $sx = (int) max(0, ($sw - $cropW) / 2);
    $sy = (int) max(0, ($sh - $cropH) / 2);
    $layer = imagecreatetruecolor($iw, $ih);
    imagealphablending($layer, false);
    imagesavealpha($layer, true);
    $clear = imagecolorallocatealpha($layer, 0, 0, 0, 127);
    imagefilledrectangle($layer, 0, 0, $iw, $ih, $clear);
    imagecopyresampled($layer, $photo, 0, 0, $sx, $sy, $iw, $ih, min($cropW, $sw - $sx), min($cropH, $sh - $sy));
    imagedestroy($photo);

    for ($py = 0; $py < $ih; $py++) {
        for ($px = 0; $px < $iw; $px++) {
            $inside = true;
            if ($px < $ir || $px >= $iw - $ir || $py < $ir || $py >= $ih - $ir) {
                $cx = $px < $ir ? $ir : ($px >= $iw - $ir ? $iw - $ir : $px);
                $cy = $py < $ir ? $ir : ($py >= $ih - $ir ? $ih - $ir : $py);
                $dx = $px - $cx;
                $dy = $py - $cy;
                $inside = ($dx * $dx + $dy * $dy) <= ($ir * $ir);
            }
            if (!$inside) {
                imagesetpixel($layer, $px, $py, $clear);
            }
        }
    }
    fsl_badge_blit($im, $layer, $ix, $iy, $iw, $ih);
    imagedestroy($layer);
}

function fsl_badge_medal_layout(int $count, array $labels, int $colW, string $bold): array
{
    $gap = 8;
    $labelSize = 28;
    $count = max(1, $count);
    $widest = 1;
    foreach ($labels as $label) {
        $widest = max($widest, fsl_badge_text_width($bold, $labelSize, $label));
    }
    $slot = $widest + 10;
    $need = ($count * $slot) + (($count - 1) * $gap);
    while ($need > $colW - 4 && $labelSize > 18) {
        $labelSize -= 2;
        $widest = 1;
        foreach ($labels as $label) {
            $widest = max($widest, fsl_badge_text_width($bold, $labelSize, $label));
        }
        $slot = $widest + 10;
        $need = ($count * $slot) + (($count - 1) * $gap);
    }
    if ($need > $colW - 4) {
        $slot = (int) (($colW - 4 - (($count - 1) * $gap)) / $count);
    }
    $imgW = min(46, $slot - 8);
    $imgH = (int) round($imgW * 222 / 140);
    return [$imgH, $imgW, $gap, $slot, $labelSize];
}

function fsl_badge_draw_medal_column($im, array $medals, string $title, int $x, int $y, int $colW, int $imgH, int $imgW, int $gap, int $slot, int $labelSize, int $cyan, int $white, string $bold): void
{
    $root = dirname(__DIR__) . '/images/';
    $icons = [
        'gold' => $root . 'gold_medal_icon.png',
        'silver' => $root . 'silver_medal_icon.png',
        'bronze' => $root . 'bronze_medal_icon.png',
    ];
    fsl_badge_text($im, $bold, 18, $x + (int) ($colW / 2), $y, $cyan, $title, 'center');
    $count = count($medals);
    $rowW = ($count * $slot) + (max(0, $count - 1) * $gap);
    $startX = $x + (int) (($colW - $rowW) / 2);
    $medalY = $y + 28;
    foreach ($medals as $i => $medal) {
        $mx = $startX + ($i * ($slot + $gap));
        $icon = fsl_badge_load($icons[$medal['icon']] ?? '');
        if ($icon) {
            fsl_badge_blit($im, $icon, $mx + (int) (($slot - $imgW) / 2), $medalY, $imgW, $imgH);
            imagedestroy($icon);
        }
        fsl_badge_text($im, $bold, $labelSize, $mx + (int) ($slot / 2), $medalY + $imgH + 6, $white, $medal['label'], 'center');
    }
}

function fsl_badge_render(array $data): void
{
    $bold = fsl_badge_font(true);
    $medium = fsl_badge_font(false);
    $width = 1200;
    $pad = 36;
    $portraitW = 140;
    $portraitH = 176;
    $chipH = 64;
    $bothMedalRows = $data['championships'] && $data['team_championships'];
    $medalColW = $bothMedalRows ? (int) (($width - ($pad * 2) - 24) / 2) : ($width - ($pad * 2));
    $medalLabels = array_merge(
        array_column($data['championships'], 'label'),
        array_column($data['team_championships'], 'label')
    );
    $medalFit = max(count($data['championships']), count($data['team_championships']));
    [$medalH, $medalW, $medalGap, $medalSlot, $medalLabelSize] = $medalFit > 0
        ? fsl_badge_medal_layout($medalFit, $medalLabels, $medalColW, fsl_badge_font(true))
        : [0, 0, 0, 0, 0];
    $medalBlock = $medalFit > 0 ? 28 + $medalH + 6 + $medalLabelSize + 14 : 0;
    $identityY = 82;
    $hasChips = !empty($data['rank']) || !empty($data['season_count']);
    $chipY = $identityY + $portraitH + 16;
    $statsY = $hasChips ? $chipY + $chipH + 16 : $identityY + $portraitH + 16;
    $statsH = 188;
    $height = $statsY + $statsH + ($medalBlock ? 16 + $medalBlock : 8) + 34;

    $im = imagecreatetruecolor($width, $height);
    imagealphablending($im, true);
    $bg = imagecolorallocate($im, 26, 26, 46);
    $inset = imagecolorallocate($im, 12, 12, 24);
    $cyan = imagecolorallocate($im, 0, 212, 255);
    $white = imagecolorallocate($im, 255, 255, 255);
    $muted = imagecolorallocate($im, 176, 184, 198);
    $line = imagecolorallocate($im, 46, 46, 72);
    imagefilledrectangle($im, 0, 0, $width, $height, $bg);
    imagefilledrectangle($im, 0, 0, $width, 5, $cyan);

    $gold = imagecolorallocate($im, 245, 197, 66);
    $seasonTint = imagecolorallocate($im, 186, 176, 255);

    $logo = $data['fsl_logo'] ? fsl_badge_load($data['fsl_logo']) : null;
    if ($logo) {
        $logoH = 44;
        $logoW = (int) round($logoH * imagesx($logo) / imagesy($logo));
        fsl_badge_blit($im, $logo, $pad, 18, $logoW, $logoH);
        imagedestroy($logo);
    }

    $showTeam = !empty($data['team']) || !empty($data['team_logo']);
    $teamMark = $showTeam ? 112 : 0;
    $teamX = $showTeam ? $width - $pad - $teamMark : $width - $pad;
    fsl_badge_draw_portrait($im, $data, $pad, $identityY, $portraitW, $portraitH, $cyan, $inset);

    $textX = $pad + $portraitW + 24;
    $textW = $teamX - $textX - 20;
    $playerName = strtoupper($data['name']);
    $nameSize = fsl_badge_fit($bold, $playerName, $textW, 76, 36);
    [, $nameH] = fsl_badge_text($im, $bold, $nameSize, $textX, $identityY + 4, $white, $playerName);

    $raceY = $identityY + $nameH + 16;
    $raceSize = 64;
    if (!empty($data['race_icon'])) {
        $raceIcon = fsl_badge_load($data['race_icon']);
        if ($raceIcon) {
            fsl_badge_blit($im, $raceIcon, $textX, $raceY, $raceSize, $raceSize);
            imagedestroy($raceIcon);
        }
    }
    if (!empty($data['division'])) {
        $codeX = $textX + (!empty($data['race_icon']) ? $raceSize + 14 : 0);
        $code = 'CODE ' . strtoupper((string) $data['division']);
        [, $codeH] = fsl_badge_text_size($bold, 32, $code);
        fsl_badge_text($im, $bold, 32, $codeX, $raceY + (int) (($raceSize - $codeH) / 2), $cyan, $code);
    }

    if (!empty($data['team_logo'])) {
        $teamLogo = fsl_badge_load($data['team_logo']);
        if ($teamLogo) {
            fsl_badge_blit($im, $teamLogo, $teamX, $identityY + 8, $teamMark, $teamMark);
            imagedestroy($teamLogo);
        }
    }
    if (!empty($data['team'])) {
        $teamSize = fsl_badge_fit($bold, (string) $data['team'], $teamMark + 36, 26, 16);
        fsl_badge_text($im, $bold, $teamSize, $teamX + (int) ($teamMark / 2), $identityY + $teamMark + 12, $gold, (string) $data['team'], 'center');
    }

    $facts = [];
    if ($data['rank']) {
        $facts[] = ['#' . $data['rank'], 'RANK', $gold];
        $facts[] = ['G' . $data['group'], 'GROUP', $cyan];
    }
    if (!empty($data['season_count'])) {
        $facts[] = [(string) $data['season_count'], 'SEASONS', $seasonTint];
    }
    $factCount = count($facts);
    if ($factCount > 0) {
        $numSize = 52;
        $labelSize = 18;
        $pairGap = 14;
        $colW = (int) (($width - ($pad * 2)) / $factCount);
        foreach ($facts as $i => $fact) {
            [$numW, $numH] = fsl_badge_text_size($bold, $numSize, $fact[0]);
            [$labW, $labH] = fsl_badge_text_size($medium, $labelSize, $fact[1]);
            $cluster = $numW + $pairGap + $labW;
            $x = $pad + ($i * $colW) + (int) (($colW - $cluster) / 2);
            fsl_badge_text($im, $bold, $numSize, $x, $chipY, $fact[2], $fact[0]);
            fsl_badge_text($im, $medium, $labelSize, $x + $numW + $pairGap, $chipY + $numH - $labH - 6, $muted, $fact[1]);
        }
    }

    $statsGap = 16;
    $statsInner = $width - ($pad * 2) - $statsGap;
    $panelWidths = [(int) ($statsInner * 0.40), $statsInner - (int) ($statsInner * 0.40)];
    $panels = [
        ['SEASON ' . $data['season'], $data['season_sets'], $data['season_maps'], (int) ($data['season_sets'][2] ?? 0), $cyan],
        ['CAREER', $data['career_sets'], $data['career_maps'], (int) ($data['career_sets'][2] ?? 0), $gold],
    ];
    $px = $pad;
    foreach ($panels as $i => $panel) {
        $statsW = $panelWidths[$i];
        fsl_badge_round_fill($im, $px, $statsY, $statsW, $statsH, 14, $inset);
        fsl_badge_text($im, $bold, 26, $px + 22, $statsY + 14, $panel[4], $panel[0]);
        $gutter = 36;
        $colW = (int) (($statsW - 44 - $gutter) / 2);
        $records = [
            [fsl_badge_record($panel[1][0], $panel[1][1], $panel[3]), fsl_badge_stat_line('SETS', $panel[1][0], $panel[1][1], $panel[3])],
            [fsl_badge_record($panel[2][0], $panel[2][1], 0), fsl_badge_stat_line('MAPS', $panel[2][0], $panel[2][1])],
        ];
        foreach ($records as $c => $record) {
            $rx = $px + 22 + ($c * ($colW + $gutter));
            $numSize = fsl_badge_fit($bold, $record[0], $colW, 68, 32);
            fsl_badge_text($im, $bold, $numSize, $rx, $statsY + 54, $white, $record[0]);
            fsl_badge_text($im, $medium, 20, $rx, $statsY + 136, $muted, $record[1]);
        }
        $split = $px + 22 + $colW + (int) ($gutter / 2);
        imagefilledrectangle($im, $split, $statsY + 58, $split + 1, $statsY + $statsH - 26, $line);
        $px += $statsW + $statsGap;
    }

    if ($medalFit > 0) {
        $medalY = $statsY + $statsH + 20;
        if ($data['championships']) {
            fsl_badge_draw_medal_column($im, $data['championships'], 'CHAMPIONSHIP', $pad, $medalY, $medalColW, $medalH, $medalW, $medalGap, $medalSlot, $medalLabelSize, $cyan, $gold, $bold);
        }
        if ($data['team_championships']) {
            $teamMedalX = $data['championships'] ? $pad + $medalColW + 24 : $pad;
            fsl_badge_draw_medal_column($im, $data['team_championships'], 'TEAM CHAMPIONSHIP', $teamMedalX, $medalY, $medalColW, $medalH, $medalW, $medalGap, $medalSlot, $medalLabelSize, $cyan, $gold, $bold);
        }
    }

    fsl_badge_text($im, $medium, 16, $width - $pad, $height - 28, $muted, 'psistorm.com/fsl', 'right');
    imagepng($im);
    imagedestroy($im);
}

function fsl_badge_not_found(): void
{
    $im = imagecreatetruecolor(640, 120);
    $bg = imagecolorallocate($im, 26, 26, 46);
    $white = imagecolorallocate($im, 255, 255, 255);
    imagefilledrectangle($im, 0, 0, 640, 120, $bg);
    fsl_badge_text($im, fsl_badge_font(true), 28, 320, 44, $white, 'PLAYER NOT FOUND', 'center');
    imagepng($im);
    imagedestroy($im);
}
