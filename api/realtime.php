<?php
require_once __DIR__ . '/../auth.php';
require_login();
header('Content-Type: application/json; charset=utf-8');

$pdo  = db();
$user = $_SESSION['user'];
$site = can_access_site($pdo, $user, isset($_GET['site_id']) ? $_GET['site_id'] : 0);
if (!$site) { http_response_code(403); echo json_encode(array('error' => '无权访问')); exit; }
$siteId = (int)$site['id'];

// 主遥测
$st = $pdo->prepare('SELECT * FROM telemetry_realtime WHERE site_id = ?');
$st->execute(array($siteId));
$rt = $st->fetch();

// BMS 实时
$st = $pdo->prepare('SELECT * FROM bms_realtime WHERE site_id = ?');
$st->execute(array($siteId));
$bms = $st->fetch();

// 电芯数据（按簇、编号排序）
$st = $pdo->prepare('SELECT cluster_id, cell_id, voltage_v, temp_c FROM bms_cells WHERE site_id = ? ORDER BY cluster_id, cell_id');
$st->execute(array($siteId));
$cells = $st->fetchAll();

// PCS 实时
$st = $pdo->prepare('SELECT * FROM pcs_realtime WHERE site_id = ?');
$st->execute(array($siteId));
$pcs = $st->fetch();

// GPS 定位（来自 sites 表）
$st = $pdo->prepare(
    'SELECT last_lat, last_lng, last_altitude_m, last_speed_kmh, last_course_deg, '
    . 'gps_fix, gps_satellites, gps_hdop, gps_fixed_at, gps_reported_at '
    . 'FROM sites WHERE id = ?');
$st->execute(array($siteId));
$gps = $st->fetch();

if ($gps) {
    // 定位时效（秒）与有效性，便于前端直接展示
    $gps['age_sec'] = $gps['gps_reported_at'] ? max(0, time() - strtotime($gps['gps_reported_at'])) : null;
    $gps['valid'] = ((int)$gps['gps_fix'] === 1
        && $gps['last_lat'] !== null && $gps['last_lng'] !== null
        && $gps['gps_fixed_at'] !== null
        && (time() - strtotime($gps['gps_fixed_at'])) < 1800) ? 1 : 0;
    $gps['fix_age_sec'] = $gps['gps_fixed_at'] ? max(0, time() - strtotime($gps['gps_fixed_at'])) : null;
}

// 最近指令状态（判断是否有未完成指令）
$st = $pdo->prepare(
    "SELECT id, cmd, status, sent_at FROM site_commands WHERE site_id = ? "
    . "AND status IN ('pending','sent') ORDER BY id DESC LIMIT 1");
$st->execute(array($siteId));
$pendingCmd = $st->fetch();

echo json_encode(array(
    'rt'      => $rt ? $rt : null,
    'bms'     => $bms ? $bms : null,
    'pcs'     => $pcs ? $pcs : null,
    'cells'   => $cells,
    'gps'     => $gps ? $gps : null,
    'pending_cmd' => $pendingCmd ? $pendingCmd : null,
    'server_ts'   => date('Y-m-d H:i:s'),
));
