<?php

namespace app\service\system;

use app\model\notify\NotifyMessage;
use app\model\system\Backup;
use app\service\plugin\CoreUpgradeService;
use support\Log;
use support\Redis;

/**
 * 备份/恢复后台队列任务（信封队列 handler：system_backup_run / system_restore_run）。
 *
 * 设计口径：
 * - 两类任务与主程序升级、Composer 安装共用一把运维互斥锁：抢不到锁直接判失败，
 *   不排队等待（由用户稍后重试），避免覆盖目录、导库或修改 vendor 互相干扰；
 * - handler 全程吞异常：覆盖目录/导库/mysqldump 都不具备盲目重试安全性，不能把异常抛给
 *   队列触发 max_attempts 次重投，失败终态落库/落快照，由用户人工决定是否再发起；
 * - 备份/恢复期间置 MaintenanceService 维护标记，中间件拦截访客写请求；enter 失败 fail-closed；
 *   文件级心跳按 60s 续期运维锁与维护标记，任务超 TTL 也不会中途失锁；
 * - 终态给操作者发站内信；CLI 触发（operator=0）无收件人，只记日志。
 */
class BackupJobService
{
    public const HANDLER_BACKUP = 'system_backup_run';

    public const HANDLER_RESTORE = 'system_restore_run';

    /** 恢复任务快照键前缀（前端轮询 GET /sys/backup/task） */
    private const TASK_KEY_PREFIX = 'atrman:bg-task:restore:';

    /** 快照保留时长：终态后仍留一天供轮询晚到的页面取结果 */
    private const TASK_TTL = 86400;

    /**
     * 系统备份任务体。payload：backup_id（占位记录）、operator_uid。
     */
    public static function runBackupJob(array $payload): void
    {
        $backupId = (int)($payload['backup_id'] ?? 0);
        $operatorUid = (int)($payload['operator_uid'] ?? 0);
        if ($backupId <= 0) {
            Log::error('[后台任务] 系统备份任务参数非法：' . json_encode($payload, JSON_UNESCAPED_UNICODE));
            return;
        }

        // 所有核心运维任务共用锁；维护标记检查用于尽快拒绝，真正的互斥在 worker 抢锁时完成。
        if (CoreUpgradeService::isMaintaining() || MaintenanceService::isActive() || MaintenanceService::isOperationActive()) {
            $record = Backup::find($backupId);
            if ($record) {
                BackupService::markBackupFailed($record, '其他核心运维任务正在执行，请稍后重试');
            }
            self::notify($operatorUid, '系统备份未能开始', '其他核心运维任务正在执行，本次备份未运行，请稍后重新发起。', $backupId);
            return;
        }

        $token = self::acquireLock();
        if ($token === '') {
            $record = Backup::find($backupId);
            if ($record) {
                BackupService::markBackupFailed($record, '已有升级、依赖安装、备份或恢复任务在执行，请稍后重试');
            }
            self::notify($operatorUid, '系统备份未能开始', '已有核心运维任务在执行，本次备份未运行，请稍后重新发起。', $backupId);
            return;
        }

        $maintenanceOn = false;
        try {
            // 备份也会读取全站文件与数据库，与恢复/升级一样需要挡住业务写请求。
            MaintenanceService::enter('system_backup', '系统备份', $token);
            $maintenanceOn = true;
            $record = BackupService::backupSystem($backupId, self::heartbeat($token));
            self::notify(
                $operatorUid,
                '系统备份完成',
                '系统备份「' . $record->title . '」已生成，可在备份列表下载或恢复。',
                $backupId
            );
        } catch (\Throwable $e) {
            // 未立起维护标记就失败：backupSystem 尚未开工，占位行不会自己转终态，在此兜底
            if (!$maintenanceOn) {
                $pending = Backup::find($backupId);
                if ($pending) {
                    BackupService::markBackupFailed($pending, $e->getMessage());
                }
            }
            Log::error('[后台任务] 系统备份失败 backup_id=' . $backupId . '：' . $e->getMessage());
            self::notify($operatorUid, '系统备份失败', '系统备份执行失败：' . mb_substr($e->getMessage(), 0, 200), $backupId);
        } finally {
            if ($maintenanceOn) {
                MaintenanceService::leave($token);
            }
            self::releaseLock($token);
        }
    }

    /**
     * 系统恢复任务体。payload：job_id、backup_id、operator_uid。
     * 全程不向外抛异常（见类头口径）。
     */
    public static function runRestoreJob(array $payload): void
    {
        $jobId = (string)($payload['job_id'] ?? '');
        $backupId = (int)($payload['backup_id'] ?? 0);
        $operatorUid = (int)($payload['operator_uid'] ?? 0);
        if ($jobId === '' || $backupId <= 0) {
            Log::error('[后台任务] 系统恢复任务参数非法：' . json_encode($payload, JSON_UNESCAPED_UNICODE));
            return;
        }

        if (CoreUpgradeService::isMaintaining() || MaintenanceService::isActive() || MaintenanceService::isOperationActive()) {
            self::writeTaskSnapshot($jobId, [
                'status' => 'failed',
                'message' => '其他核心运维任务正在执行，请稍后重试',
            ]);
            self::notify($operatorUid, '系统恢复未能开始', '其他核心运维任务正在执行，本次恢复未运行，请稍后重新发起。', $backupId);
            return;
        }

        $token = self::acquireLock();
        if ($token === '') {
            self::writeTaskSnapshot($jobId, [
                'status' => 'failed',
                'message' => '已有升级、依赖安装、备份或恢复任务在执行，请稍后重试',
            ]);
            self::notify($operatorUid, '系统恢复未能开始', '已有核心运维任务在执行，本次恢复未运行，请稍后重新发起。', $backupId);
            return;
        }

        $maintenanceOn = false;
        try {
            self::writeTaskSnapshot($jobId, [
                'status' => 'running',
                'message' => '恢复任务执行中，站点已进入维护模式',
                'backup_id' => $backupId,
            ]);

            // 维护标记立不住就不许开工：没有维护栏的覆盖/导库会让访客打到半恢复系统
            MaintenanceService::enter('system_restore', '系统恢复', $token);
            $maintenanceOn = true;

            $result = BackupService::restoreSystem($backupId, false, self::heartbeat($token));
            self::writeTaskSnapshot($jobId, [
                'status' => 'success',
                'message' => (string)($result['message'] ?? '系统恢复成功，请重启服务使新配置生效'),
                'result' => $result,
                'backup_id' => $backupId,
            ]);
            self::notify($operatorUid, '系统恢复完成', (string)($result['message'] ?? '系统恢复成功，请重启服务使新配置生效。'), $backupId);
        } catch (\Throwable $e) {
            Log::error('[后台任务] 系统恢复失败 job=' . $jobId . ' backup_id=' . $backupId . '：' . $e->getMessage());
            self::writeTaskSnapshot($jobId, [
                'status' => 'failed',
                'message' => mb_substr($e->getMessage(), 0, 500),
                'backup_id' => $backupId,
            ]);
            self::notify($operatorUid, '系统恢复失败', '系统恢复执行失败：' . mb_substr($e->getMessage(), 0, 200), $backupId);
        } finally {
            if ($maintenanceOn) {
                MaintenanceService::leave($token);
            }
            self::releaseLock($token);
        }
    }

    /** 读恢复任务快照（供控制器轮询端点）。 */
    public static function taskSnapshot(string $jobId): array
    {
        if ($jobId === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $jobId)) {
            return [];
        }
        try {
            $raw = (string)Redis::get(self::TASK_KEY_PREFIX . $jobId);
            if ($raw === '') {
                return [];
            }
            $data = json_decode($raw, true);
            return is_array($data) ? $data : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** 抢串行锁，成功返回随机令牌，失败返回空串。 */
    private static function acquireLock(): string
    {
        try {
            $token = bin2hex(random_bytes(16));
            $ok = MaintenanceService::acquireOperation($token);
            return $ok ? $token : '';
        } catch (\Throwable $e) {
            Log::error('[后台任务] 串行锁获取失败，按拒绝执行处理：' . $e->getMessage());
            return '';
        }
    }

    /** 原子令牌比对释放：仅持有者可释放，避免误删别的任务的锁。 */
    private static function releaseLock(string $token): void
    {
        MaintenanceService::releaseOperation($token);
    }

    /**
     * 生成文件级心跳闭包，供 copyDir/压缩/解压逐条目回调。
     * 按 60s 节流，Redis 抖动只丢一次续期，不把健康任务打成失败。
     */
    private static function heartbeat(string $token): callable
    {
        $last = 0;
        return function () use ($token, &$last): void {
            if (time() - $last < 60) {
                return;
            }
            $last = time();
            MaintenanceService::renew($token);
        };
    }

    /** 写恢复任务快照（合并 started_at 等既有字段）。 */
    private static function writeTaskSnapshot(string $jobId, array $patch): void
    {
        try {
            $key = self::TASK_KEY_PREFIX . $jobId;
            $data = array_merge([
                'job_id' => $jobId,
                'started_at' => date('Y-m-d H:i:s'),
            ], self::taskSnapshot($jobId), $patch, [
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            Redis::setex($key, self::TASK_TTL, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            Log::error('[后台任务] 任务快照写入失败 job=' . $jobId . '：' . $e->getMessage());
        }
    }

    /** 终态站内信；operator 为 0（CLI/无请求上下文）时只记日志。 */
    private static function notify(int $operatorUid, string $title, string $content, int $backupId): void
    {
        if ($operatorUid <= 0) {
            Log::info('[后台任务] 无收件人（operator=0），跳过站内信：' . $title);
            return;
        }
        try {
            NotifyMessage::create([
                'user_id' => $operatorUid,
                'title' => $title,
                'content' => $content,
                'type' => 'system',
                'extra' => ['backup_id' => $backupId],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[后台任务] 站内信写入失败：' . $e->getMessage());
        }
    }
}
