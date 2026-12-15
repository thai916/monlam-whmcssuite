<?php
/**
 * Monlam WHMCS Suite - administrator access checks
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamWhmcsSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
final class Access
{
    const MODULE = 'monlam_whmcssuite';

    public static function adminId(): int
    {
        return isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    }

    /** Addon access control (Setup > Addon Modules > Access Control). Fails closed. */
    public static function addonAccess(int $adminId = -1): bool
    {
        $adminId = $adminId < 0 ? self::adminId() : $adminId;
        if ($adminId <= 0) {
            return false;
        }
        try {
            $roleId = (int) \WHMCS\Database\Capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
            $access = (string) \WHMCS\Database\Capsule::table('tbladdonmodules')
                ->where('module', self::MODULE)->where('setting', 'access')->value('value');
            if ($roleId <= 0 || $access === '') {
                return false;
            }
            return in_array((string) $roleId, array_map('trim', explode(',', $access)), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Absolute URL path of an admin-area script, e.g. "/monlam/addonmodules.php". Relative links break on the
     * WHMCS 9 routed invoice view (/admin/index.php/admin/billing/invoice/ID), so panels use this instead.
     */
    public static function adminUrl(string $file): string
    {
        $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']) : '';
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if ($script === '' || !preg_match('#^[A-Za-z0-9_./~-]*$#', $dir)) {
            return $file;
        }
        return $dir . '/' . ltrim($file, '/');
    }

    /** Admin folder name (custom admin path), as used in WHMCS routes such as /{folder}/billing/invoice/ID. */
    public static function adminFolder(): string
    {
        $base = basename(dirname(self::adminUrl('x')));
        return preg_match('/^[A-Za-z0-9_-]+$/', $base) ? $base : 'admin';
    }

    /** The invoice page an admin came from: the WHMCS 9 invoice view, or the classic invoices.php edit page. */
    public static function invoicePageUrl(int $invoiceId, string $which): string
    {
        if ($which === 'view') {
            return self::adminUrl('index.php?rp=/' . self::adminFolder() . '/billing/invoice/' . $invoiceId);
        }
        return self::adminUrl('invoices.php?action=edit&id=' . $invoiceId);
    }

    /** WHMCS role permission such as "Configure Addon Modules". Fails closed. */
    public static function can(string $permission): bool
    {
        $id = self::adminId();
        if ($id <= 0) {
            return false;
        }
        try {
            $admin = \WHMCS\User\Admin::find($id);
            return $admin !== null && (bool) $admin->hasPermission($permission);
        } catch (\Throwable $e) {
            return false;
        }
    }
}