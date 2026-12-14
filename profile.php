<?php
/**
 * 个人中心：当前登录用户修改自己的密码（所有角色可用）
 */
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$u = current_user();
$msg = '';
$ok = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = (string)$_POST['old_password'];
    $new = (string)$_POST['new_password'];
    $confirm = (string)$_POST['confirm_password'];

    $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $st->execute(array((int)$u['id']));
    $row = $st->fetch();

    if (!$row || !password_verify($old, $row['password_hash'])) {
        $msg = '当前密码不正确';
    } elseif (strlen($new) < 6) {
        $msg = '新密码至少 6 位';
    } elseif ($new !== $confirm) {
        $msg = '两次输入的新密码不一致';
    } elseif ($new === $old) {
        $msg = '新密码不能与当前密码相同';
    } else {
        $st = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $st->execute(array(password_hash($new, PASSWORD_DEFAULT), (int)$u['id']));
        $msg = '密码修改成功，下次登录请使用新密码';
        $ok = true;
    }
}

require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>个人中心 · 修改密码</h1>
</div>

<?php if ($msg): ?><div class="card" style="margin-bottom:14px;color:<?php echo $ok ? 'var(--ok)' : '#dc2626'; ?>"><?php echo h($msg); ?></div><?php endif; ?>

<div class="card form-card" style="max-width:480px">
  <p class="muted" style="margin-top:0">
    账号：<b><?php echo h($u['username']); ?></b>
    （<?php echo $u['role'] === 'admin' ? '管理员' : '客户'; ?><?php echo isset($u['display_name']) && $u['display_name'] !== '' ? ' · ' . h($u['display_name']) : ''; ?>）
  </p>
  <form method="post" autocomplete="off">
    <div class="form-row"><label>当前密码</label><input type="password" name="old_password" required></div>
    <div class="form-row"><label>新密码（≥6 位）</label><input type="password" name="new_password" minlength="6" required></div>
    <div class="form-row"><label>确认新密码</label><input type="password" name="confirm_password" minlength="6" required></div>
    <button class="btn" type="submit">保存新密码</button>
  </form>
  <p class="muted small" style="margin-bottom:0">修改后当前登录会话仍然有效，下次登录请使用新密码。</p>
</div>
<?php require __DIR__ . '/inc/footer.php'; ?>
