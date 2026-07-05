<?php
/**
 * shared/charts.php — dependency-free, server-rendered inline-SVG charts.
 *
 * No client JS and no external libraries, so the strict CSP (script-src 'self')
 * is untouched. Professionally styled: soft gradient fills, tabular numerals,
 * light gridlines, rounded bars, donut centre totals, refined legends.
 * All helpers return an HTML/SVG string; values are escaped.
 */

declare(strict_types=1);

function chart_color(int $i): string
{
    $p = ['#1f7a44', '#c98a2b', '#2f6f8f', '#b15334', '#6b8f3a', '#caa53e', '#7a6cae', '#3f9aaa'];
    return $p[$i % count($p)];
}

function chart_uid(): string
{
    static $n = 0;
    return 'c' . (++$n);
}

function chart_inr(float $v): string
{
    $a = abs($v);
    if ($a >= 10000000) return '₹' . rtrim(rtrim(number_format($v / 10000000, 2), '0'), '.') . 'Cr';
    if ($a >= 100000)   return '₹' . rtrim(rtrim(number_format($v / 100000, 2), '0'), '.') . 'L';
    if ($a >= 1000)     return '₹' . rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k';
    return '₹' . number_format($v, 0);
}

function chart_num(float $v): string
{
    $a = abs($v);
    if ($a >= 100000) return rtrim(rtrim(number_format($v / 100000, 2), '0'), '.') . 'L';
    if ($a >= 1000)   return rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k';
    return number_format($v, 0);
}

function chart_nice_max(float $max): float
{
    if ($max <= 0) return 1.0;
    $mag = pow(10, floor(log10($max)));
    foreach ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $m) {
        if ($m * $mag >= $max) return $m * $mag;
    }
    return 10 * $mag;
}

function chart_polar(float $cx, float $cy, float $r, float $deg): array
{
    $a = deg2rad($deg);
    return [$cx + $r * cos($a), $cy + $r * sin($a)];
}

/** Line / area chart. $series = [['name'=>,'values'=>[],'area'=>bool,'color'=>?], ...] */
function chart_line(array $labels, array $series, array $opt = []): string
{
    $W = 760; $H = $opt['height'] ?? 280;
    $padL = 58; $padR = 18; $padT = 18; $padB = 38;
    $fmt = $opt['fmt'] ?? (($opt['money'] ?? true) ? 'chart_inr' : 'chart_num');
    $n = max(1, count($labels));
    $max = 0.0;
    foreach ($series as $s) foreach ($s['values'] as $v) $max = max($max, (float) $v);
    $niceMax = chart_nice_max($max <= 0 ? 1 : $max);
    $plotW = $W - $padL - $padR; $plotH = $H - $padT - $padB;
    $x = fn($i) => $padL + ($n <= 1 ? $plotW / 2 : $i * $plotW / ($n - 1));
    $y = fn($v) => $padT + $plotH - ($v / $niceMax) * $plotH;

    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="chart" role="img" preserveAspectRatio="xMidYMid meet" style="width:100%;height:auto;display:block;font-family:\'Hanken Grotesk\',sans-serif">';
    $svg .= '<defs>';
    foreach ($series as $si => $s) {
        $uid = 'g' . chart_uid();
        $series[$si]['_grad'] = $uid;
        $c = $s['color'] ?? chart_color($si);
        $svg .= '<linearGradient id="' . $uid . '" x1="0" y1="0" x2="0" y2="1">'
              . '<stop offset="0%" stop-color="' . $c . '" stop-opacity="0.22"/>'
              . '<stop offset="100%" stop-color="' . $c . '" stop-opacity="0.01"/></linearGradient>';
    }
    $svg .= '</defs>';
    for ($g = 0; $g <= 4; $g++) {
        $gy = $padT + $plotH - $g / 4 * $plotH;
        $svg .= '<line x1="' . $padL . '" y1="' . round($gy, 1) . '" x2="' . ($W - $padR) . '" y2="' . round($gy, 1) . '" stroke="#ece5d4" stroke-width="1"' . ($g ? '' : ' ') . '/>';
        $svg .= '<text x="' . ($padL - 9) . '" y="' . round($gy + 3.5, 1) . '" text-anchor="end" font-size="10.5" fill="#9aa291">' . e($fmt($niceMax * $g / 4)) . '</text>';
    }
    $step = (int) ceil($n / 8);
    for ($i = 0; $i < $n; $i += $step) {
        $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 12) . '" text-anchor="middle" font-size="10.5" fill="#9aa291">' . e($labels[$i]) . '</text>';
    }
    foreach ($series as $si => $s) {
        $c = $s['color'] ?? chart_color($si);
        $pts = [];
        foreach ($s['values'] as $i => $v) $pts[] = round($x($i), 1) . ',' . round($y((float) $v), 1);
        if (!empty($s['area']) && $pts) {
            $area = $padL . ',' . round($padT + $plotH, 1) . ' ' . implode(' ', $pts) . ' ' . round($x($n - 1), 1) . ',' . round($padT + $plotH, 1);
            $svg .= '<polygon points="' . $area . '" fill="url(#' . $s['_grad'] . ')"/>';
        }
        $svg .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $c . '" stroke-width="2.6" stroke-linejoin="round" stroke-linecap="round"/>';
        $last = count($s['values']) - 1;
        foreach ($s['values'] as $i => $v) {
            $r = $i === $last ? 3.6 : 2.4;
            $svg .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($y((float) $v), 1) . '" r="' . $r . '" fill="#fff" stroke="' . $c . '" stroke-width="2"/>';
        }
        if ($last >= 0) {
            $lv = (float) $s['values'][$last];
            $svg .= '<text x="' . round($x($last), 1) . '" y="' . round($y($lv) - 9, 1) . '" text-anchor="end" font-size="10.5" font-weight="700" fill="' . $c . '">' . e($fmt($lv)) . '</text>';
        }
    }
    $svg .= '</svg>';
    return $svg . chart_legend($series);
}

/** Vertical bar chart. $items = [['label'=>,'value'=>,'color'=>?], ...] */
function chart_bar(array $items, array $opt = []): string
{
    $W = 760; $H = $opt['height'] ?? 280;
    $padL = 58; $padR = 18; $padT = 22; $padB = 42;
    $fmt = $opt['fmt'] ?? (($opt['money'] ?? true) ? 'chart_inr' : 'chart_num');
    $base = $opt['color'] ?? chart_color(0);
    $n = max(1, count($items));
    $max = 0.0; foreach ($items as $it) $max = max($max, (float) $it['value']);
    $niceMax = chart_nice_max($max <= 0 ? 1 : $max);
    $plotW = $W - $padL - $padR; $plotH = $H - $padT - $padB;
    $bw = $plotW / $n * 0.58; $gap = $plotW / $n;
    $uid = 'b' . chart_uid();

    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="chart" role="img" preserveAspectRatio="xMidYMid meet" style="width:100%;height:auto;display:block;font-family:\'Hanken Grotesk\',sans-serif">';
    $svg .= '<defs><linearGradient id="' . $uid . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="' . $base . '"/><stop offset="100%" stop-color="' . $base . '" stop-opacity="0.72"/></linearGradient></defs>';
    for ($g = 0; $g <= 4; $g++) {
        $gy = $padT + $plotH - $g / 4 * $plotH;
        $svg .= '<line x1="' . $padL . '" y1="' . round($gy, 1) . '" x2="' . ($W - $padR) . '" y2="' . round($gy, 1) . '" stroke="#ece5d4"/>';
        $svg .= '<text x="' . ($padL - 9) . '" y="' . round($gy + 3.5, 1) . '" text-anchor="end" font-size="10.5" fill="#9aa291">' . e($fmt($niceMax * $g / 4)) . '</text>';
    }
    foreach (array_values($items) as $i => $it) {
        $v = (float) $it['value'];
        $bh = $v / $niceMax * $plotH;
        $bx = $padL + $i * $gap + ($gap - $bw) / 2;
        $by = $padT + $plotH - $bh;
        $fill = isset($it['color']) ? $it['color'] : 'url(#' . $uid . ')';
        $svg .= '<rect x="' . round($bx, 1) . '" y="' . round($by, 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0.5, $bh), 1) . '" rx="4" fill="' . $fill . '"/>';
        $svg .= '<text x="' . round($bx + $bw / 2, 1) . '" y="' . ($H - 24) . '" text-anchor="middle" font-size="10.5" fill="#6a7363">' . e($it['label']) . '</text>';
        if (($opt['value_labels'] ?? false) && $v > 0) {
            $svg .= '<text x="' . round($bx + $bw / 2, 1) . '" y="' . round($by - 6, 1) . '" text-anchor="middle" font-size="10" font-weight="700" fill="#1c271f">' . e($fmt($v)) . '</text>';
        }
    }
    $svg .= '</svg>';
    return $svg;
}

/** Grouped bars (comparison). */
function chart_grouped_bar(array $labels, array $series, array $opt = []): string
{
    $W = 760; $H = $opt['height'] ?? 280;
    $padL = 58; $padR = 18; $padT = 18; $padB = 42;
    $fmt = $opt['fmt'] ?? (($opt['money'] ?? true) ? 'chart_inr' : 'chart_num');
    $n = max(1, count($labels)); $k = max(1, count($series));
    $max = 0.0; foreach ($series as $s) foreach ($s['values'] as $v) $max = max($max, (float) $v);
    $niceMax = chart_nice_max($max <= 0 ? 1 : $max);
    $plotW = $W - $padL - $padR; $plotH = $H - $padT - $padB;
    $group = $plotW / $n; $bw = $group * 0.66 / $k;

    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="chart" role="img" preserveAspectRatio="xMidYMid meet" style="width:100%;height:auto;display:block;font-family:\'Hanken Grotesk\',sans-serif">';
    for ($g = 0; $g <= 4; $g++) {
        $gy = $padT + $plotH - $g / 4 * $plotH;
        $svg .= '<line x1="' . $padL . '" y1="' . round($gy, 1) . '" x2="' . ($W - $padR) . '" y2="' . round($gy, 1) . '" stroke="#ece5d4"/>';
        $svg .= '<text x="' . ($padL - 9) . '" y="' . round($gy + 3.5, 1) . '" text-anchor="end" font-size="10.5" fill="#9aa291">' . e($fmt($niceMax * $g / 4)) . '</text>';
    }
    for ($i = 0; $i < $n; $i++) {
        $gx = $padL + $i * $group + $group * 0.17;
        foreach ($series as $si => $s) {
            $v = (float) ($s['values'][$i] ?? 0);
            $bh = $v / $niceMax * $plotH;
            $bx = $gx + $si * $bw;
            $svg .= '<rect x="' . round($bx, 1) . '" y="' . round($padT + $plotH - $bh, 1) . '" width="' . round($bw * 0.9, 1) . '" height="' . round(max(0.5, $bh), 1) . '" rx="3" fill="' . ($s['color'] ?? chart_color($si)) . '"/>';
        }
        $svg .= '<text x="' . round($padL + $i * $group + $group / 2, 1) . '" y="' . ($H - 22) . '" text-anchor="middle" font-size="10.5" fill="#6a7363">' . e($labels[$i]) . '</text>';
    }
    $svg .= '</svg>';
    return $svg . chart_legend($series);
}

/** Pie or donut with a clean legend (and centre total for donuts). */
function chart_pie(array $slices, array $opt = []): string
{
    $donut = $opt['donut'] ?? false;
    $cx = 100; $cy = 100; $r = 86; $inner = 54;
    $total = 0.0; foreach ($slices as $s) $total += (float) $s['value'];
    $fmt = $opt['fmt'] ?? null;

    $svg = '<svg viewBox="0 0 200 200" class="chart" role="img" preserveAspectRatio="xMidYMid meet" style="width:172px;max-width:46%;height:auto;font-family:\'Hanken Grotesk\',sans-serif">';
    if ($total <= 0) {
        $svg .= '<circle cx="100" cy="100" r="' . $r . '" fill="#efe8d8"/></svg>';
        return '<div class="chart-pie">' . $svg . '<div class="muted small">No data yet</div></div>';
    }
    if ($donut) {
        // rounded-cap arc segments around a ring
        $circ = 2 * M_PI * (($r + $inner) / 2);
        $rw = $r - $inner;
        $rr = ($r + $inner) / 2;
        $offset = 0.0;
        $svg .= '<circle cx="100" cy="100" r="' . round($rr, 1) . '" fill="none" stroke="#efe8d8" stroke-width="' . round($rw, 1) . '"/>';
        $svg .= '<g transform="rotate(-90 100 100)" fill="none" stroke-width="' . round($rw, 1) . '">';
        foreach ($slices as $i => $s) {
            $frac = (float) $s['value'] / $total;
            if ($frac <= 0) continue;
            $len = $frac * $circ;
            $c = $s['color'] ?? chart_color($i);
            $svg .= '<circle cx="100" cy="100" r="' . round($rr, 1) . '" stroke="' . $c . '" stroke-dasharray="' . round($len - 1.5, 2) . ' ' . round($circ - $len + 1.5, 2) . '" stroke-dashoffset="' . round(-$offset, 2) . '" stroke-linecap="round"/>';
            $offset += $len;
        }
        $svg .= '</g>';
        $svg .= '<text x="100" y="96" text-anchor="middle" font-size="13" fill="#9aa291">Total</text>';
        $svg .= '<text x="100" y="118" text-anchor="middle" font-size="19" font-weight="700" fill="#1c271f">' . e($fmt ? $fmt($total) : number_format($total)) . '</text>';
    } else {
        $angle = -90.0;
        foreach ($slices as $i => $s) {
            $frac = (float) $s['value'] / $total; $sweep = $frac * 360.0;
            $c = $s['color'] ?? chart_color($i);
            if ($frac >= 0.9999) { $svg .= '<circle cx="100" cy="100" r="' . $r . '" fill="' . $c . '"/>'; }
            else {
                [$x1, $y1] = chart_polar($cx, $cy, $r, $angle);
                [$x2, $y2] = chart_polar($cx, $cy, $r, $angle + $sweep);
                $large = $sweep > 180 ? 1 : 0;
                $svg .= '<path d="M' . $cx . ',' . $cy . ' L' . round($x1, 2) . ',' . round($y1, 2) . ' A' . $r . ',' . $r . ' 0 ' . $large . ',1 ' . round($x2, 2) . ',' . round($y2, 2) . ' Z" fill="' . $c . '" stroke="#fffdf8" stroke-width="1.5"/>';
            }
            $angle += $sweep;
        }
    }
    $svg .= '</svg>';

    $leg = '<ul class="chart-legend-list">';
    foreach ($slices as $i => $s) {
        $pct = $total > 0 ? round((float) $s['value'] / $total * 100) : 0;
        $c = $s['color'] ?? chart_color($i);
        $val = $fmt ? $fmt((float) $s['value']) : number_format((float) $s['value']);
        $leg .= '<li><span class="sw" style="background:' . $c . '"></span><span class="lbl">' . e($s['label']) . '</span><span class="val">' . e((string) $val) . ' · ' . $pct . '%</span></li>';
    }
    $leg .= '</ul>';
    return '<div class="chart-pie">' . $svg . $leg . '</div>';
}

/** Progress ring. */
function chart_progress(float $pct, string $center = '', array $opt = []): string
{
    $pct = max(0, min(100, $pct));
    $r = 54; $c = 2 * M_PI * $r; $off = $c * (1 - $pct / 100);
    $color = $opt['color'] ?? ($pct >= 90 ? '#b03a2e' : ($pct >= 70 ? '#c98a2b' : '#1f7a44'));
    $svg = '<svg viewBox="0 0 150 150" class="chart" role="img" style="width:150px;height:150px;font-family:\'Hanken Grotesk\',sans-serif">';
    $svg .= '<circle cx="75" cy="75" r="' . $r . '" fill="none" stroke="#efe8d8" stroke-width="13"/>';
    $svg .= '<circle cx="75" cy="75" r="' . $r . '" fill="none" stroke="' . $color . '" stroke-width="13" stroke-linecap="round" stroke-dasharray="' . round($c, 1) . '" stroke-dashoffset="' . round($off, 1) . '" transform="rotate(-90 75 75)"/>';
    $svg .= '<text x="75" y="73" text-anchor="middle" font-size="28" font-weight="700" fill="#1c271f">' . round($pct) . '%</text>';
    if ($center !== '') $svg .= '<text x="75" y="94" text-anchor="middle" font-size="10.5" fill="#9aa291">' . e($center) . '</text>';
    $svg .= '</svg>';
    return $svg;
}

/** Heatmap: rows × cols intensity. */
function chart_heatmap(array $rowLabels, array $colLabels, array $matrix, array $opt = []): string
{
    $cw = 70; $ch = 32; $padL = 128; $padT = 26;
    $rows = count($rowLabels); $cols = count($colLabels);
    $W = $padL + $cols * $cw + 10; $H = $padT + $rows * $ch + 10;
    $max = 0.0; foreach ($matrix as $rrow) foreach ($rrow as $v) $max = max($max, (float) $v);
    $max = $max <= 0 ? 1 : $max;
    $base = $opt['rgb'] ?? '31,122,68';
    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="chart" role="img" preserveAspectRatio="xMinYMid meet" style="width:100%;height:auto;display:block;font-family:\'Hanken Grotesk\',sans-serif">';
    foreach ($colLabels as $c => $cl) {
        $svg .= '<text x="' . round($padL + $c * $cw + $cw / 2, 1) . '" y="16" text-anchor="middle" font-size="10.5" fill="#9aa291">' . e($cl) . '</text>';
    }
    foreach ($rowLabels as $r => $rl) {
        $svg .= '<text x="' . ($padL - 10) . '" y="' . round($padT + $r * $ch + $ch / 2 + 4, 1) . '" text-anchor="end" font-size="11" fill="#6a7363">' . e($rl) . '</text>';
        foreach ($colLabels as $c => $cl) {
            $v = (float) ($matrix[$r][$c] ?? 0);
            $alpha = $v <= 0 ? 0.05 : 0.16 + 0.8 * ($v / $max);
            $x = $padL + $c * $cw; $y = $padT + $r * $ch;
            $svg .= '<rect x="' . $x . '" y="' . $y . '" width="' . ($cw - 5) . '" height="' . ($ch - 5) . '" rx="4" fill="rgba(' . $base . ',' . round($alpha, 2) . ')"/>';
        }
    }
    $svg .= '</svg>';
    return $svg;
}

function chart_legend(array $series): string
{
    if (count($series) <= 1) return '';
    $out = '<div class="chart-legend">';
    foreach ($series as $i => $s) {
        $out .= '<span><span class="sw" style="background:' . ($s['color'] ?? chart_color($i)) . '"></span>' . e($s['name'] ?? ('Series ' . ($i + 1))) . '</span>';
    }
    return $out . '</div>';
}

/** Inline CSS for legends — include once per analytics page. */
function chart_styles(): string
{
    return '<style>
    .chart-pie{display:flex;align-items:center;gap:18px;flex-wrap:wrap}
    .chart-legend-list{list-style:none;margin:0;padding:0;flex:1;min-width:170px;font-size:13px}
    .chart-legend-list li{display:flex;align-items:center;gap:9px;padding:4px 0;border-bottom:1px solid #f0ead9}
    .chart-legend-list li:last-child{border-bottom:none}
    .chart-legend-list .lbl{flex:1}
    .chart-legend-list .val{color:#6a7363;font-variant-numeric:tabular-nums;font-weight:600}
    .chart-legend{display:flex;gap:18px;flex-wrap:wrap;font-size:12.5px;color:#6a7363;margin-top:10px;justify-content:center}
    .chart-legend span{display:inline-flex;align-items:center;gap:7px}
    .sw{width:11px;height:11px;border-radius:3px;display:inline-block}
    </style>';
}
