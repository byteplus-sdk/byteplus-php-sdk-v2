<?php

namespace Byteplus\Common\Auth\Providers;

use Byteplus\Common\ApiException;

/**
 * @internal
 *
 * Sentinel exception raised when an OAuth /token endpoint returns
 * HTTP 400 with {@code error: "invalid_grant"}, i.e. the refresh token was
 * rejected and the user must run {@code bp login} / {@code bp sso login}.
 *
 * This class is not part of the public credential provider API; it extends
 * {@link ApiException}, which is what callers should catch.
 */
class InvalidGrantApiException extends ApiException
{
}
