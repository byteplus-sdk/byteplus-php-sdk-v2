<?php

namespace Byteplus\Common\Auth\Providers;

/**
 * Result of {@see CLIConfigCredentialProvider::refreshCliCredentials()}.
 */
class CliRefreshResult
{
    private $credentials;
    private $refreshed;
    private $persisted;
    private $persistError;

    public function __construct($credentials, $refreshed = false, $persisted = false, $persistError = null)
    {
        $this->credentials = $credentials;
        $this->refreshed = (bool) $refreshed;
        $this->persisted = (bool) $persisted;
        $this->persistError = $persistError;
    }

    /**
     * Returns the usable credentials, in the same array shape as
     * {@see Provider::getCredentials()} (AccessKeyId, SecretAccessKey,
     * SessionToken, ProviderName).
     *
     * @return array
     */
    public function getCredentials()
    {
        return $this->credentials;
    }

    /**
     * Whether an OAuth refresh was performed; false when the cached token was
     * still valid or the profile mode does not use a token cache.
     *
     * @return bool
     */
    public function isRefreshed()
    {
        return $this->refreshed;
    }

    /**
     * Whether the refreshed token was written back to the token cache.
     *
     * @return bool
     */
    public function isPersisted()
    {
        return $this->persisted;
    }

    /**
     * Why the write-back failed (read-only directory, disk full, ...). The
     * credentials are still valid; the next process refreshes again. Null when
     * the write-back succeeded or was skipped because another process holds
     * the lock, the cache was deleted (logout) or already updated by another
     * process.
     *
     * @return \Byteplus\Common\ApiException|null
     */
    public function getPersistError()
    {
        return $this->persistError;
    }
}
