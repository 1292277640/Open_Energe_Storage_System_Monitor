<?php
require_once __DIR__ . '/../auth.php';
require_login();
header('Content-Type: application/json; charset=utf-8');

$pdo  = db();
$user = $_SESSION['user'];
$site = can_access_site($pdo, $user, isset($_GET['site_id']) ? $_GET['site_id'] : 0);
if (!$site) { http_response_code(403); echo json_encode(array('error' => '无权访问')); exit; }
$siteId = (int)$site['id'];

// 近 30 天按天统计
$st = $pdo->prepare(
    'SELECT stat_date, pv_gen_kwh, pv_revenue, charge_kwh, discharge_kwh, '
    . 'charge_cost, discharge_revenue, arbitrage_revenue, total_revenue '
    . 'FROM energy_stats_daily WHERE site_id = ? AND stat_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) '
    . 'ORDER BY stat_date');
$st->execute(array($siteId));
$daily = $st->fetchAll();

// 按月统计
$st = $pdo->prepare(
    'SELECT stat_month, pv_gen_kwh, pv_revenue, charge_kwh, discharge_kwh, '
    . 'arbitrage_revenue, total_revenue FROM energy_stats_monthly WHERE site_id = ? ORDER BY stat_month');
$st->execute(array($siteId));
$monthly = $st->fetchAll();

// 今日
$st = $pdo->prepare('SELECT * FROM energy_stats_daily WHERE site_id = ? AND stat_date = CURDATE()');
$st->execute(array($siteId));
$today = $st->fetch();

// 本站所属地域与分时电价
$st = $pdo->prepare(
    "SELECT r.name AS region_name, tp.period, TIME_FORMAT(tp.start_time, '%H:%i') AS start_time, "
    . "IF(TIME_TO_SEC(tp.end_time)=0, '24:00', TIME_FORMAT(tp.end_time, '%H:%i')) AS end_time, tp.price "
    . 'FROM sites s LEFT JOIN regions r ON r.id = s.region_id '
    . 'LEFT JOIN tariff_periods tp ON tp.region_id = s.region_id '
    . 'WHERE s.id = ? ORDER BY tp.start_time');
$st->execute(array($siteId));
$rows = $st->fetchAll();
$regionName = $rows ? $rows[0]['region_name'] : null;
$tariffs = array();
foreach ($rows as $row) { if ($row['period'] !== null) { $tariffs[] = $row; } }

echo json_encode(array(
    'daily'       => $daily,
    'monthly'     => $monthly,
    'today'       => $today ? $today : null,
    'region_name' => $regionName,
    'tariffs'     => $tariffs,
));
