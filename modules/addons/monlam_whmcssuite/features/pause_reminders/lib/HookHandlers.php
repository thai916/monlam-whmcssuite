<?php
/**
 * MD Pause Reminders - handlers registered by hooks.php.
 *
 * Every handler swallows its own exceptions: a failure in this addon must never
 * break core WHMCS invoice, payment or cron processing.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamWhmcsSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class HookHandlers
{
    private static function fail(string $where, \Throwable $e): void
    {
        if (function_exists('logActivity')) {
            logActivity('MD Pause Reminders: ' . $where . ' failed - ' . Support::truncate($e->getMessage(), 200));
        }
    }

    /** InvoicePaid / InvoiceCancelled / InvoiceRefunded */
    public static function invoiceClosed(array $vars, string $reason): void
    {
        try {
            $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
            if ($invoiceId > 0) {
                Container::reminders()->cleanupInvoice($invoiceId, $reason);
            }
        } catch (\Throwable $e) {
            self::fail('invoice cleanup (' . $reason . ')', $e);
        }
    }

    public static function invoiceUnpaid(array $vars): void
    {
        try {
            $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
            if ($invoiceId > 0) {
                Container::reminders()->onInvoiceReopened($invoiceId);
            }
        } catch (\Throwable $e) {
            self::fail('invoice reopen check', $e);
        }
    }

    public static function invoiceSplit(array $vars): void
    {
        try {
            $original = isset($vars['originalinvoiceid']) ? (int) $vars['originalinvoiceid'] : 0;
            $new = isset($vars['newinvoiceid']) ? (int) $vars['newinvoiceid'] : 0;
            if ($original > 0) {
                Container::reminders()->onInvoiceSplit($original, $new);
            }
        } catch (\Throwable $e) {
            self::fail('invoice split handling', $e);
        }
    }

    public static function dailyCron(): void
    {
        try {
            if (!Schema::tablesExist()) {
                return;
            }
            Container::reminders()->reconcile();
        } catch (\Throwable $e) {
            self::fail('daily reconciliation', $e);
        }
        try {
            WhatsAppBridge::sync();
        } catch (\Throwable $e) {
            self::fail('WhatsApp notification sync', $e);
        }
    }

    /**
     * Invoice page panel: a Pause/Resume switch plus a link to the full per-invoice page. No <form> is
     * rendered (on invoices.php the hook output sits inside WHMCS' own form; nested forms are invalid HTML).
     */
    private static $assetsDone = false;

    /** Switch styling and the click handler, emitted once per page. */
    private static function switchAssets(): string
    {
        if (self::$assetsDone) {
            return '';
        }
        self::$assetsDone = true;
        return '<style>.mdbs-switch{position:relative;display:inline-block;width:40px;height:22px;margin:0;vertical-align:middle;cursor:pointer}'
            . '.mdbs-switch input{opacity:0;width:0;height:0;position:absolute}.mdbs-switch span{position:absolute;top:0;left:0;right:0;bottom:0;background:#f0ad4e;border-radius:22px;transition:.2s}'
            . '.mdbs-switch span:before{content:"";position:absolute;width:16px;height:16px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}'
            . '.mdbs-switch input:checked+span{background:#5cb85c}.mdbs-switch input:checked+span:before{transform:translateX(18px)}</style>'
            . '<script>function mdbsToggle(el){if(!window.confirm(el.getAttribute("data-confirm"))){return false;}'
            . 'var f=document.createElement("form");f.method="post";f.action=el.getAttribute("data-action");'
            . 'var v={token:el.getAttribute("data-token"),"do":"quick_toggle",state:el.getAttribute("data-state"),"return":el.getAttribute("data-return")};'
            . 'for(var k in v){var i=document.createElement("input");i.type="hidden";i.name=k;i.value=v[k];f.appendChild(i);}'
            . 'document.body.appendChild(f);f.submit();return true;}</script>';
    }

    public static function invoicePanel(array $vars): string
    {
        try {
            $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
            if ($invoiceId <= 0 || !WhmcsGateway::adminHasAccess(WhmcsGateway::currentAdminId())) {
                return '';
            }
            $record = Capsule::table(Schema::T_RECORDS)->where('invoice_id', $invoiceId)->first();
            $protected = (int) Capsule::table(Schema::T_SERVICES)
                ->where('invoice_id', $invoiceId)
                ->whereIn('protection_status', array('active', 'pending'))
                ->count();

            $link = \MonlamWhmcsSuite\Core\Access::adminUrl(
                'addonmodules.php?module=' . Support::MODULE . '&feature=pause_reminders&action=invoice&invoiceid=' . $invoiceId
            );
            $paused = $record !== null && (int) $record->reminders_paused === 1;
            $status = $record === null ? 'none' : (string) $record->status;
            $invoice = Container::gateway()->getInvoice($invoiceId);
            $open = $invoice !== null && Support::canPause($invoice['status'], $invoice['balance']);

            if ($paused) {
                $badge = '<span class="label label-warning">' . Support::h(Lang::t('panel.paused')) . '</span>';
            } elseif ($status === 'completed' || !$open) {
                $badge = '<span class="label label-default">' . Support::h(Lang::t('panel.completed')) . '</span>';
            } else {
                $badge = '<span class="label label-success">' . Support::h(Lang::t('panel.active')) . '</span>';
            }
            $html = '<div class="mdbs-pr-row" style="flex:0 1 auto;margin:0;padding:8px 12px;border:1px solid #ddd;border-left:4px solid #f0ad4e;background:#fafafa;">'
                . '<strong>' . Support::h(Lang::t('panel.reminders')) . '</strong> &nbsp; ';
            if ($paused || $open) {
                // A switch, not a form: on invoices.php this markup sits inside WHMCS' own form, so the POST form is
                // built by script on click (CSRF token, POST only; the addon page re-checks access and permission).
                $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
                $return = isset($vars['mdbs_page']) && $vars['mdbs_page'] === 'view' ? 'view' : 'legacy';
                $html .= '<label class="mdbs-switch" title="' . Support::h(Lang::t($paused ? 'panel.resume' : 'panel.pause')) . '">'
                    . '<input type="checkbox"' . ($paused ? '' : ' checked') . ' onclick="return mdbsToggle(this);"'
                    . ' data-action="' . Support::h($link) . '" data-token="' . Support::h($token) . '"'
                    . ' data-state="' . ($paused ? 'resume' : 'pause') . '" data-return="' . $return . '"'
                    . ' data-confirm="' . Support::h(Lang::t($paused ? 'panel.confirm_resume' : 'panel.confirm_pause')) . '"><span></span></label> ';
            }
            $html .= $badge;
            if ($protected > 0) {
                $html .= ' &nbsp; ' . Support::h(Lang::t('panel.hosting_protected', array('count' => $protected)));
            }
            $html .= ' &nbsp; <a href="' . Support::h($link) . '" style="font-size:90%">' . Support::h(Lang::t('panel.options')) . '</a>';
            $html .= '</div>' . self::switchAssets();
            return $html;
        } catch (\Throwable $e) {
            self::fail('invoice panel', $e);
            return '';
        }
    }
}
