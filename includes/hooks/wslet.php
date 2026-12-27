<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

add_hook('AfterCronJob', 1, function () {
    $bootstrap = dirname(__DIR__, 2) . '/modules/gateways/wslet/lib/bootstrap.php';
    if (!is_file($bootstrap)) {
        return;
    }

    try {
        require_once dirname(__DIR__) . '/gatewayfunctions.php';
        require_once dirname(__DIR__) . '/invoicefunctions.php';
        require_once $bootstrap;
        \Wslet\Whmcs\Reconciler::run();
    } catch (\Throwable $e) {
        logActivity('Wslet: the payment check of this cron run stopped. ' . $e->getMessage());
    }
});
