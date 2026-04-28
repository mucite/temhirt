<?php

namespace App\Support;

/**
 * Per-request school identity. Set by the AuthSchool middleware once we
 * resolve the visitor's session, read by every model with a `school_id`
 * column to:
 *
 *   1. Auto-scope SELECT queries to the current school (global scope).
 *   2. Reject INSERT/UPDATE that would write rows belonging to another
 *      school (saving event).
 *
 * When the context is not set (CLI commands, queue workers, signup,
 * webhooks), models behave normally — no scope, no guard. So tinker,
 * seeders, and Chapa webhooks keep working.
 *
 * This is a static class deliberately. Laravel's container would also
 * work, but a static singleton means model boot hooks can read it
 * without dependency injection plumbing on every model class.
 */
final class TenantContext
{
    private static ?string $schoolId = null;

    public static function set(string $id): void
    {
        self::$schoolId = $id;
    }

    public static function clear(): void
    {
        self::$schoolId = null;
    }

    public static function get(): ?string
    {
        return self::$schoolId;
    }

    public static function isSet(): bool
    {
        return self::$schoolId !== null;
    }

    /**
     * Run a closure outside any tenant scope (useful for cross-school
     * lookups in privileged code paths — e.g., the Chapa webhook needs
     * to find the right school by tx_ref before context is set).
     */
    public static function runWithout(\Closure $cb): mixed
    {
        $prev = self::$schoolId;
        self::$schoolId = null;
        try {
            return $cb();
        } finally {
            self::$schoolId = $prev;
        }
    }
}
