<?php

namespace Byteplus\Common\Auth\Providers;

use Byteplus\Common\ApiException;

/**
 * Shared token cache protocol used by the BytePlus CLI (`bp`) and the SDKs in
 * every language for the console-login and SSO token caches.
 *
 *   - OAuth refreshes are not locked; signin / SSO refreshes do not revoke the
 *     previous refresh_token or STS credentials issued earlier, so concurrent
 *     refreshes only cost extra OAuth calls.
 *   - Write-back after an explicit refresh holds `<cache>.lock`, created
 *     atomically with fopen($lock, 'x'); the lock is released only by its
 *     owner. If the lock exists and is not older than
 *     LOCK_STALE_AFTER_SECONDS (by mtime) the write-back is skipped; an older
 *     lock is treated as stale, removed, and acquisition is retried once. Two
 *     processes removing the same stale lock may both write back, which is
 *     harmless because every write-back is a whole-file atomic replacement of
 *     valid credentials.
 *   - Under the lock the cache is re-read: a missing cache (after logout) is
 *     not recreated, and a cache whose baseline fields changed (refreshed by
 *     another process or re-login) is left untouched.
 *   - The write-back patches only the refreshed top-level members of the
 *     latest JSON on disk and keeps the raw text of every other member, so
 *     unknown fields and large integers are preserved exactly. The file is
 *     replaced through a temp file in the same directory and rename(). Any
 *     failure only skips the write-back.
 *   - login / logout take priority: they remove `<cache>.lock` first and then
 *     write or delete the cache without waiting.
 *
 * The SDK never refreshes CLI login state on its own initiative; write-back
 * only happens through {@see CLIConfigCredentialProvider::refreshCliCredentials()}
 * and {@see CLIConfigCredentialProvider::createPersistent()}.
 */
class CliTokenCacheStore
{
    const PROVIDER_NAME = 'CliTokenCacheStore';
    const LOCK_SUFFIX = '.lock';
    // Age after which a lock file is considered stale (a write-back takes milliseconds).
    const LOCK_STALE_AFTER_SECONDS = 10;
    // Upper bound for retrying rename() on Windows while the target is briefly open.
    const RENAME_RETRY_SECONDS = 1;

    /**
     * Returns the console-login cache path for $loginSession, matching the
     * `bp login` naming rule: <cacheDir>/sha1(loginSession).json.
     */
    public static function loginTokenCachePath($cacheDir, $loginSession)
    {
        return $cacheDir . DIRECTORY_SEPARATOR . sha1($loginSession) . '.json';
    }

    /**
     * Returns the SSO token cache path for ($startUrl, $sessionName), matching
     * the `bp sso login` naming rule.
     */
    public static function ssoTokenCachePath($cacheDir, $startUrl, $sessionName)
    {
        $payload = json_encode([
            'start_url' => $startUrl,
            'session_name' => $sessionName,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $cacheDir . DIRECTORY_SEPARATOR . sha1($payload) . '.json';
    }

    /**
     * Writes a complete token cache (for `bp login`-style writers). Removes the
     * cache lock first and replaces the file atomically without waiting for
     * other processes. $json must be a complete JSON object.
     *
     * @throws ApiException
     */
    public static function saveTokenCacheFile($path, $json)
    {
        if (!is_string($json) || !self::isJsonObject($json)) {
            throw new ApiException(self::PROVIDER_NAME . ": token cache data for {$path} is not a JSON object");
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to create token cache directory {$dir}" . self::lastErrorSuffix()
            );
        }
        self::removeLock($path);
        self::writeFileAtomic($path, $json);
    }

    /**
     * Deletes a token cache (for `bp logout`-style writers). Removes the cache
     * lock first; a missing cache file is treated as success.
     *
     * @throws ApiException
     */
    public static function removeTokenCacheFile($path)
    {
        self::removeLock($path);
        if (!@unlink($path)) {
            clearstatcache(true, $path);
            if (file_exists($path)) {
                throw new ApiException(
                    self::PROVIDER_NAME . ": failed to remove token cache {$path}" . self::lastErrorSuffix()
                );
            }
        }
    }

    /**
     * @internal
     *
     * Writes a refreshed token back to the cache and reports the outcome as
     * [persisted, persistError]. A held lock, a deleted cache or a cache
     * updated by another process skip the write-back with [false, null]; any
     * other failure is returned (never thrown) as an ApiException.
     *
     * @param string $path cache file path
     * @param string $baselineContent raw cache content read before the refresh
     * @param string[] $baselineKeys members that must be unchanged on disk
     * @param array $patch member name => raw JSON text
     * @param string $providerName prefix for the error message
     * @return array
     */
    public static function persistRefreshedToken($path, $baselineContent, array $baselineKeys, array $patch, $providerName)
    {
        try {
            $baseline = self::parseObjectMembers($baselineContent);
            return [self::commitRefresh($path, $baseline, $baselineKeys, $patch), null];
        } catch (\Exception $e) {
            return [false, self::persistError($path, $e, $providerName)];
        } catch (\Throwable $e) {
            return [false, self::persistError($path, $e, $providerName)];
        }
    }

    /**
     * @internal
     *
     * Holds the cache lock and applies $patch to the latest cache on disk.
     * Returns true when written, false when skipped (lock held by another
     * process, cache deleted, or a baseline member changed on disk).
     *
     * @throws ApiException
     */
    public static function commitRefresh($path, array $baseline, array $baselineKeys, array $patch)
    {
        $token = self::acquireLock($path);
        if ($token === null) {
            return false;
        }
        try {
            clearstatcache(true, $path);
            $content = @file_get_contents($path);
            if ($content === false) {
                clearstatcache(true, $path);
                if (!file_exists($path)) {
                    return false;
                }
                throw new ApiException(
                    self::PROVIDER_NAME . ": failed to reload token cache {$path}" . self::lastErrorSuffix()
                );
            }
            $current = self::parseObjectMembers($content);
            foreach ($baselineKeys as $key) {
                $before = isset($baseline[$key]) ? $baseline[$key]['value'] : null;
                $after = isset($current[$key]) ? $current[$key]['value'] : null;
                if (!self::jsonValueEquals($before, $after)) {
                    return false;
                }
            }
            foreach ($patch as $key => $rawValue) {
                if (isset($current[$key])) {
                    $current[$key]['value'] = $rawValue;
                } else {
                    $current[$key] = ['key' => self::encodeString((string) $key), 'value' => $rawValue];
                }
            }
            // login / logout may remove the lock and write or delete the cache
            // while the temp file is written: just before the rename, the lock
            // must still be ours and the cache unchanged, otherwise skip.
            return self::writeFileAtomic($path, self::buildObject($current), function () use ($path, $token, $content) {
                return CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, $token, $content);
            });
        } finally {
            self::releaseLock($path, $token);
        }
    }

    /**
     * @internal
     *
     * Splits a JSON object into its top-level members without decoding the
     * values: member name => ['key' => raw key text, 'value' => raw value text].
     * Keeping the raw text preserves unknown fields, large integers and number
     * formatting exactly when the object is written back.
     *
     * @throws ApiException
     */
    public static function parseObjectMembers($json)
    {
        if (!is_string($json) || !self::isJsonObject($json)) {
            throw new ApiException(self::PROVIDER_NAME . ': token cache is not a JSON object');
        }
        $len = strlen($json);
        $i = self::skipWhitespace($json, 0, $len);
        $i = self::skipWhitespace($json, $i + 1, $len);
        $members = [];
        if ($json[$i] === '}') {
            return $members;
        }
        while (true) {
            $i = self::skipWhitespace($json, $i, $len);
            $keyStart = $i;
            $i = self::scanString($json, $i, $len);
            $rawKey = substr($json, $keyStart, $i - $keyStart);
            $i = self::skipWhitespace($json, $i, $len);
            self::expectChar($json, $i, $len, ':');
            $i = self::skipWhitespace($json, $i + 1, $len);
            $valueStart = $i;
            $i = self::scanValue($json, $i, $len);
            $members[json_decode($rawKey)] = [
                'key' => $rawKey,
                'value' => substr($json, $valueStart, $i - $valueStart),
            ];
            $i = self::skipWhitespace($json, $i, $len);
            if ($i < $len && $json[$i] === ',') {
                $i++;
                continue;
            }
            self::expectChar($json, $i, $len, '}');
            return $members;
        }
    }

    /**
     * @internal
     *
     * Serializes members produced by parseObjectMembers() back into a JSON object.
     */
    public static function buildObject(array $members)
    {
        if (empty($members)) {
            return '{}';
        }
        $lines = [];
        foreach ($members as $member) {
            $lines[] = '  ' . $member['key'] . ': ' . $member['value'];
        }
        return "{\n" . implode(",\n", $lines) . "\n}";
    }

    /**
     * @internal
     *
     * Compares two raw JSON values semantically (whitespace-insensitive). A
     * missing value (null) only equals another missing value.
     */
    public static function jsonValueEquals($a, $b)
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        $da = json_decode($a, true, 512, JSON_BIGINT_AS_STRING);
        $errA = json_last_error();
        $db = json_decode($b, true, 512, JSON_BIGINT_AS_STRING);
        $errB = json_last_error();
        if ($errA !== JSON_ERROR_NONE || $errB !== JSON_ERROR_NONE) {
            return trim($a) === trim($b);
        }
        return $da === $db;
    }

    /**
     * @internal
     *
     * Encodes a PHP string as a raw JSON string value.
     */
    public static function encodeString($value)
    {
        return json_encode((string) $value, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @internal
     *
     * Stores a console-login access_token the same way as `bp login`: as raw
     * JSON when the value itself is valid JSON, otherwise as a JSON string.
     */
    public static function rawAccessToken($accessToken)
    {
        json_decode($accessToken);
        if (json_last_error() === JSON_ERROR_NONE && trim($accessToken) !== '') {
            return $accessToken;
        }
        return self::encodeString($accessToken);
    }

    private static function persistError($path, $e, $providerName)
    {
        return new ApiException(
            $providerName . ": refreshed token could not be saved to {$path}: " . $e->getMessage()
        );
    }

    /**
     * Creates the lock file without waiting. Returns the owner token, or null
     * when another process holds a fresh lock.
     */
    private static function acquireLock($cachePath)
    {
        $lockPath = $cachePath . self::LOCK_SUFFIX;
        $token = self::createLock($lockPath);
        if ($token !== null) {
            return $token;
        }
        clearstatcache(true, $lockPath);
        $mtime = @filemtime($lockPath);
        if ($mtime !== false && time() - $mtime <= self::LOCK_STALE_AFTER_SECONDS) {
            return null;
        }
        // Stale (or just released) lock: remove it and try once more; another
        // process removing it at the same time is harmless.
        @unlink($lockPath);
        return self::createLock($lockPath);
    }

    private static function createLock($lockPath)
    {
        $token = self::randomToken();
        $hostname = gethostname();
        $content = json_encode([
            'token' => $token,
            'pid' => getmypid(),
            'host' => $hostname === false ? '' : $hostname,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        self::clearLastError();
        $handle = @fopen($lockPath, 'x');
        if ($handle === false) {
            clearstatcache(true, $lockPath);
            // On Windows a lock file being deleted may briefly report access denied.
            if (file_exists($lockPath) || (self::isWindows() && stripos(self::lastErrorSuffix(), 'denied') !== false)) {
                return null;
            }
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to create token cache lock {$lockPath}" . self::lastErrorSuffix()
            );
        }
        @chmod($lockPath, 0600);
        $written = @fwrite($handle, $content);
        $closed = @fclose($handle);
        if ($written !== strlen($content) || !$closed) {
            @unlink($lockPath);
            throw new ApiException(self::PROVIDER_NAME . ": failed to write token cache lock {$lockPath}");
        }
        return $token;
    }

    // Removes the lock file only if it still carries our token.
    private static function releaseLock($cachePath, $token)
    {
        if (self::isLockOwned($cachePath, $token)) {
            @unlink($cachePath . self::LOCK_SUFFIX);
        }
    }

    // Reports whether the lock file exists and still carries our token.
    private static function isLockOwned($cachePath, $token)
    {
        $content = @file_get_contents($cachePath . self::LOCK_SUFFIX);
        if ($content === false) {
            return false;
        }
        $decoded = json_decode($content, true);
        return is_array($decoded) && isset($decoded['token']) && $decoded['token'] === $token;
    }

    /**
     * @internal used by the pre-rename check of commitRefresh().
     *
     * Reports whether the lock is still ours and the cache still holds exactly
     * $content (the bytes re-read under the lock).
     */
    public static function isLockOwnedAndCacheUnchanged($cachePath, $token, $content)
    {
        // The lock is checked last: login / logout remove it first, so this
        // keeps the window before the rename as short as possible.
        clearstatcache(true, $cachePath);
        return @file_get_contents($cachePath) === $content && self::isLockOwned($cachePath, $token);
    }

    private static function removeLock($cachePath)
    {
        @unlink($cachePath . self::LOCK_SUFFIX);
    }

    /**
     * Replaces $path through a temp file in the same directory and rename()
     * with permission 0600. The target is never deleted first, so readers
     * never observe a missing cache. When $beforeRename is given it is called
     * just before the rename; if it returns false the temp file is removed and
     * false is returned without replacing $path.
     *
     * @return bool true when $path was replaced
     * @throws ApiException
     */
    private static function writeFileAtomic($path, $data, $beforeRename = null)
    {
        $dir = dirname($path);
        $tmp = $dir . DIRECTORY_SEPARATOR . '.' . basename($path) . '.tmp-' . self::randomToken();
        self::clearLastError();
        $handle = @fopen($tmp, 'xb');
        if ($handle === false) {
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to create temp file for {$path}" . self::lastErrorSuffix()
            );
        }
        try {
            if (!self::isWindows() && !@chmod($tmp, 0600)) {
                throw new ApiException(self::PROVIDER_NAME . ": failed to set permissions on {$tmp}" . self::lastErrorSuffix());
            }
            $offset = 0;
            $length = strlen($data);
            while ($offset < $length) {
                $n = @fwrite($handle, substr($data, $offset));
                if ($n === false || $n === 0) {
                    throw new ApiException(self::PROVIDER_NAME . ": failed to write {$tmp}" . self::lastErrorSuffix());
                }
                $offset += $n;
            }
            if (!@fflush($handle)) {
                throw new ApiException(self::PROVIDER_NAME . ": failed to flush {$tmp}" . self::lastErrorSuffix());
            }
            // fsync() is available since PHP 8.1.
            if (function_exists('fsync') && !@fsync($handle)) {
                throw new ApiException(self::PROVIDER_NAME . ": failed to sync {$tmp}" . self::lastErrorSuffix());
            }
            $closed = @fclose($handle);
            $handle = null;
            if (!$closed) {
                throw new ApiException(self::PROVIDER_NAME . ": failed to close {$tmp}" . self::lastErrorSuffix());
            }
            if ($beforeRename !== null && !call_user_func($beforeRename)) {
                @unlink($tmp);
                return false;
            }
            if (!self::renameReplace($tmp, $path)) {
                throw new ApiException(self::PROVIDER_NAME . ": failed to replace {$path}" . self::lastErrorSuffix());
            }
        } catch (\Exception $e) {
            if ($handle !== null) {
                @fclose($handle);
            }
            @unlink($tmp);
            throw $e;
        }
        // rename() has taken effect; a failed directory sync only affects
        // durability on power loss and is ignored.
        self::syncDir($dir);
        return true;
    }

    private static function renameReplace($from, $to)
    {
        $deadline = microtime(true) + self::RENAME_RETRY_SECONDS;
        while (true) {
            self::clearLastError();
            if (@rename($from, $to)) {
                return true;
            }
            if (!self::isWindows() || microtime(true) >= $deadline) {
                return false;
            }
            usleep(10000);
        }
    }

    private static function syncDir($dir)
    {
        if (self::isWindows() || !function_exists('fsync')) {
            return;
        }
        $handle = @fopen($dir, 'r');
        if ($handle === false) {
            return;
        }
        @fsync($handle);
        @fclose($handle);
    }

    private static function isJsonObject($json)
    {
        $trimmed = ltrim($json, " \t\r\n");
        if ($trimmed === '' || $trimmed[0] !== '{') {
            return false;
        }
        json_decode($json, true);
        return json_last_error() === JSON_ERROR_NONE;
    }

    private static function skipWhitespace($json, $i, $len)
    {
        while ($i < $len && strpos(" \t\r\n", $json[$i]) !== false) {
            $i++;
        }
        return $i;
    }

    private static function expectChar($json, $i, $len, $char)
    {
        if ($i >= $len || $json[$i] !== $char) {
            throw new ApiException(self::PROVIDER_NAME . ": malformed token cache JSON, expected '{$char}' at offset {$i}");
        }
    }

    // Returns the offset just after the JSON string starting at $i.
    private static function scanString($json, $i, $len)
    {
        self::expectChar($json, $i, $len, '"');
        $i++;
        while ($i < $len) {
            $c = $json[$i];
            if ($c === '\\') {
                $i += 2;
            } elseif ($c === '"') {
                return $i + 1;
            } else {
                $i++;
            }
        }
        throw new ApiException(self::PROVIDER_NAME . ': malformed token cache JSON, unterminated string');
    }

    // Returns the offset just after the JSON value starting at $i.
    private static function scanValue($json, $i, $len)
    {
        if ($i >= $len) {
            throw new ApiException(self::PROVIDER_NAME . ': malformed token cache JSON, missing value');
        }
        $c = $json[$i];
        if ($c === '"') {
            return self::scanString($json, $i, $len);
        }
        if ($c === '{' || $c === '[') {
            $depth = 0;
            while ($i < $len) {
                $c = $json[$i];
                if ($c === '"') {
                    $i = self::scanString($json, $i, $len);
                    continue;
                }
                if ($c === '{' || $c === '[') {
                    $depth++;
                } elseif ($c === '}' || $c === ']') {
                    $depth--;
                    if ($depth === 0) {
                        return $i + 1;
                    }
                }
                $i++;
            }
            throw new ApiException(self::PROVIDER_NAME . ': malformed token cache JSON, unterminated value');
        }
        $start = $i;
        while ($i < $len && strpos(",}] \t\r\n", $json[$i]) === false) {
            $i++;
        }
        if ($i === $start) {
            throw new ApiException(self::PROVIDER_NAME . ": malformed token cache JSON, missing value at offset {$i}");
        }
        return $i;
    }

    private static function randomToken()
    {
        if (function_exists('random_bytes')) {
            try {
                return bin2hex(random_bytes(16));
            } catch (\Exception $e) {
                // fall through
            }
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes(16);
            if ($bytes !== false && strlen($bytes) === 16) {
                return bin2hex($bytes);
            }
        }
        return md5(uniqid((string) mt_rand(), true) . getmypid());
    }

    private static function isWindows()
    {
        return strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    }

    private static function clearLastError()
    {
        if (function_exists('error_clear_last')) {
            error_clear_last();
        }
    }

    private static function lastErrorSuffix()
    {
        $error = error_get_last();
        return is_array($error) && isset($error['message']) && $error['message'] !== ''
            ? ': ' . $error['message'] : '';
    }
}
