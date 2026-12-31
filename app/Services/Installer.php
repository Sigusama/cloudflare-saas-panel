<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Config, Database, AppException, Validator};

final class Installer
{
    /** Verify a mounted installation before any schema or application writes. */
    public static function verifyInstallation(Database $db,string $key,bool $allowPartial=false):bool
    {
        $crypto=new \Panel\Core\Crypto($key);
        $mismatch=new AppException('安装数据与原配置不匹配，请恢复配套的配置文件、密钥和数据库',409,'installation_mismatch');
        try{
            $owner=$db->value("SELECT value FROM settings WHERE name='installation_key_id'");
            $installed=$db->value("SELECT value FROM settings WHERE name='installed_at'");
            $users=(int)$db->value('SELECT COUNT(*) FROM users');
            $sample=$db->value("SELECT token_encrypted FROM accounts WHERE token_encrypted<>'' LIMIT 1");
        }catch(\PDOException){throw $mismatch;}
        if($owner!==false&&!hash_equals($owner,hash('sha256',$key))){throw $mismatch;}
        if($sample){$crypto->decrypt($sample);}
        if($installed&&$users>0){return true;}
        if($allowPartial&&$owner&&!$installed&&!$users&&!$sample){return false;}
        throw $mismatch;
    }

    public function drivers(): array
    {
        $available = class_exists(\PDO::class) ? \PDO::getAvailableDrivers() : [];
        return ['mysql'=>in_array('mysql', $available, true), 'sqlite'=>in_array('sqlite', $available, true)];
    }

    public function defaultDriver(): string
    {
        $preferred = getenv('DB_DRIVER');
        if (in_array($preferred, ['mysql', 'sqlite'], true)) { return $preferred; }
        $drivers = $this->drivers();
        return !$drivers['mysql'] && $drivers['sqlite'] ? 'sqlite' : 'mysql';
    }

    public function checks(?string $driver = null): array
    {
        $checks = ['PHP 8.3+' => version_compare(PHP_VERSION, '8.3.0', '>=')];
        foreach (['pdo', 'curl', 'openssl', 'mbstring', 'intl'] as $extension) {
            $checks[$extension] = extension_loaded($extension);
        }
        if ($driver !== null) { $checks['pdo_'.$driver] = $this->drivers()[$driver] ?? false; }
        $probe=Config::storage('.write-check-'.bin2hex(random_bytes(6)));
        $checks['storage 可写'] = is_dir(Config::storage()) && @file_put_contents($probe,'check',LOCK_EX)!==false;
        if (is_file($probe)) { @unlink($probe); }
        return $checks;
    }

    public function token(): string
    {
        if (Config::installed()) { throw new AppException('站点已安装，不能重新生成安装口令', 409); }
        if (!is_dir(Config::storage())) { mkdir(Config::storage(), 0700, true); }
        $token = bin2hex(random_bytes(24));
        Config::atomicWrite(Config::storage('install-token'), hash('sha256', $token));
        return $token;
    }

    public function install(array $input): void
    {
        if (Config::installed()) { throw new AppException('站点已经安装', 409, 'already_installed'); }
        $file = Config::storage('install-token');
        if (!is_file($file) || !hash_equals(trim(file_get_contents($file)), hash('sha256', (string)($input['install_token'] ?? '')))) {
            throw new AppException('安装口令不正确，请在终端生成口令', 403);
        }
        $driver = $input['db_driver'] ?? $this->defaultDriver();
        if (!in_array($driver, ['mysql', 'sqlite'], true)) { throw new AppException('数据库类型无效'); }
        if (in_array(false, $this->checks($driver), true)) { throw new AppException('环境检查未通过'); }
        $installationLock=fopen(Config::storage('installing.lock'),'c');
        if ($installationLock===false||!flock($installationLock,LOCK_EX|LOCK_NB)) { throw new AppException('另一个安装请求正在执行',409); }
        try {
        if (Config::installed()) { throw new AppException('站点已经安装',409); }
        $username = Validator::label($input['username'] ?? '');
        $password = (string)($input['password'] ?? '');
        if (strlen($password) < 12 || strlen($password) > 72) { throw new AppException('管理员密码长度为 12 至 72 字节'); }
        $url = rtrim((string)($input['app_url'] ?? ''), '/');
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) { throw new AppException('站点地址必须是完整 HTTP 或 HTTPS 地址'); }
        $database = $driver === 'sqlite' ? ['driver'=>'sqlite'] : [
            'host' => trim((string)($input['db_host'] ?? '')),
            'port' => (int)($input['db_port'] ?? 3306),
            'name' => trim((string)($input['db_name'] ?? '')),
            'user' => (string)($input['db_user'] ?? ''),
            'password' => (string)($input['db_password'] ?? ''),
        ];
        $hasConfig = is_file(Config::storage('config.php'));
        $recoverError=new AppException('安装数据与原配置不匹配，请恢复配套的配置文件、密钥和数据库',409,'installation_mismatch');
        if(!$hasConfig&&is_file(Config::storage('installed.lock'))){throw $recoverError;}
        if($hasConfig){
            // A missing lock does not grant permission to create a new database or rotate the key.
            $saved=Config::read();
            if(($saved['db']['driver']??'mysql')!==$driver){throw new AppException('恢复安装时请选择原数据库类型',409);}
            if(!isset($saved['key'],$saved['db'],$saved['app_url'])||!is_string($saved['key'])
                ||!is_array($saved['db'])||array_replace($saved['db'],$database)!==$saved['db']
                ||count($saved['db'])!==count($database)){throw $recoverError;}
            $database=$saved['db'];
        }
        // An existing SQLite configuration already owns a database and encryption key.
        try { $db = new Database($database, !$hasConfig); }
        catch (\PDOException) { throw new AppException($driver === 'sqlite' ? '无法打开 SQLite 数据库，请检查数据目录权限' : '数据库连接失败，请检查地址、库名、用户名与密码'); }
        if (!$db->acquireLock('cf_panel_install')) { throw new AppException('另一个安装请求正在执行', 409); }
        try {
            if (Config::installed()) { throw new AppException('站点已经安装', 409); }
            if($hasConfig){
                // Inspect the original installation before applying any migration.
                if(self::verifyInstallation($db,$saved['key'],true)){
                    $db->migrate();
                    Config::atomicWrite(Config::storage('installed.lock'),gmdate('c'));
                    @unlink($file);
                    return;
                }
                // Only resume our own interrupted first install, before admin creation.
                $db->requireCurrentSchema();
            }else{
                $db->migrate();
                if ((int)$db->value('SELECT COUNT(*) FROM users')>0||$db->value("SELECT value FROM settings WHERE name='installed_at'")
                    ||$db->value('SELECT COUNT(*) FROM accounts')){
                    throw new AppException('数据库中已有管理员，请恢复原配置文件，不能覆盖安装', 409);
                }
                $config = ['db' => $database, 'key' => base64_encode(random_bytes(32)), 'app_url' => $url];
                $db->run("INSERT INTO settings(name,value) VALUES('installation_key_id',?) ON DUPLICATE KEY UPDATE value=VALUES(value)",[hash('sha256',$config['key'])]);
                Config::atomicWrite(Config::storage('config.php'), "<?php\nreturn " . var_export($config, true) . ";\n");
            }
            $db->transaction(function () use ($db, $username, $password): void {
                $db->run('INSERT INTO users(username,password_hash) VALUES(?,?)', [$username, password_hash($password, PASSWORD_DEFAULT)]);
                $db->run("INSERT INTO settings(name,value) VALUES('installed_at',?)", [gmdate('c')]);
            });
            Config::atomicWrite(Config::storage('installed.lock'), gmdate('c'));
            @unlink($file);
        } finally { $db->releaseLock('cf_panel_install'); }
        } finally { flock($installationLock,LOCK_UN);fclose($installationLock); }
    }
}
