#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
演示数据模拟器（新站 ess2）：向 MQTT broker 持续发布模拟遥测数据，
并模拟设备响应远程关机指令（回执主题 ess2/{SN}/cmdack）。
用法: python3 simulator.py   （Ctrl+C 停止）
"""
import json
import math
import os
import random
import threading
import time

import paho.mqtt.client as mqtt

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(BASE_DIR, '..', 'config', 'settings.json'), encoding='utf-8') as f:
    MQTT = json.load(f)['mqtt']

PREFIX = str(MQTT.get('topic_prefix', 'ess2')).strip('/')
INTERVAL = 5  # 秒

# 站点坐标（演示：上海浦东 / 苏州工业园 / 广州黄埔）
SITES = [
    {'sn': 'ESS20260901001', 'pv_max': 180.0, 'load_base': 90.0,
     'lat': 31.2304160, 'lng': 121.4737010, 'fix': 1},
    {'sn': 'ESS20260901002', 'pv_max': 90.0, 'load_base': 60.0,
     'lat': 31.2988860, 'lng': 120.5853160, 'fix': 1},
    {'sn': 'ESS20260901003', 'pv_max': 130.0, 'load_base': 70.0,
     'lat': 23.1066000, 'lng': 113.4610000, 'fix': 0},   # 模拟未定位站点
]

# 设备运行状态：被远程关机后切换，用于演示指令闭环
STATE = {s['sn']: 'run' for s in SITES}   # run / pcs_stopped / bms_off
LOCK = threading.Lock()


def on_connect(c, userdata, flags, rc):
    print('模拟器已连接 broker (rc=%s)' % rc)
    c.subscribe('%s/+/cmd' % PREFIX, 0)


def on_message(c, userdata, msg):
    """模拟设备侧：收到关机指令后回执（真实设备由固件实现这段逻辑）"""
    try:
        parts = msg.topic.split('/')
        if len(parts) != 3 or parts[2] != 'cmd':
            return
        sn = parts[1]
        d = json.loads(msg.payload.decode('utf-8'))
        cid = d.get('command_id')
        cmd = str(d.get('cmd', ''))
        print('  收到指令 [%s] cmd=%s id=%s' % (sn, cmd, cid))
        # 模拟设备处理耗时
        time.sleep(random.uniform(0.5, 2.0))
        with LOCK:
            if cmd == 'pcs_stop':
                STATE[sn] = 'pcs_stopped'
                code, m = 'OK', 'PCS 已停机，BMS 保持在线'
            elif cmd == 'pcs_start':
                STATE[sn] = 'run'
                code, m = 'OK', 'PCS 已启动并网'
            elif cmd == 'bms_poweroff':
                STATE[sn] = 'bms_off'
                code, m = 'OK', 'BMS 主继电器已断开，设备即将失联'
            else:
                code, m = 'ERR-UNSUPPORTED', '不支持的指令: %s' % cmd
        c.publish('%s/%s/cmdack' % (PREFIX, sn), json.dumps({
            'sn': sn, 'command_id': cid, 'cmd': cmd, 'ok': code == 'OK',
            'code': code, 'msg': m,
            'ts': time.strftime('%Y-%m-%d %H:%M:%S'),
        }, ensure_ascii=False))
    except Exception as e:
        print('处理指令失败: %s' % e)


def main():
    c = mqtt.Client()
    c.on_connect = on_connect
    c.on_message = on_message
    if MQTT.get('user'):
        c.username_pw_set(MQTT['user'], MQTT.get('pass') or None)
    c.connect(MQTT['host'], int(MQTT.get('port', 1883)), 60)
    c.loop_start()
    print('模拟器已启动，主题前缀: %s，间隔 %ds，Ctrl+C 退出' % (PREFIX, INTERVAL))

    soc = {s['sn']: random.uniform(30, 90) for s in SITES}
    daily_c = {s['sn']: 0.0 for s in SITES}
    daily_d = {s['sn']: 0.0 for s in SITES}
    step_h = INTERVAL / 3600.0

    while True:
        now = time.strftime('%Y-%m-%d %H:%M:%S')
        hour = (time.time() % 86400) / 3600.0  # 0-24
        for s in SITES:
            sn = s['sn']
            with LOCK:
                st = STATE[sn]
            if st == 'bms_off':
                # BMS 已下电：整机停止上报（模拟失联）
                continue
            stopped = (st == 'pcs_stopped')
            # 白天光伏近似正弦曲线
            pv = round(max(0.0, s['pv_max'] * math.sin(max(0.0, (hour - 6)) / 12 * math.pi)) if 6 <= hour <= 18 else 0.0, 1)
            load = round(s['load_base'] + random.uniform(-8, 8), 1)
            if stopped:
                # PCS 停机：不再充放电，光伏与负载由电网直接承担
                bat = 0.0
                grid = round(load - pv, 1)
            elif pv >= load:
                bat = round(pv - load, 1)   # 余电充电（正=充电）
                grid = 0.0
            else:
                bat = -round(min((load - pv) * 0.6, s['pv_max'] * 0.5), 1)  # 电池放电
                grid = round(load - pv + bat, 1)                            # 缺口由电网补
            soc[sn] = round(min(100.0, max(5.0, soc[sn] + bat / max(s['pv_max'], 1) * 100 * 0.02)), 2)
            daily_c[sn] = round(daily_c[sn] + max(bat, 0) * step_h, 2)
            daily_d[sn] = round(daily_d[sn] + max(-bat, 0) * step_h, 2)

            payload = {
                'sn': sn, 'ts': now,
                'soc': soc[sn], 'soh': 98.5,
                'pv_power_kw': pv, 'grid_power_kw': grid, 'load_power_kw': load,
                'battery_power_kw': bat,
                'daily_charge_kwh': daily_c[sn], 'daily_discharge_kwh': daily_d[sn],
                'total_charge_kwh': round(15200 + daily_c[sn], 2),
                'total_discharge_kwh': round(14600 + daily_d[sn], 2),
                'battery_temp_c': round(27 + random.uniform(-1, 2), 1),
            }
            c.publish('%s/%s/telemetry' % (PREFIX, sn), json.dumps(payload, ensure_ascii=False))

            # ---- GPS 定位上报 ----
            if s['fix']:
                # 已定位：坐标带极小抖动（模拟静态站点的定位漂移）
                lat = round(s['lat'] + random.uniform(-0.000015, 0.000015), 7)
                lng = round(s['lng'] + random.uniform(-0.000015, 0.000015), 7)
                c.publish('%s/%s/gps' % (PREFIX, sn), json.dumps({
                    'sn': sn, 'ts': now, 'fix': 1,
                    'lat': lat, 'lng': lng,
                    'altitude_m': round(12 + random.uniform(-1, 1), 1),
                    'speed_kmh': 0.0,
                    'course_deg': round(random.uniform(0, 360), 1),
                    'satellites': random.randint(8, 13),
                    'hdop': round(random.uniform(0.6, 1.2), 1),
                }, ensure_ascii=False))
            else:
                # 未定位：仅上报状态（无有效经纬度），用于验证"定位失败"展示
                c.publish('%s/%s/gps' % (PREFIX, sn), json.dumps({
                    'sn': sn, 'ts': now, 'fix': 0,
                    'satellites': random.randint(0, 4),
                    'hdop': round(random.uniform(3.0, 6.0), 1),
                }, ensure_ascii=False))

            # ---- BMS 详细数据：1 簇 x 26 个电芯 ----
            n_cells = 26
            cells = []
            for i in range(n_cells):
                v = 3.30 + soc[sn] / 100 * 0.25 + random.uniform(-0.02, 0.02)
                t = 26 + random.uniform(0, 4) + i % 3
                cells.append({'i': i + 1, 'v': round(v, 3), 't': round(t, 1)})
            vs = [x['v'] for x in cells]
            ts = [x['t'] for x in cells]
            imax_v = vs.index(max(vs)) + 1
            imin_v = vs.index(min(vs)) + 1
            imax_t = ts.index(max(ts)) + 1
            imin_t = ts.index(min(ts)) + 1
            pack_voltage = round(sum(vs), 2)
            pack_current = round(payload['battery_power_kw'] * 1000 / pack_voltage, 2) if pack_voltage else 0.0
            bms_payload = {
                'sn': sn, 'ts': now,
                'pack_voltage_v': pack_voltage, 'pack_current_a': pack_current,
                'soc': soc[sn], 'soh': 98.5, 'cycle_count': 512,
                'env_temp_c': 25.5,
                'max_cell_voltage_v': max(vs), 'max_cell_voltage_idx': imax_v,
                'min_cell_voltage_v': min(vs), 'min_cell_voltage_idx': imin_v,
                'max_cell_temp_c': max(ts), 'max_cell_temp_idx': imax_t,
                'min_cell_temp_c': min(ts), 'min_cell_temp_idx': imin_t,
                'charge_limit_a': 100.0, 'discharge_limit_a': 100.0,
                'insulation_kohm': round(520 + random.uniform(-15, 15), 1),
                'cluster_count': 1, 'cell_count': n_cells,
                'status': '停机' if stopped else '运行',
                'clusters': [{'cluster_id': 1, 'cells': cells}],
            }
            c.publish('%s/%s/bms' % (PREFIX, sn), json.dumps(bms_payload, ensure_ascii=False))

            # ---- PCS 逆变器详细数据 ----
            i_ac = 0.0 if stopped else round(load / 1.732 / 0.38, 1)
            pcs_payload = {
                'sn': sn, 'ts': now,
                'status': '停机' if stopped else '并网运行',
                'ac_voltage_a': round(380 + random.uniform(-3, 3), 1),
                'ac_voltage_b': round(380 + random.uniform(-3, 3), 1),
                'ac_voltage_c': round(380 + random.uniform(-3, 3), 1),
                'ac_current_a': round(i_ac * random.uniform(0.95, 1.05), 1),
                'ac_current_b': round(i_ac * random.uniform(0.95, 1.05), 1),
                'ac_current_c': round(i_ac * random.uniform(0.95, 1.05), 1),
                'grid_freq_hz': round(50 + random.uniform(-0.05, 0.05), 2),
                'active_power_kw': 0.0 if stopped else round(load, 2),
                'reactive_power_kvar': 0.0 if stopped else round(load * random.uniform(0.05, 0.15), 2),
                'power_factor': 1.0 if stopped else round(0.97 + random.uniform(0, 0.025), 3),
                'dc_voltage_v': pack_voltage,
                'dc_current_a': 0.0 if stopped else round(abs(pack_current), 1),
                'igbt_temp_c': round(32 + random.uniform(-1, 2), 1) if stopped else round(41 + random.uniform(-2, 4), 1),
                'env_temp_c': round(28 + random.uniform(-1, 2), 1),
                'alarm_code': '',
            }
            c.publish('%s/%s/pcs' % (PREFIX, sn), json.dumps(pcs_payload, ensure_ascii=False))

            # 约 0.2% 概率发布一条演示告警
            if random.random() < 0.002:
                alarm = {'sn': sn, 'ts': now, 'code': 'BMS-TEMP-HIGH',
                         'level': 'warning', 'message': '电池簇温度偏高: %.1f℃' % payload['battery_temp_c']}
                c.publish('%s/%s/alarm' % (PREFIX, sn), json.dumps(alarm, ensure_ascii=False))
        time.sleep(INTERVAL)


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        print('\n模拟器已停止')
