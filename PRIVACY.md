# WP Site Doctor Privacy Policy

Last updated: 2026-12-16

WP Site Doctor is a free tool by Ashot S. (WP Development Team Lead, VECTO Digital). It checks the public health of a WordPress website. This policy covers the Claude plugin, the Diagnora Site Check WordPress plugin and the scanner service at https://plugins.vecto.digital/site-doctor/mcp.

## What we collect

- **The website address you ask to check.** For a Quick check, this is the only thing you send us.
- **Public pages of that website.** The scanner reads the home page and a small number of public files and links, the same way a visitor's browser would. It never logs in and never sends forms. It sends one harmless request to the site's xmlrpc.php to see if it answers.
- **For a Deep check and for Run check only:** an access code you create in the Connector plugin, and the inside report your site sends back when the scanner calls it with that code.
- We do not collect your name, email, account, passwords, keys or any personal data.
- The scanner code never reads or stores the IP address of the person who calls it. The web server that runs the scanner may keep standard access logs, as most web servers do.

## What the Connector shares

The Diagnora Site Check plugin only reads. When the scanner calls it with a valid code, it returns only this:

- WordPress version, and the newer version if an update is waiting.
- PHP version, memory limit, time limit and upload size.
- Plugins and themes: name, slug, version, active or not, and the newer version if an update is waiting. Inactive themes: slug and version only. If the active theme is a child theme, its parent theme is listed the same way as the active one.
- The number of administrators, and a yes or no for a user named "admin".
- Setting flags: file editing, debug options, "discourage search engines", plain permalinks and core auto-updates.
- Results of the fast Site Health tests (test id and status, such as good or critical).
- Database size, size of auto-loaded options and the number of late scheduled tasks, all as numbers.
- Whether a persistent object cache is on, and whether WooCommerce is active (yes or no).
- The version of the Connector plugin.
- Counts of error lines in the debug log, if one exists. Never the lines.
- A yes or no for known backup plugins.
- Free disk space, if PHP can read it.

It never shares user names or emails, passwords, salts, keys, file contents, database content or plugin settings.

## Access codes

- A code is random. The plugin stores only a SHA-256 hash of it and its end time, never the code itself.
- A Deep check code works for 1 hour. At most 3 codes are active at once. A code for the check inside WordPress works for 2 minutes and one time.
- You paste the code into your Claude chat. The scanner sends it only in a request header to your own site. The scanner never stores, caches or logs it.
- The plugin stores only a hash. The code stops working after 1 hour, and you can delete it any time in the plugin.
- Treat the code like a short-lived password.
- The plugin makes no outside call, except when you click Run check in the WordPress admin. That call goes to our scanner.
- The plugin keeps only its own 3 records in your WordPress database: the code hashes with their end times, the last Run check report, and the times of failed code tries in the last hour (at most 100). Deleting the plugin removes all 3.

## Known vulnerabilities

The scanner checks your plugin and theme versions against the Wordfence Intelligence list of known problems. We keep a local copy of that list on our server and look things up there. Nothing about you or your site is sent to Wordfence. Vulnerability data: Wordfence Intelligence (https://www.wordfence.com/threat-intel/).

## How we use it

- To build the health report you asked for.
- To stop abuse: we count how often each site and each server address is checked. We store only a hash (a one-way code) of the site name and server address, not the name or address itself.

## How long we keep it

- Quick check results are kept for up to 1 hour, so that a repeat check of the same site is fast. After 1 hour they are not used, and regular cleanup deletes them.
- Deep check results are never cached and never stored. The inside report is used once to build your report, then dropped.
- Rate-limit counters are deleted after about 1 hour.
- Web server access logs, if kept, follow the hosting server's normal log rotation.

## Sharing

- We do not sell or share any data with anyone.
- A Claude report goes only back to your Claude chat. A Run check report goes back to your WordPress admin, and the Connector keeps the last one there.
- The scanner runs on a server operated by VECTO Digital.

## Children

WP Site Doctor is not meant for people under 18.

## Contact

Questions or requests: ashot@vecto.digital
