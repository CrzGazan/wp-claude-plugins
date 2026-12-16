# Deploy WP Site Doctor (for Ashot)

You run every step yourself. Claude does not run deploy or push commands.

Note: menu names in Hestia may be named a bit differently in your Hestia version. Look for the closest name.

Replace these placeholders with your real values:

- `<user>`: the Hestia user that owns plugins.vecto.digital
- `<server-host>`: the server address you use for SSH
- `<path>`: the folder of the domain, for example `/home/<user>/web/plugins.vecto.digital`

Final result: `https://plugins.vecto.digital/site-doctor/mcp` answers MCP calls.

## 1. Check PHP

1. Open the Hestia panel and log in.
2. Click Web.
3. Click the pencil icon next to plugins.vecto.digital.
4. Find "Web Template PHP" (or "PHP version"). It must be 8.2 or newer. If not, pick 8.2 or higher and click Save. (The scanner does not run on older PHP.)
5. Open a terminal and connect:
   ```
   ssh <user>@<server-host>
   ```
6. Check the version and the three extensions:
   ```
   php -v
   php -m | grep -i -E "^(curl|json|openssl)$"
   ```
   You must see `curl`, `json` and `openssl` printed. The version must say 8.2 or higher. If an extension is missing, enable it in the Hestia panel (Server, php settings) or ask the VECTO server admin.

## 2. Give the domain its own PHP-FPM pool

This keeps scans from slowing down other VECTO sites.

1. In the Hestia panel click Web, then the pencil next to plugins.vecto.digital.
2. Click "Advanced Options".
3. Find "Backend Template" (the PHP-FPM template). Pick a template that makes one pool per domain. In Hestia this is the template named `default` for your PHP version, which creates a pool for this domain only. If you also see a limited template (for example `no-php` or shared ones), do not pick those.
4. If you want a hard limit, ask the server admin for a custom template with `pm.max_children = 6`. Five scans can run at once, so 6 is enough.
5. Click Save.
6. In the terminal, check that the pool exists (change 8.2 to your PHP version):
   ```
   ls /etc/php/8.2/fpm/pool.d/ | grep plugins.vecto.digital
   ```
   You should see a file for the domain.

## 3. Upload the scanner

Upload the `scanner/` folder from this repo into the `public_html` folder of the domain. It ends up at `<path>/public_html/scanner/`. Option A is `rsync`, option B is the file manager.

Why `public_html`: in Hestia, the custom document root (step 4) is a folder inside `public_html`.

### Option A: rsync (from your Mac Terminal)

1. Open Terminal.
2. Go to the repo folder:
   ```
   cd <path-to-your-local-wp-site-doctor-folder>
   ```
3. Run:
   ```
   rsync -av --exclude vendor --exclude var --exclude tests scanner/ <user>@<server-host>:<path>/public_html/scanner/
   ```

Use rsync, not `scp -r`. `scp -r` would also copy a local `vendor/` and `var/`, which you must not upload.

### Option B: Hestia file manager

1. Make a zip on your Mac. Open Terminal and run:
   ```
   cd <path-to-your-local-wp-site-doctor-folder>
   zip -r scanner.zip scanner -x "scanner/vendor/*" "scanner/var/*" "scanner/tests/*"
   ```
   This leaves out `vendor`, `var` and `tests`.
2. In Hestia click Web, then the folder or "File Manager" link for the domain. (If File Manager is not shown, open it from the top menu.)
3. Open `<path>/public_html`.
4. Click Upload and upload `scanner.zip`.
5. Right click the zip and click Extract. You should now have `<path>/public_html/scanner/`.
6. Delete `scanner.zip` from the server.

## 4. Point the web address at scanner/public

Important: only `scanner/public` may be reachable from the web. The folders `var/`, `vendor/`, `src/` and the file `findings.json` must never be reachable. Because the scanner sits inside `public_html`, this step is what keeps them hidden. Do not skip it.

### Way 1 (best): custom document root

1. In Hestia click Web, then the pencil next to plugins.vecto.digital.
2. Click "Advanced Options".
3. Find "Custom document root" (it may be called "Document Root"). Tick it.
4. Set the folder to `scanner/public`. Hestia adds it after `public_html`, so the full path becomes `<path>/public_html/scanner/public`.
5. Click Save.
6. Check the real path. In the terminal:
   ```
   ssh <user>@<server-host>
   grep -ri -E "DocumentRoot|root " /home/<user>/conf/web/plugins.vecto.digital/
   ```
   Every `DocumentRoot` and `root` line must show `<path>/public_html/scanner/public` (your real path). If a line shows another folder, for example `<path>/public_html` or `<path>/scanner/public`, the document root is not right. Fix the setting, or ask the server admin to set `DocumentRoot <path>/public_html/scanner/public` (and the Nginx `root`, if Nginx is used) for this domain. Then run the check again.

Now `https://plugins.vecto.digital/site-doctor/mcp` is handled by `scanner/public/.htaccess`, which accepts both `/mcp` and `/site-doctor/mcp`.

### Way 2: an Alias for /site-doctor/

Use this only if the domain root must stay as it is. In this case, do not put the scanner in `public_html`. Upload it to `<path>/scanner/` instead (in step 3, change `<path>/public_html/scanner/` to `<path>/scanner/`, and use the same folder in steps 5, 6 and 8). Then ask the server admin to add this to the domain's Apache config:
```
Alias /site-doctor/ <path>/scanner/public/
<Directory <path>/scanner/public>
    AllowOverride Options FileInfo AuthConfig
    Require all granted
</Directory>
```
When you map it as an Alias, you must also add this line to `scanner/public/.htaccess`, right after `RewriteEngine On`:
```
RewriteBase /site-doctor/
```
Then upload the file again.

## 5. Install the PHP packages on the server

1. In the terminal (already connected with `ssh <user>@<server-host>`):
   ```
   cd <path>/public_html/scanner
   composer install --no-dev --optimize-autoloader
   ```
2. You should see "Generating optimized autoload files". If `composer` is not found, ask the server admin to install it, or use `php composer.phar` after downloading it from getcomposer.org.

## 6. Make scanner/var writable

The scanner stores its cache, rate counters and slot files in `scanner/var/`. The PHP user must be able to write there. On Hestia the PHP user is `<user>`.

```
cd <path>/public_html/scanner
mkdir -p var
chown -R <user>:<user> var
chmod -R 750 var
```

If scans fail with "Internal error" later, the first thing to check is this folder.

## 7. Check Apache settings (AllowOverride and mod_rewrite)

The `.htaccess` file uses `Options` and `mod_rewrite`. If the server does not allow this, the page shows 500 Internal Server Error.

1. Check mod_rewrite is on:
   ```
   apachectl -M 2>/dev/null | grep rewrite
   ```
   You should see `rewrite_module`. (On Hestia, Nginx may sit in front of Apache. This is fine, Apache still runs the .htaccess.)
2. Check AllowOverride for the domain's folder:
   ```
   grep -ri "AllowOverride" /home/<user>/conf/web/plugins.vecto.digital/ /etc/apache2/conf-enabled/ 2>/dev/null
   ```
   It must include `Options`, `FileInfo` and `AuthConfig` (or be `All`). `AuthConfig` is needed for the `Require all denied` rule in `.htaccess`. If it says `None`, ask the server admin to change it to `AllowOverride All` for this domain.
3. Check the web template. In Hestia click Web, the pencil, Advanced Options, and look at "Web Template". Use an Apache+Nginx template (for example `default`). An Nginx-only template ignores `.htaccess`. Then the file rules do not work and Test C below is your only safety net, and it will fail.
4. If you get a 500 after upload, read the error log:
   ```
   tail -n 20 /var/log/apache2/domains/plugins.vecto.digital.error.log
   ```
   Lines like "Options not allowed here" or "Invalid command RewriteEngine" mean check 1 or 2 of this step.

## 8. Set up the hourly cleanup

Old cache and counter files must be removed. The README says results are not used after 1 hour and are removed by regular cleanup. This job is that cleanup. Add an hourly job:

1. In the Hestia panel click Cron.
2. Click Add Cron Job.
3. Set Minute to `17` and set Hour, Day, Month and Day of week to `*`.
4. In Command paste this (change the path to your real layout):
   ```
   find /home/<user>/web/plugins.vecto.digital/public_html/scanner/var/cache /home/<user>/web/plugins.vecto.digital/public_html/scanner/var/rate -type f -mmin +60 -delete
   ```
5. Click Save.

## 9. Test with curl

Run these from your Mac Terminal (not on the server).

### Test A: tools/list

```
curl -s -X POST https://plugins.vecto.digital/site-doctor/mcp \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

Expected: a JSON answer that contains `"name":"quick_scan"`.

### Test B: scan a known site

```
curl -s -X POST https://plugins.vecto.digital/site-doctor/mcp \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"quick_scan","arguments":{"url":"wordpress.org"}}}'
```

Expected: JSON with `"isError":false` and a `structuredContent` object with `is_wordpress`, `score`, `verdict`, `areas` and `findings`, and `"cached":false`. Each finding has a title, meaning and fix.

Run Test B a second time. Expected: `"cached":true`.

### Test C: files must be hidden

```
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/findings.json
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/var/
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/vendor/autoload.php
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/findings.json
```

Expected: each one prints `403` or `404`. If any prints `200`, stop. Step 4 is wrong. Fix it before you tell anyone about the scanner.

## 10. Update later

There is no data to move. Cache and counters are temporary.

1. Upload `scanner/` again (step 3, same command or a new zip). Both ways skip `var/` and `vendor/`, so the ones on the server stay.
2. On the server:
   ```
   cd <path>/public_html/scanner
   composer install --no-dev --optimize-autoloader
   ```
3. Run Test A and Test B again.

If you change `shared/findings.json`, run `php bin/sync-findings.php` in the repo first, then upload.

## 11. Optional: access logs

The scanner code never reads caller IPs, but the web server writes normal access logs with IPs. The README says they can be turned off. To do that, or to keep them short:

1. In Hestia click Web, then the pencil next to plugins.vecto.digital.
2. Look for the option to disable access logs for the domain (it may be named a bit differently, or may need the server admin). Turn it off, or ask the admin to rotate logs for this domain after 7 days or less.
3. Click Save.

## Push to GitHub

1. Open https://github.com/new in your browser.
2. Repository name: `wp-claude-plugins`.
3. Choose Public.
4. Do not tick "Add a README", "Add .gitignore" or "Add a license". The repo already has them.
5. Click Create repository.
6. Open Terminal and go to the repo folder:
   ```
   cd <path-to-your-local-wp-site-doctor-folder>
   ```
   Then check the remotes:
   ```
   git remote -v
   ```
   If this already prints an `origin`, skip the `git remote add` command below.
7. The current branch is `wp-site-doctor-release-1`. First check which branches exist:
   ```
   git branch
   ```
   If `main` is in the list, you can merge into it so `main` is the public branch:
   ```
   git checkout main
   git merge wp-site-doctor-release-1
   ```
   If `main` is not in the list, either push the branch as it is (use `wp-site-doctor-release-1` below), or rename it:
   ```
   git branch -M main
   ```
8. Add the remote and push. Skip the `git remote add` line if `git remote -v` already showed `origin`. (Use `main` if you merged, otherwise `wp-site-doctor-release-1`):
   ```
   git remote add origin https://github.com/CrzGazan/wp-claude-plugins.git
   git push -u origin <branch>
   ```
9. Refresh the repo page on GitHub. You should see the files.

If you pushed a branch other than `main`, open Settings, then Branches on GitHub and set it as the default branch, so that `/plugin marketplace add CrzGazan/wp-claude-plugins` finds the marketplace file.
