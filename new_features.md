# LMS changes

A running log of features, changes and bug fixes made to the LMS (IOMAD /
Moodle and the `local_privacient` plugin). Newest first. Each entry says what
changed, why, the files touched, and anything that must be run to deploy it.

---

## 2026-12-26 — Time spent now counts every attempt of a course package

**Type:** Bug fix. Changes the "time spent" sent to the console.

**Why:** `time_spent::scorm_seconds` turned the list of attempts into a number,
which is always 1. Only the first attempt was read, so a learner who left early
and finished on a second attempt was shown with the first attempt's time only.

**What changed:** `public/local/privacient/classes/time_spent.php` goes through
the attempts the learner really has and adds their times together. Each attempt
starts from zero in Moodle, so nothing is counted twice, and it now matches how
quiz time is counted.

**Deploy:** code only. No version bump and no upgrade. Times already sent to the
console stay as they are; only modules completed from now on are affected.

**Test:** not run in a real LMS yet. Take a SCORM course twice, complete the
second attempt, and check the console shows both times added together.

---

## 2026-12-26 — Fewer repeated reads on quiz pages and after SCORM modules

**Type:** Performance only. Nothing is cached between requests, and no result
shown to a learner or sent to the console changes.

**Why:** two places read the same data more than once within one request.

**What changed:**
- `public/local/privacient/classes/hook_callbacks.php`
  (`quiz_attempt_position`): the question header loaded the whole quiz attempt,
  with every question and step, although `mod/quiz/attempt.php` had just loaded
  it. It now uses the attempt already on the page, and loads one only if that
  is missing or is a different attempt.
- `public/local/privacient/classes/time_spent.php` (`scorm_seconds`): the list
  of attempts was read once per SCO. It is the same for the whole package, so
  it is read once per package.

**Deploy:** code only. No version bump and no upgrade.

**Test:** old and new classes were run side by side with stand-ins for Moodle:
same results in every case. Not yet run in a real LMS. After deploying, open a
quiz with several pages and check the "question x of y" header on each page.

---

## 2026-12-26 — Rebrand: CyberUrge name, icon and default colour

**Type:** Visible text and colours only. No change to sign-in, completion,
web services or stored data.

**Why:** the product is now called CyberUrge. The LMS still showed the old
name in its admin pages, the old browser-tab icon to learners, and teal or sky
blue where a company has no brand colour of its own.

**What changed:**
- `public/local/privacient/lang/en/local_privacient.php`, `db/settings.php`:
  the plugin and its settings page are called "CyberUrge console".
- `public/local/privacient/classes/external/publish_questionnaire.php`: the
  note on new question categories. Existing categories keep the old note.
- `scripts/privacient-ws-setup.php`: display names for the web-service role,
  user, service and token. An installation that already ran it keeps its names.
- `public/local/privacient/pix/favicon.png`: the CyberUrge icon, still
  256 x 256.
- `classes/branding.php` (`DEFAULT_COLOUR`), `classes/hook_callbacks.php`,
  `quiz.php`, `play.php`: CyberUrge navy `#0a1c80` and its tints. A company's
  own colour still wins on the video slate. Right, wrong and warning colours
  are unchanged.
- `version.php`: 1.23.3.

**Kept on purpose:** the component name `local_privacient`, its folder and
functions, the service `privacient_training`, the user `privacient_ws`, the
`X-Privacient-*` headers and the `PrivacientApp` user-agent tag. Other systems
match on them.

**Deploy:** version bump, so run the CLI upgrade
(`php admin/cli/upgrade.php --non-interactive`), then
`php admin/cli/purge_caches.php`. The purge clears the cached icon address,
language strings and per-company branding. Also check the site name, support
name and support email in Site administration: they are database settings and
may still show the old name.

**Test:** the changed files were checked with a PHP parser only. Not run in
Moodle: the local LMS was not running. After the upgrade, open a video, a
questionnaire and a SCORM package as a learner.

---

## 2026-12-09 — Security: SAML sign-in trusts the IdP that signed, not the one the browser picked

**Type:** Security fix (pre-VAPT review, 8 Dec 2026, item #7, High). No change
for learners or the console when each company has its own IdP and signs in
through the portal.

**Why:** `saml_login_complete()` took the company from
`$SESSION->iomadsaml2idp`, which `login.php?idp=` sets from the URL.
SimpleSAMLphp accepts a response from any IdP whose metadata is loaded, whether
unsolicited or answering another IdP's AuthnRequest (it only logs a warning).
So a tenant admin who controls their company's IdP could pick another company
with `?idp=`, assert that company's learner, and be signed in as them. The
metadata loader made it worse:
- Every pasted-XML IdP has the same file hash (`md5('xml')`), and the loader
  fell back to any company's file.
- With no active IdP in scope, it loaded every `*.idp.xml` on disk, orphans
  included.

So one tenant's metadata, declaring another tenant's IdP entity ID with its
own certificate, could verify the assertion. Reproduced locally before the
fix: company C, using its own key and declaring company A's entity ID, picked
B and signed in as B's learner.

**What changed:**
- `public/auth/iomadsaml2/classes/auth.php`:
  - New `resolve_verified_idp()` reads two values from the SP session: the
    issuer SimpleSAMLphp verified (`saml:sp:IdP`), and whose metadata was
    loaded when it did. With one company's metadata loaded, the issuer must be
    that company's active IdP. With every company's loaded, the entity ID must
    belong to exactly one company, active or not, and match exactly.
  - It runs first in `saml_login_complete()`, before any user lookup or
    auto-create. The learner gate then uses that company. The fallbacks to
    `?idp=`, the request token and the session company are gone.
  - Site-level IdPs (company 0) sign no one in.
  - `adminidp` is read from the verifying IdP.
  - New `refuse_saml_login()` clears the SP session, so a retry goes back to
    the IdP instead of replaying the refused assertion. It also writes
    `auth_iomadsaml2: refused SAML login: <reason>` to the PHP error log
    (issuer and company, no email address).
  - New `company_idp_metadata_file()`: a company's own
    `md5(url)_<id>.idp.xml`, with no fallback.
- `public/auth/iomadsaml2/config/config.php`:
  - Each active IdP loads only its own company's file. The glob of every file
    on disk is gone.
  - It publishes the metadata scope (the bound company, or 0) and adds the
    stamp filter last in `authproc.sp`.
- `public/local/privacient/classes/saml_scope_filter.php` (new): a
  SimpleSAMLphp filter that copies the scope into the session's persistent auth
  data while the ACS processes the response. `config.php` requires it by path.
  It is in `local/privacient` because that folder is mounted into the
  container; a new file under `auth/iomadsaml2` would need an image rebuild.

**Behaviour changes:**
- An entity ID registered by two companies (for example two companies on one
  Azure tenant) works through each company's own ACS URL. It is refused at the
  old site-wide ACS URL.
- An IdP whose own metadata file is missing stops working until its SAML
  settings are re-saved in the console.
- A learner with an SP session from before the deploy, but no LMS session, is
  refused once, then signs in normally.

**Deploy:**
1. Before pulling, run the IdP check in `SECURITY_REVIEW_2026-12-08.md`, step
   2.4.
2. `git pull`, then `docker restart lms`. `auth.php` and `config.php` are
   single-file mounts.
3. No upgrade, no cache purge and no image rebuild are needed.
4. Rollback: restore the two files and restart.

**Test:** done locally with real signed responses from three throwaway
companies, two sharing an entity ID. Four legitimate flows work:
- IdP-initiated sign-in at the legacy ACS.
- Sign-in through a company ACS with a shared entity ID.
- SP-initiated sign-in through `login.php`.
- The full `portal_sso.php` hand-off.

Seven cross-tenant, spoofed or shared-entity assertions are refused, both
unsolicited and solicited. After a refusal the next attempt goes back to the
IdP. Fixtures were deleted afterwards. Applied locally: the mounted files are
live in the `lms` container.

Found while testing, not fixed: SimpleSAMLphp's `module.php/saml/sp/saml2-acs.php`
route dies with a PHP fatal (Symfony `ServiceLocator` against Moodle's
`psr/container`). This predates the fix. It only matters for AuthnRequests
sent with no company bound; the portal flow uses the company ACS.

---

## 2026-12-08 — Security: portal sign-in return address; `.env` kept out of the image

**Type:** Security fix (pre-VAPT review, 8 Dec 2026, table 4). No change for
learners or for the console.

**Why:**
- **`portal_sso.php` checked the return address's host but not its path**
  (a Sept item, never fixed). The page sends a signed identity hand-off to the
  return address, so any page on the portal could be named to receive it,
  instead of only the SAML callback.
- **`.env` would be baked into the image.** `COPY . /var/www/html/` copied it
  in, and `.dockerignore` did not exclude it. It is not web-served (the docroot
  is `public/`), but it would sit in every image layer and registry copy.

**What changed:**
- `public/local/privacient/portal_sso.php`: the return address must be
  `<portal origin>[/base path]/api/portal/auth/saml/callback/`, with no query,
  fragment or user info, on top of the existing scheme/host/port match. The
  portal (`app/api/portal/auth/start`) and the plugin's own fallback
  (`saml_sp::frontend_callback_url`) both send exactly that, and the `/frontend`
  base path used in dev is allowed.
- `.dockerignore`: `.env` and `.env.*` (except `.env.example`) excluded.

**Deploy:** nothing to run. `portal_sso.php` is bind-mounted, so the running
container picks it up at once; `.dockerignore` applies to the next image build.
`.env` is still tracked in git (it is already in `.gitignore`); untracking it is
a separate step, see `SECURITY_REVIEW_2026-12-08.md`.

**Test:** sign in through the portal with SAML (learner of a company with an
IdP): it should land on the portal signed in, as before.

---

## 2026-12-08 — Security: Content Hub files, launch-link lifetime, version disclosure

**Type:** Security fix (pre-VAPT review, 8 Dec 2026). No change for learners or
for the console.

**Why:**
- **Content Hub files were readable across companies.** The authenticated-user
  role held `local/privacient:viewcontent`, so any logged-in learner of any
  company could fetch any item through
  `/pluginfile.php/1/local_privacient/content/<id>/<filename>`, and an
  uploaded `.html` item rendered on the LMS origin. Learners never use this
  file area (they play material through course activities, and the portal
  fetches posters through the console's web-service account). Listed as fixed
  on 22 Sep, but the capability was never changed.
- **Launch links still lasted 7 days.** The 22 Sep fix lowered the code's
  fallback to one day, but the setting's one-week default had already been
  written to config at upgrade, so the fallback never applied. The portal
  mints a link when the learner presses Start and redirects at once, so a day
  is ample.
- **Version disclosure.** The docroot served `lib/UPGRADING.md` (exact Moodle
  version), `admin/environment.xml`, about 900 `upgrade.txt`/readme files,
  `behat.yml.dist`, test fixtures and dot-files (a `.DS_Store` sits in
  `public/`). Apache also sent its version and OS in the `Server` header and on
  error pages.

**What changed:**
- `db/access.php`: `viewcontent` is granted to the manager archetype only.
- `db/upgrade.php` (step 2026120801):
  - first grants `viewcontent` explicitly to every role that has
    `managecontent` (the `privacientws` web-service role, managers), so the
    console keeps listing and serving items whatever an older setup gave it;
  - then removes `viewcontent` from the user-archetype roles and the default
    authenticated-user role;
  - lowers a stored `launchttl` that is still the old default (604800) to
    86400. A value an administrator set on purpose is left alone.
- `db/settings.php`: `launchttl` default is now 86400 (one day).
- `docker/apache-lms.conf` and `docker/apache-moodle.conf` (keep in step):
  `ServerTokens Prod`, `ServerSignature Off`, and `RedirectMatch 404` rules for
  Moodle's recommended list of developer files and dot-files. The rules never
  apply to `pluginfile.php`, `draftfile.php`, `tokenpluginfile.php` or
  `file.php` paths (uploaded course files keep their names, e.g.
  `readme.pdf`), nor to `/.well-known/`. Checked against the whole docroot:
  the only web assets they hide are test fixtures, package metadata and the
  SimpleSAMLphp library under `.extlib`, which is served only through
  `/auth/iomadsaml2/sp/`.
- `version.php`: 2026120801, release 1.23.2.

**Deploy:**
1. Version bump: run the CLI upgrade (`php admin/cli/upgrade.php
   --non-interactive`) inside the `lms` container, then purge caches.
2. Apache: `apache-lms.conf` is bind-mounted, `apache-moodle.conf` is baked
   into the image. Run `apachectl configtest` in the container, then restart
   it (the compose mount) or rebuild the image (the baked file).
3. Check: `/lib/UPGRADING.md` and `/admin/environment.xml` answer 404; the
   `Server` header is just `Apache`; a learner opening a Content Hub
   `pluginfile.php` URL gets "access denied"; the console's Content Hub still
   lists items and shows posters; a learner can still start a course from the
   portal.

**Applied locally (2026-12-08):** yes. The CLI upgrade took `local_privacient`
from 2026092403 to 2026120801. Before the upgrade, the plugin manager still
showed the old cached version, while `--is-pending` correctly said an upgrade
was due; the upgrade itself resets that. Verified:
- `viewcontent` left `user`; `manager` and `privacientws` kept it.
- `apachectl configtest` passes and the `Server` header is `Apache`.
- `lib/UPGRADING.md`, `lib/upgrade.txt`, `thirdpartylibs.xml`, `install.xml`,
  Behat files and dot-files return Apache's 404, even though they exist.
- Login-page assets and `theme/yui_combo.php` still load.
- From the console: the Content Hub list, file download and poster
  upload/fetch/remove all work.
- A learner's portal launch link opens the SCORM player, and all 48 files of
  that package load through `pluginfile.php`.

Run it on staging first all the same.

---

## 2026-11-03 — Fix: SCORM time spent missing or short in training results

**Type:** Bug fix

**Why:** A learner who finished a SCORM module in one sitting showed no time
spent in the campaign results. One who left part-way and came back showed only
the first sitting. A package reports its time once per session, when it exits
(`LMSFinish` sends `session_time`, and mod_scorm stores the new
`cmi.core.total_time` / `cmi.total_time` in that same save). Moodle fires no
event for that save. Every event the plugin reported on (the SCO opening,
completion changing) happens while the session is still open, so the time it
read was the total before that session. Locally, course 10 had 427s stored in
Moodle and 201s in the console. Completion was saved at 05:28:56 and the
total time at 05:28:59.

**What changed:**
- New `classes/scorm_session.php`, registered on `\core\hook\after_config`.
  For a `/mod/scorm/datamodel.php` request that posts a total time (only
  `LMSFinish` and its unload beacon do), it registers a shutdown function.
  After the save, that function checks that a new total was stored for the
  signed-in learner and calls `observer::scorm_session_closed()`. The time is
  read from Moodle's tables, never from the request. A session that added no
  time sends nothing.
- `observer::scorm_session_closed()` queues the usual progress callback, using
  Moodle's completion state for the status (`scorm_status()`). The console
  never moves a completed module back, and it only ever raises a stored time.
- A learner who leaves early now has their time reported as soon as they
  leave, not the next time they open the module.
- New `scripts/privacient-scorm-time-backfill.php` re-sends the stored totals
  for learners affected before this fix. It does a dry run by default; pass
  `--run` to queue the reports.

**Files:** `local/privacient/classes/scorm_session.php` (new),
`local/privacient/classes/observer.php`, `local/privacient/db/hooks.php`,
`local/privacient/version.php` (2026092403, 1.23.1),
`scripts/privacient-scorm-time-backfill.php` (new).

**Deploy:** version bump, so run the CLI upgrade (`php admin/cli/upgrade.php
--non-interactive`) so Moodle registers the new hook. The console needs no
change. To correct past results, run the backfill dry run, review it, then run
it with `--run`. A learner whom Moodle shows as complete but the console does
not will be completed by the backfill, and their completion email sent.

---

## 2026-11-03 — Fix: portal SAML sign-in signed in the previous person

**Type:** Bug fix (security)

**Why:** After one learner signed in to the portal with SAML, anyone typing a
colleague's address on the same browser was signed straight in, with no
authentication, even after the first learner signed out of the portal. The
portal sign-out only clears the portal cookie; IOMAD's session (and the
SimpleSAMLphp and IdP sessions behind it) stayed, and `portal_sso.php` vouched
for whoever held that session, whatever address had been typed. Both people
are in one company, so the tenant checks did not catch it.

**What changed:**
- The portal's start route now sends `hint`: an HMAC (shared callback secret)
  of the typed address, so the address itself is never in a URL or log.
- `portal_sso.php` compares the hint with the Moodle user it is about to
  vouch for. On a mismatch it ends the Moodle session and restarts the
  hand-off with `ForceAuthn`, so the IdP prompts instead of reusing its
  session. That happens once per hand-off; a second mismatch goes back to
  the portal, which refuses it. An admin's "Log in as" session is never
  vouched for.
- `auth_iomadsaml2\auth::saml_login()` takes an optional `$forceauthn`. When
  it is set, it calls SimpleSAMLphp `login()` with `ForceAuthn` rather than
  `requireAuth()`, which would hand back the cached SP session.
- `saml_sp::identity_hint()` added; `fail_to_portal()` clears the new session
  keys.
- Portal side: the SAML callback refuses any identity that is not the typed
  address. That is the authoritative check; the LMS change is what lets the
  right person sign in.

**Files:** `local/privacient/portal_sso.php`,
`local/privacient/classes/saml_sp.php`, `auth/iomadsaml2/classes/auth.php`.

**Deploy:** no version bump or upgrade. The portal and LMS can ship in either
order: an old LMS ignores `hint` (the portal still refuses the wrong person),
and an old portal sends no hint (the LMS behaves as before).

---

## 2026-11-01 — SCORM player: a close button instead of the back bar, and no ">" toggle

**Type:** Change

**Why:** The "Back to my training" bar across the top of the SCORM player and
Moodle's ">" TOC toggle under it each took a row of height from the package,
and the toggle only reopens a table of contents we deliberately hide.

**What changed** (learner SCORM pages, `hook_callbacks.php`):
- The bar is gone. In its place a round close (×) button sits in the top
  right corner and goes to the portal (`portalurl`), which is where the
  learner came from: the portal opens training in the same tab. Its tooltip
  and accessible name are the existing "Back to my training" string.
- The button has room of its own rather than covering the package: on screens
  600px and wider the package frame is 48px narrower, leaving a column down
  the right; below 600px the player starts 48px down, leaving a strip across
  the top. In the app there is no button (the app closes the player itself)
  and no room is reserved.
- The ">" toggle is hidden when the package has one launchable SCO (every
  package so far). It stays for a package with several, because with the TOC
  hidden mod_scorm also hides its prev/next buttons and the toggle is the only
  way between SCOs; the window fit allows for its row there.
- Quiz pages keep their back link and header; the intro slate and the video
  player keep their "Back to my training" link.

**Files:** `public/local/privacient/classes/hook_callbacks.php`.

**Deploy:** deploy the plugin; no upgrade needed (code-only, no new strings).

**Tested:** headless Chrome as a learner on a published single-SCO package:
1440×654 and 1280×520 (no bar, no toggle, player from the top of the window,
page = window, button beside the frame without overlapping it), 390×700 (button
in the strip above the frame), the app's user agent (no button, no strip),
and the button lands on the portal.

---

## 2026-11-01 — Fix: SCORM player ran off the bottom of the window

**Type:** Bug fix

**Why:** On a laptop-height window the bottom of a SCORM package was cut off
and the learner had to scroll the page to see the whole module. Three things in
core mod_scorm add up: it sizes the player to the viewport but never below
680px (`mod/scorm/module.js`), puts a 50px margin under it
(`mod/scorm/styles.css`), and with the TOC hidden (`hidetoc=1`, as we publish)
its ">" toggle takes a row of its own while the content under it is still 100%
of the player's height. Measured at 1440×654: a 759px page in a 654px window.

**What changed:** the learner SCORM chrome injected by
`hook_callbacks::scorm_chrome_css()` now removes that margin and sizes the
player to exactly the space left in the window: a small script measures it
and sets the height through a CSS variable, taking off whatever still hangs
below. It refits on resize, when mod_scorm builds the player, and when the
TOC is opened or closed (watched with a MutationObserver: the content wrapping
under the toggle moves it without resizing anything). Below 320px it stops
shrinking and the page scrolls. Until the script runs, mod_scorm's own height
stands. Core mod_scorm is untouched, and so is the ">" toggle: with the TOC
hidden mod_scorm also hides its prev/next buttons, so in a multi-SCO package
the toggle is the only way between SCOs. Learners only; staff see Moodle's
player as before. Applies to every existing SCORM activity, no republishing.

**Files:** `public/local/privacient/classes/hook_callbacks.php`.

**Deploy:** deploy the plugin; no upgrade needed (code-only).

**Tested:** headless Chrome as a learner on a published package, 1440×654
(page 654 = window, was 759), 1440×900 and 1280×520 (page = window, no inner
scrollers), TOC opened and closed (refits 575px ↔ 608px, no overflow either
way); the package fills its frame at each size.

---

## 2026-09-24 — Fix: comics were stored as "Other"

**Type:** Bug fix

**Why:** The console's Content Hub offers a **Comic** type, but the plugin's
`add_content` and `update_content` web-service functions had allow-lists without
`comic`, so every comic uploaded (or re-typed via Edit details) was silently
saved as `other`. Comics showed as "Other" on their cards, and the new
collateral branding (console: `lib/collateral-branding.ts`) could not recognise
them.

**What changed:** `comic` added to the allowed kinds in
`classes/external/add_content.php` (and its parameter description) and
`classes/external/update_content.php`.

**Deploy:** deploy the plugin; no upgrade needed (code-only). Comics uploaded
before this fix are still stored as `other` — change each one's type to
**Comic** with *Edit details* in the Content Hub so it is recognised (and
branded).

---

## 2026-09-24 — Resume videos where the learner left off

**Type:** Feature

**Why:** A team member who watched part of a video and left had to start again
from 0:00 — and, with skipping ahead locked, could not even jump back to where
they had been. Worse, completion was judged per visit (time since *this* page
opened), so a video watched in two sittings could never complete.

**What changed:**

- **Resume.** The player now opens where the learner left off, with the progress
  they had ("Watched 60%") and a note: "Welcome back — picking up where you left
  off, at 0:20. You can rewind at any time." The skip-ahead lock starts at how
  far they really got, so they can move freely within what they have watched.
  Positions under 5 s start from the top. Completed videos open at 0:00,
  unlocked, for review (the saved state is cleared on completion).
- **Progress reports (new `watch.php` + `classes/watch_state.php`).** The player
  reports position and furthest point every 5 s while playing (driven by
  `timeupdate`, so a backgrounded tab still reports), on play/pause, and on
  leaving (`navigator.sendBeacon` on `pagehide`). Stored per learner per video
  as a JSON user preference `local_privacient_resume_<cmid>`. Reports for an
  already-completed video are ignored.
- **Server-measured watching.** `watch_state` credits real playing time on the
  server's clock (only between consecutive "playing" reports ≤ 90 s apart —
  paused time and time away never count), and lets the furthest point advance
  no faster than that time + 3 s slack. A forged "I'm at 30 s" report from a
  learner who never pressed play is capped at 3 s.
- **Completion (`progress.php`)** now requires, across all visits: accumulated
  playing time ≥ threshold × duration × 0.9 (and ≥ `minwatchseconds`), and the
  server-policed furthest point ≥ threshold × duration. It folds in the player's
  final position report first. The old per-visit `watchstart` stamp is gone;
  time-spent (`watchtime`) is now the accumulated real watching time.
- Video durations cached per course module (new MUC definition `videoduration`,
  1 h TTL) so frequent reports don't re-read the file.
- `minwatchseconds` setting description updated. New string `resumefrom`.

**Files:** `public/local/privacient/play.php`, `progress.php`, `watch.php` (new),
`classes/watch_state.php` (new), `classes/video.php`, `db/caches.php`,
`db/settings.php`, `lang/en/local_privacient.php`, `version.php` (2026092402,
release 1.23.0).

**Deploy:** deploy the plugin, then `php admin/cli/upgrade.php --non-interactive`
(registers the new cache definition and string). Note: a learner with a player
page already open from *before* the deploy has no progress reports on record, so
that one sitting will not complete — a reload fixes it.

**Tested (headless Chrome, 35 s MP4, real enrolments):** forged 30 s report capped
to 3 s and forged completion refused; visit 1 watched to 20.4 s and left → saved
`pos 20.4, far 20.4, acc 21`; visit 2 opened at 20.4 s with "Watched 60%" and the
welcome-back note, played on from 0:21 after the intro, lock still held beyond
the saved point (seek to 33 s → 21.5 s), free movement within watched range;
completed after a 22 s second visit (a single sitting needs ≥ 30 s) with state
cleared; reopening showed Completed at 0:00, unlocked.

---

## 2026-09-24 — Intro slate wording: "Training for"

**Type:** Change (copy)

**What changed:** the kicker above the company name on the branded intro slate
now reads **"TRAINING FOR"** instead of "SECURITY TRAINING FOR", on both the
video player (`play.php`) and the SCORM intro page (`scorm.php`) — one shared
string, `introkicker`, now `'Training for'` (shown in capitals by CSS).

**Files:** `public/local/privacient/lang/en/local_privacient.php`;
comments in `classes/branding.php`.

**Deploy:** purge caches so the new string is picked up:
`php admin/cli/purge_caches.php` (or Site administration → Development → Purge
caches). No version bump or upgrade needed.

---

## 2026-09-24 — No fast-forwarding in the video player; branded intro for SCORM

**Type:** Feature + bug fix (learners could skip to the end of a video)

**Why:** Team members could drag the seek bar (or use 2× speed) to reach the end
of a training video. Coverage tracking already refused to *count* unplayed
seconds, but the skipping itself was allowed, and the completion endpoint only
enforced a 10-second minimum — so a crafted POST could still complete a video.
Separately, SCORM courses needed the same company-branded intro videos got.

**What changed:**

- **Player (`play.php`)**
  - Tracks the furthest point reached by real playback (advanced against the
    wall clock, so a throttled background tab still counts). Any seek beyond it
    snaps back there, with a notice: "Skipping ahead is turned off until you
    have watched this video. You can rewind at any time." Rewinding is free.
  - Speeds above 1× are refused (`ratechange`), and Chrome's speed menu is
    removed (`controlsList="nodownload noplaybackrate"`).
  - Once the video is completed — on this visit or an earlier one — the lock
    lifts so learners can scrub freely to review.
- **Server (`progress.php` + new `classes/video.php`)**: a completion is now
  refused unless the player has been open for at least the watch threshold's
  share of the video's *real* running time (less 10% slack) — e.g. ≥ 30 s for a
  35 s video at the 95% threshold. The duration is read from the file itself
  (MP4/MOV `moov`→`mvhd`, header reads only, `moov` found wherever the encoder
  put it), never from the browser. Unknown duration (e.g. WebM) falls back to the
  existing `minwatchseconds` floor. This is what makes skipping pointless even
  with the developer console.
- **SCORM intro (new `scorm.php`)**: `launch.php` now routes SCORM modules here
  instead of straight to `mod/scorm/view.php`. It shows the same branded slate
  (logo, "Security training for <Company>", **Start training**); Start plays the
  logo intro, then continues to `mod/scorm/view.php` (skipview → player). Start
  is a real link, so it works without JavaScript; back/forward cache restores
  the slate cleanly. No branding → redirects straight through (old behaviour).
- **Refactor**: slate markup and CSS moved into `branding::slate_html()` /
  `branding::slate_css()`, shared by `play.php` and `scorm.php`.
- Lang strings: `introstarttraining`, `noskipahead`, `nofasterspeed`.

**Files:** `public/local/privacient/play.php`, `progress.php`, `launch.php`,
`scorm.php` (new), `classes/video.php` (new), `classes/branding.php`,
`lang/en/local_privacient.php`, `version.php` (2026092401, release 1.22.0).

**Deploy:** deploy the plugin, then `php admin/cli/upgrade.php --non-interactive`
(registers the new strings). No console change needed beyond the previous entry.

**Tested (headless Chrome, real published video + SCORM package):** forward seek
3 s → 25 s snapped back to 4 s with the notice; rewind allowed; 2× refused; a
forged `watched=100` POST at 12 s into a 35 s video rejected (`too-fast`) — it
would previously have completed; watching through at normal speed completed at
43 s; scrubbing free after completion. SCORM: launch lands on the branded page,
Start plays the intro, then `mod/scorm/player.php` loads and the package finds
the LMS API. Duration parser: 2.9 s clip → 2.9 s, header patched to 600 s →
600 s, non-video → unknown.

---

## 2026-09-24 — Company-branded intro before training videos

**Type:** Feature

**Why:** Clients want their staff to feel the training was prepared for *their*
company. The video player now opens on a slate with the learner's company logo,
"Security training for <Company>" and a Start button; pressing Start plays a
~2.6 s logo intro in the company's brand colour, then the video.

**What changed:**

- **New `local_privacient\branding`** (`classes/branding.php`). Resolves the
  learner's company for the course (a company they belong to that owns the
  course → any of their companies → the course's company) and fetches its name,
  brand colour and logo from the console **server-to-server**, signed like the
  progress callback (HMAC-SHA256 over `{timestamp}.{body}` with
  `callbacksecret`). Logos never get a public URL, so company ids cannot be
  walked to enumerate customers. Cached per company in a new MUC definition
  (`db/caches.php`, `branding`): 10 min for a good answer, 1 min after a failed
  fetch. Console unreachable → falls back to the IOMAD company name (no logo).
  Colour is validated as strict `#rrggbb`; the logo is accepted only as
  webp/png/jpeg, ≤ 1.5 MB, and re-encoded to clean base64 before inlining.
- **`play.php`**: renders the slate over the player (only when branding
  resolves; any failure is swallowed so the video always plays), plus the intro
  sequence. Playback is "unlocked" inside the Start click (muted play + rewind)
  so Safari/iOS allow the later programmatic `play()`; if a browser still
  refuses, the native controls are uncovered for the learner to press play.
  Coverage tracking ignores the intro window, so progress cannot move before
  real playback. Honours `prefers-reduced-motion` (1.2 s, no animation); hidden
  entirely without JavaScript (`<noscript>`); sized for phones.
- **New optional setting `local_privacient/brandingurl`**. Blank (default) =
  derived from `callbackurl` (`…/training/progress` → `…/training/branding/`),
  so an install that already pushes progress needs no new configuration.
- Lang strings: `cachedef_branding`, `introkicker`, `introstart`, `intrologoalt`.
- Console side (privacient-frontend): new signed endpoint
  `POST /api/internal/training/branding/` returning
  `{ companyName, brandColour, logo: { mimeType, data } | null }`; the logo is
  downscaled to a ≤ 480 px WebP rendition (e.g. 21 KB PNG → 7 KB).

**Files:** `public/local/privacient/classes/branding.php` (new),
`public/local/privacient/db/caches.php` (new), `public/local/privacient/play.php`,
`public/local/privacient/db/settings.php`,
`public/local/privacient/lang/en/local_privacient.php`,
`public/local/privacient/version.php` (2026092400, release 1.21.0);
`privacient-frontend/app/api/internal/training/branding/route.ts` (new).

**Deploy:**

1. Deploy the console first (the endpoint must exist), with
   `TRAINING_CALLBACK_SECRET` set in `.env.local`.
2. Deploy the plugin, then run the upgrade (registers the cache definition):
   `php admin/cli/upgrade.php --non-interactive`.
3. Ensure `local_privacient/callbacksecret` equals the console's
   `TRAINING_CALLBACK_SECRET`, and either `callbackurl` is set (branding URL is
   derived) or set `brandingurl` explicitly — with the trailing slash.
4. A company's logo/colour come from the console's Settings → Branding; changes
   show in the player within 10 minutes (or purge caches).

**Tested:** signed endpoint (401 unsigned/bad signature, 404 unknown company,
200 with logo rendition); branding class (fetch 206 ms, cached ~0 ms, fallbacks);
headless Chrome end to end on a real published video — slate with logo and brand
colour, intro, video playing unmuted afterwards, progress held at 0 % during the
intro, completion still recorded after the intro; no-logo fallback; 390 px phone
layout.

---

## 2026-09-22 — Pre-VAPT security hardening (SAML, launch keys, tenant scoping)

**Type:** Bug fix (security)

**Why:** The pre-VAPT review found a cluster of cross-tenant auth issues.

**What changed:**

- **C1 — cross-tenant SAML login (critical).** `auth/iomadsaml2/classes/auth.php`
  `saml_login_complete()`: removed the username/email fallback (a bare `admin`
  can no longer resolve) and added a fail-closed gate before `complete_user_login`
  that requires the asserted user to be a non-suspended plain learner
  (`managertype=0`) of the company whose IdP issued the assertion — never a site
  admin, manager, or another company's user. New predicate
  `learner::is_company_learner()`. `local/privacient/classes/saml_sp.php`
  `allow_roster_sso()` no longer force-enables site-wide `anyauth`.
- **H1 — account adoption.** `learner::ensure()` now refuses to adopt or flip the
  auth of a pre-existing account that is a site admin/guest, belongs to another
  company, holds a managing role, has a web-service token, or has a
  system/category role. Only genuinely new accounts, or existing plain learners
  of this company, are linked.
- **H2 — launch keys.** `external/enrol_learner.php` and `launch.php` refuse to
  mint or honour a launch key for a site admin, a suspended/`nologin` account, or
  a non-member of the launched course's company; `launchttl` default shortened
  from 7 days to 1.
- **M2 — content web-service scoping.** `delete_content`/`set_poster`/
  `update_content` fail closed on a missing/`-1` tenantid; `publish_content`/
  `publish_questionnaire` take an optional `companyid` and verify a reused course
  belongs to it (the console now always passes it — see
  `privacient-frontend/lib/iomad.ts`).
- **M3 — session cookie.** `lib/classes/session/manager.php` reverted to
  `SameSite=Lax` for the core Moodle session cookie (the app-only `None` branch
  and the SimpleSAMLphp SP cookie are untouched).
- **M5 — company rebinding.** `saml_sp.php` binds `?company=` only on the SP
  endpoints and only when nobody is logged in.
- **Lows:** `progress.php` requires a real player-start before accepting a video
  completion; `play.php`/`quiz.php` add `require_capability` view checks;
  `scripts/privacient-ws-setup.php` gains an opt-in `PRIVACIENT_WS_IP`
  IP-restriction for the web-service token.

**Files:** `public/auth/iomadsaml2/classes/auth.php`,
`public/lib/classes/session/manager.php`,
`public/local/privacient/classes/{learner.php,saml_sp.php}`,
`public/local/privacient/classes/external/{enrol_learner,delete_content,set_poster,update_content,publish_content,publish_questionnaire,set_saml_config}.php`,
`public/local/privacient/{launch.php,play.php,quiz.php,progress.php}`,
`public/scripts/privacient-ws-setup.php` (path: `scripts/`).

**Deploy — IMPORTANT:**
- `auth.php` and `manager.php` are NOT served from the `local/privacient`
  directory mount. `auth.php` is a single-file bind mount and `manager.php` is
  baked into the image. On the local stack they were applied by restarting the
  `lms` container (re-binds `auth.php`) and `docker cp`-ing `manager.php` in.
  **Any other environment must recreate/rebuild the LMS image** for these two
  files to take effect (a plain restart is enough for `auth.php` if it is a
  bind mount there too; `manager.php` needs an image rebuild).
- No DB upgrade needed (code only). `php -l` clean on every changed file.

**Applied locally:** yes — container restarted; LMS home + `delete_learner` WS
verified working; C1 gate confirmed present in the running container.

**Deliberately not done:** `set_saml_config.php` still enables the `iomadsaml2`
auth plugin site-wide (Moodle has no per-company auth-plugin enablement; removing
it would disable SAML for everyone — the membership gate is the real control).
Web-service capability trimming was left (each capability is plausibly used;
removal risks breaking provisioning).

---

## 2026-09-22 — Security fix: team-member delete could remove unrelated accounts

**Type:** Bug fix (security)

**Why:** The pre-VAPT review found that `learner::remove()` deleted any
account that had *no* company link at all. It never checked that the account
belonged to the company making the call. That could reach platform staff with
system roles, IOMAD "view all" operators, or the console's own web-service
account (`privacient-ws@…`), which would break the integration. On the
detach path it also unenrolled from whatever `courseids` the caller sent, even
another company's courses.

**What changed:**

- The function does nothing (`notfound`) unless the account is linked to
  `companyid` as a learner (`managertype = 0`), and `companyid` must be positive.
- The account is deleted only when it isn't privileged or shared. It is kept and
  only detached if it is a site admin or guest, is linked to another company or
  holds a managing role, holds a web-service token, or has any system- or
  category-level role assignment.
- On detach, `courseids` are narrowed to courses that belong to this company
  (`local_iomad_company_courses`).

**Files:** `public/local/privacient/classes/learner.php`: `remove()`, new
`is_privileged_or_shared()`.

**Deploy:** No version bump or upgrade needed (code only). It takes effect on the
next request.

**Applied locally:** yes. Verified: calls for an unlinked email, and with
`companyid=0`, both return `notfound`.

---

## 2026-09-22 — Delete team members from the LMS

**Type:** New feature (also fixes a data-retention gap)

**Why:** Deleting a team member in the ItelliPhish console warned that their
data would be removed "from everywhere, including … the Learning Platform", but
nothing ever reached the LMS. The Moodle account, its course enrolments,
grades and completions all stayed behind.

**What changed:**

- New web-service function `local_privacient_delete_learner(email, companyid, courseids[])`,
  called by the console as part of deleting a team member. It returns one of:
  - `deleted`: the account belonged to this company alone and held no
    managing role, so it was removed with Moodle's `delete_user()`. That also
    drops enrolments, grades, completions and sessions.
  - `detached`: the same email is also a learner in another company, or a
    company manager, or a site admin. The account is kept; the learner is
    unenrolled from the given `courseids` (the courses this company enrolled
    them on) and unlinked from this company. Another customer's data is never
    touched.
  - `notfound`: no LMS account for that email; nothing to do.
- New `learner::remove()` holds that logic, next to the existing
  `learner::ensure()`.
- The function is registered on the console's `privacient_training`
  web service, and on `iomadservice` where an older install used that.

**Files:**

- `public/local/privacient/classes/external/delete_learner.php` (new)
- `public/local/privacient/classes/learner.php`: `remove()`
- `public/local/privacient/db/services.php`: function definition
- `public/local/privacient/db/upgrade.php`: step `2026092201` registers the function on the service
- `public/local/privacient/version.php`: `2026091600` → `2026092201`
- `scripts/privacient-ws-setup.php`: function added to the service's list for new installs

**Deploy:**

```sh
docker exec lms sh -c 'cd /var/www/html && php admin/cli/upgrade.php --non-interactive'
```

Needed together with the console change that calls it
(`privacient-frontend/lib/delete-learner.ts`). Until the upgrade has run, the
console's team-member delete fails at the LMS step and keeps the team member
so the delete can be retried.

**Applied locally:** yes (plugin version 2026092201). Verified with a REST call
for a non-existent email, which returned `notfound`.
