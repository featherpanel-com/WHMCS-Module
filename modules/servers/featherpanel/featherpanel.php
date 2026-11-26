<?php

/*
 * FeatherPanel provisioning module for WHMCS.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * Licensed under the MIT License. See LICENSE in the module root.
 *
 * Provisions FeatherPanel game servers, VDS (Proxmox VMs) and WebSpaces (web hosting).
 * Server setup in WHMCS: Hostname = panel host (or full https:// URL), Secure = on,
 * Password (or Access Hash) = a FeatherPanel admin API key.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/ApiClient.php';
require_once __DIR__ . '/lib/ProductSpec.php';
require_once __DIR__ . '/lib/UserStore.php';
require_once __DIR__ . '/lib/Module.php';

use FeatherPanel\Whmcs\ApiClient;
use FeatherPanel\Whmcs\ApiException;
use FeatherPanel\Whmcs\CapsuleUserStore;
use FeatherPanel\Whmcs\MemoryUserStore;
use FeatherPanel\Whmcs\Module;
use FeatherPanel\Whmcs\ProductSpec;

function featherpanel_MetaData()
{
    return [
        'DisplayName' => 'FeatherPanel',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '80',
        'DefaultSSLPort' => '443',
        'ServiceSingleSignOnLabel' => 'Open in FeatherPanel',
        'AdminSingleSignOnLabel' => 'Open FeatherPanel',
    ];
}

function featherpanel_ConfigOptions()
{
    $text = static function (string $name, string $description, string $default = '', int $size = 10): array {
        return ['FriendlyName' => $name, 'Type' => 'text', 'Size' => (string) $size, 'Default' => $default, 'Description' => $description];
    };

    // Keys must stay in the order of ProductSpec::FIELDS (configoption1..24).
    return [
        'type' => ['FriendlyName' => 'Product Type', 'Type' => 'dropdown', 'Options' => 'game,vds,webspace', 'Default' => 'game', 'Description' => 'game = game server, vds = Proxmox VM, webspace = web hosting'],
        'node_id' => $text('Node ID(s)', 'Wings node / VM node / web node ID. Comma list = try in order.', '', 15),
        'template_id' => $text('Template ID', 'Spell ID (game), VM template ID (vds) or WebPlate ID (webspace)'),
        'hosting_package_id' => $text('Hosting Package ID', 'webspace: FeatherPanel hosting package (sets limits)'),
        'memory' => $text('Memory (MB)', 'game/vds RAM; webspace memory limit (empty = hosting package)', ''),
        'disk' => $text('Disk', 'game MB, vds GB, webspace MB', ''),
        'cpu' => $text('CPU', 'game %, vds cores, webspace %', ''),
        'swap' => $text('Swap (MB)', 'game only', '0'),
        'io' => $text('Block IO', 'game only (10-1000)', '500'),
        'sockets' => $text('CPU Sockets', 'vds only', '1'),
        'databases' => $text('Databases', 'game/webspace database limit', '0'),
        'backups' => $text('Backups', 'backup limit', '0'),
        'allocations' => $text('Allocations', 'game: port limit', '1'),
        'mailboxes' => $text('Mailboxes', 'webspace only', ''),
        'bandwidth' => $text('Bandwidth (GB)', 'vds/webspace monthly limit, empty = none', ''),
        'image' => $text('Docker Image', 'game: empty = first image of the spell', '', 40),
        'startup' => $text('Startup Command', 'game: empty = spell default', '', 40),
        'environment' => ['FriendlyName' => 'Spell Variables', 'Type' => 'textarea', 'Rows' => '3', 'Cols' => '40', 'Description' => 'game: KEY=VALUE per line (custom fields named KEY override)'],
        'ci_user' => $text('Cloud-init User', 'vds login user', 'root'),
        'storage' => $text('Storage', 'vds: Proxmox storage, empty = template default', ''),
        'bridge' => $text('Bridge', 'vds: network bridge, empty = node default', ''),
        'ssl' => ['FriendlyName' => 'SSL', 'Type' => 'yesno', 'Default' => 'on', 'Description' => 'webspace: issue a certificate'],
        'name' => $text('Name Template', '{product} {serviceid} {domain} {client} {clientid} {username}', '{product} #{serviceid}', 30),
        'advanced' => ['FriendlyName' => 'Advanced', 'Type' => 'textarea', 'Rows' => '3', 'Cols' => '40', 'Description' => 'key=value: external_id_prefix, trust_email, allowed_roles, skip_scripts, threads, oom_disabled, on_boot, vds_wait_seconds, disk_key, document_root, suspend_reason'],
    ];
}

/**
 * @param array<string, mixed> $params
 */
function featherpanel_module(array $params): Module
{
    $key = trim((string) ($params['serveraccesshash'] ?? ''));
    if ($key === '') {
        $key = (string) ($params['serverpassword'] ?? '');
    }
    if ($key === '') {
        throw new ApiException('Set the FeatherPanel API key as the server Password (or Access Hash).');
    }
    if (empty($params['productname']) && class_exists('\\WHMCS\\Database\\Capsule')) {
        try {
            $params['productname'] = (string) \WHMCS\Database\Capsule::table('tblproducts')->where('id', (int) ($params['pid'] ?? 0))->value('name');
        } catch (\Throwable $e) {
            // name template falls back to "Server"
        }
    }
    $action = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'featherpanel';
    $logger = static function (string $request, $body, string $response) use ($action, $key): void {
        if (function_exists('logModuleCall')) {
            if (is_array($body) && isset($body['password'])) {
                $body['password'] = '********';
            }
            if (is_array($body) && isset($body['ci_password'])) {
                $body['ci_password'] = '********';
            }
            $response = preg_replace('/"(token|ci_password)":"[^"]*"/', '"$1":"********"', $response) ?? $response;
            logModuleCall('featherpanel', str_replace('featherpanel_', '', $action), $request . ' ' . json_encode($body), $response, null, [$key]);
        }
    };
    $api = new ApiClient(ApiClient::baseUrlFromParams($params), $key, null, $logger);
    $store = class_exists('\\WHMCS\\Database\\Capsule') ? new CapsuleUserStore() : new MemoryUserStore();

    return new Module($api, $params, $store);
}

/**
 * Save the panel username and IP on the WHMCS service.
 *
 * @param array<string, mixed> $params
 * @param array<string, string> $fields
 */
function featherpanel_update_service(array $params, array $fields): void
{
    if ($fields === [] || !class_exists('\\WHMCS\\Database\\Capsule')) {
        return;
    }
    try {
        \WHMCS\Database\Capsule::table('tblhosting')->where('id', (int) $params['serviceid'])->update($fields);
    } catch (\Throwable $e) {
        // Not fatal: the panel object exists either way.
    }
}

function featherpanel_error(\Throwable $e): string
{
    return $e instanceof ApiException ? 'FeatherPanel: ' . $e->getMessage() : 'FeatherPanel module error: ' . $e->getMessage();
}

function featherpanel_CreateAccount(array $params)
{
    try {
        $module = featherpanel_module($params);
        $result = $module->create();
        $fields = ['username' => $result['username']];
        if (!empty($result['ip'])) {
            $fields['dedicatedip'] = $result['ip'];
        }
        featherpanel_update_service($params, $fields);

        return 'success';
    } catch (\Throwable $e) {
        return featherpanel_error($e);
    }
}

function featherpanel_SuspendAccount(array $params)
{
    try {
        featherpanel_module($params)->suspend((string) ($params['suspendreason'] ?? ''));

        return 'success';
    } catch (\Throwable $e) {
        return featherpanel_error($e);
    }
}

function featherpanel_UnsuspendAccount(array $params)
{
    try {
        featherpanel_module($params)->unsuspend();

        return 'success';
    } catch (\Throwable $e) {
        return featherpanel_error($e);
    }
}

function featherpanel_TerminateAccount(array $params)
{
    try {
        featherpanel_module($params)->terminate();

        return 'success';
    } catch (\Throwable $e) {
        return featherpanel_error($e);
    }
}

function featherpanel_ChangePackage(array $params)
{
    try {
        featherpanel_module($params)->changePackage();

        return 'success';
    } catch (\Throwable $e) {
        return featherpanel_error($e);
    }
}

function featherpanel_ChangePassword(array $params)
{
    try {
        featherpanel_module($params)->changePassword((string) ($params['password'] ?? ''));

        return 'success';
    } catch (\Throwable $e) {
        return featherpanel_error($e);
    }
}

function featherpanel_TestConnection(array $params)
{
    try {
        featherpanel_module($params)->testConnection();

        return ['success' => true, 'error' => ''];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => featherpanel_error($e)];
    }
}

function featherpanel_ServiceSingleSignOn(array $params)
{
    try {
        return ['success' => true, 'redirectTo' => featherpanel_module($params)->loginUrl()];
    } catch (\Throwable $e) {
        return ['success' => false, 'errorMsg' => featherpanel_error($e)];
    }
}

function featherpanel_AdminSingleSignOn(array $params)
{
    try {
        $base = ApiClient::baseUrlFromParams($params);

        return ['success' => true, 'redirectTo' => $base . '/admin'];
    } catch (\Throwable $e) {
        return ['success' => false, 'errorMsg' => featherpanel_error($e)];
    }
}

function featherpanel_ClientArea(array $params)
{
    try {
        $summary = featherpanel_module($params)->summary();
    } catch (\Throwable $e) {
        $summary = ['state' => 'unavailable'];
    }
    $labels = ['state' => 'Status', 'name' => 'Name', 'ip' => 'IP address', 'domains' => 'Domains', 'memory' => 'Memory', 'cpu' => 'CPU', 'disk' => 'Disk'];
    $rows = [];
    foreach ($labels as $key => $label) {
        if (isset($summary[$key]) && $summary[$key] !== '') {
            $rows[$label] = $summary[$key];
        }
    }

    return [
        'templatefile' => 'templates/clientarea',
        'vars' => [
            'fp_rows' => $rows,
            'fp_ready' => isset($summary['id']),
            'fp_type' => $summary['type'] ?? '',
            'fp_serviceid' => (int) ($params['serviceid'] ?? 0),
        ],
    ];
}

function featherpanel_AdminServicesTabFields(array $params)
{
    try {
        $summary = featherpanel_module($params)->summary();
    } catch (\Throwable $e) {
        return ['FeatherPanel' => htmlspecialchars(featherpanel_error($e), ENT_QUOTES)];
    }
    $out = [];
    foreach ($summary as $key => $value) {
        $value = htmlspecialchars((string) $value, ENT_QUOTES);
        if ($key === 'panel_url') {
            $value = '<a href="' . $value . '" target="_blank" rel="noopener">' . $value . '</a>';
        }
        $out['FeatherPanel ' . str_replace('_', ' ', $key)] = $value;
    }

    return $out;
}

function featherpanel_AdminCustomButtonArray()
{
    return ['Re-run Create (safe)' => 'Reprovision'];
}

function featherpanel_Reprovision(array $params)
{
    return featherpanel_CreateAccount($params);
}
