<?php
/**
 * CLI 工具：重置/设置用户密码
 * 用法: php tools/reset_password.php <用户名> <新密码>
 */
require_once __DIR__ . '/../db.php';

if (PHP_SAPI !== 'cli') { exit("仅限命令行使用\n"); }
if ($argc < 3) {
    fwrite(STDERR, "用法: php reset_password.php <用户名> <新密码>\n");
    exit(1);
}
$st = db()->prepare('UPDATE users SET password_hash = ? WHERE username = ?');
$st->execute(array(password_hash($argv[2], PASSWORD_DEFAULT), $argv[1]));
echo $st->rowCount() > 0 ? "密码已更新: {$argv[1]}\n" : "用户不存在: {$argv[1]}\n";
