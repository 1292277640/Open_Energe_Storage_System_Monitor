<?php
require_once __DIR__ . '/../auth.php';
$current = basename($_SERVER['SCRIPT_NAME']);
$u = current_user();
$adminGroup = in_array($current, array('admin_sites.php', 'admin_users.php', 'admin_customers.php', 'admin_regions.php', 'admin_commands.php'), true);
$withTree = in_array($current, array('index.php', 'site.php', 'history.php', 'stats.php', 'alarms.php', 'admin_commands.php'), true);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>储能远程监控平台</title>
<link rel="stylesheet" href="inc/style.css">
<script src="inc/js/echarts.min.js"></script>
</head>
<body>
<header class="topbar">
  <div class="brand">⚡ 储能远程监控平台</div>
  <nav>
    <a class="<?php echo $current === 'index.php' ? 'active' : ''; ?>" href="index.php">站点总览</a>
    <a class="<?php echo in_array($current, array('site.php','history.php')) ? 'active' : ''; ?>" href="history.php">历史曲线</a>
    <a class="<?php echo $current === 'alarms.php' ? 'active' : ''; ?>" href="alarms.php">告警记录</a>
    <a class="<?php echo $current === 'stats.php' ? 'active' : ''; ?>" href="stats.php">收益统计</a>
    <a class="<?php echo $current === 'admin_commands.php' ? 'active' : ''; ?>" href="admin_commands.php">指令记录</a>
    <?php if ($u && $u['role'] === 'admin'): ?>
    <a class="<?php echo $adminGroup ? 'active' : ''; ?>" href="admin_sites.php">管理后台</a>
    <?php endif; ?>
  </nav>
  <div class="userbox">
    <?php
    $uName = $u ? ($u['display_name'] !== '' ? $u['display_name'] : $u['username']) : '';
    $uRole = ($u && $u['role'] === 'admin') ? '管理员' : '客户';
    $uInitial = '';
    if ($uName !== '' && preg_match('/^./u', $uName, $m)) { $uInitial = $m[0]; }
    ?>
    <div class="usermenu" id="userMenu">
      <button type="button" class="um-trigger<?php echo $current === 'profile.php' ? ' on' : ''; ?>"
              aria-haspopup="true" aria-expanded="false">
        <span class="um-avatar"><?php echo h($uInitial); ?></span>
        <span class="um-name"><?php echo h($uName); ?></span>
        <span class="um-caret"></span>
      </button>
      <div class="um-panel" role="menu">
        <div class="um-head">
          <div class="um-head-name"><?php echo h($uName); ?></div>
          <div class="um-head-sub"><?php echo h($uRole); ?><?php echo $u ? ' · ' . h($u['username']) : ''; ?></div>
        </div>
        <a class="um-item" href="profile.php" role="menuitem">
          <span class="um-ico">🔑</span><span>修改密码</span>
        </a>
        <a class="um-item um-item-danger" href="logout.php" role="menuitem">
          <span class="um-ico">⏻</span><span>退出登录</span>
        </a>
      </div>
    </div>
  </div>
</header>
<script>
(function () {
  var box = document.getElementById('userMenu');
  if (!box) { return; }
  var btn = box.querySelector('.um-trigger');
  var timer = null;

  function open() {
    if (timer) { clearTimeout(timer); timer = null; }
    box.className = 'usermenu open';
    btn.setAttribute('aria-expanded', 'true');
  }
  function close() {
    box.className = 'usermenu';
    btn.setAttribute('aria-expanded', 'false');
  }
  function delayClose() {
    if (timer) { clearTimeout(timer); }
    timer = setTimeout(close, 240);
  }

  box.addEventListener('mouseenter', open);
  box.addEventListener('mouseleave', delayClose);
  btn.addEventListener('click', function (e) {
    e.preventDefault();
    if (box.className.indexOf('open') >= 0) { close(); } else { open(); }
  });
  document.addEventListener('click', function (e) {
    if (!box.contains(e.target)) { close(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { close(); }
  });
})();
</script>
<?php if ($withTree): ?>
<div class="layout">
<?php require __DIR__ . '/site_tree.php'; ?>
<main class="container container-flat">
<?php else: ?>
<main class="container">
<?php endif; ?>
