=== LegitX Reviews ===
Contributors: Strategic1dentity
Tags: woocommerce, product reviews, customer reviews, review reminder, photo reviews
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: woocommerce
Stable tag: 3.6.24
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automate WooCommerce review requests, collect photo reviews, customize emails, and display feedback in grids, galleries and carousels.

== Description ==

Your reviews. Your brand. Your control.

LegitX Reviews manages WooCommerce product reviews within WordPress.

* Schedule post-purchase review requests and reminders; monitor and recover eligible orders.
* Brand emails; use WordPress mail or dedicated LegitX SMTP.
* Collect and moderate order-linked ratings, feedback and photos.
* Customize lists, grids, carousels and galleries using shortcodes, blocks or Elementor widgets.
* Track review activity and request conversion; import and export reviews and photo URLs via CSV.

WooCommerce is required. Elementor is optional.

== Installation ==

1. Deactivate any older development copy; retain existing data.
2. Install and activate WooCommerce and LegitX Reviews.
3. Open LegitX to configure requests and displays.
4. In System > Email Delivery, choose WordPress mail or LegitX SMTP and send a test before enabling automation.

== Frequently Asked Questions ==

= Does LegitX require WooCommerce or Elementor? =

WooCommerce must be active. Elementor is optional and needed only for Elementor widgets.

= How are review requests delivered? =

Use WordPress mail or a dedicated LegitX SMTP account. Native SMTP affects only LegitX mail and never falls back to another transport. Authenticated SMTP requires protected credentials; if the enabled configuration becomes unavailable, request and reminder processing pauses without consuming due records.

= Why is a completed order missing from the request queue? =

Requests are queued when orders reach Completed if automation is enabled and at least one product is eligible. The saved delay sets the due time. Earlier completed orders are not automatically backfilled. In Requests, use Recover a missing completed order with the WooCommerce order ID to check eligibility and queue missing products without changing order status, sending immediately or duplicating items.

= How do I move review photos using CSV? =

Export from System > Data Tools. Optional photo_urls holds up to five direct URLs separated by |; CSV contains URLs, not files. Exported review_id identifies the source review, not an update target. Local images are linked without network requests. Opt into copying trusted public URLs to the Media Library. JPEG, PNG, WebP and GIF are supported, up to 5 MB (or site upload limit) and 25 megapixels per image. External copying is limited to 20 URLs per CSV and a bounded download window; split larger imports. Failed photos are reported without discarding review records. Matching reviews are skipped by default, and existing reviews/photos are not overwritten. Portable identifiers detect duplicates across imports; older CSVs use matching review details.

= Why do some exported CSV values begin with an apostrophe? =

Formula-like spreadsheet values are prefixed for safety. The apostrophe is part of the exported value; remove it deliberately if importing original text elsewhere.

= Can an anonymous review be marked as verified? =

Anonymous submissions are pending and unverified. Verified requests use signed customer links; a signed-in customer may be verified after account and purchase checks.

== Screenshots ==

1. Customer Photo Gallery — Display customer-submitted product photos.
2. Overview Dashboard — Monitor ratings, review activity and requests.
3. Review Grid — Display reviews with photos, ratings and filters.
4. Display Customization — Configure review layouts and styling.
5. Review Carousel — Present customer feedback in a carousel.
6. Elementor Integration — Configure LegitX widgets in Elementor.
7. Review Management — Filter and moderate review submissions.
8. Verified Review Submission — Collect order-linked feedback and photos.
9. Review Automation — Schedule requests and reminders.
10. Email Customization — Brand review emails and preview changes.
11. Insights and Analytics — Track review activity and request conversion.
12. Review List — Present searchable customer reviews.
13. Import and Export — Transfer reviews and photo URLs using CSV.

== Privacy and data retention ==

LegitX processes review author names, emails, product and order references, review text, ratings, optional photos, moderation state, request status, and delivery events. Approved reviews are displayed publicly. Review photos are stored in the WordPress media library and may have accessible media URLs even before review approval.

CSV external photo copying is optional and disabled unless the administrator selects it during import. WordPress makes bounded HTTP(S) requests to the explicitly supplied image URLs using its safe HTTP API. Each image host receives the requested URL and ordinary server request metadata; Any query parameters already present in a supplied URL are included in the request; LegitX does not add the other review fields, credentials or cookies. Administrators should use trusted public direct image URLs with permission to copy, and consult the source host’s terms and privacy policy. Downloaded images are stored in the destination Media Library. CSV exports contain review and photo URLs and should be stored securely.

LegitX email uses the administrator-selected transport. WordPress mail delegates to the site's normal mail provider. Native SMTP uses WordPress's bundled PHPMailer with a separate instance, sending only LegitX-generated emails to the configured SMTP server. Other WordPress and WooCommerce emails are not affected. Other mail plugins and their send filters do not intercept native SMTP; choose WordPress mail if their routing or logging is required. An email-shaped SMTP username becomes the From address; sender name and reply-to follow the email configuration. The chosen email provider receives the applicable message and recipient data; review its terms and privacy policy. No fixed delivery service is required.

SMTP password protection: in System > Email Delivery, choose Initialize Password Protection where offered. On supported hosts LegitX creates a dedicated 32-byte random key in an owner-only (0700), randomly named site-specific directory under WordPress uploads, with an owner-only (0600) guarded key file and direct-access protection rules. A bounded same-origin HTTP request to a harmless probe must return 403 or 404 before any key material is written. Hosts that prevent verification or use a different uploads origin must use host-managed credentials. Automatic setup never modifies wp-config.php, writes the key to the database, or overwrites an existing key. Only the randomly generated directory name is stored in a site option. Existing keys are copied on an authorized administrator visit after verifying any stored ciphertext; the original remains as rollback material. Back up the protected uploads directory and its location option separately from the database and ensure your host denies direct web access to the directory; deactivation and uninstall preserve store data and its recovery key. On unsupported hosts, configure a server-managed `LEGITX_SMTP_PASSWORD` constant (no database password), or a dedicated `LEGITX_SMTP_ENCRYPTION_KEY` constant containing 64 hexadecimal characters (32 random bytes) with PHP Sodium enabled. The key must be kept outside the database and source control. New passwords cannot be saved unprotected. Older plaintext credentials keep working during the upgrade; an administrator visit migrates them after valid server configuration is supplied. Confirm the protection status in System > Email Delivery and send a test message. If the external password differs from the old database value, test delivery and save settings to remove the previous credential. If a key is lost or changed, restore it or enter a replacement password with valid protection; authenticated SMTP fails rather than silently using another transport. Store historical backups securely; migration does not change prior backup copies.

WordPress personal-data exports include plugin-managed request, item, event-summary and review records. Confirmed WordPress personal-data erasure removes direct customer identifiers from plugin-held requests and legacy review copies, cancels outstanding requests, and redacts linked diagnostics and identifying review metadata. Review content, media files, event summaries and WooCommerce transaction records remain for merchant review. In System, administrators may opt into redaction of diagnostic payloads and IP/user-agent hashes after 30, 90, 180 or 365 days. This runs in bounded daily WP-Cron batches and is disabled by default. Deactivating the plugin stops its recurring request, reminder and retention processors. Deactivation and uninstall preserve store data. New signed links do not encode the customer's email or order ID; existing previously issued links remain compatible.

== Source and third-party notices ==

The editable source and reproducible build instructions for the bundled admin stylesheet are in `source/stylesheet/README.md`. Third-party notices are in `source/stylesheet/THIRD-PARTY-NOTICES.md` and `assets-bundle`. The editable public widget and administration scripts are shipped directly as `assets-bundle/widget.js` and `assets/evo-admin.js`; no JavaScript compilation is required.

== Changelog ==

= 3.6.24 =
* Harden public review access and review eligibility, enqueue public assets, and migrate SMTP key storage into protected WordPress uploads without rotating existing credentials.

Earlier release notes are in changelog.txt.
