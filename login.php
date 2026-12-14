<?php
require_once __DIR__ . '/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim(isset($_POST['username']) ? $_POST['username'] : '');
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    $st = db()->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute(array($username));
    $user = $st->fetch();
    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = $user;
        header('Location: index.php');
        exit;
    }
    $err = '用户名或密码错误';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>登录 - 储能远程监控平台</title>
<link rel="stylesheet" href="inc/style.css">
</head>
<body>
<div class="login-wrap">
  <div class="login-card">
    <h1>⚡ 储能远程监控平台</h1>
    <div class="sub">工商业储能系统 · 远程数据监控</div>
    <?php if ($err): ?><div class="login-err"><?php echo h($err); ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <div class="form-row">
        <label>用户名</label>
        <input type="text" name="username" required autofocus>
      </div>
      <div class="form-row">
        <label>密码</label>
        <input type="password" name="password" required>
      </div>
      <button class="btn" type="submit" style="width:100%">登 录</button>
    </form>
    <div class="login-tip">
      管理员初始账号：admin / admin123<br>
      客户演示账号：custA / customer123（仅可查看自有产权站点）
    </div>
  </div>
</div>
</body>
</html>
