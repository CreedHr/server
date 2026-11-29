# CareerCreedHRMS — Production SaaS Deployment Guide

White-label CareerCreedHRMS SaaS (`IS_SAAS=true`). Subscription plans, payments, multi-tenant companies, super admin, and referrals remain enabled.

---

## Pre-deploy checklist

- [ ] Copy `.env.example` → `.env` and set all secrets
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `IS_SAAS=true`, `IS_DEMO=false`
- [ ] `INSTALLER_ENABLED=false` (blocks `/install`, `/update`, `/build-ui`, `/larabug-api`)
- [ ] `APP_URL` and `ASSET_URL` match your domain (HTTPS)
- [ ] `SESSION_DOMAIN=.your-domain.com`, `SESSION_SECURE_COOKIE=true`
- [ ] `VITE_DEV_SERVER=false`
- [ ] `php artisan key:generate`
- [ ] Strong DB and Redis passwords
- [ ] Configure SMTP (`MAIL_*`)
- [ ] Payment keys in **Super Admin → Settings → Payment Settings** (Stripe, PayPal, Razorpay, etc.)
- [ ] Brand in **Settings → Brand** (logo, title, footer)
- [ ] ChatGPT key in **Settings → ChatGPT** (optional)
- [ ] `touch storage/installed` after first deploy
- [ ] Change all default seeded passwords

---

## Server stack

| Component | Recommendation |
|-----------|----------------|
| OS | Ubuntu 22.04+ / Debian 12 |
| Web | Nginx + PHP-FPM 8.2+ |
| Database | MySQL 8 (not publicly exposed) |
| Cache/Queue | Redis (bind 127.0.0.1 only) |
| Node | 20.x LTS (build step only) |

---

## Deploy commands

```bash
cd /var/www/careercreedhrms
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan db:seed --force          # fresh install only
touch storage/installed
php artisan storage:link
chmod -R 775 storage bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan optimize
```

---

## Nginx configuration

```nginx
server {
    listen 443 ssl http2;
    server_name your-domain.com;
    root /var/www/careercreedhrms/public;
    index index.php;

    # Block installer, legacy builder, telemetry paths
    location ~ ^/(install|update|build-ui|larabug-api) {
        deny all;
        return 404;
    }

    location ~ /\.(?!well-known) { deny all; }
    location ~ ^/(\.env|composer\.(json|lock)) { deny all; }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    client_max_body_size 64M;

    ssl_certificate     /etc/letsencrypt/live/your-domain.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/your-domain.com/privkey.pem;
}
```

---

## Supervisor — queue worker

`/etc/supervisor/conf.d/careercreedhrms-worker.conf`:

```ini
[program:careercreedhrms-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/careercreedhrms/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/log/careercreedhrms/worker.log
stopwaitsecs=3600
```

```bash
sudo mkdir -p /var/log/careercreedhrms
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl start careercreedhrms-worker:*
```

---

## Cron — scheduler (interview reminders, etc.)

```cron
* * * * * www-data cd /var/www/careercreedhrms && php artisan schedule:run >> /dev/null 2>&1
```

---

## SaaS configuration

| Feature | Where |
|---------|--------|
| Subscription plans | Super Admin → Plans |
| Payment gateways | Super Admin → Settings → Payment Settings |
| Company onboarding | Public registration + plan checkout |
| Referrals | Super Admin → Referral settings |
| Impersonation | Super Admin → Companies (support) |
| Tenant isolation | `company_id` / `created_by` (built-in) |

**Do not set `IS_SAAS=false`** unless you intentionally switch to single-company mode.

---

## Security checklist

- [ ] LaraBug removed (local logs only)
- [ ] `build-ui/` removed (build with `npm run build` only)
- [ ] `INSTALLER_ENABLED=false` in production
- [ ] Email template routes require auth + permission
- [ ] Redis/MySQL not exposed to internet
- [ ] No phpMyAdmin on public server
- [ ] `composer install --no-dev` on production
- [ ] Payment webhook CSRF exceptions are expected; verify gateway signatures
- [ ] Rotate `APP_KEY` if `.env` was ever committed

---

## Frontend rebuild

After changing `APP_URL` or branding:

```bash
npm ci && npm run build
```

Stale `public/build/` assets may contain old localhost URLs until rebuilt.

---

## Local development

Use separate `.env` overrides:

```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000
SESSION_DOMAIN=localhost
VITE_DEV_SERVER=true
INSTALLER_ENABLED=true   # only if using /install wizard
```

Run via Docker: `docker compose up` (dev compose only — not for production).
