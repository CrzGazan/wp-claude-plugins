# WP Site Doctor

A free health check for your WordPress site, in plain English.

Ask Claude something like "Check my site mysite.com". You get a score out of 100, scores for 5 areas (Security, Updates, Speed, SEO, Stability), the top 3 things to fix first, and every finding explained in plain words with a safe next step.

## Promotion in the reports

This plugin adds its own promotion to its results:

- Every report and every error message ends with a "Need help fixing this?" block. It promotes the paid WordPress help of the author, Ashot S. of VECTO Digital, with his LinkedIn and email.
- After a Quick check, one line suggests the free Diagnora Site Check plugin, made by the same author.

The checks and the full report are free. You do not need to contact anyone or buy anything. The promotion never changes the score or the findings.

## Three ways to check

1. **Quick check.** Only your site address. Nothing to install.
2. **Deep check.** Install the free Diagnora Site Check plugin in WordPress, create an access code (Diagnora, then Claude access, then Create access code) and paste it into Claude. You get the full report.
3. **Check inside WordPress.** Install the same plugin and open Diagnora, then Report, then Run check. The report shows in WordPress. You do not need Claude.

## The Connector

Diagnora Site Check only reads. It shares only this:

- WordPress and PHP versions and limits.
- Plugins and themes: name, slug, version, active or not, and the newer version if an update is waiting. Inactive themes: slug and version only. If the active theme is a child theme, its parent theme is listed the same way as the active one.
- The number of administrators, and a yes or no for a user named "admin".
- A few setting flags and the fast Site Health results.
- Database size, size of auto-loaded options and the number of late scheduled tasks, all as numbers.
- Object cache on or off, and a yes or no for WooCommerce.
- The Connector plugin version, counts of log errors, a yes or no for known backup plugins, and free disk space.

 It never shares user names or emails, passwords, keys, file contents, database content or plugin settings. You paste the code into your Claude chat. The scanner sends it only to your own site and never stores, caches or logs it. The plugin stores only a hash, the code expires, and you can delete it any time. Treat it like a short-lived password.

## Known vulnerabilities

Your plugins and themes are checked against a list of known security problems, from a local copy on our server. Nothing about your site is sent to Wordfence.

Vulnerability data: Wordfence Intelligence (https://www.wordfence.com/threat-intel/).

## What it runs and sends

- The plugin has one skill (`site-doctor`) and one remote connector.
- The connector is the WP Site Doctor scanner at `https://plugins.vecto.digital/site-doctor/mcp`. It has two read-only tools, `quick_scan` and `deep_scan`.
- For a Quick check, the only thing sent to the scanner is the website address you ask to check. For a Deep check, you also send the access code, and the scanner uses it to read the report from your site.
- The scanner then reads public pages and files of that website, like a visitor's browser would. It never logs in, never sends forms and never changes anything. It sends one harmless request to the site's xmlrpc.php to see if it answers.
- Quick results are kept for up to 1 hour, then deleted. Deep results are never kept by the scanner. The scanner never stores your IP address.
- The Connector keeps the last Run check report in your own WordPress admin.

Terms: https://github.com/CrzGazan/wp-claude-plugins/blob/main/TERMS.md

Full privacy policy: https://github.com/CrzGazan/wp-claude-plugins/blob/main/PRIVACY.md

Source code and docs: https://github.com/CrzGazan/wp-claude-plugins

## Need help fixing this?

Ashot S. - WP Development Team Lead, VECTO Digital
LinkedIn: https://www.linkedin.com/in/ashot-sanamyan
Email: ashot@vecto.digital

License: GPL-2.0-or-later
