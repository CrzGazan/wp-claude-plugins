# Deploy WP Site Doctor (for Ashot)

You run every step yourself. Claude does not run deploy or push commands.

Menu names in Hestia can be a bit different in your version. Look for the closest name.

Real values for this server:

- Hestia user: `plugins_usr`
- Scanner folder: `/home/plugins_usr/web/plugins.vecto.digital/public_html/scanner`
- Document root: `/home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/public`
- Web template: Nginx only (the "wordpress" template). It ignores `.htaccess`.
- PHP: PHP-FPM 8.4
- Live address: `https://plugins.vecto.digital/site-doctor/mcp`

# Part 1. Update to Release 2 (the server is already live)

## What changed

- New tool `deep_scan`. It calls your WordPress site first (with a code), then runs all checks.
- New free check for known plugin and theme problems. It uses a local copy of the Wordfence list.
- New folders in `scanner/var/`: `callback` (a second rate limit) and `vulns` (the list and a lock file).
- New file `scanner/var/config.php` (holds the Wordfence key).
- New daily job that downloads the list.
- The hourly cleanup job now also cleans `var/callback`.
- New WordPress plugin: Diagnora Site Check 0.1.5.
- Claude plugin goes to 0.2.0. Scanner reports version 0.2.6.

Files Claude gives you:

- `site-doctor-scanner-0.2.6.zip` (the scanner, ready to upload)
- `diagnora-site-check-0.1.5.zip` (the WordPress plugin)

Put both zips in your Mac `Downloads` folder.

## Step 1. Get the Wordfence API key

1. Open https://www.wordfence.com in your browser.
2. Create a free account, or log in.
3. Click Account.
4. Click Integrations.
5. Create a new API key for the Intelligence feed. Give it the name `site-doctor`.
6. Copy the key. Keep it only for step 3 below.

Do not paste this key into Claude chat. Do not put it in git. Do not email it.

## Step 2. Upload the new scanner

The zip has one top folder called `scanner`. The safe way is to keep the old folder as a backup, put the new one in its place, and move `var` across. Nothing is overwritten.

1. Open the Hestia panel and log in as `plugins_usr`.
2. Click Web. Click the File Manager link for plugins.vecto.digital.
3. Open `web/plugins.vecto.digital/public_html`. You see the folder `scanner`.
4. Right click `scanner`. Click Rename. Type `scanner-old`. Save.
5. Click Upload. Choose `site-doctor-scanner-0.2.6.zip` from Downloads.
6. Right click the zip. Click Extract. The destination must be `public_html` itself.
7. You now see a new `scanner` folder and the old `scanner-old` folder. Open the new `scanner`. You must see `bin`, `public`, `src`, `vendor` and `findings.json`.
8. Open `scanner-old`. Find the folder `var`. Move it (cut and paste, or Move) into the new `scanner` folder. Now `scanner/var` holds your cache, rate files and the list from before.
9. Check `scanner/vendor/autoload.php` exists and `scanner/var` exists.
10. Delete `site-doctor-scanner-0.2.6.zip` from the server.
11. Keep `scanner-old` until Step 9 passes. After that, delete it. (If something breaks, rename `scanner` to `scanner-broken` and `scanner-old` back to `scanner`. That puts Release 1 back.)

If you see `src`, `public` or `vendor` directly inside `public_html`, you extracted in the wrong place. Delete those folders (not `scanner` and not `scanner-old`) and extract again.

All files made in the File Manager belong to `plugins_usr`. That is right, because PHP runs as `plugins_usr` and must write in `var`.

## Step 3. Create the config file with the key

1. In the File Manager open `/home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var`.
2. Click New File. Name it `config.php`.
3. Open the new file in the editor. Type or paste exactly this, with your real key in place of `PASTE-YOUR-KEY-HERE`:
   ```
   <?php return ['wordfence_api_key' => 'PASTE-YOUR-KEY-HERE'];
   ```
4. Save.
5. Right click `config.php`, click Permissions (or Chmod), and set it to `600`. If Hestia does not allow 600, use `640`.

Only this file holds the key. Never copy it anywhere else.

## Step 4. Make sure var is writable

1. Open Terminal on your Mac and connect (`<server-host>` is the address you always use for SSH to this server). If the server refuses `plugins_usr`, stop and tell Claude. Steps 7, 8 and 10 also need this connection.
   ```
   ssh plugins_usr@<server-host>
   ```
2. Run:
   ```
   cd /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner
   mkdir -p var/callback var/vulns
   chmod -R 750 var
   chmod 600 var/config.php
   ```
3. Check the owner. Every line must say `plugins_usr`:
   ```
   ls -ld /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var/*
   ```
4. Also check the PHP version here. It must say 8.2 or higher:
   ```
   php -v
   ```

## Step 5. Add the daily update job

The scanner uses a big list. The job needs more memory than the web server gives, so the command sets 512 MB.

1. In Hestia click Cron.
2. Click Add Cron Job.
3. Minute: `23`. Hour: `3`. Day, Month, Day of week: `*`.
4. Command (paste all of it):
   ```
   php -d memory_limit=512M /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/bin/update-vulns.php
   ```
5. Click Save.

## Step 6. Update the hourly cleanup job

1. In Hestia click Cron.
2. Find the job that runs `find ... -mmin +60 -delete`. Click the pencil to edit it.
3. Replace the command with this (it adds `var/callback`; do not add `var/vulns`):
   ```
   find /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var/cache /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var/rate /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var/callback -type f -mmin +60 -delete
   ```
4. Click Save.

## Step 7. Run the update once by hand

Do not wait a day.

1. In the Terminal, still connected by SSH, run:
   ```
   php -d memory_limit=512M /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/bin/update-vulns.php
   ```
2. It takes a minute or two. At the end you must see two lines: `Index written: <number> records` and `Sample: <a title>`. The number must be 10000 or more.
3. If you see an error, copy the error text (it never shows the key) and send it to Claude.

You can also use the Hestia cron "run now" button instead (the play icon next to the job). Then check the file in step 8.

## Step 8. Check the list file and the memory

1. Check the file exists and see its size:
   ```
   ls -la /home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var/vulns/
   ```
   You must see a folder called `current`. Inside it (`ls -la .../var/vulns/current/`) you must see `meta.json` and many small files like `plugin-3f.json`. A leftover `index.json` from the old version is deleted by the first update.
2. Check the scanner memory with the list loaded (this is one line):
   ```
   php -r 'require "/home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/vendor/autoload.php"; $i = SiteDoctor\Vulns\VulnIndex::load("/home/plugins_usr/web/plugins.vecto.digital/public_html/scanner/var/vulns/current"); $i->lookup("plugin", "akismet", "1.0"); echo round(memory_get_peak_usage(true)/1048576), " MB\n";'
   ```
3. It prints a number of MB. If it is 16 or less, good. If it is more than 16, tell Claude the number.
4. Make sure the web address does not show the file. Run on your Mac:
   ```
   curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/var/vulns/current/meta.json
   curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/var/config.php
   curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/var/config.php
   ```
   Each must print `403`, `404` or `405`. If one prints `200`, stop and tell Claude.

## Step 9. Test the live scanner

Run these on your Mac Terminal.

Test 1, tools list. It must show both `quick_scan` and `deep_scan`:

```
curl -s -X POST https://plugins.vecto.digital/site-doctor/mcp \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

Test 2, quick scan. It must say `"isError":false`:

```
curl -s -X POST https://plugins.vecto.digital/site-doctor/mcp \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"quick_scan","arguments":{"url":"wordpress.org"}}}'
```

Test 3, code with bad characters. It must return `code_invalid`, with no scan data. (The scanner rejects it at once and does not call any site.)

```
curl -s -X POST https://plugins.vecto.digital/site-doctor/mcp \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"deep_scan","arguments":{"url":"wordpress.org","code":"bad code!"}}}'
```

Test 4, files must stay hidden. Each must print `403`, `404` or `405`. `200` is bad:

```
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/findings.json
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/var/config.php
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/vendor/autoload.php
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/findings.json
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/var/
curl -s -o /dev/null -w "%{http_code}\n" https://plugins.vecto.digital/scanner/vendor/autoload.php
```

## Step 10. Check the server does not log POST bodies

Claude sends the site address and the access code in the body of a POST request to the scanner. Then the scanner sends the code in a header to the WordPress site. The web server must never write the POST body in its log.

1. In the Terminal on the server, find the log (this is the Hestia default path):
   ```
   ls /var/log/nginx/domains/ | grep plugins.vecto.digital
   ```
   If the folder or file is not there, or you get "permission denied", tell Claude. Do not guess.
2. Run Test 3 from Step 9 once, so there is a fresh line. Then show the last lines:
   ```
   tail -n 5 /var/log/nginx/domains/plugins.vecto.digital.log
   ```
3. Look at the line for your Test 3 call. It may only hold: the time, the method and path (like `POST /site-doctor/mcp`), the status, the size, the referrer and the user agent.
4. It must NOT show `bad code`, `deep_scan`, `jsonrpc` or any JSON. If it does, stop and tell Claude.

The default Nginx log does not log bodies. This step only confirms nobody changed it.

## The order from here

Do the steps below in this order. The scanner is already live (Steps 1 to 10). It also works with the old Claude plugin 0.1.2, so users see no change yet.

1. Install and test the Connector on staging from the zip (Steps 11 and 12).
2. Run Plugin Check and check "Tested up to" (Steps 13 and 14).
3. Submit to wordpress.org and wait for approval (Step 15).
4. Only after approval: merge and push `release-2` and update the Claude plugin (Steps 16 and 17).

Why this order: the new Claude plugin (0.2.0) tells people to install the Connector from wordpress.org. Until wordpress.org approves it, people could not find it. So until approval, nothing public changes for users.

## Step 11. Install the Connector on a VECTO staging site

1. Open the wp-admin of a VECTO staging site (a test site, not a client live site).
2. Click Plugins, then Add New Plugin, then Upload Plugin.
3. Choose `diagnora-site-check-0.1.5.zip` from Downloads. Click Install Now.
4. Click Activate Plugin.
5. In the left menu click Diagnora.

## Step 12. Test the Connector on staging

Your Claude plugin is still 0.1.2 here. That is fine: the deep check tool comes from the live scanner. Claude's wording may look a bit different until you update to 0.2.0 in Step 17.

Test each one and write down pass or fail.

1. **Run check.** Open Diagnora, Report tab. Click Run check. Wait. You must see a score and findings. The footer with your name and email must show at the bottom.
2. **Create code.** Click the Claude access tab. Click Create access code. A code shows once. Copy it.
3. **Claude deep check.** Open a Claude chat with the WP Site Doctor plugin. Type: `Deep check my site <staging address>. My code is <paste code>.` You must get a full report with inside data (plugins, PHP version, and so on).
4. **Bad codes.** In Claude type the same, but use this made-up code: `Abcdefghij0123456789Abcdefghij0123456789abc`. Claude must say the code is not valid (`code_invalid`). It must show no inside data. Then try the 10-character made-up code `Abcdefg123`. The answer must be the same.
5. **Plain permalinks.** In wp-admin click Settings, then Permalinks. Pick Plain and Save. Create a new code and run the Claude deep check again. It must still work. Then set permalinks back to what they were and Save.
6. **Child theme.** Use (or make) a staging site with a child theme active. Run the check. The parent theme must not be listed as unused.
7. **Redirect to www.** Use a site that redirects to the www address. Ask Claude to deep check it with the non-www address. Claude must tell you to use the www address.
8. **WordPress in a folder (only if you have one).** If a staging site has WordPress in a folder (like `staging.example.com/blog/`), click Run check there. It must work. In Claude, give the address with the folder.
9. **Cancel codes.** In the Claude access tab click Cancel all codes. Try the old code in Claude. It must fail.

If any test fails, tell Claude which one and what you saw.

## Step 13. Run Plugin Check (before wordpress.org)

1. On the staging site click Plugins, Add New Plugin. Search for `Plugin Check` (https://wordpress.org/plugins/plugin-check). Install and activate it.
2. Click Tools, then Plugin Check.
3. In the plugin list pick `Diagnora Site Check`. Click Check it.
4. Send the full list of errors and warnings to Claude. Claude fixes them and gives you a new zip.
5. Do not submit until the list is clean (or Claude says the rest is fine).

## Step 14. Check "Tested up to"

1. Open https://wordpress.org/download in your browser.
2. Read the current WordPress version (only major and minor, for example 6.9).
3. The `readme.txt` says `Tested up to: 7.2`. If the current version is higher, tell Claude. Claude updates the file and the version number.

## Step 15. Submit to wordpress.org and wait

1. Open https://wordpress.org/plugins/developers/add/ and log in with the account `Ashot2oo1`.
2. Choose the zip `diagnora-site-check-0.1.5.zip`.
3. Click Upload.
4. Wait for the review email. This can take days or weeks. If the reviewers ask for changes, send their email to Claude.
5. Do not do Step 16 or Step 17 before the approval email. Until then, nothing public changes for users.

## Step 16. Git: merge and push release-2 (after approval)

Claude made a bundle file: `wp-site-doctor-release-2.bundle`. It carries the `release-2` branch. Run these in the Mac Terminal. Use your CrzGazan GitHub account. Do not use force push.

1. Put `wp-site-doctor-release-2.bundle` in your Mac `Downloads` folder.
2. Go to your repo folder:
   ```
   cd <path-to-your-local-wp-site-doctor-folder>
   ```
3. Switch to main and get the latest:
   ```
   git checkout main && git pull
   ```
4. Bring the branch in from the bundle:
   ```
   git fetch ~/Downloads/wp-site-doctor-release-2.bundle release-2:release-2
   ```
   If git says a commit is missing (for example "Repository lacks these prerequisite commits"), stop and tell Claude. Claude makes a new bundle for you.
5. Merge it:
   ```
   git merge release-2
   ```
   If git opens a text editor with a message, do not change the text. Save and close it (in `vim`: type `:wq` and press Enter. In `nano`: press Control+X, then Y, then Enter).
6. Push:
   ```
   git push origin main
   ```
   If git asks for a login, use the CrzGazan account (a personal access token as the password).
7. Open https://github.com/CrzGazan/wp-claude-plugins and check the new files are there.

## Step 17. Update the Claude plugin to 0.2.0 (after approval)

1. Open Claude.
2. Go to Customize, then Plugins.
3. Open the marketplace `CrzGazan/wp-claude-plugins`.
4. Click Update. The version must say 0.2.0.
5. Open a new chat. Type: `Check my site wordpress.org`. You must get a report.
6. Install the Connector on a staging site from wordpress.org (Plugins, Add New Plugin, search "Diagnora Site Check"). Create a code and run one Claude deep check. You must get a full report.

## About the deep check limits

Every deep check calls the owner's site first. These calls have their own limit per hour: 20 per checked site and 40 per server address (IP) of the checked sites. There is no total limit for all sites together, so one person cannot use up the deep checks for everyone.

There is no limit per caller address. All Claude users reach the scanner from Anthropic's servers, so they share a few addresses. A limit per caller address would block everyone at once. The scanner also never reads or stores the caller's address. The cost: someone could use up the 20 calls for one site, and then that site waits up to 1 hour for its next deep check.

## End-to-end checklist

Tick each one.

- [ ] New `scanner` in place, `var/` moved across, `scanner-old` deleted after tests
- [ ] `var/config.php` has the key, permission 600 (or 640)
- [ ] Daily job at 03:23 added
- [ ] Hourly cleanup job includes `var/callback`
- [ ] `update-vulns.php` ran, `var/vulns/current/meta.json` exists, records 10000 or more
- [ ] Memory number is 16 MB or less (or Claude told)
- [ ] Test 1 to Test 4 pass on the live address
- [ ] Nginx log has no POST body
- [ ] Connector installed on staging, all tests in Step 12 pass
- [ ] Plugin Check list sent to Claude and clean
- [ ] "Tested up to" checked
- [ ] Zip submitted to wordpress.org
- [ ] wordpress.org approval email received
- [ ] `release-2` merged and pushed (after approval)
- [ ] Claude plugin updated to 0.2.0 and a Quick check and a Deep check work

# Part 2. First-time setup (reference)

This part was written for the first deploy. Release 1 is already live, so you only need it for a new server. Note: the live server uses an Nginx-only web template, which ignores `.htaccess`. On this server the document root `scanner/public` is what keeps `var/`, `vendor/` and `src/` hidden. The Apache steps (7) do not apply to it.

Replace these placeholders with your real values:

- `<user>`: the Hestia user that owns the domain (here `plugins_usr`)
- `<server-host>`: the server address you use for SSH
- `<path>`: the folder of the domain, for example `/home/<user>/web/plugins.vecto.digital`

### 1. Check PHP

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

### 2. Give the domain its own PHP-FPM pool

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

### 3. Upload the scanner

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

### 4. Point the web address at scanner/public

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

### 5. Install the PHP packages on the server

1. In the terminal (already connected with `ssh <user>@<server-host>`):
   ```
   cd <path>/public_html/scanner
   composer install --no-dev --optimize-autoloader
   ```
2. You should see "Generating optimized autoload files". If `composer` is not found, ask the server admin to install it, or use `php composer.phar` after downloading it from getcomposer.org.

### 6. Make scanner/var writable

The scanner stores its cache, rate counters and slot files in `scanner/var/`. The PHP user must be able to write there. On Hestia the PHP user is `<user>`.

```
cd <path>/public_html/scanner
mkdir -p var
chown -R <user>:<user> var
chmod -R 750 var
```

If scans fail with "Internal error" later, the first thing to check is this folder.

### 7. Check Apache settings (AllowOverride and mod_rewrite)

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

### 8. Set up the hourly cleanup

Old cache and counter files (cache, rate and callback) must be removed. The README says results are not used after 1 hour and are removed by regular cleanup. This job is that cleanup. Add an hourly job:

1. In the Hestia panel click Cron.
2. Click Add Cron Job.
3. Set Minute to `17` and set Hour, Day, Month and Day of week to `*`.
4. In Command paste this (change the path to your real layout):
   ```
   find /home/<user>/web/plugins.vecto.digital/public_html/scanner/var/cache /home/<user>/web/plugins.vecto.digital/public_html/scanner/var/rate /home/<user>/web/plugins.vecto.digital/public_html/scanner/var/callback -type f -mmin +60 -delete
   ```
5. Click Save.

### 9. Test with curl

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

### 10. Update later

There is no data to move. Cache and counters are temporary.

1. Upload `scanner/` again (step 3, same command or a new zip). Both ways skip `var/` and `vendor/`, so the ones on the server stay.
2. On the server:
   ```
   cd <path>/public_html/scanner
   composer install --no-dev --optimize-autoloader
   ```
3. Run Test A and Test B again.

If you change `shared/findings.json`, run `php bin/sync-findings.php` in the repo first, then upload.

### 11. Optional: access logs

The scanner code never reads caller IPs, but the web server writes normal access logs with IPs. The README says they can be turned off. To do that, or to keep them short:

1. In Hestia click Web, then the pencil next to plugins.vecto.digital.
2. Look for the option to disable access logs for the domain (it may be named a bit differently, or may need the server admin). Turn it off, or ask the admin to rotate logs for this domain after 7 days or less.
3. Click Save.
