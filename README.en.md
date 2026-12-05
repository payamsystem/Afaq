# Afaq — Personal Workspace

[فارسی](README.md) · [English](README.en.md)

![PHP quality checks](https://github.com/payamsystem/Afaq/actions/workflows/php-lint.yml/badge.svg?branch=main)

Afaq is a PHP web application for organizing personal work and everyday information. This repository contains the application source code and its installation and maintenance documentation.

## Main areas

Based on the pages and modules currently present in the repository:

- Dashboard and overview
- Calendar and events
- Tasks and notes
- Reminders and habits
- Contacts and contact groups
- Global search
- Profile and settings
- User, group, and permission administration
- Backups and administrative tools

The interface supports Persian, right-to-left layout, and the Jalali calendar. The application is organized around shared core code, modules, and common includes.

## Requirements

- PHP 8.1 or later (PHP 8.3 or 8.4 is recommended for new deployments)
- MySQL or MariaDB
- PHP extensions: `pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, and `calendar`
- HTTPS
- Apache 2.4 with `.htaccess` and `AllowOverride All` enabled

## Installation and migration

The complete installation and migration guide is available in [INSTALL_FA.md](INSTALL_FA.md).

Important points:

1. Back up the destination files and database before deployment.
2. Store production database settings in a private file outside both the repository and the document root.
3. Use [config.local.example.php](config.local.example.php) as a template only. Never commit real credentials.
4. Transfer uploaded attachments from the `uploads` directory separately, preserving their access controls and confidentiality.

## Security and maintenance

- The production configuration must remain outside the repository and web root. The default cPanel layout is documented in [docs/SECURITY-CREDENTIALS.md](docs/SECURITY-CREDENTIALS.md).
- SQL dumps, backups, logs, and real credentials must not be committed.
- Credentials previously committed to Git history must be treated as exposed. Removing a file from the latest revision does not erase older history; rotate affected passwords and review related keys and services.
- Before deploying sensitive configuration changes, verify the external configuration file and database connection in a controlled environment.

## Repository layout

- `app/` — core application code and business logic
- `admin/` — administration pages
- `assets/` — CSS, JavaScript, and interface assets
- `includes/` — shared components and application bootstrap
- `docs/` — security and maintenance documentation
- `INSTALL_FA.md` — Persian installation and migration guide

## Development

The primary maintenance branch is `main`. Pull requests are checked by GitHub Actions for PHP syntax compatibility with PHP 8.1, 8.3, and 8.4, and for valid tracked JSON files.
