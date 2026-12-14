<?php
/**
 * 数据库连接（PDO / MariaDB）
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = json_decode(file_get_contents(__DIR__ . '/config/settings.json'), true);
        $db  = $cfg['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']);
        $pdo = new PDO($dsn, $db['user'], $db['pass'], array(
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ));
    }
    return $pdo;
}

/** HTML 转义 */
function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** 功率格式化 */
function fmt_kw($v)
{
    return $v === null ? '—' : round((float)$v, 1) . ' kW';
}

/* ================= 地图坐标转换 =================
 * 设备 GPS 上报的是 WGS-84（国际原始坐标）；
 * 国内地图（高德/腾讯用 GCJ-02，百度用 BD-09）出于保密要求做了非线性偏移，
 * 直接拿 WGS-84 坐标去标点会偏移约 300–500 米。下面两个函数做转换。
 */

/** 判断坐标是否在中国境外（境外不偏移，直接用原始坐标） */
function _out_of_china($lat, $lng)
{
    return ($lng < 73.66 || $lng > 135.05 || $lat < 3.86 || $lat > 53.55);
}

/** WGS-84 → GCJ-02（高德 / 腾讯） */
function wgs84_to_gcj02($lat, $lng)
{
    $lat = (float)$lat;
    $lng = (float)$lng;
    if (_out_of_china($lat, $lng)) {
        return array($lat, $lng);
    }
    $a  = 6378245.0;              // 克拉索夫斯基椭球长半轴
    $ee = 0.00669342162296594323; // 偏心率平方

    $dLat = _transform_lat($lng - 105.0, $lat - 35.0);
    $dLng = _transform_lng($lng - 105.0, $lat - 35.0);
    $radLat = $lat / 180.0 * M_PI;
    $magic  = sin($radLat);
    $magic  = 1 - $ee * $magic * $magic;
    $sqrtMagic = sqrt($magic);
    $dLat = ($dLat * 180.0) / (($a * (1 - $ee)) / ($magic * $sqrtMagic) * M_PI);
    $dLng = ($dLng * 180.0) / ($a / $sqrtMagic * cos($radLat) * M_PI);
    return array($lat + $dLat, $lng + $dLng);
}

/** GCJ-02 → BD-09（百度，如需使用） */
function gcj02_to_bd09($lat, $lng)
{
    $lat = (float)$lat;
    $lng = (float)$lng;
    $x = $lng;
    $y = $lat;
    $z = sqrt($x * $x + $y * $y) + 0.00002 * sin($y * M_PI * 3000.0 / 180.0);
    $theta = atan2($y, $x) + 0.000003 * cos($x * M_PI * 3000.0 / 180.0);
    return array($z * sin($theta) + 0.006, $z * cos($theta) + 0.0065);
}

function _transform_lat($x, $y)
{
    $ret = -100.0 + 2.0 * $x + 3.0 * $y + 0.2 * $y * $y + 0.1 * $x * $y + 0.2 * sqrt(abs($x));
    $ret += (20.0 * sin(6.0 * $x * M_PI) + 20.0 * sin(2.0 * $x * M_PI)) * 2.0 / 3.0;
    $ret += (20.0 * sin($y * M_PI) + 40.0 * sin($y / 3.0 * M_PI)) * 2.0 / 3.0;
    $ret += (160.0 * sin($y / 12.0 * M_PI) + 320 * sin($y * M_PI / 30.0)) * 2.0 / 3.0;
    return $ret;
}

function _transform_lng($x, $y)
{
    $ret = 300.0 + $x + 2.0 * $y + 0.1 * $x * $x + 0.1 * $x * $y + 0.1 * sqrt(abs($x));
    $ret += (20.0 * sin(6.0 * $x * M_PI) + 20.0 * sin(2.0 * $x * M_PI)) * 2.0 / 3.0;
    $ret += (20.0 * sin($x * M_PI) + 40.0 * sin($x / 3.0 * M_PI)) * 2.0 / 3.0;
    $ret += (150.0 * sin($x / 12.0 * M_PI) + 300.0 * sin($x / 30.0 * M_PI)) * 2.0 / 3.0;
    return $ret;
}
