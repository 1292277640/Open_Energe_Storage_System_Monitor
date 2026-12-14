-- ============================================================
-- v5 增补：GPS 定位数据 + 远程关机指令
-- 1) sites 增加经纬度与定位状态（当前是否成功定位 / 最后一次定位时间）
-- 2) 新建 site_commands 指令表，记录 PCS 停机 / BMS 下电指令的下发与执行回执
-- 3) 新建 gps_history 定位轨迹表（供后续轨迹回放，可选使用）
-- 用法: mysql -u root -p < sql/upgrade_v5.sql
-- 兼容 MariaDB 5.5+（无 DATETIME DEFAULT CURRENT_TIMESTAMP）
-- ============================================================
USE ess_monitor;

-- ---------- 1. 站点定位信息 ----------
ALTER TABLE sites
  ADD COLUMN last_lat        DECIMAL(10,7) NULL COMMENT '最后定位纬度',
  ADD COLUMN last_lng        DECIMAL(10,7) NULL COMMENT '最后定位经度',
  ADD COLUMN last_altitude_m DECIMAL(7,1)  NULL COMMENT '海拔 米',
  ADD COLUMN last_speed_kmh  DECIMAL(6,1)  NULL COMMENT '速度 km/h',
  ADD COLUMN last_course_deg DECIMAL(5,1)  NULL COMMENT '航向 度',
  ADD COLUMN gps_fix         TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '当前是否成功定位 1/0',
  ADD COLUMN gps_satellites  TINYINT       NULL COMMENT '可见卫星数',
  ADD COLUMN gps_hdop        DECIMAL(4,1)  NULL COMMENT '水平精度因子',
  ADD COLUMN gps_fixed_at    DATETIME      NULL COMMENT '最后一次成功定位时间',
  ADD COLUMN gps_reported_at DATETIME      NULL COMMENT '最后一次收到定位报文时间';

-- 索引：便于按定位状态筛选（如筛出未定位的站点）
ALTER TABLE sites ADD INDEX idx_sites_gps_fix (gps_fix);

-- ---------- 2. 远程指令表 ----------
CREATE TABLE IF NOT EXISTS site_commands (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id     INT UNSIGNED NOT NULL,
  cmd         ENUM('pcs_stop','pcs_start','bms_poweroff') NOT NULL COMMENT '指令类型',
  reason      VARCHAR(200) NOT NULL DEFAULT '' COMMENT '下发原因（审计要求）',
  status      ENUM('pending','sent','acked','failed','timeout') NOT NULL DEFAULT 'pending',
  issued_by   INT UNSIGNED NULL COMMENT '下发用户 id',
  issued_name VARCHAR(100) NOT NULL DEFAULT '' COMMENT '下发人（快照，防用户改名）',
  issued_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME NULL,
  ack_at      DATETIME NULL,
  ack_result  VARCHAR(200) NOT NULL DEFAULT '' COMMENT '设备回执内容',
  ack_code    VARCHAR(40)  NOT NULL DEFAULT '' COMMENT '设备回执码 OK/ERR-xx',
  CONSTRAINT fk_cmd_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='远程指令下发记录';

ALTER TABLE site_commands ADD INDEX idx_cmd_site_time (site_id, issued_at);
ALTER TABLE site_commands ADD INDEX idx_cmd_status (status);

-- ---------- 3. 定位轨迹表 ----------
CREATE TABLE IF NOT EXISTS gps_history (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id     INT UNSIGNED NOT NULL,
  reported_at DATETIME NOT NULL,
  lat         DECIMAL(10,7) NOT NULL,
  lng         DECIMAL(10,7) NOT NULL,
  speed_kmh   DECIMAL(6,1) NULL,
  satellites  TINYINT NULL,
  KEY idx_gps_site_time (site_id, reported_at),
  CONSTRAINT fk_gps_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='GPS 定位轨迹（用于轨迹回放）';

-- ---------- 4. 演示数据：给三个站点填入经纬度 ----------
-- 站点1 上海浦东 / 站点2 苏州工业园区 / 站点3 广州黄埔
UPDATE sites SET last_lat = 31.2304160, last_lng = 121.4737010, last_altitude_m = 12.0,
       last_speed_kmh = 0.0, last_course_deg = 45.0, gps_fix = 1, gps_satellites = 11,
       gps_hdop = 0.8, gps_fixed_at = NOW(), gps_reported_at = NOW()
 WHERE id = 1 AND gps_fixed_at IS NULL;
UPDATE sites SET last_lat = 31.2988860, last_lng = 120.5853160, last_altitude_m = 8.0,
       last_speed_kmh = 0.0, last_course_deg = 0.0, gps_fix = 1, gps_satellites = 9,
       gps_hdop = 0.9, gps_fixed_at = NOW(), gps_reported_at = NOW()
 WHERE id = 2 AND gps_fixed_at IS NULL;
UPDATE sites SET last_lat = 23.1066000, last_lng = 113.4610000, last_altitude_m = 22.0,
       last_speed_kmh = 0.0, last_course_deg = 180.0, gps_fix = 0, gps_satellites = 3,
       gps_hdop = 4.5, gps_fixed_at = DATE_SUB(NOW(), INTERVAL 3 HOUR), gps_reported_at = NOW()
 WHERE id = 3 AND gps_fixed_at IS NULL;
