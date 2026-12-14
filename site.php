<?php
require_once __DIR__ . '/auth.php';
require_login();
$pdo = db();
$site = can_access_site($pdo, $_SESSION['user'], isset($_GET['site_id']) ? $_GET['site_id'] : 0);
if (!$site) { http_response_code(403); exit('无权访问该站点'); }
$siteId = (int)$site['id'];

function _q(PDO $pdo, $sql, $id) { $st = $pdo->prepare($sql); $st->execute(array($id)); return $st->fetchAll(); }

$rt      = _q($pdo, 'SELECT * FROM telemetry_realtime WHERE site_id = ?', $siteId);
$rt      = $rt ? $rt[0] : null;
$alarms  = _q($pdo, 'SELECT * FROM alarms WHERE site_id = ? ORDER BY reported_at DESC LIMIT 10', $siteId);
$devices = _q($pdo, 'SELECT * FROM devices WHERE site_id = ? ORDER BY device_type', $siteId);
$bmsRows = _q($pdo, 'SELECT * FROM bms_realtime WHERE site_id = ?', $siteId);
$bms     = $bmsRows ? $bmsRows[0] : null;
$pcsRows = _q($pdo, 'SELECT * FROM pcs_realtime WHERE site_id = ?', $siteId);
$pcs     = $pcsRows ? $pcsRows[0] : null;

// ---------- 远程关机指令下发 ----------
$cmdMsg = '';
$cmdOk  = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_command'])) {
    $cmd    = (string)$_POST['cmd'];
    $reason = isset($_POST['reason']) ? trim((string)$_POST['reason']) : '';
    if ($reason === '') {
        $cmdMsg = '请填写下发原因（用于操作审计）';
    } else {
        $res    = publish_command($pdo, $_SESSION['user'], $site, $cmd, $reason);
        $cmdOk  = $res[0];
        $cmdMsg = $res[1];
    }
}

// 最近指令记录（本站点）
$cmds = _q($pdo, 'SELECT * FROM site_commands WHERE site_id = ? ORDER BY id DESC LIMIT 8', $siteId);

// 未完成指令（用于界面禁用按钮）
$pendingCmd = null;
foreach ($cmds as $c) {
    if ($c['status'] === 'pending' || $c['status'] === 'sent') { $pendingCmd = $c; break; }
}

/** 定位时效：返回 array(文本, 级别) */
function gps_age_meta($site)
{
    if (empty($site['gps_reported_at'])) {
        return array('从未上报定位', 'bad');
    }
    $age = time() - strtotime($site['gps_reported_at']);
    if ($age < 0) { $age = 0; }
    if ($age < 120)        { $t = $age . ' 秒前'; }
    elseif ($age < 3600)   { $t = floor($age / 60) . ' 分钟前'; }
    elseif ($age < 86400)  { $t = floor($age / 3600) . ' 小时前'; }
    else                   { $t = floor($age / 86400) . ' 天前'; }
    $level = $age < 300 ? 'ok' : ($age < 1800 ? 'warn' : 'bad');
    return array($t, $level);
}

/** 定位有效性：成功定位 + 有坐标 + 定位时间新鲜（30 分钟内） */
function gps_is_valid($site)
{
    if ((int)$site['gps_fix'] !== 1) { return false; }
    if ($site['last_lat'] === null || $site['last_lng'] === null) { return false; }
    if (empty($site['gps_fixed_at'])) { return false; }
    return (time() - strtotime($site['gps_fixed_at'])) < 1800;
}

/** 数值显示：空返回 '—' */
function _v($row, $k, $d = 1)
{
    if (!$row || !isset($row[$k]) || $row[$k] === null) return '—';
    return round((float)$row[$k], $d);
}

$soc = $rt ? round((float)$rt['soc']) : null;
require __DIR__ . '/inc/header.php';
?>
<div class="page-head">
  <h1><?php echo h($site['name']); ?></h1>
  <span class="muted">SN: <?php echo h($site['sn']); ?> · <?php echo h($site['address']); ?></span>
  <a href="history.php?site_id=<?php echo $siteId; ?>" style="margin-left:auto">查看历史曲线 →</a>
  <a href="stats.php?site_id=<?php echo $siteId; ?>" style="margin-left:14px">查看收益统计 →</a>
</div>

<?php if ($rt): ?>
<div class="kpi-grid">
  <div class="kpi blue"><div class="label">电池 SOC</div><div class="value" id="k-soc"><?php echo $soc; ?><span class="unit">%</span></div></div>
  <div class="kpi"><div class="label">光伏功率</div><div class="value" id="k-pv"><?php echo round((float)$rt['pv_power_kw'], 1); ?><span class="unit">kW</span></div></div>
  <div class="kpi"><div class="label">电网功率（购电+）</div><div class="value" id="k-grid"><?php echo round((float)$rt['grid_power_kw'], 1); ?><span class="unit">kW</span></div></div>
  <div class="kpi"><div class="label">负载功率</div><div class="value" id="k-load"><?php echo round((float)$rt['load_power_kw'], 1); ?><span class="unit">kW</span></div></div>
  <div class="kpi green"><div class="label">电池功率（充电+）</div><div class="value" id="k-bat"><?php echo round((float)$rt['battery_power_kw'], 1); ?><span class="unit">kW</span></div></div>
  <div class="kpi orange"><div class="label">今日充电量</div><div class="value" id="k-dc"><?php echo round((float)$rt['daily_charge_kwh'], 1); ?><span class="unit">kWh</span></div></div>
  <div class="kpi orange"><div class="label">今日放电量</div><div class="value" id="k-dd"><?php echo round((float)$rt['daily_discharge_kwh'], 1); ?><span class="unit">kWh</span></div></div>
  <div class="kpi"><div class="label">电池温度</div><div class="value" id="k-t"><?php echo _v($rt, 'battery_temp_c'); ?><span class="unit">℃</span></div></div>
</div>

<div class="two-col">
  <div class="chart"><div id="gauge" class="chart-box"></div></div>
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">电站信息</h3>
    <table class="tbl">
      <tr><td>额定功率</td><td><?php echo round((float)$site['rated_power_kw'], 0); ?> kW</td></tr>
      <tr><td>电池容量</td><td><?php echo round((float)$site['capacity_kwh'], 0); ?> kWh</td></tr>
      <tr><td>累计充电</td><td><?php echo round((float)$rt['total_charge_kwh'], 1); ?> kWh</td></tr>
      <tr><td>累计放电</td><td><?php echo round((float)$rt['total_discharge_kwh'], 1); ?> kWh</td></tr>
      <?php
      $stT = $pdo->prepare('SELECT total_revenue, arbitrage_revenue, pv_revenue FROM energy_stats_daily WHERE site_id = ? AND stat_date = CURDATE()');
      $stT->execute(array($siteId));
      $revT = $stT->fetch();
      ?>
      <?php if ($revT): ?>
      <tr><td>今日总收益</td><td class="c-green"><b>¥<?php echo number_format((float)$revT['total_revenue'], 2); ?></b>（套利 ¥<?php echo number_format((float)$revT['arbitrage_revenue'], 2); ?> / 光伏 ¥<?php echo number_format((float)$revT['pv_revenue'], 2); ?>）</td></tr>
      <?php endif; ?>
      <tr><td>最近上报</td><td id="k-seen"><?php echo h($rt['reported_at']); ?></td></tr>
      <tr><td>站点状态</td><td><?php echo array('online' => '在线', 'offline' => '离线', 'alarm' => '告警')[$site['status']]; ?></td></tr>
    </table>
  </div>
</div>

<?php
$gpsValid = gps_is_valid($site);
$gpsAge   = gps_age_meta($site);
$gpsLevel = $gpsValid ? $gpsAge[1] : 'bad';
?>
<div class="two-col" style="margin-top:18px">
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">
      GPS 定位
      <span class="badge <?php echo $gpsValid ? 'badge-online' : 'badge-alarm'; ?>" id="gps-badge" style="margin-left:6px">
        <?php echo $gpsValid ? '已定位' : '未定位'; ?>
      </span>
    </h3>
    <table class="tbl">
      <tr>
        <td>当前纬度</td><td><b id="gps-lat"><?php echo $site['last_lat'] !== null ? h(number_format((float)$site['last_lat'], 7, '.', '')) : '—'; ?></b></td>
        <td>当前经度</td><td><b id="gps-lng"><?php echo $site['last_lng'] !== null ? h(number_format((float)$site['last_lng'], 7, '.', '')) : '—'; ?></b></td>
      </tr>
      <tr>
        <td>定位时效</td>
        <td><span id="gps-age" class="gps-age gps-<?php echo h($gpsLevel); ?>"><?php echo h($gpsAge[0]); ?></span></td>
        <td>最后成功定位</td><td id="gps-fixed-at"><?php echo h($site['gps_fixed_at'] !== null ? $site['gps_fixed_at'] : '—'); ?></td>
      </tr>
      <tr>
        <td>可见卫星</td><td id="gps-sats"><?php echo $site['gps_satellites'] !== null ? (int)$site['gps_satellites'] . ' 颗' : '—'; ?></td>
        <td>水平精度 HDOP</td><td id="gps-hdop"><?php echo $site['gps_hdop'] !== null ? _v($site, 'gps_hdop', 1) : '—'; ?></td>
      </tr>
      <tr>
        <td>海拔</td><td id="gps-alt"><?php echo $site['last_altitude_m'] !== null ? _v($site, 'last_altitude_m', 1) . ' m' : '—'; ?></td>
        <td>最近定位报文</td><td id="gps-rep-at"><?php echo h($site['gps_reported_at'] !== null ? $site['gps_reported_at'] : '—'); ?></td>
      </tr>
      <tr>
        <td>位置查看</td>
        <td colspan="3">
          <?php if ($site['last_lat'] !== null && $site['last_lng'] !== null):
              // 设备上报为 WGS-84；高德使用 GCJ-02，须转换，否则偏移 300–500 米
              list($gcjLat, $gcjLng) = wgs84_to_gcj02($site['last_lat'], $site['last_lng']);
              $posStr  = number_format($gcjLng, 7, '.', '') . ',' . number_format($gcjLat, 7, '.', '');
              $mapName = rawurlencode($site['name']);
          ?>
          <a class="btn btn-sm" target="_blank" rel="noopener"
             href="https://uri.amap.com/marker?position=<?php echo h($posStr); ?>&name=<?php echo $mapName; ?>&coordinate=gaode&callnative=0">在高德地图中查看</a>
          <span class="muted small" style="margin-left:8px">在新标签页打开高德地图并定位到本站点（坐标已自动换算为国内地图坐标系）</span>
          <?php else: ?>
          <span class="muted small">暂无有效坐标，无法查看位置</span>
          <?php endif; ?>
        </td>
      </tr>
    </table>
    <?php if (!$gpsValid): ?>
    <div class="alarm-tip" style="margin-top:10px">⚠ 该站点当前未成功定位，请检查 GPS 天线与安装位置</div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">远程关机操作</h3>
    <?php if ($cmdMsg): ?>
    <div class="cmd-msg" style="color:<?php echo $cmdOk ? 'var(--ok)' : 'var(--bad)'; ?>;border-color:<?php echo $cmdOk ? '#bbf7d0' : '#fecaca'; ?>">
      <?php echo h($cmdMsg); ?>
    </div>
    <?php endif; ?>

    <?php if ($pendingCmd): ?>
    <div class="cmd-pending">
      指令 #<?php echo (int)$pendingCmd['id']; ?> <b><?php echo h(cmd_name($pendingCmd['cmd'])); ?></b>
      正在等待设备确认（<?php echo h($pendingCmd['status'] === 'pending' ? '待下发' : '已下发'); ?>），
      此期间不可重复下发。
    </div>
    <?php endif; ?>

    <form method="post" class="cmd-form" id="cmdForm" autocomplete="off">
      <input type="hidden" name="do_command" value="1">
      <input type="hidden" name="cmd" id="cmdField" value="">
      <div class="form-row">
        <label>下发原因（必填，用于审计留档）</label>
        <input type="text" name="reason" id="cmdReason" maxlength="200"
               placeholder="例如：现场检修 / 消防联动 / 故障隔离" required>
      </div>
      <div class="cmd-btns">
        <button type="button" class="btn btn-danger" data-cmd="pcs_stop"
          <?php echo $pendingCmd ? 'disabled' : ''; ?>>PCS 停机</button>
        <button type="button" class="btn btn-ghost" data-cmd="pcs_start"
          <?php echo $pendingCmd ? 'disabled' : ''; ?>>PCS 开机</button>
        <button type="button" class="btn btn-danger btn-hard" data-cmd="bms_poweroff"
          <?php echo $pendingCmd ? 'disabled' : ''; ?>>BMS 下电</button>
      </div>
    </form>

    <div class="cmd-note">
      <b>PCS 停机</b>：变流器停止充放电、进入待机，电池与 BMS 保持在线继续上报，可远程重新开机。<br>
      <b>BMS 下电</b>：断开电池簇主继电器，<b class="c-red">设备将失联且需现场人工上电</b>，请谨慎使用。
    </div>

    <h3 style="font-size:14px;margin:16px 0 8px">最近指令记录</h3>
    <table class="tbl">
      <tr><th>时间</th><th>指令</th><th>下发人</th><th>状态</th></tr>
      <?php foreach ($cmds as $c): $meta = cmd_status_meta($c['status']); ?>
      <tr>
        <td class="small"><?php echo h($c['issued_at']); ?></td>
        <td><?php echo h(cmd_name($c['cmd'])); ?></td>
        <td class="small"><?php echo h($c['issued_name']); ?></td>
        <td><span class="badge badge-<?php echo h($meta[1]); ?>"><?php echo h($meta[0]); ?></span></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$cmds): ?><tr><td colspan="4" class="muted">暂无指令记录</td></tr><?php endif; ?>
    </table>
    <p class="muted small" style="margin:8px 0 0">
      完整记录见 <a href="admin_commands.php?site_id=<?php echo $siteId; ?>">指令记录</a>
    </p>
  </div>
</div>

<script>
(function () {
  var form = document.getElementById('cmdForm');
  if (!form) return;
  var field = document.getElementById('cmdField');
  var reason = document.getElementById('cmdReason');
  var TIP = {
    pcs_stop: '确认对本站点执行【PCS 停机】？\n\n变流器将停止充放电进入待机，电池与 BMS 保持在线，可远程重新开机。',
    pcs_start: '确认对本站点执行【PCS 开机】？\n\n变流器将启动并网恢复充放电。',
    bms_poweroff: '⚠ 高危操作确认 ⚠\n\n即将对本站点执行【BMS 下电】：\n断开电池簇主继电器，设备将立即失联，需现场人工上电才能恢复。\n\n请再次确认这是你需要的操作。'
  };
  var btns = form.querySelectorAll('button[data-cmd]');
  for (var i = 0; i < btns.length; i++) {
    btns[i].addEventListener('click', function () {
      var cmd = this.getAttribute('data-cmd');
      if (!reason.value.replace(/^\s+|\s+$/g, '')) {
        alert('请先填写下发原因');
        reason.focus();
        return;
      }
      if (!confirm(TIP[cmd] || '确认下发该指令？')) return;
      if (cmd === 'bms_poweroff' && !confirm('二次确认：BMS 下电后设备将失联，必须现场上电。\n\n确定继续下发？')) return;
      field.value = cmd;
      form.submit();
    });
  }
})();

/* 定位时效前端实时刷新 */
(function () {
  var el = document.getElementById('gps-age');
  var fixed = document.getElementById('gps-fixed-at');
  var rep = document.getElementById('gps-rep-at');
  if (!el || !rep || rep.textContent === '—') return;
  var base = new Date(rep.textContent.replace(/-/g, '/')).getTime();
  if (isNaN(base)) return;
  setInterval(function () {
    var age = Math.floor((Date.now() - base) / 1000);
    if (age < 0) age = 0;
    var t;
    if (age < 120) t = age + ' 秒前';
    else if (age < 3600) t = Math.floor(age / 60) + ' 分钟前';
    else if (age < 86400) t = Math.floor(age / 3600) + ' 小时前';
    else t = Math.floor(age / 86400) + ' 天前';
    el.textContent = t;
    el.className = 'gps-age gps-' + (age < 300 ? 'ok' : (age < 1800 ? 'warn' : 'bad'));
  }, 1000);
})();
</script>

<div class="two-col" style="margin-top:18px">
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">BMS 电池管理 <span class="muted small" id="b-status"><?php echo $bms ? h($bms['status']) : '—'; ?></span></h3>
    <table class="tbl">
      <tr><td>电池组电压</td><td><b id="b-packv"><?php echo _v($bms, 'pack_voltage_v', 2); ?></b> V</td><td>电池组电流（充+）</td><td><b id="b-packi"><?php echo _v($bms, 'pack_current_a', 2); ?></b> A</td></tr>
      <tr><td>SOC / SOH</td><td><b id="b-soc"><?php echo _v($bms, 'soc'); ?></b>% / <b id="b-soh"><?php echo _v($bms, 'soh'); ?></b>%</td><td>循环次数</td><td id="b-cycle"><?php echo _v($bms, 'cycle_count', 0); ?></td></tr>
      <tr><td>最高电芯电压</td><td><b id="b-maxv"><?php echo _v($bms, 'max_cell_voltage_v', 3); ?></b> V（#<span id="b-maxvi"><?php echo _v($bms, 'max_cell_voltage_idx', 0); ?></span>）</td><td>最低电芯电压</td><td><b id="b-minv"><?php echo _v($bms, 'min_cell_voltage_v', 3); ?></b> V（#<span id="b-minvi"><?php echo _v($bms, 'min_cell_voltage_idx', 0); ?></span>）</td></tr>
      <tr><td>最高电芯温度</td><td><b id="b-maxt"><?php echo _v($bms, 'max_cell_temp_c'); ?></b> ℃（#<span id="b-maxti"><?php echo _v($bms, 'max_cell_temp_idx', 0); ?></span>）</td><td>最低电芯温度</td><td><b id="b-mint"><?php echo _v($bms, 'min_cell_temp_c'); ?></b> ℃（#<span id="b-minti"><?php echo _v($bms, 'min_cell_temp_idx', 0); ?></span>）</td></tr>
      <tr><td>允许充电电流</td><td id="b-chgl"><?php echo _v($bms, 'charge_limit_a'); ?> A</td><td>允许放电电流</td><td id="b-disgl"><?php echo _v($bms, 'discharge_limit_a'); ?> A</td></tr>
      <tr><td>绝缘电阻</td><td id="b-ins"><?php echo _v($bms, 'insulation_kohm'); ?> kΩ</td><td>环境温度</td><td id="b-env"><?php echo _v($bms, 'env_temp_c'); ?> ℃</td></tr>
      <tr><td>簇数 / 电芯数</td><td colspan="3" id="b-cluster"><?php echo $bms ? ((int)$bms['cluster_count']) . ' 簇 / ' . ((int)$bms['cell_count']) . ' 芯' : '—'; ?></td></tr>
    </table>
  </div>
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">PCS 逆变器 <span class="muted small" id="p-status"><?php echo $pcs ? h($pcs['status']) : '—'; ?></span></h3>
    <table class="tbl">
      <tr><td>电网频率</td><td><b id="p-freq"><?php echo _v($pcs, 'grid_freq_hz', 2); ?></b> Hz</td><td>功率因数</td><td id="p-pf"><?php echo _v($pcs, 'power_factor', 3); ?></td></tr>
      <tr><td>A相电压 / 电流</td><td><b id="p-va"><?php echo _v($pcs, 'ac_voltage_a'); ?></b> V / <b id="p-ia"><?php echo _v($pcs, 'ac_current_a'); ?></b> A</td><td>B相电压 / 电流</td><td><b id="p-vb"><?php echo _v($pcs, 'ac_voltage_b'); ?></b> V / <b id="p-ib"><?php echo _v($pcs, 'ac_current_b'); ?></b> A</td></tr>
      <tr><td>C相电压 / 电流</td><td><b id="p-vc"><?php echo _v($pcs, 'ac_voltage_c'); ?></b> V / <b id="p-ic"><?php echo _v($pcs, 'ac_current_c'); ?></b> A</td><td>有功 / 无功</td><td><b id="p-p"><?php echo _v($pcs, 'active_power_kw', 2); ?></b> kW / <b id="p-q"><?php echo _v($pcs, 'reactive_power_kvar', 2); ?></b> kvar</td></tr>
      <tr><td>直流电压</td><td><b id="p-dcv"><?php echo _v($pcs, 'dc_voltage_v'); ?></b> V</td><td>直流电流</td><td><b id="p-dci"><?php echo _v($pcs, 'dc_current_a'); ?></b> A</td></tr>
      <tr><td>IGBT 温度</td><td id="p-igbt"><?php echo _v($pcs, 'igbt_temp_c'); ?> ℃</td><td>机柜温度</td><td id="p-env"><?php echo _v($pcs, 'env_temp_c'); ?> ℃</td></tr>
      <tr><td>告警码</td><td colspan="3" id="p-alarm"><?php echo $pcs && $pcs['alarm_code'] !== '' ? h($pcs['alarm_code']) : '正常'; ?></td></tr>
      <tr><td>上报时间</td><td colspan="3" id="p-seen"><?php echo $pcs ? h($pcs['reported_at']) : '—'; ?></td></tr>
    </table>
  </div>
</div>

<div class="chart" style="margin-top:18px"><div id="chart-cells" class="chart-box"></div></div>
<?php else: ?>
<div class="card muted" style="padding:30px">该站点暂无上报数据。请确认设备已接入 MQTT 并运行数据入库服务（可用 mqtt/simulator.py 模拟）。</div>
<?php endif; ?>

<div class="two-col" style="margin-top:18px">
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">站点设备</h3>
    <table class="tbl">
      <tr><th>类型</th><th>序列号</th><th>型号</th></tr>
      <?php foreach ($devices as $d): ?>
      <tr><td><?php echo h($d['device_type']); ?></td><td><?php echo h($d['sn']); ?></td><td><?php echo h($d['model']); ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$devices): ?><tr><td colspan="3" class="muted">未登记设备</td></tr><?php endif; ?>
    </table>
  </div>
  <div class="card">
    <h3 style="font-size:15px;margin-bottom:10px">最近告警</h3>
    <table class="tbl">
      <tr><th>时间</th><th>内容</th></tr>
      <?php foreach ($alarms as $a): ?>
      <tr>
        <td class="small"><?php echo h($a['reported_at']); ?></td>
        <td><span class="badge badge-<?php echo $a['level'] === 'critical' ? 'alarm' : 'offline'; ?>"><?php echo array('info' => '提示', 'warning' => '警告', 'critical' => '严重')[$a['level']]; ?></span> <?php echo h($a['message']); ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$alarms): ?><tr><td colspan="2" class="muted">暂无告警</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<script>
var siteId = <?php echo $siteId; ?>;
var gauge = echarts.init(document.getElementById('gauge'));
var cellsChart = document.getElementById('chart-cells') ? echarts.init(document.getElementById('chart-cells')) : null;
window.addEventListener('resize', function () { gauge.resize(); if (cellsChart) cellsChart.resize(); });

function renderGauge(soc) {
  gauge.setOption({
    title: { text: '电池 SOC', left: 'center', top: 8, textStyle: { fontSize: 14, color: '#64748b' } },
    series: [{
      type: 'gauge', min: 0, max: 100, radius: '92%', center: ['50%', '60%'],
      progress: { show: true, width: 14, itemStyle: { color: '#2563eb' } },
      axisLine: { lineStyle: { width: 14, color: [[1, '#e2e8f0']] } },
      pointer: { show: false }, axisTick: { show: false }, splitLine: { show: false },
      axisLabel: { color: '#94a3b8', distance: 20, fontSize: 11 },
      detail: { valueAnimation: true, formatter: '{value}%', fontSize: 34, color: '#0f172a', offsetCenter: [0, '10%'] },
      data: [{ value: soc }]
    }]
  });
}
<?php if ($rt): ?>renderGauge(<?php echo $soc; ?>);<?php endif; ?>

function renderCells(cells) {
  if (!cellsChart) return;
  var xs = [], vs = [], ts = [];
  for (var i = 0; i < cells.length; i++) {
    xs.push('C' + cells[i].cell_id);
    vs.push(parseFloat(cells[i].voltage_v));
    ts.push(parseFloat(cells[i].temp_c));
  }
  if (!xs.length) return;
  var avg = vs.reduce(function (a, b) { return a + b; }, 0) / vs.length;
  cellsChart.setOption({
    title: { text: '电芯电压 / 温度一致性', left: 10, top: 6, textStyle: { fontSize: 14, color: '#64748b' } },
    tooltip: { trigger: 'axis' },
    legend: { top: 8, right: 20 },
    grid: { left: 55, right: 55, top: 48, bottom: 40 },
    xAxis: { type: 'category', data: xs },
    yAxis: [
      { type: 'value', min: function (v) { return Math.floor((v.min - 0.05) * 100) / 100; }, name: 'V' },
      { type: 'value', name: '℃' }
    ],
    series: [
      { name: '电芯电压 (V)', type: 'bar', data: vs, itemStyle: { color: '#2563eb' },
        markLine: { symbol: 'none', lineStyle: { color: '#dc2626', type: 'dashed' },
                    label: { formatter: '均值 {c}' }, data: [{ yAxis: avg.toFixed(3) }] } },
      { name: '电芯温度 (℃)', type: 'line', yAxisIndex: 1, data: ts, smooth: true,
        showSymbol: false, lineStyle: { width: 2, color: '#d97706' }, itemStyle: { color: '#d97706' } }
    ]
  });
}

function txt(v, d) { return v === null || v === undefined || v === '' ? '—' : (d !== undefined ? parseFloat(v).toFixed(d) : v); }
function put(id, v, d) { var el = document.getElementById(id); if (el) el.innerHTML = txt(v, d); }

/* GPS 面板刷新 */
function fmtAge(sec) {
  if (sec === null || sec === undefined) return '—';
  if (sec < 120) return sec + ' 秒前';
  if (sec < 3600) return Math.floor(sec / 60) + ' 分钟前';
  if (sec < 86400) return Math.floor(sec / 3600) + ' 小时前';
  return Math.floor(sec / 86400) + ' 天前';
}
function refreshGps(g) {
  var badge = document.getElementById('gps-badge');
  if (!g) return;
  document.getElementById('gps-lat').textContent = g.last_lat !== null && g.last_lat !== undefined ? parseFloat(g.last_lat).toFixed(7) : '—';
  document.getElementById('gps-lng').textContent = g.last_lng !== null && g.last_lng !== undefined ? parseFloat(g.last_lng).toFixed(7) : '—';
  put('gps-sats', g.gps_satellites, 0);
  if (g.gps_satellites !== null && g.gps_satellites !== undefined) {
    document.getElementById('gps-sats').textContent = g.gps_satellites + ' 颗';
  }
  document.getElementById('gps-hdop').textContent = g.gps_hdop !== null && g.gps_hdop !== undefined ? parseFloat(g.gps_hdop).toFixed(1) : '—';
  document.getElementById('gps-alt').textContent = g.last_altitude_m !== null && g.last_altitude_m !== undefined ? parseFloat(g.last_altitude_m).toFixed(1) + ' m' : '—';
  document.getElementById('gps-fixed-at').textContent = g.gps_fixed_at || '—';
  document.getElementById('gps-rep-at').textContent = g.gps_reported_at || '—';
  var ageEl = document.getElementById('gps-age');
  ageEl.textContent = fmtAge(g.age_sec);
  ageEl.className = 'gps-age gps-' + (g.age_sec === null ? 'bad' : (g.age_sec < 300 ? 'ok' : (g.age_sec < 1800 ? 'warn' : 'bad')));
  var ok = parseInt(g.valid, 10) === 1;
  badge.className = 'badge ' + (ok ? 'badge-online' : 'badge-alarm');
  badge.textContent = ok ? '已定位' : '未定位';
}

function refresh() {
  fetch('api/realtime.php?site_id=' + siteId).then(function (r) { return r.json(); }).then(function (d) {
    if (!d) return;
    refreshGps(d.gps);
    if (d.rt && d.rt.reported_at) {
      put('k-soc', Math.round(parseFloat(d.rt.soc)));
      put('k-pv', d.rt.pv_power_kw, 1); put('k-grid', d.rt.grid_power_kw, 1);
      put('k-load', d.rt.load_power_kw, 1); put('k-bat', d.rt.battery_power_kw, 1);
      put('k-dc', d.rt.daily_charge_kwh, 1); put('k-dd', d.rt.daily_discharge_kwh, 1);
      put('k-t', d.rt.battery_temp_c, 1);
      document.getElementById('k-seen').textContent = d.rt.reported_at;
      renderGauge(Math.round(parseFloat(d.rt.soc)));
    }
    if (d.bms) {
      put('b-status', d.bms.status);
      put('b-packv', d.bms.pack_voltage_v, 2); put('b-packi', d.bms.pack_current_a, 2);
      put('b-soc', d.bms.soc, 1); put('b-soh', d.bms.soh, 1); put('b-cycle', d.bms.cycle_count, 0);
      put('b-maxv', d.bms.max_cell_voltage_v, 3); put('b-maxvi', d.bms.max_cell_voltage_idx, 0);
      put('b-minv', d.bms.min_cell_voltage_v, 3); put('b-minvi', d.bms.min_cell_voltage_idx, 0);
      put('b-maxt', d.bms.max_cell_temp_c, 1); put('b-maxti', d.bms.max_cell_temp_idx, 0);
      put('b-mint', d.bms.min_cell_temp_c, 1); put('b-minti', d.bms.min_cell_temp_idx, 0);
      put('b-chgl', d.bms.charge_limit_a, 1); put('b-disgl', d.bms.discharge_limit_a, 1);
      put('b-ins', d.bms.insulation_kohm, 1); put('b-env', d.bms.env_temp_c, 1);
      if (d.bms.cluster_count !== null) {
        document.getElementById('b-cluster').textContent = d.bms.cluster_count + ' 簇 / ' + d.bms.cell_count + ' 芯';
      }
    }
    if (d.pcs) {
      put('p-status', d.pcs.status);
      put('p-freq', d.pcs.grid_freq_hz, 2); put('p-pf', d.pcs.power_factor, 3);
      put('p-va', d.pcs.ac_voltage_a, 1); put('p-ia', d.pcs.ac_current_a, 1);
      put('p-vb', d.pcs.ac_voltage_b, 1); put('p-ib', d.pcs.ac_current_b, 1);
      put('p-vc', d.pcs.ac_voltage_c, 1); put('p-ic', d.pcs.ac_current_c, 1);
      put('p-p', d.pcs.active_power_kw, 2); put('p-q', d.pcs.reactive_power_kvar, 2);
      put('p-dcv', d.pcs.dc_voltage_v, 1); put('p-dci', d.pcs.dc_current_a, 1);
      put('p-igbt', d.pcs.igbt_temp_c, 1); put('p-env', d.pcs.env_temp_c, 1);
      document.getElementById('p-alarm').textContent = d.pcs.alarm_code ? d.pcs.alarm_code : '正常';
      document.getElementById('p-seen').textContent = d.pcs.reported_at;
    }
    renderCells(d.cells || []);
  }).catch(function () {});
}
setInterval(refresh, 10000);
refresh();
</script>
<?php require __DIR__ . '/inc/footer.php'; ?>
