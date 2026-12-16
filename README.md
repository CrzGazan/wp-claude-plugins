# WP Site Doctor

WP Site Doctor checks the health of a WordPress website and explains the result in plain English. You do not need to be technical.

You give it your site address. It looks at your public pages, like a visitor would. Then it tells you a score out of 100, what is wrong, and what to do about it.

It checks five areas: Security, Updates, Speed, SEO and Stability.

It only looks. It never logs in, never changes anything and never sends forms. It reads public pages and files. It also sends one harmless POST request to the `xmlrpc.php` file, to see if that file is open. This POST changes nothing.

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

Full privacy policy: [PRIVACY.md](PRIVACY.md)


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
- A repeat check within the hour returns the saved result and does not count.
- At most 5 scans run at the same time. If the server is busy, you get a "busy" message. Try again in a minute.

## For developers

The repo has three parts.

- `scanner/` is a small PHP service (PHP 8.2+, ext-curl, ext-json, ext-openssl). It speaks MCP over HTTP (JSON-RPC, stateless) and offers one tool, `quick_scan`. No framework.
- `plugins/wp-site-doctor/` is the Claude plugin. It has the skill and the `.mcp.json` that points to the scanner.
- `shared/findings.json` is the one source for finding IDs, severities and text. Run `php bin/sync-findings.php` to copy it into `scanner/`.

The marketplace file is `.claude-plugin/marketplace.json` (name `ashot-wp-plugins`).

Run the tests:

```
cd scanner
composer install
vendor/bin/phpunit
```

To host the scanner yourself, see [docs/DEPLOY.md](docs/DEPLOY.md).

Scan rules: at most 60 outgoing requests per scan, and at most 45 seconds per scan. Each request has an 8 second timeout (4 seconds to connect). The home page is read up to 2 MB, other files up to 64 KB. At most 5 redirects. Only the home page may redirect to another site. Other files may only redirect within the same site (with or without `www.`). If they go to another site, they are skipped. Addresses that point to private or internal networks are refused.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

## Need help fixing this?

Ashot S. - WP Development Team Lead, VECTO Digital  
LinkedIn: https://www.linkedin.com/in/ashot-sanamyan  
Email: ashot@vecto.digital
