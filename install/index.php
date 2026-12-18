<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$configPath = $root . '/config.php';
$done = file_exists($configPath);
$msg = '';
$err = '';
$mode = ($_GET['mode'] ?? '') === 'fresh' ? 'fresh' : 'connect';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$done) {
    $mode = ($_POST['mode'] ?? '') === 'fresh' ? 'fresh' : 'connect';
    $h = trim((string)($_POST['host'] ?? 'localhost'));
    $n = trim((string)($_POST['name'] ?? ''));
    $u = trim((string)($_POST['user'] ?? ''));
    $p = (string)($_POST['pass'] ?? '');
    try {
        if ($n === '' || $u === '') throw new RuntimeException('Database name and user are required.');
        $pdo = new PDO("mysql:host={$h};dbname={$n};charset=utf8mb4", $u, $p, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        if ($mode === 'connect') {
            $required = ['users','hosting_packages','services','domains','orders','invoices','tickets'];
            foreach ($required as $table) {
                $q = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
                if (!$q->fetchColumn()) throw new RuntimeException('The selected database is not an existing WebNexus Portal database. No changes were made.');
            }
        } else {
            $sql = file_get_contents(__DIR__ . '/schema.sql');
            if ($sql === false) throw new RuntimeException('Schema file is missing.');
            $pdo->exec($sql);
            $an = trim((string)($_POST['admin_name'] ?? ''));
            $ae = strtolower(trim((string)($_POST['admin_email'] ?? '')));
            $ap = (string)($_POST['admin_pass'] ?? '');
            if ($an === '' || !filter_var($ae, FILTER_VALIDATE_EMAIL) || strlen($ap) < 12) {
                throw new RuntimeException('For a fresh install, enter a valid administrator name, email and a password of at least 12 characters.');
            }
            $st = $pdo->prepare('INSERT INTO users(name,email,password_hash,role,status,created_at) VALUES(?,?,?,"admin","active",NOW())');
            $st->execute([$an,$ae,password_hash($ap, PASSWORD_DEFAULT)]);
        }
        $cfg = "<?php\ndeclare(strict_types=1);\nreturn " . var_export([
            'db'=>['host'=>$h,'name'=>$n,'user'=>$u,'pass'=>$p,'charset'=>'utf8mb4'],
            'app'=>['name'=>'WebNexus Portal','base_url'=>'https://portal.webnexus.gr']
        ], true) . ";\n";
        if (file_put_contents($configPath, $cfg, LOCK_EX) === false) throw new RuntimeException('Could not write config.php. Check folder permissions.');
        @chmod($configPath, 0600);
        $done = true;
        $msg = $mode === 'connect' ? 'Existing WebNexus database connected successfully. No schema or customer data was changed.' : 'Fresh installation completed.';
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus Portal Setup</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif;background:radial-gradient(circle at 15% 10%,#0d3150 0,transparent 30%),#050b14;color:#eef7ff;display:grid;place-items:center;padding:28px}.box{width:min(720px,100%);background:linear-gradient(145deg,#0b1726,#08111c);border:1px solid #1a3048;border-radius:22px;padding:34px;box-shadow:0 30px 90px #0008}.brand{display:flex;align-items:center;min-height:70px}.brand img{display:block;width:min(290px,78vw);height:auto;max-height:84px;object-fit:contain;object-position:left center}.tag{font-size:11px;letter-spacing:.18em;color:#5f7890;margin-top:6px}.badge{display:inline-block;margin:24px 0 4px;padding:6px 9px;border:1px solid #1e5368;border-radius:7px;color:#73e6f5;font-size:10px;font-weight:800}h1{font-size:34px;margin:12px 0 8px}p{color:#8296aa;line-height:1.6}.warn{border:1px solid #5d4722;background:#241c0c;color:#ffd17d;padding:13px;border-radius:10px;font-size:12px}.ok,.err{padding:13px;border-radius:10px;font-size:12px}.ok{border:1px solid #1d594a;background:#0b2821;color:#80e5c2}.err{border:1px solid #663041;background:#2a111a;color:#ff9db0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.full{grid-column:1/-1}label{display:block;font-size:11px;color:#91a5b8;margin:14px 0 6px}input{width:100%;height:48px;border:1px solid #21384f;border-radius:10px;background:#07111d;color:#fff;padding:0 13px;outline:none}input:focus{border-color:#35cfe9;box-shadow:0 0 0 3px #35cfe915}.btn{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 18px;border:0;border-radius:10px;background:linear-gradient(105deg,#29d3eb,#3d9ff5);color:#03111b;font-weight:900;text-decoration:none;cursor:pointer;margin-top:20px}.muted{font-size:11px;color:#587087}.switch{color:#70dff0;text-decoration:none;font-size:11px}@media(max-width:600px){.brand img{width:min(240px,72vw);max-height:70px}.box{padding:23px}.grid{grid-template-columns:1fr}.full{grid-column:auto}h1{font-size:28px}}
</style></head><body><main class="box"><div class="brand"><img src="../assets/img/webnexus-logo-official.png?v=0.2.7" alt="WebNexus — Build Connect Grow"></div><div class="tag">CLOUD PLATFORM · PORTAL v0.2.7</div>
<?php if($done): ?><span class="badge">READY</span><h1>Portal configuration found.</h1><div class="ok"><?=htmlspecialchars($msg ?: 'WebNexus Portal is configured and ready.',ENT_QUOTES,'UTF-8')?></div><a class="btn" href="../login.php">Open secure login →</a>
<?php else: ?><span class="badge"><?= $mode==='connect' ? 'SAFE RECOVERY' : 'FRESH INSTALL' ?></span><h1><?= $mode==='connect' ? 'Reconnect the existing Portal.' : 'Create a new Portal.' ?></h1>
<?php if($mode==='connect'): ?><div class="warn"><strong>Existing installation detected without config.php.</strong><br>This recovery mode only verifies and reconnects the existing database. It does not run schema.sql, recreate tables or create another administrator.</div><?php else: ?><div class="warn"><strong>Fresh install mode.</strong> This mode is only for a brand-new empty Portal database.</div><?php endif; ?>
<?php if($err): ?><div class="err" style="margin-top:14px"><?=htmlspecialchars($err,ENT_QUOTES,'UTF-8')?></div><?php endif; ?>
<form method="post" autocomplete="off"><input type="hidden" name="mode" value="<?=htmlspecialchars($mode,ENT_QUOTES,'UTF-8')?>"><div class="grid"><div><label>Database host</label><input name="host" value="localhost" required></div><div><label>Database name</label><input name="name" required></div><div><label>Database user</label><input name="user" required></div><div><label>Database password</label><input type="password" name="pass" required autocomplete="new-password"></div>
<?php if($mode==='fresh'): ?><div><label>Administrator name</label><input name="admin_name" required></div><div><label>Administrator email</label><input type="email" name="admin_email" required></div><div class="full"><label>Administrator password (12+ characters)</label><input type="password" minlength="12" name="admin_pass" required autocomplete="new-password"></div><?php endif; ?></div><button class="btn" type="submit"><?= $mode==='connect' ? 'Reconnect existing Portal →' : 'Install new Portal →' ?></button></form>
<p class="muted"><?= $mode==='connect' ? 'Need a genuinely new installation?' : 'Already have an existing WebNexus database?' ?> <a class="switch" href="?mode=<?= $mode==='connect'?'fresh':'connect' ?>"><?= $mode==='connect'?'Fresh install':'Safe recovery' ?></a></p>
<?php endif; ?></main></body></html>
