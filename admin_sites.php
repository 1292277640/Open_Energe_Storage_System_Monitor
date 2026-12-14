<?php
require_once __DIR__ . '/auth.php';
require_admin();
$pdo = db();
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = isset($_POST['act']) ? $_POST['act'] : '';
    if ($act === 'add' || $act === 'edit') {
        $sn      = trim($_POST['sn']);
        $name    = trim($_POST['name']);
        $addr    = trim($_POST['address']);
        $powerKw = (float)$_POST['rated_power_kw'];
        $capKwh  = (float)$_POST['capacity_kwh'];
        $custId  = $_POST['customer_id'] !== '' ? (int)$_POST['customer_id'] : null;
        $regId   = $_POST['region_id'] !== '' ? (int)$_POST['region_id'] : null;
        if ($sn === '' || $name === '') {
            $msg = 'SN 与站点名称不能为空';
        } else {
            if ($act === 'add') {
                $st = $pdo->prepare('INSERT INTO sites (sn, name, address, rated_power_kw, capacity_kwh, customer_id, region_id) VALUES (?,?,?,?,?,?,?)');
                $st->execute(array($sn, $name, $addr, $powerKw, $capKwh, $custId, $regId));
            } else {
                $st = $pdo->prepare('UPDATE sites SET sn=?, name=?, address=?, rated_power_kw=?, capacity_kwh=?, customer_id=?, region_id=? WHERE id=?');
                $st->execute(array($sn, $name, $addr, $powerKw, $capKwh, $custId, $regId, (int)$_POST['id']));
            }
            $msg = '站点已保存';
        }
    } elseif ($act === 'del') {
        $st = $pdo->prepare('DELETE FROM sites WHERE id = ?');
        $st->execute(array((int)$_POST['id']));
        $msg = '站点已删除';
    }
}

$customers = $pdo->query('SELECT id, name FROM customers ORDER BY name')->fetchAll();
$regions = $pdo->query('SELECT id, name FROM regions ORDER BY name')->fetchAll();
$sites = $pdo->query(
    'SELECT s.*, c.name AS customer_name,
            (SELECT COUNT(*) FROM alarms a WHERE a.site_id = s.id AND a.resolved_at IS NULL) AS alarm_count
     FROM sites s LEFT JOIN customers c ON c.id = s.customer_id ORDER BY s.id'
)->fetchAll();

$edit = null;
if (isset($_GET['edit'])) {
    $st = $pdo->prepare('SELECT * FROM sites WHERE id = ?');
    $st->execute(array((int)$_GET['edit']));
    $edit = $st->fetch();
}
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>管理后台 · 站点管理</h1>
  <nav style="display:flex;gap:10px">
    <a href="admin_sites.php"><b>站点</b></a>
    <a href="admin_users.php">用户</a>
    <a href="admin_customers.php">客户</a>
    <a href="admin_regions.php">电价地域</a>
  </nav>
</div>

<?php if ($msg): ?><div class="card" style="margin-bottom:14px;color:var(--ok)"><?php echo h($msg); ?></div><?php endif; ?>

<div class="card form-card">
  <h3 style="font-size:15px;margin-bottom:12px"><?php echo $edit ? '编辑站点' : '新增站点'; ?><?php if ($edit): ?>（<?php echo h($edit['name']); ?>）<?php endif; ?></h3>
  <form method="post">
    <input type="hidden" name="act" value="<?php echo $edit ? 'edit' : 'add'; ?>">
    <?php if ($edit): ?><input type="hidden" name="id" value="<?php echo (int)$edit['id']; ?>"><?php endif; ?>
    <div class="form-row"><label>站点 SN（MQTT 主题标识）</label><input name="sn" required value="<?php echo $edit ? h($edit['sn']) : ''; ?>" placeholder="如 ESS20260901001"></div>
    <div class="form-row"><label>站点名称</label><input name="name" required value="<?php echo $edit ? h($edit['name']) : ''; ?>"></div>
    <div class="form-row"><label>地址</label><input name="address" value="<?php echo $edit ? h($edit['address']) : ''; ?>"></div>
    <div class="form-row"><label>额定功率 (kW)</label><input type="number" step="0.01" name="rated_power_kw" value="<?php echo $edit ? h($edit['rated_power_kw']) : '0'; ?>"></div>
    <div class="form-row"><label>电池容量 (kWh)</label><input type="number" step="0.01" name="capacity_kwh" value="<?php echo $edit ? h($edit['capacity_kwh']) : '0'; ?>"></div>
    <div class="form-row"><label>产权客户</label>
      <select name="customer_id">
        <option value="">未分配</option>
        <?php foreach ($customers as $c): ?>
        <option value="<?php echo (int)$c['id']; ?>" <?php echo $edit && (int)$edit['customer_id'] === (int)$c['id'] ? 'selected' : ''; ?>><?php echo h($c['name']); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-row"><label>电价地域</label>
      <select name="region_id">
        <option value="">未分配（不计收益）</option>
        <?php foreach ($regions as $r): ?>
        <option value="<?php echo (int)$r['id']; ?>" <?php echo $edit && (int)$edit['region_id'] === (int)$r['id'] ? 'selected' : ''; ?>><?php echo h($r['name']); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn" type="submit">保存</button>
    <?php if ($edit): ?><a class="btn btn-ghost" href="admin_sites.php">取消编辑</a><?php endif; ?>
  </form>
</div>

<table class="tbl">
  <tr><th>ID</th><th>SN</th><th>名称</th><th>地址</th><th>功率/容量</th><th>产权客户</th><th>状态</th><th>最近上报</th><th>操作</th></tr>
  <?php foreach ($sites as $s): ?>
  <tr>
    <td><?php echo (int)$s['id']; ?></td>
    <td><?php echo h($s['sn']); ?></td>
    <td><?php echo h($s['name']); ?></td>
    <td class="small"><?php echo h($s['address']); ?></td>
    <td><?php echo round((float)$s['rated_power_kw']); ?>kW / <?php echo round((float)$s['capacity_kwh']); ?>kWh</td>
    <td><?php echo h($s['customer_name'] !== '' ? $s['customer_name'] : '未分配'); ?></td>
    <td><?php echo h($s['status']); ?><?php echo (int)$s['alarm_count'] ? ' (⚠' . (int)$s['alarm_count'] . ')' : ''; ?></td>
    <td class="small"><?php echo h($s['last_seen'] !== null ? $s['last_seen'] : '—'); ?></td>
    <td>
      <a class="btn btn-sm btn-ghost" href="admin_sites.php?edit=<?php echo (int)$s['id']; ?>">编辑</a>
      <form method="post" style="display:inline" onsubmit="return confirm('确认删除站点及其所有数据？')">
        <input type="hidden" name="act" value="del"><input type="hidden" name="id" value="<?php echo (int)$s['id']; ?>">
        <button class="btn btn-sm btn-danger" type="submit">删除</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php require __DIR__ . '/inc/footer.php'; ?>
