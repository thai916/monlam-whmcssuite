<?php
/**
 * MD Pause Reminders - WhatsApp bridge for the LinkNacional "WhatsApp & Chatwoot" addon (lknhooknotification).
 *
 * That addon's built-in "Invoice6DaysLate" / "Invoice15DaysLate" WhatsApp messages do not know about paused
 * reminders and have no extension point. The suite therefore ships pause-aware replacements
 * (whatsapp/MonlamLateInvoiceNotifications.php, codes MonlamInvoice6DaysLate / MonlamInvoice15DaysLate), copies
 * them into the addon's src/Notifications/Custom/ folder, and the copies ask this class which invoices to message.
 *
 * Pauses are honoured exactly when the EmailPreSend guard honours them: while the suite is loaded and Pause
 * Reminders is not inactive. If the pause lookup fails the message is sent (fail open, same as EmailGuard).
 * This file must stay loadable on its own: the addon's cron requires it by path.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamWhmcsSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class WhatsAppBridge
{
    const ADDON = 'lknhooknotification';
    const ADAPTER = 'MonlamLateInvoiceNotifications.php';
    const RECORDS_TABLE = 'mod_md_pause_reminders';
    const PAGE = 250;

    private static $failureLogged = false;

    /**
     * Pure selection (unit tested). Mirrors the addon's own rule: Overdue invoices whose due date is exactly
     * $days whole days before $now, excluding free-product and zero-total invoices; then drops paused invoices.
     *
     * @param array    $invoices GetInvoices rows (id, userid, duedate, paymentmethod, total)
     * @param callable $isPaused fn(int $invoiceId): bool
     * @return array{send: array, skipped: int[]}
     */
    public static function selectLate(array $invoices, int $days, \DateTimeInterface $now, callable $isPaused): array
    {
        $send = array();
        $skipped = array();
        $seen = array();
        foreach ($invoices as $inv) {
            if (!is_array($inv) || empty($inv['id']) || empty($inv['duedate'])) {
                continue;
            }
            $id = (int) $inv['id'];
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            try {
                $due = new \DateTime((string) $inv['duedate']);
            } catch (\Exception $e) {
                continue;
            }
            if ($now->diff($due)->days !== $days) {
                continue;
            }
            if ((isset($inv['paymentmethod']) && $inv['paymentmethod'] === 'freeproducts')
                || (isset($inv['total']) && (float) $inv['total'] == 0.0)) {
                continue;
            }
            if ($isPaused($id)) {
                $skipped[] = $id;
                continue;
            }
            $send[] = array(
                'client_id' => (int) $inv['userid'],
                'report_category_id' => $id,
                'invoice_id' => $id,
            );
        }
        return array('send' => $send, 'skipped' => $skipped);
    }

    /** Payloads for the addon's cron notification $code (MonlamInvoice6DaysLate / MonlamInvoice15DaysLate). */
    public static function latePayloads(int $days, string $code): array
    {
        $invoices = self::overdueInvoices();
        $honour = self::pauseHonoured();
        $result = self::selectLate($invoices, $days, new \DateTime(), function ($invoiceId) use ($honour) {
            return $honour && self::isPaused($invoiceId);
        });
        foreach ($result['skipped'] as $invoiceId) {
            self::recordSuppression($invoiceId, $code);
        }
        return $result['send'];
    }

    /** Pause Reminders runs (suite loaded, feature not inactive): the same condition as the EmailPreSend guard. */
    public static function pauseHonoured(): bool
    {
        $features = '\\MonlamWhmcsSuite\\Core\\Features';
        try {
            return class_exists($features, false) && $features::active('pause_reminders');
        } catch (\Throwable $e) {
            self::logFailureOnce($e);
            return false;
        }
    }

    /** Client-area invoice page (needs login). */
    public static function invoiceUrl(int $invoiceId): string
    {
        try {
            $base = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
            return $base === '' ? '' : rtrim($base, '/') . '/viewinvoice.php?id=' . $invoiceId;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The Quick Pay guest payment link, exactly as {$md_payment_url} would be in an invoice email
     * (same eligibility rules); empty when Quick Pay is off or the invoice is not payable online.
     */
    public static function paymentUrl(int $invoiceId): string
    {
        $features = '\\MonlamWhmcsSuite\\Core\\Features';
        if (!class_exists($features, false)) {
            return '';
        }
        try {
            $r = $features::run('quick_pay', function () use ($invoiceId) {
                $c = '\\MonlamWhmcsSuite\\QuickPay\\HookHandlers';
                return $c::emailPreSend(array('messagename' => 'Invoice Payment Reminder', 'relid' => $invoiceId));
            }, array());
            return is_array($r) && isset($r['md_payment_url']) ? (string) $r['md_payment_url'] : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function isPaused(int $invoiceId): bool
    {
        try {
            return Capsule::table(self::RECORDS_TABLE)
                ->where('invoice_id', $invoiceId)
                ->where('reminders_paused', 1)
                ->exists();
        } catch (\Throwable $e) {
            self::logFailureOnce($e);
            return false;
        }
    }

    private static function overdueInvoices(): array
    {
        $all = array();
        for ($start = 0; $start < 100000; $start += self::PAGE) {
            $r = localAPI('GetInvoices', array('status' => 'Overdue', 'limitstart' => $start, 'limitnum' => self::PAGE));
            $rows = isset($r['invoices']['invoice']) && is_array($r['invoices']['invoice']) ? $r['invoices']['invoice'] : array();
            foreach ($rows as $row) {
                $all[] = $row;
            }
            $total = isset($r['totalresults']) ? (int) $r['totalresults'] : 0;
            if (count($rows) < self::PAGE || $start + self::PAGE >= $total) {
                break;
            }
        }
        return $all;
    }

    private static function recordSuppression(int $invoiceId, string $code): void
    {
        try {
            if (class_exists(__NAMESPACE__ . '\\Container', false)) {
                Container::audit()->eventOncePerDay($invoiceId, 'reminder_suppressed', 'WhatsApp: ' . $code);
            }
        } catch (\Throwable $e) {
            // Skipping the message must not depend on logging.
        }
    }

    /**
     * Copies the adapter into the addon's Custom folder when the addon is installed and the copy is missing or
     * different. Returns absent | current | installed | updated | error.
     */
    public static function syncAdapter(string $addonsDir): string
    {
        $target = rtrim($addonsDir, '/\\') . '/' . self::ADDON . '/src/Notifications';
        if (!is_dir($target)) {
            return 'absent';
        }
        $source = dirname(__DIR__) . '/whatsapp/' . self::ADAPTER;
        $code = @file_get_contents($source);
        if ($code === false) {
            return 'error';
        }
        $dir = $target . '/Custom';
        $file = $dir . '/' . self::ADAPTER;
        $existing = is_file($file) ? @file_get_contents($file) : false;
        if ($existing === $code) {
            return 'current';
        }
        if (!is_dir($dir) && !@mkdir($dir, 0755)) {
            return 'error';
        }
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $code) !== strlen($code) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return 'error';
        }
        return $existing === false ? 'installed' : 'updated';
    }

    /** syncAdapter() for the live WHMCS tree; logs installs, updates and errors to the WHMCS Activity Log. */
    public static function sync(): string
    {
        $status = self::syncAdapter(dirname(__DIR__, 4));
        if ($status !== 'absent' && $status !== 'current' && function_exists('logActivity')) {
            logActivity('Monlam WHMCS Suite: WhatsApp pause-aware notifications ' . $status
                . ($status === 'error' ? ' (could not write to modules/addons/' . self::ADDON . '/src/Notifications/Custom)' : ''));
        }
        return $status;
    }

    private static function logFailureOnce(\Throwable $e): void
    {
        if (self::$failureLogged) {
            return;
        }
        self::$failureLogged = true;
        if (function_exists('logActivity')) {
            logActivity('MD Pause Reminders: WhatsApp pause check failed, message was sent normally - '
                . substr($e->getMessage(), 0, 200));
        }
    }
}
