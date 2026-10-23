<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Common/autoload.php';

use Byteplus\Common\Auth\Providers\CLIConfigCredentialProvider;
use Byteplus\Common\Auth\Providers\CliTokenCacheStore;

const LOGIN_SESSION = 'trn:iam::1:user/verify';
const RAW_UNKNOWN = '"x_unknown": {"n": 12345678901234567890, "f": 1.50, "s": "a}\"b{", "l": [1, {"k": []}]}';
const RAW_BIG = '"x_big": 98765432109876543210';

function check($condition, $label)
{
    if (!$condition) {
        fwrite(STDERR, $label . " failed" . PHP_EOL);
        exit(1);
    }
}

function check_same($expected, $actual, $label)
{
    if ($expected !== $actual) {
        fwrite(STDERR, $label . " failed: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
}

function check_throws($expectedMessagePart, callable $fn, $label)
{
    try {
        $fn();
    } catch (\Exception $e) {
        if (strpos($e->getMessage(), $expectedMessagePart) !== false) {
            return;
        }
        fwrite(STDERR, $label . " failed: exception message did not contain {$expectedMessagePart}: " . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    fwrite(STDERR, $label . " failed: expected exception" . PHP_EOL);
    exit(1);
}

function private_property($object, $property)
{
    $ref = new \ReflectionObject($object);
    $prop = $ref->getProperty($property);
    $prop->setAccessible(true);
    return $prop->getValue($object);
}

function set_private($object, $property, $value)
{
    $ref = new \ReflectionObject($object);
    $prop = $ref->getProperty($property);
    $prop->setAccessible(true);
    $prop->setValue($object, $value);
}

function remove_tree($dir)
{
    if (!is_dir($dir)) {
        @unlink($dir);
        return;
    }
    @chmod($dir, 0700);
    foreach (scandir($dir) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            remove_tree($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}

function make_temp_dir($prefix)
{
    $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(openssl_random_pseudo_bytes(6));
    mkdir($dir, 0700, true);
    return realpath($dir);
}

class MockServer
{
    public $baseUrl;
    public $stateDir;
    private $process;

    public function start()
    {
        $this->stateDir = make_temp_dir('cli_token_state_');
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $parts = explode(':', $name);
        $port = (int) end($parts);
        $router = __DIR__ . '/fixtures/cli_token_server.php';
        $cmd = sprintf('%s -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), $port, escapeshellarg($router));
        $env = array_merge($_ENV, ['PATH' => getenv('PATH'), 'CLI_TOKEN_STATE_DIR' => $this->stateDir]);
        $spec = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $this->process = proc_open($cmd, $spec, $pipes, __DIR__, $env);
        $this->baseUrl = 'http://127.0.0.1:' . $port;
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            if (@file_get_contents($this->baseUrl . '/health') === 'ok') {
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('mock server did not start');
    }

    public function stop()
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        remove_tree($this->stateDir);
    }

    public function reset()
    {
        foreach (scandir($this->stateDir) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->stateDir . '/' . $entry);
            }
        }
    }

    public function count($name)
    {
        $file = $this->stateDir . '/' . $name . '_count';
        return file_exists($file) ? (int) file_get_contents($file) : 0;
    }

    public function setState($name, $content)
    {
        file_put_contents($this->stateDir . '/' . $name, $content);
    }

    public function state($name)
    {
        $file = $this->stateDir . '/' . $name;
        return file_exists($file) ? file_get_contents($file) : null;
    }

    public function hook($action, $path, $content = null)
    {
        $this->setState('hook.json', json_encode(['action' => $action, 'path' => $path, 'content' => $content]));
    }
}

class LoginFixture
{
    public $dir;
    public $configPath;
    public $cachePath;
    public $cacheJson;

    public function __construct(MockServer $server, $expired = true)
    {
        $server->reset();
        $this->dir = make_temp_dir('cli_token_home_');
        $this->configPath = $this->dir . '/config.json';
        file_put_contents($this->configPath, json_encode([
            'current' => 'p',
            'profiles' => [
                'p' => ['mode' => 'console-login', 'login-session' => LOGIN_SESSION],
                'static' => ['mode' => 'ak', 'access-key' => 'static-ak', 'secret-key' => 'static-sk'],
            ],
        ]));
        $cacheDir = $this->dir . '/login/cache';
        mkdir($cacheDir, 0700, true);
        $this->cachePath = CliTokenCacheStore::loginTokenCachePath($cacheDir, LOGIN_SESSION);
        $issuedAt = gmdate('Y-m-d\TH:i:s\Z', $expired ? time() - 3600 : time());
        $this->cacheJson = "{\n"
            . '  "login_session": ' . json_encode(LOGIN_SESSION, JSON_UNESCAPED_SLASHES) . ",\n"
            . '  "access_token": {"access_key_id": "AK0", "secret_access_key": "SK0", "session_token": "ST0"},' . "\n"
            . '  "refresh_token": "RT0",' . "\n"
            . '  "id_token": "IDT",' . "\n"
            . '  "scope": "s",' . "\n"
            . '  "client_id": "c",' . "\n"
            . '  "endpoint_url": ' . json_encode($server->baseUrl, JSON_UNESCAPED_SLASHES) . ",\n"
            . '  "issued_at": "' . $issuedAt . '",' . "\n"
            . '  "expires_in": 900,' . "\n"
            . '  "token_type": "Bearer",' . "\n"
            . '  ' . RAW_UNKNOWN . ",\n"
            . '  ' . RAW_BIG . "\n"
            . "}";
        file_put_contents($this->cachePath, $this->cacheJson);
        chmod($this->cachePath, 0600);
    }

    public function cache()
    {
        clearstatcache();
        return file_exists($this->cachePath) ? file_get_contents($this->cachePath) : null;
    }

    public function decoded()
    {
        return json_decode($this->cache(), true, 512, JSON_BIGINT_AS_STRING);
    }

    public function lockExists()
    {
        clearstatcache();
        return file_exists($this->cachePath . '.lock');
    }

    public function dirEntries()
    {
        return array_values(array_diff(scandir(dirname($this->cachePath)), ['.', '..']));
    }

    public function cleanup()
    {
        remove_tree($this->dir);
    }
}

function access_key_in_cache(LoginFixture $f)
{
    $decoded = $f->decoded();
    $at = $decoded['access_token'];
    return is_array($at) ? $at['access_key_id'] : null;
}

function run_default_provider_does_not_write(MockServer $server)
{
    $f = new LoginFixture($server);
    $creds = (new CLIConfigCredentialProvider(null, $f->configPath))->getCredentials();
    check_same('AK1', $creds['AccessKeyId'], 'default provider refreshed AK');
    $creds = (new CLIConfigCredentialProvider(null, $f->configPath))->getCredentials();
    check_same('AK2', $creds['AccessKeyId'], 'second default provider refreshes again');
    check_same(2, $server->count('login'), 'default provider OAuth calls');
    check_same($f->cacheJson, $f->cache(), 'default provider leaves cache unchanged');
    check_same([basename($f->cachePath)], $f->dirEntries(), 'default provider creates no lock or temp file');
    $f->cleanup();
}

function run_refresh_persists_and_is_reused(MockServer $server)
{
    $f = new LoginFixture($server);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    $creds = $result->getCredentials();
    check_same('AK1', $creds['AccessKeyId'], 'refresh result AK');
    check_same(true, $result->isRefreshed(), 'refresh result refreshed');
    check_same(true, $result->isPersisted(), 'refresh result persisted');
    check_same(null, $result->getPersistError(), 'refresh result persist error');

    $raw = $f->cache();
    $decoded = $f->decoded();
    check_same('AK1', access_key_in_cache($f), 'access_token written as raw JSON object');
    check_same('IDT', $decoded['id_token'], 'id_token preserved');
    check_same('RT0', $decoded['refresh_token'], 'refresh_token kept when server returns none');
    check_same('s', $decoded['scope'], 'scope preserved');
    check_same(900, $decoded['expires_in'], 'expires_in updated');
    check(abs(strtotime($decoded['issued_at']) - time()) <= 5, 'issued_at updated');
    check(strpos($raw, RAW_UNKNOWN) !== false, 'unknown nested member preserved byte for byte');
    check(strpos($raw, RAW_BIG) !== false, 'large integer preserved byte for byte');
    check_same('0600', substr(sprintf('%o', fileperms($f->cachePath)), -4), 'cache permission');
    check_same([basename($f->cachePath)], $f->dirEntries(), 'no lock or temp file left');

    $creds = (new CLIConfigCredentialProvider(null, $f->configPath))->getCredentials();
    check_same('AK1', $creds['AccessKeyId'], 'new default provider reuses written token');
    $again = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    check_same(false, $again->isRefreshed(), 'refresh with valid cache does not refresh');
    check_same(false, $again->isPersisted(), 'refresh with valid cache does not persist');
    check_same(1, $server->count('login'), 'OAuth called once');
    $f->cleanup();
}

function run_refresh_token_rotation(MockServer $server)
{
    $f = new LoginFixture($server);
    $server->setState('login_refresh_token', 'RT-new');
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    check_same(true, $result->isPersisted(), 'rotation persisted');
    $decoded = $f->decoded();
    check_same('RT-new', $decoded['refresh_token'], 'refresh_token updated when returned');
    $f->cleanup();
}

function run_logout_during_refresh(MockServer $server)
{
    $f = new LoginFixture($server);
    $server->hook('delete', $f->cachePath);
    $provider = CLIConfigCredentialProvider::createPersistent(null, $f->configPath);
    $creds = $provider->getCredentials();
    check_same('AK1', $creds['AccessKeyId'], 'logout during refresh still returns credentials');
    $outcome = private_property(private_property($provider, 'delegate'), 'lastPersisted');
    check_same(false, $outcome, 'logout during refresh not persisted');
    check_same(null, $provider->getLastPersistError(), 'logout during refresh no persist error');
    check_same(null, $f->cache(), 'cache not resurrected');
    check_same([], $f->dirEntries(), 'no lock left after logout');

    set_private(private_property($provider, 'delegate'), 'expirationTime', 0);
    check_throws("bp login", function () use ($provider) {
        $provider->getCredentials();
    }, 'same provider renewal after logout');
    check_throws("bp login", function () use ($f) {
        (new CLIConfigCredentialProvider(null, $f->configPath))->getCredentials();
    }, 'new provider after logout');
    check_same(1, $server->count('login'), 'no refresh with in-memory token after logout');
    $f->cleanup();
}

function run_concurrent_update_not_overwritten(MockServer $server)
{
    $f = new LoginFixture($server);
    $other = str_replace('"RT0"', '"RT-other"', str_replace('"AK0"', '"AK-other"', $f->cacheJson));
    $server->hook('rewrite', $f->cachePath, $other);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    check_same(false, $result->isPersisted(), 'concurrent update not persisted');
    check_same(null, $result->getPersistError(), 'concurrent update no persist error');
    check_same($other, $f->cache(), 'concurrent update kept');
    check_same(false, $f->lockExists(), 'concurrent update releases lock');
    $f->cleanup();
}

function run_whitespace_only_change_still_writes(MockServer $server)
{
    $f = new LoginFixture($server);
    // Same values, different formatting: not a concurrent update.
    $compact = str_replace(["\n", '  '], '', $f->cacheJson);
    $server->hook('rewrite', $f->cachePath, $compact);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    check_same(true, $result->isPersisted(), 'reformatted cache still written back');
    check_same('AK1', access_key_in_cache($f), 'reformatted cache patched');
    check(strpos($f->cache(), RAW_BIG) !== false, 'reformatted large integer preserved');
    $f->cleanup();
}

function run_fresh_lock_skips(MockServer $server)
{
    $f = new LoginFixture($server);
    $lock = '{"token":"someone-else"}';
    file_put_contents($f->cachePath . '.lock', $lock);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    check_same('AK1', $result->getCredentials()['AccessKeyId'], 'fresh lock credentials');
    check_same(false, $result->isPersisted(), 'fresh lock not persisted');
    check_same(null, $result->getPersistError(), 'fresh lock no persist error');
    check_same($f->cacheJson, $f->cache(), 'fresh lock cache unchanged');
    check_same($lock, file_get_contents($f->cachePath . '.lock'), 'other process lock not removed');
    $f->cleanup();
}

function run_stale_lock_removed(MockServer $server)
{
    $f = new LoginFixture($server);
    file_put_contents($f->cachePath . '.lock', '{"token":"crashed"}');
    touch($f->cachePath . '.lock', time() - 60);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    check_same(true, $result->isPersisted(), 'stale lock persisted');
    check_same('AK1', access_key_in_cache($f), 'stale lock cache written');
    check_same(false, $f->lockExists(), 'stale lock removed');
    $f->cleanup();
}

function run_write_failure_only_skips(MockServer $server)
{
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        echo "skip read-only directory check as root" . PHP_EOL;
        return;
    }
    $f = new LoginFixture($server);
    chmod(dirname($f->cachePath), 0500);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
    chmod(dirname($f->cachePath), 0700);
    check_same('AK1', $result->getCredentials()['AccessKeyId'], 'read-only dir credentials usable');
    check_same(false, $result->isPersisted(), 'read-only dir not persisted');
    check($result->getPersistError() instanceof \Byteplus\Common\ApiException, 'read-only dir persist error');
    check(strpos($result->getPersistError()->getMessage(), 'could not be saved') !== false, 'read-only dir persist error message');
    check_same($f->cacheJson, $f->cache(), 'read-only dir cache unchanged');
    $f->cleanup();
}

function run_persistent_provider_renewal(MockServer $server)
{
    $f = new LoginFixture($server);
    $provider = CLIConfigCredentialProvider::createPersistent(null, $f->configPath);
    check_same('AK1', $provider->getCredentials()['AccessKeyId'], 'persistent first retrieval');
    check_same('AK1', access_key_in_cache($f), 'persistent first retrieval written');
    $delegate = private_property($provider, 'delegate');

    // Renewal while the cache is still valid re-reads disk without OAuth.
    set_private($delegate, 'expirationTime', 0);
    check_same('AK1', $provider->getCredentials()['AccessKeyId'], 'persistent renewal reuses cache');
    check_same(1, $server->count('login'), 'persistent renewal without second refresh');

    // Renewal after the cache expired refreshes and writes back again.
    $expired = str_replace(gmdate('Y-m-d'), '2000-01-01', $f->cache());
    file_put_contents($f->cachePath, $expired);
    set_private($delegate, 'expirationTime', 0);
    check_same('AK2', $provider->getCredentials()['AccessKeyId'], 'persistent renewal refreshes');
    check_same('AK2', access_key_in_cache($f), 'persistent renewal written');
    check_same(null, $provider->getLastPersistError(), 'persistent renewal no persist error');
    check_same(2, $server->count('login'), 'persistent renewal OAuth calls');
    $f->cleanup();
}

function run_non_cache_mode(MockServer $server)
{
    $f = new LoginFixture($server);
    $result = CLIConfigCredentialProvider::refreshCliCredentials('static', $f->configPath);
    check_same('static-ak', $result->getCredentials()['AccessKeyId'], 'ak mode credentials');
    check_same(false, $result->isRefreshed(), 'ak mode not refreshed');
    check_same(false, $result->isPersisted(), 'ak mode not persisted');
    $f->cleanup();
}

function run_save_and_remove_token_cache_file()
{
    $dir = make_temp_dir('cli_token_save_');
    $path = $dir . '/new/cache/x.json';
    CliTokenCacheStore::saveTokenCacheFile($path, '{"a": 1}');
    check_same('{"a": 1}', file_get_contents($path), 'save creates cache');
    check_same('0700', substr(sprintf('%o', fileperms(dirname($path))), -4), 'save creates directory 0700');
    check_same('0600', substr(sprintf('%o', fileperms($path)), -4), 'save cache permission');

    file_put_contents($path . '.lock', '{"token":"other"}');
    CliTokenCacheStore::saveTokenCacheFile($path, '{"a": 2}');
    check_same('{"a": 2}', file_get_contents($path), 'save replaces cache');
    check(!file_exists($path . '.lock'), 'save removes lock');
    check_throws('not a JSON object', function () use ($path) {
        CliTokenCacheStore::saveTokenCacheFile($path, '[1]');
    }, 'save rejects non-object');

    file_put_contents($path . '.lock', '{"token":"other"}');
    CliTokenCacheStore::removeTokenCacheFile($path);
    clearstatcache();
    check(!file_exists($path), 'remove deletes cache');
    check(!file_exists($path . '.lock'), 'remove deletes lock');
    CliTokenCacheStore::removeTokenCacheFile($path);
    remove_tree($dir);
}

function run_raw_member_parser()
{
    $json = " {\"a\\\"b\": \"x\\\\\", \"n\" : 12345678901234567890 , \"o\": {\"k\": [1, \"]\"]}, \"e\": {}, \"z\": null}\n";
    $members = CliTokenCacheStore::parseObjectMembers($json);
    check_same(['a"b', 'n', 'o', 'e', 'z'], array_keys($members), 'parser member names');
    check_same('"a\\"b"', $members['a"b']['key'], 'parser raw key');
    check_same('12345678901234567890', $members['n']['value'], 'parser raw big integer');
    check_same('{"k": [1, "]"]}', $members['o']['value'], 'parser raw nested value');
    check_same('null', $members['z']['value'], 'parser raw null');
    check_same([], CliTokenCacheStore::parseObjectMembers('{ }'), 'parser empty object');
    $rebuilt = CliTokenCacheStore::buildObject($members);
    check_same(
        json_decode($json, true, 512, JSON_BIGINT_AS_STRING),
        json_decode($rebuilt, true, 512, JSON_BIGINT_AS_STRING),
        'parser round trip'
    );
    check(CliTokenCacheStore::jsonValueEquals('{"a": [1, 2]}', '{"a":[1,2]}'), 'json equality ignores whitespace');
    check(!CliTokenCacheStore::jsonValueEquals('"x"', null), 'json equality missing value');
    check(!CliTokenCacheStore::jsonValueEquals('12345678901234567890', '12345678901234567891'), 'json equality big integers');
    check_throws('not a JSON object', function () {
        CliTokenCacheStore::parseObjectMembers('[1, 2]');
    }, 'parser rejects array');
    check_throws('not a JSON object', function () {
        CliTokenCacheStore::parseObjectMembers('{"a": }');
    }, 'parser rejects invalid JSON');
}

class SsoFixture
{
    public $dir;
    public $configPath;
    public $cachePath;
    public $cacheJson;

    public function __construct(MockServer $server)
    {
        $server->reset();
        $this->dir = make_temp_dir('cli_token_sso_');
        $this->configPath = $this->dir . '/config.json';
        file_put_contents($this->configPath, json_encode([
            'current' => 'sso',
            'profiles' => [
                'sso' => ['mode' => 'sso', 'sso-session-name' => 'my-sso', 'account-id' => '2100', 'role-name' => 'Dev'],
            ],
            'sso-session' => [
                'my-sso' => ['start-url' => 'https://example.byteplus.com/start', 'region' => 'ap-southeast-1'],
            ],
        ]));
        $cacheDir = $this->dir . '/sso/cache';
        mkdir($cacheDir, 0700, true);
        $this->cachePath = CliTokenCacheStore::ssoTokenCachePath($cacheDir, 'https://example.byteplus.com/start', 'my-sso');
        $this->cacheJson = "{\n"
            . '  "start_url": "https://example.byteplus.com/start",' . "\n"
            . '  "session_name": "my-sso",' . "\n"
            . '  "access_token": "sso-at-0",' . "\n"
            . '  "expires_at": "' . gmdate('Y-m-d\TH:i:s\Z', time() - 60) . '",' . "\n"
            . '  "refresh_token": "sso-rt-0",' . "\n"
            . '  "client_id": "cid",' . "\n"
            . '  "client_secret": "csecret",' . "\n"
            . '  "client_secret_expires_at": ' . (time() + 86400) . ",\n"
            . '  ' . RAW_BIG . "\n"
            . "}";
        file_put_contents($this->cachePath, $this->cacheJson);
        $server->setState('sso_cache_path', $this->cachePath);
    }

    public function provider(MockServer $server, $persistent)
    {
        $provider = $persistent
            ? CLIConfigCredentialProvider::createPersistent(null, $this->configPath)
            : new CLIConfigCredentialProvider(null, $this->configPath);
        $ref = new \ReflectionMethod($provider, 'loadFromConfig');
        $ref->setAccessible(true);
        $ref->invoke($provider);
        $delegate = private_property($provider, 'delegate');
        set_private($delegate, 'oauthBaseUrl', $server->baseUrl);
        set_private($delegate, 'portalBaseUrl', $server->baseUrl);
        return $provider;
    }

    public function cleanup()
    {
        remove_tree($this->dir);
    }
}

function run_login_invalid_grant(MockServer $server)
{
    $f = new LoginFixture($server);
    $server->setState('invalid_grant', '1');
    $calls = [
        'default provider' => function () use ($f) {
            (new CLIConfigCredentialProvider(null, $f->configPath))->getCredentials();
        },
        'refreshCliCredentials' => function () use ($f) {
            CLIConfigCredentialProvider::refreshCliCredentials(null, $f->configPath);
        },
    ];
    foreach ($calls as $label => $fn) {
        try {
            $fn();
            check(false, "login invalid_grant {$label} throws");
        } catch (\Byteplus\Common\ApiException $e) {
            check_same('Byteplus\\Common\\ApiException', get_class($e), "login invalid_grant {$label} exception class");
            check(strpos($e->getMessage(), "'bp login'") !== false, "login invalid_grant {$label} hint");
            check(strpos($e->getMessage(), 'invalid_grant') !== false, "login invalid_grant {$label} underlying error");
        }
    }
    check_same(2, $server->count('login'), 'login invalid_grant OAuth calls');
    check_same($f->cacheJson, $f->cache(), 'login invalid_grant leaves cache unchanged');
    check_same([basename($f->cachePath)], $f->dirEntries(), 'login invalid_grant creates no lock or temp file');
    $f->cleanup();
}

function run_sso_invalid_grant(MockServer $server)
{
    $f = new SsoFixture($server);
    $server->setState('invalid_grant', '1');
    foreach ([false, true] as $persistent) {
        $label = $persistent ? 'persistent' : 'default';
        try {
            $f->provider($server, $persistent)->getCredentials();
            check(false, "sso invalid_grant {$label} throws");
        } catch (\Byteplus\Common\ApiException $e) {
            check_same('Byteplus\\Common\\ApiException', get_class($e), "sso invalid_grant {$label} exception class");
            check(strpos($e->getMessage(), "'bp sso login'") !== false, "sso invalid_grant {$label} hint");
        }
    }
    check_same(0, $server->count('portal'), 'sso invalid_grant does not call Portal');
    check_same($f->cacheJson, file_get_contents($f->cachePath), 'sso invalid_grant leaves cache unchanged');
    check_same([basename($f->cachePath)], array_values(array_diff(scandir(dirname($f->cachePath)), ['.', '..'])), 'sso invalid_grant creates no lock');
    $f->cleanup();
}

// The pre-rename check of the write-back: the lock must still carry our token
// and the cache must be byte-identical to what was re-read under the lock.
function run_pre_rename_guard()
{
    $dir = make_temp_dir('cli_token_guard_');
    $path = $dir . '/c.json';
    $content = '{"access_token": "a"}';
    $ours = json_encode(['token' => 'tok-ours']);
    $reset = function () use ($path, $content, $ours) {
        file_put_contents($path, $content);
        file_put_contents($path . '.lock', $ours);
    };
    $reset();
    check(CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard passes when lock and cache unchanged');
    unlink($path . '.lock');
    check(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the lock was removed (login/logout)');
    $reset();
    file_put_contents($path . '.lock', json_encode(['token' => 'tok-other']));
    check(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the lock belongs to another process');
    $reset();
    unlink($path);
    check(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the cache was removed (logout)');
    $reset();
    file_put_contents($path, '{"access_token": "login"}');
    check(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the cache was rewritten (login)');
    remove_tree($dir);
}

function run_sso_default_does_not_write(MockServer $server)
{
    $f = new SsoFixture($server);
    $creds = $f->provider($server, false)->getCredentials();
    check_same('role-ak-1', $creds['AccessKeyId'], 'sso default credentials');
    check_same('sso-at-1', $server->state('portal_token'), 'sso default portal token');
    $f->provider($server, false)->getCredentials();
    check_same(2, $server->count('sso'), 'sso default refreshes every process');
    check_same($f->cacheJson, file_get_contents($f->cachePath), 'sso default leaves cache unchanged');
    check_same([basename($f->cachePath)], array_values(array_diff(scandir(dirname($f->cachePath)), ['.', '..'])), 'sso default creates no lock');
    $f->cleanup();
}

function run_sso_persists_before_portal(MockServer $server)
{
    $f = new SsoFixture($server);
    $server->setState('sso_refresh_token', 'sso-rt-1');
    $provider = $f->provider($server, true);
    $creds = $provider->getCredentials();
    check_same('role-ak-1', $creds['AccessKeyId'], 'sso persistent credentials');
    check_same(null, $provider->getLastPersistError(), 'sso persistent no persist error');
    $sawCache = json_decode($server->state('portal_saw_cache'), true);
    check_same('sso-at-1', $sawCache['access_token'], 'sso token written back before Portal call');
    $raw = file_get_contents($f->cachePath);
    $decoded = json_decode($raw, true);
    check_same('sso-at-1', $decoded['access_token'], 'sso cache access_token');
    check_same('sso-rt-1', $decoded['refresh_token'], 'sso cache refresh_token');
    check(strtotime($decoded['expires_at']) > time() + 3000, 'sso cache expires_at');
    check(strpos($raw, RAW_BIG) !== false, 'sso large integer preserved');
    check(file_exists($f->configPath) && strpos(file_get_contents($f->configPath), 'role-ak') === false, 'sso config.json not written');
    check(!file_exists($f->cachePath . '.lock'), 'sso lock released');

    $creds = $f->provider($server, false)->getCredentials();
    check_same('role-ak-2', $creds['AccessKeyId'], 'sso new provider credentials');
    check_same('sso-at-1', $server->state('portal_token'), 'sso new provider reuses OAuth token');
    check_same(1, $server->count('sso'), 'sso OAuth called once');
    check_same(2, $server->count('portal'), 'sso Portal called per provider');
    $f->cleanup();
}

putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');
putenv('BYTEPLUS_LOGIN_CACHE_DIRECTORY');
putenv('BYTEPLUS_PROFILE');

run_raw_member_parser();
run_save_and_remove_token_cache_file();
run_pre_rename_guard();

$server = new MockServer();
$server->start();
try {
    run_default_provider_does_not_write($server);
    run_refresh_persists_and_is_reused($server);
    run_refresh_token_rotation($server);
    run_logout_during_refresh($server);
    run_concurrent_update_not_overwritten($server);
    run_whitespace_only_change_still_writes($server);
    run_fresh_lock_skips($server);
    run_stale_lock_removed($server);
    run_write_failure_only_skips($server);
    run_persistent_provider_renewal($server);
    run_non_cache_mode($server);
    run_sso_default_does_not_write($server);
    run_sso_persists_before_portal($server);
    run_login_invalid_grant($server);
    run_sso_invalid_grant($server);
} finally {
    $server->stop();
}

echo "CLI token cache behavior check passed." . PHP_EOL;
