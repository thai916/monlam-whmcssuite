<?php
/**
 * WhatsApp bridge: the pause-aware replacements for the WhatsApp addon's "invoice N days late" messages pick the
 * same invoices as the addon, minus paused ones; the adapter is copied into the addon only when it is installed.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use MonlamWhmcsSuite\PauseReminders\WhatsAppBridge;

class WhatsAppBridgeTest extends TestCase
{
    private $tmp;

    protected function setUp()
    {
        $this->tmp = sys_get_temp_dir() . '/mdbs-wa-' . uniqid();
        mkdir($this->tmp);
    }

    protected function tearDown()
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tmp);
    }

    private function inv($id, $due, $total = '100.00', $method = 'razorpay')
    {
        return array('id' => (string) $id, 'userid' => '7', 'duedate' => $due, 'total' => $total, 'paymentmethod' => $method);
    }

    private function select(array $invoices, int $days, array $paused = array())
    {
        return WhatsAppBridge::selectLate($invoices, $days, new DateTime('2026-12-15 10:30:00'), function ($id) use ($paused) {
            return in_array($id, $paused, true);
        });
    }

    public function testPicksOnlyInvoicesExactlyNDaysLate()
    {
        $r = $this->select(array($this->inv(1, '2026-12-09'), $this->inv(2, '2026-12-08'), $this->inv(3, '2026-12-10'), $this->inv(4, '2026-11-30')), 6);
        $this->assertSame(array(array('client_id' => 7, 'report_category_id' => 1, 'invoice_id' => 1)), $r['send']);
        $r = $this->select(array($this->inv(1, '2026-12-09'), $this->inv(4, '2026-11-30')), 15);
        $this->assertSame(array(4), array_column($r['send'], 'invoice_id'));
    }

    public function testPausedInvoicesAreSkippedAndReported()
    {
        $r = $this->select(array($this->inv(1, '2026-12-09'), $this->inv(2, '2026-12-09')), 6, array(2));
        $this->assertSame(array(1), array_column($r['send'], 'invoice_id'));
        $this->assertSame(array(2), $r['skipped']);
    }

    public function testFreeAndZeroAndBrokenRowsAreIgnored()
    {
        $r = $this->select(array(
            $this->inv(1, '2026-12-09', '0.00'),
            $this->inv(2, '2026-12-09', '50.00', 'freeproducts'),
            array('id' => '3'),
            $this->inv(4, 'not a date'),
            $this->inv(5, '2026-12-09'),
            $this->inv(5, '2026-12-09'),
        ), 6);
        $this->assertSame(array(5), array_column($r['send'], 'invoice_id'));
    }

    public function testPauseLookupOnlyForCandidates()
    {
        $calls = 0;
        WhatsAppBridge::selectLate(array($this->inv(1, '2026-12-01'), $this->inv(2, '2026-12-09', '0.00')), 6, new DateTime('2026-12-15'), function () use (&$calls) {
            $calls++;
            return true;
        });
        $this->assertSame(0, $calls);
    }

    public function testSyncDoesNothingWithoutTheAddon()
    {
        $this->assertSame('absent', WhatsAppBridge::syncAdapter($this->tmp));
        $this->assertFalse(is_dir($this->tmp . '/lknhooknotification'));
    }

    public function testSyncInstallsThenStaysCurrentThenRepairs()
    {
        mkdir($this->tmp . '/lknhooknotification/src/Notifications', 0777, true);
        $file = $this->tmp . '/lknhooknotification/src/Notifications/Custom/' . WhatsAppBridge::ADAPTER;
        $this->assertSame('installed', WhatsAppBridge::syncAdapter($this->tmp));
        $this->assertSame(file_get_contents(MD_MODULE_DIR . '/whatsapp/' . WhatsAppBridge::ADAPTER), file_get_contents($file));
        $this->assertSame('current', WhatsAppBridge::syncAdapter($this->tmp));
        file_put_contents($file, '<?php // edited');
        $this->assertSame('updated', WhatsAppBridge::syncAdapter($this->tmp));
        $this->assertSame(array(WhatsAppBridge::ADAPTER), array_values(array_diff(scandir(dirname($file)), array('.', '..'))));
    }

    public function testAdapterDeclaresNothingOutsideTheAddon()
    {
        $before = get_declared_classes();
        require MD_MODULE_DIR . '/whatsapp/' . WhatsAppBridge::ADAPTER;
        $this->assertSame(array(), array_values(array_diff(get_declared_classes(), $before)));
    }
}
