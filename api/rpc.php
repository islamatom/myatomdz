<?php
// Les mêmes fonctions qu'avant sur Supabase (/rest/v1/rpc/<nom>), même réponses : le site et le panel ne changent pas.
require __DIR__ . '/lib.php';
cors();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only', 405);
$fn = preg_replace('/[^a-z_]/', '', (string)($_GET['fn'] ?? ''));
$b = body();

// ---------- Osen Express ----------
function osen(string $m, string $path, ?array $body = null, bool $raw = false): array {
  $h = ['Authorization: Bearer ' . secret('osen_token'), 'Accept: ' . ($raw ? 'application/pdf' : 'application/json'), 'Content-Type: application/json'];
  if ($id = secret('osen_api_id')) $h[] = 'X-Api-Id: ' . $id;
  $c = curl_init('https://backendmain.osenexpress.com' . $path);
  curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25]);
  if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
  $t = (string) curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
  if ($raw) return [$code >= 200 && $code < 300, $code, $t];
  $j = json_decode($t, true); return [$code >= 200 && $code < 300, $code, is_array($j) ? $j : ['message' => mb_substr($t, 0, 200)]];
}
function osen_geo(): array {   // wilayas + communes d'Osen, gardées 1 jour
  $f = sys_get_temp_dir() . '/atom_osen_geo.json';
  if (is_file($f) && filemtime($f) > time() - 86400 && ($g = json_decode((string) file_get_contents($f), true))) return $g;
  [$ok, , $g] = osen('GET', '/geo/provinces');
  if ($ok && isset($g[0]['municipalities'])) { @file_put_contents($f, json_encode($g)); return $g; }
  return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
}

function order_json(array $o): array {
  return ['id' => $o['id'], 'no' => $o['order_no'], 'date' => iso($o['created_at']), 'status' => $o['status'], 'changed' => iso($o['status_changed_at']),
    'name' => $o['name'], 'phone' => $o['phone'], 'phone2' => $o['phone2'], 'wilaya' => $o['wilaya'], 'commune' => $o['commune'], 'address' => $o['address'],
    'note' => $o['note'], 'items' => json_decode($o['items'], true) ?: [], 'ship' => $o['ship_type'], 'fee' => (int)$o['ship_fee'], 'device' => $o['device'],
    'renew' => (bool)$o['renew'], 'total' => (int)$o['total_da'], 'cur' => $o['currency'], 'email' => $o['email'], 'paid' => iso($o['paid_at']), 'mailed' => iso($o['mailed_at'] ?? null),
    'dhd' => $o['dhd_tracking'], 'dhd_status' => $o['dhd_status'],
    'relay_id' => $o['relay_id'] ?? null, 'relay' => $o['relay_txt'] ?? null, 'mr' => $o['mr_tracking'] ?? null, 'mr_label' => $o['mr_label'] ?? null];
}
function too_many(string $phone): bool {
  return (int) one("SELECT COUNT(*) c FROM site_orders WHERE phone = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL 1 HOUR)", [$phone])['c'] >= 3;
}
function insert_order(array $f): array {
  $f['id'] = uuid(); $f['order_no'] = next_order_no(); $f['created_at'] = now();
  $cols = array_keys($f);
  q('INSERT INTO site_orders (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($f));
  return $f;
}
function lines_from(array $items, string $table, string $priceCol): array {
  $lines = []; $sub = 0;
  foreach ($items as $it) {
    if (!is_array($it)) continue;
    $c = one("SELECT `key`, name, $priceCol p FROM $table WHERE `key` = ? AND active = 1", [(string)($it['key'] ?? '')]);
    if (!$c) continue;
    $qty = max(1, min(10, (int)($it['qty'] ?? 1)));
    $lines[] = ['key' => $c['key'], 'name' => $c['name'], 'qty' => $qty, 'price' => (int)$c['p']];
    $sub += (int)$c['p'] * $qty;
  }
  if (!$lines) fail('empty');
  return [$lines, $sub];
}
// wilayas déjà prises : Oran (31), Relizane (48) + chaque partenaire accepté
// pays ouverts à l'importation (liste choisie par ATOM, la même que sur le site)
const PT_COUNTRIES = ['FR','BE','DE','NL','LU','CH','IT','ES','PT','GB','IE','AT','DK','SE','NO','FI','PL','CZ','RO','GR','TR','TN','LY','EG','MR','SN','ML','NE','CI','CM','NG','GH','KE','ZA','SA','QA','KW','BH','OM','JO','LB','IQ','SY','PS','YE','CA','US','BR','AR','MX','RU','UA','AZ','KZ','CN','JP','KR','IN','PK','MY','ID','AU'];
// vérifie une demande partenaire / importation et renvoie la ligne prête à enregistrer
function pt_check(array $b): array {
  $imp = ($b['p_type'] ?? '') === 'import';
  $code = $imp ? strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($b['p_wil'] ?? '')), 0, 2)) : sprintf('%02d', (int)($b['p_wil'] ?? 0));
  $co = cut($b['p_co'] ?? '', 80);
  $first = cut($b['p_first'] ?? '', 60); $last = cut($b['p_last'] ?? '', 60);
  $email = cut($b['p_email'] ?? '', 120); $phone = preg_replace('/\D/', '', (string)($b['p_phone'] ?? '')); if ($imp) $phone = '+' . preg_replace('/^00/', '', $phone);
  $rc = cut($b['p_rc'] ?? '', 40); $msg = cut($b['p_msg'] ?? '', 1500);
  if ($imp ? !in_array($code, PT_COUNTRIES, true) : ((int)$code < 1 || (int)$code > 69)) fail('wilaya');
  if (!$imp && in_array($code, partner_taken(), true)) fail('taken');
  if ($imp && mb_strlen($co) < 2) fail('co');
  if (mb_strlen($first) < 2 || mb_strlen($last) < 2) fail('name');
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('email');
  if (!preg_match($imp ? '/^\+[0-9]{8,15}$/' : '/^0[2-7][0-9]{8}$/', $phone)) fail('phone');
  if (mb_strlen($rc) < ($imp ? 3 : 5)) fail('rc');
  if (mb_strlen($msg) < 80) fail('msg');
  return ['type' => $imp ? 'import' : 'dz', 'company' => $co, 'wil_code' => $code, 'wilaya' => cut($b['p_wilaya'] ?? $code, 60), 'first_name' => $first, 'last_name' => $last,
          'email' => $email, 'phone' => $phone, 'rc' => $rc, 'message' => $msg];
}
function partner_taken(): array {
  $t = ['31', '48'];
  try { foreach (q("SELECT DISTINCT wil_code FROM partner_requests WHERE status = 'accepted'")->fetchAll() as $r) $t[] = $r['wil_code']; } catch (Throwable $e) {}
  return array_values(array_unique($t));
}
function admin($code): void { if (panel_role($code) !== 'admin') out(false); }

switch ($fn) {

  // ---------- le site algérien envoie une commande ----------
  case 'submit_site_order': {
    $name = cut($b['p_name'] ?? '', 80); $phone = (string)($b['p_phone'] ?? '');
    if (mb_strlen($name) < 2) fail('name');
    if (!preg_match('/^0[2-7][0-9]{8}$/', $phone)) fail('phone');
    if (trim((string)($b['p_wilaya'] ?? '')) === '') fail('wilaya');
    if (too_many($phone)) fail('too many orders');
    [$lines, $sub] = lines_from((array)($b['p_items'] ?? []), 'site_catalog', 'price_da');
    $st = in_array($b['p_ship_type'] ?? null, ['home', 'office'], true) ? $b['p_ship_type'] : null;
    $fee = $st ? max(0, min(2500, (int)($b['p_ship_fee'] ?? 0))) : 0;
    $o = insert_order(['name' => $name, 'phone' => $phone, 'phone2' => cut($b['p_phone2'] ?? '', 16) ?: null,
      'wilaya' => cut($b['p_wilaya'], 60), 'commune' => cut($b['p_commune'] ?? '', 60), 'address' => cut($b['p_address'] ?? '', 200),
      'note' => cut($b['p_note'] ?? '', 300), 'items' => json_encode($lines, JSON_UNESCAPED_UNICODE), 'ship_type' => $st, 'ship_fee' => $fee,
      'device' => in_array($b['p_device'] ?? null, ['box', 'other'], true) ? $b['p_device'] : null, 'renew' => empty($b['p_renew']) ? 0 : 1,
      'total_da' => $sub + $fee, 'currency' => 'DA']);
    mail_new_order($o, '🇩🇿 Nouvelle commande du site');
    tg_order($o, '🇩🇿 NOUVELLE COMMANDE ALGÉRIE');
    out(['order_no' => $o['order_no'], 'total_da' => $o['total_da']]);
  }

  // ---------- portail Europe ----------
  case 'submit_eu_order': {
    $name = cut($b['p_name'] ?? '', 80); $ph = preg_replace('/[^0-9+]/', '', (string)($b['p_phone'] ?? ''));
    if (mb_strlen($name) < 2) fail('name');
    if (!preg_match('/^\+?[0-9]{8,15}$/', $ph)) fail('phone');
    if (trim((string)($b['p_country'] ?? '')) === '' || trim((string)($b['p_address'] ?? '')) === '') fail('address');
    $email = trim((string)($b['p_email'] ?? ''));
    $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? cut($email, 120) : null;   // obligatoire dans le formulaire
    if (too_many($ph)) fail('too many orders');
    [$lines, $sub] = lines_from((array)($b['p_items'] ?? []), 'site_catalog_eu', 'price_eur');
    $sv = setting('eu_ship'); $fee = is_numeric($sv) ? max(0, (int)$sv) : 0;
    $rid = strtoupper(trim((string)($b['p_relay_id'] ?? '')));
    if ($rid !== '' && !preg_match('/^[A-Z]{2}-[0-9A-Z]{1,10}$/', $rid)) fail('relay');   // obligatoire dans le formulaire
    if ($rid === '') $rid = null;
    $o = insert_order(['relay_id' => $rid, 'relay_txt' => cut($b['p_relay'] ?? '', 200),
      'name' => $name, 'phone' => mb_substr($ph, 0, 16), 'email' => $email, 'wilaya' => '🇪🇺 ' . cut($b['p_country'], 40),
      'commune' => cut($b['p_city'] ?? '', 60), 'address' => cut(trim(($b['p_zip'] ?? '') . ' ' . $b['p_address']), 200),
      'note' => '💳 Paiement en ligne' . ($email ? ' · ' . $email : ''), 'items' => json_encode($lines, JSON_UNESCAPED_UNICODE),
      'ship_type' => 'home', 'ship_fee' => $fee, 'total_da' => $sub + $fee, 'currency' => 'EUR']);
    out(['order_no' => $o['order_no'], 'total' => $o['total_da']]);
  }

  case 'track_site_event': {
    q("INSERT INTO site_events (at, visitor, event, item, source, device, lang) VALUES (UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?)",
      [cut($b['p_visitor'] ?? '', 40), cut($b['p_event'] ?? '', 20), cut($b['p_item'] ?? '', 40), cut($b['p_source'] ?? '', 40), cut($b['p_device'] ?? '', 10), cut($b['p_lang'] ?? '', 4)]);
    out(null);
  }

  // ---------- panel (patron 121204… ou Salima) ----------
  case 'panel_whoami': out(panel_role($b['p_code'] ?? '') ?? 'none');

  case 'panel_orders': {
    if (!panel_role($b['p_code'] ?? '')) out(['error' => 'bad code']);
    $rows = q("SELECT * FROM site_orders WHERE deleted = 0 ORDER BY created_at DESC LIMIT 3000")->fetchAll();
    out(array_map('order_json', $rows));
  }
  case 'panel_set_status': {
    if (!panel_role($b['p_code'] ?? '')) out(false);
    $st = (string)($b['p_status'] ?? '');
    if (!in_array($st, ['new', 'confirmed', 'postponed', 'noanswer', 'cancelled', 'delivered'], true)) fail('status');
    q("UPDATE site_orders SET status = ?, status_changed_at = UTC_TIMESTAMP(3) WHERE id = ?", [$st, (string)($b['p_id'] ?? '')]);
    // Europe payée marquée « Envoyée » → e-mail au client (une seule fois)
    if ($st === 'delivered') {
      $o = one("SELECT * FROM site_orders WHERE id = ?", [(string)($b['p_id'] ?? '')]);
      if ($o && is_eu($o) && $o['paid_at'] && $o['email'] && !$o['mailed_at'] && mail_shipped($o)) q("UPDATE site_orders SET mailed_at = UTC_TIMESTAMP(3) WHERE id = ?", [$o['id']]);
    }
    out(true);
  }
  case 'panel_set_fee': {
    if (!panel_role($b['p_code'] ?? '')) out(false);
    $f = max(0, min(100000, (int)($b['p_fee'] ?? 0)));
    q("UPDATE site_orders SET total_da = total_da - ship_fee + ?, ship_fee = ?, ship_type = COALESCE(ship_type, 'home') WHERE id = ?", [$f, $f, (string)($b['p_id'] ?? '')]);
    out(true);
  }
  case 'panel_delete': {
    admin($b['p_code'] ?? '');
    q("UPDATE site_orders SET deleted = 1 WHERE id = ?", [(string)($b['p_id'] ?? '')]);
    out(true);
  }
  case 'panel_change_code': {
    admin($b['p_code'] ?? '');
    $n = (string)($b['p_new'] ?? '');
    if (!preg_match('/^[0-9]{6}$/', $n)) out(false);
    $s = one("SELECT staff_hash FROM panel_settings WHERE id = 1");
    if ($s && $s['staff_hash'] && password_verify($n, $s['staff_hash'])) out(false);
    q("UPDATE panel_settings SET code_hash = ? WHERE id = 1", [password_hash($n, PASSWORD_BCRYPT)]);
    out(true);
  }
  case 'panel_set_staff_code': {
    admin($b['p_code'] ?? '');
    $n = (string)($b['p_new'] ?? '');
    if (!preg_match('/^[0-9]{6}$/', $n) || $n === (string)$b['p_code']) out(false);
    q("UPDATE panel_settings SET staff_hash = ? WHERE id = 1", [password_hash($n, PASSWORD_BCRYPT)]);
    out(true);
  }

  // ---------- catalogue Europe (🛒 dans le panel) ----------
  case 'panel_eu_list': {
    admin($b['p_code'] ?? '');
    $items = array_map(fn($c) => ['key' => $c['key'], 'slug' => $c['slug'], 'name' => $c['name'], 'price_eur' => (int)$c['price_eur'], 'descr' => $c['descr'],
      'specs' => json_decode($c['specs'] ?? '[]', true) ?: [], 'inbox' => json_decode($c['inbox'] ?? '[]', true) ?: [], 'imgs' => json_decode($c['imgs'] ?? '[]', true) ?: [],
      'sort_order' => (int)$c['sort_order'], 'active' => (bool)$c['active']], q("SELECT * FROM site_catalog_eu ORDER BY sort_order, `key`")->fetchAll());
    out(['ship' => setting('eu_ship'), 'items' => $items]);
  }
  case 'panel_eu_save': {
    admin($b['p_code'] ?? '');
    $k = (string)($b['p_key'] ?? ''); $nm = cut($b['p_name'] ?? '', 60);
    if (!preg_match('/^eu_[a-z0-9_]{1,40}$/', $k) || mb_strlen($nm) < 2) fail('bad');
    $j = fn($v) => json_encode(is_array($v) ? array_values($v) : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    q("INSERT INTO site_catalog_eu (`key`, slug, name, price_eur, descr, specs, inbox, imgs, active, sort_order) VALUES (?,?,?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE name = VALUES(name), price_eur = VALUES(price_eur), descr = VALUES(descr), specs = VALUES(specs), inbox = VALUES(inbox),
       imgs = VALUES(imgs), active = VALUES(active), sort_order = VALUES(sort_order), slug = COALESCE(slug, VALUES(slug))",
      [$k, substr($k, 3), $nm, max(0, min(100000, (int)($b['p_price'] ?? 0))), cut($b['p_descr'] ?? '', 160), $j($b['p_specs'] ?? []), $j($b['p_inbox'] ?? []),
       $j($b['p_imgs'] ?? []), ($b['p_active'] ?? true) ? 1 : 0, (int)($b['p_sort'] ?? 99)]);
    out(true);
  }
  case 'panel_eu_delete': {
    admin($b['p_code'] ?? '');
    q("DELETE FROM site_catalog_eu WHERE `key` = ?", [(string)($b['p_key'] ?? '')]);
    out(true);
  }
  case 'panel_img_add': {
    admin($b['p_code'] ?? '');
    $d = (string)($b['p_data'] ?? '');
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $d) || strlen($d) > 600000) fail('bad image');
    $id = uuid(); q("INSERT INTO site_img (id, data, created_at) VALUES (?, ?, UTC_TIMESTAMP())", [$id, $d]);
    out($id);
  }
  case 'panel_set_setting': {
    admin($b['p_code'] ?? '');
    if (($b['p_key'] ?? '') !== 'eu_ship') fail('bad');
    q("REPLACE INTO site_settings (k, val) VALUES ('eu_ship', ?)", [json_encode($b['p_val'] ?? null)]);
    out(true);
  }

  // ---------- clés privées (SumUp, Brevo, DHD) : le patron les colle lui-même, jamais relues ----------
  case 'panel_set_secret': {
    admin($b['p_code'] ?? '');
    $k = (string)($b['p_name'] ?? ''); $v = trim((string)($b['p_val'] ?? ''));
    if (in_array($k, ['smtp_user', 'notify_email', 'brevo_sender'], true)) $v = trim(preg_replace('/^mailto:/i', '', $v));
    if (!in_array($k, ['sumup_key', 'sumup_merchant', 'brevo_key', 'brevo_sender', 'notify_email', 'dhd_token', 'smtp_user', 'smtp_pass', 'mr_login', 'mr_password', 'mr_customer', 'telegram_token', 'team_emails', 'osen_token', 'osen_api_id', 'osen_shop'], true) || strlen($v) > 600) fail('bad');
    if ($v === '') q("DELETE FROM site_secrets WHERE k = ?", [$k]); else q("REPLACE INTO site_secrets (k, val) VALUES (?, ?)", [$k, $v]);
    // le code enseigne Mondial Relay sert aussi à la carte des Points Relais du site (pas secret)
    if ($k === 'mr_customer' && $v !== '') q("REPLACE INTO site_settings (k, val) VALUES ('mr_brand', ?)", [json_encode($v)]);
    out(true);
  }
  case 'panel_osen_check': {   // teste la clé Osen sans créer de colis ; ne renvoie aucun secret
    admin($b['p_code'] ?? ''); $t = secret('osen_token'); $id = secret('osen_api_id');
    if (!$t) out(['ok' => false, 'why' => 'no_token']);
    $res = [];
    foreach ([['POST', '/v1/users/auth/customers/validate-token', json_encode(['api_token' => $t])], ['GET', '/v1/orders?limit=1', null]] as [$m, $u, $body]) {
      $h = ['Authorization: Bearer ' . $t, 'Content-Type: application/json', 'Accept: application/json']; if ($id) $h[] = 'X-Api-Id: ' . $id;
      $c = curl_init('https://backendmain.osenexpress.com' . $u);
      curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
      if ($body) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
      $r = curl_exec($c); $res[] = ['u' => $u, 'code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => mb_substr(preg_replace('/osn_[A-Za-z0-9_\-]+/', 'osn_***', (string)$r), 0, 300)]; curl_close($c);
    }
    out(['ok' => true, 'shop' => (bool) secret('osen_shop'), 'apiid' => (bool) $id, 'res' => $res]);
  }

  case 'panel_osen_variants': {   // le stock gardé chez Osen (noms + quantités, rien de secret)
    if (!panel_role($b['p_code'] ?? '')) out(false);
    if (!secret('osen_token')) fail('osen_not_configured', 503);
    [$ok, $c, $j] = osen('GET', '/v1/products/variants');
    if (!$ok) fail('osen_' . $c);
    $L = $j['data'] ?? (array_is_list($j) ? $j : []);
    out(array_map(fn($v) => ['id' => $v['id'] ?? '', 'name' => $v['name'] ?? '', 'product' => $v['baseProduct']['name'] ?? '', 'sku' => $v['sku'] ?? null, 'stock' => (int)($v['currentQuantity'] ?? 0) - (int)($v['outstandingQuantity'] ?? 0), 'price' => $v['price'] ?? null], $L));
  }

  // ---------- 🚚 Osen Express : envoi du colis, suivi, étiquette, annulation ----------
  case 'panel_osen_send': case 'panel_osen_cancel': case 'panel_osen_label': case 'panel_osen_sync': {
    if (!panel_role($b['p_code'] ?? '')) out(false);
    if (!secret('osen_token')) fail('osen_not_configured', 503);
    if ($fn === 'panel_osen_sync') {   // met à jour le statut de tous les colis Osen en route (appelé à l'ouverture du panel)
      $rows = q("SELECT id, dhd_tracking, dhd_status, status FROM site_orders WHERE deleted = 0 AND dhd_tracking LIKE 'OSEN-%' AND (dhd_status IS NULL OR dhd_status NOT IN ('SETTLED','CANCELED','RETURN_COLLECTED','EXCHANGE_RETURNED')) ORDER BY created_at DESC LIMIT 100")->fetchAll();
      if (!$rows) out(['changed' => 0]);
      $qs = implode('&', array_map(fn($r) => 'trackingId[]=' . rawurlencode($r['dhd_tracking']), $rows));
      [$ok, $c, $j] = osen('GET', '/v1/orders?' . $qs);
      if (!$ok) fail('osen_' . $c);
      $n = 0; $by = []; foreach (($j['data'] ?? []) as $x) $by[$x['trackingId'] ?? ''] = (string)($x['status'] ?? '');
      foreach ($rows as $r) { $st = $by[$r['dhd_tracking']] ?? ''; if ($st === '' || $st === $r['dhd_status']) continue; $n++;
        q("UPDATE site_orders SET dhd_status = ? WHERE id = ?", [$st, $r['id']]);
        if (in_array($st, ['DELIVERED', 'PAID', 'SETTLED'], true) && $r['status'] !== 'delivered') q("UPDATE site_orders SET status = 'delivered', status_changed_at = UTC_TIMESTAMP(3) WHERE id = ?", [$r['id']]); }
      out(['changed' => $n]);
    }
    $o = one("SELECT * FROM site_orders WHERE id = ? AND deleted = 0", [(string)($b['p_id'] ?? '')]);
    if (!$o || is_eu($o)) fail('not_found', 404);
    $tr = (string)($o['dhd_tracking'] ?? ''); $isOsen = strncmp($tr, 'OSEN-', 5) === 0;
    if ($fn === 'panel_osen_label') {
      if (!$isOsen) fail('no_parcel');
      [$ok, $c, $raw] = osen('GET', '/orders/order-slips-pdf?orderIds[]=' . rawurlencode($tr), null, true);
      if (!$ok || strncmp($raw, '%PDF', 4) !== 0) fail('osen_' . $c);
      out(['pdf' => base64_encode($raw), 'tracking' => $tr]);
    }
    if ($fn === 'panel_osen_cancel') {
      if (!$isOsen) fail('no_parcel');
      [$ok, $c, $j] = osen('PATCH', '/v1/orders/' . rawurlencode($tr) . '/cancel');
      if (!$ok) fail($c === 403 ? 'Trop tard : le colis est déjà parti en livraison.' : 'osen_' . $c . ' ' . json_encode($j['message'] ?? '', JSON_UNESCAPED_UNICODE));
      q("UPDATE site_orders SET dhd_status = 'CANCELED' WHERE id = ?", [$o['id']]);
      out(['ok' => true]);
    }
    // envoi
    if ($o['status'] !== 'confirmed') fail('Confirme d’abord la commande avec le client.');
    if ($isOsen && $o['dhd_status'] !== 'CANCELED') out(['tracking' => $tr, 'status' => $o['dhd_status']]);
    $muni = (int)($b['p_muni'] ?? 0); $wc = (int) preg_replace('/\D.*$/', '', (string)$o['wilaya']);
    $prov = null; foreach (osen_geo() as $p) if ((int)$p['code'] === $wc) $prov = $p;
    if (!$prov) fail('Wilaya pas desservie par Osen.');
    if (!$muni) {
      $nz = fn($s) => preg_replace('/[^a-z]/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$s)));
      $want = $nz($o['commune']); $best = 0; $bestP = 0;
      foreach ($prov['municipalities'] as $m) { $h = $nz($m['name_latin']); if ($h === $want) { $muni = (int)$m['id']; break; }
        similar_text($want, $h, $pc); if ($pc > $bestP) { $bestP = $pc; $best = (int)$m['id']; } }
      if (!$muni && $bestP >= 85) $muni = $best;
      if (!$muni) out(['need' => 'commune', 'list' => array_map(fn($m) => ['id' => (int)$m['id'], 'name' => $m['name_latin']], $prov['municipalities'])]);
    }
    $items = json_decode($o['items'], true) ?: [];
    $desc = mb_substr(implode(', ', array_map(fn($i) => ($i['qty'] ?? 1) . '× ' . ($i['name'] ?? ''), $items)) ?: 'ATOM', 0, 180);
    $amount = (int)(ceil(((int)$o['total_da']) / 10) * 10);
    $body = ['target' => ['fullName' => mb_substr($o['name'], 0, 80), 'phoneNumberPrimary' => $o['phone'], 'phoneNumberSecondary' => $o['phone2'] ?: null,
        'address' => mb_substr(trim(($o['address'] ?: '') . ' ' . $o['commune']), 0, 200), 'municipality' => ['id' => $muni]],
      'parcel' => ['description' => $desc, 'refrenceId' => $o['order_no'], 'note' => $o['note'] ? mb_substr($o['note'], 0, 200) : null, 'fragile' => true, 'openable' => true],
      'operation' => ['deliveryType' => $o['ship_type'] === 'office' ? 'STOPDESK' : 'DOORSTEP'],
      'cashCollection' => ['totalPostTarget' => $amount]];
    [$ok, $c, $j] = osen('POST', '/v1/orders?validated=true', $body);
    if (!$ok || empty($j['trackingId'])) fail('Osen a refusé : ' . mb_substr(json_encode($j['message'] ?? $j, JSON_UNESCAPED_UNICODE), 0, 200));
    q("UPDATE site_orders SET dhd_tracking = ?, dhd_status = ? WHERE id = ?", [$j['trackingId'], (string)($j['status'] ?? 'PLACED'), $o['id']]);
    out(['tracking' => $j['trackingId'], 'status' => $j['status'] ?? 'PLACED', 'cash' => $amount]);
  }

  case 'panel_secrets_status': {   // dit seulement quelles clés sont remplies, jamais leur valeur
    admin($b['p_code'] ?? '');
    out(array_column(q("SELECT k FROM site_secrets")->fetchAll(), 'k'));
  }
  // ---------- v9.58 : « Devenir partenaire ATOM » (une wilaya = un partenaire) ----------
  case 'partner_taken': out(partner_taken());

  // enregistre la demande (panel 🤝) — sans e-mail ; l'e-mail part seulement si le candidat choisit « Envoyer par e-mail »
  case 'submit_partner': {
    $r = pt_check($b);
    try {
      if ((int)one("SELECT COUNT(*) c FROM partner_requests WHERE phone = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL 1 DAY)", [$r['phone']])['c'] >= 3) fail('too many');
      $r = ['id' => uuid(), 'created_at' => now()] + $r + ['status' => 'new'];
      q('INSERT INTO partner_requests (`' . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')', array_values($r));
    } catch (PDOException $e) { /* table pas encore créée : la demande part quand même par e-mail / WhatsApp */ }
    out(['ok' => true]);
  }
  // « Envoyer par e-mail » : la demande part directement sur l'adresse du patron (panel 🔑) + accusé de réception au candidat
  case 'partner_mail': {
    $r = pt_check($b); $imp = $r['type'] === 'import';
    $f = sys_get_temp_dir() . '/ptm_' . md5(($_SERVER['REMOTE_ADDR'] ?? '') . date('Ymd'));
    $n = (int)@file_get_contents($f); if ($n >= 5) fail('too many'); @file_put_contents($f, (string)($n + 1));
    $tos = alert_recipients(); if (!$tos) fail('no mail', 503);
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#111"><h2 style="margin:0 0 8px">' . ($imp ? '🌍 Nouvelle demande d’importation' : '🤝 Nouvelle demande de partenaire') . '</h2>'
      . '<p style="font-size:18px"><b>' . ($imp ? '' : '📍 ') . h($r['wilaya']) . '</b></p>'
      . '<p><b>' . h($r['last_name'] . ' ' . $r['first_name']) . '</b><br>📞 ' . h($r['phone']) . '<br>✉️ ' . h($r['email']) . ($r['company'] ? '<br>🏢 ' . h($r['company']) : '') . '<br>🧾 ' . ($imp ? 'N° société' : 'Registre du commerce') . ' : ' . h($r['rc']) . '</p>'
      . '<p style="padding:12px;border-left:4px solid #3d63d8;background:#f3f6ff;white-space:pre-wrap">' . h($r['message']) . '</p>'
      . '<p><a href="mailto:' . h($r['email']) . '">Répondre par e-mail</a> · <a href="https://wa.me/' . ($imp ? substr($r['phone'], 1) : '213' . substr($r['phone'], 1)) . '">Répondre sur WhatsApp</a> · <a href="https://atomdz.com">Ouvrir le panel</a></p></div>';
    $ok = false;
    foreach ($tos as $to) $ok = send_mail($to, 'Atom', ($imp ? '🌍 Importation ' : '🤝 Partenaire ') . $r['wilaya'] . ' — ' . $r['last_name'] . ' ' . $r['first_name'], $html) || $ok;
    if (!$ok) fail('mail', 502);
    send_mail($r['email'], $r['first_name'] . ' ' . $r['last_name'], $imp ? 'ATOM — demande d’importation reçue' : 'ATOM — demande de partenariat reçue',
      '<div style="font-family:Arial,sans-serif;font-size:15px;color:#111"><h2 style="margin:0 0 8px">Merci ' . h($r['first_name']) . ' 🤝</h2>'
      . '<p>Nous avons bien reçu votre demande ' . ($imp ? 'd’importation des produits ATOM (' : 'pour devenir <b>partenaire officiel ATOM</b> (') . h($r['wilaya']) . ').</p>'
      . '<p>Votre dossier va être étudié avec attention. Si votre profil est retenu, nous vous contacterons.</p><p>— L\'équipe ATOM · <a href="https://atomdz.com">atomdz.com</a></p></div>');
    out(['ok' => true]);
  }
  // relie les téléphones qui ont écrit /start au bot Telegram (Salima, Atom…)
  case 'panel_tg_link': {
    admin($b['p_code'] ?? '');
    $tok = secret('telegram_token'); if (!$tok) fail('no token');
    $ch = curl_init('https://api.telegram.org/bot' . $tok . '/getUpdates'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $u = json_decode((string)curl_exec($ch), true); curl_close($ch);
    if (!($u['ok'] ?? false)) fail('bad token');
    $chats = array_filter(array_map('trim', explode(',', secret('telegram_chats')))); $names = [];
    foreach ($u['result'] ?? [] as $m) { $c = $m['message']['chat'] ?? null; if (!$c) continue; $chats[] = (string)$c['id']; $names[(string)$c['id']] = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) ?: ($c['title'] ?? $c['id']); }
    $chats = array_values(array_unique($chats));
    q("REPLACE INTO site_secrets (k, val) VALUES ('telegram_chats', ?)", [implode(',', $chats)]);
    $ok = []; foreach ($chats as $c) { $ok[] = $names[$c] ?? ('#' . substr($c, -4)); }
    tg_send("✅ <b>Atom Gestion</b>\nCe téléphone recevra maintenant chaque nouvelle commande 🔴 avec un son.");
    out(['linked' => $ok]);
  }
  case 'panel_partners': {
    admin($b['p_code'] ?? '');
    $rows = q("SELECT * FROM partner_requests WHERE status <> 'deleted' ORDER BY created_at DESC LIMIT 500")->fetchAll();
    out(array_map(fn($r) => ['id' => $r['id'], 'date' => iso($r['created_at']), 'type' => $r['type'] ?? 'dz', 'co' => $r['company'] ?? '', 'code' => $r['wil_code'], 'wilaya' => $r['wilaya'], 'first' => $r['first_name'], 'last' => $r['last_name'],
      'email' => $r['email'], 'phone' => $r['phone'], 'rc' => $r['rc'], 'msg' => $r['message'], 'status' => $r['status']], $rows));
  }
  case 'panel_partner_set': {
    admin($b['p_code'] ?? '');
    $st = (string)($b['p_status'] ?? '');
    if (!in_array($st, ['new', 'accepted', 'refused', 'deleted'], true)) fail('status');
    q("UPDATE partner_requests SET status = ? WHERE id = ?", [$st, (string)($b['p_id'] ?? '')]);
    out(true);
  }
}
fail('unknown function', 404);
