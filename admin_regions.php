<?php
require_once __DIR__ . '/auth.php';
require_admin();
$pdo = db();
$msg = '';
$PERIOD_CN = array('sharp' => '尖', 'peak' => '峰', 'flat' => '平', 'valley' => '谷');

function _tf($t) { return ($t === '00:00:00' || $t === '00:00') ? '24:00' : substr($t, 0, 5); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = isset($_POST['act']) ? $_POST['act'] : '';
    try {
        if ($act === 'region_add') {
            $name = trim($_POST['name']);
            $remark = trim($_POST['remark']);
            if ($name === '') throw new Exception('地域名称不能为空');
            $st = $pdo->prepare('INSERT INTO regions (name, remark) VALUES (?,?)');
            $st->execute(array($name, $remark));
            $msg = '地域已添加（请在下方配置分时电价）';
        } elseif ($act === 'region_del') {
            $id = (int)$_POST['id'];
            $st = $pdo->prepare('SELECT COUNT(*) AS n FROM sites WHERE region_id = ?');
            $st->execute(array($id));
            if ((int)$st->fetch()['n'] > 0) throw new Exception('该地域下仍有关联站点，请先转移站点');
            $pdo->prepare('DELETE FROM regions WHERE id = ?')->execute(array($id));
            $msg = '地域已删除';
        } elseif ($act === 'tariff_add') {
            $rid = (int)$_POST['region_id'];
            $period = $_POST['period'];
            $start = $_POST['start_time'];
            $end = $_POST['end_time'];
            $price = (float)$_POST['price'];
            if (!in_array($period, array('sharp', 'peak', 'flat', 'valley'), true) || $start === '' || $end === '') {
                throw new Exception('时段参数不完整');
            }
            if ($start === $end) throw new Exception('开始与结束时刻不能相同');
            $st = $pdo->prepare('INSERT IGNORE INTO tariff_periods (region_id, period, start_time, end_time, price) VALUES (?,?,?,?,?)');
            $st->execute(array($rid, $period, $start, $end === '24:00' ? '00:00:00' : $end, $price));
            $msg = '电价时段已添加';
        } elseif ($act === 'tariff_del') {
            $pdo->prepare('DELETE FROM tariff_periods WHERE region_id = ? AND start_time = ? AND period = ?')
                ->execute(array((int)$_POST['region_id'], $_POST['start_time'], $_POST['period']));
            $msg = '电价时段已删除';
        } elseif ($act === 'assign_sites') {
            $map = isset($_POST['site_region']) && is_array($_POST['site_region']) ? $_POST['site_region'] : array();
            $st = $pdo->prepare('UPDATE sites SET region_id = ? WHERE id = ?');
            $n = 0;
            foreach ($map as $sid => $rid) {
                $rid = (int)$rid;
                $st->execute(array($rid > 0 ? $rid : null, (int)$sid));
                $n++;
            }
            $msg = '已更新 ' . $n . ' 个站点的地域关联';
        }
    } catch (Exception $e) {
        $msg = '操作失败：' . $e->getMessage();
    }
}

$regions = $pdo->query('SELECT * FROM regions ORDER BY id')->fetchAll();
$tariffs = $pdo->query(
    "SELECT region_id, period, TIME_FORMAT(start_time, '%H:%i') AS st, "
    . "IF(TIME_TO_SEC(end_time)=0, '24:00', TIME_FORMAT(end_time, '%H:%i')) AS et, price "
    . 'FROM tariff_periods ORDER BY region_id, start_time')->fetchAll();
$byRegion = array();
foreach ($tariffs as $t) { $byRegion[$t['region_id']][] = $t; }
$sites = $pdo->query('SELECT id, name, sn, region_id FROM sites ORDER BY id')->fetchAll();

require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>管理后台 · 电价地域</h1>
  <nav style="display:flex;gap:10px">
    <a href="admin_sites.php">站点</a>
    <a href="admin_users.php">用户</a>
    <a href="admin_customers.php">客户</a>
    <a href="admin_regions.php"><b>电价地域</b></a>
  </nav>
</div>

<?php if ($msg): ?><div class="card" style="margin-bottom:14px;color:var(--ok)"><?php echo h($msg); ?></div><?php endif; ?>

<div class="card form-card">
  <h3 style="font-size:15px;margin-bottom:12px">新增地域</h3>
  <form method="post" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="act" value="region_add">
    <div class="form-row" style="margin-bottom:0"><label>地域名称</label><input name="name" required placeholder="如：江苏工商业"></div>
    <div class="form-row" style="margin-bottom:0"><label>备注</label><input name="remark" placeholder="选填"></div>
    <button class="btn" type="submit">添加地域</button>
  </form>
</div>

<?php foreach ($regions as $r): ?>
<div class="card" style="margin-top:16px">
  <h3 style="font-size:15px;margin-bottom:10px">
    <?php echo h($r['name']); ?>
    <span class="muted small"><?php echo h($r['remark']); ?></span>
    <form method="post" style="display:inline;margin-left:auto" onsubmit="return confirm('确认删除该地域及其电价配置？')">
      <input type="hidden" name="act" value="region_del"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
      <button class="btn btn-sm btn-danger" type="submit">删除地域</button>
    </form>
  </h3>
  <table class="tbl">
    <tr><th>时段</th><th>范围</th><th>电价</th><th>操作</th></tr>
    <?php foreach (isset($byRegion[$r['id']]) ? $byRegion[$r['id']] : array() as $t): ?>
    <tr>
      <td><span class="badge tariff-<?php echo $t['period']; ?>"><?php echo $PERIOD_CN[$t['period']]; ?></span></td>
      <td><?php echo h($t['st']); ?> – <?php echo h($t['et']); ?></td>
      <td><b><?php echo round((float)$t['price'], 4); ?></b> 元/kWh</td>
      <td>
        <form method="post" style="display:inline" onsubmit="return confirm('确认删除该时段？')">
          <input type="hidden" name="act" value="tariff_del">
          <input type="hidden" name="region_id" value="<?php echo (int)$r['id']; ?>">
          <input type="hidden" name="start_time" value="<?php echo h($t['st']); ?>">
          <input type="hidden" name="period" value="<?php echo h($t['period']); ?>">
          <button class="btn btn-sm btn-ghost" type="submit">删除</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!isset($byRegion[$r['id']])): ?><tr><td colspan="4" class="muted">尚未配置时段</td></tr><?php endif; ?>
  </table>
  <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-top:10px">
    <input type="hidden" name="act" value="tariff_add">
    <input type="hidden" name="region_id" value="<?php echo (int)$r['id']; ?>">
    <div class="form-row" style="margin-bottom:0"><label>时段</label>
      <select name="period">
        <option value="sharp">尖</option><option value="peak">峰</option>
        <option value="flat">平</option><option value="valley">谷</option>
      </select>
    </div>
    <div class="form-row" style="margin-bottom:0"><label>开始</label><input type="time" name="start_time" required></div>
    <div class="form-row" style="margin-bottom:0"><label>结束</label><input type="time" name="end_time" required> <span class="muted small">次日零点选 00:00</span></div>
    <div class="form-row" style="margin-bottom:0"><label>电价 (元/kWh)</label><input type="number" step="0.0001" min="0" name="price" required></div>
    <button class="btn btn-sm" type="submit">添加时段</button>
  </form>
</div>
<?php endforeach; ?>

<div class="card" style="margin-top:16px">
  <h3 style="font-size:15px;margin-bottom:10px">站点与地域关联</h3>
  <form method="post">
    <input type="hidden" name="act" value="assign_sites">
    <table class="tbl">
      <tr><th>站点</th><th>SN</th><th>所属地域</th></tr>
      <?php foreach ($sites as $s): ?>
      <tr>
        <td><?php echo h($s['name']); ?></td>
        <td class="small"><?php echo h($s['sn']); ?></td>
        <td>
          <select name="site_region[<?php echo (int)$s['id']; ?>]">
            <option value="">未分配</option>
            <?php foreach ($regions as $r): ?>
            <option value="<?php echo (int)$r['id']; ?>" <?php echo (int)$s['region_id'] === (int)$r['id'] ? 'selected' : ''; ?>><?php echo h($r['name']); ?></option>
            <?php endforeach; ?>
          </select>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <button class="btn" type="submit" style="margin-top:12px">保存站点关联</button>
  </form>
</div>
<?php require __DIR__ . '/inc/footer.php'; ?>
