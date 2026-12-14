<?php
require_once __DIR__ . '/auth.php';
require_admin();
$pdo = db();
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act']) && $_POST['act'] === 'add') {
    $name = trim($_POST['name']);
    if ($name !== '') {
        $st = $pdo->prepare('INSERT INTO customers (name, contact, phone) VALUES (?,?,?)');
        $st->execute(array($name, trim($_POST['contact']), trim($_POST['phone'])));
        $msg = '客户已创建';
    } else {
        $msg = '客户名称不能为空';
    }
}

$rows = $pdo->query(
    'SELECT c.*,
            (SELECT COUNT(*) FROM sites s WHERE s.customer_id = c.id) AS site_count,
            (SELECT COUNT(*) FROM users u WHERE u.customer_id = c.id) AS user_count
     FROM customers c ORDER BY c.id'
)->fetchAll();
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>管理后台 · 客户管理</h1>
  <nav style="display:flex;gap:10px">
    <a href="admin_sites.php">站点</a>
    <a href="admin_users.php">用户</a>
    <a href="admin_customers.php"><b>客户</b></a>
  </nav>
</div>

<?php if ($msg): ?><div class="card" style="margin-bottom:14px;color:var(--ok)"><?php echo h($msg); ?></div><?php endif; ?>

<div class="card form-card">
  <h3 style="font-size:15px;margin-bottom:12px">新增客户</h3>
  <form method="post">
    <input type="hidden" name="act" value="add">
    <div class="form-row"><label>客户名称（产权方）</label><input name="name" required></div>
    <div class="form-row"><label>联系人</label><input name="contact"></div>
    <div class="form-row"><label>联系电话</label><input name="phone"></div>
    <button class="btn" type="submit">创建客户</button>
  </form>
</div>

<table class="tbl">
  <tr><th>ID</th><th>客户名称</th><th>联系人</th><th>电话</th><th>拥有站点数</th><th>关联账号数</th><th>创建时间</th></tr>
  <?php foreach ($rows as $c): ?>
  <tr>
    <td><?php echo (int)$c['id']; ?></td>
    <td><?php echo h($c['name']); ?></td>
    <td><?php echo h($c['contact']); ?></td>
    <td><?php echo h($c['phone']); ?></td>
    <td><?php echo (int)$c['site_count']; ?></td>
    <td><?php echo (int)$c['user_count']; ?></td>
    <td class="small"><?php echo h($c['created_at']); ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php require __DIR__ . '/inc/footer.php'; ?>
