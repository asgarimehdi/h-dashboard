<?php

namespace App\Support;

/**
 * Presentation edition feature switches (#2411).
 *
 * Tickets and Zabbix are disabled by default on the preview edition. Every
 * server-side gate reads these helpers instead of the config directly, and
 * every gate fails closed: a disabled feature answers with a normal 404
 * (API requests render ApiError::notFound() through the exception handler).
 */
final class Features
{
    public static function ticketsEnabled(): bool
    {
        return (bool) config('features.tickets', false);
    }

    public static function zabbixEnabled(): bool
    {
        return (bool) config('features.zabbix', false);
    }

    /**
     * Help sections owned by a disabled feature. The registry in
     * config/help.php stays intact; only the modal's visible section list is
     * filtered at render time.
     *
     * @return list<string>
     */
    public static function disabledHelpSections(): array
    {
        $sections = [];

        if (! self::ticketsEnabled()) {
            $sections[] = 'tickets';
        }

        if (! self::zabbixEnabled()) {
            array_push($sections, 'networks', 'wireless', 'zabbix-devices');
        }

        return $sections;
    }

    /**
     * Whether a help section should be visible in the current edition.
     */
    public static function helpSectionEnabled(string $section): bool
    {
        return ! in_array($section, self::disabledHelpSections(), true);
    }

    /**
     * Fail-closed guard for Livewire component boot()/actions that are also
     * reachable through `/livewire/update` (which bypasses route middleware).
     */
    public static function ensureTicketsEnabled(): void
    {
        abort_unless(self::ticketsEnabled(), 404);
    }

    public static function ensureZabbixEnabled(): void
    {
        abort_unless(self::zabbixEnabled(), 404);
    }
}
