<?php

namespace Byteplus\Common\Auth\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use Byteplus\Common\ApiException;
use Byteplus\Common\HeaderSelector;
use Byteplus\Common\Utils;
use Byteplus\Common\Retry\Retryer;

class StsProvider extends Provider implements StsProxyConfigurableProvider
{
    const PROVIDER_NAME = 'StsCredentialProvider';
    const DEFAULT_REGION = 'ap-southeast-1';
    const DEFAULT_ENDPOINT = 'sts.ap-southeast-1.byteplusapi.com';
    const DEFAULT_EXPIRE_BUFFER_SECONDS = 60;
    const MAX_EXPIRE_BUFFER_SECONDS = 600;

    private $ak;
    private $sk;
    private $roleName;
    private $accountId;
    private $durationSeconds;
    private $host;
    private $region;
    private $schema;
    private $policy;
    private $headerSelector;
    private $config;
    private $timeout;
    private $connectTimeout = 5;
    private $expireBufferSeconds;
    private $maxRetries;
    private $retryInterval;
    private $cachedCredentials;
    private $expirationTime;

    /** @var StsHttpConfig proxy / TLS configuration for reaching the STS endpoint */
    private $httpConfig;

    public function __construct(
        $ak,
        $sk,
        $roleName,
        $accountId,
        $region = self::DEFAULT_REGION,
        $durationSeconds = 3600,
        $schema = 'https',
        $host = self::DEFAULT_ENDPOINT,
        $policy = null,
        $selector = null,
        $timeout = 30,
        $expireBufferSeconds = self::DEFAULT_EXPIRE_BUFFER_SECONDS,
        $maxRetries = 3,
        $retryInterval = 1
    )
    {
        if ($expireBufferSeconds > self::MAX_EXPIRE_BUFFER_SECONDS) {
            throw new \InvalidArgumentException(
                'expireBufferSeconds must be less than or equal to ' . self::MAX_EXPIRE_BUFFER_SECONDS
            );
        }
        $this->ak = $ak;
        $this->sk = $sk;
        $this->roleName = $roleName;
        $this->accountId = $accountId;
        $this->durationSeconds = $durationSeconds;
        $this->host = $host;
        $this->region = $region;
        $this->schema = $schema;
        $this->policy = $policy;
        $this->headerSelector = $selector ?: new HeaderSelector();
        $this->config = \Byteplus\Common\Configuration::getDefaultConfiguration();
        $this->timeout = $timeout;
        $this->expireBufferSeconds = $expireBufferSeconds;
        $this->maxRetries = max((int) $maxRetries, 1);
        $this->retryInterval = $retryInterval;
        $this->expirationTime = null;
        $this->httpConfig = new StsHttpConfig();
    }

    /**
     * @internal Create a client-local snapshot without inheriting cached credentials.
     * @param string|array|null $proxy
     * @return static
     */
    public function bindToProxy($proxy)
    {
        $bound = clone $this;
        $bound->httpConfig = clone $this->httpConfig;
        $bound->httpConfig->setProxyFallback($proxy);
        // Only User-Agent is read from this Configuration during STS requests.
        $bound->config = clone $this->config;
        $bound->cachedCredentials = null;
        $bound->expirationTime = null;
        return $bound;
    }

    public function invalidateCredentials()
    {
        $this->cachedCredentials = null;
        $this->expirationTime = null;
    }

    public function getCredentials()
    {
        if ($this->cachedCredentials !== null
            && $this->expirationTime !== null
            && time() < $this->expirationTime - $this->expireBufferSeconds) {
            return $this->cachedCredentials;
        }

        $this->cachedCredentials = $this->assumeRole();
        return $this->cachedCredentials;
    }

    private function assumeRole()
    {
        $headers = $this->headerSelector->selectHeaders(
            ['application/json'],
            ['text/plain']
        );
        $defaultHeaders = [];
        $defaultHeaders['User-Agent'] = $this->config->getUserAgent();
        $headers = array_merge(
            $defaultHeaders,
            $headers
        );
        $queryParams = [
            'Action' => "AssumeRole",
            'Version' => '2018-01-01',
            'DurationSeconds' => $this->durationSeconds,
            'RoleSessionName' => uniqid('', true),
            'RoleTrn' => 'trn:iam::' . $this->accountId . ':role/' . $this->roleName
        ];

        if ($this->policy !== null) {
            $queryParams['Policy'] = $this->policy;
        }

        $query = '';
        ksort($queryParams);  // sort query first
        foreach ($queryParams as $k => $v) {
            $query .= rawurlencode($k) . '=' . rawurlencode($v) . '&';
        }
        $query = substr($query, 0, -1);

        $request = new Request('GET',
            $this->schema . '://' . $this->host . '/' . ($query ? "?{$query}" : ''),
            $headers, '');

        $details = $this->sendWithRetry($request);
        $credentials = StsResponse::credentials($details);
        $expiration = StsResponse::expiration($details, $credentials);
        $this->expirationTime = $expiration;

        return [
            'AccessKeyId' => $credentials['AccessKeyId'],
            'SecretAccessKey' => $credentials['SecretAccessKey'],
            'SessionToken' => $credentials['SessionToken'],
            'ProviderName' => self::PROVIDER_NAME,
        ];
    }

    public function setConnectTimeout($connectTimeout)
    {
        $this->connectTimeout = $connectTimeout;
        return $this;
    }

    public function setReadTimeout($readTimeout)
    {
        $this->timeout = $readTimeout;
        return $this;
    }

    public function setMaxRetries($maxRetries)
    {
        if ($maxRetries < 0) {
            throw new \InvalidArgumentException('maxRetries must be >= 0');
        }
        // The constructor keeps its historical total-attempt semantics; this
        // setter follows the public retry-count semantics used by other SDKs.
        $this->maxRetries = (int) $maxRetries + 1;
        return $this;
    }

    public function setRetryInterval($retryInterval)
    {
        if ($retryInterval < 0) {
            throw new \InvalidArgumentException('retryInterval must be >= 0');
        }
        $this->retryInterval = $retryInterval;
        return $this;
    }

    /**
     * Set the forward proxy used to reach the STS endpoint.
     *
     * Format: scheme://[user:password@]host:port. Proxy credentials are sent
     * with Basic auth. Leave unset to use the Configuration proxy fallback
     * when supplied, then standard proxy environment variables.
     *
     * @param string|null $proxyUrl
     * @return $this
     */
    public function setProxyUrl($proxyUrl)
    {
        $this->httpConfig->setProxyUrl($proxyUrl);
        return $this;
    }

    /**
     * @internal
     * @param string|array|null $proxy Guzzle proxy option inherited from Configuration
     * @return $this
     */
    public function setProxyFallback($proxy)
    {
        $this->httpConfig->setProxyFallback($proxy);
        return $this;
    }

    /**
     * Set a custom CA bundle (PEM) used to verify the STS server certificate.
     * Useful when a corporate proxy performs TLS interception with a private CA
     * that is not installed in the system trust store.
     *
     * @param string|null $caFile
     * @return $this
     */
    public function setCaFile($caFile)
    {
        $this->httpConfig->setCaFile($caFile);
        return $this;
    }

    /**
     * Skip STS TLS certificate and hostname verification.
     *
     * WARNING: only for debugging (self-signed certs / proxy interception).
     * Never enable in production; use setCaFile() instead.
     *
     * @param bool $insecureSkipVerify
     * @return $this
     */
    public function setInsecureSkipVerify($insecureSkipVerify)
    {
        $this->httpConfig->setInsecureSkipVerify($insecureSkipVerify);
        return $this;
    }

    private function sendWithRetry(Request $request)
    {
        $clientOptions = $this->httpConfig->applyTo([
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'http_errors' => false,
        ]);
        $client = new Client($clientOptions);
        $lastException = null;
        $retryer = new Retryer($this->maxRetries - 1, 0, 0);

        // $this->maxRetries carries total-attempt semantics here (see the
        // constructor and setMaxRetries notes), so the last attempt index is
        // maxRetries - 1.
        for ($attempt = 0; $attempt < $this->maxRetries; $attempt++) {
            try {
                $headers = Utils::signv4($this->ak, $this->sk, $this->region, 'sts',
                    '', $request->getUri()->getQuery(), 'GET', '/', $request->getHeaders());
                $signedRequest = new Request('GET', $request->getUri(), $headers, '');
                $response = $client->send($signedRequest, [
                    'timeout' => $this->timeout,
                    'connect_timeout' => $this->connectTimeout,
                    'http_errors' => false,
                ]);

                return StsResponse::read($response, $request->getUri());
            } catch (RequestException $e) {
                $lastException = ApiException::fromRequestException($e);
            } catch (TransferException $e) {
                $lastException = ApiException::fromTransferError("[{$e->getCode()}] {$e->getMessage()}", $e->getCode(), null, null, $e);
            } catch (ApiException $e) {
                $lastException = $e;
            }
            if (!$retryer->shouldRetrySts(null, $attempt, $lastException)) {
                throw $lastException;
            }

            if ($attempt < $this->maxRetries - 1 && $this->retryInterval > 0) {
                sleep($this->retryInterval);
            }
        }

        throw $lastException;
    }

}

?>
