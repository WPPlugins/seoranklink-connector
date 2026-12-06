=== SEORANKLINK Connector ===
Contributors: seoranklink
Tags: seo, schema, canonical, redirect, hreflang
Requires at least: 5.5
Tested up to: 7.1
Requires PHP: 7.2
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Applies the SEO fixes you approve in your SEORANKLINK account: titles, descriptions, H1, alt text, canonical, schema, hreflang and redirects.

== Description ==

SEORANKLINK checks your website, finds SEO problems and prepares fixes. You read and approve each fix in your SEORANKLINK account; this plugin then shows the approved fixes on your pages. You do not need to edit theme files or code.

What the plugin can fix:

* **Page title** and **meta description**.
* **Main heading (H1)**: a page without H1 gets one from the element that already shows the page name; on a page with several H1, one stays and the others become H2 while keeping exactly the same look.
* **Image alt text**, only for images that have no alt text (an alt text you add yourself always wins).
* **Canonical address**, also for sorting and filter variants of the same page (never for paginated pages).
* **Structured data (Schema.org JSON-LD)**, built only from data visible on the page. With Yoast SEO the data is added to Yoast's own graph; types your SEO plugin or WooCommerce already print are never repeated. On WooCommerce product pages the price and stock status are taken live from the product.
* **Language versions (hreflang)**.
* **Redirects (301) for missing pages**: only when WordPress itself answers "page not found", only to another address of your own website. Live pages, the admin area, REST API and form submissions are never redirected, and redirect chains or loops are impossible.

How it works:

* By default, fixes are applied while WordPress builds a page. Theme files, posts and other plugins are not changed. Deactivate the plugin and these fixes disappear at once.
* "Write to WordPress" (optional, only for the fixes you choose in your account): a fix can be saved into the site's own fields instead — your SEO plugin's title, description and canonical fields (Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework), the image alt text in the Media Library, a redirect in the Redirection plugin or in Rank Math, and, only if you switch it on separately, the post title (used as the H1 of the page). These saved values are normal WordPress data: they stay when you untick "Apply fixes", deactivate or delete the plugin. Each write can be undone from your account, which puts the previous value back.
* Drafts can be previewed on the live page through a private link from your account. Preview pages are never indexed or cached.
* After a fix is published, your account checks the page. If you later change a fixed text in WordPress admin, the plugin tells your account and you choose there which text to keep.
* One switch, "Apply fixes", shows your pages with their original values at any time.
* Page cache of WP Rocket and LiteSpeed Cache is cleared for changed pages.

The plugin works with Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, WooCommerce, the Redirection plugin, and without any SEO plugin.

= External services =

This plugin connects to the SEORANKLINK service (https://api.seoranklink.com), which stores the fixes you approve in your SEORANKLINK account. The connection is opt-in: nothing is sent until you paste a connection code from your account into Settings → SEORANKLINK. "Disconnect" on the same page stops all requests.

* **When:** once an hour (WordPress cron), right after you connect or click "Sync now", and when your account asks the plugin to download new fixes (a request to the REST route `/wp-json/seoranklink/v1/ping`, accepted only with a valid signature made with your site's secret).
* **What is sent:** the site key from your connection code, the current time, the version of the fixes the plugin has, which kinds of fixes the plugin supports, technical details used to choose a safe way to apply fixes (WordPress and PHP versions, theme name, active SEO, cache and redirect plugins, whether WooCommerce is active, whether fixes are applied), the results of writes into WordPress that you asked for (success or an error code, and the previous value of the changed field so that you can restore it), and — only when you change a fixed title, description or alt text in WordPress admin — that new text, so your account can ask which one to keep.
* **What is received:** the fixes approved in your account and, if you chose "Write to WordPress", the values to write.
* **Why:** to show your approved fixes on your pages and to keep your account up to date.
* No data about your visitors, no personal data and no other content of your website is sent. Requests and answers are signed with your site's secret (HMAC-SHA256); unsigned answers are ignored.

The service is provided by SEORANKLINK: [Terms of Service](https://seoranklink.com/docs/en/terms.html), [Privacy Policy](https://seoranklink.com/docs/en/privacy-policy.html).

== Installation ==

1. In WordPress open Plugins → Add New, search for "SEORANKLINK Connector", install and activate it (or upload the plugin zip file under Plugins → Add New → Upload Plugin).
2. In your SEORANKLINK account open your website → Auto-fix → Connect, and copy the connection code.
3. In WordPress open Settings → SEORANKLINK, paste the code and click "Save and connect".

== Frequently Asked Questions ==

= Do I need a SEORANKLINK account? =

Yes. The fixes are prepared and approved in your SEORANKLINK account; the plugin only applies them. Without a connection code the plugin does nothing and sends nothing.

= Will my theme or posts be changed? =

Your theme files are never changed. By default your posts are not changed either: fixes are applied while the page is built. Only if you choose "Write to WordPress" in your account, the chosen fixes are saved into your SEO plugin's fields, the image alt text in the Media Library, or your redirect plugin, and — only if you also allow H1 to be written into the post title in your account — the title of the post or page is changed. Each of these writes can be undone from your account, which puts the previous value back.

= How do I remove all fixes? =

Untick "Apply fixes" in Settings → SEORANKLINK, or deactivate the plugin: fixes applied while the page is built disappear at once. Values that were saved with "Write to WordPress" (SEO plugin fields, alt text, redirects, post titles) are part of your site and stay: undo them in your account first (each write puts the previous value back), or edit them in WordPress. Deleting the plugin also removes everything the plugin itself stored.

= Does the H1 fix change how my page looks? =

No. When a heading has to change its tag, the plugin keeps its font, size, color and spacing exactly as they were.

= Can a redirect send visitors to the wrong place? =

A redirect works only for an address where WordPress shows "page not found", only to another address of your own website, and never for live pages, the admin area, the REST API or form submissions. A target that is redirected itself is refused, so chains and loops cannot happen.

= Which languages does the plugin speak? =

The plugin is ready for translation. Translations are delivered through translate.wordpress.org, where anyone can help translate it into their language.

== Screenshots ==

1. Settings → SEORANKLINK before connecting: paste the connection code from your account.
2. Connected: status of the fixes, the "Apply fixes" switch, "Sync now".
3. Preview of a draft on the live page: only you see the new text (here a page with several H1 headings: one stays, the others keep their look).

== Changelog ==

= 1.4.0 =
* Internal links: a link you approve in your account ("Internal links") is added to the first place in the main text of the page where the chosen phrase appears. Menus, headings, header, footer, buttons and existing links are never touched; nothing is added when the page already links there. Cancel it in the account and the page is as it was.

= 1.3.0 =
* Broken backlinks: an address you marked "removed for good" in your account is answered with 410 Gone instead of 404 (the theme's 404 page stays as it is).
* Section redirects: one rule from your account sends every missing address of a section to a new page (for example /old-blog/... to /blog/), optionally keeping the rest of the address.
* Both work only for addresses WordPress itself answers with 404; live pages are never redirected.

= 1.2.2 =
* Page changes (canonical, hreflang, structured data, H1) use the WordPress 6.9 template enhancement output buffer; on older WordPress the template is wrapped in a buffer that is opened and closed around it.
* An unsigned "site not found" answer never removes fixes or pending reports; fixes are removed only after a signed answer.
* Translations come from translate.wordpress.org; translation files are no longer bundled.
* The readme explains which values stay after deactivation ("Write to WordPress") and that the post title can be changed.

= 1.2.1 =
* Security: the answer of your SEORANKLINK account is now checked together with the time of the request, so an older answer cannot be sent again. Fixes are removed at once only after a signed "disconnected" answer.
* Preview links work only for the page they were made for.
* "Write to WordPress": a redirect is never saved for an address that is a live post, page or term; undo restores only addresses of this website; texts with SEO plugin template variables are not saved.

= 1.2.0 =
* New fixes: main heading (H1), canonical address, structured data (Schema.org JSON-LD, WooCommerce price and stock taken live), language versions (hreflang), 301 redirects for missing pages.
* "Write to WordPress": approved fixes can be saved into the fields of Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, the image alt text, the Redirection plugin or Rank Math redirects, and (optional) the post title; every write can be undone.
* The hourly sync runs only while the site is connected.

= 1.1.1 =
* The SEO Framework: no repeated site name after a fixed title.
* Yoast SEO: Open Graph and X (Twitter) texts repeat the fix.
* The description fix is kept when an SEO plugin prints no description of its own.

= 1.1.0 =
* Changes made in WordPress admin after a fix are reported to your account, which asks which text to keep.
* Preview banner with a link back to your account.
* "Apply fixes" switch, sync status, reminder to connect after installation.

= 1.0.0 =
* First release: title, meta description, image alt text; preview links; pause; automatic removal on page errors.

== Upgrade Notice ==

= 1.4.0 =
Internal links approved in your SEORANKLINK account are added to the text of your pages.

= 1.3.0 =
410 for removed pages and section redirects for missing addresses, managed from "Broken backlinks" in your SEORANKLINK account.

= 1.2.2 =
Safer handling of answers from your SEORANKLINK account and of the page output buffer.

= 1.2.1 =
Security update: stricter checks of answers from your SEORANKLINK account, of preview links and of writes into WordPress. Recommended for all users.

= 1.2.0 =
New fix types (H1, canonical, structured data, hreflang, redirects for missing pages) and optional "Write to WordPress". Update to use them from your SEORANKLINK account.
