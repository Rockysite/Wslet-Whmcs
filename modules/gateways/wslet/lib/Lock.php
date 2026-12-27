<?php

namespace Wslet\Whmcs;

use WHMCS\Database\Capsule;

/**
 * A named MySQL lock. It locks no table or row, and MySQL frees it by
 * itself when the PHP process that holds it ends for any reason.
 */
final class Lock
{
    private $name;

    private function __construct(string $name)
    {
        $this->name = $name;
    }

    /** The lock, or null when another process still holds it after the wait. */
    public static function acquire(string $purpose, int $invoiceId, int $waitSeconds)
    {
        $database = (string) Capsule::connection()->getDatabaseName();
        $name = 'wslet_' . $purpose . '_' . substr(sha1($database), 0, 12) . '_' . $invoiceId;
        $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, ?) AS taken', [$name, $waitSeconds]);

        return $row !== null && (int) $row->taken === 1 ? new self($name) : null;
    }

    public function release(): void
    {
        try {
            Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->name]);
        } catch (\Throwable $e) {
            return;
        }
    }
}
