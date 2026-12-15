<?php
/**
 * MD Billing Suite for WHMCS (former identifier mdbillingsuite_whmcs, v0.1.0) - RETIRED (MDBS_RETIRED). Replaced by Monlam WHMCS Suite, which owns this feature's data.
 * This stub exists so a leftover or re-uploaded copy of the standalone addon cannot process
 * payments, reminders or hosting protection a second time. See Monlam WHMCS Suite docs/MIGRATION.md.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
// MDBS_RETIRED
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function mdbillingsuite_whmcs_config()
{
    return array(
        'name' => 'MD Billing Suite for WHMCS (former identifier - retired; use Monlam WHMCS Suite)',
        'description' => 'Retired. Its data and features are now managed by Monlam WHMCS Suite. This entry only exists so it can be deactivated.',
        'version' => '0.1.0-retired',
        'author' => 'Yak Brains',
        'language' => 'english',
        'fields' => array(),
    );
}

function mdbillingsuite_whmcs_activate()
{
    return array('status' => 'error', 'description' => 'MD Billing Suite for WHMCS (former identifier mdbillingsuite_whmcs, v0.1.0) has been retired and cannot be activated again. Use Monlam WHMCS Suite (it owns the same data).');
}

function mdbillingsuite_whmcs_deactivate()
{
    return array('status' => 'success', 'description' => 'Retired addon deactivated. Data is preserved and managed by Monlam WHMCS Suite.');
}

function mdbillingsuite_whmcs_output($vars)
{
    echo '<div class="alert alert-warning">MD Billing Suite for WHMCS (former identifier mdbillingsuite_whmcs, v0.1.0) has been retired. Use <a href="addonmodules.php?module=monlam_whmcssuite">Monlam WHMCS Suite</a>.</div>';
}