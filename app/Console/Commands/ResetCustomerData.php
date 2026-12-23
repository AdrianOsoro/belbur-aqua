<?php

namespace App\Console\Commands;

use App\Imports\Customers\CustomerDataReset;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** DEPLOYMENT.md §17, "Importing the customers again". */
final class ResetCustomerData extends Command
{
    protected $signature = 'customers:reset
        {--by= : The administrator doing it (email): recorded in the activity log}
        {--force : Clear the data; without it, only show what would be cleared}
        {--confirm= : In production, type RESET <number> CUSTOMERS, with the number the dry run shows}';

    protected $description = 'Clear the customer data to import it again from the Google Sheet (staff, settings and tariffs stay)';

    /** In production, a backup of the database must have finished this recently. */
    public const BACKUP_WITHIN_MINUTES = 60;

    public function handle(CustomerDataReset $reset): int
    {
        $admin = User::query()->where('email', (string) $this->option('by'))->where('role', 'ADMIN')->where('active', true)->first();
        if ($admin === null) {
            $this->error('Say who is doing it: --by=<the email of an active administrator>.');

            return self::INVALID;
        }
        $customers = DB::table('customers')->count();
        $plan = $reset->plan();
        if ($plan === []) {
            $this->info('There is no customer data to clear.');

            return self::SUCCESS;
        }
        $this->table(['Table', 'Rows'], collect($plan)->map(fn (int $n, string $table) => [$table, $n])->values()->all());
        $this->line('Kept: staff and their sign-in, settings, zones, tariffs, plant meters, expenses, cash deposits, the activity log and the texts already sent.');
        if (! $this->option('force')) {
            $this->comment('Dry run: nothing changed. To clear it, run again with --force'.(app()->isProduction() ? " --confirm=\"RESET {$customers} CUSTOMERS\"" : '').'.');

            return self::SUCCESS;
        }
        if (app()->isProduction()) {
            if ($this->option('confirm') !== "RESET {$customers} CUSTOMERS") {
                $this->error("Not cleared. Type --confirm=\"RESET {$customers} CUSTOMERS\" (the number of customers now).");

                return self::FAILURE;
            }
            $backup = DB::table('backup_reports')->where('kind', 'BACKUP')->where('status', 'OK')->latest('finished_at')->first();
            $since = CarbonImmutable::now()->subMinutes(self::BACKUP_WITHIN_MINUTES);
            if ($backup === null || CarbonImmutable::parse($backup->finished_at)->lessThan($since)) {
                $this->error('Not cleared: no backup finished in the last '.self::BACKUP_WITHIN_MINUTES.' minutes. Run sudo -u belbur /opt/belbur-backup/belbur-backup.sh, check it shows on Administration → Backups, then run this again.');

                return self::FAILURE;
            }
            $this->line('Backup: '.$backup->location.' (finished '.CarbonImmutable::parse($backup->finished_at)->diffForHumans().').');
        }
        Auth::setUser($admin);
        $cleared = $reset->run($admin->name);
        $this->info('Cleared '.array_sum($cleared).' rows: '.$customers.' customers and their records. Import the customers again on Customer import (DEPLOYMENT.md §17).');

        return self::SUCCESS;
    }
}
