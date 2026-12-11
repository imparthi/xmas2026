# MAGIZHMAN Christmas Games registration

Tamil-first, bilingual registration website for the MAGIZHMAN Christmas competition. It includes a public registration form and a password-protected organizer dashboard. Entrants can choose multiple games; dashboard totals count people once, while game filters and CSV exports list one row per selected person/game.

## Local preview

Requires PHP 8.1+ with OpenSSL. From this folder, set two secrets and start PHP's development server:

```sh
export DASHBOARD_PASSWORD='use-a-long-unique-password-here'
export REGISTRATION_ENCRYPTION_KEY='use-a-different-random-secret-at-least-32-characters-long'
php -S 127.0.0.1:8000
```

Open `http://127.0.0.1:8000`. The organizer dashboard is linked in the page footer. The password and encryption key must be configured in the web server environment too; do not commit them or place them in public files. Keep the encryption key unchanged, because it is needed to decrypt existing registrations.

## Game names

Edit `games.php` to change game labels. Six supplied names are included; the final two are placeholders and should be replaced when confirmed.

## Deployment and domain

Deploy the PHP files to a PHP 8.1+ web host, configure both environment secrets in that host's control panel, enable HTTPS, and point `magiban.com` to the host using the DNS records supplied by the hosting provider. Keep the `data` directory writable by PHP; Apache access is denied with its `.htaccess` file. For Nginx or another server, also configure a rule that denies web access to `/data/`. Back up `data/registrations.enc` securely. The file is encrypted with AES-256-GCM; dashboard access uses a server-side session and an HTTP-only, SameSite cookie.

This workspace does not have the domain registrar or hosting credentials, so the domain is not connected or published from here.
