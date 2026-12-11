# Down by Down (downbydown.com): Revised Scope (v3.4)

Date: 2026-10-30, updated same day with the name, the v2 mock and the v3 design pass. Owner: Gene Crawford, Period Three.
Working title was "Play Explorer". Site name is now **Down by Down**, domain **downbydown.com** (purchased 2026-10-30).
Status: **Built 2026-10-30.** Plugin 1.0.0 is in `plugin/down-by-down/` and packaged as `down-by-down-1.0.0.zip`; repo `github.com/genecrawford/downbydown` is public with the nightly Action running and real data committed under `data/`. **Live on downbydown.com** (installed 2026-10-30; Divi 5, plain permalinks, Cloudflare). The design reference is `styleguide/index.html`, which renders with the plugin's own stylesheet; mock v5 in `mockup-v5/` is history.

This document supersedes the architecture parts of `BRIEF.md`. The brief's page descriptions, metric definitions and gotchas still stand and are not repeated here.

---

## 1. What changed since the brief

| Topic | Brief said | Now decided |
|---|---|---|
| How nightly data reaches WordPress | Open ("deploy /data to the plugin folder") | **WordPress pulls from GitHub.** A GitHub Action builds the JSON and commits it to the repo. The plugin's WP-Cron job downloads it nightly. |
| Where data lives on the site | Inside the plugin folder | `wp-content/uploads/down-by-down/` so plugin updates never wipe data |
| Where the build script runs | Unspecified | Only in GitHub Actions. Gene's Mac has no pandas and will not get one. |
| Repo | Unspecified | One public GitHub repo, `genecrawford/downbydown`, holding plugin, tools and data. Public because the site pulls from `raw.githubusercontent.com` without a token. Nothing secret goes in it. |

---

## 2. System overview

```
nflverse (CSV, nightly)
      |
      v
GitHub Action (cron, Sep to Feb, ~5am ET daily)
  python3 tools/build_data.py  ->  data/*.json + data/manifest.json
  git commit + push to main
      |
      v  (HTTPS, public raw URLs)
WordPress plugin WP-Cron job (nightly ~6am site time)
  reads manifest.json, downloads only changed files
  writes to wp-content/uploads/down-by-down/
      |
      v
[down_by_down] shortcode
  hub + matchup: PHP reads JSON, renders HTML (SEO)
  team: JS fetches /uploads/down-by-down/plays/{TEAM}.json
```

The site never needs Python, a database table, or host credentials in GitHub. If GitHub is unreachable one night, the site keeps serving the last good data.

---

## 3. Data contract

### 3.1 Files the Action produces (unchanged from the brief, plus a manifest)

| File | Produced by | Read by |
|---|---|---|
| `data/manifest.json` | new, written at the end of the build | plugin cron |
| `data/teams.json` | build_data.py | PHP, all views |
| `data/metrics.json` | build_data.py | PHP hub + matchup |
| `data/schedule.json` | build_data.py | PHP hub |
| `data/plays/{ABBR}.json` x 32 | build_data.py | JS team explorer |

`manifest.json`:

```json
{
  "season": 2026,
  "week": 9,
  "through_week": 8,
  "built_at": "2026-10-31T09:12:40Z",
  "files": { "teams.json": "sha1...", "metrics.json": "sha1...", "schedule.json": "sha1...", "plays/MIN.json": "sha1...", ... }
}
```

The cron compares hashes and downloads only what changed. On a normal night that is `metrics.json`, `schedule.json`, the manifest, and the plays files for teams that played.

### 3.2 Changes to build_data.py (small, scoped)

- Derive `week` automatically: first week in the schedule that still has an unplayed game. The CLI arg becomes optional.
- Write `manifest.json`.
- Add to `schedule.json` games: `status` (`upcoming`, `final`). No live in-game state; the data is nightly.
- `schedule.json` carries every week of the season, not just the current one, with `current_week` at the top (needed by the Matchups view's week switcher). Still one small file.
- Add to `metrics.json`: `league.passrate` already exists; the team page tile hint "league avg is about 57%" will read it instead of being hard-coded.
- Add `season` to every file.
- Postseason: schedule weeks 19 to 22 are included as "Wild Card", "Divisional", "Conference", "Super Bowl". Play-by-play for those games flows through the same code with no changes.

### 3.3 Season boundaries

| When | Hub shows | Team page shows |
|---|---|---|
| Preseason to Week 1 kickoff | Week 1 schedule with lines; team list with records 0-0 and no ranks | "No plays yet. The season starts Sep X." |
| In season | Current week (rolls over Tuesday morning) | All games to date |
| After Super Bowl until next September | Final week; header says "2026 season, final" | Full season |
| Action off-season | Cron does nothing; nothing changes | unchanged |

---

## 4. WordPress plugin

### 4.1 Identity

- Plugin name: Down by Down. Folder and slug: `down-by-down`. Text domain the same.
- PHP prefix `dbd_`, CSS prefix `.dbd-` (root wrapper `.dbd`), JS global `DBD`.
- Shortcodes: `[down_by_down]` (the app), `[dbd_count games|teams]` (optional numbers for the Divi menu). The brief's `[play_explorer]` is kept as an alias for the app.
- Data folder: `wp-content/uploads/down-by-down/`.
- Requires PHP 8.0, WordPress 6.4. No build step, no Composer, no npm. Plain PHP, CSS and one JS file, same as Gene's other plugins.

### 4.2 Files

```
down-by-down/
  down-by-down.php             header, constants, autoload-by-require, hooks
  includes/
    class-dbd-data.php         reads JSON from uploads, caches in memory per request
    class-dbd-sync.php         WP-Cron job, manifest diff, downloads, admin "Sync now"
    class-dbd-router.php       shortcode, query-arg routing, title/meta/canonical
    class-dbd-metrics.php      edge score, pills, rank colors, number formatting
    class-dbd-takeaways.php    generated matchup takeaways (rules in section 6)
    views/hub.php
    views/team.php             shell only; JS fills it
    views/matchup.php
    admin/settings.php         one settings page under Settings
  assets/
    dbd.css                    all three views, scoped under .dbd
    team-explorer.js           port of mockup/team.html script, team-agnostic
  uninstall.php                removes options and the uploads folder
```

### 4.2a How the page is framed (decided 2026-10-30, revised same day: Divi owns the frame, light only)

- **The left sidebar is built in Divi by Gene**, the normal way: a Theme Builder layout with a full-width section and a two-column row; the left column holds an Image module (color logo), a Menu module on a WordPress menu, and a Text module for the season note. The plugin never renders or styles the sidebar.
- **`[down_by_down]`** renders the right side only: the top bar (breadcrumb and "Updated" stamp) and the view the URL asks for. No sidebar, no theme toggle.
- **Light theme only.** The chalk-paper palette from the v5 light mode is the one theme. The Light/Dark toggle and the `data-theme` machinery are out. The dark mock stays as a reference for density and hierarchy, not color.
- **What the plugin gives the Divi sidebar:** a body class per view (`dbd-view-hub`, `dbd-view-team`, `dbd-view-game`, `dbd-view-matchups`, `dbd-view-teams`) so a current-item style is one CSS rule, and two optional shortcodes, `[dbd_count games]` and `[dbd_count teams]`, for the small numbers next to menu items.
- **Divi sidebar spec** (so it matches the app): column width 232px, sticky; background `#f4f1ea`; right border 1px `rgba(22,30,54,.12)`; group labels Barlow Condensed 600 10px, uppercase, letter-spacing .18em, color `#6b6f78`; items IBM Plex Sans 500 14px, color `#3b4255`, current item `#121417` on `#f6f3ec` with a 6px red dot; foot note Plex 11px `#6b6f78` with a Barlow Condensed label. These are the v5 light tokens; the plugin's stylesheet publishes them as CSS variables too.
- **Cost accepted:** Divi's own CSS and JS load on the app page. The plugin's stylesheet opens with a reset block under `.dbd` so Divi's global rules do not reach into the app.
- The plugin still registers a standalone full-page template (no theme header, no sidebar) as an option for non-Divi installs; not used on downbydown.com.

### 4.3 Routing

One page carries `[down_by_down]`. On downbydown.com that page is the home page, so the URLs below are from the root. Query args pick the view:

| URL | View |
|---|---|
| `/` | Hub |
| `/?team=MIN` | Team explorer |
| `/?game=2026_09_MIN_DET` | Matchup, away offense vs home defense by default |
| `/?game=2026_09_MIN_DET&side=home` | Matchup flipped: home offense vs away defense |
| `/?view=matchups` | All weeks' slates with a week switcher (added 2026-10-30; in the mock the sidebar's Matchups link points at one game as a placeholder) |
| `/?view=matchups&week=5` | A past or future week's slate; played games link to recaps |
| `/?view=teams` | Team picker: the 32-team standings table on its own page; remembers the last team viewed (added 2026-10-30; the mock's Play explorer link points at the Vikings as a placeholder) |

Unknown team or game: 404-style notice inside the page plus a link back to the hub, HTTP 200 (WordPress already resolved the page). Pretty URLs (`/team/min/`, `/game/2026_09_MIN_DET/`) are a later polish item, not phase 1.

Each view sets: document title, meta description, canonical URL, Open Graph title and description. OG images come later (brief, polish step 6).

### 4.4 Assets

- CSS and JS enqueue only when the shortcode is on the page.
- Fonts: Tourney 800 (page titles), Barlow Condensed 500/600/700 (section heads, labels, numbers), IBM Plex Sans 400/500/600 (body), IBM Plex Mono 400/500 (play text, team view only). One Google Fonts link, loaded only on the app page. If Gene prefers no third-party fonts for privacy, swap to self-hosted woff2 inside `assets/fonts/` at build time; no scope change either way.
- Team JSON is requested with `?v={hash}` from the manifest so browsers cache it until the data changes.

### 4.5 Settings page (Settings > Down by Down)

- Data source URL (default: the raw GitHub URL of `data/` on `main`).
- Last sync: time, result, files changed.
- "Sync now" button.
- Current data: season, week, through_week, built_at.
- Sync token (for the GitHub Action's push call) and the endpoint URL to paste into the Action.
- Nothing else.

### 4.6 Sync job

- Scheduled daily via WP-Cron on activation; runs on first activation immediately.
- Downloads the manifest, diffs hashes against the local manifest, downloads changed files to a temp name, validates JSON, then renames into place. A bad download never replaces a good file.
- Logs the last 20 runs in an option for the settings page.
- If WP-Cron is disabled on the host (common on managed hosts), the settings page says so and shows the `wp cron event run dbd_sync` command or the real-cron URL.

### 4.7 What the theme sees

The shortcode returns one `<div class="dbd">`. All styles are nested under `.dbd` with explicit font, color and box-sizing resets so Divi or any theme cannot leak into it. The mock's `wpbar` (still branded "Play Explorer") and `mockbar` are mock-only and are not part of the plugin; the site's own header and footer wrap the app.

---

## 5. Views: what the mock shows, and what becomes dynamic

### 5.1 Hub (`mockup/index.html`)

Approved as drawn. Dynamic in production:

- Week header from `schedule.json`. Postseason weeks use round names.
- Game card states: `Final` with scores and "Recap" label; upcoming with kickoff in the viewer's local time (JS converts; PHP renders ET as the fallback text) and "View matchup".
- Spread shown as `HOME -X`; a pick'em shows `PK`. Missing line shows nothing.
- Team records from `plays/{ABBR}.json` games, ranks from `metrics.json` (`rank.off[T].epa`, `rank.def[T].epa`). Green top 10, red bottom 10.
- Before Week 1, the teams section shows names only.

### 5.2 Team explorer (`mockup/team.html`)

Approved as drawn. Everything that says "MIN", "Minnesota" or "Vikings" becomes a value from `teams.json`:

- Title, intro sentence (season, weeks played, bye week), drive chart end-zone label ("MIN GOAL" becomes `{ABBR} GOAL`), yard-line text (`MIN 35` becomes `{ABBR} 35`), footer date from `built_at`.
- Tile hint "league avg is about 57%" reads `league.passrate`.
- Known bug from the brief (auto vs clicked play note) is fixed in the port.
- The explorer is one JS file taking `{team, dataUrl}` from a localized config. It builds its own DOM inside the shell, so the PHP view is a few lines.

### 5.3 Matchup (`mockup/matchup.html`)

Approved as drawn, with one addition and one change:

- Addition: a flip link under the title, "See Lions offense vs Vikings defense", pointing at `&side=home` (or back). The mock shows only one side.
- Change: the four takeaway cards are generated (section 6), so their copy will be plainer than the hand-written mock. The mock copy is the quality bar for tone, not a template.
- Zone heatmap intensity: cell color mixes the hot or cold color at `min(100, |epa| / 0.8 * 100)` percent. Cells with fewer than 5 throws are shown gray with the count, no EPA.

---

## 6. Generated takeaways (rules)

Inputs for a matchup: offense team O, defense team D, `metrics.json`.

**Candidate metrics** and their sentence templates. `{ov}` offense value, `{or}` offense rank, `{dv}` defense allowed value, `{dr}` defense rank, `{lg}` league average. Ranks print as ordinals ("3rd", "28th").

| Key | Group | Template |
|---|---|---|
| epa | overall | "{O} averages {ov} EPA per play ({or}). {D} allows {dv} ({dr}). League average is {lg}." |
| sr | overall | "{O} succeeds on {ov} of plays ({or}) against a defense that allows {dv} ({dr})." |
| expl | overall | "{O} creates explosive plays on {ov} of snaps ({or}). {D} gives them up at {dv} ({dr})." |
| pass_epa | passing | "{O} gains {ov} EPA per dropback ({or}). {D} allows {dv} ({dr})." |
| sack | passing | "{O} takes a sack on {ov} of dropbacks ({or}). {D} gets home on {dv} ({dr})." |
| run_epa | running | "{O}'s run game is {or} in EPA per carry ({ov}). {D} allows {dv} ({dr})." |
| third | money | "{O} converts {ov} of third downs ({or}). {D} allows {dv} ({dr})." |
| rz_td | money | "{O} scores a touchdown on {ov} of red zone trips ({or}). {D} allows {dv} ({dr})." |
| WR_yds_pg, TE_yds_pg, RB_yds_pg | position | "{D} gives up {dv} yards a game to {pos}s ({dr}), against a league average of {lg}. {O}'s {pos}s produce {ov} ({or})." |

**Scoring.** For each candidate, `score = ((33 - or)/32 + dr/32) / 2`, the same formula as the edge pill. No inversion is needed: `build_data.py` already ranks every metric so that 1 is best for that side (fewest sacks taken for offense, most sacks made for defense).

**Card selection**

1. **Biggest edge**: highest score among passing, running, money and position groups. Heading from a per-metric heading table ("Tight ends should eat", "Deep shots are there", "Third downs favor {O}", and so on).
2. **Watch out**: lowest score among the same set. Same heading table, "watch out" variants.
3. **Opportunity**: the pass zone where D's EPA allowed is highest with at least 10 throws. Sentence: "{D} is worst against {zone} throws, allowing {dv} EPA per attempt. {O} sends {share} of throws there." If O's share in that zone is under 10%, add "That is a small part of their offense so far."
4. **Wash**: the overall-group metric whose score is closest to 0.50 (skipping any metric already used). Sentence from its template with the lead "Call this one even."

**Guards**

- Fewer than 3 games for either team: the cards show "Early season: small samples" as a subtitle and ranks still print.
- Before Week 1: no cards; the page shows the schedule line and "Numbers appear after Week 1."
- Never two cards on the same metric. If a tie, prefer the metric with the larger gap between offense and defense rank.

The brief's threshold table for the pill (0.68 edge, 0.56 lean, 0.44 lean other way, 0.32 edge other way) is unchanged.

---

## 7. Mock v2 (drawn 2026-10-30, in `mockup-v2/`)

Open `mockup-v2/index.html` in a browser. The approved v1 mock in `mockup/` is untouched. v2 re-skins everything to the neutral rule, brands it Down by Down, and fills the six gaps:

| Gap | Where to see it | Status |
|---|---|---|
| 1. Matchup flipped side + flip link | `matchup.html?game=2026_08_MIN_DET&side=home` | Drawn. Lions-offense numbers are placeholders (banner says so) |
| 2. Neutral re-skin + second team | `team.html?team=MIN`, then the "Switch team" picker in the mock bar | Drawn. Any team works; teams without a play file show Vikings plays under their labels, with a banner |
| 3. Hub mid-week with byes | `index.html` | Drawn. Thursday final, Sunday and Monday upcoming, four bye teams tagged |
| 4. Empty and early states | `team.html?team=MIN&state=pre`, `matchup.html?...&state=early`, `index.html?state=pre` | Drawn |
| 5. Phone width | Any page at 375px | Checked. No horizontal page scroll. The drive chart scrolls sideways inside its card (560px minimum); a stacked phone layout for it is a later polish item |
| 6. About | Bottom of `index.html` | Decided: a short About section on the hub itself, rendered by the plugin. No separate page |

What v2 also proves beyond the gaps:

- **Generated takeaways work.** `matchup.html` builds the four cards from the numbers with the section 6 rules, not from hand-written copy. On the real Vikings vs Lions numbers it lands on the same four stories the hand-written v1 told (tight ends, deep middle, sack rate, EPA wash).
- **Contrast guard** runs in JS on both pages and is simple enough to port to PHP as is.
- **Kickoff times** convert to the viewer's local time in the browser; the mock stores Eastern times, production should store UTC in `schedule.json`.
- **Dark mode removed.** v1 had a dark theme; v2 is light only, per the house rule.
- The known v1 bug (auto vs clicked play note) is fixed in the v2 explorer.

Data shortcuts in the mock that production replaces: `data/teams.js` carries records and ranks lifted from the v1 hub; `data/MIN.js` is the v1 play set; placeholder numbers for any matchup other than Vikings offense vs Lions defense; the pre-season Week 1 schedule is invented.

### Mock v3: design push (drawn 2026-10-30, in `mockup-v3/`)

Gene asked to push the visual design. Direction chosen: broadcast board with editorial restraint. v3 is v2's pages and behavior with a new stylesheet and three markup changes. v2 stays for comparison.

- **Field green becomes the site's second color.** It was already the color of every chart. The site bar and footer are deep green, and the hub hero and matchup header sit in a full-width green band with faint yard lines and a hash-mark rule near the bottom. Active UI states (pressed filters, tab underline, links, selected game) now use this green instead of the ink. Team color still appears only where section 7 allows.
- **Type scale pushed.** Hero headline up to 92px, matchup title up to 84px, section heads 32px with a green bar, tile numbers 40px, game-card scores 30px, abbreviations 24px. A small green uppercase kicker sits above every page title (season, week, record, venue).
- **Scoreboard details.** Hero stat strip (games this week, finals, byes, snaps charted). Final game cards get a green FINAL tag and a chalk-paper tint. Day groups get a ruled label. Filters sit in their own card. Play description gets a green rule. Tooltip is dark.
- **Motion.** Cards and containers rise in over 0.45 seconds on first paint only, staggered slightly. Tiles and charts that re-render on filter changes do not re-animate. Respects reduced-motion.
- **Matchup title** on phones stacks offense and defense on separate lines with their team-color underlines.
- The "snaps charted" hero number is invented in the mock; production computes it from the play files.
- **Logo (2026-10-30):** `logo/dxd-logo.svg`, a flaming football with a black stencil DOWNxDOWN wordmark and red x (navy #161e36, red #cb2026, black #231f20). It sits in a white site bar at 40px tall (32px on phones) in its real colors; the black wordmark does not read on the green band, so the bar is no longer green. The green band below the bar is unchanged. A knockout (white) version for the dark footer is a nice-to-have.
- **Headline face trials (Gene's suggestions, 2026-10-30), page titles only** (hub hero, matchup title, team title); Barlow Condensed stays for section heads, labels, tile numbers and scores, IBM Plex Sans body. First Archivo Black (wide, sizes dropped to 72/60/52px, tight tracking). Then Tourney at weight 900 (narrower, angular; sizes 86/72/62px, slight positive tracking). **Decided (Gene, 2026-10-30): Tourney, weight 800, uppercase, page titles only.** Never on section heads, numbers or body. Three Google Fonts families total; candidates for self-hosting at Build.

Rule change from this pass: the site accent for active states is field green, not the ink. Section 7's table of where team color may appear is unchanged.

### Mock v5: box score meets nfelo (hub only, 2026-10-30)

Gene liked the v4 direction and asked for an even mix with nfeloapp.com/live. What nfelo brings: a dark product shell with a left sidebar nav and grouped tiny-caps labels, a top bar with breadcrumb and "last updated", bordered panels with small radii and a label row, a horizontal scoreboard strip with Final/Upcoming badges and a highlighted selected card, monospace tabular numbers, dense rows, one accent color. What v4 keeps: the brand palette (navy becomes the dark base instead of neutral black, red is the single accent, chalk for the light theme), Tourney page title with the red "field.", Barlow Condensed labels, team color bars instead of logos, the slate as a ruled table, standings with rank bars, Game of the Week module, ghost yard numerals.

- **Dark by default, light available** in the mock. Superseded 2026-10-30: production is light only (see 4.2a).
- **Logo:** a white knockout version (`assets/dxd-logo-knockout.svg`: wordmark white, ball chalk, flame red) for the dark sidebar; the original on light.
- **Sidebar** becomes a top strip on phones. Nav: This week (Slate, Teams with counts), Explore (Matchups, Play explorer, About).
- Panel radius 6px (between v4's square corners and nfelo's 8 to 10px). Borders are hairline white at 9% on dark.
- In production the sidebar is part of the plugin's page shell, so the theme's own header sits above it or is hidden on the app page.

**v5 approved by Gene ("This is it") and carried to all three pages, 2026-10-30.**

- **Matchup (v5):** title with team-color underlines and an offense/defense segmented switch; "The game" panel; takeaways as a numbered 01 to 04 strip with vertical rules inside one panel; head to head with a diverging bar per row (center is even, fill grows toward the side the edge favors, in that team's accent color, length is the edge score's distance from 0.50); zone grids in a side panel. Mock placeholder and early-season banners are panels with a red rule.
- **Team explorer (v5):** title with the team color underlining the nickname and a snaps badge; the game picker is a scrolling strip of cards; filters sit in a toolbar panel as red-pill segmented controls; stat tiles with Tourney numbers; the chart panel has pill tabs in its header; a right rail with Play detail (badge says Best by EPA or Clicked) and Who gets the ball.
- **Mock controls** (team switcher, pre-season, early-season) live in the top bar in small mono text.

**Interactions from transitions.dev (added 2026-10-30, Gene asked).** Patterns pasted from the transitions-dev library into `mockup-v5/transitions.css`, themed through our tokens:

| Pattern | Where |
|---|---|
| Tabs sliding (16) | explorer chart tabs; every filter segmented control (the red pill slides between Down, Play type, Field zone, Formation options; Reset slides them home) |
| Number pop-in (02) | stat tile values re-enter digit by digit when a filter changes a value; unchanged tiles stay still |
| Text states swap (04) | Play detail badge (Best by EPA / Clicked) and the Light/Dark toggle label |
| Texts reveal (18) | kicker, title and subtitle on all three pages; the four takeaway cards stagger in on the matchup |
| Avatar group hover (11) | hub scoreboard strip only, softened (2px lift, 1.015 scale, gentle return). Removed from the explorer game picker 2026-10-30: Gene found it too much on a row of toggles |
| Panel reveal (07) | switching explorer tabs slides the new view in with a cross-blur |
| Tooltip (17) | the play tooltip uses its delayed fade-and-scale in and instant out (timing tokens only; position stays JS-driven) |

All patterns keep their reduced-motion guards. A settle class makes everything visible after 1.4 seconds in case a throttled tab never runs the transitions. Not used: modal, dropdown, success check, shake, skeleton, shimmer. Skeleton reveal is the natural fit for the team page's data fetch in production.

**Index views mocked (2026-10-30):** `mockup-v5/matchups.html` (every week on a sliding week switcher, current week dotted red, the slate panel re-renders in place, URL carries `?week=`; weeks other than 8 are generated placeholders around the real Vikings results and say so) and `mockup-v5/teams.html` (Pick a team: a "pick up where you left off" box for the last team viewed, then the two conference standings panels with whole rows clickable). Sidebar Matchups and Play explorer now point at these. `data/schedule.js` carries weeks 1 to 9 with `current_week`.

**Team marks (2026-10-30, Gene wants stronger team identity without league logos).** `mockup-v5/marks.html` is a design sheet of four mark systems generated from each team's two colors plus its abbreviation in Tourney: Jersey tile (square, sleeve stripe), Pennant (flag with hoist stripe), Chevron plate, Monogram ring. All 32 per system, each at 16/24/32/48px, and an in-context block (strip card, standings rows, matchup title, game picker, team title). Text color inside a mark: the second color if it reads 3:1 on the first, else white, else near-black. Rationale: four teams share the same navy and three are black, so marks must carry the abbreviation. The second colors in the mock are hand-entered approximations; production uses nflverse `team_color2`. **Decided: Jersey tile (Gene, 2026-10-30).** Applied across v5: strip cards (24px), slate rows (28px), standings rows (24px), Game of the Week and The game boxes (34px), explorer title (52px) and game picker (22px), matchup title pair (44px) and head-to-head column heads (18px), team picker's last-viewed box (40px). The mark replaces the team-color left bar wherever it sits; the bar remains nowhere a mark is present. **Pennant as the hero mark (Gene, 2026-10-30):** the explorer title (48px tall), the matchup title pair (40px), and the team picker's last-viewed box (40px) use the pennant instead of the tile; everywhere else stays tile. Implementation: one generator, `data/marks.js` in the mock, inline SVG with no image files; production has the same function in PHP for server views and in JS for the explorer. Section 7's team-color table gains a row: the jersey tile is now the primary carrier of team identity, and tile tops and the drive chart end zone keep the color accent.

### Mock v4: the box score (hub only so far, 2026-10-30)

Gene's verdict on v3: it still reads as a first-prompt template (rounded cards in even grids, kicker-stripe-headline-lede hero, pills, soft shadows, a palette the brand did not give us). v4 is a redesign of the hub against a concept, built as the test before the other pages follow.

**Concept: the box score.**

- **Brand palette.** Chalk paper background, navy (#161e36) for dark surfaces, red (#cb2026) only for emphasis and labels, black ink. These come from the logo. Field green appears only inside charts.
- **Flat and ruled.** No cards, no shadows, square corners. Hairline rules and whitespace carry the structure. Dense where the data is, airy where the words are.
- **Football idioms.** A navy "bottom line" ticker of the week's scores under the hero. The slate is a table of game rows, not tiles. Teams are two conference standings tables with rank bars (green top 10, red bottom 10, navy middle). Tourney numerals for scores.
- **Asymmetry.** Split hero: the statement on the left in Tourney with "field." in red, a navy Game of the Week module on the right with both teams, ranks, line, one generated sentence and a CTA.
- **One decoration only.** Ghost yard numerals at very large size behind the hero, 4.5% opacity.
- Logo at 46px in a white bar with a 4px navy rule. Nav: Slate, Teams, About.

Game of the Week in production: the matchup with the highest "biggest edge" score that week, with that card's sentence as the blurb. Section heads carry a red sub-label (game count, rank note).

If Gene approves the direction, the matchup and team pages get the same treatment: matchup head-to-head as diverging bars around the league average instead of edge pills, takeaways as a numbered strip with rules instead of boxes, the team page's drive chart as the first thing under the title with filters as a toolbar.

### Decided: neutral palette, team color as accent (Gene, 2026-10-30)

The brief's rule stands. One look across all 32 teams. The Vikings mock is re-skinned to this rule before any second-team mock is drawn.

**Site palette (all views).** The mock's neutral base stays: light background, white cards, dark ink, muted gray text, hairline borders. Active UI states (pressed filter buttons, the selected tab underline, links, the selected game card border) use a single site accent, not the team color. Site accent: field green as of the v3 pass (was the dark ink in v2), so the UI never fights a team color. Semantic colors stay as they are: green good, red bad, plus the field green and the play-type colors on the charts.

**Where team color appears, and only there**

| Element | Color |
|---|---|
| Header stripe | team c1 (60%) + c2 (40%), as the mock draws it today |
| Summary tile top border | team c1 |
| Hub game card chip bar and team list left bar | team c1, as the mock draws it today |
| Drive chart: the team's own end zone tint | team c1 at 35% over the field |
| Matchup header: offense team name and defense team name | each team's c1, as the mock does with purple and blue |
| Matchup head-to-head column headers | each team's c1 |

**Never in team color:** body text, buttons, tab states, links, pills, rank badges, chart marks for plays. The explorer's purple pass color becomes a fixed site color (same for every team) so a pass is always the same color on every team page.

**Contrast guard.** If a team's c1 fails 3:1 against the card surface (black, very dark navy, white, light gray secondaries), use c2 for the tile tops and chart tint; if both fail, fall back to the site ink. Computed once in PHP from `teams.json`, passed to the JS as two CSS variables, `--dbd-team` and `--dbd-team-2`. No per-team override table to maintain.

---

## 8. Phase plan for when Gene says Build

One pass, in this order, delivered as a versioned zip plus the repo.

1. Repo setup (narrated, step by step, Gene says go first): `git init` in the project folder, public repo `genecrawford/downbydown`, `.gitignore`, folder layout, first push.
2. GitHub Action: nightly workflow, first manual run to produce `data/` so the plugin has something to show.
3. Plugin scaffold, router, settings page, sync job.
4. Hub view.
5. Team explorer port.
6. Matchup view and takeaways.
7. Static PHP checks, browser check of the explorer against real data, zip `down-by-down-1.0.0.zip`.

Out of this pass: pretty URLs, OG images, ptit or Kernl auto-update wiring.

---

## 9. Still out of scope

Unchanged from the brief: accounts, paid tiers, betting picks or affiliate links, college football, player pages, team logos. Added: live in-game data (nightly only), historical seasons (2026 only; a season switcher is a possible later feature), defense play explorer (the team page is offense only).

---

## 10. Hosting checklist for the site that will run it

- PHP 8.0 or newer, WordPress 6.4 or newer.
- Outbound HTTPS to `raw.githubusercontent.com` allowed.
- `wp-content/uploads` writable (standard).
- WP-Cron running, or a real cron hitting `wp-cron.php` daily.
- Roughly 3 MB of disk for data.
- downbydown.com pointed at the site; the app page is the home page.
- Any host. Nothing here is Kinsta- or WP Engine-specific.

---

## 11. Name and domain (added 2026-10-30)

`nflplayexplorer.com` was available but rejected: "NFL" in the site name reads as affiliation, which the no-logos decision was meant to avoid, and a descriptive name is weak branding.

.com availability checked against the Verisign whois server on 2026-10-30 (90 candidates). Shortlist, all unregistered at check time:

| Domain | Why it works |
|---|---|
| downbydown.com | Football-native phrase, says exactly how granular the site is, short, easy to say |
| drivebydrive.com | Same rhythm; the drive chart is the hero view |
| drawnplays.com / playsdrawn.com | Literal version of the tagline "every snap, drawn on the field" |
| chalkplays.com | Chalkboard-diagram feel, short. Note: "chalk" is also betting slang for the favorite |
| eachsnap.com | Shortest option; "every snap" is taken |
| playdrawn.com, drawntheplay.com, sketchtheplay.com | Backups in the "drawn" family |
| chartthedrive.com, chalkthedrive.com, thedrivechart.com | Backups in the "drive" family |

Also open: playmapped.com, drivemapped.com, fieldcharted.com, yardsdrawn.com, snapcharted.com, offthechalkboard.com, chalkedplaybook.com, playsonfield.com, playbyplaymap.com.

**Decided: downbydown.com, purchased by Gene on 2026-10-30.** Site name "Down by Down". Plugin slug, prefixes, shortcode and repo name updated throughout this document to match. Tagline stays "every snap, drawn on the field". The Desktop project folder is `~/Desktop/downbydown_com/` (renamed by Gene 2026-10-30).

---

## 12. Backlog (post-launch)

- **Top-level admin menu** (Gene, 2026-10-30): move Settings › Down by Down to its own entry in the WordPress admin sidebar, with the pennant or tile as its icon. Queued for the next plugin build.
- Skeleton reveal (transitions.dev 14) while a team's play file loads.
- Pretty URLs (`/team/min/`, `/game/…/`), Open Graph images per matchup.
- Knockout logo and a dark footer are no longer needed (light only).

---

## 13. Tendencies charts (mocked 2026-10-30, `mockup-v5/charts.html`)

**Status: built into the plugin as 1.1.0 (2026-10-30), and as of 1.1.1 the explorer has no tabs at all: Drive chart, Pass & run map, Situations and Tendencies stack on the page with a sticky detail rail (Gene: the tabs were hiding the data).** Chartist 1.3 is bundled in `assets/vendor/` (no CDN). Every chart follows the explorer filters and redraws on every filter change (there is nothing hidden to defer for). Build-side additions: each play row carries `pos` (ball handler's roster position, from nflverse rosters) and `metrics.json` carries `league.tend` (pass rate per down-and-distance bucket, per down for shotgun and under center, per quarter for leading, tied and trailing). Chart 1 shows a red tick per bar at the league rate for that exact spot instead of one dashed line; chart 5 tints each cell against the league rate for that same quarter and state. Until the next nightly build the charts fall back to the overall league pass rate and infer backs from carries.

Gene asked what the data could do with charts (Chartist) and offense tendency mapping. The mock is a proposed fourth explorer tab, drawn from the real Vikings play file with Chartist 1.3 (SVG, CSS-styled, matches the site). Five views:

1. **Pass rate by down and distance.** Horizontal bars per bucket with the league's overall pass rate as a dashed reference and the play count on each bar. Readout names the most pass-happy and most run-heavy buckets among those with 10+ plays.
2. **Shotgun vs under center by down.** Paired bars of pass rate per formation.
3. **Cumulative EPA across the season.** One stepped area line over every snap, vertical rules at game starts, readout with best and worst game.
4. **Who gets the ball, and how deep.** Scatter of targets (x) against average depth of target (y) per receiver, dot size by targets, colored by position. Needs receiver position in the play file; the mock hard-codes a map.
5. **Pass rate by quarter and game state.** A heat grid, blue above league pass rate, amber below, small samples grayed.

Production notes: Chartist bundled locally in the plugin (no CDN); charts computed client side from the play file the explorer already loads; the per-bucket league pass rates and receiver positions should come from the nightly build (`league_tendencies` in metrics.json, `pos` column in plays). Matchup overlays (offense tendency vs what the defense allows) need defense tendencies in the build and are a second step.

## 14. Player layer (scoped and mocked 2026-10-30, `mockup-v5/players.html` + `player.html`)

**Status: built as 1.2.0 (2026-10-30), PR against main.** Everything in this section except the matchup "players to watch" strip, which stays queued as 1.2.x. FTN flags shipped in the build already (they were cheap), so the Intel rail shows play action, contested catches and blitz lines as soon as the first build with the FTN file runs.

Gene: "I'd like to move towards getting to individual player level stats and intel too." Players first, nfelo model layer after it as its own version. The mock runs on the real Vikings roster, weekly stats, snap counts, injury report, depth chart and play file through Week 8.

### What it is

- **Players index** at `?view=players` (optionally `&team=MIN`, `&pos=WR`, `&q=jeff`). Team picker (the generated tiles), position segmented control, search. One row per skill player who has taken an offensive snap: jersey tile with number, name, depth-chart slot, position, snap share bar, targets, receptions, carries, yards, TD, EPA, latest injury status. Click a row to open the player.
- **Player page** at `?player=<gsis_id>`. Hero: jersey tile (number in team colors, no headshots, same rule as logos), name with the team underline, kicker with position, number and season count, one line of bio (age, height, weight, college, draft slot), depth-chart slot, snap share, and the injury pill. Pennant link back to the team's offense.
- **Tiles** that change with position group. Receivers: targets, receptions, yards, TD, target share, aDOT, EPA per target, YAC per catch. Backs: carries, rush yards, rush TD, targets, touches per game, EPA per touch, explosive plays, snap share. Quarterbacks: attempts, completion with CPOE, yards, TD/INT, EPA per dropback, sacks, rushing, snap share.
- **Where the ball finds him.** Receivers and quarterbacks get the target map (air yards by side of field) plus depth bands with the caught share. Backs whose carries outnumber targets get the run-gap chart instead. Dots carry the play text on hover.
- **Game log.** Week by week with the result, snap share and the position's stat line, season totals in the footer. Drops and broken tackles from PFR ride along.
- **When he gets it.** Touches by down, quarter and game score, each with his share of the team's touches in that spot, yards per touch and EPA. Red zone row included.
- **Intel rail.** Depth chart slot and package, injury report line, red zone touches and TDs, third-down touches and conversion rate, explosive plays, drops, broken tackles, passer rating when targeted (or CPOE and sack rate for a QB). Best plays by EPA. Teammates by share of the ball, each a link.
- **Links in.** Every name in the explorer's Who gets the ball table and in the game-page takeaways becomes a link. Matchup pages get a "players to watch" strip (top three by touches each side) in a later slice.

### Data (all nflverse, all free, all weekly)

| Need | File | Notes |
|---|---|---|
| Bio, number, position, draft | `rosters/roster_2026.csv` (weekly rows, take the latest week) | `gsis_id` is the key everywhere |
| Weekly stat lines | `stats_player/stats_player_week_2026.csv` | receiving, rushing, passing, target share, air yards share, EPA, CPOE |
| Snap share | `snap_counts/snap_counts_2026.csv` | keyed by PFR name; join on name + team |
| Drops, broken tackles, rating when targeted | `pfr_advstats/advstats_week_rec_2026.csv` | PFR name key |
| Injury report | `injuries/injuries_2026.csv` | latest week per team; `report_status` or `practice_status` |
| Depth chart | `depth_charts/depth_charts_2026.csv` | 68 MB; latest `dt` per team, offensive packages only |
| Play-level intel | `ftn_charting/ftn_charting_2026.csv` | play action, screen, RPO, motion, pressure, contested and created catches, drops; joins on `nflverse_play_id` |

Not available: Next Gen Stats (separation, cushion, RYOE) have no 2026 files on nflverse. Leave the slot in the design, add them if they appear.

### Build changes (`tools/build_data.py`)

1. Play rows gain `pid` (the ball handler's `gsis_id`) next to `pl`. Pages key on id; names stay for display. Fixes two players sharing a short name.
2. New `players/{TEAM}.json` per team: roster rows for QB, RB, FB, WR, TE with any snap or stat, each with weekly lines, snap share by week, PFR extras by week, injury line, depth slot. About 20 to 40 KB per team.
3. New `players/index.json`: one row per player league-wide (id, name, team, pos, number, snap share, touches, yards, TD, EPA, status) for the index page and search. About 300 KB; served once, cached.
4. FTN join adds per-play flags to the play rows (`pa`, `scr`, `rpo`, `mot`, `prs`, `cont`, `drop`) when the FTN row exists. Also unlocks team tendencies by play action and screen rate later.
5. Manifest and sync pick the new files up unchanged.

### Plugin (`1.2.0`)

- Router: `view=players` and `player=<id>` routes, body classes `dbd-view-players` / `dbd-view-player`, breadcrumb `DOWN X DOWN › players › Name`.
- Views: `players.php` (server-rendered table from `players/index.json`, filters in JS), `player.php` (server-rendered hero, tiles and game log for crawlers; the map, situations and intel fill in from the play file and the team player file in JS, reusing the explorer's field drawing).
- Sitemap: every player page, `changefreq weekly`. JSON-LD `Person` with `athlete` role and the team.
- Sidebar: Gene adds a Players item under Explore; the plugin exposes `dbd-view-players` for the current state.
- Marks: `DBD_Marks::jersey($abbr, $number, $size)` and `dbdJersey()` in JS, the player version of the tile.

### Versions

- **1.2.0** player layer as above (index, page, links in, build changes 1 to 3 and 5).
- **1.2.x** FTN intel flags on plays and the "players to watch" strip on matchups.
- **1.3.0** nfelo model layer (§15, to be scoped): model line and win probability on matchups, unit-strength grid, power rank on team pages. Needs greerreNFL's OK to republish.

### Open calls for Gene

- Positions covered: offense skill only (QB, RB, FB, WR, TE), or add defenders from the tackle and coverage columns later? Mock is offense only.
- Index default: the visitor's last team (as the explorer remembers) or a league-wide top-touches list?

## 15. Player grades (scoped and mocked 2026-10-30, `mockup-v5/player.html`)

**Status: built as 1.3.0 (2026-10-30), PR stacked on 1.2.2.** Server-rendered bars, ranks and all three game log tables; the view switch is the only JS.

Gene asked what else the player data could do, with nfelo's QB page as the bar. Ten ideas were tabled; this is the first slice: the three pieces that make every player page feel complete and that share one calculation. The mock runs on the real league: every qualifying player's 2026 weekly stats and PFR extras through Week 8.

### 15.1 Where he ranks (percentile bars)

A panel under the stat tiles. One row per metric: label with a sub-label, a league bar with his marker on it (right is better, dashed median), his value, and the percentile as an ordinal in green above the 75th, red below the 25th. Eight metrics per position group, each against every qualifying player at that group league-wide:

| Group | Qualifier | Metrics (lower is better where marked) |
|---|---|---|
| Receivers (WR, TE) | 15+ targets | target share, depth of target, YAC per reception, catch rate, EPA per target, first downs per target, drop rate (low), yards per game |
| Backs (RB, FB) | 30+ touches | yards per carry, rush EPA per carry, EPA per target (5+ targets), broken tackles per touch, explosive rate (10+ run, 20+ catch per touch), touches per game, receiving share of touches, yards per touch |
| Quarterbacks | 50+ attempts | EPA per dropback, CPOE, sack rate (low), yards per attempt, TD rate, INT rate (low), depth of target, rush EPA per game |

Percentile = (players below + half of ties) / n, flipped for lower-is-better. Rank = 1 + players strictly better. Header names the pool: "among 136 receivers and tight ends with 15+ targets". Grades move every week as the pool changes, by design.

### 15.2 Season stats with league rank

Rail panel, above Intel. Totals first (targets, receptions, yards, TD, or the back and QB equivalents), then every graded rate with "7th of 136" beside it; top 10 percent of the pool in green. Same numbers as the bars, so nothing disagrees with itself.

### 15.3 Game log views

A Default / Advanced / Traditional segmented control in the game log header (the sliding pill). Columns per group:

- Receivers: Default = Snap, Tgt, Rec, Yds, TD, EPA. Advanced = target share, air yards share, aDOT, YAC, EPA per target, first downs, drops. Traditional = Rec, Yds, Y/R, TD, 20+.
- Backs: Default = Snap, Car, Yds, TD, Tgt, Rec, EPA. Advanced = YPC, EPA per carry, EPA per target, 10+ runs, broken tackles, snap. Traditional = Car, Yds, YPC, TD, Rec, Rec yds.
- Quarterbacks: Default = Snap, Cmp/Att, Yds, TD, INT, EPA. Advanced = EPA per dropback, CPOE, aDOT, sacks, sack rate, rush EPA. Traditional = Cmp, Att, Pct, Yds, Y/A, TD, INT, passer rating (computed from the four components).

Every view keeps the week and opponent columns, the totals footer, and the sortable headings.

### Build

- New `players/league.json`: for each group, the sorted value list per metric plus the qualifier and n. About 20 KB. Built from the same season totals the index uses; the per-player metric values are added to each player's record in `players/{TEAM}.json` so PHP never recomputes them.
- Percentile and rank are computed in PHP at render time from the sorted lists (binary search), so the bars and the table are server-rendered and crawlable. The game log views are a JS column switch over data already in the page.

### Plugin (`1.3.0`)

- `player.php`: the Where he ranks panel after the tiles, Season stats at the top of the rail, the view switch on the game log. `DBD_Grades` helper: `pctile($group, $metric, $value)`, `rank(...)`, `defs($group)`.
- Players index gets one more sortable column later (the group's headline grade) once the pool math is in the index build; not in this slice.
- The nfelo model layer moves to `1.4.0`.

### Not in this slice (from the ten)

Compare, playstyle text, trend lines, QB to receiver connection, opponent context, weekly movers, career tab, share card, this-week panel. Compare is next, since it reuses everything on this page.

## 16. Player roadmap (agreed 2026-10-30)

Gene: "make the 10 things the next roadmap and build this first slice." Benchmark is nfelo's QB page; our edge is every position, every play on the field, and the charting. Order is the build order unless Gene reshuffles.

| # | Slice | Version | What it is | Data it needs |
|---|---|---|---|---|
| 1 | **Player grades** (§15) | 1.3.0 | League percentile bars, season stats with rank, game log views | `players/league.json` from the build, metrics per player record |
| 2 | **Compare** | 1.3.x | Two or three players of one position side by side: percentile bars overlaid, field maps stacked, game logs aligned by week. Route `?compare=id,id` | Nothing new; reuses the player page pieces |
| 3 | **QB to receiver connection** | 1.3.x | QB page: targets by receiver with catch rate, aDOT, EPA per throw, the field map colored by receiver. Receiver page: his line by passer | `pid` and `qb` on play rows (shipped) |
| 4 | **Opponent context** | 1.3.x | Each game log row names the defense faced and its rank against his position; a strength-of-schedule line | Team defense metrics (shipped) joined by week |
| 4b | **Design cleanup** (added 2026-10-31) | 1.3.x | Gene: "There are A LOT of tables and things on these pages and a lot of them have scroll bars and horizontal bars; look at the layouts and lose any horizontal bars where we can by rearranging things." A layout pass over the team, player and compare pages: audit every `dbd-tw` wrapper at desktop, tablet and phone widths, then widen the main column, drop or fold columns, stack panels, or move tables out of the rail so nothing scrolls sideways except where a wide table has no other honest form. Scope and mock first | Nothing new |
| 5 | **Trend lines** (§21) | 1.3.7 | Four small charts at the top of Week by week: usage, yards, efficiency and a role metric, week by week with a three-game rolling line over the league's middle half, plus a generated read | Per-game league quartiles for those metrics from the build |
| 6 | **Weekly movers** (§22) | 1.3.8 | Players index: who moved in the last full week, three boards (snap share, target share, EPA) of climbers and fallers against each player's own season, plus new faces | `players/movers.json` from the build, computed from the weekly lines already shipped |
| 7 | **Playstyle fingerprint** (§23) | 1.3.9 | Top of How he's used: eight usage traits per position as league-percentile bars, trait tags, and a generated read of how he is used (depth, screens, middle of the field, YAC, third down, red zone, motion, play action, formation) | `fp` per player and per-group `fp` pools from the build, computed from the play rows |
| 8 | **Career** (§24) | 1.3.10 | A Career band on the player page: season-by-season table back to his rookie year with a totals row, a yards-per-season chart with this season's pace, career highs and a read; play-level views stay current season | `data/career/{year}.json` season aggregates cached once per past year from `stats_player_week_{year}`, assembled into `players/career/{TEAM}.json` |
| 9 | **Share card** (§26) | 1.3.12 | A 1200×630 PNG per player (hero, season line, grade bars, team accent) rendered by PHP GD on first request and cached; the player page's og:image, plus a Share button that downloads or shares it | Nothing new from the build; bundled fonts; GD with FreeType on the host |
| 10 | **This week** (§25) | 1.3.11 | A strip under the hero tiles: his next game (kickoff, line, total), the defense's rank at his position and what it allows, his line against that tier this season and the last meeting, his status, and a one-line read | Schedule and team defense metrics (shipped); nothing new |

The nfelo model layer (§13 backlog, greerreNFL's OK needed) is 1.4.0 and runs independent of this list.

## 17. Compare (scoped and mocked 2026-10-31, `mockup-v5/compare.html`)

**Status: built as 1.3.1 (2026-10-31).** All three ways in plus "Players like him" (the three qualified players nearest in usage per game) on every player page.

**Graphics addendum, built as 1.3.2 (2026-10-31, mocked in `mockup-v5/compare-graphics.html`):** Gene took all seven candidates. Percentile radar and floor-and-ceiling strip (boom at or above the pool's 75th percentile game week, dud at or below the 25th; `league.json` now carries those quartiles per group) render in PHP; where-he-wins heat grid, targets on one field, depth butterfly (first two slots), the cumulative race and grouped weekly bars draw in `compare.js` (Chartist for the two charts). Page order: who, ranks, shape and heat, per-player maps, one field and butterfly, race and grouped weeks, floor and ceiling, aligned log, season table.

Roadmap slice 2 (§16). Two or three players of one position group side by side. The mock runs on the real Vikings play file, player file and the league pool; the build searches every team.

### What it is

- **Route** `?compare=id,id[,id]`. Same position group only (receivers and tight ends, backs, quarterbacks); the page refuses a mixed set with a one-line note and keeps the first player. Up to three. The URL is the share link and updates as slots change.
- **Who.** Three slots with a color each (navy, red, amber; never team colors, since teammates would collide). A filled slot shows the jersey tile or photo, name, position, team and whether he is graded. An empty slot is a search box over the league index, filtered to the group. Remove is a small ✕. A **Compare** button on every player page opens the compare with that player in slot one; a second click from another player page fills slot two (the tray lives in `localStorage`).
- **Where they rank.** The same eight metrics as the player page (§15), one league bar per metric with two or three markers in slot colors, then a value column per player with his percentile underneath. The best value in each row is marked green, honoring lower-is-better.
- **Where the ball finds them.** The field maps side by side on one shared air-yard scale so depth reads across. Backs get carries by gap, quarterbacks every throw.
- **Week by week.** One table aligned on league weeks, so byes and missed games show as gaps. A metric switch (receivers: yards, targets, receptions, EPA, snap share; backs and quarterbacks: their equivalents). The best value each week is marked green; a totals row at the foot.
- **Season stats side by side**, each number with its league rank, best in each row green.

### Data and rendering

- Player files per team (`players/{TEAM}.json`) already carry everything the rank rows, the aligned log and the season table need, and the league pool is `players/league.json`. PHP renders those three sections from up to three team files, so the page is crawlable.
- The field maps need each player's team play file; `compare.js` fetches the distinct files (one request per team, two or three at most) and draws on a shared scale. The maps are the only JS-dependent section.
- The index page gains nothing new; the search in the empty slot reuses `players/index.json` inline.
- SEO: canonical on the sorted ids, `noindex,follow` (combinatorial pages are not worth indexing), a `Person` list in JSON-LD is skipped.

### Plugin (`1.3.1`)

- Router: `compare` param, validated ids, group check, body class `dbd-view-compare`. `compare.php` view, `compare.js`, styles under `dbd-cmp*`.
- Player page: a Compare button in the hero's right column under the pennant link.
- Marks: slot colors as CSS variables on the page, not per team.

### Not in this slice

Comparing across seasons, comparing a player to a league average line in the log, and comparing defenses. Three players is the ceiling for the layout to hold at 1000 px.

## 18. The connection: QB to receiver (scoped and mocked 2026-10-31, `mockup-v5/player.html`)

Roadmap slice 3 (§16). One new panel on the player page, between the field map and the game log, that reads two ways depending on who the page is about. The mock runs on the real Vikings play file, where Murray and Wentz have both thrown this season, so both readings are live: Murray's page (`player.html?id=00-0035228`) and Hockenson's (`?id=00-0035229`).

### What it is

**On a quarterback's page: "The connection · who he throws to."**

- **Table of receivers**, one row per player he has targeted, sorted by targets, every header sortable: receiver (color swatch, jersey tile, name linking to his page, position), targets, share of his throws (number plus an inline bar in the receiver's color), receptions, catch rate, yards, aDOT, YAC per reception, touchdowns, third-down targets with conversions, red-zone targets with touchdowns, EPA per target (green or red). An "All throws" footer row. Throws with no intended receiver (throwaways, batted balls) are counted in the takeaway line, not in the table.
- **Takeaway line** in the takeaways voice, generated from the table: first read (most targets, with share, catch rate and EPA a throw), who draws the deep ball (highest aDOT among receivers with five or more targets), the most efficient pairing (best EPA a throw, five-plus targets), the third-down favorite (three or more third-down targets), and the no-receiver count.
- **Where each receiver gets it.** The target field map with dots colored by receiver: the top six receivers get a fixed six-color palette, everyone else grey. Outcome moves to shape: filled dot is a catch, hollow is an incompletion, a red ring is an interception, a white ring a touchdown. Lane headers keep the completions and rate per third of the field. Under it, a chip per receiver with his target count; click a chip (or his table row) to isolate his targets on the map, in the weekly stack and in the table; click again to clear.
- **How he spreads it, week by week.** One stacked column per league week, segments in receiver colors, height is targets, total on top; a bye is a dashed baseline and weeks not yet played are blank. Hover a segment for that receiver's week: targets, catches, yards, EPA.
- **By depth.** A grid of receivers (top six plus "others") by depth band (behind the line, short, medium, deep): targets in the cell with catch rate underneath, shaded by target count.

**On every other player's page: "The connection · his line by passer."**

- **Table of passers**, one row per quarterback who has targeted him: passer (swatch, tile, name), targets, share of that passer's throws that went to him, receptions, catch rate, yards, aDOT, YAC per reception, touchdowns, EPA per target, passer rating when targeting him. Under each passer a muted **"to everyone else"** row with the same columns for that passer's other throws, so the chemistry reads as a delta on the same line.
- **Takeaway line**: each passer to him versus to everyone else (catch rate and EPA a target), and his share of each passer's throws when there are two.
- **Who threw it where**: his target map with dots colored by passer, same shapes and chips as the QB side. **Targets by week, by passer**: the stacked columns, which is where a quarterback change shows up. **By depth** by passer.
- A player with no targets this season (a back who has only carried) does not get the panel.

Colors are a fixed palette of six (blue, gold, red, green, violet, orange) plus grey, assigned by target rank, never team colors, so the swatch in the table, the dot on the field, the segment in the stack and the chip all agree. Takeaway thresholds (five targets, three third-down targets) are constants in one place.

### Data and rendering

- Nothing new from the build. Every number comes from the play rows already shipped: `qb` is the passer, `pid` the targeted receiver on `comp`, `inc` and `int` plays; sacks and scrambles are excluded. Names, numbers, positions and the link come from the team player file, with the row's `pl` short name as the fallback for a receiver who is not in it.
- Rendered by `player.js` from the play file it already fetches for the field map, so the panel costs no extra request; PHP emits the panel shell with a skeleton. A player with games on two teams uses the same per-team files the map already pulls.
- Passer rating when targeted is the standard formula over the targets in question (completions, yards, touchdowns, interceptions per target). Catch rate is receptions over targets. aDOT averages only plays with an air-yards value.
- Tooltips use the shared `[data-tip]` rich tooltip; the table uses the generic `dbd-sortable` sorter with a numeric read of each cell.
- Reduced motion: the isolate toggle swaps opacity with no transition.

## 19. Opponent context (scoped and mocked 2026-10-31, `mockup-v5/player.html`)

Roadmap slice 4 (§16). Two additions to the player page, both from data already shipped: the metrics file carries every defense's EPA allowed per target to wide receivers, tight ends and backs, per designed carry and per dropback, with league ranks (`rank.def[TEAM].WR_epa` and friends), and the schedule file carries the full eighteen weeks with results. Mocked on Jefferson (`?id=00-0036322`), Aaron Jones (`?id=00-0033293`) and Murray (`?id=00-0035228`).

### What it is

**The defense's rank in the game log.** A **Defense** column after Opponent in all three game-log views: a chip reading "4th vs WR" for the defense faced that week, ranked against his position. Wide receivers use EPA allowed per target to WRs, tight ends the TE figure, backs EPA allowed per designed carry ("vs the run"), quarterbacks EPA allowed per dropback ("vs the pass"). Rank 1 is the toughest. Chips are tiered: 1 to 10 navy (tough), 11 to 22 plain, 23 to 32 green (soft). The tooltip gives the defense's number, the league average and the ordinal. The column sorts by rank. Ranks are season to date, the same number the team pages show, not the rank as of that week.

**"Who he's faced" panel**, under the game log:

- **Takeaway line.** Where his slate ranks: the average rank of the defenses he has played against his position, placed among all 32 teams' played slates ("the 1st-toughest slate vs WR: his opponents rank 8.4 of 32 on average, league middle 16.0"), then what is ahead: how many of the remaining opponents are top-10 and bottom-10 against his position, and who is next.
- **The slate.** Eighteen league weeks in two rows of nine. Each cell is the opponent, the defense's rank against his position, and the tier color; played weeks are solid, weeks still to play are dashed, the current week has a red outline, a bye is dotted, and a game his team played without him carries a small DNP mark.
- **His line by defense faced.** Three rows (top-10, middle, bottom-10 defenses) with games, usage per game (targets, touches or attempts), yards per game and EPA per target, touch or dropback, plus an all-games row. Yards are receiving for receivers, scrimmage for backs, passing for quarterbacks.
- **Yards against the rank of the defense.** A scatter of his games, x from 1 (toughest) to 32 (softest), y his yards that week, dots in tier colors labeled with the opponent, a dashed line at his average. Under it a one-line read from the correlation: climbs with softer defenses (r above 0.4), better against the good ones (below minus 0.4), or "barely moves with the opponent; it has traveled". Fewer than four games says so instead.

### Data and rendering

- No build changes. Defense numbers and ranks come from `metrics.json`; opponents and what is ahead from `schedule.json`; his weekly line from the player file. The league comparison of slates uses every team's played games from the schedule, so it exists for all 32 teams at once.
- PHP renders the Defense column and the whole panel: `DBD_Data::rank('def', $opp, $key)` and `DBD_Data::metrics()` are already loaded for the page; the schedule is one more cached read. The scatter is inline SVG from PHP; no JS beyond the shared tooltip.
- The position key is one function of position (WR, TE, RB and FB, QB) kept with the grade group logic so the game log, the panel and future slices (this-week panel) agree.
- Tier thresholds (10 and 22) and the correlation thresholds (0.4) are constants in one place.

## 20. Design cleanup: losing the horizontal scrollbars (audited and scoped 2026-10-31, mock in `mockup-v5/player.html`, `players.html`)

**Status: built as 1.3.6 (2026-10-31).**

Roadmap row 4b. Gene: "There are A LOT of tables and things on these pages and a lot of them have scroll bars and horizontal bars; look at the layouts and try to lose any horizontal bars where we can by rearranging things."

### The frame we actually have

Measured on the live site (1.3.5) inside Gene's Divi layout. The sidebar column eats 231px until Divi stacks it, so the app's width is smaller than the viewport suggests:

| Viewport | App width | Player page main column | Rail |
|---|---|---|---|
| 1440 | 1193 | 751 | 360 |
| 1024 | 777 | 716 (rail stacks under) | 716 |
| 768 | 753 | 705 | 705 |
| 375 | 375 | 341 | 341 |

### Inventory: every wrapper that scrolls sideways

Width needed is the table's natural width; available is the wrapper's. Bars appear wherever needed exceeds available.

| Page | What scrolls | Needs | Available by viewport (1440 / 1024 / 768 / 375) | Why |
|---|---|---|---|---|
| Player | **The connection** table (12 cols QB, 11 cols others) | 1175 / 1010 | 749 / 714 / 705 / 341 | Sits in the 751px main column next to the rail; even full width (1129) is 46px short at 1440 |
| Player | **Game log** (9 to 10 cols) | 839 / 873 | 749 / 714 / 705 / 341 | Same column; Defense chip added 90px in 1.3.5 |
| Player | **Teammates** (5 cols) in the rail | 494 | 347 / fits / fits / 341 | Rail is 360px; five mono columns plus tiles |
| Player | **His line by defense faced**, situations tables | 461, 442 | fits / fits / fits / 341 | Phone only |
| Players index | The roster table (11 cols) | 1092 | fits / 714 / 705 / 341 | Status, Team and Pos columns are text-wide |
| Team explorer | **Who gets the ball** (7 cols) | 564 | 358 / fits / fits / 341 | Lives in one half of a two-column grid at 1440 |
| Team explorer | Game picker strip (`.dbd-gstrip`) | 962 | fits / 716 / 707 / 343 | A single row of game buttons |
| Team explorer | Drive chart SVG | 560 | fits / fits / fits / 321 | Fixed minimum width |
| Game page | Head to head (5 cols) | 678 | 626 / fits / fits / 341 | Two-column grid |
| Hub | This week's games strip (`.dbd-strip`) | 2486 | 1129 / 716 / 707 / 343 | Fourteen game cards in one row, by design |
| Hub | The slate table | 764 | fits / 714 / 705 / ? | 50px over at tablet |
| Compare | Season stats side by side (3 cols) | 417 | fits / fits / fits / 341 | Phone only |
| All pages | Divi's text module reports 540px of content at 375 | 540 | 374 | Something absolutely positioned in the hero; to find in the build |

Not in the inventory: the compare graphics (clean at every width), matchups, and the player rank bars.

### The plan

Four moves, applied in this order, each one removing a class of bars rather than one table.

**1. Reorganize the player page into bands by question, and give wide tables the whole width.** (Revised after Gene's note that the block organization could be better.) The rail goes away. Under the hero and tiles sits a sticky jump nav, then five bands, each with a red kicker heading that names the question it answers:
- **How good is he** · Where he ranks beside Season stats, two columns. They are the same story, league grades and the season line.
- **How he's used** · Where the ball finds him beside When he gets it, two columns. Where and when.
- **Who he works with** · The connection at full width.
- **Week by week** · Game log at full width, then Who he's faced. The schedule story in one place.
- **Intel & plays** · Intel, Best plays and Teammates as a three-up strip at the foot.
Two-column pairs collapse to one column under 900px, the three-up strip under 1100px. The percentile bars run single-column inside their half. On the team explorer, Who gets the ball leaves the half-width grid cell and takes a full row; on the game page, Head to head does the same. Full width is 1129 at 1440, 716 at 1024, 705 at 768.

**2. Compact table typography, one rule for every stat table.** Numbers at 11px mono with 4px cell padding instead of 12px and 6px, headers at 10px with tighter letter-spacing, the name column capped with an ellipsis, tiles at 22px. On the connection table alone this takes 1175 down to about 980; the game log from 839 to about 680. This is the move that makes full width enough at 1440 and 1024 for everything but the players index.

**3. Column tiers with container queries.** `.dbd-content` is already a named container. Every stat table marks its columns with a priority: core (always), `dbd-t2` (hidden under 860px of container), `dbd-t3` (hidden under 560px). The hidden columns are the ones a reader can live without at a glance and can still find on the player's own page:
- Connection, QB side: core Receiver, Tgt, Share, Rec, Catch, Yds, EPA/tgt; t2 aDOT, YAC/rec, TD; t3 3rd dn, RZ.
- Connection, passer side: core Passer, Tgt, Of his throws, Rec, Catch, Yds, EPA/tgt; t2 aDOT, YAC/rec, TD, Rating.
- Game log: core Wk, Opponent, Yds, EPA and the position's usage pair (Tgt and Rec, Car and Yds, Cmp/Att); t2 Snap, TD; t3 Defense, which on phones folds into the opponent cell as a small chip under the name so the rank is never lost.
- Players index: core Player, Pos, Yds, TD, EPA and the usage column; t2 Team, Snap %, Rec, Car; t3 Status (its text moves into the player cell as a dot and a tooltip).
- Teammates in the rail: four columns (Player, Touches, Yds, EPA); TD goes into the yards cell as a mark.
- Head to head, Who gets the ball, defense split, situations: t2 on the least-read column of each.
A sort header that is hidden is simply not offered; the sorter already reads the visible cells. On phones the folded Defense chip is terse ("6th D", the full label in its tooltip) and the Who he's faced ribbon drops to six cells a row and hides its label line.

Mock result (player page, players index): zero sideways bars at 1440, 1024 and 768 with the live app widths; at 375 the connection table and the players index keep their in-panel scroll as planned.

**4. Strips become grids.** The hub's games strip wraps into rows of cards (four across at 1129, two at 716, one at phone) instead of one 2486px row; the team game picker wraps into two rows below 1024. The drive chart loses its minimum width and scales with its viewBox. The slate table at tablet gets the compact typography and fits.

**What still scrolls, on purpose.** At 375px the connection table (about 480px after tiers) and the players index (about 420px) keep an in-panel scroll: six and five columns of numbers cannot honestly fit 341px without becoming a card list, which is a different design. Everything else is bar-free at every width, and nothing scrolls at the page level.

### Data and rendering

- No data changes. PHP views emit the priority classes and the new band order; `dbd.css` carries the compact table rule, the tiers and the grid strips; `players.js` and `team-explorer.js` emit the same classes on the rows they render.
- One shared class, `dbd-stat`, for compact tables so the typography lives in one place; the existing per-table classes stay for their own quirks.
- The Divi 540px overflow at phone is investigated and fixed in the same release.

## 21. Trend lines: the shape of his season (scoped and mocked 2026-10-31, `mockup-v5/player.html`)

Roadmap slice 5 (§16). One new panel at the top of the **Week by week** band, above the game log, so the band reads chart first, table second, defenses third. The game log already holds every number; this is the picture of where they are heading. Mocked on Hockenson (`?id=00-0035229`, six games), Aaron Jones (`?id=00-0033293`) and Murray (`?id=00-0035228`), with Jefferson (`?id=00-0036322`) as the short-season case.

### What it is

**"The shape of his season" · week by week against the league.** Four small charts in a row, one per metric, chosen by position:

| Group | Usage | Production | Efficiency | Role |
|---|---|---|---|---|
| Receivers and tight ends | Targets | Receiving yards | EPA per target | aDOT |
| Backs | Touches (carries + targets) | Scrimmage yards | EPA per touch | Targets |
| Quarterbacks | Dropbacks (attempts + sacks) | Passing yards | EPA per dropback | CPOE |

Each chart:

- **x is the league week, 1 to 18.** Weeks already played carry a slim bar for his number that week (negative efficiency drops below the zero line). A bye is a gap with a dotted tick. A week his team played without him is an × on the baseline marked DNP. Weeks still to play are blank; the current week has the red tick the slate uses. Week numbers label every third week.
- **The league's middle half** is a shaded band from the 25th to the 75th percentile of every qualifying player-game at his position this season, with the median as a dashed line. Qualifying is the same pool as the grades (15 targets, 30 touches, 50 attempts), so the yardstick is "a starter's ordinary week". For the counting metrics a week he dressed but recorded nothing counts as zero, as it already does for the boom-or-dud yardstick; the rate metrics only count games with a target, touch or dropback.
- **The three-game line** is the trailing average over his last three games played, drawn from his third game on; rate metrics roll as the ratio of sums over the window (EPA over targets), not an average of three ratios. A dot marks the latest point, with the value beside it.
- **Header:** the metric, his current three-game figure in mono, and a chip for the gap to the league median ("+3.4 vs lg" in green, "−12 vs lg" in red, grey inside half a quartile of it).
- Hover any bar for that week: opponent, result, the number, and the league median; hover the line for the three games behind the point. Shared `[data-tip]` tooltip.

**The read**, one or two sentences under the charts in the takeaways voice, from fixed rules over the usage and production charts first and the efficiency chart second:

1. **Direction.** Compare the current three-game figure with his season per-game average. It is "climbing" or "slipping" when the gap exceeds half the league's interquartile range for that metric (one threshold for every metric, scaled to how noisy the metric is), otherwise "steady". Example: "Targets are climbing: 9.3 a game over his last three against 7.2 for the season."
2. **Shape.** Both up: "the role and the production are both growing." Usage up with yards above his average but short of the threshold: "the yards are edging up with it." Usage up with yards at or under his average: "the volume is up; the yards haven't followed yet." Usage steady or down with production up: "doing more with less." Both down: "the role is shrinking."
3. **Streak.** Three or more straight games above (or below) the league median in usage or yards, counted back from his latest game: "four straight games above a starter's median in yards." With no streak, the count instead: "at or above a starter's median in yards in 4 of 6 games."
4. **High or low.** His latest game is a season high or low in yards: "Week 7 was his season high."
5. **Fewer than three games** played says "Too few games for a trend yet" and shows the bars alone; a player with no games does not get the panel.

### Data and rendering

- **Build change, small.** `league.json` gains `game` under each group: `{metric: {p25, p50, p75, n}}` for the four metrics above, computed over the same qualifying player-games that already feed `week`. The keys are fixed: rec `tgt, yds, epat, adot`; rb `tch, yds, epatch, tgt`; qb `db, yds, epadb, cpoe`. `week` stays as it is for the game log. The nightly Action publishes it with the next run.
- **Plugin (`1.3.7`).** PHP renders the whole panel in `player.php`: his weekly line from the player file, DNP and bye from the schedule the opponent-context panel already reads, the league band from `DBD_Data::league()`. Inline SVG like the opponent scatter; no Chartist, no new script. If the data file has not picked up `game` yet (an older nightly), the charts draw without the band and the median, the chips are omitted, and the direction rule still runs against his own average.
- The four metric definitions and the rule thresholds (half an interquartile range, three-game window, three-game streak) live in one place in `DBD_Grades` beside the grade groups and the defense keys, so the game log, the grades and the trend agree on what a target, touch and dropback are.
- Layout: four across in the main column, two across below the `dbd-t2` breakpoint (860px container), which holds at phone width. Nothing scrolls sideways; SVGs scale with the column.
- Reduced motion: no animation anywhere in the panel.

### Not in this slice

Trend lines on the compare page (overlaying two players' rolling lines), week-over-week movers on the index (slice 6), and any rolling line on team pages.

Status: built as 1.3.7 (2026-10-31).

## 22. Weekly movers: who moved this week (scoped and mocked 2026-10-31, `mockup-v5/players.html`)

Roadmap slice 6 (§16). A panel at the top of the Players index, above the filters, that answers the question the index table cannot: whose role just changed. The mock runs on the real league through Week 7 (`mockup-v5/data/movers.js`, generated from every team's player file by the same rule the build will use).

### What it is

**"Movers · Week 7" · against his own season.** Every number compares a player's last full week with his average over the games he had played before it, so a mover is someone whose week broke from his own pattern, not someone who had a big week because he always does.

- **The week** is the latest league week in which every scheduled game is final. Mid-week, that is last week; Week 8 with one game played is not a week yet. The badge says which week and how many players played in it.
- **Three boards side by side:** Snap share (points), Target share (points, quarterbacks excluded), EPA (the week's total EPA against his per-game average; receiving for receivers, rushing plus receiving for backs, passing for quarterbacks). Each board lists the five biggest climbers then the five biggest fallers, each row a jersey tile, the name linking to his page, team and position, a sparkline of his season in that metric with the last week's point marked, and a chip for the change ("+31 pts", "−6.4 EPA") beside "before → now".
- **Who qualifies:** two or more games played before that week and a snap that week (the trend's "played" rule: a stats line, or snaps with nothing recorded). A board only lists moves past a floor so a quiet week does not fill with noise: 12 points of snap share, 6 points of target share, 4.0 EPA. Fewer than five past the floor shows fewer rows; none shows "Nobody moved far on this board."
- **New faces**, a chip strip under the boards: players whose first snap of the season came that week with 25% of the snaps or more ("debut"), and players who crossed 50% of the snaps for the first time after never passing 30% ("first start-level week"). Each chip links to the player.
- **The read**, one sentence over the boards in the takeaways voice: the biggest climber and faller on the snap board and what it means ("Week 7 was a changing of the guard in Carolina: Rico Dowdle took 78% of the snaps, up 41 points, while Chuba Hubbard fell to 19%"), from fixed phrasing over the top rows.
- Movers are league-wide whatever the filters say. The team filter marks that team's rows with its color bar; the position switch and the search dim the rows that do not match, so the panel still reads on a team page.

### Data and rendering

- **Build change.** `tools/build_data.py` writes `players/movers.json`: `{season, week, n, snaps: {up: [...], down: [...]}, targets: {...}, epa: {...}, faces: [...]}`. Every row carries `id, name, team, pos, num, photo, before, now, delta, g` (games before) and `s`, his weekly values of that metric for weeks 1 through the movers week (null for a bye or a miss), for the sparkline. The comparison is computed from the player files' weekly lines, so no previous-week snapshot is kept and a missed nightly loses nothing; the §16 row said "previous week's index kept by the build", and this is the sturdier version of the same idea.
- The floors (12, 6, 4.0), the qualifying games (2), the rows per side (5) and the new-face thresholds (25%, 50%, 30%) are constants at the top of the build step and are repeated once in `DBD_Grades` for the plugin's notes.
- **Plugin (`1.3.8`).** `players.php` renders the whole panel from `movers.json` through `DBD_Data::get()`: PHP markup, inline SVG sparklines, the shared `[data-tip]` tooltip (the week's opponent and the exact numbers). `players.js` applies the dim-and-highlight when a filter is active; nothing else moves. A data file without `movers.json` (an older nightly) skips the panel.
- Layout: three boards across in the main column, one board after another below the `dbd-t2` breakpoint (860px container); rows never scroll sideways, since the sparkline is fixed at 72px and the name cell truncates.
- Reduced motion: no animation in the panel.

### Not in this slice

Injury-report changes week over week (the index already carries this week's status beside each name; a "newly listed" mark needs last week's report kept by the build and can ride on a later slice), a movers card on the hub, per-team movers on the team page, and a `?week=` picker for past weeks (the data shape allows it later).

Status: built as 1.3.8 (2026-10-31).

## 23. Playstyle fingerprint: how he is used (scoped and mocked 2026-10-31, `mockup-v5/player.html`)

Roadmap slice 7 (§16). A panel at the top of the **How he's used** band, before the field map, that says in words what the map and the situation tables show in dots and rows: the shape of his role. The grades (§15) say how good he is; this says what kind of player he is. Mocked on Jefferson (`?id=00-0036322`), Hockenson (`?id=00-0035229`), Aaron Jones (`?id=00-0033293`) and Murray (`?id=00-0035228`) with real league pools.

### What it is

**"Playstyle" · how he is used, against the league at his position.** Two halves:

- **The read**, three or four sentences in the takeaways voice, generated from fixed rules over his traits: the two traits that stand furthest from the league (75th percentile or above, 25th or below) lead, each with his figure and the league median in the same sentence ("Jefferson is a downfield target: 21% of his targets travel 20 yards or more, against 12% for the league's receivers, and he wins before the catch rather than after it"). Then a situational sentence from his third-down and red-zone shares against his overall share ("His share of the team's targets is 26%: on third down it climbs to 33%; inside the 20 it falls to 18%"; a move under four points reads "holds"). Then a formation sentence from motion, play action or shotgun when one of them stands out. A player with nothing extreme gets a sentence that says so and names what sits nearest the middle.
- **Trait tags** under the read: up to four short tags for the traits that stand out ("Downfield", "Screen game", "Third-down guy", "Motion man", or their opposites, "Rarely deep", "Not the red-zone option"). Each tag carries the number in its tooltip.
- **Eight bars** on the right, one per trait, in the percentile-bar form of "Where he ranks" but neutral: the gradient is grey, the marker is the team color, the dashed line the median, and the percentile is printed without a good or bad color, because a style is not a grade. Hover a bar for his figure, the league median and the pool size.

**The traits**, eight per group, every one a share of his own plays so a low-usage player is not punished for volume:

| Receivers and tight ends (15+ targets) | Backs (30+ touches) | Quarterbacks (50+ attempts) |
|---|---|---|
| Deep share: targets 20+ yards downfield | Inside runs: carries at guard or tackle, of all his carries | Deep share: attempts 20+ yards downfield |
| Screens: share of his targets | Shotgun runs: carries from the gun | Middle of the field: attempts between the numbers |
| Middle of the field: targets between the numbers | Receiving share: targets per touch | Play action: share of attempts |
| After the catch: share of his receiving yards gained after the catch | Third-down share: of team touches on third down | RPO: share of dropbacks |
| Third-down share: of team targets on third down | Red-zone share: of team touches inside the 20 | Scrambles: share of dropbacks |
| Red-zone share: of team targets inside the 20 | Short-yardage share: of team touches with two or fewer to go | Shotgun: share of dropbacks |
| Motion: targets with pre-snap motion | RPO: carries on run-pass options | Against the blitz: EPA per dropback blitzed minus not blitzed (ten blitzed dropbacks or more) |
| Play action: targets off play action | Motion: touches with pre-snap motion | Motion: dropbacks with pre-snap motion |

The pool is the grades' pool (the same qualifiers), so the percentiles move every week like the grades do. A player under the qualifier gets the bars without markers and a note saying when the fingerprint arrives, as the grades do.

### Data and rendering

- **Build change.** Each player record in `players/{TEAM}.json` gains `fp`: the eight trait values plus `share`, his overall share of the team's targets (or touches, or dropbacks), all from the team's play rows the build already writes (target = `comp`, `inc`, `int` with his `pid`; carry = `run` with his `pid`; dropback = `comp`, `inc`, `int` or `sack` with his `qb`, plus `scramble` rows where he is the `pid`, since a scramble's passer field is empty in the play data; the group is his roster position, so a receiver's trick-play pass never makes him a quarterback; team denominators are the team's own plays of the same kind). `players/league.json` gains `fp` under each group: a sorted list per trait across qualifying players, the same shape as `dist`, so the plugin's percentile code serves both. The FTN flags (play action, screen, RPO, motion, blitz) are already on the rows; where FTN has not published a week they are zero and the shares read low that week, which the note under the bars says.
- **Plugin (`1.3.9`).** PHP renders the whole panel in `player.php` from `fp` and the pool: `DBD_Grades::pctile()` gains a pool argument (`dist` or `fp`); trait definitions, the tag words and the read templates live in `DBD_Grades` beside the grade definitions. No JS; the shared tooltip handles the bars and tags. A data file without `fp` (an older nightly) skips the panel.
- Thresholds, in one place: standout at the 75th and 25th percentiles, the situational move at four points, the blitz split at ten blitzed dropbacks.
- Layout: read and tags on the left, bars on the right, in the band's existing two-column grid; one column under 700px container like the rest of the band. Nothing scrolls sideways.
- Reduced motion: no animation in the panel.

### Also in this release

- The Players index's League leaders view lists every player (565 and counting) sorted by snap share instead of the top 60. Gene, 2026-10-31: "why don't we just show ALL players?" No reason beyond page weight, which is modest.

### Not in this slice

A fingerprint on the compare page (two players' bars overlaid), team-level tendencies in words (the team page keeps its charts), and a league "most extreme" list on the index.

Status: built as 1.3.9 (2026-10-31).

## 24. Career: season by season (scoped and mocked 2026-10-31, `mockup-v5/player.html`)

Roadmap slice 8 (§16). A new band on the player page, **Career**, between Week by week and Intel & plays, so the page reads this season first and his history after. Everything above it stays current season; this is the only place older years appear. Mocked on the real careers of Jefferson (`?id=00-0036322`), Hockenson (`?id=00-0035229`), Aaron Jones (`?id=00-0033293`) and Murray (`?id=00-0035228`), pulled from nflverse's weekly stat files for 2016 through this season.

### What it is

**"Career" · season by season, back to his rookie year.** One panel, three parts:

- **The career line and the read.** A header strip of career totals (games, and the position's four counting numbers: targets, receptions, yards, touchdowns for receivers; carries, rushing yards, touchdowns, receptions for backs; attempts, yards, touchdowns, interceptions for quarterbacks) with the span ("2020 to 2026 · 7 seasons · 3 teams"). Under it one or two sentences in the takeaways voice: his best season by yards and what this season is on pace for over 17 games from his per-game rate, against that best ("His best year was 2022, 1,809 yards; this season's 60 a game puts him on pace for 1,027"). A rookie reads "First season; N games in."
- **Yards by season.** A bar per season, regular season only, with the current season drawn hollow and labeled "through wk N" plus a faint pace extension to the 17-game projection, so a partial year never looks like a decline. The best season carries a small mark. Hover a bar for the season's team, games and the yards-per-game figure.
- **The table.** One row per season, oldest first, with the current season last and a career totals row under a rule. Columns by group, tiered so narrow screens keep the core: receivers Season, Team, G, Tgt, Rec, Yds, TD, Y/R², Yds/g², EPA/tgt³; backs Season, Team, G, Car, Yds, YPC², TD, Tgt², Rec, Rec yds², EPA/touch³; quarterbacks Season, Team, G, Cmp/Att, Pct², Yds, TD, INT², Y/A², Rating, EPA/db³. The current season's row is marked as partial; the career-high cell in each counting column is bold. Rows sort by any column.
- **Career highs**, a chip strip under the table: the season of his most yards, most touchdowns, most receptions or carries, with the figure; a player with one season gets none.

Seasons are regular season only; a player with no prior seasons in the data (a rookie) still gets the band with this season as his one row and the read saying so. Players whose careers predate 1999 do not exist on current rosters, so the backfill starts there.

### Data and rendering

- **Build change, two steps.** (1) `data/career/{year}.json`, one per past season from 1999 through last season: every player's regular-season totals for that year (id, name, team, position, games and the counting and EPA fields the weekly file carries), aggregated from `stats_player_week_{year}.csv.gz` the first time the build runs without the file and never rebuilt after, since a finished season does not change. A missing year is skipped with a note in the build log rather than failing the build. (2) `players/career/{TEAM}.json`, rebuilt nightly: for each player on the team file, his season rows from the yearly files plus this season from the weekly stats the build already loads, newest season's team from the roster. Passer rating and per-game figures are computed in the plugin, not stored.
- `DBD_Sync` learns the two new paths (`career/{year}` and `players/career/{TEAM}`), the lesson of 1.3.8.
- **Plugin (`1.3.10`).** PHP renders the band in `player.php` from the team career file through `DBD_Data::get()`; inline SVG for the chart, the shared `[data-tip]` tooltip, the generic sorter on the table, `DBD_Router::tierize()` for the column tiers. Column definitions and the pace rule (17 games, per-game rate from games played) live in `DBD_Grades` beside the trend definitions. A data file without the career files skips the band and its jump-nav entry.
- Layout: the band is a single full-width panel; chart above the table; the table uses `dbd-stat` and the tiers so nothing scrolls sideways at tablet widths; on phones the Y/R, Yds/g and EPA columns fold away.
- Reduced motion: no animation in the panel.

### Not in this slice

Playoff seasons (the weekly files carry them; a toggle can come later), college and draft history beyond the hero's draft line, season-by-season grades (the league pools are current-season only), and a career view on the compare page.

Status: built as 1.3.10 (2026-10-31).

## 25. This week: his next game (scoped and mocked 2026-10-31, `mockup-v5/player.html`)

Roadmap slice 10 (§16). A strip on the player page between the season tiles and the jump nav, so the most time-sensitive thing on the page sits at the top: who he plays next and what that defense gives up at his position. Mocked on the Vikings' Week 8 trip to Detroit (Jefferson `?id=00-0036322`, Jones `?id=00-0033293`, Murray `?id=00-0035228`), which the real schedule and metrics files already hold.

### What it is

**"This week" · Week 8 · at Lions.** One compact panel, four cells left to right, stacking on phones:

- **The game.** The opponent's mark and nickname with home or away, kickoff in the site's time zone ("Sun Nov 1 · 1:00 PM ET · Ford Field"), and the market line from the schedule file ("DET −3 · O/U 46.5"). A bye reads "Bye week" with the following game named; a season with nothing left reads "Season over".
- **The defense.** The opponent's rank against his position (the §19 chip, tiered: tough, middle, soft) with the number behind it: "allow +0.42 EPA per target to wide receivers, league +0.10", and the plain word for the tier ("a soft matchup", "a tough one", "middle of the pack").
- **His history.** His line this season against defenses in that tier (games, usage a game, yards a game, from the §19 split), and the last meeting with this opponent this season when there has been one ("Week 3 at MIN: 6 catches, 89 yards, 1 TD"), else "First meeting this season".
- **His status.** The injury line from the hero (status and what), or "No listing", and his snap share over the last three games so a returning player's ramp shows.

Under the cells, **the read**, one or two sentences in the takeaways voice from fixed phrasing: the matchup word and the number, his history against the tier, and the last meeting if any ("A soft matchup: the Lions rank 31st vs WR, allowing +0.42 EPA a target. He has averaged 84 yards a game against bottom-10 defenses this season, and he caught 6 for 89 against them in Week 3.").

**Which game is "this week":** the current week's game while it is still to play; once it is final (mid-week on this site, since the build runs nightly), the next game on the schedule, with the strip titled "Next up · Week 9" instead. The current-week rule is the schedule file's `current_week`.

### Data and rendering

- **No build change.** The schedule file carries kickoff, stadium, spread and total per game; the metrics file carries every defense's EPA allowed per target by position with ranks; the player file carries his weekly line, snaps and injury listing. Spread follows nflverse's sign (positive = home team favored) and is rendered as the favorite's name and number.
- **Plugin (`1.3.11`).** PHP renders the strip in `player.php` from data already loaded for the page; the tier split reuses the §19 helpers. Kickoff times convert from the schedule's Eastern clock to the WordPress time zone. The shared tooltip carries the defense's full line on the chip. No JS.
- Layout: a four-cell grid in the main column; two cells across under 860px container, one under 480px. Nothing scrolls sideways.
- Reduced motion: no animation in the panel.

### Not in this slice

A team-level this-week card on the team page and the hub (the hub's slate already names the game), weather, and the opponent's injury report.

Status: built as 1.3.11 (2026-10-31).

## 26. Share card: the player page as an image (scoped and mocked 2026-10-31, `mockup-v5/card.html`)

Roadmap slice 9 (§16), the last on the list. Two things that are one image: the picture a link to a player page unfurls into on X, Slack, iMessage and Facebook, and the same picture a reader can save or share from the page. Social crawlers do not run JavaScript, so the image has to exist at a URL as a PNG; that rules out drawing it in the browser and points at the server. The mock is the visual spec, three real cards at 1200×630: Jefferson (`card.html?id=00-0036322`), Jones (`?id=00-0033293`), Murray (`?id=00-0035228`).

### What it is

**The card**, 1200×630, light, in the site's type:

- **Brand bar** across the top: the Down by Down wordmark left, "2026 season · through Week 8" right, a rule under it in the team's color.
- **Left half, the hero:** headshot in a circle on the team-color disc (the jersey tile with his number when the headshot is missing), the name in the hero face with the surname in red, the kicker line "WR · #18 · Vikings · 6th season", then the season line as four tiles from the hero (targets, receptions, yards, touchdowns for receivers; carries, yards, touchdowns, receptions for backs; attempts, yards, touchdowns, interceptions for quarterbacks), each with its per-game or rate sub-line.
- **Right half, where he ranks:** the eight grade bars from §15 in the card's own proportions, label left, bar with the median tick and his marker, percentile right in the hero face, green for 75th and up, red for 25th and down. A player under the qualifier gets the four season tiles across the full width and the line "Graded at 15 targets" where the bars would be.
- **Footer:** "downbydown.com" left, "Data: nflverse · grades among 136 receivers and tight ends" right.

**On the page:** a **Share** button in the hero header beside the team link. On a phone it opens the system share sheet with the image attached (the Web Share API with files, where supported); elsewhere it opens the PNG in a new tab, which the browser saves or copies. The button carries a tooltip with the card's size.

**In the head:** `og:image`, `og:image:width`, `og:image:height`, `twitter:card` (summary_large_image) and `twitter:image` on player pages, pointing at the card URL, alongside the title and description the router already writes.

### Data and rendering

- **No build change.** Everything on the card is on the player page already: the player record (name, number, position, photo, weekly line), the grades and the league pool, the team's colors.
- **Rendering: PHP GD at request time, cached.** A route `?card=<gsis id>` renders the PNG with GD and FreeType, writes it to `wp-content/uploads/down-by-down/cards/<id>-<through week>-<plugin version>.png`, and serves it with long cache headers; later requests serve the file. The cache key carries the data week, so the card refreshes with each week's build, and the plugin version, so a design change does not serve stale cards. The plugin bundles the four typefaces as TTF under `assets/fonts/` (Tourney, Barlow Condensed, IBM Plex Sans, IBM Plex Mono; all Open Font License). The headshot is fetched once with `wp_remote_get`, drawn through a circular mask, and skipped for the jersey tile on any failure. Text is drawn with `imagettftext`; bars and discs with GD's filled shapes at 2× and downsampled for smooth edges.
- **Host precondition:** GD with FreeType, which WordPress's Site Health lists under the GD module. Without it the route returns a 404, the Share button is not rendered, and the head carries no image tags; nothing else on the site changes. The first request for a given card does the work (about a quarter of a second); crawlers hitting a page before anyone has asked for its card wait that long once.
- **Plugin (`1.3.12`).** `class-dbd-card.php` (the renderer and the route), the fonts, the Share button in `player.php`, the head tags in `DBD_Router::head()`, and a small script for the Web Share API in `dbd-site.js` that falls back to a plain link. The Cloudflare layer in front of the site caches the PNG like any upload.
- **Versioning the design:** the card's layout constants (sizes, margins, the eight bars' geometry) live at the top of the renderer; the mock is the reference.

### Not in this slice

Team cards, game cards and compare cards (the renderer is written so a second layout can be added), a dark card, and a card for the hub.

Status: built as 1.3.12 (2026-10-31). The repo gained a Plugin check workflow (PHP syntax plus three rendered cards as an artifact) since no machine here runs PHP.

## 27. Roadmap 2 (proposed 2026-10-31, revised the same day with Gene's list; awaiting his order)

All ten slices of §16 are live as of 1.3.13. The player page is now the deepest page on the site; the game page, the team page and the hub have barely moved since 1.3.0, and the site still describes only the offensive half of the sport. Gene's own list (2026-10-31) added fantasy, a lineup tool, team logos, a visual pass, the defense, and a look at what nfelo's player page has that ours does not; his first item, every player on the index instead of the top 60, shipped in 1.3.9.

### What nfelo's QB page has that ours does not (read 2026-10-31, Josh Allen 2026)

- Ranks on the headline numbers ("Total EPA 80 · 1st in the NFL"); ours rank only in the season-stats table.
- Three stats we do not show: success rate, ANY/A and total EPA; also QBR, which is ESPN's and not reproducible.
- A **playstyle decomposition** of EPA into components (after the catch, air yards, rushing, sack avoidance, interception avoidance, incompletion avoidance) with each component's league percentile, and the season against the career average. Ours is a fingerprint of shares, which says how he is used, not where his value comes from.
- A compact **passes-by-location grid** (behind, short, intermediate, deep by left, middle, right) with frequency against the league. Ours has the field map and the depth bars, not the 4 × 3 grid.
- A game log that lists all eighteen weeks including the bye and DNP rows; ours lists played weeks and leaves the slate to the ribbon.
- A season switcher in the URL (that is the season archive, below).

Ours has what theirs does not: every position, the play-level field map, the connection, the opponent context, trend lines, movers, the career band, this week and the card.

### The slices

| # | Slice | Page | Reader question it answers | What it needs | Size |
|---|---|---|---|---|---|
| 1 | **Design pass** (Gene) | Everywhere | Does every element breathe? An audit of spacing, padding, header heights, table cell rhythm, chart margins and the hero at 1440, 1024, 768 and 375, written as a checklist in the scope, then fixed in one release | Nothing new | M |
| 2 | **Team logos** (Gene) | Everywhere | The real marks, handled like the headshots: hotlinked from the public CDN URLs the nflverse teams file already carries, behind the same admin toggle, with the drawn tiles as the fallback; used in heroes, game pages, the hub slate and the cards | Nothing new | S |
| 3 | **Player page, nfelo parity** | Player | The list above: ranks on the hero tiles; success rate, ANY/A and total EPA in the stats; an EPA decomposition for quarterbacks (and a receiving one for receivers: air, after the catch, drops, first downs); the passes-by-location grid against the league; all eighteen weeks in the game log | Career pool for the season-vs-career line comes from the career caches; the rest is on the page | M |
| 4 | **Win probability** | Game | How did this game turn? The chart across the game, the swings marked, the top plays by WPA, a "the game turned on…" read | `wp` and `wpa` on the play rows (the pbp carries them) | M |
| 5 | **Box score and the players in this game** | Game | Who did what? Each team's player lines for the week, linking out, and who got the ball in that game | Nothing new | M |
| 6 | **Fantasy lens** (Gene) | Player, Compare, Leaders | Should I start him? Points per game in standard, half and full PPR, position rank, floor and ceiling from his weekly line, and the matchup: fantasy points the opponent allows to his position, from the weekly files joined to the schedule; a Fantasy tab on compare | Fantasy columns are in the weekly files; a per-defense allowed table from the build | M |
| 7 | **My team** (Gene) | New `?view=myteam` | Here is my lineup; show me everything about it. Pick players by search, kept in the browser and shareable as a URL (`?myteam=id,id,…`), laid out as a lineup: each slot with this week's matchup chip, status, snap trend and fantasy pace, one click to the player page or a compare | Nothing new once 6 ships | M to L |
| 8 | **Leaders** | New `?view=leaders` | Who leads the league in what this site measures? Boards for every grade metric, fingerprint trait and fantasy format, with position and minimum-usage filters | `players/leaders.json` from the build | M |
| 9 | **The defensive half** (Gene) | Team | What does this defense allow, and how? A Defense tab on the team page from the plays the team defended: by position, depth, situation, formation, with the ranks the player pages quote and the fantasy points allowed from 6 | `plays/{TEAM}-def.json` from the pbp by defensive team | L |
| 10 | **Week in review** | New `?view=week` | What happened this week? Movers, best plays by EPA and WPA, the biggest swings, the cards; past weeks stay reachable | Nothing new once 4 ships; a league-wide best-plays pass in the build | M |
| 11 | **Hub refresh** | Hub | What should I look at today? Movers card, this-week cards per game with the line and the defense context, standings in reach | Nothing new | S to M |
| 12 | **Compare, finished** | Compare | The deferred overlays: career lines, fingerprint bars, trend lines | Nothing new | S to M |
| 13 | **Polish release** | Everywhere | Pretty URLs with per-matchup Open Graph images, the top-level admin menu, team and game cards, pruning old card PNGs, the skeleton reveal | Nothing new | S each |
| 14 | **Season archive** | Everywhere | Next September, where did 2026 go? Data per season, a season switch | Build and data layout; before the 2027 season | L |
| 15 | **nfelo layer (1.4.0)** | Hub, game | The model's numbers beside ours | greerreNFL's OK | M |

**Foundations ride along:** the view harness learns the game, compare and matchups views; the nightly build gains a sanity step; the 22 MB of career caches is the known cost of the backfill.

**Recommended order:** 1 and 2 together as one release (the visual pass and the logos touch the same places), then 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13; 14 in the summer; 15 when it unblocks. The reasoning: the visual pass first so everything built after it lands on a settled grid; nfelo parity next because it is the page people compare us against; the game page because games happen weekly; fantasy before My team because the lineup is only useful with points and matchups behind it; the defensive half once the landing pages are strong.

## 28. Design pass and team logos (scoped and mocked 2026-10-31, `mockup-v5/system.html`)

Roadmap 2, slices 1 and 2 as one release (Gene: "go over all the visual elements and make sure they all have proper spacing around the content and everything is properly proportioned for good UX"; "explore using the NFL logos in some places, the same way we handled the player photos"). The audit below was measured on the live site (1.3.13, inside the Divi page with Gene's sidebar) at 1440 and 375, on the player, team and hub pages, by reading computed styles, not by eye.

### What the audit found

| # | Finding | Measured | Effect |
|---|---|---|---|
| A1 | **Divi's table rule wins over ours.** The theme's inline `.entry-content tr td { padding: 6px 24px }` is more specific than `.dbd-stat td` and `.dbd-glog td`, so nearly every table cell on the site has 24px left and right instead of 4 to 6 | 296 of 400 cells on the player page, 161 of 173 on the team page, 146 of 200 on the hub | Every table is about 40px wider per column than designed; this is most of why tables still scroll on phones (four on Jefferson's page: 681, 530, 499 and 443px of content in a 341px box) |
| A2 | **Fourteen text sizes** in one page, 123 runs of text at 8 or 9px | 8, 9, 10, 11, 12, 13, 14, 15, 18, 19, 21, 22, 28, 54px | 8 and 9px is below comfortable reading on every screen; the steps are too close to read as hierarchy |
| A3 | **Eleven letter-spacings** on uppercase labels | 0.01 to 0.20em | Labels that are the same kind of thing look subtly different |
| A4 | **Panel headers four different heights** | 34, 39, 57, 62px; the two tall ones wrap (Where he ranks' sub-label, the game log's view switch) | Panels side by side start their content at different heights |
| A5 | **Panel insides padded six ways** | content 14/12, 14/0, 0/0, 14/8; read paragraphs 14/10/0, 14/8/0, 14/8/10, 14/8/6; notes 14 or 0 on the left | Text edges inside panels do not line up with each other or with the header |
| A6 | **Phone hero falls apart.** At 375 the headshot sits alone between the bio and the team block with dead space around it, and the pennant, snap badge, Share card, Compare and Players like him stack as five loose rows | about 160px of empty space, a 330px header stack | The first screen on a phone is mostly air and buttons |
| A7 | **No team logos anywhere**; teams are drawn tiles and pennants | 0 images on the hub | Gene's request |

### The fix

**A spacing scale, used everywhere.** Four steps: 4, 8, 14, 22px, as CSS variables (`--dbd-s1` to `--dbd-s4`). Panel header padding s3 by s2+2 (14 by 10, as now) with a fixed minimum height of 40px; every first block inside a panel padded s3 on the sides and s3 on top; read paragraphs s3 sides, s2 top, s3 bottom; notes s3 sides, s3 bottom; gaps between panels s3, between bands s4. Panel headers never wrap at desktop: a long sub-label truncates with a tooltip, and the game log's view switch drops under the label only under 700px container.

**A type scale of seven steps:** 11, 12, 13, 15, 18, 28 and the hero size; nothing under 11px. Uppercase labels use one tracking (0.14em) for panel labels and one (0.08em) for table headers.

**Tables:** our cell rules gain enough specificity to beat the theme (`.dbd .dbd-stat td`, scoped to the plugin's root) and the theme's padding stops applying inside the app. Measured effect in the mock on Jefferson's real game log with the extra Air, YAC and target-share columns: 928px of content with the theme's padding, 496px with ours, 47% narrower at the same font; on a phone the tiered columns fold the rest, so three of the four phone scrollers should stop scrolling.

**Phone hero:** the headshot moves up beside the name as a 96px cutout (the desktop hero keeps the large cutout), the team block collapses to one row (pennant and nickname left, snap share right), and Share card, Compare and Players like him become one wrapping row of buttons under it.

**Team logos, handled like the headshots:**

- The nightly build adds `logo` (ESPN's 500px PNG, which every team has and which responds as an image) and `logo_sq` (nflverse's squared logo) to `teams.json`.
- A **Show NFL team logos** checkbox under Settings, off by default, beside the headshot one, with the same note about hotlinking marks the site does not own.
- When it is on, `DBD_Marks::tile()` and `dbdMark()` return the logo as an `<img>` (sized, lazy, `alt` the team name) with the drawn tile as the fallback on error; the pennant keeps its shape and puts the logo in the flag; the share card draws the logo in the brand bar's corner instead of nothing. When it is off, everything is as it is today.
- Places the logo shows: the hub slate and game of the week, standings, the team page hero, the game page header and head to head, the player hero's team block, the players index team picker and rows, the this-week strip and the opponent chips' tooltips.

### Data and rendering

- Build: two columns into `teams.json`. Plugin (`1.4.0`, since it touches every page): the scale and the table fix in `dbd.css`, the phone hero in `player.php` and CSS, the toggle in `settings.php` and `DBD_Data::logos()`, the logo branch in `DBD_Marks` and `marks.js`, the card's corner logo in `DBD_Card`.
- The view harness checks the tables' computed padding in a later foundations pass; this release adds a CSS rule test to the mock only.
- Measured acceptance: no text under 11px; panel headers one height at desktop; no table cell padded more than 8px on a side; on Jefferson's page at 375, one table scrolls (the connection's, which has no honest narrower form) instead of four.

### Not in this release

Pretty URLs and the admin menu (polish release), dark mode (not wanted), a logo on the share card's hero (the headshot stays the subject).

Status: built as 1.4.0 (2026-10-31). As built: the type floor (11px) and the two letter-spacings apply everywhere; 17px merged into 18px; the larger display sizes (20 to 34px headings and scores) were left as they were rather than forced onto the seven-step scale, to avoid reflowing headline layouts for little gain. The table fix raises every plugin rule by one class under .dbd rather than patching individual tables.

## 29. Player page, nfelo parity (scoped and mocked 2026-10-31, `mockup-v6/`)

Roadmap 2, slice 3. Gene's question: what does nfelo's player page have that ours does not (the list is in §27). The mock is the real 1.4.3 page for **Josh Allen** (`parity-qb.html`) and **Justin Jefferson** (`parity-wr.html`), fetched from downbydown.com, with the new parts added and outlined in red. Every number in it is this season's data through Week 8, computed from nflverse play-by-play the way the build will compute it.

### What changes on the page

| # | Part | What the reader sees | Allen, measured | Jefferson, measured |
|---|---|---|---|---|
| P1 | **Ranks on the hero tiles** | Each tile gets a bottom line, "5th of 38", green inside the top 10, ties as "T-16th", with a tooltip naming the stat and the pool. The pool is the one "Where he ranks" already uses (QBs with 50+ attempts, receivers with 15+ targets, backs with 30+ touches); a player outside it shows no rank line. Counting stats rank on season totals, as nfelo does, so a missed game costs places | ANY/A 5th, rushing yards 1st, EPA per dropback 5th of 38 | targets T-68th, EPA per target 10th of 136 (he missed Week 4) |
| P2 | **Three new season stats** | Success rate, ANY/A (QBs) and Total EPA join the Season stats table, each with its league rank. On the QB tiles, ANY/A replaces Snap share, which the hero badge already shows | success 48% (13th), ANY/A 7.83 (5th), total EPA +72.5 (2nd) | success 52% (73rd), total +22.3 (17th) |
| P3 | **Where his EPA comes from** (new panel, after Playstyle) | A waterfall that splits the season's EPA by what happened, with each part's total, per-play rate and league percentile, a one-sentence read, and this season's efficiency against his career (from the career caches) with a bar per season | air yards +28.0 (67th), after the catch +96.4 (88th), incompletions −41.3, interceptions −8.7, sacks −20.6 (41st), passing +53.0; scrambles +21.2 (96th), designed runs −1.7; total +72.5. Passing EPA per dropback +0.29 against +0.14 career: the best of his nine seasons | air +15.2 (78th), after the catch +13.3 (63rd), incompletions −7.3, no interceptions; total +22.3. +0.72 per target against +0.36 career |
| P4 | **Depth by direction** (new panel, under P3) | The 4 × 3 grid (behind the line, short 0–9, intermediate 10–19, deep 20+; left, middle, right) with two views: **How often** (his share of throws or targets against the league's, tinted where he goes more than the league) and **EPA per throw** (his against the league's in that cell, green or red). The line of scrimmage is drawn across. Cells under three plays show no EPA. A sentence names the most over-used cell with five or more plays | deep middle 5% against the league's 2%, +1.53 EPA a throw | the grid on targets |
| P5 | **Game log, all eighteen weeks** | The bye week and the weeks he did not play appear in place (a did-not-play row shows the team's result, and that week's injury designation when the report had one); this week's game follows, and the rest of the schedule sits behind a "Rest of the schedule · N games" button. All three views (Default, Advanced, Traditional) get the rows; sorting a column sets them aside, and they never count in the totals row | bye in Week 7, Week 8 vs Ravens, 10 more behind the button | did not play Week 4, bye Week 6 |

**Running backs** get P1, P2 and P5, and a P3 with runs and receiving parts (designed runs; air yards, after the catch and incompletions on targets; total). P4 shows for a back only with 15+ targets.

### Definitions

- **Dropback:** a pass attempt, a sack or a scramble. **Success:** nflverse's flag (the play gained EPA). **ANY/A:** (passing yards + 20 × TD − 45 × INT − sack yards) ÷ (attempts + sacks).
- **Total EPA:** passing plus rushing for a QB, rushing plus receiving for a back, receiving for a receiver, from the same weekly figures the tiles already use.
- **The split (P3):** completions divide at the catch using nflverse's air EPA; for a QB the after-the-catch part is his credited EPA (nflverse's QB EPA) minus the air part, so the passing parts add up to the passing EPA the tile shows. Parts come from the play file and totals from the weekly file; the two differ slightly (fumbles after the catch, laterals, stat corrections), and the gap shows as an **Other** row, hidden when under 0.1. Allen's is −0.8, Jefferson's +1.0.
- **Percentiles** are per play (per dropback, per target, per touch) among the same qualifying pool, higher is better, so a cost smaller than most ranks high.
- **Depth and direction** use nflverse's air yards and pass location, as the offense sees the field; sacks and throws with no charted direction are left out.

### Ride-along fixes (found while building the mock)

- The QB tile "TD / INT" reads "0 first downs" for every quarterback: the build never carried passing first downs. Allen has 66.
- The This week panel's kickoff badge reads "6:00 PM GMT+0000" on the live site; it should read Eastern time like everything else on the page.

### Data and rendering

- **Build** (`tools/build_data.py`): reads `air_epa`, `comp_air_epa`, `qb_epa`, `pass_location` and `first_down` from the play-by-play it already downloads and writes a per-player `ep` object into `players/{TEAM}.json` (parts with totals, per-play rates and percentiles, success rate, ANY/A, the grid cells with the league's share and EPA per cell) plus `trk` (tile ranks). `league.json` gains the league grid. The weekly columns gain `passing_first_downs`; the injuries step keeps a per-week designation (`injw`). Play files and the sync allowlist do not change. About 1 KB per qualifying player across the team files.
- **Build check:** for every qualifier the parts must add to the play-file total within 0.01, and the run fails if any Other row is larger than 3 EPA.
- **Plugin** (1.5.0): `player.php` (rank line, the three stats, two panels, the game log rows), `dbd.css`, `player.js` (the grid's view switch, the schedule button, sorting that sets non-game rows aside), the view harness fixtures (a QB, a receiver, a back and a non-qualifier with no rank lines), and the This week time zone.

### Left out

- **QBR:** ESPN's, not reproducible.
- **Career average for each part:** the career caches carry totals, not air or after-the-catch EPA; that would need every season's play-by-play back to 1999 as a one-off backfill. The career line compares overall efficiency only.
- **Run splits by gap for backs:** the field map already covers gaps.

### Acceptance (measured on the built page)

Allen: total EPA +72.5, 2nd of 38; ANY/A 7.83, 5th; the parts add to passing +53.0 and rushing +19.5. Jefferson: total +22.3, 17th of 136; Week 4 did-not-play and Week 6 bye rows in place. No new text under 11px; no horizontal page scroll at 375; the two new panels checked at 1440, 1024, 768 and 375.

Size: M. Status: signed off 2026-11-01 and built as 1.5.0.

### Built (1.5.0)

- **Two-point tries.** nflverse's weekly EPA counts two-point attempts, which is where the mock's Other rows came from (Allen's −0.8 is one failed try; Michael Penix Jr.'s +3.2 is three good ones). The build gives them their own part, "Two-point tries", shown only when a player has one and left out of the rates and percentiles. With that, every qualifier's Other row is under 0.01 EPA, so the build check fails at 3 EPA as scoped but in practice watches for a regression.
- **Ranks** come from the site's own pool (the players Where he ranks grades), so a few ranks differ from the mock's play-count pool: Allen's success rate is T-12th (mock 13th), Jefferson's T-67th (mock 73rd). Review fix: spikes count as attempts in ANY/A, as Pro Football Reference counts them. The acceptance numbers hold: Allen +72.5, 2nd of 38; ANY/A 7.83, 5th (he has no spikes); passing +53.0 and rushing +19.5. Jefferson +22.3, 17th of 136.
- **Data:** `ep` = {u, sr, any (QBs), tot, sec: [[section, weekly total, other, [[part, EPA, per play, percentile]]]], rk, pc, gr: {cell: [n, EPA per play, completions]}}; `trk` = {tile key: [rank, tie]}; `injw` = {week: [designation, injury]}; league.json `grid` = {qb, tgt: {cell: [share, EPA per play]}}.


## 30. Game page, win probability (scoped and mocked 2026-11-01, `mockup-v7/`)

Roadmap 2, slice 4. The game page is a matchup preview even after the final whistle: takeaways, head to head and pass zones, all season-to-date. Nothing on it says what happened in the game. This slice adds **How it played out** to every final game, above the takeaways, on both sides of the matchup (away offense and home offense). The mock is the live 1.5.0 page for two real games with the panel added and outlined: **Rams at Eagles, Week 4** (`wp-la-phi.html`, a comeback from 5%) and **Colts at Chiefs, Week 2** (`wp-ind-kc.html`, tied after regulation, won in overtime). Every number is this season's nflverse play-by-play.

### What the reader sees

| Part | What it shows | Rams at Eagles | Colts at Chiefs |
|---|---|---|---|
| **The read** | Two or three generated sentences: who won and from how low, the favorite at kickoff if the favorite lost, the turning point, the biggest single swing; for an overtime game, how overtime was won | "The Rams won 24–20 from as low as 5% (Q4 7:31, down 20–10). The game turned for good at Q4 2:26: M.Stafford pass short right to T.Higbee… (44% → 52%). The biggest single swing came at Q2 11:02, 13 points for the Eagles." | "The Chiefs won 33–30; their low point in regulation was 38% at Q4 1:24. Tied 27–27 after regulation, they won it in overtime at OT 0:01: H.Butker 40 yard field goal is GOOD…" |
| **Four chips** | At kickoff (the favorite and the line), the winner's low point (clock and score), swings past 50% (how many times the favorite changed), the biggest swing (points and clock) | LA 65% · 5% · 8 · 13 pts | KC 73% · 38% · 6 · 19 pts |
| **The chart** | The home team's chance across the game, home on top, away below, each side filled in its team color; quarter lines; a hollow dot at every score; numbered dots for the five biggest swings; a red ring on the turning point; an arrow on the winner's low point. Hover or drag for a readout (clock, the favorite's chance, the score). The SVG stretches to the box and every label and marker is HTML placed in percent, so it reads the same at 1440 and 375 | the line climbs to PHI 95% in the fourth, then drops to the floor | the line ends at 50% at the end of regulation; overtime is a hatched band with its three scores (KC, IND, KC) and the result dot |
| **The plays that swung it** | The five biggest swings by size: clock, team, the play (nflverse's description, cleaned of jersey numbers, formation tags and snapper credits), the chance before and after for the team it helped, a bar in that team's color. The turning point is marked, and added as a sixth row when it is not in the five | a 56-yard field goal leads; the Higbee catch is the starred sixth row | the Thornton 45-yard catch leads; the Rice catch at Q4 0:03 (time ran out at the 23) is second |

Takeaways keep their place and gain a clearer label, "from the season numbers, not this game alone". Upcoming games show no panel. The data is nightly, so a game appears once it is final.

### Definitions

- **Win probability** is nflverse's spread-adjusted model (`vegas_home_wp`): it starts from the betting line and updates before every snap with the score, the clock, down, distance, field position and timeouts. The chart and the readout use the home side; everything the reader sees is phrased for the team it favors.
- **A swing** is the change in one team's chance across a play, in percentage points: nflverse's WPA, which is the next snap's chance minus this one's. The build takes it from the series so the last play of regulation swings to the result (or to 50% in a tied game). Big moments are not always big swings: the Rams' two fourth-quarter touchdowns moved them only 2 and 7 points, because the drives that set them up had already done the work, which is why the turning point is its own marker.
- **The turning point** is the play after which the winner never fell to 50% or below again. A team that led the whole way has none, and the read says it was favored throughout.
- **The low point** is the winner's lowest chance before any snap.
- **The score** at each point is the score going into the snap. nflverse's running totals include the play's own points, which would put a field goal's three points on the snap before it.

### Overtime

nflverse's model does not hold together under the current overtime rules, which give both teams the ball. In Colts at Chiefs it puts Kansas City at 10% before a 31-yard field goal on the opening possession, and at 34% just after Indianapolis tied it with Kansas City receiving in sudden death. Both versions of the model (with and without the line) agree, so it is the model, not our reading. Nine of this season's 108 games have gone to overtime. So:

- Win probability covers **regulation only**. A game tied after sixty minutes ends regulation at 50%.
- Overtime is a hatched band on the chart with each scoring play marked, and the result dot at the end. The read names the overtime score that won it.
- The low point, the swings, the swings-past-50% count and the turning point are computed on regulation plays. An overtime game has no turning point.
- **A tie** (Giants at Commanders, Week 5, 27–27) has no winner: the read says so and names each team's high point, and the low-point chip becomes "closest to winning".

### Data and rendering

- **Build** (`tools/build_data.py`): one file per week, `wp/w{N}.json`, holding each final game: the kickoff chance and the line; the regulation series as [elapsed seconds, home chance in tenths of a percent, home score, away score], one point per snap (about 175 a game); the overtime scoring plays; the five biggest swings and the turning point with their cleaned descriptions; the low point. About 4 KB a game and 60 KB a week. Play files do not change.
- **Sync:** the allowlist gains `wp/w{N}.json`, so 1.6.0 must be live before the files can arrive; until then the panel is simply absent.
- **Build check:** every final game has a series that starts at the kickoff chance and ends at 0, 50 or 100% (the result, or a tie at the end of regulation), and the five swings are the five largest in the series.
- **Plugin** (1.6.0): `game.php` (the panel, for final games), a small `game.js` for the scrubber (about 40 lines), the CSS, the takeaways label, and view-harness renders of a regulation game, an overtime game and the tie. The two merged next-release fixes ride along (the DNP tag and the doubled team name).

### Left out

- **Live win probability during games:** the data is nightly.
- **Win probability on the player page** (a player's WPA, his biggest plays): a natural follow-on, but WPA belongs with the leaders and week-in-review slices.
- **A per-game list on the matchups week page with sparklines:** that is Week in review (slice 10).
- **Player game lines:** that is the box score, slice 5.

### Acceptance (measured on the built page)

Rams at Eagles: LA 65% at kickoff, low 5% at Q4 7:31 down 20–10, 8 swings past 50%, turning point at Q4 2:26 (44% → 52%), biggest swing 13 points at Q2 11:02. Colts at Chiefs: KC 73% at kickoff, regulation ends at 50%, overtime shows three scores, 6 swings past 50%, biggest swing 19 points at Q3 10:38. No text under 11px; no horizontal scroll at 375; the panel checked at 1440, 1024, 768 and 375.

Size: M. Status: signed off 2026-11-01 and built as 1.6.0. Build note: timeout and quarter-end rows are not snaps and are left out of the series (otherwise a timeout takes the next snap's swing), and the series keeps the file's own order.

## 31. Readability and scanning (audited, scoped and mocked 2026-11-01, `mockup-v8/`)

Gene (2026-11-01, roadmap paused): "We have a TON of data displayed, I think we need to work on readability and scanning of the page." This section measures the problem on the live site (1.6.0), sets the principles, and mocks them on the densest page, Josh Allen's player page. The mock (`before.html`, `after.html`) is the live page rearranged in the browser: nothing is new or computed, every number is still there, it is regrouped, folded and restyled.

### What the live site measures (1.6.0, 1440 × 900, counted in the browser)

| Page | Screens | Panels | Numbers on screen | Words | Words of methods notes | Text styles | All-caps labels | Text at 12px or under |
|---|---|---|---|---|---|---|---|---|
| Player (Allen) | 8.8 (15.9 on a phone) | 16 | 534 | 2,758 | 390 | 32 | 171 | 85% |
| Players index | 32.3 | 3 | 3,052 | 7,490 | 129 | 13 | 138 | 100% |
| Team explorer (Bills) | 5.6 | 7 | 210 | 1,167 | 61 | 21 | 92 | 84% |
| Game (Rams at Eagles) | 2.8 | 5 | 87 | 738 | 74 | 26 | 65 | 64% |
| Hub | 2.7 | 4 | 68 | 732 | 0 | 22 | 86 | 59% |

### What makes it hard to scan

1. **Everything is the same volume.** 565 of the player page's text elements are 11px IBM Plex Mono; 85% of all text is 12px or under. Headline numbers, table cells, axis labels and footnotes share one size and one gray, so the eye has nothing to land on. The muted gray (#6b6f78) passes contrast (4.5 to 4.95 to 1), but not comfortably at 11px.
2. **Too many type styles, too many caps.** 32 distinct font, size and weight combinations on one page; 171 all-caps condensed labels. Caps were meant to mark structure; at this count they are texture.
3. **Every panel has the full anatomy, always open.** Label, badge, a generated read, the chart or table, a legend, and a methods note. The notes alone are 390 words on the player page, all visible.
4. **The same stat, five times.** EPA per dropback is on a hero tile, in Where he ranks, in Season stats, in the EPA split's subtotal and in the career strip. Where he ranks and Season stats are the same metrics in two panels side by side.
5. **No answer at the top.** The reads that say what matters ("2nd of 38", "the biggest share comes after the catch") are spread across six bands; a reader has to scroll 9 screens to collect them.
6. **Wide tables by default.** The connection table is 12 columns; the players index is 32 screens of 11px rows.
7. **Small breakages found on the way.** Ten text elements are 10px (below our own 11px floor); the depth bands' text column is a fixed 112px for about 165px of text ("34 tgt · 29 rec · 215 yds"), so it runs out of the panel.

### Principles (site-wide)

1. **Answer first.** Each page opens with what it concludes, in sentences the page already writes, each linked to its band.
2. **One stat, one home.** A metric appears once at full size; elsewhere it is referenced, not repeated.
3. **Show the headline, fold the method.** Reads and charts stay open; methods notes fold under "How this is measured"; the long tail of columns sits behind "All columns".
4. **One panel per question.** Panels that answer the same question become tabs in one panel. Every tab is rendered by PHP, so crawlers and the share card still see it; the tab only picks what shows.
5. **A real type scale.** Five sizes: 12 (small print and labels), 13 (data: tables, chips, rows), 15 (reads), 22 (tile values and band titles), and the hero. Numbers move from 11px monospace to 13px IBM Plex Sans with tabular figures: the same column alignment, half the texture. Mono stays for code-like tokens only (clocks, the play descriptions' yard lines). Caps stay for panel labels, band titles and badges; table headers become 12px sentence case. Muted gray darkens to #5d616a. About ten text styles in all.
6. **Phones get one row of navigation.** The sticky jump nav and every tab strip become a single row that scrolls sideways.

### The player page in the mock (`after.html`)

| Change | Before | After |
|---|---|---|
| **The short version** (new, under the tiles) | — | Five lines, one per band: how good, where it comes from, how he's used, lately, this week; each is the first sentence of a read the page already writes, linked to its band |
| **Scorecard** | Where he ranks and Season stats, two panels | One table, two columns of rows: value, rank, the league bar, percentile. The unranked counting stats (attempts, yards, TD/INT) already sit on the hero tiles and leave the table. In the build, success rate, ANY/A and total EPA get their bars too (their percentiles are in the data since 1.5.0) |
| **How he's used** | Five panels | One panel, five tabs: Playstyle, Where his EPA comes from, Depth by direction, On the field, Situations |
| **Week by week** | This week (above the bands) plus three panels | One panel, four tabs: This week, Game log, The trend, Defenses faced. This week moves into it; the short version carries its one line at the top |
| **The connection** | 12 columns | Seven by default (receiver, targets, share, catch rate, yards, TD, EPA per target); receptions, aDOT, YAC, third down and red zone behind "All columns" |
| **Methods notes** | 390 words, always open | Folded under "How this is measured" (29 words stay open: the short ones) |
| **Type** | 11px mono, 32 styles | The scale above |

**Measured, before → after (same page, same data):** at 1440, 8.8 → 5.9 screens, 534 → 296 numbers on screen, 2,758 → 1,488 words on screen, 390 → 29 words of open notes, 171 → 79 all-caps labels, text at 12px or under 85% → 44%, monospace text 63% → 11%. On a phone, 15.9 → 10.5 screens with no horizontal scroll. The mock leaves the text-style count at 30 because it overrides the old styles rather than replacing them; the build replaces them and lands near ten.

### Rollout

One release per page, the player page first because it is the densest and the one people compare:

1. **Player page** (1.7.0): everything in the table above, the type scale in `dbd.css` as tokens, the 10px and band-overflow fixes, the phone nav row.
2. **Players index**: position tabs instead of one 32-screen list, 50 rows with "Show more", the column set trimmed the same way, the type scale.
3. **Team explorer**: the type scale, its notes folded, its tables trimmed.
4. **Game and hub**: the type scale; the game page's win probability panel gets "How this is measured" too.

The type scale lands with the first release and reaches the other pages through the shared stylesheet, so the later releases are mostly structure.

### Left out

- **New data or new panels.** This pass only reorganizes.
- **A dark mode.** Not asked for.
- **Personalizing which tabs open by default.** The first tab is the most-read one; remembering a reader's tab is a later polish.

Size: player page M; each later page S to M. Status: signed off 2026-11-01 ("so much better, can you build this and then make a pass over the rest of the pages"); the player page built as 1.7.0.

## 32. Game page and team players (scoped and mocked 2026-11-01, `mockup-v9/`)

Roadmap 2 slice 5 (the box score), combined with Gene's notes the same day: "when I click to this page from a 'team players' link it should not show the Movers first. We should probably make a team players page that can exist on its own," and for the matchup page, "a 'keys to the game' section … perhaps a rebranding of [Takeaways] or an inclusion of the top position players in a small grid below it," and "an offensive vs defensive lineup view … kind of like a 'Madden Football' style play graphic." The matchup page here is the game page (`?game=`, "Colts offense vs Chiefs defense"), where Takeaways live. The mock is three live 1.8.1 pages with the new parts outlined: an upcoming game (`game-upcoming.html`, Chiefs at Broncos, Week 8), a final (`game-final.html`, Colts at Chiefs, Week 2) and the Vikings' team players page (`team-players.html`). Every number is this season's nflverse data.

### The game page

| Part | Upcoming game | Final game |
|---|---|---|
| **Keys to the game** (Takeaways, renamed) | The four generated cards, retitled "Keys to the game · where this matchup tilts", plus **Players to watch**: for each team, its quarterback, lead back and two most-targeted receivers (season line, the efficiency stat the hero tiles rank, the rank when it is top 30, green when top 10), and its defense's two playmakers (season line; sacks, or interceptions for a defensive back, with the league rank when it is top 30) | Kept below the box score, labeled "from the season numbers, not this game alone" |
| **The lineups** (new) | A play-art board: the offense the page is set to (the existing away/home toggle flips it) in its base three-receiver set below the line, the other team's defense in its base front above, starters from each team's depth chart. Offense in its team color with jersey numbers, defense in white with the other team's color; the nickel back drawn lighter. Names on the board, every player's season in his tooltip, skill players link to their pages. On a phone the board shows numbers and a list below it names every starter with his season | Not shown: the box score says who actually played |
| **Box score** (new) | — | After How it played out. Each team's passing, rushing and receiving lines for the game (with the player's snap share beside his name, and his share of the team's carries or targets), a read naming each team's best player by EPA, and a line for defense (sacks, interceptions) and kicking (field goals). Two columns of teams on a wide screen, stacked on a phone |

Measured in the mock: Chiefs at Broncos, the Chiefs' 3WR 1TE (Mahomes, Walker, Rice, Worthy, Royals, Kelce, Benson, Suamataia, Humphrey, Smith, Moore) against the Broncos' Base 3-4 (Allen, Jones, Uwazurike; Cooper, Bonitto, Strnad, Singleton; Moss, Surtain, McMillion at nickel; Jones, Hufanga). Colts at Chiefs: "J.Downs led the Colts at +8.2 EPA (7 catches for 72). P.Mahomes led the Chiefs at +13.9 EPA (32 of 47 for 382)"; defense "D.Buckner 1 sack, J.Tillery 1 sack", kicking "S.Shrader 3/3 FG (long 49)".

### The team players page (standalone)

`?view=players&team=MIN` stops being the league index with a team filter and becomes the team's own page (the league index keeps `?view=players`):

1. **The header**: "Vikings players", the team, and a link to all players.
2. **The lineup**: one tabbed panel, Offense · 3WR 1TE, Defense · 3-4, Special teams (kicker, punter, returners, snapper, holder), each unit filling its own board, the same chips and tooltips as the game page.
3. **The roster**: every skill player with a snap, grouped Quarterbacks, Running backs, Wide receivers, Tight ends, each with his depth slot, snap share, usage, yards, TD, EPA and injury status.
4. **This team's movers** only, after the roster; when none moved enough, one line and a link to the league's movers.

The league-wide Movers panel no longer opens the team page (it was 1,687px of other teams). Measured: the mock team page is 1.8 screens.

### Data

- **Lineups**: the build already downloads `depth_charts_{season}.csv` and keeps only skill positions. It keeps each team's **latest snapshot** of every position (the file is daily, 270 snapshots so far), the starter in each slot (lowest rank), with jersey numbers from the roster file. Every team lists a "3WR 1TE" offense and a Base 3-4 or Base 4-3 defense, and the 25 position codes are a closed set, so the board places each slot from a fixed map. Written as `lineups.json`: per team, offense, defense and special teams starters with id, name, jersey, position name, and for defenders and kickers their season line from the weekly stats (tackles, sacks, interceptions, passes defended; field goals). About 60 KB.
- **Box score**: offense comes from the player files' weekly lines (already on the site, with snap share). Defense and kicking for each game come from the same weekly stats file the build reads, for every player (today it keeps skill positions only): `box/w{N}.json`, per game, each team's sack, interception and field-goal lines. About 4 KB a week.
- **Sync**: the allowlist gains `lineups.json` and `box/w{N}.json`, so the release must be live before those files arrive (as with win probability); until then the lineups and the box score's defense line are absent and the rest of the page renders.
- **Build check**: every team has 11 offensive and 11 or 12 defensive starters with names, and every final game has a box file.

### Plugin (1.9.0)

`game.php` (Keys to the game with Players to watch, the lineups on upcoming games, the box score on finals), a new `team-players.php` view routed for `?view=players&team=`, the lineup board as a shared renderer (`DBD_Marks::lineup()` or a partial) used by both, `dbd.css`, the tab pill measured again on load (the mock showed it can be set before the fonts arrive), view-harness renders of an upcoming game, a final and a team page, and the sync allowlist.

### Left out

- **Personnel and formations from the play-by-play**: nflverse's 2026 play-by-play carries no personnel or formation columns, so the board shows each team's listed base set, not what it actually lines up in most.
- **Lineups for past games**: the board uses today's depth chart, so a final shows the box score instead.
- **Full defensive box scores** (tackles for every defender): the box score keeps defense to sacks and interceptions; the season lines on the board carry tackles.
- **Player pages for linemen and defenders**: their chips carry a tooltip, not a link.

### Acceptance (measured on the built pages)

Chiefs at Broncos shows both lineups as above with no overlapping chips at 375 and 1440; Colts at Chiefs shows the box score lines above; the Vikings page opens with the lineup, not the league's movers, and lists 19 players in four groups. No text under 11px; no horizontal scroll at 375.

Size: L (three parts, one new view, two data files). Status: signed off 2026-11-01 and built as 1.9.0.

## 33. The series and the records (scoped and mocked 2026-11-01, `mockup-v10/`)

From the Vikings' own game notes for Week 8 at Detroit, which Gene shared: of what that page has, the parts we can build from data we already download are the series history with the last meeting, and each team's record broken down. The mock is the live 1.9.0 Vikings at Lions page (`series-min-det.html`) with one new panel, **The series**, after Keys to the game.

### What the reader sees

- **The read**: who leads the series since 1999 and the current streak, then the last meeting, its date, place, score, starting quarterbacks and coaches. Vikings at Lions: "The Vikings lead the series 36–18 since 1999. They have won the last 2. Dec 25, 2025 (Christmas), at U.S. Bank Stadium: the Vikings won 23–10. Max Brosmer started at quarterback for the Vikings and Jared Goff for the Lions; Kevin O'Connell and Dan Campbell coached."
- **Four numbers**: the first-named team's record at home (Vikings 21–6) and on the road (15–12), most points by each side (Vikings 42 in 2007, Lions 36 in 2002) and the biggest win each way (Vikings by 32 in 2007, Lions by 22 in 2024). Playoff meetings, when there are any, get their own line.
- **The last five meetings**: season and week, the score with the winner in bold, and "playoffs" or "OT" where it applies; a meeting this season links to that game's page and its box score.
- **This season's records, side by side**: overall, division, conference, other conference, home, away, the last five as W/L marks, the streak, and points scored and allowed a game. Checked against the Vikings' notes: Vikings 6–0 (division 2–0, conference 4–0, other conference 2–0, home 3–0, away 3–0), Lions 4–2. The team players page carries the same breakdown as one line under its title.

### Data

- nflverse's game list (`games.csv`, which the build already downloads for the schedule) has every game since 1999 with scores, site, overtime, starting quarterbacks, coaches and stadium. Three franchises moved in that span and count as one team each under today's code (Oakland and Las Vegas, San Diego and the Los Angeles Chargers, St. Louis and the Los Angeles Rams).
- The build writes **`series.json`**: for every pair of teams on this season's schedule, the series since 1999 (record, home and road, playoffs, streak, most points and biggest win each way, the last five meetings, the last meeting's quarterbacks, coaches and stadium), and for every team this season's record breakdown. About 120 KB.
- The sync allowlist gains `series.json`, so the panel appears after the release is live and a sync has run, with "Sync now" after the upload (the lesson from 1.9.0: the data build pings the site while it still runs the old plugin).

### Left out

- **The all-time series**: nflverse's game list starts in 1999, so the panel says "since 1999". The Vikings' notes have the all-time record (82–45–2); ours reads 36–18.
- **The last meeting's player notes** (the Vikings' "six takeaways" and Jordan Addison's 65-yard touchdown run): those need that game's play-by-play, which the site keeps only for this season. A meeting earlier this season links to our box score instead.
- **Storylines and milestones** (a coach's 50th win, a first 7–0 start since 2000): a separate idea for later.
- **Season leaders side by side**: Players to watch already covers it.

### Plugin

`game.php` (the panel), `teamplayers.php` (the record line), `DBD_Data::series()`, the CSS, the view harness, and the sync allowlist. The build check confirms every scheduled pair has a series record and every team a breakdown that adds up to its games played.

### Acceptance

Vikings at Lions shows 36–18, 21–6 and 15–12, the 23–10 Christmas meeting, and the records above; no overflow at 375 (the records table measures 301px in a 301px panel in the mock).

Size: S to M. Status: signed off 2026-11-01 and built as 1.10.0.

## 34. The fantasy lens (scoped and mocked 2026-11-01, `mockup-v11/`)

Roadmap 2 slice 6. Fantasy points for every quarterback, running back, receiver and tight end, in the three common formats, on the pages people already use. The mock is the live 1.10.0 site with the new parts outlined: Justin Jefferson's page (`fantasy-player.html`), the Players index (`fantasy-index.html`) and the Matchups page (`fantasy-matchups.html`).

### What the reader sees

- **A format switch: Standard, Half PPR, PPR.** Half PPR is the default. The choice is remembered on that device and carries to every page, so someone who plays PPR sets it once.
- **Player page, a Fantasy panel** in "How good is he", after the Scorecard, for QB, RB, WR and TE:
  - **The read**: "Jefferson scores 12.1 half-PPR points a game, WR20 of 147 WRs with enough games. Most weeks land between 6.0 and 18.1; 1 boom week (16+) and 2 busts (under 6.5). This week the Lions allow the 3rd-most half-PPR points to WRs, 31.6 a game."
  - **Four numbers**: points a game with its rank, season total with its rank and games, most weeks (his 20th to 80th percentile game), and booms and busts.
  - **Every week of the season as a bar**: green on a boom week, red on a bust, × for a game he missed, a dashed tick for the bye, a flat stub for weeks still to come. A dashed line marks the starter line, the points a game of the QB12, RB24, WR24 or TE12 (the last weekly starter in a 12-team league). Hovering a bar shows the week, the opponent and the points.
  - The short version at the top of the page gains a Fantasy line.
- **Players index**: a sortable **Fpts/g** column with the position rank under it, and the filter bar regrouped so it reads in one order (the old bar scattered team, position, search and the new switch across the panel). The top line holds what you're looking for: Search (wide, first), Position, then Fantasy scoring at the right. Team sits on its own line below a hairline, with all 32 logos. On phones the same order stacks: search full width, position, scoring, then the team grid.
- **Matchups page, Fantasy matchups**: every game left this week, each offense against the defense it faces, with that defense's rank in points allowed to QBs, RBs, WRs and TEs. 1st to 8th (allows the most) is green, a soft matchup; 25th to 32nd is red, a tough one. Hovering shows points allowed a game. On phones the defense's nickname drops and the table fits 375px without scrolling.
- **Compare** (described, not mocked): a Fantasy tab with the two players' weekly bars overlaid and their four numbers side by side.

### Thresholds

Boom and bust lines are set in PPR and scaled to the other formats, because a reception is worth less there:

| | QB | RB | WR | TE |
|---|---|---|---|---|
| Boom (PPR / half / standard) | 25 / 25 / 25 | 20 / 16 / 12 | 20 / 16 / 12 | 15 / 12 / 9 |
| Bust (PPR / half / standard) | 12 / 12 / 12 | 8 / 6.5 / 5 | 8 / 6.5 / 5 | 5 / 4 / 3 |

Quarterbacks catch no passes, so theirs stay the same in every format. Ranks by points a game count players with at least half the games of the most-played player at the position, so a one-game wonder doesn't rank first.

### Data

- nflverse's weekly player stats, which the build already downloads, have `fantasy_points` (standard) and `fantasy_points_ppr`. Half PPR is the average of the two. These are nflverse's standard scoring (6-point rushing and receiving touchdowns, 4-point passing touchdowns, minus 2 for an interception or a lost fumble).
- `WEEK_FIELDS` gains both fields, so every week in the player files carries them.
- Each player file gains a `fantasy` block: per format the total, games, points a game, most-weeks range, booms, busts and both ranks.
- Index rows gain points a game and position rank per format.
- A new **`fantasy.json`**: per defense, position and format, points allowed a game and the rank, plus the starter line per position and format. About 20 KB.
- The sync allowlist gains `fantasy.json`; as with 1.9.0 and 1.10.0, press "Sync now" after uploading.

### Left out

- **Kickers and defenses**: nflverse has no team-defense fantasy scoring, and kicker scoring varies by league.
- **Custom scoring** (6-point passing touchdowns, bonuses, TE premium): the three formats cover most leagues; a scoring editor is a later idea.
- **Projections and start/sit advice**: everything here is what happened, not a forecast.
- **Rest-of-season strength of schedule**: possible later from the same `fantasy.json`.

### Plugin

`player.php` (the panel and the short-version line), `players.php` and `players.js` (the column and switch), `game.php` or the matchups view (the grid), `compare.php` (the tab), `DBD_Data::fantasy()`, a small `DBD_Fantasy` class for the read and the thresholds, `dbd-site.js` (the remembered format), the CSS, the view harness, and the sync allowlist. The build check confirms every ranked player has all three formats, half PPR sits between standard and PPR for every week, and all 32 defenses have points allowed at all four positions.

### Acceptance

Jefferson half PPR: 12.1 a game, WR20, 60.6 total (WR27), most weeks 6.0–18.1, 1 boom and 2 busts, Week 4 a miss and Week 6 the bye. Josh Allen QB1 at 26.8. Jahmyr Gibbs RB1 at 25.8. Detroit allows WRs 31.6 half-PPR points a game, the 3rd-most. No overflow at 375 on all three pages; no text under 11px.

Size: M. Status: signed off 2026-11-01 and built as 1.11.0.

## 35. Player hero side card and the Playstyle pane (scoped and mocked 2026-11-01, `mockup-v12/`)

Gene flagged two parts of the player page as needing UX work (Kyler Murray's page). The mock is the live 1.11.0 pages for Murray (`hero-00-0035228.html`) and Justin Jefferson (`hero-00-0036322.html`) with the two parts changed.

### Hero side column

Today the column right of the photo is five loose items stacked and right-aligned: the team mark and name, a snaps pill, a Share card pill, the Compare button, and "Players like him" chips that wrap raggedly. It becomes one card, 272px wide, left-aligned inside:

- **The team** on top: the logo, "Vikings offense" (links to the team), and "83% of snaps" as a muted line under the name instead of a pill.
- **Two equal actions** side by side, the same height: Compare (solid) and Share card (outline).
- **Players like him** under a hairline, as a list: each row is the team mark, the name, and "Compare →", so the three read as choices rather than tags.

On phones the card spans the width under the name and photo, in the same order.

### Playstyle pane

Today the read and tags sit in a narrow left column beside the eight trait bars. The bars run much taller, so the left column leaves a large empty block, and the tags crowd the read. Instead:

- **The read across the top** at reading width (14px), with the tags on their own row below it and a hairline under them.
- **The eight traits in two columns of four**, each column with a header: Trait · League (the line is the median) · Him · Pctl. Wide panels show two columns; under 820px it is one column with one header. Percentile colors are kept (green high, red low).

### Plugin

`player.php` (the hero column markup and the Playstyle pane markup) and `dbd.css`. No data change and no new files. The share card is unaffected.

### Acceptance

Murray and Jefferson match the mock at 1440, 660 and 375; no empty block under the Playstyle read at any width; no horizontal scroll at 375; the Compare button still feeds the compare tray (it keeps its id).

Gene's sign-off note: make the tags significantly larger or more visually interesting. Each tag becomes a small card: an arrow in a circle for which end of the league he sits at (filled in the team color at the top, outlined at the bottom), the tag in 16px display type, and the stat behind it underneath ("Scrambles 10% · 91st pctl"). The third-down and red-zone tags compare him with his own overall share, not the league, so they take ↗/↘ in a dashed circle instead. On phones each tag card is full width.

Size: S. Status: signed off 2026-11-01 and built as 1.11.1.

## 36. My team (scoped and mocked 2026-11-01, `mockup-v13/`)

Roadmap 2 slice 7 (Gene's): "Here is my lineup; show me everything about it." A new page that lays out the players someone follows as a fantasy lineup, with this week's matchup, status, snap trend and fantasy pace for each, and one click to the player page or a comparison. The mock is built from this season's data through Week 8 inside the live 1.11.1 shell: a sample team of 14 (`myteam.html`), the empty page (`myteam-empty.html`), and the new button on Justin Jefferson's page (`player-button.html`).

### What the reader sees

- **Add a player**: a search box (name, team or number) with suggestions as you type, the same matching as the Players index. The Fantasy scoring switch sits beside it, and Copy link and Clear at the right. A team holds up to 20 players.
- **This week**: a read and four numbers for the best lineup. The sample: "Your best lineup this week starts 7 players who average 145.8 half-PPR points a week together. Isaiah Likely is on bye and DeVonta Smith is ruled out, so the lineup works around them." The numbers: starters' points a week, on bye, ruled out, soft matchups (of 7).
- **Lineup**: QB, RB, RB, WR, WR, TE and FLEX, then the bench. Each row, in the player's team color down the left edge:
  - **Player**: headshot, name (to the player page), team and position, and the injury report line when there is one ("Full · Shoulder", "Out · Hamstring", "DNP · rest"). Bye and Out flags on the right of the name.
  - **Week 8**: the opponent with its logo and kickoff in your time, and the opponent's rank in points allowed to his position ("3rd-fewest", green for a soft matchup, red for a tough one). A game already played shows "Final · 18.4 pts"; a bye says Bye.
  - **Snaps**: his last six weeks as a sparkline and his latest share.
  - **Points a game**: in the chosen format, with the position rank, and his last three games with ▲ or ▼ when they run two points above or below his average.
  - **Actions**: to the player page, and remove.
- **Compare links** in the lineup header: "Compare your quarterbacks", "your backs", "your receivers", each opening Compare with your top three at that group.
- **On phones** each row becomes a card: slot on the left, player on top, the matchup below, snaps and points on the last line. No sideways scroll at 375.
- **The empty page**: a short explanation, the search box, and a link to a sample team.
- **Player pages** gain a third button in the side card, under Compare and Share card: "+ My team", which becomes "✓ On My team" when he is on it.

### How the lineup is chosen

Each slot takes your highest scorer by points a game in the chosen format, skipping players on bye this week and players ruled out (Out or Doubtful) on the injury report. FLEX takes the best remaining back, receiver or tight end. Everyone else is on the bench, sorted the same way. A player whose game this week is already final still starts, with his points shown.

### Saving and sharing

- The team lives in the address bar: `?myteam=id,id,…` (player ids). That is the share link and the page the server renders, so a shared link opens the same team on any device.
- It is also saved on the device (`localStorage`, key `dbd-myteam`). Opening `?view=myteam` with nothing in the address restores the saved team.
- The "+ My team" button on a player page adds to or removes from the saved team without leaving the page.
- The page is marked noindex: it is personal.

### Data

Nothing new. Everything comes from files the site already has: the Players index (points a game, ranks, status, snap share), the player files (weekly lines and snaps for the sparkline and the last three), the schedule (opponent, kickoff, finals, byes) and `fantasy.json` (points allowed and ranks).

### Plugin

The router (`myteam` parameter and `?view=myteam`), a new `myteam.php` view, a small `DBD_MyTeam` helper for the lineup and the read, `myteam.js` (search, add, remove, copy link, restore from the device), the "+ My team" button in `player.php` and `player.js`, the CSS, and the view harness (the build check renders the sample team from fresh data).

### Left out

- **Choosing your own starters.** The lineup is the best one by points a game; a later pass could let you tap a bench player to start him.
- **Other lineup shapes** (two QBs, a second FLEX, kickers and defenses). One standard lineup for now.
- **Projections.** Points a game is what happened, not a forecast, as in §34.
- **Accounts or syncing between devices.** The link is the way to move a team.

### Acceptance

The sample team renders as mocked: Allen at QB, Gibbs and Walker at RB, Lamb and Nacua at WR, McBride at TE and Robinson at FLEX in half PPR, starters 145.8 a week, Likely on bye and Smith out; a shared `?myteam=` link opens the same team; no overflow at 375.

Built with one addition: opening a shared `?myteam=` link that differs from the team saved on the device shows that team with a bar ("This is a shared team"), and the saved team is kept until the reader chooses Save this as my team, so a friend's link never overwrites yours.

Size: M to L. Status: signed off 2026-11-01 and built as 1.12.0.

Addendum (Gene, 2026-11-01, after 1.12.0 went live): a My team button by each player on the Players index. Built as 1.12.1: a round + at the end of every row, a green check once he is on the team, pinned to the right edge so it stays in reach when the table scrolls sideways on a phone. The player page button and the row buttons share one delegated handler in `dbd-site.js` (`[data-mtid]`), and `players.js` re-marks redrawn rows.

Second addendum (Gene, 2026-11-01): "beside each empty slot, put a text search box so I can add a player, but first show a + icon and have that open up the search field in-line." Built in 1.12.1: an empty slot shows a dashed round + and "Empty: add a TE"; the + opens a search box in the row, limited to the slot's positions (FLEX: RB, WR, TE), with the same keyboard and mouse handling as the main search (one `wire()` function in `myteam.js` serves both). Escape, or leaving the box empty, puts the + back. The empty page now shows the empty lineup under Start your team. The left nav link is Gene's to add in the Divi Text module: `<li><a href="/?view=myteam">My team</a></li>`.

## 37. Leaders (scoped 2026-11-01; Gene: "scope and build", so no separate mock)

Roadmap 2 slice 8. Who leads the league in what this site measures? A new page, `?view=leaders`, with a board for every Scorecard stat, every Playstyle trait and the fantasy numbers, each one click from a full ranked list with position and minimum-usage filters.

### What the reader sees

- **Four tabs**: Fantasy (the default), Receivers and tight ends, Backs, Quarterbacks. Each tab is its own address (`?view=leaders&g=rec`), so it can be linked and shared.
- **Fantasy**: the Standard / Half PPR / PPR switch (remembered, §34), then boards for points a game at QB, RB, WR and TE, season points, boom weeks and highest floor (his 20th-percentile game). Points-a-game boards count players with enough games, the same pool the position ranks use.
- **Receivers, backs and quarterbacks**: two bands that match the player page. "How good" has one board per Scorecard stat (eight per group); "How he's used" has one per Playstyle trait (eight per group). The receivers tab has an All / WR / TE switch.
- **Each board** is a card with the top ten: rank (ties shown as T-), headshot, name to the player page, team, and the value in the same format as the player page. Lower-is-better stats (drop rate, sack rate, INT rate) rank lowest first and say so. A footer links to the full board.
- **The full board** (`?view=leaders&b=rec.g.tshare`): every player at or above a usage floor, ranked, with team, position, the value and his usage (targets, touches or attempts). Filters: position (receivers: All / WR / TE) and minimum usage. The default is the qualified pool the grades use (15 targets, 30 touches, 50 attempts), with two lower steps (10 and 5 targets; 20 and 10 touches; 35 and 20 attempts). Ranks renumber as the filters change. Fantasy full boards list every qualified player at the position in all three formats.
- **On phones** the boards stack in one column and the full board fits 375 without sideways scroll.

### Data

- The build writes **`players/leaders.json`**: for each group, every player above the usage floor with each Scorecard metric and Playstyle trait value, his usage and whether he qualifies; for fantasy, each format's points a game by position (qualified), season points, boom weeks and floor; and a small players table (name, team, position, number, photo). About 150 KB.
- Labels, formats and lower-is-better flags come from the plugin's existing definitions, so the board names match the player page exactly.
- The sync allowlist gains `players/leaders.json`; press Sync now after uploading.

### Plugin

`DBD_Leaders` (boards, cards, full board), a `leaders.php` view, the router (`view=leaders`, `g=`, `b=`), `leaders.js` (position switch, usage filter, renumbering), the CSS, the view harness and both CI checks. Also in this release: My team links use an encoded comma (`%2C`), so adding or removing a player no longer takes WordPress's extra redirect.

### Left out

- Defense leaders (that is the defensive half, slice 9).
- Win probability added (WPA) and best plays (week in review, slice 10).
- Past seasons (the season archive, slice 14).

### Acceptance

Fantasy tab in half PPR: Josh Allen leads QBs at 26.8, Jahmyr Gibbs RBs at 25.8, Jaxon Smith-Njigba WRs at 23.9, Brock Bowers TEs at 15.7 (through Week 8). Receivers, target share: the leader's value matches his Scorecard. Drop rate ranks lowest first. The full board's usage filter changes the count and renumbers. No overflow at 375.

Size: M. Status: built as 1.13.0.

Addendum (Gene, 2026-11-01): "we need to separate the WR's and TE's … most fantasy leagues treat them as different scoring/ranking positions." Built in 1.13.1: the Receivers and tight ends tab becomes two tabs, Wide receivers and Tight ends, each ranking only its own position (same 15-target pool, same sixteen boards); the All / WR / TE switch is gone. Full boards are `wr.*` and `te.*`; `rec.*` links and `g=rec` open the wide receivers. The player page Scorecard still grades receivers and tight ends in one pool; splitting that pool is a separate, larger change.

## 38. Wide receivers and tight ends in separate pools (Gene, 2026-11-01: "we need to separate them")

After the Leaders split (§37 addendum), the player pages still graded a receiver against wide receivers and tight ends together ("17th of 136 receivers and tight ends"). Fantasy leagues rank them as different positions, so every league comparison now does too.

### What changes for the reader

- **Player pages**: the Scorecard, the hero tile ranks, the Playstyle percentiles, the EPA split ranks and the trend yardsticks compare a wide receiver with wide receivers and a tight end with tight ends ("among 98 wide receivers with 15+ targets"; "among 38 tight ends"). The stats, labels and charts are the same.
- **Leaders**: the Wide receivers and Tight ends tabs read their own pools from the data.
- **Compare**: a wide receiver compares with wide receivers and a tight end with tight ends; adding the other position is left out with the existing note. Players like him suggests the same position.
- **My team**: "Compare your wide receivers" and "Compare your tight ends" replace "Compare your receivers".
- **The share card**: grades among his own position.

### How

- The build gives every player's grades a kind (`rec`, `rb`, `qb`: which stats apply, unchanged) and a pool (`wr`, `te`, `rb`, `qb`: who he ranks against). Distributions, Playstyle pools, trend quartiles, EPA split percentiles and tile ranks are computed per pool. The qualifier stays 15 targets for both.
- `league.json` has `wr`, `te`, `rb` and `qb` groups, plus the combined `rec` group the 1.13 plugin reads; `leaders.json` likewise keeps a combined `rec`. So the live site keeps grading until 1.14.0 is installed, and the new plugin falls back to the combined group if it meets an older file.
- In the plugin, `DBD_Grades` gains `pool_of()` and `kind()`. Definition lookups take a pool or a kind; league lookups take the pool.

### Acceptance

The build check confirms the wr and te pools add up to the combined pool, every WR and TE carries his own pool, the Leaders WR and TE boards hold only their position, and Justin Jefferson's page reads "among … wide receivers".

Size: M. Status: built as 1.14.0.

## 39. The defensive half (scoped and mocked 2026-11-01, `mockup-v14/`)

Roadmap 2 slice 9 (Gene's): "What does this defense allow, and how?" Gene: "scope and mock the defense stuff, go deep." The site describes only offenses; every defensive number today is a supporting figure (the defense chip on a player's This week panel, the matchup ranks on a game page, fantasy points allowed). This slice gives every team a **Defense tab** as deep as a player page. The mock is the **Vikings' Defense tab** (`def-MIN.html`), built from this season's nflverse files through Week 8 (`src/defcalc.py` computes all 32 defenses so every rank is real) inside the live 1.14.0 team page shell, with the existing play explorer run on the 339 plays the Vikings defended. The Vikings are the league's best defense this season, which makes them a good test of the reads.

### What nflverse has for the defense (inventory, 2026)

- **Play-by-play** (372 columns): the defending team on every snap, EPA, success, air yards and side, run lane and gap, expected completion (CPOE) and expected pass rate, and every defensive event with the player: solo and assisted tackles, tackles for loss, sacks and half sacks, QB hits, passes defended, interceptions, forced fumbles and recoveries, penalties.
- **FTN charting** (already downloaded for the offense): blitzers, pass rushers and defenders in the box on every snap; play action, screens, motion and RPOs faced; interception-worthy throws, contested balls.
- **PFR advanced defense** (`advstats_week_def`, new to the build): per defender per week, targets and completions allowed in coverage, yards, touchdowns and passer rating allowed, depth of target, yards after the catch, blitzes, hurries, QB hits, sacks, pressures, tackles and missed tackles.
- **Player stats** (already downloaded): every defender's weekly line (tackles, TFL, sacks, QB hits, INT, PD, forced fumbles, defensive TDs).
- **Snap counts** (already downloaded): defensive snaps and share per player per game.
- **Not available for 2026**: the participation file (coverage type, man or zone, defensive personnel, offensive formation). Nothing in the tab depends on it.

### What the reader sees

The team page gets an **Offense | Defense** switch under the title (`?team=MIN&side=def`; the offense stays the default). The Defense tab:

- **Title and hero tiles**: "Vikings defense", the record, and eight tiles ranked among 32: EPA allowed a play (−0.19, 1st), success allowed (35%, 1st), points allowed a game (12.3, 1st), takeaways (11, 3rd a game), sack rate (10.2%, 1st), pressure rate (39%, 1st), third downs (29%, 2nd), red zone (TD on 25% of trips, 1st).
- **The short version**: how good (1st in EPA allowed, and 0.20 a play below what the offenses they faced usually manage, also 1st); how they play (a 71% blitz rate, 1st-most); where offenses find room (runs: 4.0 a carry, 15th; off left tackle 8.6 a carry); who hurt them most (Christian Watson, +6.9 EPA); next up (the opponent offense's rank).
- **How good is it**
  - **Scorecard**: the player page's Scorecard, for the defense against all 32: EPA a play, pass EPA a dropback, rush EPA a carry, success rate, explosive rate, yards a play, yards a carry, third downs, sack rate, pressure rate, QB hit rate, INT rate, red-zone TD rate, points per drive, takeaways a game, and EPA against expectation. League bars and percentiles, right is better for the defense.
  - **Game by game**: each game's EPA a play allowed against what that offense averages in its other games, on a diverging track (green when held below, red when it gave up more), with the result and a read ("held 6 of 6 below their usual; the biggest stop was Week 5 against the Saints"), and the strength of the offenses faced.
- **Where offenses find room** (four tabs)
  - **Pass by zone**: the player page's depth-by-direction grid (behind the line, short, intermediate, deep × left, middle, right), How often or EPA allowed against the league, with a read naming the soft spot and the lockdown zone, and CPOE allowed (−10.0, 1st).
  - **Runs by lane**: seven lanes from left end to right end over an offensive line: yards a carry, EPA, carries, the share of runs as a bar, tinted against the league.
  - **By position**: targets, yards and EPA per target allowed to wide receivers, tight ends and backs, ranked as the player pages quote them, and fantasy points allowed to every position in the chosen scoring (§34); then **Who hurt them most**, the opposing players with the most EPA against this defense.
  - **Situations**: by down, third down by distance (1 to 3, 4 to 6, 7+), the red zone, the two-minute drill, and score state, against the league, with a read on the biggest edge and the weakest spot.
- **How they play** (four cards, from FTN and PFR): **Pressure and the blitz** (blitz rate, pass rushers a dropback, EPA allowed with and without a blitz); **The box and the run** (box count, eight-man boxes, yards a carry into light and heavy boxes); **What offenses try against them** (pass rate over expected, CPOE allowed, play action and motion faced and what they gain); **Discipline and tackling** (penalties and the first downs they gave, missed tackle rate, takeaways). Each figure carries its rank of 32 and the league figure.
- **The defenders** (three tabs, by snap share): **The front** (snaps, pressures, sacks, QB hits, TFL, tackles, forced fumbles; a linebacker who rushes more than he covers is listed here), **Linebackers** (tackles, TFL, sacks, pressures, targets, passer rating allowed, missed tackles), **The secondary** (targets, catches allowed, yards, TD, passer rating allowed, INT, passes defended). Each tab has a one-line read (Dallas Turner leads the rush with 25 pressures; Isaiah Rodgers allows a 49.2 passer rating on 23 targets). Defenders have no pages of their own; their jersey tile stands in for a headshot.
- **Every snap they defended**: the existing play explorer in a defense mode on the plays the team defended: games strip, filters, drive chart, pass and run map, situations, tendencies, play detail, and "Who got the ball against them". Labels follow the defense ("EPA allowed / play", "good defenses hold under 40%", the defense's own end zone on the drive chart).
- **On phones** every band stacks; the grid, lanes, tables and cards fit 375 without sideways scroll, and the run lanes use two-letter labels so no text falls under 11px.

### Elsewhere on the site

- A player's **This week** panel and the game page's matchup ranks link the defense chip to that defense's tab.
- **Leaders** gains a **Defenses** tab: the 32 teams ranked on each Scorecard stat, from the same league file.
- The hub standings' DEF rank links to the tab.

### Data

- The build adds **PFR advanced defense** (`advstats_week_def_{season}.csv`) to its downloads, and writes:
  - **`defense/{TEAM}.json`** per team (about 25 KB): the tiles, Scorecard values, game-by-game rows, the pass grid, run lanes, position and fantasy allowed (from metrics and fantasy.json), who hurt them, situations, the style cards, discipline, and the defenders (stats, PFR coverage and pressure, snap share).
  - **`defense/league.json`**: the 32-team distributions and ranks for every Scorecard and style figure, the league pass grid, lanes and situations, and the strength of schedule.
  - **`plays/def/{TEAM}.json`** per team: the explorer's play rows for the snaps the team defended, in the offense file's format (about 85 KB for the Vikings).
- The sync allowlist gains `defense/[A-Z]{2,3}`, `defense/league` and `plays/def/[A-Z]{2,3}`. From 1.14.0 the plugin syncs itself after an update, so the new files arrive without pressing Sync now.
- The build check validates all 32 defense files (ranks 1 to 32 with no gaps, the grid and lanes summing to the plays they describe, every defender on the team's roster) and renders the Vikings' tab from fresh data.

### Plugin

The router (`side=def` on a team), `team.php` (the switch, and the defense view in `views/defense.php`), a `DBD_Defense` class (tiles, Scorecard, game by game, grid, lanes, positions, situations, style, defenders), `team-explorer.js` (a defense mode: labels, field side, reads), the Leaders Defenses tab, the This week and game page links, the CSS, the view harness and both CI checks. SEO: "Vikings defense" title and description; the defense tab is indexable.

### Left out

- **Coverage type and personnel** (man or zone, nickel or base): nflverse has no 2026 participation file.
- **Defender pages**: defenders appear in the tab's tables; pages of their own are a later idea.
- **Defensive player boards on Leaders** (sacks, pressures, passer rating allowed): possible from the same files, a follow-on.
- **Opponent-adjusting every figure**: only EPA a play is adjusted (EPA against expectation); the rest are raw.
- **Special teams**.

### Acceptance

The Vikings' tab matches the mock: EPA allowed −0.19 a play, 1st; blitz rate 71%, 1st-most; pressure rate 39%, 1st; yards a carry 4.0, 15th, and 8.6 off left tackle; held 6 of 6 offenses below their usual; CPOE allowed −10.0, 1st; Dallas Turner 25 pressures; Isaiah Rodgers a 49.2 passer rating on 23 targets. The switch moves between offense and defense; the explorer runs on the defended plays; no overflow at 375 and no text under 11px.

Size: L (one release). Status: signed off 2026-11-01 and built as 1.15.0.

## 40. Week in review (scoped and mocked 2026-11-01, `mockup-v15/`)

Roadmap 2, slice 10. A new page, `?view=week&week=N`, that answers **what happened this week?** in one place. Today the answer is scattered: the scoreboard is on the matchups page, each game's swings are on its own game page, movers sit on the Players page, and nothing ranks the week's plays, offenses or players. The mock is two real weeks built from the site's own published data (`mockup-v15/week-7.html`, a finished week; `week-8.html`, a week with five games still to play) inside the live 1.15.2 shell.

### What the reader sees

| Part | What it shows | Week 7 (mock) |
|---|---|---|
| **Title and week picker** | "Week 7 in review", the dates, the byes, a badge with how many games are final. The site's existing week tabs list every week with a final game; a week with games still to play carries a red dot | Oct 22 to Oct 26 · 14 games · byes BUF, JAX, LAC, WAS · 14 of 14 final |
| **The short version** | Six lines in the takeaways voice, each linking to its game or section: the **upset** (the longest odds a winner overcame at kickoff), the **comeback** (the lowest a winner fell), the **wildest** game (most lead changes), the **best offense** and **best defense** by EPA a play against their usual, and the **player** of the week by EPA. A week in progress says "so far" | Giants beat the Texans as a 22% underdog; Bengals came back from 14% against the Ravens; Joe Burrow +19.4 EPA |
| **The games** | Six chips (games final, overtime, comebacks, upsets, points, biggest swing), then a card per game: the score with the winner bold, a small win-probability line drawn from the winner's side (above the dashed middle in the winner's color they were favored, below it in grey they were behind), the biggest swing and its clock, and tags: **Upset · 22% at kickoff**, **Comeback from 14%**, **Overtime**, **Led all the way**, **Tie**. Hover shows the kickoff favorite, lead changes and the swing; a click opens the game page. A switch orders the cards by kickoff or by drama. Games not yet played show the kickoff time and the line | 632 points, 4 comebacks, 4 upsets, biggest swing 22 |
| **The plays** | Two ranked lists side by side. **The biggest swings**: the ten largest win-probability swings of the week (from each game's top five), with the team it helped, the clock, the matchup, the cleaned description, the points and "before → after" with a bar in the team's color. **The best plays by EPA**: the ten biggest single-snap EPA plays, with the player linking to his page | Swings led by D.Watson to H.Fannin at Q4 0:28 (+22); EPA led by D.Maye to R.Stevenson for 48 yards (+6.5) |
| **Teams** | A tabbed panel, Offenses and Defenses: every team that played, ranked by EPA a play this week (allowed, for defenses), with the result, a diverging bar, and "vs usual" against the same team's average in its other games | Bengals +0.33 (+0.25 vs usual), Cowboys +0.32, Dolphins +0.28 |
| **Players** | Leaders-style cards: the top eight quarterbacks, backs, wide receivers and tight ends by EPA (passing plus rushing for quarterbacks, rushing plus receiving for backs, receiving for the rest), each with his line ("22/30, 292 yds, 4 TD"); and the week's top fantasy scorers with the site's Standard, Half and PPR switch | Burrow, Malik Willis, Sam Darnold; Tony Pollard 35.0 half PPR (three touchdowns on a negative-EPA day) |
| **Movers** | The Players page's Movers panel, for this week. A week with games still to play says movers appear once every game is final | the live Week 7 panel |

### Rules

- **The default week** is the most recent week with a final game, so Sunday night shows Sunday. While games remain, the badge reads "9 of 14 final", the short version says "so far", and movers wait for the last game.
- **Upset:** the winner was under 50% at kickoff (nflverse's spread-adjusted model). **Comeback:** the winner fell below 25% at some point in regulation. **Led all the way:** the winner never fell to 50% or below and there was no overtime. **Lead changes** count the score changing hands, not the model crossing 50%.
- **Swings** come from each game's top five on the game page, so they are the same numbers. A kneel-down that ends a tied regulation is left out (the model moving to 50% is not a play that swung it).
- **"Vs usual"** compares this week with the team's average in its other games this season, as the defense tab does.
- **Lines and fantasy** come from the box score file. When nflverse's weekly stats trail the play-by-play (as on Sunday nights), lines are counted from the plays (1.15.2) and those games' fantasy points carry an asterisk: they leave out fumbles and two-point tries until the stats arrive, usually by the next morning. A note says how many games this applies to.

### Data

- **Build:** one file per week with a final game, **`week/w{N}.json`** (about 25 KB): the games (score, tags, the winner-side line sampled to about 40 points, kickoff chance, low point, lead changes, biggest swing), the top ten swings, the top ten EPA plays, every team's offense and defense EPA a play with their usual, the top eight per position by EPA with their lines, the top sixteen fantasy scorers per format, and whether the week is complete. The movers for each complete week are computed by the movers rule and stored in the same file, so past weeks keep theirs.
- **Sync:** the allowlist gains `week/w\d{1,2}`. 1.16.0 must be live before the files arrive (the auto-sync after update handles it).
- **Build check:** every week with a final game has a file; each file's games match the schedule; swings and plays are sorted and capped at ten; every team that played appears once in teams; Week 7 renders from fresh data with no empty section.

### Plugin (1.16.0)

The router (`view=week`, `week`), `views/week.php` and a `DBD_Week` class (short version, scoreboard, plays, teams, players, movers), a small `week.js` for the order switch (pane tabs, tooltips and the fantasy switch already live in dbd-site.js), the CSS, SEO ("Week 7 in review" title and description, indexable, canonical with the week), the view harness and CI render. Links in: the matchups page gets "Week N in review" for any week with a final game (the game page's breadcrumb already links to its week). **Gene's sidebar:** a "Week in review" link (`/?view=week`) under Explore.

### Left out

- **Live in-game updates:** the data is nightly.
- **The share cards** the roadmap row mentioned: the cards are season cards; a week card is a polish-release idea.
- **Defensive players of the week** (sacks, takeaways): the weekly defensive stats are there, a follow-on.
- **Injuries of the week:** needs last week's report kept by the build.
- **A hub card:** that is the hub refresh, slice 11.

### Acceptance

Week 7 matches the mock: 14 of 14 final, 632 points, 4 comebacks, 4 upsets, biggest swing 22 points; Giants over Texans as a 22% underdog; Bengals back from 14%; best offense Bengals +0.33; Joe Burrow +19.4 EPA; Movers panel present. Week 8 in progress shows "9 of 14 final", upcoming games with kickoff times, the play-by-play note and asterisked fantasy points, and no Movers. The order switch works; no horizontal scroll at 375; no text under 11px; checked at 1440 and 375.

Size: M. Status: signed off 2026-11-01 and built as 1.16.0. Build note: the movers code became a function of the week, so each complete week's file keeps its own movers; the Players page and the week page share one movers panel (`DBD_Week::movers`).

## 41. Hub refresh (scoped and mocked 2026-11-01, `mockup-v16/`)

Roadmap 2, slice 11. The hub answers **what should I look at today?** It's the front door, and today it shows the game of the week, the score strip and the division tables, with nothing about players, fantasy, movers, the week in review or the playoff race. Everything built since 1.4 lives one click deeper. This slice brings the best of it to the front, from data the site already publishes. The mock is the live 1.16.0 hub with the new bands added and outlined: `mockup-v16/hub.html` (My team empty) and `hub-team.html` (a saved team), on Week 8 with 10 of 14 games final.

### What stays

The hero, the game of the week and the score strip, unchanged, then the link to the full slate.

### What's new, in order

| Band | What it shows | Week 8 (mock) |
|---|---|---|
| **The week so far** (or **Last week** once the week is complete and the next has no final) | From `week/w{N}.json`: three lines of the short version (upset, comeback, player; when one game was both the upset and the comeback it is said once and the wildest game takes the slot), the three biggest swings, and a link to the week in review | Cardinals over the Cowboys 33–30, a 23% underdog down to 2%; Raiders at Jets, five lead changes; Kirk Cousins +18.4 EPA |
| **Still to play** | A card for every game left this week except the game of the week: kickoff (local time), line and total; each team's record and its offense and defense rank (EPA a play); the game's **biggest edge**, the same read the game page leads with, naming which offense it favors; one **fantasy** line, the softest position matchup in the game in half-PPR points allowed; a link to the matchup. Early in the week, when every game is still to play, the six with the biggest edges show, with a link to the full slate | Chiefs at Broncos "Run it at them"; Patriots at Dolphins "Throw it"; Bears at Seahawks "Wideouts feast" |
| **Players** | Three cards: **Movers** (the latest complete week's four biggest climbs and four biggest drops in snap share, linking to the full panel), **Fantasy leaders** (points a game, the top two at each position, with the site's Standard, Half PPR and PPR switch, linking to Leaders), and **My team**: with a saved team, each player with this week's opponent (or "bye", or "final"), linking to My team; without one, a short pitch and a Build my team button | J.J. McCarthy +69 points of snaps; Josh Allen 26.8 a game |
| **Standings** | Two tabs. **Playoff picture** (new, the default): per conference, seeds 1 to 7 if the season ended today (the four division leaders, then the three best records left) with record and point differential, then "In the hunt" (teams within one game of the 7th seed, with how far back), then the rest on one line. **Divisions**: today's tables, unchanged | AFC: Bills, Chiefs, Steelers, Jaguars, Bengals, Broncos, Browns; Patriots ½ game back |

### Rules

- **Seeding** goes by record, then point differential. The NFL's own tiebreakers (head to head, division record, conference record, strength of victory) are not applied; the note under the tab says so, and that a tie on record can land the other way. Ties count as half a win.
- **Games back** from the 7th seed: (wins behind plus losses ahead) over two, in halves.
- **The week band** uses the current week when it has a final game, otherwise the week before.
- **My team** reads the saved team from this device (`dbd-myteam`, as My team does). The hub ships a small map of the skill players' names, teams and positions (about 20 KB, only when a team is saved: it's loaded by the card's script, not inlined) so the card can draw the lineup without the full player index.

### Data and plugin (1.17.0)

No new data: the week files, movers, leaders, fantasy and metrics files are all published. The plugin gains `DBD_Hub` (week band, game cards, players row, playoff picture), a small JSON file for the My team card (`players/mini.json`, written by the build: `{id: [name, team, pos, num]}` for every indexed player), `hub.js` for the My team card, CSS, and a harness render of the hub in both build and plugin checks. Sync allowlist gains `players/mini`.

### Left out

- **The NFL's full tiebreakers**, and clinching or elimination marks: worth doing properly later, alongside the season archive.
- **Live scores during games:** the data is nightly.
- **Injury news on the hub:** the player pages carry each week's report.
- **Personalising the game cards to My team's players:** the card shows the lineup; the deeper view is My team.

### Acceptance

The Week 8 hub matches the mock: the week band with the Cardinals line, the Raiders–Jets lead changes and Kirk Cousins; three still-to-play cards (Chiefs at Broncos, Patriots at Dolphins, Bears at Seahawks) with their edges and fantasy lines; Movers with McCarthy +69; fantasy leaders with Josh Allen 26.8; the playoff picture with the seeds above and the Patriots ½ game back; Divisions tab unchanged. No horizontal scroll at 375; no text under 11px; checked at 1440 and 375.

Size: M. Status: signed off 2026-11-01 and built as 1.17.0. Build note: the sidebar's Teams link (`/#dbd-teams`) now lands on the standings band rather than inside the hidden Divisions tab.

## 42. Compare, finished (scoped and mocked 2026-11-01, `mockup-v17/`)

Roadmap 2, slice 12. Compare was built at 1.3 and has fallen behind the player page: the playstyle bars, the trend lines and the career view were all deferred (§21, §23, §24), and the EPA breakdown (§29) and this week's matchup (§25) came after it. This slice brings each to compare, side by side, in the three slot colors. The mock is the live 1.17.0 compare page for **Justin Jefferson, Ja'Marr Chase and Puka Nacua** with five sections added and outlined (`mockup-v17/compare.html`). Every number is the site's published data. In the mock the play-map panels are blank only because a local file can't fetch the site's play files.

### What's new, and where it goes

| Section | Place | What it shows | Mock |
|---|---|---|---|
| **This week** | Under Who | Each player's next game (week, day, kickoff) and the defense at his position: where it ranks in half-PPR points allowed, green when soft (1st to 8th), red when tough (25th to 32nd) | Jefferson vs the Bills (allow the most WR points); Chase at the Falcons (12th-most); Nacua at the Commanders (7th-most) |
| **Playstyle** | After Where they rank | The eight traits as the rank rows already draw them: one league bar per trait with a marker per player and a dashed median, then each player's share and percentile. Above them, each player's up to three most extreme traits as the player page's tag cards | Jefferson ▲ Play-action target; Chase ▲ Red-zone guy; Nacua ▲ Third-down guy, ▲ Yards after the catch |
| **Where the EPA comes from** | Before Where the ball finds them | One read naming who gains most in the air, after the catch and who gives the most back; a diverging bar per player on one scale (gains right, losses left, a color per part); a table of each part's total, rate per target and percentile, best rate green | Chase +21.7 in the air; Nacua +30.5 after the catch; Chase −12.2 on incompletions |
| **The shape of their seasons** | Before Floor and ceiling | The player page's four trend metrics as small multiples: each player's trailing-three-game line in his color, single games as faint dots, over the league's middle half and median. Under each, each player's latest value | Targets: Nacua 13.7 a game over his last three |
| **Careers** | After Season stats | Yards a game season by season, one line per player, this season's dot hollow; then a row per player: seasons, games, catches, yards, TD, yards a game, best season, and this season against his career rate | Jefferson 8,782 yards in 99 games; Chase's best 2024 (1,708); Nacua's 2026 at 97.0, above his career rate |

### By position

Quarterbacks and backs get the same five sections with their own metrics: the player page's trait sets, EPA parts (quarterbacks: air, after the catch, incompletions, interceptions, sacks, scrambles, runs; backs: runs and receiving), trend metrics (dropbacks, pass yards, EPA a dropback, CPOE; touches, scrimmage yards, EPA a touch, targets) and career yards a game (passing; scrimmage). Tight ends compare with tight ends against the tight-end pool (§38).

### Rules

- **Pools:** percentiles are among qualifying players at the position, as on the player pages; a player short of the qualifier shows his values with "–" for the percentile.
- **Trend lines** pool rates over the three games (EPA a target is three games' EPA over three games' targets), as the player page does.
- **Careers** are regular season only, from each player's career file; the current season is marked with an asterisk and the week it runs through.
- **The charts** draw lines in SVG and put dots and labels in HTML placed by percent (as the game page's win probability does), so text stays 11px or larger at every width.

### Data and plugin (1.18.0)

No new data: player files carry `fp`, `ep` and the weekly lines; `league.json` carries the trait pools and per-game quartiles; career files are per team (up to three are read). The plugin adds the five sections to `compare.php` through a small `DBD_Compare` helper (rows, bars, charts), CSS, and harness checks for a receiver trio and a quarterback pair.

### Left out

- **A league-average ghost line** in the trend and career charts.
- **Comparing across seasons** (this year's player against last year's).
- **Comparing defenses.**

### Acceptance

The receiver trio matches the mock: the three next games and defense ranks above; the Playstyle rows with the tags above; the EPA read, bars and table (Chase +23.9 total, Jefferson +22.3, Nacua +11.7); four trend charts; the career chart and table. A quarterback pair renders all five sections with quarterback metrics. No horizontal scroll at 375; no text under 11px; checked at 1440 and 375.

Size: M. Status: signed off 2026-11-01 and built as 1.18.0.

## 43. Polish release (scoped and mocked 2026-11-02, `mockup-v18/`)

Roadmap 2, slice 13. The roadmap row named five pieces. The admin menu already shipped (Down by Down has had its own sidebar entry since 1.0.3), so four remain. Three small things that earlier sections parked for "later polish" join them. The mock is one review page, `mockup-v18/polish.html`, built from the site's published data:
- the URL table
- four share cards drawn at 1200 × 630
- a link preview
- the skeleton reveal, running
- the admin boxes

### 1. Readable URLs

Every app page gets a path. The old query-string links keep working forever: each one answers with a 301 to its new path, so links already shared, indexed or saved in My team still land.

| Page | Today | Readable |
|---|---|---|
| Hub | `/` | `/` |
| Team, offense | `/?team=MIN` | `/team/min/` |
| Team, defense | `/?team=MIN&side=def` | `/team/min/defense/` |
| Team's players | `/?view=players&team=MIN` | `/team/min/players/` |
| Game (away offense) | `/?game=2026_08_MIN_DET` | `/game/2026-week-8-vikings-at-lions/` |
| Game (home offense) | `…&side=home` | `/game/2026-week-8-vikings-at-lions/lions/` |
| Player | `/?player=00-0036322` | `/player/justin-jefferson/` |
| Compare | `/?compare=a,b,c` | `/compare/justin-jefferson/jamarr-chase/puka-nacua/` |
| Players index | `/?view=players` (filters stay as `?pt=&pos=`) | `/players/` |
| Leaders | `/?view=leaders&g=rec` | `/leaders/` and `/leaders/rec/` (a single board keeps `?b=`) |
| Week in review | `/?view=week&week=8` | `/week/8/` |
| Matchups | `/?view=matchups&week=8` | `/matchups/` and `/matchups/week-8/` |
| Teams | `/?view=teams` | `/teams/` |
| My team | `/?view=myteam&myteam=…` | `/my-team/` (a shared lineup keeps `?myteam=`) |
| Share card | `/?card=00-0036322` | stays `?card=` (now also `team-MIN`, `game-2026_08_MIN_DET`, `page-hub`): some hosts serve any `.png` path as a static file before WordPress sees it, and nobody reads an image's address |

**Rules**
- **Player slugs** are the name, lowercased, with punctuation dropped (`jamarr-chase`, `amon-ra-st-brown`). The build writes them into `players/index.json` and `players/mini.json` so PHP and JavaScript agree.
  - Two current players with the same slug both take the position and the last four digits of the id (`mike-williams-wr-1234`). Today no two of the 576 collide.
  - A slug that no longer exists (a retirement, a name change) falls back to the players search for that name. It never shows a blank page.
- **Game slugs** carry the season, the week and both nicknames, so the season archive (roadmap 14) needs nothing new for games. Team and player paths carry no season. The archive will add a season segment in front (`/2025/team/min/`), and today's paths mean "this season".
- **Routing.** WordPress rewrite rules point each path at the page that holds the shortcode, which is the front page on this site. The router reads the path's values as it reads the query string today.
  - WordPress's own canonical redirect is switched off for these paths. Otherwise it would bounce `/team/min/` back to `/`.
  - The rules are refreshed when the plugin updates, when the setting changes, and when the permalink structure changes.
- **One link builder.** `DBD_Router::url()` already builds all 73 links in PHP, and it learns the paths. About a dozen links built in JavaScript (players, hub, My team, compare, player, team explorer) get a shared `dbdUrl()` helper. The page passes it the patterns, and it reads the slug from `mini.json`.
- **Canonical, `og:url` and the sitemap** use the readable path.
- **A plain-permalink site** keeps today's query strings. The setting says why, and nothing else changes.
- **Admin:** a **Readable URLs** checkbox under Settings, on by default. Turning it off restores today's links.

### 2. Share cards for games, teams and every other page

Today only player pages carry an `og:image`. A shared game, team or hub link shows no picture in iMessage, Slack, X or Facebook. Three new cards, drawn the same way as the player card (GD, 1200 × 630, the bundled fonts, cached under uploads):

- **Game card, before kickoff.**
  - The brand bar splits into both teams' colors.
  - Both teams with logos and records, "at", the kickoff, the line, the total and the stadium.
  - The two matchup edges: each offense's EPA-a-play rank against the other defense's, as the rank bars on the player card.
  - A takeaway for each offense across the bottom ("Bears with the ball", then the home side), the top card of the same takeaways the hub and game page show.
- **Game card, final.**
  - The score, with the winner in ink and the loser muted.
  - The win-probability line across the game, with the biggest swing marked.
  - Three leader tiles: passing, rushing and receiving, from the box score.
  - The card changes once the game goes final: its cache name carries the status and the score.
- **Team card.**
  - Logo, full name, record and division place.
  - Four tiles: offense EPA a play and its rank, defense EPA a play and its rank, point differential, next game.
  - A ranks column like the player card's, four offense rows over four defense rows: EPA a play, success rate, explosive rate, red-zone TD rate. A defense rank of 1st means it allows the least.
- **Page card** for every other view (hub, matchups, teams, players, leaders, week in review, my team):
  - The brand mark, the page's title ("Week 8 in review", "Leaders", "Every snap, drawn on the field") and three tiles.
  - The field beside them carries data: the week page lists the week's scores, and every other page draws every pass of the current week on the field (796 throws in Week 8).
  - The season and the week it runs through.
  - One template, so no page shares without a picture.

Compare keeps sharing its first player's card, and the canonical stays noindex. Team logos on the cards follow the Team logos setting. With logos off, they use the drawn tiles, as the player card does.

### 3. Cleaning up old card images

Every card is cached as `{subject}-{season}-{week}-{version}.png`, so each data week and each plugin release leaves the previous set behind. After every sync, the plugin deletes any card whose name doesn't carry the current season, week and version, and any card older than 14 days. A **Share cards** box in admin shows how many are cached and their total size, with a **Clear card cache** button.

### 4. The skeleton reveal

Five places draw after a fetch: the team explorer, the defense explorer, the player field map and depth bars, the compare maps, and the hub's My team card (the My team page itself renders on the server). Each shows a centered "Loading…" today and then jumps.

**The change**
- Each gets a skeleton the shape of what's coming:
  - a field with faint yard lines and a few dots for the maps
  - three header bars and eight row bars for the tables
  - the lineup slots for My team
- The skeleton pulses gently while the fetch runs. On arrival it cross-fades to the content with a 2px blur (transitions.dev 14), in the same box, so nothing shifts.

**Rules**
- A failed fetch replaces the skeleton with the existing error line.
- Reduced motion gets no pulse and an instant swap.
- The 1.4-second settle rule still applies, so a throttled tab never sits on a skeleton.

### 5. Parked polish items

- **Your table view sticks.** The game log's view (Default, Advanced or Traditional) is remembered in the browser, across player pages and visits. The fantasy format was already remembered site-wide (since §34), so nothing changes there. With nothing saved, everything stays as it is today.
- **The last tables that scroll sideways on a phone** fold at 375. Measured at 375 on the live site before the build (the first pass of this scope guessed two of them wrong):

  | Table | Content width in a 341px box | The fold |
  |---|---|---|
  | Game head to head | 465px | the "favors" bar moves under the stat's name; the middle column goes |
  | Team defense, The front (and the linebacker and secondary tables) | 514px | the player and his first three numbers; names wrap |
  | Team defense, Situations | 377px | the league column goes (the difference stays) |
  | Quarterback career | 358px | Cmp/Att goes (Yds, TD and rating stay) |

  The connection table on a quarterback's page (473px) keeps scrolling, as §28 decided: its rows are the point. The tab bars and the week strip scroll on purpose and stay as they are.
- **The drive chart's stacked phone layout** (parked in §5) is dropped: the game page no longer has a drive chart.

### Data and plugin (1.19.0)

**Build**
- `slug` on each player in `players/index.json` and `players/mini.json`.

**Plugin**
- **Routing:** rewrite rules, the path parser and `url()` in `DBD_Router`, and `dbdUrl()` in `marks.js` for the other scripts.
- **Cards:** `DBD_Card` learns `team`, `game` and `page` specs beside `player`, with one shared brand bar and footer, and the card harness renders all four.
- **Card cleanup:** pruning runs in `DBD_Sync` after a sync.
- **Admin:** the two new boxes.
- **Skeletons:** markup in the five views, plus the transitions.dev 14 CSS and a small JS hook.
- **Remembered choices:** `localStorage` in `dbd-site.js`.
- **Phone tables:** tier classes on the three tables.

**CI**
- The plugin check renders each path through the harness, with a request path shim.
- It checks:
  - every old query URL maps to its path, and every path maps back to the same route
  - the four cards render with no warnings
  - pages carry an `og:image`
  - the three tables have no column wider than the phone box at 375

### Left out

- **A week card** with the week's movers on it. The week page uses the page card.
- **Readable paths for players-index filters and single leaders boards.** They stay as query strings.
- **Choosing your own starters** on My team (§36).
- **Season-prefixed paths.** They come with the season archive (roadmap 14).

### Acceptance

- **Old links:** `/?player=00-0036322` answers 301 to `/player/justin-jefferson/`, which renders Jefferson. Every row of the URL table does the same, both ways.
- **Previews:** sharing a game link shows the game card, which flips from preview to final when the game ends. A team link shows the team card, and the hub shows the page card.
- **Card cleanup:** after a sync, the cards folder holds only the current week's cards.
- **Skeletons:**
  - the team explorer, player map, compare maps and My team show a skeleton, not "Loading…"
  - with reduced motion on, the swap is instant
- **Remembered choices:** a format picked on one player page is the format on the next.
- **Phone layout:**
  - no table on the game, team-defense or quarterback page scrolls at 375
  - no horizontal page scroll anywhere
  - nothing under 11px
- Checked at 1440 and 375.

Size: M (each piece S). Status: signed off 2026-11-02 ("Build it") and built as 1.19.0. As built: card addresses stay `?card=`; the URL logic lives in `DBD_Urls` (`class-dbd-urls.php`); the new cards share a drawing kit in `DBD_Card` and render through one `render()` the live route and the CI harness both call; the view harness gained `path`, `urls` and `card` modes.

## 44. Season archive (scoped and mocked 2026-11-02, `mockup-v19/`)

Roadmap 2, slice 14: "Next September, where did 2026 go?" Today there is one season.
- The build names the season from the date: it switches to the new year on March 1.
- It writes every file into the one `data/` folder.
- The first 2027 build next September would replace all of 2026; it would survive only in git history.

This slice keeps each finished season whole and browsable. It also backfills last season, so the archive has something in it now and gets tested on a real, finished season, playoffs included. The mock is `mockup-v19/archive.html`. It shows the season switcher, the archive banner and the 2025 season page, built from nflverse's real 2025 results and player stats.

### What the reader sees

- **A season switcher in the top bar**, beside the crumbs: "2026 ▾" lists every season the site has, the current one first. Picking another keeps you on the same page in that season:
  - the same team, the same game week, the same leaders board
  - the same player if he played that year, otherwise that season's players index
- **An archive banner** on every page of a past season: "2025 season · final" on the left, "Back to 2026" on the right. Nothing else about the page looks different, so the archive reads as the same site.
- **The season page** (`/2025/`, an archived season's hub), from top to bottom:
  - the champion: the Super Bowl score, with both teams' marks
  - the playoffs round by round (Wild Card, Divisional, Conference, Super Bowl), each game linking to its game page
  - final standings by division, with the playoff seeds marked
  - the season's leaders: passing, rushing and receiving yards, total touchdowns, and the best offense and defense by EPA a play
  - every week in review in one strip, weeks 1 to 18 and the four playoff rounds
- **The current season at its end.** Once the Super Bowl is final, the hub shows this season page for the current season until the next season's first build. February to September then reads as a finished season, not a frozen week 22.
- **Everything else is the same page.** Archived team, player, game, compare, leaders, matchups and week-in-review pages are the current pages, reading that season's files.

### What turns off in a past season

These parts are about now. A past season hides them rather than showing stale answers:
- My team, and the hub's My team card
- "This week" and next-game cards (player, compare, team)
- the injury report and depth chart labels on player pages
- "Still to play", kickoff times and the stats-pending note
- the fantasy "this week" line

### Addresses

| Page | Current season | A past season |
|---|---|---|
| Season page | `/` | `/2025/` |
| Team | `/team/min/` | `/2025/team/min/` (and `/defense/`, `/players/`) |
| Player | `/player/justin-jefferson/` | `/2025/player/justin-jefferson/` |
| Game | `/game/2026-week-8-vikings-at-lions/` | `/game/2025-week-8-…/`: the slug already names its season, so game links never change |
| Leaders, players, teams, matchups, week in review | `/leaders/`, `/week/8/` … | `/2025/leaders/`, `/2025/week/8/` … |
| Query-string sites | `?team=MIN` | `?team=MIN&season=2025` |
| Share card | `?card=team-MIN` | `?card=team-MIN&season=2025` |

When 2027 begins, the unprefixed paths become 2027 and 2026 moves under `/2026/`, as §43 planned: a path without a season means "this season". Game links stay put because their slug names the season. A player missing from a season's index gets that season's players search, as an unknown slug does today.

### Data

- **Layout:**
  - `data/` stays the current season, untouched, so the nightly build, the sync and every current URL work as now.
  - A finished season lives in `data/archive/{season}/`, in the same layout, minus `players/career/`. Careers already span every season (22 MB of the 36 MB). An archived page reads the current career files and highlights its own season's row.
- **The root manifest** gains `archive: {"2025": "<hash of that season's manifest>"}`, so the site knows which seasons exist and when one changed.
- **Size:** one season is about 14 MB in the repo and in the site's uploads.
- **Freezing a season automatically.** Before the nightly build writes season S, it checks the season in `data/manifest.json`. If that is an earlier season and `data/archive/{that season}/` doesn't exist yet, it first copies `data/` there, minus careers and the archive folder. 2026 therefore freezes itself the first time the 2027 build runs, playoffs included (they finish in February, while 2026 is still the current season). Nobody has to remember.
- **Building a past season on demand.** A new **Build an archived season** workflow (manual, one input: the season):
  - downloads that season's nflverse files, the same nine the nightly build uses
  - runs the same `build_data.py` into `data/archive/{season}/`, drops the career files, writes the season's manifest and records it in the root manifest
  - commits, then tells the site to sync
- **Backfill: 2025 in this release.** 2022 to 2024 can follow one click each. nflverse has all nine inputs for 2022 to 2025; FTN charting, behind the play-action and motion stats, starts in 2022.
- **Playoffs.** Archived seasons keep the postseason weeks the schedule already carries (19 to 22) as game pages, week-in-review pages and the season page's bracket. Season stats, grades and leaders stay regular season, as now.

### Plugin (2.0.0)

The data layer gains a season context. Every reader goes through `DBD_Data::get()`, so one switch covers the views.
- **Data:** `DBD_Data::use_season( $s )` points reads at `archive/{s}/`, except career files, which stay at the root. `DBD_Data::archived()` says whether a past season is showing. `DBD_Data::seasons()` lists the current season and every archived one.
- **Routing:** the router takes a leading `/{season}/` segment, or `?season=` on query-string sites, and a game slug's season. `url()` writes the season into every link while a past season is showing, so you stay in that season as you click around.
- **Sync:** it pulls an archived season's files when the root manifest lists a season it lacks or whose hash changed: once, then never again unless that season is rebuilt.
- **Live parts:** the hub, player, compare and team views check `archived()` for the parts listed above.
- **Cards:** the key carries the season. An archived card is drawn once and kept: pruning spares any archived season's cards unless the plugin version changes.
- **Search engines:** the sitemap lists archived seasons' pages at lower priority. Archived pages carry their own canonical paths and stay indexable, since they are real content that doesn't change.
- **Admin:** a **Seasons** box lists the current season and each archived one, with files, size and when each was built, and links to the GitHub workflow that builds another.
- **CI:**
  - the harness renders every view in an archived season, from a 2025 build in the build check
  - checks that live parts are absent there
  - checks that the season switcher keeps you on the same page
  - extends the URL round trip to archived paths

**Why 2.0.0:** every link can now carry a season, and the data folder has a second layout. Nothing breaks for a site that never archives, but it is the largest structural change since 1.0.

### Left out

- **Comparing across seasons** (2025 Jefferson against 2026 Jefferson). Compare stays within one season.
- **Seasons before 2022.** The build could make them, but without FTN charting several player-page panels would be empty. Revisit if wanted.
- **Preseason.**
- **Per-season career pages.**

### Acceptance

- **2025 is browsable:** `/2025/` shows the Seahawks' 29-13 Super Bowl win over the Patriots, the bracket, the standings and the leaders. Its team, player, game, leaders and week-in-review pages render with no live parts.
- **The switcher:** on the Vikings' 2026 page, picking 2025 opens the Vikings' 2025 page, and the reverse also works.
- **Old season links:** `/game/2025-week-…/` opens the 2025 game without a season prefix.
- **The freeze:** a dry run of the rollover step on a copy of the repo moves the current season into `archive/` and leaves `data/` ready for the next one.
- **No regressions:** nothing changes on current-season pages, apart from the switcher.
- Checked at 1440 and 375.

Size: L. Status: signed off 2026-11-02 ("Build it") and built as 2.0.0. As built:
- **Career files go into the archive after all.** The 22 MB `data/career/` is only the build's cache and never syncs. The per-player career files the pages read are about 1 MB a season, so each archived season keeps its own (its careers run through that season) and the plugin needs no special case. Only the build cache stays out.
- **One script does the archive work.** `tools/archive.py` freezes, places and indexes, used by the nightly build, the new workflow and CI.
- **The data layer swaps per-season caches** instead of flushing them.
- **The season page has its own share card:** the champion and the best units in the tiles, the playoff scores on the field.
- **My team is always the current season,** even under `/2025/my-team/`.

## 46. The weekly post, part 1 of the Tuesday email (scoped and mocked 2026-11-03, `mockup-v21/`)

(§45 is the marketing home, scoped on the superseded PR #58 branch and built since as the `[dbd_block]` blocks.)

The home page promises "The week in review, every Tuesday", and its signup form (WPForms #63) collects addresses, but nothing is written or sent yet. This is part 1: every finished week becomes a **real blog post**, written from the week's data in the site's plain voice and published Tuesday morning. Part 2, later, is the email: an email service sends each new post to the list.

Writing the post first matters for three reasons:
- the email has something to send, with a link back to a real page
- each post is a page Google can index, a written recap that the data-heavy week page isn't
- Gene can read and edit each issue before it goes out

The mock is `mockup-v21/week-7-post.html`. It is Week 7 2026, written from the site's own published data by the same rules the plugin would use.

### What the reader sees

The post is short, about 600 words, a two-minute read. Every name, team and game links into the app.

| Part | What it says | Week 7 (mock) |
|---|---|---|
| **Title** | The week's headline: the biggest upset, else the wildest game, else "Week N in review" | Week 7 in review: Giants stun Texans from 22% |
| **Byline and image** | The Tuesday date, "Week N · 14 games", and the week's share card as the featured image (the same card the week page shares) | Tuesday, October 27, 2026 |
| **Opening** | Two or three sentences: the counts (upsets, comebacks, overtime) and the week's best story, with season context only when it's notable ("the most comebacks of any week this season") | Four upsets, four comebacks, one overtime game. The Giants were 22% to win at kickoff and came back from 18%… |
| **The scores** | Every game in one compact table: winner first and bold, the score, and the tag (Upset · 22% at kickoff, Comeback from 14%, Overtime). Ordered by drama, so the wild games come first | 14 rows |
| **The swing and the play** | The biggest win-probability swing (team, clock, the cleaned play, +22%) and the best single play by EPA, each a short paragraph with a link to its game | D.Watson to H.Fannin with 28 seconds left (Browns, +22%); D.Maye to R.Stevenson for 48 yards (+6.54 EPA) |
| **Best offense, best defense** | The week's best unit on each side by EPA a play, against its own usual | Bengals +0.33 a play (usual +0.09); Buccaneers allowed −0.27 |
| **Players of the week** | The top quarterback, back, receiver and tight end by EPA, each with his line | Joe Burrow 22/30, 292 yds, 4 TD (+19.4) |
| **Fantasy** | The top five half-PPR scorers of the week | Tony Pollard 35.0 |
| **Rising** | The three biggest jumps in target share and the week's new faces (debuts, first starts) | Chris Godwin Jr. 16% → 46% |
| **Next week** | The coming week's game of the week (the hub's pick) and its biggest edge in one sentence, linking to the matchup | Bears at Seahawks, Monday night |
| **The full week** | One line linking to the week page ("every play, every team and every player from Week 7") and, on the website only, the signup form | |

### How a post gets made

- **When:** the first data sync after a week's last game is final (the early-Tuesday build after Monday night) creates the post.
- **Status:** created as **scheduled for Tuesday 8:00 AM Eastern**, so Gene has a window to read and edit it. If the sync runs after 8:00, the post publishes right away. A setting switches this to "save as draft" for Gene to publish by hand.
- **Never overwrites Gene:** until it publishes, a stat correction in a later sync refreshes the post's numbers. Once Gene edits it, or once it is published, the plugin never touches it again.
- **One post per week:** the post carries the season and week as hidden fields, so a week never gets two posts, and a deleted post isn't recreated.
- **Frozen once published:** the numbers in the post are the numbers as of Tuesday morning, as a recap should be. The live, always-current version is the week page.
- **Where it lives:** a normal WordPress post in a **"Week in review"** category the plugin creates. Normal posts work with Divi's blog layouts, the site's RSS feed (`/category/week-in-review/feed/`, which part 2 sends from), Site Kit and any SEO plugin, without anything custom.
- **The writing:** plain sentences assembled from the data, with a few ways to say each thing so the posts don't read the same every week. No AI writing at runtime: every sentence comes from a rule.
- **Email-safe markup:** headings, paragraphs, one simple table and links. No layout that depends on the site's CSS, so the same post body reads correctly in an email in part 2.
- **The look on the website:** the post body inherits Divi's post template. The plugin adds one small stylesheet so the table, the player rows and the signup box match the site's flat style. Gene's Divi Theme Builder post template, if he makes one, wins.

### SEO

- The title is the headline above. The meta description is the opening's first sentence. The featured image is the week card, which becomes the share image.
- The post links to the week page, and the week page gains a "Read the Week 7 write-up" link back, so the two pages point to each other instead of competing.
- Posts appear in the WordPress sitemap automatically (normal posts).

### Backfill

The 2026 season already has seven finished weeks. A one-time **"Write past weeks"** button in the plugin settings creates posts for Weeks 1 to 7, each dated the Tuesday after its week, so the category starts with a season's worth of recaps. Gene decides whether to run it.

### Left out of part 1

- **Sending the email:** part 2. The likely route is MailPoet (inside WordPress, emails each new post in a category) or Mailchimp (an RSS campaign every Tuesday). Either gets the subscribers from the WPForms signup through a WPForms add-on, and handles unsubscribes and inbox delivery.
- **Gene's own intro paragraph:** possible today by editing the scheduled post; a dedicated "note from Gene" field could come later.
- **Past seasons:** the 2025 archive gets no posts.
- **Team tags:** tagging each post with the teams it mentions, for team archive pages, is a follow-on.

### Open decisions (for Gene, one at a time)

1. **Publish mode:** DECIDED 2026-11-03: scheduled for Tuesday 8:00 AM Eastern with an editing window (Gene: "Schedule for 8 AM").
2. **Backfill:** DECIDED 2026-11-03: write Weeks 1 to 7 with the one-time button, each dated the Tuesday after its week (Gene: "Yes, backfill 1–7").
3. **Post template:** DECIDED 2026-11-03: Divi's default post layout with the plugin's small stylesheet for now; a Theme Builder template can take over later (Gene: "Divi default for now").

### Acceptance

- The Week 7 post matches the mock:
  - the title "Week 7 in review: Giants stun Texans from 22%"
  - 14 score rows, ordered by drama
  - the swing D.Watson to H.Fannin (+22%) and the play D.Maye to R.Stevenson (+6.54)
  - Burrow, Javonte Williams, Luther Burden III and Greg Dulcich as players of the week
  - Pollard at 35.0 half PPR
  - Godwin, Loveland and Lamb rising
- The kickoff chance reads 22% everywhere: the plugin uses the build's rounding, so the post, the week page and the newsletter preview agree. Today the preview says 23%.
- A second sync never makes a second post, never overwrites an edited post, and never recreates a deleted one.
- The feed lists the posts.
- CI renders a post from fresh data with no empty section, and with a week in progress (no post yet).
- Checked at 1440 and 375, with no horizontal scroll.

Size: M. Status: scoped and mocked 2026-11-03; all three decisions made 2026-11-03; built as 2.7.0 (PR #67), together with the queued fixes: the settled week for the home's featured player and highlights, kickoff chances rounded like the build, and the search fixes.

Build notes from review (Greptile, PR #67):
- **Results come from the score.** The win-probability fields (`win`, the tags) can lag the score, and the build leaves them out in the playoffs, so wins and ties are read from `a` and `h`.
- **An edit to the title, body or excerpt** stops refreshes.
- **One writer per week:** a lock on the season and week stops a webhook sync and "Write past weeks" from making two posts.
- **Old seasons' links:** a post keeps the app's plain links, the canonical pages while its season is current. Once the season is archived, the post shows its app links with the season prefix (`/2026/team/min/`). A link Gene adds to his own pages is left alone.

## 47. Kickers (scoped and mocked 2026-11-03, `mockup-v22/`)

Gene, looking at the Vikings–Lions swing list: "we need to work kickers into this stuff." That list tagged Jake Bates' missed 46-yarder **MIN**, which read as if the Vikings' kicker missed. The data was right: the tag is the team the play helped, and Bates (Detroit) missed. But the site has no kickers at all. They show up only as a name in the box score and lineups, with no page, no stats, no Leaders board and no fantasy scoring. This section adds them, and fixes the tag.

The mock is two pages in the live site's shell, built from this season's nflverse files through Week 8. Every number is real:
- `mockup-v22/kicker-reichard.html`: Will Reichard's page
- `mockup-v22/elsewhere.html`: the swing tag before and after, the box score line, a Kickers tab on Leaders, and fantasy

`kick_data.py` and `mock.py` rebuild them.

### What nflverse has for kickers

- **Play-by-play** (already downloaded):
  - every field goal try: distance, result (made, missed, blocked), the kicker, clock, score, and win chance before and after
  - every extra point
  - every kickoff: distance, touchback, and the drive that follows
  - roof, temperature and wind for each game played
- **Weekly player stats** (already downloaded): field goals by range, the made and missed lists, extra points, game-winning tries.
- **Rosters** (already downloaded): kickers with number, college, draft and NFL headshot.
- **Not in the data:** the hash or angle of a kick, hang time, where a kickoff landed, and forecasts for games not yet played (the schedule has the roof, so "indoors" is known ahead).

### Over expected: the league curve

A 50-yarder isn't a 30-yarder, so raw field goal percentage flatters kickers who are only sent out short. The page measures each kicker against an average kicker from the same spots:
- **The curve:** a logistic fit on distance over every try from 2023–2025, 3,413 kicks. It gives 96% at 30 yards, 89% at 40, 75% at 50 and 53% at 60, within a few points of the real rates in each 5-yard band.
- **Over expected** = makes − the sum of each try's chance. Reichard is 18 of 20 against 15.9 expected: **+2.1**, 4th of 31.
- The curve's two numbers live in the build. `tools/kick_curve.py` refits them from the last three seasons, once a year when a season is archived.

### The kicker page (`/player/will-reichard/`)

Same shell, header and side card as every player page. The parts that only make sense for skill players (Playstyle, the EPA grid, targets) are replaced:

| Part | What it shows | Reichard (mock) |
|---|---|---|
| **Title and side card** | Season, K, number, years; age, size, college, draft; photo; "Vikings special teams" with his tries and kickoffs; Compare, Share card, My team | 2026 season · K · #16 · 3rd season |
| **Tiles** (8, ranked among qualifying kickers) | Field goals, Over expected, From 50+, Avg try, Extra points, Points, Kickoffs (where the other team starts), Fantasy | 18/20 · +2.1 · 6/8 · 45.3 yds · 10/10 · 64 · own 29 · 11.4 |
| **The short version** | How good (over expected), Range, Under pressure (fourth quarter or overtime of a one-score game), Fantasy, This week (opponent and roof) | "Perfect inside 55 (16 of 16)"; "6 of 7" late and close; "indoors at U.S. Bank Stadium" |
| **Scorecard** | Eight stats with rank, league bar and percentile, as on every player page | |
| **By distance** | Five ranges: his made/tried, his %, expected, league %, over expected | 55+: 2/4 against 2.4 expected |
| **Every kick** | Each try drawn at the spot it was held, one row per game, numbered by distance: white = good, red ring = no good, red = blocked; extra points per game at the end. Hover or tap a kick for the clock, score, the average kicker's chance and the win-chance swing. On a phone the field stands upright: the uprights at the top, one column per week | 20 dots, 2 misses at 57 and 59 |
| **The kicks that mattered** | His five tries that moved the win chance most, in the swing-list style, with a note that a made kick can lower it (three points can be worth less than the drive's touchdown chances) | Week 7: 59 yards, blocked, up 3 (72% → 60%) |
| **Game log** | Week, opponent, FG, long, XP, points, fantasy, conditions (indoors, or temperature and wind) | Week 4: 5/5, 15 points, 19 fantasy |
| **Career** | Regular-season line by season: games, FG, %, long, 50+, XP, and a sentence on his best year | 2025: 33 of 35 (94%), long 62 |

The qualifier is a try for every game his team has played (33 kickers through Week 8). The mock used 8 tries, which gives 31.

### Elsewhere on the site

- **The swing tag (game page, week page):** the tag becomes the team **with the ball**. The bar names the team the play **helped**, in that team's color ("+13 MIN"). So Bates' miss reads as a Lions kick that helped the Vikings. The turning-point row works the same. Nothing new is stored: each swing already records the team with the ball.
- **Play text:** a kicker's name in a play links to his page ("J.Bates 46 yard field goal…").
- **Box score:** the kicking line lists every kicker in the game, linked, with misses and their distance, extra points and points. Today it shows one kicker and field goals only. For Vikings–Lions: "W.Reichard 0/1 FG (57 no good), 1/1 XP, 1 pts · J.Bates 2/3 FG (46 no good), 1/1 XP, 7 pts".
- **Team pages:** the lineup's kicker links to his page. The team's Players page gets a Kicker row.
- **Players index:** K in the position filter.
- **Compare:** kicker against kicker, on the kicker stats.
- **Leaders:** a **Kickers** tab after Tight ends, with six boards: Over expected, Field goal %, From 50+, Points, Kickoffs (lowest start), Fantasy points a game.
- **Fantasy:**
  - kickers are scored the same way in every format (see decision 1)
  - a K board on Leaders
  - the Fantasy panel on a kicker's page
  - My team takes a kicker
  - a defense's fantasy line adds kicker points allowed: the Colts give up the most, 11.4 a game
- **Share card:** a kicker card with his field goal line, over expected, long and a small version of the kick chart.

### Data

`tools/build_data.py`:
- **`players/{TEAM}.json`:** the kicker gets an entry (position K) with a `k` block:
  - the season line, ranges with expected, over expected, kickoffs (count, touchbacks, opponent start)
  - points, fantasy, game rows with conditions
  - every try: week, game, distance, result, quarter, clock, score margin, win chance and swing
  - about 4 KB a kicker
- **`players/index.json`** and **`players/mini.json`:** include kickers, so search, My team and the index find them.
- **`players/league.json`:** a `k` group with the qualifier and the distributions behind every rank and percentile.
- **`leaders.json`:** the six kicker boards.
- **`fantasy.json`:** K in the position ranks and in each defense's points allowed. The value is the same across standard, half and PPR.
- **`career/{season}.json`:** kicking columns (FG made and tried, long, 50+, XP) from the weekly stats.
- **`box/w{N}.json`:** `k` becomes a list of every kicker in the game: id, name, FG made and tried, the misses with distance, XP made and tried.
- The curve constants, and `tools/kick_curve.py` to refit them.

The build check validates:
- every kicker's tries add up to his field goal line
- ranks run 1 to N with no gaps
- the expected sums match the curve
- Vikings–Lions Week 8 renders with Bates' row tagged DET and the bar naming MIN
- both kickers appear in that box score
- the Kickers tab has six boards
- Reichard's page renders at 1440 and 375 with no sideways scroll

### Plugin

- **The page:** the player route sends a K to `views/kicker.php`, built by a new `DBD_Kicker` class (tiles, short version, scorecard, by distance, the chart in both orientations, the kicks that mattered, game log, career).
- **Game page:** `game.php` gets the swing tag and the box line.
- **Elsewhere:** Leaders gets the tab, `DBD_Fantasy` the K position, My team and Compare accept kickers, the players index gets the filter, and `DBD_Card` a kicker card.
- **Styles:** kicker styles in `dbd.css`.
- **Sync:** the sync allowlist already covers every file the build changes.

### Decisions for Gene

1. **Fantasy scoring for kickers.** Recommended: ESPN standard. Field goals score 3 for 0–39 yards, 4 for 40–49, 5 for 50–59 and 6 for 60+. A missed field goal is −1, an extra point +1, a missed extra point −1. The alternative is Yahoo's, which doesn't take points off for a miss.
2. **The qualifier.** Recommended: a try for every game his team has played.
3. **The swing tag.** Recommended: the team with the ball, and the bar names who it helped. The alternative keeps today's tag and labels it "helped MIN".

### Left out

- **Punters:** the same pattern later (net average, inside the 20, the drive that follows).
- **Kick returners.**
- **Onside kicks:** too rare.
- **Hang time, landing spot, hash marks:** not in the data.
- **Weather forecasts for upcoming games:** not in the data. The roof is.
- **A kicker line in the weekly post:** possible once the page exists.

### Acceptance

- Reichard's page matches the mock with fresh data: 18 of 20, +2.1 over expected, 4th of 31 (or of 33 under the recommended qualifier).
- The chart shows 20 tries and the extra points per game. Upright on a phone, sideways on desktop.
- The Vikings–Lions swing list tags Bates' miss DET, with "+13 MIN" on the bar.
- Both kickers are in that box score, linked, with their misses.
- The Leaders Kickers tab and the K fantasy board rank the same kickers as the pages.
- Checked at 1440 and 375, with no horizontal scroll.

Size: L. Status: scoped and mocked 2026-11-03; signed off with the three recommended decisions the same day ("Yes, build it"); built as 2.8.0 (PR #70), together with the queued fixes: app pages centered under the header, and the News page's card images served whole instead of Divi's 400×250 crop.

Build notes:
- **Qualifier:** a try for every game his team has played gives 31 kickers through Week 8, the same 31 the mock's 8-try rule gave.
- **Careers:** `data/career/k{year}.json` for 1999–2025 were prebuilt with `tools/kick_career.py` (standard library only) and committed, so neither the nightly build nor CI downloads 27 seasons. The build imports the same function for any missing year.
- **Safe before the upload:** every data change is additive. `players/kickers.json` sits outside 2.7.0's sync allowlist. The new keys (`kk` in box scores, `b` in week swings, `roof` in the schedule) are ignored by 2.7.0, and K rows in the index and fantasy file show there as zero rows at worst.
- **Share card:** the kicker card uses the player card's layout (four tiles and percentile bars) rather than a small kick chart. The layout already fits, and it keeps cards consistent.
- **Compare:** a kicker compare is all PHP. The empty slot offers the three closest kickers (by distance asked and tries) instead of the search box, whose script expects skill-player files.
- **Review (Greptile, PR #70, 3/5 then 5/5):**
  - The page container uses `dbd-kk` (`dbd-kicker` is the label class above every title).
  - A game he only kicked off in is still a game, as a zero-point week.
  - The router accepts `pos=K`, and the Players index sorts kicker rows by the values shown.
  - Percentiles compare at the pool's four decimal places.
  - Four or more close kicks fan out instead of stacking.
  - The phone chart grows to fit any 68+ yard try.
- **Archived 2025:** it has no kicker file, so last season has no kicker pages until that season is rebuilt with the archive workflow.

## 48. The Tuesday email, part 2 of the week in review (scoped and mocked 2026-11-03, `mockup-v23/`)

Part 1 (§46, 2.7.0) writes each finished week as a post, scheduled for Tuesday 8:00 AM Eastern. Nothing emails it yet. The home page promises "The week in review, every Tuesday", and its signup (WPForms #63, one email field plus a hidden spam trap) has nowhere to put the addresses. This part sends each week's post to a real list.

Two things found while scoping:
- **WPForms Lite has no email-service connections.** Brevo, Mailchimp and the other add-ons need a paid WPForms plan. The plugin can pass each signup on itself (WPForms runs the `wpforms_process_complete` hook in Lite too), so no WPForms upgrade is needed.
- **WPForms Lite doesn't save entries.** Anyone who has signed up so far exists only in the notification emails WPForms sent Gene. Those addresses get imported once, by hand (see setup).

The mocks:
- `mockup-v23/email-week-8.html` is the Week 8 email as it would arrive, built from the live Week 8 post, with the inbox header on top.
- `mockup-v23/signup.html` shows the signup from start to finish: the home form after submitting, the confirmation email, and the landing note after confirming.

### The service: Brevo (recommended)

An email service does the sending, not WordPress: it handles unsubscribe links, the legal footer, bounces and inbox placement. Recommended: **Brevo**, driven by the plugin through Brevo's API.
- **The plugin builds the email itself,** from the published post, so the email is exactly the mock: the site's look, every link into the app, no generic RSS template.
- **The list lives in Brevo,** where Gene can see, export and import it. Brevo handles unsubscribes and the List-Unsubscribe header Gmail and Yahoo now require.
- **Cost:** Brevo's free plan has unlimited contacts and 300 emails a day, so it covers a list of up to about 300. Past that, a paid Brevo plan. The free plan also adds a small Brevo logo to the footer.
- **Gene already knows Brevo** from SOCO. Down by Down gets its own Brevo account, separate from SOCO's.

The alternative is **MailPoet**, a WordPress plugin that emails each new post in a category. It's free to a few hundred subscribers and keeps everything inside WordPress, but the email is MailPoet's template around the post. Its "latest content" block isn't documented to carry tables, which the scores and the player rows are. The plugin would still pass the WPForms signups to it.

### What the reader gets

- **When:** Tuesday at 8:00 AM Eastern, when the post publishes. Gene's edits to the scheduled post are in the email, because the email is built at publish time.
- **From:** "Down by Down", from an address on downbydown.com (decision 4), with replies going to Gene.
- **Subject:** the post's title: "Week 8 in review: Cardinals stun Cowboys from 23%". The inbox preview line is the opening's first sentence.
- **The email:**
  - a dark header bar with the wordmark and the date
  - the week's share card
  - the whole post, about 600 words: the scores table, the swing and the play, best offense and defense, players of the week, fantasy, rising and next week (decision 2)
  - a red button to the week page
- **The footer:** why you're getting it, "View in browser" (the post), unsubscribe, and a postal address. A postal address is required by US law for this kind of email (decision 4).
- **Email-safe:** inline styles, tables for layout, a 600px column that narrows on a phone, system fonts (web fonts don't load in Gmail), and images with sizes and alt text. Team logos and player photos load from the same places the site uses.

### Signing up

1. A visitor enters an email in the home form. The plugin passes it to Brevo, and WPForms carries on as now (its notification to Gene is unchanged).
2. **Double opt-in (decision 3):** Brevo sends a short "Confirm your email" message. Nobody is added to the list until they click.
3. The confirm link lands on **the latest week-in-review post** with a slim note on top: "You're in. The next one arrives Tuesday morning." The newest post shows a new subscriber exactly what they signed up for.
4. The home form's message after submitting changes to "Almost there. Check your inbox for a confirmation link." That's an edit in WPForms (the form's Confirmation setting); the plugin can't change it.

Someone who signs up twice is not added twice. Brevo updates the existing contact.

### Sending

- **What sends:** the plugin's own week posts (the ones with the hidden season and week fields), once each. A post the plugin didn't write never sends.
- **The trigger:** the post going from scheduled to published. The plugin creates a Brevo campaign with the email, sends it to the list, and stores the campaign on the post, so a second publish (an unpublish and republish, an edit) never sends again.
- **Never late or old:** a post published more than 24 hours after its Tuesday doesn't send, so backfilled weeks and past seasons never email.
- **Skip a week:** a "Don't email this one" checkbox on the post, for a week Gene would rather not send.
- **Send a test:** a button in the settings and on the post sends the email to Gene's address only, any time before it goes out.
- **If Brevo fails:** the plugin retries every 10 minutes for an hour, then emails Gene that it didn't send. The post publishes either way.

### The plugin side

- **Settings → Down by Down → Email:** Brevo API key, the list, the confirmation template, sender name and address, reply-to, the postal address, the signup form's ID (63), and an on/off switch. Off by default until Gene has finished setup.
- **A send log:** each week's email, when it went, how many it went to, and its Brevo campaign link.
- **No subscriber data stored in WordPress.** The plugin passes the address to Brevo and keeps nothing.

### Setup steps for Gene (once)

1. Create a Brevo account for Down by Down.
2. Authenticate downbydown.com in Brevo: Brevo shows three DNS records (DKIM, DMARC, the Brevo code) to add in Cloudflare. Without these, Gmail and Yahoo treat bulk email as suspect.
3. Create the list ("Week in review"), and a confirmation template (the plugin's settings page gives the HTML to paste).
4. Paste the API key into the plugin's Email settings, pick the list and template, and send a test.
5. Import the addresses from the WPForms notification emails into the list (a CSV in Brevo).
6. Change the WPForms #63 confirmation message, and switch sending on.

### Left out

- **A welcome email** with the most recent issue: possible later as a Brevo automation, no plugin change.
- **Open and click numbers in WordPress:** Brevo's own campaign report has them; the send log links to it.
- **Team or fantasy-only editions:** one list, one email.
- **Email during the off-season:** the plugin only sends when a week post publishes, so it goes quiet on its own.

### Decisions (made 2026-11-05)

1. **The service:** Brevo, driven by the plugin. Gene made a free Brevo account for Down by Down; downbydown.com is authenticated through Brevo's Cloudflare setup (Brevo code, two DKIM records, DMARC in monitoring mode), and the domain keeps one SPF record (Cloudflare Email Routing's).
2. **What's in the email:** the whole post, as much of it as holds up in email, with a link back to the site at the end of its sections and the red button to the week page.
3. **Double opt-in:** yes.
4. **Sender and footer:** from "Down by Down" at week@downbydown.com, replies to week@downbydown.com (Cloudflare Email Routing forwards it to Gene), and the footer address 808 Lady Street, Suite D, Columbia, SC 29201.

### Built in 2.10.0 (PR #75)

- `DBD_Email` (class-dbd-email.php). The signup goes to `contacts/doubleOptinConfirmation` with the confirm link to `/?dbd_joined=1`, which forwards to the newest week post with the "You're in" note. No addresses are stored; the settings page shows counts and the last error.
- A week post going to published decides once, on the post, whether it sends. Off, not set up, skipped, or more than a day past its date means "not sent". Otherwise a background task creates a Brevo campaign (stored on the post) and sends it. A retry reuses the stored campaign and checks its status first, so a timed-out send can't go twice.
- The links back to the site: the scores to the week page, players of the week to the Players page, fantasy to the leader boards, rising to My team. A heading Gene renames gets no link. An archived season's email links to its own season.
- The post's "Tuesday email" box: its state, "Don't email this one" (it holds even when ticked while clicking Publish) and a test to the test address through Brevo's transactional email.
- The settings section "Tuesday email": key, list and template pickers read from Brevo, sender, reply-to, postal address, form ID, test address, the confirmation template's HTML (button link `{{ doubleoptin }}`, template tagged `optin`) and the send log.
- CI builds every finished week's email: about 25 KB each (Gmail cuts off past 102 KB), unsubscribe and postal address present, only full https links, no site classes left.
- The queued scores-table fix had already shipped in 2.9.0.

### Acceptance

- The Week 8 email, sent as a test, matches the mock in Gmail (web and phone) and Apple Mail, with no layout breaks and every link working.
- A new signup gets the confirmation email, lands on the latest post with the note, and appears in the Brevo list only after confirming.
- Publishing a week post sends once. Republishing or editing never sends again. A backfilled post never sends. "Don't email this one" holds.
- A failed Brevo call retries, then tells Gene.
- Unsubscribe works, and the footer carries the postal address.

**Queued fix to ride along:** on the website, the weekly post's scores table squeezes between about 480 and 700px wide ("Packers 27, Panthers" over "19"). It stacks cleanly on a phone and sits in two columns on a desktop; the in-between width should stack too.

Size: M.

## 49. Team news (scoped and mocked 2026-11-03, `mockup-v23/`)

Gene's idea (2026-11-03): pull team-by-team news from around the web and link to it from the team pages. The answer at the time: use the sites' own news feeds (RSS) instead of scraping their pages. Scraping breaks whenever a site's layout changes and most sports sites' terms forbid it. Feeds exist for exactly this. The site shows the headline, the source and the time, and links out. It never copies article text or images.

The mock is `mockup-v23/team-news-MIN.html`: the live Vikings players page with the news panel added, built from real headlines fetched on 2026-11-03. `mockup-v23/team-latest-MIN.html` shows the one-line latest headline on the Vikings offense page.

### Sources (checked 2026-11-03)

| Source | Feed | Result |
|---|---|---|
| **All 32 team sites** | `https://www.{team site}/rss/news` (vikings.com, detroitlions.com…) | All 32 answer. 31 had stories from the past week; the Commanders' feed is stale (its newest items are from October and 2022) |
| **ProFootballTalk** | `profootballtalk.nbcsports.com/feed/` | 30 stories, mostly team-specific |
| **CBS Sports** | `cbssports.com/rss/headlines/nfl/` | 36 stories |
| **ESPN** | `espn.com/espn/rss/nfl/news` | 30 stories. Its `?team=` filter is ignored: every team gets the same league feed |
| **Yahoo Sports** | `sports.yahoo.com/nfl/rss/` | 50 stories |
| **SB Nation team blogs** (added 2026-11-03) | `https://www.{blog}/rss/index.xml` (Daily Norseman, Pride Of Detroit, Hogs Haven…) | All 32 answer, 10 recent stories each, every one updated within the last two days. Fan analysis, free to read. Hogs Haven covers Washington while the Commanders' own feed is stale |
| **NFL Trade Rumors** (added) | `nfltraderumors.co/feed/` | 10 short items on trades, signings and releases |
| **Sporting News** (added) | `sportingnews.com/us/rss/nfl` | 20 stories |
| **The Athletic** (added, decision 3) | `nytimes.com/athletic/rss/nfl/{team}/` (`vikings`, `niners`, `commanders`…) and the league feed `nytimes.com/athletic/rss/nfl/` | The best beat reporting; most articles need a subscription, so every Athletic link carries a "Subscriber" label. 31 team feeds answer. The Cardinals have none: their Athletic team page points at baseball's Cardinals, so the league feed (101 stories) covers them. The team feeds also carry league-wide pieces ("NFL Week 9 Power Rankings: You decide"), so an Athletic team story is kept only when its headline names the team or one of its players |
| FanSided team sites | `thevikingage.com/feed/`, `sidelionreport.com/feed/`… | Work and post a lot, but thinner and uneven; some sites in the network are broken or off-topic. Left out |
| Sharp Football Analysis | `sharpfootballanalysis.com/feed/` | Works, but the feed is evergreen stats tools and betting pages, never a team's story. Left out |
| Yardbarker, NFL Spin Zone | | Work, but mostly repackage other outlets. Left out |
| Google News search per team | `news.google.com/rss/search?q=…` | The broadest (Star Tribune, Heavy, SI, NFL.com…), but every link redirects through Google and the feeds are meant for personal reading. Left out |
| Reddit team subreddits | `reddit.com/r/{team}/.rss` | Fan discussion, not news. Left out |
| Bleacher Report, USA Today's team Wire sites, AP, Fox Sports, SI team pages, Star Tribune, Pioneer Press | | No feed, or the feed is blocked |
| PFF | `pff.com/feed` | Works, but most articles are behind PFF's paywall; left out |
| NFL.com and ESPN stats pages | | Not news, and the site already has these numbers from nflverse |

In one fetch on 2026-11-03, every team had stories in its team column, and the seven league feeds matched 201 stories to teams across the week. The Vikings had 14 from vikings.com and Daily Norseman, 11 from The Athletic, and 4 from the league feeds.

### How stories find their team

- **A team site's story** belongs to that team.
- **A league story** belongs to every team its headline names, by nickname or full name ("Vikings", "Minnesota Vikings"). College teams that share a nickname are excluded ("Nittany Lions" isn't the Lions).
- **A headline that names a player** (a unique name in the site's players index) also goes to his team, so "Kyler Murray has a sore hamstring…" reaches the Vikings even without the word "Vikings". The player's name becomes a small link to his page.
- **A story that names four or more teams** (a power ranking, a "grades for every team" piece) goes to none, because it isn't really any one team's news.
- **The same story from two sources** shows once, and a story already in a team's own column isn't repeated in its league column.
- **Only the last 7 days** are kept.

### Where it shows

- **The team players page** (`/team/min/players/`) gets a **"Vikings news"** panel, right after the lineup:
  - two columns: **Vikings.com, Daily Norseman and The Athletic** (the team site, its SB Nation blog and its Athletic feed together) and **Around the league** (the seven league feeds)
  - each column shows its newest five, with **no more than two from one source** in those five, so a busy feed can't crowd out the others; "Show more" lists the rest newest first
  - each row is the headline (opens the article in a new tab), the source and the time ("3h", "Mon"), and any player named, linked to his page
  - an Athletic story's source reads "The Athletic · Subscriber"
  - "Show more" opens up to ten in each column
  - an empty column says so: "No Vikings stories from the league feeds this week." (In the 2026-11-03 fetch, the Dolphins and Saints had no league stories.)
- **The offense and defense pages** (`/team/min/`, `/team/min/defense/`) get one line under the page's description: "Latest: Kevin O'Connell Updates Vikings Injuries… · Vikings.com · 5h · All Vikings news", linking to the panel. The explorer stays the first thing on the page.

### How it runs

- **On the site, not in the data build:** WordPress fetches the 102 feeds (32 team sites, 32 SB Nation blogs, 31 Athletic team feeds, 7 league feeds) every 6 hours (DECIDED 2026-11-03, Gene: "every 6 hours instead of hourly"), at about 12, 6, 12 and 6 Eastern, and keeps the matched lists per team. Running on the site keeps the fetch on its own clock, apart from the data build, and keeps headlines out of the public data repo. A breaking story can take up to 6 hours to appear; "Show more" and the 7-day window are unchanged.
- **A feed that fails** keeps its last good list, and the plugin's status screen shows each feed's last fetch, its story count and any error, so a dead feed like the Commanders' is visible.
- **Every link** opens in a new tab with `rel="nofollow noopener"`.
- **A setting** turns any source off.

### What it costs the site (measured 2026-11-03)

- **Visitors:** nothing extra. The times ("3h", "Mon") are worked out when the page is built, so they stay right between fetches. No page view ever fetches a feed. A team page reads one stored list (about 7 KB for its team) and adds about 6 KB of HTML: headlines and links only, no images, no extra script. Page caching (WP Engine, Cloudflare) works as now.
- **Each fetch (four a day):** one pass downloads all 102 feeds, 4.6 MB compressed (10.9 MB of XML), about 18 MB a day. One at a time it takes about 50 seconds, too close to WP Engine's 60-second limit, so the plugin fetches 8 at a time (about 7 seconds a pass, slowest feed 1.8 s) using WordPress's built-in parallel requests. It runs in WordPress's background cron request, never inside a visitor's page load.
- **Asking "only if changed" doesn't help:** 67 of the 102 feeds send an ETag or Last-Modified, but the six tested all sent the full feed again, so the plugin doesn't rely on it.
- **Database:** the matched headlines only, one stored list per team (about 7 KB each, 213 KB for all 32 with each column capped at 20), plus one feed-status list (about 10 KB). All are left out of WordPress's autoload, so no other page reads them. They are replaced at each fetch, so the total stays flat at about a quarter of a megabyte and never grows.
- **No raw feeds stored:** WordPress's own feed reader (`fetch_feed`) caches every downloaded feed in the database. For 102 feeds that would be about 11 MB of XML rewritten at every fetch. The plugin downloads with `wp_remote_get`, reads the headlines and keeps only the matched ones.

### Left out

- **News on the player pages:** the matching already finds stories that name a player, so his page could list them. A small follow-on.
- **News on the hub or the game page** (both teams' news before kickoff): later.
- **Article text, images or summaries:** never.

### Open decisions (for Gene, one at a time)

1. **Where:** DECIDED 2026-11-03: the panel on the team players page plus the latest line on the offense and defense pages (Gene: "Panel and latest line").
2. **Sources:** DECIDED 2026-11-03: the 32 team sites and the 32 SB Nation blogs for each team's own column; ProFootballTalk, CBS Sports, ESPN, Yahoo Sports, Sporting News and NFL Trade Rumors for around the league (Gene: "Yes, add them").
3. **The Athletic:** DECIDED 2026-11-03: added, each team's Athletic feed in the team column and The Athletic's league feed in around the league, every link labelled "Subscriber" (Gene: "Add with a mark").

### Acceptance

- The Vikings players page shows the panel as in the mock, with both columns filled from live feeds and no story older than 7 days.
- No college story, no four-team story and no duplicate appears in any team's list, and no Athletic team story that doesn't name the team or one of its players.
- No more than two from one source in a column's first five, and every Athletic link is labelled "Subscriber".
- A team whose feed is stale or failing shows its league stories, and the status screen flags the feed.
- The offense and defense pages show the latest line and link to the panel.
- Checked at 1440 and 375, with no horizontal scroll.

Status: scoped and mocked 2026-11-03; all three decisions made 2026-11-03; fetch every 6 hours (Gene, same day); built as 2.9.0 (PR #72), with the queued fix from §48: the weekly post's scores table stacks below 760px.

Build notes from review (Greptile, PR #72):
- **The panel sits ahead of the empty-roster message** on the team players page, so news shows before a season has player data.
- **Player names of any length match**, as whole words: unique first-and-last names from the players index ("Bo Nix", never "Bo Nixon").
- **A story shows once on the panel.** The team column is stored first (deduped, balanced, capped at 20). A league story whose link or headline is in that stored column is left out, so a story cut by the cap doesn't take its league copy with it.
- **Tests:** made-up feeds in `tools/fixtures/news/` run through the matching step in Plugin check, with the clock pinned, then the panel and the latest line are rendered from the result.

Size: S to M.

## 50. The admin page, reorganised (mocked and built 2026-11-11, `mockup-v24/`, 2.11.0)

Gene: the Down by Down admin page "comes off as just one big form with no sections". It had grown a section per release (data, display, weekly post, email, news, cards, seasons, GitHub, theme notes, sync log) on one long page.

- **Five tabs**, each also a page under Down by Down in the sidebar: **Overview**, **Week in review**, **Team news**, **Site**, **Data**.
- **Overview:** a "Needs a look" box that appears only when something is wrong (a failed sync, WP-Cron off, a failed email, the email on but not set up, no confirmation template, a failed signup newer than the last good one, finished weeks without a post, feeds to check). Below it, four summaries (the week in review, the data, team news, the site), each with its main button.
- **Week in review:** the weekly post settings; the weeks, newest first, with each post's state and its email; the Tuesday email's status and settings; the send log.
- **Team news:** the fetch status with "Fetch news now"; the sources.
- **Site:** photos and logos, addresses, the home description (one Save), and the theme notes folded into three sections.
- **Data:** the current data with "Sync now"; the sync log (six rows, the rest folded); seasons; share cards; and, under Advanced, the data folder URL and the GitHub push (the token behind "Show the token").
- Every box that saves is its own form, so a save never touches another tab's settings. The data folder URL moved to its own settings group for that reason.
- CI renders every tab from stored settings and checks its boxes are there and that no form sits inside another.

## 51. Team videos and game highlights (scoped and mocked 2026-11-12, `mockup-v25/`)

Gene: team news reads the blogs; what about YouTube videos for each team? Every NFL team has an official YouTube channel, and YouTube publishes a public feed of each channel's newest 15 videos. It needs no key and has no cost, and it's read the same way as the team news feeds.

The mocks:
- `mockup-v25/videos-MIN.html`: the Vikings' players page with their videos above the news. These are real videos from the feeds on Nov 12.
- `mockup-v25/game-highlights.html`: the Bills at Vikings game page (Week 9) opening with its NFL highlights video.

### Sources (all checked 2026-11-12)

- **The 32 team channels.** Each one was found by its handle and checked: it's the official channel, and its feed has videos from this week.

  | Team | Channel | Team | Channel | Team | Channel | Team | Channel |
  |---|---|---|---|---|---|---|---|
  | ARI | @AZCardinals | ATL | @AtlantaFalcons | BAL | @BaltimoreRavens | BUF | @buffalobills |
  | CAR | @CarolinaPanthers | CHI | @ChicagoBears | CIN | @Bengals | CLE | @Browns |
  | DAL | @dallascowboys | DEN | @Broncos | DET | @DetroitLionsNFL | GB | @packers |
  | HOU | @HoustonTexans | IND | @Colts | JAX | @jaguars | KC | @KansasCityChiefs |
  | LV | @Raiders | LAC | @Chargers | LA | @LARams | MIA | @MiamiDolphins |
  | MIN | @vikings | NE | @patriots | NO | @NewOrleansSaints | NYG | @NYGiants |
  | NYJ | @nyjets | PHI | @eagles | PIT | @steelers | SF | @49ers |
  | SEA | @seahawks | TB | @buccaneers | TEN | @Titans | WAS | @Commanders |

  Lookalikes to avoid: `@chiefs` is an old 2006 channel and `@DenverBroncos` is empty.
- **The NFL's channel** (@NFL), filtered to videos whose title names the team (its nickname or city). This brings in league-made videos about the team.
- **Game highlights:** each week the NFL posts a playlist named like "Game Recaps (Week 9) | 2026 NFL Season". It has one "Buffalo Bills vs Minnesota Vikings Highlights | 2026 NFL Season Week 9" video per game, and the playlist also has a public feed.

### What the reader gets

- **On each team's players page, above the news:** "{Team} videos · the last 14 days, from the {Team} and the NFL on YouTube".
  - Four thumbnails in a row (two on a phone), with "Show more" opening up to 12.
  - Each shows its title, the source (the team or the NFL) and its age.
- **On each finished game's page, at the top:** "Highlights · from the NFL on YouTube", one large video.
  - A game the playlist hasn't reached yet shows nothing; the highlights usually post the night of the game.
  - Once found, a game keeps its highlights for good, so past weeks have theirs too.
- **Changed in 2.13.1:** the NFL and the teams block their videos from playing on other sites. YouTube only shows that once a video is clicked ("Video unavailable … blocked it from display on this website or application"); its public embed check says they're fine, and an ordinary YouTube video plays on the site. So each thumbnail links to the video on YouTube in a new tab instead of playing in place.
- **Playing (as first built):** only the thumbnail loads with the page. A click swaps in YouTube's own player (the privacy-enhanced `youtube-nocookie.com` one) and plays it in place.
  - Nothing is downloaded or rehosted. Embedding with YouTube's player is how YouTube expects other sites to show videos.
  - Thumbnails load from YouTube's image server.

### How it runs

- **Riding on the team news fetch** (every 6 hours): 33 channel feeds, plus the current and previous weeks' recap playlists.
  - Measured on 2026-11-12: about 0.8 MB, and 9 seconds one after another (about 2 seconds 8 at a time, the way news is fetched).
  - In the database: about 1,500 bytes a video, up to 12 a team, so about 0.5 MB in all. The highlights are one video ID per game.
- **Matching:**
  - A team channel's videos belong to that team.
  - An NFL channel video belongs to every team its title names, capped at two teams; a title naming more than that is a league roundup.
  - A recap video belongs to the game whose two full team names and week are in its title.
- **Shorts** (vertical clips, a third of most feeds) are left out (decision 1).
- **Finding each week's recap playlist** (decision 2): the playlist is new each week, so its ID has to be found.
  - Recommended: read the NFL channel's public playlists page once a fetch and pick the playlist whose title names the week. No key is needed.
  - If YouTube changes that page, highlights stop appearing until it's fixed. Everything else keeps working, and the admin page says the highlights couldn't be found.
  - Earlier weeks' playlists are on the same page, so the first run backfills Weeks 1 to 9.
- **Admin:** the Team news tab becomes **News and videos**, with a Videos box showing the last fetch, the channels to check and an on/off switch for videos and highlights. A channel that stops posting is flagged there, the way a feed is.

### Decisions (for Gene, one at a time)

1. **Shorts:** leave them out (recommended: they're vertical clips that don't sit in a row of wide thumbnails, and the long videos are the press conferences, all-access pieces and recaps) or include them.
2. **Finding the highlights:** read the NFL's playlists page with no key (recommended), or use a free YouTube Data API key from Google Cloud, which is sturdier against YouTube changing its page but is one more account and key to keep.
3. **Where the videos go:** above the news on the players page (recommended, as mocked), below it, or on the team's offense page under the news line.

### Acceptance

- Every team's players page shows its videos, newest first, with no Shorts. A click plays the video in place, and the page loads no YouTube player until then.
- Every finished game since Week 1 shows its highlights. A game without them shows nothing.
- The Week 9 Bills at Vikings page shows the mocked video.
- A channel that fails or goes quiet is flagged on the admin page and loses nothing already stored.

Size: M.

## 52. Tickets from SeatGeek (scoped and mocked 2026-11-12, `mockup-v25/`)

Gene asked about something like SeatGeek: ticket prices for the games. SeatGeek's public API lists every upcoming NFL game with its cheapest current ticket and a link to buy. It needs a free developer key (a "client ID"), which Gene registers for at platform.seatgeek.com.

The mocks use sample prices until the key exists:
- `mockup-v25/tickets-game.html`: Vikings at Packers (Week 10) with "Tickets from $112 on SeatGeek · checked 2h ago" in the game box.
- `mockup-v25/tickets-team.html`: the Vikings page with the next game and the next home game, each with its cheapest ticket.
- `mockup-v25/tickets-matchups.html`: the week's matchups, each upcoming game with "Tickets from $X" under its line.

### What the reader gets

- **An upcoming game's page:** the cheapest ticket on SeatGeek in the game box, with when it was checked, linking to the game on SeatGeek.
  - With no listings, it shows "Tickets on SeatGeek" without a price.
  - A finished game shows nothing.
- **A team's offense and defense pages:** one line under the news line: "Next game: at Packers, Sun Nov 15, 1:00 PM · tickets from $112. Next home game: Falcons, Sun Nov 29 · from $96."
  - When the next game is at home, that's the only one shown.
- **The matchups list:** "Tickets from $X" under each upcoming game's line, with one line above the games saying when the prices were checked.
- **Prices are resale prices** that move all day, so each one says when it was checked, and the link opens SeatGeek's current listings.

### How it runs

- **Twice a day, at 8 AM and 4 PM Eastern,** in WordPress: one call to SeatGeek for every upcoming NFL game, 100 a page, so two or three calls in all.
  - Stored as one small option: each game's lowest price, its link and when it was checked. About 15 KB.
  - The key stays in WordPress settings, never in the public repo.
- **Matching:** SeatGeek lists each game with its two teams and its date and time. A game matches ours when both teams and the date agree.
- **Links** carry `rel="nofollow sponsored"`, the way paid or partner links should.
- **Admin:** a Tickets box on the News and videos tab (which becomes **News, videos and tickets**):
  - the SeatGeek key and an on/off switch, off until set up
  - an optional partner ID (decision 2)
  - the last check and how many games were matched
- **Nothing shows until the key is in.** The feature can ship before Gene has the key and switch on later.

### Decisions (for Gene, one at a time)

1. **Which seller:** SeatGeek only (recommended: one price per game, every game listed), or also Ticketmaster's face-value tickets from its own free API, shown as a second link.
2. **Earning from the links:** SeatGeek has a partner program that pays a commission on tickets bought through the site's links. Gene applies (its current terms couldn't be confirmed from here). Once approved, its partner ID goes into the settings and every link carries it. Until then the links are plain.
   - With a partner ID on, the footer says "Ticket links may earn Down by Down a commission", as US advertising rules require.
3. **Where it shows:** all three places as mocked (recommended), or only the game pages.

### Setup for Gene (once)

1. Register at platform.seatgeek.com with a SeatGeek account and create an app. It gives a client ID.
2. Paste the client ID into the Tickets box and switch it on. The first check runs at once.
3. Optional: apply to SeatGeek's partner program and, once approved, paste the partner ID.

### Acceptance

- Every upcoming game on the matchups list, its game page and its teams' pages shows SeatGeek's cheapest ticket, or "Tickets on SeatGeek" with no price, and each place says when the prices were checked (once, above the list, on the matchups page).
- A finished game shows nothing, and nothing shows anywhere while the switch is off or the key is missing.
- A failed check keeps the last prices, with their real check time, and the admin page says why.

Size: S to M. Videos (§51) and tickets (§52) can ship together as 2.12.0, with tickets switched off until the key is in.

## 53. News and videos, easy to spot (mocked and built 2026-11-12, `mockup-v26/`, 2.13.0)

Gene: the news and videos "get really lost when you scan the page". The mock made them stronger; his one change was that they stay after the stats, since they're the pages' secondary content.

- **Offense and defense pages:** the one-line "Latest" under the title is gone. At the end of the page, after the explorer, a block: "{Team} news" with the newest headline in large type and the next two, and "Newest video" beside it, playing in place. On a phone the video goes under the news.
- **Players page:** Videos and News come last, after the roster and movers. They get the page's biggest headings, a white panel and a team-color top rule. The first video is large with four beside it; each news column opens with its newest headline in large type. Two jump links under the title, "Videos 12" and "News 40", point down to them.

## 54. Hints of the news and the NFL's videos across the site (scoped and mocked 2026-11-12, `mockup-v27/`)

Gene: thread small hints of the news and videos onto the team and player pages, and use the NFL's matchup videos (a "Minnesota Vikings vs Green Bay Packers | 2026 Week 10 Game Preview") and its weekly recap playlists across pages. The rule from §53 holds: news and videos are secondary, so anything bigger than a small link comes after the stats.

### Sources (checked 2026-11-12)

The NFL's YouTube channel posts three playlists a week. Its playlists page names them, and each has a public feed; no key is needed, as for the recaps in §51.

| Playlist (title on the NFL's page) | One video per | Title pattern | Size (Week 9 / 10) |
|---|---|---|---|
| "2026 Week 10 Game Previews" | upcoming game | "Minnesota Vikings vs Green Bay Packers \| 2026 Week 10 Game Preview" | 16 |
| "Game Recaps (Week 9) \| 2026 NFL Season" (already read, §51) | finished game | "Buffalo Bills vs Minnesota Vikings Highlights \| 2026 NFL Season Week 9" | 15 |
| "Player Highlights (Week 9) \| 2026 NFL Season" | standout player | "Josh Allen's best plays from 249-yard game, 1-TD game vs. Vikings \| Week 9" | 17 |

- **Matching:** a preview or recap matches the game whose two full team names are in its title. A player highlight matches the unique player name it starts with (13 of Week 9's 15 newest did). Two others name a team's defense ("Bears' best defensive plays vs. Buccaneers"), which goes to that team's defense page. One names a defender, who has no page yet (defender pages are on the later list).
- **A feed shows only its newest 15,** so each fetch adds what's new and keeps it. The 6-hour fetch keeps up: the videos arrive over a day or two.
- **Storage:** each game's preview and recap, and each player's highlights by week, kept for the season. A few kilobytes.

### Where the hints go

Everything opens on YouTube in a new tab, since the NFL blocks playing its videos on other sites (2.13.1).

1. **An upcoming game's page:** "Watch the NFL preview" at the foot of the game box, the one hint near the top. At the end of the page, after the stats: "Before the game", the three newest stories naming both teams (from both teams' stored news), with the preview beside them. Mock: `game-preview.html`.
2. **A finished game's page:** the same spots carry the recap, "Watch the highlights" in the game box and the recap at the end (decision 1).
3. **A player's page:** "Week 9 highlights" with his pills at the top, linking to his newest. A small "Highlights" mark on each week's row of his game log that has one. At the end of the page: "{Name} in the news" (the newest stories that name him, from the stored news) with his newest highlights beside them. A player without a highlights video shows only the news; a player with neither shows nothing. Mock: `player-allen.html` (open the game log tab).
4. **The offense and defense pages:** two small jump links under the title, "News 40" and "Videos 12", down to the block at the end. The defense page's block can also carry the NFL's "{Team}' best defensive plays" video (decision 2). Mock: `team-jump.html`.
5. **The matchups list:** a small "Preview" mark on each game with one, which becomes "Highlights" once the game is final. Mock: `matchups-marks.html`.
6. **The week page:** "Week 9 highlights" at the end, every game's recap, eight shown then "Show all". Mock: `week-highlights.html`.
7. **The Tuesday email:** a "Highlights" link beside each score whose recap is posted by the time it sends (decision 3). Mock: `email-highlights.html`.

### How it runs

- **With the news and videos fetch** every 6 hours: the playlists page (about 1 MB) and the current week's previews, recaps and player highlights (three small feeds).
- **During the season:** the page is read every pass, since there's always a new week's preview playlist. In the off-season it's read only when something is missing.
- **Admin:** the Videos box on News and videos counts this week's previews, recaps and player highlights found, and says when a playlist couldn't be found.

### Decisions (for Gene, one at a time)

1. **The recap on a finished game's page:** move it from the top (where 2.12.0 put it) to the end with the rest (recommended, so every page follows §53), or leave it at the top.
2. **Team defense videos:** add "{Team}' best defensive plays" to the defense page's block (recommended), or leave them out.
3. **The email's Highlights links:** yes (recommended: a reason to click from every score), or no.

### Acceptance

- Every upcoming game with a posted preview shows the box link, and the preview and its news at the end. A finished game shows its recap in both spots.
- Every player with a highlights video shows the pill, the game log mark on that week, and the video at the end. Every player named in a stored story shows the news at the end.
- The matchups list, the week page and the email carry their marks and links. Nothing anywhere shows a player in place of a link.

Size: M.

### Built in 2.14.0 (PR #91)

- §54 as scoped, with Gene's decisions: the recap moved to the end of a finished game's page, team defense videos on the defense page's block, and Highlights links in the Tuesday email.
- The roster's depth slot (QB1) became a small chip a gap after the name, dark for the starter and light for a backup, explained on hover (`mockup-v28/roster-slot.html`, option A).
- Fixed on the way: 2.13.0's jump links reused `.dbd-jump`, the player page's sticky section bar, and restyled it. The new links are `.dbd-hop`.

## 55. Keys to the game in the offense's colors (scoped and mocked 2026-11-15, `mockup-v29/`)

Gene: brand the Keys to the game panel to the offense, on a dark background from the team's colors.

- **The panel** takes the offense's colors: the page's offense (the toggle at the top flips it, and the colors flip with it). White text on the team's dark color; the team's other color picks out the numbers 01 to 04, the tags, the offense's name in the header and a 5px band along the bottom, like the band on the jersey tiles.
- **The header** gets the team tile and reads "Keys to the game · Vikings offense, where this matchup tilts, from the season numbers".
- **The color rule**, one for all 32 teams, computed from the two colors in teams.json (no hand-picked table):
  - Panel: the team's first color with 10:1 contrast against white text. If neither has it, the main color is mixed toward ink until it does. Pure black becomes the site's ink (#121417).
  - Accent: the other team color if it reads on the panel at 4.5:1. If not, the panel deepens further (to 15:1 at most) so the second color can read. Failing that, a lighter shade of the main color.
  - Results: Vikings purple and gold, Packers green and gold, Chiefs deep red and gold, 49ers deep red and gold, Bengals black and orange, Saints black and gold, Browns brown and orange, Raiders black and silver, Titans deep blue and light blue, Dolphins deep teal and orange, Chargers deep blue and gold, Bills navy and light blue (their red doesn't read on navy).
- **The tags** all take the accent, except Wash, which is muted white. The word carries the meaning; green and red would fight a red or green team panel.
- **Players to watch** (upcoming games) moves out of the panel to its own light panel right under it, labeled "Players to watch · both teams", since it covers both teams.
- **Code:** `DBD_Marks::deep( $team )` returns the panel and accent pair; game.php sets them as `--k-bg` and `--k-ac` on the section, and `.dbd-keys.tm` styles it. Mocks: `keys-min.html` (in place, with today's panel under it), `keys-upcoming.html`, `keys-teams.html` (twelve offenses).

## 56. The game page header, rebalanced (scoped and mocked 2026-11-15, `mockup-v30/`)

Gene: the header "is now not balanced enough". Today the headline fills about half of a wide left column, the 300px game box sits bottom-right with a gap between them, the small logo pair above the headline repeats the box, the box's team rows wrap ("Packers · 6-" then "3"), and the flip is a small text toggle. Under it, the new dark Keys panel (§55) is now the heaviest thing on the page.

- **Both options:** the flip becomes a real switch with each team's logo, "Vikings offense | Packers offense", the current one dark. Records never wrap.
- **Option A, two columns that end level** (`header-a.html`): the logo pair above the headline goes. The game box widens to 380px and runs the full height of the headline block, so both columns start and end together. Each team is one row (logo, abbreviation over name and record, ranks stacked on the right).
- **Option B, a face-off** (`header-b.html`): offense on the left, defense on the right, each with a 72px logo, its half of the headline underlined in its color, and the rank that matters for it (OFF for the offense, DEF for the defense) with the record. The middle card holds the status, the line, the total, kickoff and the preview (a final shows the score there). The note and the flip center underneath. On a phone the two teams sit side by side with the game card under them.
- **Gene picked B (2026-11-15), without the thin underline:** the team treatment has to echo and balance the team-colored Keys panel below. Two takes:
  - **Team blocks** (`header-b-blocks.html`, recommended): each side is its team's own dark panel from `DBD_Marks::deep`, with the same accent band along the bottom as the Keys panel. The role ("Offense", "Defense") and the rank are in the accent, the team name is white, and the logo is 72px. The light game card stays in the middle. With two team blocks above and one below, the page balances; on a phone the blocks sit side by side over the game card.
  - **Team bands** (`header-b-bands.html`): the sides stay light, and the underline becomes the Keys panel's band (the team's dark color with its accent under it).

## 57. The team page header in the team's colors, smaller game chips (scoped and mocked 2026-11-15, `mockup-v31/`)

Gene: make the offense page's header "more specific to the team" and shrink the season game blocks.

- **The header becomes the team's own panel**, the same colors and accent band as the game page's face-off (§56) and Keys (§55), from `DBD_Marks::deep`. It holds:
  - the 96px logo;
  - the season line in the accent ("2026 season · Weeks 1 to 10 · Bye week 6 · 6-2", still filled in by the explorer);
  - the title in white, with "offense" or "defense" dimmed;
  - the note in soft white;
  - the Offense | Defense switch, with the current side in the accent;
  - the News and Videos links as outlined buttons.
- **Four numbers on the right**, all about this team:
  - Offense rank (#31 of 32 in EPA).
  - Defense rank (#2 of 32 in EPA allowed), linking to the defense tab.
  - Snaps (the explorer's count). On the defense tab this cell shows snaps defended.
  - Next game ("at SF", Sun, Nov 22 · 8:20 PM), linking to its game page. After the season it shows the last game instead.
- **Layout by width:** below 900px the numbers drop under the title as one row of four; on a phone they become a 2 by 2 grid, and the logo shrinks to 60px. The loose "447 snaps" badge goes away.
- **The game chips shrink to one line each** (week and home or away, a 16px logo and the opponent, then the result) as rounded pills. The chip you pick fills with the team's color, with the result in the accent. On a phone the chips run in one row that scrolls sideways.
- **Code:** team.php builds the panel; dbd.css adds `.dbd-tpanel`, and the `.dbd-game` rules shrink. team-explorer.js keeps writing `#dbd-kicker` and `#dbd-snaps`, now inside the panel. The defense tab uses the same panel, and DBD_Defense's EPA badge moves into the numbers.

## 58. Touchdowns stand out on the drive chart (scoped and mocked 2026-11-15, `mockup-v32/`)

Gene: make the touchdowns more prominent on the drive chart. Today a touchdown is the same 3px line as every play, just green, and it gets lost among the runs and completions.

Both options change only `drive()` in team-explorer.js, so they show on the offense and defense tabs alike. The mocks run the live explorer on the Vikings' real plays (`td-a.html`, `td-b.html`; pick Week 1 vs GB for four touchdowns).

- **Option A, the touchdown play** (`td-a.html`): on each touchdown row, a green band across the field, a 5px green line, a ringed dot where the ball crossed, and a green "TD" block filling the end zone on that row. Nothing else changes.
- **Option B, the scoring drive** (`td-b.html`): every snap of a drive that ended in a touchdown sits on a light green wash, so the march reads, not just the last play. The touchdown play gets the 5px line and the "TD" tag in the end zone.
- On the defense tab the same marks show the touchdowns the defense gave up.

## 59. The pass and run maps as a playbook page (scoped and mocked 2026-11-15, `mockup-v33/`)

Gene: make the pass and run map look more like a football play schematic. The mock (`schematic.html`) runs the live explorer on the Vikings' real plays, with `passmap()` and `runmap()` swapped for the versions in `schematic.js`. Filters and game chips redraw both, as today.

- **Chalk on the field, both maps:** the line of scrimmage is a white line. The five linemen are O's with the center as a square. The quarterback (pass map) and the back (run map) are filled circles.
- **Passes become routes.** Every target falls in one of 12 zones: left, middle or right, by four depths (behind the line, short 0 to 9, 10 to 19, 20 plus). Each zone with throws gets a route from the quarterback: a short stem, then the break to the spot.
  - Behind-the-line throws swing out to the flat.
  - Each route is as thick as its share of the throws and colored like the run map: green for positive EPA, amber for negative EPA with 40% or better success, red below that.
  - The arrowhead carries "completions/targets · EPA per target".
  - Every target stays as a faint dot on the field you can click to open the play. Yard lines every 5, hash marks, and the side totals at the top stay.
- **Runs become arrows through the gaps.** The tight end spots are drawn dashed outside the tackles. One arrow per gap (L End, L Tackle, L Guard, Middle, R Guard, R Tackle, R End) curves from the back through its gap.
  - Each arrow is as long as the yards per carry (5, 10 and 15 yard lines marked) and as wide as the carries, colored as today.
  - The number at the tip is yards per carry. Carries and success rate sit under each gap.
- **Unchanged:** the legend and "How this is measured". Only the two drawing functions in team-explorer.js change, so the defense tab gets the same diagrams of what offenses did against it.

## 60. Player chips under the filters (scoped and mocked 2026-11-15, `mockup-v34/`)

Gene: move "Who gets the ball", or a player picker, above the charts, since it filters them. The table sits at the bottom, under everything it controls. It also counts from the plays already filtered to the picked player, so after one click it shrinks to that player alone.

- **A row of player chips** sits right under the filter bar, above the numbers, like the game chips.
  - It shows "Players", an "All" chip, then the ten players with the most touches. Each chip shows name, position and his bigger number ("J.Jefferson · WR · 52 tgt", "A.Jones · RB · 115 car").
  - The chips count from the plays every other filter allows (games, down, type, zone, formation, quarter), so the list follows those filters but never collapses to one name.
  - A quarterback shows only with 5 or more carries.
- **Picking a chip** filters the whole page to that player, and the chip fills with the team's color (--k-bg, accent text). Every other chip stays, so switching is one click. Picking him again, or All, clears the filter. A picked player outside the top ten is added to the end of the row.
- **The Player dropdown leaves the filter bar.** It stays in the page as a hidden field, so Reset and the table click keep working.
- **Who gets the ball stays at the bottom with every player**, counted the same way as the chips. The picked player's row is highlighted instead of being the only row.
- **On a phone** the chips run in one row that scrolls sideways.
- **Code:** all in team-explorer.js (`others()`, `touches()`, `drawPlayers()`, `render()` passes the unfiltered-by-player plays to `usage()`) and dbd.css (`.dbd-pstrip`, `.dbd-pchip`).

## 61. One filter panel, and the receiver chart keeps everyone (scoped and mocked 2026-11-15, `mockup-v35/`)

Gene: the area under the team panel "looks like a mess now visually and ux wise". Three separate blocks (game chips, the red filter bar, the player chips) each look different, two colors mean "selected" (the site red and the team's), and nothing says what is filtered. Also, picking a player left the receiver chart with one dot, which makes no sense: "show them all but just highlight the selected player more".

- **One panel, "Filter the snaps":**
  - The header says what you're looking at ("all 447 snaps", or "showing 53 of 447 snaps · J.Jefferson"). Reset sits beside it and only shows when something is filtered.
  - Three labeled rows follow: Games (the game chips), Players (the player chips), and Situation (down, type, zone, formation, quarter, each with its label beside it).
  - On a phone the labels sit above their rows and the chip rows scroll sideways.
- **One selected color:** every picked chip and every switch fills with the team's color. The red pill goes. Chips are all one height (28px).
- **The receiver chart keeps every receiver when a player is picked:** he is drawn solid in the team's color with a bold label, and the rest are faded. The caption reads his line ("J.Jefferson: 51 targets at 10.5 air yards each, the most of 11 receivers here. The rest are dimmed.").
- **Code:** the host markup in team-explorer.js, a header line in `render()`, the receiver block in `drawCharts()` counting from `others()` when a player is picked, and `.dbd-filters` CSS. The mock carries its data inline, so it opens straight from disk.
- **Gene, 2026-11-15: "better, but it's still confusing"; "try each visual approach and mock each one".** Three mocks in `mockup-v36/`. All three keep the panel header ("21 of 447 snaps", Reset only when filtered), the receiver-chart highlight, and the team color for anything in use. All three open from disk.
  - **A, a sentence** (`filters-a-sentence.html`): one line that reads like English, each underlined part a dropdown: "Show snaps by [anyone] in [all games], on [any down], [passes and runs], [anywhere on the field], from [any formation], in [any quarter]." A changed part turns the team color with a solid underline.
  - **B, one row of dropdowns** (`filters-b-dropdowns.html`): seven labeled dropdowns in one row (Game, Player, Down, Type, Field zone, Formation, Quarter). One in use gets a team-color border and tint. It folds to four columns, then two, on narrower screens.
  - **C, fewer at once** (`filters-c-fewer.html`): the game and player chips stay up front as two labeled rows. Down, type, zone, formation and quarter wait behind "More filters", which shows "1 on" and opens by itself when any are set.
  - In A and B the game becomes one pick at a time (today's chips allow several games at once); C keeps multi-pick.

## 62. Before the NFL: the draft, the combine and Wikipedia (scoped and mocked 2026-11-15, `mockup-v37/`)

Gene asked which data sources exist for the NFL draft and combine, and whether Wikipedia/Wikimedia could extend the player pages ("link to their wikipedia profile at a minimum"). "Scope both."

**Sources (all free, checked 2026-11-15):**
- nflverse `draft_picks`: 12,927 picks, 1980 to 2026. Round, pick, team, college, age, gsis_id and pfr_player_id, plus career Pro Bowls, All-Pro, Hall of Fame and AV.
- nflverse `combine`: 8,968 players, 2000 to 2026. Height, weight, 40, bench, vertical, broad jump, 3-cone and shuttle, with pfr_id. Undrafted invitees are included.
- Wikidata maps Pro Football Reference player IDs (property P3561, written with a letter prefix: "J/JeffJu00") to English Wikipedia articles: 28,910 players carry the ID, 26,846 of them with an article. NFL.com IDs (P9338) cover 24,827 and ESPN IDs (P3686) only 2,883, so the PFR ID is the key.
- Wikipedia's REST summary (`/api/rest_v1/page/summary/{title}`) returns a one-line description, the opening paragraph and a thumbnail.

**The player page (mock: Justin Jefferson, `player-jj.html`):**
- **Header:** the bio line names the round ("Round 1, pick 22 (2020)" instead of "Pick 22 overall"). Two pills join the others: "Draft and combine" (jumps to the band) and "Wikipedia ↗" (only when he has an article, opening it in a new tab).
- **A new band after Career, "Before the NFL":**
  - **The draft:** "Round 1 · Pick 22", the year, the team and the school. Where he went among his position in his class ("5th of 35 WRs taken, after Ruggs, Jeudy, Lamb, Reagor"), and what he has earned since ("4 Pro Bowls · 2 first-team All-Pro"). An undrafted player reads "Undrafted, 2019 · signed by …" where the data has it.
  - **The combine:** each drill with his result and a bar for his percentile among every player at his position tested since 2000. The timed drills count faster as better. Skipped drills read "did not test". The badge is a combine score, the average of the drills he ran ("Score 74 of 100"). A note explains pro days aren't in the data. A player with no combine row gets a one-line note instead of the panel.
  - **From Wikipedia:** the article's one-line description in the header, its opening paragraph, "Read on Wikipedia ↗", and the CC BY-SA 4.0 credit Wikipedia asks for. No Wikipedia photos: their licenses vary, and the page already has NFL headshots behind the admin switch.
  - The sticky section bar gains a "Before the NFL" link.

**Data build:**
- `tools/build_data.py` downloads `draft_picks.csv` and `combine.csv` with the other nflverse files.
- Draft joins on gsis_id. Combine joins on the PFR ID, falling back to name plus draft year plus school.
- Percentiles by position pool (WR and TE apart, as in §38) are computed once per build.
- Each player record gains `bf: { dr: [season, round, pick, team, school, posRank, posCount, before[], probowls, allpro], cb: { drill: [value, pct] }, sc: score, wk: [title, description, extract] }`.
- **Wikipedia:** one Wikidata query per build maps every P3561 ID to its enwiki title. Summaries are fetched only for rostered players without one cached. The cache is a `data/wiki.json` the build commits and refreshes monthly, about 1,800 calls the first time and a handful after. Requests carry a User-Agent naming the site, as Wikimedia asks.
- Nothing on the WordPress side calls Wikipedia; the plugin reads the synced data.

**Decisions for Gene:**
1. Show the Wikipedia paragraph, or only the link (pill) at a minimum? Default in the mock: both.
2. Keep the combine score, or show the drills only?

## 64. Growing traffic without ads: scope and plans (2026-11-15)

Gene asked for ways to grow visitors without paying for ads, then for a scope and plan for each. Six plans follow. Each says where the site stands today (checked live on 2026-11-15), what to build in the plugin (each goes through the usual scope, mock and build), what is Gene's to do by hand, the effort, and how to tell if it's working.

**Where the site stands:**
- Every page type has a title, a description and a canonical URL.
- Player and game pages carry share cards (og:image) and structured data (Person, SportsEvent).
- The app's pages are in the WordPress sitemap, which robots.txt lists.
- Google Analytics runs through Site Kit (tag GT-PB68KPF5).
- The email signup (WPForms 63, Brevo) shows only under the weekly posts.

**Gaps:**
- The draft and combine boards have no share card or structured data.
- Whether Search Console is connected isn't visible from outside.
- Nothing yet helps posting to Reddit or X, and there are no embeds.

**Suggested order** (by payoff for effort):
1. Plan 6, measurement. It comes first so everything after it can be judged.
2. Plan 1, search fixes.
3. Plan 3, email signups.
4. Plan 2, the share pack.
5. Plan 5, fantasy.
6. Plan 4, embeds and data stories.

### Plan 1. Search: get the pages that already exist found

**Goal:** more visits from Google for long-tail searches the big sites don't answer directly ("Justin Jefferson target share", "Vikings vs Packers matchup", "2026 combine 40 times").

**Build (plugin):**
- **1a. Search Console report (manual first):** pull the pages with many impressions but few clicks, and rewrite those titles and descriptions in `DBD_Router::seo_base()`. Titles lead with what people search ("Justin Jefferson stats 2026: targets, routes, EPA"), not the site's voice.
- **1b. Structured data where it's missing:**
  - The draft and combine boards get an `ItemList` (each pick or player as a `ListItem`) and a share card (the "page" card type with the year's headline).
  - Player pages add `sameAs` to the Wikipedia article §62 already stores, which helps Google tie the page to the right person.
- **1c. Internal links:** a "related" line at the end of each player page (his next game, his team's offense page, his draft class), and draft board names already link to player pages. The hub links to the newest draft and combine boards in the offseason (February to April).
- **1d. Fresher pages in the sitemap:** the app sitemap entries get `lastmod` from the data build's `built_at`, so Google recrawls pages that changed overnight.
- **1e. Seasonal prominence:** from mid-February to the draft, the home page's hero points at the combine, then the draft board. Gene's Divi home has a section for it, so this is a content change.

**Gene's part:**
- Confirm Search Console is connected in Site Kit, and submit `wp-sitemap.xml` there.
- Once a month, look at the "pages with impressions, few clicks" list (or hand it to Claude).

**Effort:** 1b plus 1d is one plugin release; 1c is a small one; 1a is ongoing, 30 minutes a month.

**Measure:**
- In Search Console: clicks and impressions for /player/, /game/, /draft/ and /combine/ pages, month over month.
- The click-through rate on the pages whose titles were rewritten.

### Plan 2. Communities: a weekly share pack for Reddit and X

**Goal:** a steady stream of visitors from the places fans already talk (team subreddits, r/fantasyfootball, r/nfl, NFL analytics X and Bluesky), earned by posting one useful chart and takeaway, not a bare link.

**Build (plugin): a "Share pack" tab in the Down by Down admin, refreshed each Tuesday from the week's data.**
- Five ready-to-post items, each a share-card image (the card renderer already exists), a one-line takeaway, and the page link:
  - the week's biggest win-probability swing;
  - a usage riser;
  - each team's "Keys to the game" read for its next opponent (one per team, for team subreddits);
  - the week's best and worst offense by EPA;
  - a fantasy target-share mover.
- **Copy buttons** for the text and download buttons for the images.
- **Nothing posts on its own.** Reddit and X rules and the community norms both call for a person posting.

**Gene's part:**
- Post two or three items a week by hand, image first with the link in a comment where a subreddit allows it.
- Follow each subreddit's self-promotion rule; the common guide is to contribute far more than you link.
- Use the same images on X and Bluesky, tagging the beat writers or analysts the chart is about.

**Effort:** one plugin release for the tab; about 30 minutes a week of posting.

**Measure:**
- Referral visits from reddit.com, x.com and bsky.app in Analytics.
- Which items get shared, so the weekly pack leans toward those.

### Plan 3. The Tuesday email: turn visitors into regulars

**Goal:** more signups from the people already visiting, and more forwards of each email.

**Build (plugin):**
- **3a. Signup in more places:** a quiet signup strip (the same WPForms form) at the end of game pages, player pages and the draft and combine boards, after the stats like the news blocks. Not a popup.
- **3b. The draft and combine angle:** in the offseason the form's line changes to "Get the combine and draft boards the week they land".
- **3c. A forward line in each email** ("Know someone who'd like this? Forward it; they can sign up at …"), plus one standout chart per email as the reason to forward.

**Gene's part:** check the Brevo free plan limit (300 emails a day) as the list grows. The list can be split across days, or the plan raised when it's worth it.

**Effort:** one small plugin release.

**Measure:** weekly new subscribers (Brevo), the signup rate per page type (a GA4 event on form submit), and email open and click rates.

### Plan 4. Things other sites link to: embeds and data stories

**Goal:** backlinks, which lift every page's search ranking, plus referral visits from fan blogs and team sites.

**Build (plugin):**
- **4a. Embeddable widgets:**
  - `/embed/player/{slug}/`, `/embed/team/{abbr}/` and `/embed/draft/{year}/{team}/` serve stripped-down versions (no site header) of a player's season card, a team's EPA card and a team's draft class.
  - Each carries a small "Down by Down" credit link and an "Embed" button on the full page that copies the iframe code.
  - Embeds load from the synced data like the pages do, cached the same way.
- **4b. Data stories, posted as WordPress posts with charts.** Two or three a year, timed to search interest:
  - "Which draft slots produce Pro Bowlers since 1980" (from the draft boards), in March and April.
  - "Do combine numbers predict careers? Every 40-yard dash since 2000 against career AV", in February.
  - "Every team's best and worst draft class since 2000", in the offseason.

**Gene's part:**
- Email a handful of fan blogs and podcasts in the fantasy and analytics space with a link to the embed or story most relevant to them. These are personal notes, not mass mail.
- Post the stories to the communities in Plan 2.

**Effort:** 4a is one plugin release; each story takes an afternoon with Claude doing the data and charts.

**Measure:** referring domains in Search Console, embed views (a GA4 event from the embed page), and referral visits.

### Plan 5. Fantasy: the biggest audience, every week

**Goal:** fantasy players come back several times a week in season; give them a reason to make Down by Down one of their stops.

**Build (plugin):**
- **5a. A weekly fantasy page,** `/fantasy/week/{n}/`, built from data the site already has:
  - target and carry share risers and fallers (the movers);
  - red-zone usage leaders;
  - matchup edges from "Keys to the game" (defenses that leak to tight ends, to the deep middle);
  - each player linking to his page.
- **5b. My team sharing:** a "Share my team's week" card that turns a saved lineup into a share image.
- **5c. Fantasy titles:** search-friendly titles on that page ("Week 11 fantasy usage risers and matchups").

**Gene's part:** the fantasy page is one of the share pack's weekly items (Plan 2); r/fantasyfootball's weekly threads are where it fits.

**Effort:** 5a is a mid-size plugin release (the data exists, the page is new); 5b is a small one.

**Measure:** visits to the fantasy page, returning visitors in season (Analytics), and My team shares.

### Plan 6. Measurement: know what's working

**Goal:** one monthly look that says which of these plans moves traffic, so time goes to what works.

**Build (plugin):**
- **GA4 events:**
  - email signup submitted;
  - share card downloaded or shared (the share buttons);
  - embed code copied, and embed viewed;
  - outbound clicks to YouTube and news (already links).
- **A "Growth" box on the admin Overview tab:** this week's new email subscribers (from Brevo, which the plugin already talks to), the share pack items used, and links to Search Console and Analytics.

**Gene's part:** confirm Search Console in Site Kit (also part of Plan 1), and keep a monthly half hour to look at the numbers, or hand them to Claude.

**Effort:** one small plugin release.

**Measure:** this plan is the measure. The monthly check covers:
- visits by source (search, social, email, referral);
- the top landing pages;
- new subscribers;
- referring domains.

## 65. Measurement: one monthly look at what's working (scoped and mocked 2026-11-15, `mockup-v40/`)

SCOPE §64 Plan 6, in detail. The goal is one page in the admin that answers "is it growing, and from where?" once a month, without opening four other tools.

**What's there today (checked live 2026-11-15):**
- Google Analytics loads on every app page through Site Kit.
- Search Console is connected in Site Kit. Its numbers can't be read from a server command (§64, 2.24.0), but Site Kit's own dashboard reads them in the browser as the signed-in user, and the new tab can do the same.
- The plugin already talks to Brevo and logs each Tuesday email's campaign.
- Nothing on the site sends its own Analytics events yet: share-card taps, copied links and signups aren't counted.

**65a. Events sent to Analytics** (in `dbd-site.js`, `compare.js` and `myteam.js`; each only when Analytics is on the page):

| Event | When | Details sent |
|---|---|---|
| `share` | the share-card button: the phone's share sheet, or the image opening | method (share sheet, image), type (player, team, game, page), id |
| `share` | Copy link on Compare and My team | method (copy link), type (compare, my team) |
| `sign_up` | a new subscriber lands on the post after confirming their email (`?dbd_joined=1`), once per browser session | method (email) |

Outbound clicks to YouTube and news sites need nothing from the plugin: Analytics counts them itself when its "Enhanced measurement" is on. Embeds (Plan 4) and the share pack (Plan 2) bring their own events when they're built.

**65b. A Growth tab in the plugin's admin,** the sixth tab, plus a small Growth box on the Overview linking to it. Everything compares the last 28 days with the 28 before:
- **Visits by source:** search, direct, social, email, referral, with the change for each. From Analytics.
- **Google search:** clicks, impressions and click rate.
- **Titles to tune:** the five pages with the most impressions and the lowest click rate. This is §64's monthly Plan 1a job, ready to hand to Claude.
- **Top landing pages:** the ten pages people arrive on.
- **Email:** subscribers now, the change in 28 days, and the last Tuesday email's opens and clicks. From Brevo; the plugin saves the list size once a day so it can show the change.
- **Shares and signups:** counts of the two new events.
- **Links:** Site Kit, Analytics, Search Console and Brevo, each opening the full report.

**How the numbers are read:**
- Analytics and Search Console: the tab asks Site Kit from the browser, the way Site Kit's own dashboard does, so it works for anyone who can see the Site Kit dashboard. If Site Kit doesn't answer (signed out of Google, or a Site Kit update changes its routes), those rows say so and keep their link.
- Brevo: from the server with the key the plugin already has, cached for an hour.
- Nothing is stored except the daily list size (90 days kept).

**Gene's part (about ten minutes, once):**
- In Analytics, Admin → Data streams → the site → Enhanced measurement: check "Outbound clicks" is on.
- After the release, in Analytics, Admin → Events: mark `sign_up` as a key event.
- Once a month: open the Growth tab, or hand Claude the "Titles to tune" list.

**Effort:** one small release, 2.25.0. It touches PHP (the tab, the Brevo reads), so Greptile reviews it.

**Undo:** the tab only reads; the events only add to Analytics. Turning the release back removes both, and the stored list sizes go with the plugin's other settings.

## 66. More signups for the Tuesday email (scoped and mocked 2026-11-15, `mockup-v41/`)

SCOPE §64 Plan 3, in detail. Today the signup form (WPForms #63, `[wpforms id="63" title="false"]`) shows only on the home page and under each weekly post.

**66a. A signup strip at the end of four page types:** game pages, player pages (kickers too), and the draft and combine boards.
- It sits after everything else on the page, below the news and videos, as one plain panel: a line, a sentence and the same form. Not a popup, nothing that moves.
- It uses the shortcode from the Week in review tab's "Signup under each post" setting, so changing the form there changes it everywhere.
- It only shows while the email is on and Brevo is set up, so it's never a dead form.
- Someone who has confirmed on this device (the "You're in" landing) sees "You're on the list" instead of the form.
- It has an id (`#dbd-sign`), so the email's forward line and any post can link straight to it.
- A new Analytics event, `generate_lead`, fires when the form is sent, with the page type. The Growth tab's Signups row becomes "41 confirmed, from 55 forms sent".

**66b. The line changes with the calendar:**

| Dates | Line | Sentence |
|---|---|---|
| September 1 to February 14 | The week in review, every Tuesday | The scores, the biggest swings and the players who rose, one email after every week. Free. |
| February 15 to April 30 | The combine and draft boards, the week they land | Every drill and every pick, the week the results are in. Then the week in review again from September. Free. |
| May 1 to August 31 | The week in review, every Tuesday from September | The scores, the biggest swings and the players who rose, one email after every week. Free. |

**Board emails, so the February line is true:** today the plugin only emails weekly posts, so nothing would arrive in March or April. The release adds two emails a year:
- The Tuesday 8 AM after a new year's combine results land and stop changing for two days: the combine card, the fastest 40, top vertical and most bench reps, the top ten, and a button to the board.
- The same after the draft: the draft card, the first pick, the team with the most picks, the first ten picks, and a button to the board.
- They use the Tuesday email's template, show in its send log, can be sent as a test first, and have the same Try again. The board page is their "View in browser".
- On the Week in review tab: a switch for board emails (on by default) and which one is next.

**66c. Two things in every Tuesday email:**
- **The standout chart:** "The swing and the play" gets the swing game's card, its win-probability line with the biggest swing marked, linking to the game. It goes into the weekly post itself, so the site and the email match. It's saved to the media library when the post is written, like the week card, so email apps load it from the site. Posts already published don't change.
- **A forward line** under the main button: "Know someone who'd like this? Forward it. They can sign up at downbydown.com." The link opens the post's signup form (`#dbd-sign`). Board emails get the same line, linking to the board's strip.

**Gene's part:** nothing to set up. As the list grows, keep an eye on Brevo's free-plan limit (300 emails a day).

**Effort:** one release, 2.26.0. The board emails are most of it. It touches PHP, so Greptile reviews it.

**Undo:** the strip only shows while the email is on; board emails have their own switch; the chart and forward line only affect posts written after the update.

## 67. One dark signup box across the site (scoped and mocked 2026-11-15, `mockup-v42/`)

Gene, on the live combine board: put the next-board block and the signup side by side, both dark like the combine block, then make the newsletter signup look the same across the site.

- **The plugin's signup (2.26.1):** the strip becomes a dark box built like the next-board block: a small red line ("The email: every Tuesday", or "the week they land" from February 15 to April 30), the big headline, the sentence, then the field and button on one line. The form's label is hidden from sight but kept for screen readers, and the field says "Your email". The red bar runs along the bottom.
- **On the draft and combine boards:** the next-board block and the signup sit side by side, the same height, and stack below 860px. Alone everywhere else (game, player and kicker pages).
- **Gene's Divi newsletter section** (the home page and under each weekly post, `divi/home-newsletter.html`): the same dark look, the field and button on one line, the email preview on the right unchanged. Claude sends the full updated code for its Code module; Gene pastes it.

## 68. The share pack: five things to post each week (scoped and mocked 2026-11-16, `mockup-v43/`)

Plan 2 of §64. Gene asked to scope it after 2.26.1. The goal is visits from the places fans already talk (team subreddits, r/nfl, r/fantasyfootball, X, Bluesky), earned by posting one useful chart and a plain takeaway, not a bare link. Gene posts by hand; nothing posts by itself.

**Where it lives:** a new Share pack tab in the Down by Down admin (the seventh, after Growth), its own submenu page like the others. Plugin 2.27.0.

**When it fills:** from the newest finished week (the week file with `complete` and its movers), the moment the sync brings in the last game, so it's ready Tuesday morning. A week picker shows earlier weeks of the season. Before Week 1 the tab says the pack starts after Week 1's games. Nothing is stored: the tab reads the week file each time it opens.

**The five items**, each with an image, three texts and buttons:
1. **The biggest swing.** The week's largest one-play change in win probability (`swings[0]`, the same one the weekly post uses). Image: the game's card, which already draws the win-probability line with the swing marked.
2. **A usage riser.** The biggest jump in snap share against his own earlier games (`movers.snaps.up`), quarterbacks left out (a new starter is the debut list's story). Image: a new card (below).
3. **Best and worst offense.** Every offense that played, by EPA a play for the week (`teams`). Image: a new card (below).
4. **A target-share mover.** The biggest jump in share of the team's targets (`movers.targets.up`), skipping the usage riser if he's the same player. Image: the riser card in its target-share version.
5. **Keys to the game, next week.** For every team playing next week, its offense's Biggest edge read against that opponent (`DBD_Takeaways::cards()`, the first card), for its own subreddit. Image: the game's preview card, which already shows both sides. Teams on a bye are left out; in the playoffs it follows the next round once it's scheduled.

An item whose data is missing (no swing, no mover) is left out, and the rest keep their numbers.

**The texts for each item:**
- **Reddit title:** the takeaway as one plain sentence, no link.
- **Reddit comment, with the link:** one line of context (the play, or what the page shows) and the page link, for subreddits that want the link in a comment.
- **X and Bluesky:** the takeaway and the link, with a count against 280 (a link counts as 23 on X). If it runs over, the result clause is dropped.
- **Copy** buttons on each; **Download image** (the card, saved with a file name like `dbd-week-9-swing-den-car.png`); **Open the page**.
- **Fits:** a hint of where it suits (r/nfl, r/fantasyfootball, the teams' subreddits), from a stored map of the 32 team subreddits.
- The writing follows the weekly post's rules: plain sentences, numbers from the data, no hype, hashtags or emoji. A play description loses its bracketed notes and any sentence nflverse cut off with an ellipsis.
- Links stay clean, with no tracking tags. Reddit readers distrust them, and the Growth tab already shows visits from reddit.com, x.com and bsky.app and the pages they landed on.

**Two new cards** (`DBD_Card`, drawn with the same kit and fonts as the others, 1200 × 630, served through `?card=` and cached and pruned the same way):
- **The riser card** (`pack-{season}-{week}-snaps` or `-targets`): the player's name, the share this week in his team's color, the sentence ("of the Giants' snaps against the Eagles, up from 33% in his 4 earlier games"), and a bar chart of that share game by game, this week's bar in team color, a dash where he didn't play, a dashed line at his earlier average.
- **The offense card** (`pack-{season}-{week}-offense`): "Who moved the ball", the best and worst offenses as two tiles (team, EPA a play, the score), and every offense that played as a bar from zero, best and worst in their team colors, the rest in quiet green and red.

**Not in this release:** posting for Gene, a log of what was posted, and tracking tags on the links.

**Tests:** a harness mode `pack` renders the tab in CI from a fixture week (all five items, the X count under 280, a missing mover leaves its item out), and the card harness draws both new cards.

**Gene's part:** post two or three items a week by hand, image first. Follow each subreddit's self-promotion rule (contribute far more than you link). Use the same images on X and Bluesky, tagging the beat writers or analysts the chart is about.

**Measure:** visits from reddit.com, x.com and bsky.app on the Growth tab, and which landing pages they reached, so the pack can lean toward what gets shared.

## 69. The share pack by email, Tuesday morning (scoped and mocked 2026-11-16, `mockup-v44/`)

Gene, after 2.27.0: "Build the email." This is the first step toward automating the share pack. Bluesky, a Facebook Page and X come later, once Gene has the accounts. Reddit stays by hand.

**Who gets it (Gene, building it):** several people, since Erik is helping post. The "Send to" box takes up to ten addresses, one per line. Each person gets their own copy, so nobody sees the others' addresses, and a retry goes only to whoever Brevo refused.

**What:** one email to each of them every Tuesday at 7:00 AM Eastern, an hour before the weekly post and the Tuesday email go out. It holds the newest share pack, so he can post from his phone.

**How it sends:** through Brevo's transactional email, with the API key the Tuesday email already uses (the same way the board-email tests send). It goes to each address on the list and is not a campaign, so it never touches the subscriber list. It counts toward Brevo's 300-a-day free limit as one email.

**When:**
- When a sync brings in a finished week that hasn't had its pack emailed, the plugin books one send for that week's Tuesday at 7:00 AM Eastern, or a minute later if that time has passed.
- Each pack week goes out once.
- A failed send tries again on the Tuesday email's schedule (`DBD_Email::TRIES` and `RETRY`). After the last try, the Share pack tab shows the error and offers Try again.
- Before Week 1, or with the email turned off, nothing is booked. A week more than two days past its Tuesday (the plugin installed late, or the data came in late) is marked and never sent.

**What's in it** (light, plain, built from the same `DBD_Pack` items as the tab):
- **Subject:** "Week 9 share pack: Broncos’ 43-point swing, Singletary’s 93%". The two lead items, each kept short.
- **Opening line:** "Five things to post this week. Long-press any text to copy it; tap an image to open it full size and save it."
- **Items 1 to 4,** each with:
  - its number and name;
  - the card image, linked to the full-size card;
  - the Reddit title, the Reddit comment and the X and Bluesky post as three labeled blocks, with the post's length against 280;
  - "Fits:" and an "Open the page" link.
- **Item 5,** keys to the game: each game's matchup, then a line for each offense (its subreddit, its read and its link), so a team's text can be copied straight into its subreddit. The game cards aren't in the email, to keep it short; the tab has them.
- **Footer:** an "Open the Share pack" button (the admin tab) and "Turn this email off on the Share pack tab."

**On the Share pack tab,** a new box at the top, "The Tuesday email to you":
- An on/off switch, on by default.
- Who it goes to: one address per line, up to ten, defaulting to the test address on Week in review.
- A "Send the Week 9 pack now" button, which sends the week shown to everyone on the list right away without changing the Tuesday booking.
- A status line: "Week 9 pack sent Tuesday, Nov 10, 7:00 AM", "Week 10 pack booked for Tuesday, Nov 17, 7:00 AM", or the last error with Try again.
- If Brevo isn't set up, the box says so and links to Week in review.

**Tests:** the harness builds the email from the newest pack (subject, the four items, the keys, no unescaped text, every link absolute). It checks the booking rule (a new week books once; a sent week doesn't book again; the time is Tuesday 7:00 AM Eastern, or a minute after now when that's passed) and that the admin box renders.

## 70. The data build checks every hour (built 2026-11-17)

**Why:** GitHub starts scheduled runs late and sometimes drops them. Over Nov 16–17 only 4 of 11 scheduled builds ran, and both Tuesday-morning builds after Monday night never started, so the Chargers–Ravens game wasn't on the site at 6 AM even though nflverse had posted it at 12:30 and 5:00 AM ET. nflverse itself avoids this by starting its builds from outside GitHub.

**What changed** (`.github/workflows/build-data.yml`, no plugin change):

1. **Hourly at :37** from September to February, in place of the three daily runs and the game-night extras. A dropped run now costs an hour.
2. **A cheap first check.** A `check` job reads the upload time and size of every nflverse file the build uses, the last commit of nfldata's `games.csv`, today's date, and our own `tools/` and workflow file, and hashes them. If a finished build already saw that hash (kept in the Actions cache), the run stops in seconds: nothing downloaded, committed or synced. A new day always builds once, since player ages and the Wikipedia cache depend on the date. A manual run always builds unless "force" is unticked.
3. **Outages stop quietly.** If a download fails (no answer, or a server error after curl's retries), or play-by-play or weekly stats are missing in a season that already has games in `/data` (nflverse can drop a file for a moment while re-uploading it, and building without it would empty the site), the run leaves `/data` alone with a warning and the next hour tries again. It fails (and GitHub emails) only when `/data`'s `built_at` is more than two days old, or our own build breaks.

Everything after the downloads is unchanged: commit only when the data changed, then ping the site.

## 71. Post to r/downbydown from the Share pack tab (scoped and mocked 2026-11-18, `mockup-v45/`; ALL DECIDED)

**Why:** Gene set up r/downbydown. Reddit closed open API sign-ups in November 2025 (new apps need approval under its Responsible Builder Policy), so posting for him isn't dependable. What does work without any API: Reddit's new-post form takes the title and link in the address, the way X's share link does. One click opens the form filled in; Gene or Erik clicks Post.

**What it does:**

1. **A "Post to r/downbydown" button on every pack item** (swing, snaps, offense, targets) and on **every keys side** (13 games × 2 this week; post the few you like). Opens `https://www.reddit.com/r/{sub}/submit?url={link}&title={title}` in a new tab. Title = the item's Reddit title (already under Reddit's 300-character limit); link = the item's page.
2. **It's a link post, so the card is the preview.** Reddit can't take an image file through the address, but a link post shows the page's `og:image`. The swing and keys already point at game pages whose share image is the game card. For the three pack-only cards (snaps, targets, offense) the link adds `?share={card key}`; a page asked for with a valid `pack-week-N-…` key prints that card as its `og:image` / `twitter:image` and puts the same address in `og:url`. `rel=canonical` stays the clean address, so search engines see one page. Any other `share` value is ignored. Each week's key differs, so Reddit never shows last week's preview.
3. **One setting on the tab: "Your subreddit"** (default `downbydown`). Empty hides the buttons. Stored as `dbd_pack_sub`, letters, digits and underscores only.
4. **Nothing else on the tab changes:** the Copy buttons, the X and Bluesky text, and the "Fits" line for team subreddits stay. Team subreddits stay manual (automated self-links there read as spam).

**Prefill test PASSED (Gene, 2026-11-18):** the test link opened r/downbydown's new-post form as a link post with the title word for word and the link filled in, and Reddit pulled the page's share card as the preview. Reddit's form also has an optional body box; it stays empty (the first-comment text stays a Copy button).

**Decisions (all decided 2026-11-18):**
1. Keys: a button on **every side** (26 this week); Gene and Erik pick which to post.
2. The Tuesday pack email gets the same **"Post to r/downbydown" links** on every item and every keys side, so Erik can post from his inbox. Hidden when the subreddit setting is empty.

**Tests:** the harness checks each button's address (right subreddit, encoded title and link, `?share=` only on pack-only cards), that a page with a valid `share` key prints that card in `og:image` and `og:url` but keeps the clean canonical, and that an invalid key changes nothing.

**2.29.1 (Gene, 2026-11-18):** each keys side also gets **Post to r/{team subreddit}** next to Post to r/downbydown, using the team's subreddit from `DBD_Pack::SUBS` (the same one the "Fits" hint shows), on the tab and in the Tuesday email. `reddit_url()` takes an optional subreddit. The team buttons don't depend on the "Your subreddit" setting. The four main items keep only the r/downbydown button.

## 72. Post on X and Post on Bluesky buttons (scoped and mocked 2026-11-18, `mockup-v46/`)

**Why:** Gene set up X (@dxd_NFLfootball) and Bluesky (downbydown.bsky.social). Same idea as §71: one click opens the site's compose box with the post written, link included; Gene or Erik clicks Post. Bluesky auto-posting is a later scope; X stays on buttons (its posting API now costs money).

**What it does:**

1. **Post on X** and **Post on Bluesky** buttons next to the "X and Bluesky" text on each of the four main items, and on every keys side (next to its Reddit buttons). Each opens the site's official compose link in a new tab:
   - X: `https://x.com/intent/post?text={text}`
   - Bluesky: `https://bsky.app/intent/compose?text={text}`
2. **The text is the pack's existing "X and Bluesky" post,** with the item's link swapped for its `share_link()` (§71), so the snaps, targets and offense posts preview their own pack card. X shows the card from the page's `twitter:image` (already `summary_large_image`); Bluesky's composer turns the link into a link card from `og:image`.
3. **Bluesky's 300-character count includes the link** (X counts any link as 23). Where the text plus the full link runs over 300, the Bluesky button uses the same fallback the X text already has: the short takeaway, then a cut at a word.
4. **The Tuesday pack email** gets the same "Post on X · Post on Bluesky" links on every item and keys side.
5. **Your accounts:** next to "Your subreddit", an **X account** field (default `dxd_NFLfootball`) and a **Bluesky** field (default `downbydown.bsky.social`). The X handle goes in every page's `twitter:site` tag, so links shared on X credit the account. Either field empty hides that site's buttons.

**Before building, two tests (Gene, signed in, from his own browser):** the mock's test links open X's and Bluesky's compose boxes with this week's snaps post. Don't post; confirm the text and link are filled in, and whether a preview card appears. (Today the preview is Chimere Dike's snaps card, since `?share=` is live.)

**Tests:** the harness checks both addresses decode back to the post text with the share link, the Bluesky text stays within 300 with the full link, empty handles hide the buttons, the email carries one X and one Bluesky link per item and keys side, and `twitter:site` is on every app page.

## 73. Share on Facebook, a caption and a square for Instagram (scoped and mocked 2026-11-18, `mockup-v47/`)

**Why:** Gene set up Instagram (@down_by_down) and a Facebook group (facebook.com/groups/988685080499981). Neither takes a fully prefilled post: Facebook's share link fills in only the link (it dropped prefilled text years ago, and has allowed no posting to groups through its API since 2024), and Instagram has no compose link at all (and caption links aren't clickable). So: get as close to one click as each allows.

**What it does:**

1. **Share on Facebook**, on each of the four main items and every keys side, after the X and Bluesky buttons. One click does two things: it copies the post text, and it opens `https://www.facebook.com/sharer/sharer.php?u={share link}` in a new tab. Facebook's share box shows the link with its card (the pack card for snaps, targets and offense, via `?share=`). Gene picks **Share to a group**, chooses Down by Down, and pastes. The button's label changes to "Copied, now paste" for a moment so it's clear the text is on the clipboard. The text is the takeaway without the link (the card carries it).
2. **Copy for Instagram**: a caption field on each main item and keys side, with its own Copy button. The caption is the takeaway, a blank line, "Full chart: link in bio (downbydown.com)", a blank line, then hashtags: `#NFL`, the teams' nicknames (`#Commanders #Giants`), plus `#FantasyFootball` on the snaps and targets items. Post it with the item's Download image. The 1200×630 card is within Instagram's widest feed shape (1.91:1); tall 1080×1350 cards are a separate step later, if Instagram earns it.
3. **Settings,** with the other accounts: **Facebook group** (default the group's address; empty hides the Facebook buttons, and when set the tab shows an "Open the group" link) and **Instagram** (default `down_by_down`; empty hides the captions).
4. **The Tuesday pack email** gets "Share on Facebook" links (the email can't copy to the clipboard, so its link only opens the share box, and the Facebook text sits in the email to copy by hand) and the Instagram caption under each item and keys side.
5. **Gene, once:** put downbydown.com in the Instagram bio, so "link in bio" leads somewhere.
6. **Instagram squares (added by Gene, 2026-11-18; `mockup-v47/squares.html`):** a 1080×1080 graphic for each of the four main items and every keys side, with a **Download square** button next to Download image (and in the email, a "Square for Instagram" link next to each image). Each square is drawn by `DBD_Card` on the cards' cream: the takeaway set large in Barlow Condensed (the item's short takeaway; a keys side's headline and line), the item's own 1200×630 card scaled to 960 wide under it, and a red rule with "downbydown.com" and "Link in bio" at the foot. No second logo: the card inside carries it. Card keys `ig-week-{N}-{swing|snaps|offense|targets}` and `ig-week-{N}-keys-{game id}-{team}`, cached and pruned like the other cards; the headline shrinks to fit four lines.

**Facebook test PASSED (Gene, 2026-11-18):** the share link opened Facebook's share box with the link card, and Share to a group let him pick Down by Down.

**Decisions (decided 2026-11-18):**
1. Keys sides get Share on Facebook, the Instagram caption and a square too, like the main items: **yes**.

**Tests:** the harness checks every square key is valid and draws at 1080×1080 (CI renders them, with and without logos, and a bad key fails), the share address decodes to the share link, the Facebook text has no link, every caption has the takeaway, the bio line and its hashtags (#FantasyFootball only on snaps and targets), cleared settings hide each, the email counts, and pack.js copies the text from the Facebook button.

## 74. The Share pack tab, simplified (scoped and mocked 2026-11-18, `mockup-v48/`; built as 2.32.0)

**Why:** after §68–73 the tab does a lot, and it reads like it. Before the first item, Gene meets the email box, a row of five account fields that wraps, a week picker and a paragraph of instructions. Each item then shows four text boxes and seven buttons in two places, and each keys side has nine buttons. Gene: "make it much simpler to understand." Same features, less to read.

**What changes (no new features, nothing removed):**

1. **The top is three lines:** "Week 10 pack" with the week picker and when it was ready; one sentence on how the buttons work; and the email's status in one line ("Emailed to 2 people Tuesday, Nov 17 at 7:00 AM", or what's wrong) with a "Change the list" link to the settings.
2. **Each item:** its number and name; the card with **Download image** and **Download square for Instagram** under it; the takeaway as plain text; then **Post it** with one button per place, in one row and always in this order: **r/downbydown, X, Bluesky, Facebook, Instagram**. The Instagram button copies the caption (the square is under the card). A line under the row names the other subreddits it fits, to post by hand.
3. **The four texts** (Reddit title, Reddit first comment, X and Bluesky, Instagram caption) fold away under **Texts to copy**, closed by default, each still with its Copy button. The X count stays on the X and Bluesky box.
4. **Keys to the game:** each game is a heading with "Download the game card"; each side is one line (team mark, its edge in bold, the numbers) with one row of small buttons in the same order, plus the team's own subreddit after r/downbydown and **Square** at the end. Each game's texts fold under its own "Texts to copy".
5. **Settings go to the bottom,** in one box that opens on click: "Settings: the Tuesday email and your accounts", with the email (on/off, the list, the last sends, Send now) and the five accounts in labelled rows, and one **Save settings** button for all of it. It opens on its own after a save, an error, or a send, so the notice is next to what changed.
6. **Buttons all look the same** apart from each site's color: one size per row, the labels are just the site's name.

**Under the hood:** the email list and the accounts save in one form. They're two settings groups today (the list is in `dbd_pack`, the accounts in `dbd_pack_sub`, kept apart because options.php resets a group's unposted options); one form posting both groups' options to one handler (admin-post `dbd_pack_settings`, with a nonce) that sanitizes each with its existing callback. The Send-now and Try-again forms stay as they are, inside the box. The page's notices move into the box.

**Built as mocked (Gene: "Build it", 2026-11-18).** Small additions: the card links to its page (the old "Open the page" button), and a Try again button sits on the status line at the top when a send failed.

**Tests:** the admin harness checks the new order of the post row, the folds closed by default, the settings box with every field name, one Save, and that the settings box is open when `?pack=` or `settings-updated` is in the address; the admin-post handler saves both groups' fields with their sanitizers and refuses a bad nonce.

## 75. Week leaders in the Share pack (scoped and mocked 2026-11-18, `mockup-v49/leaders.html`; built as 2.33.0)

**Why:** Gene: "how about some weekly stat leaders? Like leading QB's, TD, Rushing, Receiving and defense?" The pack has the week's biggest swing and its risers, but not the simple leaderboard fans share most.

**What it does:**

1. **A new pack item, "Week leaders"**, with the same parts as the others: a 1200×630 card, its Instagram square (`ig-week-N-leaders`), the Post it row (r/downbydown, X, Bluesky, Facebook, Instagram), and the four texts folded under Texts to copy. "Fits" r/nfl and r/fantasyfootball. Also in the Tuesday pack email.
2. **The card (`pack-week-N-leaders`):** "WEEK N LEADERS", then five panels side by side, each with the leader big (team mark, name, the number) and a line of detail, and the next two under a rule:
   - **Passing:** passing yards (completions of attempts, TD, INT).
   - **Rushing:** rushing yards (carries, TD).
   - **Receiving:** receiving yards (catches, TD).
   - **Touchdowns:** rushing plus receiving touchdowns (how many of each); ties broken by yards from scrimmage.
   - **Defense:** the team that allowed the fewest EPA a play, with the points it allowed and to whom.
3. **Where the numbers come from:** the week's box scores (`data/box/wN.json`, every offensive player's line, already built nightly) and the week file's team defense (`depa`). No new data. Full names from the players index, falling back to the box score's short name. A week only gets the item once all its games are final, like the rest of the pack.
4. **The texts:** Reddit title "Week 10 leaders: Joe Burrow threw for 409 yards and 4 TDs, James Cook ran for 157, Ja'Marr Chase caught 11 for 231, Christian McCaffrey and George Pickens scored 3 each, and the Rams held the Cardinals to 6." (under 300); the X and Bluesky text and the square's headline use the short version (passing, rushing, receiving, defense); the first comment links the week page.

**Decisions (decided 2026-11-18, built as 2.33.0):**
1. Defense: the **team** that allowed the fewest EPA a play (one week of individual sacks and interceptions is mostly ties).
2. Where it sits: **item 5, before Keys to the game**, which becomes 6.

**Tests:** the harness checks the five leaders against the box score for the newest week (the top passing yards, rushing yards, receiving yards, touchdowns and team defense), the card and its square draw (CI renders both, with and without logos), the texts' lengths and links, the item's place in the fixed order, and the email's count.

## 76. Instagram posts itself (scoped and mocked 2026-11-18, `mockup-v50/`; decided; built as 2.34.0)

**Why:** Instagram is the one place a link can't fill in a post (§73), so every week Gene downloads squares and pastes captions by hand. Meta's posting API (Instagram API with Instagram Login, `instagram_business_content_publish`) lets the plugin publish for the account it's connected to; for your own account the app needs no Meta review. Gene: "How can we automate the IG stuff?"

**What it does:**

1. **A carousel on Tuesday, then one post a day (see Decisions).** Tuesday at 9:00 AM Eastern (two hours after the pack email, so Gene and Erik see the week first), the plugin posts one carousel to @down_by_down: the five item squares in pack order (swing, usage riser, best and worst offense, target-share mover, week leaders), with one caption. Then each item gets its own post, one a day. Keys to the game stay manual.
2. **The caption:** "Week 10 in five charts:" then one short line per slide (the item's short takeaway), a blank line, "Full charts: link in bio (downbydown.com)", a blank line, and hashtags (#NFL, #FantasyFootball, and the teams in the slides, no more than 15). Under Instagram's 2,200 characters.
3. **JPEG copies of the squares.** The API takes JPEG only. A square asked for with `&fmt=jpg` is served as a JPEG (quality 90), cached beside the PNG and pruned with it. Instagram fetches each image from its public address.
4. **Publishing, the way Meta asks:** for the carousel, a container per square (`is_carousel_item=true`), a carousel container (`media_type=CAROUSEL`, `children`), then `media_publish`; for a daily post, one image container, then `media_publish`; when publish doesn't return an id, check the container's `status_code` once a minute for up to five minutes. Retries like the Tuesday email (every 10 minutes, 7 tries); after the last, an email note to the test address and **Try again** on the tab. A week more than two days past its Tuesday is skipped, as with the email. A week is posted once (`dbd_ig_post` keeps season-week → state and the media id).
5. **On the Share pack tab:** the status line at the top gains Instagram ("Week 10 carousel posted Tuesday, Nov 17, 9:00 AM · View on Instagram"), and the settings box gets an **Instagram posting** section: on/off, the access token (pasted once, shown as "connected as @down_by_down" after a check against the API, never printed back), and **Post the Week 10 carousel now**. The token is kept in a non-autoloaded option.
6. **The token stays alive.** Instagram's long-lived token lasts 60 days. Every week the plugin refreshes it (`refresh_access_token`); if a refresh fails, the tab and the Overview's "Needs a look" say so, with a week of the old token's time left to paste a new one.

**Gene, once (about 15 minutes):**
1. In Instagram, switch @down_by_down to a professional account (Creator or Business).
2. At developers.facebook.com, create an app, add the **Instagram** product, and choose **API setup with Instagram login**.
3. Under **Generate access tokens**, add @down_by_down, accept the tester invite in Instagram (Settings → Website permissions → Apps and websites), then **Generate token** and paste it into the plugin.

**Decisions (Gene, 2026-11-18): "one carousel, then a post every day", at 9:00 AM:**
1. **Tuesday 9:00 AM Eastern: the carousel**, the five item squares as above (the week at a glance).
2. **Then one post a day, Wednesday to Sunday at 9:00 AM Eastern, one item each, in pack order:** Wednesday the biggest swing, Thursday the usage riser, Friday the best and worst offense, Saturday the target-share mover, Sunday the week leaders. Each is a single image post: the item's square and its Instagram caption (§73: the takeaway, the bio line, its hashtags). A week missing an item (no riser that week) skips that day.
3. The Thursday keys carousel (proposed earlier the same day) is dropped; keys stay manual.
4. All six posts run on the same booking, retries, late-skip (a post more than a day past its slot is skipped, not sent late), Try again and Post now, each with its own state (`dbd_ig_post` keys `season-wN-carousel`, `season-wN-swing`, …), and the status line shows the last post and the next one booked.

**Tests:** the harness builds the carousel and the five daily posts for the newest week (their days, order and captions), (five slides, the bio line, at most 15 hashtags, under 2,200), checks the JPEG square is 1080×1080 JPEG, runs the publish flow against a fake API (containers, carousel, publish; a missing id answered by status polling; an error retried; a late week skipped; a week posted once), the token refresh (a good refresh saves the new expiry; a failed one raises the warning), and the tab's new strings.


## 77. Instagram posting with a Unified-login token (2026-11-18; built as 2.34.1)

Connecting 2.34.0 showed that Meta no longer offers "API setup with Instagram login" to new apps: "API setup with Instagram login is not available for newer apps. Your app uses API setup with Unified login instead." Unified login gives a system-user access token (Facebook Login for Business, `instagram_basic` + `instagram_content_publish`) that starts `EAA`, works on `graph.facebook.com`, and never expires.

1. A token starting `EAA` is the Unified-login kind; anything else is the Instagram-login kind and works as in §76.
2. The Unified kind needs the Instagram account ID (the number under the account in the Meta app; ours is 17841433054101334). It's a new field in the Share pack settings, kept in `dbd_ig_set['account']` (digits only). On save the pair is checked with `GET /{id}?fields=id,username` on graph.facebook.com; a failure keeps nothing. Changing the ID with a kept token checks the pair again; when a check fails, the ID goes back to what it was, so it never names an account the kept connection doesn't post to (Greptile, PR #145).
3. The posting steps are the same (containers, carousel children, `media_publish`, `status_code`, `permalink`), sent to graph.facebook.com/v24.0/{id}/….
4. The token is kept with `expires` 0, never running out: no renewal and no "runs out" warning. The weekly event checks it instead; when Instagram stops taking it, the tab and the Overview say "Instagram stopped taking the token (…). Paste a new one." It still counts as connected, so a post that fails goes through the usual retries and note.

**Tests:** the harness's fake API answers on both hosts and records which one each call went to: the token kinds, the ID cleaned to digits, a missing ID or a bad token or an unknown account keeps nothing, a good pair is kept never running out and checked on graph.facebook.com, posts go there, the weekly check isn't a renewal and its failure warns while a pass clears it, and an IG token still goes to graph.instagram.com. The admin harness looks for the new field.

## 78. The weekly fantasy page (scoped and mocked 2026-11-18, `mockup-v51/`; decided; built as 2.35.0)

§64 Plan 5a. Gene: "Scope the fantasy page." Mid-season, the one traffic plan that pays every week now.

**What the site already has (checked 2026-11-18), so the page doesn't repeat it:**
- The Week in review page's Movers band: one game's jump in snap or target share against the season (`movers.json`).
- The Matchups page's full chart: every defense's rank in points allowed by position, in all three formats (`fantasy.json`).
- Keys to the game: each side's biggest edge for next week (`DBD_Pack::keys`).
- My team, fantasy points on every player page, the leaders boards.

**What the page adds:** one stop for the coming week, built for the start/sit and waiver question. It looks forward (next week's opponent on every row), uses a three-game trend instead of one game, and adds red-zone usage, which nothing on the site shows yet.

**Address and title:**
- `/fantasy/week/{n}/` for the coming week (Week 11 now, data through Week 10). `/fantasy/` shows the current one.
- Title: "Week 11 fantasy football: usage risers, red zone and matchups". Description names the top riser at each position.
- Canonical, the sitemap (lastmod = the build), and a share card.

**The page, top to bottom** (the site's own panels, rows and format switch, same as the Week in review page):
1. **Header:** "Week 11 fantasy", a line of data through Week 10, games and byes, and the Standard / Half PPR / PPR switch (remembered on the device, as now). Jump links.
2. **Usage risers:** three panels, RB, WR and TE, five each.
   - Share over his last three games against his earlier games. Backs: share of the team's carries plus targets. Receivers and tight ends: share of the team's targets.
   - Each row: face, name, team, a sparkline of the share game by game, "+15 pts, 26% → 41%", points a game over the three (in the chosen format), and next week's opponent with the defense's rank against his position, marked soft (1st–8th most allowed) or tough (25th–32nd).
   - Out: players on bye, and anyone with fewer than two games on each side of the split.
3. **Fallers:** one panel, three per position, the biggest drops among players who had at least 15% before.
4. **Red zone:** two panels, the last three games inside the 20. Backs: carries plus targets, how many inside the 5, touchdowns, share of the team's red-zone plays. Receivers and tight ends: targets, the same columns. Six each.
5. **Matchups at a glance:** four small panels (QB, RB, WR, TE): the four softest matchups this week and the two toughest, in the chosen format, each "offense vs defense, 6th most allowed, 26.7 a game". A link to the full chart on the Matchups page.
6. **Edges from Keys to the game:** every game in one list, each side's biggest edge in a line, linking to the game page.
7. **On bye:** the teams off and each one's top three scorers, so readers know who to replace.

**Data:**
- The build (tools/build_data.py) writes `data/fan/w{n}.json` for the coming week: the risers, fallers, red zone, matchups and byes, worked out from the plays files (team totals counted from every target and designed run, so a player missing from a roster can't inflate a share).
- It is rewritten every hourly build until the week's first kickoff, then left alone, so each week's page stays as it was before the games. Past weeks stay up at their addresses.
- The keys edges come from the plugin at render time, as now.

**Links in:** the Week in review page's subtitle ("Fantasy for Week 11"), the Matchups page's fantasy chart heading, My team, and the hub. Gene adds "Fantasy" to the Divi menu.

**Not in this release:** 5b (share my team's week) and a fantasy item in the share pack.

**Decisions (all made):**
1. **Trend window:** DECIDED 2026-11-19: last three games against the earlier ones (Gene: "Last three").
2. **Share pack item:** DECIDED 2026-11-19: later, after the page has run a week or two; not in this release (Gene: "Later").

**Effort:** one build change and a mid-size plugin release.

**Measure:** visits to `/fantasy/`, returning visitors on Wednesday to Sunday in Analytics, and Reddit referrals once it's in the share pack.

**Tests:** the build checks the file's shape and that no team on bye appears in the lists; the harness renders the page for the newest week, checks every section, the format switch, the share card (1200×630), the title, and that an unknown week is a 404.

## 79. Pass rushers: pressures against sacks (scoped and mocked 2026-11-19, `mockup-v52/`; all decided; built as 2.36.0)

Gene shared a fan account's pass-rusher chart (1,800 likes in seven hours) and asked what I made of it, then: "Scope it." The site's defense files already back up its Dallas Turner numbers (8 sacks, 30 pressures, 22 QB hits). Individual pass rushers aren't ranked anywhere on the site today: the Leaders page's Defenses tab ranks the 32 units, and defenders appear only on their own team's defense page.

**What it adds:** one chart of every pass rusher with a regular role. Pressures a game run across, sacks a game run up, so a reader sees at a glance who gets there and who finishes. It's our own chart from our own numbers, not a copy of the post's.

**Where:** a Pass rushers band at the top of Leaders → Defenses (`/leaders/def/#ld-rush`), above the team boards.

**The band, top to bottom:**
1. **Heading:** "Through Week 10 · 101 rushers, a game each", with a Highlight menu (All teams, then the 32 teams by nickname).
2. **The read:** who gets there most (Greg Rousseau, 4.1 pressures a game, 37 in all) and who finishes most (Will Anderson Jr., 10.5 sacks, 1.17 a game).
3. **The chart:**
   - every rusher as a dot in his team's color, with dashed lines at the middle of the pack on each axis
   - the top eight on each axis named
   - a tip on each dot: pressures, sacks, QB hits, games and snap share
   - highlighting a team dims everyone else and names that team's rushers (the Vikings: Turner, Van Ginkel, Cashman, Wilson, Rodriguez, Ingram-Dawkins); the choice is remembered on the device
   - on a phone, a smaller chart with larger type that names the top three on each axis
4. **The table:** the top ten by pressures a game, with pressures, sacks, QB hits, tackles for loss and snap share, and Show all 101. The highlighted team's rows are shaded. On a phone it keeps the rank, the player, pressures a game and sacks.
5. **The note:** what counts and where the numbers come from.

**Who counts:** defensive linemen and linebackers who played at least half their team's games, on 40% or more of the snaps in the games they played, with at least one pressure a game. That's 111 through Week 10. The mock showed 101: it read the build's snap share, which divides by the team's games, so players who missed games fell short (Ed Oliver: 35% of the team's snaps is 52% of his own; Greptile, PR #147). Rusher names link to their team's defense page, since defenders have no player pages.

**Sources, said plainly on the page:** pressures are Pro Football Reference's charting; sacks, QB hits and tackles for loss are nflverse's play-by-play. The two don't always add up the same way (Will Anderson Jr. has more sacks plus hits than charted pressures), so the chart keeps one source on each axis.

**Share card and square:** `pack-week-N-rush` (1200×630) and `ig-week-N-rush`, drawn only for the week the defense files run through, in the site's card style:
- the title "Pass rushers"
- three tiles: most pressures, most sacks, and the number of rushers
- the chart on the green panel, naming the top three on each axis

The Instagram square puts the short version above it, as the other squares do.

**Share pack item** (decided: weekly; item 6, Keys to the game moves to 7; it rides the Tuesday Instagram carousel, with no day of its own):
- **Title:** "Every NFL pass rusher through Week 10, pressures a game against sacks a game (101 rushers with a regular role)".
- **Short version:** "Pass rushers through Week 10: Greg Rousseau gets there most (4.1 pressures a game) and Will Anderson Jr. finishes most (10.5 sacks). All 101 on one chart."
- **Fits:** r/nfl.
- **Link:** the band.

**Data:** no build change. The plugin reads `defense/{TEAM}.json` (`defenders`: g, snap, prs, sk, qbh, tfl) at render time, cached with the data version.

**Labels:** a label never sits on another label or on a dot. Near the right edge it moves above its dot.

**Not in this release:** each team's defense page with its own rushers highlighted on the same chart, and a week-by-week view.

**Decisions (all made):**
1. **Axes:** DECIDED 2026-11-19: pressures a game against sacks a game (Gene: "Pressures vs sacks").
2. **Share pack:** DECIDED 2026-11-19: a weekly item, the card plus the square, every Tuesday with the pack (Gene: "Weekly item").
3. **Who counts:** DECIDED 2026-11-19: half the games, 40% of the snaps and a pressure a game, 101 rushers through Week 10 (Gene: "40% of snaps").

**Effort:** a small-to-mid plugin release (a band, a new card drawing, a share pack item) and no build change.

**Measure:** visits to `/leaders/def/`, the Highlight menu's use (Analytics event), and referrals from the posts.

**Tests:** the harness renders `/leaders/def/` and checks:
- the band, the dot count and the named rushers
- that no qualifier misses the rules
- the table's top ten and Show all
- the card (1200×630) and the square (1080×1080)
- the share pack item's text

## 80. A chart on every position tab of Leaders (scoped and mocked 2026-11-19, `mockup-v53/`; all decided; built as 2.37.0)

Gene, on 2.36.0's pass rushers band: "I like it, just put it in a place that makes sense and not just at the top of the page like that ... unless we scatter plot the other positions using the same type of graph." Then: "Every position."

**What changes:** every player tab on Leaders opens with one chart in the pass rushers' style, then its boards. The chart becomes part of every tab instead of something dropped onto one. Pass rushers move to a tab of their own, and Defenses goes back to the 32 team units.

**The tabs, in order:** Fantasy · Wide receivers · Tight ends · Backs · Quarterbacks · Kickers · **Pass rushers** (new, `/leaders/rush/`) · Defenses.

**The charts:** each uses the tab's own Scorecard metrics and its own pool, so the dots match the boards below. Each tab gets a chart:

| Tab | Across | Up | Pool (through Week 10) |
|---|---|---|---|
| Wide receivers | Target share | EPA per target | 15+ targets, 115 |
| Tight ends | Target share | EPA per target | 15+ targets, 48 |
| Backs | Touches per game | Yards per touch | 30+ touches, 75 |
| Quarterbacks | EPA per dropback | CPOE | 50+ attempts, 42 |
| Pass rushers | Pressures a game | Sacks a game | as §79, 112 |

Fantasy, Kickers and Defenses get no chart in this release.

**Each chart:**
- A heading in the tab's band style, for example "Targets and what they're worth".
- The read: who leads each axis, with the volume behind the efficiency leader. For example, Tyquan Thornton gets the most from each target, +1.10 EPA, on 15 targets.
- Team-colored dots, sized by volume (targets, touches or attempts), so a 15-target sample can't pass for a star.
- Dashed lines at the middle of the pool, and a darker zero line where an axis crosses zero.
- The top six on each axis named, and tips on every dot.
- The same Highlight menu. The team you pick is remembered on the device and carries to every tab: pick the Vikings once, and every chart shows them.
- A phone chart with larger type that names the top three on each axis.
- A short note on what counts.
- The boards follow, unchanged.

**Pass rushers' tab:** the 2.36.0 band (chart, read and table with Show all) moves there as it is, because no board lists rushers. The share pack item stays item 6, and its link becomes `/leaders/rush/`.

**Labels:** a name sits right, left, above or below its dot, wherever it covers no other name and no dot. If no spot is clear of dots, it may sit over a dot. If no spot is clear of other names, the name is left off and the dot keeps its tip. The box allows for the type's full height. This also fixes two overlaps on the live pass rushers chart: Hutchinson and Robinson on desktop, Rousseau and Turner on the phone.

**Code:** the chart in `DBD_Rush` becomes a general one, `DBD_Scatter`, used by all five tabs. The rushers keep their own rows. The position tabs read `players/leaders.json` (the boards' file), so there's no build change. `rush.js` becomes `scatter.js`, handling every chart on the page and the shared highlight.

**Not in this release:** share pack items for the new charts, and charts on Fantasy, Kickers and Defenses.

**Decisions (all made):**
1. **Quarterbacks:** DECIDED 2026-11-19: EPA per dropback against CPOE (Gene: "EPA vs CPOE").
2. **Dot size:** DECIDED 2026-11-19: sized by volume (targets, touches, attempts) on the four position charts; pass rushers stay one size (Gene: "Size by volume").
3. **Tab order:** DECIDED 2026-11-19: Pass rushers just before Defenses (Gene: "Before Defenses").

**Effort:** a mid-size plugin release with no build change.

**Measure:** visits to each Leaders tab, and the Highlight menu's events by tab.

**Tests:** the harness renders each tab and checks:
- the chart's dot count against its board's pool
- the named players, and no two labels overlapping (box check)
- the shared highlight key
- the Pass rushers tab at `/leaders/rush/`, and its absence from Defenses
- the share pack item's new link


## 81. Auto publish (scoped and mocked 2026-11-19, `mockup-v54/`; all decided; built as 2.38.0)

Gene, looking at Share pack item 6: "can you set a button "auto publish" and anything connected to auto publish does that?" Then: "Add Bluesky, Reddit." Reddit was checked and left out: its Responsible Builder Policy now needs Reddit's own approval before any API use, keeps developer access to moderation work, and Reddit is reported to be closing its public API this month. Gene: "Instagram, Bluesky."

**What it does:**

1. **One button on each Share pack item:** **Auto publish**, under the row of places to post, with a line saying where it will post ("Posts it to Instagram and Bluesky now."). Reddit, X and Facebook can't post by themselves, so their buttons stay as they are.
2. **It asks first.** Pressing it opens a short ask in place ("Post “Pass rushers” to Instagram and Bluesky now?" · **Post it now** · Cancel). Nothing posts without the second press.
3. **Bluesky** gets the pack's Bluesky text (`DBD_Pack::social()['bsky']`, already under 300) with the link made clickable, and the item's card as the link preview (title, the item's title as the description, the card image). Through the AT Protocol: `com.atproto.server.createSession` with the handle and the app password, `com.atproto.repo.uploadBlob` for the card (PNG, under Bluesky's 1 MB; over it, the preview goes without the image), then `com.atproto.repo.createRecord` (`app.bsky.feed.post`: text, a link facet with UTF-8 byte offsets, `langs` en, an `app.bsky.embed.external` embed). The reply's `at://` uri becomes the View link (`bsky.app/profile/{handle}/post/{rkey}`). Bluesky posts during the press.
4. **Instagram** gets the item's square and its caption (`ig_caption( $it, true )`) as a single post, through §76's publish flow (container, `media_publish`, status checks, retries every 10 minutes, 7 tries). It's queued to start right away, since a post can take minutes, and the item's line says "posting…" until it's done.
5. **Nothing posts twice.** Each network keeps a record per item (Instagram's `dbd_ig_job_{season}-w{N}-{item}`, a new `dbd_bsky_job_{season}-w{N}-{item}` for Bluesky). A network that already has the item is left out of the button, and the line says so with its View link. With both done, the button reads **Published** and can't be pressed.
6. **The item's line shows how each went:** "Instagram: posted Thursday, Nov 19, 4:12 PM. View" / "Bluesky: posted … View", or "Instagram didn’t post: … ", and the button, still there for that network, tries it again. An Instagram day booked for later reads "booked for Wednesday, …, 9:00 AM. Auto publish posts it now instead."
7. **Settings, a new Bluesky posting section** under Instagram posting: the account (the Bluesky handle already in Your accounts) and an **App password** field. It's checked with `createSession` when saved, kept in a non-autoloaded option, never shown again, with a Disconnect box. Then **Auto publish → Posts to: ☑ Instagram ☑ Bluesky**, to leave one out. A network that isn't connected is left out by itself, and the button hides when none are.
8. **Who can press it:** admins (`manage_options`), with a nonce, through `admin-post.php`.

**Gene, once (about 2 minutes):** in Bluesky, Settings → Privacy and security → App passwords → Add, name it "Down by Down", copy it, paste it into the plugin and save. Deleting it there cuts the plugin off.

**Decisions (Gene, 2026-11-19):**
1. **"Post now, drop the day."** An item whose Instagram day is still to come (items 1–5 post on their own Wednesday to Sunday under §76) posts to Instagram when Auto publish is pressed, and its booked day is dropped: the press writes that day's job record (`dbd_ig_job_{season}-w{N}-{item}`), so the scheduled run finds it posted and skips it. The status line's "Next" moves on to the following day's item.

2. **"Yes, each row."** Keys to the game gets an Auto publish on each team's row (one per side of each game, about 30 in a full week). Bluesky gets that side's Bluesky text with its card as the preview; Instagram gets that side's square (`ig-week-N-keys-{game}-{team}`) and its caption as a single post. Their records use the side's key (`dbd_ig_job_{season}-w{N}-keys-{game}-{team}`, `dbd_bsky_job_…` the same), so §76's slot parser learns that form; keys still never post on a schedule. The row's buttons are the small keys size, and its status sits under the row.

**Tests:** the harness fakes the Bluesky API (session, blob, record): the text and its link facet's byte offsets (with the curly quotes and the minus sign the texts use), the external embed, the View link from the `at://` uri, a bad app password keeps nothing, an oversized card posts without the image, a second press doesn't post again. On the Instagram side: a new item key (`rush`) parses, the single post goes through the fake API, and an item already posted is left out. The admin harness looks for the button, the ask, the per-network lines, the Published state and the new settings fields, and a keys side's button, its key parsing and its single post.


## 82. Bluesky on Instagram's schedule (scoped and mocked 2026-11-20, `mockup-v55/`; all decided; built as 2.39.0, PR #150, live 2026-11-20)

Gene, after testing §81's Auto publish on Bluesky: "will bluesky get the same auto-schedule that instagram gets now?" It didn't: in 2.38.0 Bluesky posts only on a press. Then: "Scope it."

**What it does:**

1. **Each finished week, Bluesky gets Instagram's days:** Tuesday (see Decision 1), then one item a day, Wednesday to Sunday, in pack order: the biggest swing, the usage riser, best and worst offense, the target-share mover, week leaders. A week missing an item skips that day. Pass rushers and keys stay on the button only, as on Instagram.
2. **A daily post is exactly what Auto publish sends** (§81): the item's Bluesky text, the link shown short and clickable, the card as the link preview. Same record per item (`dbd_bsky_job_{season}-w{N}-{item}`), so **nothing posts twice either way**: an item already sent with Auto publish is skipped on its day ("already sent with Auto publish"), and once its day has posted, its button reads Published for Bluesky.
3. **Booking, retries and cutoffs copy Instagram's (§76):** a sync that brings in a finished week books Bluesky's posts once (`dbd_bsky_send` events, `add_option` so two syncs can't both book). A post more than a day past its slot is skipped, not sent late. A failure retries every 10 minutes, 7 tries; after the last, an email note to the test address and **Try again** on the tab. A post Bluesky took but didn't confirm is found by its record key, never posted again (§81's TID rule).
4. **On the Share pack tab:** the status line at the top gains Bluesky ("Bluesky: posted the usage riser Thursday, Nov 19, 9:00 AM. Next: best and worst offense, Friday, …"), and the settings box's Bluesky posting section gets an on/off ("Post on Tuesday, then one item a day Wednesday to Sunday, 9:00 AM Eastern"; on by default once connected) and a **This week** list like Instagram's. Unticked, Bluesky posts only when Auto publish is pressed.
5. **The weekly switch doesn't touch Auto publish:** the button keeps posting to Bluesky whenever it's connected and ticked under Auto publish → Posts to.

**Decisions (Gene, 2026-11-20):**
1. **"A thread."** Tuesday's post is a thread: a first post naming the week ("Week 10 in five charts, one in each reply below. Every chart and the numbers behind it:" and the week page's link, short and clickable), then each of the week's items with a square as a reply under it, in pack order, with its own Bluesky text and its card as the link preview. Each reply sets `reply.root` and `reply.parent` (the first post, then the reply before it, so they read in order). The thread is one record (`dbd_bsky_job_{season}-w{N}-carousel`) that keeps each part's record key and address as it goes, so a retry carries on from the last part that went out instead of starting over or posting a part twice. The thread's View link is the first post. The thread's replies don't count as an item's own post, so each item still gets its day.

2. **"9:00 AM, same."** Bluesky posts at 9:00 AM Eastern alongside Instagram, on the same days, so both status lines and This week lists name the same times. No separate time setting.

**Tests:** the harness books a week's Bluesky posts once at the right days, skips one past its cutoff, skips an item already sent with Auto publish, posts a daily item through the fake Bluesky (the same record as Auto publish), retries and fails with the note, Try again, the status line, the switch off (nothing books, the button still posts), and the Tuesday post as decided.

## 83. X on the same schedule (scoped and mocked 2026-11-20, `mockup-v56/`; all decided; built as 2.40.0, PR #151, live and connected 2026-11-20)

Gene, after 2.39.0 went live: "is there no way to make twitter/x work the same way?" Then: "Scope it."

**Why it's possible now:** since February 2026 X's API is pay-per-use, with no monthly fee and no free tier for new developers. You buy credits in X's Developer Console and each post takes a little from them. Third-party guides put a post at about $0.015, or about $0.20 when it carries a link. X's own price page should be checked at setup. The credits are prepaid, so the balance is the spending cap: when it runs out, posts fail with X's error and Try again, and nothing is charged beyond it.

**What it does:**

1. **X joins Instagram's and Bluesky's days:** Tuesday (see Decision 2), then one item a day, Wednesday to Sunday, 9:00 AM Eastern, in pack order. Pass rushers and keys stay on the button only.
2. **X joins Auto publish** (§81): the button posts to X too when it's connected and ticked under Posts to. The ask names the three as "Instagram, Bluesky and X" (with three, the list gets a comma instead of two "and"s).
3. **The post** is the item's X text from the pack (the same one the Post on X button fills in, 280 at most with the link counted as 23), per Decision 1.
4. **Each item posts once:** a record per item (`dbd_x_job_{season}-w{N}-{item}`), shared by the day and the button, as for Bluesky. X picks a post's ID itself, so a lost reply can't be looked up by a key chosen beforehand. Instead, a retry first reads the account's last few posts (a few reads, a fraction of a cent) and, if one has the same text, takes it as sent. X also refuses an exact repeat of a recent post, a second guard.
5. **Booking, the one-day cutoff, retries (every 10 minutes, 7 tries), the email note and Try again** work as Instagram's and Bluesky's (§76, §82); `dbd_x_send` events.
6. **The connection:** X's user-context keys for @dxd_NFLfootball (OAuth 1.0a): API key and secret, access token and secret, made once in the Developer Console with Read and Write permission and pasted into a new **X posting** section of the Share pack settings. They're checked when saved (who am I?) and never shown again. They don't expire; Gene can revoke them in the console. Gene pastes them himself.
7. **On the Share pack tab:** an X status line under Bluesky's, the X posting section's switch ("Post on Tuesday, then one item a day Wednesday to Sunday, 9:00 AM Eastern"; on by default once connected), an **X this week** list, and a count of this month's posts with what they cost at X's price ("This month: 14 posts, about $2.80"), so the credit balance in X's console holds no surprises.

**About the cost:** with links, a week is about 11 posts (Tuesday's 6, then 5 days), about $2.20, and Week 11 to Week 18 about $18. Each keys side pressed with Auto publish adds a post.

**Decisions (Gene, 2026-11-20):**
1. **"Text and link."** Each post is the item's X text with its link; X builds the card preview from the page's own tags (`twitter:card` summary_large_image, the `?share=` card), as when the link is pasted by hand. No image upload. About $0.20 a post.

2. **"A thread."** Tuesday on X is a thread like Bluesky's (§82): a first post naming the week ("Week 10 in five charts, one in each reply below. Every chart and the numbers behind it:" and the week page's link), then each item with a square as a reply under it in pack order (`reply.in_reply_to_tweet_id` = the post before), each its X text and link. One record (`dbd_x_job_{season}-w{N}-carousel`) keeps the items chosen on the first try and each part's post ID as it goes, so a retry carries on from the last part that went out. The View link is the first post. The replies don't count as the items' own posts. About 6 posts, $1.20 a week. *Built note:* each reply starts with its number ("1/5 …", fitted to 280 the pack's way), because X refuses a post whose text repeats a recent one, and Wednesday's daily post of the same item would otherwise read as a repeat of Tuesday's reply.

**Tests:** the harness, with a fake X: the OAuth 1.0a signature against X's published example, booking once on the right days, skipping one past its cutoff and one already sent with Auto publish, a daily post and Tuesday as decided, a lost reply found among the last posts and not posted again, X's duplicate refusal, retries to the note and Try again, the switch off, the month's count, and the Auto publish button posting to all three.

## 84. Threads on the same schedule (scoped and mocked 2026-11-20, `mockup-v57/`; all decided; built as 2.41.0 and 2.41.1, with the Post on Threads button in 2.42.0, live and connected 2026-11-20)

Gene, after X went live: "great, how about threads?" Then: "Scope it."

**What Meta's docs say** (read 2026-11-20, developers.facebook.com/documentation/threads):
- **Cost:** none is listed.
- **Posting, two steps like Instagram's:** `POST /{user-id}/threads` (`media_type=TEXT`, `text`, `link_attachment`), then `POST /{user-id}/threads_publish` with the container. Text runs to 500 characters, with 5 links at most.
- **Replies:** `reply_to_id` (needs `threads_manage_replies`). Replying to a reply is implied but not spelled out.
- **Limits:** 250 posts and 1,000 replies a day.
- **Tokens:** they last 60 days and renew (`refresh_access_token`, once a token is a day old).
- **Without app review:** an app can post only for its **Threads testers**. The account accepts the invite under Threads → Settings → Account → Website permissions.
- **No "Generate token" button:** unlike Instagram's, the first token comes from Threads' own sign-in screen (`threads.com/oauth/authorize`).

**What it does:**

1. **Threads joins the others' days:** Tuesday (see Decision 2), then one item a day, Wednesday to Sunday, 9:00 AM Eastern. Pass rushers and keys stay on the button only. **Threads joins Auto publish** too ("Instagram, Bluesky, X and Threads").
2. **The post:** the item's long takeaway (the Reddit title, no cutting needed at 500 characters), with the item's link as the preview card (`link_attachment`, the `?share=` card) rather than a link in the text. A tap on the card opens the page.
3. **Each item posts once:** a record per item (`dbd_th_job_{season}-w{N}-{item}`), shared by its day and the button. The container is kept on the record, as Instagram's is. A retry first asks whether that container was already published; if so, it finds the post among the account's latest posts or replies (by its text) instead of posting again.
4. **Booking, the cutoff, retries, the note and Try again** work as the other networks', locked from the record's first read to its last write; `dbd_th_send` events.
5. **The token is renewed every week,** like Instagram's. A failed renewal shows on the tab and the Overview, a week before it runs out.
6. **Your accounts** gains **Threads** (default `down_by_down`, the Instagram name, since a Threads profile comes from the Instagram account). The connection checks that the token is for that account.
7. **On the Share pack tab:** a Threads status line, a **Threads posting** section with the switch (on by default once connected) and the connection, and a **Threads this week** list.

**Setup Gene does once:** the Threads profile for @down_by_down if it isn't made yet. In the Meta app, the "Access the Threads API" use case with `threads_basic`, `threads_content_publish` and `threads_manage_replies`, and @down_by_down added as a Threads Tester, its invite accepted in Threads. Then the connection, per Decision 1.

**Decisions (Gene, 2026-11-20):** "This and any social media we add, if possible, gets treated just like all the others, it's safe for you to assume that." So:
1. **Connecting: a pasted token,** the way every other network connects (Instagram's token, Bluesky's app password, X's keys). Gene makes a Threads token in Meta's Graph API Explorer (the app, threads.net, `threads_basic`, `threads_content_publish`, `threads_manage_replies`, Generate as @down_by_down) and pastes it with the app's Threads App secret. The plugin checks it (`/me?fields=id,username` against Your accounts), turns an hour-long token into a 60-day one (`access_token`, `grant_type=th_exchange_token`), and renews it every week (`refresh_access_token`, `th_refresh_token`).
2. **Tuesday: a thread,** like Bluesky's and X's. The first post names the week with the week page as its card, then each item with a square replies in pack order, each reply to the one before (`reply_to_id`). If Threads refuses a reply to a reply, the replies go under the first post instead. One record keeps the items chosen on the first try and each part's container and post ID, so a retry carries on from the last part that went out. The View link is the first post; the replies don't count as the items' own posts.

**Tests:** the harness, with a fake Threads: connecting as decided (the wrong account refused), booking once on the right days, skipping one past its cutoff and one already sent with Auto publish, a daily post (the long takeaway, the card as `link_attachment`, no link in the text), Tuesday as decided, a published container whose reply was lost found and not posted again, retries to the note and Try again, the weekly renewal and its warning, the switch off, and Auto publish posting to all four.

## 85. Cleaner social graphics (built as 2.43.0, 2026-11-21; mock `mockup-v58/`)

Gene, showing the NFL's "League Leaders: Rushing TDs" post: "let's spec/mock some cleaner looking social media posts like this?" The idea taken from it is the layout (one tall graphic, one idea, a ranked board, big numbers, team colors). Nothing of the NFL's own branding or photography is copied.

**What's wrong today:** each square is a 1200×630 website card shrunk under a long headline, so a stat line lands around 12px on a phone and the same sentence appears in the graphic and the caption.

**What it does:**

1. **A new tall graphic for each post,** 1080×1350 (4:5, the tallest feed size Instagram, Threads, X and Bluesky all show whole), drawn from the same pack data by `DBD_Card` with the plugin's fonts (Barlow Condensed, IBM Plex). Key content stays inside the middle 1012px, so Instagram's 3:4 profile grid doesn't cut it.
2. **Three layouts cover everything:**
   - **Ranked board:** league leaders, week leaders, best and worst offense, pass rushers.
   - **Player spotlight:** the usage riser, the target-share mover (team-color block, the big number, the game-by-game bars).
   - **Game:** the biggest swing, a keys side (the score or matchup, the big number, the chart).
3. **The words stay the pack's.** Headings, the "say" lines and the numbers are what the pack already has; the long sentence moves to the caption where it belongs.
4. **The website cards don't change.** The 1200×630 cards stay as the link previews and page images.
5. **Week 10's data was checked against the NFL's graphic:** our rushing TD board matches its 11 players and counts exactly.

**Two additions the mock turned up:**
- **Defender photos.** The player files carry photos for offense only, so pass rushers and the sacks board would have none. `tools/build_data.py` already reads the nflverse roster that has them (952 of 955 rostered defenders, all 12 of the top pass rushers), so it adds `photo` to each defender.
- **No keys post for a game that's started.** Keys stay in the pack after kickoff: on 2026-11-21, Thursday's Colts at Texans is final and its two keys rows still offer Auto publish. A keys side whose game has kicked off loses its Auto publish button and draws no graphic.

**Decisions (Gene, 2026-11-21):**
1. **"I like both, can you make it so I can choose week to week?"** Both looks get built, Black and Paper, with a **Look this week** switch at the top of each week's Share pack:
   - The tab's graphics and download buttons show the week's look, so the switch is also the preview.
   - Every post for that week uses it, on the schedule and on Auto publish. Posts already out stay as they went out; the ones still to come use the new pick.
   - A new week starts with the look you picked last (Black the first time), so you only touch it when you want a change.
   - The pick is kept per week (`dbd_pack_look`: week => `black` or `paper`), and the look is part of each graphic's address and cache name, so a change can't serve the old image.

2. **"Use headshots."** The spotlight and board posts use the player's headshot on a team-color block, fetched and cached like the logos. They follow the site's `dbd_headshots` switch: turned off, or for a player with no photo, the post falls back to the team logo and the number (the layout in the mock), so a post never goes out with a gap.

3. **On all four networks,** by Gene's standing rule that every network is treated like the others (§84). The tall graphic is the post's image on Instagram, X, Bluesky and Threads, with the item's text and its link in the text. Each network's way:
   - **Instagram:** as now (the image and caption), with the graphic in place of the square. The Tuesday carousel uses the same graphics.
   - **Bluesky:** `app.bsky.embed.images` with `aspectRatio` 4:5 and alt text, replacing the link-card embed. The link stays clickable through its facet. JPEG, kept under 1 MB.
   - **X:** uploaded through `/2/media/upload`, attached with `media.media_ids`, the link in the text. X's rate card (read 2026-11-21) lists Post: Create with URL at $0.20, so a post costs what it does now. **It lists no price for the upload**, so the first live post is checked against the usage page in the console before the schedule uses it.
   - **Threads:** `media_type=IMAGE` with `image_url`, the link in the text. **Meta's docs don't say whether a link in an image post's text is clickable,** so the first live post checks it. If it isn't, the link goes in a reply under the post.
   - The 1200×630 cards stay as each page's own preview for anyone sharing a link by hand.

4. **"Add it."** **League Leaders** is a new weekly post, **Monday at 9:00 AM Eastern**, the one day the schedule leaves free. A season board through the newest finished week, rotating one stat a week: passing yards, passing TDs, rushing yards, rushing TDs, receiving yards, receiving TDs, receptions, sacks. The top 11, ties in last-name order, the leader in the headshot panel. It's a post of its own (slot `board`), not part of Tuesday's thread, follows the week's look, goes to all four networks and joins Auto publish. About $0.20 a week on X.

**As built:** X's graphic sits behind an "Attach the graphic to each X post" switch, off by default, because the first upload's charge has to be read off the usage page before the schedule uses it. Until then X keeps posting text and link. Defender photos and sacks by week arrive with the next data build.

**Tests:** each graphic renders at 1080×1350 in both looks for every pack item and keys side, the weekly pick carries forward and doesn't change a post already out, long names and big numbers fit, a missing photo or logo falls back, a week missing an item draws nothing, and the JPEG stays under Bluesky's 1 MB if it's used there.


## 86. Three more league boards (scoped and mocked 2026-11-21, `mockup-v59/`; all decided; built as 2.44.0)

Gene: "let's make a few more like the 'league leaders' one, leading rushing TD's, Leading Receptions, and Most Sacks by a defense".

**What it adds:** three season boards in the League Leaders layout, in the week's Black or Paper look, on all four networks and Auto publish:

1. **Rushing TDs:** the top players, the leader's headshot in the panel.
2. **Receptions:** the same.
3. **Most Sacks by a Defense (new):** teams instead of players, the leading team's logo, number and name in the panel. A team's count is the sacks its opponents' quarterbacks took, because five teams have a sack no individual was credited with (Week 10: CAR, JAX, ARI, LV, KC). Summing players would undercount them by one. Checked against the play-by-play through Week 10: all 32 teams match.

**Ties at the cut:** a board shows 11 rows, but a tie across the 11th spot keeps everyone tied, up to 13 rows. Past 13, the board stops above the tie, unless that would leave fewer than 5 rows (early in a season), when it shows the plain top 11. Week 10's sacks board needs this: four teams are tied at 26 for 9th through 12th.

**Already in the rotation:** Monday's League Leaders rotates eight stats. Rushing TDs is Week 10 (this Monday), receptions Week 13, individual sacks Week 14.

**Decision (Gene, 2026-11-22): "Every week."**
- **Schedule:** each board is its own weekly post at 5:00 PM Eastern, Rushing TDs on Wednesday, Receptions on Thursday, Most Sacks on Friday, so the numbers include the week that just finished. About $0.60 more a week on X.
- **First round:** Week 11's boards, on November 25, 26 and 27.
- **Monday's rotation:** Rushing TDs and receptions leave it so nothing repeats, which leaves six stats. Week 10's Rushing TDs post on November 23 goes out as planned. After that: Week 11 receiving yards, 12 receiving TDs, 13 individual sacks, 14 passing yards, 15 passing TDs, 16 rushing yards, 17 receiving yards, 18 receiving TDs.

## 87. A clearer Share pack page (scoped and mocked 2026-11-22, `mockup-v60/`; Gene: "build the ux updates"; built as 2.45.0)

Gene: "we need to clean up the UX of this Share Pack page, it's too condensed and stacked on top of each other and the publishing calendar is hard to get a mental model of".

**What's wrong today:** the schedule exists only as sentences in Settings, each network keeps its own "this week" list at the bottom, the graphics run in one long stack, the new boards land after Keys to the game instead of in time order, and thirteen Keys games and every setting share the same scroll.

**What it changes (the page only; no change to what posts, when, or where):**

1. **Three views under Share pack:** Schedule, Keys to the game, Accounts and email. The address remembers the view, so a save or a post returns to it.
2. **A week calendar:** Tuesday through Monday across, 9:00 AM and 5:00 PM down, today marked. The 5:00 PM row shows only for weeks that have evening posts. Each post is one card: its graphic, its name, and four marks (IG, BS, X, TH) showing posted, scheduled, skipped or failed.
3. **One post at a time:** clicking a card opens it below the calendar with each network's status and link, Auto publish, the by-hand buttons, downloads and the texts to copy. Nothing that's on the page today goes away.
4. **A plain line at the top:** what posts next, when, and where. Anything that failed appears there with Try again.
5. **Next week shows early:** the coming week's calendar is visible before its games finish, with the posts named and their graphics filled in once the data is complete.
6. **Keys to the game gets its own view:** one row per game, opened when needed. These aren't on the schedule, so they stay separate from the calendar.
7. **Accounts and email becomes a table:** one row per network with its account, connection, weekly switch and Auto publish switch. Credentials open only when changing them. The Tuesday email and the by-hand accounts sit below it.
8. **Phones:** the calendar becomes a day-by-day list.

## 88. Playoffs and the Super Bowl (built as 2.46.0, 2026-11-23, mocks `mockup-v61/` and `mockup-v62/`)

Gene: "I would be cool to have a bracket page or some, replacement section, I could put on the home page".

**What's already there:** playoff games have game pages and round-by-round week in review, and a finished season gets a bracket on its season page. There's no live bracket, no playoff landing page, no previews and no postseason leaders.

**What it adds:**

1. **The bracket, drawn on the field.** AFC from the left end zone, NFC from the right, the Super Bowl at midfield. Each winner's route is chalked to its next game, and hovering a team follows its whole run. On a narrow screen it becomes a round-by-round list.
2. **A home page section.** A new `[dbd_block type="playoffs"]` holds the bracket, what's next and a link to the full page. It shows only in playoff season, so it can stay on the Divi page and needs no seasonal editing.
3. **A `/playoffs/` page.** The bracket, this round's games with each one's biggest edge, and playoff leaders in passing, rushing and receiving yards, touchdowns and sacks.
4. **A preview for every game.** Date, place and line, where each team can win it, offense against defense, each team's road, and the series before the game. After the final it adds the biggest plays and who led each team.
5. **A Super Bowl page.** The same page at full size, from the moment both teams are set through the final.
6. **The bracket's five stages.** If the season ended today, then each round as it's set, then the champion. Winners move on after each data update.

**The data:**

- **Seeds** come from nflverse's `standings.csv`, which applies the NFL's tiebreakers. It matches all 14 real 2025 seeds, the Wild Card pairings and the Divisional reseeding. The current site picture stays record-then-point-differential until this replaces it.
- **Reseeding:** the top seed left plays the lowest seed left, so Divisional and Conference games appear from the real schedule rather than fixed bracket lines.
- **Super Bowl LXI** is February 14, 2027 at SoFi Stadium. Once the schedule carries the game, its row is the source.

**Fixes this needs before the playoffs:**

- League Leaders and the three weekly boards count every week up to `$n`, so a playoff week would add postseason stats to season totals and read "Through Week 19." They stop at Week 18, and playoff boards use their own totals.
- The weekly social calendar assumes Weeks 1 to 18. It gets round-based posts: a preview of each round, then a results post, with Super Bowl posts through the two-week gap.

**Not in this release:** win-probability charts for playoff games, because the data build leaves them out today, and clinching and elimination marks.

**Decided:** the home page gets a playoff hero (`mockup-v62/`) in place of the normal hero. Gene: "make something splashy that replaces the hero". Gene then replaced the date rule with a control: "give me a control in the backend to turn it on and off when i want to". So there are no automatic dates. Down by Down › Playoffs has one On/Off switch, off by default, covering the hero, `/playoffs/` and every game preview. While it's off, a logged-in admin can preview all of it.

**The playoff hero.** A floodlit field with the conference end zones. All 14 teams start at their end zone and march toward midfield round by round, with chalk routes behind the winners and eliminated teams left grey where they lost. The number painted on the 50 counts who's left: 14, 8, 4, 2. For Super Bowl week the end zones and field take the two teams' colors. When it ends, the field takes the champion's colors, confetti falls and the champion's logo lands on the 50. The strip under the field keeps this week's games until Week 18, then shows the current round, the conference championships, and finally the champion's road. On phones the field turns vertical, AFC at the top and NFC at the bottom. The plugin draws it where the normal hero (`.dxd-hero`) starts and hides that one, so the Divi page needs no edit. This replaces the separate home section in item 2.

**In 2.46.0 for social:** the weekly pack, its boards and its schedule stop at Week 18, so nothing playoff-related posts by itself and no playoff stat reaches a season board.

**Round-based social posts and a bracket graphic** were scoped next, before Wild Card weekend (January 16 to 18, 2027): see §89.


## 89. Playoff posts (scoped and mocked 2026-11-24, `mockup-v63/`; Gene: "Yes, build it, but put them in their own closed/folded section so they're not in the way during the regular season."; built as 2.47.0)

Gene: "Yes, scope them" (round-by-round playoff posts, and whether the bracket becomes a graphic). Wild Card weekend is January 16 to 18, 2027 (Week 18 ends January 10), and Super Bowl LXI is February 14.

**Eleven posts, all at 12:00 PM Eastern,** so they never land on a weekly post (9:00 AM and 5:00 PM). Week 18's own posts still run through Monday, January 18.

| Day (2026 season) | Post | Graphic | Links to |
|---|---|---|---|
| Mon, Jan 11 | The field is set | Bracket | /playoffs/ |
| Thu, Jan 14 | Wild Card preview (6 games) | Preview | /playoffs/ |
| Tue, Jan 19 | Wild Card results | Bracket | /playoffs/ |
| Thu, Jan 21 | Divisional preview (4 games) | Preview | /playoffs/ |
| Mon, Jan 25 | Divisional results | Bracket | /playoffs/ |
| Thu, Jan 28 | Conference Championship preview (2 games) | Preview | /playoffs/ |
| Mon, Feb 1 | Super Bowl LXI is set | Bracket | /playoffs/super-bowl/ |
| Wed, Feb 3 | The road to the Super Bowl | Road | /playoffs/super-bowl/ |
| Wed, Feb 10 | Playoff leaders | Board | /playoffs/ |
| Fri, Feb 12 | Super Bowl preview | Preview | /playoffs/super-bowl/ |
| Mon, Feb 15 | Champions | Bracket | /playoffs/ |

**The rules:**
- A preview goes the Thursday before its round (the Super Bowl's, the Friday before), once all the round's games are on the schedule and none has kicked off. A results post goes the day after the round's last game, once they're all final. The road goes the Wednesday after the conference games; playoff leaders the Wednesday before the Super Bowl. Until the schedule has a round, its days are counted from Week 18's last game.
- Posts book only while the Playoffs switch is on (§88), because every post links to the playoff pages.
- Each bracket graphic draws its own stage (the field, after each round, the champion), so a later redraw never shows later rounds. The Wild Card games come from the seeds; the schedule adds the scores.
- Everything else is the weekly posts' (§84's parity rule): all four networks, the tall 1080 × 1350 graphics in Black or Paper, Auto publish, the records, retries and Try again. About $2.20 on X for all eleven.
- Not included: a post for each game (each has its own preview page to share by hand), and a Tuesday thread or email for the playoff rounds.

**Decision (Gene, 2026-11-24):** "put them in their own closed/folded section so they're not in the way during the regular season." On the Share pack's Schedule view, under the week's calendar, one **Playoff posts** section folds them away: closed until every Week 18 game is final (or a playoff post's button brings you back), with one line saying the switch is off, or what's next. Inside: its own Black or Paper pick for the playoff graphics (the weekly default stays as it was), a card per post with its date, and each post's panel.

**As built:** posts are pack-style items on Weeks 19 to 22 (`DBD_PoPosts`), so each network's existing booking runs over the newest pack week and then any playoff week with posts.


## 90. Every throw, one game at a time (scoped and mocked 2026-11-24, `mockup-v64/`; Gene: "Build it"; built as 2.48.0)

Gene, sharing a "Pass Splash" screenshot of Kirk Cousins' Week 11 throws: "scope and mock. let's look at putting it on the game and qb player page. Do you have depth of passes though? Make the field as wide as the page section not tall like this graphic." Then: "This is only for the QB for that one game. No the season. So if it's on a QB's page, we'd need to put a selector for the individual game. Also turn the field vertical and make it wide, not sideways. Put a line between the QB icon and the receiver when I mouse over the individual dot."

**The data:** every pass in the play files has its air yards (how far past the line of scrimmage it was thrown) and its third of the field. 10,693 of this season's 10,752 attempts have both; the rest are two-point tries. Cousins' Week 11 game has 38 attempts, the screenshot's count.

**What it shows:**
- One game at a time. The field stands upright and fills the panel's width: the line of scrimmage near the bottom, the quarterback behind it in his team's color with his number, depth up the field, his left on the left.
- Each throw is a dot by air yards and third of the field: complete, incomplete, intercepted, touchdown. Within a third, a dot's place across it is spread out (the data has no exact spot), and the panel says so.
- Hover, focus or tap a throw: a line arcs from the quarterback to it (dashed for a miss, red for an interception, green for a touchdown), the receiver is named with his number, and the play is written below: quarter, clock, down and distance, passer, receiver, yards, EPA.
- The depth split (behind the line, 0 to 9, 10 to 19, 20+, each with completions, attempts and yards) runs down the left side, lined up with the field; on a narrow panel it moves under the field. Each third shows its completions and attempts across the top.
- Picking a receiver lights up his targets.

**Where:**
- **A finished game's page:** a new "Every throw" panel after the box score, one team at a time. A team that used more than one passer gets a pick for each, and the quarterback's marker shows whoever threw the one you're on.
- **A quarterback's page:** the How he's used panel's On the field tab, in place of the tall half-width chart, with a game picker, newest first. Receivers' and backs' pages keep their charts.

**Fixed along the way:** the old chart read only the player's current team's play file, so Cousins' page had 69 of his 381 throws (his Vikings games). The new chart reads every team he threw for this season.

**As built:** `DBD_Throws` gathers the throws and embeds them in the panel; `assets/passchart.js` draws it. No change to the data build.

**Not included:** a season view of every throw at once, an animated replay, a field-use grade.


## 91. Every throw: a season view, a replay, and field use (scoped and mocked 2026-11-24, `mockup-v65/`; Gene: "Percentile line", then "Build it"; built as 2.49.0)

Gene, from §90's "Not included": "then let's scope: A season view of every throw at once. An animated replay, throw by throw. A grade for how much of the field he used."

1. **A season view.** Whole season sits at the top of the QB page's game picker; his newest game stays the default. Every throw from every team he played for (381 for Cousins), the dots smaller and see-through so clusters show; hover names the game. The depth split, the thirds and the receiver picks count the season. The game page doesn't change.
2. **A replay.** Replay clears the field and sends the game's throws out in the order they happened, one a second: the arc draws from the quarterback to the ball, the dot stays, and the line below gives the quarter, clock, score margin ("down 7", from the play file's margin for the offense) and down. Pause and Play, back and forward, 1× or 2×, Show all; a counter reads "4 of 38". Both pages, one game at a time; the season view says replay works one game at a time. With reduced motion, the arcs appear without drawing.
3. **Field use.** 12 zones: left, middle and right, by behind the line, 0 to 9, 10 to 19 and 20+. Zones touched alone says little (this season's middle game reaches 10 of 12; nearly all reach 9 to 11), so the line also says how evenly he spread the ball (normalized entropy across the zones) against every QB game this season with 20+ throws, or QB season with 150+ for the season view. Under the minimum: too few throws to compare. Show zones draws the 12 zones with each one's throws.

**Decision (Gene, 2026-11-24): "Percentile line."** No letter grade: "Field use: 11 of 12 zones, spread more evenly than 53% of quarterback games this season (20+ throws)."

**As built:** each throw carries the offense's score margin; the panel carries the league's spreads, worked out once per data update (a transient keyed on the data build) by reading the play files one at a time.

**2.49.1 (2026-11-24):** Gene couldn't find the chart on a quarterback's page; it was in the How he's used panel's fourth tab, On the field, and the panel opens on Playstyle. Gene: "On the player's page, put it under the Playstyle info and don't hide it." A quarterback's chart now sits under that panel, always showing, and his On the field tab is gone. Receivers and running backs keep theirs.


## 92. The bracket on the home page (scoped and mocked 2026-11-24, `mockup-v66/`; Gene: "Build it"; built as 2.50.0)

Gene: "On the home page for the playoff, show the bracket, but make it look cool". The playoff hero (§88's teams marching to midfield) becomes the bracket, drawn on the same floodlit field, behind the same Playoffs switch.

- **The field:** AFC from the left end zone, NFC from the right, the Super Bowl below midfield. Each game is a dark glass card on the turf: seed, logo, team, and the score once final (the record before). A loser dims and is struck through. Cards still to be set are dashed outlines reading "To be set."
- **The chalk:** lines carry each winner to its next card; dashed lines show where winners will go. The two conference champions' lines run down into the Super Bowl. On load the cards rise round by round and the chalk draws itself in; with reduced motion it all just appears.
- **Following a team:** hover or tap a team to light its whole run and dim the rest. Each row links to that game's preview.
- **The words over midfield:** "The road to Super Bowl LXI" with "If the season ended today…" before the bracket is set; then the round, and the next game; "Super Bowl LXI is set"; "The Seahawks win Super Bowl LX". The buttons: the full bracket, and the round's previews or the Super Bowl.
- **Super Bowl week** colors the end zones with the two teams. **When it ends** the champion's run turns gold, its logo and "champions" sit under the title, the end zones and field take its color, and confetti falls.
- **Narrow screens** (under 1100px): the bracket stands up: AFC (bye, Wild Card, Divisional, Championship), the Super Bowl, then NFC.
- The strip of games under the hero stays. Until the schedule carries the Super Bowl, its card reads Feb 14 · SoFi Stadium (`SB_SITE`).

**2.50.1 (2026-11-24):** Gene: "can you put the team that is leading with the bye on that part of the bracket on week 1 of the playoff, also make each team link off to their own team pages". Until the Divisional games are on the schedule, each 1 seed sits in its conference's top Divisional card (it hosts the lowest seed left), with solid chalk from its bye; the other row reads "To be set." Every team row now links to the team's page instead of the game's preview.


## 93. Every throw, laid out under the field (scoped and mocked 2026-11-24, `mockup-v67/`; Gene: "This is great, build this."; built as 2.51.0)

Gene, sharing a screenshot of the QB chart: "rework the controls and information surrounding the field, put everything under it and design for better and cleaner ux and understanding of how it work".

- **The field takes the panel's full width.** The depth split no longer runs down its left side; the yard lines (LINE, 10 YDS, 20 YDS…) mark depth. Only the game picker (or the game page's team switch) stays above, in the panel's heading, since it chooses what the field shows.
- **Under the field, in the order it's used:**
  1. **A replay bar**, like a video player: Play or Pause, back and forward a throw, a timeline of the game (Q1 to Q4) with every throw a tick in its result's color (tap one to jump to it), the count ("5 of 38"), and 1× or 2×. "Show all" is gone: the field shows every throw until Play, and pausing or finishing puts them back. The whole-season view says the replay works one game at a time.
  2. **The throw you're on:** what happened and to whom in a sentence, the quarter, clock, score, down and distance and where it went under it, and air yards, yards and EPA on the right. Before you pick one, it says how.
  3. **The game in two lines:** the passing line (with TDs and INTs), and field use with "Show the 12 zones" beside it.
  4. **By depth** as a table (completions, yards, TDs, INTs) beside the key to the dots.
  5. **The picks:** highlight a receiver; on a game page, the passer picks sit with them.


## 94. Follow icons in the footer (scoped and mocked 2026-11-26, `mockup-v68/`; Gene: "Build it"; built as 2.52.0)

Gene: "need to figure out where to put svg icons of all the social networks for down by down on the site at." Placement agreed: "Footer, scope and mock".

- One row of six icons in the Divi footer, above the "Every NFL snap" line: X, Bluesky, Threads, Instagram, the Facebook group, r/downbydown. Each opens the account in a new tab.
- Accounts come from the Share pack settings (`DBD_Pack::our_x/our_bsky/our_th/our_ig/our_fb/our_sub`), the same ones auto-posting uses; a cleared account drops its icon.
- White at 70% on the black footer; full white plus a faint round backing on hover and keyboard focus. 40×40 tap targets, 20px glyphs; fits one line at 375 wide. Takes the surrounding text color (`currentColor`).
- Built as a new live-block type, `[dbd_block type="follow"]`, pasted into the Theme Builder footer by Gene. Unlike the other blocks it doesn't need data, so it renders before the first build. SVGs inline in the plugin (Simple Icons shapes, CC0); no files or icon fonts. Screen-reader label per link ("Down x Down on Bluesky").
- Not included: header or newsletter placement, follower counts, brand colors on hover.
- Build notes: the icons' CSS rides inline with the first row on a page (`nav.hb-follow.hb-follow`, doubled to hold against Divi's link rules), so `follow` skips `enqueue()`; `render()` returns it before the data check and the cache. Divi's footer section text is grey (#666) and only the text module is white, so the shortcode Gene pastes is `[dbd_block type="follow" color="#fff"]`. Hover backing is a neutral `rgba(128,128,128,.2)` so it reads on light or dark.

## 95. The navigation, regrouped (scoped and mocked 2026-11-26, `mockup-v69/`; Gene: "build it, but we don't need the about page linked up in the header")

Gene: "before we tackle any new pages or additions, we should probably redesign the navigation, it's getting very cluttered and unorganized."

**Today:** the Divi header (`divi/header.html`, one Code module) has ten flat links: Slate, Teams, Players, Matchups, Week in review, Play explorer, Leaders, Draft, My team, News. Below 1180 wide it wraps to two rows. Slate and Teams are spots on /hub/, not pages. Teams and Play explorer both end at choosing a team; Slate and Matchups both show this week's games. Fantasy, Playoffs, Combine, Compare and About aren't in it.

**New:** the same bar and look (near-black, chalk lettering, red first-down line), regrouped:
- Logo · This week ▾ · Teams ▾ · Players ▾ · Fantasy ▾ · Playoffs (red, only while the Playoffs switch is on; moved last at Gene's ask in 2.53.1) · search box. The This week, Players and Fantasy panels end with the site's social icons at their right edge (Gene, 2.53.1; not in Teams). No About link (Gene, 2026-11-26).
- **This week:** The slate (/hub/), Standings (/hub/#dbd-teams), Games by week (/matchups/), Week in review (/week/); Playoffs, News.
- **Teams:** all 32 by division (AFC left, NFC right) with jersey tiles, straight to /team/{abbr}/; Standings and Play explorer at the foot.
- **Players:** All players, Compare players; every Leaders tab (Fantasy, Wide receivers, Tight ends, Backs, Quarterbacks, Kickers, Pass rushers, Defenses); Before the NFL: Draft, Combine.
- **Fantasy:** This week in fantasy (/fantasy/), Fantasy leaders (/leaders/), My team.
- Panels open on click (and on a short hover with a mouse); Escape, outside click or a second click closes. The section you're in keeps the red line (player, compare, leaders, draft, combine → Players; team → Teams; fantasy, My team → Fantasy; hub, matchups, game, week, news → This week).
- Search: players and teams as you type from the synced player list; Enter without a pick goes to /players/?q=. On a phone it's at the top of the open menu.
- One row down to ~760 wide, phone layout below (logo + menu button; search, then the groups as rows that expand one at a time; Teams = 8 division rows of 4 tiles).

**Not included:** the footer, the plugin's breadcrumb/season bar, past seasons (season picker covers them), new pages.

**Built as 2.53.0** (Gene chose a plugin block): `[dbd_block type="nav"]` → `DBD_Nav` (`includes/class-dbd-nav.php`). CSS `assets/nav.css` printed inline once a page (doubled `.dxn.dxn` selectors beat Divi; `:has(.dxn)` rules take Divi's header section/row/module full width and above the page); `assets/nav.js` in the footer; logo `assets/nav-logo.svg`. Links come from `DBD_Router::url()` for this season even on a past season's page. Search players come from `GET dbd/v1/find` (name, team, position, link; transient per players/index.json version; Cache-Control public 1h), fetched on first focus; teams from the Teams panel. Playoffs shows when `DBD_Playoffs::visible()`. Group underline from the route (`DBD_Nav::GROUP`), News page → This week. One row from 960 wide (tighter from 1120), phone menu below. Gene pastes the shortcode into the Theme Builder header's Code module in place of `divi/header.html` (kept for undo).

## 96. A full footer (scoped and mocked 2026-11-27, `mockup-v70/`)

Gene: "next, build out a full footer with all this stuff in it."

**Today:** the Divi footer is a Code module with the follow icons (`[dbd_block type="follow" color="#fff"]`) and a Text module: "Every NFL snap, drawn on the field. Data: nflverse. Not affiliated with the NFL." / "By Period Three".

**Mock:** the header's near-black with the chalk sideline along the top edge.
- Top row: logo · "Every NFL snap, drawn on the field." · the six social icons on the right.
- Link columns: This week (The slate, Standings, Games by week, Week in review, Playoffs while the switch is on, News) · Players (All players, Compare players, Draft, Combine) · Leaders (all 8 tabs) · Fantasy (This week in fantasy, Fantasy leaders, My team) · Down x Down (About).
- Teams: all 32 by division with jersey tiles.
- Bottom line: "Data: nflverse. Not affiliated with the NFL." · "By Period Three".
- Phone: top row stacks, link columns two to a row, Teams as 8 division rows of 4 tiles.

**Built as 2.54.0** (Gene: "Yes, build it", as a plugin block like the header): `[dbd_block type="footer"]` → `DBD_Nav::footer()`, CSS `assets/footer.css` printed inline once with comments stripped (`DBD_Nav::inline_css`, shared with the header). The header and footer read one link set, `DBD_Nav::urls()`, built once a page for this season. Footer logo gets its own clip-path ids. Gene pastes the shortcode into the Theme Builder footer in place of today's follow-icons Code module and Text module (both stay recoverable in Divi's history).

## 97. The playoffs page bracket matches the home page (scoped and mocked 2026-11-27, `mockup-v71/`)

Gene: "let's make the bracket stuff on https://downbydown.com/playoffs/ match up more with the home page one."

**Today:** /playoffs/ draws the older §88 bracket (`DBD_Playoffs::bracket()`: flat field, light cards, red Super Bowl box, column headings; `list_view()` on phones). The home page draws §92's `DBD_Playoffs::hero()` (floodlit field, colored end zones, dark cards with records, chalk from data-ln, 1 seeds pre-placed, champion gold + confetti; stands up AFC / SB / NFC under 1100px).

**Mock (screenshots of the live page with the hero injected in the browser):** /playoffs/ gets the hero's field full width, with the page's h1 "2026 Playoffs" and its lead line on the field in place of the hero title; no hero buttons or games strip; the matchups and Playoff leaders panels below unchanged. Phones get the hero's stacked layout instead of the list. Build: one bracket function for both pages; the old bracket, list view and their CSS/JS removed.

**Open:** card links. Home rows link to team pages; today's /playoffs/ cards link to game previews. Mock keeps team links; the card heading could link to the preview once a game is scheduled.

**Built as 2.55.0** (Gene: "Build it", as mocked, so team links only): `DBD_Playoffs::hero( true )` = page mode (h1 "{season} Playoffs" + `lead()` on the field, no `.po-bb` buttons, no `.po-strip`), section class `po-wide` (100vw, centered; `.dbd.dbd-view-playoffs:has(.po-wide)` lets it out, `body:has(.po-wide)` clips sideways overflow). It sits before `.po-pg` so the page's own h1 rule can't reach it. Removed: `bracket()`, `list_view()`, `column()`, `sb_card()`, `card()`, `row()`, `blank()`, `bye()`, their CSS, and playoffs.js `routes()` / `[data-bracket]`. Harness checks the page at every replay stage.

**2.55.1** (Gene: "Yes, fix it" for names cut off at 1100–1280 on both pages): measured every nickname against every card. The record column (11px mono, "6-3-1" with a tie) is what squeezes names, and the name font follows the window, so stacking alone wasn't enough. Now: stacks below 1280 (container), row gap 5px and no letter-spacing on names, and playoffs.js `fit()` shrinks a still-overflowing name to fit (floor 75%). Real 2025 bracket: nothing clipped at any width; Commanders fits everywhere except beside a tie record at 1280–1320 (ellipsis).

## 98. Every target, every carry (scoped and mocked 2026-11-27, `mockup-v72/`)

Gene (with a screenshot of the QB chart): "we did this for the QBs, can we do something similar for WR/TE/RB?"

**Today:** WR/TE/RB pages have an "On the field" tab in How he's used: receivers a small season-only target scatter ("Where the ball finds him") with a By depth bar list; backs a bar chart of carries by gap ("Where he runs") plus target depths.

**Mock (real 2026 plays, Justin Jefferson and Aaron Jones; build.py + style.css + body.html + chart.js → index.html):** the QB chart's panel (full-width field, replay bar, the play under it, the game's line, a table, the key), one game at a time or the whole season.
- **Where he's targeted** (WR, TE; a back's Targets): dot at air yards × left/middle/right; a catch gets a tail to air + YAC; incomplete hollow, dropped amber with a slash, intercepted, touchdown, fumbled-and-lost red ring; the passer's number behind the line, arc from him; Highlight a passer when more than one. Under it: result + passer, situation, thrown left/middle/right, contested; Air yds / YAC / Yards / EPA. Line: catches on targets, yards, after the catch, TDs, drops. By depth: Rec, Yds, YAC, TD.
- **Where he runs** (backs): seven lanes (L End, L Tackle, L Guard, Middle, R Guard, R Tackle, R End) with LT LG C RG RT on the line; dot at yards gained (losses below the line); successful solid, not hollow, TD green, fumble lost ringed; the runner's number behind the line. Under it: "9-yard run, right tackle, first down", situation, success; Yards / EPA. Line: carries, yards, a carry, TDs, success rate, longest. By gap: Car, Yds, Avg, Success. Carries / Targets switch.
- Placement proposed: under How he's used, always shown, like the QB chart, replacing the On the field tab.
- Data: all in the play files already (pid, air, yac, loc, gap, drop, cont, succ, fd, td, epa, desc for lost fumbles). Designed runs only.

**Revised 2026-11-27 (Gene: "it's good for the WR, but the RB all looks like throws, the lines need to look like runs when they are runs, then put throws on the screen for them when they get a reception"; linemen: "i see the linemen on the runs so skip that"):** a back gets one chart, **Where he gets the ball**: carries and catches together (no Carries/Targets switch). A run draws from him (behind the quarterback), out beside the quarterback, up through his gap (which lights up) and on to the spot; a loss bends straight to its spot behind the line. A catch is a purple diamond with its YAC tail, drawn as the throw from the quarterback (number shown). LT LG C RG RT stay as position marks on the line. By gap table gains a Catches row.

**Built as 2.56.0** (Gene: "Build, replace tab"): `DBD_Throws::player( $p, $back )` + `player_panel()` (kind rx / rb; rows: target 16 fields incl. yac, drop, cont, lost fumble; carry 12 fields incl. gap 0–6, success, first down), drawn by `assets/touchchart.js` (passchart.js now skips rx/rb panels). Backs: designed runs + catches only. Player page: the panel sits under How he's used for every non-QB with plays; the On the field tab appears only for a player with nothing to draw. Lost fumble = desc `FUMBLES … RECOVERED by OPP-`. Harness `throws` mode checks Jefferson and Aaron Jones; CI checks both pages have the panel and no tab or old map.

## 99. The player header in team colors (scoped and mocked 2026-11-27, `mockup-v73/`)

Gene (screenshot of Aaron Jones's header): "let's rework this section, work in more team colors/branding and make the photo a bit bigger? better UX on those interactive choices."

**Mock** (screenshots of live pages restyled in the browser: Jones MIN, Kamara NO, Allen BUF, Bowers LV, phone): `.dbd-ttitle` becomes a band in team c1 with a faint stripe and the team logo as a faint watermark; season line and name underline in c2. Light c1 (luminance > .35) → dark text; c1/c2 contrast < 3 → season line in the text color; black c2 on a dark band → white. The team box (logo, "Vikings offense", snap share) moves above the name; the photo goes 190 → ~350px (280 tablet, 220 phone where it opens the band), fetched at h_680. Actions under the bio: Compare (filled c2, text by contrast), Add to My team (outline; "On My team" when added), Share card (quiet). Players like him → "Compare with" chips. The white hcard goes away. Injury chip: green none, amber report. Tiles and below unchanged.

Traps found mocking: the photo img is `position:absolute; left:50%; translateX(-50%)` (reset it); existing phone rules pin the photo to grid column 2; an existing rule forces the Compare button's text white.

**Built as 2.57.0** (Gene: "Build it"): new classes so the old header's rules can't reach it: `.dbd-pband` (+ `is-light`), `.dbd-bteam`, `.dbd-bacts`, `.dbd-blike` / `.dbd-bchip`, `.dbd-bphoto` (`DBD_Marks::hero_photo( …, 350, 'dbd-bphoto' )`, CDN h_700). Colors from `DBD_Marks::band()` (WCAG luminance; logo watermark via `--blg`); buttons and chips from `DBD_Marks::band_actions()` / `band_like()`, shared by player.php and kicker.php. Injury pill gets `inj` (amber; `inj bad` red). Container breakpoints 900 / 600. CI: Jefferson's band colors, buttons, 3 chips, no `dbd-hcard`; Kamara's band `is-light`; Reichard's kicker page has the chips.

## 100. Clinched, eliminated, and the NFL's tiebreakers (scoped and mocked 2026-11-27, `mockup-v74/`; all decided)

Gene: "scope and mock" the parked item "Clinching and elimination marks with the NFL's full tiebreakers" (§41 left it out). Today the hub's Playoff picture seeds by record, then point differential, with a note saying the NFL's tiebreakers aren't applied. The Divisions tab sorts ties by offense rank. Neither has any clinch marks.

**The mock** is the live /hub/ Standings band, redrawn, with a switch between **Today** (2026, Week 12; nobody has clinched yet) and **With marks** (2025 after Week 18, so every mark shows). There's also a sample of the team page header line. It shows real data only.

**What changes**
- **Seeds and division order by the NFL's tiebreakers.** A new engine, `tools/tiebreak.py`, follows the NFL's steps:
  - Division ties: head to head, division record, common games, conference record, strength of victory, strength of schedule, net points in common games, net points, coin toss. When a club drops out of a 3+ tie, the rest start again at step 1.
  - Wild card and seeding: division ties first, then head to head (a sweep for 3+), conference record, common games (minimum 4), and the same steps after.
  - It skips the combined-ranking steps, which no tie in either season reached.
  - **Checked against ESPN's standings: all 32 places, both conferences, 2025 final and 2026 now, 0 mismatches**, including 18 finishes decided by a tiebreaker.
- **It already changes today's picture.** The live hub has the Steelers 6th and the Browns 7th, because Pittsburgh has the better point differential. The NFL has the Browns 6th on division record.
- **A line under any team that finished level** says what put it ahead: "Ahead of the Bengals on head to head", "Ahead of the Steelers on division record", "Ahead of the Falcons and the Buccaneers on head to head". The Divisions tab puts this line under the name row. The old note about tiebreakers not being applied goes.
- **The NFL's marks** appear as a small badge after the team name, with a tooltip:
  - `*` the top seed and the only bye
  - `z` the division
  - `y` a wild card
  - `x` a playoff spot
  - `e` eliminated

  A key sits under the tables. Eliminated rows are greyed, and the Outside line splits into "Outside" and "Eliminated". Until the first mark, a line reads "No team has clinched a spot or been eliminated yet."
- **Team page header:** the season line gains the division place ("10-1 · 1st in the AFC East"). Once a team has a mark, a line under it names it: "Clinched a wild card · 6th seed".

**Where the marks come from (decision 1, decided 2026-11-27: Gene chose "ESPN's marks").**
- **Recommended:** ESPN's standings feed (`site.api.espn.com/apis/v2/sports/football/nfl/standings`, `clincher`). These are the same marks the NFL publishes. Proving a clinch ourselves means checking every way the remaining games can go, which isn't practical before the last few weeks.
- The build reads the marks once a run and never removes one: a mark can only move up (x to y/z to `*`) or appear. If ESPN fails, the build keeps the last file.
- Sanity checks before writing:
  - a `z` team leads its division
  - an `e` team is outside the top 7
  - our seeds match ESPN's and nflverse's

  If our seeds disagree with theirs, the reason lines are dropped for that run and the build log says why.

**Data:** `standings.json`, written by `tools/build_playoffs.py` (with `tools/tiebreak.py`), holds:
- per conference, the order 1 to 16 with each tie's step and the teams it beat
- per division, the order with the same reason lines
- the marks and the week they appeared

The sync allowlist gains `standings`. The bracket's `playoffs.json` stays as is (nflverse's seeds already match).

**Plugin:** `DBD_Hub::picture()` and the Divisions partial read `standings.json`, falling back to today's order when the file is missing. The team header gets the place line and the mark. There's a small `.dbd-mk` badge style. CI renders the hub with a fixture carrying every mark.

**Decision 2 (decided 2026-11-27: Gene chose "Standings and team only"):** no marks on the bracket cards (home hero and /playoffs/); the marks show on the hub standings and team pages only. Recommended: standings and team pages only. The bracket cards are tight, and once the playoffs start every bracket team has clinched.

**Left out:**
- "What it takes" clinching scenarios for the week ahead
- playoff odds by simulation
- a social post when a team clinches

All three are possible later; the engine is the base for the first two.

**Acceptance:**
- Today: Browns 6th, Steelers 7th in the AFC; Jaguars over the Bengals at 3 on head to head; nobody marked.
- 2025 example: Broncos `*` over the Patriots on common games; Texans over the Bills on head to head; Rams over the 49ers on common games; Vikings over the Lions on head to head in the NFC North.
- Phones: no sideways scroll at 375.

Size: M.

**Built as 2.58.0** (Gene: "Build it"): `tools/tiebreak.py` (the engine) and `build_playoffs.standings()` write `standings.json` (`conf` 1 to 16 and `div` as [team, why], `marks`, `since`, `checked`); ESPN refuses a user agent with a URL in it, so the build sends a plain one. Plugin: `DBD_Data::standings()`, `DBD_Hub::mark()/badge()/why()/place()/division_order()`, the Divisions partial and the team header read it; without the file everything keeps its old order and note. Classes `dbd-cm` (the mark; `dbd-mk` was already the jersey tile), `dbd-why`, `dbd-elim`, `dbd-cmkey`, `dbd-cmnone`, `tp-clinch`, `hb-gone`. CI: the engine against a trimmed ESPN 2025 fixture (`tools/fixtures/espn-standings-2025.json`), the hub with, without and with injected marks, the team header; the build check validates a fresh file.

## 101. A page for every defender (scoped and mocked 2026-11-27, `mockup-v75/`)

Gene: "scope and mock" the parked item "Pages for individual defenders" (§39 and §79 left them out). Defenders today appear only in their team's defense tables and on the Pass rushers chart, and their names link to the team's defense page.

**The mock** is the live player page shell with the view redrawn for two Vikings: **Dallas Turner** (edge) and **Byron Murphy** (corner). A switch flips between them. Every defender in the league is computed from nflverse's 2026 files (weekly stats, PFR advanced defense, snap counts, play-by-play), so every rank and percentile is real. Turner's line matches the defense tab exactly (29 tackles, 8 sacks, 31 pressures, 80% of snaps), and so does Murphy's (44 tackles, 4 interceptions, 51 targets).

**The page, top to bottom**
- **Header:** the team-color band from §99.
  - "Vikings defense" with his snap share, the season line, the name, and his bio and draft line.
  - Pills: injury listing, his role, the team's defense page, and the Pass rushers chart or the draft class.
  - Players like him: chips for the three nearest defenders in the same role on the Scorecard's first four figures. They link to those players' pages.
  - No Compare, My team or Share card buttons in this release. Compare and the card are built for offense and would need a defensive version; My team is fantasy for offense.
- **Tiles**, eight, by role, each ranked in his pool:
  - The front: pressures, sacks, QB hits, tackles for loss, tackles, forced fumbles, hurries, snap share.
  - The secondary: thrown at him, catches allowed, yards allowed, passer rating allowed, interceptions, passes defended, tackles, snap share.
  - Linebackers mix the two.
- **The short version:**
  - How good: "Turner's 3.1 pressures a game are 3rd of 190 pass rushers and linemen, and his 8 sacks 8th."
  - Where he wins: "25 of his 48 plays end at or behind the line."
  - Lately.
  - Next opponent: their sack rate allowed for the front, EPA a dropback for coverage players.
  - Coverage players also get On the ball and The cost: "67% of throws at him are caught (league median 58%)".
- **How good is he:** the player page's Scorecard, with league percentiles in his role's pool.
  - The front (190): pressures, sacks, QB hits and TFL a game; the share of pressures that become sacks; tackles; missed tackle rate; snap share.
  - Linebackers (85): tackles, TFL, pressures, yards a target, passer rating allowed, missed tackles, snap share.
  - The secondary (195): passer rating allowed, yards a target, catches allowed, plays on the ball, tackles, missed tackles, snap share.
  - Who counts: a regular role means half the team's games or more, on 40% or more of the defense's snaps in his games, the §79 rule. Coverage rates need 10 targets. A linebacker who rushes more than he covers counts with the front, as on the defense tab.
- **Where he makes plays:** the throw and touch chart's field, turned for the defense, with every play he's credited with in the play-by-play.
  - Tackles are blue dots and shared tackles hollow blue.
  - Tackles for loss and sacks are red.
  - QB hits are amber rings.
  - Passes defended are purple diamonds and interceptions green diamonds.
  - A forced fumble gets a green ring.
  - Each play sits in the lane the play names, at the yard line where it ended. The field grows for deep interceptions.
  - Key chips filter by kind, and the counts are on the chips. Hovering or tapping a play shows it underneath: what happened, the game situation, the play text and EPA.
  - Then **His biggest plays**, the six that took the most EPA from the offense.
- **Week by week:** the game log, all 18 weeks (bye, did not play, next game and ahead rows, as on offense pages).
  - The front: snap %, tackles, TFL, sacks, QB hits, pressures, hurries, passes defended, forced fumbles.
  - Coverage: snap %, tackles, targets, catches, yards, TD, passer rating, interceptions, passes defended.
  - Columns fold on narrow screens.
- **Career:** season by season back to his rookie year. The mock shows 2025 and 2026, which the site keeps now; the build reads every season from nflverse's yearly weekly-stats files, as offense careers do.
- **More:** his unit by snap share (links), next game, the team's defense page, Leaders, and the draft class.

**Elsewhere on the site** (defender names become links)
- the defense tab's three defender tables
- the Pass rushers chart and its table
- the box score's defense line
- the lineups board
- Players to watch
- the Players index, which gains Front / Linebackers / Secondary filters
- the nav search ("find"), which returns defenders

**URLs (decision 1):** the same `/player/{slug}/` family as offense, so one search and one route. Recommended. Slugs follow the existing rule, and duplicate names already get the existing tiebreak. There is one live case: Justin Jefferson the receiver and Justin Jefferson the Browns linebacker, so the receiver keeps today's slug.

**Data:** the build writes `defenders/{TEAM}.json`. Each regular defender gets:
- bio, photo, role and draft
- the weekly line: snaps, tackles, TFL, sacks, hits, pressures, hurries, blitzes, coverage, takeaways
- the season line
- a career block by year
- every credited play: week, kind, lane, yard line, air yards, EPA, play text

It also writes `defenders/league.json`, the three pools' distributions and ranks. The players index gains defenders (about 470 with a regular role, plus anyone with a snap; the index already pages at 50). The sync allowlist gains `defenders/[A-Z]{2,3}` and `defenders/league`. The build check validates every team's file: season equals the sum of its weeks, and every credited play's player is on that team's roster that week.

**Plugin:** the router sends a defender's id to `views/defender.php` (header via `DBD_Marks::band()`, tiles, short version, Scorecard via `DBD_Grades`'s percentile helpers, game log, career, More). The field is a new `kind` in `touchchart.js`, so it gets the same tooltips, keyboard support and phone layout, with a narrower field drawn on phones. Also: SEO title and description ("Dallas Turner stats 2026: pressures, sacks and every play"), card meta later, and harness mode `defender` with CI checks on Turner's and Murphy's pages.

**Left out:**
- Compare for defenders
- a defender share card
- IDP fantasy
- coverage charts by receiver (nflverse has no defender id on targets other than passes defended and interceptions)
- special teams tackles

**Acceptance:**
- Turner: 31 pressures (3rd of 190 a game), 8 sacks, 22 QB hits, 80% of snaps, 48 plays on the field (9 sacks, 14 QB hits, 3 passes defended).
- Murphy: a 62.9 passer rating allowed (30th of 189), 4 interceptions, 8 passes defended, 52 plays on the field.
- Both: the game log shows Week 6 as the bye. No sideways scroll at 375, and no text under 11px.

Size: L (one release, maybe two: the page first, then the links across the site).

**Built as 2.59.0** (Gene: "Yes, build it"), in one release:
- `tools/build_defenders.py` (called by build_data.py after the defense files) writes `defenders/index.json` (897 pages; pools front 190, linebackers 85, secondary 192) and `defenders/{TEAM}.json`, with each player's season line, ranks already worked out (`r`: rank, percentile, pool, median, value), players like him, weekly lines, every credited play and career. Careers come from `career/d{year}.json`, built once per finished season since 2005, the defensive counterpart of `career/{year}.json`.
- Plugin: `DBD_Data::defender_index()/defender()/defender_record()/defender_url()/defender_by_short()`, the router's `defender` view (`views/defender.php`), slugs shared through `DBD_Urls::players()`, search, sitemap (regular role only), sync allowlist. The field is its own script, `assets/defchart.js`, not a kind in touchchart.js; it keeps the same field and colors.
- Changes from the mock:
  - No injury pill, because the defender files carry no injury report yet.
  - The career table has no pressures, targets or passer rating, because the yearly files don't carry them; the Scorecard does.
  - The Players index gets a Defenders panel (Front, Linebackers, Secondary tabs; the team filter and search apply on load) rather than filters inside the offense table, which players.js draws.
  - Murphy ranks 30th of 187 secondary players with 10+ targets.

## 102. Takeaways: the secondary's twin of Pass rushers (scoped and mocked 2026-11-27, `mockup-v76/`)

Gene: "we have pass rushers but not CBs or Safeties how do we accommodate them, INTs are very important to the game. Maybe we track takeaways (Fmbl recoveries and INTs) like we do pass rush?" Then "yes" to scope and mock.

**The mock** is the live Leaders page with a new **Takeaways** tab after Pass rushers (`/leaders/takeaways/`). It is drawn by a prototype class run with real PHP on WP Engine through the view harness, so the chart is the site's own `DBD_Scatter` with the same Highlight menu, tooltips, labels and Show all as Pass rushers. The data is this season's defender files (SCOPE §101) plus fumble recoveries counted from the play-by-play. Real 2026 numbers through Week 12.

**1. Ball hawks** (the chart), the mirror of pressures against sacks:
- Every corner and safety with a regular role, the §101 secondary pool: 192 through Week 12.
- Passes defended a game across: he got a hand on the throw, interceptions included. Interceptions a game up: he caught it.
- Dots in team colors, dashed lines at the middle of the pack, the top eight on each axis named (three on phones).
- **The read:** "Xavier McKinney (Packers) catches the most: 6 interceptions, 0.55 a game. Deonte Banks (Giants) gets a hand on the most: 14 passes defended, 1.75 a game."
- **Under the chart, a table:** interceptions, passes defended, passes defended a game, targets, passer rating allowed (from 10 targets) and snap share. It shows the top 10 by interceptions, then Show all.
- Every name links to his page.

**2. Takeaways** (the board), every defender:
- The columns:
  - **Total:** his takeaways, interceptions plus fumbles he recovered.
  - **INT** and **FR** (fumbles recovered).
  - **FF:** the fumbles he forced, shown beside the takeaways rather than counted in them, because the punch is the skill and the bounce is often luck.
  - **TD:** takeaways he returned for a score.
- Sorted by total, then forced fumbles. The top 15 show, then Show all (371 defenders and 395 takeaways through Week 12).
- **The read:** "Xavier McKinney has the most takeaways: 6. David Bailey (Jets) forces the most fumbles: 6."
- Linebackers' interceptions (Alex Anzalone has 4) live here; the chart stays corners and safeties, as Gene asked.

**Data:** build_defenders.py adds two figures to each season line:
- **`fr`:** fumbles he recovered on the other team's pass or run plays, from the play-by-play's recovery fields.
- **`dtd`:** defensive touchdowns, from nflverse's weekly stats.

Also found while mocking: a defender with no stat lines yet is missing keys in his season line (`ff`, `int`…). The build will always write every key as 0.

**Plugin:**
- A `DBD_Hawk` class, called by `views/leaders.php` for the new `takeaways` group (`DBD_Leaders::GROUPS`), which also adds the path `/leaders/takeaways/`.
- `scatter.js`'s Show all works per table, so the chart's table and the board each open on their own.
- Board cells tighten on phones.
- The Players menu and the footer list "Takeaways" next to Pass rushers, and a corner's or safety's page gets a "Ball hawks chart" pill like the edge rusher's "Pass rushers chart".
- CI renders the tab and checks the leaders, links and both Show alls.

**Choices for Gene:**
1. A weekly social graphic and Share pack item for Ball hawks, like Pass rushers has (the chart on the green panel, the two leaders, posted on its own day)? Recommended later, once the tab is live.

**Left out:**
- Coverage charts by receiver: nflverse names no defender on targets other than passes defended and interceptions.
- Special-teams takeaways.
- Takeaways allowed by offenses.

**Acceptance:**
- 192 corners and safeties on the chart, with McKinney 6 INT (0.55 a game) top and Banks 14 PD (1.75 a game) the furthest right.
- Board: McKinney 6 at the top, Bailey 6 forced fumbles, 371 defenders.
- Highlight a team and its dots and rows light up. Both Show alls work.
- No sideways scroll at 375.

Size: S–M (one release).

**Built as 2.60.0** (Gene: "Build it"):
- `DBD_Hawk` (`class-dbd-hawk.php`) draws the tab through `DBD_Scatter`.
- `build_defenders.py` adds `fr` (recoveries on the other team's pass or run plays) and `dtd`, and writes every season-line key (`S_KEYS`).
- `scatter.js`'s Show all opens the table above each button (the board rows use `pr-x` too).
- The nav and footer pick the tab up from `DBD_Leaders::GROUPS`.
- A corner's or safety's page links "Ball hawks chart" and "Leaders: takeaways".
- CI renders the tab and checks the board's leader against the data.

## 103. Share a player from the WordPress toolbar (scoped and mocked 2026-11-28, `mockup-v77/`; all decided)

Gene: "scope and mock a "share" button on each player's detail page … that would share their best stat graphically. Only show it to me when i'm logged into Wordpress", then: "you can even put it in the wordpress header bar".

**Where it lives:** a **Share player** item in the WordPress toolbar, on player pages only (offense and defenders). It is added only for site admins (`manage_options`), through `admin_bar_menu`. On phones the toolbar shows icons, so the item keeps its icon and its label.

**Why the toolbar is safe with Cloudflare:** Cloudflare caches player pages for 10 minutes (`cf-cache-status: HIT`, read 2026-11-28). The toolbar is already drawn only for logged-in users and has never reached a visitor, so those pages aren't served from the cache. The item, the panel and its data are printed the same way, only when an admin is logged in. After deploy, a logged-out fetch of a player page must show no `dbd-share` anywhere.

**What it opens:** a panel over the page:
- The graphic, 1080×1350, in the week's look from the Share pack (Black or Paper, `DBD_Tall::look()`).
- **Stat:** his best three ranked stats as buttons, the best one picked. A click swaps the graphic and the text.
- **Text:** one line and the page link, ready to paste. Example: "Dallas Turner: 31 pressures, 3rd of 191 pass rushers and linemen with a regular role, through Week 12."
- **Share…** opens the phone's or browser's share sheet with the graphic and the text, where the browser has one. It is hidden where it doesn't.
- **Download graphic** (`dbd-{slug}-{stat}.jpg`) and **Copy text**.
- Close with ×, Esc or a click outside.

**The best stat:**
- It is the tile at the top of his page with the best "Nth of N" rank. That's the `trk` ranks for offense and `tr`, or `r` for the rate tiles, for defenders, so the graphic never says something his page doesn't.
- A tie goes to the stat fans quote first. Per group, in order:
  - Receivers: yards, TDs, receptions, target share.
  - Backs: rush yards, rush TD, explosive, touches a game.
  - Quarterbacks: pass yards, TD passes, EPA a dropback, ANY/A.
  - The front: sacks, pressures, QB hits, forced fumbles.
  - Linebackers: tackles, sacks, tackles for loss.
  - Defensive backs: interceptions, passes defended, passer rating allowed.
- It is never snap share, "Thrown at him" or catches allowed. Those measure how much he plays or is thrown at, not how well.
- A player with no ranked tile (outside the qualifying pool, or no regular role) gets no toolbar item.
- Live picks from 2026-11-28:

  | Player | Pick |
  | --- | --- |
  | Turner | pressures, 3rd |
  | Jefferson | target share, 6th |
  | Murphy | interceptions, 3rd |
  | Gibbs | rush yards, 1st (tied with four other 1sts) |
  | Baun | passes defended, 3rd |
  | Maye | rush yards, 6th |
  | Carter | forced fumbles, 2nd |

**The graphic** (a fourth `DBD_Tall` layout, the player spotlight's top half):
- **Team-color block:** headshot, number, logo, name, position and team, "2026 SEASON · THROUGH WEEK N".
- **The stat:**
  - Its name, the number in red, the rank large, and who it's among in the page's own words.
  - The tile's second line under it.
  - A QB's "Rush" tile reads Rush yards, with the number alone.
- **Also:** his next two ranked stats, then the foot.
- Served as `?card=share-{player id}-{stat}-w{N}-{look}`. It is JPEG, cached and pruned like the other tall graphics, so a new week or look makes a new file. It follows the headshots switch, with the same fallbacks.

**Decided (Gene, 2026-11-28):** "yes auto post, but also a choice to let me post to another logged in accoutn tha's not dxd's", then: "by default to post to the accounts connected via the plugin for dxd we're already posting to AND have an option to post to whatever accounts I have signed in via the browser (as in my personal accounts)". So Down by Down's accounts come first and are ticked by default, and his own accounts are the option below.
- **Post as Down by Down:** the panel gets a **Post** row for Down by Down's own Instagram, Bluesky, X and Threads accounts, the four Auto publish uses, through the same clients. It treats all four networks alike (§84).
  - A box per network, all ticked, and one **Post now** button.
  - Each network shows posted, with a link to the post, or failed, with Try again.
  - The graphic is the post's image, with the text and the link as the caption.
  - X follows its "Attach the graphic" switch, and each X post costs about $0.20.
  - A player posted this week is marked, so the same post doesn't go twice by accident.
- **Post from your own account** (Gene: "not connected via the plugin, just in the browser"): four buttons that use whatever account the browser is logged into. Nothing is stored in the plugin.
  - The buttons are the Share pack's own: **Post on X**, **Post on Bluesky**, **Post on Threads** and **Share on Facebook**. Each opens that site's compose page in a new tab with the text and link filled in. The addresses are `x.com/intent/post`, `bsky.app/intent/compose`, `threads.com/intent/post` and Facebook's sharer.
  - Compose links can't carry an image. So each click also copies the graphic to the clipboard, as a PNG, and the button reads "Graphic copied, paste it in" for a moment. Paste it into the post (⌘V).
  - Where the browser can't copy an image, the click downloads the graphic instead and says so.
  - Instagram has no compose page. From a phone, Share… reaches it, and any app, with the graphic attached.

- **Stat buttons** (Gene: "Best three"): his best three ranked stats, as in the mock.
- **Look** (Gene: "Week's look"): the graphic follows the week's Share pack look. There is no switch in the panel.

**Left out:** a log of what was shared; sharing from team or game pages.

**Tests:**
- The harness renders a player page as an admin and as a visitor. The visitor's page has no `dbd-share` and no panel.
- The pick for every fixture player matches the rule, including a tie and a player with no ranks.
- Every `share-` key draws at 1080×1350 in both looks, and a bad key 404s.
- On the live site after deploy, logged out: no item, no panel.

Size: M (one release).

**Built as 2.61.0** (Gene: "Build it"):
- `DBD_Share` (`class-dbd-share.php`):
  - The hero tiles for both page kinds (`offense_tiles()`, `defense_tiles()`). The player and defender pages now call them, and 66 pages rendered byte-identical before and after.
  - The rule (`stats()`), the text, and the graphic (`share-{id}-{stat}-{look}` cards, through `DBD_Card`).
  - The toolbar item (`admin_bar_menu`), the panel in `wp_footer`, and Post now (`wp_ajax_dbd_share_post`).
- Each network client gained `share()`, reusing its lock, record and lost-reply checks. X's follows the "Attach the graphic" switch. Each network keeps one post per player a week (`share-{season}-w{N}-{id}`): once posted, that box shows "posted · View" and can't post him again that week.
- `assets/share-player.js` and `.css` load only for admins on a player's page.
- CI: the harness `share` mode checks the rule's order and SKIP over every player, the text, the graphics in both looks, that bad keys don't draw, and visitor vs admin output. A kicker and a player with no ranks get nothing.

## 104. The site starts the data build (scoped and mocked 2026-12-01, `mockup-v78/`)

Gene: "It's 7:18am, last nights Panthers/Buccaneers game is over, why is that data not updated on the frontend of the site?", then "Yes, scope it".

**What happened (Monday Nov 30 to Tuesday Dec 1):**
- **GitHub skips most of the hourly build runs.** Over Nov 17–30 it started 39 of the 336 it was asked for, about three a day.
- The last run that started was at 6:38 PM Eastern, before the 8:15 kickoff, and none started overnight. nflverse posted the game's play-by-play at 5:01 AM.
- **The first hand-started run at 7:19 stopped.** GitHub's file server briefly answered HTTP 618 for one nflverse file, and the build stops rather than publish half the data.
- **The second run at 7:20 built the game, but the site picked up nothing at first.** The build called the site a few seconds after committing, while GitHub was still serving the old files, so the site's sync found 0 changes. A sync by hand at 7:23 brought in 132 files.

**What it does:**

1. **The site starts the build.**
   - Every hour at :07, September through February (the workflow's months), the site's WP-Cron asks GitHub when the last Build data run started.
   - If one started in the last 45 minutes, by schedule or by hand, it leaves it alone. Otherwise it starts one with **force off**, so the workflow's own check still decides:
     - nothing new from nflverse: it stops in seconds, with nothing committed and no ping;
     - new files: it builds, commits and calls the site, as now.
   - GitHub's own hourly schedule stays, as a second way in.
   - A run that stops on a missing file is picked up the next hour, as before; now that hour actually comes.
   - **Cost:** nothing. Actions minutes are free on a public repo, and a check with nothing new takes about 20 seconds, at most 24 a day.
2. **The build's call waits for the new files.**
   - The workflow sends the `built_at` it just built with its call to the site.
   - If the manifest the site fetches is older, the site tries again in 2 minutes, up to 5 times. The sync log shows "webhook, retry 1" and so on.
3. **A GitHub key, made once by Gene.**
   - A fine-grained personal access token for the genecrawford/downbydown repository only, with **Actions: Read and write** and nothing else, expiring in a year.
   - Pasted into **Data → Advanced → GitHub key**. It's kept out of the autoloaded options and never shown again, only its last four characters.
   - Gene makes and pastes it; I don't handle it. The steps come one at a time when it's built.
   - **Undo:** clear the field, and the site stops starting builds.
4. **The Data tab shows it** (the mock): a new **Data build** box under Current data.
   - **Started by:** this site at :07 and GitHub's schedule at :37.
   - **Last check:** when, and what it did (started a run, left GitHub's run alone, or what went wrong).
   - **GitHub's last run:** when, how it was started, and its result, linked.
   - **Key:** set, ending ····, and when it expires.
   - **Start a build now:** a full build, the same as Run workflow on GitHub.
   - **Needs a look** on the Overview flags three things: no key; GitHub refusing it, or three failed starts in a row; and a key expiring within 14 days.

**Left out:**
- Builds during games (the data comes from nflverse, which posts after games).
- Moving the build off GitHub.

**Tests:** a harness mode with a stand-in GitHub API:
- a run 20 minutes ago is left alone, and one 2 hours ago gets a start with force off;
- a refused key (401) is recorded and flagged;
- no key, or outside the season's months, does nothing;
- a manifest older than the call's `built_at` books a retry, and an equal one doesn't;
- the key never appears in the page.

Size: S–M (one release, 2.62.0).

**Built as 2.62.0** (Gene: "Build it"):
- `DBD_Build` (`class-dbd-build.php`) does three things:
  - the hourly WP-Cron check at :07 (`dbd_build_check`), September through February;
  - the GitHub API calls: the latest run, then `workflow_dispatch` with force off, or on for Start a build now;
  - the key, kept in the non-autoloaded `dbd_gh_key`. Its expiry comes from GitHub's `github-authentication-token-expiration` header.
- The repository and branch are read from the data source address.
- `DBD_Sync::after_webhook()`: the workflow now sends `{"built_at": …}`, and an older or failed fetch books `dbd_sync_retry` in 2 minutes, up to 5 times. The log row says "nothing yet: GitHub still had the old files; trying again in 2 minutes".
- The Data tab gets the Data build box and a GitHub key form under Advanced (Save key, Remove the key). Needs a look shows `DBD_Build::warnings()`.
- CI: the harness `build` mode, with a stand-in GitHub API, runs 24 checks. The admin mode checks the new box and that the key never prints.

## 105. Share a team and the standings from the toolbar (scoped and mocked 2026-12-01, `mockup-v79/`)

Gene: "just like we did for the players pages, the social sharing cards, let's scope and mock doing it with these page types: https://downbydown.com/team/min/ & the playoffs page, for playoff standings overall, divisions and AFC & NFC overall".

**The same as §103, on two more page types:**
- A toolbar item for admins only.
- A panel: the graphic in the week's look, buttons to switch it, the text, Share…, Download graphic, Copy text.
- **Post as Down by Down:** all four ticked, one post per network per week for each graphic.
- **Post from your own account.**
- Nothing printed for visitors.

**On a team page** (`/team/min/` and its defense view), the item reads **Share team**:
- **The graphic:** the team's best rank among ten measures, on offense and on defense:
  - EPA a play, pass EPA a dropback, run EPA a carry, sack rate, third-down rate;
  - red-zone TD rate, success rate, yards a play, yards a carry, explosive-play rate.
  - These are the measures the site already ranks 1–32. The per-position target lines are left out.
  - A tie goes to the earlier measure in that list, then offense before defense.
- **Its layout:**
  - **Team-color block:** the logo, city and nickname, then the record and division place, as the team page's header shows them ("8-3 · 3rd in the NFC North").
  - **The measure:** the side (Offense or Defense) and its name, the number in red, the rank and "of 32 defenses", and the league average.
  - **Also:** the next two ranks.
- **Buttons:** the best three.
- **Picks today:**
  - Vikings: defense sack rate, 1st;
  - Lions: offense run EPA a carry, 1st;
  - Bills: offense run EPA a carry, 2nd.
- **Text:** "The Vikings defense: 12% sack rate, 1st of 32 defenses, through Week 12."

**On the playoffs page**, the item reads **Share standings**:
- **The graphics:**
  - **The playoff picture:** both conferences' seeds 1–7 if the season ended today, each with its record and BYE, DIVISION or WILD CARD.
  - **AFC standings and NFC standings:** all 16 in the NFL's seeding order. A red line after the 7th marks "the top 7 make the playoffs", and a team that won a tie carries its tiebreak line ("Ahead of the Browns on conference record").
  - **Each division (8):** the four teams in order, the leader on its team color. Each row has the record large, the division record, the point difference, and the tiebreak line where there is one.
- **Buttons:** Playoff picture · AFC · NFC on one row, the eight divisions on a second.
- **The marks:** the clinch and elimination marks (x, y, z, *, e) show beside a team once ESPN gives them, as they do on the site's standings (SCOPE §100).
- **Texts:**
  - "The NFL playoff picture if the season ended today, through Week 12. Byes: the Bills and the 49ers."
  - "AFC standings through Week 12: the Bills (10-1) hold the 1 seed; the Patriots (6-5) are the last team in."
  - "NFC North through Week 12: Bears 9-2, Lions 8-3, Vikings 8-3, Packers 6-5."

**How it's built:**
- `DBD_Share` is extended rather than copied.
- **Card keys:**
  - `share-team-{T}-{off|def}-{measure}-{look}`;
  - `share-po-{picture|afc|nfc}-{look}`;
  - `share-po-div-{afc-east…}-{look}`.
- **Post records**, one per network per week: `share-{season}-w{N}-team-{T}` and `share-{season}-w{N}-po-{which}`.
- The standings come from the same order and reasons the site's standings use (`standings.json` through `DBD_Hub`), so a graphic can't disagree with the page.

**Left out:**
- The hub's standings section (the playoffs page holds all of it).
- Game pages.
- The bracket's later rounds.

**Tests:** the harness checks:
- the team rule's order and tie rule over all 32 teams;
- every graphic drawing at 1080×1350 in both looks;
- the conference graphics matching `standings.json`'s order, 16 teams with the line after 7;
- the eight divisions' orders;
- the texts;
- that a visitor gets nothing.

Size: M (one release, 2.63.0).

**Built as 2.63.0** (Gene: "Build it"):
- **`DBD_Share` covers three kinds of page:**
  - `here()` and `of()` return a player, `team-{T}` or `po`;
  - `items()` gives each kind's buttons, with their texts and files;
  - `render()` draws through `draw_player()`, `draw_team()` and `draw_po()`.
  - Player keys and texts are unchanged.
- **Standings use the site's own pieces:** the order and reasons from `standings.json`, `DBD_Hub::place()`, `why()` and `mark()`.
- **The conference lists show the first tiebreak reason only,** and leave it out where it won't fit beside the name. A row whose logo can't be drawn shows the team's letters on its color.
- **The panel's data now has rows** (`rows`), each graphic with its own posted marks.
- **One post a week per network:**
  - a player or a team: `share-{season}-w{N}-{id}`;
  - each standings graphic: `share-{season}-w{N}-po-{which}`.
- **CI (harness `share` mode) checks:**
  - the team rule over all 32 teams (20 measures each), their texts and keys;
  - 16 team and 14 standings graphics in both looks, and bad keys that must not draw;
  - the 11 standings graphics: order, rows and texts against `standings.json`;
  - that visitors get nothing on a team page or the playoffs page.
- Player, team and hub pages render byte-identical to 2.62.0.

## 106. Down by Down Power Rankings (scoped and mocked 2026-12-02, `mockup-v80/`; all decided)

Gene: "what if we make some sort of "Down by Down" endorsed Power Rankings page/rating that updates very Teusday when the "weekly" post/email get's made?", then "Pure formula, let's explain the formula "basically" on the page too for peopel to see".

**The formula (pure, no hand edits).** One number per team, from the weekly files the site already builds (`data/week/wN.json`: each team's offense EPA a play and the EPA a play its defense allowed, every game):
1. **Each game:** the offense's EPA a play minus the EPA a play its defense allowed.
2. **Who it played:** each game's number has the opponent's own rating added, and the ratings are solved together until they settle. Playing well against a good team counts for more than the same game against a bad one.
3. **Recent games count more:** each week older counts 8% less, so a game eight weeks ago counts about half as much as last week's.
4. **Winning still counts:** the record adds up to 10 points for an unbeaten team and takes away up to 10 for a winless one (win percentage minus .500, times 20).
5. **Scale:** the rating is in points per 100 plays better than an average team, plus the record's points. A tie on the rating goes to the better record.

**Through Week 12 it reads** (rating, record, change since Week 11):
- 1 49ers +31.5 (10-1)
- 2 Bills +27.4 (10-1)
- 3 Chiefs +22.5 (8-3)
- 4 Rams +22.0 (7-4)
- 5 Jaguars +18.7 (8-3)
- 8 Bears +11.8 (9-2, up 2)
- 13 Vikings +3.7 (8-3, down 1)
- 20 Buccaneers −3.7 (3-8, down 5)
- 32 Titans −26.6 (1-10)

**The page, `/power-rankings/`:**
- "Down by Down Power Rankings", the week, and when it was published.
- 1–32. Each row: the rank, the move since last week (▲3, ▼2 or –), the team, its record and rating, its offense and defense EPA ranks, and its last game ("Beat the Buccaneers 38–20").
- A **How the rankings work** box that explains the five steps above in plain words.
- A week picker for every earlier week of the season.
- On a phone, the offense and defense ranks fold into the team line, so nothing scrolls sideways.

**Every Tuesday:**
- Week N's rankings go up when Week N's weekly post publishes, Tuesday at 8:00 AM Eastern. Until then the page shows Week N−1.
- Once a week is published it's **frozen**: the data build keeps its numbers, so a later nflverse correction can't move a ranking people have already seen. Each week's arrows compare against the frozen week before.

**Where else it shows:**
1. **The weekly post and the Tuesday email:** a short Power Rankings section with the top five, the biggest riser and the biggest faller, and a link to the page.
2. **The Share pack:** a weekly Power Rankings post, **Tuesday at 5:00 PM Eastern**, the one evening slot that's free. It's a tall graphic of all 32 in two columns with the moves, and it goes to all four networks with Auto publish, the same as the other posts.
3. **Team pages:** the header line gets "#8 in the Power Rankings", linked.
4. **Share rankings:** the same admin toolbar item and panel as §105, on the rankings page.

**Decided (Gene, 2026-12-02):** "Keep record". The record counts for up to ±10 points, as in the mock.

**Left out:** preseason rankings before Week 1's games (the page starts after Week 1), and playoff weeks (the rankings stop at Week 18).

**Tests:**
- The harness and CI recompute every week's ratings from the weekly files and check them against `rankings.json`.
- They check that a frozen week never changes, that the page and the graphic draw in both looks, that the post's section carries the top five, and that the page switches at the post's publish time.

Size: M (one release, 2.64.0).

**Built as 2.64.0** (Gene: "Build it"):
- **`tools/build_rankings.py`** writes `rankings.json` from `week/wN.json`. The data build calls it after the playoff seeds. Each week's row holds the team, rating, efficiency, record, offense and defense EPA ranks through that week, and the last game. A week is frozen once its publish time (`DBD_Post::tuesday()`) has passed.
- **`DBD_Power`** (`class-dbd-power.php`) holds the page, the post section and the team line.
- **Routing:** `/power-rankings/` and `/power-rankings/week/N/`. A week that isn't up yet is not found.
- **Menus and sitemap:** "Power Rankings" in the This week menu and the footer; the page and each week in the sitemap. The sync allows `rankings`.
- **The Share pack:** a `power` post at Tuesday 5:00 PM, through `DBD_Pack::power_item()`, the `DBD_Tall` graphic, the plan and the admin calendar's evening row. Share rankings (`share-pw-{N}-all`) is in the toolbar on the page.
- **Team pages:** the header line's text sits in a span that `team-explorer.js` rewrites, and "#13 in the Power Rankings" sits beside it.
- **CI:**
  - `tools/test_rankings.py`: the formula, best first, frozen weeks unchanged after a week file changes, the unpublished week recomputed, a new season starting over.
  - The harness `power` mode: 23 checks.
  - Routes, sitemap and menu.
  - The admin, pack and tall tests' fixed counts now include the Tuesday evening post.

## §107 Power Rankings: The season so far (2.65.0)

A bump chart above the Power Rankings table: the shown week's top 15 and where each ranked in every published week up to it, Weeks 1 to 18 across, rank 1 at the top (mock v82b). Ranks 1–15 get most of the height; 16–32 are squeezed below. The No. 1 team starts followed in red with a dot each week; a tap on a team's button, line or logo follows another, and hover or tap shows that team's rank, rating and record for the week. The weeks still to come stay on the axis. Drawn in PHP as SVG from rankings.json (DBD_Power::season), two drawings (760 wide, and a 360-wide one for phones under a 560px container); assets/power.js only handles the follow and the tooltip, reading each dot's data attributes. No new data.

## §108 The season so far: top 10, add any team (2.66.0)

Gene: show only the 10, and let people add any of the rest (mock v83). The chart shows the week's top 10; all 32 are drawn and 11–32 stay hidden (class x) until picked from "Add a team…" (teams 11–32 in rank order; inline after the buttons on desktop, full width under the swipeable buttons on phones). An added team's line is dashed, it gets a button with an × to take it off, and it is followed in red; taking off the followed team goes back to No. 1. End labels sit at each shown team's rank and step down (gap 18 wide / 15 phone) so none overlap; the drawing grows if they run past the bottom. Ranks 1–10 get the height (22 px a rank wide, 19 phone), 11–32 squeezed below. Nothing is remembered: a refresh is the top 10 again. All in assets/power.js; PHP draws everything.

## §109 The week in 90 seconds (2.67.0; scoped 2026-12-02, `mockup-v84/`; all decided)

Gene: a narrated, animated recap of each week for the social channels instead of YouTube; voice dominic_32; post at Noon ET; keep the last 4 weeks on the server. Built as scoped in `mockup-v84/scope.md`.

**The script** (`DBD_Recap::script( $n )`, served at `POST /dbd/v1/recap?week=N` behind the sync token (POST so the CDN never caches it)): the plugin writes every sentence from the same picks as the weekly post, as `[said, shown]` pairs (the voice reads "plus point two nine", the caption shows "+0.29"). Eight scenes, each skipped when its data isn't there: the open (counts of upsets, comebacks, overtime games), the lede (upset, else comeback, else the wildest game) with its win-chance line, three more scores named with varied verbs (came back, upset, in overtime, shootout, held, edged, routed, beat; the lede and swing games left out), the swing, best offense and defense against their usual, players of the week (QB, RB, WR, TE), the Power Rankings top 10 drawn week by week (regular season only), and next week's game of the week with the end card.

**The render** (`.github/workflows/week-video.yml`, `tools/recap/render.mjs`, `tools/recap/scenes.html`): Speechify records each scene (simba-3.5), ffmpeg reads the durations, headless Chrome films `scenes.html` at 30 fps 1080×1920 with captions burned in, ffmpeg joins picture and voice (H.264 crf 20 + AAC), and the MP4, a 1080×1350 thumbnail and an `.srt` go back to `POST /dbd/v1/recap/video`. A failed run tells the site at `/recap/failed`. Locally: `SCRIPT=w12.json SPEECHIFY_KEY=… node tools/recap/render.mjs 12 --no-upload`.

**The schedule:** `dbd_synced` books the start at the weekly post's time (Tuesday 8:00 ET, +2 min); the dispatch retries every 10 minutes up to six times, then emails. The files land in `uploads/dbd-recap/` (MP4 magic, JPEG magic and a plain-text .srt checked); the newest 4 weeks stay and older files are deleted. A video that arrives by 11:59 PM Tuesday joins the Share pack as slot `video` at 12:00 PM ET on all four networks (Instagram Reel, Threads video, Bluesky `app.bsky.embed.video`, X chunked upload); later than that it isn't planned, and `dbd_recap_late` emails at the cutoff. The Share pack's video panel has the player, Download video and captions, the status line and Make it now/again.

**Setup:** GitHub secret `SPEECHIFY_KEY` (added from `~/.speechify_key`). Week 12's cutoff had passed at deploy (2026-12-02), so the first video is Week 13 on Tuesday, December 8.

## §110 The week in review on YouTube (2.68.0; scoped 2026-12-02, `mockup-v85/`; all decided)

Gene: a weekly widescreen version of about 4 to 5 minutes for YouTube; the top games in depth; upload by hand first, automatic upload later (after Google's API audit). Built as scoped in `mockup-v85/scope.md`.

**The script** (`DBD_RecapYT::script( $n )`, `POST /dbd/v1/recap/yt?week=N` behind the sync token): the short's script (§109) with the long parts put in. The open adds the chapter list; five games (the post's lede first, then by drama; every game when there are six or fewer) each get a game scene (the score, its notes, the winner's chance play by play with up to three deciding plays numbered) and a scene a play (the situation, the play drawn on the field from the plays file row, the play-by-play line, the chance before and after). The deciding plays are the winner's biggest moves in the win-chance record, kneels, spikes, timeouts and No Play left out, shown in game order. Then around the league (every other game, up to four named), players of the week, Power Rankings and next up. Every scene that starts a chapter carries `ch`.

**The render:** the same workflow and script as the short with `kind=yt`: 1920 x 1080, `tools/recap/scenes-yt.html`, a 14-second end hold for YouTube's end screen, no captions on the picture (the srt goes up as closed captions), a 1280 x 720 thumbnail from `thumb()`, and the chapter times. The MP4 goes back in 4 MB parts (`/recap/yt/part`, then `/recap/yt/video` joins them), since the host's upload limit is unknown.

**The schedule:** `dbd_synced` books it at the weekly post's time + 7 minutes. Files in `uploads/dbd-recap/` beside the short's, pruned with them (newest 4 weeks).

**The Share pack:** a YouTube entry under Also ready (regular season and playoffs) with the video, Download video / thumbnail / captions, Make it now / again, and the YouTube title and description to copy. Nothing posts on its own. Custom thumbnails need the channel's phone verification in YouTube Studio.


## §111 Share a game from the toolbar (2.69.0; scoped 2026-12-07, `mockup-v86/`; all decided)

Gene: "How about a game recap social post? Like we've done with the player pages but for the game(s)?" Built as scoped in `mockup-v86/scope.md`.

**The same as §103 and §105, on a finished game's page:** an admin-only toolbar item, **Share game**, once the game is final (playoff games too). It opens the same panel: the graphic in the week's look, buttons to switch it, the text, Share…, Download graphic, Copy text, Post as Down by Down (all four) and Post from your own account. Nothing is printed for visitors.

**The three graphics (1080 × 1350):**
1. **The final:** the week and FINAL (and OVERTIME); both teams on their colors with the score, the winner's in red; the game's notes (upset, comeback, overtime), as the weekly post and the videos use them; the winner's chance to win play by play with the deciding play marked by its clock and jump ("Q4 0:07 · 57% to 99%").
2. **The deciding play:** the play drawn on the field as the YouTube video draws it (down and distance, the line of scrimmage, the line to gain, the path, and GOOD, BLOCKED, TOUCHDOWN or INTERCEPTED), the play-by-play line, and the winner's chance before and after. A play the video can only place by its clock shows its line large instead of the field.
3. **Game leaders:** passing, rushing and receiving, each with the team's logo tile, the full name and the stat line; the leaders the game's link preview picks.

**The deciding play** is the one that raised the winner's chance the most: the biggest of the video's deciding plays (§110), so kneels, spikes, timeouts and wiped-out plays are skipped. A tie has no winner, so it gets only the final and the leaders.

**The texts**, each followed by the game page's link:
- The final: the score, then the game's sentence from the video ("Eagles 39, Cowboys 38. The Eagles were 24% to win at kickoff, and their chance fell under 1% in the third quarter, down 31 to 10."). A game without one says how it was won (came back, upset, in overtime, outlasted, held, edged, routed); a plain win is the score alone; a tie adds "It ended in a tie."
- The deciding play: "The play that decided Eagles 39, Cowboys 38: a 59-yard field goal, with 0:07 left in the fourth quarter. The Eagles' chance to win went from 57% to 99%." (Q1 to Q3 say "in the second quarter", overtime "in overtime".)
- Game leaders: "Eagles 39, Cowboys 38. The leaders: Joe Milton III, 331 passing yards and 3 TDs; …"
- The Instagram caption tags both teams.

**Built:** `DBD_Share` gains a game kind, `game-{id}` (`game_subject`, `game_leaders`, `game_items`, `draw_game`), from `DBD_RecapYT::share_game()` (the video's own game scene and play scene, so the graphic can't disagree with the video) and the box score. The field is drawn in GD with the canvas's new `path`, `quad`, `ring` and `turned`. Card keys `share-game-{id}-{final|play|leaders}-{look}`; post records `share-{season}-game-{id}-{which}`, one per network per graphic per game. The panel marks only the posted graphic as posted. Left out: upcoming games (Keys to the game covers them), automatic posting, headshots.

**Tests** (`view_harness.php share`): every game of the last complete week draws all three graphics at 1080 × 1350 in both looks; the deciding play is one of the video's and none of the video's raised the chance more; the texts; a tie gets only the final and the leaders; an upcoming game gets no Share game; a visitor gets nothing.

## §112 Post Instagram through Buffer (2.70.0; scoped 2026-12-11, `mockup-v87/`; all decided)

On 2026-12-11 Meta pulled our Meta app, DownxDown: every Instagram call answered "Application has been deleted", starting with that morning's 9:00 post. Gene took a free Buffer plan, made a personal API key and connected @down_by_down in Buffer as a Business account. Built as scoped in `mockup-v87/scope.md`.

**Only how an Instagram post leaves the site changes.** The schedule, Auto publish, Post now, Try again, every Share button, the graphics, the captions, the records and the failure email stay as they were. Threads, Bluesky and X keep posting directly.

**The settings (Share pack, Instagram):** "Send posts through" Meta app or Buffer; a Buffer API key, checked when saved and never shown again, from which the plugin finds the Buffer account's Instagram channel (the one named like our account, else the first; a personal profile is refused, since Buffer only sends reminders for those); the date the key runs out, a year from the day it's pasted and editable, warned about from 30 days before on the tab, the Overview and the Tuesday email. Buffer can be chosen in the same save as pasting the key; chosen without a connection, Instagram stays on the Meta app and the save says so.

**A post through Buffer:** each image (or the week's video) goes to Buffer by its public address (`uploads.buffer.com/uploads/url`), then one post is made on the Instagram channel to publish now (`createPost`, `mode: shareNow`, `schedulingType: automatic`, `metadata.instagram.type` post, carousel or reel, shared to the feed) and read back for its Instagram link (`externalLink`). The record keeps Buffer's post id (`bpost`) and uploads (`bassets`), so a lost answer is never posted twice: a retry asks Buffer about the post first (sent takes its link; sending or scheduled waits two minutes; error makes a new one from a fresh upload), and an upload still processing is asked about later rather than sent again. A carousel Buffer won't take goes out as its first slide alone with the full caption, and the record says so. Captions are cut to Buffer's Instagram limit (2,196, line breaks counting 2). The week list says "posted through Buffer".

**Built:** `DBD_Buffer` (class-dbd-buffer.php: `gql`, `connect`, `save`, `reminder`, `upload`, `assets`, `create`, `read`, `fit`), `DBD_Instagram::buffer()`, `meta_connected()`, `via_buffer()` and the route in `publish()` and `share()`; option `dbd_buf_conn`; `dbd_ig_set['via']`.

**Tests** (`view_harness.php buffer`): connecting (a refused key, no Instagram channel, a personal profile, the right channel), the route switch, a daily post, the carousel and its single-slide fallback, the Reel, a post still sending, a lost answer, a failed post, uploads processing, lost or unfetchable, a share button's post, the key's date and reminders (tab, Overview, email), a refused key, the caption limit, back to Meta and Disconnect.
