<?php
// One-time setup: creates tables and the first admin. Refuses once an admin exists.
declare(strict_types=1);
$CFG_FILE = getenv('RW_CONFIG') ?: dirname(__DIR__) . '/rightway_config.php';
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');
function page(string $body) { echo '<!DOCTYPE html><html lang="bn"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RIGHTWAY CLUB সেটআপ</title><style>body{font:17px/1.6 system-ui,sans-serif;background:#fbf8f6;color:#1c1414;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}form,div.c{background:#fff;padding:28px;border-radius:18px;box-shadow:0 10px 30px rgba(62,10,22,.1);max-width:420px;width:100%;display:grid;gap:14px}input{font:16px system-ui;padding:12px;border:1.5px solid #ddd;border-radius:12px}button{font:700 16px system-ui;padding:12px;border:0;border-radius:999px;background:#6e1428;color:#fff;cursor:pointer}h1{margin:0;font-size:24px;color:#6e1428}.e{color:#b00020}</style></head><body>' . $body . '</body></html>'; exit; }
if (!is_file($CFG_FILE)) page('<div class="c"><h1>কনফিগ ফাইল নেই</h1><p>ডেটাবেস কনফিগ এখনো সার্ভারে রাখা হয়নি।</p></div>');
$CFG = require $CFG_FILE;
if (!hash_equals((string)($CFG['setup'] ?? ''), (string)($_GET['k'] ?? '')) || empty($CFG['setup'])) page('<div class="c"><h1>অনুমতি নেই</h1><p>সঠিক সেটআপ লিংক ব্যবহার করুন।</p></div>');
$pdo = new PDO($CFG['dsn'], $CFG['user'] ?? null, $CFG['pass'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE IF NOT EXISTS docs (coll VARCHAR(20) NOT NULL, id VARCHAR(40) NOT NULL, data TEXT NOT NULL, PRIMARY KEY (coll, id))');
$pdo->exec('CREATE TABLE IF NOT EXISTS users (id VARCHAR(40) PRIMARY KEY, login VARCHAR(40) NOT NULL UNIQUE, pass VARCHAR(255) NOT NULL, role VARCHAR(10) NOT NULL, ref VARCHAR(40))');
$pdo->exec('CREATE TABLE IF NOT EXISTS attempts (ip VARCHAR(64) NOT NULL, t INT NOT NULL)');
if (str_starts_with($CFG['dsn'], 'mysql')) { try { $pdo->exec('ALTER TABLE docs CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); $pdo->exec('ALTER TABLE docs MODIFY data MEDIUMTEXT NOT NULL'); } catch (Throwable $e) {} }
$has = $pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
if ($has) page('<div class="c"><h1>সেটআপ হয়ে গেছে</h1><p>অ্যাডমিন অ্যাকাউন্ট আগেই তৈরি। <a href="/#admin">অ্যাডমিন প্যানেলে যান</a>।</p></div>');
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $login = preg_replace('/[^0-9a-zA-Z_@.]/', '', (string)($_POST['login'] ?? ''));
  $p1 = (string)($_POST['p1'] ?? ''); $p2 = (string)($_POST['p2'] ?? '');
  if ($login === '' || strlen($login) > 40) $err = 'ইউজারনেম দিন (ইংরেজি অক্ষর বা সংখ্যা)।';
  elseif (mb_strlen($p1) < 10) $err = 'পাসওয়ার্ড কমপক্ষে ১০ অক্ষরের হতে হবে।';
  elseif ($p1 !== $p2) $err = 'দুটো পাসওয়ার্ড মেলেনি।';
  else {
    $pdo->prepare('INSERT INTO users(id,login,pass,role,ref) VALUES(?,?,?,?,?)')->execute(['u' . bin2hex(random_bytes(6)), $login, password_hash($p1, PASSWORD_DEFAULT), 'admin', null]);
    $seed = [
      'plans' => [['n' => ['bn' => 'সাধারণ সদস্য', 'en' => 'General'], 'fee' => 500, 'mo' => 12], ['n' => ['bn' => 'প্রিমিয়াম সদস্য', 'en' => 'Premium'], 'fee' => 1500, 'mo' => 12], ['n' => ['bn' => 'কর্পোরেট সদস্য', 'en' => 'Corporate'], 'fee' => 5000, 'mo' => 12]],
      'comm' => array_map(fn($r) => ['r' => $r, 'nm' => ''], [['bn' => 'সভাপতি', 'en' => 'President'], ['bn' => 'সহ-সভাপতি', 'en' => 'Vice president'], ['bn' => 'সাধারণ সম্পাদক', 'en' => 'General secretary'], ['bn' => 'কোষাধ্যক্ষ', 'en' => 'Treasurer'], ['bn' => 'সাংগঠনিক সম্পাদক', 'en' => 'Organising secretary']]),
      'set' => ['name' => 'RIGHTWAY CLUB', 'phone' => '', 'wa' => '', 'email' => '', 'fb' => '', 'addr' => 'ঢাকা, বাংলাদেশ', 'otp' => false],
      'gal' => [],
    ];
    $ins = $pdo->prepare('INSERT INTO docs(coll,id,data) VALUES(?,?,?)');
    foreach ($seed as $k => $v) { $pdo->prepare('DELETE FROM docs WHERE coll=? AND id=?')->execute(['cfg', $k]); $ins->execute(['cfg', $k, json_encode(['_k' => $k, 'v' => $v], JSON_UNESCAPED_UNICODE)]); }
    foreach ([['l1', 'অনলাইন ব্যবসা', 'Online business'], ['l2', 'AI', 'AI']] as $t) { $pdo->prepare('DELETE FROM docs WHERE coll=? AND id=?')->execute(['learn', $t[0]]); $ins->execute(['learn', $t[0], json_encode(['id' => $t[0], 't' => ['bn' => $t[1], 'en' => $t[2]], 'v' => []], JSON_UNESCAPED_UNICODE)]); }
    page('<div class="c"><h1>সেটআপ সম্পন্ন ✓</h1><p>অ্যাডমিন অ্যাকাউন্ট তৈরি হয়েছে। এখন <a href="/#admin">অ্যাডমিন প্যানেলে</a> গিয়ে এই ইউজারনেম ও পাসওয়ার্ড দিয়ে লগইন করুন।</p></div>');
  }
}
page('<form method="post" action="?k=' . htmlspecialchars((string)$_GET['k']) . '"><h1>প্রথম অ্যাডমিন অ্যাকাউন্ট</h1><p>এটা একবারই করতে হবে। পাসওয়ার্ড কাউকে দেবেন না।</p>' . ($err ? '<p class="e">' . htmlspecialchars($err) . '</p>' : '') . '<label>ইউজারনেম<br><input name="login" required autocomplete="username" value="admin"></label><label>পাসওয়ার্ড (কমপক্ষে ১০ অক্ষর)<br><input name="p1" type="password" required autocomplete="new-password"></label><label>আবার পাসওয়ার্ড<br><input name="p2" type="password" required autocomplete="new-password"></label><button>অ্যাকাউন্ট তৈরি করুন</button></form>');
