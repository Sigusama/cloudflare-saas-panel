<!-- SPDX-License-Identifier: AGPL-3.0-only -->
<?php $sqlite = $defaults['db_driver'] === 'sqlite'; ?>
<!doctype html>
<html lang="<?= e(\Panel\Core\I18n::current()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="<?= e($_SESSION['csrf']) ?>">
    <title><?= e(tr('安装 · Cloudflare SaaS自动接入面板')) ?></title>
    <link rel="stylesheet" href="/assets/app.css?v=<?= e(\Panel\Core\Version::current()) ?>">
    <script src="/assets/i18n.js?v=<?= e(\Panel\Core\Version::current()) ?>" defer></script>
    <script src="/assets/app.js?v=<?= e(\Panel\Core\Version::current()) ?>" defer></script>
</head>
<body class="setup-page">
    <div class="setup-locale"><?php require __DIR__.'/locale.php'; ?></div>
    <main class="setup-shell">
        <div class="eyebrow">CLOUDFLARE SAAS PANEL</div>
        <h1><?= e(tr('安装自动接入面板')) ?></h1>
        <p class="muted"><?= e(tr('完成环境检查与管理员配置，开始管理域名接入。')) ?></p>
        <section class="card">
            <h2><?= e(tr('运行环境')) ?></h2>
            <div class="checks">
                <?php foreach ($checks as $name=>$ok): ?>
                    <span class="check <?= $ok?'ok':'bad' ?>"><?= $ok?'✓':'×' ?> <?= e(tr($name)) ?></span>
                <?php endforeach ?>
            </div>
        </section>
        <form class="card" data-auth="/install">
            <h2><?= e(tr('初始化配置')) ?></h2>
            <label><?= e(tr('一次性安装口令')) ?><input name="install_token" required autocomplete="off" placeholder="<?= e(tr('从安装终端或容器启动日志获取')) ?>"></label>
            <label><?= e(tr('站点地址')) ?><input name="app_url" type="url" required placeholder="https://panel.example.com" value="<?= e((($_SERVER['HTTPS']??'')==='on'?'https://':'http://').($_SERVER['HTTP_HOST']??'localhost:8080')) ?>"></label>
            <label><?= e(tr('数据库类型')) ?>
                <select name="db_driver" required>
                    <?php foreach (['mysql'=>'MySQL', 'sqlite'=>'SQLite'] as $driver=>$label): ?>
                        <option value="<?= e($driver) ?>" <?= $defaults['db_driver']===$driver?'selected':'' ?> <?= $drivers[$driver]?'':'disabled' ?>><?= e($label.($drivers[$driver]?'':' · '.tr('缺少 PDO 驱动'))) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <fieldset data-mysql-fields <?= $sqlite?'hidden disabled':'' ?>>
                <div class="form-grid">
                    <label><?= e(tr('数据库地址')) ?><input name="db_host" required value="<?= e($defaults['db_host']) ?>"></label>
                    <label><?= e(tr('端口')) ?><input name="db_port" type="number" required value="<?= e($defaults['db_port']) ?>"></label>
                    <label><?= e(tr('数据库名称')) ?><input name="db_name" required value="<?= e($defaults['db_name']) ?>"></label>
                    <label><?= e(tr('数据库用户')) ?><input name="db_user" required value="<?= e($defaults['db_user']) ?>"></label>
                </div>
                <label><?= e(tr('数据库密码')) ?><input name="db_password" type="password" autocomplete="new-password" placeholder="<?= e(tr('Docker 使用 .env 中的 MYSQL_PASSWORD')) ?>"></label>
                <p class="hint"><?= e(tr('请使用本项目专用的空数据库。')) ?></p>
            </fieldset>
            <p class="hint" data-sqlite-hint <?= $sqlite?'':'hidden' ?>><?= e(tr('数据库文件会自动保存在面板数据目录，无需填写连接信息。')) ?></p>
            <hr>
            <div class="form-grid">
                <label><?= e(tr('管理员用户名')) ?><input name="username" required autocomplete="username"></label>
                <label><?= e(tr('管理员密码')) ?><input name="password" type="password" minlength="12" maxlength="72" required autocomplete="new-password" placeholder="<?= e(tr('12 至 72 字节')) ?>"></label>
            </div>
            <p class="hint"><?= e(tr('安装会初始化数据库并锁定安装入口。')) ?></p>
            <button class="primary" type="submit"><?= e(tr('完成安装')) ?></button>
        </form>
        <div class="toast" id="toast" role="status" hidden></div>
    </main>
</body>
</html>
