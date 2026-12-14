<?php
/**
 * 指令记录：远程关机/开机指令的下发与执行情况审计
 * 权限：admin 可见全部站点；customer 仅可见自有权属站点的指令
 */
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$u   = current_user();
$isAdmin = ($u['role'] === 'admin');

// 可见站点
$sites = user_sites($pdo, $u);
$siteMap = array();
foreach ($sites as $s) { $siteMap[(int)$s['id']] = $s; }

// 筛选条件
$fSite   = isset($_GET['site_id']) ? (int)$_GET['site_id'] : 0;
$fStatus = isset($_GET['status']) ? (string)$_GET['status'] : '';
$fCmd    = isset($_GET['cmd']) ? (string)$_GET['cmd'] : '';
$page    = max(1, (int)(isset($_GET['page']) ? $_GET['page'] : 1));
$perPage = 30;

$statusList = array('pending', 'sent', 'acked', 'failed', 'timeout');
$cmdList    = array('pcs_stop', 'pcs_start', 'bms_poweroff');

// 客户账号：限制在自有权属站点内
$visibleIds = array_keys($siteMap);
if (!$visibleIds) { $visibleIds = array(0); }
$in = implode(',', array_map('intval', $visibleIds));

$where = array("c.site_id IN ($in)");
$args  = array();
if ($fSite > 0 && isset($siteMap[$fSite])) {
    $where[] = 'c.site_id = ?';
    $args[]  = $fSite;
}
if (in_array($fStatus, $statusList, true)) {
    $where[] = 'c.status = ?';
    $args[]  = $fStatus;
}
if (in_array($fCmd, $cmdList, true)) {
    $where[] = 'c.cmd = ?';
    $args[]  = $fCmd;
}
$whereSql = 'WHERE ' . implode(' AND ', $where);

// 总数与分页
$st = $pdo->prepare("SELECT COUNT(*) FROM site_commands c $whereSql");
$st->execute($args);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
if ($page > $pages) { $page = $pages; }
$offset = ($page - 1) * $perPage;

$st = $pdo->prepare(
    "SELECT c.*, s.name AS site_name, s.sn AS site_sn FROM site_commands c "
    . 'JOIN sites s ON s.id = c.site_id ' . $whereSql
    . ' ORDER BY c.id DESC LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset);
$st->execute($args);
$rows = $st->fetchAll();

// 统计概览（当前筛选范围）
$st = $pdo->prepare(
    "SELECT c.status, COUNT(*) AS n FROM site_commands c $whereSql GROUP BY c.status");
$st->execute($args);
$stat = array();
foreach ($st->fetchAll() as $r) { $stat[$r['status']] = (int)$r['n']; }

$hasTree = true;
$curSiteForTree = $fSite;
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>指令记录</h1>
  <span class="muted">远程关机指令下发与执行审计，共 <?php echo $total; ?> 条</span>
</div>

<div class="kpi-grid">
  <div class="kpi blue"><div class="label">指令总数</div><div class="value"><?php echo $total; ?></div></div>
  <div class="kpi green"><div class="label">执行成功</div><div class="value"><?php echo isset($stat['acked']) ? $stat['acked'] : 0; ?></div></div>
  <div class="kpi orange"><div class="label">等待回执</div><div class="value"><?php echo (isset($stat['pending']) ? $stat['pending'] : 0) + (isset($stat['sent']) ? $stat['sent'] : 0); ?></div></div>
  <div class="kpi orange"><div class="label">失败 / 超时</div><div class="value"><?php echo (isset($stat['failed']) ? $stat['failed'] : 0) + (isset($stat['timeout']) ? $stat['timeout'] : 0); ?></div></div>
</div>

<form class="filter-bar" method="get">
  <div class="form-row">
    <label>站点</label>
    <select name="site_id">
      <option value="0">全部站点</option>
      <?php foreach ($sites as $s): ?>
      <option value="<?php echo (int)$s['id']; ?>" <?php echo $fSite === (int)$s['id'] ? 'selected' : ''; ?>>
        <?php echo h($s['name']); ?>
      </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-row">
    <label>指令类型</label>
    <select name="cmd">
      <option value="">全部类型</option>
      <?php foreach ($cmdList as $c): ?>
      <option value="<?php echo h($c); ?>" <?php echo $fCmd === $c ? 'selected' : ''; ?>><?php echo h(cmd_name($c)); ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-row">
    <label>状态</label>
    <select name="status">
      <option value="">全部状态</option>
      <?php foreach ($statusList as $s): $m = cmd_status_meta($s); ?>
      <option value="<?php echo h($s); ?>" <?php echo $fStatus === $s ? 'selected' : ''; ?>><?php echo h($m[0]); ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <button class="btn" type="submit">筛选</button>
  <a class="btn btn-ghost" href="admin_commands.php">重置</a>
</form>

<table class="tbl">
  <tr>
    <th>编号</th><th>下发时间</th><th>站点</th><th>指令</th><th>下发人</th>
    <th>原因</th><th>状态</th><th>回执</th>
  </tr>
  <?php foreach ($rows as $r): $m = cmd_status_meta($r['status']); ?>
  <tr>
    <td>#<?php echo (int)$r['id']; ?></td>
    <td class="small"><?php echo h($r['issued_at']); ?></td>
    <td>
      <?php if (can_access_site($pdo, $u, $r['site_id'])): ?>
      <a href="site.php?site_id=<?php echo (int)$r['site_id']; ?>"><?php echo h($r['site_name']); ?></a>
      <?php else: ?>
      <?php echo h($r['site_name']); ?>
      <?php endif; ?>
      <div class="muted small"><?php echo h($r['site_sn']); ?></div>
    </td>
    <td><b><?php echo h(cmd_name($r['cmd'])); ?></b></td>
    <td class="small"><?php echo h($r['issued_name']); ?></td>
    <td class="small"><?php echo h($r['reason'] !== '' ? $r['reason'] : '—'); ?></td>
    <td>
      <span class="badge badge-<?php echo h($m[1]); ?>"><?php echo h($m[0]); ?></span>
      <?php if ($r['ack_at']): ?><div class="muted small"><?php echo h($r['ack_at']); ?></div><?php endif; ?>
    </td>
    <td class="small">
      <?php if ($r['ack_code'] !== ''): ?><b><?php echo h($r['ack_code']); ?></b><br><?php endif; ?>
      <?php echo h($r['ack_result'] !== '' ? $r['ack_result'] : '—'); ?>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?>
  <tr><td colspan="8" class="muted">暂无符合条件的指令记录</td></tr>
  <?php endif; ?>
</table>

<?php if ($pages > 1): ?>
<div style="margin-top:16px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <?php
  $qs = $_GET;
  for ($p = 1; $p <= $pages; $p++):
      $qs['page'] = $p;
      $link = 'admin_commands.php?' . http_build_query($qs);
  ?>
  <?php if ($p === $page): ?>
  <span class="btn btn-sm" style="cursor:default"><?php echo $p; ?></span>
  <?php else: ?>
  <a class="btn btn-sm btn-ghost" href="<?php echo h($link); ?>"><?php echo $p; ?></a>
  <?php endif; ?>
  <?php endfor; ?>
  <span class="muted small">共 <?php echo $pages; ?> 页</span>
</div>
<?php endif; ?>

<?php require __DIR__ . '/inc/footer.php'; ?>
