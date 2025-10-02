<?php
// ----- helpers (session cart + schema detection) -----
if (!isset($_SESSION)) session_start();

// price list (BWP)
const PRICE_BY_SIZE = [
  'single' => 25.0,
  'pint'   => 130.0,
  'quart'  => 230.0,
];

require_once __DIR__ . '/../vendor/autoload.php';

// Load mail config and expose globally for helpers
$mailCfg = @include __DIR__ . '/../config/mail.local.php';   // <-- go up one level
if (!is_array($mailCfg)) { $mailCfg = []; }
$GLOBALS['mailCfg'] = $mailCfg;  // make visible to graph_send_mail()


function cart_key(int $recipe_id, string $size): string {
  return $recipe_id . '|' . strtolower(trim($size));
}

function cart_get(): array {
  return $_SESSION['cart'] ?? [];
}

function cart_set(array $cart): void {
  $_SESSION['cart'] = $cart;
}

function orders_has_col(PDO $pdo, string $col): bool {
  static $cols = null;
  if ($cols === null) {
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM orders") as $r) {
      $cols[strtolower($r['Field'])] = true;
    }
  }
  return isset($cols[strtolower($col)]);
}

// Define constants from config (only if not already defined elsewhere)
if (!defined('ORDER_NOTIFY_TO'))            define('ORDER_NOTIFY_TO',   $mailCfg['notify_to']      ?? ['michael@raneyworld.com']);
if (!defined('ORDER_EMAIL_SUBJECT_PREFIX')) define('ORDER_EMAIL_SUBJECT_PREFIX', $mailCfg['subject_prefix'] ?? '[LSH Gelato Shop]');

if (!defined('SMTP_HOST'))     define('SMTP_HOST',   $mailCfg['host']      ?? 'smtp.office365.com');
if (!defined('SMTP_PORT'))     define('SMTP_PORT',   $mailCfg['port']      ?? 587);
if (!defined('SMTP_USERNAME')) define('SMTP_USERNAME',$mailCfg['username'] ?? '');
if (!defined('SMTP_PASSWORD')) define('SMTP_PASSWORD',$mailCfg['password'] ?? '');
if (!defined('SMTP_FROM'))     define('SMTP_FROM',   $mailCfg['from']      ?? (SMTP_USERNAME ?: 'michael@raneyworld.com'));
if (!defined('SMTP_FROM_NAME'))define('SMTP_FROM_NAME',$mailCfg['from_name']?? 'LSH Gelato');
if (!defined('ORDER_EMAIL_FROM'))  define('ORDER_EMAIL_FROM', $mailCfg['from'] ?? ($mailCfg['username'] ?? 'michael@raneyworld.com'));
if (!defined('SMTP_SECURE_STR'))   define('SMTP_SECURE_STR',  $mailCfg['secure'] ?? 'tls');  // 'tls' for STARTTLS


function graph_send_mail(array $to, string $subject, string $textBody): bool {
  $mailCfg = $GLOBALS['mailCfg'] ?? [];
  $cfg = $mailCfg['graph'] ?? [];            // <-- use the 'graph' section from mailCfg
  $tenant = $cfg['tenant_id']     ?? '';
  $client = $cfg['client_id']     ?? '';
  $secret = $cfg['client_secret'] ?? '';
  $sender = $cfg['sender_upn']    ?? '';

  if ($tenant==='' || $client==='' || $secret==='' || $sender==='') {
    error_log('Graph mail: missing config'); return false;
  }

  try {
    // 1) Get token
    $tokenUrl = "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token";
    $http = new \GuzzleHttp\Client(['timeout' => 10]);
    $resp = $http->post($tokenUrl, [
      'form_params' => [
        'client_id'     => $client,
        'client_secret' => $secret,
        'scope'         => 'https://graph.microsoft.com/.default',
        'grant_type'    => 'client_credentials',
      ],
    ]);
    $tok = json_decode((string)$resp->getBody(), true);
    $accessToken = $tok['access_token'] ?? '';

    if ($accessToken === '') { error_log('Graph mail: empty token'); return false; }

    // 2) Build sendMail payload
    $recips = array_map(fn($addr) => ['emailAddress' => ['address' => $addr]], $to);
    $payload = [
      'message' => [
        'subject' => $subject,
        'body'    => ['contentType' => 'Text', 'content' => $textBody],
        'toRecipients' => $recips,
      ],
      'saveToSentItems' => true,
    ];

    // 3) Call Graph /users/{sender}/sendMail
    $sendUrl = "https://graph.microsoft.com/v1.0/users/".rawurlencode($sender)."/sendMail";
    $resp2 = $http->post($sendUrl, [
      'headers' => [
        'Authorization' => "Bearer {$accessToken}",
        'Content-Type'  => 'application/json',
      ],
      'json' => $payload,
    ]);

    // Graph returns 202 Accepted on success
    return $resp2->getStatusCode() === 202;

  } catch (\Throwable $e) {
    error_log('Graph mail error: '.$e->getMessage());
    return false;
  }
}

function cart_subtotal(array $cart): float {
  $sum = 0.0;
  foreach ($cart as $i) {
    $sum += ((int)$i['qty']) * ((float)$i['unit_price']);
  }
  return round($sum, 2);
}


// Insert order + lines, tolerating different orders schemas
function create_public_order(PDO $pdo, string $customer_name, string $whatsapp, array $cart, string $noteExtra=''): int {
  if (empty($cart)) throw new RuntimeException('Cart is empty');

  $pdo->beginTransaction();

  try {
    $subtotal = cart_subtotal($cart);  // <-- compute once

    $cols = [];
    $vals = [];
    $phs  = [];

    // let default handle it, or force 'open'
    if (orders_has_col($pdo,'status')) { $cols[]='status'; $vals[]='open'; $phs[]='?'; }

    if (orders_has_col($pdo,'customer_name')) { $cols[]='customer_name'; $vals[]=$customer_name; $phs[]='?'; }
    if (orders_has_col($pdo,'whatsapp'))      { $cols[]='whatsapp';      $vals[]=$whatsapp;      $phs[]='?'; }
    if (orders_has_col($pdo,'source'))        { $cols[]='source';        $vals[]='web';          $phs[]='?'; }

    // Persist subtotal if the column exists
    if (orders_has_col($pdo,'order_total_bwp')) { $cols[]='order_total_bwp'; $vals[]=$subtotal; $phs[]='?'; }

    // Keep a customer note trail if needed
    $note = trim($noteExtra);
    if (!orders_has_col($pdo,'customer_name') || !orders_has_col($pdo,'whatsapp')) {
      $trail = "Public order — Name: {$customer_name}, WhatsApp: {$whatsapp}";
      $note = $note ? ($trail . " | " . $note) : $trail;
    }
    if (orders_has_col($pdo,'note')) { $cols[]='note'; $vals[]=$note; $phs[]='?'; }

    $sql = "INSERT INTO orders (" . implode(',', $cols) . ") VALUES (" . implode(',', $phs) . ")";
    $st  = $pdo->prepare($sql);
    $st->execute($vals);
    $order_id = (int)$pdo->lastInsertId();

    // Lines
    $insL = $pdo->prepare("
      INSERT INTO order_lines (order_id, recipe_id, size_code, qty_ordered, unit_price, line_note)
      VALUES (?,?,?,?,?,NULL)
    ");
    foreach ($cart as $item) {
      $insL->execute([
        $order_id,
        (int)$item['recipe_id'],
        $item['size_code'],
        (int)$item['qty'],
        (float)$item['unit_price'],
      ]);
    }

    $pdo->commit();
    return $order_id;

  } catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
  }
}

function price_for_size(string $size): float {
  $size = strtolower($size);
  return PRICE_BY_SIZE[$size] ?? 0.0;
}

/** Normalize a WhatsApp number to E.164 (+XXXXXXXXX). Returns '' if invalid. */
function normalize_whatsapp(string $s): string {
  $s = trim($s);
  // allow spaces, hyphens, parentheses
  $s = preg_replace('/[\s\-\(\)]/','', $s);
  // convert 00<cc> to +<cc>
  if (strpos($s, '00') === 0) $s = '+'.substr($s, 2);
  // must be + and 8–15 digits
  if (!preg_match('/^\+\d{8,15}$/', $s)) return '';
  return $s;
}




function send_order_email(PDO $pdo, int $order_id): void {
  // Pull order header
  $st = $pdo->prepare("
    SELECT o.id, o.customer_name, o.whatsapp AS whatsapp, o.note AS customer_note,
           COALESCE(o.order_total_bwp, 0) AS order_total_bwp,
           COALESCE(o.created_at, NOW())  AS created_at
    FROM orders o
    WHERE o.id = ?
  ");
  $st->execute([$order_id]);
  $o = $st->fetch(PDO::FETCH_ASSOC);
  if (!$o) return;

  // Lines
  $li = $pdo->prepare("
    SELECT r.name AS recipe_name, ol.size_code, ol.qty_ordered, ol.unit_price
    FROM order_lines ol
    JOIN recipes r ON r.id = ol.recipe_id
    WHERE ol.order_id = ?
    ORDER BY r.name, ol.size_code
  ");
  $li->execute([$order_id]);
  $lines = $li->fetchAll(PDO::FETCH_ASSOC);

  // Fallback subtotal if order_total_bwp is missing/not stored
  $storedSubtotal = (float)$o['order_total_bwp'];
  if ($storedSubtotal <= 0 && !empty($lines)) {
    $calc = 0.0;
    foreach ($lines as $L) {
      $calc += ((int)$L['qty_ordered']) * ((float)$L['unit_price']);
    }
    $o['order_total_bwp'] = round($calc, 2);
  }


  // Subject + plain text body
  $title = sprintf("%s New order #%d — %s",
    ORDER_EMAIL_SUBJECT_PREFIX,
    (int)$o['id'],
    (string)$o['customer_name']
  );

  $rows = [];
  foreach ($lines as $L) {
    $rows[] = sprintf(
      "- %s (%s)  x%d  @ P%.2f  = P%.2f",
      (string)$L['recipe_name'],
      strtolower((string)$L['size_code']),
      (int)$L['qty_ordered'],
      (float)$L['unit_price'],
      (int)$L['qty_ordered'] * (float)$L['unit_price']
    );
  }

  $body = [];
  $body[] = $title;
  $body[] = str_repeat('=', mb_strlen($title));
  $body[] = "";
  $body[] = "Customer:  " . (string)$o['customer_name'];
  $body[] = "WhatsApp:  " . (string)$o['whatsapp'];
  $body[] = "Placed at: " . (string)$o['created_at'];
  $body[] = "";
  $body[] = "Items:";
  $body[] = implode("\n", $rows);
  $body[] = "";
  $body[] = sprintf("Subtotal: P%.2f", (float)$o['order_total_bwp']);
  if (trim((string)$o['customer_note']) !== '') {
    $body[] = "";
    $body[] = "Customer note:";
    $body[] = (string)$o['customer_note'];
  }
  $body[] = "";
  $bodyText = implode("\n", $body);

  if(graph_send_mail((array)ORDER_NOTIFY_TO, $title, $bodyText)) {
      return;
  }

  // Try Microsoft 365 SMTP via PHPMailer
  try {
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = SMTP_HOST;
    $mail->Port       = SMTP_PORT;
    $mail->SMTPAuth   = true;
    $mail->SMTPSecure = SMTP_SECURE_STR;          // 'tls' = STARTTLS for 365
    $mail->Username   = SMTP_USERNAME;            // full mailbox (UPN)
    $mail->Password   = SMTP_PASSWORD;
    
    // Best practice with 365: From is the authenticated mailbox/UPN
    $mail->setFrom(SMTP_USERNAME, SMTP_FROM_NAME ?: 'LSH Gelato');

    foreach ((array)ORDER_NOTIFY_TO as $to) $mail->addAddress($to);

    $mail->Subject = $title;
    $mail->Body    = $bodyText;
    $mail->AltBody = $bodyText;              // plain text only
    $mail->CharSet = 'UTF-8';

    $mail->send();
    return; // success
  } catch (\Throwable $e) {
    error_log("SMTP send failed for order #{$order_id}: " . $e->getMessage());
    // fall through to PHP mail() as a last resort
  }

  // Fallback: PHP mail()
  $headers = [];
  $headers[] = "From: " . ORDER_EMAIL_FROM;
  $headers[] = "Reply-To: " . ORDER_EMAIL_FROM;
  $headers[] = "Content-Type: text/plain; charset=UTF-8";
  $headers[] = "X-Auto-Response-Suppress: All";
  $headersStr = implode("\r\n", $headers);

  foreach ((array)ORDER_NOTIFY_TO as $to) {
    $ok = @mail($to, $title, $bodyText, $headersStr);
    if (!$ok) error_log("mail() failed for order #{$order_id} to {$to}");
  }
}


/* ---------------- Menu (one row per recipe) ----------------
   menu_items expected (no size, no price): id, recipe_id, title, slug, story_md, image_url, is_public, sort_order
---------------------------------------------------------------- */

// Public menu (uses new menu_items schema)
$router->get('/menu', function () {
  global $pdo;

  $items = $pdo->query("
    SELECT
      mi.id, mi.recipe_id, mi.display_name, mi.blurb, mi.photo_url, mi.sort_order,
      r.name AS recipe_name
    FROM menu_items mi
    JOIN recipes r ON r.id = mi.recipe_id
    WHERE mi.is_public = 1 AND mi.is_active = 1
    ORDER BY mi.sort_order, mi.id
  ")->fetchAll(PDO::FETCH_ASSOC);

  if (!$items) {
    render('Menu', "<h1>Menu</h1><p class='muted'>Nothing is public yet.</p>");
    return;
  }

  $priceHint = "<div class='muted small'>Single P25 · Pint P130 · Quart P230</div>";

  $cards = '';
//  $cards = "<div class='grid' style='display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem'>";

  foreach ($items as $m) {
    $title = trim((string)($m['display_name'] ?: $m['recipe_name']));
    $blurb = trim((string)($m['blurb'] ?? ''));
    $img   = trim((string)($m['photo_url'] ?? ''));

    $imgTag = $img !== '' ? "<img src=\"{$img}\" alt=\"{$title}\">" : '';

//    $imgTag = $img !== ''
//      ? "<img src='".h($img)."' alt='".h($title)."' style='width:100%;height:160px;object-fit:cover;border-radius:10px;border:1px solid #eee'>"
//      : "<div style='width:100%;height:160px;border:1px dashed #ccc;border-radius:10px;display:flex;align-items:center;justify-content:center;color:#888'>No photo</div>";

    // actions (singles/pints/quarts)
    $btnSingle = "<a class='btn' href='".url_for("/cart/add?recipe_id={$m['recipe_id']}&size=single")."'>Single P25</a>";
    $btnPint   = "<a class='btn' href='".url_for("/cart/add?recipe_id={$m['recipe_id']}&size=pint")."'>Pint P130</a>";
    $btnQuart  = "<a class='btn' href='".url_for("/cart/add?recipe_id={$m['recipe_id']}&size=quart")."'>Quart P230</a>";
//    $btnSingle = "<a class='btn' href='".url_for("/cart/add?rid={$m['recipe_id']}&size=single")."'>Single P25</a>";
//    $btnPint   = "<a class='btn' href='".url_for("/cart/add?rid={$m['recipe_id']}&size=pint")."'>Pint P130</a>";
//    $btnQuart  = "<a class='btn' href='".url_for("/cart/add?rid={$m['recipe_id']}&size=quart")."'>Quart P230</a>";

//    $addSingle = url_for("/cart/add?recipe_id=".(int)$m['recipe_id']."&size=single");
//    $addPint   = url_for("/cart/add?recipe_id=".(int)$m['recipe_id']."&size=pint");
//    $addQuart  = url_for("/cart/add?recipe_id=".(int)$m['recipe_id']."&size=quart");

/* --- old card format
    $cards .= "
      <div class='card' style='border:1px solid #e6e6e6;border-radius:12px;padding:.75rem;background:#fff'>
        {$imgTag}
        <h3 style='margin:.6rem 0 .25rem 0'>".h($title)."</h3>
        ".($blurb !== '' ? "<p style='margin:.25rem 0 .5rem 0'>".h($blurb)."</p>" : "<p class='muted' style='margin:.25rem 0 .5rem 0'>No description yet.</p>")."
        {$priceHint}
        <div class='btnrow' style='display:flex;gap:.4rem;flex-wrap:wrap;margin-top:.5rem'>
          <a class='btn' href='{$addSingle}'>Add Single</a>
          <a class='btn' href='{$addPint}'>Add Pint</a>
          <a class='btn' href='{$addQuart}'>Add Quart</a>
          <a class='btn secondary' href='".url_for('/cart')."'>View Cart</a>
        </div>
      </div>
    ";
--- */

    $cards .= "
      <article class='menu-card'>
        {$imgTag}
        <h3>{$title}</h3>
        ".($blurb !== '' ? "<p class='flavor-story'>{$blurb}</p>" : "")."
        <div class='actions'>
          {$btnSingle}{$btnPint}{$btnQuart}
        </div>
      </article>
    ";

  }
  $cards .= "</div>";

  $html = "<h1>Menu</h1>
    <div class='menu-grid'>
      {$cards} 
    </div>
  ";
  render('Menu', $html);

//  render('Menu', "<h1>Menu</h1>".$cards);
});


/* ---------------- Cart ---------------- */

// View cart
$router->get('/cart', function () {
  global $pdo;
  $cart = cart_get();

  if (empty($cart)) {
    render('Your Cart', "<h1>Your Cart</h1><p class='muted'>Your cart is empty.</p><p><a class='btn' href='".url_for('/menu')."'>Back to menu</a></p>");
    return;
  }

  // fetch recipe names + style
  $ids = array_values(array_unique(array_map(fn($i)=> (int)$i['recipe_id'], $cart)));
  $displayNames = [];
  if ($ids) {
    $place = implode(',', array_fill(0, count($ids), '?'));
    // ⬇️ include style
    $st = $pdo->prepare("SELECT id, name, style FROM recipes WHERE id IN ($place)");
    $st->execute($ids);
    foreach ($st as $r) {
      $style = strtolower(trim((string)($r['style'] ?? '')));         // e.g., 'gelato' | 'sorbet' | ''
      $styleSuffix = $style !== '' ? ' ' . ucfirst($style) : '';
      $displayNames[(int)$r['id']] = trim((string)$r['name']) . $styleSuffix;
    }
  }

  $rows = "";
  $subtotal = 0.0;
  foreach ($cart as $k => $i) {
    $name  = $displayNames[(int)$i['recipe_id']] ?? ('#'.$i['recipe_id']);
    $qty   = (int)$i['qty'];
    $up    = (float)$i['unit_price'];
    $ext   = $qty * $up; $subtotal += $ext;

    $rows .= "<tr>
      <td>".h($name)."</td>
      <td class='center'>".h($i['size_code'])."</td>
      <td class='right'><input form='cartUpdate' type='number' name='qty[$k]' value='{$qty}' min='0' step='1' style='width:5rem'></td>
      <td class='right'>".number_format($up,2)."</td>
      <td class='right'>".number_format($ext,2)."</td>
    </tr>";
  }

  $tbl = table_open() .
         "<tr><th>Item</th><th>Size</th><th class='right'>Qty</th><th class='right'>Unit</th><th class='right'>Line</th></tr>" .
         $rows .
         "<tr><td colspan='4' class='right'><strong>Subtotal</strong></td><td class='right'><strong>".number_format($subtotal,2)."</strong></td></tr></table>";

  $tok      = csrf_token();
  $urlMenu  = url_for('/menu');
  $urlUpd   = url_for('/cart/update');
  $urlClear = url_for('/cart/clear');
  $urlChk   = url_for('/checkout');
  $csrf     = csrf_field($tok);

  // Use HEREDOC to avoid concat/quote issues swallowing content
  $html = <<<HTML
<h1>Your Cart</h1>

<div class="row" style="margin:.5rem 0 1rem">
  <a class="btn" href="{$urlMenu}">Back to menu</a>
  <a class="btn danger" href="{$urlClear}" onclick="return confirm('Clear your cart?')">Clear cart</a>
  <a class="btn primary" href="{$urlChk}">Checkout</a>
</div>

{$tbl}

<form id="cartUpdate" method="post" action="{$urlUpd}" style="display:inline-block;margin-right:.5rem">
  {$csrf}
  <button>Update quantities</button>
</form>

<!-- Keep navigation outside the form -->
<a class="btn" href="{$urlMenu}">Back to menu</a>
<a class="btn danger" href="{$urlClear}" onclick="return confirm('Clear your cart?')">Clear cart</a>
<a class="btn primary" href="{$urlChk}">Checkout</a>

<p class="small muted" style="margin-top:.5rem">Tip: Set a quantity to 0 and click “Update quantities” to remove a line.</p>
HTML;

  render('Your Cart', $html);
});


// Add to cart
$router->get('/cart/add', function () {
  global $pdo;
  $recipe_id = (int)($_GET['recipe_id'] ?? 0);
  $size = strtolower(trim((string)($_GET['size'] ?? '')));
  if ($recipe_id <= 0 || !isset(PRICE_BY_SIZE[$size])) {
    http_response_code(400); exit('Bad item');
  }

  // sanity: ensure recipe exists (and is on menu publicly)
  $st = $pdo->prepare("
    SELECT r.id
    FROM recipes r
    JOIN menu_items mi ON mi.recipe_id = r.id AND mi.is_public=1 AND mi.is_active=1
    WHERE r.id = ?
  ");
  $st->execute([$recipe_id]);
  if (!$st->fetchColumn()) { http_response_code(404); exit('Not on menu'); }

  $cart = cart_get();
  $key = cart_key($recipe_id, $size);

  if (isset($cart[$key])) {
    $cart[$key]['qty'] += 1;
  } else {
    $cart[$key] = [
      'recipe_id'  => $recipe_id,
      'size_code'  => $size,
      'qty'        => 1,
      'unit_price' => PRICE_BY_SIZE[$size],
    ];
  }
  cart_set($cart);
  header('Location: ' . url_for('/cart'));
});


// Update cart quantities
$router->post('/cart/update', function () {
  post_only(); // includes CSRF verify
  $cart = cart_get();
  $qtys = $_POST['qty'] ?? [];
  foreach ($qtys as $key => $q) {
    $q = max(0,(int)$q);
    if ($q === 0) unset($cart[$key]);
    elseif (isset($cart[$key])) $cart[$key]['qty'] = $q;
  }
  cart_set($cart);
  header('Location: ' . url_for('/cart'));
});

// Clear cart
$router->get('/cart/clear', function () {
  cart_set([]);
  header('Location: ' . url_for('/cart'));
});

/* ---------------- Checkout (guest) -> orders + order_lines ---------------- */

// Checkout (GET)
$router->get('/checkout', function () {
  $cart = cart_get();
  if (empty($cart)) { header('Location: ' . url_for('/menu')); return; }

  $tok = csrf_token();
  $form = "
    <h1>Checkout</h1>
    <form method='post' action='".url_for('/checkout')."'>
      ".csrf_field($tok)."
      <div class='row'>
        <div class='col'><label>Your name
          <input type='text' name='customer_name' required>
        </label></div>
        <div class='col'><label>WhatsApp (with country code)
          <input type='text' name='whatsapp' placeholder='+267…' required>
        </label></div>
      </div>
      <div class='row'><div class='col'><label>Notes (optional)
        <textarea name='note' rows='2' placeholder='Delivery info or special requests'></textarea>
      </label></div></div>
      <button type='submit'>Place order</button>
      <a class='btn secondary' href='".url_for('/cart')."'>Back to cart</a>
      <a class='btn secondary' href='".url_for('/menu')."'>Back to menu</a>
    </form>";
  render('Checkout', $form);
});

// Checkout (POST) -> create order + lines
$router->post('/checkout', function () {
  post_only(); // CSRF
  global $pdo;

  $cart = cart_get();
  if (empty($cart)) { header('Location: ' . url_for('/menu')); return; }

  $name = trim((string)($_POST['customer_name'] ?? ''));
  $wa   = trim((string)($_POST['whatsapp'] ?? ''));
  $note = trim((string)($_POST['note'] ?? ''));

  if ($name === '' || $wa === '') {
    render('Checkout error', "<p class='err'>Please provide your name and WhatsApp.</p><p><a href='".url_for('/checkout')."'>Back</a></p>");
    return;
  }

  try {
    $order_id = create_public_order($pdo, $name, $wa, array_values($cart), $note);
    // clear cart
    cart_set([]);
    // send email notification
    send_order_email($pdo, $order_id);
    render('Order placed', "<h1>Thank you!</h1><p>Your order #".(int)$order_id." has been received. We’ll WhatsApp you shortly.</p><p><a class='btn' href='".url_for('/menu')."'>Back to menu</a></p>");
  } catch (Throwable $e) {
    render('Checkout error', "<p class='err'>".h($e->getMessage())."</p><p><a href='".url_for('/checkout')."'>Back</a></p>");
    return;
  }
});

// ==============================
// Admin: Menu Items CRUD
// One row per recipe; sizes & prices handled at checkout
// ==============================
$router->get('/admin/menu', function () {
  require_admin();
  global $pdo;

  // Pull all menu items with recipe names
  $rows = $pdo->query("
    SELECT mi.id, mi.sort_order, mi.is_public, mi.is_active, mi.display_name, mi.photo_url,
           r.name AS recipe_name, r.id AS recipe_id
    FROM menu_items mi
    JOIN recipes r ON r.id = mi.recipe_id
    ORDER BY mi.sort_order, mi.id
  ")->fetchAll(PDO::FETCH_ASSOC);

  $btn = "<p><a class='btn' href='".url_for("/admin/menu/new")."'>Add menu item</a></p>";

  $tbl  = table_open();
  $tbl .= "<tr>
            <th class='left'>Recipe</th>
            <th class='left'>Display name</th>
            <th class='left'>Public?</th>
            <th class='left'>Active?</th>
            <th class='left'>Sort</th>
            <th>Photo</th>
            <th>Actions</th>
          </tr>";
  foreach ($rows as $r) {
    $photo = $r['photo_url'] ? "<img src='".h($r['photo_url'])."' alt='' style='height:40px;border-radius:6px'>" : "<span class='muted'>—</span>";
    $tbl .= "<tr>
      <td class='left'>".h($r['recipe_name'])."</td>
      <td class='left'>".h($r['display_name'])."</td>
      <td>".((int)$r['is_public'] ? 'Yes' : '<span class="muted">No</span>')."</td>
      <td>".((int)$r['is_active'] ? 'Yes' : '<span class="muted">No</span>')."</td>
      <td>".(int)$r['sort_order']."</td>
      <td class='center'>{$photo}</td>
      <td class='nowrap'>
        <a class='icon-btn edit' href='".url_for("/admin/menu/edit?id=".(int)$r['id'])."' title='Edit'>
          <svg class='icon'><use href='#i-edit'></use></svg><span class='sr-only'>Edit</span>
        </a>
        <form method='post' action='".url_for("/admin/menu/delete")."' style='display:inline'
              onsubmit='return confirm(\"Delete this menu item?\")'>
          ".csrf_field(csrf_token())."
          <input type='hidden' name='id' value='".(int)$r['id']."'>
          <button class='icon-btn danger' title='Delete'>
            <svg class='icon'><use href='#i-delete'></use></svg><span class='sr-only'>Delete</span>
          </button>
        </form>
      </td>
    </tr>";
  }
  $tbl .= "</table>";

  render('Menu Items', "<h1>Menu Items</h1>{$btn}{$tbl}{$btn}");
});

$router->get('/admin/menu/new', function () {
  require_admin();
  global $pdo;

  $tok = csrf_token();

  // Recipes for dropdown (you can filter if you only want some)
  $recipes = $pdo->query("SELECT id, name FROM recipes ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

  // Next sort order suggestion
  $nextSort = (int)$pdo->query("SELECT COALESCE(MAX(sort_order),0)+10 FROM menu_items")->fetchColumn();

  $opts = "";
  foreach ($recipes as $r) {
    $opts .= "<option value='".(int)$r['id']."' data-name=\"".h($r['name'])."\">".h($r['name'])."</option>";
  }

  $form = "
    <h1>New Menu Item</h1>
    <form method='post' action='".url_for("/admin/menu/save")."'>
      ".csrf_field($tok)."
      <div class='row'>
        <div class='col'><label>Recipe
          <select name='recipe_id' id='recipeSelect' required>{$opts}</select>
        </label></div>
        <div class='col'><label>Display name
          <input type='text' name='display_name' id='displayName' placeholder='Shown on menu'>
        </label></div>
      </div>

      <div class='row'>
        <div class='col' style='flex:1 1 100%'><label>Flavor story / blurb
          <textarea name='blurb' rows='3' placeholder='Short, enticing description'></textarea>
        </label></div>
      </div>

      <div class='row'>
        <div class='col'><label>Photo URL
          <input type='url' name='photo_url' placeholder='https://…'>
        </label></div>
        <div class='col'><label>Public?
          <select name='is_public'><option value='1' selected>Yes</option><option value='0'>No</option></select>
        </label></div>
        <div class='col'><label>Active?
          <select name='is_active'><option value='1' selected>Yes</option><option value='0'>No</option></select>
        </label></div>
        <div class='col'><label>Sort order
          <input type='number' name='sort_order' value='{$nextSort}' step='1'>
        </label></div>
      </div>

      <button>Save</button>
    </form>

    <script>
      (function(){
        var sel = document.getElementById('recipeSelect');
        var dn  = document.getElementById('displayName');
        function maybeFill(){
          if (!dn.value.trim()) {
            var opt = sel.options[sel.selectedIndex];
            if (opt) dn.value = opt.getAttribute('data-name') || '';
          }
        }
        if (sel && dn) {
          sel.addEventListener('change', maybeFill);
          maybeFill();
        }
      })();
    </script>
  ";

  render('New Menu Item', $form);
});

$router->post('/admin/menu/save', function () {
  require_admin(); post_only();
  global $pdo;

  $recipe_id    = (int)($_POST['recipe_id'] ?? 0);
  $display_name = trim((string)($_POST['display_name'] ?? ''));
  $blurb        = trim((string)($_POST['blurb'] ?? ''));
  $photo_url    = trim((string)($_POST['photo_url'] ?? ''));
  $is_public    = (int)($_POST['is_public'] ?? 1) ? 1 : 0;
  $is_active    = (int)($_POST['is_active'] ?? 1) ? 1 : 0;
  $sort_order   = (int)($_POST['sort_order'] ?? 0);

  if ($recipe_id <= 0) { render('Menu Item','<p class="err">Choose a recipe.</p>'); return; }

  // Derive display name from recipe if blank
  if ($display_name === '') {
    $st = $pdo->prepare("SELECT name FROM recipes WHERE id=?");
    $st->execute([$recipe_id]);
    $display_name = (string)($st->fetchColumn() ?? '');
  }
  if ($display_name === '') { render('Menu Item','<p class="err">Display name required.</p>'); return; }

  // Enforce one menu item per recipe
  $exists = $pdo->prepare("SELECT id FROM menu_items WHERE recipe_id=?");
  $exists->execute([$recipe_id]);
  $dup = (int)($exists->fetchColumn() ?? 0);
  if ($dup) {
    header('Location: '.url_for('/admin/menu/edit?id='.$dup));
    return;
  }

  $ins = $pdo->prepare("
    INSERT INTO menu_items (recipe_id, display_name, blurb, photo_url, is_public, is_active, sort_order)
    VALUES (?,?,?,?,?,?,?)
  ");
  $ins->execute([$recipe_id, $display_name, ($blurb!==''?$blurb:null), ($photo_url!==''?$photo_url:null), $is_public, $is_active, $sort_order]);

  header('Location: '.url_for('/admin/menu'));
});

$router->get('/admin/menu/edit', function () {
  require_admin();
  global $pdo;

  $id = (int)($_GET['id'] ?? 0);
  if ($id<=0) { render('Edit Menu Item','<p class="err">Bad id.</p>'); return; }

  $st = $pdo->prepare("
    SELECT mi.*, r.name AS recipe_name
    FROM menu_items mi
    JOIN recipes r ON r.id = mi.recipe_id
    WHERE mi.id=?
  ");
  $st->execute([$id]); $mi = $st->fetch(PDO::FETCH_ASSOC);
  if (!$mi) { render('Edit Menu Item','<p class="err">Not found.</p>'); return; }

  $tok = csrf_token();

  $form = "
    <h1>Edit Menu Item</h1>
    <form method='post' action='".url_for("/admin/menu/update")."'>
      ".csrf_field($tok)."
      <input type='hidden' name='id' value='".(int)$id."'>

      <div class='row'>
        <div class='col'><label>Recipe
          <input type='text' value='".h($mi['recipe_name'])."' disabled>
        </label></div>
        <div class='col'><label>Display name
          <input type='text' name='display_name' value=\"".h($mi['display_name'])."\" required>
        </label></div>
      </div>

      <div class='row'>
        <div class='col' style='flex:1 1 100%'><label>Flavor story / blurb
          <textarea name='blurb' rows='3'>".h((string)($mi['blurb'] ?? ''))."</textarea>
        </label></div>
      </div>

      <div class='row'>
        <div class='col'><label>Photo URL
          <input type='url' name='photo_url' value=\"".h((string)($mi['photo_url'] ?? ''))."\">
        </label></div>
        <div class='col'><label>Public?
          <select name='is_public'><option value='1' ".((int)$mi['is_public']?'selected':'').">Yes</option><option value='0' ".(!(int)$mi['is_public']?'selected':'').">No</option></select>
        </label></div>
        <div class='col'><label>Active?
          <select name='is_active'><option value='1' ".((int)$mi['is_active']?'selected':'').">Yes</option><option value='0' ".(!(int)$mi['is_active']?'selected':'').">No</option></select>
        </label></div>
        <div class='col'><label>Sort order
          <input type='number' name='sort_order' value='".(int)$mi['sort_order']."' step='1'>
        </label></div>
      </div>

      <button>Save changes</button>
    </form>
  ";

  render('Edit Menu Item', $form);
});

$router->post('/admin/menu/update', function () {
  require_admin(); post_only();
  global $pdo;

  $id           = (int)($_POST['id'] ?? 0);
  $display_name = trim((string)($_POST['display_name'] ?? ''));
  $blurb        = trim((string)($_POST['blurb'] ?? ''));
  $photo_url    = trim((string)($_POST['photo_url'] ?? ''));
  $is_public    = (int)($_POST['is_public'] ?? 1) ? 1 : 0;
  $is_active    = (int)($_POST['is_active'] ?? 1) ? 1 : 0;
  $sort_order   = (int)($_POST['sort_order'] ?? 0);

  if ($id<=0 || $display_name==='') { render('Menu Item','<p class="err">Bad input.</p>'); return; }

  $upd = $pdo->prepare("
    UPDATE menu_items
    SET display_name=?, blurb=?, photo_url=?, is_public=?, is_active=?, sort_order=?
    WHERE id=?
  ");
  $upd->execute([$display_name, ($blurb!==''?$blurb:null), ($photo_url!==''?$photo_url:null),
                 $is_public, $is_active, $sort_order, $id]);

  header('Location: '.url_for('/admin/menu'));
});

$router->post('/admin/menu/delete', function () {
  require_admin(); post_only();
  global $pdo;

  $id = (int)($_POST['id'] ?? 0);
  if ($id<=0) { render('Delete Menu Item','<p class="err">Bad id.</p>'); return; }

  $pdo->prepare("DELETE FROM menu_items WHERE id=?")->execute([$id]);

  header('Location: '.url_for('/admin/menu'));
});

$router->get('/admin/test-mail', function () {
  require_admin();
  $ok = graph_send_mail(['michael@raneyworld.com'], 'Graph test from LSH', "This is a test email via Graph at ".date('c'));
  if ($ok) {
    render('Mail test', '<p class="ok">Graph mail sent to michael@raneyworld.com</p>');
  } else {
    render('Mail test', '<p class="err">Graph mail failed. Check error_log for details.</p>');
  }
});
