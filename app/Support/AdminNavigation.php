<?php

namespace App\Support;

/**
 * The administrator navigation: sidebar groups, breadcrumbs and the command palette all read
 * this one list. Frequent daily tasks come first.
 *
 * @phpstan-type NavItem array{route: string, label: string, icon: string, active: list<string>}
 * @phpstan-type NavGroup array{label: string, items: list<NavItem>}
 */
final class AdminNavigation
{
    /** @return list<NavGroup> */
    public static function groups(): array
    {
        return [
            ['label' => 'Daily work', 'items' => [
                self::item('dashboard', 'Overview', 'layout-grid'),
                self::item('admin.customers.index', 'Customers', 'users', ['admin.customers.index', 'admin.billing.accounts*']),
                self::item('readings.record', 'Record reading', 'clipboard-document-check'),
                self::item('readings.source', 'Source meters', 'arrow-up-circle'),
                self::item('admin.payments.record', 'Record payment', 'banknotes'),
                self::item('admin.payments.mpesa', 'M-Pesa payments', 'device-phone-mobile'),
            ]],
            ['label' => 'Billing', 'items' => [
                self::item('admin.billing.run', 'Billing run', 'calendar-days'),
                self::item('admin.readings.corrections', 'Reading corrections', 'pencil-square'),
                self::item('admin.billing.tariffs', 'Tariffs', 'calculator'),
            ]],
            ['label' => 'Service', 'items' => [
                self::item('admin.service-fees.index', 'New service fees', 'wrench-screwdriver'),
                self::item('admin.disconnections.index', 'Disconnections', 'no-symbol'),
                self::item('admin.reconnections.index', 'Reconnections', 'arrow-path'),
                self::item('admin.messages.index', 'Messages', 'chat-bubble-left-right'),
            ]],
            ['label' => 'Reports', 'items' => [
                self::item('admin.reports.finance', 'Financial reports', 'banknotes'),
                self::item('admin.reports.water', 'Water statistics', 'chart-bar'),
                self::item('admin.reports.data-health', 'Data health', 'shield-check'),
            ]],
            ['label' => 'Administration', 'items' => [
                self::item('admin.customers.import', 'Import customers', 'arrow-up-tray'),
                self::item('admin.customers.cutover', 'Go-live checklist', 'clipboard-document-list'),
                self::item('admin.staff.index', 'Staff', 'user-group'),
                self::item('admin.activity.index', 'Activity log', 'clock'),
            ]],
        ];
    }

    /**
     * The group and item for the current route, for the breadcrumb.
     *
     * @return array{group: string, label: string}|null
     */
    public static function current(): ?array
    {
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                if (request()->routeIs(...$item['active'])) {
                    return ['group' => $group['label'], 'label' => $item['label']];
                }
            }
        }

        // Pages reached from the account menu rather than the sidebar.
        foreach (['profile.edit' => 'Profile', 'security.edit' => 'Security', 'appearance.edit' => 'Appearance'] as $route => $label) {
            if (request()->routeIs($route)) {
                return ['group' => 'Your account', 'label' => $label];
            }
        }

        return null;
    }

    /**
     * @param  list<string>|null  $active  route patterns that highlight this item
     * @return NavItem
     */
    private static function item(string $route, string $label, string $icon, ?array $active = null): array
    {
        return ['route' => $route, 'label' => $label, 'icon' => $icon, 'active' => $active ?? [$route]];
    }
}
