---
name: github-hostinger-deploy
description: >-
  Guides local development vs. production configuration, safe MySQL migrations,
  GitHub branching/commit workflows, and continuous deployment to Hostinger Unlimited
  for the HTML/CSS/JS + PHP 8 + MySQL stack. Use this skill when editing config,
  preparing SQL migrations, or deploying updates from GitHub to Hostinger.
---

# GitHub to Hostinger Unlimited Deployment Workflow

Use this skill for environment separation, MySQL schema hygiene, GitHub workflows, and Hostinger Unlimited deployment (`public_html/`).

## Core Principles

1. **Strict Environment Separation**:
   - Local development uses `public_html/api/config.php` (gitignored) pointing to local MySQL (`127.0.0.1:3306`).
   - Production credentials live exclusively in `public_html/api/config.php` on the Hostinger server (never committed to Git).
   - Keep `public_html/api/config.example.php` committed with placeholder values only.
2. **Safe MySQL Migrations**:
   - Never run destructive `DROP TABLE` or `TRUNCATE` scripts in production without an explicit backup.
   - Commit every schema change as an incremental SQL file in `database/` and back up Hostinger MySQL in hPanel before importing via phpMyAdmin.
3. **Clean GitHub Flow**:
   - `main` branch = deployable production code.
   - Never commit `public_html/api/config.php`, `.env`, `*.sql.gz` dumps with user data, or private keys.
4. **Hostinger Unlimited Deployment (`public_html/`)**:
   - Deploy `public_html/` contents via hPanel Git or File Manager (`index.html`, `css/`, `js/`, `images/`, `api/`, `.htaccess`).
   - Verify `.htaccess` blocks HTTP access to `config.php`, `config.example.php`, and `_bootstrap.php`.

## Reference

- Read [Hostinger Deployment & Migration Guide](./references/hostinger-deployment-guide.md) for exact steps.

## Pre-Deploy Verification Checklist

- [ ] `git status` shows no `config.php` or `.env` secret files staged or untracked.
- [ ] PHP syntax check passes (`php -l`) on all files in `public_html/api/`.
- [ ] `public_html/.htaccess` is present and blocks direct access to `config.php` and `_bootstrap.php`.
- [ ] `/api/health.php` returns `{"status":"ok","database":"connected"}` after deploy.
