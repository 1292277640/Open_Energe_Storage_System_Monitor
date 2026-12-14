<?php
/**
 * 左侧站点树：客户（产权方） → 所属储能项目
 * 权限：admin 显示全部客户与站点；customer 仅显示自己名下（拥有产权）的站点。
 * 由 inc/header.php 在站点相关页面引入。
 */
$treePdo   = db();
$treeUser  = current_user();
$treeSites = $treeUser ? user_sites($treePdo, $treeUser) : array();

$curSite = isset($_GET['site_id']) ? (int)$_GET['site_id'] : 0;
$curPage = basename($_SERVER['SCRIPT_NAME']);

// 各站点未处理告警数
$alarmMap = array();
foreach ($treePdo->query('SELECT site_id, COUNT(*) AS n FROM alarms WHERE resolved_at IS NULL GROUP BY site_id')->fetchAll() as $r) {
    $alarmMap[(int)$r['site_id']] = (int)$r['n'];
}

// 各站点实时 SOC（仅取当前用户可见站点）
$rtMap = array();
$idList = array();
foreach ($treeSites as $ts) { $idList[] = (int)$ts['id']; }
if ($idList) {
    $in = implode(',', $idList);
    foreach ($treePdo->query("SELECT site_id, soc FROM telemetry_realtime WHERE site_id IN ($in)")->fetchAll() as $r) {
        $rtMap[(int)$r['site_id']] = ($r['soc'] === null ? null : (float)$r['soc']);
    }
}

// 未完成指令（有未确认指令的站点在树中标记）
$pendCmdMap = array();
foreach ($treePdo->query("SELECT site_id, COUNT(*) AS n FROM site_commands WHERE status IN ('pending','sent') GROUP BY site_id")->fetchAll() as $r) {
    $pendCmdMap[(int)$r['site_id']] = (int)$r['n'];
}

// 状态汇总 + 按客户分组
$sum = array('online' => 0, 'alarm' => 0, 'offline' => 0);
$groups = array();
foreach ($treeSites as $ts) {
    $sid = (int)$ts['id'];
    $al  = isset($alarmMap[$sid]) ? $alarmMap[$sid] : 0;
    $st  = ($al > 0 && $ts['status'] !== 'offline') ? 'alarm' : $ts['status'];
    if (!isset($sum[$st])) { $sum[$st] = 0; }
    $sum[$st]++;
    $ts['_st']  = $st;
    $ts['_al']  = $al;
    $ts['_soc'] = isset($rtMap[$sid]) ? $rtMap[$sid] : null;
    $cn  = trim((string)$ts['customer_name']);
    $key = $cn !== '' ? $cn : '未分配客户';
    if (!isset($groups[$key])) { $groups[$key] = array(); }
    $groups[$key][] = $ts;
}

// 客户头像色（按名称散列取色，保证同一客户颜色稳定）
if (!function_exists('sb_avatar_color')) {
    function sb_avatar_color($name)
    {
        $palette = array('#2563eb', '#0ea5e9', '#7c3aed', '#0891b2', '#059669', '#d97706', '#db2777', '#4f46e5');
        $n = 0;
        $len = strlen($name);
        for ($i = 0; $i < $len; $i++) { $n += ord($name[$i]) * ($i + 1); }
        return $palette[$n % count($palette)];
    }
}

if (!function_exists('sb_initial')) {
    function sb_initial($name)
    {
        if (preg_match('/^./u', $name, $m)) { return $m[0]; }
        return substr($name, 0, 1);
    }
}

$statusCn = array('online' => '在线', 'offline' => '离线', 'alarm' => '告警');
?>
<aside class="sidebar" id="essSidebar">
  <div class="sb-head">
    <div class="sb-title"><span class="sb-ico">⚡</span><span>站点导航</span></div>
    <div class="sb-total"><?php echo count($treeSites); ?> 个项目</div>
    <div class="sb-sub">
      <span class="chip chip-online" data-filter="online"><i></i>在线 <?php echo (int)$sum['online']; ?></span>
      <span class="chip chip-alarm" data-filter="alarm"><i></i>告警 <?php echo (int)$sum['alarm']; ?></span>
      <span class="chip chip-offline" data-filter="offline"><i></i>离线 <?php echo (int)$sum['offline']; ?></span>
    </div>
  </div>

  <div class="sb-body">
    <a class="tnode tnode-all <?php echo $curPage === 'index.php' ? 'active' : ''; ?>" href="index.php">
      <span class="tico">▦</span><span class="tname">站点总览</span>
    </a>

    <div class="sb-search">
      <span class="si">🔍</span>
      <input type="search" placeholder="搜索客户 / 站点 / SN" autocomplete="off">
    </div>

    <?php if (!$groups): ?>
    <div class="sb-empty">暂无可查看的站点</div>
    <?php endif; ?>

    <ul class="tree">
      <?php foreach ($groups as $custName => $list):
        $av = sb_avatar_color($custName);
        $custKey = strtolower($custName);
      ?>
      <li>
        <details open>
          <summary title="<?php echo h($custName); ?>">
            <span class="avatar" style="--av:<?php echo h($av); ?>"><?php echo h(sb_initial($custName)); ?></span>
            <span class="tname"><?php echo h($custName); ?></span>
            <span class="cnt"><?php echo count($list); ?></span>
            <span class="chev"></span>
          </summary>
          <ul class="sub">
            <?php foreach ($list as $s):
              $sid   = (int)$s['id'];
              $st    = $s['_st'];
              $al    = $s['_al'];
              $soc   = $s['_soc'];
              $socCn = '';
              if ($soc !== null) {
                  $socCn = $soc >= 60 ? 'tsoc-hi' : ($soc >= 30 ? 'tsoc-mid' : 'tsoc-lo');
              }
              $key = strtolower($s['name'] . ' ' . $s['sn'] . ' ' . $custName);
              // 定位异常：未成功定位、无坐标，或定位时间超过 30 分钟未刷新
              $gpsBad = ((int)$s['gps_fix'] !== 1
                  || $s['last_lat'] === null || $s['last_lng'] === null
                  || empty($s['gps_fixed_at'])
                  || (time() - strtotime($s['gps_fixed_at'])) >= 1800);
            ?>
            <li>
              <a class="tnode tnode-site <?php echo $sid === $curSite ? 'active' : ''; ?>"
                 href="site.php?site_id=<?php echo $sid; ?>"
                 data-status="<?php echo h($st); ?>"
                 data-key="<?php echo h($key); ?>"
                 title="<?php echo h($s['name'] . ' · ' . $s['sn'] . ' · ' . $statusCn[$s['status']] . ($al > 0 ? ' · 未处理告警 ' . $al . ' 条' : '') . (isset($pendCmdMap[$sid]) ? ' · 有指令待确认' : '') . ($gpsBad ? ' · 未定位' : '')); ?>">
                <i class="dot dot-<?php echo h($st); ?>"></i>
                <span class="tname"><?php echo h($s['name']); ?></span>
                <?php if (isset($pendCmdMap[$sid])): ?><span class="tcmd" title="有指令待确认">⚙</span><?php endif; ?>
                <?php if ($gpsBad): ?><span class="tgps" title="未成功定位">⌖</span><?php endif; ?>
                <?php if ($al > 0): ?><span class="tbadge"><?php echo $al; ?></span><?php endif; ?>
                <?php if ($soc !== null): ?><span class="tsoc <?php echo $socCn; ?>"><?php echo (int)round($soc); ?>%</span><?php endif; ?>
              </a>
            </li>
            <?php endforeach; ?>
          </ul>
        </details>
      </li>
      <?php endforeach; ?>
    </ul>

    <div class="sb-empty" style="display:none">没有匹配的站点</div>
  </div>

  <div class="sb-foot">
    <span class="lg"><i style="background:#16a34a"></i>在线</span>
    <span class="lg"><i style="background:#dc2626"></i>告警</span>
    <span class="lg"><i style="background:#94a3b8"></i>离线</span>
    <br>右侧数字为 SOC；点击项目进入实时详情
  </div>
</aside>

<script>
(function () {
  var sb = document.getElementById('essSidebar');
  if (!sb) { return; }
  var input  = sb.querySelector('.sb-search input');
  var chips  = sb.querySelectorAll('.chip[data-filter]');
  var groups = sb.querySelectorAll('.tree > li');
  var empty  = sb.querySelector('.sb-body > .sb-empty');
  var filter = '';

  function apply() {
    var q = (input && input.value ? input.value : '').replace(/^\s+|\s+$/g, '').toLowerCase();
    var visible = 0;
    for (var i = 0; i < groups.length; i++) {
      var items = groups[i].querySelectorAll('.tnode-site');
      var shown = 0;
      for (var j = 0; j < items.length; j++) {
        var it = items[j];
        var okQ = !q || (it.getAttribute('data-key') || '').indexOf(q) >= 0;
        var okF = !filter || it.getAttribute('data-status') === filter;
        var ok  = okQ && okF;
        it.parentNode.style.display = ok ? '' : 'none';
        if (ok) { shown++; }
      }
      groups[i].style.display = shown ? '' : 'none';
      if (q) {
        var det = groups[i].querySelector('details');
        if (det) { det.open = true; }
      }
      visible += shown;
    }
    if (empty) { empty.style.display = visible ? 'none' : ''; }
  }

  if (input) { input.addEventListener('input', apply); }

  for (var k = 0; k < chips.length; k++) {
    chips[k].addEventListener('click', function () {
      var f = this.getAttribute('data-filter');
      filter = (filter === f) ? '' : f;
      for (var m = 0; m < chips.length; m++) {
        var cls = ' ' + chips[m].className + ' ';
        if (chips[m].getAttribute('data-filter') === filter) {
          if (cls.indexOf(' on ') < 0) { chips[m].className += ' on'; }
        } else {
          chips[m].className = cls.replace(' on ', ' ').replace(/^\s+|\s+$/g, '');
        }
      }
      apply();
    });
  }
})();
</script>
