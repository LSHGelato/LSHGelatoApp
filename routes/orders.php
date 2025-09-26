<?php
declare(strict_types=1);

/* Helpers */
function ord_size_select(string $name, ?string $cur=''): string {
  $sizes = ['quart'=>'Quart','pint'=>'Pint','single'=>'Single'];
  $html = "<select name='{$name}' required>";
  foreach ($sizes as $k=>$lab) {
    $s = ($cur===$k) ? " selected" : "";
    $html .= "<option value='{$k}'{$s}>{$lab}</option>";
  }
  return $html."</select>";
}

$router->get('/orders', function () {
  require_admin(); global $pdo;

  $rows = $pdo->query("
    SELECT
      o.id, o.customer_name, o.status, o.due_date,
      COUNT(ol.id) AS line_count,
      SUM(ol.qty_ordered) AS units_ordered,
      SUM(ol.qty_ordered * COALESCE(ol.unit_price,0)) AS order_value_bwp,
      SUM( GREATEST(ol.qty_ordered - COALESCE(s.qty_fulfilled,0), 0) ) AS units_open,
      SUM( GREATEST(ol.qty_ordered - COALESCE(s.qty_fulfilled,0), 0) * COALESCE(ol.unit_price,0)) AS value_open_bwp
    FROM orders o
    LEFT JOIN order_lines ol ON ol.order_id=o.id
    LEFT JOIN (
      SELECT source_id AS order_line_id, SUM(-qty) AS qty_fulfilled
      FROM finished_goods_txns
      WHERE txn_type='sale' AND source_table='order_lines'
      GROUP BY source_id
    ) s ON s.order_line_id=ol.id
    GROUP BY o.id, o.customer_name, o.status, o.due_date
    ORDER BY o.due_date ASC, o.id DESC
    LIMIT 200
  ")->fetchAll();

  $tbl = table_open()."
    <tr><th>Due</th><th>Customer</th><th>Status</th><th class='right'>Lines</th>
        <th class='right'>Units (open/ord)</th><th class='right'>Value (open/ord)</th><th>Actions</th></tr>";
  foreach ($rows as $r) {
    $openU = (int)($r['units_open'] ?? 0);
    $ordU  = (int)($r['units_ordered'] ?? 0);
    $openV = number_format((float)($r['value_open_bwp'] ?? 0),2);
    $ordV  = number_format((float)($r['order_value_bwp'] ?? 0),2);
    $tbl .= "<tr>
      <td>".h($r['due_date'])."</td>
      <td>".h((string)$r['customer_name'])."</td>
      <td>".h((string)$r['status'])."</td>
      <td class='right'>".(int)$r['line_count']."</td>
      <td class='right'>{$openU} / {$ordU}</td>
      <td class='right'>{$openV} / {$ordV}</td>
      <td class='nowrap'>
        <a class='icon-btn view' href='".url_for("/orders/view?id=".(int)$r['id'])."' title='View'>
          <svg class='icon'><use href=\"#i-view\"></use></svg><span class='sr-only'>View</span>
        </a>
        <a class='icon-btn edit' href='".url_for("/orders/edit?id=".(int)$r['id'])."' title='Edit'>
          <svg class='icon'><use href=\"#i-edit\"></use></svg><span class='sr-only'>Edit</span>
        </a>
        <a class='icon-btn adjust' href='".url_for("/orders/fulfill?id=".(int)$r['id'])."' title='Fulfill'>
          <svg class='icon'><use href=\"#i-adjust\"></use></svg><span class='sr-only'>Fulfill</span>
        </a>
      </td>
    </tr>";
  }
  if (!$rows) $tbl .= "<tr><td colspan='7' class='center muted'>No orders yet.</td></tr>";
  $tbl .= "</table>";

  $btn = "<p><a class='icon-btn new' href='".url_for('/orders/new')."' title='New'>
            <svg class='icon'><use href=\"#i-new\"></use></svg><span class='sr-only'>New</span>
          </a></p>";

  render('Orders', "<h1>Orders</h1>{$btn}{$tbl}{$btn}");
});

/* New */
$router->get('/orders/new', function () {
  require_admin(); global $pdo;
  $tok = csrf_token();

  $recipes = $pdo->query("SELECT id,name FROM recipes WHERE is_active=1 ORDER BY name")->fetchAll();
  $opt = ""; foreach ($recipes as $r) { $opt .= "<option value='".(int)$r['id']."'>".h($r['name'])."</option>"; }

  $rowTpl = "<td><select name='recipe_id[]' required>{$opt}</select></td>".
            "<td>".ord_size_select('size_code[]')."</td>".
            "<td><input type='number' name='qty_ordered[]' step='1' min='1' required></td>".
            "<td><input type='number' name='unit_price[]' step='0.01' required></td>".
            "<td><input name='lnote[]' placeholder='(optional)'></td>".
            "<td class='nowrap'><button class='link danger' onclick='return rmLine(this)'>Remove</button></td>";
  $rowJs = json_encode($rowTpl, JSON_UNESCAPED_SLASHES);

  $body = "<h1>New Order</h1>
  <form method='post' action='".url_for("/orders/save")."'>
    ".csrf_field($tok)."
    <table class='form-grid'>
      <tr><th>Customer</th><td><input name='customer_name' required></td></tr>
      <tr><th>Due date</th><td><input type='date' name='due_date' value='".h(date('Y-m-d'))."'></td></tr>
      <tr><th>Status</th><td>
        <select name='status'>
          <option value='open' selected>open</option>
          <option value='draft'>draft</option>
          <option value='fulfilled'>fulfilled</option>
          <option value='cancelled'>cancelled</option>
        </select>
      </td></tr>
    </table>

    <fieldset><legend>Lines</legend>
      ".table_open()."
        <tr><th>Recipe</th><th>Size</th><th>Qty</th><th>Unit price (BWP)</th><th>Note</th><th></th></tr>
        <tbody id='lines'><tr>{$rowTpl}</tr></tbody>
      </table>
      <p><button class='link' onclick='return addLine()'>+ Add line</button></p>
    </fieldset>

    <p><button>Save order</button></p>
  </form>
  <script>
  (function(){
    window.addLine = function(){
      var tb = document.getElementById('lines');
      var tr = document.createElement('tr');
      tr.innerHTML = {$rowJs};
      tb.appendChild(tr);
      return false;
    };
    window.rmLine = function(btn){
      var tr = btn.closest('tr'); var tb = document.getElementById('lines');
      if (tb && tr && tb.rows.length>1) tb.removeChild(tr);
      return false;
    };
  })();
  </script>";
  render('New Order', $body);
});

/* Save */
$router->post('/orders/save', function () {
  require_admin(); post_only(); csrf_verify(); global $pdo;

  db_tx(function(PDO $pdo){
    $st = $pdo->prepare("INSERT INTO orders (customer_name, status, due_date, created_at, created_by)
                         VALUES (?,?,?, NOW(), ?)");
    $st->execute([
      trim((string)($_POST['customer_name'] ?? '')),
      $_POST['status'] ?? 'open',
      $_POST['due_date'] ?? date('Y-m-d'),
      (int)($_SESSION['user']['id'] ?? 0),
    ]);
    $oid = (int)$pdo->lastInsertId();

    $rids = $_POST['recipe_id'] ?? [];
    $szs  = $_POST['size_code'] ?? [];
    $qtys = $_POST['qty_ordered'] ?? [];
    $ups  = $_POST['unit_price'] ?? [];
    $nts  = $_POST['lnote'] ?? [];

    $ins = $pdo->prepare("INSERT INTO order_lines
      (order_id, recipe_id, size_code, qty_ordered, unit_price, line_note)
      VALUES (?,?,?,?,?,?)");

    $n = max(count($rids),count($szs),count($qtys),count($ups));
    for ($i=0; $i<$n; $i++) {
      $rid = (int)($rids[$i] ?? 0);
      $sz  = preg_replace('/[^a-z]/','', strtolower((string)($szs[$i] ?? '')));
      $q   = (int)($qtys[$i] ?? 0);
      $up  = (float)($ups[$i] ?? 0);
      $ln  = trim((string)($nts[$i] ?? ''));

      if ($rid>0 && in_array($sz,['quart','pint','single'],true) && $q>0 && $up>0) {
        $ins->execute([$oid,$rid,$sz,$q,$up, $ln!==''?$ln:null]);
      }
    }
    return true;
  });

  header('Location: ' . url_for('/orders'));
  exit;
});

/* View (with open/fulfilled) */
$router->get('/orders/view', function () {
  require_admin(); global $pdo;
  $id = (int)($_GET['id'] ?? 0); if ($id<=0){ http_response_code(400); exit('Bad id'); }

  $o = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $o->execute([$id]); $H = $o->fetch();
  if (!$H) { render('Order','<p class="err">Not found</p>'); return; }

  $L = $pdo->prepare("
    SELECT ol.*,
           COALESCE(s.qty_fulfilled,0) AS qty_fulfilled,
           GREATEST(ol.qty_ordered - COALESCE(s.qty_fulfilled,0),0) AS qty_open,
           r.name AS recipe_name
    FROM order_lines ol
    JOIN recipes r ON r.id=ol.recipe_id
    LEFT JOIN (
      SELECT source_id AS order_line_id, SUM(-qty) AS qty_fulfilled
      FROM finished_goods_txns
      WHERE txn_type='sale' AND source_table='order_lines'
      GROUP BY source_id
    ) s ON s.order_line_id=ol.id
    WHERE ol.order_id=?
    ORDER BY ol.id
  ");
  $L->execute([$id]); $lines = $L->fetchAll();

  $hdr = "<h1>Order #".(int)$id."</h1>
    <p>Customer: ".h((string)$H['customer_name'])." • Due: ".h($H['due_date'])." • Status: ".h((string)$H['status'])."</p>
    <p><a class='btn' href='".url_for("/orders/fulfill?id=".$id)."'>Fulfill</a>
       &nbsp;<a class='btn' href='".url_for("/orders/edit?id=".$id)."'>Edit</a></p>";

  $tbl = table_open()."
    <tr><th>Recipe</th><th>Size</th><th class='right'>Ordered</th>
        <th class='right'>Fulfilled</th><th class='right'>Open</th>
        <th class='right'>Unit price (BWP)</th></tr>";
  foreach ($lines as $r) {
    $tbl .= "<tr>
      <td>".h($r['recipe_name'])."</td>
      <td>".h($r['size_code'])."</td>
      <td class='right'>".(int)$r['qty_ordered']."</td>
      <td class='right'>".(int)$r['qty_fulfilled']."</td>
      <td class='right'>".(int)$r['qty_open']."</td>
      <td class='right'>".number_format((float)$r['unit_price'],2)."</td>
    </tr>";
  }
  $tbl .= "</table>";
  render('View Order', $hdr.$tbl);
});

/* Edit */
$router->get('/orders/edit', function () {
  require_admin(); global $pdo;
  $id = (int)($_GET['id'] ?? 0); if ($id<=0){ http_response_code(400); exit('Bad id'); }

  $o = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $o->execute([$id]); $H = $o->fetch();
  if (!$H) { render('Edit Order','<p class="err">Not found</p>'); return; }

  $tok = csrf_token();

  $recipes = $pdo->query("SELECT id,name FROM recipes WHERE is_active=1 ORDER BY name")->fetchAll();
  $build = function(int $sel) use ($recipes): string {
    $opt=''; foreach ($recipes as $r) { $id=(int)$r['id']; $opt.="<option value='{$id}'".($id===$sel?' selected':'').">".h($r['name'])."</option>"; }
    return $opt;
  };

  $L = $pdo->prepare("SELECT ol.*, r.name AS recipe_name FROM order_lines ol JOIN recipes r ON r.id=ol.recipe_id WHERE order_id=? ORDER BY ol.id");
  $L->execute([$id]); $lines = $L->fetchAll();

  $rowTpl = function(int $rid=0, string $size='', int $qty=0, float $up=0.0, string $note='') use ($build): string {
    return "<td><select name='recipe_id[]' required>".$build($rid)."</select></td>".
           "<td>".ord_size_select('size_code[]',$size)."</td>".
           "<td><input type='number' name='qty_ordered[]' step='1' min='1' required value='".($qty>0?$qty:'')."'></td>".
           "<td><input type='number' name='unit_price[]' step='0.01' required value='".($up>0?number_format($up,2,'.',''):'')."'></td>".
           "<td><input name='lnote[]' value='".h($note)."'></td>".
           "<td class='nowrap'><button class='link danger' onclick='return rmLine(this)'>Remove</button></td>";
  };

  $tbody = "";
  if ($lines) {
    foreach ($lines as $r) {
      $tbody .= "<tr>".$rowTpl((int)$r['recipe_id'], (string)$r['size_code'], (int)$r['qty_ordered'], (float)$r['unit_price'], (string)($r['line_note']??''))."</tr>";
    }
  } else {
    $tbody = "<tr>".$rowTpl()."</tr>";
  }
  $rowJs = json_encode($rowTpl(), JSON_UNESCAPED_SLASHES);

  $body = "<h1>Edit Order #".(int)$id."</h1>
  <form method='post' action='".url_for("/orders/update")."'>
    ".csrf_field($tok)."
    <input type='hidden' name='id' value='".(int)$id."'>
    <table class='form-grid'>
      <tr><th>Customer</th><td><input name='customer_name' value='".h((string)$H['customer_name'])."'></td></tr>
      <tr><th>Due date</th><td><input type='date' name='due_date' value='".h($H['due_date'])."'></td></tr>
      <tr><th>Status</th><td>
        <select name='status'>
          <option ".($H['status']==='open'?'selected':'').">open</option>
          <option ".($H['status']==='draft'?'selected':'').">draft</option>
          <option ".($H['status']==='fulfilled'?'selected':'').">fulfilled</option>
          <option ".($H['status']==='cancelled'?'selected':'').">cancelled</option>
        </select>
      </td></tr>
    </table>

    <fieldset><legend>Lines</legend>
      ".table_open()."
        <tr><th>Recipe</th><th>Size</th><th>Qty</th><th>Unit price (BWP)</th><th>Note</th><th></th></tr>
        <tbody id='lines'>{$tbody}</tbody>
      </table>
      <p><button class='link' onclick='return addLine()'>+ Add line</button></p>
    </fieldset>

    <p><button>Save changes</button></p>
  </form>
  <script>
  (function(){
    window.addLine=function(){
      var tb=document.getElementById('lines'); var tr=document.createElement('tr');
      tr.innerHTML={$rowJs}; tb.appendChild(tr); return false;
    };
    window.rmLine=function(btn){
      var tr=btn.closest('tr'), tb=document.getElementById('lines');
      if (tb && tr && tb.rows.length>1) tb.removeChild(tr);
      return false;
    };
  })();
  </script>";
  render('Edit Order',$body);
});

/* Update */
$router->post('/orders/update', function () {
  require_admin(); post_only(); csrf_verify(); global $pdo;

  db_tx(function(PDO $pdo){
    $id = (int)($_POST['id'] ?? 0); if ($id<=0) throw new RuntimeException('Bad id');

    $pdo->prepare("UPDATE orders SET customer_name=?, status=?, due_date=? WHERE id=?")
        ->execute([trim((string)$_POST['customer_name']), $_POST['status'] ?? 'open', $_POST['due_date'] ?? date('Y-m-d'), $id]);

    // Replace lines atomically
    $pdo->prepare("DELETE FROM order_lines WHERE order_id=?")->execute([$id]);

    $rids = $_POST['recipe_id'] ?? [];
    $szs  = $_POST['size_code'] ?? [];
    $qtys = $_POST['qty_ordered'] ?? [];
    $ups  = $_POST['unit_price'] ?? [];
    $nts  = $_POST['lnote'] ?? [];

    $ins = $pdo->prepare("INSERT INTO order_lines
      (order_id, recipe_id, size_code, qty_ordered, unit_price, line_note)
      VALUES (?,?,?,?,?,?)");

    $n = max(count($rids),count($szs),count($qtys),count($ups));
    for ($i=0; $i<$n; $i++) {
      $rid = (int)($rids[$i] ?? 0);
      $sz  = preg_replace('/[^a-z]/','', strtolower((string)($szs[$i] ?? '')));
      $q   = (int)($qtys[$i] ?? 0);
      $up  = (float)($ups[$i] ?? 0);
      $ln  = trim((string)($nts[$i] ?? ''));

      if ($rid>0 && in_array($sz,['quart','pint','single'],true) && $q>0 && $up>0) {
        $ins->execute([$id,$rid,$sz,$q,$up, $ln!==''?$ln:null]);
      }
    }
    return true;
  });

  header('Location: ' . url_for('/orders/view?id='.(int)$_POST['id']));
  exit;
});

/* Fulfill: GET shows open qty + allows fulfill-now */
$router->get('/orders/fulfill', function () {
  require_admin(); global $pdo;
  $id = (int)($_GET['id'] ?? 0); if ($id<=0){ http_response_code(400); exit('Bad id'); }

  $o = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $o->execute([$id]); $H = $o->fetch();
  if (!$H) { render('Fulfill','<p class="err">Not found</p>'); return; }

  // Pull open & available
  $L = $pdo->prepare("
    SELECT ol.id AS line_id, ol.recipe_id, r.name AS recipe_name, ol.size_code,
           ol.qty_ordered, ol.unit_price,
           COALESCE(s.qty_fulfilled,0) AS qty_fulfilled,
           GREATEST(ol.qty_ordered - COALESCE(s.qty_fulfilled,0),0) AS qty_open,
           COALESCE(inv.on_hand,0) AS on_hand
    FROM order_lines ol
    JOIN recipes r ON r.id=ol.recipe_id
    LEFT JOIN (
      SELECT source_id AS order_line_id, SUM(-qty) AS qty_fulfilled
      FROM finished_goods_txns
      WHERE txn_type='sale' AND source_table='order_lines'
      GROUP BY source_id
    ) s ON s.order_line_id=ol.id
    LEFT JOIN (
      SELECT recipe_id, size_code, SUM(qty) AS on_hand
      FROM finished_goods_txns
      GROUP BY recipe_id, size_code
    ) inv ON inv.recipe_id=ol.recipe_id AND inv.size_code=ol.size_code
    WHERE ol.order_id=?
    ORDER BY ol.id
  ");
  $L->execute([$id]); $lines = $L->fetchAll();

  $tok = csrf_token();

  $tbl = table_open()."
    <tr><th>Recipe</th><th>Size</th><th class='right'>Open</th><th class='right'>On hand</th>
        <th class='right'>Unit price</th><th class='right'>Fulfill now</th></tr>";
  foreach ($lines as $r) {
    $open = (int)$r['qty_open'];
    $avail= (int)$r['on_hand'];
    $tbl .= "<tr>
      <td>".h($r['recipe_name'])."</td>
      <td>".h($r['size_code'])."</td>
      <td class='right'>{$open}</td>
      <td class='right'>".$avail."</td>
      <td class='right'>".number_format((float)$r['unit_price'],2)."</td>
      <td class='right'>
        <input type='hidden' name='line_id[]' value='".(int)$r['line_id']."'>
        <input type='number' name='fulfill_qty[]' step='1' min='0' max='{$open}' ".($open>0?'':'disabled').">
      </td>
    </tr>";
  }
  $tbl .= "</table>";

  $form = "<h1>Fulfill Order #".(int)$id."</h1>
  <form method='post' action='".url_for('/orders/fulfill_post')."'>
    ".csrf_field($tok)."
    <input type='hidden' name='id' value='".(int)$id."'>
    {$tbl}
    <p><label>Date <input type='date' name='txn_date' value='".h(date('Y-m-d'))."'></label></p>
    <p><button>Record fulfillment</button></p>
  </form>
  <p class='small muted'>Note: fulfillment creates <em>sale</em> transactions with unit price copied now for revenue immutability.</p>";

  render('Fulfill Order', $form);
});

/* Fulfill: POST creates sale txns (denormalized price) */
$router->post('/orders/fulfill_post', function () {
  require_admin(); post_only(); csrf_verify(); global $pdo;

  $id = (int)($_POST['id'] ?? 0); if ($id<=0){ http_response_code(400); exit('Bad id'); }
  $line_ids = $_POST['line_id'] ?? [];
  $qtys     = $_POST['fulfill_qty'] ?? [];
  $day      = $_POST['txn_date'] ?? date('Y-m-d');

  db_tx(function(PDO $pdo) use ($id,$line_ids,$qtys,$day) {
    $qLine = $pdo->prepare("SELECT ol.*, r.name AS recipe_name FROM order_lines ol JOIN recipes r ON r.id=ol.recipe_id WHERE ol.id=? AND ol.order_id=?");

    $insT = $pdo->prepare("
      INSERT INTO finished_goods_txns
        (recipe_id, size_code, txn_type, qty, txn_ts, txn_date, unit_price_bwp,
         source_table, source_id, note, created_by)
      VALUES (?, ?, 'sale', ?, NOW(), ?, ?, 'order_lines', ?, ?, ?)
    ");

    $uid = (int)($_SESSION['user']['id'] ?? 0);

    for ($i=0; $i<count($line_ids); $i++) {
      $lid = (int)$line_ids[$i];
      $fq  = (int)($qtys[$i] ?? 0);
      if ($lid<=0 || $fq<=0) continue;

      $qLine->execute([$lid,$id]); $L = $qLine->fetch();
      if (!$L) continue;

      // Negative qty for sale; denormalize price into txn
      $insT->execute([
        (int)$L['recipe_id'],
        (string)$L['size_code'],
        -$fq,
        $day,
        (float)$L['unit_price'],
        $lid,
        "Order #$id line #$lid",
        $uid
      ]);
    }
    return true;
  });

  header('Location: ' . url_for('/orders/view?id='.$id));
  exit;
});
