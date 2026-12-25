# WP Site Doctor

WP Site Doctor checks the health of a WordPress website and explains the result in plain English. You do not need to be technical.

You give it your site address. It looks at your public pages, like a visitor would. Then it tells you a score out of 100, what is wrong, and what to do about it.

It checks five areas: Security, Updates, Speed, SEO and Stability.

## Three ways to check

1. **Quick check.** You give only your site address. Nothing to install. About 2 minutes.
2. **Deep check.** You install the free plugin Diagnora Site Check and paste one access code into Claude. You get a full report, with the inside of your site too.
3. **Check inside WordPress.** You install the same plugin and see the report in your WordPress admin (Diagnora, then Report, then Run check). You do not need Claude.

The Quick check only looks. It never logs in, never changes anything and never sends forms. It reads public pages and files. It also sends one harmless POST request to the `xmlrpc.php` file, to see if that file is open. This POST changes nothing.

## The Connector plugin

Diagnora Site Check is a small free WordPress plugin. It only reads. It changes nothing on your site. It keeps only its own 3 small records: code hashes, the last Run check report and the times of failed code tries. It answers only when someone sends the right access code.

What the Connector shares (and only this):

- WordPress version, and the newer version if an update is waiting.
- PHP version, memory limit, time limit and upload size.
- Plugins and themes: name, slug, version, active or not, and the newer version if an update is waiting. Inactive themes: slug and version only. A parent theme is listed like the active one.
- How many administrators you have, and a yes or no for a user named "admin". No names, no emails.
- Setting flags, like file editing, debug mode, "discourage search engines", plain permalinks and core auto-updates.
- Results of the fast WordPress Site Health tests.
- Database size, size of auto-loaded options, and the number of late scheduled tasks, all as numbers.
- Whether a persistent object cache is on, and whether WooCommerce is active (yes or no).
- The version of the Connector plugin.
- Counts of errors in the debug log, if there is one. Counts only, never the lines.
- A yes or no for known backup plugins.
- Free disk space, if PHP can read it.

It never shares user names or emails, passwords, keys, file contents, database content or plugin settings.

Access codes are random. You paste the code into your Claude chat. The scanner sends it only to your own site, in a request header, and never stores, caches or logs it. The plugin stores only a hash of each code. You can delete a code any time in the plugin. Treat it like a short-lived password. A Deep check code works for 1 hour. A code for the check inside WordPress works for 2 minutes, one time.

## Known vulnerabilities

The scanner also checks your plugins and themes against a list of known security problems. We keep a local copy of the list on our server, so nothing about your site is sent to anyone else for this.

Vulnerability data: Wordfence Intelligence (https://www.wordfence.com/threat-intel/). Each finding from this list links to its record.

## Install in Claude (app)

1. Open Claude.
2. Go to Customize, then Plugins.
3. Click Add marketplace.
4. Type `CrzGazan/wp-claude-plugins` and confirm.
5. Install the plugin called `wp-site-doctor`.
6. Start a chat and type: `Check my site mysite.com`

**Claude for work (Team or Enterprise):** your organization may block new connectors. If the plugin page says "Not available to org members", ask an owner of your organization to allow the `site-doctor` connector. Until then, Claude cannot reach the scanner and will not give a WP Site Doctor report.

## Install in Claude Code

Run these two commands:

```
/plugin marketplace add CrzGazan/wp-claude-plugins
/plugin install wp-site-doctor@ashot-wp-plugins
```

Then ask: `Check my site mysite.com`

## Use on claude.ai (web)

The web version cannot install plugins. Add the scanner as a custom connector instead:

1. Open Settings, then Connectors.
2. Click Add custom connector.
3. Paste this address: `https://plugins.vecto.digital/site-doctor/mcp`
4. Save, then ask Claude to check your site.

Without the plugin, Claude will not have the report format. The result is still correct, but the wording may differ.

## Privacy

Full privacy policy: [PRIVACY.md](PRIVACY.md). Terms: [TERMS.md](TERMS.md).


What is stored on the server:

- Scan results are kept for up to 1 hour so that a repeat check of the same site is fast. After 1 hour they are not used any more, and regular cleanup removes them.
- Rate-limit counters keep only a hash of the site name and of the site's server address, not the name or address itself. This is how we stop one site or one server from being checked too often.

What the scanner does not store:

- The scanner code never reads or stores the IP address of the person who calls it. (The web server may keep normal access logs. They can be turned off. See docs/DEPLOY.md.)
- We do not store passwords, keys or page content.

Limits:

- Each site can be scanned fresh 5 times per hour. A scan that fails also counts toward the 5.
- Each server address can be scanned fresh 10 times per hour, for all sites on it together. This stops someone from using many made-up site names to flood one server.
- The whole scanner runs at most 300 fresh scans per hour.
- A repeat Quick check within the hour returns the saved result and does not count. Deep checks are never saved.
- Deep checks have their own limit per hour: 20 per site and 40 per server address. There is no total limit for all sites, so one person cannot use up deep checks for everyone.
- At most 5 scans run at the same time. If the server is busy, you get a "busy" message. Try again in a minute.

## For developers

The repo has four parts.

- `scanner/` is a small PHP service (PHP 8.2+, ext-curl, ext-json, ext-openssl). It speaks MCP over HTTP (JSON-RPC, stateless) and offers two tools, `quick_scan` and `deep_scan`. No framework.
- `plugins/wp-site-doctor/` is the Claude plugin. It has the skill and the `.mcp.json` that points to the scanner.
- `wordpress/diagnora-site-check/` is the WordPress plugin (the Connector).
- `shared/findings.json` is the one source for finding IDs, severities and text. Run `php bin/sync-findings.php` to copy it into `scanner/`.
- `shared/fixtures/` holds the contract between the scanner and the Connector: `inside-report.json` (what the Connector sends) and `deep-scan-response.json` (what the scanner answers). Both test suites read them. To write them again, run the tests with `WPSDC_WRITE_FIXTURES=1`.

The marketplace file is `.claude-plugin/marketplace.json` (name `ashot-wp-plugins`).

Run the tests:

```
cd scanner
composer install
vendor/bin/phpunit
```

To host the scanner yourself, or to update a live scanner to Release 2, see [docs/DEPLOY.md](docs/DEPLOY.md).

Scan rules: at most 60 outgoing requests per scan, and at most 45 seconds per scan. Each request has an 8 second timeout (4 seconds to connect). The home page is read up to 2 MB, other files up to 64 KB. At most 5 redirects. Only the home page may redirect to another site. Other files may only redirect within the same site (with or without `www.`). If they go to another site, they are skipped. Addresses that point to private or internal networks are refused.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

## Need help fixing this?

Ashot S. - WP Development Team Lead, VECTO Digital  
LinkedIn: https://www.linkedin.com/in/ashot-sanamyan  
Email: ashot@vecto.digital
