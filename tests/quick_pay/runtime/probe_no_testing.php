<?php
/** Proves the test seam is closed in a normal (production-like) process: MDBS_TESTING is NOT defined here. */
chdir(getenv('MDQP_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');
require_once 'init.php';
require_once 'modules/addons/monlam_whmcssuite/core/bootstrap.php';
MonlamWhmcsSuite\Core\Features::load('quick_pay');
try {
    MonlamWhmcsSuite\QuickPay\Services::override('transport', new class implements MonlamWhmcsSuite\QuickPay\Transport {
        public function send(string $m, string $u, ?array $j, MonlamWhmcsSuite\QuickPay\Credentials $c): MonlamWhmcsSuite\QuickPay\TransportResult { return new MonlamWhmcsSuite\QuickPay\TransportResult(200, []); }
    });
    echo "OVERRIDE ACCEPTED\n";
} catch (\LogicException $e) {
    echo "BLOCKED\n";
}
echo 'gateway class: ', get_class(MonlamWhmcsSuite\QuickPay\Services::gatewayConfig()), "\n";
echo 'transport class: ', get_class(MonlamWhmcsSuite\QuickPay\Services::transport()), "\n";
