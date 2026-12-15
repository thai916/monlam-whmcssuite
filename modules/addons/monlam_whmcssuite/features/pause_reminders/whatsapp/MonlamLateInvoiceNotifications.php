<?php
/**
 * Monlam WHMCS Suite - pause-aware "invoice overdue" WhatsApp notifications for the LinkNacional
 * WhatsApp & Chatwoot addon (lknhooknotification).
 *
 * Installed by the suite into modules/addons/lknhooknotification/src/Notifications/Custom/ and kept in sync there
 * (Pause Reminders daily cron and dashboard). Edit the suite's copy in features/pause_reminders/whatsapp/, never
 * the installed one: it is overwritten.
 *
 * Codes MonlamInvoice6DaysLate and MonlamInvoice15DaysLate behave like the addon's Invoice6DaysLate and
 * Invoice15DaysLate, except that invoices whose reminders are paused in Pause Reminders are skipped. Enable these
 * in the addon instead of the built-in two. Selection lives in the suite (WhatsAppBridge); this file only adapts it.
 * Without the suite installed they send nothing.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Lkn\HookNotification\Notifications\Custom;

use Lkn\HookNotification\Core\Notification\Domain\AbstractCronNotification;
use Lkn\HookNotification\Core\Notification\Domain\NotificationParameter;
use Lkn\HookNotification\Core\Notification\Domain\NotificationParameterCollection;
use Lkn\HookNotification\Core\NotificationReport\Domain\NotificationReportCategory;
use Lkn\HookNotification\Core\Shared\Infrastructure\Hooks;
use MonlamWhmcsSuite\PauseReminders\WhatsAppBridge;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// Only meaningful inside the addon; never declare anything when its classes are not there.
if (!class_exists(AbstractCronNotification::class)) {
    return;
}

$monlamBridge = dirname(__DIR__, 4) . '/monlam_whmcssuite/features/pause_reminders/lib/WhatsAppBridge.php';
if (is_file($monlamBridge)) {
    require_once $monlamBridge;
}
unset($monlamBridge);

trait MonlamLateInvoiceNotification
{
    private function monlamInit(string $code, int $days): void
    {
        $this->monlamDays = $days;
        $params = array(
            new NotificationParameter('invoice_id', lkn_hn_lang('invoice_id'), fn (): int => (int) $this->whmcsHookParams['invoice_id']),
            new NotificationParameter('invoice_balance', lkn_hn_lang('invoice_balance'), fn (): string => (string) getInvoiceBalance((int) $this->whmcsHookParams['invoice_id'])),
            new NotificationParameter('invoice_total', lkn_hn_lang('invoice_total'), fn (): string => (string) getInvoiceTotal((int) $this->whmcsHookParams['invoice_id'])),
            new NotificationParameter('invoice_due_date', lkn_hn_lang('invoice_due_date'), fn (): string => getInvoiceDueDateByInvoiceId((int) $this->whmcsHookParams['invoice_id'])),
            new NotificationParameter('invoice_url', 'Invoice URL (client area login)', fn (): string => WhatsAppBridge::invoiceUrl((int) $this->whmcsHookParams['invoice_id'])),
            new NotificationParameter('md_payment_url', 'Quick Pay guest payment link (empty when not payable)', fn (): string => WhatsAppBridge::paymentUrl((int) $this->whmcsHookParams['invoice_id'])),
            new NotificationParameter('client_id', lkn_hn_lang('Client ID'), fn (): int => $this->client->id),
            new NotificationParameter('client_email', lkn_hn_lang('Client email'), fn (): string => getClientEmailByClientId($this->client->id)),
            new NotificationParameter('client_first_name', lkn_hn_lang('Client first name'), fn (): string => getClientFirstNameByClientId($this->client->id)),
            new NotificationParameter('client_full_name', lkn_hn_lang('Client full name'), fn (): string => getClientFullNameByClientId($this->client->id)),
        );

        parent::__construct(
            $code,
            NotificationReportCategory::INVOICE,
            Hooks::DAILY_CRON_JOB,
            new NotificationParameterCollection($params),
            fn () => $this->whmcsHookParams['client_id'],
            fn () => $this->whmcsHookParams['report_category_id'],
            'Invoice overdue ' . $days . ' days. Skips invoices with paused reminders (Monlam WHMCS Suite).'
        );
    }

    public function getPayload(): array
    {
        if (!class_exists(WhatsAppBridge::class, false)) {
            return array();
        }
        return WhatsAppBridge::latePayloads($this->monlamDays, $this->code);
    }
}

final class MonlamInvoice6DaysLateNotification extends AbstractCronNotification
{
    use MonlamLateInvoiceNotification;

    private $monlamDays = 6;

    public function __construct()
    {
        $this->monlamInit('MonlamInvoice6DaysLate', 6);
    }
}

final class MonlamInvoice15DaysLateNotification extends AbstractCronNotification
{
    use MonlamLateInvoiceNotification;

    private $monlamDays = 15;

    public function __construct()
    {
        $this->monlamInit('MonlamInvoice15DaysLate', 15);
    }
}
