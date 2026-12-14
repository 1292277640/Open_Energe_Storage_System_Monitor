#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
远程指令投递服务（新站 ess2）

职责：把 PHP 写入 site_commands 表的待发指令投递到 MQTT 主题 ess2/{站点SN}/cmd，
     并把超时未回执的指令标记为 timeout。

设计说明：
  Web 进程（PHP）不适合长期持有 MQTT 连接，因此采用"数据库队列 + 常驻投递进程"：
    PHP 下发 -> INSERT site_commands(status='pending')
    本进程    -> 取 pending 记录，publish 到 ess2/{SN}/cmd，置 status='sent', sent_at=NOW()
    设备      -> 执行后 publish ess2/{SN}/cmdack
    subscriber-> 收到 cmdack 更新 status='acked'/'failed', ack_at/ack_result
  本进程同时负责超时兜底：sent 超过 CMD_TIMEOUT_SEC 仍无回执 -> status='timeout'

用法: python3 command_publisher.py   （建议注册为 systemd 服务常驻运行）
"""
import json
import logging
import os
import sys
import time

import pymysql
import paho.mqtt.client as mqtt

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(BASE_DIR, '..', 'config', 'settings.json'), encoding='utf-8') as f:
    CFG = json.load(f)

DB_CFG, MQTT_CFG = CFG['db'], CFG['mqtt']
PREFIX = str(MQTT_CFG.get('topic_prefix', 'ess2')).strip('/')
CMD_TIMEOUT_SEC = int(CFG.get('site', {}).get('command_timeout_sec', 60))
POLL_INTERVAL = 2      # 秒，扫描待发指令
SWEEP_INTERVAL = 15    # 秒，扫描超时指令

logging.basicConfig(level=logging.INFO, format='%(asctime)s [%(levelname)s] %(message)s')
log = logging.getLogger('cmd-publisher')


def get_conn():
    return pymysql.connect(
        host=DB_CFG['host'], port=int(DB_CFG['port']), user=DB_CFG['user'],
        password=DB_CFG['pass'], database=DB_CFG['name'],
        charset='utf8mb4', autocommit=True,
        connect_timeout=10, read_timeout=30, write_timeout=30)


def fetch_pending(cur, limit=10):
    cur.execute(
        "SELECT c.id, c.site_id, c.cmd, s.sn FROM site_commands c "
        "JOIN sites s ON s.id = c.site_id "
        "WHERE c.status = 'pending' ORDER BY c.id LIMIT %s", (limit,))
    return cur.fetchall()


def mark_sent(cur, cid, when):
    cur.execute("UPDATE site_commands SET status='sent', sent_at=%s WHERE id=%s AND status='pending'",
                (when, cid))


def sweep_timeout(cur, when):
    cur.execute(
        "UPDATE site_commands SET status='timeout', ack_at=%s, "
        "ack_result=CONCAT('设备在 ', %s, ' 秒内未回执') "
        "WHERE status='sent' AND sent_at IS NOT NULL "
        "AND sent_at < DATE_SUB(%s, INTERVAL %s SECOND)",
        (when, CMD_TIMEOUT_SEC, when, CMD_TIMEOUT_SEC))
    return cur.rowcount


def main():
    client = mqtt.Client()
    if MQTT_CFG.get('user'):
        client.username_pw_set(MQTT_CFG['user'], MQTT_CFG.get('pass') or None)
    client.connect(MQTT_CFG['host'], int(MQTT_CFG.get('port', 1883)), keepalive=60)
    client.loop_start()
    log.info('指令投递服务已启动，主题前缀 %s，超时 %ds', PREFIX, CMD_TIMEOUT_SEC)

    conn = get_conn()
    last_sweep = 0.0

    while True:
        try:
            now = time.strftime('%Y-%m-%d %H:%M:%S')
            cur = conn.cursor()
            for cid, site_id, cmd, sn in fetch_pending(cur):
                topic = '%s/%s/cmd' % (PREFIX, sn)
                payload = json.dumps({
                    'command_id': cid,
                    'sn': sn,
                    'cmd': cmd,
                    'ts': now,
                }, ensure_ascii=False)
                info = client.publish(topic, payload, qos=1)
                if info.rc == mqtt.MQTT_ERR_SUCCESS:
                    mark_sent(cur, cid, now)
                    log.info('指令已投递 #%s %s -> %s', cid, cmd, topic)
                else:
                    log.error('投递失败 #%s rc=%s', cid, info.rc)

            # 超时兜底
            if time.time() - last_sweep > SWEEP_INTERVAL:
                n = sweep_timeout(cur, now)
                if n:
                    log.warning('标记超时指令 %d 条', n)
                last_sweep = time.time()
            cur.close()
        except Exception:
            log.exception('指令投递循环异常，重建数据库连接')
            try:
                conn.close()
            except Exception:
                pass
            try:
                conn = get_conn()
            except Exception:
                log.exception('重建连接失败，5 秒后重试')
                time.sleep(5)
        time.sleep(POLL_INTERVAL)


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        log.info('指令投递服务已停止')
        sys.exit(0)
