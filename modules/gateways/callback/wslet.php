<?php

/** Receives webhook deliveries from Wslet. */

use Wslet\Whmcs\Billing;
use Wslet\Whmcs\Schema;
use Wslet\Whmcs\Settings;
use Wslet\Whmcs\Webhook;

$wsletBody = (string) file_get_contents('php://input', false, null, 0, 65537);

require_once dirname(__DIR__, 3) . '/init.php';
require_once dirname(__DIR__, 3) . '/includes/gatewayfunctions.php';
require_once dirname(__DIR__, 3) . '/includes/invoicefunctions.php';
require_once dirname(__DIR__) . '/wslet/lib/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('This address receives Wslet webhooks.');
}

$status = 503;
if (strlen($wsletBody) > 65536) {
    $status = 413;
} else {
    ignore_user_abort(true);
    try {
        $settings = Settings::load();
        if ($settings !== null) {
            Schema::ensure();
            $status = (new Webhook($settings))->handle(
                (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''),
                (string) ($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''),
                (string) ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''),
                $wsletBody
            );
        }
    } catch (\Throwable $e) {
        Billing::log('Webhook failed', ['Reason' => $e->getMessage()]);
    }
}

http_response_code($status);
exit($status === 200 ? 'ok' : 'not accepted');
