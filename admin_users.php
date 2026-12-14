<?php
require_once __DIR__ . '/auth.php';
require_admin();
$pdo = db();
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = isset($_POST['act']) ? $_POST['act'] : '';
    if ($act === 'add') {
        $username = trim($_POST['username']);
        $password = (string)$_POST['password'];
        $role     = $_POST['role'] === 'admin' ? 'admin' : 'customer';
        $custId   = $role === 'customer' && $_POST['customer_id'] !== '' ? (int)$_POST['customer_id'] : null;
        if ($username === '' || strlen($password) < 6) {
            $msg = '用户名不能为空，密码至少 6 位';
        } else {
            try {
                $st = $pdo->prepare('INSERT INTO users (username, password_hash, display_name, role, customer_id) VALUES (?,?,?,?,?)');
                $st->execute(array($username, password_hash($password, PASSWORD_DEFAULT), trim($_POST['display_name']), $role, $custId));
                $msg = '用户已创建';
            } catch (PDOException $e) {
                $msg = '创建失败：用户名可能已存在';
            }
        }
    } elseif ($act === 'reset') {
        $password = (string)$_POST['password'];
        if (strlen($password) < 6) {
            $msg = '新密码至少 6 位';
        } else {
            $st = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $st->execute(array(password_hash($password, PASSWORD_DEFAULT), (int)$_POST['id']));
            $msg = '密码已重置';
        }
    } elseif ($act === 'del') {
        if ((int)$_POST['id'] === (int)$_SESSION['user']['id']) {
            $msg = '不能删除当前登录账号';
        } else {
            $st = $pdo->prepare('DELETE FROM users WHERE id = ?');
            $st->execute(array((int)$_POST['id']));
            $msg = '用户已删除';
        }
    }
}

$users = $pdo->query(
    'SELECT u.*, c.name AS customer_name FROM users u
     LEFT JOIN customers c ON c.id = u.customer_id ORDER BY u.id'
)->fetchAll();
$customers = $pdo->query('SELECT id, name FROM customers ORDER BY name')->fetchAll();
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>管理后台 · 用户管理</h1>
  <nav style="display:flex;gap:10px">
    <a href="admin_sites.php">站点</a>
    <a href="admin_users.php"><b>用户</b></a>
    <a href="admin_customers.php">客户</a>
  </nav>
</div>

<?php if ($msg): ?><div class="card" style="margin-bottom:14px;color:var(--ok)"><?php echo h($msg); ?></div><?php endif; ?>

<div class="card form-card">
  <h3 style="font-size:15px;margin-bottom:12px">新增用户</h3>
  <form method="post">
    <input type="hidden" name="act" value="add">
    <div class="form-row"><label>用户名</label><input name="username" required></div>
    <div class="form-row"><label>显示名称</label><input name="display_name"></div>
    <div class="form-row"><label>初始密码（≥6 位）</label><input type="text" name="password" required></div>
    <div class="form-row"><label>角色</label>
      <select name="role">
        <option value="customer">客户（仅查看自有产权站点）</option>
        <option value="admin">管理员（全部权限）</option>
      </select>
    </div>
    <div class="form-row"><label>关联客户（客户角色必选）</label>
      <select name="customer_id">
        <option value="">不关联</option>
        <?php foreach ($customers as $c): ?>
        <option value="<?php echo (int)$c['id']; ?>"><?php echo h($c['name']); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn" type="submit">创建用户</button>
  </form>
</div>

<table class="tbl">
  <tr><th>ID</th><th>用户名</th><th>显示名</th><th>角色</th><th>关联客户</th><th>创建时间</th><th>操作</th></tr>
  <?php foreach ($users as $usr): ?>
  <tr>
    <td><?php echo (int)$usr['id']; ?></td>
    <td><?php echo h($usr['username']); ?></td>
    <td><?php echo h($usr['display_name']); ?></td>
    <td><?php echo $usr['role'] === 'admin' ? '管理员' : '客户'; ?></td>
    <td><?php echo h($usr['customer_name'] !== '' ? $usr['customer_name'] : '—'); ?></td>
    <td class="small"><?php echo h($usr['created_at']); ?></td>
    <td>
      <form method="post" style="display:inline" onsubmit="return confirm('确认重置该用户密码？')">
        <input type="hidden" name="act" value="reset"><input type="hidden" name="id" value="<?php echo (int)$usr['id']; ?>">
        <input type="hidden" name="password" value="NewPass@123">
        <button class="btn btn-sm btn-ghost" type="submit">重置密码</button>
      </form>
      <form method="post" style="display:inline" onsubmit="return confirm('确认删除该用户？')">
        <input type="hidden" name="act" value="del"><input type="hidden" name="id" value="<?php echo (int)$usr['id']; ?>">
        <button class="btn btn-sm btn-danger" type="submit">删除</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<p class="muted small" style="margin-top:10px">重置密码后新密码为 <b>NewPass@123</b>，请通知用户登录后通过右上角「修改密码」（profile.php）自行更换。</p>
<?php require __DIR__ . '/inc/footer.php'; ?>
