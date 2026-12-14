<?php
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$sites = user_sites($pdo, $_SESSION['user']);
if (!$sites) { http_response_code(403); exit('暂无可查看的站点'); }

// 目标站点：URL 指定或默认第一个可见站点
$site = null;
if (isset($_GET['site_id'])) {
    foreach ($sites as $s) { if ((int)$s['id'] === (int)$_GET['site_id']) { $site = $s; break; } }
}
if (!$site) $site = $sites[0];
$siteId = (int)$site['id'];

$PERIOD_CN = array('sharp' => '尖', 'peak' => '峰', 'flat' => '平', 'valley' => '谷');
$st = $pdo->prepare('SELECT r.* FROM regions r JOIN sites s ON s.region_id = r.id WHERE s.id = ?');
$st->execute(array($siteId));
$region = $st->fetch();

$st = $pdo->prepare(
    "SELECT tp.period, TIME_FORMAT(tp.start_time, '%H:%i') AS st, "
    . "IF(TIME_TO_SEC(tp.end_time)=0, '24:00', TIME_FORMAT(tp.end_time, '%H:%i')) AS et, tp.price "
    . 'FROM tariff_periods tp JOIN sites s ON s.region_id = tp.region_id '
    . 'WHERE s.id = ? ORDER BY tp.start_time');
$st->execute(array($siteId));
$tariffs = $st->fetchAll();

$st = $pdo->prepare('SELECT * FROM energy_stats_daily WHERE site_id = ? AND stat_date = CURDATE()');
$st->execute(array($siteId));
$today = $st->fetch();

$st = $pdo->prepare(
    'SELECT stat_month, pv_gen_kwh, pv_revenue, charge_kwh, discharge_kwh, '
    . 'arbitrage_revenue, total_revenue FROM energy_stats_monthly WHERE site_id = ? ORDER BY stat_month DESC LIMIT 12');
$st->execute(array($siteId));
$monthly = $st->fetchAll();

function money($v) { return $v === null ? '—' : '¥' . number_format((float)$v, 2); }
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>收益统计</h1>
  <span class="muted">峰谷套利 + 光伏发电收益（按时段电价核算）</span>
</div>

<?php if (count($sites) > 1): ?>
<div class="card" style="padding:12px 16px;margin-bottom:16px">
  <b>站点：</b>
  <?php foreach ($sites as $s): ?>
    <a href="stats.php?site_id=<?php echo (int)$s['id']; ?>" style="margin-right:14px;<?php echo (int)$s['id'] === $siteId ? 'font-weight:bold;color:#2563eb' : ''; ?>"><?php echo h($s['name']); ?></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="kpi-grid">
  <div class="kpi green"><div class="label">今日总收益</div><div class="value" id="k-total"><?php echo $today ? money($today['total_revenue']) : '—'; ?></div></div>
  <div class="kpi orange"><div class="label">今日峰谷套利</div><div class="value" id="k-arb"><?php echo $today ? money($today['arbitrage_revenue']) : '—'; ?></div></div>
  <div class="kpi blue"><div class="label">今日光伏收益</div><div class="value" id="k-pv"><?php echo $today ? money($today['pv_revenue']) : '—'; ?></div></div>
  <div class="kpi"><div class="label">今日光伏发电</div><div class="value" id="k-pvkwh"><?php echo $today ? round((float)$today['pv_gen_kwh'], 1) : '—'; ?><span class="unit">kWh</span></div></div>
  <div class="kpi"><div class="label">今日充电量</div><div class="value" id="k-ch"><?php echo $today ? round((float)$today['charge_kwh'], 1) : '—'; ?><span class="unit">kWh</span></div></div>
  <div class="kpi"><div class="label">今日放电量</div><div class="value" id="k-dis"><?php echo $today ? round((float)$today['discharge_kwh'], 1) : '—'; ?><span class="unit">kWh</span></div></div>
</div>

<div class="chart" style="margin-top:18px"><div id="chart-daily" class="chart-box"></div></div>

<div class="two-col" style="margin-top:18px">
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">按月统计（近 12 个月）</h3>
    <table class="tbl">
      <tr><th>月份</th><th>光伏发电</th><th>光伏收益</th><th>充电量</th><th>放电量</th><th>套利收益</th><th>总收益</th></tr>
      <?php foreach ($monthly as $m): ?>
      <tr>
        <td><?php echo h($m['stat_month']); ?></td>
        <td><?php echo round((float)$m['pv_gen_kwh'], 1); ?> kWh</td>
        <td><?php echo money($m['pv_revenue']); ?></td>
        <td><?php echo round((float)$m['charge_kwh'], 1); ?> kWh</td>
        <td><?php echo round((float)$m['discharge_kwh'], 1); ?> kWh</td>
        <td class="c-green"><?php echo money($m['arbitrage_revenue']); ?></td>
        <td><b><?php echo money($m['total_revenue']); ?></b></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$monthly): ?><tr><td colspan="7" class="muted">暂无月度统计数据</td></tr><?php endif; ?>
    </table>
  </div>
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">本站分时电价<?php echo $region ? '（' . h($region['name']) . '）' : '（未分配地域）'; ?></h3>
    <table class="tbl">
      <tr><th>时段</th><th>范围</th><th>电价</th></tr>
      <?php foreach ($tariffs as $t): ?>
      <tr>
        <td><span class="badge tariff-<?php echo $t['period']; ?>"><?php echo $PERIOD_CN[$t['period']]; ?></span></td>
        <td><?php echo h($t['st']); ?> – <?php echo h($t['et']); ?></td>
        <td><b><?php echo round((float)$t['price'], 4); ?></b> 元/kWh</td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$tariffs): ?><tr><td colspan="3" class="muted">未配置分时电价（tariff_periods 表）</td></tr><?php endif; ?>
    </table>
    <p class="muted small" style="margin-top:10px">统计口径：光伏收益按发电时段电价折算自发自用抵扣；套利收益 = 放电量×时段电价 − 充电量×时段电价。统计由服务端定时任务每 10 分钟重算。</p>
  </div>
</div>

<script>
var siteId = <?php echo $siteId; ?>;
var dailyChart = echarts.init(document.getElementById('chart-daily'));
window.addEventListener('resize', function () { dailyChart.resize(); });

function renderDaily(rows) {
  if (!rows.length) {
    dailyChart.setOption({ title: { text: '近 30 天收益', left: 'center', top: 'middle', textStyle: { color: '#94a3b8', fontSize: 14, fontWeight: 'normal' } } });
    return;
  }
  var dates = [], pv = [], arb = [], total = [];
  for (var i = 0; i < rows.length; i++) {
    dates.push(rows[i].stat_date.substring(5));
    pv.push(parseFloat(rows[i].pv_revenue));
    arb.push(parseFloat(rows[i].arbitrage_revenue));
    total.push(parseFloat(rows[i].total_revenue));
  }
  dailyChart.setOption({
    title: { text: '近 30 天收益（元）', left: 10, top: 6, textStyle: { fontSize: 14, color: '#64748b' } },
    tooltip: { trigger: 'axis', valueFormatter: function (v) { return '¥' + parseFloat(v).toFixed(2); } },
    legend: { top: 8, right: 20 },
    grid: { left: 60, right: 30, top: 48, bottom: 40 },
    xAxis: { type: 'category', data: dates },
    yAxis: { type: 'value', name: '元' },
    series: [
      { name: '光伏收益', type: 'bar', stack: 'r', data: pv, itemStyle: { color: '#2563eb' } },
      { name: '峰谷套利', type: 'bar', stack: 'r', data: arb, itemStyle: { color: '#f59e0b' } },
      { name: '总收益', type: 'line', data: total, smooth: true, symbol: 'circle', symbolSize: 6,
        lineStyle: { width: 2, color: '#059669' }, itemStyle: { color: '#059669' } }
    ]
  });
}

fetch('api/stats.php?site_id=' + siteId).then(function (r) { return r.json(); }).then(function (d) {
  renderDaily(d.daily || []);
}).catch(function () {});
</script>
<?php require __DIR__ . '/inc/footer.php'; ?>
