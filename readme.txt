=== Criz Forms ===
Contributors: crizlabs
Tags: contact form, form builder, lead tracking, utm, spam protection
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.9.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forms that never lose a lead: saved entries, source/medium attribution, layered spam protection, reliable email, conversion tracking, smart redirects.

== Description ==

Criz Forms saves every submission before it sends an email, and tells you where each lead came from.

* Inbox for entries: keyboard shortcuts, search, filters, notes, Excel, CSV and PDF export by date range.
* Attribution: first and last touch, UTMs, ad click IDs, landing page, referrer. Includes an AI Assistants channel.
* PDF of any entry, or of many entries in one file (each on its own pages, with a bookmark), with answers, source data and consent records, in any European language (Polish, Turkish, Greek, Russian…) as well as Hebrew and Vietnamese.
* Conversion tracking (off until you turn it on): GA4 generate_lead, a Tag Manager dataLayer event and Google Ads conversions in the Google tags already on your site, with optional enhanced conversions. Redirects wait for the tags, and spam never counts.
* Spam protection: honeypot, time trap and invisible proof-of-work on every form. Add Cloudflare Turnstile, reCAPTCHA v3 or hCaptcha, with automatic fallback if the provider is down, or an Akismet check if you use Akismet. Blocked entries go to Spam for you to review (kept 30 days by default; you choose), and you get an alert if real leads look like they're landing there.
* Email you can trust: mail log, automatic retries, failure alerts, optional SMTP for Criz Forms emails only, SPF/DMARC/DKIM checks.
* Confirmations: show a message, or redirect to a page or URL. Conditional logic chooses which one, and answers can be passed in the URL.
* Private notifications: the email only says a lead arrived and links to it, with no answers, for firms that can't have client details in email.
* Contact history: each entry shows the person's other entries, across forms.
* Form schedule and limits: open and close a form at set times, or after a number of entries, with your own closed message.
* Privacy: IP anonymization, consent records, retention cleanup, personal data export and erase, field encryption.
* Form health: if a form that normally gets leads goes quiet for much longer than usual (a broken page, a cache, a script conflict), you get an email and a banner in the inbox.
* Switch from Contact Form 7 in a few minutes. Your forms come over with the past entries Flamingo, CFDB7 or Advanced CF7 DB saved, and the Contact Form 7 shortcodes and blocks on your pages are swapped for Criz Forms ones, so no page needs editing.
* Import from WPForms and Gravity Forms, entries included. The other plugin is never changed.
* Phone taps: counts taps on phone, text and WhatsApp links anywhere on your site, by the channel each visitor came from (Google Ads, organic search, social…), and shows the monthly totals in the inbox. With conversion tracking on, taps also go to GA4, Tag Manager and Google Ads. Only totals are stored, nothing about the visitor.
* Address field: one box for the whole address. It asks for anything missing ("Add your ZIP code.") before the form sends, shows the address on two lines with an Open in Maps link, and gives you the street, city, state and ZIP separately in emails and exports. Checks US addresses.
* Accessible forms that inherit your theme.

= Criz Forms Pro =

Criz Forms is complete on its own: nothing in it is locked, and it never asks you to upgrade inside your forms. The optional paid add-on, Criz Forms Pro, adds multi-step forms, unfinished entries, save and finish later, address suggestions as visitors type (with your own Google key), the visitor journey, PDF email attachments, webhooks, email lists (Mailchimp, Brevo), form analytics, a lead pipeline, CRM integrations (Clio Grow, Lead Docket, Lawmatics, HubSpot), a monthly lead report and server-side conversions (GA4, Meta). It's sold at crizlabs.com.

== Installation ==

1. Upload the `criz-forms` folder to `/wp-content/plugins/`, or upload the zip under Plugins → Add New.
2. Activate. A starter "Contact us" form is created.
3. Add it to a page with the Criz Forms block or `[crizforms id="123"]`.
4. Open Criz Forms → Settings → Email delivery and send a test email.

== Frequently Asked Questions ==

= Does it work with page caching? =

Yes. Forms fetch a fresh security token when they come into view, so cached pages still accept real submissions. If a cache or script optimizer ever stops that from working, Criz Forms emails you and marks the affected entries "Maybe a lead" in Spam.

= Do I need a CAPTCHA? =

No. Every form has a honeypot, a time trap and an invisible proof-of-work check. Turnstile, reCAPTCHA v3 or hCaptcha are optional extras.

= Where are entries stored? =

In your own WordPress database. Uploaded files go to a private folder, and fields can be encrypted. Nothing is sent to Criz Labs.

= Can I move my forms from another plugin? =

Yes: from Contact Form 7, WPForms and Gravity Forms. Forms → Import brings over fields, the submit button, the first notification and the confirmation. Gravity Forms entries, and WPForms entries if you use WPForms Pro (WPForms Lite doesn't save entries), can come too, with their original dates.

From Contact Form 7, Criz Forms also brings the past entries Flamingo, CFDB7 or Advanced CF7 DB saved, and swaps the Contact Form 7 shortcodes and blocks on your pages (including Elementor's Shortcode widget and sidebar widgets) for Criz Forms ones, so no page needs editing. Every swap is recorded: switching back puts the old shortcodes back. Theme files and page-builder widgets made for Contact Form 7 are listed for you to change by hand.

If you keep "Fire Contact Form 7's browser events" on, tracking built on them keeps working: a lead fires wpcf7mailsent as before. As in Contact Form 7, an entry saved to Spam fires wpcf7spam instead, never wpcf7mailsent, so spam isn't counted as a conversion.

= Can Criz Forms track phone calls? =

It counts taps on phone, text and WhatsApp links, by the channel each visitor came from, and can send them to GA4 and Google Ads as conversions. A tap opens the visitor's phone app, so it shows intent rather than a finished call, and people who dial your number by hand (most desktop visitors) aren't counted. To count the calls themselves, use a call tracking number: Google Ads' website call conversions (Google forwarding numbers) for ad clicks, or a call tracking service for every channel.

= Is Criz Forms Pro required? =

No. Pro adds features on top; everything described above is in the free plugin.

== Screenshots ==

1. The inbox: every entry saved, with where each lead came from, search and filters.
2. An entry with its answers, the person's other entries, and where the lead came from (channel, campaign, first and last touch, landing page).
3. The form editor: add fields and drag to reorder them, with conditional logic and a settings panel.
4. Form settings, including when the form opens and closes and the most entries it takes.
5. The Forms screen, offering to import forms from Contact Form 7, WPForms or Gravity Forms.
6. Settings, searchable on one page.
7. A form on the front end, picking up the theme's colors and fonts.
8. The PDF of an entry, in any European language.

== External services ==

Criz Forms works without any outside service. It only uses the services below if you turn them on in Settings, except the Google Maps link, which only opens when you click it.

**Cloudflare Turnstile** (optional CAPTCHA). The form loads Turnstile's script from challenges.cloudflare.com, and when a form is submitted your server sends your secret key, the visitor's Turnstile token and their IP address to Cloudflare to check it.
[Terms](https://www.cloudflare.com/website-terms/) · [Privacy policy](https://www.cloudflare.com/privacypolicy/)

**Google reCAPTCHA v3** (optional CAPTCHA). The form loads reCAPTCHA's script from www.google.com, and when a form is submitted your server sends your secret key, the visitor's reCAPTCHA token and their IP address to Google to check it.
[Terms](https://policies.google.com/terms) · [Privacy policy](https://policies.google.com/privacy)

**hCaptcha** (optional CAPTCHA). The form loads hCaptcha's script from js.hcaptcha.com, and when a form is submitted your server sends your secret key, the visitor's hCaptcha token and their IP address to hCaptcha to check it.
[Terms](https://www.hcaptcha.com/terms) · [Privacy policy](https://www.hcaptcha.com/privacy)

If a visitor's browser says the CAPTCHA you chose didn't load, your server checks whether that service is down before letting the entry through on Criz Forms' own checks: it sends your secret key and a made-up token (nothing about the visitor) to the same address as above, at most once a minute.

**Akismet** (optional spam check, off by default). If the Akismet plugin is installed and connected and you turn on "Check with Akismet" in Settings → Spam protection, each submission's name, email address, answers (except fields set to "Encrypt in database"), IP address, browser and referring page are sent to Akismet, a service by Automattic, to check whether it's spam.
[Terms](https://akismet.com/tos/) · [Privacy policy](https://akismet.com/privacy/)

**Google tags** (conversion tracking, off by default). If you turn on conversion tracking in Settings → Conversion tracking, a sent form (and, unless you turn it off, a tap on a phone, text or WhatsApp link) adds an event to the Google Analytics, Tag Manager or Google Ads tags you already have on your site; those tags send it to Google. Criz Forms doesn't load the tags itself, and no names, emails or answers are included unless you also turn on enhanced conversions.
[Terms](https://policies.google.com/terms) · [Privacy policy](https://policies.google.com/privacy)

**Google Maps** (a link only). In the inbox, an answer to an address field has an "Open in Maps" link. Nothing is sent until you click it; then your browser opens Google Maps with that address.
[Terms](https://policies.google.com/terms) · [Privacy policy](https://policies.google.com/privacy)

The email deliverability check reads your domain's public DNS records through your server.

== Source code ==

Criz Forms has no build step. The JavaScript and CSS files in the plugin's assets folder are the original source code, written by hand and shipped as they are: nothing is minified, compiled or bundled, and there are no npm or Composer dependencies. To change Criz Forms, edit those files directly.

PDFs use the free DejaVu Sans font (version 2.37) in assets/fonts/DejaVuSans.ttf, trimmed to Latin, Greek, Cyrillic, Armenian, Georgian and Hebrew characters to keep the plugin small. Its license is in assets/fonts/LICENSE-DejaVu.txt. The full font and its source files are at [dejavu-fonts.github.io](https://dejavu-fonts.github.io/) and [github.com/dejavu-fonts/dejavu-fonts](https://github.com/dejavu-fonts/dejavu-fonts).

== Changelog ==

= 0.9.4 =
* Fixed: the last step of switching from Contact Form 7 no longer says what Flamingo, CFDB7 or Advanced CF7 DB do with their entries when deleted. While some entries aren't imported, it says to keep those plugins, since deleting them may delete the entries they saved.
* Fixed: after Contact Form 7 is deleted (which deletes its forms too), the switch says switching back isn't possible and your pages keep the Criz forms, instead of asking you to install it again. Contact Form 7 running as a must-use or bundled plugin counts as installed.
* Fixed: a very large page or post (over 512 KB, or more than 20,000 tags) is left for you to change by hand, so switching or switching back never runs out of memory on it and always reaches the rest.
* Fixed: Switch back keeps listing a place whose Criz form you edited after the switch, and puts back every swap after Swap again.
* Fixed: entries deleted from Flamingo, CFDB7 or Advanced CF7 DB and replaced by new ones aren't counted as copied. After Contact Form 7 is deleted, entries already imported aren't reported as missing, and you can stop a warning you've checked.
* Fixed: on a site with more than 200 Contact Form 7 forms, a form only counts as deleted when it is.
* Improved: an imported entry's note is kept to a size the database accepts, so it always says where the entry came from.
* Improved: the Plugins screen asks before Criz Forms is deactivated with Bulk actions too. Deleting it with "Delete all data" on keeps the list of places Switch back couldn't change.
* Improved: the switch's lock is released when a request fails, a switch that's interrupted says so and changes nothing else, and the one-time update can't run twice.
* Improved: the page check reads Elementor widgets, block theme templates and shortcodes with HTML inside them the way the switch does, and a legacy [contact-form N] shortcode is matched by its number only, as in Contact Form 7.
* Changed: emails sent to a visitor (to the address they entered) no longer have the "Open in Criz Forms" button or the "Sent by Criz Forms" line.
* Changed: on the entries step, every plugin that saved entries for a form is ticked. Copies of the same submission are still skipped.

= 0.9.3 =
* Fixed: the last step of switching from Contact Form 7 checks every plugin that saved entries, form by form, and only says your entries are copied when all of them are in Criz Forms, including entries added since the import. Otherwise it says what's missing: entries not imported, entries that couldn't be read, and uploads that couldn't be copied.
* New: entries CFDB7 and Advanced CF7 DB kept for Contact Form 7 forms that were deleted since can be brought into a form, like Flamingo's.
* Improved: answers to fields a form no longer has are kept in a note on the imported entry, and entries that can't be read are counted instead of imported empty.
* Fixed: only one switch or switch back runs at a time, even when two start at once, and a long one keeps going. Each page's record for Switch back is saved on its own and checked before the page is changed.
* Fixed: a page with more than 20 Contact Form 7 forms is left for you to change by hand, and the page check stays quick on very long posts.
* Fixed: places Switch back can't put back stay listed, even if it stops part-way or you swap again, until they're fixed or switched back.
* Fixed: a shortcode for a Contact Form 7 form that wasn't imported is no longer swapped for another form with the same title.
* New: on the Plugins screen of a switched site, Criz Forms says what deactivating or deleting it would do and offers to switch back first. With "Delete all data when the plugin is deleted" on, deleting it switches back first.
* Fixed: Switch back isn't offered while Contact Form 7 isn't installed, since its shortcodes would show as plain text.

= 0.9.2 =
* Fixed: the last step of switching from Contact Form 7 no longer says to delete Flamingo, CFDB7 or Advanced CF7 DB when the entry import was skipped or didn't finish; it says to keep them and links to the import.
* Fixed: Contact Form 7 stays on when another active plugin requires it, as WordPress's Plugins screen does too. Your pages still switch, and the wizard explains which plugin keeps it on.

= 0.9.1 =
* Security: switching from Contact Form 7 only swaps shortcodes in a page's text, never inside an HTML tag such as a link title or image alt text, so the switch can't be used to add code to a page. A shortcode inside a tag is listed under "Fix by hand" instead. The preview works the same way.
* Security: Switch back puts each Contact Form 7 shortcode back only where it was swapped, and only while that place is still outside any tag. A place that changed since keeps the Criz form and is listed, and your own [crizforms] shortcodes added later are left alone.
* Fixed: a page with an unusual Contact Form 7 block could be saved empty when switching. A page that can't be read safely is now left as it is and listed to fix by hand.
* Fixed: after updating, a site that switched with 0.6 to 0.8 but went back to Contact Form 7 is no longer swapped; the switch is turned off instead. The one-time swap also runs when 0.9 is installed by activating it, runs in the background or on an admin's visit (never a visitor's), and leaves a notice on the Forms and Plugins screens that links to the page check, because forms in theme files and other page builders need changing by hand.
* Improved: each swap is saved as it's made, so a switch that stops part-way can still be switched back, and only one switch runs at a time.
* Improved: the page check also lists drafts and pending posts, which the switch changes too.
* Tested with WordPress 7.2.

= 0.9.0 =
* Changed: switching from Contact Form 7 now swaps its shortcodes and blocks on your pages for Criz Forms ones: in pages, posts, drafts, templates and synced patterns, Elementor's Shortcode, Text and HTML widgets, and sidebar widgets. Criz Forms no longer answers Contact Form 7's shortcodes, block or submit address itself. Each swap is recorded, so Switch back puts the old shortcodes back exactly.
* Changed: a site that switched with an earlier version gets its pages swapped once, automatically, after updating.
* New: "Turn off Contact Form 7 now" can be unticked when switching, so a page a CDN still has cached with the old form keeps sending until the CDN is purged. This replaces the 14-day stand-in for Contact Form 7's submit address.
* New: the page check also lists theme code that shows a Contact Form 7 shortcode, and pages whose layout another page builder keeps (Beaver Builder, Bricks, Oxygen and others) that show one, to change by hand. A page that shows Contact Form 7 again after switching can be swapped again.
* New: the [crizforms] shortcode takes html_id, html_class, html_name and html_title.
* Uninstall (with "Delete all data" on) also removes the switch's settings.

= 0.8.2 =
* New: a Refresh button in the inbox toolbar, and the r key.
* New: while the inbox is open, it checks once a minute (and when you come back to the tab) for new entries. They show as a "2 new entries · Show" bar instead of moving the list while you read; Show puts them at the top. The unread counts, the admin menu badge and the browser tab title, for example "(3) Inbox", stay current. If the check is refused because you've been signed out, the bar asks you to reload the page.

= 0.8.1 =
* Security: a notification's To, Cc, Bcc and Reply-To only take a visitor's address from an email field (its first address) or from the options of a select, radio or checkbox field. Tags for other fields add no one, so a visitor can't make a form email people they choose. Contact Form 7's Mail (2) is now imported with its own text, and a "[your-name] <[your-email]>" recipient keeps the email part.
* Security: text typed into a form that looks like one of this site's encrypted values is stored encrypted, so it always comes back exactly as typed.
* Security: the mail log of an entry with encrypted answers shows [encrypted] in the subject for those answers and for every part of an encrypted address, and a refused-address error doesn't name the address.
* Changed: file upload fields no longer offer "Encrypt in database". Files are kept in the private folder but were never encrypted; the editor now says so.
* Changed: Gravity Forms and WPForms address fields are imported with "Ask for a complete address" on only when they were US-only and showed every part, so a switch never starts refusing visitors.
* Phone taps: the same reply for every tap; limits per network (an IPv6 /64 counts as one) and for the whole site per hour; a full list keeps every number, page, source and campaign seen more than once; email addresses in page paths and campaign names aren't kept. With "Track landing pages site-wide" off, taps use only the page they happen on and store nothing in the browser.
* Fixed: renaming an Address field keeps its part tags ({field:address.zip} stays the ZIP).
* Fixed: saving or duplicating a form while Criz Forms Pro is off keeps Pro's options on fields (address suggestions).

= 0.8.0 =
* New: phone taps. Taps on phone (tel:), text (sms:) and WhatsApp links anywhere on your site are counted by channel, source, campaign, page and number, and shown in the inbox under Phone taps. Only monthly totals are stored (kept 25 months); the same visitor tapping the same number within 30 minutes counts once, and people who can manage Criz Forms aren't counted. Turn it off in Settings → Phone taps.
* New: with conversion tracking on, taps fire GA4 events (phone_tap, text_tap, whatsapp_tap), a Tag Manager event (crizforms_tap) and, for calls, an optional Google Ads conversion of their own.
* New for add-ons: CrizFormsTaps.track( type, number ) in the browser, the crizforms_tap_counted action, and the crizforms_taps_load and crizforms_taps_config filters.

= 0.7.0 =
* New: Address field. One box for the whole address, with a check that names anything missing (street number, city, state or ZIP code) before the form sends; the check reads US addresses and can be turned off per field. Entries show the address on two lines with an Open in Maps link; emails get part tags like {field:address.zip}; exports add Street, City, State and ZIP columns.
* New: address fields imported from WPForms and Gravity Forms become Address fields.
* New for add-ons: the crizforms_address_parts filter, the editor.fieldPanel hook, and crizforms_sanitize_field for core field types too.

= 0.6.1 =
* Fixed: with "Fire Contact Form 7's browser events" on, an entry saved to Spam fired wpcf7mailsent, so tracking built on it counted spam as conversions. It now fires wpcf7spam, then wpcf7submit with status "spam", as Contact Form 7 does. A page still cached with the old form gets Contact Form 7's own spam answer too (with the setting on).
* Fixed: the switch's page check listed theme CSS (Additional CSS such as "form.wpcf7-form { … }") as pages to edit by hand. It now skips CSS and global styles, and only lists real Contact Form 7 form markup pasted as HTML.

= 0.6.0 =
* New: Switch from Contact Form 7 (Criz Forms → Switch from Contact Form 7). A wizard brings over your forms, their past entries and your pages in a few minutes.
* Switch: past entries saved by Flamingo, CFDB7 or Advanced CF7 DB come over with their dates (and the page they were sent from, where recorded). Uploads are copied into Criz Forms' private folder.
* Switch: when two of those plugins kept the same entries, each comes over once. Messages you marked as spam or trashed in Flamingo stay out. Nothing in those plugins is changed.
* Switch: your pages keep their Contact Form 7 shortcodes and blocks; once you switch, Criz Forms shows its copy of each form in their place.
* Switch: optionally keeps Contact Form 7's CSS class names (your theme's styling still applies) and fires its browser events, such as wpcf7mailsent (Tag Manager setups built on them keep counting leads).
* Switch: preview each page first (only you see it). Then switch with one button: Contact Form 7 is turned off but not deleted, and page caches are emptied.
* Switch: every page is then checked, and anything that needs a manual edit is listed with the shortcode to paste.
* Switch: for 14 days, a page still cached with the old form sends its leads to Criz Forms. To undo, switch back or remove the imported entries.
* Improved: importing a Contact Form 7 form now also brings Mail (2) as an autoresponder, Cc, Bcc and file attachments. It also brings dropdown placeholders, single-choice checkboxes, number steps and defaults taken from the page address (default:get, and the Dynamic Text Extension's CF7_GET). Forms set not to send email arrive with their notifications turned off.
* New: text, paragraph and dropdown fields can take their default from the page address ({query:name}), like hidden fields already could.

= 0.5.6 =
* Security: viewing entries is now read-only. Starring, archiving, marking spam, notes, deleting entries, resending notifications and dismissing inbox warnings need the new "edit entries" capability (crizforms_edit_entries). Administrators have it.
* Changed: uninstalling removes Criz Forms' capabilities from every role.
* Changed: the JavaScript and CSS are formatted for easier reading, and the readme explains there's no build step.

= 0.5.5 =
* New: download many entries as one PDF, each on its own pages with a bookmark: "Download as one PDF" for the selected entries in the inbox, or PDF in the Export dialog for a date range (up to 200 entries).
* Changed: conversion tracking and the Akismet check are now off until you turn them on, and the readme lists what each sends.
* Changed: answers in encrypted fields are never sent to Akismet, and spam reasons don't quote a blocked word or email domain from a form with encrypted fields.
* Changed: uploaded files always go in uploads/crizforms-private; the CRIZFORMS_PRIVATE_DIR setting is gone. File fields never accept archives (.zip, .rar, .7z…) or macro-enabled Office files (.docm, .xlsm…).
* Changed: the "couldn't deliver a form notification" notice can be dismissed.
* Fixed: deleting a form checks that it's a Criz Forms form and that you may manage forms.
* Fixed: spreadsheet exports also neutralize a formula after leading spaces followed by a tab or line break.
* Fixed: the FAQ said importing from other form plugins wasn't available yet.
* Internal: temporary data uses names that start with crizforms_.

= 0.5.4 =
* Security: answers in fields set to "Encrypt in database" no longer appear in plain text anywhere else in the database. The copy of each notification kept in the mail log is encrypted (the log's subject and recipient show [encrypted] where those answers were), and an encrypted email field is kept as a keyed hash, so the entry can still be found by its address (one entry per email, the person's other entries, WordPress's privacy tools). Imported entries are encrypted the same way.
* Security: when a CAPTCHA is turned on, a browser saying the CAPTCHA didn't load is no longer enough to use the built-in checks instead: the site checks with the CAPTCHA service itself (once a minute at most). A real outage still falls back as before; a visitor whose browser blocks the widget while the service is up is saved to Spam, not lost.
* Security: spreadsheet exports also neutralize formulas that start after spaces or with full-width signs.
* Private uploads: each upload subfolder gets its own index.php, so servers that ignore .htaccess can't list them.
* Fix: a CSV export of several forms without Criz Forms Pro put the last two answers of each form under the wrong headers.
* Plugin Check: the remaining database warnings are cleared (fixed values move into placeholders).

= 0.5.3 =
* WordPress.org readiness: fixes the one error Plugin Check reported (an unescaped value in a font error message).
* Database queries now pass table names through WordPress's identifier placeholder instead of building them into the SQL, which clears Plugin Check's table-name warnings. No change in behavior.

= 0.5.2 =
* For add-ons: the plugin's name, menu icon, header logo and email footer now come from one place (the crizforms_brand filter), so an add-on can rename it everywhere it's shown: the menu and header, emails and alerts, PDFs, Excel exports, the block and the privacy tools. Nothing changes without an add-on.
* For add-ons: custom settings rows can mark changes as unsaved.

= 0.5.1 =
* Fix: the form now asks for its anti-spam token with POST. Some hosts cache GET requests to the WordPress API (WP Engine keeps them 10 minutes), which gave every visitor in that window the same token, weakening the time trap and proof-of-work, and delayed a cached page noticing that a form had opened or closed.
* Fix: inbox labels (the pipeline stage, "Maybe a lead") now have their own column, so they're never cut off when the list is narrow; the name shortens instead.
* Fix: the "went to Spam" banner stays up to 7 days, and now says which day it's about instead of always "in the last day".
* Fix: a private notification whose subject was "New enquiry from {field:name}" (the default) read "New enquiry from". A word left hanging when answers are removed is now dropped too: "New enquiry".

= 0.5.0 =
* New: private notifications. Turn on "Private: no answers in the email" for a notification and it only says a lead arrived on that form, with a link to it in WordPress: no answers, files, PDF or Reply-To address, and answer tags are left out of its subject.
* New: contact history. An entry now shows the same person's other entries (by email address), across every form, newest first. Click one to open it.
* New: form schedule and limits. In the form editor's Form tab, set when the form opens and closes, and the most entries it takes (spam and imported entries don't count). Visitors see when it opens, or your closed message. Submissions are refused once it's closed or full, even from an old cached page, and a cached page catches up when it loads. The Forms screen labels forms Scheduled, Closed or Full.
* New: PDFs in any language. Entries in English and Western European languages still use the built-in font (small files). Anything else (Polish, Czech, Turkish, Vietnamese, Greek, Russian, Ukrainian, Hebrew…) now prints correctly instead of "?", by embedding only the letters used from DejaVu Sans (included, with its license). For Chinese, Japanese or Korean, point the crizforms_pdf_font filter at a TrueType font that has them. Right-to-left lines aren't reordered yet, and Arabic isn't joined.
* For add-ons: crizforms_entries_list (filter the inbox list items in one go), and inbox.beforeSubmission and inbox.rowBadges in the admin script.

= 0.4.0 =
* New: import forms from Contact Form 7, WPForms and Gravity Forms (Forms → Import, shown when one of them is installed). Fields, the submit button, the first notification and the confirmation come over; merge tags are converted. WPForms (Pro) and Gravity Forms entries can come too: they keep their original dates, arrive as read, and send no emails. Anything that can't be carried over is listed. The other plugin's forms keep working until you swap the shortcodes.
* New: form health. Once an hour Criz Forms compares each form's silence with its own last four weeks, and if a form that normally gets leads has gone much longer than usual without one, you get an email (once per quiet spell), a banner in the inbox and a "Quiet" label on the Forms screen. Normal weekends don't count. Turn it off in Settings → Email delivery.
* When Criz Forms Pro sends a lead to GA4 from the server, the browser skips its own GA4 event for that lead (no double counting), and Tag Manager gets crizforms.ga4_server.
* Fixed: deleting the plugin with "Delete all data" on now also removes the spam alarm's saved state.

= 0.3.3 =
* WordPress.org readiness: fixes everything Plugin Check reported as an error. Uploads are now stored through WordPress's own upload handler (still in the private folder, still with random names), every entries query goes through $wpdb->prepare(), translator notes were added, and the readme now has FAQ, Screenshots and External services sections.

= 0.3.2 =
* Fixed: the "Leads going to Spam" banner didn't appear in the inbox (the alarm email and the "Maybe a lead" tags worked).
* Fixed: on medium-width screens the top bar could push the Export button off the edge. The other screens' tabs now show as icons there, and the bar wraps when it must.
* Fixed: in the form editor, the tab strip could open scrolled past the selected tab.

= 0.3.1 =
* Fixed: conditional logic didn't react as visitors changed their answers (a field set to appear after a choice stayed hidden until the form was sent), and error messages didn't clear as fields were fixed. Forms still sent and saved correctly.
* New: a "Leads going to Spam" alarm. If several submissions in a day go to Spam only because a technical check failed (often a page cache or a script optimizer), you get one email and a banner in the inbox, and those entries are marked "Maybe a lead". Turn it off in Settings → Spam protection.
* New: an Export button in the inbox header (dates, form and Excel or CSV).
* New: extension points for add-ons: field types, form settings for the browser, admin screens, inbox actions and export formats, and a way for scripts to work with each form on the page.
* New: PDFs can hold several entries, each on its own page with a bookmark.
* Improved: the form editor's tabs scroll sideways when an add-on adds more.

= 0.3.0 =
* Changed: the visitor journey, PDF email attachments, webhooks and the Clio Grow and HubSpot integrations moved to the Criz Forms Pro add-on, so the free plugin has no locked or trial features. Existing settings, form options and logs are kept, and come back when Pro is active.
* New: extension points for add-ons: settings, form and notification options, attribution data, entry events, email rows, PDF sections, export columns, editor tabs and inbox sections (see includes/class-extensions.php).
* Improved: the admin's API helper accepts queries on sites without pretty permalinks.

= 0.2.0 =
* Renamed from TrueForm to Criz Forms, by Criz Labs. New slug (criz-forms), shortcode [crizforms id="…"], block (criz-forms/form), REST namespace (criz-forms/v1), and database and settings prefix (crizforms_). Pre-release installs of TrueForm are not migrated.
* New: add-on extension points (crizforms_loaded, crizforms_feature, crizforms_addons, crizforms_admin_boot, crizforms_admin_enqueue, and admin JavaScript hooks) for Criz Forms Pro and other add-ons.

= 0.1.1 =
* Fixed: on sites with plain permalinks (?page_id=), real submissions were sent to Spam because the page token request failed.
* Fixed: the journey showed every page as "/" on sites with plain permalinks.
* Fixed: PDF, uploaded-file and export links failed their security check ("&amp;" in the link).
* Fixed: the inbox asked for entry 0 when opened without an entry.
* New: export entries to Excel or CSV by date range.

= 0.1.0 =
* First build (Tier 1).
