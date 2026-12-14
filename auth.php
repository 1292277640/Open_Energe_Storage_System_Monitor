<?php
/**
 * 会话与权限：admin 可查看全部站点；customer 只能查看自己客户名下（拥有产权）的站点
 */
require_once __DIR__ . '/db.php';

function current_user()
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    return isset($_SESSION['user']) ? $_SESSION['user'] : null;
}

function require_login()
{
    if (!current_user()) {
        header('Location: login.php');
        exit;
    }
}

function require_admin()
{
    require_login();
    if ($_SESSION['user']['role'] !== 'admin') {
        http_response_code(403);
        exit('无权限访问');
    }
}

/** 当前用户可见的站点列表 */
function user_sites(PDO $pdo, array $user)
{
    if ($user['role'] === 'admin') {
        return $pdo->query(
            'SELECT s.*, c.name AS customer_name FROM sites s
             LEFT JOIN customers c ON c.id = s.customer_id ORDER BY s.id'
        )->fetchAll();
    }
    $st = $pdo->prepare(
        'SELECT s.*, c.name AS customer_name FROM sites s
         LEFT JOIN customers c ON c.id = s.customer_id
         WHERE s.customer_id = ? ORDER BY s.id'
    );
    $st->execute(array($user['customer_id']));
    return $st->fetchAll();
}

/** 校验站点访问权限，返回站点行或 null */
function can_access_site(PDO $pdo, array $user, $siteId)
{
    $st = $pdo->prepare('SELECT * FROM sites WHERE id = ?');
    $st->execute(array((int)$siteId));
    $site = $st->fetch();
    if (!$site) {
        return null;
    }
    if ($user['role'] === 'admin' || (int)$site['customer_id'] === (int)$user['customer_id']) {
        return $site;
    }
    return null;
}

/** 是否允许对该站点下发远程指令（admin 全部；customer 仅自有权属站点） */
function can_command_site(PDO $pdo, array $user, $siteId)
{
    return can_access_site($pdo, $user, $siteId) !== null;
}

/** 读取 config/settings.json */
function app_config()
{
    static $cfg = null;
    if ($cfg === null) {
        $raw = @file_get_contents(__DIR__ . '/config/settings.json');
        $cfg = $raw ? json_decode($raw, true) : array();
        if (!is_array($cfg)) { $cfg = array(); }
    }
    return $cfg;
}

/** 资源相对路径（支持站点挂在子路径，如 /ess2） */
function base_url($path = '')
{
    $cfg = app_config();
    $base = isset($cfg['site']['base_url']) ? rtrim($cfg['site']['base_url'], '/') : '';
    return $base . ($path === '' ? '' : '/' . ltrim($path, '/'));
}

/**
 * 通过 MQTT 向设备下发远程指令。
 * Web 进程不直接持有 MQTT 长连接，指令写入 site_commands 表后由
 * mqtt/command_publisher.py 常驻进程投递（见该文件的说明）。
 * 返回 array(ok, message)
 */
function publish_command(PDO $pdo, array $user, array $site, $cmd, $reason)
{
    $allowed = array('pcs_stop', 'pcs_start', 'bms_poweroff');
    if (!in_array($cmd, $allowed, true)) {
        return array(false, '不支持的指令类型');
    }
    $siteId = (int)$site['id'];
    if (!can_command_site($pdo, $user, $siteId)) {
        return array(false, '无权对该站点下发指令');
    }
    // 同一站点存在未确认指令时禁止重复下发（避免误触同时下发多条）
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM site_commands WHERE site_id = ? AND status IN ('pending','sent')");
    $st->execute(array($siteId));
    if ((int)$st->fetchColumn() > 0) {
        return array(false, '该站点已有指令正在等待设备确认，请稍后再试');
    }

    $st = $pdo->prepare(
        'INSERT INTO site_commands (site_id, cmd, reason, status, issued_by, issued_name) '
        . 'VALUES (?,?,?,?,?,?)');
    $st->execute(array(
        $siteId, $cmd, mb_substr((string)$reason, 0, 200), 'pending',
        (int)$user['id'],
        (string)($user['display_name'] !== '' ? $user['display_name'] : $user['username']),
    ));
    $newId = (int)$pdo->lastInsertId();
    return array(true, '指令已受理（编号 #' . $newId . '），等待设备回执', $newId);
}

/** 指令类型中文名 */
function cmd_name($cmd)
{
    $map = array(
        'pcs_stop'    => 'PCS 停机',
        'pcs_start'   => 'PCS 开机',
        'bms_poweroff' => 'BMS 下电',
    );
    return isset($map[$cmd]) ? $map[$cmd] : $cmd;
}

/** 指令状态中文名 + 展示样式 */
function cmd_status_meta($status)
{
    $map = array(
        'pending' => array('待下发', 'offline'),
        'sent'    => array('已下发', 'online'),
        'acked'   => array('执行成功', 'online'),
        'failed'  => array('执行失败', 'alarm'),
        'timeout' => array('超时未回执', 'alarm'),
    );
    return isset($map[$status]) ? $map[$status] : array($status, 'offline');
}
