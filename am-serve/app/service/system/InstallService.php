<?php

namespace app\service\system;

use app\service\plugin\PluginManifestService;
use app\utils\Hashids;
use app\utils\Security;
use support\think\Db;

/**
 * 系统安装服务
 * 
 * 封装所有安装业务逻辑：环境检测、连接测试、SQL 导入、初始数据生成、配置写入
 */
class InstallService
{
    /**
     * 创建 PDO 连接（统一 DSN 构建和连接选项）
     */
    private static function createPdo(string $host, string $port, string $username, string $password, string $database = '', string $charset = 'utf8mb4', int $timeout = 5): \PDO
    {
        $dsn = $database
            ? sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $database, $charset)
            : sprintf('mysql:host=%s;port=%s;charset=%s', $host, $port, $charset);
        return new \PDO($dsn, $username, $password, [
            \PDO::ATTR_TIMEOUT => $timeout,
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /**
     * 检查数据库是否存在
     */
    private static function databaseExists(\PDO $pdo, string $database): bool
    {
        $stmt = $pdo->query("SHOW DATABASES LIKE " . $pdo->quote($database));
        return $stmt->rowCount() > 0;
    }

    /**
     * 获取指定前缀的表列表
     */
    private static function getTablesWithPrefix(\PDO $pdo, string $database, string $prefix = 'am_'): array
    {
        $pdo->exec('USE ' . DatabaseService::quoteIdentifier($database));
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(\escapeLike($prefix) . '%'))->fetchAll(\PDO::FETCH_COLUMN);
        return $tables ?: [];
    }

    /**
     * 检测系统是否已安装（双重锁 + 数据兜底）
     *
     * 锁文件在 runtime/ 下且被 gitignore，镜像发布、目录清理都会让它消失；只看文件锁会把
     * 已上线的站点重新判定成「未安装」，从而对外开放 /api/install/execute 重建管理员并改写 .env。
     * 所以双重锁不过时补查一次库：已有账号即视为已安装。
     */
    public static function isInstalled(): bool
    {
        $fileLocked = is_file(runtime_path() . '/install.lock');
        $envInstalled = filter_var(env('APP_INSTALL', false), FILTER_VALIDATE_BOOLEAN);
        if ($fileLocked && $envInstalled) {
            return true;
        }

        return self::hasSeededDatabase();
    }

    /**
     * 库内是否已存在账号数据。仅在双重锁未通过时执行，正常已安装站点走不到这里。
     *
     * 判定失败时的口径决定「安装路由是否对外开放」，所以必须偏保守：
     * 连不上库时，只要 .env 里已写过 DB_DATABASE（说明本机装过一次），一律按「已安装」处理 ——
     * 误判成未安装会把 /api/install/execute 重新开放，任何人都能借此重建管理员并改写 .env。
     * 真正的首次部署没有 DB_DATABASE，仍按未安装放行安装向导。
     */
    private static function hasSeededDatabase(): bool
    {
        try {
            return Db::name('system_user')->limit(1)->value('id') !== null;
        } catch (\Throwable $e) {
            if (self::isMissingTableError($e)) {
                // 连上了但表不存在：确实是未播种的新库
                return false;
            }
            return (string)env('DB_DATABASE', '') !== '';
        }
    }

    /** 是否为「表不存在」类错误（MySQL 1146 / SQLSTATE 42S02），与之相对的是连接类错误。 */
    private static function isMissingTableError(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains((string)$e->getCode(), '42S02')
            || str_contains($message, 'base table or view not found')
            || str_contains($message, "doesn't exist");
    }

    /**
     * 环境检测
     * 
     * 采用数组配置驱动，新增检测项只需在对应数组中添加条目
     */
    public static function checkEnvironment(): array
    {
        $items = [];
        $allPassed = true;

        // ── PHP 版本 ──
        $phpVersion = PHP_VERSION;
        $phpOk = version_compare($phpVersion, '8.2.0', '>=');
        $items[] = [
            'category' => 'php_version',
            'name' => 'PHP 版本',
            'required' => '>= 8.2',
            'current' => $phpVersion,
            'passed' => $phpOk,
            'level' => 'required',
        ];
        if (!$phpOk) {
            $allPassed = false;
        }

        // ── PHP 扩展 ──
        $extensions = [
            ['name' => 'pdo_mysql',  'desc' => 'MySQL 数据库连接驱动，ORM 底层依赖'],
            ['name' => 'redis',      'desc' => 'Redis 连接驱动，缓存/队列/会话依赖'],
            ['name' => 'openssl',    'desc' => '加密解密，JWT 签名、密码哈希依赖'],
            ['name' => 'zip',        'desc' => 'ZipArchive 扩展，备份打包/插件安装依赖'],
            ['name' => 'gd',         'desc' => '图片处理，验证码生成、缩略图裁剪'],
            ['name' => 'fileinfo',   'desc' => '文件 MIME 类型检测，文件上传安全校验'],
        ];

        // gd/fileinfo 缺失不阻断安装（验证码/上传校验降级），展示口径与判定口径一致标 recommended
        $optionalExtensions = ['gd', 'fileinfo'];
        foreach ($extensions as $ext) {
            $loaded = extension_loaded($ext['name']);
            $level = in_array($ext['name'], $optionalExtensions, true) ? 'recommended' : 'required';
            $items[] = [
                'category' => 'extension',
                'name' => $ext['name'],
                'desc' => $ext['desc'],
                'required' => '需要安装',
                'current' => $loaded ? '已安装' : '未安装',
                'passed' => $loaded,
                'level' => $level,
            ];
            if (!$loaded && $level === 'required') {
                $allPassed = false;
            }
        }

        // ── PHP 函数 ──
        $functions = [
            ['name' => 'exec',                  'desc' => '执行外部命令，mysqldump 数据库导出/备份'],
            ['name' => 'shell_exec',            'desc' => 'Shell 命令执行，系统信息读取（CPU/内存/磁盘）'],
            ['name' => 'putenv',                'desc' => '设置环境变量，运行时动态配置 .env 变量'],
            ['name' => 'proc_open',             'desc' => '进程控制，带超时的命令执行（如数据库导入）'],
            ['name' => 'pcntl_fork',            'desc' => '多进程派生，Webman 工作进程管理'],
            ['name' => 'pcntl_wait',            'desc' => '等待子进程退出，进程回收防止僵尸进程'],
            ['name' => 'pcntl_signal',          'desc' => '信号处理，优雅重启/停止（SIGTERM/SIGINT）'],
            ['name' => 'pcntl_signal_dispatch', 'desc' => '信号分发，触发已注册的信号处理器'],
            ['name' => 'pcntl_alarm',           'desc' => '定时器信号，超时任务调度'],
        ];

        // pcntl 系列仅 Linux 需要：Webman Windows 版不走多进程派生，按 required 判会卡死 Windows 安装向导
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        foreach ($functions as $func) {
            $available = function_exists($func['name']);
            $required = !($isWindows && str_starts_with($func['name'], 'pcntl_'));
            $items[] = [
                'category' => 'function',
                'name' => $func['name'],
                'desc' => $func['desc'],
                'required' => '可用',
                'current' => $available ? '可用' : '不可用（已被禁用或未安装）',
                'passed' => $available,
                'level' => $required ? 'required' : 'recommended',
            ];
            if (!$available && $required) {
                $allPassed = false;
            }
        }

        // ── 目录权限 ──
        $dirs = [
            ['path' => runtime_path(),           'name' => 'runtime/',       'desc' => '缓存、日志、锁文件、临时文件存储'],
            ['path' => public_path(),            'name' => 'public/',        'desc' => '文件上传、静态资源存储'],
            ['path' => base_path() . '/.env',   'name' => '.env',          'desc' => '安装时写入环境配置文件', 'isFile' => true],
        ];

        foreach ($dirs as $dir) {
            $isFile = $dir['isFile'] ?? false;
            if ($isFile) {
                // .env 文件：如果存在检查可写，不存在检查父目录可写
                $writable = is_file($dir['path']) ? is_writable($dir['path']) : is_writable(base_path());
                $current = $writable ? '可写' : '不可写';
            } else {
                $writable = is_dir($dir['path']) && is_writable($dir['path']);
                $current = $writable ? '可写' : (is_dir($dir['path']) ? '不可写' : '目录不存在');
            }
            $items[] = [
                'category' => 'permission',
                'name' => $dir['name'],
                'desc' => $dir['desc'],
                'required' => '可写',
                'current' => $current,
                'passed' => $writable,
                'level' => 'required',
            ];
            if (!$writable) {
                $allPassed = false;
            }
        }

        return [
            'passed' => $allPassed,
            'items' => $items,
        ];
    }

    /**
     * 测试数据库连接
     */
    public static function testDatabaseConnection(array $config): array
    {
        try {
            $pdo = self::createPdo(
                $config['host'],
                $config['port'] ?? '3306',
                $config['username'],
                $config['password'],
                '',
                $config['charset'] ?? 'utf8mb4'
            );

            // 获取 MySQL 版本
            $version = $pdo->query('SELECT VERSION()')->fetchColumn();

            // 检查数据库是否存在
            $dbName = $config['database'];
            $dbExists = self::databaseExists($pdo, $dbName);

            // 如果数据库存在，检查已有表
            $existingTables = 0;
            $prefix = $config['prefix'] ?? 'am_';
            if ($dbExists) {
                $tables = self::getTablesWithPrefix($pdo, $dbName, $prefix);
                $existingTables = count($tables);
            }

            return [
                'success' => true,
                'message' => '连接成功',
                'data' => [
                    'mysql_version' => $version,
                    'database_exists' => $dbExists,
                    'existing_tables' => $existingTables,
                ],
            ];
        } catch (\PDOException $e) {
            return [
                'success' => false,
                'message' => '数据库连接失败：' . $e->getMessage(),
            ];
        }
    }

    /**
     * 测试 Redis 连接
     */
    public static function testRedisConnection(array $config): array
    {
        try {
            if (!class_exists(\Redis::class)) {
                return ['success' => false, 'message' => 'Redis 扩展未安装'];
            }

            $redis = new \Redis();
            $redis->connect($config['host'], (int)($config['port'] ?? 6379), 5);

            if (!empty($config['password'])) {
                $redis->auth($config['password']);
            }

            $info = $redis->info('server');
            $redis->ping();

            return [
                'success' => true,
                'message' => '连接成功',
                'data' => [
                    'redis_version' => $info['redis_version'] ?? '未知',
                ],
            ];
        } catch (\RedisException $e) {
            return [
                'success' => false,
                'message' => 'Redis 连接失败：' . $e->getMessage(),
            ];
        }
    }

    /**
     * 检查数据库中是否已有同前缀表
     */
    public static function checkDatabaseExists(array $config): array
    {
        try {
            $pdo = self::createPdo(
                $config['host'],
                $config['port'] ?? '3306',
                $config['username'],
                $config['password']
            );

            $dbName = $config['database'];
            if (!self::databaseExists($pdo, $dbName)) {
                return ['database_exists' => false, 'table_count' => 0, 'tables' => []];
            }

            $prefix = $config['prefix'] ?? 'am_';
            $tables = self::getTablesWithPrefix($pdo, $dbName, $prefix);

            return [
                'database_exists' => true,
                'table_count' => count($tables),
                'tables' => $tables,
            ];
        } catch (\PDOException $e) {
            return ['database_exists' => false, 'table_count' => 0, 'tables' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * 执行完整安装流程
     */
    public static function executeInstall(array $config): array
    {
        try {
            // 防重复安装（接口经注解路由常驻注册，已安装时必须拦截）
            if (self::isInstalled()) {
                return [
                    'success' => false,
                    'message' => '系统已安装，请勿重复执行安装',
                ];
            }

            // 1. 解析后台入口文件名（提前校验，避免安装中途失败）
            $entryFile = self::resolveEntryFile($config['entry_file'] ?? '');

            // 2. 创建数据库连接（自动创建数据库）
            $pdo = self::createDatabaseConnection($config);

            // 3. Phinx 执行初始 schema + 播种；显式传连接参数（.env 尚未写入，提前写会让中途失败被误判已安装）
            PhinxService::installBase([
                'host' => $config['db_host'],
                'port' => $config['db_port'] ?? '3306',
                'name' => $config['db_name'],
                'user' => $config['db_user'],
                'pass' => $config['db_password'],
                'charset' => $config['db_charset'] ?? 'utf8mb4',
                'prefix' => 'am_',
            ]);

            // 4. 创建超级管理员
            self::createSuperAdmin($pdo, $config);

            // 5. 生成 JWT 密钥：access 与 refresh 各一把。同一把密钥签两类令牌时，
            // refresh 令牌可以直接当 access 用（反之亦然），两类令牌的有效期与语义差异形同不存在。
            $jwtAccessKey = bin2hex(random_bytes(16));
            $jwtRefreshKey = bin2hex(random_bytes(16));
            // 备份恢复包 HMAC 签名密钥：64 位十六进制（RestoreManifestService 按此长度校验），
            // 不生成则新机的备份恢复功能默认 fail-closed，故与 JWT 密钥同机随安装生成
            $restorePackageKey = bin2hex(random_bytes(32));

            // 6. 写入 .env 文件
            self::writeEnvFile($config, $jwtAccessKey, $jwtRefreshKey, $entryFile, $restorePackageKey);

            // 7. 应用入口设置：入口文件改名 + 安装页更名（防再次访问，可恢复）
            self::applyEntryFile($entryFile);

            // 8. 写入安装锁
            self::createLockFile();

            return [
                'success' => true,
                'message' => '安装成功',
                'data' => [
                    'app_url' => $config['app_url'],
                    'entry_file' => $entryFile,
                    'entry_url' => rtrim($config['app_url'], '/') . '/' . $entryFile,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => '安装失败：' . $e->getMessage(),
            ];
        }
    }

    /**
     * 创建数据库连接（如果数据库不存在则自动创建）
     */
    private static function createDatabaseConnection(array $config): \PDO
    {
        $pdo = self::createPdo(
            $config['db_host'],
            $config['db_port'] ?? '3306',
            $config['db_user'],
            $config['db_password'],
            '',
            $config['db_charset'] ?? 'utf8mb4',
            10
        );

        // 创建数据库（如果不存在）：库名/字符集先做标识符校验，杜绝拼接注入
        $dbName = (string)$config['db_name'];
        $charset = (string)($config['db_charset'] ?? 'utf8mb4');
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName) || !preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            throw new \RuntimeException('数据库名或字符集格式不正确');
        }
        $quoted = DatabaseService::quoteIdentifier($dbName);
        $collate = $charset === 'utf8mb4' ? ' COLLATE utf8mb4_unicode_ci' : '';
        $pdo->exec("CREATE DATABASE IF NOT EXISTS {$quoted} DEFAULT CHARACTER SET {$charset}{$collate}");
        $pdo->exec("USE {$quoted}");

        return $pdo;
    }

    /**
     * 创建超级管理员账号
     */
    private static function createSuperAdmin(\PDO $pdo, array $config): void
    {
        $prefix = 'am_'; // 表前缀固定 am_（安装器不再提供自定义，SQL 脚本内表名为硬编码）
        $now = time();
        $salt = Security::randomHex(2); // 4 位随机 salt
        $password = passwordHash($config['admin_password'], $salt);
        $sid = Hashids::getSid('sys');

        // 多表写入包事务：中途失败不留半套账号/角色数据
        $pdo->beginTransaction();
        try {
            // 创建超级管理员角色
            $pdo->exec("INSERT INTO `{$prefix}system_role` (`name`, `code`, `level`, `data_scope`, `sort`, `status`, `created_by`, `create_time`, `update_time`) VALUES ('超级管理员', 'super_admin', 99, 1, 0, 1, 1, {$now}, {$now})");
            $roleId = (int)$pdo->lastInsertId();

            // 创建管理员账号
            $username = $pdo->quote($config['admin_username']);
            $nickname = $pdo->quote($config['admin_username']);
            $pdo->exec("INSERT INTO `{$prefix}system_user` (`sid`, `username`, `password`, `nickname`, `salt`, `status`, `created_by`, `create_time`, `update_time`) VALUES ('{$sid}', {$username}, '{$password}', {$nickname}, '{$salt}', 1, 1, {$now}, {$now})");
            $userId = (int)$pdo->lastInsertId();

            // 关联管理员与角色
            $pdo->exec("INSERT INTO `{$prefix}system_user_role` (`user_id`, `role_id`) VALUES ({$userId}, {$roleId})");

            // 给超级管理员分配所有菜单权限（单条多行 INSERT）
            $menuIds = $pdo->query("SELECT `id` FROM `{$prefix}system_menu`")->fetchAll(\PDO::FETCH_COLUMN);
            if ($menuIds) {
                $values = implode(', ', array_map(static fn($id) => "({$roleId}, " . (int)$id . ')', $menuIds));
                $pdo->exec("INSERT INTO `{$prefix}system_role_menu` (`role_id`, `menu_id`) VALUES {$values}");
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * 解析后台入口文件名
     *
     * @param string $entryFile 用户提交的入口文件名：空 = 随机生成，index.html = 保持默认
     */
    private static function resolveEntryFile(string $entryFile): string
    {
        $entryFile = trim($entryFile);

        // 未填写：随机生成 manage_xxxxxxxx.html
        if ($entryFile === '') {
            do {
                $entryFile = 'manage_' . bin2hex(random_bytes(4)) . '.html';
            } while (is_file(public_path() . '/' . $entryFile));
            return $entryFile;
        }

        // 保持默认
        if ($entryFile === 'index.html') {
            return 'index.html';
        }

        // 自定义：字母开头，仅字母数字下划线连字符，含 .html 后缀最长 55 字符
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,49}\.html$/', $entryFile)) {
            throw new \RuntimeException('入口文件名格式不正确（字母开头，仅支持字母、数字、_、-，以 .html 结尾）');
        }
        if (in_array(strtolower($entryFile), ['install.html'], true)) {
            throw new \RuntimeException('入口文件名不能使用保留名称 install.html');
        }
        if (is_file(public_path() . '/' . $entryFile)) {
            throw new \RuntimeException('入口文件名与已有文件冲突，请更换');
        }

        return $entryFile;
    }

    /**
     * 应用入口设置：入口文件改名 + 安装页更名为 .bak
     */
    private static function applyEntryFile(string $entryFile): void
    {
        // 入口文件改名
        if ($entryFile !== 'index.html') {
            $src = public_path() . '/index.html';
            $dst = public_path() . '/' . $entryFile;
            if (is_file($src)) {
                if (!@rename($src, $dst)) {
                    throw new \RuntimeException('入口文件改名失败，请检查 public 目录权限');
                }
            } elseif (!is_file($dst)) {
                // src 不存在且 dst 也不存在：从未构建过前端
                // （src 不存在但 dst 存在 = 重装且未重新构建，幂等跳过）
                throw new \RuntimeException('入口文件 public/index.html 不存在，请先执行前端构建');
            }
        }

        // 安装页更名（重新安装时将其改回 install.html 即可）
        $install = public_path() . '/install.html';
        if (is_file($install)) {
            @rename($install, $install . '.bak');
        }
    }

    /**
     * 写入 .env 文件
     *
     * 只落「必填·安装写入」四组（应用基础 / 数据库 / Redis / 安全密钥）；
     * 可选调优项一律不写，需要时照 .env.example 的分组手工添加。
     */
    private static function writeEnvFile(array $config, string $jwtAccessKey, string $jwtRefreshKey, string $entryFile, string $restorePackageKey): void
    {
        $timezone = (string)$config['app_timezone'];
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            throw new \RuntimeException('时区配置不正确');
        }
        $debug = filter_var($config['app_debug'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';

        // 表单值直接落 .env：换行会注入任意键，空白/#/引号会被解析截断，统一校验 + 按需加引号
        $envValue = static function (string $value): string {
            if (preg_match('/[\r\n]/', $value)) {
                throw new \RuntimeException('配置值不能包含换行符');
            }
            return preg_match('/[\s#"\'\\\\]/', $value) ? '"' . addcslashes($value, "\"\\") . '"' : $value;
        };
        $envContent = <<<ENV
# ---------- 应用基础（安装器写入） ----------
APP_DEBUG = {$debug}
APP_TIMEZONE = {$timezone}
APP_LANGUAGE = zh-CN
APP_NAME = Atrman
APP_INSTALL = true
# 后台安全入口（安装生成的 manage_XXXX.html；会员中心管理员登录后据此拼域名直达后台；默认 index.html）
APP_ENTRY_FILE = {$entryFile}

# ---------- 数据库（安装表单收集） ----------
DB_TYPE = mysql
DB_HOSTNAME = {$envValue((string)$config['db_host'])}
DB_DATABASE = {$envValue((string)$config['db_name'])}
DB_USERNAME = {$envValue((string)$config['db_user'])}
DB_PASSWORD = {$envValue((string)$config['db_password'])}
DB_PORT = {$envValue((string)$config['db_port'])}
DB_CHARSET = {$envValue((string)$config['db_charset'])}
DB_PREFIX = am_

# ---------- Redis / 缓存（安装表单收集） ----------
CACHE_DRIVE = redis
REDIS_HOST = {$envValue((string)$config['redis_host'])}
REDIS_PORT = {$envValue((string)$config['redis_port'])}
REDIS_PASSWORD = {$envValue((string)$config['redis_password'])}
REDIS_PREFIX = atrman:
# 消息队列独立逻辑库（与缓存 db0 隔离，避免 flush 缓存误伤队列）
REDIS_QUEUE_DB = 1

# ---------- 安全密钥（安装器随机生成，换机勿改、随站点备份走） ----------
JWT_ALG = HS256
JWT_ACCESS_KEY = {$jwtAccessKey}
# 访问令牌 3 天：refresh 令牌仍是 7 天，续期由前端无感完成
JWT_ACCESS_EXP = 259200
JWT_REFRESH_KEY = {$jwtRefreshKey}
JWT_REFRESH_EXP = 604800
# 插件备份恢复包 HMAC-SHA256 签名密钥（64 位十六进制；缺失时恢复功能 fail-closed 拒绝执行）
RESTORE_PACKAGE_KEY = {$restorePackageKey}
ENV;

        $envPath = base_path() . '/.env';
        $result = @file_put_contents($envPath, $envContent . "\n");
        if ($result === false) {
            throw new \RuntimeException('.env 文件写入失败，请检查目录权限');
        }
        // .env 含 JWT/HMAC/数据库密码，仅属主可读写
        @chmod($envPath, 0600);
    }

    /**
     * 写入安装锁文件
     */
    private static function createLockFile(): void
    {
        $lockData = json_encode([
            'installed_at' => date('Y-m-d H:i:s'),
            'installed_ip' => request()?->getRealIp() ?: '127.0.0.1',
            'app_version' => PluginManifestService::appManifestValue('version', '1.0.0'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $lockPath = runtime_path() . '/install.lock';
        $result = @file_put_contents($lockPath, $lockData);
        if ($result === false) {
            throw new \RuntimeException('安装锁文件写入失败，请检查 runtime 目录权限');
        }
    }
}
