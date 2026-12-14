# CLAUDE.md

Guidance for Claude Code when working in this repository.

## What this project is

`wp-nag-cleanup` is a single-file WordPress mu-plugin that suppresses promotional
clutter in the WordPress admin notice area and on the dashboard. Read `README.md`
first — the positioning in it is not marketing copy, it is a design constraint.

The deliverable is one file, `headwall-nag-cleanup.php`, that a user drops into
`wp-content/mu-plugins/`. No build step, no Composer, no dependencies.

It is a **fire-and-forget drop-in**. It must work correctly with zero
configuration, and it must never be the reason a site breaks. When a choice
presents itself between more coverage and less risk, take less risk.

`archive/` holds the original README and handoff document from before the design
was simplified. They are superseded. Do not treat them as a specification — the
tier model, the rules-as-data registry, the inspect mode and the report screen
described there were all deliberately dropped as over-engineering.

## The boundary rule — hard constraint

**This project does not defeat, bypass or nullify premium software.**

Every rule must pass this test before it is written:

> Does this notice tell the site owner something true and actionable about the
> state of their site?

If yes, it stays — **even when it is commercial**. A licence notice is operational
information, not a nag: a premium plugin that has stopped receiving security
updates because the licence lapsed is a hosting problem, and hiding that would
make this tool dangerous.

Never suppress, under any circumstances:

- Licence expiry, invalid licence, "activate to receive updates"
- Database schema / data migration prompts
- PHP or WordPress version warnings
- Security advisories, vulnerability notices
- Plugin conflict, missing dependency, or fatal error notices
- Site Health criticals
- Anything emitted by WordPress core

Suppress only content with no operational value: review begging, seasonal sales,
cross-selling other products, newsletter sign-ups, usage-tracking opt-in prompts,
"you have been using this for N days", generic "upgrade to Pro" banners.

When a rule is ambiguous, it does not go in. Precision over coverage — this is a
scalpel, not a filter, and one wrongly suppressed schema-update prompt does more
damage than fifty surviving nags.

If a change would ever require touching the vendor's own settings screens, locked
panels or upgrade tabs, stop. That is out of scope by construction.

## Architecture

**One file, one class.** Rules are hook registrations grouped into named methods
by vendor. There is no registry, no descriptor schema and no dispatcher — if a new
vendor seems to need machinery rather than a hook line in a method, that is a
signal the rule is too clever and probably should not be written.

- Namespace `Headwall_Nag_Cleanup`, constants `HEADWALL_NAG_CLEANUP_*`
- Guard with `defined( 'ABSPATH' ) || die();` — check that spelling, it is easy to
  typo and the failure mode is a silent blank page on every request
- Admin only for the notice and dashboard work. `is_admin_page_request()` gates all of
  it and bails on front end, AJAX, REST and cron
- **One exception, and it is registered unconditionally:** `rest_api_init` fires only on a
  REST request, so it gates itself. `unhook_rest_rendered_promos()` is hooked to it on
  every request, for vendors that render a dashboard surface from a REST route (Rank Math's
  dashboard blog feed — added 1.24.0, working since 1.24.1, confirmed live). Do not put a
  request-shape test in front of it — see below. Do not add a rule there for a vendor that
  has an admin-request route
- Never a blanket `remove_all_actions()` on any notice hook
- Never walk `$wp_filter` removing whatever looks promotional

### There is no line-count cap — decided 11 Sep 2026

**Do not trim this file to hit a line count, and do not propose it.** The file passed
1000 lines at 1.24.0 and that is fine. It is roughly 50% code, 38% comments, 11% blank,
and the comment share is deliberate.

- **The executable content is trivial.** Every rule is a `remove_action()`, an
  `add_filter()` or a `remove_meta_box()`. All of this project's value is knowing *which*
  hook, *which* version, and *which* trap — and that knowledge lives in the comments. A
  file with trivial code and dense knowledge is correctly proportioned at 38% comments
- **The comments are written for a coding agent, not a human reviewer.** That is the
  stated audience for both the comments and `docs/**`. An agent reads the whole file into
  context and pays no navigation cost for length; a human's scroll-and-scan cost, which is
  what a line-count instinct is really measuring, does not apply
- **They cost nothing at runtime.** PHP compiles the file once and opcache serves the
  cached opcodes, so comments are never re-parsed per request. (`opcache.save_comments`
  defaults to On, so docblocks are retained for Reflection — a little shared memory,
  never execution time.)
- **Colocation beats a reference.** Every line moved out to `docs/plugins/` is a line the
  agent must choose to go and read, at the moment it is least likely to. Comments also get
  updated when the code next to them changes; docs rot — the stale "blocked" finding fixed
  in `brainstorm-force.md` on 11 Sep was in a doc, not a comment

What the file is judged on instead: **locality and uniformity** — rules grouped with the
dispatcher that calls them, and every rule the same shape, so an agent pattern-matching off
a neighbour writes a correct new one.

There is **one** sanctioned `$wp_filter` reader — the private method
`find_instance_callback()` — for vendors that register a callback from an object they
immediately discard, leaving `remove_action()` nothing to name. It takes a hook, a class
and a method, matches by `instanceof`, and inspects no content. That is not the banned
pattern, which is removal by appearance. Do not delete it as non-compliant.

`remove_discarded_instance_callback()` is the usual front door to it: find the entry,
remove it. Call the finder directly only when a rule needs the *instance* rather than the
entry — Converter for Media identifies one of six identical `NoticeIntegrator::load_notice`
callbacks via a sibling hook, then names that object's own entry (1.19.0).

It is **one reader, not a licence**. Every use needs its own write-up in
`docs/plugins/`, and the first question is always whether mechanisms 1 to 3 really are
all unavailable — twice now a route was found on a second look that the first pass had
declared impossible. Current uses: WPB Product Slider (1.3.0), Elementor's promotions
module (1.12.0, the conversion banner and both seasonal pointers), ElementsKit's Wpmet
libs (1.13.0), QuadLayers (1.14.0), Converter for Media (1.19.0), WPCode (three
callbacks), WP Mail Bank (1.21.0), BdThemes (1.23.0, the feedback-hub and DCI SDKs across
Element Pack and Ultimate Post Kit), MonsterInsights (1.24.0, the review request) and ExactMetrics (1.36.0, its renamed twin) and UserFeedback Lite (1.50.0, the same vendor's review class again),
Rank Math (1.24.0, the dashboard blog feed), Brainstorm Force's `bsf-analytics`
(1.25.0, the usage-tracking opt-in notice, reached through CartFlows and covering every
BSF plugin on the site) and WPForms Lite (1.25.0, the review request and the admin-footer
rating text) and ShapedPlugin (1.25.0, three callbacks across Product Slider for
WooCommerce — and the one case so far where a singleton **is** available and the reader is
still correct, because calling `instance()` would construct the object and add the hooks).
Code Snippets (1.26.0, the competitor-conversion promotion — and the one case where the
vendor registers the same callback **twice**, so the rule loops the finder rather than
calling it once) and WP Mail SMTP (1.26.0, the review request) and Check & Log Email (1.28.0, the newsletter
pointer and the review request) and 404 to 301 (1.29.0, the review request) and Copy & Delete Posts (1.31.0, Inisev's
shared `Inisev\Subs` review and cross-sell modules, matched by class so sibling Inisev
plugins are covered) and Simple Custom Post Order (1.33.0, the review request; 1.51.1 added the
class renamed in 2.8.9) and Skyboot Custom Icons for Elementor
(1.41.0, the PRO waitlist notice and the review request) and Challan, WebAppick's PDF invoice plugin
(1.43.0, the translation request, the ZATCA and GST Pro banners and the WebAppick Insights opt-in)
and PDF Embedder (1.51.0, the review request). Never add a second reader;
extend this one.

Two habits that have repeatedly avoided needing it:

- **Check method visibility before calling a callback atomic.** If the operational half
  of a mixed dispatcher is public, remove the dispatcher and re-hook that half instead
  (Premium Addons, 1.9.0)
- **Check for a singleton accessor.** `get_instance()` on the vendor's own class is
  common and beats reading `$wp_filter` outright (Forminator, Yoast, CookieYes)
- **Check what is really on the hook.** A discarded outer object often delegates to a
  library singleton that *is* reachable — Essential Blocks discards its `Notices` object,
  but the callback belongs to `CacheBank::get_instance()` (1.15.0)
- **Copy static class names from the source, case included.** PHP class names are
  case-insensitive but `_wp_filter_build_unique_id()` keys a static callback by literal
  string concatenation (`$callback[0] . '::' . $callback[1]`), so `remove_action()` with
  the wrong case removes nothing and looks like success. Easy FancyBox declares
  `easyFancyBox_Admin`, lowercase `e` (1.17.0)

### Double-include guard — verified behaviour, get this right

The file can be loaded from `mu-plugins/`, from a theme, and from inside another
plugin, so it must tolerate being included twice. Tested on PHP 8.5:

- An **unconditional top-level `class`** followed by a `return` guard **does not
  work**. PHP early-binds the class when the include is compiled, so
  `class_exists()` is already true the *first* time the guard runs, the file
  returns, and the plugin silently never boots
- An **unconditional top-level `function`** is fatal on the second include
  (`Cannot redeclare function`) before any guard gets the chance to run

So the guard **wraps** the declarations; it does not precede them, and there are no
top-level functions at all:

```php
if ( ! class_exists( __NAMESPACE__ . '\\Plugin' ) ) {
	class Plugin { /* ... */ }

	global $headwall_nag_cleanup;

	$headwall_nag_cleanup = new Plugin();
	$headwall_nag_cleanup->run();
}
```

Use `__NAMESPACE__ . '\\Plugin'` rather than a hand-written string — a typo in a
literal class name makes the guard silently never match.

The class is instantiated from **outside** itself; there is no static `boot()`. The
`class_exists` wrapper is what makes the second include a no-op, so a further
"already booted" check inside the class would be dead code. Do not reintroduce one.

`global $headwall_nag_cleanup;` is declared explicitly rather than relying on file
scope. `wp-settings.php` includes mu-plugins at global scope, so a bare assignment
would usually work — but a plugin including this file from inside a function would
create a local, and the instance has to stay globally reachable so that
`remove_filter()` can name it.

### The four mechanisms

Rules use one of four mechanisms. Always prefer the earliest one that works.

1. **Vendor opt-out hook** — sanctioned and stable, nearly always
   `add_filter( 'vendor_hook', '__return_false' )`. Registers at file scope
2. **Targeted unhook** — `remove_action()` naming the exact hook, callback and
   priority. Must run *late*
3. **Dashboard widget removal** — `remove_meta_box()` on `wp_dashboard_setup`,
   naming the widget ID. This also prevents the outbound HTTP request the widget
   would have made on render, which is a large part of why the rule exists
4. **Stored-notification removal** — for vendors that bank a notice in an option and
   render it from a shared store, where unhooking the producer only ever governs sites
   that have not been nagged yet. Run before the store's renderer and use the vendor's
   own removal API, naming the notification ID

**Mechanism 4 is the last resort, and it is the only one that writes to another
vendor's data.** Rank Math is the worked example (1.24.0): `remove_by_id()` is its own
dismiss path, so the entry is dropped from `rank_math_notifications` on shutdown and does
not come back. That is irreversible — uninstalling this plugin does not restore it. So:

- Only for IDs read from source and confirmed to carry **nothing** operational
- Name every ID in a constant. Never sweep a store by pattern, type or message text
- Check whether the IDs gate each other before removing one. Rank Math's PRO nag and
  review nag each check for the other, so removing one alone lets the other appear
- Prefer mechanisms 1 to 3 even when they only help sites that are not yet nagging, if
  the store also holds anything operational under the same ID
- **Check whether the producer re-queues.** If it runs again on later requests and only
  skips IDs already in the store, removal is undone the next time it runs. Then the rule
  should use the vendor's *dismiss* path, which leaves the entry stored and blocks the
  re-queue. Enable Media Replace is the worked example (1.39.0): `featureNotice()` runs on
  every Replace screen visit, so EMR001 is `dismiss()`ed, not `removeNoticeByID()`ed

### Load order

This is the main source of bugs. An mu-plugin loads *before* regular plugins, so
`remove_action()` at file scope silently does nothing — the target hook does not
exist yet.

- Mechanism 1 filters: register at file scope
- Mechanism 2 unhooks: `init` or `admin_init`, high priority number, whichever the
  vendor's own registration actually requires
- Mechanism 3: `wp_dashboard_setup` (and `wp_network_dashboard_setup` on
  multisite), late
- Mechanism 4: the store renderer's own hook at `self::EARLY_PRIORITY`, so it runs
  before the renderer, which sits at the default priority. Rank Math renders on
  `all_admin_notices` (the `remove_stored_vendor_notifications()` dispatcher). Enable
  Media Replace renders on `admin_notices`, which core fires *before* `all_admin_notices`,
  so its rule is registered there on its own. Joining the dispatcher would be too late

A rule that "does nothing" is nearly always a phase problem, not a wrong hook name.

**Some vendors build their notice list on `admin_menu`,** which fires before `admin_init`, and
cache it. Unhooking on `admin_init` then succeeds and changes nothing. Use the `init` pass,
`unhook_pre_menu_vendor_notices()`. Popup Maker's menu badge is the worked example (1.61.0).

**Use `self::LATE_PRIORITY`, not `PHP_INT_MAX`.** The priority only has to beat the
vendor's own registration, not be last. `PHP_INT_MAX` looks like the safe choice and is
not: WooCommerce already occupies it on `admin_notices`
(`Loader::inject_after_notices`) and on `in_admin_header`
(`WC_Settings_Payment_Gateways::suppress_admin_notices`). WordPress resolves a tie in
registration order, and an mu-plugin registers *first* — so tying would make us run
**before** the vendor we tied with, which is the opposite of the intent. Observed on a
20-plugin bench: `admin_notices` carries callbacks at 999, 1000 and `PHP_INT_MAX`;
`admin_init` at 999, 1000, 99999 and 999999999. There is no priority that guarantees
being last, so do not chase one.

**Some producers run on `admin_init` themselves.** If a vendor builds its notice from
an `admin_init` callback at the default priority, `LATE_PRIORITY` is too late — it has
already run. Use `self::EARLY_PRIORITY` (1) and remove it before it fires. That pass
exists only for targets on `admin_init` itself; everything else stays late. WPCode is
the worked example.

**Some vendors only register once the screen is known.** `wp-admin/admin.php` fires
`admin_init` at line 180 but calls `set_current_screen()` at line 217. A vendor that
adds its notice from a `current_screen` handler is invisible at `admin_init` — hook
`current_screen` instead. Elementor's conversion banner is the worked example.

Note that `REST_REQUEST` is not defined at mu-plugin load time, so an early bail
cannot test it. `is_admin()` is true during AJAX, so test `wp_doing_ajax()` explicitly.

**`wp_is_json_request()` does not detect a REST request.** It is a *content-negotiation*
test: it looks at the `Accept` and `Content-Type` headers and nothing else. A REST route
fetched by jQuery `$.ajax` without `dataType: 'json'` arrives with `Accept: */*` and, on a
GET, no `Content-Type` — so it returns **false** on a genuine REST request. Rank Math's
dashboard widget is fetched exactly that way, and it silently cost a rule in 1.24.0: the
rule was correct, its registration branch never ran, and the nag stayed on a live site
while every source check said it should be gone (fixed in 1.24.1).

It is still the right tool for *bailing out* of the notice work in `is_admin_page_request()`,
which is a best-effort exclusion. It is the wrong tool for *deciding to act* on a REST
request. For that, hook `rest_api_init` and let WordPress be the gate.

### Debug logging

`HEADWALL_NAG_CLEANUP_DEBUG` — off by default; when on, `error_log()` a line per
suppression. This is the only remaining answer to "why did I never see that
prompt?", so keep it working, but keep it small. It is not a reporting system.

**Log things that happened, not things that were registered.** A line is warranted
when:

- Something was actually removed — an unhooked callback, a removed meta box
- A vendor **is installed** but the target could not be reached, which is the drift
  signal that says a rule needs revisiting

A line is *not* warranted when a mechanism 1 filter is registered, or when the vendor
simply is not installed. Both fire on every admin request of every site regardless of
what is on it, and five unchanging lines per page load bury the one line that records
a real suppression. Mechanism 1 registrations therefore share a single summary line,
and "not installed" branches stay silent.

A mechanism 1 rule cannot report an actual suppression at all: the vendor reads the
filter and `__return_false` is core's callback, not ours. Do not add a wrapper method
per rule just to log — that trades five methods for information the site's plugin list
already gives you.

## Verifying rules against real plugin source

There is a corpus of real plugin releases on this machine:

```
/vault/backups/wordpress/plugins/<slug>/<slug>,<version>.zip
```

~1,477 slugs, multiple versions each. **Read from it; never write to it.** Extract
to a scratch directory. Use it to confirm every hook name, notice ID, widget ID and
meta key before writing a rule — do not guess a filter name and do not trust one
from memory or from a blog post.

Note `grep` in this environment is a `ugrep -I` shim that skips binary files; use
`command grep` when that matters.

Every rule records, in a comment, the plugin version it was verified against, so
drift is detectable when a vendor renames something.

Live sites for testing, the deployment path to the hosting fleet and fleet data are in
the HISP project — see "Project tracking" below. None of it is committed.

### Verifying a rule on the bench

`wp-cli` **cannot** verify these rules. It runs with `is_admin()` false, so the plugin
bails and no filters register. Every check goes over an authenticated admin HTTP request.

Four things have each produced a false reading at least once, and all four cost more than
the rule did:

- **Prove the notice renders before claiming you removed it.** Capture the "before" and
  confirm a non-zero count. A rule that removes something already absent looks identical to
  a rule that works
- **Nags are often time-gated, and a fresh install has not waited.** WP Mail Bank starts its
  review nag 7 days out, Converter for Media 1 and 2 weeks, seasonal banners are gated on
  `gmdate()`. Read the vendor's gate and backdate its option on the bench rather than
  concluding the rule does not fire. `docs/plugins/wp-mail-bank.md` has a worked example
- **Plugin activation redirects.** The request after activating a plugin is often a 302 to
  a setup wizard, so the capture is not the screen you think. Absorb it with
  `curl -L -o /dev/null` first, then capture — and **assert the screen**
  (`grep -c 'id="dashboard-widgets"'`), never trust the URL you asked for
- **Separate capture files and a settle delay after each deploy.** Reusing a filename, or
  reading `tail -1` of a log where two runs concatenate into one Apache line, reads the old
  result back at you

Prefer structural probes to content greps: a meta box `id`, a `data-` attribute the
template emits, `has_action()`. Matching marketing copy breaks on a translation or a
reworded sentence and tells you nothing about the hook.

### The audit trail

Every plugin examined gets a committed document in `docs/plugins/`, whether or not it
produced a rule. A plugin with no nags is a completed result, not a gap.

`/analyse-plugin <slug>` runs the process: extract from the vault into `work/`, work
a fixed search checklist, classify each finding against the boundary rule, write the
document from `docs/plugins/_TEMPLATE.md`. The `## Deliberately left alone` section
is the point of the exercise — it is the evidence the boundary rule was applied.

Rules and their documents change in the same commit.

## Project tracking

This repo is tracked in HISP Projects, project 35. Use the `hisp-projects` skill: read the
bundle at the start of a session, keep items ticked as work lands, and edit planning pages
in HISP rather than in files. The pinned "read first" page holds the test sites, the
deployment path and fleet data. `dev-notes/` is retired.

## Coding style

PHP, matching the wider Headwall house style:

- **Single entry, single exit** where reasonable. One `return` at the bottom of a
  function. A guard clause at the top is fine; a `return` from inside a loop is not
  — set the result, `break`, and return at the end
- Array callbacks (`map`/`filter`/`find`) returning a value are functions, not
  loops, and are fine. A `.forEach()`-style bare `return` to skip an item is a
  `continue` in disguise — write the loop properly
- **No silent exception handling.** No empty `catch`, no `catch { /* ignore */ }`.
  Every `catch` rethrows or logs and leaves a durable trace
- Enumerate no-op branches explicitly with a comment saying why no action is taken,
  rather than letting conditions fall through invisibly
- **Descriptive names, no single-character identifiers**, anywhere, ever
- **Hook callbacks are named methods or named functions. Never closures.**
  Beyond being the house style, this is load-bearing: an anonymous function cannot
  be passed to `remove_filter()`, so a closure makes this plugin's own hooks
  unremovable by anyone debugging a site. WordPress core's `__return_false` /
  `__return_true` / `__return_empty_array` and friends cover nearly every
  mechanism 1 rule; anything more goes in the plugin class as a **public instance
  method**, registered as `[ $this, 'method_name' ]`. That stays removable because
  `$headwall_nag_cleanup` holds the instance globally. Prefer an instance method to a
  static one — the class is instantiated from outside and its work belongs on the
  object, not on the class
- Data-driven output over long strings of concatenation
- Lean on nothing. A dependency must earn its place against the code it saves;
  in this project nothing has earned it

### Comments

**The reader is another coding agent.** Write for something that will edit this file
without having seen the session that produced it, and whose default move on code it does
not understand the constraints of is to "improve" it.

Every method gets a docblock opening with one or two sentences saying what it does, and
closing with the vendor, the version verified against, and the exact
`docs/plugins/<slug>.md` path. Between those, include anything from the three categories
below — and nothing else.

**1. Silent-failure traps.** Anything whose violation produces a no-op that looks like
success. These are the highest-value lines in the file:

```php
// Case matters: _wp_filter_build_unique_id() keys a static callback by literal
// string, so a mismatch here removes nothing and looks like success.
```

**2. "We already checked this, don't retry it."** When an obvious-looking route was
examined and rejected, say so *here*, not only in the doc. `CLAUDE.md` tells an agent to
hunt for a vendor opt-out filter and to check for a singleton accessor — so it will find
`hide_am_notices`, and it will find the `get_instance()` that BdThemes never calls. The
comment is what stops it shipping the bad rule:

```php
// The vendor's own hide_am_notices switch is not used: its settings screen describes
// it as also hiding deprecation and required-configuration notices.
```

**3. "Do not simplify this."** Where correct code looks redundant. Deleting the
explanation invites a refactor that silently breaks the boundary rule:

```php
// Freemius suppresses a notice on any value that is not exactly true, so the
// incoming value is passed straight back for ids we do not claim.
```

What still belongs in `docs/plugins/` and **not** here: bench evidence, before/after
figures, version archaeology, the full mechanism comparison, and anything a reader needs
only when auditing rather than editing.

- No-op branches still get a comment, but a terse one. `// Core widgets stay unless
  the site owner opts in.` not a paragraph on whose call it is
- Length is not the test — category is. A fourteen-line docblock carrying a namespace
  trap and two don't-retry markers is correct. A four-line one restating the doc's
  rationale is not

## Things not to do

- Do not add a settings page. Configuration is constants. A tool that removes admin
  clutter must not add an admin menu entry — this has been decided, do not
  re-propose it
- Do not add an inspect mode, a report screen, or a suppression log beyond the
  debug constant. These were considered and cut. Re-proposing them is re-proposing
  the fragility this rewrite existed to remove
- Do not add a build step, Composer, or split the distributable into multiple files
- Do not add telemetry, update checks, or any outbound network call. This plugin
  never phones home. Removing other people's outbound calls is the point of it
- Do not use blanket suppression as a shortcut for a vendor that is hard to target
- Do not add a rule you have not verified against real plugin source
- Do not trim the distributable to hit a line count, and do not propose it. There is no
  cap — see "There is no line-count cap", decided 11 Sep 2026. The comments are written
  for a coding agent and carry traps and guardrails, not narrative
