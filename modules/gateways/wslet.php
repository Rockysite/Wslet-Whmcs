<?php

/**
 * Wslet payment gateway for WHMCS.
 *
 * @license MIT
 * @link    https://github.com/Rockysite/Wslet-Whmcs
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use Wslet\Whmcs\Billing;
use Wslet\Whmcs\Checkout;
use Wslet\Whmcs\PaymentStore;
use Wslet\Whmcs\Recorder;
use Wslet\Whmcs\Schema;
use Wslet\Whmcs\Settings;
use Wslet\Whmcs\Text;

function wslet_MetaData()
{
    return [
        'DisplayName' => 'Wslet',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

function wslet_config()
{
    require_once __DIR__ . '/wslet/lib/bootstrap.php';

    $callback = htmlspecialchars(Settings::callbackUrl(), ENT_QUOTES, 'UTF-8');

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'Wslet',
        ],
        'storeCurrency' => [
            'FriendlyName' => 'Store currency',
            'Type' => 'text',
            'Size' => '6',
            'Default' => 'EGP',
            'Description' => 'The currency of your Wslet store, as a 3-letter code. Invoices in another currency are converted by Wslet when the payment is created.',
        ],
        'liveApiKey' => [
            'FriendlyName' => 'Live API key',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => 'Starts with wslet_sk_live_. Create it on the Developers page of Wslet.',
        ],
        'liveWebhookSecret' => [
            'FriendlyName' => 'Live webhook secret',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => 'Starts with whsec_. Use this address for the webhook endpoint in Wslet:<br><code>' . $callback . '</code>',
        ],
        'acceptOrders' => [
            'FriendlyName' => 'Accept paid orders',
            'Type' => 'yesno',
            'Description' => 'Accept the order by itself when its invoice is paid with Wslet and nothing in it is still pending. When this is off, you accept each order yourself.',
        ],
        'testMode' => [
            'FriendlyName' => 'Test mode',
            'Type' => 'yesno',
            'Description' => 'Use the test key. Only the test clients below can pay, and no real money is moved.',
        ],
        'testApiKey' => [
            'FriendlyName' => 'Test API key',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => 'Starts with wslet_sk_test_.',
        ],
        'testWebhookSecret' => [
            'FriendlyName' => 'Test webhook secret',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => 'Starts with whsec_. The test endpoint uses the same address as the live one.',
        ],
        'testClients' => [
            'FriendlyName' => 'Test clients',
            'Type' => 'text',
            'Size' => '30',
            'Default' => '',
            'Description' => 'Client IDs that can pay in test mode, separated by commas. A test payment marks the invoice as paid.',
        ],
    ];
}

/** The pay button on the invoice. It reads local data only; Wslet is contacted after the click. */
function wslet_link($params)
{
    require_once __DIR__ . '/wslet/lib/bootstrap.php';

    $text = Text::forClient(isset($params['clientdetails']) && is_array($params['clientdetails']) ? $params['clientdetails'] : []);
    $unavailable = '<div class="alert alert-info">' . $text->html('not_available') . '</div>';

    try {
        $settings = Settings::fromParams($params);
        $mode = $settings->mode();
        $invoiceId = (int) $params['invoiceid'];
        $clientId = Billing::invoiceOwner($invoiceId);
        if ($settings->apiKey($mode) === '' || !$settings->allowsClient($clientId)) {
            return $unavailable;
        }
        Schema::ensure();
        $row = PaymentStore::current($invoiceId, $mode);
        $inReview = PaymentStore::inReview($invoiceId, $mode) !== [];
    } catch (\Throwable $e) {
        Billing::log('Pay button not shown', ['Invoice' => (int) $params['invoiceid'], 'Reason' => $e->getMessage()]);

        return $unavailable;
    }

    $notice = isset($_GET['wslet']) && is_string($_GET['wslet']) ? 'notice_' . $_GET['wslet'] : '';
    $label = 'pay';
    if ($inReview) {
        $notice = 'notice_support';
    } elseif ($row !== null && $row->state === PaymentStore::OPEN) {
        $timeLeft = (int) $row->expires_at - time();
        if ($notice === 'notice_expired' || $notice === 'notice_changed') {
            $label = 'new';
        } elseif ($timeLeft > 0 && $row->remote_status !== 'expired') {
            $label = 'continue';
        } elseif ($timeLeft > -Recorder::REVIVAL_SECONDS) {
            $notice = $text->has($notice) ? $notice : 'notice_expired';
            $label = 'new';
        }
    }

    $html = '';
    if ($text->has($notice)) {
        $html .= '<div class="alert alert-info">' . $text->html($notice) . '</div>';
    }
    if ($settings->testMode()) {
        $html .= '<div class="alert alert-warning">' . $text->html('test') . '</div>';
    }
    $html .= '<form method="post" action="' . htmlspecialchars(Settings::fileUrl('pay.php'), ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="invoice" value="' . $invoiceId . '">'
        . '<input type="hidden" name="token" value="' . Checkout::token($settings, $invoiceId, $clientId, time()) . '">'
        . ($label === 'new' ? '<input type="hidden" name="new" value="1">' : '')
        . '<button type="submit" class="btn btn-success">' . $text->html($label) . '</button>'
        . '</form>';

    return $html;
}
