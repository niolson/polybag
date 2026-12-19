# The screenshot instance

A PolyBag checkout with its own `.env` and database, used only for screenshots. A git
worktree is the easy way to get one, and it keeps the main checkout free for other work.

Everything here is local and disposable. **Never point it at the dev database**
(`polybag` on 127.0.0.1:3307) or any real tenant: the steps below drop and recreate
the database they are given.

## 1. Checkout

```bash
git worktree add ~/sites/polybag-screenshots origin/main   # or reuse an existing one
cd ~/sites/polybag-screenshots
composer install && npm ci && npm run build
npx playwright install chromium   # if the runner says the browser is missing
```

## 2. `.env`

Copy the dev `.env`, then change:

```dotenv
APP_URL=http://127.0.0.1:8010
APP_KEY=                      # then: php artisan key:generate
DB_DATABASE=polybag_screenshots
CACHE_STORE=file
SESSION_DRIVER=file
QUEUE_CONNECTION=sync
MAIL_MAILER=log
FAKE_CARRIERS=true
```

File cache and sessions keep it off the dev Redis; the sync queue imports without workers.

## 3. Database

The app's MySQL user cannot create databases. With the dev MySQL container
(`~/repos/polybag-dev-db`):

```bash
docker exec "$(cd ~/repos/polybag-dev-db && docker compose ps -q | head -1)" sh -c \
  'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS polybag_screenshots CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON polybag_screenshots.* TO '"'"'polybag'"'"'@'"'"'%'"'"';"'
```

Then build it without `ShipmentSeeder`, whose test orders would show up in every list:

```bash
grep -q '^DB_DATABASE=polybag_screenshots$' .env && php artisan migrate:fresh --force
for s in SettingsSeeder ClientSeeder LocationSeeder ReferenceDataSeeder ChannelSeeder OperationalDefaultsSeeder; do
  php artisan db:seed --class=$s --force
done
```

## 4. The screenshot user

One admin, named as you want them to appear in the top bar, with app MFA already set up:
the Amazon scene turns `require_mfa` on, because Amazon imports refuse to run without it,
and the generic scene does too, so the Dashboard shows no "MFA is off" banner.
This writes the credentials to the gitignored `.scratch/screenshots/instance.env` that the
runner reads:

```bash
mkdir -p .scratch/screenshots && php artisan tinker --execute '
$alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"; $secret = "";
for ($i = 0; $i < 32; $i++) { $secret .= $alphabet[random_int(0, 31)]; }
$password = bin2hex(random_bytes(12));
$user = \App\Models\User::updateOrCreate(["username" => "jordan"], ["name" => "Jordan Lee", "password" => $password, "role" => "admin", "active" => true]);
$user->saveAppAuthenticationSecret($secret);
file_put_contents(".scratch/screenshots/instance.env", "SHOTS_URL=http://127.0.0.1:8010\nSHOTS_USERNAME=jordan\nSHOTS_PASSWORD={$password}\nSHOTS_TOTP_SECRET={$secret}\nSHOTS_APP_DIR=".getcwd()."\n");'
chmod 600 .scratch/screenshots/instance.env
```

The runner reads `.scratch/screenshots/` of the checkout it is run from, not the
instance's. When you run recipes from the main checkout, copy the file there (keep its
mode). Recipes and scenes are read from where you run them; the instance's own copy of
`demo:screenshot-data` loads the scene, so a worktree on `origin/main` lacks uncommitted
changes to the loader.

## A second instance

Each scene wants its own database: an active Amazon connection turns on Amazon UI
everywhere, so the generic scene cannot share the Amazon one. The generic set runs from
`polybag_screenshots_generic` on port 8011, in its own worktree, with these differences:

- `APP_URL=http://127.0.0.1:8011`, `DB_DATABASE=polybag_screenshots_generic`, and the
  same in `SHOTS_URL`.
- Leave `ChannelSeeder` out of step 3: its "Test Channel", "Amazon US" and "Shopify
  Store" would show in channel filters. The scene makes the channels it names.
- Step 5 takes a few minutes: the scene buys about two months of history through Batch
  Ship, then runs `stats:aggregate`.
- Save its credentials as `.scratch/screenshots/instance-generic.env` in the checkout
  you run recipes from, and pass `--instance=generic` to the runner. It then keeps its
  own session in `auth-state-generic.json`, so the two instances do not sign each other
  out.

## 5. Scene and server

```bash
php artisan demo:screenshot-data .claude/skills/screenshots/scenes/amazon.json
php artisan shipments:validate        # fake validator; makes the orders shippable
php artisan serve --port=8010 --no-reload
```

## Notes

- Served over plain http, the panel's font CSS (built with `secure_asset()`) asks for
  https. The runner sends those requests back over http; any other browser shows a
  fallback font.
- WebHID needs a secure context; `127.0.0.1` counts as one.
- The runner keeps its session in `.scratch/screenshots/auth-state.json`. Delete it to sign
  in again.
- To start over, repeat steps 3–5. Nothing else depends on this database.
