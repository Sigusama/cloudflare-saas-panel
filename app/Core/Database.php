<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Core;

final class Database
{
    public readonly \PDO $pdo;
    public readonly string $driver;
    private bool $sqliteTransaction = false;
    private array $locks = [];

    public function __construct(array $config, bool $create = false)
    {
        $this->driver = $config['driver'] ?? 'mysql';
        if ($this->driver === 'sqlite') {
            $path = Config::storage('panel.sqlite3');
            if (!$create && !is_file($path)) {
                throw new AppException('SQLite 数据库文件缺失，请恢复面板数据目录', 503, 'database_missing');
            }
            $sqlite = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::class : \PDO::class;
            $flags = $sqlite === \Pdo\Sqlite::class
                ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS, \Pdo\Sqlite::OPEN_READWRITE, \Pdo\Sqlite::OPEN_CREATE]
                : [\PDO::SQLITE_ATTR_OPEN_FLAGS, \PDO::SQLITE_OPEN_READWRITE, \PDO::SQLITE_OPEN_CREATE];
            [$openFlags, $readWrite, $createFile] = $flags;
            $this->pdo = new $sqlite('sqlite:'.$path, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_TIMEOUT => 5,
                $openFlags => $readWrite | ($create ? $createFile : 0),
            ]);
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            if ($create) {
                @chmod($path, 0600);
                if (version_compare((string)$this->pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.38.0', '<')) {
                    throw new AppException('需要 SQLite 3.38 或更高版本');
                }
            }
            return;
        }
        if ($this->driver !== 'mysql') {
            throw new AppException('数据库类型无效');
        }
        foreach (['host', 'name'] as $field) {
            if (!preg_match('/^[a-zA-Z0-9_.:-]+$/', (string)($config[$field] ?? ''))) {
                throw new AppException('数据库地址或名称格式不正确');
            }
        }
        $port = (int)($config['port'] ?? 3306);
        if ($port < 1 || $port > 65535) {
            throw new AppException('数据库端口不正确');
        }
        $this->pdo = new \PDO("mysql:host={$config['host']};port={$port};dbname={$config['name']};charset=utf8mb4", $config['user'], $config['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_TIMEOUT => 5,
        ]);
        $this->pdo->exec("SET time_zone = '+00:00'");
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        if ($this->driver === 'sqlite') {
            $query = $this->pdo->prepare(SqliteDialect::query($sql));
            foreach (array_values($params) as $i => $value) {
                $type = match (true) {
                    $value === null => \PDO::PARAM_NULL,
                    is_int($value) => \PDO::PARAM_INT,
                    is_bool($value) => \PDO::PARAM_BOOL,
                    default => \PDO::PARAM_STR,
                };
                $query->bindValue($i + 1, $value, $type);
            }
            $query->execute();
            return $query;
        }
        $query = $this->pdo->prepare($sql);
        $query->execute($params);
        return $query;
    }

    public function all(string $sql, array $params = []): array { return $this->run($sql, $params)->fetchAll(); }
    public function one(string $sql, array $params = []): ?array { return $this->run($sql, $params)->fetch() ?: null; }
    public function value(string $sql, array $params = []): mixed { return $this->run($sql, $params)->fetchColumn(); }

    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);
        return (int)$this->pdo->lastInsertId();
    }

    public function transaction(callable $operation): mixed
    {
        $sqlite = $this->driver === 'sqlite';
        $nested = $this->sqliteTransaction || $this->pdo->inTransaction();
        $savepoint = 'panel_'.bin2hex(random_bytes(6));
        if ($nested) {
            $this->pdo->exec('SAVEPOINT '.$savepoint);
        } elseif ($sqlite) {
            $this->pdo->exec('BEGIN IMMEDIATE');
            $this->sqliteTransaction = true;
        } else {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($nested) {
                $this->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
            } elseif ($sqlite) {
                $this->pdo->exec('COMMIT');
            } else {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($this->sqliteTransaction || $this->pdo->inTransaction()) {
                if ($nested) {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
                } elseif ($sqlite) {
                    $this->pdo->exec('ROLLBACK');
                } else {
                    $this->pdo->rollBack();
                }
            }
            throw $e;
        } finally {
            if (!$nested) { $this->sqliteTransaction = false; }
        }
    }

    /** Only replay short, local transactions. Never repeat an HTTP request here. */
    public function writeWithRetry(callable $operation):mixed
    {
        if($this->sqliteTransaction||$this->pdo->inTransaction()){return $this->transaction($operation);}
        for($retry=0;;$retry++){
            try{return $this->transaction($operation);}
            catch(\PDOException $e){
                if($retry>=2||!$this->lockConflict($e)){throw $e;}
                usleep(50000<<$retry);
            }
        }
    }

    public function lockConflict(\Throwable $e):bool
    {
        return $this->isBusy($e)||($this->driver==='mysql'&&$e instanceof \PDOException
            &&in_array((int)($e->errorInfo[1]??0),[1205,1213],true));
    }

    // MySQL advisory locks are server-wide. Scope them to the actual schema,
    // including its case rules, and keep the lock name within 64 characters.
    private const MYSQL_LOCK="SHA2(CONCAT(IF(@@lower_case_table_names=0,DATABASE(),LOWER(DATABASE())),':',?),256)";

    public function acquireLock(string $name, int $wait = 0): bool
    {
        if ($this->driver === 'mysql') {
            return (bool)$this->value('SELECT GET_LOCK('.self::MYSQL_LOCK.',?)', [$name, $wait]);
        }
        if (isset($this->locks[$name])) {
            $this->locks[$name]['count']++;
            return true;
        }
        $handle = @fopen(Config::storage('lock-'.hash('sha256', $name)), 'c');
        if ($handle === false) {
            throw new AppException('无法写入私有配置目录', 500);
        }
        $deadline = microtime(true) + $wait;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->locks[$name] = ['handle'=>$handle, 'count'=>1];
                return true;
            }
            if (microtime(true) >= $deadline) { break; }
            usleep(50000);
        } while (true);
        fclose($handle);
        return false;
    }

    public function releaseLock(string $name): void
    {
        if ($this->driver === 'mysql') {
            $this->value('SELECT RELEASE_LOCK('.self::MYSQL_LOCK.')', [$name]);
        } elseif (isset($this->locks[$name]) && --$this->locks[$name]['count'] === 0) {
            fclose($this->locks[$name]['handle']);
            unset($this->locks[$name]);
        }
    }

    public function duplicateKey(\PDOException $error): bool
    {
        $code = (int)($error->errorInfo[1] ?? 0);
        return $this->driver === 'mysql'
            ? $code === 1062
            : ($code & 255) === 19 && str_contains($error->errorInfo[2] ?? '', 'UNIQUE constraint failed');
    }

    public function operationalLock(callable $operation,int $wait=0): mixed
    {
        if (!$this->acquireLock('cf_panel_worker', max(0,min(30,$wait)))) { throw new AppException('后台正在执行一个步骤，请稍后再操作',409,'operation_busy'); }
        try { return $operation(); } finally { $this->releaseLock('cf_panel_worker'); }
    }

    public function isBusy(\Throwable $error): bool
    {
        return $this->driver === 'sqlite' && $error instanceof \PDOException
            && in_array((int)($error->errorInfo[1] ?? 0) & 255, [5, 6], true);
    }

    public function migrationFiles(): array
    {
        $files=glob(BASE_PATH . ($this->driver === 'sqlite' ? '/database/sqlite/*.sql' : '/database/migrations/*.sql'));
        if(!$files){throw new AppException('找不到数据库迁移文件，请检查安装包',503,'migration_required');}
        return $files;
    }

    public function pendingMigrations():array
    {
        $expected=array_map('basename',$this->migrationFiles());
        try{$applied=array_column($this->all('SELECT name FROM migrations'),'name');}
        catch(\PDOException $e){
            if(($e->errorInfo[1]??0)!==1146&&!($this->driver==='sqlite'&&str_contains($e->getMessage(),'no such table: migrations'))){throw $e;}
            $applied=[];
        }
        return array_values(array_diff($expected,$applied));
    }

    public function requireCurrentSchema():void
    {
        $missing=$this->pendingMigrations();
        if($missing){
            throw new AppException('数据库缺少迁移 '.implode(', ',$missing).'，请备份后执行 php bin/console.php migrate',503,'migration_required');
        }
        $this->verifyOperationalSchema();
    }

    /** Check physical tables even when a restored ledger claims all migrations ran. */
    public function verifyOperationalSchema():void
    {
        try{
            $this->run('SELECT target_version,routing_version,activation_version FROM entries WHERE 1=0');
            $this->run('SELECT audit_id,member_no,operation_id,domain_id,job_id,hostname FROM audit_links WHERE 1=0');
            $this->run('SELECT id,zone_ref,record_id,hostname,action,actor,before_json,after_json,options_json,status,
                write_planned,domain_id,job_id,attempts,last_error,run_at,created_at,updated_at FROM dns_operations WHERE 1=0');
            $this->run('SELECT j.id,j.domain_id,j.stage,j.kind,j.status,j.run_at,j.attempts,j.checks,j.context_json,
                d.hostname,d.cf_hostname_id,d.applied_config,d.remote_json,d.config_version,d.deleted_at,
                a.id,a.domain_id,a.job_id,a.actor,a.message,a.event,a.created_at
                FROM jobs j,domains d,audit_logs a WHERE 1=0');
            $this->run('SELECT c.id,c.action,c.purpose,c.record_id,c.before_json,c.after_json,c.state,
                v.record_id,v.status,s.record_id,s.after_json,s.state,h.from_config,h.to_config,h.baseline_dns_json
                FROM dns_changes c,verification_records v,managed_sources s,domain_changes h WHERE 1=0');
            if($this->driver==='mysql'){$this->run('SELECT legacy_ci FROM idempotency_requests WHERE 1=0');}
        }
        catch(\PDOException $e){
            if(!in_array((int)($e->errorInfo[1]??0),[1054,1146],true)
                &&!($this->driver==='sqlite'&&preg_match('/no such (column|table):/',$e->getMessage()))){throw $e;}
            throw new AppException('数据库字段与迁移记录不一致，请核对数据库备份后恢复',503,'schema_mismatch');
        }
    }

    public function migrate(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
        foreach ($this->migrationFiles() as $file) {
            $name = basename($file);
            if ($this->driver === 'sqlite') {
                $this->transaction(function () use ($file, $name): void {
                    if (!$this->value('SELECT COUNT(*) FROM migrations WHERE name=?', [$name])) {
                        // A restored database may have the column but lack its ledger row.
                        $sql=file_get_contents($file);
                        if(in_array($name,['002_entry_target_version.sql','003_entry_routing_version.sql'],true)){
                            $columns=array_column($this->all("PRAGMA table_info(entries)"),'name');
                            $sql=preg_replace_callback('/^ALTER TABLE entries ADD COLUMN (\w+) [^;]+;/m',
                                static fn($match)=>in_array($match[1],$columns,true)?'':$match[0],$sql);
                        }
                        if(trim($sql)!==''){$this->pdo->exec($sql);}
                        $this->recordMigration($name);
                    }
                });
                continue;
            }
            if ($this->value('SELECT COUNT(*) FROM migrations WHERE name=?', [$name])) { continue; }
            foreach (preg_split('/;\s*(?:\r?\n|$)/', file_get_contents($file)) as $statement) {
                if (trim($statement) !== '') {
                    try { $this->pdo->exec($statement); }
                    catch (\PDOException $e) { if (($e->errorInfo[1]??0)!==1060||!preg_match('/^\s*ALTER TABLE \w+ ADD COLUMN /i',$statement)) { throw $e; } }
                }
            }
            $this->transaction(fn()=>$this->recordMigration($name));
        }
        $this->requireCurrentSchema();
    }

    private function recordMigration(string $name):void
    {
        if(in_array($name,['004_audit_links.sql','013_audit_links.sql'],true)){
            (new \Panel\Services\AuditLinkMigration($this))->run();
        }
        $this->run('INSERT INTO migrations(name) VALUES(?)',[$name]);
    }
}
