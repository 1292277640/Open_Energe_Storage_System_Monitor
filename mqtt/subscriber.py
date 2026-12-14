#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
MQTT 遥测数据入库服务（新站 ess2）
订阅 ess2/+/telemetry、bms、pcs、gps、alarm、cmdack，写入 MariaDB。
用法: python3 subscriber.py  （建议注册为 systemd 服务常驻运行）
"""
import json
import logging
import os
import threading
import time

import pymysql
import paho.mqtt.client as mqtt

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(BASE_DIR, '..', 'config', 'settings.json'), encoding='utf-8') as f:
    CFG = json.load(f)

DB_CFG, MQTT_CFG = CFG['db'], CFG['mqtt']
PREFIX = str(MQTT_CFG.get('topic_prefix', 'ess')).strip('/')
OFFLINE_AFTER_MIN = 5  # 超过该时长未上报则标记离线

logging.basicConfig(level=logging.INFO, format='%(asctime)s [%(levelname)s] %(message)s')
log = logging.getLogger('mqtt-subscriber')

# 每个线程独立持有一条 MySQL 连接：MQTT 回调线程与离线扫描线程互不干扰，
# 避免"Packet sequence number wrong"竞态；连接带 read/write 超时，
# 半开/死连接最多阻塞 30 秒即报错自愈，不会把 MQTT 主循环堵死。
_local = threading.local()

DB_KW = dict(connect_timeout=10, read_timeout=30, write_timeout=30)

_site_cache = {}


def get_conn():
    conn = getattr(_local, 'conn', None)
    if conn is not None:
        try:
            conn.ping(reconnect=True)
            return conn
        except Exception:
            try:
                conn.close()
            except Exception:
                pass
            _local.conn = None
    conn = pymysql.connect(
        host=DB_CFG['host'], port=int(DB_CFG['port']), user=DB_CFG['user'],
        password=DB_CFG['pass'], database=DB_CFG['name'],
        charset='utf8mb4', autocommit=True, **DB_KW)
    _local.conn = conn
    return conn


def site_id_by_sn(sn):
    if sn in _site_cache:
        return _site_cache[sn]
    cur = get_conn().cursor()
    cur.execute('SELECT id FROM sites WHERE sn=%s', (sn,))
    row = cur.fetchone()
    cur.close()
    _site_cache[sn] = row[0] if row else None
    return _site_cache[sn]


SQL_UPSERT = (
    'INSERT INTO telemetry_realtime '
    '(site_id, reported_at, soc, soh, pv_power_kw, grid_power_kw, load_power_kw, battery_power_kw, '
    ' daily_charge_kwh, daily_discharge_kwh, total_charge_kwh, total_discharge_kwh, battery_temp_c, alarm_count) '
    'VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,'
    '        (SELECT COUNT(*) FROM alarms WHERE site_id=%s AND resolved_at IS NULL)) '
    'ON DUPLICATE KEY UPDATE reported_at=VALUES(reported_at), soc=VALUES(soc), soh=VALUES(soh), '
    'pv_power_kw=VALUES(pv_power_kw), grid_power_kw=VALUES(grid_power_kw), load_power_kw=VALUES(load_power_kw), '
    'battery_power_kw=VALUES(battery_power_kw), daily_charge_kwh=VALUES(daily_charge_kwh), '
    'daily_discharge_kwh=VALUES(daily_discharge_kwh), total_charge_kwh=VALUES(total_charge_kwh), '
    'total_discharge_kwh=VALUES(total_discharge_kwh), battery_temp_c=VALUES(battery_temp_c), '
    'alarm_count=VALUES(alarm_count)'
)

SQL_HISTORY = (
    'INSERT INTO telemetry_history '
    '(site_id, reported_at, soc, pv_power_kw, grid_power_kw, load_power_kw, battery_power_kw, battery_temp_c) '
    'VALUES (%s,%s,%s,%s,%s,%s,%s,%s)'
)

SQL_UPSERT_BMS = (
    'INSERT INTO bms_realtime '
    '(site_id, reported_at, pack_voltage_v, pack_current_a, soc, soh, cycle_count, env_temp_c, '
    ' max_cell_voltage_v, max_cell_voltage_idx, min_cell_voltage_v, min_cell_voltage_idx, '
    ' max_cell_temp_c, max_cell_temp_idx, min_cell_temp_c, min_cell_temp_idx, '
    ' charge_limit_a, discharge_limit_a, insulation_kohm, cluster_count, cell_count, status) '
    'VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) '
    'ON DUPLICATE KEY UPDATE reported_at=VALUES(reported_at), pack_voltage_v=VALUES(pack_voltage_v), '
    'pack_current_a=VALUES(pack_current_a), soc=VALUES(soc), soh=VALUES(soh), cycle_count=VALUES(cycle_count), '
    'env_temp_c=VALUES(env_temp_c), max_cell_voltage_v=VALUES(max_cell_voltage_v), '
    'max_cell_voltage_idx=VALUES(max_cell_voltage_idx), min_cell_voltage_v=VALUES(min_cell_voltage_v), '
    'min_cell_voltage_idx=VALUES(min_cell_voltage_idx), max_cell_temp_c=VALUES(max_cell_temp_c), '
    'max_cell_temp_idx=VALUES(max_cell_temp_idx), min_cell_temp_c=VALUES(min_cell_temp_c), '
    'min_cell_temp_idx=VALUES(min_cell_temp_idx), charge_limit_a=VALUES(charge_limit_a), '
    'discharge_limit_a=VALUES(discharge_limit_a), insulation_kohm=VALUES(insulation_kohm), '
    'cluster_count=VALUES(cluster_count), cell_count=VALUES(cell_count), status=VALUES(status)'
)

SQL_UPSERT_PCS = (
    'INSERT INTO pcs_realtime '
    '(site_id, reported_at, status, ac_voltage_a, ac_voltage_b, ac_voltage_c, '
    ' ac_current_a, ac_current_b, ac_current_c, grid_freq_hz, active_power_kw, reactive_power_kvar, '
    ' power_factor, dc_voltage_v, dc_current_a, igbt_temp_c, env_temp_c, alarm_code) '
    'VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) '
    'ON DUPLICATE KEY UPDATE reported_at=VALUES(reported_at), status=VALUES(status), '
    'ac_voltage_a=VALUES(ac_voltage_a), ac_voltage_b=VALUES(ac_voltage_b), ac_voltage_c=VALUES(ac_voltage_c), '
    'ac_current_a=VALUES(ac_current_a), ac_current_b=VALUES(ac_current_b), ac_current_c=VALUES(ac_current_c), '
    'grid_freq_hz=VALUES(grid_freq_hz), active_power_kw=VALUES(active_power_kw), '
    'reactive_power_kvar=VALUES(reactive_power_kvar), power_factor=VALUES(power_factor), '
    'dc_voltage_v=VALUES(dc_voltage_v), dc_current_a=VALUES(dc_current_a), igbt_temp_c=VALUES(igbt_temp_c), '
    'env_temp_c=VALUES(env_temp_c), alarm_code=VALUES(alarm_code)'
)

SQL_CELL_DEL = 'DELETE FROM bms_cells WHERE site_id=%s'
SQL_CELL_INS = (
    'INSERT INTO bms_cells (site_id, cluster_id, cell_id, voltage_v, temp_c) VALUES (%s,%s,%s,%s,%s)'
)

# ---------- GPS 定位 ----------
SQL_UPSERT_GPS = (
    'UPDATE sites SET gps_reported_at=%s, gps_fix=%s, gps_satellites=%s, gps_hdop=%s, '
    ' last_altitude_m=%s, last_speed_kmh=%s, last_course_deg=%s, '
    ' last_lat=IF(%s=1, %s, last_lat), last_lng=IF(%s=1, %s, last_lng), '
    ' gps_fixed_at=IF(%s=1, %s, gps_fixed_at) '
    'WHERE id=%s'
)
SQL_GPS_HISTORY = (
    'INSERT INTO gps_history (site_id, reported_at, lat, lng, speed_kmh, satellites) '
    'VALUES (%s,%s,%s,%s,%s,%s)'
)

# ---------- 远程指令回执 ----------
SQL_CMD_ACK = (
    'UPDATE site_commands SET status=%s, ack_at=%s, ack_result=%s, ack_code=%s '
    'WHERE id=%s'
)


def _to_num(v):
    """把 '31.23' / 31.23 / '' 统一转成 float 或 None"""
    if v is None or v == '':
        return None
    try:
        return float(v)
    except (TypeError, ValueError):
        return None


def _to_int(v):
    n = _to_num(v)
    return None if n is None else int(n)


def handle_gps(cur, sid, now, data):
    """定位上报：更新 sites 定位字段，成功定位时追加轨迹点"""
    fix = 1 if (_to_int(data.get('fix')) or _to_int(data.get('valid')) or 0) else 0
    lat = _to_num(data.get('lat'))
    lng = _to_num(data.get('lng'))
    # 经纬度为 0 或明显越界视为无效定位
    if fix and (lat is None or lng is None or abs(lat) > 90 or abs(lng) > 180
                or (lat == 0 and lng == 0)):
        fix = 0
    sats = _to_int(data.get('satellites'))
    hdop = _to_num(data.get('hdop'))
    alt = _to_num(data.get('altitude_m'))
    spd = _to_num(data.get('speed_kmh'))
    crs = _to_num(data.get('course_deg'))

    cur.execute(SQL_UPSERT_GPS, (
        now, fix, sats, hdop, alt, spd, crs,
        fix, lat, fix, lng,
        fix, now,
        sid))
    if fix:
        cur.execute(SQL_GPS_HISTORY, (sid, now, lat, lng, spd, sats))


def handle_cmdack(cur, sid, now, data):
    """指令回执：更新 site_commands 对应记录状态"""
    cid = _to_int(data.get('command_id') or data.get('cmd_id') or data.get('id'))
    ok = _to_int(data.get('ok'))
    code = str(data.get('code', '') or '')
    result = str(data.get('msg') or data.get('result') or data.get('message') or '')
    if ok is None:
        ok = 1 if code.upper().startswith('OK') else 0
    status = 'acked' if ok else 'failed'
    if cid is None:
        # 设备未带回指令 id：回退到该站点最近一条未确认的指令
        cur.execute(
            "SELECT id FROM site_commands WHERE site_id=%s AND status IN ('pending','sent') "
            'ORDER BY id DESC LIMIT 1', (sid,))
        row = cur.fetchone()
        if not row:
            log.warning('收到 %s 的指令回执，但无待确认指令', sid)
            return
        cid = row[0]
    cur.execute(SQL_CMD_ACK, (status, now, result[:200], code[:40], cid))
    log.info('指令回执 site=%s cmd_id=%s -> %s', sid, cid, status)


def handle_bms(cur, sid, now, data):
    cur.execute(SQL_UPSERT_BMS, (
        sid, now, data.get('pack_voltage_v'), data.get('pack_current_a'), data.get('soc'),
        data.get('soh'), data.get('cycle_count'), data.get('env_temp_c'),
        data.get('max_cell_voltage_v'), data.get('max_cell_voltage_idx'),
        data.get('min_cell_voltage_v'), data.get('min_cell_voltage_idx'),
        data.get('max_cell_temp_c'), data.get('max_cell_temp_idx'),
        data.get('min_cell_temp_c'), data.get('min_cell_temp_idx'),
        data.get('charge_limit_a'), data.get('discharge_limit_a'), data.get('insulation_kohm'),
        data.get('cluster_count'), data.get('cell_count'), str(data.get('status', 'unknown'))))
    # 电芯级数据：每次上报全量刷新
    cur.execute(SQL_CELL_DEL, (sid,))
    rows = []
    for cl in data.get('clusters') or []:
        cid = cl.get('cluster_id', 1)
        for c in cl.get('cells') or []:
            rows.append((sid, cid, c.get('i'), c.get('v'), c.get('t')))
    if rows:
        cur.executemany(SQL_CELL_INS, rows)


def handle_pcs(cur, sid, now, data):
    cur.execute(SQL_UPSERT_PCS, (
        sid, now, str(data.get('status', 'unknown')),
        data.get('ac_voltage_a'), data.get('ac_voltage_b'), data.get('ac_voltage_c'),
        data.get('ac_current_a'), data.get('ac_current_b'), data.get('ac_current_c'),
        data.get('grid_freq_hz'), data.get('active_power_kw'), data.get('reactive_power_kvar'),
        data.get('power_factor'), data.get('dc_voltage_v'), data.get('dc_current_a'),
        data.get('igbt_temp_c'), data.get('env_temp_c'), str(data.get('alarm_code', ''))))


def on_connect(client, userdata, flags, rc):
    log.info('已连接 MQTT broker (rc=%s)', rc)
    client.subscribe([
        (PREFIX + '/+/telemetry', 0),
        (PREFIX + '/+/alarm', 0),
        (PREFIX + '/+/bms', 0),
        (PREFIX + '/+/pcs', 0),
        (PREFIX + '/+/gps', 0),
        (PREFIX + '/+/cmdack', 0),
    ])


def on_disconnect(client, userdata, rc):
    log.warning('与 MQTT broker 断开 (rc=%s)，将自动重连...', rc)


def on_message(client, userdata, msg):
    try:
        parts = msg.topic.split('/')
        if len(parts) != 3 or parts[0] != PREFIX:
            return
        sn, kind = parts[1], parts[2]
        sid = site_id_by_sn(sn)
        if sid is None:
            log.warning('未知站点 SN=%s，忽略消息 %s', sn, msg.topic)
            return
        data = json.loads(msg.payload.decode('utf-8'))
        conn = get_conn()
        cur = conn.cursor()
        now = str(data.get('ts') or time.strftime('%Y-%m-%d %H:%M:%S'))
        if kind == 'telemetry':
            cur.execute(SQL_UPSERT, (
                sid, now, data.get('soc'), data.get('soh'), data.get('pv_power_kw'),
                data.get('grid_power_kw'), data.get('load_power_kw'), data.get('battery_power_kw'),
                data.get('daily_charge_kwh'), data.get('daily_discharge_kwh'),
                data.get('total_charge_kwh'), data.get('total_discharge_kwh'),
                data.get('battery_temp_c'), sid))
            cur.execute(SQL_HISTORY, (
                sid, now, data.get('soc'), data.get('pv_power_kw'), data.get('grid_power_kw'),
                data.get('load_power_kw'), data.get('battery_power_kw'), data.get('battery_temp_c')))
            cur.execute("UPDATE sites SET status='online', last_seen=%s WHERE id=%s", (now, sid))
        elif kind == 'bms':
            handle_bms(cur, sid, now, data)
            cur.execute('UPDATE sites SET last_seen=%s WHERE id=%s', (now, sid))
        elif kind == 'pcs':
            handle_pcs(cur, sid, now, data)
            cur.execute('UPDATE sites SET last_seen=%s WHERE id=%s', (now, sid))
        elif kind == 'gps':
            handle_gps(cur, sid, now, data)
            cur.execute('UPDATE sites SET last_seen=%s WHERE id=%s', (now, sid))
        elif kind == 'cmdack':
            handle_cmdack(cur, sid, now, data)
        elif kind == 'alarm':
            cur.execute(
                'INSERT INTO alarms (site_id, code, level, message, reported_at) VALUES (%s,%s,%s,%s,%s)',
                (sid, str(data.get('code', '')), str(data.get('level', 'info')),
                 str(data.get('message', '')), now))
        cur.close()
        log.info('%s -> 入库完成', msg.topic)
    except Exception:
        log.exception('处理消息失败: %s', msg.topic)
        # 废弃本线程当前连接，下条消息经 ping/reconnect 重建，避免坏连接反复报错
        bad = getattr(_local, 'conn', None)
        try:
            if bad is not None:
                bad.close()
        except Exception:
            pass
        _local.conn = None


def offline_sweeper():
    """每 60 秒扫描一次，把长时间未上报的站点标记为离线"""
    while True:
        try:
            cur = get_conn().cursor()
            cur.execute(
                "UPDATE sites SET status='offline' WHERE status<>'offline' AND "
                '(last_seen IS NULL OR last_seen < NOW() - INTERVAL %d MINUTE)' % OFFLINE_AFTER_MIN)
            if cur.rowcount:
                log.info('标记离线站点 %d 个', cur.rowcount)
            cur.close()
        except Exception:
            log.exception('离线扫描失败')
        time.sleep(60)


def main():
    get_conn()  # 预热主线程（MQTT 回调）连接
    threading.Thread(target=offline_sweeper, daemon=True).start()

    client = mqtt.Client()
    client.on_connect = on_connect
    client.on_message = on_message
    if MQTT_CFG.get('user'):
        client.username_pw_set(MQTT_CFG['user'], MQTT_CFG.get('pass') or None)
    client.connect(MQTT_CFG['host'], int(MQTT_CFG.get('port', 1883)), keepalive=60)
    log.info('开始订阅 %s/+/telemetry、bms、pcs、gps、cmdack、alarm ...', PREFIX)
    client.loop_forever()


if __name__ == '__main__':
    main()
