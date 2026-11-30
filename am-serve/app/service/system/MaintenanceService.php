<?php

namespace app\service\system;

use app\utils\RedisLock;
use support\Log;
use support\Redis;

/**
 * 通用维护标记（与 CoreUpgradeService 的升级专用标记并存）。
 *
 * 系统备份/恢复等队列任务执行期间置标记，SystemMaintenance 中间件据此对访客展示维护页、
 * 拦截业务写请求。与升级标记刻意分键：两者生命周期、TTL 与残留自愈口径不同，
 * 混在一个键里会让恢复任务误触升级的 hold/锁联动逻辑。
 *
 * 口径：
 * - enter 失败（Redis 不可用）属 fail-closed：调用方应中止任务，不能在没有维护栏的
 *   情况下做覆盖目录/导库这类半恢复操作；
 * - isActive/info 读取失败 fail-open 返回非维护态，避免缓存故障把全站锁死（标记本身带 TTL 兜底）。
 */
class MaintenanceService
{
    /** 维护标记键（独立于 atrman:core:upgrade:maintenance） */
    public const FLAG_KEY = 'atrman:maintenance:flag';

    /** 标记兜底 TTL：任务正常路径会主动 leave，此处只防进程被强杀后标记永驻 */
    private const FLAG_TTL = 7200;

    /** 核心运维任务共用锁：升级、Composer 安装、系统备份/恢复在 worker 启动时竞争此锁 */
    public const OPERATION_LOCK_KEY = 'atrman:maintenance:operation:lock';

    /** 无心跳任务的最长锁 TTL；核心升级按自身预算使用更长 TTL，备份/恢复靠 renew 心跳续期 */
    public const OPERATION_LOCK_TTL = 7200;

    /**
     * 进入维护模式。
     *
     * @param string $scene 场景标识（如 system_restore），写入标记供排查
     * @param string $label 面向用户的动作名（如「系统恢复」），用于维护页文案
     * @param string $token 运维锁令牌；传入后仅本任务可解除自己的标记
     * @throws \RuntimeException Redis 写入失败时抛出，调用方必须中止任务
     */
    public static function enter(string $scene, string $label, string $token = ''): void
    {
        try {
            Redis::setex(self::FLAG_KEY, self::FLAG_TTL, json_encode(array_filter([
                'scene' => $scene,
                'label' => $label,
                'since' => time(),
                'since_text' => date('Y-m-d H:i:s'),
                'lock_token' => $token,
            ], static fn($value): bool => $value !== ''), JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            Log::error('[维护模式] 标记写入失败，任务必须中止：' . $e->getMessage());
            throw new \RuntimeException('维护模式开启失败（Redis 不可用），为避免半恢复状态已中止任务', 0, $e);
        }
    }

    /** 解除维护标记；传入令牌时按归属删除，避免旧任务误删新任务标记。 */
    public static function leave(?string $token = null): void
    {
        try {
            if ($token !== null) {
                RedisLock::releaseJsonToken(self::FLAG_KEY, 'lock_token', $token);
                return;
            }
            Redis::del(self::FLAG_KEY);
        } catch (\Throwable $e) {
            Log::warning('[维护模式] 标记解除失败，等待 TTL 自动过期：' . $e->getMessage());
        }
    }

    /** worker 开始时获取核心运维互斥锁；抢锁失败不得执行任何覆盖/导库/安装动作。 */
    public static function acquireOperation(string $token, int $ttl = self::OPERATION_LOCK_TTL): bool
    {
        return RedisLock::acquire(self::OPERATION_LOCK_KEY, $token, $ttl);
    }

    /** 按令牌续期运维锁；锁已易主时返回 false。 */
    public static function touchOperation(string $token, int $ttl = self::OPERATION_LOCK_TTL): bool
    {
        return RedisLock::touch(self::OPERATION_LOCK_KEY, $token, $ttl);
    }

    /**
     * 长任务心跳续期：运维锁与维护标记一起续到各自 TTL 上限。
     * 先续锁、锁仍归本任务才续标记，避开锁已易主却把全站吊在维护页。
     */
    public static function renew(string $token): bool
    {
        return RedisLock::touch(self::OPERATION_LOCK_KEY, $token, self::OPERATION_LOCK_TTL)
            && RedisLock::touchJsonToken(self::FLAG_KEY, 'lock_token', $token, self::FLAG_TTL);
    }

    /** 是否已有核心运维任务持锁（用于 HTTP 侧快速拒绝；worker 抢锁才是最终互斥）。 */
    public static function isOperationActive(): bool
    {
        try {
            return (bool)Redis::exists(self::OPERATION_LOCK_KEY);
        } catch (\Throwable $e) {
            Log::warning('[维护模式] 运维锁读取失败，按无任务处理：' . $e->getMessage());
            return false;
        }
    }

    /** 运维锁是否仍属于当前任务。 */
    public static function ownsOperation(string $token): bool
    {
        return RedisLock::owned(self::OPERATION_LOCK_KEY, $token);
    }

    /** 按令牌释放运维互斥锁。 */
    public static function releaseOperation(string $token): void
    {
        RedisLock::release(self::OPERATION_LOCK_KEY, $token);
    }

    /** 是否处于通用维护态（读取异常 fail-open）。 */
    public static function isActive(): bool
    {
        try {
            return (string)Redis::get(self::FLAG_KEY) !== '';
        } catch (\Throwable $e) {
            Log::warning('[维护模式] 标记读取失败，按非维护态放行：' . $e->getMessage());
            return false;
        }
    }

    /** 维护标记详情（无标记或读取失败返回空数组）。 */
    public static function info(): array
    {
        try {
            $raw = (string)Redis::get(self::FLAG_KEY);
            if ($raw === '') {
                return [];
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return [];
            }
            unset($data['lock_token']);
            return $data;
        } catch (\Throwable) {
            return [];
        }
    }
}
