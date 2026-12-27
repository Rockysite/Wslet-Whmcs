<?php

/** The pay button posts here. Sends the client on to the Wslet payment page. */

use Wslet\Whmcs\Billing;
use Wslet\Whmcs\Checkout;
use Wslet\Whmcs\Problem;
use Wslet\Whmcs\Schema;
use Wslet\Whmcs\Settings;

define('CLIENTAREA', true);

require_once dirname(__DIR__, 3) . '/init.php';
require_once dirname(__DIR__, 3) . '/includes/gatewayfunctions.php';
require_once dirname(__DIR__, 3) . '/includes/invoicefunctions.php';
require_once __DIR__ . '/lib/bootstrap.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

$invoiceId = isset($_POST['invoice']) && is_string($_POST['invoice']) ? (int) $_POST['invoice'] : 0;
$token = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $invoiceId <= 0) {
    header('Location: ' . Settings::systemUrl() . 'clientarea.php', true, 303);
    exit;
}

ignore_user_abort(true);
$location = Settings::invoiceUrl($invoiceId);

try {
    $settings = Settings::load();
    $clientId = Billing::currentClientId();
    if ($settings !== null && $clientId > 0) {
        if (!Checkout::tokenIsValid($settings, $token, $invoiceId, $clientId)) {
            throw new Problem(Problem::RETRY, '');
        }
        Schema::ensure();
        $page = (new Checkout($settings))->start($invoiceId, $clientId, isset($_POST['new']));
        $location = $page === null ? Settings::invoiceUrl($invoiceId, 'paymentsuccess=true') : $page;
    }
} catch (Problem $e) {
    if ($e->getMessage() !== '') {
        Billing::log('Payment not started', ['Invoice' => $invoiceId, 'Reason' => $e->getMessage()]);
    }
    $location = Settings::invoiceUrl($invoiceId, 'wslet=' . $e->notice());
} catch (\Throwable $e) {
    Billing::log('Payment not started', ['Invoice' => $invoiceId, 'Reason' => $e->getMessage()]);
    $location = Settings::invoiceUrl($invoiceId, 'wslet=' . Problem::UNAVAILABLE);
}

header('Location: ' . $location, true, 303);
exit;
