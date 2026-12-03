# Hostinger Unlimited Deployment & MySQL Guide (HTML/CSS/JS + PHP 8)

## 1. Why HTML/CSS/JS + PHP 8 + MySQL on Hostinger Unlimited

- Requires **zero Node.js processes**, zero `npm run build`, and stays well within Hostinger Unlimited shared limits.
- Frontend stays 100% pure **HTML, CSS, and Vanilla JavaScript** (`public_html/index.html`, `css/styles.css`, `js/app.js`).
- Secure database access, `password_hash`, `HttpOnly` sessions, RBAC, and `SELECT ... FOR UPDATE` transactions run in `public_html/api/*.php`.

## 2. Standard GitHub -> Hostinger Flow

1. **Local Development**:
   - Edit `public_html/` files directly.
   - Test with local PHP 8 + MySQL (Laragon / XAMPP) using `public_html/api/config.php` (copied from `config.example.php`).
2. **Push to GitHub**:
   - Commit `public_html/` (without `config.php`) and `database/*.sql`.
   - GitHub Actions CI (`.github/workflows/ci.yml`) checks that no secret config files are committed and lints all PHP files (`php -l`).
3. **Production Release on Hostinger Unlimited**:
   - First deploy: import `database/schema.sql` in phpMyAdmin, create `public_html/api/config.php` on Hostinger with production DB credentials.
   - Updates: pull from GitHub in hPanel -> Git (or upload changed files into `public_html/`), apply any new SQL migration in phpMyAdmin after backup, and verify `https://tudominio.com/api/health.php`.
