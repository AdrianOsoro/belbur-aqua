<?php

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\MpesaTransaction;
use App\Models\SmsMessage;
use App\Models\WorkOrder;
use App\Queries\CollectionsWorklist;
use App\Queries\DataHealthReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The administrator navigation: sidebar groups, breadcrumbs and the command palette all read
 * this one list. Frequent daily tasks come first.
 *
 * @phpstan-type NavItem array{route: string, label: string, icon: string, active: list<string>, tabs?: list<array{route: string, label: string}>}
 * @phpstan-type NavGroup array{label: string, items: list<NavItem>, collapsible?: bool}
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
                self::hub('Payments', 'banknotes', [
                    ['admin.payments.record', 'Record payment'],
                    ['admin.payments.mpesa', 'M-Pesa payments'],
                    ['admin.payments.reconcile', 'Check a statement'],
                ]),
                self::item('admin.jobs.index', 'Jobs', 'wrench', ['admin.jobs.*']),
                self::item('admin.approvals.index', 'Approvals', 'shield-check'),
                self::hub('Messages', 'chat-bubble-left-right', [
                    ['admin.messages.index', 'All messages'],
                    ['admin.messages.bills', 'Bill texts to approve'],
                    ['admin.messages.compose', 'New message'],
                ]),
            ]],
            ['label' => 'Billing', 'items' => [
                self::hub('Billing run', 'calendar-days', [
                    ['admin.billing.run', 'Billing run'],
                    ['admin.readings.corrections', 'Reading corrections'],
                    ['admin.readings.offline', 'Readings from phones'],
                ]),
                self::item('admin.billing.tariffs', 'Tariffs', 'calculator'),
                self::item('admin.billing.calculator', 'Bill calculator', 'banknotes'),
            ]],
            ['label' => 'Water service', 'items' => [
                self::hub('Collections', 'no-symbol', [
                    ['admin.disconnections.index', 'Disconnections'],
                    ['admin.reconnections.index', 'Reconnections'],
                ]),
                self::item('admin.service-fees.index', 'New connections', 'wrench-screwdriver'),
                self::hub('Water network', 'map', [
                    ['admin.interruptions.index', 'Interruptions'],
                    ['admin.meters.index', 'Meters'],
                    // Only with meter-health installed: without it there is nothing to show, and nothing changes.
                    ...(self::meterHealthInstalled() ? [['admin.meters.health', 'Meters to replace first']] : []),
                    ['readings.source', 'Source meters'],
                    ['admin.plant.index', 'Plant log'],
                ]),
            ]],
            ['label' => 'Reports', 'items' => [
                self::hub('Money flow', 'arrows-right-left', [
                    ['admin.money-flow', 'Money flow'],
                    ['admin.expenses.index', 'Expenses'],
                ]),
                self::item('admin.reports.finance', 'Financial reports', 'presentation-chart-line'),
                self::item('admin.reports.water', 'Water statistics', 'chart-bar'),
                self::item('admin.reports.wasreb', 'WASREB report', 'document-chart-bar'),
                self::item('admin.reports.data-health', 'Data health', 'shield-check'),
            ]],
            ['label' => 'Administration', 'collapsible' => true, 'items' => [
                self::item('admin.settings.index', 'Settings', 'cog-6-tooth'),
                self::item('admin.staff.index', 'Staff', 'user-group'),
                self::hub('Customer import', 'arrow-up-tray', [
                    ['admin.customers.import', 'Import customers'],
                    ['admin.customers.cutover', 'Go-live checklist'],
                ]),
                self::item('admin.activity.index', 'Activity log', 'clock'),
                self::item('admin.backups.index', 'Backups', 'circle-stack'),
                self::item('admin.system.index', 'System health', 'heart'),
            ]],
        ];
    }

    /**
     * The tabs of the current page's menu item, when it groups several pages (e.g. Payments: Record
     * payment, M-Pesa payments). Shown above the page so related screens are one click apart.
     *
     * @return list<array{route: string, label: string, active: bool}>
     */
    public static function tabs(): array
    {
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                if (($item['tabs'] ?? []) !== [] && request()->routeIs(...$item['active'])) {
                    return array_map(fn (array $tab) => $tab + ['active' => request()->routeIs($tab['route'])], $item['tabs']);
                }
            }
        }

        return [];
    }

    /**
     * Work waiting on each page, shown as a count beside the menu item. Cheap counts, cached for a
     * minute so every page load does not repeat them.
     *
     * @return array<string, int> route name => count, only where something is waiting
     */
    public static function badges(): array
    {
        $counts = self::routeCounts();

        // A menu item that groups several pages shows the total waiting across them.
        $badges = [];
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                $routes = array_column($item['tabs'] ?? [], 'route') ?: [$item['route']];
                $total = array_sum(array_map(fn (string $route) => $counts[$route] ?? 0, $routes));
                if ($total > 0) {
                    $badges[$item['route']] = $total;
                }
            }
        }

        return $badges;
    }

    /**
     * Where each menu item goes. An item grouping several pages opens the page with something waiting when
     * there is one (Messages with bill texts to approve opens that queue), so the count leads to the work;
     * otherwise its first page.
     *
     * @return array<string, string> item route => route to open
     */
    public static function destinations(): array
    {
        $counts = self::routeCounts();
        $destinations = [];
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                $waiting = collect($item['tabs'] ?? [])->first(fn (array $tab): bool => ($counts[$tab['route']] ?? 0) > 0);
                $destinations[$item['route']] = $waiting['route'] ?? $item['route'];
            }
        }

        return $destinations;
    }

    /**
     * What each badge adds up, for its tooltip: e.g. "28 Disconnections, 3 Reconnections" behind 31.
     *
     * @return array<string, string>
     */
    public static function badgeTitles(): array
    {
        $counts = self::routeCounts();
        $titles = [];
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                $parts = [];
                foreach ($item['tabs'] ?? [] as $tab) {
                    if (($counts[$tab['route']] ?? 0) > 0) {
                        $parts[] = $counts[$tab['route']].' '.$tab['label'];
                    }
                }
                if (count($parts) > 1) {
                    $titles[$item['route']] = implode(', ', $parts);
                }
            }
        }

        return $titles;
    }

    /**
     * Work waiting on each page, by route (cached for a minute).
     *
     * @return array<string, int>
     */
    public static function routeCounts(): array
    {
        return Cache::remember('admin-navigation-badges', 60, fn () => array_filter([
            'admin.jobs.index' => WorkOrder::query()->open()->count(),
            'admin.approvals.index' => ApprovalRequest::query()->where('status', ApprovalRequest::PENDING)->count(),
            'admin.payments.mpesa' => MpesaTransaction::query()->whereIn('status', [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW])->count(),
            'admin.messages.bills' => SmsMessage::query()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD)
                // Not texts for bills past their due date: they are skipped, not sent.
                ->where(fn ($q) => $q->where('subject_type', 'bill_correction')
                    ->orWhere(fn ($q) => $q->where('subject_type', 'bill')->whereIn('subject_id', DB::table('bills')->where('due_date', '>=', BusinessDate::today()->toDateString())->select('id'))))->count(),
            'admin.reconnections.index' => DB::table('reconnection_requests')->where('status', 'PENDING')->count(),
            'admin.disconnections.index' => DB::query()->fromSub(app(CollectionsWorklist::class)->dueForDisconnection(), 'due')->count(),
            // The website's health, backups and data checks: kept off the overview's Today list, so counted here.
            'admin.system.index' => count(SystemHealth::problems()),
            'admin.backups.index' => (BackupStatus::backupProblem() !== null ? 1 : 0) + (BackupStatus::restoreCheckProblem() !== null ? 1 : 0),
            'admin.reports.data-health' => (fn (array $h): int => $h['integrityFailures'] + $h['urgentIssues'])(app(DataHealthReport::class)->summary()),
        ]));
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
                    $tab = collect($item['tabs'] ?? [])->first(fn (array $tab) => request()->routeIs($tab['route']));

                    return ['group' => $group['label'], 'label' => $tab['label'] ?? $item['label']];
                }
            }
        }

        // Pages reached from the account menu rather than the sidebar.
        foreach (['profile.edit' => 'Profile', 'security.edit' => 'Security'] as $route => $label) {
            if (request()->routeIs($route)) {
                return ['group' => 'Your account', 'label' => $label];
            }
        }

        return null;
    }

    private static function meterHealthInstalled(): bool
    {
        $binary = (string) config('data-health.meter_health_binary');

        return is_file($binary) && is_executable($binary);
    }

    /**
     * One menu item for several related pages, shown as tabs; it opens the first.
     *
     * @param  list<array{0: string, 1: string}>  $tabs  [route, label]
     * @return NavItem
     */
    private static function hub(string $label, string $icon, array $tabs): array
    {
        return ['route' => $tabs[0][0], 'label' => $label, 'icon' => $icon, 'active' => array_column($tabs, 0),
            'tabs' => array_map(fn (array $tab) => ['route' => $tab[0], 'label' => $tab[1]], $tabs)];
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
