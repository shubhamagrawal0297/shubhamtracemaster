# TraceMaster

> Production traceability platform: WIP label generation, station validation, part scanning, dispatch and reporting for manufacturing lines.

![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-11-FF2D20?logo=laravel&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1?logo=mysql&logoColor=white)
![Apache](https://img.shields.io/badge/Apache-2.4-D22128?logo=apache&logoColor=white)
![React](https://img.shields.io/badge/Frontend-React%20(Vite%20build)-61DAFB?logo=react&logoColor=black)

---

## Table of Contents

1. [Overview](#1-overview)
2. [Architecture](#2-architecture)
3. [Tech Stack](#3-tech-stack)
4. [Repository Structure](#4-repository-structure)
5. [Prerequisites](#5-prerequisites)
6. [Installation](#6-installation)
7. [Configuration Reference](#7-configuration-reference)
8. [Web Server (Apache) Setup](#8-web-server-apache-setup)
9. [Background Workers](#9-background-workers)
10. [Deploying Updates](#10-deploying-updates)
11. [Security Checklist](#11-security-checklist)
12. [Troubleshooting](#12-troubleshooting)
13. [Publishing This Code to GitHub (Runbook)](#13-publishing-this-code-to-github-runbook)
14. [Further Documentation](#14-further-documentation)

---

## 1. Overview

TraceMaster has two parts that are deployed side by side:

| Component | Path | Description |
|-----------|------|-------------|
| **Web UI** | `/` (repo root) | Pre-built single-page app (React + Vite build output) for operators and admins. |
| **Admin API** | `trace-master-admin/` | Laravel 11 REST API (`/api/v1`) with Sanctum token auth, MySQL storage, MQTT and Zebra label-printer integration. |

The UI reads its API location at runtime from `config.js`, so the same build can be deployed to any environment without rebuilding.

---

## 2. Architecture

```
            ┌──────────────────────────────┐
            │  Browser (Operator / Admin)  │
            └──────────────┬───────────────┘
                           │ HTTPS  (JSON + SSE)
                           ▼
 ┌─────────────────────────────────────────────────────┐
 │ Apache 2.4                                          │
 │  ├─ /                      → Web UI (index.html,    │
 │  │                           assets/, config.js)    │
 │  └─ /trace-master-admin/public/ → Laravel API       │
 └──────────────┬───────────────────────┬──────────────┘
                │                       │
        ┌───────▼──────┐        ┌───────▼────────┐      ┌─────────────────┐
        │  MySQL 8.0   │        │  MQTT broker   │      │ Zebra print     │
        │  (data,      │        │  (line / PLC   │      │ server (labels) │
        │  queue jobs) │        │   messages)    │      └─────────────────┘
        └──────────────┘        └────────────────┘
```

**Request flow:** UI → `POST /api/v1/login` → Sanctum bearer token → authenticated `/api/v1/*` calls → Controllers → Services → Eloquent models → MySQL / MQTT / print server.

**Multi-tenancy:** users belong to a `company_id`; most master-data models are filtered automatically by a global `CompanyScope`.

---

## 3. Tech Stack

| Layer | Technology |
|-------|-----------|
| Frontend | React SPA (pre-built with Vite), Tailwind CSS |
| Backend | PHP 8.2+, Laravel 11, Laravel Sanctum |
| Database | MySQL 8.0 |
| Messaging | MQTT (`php-mqtt/client`) |
| Excel import/export | `phpoffice/phpspreadsheet` |
| Web server | Apache 2.4 with `mod_rewrite` and `mod_headers` |
| Queue | Laravel database queue driver |

---

## 4. Repository Structure

```
.
├── index.html               # SPA entry point
├── config.js                # Runtime config (API_URL) — per environment
├── .htaccess                # SPA routing + Content-Security-Policy
├── assets/                  # Compiled JS/CSS bundles (build output)
├── images/                  # Static images and icons
├── favicon.png
└── trace-master-admin/      # Laravel API
    ├── app/                 # Controllers, Services, Models, Middleware, Helpers
    ├── config/              # Incl. mqtt.php, printing.php, cors.php, role_permissions.php
    ├── database/
    │   ├── migrations/      # Schema migrations
    │   └── seeders/         # Company, Role, Menu, SuperAdmin, Nomenclature seeders
    ├── docs/
    │   ├── ai/              # Architecture, DB, business rules, MQTT, SAP docs
    │   └── openapi/         # OpenAPI specs
    ├── public/              # Laravel web root (index.php)
    ├── routes/              # api.php, web.php, console.php
    ├── storage/             # Logs, cache, sessions (must be writable)
    ├── .env.example         # Environment template
    └── composer.json
```

> **Note:** This repository contains the **compiled** frontend. The frontend source code is maintained separately; to change the UI, rebuild it there and replace `index.html` + `assets/`.

---

## 5. Prerequisites

| Requirement | Version | Check with |
|-------------|---------|-----------|
| Ubuntu (recommended) | 22.04 LTS | `lsb_release -a` |
| PHP | 8.2 or newer | `php -v` |
| Composer | 2.x | `composer -V` |
| MySQL | 8.0 | `mysql --version` |
| Apache | 2.4 | `apache2 -v` |
| Git | 2.30+ | `git --version` |

Required PHP extensions: `mbstring`, `xml`, `curl`, `zip`, `gd`, `mysql`, `bcmath`, `intl`.

```bash
sudo apt update
sudo apt install -y apache2 mysql-server git unzip \
  php8.2 php8.2-cli php8.2-mysql php8.2-mbstring php8.2-xml php8.2-curl \
  php8.2-zip php8.2-gd php8.2-bcmath php8.2-intl libapache2-mod-php8.2
sudo a2enmod rewrite headers
```

Install Composer: <https://getcomposer.org/download/>

---

## 6. Installation

### 6.1 Clone the repository

```bash
cd /var/www/html
sudo git clone https://github.com/<your-account>/<your-repo>.git tracemaster
cd tracemaster
```

### 6.2 Install backend dependencies

```bash
cd trace-master-admin
composer install --no-dev --optimize-autoloader
```

> Skip this step if the `vendor/` folder is already committed in the repository.

### 6.3 Create the environment file

```bash
cp .env.example .env
php artisan key:generate
```

Edit `.env` and set at minimum (see [Configuration Reference](#7-configuration-reference)):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.example.com/trace-master-admin/public
CORS_ALLOWED_ORIGIN=https://your-domain.example.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=tracemaster
DB_USERNAME=tracemaster_user
DB_PASSWORD=<strong-password>
```

### 6.4 Create the database

```sql
CREATE DATABASE tracemaster CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'tracemaster_user'@'localhost' IDENTIFIED BY '<strong-password>';
GRANT ALL PRIVILEGES ON tracemaster.* TO 'tracemaster_user'@'localhost';
FLUSH PRIVILEGES;
```

### 6.5 Run migrations and seeders

```bash
php artisan migrate --force
php artisan db:seed --force      # first install only: companies, roles, menus, super admin
```

> Change the seeded super-admin password immediately after the first login.

### 6.6 Set file permissions

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
```

### 6.7 Optimise for production

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### 6.8 Configure the frontend

Edit `config.js` in the repository root so the UI points to this environment's API:

```js
window.APP_CONFIG = {
  API_URL: "https://your-domain.example.com/trace-master-admin/public/",
};
```

---

## 7. Configuration Reference

All backend settings live in `trace-master-admin/.env`. **Never commit this file.**

### Core

| Variable | Example | Purpose |
|----------|---------|---------|
| `APP_ENV` | `production` | Environment name. |
| `APP_DEBUG` | `false` | **Must be `false` in production.** |
| `APP_KEY` | *(generated)* | Encryption key — created by `php artisan key:generate`. |
| `APP_URL` | `https://…/trace-master-admin/public` | Public base URL of the API. |
| `APP_TIMEZONE` | `UTC` | Application time zone. |
| `CORS_ALLOWED_ORIGIN` | `https://your-domain.example.com` | UI origin allowed to call the API (scheme + host, no path). |

### Database & Queue

| Variable | Example | Purpose |
|----------|---------|---------|
| `DB_CONNECTION` | `mysql` | Database driver. |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | MySQL server. |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | — | Credentials. |
| `QUEUE_CONNECTION` | `database` | Queue driver (requires a worker, see §9). |
| `SESSION_DRIVER` / `CACHE_STORE` | `file` | Session and cache storage. |

### MQTT

| Variable | Default | Purpose |
|----------|---------|---------|
| `MQTT_ENABLED` | `true` | Enable/disable the MQTT integration. |
| `MQTT_HOST` / `MQTT_PORT` | `127.0.0.1` / `1883` | Broker address. |
| `MQTT_USERNAME` / `MQTT_PASSWORD` | — | Broker credentials. |
| `MQTT_TLS` | `false` | Use TLS for the broker connection. |
| `MQTT_TOPIC_PREFIX` | — | Prefix applied to topics. |
| `MQTT_PUBLISH_ENABLED` | `true` | Publish line messages. |
| `MQTT_PUBLISH_TOPIC_TEMPLATE` | `chassis_hvir_line1_{line_id}` | Topic template for published messages. |
| `MQTT_PUBLISH_QOS` | `1` | Publish QoS level. |

### Label Printing (Zebra)

| Variable | Purpose |
|----------|---------|
| `ZEBRA_PRINT_ENABLED` | Enable/disable label printing. |
| `ZEBRA_PRINT_SERVER_HOST` | Print server base URL. |
| `ZEBRA_PRINT_SERVER_ENDPOINT` | Print endpoint path (default `/api/print`). |
| `ZEBRA_PRINT_API_KEY` | Print server API key. |
| `ZEBRA_PRINTER_NAME` / `ZEBRA_TEMPLATE_NAME` | Target printer and label template. |
| `ZEBRA_PRINT_COPIES`, `ZEBRA_PRINT_TIMEOUT`, `ZEBRA_PRINT_RETRIES` | Print behaviour tuning. |

### Frontend (`config.js`)

| Key | Purpose |
|-----|---------|
| `API_URL` | Full URL of the Laravel `public/` folder, with trailing slash. |

---

## 8. Web Server (Apache) Setup

The UI uses absolute paths (`/assets/…`, `/config.js`), so it must be served from the **root of a virtual host**.

`/etc/apache2/sites-available/tracemaster.conf`:

```apache
<VirtualHost *:80>
    ServerName your-domain.example.com
    DocumentRoot /var/www/html/tracemaster

    <Directory /var/www/html/tracemaster>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    # Block access to sensitive files
    <DirectoryMatch "/\.git">
        Require all denied
    </DirectoryMatch>
    <FilesMatch "^\.env">
        Require all denied
    </FilesMatch>

    ErrorLog ${APACHE_LOG_DIR}/tracemaster_error.log
    CustomLog ${APACHE_LOG_DIR}/tracemaster_access.log combined
</VirtualHost>
```

```bash
sudo a2ensite tracemaster
sudo apache2ctl configtest
sudo systemctl reload apache2
```

Enable HTTPS (recommended):

```bash
sudo apt install -y certbot python3-certbot-apache
sudo certbot --apache -d your-domain.example.com
```

The root `.htaccess` already handles SPA routing (all unknown paths → `index.html`) and sets a Content-Security-Policy. If you serve the UI from a new domain, add it to `img-src` / `connect-src` in that policy.

---

## 9. Background Workers

`QUEUE_CONNECTION=database` means queued jobs wait in MySQL until a worker processes them. Run a worker with **systemd**:

`/etc/systemd/system/tracemaster-queue.service`:

```ini
[Unit]
Description=TraceMaster Laravel queue worker
After=network.target mysql.service

[Service]
User=www-data
Group=www-data
Restart=always
WorkingDirectory=/var/www/html/tracemaster/trace-master-admin
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --max-time=3600

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now tracemaster-queue
sudo systemctl status tracemaster-queue
```

---

## 10. Deploying Updates

```bash
cd /var/www/html/tracemaster
sudo git pull origin main

cd trace-master-admin
php artisan down                         # maintenance mode
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
php artisan up
```

**Frontend-only release:** replace `index.html` and `assets/` with the new build. Keep the environment's own `config.js`.

**Rollback:** `git checkout <previous-commit>` and repeat the steps above. Use `php artisan migrate:rollback` only if the release added migrations, and only after taking a database backup.

---

## 11. Security Checklist

- [ ] `APP_DEBUG=false` and `APP_ENV=production`
- [ ] `.env` is **not** committed to Git and is blocked by Apache
- [ ] `.git/` directories are **not** reachable from the browser
- [ ] HTTPS is enabled
- [ ] Seeded super-admin password changed
- [ ] Database user has access to the TraceMaster database only
- [ ] `CORS_ALLOWED_ORIGIN` set to the exact UI origin
- [ ] `storage/` and `bootstrap/cache/` writable by `www-data` only (not `777`)
- [ ] Regular MySQL backups scheduled (`mysqldump`)

> ⚠️ If a secret (database password, `APP_KEY`, API key, Git token) is ever pushed to a repository, **rotate it immediately**. Deleting the file does not remove it from Git history.

---

## 12. Troubleshooting

| Symptom | Likely cause | Fix |
|---------|-------------|-----|
| UI loads but every API call fails | Wrong `API_URL` in `config.js`, or CORS | Check `config.js`; set `CORS_ALLOWED_ORIGIN` in `.env`; run `php artisan config:cache`. |
| Page refresh gives 404 | `mod_rewrite` disabled or `AllowOverride None` | `sudo a2enmod rewrite`; set `AllowOverride All`; reload Apache. |
| HTTP 500 from API | Permissions, missing `.env` or `APP_KEY` | Check `storage/logs/laravel.log`; fix permissions (§6.6); run `php artisan key:generate`. |
| `.env` changes have no effect | Config is cached | `php artisan config:clear && php artisan config:cache` |
| Queued jobs never run | No queue worker | Start the worker (§9). |
| Labels do not print | Print server unreachable | Check `ZEBRA_PRINT_*` values and network access to the print server. |
| MQTT messages missing | Broker settings | Check `MQTT_*` values; test with `mosquitto_sub`. |

---

## 13. Publishing This Code to GitHub (Runbook)

How this code was published from the server to GitHub **without changing the live server folder** and **without storing GitHub credentials on the server**.

### Why not run Git directly in the live folder?

- It would create a `.git/` folder inside the web root, which could expose the full source over HTTP.
- `trace-master-admin/` already contains its own `.git/`. Git would store it as an empty link (mode `160000`), so the backend code would not be uploaded.

### Steps

**1. Create a GitHub Personal Access Token**

GitHub → *Settings* → *Developer settings* → *Personal access tokens*:

- **Classic token:** tick the `repo` scope, **or**
- **Fine-grained token:** select the target repository and set *Contents* to **Read and write**.

> A token without write permission causes: `remote: Write access to repository not granted … error: 403`.

**2. Copy the code into a temporary working folder**

```bash
cp -r /var/www/html/tracemaster /root/trace-master
```

**3. Remove nested Git metadata and secrets from the copy only**

```bash
rm -rf /root/trace-master/trace-master-admin/.git
rm -f  /root/trace-master/trace-master-admin/.env
```

**4. Create the repository (SHA-1 object format; GitHub does not support SHA-256)**

```bash
cd /root/trace-master
git init -b main --object-format=sha1
git config user.name  "Your Name"
git config user.email "you@example.com"
```

> Using `git config` without `--global` keeps the identity inside this copy only.

**5. Stage all files, including dot-files and ignored folders**

```bash
git add -A -f .
git status            # confirm .env is NOT listed (.env.example is fine)
git commit -m "Initial commit - tracemaster code"
```

**6. Push (the token is typed when prompted and is never saved)**

```bash
git remote add origin https://github.com/<your-account>/<your-repo>.git
git push -u origin main
# Username: <your-github-username>
# Password: <personal-access-token>
```

**7. Delete the temporary copy**

```bash
cd / && rm -rf /root/trace-master
```

### Errors met during publishing and their fixes

| Error | Cause | Fix |
|-------|-------|-----|
| `403 Write access to repository not granted` | Token lacks write permission | New token with `repo` scope / *Contents: Read and write*. |
| `error: remote origin already exists` | Remote added earlier | `git remote set-url origin <url>` |
| `receiving end does not support this repository's hash algorithm` | Repo created as SHA-256 | `git config --global --unset init.defaultObjectFormat`; delete the copy's `.git`; `git init --object-format=sha1`. |
| `! [rejected] main -> main (fetch first)` | GitHub repo already has a README | `git pull origin main --allow-unrelated-histories --no-edit` then push, or `git push --force` to overwrite. |
| Backend folder shows as empty on GitHub | Nested `.git` committed as a link (`160000`) | Remove `trace-master-admin/.git` from the copy and re-commit. |

### Credential hygiene

- Do **not** put the token in the URL (`https://TOKEN@github.com/...`); it would be saved in `.git/config` and shell history.
- Do **not** configure `credential.helper store` on shared servers.
- Check that nothing was saved: `git config --get-all credential.helper` (should print nothing) and `ls ~/.git-credentials` (should not exist).

---

## 14. Further Documentation

| Document | Location |
|----------|----------|
| Architecture | `trace-master-admin/docs/ai/ARCHITECTURE.md` |
| Database schema | `trace-master-admin/docs/ai/DATABASE.md` |
| Business rules | `trace-master-admin/docs/ai/BUSINESS_RULES.md` |
| API guidelines | `trace-master-admin/docs/ai/API_GUIDELINES.md` |
| MQTT flow | `trace-master-admin/docs/ai/MQTT_FLOW.md` |
| SAP integration | `trace-master-admin/docs/ai/SAP_INTEGRATION.md` |
| OpenAPI spec | `trace-master-admin/docs/openapi/planning-scan.yaml` |

---
