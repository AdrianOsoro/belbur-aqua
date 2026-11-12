# Deploying Belbur Aqua on AWS EC2 (Ubuntu)

A single Ubuntu 24.04 EC2 instance running nginx, PHP-FPM, PostgreSQL, a queue worker and the Laravel scheduler. Commands assume a deploy user called `belbur` and the app in `/var/www/belbur-aqua`.

## What the app needs to run

| Piece | Why | Section |
| --- | --- | --- |
| PHP 8.4 + nginx | the web app | 2, 5 |
| PostgreSQL 16+ with `pg_trgm` and `btree_gist` | all data; fast customer search; tariff periods per category | 3 |
| **Queue worker** (Supervisor) | customer imports, data health re-runs, text messages | 6 |
| **Scheduler** (cron) | nightly data health scan (02:00), daily SMS reminders and disconnection warnings (09:00) | 7 |
| **Backups** | the database and the private files (meter photos, import uploads) | 8 |

If the queue worker or the scheduler is not running, nothing breaks loudly: imports stay queued, messages are not sent and the data health page goes stale. Check both after every deploy (section 10).

## 1. Instance

- **Type:** `t3.small` (2 GB) is enough for a few thousand customers; use `t3.medium` beyond ~10,000 or if PostgreSQL runs on the same box with heavy reports.
- **Storage:** 30 GB gp3 EBS, encrypted.
- **Security group:** inbound 443 and 80 from anywhere; 22 only from your office IP. No database port open.
- **Elastic IP** so the address survives a restart; point your domain's A record at it.
- Enable **IMDSv2 only** (instance metadata) in the instance settings.

## 2. System packages

```sh
sudo apt update && sudo apt -y upgrade
sudo apt -y install nginx supervisor git unzip curl postgresql postgresql-contrib \
  software-properties-common unattended-upgrades fail2ban
sudo add-apt-repository -y ppa:ondrej/php && sudo apt update
sudo apt -y install php8.4-fpm php8.4-cli php8.4-pgsql php8.4-bcmath php8.4-mbstring php8.4-xml \
  php8.4-curl php8.4-zip php8.4-intl php8.4-gd
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash - && sudo apt -y install nodejs
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw enable
sudo dpkg-reconfigure -plow unattended-upgrades
```

Uploads: customer imports go up to 5 MB and meter photos up to 8 MB. In `/etc/php/8.4/fpm/php.ini` set `upload_max_filesize = 10M`, `post_max_size = 12M`, `memory_limit = 512M`, then `sudo systemctl restart php8.4-fpm`.

## 3. PostgreSQL

```sh
sudo -u postgres psql <<'SQL'
CREATE ROLE belbur LOGIN PASSWORD 'choose-a-long-random-password';
CREATE DATABASE belbur_aqua OWNER belbur;
\c belbur_aqua
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS btree_gist;
SQL
```

Creating `pg_trgm` as the `postgres` superuser up front means the app's migration does not need extra rights. Keep PostgreSQL listening on localhost only (the default). To use **Amazon RDS** instead, create a PostgreSQL 16 instance in the same VPC, run the same `CREATE EXTENSION` as the master user, and point `DB_HOST` at it; RDS then also handles database backups.

## 4. The application

```sh
sudo adduser --disabled-password --gecos "" belbur
sudo mkdir -p /var/www/belbur-aqua && sudo chown belbur:www-data /var/www/belbur-aqua
sudo -iu belbur
git clone https://github.com/<your-account>/belbur-aqua.git /var/www/belbur-aqua
cd /var/www/belbur-aqua
composer install --no-dev --optimize-autoloader
npm ci && npm run build
cp .env.example .env && php artisan key:generate
```

Edit `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://billing.example.co.ke
LOG_CHANNEL=daily
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=belbur_aqua
DB_USERNAME=belbur
DB_PASSWORD=choose-a-long-random-password

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
# nginx on the same server is the only proxy: trust no forwarded IP from anyone else.
TRUSTED_PROXIES=127.0.0.1
QUEUE_CONNECTION=database
CACHE_STORE=database

# Printed on bills and in text messages
BILLING_BUSINESS_NAME="Belbur Aqua Limited"
BILLING_BUSINESS_PHONE="0700 000 000"
BILLING_MPESA_PAYBILL=522533
BILLING_MPESA_ACCOUNT=8104670
BILLING_KRA_PIN=P0XXXXXXXXK
BILLING_SLOGAN="Connecting Communities to Clean Water"

# Text messages (Africa's Talking). Leave the key empty to only log messages.
AFRICASTALKING_USERNAME=your-username
AFRICASTALKING_API_KEY=
AFRICASTALKING_FROM=
AFRICASTALKING_SANDBOX=false

# First administrator (used once by AdminUserSeeder)
BELBUR_ADMIN_EMAIL=admin@example.co.ke
BELBUR_ADMIN_NAME="Belbur Administrator"
BELBUR_ADMIN_PASSWORD=at-least-12-characters
```

Most of these (business details, collection rules, message wording and which texts are sent) can now be changed by an administrator on **Administration → Settings** without a redeploy; a value saved there overrides `.env`. Collection rules (defaults shown) can also be set here: `BILLING_DISCONNECT_AFTER_DAYS=30`, `BILLING_DISCONNECT_MIN_ARREARS=1000.00`, `BILLING_REMINDER_AFTER_DAYS=7`, `BILLING_ESTIMATE_MAX_CONSECUTIVE=2`. Each message type can be switched off, for example `SMS_SEND_BILL_ISSUED=false`.

Then:

```sh
php artisan migrate --force
php artisan db:seed --class=AdminUserSeeder --force
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan view:cache
chmod -R ug+rwX storage bootstrap/cache && sudo chgrp -R www-data storage bootstrap/cache
```

Sign in as the administrator and add the rest of the staff under **Administration → Staff**. Remove `BELBUR_ADMIN_PASSWORD` from `.env` afterwards.

## 5. nginx and HTTPS

`/etc/nginx/sites-available/belbur-aqua`:

```nginx
server {
    listen 80;
    server_name billing.example.co.ke;
    root /var/www/belbur-aqua/public;
    index index.php;
    client_max_body_size 12M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_read_timeout 120;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

```sh
sudo ln -s /etc/nginx/sites-available/belbur-aqua /etc/nginx/sites-enabled/ && sudo rm /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo apt -y install certbot python3-certbot-nginx && sudo certbot --nginx -d billing.example.co.ke
```

Certbot installs automatic renewal.

## 6. Queue worker (Supervisor)

`/etc/supervisor/conf.d/belbur-queue.conf`:

```ini
[program:belbur-queue]
command=php /var/www/belbur-aqua/artisan queue:work --sleep=3 --tries=3 --max-time=3600
user=belbur
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=960
redirect_stderr=true
stdout_logfile=/var/www/belbur-aqua/storage/logs/queue.log
```

```sh
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

`stopwaitsecs=960` lets a long customer import finish before a restart; it matches the queue's `retry_after` (`DB_QUEUE_RETRY_AFTER`, 960 s), which must stay longer than the longest job (900 s). Jobs set their own retry counts (imports and scans run once; text messages retry twice).

## 7. Scheduler (cron)

The scheduler runs, each day (Nairobi time): `data-health:scan` at 02:00, `collections:review-plans` at 08:30 (payment plans kept or broken, instalment reminders, and, when `BILLING_AUTO_FIELD_AFTER_DAYS` or the matching setting is above 0, adding warned customers to the field job list), and `sms:collections` at 09:00 (overdue reminders and disconnection warnings).

```sh
sudo -iu belbur crontab -e
# add:
* * * * * cd /var/www/belbur-aqua && php artisan schedule:run >> /dev/null 2>&1
```

Check with `php artisan schedule:list`: it shows `data-health:scan` at 02:00 and `sms:collections` at 09:00 Nairobi time (23:00 and 06:00 UTC).

## 8. Backups

Financial records must be recoverable. Do all three:

1. **Nightly database dump to S3** (skip if using RDS automated backups). Create an S3 bucket with versioning and a lifecycle rule (e.g. keep 90 days), and an IAM role for the instance allowed to `s3:PutObject` on it. Install the AWS CLI (`sudo snap install aws-cli --classic`), then as `belbur`:

   ```sh
   # /home/belbur/backup.sh
   set -euo pipefail
   stamp=$(date -u +%Y%m%dT%H%M%SZ)
   PGPASSWORD="$DB_PASSWORD" pg_dump -h 127.0.0.1 -U belbur -Fc belbur_aqua > /tmp/belbur-$stamp.dump
   aws s3 cp /tmp/belbur-$stamp.dump s3://your-backup-bucket/db/ && rm /tmp/belbur-$stamp.dump
   aws s3 sync /var/www/belbur-aqua/storage/app/private s3://your-backup-bucket/files/ --exclude "livewire-tmp/*"
   ```

   Cron it for 01:30 (before the 02:00 health scan): `30 22 * * * DB_PASSWORD=... /home/belbur/backup.sh` (22:30 UTC).
2. **EBS snapshots** of the volume daily via Amazon Data Lifecycle Manager, kept 14 days.
3. **Test a restore** before go-live and then quarterly: `pg_restore -d a_scratch_db belbur-<stamp>.dump`, then sign in against it.

`storage/app/private` holds meter photos (`reading-photos`) and the original customer import files (`customer-imports`); both are only in this directory and the backups.

## 9. Deploying an update

```sh
cd /var/www/belbur-aqua
php artisan down --retry=60
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
php artisan up
```

`queue:restart` makes the worker load the new code once its current job finishes. **Take a database backup before any release with migrations**; some (for example dropping retired tables) cannot be undone from the app.

## 10. After every deploy, check

- `sudo supervisorctl status belbur-queue` shows RUNNING.
- `php artisan schedule:list` lists both scheduled commands.
- **Reports → Data health → Re-run checks** finishes within a minute (proves the worker runs). System integrity should be all passed.
- **Administration → Messages** shows messages as *Sent* once Africa's Talking is configured (or *Logged* if intentionally not).
- `storage/logs/laravel-*.log` has no new errors.

## 11. Security notes

- Set `TRUSTED_PROXIES=127.0.0.1` (or your load balancer's address range). The default `*` lets any visitor fake their IP address, which weakens sign-in rate limiting.

- Keep `APP_DEBUG=false`; never commit `.env`. `APP_KEY` encrypts stored import rows; losing it makes them unreadable, so keep a copy in a password manager.
- Staff sign in with email and password; encourage two-factor authentication under Settings → Security. Deactivate leavers under Administration → Staff (they are signed out at once).
- Meter photos and import files are private and served only through the app to signed-in staff.
- `fail2ban` protects SSH; Laravel rate-limits sign-in attempts.

## 12. M-Pesa payments

Belbur collects through **KCB's Paybill 522533** into bank account **8104670**, so every customer types the same account number. Bills and texts say "Paybill 522533, Account 8104670" (`BILLING_MPESA_PAYBILL`, `BILLING_MPESA_ACCOUNT`) and show the customer's own number for reference.

**Statement import (now):** Payments → M-Pesa payments takes the collection account statement saved as CSV (KCB's statement, or an M-Pesa portal export). It finds the M-Pesa code, payer phone and name in each line and matches the customer by, in order: an account reference such as `8104670#CUS-0042` (if KCB passes it through), the payer's full phone number (exactly one customer), otherwise it waits under *Needs attention* with customers suggested by name. One M-Pesa payment can be **split** between several customers (someone paying for more than one meter). Nothing is recorded until an administrator confirms, and a receipt is never recorded twice for the same customer.

**Automatic notifications (later):** with a bank Paybill, Safaricom's Daraja C2B notifications go to KCB, not to Belbur. Ask KCB about payment notifications (IPN/API) for collection account 8104670; they can feed the same matching and queue. With a Paybill of Belbur's own, the Daraja set-up below applies and customers can pay with their customer number as the account:

```dotenv
MPESA_ENVIRONMENT=production
MPESA_SHORTCODE=<Belbur's own Paybill>
MPESA_CONSUMER_KEY=...from the Daraja app...
MPESA_CONSUMER_SECRET=...
MPESA_CALLBACK_TOKEN=a-random-secret-of-at-least-32-characters
MPESA_C2B_ENABLED=true
```

```sh
php artisan config:cache
php artisan mpesa:register-urls      # tells Safaricom where to send each payment
php artisan mpesa:system-user        # the account automatic payments are recorded as
```

Then clear `BILLING_MPESA_ACCOUNT` so bills tell customers to use their customer number.

## 13. Text messages

**Delivery reports.** In the Africa's Talking dashboard set the delivery-reports callback to `https://<your site>/sms/delivery/<SMS_INBOUND_TOKEN>` (the same secret). Each text then shows *Delivered*, or *Failed* with the reason in plain words (phone off, blocked promotional texts, no credit), and texts that did not arrive this week appear on the dashboard's Today list. The dashboard also warns when the credit falls below `SMS_LOW_BALANCE` (default KES 500, also on Settings → Text messages).

**Bill texts wait for approval.** With `SMS_BILL_REVIEW=true` (the default) no bill is texted until an administrator approves it on *Messages → Bill texts to approve*, which shows each reading next to the meter's usual use and marks the ones to check. Correcting a reading updates its waiting text.

**Customers texting in.** Set `SMS_INBOUND_TOKEN` to a random secret of at least 32 characters and, in the Africa's Talking dashboard, set the incoming-messages callback to `https://<your site>/sms/inbound/<that token>`. A customer who texts `BAL` gets their balance and payment details back; any other text gets a short help reply. One reply per number every ten minutes; numbers on no account get no reply.

Belbur already has an Africa's Talking account: put its username and API key in `.env` (`AFRICASTALKING_USERNAME`, `AFRICASTALKING_API_KEY`, `AFRICASTALKING_SANDBOX=false`). Ask Africa's Talking for a registered sender ID for transactional messages; customers who blocked promotional texts ("UserInBlacklist") are otherwise not reached. Bill texts wait on the billing run for review (`SMS_BILL_REVIEW=true`); wording is in `config/sms.php` → `templates`, kept to plain characters so each SMS part holds 160 characters.
