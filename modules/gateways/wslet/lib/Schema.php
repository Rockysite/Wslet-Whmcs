<?php

namespace Wslet\Whmcs;

use WHMCS\Database\Capsule;

final class Schema
{
    const PAYMENTS = 'mod_wslet_payments';
    const EVENTS = 'mod_wslet_events';
    const META = 'mod_wslet_meta';

    private static $ready = false;

    /**
     * Creates the module tables when they are missing. Each table and its
     * unique keys come from one statement, so a table never exists without them.
     */
    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }

        $schema = Capsule::schema();
        if (!$schema->hasTable(self::PAYMENTS)) {
            Capsule::connection()->statement(
                'CREATE TABLE IF NOT EXISTS `' . self::PAYMENTS . '` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `invoice_id` INT UNSIGNED NOT NULL,
                    `mode` VARCHAR(8) NOT NULL,
                    `state` VARCHAR(16) NOT NULL,
                    `pay_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                    `remote_status` VARCHAR(32) NULL,
                    `invoice_amount` VARCHAR(32) NOT NULL,
                    `invoice_currency` VARCHAR(16) NOT NULL,
                    `amount` BIGINT UNSIGNED NOT NULL,
                    `amount_due` BIGINT UNSIGNED NULL,
                    `currency` VARCHAR(16) NOT NULL,
                    `rate` VARCHAR(64) NULL,
                    `rate_source` VARCHAR(255) NULL,
                    `merchant_reference` VARCHAR(128) NOT NULL,
                    `idempotency_key` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    `request_body` TEXT NOT NULL,
                    `checkout_url` TEXT NULL,
                    `expires_at` INT UNSIGNED NULL,
                    `claim_token` VARCHAR(32) NULL,
                    `claimed_at` INT UNSIGNED NULL,
                    `recorded_at` INT UNSIGNED NULL,
                    `notice` VARCHAR(64) NULL,
                    `checked_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `next_check_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `created_at` INT UNSIGNED NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `wslet_pay_id` (`pay_id`),
                    UNIQUE KEY `wslet_idempotency_key` (`idempotency_key`),
                    KEY `wslet_invoice` (`invoice_id`, `mode`),
                    KEY `wslet_due` (`state`, `next_check_at`)
                ) ENGINE=InnoDB'
            );
        }
        if (!$schema->hasTable(self::EVENTS)) {
            Capsule::connection()->statement(
                'CREATE TABLE IF NOT EXISTS `' . self::EVENTS . '` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `event_id` VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    `type` VARCHAR(64) NOT NULL,
                    `created_at` INT UNSIGNED NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `wslet_event_id` (`event_id`),
                    KEY `wslet_event_created` (`created_at`)
                ) ENGINE=InnoDB'
            );
        }
        if (!$schema->hasTable(self::META)) {
            Capsule::connection()->statement(
                'CREATE TABLE IF NOT EXISTS `' . self::META . '` (
                    `name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    `value` VARCHAR(191) NOT NULL,
                    PRIMARY KEY (`name`)
                ) ENGINE=InnoDB'
            );
        }
        self::$ready = true;
    }
}
