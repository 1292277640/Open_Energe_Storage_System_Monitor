-- ============================================================
-- 升级脚本 v2：BMS / 电芯 / PCS(逆变器) 实时详细数据
-- 用法: mysql -u root -p < sql/upgrade_v2.sql
-- ============================================================
USE ess_monitor;

-- BMS 电池管理系统实时数据（每站点一行，UPSERT）
CREATE TABLE IF NOT EXISTS bms_realtime (
  site_id INT UNSIGNED PRIMARY KEY,
  reported_at DATETIME NOT NULL,
  pack_voltage_v DECIMAL(8,2) DEFAULT NULL COMMENT '电池组总电压 V',
  pack_current_a DECIMAL(8,2) DEFAULT NULL COMMENT '电池组电流 A（正=充电）',
  soc DECIMAL(5,2) DEFAULT NULL COMMENT 'SOC %',
  soh DECIMAL(5,2) DEFAULT NULL COMMENT 'SOH %',
  cycle_count INT DEFAULT NULL COMMENT '循环次数',
  env_temp_c DECIMAL(5,1) DEFAULT NULL COMMENT '环境温度 ℃',
  max_cell_voltage_v DECIMAL(6,3) DEFAULT NULL COMMENT '最高电芯电压 V',
  max_cell_voltage_idx SMALLINT DEFAULT NULL COMMENT '最高电芯编号',
  min_cell_voltage_v DECIMAL(6,3) DEFAULT NULL COMMENT '最低电芯电压 V',
  min_cell_voltage_idx SMALLINT DEFAULT NULL COMMENT '最低电芯编号',
  max_cell_temp_c DECIMAL(5,1) DEFAULT NULL COMMENT '最高电芯温度 ℃',
  max_cell_temp_idx SMALLINT DEFAULT NULL,
  min_cell_temp_c DECIMAL(5,1) DEFAULT NULL COMMENT '最低电芯温度 ℃',
  min_cell_temp_idx SMALLINT DEFAULT NULL,
  charge_limit_a DECIMAL(8,1) DEFAULT NULL COMMENT '最大允许充电电流 A',
  discharge_limit_a DECIMAL(8,1) DEFAULT NULL COMMENT '最大允许放电电流 A',
  insulation_kohm DECIMAL(8,1) DEFAULT NULL COMMENT '绝缘电阻 kΩ',
  cluster_count SMALLINT DEFAULT NULL COMMENT '电池簇数',
  cell_count SMALLINT DEFAULT NULL COMMENT '电芯总数',
  status VARCHAR(20) NOT NULL DEFAULT 'unknown' COMMENT '运行状态',
  CONSTRAINT fk_bmsrt_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='BMS 实时详细数据';

-- 电芯级数据（每电芯一行，每次上报全量刷新）
CREATE TABLE IF NOT EXISTS bms_cells (
  site_id INT UNSIGNED NOT NULL,
  cluster_id SMALLINT NOT NULL DEFAULT 1 COMMENT '电池簇编号',
  cell_id SMALLINT NOT NULL COMMENT '电芯编号',
  voltage_v DECIMAL(6,3) DEFAULT NULL COMMENT '电芯电压 V',
  temp_c DECIMAL(5,1) DEFAULT NULL COMMENT '电芯温度 ℃',
  PRIMARY KEY (site_id, cluster_id, cell_id),
  CONSTRAINT fk_bmscells_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='电芯级实时数据';

-- PCS 逆变器/变流器实时数据（每站点一行，UPSERT）
CREATE TABLE IF NOT EXISTS pcs_realtime (
  site_id INT UNSIGNED PRIMARY KEY,
  reported_at DATETIME NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'unknown' COMMENT '运行状态',
  ac_voltage_a DECIMAL(7,1) DEFAULT NULL COMMENT 'A相电压 V',
  ac_voltage_b DECIMAL(7,1) DEFAULT NULL COMMENT 'B相电压 V',
  ac_voltage_c DECIMAL(7,1) DEFAULT NULL COMMENT 'C相电压 V',
  ac_current_a DECIMAL(7,1) DEFAULT NULL COMMENT 'A相电流 A',
  ac_current_b DECIMAL(7,1) DEFAULT NULL COMMENT 'B相电流 A',
  ac_current_c DECIMAL(7,1) DEFAULT NULL COMMENT 'C相电流 A',
  grid_freq_hz DECIMAL(5,2) DEFAULT NULL COMMENT '电网频率 Hz',
  active_power_kw DECIMAL(10,2) DEFAULT NULL COMMENT '有功功率 kW',
  reactive_power_kvar DECIMAL(10,2) DEFAULT NULL COMMENT '无功功率 kvar',
  power_factor DECIMAL(4,3) DEFAULT NULL COMMENT '功率因数',
  dc_voltage_v DECIMAL(8,1) DEFAULT NULL COMMENT '直流母线电压 V',
  dc_current_a DECIMAL(8,1) DEFAULT NULL COMMENT '直流电流 A',
  igbt_temp_c DECIMAL(5,1) DEFAULT NULL COMMENT 'IGBT 温度 ℃',
  env_temp_c DECIMAL(5,1) DEFAULT NULL COMMENT '机柜环境温度 ℃',
  alarm_code VARCHAR(30) NOT NULL DEFAULT '' COMMENT '告警码（空=正常）',
  CONSTRAINT fk_pcsrt_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='PCS 逆变器实时数据';
