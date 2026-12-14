-- ============================================================
-- v3 增补：峰谷套利收益 + 光伏发电收益 统计
-- 用法: mysql -u root -p < sql/upgrade_v3.sql
-- 兼容 MariaDB 5.5+
-- ============================================================
USE ess_monitor;

-- 分时电价配置（时段边界需在整点，便于按时段积分）
CREATE TABLE IF NOT EXISTS tariff_periods (
  site_id INT UNSIGNED NOT NULL,
  period ENUM('sharp','peak','flat','valley') NOT NULL COMMENT '尖/峰/平/谷',
  start_time TIME NOT NULL COMMENT '开始时刻（含）',
  end_time TIME NOT NULL COMMENT '结束时刻（不含，00:00:00 表示次日零点）',
  price DECIMAL(6,4) NOT NULL DEFAULT 0 COMMENT '电价 元/kWh',
  PRIMARY KEY (site_id, start_time, period),
  CONSTRAINT fk_tariff_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='站点分时电价配置';

-- 按天收益统计（由 stats_worker.py 定时重算，幂等）
CREATE TABLE IF NOT EXISTS energy_stats_daily (
  site_id INT UNSIGNED NOT NULL,
  stat_date DATE NOT NULL,
  pv_gen_kwh DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '光伏发电量 kWh',
  pv_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '光伏收益 元（自发自用抵扣电费）',
  charge_kwh DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '电池充电量 kWh',
  discharge_kwh DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '电池放电量 kWh',
  charge_cost DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '充电电费成本 元（按谷/平时段价）',
  discharge_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '放电抵扣电费 元（按峰/平时段价）',
  arbitrage_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '峰谷套利净收益 元 = 放电收益-充电成本',
  total_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '当日总收益 元 = 光伏收益+套利收益',
  updated_at DATETIME NULL,
  PRIMARY KEY (site_id, stat_date),
  CONSTRAINT fk_esd_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='按天收益统计';

-- 按月收益统计（由 stats_worker.py 从日表汇总刷新）
CREATE TABLE IF NOT EXISTS energy_stats_monthly (
  site_id INT UNSIGNED NOT NULL,
  stat_month CHAR(7) NOT NULL COMMENT 'YYYY-MM',
  pv_gen_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
  pv_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
  charge_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
  discharge_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
  arbitrage_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, stat_month),
  CONSTRAINT fk_esm_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='按月收益统计';

-- ============================================================
-- 示例分时电价（典型工商业两充两放价目，可在管理后台/SQL 中调整）
-- 尖 19-21 时 1.20；峰 8-12、17-19 时 1.00；平 12-17、21-24 时 0.60；谷 0-8 时 0.30
-- ============================================================
INSERT IGNORE INTO tariff_periods (site_id, period, start_time, end_time, price) VALUES
  (1,'valley','00:00:00','08:00:00',0.3000),
  (1,'peak',  '08:00:00','12:00:00',1.0000),
  (1,'flat',  '12:00:00','17:00:00',0.6000),
  (1,'peak',  '17:00:00','19:00:00',1.0000),
  (1,'sharp', '19:00:00','21:00:00',1.2000),
  (1,'flat',  '21:00:00','00:00:00',0.6000),
  (2,'valley','00:00:00','08:00:00',0.3000),
  (2,'peak',  '08:00:00','12:00:00',1.0000),
  (2,'flat',  '12:00:00','17:00:00',0.6000),
  (2,'peak',  '17:00:00','19:00:00',1.0000),
  (2,'sharp', '19:00:00','21:00:00',1.2000),
  (2,'flat',  '21:00:00','00:00:00',0.6000),
  (3,'valley','00:00:00','08:00:00',0.3000),
  (3,'peak',  '08:00:00','12:00:00',1.0000),
  (3,'flat',  '12:00:00','17:00:00',0.6000),
  (3,'peak',  '17:00:00','19:00:00',1.0000),
  (3,'sharp', '19:00:00','21:00:00',1.2000),
  (3,'flat',  '21:00:00','00:00:00',0.6000);
