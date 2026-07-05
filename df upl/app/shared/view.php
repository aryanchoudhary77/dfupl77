<?php
/**
 * shared/view.php — single source of layout + design system for BOTH portals.
 * Aesthetic: "agronomic ledger" — warm paper, deep field-green, harvest gold.
 * Mobile-first. Brand logo (assets/logo.svg) shows on auth screens + invoices.
 */

declare(strict_types=1);

function view_head(array $o): void
{
    $title  = $o['title'] ?? 'Dreafield';
    $realm  = $o['realm'] ?? 'dealer';
    $user   = $o['user'] ?? null;
    $nav    = $o['nav'] ?? [];
    $sub    = $o['subtitle'] ?? null;
    $wordmark = $realm === 'admin' ? 'Dream Field · Admin' : 'Dream Field';
    $accent   = $realm === 'admin' ? 'admin' : 'dealer';
    ?><!doctype html>
<html lang="en" data-realm="<?= e($accent) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#1f4d2e">
<title><?= e($title) ?> · Dream Field Agri</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Hanken+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --paper:#f6f1e6; --paper-2:#efe8d8; --card:#fffdf8; --ink:#1c271f; --ink-soft:#46554a;
  --line:#e4dcc9; --line-strong:#d2c7ad;
  --green:#1f4d2e; --green-700:#173d24; --green-50:#e8f0e7;
  --gold:#c98a2b; --gold-soft:#f2e2c4; --clay:#b15334; --clay-soft:#f4ddd2;
  --sage:#79896f; --blue:#2f5a73;
  --ok:#2f7d46; --warn:#b8801f; --bad:#b03a2e;
  --radius:14px; --radius-sm:9px; --shadow:0 1px 2px rgba(28,39,31,.06),0 8px 24px -12px rgba(28,39,31,.18);
}
html[data-realm="admin"]{ --green:#234b63; --green-700:#1a3a4d; --green-50:#e6eef2; --theme:#234b63; }
html[data-realm="dealer"]{ --theme:#1f4d2e; }
*{box-sizing:border-box}
html,body{margin:0}
body{
  font-family:"Hanken Grotesk",-apple-system,sans-serif;
  background:var(--paper); color:var(--ink);
  font-size:15px; line-height:1.5; -webkit-font-smoothing:antialiased;
  background-image:radial-gradient(120% 70% at 50% -10%, rgba(31,77,46,.06), transparent 60%);
  min-height:100vh;
}
h1,h2,h3,.serif{font-family:"Fraunces",Georgia,serif;font-weight:600;letter-spacing:-.01em;color:var(--ink)}
a{color:var(--green);text-decoration:none}
a:hover{text-decoration:underline}
.mono-num{font-family:"Fraunces",Georgia,serif;font-variant-numeric:tabular-nums;letter-spacing:-.02em}

.topbar{position:sticky;top:0;z-index:30;background:var(--green);color:#f4efe1;
  display:flex;align-items:center;gap:14px;padding:12px 18px;box-shadow:0 6px 20px -14px rgba(0,0,0,.6)}
.topbar .brand{font-family:"Fraunces",serif;font-weight:700;font-size:19px;color:#fff;display:flex;align-items:center;gap:9px}
.topbar .brand .leaf{width:22px;height:22px;display:inline-block}
.topbar .who{margin-left:auto;display:flex;align-items:center;gap:14px;font-size:13.5px;color:#e7e0cd}
.topbar .who a{color:#f3d9a6}
.wrap{max-width:1120px;margin:0 auto;padding:20px 18px 64px}

.tabs{display:flex;gap:6px;overflow-x:auto;padding:14px 18px 0;max-width:1120px;margin:0 auto;-webkit-overflow-scrolling:touch}
.tabs a{white-space:nowrap;padding:9px 14px;border-radius:999px;font-weight:600;font-size:13.5px;color:var(--ink-soft);border:1px solid transparent}
.tabs a:hover{text-decoration:none;background:var(--paper-2)}
.tabs a.active{background:var(--card);border-color:var(--line-strong);color:var(--green);box-shadow:var(--shadow)}

.page-title{margin:18px 0 4px;font-size:27px}
.page-sub{color:var(--ink-soft);margin:0 0 18px;font-size:14.5px}

.grid{display:grid;gap:14px}
.grid.c2{grid-template-columns:repeat(2,1fr)}
.grid.c3{grid-template-columns:repeat(3,1fr)}
.grid.c4{grid-template-columns:repeat(4,1fr)}
@media(max-width:820px){.grid.c3,.grid.c4{grid-template-columns:repeat(2,1fr)}}
@media(max-width:520px){.grid.c2,.grid.c3,.grid.c4{grid-template-columns:1fr}}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);padding:18px;box-shadow:var(--shadow)}
.card h3{margin:0 0 12px;font-size:16px}
.stat{position:relative;overflow:hidden}
.stat .label{font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:var(--sage);font-weight:600}
.stat .value{font-size:30px;margin-top:6px;line-height:1.05}
.stat .meta{font-size:12.5px;color:var(--ink-soft);margin-top:6px}
.stat.accent{background:linear-gradient(160deg,var(--green) 0%,var(--green-700) 100%);color:#f4efe1;border-color:transparent}
.stat.accent .label{color:#cdd9c8}.stat.accent .value,.stat.accent .meta{color:#fff}

.pill{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;border:1px solid transparent}
.pill.ok{background:var(--green-50);color:var(--ok);border-color:#bcd8c0}
.pill.warn{background:#fbf0d6;color:var(--warn);border-color:#ecd39a}
.pill.bad{background:var(--clay-soft);color:var(--bad);border-color:#e6b3a3}
.pill.muted{background:var(--paper-2);color:var(--ink-soft);border-color:var(--line-strong)}
.pill.gold{background:var(--gold-soft);color:#8a5d12;border-color:#e3c98e}
.dot{width:8px;height:8px;border-radius:50%}
.dot.green{background:var(--ok)}.dot.yellow{background:var(--warn)}.dot.red{background:var(--bad)}

table.t{width:100%;border-collapse:collapse;font-size:14px}
table.t th{ text-align:left;font-size:11.5px;text-transform:uppercase;letter-spacing:.06em;color:var(--sage);
  border-bottom:1px solid var(--line-strong);padding:10px 10px;font-weight:700}
table.t td{padding:11px 10px;border-bottom:1px solid var(--line)}
table.t tr:last-child td{border-bottom:none}
table.t td.num,table.t th.num{text-align:right;font-variant-numeric:tabular-nums}
.table-scroll{overflow-x:auto}
.debit{color:var(--bad)} .credit{color:var(--ok)}

label.fld{display:block;margin:12px 0}
label.fld .lab{display:block;font-size:12.5px;font-weight:600;color:var(--ink-soft);margin-bottom:5px}
input,select,textarea{width:100%;padding:11px 12px;border:1px solid var(--line-strong);border-radius:var(--radius-sm);
  font:inherit;background:#fff;color:var(--ink)}
input:focus,select:focus,textarea:focus{outline:2px solid var(--green);outline-offset:1px;border-color:var(--green)}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:11px 18px;border-radius:999px;
  font-weight:700;font-size:14px;border:1px solid transparent;cursor:pointer;background:var(--green);color:#fff}
.btn:hover{text-decoration:none;filter:brightness(1.06)}
.btn.gold{background:var(--gold);color:#2a1c05}
.btn.ghost{background:transparent;color:var(--green);border-color:var(--line-strong)}
.btn.sm{padding:7px 13px;font-size:13px}
.btn[disabled]{opacity:.5;cursor:not-allowed}

.alert{border-radius:var(--radius-sm);padding:12px 14px;margin:0 0 14px;font-size:14px;border:1px solid}
.alert.info{background:var(--green-50);border-color:#bcd8c0;color:var(--green-700)}
.alert.error{background:var(--clay-soft);border-color:#e6b3a3;color:#7a2d1c}
.alert.warn{background:#fbf0d6;border-color:#ecd39a;color:#7a5610}
.alert.success{background:var(--green-50);border-color:#bcd8c0;color:var(--ok)}

.auth{min-height:100vh;display:grid;place-items:center;padding:24px}
.auth .panel{width:100%;max-width:410px;background:var(--card);border:1px solid var(--line);border-radius:18px;
  padding:30px 26px;box-shadow:var(--shadow)}
.auth-logo{display:block;margin:0 auto 16px;max-width:240px;height:auto}
.auth .mark{font-family:"Fraunces",serif;font-weight:700;font-size:26px;color:var(--green);display:flex;align-items:center;gap:10px;margin-bottom:4px}
.auth .tag{color:var(--ink-soft);font-size:13.5px;margin-bottom:18px}
.muted{color:var(--ink-soft)} .small{font-size:12.5px}
.bar{height:8px;border-radius:999px;background:var(--paper-2);overflow:hidden}
.bar > span{display:block;height:100%;background:linear-gradient(90deg,var(--green),var(--gold))}
.row-between{display:flex;align-items:center;justify-content:space-between;gap:12px}
.spacer{height:14px}
hr.sep{border:none;border-top:1px solid var(--line);margin:18px 0}
.avatar{width:44px;height:44px;border-radius:50%;object-fit:cover;border:2px solid var(--line-strong);background:var(--paper-2)}
.avatar.lg{width:84px;height:84px}
</style>
</head>
<body>
<?php if ($user !== null): ?>
<header class="topbar">
  <span class="brand"><?= leaf_svg() ?><?= e($wordmark) ?></span>
  <span class="who">
    <span>Hi, <strong><?= e($user) ?></strong></span>
    <?php if ($realm === 'dealer'): ?><a href="profile.php">Profile</a><?php endif; ?>
    <a href="logout.php">Sign out</a>
  </span>
</header>
<?php if ($nav): ?>
<nav class="tabs">
  <?php foreach ($nav as $n): ?>
    <a href="<?= e($n['href']) ?>" class="<?= !empty($n['active']) ? 'active' : '' ?>"><?= e($n['label']) ?></a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
<main class="wrap">
  <?php if ($title): ?><h1 class="page-title"><?= e($title) ?></h1><?php endif; ?>
  <?php if ($sub): ?><p class="page-sub"><?= e($sub) ?></p><?php endif; ?>
  <?php render_flash(); ?>
<?php else: ?>
<div class="auth"><div class="panel">
<img class="auth-logo" src="assets/logo.svg" alt="Dream Field Agri Solution">
<?php endif; ?>
<?php }

function view_foot(): void
{
    if (isset($GLOBALS['__auth_shell']) && $GLOBALS['__auth_shell']) {
        echo '</div></div></body></html>';
    } else {
        echo '</main></body></html>';
    }
}

/** Render queued flash messages once. */
function render_flash(): void
{
    foreach (flash_take() as $f) {
        $cls = in_array($f['type'], ['error', 'warn', 'success', 'info'], true) ? $f['type'] : 'info';
        echo '<div class="alert ' . $cls . '">' . e($f['msg']) . '</div>';
    }
}

/** Small inline leaf wordmark glyph (used on the dark top bar). */
function leaf_svg(): string
{
    return '<svg class="leaf" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<path d="M21 3C9 3 4 9 4 17c0 1.5.3 2.8.8 4 .6-3.8 2.7-6.7 6.2-8.4 2.6-1.3 4.6-2 6-3.6-3.3 1-6 1.6-8.3 3.1C16 9.5 19 7 21 3Z" fill="currentColor"/>'
        . '</svg>';
}

/** Status / risk / category pills. */
function status_pill(string $status): string
{
    $map = [
        'active' => 'ok', 'pending' => 'warn', 'pending_approval' => 'warn',
        'suspended' => 'bad', 'blocked' => 'bad', 'inactive' => 'muted',
        'approved' => 'ok', 'processing' => 'gold', 'completed' => 'ok',
        'cancelled' => 'muted', 'returned' => 'bad',
        'paid' => 'ok', 'partial' => 'warn', 'open' => 'muted', 'overdue' => 'bad',
        'verified' => 'ok', 'rejected' => 'bad', 'resolved' => 'ok',
    ];
    $cls = $map[$status] ?? 'muted';
    return '<span class="pill ' . $cls . '">' . e(ucwords(str_replace('_', ' ', $status))) . '</span>';
}

function risk_pill(string $level): string
{
    $cls = ['green' => 'ok', 'yellow' => 'warn', 'red' => 'bad'][$level] ?? 'muted';
    return '<span class="pill ' . $cls . '"><span class="dot ' . e($level) . '"></span>' . e(ucfirst($level)) . '</span>';
}

function category_pill(string $cat): string
{
    return '<span class="pill gold">' . e($cat) . '</span>';
}

/** Build the dealer tab nav, marking $active. */
function dealer_nav(string $active): array
{
    $items = [
        'dashboard' => ['Dashboard', 'index.php'],
        'catalogue' => ['Catalogue', 'catalogue.php'],
        'orders'    => ['Orders', 'orders.php'],
        'ledger'    => ['Statement', 'ledger.php'],
        'payments'  => ['Payments', 'payments.php'],
        'rewards'   => ['Rewards', 'rewards.php'],
        'refer'     => ['Refer & Earn', 'referrals.php'],
        'insights'  => ['Insights', 'analytics.php'],
    ];
    $nav = [];
    foreach ($items as $k => [$label, $href]) {
        $nav[] = ['label' => $label, 'href' => $href, 'active' => $k === $active];
    }
    return $nav;
}

/** Build the admin tab nav, marking $active. */
function admin_nav(string $active): array
{
    $items = [
        'dashboard'    => ['Overview', 'index.php', null],
        'analytics'    => ['Analytics', 'analytics.php', 'reports.view'],
        'hq_analytics' => ['HQ Analytics', 'hq-analytics.php', 'reports.view'],
        'dealers'      => ['Dealers', 'dealers.php', 'dealer.view'],
        'dealer_bulk'  => ['Bulk Dealers', 'dealer-bulk.php', 'dealer.create'],
        'headquarters' => ['HQs', 'headquarters.php', 'headquarter.manage'],
        'catalogue'    => ['Catalogue', 'catalogue.php', 'catalogue.manage'],
        'orders'       => ['Orders', 'orders.php', 'order.view'],
        'payments'     => ['Payments', 'payments.php', 'payment.record'],
        'schemes'      => ['Schemes', 'schemes.php', 'scheme.manage'],
        'rewards'      => ['Rewards', 'rewards.php', 'reward.manage'],
        'referrals'    => ['Referrals', 'referrals.php', 'referral.view'],
        'audit'        => ['Audit log', 'audit-log.php', 'audit.view'],
    ];
    $nav = [];
    foreach ($items as $k => [$label, $href, $perm]) {
        if ($perm !== null && !admin_can($perm)) {
            continue;
        }
        $nav[] = ['label' => $label, 'href' => $href, 'active' => $k === $active];
    }
    return $nav;
}

/** <img> for a dealer's profile photo (served same-origin by photo.php). */
function dealer_avatar(int $dealerId, string $cls = 'avatar'): string
{
    return '<img class="' . e($cls) . '" src="photo.php?dealer_id=' . (int) $dealerId . '" alt="" loading="lazy">';
}
