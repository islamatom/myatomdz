<?php
// MyAtomDZ — serveur Hostinger (remplace Supabase). Les secrets sont dans ../atomdz-config.php (hors du site, jamais sur GitHub).
declare(strict_types=1);
$cfgFile = dirname($_SERVER['DOCUMENT_ROOT']) . '/atomdz-config.php';
if (!is_file($cfgFile)) $cfgFile = '/home/u124088486/atomdz-config.php';
if (!is_file($cfgFile)) { http_response_code(503); echo json_encode(['message' => 'not configured']); exit; }
$CFG = require $cfgFile;

function cors(): void {
  $o = $_SERVER['HTTP_ORIGIN'] ?? '';
  $ok = ['https://atomdz.com', 'https://www.atomdz.com', 'https://atom-gestion.pages.dev', 'https://brown-yak-780163.hostingersite.com', 'https://myatom.dz', 'https://www.myatom.dz'];
  // tout se fait avec le code du panel (pas de cookies) : on accepte toutes les origines (Gestion peut avoir son propre domaine)
  header('Access-Control-Allow-Origin: ' . ($o !== '' ? $o : '*')); header('Vary: Origin');
  header('Access-Control-Allow-Headers: authorization, apikey, content-type, x-client-info, prefer');
  header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
}
function out($data, int $code = 200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function fail(string $msg, int $code = 400): void { out(['message' => $msg, 'error' => $msg], $code); }
function body(): array { $j = json_decode(file_get_contents('php://input') ?: '{}', true); return is_array($j) ? $j : []; }
function db(): PDO {
  static $pdo = null; global $CFG;
  if (!$pdo) {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $CFG['db_name'] . ';charset=utf8mb4', $CFG['db_user'], $CFG['db_pass'],
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
  }
  return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function one(string $sql, array $p = []) { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function uuid(): string { $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
function iso(?string $dt): ?string { return $dt ? gmdate('Y-m-d\TH:i:s', strtotime($dt . ' UTC')) . 'Z' : null; }
function now(): string { return gmdate('Y-m-d H:i:s'); }
function cut($s, int $n): string { return mb_substr(trim((string)($s ?? '')), 0, $n); }

// rôle du code du panel : 'admin' (patron), 'staff' (Salima) ou null ; 10 essais ratés = bloqué 15 min
function panel_role($code): ?string {
  $bad = (int) one("SELECT COUNT(*) c FROM panel_attempts WHERE ok = 0 AND at > (UTC_TIMESTAMP() - INTERVAL 15 MINUTE)")['c'];
  if ($bad >= 10) return null;
  $s = one("SELECT code_hash, staff_hash FROM panel_settings WHERE id = 1");
  $c = (string)($code ?? ''); $r = null;
  if ($s && $c !== '' && password_verify($c, $s['code_hash'])) $r = 'admin';
  elseif ($s && $c !== '' && $s['staff_hash'] && password_verify($c, $s['staff_hash'])) $r = 'staff';
  q("INSERT INTO panel_attempts (at, ok) VALUES (UTC_TIMESTAMP(), ?)", [$r ? 1 : 0]);
  if (random_int(1, 50) === 1) q("DELETE FROM panel_attempts WHERE at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)");
  return $r;
}
function is_eu(array $o): bool { return ($o['currency'] ?? '') === 'EUR' || str_starts_with((string)($o['wilaya'] ?? ''), '🇪🇺'); }
function next_order_no(): string {
  q("UPDATE counters SET val = LAST_INSERT_ID(val + 1) WHERE name = 'order_no'");
  return 'AT-' . db()->lastInsertId();
}
function setting(string $k) { $r = one("SELECT val FROM site_settings WHERE k = ?", [$k]); return $r ? json_decode($r['val'], true) : null; }
// clé privée : d'abord celle collée dans le panel (table site_secrets), sinon celle du fichier de config
function secret(string $k): string { global $CFG; $r = one("SELECT val FROM site_secrets WHERE k = ?", [$k]); $v = $r ? (string)$r['val'] : (string)($CFG[$k] ?? '');
  // une adresse copiée depuis un lien arrive parfois en « mailto:info@… » : on garde seulement l'adresse
  if (in_array($k, ['smtp_user', 'notify_email', 'brevo_sender'], true)) $v = trim(preg_replace('/^\s*mailto:/i', '', $v));
  return $v; }

// e-mail : par Brevo si la clé est collée sur /cles/, sinon par le serveur Hostinger. Ne bloque jamais rien.
function send_mail(string $to, string $toName, string $subject, string $html): bool {
  if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  // 1) adresse pro Hostinger (ex. commande@atomdz.com) : SMTP
  $su = secret('smtp_user'); $sp = secret('smtp_pass');
  if ($su && $sp) return smtp_send($su, $sp, $to, $toName, $subject, $html);
  $bk = secret('brevo_key'); $from = secret('brevo_sender') ?: 'info@atomdz.com';
  if ($bk) {
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
      CURLOPT_HTTPHEADER => ['api-key: ' . $bk, 'Content-Type: application/json', 'Accept: application/json'],
      CURLOPT_POSTFIELDS => json_encode(['sender' => ['name' => 'ATOM', 'email' => $from], 'to' => [['email' => $to, 'name' => $toName]],
        'replyTo' => ['email' => $from], 'subject' => $subject, 'htmlContent' => $html], JSON_UNESCAPED_UNICODE)]);
    curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $c >= 200 && $c < 300;
  }
  $h = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: ATOM <$from>\r\nReply-To: $from\r\n";
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, $h, '-f' . $from);
}
function h($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
// e-mail au client Europe : « votre colis est parti »
function mail_shipped(array $o): bool {
  $items = implode('', array_map(fn($i) => '<li>' . (int)$i['qty'] . ' × ' . h($i['name']) . '</li>', json_decode($o['items'], true) ?: []));
  $first = h(explode(' ', trim((string)$o['name']))[0]);
  $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#111;max-width:560px;margin:auto">'
    . '<div style="background:#2c4fbf;color:#fff;padding:18px 20px;border-radius:14px 14px 0 0"><b style="font-size:20px">AT✻M</b></div>'
    . '<div style="border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 14px 14px">'
    . '<h2 style="margin:0 0 12px">📦 Votre colis est en route !</h2><p>Bonjour ' . $first . ',</p>'
    . '<p>Bonne nouvelle : votre commande <b>' . h($o['order_no']) . '</b> vient de partir. Vous la recevrez dans <b>2 à 3 jours</b>.</p>'
    . '<ul>' . $items . '</ul><p>Adresse de livraison : ' . h($o['address']) . ', ' . h($o['commune']) . ' (' . h(preg_replace('/^🇪🇺\s*/u', '', (string)$o['wilaya'])) . ')</p>'
    . (!empty($o['mr_tracking']) ? '<p style="margin:16px 0"><a href="https://www.mondialrelay.be/fr-be/suivi-de-colis/?numeroExpedition=' . h($o['mr_tracking']) . '" style="background:#2c4fbf;color:#fff;padding:12px 18px;border-radius:10px;text-decoration:none;font-weight:bold">📍 Suivre mon colis (n° ' . h($o['mr_tracking']) . ')</a></p>' : '')
    . (!empty($o['relay_txt']) ? '<p>📍 Point Relais : <b>' . h($o['relay_txt']) . '</b></p>' : '')
    . '<p>Une question ? Écrivez-nous sur WhatsApp : <a href="https://wa.me/213540290775">+213 540 29 07 75</a></p>'
    . '<p style="color:#666;font-size:13px">Merci pour votre confiance — ATOM · atomdz.com/eu</p></div></div>';
  return send_mail((string)$o['email'], (string)$o['name'], '📦 Votre commande ' . $o['order_no'] . ' est en route', $html);
}

// envoi SMTP par la boîte pro Hostinger (smtp.hostinger.com, port 465 SSL)
function smtp_send(string $user, string $pass, string $to, string $toName, string $subject, string $html): bool {
  $fp = @stream_socket_client('ssl://smtp.hostinger.com:465', $en, $es, 15);
  if (!$fp) return false;
  stream_set_timeout($fp, 15);
  $read = function () use ($fp) { $r = ''; while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; } return $r; };
  $cmd = function (string $c, string $ok) use ($fp, $read) { fwrite($fp, $c . "\r\n"); $r = $read(); return strncmp($r, $ok, 3) === 0; };
  $enc = fn($t) => '=?UTF-8?B?' . base64_encode($t) . '?=';
  $okAll = strncmp($read(), '220', 3) === 0
    && $cmd('EHLO atomdz.com', '250') && $cmd('AUTH LOGIN', '334') && $cmd(base64_encode($user), '334') && $cmd(base64_encode($pass), '235')
    && $cmd("MAIL FROM:<$user>", '250') && $cmd("RCPT TO:<$to>", '250') && $cmd('DATA', '354');
  if ($okAll) {
    $msg = 'From: ' . $enc('ATOM') . " <$user>\r\nTo: " . $enc($toName) . " <$to>\r\nReply-To: $user\r\nSubject: " . $enc($subject)
      . "\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . '@' . substr(strrchr($user, '@'), 1) . ">\r\nMIME-Version: 1.0\r\n"
      . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n.";
    $okAll = $cmd($msg, '250');
  }
  @fwrite($fp, "QUIT\r\n"); fclose($fp);
  return $okAll;
}

// e-mail au client Europe : « commande reçue et payée »
function mail_paid(array $o): bool {
  $items = implode('', array_map(fn($i) => '<li>' . (int)$i['qty'] . ' × ' . h($i['name']) . ' — ' . (int)$i['price'] . ' €</li>', json_decode($o['items'], true) ?: []));
  $first = h(explode(' ', trim((string)$o['name']))[0]);
  $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#111;max-width:560px;margin:auto">'
    . '<div style="background:#2c4fbf;color:#fff;padding:18px 20px;border-radius:14px 14px 0 0"><b style="font-size:20px">AT✻M</b></div>'
    . '<div style="border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 14px 14px">'
    . '<h2 style="margin:0 0 12px">✅ Merci, votre commande est confirmée !</h2><p>Bonjour ' . $first . ',</p>'
    . '<p>Nous avons bien reçu votre paiement pour la commande <b>' . h($o['order_no']) . '</b>.</p><ul>' . $items . '</ul>'
    . ($o['ship_fee'] ? '<p>Livraison : ' . (int)$o['ship_fee'] . ' €</p>' : '') . '<p><b>Total payé : ' . (int)$o['total_da'] . ' € TVA comprise</b></p>'
    . '<p>Nous préparons votre colis. Vous recevrez un e-mail dès qu\'il part ; ensuite la livraison prend <b>2 à 3 jours</b>.</p>'
    . '<p>Une question ? Répondez à cet e-mail ou écrivez-nous sur WhatsApp : <a href="https://wa.me/213540290775">+213 540 29 07 75</a></p>'
    . '<p style="color:#666;font-size:13px">ATOM · atomdz.com/eu</p></div></div>';
  return send_mail((string)$o['email'], (string)$o['name'], '✅ Commande ' . $o['order_no'] . ' confirmée — merci !', $html);
}

// alerte « nouvelle commande » pour Atom : sur l'adresse pro (info@…) ET sur son e-mail perso
function alert_recipients(): array { return array_values(array_unique(array_filter([secret('smtp_user'), secret('notify_email')], fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)))); }
// e-mails de commandes : le patron + l'équipe (Salima…)
function order_recipients(): array { return array_values(array_unique(array_merge(alert_recipients(), array_filter(array_map('trim', explode(',', preg_replace('/mailto:/i', '', secret('team_emails')))), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))))); }
// ---------- e-mail de commande pour Atom (et l'équipe) : photos des produits + tous les détails ----------
function order_mail_html(array $o, string $title, string $extra = ''): string {
  $eu = is_eu($o); $cur = $eu ? ' €' : ' DA'; $n = fn($v) => number_format((int)$v, 0, ',', ' ') . $cur;
  $lines = json_decode((string)$o['items'], true) ?: []; $sub = 0;
  $rows = '';
  foreach ($lines as $i) {
    $k = (string)($i['key'] ?? ''); $img = str_starts_with($k, 'promax') ? 'promax' : $k;
    $q = (int)$i['qty']; $pu = (int)$i['price']; $sub += $q * $pu;
    $rows .= '<tr><td style="padding:10px 0;border-bottom:1px solid #eee;width:84px"><img src="https://atomdz.com/img/mail/' . h($img) . '.jpg" width="72" height="72" alt="" style="display:block;border-radius:10px;border:1px solid #eee;object-fit:cover"></td>'
      . '<td style="padding:10px 8px;border-bottom:1px solid #eee"><b style="font-size:15px">' . h($i['name']) . '</b><br><span style="color:#666;font-size:13px">' . $q . ' × ' . $n($pu) . '</span></td>'
      . '<td style="padding:10px 0;border-bottom:1px solid #eee;text-align:right;white-space:nowrap"><b>' . $n($q * $pu) . '</b></td></tr>';
  }
  $fee = (int)($o['ship_fee'] ?? 0);
  $ship = $eu ? 'Mondial Relay — Point Relais' : (($o['ship_type'] ?? '') === 'office' ? 'Bureau / Stop Desk' : (($o['ship_type'] ?? '') === 'home' ? 'À domicile' : ''));
  $phone = (string)$o['phone']; $wa = $eu ? preg_replace('/\D/', '', $phone) : '213' . substr(preg_replace('/\D/', '', $phone), 1);
  $place = preg_replace('/^🇪🇺\s*/u', '', (string)$o['wilaya']);
  $when = $o['created_at'] ?? ''; try { $when = (new DateTime((string)$when . ' UTC'))->setTimezone(new DateTimeZone($eu ? 'Europe/Brussels' : 'Africa/Algiers'))->format('d/m/Y à H:i'); } catch (Throwable $e) {}
  $row = fn($l, $v) => $v === '' || $v === null ? '' : '<tr><td style="padding:5px 0;color:#666;width:130px;vertical-align:top">' . $l . '</td><td style="padding:5px 0"><b>' . $v . '</b></td></tr>';
  $paid = $eu ? (!empty($o['paid_at']) ? '<span style="background:#e7f8ee;color:#167a4e;padding:4px 10px;border-radius:20px;font-size:13px;font-weight:bold">💳 Payée en ligne</span>' : '<span style="background:#fff4e0;color:#a35b00;padding:4px 10px;border-radius:20px;font-size:13px;font-weight:bold">⏳ Paiement pas encore fini</span>') : '<span style="background:#eef3ff;color:#2c4fbf;padding:4px 10px;border-radius:20px;font-size:13px;font-weight:bold">💵 Paiement à la livraison</span>';
  $btn = fn($href, $txt, $bg) => '<a href="' . h($href) . '" style="display:inline-block;margin:4px 6px 4px 0;background:' . $bg . ';color:#fff;padding:10px 14px;border-radius:10px;text-decoration:none;font-weight:bold;font-size:14px">' . $txt . '</a>';
  return '<div style="font-family:Arial,sans-serif;font-size:15px;color:#111;max-width:600px;margin:auto">'
    . '<div style="background:' . ($eu ? '#2c4fbf' : '#0b8a5a') . ';color:#fff;padding:18px 20px;border-radius:14px 14px 0 0"><b style="font-size:20px">' . h($title) . '</b><br><span style="opacity:.9">' . h($o['order_no']) . ' · ' . h($when) . '</span></div>'
    . '<div style="border:1px solid #e5e7eb;border-top:0;padding:18px 20px;border-radius:0 0 14px 14px">' . $extra
    . '<p style="margin:0 0 12px">' . $paid . '</p>'
    . '<h3 style="margin:14px 0 4px;font-size:16px">🛒 Produits</h3><table width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse">' . $rows . '</table>'
    . '<table width="100%" cellspacing="0" cellpadding="0" style="margin-top:8px">'
    . '<tr><td style="padding:4px 0;color:#666">Sous-total</td><td style="text-align:right">' . $n($sub) . '</td></tr>'
    . ($ship ? '<tr><td style="padding:4px 0;color:#666">Livraison (' . h($ship) . ')</td><td style="text-align:right">' . ($fee ? $n($fee) : 'Gratuite') . '</td></tr>' : '<tr><td style="padding:4px 0;color:#666">Livraison</td><td style="text-align:right">Pas de colis (abonnement)</td></tr>')
    . '<tr><td style="padding:8px 0;font-size:18px"><b>Total</b></td><td style="text-align:right;font-size:20px"><b>' . $n($o['total_da']) . '</b>' . ($eu ? ' <span style="color:#666;font-size:12px">TVA comprise</span>' : '') . '</td></tr></table>'
    . '<h3 style="margin:16px 0 4px;font-size:16px">👤 Client</h3><table cellspacing="0" cellpadding="0">'
    . $row('Nom', h($o['name'])) . $row('Téléphone', h($phone)) . $row('2e téléphone', h((string)($o['phone2'] ?? ''))) . $row('E-mail', h((string)($o['email'] ?? '')))
    . '</table>'
    . '<h3 style="margin:16px 0 4px;font-size:16px">📍 Livraison</h3><table cellspacing="0" cellpadding="0">'
    . $row($eu ? 'Pays' : 'Wilaya', h($place)) . $row($eu ? 'Ville' : 'Commune', h((string)($o['commune'] ?? ''))) . $row('Adresse', h((string)($o['address'] ?? '')))
    . $row('Point Relais', h((string)($o['relay_txt'] ?? ''))) . $row('Appareil', h((string)($o['device'] ?? ''))) . $row('Renouvellement', !empty($o['renew']) ? 'Oui' : '')
    . $row('Note', h((string)($o['note'] ?? '')))
    . '</table>'
    . '<div style="margin-top:16px">' . $btn('tel:' . $phone, '📞 Appeler', '#111') . $btn('https://wa.me/' . $wa, '💬 WhatsApp', '#1fa855') . $btn('https://atom-gestion.pages.dev', '📋 Atom Gestion', '#2c4fbf') . '</div>'
    . '</div></div>';
}
function mail_new_order(array $o, string $title): void {
  $html = order_mail_html($o, $title);
  foreach (order_recipients() as $to) send_mail($to, 'Atom', $title . ' — ' . $o['order_no'] . ' · ' . $o['name'], $html);
}

// ---------- Telegram : alerte 🔴 avec son sur le téléphone de l'équipe (même écran verrouillé) ----------
function tg_send(string $text): void {
  $tok = secret('telegram_token'); $chats = array_filter(array_map('trim', explode(',', secret('telegram_chats'))));
  if (!$tok || !$chats) return;
  foreach ($chats as $c) {
    $ch = curl_init('https://api.telegram.org/bot' . $tok . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
      CURLOPT_POSTFIELDS => ['chat_id' => $c, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']]);
    curl_exec($ch); curl_close($ch);
  }
}
function tg_order(array $o, string $title): void {
  $eu = is_eu($o); $cur = $eu ? ' €' : ' DA';
  $items = implode("\n", array_map(fn($i) => '• ' . (int)$i['qty'] . ' × ' . h($i['name']), json_decode((string)$o['items'], true) ?: []));
  $place = preg_replace('/^🇪🇺\s*/u', '', (string)$o['wilaya']) . ($o['commune'] ? ' · ' . $o['commune'] : '');
  tg_send("🔴🔴 <b>" . h($title) . "</b> 🔴🔴\n\n<b>" . h($o['order_no']) . "</b> · <b>" . number_format((int)$o['total_da'], 0, ',', ' ') . $cur . "</b>\n👤 " . h($o['name']) . "\n📞 " . h($o['phone'])
    . "\n📍 " . h($place) . "\n\n" . $items . "\n\n👉 Ouvre Atom Gestion pour la traiter.");
}
