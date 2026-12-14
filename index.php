<?php
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$u = $_SESSION['user'];

$cols = 's.*, c.name AS customer_name, r.reported_at, r.soc, r.pv_power_kw, r.grid_power_kw,
         r.load_power_kw, r.battery_power_kw, r.daily_charge_kwh, r.daily_discharge_kwh,
         (SELECT COUNT(*) FROM alarms a WHERE a.site_id = s.id AND a.resolved_at IS NULL) AS alarm_count,
         (SELECT COUNT(*) FROM site_commands sc WHERE sc.site_id = s.id AND sc.status IN (\'pending\',\'sent\')) AS pending_cmd_count';
$from = 'FROM sites s
         LEFT JOIN customers c ON c.id = s.customer_id
         LEFT JOIN telemetry_realtime r ON r.site_id = s.id';
if ($u['role'] === 'admin') {
    $sites = $pdo->query("SELECT $cols $from ORDER BY s.id")->fetchAll();
} else {
    $st = $pdo->prepare("SELECT $cols $from WHERE s.customer_id = ? ORDER BY s.id");
    $st->execute(array($u['customer_id']));
    $sites = $st->fetchAll();
}
$statusName = array('online' => '在线', 'offline' => '离线', 'alarm' => '告警');
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>站点总览</h1>
  <span class="muted">共 <?php echo count($sites); ?> 个储能站点</span>
</div>

<?php if (!$sites): ?>
<div class="card">当前账号暂未关联任何站点，请联系管理员分配产权站点。</div>
<?php endif; ?>

<div class="grid cards">
<?php foreach ($sites as $s):
    $soc = $s['soc'] !== null ? (int)round((float)$s['soc']) : null; ?>
  <a class="card site-card" href="site.php?site_id=<?php echo (int)$s['id']; ?>">
    <div class="site-top">
      <div>
        <div class="site-name"><?php echo h($s['name']); ?></div>
        <div class="muted small">SN: <?php echo h($s['sn']); ?><?php if ($u['role'] === 'admin'): ?> · <?php echo h($s['customer_name'] !== '' ? $s['customer_name'] : '未分配客户'); ?><?php endif; ?></div>
      </div>
      <span class="badge badge-<?php echo $s['status']; ?>"><?php echo $statusName[$s['status']]; ?></span>
    </div>
    <?php if ($soc !== null): ?>
    <div class="soc-row">
      <span class="small">SOC</span>
      <div class="soc-bar"><i style="width:<?php echo $soc; ?>%"></i></div>
      <b><?php echo $soc; ?>%</b>
    </div>
    <div class="kpis">
      <div><span>光伏</span><b><?php echo fmt_kw($s['pv_power_kw']); ?></b></div>
      <div><span>电网</span><b><?php echo fmt_kw($s['grid_power_kw']); ?></b></div>
      <div><span>负载</span><b><?php echo fmt_kw($s['load_power_kw']); ?></b></div>
      <div><span>电池</span><b><?php echo fmt_kw($s['battery_power_kw']); ?></b></div>
    </div>
    <div class="muted small">
      上报：<?php echo h($s['reported_at'] !== null ? $s['reported_at'] : '—'); ?>
      · 今日充 <?php echo round((float)$s['daily_charge_kwh'], 1); ?> kWh
      / 放 <?php echo round((float)$s['daily_discharge_kwh'], 1); ?> kWh
    </div>
    <?php
    $gpsOk = ((int)$s['gps_fix'] === 1 && $s['last_lat'] !== null && $s['last_lng'] !== null
              && !empty($s['gps_fixed_at']) && (time() - strtotime($s['gps_fixed_at'])) < 1800);
    ?>
    <div class="site-gps">
      <?php if ($gpsOk): ?>
      <span class="gps-tag ok">⌖ 已定位</span>
      <span class="muted small"><?php echo h(number_format((float)$s['last_lat'], 5, '.', '')); ?>, <?php echo h(number_format((float)$s['last_lng'], 5, '.', '')); ?>
        · <?php echo h(date('m-d H:i', strtotime($s['gps_fixed_at']))); ?></span>
      <?php else: ?>
      <span class="gps-tag bad">⌖ 未定位</span>
      <span class="muted small"><?php echo $s['gps_fixed_at'] ? '最后定位 ' . h(date('m-d H:i', strtotime($s['gps_fixed_at']))) : '无定位记录'; ?></span>
      <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="muted" style="padding:16px 0">暂无上报数据，等待设备接入…</div>
    <?php endif; ?>
    <?php if ((int)$s['alarm_count'] > 0): ?>
    <div class="alarm-tip">⚠ 未处理告警 <?php echo (int)$s['alarm_count']; ?> 条</div>
    <?php endif; ?>
    <?php if ((int)$s['pending_cmd_count'] > 0): ?>
    <div class="cmd-tip">⚙ 有指令待设备确认</div>
    <?php endif; ?>
  </a>
<?php endforeach; ?>
</div>
<?php require __DIR__ . '/inc/footer.php'; ?>
