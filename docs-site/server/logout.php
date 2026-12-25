<?php
require __DIR__ . '/auth.php';
docs_send_security_headers();
docs_boot(false);

if (!docs_is_signed_in()) {
    if (!empty($_COOKIE[DOCS_COOKIE_NAME])) {
        docs_sign_out();
    }
    header('Location: /login.php');
    exit;
}

$error  = '';
$status = 200;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (docs_verify_csrf($_POST['csrf_token'] ?? '')) {
        docs_sign_out();
        header('Clear-Site-Data: "cache"');
        header('Location: /login.php');
        exit;
    }
    $error  = 'Your sign-out check expired. Click Sign out below to confirm.';
    $status = 403;
}

$csrf = docs_csrf_token();
http_response_code($status);
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign out — Crystal Art School site guide</title>
<style>
:root{--ink:#2b2320;--muted:#6d615a;--line:#e2d9d1;--bg:#fbf8f5;--panel:#fff;--accent:#8a5a3b;--bad:#a6362b}
@media(prefers-color-scheme:dark){:root{--ink:#efe7e1;--muted:#a5968c;--line:#3a302b;--bg:#1c1715;--panel:#231d1a;--accent:#d0a077;--bad:#e08b7e}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;background:var(--bg);color:var(--ink);
 font:16px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",sans-serif;padding:24px}
.card{width:100%;max-width:388px;background:var(--panel);border:1px solid var(--line);
 border-radius:14px;padding:38px 34px 32px;box-shadow:0 14px 40px rgba(0,0,0,.07)}
h1{font-size:21px;margin:0 0 6px}
.sub{color:var(--muted);font-size:14px;margin:0 0 22px}
button{width:100%;padding:12px;font-size:15px;font-weight:600;color:#fff;
 background:var(--accent);border:0;border-radius:8px;cursor:pointer}
button:hover{filter:brightness(1.08)}
.err{margin:0 0 18px;padding:10px 13px;border:1px solid var(--bad);border-radius:8px;
 color:var(--bad);font-size:14px}
.cancel{display:block;margin-top:16px;text-align:center;color:var(--muted);font-size:14px;text-decoration:none}
.cancel:hover{text-decoration:underline;color:var(--ink)}
</style></head><body>
<form class="card" method="post" action="/logout.php">
  <h1>Sign out</h1>
  <p class="sub">Close your reading session on this browser.</p>
  <?php if ($error): ?><p class="err"><?= htmlspecialchars($error, ENT_QUOTES) ?></p><?php endif; ?>
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
  <button type="submit">Sign out</button>
  <a class="cancel" href="/">Cancel and return to guide</a>
</form>
</body></html>
