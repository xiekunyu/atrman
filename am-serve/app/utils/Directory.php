<?php

namespace app\utils;

use app\exception\ApiException;
use support\Log;
use ZipArchive;

class Directory
{
    /** 确保目录存在。 */
    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException('目录创建失败：' . $dir);
        }
    }

    /** 递归删除目录（失败即抛：静默半删会让备份/恢复带着残缺目录继续跑）。 */
    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeDir($path);
            } elseif (!@unlink($path)) {
                throw new ApiException('文件删除失败（被占用或无权限）：' . $path);
            }
        }
        if (!@rmdir($dir)) {
            throw new ApiException('目录删除失败：' . $dir);
        }
    }

    /** 在指定根目录内安全删除目录。 */
    public static function removeDirWithin(string $dir, string $root): void
    {
        if (!is_dir($dir)) {
            return;
        }
        self::assertPathWithin($dir, $root, false);
        self::removeDir($dir);
    }

    /** 尽力而为清理（收尾专用）：失败只记日志不抛，避免清理异常掩盖主流程结果（Windows 文件锁属常态）。 */
    public static function removeDirWithinBestEffort(string $dir, string $root): void
    {
        try {
            self::removeDirWithin($dir, $root);
        } catch (\Throwable $e) {
            Log::warning('目录清理失败（已忽略）：' . $dir . '：' . $e->getMessage());
        }
    }

    /** 校验路径位于指定根目录内。 */
    public static function assertPathWithin(string $path, string $root, bool $allowRoot = true): string
    {
        $rootPath = realpath($root);
        if (!$rootPath || !is_dir($rootPath)) {
            throw new ApiException('根目录不存在：' . $root);
        }

        $targetPath = realpath($path);
        if (!$targetPath) {
            // 目标尚不存在时 realpath 不可用：先逐段归一化 . / ..，再做前缀比对，
            // 否则 root/sub/../evil 这类路径会凭字符串前缀混过校验
            $targetPath = self::resolveDots(self::normalizePath($path));
            $rootPath = self::normalizePath($rootPath);
            $parent = self::normalizePath(dirname($targetPath));
            // Windows 路径大小写不敏感：realpath 根返回规范盘符大写，输入路径可能小写
            if (DIRECTORY_SEPARATOR === '\\') {
                $parent = strtolower($parent);
                $rootPath = strtolower($rootPath);
            }
            if (!str_starts_with($parent . DIRECTORY_SEPARATOR, $rootPath . DIRECTORY_SEPARATOR) && $parent !== $rootPath) {
                throw new ApiException('路径不在允许目录内：' . $path);
            }
            return $targetPath;
        }

        $targetPath = self::normalizePath($targetPath);
        $rootPath = self::normalizePath($rootPath);
        if (!$allowRoot && $targetPath === $rootPath) {
            throw new ApiException('不允许操作根目录：' . $root);
        }
        if ($targetPath !== $rootPath && strpos($targetPath . DIRECTORY_SEPARATOR, $rootPath . DIRECTORY_SEPARATOR) !== 0) {
            throw new ApiException('路径不在允许目录内：' . $path);
        }
        return $targetPath;
    }

    /** 规范化本地路径分隔符。 */
    protected static function normalizePath(string $path): string
    {
        return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    }

    /** 词法归一化 . 与 .. 段（不触盘，供尚不存在的目标路径使用；盘符/根目录处 .. 钳制在根）。 */
    protected static function resolveDots(string $path): string
    {
        $drive = '';
        if (preg_match('/^([A-Za-z]:)(.*)$/', $path, $m)) {
            $drive = $m[1];
            $path = $m[2];
        }
        $absolute = str_starts_with($path, DIRECTORY_SEPARATOR);
        $segments = [];
        foreach (explode(DIRECTORY_SEPARATOR, $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments && end($segments) !== '..') {
                    array_pop($segments);
                } elseif (!$absolute && $drive === '') {
                    $segments[] = '..';
                }
                continue;
            }
            $segments[] = $segment;
        }
        $resolved = implode(DIRECTORY_SEPARATOR, $segments);
        if ($drive !== '') {
            return $drive . DIRECTORY_SEPARATOR . $resolved;
        }
        return $absolute ? DIRECTORY_SEPARATOR . $resolved : $resolved;
    }

    /** 递归复制目录（失败即抛：静默漏拷会让备份/恢复产物残缺）。 */
    public static function copyDir(string $source, string $target, array $exclude = [], ?callable $onProgress = null): void
    {
        self::ensureDir($target);
        foreach (scandir($source) ?: [] as $item) {
            if ($onProgress !== null) {
                $onProgress();
            }
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (in_array($item, $exclude, true)) {
                continue;
            }
            $from = $source . '/' . $item;
            $to = $target . '/' . $item;
            if (is_dir($from)) {
                self::copyDir($from, $to, $exclude, $onProgress);
            } elseif (!@copy($from, $to)) {
                throw new ApiException('文件复制失败（磁盘空间不足或无权限）：' . $from);
            }
        }
    }

    /** 移动目录，跨磁盘时降级为复制。 */
    public static function moveDir(string $source, string $target): void
    {
        if (!@rename($source, $target)) {
            self::copyDir($source, $target);
            self::removeDir($source);
        }
    }

    /**
     * 递归添加目录到 zip。$exclude 为需跳过的包内相对路径，按段匹配：
     * 精确命中（如根目录 manifest.json，交由调用方另行写入覆写内容）或目录前缀命中（如 runtime 排除其下全部）。
     */
    public static function addDirToZip(ZipArchive $zip, string $source, string $prefix = '', array $exclude = [], ?callable $onProgress = null): void
    {
        foreach (scandir($source) ?: [] as $item) {
            if ($onProgress !== null) {
                $onProgress();
            }
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $source . '/' . $item;
            $localName = ltrim($prefix . '/' . $item, '/');
            if (self::isExcluded($localName, $exclude)) {
                continue;
            }
            if (is_dir($path)) {
                if (!$zip->addEmptyDir($localName)) {
                    throw new ApiException('压缩包添加目录失败：' . $localName);
                }
                self::addDirToZip($zip, $path, $localName, $exclude, $onProgress);
                continue;
            }
            if (!$zip->addFile($path, $localName)) {
                throw new ApiException('压缩包添加文件失败：' . $path);
            }
        }
    }

    /** 排除匹配：精确命中或目录前缀命中。 */
    protected static function isExcluded(string $localName, array $exclude): bool
    {
        foreach ($exclude as $ex) {
            if ($localName === $ex || str_starts_with($localName, $ex . '/')) {
                return true;
            }
        }
        return false;
    }

    /** 查找包含指定文件的目录。 */
    public static function findDirWithFile(string $root, string $fileName): ?string
    {
        if (is_file($root . '/' . $fileName)) {
            return $root;
        }
        $dirs = array_values(array_filter(glob($root . '/*') ?: [], 'is_dir'));
        foreach ($dirs as $dir) {
            if (is_file($dir . '/' . $fileName)) {
                return $dir;
            }
        }
        return null;
    }
}
