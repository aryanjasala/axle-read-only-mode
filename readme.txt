=== Axle Read-Only Mode ===
Contributors: aryanjasala
Tags: maintenance mode, migration, read only, content freeze, deploy
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Moving or deploying a site? Make it read-only: visitors still browse, while edits, new orders and comments are stopped until you are done.

== Description ==

When you move a site to a new server, or replace the live database with one from staging, anything saved on the old copy during the move is lost: a post an editor was finishing, a comment, a form entry, a WooCommerce order.

Maintenance mode hides the whole site from visitors. Axle Read-Only Mode keeps the site online but makes it **read-only**:

* **Editors** can open and read everything in wp-admin, but cannot save. The block editor disables Save and Publish and shows why. People who already have the editor open are locked within a minute, through the WordPress heartbeat, keep what they typed, and are unlocked again, with their changes saved, when the freeze ends.
* **Admin actions** that change data are refused: saving settings, uploading media, installing or updating plugins, trashing posts. Automatic updates are paused.
* **The REST API** refuses anything that writes, with HTTP status 423, and reading still works. **XML-RPC** is turned off, so apps that sign in through it cannot read either. A settings and code freeze keeps XML-RPC on, without the methods that change settings or accounts.
* **Visitor submissions** (optional, on by default): comments, sign-ups, contact forms, checkouts and any other form post get a "back soon" page with HTTP 503 and a Retry-After header, which search engines understand.
* **Scheduled tasks** (optional, on by default) are held back and run when the freeze ends.

You can still log in at wp-login.php, so an admin can unfreeze from there. A login form elsewhere on the site is a front-end post and can be refused. A freeze set with `AXLE_READ_ONLY_MODE` in wp-config.php cannot be lifted on screen: remove the constant.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

= Check before you freeze =

The freeze screen has a "Before you freeze" card that shows what a freeze would interrupt right now, for the length, start and scope you picked, and updates as you change them:

* **People editing**: who has a post open in the editor, which post, and how long ago.
* **Scheduled posts** due inside the freeze. With scheduled tasks held, they publish when the freeze ends, not on time.
* **WooCommerce orders waiting for payment**, created recently. Only when WooCommerce is active.
* **Scheduled tasks** due inside the freeze that would be held.

It informs and never blocks. If anyone else is editing, the freeze button asks first and says how many people. The admin bar freeze stays one click, and the notice afterwards says how many people were editing. Other plugins can add their own items with the `axle_read_only_mode_checks` filter. `wp axle-read-only-mode check` gives the same answer to scripts.

= Plan a freeze, with a heads-up =

Plan a freeze for later on **Tools > Read-Only Mode > Planned**: a start time, a length, a scope and a reason. Repeat it every week on the days you choose, for a regular deploy window. It starts by itself on the first request after its time, even when WP-Cron is late, and the check before freezing runs again at the start, with its findings in the start email.

From 15 minutes before (you can change it per plan), everyone who is writing sees a countdown in the wp-admin toolbar and a notice in the block editor: "The site goes read-only in 12 minutes. Save your work." It updates through the WordPress heartbeat, so a plan you cancel or move changes it within a minute, and screen readers hear it once. You can also email the people who have a post open when the heads-up starts. WP-CLI has `plan`, `plans` and `cancel`, and the `list-plans` ability lists them for AI agents. On multisite, Network Admin has its own list of planned freezes.

= Nothing typed during a freeze is lost =

If a freeze starts while you are writing in the block editor, your changes stay in the editor and a copy waits in your browser. One notice says when the freeze ends. When it ends, your changes are saved for you, unless the post changed on the server meanwhile. Then you see both versions and choose which one to keep. Nothing is overwritten without a choice. If you closed the tab, the copy is offered when you open the post again, and goes in only when you say so. Copies belong to one site and one person, and are dropped after 7 days. In the classic editor, Update does nothing during a freeze and the form keeps what you typed.

= Freeze until the smoke test passes =

With [Axle Smoke Test](https://axlewp.com/plugins/axle-smoke-test/), another free Axle plugin, active, a freeze can end when the smoke test passes instead of at a time. Tick "The smoke test passes" on the freeze form, or run `wp axle-read-only-mode on --until-green`.

* The freeze asks Smoke Test for a run when it starts, and ends on the first green result.
* A run that is not green keeps the site frozen. The status card says what the verdict was and links to the run, and an email says the same. Smoke Test can roll an update back inside the freeze. "Run the smoke test again" asks for another run.
* A hard limit, two hours by default, ends the freeze with a warning, so a stuck run cannot freeze the site forever.

Without Smoke Test the option is greyed out, with a line saying why. Nothing else changes.

= Freeze part of the site =

A freeze has a scope:

* **Everything** (the default): content, settings, plugins, themes and updates are all frozen.
* **Content only**: posts, pages, media, comments, terms, menus, orders and form entries cannot be saved. Settings, plugins, themes and updates keep working, so a deploy can go on during a content migration or a launch-day content lock.
* **Settings and code only**: options, plugins, themes, updates and user accounts cannot be changed. Editors, commenters and customers keep working, so a code deploy or a content migration cannot drift from its configuration.

The admin screens, REST API, XML-RPC, block editor, abilities, visitor submissions, scheduled tasks and the allow-list all follow the scope. The scope shows in the status badge, the admin bar, the blocked list, the history, the emails and WP-CLI (`--scope=content` or `--scope=code`). Anything the plugin cannot recognise as settings or code counts as content, and the `axle_read_only_mode_request_area` filter fixes a screen it sorts wrongly.

= See what was blocked =

Every blocked attempt is listed: who tried, when, and what (a post save, an upload, a REST request, a contact form). After the move you know exactly which edits to redo on the new server. The last ten freezes are kept too, with how many attempts each one blocked. The count includes every attempt, also when a busy store refuses hundreds of checkouts and the list keeps only the first few visitors. Planning the next freeze keeps the list until that freeze starts, and requests that only read, such as the WooCommerce mini cart or a product filter, never fill it.

= Comments sent during a freeze are kept =

Turn on "Save comments from visitors" in the Settings tab and a comment sent during a freeze is saved instead of refused. The visitor is told it is saved. A few seconds after the freeze ends it is posted as a normal comment, under your moderation and spam rules. A list on the screen shows what is waiting, with Post them now and Discard all, and `wp axle-read-only-mode held` does the same. Off by default. A site that asks people to sign in to comment keeps nothing from guests, and a reply to a comment that is gone is dropped. Captcha plugins run when the comment is posted, not when it is sent. The name, email address, text, IP address and browser are kept only until the comment is posted, discarded or 30 days pass, and the WordPress privacy tools export and erase them by email address.

= Bring held submissions to the new server =

A migration copies the database before most of what visitors send arrives, so it stays on the old server. On its Tools screen, choose "Download for the new server". What you download is not sent from the old site any more, so nobody gets it twice, and later arrivals are counted and can be downloaded on their own.

On the new site, choose "Add submissions from the old server" and pick the file. You see each comment and form entry, whether it will be added, is already here or cannot be placed and why, and nothing is written until you press the Add button. The same file is not added twice. A comment needs its post on the new site, and a form entry needs the same form with the same fields. The file holds names, email addresses and messages: keep it private and delete it once it is added. `wp axle-read-only-mode held export` and `held import` do the same, also through SSH without a file.

= What changed while the site was frozen? =

When a freeze starts, the plugin counts the posts, comments, users and WooCommerce orders. When it ends, it counts again. Recent freezes on the Tools screen say "Nothing changed", or list what was added, removed or edited and which part of the freeze let it through (the allow-list, code, or shoppers already paying). `wp axle-read-only-mode proof` prints the same. Only counts are kept, never titles or content, and post meta and options are not scanned, so it stays quick on large sites. The `axle_read_only_mode_proof_enabled` filter turns it off.

= Blocked people hear when it ends =

A signed-in person whose save is refused sees an "Email me when the freeze ends" link on the refusal page. One click, and they get one email when the site is open again. Their user ID is kept until then, and nothing is sent to anyone who did not ask.

= Freeze safely =

* Pick an end time and the freeze ends by itself. A deploy script that fails halfway cannot leave the site frozen for days.
* Add 30 minutes or an hour from the freeze screen or the admin bar when a deploy runs late. A live countdown shows the time left.
* Plan a freeze for later, once or every week, with a countdown for everyone who is writing.
* Tick "Let me keep editing" to exempt yourself.
* Write your own message for visitors, for example "We are moving servers. Back by 3 pm."
* Freeze for an hour straight from the admin bar (under the site name), and unfreeze from the admin bar or the freeze screen.

= Let shoppers who are already paying finish =

A freeze that starts at 02:00 while three customers are on their bank's 3-D Secure page would leave those orders at Pending payment all night. For the first 10 minutes of a freeze, a payment that began before it can finish: the shopper coming back from the payment page, and the payment provider's webhook. New checkouts still wait.

It knows WooCommerce's order-pay and order-received pages and any provider callback that carries the order key, and the webhooks of Stripe, WooPayments, PayPal Payments and PayPal Standard. Only orders made before the freeze and still waiting for payment get through. The status card lists the orders that came through, paid or not yet, with a link to each, and the blocked list marks them "Allowed: already paying". The 10 minutes are a hard limit, changed with a filter (60 at most, 0 turns it off). It reads orders through the WooCommerce order API, so it works with HPOS.

= Keep what must keep working =

A payment webhook, one form, a REST route, an AJAX action or one person may need to keep working during a freeze. **Tools > Read-Only Mode > Settings** has a "Keep these working while frozen" card for them, so you do not need code:

* **REST API routes**, one prefix per line, such as `/wc/v3/webhooks`.
* **Front-end paths or query arguments**, such as `/checkout/order-pay` or `?wc-api=`.
* **Ajax actions**, one per line.
* **Users** who may keep editing, on top of the "Let me keep editing" tick.

Each entry is checked when you save it, and each one says what it matches. When WooCommerce, Stripe for WooCommerce or Gravity Forms is active, you also get common entries with an Add button. Nothing is ever added without a click. Requests the list lets through show up in the blocked list, marked as allowed, so you can see it working. The existing filters still run after the settings, so code can say yes or no.

= Multisite =

Freeze the whole network, or chosen sites, from **Network Admin > Settings > Read-Only Mode**. A network freeze applies on every site it covers and cannot be lifted from a site, which shows "frozen by the network" in its admin bar. Each site admin can still freeze their own site from Tools. Each site logs what it blocked, and the network screen lists it per site and across the network. Network-activate the plugin so a network freeze reaches every site. WP-CLI takes `--network`, `--sites` and the global `--url`.

= Email when a freeze starts or ends =

Off by default. Choose who gets it (the admin email if you leave it empty) and when: a freeze starts, someone ends it, it ends by itself at its end time, it is extended, or a scheduled freeze starts. A freeze that waits for the smoke test also emails you when a run is not green and when it reaches its hard limit. The email says who, why and until when, and for an end, how many attempts were blocked with a link to the list. It uses `wp_mail()`, and the same event never sends more than one email a minute.

= Site Health =

Tools > Site Health has a read-only mode test, and a second one that says when a planned freeze did not start. It is good when the site is not frozen, recommended while a freeze with an end time is running, and critical when a freeze ran 30 minutes past its end time, a freeze with no end time has lasted more than 6 hours, or `wp-config.php` forces the freeze. The Info tab lists the state, end time, allow-list counts and email settings.

= From a deploy script =

`wp axle-read-only-mode on --minutes=30 --reason="Moving servers"`
`wp axle-read-only-mode off`
`wp axle-read-only-mode status`
`wp axle-read-only-mode extend 30`
`wp axle-read-only-mode on --until-green`
`wp axle-read-only-mode plan --start="2026-11-20 02:00" --minutes=45 --days=fri`
`wp axle-read-only-mode plans`
`wp axle-read-only-mode log`
`wp axle-read-only-mode on --network` (a whole multisite network)
`wp axle-read-only-mode allow rest /wc/v3/webhooks`
`wp axle-read-only-mode notify --enable`
`wp axle-read-only-mode health`

WP-CLI itself is never blocked, so your scripts can keep importing and replacing data. Use `--no-visitors` or `--no-cron` to leave those running.

Or freeze from wp-config.php while files are being swapped:

`define( 'AXLE_READ_ONLY_MODE', true );`
`define( 'AXLE_READ_ONLY_MODE_REASON', 'Moving servers' );`

**Try it before you install.** [try.axlewp.com/axle-read-only-mode](https://try.axlewp.com/axle-read-only-mode) opens a private WordPress in your browser with this plugin and some demo content.

**Every hook, WP-CLI command and constant** is in the [guide on axlewp.com](https://axlewp.com/docs/axle-read-only-mode/).


== Frequently Asked Questions ==

= Can I make WordPress read-only? =

Yes. Turn on a freeze under Tools > Read-Only Mode, or run `wp axle-read-only-mode on`. Visitors still see the site. Saving in wp-admin, the block editor, the REST API and XML-RPC is refused, and by default so are comments, sign-ups, checkouts and other front-end form posts. Logging in at wp-login.php still works; login forms elsewhere on the site are front-end posts and can be refused.

= Does it stop WordPress from writing to the database at all? =

No. It stops people and requests from changing content and settings, but it is not a database lock. Logins, the plugin's own log, people and requests you let through, payments already under way, WP-CLI and code running on the server can still write. If you need a database that cannot be written to, set that at the database server.

= How do I move to a new host without losing orders, comments or edits? =

Freeze the old site before you take the final copy, move it, then point the domain at the new server. WooCommerce payments that had already started can still finish in the first 10 minutes, so wait that long before the final copy, and compare orders before you switch off the old server. The copy carries the freeze with it, so end it on the new server. The blocked list shows what was refused, but it is capped (100 entries, 10 from logged-out visitors, by default).

= Can I freeze a whole multisite network? =

Yes. Go to Network Admin > Settings > Read-Only Mode and choose the whole network or selected sites, or use `wp axle-read-only-mode on --network`. The plugin enforces the freeze, so it has to be active on a site. Network-activate it so the freeze reaches every site.

= Can I change the message people see? =

Yes. Write your own visitor message on the freeze screen, for example "We are moving servers. Back by 3 pm." Visitors get it when a comment or form is refused.

= Is it the same as maintenance mode? =

No. Maintenance mode swaps the site for a holding page. A freeze keeps your pages visible and stops changes. It does not give you a private copy to redesign on; for that you need a staging site. Use a freeze when the site has to stay online during a move.

= Does it stop every plugin's forms? =

While visitor submissions are blocked (the default), it stops forms that post to the site from the front end, REST API writes and admin-ajax requests that are not on the read-only list. A form that sends data straight to an outside service is not affected.

= A read-only screen of my plugin stopped working during the freeze. =

Admin-ajax requests are blocked unless they are known to be read-only. Add the action name under Tools > Read-Only Mode > Settings, or with the `axle_read_only_mode_allowed_ajax_actions` filter.

= How do I let a payment webhook or one form through? =

Add its REST route, its path or its query argument (such as `?wc-api=`) on the Settings tab. Payment providers such as Stripe and PayPal retry a webhook that gets a "back soon" answer, so orders paid during a freeze usually arrive once it ends. Let a webhook through only if its provider does not retry. Payments that were already under way when the freeze started can finish in its first 10 minutes without any of this.

= Can someone keep working while the site is frozen? =

Yes. Tick "Let me keep editing" when you freeze, add the person under "Users who may keep editing" on the Settings tab, or use the `axle_read_only_mode_user_can_bypass` filter.

= Can a site on my network unfreeze itself during a network freeze? =

No. A network freeze overrides the site. Only a network admin can end it, from Network Admin or with `wp axle-read-only-mode off --network`. The site's own freeze is separate: the site is frozen while either one is running.

= What does "Content only" leave open? =

Options, plugins, themes, widgets, templates, user accounts and updates keep working, and update checks keep running. Everything else is treated as content, including a plugin's own screens and forms the plugin does not recognise as settings. Visitor comments, forms and checkouts are content, so they pause too. Sign-ups pause with them.

= Do editors get interrupted when I freeze settings and code only? =

No. Editors, commenters and customers keep working. The "Before you freeze" card says so ("Not affected") when you pick that scope.

= Does the check stop me from freezing? =

No. It only tells you what would be interrupted. If other people have a post open, the freeze button asks first and says how many.

= Does a planned freeze need WP-Cron? =

No. Every request checks the list of plans and starts the first one whose time has passed, so a plan starts on the first request after its time. On a site nobody visits that can be late, and Site Health says so. A cron job that opens the site a minute before the plan is enough.

= What happens to my changes if the freeze starts while I am writing? =

In the block editor they stay in the editor, and a copy waits in your browser. When the freeze ends they are saved, unless someone else changed the post meanwhile: then you choose between your version and the saved one. In the classic editor the form keeps what you typed, and you press Update again when the freeze ends.

= Does Freeze until green need another plugin? =

It needs Axle Smoke Test, which runs the checks. Without it the option is greyed out and every other freeze works as before. The two plugins only talk through two WordPress hooks.

= Can an AI agent freeze or unfreeze the site? =

No. On WordPress 6.9 and later the plugin registers abilities that only read: the freeze status, the planned freezes and the allow-list. Freezing, unfreezing, extending and planning happen in wp-admin or with WP-CLI. During a freeze, abilities from other plugins that write are refused.

= Does it keep what visitors send during a freeze? =

Comments, when you turn on "Save comments from visitors" in Settings, and Contact Form 7 and Gravity Forms entries, when you turn on "Form entries". Both are off until you do. They are posted or sent when the freeze ends. A Gravity Forms form is kept only when it is sent without AJAX and has no password, payment, upload, captcha, post or page field. Other forms are still refused with your message, and a form plugin can keep its own with `axle_read_only_mode_capture_rest` or `axle_read_only_mode_capture_post`, and `axle_read_only_mode_replay_held`. Checkouts cannot be replayed safely by this plugin, so they are listed in the blocked list instead. Entries are kept as they were typed, with the visitor's IP address and browser, for 30 days at most. The WordPress privacy tools export and erase them by email address.

= Does it send email? =

Only if you turn it on, under Tools > Read-Only Mode > Settings. It uses `wp_mail()` and sends at most one email per event per minute. A planned freeze can also email the people who have a post open when its heads-up starts, if you tick that on the plan.

== Screenshots ==

1. The block editor during a freeze.
2. Tools > Read-Only Mode during a freeze, with countdown and blocked attempts.
3. What visitors see when they send a form during a freeze.
4. Tools > Read-Only Mode > Settings, with the allow-list and the email choices.
5. A freeze that ends when the smoke test passes, waiting for the result.
6. Tools > Read-Only Mode > Planned, a weekly freeze with a heads-up.
7. The check before you freeze, listing who has a post open and what is due.

== Changelog ==

= 3.7.0 =
* New: bring held submissions to the new server

= 3.6.1 =
* Fix: check each request in a REST batch during a partial freeze
* Fix: say what a freeze really stops on the screen and in Site Health

= 3.6.0 =
* New: keep Gravity Forms entries sent during a freeze
* Fix: send held form entries as the visitor, not as the person posting

= 3.5.0 =
* New: keep Contact Form 7 entries sent during a freeze
* New: show what changed during each freeze, or that nothing did
* Fix: stop one address filling the held comment list
* Fix: keep held comments as typed, markup included for those who may
* Fix: Post them now posts every batch, Discard all asks first
* Fix: match the PayPal webhook on the saved PayPal order
* Fix: focus Go back when a freeze asks to confirm
* Fix: keep only held comments the site would accept
* Fix: replayed held comments keep the commenter's IP and browser
* Fix: post held comments and email waiters on every site after a network freeze
* Fix: delete expired held comments and replay without the end hook
* Fix: held comments sent at the same moment both survive

= 3.4.0 =
* New: keep visitor comments during a freeze, tell blocked people

= 3.3.0 =
* Fix: hold scheduled tasks from the list a freeze is given, and put none back
* New: let shoppers who are already paying finish when a freeze starts
* Fix: count every blocked attempt and make planned freezes do what they say

= 3.2.1 =
* Fix: open the phone toolbar's Axle menus from the bar's edge
* Fix: match WordPress core layout on every screen size
* Fix: allow searching and filtering admin lists during a freeze

= 3.2.0 =
* Fix: meet WordPress.org guidelines
* Fix: wait for the smoke test's final report before ending a freeze
* New: end a freeze when the smoke test passes
* Fix: write relative times in lower case so they read well mid-sentence
* New: plan freezes with a countdown, keep edits made during a freeze

= 3.1.0 =
* New: check what a freeze would interrupt, and freeze part of the site
* New: freeze a multisite network, allow-list, email and Site Health

= 3.0.0 =
* Changed (breaking change): rename to Axle Read-Only Mode for WordPress.org

= 2.0.1 =
* Fix: refuse abilities that write during a freeze on WordPress 6.9 and 7.0

= 2.0.0 =
* Changed (breaking change): rename to Axle Read-Only Mode for WordPress.org

= 1.3.0 =
* Fix: make the abilities visible to MCP agents, and let the MCP adapter run them during a freeze
* New: add abilities so AI agents can check and control a freeze, and refuse other abilities that write during one

= 1.2.0 =
* New: add filters for the freeze lengths, messages and limits, and actions for each blocked request
* Fix: stop bots from flooding the freeze log, and keep personal data out of it
* Fix: keep editor housekeeping working during a freeze

= 1.1.0 =
* New: list of blocked attempts, so you know which edits to redo after a migration.
* New: history of the last ten freezes.
* New: extend a freeze by 30 minutes or an hour, with a live countdown.
* New: freeze and unfreeze from the admin bar.
* New: custom message for visitors.
* New: `wp axle-read-only-mode extend` and `wp axle-read-only-mode log`.
* Rewritten as PSR-4 classes.

= 1.0.0 =
* First release.
