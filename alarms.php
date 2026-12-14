<?php
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$u = $_SESSION['user'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $u['role'] === 'admin' && isset($_POST['resolve'])) {
    $st = $pdo->prepare('UPDATE alarms SET resolved_at = NOW() WHERE id = ? AND resolved_at IS NULL');
    $st->execute(array((int)$_POST['resolve']));
}

$where = $u['role'] === 'admin' ? '' : 'WHERE s.customer_id = ' . (int)$u['customer_id'];
$rows = $pdo->query(
    "SELECT a.*, s.name AS site_name
     FROM alarms a JOIN sites s ON s.id = a.site_id $where
     ORDER BY a.resolved_at IS NOT NULL, a.reported_at DESC LIMIT 200"
)->fetchAll();

require __DIR__ . '/inc/header.php';
?>
<div class="page-head"><h1>告警记录</h1><span class="muted">仅显示你有权限的站点</span></div>
<table class="tbl">
  <tr><th>时间</th><th>站点</th><th>代码</th><th>级别</th><th>内容</th><th>状态</th><?php if ($u['role'] === 'admin'): ?><th>操作</th><?php endif; ?></tr>
  <?php foreach ($rows as $a):
      $lvl = array('info' => 'offline', 'warning' => 'offline', 'critical' => 'alarm');
      $lvlName = array('info' => '提示', 'warning' => '警告', 'critical' => '严重'); ?>
  <tr>
    <td class="small"><?php echo h($a['reported_at']); ?></td>
    <td><?php echo h($a['site_name']); ?></td>
    <td><?php echo h($a['code']); ?></td>
    <td><span class="badge badge-<?php echo $lvl[$a['level']]; ?>"><?php echo $lvlName[$a['level']]; ?></span></td>
    <td><?php echo h($a['message']); ?></td>
    <td><?php echo $a['resolved_at'] ? '<span class="muted">已处理 ' . h($a['resolved_at']) . '</span>' : '<b style="color:var(--bad)">未处理</b>'; ?></td>
    <?php if ($u['role'] === 'admin'): ?>
    <td>
      <?php if (!$a['resolved_at']): ?>
      <form method="post" style="display:inline"><input type="hidden" name="resolve" value="<?php echo (int)$a['id']; ?>"><button class="btn btn-sm btn-ghost" type="submit">标记处理</button></form>
      <?php endif; ?>
    </td>
    <?php endif; ?>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="muted">暂无告警</td></tr><?php endif; ?>
</table>
<?php require __DIR__ . '/inc/footer.php'; ?>
