-- ============================================================
-- 储能远程监控平台 · 新站（ess2）数据库初始化
-- 独立数据库 ess_monitor2，与原站 ess_monitor 完全隔离
-- 兼容 MariaDB 5.5 / 10.x
-- 用法: mysql -u root -p < sql/init.sql
-- 相对原站的新增内容（v5）：
--   1) sites 增加 GPS 定位字段（经纬度、是否成功定位、最后定位时间）
--   2) site_commands 远程指令表（PCS 停机 / 开机 / BMS 下电）
--   3) gps_history 定位轨迹表
-- ============================================================
CREATE DATABASE IF NOT EXISTS ess_monitor2 DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ess_monitor2;

-- 客户（产权方）
CREATE TABLE IF NOT EXISTS customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  contact VARCHAR(50) NOT NULL DEFAULT '',
  phone VARCHAR(30) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB COMMENT='客户（储能系统产权方）';

-- 登录用户：admin 全局管理；customer 通过 customer_id 绑定产权
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  display_name VARCHAR(50) NOT NULL DEFAULT '',
  role ENUM('admin','customer') NOT NULL DEFAULT 'customer',
  customer_id INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_users_customer FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB COMMENT='登录用户';

-- 储能站点（含 GPS 定位）
CREATE TABLE IF NOT EXISTS sites (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sn VARCHAR(50) NOT NULL UNIQUE COMMENT '站点/EMS 序列号，MQTT 主题标识',
  name VARCHAR(100) NOT NULL,
  address VARCHAR(200) NOT NULL DEFAULT '',
  rated_power_kw DECIMAL(8,2) NOT NULL DEFAULT 0 COMMENT '额定功率 kW',
  capacity_kwh DECIMAL(8,2) NOT NULL DEFAULT 0 COMMENT '电池容量 kWh',
  customer_id INT UNSIGNED NULL COMMENT '产权客户',
  status ENUM('online','offline','alarm') NOT NULL DEFAULT 'offline',
  last_seen DATETIME NULL COMMENT '最近上报时间',
  -- ---------- GPS 定位 ----------
  last_lat DECIMAL(10,7) NULL COMMENT '最后定位纬度',
  last_lng DECIMAL(10,7) NULL COMMENT '最后定位经度',
  last_altitude_m DECIMAL(7,1) NULL COMMENT '海拔 米',
  last_speed_kmh DECIMAL(6,1) NULL COMMENT '速度 km/h',
  last_course_deg DECIMAL(5,1) NULL COMMENT '航向 度',
  gps_fix TINYINT(1) NOT NULL DEFAULT 0 COMMENT '当前是否成功定位 1/0',
  gps_satellites TINYINT NULL COMMENT '可见卫星数',
  gps_hdop DECIMAL(4,1) NULL COMMENT '水平精度因子（越小越准）',
  gps_fixed_at DATETIME NULL COMMENT '最后一次成功定位时间',
  gps_reported_at DATETIME NULL COMMENT '最后一次收到定位报文时间',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_sites_customer FOREIGN KEY (customer_id) REFERENCES customers(id),
  KEY idx_sites_gps_fix (gps_fix)
) ENGINE=InnoDB COMMENT='储能站点';

-- 站点下设备
CREATE TABLE IF NOT EXISTS devices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id INT UNSIGNED NOT NULL,
  device_type ENUM('EMS','PCS','BMS','PV','METER','GPS') NOT NULL,
  sn VARCHAR(50) NOT NULL,
  model VARCHAR(80) NOT NULL DEFAULT '',
  status ENUM('online','offline','fault') NOT NULL DEFAULT 'offline',
  CONSTRAINT fk_devices_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE,
  KEY idx_devices_site (site_id)
) ENGINE=InnoDB COMMENT='站点设备';

-- 实时数据（每站点一行，UPSERT 更新）
CREATE TABLE IF NOT EXISTS telemetry_realtime (
  site_id INT UNSIGNED PRIMARY KEY,
  reported_at DATETIME NOT NULL,
  soc DECIMAL(5,2) DEFAULT NULL COMMENT '电池 SOC %',
  soh DECIMAL(5,2) DEFAULT NULL COMMENT '电池 SOH %',
  pv_power_kw DECIMAL(10,3) DEFAULT NULL COMMENT '光伏功率 kW',
  grid_power_kw DECIMAL(10,3) DEFAULT NULL COMMENT '电网功率 kW（正=购电）',
  load_power_kw DECIMAL(10,3) DEFAULT NULL COMMENT '负载功率 kW',
  battery_power_kw DECIMAL(10,3) DEFAULT NULL COMMENT '电池功率 kW（正=充电）',
  daily_charge_kwh DECIMAL(12,3) DEFAULT 0 COMMENT '当日充电量',
  daily_discharge_kwh DECIMAL(12,3) DEFAULT 0 COMMENT '当日放电量',
  total_charge_kwh DECIMAL(12,3) DEFAULT 0 COMMENT '累计充电量',
  total_discharge_kwh DECIMAL(12,3) DEFAULT 0 COMMENT '累计放电量',
  battery_temp_c DECIMAL(5,1) DEFAULT NULL COMMENT '电池温度 ℃',
  alarm_count INT NOT NULL DEFAULT 0 COMMENT '未处理告警数',
  CONSTRAINT fk_rt_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='实时遥测数据';

-- 历史数据（每次上报插入一行）
CREATE TABLE IF NOT EXISTS telemetry_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id INT UNSIGNED NOT NULL,
  reported_at DATETIME NOT NULL,
  soc DECIMAL(5,2) DEFAULT NULL,
  pv_power_kw DECIMAL(10,3) DEFAULT NULL,
  grid_power_kw DECIMAL(10,3) DEFAULT NULL,
  load_power_kw DECIMAL(10,3) DEFAULT NULL,
  battery_power_kw DECIMAL(10,3) DEFAULT NULL,
  battery_temp_c DECIMAL(5,1) DEFAULT NULL,
  CONSTRAINT fk_his_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE,
  KEY idx_his_site_time (site_id, reported_at)
) ENGINE=InnoDB COMMENT='历史遥测数据';

-- 告警
CREATE TABLE IF NOT EXISTS alarms (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id INT UNSIGNED NOT NULL,
  code VARCHAR(30) NOT NULL DEFAULT '',
  level ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
  message VARCHAR(200) NOT NULL DEFAULT '',
  reported_at DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  CONSTRAINT fk_alarms_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE,
  KEY idx_alarms_site_time (site_id, reported_at)
) ENGINE=InnoDB COMMENT='告警记录';

-- ============================================================
-- 示例数据
-- ============================================================
INSERT INTO customers (name, contact, phone) VALUES
  ('示例客户A（园区业主）', '张工', '13800000001'),
  ('示例客户B（工厂业主）', '李经理', '13800000002');

INSERT INTO sites (sn, name, address, rated_power_kw, capacity_kwh, customer_id,
                   last_lat, last_lng, last_altitude_m, last_speed_kmh, last_course_deg,
                   gps_fix, gps_satellites, gps_hdop, gps_fixed_at, gps_reported_at) VALUES
  ('ESS20260901001', '示范园区A座储能站', '示例市高新区科创路1号', 200.00, 400.00, 1,
   31.2304160, 121.4737010, 12.0, 0.0, 45.0, 1, 11, 0.8, NOW(), NOW()),
  ('ESS20260901002', '示范工厂B区储能站', '示例市经开区工业园3号', 100.00, 215.00, 1,
   31.2988860, 120.5853160, 8.0, 0.0, 0.0, 1, 9, 0.9, NOW(), NOW()),
  ('ESS20260901003', '物流园C仓储能站',   '示例市临港物流园8号仓', 150.00, 300.00, 2,
   23.1066000, 113.4610000, 22.0, 0.0, 180.0, 0, 3, 4.5, DATE_SUB(NOW(), INTERVAL 3 HOUR), NOW());

INSERT INTO devices (site_id, device_type, sn, model) VALUES
  (1,'EMS','EMS-A001','EMS-2000'),
  (1,'PCS','PCS-A001','PCS-100K'),
  (1,'BMS','BMS-A001','BMS-400K'),
  (1,'PV','PVA-A001','INV-180K'),
  (1,'GPS','GPS-A001','GNSS-AT6558'),
  (2,'EMS','EMS-B001','EMS-1000'),
  (2,'PCS','PCS-B001','PCS-50K'),
  (2,'BMS','BMS-B001','BMS-215K'),
  (2,'GPS','GPS-B001','GNSS-AT6558'),
  (3,'EMS','EMS-C001','EMS-1500'),
  (3,'PCS','PCS-C001','PCS-75K'),
  (3,'BMS','BMS-C001','BMS-300K'),
  (3,'GPS','GPS-C001','GNSS-AT6558');

-- 演示账号密码：admin/admin123、custA/customer123
-- 生产环境请立即用 tools/reset_password.php 修改！
INSERT INTO users (username, password_hash, display_name, role, customer_id) VALUES
  ('admin',  '$2a$12$e0AhEVqEjmqc0B.PEfvWiuzDJ5QnNATHMwzuCrVR4L/2TjSLRMa56', '系统管理员', 'admin', NULL),
  ('custA',  '$2a$12$.wC0xS.axR80s5t4eRXbmOnVrCjw16aQ3ELbS4V932rHBZ4XOP/K2', '张工',       'customer', 1);

-- 演示告警
INSERT INTO alarms (site_id, code, level, message, reported_at) VALUES
  (2, 'BMS-CELL-OV', 'warning', '电芯电压偏高告警（3.428V）', DATE_SUB(NOW(), INTERVAL 2 HOUR));

-- ============================================================
-- BMS / 电芯 / PCS(逆变器) 实时详细数据（v2）
-- ============================================================
CREATE TABLE IF NOT EXISTS bms_realtime (
  site_id INT UNSIGNED PRIMARY KEY,
  reported_at DATETIME NOT NULL,
  pack_voltage_v DECIMAL(8,2) DEFAULT NULL COMMENT '电池组总电压 V',
  pack_current_a DECIMAL(8,2) DEFAULT NULL COMMENT '电池组电流 A（正=充电）',
  soc DECIMAL(5,2) DEFAULT NULL,
  soh DECIMAL(5,2) DEFAULT NULL,
  cycle_count INT DEFAULT NULL,
  env_temp_c DECIMAL(5,1) DEFAULT NULL,
  max_cell_voltage_v DECIMAL(6,3) DEFAULT NULL,
  max_cell_voltage_idx SMALLINT DEFAULT NULL,
  min_cell_voltage_v DECIMAL(6,3) DEFAULT NULL,
  min_cell_voltage_idx SMALLINT DEFAULT NULL,
  max_cell_temp_c DECIMAL(5,1) DEFAULT NULL,
  max_cell_temp_idx SMALLINT DEFAULT NULL,
  min_cell_temp_c DECIMAL(5,1) DEFAULT NULL,
  min_cell_temp_idx SMALLINT DEFAULT NULL,
  charge_limit_a DECIMAL(8,1) DEFAULT NULL,
  discharge_limit_a DECIMAL(8,1) DEFAULT NULL,
  insulation_kohm DECIMAL(8,1) DEFAULT NULL,
  cluster_count SMALLINT DEFAULT NULL,
  cell_count SMALLINT DEFAULT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'unknown',
  CONSTRAINT fk_bmsrt_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='BMS 实时详细数据';

CREATE TABLE IF NOT EXISTS bms_cells (
  site_id INT UNSIGNED NOT NULL,
  cluster_id SMALLINT NOT NULL DEFAULT 1,
  cell_id SMALLINT NOT NULL,
  voltage_v DECIMAL(6,3) DEFAULT NULL,
  temp_c DECIMAL(5,1) DEFAULT NULL,
  PRIMARY KEY (site_id, cluster_id, cell_id),
  CONSTRAINT fk_bmscells_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='电芯级实时数据';

CREATE TABLE IF NOT EXISTS pcs_realtime (
  site_id INT UNSIGNED PRIMARY KEY,
  reported_at DATETIME NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'unknown',
  ac_voltage_a DECIMAL(7,1) DEFAULT NULL,
  ac_voltage_b DECIMAL(7,1) DEFAULT NULL,
  ac_voltage_c DECIMAL(7,1) DEFAULT NULL,
  ac_current_a DECIMAL(7,1) DEFAULT NULL,
  ac_current_b DECIMAL(7,1) DEFAULT NULL,
  ac_current_c DECIMAL(7,1) DEFAULT NULL,
  grid_freq_hz DECIMAL(5,2) DEFAULT NULL,
  active_power_kw DECIMAL(10,2) DEFAULT NULL,
  reactive_power_kvar DECIMAL(10,2) DEFAULT NULL,
  power_factor DECIMAL(4,3) DEFAULT NULL,
  dc_voltage_v DECIMAL(8,1) DEFAULT NULL,
  dc_current_a DECIMAL(8,1) DEFAULT NULL,
  igbt_temp_c DECIMAL(5,1) DEFAULT NULL,
  env_temp_c DECIMAL(5,1) DEFAULT NULL,
  alarm_code VARCHAR(30) NOT NULL DEFAULT '',
  CONSTRAINT fk_pcsrt_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='PCS 逆变器实时数据';

-- ============================================================
-- 收益统计（v3）：地域分时电价（v4）+ 按天/月统计
-- ============================================================
CREATE TABLE IF NOT EXISTS regions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  remark VARCHAR(200) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB COMMENT='地域（分时电价区域）';

INSERT INTO regions (id, name, remark) VALUES (1, '默认电价区域', '示例：典型工商业两充两放价目');

CREATE TABLE IF NOT EXISTS tariff_periods (
  region_id INT UNSIGNED NOT NULL,
  period ENUM('sharp','peak','flat','valley') NOT NULL COMMENT '尖/峰/平/谷',
  start_time TIME NOT NULL COMMENT '开始时刻（含）',
  end_time TIME NOT NULL COMMENT '结束时刻（不含，00:00:00 表示次日零点）',
  price DECIMAL(6,4) NOT NULL DEFAULT 0 COMMENT '电价 元/kWh',
  PRIMARY KEY (region_id, start_time, period),
  CONSTRAINT fk_tariff_region FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='地域分时电价配置';

INSERT IGNORE INTO tariff_periods (region_id, period, start_time, end_time, price) VALUES
  (1,'valley','00:00:00','08:00:00',0.3000),
  (1,'peak',  '08:00:00','12:00:00',1.0000),
  (1,'flat',  '12:00:00','17:00:00',0.6000),
  (1,'peak',  '17:00:00','19:00:00',1.0000),
  (1,'sharp', '19:00:00','21:00:00',1.2000),
  (1,'flat',  '21:00:00','00:00:00',0.6000);

CREATE TABLE IF NOT EXISTS energy_stats_daily (
  site_id INT UNSIGNED NOT NULL,
  stat_date DATE NOT NULL,
  pv_gen_kwh DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '光伏发电量 kWh',
  pv_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '光伏收益 元（自发自用抵扣电费）',
  charge_kwh DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '电池充电量 kWh',
  discharge_kwh DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '电池放电量 kWh',
  charge_cost DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '充电电费成本 元',
  discharge_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '放电抵扣电费 元',
  arbitrage_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '峰谷套利净收益 元',
  total_revenue DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '当日总收益 元',
  updated_at DATETIME NULL,
  PRIMARY KEY (site_id, stat_date),
  CONSTRAINT fk_esd_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='按天收益统计';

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

-- 站点关联电价地域
ALTER TABLE sites ADD COLUMN region_id INT UNSIGNED NULL;
ALTER TABLE sites ADD CONSTRAINT fk_sites_region FOREIGN KEY (region_id) REFERENCES regions(id);
UPDATE sites SET region_id = 1;

-- ============================================================
-- v5 新增：GPS 定位轨迹 + 远程指令
-- ============================================================
CREATE TABLE IF NOT EXISTS gps_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id INT UNSIGNED NOT NULL,
  reported_at DATETIME NOT NULL,
  lat DECIMAL(10,7) NOT NULL,
  lng DECIMAL(10,7) NOT NULL,
  speed_kmh DECIMAL(6,1) NULL,
  satellites TINYINT NULL,
  KEY idx_gps_site_time (site_id, reported_at),
  CONSTRAINT fk_gps_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='GPS 定位轨迹';

CREATE TABLE IF NOT EXISTS site_commands (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id INT UNSIGNED NOT NULL,
  cmd ENUM('pcs_stop','pcs_start','bms_poweroff') NOT NULL COMMENT '指令类型',
  reason VARCHAR(200) NOT NULL DEFAULT '' COMMENT '下发原因（审计）',
  status ENUM('pending','sent','acked','failed','timeout') NOT NULL DEFAULT 'pending',
  issued_by INT UNSIGNED NULL COMMENT '下发用户 id',
  issued_name VARCHAR(100) NOT NULL DEFAULT '' COMMENT '下发人快照',
  issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  ack_at DATETIME NULL,
  ack_result VARCHAR(200) NOT NULL DEFAULT '' COMMENT '设备回执内容',
  ack_code VARCHAR(40) NOT NULL DEFAULT '' COMMENT '设备回执码',
  CONSTRAINT fk_cmd_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE,
  KEY idx_cmd_site_time (site_id, issued_at),
  KEY idx_cmd_status (status)
) ENGINE=InnoDB COMMENT='远程指令下发记录';
