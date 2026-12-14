#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
收益统计计算服务
从 telemetry_history 梯形积分计算：光伏发电量/收益（按分时电价）、
电池充/放电量按时段拆分 -> 峰谷套利收益，写入 energy_stats_daily，
并从日表汇总刷新 energy_stats_monthly。

支持回填：自动统计 telemetry_history 中最早日期至今的所有天数（幂等）。
建议由 systemd timer 每 10 分钟执行一次。
用法: python3 stats_worker.py [YYYY-MM-DD ...]   （不传参则自动确定统计范围）
"""
import datetime
import json
import logging
import os
import sys

import pymysql

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(BASE_DIR, '..', 'config', 'settings.json'), encoding='utf-8') as f:
    CFG = json.load(f)
DB_CFG = CFG['db']

logging.basicConfig(level=logging.INFO, format='%(asctime)s [%(levelname)s] %(message)s')
log = logging.getLogger('ess-stats')

PERIOD_CN = {'sharp': '尖', 'peak': '峰', 'flat': '平', 'valley': '谷'}


def get_conn():
    return pymysql.connect(
        host=DB_CFG['host'], port=int(DB_CFG['port']), user=DB_CFG['user'],
        password=DB_CFG['pass'], database=DB_CFG['name'],
        charset='utf8mb4', autocommit=True)


def load_tariffs(conn):
    """经站点->地域关联取电价，返回 {site_id: [(start_sec, end_sec, price), ...]}，end 00:00 视为 86400"""
    cur = conn.cursor()
    cur.execute(
        'SELECT s.id, tp.start_time, tp.end_time, tp.price '
        'FROM tariff_periods tp JOIN sites s ON s.region_id = tp.region_id '
        'ORDER BY s.id, tp.start_time')
    out = {}
    for sid, st, et, price in cur.fetchall():
        s = st.seconds if hasattr(st, 'seconds') else int(st[:2]) * 3600 + int(st[3:5]) * 60 + int(st[6:8])
        e = et.seconds if hasattr(et, 'seconds') else int(et[:2]) * 3600 + int(et[3:5]) * 60 + int(et[6:8])
        if e == 0:
            e = 86400
        out.setdefault(sid, []).append((s, e, float(price)))
    cur.close()
    return out


def price_at(periods, tod_sec):
    for s, e, p in periods:
        if s <= tod_sec < e:
            return p
    return 0.0


def compute_day(conn, sid, day, periods):
    """对站点 sid 在 day 这一天做积分统计并 UPSERT"""
    day_start = datetime.datetime.combine(day, datetime.time.min)
    day_end = day_start + datetime.timedelta(days=1)
    cur = conn.cursor()
    cur.execute(
        'SELECT reported_at, pv_power_kw, battery_power_kw FROM telemetry_history '
        'WHERE site_id=%s AND reported_at>=%s AND reported_at<%s ORDER BY reported_at',
        (sid, day_start, day_end))
    rows = cur.fetchall()

    pv_kwh = pv_rev = ch_kwh = dis_kwh = ch_cost = dis_rev = 0.0
    prev = None
    for reported_at, pv, bat in rows:
        t = reported_at if isinstance(reported_at, datetime.datetime) else datetime.datetime.strptime(str(reported_at), '%Y-%m-%d %H:%M:%S')
        p_pv = float(pv) if pv is not None else 0.0
        p_bat = float(bat) if bat is not None else 0.0
        if prev is not None:
            t0, pv0, bat0 = prev
            dt = (t - t0).total_seconds()
            if 0 < dt <= 3600:  # 超过 1 小时的断档不计入
                mid_tod = int((t0 + (t - t0) / 2).strftime('%H')) * 3600 + (t0 + (t - t0) / 2).minute * 60 + (t0 + (t - t0) / 2).second
                price = price_at(periods, mid_tod)
                pv_kwh += (pv0 + p_pv) / 2 * dt / 3600.0
                pv_rev += (pv0 + p_pv) / 2 * dt / 3600.0 * price
                if p_bat >= 0:
                    ch = (bat0 + p_bat) / 2
                    ch_kwh += ch * dt / 3600.0
                    ch_cost += ch * dt / 3600.0 * price
                else:
                    d = -(bat0 + p_bat) / 2
                    dis_kwh += d * dt / 3600.0
                    dis_rev += d * dt / 3600.0 * price
        prev = (t, p_pv, p_bat)
    cur.close()

    arb = dis_rev - ch_cost
    total = pv_rev + arb
    cur = conn.cursor()
    cur.execute(
        'INSERT INTO energy_stats_daily '
        '(site_id, stat_date, pv_gen_kwh, pv_revenue, charge_kwh, discharge_kwh, '
        ' charge_cost, discharge_revenue, arbitrage_revenue, total_revenue, updated_at) '
        'VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,NOW()) '
        'ON DUPLICATE KEY UPDATE pv_gen_kwh=VALUES(pv_gen_kwh), pv_revenue=VALUES(pv_revenue), '
        'charge_kwh=VALUES(charge_kwh), discharge_kwh=VALUES(discharge_kwh), charge_cost=VALUES(charge_cost), '
        'discharge_revenue=VALUES(discharge_revenue), arbitrage_revenue=VALUES(arbitrage_revenue), '
        'total_revenue=VALUES(total_revenue), updated_at=NOW()',
        (sid, day, round(pv_kwh, 3), round(pv_rev, 3), round(ch_kwh, 3), round(dis_kwh, 3),
         round(ch_cost, 3), round(dis_rev, 3), round(arb, 3), round(total, 3)))
    cur.close()
    return total


def refresh_month(conn, day):
    cur = conn.cursor()
    cur.execute(
        'REPLACE INTO energy_stats_monthly '
        '(site_id, stat_month, pv_gen_kwh, pv_revenue, charge_kwh, discharge_kwh, '
        ' arbitrage_revenue, total_revenue) '
        'SELECT site_id, DATE_FORMAT(stat_date, \'%%Y-%%m\'), SUM(pv_gen_kwh), SUM(pv_revenue), '
        'SUM(charge_kwh), SUM(discharge_kwh), SUM(arbitrage_revenue), SUM(total_revenue) '
        'FROM energy_stats_daily WHERE DATE_FORMAT(stat_date, \'%%Y-%%m\')=%s '
        'GROUP BY site_id', (day.strftime('%Y-%m'),))
    cur.close()


def main():
    args = sys.argv[1:]
    conn = get_conn()

    if args:
        days = [datetime.datetime.strptime(a, '%Y-%m-%d').date() for a in args]
    else:
        # 统计范围：telemetry_history 最早日期（各站取最早）至今天 + 昨天
        cur = conn.cursor()
        cur.execute('SELECT MIN(reported_at) FROM telemetry_history')
        row = cur.fetchone()
        cur.close()
        earliest = row[0].date() if row and row[0] else datetime.date.today()
        today = datetime.date.today()
        yest = today - datetime.timedelta(days=1)
        days = []
        d = earliest
        while d <= today:
            days.append(d)
            d += datetime.timedelta(days=1)
        if yest not in days:
            days.append(yest)

    tariffs = load_tariffs(conn)
    cur = conn.cursor()
    cur.execute('SELECT id FROM sites')
    site_ids = [r[0] for r in cur.fetchall()]
    cur.close()

    for day in sorted(set(days)):
        for sid in site_ids:
            periods = tariffs.get(sid)
            if not periods:
                continue
            total = compute_day(conn, sid, day, periods)
            log.info('站点 %d %s 统计完成，当日总收益 %.2f 元', sid, day, total)
        refresh_month(conn, day)
    conn.close()
    log.info('收益统计完成，共 %d 天', len(set(days)))


if __name__ == '__main__':
    main()
