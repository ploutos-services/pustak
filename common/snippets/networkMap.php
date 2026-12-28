/**
 * networkMap — the estate's places and the private lines between them, drawn from a feed as a small town:
 * each place a building, each line a road.
 *
 * tableRenderer calls this for any document
 * that carries `places` and `lines`, so the Feeds page needs to know nothing about maps.
 *
 *   places[{key, label, incoming}]     the order is only a hint of left to right; `incoming` false = the place's internet
 *                            connection lets nothing in, and its building is shaded and says so
 *          [{…, addresses: [{ip, fixed}]}]   the public addresses it is on; `fixed` true = it stays the same,
 *                            false = the provider may change it, absent = not said
 *          [{…, stands}]     `home` = a house, drawn as one; `cloud` = a rented server, drawn as a cloud; anything else a plain building
 *          [{…, hub: true}]  not a building but a service that joins every machine on it to every other (Tailscale):
 *                            a line to it from each place, whose count is that place's machines on it
 *   lines[{from, to, kind, dials, road, state, since, count, up}]
 *       from, to   keys of places          dials   which end opens the line; not drawn, `incoming` tells what matters of it
 *       road       `second` = the spare road, drawn narrow       since   when the state was last measured
 *       state      up | down | not-measured | undeclared (measured, and in no declaration)
 *       count, up  a line made of several: how many there are, and how many work
 *
 * THE CONNECTIONS ARE THE SUBJECT (the owner's review: where places are is visible to everybody, how they are connected is
 * not). So the lines are bright and every one is drawn, four lines as four strands; the buildings are quiet; there is
 * no table. Colour is the kind of line. A line that fails is red and broken, and says so in words.
 *
 * NOTHING HERE NAMES A PLACE. The buildings take plots by a search that wants no line behind a building, then few
 * crossings, then short lines; the same feed always gives the same town.
 *
 * WHAT DEPENDS ON WHAT is worked out from the lines alone: a place whose loss leaves others with no line to the rest
 * carries an amber sign saying whose only main way it is. A line that is down, a spare line and a hub's line do not
 * count: they do not carry the place's whole traffic. When the town has fallen apart, each part still joined is judged by
 * itself, and a place that has main lines of which none works carries a red sign saying so.
 *
 * NOTHING IS DROPPED IN SILENCE: a line whose end is not in `places` cannot be drawn, so it is named above the map.
 * A line not measured is never shown as working: a state this file does not know counts as not measured.
 *
 * Markup only. The ground is dark in both themes. The drawing keeps its size and scrolls on a narrow screen; its text
 * never shrinks.
 *
 * PROPERTIES: &json the document.
 */
// Brackets leave as entities: MODx parses a snippet's output again, and a tag in outside text would run.
$h    = function ($v) { return strtr(htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES, 'UTF-8'), ['[' => '&#91;', ']' => '&#93;']); };
$s    = function ($v) { return is_scalar($v) ? trim((string) $v) : ''; };
$data = json_decode((string) $modx->getOption('json', $scriptProperties, ''), true);
if (!is_array($data) || !is_array($data['places'] ?? null) || !is_array($data['lines'] ?? null)) {
    return '<!-- networkMap: the document carries no `places` and `lines` -->';
}

$words = ['up' => 'working', 'part' => 'partly working', 'down' => 'not working', 'not-measured' => 'not measured', 'undeclared' => 'not declared'];
$ground = '#10233b'; $bad = '#ff5c6c'; $amber = '#ffc107'; $shade = '#d0bfff';
$palette = ['#4dd4ff', '#ffa94d', '#69db7c', '#f783ac'];   // one for each kind of line, in the feed's order

$places = []; $stands = []; $closed = []; $hubs = []; $addr = [];
foreach ($data['places'] as $p) {
    if (is_array($p) && $s($p['key'] ?? '') !== '') {
        $places[$s($p['key'])] = $s($p['label'] ?? '') ?: $s($p['key']);
        if (($p['incoming'] ?? null) === false) { $closed[$s($p['key'])] = true; }   // said by the feed, never guessed from the lines
        if (in_array($s($p['stands'] ?? ''), ['home', 'cloud'], true)) { $stands[$s($p['key'])] = $s($p['stands']); }
        if (($p['hub'] ?? null) === true) { $hubs[$s($p['key'])] = true; }
        foreach (is_array($p['addresses'] ?? null) ? $p['addresses'] : [] as $ad) {
            if (is_array($ad) && $s($ad['ip'] ?? '') !== '') {
                $fx = $ad['fixed'] ?? null;
                $addr[$s($p['key'])][] = [$s($ad['ip']) . ($fx === true ? ' fixed' : ($fx === false ? ' changes' : '')), $fx];
            }
        }
    }
}
$keys = array_map('strval', array_keys($places)); $n = count($keys);
$name = function ($k) use ($places) { return $places[$k] ?? $k; };
$list = function (array $ks) use ($name): string {
    $w = array_map($name, $ks); $last = array_pop($w);
    return $w ? implode(', ', $w) . ' and ' . $last : (string) $last;
};

// ---- the lines, read once ---------------------------------------------------------------------------------
$roads = []; $unplaced = []; $used = []; $kinds = []; $hubColour = [];
$pairs = []; $open = []; $main = [];
foreach ($data['lines'] as $l) {
    if (!is_array($l)) {
        continue;
    }
    $a = $s($l['from'] ?? ''); $b = $s($l['to'] ?? '');
    $state = $s($l['state'] ?? '');
    $state = isset($words[$state]) ? $state : 'not-measured';
    $count = max(1, is_numeric($l['count'] ?? null) ? (int) $l['count'] : 1);
    $up    = is_numeric($l['up'] ?? null) ? (int) $l['up'] : null;
    if ($state === 'up' && $up !== null && $up < $count) {
        $state = $up > 0 ? 'part' : 'down';
    }
    if (!isset($places[$a], $places[$b]) || $a === $b) {
        $unplaced[] = "$a to $b";
        continue;
    }
    $second = $s($l['road'] ?? '') === 'second'; $kind = $s($l['kind'] ?? '') ?: 'line';
    $kinds[$kind] = $kinds[$kind] ?? $palette[count($kinds) % count($palette)];
    $used[$state] = true;
    foreach ([$a, $b] as $end) {
        if (isset($hubs[$end])) { $hubColour[$end] = $kinds[$kind]; }
    }
    $pk = min($a, $b) . "\n" . max($a, $b);
    $nth = $pairs[$pk] = ($pairs[$pk] ?? -1) + 1;
    if (!$second && !isset($hubs[$a]) && !isset($hubs[$b])) {
        $main[$a] = $main[$b] = true;
        if ($state !== 'down') { $open[$a][$b] = $open[$b][$a] = true; }
    }
    $roads[] = compact('a', 'b', 'state', 'second', 'count', 'up', 'nth', 'kind');
}
// Before anything is measured, a dotted map would say one thing ten times: the lines are whole and the key says it once.
$noneMeasured = array_keys($used) === ['not-measured'];

// ---- what is lost with each place: the groups left with no line between them, the largest first ------------
$groups = function (array $among, string $without = '') use ($keys, $open, $hubs): array {
    $seen = [$without => true] + $hubs; $gs = [];
    foreach ($among as $k) {
        if (isset($seen[$k])) {
            continue;
        }
        $g = []; $todo = [$k]; $seen[$k] = true;
        while ($todo) {
            $g[] = $x = (string) array_pop($todo);
            foreach (array_keys($open[$x] ?? []) as $y) {
                if (!isset($seen[$y])) { $seen[$y] = true; $todo[] = (string) $y; }
            }
        }
        $gs[] = array_values(array_intersect($keys, $g));
    }
    usort($gs, function ($x, $y) { return count($y) <=> count($x); });
    return $gs;
};
$only = [];
foreach ($groups($keys) as $part) {   // the parts still joined, each by itself: one place lost must not silence the rest
    foreach ($part as $k) {
        $gs = $groups($part, $k); array_shift($gs);
        if ($gs) { $only[$k] = array_merge(...$gs); }
    }
}
$cutOff = array_diff_key($main, $open);   // it has main lines, and none of them works

// ---- the plots -------------------------------------------------------------------------------------------
$bw = 136; $cw = 300; $rh = 260; $nc = max(4, (int) ceil($n / 3) + 1); $nr = $n > 4 ? 3 : 2;
$W = $nc * $cw; $H = $nr * $rh + 60;
$plot = function (int $i) use ($nc, $cw, $rh): array {   // every other row stands half a step aside, as streets do
    $row = intdiv($i, $nc);
    return [($i % $nc) * $cw + $cw / 2 + ($row % 2 ? 45 : -45), $row * $rh + $rh / 2 + 5];
};
$tall = function (string $k) use ($hubs): int { return isset($hubs[$k]) ? 44 : 98; };
$head = function (string $k) use ($stands, $hubs): int { return isset($stands[$k]) && !isset($hubs[$k]) ? 38 : 0; };   // a house's gable or a cloud's top
$box  = function (array $c, string $k) use ($bw, $tall, $addr, $head): array {   // the building with its sign above the roof and its addresses under it
    $t = $tall($k); return [$c[0] - $bw / 2 - 12, $c[1] - $t / 2 - 34 - $head($k), $c[0] + $bw / 2 + 12, $c[1] + $t / 2 + 12 + 30 * count($addr[$k] ?? [])];
};
$hits = function (array $p, array $q, array $r): bool {   // does the straight p-q pass through the box r
    $t0 = 0.0; $t1 = 1.0;
    foreach ([0, 1] as $ax) {
        $d = $q[$ax] - $p[$ax];
        if (abs($d) < 1e-9) {
            if ($p[$ax] < $r[$ax] || $p[$ax] > $r[$ax + 2]) { return false; }
            continue;
        }
        $u = ($r[$ax] - $p[$ax]) / $d; $v = ($r[$ax + 2] - $p[$ax]) / $d;
        $t0 = max($t0, min($u, $v)); $t1 = min($t1, max($u, $v));
        if ($t0 > $t1) { return false; }
    }
    return true;
};
$side = function (array $p, array $q, array $r) { return ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]); };
$ends = array_map(function ($pk) { return array_map('strval', explode("\n", (string) $pk)); }, array_keys($pairs));
$cost = function (array $at) use ($ends, $keys, $plot, $box, $hits, $side, $nc, $n): float {
    $c = []; $sum = 0.0;
    foreach ($keys as $i => $k) {
        $c[$k] = $plot($at[$k]);
        $sum += 0.3 * abs($at[$k] % $nc - $i * ($nc - 1) / max(1, $n - 1));   // the feed's order, left to right
    }
    foreach ($ends as $i => [$a, $b]) {
        $sum += hypot($c[$a][0] - $c[$b][0], $c[$a][1] - $c[$b][1]) / 300;
        foreach ($keys as $k) {
            if ($k !== $a && $k !== $b && $hits($c[$a], $c[$b], $box($c[$k], $k))) { $sum += 100; }
        }
        for ($j = 0; $j < $i; $j++) {
            [$d, $e] = $ends[$j];
            if ($a !== $d && $a !== $e && $b !== $d && $b !== $e
                && $side($c[$a], $c[$b], $c[$d]) * $side($c[$a], $c[$b], $c[$e]) < 0
                && $side($c[$d], $c[$e], $c[$a]) * $side($c[$d], $c[$e], $c[$b]) < 0) { $sum += 5; }
        }
    }
    return $sum;
};
// From a few fixed starts, take the best single move or swap until none helps. Fixed, so the town never reshuffles by itself.
$best = null; $bestCost = INF; $slots = $nc * $nr;
for ($start = 0; $n > 0 && $start < 12; $start++) {
    $at = [];
    foreach ($keys as $i => $k) { $at[$k] = ($i * 5 + $start) % $slots; }
    if (count(array_unique($at)) < $n) {
        foreach ($keys as $i => $k) { $at[$k] = ($i + $start) % $slots; }
    }
    $now = $cost($at);
    for ($step = 0; $step < 40; $step++) {
        $next = null;
        foreach ($keys as $k) {
            for ($t = 0; $t < $slots; $t++) {
                if ($t === $at[$k]) { continue; }
                $try = $at; $other = array_search($t, $at, true);
                if ($other !== false) { $try[$other] = $at[$k]; }
                $try[$k] = $t; $c = $cost($try);
                if ($c < $now - 1e-9) { $now = $c; $next = $try; }
            }
        }
        if ($next === null) { break; }
        $at = $next;
    }
    if ($now < $bestCost - 1e-9) { $bestCost = $now; $best = $at; }
}
$at = [];
foreach ($keys as $k) { $at[$k] = $plot($best[$k]); }
if ($at) {   // the town in the middle of its ground
    $xs = array_column($at, 0); $ys = array_column($at, 1);
    $W = max($W, max($xs) - min($xs) + 260);   // room at both sides for an address, which is wider than its building
    $low = max(array_map(function ($k) use ($at, $addr, $only, $cutOff) { return $at[$k][1] + 30 * count($addr[$k] ?? []) + (isset($only[$k]) || isset($cutOff[$k]) ? 30 : 0); }, $keys));
    $up = max(array_map($head, $keys)); $H = $low - min($ys) + 275 + $up; $mvx = $W / 2 - (max($xs) + min($xs)) / 2; $mvy = 105 + $up - min($ys);
    foreach ($keys as $k) { $at[$k][0] += $mvx; $at[$k][1] += $mvy; }
}

// ---- the lines -------------------------------------------------------------------------------------------
$drawn = ''; $tags = ''; $bends = [];
$laid = [];    // the labels already placed, as boxes
$apart = function (array $x, array $y): bool { return $x[2] <= $y[0] || $y[2] <= $x[0] || $x[3] <= $y[1] || $y[3] <= $x[1]; };
$taken = [];   // the curves already laid, as points, so a later line can keep clear of them
foreach ($roads as $l) {
    $p = $at[$l['a']]; $q = $at[$l['b']];
    if (strcmp($l['a'], $l['b']) > 0) { [$p, $q] = [$q, $p]; }   // one direction for a pair, so two lines bend apart
    $dx = $q[0] - $p[0]; $dy = $q[1] - $p[1]; $len = max(1, hypot($dx, $dy));
    // The least bend that passes behind no other building; a second line between the same two always bends.
    $pick = null; $least = INF;
    foreach ($l['nth'] > 0 ? [130, -130, 200, -200, 270, -270] : [0, 60, -60, 120, -120, 180, -180, 260, -260, 340, -340] as $bow) {
        $c = [($p[0] + $q[0]) / 2 - $dy / $len * $bow, ($p[1] + $q[1]) / 2 + $dx / $len * $bow];
        $pts = [];
        for ($i = 0; $i <= 16; $i++) {
            $t = $i / 16;
            $pts[] = [(1 - $t) ** 2 * $p[0] + 2 * $t * (1 - $t) * $c[0] + $t * $t * $q[0], (1 - $t) ** 2 * $p[1] + 2 * $t * (1 - $t) * $c[1] + $t * $t * $q[1]];
        }
        $sum = abs($bow) / 40;
        for ($i = 1; $i <= 16; $i++) {
            foreach ($keys as $k) {
                if ($k !== $l['a'] && $k !== $l['b'] && $hits($pts[$i - 1], $pts[$i], $box($at[$k], $k))) { $sum += 100; }
            }
            foreach ($taken as $old) {
                for ($j = 1; $j <= 16; $j++) {
                    if ($side($pts[$i - 1], $pts[$i], $old[$j - 1]) * $side($pts[$i - 1], $pts[$i], $old[$j]) < 0
                        && $side($old[$j - 1], $old[$j], $pts[$i - 1]) * $side($old[$j - 1], $old[$j], $pts[$i]) < 0) { $sum += 6; }
                }
            }
            if ($pts[$i][0] < 15 || $pts[$i][0] > $W - 15 || $pts[$i][1] < 15 || $pts[$i][1] > $H - 65) { $sum += 100; }
        }
        if ($sum < $least) { $least = $sum; $pick = [$c, $pts]; }
    }
    [$c, $pts] = $pick; $taken[] = $pts;
    $bends[] = [$p, $q, $c, $dx, $dy, $len];
}
$curves = $taken;
foreach ($roads as $li => $l) {
    [$p, $q, $c, $dx, $dy, $len] = $bends[$li]; $pts = $curves[$li]; [$mx, $my] = $pts[8];

    // One strand for each line of it. Of those measured, the ones that fail are red and broken.
    $n1 = min(8, $l['count']); $gap = 11; $strands = '';
    $dead = $l['state'] === 'down' ? $n1 : ($l['state'] === 'part' ? max(1, min($n1 - 1, $l['count'] - (int) $l['up'])) : 0);
    for ($i = 0; $i < $n1; $i++) {
        $o = ($i - ($n1 - 1) / 2) * $gap; $ox = -$dy / $len * $o; $oy = $dx / $len * $o; $broken = $i >= $n1 - $dead;
        $dash = $broken ? '14 12' : ($l['state'] === 'undeclared' ? '20 6 4 6' : ($l['state'] === 'not-measured' && !$noneMeasured ? '3 9' : ''));
        $d = 'M' . round($p[0] + $ox, 1) . ' ' . round($p[1] + $oy, 1) . ' Q' . round($c[0] + $ox, 1) . ' ' . round($c[1] + $oy, 1) . ' ' . round($q[0] + $ox, 1) . ' ' . round($q[1] + $oy, 1);
        $strands .= '<path d="' . $d . '" fill="none" stroke="' . ($broken ? $bad : $kinds[$l['kind']]) . '" stroke-width="' . ($l['second'] ? 3 : 6) . '"'
                  . ($dash !== '' ? ' stroke-dasharray="' . $dash . '"' : '') . '/>';
    }
    $colour = $dead === $n1 ? $bad : $kinds[$l['kind']];
    $many = $l['count'] > 1 ? ($l['up'] !== null && $dead > 0 ? $l['up'] . ' of ' . $l['count'] : $l['count'] . (isset($hubs[$l['a']]) || isset($hubs[$l['b']]) ? '' : ' lines')) : '';
    $say = $name($l['a']) . ' to ' . $name($l['b']) . ', ' . ($l['second'] ? 'spare, ' : '') . $l['kind'] . ($many !== '' ? ", $many" : '') . ': ' . $words[$l['state']];
    $drawn .= '<g data-line="' . $h($l['a'] . ' ' . $l['b']) . '" data-state="' . $h($l['state']) . '"><title>' . $h($say) . '</title>' . $strands . '</g>';
    $tag = implode(', ', array_filter([$l['second'] && !isset($hubs[$l['a']]) && !isset($hubs[$l['b']]) ? 'spare' : '', $many, in_array($l['state'], ['down', 'undeclared'], true) ? $words[$l['state']] : '']));
    if ($tag !== '') {
        $tw = 9.5 * mb_strlen($tag) + 20;
        $tx = $mx; $ty = $my; $least = INF;
        foreach ([8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13] as $i) {   // from the middle outwards, the first place free of others
            [$cx, $cy] = $pts[$i]; $me = [$cx - $tw / 2, $cy - 16, $cx + $tw / 2, $cy + 16]; $sum = abs($i - 8) / 10;
            foreach ($keys as $k) { $b4 = $box($at[$k], $k); $b4[0] += 6; $b4[2] -= 6; $sum += $apart($me, $b4) ? 0 : 10; }
            foreach ($laid as $o) { $sum += $apart($me, $o) ? 0 : 10; }
            foreach ($curves as $id => $pp) {
                if ($id === $li) { continue; }
                for ($j = 1; $j <= 16; $j++) { if ($hits($pp[$j - 1], $pp[$j], $me)) { $sum += 1; break; } }
            }
            if ($sum < $least) { $least = $sum; $tx = round($cx, 1); $ty = round($cy, 1); $keep = $me; }
        }
        $laid[] = $keep;
        $tags .= '<rect x="' . ($tx - $tw / 2) . '" y="' . ($ty - 14) . '" width="' . $tw . '" height="28" rx="6" fill="' . ($dead ? $bad : $colour) . '"/>'
               . '<text x="' . $tx . '" y="' . ($ty + 5) . '" text-anchor="middle" fill="#000" font-size="16" font-weight="700">' . $h($tag) . '</text>';
    }
}

// ---- the buildings: quiet, so the lines are what is seen ---------------------------------------------------
$boxes = '';
foreach ($keys as $k) {
    if (isset($hubs[$k])) {   // the hub: a sign, not a building
        [$x, $y] = $at[$k]; $colour = $hubColour[$k] ?? '#fff';
        $boxes .= '<g data-place="' . $h($k) . '"><rect x="' . ($x - $bw / 2) . '" y="' . ($y - 22) . '" width="' . $bw . '" height="44" rx="22" fill="' . $colour . '" stroke="' . $ground . '" stroke-width="4"/>'
                . '<text x="' . $x . '" y="' . ($y + 6) . '" text-anchor="middle" fill="#000" font-size="18" font-weight="700">' . $h($name($k)) . '</text></g>';
        continue;
    }
    [$x, $y] = $at[$k]; $t = $tall($k); $l = $x - $bw / 2; $top = $y - $t / 2; $hot = isset($only[$k]); $shut = isset($closed[$k]); $lone = isset($cutOff[$k]);
    $roof = $lone ? $bad : ($hot ? $amber : ($shut ? $shade : '#fff'));
    $windows = '';
    foreach ([40, 66] as $row => $wy) {
        for ($i = 0; $i < 5; $i++) {
            if ($row === 0 || $i !== 2) { $windows .= '<rect x="' . ($l + 13 + $i * 24) . '" y="' . ($top + $wy) . '" width="14" height="14"/>'; }
        }
    }
    $sign = implode('; ', array_filter([$lone ? 'no main line works' : '', $hot ? 'only main way to ' . $list($only[$k]) : '', $shut ? 'nothing comes in' : '']));
    $sw = 8.6 * mb_strlen($sign) + 20;
    $over = $top - 33 - $head($k); $sx = $x; $sy = $over; $least = INF;   // over the roof or under the addresses, where it hides the fewest lines: in the middle, or flush with either side
    $below = $top + $t + 6 + 30 * count($addr[$k] ?? []);
    foreach ($sign === '' ? [] : [$over, $below] as $ty) {
        foreach ([0, ($sw - $bw) / 2 - 6, ($bw - $sw) / 2 + 6, ($sw - $bw) / 2 + 40, ($bw - $sw) / 2 - 40] as $try) {
            $me = [$x + $try - $sw / 2, $ty, $x + $try + $sw / 2, $ty + 26]; $sum = abs($try) / 1000 + ($ty === $below ? 0.2 : 0);
            foreach ($curves as $id => $pp) {
                for ($j = 1; $j <= 16; $j++) { if ($hits($pp[$j - 1], $pp[$j], $me)) { $sum += min(8, $roads[$id]['count']); break; } }
            }
            foreach ($laid as $o) { $sum += $apart($me, $o) ? 0 : 5; }
            foreach ($keys as $o) { $sum += $o === $k || $apart($me, $box($at[$o], $o)) ? 0 : 5; }
            if ($me[0] < 8 || $me[2] > $W - 8) { $sum += 50; }
            if ($sum < $least) { $least = $sum; $sx = $x + $try; $sy = $ty; }
        }
    }
    if ($sign !== '') { $laid[] = [$sx - $sw / 2, $sy, $sx + $sw / 2, $sy + 26]; }
    $under = '';
    foreach ($addr[$k] ?? [] as $i => [$text, $fx]) {
        $aw = 9 * mb_strlen($text) + 16; $ay = $top + $t + 6 + 30 * $i;
        $ax = $x; $least = INF;   // in the middle, or a little aside when another place's line passes there
        foreach (range(-32, 32, 4) as $try) {
            $me = [$x + $try - $aw / 2 - 4, $ay, $x + $try + $aw / 2 + 4, $ay + 26]; $sum = abs($try) / 1000 + ($me[0] < 8 || $me[2] > $W - 8 ? 50 : 0);
            foreach ($curves as $id => $pp) {
                if ($roads[$id]['a'] === $k || $roads[$id]['b'] === $k) { continue; }
                for ($j = 1; $j <= 16; $j++) { if ($hits($pp[$j - 1], $pp[$j], $me)) { $sum++; break; } }
            }
            if ($sum < $least) { $least = $sum; $ax = $x + $try; }
        }
        $under .= '<rect x="' . ($ax - $aw / 2) . '" y="' . $ay . '" width="' . $aw . '" height="26" rx="5" fill="' . ($fx === true ? '#c3fae8' : ($fx === false ? '#ffdeeb' : '#fff')) . '"/>'
                . '<text x="' . $ax . '" y="' . ($ay + 18) . '" text-anchor="middle" fill="#000" font-size="16">' . $h($text) . '</text>';
    }
    $is = $stands[$k] ?? ''; $fill = $shut ? '#5f3dc4' : ($is === 'home' ? '#7a4a1e' : ($is === 'cloud' ? '#4a6b8f' : '#1d3a5c')); $edge = $shut ? $shade : '#9fb6cf';
    $band = $is === 'cloud' ? $top + 30 : $top - 2;   // the name: on the eaves of a house, across the middle of a cloud
    $shape = '';
    if ($is === 'home') {
        $shape = '<path d="M' . ($l - 14) . ' ' . $top . ' L' . $x . ' ' . ($top - 38) . ' L' . ($l + $bw + 14) . ' ' . $top . ' Z" fill="' . $fill . '" stroke="' . $edge . '" stroke-width="2"/>';
    } elseif ($is === 'cloud') {
        $r = $l + $bw; $b = $top + $t; $windows = '';
        $shape = '<path d="M' . ($l + 26) . ' ' . $b . ' A38 38 0 0 1 ' . ($l + 4) . ' ' . ($top + 34) . ' A34 34 0 0 1 ' . ($l + 42) . ' ' . ($top - 6)
               . ' A40 40 0 0 1 ' . ($r - 30) . ' ' . ($top - 4) . ' A34 34 0 0 1 ' . ($r - 4) . ' ' . ($top + 38) . ' A36 36 0 0 1 ' . ($r - 26) . ' ' . $b . ' Z" fill="' . $fill . '" stroke="' . $edge . '" stroke-width="2"/>';
    }
    $boxes .= '<g data-place="' . $h($k) . '"' . ($is !== '' ? ' data-stands="' . $is . '"' : '') . '>'
            . '<rect x="' . $l . '" y="' . $top . '" width="' . $bw . '" height="' . $t . '"' . ($is === 'cloud' ? ' rx="40"' : '') . ' fill="' . $fill . '"' . ($is === 'cloud' ? '' : ' stroke="' . $edge . '" stroke-width="2"') . '/>' . $shape
            . '<rect x="' . ($l - 6) . '" y="' . $band . '" width="' . ($bw + 12) . '" height="32"' . ($is === 'cloud' ? ' rx="6"' : '') . ' fill="' . $roof . '"/>'
            . '<text x="' . $x . '" y="' . ($band + 22) . '" text-anchor="middle" fill="#000" font-size="18" font-weight="700">' . $h($name($k)) . '</text>'
            . '<g fill="' . ($shut ? $shade : '#9fb6cf') . '">' . $windows . ($is === 'cloud' ? '' : '<rect x="' . ($x - 9) . '" y="' . ($top + $t - 32) . '" width="18" height="32"/>') . '</g>'
            . ($sign !== '' ? '<rect x="' . ($sx - $sw / 2) . '" y="' . $sy . '" width="' . $sw . '" height="26" rx="5" fill="' . $roof . '"/>'
                . '<text x="' . $sx . '" y="' . ($sy + 18) . '" text-anchor="middle" fill="#000" font-size="16">' . $h($sign) . '</text>' : '')
            . $under . '</g>';
}

// ---- the key: only what this map uses, on its own ground ----------------------------------------------------
$key = ''; $kx = 30; $ky = $H - 30;
$item = function (string $mark, int $wide, string $text) use (&$key, &$kx, $ky, $h) {
    $key .= '<g transform="translate(' . $kx . ' ' . $ky . ')">' . $mark . '</g><text x="' . ($kx + $wide + 10) . '" y="' . ($ky + 6) . '" fill="#fff" font-size="16">' . $h($text) . '</text>';
    $kx += $wide + 10 + (int) (8.4 * mb_strlen($text)) + 28;
};
$stroke = function (string $colour, string $dash = '') { return '<path d="M0 0 H44" stroke="' . $colour . '" stroke-width="6"' . ($dash !== '' ? ' stroke-dasharray="' . $dash . '"' : '') . '/>'; };
if (in_array('home', $stands, true)) { $item('<path d="M2 12 V-2 H-2 L15 -16 L32 -2 H28 V12 Z" fill="#7a4a1e" stroke="#9fb6cf" stroke-width="2"/>', 32, 'home'); }
if (in_array('cloud', $stands, true)) { $item('<path d="M9 12 A10 10 0 0 1 6 -6 A11 11 0 0 1 26 -9 A10 10 0 0 1 31 12 Z" fill="#4a6b8f" stroke="#9fb6cf" stroke-width="2"/>', 36, 'cloud'); }
foreach ($kinds as $kind => $colour) { $item($stroke($colour), 44, (string) $kind); }
if (isset($used['up']) || isset($used['part'])) { $item($stroke('#fff'), 44, 'solid: working'); }
if (isset($used['down']) || isset($used['part'])) { $item($stroke($bad, '14 12'), 44, 'not working'); }
if (isset($used['undeclared'])) { $item($stroke('#fff', '20 6 4 6'), 44, 'not declared'); }
if ($noneMeasured) { $item('', 0, 'Whether each line is working is not measured yet'); }
elseif (isset($used['not-measured'])) { $item($stroke('#fff', '3 9'), 44, 'not measured'); }

return ($unplaced ? '<p class="text-danger">Not on the map, because an end is not one of its places: ' . $h(implode('; ', $unplaced)) . '</p>' : '')
     . '<div class="overflow-auto"><svg xmlns="http://www.w3.org/2000/svg" class="d-block mx-auto" width="' . $W . '" height="' . $H . '" viewBox="0 0 ' . "$W $H" . '"'
     . ' role="img" aria-label="' . $n . ' places and the private lines between them">'
     . '<rect width="' . $W . '" height="' . $H . '" rx="12" fill="' . $ground . '"/>' . $drawn . $boxes . $tags . $key . '</svg></div>';
