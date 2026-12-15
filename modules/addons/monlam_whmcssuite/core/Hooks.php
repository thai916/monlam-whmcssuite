<?php
/**
 * Monlam WHMCS Suite - hook handlers: one registration per WHMCS hook, per-feature isolation
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamWhmcsSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
final class Hooks
{
    private static function pr(string $class)
    {
        return '\\MonlamWhmcsSuite\\PauseReminders\\' . $class;
    }

    private static function qp(string $class)
    {
        return '\\MonlamWhmcsSuite\\QuickPay\\' . $class;
    }

    /** Reminder suppression first (aborts only that email); otherwise Quick Pay supplies {$md_payment_url}. */
    public static function emailPreSend($vars): array
    {
        $vars = is_array($vars) ? $vars : array();
        $r = Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('EmailGuard');
            return $c::handle($vars);
        }, array());
        if (!is_array($r)) {
            $r = array();
        }
        if (!empty($r['abortsend'])) {
            return $r;
        }
        $q = Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            return $c::emailPreSend($vars);
        }, array());
        return is_array($q) ? array_merge($r, $q) : $r;
    }

    public static function emailTplMergeFields($vars): array
    {
        $r = Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            return $c::emailTplMergeFields((array) $vars);
        }, array());
        return is_array($r) ? $r : array();
    }

    /** InvoicePaid / InvoiceCancelled / InvoiceRefunded. Each feature is independent; no API calls. */
    public static function invoiceClosed($vars, string $reason): void
    {
        $vars = (array) $vars;
        Features::run('pause_reminders', function () use ($vars, $reason) {
            $c = self::pr('HookHandlers');
            $c::invoiceClosed($vars, $reason);
        });
        Features::run('quick_pay', function () use ($vars, $reason) {
            $c = self::qp('HookHandlers');
            $c::invoiceObsolete($vars, 'invoice_' . $reason);
        });
    }

    public static function invoiceUnpaid($vars): void
    {
        Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('HookHandlers');
            $c::invoiceUnpaid((array) $vars);
        });
    }

    public static function invoiceSplit($vars): void
    {
        Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('HookHandlers');
            $c::invoiceSplit((array) $vars);
        });
    }

    public static function invoiceGatewayChanged($vars): void
    {
        Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            $c::invoiceObsolete((array) $vars, 'gateway_changed');
        });
    }

    public static function invoiceAmountMaybeChanged($vars): void
    {
        Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            $c::invoiceAmountMaybeChanged((array) $vars);
        });
    }

    public static function afterCron(): void
    {
        Features::run('quick_pay', function () {
            $c = self::qp('HookHandlers');
            $c::afterCron();
        });
    }

    public static function dailyCron(): void
    {
        try {
            if (Kv::tableExists()) {
                Kv::set('heartbeat', date('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            // never interfere with the WHMCS cron
        }
        Features::run('pause_reminders', function () {
            $c = self::pr('HookHandlers');
            $c::dailyCron();
        });
        Features::run('quick_pay', function () {
            $c = self::qp('HookHandlers');
            $c::dailyCron();
        });
    }

    private static $panelShown = false;

    /**
     * One panel for the admin invoice page. On invoices.php (AdminInvoicesControlsOutput) WHMCS prints hook output in
     * the status column, so the panel is emitted hidden and moved by script to a full-width bar under the page heading,
     * the same place as on the routed invoice view. Without script it stays where WHMCS printed it.
     */
    public static function adminInvoicesControls($vars): string
    {
        $vars = (array) $vars;
        $pr = Features::run('pause_reminders', function () use ($vars) {
            $c = self::pr('HookHandlers');
            return $c::invoicePanel($vars);
        }, '');
        $qp = Features::run('quick_pay', function () use ($vars) {
            $c = self::qp('HookHandlers');
            return $c::adminInvoiceControls($vars);
        }, '');
        $pr = is_string($pr) ? $pr : '';
        $qp = is_string($qp) ? $qp : '';
        if ($pr === '' && $qp === '') {
            return '';
        }
        self::$panelShown = true;
        $panel = '<div class="mdbs-invoice-panel" style="margin:10px 0 15px;text-align:left">'
            . '<div style="font-weight:bold;margin-bottom:4px">Monlam WHMCS Suite</div>'
            . '<div style="display:flex;flex-wrap:wrap;gap:10px;align-items:stretch">' . $pr . $qp . '</div></div>';
        $js = <<<'JS'
<script>(function(){var h=document.getElementById("mdbs-panel-holder");if(!h){return;}h.removeAttribute("id");
var p=h.firstElementChild;var c=document.querySelector(".contentarea");var t=c?c.querySelector("h1"):null;
if(p&&t&&t.parentNode){t.parentNode.insertBefore(p,t.nextSibling);h.parentNode.removeChild(h);}
else if(p&&c){c.insertBefore(p,c.firstChild);h.parentNode.removeChild(h);}else{h.style.display="block";}})();</script>
JS;
        return '<div id="mdbs-panel-holder" style="display:none">' . $panel . '</div>' . $js;
    }

    /**
     * Invoice id of the routed invoice view, or 0. WHMCS 8.13 uses index.php?rp=/{admin}/billing/invoice/ID;
     * WHMCS 9 uses path routing, index.php/{admin}/billing/invoice/ID. Sub-routes (modals, actions) do not match.
     */
    private static function routedInvoiceId(): int
    {
        $candidates = array();
        if (isset($_GET['rp'])) {
            $candidates[] = (string) $_GET['rp'];
        }
        if (isset($_SERVER['PATH_INFO'])) {
            $candidates[] = (string) $_SERVER['PATH_INFO'];
        }
        if (isset($_SERVER['REQUEST_URI'])) {
            $candidates[] = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
        }
        foreach ($candidates as $route) {
            if (preg_match('#/billing/invoice/(\d+)/?$#', $route, $m)) {
                return (int) $m[1];
            }
        }
        return 0;
    }

    /**
     * WHMCS 8.13+ and 9 render invoices on the routed view /admin/billing/invoice/{id}, which does not dispatch
     * AdminInvoicesControlsOutput (verified on 8.13.1). The documented AdminAreaFooterOutput hook is used there instead.
     * Never both on one request.
     */
    public static function adminFooter($vars): string
    {
        try {
            if (self::$panelShown) {
                return '';
            }
            $invoiceId = self::routedInvoiceId();
            if ($invoiceId <= 0) {
                return '';
            }
            $userId = (int) \WHMCS\Database\Capsule::table('tblinvoices')->where('id', $invoiceId)->value('userid');
            return self::adminInvoicesControls(array('invoiceid' => $invoiceId, 'userid' => $userId, 'mdbs_page' => 'view'));
        } catch (\Throwable $e) {
            return '';
        }
    }
}
