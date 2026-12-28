# Deploying Belbur Aqua on AWS (Lightsail or EC2, Ubuntu)

A single Ubuntu 24.04 server on **Amazon Lightsail** (the plan chosen for go-live) or **EC2**, running nginx, PHP-FPM, PostgreSQL, a queue worker and the Laravel scheduler. Commands assume a deploy user called `belbur` and the app in `/var/www/belbur-aqua`.

## What the app needs to run

| Piece | Why | Section |
| --- | --- | --- |
| PHP 8.4 + nginx | the web app | 2, 5 |
| PostgreSQL 16+ with `pg_trgm` and `btree_gist` | all data; fast customer search; tariff periods per category | 3 |
| **Queue worker** (Supervisor) | customer imports, data health re-runs, text messages | 6 |
| **Scheduler** (cron) | month-end estimates, payment plans, reminders and warnings, reconnections, health checks (full list in §7) | 7 |
| **Backups** | the database and the private files (meter photos, import uploads) | 8 |

If the queue worker or the scheduler is not running, nothing breaks loudly: imports stay queued, messages are not sent and the data health page goes stale. Check both after every deploy (section 10).

## 1. Server

- **Image: Ubuntu 24.04 LTS**, chosen explicitly. Newer images (26.04) are offered as the default, but PHP 8.4 comes from the `ondrej/php` PPA (§2), which had no packages for 26.04 in November 2026; 26.04's own PHP is 8.5, which CI does not test. Check the PPA lists your release before choosing another.
- **Size:** 2 GB of memory is enough for a few thousand customers (300 customers use a small fraction of it); use 4 GB beyond ~10,000 or for heavy reports. The swap file in §2 is still needed.

Everything else from §2 on is the same on both. Only this section, the backup credentials and the whole-server copies (§8) differ.

### Lightsail (chosen for go-live)

One fixed monthly price (the 2 GB plan: $12 a month in December 2026) that includes the disk, a static IP and 3 TB of data transfer.

- **Create the instance:** platform **Linux**, **OS Only**, **Ubuntu 24** (24.04 LTS); networking **dual-stack** (IPv4 and IPv6); the **2 GB** general-purpose plan. **Region: Mumbai (`ap-south-1`)**, the nearest Lightsail region to Kenya (Lightsail has no Cape Town region). Under the SSH key pair choose **Upload key** (your own public key) or **Create custom key**; you sign in as `ubuntu`.
- **Disk:** the plan's 60 GB system disk. Lightsail documents encryption at rest for *attached* disks and for snapshots ("encrypted at rest by default, using keys that Lightsail manages"), but not for the system disk. The S3 backups are encrypted (§8). If the live database must be encrypted at rest too, attach a Lightsail disk (*Storage → Create disk*, same Availability Zone) and keep PostgreSQL's data directory and `storage/app/private` on it.
- **Static IP:** in the left menu, **Networking → Create static IP**, choosing the instance to attach it to (free while attached), so the address survives a stop and start. Point your domain's A record at it. Delete a static IP you stop using: an unattached one is charged.
- **Firewall** (the instance's **Networking** tab): an OS-only instance starts with SSH 22 and HTTP 80 open to everyone, on both the **IPv4** and the **IPv6** firewall (they are separate lists). On **each**: add **HTTPS** 443, and edit SSH to **Restrict to IP address** with your office IP (IPv6 takes a CIDR range; or delete the IPv6 SSH rule). No database port. When restricting SSH, tick **Allow Lightsail browser SSH/RDP** only if you want to sign in from the Lightsail console.
- **Automatic snapshots:** the instance's **Snapshots** tab → **Automatic snapshots** → on (daily; the latest seven are kept; $0.05 per GB-month). An attached disk is included in the instance's snapshots. This is the whole-server copy of §8.
- **Bigger later:** take a snapshot, choose **Create new instance** from it on a larger plan (never a smaller one), then detach the static IP from the old instance and attach it to the new one. Snapshots can also be exported to EC2 in the same region (**Export to Amazon EC2**).
- **The CPU is burstable:** fine for this app's short busy moments (a billing run, a PDF batch). If the **Metrics** tab's **CPU utilization** graph stays in the *burstable zone* for long periods, the instance runs out of burst capacity and slows to the *sustainable zone*: move to the next plan.

### EC2 (alternative)

More choice (Cape Town `af-south-1`, the closest AWS region to Kenya) at roughly twice the monthly cost for the same size.

- **Type:** `t3.small` (2 GB); `t3.medium` beyond ~10,000 customers. Not the ARM (Graviton) `t4g` types: the Rust tools and Typst are installed as x86_64 binaries and `deploy/fetch-rust-tools.sh` and `deploy/fetch-typst.sh` stop on any other machine.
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
curl -fsSL https://deb.nodesource.com/setup_24.x | sudo -E bash - && sudo apt -y install nodejs
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw enable
sudo dpkg-reconfigure -plow unattended-upgrades
# 2 GB of swap, so a busy moment slows the server down instead of the kernel killing PostgreSQL.
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab && echo 'vm.swappiness=10' | sudo tee /etc/sysctl.d/99-swap.conf
```

**Security updates.** Ubuntu's automatic updates skip the PHP packages (they come from the `ondrej/php` PPA) and never restart the server, so kernel fixes wait for a reboot nobody does. In `/etc/apt/apt.conf.d/50unattended-upgrades` add `"origin=LP-PPA-ondrej-php";` to `Unattended-Upgrade::Origins-Pattern`, and set `Unattended-Upgrade::Automatic-Reboot "true";` with `Unattended-Upgrade::Automatic-Reboot-Time "01:00";` (UTC: 04:00 in Nairobi, after the backup and the data health scan). Check `systemctl is-enabled nginx php8.4-fpm postgresql supervisor cron` says `enabled` for each, so everything comes back after the reboot.

**PHP.** Customer imports go up to 5 MB and meter photos up to 8 MB. In `/etc/php/8.4/fpm/php.ini` set `upload_max_filesize = 10M`, `post_max_size = 12M`, `memory_limit = 256M`. In `/etc/php/8.4/fpm/pool.d/www.conf` set `user = belbur` and `group = www-data` (keep `listen.owner = www-data`), `pm.max_children = 4` and `request_terminate_timeout = 310`. The web app then runs as the same user as the queue worker and the scheduler: otherwise whichever writes the day's log file first locks the other out of it, and errors are lost. Then `sudo systemctl restart php8.4-fpm`.

PHP's code cache is too small for the app as it ships: its 8 MB for shared text filled up, so each worker kept its own copy, and code replaced by a deploy stays in the cache until it is full. In `/etc/php/8.4/fpm/conf.d/99-belbur.ini`, then `sudo php-fpm8.4 -t && sudo systemctl reload php8.4-fpm`:

```ini
opcache.memory_consumption = 192
opcache.interned_strings_buffer = 32
```

**PostgreSQL** on a 2 GB server: in `/etc/postgresql/16/main/postgresql.conf` (your version number) set `shared_buffers = 256MB` and `log_min_duration_statement = 500ms` (slow queries go to the PostgreSQL log), then `sudo systemctl restart postgresql`. Also turn off JIT compilation: `sudo -u postgres psql -c "ALTER SYSTEM SET jit = off" -c "SELECT pg_reload_conf()"`. The app's queries are small, but PostgreSQL overestimates a month series (`generate_series`) and compiled the water-balance query every time: 300 ms on the server, of which running it took 7 ms (the Water, Money flow and Plant pages).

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
cp .env.example .env && chmod 640 .env && php artisan key:generate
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

# Email for "Forgot password" links (section 16): Amazon SES's SMTP interface
MAIL_MAILER=smtp
MAIL_HOST=email-smtp.eu-west-1.amazonaws.com
MAIL_PORT=587
MAIL_SCHEME=smtp
MAIL_USERNAME=<SES SMTP username>
MAIL_PASSWORD=<SES SMTP password>
MAIL_FROM_ADDRESS=no-reply@billing.example.co.ke
MAIL_FROM_NAME="Belbur Aqua"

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
php artisan optimize
chmod -R ug+rwX storage bootstrap/cache && sudo chgrp -R www-data storage bootstrap/cache
chmod 640 .env bootstrap/cache/config.php   # both hold every secret
```

Sign in as the administrator and add the rest of the staff under **Administration → Staff**. Remove `BELBUR_ADMIN_PASSWORD` from `.env` afterwards. Have an authenticator app ready on your phone first: in production the first sign-in goes straight to *Security settings*, asks for the password again, and allows no other page until two-factor sign-in or a passkey is set up (§15).

**A demo or staging server** (fake data for someone to try the app) differs in three ways. The demo seeders make up names with Faker, which `--no-dev` leaves out, and they refuse `APP_ENV=production`: install with dev packages for the seeding, run each as `APP_ENV=staging php artisan db:seed --class=<Seeder> --force` in the order README.md gives, then `composer install --no-dev --optimize-autoloader` again and `php artisan optimize`. Keep SMS and M-Pesa on sandbox with no keys and `MAIL_MAILER=log`, so nothing reaches a real customer. Never load real customer data onto it.

## 5. nginx and HTTPS

`/etc/nginx/sites-available/belbur-aqua`:

```nginx
# Callbacks, customers' statement links and password links carry a secret in the path: keep them out of the access log.
map $request_uri $belbur_loggable {
    ~^/(mpesa|kcb|sms|backups/report|s|reset-password)/  0;
    default                         1;
}

server {
    listen 80;
    listen [::]:80;
    server_name billing.example.co.ke;
    root /var/www/belbur-aqua/public;
    index index.php;
    client_max_body_size 12M;
    access_log /var/log/nginx/access.log combined if=$belbur_loggable;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    # Browsers then refuse plain http for a year (they ignore it until the certbot step below adds HTTPS).
    add_header Strict-Transport-Security "max-age=31536000" always;
    # No other site may frame a page or change where its links point; the app never asks for the microphone or location.
    add_header Content-Security-Policy "base-uri 'self'; frame-ancestors 'self'" always;
    add_header Permissions-Policy "geolocation=(), microphone=(), usb=()" always;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    # Vite's built files carry a hash in their names, so a new build is a new name: browsers may keep them a year.
    # (An add_header here replaces the server's, so the security headers are repeated.)
    location ^~ /build/ {
        try_files $uri =404;
        access_log off;
        add_header Cache-Control "public, max-age=31536000, immutable" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Strict-Transport-Security "max-age=31536000" always;
    }
    # The logos keep their names, so a week, not a year.
    location ^~ /images/ {
        try_files $uri =404;
        access_log off;
        add_header Cache-Control "public, max-age=604800" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Strict-Transport-Security "max-age=31536000" always;
    }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        # Long bulk work (estimating, go-live confirmations) runs in the queue; this limit is a safety margin
        # above any page action, so the administrator never sees an error while work carries on behind it.
        fastcgi_read_timeout 310;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

`/etc/nginx/conf.d/belbur-compression.conf` compresses more than HTML: Ubuntu's nginx turns `gzip` on for
`text/html` only, so the stylesheet (about 440 KB, 45 KB compressed) and the Livewire and Flux scripts went
out in full, a slow first page on a phone connection:

```nginx
gzip_vary on;
gzip_proxied any;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_types text/plain text/css text/javascript application/javascript application/json application/xml image/svg+xml;
```

Brotli, beside gzip, makes them 5–15% smaller again for every browser that asks for it (all current ones):
`sudo apt install libnginx-mod-http-brotli-filter`, then `/etc/nginx/conf.d/belbur-brotli.conf`:

```nginx
brotli on;
brotli_comp_level 5;
brotli_min_length 1024;
brotli_types text/plain text/css text/javascript application/javascript application/json application/xml image/svg+xml;
```

`/etc/nginx/conf.d/belbur-connections.conf` keeps a connection open between clicks (nginx closes it after
75 s by default, and the next click then waits for a new TCP and TLS handshake, two more trips to the server):

```nginx
keepalive_timeout 300s;
ssl_session_timeout 1d;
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
command=php -d memory_limit=512M /var/www/belbur-aqua/artisan queue:work --sleep=3 --tries=3 --max-time=3600 --memory=256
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

The scheduler runs (Nairobi time; AUTOMATION.md explains each):

| When | Task |
|---|---|
| 02:00 | `data-health:scan` |
| 03:00, 03:10, 03:15 | housekeeping: expired cache rows, failed jobs older than 30 days, used password-reset links |
| 06:00 | `billing:month-end` (estimates unread meters, closes the month) |
| 06:30 | `jobs:recurring` |
| 07:30 | `admin:digest` |
| 08:30 | `collections:review-plans` |
| 08:45 | `sms:retry-failed` |
| 09:00 | `sms:collections` (overdue reminders and disconnection warnings) |
| 09:30 | `collections:field-list` |
| every 10 min | `reconnections:advance` |
| every 15 min | `sms:recover` |
| every 5 min | the scheduler and queue heartbeats |
| hourly 07:00–21:00 | `system:alert` |

```sh
sudo -iu belbur crontab -e
# add:
* * * * * cd /var/www/belbur-aqua && php artisan schedule:run >> /dev/null 2>&1
```

Check with `php artisan schedule:list`: it shows every row of the table above, in UTC (three hours earlier: `data-health:scan` at 23:00, `sms:collections` at 06:00).

## 8. Backups

Financial records must be recoverable. The backup is two shell scripts in `deploy/backup/`, run by cron outside the PHP app so they keep working when the app does not. They report each run to the app; *Administration → Backups* shows the history and the dashboard's Today list warns when a backup is missing or failed.

| What | When (Nairobi) | Where it goes |
|---|---|---|
| `belbur-backup.sh`: `pg_dump` of the database, checked and checksummed, plus meter photos and import files with a manifest of their checksums | nightly 01:30 | S3 bucket; last 3 nights also in `/var/backups/belbur` |
| `belbur-restore-check.sh`: newest backup downloaded from S3, restored into a scratch database, row counts compared with the live database, its money checked (no payment or bill allocated beyond its amount), the 20 newest meter photos it refers to looked up in the file backup, every file in the backup's manifest looked up in S3, and 20 of them, chosen at random, downloaded and checked against their checksums | Sundays 03:30 | nothing kept; the scratch database is deleted |

**1. S3 bucket.** Create a private bucket in the server's region (Mumbai, `ap-south-1`, for Lightsail) with *Block all public access*, *Versioning* on, default encryption (SSE-S3), and two lifecycle rules. **Prefix `db/`** (the nightly database dumps): expire current versions after 90 days and noncurrent versions after 30. **Prefix `files/`** (meter photos and import files): expire noncurrent versions after 30 days only, never current ones. The backup never deletes a photo (`aws s3 sync` without `--delete`) and the weekly restore check fails if any file its manifest lists is missing, so a bucket-wide 90-day expiry would delete photos that are still needed and fail that check every week. Give **prefix `seals/`** no rule at all: the copies of the nightly seals are kept for good. Use a regular S3 bucket, not a Lightsail bucket: the lifecycle rules and the IAM policy below are S3 features, and Lightsail buckets are a separate, deliberately minimal service. Give the server only this (no `s3:DeleteObject`, so a compromised server cannot erase the backups; versioning keeps anything overwritten):

```json
{"Version": "2012-10-17", "Statement": [
  {"Effect": "Allow", "Action": ["s3:PutObject", "s3:GetObject"], "Resource": "arn:aws:s3:::your-backup-bucket/*"},
  {"Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::your-backup-bucket"}
]}
```

How the server gets it:

- **Lightsail:** an instance cannot take an EC2-style IAM role for your own S3 buckets (Lightsail's instance-to-bucket access covers only Lightsail buckets), so create an **IAM user** called `belbur-backup` with no console access, attach only the policy above, and create one access key (*Security credentials → Create access key → Application running outside AWS*). Put it in `/etc/belbur-backup.env` (step 3) as the three `export AWS_…` lines `backup.env.example` shows. That file is readable by root and `belbur` only. Delete the key and make a new one if the server is ever compromised or rebuilt.
- **EC2:** attach the policy to the instance's **IAM role**; no key is stored on the server.

**2. Read-only database role.** The backup never uses the app's password:

```sh
sudo apt -y install jq && sudo snap install aws-cli --classic
sudo -u postgres psql -c "CREATE ROLE belbur_backup LOGIN PASSWORD '<long random password>'" -c "GRANT pg_read_all_data TO belbur_backup"
sudo -iu belbur sh -c 'echo "127.0.0.1:5432:belbur_aqua:belbur_backup:<that password>" > ~/.pgpass && chmod 600 ~/.pgpass'
```

**3. Install the scripts** to a root-owned directory (never run them from `/var/www`, which the `belbur` user can change, because the restore check runs as root):

```sh
sudo install -d -o root -g root -m 755 /opt/belbur-backup
sudo install -o root -g root -m 755 deploy/backup/belbur-backup.sh deploy/backup/belbur-restore-check.sh /opt/belbur-backup/
sudo install -o root -g belbur -m 640 deploy/backup/backup.env.example /etc/belbur-backup.env   # then edit it
sudo install -d -o belbur -g belbur -m 700 /var/backups/belbur
sudo install -o belbur -g adm -m 640 /dev/null /var/log/belbur-backup.log
sudo install -o root -g root -m 644 deploy/backup/belbur-backup.cron /etc/cron.d/belbur-backup
printf '/var/log/belbur-backup.log {\n  weekly\n  rotate 8\n  compress\n  missingok\n  notifempty\n  create 640 belbur adm\n}\n' | sudo tee /etc/logrotate.d/belbur-backup
```

Re-run the `install` lines for the scripts after a release that changes them.

With `ledger-seal` 0.2.0 or later installed (§12), also give the restore check its own root-owned copy, and again after an update: `sudo install -o root -g root -m 755 bin/ledger-seal /opt/belbur-backup/`. Each night's backup copies that night's seal to `seals/` in the bucket, where the server cannot delete it, and the weekly check compares the app's seals with those copies: a night removed or rewritten in the database fails the check and shows on *Administration → Backups* (dismissing that alert hides it there; the check still fails until its cause is dealt with). After a real restore the nights since that backup are gone for a good reason: put each in `/etc/belbur-seals-accepted`, as `YYYY-MM-DD <root>` (both are in the copy's name), or the check keeps failing.

The restore check does **not** restore as the `postgres` superuser. The checksum is stored in the same bucket as the dump, so it only catches damage, not a dump replaced on purpose. The script therefore creates a system account and database role called `belbur_restore` with no special rights the first time it runs. That role owns the scratch database, restores the dump into it and counts the rows. A doctored dump then cannot run commands on the server. Anyone with the server's S3 write access could still plant a bad backup, so use those credentials (the IAM user's key, or the instance role) for this server only.

**4. Reporting.** Put a random secret of at least 32 characters (`openssl rand -hex 32`) in the app's `.env` as `BACKUP_REPORT_TOKEN`, run `php artisan config:cache`, and set `BACKUP_REPORT_URL=https://<your site>/backups/report/<that secret>` in `/etc/belbur-backup.env`.

**5. Try it now** rather than waiting for the night: `sudo -u belbur /opt/belbur-backup/belbur-backup.sh`, then `sudo /opt/belbur-backup/belbur-restore-check.sh`. Both appear on *Administration → Backups*. Failures also go to `/var/log/belbur-backup.log` and the system log (`journalctl -t belbur-backup`).

**Restoring for real** (after data loss): stop the queue worker and put the app in maintenance mode, download the dump (`aws s3 cp s3://your-backup-bucket/db/<yyyy>/<mm>/belbur-<stamp>.dump .`), check it with `sha256sum -c`, restore into a new database owned by the app's role (`sudo -u postgres createdb -O belbur belbur_aqua_restored && sudo -u postgres pg_restore --no-owner --role=belbur -d belbur_aqua_restored belbur-<stamp>.dump`; without `-O` and `--role` every table belongs to `postgres` and the app gets *permission denied*), check it, then **give it the usual name**, so the app, the nightly backup and the weekly check all go on using the same database: `sudo systemctl stop php8.4-fpm`, `sudo -u postgres psql -c 'ALTER DATABASE belbur_aqua RENAME TO belbur_aqua_old' -c 'ALTER DATABASE belbur_aqua_restored RENAME TO belbur_aqua'`, `sudo systemctl start php8.4-fpm`. (If it says the database is in use, wait for a running backup or close other `psql` windows.) Do not point `DB_DATABASE` at another name instead: the backup would stop with a failure until its own `DB_NAME` and `~/.pgpass` are changed too. Then run `sudo -u belbur /opt/belbur-backup/belbur-backup.sh` once and see it on *Administration → Backups*; drop `belbur_aqua_old` only when everything has been checked. On a new server, **first put back the app's settings** (`.env`): they are not in the nightly backup. The old `APP_KEY` is the one that matters: with another key, two-factor codes and other encrypted values in the restored database cannot be read. Keep a copy of `.env` in a password manager and renew it after every change. Then bring back the files (meter photos, imports): `aws s3 sync s3://your-backup-bucket/files/ /var/www/belbur-aqua/storage/app/private/`, then give them to the app's user as in §4. Payments that arrived after the backup are still in the M-Pesa statement: import it to bring them back.

Also keep a **whole-server copy** daily, for when the server itself is lost: on Lightsail, *automatic snapshots* (§1, the last 7 kept); on EC2, **EBS snapshots** via Amazon Data Lifecycle Manager, kept 14 days. To recover, create a new instance from the snapshot and move the static IP (Elastic IP) to it; then restore the newest nightly dump if the snapshot is older. With **Amazon RDS** instead of local PostgreSQL, RDS makes the database backups; keep the restore check, pointed at a snapshot restored to a scratch instance.

`storage/app/private` holds meter photos (`reading-photos`) and the original customer import files (`customer-imports`); both are only in this directory and the backups.

## 9. Deploying an update

```sh
sudo -iu belbur /var/www/belbur-aqua/deploy/deploy.sh          # the latest main
sudo -iu belbur /var/www/belbur-aqua/deploy/deploy.sh v1.4.0   # or a tag or commit
```

The script (`deploy/deploy.sh`) stops at the first failed step and prints how to go back to the previous release. It:

1. asks GitHub whether the release passed its tests, and stops if not (`SKIP_TESTS_CHECK=1` before the command deploys anyway, for when GitHub is down);
2. builds the dependencies and assets in `~/belbur-build`, beside the running site: a build that fails changes nothing;
3. puts the site in maintenance mode and stops the queue worker, which waits for a running import to finish instead of changing the database under it;
4. checks out the release and moves the finished build in;
5. **backs up the database** (§8) when the release has migrations, then migrates;
6. rebuilds the caches, keeps `.env` and the cached config readable by the app only, starts the worker, leaves maintenance mode, and checks `/up`.

Once, as root, let `belbur` stop and start the worker (`sudo visudo -f /etc/sudoers.d/belbur`):

```text
belbur ALL=(root) NOPASSWD: /usr/bin/supervisorctl stop belbur-queue, /usr/bin/supervisorctl start belbur-queue
```

Deploy outside 01:30–02:30 (backup and data health scan) and 08:30–09:45 (the morning texts). While the site is down, text delivery reports and M-Pesa callbacks get 503. Don't count on Safaricom or Africa's Talking sending them again: after a deploy, import the day's M-Pesa statement so any payment that arrived meanwhile is recorded.

## 10. After every deploy, check

- `sudo supervisorctl status belbur-queue` shows RUNNING.
- `php artisan schedule:list` lists every task in the §7 table.
- `curl -fsS https://<your site>/up` answers (the script checks this too). On a **new server** it answers 500, "The scheduler has not run yet", until the cron line (§7) has run its first heartbeat, a few minutes after it is added: by design, so a server with no scheduler is never reported healthy.
- **Reports → Data health → Re-run checks** finishes within a minute (proves the worker runs). System integrity should be all passed.
- **Administration → Messages** shows messages as *Sent* once Africa's Talking is configured (or *Logged* if intentionally not).
- `storage/logs/laravel-*.log` has no new errors.

## 11. Security notes

- Keep `TRUSTED_PROXIES=127.0.0.1` (or your load balancer's address range). Never `*`: it lets any visitor fake their IP address, which weakens sign-in rate limiting.

- Keep `APP_DEBUG=false`; never commit `.env`. `APP_KEY` encrypts stored import rows; losing it makes them unreadable, so keep a copy in a password manager.
- Staff sign in with email and password; encourage two-factor authentication under Settings → Security. Deactivate leavers under Administration → Staff (they are signed out at once).
- Meter photos and import files are private and served only through the app to signed-in staff.
- `fail2ban` protects SSH; Laravel rate-limits sign-in attempts.

**Bills and statements as PDF (optional).** A month's bills print from the browser in parts of 150, because a whole month was too much for a phone or an old computer. With Typst installed (a typesetter written in Rust; public, about 50 MB), the printable bills page also offers *Download all as one PDF*: every bill of the month (or one zone) in one file, the same words as the printout, made on the server in seconds. 1,000 bills take about 3 seconds and 600 MB of memory; for far bigger months, download one zone at a time. The same install adds account statements as PDF: *Download PDF* on a customer's statement (to send by WhatsApp or email), and *Statements (PDF)* on the billing run, every billed customer's statement in delivery order, for a zone or the whole month (500 statements take about 5 seconds). Install it with:

```sh
deploy/fetch-typst.sh      # pinned version and checksum; installs bin/typst
```

## 12. M-Pesa payments

Belbur collects through **KCB's Paybill 522533** into **8104670**. Bills and texts tell each customer to pay to that account followed by `#` and their own customer number, letters and digits only: "Paybill 522533, Account 8104670#CUS0042" (`BILLING_MPESA_PAYBILL`, `BILLING_MPESA_ACCOUNT`; `BILLING_MPESA_ACCOUNT_REFERENCE=false` drops the suffix). KCB documents this `<till>#<reference>` form for Paybill 522533 (its Lipa Karo guide gives `12345#John24810`), and KCB says 522533 is for till payments, so 8104670 is most likely Belbur's Lipa na KCB till number.

**Confirm with KCB before go-live** (relationship manager, or buni@kcbgroup.com):

- that 8104670 is the till behind 522533;
- that the `#CUS0042` part shows on the statement, and in KCB Buni payment notifications (`customerReference`) if those are used later;
- the longest account reference KCB accepts.

Then make a small test payment with the suffix. If KCB refuses it, set `BILLING_MPESA_ACCOUNT_REFERENCE=false`.

**Statement import (now):** Payments → M-Pesa payments takes the collection account statement saved as CSV (KCB's statement, or an M-Pesa portal export). It finds the M-Pesa code, payer phone and name in each line and matches the customer by, in order: an account reference such as `8104670#10427` (the customer number, or the `CUS-` number a customer had before five-digit numbers; if KCB passes it through), the payer's full phone number (exactly one customer), otherwise it waits under *Needs attention* with customers suggested by name. One M-Pesa payment can be **split** between several customers (someone paying for more than one meter). Nothing is recorded until an administrator confirms, and a receipt is never recorded twice for the same customer.

**Rust statement reader (optional, off by default).** Statements can also be read by a Rust port of the reader, one of the optional Rust tools (see *Rust tools* below for installing them). To try it, install it:

```sh
deploy/fetch-rust-tools.sh statement-reader
```

Then pick the mode in `.env` and run `php artisan config:cache`:

| `MPESA_STATEMENT_READER` | Effect |
|---|---|
| `php` (or unset) | Only the PHP reader, as before |
| `compare` | Both readers run and PHP's answer is used. The log says `Statement readers agree.` or `Statement readers disagree.` (rows and fields only, no customer data). A missing or failing binary is logged and ignored. |
| `rust` | Only the Rust reader. Switch to this only after `compare` has shown no disagreements over a few billing cycles. |

To go back, set `php` and run `config:cache` again. To adopt a newer release, change its line in `deploy/rust-tools.versions` in a pull request (CI checks the statement reader against the PHP one when the `RUST_RELEASES_TOKEN` secret is set), deploy, and re-run the fetch script.

**Automatic payments (off until set up).** Two ways, and they work alone or side by side:

- **KCB's Paybill (522533):** KCB sends each payment here through its Buni gateway ("Instant Payment Notification"). This is the one for the collection account as it is now.
- **A Paybill of Belbur's own:** Safaricom sends each payment here through Daraja.

**Through KCB.** Ask buni@kcbgroup.com or the relationship manager to switch on payment notifications for the account and till, and get in writing: KCB's **public key**; the exact list of fields, for both account and till payments; whether the notification carries the **M-Pesa code** and the reference after `#`; how often and how long KCB retries; any fee; and a **test (UAT) notification**. KCB normally wants a signed request letter. The form of the notifications here comes from public guides and other companies' integrations, not from KCB itself: check it against KCB's own document before going live. Then:

```dotenv
KCB_IPN_ENABLED=true
KCB_CALLBACK_TOKEN=...           # its own random secret, 32+ characters: openssl rand -hex 32
KCB_PUBLIC_KEY=/etc/belbur/kcb-public.pem   # the file KCB gave (readable by PHP), or its text on one line
KCB_ACCOUNTS=8104670             # Belbur's tills and accounts, comma separated (default: BILLING_MPESA_ACCOUNT)
# KCB_ALLOWED_IPS=...            # optional, if KCB gives its addresses (REMOTE_ADDR, as explained below)
```

```sh
php artisan config:cache
php artisan kcb:check            # what is missing, and the address to give KCB
```

Every notification must carry KCB's signature (`Signature` header, SHA256withRSA over the body); anything unsigned, altered or too long is refused and nothing in it is read. Matched payments are recorded straight away while *Settings → Automation* says so; switch that off for the first days to watch them arrive under *M-Pesa payments* instead. Payments that match nobody, went to a till not in `KCB_ACCOUNTS`, or look wrong always wait there. Keep uploading KCB's statement every month: it catches a notification that never came.

*One payment, two names.* KCB names a payment by its own reference (`FT…`); the statement and the customer's message name it by its M-Pesa code. When the notification carries the code, it is used. When it does not, the statement links the two by its *Bank Reference* column. When nothing links them, a payment of the same amount on about the same day is **held for an administrator, never recorded by itself** (`App\Kcb\SamePayment`). Logic changes here need `tests/Feature/KcbNotificationsTest.php`.

nginx must keep the address out of its access log, as it does for the others: `~^/(mpesa|kcb|sms|backups/report|s|reset-password)/  0;` (§5).

**Through Safaricom (Daraja).** With a Paybill of Belbur's own, the set-up below applies and customers can pay with their customer number as the account:

```dotenv
MPESA_ENVIRONMENT=production
MPESA_SHORTCODE=<Belbur's own Paybill>
MPESA_CONSUMER_KEY=...from the Daraja app...
MPESA_CONSUMER_SECRET=...
MPESA_CALLBACK_TOKEN=a-random-secret-of-at-least-32-characters
MPESA_C2B_ENABLED=true
# Safaricom's callback addresses (ask Safaricom or Daraja support for the current list), comma separated.
MPESA_ALLOWED_IPS=...
```

Matched payments are recorded automatically (*Settings → Automation*) **only when `MPESA_ALLOWED_IPS` is set**. With the URL token alone, anyone who saw the callback URL could post a payment that clears a debt and reconnects the water; until the list is set, matched payments wait on *M-Pesa payments* for an administrator.

`MPESA_ALLOWED_IPS` and `MPESA_STK_ALLOWED_IPS` are matched against the address that connects to PHP (`REMOTE_ADDR`), never a forwarded header a caller could fake. That works with nginx on the same server passing requests straight to PHP. With a load balancer, CDN or other proxy in front, every call arrives from the proxy's address, so Safaricom's addresses never match and every callback is refused. **Never add the proxy's address to the list**: anyone on the internet could then post through the proxy and pass the check. With a proxy in front, leave the lists empty (payments then wait for an administrator) until the proxy itself is limited to Safaricom's addresses for these URLs.

```sh
php artisan config:cache
php artisan mpesa:register-urls      # tells Safaricom where to send each payment
php artisan mpesa:system-user        # the account automatic payments are recorded as
```

Then choose what customers are told:

- **Both Paybills (customers choose).** Keep KCB's Paybill and account as they are, and enter Belbur's own under *Settings → Business → Second Paybill* (or `BILLING_MPESA_OWN_PAYBILL`) once a test payment to it has arrived. Printed bills, the customer's statement link and the customer's page then show both; texts name one, to stay short. *Recommend the second Paybill* (`BILLING_MPESA_OWN_FIRST`) puts Belbur's own first and in texts. Set `MPESA_SHORTCODE` to Belbur's own Paybill: left out, it falls back to `BILLING_MPESA_PAYBILL`, which is KCB's.
- **Only Belbur's own.** Put it in `BILLING_MPESA_PAYBILL` and clear `BILLING_MPESA_ACCOUNT`, so bills tell customers to use their customer number.

With two Paybills there are two statements. *M-Pesa payments* and *Check a statement* ask which Paybill a file is for, and refuse one holding a receipt Safaricom reported on the other. Every payment remembers its Paybill, so checking one statement leaves out the payments known to be on the other and says how many. A code typed in by hand has no known Paybill until a statement or notification shows it, so read both statements on *M-Pesa payments* before checking. *M-Pesa payments* also shows how much came through each Paybill in the last 30 days, and from how many customers.

**M-Pesa prompts (optional, off until set up).** With a Paybill of Belbur's own, staff can send a customer an "enter your M-Pesa PIN" prompt from the customer's page (*Send M-Pesa prompt*): Safaricom's M-Pesa Express, also called STK push or Lipa na M-Pesa Online. It goes only to the phone on file, for the balance (rounded up to whole shillings) or a smaller whole amount, with the customer number as the account. One prompt waits at a time per customer, at most `MPESA_STK_PER_CUSTOMER_PER_DAY` (3) a day, and not two within 2 minutes (M-Pesa refuses that itself). When the customer pays, Safaricom posts the result to `/mpesa/stk/<MPESA_STK_CALLBACK_TOKEN>/callback` (no session; only results for prompts the app sent, each taken once) and the payment is filed and recorded like any other M-Pesa payment, under its receipt number, so the same receipt in a C2B notification or a statement is never recorded twice. *M-Pesa payments → Prompts sent* lists every prompt and what became of it. Prompts with no result are asked about every 2 minutes (`mpesa:check-prompts`, from 3 minutes after sending) and marked *No answer* after an hour. If Safaricom gives no answer when a prompt is sent (a timeout), the phone may still show it: it counts toward the day's limit, and the customer's page warns staff before they send another, so staff do not ask the customer to pay twice. A prompt Safaricom's status query says was paid shows *Paid, waiting for the M-Pesa receipt* until Safaricom's result with the receipt reaches the app; if it never does, the payment is recorded when the receipt arrives by notification or statement, under the customer number, and the prompt keeps that label.

It does **not** work with KCB's Paybill (522533): Safaricom gives the M-Pesa Express passkey only to the owner of the shortcode, after approving the Daraja app for it (*Go Live* on developer.safaricom.co.ke, by the Paybill's M-Pesa business administrator). Then:

```dotenv
MPESA_ENVIRONMENT=production
MPESA_SHORTCODE=<Belbur's own Paybill>
MPESA_CONSUMER_KEY=...           # the production Daraja app
MPESA_CONSUMER_SECRET=...
MPESA_STK_CALLBACK_TOKEN=...     # its own random secret, 32+ characters, not the C2B one
MPESA_STK_ENABLED=true
MPESA_STK_PASSKEY=...            # emailed by Safaricom after go-live
# MPESA_STK_ALLOWED_IPS=...      # Safaricom's callback addresses; defaults to MPESA_ALLOWED_IPS
```

Daraja's callbacks are not signed. A paid prompt is recorded straight away (as *Automatic (system)*, and only while `MPESA_C2B_AUTO_RECORD` is on) **only when results are limited to Safaricom's addresses** (`MPESA_STK_ALLOWED_IPS`, or `MPESA_ALLOWED_IPS`). Without the list it is never recorded by itself: it waits on *M-Pesa payments* with its receipt, amount and what Safaricom's status query said, and an administrator records it with one click. (The query can confirm a prompt was paid but not its receipt number, which comes from the callback alone: recorded automatically, a made-up receipt would turn the real one on the statement into a second payment.) A query saying "paid" with no callback records nothing either: the payment is recorded when its receipt arrives by notification or statement. To try it in Daraja's sandbox, use the sandbox app's key and secret with shortcode 174379 and the sandbox passkey from the M-Pesa Express simulator, and an `APP_URL` Safaricom can reach.

**Rust tools (optional).** Helpers from the private `belbur-aqua-rust` repository, each off until installed and switched on, and the app works the same without them: the statement reader and the customer import normalizer (each with `php`, `compare` or `rust`: `MPESA_STATEMENT_READER`, `CUSTOMER_IMPORT_NORMALIZER`), and those that run on their own once installed: the nightly bill check, meter patterns, staff actions worth a look, likely matches (fuzzy-match, hourly 07:00–19:00 and at 01:40: suggested customers for unmatched M-Pesa payments on the M-Pesa page, and likely duplicate customers on the data health page; the one tool that compares names and phone numbers, so its export is a temporary file deleted after each run and its report names customers by id only), and the morning's who-to-call-first; and receipt-verify, run by hand to check a receipt's QR code (see *Receipts anyone can check*). A further one, `report-xlsx`, adds *Download Excel* beside the CSV buttons for billing and collections, aged debt, a month's bills and a month's accounts journal: a workbook with amounts as numbers shown `KES 1,234.50` (exact to the cent), real dates, a frozen header, a filter, `SUM` totals and an *About this report* sheet (when, by whom, what it covers). Without it the button is not shown and the CSVs work as before; if a workbook ever cannot be made, the page says so and the CSV still works. Its setting is `REPORT_XLSX_BINARY` (default `bin/report-xlsx`). Meter health (`meter-health`) runs on its own each night too: it looks for signs of a fault in every installed meter, such as use falling while the zone's did not, and *Water network → Meter health* shows them (the page works without it). The versions the app was tested with are in `deploy/rust-tools.versions`. Install or update them all (the GitHub CLI must be signed in on the server, or `GH_TOKEN` set to a token that can read that repository):

```sh
deploy/fetch-rust-tools.sh                 # all, at the pinned versions; or name some: deploy/fetch-rust-tools.sh bill-checker
```

**Estimate check** (`estimate-checker`, `ESTIMATE_CHECKER_BINARY`) runs on its own once installed, nightly at 01:55 (`billing:check-estimates`): it works every estimated reading out again from the meter's history as it stood when the estimate was made, and the data health page lists any the rules give differently or would not have made (*Estimate off the estimation rules*). It only reads: no reading or bill is changed. Estimates made before `BILLING_ESTIMATE_CHECK_SINCE` (default 4 Dec 2026, when the current rules came in) are not checked. `php artisan billing:export-estimates > estimates.json` writes what it reads, to run it by hand.

**Allocation check** (`allocation-checker`, `ALLOCATION_CHECKER_BINARY`) runs on its own once installed, nightly at 01:57 (`billing:check-allocations`): it replays every customer's payments and how they were spread over the charges, and the data health page lists any allocation whose recorded history does not add up, anything that held more than it should, and any oldest-first step the order would not have made (*Payment spread off the oldest-first rules*). It only reads. Customers with money from before `BILLING_ALLOCATION_CHECK_SINCE` (default 29 Nov 2026, when the current order came in) or with a reversed reading are not checked. `php artisan billing:export-allocations > allocations.json` writes what it reads.

**Bill review** (`bill-review`, `BILL_REVIEW_BINARY`) also runs on its own once installed: each morning at 06:20 (after month-end's estimates), after *Estimate all*, and from *Check again* on the billing run, it ranks the open month's bills by the money at stake if they are wrong. The billing run lists them under *Bills worth checking first*, and *Bill texts to approve* marks their held texts and can show them riskiest first. It only orders and explains: nothing is held, sent or changed because of it. Without it both pages are as before.

Each is checksum-checked and tried before it replaces anything in `bin/` (ignored by git, so deploys leave it). **System health → Rust tools** shows each one installed or not, its version against the pinned one, its mode, its last run, and for the two with a compare mode how often they agreed with PHP in the last 30 days (*Ready to switch to rust* after ten or more agreements and none against).

**Staff actions worth a look** (`audit-patterns`, `AUDIT_PATTERNS_BINARY`): nightly at 01:40 it looks across the last 90 days of reading corrections, credits, write-offs, refunds and payment reversals for patterns worth a look (many readings lowered or credits given against colleagues, amounts just under or split around the approval limit, credits bunched at month end, one's own payments reversed soon after, changes to money at night) and lists them on *Reports → Data health*, which only administrators see. Staff go to the tool as user ids and roles only. A finding about an administrator is marked as OK by the other one. Without the binary nothing is looked for.

**Receipts anyone can check (optional, off until a key is set).** With a signing key, each printed receipt (A4 and 80 mm) carries a QR code. Scanning it opens `https://<your site>/verify`, a public page (no login, no session, 60 a minute per address) that checks in the browser, with no data sent to the server, that Belbur Aqua issued a receipt with exactly that receipt number, amount, date paid, customer number and method. An edited receipt shows *NOT genuine*. The page also says what it does not prove: a payment reversed after printing still has a genuine receipt, so for that people ask the office. The code holds no names or phone numbers. To turn it on:

```sh
php artisan receipts:make-key     # prints the .env lines; changes nothing
php artisan config:cache
```

- **The key is a secret like `APP_KEY`.** Whoever has `RECEIPT_SIGNING_KEY` can make receipts that check as genuine. Keep it only in the server's `.env` and a copy in the password manager; it is not in backups of the database. *System health → Receipt checking* shows the public key and its 8-character id (the same as on `/verify`), never the secret.
- **Changing the key** (if it may have leaked, or a staff member who saw it leaves): run `receipts:make-key` again. It prints the new key and `RECEIPT_RETIRED_PUBLIC_KEYS` with the old public key, so receipts already printed still check. If the old key leaked, leave it out instead: its receipts then show *Cannot confirm*, and the office confirms them from the payment records.
- **Without a key** (or with one that is not valid, which System health shows) receipts print as before, with no QR code. A reversed payment's reprint never has one.
- **The checker** is receipt-verify from belbur-aqua-rust: the page uses its WebAssembly, kept in `resources/wasm/receipt-verify` (update with `tools/receipt-verify/update-wasm.sh <version>`); the same tool as a command (`deploy/fetch-rust-tools.sh receipt-verify`) checks a link for staff or an auditor: `bin/receipt-verify --key <public key> '<link>'`.

**Tamper-evident money records (`ledger-seal`).** Once installed, the money records are sealed each night at 23:30: `ledger-seal` checks the fingerprint chain of every earlier night and every bill, payment and adjustment against its sealed version, and seals the day. The day's fingerprint is **texted to the staff phones for system alerts** (Settings, Text messages), e.g. *"Belbur ledger 3 Dec 2026: 7F3A-91C2. Changed outside the app: none."*. **Keep those texts.** A record changed without a correction or reversal in the app shows on Data health (*Money records changed outside the app*, urgent), and System health shows the latest fingerprint, which should match that night's text. If someone rewrote the records and the chain to match, the fingerprints stop matching the texts already received.

## 13. Text messages

**Checking the account.** After setting the Africa's Talking details in `.env`, run `php artisan sms:check`. It sends nothing: it reads the account's credit to prove the username and API key work (or says why not: key refused, Africa's Talking not reached, a sandbox username on the live API), and lists the sender ID, test mode with its staff phones, the pause switch, the daily limit, and the callback addresses. The API key is never shown; `php artisan sms:check --show-callbacks` gives the callback addresses in full, secret included, to paste into the Africa's Talking dashboard. Exit 1 when texts cannot go out. **One API key at a time:** generating a key in the Africa's Talking dashboard cancels the one before it at once, so every place that sends with the old key (this server and any other tool on the same account) stops with HTTP 401 until it gets the new one. A key that reads the balance can still be refused for sending, so a passing check is confirmed with one test text. To see a real text arrive, `php artisan sms:check --send-test=07…` sends one short text to that phone, only if it is a staff test phone (`SMS_TEST_NUMBERS`) and the account answered; it is recorded on Messages as *Test text (sms:check)* and keeps to test mode, the pause and the daily limit. For development, the Africa's Talking sandbox works the same way: `AFRICASTALKING_USERNAME=sandbox`, the sandbox app's API key, and texts appear in the sandbox simulator instead of on phones.

**Going live safely.** Before adding the Africa's Talking key, turn on *Test mode* on Settings → Text messages and list the staff phones (or set `SMS_TEST_MODE=true` and `SMS_TEST_NUMBERS=0712 345 678, 0722 000 111`). Real texts then go only to those phones and every customer text is recorded as *Logged*. Check a bill text, a receipt, `BAL`, `STOP` and the delivery reports, then turn test mode off. Set *Most texts to send in one day* (`SMS_DAILY_LIMIT`) a little above a billing run's size, so a mistake cannot text everyone twice; texts over it wait as *Paused*. *Pause all texts* (`SMS_PAUSED`) stops everything at once; paused texts are sent with *Send paused texts* on Messages once it is off.

**Never texting twice.** Each text is claimed by one queue worker before it is handed to Africa's Talking. A temporary fault (cannot connect, provider busy) is retried after 1 and then 5 minutes. When Africa's Talking gives no clear answer (the connection drops after the request went out, a 500 error), the text is marked *Not confirmed* and is never re-sent automatically: check the Africa's Talking dashboard, then use *Send again anyway* only if it did not go out.

**Opting out.** A customer who texts `STOP` (or `ACHA`, `SITISHA`, `UNSUBSCRIBE`) no longer gets announcements; `START` or `ANZA` turns them back on. Bills, receipts and account notices are still sent. Each change is in the activity log.

**Delivery reports.** In the Africa's Talking dashboard set the delivery-reports callback to `https://<your site>/sms/delivery/<SMS_INBOUND_TOKEN>` (the same secret). Each text then shows *Delivered*, or *Failed* with the reason in plain words (phone off, blocked promotional texts, no credit), and texts that did not arrive this week appear on the dashboard's Today list. The dashboard also warns when the credit falls below `SMS_LOW_BALANCE` (default KES 500, also on Settings → Text messages). Set `SMS_PRICE_PER_PART` (KES, what Africa's Talking charges for one part) and *New message* shows what a message will cost before it is sent.

**Bill texts that look wrong wait for approval.** Bill texts are sent when the bill is issued. With `SMS_BILL_REVIEW=true` (the default) and the owner's policy of 15 Nov 2026 (only flagged texts held), a text waits on *Messages → Bill texts to approve* when its reading looks unusual: no photo, or well above the meter's usual use. That page shows each reading next to the usual use. Correcting a reading updates its waiting text.

**Customers texting in.** Set `SMS_INBOUND_TOKEN` to a random secret of at least 32 characters and, in the Africa's Talking dashboard, set the incoming-messages callback to `https://<your site>/sms/inbound/<that token>`. A customer who texts `BAL` gets their balance and payment details back; any other text gets a short help reply. One reply per number every ten minutes; numbers on no account get no reply.

Belbur already has an Africa's Talking account: put its username and API key in `.env` (`AFRICASTALKING_USERNAME`, `AFRICASTALKING_API_KEY`, `AFRICASTALKING_SANDBOX=false`). Ask Africa's Talking for a registered sender ID for transactional messages; customers who blocked promotional texts ("UserInBlacklist") are otherwise not reached. Bill texts wait on the billing run for review (`SMS_BILL_REVIEW=true`); wording is in `config/sms.php` → `templates`, kept to plain characters so each SMS part holds 160 characters.

## 14. Knowing when something breaks

*Administration → System health* shows server errors (each kind once, with how often it happened), background tasks that failed, and when the queue worker and the scheduler last ran. The same problems show on the dashboard's Today list.

- **Alert texts.** Put the staff phones to text in *Settings → Text messages → Staff phones for system alerts*. Between 07:00 and 21:00 the scheduler checks every hour, and texts those phones when something needs attention. It texts at most once a day for the same problems; a new problem texts again. The text is sent directly, not through the queue, so it still goes out when the queue worker is what stopped. It follows the text-message switches: in test mode only the test phones get it, and while texts are paused it waits as Paused.
- **Stopped worker or scheduler.** Both leave a sign of life every 5 minutes. After 15 minutes without one, it is reported. This needs the scheduler cron line (§7) and Supervisor (§6). It is checked in production only; set `MONITORING_EXPECTED=true` to check elsewhere.
- **The whole site down.** Nothing on the server can report that, so add a free outside check. In UptimeRobot (or a similar service), create an HTTPS monitor for `https://<your site>/up` every 5 minutes. Point its alerts at the phone app or email of whoever looks after the server. `/up` fails (500) not only when the site is down but also when the database cannot be reached, the scheduler has stopped for 15 minutes (production only), or less than 10% of the disk is free (`MONITORING_MIN_FREE_DISK_PERCENT`): the alert text cannot report those, since it needs all three.
- **Optional.** For full error details with stack traces, connect an error-reporting service such as Sentry. Server errors are still kept on the System health page and in `storage/logs/laravel.log`.

## 15. Administrator sign-in

In production, an administrator must add a second step to their sign-in before they can use any page other than *Security settings*: two-factor authentication with an authenticator app (Google Authenticator, Microsoft Authenticator), or a passkey. The meter agent is not asked.

- **Before launch:** each administrator signs in once, turns it on under *Your account → Security*, and keeps the recovery codes somewhere safe (a password manager). For a lost phone with no recovery codes, run `php artisan staff:reset-two-factor <their email>` on the server; they set it up again at their next sign-in.
- **To turn it off** (not recommended), set `ADMIN_TWO_FACTOR_REQUIRED=false` in `.env`, then run `php artisan config:cache`.

## 16. Email (forgotten passwords)

Staff who forget their password use **Forgot password?** on the sign-in page; the reset link goes by email and works for 60 minutes. The app sends through **Amazon SES** (same AWS account as the server), using SES's SMTP interface, so no extra software is needed.

**With the domain's DNS in Route 53, one command does steps 1 to 3** (from a computer with the AWS CLI signed in as an administrator, `aws configure`):

```sh
AWS_REGION=ap-south-1 deploy/ses-setup.sh billing.example.co.ke --request-production   # Lightsail in Mumbai
```

Without `AWS_REGION` it uses Ireland (`eu-west-1`); on EC2 use the server's region if SES is offered there.

It creates the SES identity, adds the DKIM, MAIL FROM, SPF and DMARC records, waits for SES to verify the domain, creates an IAM user that may only send from it, and writes the `.env` lines (with the SMTP password) to `ses-smtp.env`, readable by you only and never committed. Copy them to the server's `.env`, run `php artisan config:cache`, delete the file, then do step 4. Run it again if verification is still pending: it picks up where it left off. By hand instead:

1. **Verify the sending domain.** In the SES console (the region in `MAIL_HOST`: the server's own region if SES is offered there, otherwise a nearby one such as Ireland, `eu-west-1`), create an identity for your domain, for example `billing.example.co.ke`. Add the three DKIM CNAME records it shows to your DNS, plus SPF (`v=spf1 include:amazonses.com ~all`) and a DMARC record (`_dmarc` TXT `v=DMARC1; p=none; rua=mailto:<your address>`). Wait until SES says *Verified*.
2. **Leave the sandbox.** A new SES account only sends to verified addresses. Request production access (*Account dashboard → Request production access*), describing it as "password reset emails for our staff, about 10 a month".
3. **SMTP credentials.** *SMTP settings → Create SMTP credentials* gives a username and password; put them in `.env` as in section 4, with `MAIL_FROM_ADDRESS` on the verified domain. Then `php artisan config:cache`.
4. **Check it.** `php artisan mail:test you@example.com`. Then try **Forgot password?** with a staff address.

Until email works, *Administration → System health* and the Today list say so, and an administrator can still set a temporary password under *Administration → Staff → Reset password*. The automatic account can never be reset.


## 17. Go-live day

The other sections say how to do each step; this is the order, and what to do if something goes wrong. Keep the Google Sheet unchanged from step 3 onward: it is the reference to compare against, not a second place to record things.

**The week before**

- [ ] Server built (§1–7). `/up` answers 200 once the cron line (§7) has run for a few minutes; until then it is 500, by design.
- [ ] Backups tested by hand (§8, step 5): both runs show on *Administration → Backups*. Daily snapshots on (Lightsail automatic snapshots, or EBS snapshots on EC2).
- [ ] Outside uptime monitor on `/up` (§14). Staff alert phones set.
- [ ] Each administrator has two-factor sign-in on and recovery codes saved (§15). Email works (§16, `mail:test`).
- [ ] KCB has confirmed the till and the `#CUS…` reference, and a small test payment with it went through (§12).
- [ ] Africa's Talking: a registered sender ID for transactional messages, delivery and inbound callbacks set (§13).
- [ ] Texts in **test mode** with the staff phones, and *Most texts to send in one day* set a little above the number of customers. (`SMS_DAILY_LIMIT=0` in `.env.example` means no limit.)

**The day**

1. **Read and bill the latest month in the workbook.** The checklist only confirms an opening reading in bulk if it is at most 35 days old. The app's first bills are for the round after that reading's: with October read on 2 November, the reader has nothing to read until November's round opens on the 25th.
2. **On your own computer** (a copy of this repository; the workbook never goes to the server), run `php artisan go-live:prepare "<workbook>.xlsx"` (CUSTOMER-IMPORT.md). Fix in the sheet what `go-live-reconciliation.csv` lists first and run it again, until only the balances you mean to decide on the checklist are left.
3. **Back up the empty database** on the server: `sudo -u belbur /opt/belbur-backup/belbur-backup.sh`. It is the clean state to return to if the import goes wrong.
4. **Import** `customers-for-import.csv` on *Customer import*. The review should show one *New customer* per row, and a note for each meter shared by two customers. Those customers are created without a meter: add the right one on their page.
5. **Go-live checklist.** Type the control total the command printed, then *Confirm what matches the spreadsheet*. Settle *Needs attention* one by one: the balances left blank, and any old or undated reading.
6. **Texts.** Still in test mode, send yourself a bill text, a receipt and `BAL`. Then turn test mode off.
7. **Delete the prepared files** from your computer (`storage/app/private/go-live/`), or keep the reconciliation report somewhere private as the record of the opening balances. Both hold names and balances.

**The first billing round**

- Every first bill's text waits on *Messages → Bill texts to approve* ("First bill on this meter"). Check a handful against the meter before sending, and every one marked "and high".
- Send with *Send … that look right* only once the first bills have been checked; *Send all …* includes the flagged ones.

**If something goes wrong**

| What you see | What to do |
| --- | --- |
| The import created the wrong customers, before any reading or payment is recorded | Restore the backup from step 3 (§8, *Restoring for real*), fix the file, import again. |
| One customer's opening reading or balance is wrong | *Correct* on the checklist while no reading depends on it; afterwards *Reading Corrections*, or an account adjustment for the balance. |
| A reading was recorded by mistake (a demonstration, the wrong meter) | *Reading Corrections*, open the reading, *Reverse this reading*. Its bill goes, a text still waiting is not sent, and the month can be read again. Never delete it in the database. |
| Many first bills are far too high | *Pause all texts* (Settings → Text messages) before anything is sent. Find the cause (usually opening readings), correct the readings: each bill and its waiting text are updated. Then send. |
| A text went out with wrong figures | Correct the bill: the customer is texted the corrected figures once. |
| The site or the queue stops | §14: System health says which; `sudo supervisorctl status belbur-queue`, `php artisan schedule:list`. |

**Importing the customers again**

When the app has fallen behind the Google Sheet (owner, 23 Dec 2026: from go-live the Sheet's readings and
payments were not recorded in the app as well), clear the customer data and import it again from the Sheet.
Staff and their sign-in, settings, zones, tariffs, plant meters, expenses, cash deposits, the activity log and
the texts already sent all stay. Customers, connections, meters, balances, readings, bills, payments, statement
imports, plans and notes go, with what the nightly checks found about them, and the nightly ledger seal starts
again. A text not sent yet is marked skipped, so it never goes out.

1. **Agree the cut-off** with the client: the Sheet is complete up to and including that day. Payments after it
   come in from the KCB statement.
2. **Prepare and check the workbook on your own computer**, as on the day (step 2): `php artisan go-live:prepare`.
3. **Turn off texts to customers** while it runs: *Pause all texts* (Settings → Text messages).
4. **Back up** on the server, `sudo -u belbur /opt/belbur-backup/belbur-backup.sh`, and check it shows on
   *Administration → Backups*. The reset refuses unless a backup finished in the last hour.
5. **See what goes**, then clear it (`--by` is your administrator email, recorded in the activity log):

   ```bash
   sudo -u belbur php artisan customers:reset --by=you@example.com
   sudo -u belbur php artisan customers:reset --by=you@example.com --force --confirm="RESET 147 CUSTOMERS"
   ```

   The first only lists what would be cleared; the second must name the number of customers now. It is one
   transaction: if anything fails, nothing is cleared.
6. **Import and confirm** as on the day: steps 4 and 5 (*Customer import*, then the go-live checklist with the
   control total).
7. **Unpause texts** once the checklist is done. Import the KCB statement from the cut-off on.
8. **Accept the nights sealed before the reset**, or the weekly restore check fails (their seals went with the data).
   List the copies in the bucket (`aws s3 ls s3://your-backup-bucket/seals/`) and put each night from before the
   reset, and no later one, in `/etc/belbur-seals-accepted` as `YYYY-MM-DD <root>`. Then run
   `sudo /opt/belbur-backup/belbur-restore-check.sh`: it should pass and clear the alert on *Administration → Backups*.

If the import goes wrong, restore the backup from step 4 (§8, *Restoring for real*) and start again.

**Running beside the Sheet**

While the Google Sheet stays the master record, compare the two after the import and then every week:

```bash
# On the server: each customer's balance, latest reading, meter, phone and status (no names)
ssh ubuntu@<server> 'sudo -u belbur php /var/www/belbur-aqua/artisan customers:snapshot' > app-snapshot.csv
# On the computer holding the workbook (it never goes to the server)
php artisan sheet:compare "<workbook>.xlsx" --app=app-snapshot.csv
```

It reads the Sheet as `go-live:prepare` does, prints a count of each kind of difference and writes
`sheet-vs-app.csv` (private: names and balances) with a note on each. Balances within KES 5 agree (the Sheet
rounds each month). A credit the Sheet shows as 0 after a bill is read as what is left of it. The snapshot and
the comparison must be from the same release. *Go-live not finished* means a customer's opening balance was never confirmed on the
checklist, so the app has none: confirm it there. Delete the snapshot and the report when done.

**History from the Sheet**

The bills and payments from before the app, for the charts and the customer pages. They are kept apart from the
accounts (`sheet_bills`, `sheet_payments`): what was still owed is in the opening balances, so no balance changes.

```bash
# On the computer holding the workbook: amounts by CustomerID, no names
php artisan history:prepare "<workbook>.xlsx" history.json
# On the server: first only shows what it would save, then --save. Running it again replaces what was saved.
ssh ubuntu@<server> 'sudo -u belbur php /var/www/belbur-aqua/artisan history:import -' < history.json
ssh ubuntu@<server> 'sudo -u belbur php /var/www/belbur-aqua/artisan history:import - --save' < history.json
```

Delete `history.json` when done.

The connection fees, texts, disconnections, reconnections and meter changes go the same way with
`history:prepare-records` and `history:import-records` (this file has names). They only add: the bills and payments
already brought over are not replaced, and no balance changes.

**M-Pesa statement reconciliation.** Set `MPESA_RECONCILIATION=compare` after installing the pinned
`statement-reconciler`. PHP serves the report and System health counts agreements and disagreements.
The log records differing field paths. After reviewing real comparisons, select `rust` to use its report.
The default is `php`. If the tool fails in Rust mode, Laravel uses the PHP comparison. Both engines see
the same ledger selection. Payer and account details are added in Laravel for display.
