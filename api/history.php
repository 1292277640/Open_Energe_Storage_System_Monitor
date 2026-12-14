<?php
require_once __DIR__ . '/../auth.php';
require_login();
header('Content-Type: application/json; charset=utf-8');

$pdo  = db();
$user = $_SESSION['user'];
$site = can_access_site($pdo, $user, isset($_GET['site_id']) ? $_GET['site_id'] : 0);
if (!$site) { http_response_code(403); echo json_encode(array('error' => '无权访问')); exit; }
$siteId = (int)$site['id'];

$range = isset($_GET['range']) ? $_GET['range'] : '24h';
if (!in_array($range, array('today', '24h', '7d', '30d'), true)) { $range = '24h'; }

if ($range === '24h' || $range === 'today') {
    $cond = $range === 'today' ? 'reported_at >= CURDATE()' : 'reported_at >= NOW() - INTERVAL 24 HOUR';
    $sql = "SELECT DATE_FORMAT(reported_at, '%m-%d %H:%i') AS t,
                   soc, pv_power_kw, grid_power_kw, load_power_kw, battery_power_kw, battery_temp_c
            FROM telemetry_history WHERE site_id = ? AND $cond ORDER BY reported_at";
    $st = $pdo->prepare($sql);
    $st->execute(array($siteId));
    $rows = $st->fetchAll();
} else {
    // 7d/30d 按小时聚合，控制数据点数量
    $hours = $range === '7d' ? 168 : 720;
    $sql = "SELECT DATE_FORMAT(reported_at, '%m-%d %H:00') AS t,
                   ROUND(AVG(soc), 1) AS soc,
                   ROUND(AVG(pv_power_kw), 2) AS pv_power_kw,
                   ROUND(AVG(grid_power_kw), 2) AS grid_power_kw,
                   ROUND(AVG(load_power_kw), 2) AS load_power_kw,
                   ROUND(AVG(battery_power_kw), 2) AS battery_power_kw,
                   ROUND(AVG(battery_temp_c), 1) AS battery_temp_c
            FROM telemetry_history
            WHERE site_id = ? AND reported_at >= NOW() - INTERVAL $hours HOUR
            GROUP BY t ORDER BY MIN(reported_at)";
    $st = $pdo->prepare($sql);
    $st->execute(array($siteId));
    $rows = $st->fetchAll();
}

$out = array('times' => array(), 'soc' => array(), 'pv' => array(), 'grid' => array(),
             'load' => array(), 'battery' => array(), 'temp' => array());
$numFields = array('soc' => 'soc', 'pv_power_kw' => 'pv', 'grid_power_kw' => 'grid',
                   'load_power_kw' => 'load', 'battery_power_kw' => 'battery', 'battery_temp_c' => 'temp');
foreach ($rows as $r) {
    $out['times'][] = $r['t'];
    foreach ($numFields as $f => $k) {
        $out[$k][] = $r[$f] === null ? null : (float)$r[$f];
    }
}
echo json_encode($out);
