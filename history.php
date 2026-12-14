<?php
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$sites = user_sites($pdo, $_SESSION['user']);
if (!$sites) { http_response_code(403); exit('当前账号暂无站点'); }

$siteId = (int)(isset($_GET['site_id']) ? $_GET['site_id'] : $sites[0]['id']);
$ok = false;
foreach ($sites as $s) { if ((int)$s['id'] === $siteId) { $ok = true; break; } }
if (!$ok) { http_response_code(403); exit('无权访问该站点'); }
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1>历史曲线</h1>
  <form method="get" style="display:flex;gap:8px;align-items:center">
    <select name="site_id" onchange="this.form.submit()">
      <?php foreach ($sites as $s): ?>
      <option value="<?php echo (int)$s['id']; ?>" <?php echo (int)$s['id'] === $siteId ? 'selected' : ''; ?>><?php echo h($s['name']); ?></option>
      <?php endforeach; ?>
    </select>
  </form>
  <div style="margin-left:auto" id="range-btns">
    <button class="btn btn-sm btn-ghost" data-r="today">今天</button>
    <button class="btn btn-sm btn-ghost" data-r="24h">近24小时</button>
    <button class="btn btn-sm btn-ghost" data-r="7d">近7天</button>
    <button class="btn btn-sm btn-ghost" data-r="30d">近30天</button>
  </div>
</div>

<div class="chart"><div id="chart-soc" class="chart-box"></div></div>
<div class="chart"><div id="chart-power" class="chart-box"></div></div>

<script>
var siteId = <?php echo $siteId; ?>;
var socChart = echarts.init(document.getElementById('chart-soc'));
var pwrChart = echarts.init(document.getElementById('chart-power'));
window.addEventListener('resize', function () { socChart.resize(); pwrChart.resize(); });

function axisOpt(title, series) {
  return {
    title: { text: title, left: 10, top: 6, textStyle: { fontSize: 14, color: '#64748b' } },
    tooltip: { trigger: 'axis' },
    legend: { top: 8, right: 20 },
    grid: { left: 50, right: 50, top: 48, bottom: 40 },
    xAxis: { type: 'category', data: series.times, axisLabel: { fontSize: 11 } },
    yAxis: series.y2
      ? [{ type: 'value', name: '' }, { type: 'value', name: '' }]
      : [{ type: 'value' }],
    series: series.list
  };
}

function load(range) {
  fetch('api/history.php?site_id=' + siteId + '&range=' + range)
    .then(function (r) { return r.json(); })
    .then(function (d) {
      socChart.setOption(axisOpt('SOC / 电池温度', {
        times: d.times,
        list: [
          { name: 'SOC (%)', type: 'line', data: d.soc, smooth: true, showSymbol: false, lineStyle: { width: 2, color: '#2563eb' }, itemStyle: { color: '#2563eb' } },
          { name: '电池温度 (℃)', type: 'line', yAxisIndex: 1, data: d.temp, smooth: true, showSymbol: false, lineStyle: { width: 2, color: '#d97706' }, itemStyle: { color: '#d97706' } }
        ],
        y2: true
      }));
      pwrChart.setOption(axisOpt('功率曲线 (kW)', {
        times: d.times,
        list: [
          { name: '光伏', type: 'line', data: d.pv, smooth: true, showSymbol: false, areaStyle: { opacity: 0.12 }, itemStyle: { color: '#f59e0b' } },
          { name: '电网(购+)', type: 'line', data: d.grid, smooth: true, showSymbol: false, itemStyle: { color: '#64748b' } },
          { name: '负载', type: 'line', data: d.load, smooth: true, showSymbol: false, itemStyle: { color: '#16a34a' } },
          { name: '电池(充+)', type: 'line', data: d.battery, smooth: true, showSymbol: false, itemStyle: { color: '#2563eb' } }
        ]
      }));
    });
}

document.querySelectorAll('#range-btns button').forEach(function (b) {
  b.addEventListener('click', function () {
    document.querySelectorAll('#range-btns button').forEach(function (x) { x.classList.remove('active'); });
    b.classList.add('active');
    load(b.getAttribute('data-r'));
  });
});
document.querySelector('#range-btns button[data-r="24h"]').classList.add('active');
load('24h');
</script>
<?php require __DIR__ . '/inc/footer.php'; ?>
