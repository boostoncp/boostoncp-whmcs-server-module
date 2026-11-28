<?php
/**
 * BoostonCP WHMCS Server Module
 * Version: 1.6.8 (Stable)
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use Illuminate\Database\Capsule\Manager as Capsule;

function boostoncp_MetaData() {
    return array(
        'DisplayName' => 'BoostonCP',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'ServiceSingleSignOn' => true,
        'AdminSingleSignOn' => true,
        'ListAccountsSupported' => true,
    );
}

function boostoncp_ConfigOptions($params) {
    $packages = array("" => "-- Select Package --");
    $host = $params['serverhostname'] ? $params['serverhostname'] : $params['serverip'];
    $apiKey = $params['serveraccesshash'];

    if (empty($host) || empty($apiKey)) {
        try {
            $serverId = 0;
            if (isset($_REQUEST['servergroup']) && $_REQUEST['servergroup'] > 0) {
                $serverRel = Capsule::table('tblservergroupsrel')->where('groupid', $_REQUEST['servergroup'])->first();
                if ($serverRel) $serverId = $serverRel->serverid;
            } elseif (isset($_REQUEST['server']) && $_REQUEST['server'] > 0) {
                $serverId = $_REQUEST['server'];
            }
            if ($serverId > 0) {
                $server = Capsule::table('tblservers')->where('id', $serverId)->first();
                if ($server) {
                    $params['serverip'] = $server->ipaddress;
                    $params['serverhostname'] = $server->hostname;
                    $params['serverport'] = $server->port ?? '';
                    $params['serveraccesshash'] = $server->accesshash;
                    $params['serversecure'] = $server->secure;
                }
            }
        } catch (\Exception $e) { } // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedDuringDeprecationAnalysis
    }

    $result = boostoncp_call_api($params, 'list_packages');
    if (isset($result['status']) && $result['status'] === 'success' && is_array($result['packages'])) {
        foreach ($result['packages'] as $pkg) {
            $packages[$pkg['id']] = $pkg['name'];
        }
    }

    return array(
        "package_id" => array(
            "FriendlyName" => "BoostonCP Package",
            "Type" => "dropdown",
            "Options" => $packages,
            "Description" => "Select the BoostonCP hosting plan.",
        ),
        "client_template" => array(
            "FriendlyName" => "Client Area Design",
            "Type" => "dropdown",
            "Options" => array(
                "premium_blue_design" => "Premium Blue (Modern - Default)",
                "original_design" => "BoostonCP (Original)",
                "alien_neon_design" => "Interstellar (Alien Neon)",
            ),
            "Default" => "premium_blue_design",
            "Description" => "Choose the look of the client dashboard.",
        ),
    );
}

function boostoncp_execute_curl($url, $postData, $apiKey, $verifySsl) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

    if ($verifySsl) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    } else {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_USERAGENT, 'BoostonCP-API');
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'X-Booston-API-Key: ' . $apiKey,
        'Accept: application/json',
    ));

    if (!empty($postData)) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    }

    $rawResponse = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $redirectUrl = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    $headers = '';
    $body = '';
    if ($rawResponse !== false) {
        $headers = substr($rawResponse, 0, $headerSize);
        $body = substr($rawResponse, $headerSize);
        if ($redirectUrl === '' && preg_match('/^Location:\s*(.+)$/im', $headers, $m)) {
            $redirectUrl = trim($m[1]);
        }
    }

    return array(
        'errno' => $errno,
        'error' => $error,
        'http_code' => $httpCode,
        'redirect_url' => $redirectUrl,
        'body' => $body,
    );
}

function boostoncp_call_api($params, $action, $postData = array()) {
    $serverHost = trim((string)($params['serverhostname'] ?? ''));
    $serverIp = trim((string)($params['serverip'] ?? ''));
    $host = $serverHost !== '' ? $serverHost : $serverIp;
    $port = !empty($params['serverport']) ? trim((string)$params['serverport']) : '2087';

    // Parse custom port from hostname or IPv4:port if specified (e.g. 1.2.3.4:8087)
    if (substr_count($host, ':') === 1) {
        $parts = explode(':', $host);
        $host = trim($parts[0]);
        $port = trim($parts[1]);
    }

    $protocol = 'https';
    if (isset($params['serversecure']) && ($params['serversecure'] === 'off' || $params['serversecure'] === false || $params['serversecure'] === 0 || $params['serversecure'] === '0')) {
        // Panel ports 2087/2083/2085 strictly speak HTTPS in Nginx (HTTP triggers 497 -> 302 dropping POST)
        if (!in_array((string)$port, array('2087', '2083', '2085'), true)) {
            $protocol = 'http';
        }
    }

    $apiKey = trim((string)($params['serveraccesshash'] ?? ''));
    if ($host === '') return array('status' => 'error', 'message' => 'Missing Server Host/IP');
    if ($apiKey === '') return array('status' => 'error', 'message' => 'Missing API Key');

    $buildUrl = function ($proto, $targetHost, $targetPort) use ($action, $apiKey) {
        return "$proto://$targetHost:$targetPort/api/whmcs.php?action=" . urlencode((string)$action) . "&api_key=" . urlencode($apiKey);
    };

    $url = $buildUrl($protocol, $host, $port);
    $verifySsl = ($protocol === 'https') && !filter_var($host, FILTER_VALIDATE_IP);
    $res = boostoncp_execute_curl($url, $postData, $apiKey, $verifySsl);

    // Follow 301/302/307/308 redirects (e.g. HTTP -> HTTPS 497) while preserving POST method/body
    if ($res['errno'] === 0 && $res['http_code'] >= 300 && $res['http_code'] < 400 && $res['redirect_url'] !== '') {
        $redirHost = (string)parse_url($res['redirect_url'], PHP_URL_HOST);
        $redirVerify = (strpos($res['redirect_url'], 'https://') === 0) && $redirHost !== '' && !filter_var($redirHost, FILTER_VALIDATE_IP);
        $url = $res['redirect_url'];
        $res = boostoncp_execute_curl($url, $postData, $apiKey, $redirVerify);
        if ($res['errno'] !== 0 && $redirVerify && in_array($res['errno'], array(35, 51, 58, 60, 77, 83), true)) {
            $res = boostoncp_execute_curl($url, $postData, $apiKey, false);
        }
    }

    // Fallback when hostname has a self-signed / IP-bound SSL cert on panel port 2087
    if ($res['errno'] !== 0 && $verifySsl && in_array($res['errno'], array(35, 51, 58, 60, 77, 83), true)) {
        $res = boostoncp_execute_curl($url, $postData, $apiKey, false);
    }

    // Fallback to server IP if auto-filled hostname fails DNS resolution
    if ($res['errno'] === 6 && $serverIp !== '' && $host !== $serverIp) {
        $url = $buildUrl('https', $serverIp, $port);
        $res = boostoncp_execute_curl($url, $postData, $apiKey, false);
    }

    $decoded = ($res['errno'] === 0) ? json_decode($res['body'], true) : null;

    if (function_exists('logModuleCall')) {
        $maskedUrl = preg_replace('/(api_key=)[^&]+/', '$1***', $url);
        logModuleCall(
            'boostoncp',
            (string)$action,
            array('url' => $maskedUrl, 'post' => $postData),
            $res['error'] ? ('CURL(' . $res['errno'] . '): ' . $res['error']) : $res['body'],
            $decoded,
            array($apiKey)
        );
    }

    if ($res['errno'] !== 0) {
        return array('status' => 'error', 'message' => 'CURL Error: ' . $res['error']);
    }
    if (is_array($decoded)) {
        return $decoded;
    }

    return array('status' => 'error', 'message' => 'Invalid Response (HTTP ' . $res['http_code'] . ')');
}

function boostoncp_TestConnection($params) {
    $result = boostoncp_call_api($params, 'test');
    if (isset($result['status']) && $result['status'] === 'success') {
        $msg = "CONNECTION SUCCESSFUL!\n";
        $msg .= "HOSTNAME: " . ($result['hostname'] ?? '') . "\n";
        
        $serverIp = $params['serverip'] ? $params['serverip'] : ($params['serverhostname'] ? gethostbyname($params['serverhostname']) : '');
        $msg .= "IP: " . $serverIp . "\n";
        
        $ns1 = $result['nameservers'][0] ?? '';
        $ns2 = $result['nameservers'][1] ?? '';
        
        $ns1ip = '';
        $ns2ip = '';
        
        if (!empty($ns1)) {
            $msg .= "NS1: " . $ns1 . "\n";
            $resolvedIp = gethostbyname($ns1);
            if ($resolvedIp !== $ns1 && filter_var($resolvedIp, FILTER_VALIDATE_IP)) {
                $ns1ip = $resolvedIp;
            }
            $msg .= "NS1IP: " . $ns1ip . "\n";
        }
        if (!empty($ns2)) {
            $msg .= "NS2: " . $ns2 . "\n";
            $resolvedIp = gethostbyname($ns2);
            if ($resolvedIp !== $ns2 && filter_var($resolvedIp, FILTER_VALIDATE_IP)) {
                $ns2ip = $resolvedIp;
            }
            $msg .= "NS2IP: " . $ns2ip . "\n";
        }
        
        return array(
            'success' => true,
            'message' => $msg,
            'hostname' => $result['hostname'] ?? '',
            'ipaddress' => $serverIp,
            'ns1' => $ns1,
            'ns1ip' => $ns1ip,
            'ns2' => $ns2,
            'ns2ip' => $ns2ip,
        );
    }
    return array('error' => $result['message'] ?? 'Connection failed');
}

function boostoncp_sync_empty_username($params, $result) {
    if (empty($params['username']) && !empty($result['username']) && !empty($params['serviceid'])) {
        try {
            Capsule::table('tblhosting')
                ->where('id', (int)$params['serviceid'])
                ->where(function ($q) {
                    $q->whereNull('username')->orWhere('username', '');
                })
                ->update(array('username' => $result['username']));
        } catch (\Exception $e) {}
    }
}

function boostoncp_CreateAccount($params) {
    $postData = array(
        'username' => trim((string)($params['username'] ?? '')),
        'password' => $params['password'] ?? '',
        'email' => $params['clientsdetails']['email'] ?? '',
        'domain' => trim((string)($params['domain'] ?? '')),
        'package_id' => $params['configoption1'] ?? '',
    );
    $result = boostoncp_call_api($params, 'create', $postData);
    return (isset($result['status']) && $result['status'] === 'success') ? 'success' : ($result['message'] ?? 'Unknown API error');
}

function boostoncp_SuspendAccount($params) {
    $postData = array(
        'username' => trim((string)($params['username'] ?? '')),
        'domain' => trim((string)($params['domain'] ?? '')),
    );
    if (!empty($params['suspendreason'])) {
        $postData['reason'] = (string)$params['suspendreason'];
    }
    $result = boostoncp_call_api($params, 'suspend', $postData);
    if (isset($result['status']) && $result['status'] === 'success') {
        boostoncp_sync_empty_username($params, $result);
        return 'success';
    }
    return $result['message'] ?? 'Unknown API error during suspension';
}

function boostoncp_UnsuspendAccount($params) {
    $postData = array(
        'username' => trim((string)($params['username'] ?? '')),
        'domain' => trim((string)($params['domain'] ?? '')),
    );
    $result = boostoncp_call_api($params, 'unsuspend', $postData);
    if (isset($result['status']) && $result['status'] === 'success') {
        boostoncp_sync_empty_username($params, $result);
        return 'success';
    }
    return $result['message'] ?? 'Unknown API error during unsuspension';
}

function boostoncp_TerminateAccount($params) {
    $postData = array(
        'username' => trim((string)($params['username'] ?? '')),
        'domain' => trim((string)($params['domain'] ?? '')),
    );
    $result = boostoncp_call_api($params, 'terminate', $postData);
    return (isset($result['status']) && $result['status'] === 'success') ? 'success' : ($result['message'] ?? 'Unknown API error');
}

function boostoncp_ChangePackage($params) {
    $postData = array(
        'username' => trim((string)($params['username'] ?? '')),
        'domain' => trim((string)($params['domain'] ?? '')),
        'package_id' => $params['configoption1'] ?? '',
    );
    $result = boostoncp_call_api($params, 'change_package', $postData);
    return (isset($result['status']) && $result['status'] === 'success') ? 'success' : ($result['message'] ?? 'Unknown API error');
}

function boostoncp_AdminCustomButtonArray() {
    return array("Re-sync Resources" => "ResyncResources", "Manual Sync Accounts" => "ListAccounts");
}

function boostoncp_ResyncResources($params) {
    $postData = array(
        'username' => trim((string)($params['username'] ?? '')),
        'domain' => trim((string)($params['domain'] ?? '')),
    );
    $result = boostoncp_call_api($params, 'resync', $postData);
    return (isset($result['status']) && $result['status'] === 'success') ? 'success' : ($result['message'] ?? 'Unknown API error');
}

function boostoncp_ClientArea($params) {
    try {
        $postData = array(
            'username' => trim((string)($params['username'] ?? '')),
            'domain' => trim((string)($params['domain'] ?? '')),
        );
        $result = boostoncp_call_api($params, 'user_login', $postData);
        $isSuccess = (isset($result['status']) && $result['status'] === 'success' && !empty($result['login_url']));
        if ($isSuccess) {
            boostoncp_sync_empty_username($params, $result);
        }
        $loginUrl = $isSuccess ? $result['login_url'] : '#';
        $template = !empty($params['configoption2']) ? $params['configoption2'] : 'premium_blue_design';
        return array('templatefile' => $template, 'vars' => array('login_url' => $loginUrl, 'api_error' => (!$isSuccess ? ($result['message'] ?? 'API connection failed') : ''), 'domain' => $params['domain'] ?? '', 'serverip' => $params['serverip'] ?? ''));
    } catch (\Exception $e) { return ""; } // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedDuringDeprecationAnalysis
}

function boostoncp_AdminLink($params) {
    $result = boostoncp_call_api($params, 'admin_login');
    if (isset($result['status']) && $result['status'] === 'success' && !empty($result['login_url'])) {
        return '<a href="'.$result['login_url'].'" target="_blank" class="btn btn-default">Log in to BoostonCP</a>';
    } else {
        // Fallback to direct link if API fails
        $host = trim((string)($params['serverhostname'] ? $params['serverhostname'] : $params['serverip']));
        $port = !empty($params['serverport']) ? trim((string)$params['serverport']) : '2087';

        if (substr_count($host, ':') === 1) {
            $parts = explode(':', $host);
            $host = trim($parts[0]);
            $port = trim($parts[1]);
        }

        $protocol = ($params['serversecure'] || in_array((string)$port, array('2087', '2083', '2085'), true)) ? 'https' : 'http';
        return '<a href="'.$protocol.'://'.$host.':'.$port.'/" target="_blank" class="btn btn-default">Log in to BoostonCP (Manual)</a>';
    }
}

function boostoncp_UsageUpdate($params) {
    $result = boostoncp_call_api($params, 'get_stats');
    if (isset($result['status']) && $result['status'] === 'success') {
        // WHMCS expects an array where keys match the server's metrics
        return array(
            'accounts' => (int)$result['total_accounts'],
        );
    }
    return false;
}

function boostoncp_ListAccounts($params) {
    $result = boostoncp_call_api($params, 'list_users');
    $accounts = array();
    if (isset($result['status']) && $result['status'] === 'success' && is_array($result['accounts'])) {
        foreach ($result['accounts'] as $acc) {
            $accounts[] = array(
                'username' => $acc['username'],
                'domain' => $acc['domain'],
                'email' => $acc['email'],
                'status' => $acc['status'],
                'created' => $acc['created'],
            );
        }
    }
    return $accounts;
}

function boostoncp_AdminServicesTabFields($params) {
    $result = boostoncp_call_api($params, 'get_stats');
    $fields = array();
    if (isset($result['status']) && $result['status'] === 'success') {
        $fields['Server Statistics'] = '<b>Active Accounts:</b> ' . $result['active_accounts'] . '<br><b>Suspended:</b> ' . $result['suspended_accounts'];
    }
    return $fields;
}

function boostoncp_ServiceSingleSignOn($params) {
    $username = trim((string)($params['username'] ?? ''));
    $domain = trim((string)($params['domain'] ?? ''));
    if ($username === '' && $domain === '') {
        return array(
            'success' => false,
            'errorMsg' => 'Username and domain are missing. Cannot generate login URL.',
        );
    }

    // API call to generate a one-time login token for the specific user
    $result = boostoncp_call_api($params, 'user_login', array(
        'username' => $username,
        'domain' => $domain,
    ));

    if (isset($result['status']) && $result['status'] === 'success' && !empty($result['login_url'])) {
        boostoncp_sync_empty_username($params, $result);
        return array(
            'success' => true,
            'redirectTo' => $result['login_url'],
        );
    }

    return array(
        'success' => false,
        'errorMsg' => $result['message'] ?? 'Failed to generate single sign-on URL from API.',
    );
}

function boostoncp_AdminSingleSignOn($params) {
    $result = boostoncp_call_api($params, 'admin_login');

    if (isset($result['status']) && $result['status'] === 'success' && !empty($result['login_url'])) {
        return array(
            'success' => true,
            'redirectTo' => $result['login_url'],
        );
    }

    return array(
        'success' => false,
        'errorMsg' => $result['message'] ?? 'Failed to generate admin single sign-on URL from API.',
    );
}

?>
