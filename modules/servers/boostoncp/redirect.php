<?php
/**
 * BoostonCP Admin Redirect Bridge
 */
require("../../../init.php");

use Illuminate\Database\Capsule\Manager as Capsule;

$id = (int)$_REQUEST['id'];
if (!$id) die("Missing Service ID.");

$type = $_REQUEST['type'] ?? 'user'; // 'user' or 'admin'

// Get Service Details
$service = Capsule::table('tblhosting')
    ->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
    ->join('tblservers', 'tblhosting.server', '=', 'tblservers.id')
    ->where('tblhosting.id', $id)
    ->select('tblhosting.userid', 'tblhosting.username', 'tblhosting.domain', 'tblservers.ipaddress', 'tblservers.hostname', 'tblservers.accesshash', 'tblservers.secure', 'tblservers.port')
    ->first();

if (!$service) die("Service not found.");

// Authentication & Authorization Check
$adminId = $_SESSION['adminid'] ?? 0;
$clientId = $_SESSION['uid'] ?? 0;

if ($type === 'admin') {
    // Master admin access requires active admin session
    if (!$adminId) {
        die("Unauthorized access: WHMCS Admin session required.");
    }
} else {
    // User login requires ownership OR admin login
    $isOwner = ((int)$service->userid === (int)$clientId);
    if (!$isOwner && !$adminId) {
        die("Unauthorized access: You do not have permission to access this service.");
    }
}

if (!function_exists('boostoncp_call_api')) {
    require_once __DIR__ . '/boostoncp.php';
}

$params = [
    'serviceid' => $id,
    'username' => trim((string)($service->username ?? '')),
    'domain' => trim((string)($service->domain ?? '')),
    'serverip' => trim((string)($service->ipaddress ?? '')),
    'serverhostname' => trim((string)($service->hostname ?? '')),
    'serverport' => trim((string)($service->port ?? '')),
    'serveraccesshash' => trim((string)($service->accesshash ?? '')),
    'serversecure' => $service->secure ?? '',
];

$action = ($type === 'admin') ? 'admin_login' : 'user_login';
$postData = ($action === 'user_login')
    ? ['username' => $params['username'], 'domain' => $params['domain']]
    : [];

$data = boostoncp_call_api($params, $action, $postData);

if (isset($data['status']) && $data['status'] === 'success' && !empty($data['login_url'])) {
    if ($action === 'user_login') {
        boostoncp_sync_empty_username($params, $data);
    }
    header("Location: " . $data['login_url']);
    exit;
}

echo "Login Error: " . htmlspecialchars((string)($data['message'] ?? 'Unable to connect to BoostonCP API.'), ENT_QUOTES, 'UTF-8');
?>