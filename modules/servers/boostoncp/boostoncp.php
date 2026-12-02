<?php
/**
 * BoostonCP WHMCS Server Module
 * Version: 1.7.1 (Stable)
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
        'DefaultNonSSLPort' => '2086',
        'DefaultSSLPort' => '2087',
        'ServiceSingleSignOn' => true,
        'AdminSingleSignOn' => true,
        'ServiceSingleSignOnLabel' => 'Login to BoostonCP',
        'AdminSingleSignOnLabel' => 'Login to BoostonCP Admin',
        'ListAccountsSupported' => true,
        'ListAccountsUniqueIdentifierDisplayName' => 'Domain',
        'ListAccountsUniqueIdentifierField' => 'domain',
        'ListAccountsProductField' => 'configoption1',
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

function boostoncp_execute_curl($url, $postData, $apiKey, $verifySsl, $ipResolve = null) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

    if ($ipResolve !== null) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, $ipResolve);
    }

    if ($verifySsl) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    } else {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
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

    // Fallback forcing IPv4 when hostname fails over IPv6 / dual-stack route (timeout or connect error)
    $ipResolveV4 = defined('CURL_IPRESOLVE_V4') ? CURL_IPRESOLVE_V4 : null;
    if ($res['errno'] !== 0 && !filter_var($host, FILTER_VALIDATE_IP) && $ipResolveV4 !== null && in_array($res['errno'], array(6, 7, 28, 35), true)) {
        $resV4 = boostoncp_execute_curl($url, $postData, $apiKey, $verifySsl, $ipResolveV4);
        if ($resV4['errno'] !== 0 && $verifySsl && in_array($resV4['errno'], array(35, 51, 58, 60, 77, 83), true)) {
            $resV4 = boostoncp_execute_curl($url, $postData, $apiKey, false, $ipResolveV4);
        }
        if ($resV4['errno'] === 0) {
            $res = $resV4;
        }
    }

    // Fallback to direct configured Server IP if hostname fails DNS resolution, connect, or times out
    if (in_array($res['errno'], array(6, 7, 28), true) && $serverIp !== '' && $host !== $serverIp) {
        $ipTarget = (strpos($serverIp, ':') !== false && strpos($serverIp, '[') === false) ? '[' . $serverIp . ']' : $serverIp;
        $url = $buildUrl($protocol, $ipTarget, $port);
        $directIpResolve = (filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $ipResolveV4 !== null) ? $ipResolveV4 : null;
        $res = boostoncp_execute_curl($url, $postData, $apiKey, false, $directIpResolve);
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
    return array(
        "Re-sync Resources" => "ResyncResources",
        "Sync Usage & Status" => "SyncUsage",
    );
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

function boostoncp_resolve_sync_product($acc, $whmcsProducts) {
    $pkgId = trim((string)($acc['package_id'] ?? ($acc['package'] ?? '')));
    $pkgName = trim((string)($acc['package_name'] ?? ($acc['product'] ?? '')));

    if (is_array($whmcsProducts) && !empty($whmcsProducts)) {
        if ($pkgId !== '') {
            foreach ($whmcsProducts as $prod) {
                if (trim((string)$prod->configoption1) === $pkgId) {
                    return $pkgId;
                }
            }
        }
        if ($pkgName !== '') {
            foreach ($whmcsProducts as $prod) {
                $opt = trim((string)$prod->configoption1);
                if ($opt !== '' && strcasecmp($opt, $pkgName) === 0) {
                    return $opt;
                }
            }
        }
    }

    if ($pkgId !== '') {
        return $pkgId;
    }
    return $pkgName;
}

function boostoncp_SyncUsage($params) {
    $result = boostoncp_call_api($params, 'list_users');
    if (!is_array($result) || ($result['status'] ?? '') !== 'success' || !isset($result['accounts']) || !is_array($result['accounts'])) {
        return is_array($result) && !empty($result['message'])
            ? $result['message']
            : 'Failed to retrieve usage data from BoostonCP server.';
    }

    $targetUser = strtolower(trim((string)($params['username'] ?? '')));
    $targetDomain = strtolower(trim((string)($params['domain'] ?? '')));
    $serviceId = (int)($params['serviceid'] ?? 0);
    if ($serviceId <= 0) {
        return 'Missing WHMCS service ID.';
    }

    $matched = null;
    foreach ($result['accounts'] as $acc) {
        $u = strtolower(trim((string)($acc['username'] ?? '')));
        $d = strtolower(trim((string)($acc['domain'] ?? '')));
        if (($targetUser !== '' && $u === $targetUser) || ($targetDomain !== '' && $d === $targetDomain)) {
            $matched = $acc;
            break;
        }
    }

    if (!$matched) {
        return 'Matching BoostonCP account not found on server.';
    }

    try {
        $update = array(
            'diskusage' => isset($matched['disk_used_mb']) ? (int)round((float)$matched['disk_used_mb']) : 0,
            'disklimit' => (isset($matched['disk_limit_mb']) && (int)$matched['disk_limit_mb'] > 0) ? (int)$matched['disk_limit_mb'] : 0,
            'bwusage' => isset($matched['bandwidth_used_mb']) ? (int)round((float)$matched['bandwidth_used_mb']) : 0,
            'bwlimit' => (isset($matched['bandwidth_limit_mb']) && (int)$matched['bandwidth_limit_mb'] > 0) ? (int)$matched['bandwidth_limit_mb'] : 0,
            'lastupdate' => Capsule::raw('now()'),
        );
        if ($targetUser === '' && !empty($matched['username'])) {
            $update['username'] = trim((string)$matched['username']);
        }
        Capsule::table('tblhosting')->where('id', $serviceId)->update($update);
        return 'success';
    } catch (\Throwable $e) {
        return 'Database Update Error: ' . $e->getMessage();
    }
}

function boostoncp_UsageUpdate($params) {
    $serverId = (int)($params['serverid'] ?? 0);
    $result = boostoncp_call_api($params, 'list_users');
    if (!is_array($result) || ($result['status'] ?? '') !== 'success' || !isset($result['accounts']) || !is_array($result['accounts'])) {
        $err = is_array($result) && !empty($result['message'])
            ? $result['message']
            : 'Unable to retrieve account usage from BoostonCP.';
        if (function_exists('logModuleCall')) {
            logModuleCall('boostoncp', 'UsageUpdate', $params, $result);
        }
        return $err;
    }

    if ($serverId <= 0) {
        return 'success';
    }

    foreach ($result['accounts'] as $acc) {
        $username = trim((string)($acc['username'] ?? ''));
        $domain = trim((string)($acc['domain'] ?? ''));
        if ($username === '' && $domain === '') {
            continue;
        }

        $usagePayload = array(
            'diskusage' => isset($acc['disk_used_mb']) ? (int)round((float)$acc['disk_used_mb']) : 0,
            'disklimit' => (isset($acc['disk_limit_mb']) && (int)$acc['disk_limit_mb'] > 0) ? (int)$acc['disk_limit_mb'] : 0,
            'bwusage' => isset($acc['bandwidth_used_mb']) ? (int)round((float)$acc['bandwidth_used_mb']) : 0,
            'bwlimit' => (isset($acc['bandwidth_limit_mb']) && (int)$acc['bandwidth_limit_mb'] > 0) ? (int)$acc['bandwidth_limit_mb'] : 0,
            'lastupdate' => Capsule::raw('now()'),
        );

        try {
            $updated = 0;
            if ($username !== '') {
                $updated = Capsule::table('tblhosting')
                    ->where('server', $serverId)
                    ->where('username', $username)
                    ->update($usagePayload);
            }
            if ($updated === 0 && $domain !== '') {
                Capsule::table('tblhosting')
                    ->where('server', $serverId)
                    ->where('domain', $domain)
                    ->update($usagePayload);
            }
        } catch (\Throwable $e) {
            if (function_exists('logModuleCall')) {
                logModuleCall('boostoncp', 'UsageUpdateRowError', array('server' => $serverId, 'username' => $username, 'domain' => $domain), $e->getMessage());
            }
        }
    }

    return 'success';
}

function boostoncp_GetRemoteMetaData($params) {
    $result = boostoncp_call_api($params, 'get_stats');
    if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
        $err = is_array($result) && !empty($result['message'])
            ? $result['message']
            : 'Unable to fetch BoostonCP server metadata.';
        if (function_exists('logModuleCall')) {
            logModuleCall('boostoncp', 'GetRemoteMetaData', $params, $result);
        }
        return array(
            'success' => false,
            'error' => $err,
        );
    }

    $load = isset($result['load_avg']) && is_array($result['load_avg']) ? $result['load_avg'] : array();
    return array(
        'accounts' => (int)($result['total_accounts'] ?? 0),
        'active_accounts' => (int)($result['active_accounts'] ?? 0),
        'suspended_accounts' => (int)($result['suspended_accounts'] ?? 0),
        'panel_version' => trim((string)($result['panel_version'] ?? '')),
        'load_1' => isset($load[0]) ? (string)$load[0] : '',
        'load_5' => isset($load[1]) ? (string)$load[1] : '',
        'load_15' => isset($load[2]) ? (string)$load[2] : '',
        'disk_used_gb' => isset($result['disk_used_gb']) ? (float)$result['disk_used_gb'] : 0,
        'disk_total_gb' => isset($result['disk_total_gb']) ? (float)$result['disk_total_gb'] : 0,
        'disk_percent' => isset($result['disk_percent']) ? (float)$result['disk_percent'] : 0,
    );
}

function boostoncp_RenderRemoteMetaData($params) {
    $metaData = array();
    if (isset($params['remoteData'])) {
        $rd = $params['remoteData'];
        if (is_object($rd) && isset($rd->metaData)) {
            $metaData = (array)$rd->metaData;
        } elseif (is_array($rd) && isset($rd['metaData'])) {
            $metaData = (array)$rd['metaData'];
        } elseif (is_array($rd) || is_object($rd)) {
            $metaData = (array)$rd;
        }
    }

    if (empty($metaData) || !empty($metaData['error']) || !array_key_exists('accounts', $metaData)) {
        return '';
    }

    $accounts = (int)$metaData['accounts'];
    $parts = array('<strong>Accounts:</strong> ' . $accounts);

    if (isset($metaData['active_accounts']) || isset($metaData['suspended_accounts'])) {
        $active = (int)($metaData['active_accounts'] ?? 0);
        $suspended = (int)($metaData['suspended_accounts'] ?? 0);
        $parts[] = '<span class="text-muted" style="font-size:11px;">Active: ' . $active . ' | Suspended: ' . $suspended . '</span>';
    }

    if (isset($metaData['load_1']) && $metaData['load_1'] !== '') {
        $parts[] = '<span class="text-muted" style="font-size:11px;">Load: ' . htmlspecialchars((string)$metaData['load_1'], ENT_QUOTES, 'UTF-8') . '</span>';
    }

    if (!empty($metaData['panel_version'])) {
        $parts[] = '<span class="text-muted" style="font-size:11px;">BoostonCP v' . htmlspecialchars((string)$metaData['panel_version'], ENT_QUOTES, 'UTF-8') . '</span>';
    }

    return implode('<br>', $parts);
}

function boostoncp_ListAccounts($params) {
    $result = boostoncp_call_api($params, 'list_users');
    if (!is_array($result) || ($result['status'] ?? '') !== 'success' || !isset($result['accounts']) || !is_array($result['accounts'])) {
        $err = is_array($result) && !empty($result['message'])
            ? $result['message']
            : 'Failed to retrieve account list from BoostonCP server.';
        if (function_exists('logModuleCall')) {
            logModuleCall('boostoncp', 'ListAccounts', $params, $result);
        }
        return array(
            'success' => false,
            'error' => $err,
        );
    }

    $whmcsProducts = array();
    try {
        if (class_exists('\Illuminate\Database\Capsule\Manager')) {
            $whmcsProducts = Capsule::table('tblproducts')
                ->where('servertype', 'boostoncp')
                ->get(array('id', 'name', 'configoption1'));
            if (is_object($whmcsProducts) && method_exists($whmcsProducts, 'all')) {
                $whmcsProducts = $whmcsProducts->all();
            }
        }
    } catch (\Throwable $e) {
        $whmcsProducts = array();
    }

    $defaultIp = trim((string)($result['server_ip'] ?? ''));
    if ($defaultIp === '') {
        $defaultIp = trim((string)($params['serverip'] ?? ''));
    }
    if ($defaultIp === '' && !empty($params['serverhostname'])) {
        $resolved = @gethostbyname((string)$params['serverhostname']);
        if ($resolved && $resolved !== $params['serverhostname']) {
            $defaultIp = $resolved;
        }
    }

    $activeStatus = class_exists('\WHMCS\Service\Status') ? \WHMCS\Service\Status::ACTIVE : 'Active';
    $suspendedStatus = class_exists('\WHMCS\Service\Status') ? \WHMCS\Service\Status::SUSPENDED : 'Suspended';

    $accounts = array();
    foreach ($result['accounts'] as $acc) {
        if (!is_array($acc)) {
            continue;
        }
        $username = trim((string)($acc['username'] ?? ''));
        $domain = trim((string)($acc['domain'] ?? ''));
        if ($username === '' && $domain === '') {
            continue;
        }

        $email = trim((string)($acc['email'] ?? ''));
        $primaryIp = trim((string)($acc['primaryip'] ?? ''));
        if ($primaryIp === '') {
            $primaryIp = $defaultIp;
        }

        $createdRaw = trim((string)($acc['created'] ?? ''));
        $createdTs = $createdRaw !== '' ? @strtotime($createdRaw) : false;
        $createdFormatted = $createdTs ? date('Y-m-d H:i:s', $createdTs) : date('Y-m-d H:i:s');

        $isSuspended = (strtolower(trim((string)($acc['status'] ?? 'active'))) === 'suspended');

        $accounts[] = array(
            'email' => $email,
            'username' => $username,
            'domain' => $domain,
            'uniqueIdentifier' => ($domain !== '' ? $domain : $username),
            'product' => boostoncp_resolve_sync_product($acc, $whmcsProducts),
            'primaryip' => $primaryIp,
            'created' => $createdFormatted,
            'status' => $isSuspended ? $suspendedStatus : $activeStatus,
        );
    }

    return array(
        'success' => true,
        'accounts' => $accounts,
    );
}

function boostoncp_AdminServicesTabFields($params) {
    $result = boostoncp_call_api($params, 'get_stats');
    $fields = array();
    if (is_array($result) && isset($result['status']) && $result['status'] === 'success') {
        $statsHtml = '<b>Total Accounts:</b> ' . (int)($result['total_accounts'] ?? 0)
            . ' &nbsp;|&nbsp; <b>Active:</b> ' . (int)($result['active_accounts'] ?? 0)
            . ' &nbsp;|&nbsp; <b>Suspended:</b> ' . (int)($result['suspended_accounts'] ?? 0);
        if (!empty($result['panel_version'])) {
            $statsHtml .= '<br><b>Panel Version:</b> v' . htmlspecialchars((string)$result['panel_version'], ENT_QUOTES, 'UTF-8');
        }
        if (isset($result['disk_percent']) && (float)$result['disk_total_gb'] > 0) {
            $statsHtml .= ' &nbsp;|&nbsp; <b>Server Disk:</b> ' . (float)$result['disk_used_gb'] . ' / ' . (float)$result['disk_total_gb'] . ' GB (' . (float)$result['disk_percent'] . '%)';
        }
        $fields['Server Statistics'] = $statsHtml;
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
