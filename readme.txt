=== Scanfully ===
Contributors: barrykooij,defries,scanfully
Donate link: https://scanfully.com
Tags: monitoring, site health, broken links, user activity, activity log
Requires at least: 6.0
Tested up to: 7.1.3
Stable tag: 1.12.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Requires PHP: 7.4

Catch WordPress downtime, slowdowns, broken content, and email problems. Track site changes and get alerts in one dashboard.

== Description ==

= Know which WordPress sites need attention =

A client finds a broken image. A password reset never arrives. A site gets slower after a round of updates.

These problems can develop while your homepage still loads normally. Finding them means checking more than whether a site is online.

Scanfully brings uptime, performance, content health, email checks, and WordPress activity together. You can see which sites need attention and investigate what happened around the same time.

Use it to look after your own WordPress sites or manage client sites from one dashboard.

This plugin connects WordPress to the [Scanfully monitoring service](https://scanfully.com/). A Scanfully account is required. Start with a [14-day free trial](https://scanfully.com/pricing/); continued monitoring requires a paid subscription.

= Find problems across your sites =

* **Uptime monitoring:** Check your site and selected pages for failures, then review outages, recoveries, and response details. CDN-aware checks help you investigate availability when caching sits between visitors and your server.
* **Performance monitoring:** Track response times and see where a request slows down. Review DNS lookup, connection, TLS, server response, and HTML download times to choose where to investigate.
* **Content health:** Find broken internal and external links, missing images, and other media that fail to load. See the pages using each resource, share findings, and recheck after a repair. Mark known false positives so they stop appearing in your reports. Crawls check public HTML; they do not log in or execute JavaScript.
* **SSL and DNS monitoring:** Spot certificate expiry and configuration problems, and review DNS changes across resolvers. Check what changed when a domain, certificate, or mail setup starts behaving differently.
* **Plugin vulnerabilities and updates:** See known vulnerabilities affecting installed plugins, including inactive plugins. Review severity, available fixes, and reported updates to decide which sites need follow-up.
* **WordPress Site Health:** Review WordPress, PHP, server, and database information without opening each site's admin. Get alerts about missing security updates and software versions that no longer receive security fixes. Inspect must-use plugins and drop-ins, and mark expected ones to focus on unexpected changes. Mute accepted health issues until they change or are resolved.
* **Email monitoring:** Check whether a test message sent through WordPress reaches Scanfully's inbox. Review authentication and blocklist findings when delivery fails. This tests your site's sending setup; it does not verify delivery to every customer's inbox.

= Understand what changed inside WordPress =

When something breaks, the next step is often finding out what changed.

Scanfully's WordPress Activity Log records updates, plugin activation and deactivation, content edits, media changes, and changes to WordPress users. It also covers settings, menus, widgets, the Customizer, and Site Editor changes. Edits through WordPress's plugin and theme file editors include the changed code. Inspect change details, including content comparisons and failed-update errors, to see what actually happened.

For users with elevated permissions, it records successful logins, password and email changes, and application-password events. Failed logins are summarized hourly.

Search and filter the activity log to narrow your investigation by user, event, or date. Jump to a date or export results to CSV when you need to review or share the history. Activity history is kept for 18 months. Compare those events with downtime and performance results to build a timeline of the problem.

An update near a slowdown gives you a starting point for investigation. The timing alone does not establish the cause.

= Keep client sites organized =

The Scanfully dashboard brings current status, findings, and history into each site's monitoring views.

Group sites by client or label, filter your portfolio, and save views for the sites you regularly check. Filter by WordPress or PHP version to find sites sharing an outdated stack. Switch between sites while keeping the monitoring view you're working in.

= Get useful alerts without watching the dashboard =

Send notifications through email, Slack, Discord, or Pushover. Set rules across your sites, clients, or labels so new sites fit your notification setup.

Group related alerts, use quiet hours, snooze notifications during planned work, or review a daily digest. The notification log shows delivery history when you need to check an alert.

= Bring monitoring into your own workflow =

Use the [Scanfully API](https://docs.scanfully.com/account/api/) to work with supported monitoring data and account operations.

Connect supported AI apps through [MCP](https://docs.scanfully.com/account/mcp/) with access you approve and can revoke. Connections default to read-only access; optional write permissions cover the actions documented by Scanfully.

Protect your Scanfully account with authenticator-based two-factor sign-in, including when you use a social sign-in provider.

= WooCommerce checkout monitoring =

A working homepage does not tell you whether a shopper can reach checkout.

With the WooCommerce add-on on a site, Scanfully can test a configured purchase flow through the product, cart, and checkout steps. Tests stop at the payment step without completing a payment. Review the failed step and available screenshots when a test fails.

See the [WooCommerce monitoring documentation](https://docs.scanfully.com/woocommerce/) for requirements and pricing.

= How the plugin and service work together =

The plugin collects WordPress activity and health information, then sends it to Scanfully through background jobs. It also runs the WordPress side of email tests and supported checkout tests.

Scanfully stores received monitoring data and runs the dashboard outside WordPress. The plugin handles local collection and background syncing; external checks request pages from your site.

Visit the [documentation](https://docs.scanfully.com/) for setup and troubleshooting, or [contact support](https://scanfully.com/contact/) for help.

== Installation ==

= Install from WordPress =

1. Open Plugins > Add New Plugin in your WordPress admin.
2. Search for "Scanfully", then click "Install Now" and "Activate".
3. Open Settings > Scanfully and click "Connect your Scanfully account".
4. Sign in to Scanfully, or create an account, and authorize the connection.
5. Return to Scanfully to review your site and configure your monitoring and notifications.

= Install manually =

1. Upload the `scanfully` folder to `/wp-content/plugins/`.
2. Activate Scanfully from the Plugins screen.
3. Follow steps 3 to 5 above to connect your site.

= Multisite networks =

On a WordPress multisite network there are two ways to connect.

* **The whole network:** network-activate the plugin, then a network administrator connects it from Network Admin > Settings > Scanfully. This connection monitors the main site and is the only one on a network that runs Scanfully Manage (updates, installs and deletes for the whole network) and WP admin access (signing a network administrator in to Network Admin). It replaces a connection the main site already had. Activating, deactivating and switching themes per site are not offered on a network yet.
* **One site:** connect it from its own Settings > Scanfully page, for monitoring only. Before connecting, you confirm that you only want monitoring for that site.

For a walkthrough, see [Connect your website](https://docs.scanfully.com/onboarding/connect-your-website-to-scanfully/).

== Frequently Asked Questions ==

= Do I need a Scanfully account? =

Yes. This plugin connects your site to Scanfully's external monitoring service. A 14-day free trial is available; continued monitoring requires a paid subscription. See [current plans and pricing](https://scanfully.com/pricing/).

= Where do I connect my site? =

Open Settings > Scanfully in WordPress and click "Connect your Scanfully account". In Scanfully, pick the site, choose what Scanfully may do on it, and approve the connection. You will then return to WordPress with your site connected. To change what Scanfully may do later, click "Change what Scanfully may do" and approve again.

= Can I monitor several WordPress sites? =

Yes. Connect each site to your Scanfully account. Use clients, labels, and saved views to organize them in the dashboard.

= Does the plugin affect page speed? =

The plugin collects activity and health data inside WordPress and sends it through background jobs. Scanfully stores and processes the data it receives and runs external monitoring checks. The plugin still uses your site's resources for collection and scheduled tasks.

= Why is some content missing from a scan? =

Content crawls inspect public, server-rendered HTML. Content behind a login, added by JavaScript, or revealed through interaction is outside that coverage. See [what Scanfully does not scan](https://docs.scanfully.com/content/what-scanfully-does-not-scan/).

= Where can I find setup and troubleshooting help? =

Use the [Scanfully documentation](https://docs.scanfully.com/) or email [support@scanfully.com](mailto:support@scanfully.com).

== External services ==

This plugin connects to the Scanfully service at [scanfully.com](https://scanfully.com/) and its API at `api.scanfully.com`. It does not send monitoring data until you connect your site. Starting the connection passes your site URL and return URL to Scanfully's authorization server, where you choose what Scanfully may do on the site; reading site data is always included. The plugin then holds tokens that work for this site only.

When Scanfully asks the plugin to sync, it signs the request, and the plugin checks the signature against Scanfully's public keys, which it fetches from `api.scanfully.com` and keeps for up to an hour. This uses PHP's OpenSSL extension.

When you allow management actions for your site (Scanfully Manage, in closed beta), the plugin adds a REST route, `POST /wp-json/scanfully/v1/manage`. Scanfully calls it, signed the same way, to say the site has work waiting; the call carries no instructions and the plugin accepts at most one every 30 seconds. The plugin then fetches its jobs from `api.scanfully.com` with its own token, on each call and every five minutes while management actions are allowed, so jobs also arrive when your host blocks the call. Each job runs in the background through Action Scheduler; the plugin tells Scanfully when a job starts and sends back its result: whether it succeeded, when it started and finished, an error message when it failed, and what the job reports (for the connection test, the plugin's version). Every job carries two of Scanfully's signatures for your site, that job and its settings, one made when the job was queued and one when it was handed out, and the plugin runs nothing it cannot verify. An update job (a plugin, a theme, WordPress itself or the translations) runs through WordPress's own updater, one at a time; its result also lists the plugins, themes, WordPress version and language packs on the site after the update, and the updater's messages, with web addresses cut to their host and path so no license key in a download link is sent. An install job adds a plugin or theme from wordpress.org, whose package the plugin looks up on wordpress.org by its name and version, or a ZIP file you uploaded to Scanfully, which the plugin downloads once from the short-lived link Scanfully gives with the job and installs only when its checksum matches; it switches nothing on, and the result names the host the package came from, never a download link. A child theme whose parent theme is not installed brings the parent along from wordpress.org, as WordPress's own theme installer does. A rollback job puts an older version of an installed plugin or theme in place of it, in the same folder, from wordpress.org (looked up the same way, by its exact version) or from a ZIP file you uploaded to Scanfully (downloaded and checked as for an install), through WordPress's own updater; when the plugin is switched on or the site uses the theme, the plugin loads your site's home page before and after to check that it still loads, and puts the version before back when it does not. Other jobs switch a plugin on or off, switch the site to another installed theme, or delete a plugin or theme that is not in use, through WordPress's own functions: the plugin checks on the site that what it deletes is switched off and is not the active theme or its parent, leaves a plugin that fails while being switched on switched off, and never switches off or deletes the Scanfully plugin itself. On a multisite network only the network connection (Network Admin > Settings > Scanfully) runs jobs: updates, installs and deletes, where a delete first checks that no site of the network uses the plugin or theme; a site connected on its own is for monitoring only and runs none, because there they would change every site of the network.

What Scanfully may do on your site can also be changed in your Scanfully dashboard. The plugin adds a REST route, `POST /wp-json/scanfully/v1/scopes`, that Scanfully calls, signed the same way, after such a change; the call carries nothing to act on and the plugin accepts at most one every 30 seconds. The plugin then asks `api.scanfully.com`, with its own token, what its connection allows (`GET /v1/sites/{site}/plugin-connection`), and does the same once an hour. The answer is the list of permissions; the settings page shows them. For the network connection of a multisite network it also lists the subsites the network's owner monitors in Scanfully, by blog ID and Scanfully site.

When you allow WP admin access for your site (Scanfully Manage, in closed beta), a Scanfully user can open wp-admin from Scanfully without a password. Scanfully sends their browser to your site with a sign-in link, `https://your-site/?scanfully-login=...`, signed for your site, one of its administrators and one use within a minute. The plugin checks the signature against Scanfully's public keys, as it does for every signed request, then that the link was made for your site's address as WordPress has it now (so a link Scanfully sent to any other address does not work on your site), that WP admin access is still allowed, that the link was not used before and that the user it names is an administrator. It then signs the browser in as that user, without "remember me", and sends it on to wp-admin; any other link gets a page that says the link is not valid. The plugin answers sign-in links only over HTTPS and at most ten signed links a minute, keeps the links it has seen until they expire, keeps the reasons of the last 20 refused links, and records each sign-in as an activity event with the name of the Scanfully user. On a multisite network only the network connection signs anyone in, as a network administrator into Network Admin; a site connected on its own signs no one in. Scanfully never receives or stores a password, application password or login cookie of your site.

While the site is connected, the plugin checks whether the files of each installed plugin from wordpress.org differ from wordpress.org's copy of the installed version, so Scanfully can tell you before an update replaces files someone changed on the site. For this it downloads that version's list of file checksums from wordpress.org (`https://downloads.wordpress.org/plugin-checksums/{plugin}/{version}.json`): the request carries the plugin's folder name and version, and like any request your server's IP address; it carries no site address and no file content. The checks run in the background, in hourly runs of a few seconds; a plugin's list is downloaded only when its version or its files changed since its last check, and kept for a week. A plugin that is a single file, or whose Update URI header names another update server, is not looked up. The site data sent to Scanfully then includes, per plugin, how many of its files differ from wordpress.org's list, are missing or were added, and the paths of up to ten changed files. Read wordpress.org's [privacy policy](https://wordpress.org/about/privacy/).

Once connected, the plugin sends the following data to provide monitoring, diagnostics, and WordPress activity context:

* **Site and health information:** WordPress, PHP, server, and database details, including the database username; site settings; user counts; plugin inventory; must-use plugin and drop-in details, including file hashes; what the site allows for updates (whether WordPress may change files and update itself, how it writes files, multisite, and whether the must-use plugins folder is writable); the site's administrators (user ID, login and display name, at most 50; on a multisite network the network administrators for the network connection and none for a site connected on its own), to choose who WP admin access signs in as; and directory sizes. On a multisite network the network connection also reports the network's sites (blog ID, address, name and status, at most 10,000) so you can choose which of them Scanfully monitors, and syncs again a minute after a site is added, changed or deleted. Health data syncs on connection, every three hours, and after plugin changes. Directory sizes sync daily.
* **Monitored subsites of a network:** For each subsite of a multisite network that the network's owner chooses to monitor in Scanfully, the network connection sends that subsite's activity and PHP errors as described here, its WooCommerce checkout configuration, and, every three hours and a minute after a change, its address, name, search engine visibility, language, timezone, permalink structure, active plugins, theme and whether WooCommerce is active there. This data goes to the subsite's own site in the network owner's Scanfully account. A subsite that is also connected on its own keeps sending to that connection too, unless that connection is to the same Scanfully site: a site attached to its network in Scanfully has its own connection ended, and the network connection reports for it. Nothing is sent for a subsite that is not monitored.
* **WordPress activity:** Event details, the acting user's ID and display name, and relevant old and new setting values. Content and file edits can include changed text or code and nearby context. This includes content from draft, private, and password-protected posts.
* **WordPress user events:** User IDs, display names, and roles. Events for users with elevated permissions also include their email address. Successful logins and first application-password use for those users include IP addresses, forwarded proxy information, and browser details. Sign-ins with WP admin access name the Scanfully user, how they asked (the dashboard, an API token or an AI assistant), and the WordPress user's ID and login.
* **Failed-login summaries:** Hourly counts and details of targeted users with elevated permissions. These summaries omit IP addresses and attempted usernames.
* **PHP errors:** PHP fatal errors and warnings, with how often each happened and when. Each error includes its message, the file, line and function it came from, and a short stack trace, without function arguments. File paths are relative to the WordPress folder. Email addresses, passwords, keys, tokens, and query strings are removed from messages. Each error also includes the plugin or theme that caused it and its version, the request type, the URL path without its query string, the PHP and WordPress versions, and whether an update was running. New errors are sent within a minute, counts hourly, and a new fatal error right away.
* **WooCommerce configuration:** On connected WooCommerce sites, shop details sync even when checkout tests are off. These include the store address, WooCommerce version, product and cart/checkout URLs, shipping details, and login requirements. When checkout tests are enabled, Scanfully creates test orders. The plugin cancels test orders and deletes cancelled test orders through scheduled cleanup after seven days by default.
* **Connection changes:** When the plugin is deactivated, disconnected, or deleted, that it happened and the display name of the person who did it.
* **Sync diagnostics:** When Scanfully asks the plugin to sync, the plugin's version, when its last request to Scanfully succeeded, and the time, status, and error message of its last failed request.

PHP error monitoring is part of Scanfully's monitoring and runs while the site is connected. To catch errors raised while other plugins load, the plugin adds its must-use plugin, the file `scanfully-mu.php`, to `wp-content/mu-plugins` when that folder is writable. It removes the file when the plugin is deactivated, disconnected or deleted. On a multisite network the file serves every site, so it is only removed when the plugin is network-deactivated or deleted. While Scanfully Manage updates the Scanfully plugin itself, the plugin also adds `0-scanfully-update-guard.php` to that folder for the length of the update, which puts the plugin back if the update stops halfway, and removes it afterwards.

Before Scanfully Manage updates a plugin or theme, the plugin keeps the version it replaces as an encrypted backup on your site, so a rollback can put that exact copy, with any changes made to its files, back. It packs the folder into a ZIP and encrypts it at once with a random key that stays in your site's database, never in a file, in `wp-content/scanfully-backups`; no old code is left there as files a browser could open or run. One backup per plugin or theme is kept for 14 days, at most 500 MB in all; the Scanfully plugin itself is never backed up. The site data lists each backup's plugin or theme, version, size and dates; its content and key never leave your site. Deactivating, disconnecting or deleting the plugin removes the backups and their key.

Email checks are enabled by default after connection. The plugin sends test messages through your site's mail setup to a Scanfully address. Messages include site and version details and verification identifiers. The sender defaults to your WordPress administration email. The plugin also reports the detected mail plugin or WordPress version and local send errors to the API. You can turn these checks off under Settings > Scanfully.

Read Scanfully's [terms and conditions](https://docs.scanfully.com/general/terms-and-conditions/), [privacy policy](https://docs.scanfully.com/general/privacy-policy/), and [GDPR information](https://docs.scanfully.com/general/is-scanfully-gdpr-compliant/) for service and data-handling details.


== Screenshots ==
1. The Scanfully settings screen.

== Changelog ==

= 1.12.0: November 14, 2026 =
* Added: PHP error monitoring: fatal errors and warnings are caught, grouped and counted, credited to the plugin, theme or WordPress core that raised them, and sent to Scanfully, which lists them per site and can alert you when a new fatal error appears
* Added: a small must-use plugin, added to wp-content/mu-plugins when that folder is writable, catches errors raised while other plugins load; it is removed when the plugin is deactivated, disconnected or deleted
* Security: email addresses, passwords, keys, tokens and query strings are removed from PHP error messages before they are sent
* Changed: the readme lists the PHP error data the plugin sends under External services

= 1.11.0: November 12, 2026 =
* Added: connecting a site goes through Scanfully's authorization server, where you pick the site and choose what Scanfully may do on it
* Added: "Change what Scanfully may do" on the settings page changes those permissions later, and cancelling keeps the current connection
* Changed: an existing connection moves to the new connection by itself, without reconnecting
* Security: when Scanfully asks the site to sync, it signs the request, and the plugin checks the signature against Scanfully's public keys
* Changed: the readme describes WooCommerce checkout monitoring as an add-on instead of a beta

= 1.10.0: November 2, 2026 =
* Added: the plugin tells Scanfully when it is deactivated, disconnected or deleted, and by whom, so Scanfully can say why a site stopped reporting
* Added: when Scanfully asks the plugin to sync, the plugin answers with its version and how its last requests to Scanfully went
* Changed: a new readme that better explains what Scanfully offers, with a more detailed list of the data the plugin sends
* Fixed: wp-admin no longer asks to reconnect right after activating the plugin, and the first email ping goes about a minute after it
* Fixed: a request Scanfully answers with 400 or 429 no longer counts as the plugin failing to reach Scanfully

= 1.9.1: October 27, 2026 =
* Fixed: the WooCommerce checkout test reported a false failure on shops with Mollie
* Fixed: test orders of the WooCommerce checkout test no longer email the shop a cancelled order notice, which WooCommerce 11 started sending, and no other WooCommerce email is sent about a test order
* Fixed: FooEvents tickets, Greyd Forms entries, WP RSS Aggregator feed items and WP User Activity log entries no longer show in the activity log as saved posts

= 1.9.0: October 19, 2026 =
* Added: the activity log reports what changed in a saved post, posts deleted permanently, categories, tags and other terms, and bulk actions as one row listing every post or term
* Added: media library changes, every setting of the core settings screens, navigation menus and widgets, Customizer theme settings, and Site Editor styles, templates, template parts and fonts in the activity log
* Added: plugin and theme file editor edits, plugin and theme installs, deletions and theme switches, and failed plugin, theme and WordPress updates in the activity log
* Added: logins, password and email address changes, application passwords and super admin changes of accounts with elevated rights in the activity log
* Added: failed logins are counted per hour and sent once an hour
* Added: the site data includes the must-use plugins, their folders and the drop-ins, checked for changes every hour
* Changed: saves that change nothing are no longer reported, and permalink structure changes replace rewrite rule flushes
* Fixed: SEOPress 404 records showing as saved posts in the activity log
* Fixed: WooCommerce checkout test subscriptions could not be cancelled, and checkout test requests could run the shop's cron jobs on sites with ALTERNATE_WP_CRON

= 1.8.1: October 16, 2026 =
* Added: WooCommerce checkout monitoring can buy subscription and variable subscription products; subscriptions created by a test order are cancelled right away without sending emails and removed with the test order
* Removed: development-only files from the plugin package
* Fixed: subscriptions created by WooCommerce checkout tests showing in the Subscriptions admin list and its status counts

= 1.8.0: October 13, 2026 =
* Added: site data includes each plugin's latest version from WordPress's own update check, so Scanfully can show which plugins have an update
* Changed: help center and notification channels links now point to docs.scanfully.com
* Fixed: a sync requested from the dashboard now runs right away instead of waiting for the next visit to the site or for the pending regular syncs
* Fixed: jobs scheduled within ten minutes of an uninstall being stored under the deleted Action Scheduler group
* Security: the connect flow uses PKCE, so an authorization code that ends up anywhere else cannot be exchanged for tokens

= 1.7.0: September 21, 2026 =
* Added: WooCommerce checkout monitoring support.
* Added: PHPCS, PHPStan, PHPUnit and wp-env tooling with composer scripts and QA workflow
* Added: uninstall cleanup that removes all plugin options, scheduled jobs and the WooCheckout probe user
* Fixed: connect success handler continuing to render the page after redirecting
* Fixed: token refresh locking sites out when refreshes overlap or the API returns an error response
* Fixed: deactivation leaving queued event jobs behind and queueing new jobs for Scanfully itself
* Fixed: email deliverability check interval from the API is kept between 15 minutes and 7 days
* Fixed: manual email deliverability check postponing the scheduled checks
* Fixed: update events reported for failed installs, for Scanfully itself in other folders, and with the wrong version for themes outside the default theme folder
* Fixed: email deliverability checks treating API problems as mail failures and missing real first failures
* Fixed: directory sizes reported as 0 or stale; they are now measured fresh and skipped when they can't be measured
* Fixed: Scanfully settings page saves waiting on slow Scanfully API calls
* Fixed: Scanfully settings page breaking on an unreadable stored date
* Fixed: token refresh resetting the connection date and last-used date
* Fixed: Scanfully admin notices showing to users who can't manage the connection
* Fixed: recurring job checks running on every front-end request and possible duplicate recurring jobs
* Fixed: dates shown in UTC on sites that use a manual UTC offset
* Fixed: site ID not encoded in API URLs, and the dashboard button ignoring the dashboard URL filter
* Fixed: connect notices showing HTML entities for translated text with special characters
* Fixed: site health data raising a warning when collected under WP-CLI or a system cron
* Fixed: slow user count on large sites, and database size including other installs' tables
* Fixed: single-file plugins reported with the slug "." in site health data
* Fixed: site health reporting the raised PHP memory limit instead of the normal one
* Fixed: publish events dropped right after a draft save, and Quick Edit and page builder saves missing from the timeline
* Fixed: rewrite rule flushes creating repeated timeline events
* Fixed: oversized timeline events being dropped, and update events crashing on invalid input
* Fixed: timeline events silently lost when the API rejects them; temporary failures are now retried
* Fixed: email deliverability checks with a guessable nonce, slow transport detection and long timeouts; added a setting to turn the checks off
* Security: post passwords are no longer sent in timeline events
* Security: connect flow accepting an empty state, which let a forged link connect the site to another Scanfully account
* Security: API requests now verify TLS certificates
* Security: stricter site ID validation in the connect flow
* Security: edit shortcut no longer redirects visitors who can't edit, and its responses are never cached
* Security: email deliverability checks are only sent to Scanfully ping addresses
* Security: API tokens are no longer loaded on every request
* Security: site API tokens are revoked on disconnect, reconnect and uninstall

= 1.6.0: August 20, 2026 =
* Added: report OS distribution (os_id, os_id_like, os_version) in health data
* Added: on-demand REST endpoint to trigger site health and directory sync
* Fixed: validate token response before constructing Options to prevent fatal TypeError
* Fixed: email deliverability cadence stuck on 30-minute interval due to false-positive wp_mail() failures
* Fixed: prevent duplicate email deliverability ping actions by using a self-scheduling single action
* Fixed: clear refresh-failure state on successful API requests to prevent false broken-connection notice

= 1.5.1: April 28, 2026 =
* Added: configurable From address override for email deliverability pings

= 1.5.0: April 27, 2026 =
* Added: email deliverability monitoring via Action Scheduler and plugin admin UI
* Fixed: prevent Action Scheduler args overflow on PostSaved events by summarizing post data

= 1.4.0: April 20, 2026 =
* Added: Debounced health data sync after plugin install, removal, update, and activation changes.
* Added: Admin notice when Scanfully connection is stale for over 2 days with one-click reconnect button.
* Added: Refresh failure tracking with error reason in stale connection notice
* Added: Background job processing via Action Scheduler for events and health sync, replacing blocking inline API calls and WP-Cron.
* Added: wordpress-stubs dev dependency.
* Changed: Update last_used only on confirmed successful API responses.
* Changed: FAQ connect instructions to reflect OAuth flow.
* Changed: Site data sync frequency from twice daily to every 3 hours.
* Fixed: Send site health data instead of legacy twice_daily hook on connect.

= 1.3.1: February 6, 2026 =
* Fix: Use home_url() instead of get_site_url() for site URL detection.
* Fix: Improved SSL detection for sites behind reverse proxies and load balancers.
* Fix: Meta changes and updates.

= 1.3.0: November 28, 2025 =
* Feature: Added Scanfully edit feature, allowing you to directly open a post/page edit page from the Scanfully dashboard.
* Tweak: Meta updates.
* Fix: PHP documentation fixes.
* Fix: Overal PHP code clean up.
* Fix: Clean twice_daily cron on plugin deactivation.

= 1.2.7 : May 12, 2025 =
* Tweak: Meta updates.

= 1.2.6 : Jul 17, 2024 =
* Tweak: Specify __DIR__ on autoload require
* Tweak: Generate health data in separate function for reusability.
* Tweak: Added 'scanfully_health_data' filter for health data.

= 1.2.5 : Jun 18, 2024 =
* Tweak: Directly run site health cron jobs after connecting.

= 1.2.4 : Jun 15, 2024 =
* Tweak: Updated logos.
* Tweak: Set correct event names for pluginactivate and plugindeactivate events.

= 1.2.3 : May 14, 2024 =
* Tweak: Removed error_log call.

= 1.2.2 : May 14, 2024 =
* Tweak: Display correct version on the bottom of the connect screen.
* Tweak: Added scanfully_connect_page_content_end action to connect screen.

= 1.2.1 : May 13, 2024 =
* Tweak: Fixed an issue with logging plugin updates for our own plugin.

= 1.2.0 : May 12, 2024 =
* Feature: Added new site data properties.
* Feature: Added support for new directories Health data.
* Tweak: Escape redirect_uri and site in GET parameters to connect screen.
* Tweak: Only try to refresh tokens when connected.
* Tweak: Only send health data when connected.

= 1.1.2 : April 16, 2024 =
* Tweak: Fixed CoreUpdate event naming.

= 1.1.1 : March 18, 2024 =
* Tweak: Fixed small API connectivity issue

= 1.1.0 : March 18, 2024 =
* Feature: Added new site event hooks
* Feature: Added site health communication
* Feature: Added support for Scanfully Connect
* Tweak: Various design tweaks and improvements
* Tweak: Various bug fixes and minor improvements

= 1.0.0 : November 1, 2023 =
* Initial version

== Upgrade Notice ==
None yet.