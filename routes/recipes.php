<?php
declare(strict_types=1);

/* ---------- Recipes list ---------- */
$router->get('/recipes', function () {
  require_login();
  global $pdo;

  // Pull recipes with a count; we’ll render version links per row
  $rs = $pdo->query("
    SELECT r.id AS rid, r.name, r.style, COUNT(rv.id) AS versions
    FROM recipes r
    LEFT JOIN recipe_versions rv ON rv.recipe_id = r.id
    GROUP BY r.id, r.name, r.style
    ORDER BY r.name
  ")->fetchAll();

  // Preload all versions so we can render links without N+1 queries
  $allv = $pdo->query("
    SELECT id, recipe_id, version_no, version_label
    FROM recipe_versions
    ORDER BY recipe_id, version_no DESC
  ")->fetchAll();
  $byRecipe = [];
  foreach ($allv as $v) { $byRecipe[(int)$v['recipe_id']][] = $v; }

  $list = "<div class='table-scroll'>"
        . table_open()
        . "<tr><th>Name</th><th class='right'>Versions</th><th class='actions'>Actions</th></tr>";
  foreach ($rs as $r) {
    $rid = (int)$r['rid'];
    $links = '—';
    if (!empty($byRecipe[$rid])) {
      $parts = [];
      foreach ($byRecipe[$rid] as $v) {
        $txt = "v".(int)$v['version_no'];
        if (($v['version_label'] ?? '') !== '') { $txt .= " — ".h($v['version_label']); }
        $parts[] = "<a href='".url_for("/recipes/view?rv_id=".(int)$v['id'])."'>".$txt."</a>";
      }
      $links = implode(' &nbsp; ', $parts);
    }
    $newv = role_is('admin')
      ? "<a class='icon-btn new' href='".url_for("/recipes/newversion?recipe_id=".$rid)."' title='New version'>
           <svg class='icon'><use href='#i-new'></use></svg><span class='sr-only'>New version</span>
         </a>"
      : "";
    $styleCap = ucfirst((string)$r['style']); $nameWithStyle = trim((string)$r['name'].' '.$styleCap);
    $list .= "<tr>
      <td>".h($nameWithStyle)."</td>
      <td>{$links}</td>
      <td class='actions'><span class='icon-row'>{$newv}</span></td>
    </tr>";
  }
  $list .= "</table></div>";

  // Create Recipe + Version (now includes package-weight fields)
  $form = "";
  if (role_is('admin')) {
    $tok = csrf_token();
    $form = "
      <h2>Create Recipe + Version</h2>
      <form method='post' action='".url_for("/recipes/create")."' class='form-grid form-3' id='recipeCreate'>
        ".csrf_field($tok)."
    
        <label>Recipe name
          <input name='name' required>
        </label>
    
        <label>Style
          <select name='style'>
            <option value='gelato'>gelato</option>
            <option value='sorbet'>sorbet</option>
          </select>
        </label>
    
        <label>Default yield (g)
          <input type='number' step='0.001' name='default_yield_g' value='1100'>
        </label>

        <label>Version label (optional)
          <input name='version_label' maxlength='100' placeholder='e.g., stick'>
        </label>
    
        <label>PAC
          <input type='number' step='0.001' name='pac' placeholder='e.g., 240.000'>
        </label>
    
        <label>POD
          <input type='number' step='0.001' name='pod' placeholder='e.g., 32.000'>
        </label>
    
        <label>Alt resolution
          <select name='alt_resolution'>
            <option value='primary' selected>primary</option>
            <option value='heaviest'>heaviest</option>
          </select>
        </label>
    
        <label>Quart est (g)
          <input type='number' step='0.01' name='quart_est_g' placeholder='e.g., 950.00'>
        </label>
    
        <label>Pint est (g)
          <input type='number' step='0.01' name='pint_est_g' placeholder='e.g., 475.00'>
        </label>
    
        <label>Single est (g)
          <input type='number' step='0.01' name='single_est_g' placeholder='e.g., 115.00'>
        </label>
    
        <div class='form-actions'>
          <button>Create</button>
        </div>
      </form>
    ";
  }

  render('Recipes', "<h1>Recipes</h1>".$list.$form);
});

$router->post('/recipes/create', function () {
  require_admin();
  post_only();
  global $pdo;

  // Transaction: insert recipe, then version
  $pdo->beginTransaction();
  try {
    $st = $pdo->prepare("INSERT INTO recipes (name, style, is_active) VALUES (?,?,1)");
    $st->execute([trim($_POST['name'] ?? ''), $_POST['style'] ?? 'gelato']);
    $rid = (int)$pdo->lastInsertId();

    $st = $pdo->prepare("
      INSERT INTO recipe_versions
        (recipe_id, version_no, version_label, default_yield_g, pac, pod,
         quart_est_g, pint_est_g, single_est_g,
         alt_resolution, created_by)
      VALUES (?,?,?,?,?,?,?,?,?,?,?)
    ");
    $st->execute([
      $rid,
      1,
      (($_POST['version_label'] ?? '') !== '' ? trim((string)$_POST['version_label']) : null),
      (float)($_POST['default_yield_g'] ?? 1100),
      $_POST['pac']  !== '' ? (float)$_POST['pac']  : null,
      $_POST['pod']  !== '' ? (float)$_POST['pod']  : null,
      $_POST['quart_est_g']  !== '' ? (float)$_POST['quart_est_g']  : null,
      $_POST['pint_est_g']   !== '' ? (float)$_POST['pint_est_g']   : null,
      $_POST['single_est_g'] !== '' ? (float)$_POST['single_est_g'] : null,
      $_POST['alt_resolution'] ?? 'primary',
      (int)($_SESSION['user']['id'] ?? 0),
    ]);
    $rvid = (int)$pdo->lastInsertId();
    $pdo->commit();

    header('Location: ' . url_for('/recipes/items?rv_id='.$rvid));
  } catch (Throwable $e) { $pdo->rollBack(); render('Recipes', "<p class='err'>".h($e->getMessage())."</p>"); }
});

/* ---------- New version ---------- */
$router->get('/recipes/newversion', function () {
  require_admin();
  global $pdo;
  $recipe_id = (int)($_GET['recipe_id'] ?? 0);
  if ($recipe_id<=0) { http_response_code(400); exit('Bad recipe id'); }

  $v = $pdo->prepare("SELECT COALESCE(MAX(version_no),0)+1 AS nextv FROM recipe_versions WHERE recipe_id=?");
  $v->execute([$recipe_id]); $nextv = (int)$v->fetch()['nextv'];
  $tok = csrf_token();

  $body = "<h1>New Version</h1>

  <form method='post' action='".url_for("/recipes/newversion/save")."'>
    ".csrf_field($tok)."
    <input type='hidden' name='recipe_id' value='".(int)$recipe_id."'>
    <label>Version # <input name='version_no' type='number' value='".(int)$nextv."'></label>
    <label>Default yield (g) <input name='yield' type='number' step='0.001' value='1100'></label>
    <label>Version label (optional)
      <input name='version_label' maxlength='100' placeholder='e.g., ground'>
    </label>
    <label>PAC <input name='pac' type='number' step='0.001'></label>
    <label>POD <input name='pod' type='number' step='0.001'></label>
    <label>Alt resolution <select name='alt'><option value='primary'>primary</option><option value='heaviest'>heaviest</option></select></label>
    <fieldset><legend>Package weight estimates</legend>
      <label>Quart (g) <input name='quart_est_g' type='number' step='0.01'></label>
      <label>Pint (g)  <input name='pint_est_g' type='number' step='0.01'></label>
      <label>Single (g)<input name='single_est_g' type='number' step='0.01'></label>
    </fieldset>
    <button>Create version</button>
  </form>";
  render('New Version', $body);
});

$router->post('/recipes/newversion/save', function () {
  require_admin();
  post_only(); global $pdo;

  $st = $pdo->prepare("
    INSERT INTO recipe_versions
      (recipe_id, version_no, version_label, default_yield_g, pac, pod,
       quart_est_g, pint_est_g, single_est_g,
       alt_resolution, created_by)
    VALUES (?,?,?,?,?,?,?,?,?,?,?)
  ");
  $st->execute([
    (int)$_POST['recipe_id'],
    (int)$_POST['version_no'],
    (($_POST['version_label'] ?? '') !== '' ? trim((string)$_POST['version_label']) : null),
    (float)$_POST['yield'],
    $_POST['pac']  !== '' ? (float)$_POST['pac']  : null,
    $_POST['pod']  !== '' ? (float)$_POST['pod']  : null,
    $_POST['quart_est_g']  !== '' ? (float)$_POST['quart_est_g']  : null,
    $_POST['pint_est_g']   !== '' ? (float)$_POST['pint_est_g']   : null,
    $_POST['single_est_g'] !== '' ? (float)$_POST['single_est_g'] : null,
    $_POST['alt'] ?? 'primary',
    (int)($_SESSION['user']['id'] ?? 0),
  ]);
  $rvid = (int)$pdo->lastInsertId();
  header("Location: " . url_for("/recipes/items?rv_id=".$rvid));
});

/* ---------- Inline editor for package weights ---------- */
$router->post('/recipes/version/weights', function () {
  require_admin();
  post_only(); global $pdo;

  $rv_id = (int)($_POST['rv_id'] ?? 0);
  if ($rv_id<=0) { http_response_code(400); exit('Bad id'); }
  $pdo->prepare("
    UPDATE recipe_versions
    SET quart_est_g = ?, pint_est_g = ?, single_est_g = ?
    WHERE id = ?
  ")->execute([
    $_POST['quart_est_g']  !== '' ? (float)$_POST['quart_est_g']  : null,
    $_POST['pint_est_g']   !== '' ? (float)$_POST['pint_est_g']   : null,
    $_POST['single_est_g'] !== '' ? (float)$_POST['single_est_g'] : null,
    $rv_id
  ]);

  header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id));
});

/* ---------- Rename version label ---------- */
$router->post('/recipes/version/rename', function () {
  require_admin();
  post_only(); global $pdo;

  $rv_id = (int)($_POST['rv_id'] ?? 0);
  if ($rv_id <= 0) { http_response_code(400); exit('Bad version id'); }

  $label = trim((string)($_POST['version_label'] ?? ''));
  if ($label === '') { $label = null; }
  if ($label !== null && mb_strlen($label) > 100) {
    $label = mb_substr($label, 0, 100);
  }

  $st = $pdo->prepare("UPDATE recipe_versions SET version_label=? WHERE id=?");
  $st->execute([$label, $rv_id]);

  header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id));
});

$router->get('/recipes/view', function () {
  require_login();
  global $pdo;

  $rv_id = (int)($_GET['rv_id'] ?? 0);
  if ($rv_id<=0) { http_response_code(400); exit('Bad recipe version id'); }

  // Version + recipe header
  $st = $pdo->prepare("
    SELECT
      rv.id, rv.version_no, rv.version_label,
      rv.default_yield_g, rv.alt_resolution,
      rv.quart_est_g, rv.pint_est_g, rv.single_est_g,
      r.name AS recipe_name, r.style AS recipe_style
    FROM recipe_versions rv
    JOIN recipes r ON r.id = rv.recipe_id
    WHERE rv.id = ?
  ");

  $st->execute([$rv_id]); $v = $st->fetch();
  if (!$v) { http_response_code(404); render('Recipe','<p class="err">Not found</p>'); return; }

  // Ingredients (+ current WAC snapshot for costing)
  $it = $pdo->prepare("
    SELECT
      ri.choice_group  AS cg,
      ri.qty,
      ri.unit_kind,
      ri.is_primary,
      ri.step_notes,
      i.name           AS ingredient_name,
      COALESCE(w.wac_bwp,0) AS wac
    FROM recipe_items ri
    JOIN ingredients i     ON i.id = ri.ingredient_id
    LEFT JOIN v_current_wac w ON w.ingredient_id = i.id
    WHERE ri.recipe_version_id = ?
    ORDER BY (ri.choice_group=0) DESC, ri.choice_group, ri.sort_order, i.name
  ");
  $it->execute([$rv_id]); $rows = $it->fetchAll();

  // Steps
  $steps = $pdo->prepare("
    SELECT step_no, instruction
    FROM recipe_steps
    WHERE recipe_version_id=?
    ORDER BY step_no
  ");
  $steps->execute([$rv_id]); $S = $steps->fetchAll();

  // Cost total
  $total_cost = 0.0;
  foreach ($rows as $r) { $total_cost += (float)$r['qty'] * (float)$r['wac']; }

  // Header
      $styleCap = ucfirst((string)($v['recipe_style'] ?? ''));
      $titleName = trim(((string)$v['recipe_name']).' '.$styleCap);
      $hdr = "<div class='row' style='align-items:center;justify-content:space-between'>
        <div>
          <h1 style='margin:0'>".h($titleName)." — v".(int)$v['version_no'];
      if ((string)$v['version_label'] !== '') $hdr .= " — ".h($v['version_label']);
      $hdr .= "</h1>
      <p class='small' style='margin:.25rem 0 0'>
        Default yield: ".number_format((float)$v['default_yield_g'],3)." g
        • Alt: ".h($v['alt_resolution'])."
        • Est. weights (g): quart ".h((string)$v['quart_est_g']).", pint ".h((string)$v['pint_est_g']).", single ".h((string)$v['single_est_g'])."
      </p>
      <p class='small' style='margin:.25rem 0 0'><strong>Estimated total cost:</strong> ".number_format($total_cost,2)." BWP</p>
    </div>
    <div>
      <a class='icon-btn edit' href='".url_for("/recipes/items?rv_id=".$rv_id)."' title='Edit'>
        <svg class='icon'><use href='#i-edit'></use></svg><span class='sr-only'>Edit</span>
      </a>
    </div>
  </div>";

  // Ingredients table (includes per-line extended cost and the per-ingredient step note)
  $tbl = "<h2>Ingredients</h2>"
    . table_open()
    . "<tr>
      <th>Group</th><th class='left'>Ingredient</th><th class='right'>Qty (g)</th>
      <th>Primary</th><th class='right'>Cost (BWP)</th><th class='left'>Step notes</th>
    </tr>";
  foreach ($rows as $r) {
    $ext = (float)$r['qty'] * (float)$r['wac'];
    $tbl .= "<tr>
      <td class='center'>".(int)$r['cg']."</td>
      <td class='left'>".h($r['ingredient_name'])."</td>
      <td class='right'>".number_format((float)$r['qty'],3)." g</td>
      <td class='center'>".((int)$r['is_primary']?'✔':'')."</td>
      <td class='right'>".number_format($ext,4)."</td>
      <td class='left'>".h((string)$r['step_notes'])."</td>
    </tr>";
  }
  $tbl .= "<tr><td colspan='4' class='right'><strong>Total</strong></td>
              <td class='right'><strong>".number_format($total_cost,2)."</strong></td>
              <td></td></tr></table>";

  // Steps block (view page keeps simple list)
  $steps_html = "<h2>Steps</h2>";
  if ($S) {
    $steps_html .= "<ol>";
    foreach ($S as $s) { $steps_html .= "<li>".h($s['instruction'])."</li>"; }
    $steps_html .= "</ol>";
  } else {
    $steps_html .= "<p class='muted'>No steps added yet.</p>";
  }

  render('Recipe View', $hdr.$tbl.$steps_html);
});


/* ---------- Items page ---------- */
$router->get('/recipes/items', function() {
  require_login();
  global $pdo;

  $rv_id = (int)($_GET['rv_id'] ?? 0);
  if ($rv_id<=0) { http_response_code(400); exit('Bad recipe version id'); }

  $rv = $pdo->prepare("SELECT rv.*, r.name AS recipe_name, r.style AS recipe_style FROM recipe_versions rv JOIN recipes r ON r.id=rv.recipe_id WHERE rv.id=?");
  $rv->execute([$rv_id]); $version = $rv->fetch();
  if (!$version) { http_response_code(404); exit('No such version'); }

  $items = $pdo->prepare("SELECT ri.*, i.name, COALESCE(w.wac_bwp,0) AS wac
                          FROM recipe_items ri
                          JOIN ingredients i ON i.id=ri.ingredient_id
                          LEFT JOIN v_current_wac w ON w.ingredient_id=i.id
                          WHERE ri.recipe_version_id=?
                          ORDER BY ri.choice_group, ri.sort_order, i.name");
  $items->execute([$rv_id]); $rows = $items->fetchAll();

    $tbl = table_open() . "<tr>
      <th>Group</th><th>Ingredient</th><th>Qty (g)</th>
      <th>Primary</th><th>Cost (BWP)</th><th>Step notes</th><th class='actions'>Actions</th>
    </tr>";
    
  $total_cost = 0.0;
  foreach ($rows as $r) {
    $tok  = csrf_token();
    $qty  = (float)$r['qty'];
    $per  = (float)$r['wac'];
    $cost = $qty * $per;
    if ((int)$r['choice_group'] === 0 || (int)$r['is_primary'] === 1) {
      $total_cost += $cost;
    }

    // move up/down inline form (per choice_group)
    $mvForm = "
      <form method='post' action='".url_for("/recipes/items/move")."'
            style='display:inline'>
        ".csrf_field($tok)."
        <input type='hidden' name='id' value='".(int)$r['id']."'>
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <button class='icon-btn' name='dir' value='up' title='Move up'>
          <svg class='icon'><use href='#i-up'></use></svg><span class='sr-only'>Up</span>
        </button>
        <button class='icon-btn' name='dir' value='down' title='Move down'>
          <svg class='icon'><use href='#i-down'></use></svg><span class='sr-only'>Down</span>
        </button>
      </form>";

    $editLink = "
      <a class='icon-btn edit' href='".url_for("/recipes/items/edit?id=".(int)$r['id'])."' title='Edit'>
        <svg class='icon'><use href='#i-edit'></use></svg><span class='sr-only'>Edit</span>
      </a>";
    
    $delForm = "
      <form method='post' action='".url_for("/recipes/items/delete")."'
            style='display:inline'
            onsubmit='return confirm(\"Remove this item?\")'>
        ".csrf_field($tok)."
        <input type='hidden' name='id' value='".(int)$r['id']."'>
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <button class='icon-btn danger' title='Remove'>
          <svg class='icon'><use href='#i-delete'></use></svg><span class='sr-only'>Remove</span>
        </button>
      </form>";
    
    $actionsHtml = "<span class='icon-row'>{$mvForm}{$editLink}{$delForm}</span>";

    $tbl .= "<tr>
      <td>".(int)$r['choice_group']."</td>
      <td>".h($r['name'])."</td>
      <td>".number_format($qty,3)." g</td>
      <td>".((int)$r['is_primary'] ? '✔' : '')."</td>
      <td class='right' title='@ ".number_format($per,4)." per ".h($r['unit_kind'])."'>".number_format($cost,2)."</td>
      <td>".h((string)$r['step_notes'])."</td>
      <td class='actions'>{$actionsHtml}</td>
    </tr>";
  }
  $tbl .= "</table>";

  $batch_btn = "<a class='btn' href='".url_for("/batches/new?rv_id=".(int)$rv_id)."'>Start batch</a>";

  $base_btn = '';
  if (role_is('admin')) {
    $tokBase = csrf_token();
    $base_btn = "
      <form method='post' action='".url_for("/recipes/add-base")."'
            style='display:inline-block;margin-right:.5rem'
            onsubmit='return confirm(\"Add gelato base to this version? Missing items will be inserted and existing ones updated to grams.\")'>
        ".csrf_field($tokBase)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <button class='btn'>Add gelato base</button>
      </form>";
  }

  // Make all choice_group 0 (or NULL) primary
  $primary_btn = '';
  if (role_is('admin')) {
    $tokPrim = csrf_token();
    $primary_btn = "
      <form method='post' action='".url_for("/recipes/items/make-primary")."'
            style='display:inline-block;margin-right:.5rem'
            onsubmit='return confirm(\"Mark all base-group (choice group 0) ingredients as primary?\")'>
        ".csrf_field($tokPrim)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <button class='btn'>Make base group primary</button>
      </form>";
  }

  $tokPkg  = csrf_token();
  $pkgForm = "";
  if (role_is('admin')) {
    $pkgForm = "
      <form method='post' action='".url_for("/recipes/version/weights")."' class='row' style='gap:.75rem;align-items:end;margin-top:.35rem'>
        ".csrf_field($tokPkg)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <div class='col'><label>Quart est (g)
          <input name='quart_est_g' type='number' step='0.01' value='".h((string)$version['quart_est_g'])."'></label></div>
        <div class='col'><label>Pint est (g)
          <input name='pint_est_g' type='number' step='0.01' value='".h((string)$version['pint_est_g'])."'></label></div>
        <div class='col'><label>Single est (g)
          <input name='single_est_g' type='number' step='0.01' value='".h((string)$version['single_est_g'])."'></label></div>
        <div class='col'><button>Save</button></div>
      </form>";
  }

  // Inline rename label form
  $tokRename = csrf_token();
  $renameForm = "";
  if (role_is('admin')) {
    $renameForm = "
      <form method='post' action='".url_for("/recipes/version/rename")."'
            class='row' style='gap:.75rem;align-items:end;margin-top:.5rem'>
        ".csrf_field($tokRename)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <div class='col' style='flex:2'>
          <label>Version label
            <input name='version_label' maxlength='100'
                   value='".h((string)$version['version_label'])."'
                   placeholder='e.g., stick / ground'>
          </label>
        </div>
        <div class='col'><button>Save label</button></div>
      </form>";
  }

      $styleCap = ucfirst((string)($version['recipe_style'] ?? ''));
      $titleName = trim(((string)$version['recipe_name']).' '.$styleCap);
      $hdr = "<div class='row' style='align-items:center;justify-content:space-between'>
        <div>
          <h1 style='margin:0'>".h($titleName)." — v".(int)$version['version_no'];
      if ((string)$version['version_label'] !== '') $hdr .= " — ".h($version['version_label']);
      $hdr .= "</h1>
              <p class='small' style='margin-top:.25rem'>
                Default yield: ".number_format((float)$version['default_yield_g'],3)." g
                • Alt: ".h($version['alt_resolution'])."
              </p>
              <p class='small' style='margin:.25rem 0 0'>
                Package estimates (g):
                quart ".h((string)$version['quart_est_g'])." •
                pint ".h((string)$version['pint_est_g'])." •
                single ".h((string)$version['single_est_g'])."
              </p>
              ".($pkgForm.$renameForm)."
            </div>
            <div>{$primary_btn}{$base_btn}{$batch_btn}</div>
          </div>";

// ---------- Add ingredient (table-ized; grams-only; default primary=yes) ----------
$ing = $pdo->query("SELECT id,name,unit_kind FROM ingredients WHERE is_active=1 ORDER BY name")->fetchAll();
$opt = "";
foreach ($ing as $i) {
  $opt .= "<option value='".(int)$i['id']."'>".h($i['name'])." (".h($i['unit_kind']).")</option>";
}
$tok = csrf_token();

$form = "<h3>Add ingredient to version</h3>
  <form method='post' action='".url_for("/recipes/items/add")."'>
    ".csrf_field($tok)."
    <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
    ".table_open()."
      <tr>
        <th>Group</th>
        <th class='left'>Ingredient</th>
        <th class='right'>Qty (g)</th>
        <th>Primary</th>
        <th class='left'>Step notes</th>
        <th>Action</th>
      </tr>
      <tr>
        <td class='center' style='width:6rem'>
          <input name='choice_group' type='number' value='0' style='width:5rem'>
        </td>
        <td class='left'>
          <select name='ingredient_id' required style='min-width:16rem'>{$opt}</select>
        </td>
        <td class='right' style='white-space:nowrap'>
          <input name='qty' type='number' step='0.001' required style='width:8rem'>
        </td>
        <td class='center' style='width:7rem'>
          <select name='is_primary'>
            <option value='1' selected>Yes</option>
            <option value='0'>No</option>
          </select>
        </td>
        <td class='left'>
          <input name='step_notes' placeholder='optional' style='width:100%'>
        </td>
        <td class='center' style='width:8rem'>
          <button>Add item</button>
        </td>
      </tr>
    </table>
  </form>";

  // ---------- Clone ingredients from another version ----------
  $rv_opts_ing = $pdo->query("
    SELECT rv.id AS rv_id, r.name, r.style, rv.version_no, rv.version_label
    FROM recipe_versions rv
    JOIN recipes r ON r.id = rv.recipe_id
    WHERE rv.id <> ".(int)$rv_id."
    ORDER BY r.name, r.style, rv.version_no DESC
    LIMIT 200
  ")->fetchAll();
  $clone_ing_form = "";
  if ($rv_opts_ing) {
    $o = "";
    foreach ($rv_opts_ing as $vrow) {
      $label    = ($vrow['version_label'] ?? '') !== '' ? ' — '.h($vrow['version_label']) : '';
      $styleCap = ucfirst((string)$vrow['style']);
      $nameWithStyle = trim((string)$vrow['name'].' '.$styleCap);
      $o .= "<option value='".(int)$vrow['rv_id']."'>".h($nameWithStyle)." v".(int)$vrow['version_no'].$label."</option>";
    }
    $tok_clone_ing = csrf_token();
    $clone_ing_form = "<h4>Clone ingredients from another version</h4>
      <form method='post' action='".url_for("/recipes/items/clone-ingredients")."'
            class='row' onsubmit='return confirm(\"Append all ingredients from the selected version?\")'>
        ".csrf_field($tok_clone_ing)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <div class='col' style='flex:2'><label>Source version <select name='from_rv_id'>{$o}</select></label></div>
        <button>Clone ingredients</button>
      </form>";
  }

  // ---------- Steps (table view with no header row) ----------
  $steps = $pdo->prepare("SELECT * FROM recipe_steps WHERE recipe_version_id=? ORDER BY step_no");
  $steps->execute([$rv_id]);
  $tokSteps = csrf_token();

  $steps_html = "<h3>Steps</h3>";
  $rowsSteps = $steps->fetchAll();
  if ($rowsSteps) {
    $steps_html .= table_open();
    foreach ($rowsSteps as $s) {
      $moveForm = "
        <form method='post' action='".url_for("/recipes/steps/move")."'
              style='display:inline'>
          ".csrf_field($tokSteps)."
          <input type='hidden' name='id' value='".(int)$s['id']."'>
          <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
          <button class='icon-btn' name='dir' value='up' title='Move up'>
            <svg class='icon'><use href='#i-up'></use></svg><span class='sr-only'>Up</span>
          </button>
          <button class='icon-btn' name='dir' value='down' title='Move down'>
            <svg class='icon'><use href='#i-down'></use></svg><span class='sr-only'>Down</span>
          </button>
        </form>";
    
      $actions = "
        <a class='icon-btn edit' href='".url_for("/recipes/steps/edit?id=".(int)$s['id'])."' title='Edit'>
          <svg class='icon'><use href='#i-edit'></use></svg><span class='sr-only'>Edit</span>
        </a>
        <form method='post' action='".url_for("/recipes/steps/delete")."'
              style='display:inline'
              onsubmit='return confirm(\"Delete this step?\")'>
          ".csrf_field($tokSteps)."
          <input type='hidden' name='id' value='".(int)$s['id']."'>
          <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
          <button class='icon-btn danger' title='Delete'>
            <svg class='icon'><use href='#i-delete'></use></svg><span class='sr-only'>Delete</span>
          </button>
        </form>";

      $stepActionsHtml = "<span class='icon-row'>{$moveForm}{$actions}</span>";

      $steps_html .= "<tr>
        <td class='center' style='width:5rem'>".(int)$s['step_no']."</td>
        <td class='left'>".h($s['instruction'])."</td>
        <td class='center actions'>{$stepActionsHtml}</td>
      </tr>";
    }
    $steps_html .= "</table>";
  } else {
    $steps_html .= "<p class='muted'>No steps yet.</p>";
  }

  // ---------- Add step ----------
  $ns = $pdo->prepare("SELECT COALESCE(MAX(step_no),0)+1 FROM recipe_steps WHERE recipe_version_id=?");
  $ns->execute([$rv_id]);
  $next_no = (int)$ns->fetchColumn();

  $tok_step = csrf_token();
  $steps_form = "<h4>Add step</h4>
    <form method='post' action='".url_for("/recipes/steps/add")."'>
      ".csrf_field($tok_step)."
      <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
      ".table_open()."
      <tr>
        <td class='center' style='width:5rem'><input name='step_no' type='number' min='1' value='".(int)$next_no."' style='width:4.5rem'></td>
        <td style='width:100%'><textarea name='instruction' rows='3' required placeholder='e.g., Heat milk to 45°C; dissolve sugars; chill…' style='width:100%'></textarea></td>
        <td class='center' style='white-space:nowrap;width:12rem'>
          <label><input type='checkbox' name='save_to_library' value='1'> Save to library</label>
          <button style='margin-left:.5rem'>Add step</button>
        </td>
      </tr>
      </table>
    </form>";

  // ---------- Insert from library ----------
  $lib = $pdo->query("SELECT id,instruction FROM step_library ORDER BY usage_count DESC, id DESC LIMIT 200")->fetchAll();
  if ($lib) {
    $opts = "";
    foreach ($lib as $L) {
      $short = mb_strimwidth($L['instruction'], 0, 80, '…', 'UTF-8');
      $opts .= "<option value='".(int)$L['id']."'>".h($short)."</option>";
    }
    $tok_lib = csrf_token();
    $steps_form .= "<h4>Insert from library</h4>
      <form method='post' action='".url_for("/recipes/steps/add-from-library")."'>
        ".csrf_field($tok_lib)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        ".table_open()."
        <tr>
          <td class='center' style='width:5rem'><input name='step_no' type='number' min='1' value='".(int)$next_no."' style='width:4.5rem'></td>
          <td style='width:100%'><select name='library_id' style='width:100%'>$opts</select></td>
          <td class='center' style='white-space:nowrap;width:12rem'><button>Add</button></td>
        </tr>
        </table>
      </form>";
  }

  // ---------- Clone steps from another version (RESTORED) ----------
  $rv_opts = $pdo->query("
    SELECT rv.id AS rv_id, r.name, r.style, rv.version_no, rv.version_label
    FROM recipe_versions rv
    JOIN recipes r ON r.id = rv.recipe_id
    WHERE rv.id <> ".(int)$rv_id."
    ORDER BY r.name, r.style, rv.version_no DESC
    LIMIT 200
  ")->fetchAll();

  if ($rv_opts) {
    $o = "";
    foreach ($rv_opts as $vrow) {
      $label    = ($vrow['version_label'] ?? '') !== '' ? ' — '.h($vrow['version_label']) : '';
      $styleCap = ucfirst((string)$vrow['style']);
      $nameWithStyle = trim((string)$vrow['name'].' '.$styleCap);
      $o .= "<option value='".(int)$vrow['rv_id']."'>".h($nameWithStyle)." v".(int)$vrow['version_no'].$label."</option>";
    }
    $tok_clone = csrf_token();
    $steps_form .= "<h4>Clone steps from another version</h4>
      <form method='post' action='".url_for("/recipes/steps/clone")."' class='row' onsubmit='return confirm(\"Append all steps from the selected version?\")'>
        ".csrf_field($tok_clone)."
        <input type='hidden' name='rv_id' value='".(int)$rv_id."'>
        <div class='col' style='flex:2'><label>Source version <select name='from_rv_id'>{$o}</select></label></div>
        <button>Clone steps</button>
      </form>";
  }

  // No bottom "Create batch…" link anymore
  render('Recipe Items', $hdr.$tbl.$form.$clone_ing_form.$steps_html.$steps_form);
});

/* ---------- Item CRUD ---------- */
$router->get('/recipes/items/edit', function() {
  require_admin();
  global $pdo;
  $id = (int)($_GET['id'] ?? 0);

  // Load the item
  $st = $pdo->prepare('
    SELECT ri.*, i.name AS ingredient_name
    FROM recipe_items ri
    JOIN ingredients i ON i.id=ri.ingredient_id
    WHERE ri.id=?
  ');
  $st->execute([$id]); 
  $ri = $st->fetch();
  if (!$ri) { http_response_code(404); render('Edit item','<p class="err">Not found</p>'); return; }

  // Ingredient options
  $ings = $pdo->query("SELECT id, name, unit_kind FROM ingredients WHERE is_active=1 ORDER BY name")->fetchAll();
  $ingOpts = "";
  foreach ($ings as $ing) {
    $sel = ((int)$ing['id'] === (int)$ri['ingredient_id']) ? " selected" : "";
    $ingOpts .= "<option value='".(int)$ing['id']."'{$sel}>".h($ing['name'])." (".h($ing['unit_kind']).")</option>";
  }

  $tok = csrf_token();
  $body = "<h1>Edit item — ".h($ri['ingredient_name'])."</h1>
  <form method='post' action='".url_for("/recipes/items/update")."'>
    ".csrf_field($tok)."
    <input type='hidden' name='id' value='".(int)$ri['id']."'>
    <input type='hidden' name='rv_id' value='".(int)$ri['recipe_version_id']."'>
    
    <label>Ingredient
      <select name='ingredient_id' required>{$ingOpts}</select>
    </label>

    <label>Choice group
      <input type='number' name='choice_group' value='".(int)$ri['choice_group']."'>
    </label>

    <label>Qty
      <input type='number' step='0.001' name='qty' value='".number_format((float)$ri['qty'],3,'.','')."'>
    </label>

    <label>Unit
      <select name='unit_kind'>
        <option ".($ri['unit_kind']=='g'?'selected':'').">g</option>
        <option ".($ri['unit_kind']=='ml'?'selected':'').">ml</option>
      </select>
    </label>

    <label>Primary?
      <select name='is_primary'>
        <option value='0' ".(!$ri['is_primary']?'selected':'').">No</option>
        <option value='1' ".($ri['is_primary']?'selected':'').">Yes</option>
      </select>
    </label>

    <label>Step notes
      <input name='step_notes' value='".h((string)$ri['step_notes'])."'>
    </label>

    <button>Save</button>
  </form>
  <p class='small muted' style='margin-top:.5rem'>
    Changing the ingredient keeps this row’s position and choice group.
  </p>";
  render('Edit item', $body);
});

$router->post('/recipes/items/update', function() {
  require_admin();
  post_only(); 
  global $pdo;

  $rv_id        = (int)($_POST['rv_id'] ?? 0);
  $id           = (int)($_POST['id'] ?? 0);
  $ingredientId = (int)($_POST['ingredient_id'] ?? 0);
  $choiceGroup  = (int)($_POST['choice_group'] ?? 0);
  $qty          = (float)($_POST['qty'] ?? 0);
  $unit         = ($_POST['unit_kind'] ?? 'g') === 'ml' ? 'ml' : 'g';
  $isPrimary    = (int)($_POST['is_primary'] ?? 0);
  $stepNotes    = trim($_POST['step_notes'] ?? '');

  if ($rv_id<=0 || $id<=0) { render('Edit item','<p class="err">Bad request.</p>'); return; }
  if ($ingredientId<=0)    { render('Edit item','<p class="err">Please choose an ingredient.</p>'); return; }
  if ($qty<=0)             { render('Edit item','<p class="err">Quantity must be greater than zero.</p>'); return; }

  try {
    // Validate ingredient exists and is active
    $chk = $pdo->prepare('SELECT 1 FROM ingredients WHERE id=? AND is_active=1');
    $chk->execute([$ingredientId]);
    if (!$chk->fetchColumn()) {
      render('Edit item','<p class="err">Ingredient not found or inactive.</p>'); return;
    }

    $stmt = $pdo->prepare("
      UPDATE recipe_items
      SET ingredient_id=?, choice_group=?, qty=?, unit_kind=?, is_primary=?, step_notes=?
      WHERE id=? AND recipe_version_id=?
    ");
    $stmt->execute([
      $ingredientId,
      $choiceGroup,
      $qty,
      $unit,
      $isPrimary,
      $stepNotes !== '' ? $stepNotes : null,
      $id,
      $rv_id
    ]);

    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id));
    exit;

  } catch (Throwable $e) {
    render('Edit item', "<p class='err'>".h($e->getMessage())."</p>");
  }
});

$router->post('/recipes/items/delete', function() {
  require_admin();
  post_only(); global $pdo;
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $id    = (int)($_POST['id'] ?? 0);
  $pdo->prepare("DELETE FROM recipe_items WHERE id=?")->execute([$id]);
  header("Location: " . url_for("/recipes/items?rv_id=".$rv_id));
  exit;
});

$router->post('/recipes/items/add', function() {
  require_admin();
  post_only(); global $pdo;

  $rv_id        = (int)($_POST['rv_id'] ?? 0);
  $ingredientId = (int)($_POST['ingredient_id'] ?? 0);
  $qty          = (float)($_POST['qty'] ?? 0);
  $unit         = 'g'; // lock to grams
  $choiceGroup  = (int)($_POST['choice_group'] ?? 0);
  $isPrimary    = (int)($_POST['is_primary'] ?? 0) ? 1 : 0;
  $stepNotes    = trim($_POST['step_notes'] ?? '');

  if ($rv_id <= 0) { http_response_code(400); render('Add item error', '<p class="err">Bad recipe version id.</p>'); return; }
  if ($ingredientId <= 0) { render('Add item error', '<p class="err">Please choose an ingredient.</p>'); return; }
  if ($qty <= 0) { render('Add item error', '<p class="err">Quantity must be greater than zero.</p>'); return; }

  try {
    $chk = $pdo->prepare('SELECT 1 FROM recipe_versions WHERE id=?');
    $chk->execute([$rv_id]);
    if (!$chk->fetchColumn()) { render('Add item error','<p class="err">Recipe version not found.</p>'); return; }

    $ci = $pdo->prepare('SELECT unit_kind FROM ingredients WHERE id=? AND is_active=1');
    $ci->execute([$ingredientId]);
    $ingUnit = $ci->fetchColumn();
    if ($ingUnit === false) { render('Add item error','<p class="err">Ingredient not found or inactive.</p>'); return; }

    $st = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM recipe_items WHERE recipe_version_id=?');
    $st->execute([$rv_id]);
    $sort = (int)($st->fetchColumn() ?: 1);

    $ins = $pdo->prepare('
      INSERT INTO recipe_items
        (recipe_version_id, choice_group, ingredient_id, qty, unit_kind, is_primary, step_notes, sort_order)
      VALUES
        (?,?,?,?,?,?,?,?)
    ');
    $ins->execute([$rv_id, $choiceGroup, $ingredientId, $qty, $unit, $isPrimary, $stepNotes !== '' ? $stepNotes : null, $sort]);

    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id));
    exit;

  } catch (Throwable $e) {
    render('Add item error', "<p class='err'>".h($e->getMessage())."</p><p><a href='".url_for("/recipes/items?rv_id=".$rv_id)."'>Back</a></p>");
  }
});

/* ---------- Move ingredient up/down (per choice group) ---------- */
$router->post('/recipes/items/move', function() {
  require_admin();
  post_only(); global $pdo;

  $id = (int)($_POST['id'] ?? 0);
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $dir = ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down';
  if ($id<=0 || $rv_id<=0) { render('Move item','<p class="err">Bad request.</p>'); return; }

  try {
    $pdo->beginTransaction();

    $cur = $pdo->prepare('SELECT choice_group, sort_order FROM recipe_items WHERE id=? AND recipe_version_id=? FOR UPDATE');
    $cur->execute([$id, $rv_id]);
    $row = $cur->fetch();
    if (!$row) { throw new RuntimeException('Item not found.'); }

    $cg   = (int)$row['choice_group'];
    $sort = (int)$row['sort_order'];

    if ($dir === 'up') {
      $neighbor = $pdo->prepare('
        SELECT id, sort_order FROM recipe_items
        WHERE recipe_version_id=? AND choice_group=? AND sort_order < ?
        ORDER BY sort_order DESC LIMIT 1 FOR UPDATE
      ');
      $neighbor->execute([$rv_id, $cg, $sort]);
    } else {
      $neighbor = $pdo->prepare('
        SELECT id, sort_order FROM recipe_items
        WHERE recipe_version_id=? AND choice_group=? AND sort_order > ?
        ORDER BY sort_order ASC LIMIT 1 FOR UPDATE
      ');
      $neighbor->execute([$rv_id, $cg, $sort]);
    }

    $nb = $neighbor->fetch();
    if ($nb) {
      $nid = (int)$nb['id'];
      $nso = (int)$nb['sort_order'];
      $tmp = -1;

      $pdo->prepare('UPDATE recipe_items SET sort_order=? WHERE id=?')->execute([$tmp, $id]);
      $pdo->prepare('UPDATE recipe_items SET sort_order=? WHERE id=?')->execute([$sort, $nid]);
      $pdo->prepare('UPDATE recipe_items SET sort_order=? WHERE id=?')->execute([$nso, $id]);
    }

    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) {
    $pdo->rollBack(); render('Move item', "<p class='err'>".h($e->getMessage())."</p>");
  }
});

/* ---------- Make base-group (cg 0) primary ---------- */
$router->post('/recipes/items/make-primary', function() {
  require_admin();
  post_only(); global $pdo;

  $rv_id = (int)($_POST['rv_id'] ?? 0);
  if ($rv_id<=0) { render('Primary base','<p class="err">Bad request.</p>'); return; }

  $pdo->prepare("
    UPDATE recipe_items
    SET is_primary = 1
    WHERE recipe_version_id = ? AND (choice_group = 0 OR choice_group IS NULL)
  ")->execute([$rv_id]);

  header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id));
});

/* ---------- Clone ingredients ---------- */
$router->post('/recipes/items/clone-ingredients', function() {
  require_admin();
  post_only(); global $pdo;

  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $from  = (int)($_POST['from_rv_id'] ?? 0);
  if ($rv_id<=0 || $from<=0 || $rv_id===$from) { render('Clone ingredients','<p class="err">Bad source/target.</p>'); return; }

  try {
    $pdo->beginTransaction();

    // Source rows
    $st = $pdo->prepare('
      SELECT choice_group, ingredient_id, qty, unit_kind, is_primary, step_notes
      FROM recipe_items
      WHERE recipe_version_id = ?
      ORDER BY choice_group, sort_order, id
    ');
    $st->execute([$from]);
    $src = $st->fetchAll();

    // Start sort order from current max
    $nx = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0) FROM recipe_items WHERE recipe_version_id=?');
    $nx->execute([$rv_id]);
    $sort = (int)$nx->fetchColumn();
    $sortStep = 10;

    $ins = $pdo->prepare('
      INSERT INTO recipe_items
        (recipe_version_id, choice_group, ingredient_id, qty, unit_kind, is_primary, step_notes, sort_order)
      VALUES (?,?,?,?,?,?,?,?)
    ');

    foreach ($src as $row) {
      $sort += $sortStep;
      $cg = (int)($row['choice_group'] ?? 0);
      $iid = (int)$row['ingredient_id'];
      $qty = (float)$row['qty'];
      $unit = ($row['unit_kind'] === 'ml') ? 'ml' : 'g';
      $prim = (int)$row['is_primary'] ? 1 : 0;
      $notes = trim((string)($row['step_notes'] ?? ''));
      $ins->execute([$rv_id, $cg, $iid, $qty, $unit, $prim, $notes !== '' ? $notes : null, $sort]);
    }

    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) {
    $pdo->rollBack();
    render('Clone ingredients', "<p class='err'>".h($e->getMessage())."</p>");
  }
});

/* ---------- Steps ---------- */
$router->post('/recipes/steps/add', function() {
  require_admin();
  post_only(); global $pdo;
  $rv_id  = (int)($_POST['rv_id'] ?? 0);
  $instr  = trim($_POST['instruction'] ?? '');
  $stepNo = ($_POST['step_no'] ?? '') === '' ? null : (int)$_POST['step_no'];
  $saveLib = !empty($_POST['save_to_library']);

  if ($rv_id <= 0 || $instr === '') { render('Add step error','<p class="err">Version and instruction are required.</p>'); return; }

  try {
    if ($stepNo === null || $stepNo < 1) {
      $st = $pdo->prepare('SELECT COALESCE(MAX(step_no),0)+1 FROM recipe_steps WHERE recipe_version_id=?');
      $st->execute([$rv_id]);
      $stepNo = (int)$st->fetchColumn();
    }

    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO recipe_steps (recipe_version_id, step_no, instruction) VALUES (?,?,?)');
    $ins->execute([$rv_id, $stepNo, $instr]);

    if ($saveLib) {
      $up = $pdo->prepare('INSERT INTO step_library (instruction) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
      $up->execute([$instr]);
      $lib_id = (int)$pdo->lastInsertId();
      $pdo->prepare('UPDATE step_library SET usage_count = usage_count + 1 WHERE id=?')->execute([$lib_id]);
    }

    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) { $pdo->rollBack(); render('Add step error', "<p class='err'>".h($e->getMessage())."</p>"); }
});

$router->post('/recipes/steps/add-from-library', function() {
  require_admin();
  post_only(); global $pdo;
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $libId = (int)($_POST['library_id'] ?? 0);
  $stepNo = ($_POST['step_no'] ?? '') === '' ? null : (int)$_POST['step_no'];
  if ($rv_id <= 0 || $libId <= 0) { render('Add step error','<p class="err">Version and library step are required.</p>'); return; }

  try {
    $instr = $pdo->prepare('SELECT instruction FROM step_library WHERE id=?');
    $instr->execute([$libId]);
    $text = $instr->fetchColumn();
    if ($text === false) { render('Add step error','<p class="err">Library step not found.</p>'); return; }

    if ($stepNo === null || $stepNo < 1) {
      $st = $pdo->prepare('SELECT COALESCE(MAX(step_no),0)+1 FROM recipe_steps WHERE recipe_version_id=?');
      $st->execute([$rv_id]);
      $stepNo = (int)$st->fetchColumn();
    }

    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO recipe_steps (recipe_version_id, step_no, instruction) VALUES (?,?,?)')->execute([$rv_id, $stepNo, $text]);
    $pdo->prepare('UPDATE step_library SET usage_count = usage_count + 1 WHERE id=?')->execute([$libId]);
    $pdo->commit();

    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) { $pdo->rollBack(); render('Add step error', "<p class='err'>".h($e->getMessage())."</p>"); }
});

$router->get('/recipes/steps/edit', function() {
  require_admin();
  global $pdo;
  $id = (int)($_GET['id'] ?? 0);
  $st = $pdo->prepare('SELECT * FROM recipe_steps WHERE id=?');
  $st->execute([$id]); $row = $st->fetch();
  if (!$row) { render('Edit step','<p class="err">Not found.</p>'); return; }
  $tok = csrf_token();
  $body = "<h1>Edit step</h1>
    <form method='post' action='".url_for("/recipes/steps/update")."'>
      ".csrf_field($tok)."
      <input type='hidden' name='id' value='".(int)$row['id']."'>
      <input type='hidden' name='rv_id' value='".(int)$row['recipe_version_id']."'>
      <label>Step # <input name='step_no' type='number' min='1' value='".(int)$row['step_no']."'></label>
      <label>Instruction <input name='instruction' value='".h($row['instruction'])."'></label>
      <label><input type='checkbox' name='save_to_library' value='1'> Save to library</label>
      <button>Save</button>
    </form>";
  render('Edit step', $body);
});

$router->post('/recipes/steps/update', function() {
  require_admin();
  post_only(); global $pdo;

  $id = (int)($_POST['id'] ?? 0);
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $stepNo = max(1, (int)($_POST['step_no'] ?? 1));
  $instr  = trim($_POST['instruction'] ?? '');
  $saveLib = !empty($_POST['save_to_library']);

  if ($id<=0 || $rv_id<=0 || $instr==='') { render('Edit step','<p class="err">All fields required.</p>'); return; }

  try {
    $pdo->beginTransaction();

    $cur = $pdo->prepare('SELECT step_no FROM recipe_steps WHERE id=? FOR UPDATE');
    $cur->execute([$id]); $curNo = (int)$cur->fetchColumn();

    if ($curNo !== $stepNo) {
      $tmp = -1;
      $pdo->prepare('UPDATE recipe_steps SET step_no=? WHERE recipe_version_id=? AND step_no=?')
          ->execute([$tmp, $rv_id, $stepNo]);
      $pdo->prepare('UPDATE recipe_steps SET step_no=? WHERE id=?')->execute([$stepNo, $id]);
      $pdo->prepare('UPDATE recipe_steps SET step_no=? WHERE recipe_version_id=? AND step_no=?')
          ->execute([$curNo, $rv_id, $tmp]);
    }

    $pdo->prepare('UPDATE recipe_steps SET instruction=? WHERE id=?')->execute([$instr, $id]);

    if ($saveLib) {
      $up = $pdo->prepare('INSERT INTO step_library (instruction) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
      $up->execute([$instr]);
      $lib_id = (int)$pdo->lastInsertId();
      $pdo->prepare('UPDATE step_library SET usage_count = usage_count + 1 WHERE id=?')->execute([$lib_id]);
    }

    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) { $pdo->rollBack(); render('Edit step', "<p class='err'>".h($e->getMessage())."</p>"); }
});

$router->post('/recipes/steps/delete', function() {
  require_admin();
  post_only(); global $pdo;
  $id = (int)($_POST['id'] ?? 0);
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  if ($id<=0 || $rv_id<=0) { render('Delete step','<p class="err">Bad request.</p>'); return; }

  try {
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM recipe_steps WHERE id=?')->execute([$id]);
    $pdo->prepare('SET @n := 0')->execute();
    $pdo->prepare('UPDATE recipe_steps SET step_no = (@n := @n + 1) WHERE recipe_version_id=? ORDER BY step_no, id')
        ->execute([$rv_id]);
    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) { $pdo->rollBack(); render('Delete step', "<p class='err'>".h($e->getMessage())."</p>"); }
});

$router->post('/recipes/steps/move', function() {
  require_admin();
  post_only(); global $pdo;
  $id = (int)($_POST['id'] ?? 0);
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $dir = ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down';
  if ($id<=0 || $rv_id<=0) { render('Move step','<p class="err">Bad request.</p>'); return; }

  try {
    $pdo->beginTransaction();

    $cur = $pdo->prepare('SELECT step_no FROM recipe_steps WHERE id=? FOR UPDATE');
    $cur->execute([$id]); $curNo = (int)$cur->fetchColumn();

    if ($dir === 'up') {
      $neighbor = $pdo->prepare('SELECT id, step_no FROM recipe_steps WHERE recipe_version_id=? AND step_no < ? ORDER BY step_no DESC LIMIT 1 FOR UPDATE');
      $neighbor->execute([$rv_id, $curNo]);
    } else {
      $neighbor = $pdo->prepare('SELECT id, step_no FROM recipe_steps WHERE recipe_version_id=? AND step_no > ? ORDER BY step_no ASC LIMIT 1 FOR UPDATE');
      $neighbor->execute([$rv_id, $curNo]);
    }
    $nb = $neighbor->fetch();
    if ($nb) {
      $nid = (int)$nb['id'];
      $nNo = (int)$nb['step_no'];
      $tmp = -1;
      $pdo->prepare('UPDATE recipe_steps SET step_no=? WHERE id=?')->execute([$tmp, $id]);
      $pdo->prepare('UPDATE recipe_steps SET step_no=? WHERE id=?')->execute([$curNo, $nid]);
      $pdo->prepare('UPDATE recipe_steps SET step_no=? WHERE id=?')->execute([$nNo, $id]);
    }

    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) { $pdo->rollBack(); render('Move step', "<p class='err'>".h($e->getMessage())."</p>"); }
});

$router->post('/recipes/steps/clone', function() {
  require_admin();
  post_only(); global $pdo;
  $rv_id = (int)($_POST['rv_id'] ?? 0);
  $from  = (int)$_POST['from_rv_id'];
  if ($rv_id<=0 || $from<=0 || $rv_id===$from) { render('Clone steps','<p class="err">Bad source/target.</p>'); return; }

  try {
    $pdo->beginTransaction();
    $st = $pdo->prepare('SELECT instruction FROM recipe_steps WHERE recipe_version_id=? ORDER BY step_no');
    $st->execute([$from]);
    $src = $st->fetchAll();

    $nx = $pdo->prepare('SELECT COALESCE(MAX(step_no),0)+1 FROM recipe_steps WHERE recipe_version_id=?');
    $nx->execute([$rv_id]);
    $n = (int)$nx->fetchColumn();

    $ins = $pdo->prepare('INSERT INTO recipe_steps (recipe_version_id, step_no, instruction) VALUES (?,?,?)');
    foreach ($src as $row) $ins->execute([$rv_id, $n++, $row['instruction']]);

    $pdo->commit();
    header('Location: ' . url_for('/recipes/items?rv_id='.$rv_id)); exit;

  } catch (Throwable $e) { $pdo->rollBack(); render('Clone steps', "<p class='err'>".h($e->getMessage())."</p>"); }
});

/** Gelato base (grams) keyed by ingredient_id */
const GELATO_BASE_G = [
  5  => 500.0,
  6  => 250.0,
  9  => 150.0,
  10 => 30.0,
  7  => 22.0,
  8  => 10.0,
  13 => 2.5,
  15 => 15.0,
];

$router->post('/recipes/add-base', function () {
  require_admin();
  post_only(); // includes csrf_verify()
  global $pdo;

  $rv_id = (int)($_POST['rv_id'] ?? 0);
  if ($rv_id <= 0) { render('Add base','<p class="err">Bad recipe version id.</p>'); return; }

  // current max sort order
  $st = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0) FROM recipe_items WHERE recipe_version_id=?");
  $st->execute([$rv_id]); $sort = (int)$st->fetchColumn();
  $sortStep = 10;

  // existing items in choice_group=0, keyed by ingredient_id
  $ex = $pdo->prepare("SELECT id, ingredient_id FROM recipe_items WHERE recipe_version_id=? AND choice_group=0");
  $ex->execute([$rv_id]); $map = [];
  foreach ($ex as $r) { $map[(int)$r['ingredient_id']] = (int)$r['id']; }

  $ins = $pdo->prepare("
    INSERT INTO recipe_items (recipe_version_id, ingredient_id, choice_group, qty, unit_kind, is_primary, sort_order)
    VALUES (?, ?, 0, ?, 'g', 1, ?)
  ");
  $upd = $pdo->prepare("UPDATE recipe_items SET qty=?, unit_kind='g' WHERE id=?");

  $added = 0; $updated = 0;
  foreach (GELATO_BASE_G as $iid => $qty) {
    if (isset($map[$iid])) {
      $upd->execute([$qty, $map[$iid]]);
      $updated++;
    } else {
      $sort += $sortStep;
      $ins->execute([$rv_id, (int)$iid, $qty, $sort]);
      $added++;
    }
  }

  render('Base added', "<p class='ok'>Added {$added} and updated {$updated} base items.</p>
    <p><a href='".url_for("/recipes")."'>Back to Recipes</a></p>");
});
