<?php

namespace CoolPay\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Checkout sessions per invoice in mod_coolpay_sessions (created on first use). One row per CoolPay session; a
 * session is reused while it has enough time left for any payment method.
 */
final class SessionStore
{
    public const TABLE = 'mod_coolpay_sessions';

    /** A QRIS bill needs 15 minutes of the session left, a VA bill 10: keep a margin. */
    public const MIN_REMAINING_SECONDS = 1200;

    public static function ensureTable(): void
    {
        $schema = Capsule::schema();
        if ($schema->hasTable(self::TABLE)) {
            return;
        }
        try {
            $schema->create(self::TABLE, static function ($table) {
                $table->increments('id');
                $table->unsignedInteger('invoice_id');
                $table->string('session_id', 64)->unique();
                $table->text('token');
                $table->unsignedBigInteger('amount');
                $table->string('mode', 10);
                $table->unsignedInteger('attempt');
                $table->dateTime('expires_at')->comment('UTC');
                $table->dateTime('created_at');
                $table->dateTime('updated_at');
                $table->index(['invoice_id', 'amount', 'mode'], 'mod_coolpay_sessions_lookup');
            });
        } catch (\Exception $e) {
            // Another request created it first.
            if (!$schema->hasTable(self::TABLE)) {
                throw $e;
            }
        }
    }

    /** The newest session for this invoice, amount, and mode that still has enough time left, or null. */
    public function reusable(int $invoiceId, int $amount, string $mode, int $now): ?\stdClass
    {
        $row = Capsule::table(self::TABLE)
            ->where('invoice_id', $invoiceId)
            ->where('amount', $amount)
            ->where('mode', $mode)
            ->where('expires_at', '>', gmdate('Y-m-d H:i:s', $now + self::MIN_REMAINING_SECONDS))
            ->orderBy('id', 'desc')
            ->first();

        return $row instanceof \stdClass ? $row : null;
    }

    /** The newest session of this invoice and mode (any amount) that has not reached its end, or null. */
    public function latestOpen(int $invoiceId, string $mode, int $now): ?\stdClass
    {
        $row = Capsule::table(self::TABLE)
            ->where('invoice_id', $invoiceId)
            ->where('mode', $mode)
            ->where('expires_at', '>', gmdate('Y-m-d H:i:s', $now))
            ->orderBy('id', 'desc')
            ->first();

        return $row instanceof \stdClass ? $row : null;
    }

    public function nextAttempt(int $invoiceId, int $amount, string $mode): int
    {
        $max = Capsule::table(self::TABLE)
            ->where('invoice_id', $invoiceId)
            ->where('amount', $amount)
            ->where('mode', $mode)
            ->max('attempt');

        return (int) $max + 1;
    }

    /**
     * Stores a session as its own row. Two invoice pages opened at the same moment can both receive the same
     * (replayed) session; the second insert then hits the unique session_id. That row already holds this session, so
     * the duplicate is treated as stored. Every other database error is thrown.
     *
     * @param array<string, mixed> $session the API answer of POST /v1/checkout/sessions
     */
    public function save(int $invoiceId, int $amount, string $mode, int $attempt, array $session, int $now): void
    {
        $expires = isset($session['expires_at']) && is_string($session['expires_at']) ? strtotime($session['expires_at']) : false;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $id = (string) $session['id'];

        try {
            Capsule::table(self::TABLE)->insert([
                'session_id' => $id,
                'invoice_id' => $invoiceId,
                'token' => (string) $session['token'],
                'amount' => $amount,
                'mode' => $mode,
                'attempt' => $attempt,
                'expires_at' => gmdate('Y-m-d H:i:s', $expires !== false ? $expires : $now + Settings::MIN_LIFETIME),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
        } catch (\PDOException $e) {
            // SQLSTATE 23000 is an integrity violation; only a row that now holds this session id makes it "stored".
            if (!self::isIntegrityViolation($e) || !Capsule::table(self::TABLE)->where('session_id', $id)->exists()) {
                throw $e;
            }
        }
    }

    private static function isIntegrityViolation(\PDOException $e): bool
    {
        $info = $e->errorInfo;

        return (is_array($info) && ($info[0] ?? null) === '23000') || (string) $e->getCode() === '23000';
    }

    /** Whether this module created a session for the invoice with this amount and mode. */
    public function has(int $invoiceId, int $amount, string $mode): bool
    {
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            return false;
        }

        return Capsule::table(self::TABLE)
            ->where('invoice_id', $invoiceId)
            ->where('amount', $amount)
            ->where('mode', $mode)
            ->exists();
    }
}
