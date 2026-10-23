[← Overview](0-Overview.md) | Credentials[(中文)](1-Credentials-zh.md) | [Endpoint →](2-Endpoint.md)

---

## Credentials

STS uses separate retry rules for credential exchange. Rejected or expired credentials and expired requests alone do not trigger another attempt with unchanged exchange input. Transient network, HTTP status and throttling rules, and each provider's attempt budget, remain unchanged.

Default/Lazy source binding also covers customer subclasses. Each request saves chain routing state separately, without cloning the customer object; retrieval and invalidation still call its inherited or overridden methods on that object. Nested chains share leaf caches, and routing state is restored after the operation even when a customer method throws.

The SDK uses the internal `captureCredentialSource()` entry point and captures any newly selected nested source after each refresh. The existing internal `bindCredentialSource()` method retains its clone and original-class/subclass return behavior, including customer `self` return types; SDK requests do not invoke it or customer `__clone` hooks.

Source operations capture the updated source and restore shared routing state before returning the original value or propagating an exception. This also keeps refresh failures safe on PHP 5.5. If source capture itself fails, shared state is still restored and that original capture error takes precedence, preserving the native exception chain when both operations fail.

AssumeRole, OIDC and SAML share response diagnostics and validation. HTTP errors and HTTP200 TOP/root business errors retain the real status, business code, message, RequestId and an independent body snapshot. `Result.Credentials` must be an object with nonempty string AK, SK and SessionToken. Supplied `CurrentTime`, `Expiration` and `ExpiredTime` must be valid RFC3339 timestamps; validation completes before cache updates. BP built-in STS providers retain their required expiry contract, preferring Expiration and accepting ExpiredTime. Business Endpoint is not a fallback for STS Endpoint, and existing region/proxy/TLS precedence is preserved.

Built-in cached providers expose optional `invalidateCredentials()`. Default/Lazy/CLI delegate to the actual source; business requests freeze the successful Default chain source so interleaved asynchronous requests invalidate the correct provider. STS/OIDC/SAML/ECS clear memory credentials. SSO skips rejected profile STS credentials and reloads the OAuth disk snapshot without deleting the file. Console-login retains its rejected-token marker across repeated invalidation and preserves disk token rotation recovery. Custom providers need no additional methods.

The Byteplus PHP SDK supports explicit credentials and `CredentialProvider`-based automatic resolution.

### Credential Providers Overview

| Provider | Purpose | Refresh Support | Typical Scenario |
| --- | --- | --- | --- |
| Direct `Configuration` (`AK/SK` or `AK/SK/Token`) | Explicit static or temporary credentials | No | Simple server-side integration |
| `StaticCredentialProvider` | Static credentials through the provider interface | No | Custom provider chains or provider-based client setup |
| `StsProvider` | STS AssumeRole | Yes | Role-based temporary credentials |
| `OidcCredentialProvider` | STS AssumeRoleWithOIDC | Yes | OIDC federation |
| `SamlCredentialProvider` | STS AssumeRoleWithSAML | Yes | SAML federation |
| `EnvironmentVariableCredentialProvider` | Read from env vars | No | CI/CD and container env injection |
| `CLIConfigCredentialProvider` | Read from `~/.byteplus/config.json` | Depends on mode | Reuse CLI login/profile |
| `EcsRoleCredentialProvider` | Read from ECS IMDS | Yes | ECS instance role credentials |
| `CLIOrDefaultCredentialProvider` | CLI profile selected like the `bp` CLI, else the default chain | Depends on delegated provider | Tools that follow the CLI profile selection |
| `DefaultCredentialProvider` | Chain wrapper | Depends on delegated provider | No AK/SK in application code |

### AK/SK

AK/SK is a pair of permanent access keys created in the Byteplus console. The SDK signs each request to authenticate.

> ⚠️ **Notes**
>
> 1. Do not embed or expose AK/SK in client-side applications.
> 2. Use a configuration center or environment variables.
> 3. Follow least privilege principles.

**Example:**

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setAk("Your AK")
    ->setSk("Your SK")
    ->setRegion("cn-beijing")
    ->setVerifySsl(false)  # optional, default true
    ->setDebug(true)       # optional, default false
    ->setHost('open.byteplusapi.com') # optional, default open.byteplusapi.com
    ->setSchema('https');  # optional, default https

$apiInstance = new \Byteplus\Vpc\Api\VPCApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);

$body = new \Byteplus\Vpc\Model\CreateVpcRequest();
$body->setClientToken("token-123456789")
    ->setCidrBlock("192.168.0.0/16")
    ->setDnsServers(array("10.0.0.1", "10.1.1.2"));

try {
    $result = $apiInstance->createVpc($body);
    $responseMetaData = $result->offsetGet('ResponseMetadata');
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

?>
```

### STS Token

STS (Security Token Service) provides temporary credentials (temporary AK/SK and Token).

> ⚠️ **Notes**
>
> 1. Least privilege.
> 2. Use a reasonable TTL. Shorter is safer; avoid exceeding 1 hour.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setAk('Your AK')
    ->setSk('Your SK')
    ->setSessionToken('Your session token')
    ->setRegion("cn-beijing");

$apiInstance = new \Byteplus\Vpc\Api\VPCApi(
    new \GuzzleHttp\Client(),
    $config
);

$body = new \Byteplus\Vpc\Model\CreateVpcRequest();
$body->setClientToken("token-123456789")
    ->setCidrBlock("192.168.0.0/16")
    ->setDnsServers(array("10.0.0.1", "10.1.1.2"));

try {
    $result = $apiInstance->createVpc($body);
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

?>
```

### Static Credential Provider

Direct `setAk()` / `setSk()` remains the simplest path. Use `StaticCredentialProvider` when your code expects a `CredentialProvider`.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Byteplus\Common\Auth\Providers\StaticCredentialProvider(
            "Your AK",
            "Your SK",
            "Your session token" // optional
        )
    );
```

### AssumeRole

AssumeRole provides dynamic credentials. `StsProvider::getCredentials()` validates and caches returned credentials, preferring `Expiration` and accepting `ExpiredTime`, then refreshes 60 seconds before expiry. AK, SK and SessionToken must be nonempty strings, supplied timestamps must be valid, and malformed `ResponseMetadata.Error` is rejected. The default endpoint and signing region are `sts.ap-southeast-1.byteplusapi.com` and `ap-southeast-1`.

For `StsProvider`, retryable HTTP statuses are exactly `429/500/502/503/504`;
other HTTP statuses, including `501/505/599`, do not trigger status-based retries.
Transient network exceptions without a response can also be retried; cancellation and TLS failures stop.
OIDC/SAML form STS retains HTTP429 and all 5xx retries, with its original total-attempt semantics.

> ⚠️ **Notes**
>
> 1. Least privilege.
> 2. Choose a reasonable TTL; maximum is 12 hours.
> 3. Use fine-grained roles and policies.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$sts = new \Byteplus\Common\Auth\Providers\StsProvider(
    "Your ak", // required
    "Your sk", // required
    "Your role name",  // required
    "Your account id", // required
    "ap-southeast-1", // optional; default ap-southeast-1
    "3600", // optional
    "https", // optional
    "sts.ap-southeast-1.byteplusapi.com", // optional; default shown
    '{"Statement":[{"Effect":"Allow","Action":["vpc:CreateVpc"],"Resource":["*"],"Condition":{"StringEquals":{"byteplus:RequestedRegion":["cn-beijing"]}}}]}' // optional
);

// Optional: tune transport and retry settings. maxRetries means extra retries.
// $sts->setConnectTimeout(5)
//     ->setReadTimeout(30)
//     ->setMaxRetries(3)
//     ->setRetryInterval(1);

// Optional: reach STS through a forward proxy and/or customize TLS trust.
// $sts->setProxyUrl('http://user:pass@10.0.0.1:8080') // forward proxy, scheme://[user:password@]host:port; Basic auth; empty falls back to Configuration, then proxy environment variables
//     ->setCaFile('/path/to/ca.pem')                  // custom CA bundle (PEM) to verify the STS server certificate; empty uses the system trust store
//     ->setInsecureSkipVerify(false);                 // set true to skip STS TLS verification (debugging only, never in production)

try {
    $result = $sts->getCredentials();
    print_r($result);
} catch (Exception $e) {
    echo 'Exception: ', $e->getMessage(), PHP_EOL;
}

?>
```

### OIDC Credential Provider

`OidcCredentialProvider` obtains temporary credentials via STS AssumeRoleWithOIDC, caches them and refreshes 60 seconds before expiry. The expiry prefers the `Expiration` returned by STS and falls back to `ExpiredTime`; responses without a valid server-side expiry are rejected.

Supported OIDC env vars:

- `BYTEPLUS_OIDC_ROLE_TRN`
- `BYTEPLUS_OIDC_TOKEN_FILE`
- `BYTEPLUS_OIDC_ROLE_SESSION_NAME`
- `BYTEPLUS_OIDC_ROLE_POLICY`
- `BYTEPLUS_OIDC_STS_ENDPOINT`

You can either construct the provider explicitly, or build it from environment variables with `OidcCredentialProvider::fromEnvironment()`.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = new \Byteplus\Common\Auth\Providers\OidcCredentialProvider(
    "trn:iam::1234567890:role/oidc-role",   // roleTrn (required)
    "/var/run/secrets/oidc/token",           // oidcTokenFile (required)
    "credentials-php-demo",                  // roleSessionName (optional)
    null,                                    // rolePolicy (optional)
    "sts.ap-southeast-1.byteplusapi.com" // stsEndpoint (optional; default shown)
);

// Optional: tune retry and transport settings via fluent setters
// $provider->setSchema('https')       // 'http' or 'https', default 'https'
//          ->setMaxRetries(3)          // total attempts including the first, minimum 1
//          ->setRetryInterval(1);      // seconds between retries, default 1

// Optional: reach STS through a forward proxy and/or customize TLS trust.
// $provider->setProxyUrl('http://user:pass@10.0.0.1:8080') // forward proxy; empty falls back to Configuration, then proxy environment variables
//          ->setCaFile('/path/to/ca.pem')                  // custom CA bundle (PEM); empty uses the system trust store
//          ->setInsecureSkipVerify(false);                 // set true to skip STS TLS verification (debugging only)

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

Environment-based example:

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

putenv("BYTEPLUS_OIDC_ROLE_TRN=trn:iam::1234567890:role/oidc-role");
putenv("BYTEPLUS_OIDC_TOKEN_FILE=/var/run/secrets/oidc/token");

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        \Byteplus\Common\Auth\Providers\OidcCredentialProvider::fromEnvironment()
    );
```

### SAML Credential Provider

`SamlCredentialProvider` exchanges a SAML 2.0 assertion (returned by your IdP) for temporary STS credentials via `AssumeRoleWithSAML`. The request includes a generated `RoleSessionName`; credentials are cached and refreshed 60 seconds before the server-provided `Expiration` or `ExpiredTime`.

> ⚠️ **Notes**
>
> 1. Least privilege.
> 2. Reasonable TTL; recommended ≤ 1 hour.
> 3. `samlAssertion` is the base64-encoded SAML Response returned by your IdP.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = new \Byteplus\Common\Auth\Providers\SamlCredentialProvider(
    "YourRoleName",                            // roleName (required)
    "1234567890",                              // account id (required)
    "MyIdp",                                   // SAML provider name (required)
    "BASE64_ENCODED_SAML_RESPONSE_FROM_IDP",   // SAML assertion (required)
    null,                                      // role policy (optional)
    "sts.ap-southeast-1.byteplusapi.com"   // sts endpoint (optional; default shown)
);

// Optional: tune retry and transport settings via fluent setters
// $provider->setSchema('https')       // 'http' or 'https', default 'https'
//          ->setMaxRetries(3)          // total attempts including the first, minimum 1
//          ->setRetryInterval(1);      // seconds between retries, default 1

// Optional: reach STS through a forward proxy and/or customize TLS trust.
// $provider->setProxyUrl('http://user:pass@10.0.0.1:8080') // forward proxy; empty falls back to Configuration, then proxy environment variables
//          ->setCaFile('/path/to/ca.pem')                  // custom CA bundle (PEM); empty uses the system trust store
//          ->setInsecureSkipVerify(false);                 // set true to skip STS TLS verification (debugging only)

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### STS Proxy and TLS (AssumeRole / OIDC / SAML)

`StsProvider`, `OidcCredentialProvider` and `SamlCredentialProvider` share three
optional fluent setters that control how the SDK reaches the STS endpoint. They
are useful when the client sits behind a corporate forward proxy, or when the
proxy performs TLS interception with a private CA.

When one of these providers is installed directly on `Configuration`, the existing
`setProxy()`, `setHttpProxy()` and `setHttpsProxy()` settings are also used for
the STS credential request. The priority is: provider `setProxyUrl()` >
`Configuration::setProxy()` > the HTTP/HTTPS proxy settings > standard proxy
environment variables. This fallback applies to the proxy only; the provider TLS
settings remain independent from the business API TLS settings.

Proxy empty-value behavior matches business API requests. An empty provider
`setProxyUrl()` value does not override Configuration. An effective Configuration
proxy of `null` leaves Guzzle's `proxy` option unset, so environment variables may
apply; `''` explicitly disables proxying. Proxy maps are passed through unchanged:
an empty map or a map that omits the request scheme may fall back to the
corresponding environment variable. An empty string `''` for a scheme (for example,
`['https' => '']`) disables its proxy. A `null` scheme value (for example,
`['https' => null]`) is treated as unset and may fall back to that scheme's
environment proxy.

| Setter | Purpose | Default |
| --- | --- | --- |
| `setProxyUrl($url)` | Forward proxy in the form `scheme://[user:password@]host:port`. Proxy credentials are sent with Basic auth; percent-encode special characters in the username or password as required by RFC 3986. When empty, the SDK falls back to the `Configuration` proxy and then standard `HTTP_PROXY` / `HTTPS_PROXY` / `NO_PROXY` environment variables (handled by Guzzle/curl). | unset (Configuration/env fallback) |
| `setCaFile($path)` | Path to a custom CA bundle (PEM) used to verify the STS server certificate. Use it when the STS/proxy certificate is signed by a private CA that is not in the system trust store. | unset (system trust store) |
| `setInsecureSkipVerify($bool)` | When `true`, skips STS TLS certificate and hostname verification. | `false` |

> ⚠️ **Notes**
>
> 1. `setInsecureSkipVerify(true)` disables certificate validation and exposes the
>    connection to man-in-the-middle attacks. Use it only for debugging; in
>    production trust a private CA via `setCaFile()` instead.
> 2. `setInsecureSkipVerify(true)` takes precedence over `setCaFile()`.
>    If both are set, the CA file must still exist and be readable.
> 3. An invalid provider proxy URL or an unreadable CA file raises an
>    `InvalidArgumentException` when credentials are fetched.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

// Example: AssumeRole through an HTTPS-intercepting corporate proxy that uses a
// private CA. Works the same way on OidcCredentialProvider / SamlCredentialProvider.
$sts = new \Byteplus\Common\Auth\Providers\StsProvider(
    "Your ak",
    "Your sk",
    "Your role name",
    "Your account id",
    "ap-southeast-1"
);
$sts->setProxyUrl('http://user:pass@10.0.0.1:8080')
    ->setCaFile('/etc/pki/corp-ca.pem');
    // ->setInsecureSkipVerify(true); // debugging only

$result = $sts->getCredentials();
print_r($result);
```

### Environment Variable Credential Provider

`EnvironmentVariableCredentialProvider` reads credentials from:

- `BYTEPLUS_ACCESSKEY` / `BYTEPLUS_ACCESS_KEY`
- `BYTEPLUS_SECRETKEY` / `BYTEPLUS_SECRET_KEY`
- `BYTEPLUS_SESSION_TOKEN` (optional)

For Access Key / Secret Key, either the concatenated (`ACCESSKEY`) or underscore-separated (`ACCESS_KEY`) name is accepted; the concatenated form takes priority when both are set.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

putenv("BYTEPLUS_ACCESS_KEY=YourAK");
putenv("BYTEPLUS_SECRET_KEY=YourSK");

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Byteplus\Common\Auth\Providers\EnvironmentVariableCredentialProvider()
    );
```

### CLI Config Credential Provider

`CLIConfigCredentialProvider` reads `~/.byteplus/config.json` by default.

- Config path priority: constructor `configPath` > `BYTEPLUS_CLI_CONFIG_FILE` > `~/.byteplus/config.json`
- Profile priority: constructor `profileName` > `BYTEPLUS_PROFILE` > `current` in config > `default`

Supported profile modes:

- `ak` or empty (also accepts `session-token` for static STS credentials)
- `ramrolearn` (delegates to `StsProvider`; supports `access-key`, `secret-key`, `role-name`, `account-id`, and optional `region`)
- `oidc` (delegates to `OidcCredentialProvider`)
- `ecsrole` (delegates to `EcsRoleCredentialProvider`)
- `sso` (reads STS credentials from the CLI sso cache; when expired the SDK refreshes the access token via OAuth in memory by default, `refreshCliCredentials()` refreshes and writes back to the cache; delegates to `SsoCredentialProvider`)
- `console-login` (reads STS credentials from the CLI console-login cache; when expired the SDK refreshes via OAuth `refresh_token` in memory by default, `refreshCliCredentials()` refreshes and writes back to the cache; delegates to `ConsoleLoginCredentialProvider`)

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Byteplus\Common\Auth\Providers\CLIConfigCredentialProvider(
            "prod",
            getenv("HOME") . "/.byteplus/config.json"
        )
    );
```

#### Runtime Refresh Behavior (sso / console-login)

For `sso` and `console-login` modes the SDK offers two ways to refresh:

- **Default (`new CLIConfigCredentialProvider(...)` / `DefaultCredentialProvider`):
  in-memory refresh only.** Whenever a renewal is needed the SDK re-reads
  `~/.byteplus/login/cache/*.json` (console-login, or
  `BYTEPLUS_LOGIN_CACHE_DIRECTORY`) or `~/.byteplus/sso/cache/*.json` (SSO). If
  the cached `access_token` is not within its expiry buffer (60 seconds) it is
  used as is; otherwise the SDK exchanges the cached `refresh_token` at the
  OAuth endpoint and keeps the result in memory without writing any file (not
  even a lock file). SSO then calls the Portal `GetRoleCredentials` API for the
  STS triple. The same provider object reuses its in-memory credentials while
  they are valid.
- **Explicit refresh (`CLIConfigCredentialProvider::refreshCliCredentials()`):
  refresh and write back.** Intended for command-line tools and scripts that
  reuse CLI credentials: call it at the start of each command. When the
  `access_token` has expired it is renewed and written back to the cache, so
  later processes (including the default mode) reuse it instead of refreshing
  again. The returned `CliRefreshResult` provides `getCredentials()`,
  `isRefreshed()`, `isPersisted()` and `getPersistError()`. Other modes return
  their credentials with `isRefreshed()` set to `false`.

The explicit refresh follows the shared cache protocol used by `bp` and the
SDKs in every language (see
[`CliTokenCacheStore.php`](../src/Common/Auth/Providers/CliTokenCacheStore.php)):

- OAuth refreshes are not locked. The write-back holds `<cache file>.lock`
  (created atomically with `fopen($lock, 'x')`; only the owner removes it). If
  the lock exists the write-back is skipped without waiting; a lock file older
  than 10 seconds (by modification time) is treated as stale, removed, and
  acquisition is retried once. The cache is re-read under the lock.
- A deleted cache (`bp logout` / `bp sso logout`) is not recreated, and a cache
  already updated by another process is left untouched. In both cases
  `isPersisted()` is `false` and `getPersistError()` is `null`.
- The write is based on the latest content on disk and replaces only the
  refreshed top-level fields; all other fields (including unknown fields and
  large integers) keep their original JSON text. The file is replaced
  atomically via a temp file in the same directory (permission `0600`,
  `fsync` on PHP 8.1+) and `rename`, so concurrent writers never corrupt it.
- Right before the rename, the write-back re-checks that the lock is still
  owned by this process and that the cache is byte-identical to the copy
  re-read under the lock; otherwise it skips the write-back (credentials are
  still returned). This narrows, but cannot fully close, the window against a
  concurrent login / logout: in rare timing, a cache may reappear once after
  logout, or one new login may be overwritten; simply run `bp logout` /
  `bp login` again.
- console-login writes `access_token`, `issued_at` and `expires_in`;
  `refresh_token` / `token_type` / `id_token` / `scope` are only updated when
  the server returns a non-empty value. SSO writes `access_token` and
  `expires_at` (`refresh_token` only when returned) before calling the Portal.
- If the write-back fails (read-only directory, disk full, ...),
  `getPersistError()` reports the cause; the returned credentials are still
  valid, the cache file is left unchanged, and the next process refreshes
  again. Write-back failures are never thrown.
- For long-lived credential objects, use
  `CLIConfigCredentialProvider::createPersistent($profileName, $configPath)`:
  the first retrieval and later renewals are written back, and
  `getLastPersistError()` reports the latest write-back failure.
- The SDK never writes `config.json`; SSO role STS credentials stay in memory.
- For CLI-style callers, `CliTokenCacheStore::saveTokenCacheFile($path, $json)` /
  `CliTokenCacheStore::removeTokenCacheFile($path)` implement login / logout: they
  remove the lock file first and then write or delete the cache without waiting.

Behavior common to both modes:

- **Logout**: once the cache is deleted, the SDK no longer renews with the
  in-memory `refresh_token`; STS credentials already obtained remain usable
  until they expire.
- **Refresh-token rejection**: on `invalid_grant` the SDK raises an error
  instructing the user to run `bp login` (console-login) or `bp sso login`
  (SSO). Every error path that requires re-authentication contains
  `'bp login'` or `'bp sso login'`.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

use Byteplus\Common\Auth\Providers\CLIConfigCredentialProvider;

// default config file; profile: BYTEPLUS_PROFILE > `current` in config > `default`
$result = CLIConfigCredentialProvider::refreshCliCredentials();
if ($result->getPersistError() !== null) {
    // credentials are usable; they just could not be written back
}
$credentials = $result->getCredentials();
echo $credentials['AccessKeyId'];
```

### CLI or Default Credential Provider

`CLIOrDefaultCredentialProvider` selects credentials the same way the `bp` CLI does for a command: a CLI profile when one is selected, otherwise the SDK default credential chain. The selection is made once, in the constructor.

1. The CLI config is read from the constructor `configPath`, else `BYTEPLUS_CLI_CONFIG_FILE`, else `~/.byteplus/config.json` (same as `CLIConfigCredentialProvider`). A missing, unreadable or malformed file (invalid JSON, or a top-level value, `current`, `profiles` or profile entry of the wrong JSON type) is treated as no config, like the CLI.
2. An explicit `profileName` (trimmed, non-empty) must exist in the config; otherwise an `ApiException` with `profile '<name>' not found in config file.` is thrown. Source: `explicit`.
3. Otherwise the profile name is `current` in the config, else `BYTEPLUS_PROFILE`, else `BYTEPLUS_CLI_PROFILE` (`current` is checked before the environment variables). If that profile exists it is used (source `current`, `env:BYTEPLUS_PROFILE` or `env:BYTEPLUS_CLI_PROFILE`); if it does not, the default credential chain is used.
4. A selected profile is resolved by `CLIConfigCredentialProvider` with the profile name passed explicitly, so credential environment variables such as `BYTEPLUS_ACCESSKEY` / `BYTEPLUS_SECRETKEY` do not override it.
5. When no profile is selected, `BYTEPLUS_DISABLE_DEFAULT_CREDENTIALS=true` (exact value) throws an `ApiException`; otherwise `DefaultCredentialProvider` is used (source `default-chain`).

`getProfileName()` returns the selected profile (`null` for the default chain), `getSource()` returns the selection source and `usesDefaultChain()` reports whether the default chain is used. `sso` / `console-login` tokens are refreshed in memory only and no file is written; use `CLIConfigCredentialProvider::refreshCliCredentials()` to refresh and write back the token cache.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

use Byteplus\Common\Auth\Providers\CLIOrDefaultCredentialProvider;

$provider = new CLIOrDefaultCredentialProvider(); // or new CLIOrDefaultCredentialProvider("prod")
// e.g. "current 'dev'" or "default-chain NULL"
echo $provider->getSource(), ' ', var_export($provider->getProfileName(), true), PHP_EOL;

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("ap-southeast-1")
    ->setCredentialProvider($provider);
```

### ECS Role Credential Provider

`EcsRoleCredentialProvider` reads temporary credentials from ECS IMDS.

- `roleName` priority: constructor arg > `BYTEPLUS_ECS_METADATA` > auto-detect from IMDS
- disable switch: `BYTEPLUS_ECS_METADATA_DISABLED=true`

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = \Byteplus\Common\Auth\Providers\EcsRoleCredentialProvider::create("your-ecs-role-name");

// Optional: tune retry and timeout settings via fluent setters
// $provider->setMaxRetries(3)            // total attempts including the first, minimum 1
//          ->setRetryInterval(1)          // seconds between retries, default 1
//          ->setConnectTimeout(1)         // seconds, default 1
//          ->setReadTimeout(1)            // seconds, default 1
//          ->setExpireBufferSeconds(300); // refresh buffer before expiry, default 300

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### Default Credential Provider

When `ak`, `sk`, and `credentialProvider` are all unset, the SDK automatically uses `DefaultCredentialProvider`. You do not need to configure the chain manually unless you want custom options.

Default chain order:

1. `EnvironmentVariableCredentialProvider`
2. `OidcCredentialProvider`
3. `CLIConfigCredentialProvider`
4. `EcsRoleCredentialProvider`

By default, `reuseLastProviderEnabled=true`, so the last successful provider is reused first on later calls.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Byteplus\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Byteplus\Common\Auth\Providers\DefaultCredentialProvider()
    );
```

---

[← Overview](0-Overview.md) | Credentials[(中文)](1-Credentials-zh.md) | [Endpoint →](2-Endpoint.md)
