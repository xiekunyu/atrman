<?php

namespace app\utils;

use support\Redis;

/**
 * Redis 令牌锁释放收口（Lua compare-and-delete，原子）。
 *
 * 获取、续期和释放均按令牌收口：仅持有者可续期/删除，空令牌绝不裸删，
 * 避免长任务锁过期后误操作他人锁。
 * support\Redis 走 illuminate/redis，eval 第二参数是 int numkeys（位置参数，勿传选项数组）。
 */
class RedisLock
{
    /** 获取令牌锁；TTL 必须为正数，Redis 异常由调用方决定拒绝或放行。 */
    public static function acquire(string $key, string $token, int $ttl): bool
    {
        if ($token === '' || $ttl <= 0) {
            return false;
        }
        return (bool)Redis::set($key, $token, 'EX', $ttl, 'NX');
    }

    /** 仅当锁仍属于本令牌时续期（原子）；锁已易主或 Redis 异常返回 false。 */
    public static function touch(string $key, string $token, int $ttl): bool
    {
        if ($token === '' || $ttl <= 0) {
            return false;
        }
        try {
            return (bool)Redis::eval(
                "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('expire', KEYS[1], ARGV[2]) else return 0 end",
                1,
                $key,
                $token,
                $ttl
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 锁是否仍属于本令牌；Redis 异常返回 false。 */
    public static function owned(string $key, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        try {
            return (string)Redis::get($key) === $token;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 仅当 JSON 标记中的指定字段等于令牌时删除（原子）；用于维护标记等非原始令牌值。 */
    public static function releaseJsonToken(string $key, string $field, string $token): void
    {
        if ($field === '' || $token === '') {
            return;
        }
        try {
            Redis::eval(
                "local raw = redis.call('get', KEYS[1]); if not raw then return 0 end; "
                . "local ok, data = pcall(cjson.decode, raw); "
                . "if ok and type(data) == 'table' and tostring(data[ARGV[1]]) == ARGV[2] then "
                . "return redis.call('del', KEYS[1]) else return 0 end",
                1,
                $key,
                $field,
                $token
            );
        } catch (\Throwable $e) {
            // 忽略：释放失败标记随 TTL 自动过期
        }
    }

    /** 仅当 JSON 标记中的指定字段等于令牌时续期（原子）；标记已消失或易主返回 false。 */
    public static function touchJsonToken(string $key, string $field, string $token, int $ttl): bool
    {
        if ($field === '' || $token === '' || $ttl <= 0) {
            return false;
        }
        try {
            return (bool)Redis::eval(
                "local raw = redis.call('get', KEYS[1]); if not raw then return 0 end; "
                . "local ok, data = pcall(cjson.decode, raw); "
                . "if ok and type(data) == 'table' and tostring(data[ARGV[1]]) == ARGV[2] then "
                . "return redis.call('expire', KEYS[1], ARGV[3]) else return 0 end",
                1,
                $key,
                $field,
                $token,
                $ttl
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 仅当锁值等于令牌时删除（原子）；空令牌直接返回，失败静默（锁随 TTL 过期）。 */
    public static function release(string $key, string $token): void
    {
        if ($token === '') {
            return;
        }
        try {
            Redis::eval(
                'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("del", KEYS[1]) else return 0 end',
                1,
                $key,
                $token
            );
        } catch (\Throwable $e) {
            // 忽略：释放失败锁会随 TTL 自动过期
        }
    }
}
