<?php

/**
 * Wslet sends the client back here. Only the payment id is read from the
 * address. The status in it is ignored: the payment is read from Wslet.
 */

use Wslet\Whmcs\Billing;
use Wslet\Whmcs\PaymentStore;
use Wslet\Whmcs\Recorder;
use Wslet\Whmcs\Schema;
use Wslet\Whmcs\Settings;

define('CLIENTAREA', true);

require_once dirname(__DIR__, 3) . '/init.php';
require_once dirname(__DIR__, 3) . '/includes/gatewayfunctions.php';
require_once dirname(__DIR__, 3) . '/includes/invoicefunctions.php';
require_once __DIR__ . '/lib/bootstrap.php';

header('Cache-Control: no-store');

ignore_user_abort(true);
$payId = isset($_GET['payment_id']) && is_string($_GET['payment_id']) ? $_GET['payment_id'] : '';
$location = Settings::systemUrl() . 'clientarea.php';

try {
    $settings = Settings::load();
    if ($settings !== null && preg_match('/\Apay_[A-Za-z0-9]{8,60}\z/', $payId) === 1) {
        Schema::ensure();
        $row = PaymentStore::findByPayId($payId);
        if ($row !== null) {
            $location = Settings::invoiceUrl((int) $row->invoice_id, 'wslet=confirming');
            $queries = [
                Recorder::RECORDED => 'paymentsuccess=true',
                Recorder::EXPIRED => 'wslet=expired',
                Recorder::CLOSED => 'wslet=canceled',
                Recorder::REVIEW => 'wslet=support',
            ];
            $mayAsk = $row->state === PaymentStore::RECORDED || PaymentStore::claimCheck((int) $row->id, 3);
            $result = $mayAsk ? (new Recorder($settings))->sync($row) : '';
            if (isset($queries[$result])) {
                $location = Settings::invoiceUrl((int) $row->invoice_id, $queries[$result]);
            }
        }
    }
} catch (\Throwable $e) {
    Billing::log('Return page failed', ['Payment' => $payId, 'Reason' => $e->getMessage()]);
}

header('Location: ' . $location, true, 303);
exit;
