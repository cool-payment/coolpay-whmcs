<?php

namespace CoolPay\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Activity Log lines for payments that reached WHMCS but were not recorded, written once per CoolPay reference: a
 * callback delivered again (CoolPay retries, a resend from the dashboard) adds no second line. The references are
 * kept in mod_coolpay_notices (created when first needed).
 */
final class StaffNotice
{
    public const TABLE = 'mod_coolpay_notices';

    /**
     * Writes "CoolPay: <message>" to the Activity Log unless a line for this reference was already written. When the
     * table cannot be used the line is written anyway: twice is better than never.
     */
    public static function once(string $reference, int $invoiceId, string $message): void
    {
        try {
            self::ensureTable();
            $new = Capsule::table(self::TABLE)->insertOrIgnore([
                'reference' => substr($reference, 0, 64),
                'invoice_id' => max(0, $invoiceId),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]) > 0;
        } catch (\Throwable $e) {
            $new = true;
        }
        if ($new && function_exists('logActivity')) {
            logActivity('CoolPay: ' . $message);
        }
    }

    public static function ensureTable(): void
    {
        $schema = Capsule::schema();
        if ($schema->hasTable(self::TABLE)) {
            return;
        }
        try {
            $schema->create(self::TABLE, static function ($table) {
                $table->increments('id');
                $table->string('reference', 64)->unique();
                $table->unsignedInteger('invoice_id');
                $table->dateTime('created_at')->comment('UTC');
            });
        } catch (\Exception $e) {
            // Another request created it first.
            if (!$schema->hasTable(self::TABLE)) {
                throw $e;
            }
        }
    }
}
