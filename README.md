# 储能远程监控平台 · 新站（ess2）

基于 **PHP + MariaDB + MQTT** 的工商业储能远程监控网站 —— 本站是原站（`/ess`）的
**完全独立副本**，并新增 **GPS 定位数据**与 **远程关机指令** 两项功能。

> 与原站的关系：独立目录、独立数据库、独立 MQTT 主题前缀、独立 systemd 服务。
> 两者互不影响，可各自独立演进。

## 一、与原站的隔离对照

| 项目 | 原站 | 新站（本目录） |
|------|------|----------------|
| Web 入口 | `http://<host>/ess/` | `http://<host>/ess2/` |
| 代码目录 | `/var/www/ess` | `/var/www/ess2` |
| 数据库 | `ess_monitor`（账号 `ess_app`） | `ess_monitor2`（账号 `ess2_app`） |
| MQTT 主题前缀 | `ess/` | `ess2/` |
| MQTT 账号 | `essdev` | `ess2dev`（ACL 仅限 `ess2/#`） |
| 入库服务 | `ess-subscriber` | `ess2-subscriber` |
| 指令投递服务 | —（无） | `ess2-publisher` |
| 演示模拟器 | `ess-simulator` | `ess2-simulator` |
| 收益统计定时器 | `ess-stats.timer` | `ess2-stats.timer` |

## 二、新增功能

### 1. GPS 定位数据

**上报主题**：`ess2/{站点SN}/gps`

```json
{
  "sn": "ESS20260901001",
  "ts": "2026-10-10 20:45:41",
  "fix": 1,                  // 当前是否成功定位：1=已定位 0=未定位
  "lat": 31.2304132,         // 纬度（WGS-84；定位失败时可不传）
  "lng": 121.4737027,        // 经度
  "altitude_m": 12.3,        // 海拔（米，可选）
  "speed_kmh": 0.0,          // 速度（可选）
  "course_deg": 45.0,        // 航向（可选）
  "satellites": 10,          // 可见卫星数（可选）
  "hdop": 1.2                // 水平精度因子（可选，越小越准）
}
```

**入库逻辑**（`mqtt/subscriber.py` → `handle_gps`）：
- 更新 `sites` 表的定位字段；`fix=1` 时刷新 `gps_fixed_at`（最后一次成功定位时间）
- `fix=1` 且经纬度有效（非 0、未越界）时追加一条 `gps_history` 轨迹记录
- `fix=0` 时**只更新定位状态与最后收到的报文时间**，保留上一次有效坐标与定位时间

**定位时效判定**（界面与 API 统一口径）：

| 距最后定位报文 | 时效标记 |
|----------------|----------|
| < 5 分钟 | 正常（绿） |
| 5–30 分钟 | 偏旧（橙） |
| ≥ 30 分钟 或 从未上报 | 失效（红） |

**展示位置**：
- **站点详情页**：独立「GPS 定位」卡片，含经纬度、定位时效（每秒实时刷新）、最后成功定位时间、卫星数、HDOP、海拔，以及高德地图 / OpenStreetMap 跳转链接；未定位时显示红色警示
- **站点总览**：每张卡片显示「已定位 / 未定位」标签与坐标或最后定位时间
- **左侧站点树**：未定位站点显示 `⌖` 标记

**API**：`api/realtime.php` 返回 `gps` 对象，额外含 `valid`（综合判定是否有效）、`age_sec`（距最后报文秒数）、`fix_age_sec`（距最后成功定位秒数）。

### 2. 远程关机指令

**指令类型**：

| 指令 | 含义 | 设备侧效果 | 风险 |
|------|------|-----------|------|
| `pcs_stop` | PCS 停机 | 变流器停止充放电进入待机，BMS 保持在线继续上报 | 可逆，可远程重新开机 |
| `pcs_start` | PCS 开机 | 变流器启动并网恢复充放电 | 低 |
| `bms_poweroff` | BMS 下电 | 断开电池簇主继电器，**设备失联**，需现场人工上电 | **高危，不可远程恢复** |

**指令链路**（Web 不直接持有 MQTT 连接，采用数据库队列 + 常驻投递进程）：

```
浏览器点击按钮（二次确认 + 必填下发原因）
   │  POST site.php  (do_command=1, cmd, reason)
   ▼
PHP publish_command()  ── INSERT site_commands (status='pending')  ── 权限校验
   ▼
ess2-publisher  ── publish 到 ess2/{SN}/cmd  ── 置 status='sent', sent_at=NOW()
   ▼
设备执行并回执 ── publish 到 ess2/{SN}/cmdack
   ▼
ess2-subscriber ── 更新 status='acked'/'failed', ack_at, ack_code, ack_result
```

**下行指令载荷**（`ess2/{SN}/cmd`）：

```json
{ "command_id": 12, "sn": "ESS20260901001", "cmd": "pcs_stop", "ts": "2026-10-10 20:46:15" }
```
> `command_id` 必须原样带回，用于精确匹配指令记录。

**回执载荷**（`ess2/{SN}/cmdack`）：

```json
{
  "sn": "ESS20260901001",
  "command_id": 12,
  "cmd": "pcs_stop",
  "ok": true,
  "code": "OK",
  "msg": "PCS 已停机，BMS 保持在线",
  "ts": "2026-10-10 20:46:16"
}
```
> `ok` 可省略，服务端按 `code` 是否以 `OK` 开头判定成功。
> 若设备未回带 `command_id`，服务端回退匹配该站点最近一条未确认指令（兼容简单固件）。

**安全设计**：
- **权限**：管理员可对全部站点下发；客户仅可对**自有权属**站点下发（`can_command_site()` 双重校验，越权直接 403 且不入库）
- **审计**：必填下发原因；记录下发人（含姓名快照，防改名）、下发时间、投递时间、回执时间与内容
- **防误触**：前端二次确认，`bms_poweroff` 额外弹第二次高危确认
- **防重复**：同一站点存在未确认指令时拒绝新指令
- **超时兜底**：`sent` 超过 60 秒（`config/settings.json` 的 `command_timeout_sec`）无回执自动置为 `timeout`

**指令记录页**：`admin_commands.php`，支持按站点 / 指令类型 / 状态筛选与分页，含成功、等待、失败超时统计。

## 三、目录结构（新增部分标注 ★）

```
ess-monitor2/
├── config/settings.json       # ★ 独立库 ess_monitor2 / 主题前缀 ess2
├── sql/init.sql               # ★ 含 GPS 字段、site_commands、gps_history
├── site.php                   # ★ GPS 定位卡片 + 远程关机操作面板 + 指令历史
├── index.php                  # ★ 卡片增加定位标识与待确认指令提示
├── admin_commands.php         # ★ 指令记录（审计）
├── auth.php                   # ★ publish_command / can_command_site / cmd_name 等
├── api/realtime.php           # ★ 返回 gps 与 pending_cmd
├── inc/site_tree.php          # ★ 树节点显示未定位 ⌖ 与待确认指令 ⚙
├── inc/header.php             # ★ 导航增加「指令记录」
├── mqtt/subscriber.py         # ★ 订阅 gps / cmdack
├── mqtt/command_publisher.py  # ★ 指令投递守护进程（新增）
├── mqtt/simulator.py          # ★ 上报 GPS + 响应关机指令回执
└── mqtt/stats_worker.py       # 收益统计（沿用）
```

## 四、部署步骤

```bash
# 1. 建库与账号
mysql -u root -p < sql/init.sql
mysql -u root -p -e "GRANT ALL PRIVILEGES ON ess_monitor2.* TO 'ess2_app'@'localhost' IDENTIFIED BY 'Ess2App_2026'; FLUSH PRIVILEGES;"

# 2. 修改 config/settings.json（数据库账号、MQTT 账号、base_url）

# 3. Mosquitto 账号与 ACL
mosquitto_passwd -b /etc/mosquitto/passwd ess2dev Ess2Mqtt_2026
# 向 /etc/mosquitto/acl_broker 追加：
#   user ess2dev
#   topic readwrite ess2/#
systemctl restart mosquitto     # 改密码必须 restart，reload 不重读密码文件

# 4. Web 入口（Apache）
# /etc/httpd/conf.d/ess2.conf: Alias /ess2 /var/www/ess2，并屏蔽 config/tools/sql/mqtt/demo

# 5. Python 依赖
pip3 install -r mqtt/requirements.txt

# 6. systemd 服务
systemctl enable --now ess2-subscriber ess2-publisher ess2-simulator ess2-stats.timer
```

## 五、MQTT 主题一览（前缀 `ess2`）

| 主题 | 方向 | 说明 |
|------|------|------|
| `ess2/{SN}/telemetry` | 设备 → 服务端 | 主遥测（SOC、功率、电度等） |
| `ess2/{SN}/bms` | 设备 → 服务端 | BMS 详细数据 + 电芯级数据 |
| `ess2/{SN}/pcs` | 设备 → 服务端 | PCS 逆变器详细数据 |
| `ess2/{SN}/gps` | 设备 → 服务端 | **GPS 定位数据** |
| `ess2/{SN}/alarm` | 设备 → 服务端 | 告警上报 |
| `ess2/{SN}/cmd` | 服务端 → 设备 | **远程指令下发** |
| `ess2/{SN}/cmdack` | 设备 → 服务端 | **指令执行回执** |

> 站点 SN 必须先在「管理后台 → 站点管理」登记，未知 SN 的消息会被丢弃。

## 六、验证记录（2026-10-10 部署实测）

- **GPS**：站点 1、2 定位成功（`gps_fix=1`，10–12 颗卫星，轨迹持续写入）；站点 3 未定位（`gps_fix=0`），界面正确显示「未定位」与失效时效
- **指令闭环**：`pcs_stop` → 1 秒内回执 `OK`，PCS 状态变「停机」、功率归零、BMS 仍在线；`pcs_start` → 恢复「并网运行」83.9 kW；`bms_poweroff` → 回执后设备停止上报（失联），重启模拟器恢复
- **权限**：custA 对自有站点可下发并成功执行（`issued_name=张工`），对非自有站点 403 且不入库；指令记录页仅显示自有站点；管理后台 403
- **原站** `/ess` 及 `ess-*` 服务全部不受影响，数据持续入库
