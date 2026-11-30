<?php

// Mock signin OAuth (console-login), SSO OAuth and SSO Portal endpoints for
// CliTokenCacheBehaviorCheck.php. State lives in CLI_TOKEN_STATE_DIR:
//   <name>_count     request counters (login / sso / portal)
//   hook.json        one-shot action run while handling an OAuth refresh:
//                    {"action": "delete" | "rewrite", "path": ..., "content": ...}
//   sso_refresh_token  refresh_token returned by the SSO OAuth endpoint
//   sso_cache_path   SSO cache file; its content is captured on Portal calls
//   invalid_grant    when present, both OAuth endpoints answer HTTP 400 invalid_grant

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') {
    echo 'ok';
    return;
}

$stateDir = getenv('CLI_TOKEN_STATE_DIR');

function cli_token_bump($stateDir, $name)
{
    $file = $stateDir . '/' . $name . '_count';
    $n = file_exists($file) ? (int) file_get_contents($file) : 0;
    $n++;
    file_put_contents($file, (string) $n);
    return $n;
}

function cli_token_run_hook($stateDir)
{
    $file = $stateDir . '/hook.json';
    if (!file_exists($file)) {
        return;
    }
    $hook = json_decode(file_get_contents($file), true);
    unlink($file);
    if ($hook['action'] === 'delete') {
        @unlink($hook['path']);
    } elseif ($hook['action'] === 'rewrite') {
        file_put_contents($hook['path'], $hook['content']);
    }
}

header('Content-Type: application/json');

if (($path === '/authorize/oauth/token' || $path === '/token') && file_exists($stateDir . '/invalid_grant')) {
    cli_token_bump($stateDir, $path === '/token' ? 'sso' : 'login');
    http_response_code(400);
    echo json_encode(['error' => 'invalid_grant', 'error_description' => 'refresh token revoked']);
    return;
}

if ($path === '/authorize/oauth/token') {
    $n = cli_token_bump($stateDir, 'login');
    cli_token_run_hook($stateDir);
    $response = [
        'access_token' => json_encode([
            'access_key_id' => 'AK' . $n,
            'secret_access_key' => 'SK' . $n,
            'session_token' => 'ST' . $n,
        ]),
        'expires_in' => 900,
        'token_type' => 'Bearer',
    ];
    $rtFile = $stateDir . '/login_refresh_token';
    if (file_exists($rtFile)) {
        $response['refresh_token'] = file_get_contents($rtFile);
    }
    echo json_encode($response);
    return;
}

if ($path === '/token') {
    $n = cli_token_bump($stateDir, 'sso');
    cli_token_run_hook($stateDir);
    $response = ['access_token' => 'sso-at-' . $n, 'expires_in' => 3600];
    $rtFile = $stateDir . '/sso_refresh_token';
    if (file_exists($rtFile)) {
        $response['refresh_token'] = file_get_contents($rtFile);
    }
    echo json_encode($response);
    return;
}

if ($path === '/federation/credentials') {
    $n = cli_token_bump($stateDir, 'portal');
    $token = isset($_SERVER['HTTP_X_BD_CLOUDIDENTITY_BEARER_TOKEN']) ? $_SERVER['HTTP_X_BD_CLOUDIDENTITY_BEARER_TOKEN'] : '';
    file_put_contents($stateDir . '/portal_token', $token);
    $cacheFile = $stateDir . '/sso_cache_path';
    if (file_exists($cacheFile)) {
        $cachePath = file_get_contents($cacheFile);
        file_put_contents($stateDir . '/portal_saw_cache', file_exists($cachePath) ? file_get_contents($cachePath) : '');
    }
    echo json_encode([
        'Result' => [
            'RoleCredentials' => [
                'AccessKeyId' => 'role-ak-' . $n,
                'SecretAccessKey' => 'role-sk',
                'SessionToken' => 'role-st',
                'Expiration' => time() + 3600,
            ],
        ],
    ]);
    return;
}

http_response_code(404);
echo json_encode(['error' => 'not_found']);
