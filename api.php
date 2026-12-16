<?php
// RIGHTWAY CLUB API: one file, PDO (MySQL on cPanel, SQLite for local tests).
// Credentials live OUTSIDE the web root and the git repo.
declare(strict_types=1);
date_default_timezone_set('Asia/Dhaka');
ini_set('display_errors', '0'); // warnings must never break the JSON output
$CFG_FILE = getenv('RW_CONFIG') ?: dirname(__DIR__) . '/rightway_config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $m, int $code = 400) { out(['ok' => false, 'error' => $m], $code); }
set_exception_handler(function (Throwable $e) { error_log('rightway: ' . $e->getMessage() . ' @' . $e->getLine()); out(['ok' => false, 'error' => 'srv_' . substr(preg_replace('/[^a-z]/', '', strtolower(get_class($e))), 0, 12)], 500); });
if (!is_file($CFG_FILE)) fail('not_installed', 503);
$CFG = require $CFG_FILE;

function db(): PDO {
  static $pdo; global $CFG;
  if (!$pdo) {
    $pdo = new PDO($CFG['dsn'], $CFG['user'] ?? null, $CFG['pass'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  }
  return $pdo;
}
function q(string $sql, array $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
function rows(string $coll): array { $r = []; foreach (q('SELECT id,data FROM docs WHERE coll=?', [$coll]) as $x) { $r[] = json_decode($x['data'], true); } return $r; }
function doc(string $coll, string $id) { $x = q('SELECT data FROM docs WHERE coll=? AND id=?', [$coll, $id])->fetch(); return $x ? json_decode($x['data'], true) : null; }
function put(string $coll, string $id, $data): void {
  db()->beginTransaction();
  q('DELETE FROM docs WHERE coll=? AND id=?', [$coll, $id]);
  q('INSERT INTO docs(coll,id,data) VALUES(?,?,?)', [$coll, $id, json_encode($data, JSON_UNESCAPED_UNICODE)]);
  db()->commit();
}
function del(string $coll, string $id): void { q('DELETE FROM docs WHERE coll=? AND id=?', [$coll, $id]); }
function nid(string $p): string { return $p . bin2hex(random_bytes(6)); }
function str($v, int $max = 500): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function limit(string $key, int $max): void { $now = time(); q('DELETE FROM attempts WHERE t<?', [$now - 900]);
  $ip = substr($key . ':' . ($_SERVER['REMOTE_ADDR'] ?? '?'), 0, 64);
  if ((int)q('SELECT COUNT(*) c FROM attempts WHERE ip=?', [$ip])->fetch()['c'] >= $max) fail('too_many', 429);
  q('INSERT INTO attempts(ip,t) VALUES(?,?)', [$ip, $now]); }
function genpw(): string { $c = 'abcdefghjkmnpqrstuvwxyz23456789'; $s = ''; for ($i = 0; $i < 8; $i++) $s .= $c[random_int(0, strlen($c) - 1)]; return $s; }
function endig($s): string { return strtr((string)($s ?? ''), ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']); }
function normphone($p): string { return preg_replace('/[^0-9a-zA-Z_@.]/', '', endig($p)); }
function email($v): string { $e = mb_strtolower(str($v, 120)); if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) fail('bad_email'); return $e; }
function smtpSend(string $to, string $subj, string $body, string $from): bool {
  global $CFG; if (preg_match('/[\r\n<>]/', $to . $from)) throw new RuntimeException('bad address');
  $host = $CFG['smtp_host'] ?? 'localhost'; $port = (int)($CFG['smtp_port'] ?? 465); $sec = $CFG['smtp_secure'] ?? ($port === 465 ? 'ssl' : ($port === 587 ? 'tls' : 'none'));
  $loc = in_array($host, ['localhost', '127.0.0.1'], true);
  $ctx = stream_context_create(['ssl' => ['verify_peer' => !$loc, 'verify_peer_name' => !$loc, 'allow_self_signed' => $loc]]);
  $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
  if (!$fp) throw new RuntimeException("connect $es");
  stream_set_timeout($fp, 15);
  $rd = function (int $want) use ($fp) { $r = ''; while (($l = fgets($fp, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] !== '-') break; } if ((int)substr($r, 0, 3) !== $want) throw new RuntimeException('smtp ' . trim($r)); return $r; };
  $cmd = function (string $c, int $want) use ($fp, $rd) { fwrite($fp, $c . "\r\n"); return $rd($want); };
  $rd(220); $me = 'rightwayclub.com'; $cmd("EHLO $me", 250);
  if ($sec === 'tls') { $cmd('STARTTLS', 220); if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('starttls'); $cmd("EHLO $me", 250); }
  $cmd('AUTH LOGIN', 334); $cmd(base64_encode((string)($CFG['smtp_user'] ?? $from)), 334); $cmd(base64_encode((string)$CFG['smtp_pass']), 235);
  $cmd("MAIL FROM:<$from>", 250); $cmd("RCPT TO:<$to>", 250); $cmd('DATA', 354);
  $msg = "From: RIGHTWAY CLUB <$from>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subj) . "?=\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@rightwayclub.com>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
  fwrite($fp, $msg . ".\r\n"); $rd(250); @fwrite($fp, "QUIT\r\n"); fclose($fp); return true;
}
function sendMail(string $to, string $subj, string $body): bool {
  global $CFG; if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  if (!empty($CFG['mail_log'])) { file_put_contents($CFG['mail_log'], "To: $to\nSubject: $subj\n$body\n----\n", FILE_APPEND); return true; }
  $from = $CFG['mail_from'] ?? ($CFG['smtp_user'] ?? 'no-reply@rightwayclub.com');
  if (!empty($CFG['smtp_pass'])) { try { return smtpSend($to, $subj, $body, $from); } catch (Throwable $e) { error_log('rightway: smtp failed: ' . $e->getMessage()); return false; } }
  $h = "From: RIGHTWAY CLUB <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
  if (!function_exists('mail')) { error_log('rightway: mail() is disabled'); return false; }
  try { $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', chunk_split(base64_encode($body)), $h, '-f' . $from);
    if (!$ok) $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', chunk_split(base64_encode($body)), $h);
    if (!$ok) error_log('rightway: mail() returned false'); return $ok; }
  catch (Throwable $e) { error_log('rightway: mail failed: ' . $e->getMessage()); return false; }
}

// ---- session ----
session_name('rwsid');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Strict']);
session_start();
function me() { static $u = false; if ($u === false) { $u = null; if (!empty($_SESSION['uid'])) { $u = q('SELECT id,login,role,ref FROM users WHERE id=?', [$_SESSION['uid']])->fetch() ?: null; } } return $u; }
function perms(): array {
  $u = me(); if (!$u) return [];
  if ($u['role'] === 'admin') return ['dash','mems','mship','pays','evm','posts','learn','tasks','fines','notif','reports','staff','settings'];
  if ($u['role'] === 'staff') { $s = doc('staff', $u['ref']); return $s['p'] ?? []; }
  return [];
}
function need(string $mod): void { if (!in_array($mod, perms(), true)) fail('forbidden', 403); }
function member() { $u = me(); return ($u && $u['role'] === 'member') ? doc('members', $u['ref']) : null; }

$a = $_GET['a'] ?? '';
$in = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (($_SERVER['HTTP_X_RW'] ?? '') !== '1') fail('bad_request'); // blocks cross-site form posts
  $in = json_decode(file_get_contents('php://input') ?: '{}', true); if (!is_array($in)) $in = [];
}
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($a !== 'state' && !$isPost) fail('method');

// collection -> module that may edit it
$COLL_MOD = ['members' => 'mems', 'apps' => 'mems', 'pays' => 'pays', 'events' => 'evm', 'posts' => 'posts', 'learn' => 'learn', 'notes' => 'notif', 'exps' => 'reports', 'staff' => 'staff', 'wd' => 'pays', 'tasks' => 'tasks', 'tsub' => 'tasks', 'fpay' => 'fines'];
$CFG_MOD = ['plans' => 'mship', 'comm' => 'settings', 'set' => 'settings', 'gal' => 'evm', 'refset' => 'mship'];

function cfgAll(): array { $c = []; foreach (rows('cfg') as $x) $c[$x['_k']] = $x['v']; return $c; }
function refSet(array $c): array { $r = $c['refset'] ?? []; $l = array_map('floatval', array_slice(array_pad((array)($r['l'] ?? []), 3, 0), 0, 3)); return ['on' => (bool)($r['on'] ?? true), 'l' => $l]; }
// 3-level referral: counts per level, commission earned per level (from verified payments), payouts recorded
function refStats(): array {
  $c = cfgAll(); $rs = refSet($c); $pct = $rs['on'] ? $rs['l'] : [0, 0, 0]; $plans = $c['plans'] ?? [];
  $mems = []; foreach (rows('members') as $m) $mems[$m['id']] = $m;
  $kids = []; foreach ($mems as $id => $m) { $r = $m['ref'] ?? ''; if ($r !== '' && isset($mems[$r])) $kids[$r][] = $id; }
  $out = [];
  foreach ($mems as $id => $m) {
    $l1 = $kids[$id] ?? []; $l2 = []; foreach ($l1 as $x) $l2 = array_merge($l2, $kids[$x] ?? []); $l3 = []; foreach ($l2 as $x) $l3 = array_merge($l3, $kids[$x] ?? []);
    $out[$id] = ['n' => [count($l1), count($l2), count($l3)], 'e' => [0, 0, 0], 'wd' => 0, 'pend' => 0];
  }
  foreach (rows('pays') as $p) {
    if (($p['p'] ?? 0) !== 1 || !isset($mems[$p['m'] ?? ''])) continue;
    $payer = $mems[$p['m']]; $fee = isset($p['amt']) ? (float)$p['amt'] : (float)($plans[$payer['plan'] ?? 0]['fee'] ?? 0); $up = $payer['ref'] ?? '';
    for ($k = 0; $k < 3; $k++) { if ($up === '' || !isset($out[$up])) break; $out[$up]['e'][$k] += round($fee * $pct[$k] / 100, 2); $up = $mems[$up]['ref'] ?? ''; }
  }
  foreach (rows('wd') as $r) { $mid = $r['m'] ?? ''; if (!isset($out[$mid])) continue; $st = $r['st'] ?? 'p';
    if ($st === 'a') $out[$mid]['wd'] += (float)($r['a'] ?? 0); elseif ($st === 'p') $out[$mid]['pend'] += (float)($r['a'] ?? 0); }
  foreach ($out as &$o) { $o['earn'] = array_sum($o['e']); $o['bal'] = round($o['earn'] - $o['wd'] - $o['pend'], 2); } unset($o);
  return $out;
}

function publicState(): array {
  $c = cfgAll();
  $mem = array_values(array_map(fn($m) => ['id' => $m['id'], 'nm' => $m['nm'], 'biz' => $m['biz'], 'cat' => $m['cat'], 'ph' => $m['ph'], 'd' => $m['d'], 'show' => true, 'plan' => $m['plan'], 'since' => $m['since'], 'pic' => $m['pic'] ?? '', 'dg' => $m['dg'] ?? '', 'jd' => $m['jd'] ?? '', 'soc' => $m['soc'] ?? new stdClass], array_filter(rows('members'), fn($m) => !empty($m['show']))));
  $posts = array_values(array_filter(rows('posts'), fn($p) => ($p['st'] ?? '') === 'a'));
  $all = []; foreach (rows('members') as $m) $all[$m['id']] = $m;
  $comm = []; foreach ((array)($c['comm'] ?? []) as $cid) if (is_string($cid) && isset($all[$cid])) { $m = $all[$cid]; $comm[] = ['id' => $cid, 'nm' => $m['nm'], 'pic' => $m['pic'] ?? '', 'biz' => $m['biz'] ?? '', 'pub' => !empty($m['show'])]; }
  return ['plans' => $c['plans'] ?? [], 'comm' => $comm, 'set' => $c['set'] ?? new stdClass, 'gal' => $c['gal'] ?? [], 'events' => rows('events'), 'members' => $mem, 'posts' => $posts,
    'apps' => [], 'pays' => [], 'exps' => [], 'learn' => [], 'notes' => [], 'staff' => [], 'wd' => [], 'tasks' => [], 'tsub' => [], 'fines' => null, 'finesAll' => new stdClass, 'fpay' => []];
}
function taskFor(array $t, string $mid): bool { $to = $t['to'] ?? 'all'; return $to === 'all' || $to === $mid || (is_array($to) && in_array($mid, $to, true)); }
// task fines: late after due date -> fine (fixed once, or per late day) until proof is submitted (and not sent back) or the task is closed
function fineStats(): array {
  $mems = []; foreach (rows('members') as $m) $mems[$m['id']] = $m;
  $sub = []; foreach (rows('tsub') as $x) if (in_array($x['st'] ?? '', ['a', 'p'], true)) $sub[($x['tk'] ?? '') . '|' . ($x['m'] ?? '')] = $x['dt'] ?? '';
  $today = date('Y-m-d'); $out = [];
  foreach ($mems as $id => $m) $out[$id] = ['items' => [], 'total' => 0, 'paid' => 0, 'waived' => 0, 'pend' => 0, 'bal' => 0];
  foreach (rows('tasks') as $t) {
    $due = $t['due'] ?? ''; $fa = (float)($t['fa'] ?? 0); if ($due === '' || $fa <= 0) continue;
    $ids = ($t['to'] ?? 'all') === 'all' ? array_keys($mems) : [$t['to']];
    foreach ($ids as $mid) { if (!isset($mems[$mid])) continue; $m = $mems[$mid];
      $jd = $m['jd'] ?? (!empty($m['since']) ? $m['since'] . '-01' : ''); if (($t['to'] ?? 'all') === 'all' && $jd !== '' && $jd > ($t['dt'] ?? '')) continue;
      $end = $sub[$t['id'] . '|' . $mid] ?? ''; if ($end === '') { $end = $today; if (($t['st'] ?? 'o') === 'c' && !empty($t['cd']) && $t['cd'] < $end) $end = $t['cd']; }
      $late = (int)floor((strtotime($end) - strtotime($due)) / 86400); if ($late <= 0) continue;
      $amt = round(($t['ft'] ?? 'day') === 'once' ? $fa : $fa * $late, 2);
      $out[$mid]['items'][] = ['tk' => $t['id'], 't' => $t['t'] ?? '', 'due' => $due, 'late' => $late, 'amt' => $amt, 'run' => !isset($sub[$t['id'] . '|' . $mid]) && ($t['st'] ?? 'o') !== 'c'];
      $out[$mid]['total'] += $amt; } }
  foreach (rows('fpay') as $r) { $mid = $r['m'] ?? ''; if (!isset($out[$mid])) continue; $st = $r['st'] ?? 'p'; $a = (float)($r['a'] ?? 0);
    if ($st === 'a') $out[$mid][($r['k'] ?? '') === 'waive' ? 'waived' : 'paid'] += $a; elseif ($st === 'p') $out[$mid]['pend'] += $a; }
  foreach ($out as &$o) { $o['total'] = round($o['total'], 2); $o['bal'] = round($o['total'] - $o['paid'] - $o['waived'] - $o['pend'], 2); } unset($o);
  return $out;
}

switch ($a) {
case 'state': {
  $s = publicState(); $u = me(); $s['me'] = null;
  if ($u) {
    $s['me'] = ['role' => $u['role'], 'login' => $u['login'], 'ref' => $u['ref'], 'perms' => perms(), 'imp' => !empty($_SESSION['imp_from'])];
    if ($u['role'] === 'member') {
      $m = member(); if ($m) { $s['me']['name'] = $m['nm']; $s['members'] = array_values(array_filter($s['members'], fn($x) => $x['id'] !== $m['id'])); $s['members'][] = $m; }
      $s['pays'] = array_values(array_filter(rows('pays'), fn($p) => $p['m'] === $u['ref']));
      $s['posts'] = array_values(array_filter(rows('posts'), fn($p) => ($p['st'] ?? '') === 'a' || $p['m'] === $u['ref']));
      $s['learn'] = rows('learn');
      if ($m) { $all = refStats(); $me = $all[$m['id']] ?? ['e' => [0,0,0], 'wd' => 0, 'pend' => 0, 'earn' => 0, 'bal' => 0]; unset($me['n'], $me['e']);
        $s['refme'] = $me; $s['wd'] = array_values(array_filter(rows('wd'), fn($w) => ($w['m'] ?? '') === $m['id']));
        $s['notes'] = array_values(array_map(fn($n) => ['id' => $n['id'], 'dt' => $n['dt'] ?? '', 'ts' => $n['ts'] ?? ($n['dt'] ?? ''), 'm' => $n['m'] ?? ''], array_filter(rows('notes'), fn($n) => in_array($m['id'], (array)($n['r'] ?? []), true))));
        $s['nseen'] = $m['nseen'] ?? '';
        $s['tasks'] = array_values(array_map(function ($t) { unset($t['to']); return $t; }, array_filter(rows('tasks'), fn($t) => taskFor($t, $m['id']))));
        $s['tsub'] = array_values(array_filter(rows('tsub'), fn($x) => ($x['m'] ?? '') === $m['id']));
        $s['fines'] = fineStats()[$m['id']] ?? null; $s['fpay'] = array_values(array_filter(rows('fpay'), fn($x) => ($x['m'] ?? '') === $m['id'])); }
    } else {
      $P = perms();
      if ($u['role'] === 'staff') { $st = doc('staff', $u['ref']); $s['me']['name'] = $st['nm'] ?? $u['login']; } else { $pr = doc('uprof', $u['id']) ?: []; $s['me']['name'] = ($pr['nm'] ?? '') ?: 'Admin'; $s['me']['ph'] = $pr['ph'] ?? ''; }
      if ($u['role'] === 'staff') $s['me']['ph'] = $st['ph'] ?? '';
      $s['members'] = rows('members'); $s['posts'] = rows('posts'); $s['learn'] = rows('learn');
      if (array_intersect($P, ['mems','dash'])) $s['apps'] = array_map(function ($a) { $a['ownpw'] = !empty($a['pwh']); unset($a['pwh']); return $a; }, rows('apps'));
      if (array_intersect($P, ['pays','reports','dash','mems'])) $s['pays'] = rows('pays');
      if (array_intersect($P, ['reports'])) $s['exps'] = rows('exps');
      if (in_array('notif', $P)) $s['notes'] = rows('notes');
      if (array_intersect($P, ['mems','pays'])) $s['refs'] = refStats();
      if (in_array('pays', $P)) $s['wd'] = rows('wd');
      if (in_array('mship', $P)) $s['refset'] = refSet(cfgAll());
      if (array_intersect($P, ['tasks','fines'])) { $s['tasks'] = rows('tasks'); $s['tsub'] = rows('tsub'); }
      if (in_array('fines', $P)) { $s['finesAll'] = (object)fineStats(); $s['fpay'] = rows('fpay'); }
      if (in_array('staff', $P)) { $s['staff'] = rows('staff'); foreach ($s['staff'] as &$st) { $usr = q('SELECT login FROM users WHERE ref=?', [$st['id']])->fetch(); $st['login'] = $usr['login'] ?? ''; } unset($st); }
    }
  }
  out(['ok' => true] + $s);
}
case 'login': {
  $ip = $_SERVER['REMOTE_ADDR'] ?? '?'; $now = time();
  q('DELETE FROM attempts WHERE t<?', [$now - 900]);
  if ((int)q('SELECT COUNT(*) c FROM attempts WHERE ip=?', [$ip])->fetch()['c'] >= 10) fail('too_many', 429);
  $u = q('SELECT id,pass FROM users WHERE login=?', [normphone(str($in['login'] ?? '', 40))])->fetch();
  if (!$u || !password_verify((string)($in['password'] ?? ''), $u['pass'])) { q('INSERT INTO attempts(ip,t) VALUES(?,?)', [$ip, $now]); fail('bad_login', 401); }
  session_regenerate_id(true); unset($_SESSION['imp_from']); $_SESSION['uid'] = $u['id']; out(['ok' => true]);
}
case 'impersonate': {
  $u = me(); if (!$u || $u['role'] !== 'admin') fail('forbidden', 403);
  $t = q('SELECT id FROM users WHERE ref=? AND role=?', [str($in['id'] ?? '', 40), 'member'])->fetch(); if (!$t) fail('nf', 404);
  session_regenerate_id(true); $_SESSION['imp_from'] = $u['id']; $_SESSION['uid'] = $t['id']; out(['ok' => true]);
}
case 'unimpersonate': {
  $back = $_SESSION['imp_from'] ?? ''; if ($back === '') fail('forbidden', 403);
  $a = q('SELECT id FROM users WHERE id=? AND role=?', [$back, 'admin'])->fetch(); if (!$a) { $_SESSION = []; session_destroy(); fail('login', 401); }
  session_regenerate_id(true); unset($_SESSION['imp_from']); $_SESSION['uid'] = $a['id']; out(['ok' => true]);
}
case 'notify': {
  need('notif'); $to = str($in['to'] ?? '', 40); $msg = str($in['m'] ?? '', 2000); if ($msg === '') fail('missing');
  $mems = rows('members'); $ids = [];
  if ($to === 'all') $ids = array_column($mems, 'id');
  elseif ($to === 'due') { foreach (rows('pays') as $p) if ((int)($p['p'] ?? 0) === 0) $ids[] = $p['m'] ?? ''; }
  elseif ($ev = doc('events', $to)) $ids = (array)($ev['go'] ?? []);
  elseif (doc('members', $to)) $ids = [$to];
  else fail('nf', 404);
  $ids = array_values(array_unique(array_filter($ids, 'is_string')));
  $id = nid('n'); put('notes', $id, ['id' => $id, 'dt' => date('Y-m-d'), 'ts' => date('Y-m-d H:i:s'), 'c' => 'bell', 'to' => $to, 'n' => count($ids), 'r' => $ids, 'm' => $msg]);
  out(['ok' => true, 'n' => count($ids)]);
}
case 'notifseen': {
  $m = member(); if (!$m) fail('login', 401); $m['nseen'] = date('Y-m-d H:i:s'); put('members', $m['id'], $m); out(['ok' => true]);
}
case 'logout': { $_SESSION = []; session_destroy(); out(['ok' => true]); }
case 'password': {
  $u = me(); if (!$u) fail('login', 401);
  $row = q('SELECT pass FROM users WHERE id=?', [$u['id']])->fetch();
  if (!password_verify((string)($in['old'] ?? ''), $row['pass'])) fail('bad_old');
  $new = (string)($in['new'] ?? ''); if (mb_strlen($new) < 8) fail('short');
  q('UPDATE users SET pass=? WHERE id=?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]); out(['ok' => true]);
}
case 'pwforgot': {
  limit('f', 5); $now = time();
  $id = str($in['id'] ?? '', 120); $m = null;
  if (strpos($id, '@') !== false) { $e = mb_strtolower($id); foreach (rows('members') as $x) if (($x['em'] ?? '') === $e) { $m = $x; break; } }
  elseif ($id !== '') { $u = q('SELECT ref FROM users WHERE login=? AND role=?', [normphone($id), 'member'])->fetch(); if ($u) $m = doc('members', $u['ref']); }
  if ($m && !empty($m['em'])) {
    $u = q('SELECT id FROM users WHERE ref=? AND role=?', [$m['id'], 'member'])->fetch();
    if ($u) {
      foreach (q('SELECT id,data FROM docs WHERE coll=?', ['pwtok'])->fetchAll() as $r) { $d = json_decode($r['data'], true); if (($d['u'] ?? '') === $u['id'] || ($d['x'] ?? 0) < $now) del('pwtok', $r['id']); }
      $tok = bin2hex(random_bytes(24)); put('pwtok', substr(hash('sha256', $tok), 0, 40), ['u' => $u['id'], 'x' => $now + 3600]);
      $site = rtrim($CFG['site'] ?? 'https://rightwayclub.com', '/');
      sendMail($m['em'], 'RIGHTWAY CLUB: পাসওয়ার্ড রিসেট / Password reset',
        "প্রিয় {$m['nm']},\n\nনতুন পাসওয়ার্ড দিতে এই লিংকে যান (১ ঘণ্টা কাজ করবে):\n$site/member/?reset=$tok\n\nআপনি অনুরোধ না করে থাকলে এই ইমেইল উপেক্ষা করুন।\n\nTo set a new password, open the link above (valid for 1 hour). If you did not ask for this, ignore this email.\n\nRIGHTWAY CLUB");
    }
  }
  out(['ok' => true]);
}
case 'pwreset': {
  limit('r', 20);
  $tid = substr(hash('sha256', str($in['tok'] ?? '', 100)), 0, 40); $t = doc('pwtok', $tid);
  if (!$t || ($t['x'] ?? 0) < time()) fail('bad_token');
  $pw = (string)($in['pw'] ?? ''); if (strlen($pw) < 8 || strlen($pw) > 200) fail('pw_short');
  q('UPDATE users SET pass=? WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $t['u']]); del('pwtok', $tid);
  out(['ok' => true]);
}
case 'apply': {
  $nm = str($in['nm'] ?? '', 80); $ph = endig(str($in['ph'] ?? '', 20)); $biz = str($in['biz'] ?? '', 100);
  if ($nm === '' || $ph === '' || $biz === '') fail('missing');
  if (strlen(preg_replace('/[^0-9]/', '', $ph)) < 6) fail('bad_phone');
  if (count(array_filter(rows('apps'), fn($x) => ($x['st'] ?? '') === 'p' && normphone($x['ph'] ?? '') === normphone($ph)))) fail('phone_taken');
  limit('a', 10);
  $em = email($in['em'] ?? ''); if ($em === '') fail('missing');
  $pw = (string)($in['pw'] ?? ''); if (strlen($pw) < 8 || strlen($pw) > 200) fail('pw_short');
  if (q('SELECT 1 FROM users WHERE login=?', [normphone($ph)])->fetch()) fail('phone_taken');
  if (count(array_filter(rows('apps'), fn($x) => $x['st'] === 'p')) > 300) fail('busy', 429);
  $pl = []; foreach (rows('cfg') as $x) if ($x['_k'] === 'plans') $pl = $x['v'];
  $ref = str($in['ref'] ?? '', 40); if ($ref !== '' && !doc('members', $ref)) fail('bad_ref');
  $pi = (int)($in['plan'] ?? 0); if (!isset($pl[$pi]) || !empty($pl[$pi]['off'])) fail('bad_plan');
  $pay = null; $fee = (float)($pl[$pi]['fee'] ?? 0);
  if ($fee > 0) { $pin = is_array($in['pay'] ?? null) ? $in['pay'] : [];
    $pay = ['me' => in_array($pin['me'] ?? '', ['bKash', 'Nagad', 'Rocket'], true) ? $pin['me'] : 'bKash', 'from' => endig(str($pin['from'] ?? '', 20)), 'trx' => endig(str($pin['trx'] ?? '', 40)), 'amt' => $fee];
    if (strlen($pay['trx']) < 4 || strlen(preg_replace('/[^0-9]/', '', $pay['from'])) < 6) fail('bad_trx'); }
  $id = nid('a'); put('apps', $id, ['id' => $id, 'nm' => $nm, 'ph' => $ph, 'biz' => $biz, 'cat' => (int)($in['cat'] ?? 0), 'plan' => (int)($in['plan'] ?? 0), 'msg' => str($in['msg'] ?? '', 600), 'st' => 'p', 'dt' => date('Y-m-d'), 'ref' => $ref, 'em' => $em, 'pay' => $pay, 'pwh' => password_hash($pw, PASSWORD_DEFAULT)]);
  out(['ok' => true]);
}
// ---- member actions ----
case 'wdreq': {
  $m = member(); if (!$m) fail('login', 401);
  $amt = round((float)($in['a'] ?? 0), 2); $me = str($in['me'] ?? '', 20); $acc = endig(str($in['acc'] ?? '', 30));
  if ($amt <= 0 || $me === '' || $acc === '') fail('missing');
  $lk = fopen(sys_get_temp_dir() . '/rightway_wd.lock', 'c'); if ($lk) flock($lk, LOCK_EX);
  $st = refStats()[$m['id']] ?? ['bal' => 0]; if ($amt > $st['bal']) fail('low_balance');
  $id = nid('w'); put('wd', $id, ['id' => $id, 'm' => $m['id'], 'a' => $amt, 'me' => $me, 'acc' => $acc, 'st' => 'p', 'dt' => date('Y-m-d')]);
  out(['ok' => true]);
}
case 'tasksub': {
  $m = member(); if (!$m) fail('login', 401);
  $t = doc('tasks', str($in['tk'] ?? '', 40)); if (!$t || !taskFor($t, $m['id'])) fail('nf', 404);
  if (($t['st'] ?? 'o') !== 'o') fail('task_closed');
  $txt = str($in['txt'] ?? '', 2000); $img = str($in['img'] ?? '', 80); $u = str($in['u'] ?? '', 500);
  if ($txt === '' && $img === '' && $u === '') fail('missing');
  if ($u !== '' && !preg_match('~^https?://[^\s<>"]+$~i', $u)) fail('bad_url');
  if ($img !== '' && (!preg_match('~^/uploads/[a-f0-9]{24}\.(jpg|png|webp)$~', $img) || !is_file(__DIR__ . $img))) fail('bad_img');
  $old = null; foreach (rows('tsub') as $x) if (($x['tk'] ?? '') === $t['id'] && ($x['m'] ?? '') === $m['id']) { $old = $x; break; }
  if ($old && ($old['st'] ?? '') === 'a') fail('task_done');
  $id = $old['id'] ?? nid('t');
  put('tsub', $id, ['id' => $id, 'tk' => $t['id'], 'm' => $m['id'], 'txt' => $txt, 'img' => $img, 'u' => $u, 'st' => 'p', 'ts' => date('Y-m-d H:i:s'), 'dt' => date('Y-m-d'), 'note' => '']);
  out(['ok' => true]);
}
case 'finepay': {
  $m = member(); if (!$m) fail('login', 401);
  $amt = round((float)($in['a'] ?? 0), 2); $me = str($in['me'] ?? '', 20); $trx = str($in['trx'] ?? '', 40);
  if ($amt <= 0 || $me === '' || $trx === '') fail('missing');
  $lk = fopen(sys_get_temp_dir() . '/rightway_fine.lock', 'c'); if ($lk) flock($lk, LOCK_EX);
  $st = fineStats()[$m['id']] ?? ['bal' => 0]; if ($amt > $st['bal']) fail('fine_over');
  $id = nid('f'); put('fpay', $id, ['id' => $id, 'm' => $m['id'], 'a' => $amt, 'k' => 'pay', 'me' => $me, 'trx' => $trx, 'st' => 'p', 'dt' => date('Y-m-d')]);
  out(['ok' => true]);
}
case 'myprof': {
  $u = me(); if (!$u || $u['role'] === 'member') fail('login', 401);
  $nm = str($in['nm'] ?? '', 80); $ph = str($in['ph'] ?? '', 20); if ($nm === '') fail('missing');
  if ($u['role'] === 'staff') { $st = doc('staff', $u['ref']) ?: ['id' => $u['ref'], 'p' => ['dash']]; $st['nm'] = $nm; $st['ph'] = $ph; put('staff', $st['id'], $st); }
  else put('uprof', $u['id'], ['id' => $u['id'], 'nm' => $nm, 'ph' => $ph]);
  out(['ok' => true]);
}
case 'profile': {
  $m = member(); if (!$m) fail('login', 401);
  foreach (['nm' => 80, 'ph' => 20, 'biz' => 100, 'd' => 600, 'dg' => 80] as $k => $n) if (isset($in[$k])) $m[$k] = str($in[$k], $n);
  if (isset($in['em'])) $m['em'] = email($in['em']);
  if (isset($in['cat'])) $m['cat'] = (int)$in['cat']; if (isset($in['show'])) $m['show'] = (bool)$in['show'];
  if (isset($in['soc']) && is_array($in['soc'])) { $soc = [];
    foreach (['bweb','bfb','bin','byt','btt','pfb','pin','pli'] as $k) { $v = str($in['soc'][$k] ?? '', 300); if ($v !== '' && !preg_match('~^https?://[^\s<>"]+$~i', $v)) fail('bad_url'); if ($v !== '') $soc[$k] = $v; }
    $wa = preg_replace('/[^0-9]/', '', (string)($in['soc']['pwa'] ?? '')); if ($wa !== '') $soc['pwa'] = substr($wa, 0, 15);
    $m['soc'] = $soc; }
  if (isset($in['pic'])) { $pic = str($in['pic'], 80); if ($pic !== '' && (!preg_match('~^/uploads/[a-f0-9]{24}\.(jpg|png|webp)$~', $pic) || !is_file(__DIR__ . $pic))) fail('bad_img'); $m['pic'] = $pic; }
  put('members', $m['id'], $m); out(['ok' => true]);
}
case 'rsvp': {
  $m = member(); if (!$m) fail('login', 401);
  $e = doc('events', str($in['id'] ?? '', 40)); if (!$e) fail('nf', 404);
  $g = $e['go'] ?? []; $i = array_search($m['id'], $g, true);
  if ($i === false) $g[] = $m['id']; else array_splice($g, $i, 1);
  $e['go'] = array_values($g); put('events', $e['id'], $e); out(['ok' => true]);
}
case 'paysubmit': {
  $m = member(); if (!$m) fail('login', 401);
  $p = doc('pays', str($in['id'] ?? '', 40)); if (!$p || $p['m'] !== $m['id'] || (int)$p['p'] !== 0) fail('nf', 404);
  $p['p'] = 2; $p['me'] = str($in['me'] ?? '', 20); $p['trx'] = str($in['trx'] ?? '', 40); put('pays', $p['id'], $p); out(['ok' => true]);
}
case 'postnew': {
  $m = member(); if (!$m) fail('login', 401);
  $h = str($in['h'] ?? '', 120); $t = str($in['t'] ?? '', 3000); $u = str($in['u'] ?? '', 500); $img = str($in['img'] ?? '', 80);
  if ($h === '' || $t === '') fail('missing');
  if ($u !== '' && !preg_match('~^https?://[^\s<>"]+$~i', $u)) fail('bad_url');
  if ($img !== '' && (!preg_match('~^/uploads/[a-f0-9]{24}\.(jpg|png|webp)$~', $img) || !is_file(__DIR__ . $img))) fail('bad_img');
  $id = nid('b'); put('posts', $id, ['id' => $id, 'm' => $m['id'], 'h' => $h, 't' => $t, 'u' => $u, 'img' => $img, 'st' => 'p', 'dt' => date('Y-m-d')]); out(['ok' => true]);
}
case 'upimg': {
  $u = me(); if (!$u) fail('login', 401);
  $raw = base64_decode((string)($in['data'] ?? ''), true);
  if ($raw === false || strlen($raw) < 100) fail('bad_img');
  if (strlen($raw) > 2 * 1024 * 1024) fail('img_big');
  $info = @getimagesizefromstring($raw); $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
  if (!$ext || ($info[0] ?? 0) < 1 || ($info[0] ?? 0) > 6000 || ($info[1] ?? 0) > 6000) fail('bad_img');
  $dir = __DIR__ . '/uploads'; if (!is_dir($dir) && !mkdir($dir, 0755, true)) fail('server', 500);
  $day = date('Y-m-d'); $tag = json_encode(['u' => $u['id'], 'd' => $day]); $cnt = (int)(q('SELECT COUNT(*) c FROM docs WHERE coll=? AND data=?', ['upl', $tag])->fetch()['c'] ?? 0);
  if ($cnt >= 40) fail('too_many', 429);
  $hex = bin2hex(random_bytes(12)); $name = $hex . '.' . $ext;
  if (file_put_contents($dir . '/' . $name, $raw) === false) fail('server', 500);
  put('upl', $hex, ['u' => $u['id'], 'd' => $day]);
  out(['ok' => true, 'url' => '/uploads/' . $name]);
}
// ---- admin / staff ----
case 'put': {
  $coll = (string)($in['coll'] ?? ''); $d = $in['data'] ?? null;
  if ($coll === 'cfg') { $k = (string)($in['id'] ?? ''); if (!isset($CFG_MOD[$k])) fail('bad'); need($CFG_MOD[$k]); put('cfg', $k, ['_k' => $k, 'v' => $d]); out(['ok' => true]); }
  if (!isset($COLL_MOD[$coll]) || !is_array($d)) fail('bad'); need($COLL_MOD[$coll]);
  if ($coll === 'apps') { unset($d['pwh'], $d['ownpw']); $old = doc('apps', (string)($d['id'] ?? '')); if ($old && !empty($old['pwh'])) $d['pwh'] = $old['pwh']; }
  if ($coll === 'staff' && !in_array(me()['role'], ['admin'], true)) { $d['p'] = array_values(array_diff($d['p'] ?? [], ['staff'])); }
  if ($coll === 'pays' && ($d['p'] ?? 0) === 1 && !isset($d['amt'])) { $pm = doc('members', (string)($d['m'] ?? '')); $pl = cfgAll()['plans'] ?? []; $d['amt'] = (float)($pl[$pm['plan'] ?? 0]['fee'] ?? 0); }
  if ($coll === 'wd') { $old = doc('wd', (string)($d['id'] ?? '')); if (!$old) fail('nf', 404); $d = ['st' => in_array($d['st'] ?? '', ['p','a','r'], true) ? $d['st'] : $old['st']] + $old; }
  if ($coll === 'tsub') { $old = doc('tsub', (string)($d['id'] ?? '')); if (!$old) fail('nf', 404); $d = ['st' => in_array($d['st'] ?? '', ['p','a','r'], true) ? $d['st'] : $old['st'], 'note' => str($d['note'] ?? '', 300)] + $old; }
  if ($coll === 'members' && ($old = doc('members', (string)($d['id'] ?? '')))) {
    foreach (['nm' => 80, 'ph' => 20, 'biz' => 100, 'd' => 600, 'dg' => 80] as $k => $n) $d[$k] = str($d[$k] ?? ($old[$k] ?? ''), $n);
    if ($d['nm'] === '' || $d['ph'] === '') fail('missing');
    $d['em'] = email($d['em'] ?? ''); $d['cat'] = (int)($d['cat'] ?? 0); $d['show'] = (bool)($d['show'] ?? false);
    $d['ref'] = str($d['ref'] ?? ($old['ref'] ?? ''), 40);
    if ($d['ref'] !== '' && $d['ref'] !== ($old['ref'] ?? '')) { if (!doc('members', $d['ref'])) fail('bad_ref');
      $up = $d['ref']; for ($i = 0; $i < 200 && $up !== ''; $i++) { if ($up === $old['id']) fail('bad_ref_loop'); $up = (string)((doc('members', $up) ?: [])['ref'] ?? ''); } }
    if (isset($d['jd']) && $d['jd'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d['jd'])) $d['jd'] = $old['jd'] ?? '';
    $nl = normphone($d['ph']); if ($nl !== normphone($old['ph'] ?? '')) {
      if ($nl === '') fail('missing');
      $tk = q('SELECT ref FROM users WHERE login=?', [$nl])->fetch(); if ($tk && $tk['ref'] !== $old['id']) fail('phone_taken');
      q('UPDATE users SET login=? WHERE ref=? AND role=?', [$nl, $old['id'], 'member']); } }
  if ($coll === 'fpay') { $old = doc('fpay', (string)($d['id'] ?? ''));
    if ($old) $d = ['st' => in_array($d['st'] ?? '', ['p','a','r'], true) ? $d['st'] : $old['st']] + $old;
    else { $mid = (string)($d['m'] ?? ''); if (!doc('members', $mid)) fail('nf', 404); $amt = round((float)($d['a'] ?? 0), 2); if ($amt <= 0) fail('missing');
      $d = ['id' => '', 'm' => $mid, 'a' => $amt, 'k' => ($d['k'] ?? '') === 'waive' ? 'waive' : 'cash', 'me' => '', 'trx' => '', 'note' => str($d['note'] ?? '', 200), 'st' => 'a', 'dt' => date('Y-m-d')]; } }
  if ($coll === 'tasks') { $old = doc('tasks', (string)($d['id'] ?? ''));
    $to = $d['to'] ?? 'all'; if ($to !== 'all' && !(is_string($to) && doc('members', $to))) fail('nf', 404);
    $d = ['t' => str($d['t'] ?? '', 150), 'd' => str($d['d'] ?? '', 3000), 'to' => $to, 'due' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['due'] ?? '')) ? $d['due'] : '', 'st' => ($d['st'] ?? 'o') === 'c' ? 'c' : 'o', 'dt' => $old['dt'] ?? date('Y-m-d'), 'id' => (string)($d['id'] ?? ''),
      'fa' => max(0, round((float)($d['fa'] ?? 0), 2)), 'ft' => ($d['ft'] ?? 'day') === 'once' ? 'once' : 'day'];
    $d['cd'] = $d['st'] === 'c' ? (($old && ($old['st'] ?? 'o') === 'c' && !empty($old['cd'])) ? $old['cd'] : date('Y-m-d')) : '';
    if ($d['t'] === '') fail('missing');
    if (!$old) { $d['id'] = nid('k'); $ids = $to === 'all' ? array_column(rows('members'), 'id') : [$to];
      $nidn = nid('n'); put('notes', $nidn, ['id' => $nidn, 'dt' => date('Y-m-d'), 'ts' => date('Y-m-d H:i:s'), 'c' => 'bell', 'to' => $to, 'n' => count($ids), 'r' => array_values($ids), 'm' => "নতুন টাস্ক: {$d['t']}\nNew task: {$d['t']}"]); } }
  $id = str($d['id'] ?? '', 40) ?: nid(substr($coll, 0, 1)); $d['id'] = $id; put($coll, $id, $d); out(['ok' => true, 'id' => $id]);
}
case 'del': {
  $coll = (string)($in['coll'] ?? ''); if (!isset($COLL_MOD[$coll])) fail('bad'); need($COLL_MOD[$coll]);
  $id = str($in['id'] ?? '', 40); if ($id === '') fail('bad'); del($coll, $id);
  if ($coll === 'members' || $coll === 'staff') q('DELETE FROM users WHERE ref=? AND role=?', [$id, $coll === 'members' ? 'member' : 'staff']);
  if ($coll === 'tasks') foreach (rows('tsub') as $x) if (($x['tk'] ?? '') === $id) del('tsub', $x['id']);
  out(['ok' => true]);
}
case 'approve': {
  need('mems'); $ap = doc('apps', str($in['id'] ?? '', 40)); if (!$ap || $ap['st'] !== 'p') fail('nf', 404);
  $login = normphone($ap['ph']); if ($login === '' || q('SELECT 1 FROM users WHERE login=?', [$login])->fetch()) fail('phone_taken');
  $id = nid('m'); $mo = date('Y-m');
  put('members', $id, ['id' => $id, 'nm' => $ap['nm'], 'biz' => $ap['biz'], 'cat' => $ap['cat'], 'plan' => $ap['plan'], 'ph' => $ap['ph'], 'd' => $ap['msg'] ?? '', 'show' => true, 'since' => $mo, 'jd' => date('Y-m-d'), 'ref' => (string)($ap['ref'] ?? ''), 'em' => (string)($ap['em'] ?? '')]);
  $ap_pay = is_array($ap['pay'] ?? null) && ($ap['pay']['trx'] ?? '') !== '' ? $ap['pay'] : null;
  $pid = nid('p'); put('pays', $pid, ['id' => $pid, 'm' => $id, 'mo' => $mo, 'p' => $ap_pay ? 2 : 0, 'me' => $ap_pay['me'] ?? '', 'trx' => $ap_pay['trx'] ?? '', 'from' => $ap_pay['from'] ?? '']);
  $ap['st'] = 'a'; put('apps', $ap['id'], $ap);
  $own = !empty($ap['pwh']); $pw = $own ? '' : genpw();
  q('INSERT INTO users(id,login,pass,role,ref) VALUES(?,?,?,?,?)', [nid('u'), $login, $own ? $ap['pwh'] : password_hash($pw, PASSWORD_DEFAULT), 'member', $id]);
  unset($ap['pwh']); put('apps', $ap['id'], $ap);
  out(['ok' => true, 'login' => $login, 'password' => $pw, 'own' => $own]);
}
case 'resetpw': {
  $ref = str($in['id'] ?? '', 40); if ($ref === '') fail('bad'); $isStaff = (bool)doc('staff', $ref); need($isStaff ? 'staff' : 'mems');
  if ($isStaff && me()['role'] !== 'admin') fail('forbidden', 403);
  $u = q('SELECT id,login FROM users WHERE ref=? AND role IN (\'member\',\'staff\')', [$ref])->fetch();
  $pw = genpw();
  if ($u) q('UPDATE users SET pass=? WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
  else { $m = doc('members', $ref); if (!$m) fail('nf', 404); $login = normphone($m['ph']); if (q('SELECT 1 FROM users WHERE login=?', [$login])->fetch()) fail('phone_taken'); q('INSERT INTO users(id,login,pass,role,ref) VALUES(?,?,?,?,?)', [nid('u'), $login, password_hash($pw, PASSWORD_DEFAULT), 'member', $ref]); $u = ['login' => $login]; }
  out(['ok' => true, 'login' => $u['login'], 'password' => $pw]);
}
case 'staffadd': {
  if ((me()['role'] ?? '') !== 'admin') fail('forbidden', 403);
  $login = normphone(str($in['login'] ?? '', 40)); if ($login === '') fail('missing');
  if (q('SELECT 1 FROM users WHERE login=?', [$login])->fetch()) fail('phone_taken');
  $id = nid('s'); put('staff', $id, ['id' => $id, 'nm' => str($in['nm'] ?? '', 80), 'role' => str($in['role'] ?? '', 60), 'p' => ['dash']]);
  $pw = genpw(); q('INSERT INTO users(id,login,pass,role,ref) VALUES(?,?,?,?,?)', [nid('u'), $login, password_hash($pw, PASSWORD_DEFAULT), 'staff', $id]);
  out(['ok' => true, 'login' => $login, 'password' => $pw]);
}
default: fail('unknown', 404);
}
