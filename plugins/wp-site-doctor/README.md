# WP Site Doctor

A free health check for your WordPress site, in plain English.

Ask Claude something like "Check my site mysite.com". You get a score out of 100, scores for 5 areas (Security, Updates, Speed, SEO, Stability), the top 3 things to fix first, and every finding explained in plain words with a safe next step.

## What it runs and sends

- The plugin has one skill (`site-doctor`) and one remote connector.
- The connector is the WP Site Doctor scanner at `https://plugins.vecto.digital/site-doctor/mcp`. It has one read-only tool, `quick_scan`.
- The only thing sent to the scanner is the website address you ask to check.
- The scanner then reads public pages and files of that website, like a visitor's browser would. It never logs in, never sends forms and never changes anything. It sends one harmless request to the site's xmlrpc.php to see if it answers.
- Results are kept for up to 1 hour, then deleted. The scanner never stores your IP address.

Full privacy policy: https://github.com/CrzGazan/wp-claude-plugins/blob/main/PRIVACY.md

Source code and docs: https://github.com/CrzGazan/wp-claude-plugins

## Need help fixing this?

Ashot S. - WP Development Team Lead, VECTO Digital
LinkedIn: https://www.linkedin.com/in/ashot-sanamyan
Email: ashot@vecto.digital

License: GPL-2.0-or-later
