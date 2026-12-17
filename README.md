# MAGIZHMAN Christmas Games registration

Tamil-first, bilingual registration website for the MAGIZHMAN Christmas competition. It includes a public registration form and a password-protected organizer dashboard. Entrants can choose multiple games; dashboard totals count people once, while game filters and CSV exports list one row per selected person/game.

## Local preview

Requires PHP 8.1+ with OpenSSL. From this folder, set two secrets and start PHP's development server:

```sh
export DASHBOARD_PASSWORD='use-a-long-unique-password-here'
export REGISTRATION_ENCRYPTION_KEY='use-a-different-random-secret-at-least-32-characters-long'
php -S 127.0.0.1:8000
```

Open `http://127.0.0.1:8000`. Use the Dashboard link in the header. Keep the encryption key unchanged so existing registrations can still be decrypted.

To configure a hashed dashboard password, run this in a private Bash terminal and enter the password when prompted:

```bash
read -rs -p 'Dashboard password: ' dashboard_password
printf '\n'
printf '%s' "$dashboard_password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'
unset dashboard_password
```

Set the resulting hash as the PHP environment variable `DASHBOARD_PASSWORD_HASH`. It takes precedence over `DASHBOARD_PASSWORD`, which requires at least 12 characters when used directly. Keep `REGISTRATION_ENCRYPTION_KEY` set to its existing value when changing the dashboard password.

## Game names

Edit `games.php` to change the six competitions offered on the registration form. Keep retired game IDs in `recordedGameLabels()` so existing entries can still be viewed and exported under their original competition.

## Deployment and domain

On Hostinger, deploy the app directly into `public_html`. If the settings are unavailable through PHP's environment, create `magiban-private.php` alongside `public_html` in File Manager. The site loads it automatically:

```php
<?php
putenv('DASHBOARD_PASSWORD_HASH=PASTE_FULL_HASH_HERE');
putenv('REGISTRATION_ENCRYPTION_KEY=PASTE_EXISTING_OR_NEW_KEY_HERE');
```

Paste the full hash, including its dollar signs. If this is the first setup and no registration key exists, generate one with `openssl rand -hex 32`. Keep this file outside `public_html` and out of Git. If the Dashboard still reports an incomplete setup, check the filename and folder, confirm the host has deployed the latest commit, and check that PHP can read the file.

Enable HTTPS and keep the `data` directory writable by PHP. Its `.htaccess` file denies web access on Apache. For another server, configure an equivalent rule for `/data/`. Back up `data/registrations.enc` securely. The file is encrypted with AES-256-GCM. Dashboard access uses a server-side session and an HTTP-only, SameSite cookie.
