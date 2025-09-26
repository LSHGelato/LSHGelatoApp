<?php
declare(strict_types=1);

$router->get('/fg', function () {
  require_admin();
  global $pdo;

  $rows = $pdo->query("
    SELECT t.recipe_id, r.name AS recipe_name, t.size_code,
           COALESCE(SUM(t.qty),0) AS on_hand
    FROM finished_goods_txns t
    JOIN recipes r ON r.id = t.recipe_id
    GROUP BY t.recipe_id, r.name, t.size_code
    ORDER BY r.name, t.size_code
  ")->fetchAll();

  $tbl = table_open() . "
    <tr><th>Recipe</th><th>Size</th><th class='right'>On hand</th><th>Actions</th></tr>";
  if ($rows) {
    foreach ($rows as $r) {
      $id   = (int)$r['recipe_id'];
      $name = h($r['recipe_name']);
      $size = h($r['size_code']);
      $qty  = number_format((float)$r['on_hand'], 0);
      $tbl .= "<tr>
        <td>{$name}</td>
        <td>{$size}</td>
        <td class='right'>{$qty}</td>
        <td class='nowrap'>
          <a class='icon-btn adjust' href='".url_for("/fg/adjust?recipe_id={$id}&size={$size}")."' title='Adjust'>
            <svg class='icon'><use href=\"#i-adjust\"></use></svg><span class='sr-only'>Adjust</span>
          </a>
          <a class='icon-btn view' href='".url_for("/fg/history?recipe_id={$id}&size={$size}")."' title='History'>
            <svg class='icon'><use href=\"#i-view\"></use></svg><span class='sr-only'>History</span>
          </a>
        </td>
      </tr>";
    }
  } else {
    $tbl .= "<tr><td colspan='4' class='center muted'>No finished goods yet.</td></tr>";
  }
  $tbl .= "</table>";

  render('Finished Goods', "<h1>Finished Goods</h1>".$tbl.
    "<p><a class='btn' href='".url_for("/fg/adjust")."'>Adjust inventory</a></p>");
});

$router->get('/fg/adjust', function () {
  require_admin();
  global $pdo;

  $tok = csrf_token();
  $recipes = $pdo->query("SELECT id,name FROM recipes WHERE is_active=1 ORDER BY name")->fetchAll();

  $opts = "";
  foreach ($recipes as $r) {
    $sel = (isset($_GET['recipe_id']) && (int)$_GET['recipe_id']===(int)$r['id']) ? " selected" : "";
    $opts .= "<option value='".(int)$r['id']."'{$sel}>".h($r['name'])."</option>";
  }

  $sizeSel = function(string $cur=''): string {
    $sizes = ['quart'=>'Quart','pint'=>'Pint','single'=>'Single'];
    $html = "<select name='size_code' required>";
    foreach ($sizes as $k=>$lab) {
      $s = ($cur===$k) ? " selected" : "";
      $html .= "<option value='{$k}'{$s}>{$lab}</option>";
    }
    return $html."</select>";
  };

  $prefSize = isset($_GET['size']) ? preg_replace('/[^a-z]/','', strtolower((string)$_GET['size'])) : '';

  $form = "
    <h1>Adjust Finished Goods</h1>
    <form method='post' action='".url_for("/fg/adjust/save")."'>
      ".csrf_field($tok)."
      <div class='row'>
        <div class='col'><label>Recipe <select name='recipe_id' required>{$opts}</select></label></div>
        <div class='col'><label>Size {$sizeSel($prefSize)}</label></div>
        <div class='col'><label>Change (± units) <input type='number' name='delta' step='1' required></label></div>
        <div class='col'><label>Date <input type='date' name='txn_date' value='".h(date('Y-m-d'))."'></label></div>
      </div>
      <label>Note <input name='note' placeholder='e.g. shrink, recount, etc.'></label>
      <p><button>Save adjustment</button></p>
    </form>";
  render('FG Adjust', $form);
});

$router->post('/fg/adjust/save', function () {
  require_admin(); post_only(); csrf_verify();
  global $pdo;

  $rid  = (int)($_POST['recipe_id'] ?? 0);
  $size = preg_replace('/[^a-z]/','', strtolower((string)($_POST['size_code'] ?? '')));
  $qty  = (float)($_POST['delta'] ?? 0);
  $day  = $_POST['txn_date'] ?: date('Y-m-d');
  $note = trim((string)($_POST['note'] ?? ''));

  if ($rid<=0 || !in_array($size,['quart','pint','single'], true) || abs($qty) <= 0) {
    render('FG Adjust', "<p class='err'>Bad input.</p>"); return;
  }

  $st = $pdo->prepare("
    INSERT INTO finished_goods_txns
      (recipe_id, size_code, txn_type, qty, txn_ts, txn_date, unit_price_bwp,
       source_table, source_id, note, created_by)
    VALUES (?,?, 'adjust', ?, NOW(), ?, NULL, NULL, NULL, ?, ?)
  ");
  $st->execute([$rid, $size, $qty, $day, ($note!==''?$note:null), (int)($_SESSION['user']['id'] ?? 0)]);
  header('Location: ' . url_for('/fg'));
  exit;
});

$router->get('/fg/history', function () {
  require_admin();
  global $pdo;

  $rid = (int)($_GET['recipe_id'] ?? 0);
  $size = preg_replace('/[^a-z]/','', strtolower((string)($_GET['size'] ?? '')));

  $r = $pdo->prepare("SELECT name FROM recipes WHERE id=?"); $r->execute([$rid]); $name = (string)($r->fetchColumn() ?: '');
  if ($rid<=0 || !in_array($size,['quart','pint','single'], true) || $name==='') {
    render('FG History', "<p class='err'>Bad input.</p>"); return;
  }

  $rows = $pdo->prepare("
    SELECT txn_date, txn_type, qty, unit_price_bwp, note, source_table, source_id
    FROM finished_goods_txns
    WHERE recipe_id=? AND size_code=?
    ORDER BY txn_date DESC, id DESC
  ");
  $rows->execute([$rid, $size]); $rows = $rows->fetchAll();

  $tbl = table_open() . "<tr><th>Date</th><th>Type</th><th class='right'>Qty</th><th class='right'>Price (BWP)</th><th>Note</th></tr>";
  foreach ($rows as $t) {
    $tbl .= "<tr>
      <td>".h($t['txn_date'])."</td>
      <td>".h($t['txn_type'])."</td>
      <td class='right'>".number_format((float)$t['qty'],0)."</td>
      <td class='right'>".($t['unit_price_bwp']!==null ? number_format((float)$t['unit_price_bwp'],2) : '<span class="muted">—</span>')."</td>
      <td>".h((string)$t['note'])."</td>
    </tr>";
  }
  $tbl .= "</table>";
  render('FG History', "<h1>History — ".h($name)." (".h($size).")</h1>".$tbl."<p><a href='".url_for('/fg')."'>Back</a></p>");
});
