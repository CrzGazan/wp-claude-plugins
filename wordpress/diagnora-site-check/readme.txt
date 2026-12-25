=== Diagnora Site Check ===
Contributors: Ashot2oo1
Tags: health, security, speed, seo, site health
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free, read-only health check for your WordPress site. Get a plain-English report, or let Claude run a deep check with a short-lived code.

== Description ==

Diagnora Site Check looks at your site and tells you, in plain English, what is healthy and what needs care.

* It only reads. It never changes your settings or files. In the database it writes only its own 3 options: code hashes, the last report and the times of failed code tries.
* It shows a short report on its own screen in wp-admin.
* It can make a short-lived access code. It works with Claude: you give the code to Claude (with the WP Site Doctor Claude plugin) so it can run a deeper check. This plugin is not made by or affiliated with Anthropic.
* Codes expire fast. A code for the Deep check lasts 1 hour. A code for the screen check lasts 2 minutes and works once.
* The report never contains user names, emails, passwords, keys, file contents, database content or plugin settings.

Known-vulnerability data comes from Wordfence Intelligence. Thank you to Wordfence for the free feed.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate the plugin.
3. Open "Diagnora" in the wp-admin menu.

== Frequently Asked Questions ==

= Does it change my site? =

No. It is read-only. The only things it stores are its own records: a hash of each short-lived code, the last report summary and the times of failed code tries.

= Is it free? =

Yes.

= What happens if I delete the plugin? =

It removes its own stored options.

= Why is the report route open to everyone? =

The route `site-doctor/v1/report` uses `__return_true` as its permission check because the scanner is not a WordPress user and cannot log in. The real check is the access code in the `X-Site-Doctor-Code` header: without a valid, unexpired code the route returns only an error. Codes are random, stored only as a hash, and run out after 1 hour (2 minutes for Run check).

= Does it work if WordPress is in a folder? =

Yes. Run check sends your full WordPress address, folder included. When you ask Claude, give the address with the folder, like example.com/blog.

== External services ==

This plugin talks to one outside service: the WP Site Doctor scanner at plugins.vecto.digital, run by VECTO Digital.

* What is sent: your site address and a one-time access code.
* When: only when you click "Run check", or when Claude calls the scanner with a code you made.
* Also: when the scanner calls back with a valid code, this plugin returns a read-only health summary. The full list is in the privacy policy.
* Why: the scanner reads your public pages and this plugin's inside summary, then builds the report.

The plugin makes no other outside calls.

Privacy policy: https://github.com/CrzGazan/wp-claude-plugins/blob/main/PRIVACY.md
Terms of use: https://github.com/CrzGazan/wp-claude-plugins/blob/main/TERMS.md

== Privacy ==

The plugin collects nothing on its own. Data leaves your site only when you click "Run check" or when Claude uses a code you made. Codes are stored only as a hash and are never logged. See the External services section for details.

== Screenshots ==

1. The report: a score out of 100, five areas and what to fix first.
2. Claude access: make a short-lived access code for a deep check.
3. Help: how each check works and what is shared.

== Changelog ==

= 0.1.5 =
* Security: page cache plugins such as LiteSpeed Cache no longer store the inside report. If you use LiteSpeed Cache, please clear its cache once after this update.

= 0.1.4 =
* 0.1.4: New name Diagnora Site Check.

= 0.1.3 =
* 0.1.3: Tested with WordPress 7.2.

= 0.1.2 =
* 0.1.2: Clear message when the site is password protected.

= 0.1.1 =
* 0.1.1: Fix the Run check and Create access code buttons.

= 0.1.0 =
* First release.
* Run check: a plain-English health report on its own screen in wp-admin.
* Claude access: short-lived codes for a deep check with the WP Site Doctor skill in Claude.
* Read-only health summary for the scanner, protected by a code.
