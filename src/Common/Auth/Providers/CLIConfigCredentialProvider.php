<?php

namespace Byteplus\Common\Auth\Providers;

use Byteplus\Common\ApiException;

class CLIConfigCredentialProvider extends Provider
{
    const PROVIDER_NAME = 'CLIConfigCredentialProvider';

    private $profileName;
    private $configPath;
    private $cachedCredentials;
    private $delegate = null;
    // Makes console-login / SSO delegates write refreshed tokens back to the
    // shared token cache. Only set by createPersistent() / refreshCliCredentials().
    private $persistTokenCache = false;

    public function __construct($profileName = null, $configPath = null)
    {
        $this->profileName = $profileName;
        $this->configPath = $configPath;
    }

    /**
     * Returns a provider identical to `new CLIConfigCredentialProvider(...)`
     * except that console-login / SSO renewals are written back to the shared
     * token cache (see {@see CliTokenCacheStore}), for callers that keep the same
     * credential object for a long time. The first retrieval and every later
     * renewal are written back; use {@see getLastPersistError()} to inspect
     * write-back failures. The default provider only refreshes in memory.
     *
     * @param string|null $profileName same as the constructor
     * @param string|null $configPath same as the constructor
     * @return CLIConfigCredentialProvider
     */
    public static function createPersistent($profileName = null, $configPath = null)
    {
        $provider = new self($profileName, $configPath);
        $provider->persistTokenCache = true;
        return $provider;
    }

    /**
     * Resolves the credentials of a CLI profile once. For console-login and SSO
     * profiles an expired access token is refreshed with the cached
     * refresh_token and written back to the token cache following the shared
     * cache protocol, so `bp` and later processes reuse it. Other modes return
     * their credentials without touching any token cache.
     *
     * Write-back failures never fail the call; see
     * {@see CliRefreshResult::getPersistError()}.
     *
     * @param string|null $profileName same as the constructor
     * @param string|null $configPath same as the constructor
     * @return CliRefreshResult
     * @throws ApiException when no credentials can be resolved
     */
    public static function refreshCliCredentials($profileName = null, $configPath = null)
    {
        $provider = self::createPersistent($profileName, $configPath);
        $credentials = $provider->getCredentials();
        $outcome = $provider->getLastRefreshOutcome();
        return new CliRefreshResult(
            $credentials,
            $outcome['refreshed'],
            $outcome['persisted'],
            $outcome['persist_error']
        );
    }

    /**
     * Returns why the latest renewal could not be written back to the token
     * cache, or null when it succeeded, was skipped (another process holds the
     * lock, the cache was deleted or already updated), or the profile mode is
     * neither console-login nor SSO.
     *
     * @return ApiException|null
     */
    public function getLastPersistError()
    {
        $outcome = $this->getLastRefreshOutcome();
        return $outcome['persist_error'];
    }

    private function getLastRefreshOutcome()
    {
        if ($this->delegate instanceof ConsoleLoginCredentialProvider
            || $this->delegate instanceof SsoCredentialProvider) {
            return $this->delegate->getLastRefreshOutcome();
        }
        return ['refreshed' => false, 'persisted' => false, 'persist_error' => null];
    }

    public function getCredentials()
    {
        if ($this->delegate !== null) {
            return $this->delegate->getCredentials();
        }

        if ($this->cachedCredentials !== null) {
            return $this->cachedCredentials;
        }

        $loaded = $this->loadFromConfig();

        if ($this->delegate !== null) {
            return $this->delegate->getCredentials();
        }

        $this->cachedCredentials = $loaded;
        return $this->cachedCredentials;
    }

    public function invalidateCredentials()
    {
        $this->cachedCredentials = null;
        if ($this->delegate !== null && is_callable([$this->delegate, 'invalidateCredentials'])) {
            $this->delegate->invalidateCredentials();
        }
    }

    private function loadFromConfig()
    {
        $configPath = $this->resolveConfigPath();

        if (!file_exists($configPath)) {
            throw new ApiException(
                self::PROVIDER_NAME . ': config file not found: ' . $configPath
            );
        }

        $content = @file_get_contents($configPath);
        if ($content === false) {
            throw new ApiException(
                self::PROVIDER_NAME . ': failed to read config file: ' . $configPath
            );
        }

        $config = json_decode($content, true);
        if (!is_array($config)) {
            throw new ApiException(
                self::PROVIDER_NAME . ': failed to parse config JSON: ' . $configPath
            );
        }

        $profile = $this->resolveProfile($config);

        if (!isset($config['profiles']) || !is_array($config['profiles'])) {
            throw new ApiException(
                self::PROVIDER_NAME . ": 'profiles' section not found in config"
            );
        }

        if (!isset($config['profiles'][$profile])) {
            throw new ApiException(
                self::PROVIDER_NAME . ": profile '{$profile}' not found in config"
            );
        }

        $profileData = $config['profiles'][$profile];
        $mode = isset($profileData['mode']) ? $profileData['mode'] : '';

        return $this->loadByMode($mode, $profileData, $profile, $config);
    }

    private function loadByMode($mode, $profileData, $profile, $config = [])
    {
        $mode = strtolower(trim($mode));
        switch ($mode) {
            case '':
            case 'ak':
                $ak = isset($profileData['access-key']) ? trim($profileData['access-key']) : '';
                $sk = isset($profileData['secret-key']) ? trim($profileData['secret-key']) : '';
                $sessionToken = isset($profileData['session-token']) ? trim($profileData['session-token']) : '';

                if (empty($ak) || empty($sk)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": access-key and secret-key not found in profile '{$profile}'"
                    );
                }

                return [
                    'AccessKeyId' => $ak,
                    'SecretAccessKey' => $sk,
                    'SessionToken' => $sessionToken,
                    'ProviderName' => self::PROVIDER_NAME,
                ];

            // 'iamrole' is the canonical AssumeRole mode; 'ramrolearn' is the legacy name,
            // still accepted for compatibility with identical behavior.
            case 'iamrole':
            case 'ramrolearn':
                $ak = isset($profileData['access-key']) ? trim($profileData['access-key']) : '';
                $sk = isset($profileData['secret-key']) ? trim($profileData['secret-key']) : '';
                $roleName = isset($profileData['role-name']) ? trim($profileData['role-name']) : '';
                $accountId = isset($profileData['account-id']) ? trim($profileData['account-id']) : '';
                $region = isset($profileData['region']) ? trim($profileData['region']) : '';

                if (empty($ak) || empty($sk) || empty($roleName) || empty($accountId)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": access-key, secret-key, role-name, and account-id are all required for iamrole mode in profile '{$profile}'"
                    );
                }

                if ($region !== '') {
                    $this->delegate = new StsProvider($ak, $sk, $roleName, $accountId, $region);
                } else {
                    $this->delegate = new StsProvider($ak, $sk, $roleName, $accountId);
                }
                return null;

            case 'oidc':
                $oidcTokenFile = isset($profileData['oidc-token-file']) ? trim($profileData['oidc-token-file']) : '';
                $roleTrn = isset($profileData['role-trn']) ? trim($profileData['role-trn']) : '';
                $policy = isset($profileData['policy']) ? trim($profileData['policy']) : null;
                $region = isset($profileData['region']) ? trim($profileData['region']) : '';

                if (empty($oidcTokenFile) || empty($roleTrn)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": oidc-token-file and role-trn are required for OIDC mode in profile '{$profile}'"
                    );
                }

                $this->delegate = new OidcCredentialProvider(
                    $roleTrn,
                    $oidcTokenFile,
                    null,
                    $policy ?: null,
                    null,
                    OidcCredentialProvider::DEFAULT_DURATION_SECONDS,
                    OidcCredentialProvider::DEFAULT_EXPIRE_BUFFER_SECONDS,
                    $region !== '' ? $region : OidcCredentialProvider::DEFAULT_REGION
                );
                return null;

            case 'ecsrole':
                $roleName = isset($profileData['role-name']) ? trim($profileData['role-name']) : '';

                if (empty($roleName)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": role-name is required for EcsRole mode in profile '{$profile}'"
                    );
                }

                $this->delegate = EcsRoleCredentialProvider::create($roleName);
                return null;

            case 'sso':
                $cacheDir = $this->resolveSsoCacheDir();
                $sso = new SsoCredentialProvider($profileData, $profile, $config, $cacheDir);
                $this->delegate = $sso->setPersistTokenCache($this->persistTokenCache);
                return null;

            case 'console-login':
                $cacheDir = $this->resolveLoginCacheDir();
                $login = new ConsoleLoginCredentialProvider($profileData, $profile, $cacheDir);
                $this->delegate = $login->setPersistTokenCache($this->persistTokenCache);
                return null;

            default:
                throw new ApiException(
                    self::PROVIDER_NAME . ': unsupported mode: ' . $mode
                );
        }
    }

    private function resolveConfigPath()
    {
        if (!empty($this->configPath)) {
            return $this->configPath;
        }
        $envPath = getenv('BYTEPLUS_CLI_CONFIG_FILE');
        if ($envPath !== false && $envPath !== '') {
            return $envPath;
        }

        $home = $this->getHomeDir();
        return $home . DIRECTORY_SEPARATOR . '.byteplus' . DIRECTORY_SEPARATOR . 'config.json';
    }

    private function resolveProfile($config)
    {
        // Priority: constructor param > env var > "current" field in config > "default"
        if (!empty($this->profileName)) {
            return $this->profileName;
        }

        $envProfile = getenv('BYTEPLUS_PROFILE');
        if ($envProfile !== false && $envProfile !== '') {
            return $envProfile;
        }

        if (isset($config['current']) && !empty($config['current'])) {
            return $config['current'];
        }

        return 'default';
    }

    private function resolveSsoCacheDir()
    {
        $configPath = $this->resolveConfigPath();
        $configDir = dirname($configPath);
        return $configDir . DIRECTORY_SEPARATOR . 'sso' . DIRECTORY_SEPARATOR . 'cache';
    }

    private function resolveLoginCacheDir()
    {
        $envPath = getenv('BYTEPLUS_LOGIN_CACHE_DIRECTORY');
        if ($envPath !== false && $envPath !== '') {
            return $envPath;
        }

        $configPath = $this->resolveConfigPath();
        $configDir = dirname($configPath);
        return $configDir . DIRECTORY_SEPARATOR . 'login' . DIRECTORY_SEPARATOR . 'cache';
    }

    private function getHomeDir()
    {
        if (isset($_SERVER['HOME'])) {
            return $_SERVER['HOME'];
        }
        if (isset($_SERVER['HOMEDRIVE']) && isset($_SERVER['HOMEPATH'])) {
            return $_SERVER['HOMEDRIVE'] . $_SERVER['HOMEPATH'];
        }
        return getenv('HOME') ?: '';
    }
}
