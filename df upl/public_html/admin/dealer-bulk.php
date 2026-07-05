<?php
/** Admin - bulk dealer upload. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';

$a = require_perm('dealer.create');

if (get('template')) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dreafield_bulk_dealers_template.csv"');
    echo "dealer_code,dealer_name,headquarter\n";
    echo "DLR-0101,Shree Ganesh Agro,HQ-WEST\n";
    echo "DLR-0102,Kisan Crop Centre,HQ-NORTH\n";
    exit;
}

require SHARED_PATH . '/view.php';

$results = $_SESSION['bulk_dealer_results'] ?? null;
unset($_SESSION['bulk_dealer_results']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        flash_set('error', 'Please choose a CSV file.');
        redirect('dealer-bulk.php');
    }

    $rows = parse_csv($_FILES['file']['tmp_name']);
    $seen = [];
    $created = [];
    $errors = [];
    foreach ($rows as $i => $row) {
        $line = $i + 2;
        $code = strtoupper(trim($row['dealer_code'] ?? ''));
        if ($code !== '') {
            if (isset($seen[$code])) {
                $errors[] = ['row' => $line, 'msg' => "Duplicate dealer_code '$code' in file."];
                continue;
            }
            $seen[$code] = true;
        }
        $res = create_bulk_dealer([
            'dealer_code' => $code,
            'dealer_name' => $row['dealer_name'] ?? '',
            'headquarter' => $row['headquarter'] ?? '',
        ], (int) $a['id']);
        if ($res['ok']) {
            $created[] = $res;
        } else {
            $errors[] = ['row' => $line, 'msg' => $res['reason']];
        }
    }

    $_SESSION['bulk_dealer_results'] = ['created' => $created, 'errors' => $errors, 'filename' => $_FILES['file']['name'] ?? 'upload.csv'];
    flash_set($created ? 'success' : 'warn', count($created) . ' dealers created. ' . count($errors) . ' rows skipped.');
    redirect('dealer-bulk.php');
}

$hqs = q('SELECT hq_code, name FROM headquarters ORDER BY hq_code')->fetchAll();

view_head([
    'title' => 'Bulk Dealers',
    'subtitle' => 'Upload dealer code, dealer name and headquarter. Login ID is dealer code.',
    'realm' => 'admin',
    'user' => $a['name'],
    'nav' => admin_nav('dealer_bulk'),
]);
?>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card">
    <h3>Upload dealers</h3>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <label class="fld"><span class="lab">CSV file</span><input type="file" name="file" accept=".csv" required></label>
      <button class="btn">Create dealers</button>
    </form>
    <hr class="sep">
    <p class="small muted">Required columns: <code>dealer_code</code>, <code>dealer_name</code>, <code>headquarter</code>.</p>
    <p class="small muted">Each created dealer gets login ID = dealer code and password <strong>Dealer@12345</strong>. They must change it on first login.</p>
    <a class="btn ghost sm" href="dealer-bulk.php?template=1">Download template</a>
  </div>
  <div class="card table-scroll">
    <h3>Available headquarters</h3>
    <table class="t">
      <thead><tr><th>Code</th><th>Name</th></tr></thead>
      <tbody>
      <?php foreach ($hqs as $h): ?>
        <tr><td><strong><?= e($h['hq_code']) ?></strong></td><td><?= e($h['name']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$hqs): ?><tr><td colspan="2" class="muted">No headquarters found. Create HQs first.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($results): ?>
<div class="spacer"></div>
<div class="card table-scroll">
  <h3>Upload result - <?= e($results['filename']) ?></h3>
  <p class="small"><span class="pill ok"><?= count($results['created']) ?> created</span> <span class="pill <?= $results['errors'] ? 'bad' : 'muted' ?>"><?= count($results['errors']) ?> skipped</span></p>
  <?php if ($results['created']): ?>
    <table class="t">
      <thead><tr><th>Dealer</th><th>HQ</th><th>Login ID</th><th>Password</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($results['created'] as $r): ?>
        <tr>
          <td><strong><?= e($r['dealer_name']) ?></strong><div class="small muted"><?= e($r['dealer_code']) ?></div></td>
          <td><?= e($r['headquarter']) ?></td>
          <td><code><?= e($r['login_id']) ?></code></td>
          <td><code><?= e($r['password']) ?></code></td>
          <td><a class="btn sm ghost" href="dealer.php?id=<?= (int)$r['dealer_id'] ?>">Open</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <?php if ($results['errors']): ?>
    <hr class="sep">
    <div class="alert error small"><strong>Skipped rows</strong>
      <ul style="margin:6px 0 0;padding-left:18px">
        <?php foreach ($results['errors'] as $er): ?><li>Row <?= (int)$er['row'] ?>: <?= e($er['msg']) ?></li><?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php view_foot();
