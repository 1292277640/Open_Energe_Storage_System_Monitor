-- ============================================================
-- v4 增补：地域（电价区）管理
-- 管理员可配置各地域的峰谷时段与电价，站点关联到地域；
-- tariff_periods 由"按站点"改为"按地域"，收益统计经站点->地域取电价。
-- 用法: mysql -u root -p < sql/upgrade_v4.sql
-- 兼容 MariaDB 5.5+
-- ============================================================
USE ess_monitor;

-- 地域（分时电价区域）
CREATE TABLE IF NOT EXISTS regions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  remark VARCHAR(200) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB COMMENT='地域（分时电价区域）';

INSERT INTO regions (name, remark)
SELECT '默认电价区域', '迁移自原站点电价配置'
WHERE NOT EXISTS (SELECT 1 FROM regions);

-- 站点关联地域
ALTER TABLE sites ADD COLUMN region_id INT UNSIGNED NULL;
UPDATE sites SET region_id = (SELECT MIN(id) FROM regions);
ALTER TABLE sites ADD CONSTRAINT fk_sites_region FOREIGN KEY (region_id) REFERENCES regions(id);

-- 分时电价改为按地域（原站点级配置删除并重建，演示价目重新写入默认地域）
ALTER TABLE tariff_periods DROP FOREIGN KEY fk_tariff_site;
DROP TABLE tariff_periods;
CREATE TABLE tariff_periods (
  region_id INT UNSIGNED NOT NULL,
  period ENUM('sharp','peak','flat','valley') NOT NULL COMMENT '尖/峰/平/谷',
  start_time TIME NOT NULL COMMENT '开始时刻（含）',
  end_time TIME NOT NULL COMMENT '结束时刻（不含，00:00:00 表示次日零点）',
  price DECIMAL(6,4) NOT NULL DEFAULT 0 COMMENT '电价 元/kWh',
  PRIMARY KEY (region_id, start_time, period),
  CONSTRAINT fk_tariff_region FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='地域分时电价配置';

INSERT INTO tariff_periods (region_id, period, start_time, end_time, price) VALUES
  (1,'valley','00:00:00','08:00:00',0.3000),
  (1,'peak',  '08:00:00','12:00:00',1.0000),
  (1,'flat',  '12:00:00','17:00:00',0.6000),
  (1,'peak',  '17:00:00','19:00:00',1.0000),
  (1,'sharp', '19:00:00','21:00:00',1.2000),
  (1,'flat',  '21:00:00','00:00:00',0.6000);
