"""Build the Down by Down data files from nflverse.

Usage:
  python3 build_data.py <pbp.csv.gz|-> <roster.csv> <games.csv> <teams.csv> <out_data_dir> [week]

  Optional player-layer inputs come from environment variables (each skipped when unset or missing):
    DBD_STATS  stats_player_week_{season}.csv     DBD_SNAPS  snap_counts_{season}.csv
    DBD_PFR    advstats_week_rec_{season}.csv     DBD_INJ    injuries_{season}.csv
    DBD_DEPTH  depth_charts_{season}.csv          DBD_FTN    ftn_charting_{season}.csv
    DBD_PFRD   advstats_week_def_{season}.csv (the defensive half, SCOPE §39)

  pbp may be "-" (or a missing file) before Week 1, when nflverse has no play-by-play for the
  season yet. The build then writes teams.json and schedule.json and an empty metrics.json so the
  site can show the Week 1 slate.

  week is optional. When omitted it is derived from the schedule: the first week of the season
  with at least one unplayed game, or the last week once everything is final.

Writes:
  teams.json      {ABBR: {name, nick, conf, div, c1, c2, logo, logo_sq}}  (logo = ESPN 500px PNG, logo_sq = nflverse squared)
  plays/{ABBR}.json  {season, team, byes, games:[...], keys:[...], plays:[[...]]}  (pid = ball handler's gsis_id; FTN flags when available)
  players/{ABBR}.json  roster rows for QB/RB/FB/WR/TE with weekly stat lines, snap share, PFR extras, injury line, depth slot, grades, fp (playstyle traits),
                       ep (EPA split, success, ANY/A, depth-by-direction grid), trk (hero tile ranks), injw (report designation per week)
  players/index.json   one row per player league-wide for the Players index and search
  players/kickers.json  every kicker (SCOPE §47): season line, ranges against the league curve, every try, game rows with conditions, kickoffs,
                       fantasy, career, ranks (trk); the qualifying pool (dist) behind every percentile. Kickers also join index.json, fantasy.json, box kk
  career/k{year}.json  each finished season's kicking lines, built once (tools/kick_curve.py fits the curve, tools/kick_career.py the files)
  players/mini.json    id -> name, team, position, number, photo id, for the hub's My team card
  career/{year}.json  season totals for every player, one file per finished season (built once, kept)
  players/career/{ABBR}.json  each rostered player's season rows, oldest first, this season last
  players/movers.json  who moved in the last full week: snap share, target share and EPA against his own season, new faces
  players/league.json  per position group: qualifier, n, sorted metric lists (the pool behind the percentile grades), week + game quartiles (trend yardsticks);
                       grid: the league's share and EPA per depth-by-direction cell, for throws and for targets
  metrics.json    offense/defense metrics per team, league averages, ranks, through_week
  schedule.json   {season, current_week, weeks: {"1": [games], ...}} with status per game
  wp/w{N}.json    win probability for each final game that week: regulation series, overtime scores, top swings, turning point, low point (SCOPE §30)
  lineups.json    each team's starters from its latest depth chart, offense, defense and special teams, with jerseys and defenders' season lines (SCOPE §32)
  box/w{N}.json   each final game's box score: offense lines with snap share, defense sacks and interceptions, kicking (SCOPE §32)
  series.json     every scheduled pair's series since 1999 and every team's record broken down (SCOPE §33)
  players/leaders.json  every Scorecard metric and Playstyle trait by group above a usage floor, and the fantasy boards (SCOPE §37)
  defense/{TEAM}.json, defense/league.json, plays/def/{TEAM}.json  the defensive half (SCOPE §39)
  fan/w{N}.json   the weekly fantasy page for the coming week (SCOPE §78): usage risers and fallers, red zone, matchups, byes; frozen at the week's first kickoff (tools/build_fan.py)
  fantasy.json    points allowed by each defense to QB/RB/WR/TE in standard, half and PPR, with ranks, the starter line and boom/bust lines (SCOPE §34);
                  player files gain fan (per-format totals, range, booms, busts, ranks), index rows fp/fr/fpos
  manifest.json   {season, week, through_week, built_at, files: {path: sha1}}

Runs nightly in GitHub Actions during the season; the WordPress plugin pulls what changed.
"""
import pandas as pd, json, math, sys, os, hashlib, datetime, bisect, time

pbp_path, roster_path, games_path, teams_path, out = sys.argv[1:6]
week_arg = int(sys.argv[6]) if len(sys.argv) > 6 else None
os.makedirs(os.path.join(out, 'plays'), exist_ok=True)
os.makedirs(os.path.join(out, 'players'), exist_ok=True)
env = lambda k: (os.environ.get(k) or None) if os.environ.get(k) and os.path.exists(os.environ.get(k)) else None

# a pandas cell as plain JSON: NaN to None, numpy scalars to Python, whole floats to int (defined before the teams step uses it)
def c(x):
    if isinstance(x, float) and math.isnan(x): return None
    if hasattr(x, 'item'): x = x.item()
    if isinstance(x, float) and x.is_integer(): return int(x)
    return x

# ---------------------------------------------------------------- inputs
have_pbp = pbp_path != '-' and os.path.exists(pbp_path)
df = pd.read_csv(pbp_path, low_memory=False) if have_pbp else pd.DataFrame()
if have_pbp and df.empty:
    have_pbp = False

sched_all = pd.read_csv(games_path)
season = int(df.season.max()) if have_pbp else int(sched_all.season.max())
sched = sched_all[sched_all.season == season].copy()

# current week: first week with an unplayed game, else the last week
unplayed = sched[sched.home_score.isna()]
if week_arg:
    week = week_arg
elif len(unplayed):
    week = int(unplayed.week.min())
else:
    week = int(sched.week.max())
through_week = int(df[df.home_score.notna()].week.max()) if have_pbp else 0

_r = pd.read_csv(roster_path, low_memory=False).dropna(subset=['gsis_id'])
pos = dict(zip(_r.gsis_id, _r.position))

# FTN charting flags keyed by (game_id, play_id); empty when the file is not there
ftn = {}
if have_pbp and env('DBD_FTN'):
    _f = pd.read_csv(env('DBD_FTN'), low_memory=False)
    for x in _f.itertuples():
        ftn[(x.nflverse_game_id, int(x.nflverse_play_id))] = [int(x.is_play_action == 1), int(x.is_screen_pass == 1), int(x.is_rpo == 1), int(x.is_motion == 1), int(x.n_blitzers > 0), int(x.is_contested_ball == 1), int(x.is_drop == 1)]

teams = pd.read_csv(teams_path)
active = set(sched.home_team) | set(sched.away_team)
teams = teams[teams.team_abbr.isin(active)]
T = {r.team_abbr: dict(name=r.team_name, nick=r.team_nick, conf=r.team_conf, div=r.team_division,
                       c1=r.team_color, c2=r.team_color2, logo=c(getattr(r, 'team_logo_espn', None)), logo_sq=c(str(getattr(r, 'team_logo_squared', '') or '').replace('https://github.com/nflverse/nflverse-pbp/raw/master/', 'https://raw.githubusercontent.com/nflverse/nflverse-pbp/master/')) or None) for r in teams.itertuples()}
# optical logo scale (1.4.1): ESPN's logo files carry uneven margins (the Chargers bolt fills 38% of its image, the
# Raiders shield 85%), so the same box makes them look different sizes. Measure the artwork's alpha bounding box and
# scale toward a common area, never letting the longer side pass 1.35x the box (wordmarks such as the Jets' need the width). Skipped quietly without Pillow or a network.
try:
    from PIL import Image
    import io as _io, urllib.request as _ur
    for _a, _t in T.items():
        if not _t.get('logo'): continue
        try:
            _im = Image.open(_io.BytesIO(_ur.urlopen(_t['logo'], timeout=20).read())).convert('RGBA')
            _bb = _im.getchannel('A').point(lambda v: 255 if v > 20 else 0).getbbox()
            if not _bb: continue
            _fw = (_bb[2] - _bb[0]) / _im.width; _fh = (_bb[3] - _bb[1]) / _im.height
            _s = min((0.6 / max(_fw * _fh, 0.05)) ** 0.5, 1.35 / max(_fw, _fh))
            _t['logo_s'] = round(max(0.7, min(1.5, _s)), 2)
        except Exception as _e:
            print('logo scale: skipped', _a, repr(_e)[:80])
except ImportError:
    print('logo scale: Pillow not installed; logos keep their natural size')
json.dump(T, open(f'{out}/teams.json', 'w'), separators=(',', ':'))




# ---------------------------------------------------------------- per-team plays
keys = ['g', 'q', 't', 'dn', 'togo', 'yl', 'pt', 'k', 'yds', 'epa', 'succ', 'air', 'yac', 'loc', 'len', 'gap', 'sg', 'td', 'fd', 'drv', 'sd', 'pl', 'desc', 'pos', 'pid', 'qb', 'pa', 'scr', 'rpo', 'mot', 'blz', 'cont', 'drop']
team_plays = {}
for t in T:
    gl, rows = [], []
    if have_pbp:
        for gid, g in df[(df.home_team == t) | (df.away_team == t)].groupby('game_id'):
            last = g.iloc[-1]; home = last.home_team == t
            gl.append(dict(id=gid, week=int(last.week), opp=last.away_team if home else last.home_team, home=bool(home),
                           pf=int(last.total_home_score if home else last.total_away_score),
                           pa=int(last.total_away_score if home else last.total_home_score)))
        v = df[(df.posteam == t) & (df.play_type.isin(['pass', 'run']))]
        for _, r in v.iterrows():
            kind = 'run'
            if r.play_type == 'pass':
                kind = 'sack' if r.sack == 1 else ('scramble' if r.qb_scramble == 1 else ('int' if r.interception == 1 else ('comp' if r.complete_pass == 1 else 'inc')))
            elif r.qb_scramble == 1:
                kind = 'scramble'
            pl = r.receiver_player_name if r.play_type == 'pass' and kind not in ('sack', 'scramble') else (r.rusher_player_name if isinstance(r.rusher_player_name, str) else r.passer_player_name)
            pid = r.receiver_player_id if r.play_type == 'pass' and kind not in ('sack', 'scramble') else (r.rusher_player_id if isinstance(r.rusher_player_id, str) else r.passer_player_id)
            ppos = pos.get(pid) if isinstance(pid, str) else None
            fl = ftn.get((r.game_id, int(r.play_id)), [None] * 7)
            rows.append([c(x) for x in [r.game_id, int(r.qtr), r.time, r.down, r.ydstogo, r.yardline_100, r.play_type, kind, r.yards_gained,
                                        round(r.epa, 3) if not math.isnan(r.epa) else None, r.success, r.air_yards, r.yards_after_catch,
                                        r.pass_location if r.play_type == 'pass' else r.run_location, r.pass_length, r.run_gap, int(r.shotgun),
                                        r.touchdown, r.first_down, r.drive, r.score_differential, pl, r.desc, ppos, pid if isinstance(pid, str) else None,
                                        r.passer_player_id if isinstance(r.passer_player_id, str) else None] + fl])
    played_weeks = {x['week'] for x in gl}
    # weeks before the current one with no game: a team that has not played yet this week is not on bye
    byes = sorted(set(range(1, week)) - played_weeks)
    team_plays[t] = [dict(zip(keys, r)) for r in rows]
    json.dump(dict(season=season, team=t, byes=byes, games=sorted(gl, key=lambda x: x['week']), keys=keys, plays=rows),
              open(f'{out}/plays/{t}.json', 'w'), separators=(',', ':'))

# ---------------------------------------------------------------- team metrics (offense and defense)
def clean(o):
    if isinstance(o, dict): return {k: clean(v) for k, v in o.items()}
    if isinstance(o, float): return None if o != o else round(o, 4)
    return o

if have_pbp:
    d = df[df.play_type.isin(['pass', 'run']) & df.epa.notna() & df.down.notna()].copy()
    d['rpos'] = d.receiver_player_id.map(lambda x: pos.get(x) if isinstance(x, str) else None)
    d['expl'] = ((d.play_type == 'pass') & (d.yards_gained >= 20)) | ((d.play_type == 'run') & (d.yards_gained >= 10))

    def metrics(x, per_team=1):
        p = x[x.play_type == 'pass']; ru = x[(x.play_type == 'run') & (x.qb_scramble != 1)]
        tg = p[p.receiver_player_id.notna()]; third = x[x.down == 3]; g = x.game_id.nunique() * per_team
        m = dict(epa=x.epa.mean(), sr=x.success.mean(), ypp=x.yards_gained.mean(), expl=x.expl.mean(), pass_epa=p.epa.mean(),
                 run_epa=ru.epa.mean(), ypc=ru.yards_gained.mean(), sack=p.sack.mean(),
                 third=(third.first_down.fillna(0) + third.touchdown.fillna(0)).clip(0, 1).mean(), passrate=(x.play_type == 'pass').mean())
        rz = list(x[x.yardline_100 <= 20].groupby(['game_id', 'drive']).groups.keys())
        tds = set(x[x.touchdown == 1].groupby(['game_id', 'drive']).groups.keys())
        m['rz_td'] = sum(k in tds for k in rz) / len(rz) if rz else None
        for P in ['WR', 'TE', 'RB']:
            t = tg[tg.rpos == P]; m[f'{P}_tgt_pg'] = len(t) / g if g else None; m[f'{P}_yds_pg'] = t.yards_gained.sum() / g if g else None; m[f'{P}_epa'] = t.epa.mean()
        m['zones'] = {f'{L}_{loc}': dict(n=int(len(z := p[(p.pass_length == L) & (p.pass_location == loc)])), share=len(z) / max(1, p.pass_length.notna().sum()), epa=z.epa.mean())
                      for L in ['short', 'deep'] for loc in ['left', 'middle', 'right']}
        m['runs'] = {loc: dict(n=int(len(z := ru[ru.run_location == loc])), ypc=z.yards_gained.mean(), epa=z.epa.mean()) for loc in ['left', 'middle', 'right']}
        m['games'] = x.game_id.nunique()
        return m

    off = {t: metrics(g) for t, g in d.groupby('posteam')}; dfn = {t: metrics(g) for t, g in d.groupby('defteam')}; lg = metrics(d, 2)

    # league pass rates by situation: the reference lines on the explorer's Tendencies tab
    def prate(x):
        return float((x.play_type == 'pass').mean()) if len(x) else None
    buckets = {
        '1st & 10+': (d.down == 1) & (d.ydstogo >= 10), '1st & short': (d.down == 1) & (d.ydstogo < 10),
        '2nd & 7+': (d.down == 2) & (d.ydstogo >= 7), '2nd & 3-6': (d.down == 2) & (d.ydstogo >= 3) & (d.ydstogo < 7), '2nd & 1-2': (d.down == 2) & (d.ydstogo < 3),
        '3rd & 7+': (d.down == 3) & (d.ydstogo >= 7), '3rd & 3-6': (d.down == 3) & (d.ydstogo >= 3) & (d.ydstogo < 7), '3rd & 1-2': (d.down == 3) & (d.ydstogo < 3), '4th down': d.down == 4,
    }
    lg['tend'] = {
        'passrate': prate(d),
        'dd': {k: prate(d[m]) for k, m in buckets.items()},
        'sg': {str(dn): {'1': prate(d[(d.down == dn) & (d.shotgun == 1)]), '0': prate(d[(d.down == dn) & (d.shotgun == 0)])} for dn in (1, 2, 3, 4)},
        'state': {st: {str(q): prate(d[m & (d.qtr == q)]) for q in (1, 2, 3, 4)} for st, m in (('lead', d.score_differential > 0), ('tied', d.score_differential == 0), ('trail', d.score_differential < 0))},
    }
    flat = [k for k, v in lg.items() if isinstance(v, (int, float)) and k not in ('games',)]
    ranks = {'off': {}, 'def': {}}
    for k in flat:
        hb = k != 'sack'
        for side, tab, rev in (('off', off, hb), ('def', dfn, not hb)):
            vals = sorted(((v[k], t) for t, v in tab.items() if v.get(k) is not None and v[k] == v[k]), reverse=rev)
            for i, (_, t) in enumerate(vals): ranks[side].setdefault(t, {})[k] = i + 1
    json.dump(clean(dict(season=season, off=off, defense=dfn, league=lg, rank=ranks, through_week=through_week)), open(f'{out}/metrics.json', 'w'), separators=(',', ':'))
else:
    json.dump(dict(season=season, off={}, defense={}, league={}, rank={'off': {}, 'def': {}}, through_week=0), open(f'{out}/metrics.json', 'w'))


# ---------------------------------------------------------------- player layer: players/{TEAM}.json + players/index.json
def _num(v, d=0):
    try:
        f = float(v); return d if f != f else f
    except (TypeError, ValueError):
        return d

def _age(b):
    try:
        y, m, dd = map(int, str(b)[:10].split('-')); t = datetime.date.today(); return t.year - y - ((t.month, t.day) < (m, dd))
    except Exception:
        return None

def _ht(h):
    try:
        h = int(float(h)); return f"{h // 12}'{h % 12}\""
    except Exception:
        return None

def _draft(r):
    # the round comes from nflverse's draft picks (SCOPE §62); rosters carry only the overall pick, and rounds vary in length so we do not guess one
    d_ = DP.get(r.gsis_id) if 'DP' in globals() else None
    if d_ is not None: return f"Round {int(d_['round'])}, pick {int(d_['pick'])} ({int(d_['season'])})"
    try:
        n = int(float(r.draft_number)); return f"Pick {n} overall ({c(r.entry_year)})"
    except Exception:
        return f"Undrafted ({c(r.entry_year)})" if c(r.entry_year) else 'Undrafted'

SKILL = ('QB', 'RB', 'FB', 'WR', 'TE')
WEEK_FIELDS = ['week', 'team', 'opponent_team', 'targets', 'receptions', 'receiving_yards', 'receiving_tds', 'receiving_air_yards', 'receiving_yards_after_catch', 'receiving_epa', 'receiving_first_downs', 'target_share', 'air_yards_share', 'wopr',
               'carries', 'rushing_yards', 'rushing_tds', 'rushing_epa', 'rushing_first_downs', 'attempts', 'completions', 'passing_yards', 'passing_tds', 'passing_interceptions', 'passing_epa', 'passing_cpoe', 'sacks_suffered', 'passing_air_yards', 'passing_first_downs', 'receiving_20', 'rushing_10', 'fantasy_points', 'fantasy_points_ppr']
_rw = _r[_r.position.isin(SKILL)].copy()
if 'week' in _rw.columns:
    # each team's own latest roster week: teams on bye have no rows for the current week and would vanish otherwise
    _rw = _rw[_rw.week == _rw.groupby('team').week.transform('max')]
    # a player traded from a bye team to one with a newer roster week would appear on both: keep his newest row only
    _rw = _rw.sort_values('week').drop_duplicates('gsis_id', keep='last')
stats = pd.read_csv(env('DBD_STATS'), low_memory=False) if env('DBD_STATS') else pd.DataFrame()
if len(stats) and 'season_type' in stats.columns: stats = stats[stats.season_type == 'REG']
# a build mid-Sunday can find games in the weekly stats that the play-by-play file doesn't have yet: keep only the games pbp has,
# so totals, game logs and fantasy agree with the plays (and the EPA split's parts add up to its totals)
if len(stats) and have_pbp and {'week', 'team'} <= set(stats.columns):
    _g = df[['week', 'home_team', 'away_team']].drop_duplicates()
    _have = set(zip(_g.week, _g.home_team)) | set(zip(_g.week, _g.away_team))
    _keep = [(w, t) in _have for w, t in zip(stats.week, stats.team)]
    if not all(_keep): print('stats: dropped', len(_keep) - sum(_keep), 'player rows from games not yet in the play-by-play')
    stats = stats[_keep]
# the team-weeks the weekly stats have published. nflverse's weekly file can also trail play-by-play by a day: the EPA split's parts
# and the snap-only zero-point weeks use only these games, so a game the stats haven't caught up on is not half-counted
ST_TW = set(zip(stats.week.astype(int), stats.team)) if len(stats) and {'week', 'team'} <= set(stats.columns) else None
snaps = pd.read_csv(env('DBD_SNAPS'), low_memory=False) if env('DBD_SNAPS') else pd.DataFrame()
if len(snaps) and have_pbp and {'week', 'team'} <= set(snaps.columns):
    _g = df[['week', 'home_team', 'away_team']].drop_duplicates()
    _have = set(zip(_g.week, _g.home_team)) | set(zip(_g.week, _g.away_team))
    snaps = snaps[[(w, t) in _have for w, t in zip(snaps.week, snaps.team)]]
# snap counts can land before the weekly stats too. Hold them back until the team's stat lines are out, as the zero-point weeks
# are, so a game whose stats are pending never reads as a zero line where he played without touching the ball.
# Offensive player lines only: defense keeps the full counts (snaps_all)
snaps_all = snaps  # the defense build reads every posted snap count: its shares divide by every final game
if len(snaps) and ST_TW is not None and {'week', 'team'} <= set(snaps.columns):
    _n = len(snaps); snaps = snaps[[(int(w), t) in ST_TW for w, t in zip(snaps.week, snaps.team)]]
    if len(snaps) < _n: print('snaps: held back', _n - len(snaps), 'rows from games the weekly stats have not posted yet')
pfr = pd.read_csv(env('DBD_PFR'), low_memory=False) if env('DBD_PFR') else pd.DataFrame()
inj = pd.read_csv(env('DBD_INJ'), low_memory=False) if env('DBD_INJ') else pd.DataFrame()
depth = pd.read_csv(env('DBD_DEPTH'), low_memory=False, usecols=['dt', 'team', 'gsis_id', 'pos_grp', 'pos_abb', 'pos_rank']) if env('DBD_DEPTH') else pd.DataFrame()
if len(depth): depth = depth[depth.pos_abb.isin(SKILL + ('PK',))]  # the kicker's slot too (SCOPE §47); skill lookups go by id
# every week's report designation per player (SCOPE §29): the game log's did-not-play rows say "Out · hamstring" for that week
injw_all = {}
if len(inj) and 'gsis_id' in inj.columns and 'report_status' in inj.columns:
    for w in inj[inj.report_status.notna()].itertuples():
        if isinstance(w.gsis_id, str):
            injw_all.setdefault(w.gsis_id, {})[str(int(w.week))] = [c(w.report_status), c(getattr(w, 'report_primary_injury', None))]
# ---------------------------------------------------------------- before the NFL (SCOPE §62): the draft, the combine, Wikipedia
# nflverse draft_picks (1980 on, keyed by gsis_id) and combine (2000 on, keyed by PFR id). Combine percentiles are against every player at
# the same position tested since 2000 (WR and TE apart, as in §38); timed drills count faster as better. Wikipedia: one Wikidata query maps
# PFR ids to English articles, and each article's summary is cached in tools/cache/wiki.json (outside data/, so the site never syncs it)
# and refetched after 30 days. A failed network call leaves the player without the Wikipedia part; nothing else depends on it.
DRAFT = pd.read_csv(env('DBD_DRAFT'), low_memory=False) if env('DBD_DRAFT') else pd.DataFrame()
COMB = pd.read_csv(env('DBD_COMBINE'), low_memory=False) if env('DBD_COMBINE') else pd.DataFrame()
DP = {}
if len(DRAFT) and 'gsis_id' in DRAFT.columns:
    for d_ in DRAFT[DRAFT.gsis_id.notna()].itertuples(): DP[d_.gsis_id] = d_._asdict()
CB_GRP = lambda pos: {'FB': 'RB', 'HB': 'RB'}.get(str(pos), str(pos))
CB_DRILLS = ('ht', 'wt', 'forty', 'bench', 'vertical', 'broad_jump', 'cone', 'shuttle'); CB_LOW = ('forty', 'cone', 'shuttle'); CB_ATH = CB_DRILLS[2:]
def _inches(h):
    try: f_, i_ = str(h).split('-'); return int(f_) * 12 + int(i_)
    except Exception: return None
def _cbv(row, k):
    if k == 'ht': return _inches(row.get('ht'))
    v = row.get(k)
    try: v = float(v)
    except Exception: return None
    return None if math.isnan(v) else v
CB_BY_PFR, CB_BY_NAME, CB_POOL = {}, {}, {}
if len(COMB):
    for row in COMB.to_dict('records'):
        if isinstance(row.get('pfr_id'), str) and row['pfr_id']: CB_BY_PFR[row['pfr_id']] = row
        CB_BY_NAME.setdefault((str(row.get('player_name')), int(row['season']) if c(row.get('season')) else None), row)
        g_ = CB_GRP(row.get('pos'))
        for k in CB_DRILLS:
            v = _cbv(row, k)
            if v is not None: CB_POOL.setdefault((g_, k), []).append(v)
    for k_ in CB_POOL: CB_POOL[k_].sort()
def _pct(g_, k, v):
    pool = CB_POOL.get((g_, k)) or []
    if not pool: return None
    beat = len(pool) - bisect.bisect_right(pool, v) if k in CB_LOW else bisect.bisect_left(pool, v)
    return round(100 * beat / len(pool))
def _before_nfl(r, pfid):
    """The player's draft and combine record for the player page, or None."""
    if not len(DRAFT) and not len(COMB): return None  # no files this run (an archive build): no band, rather than a wrong one (Greptile, PR #110)
    out_ = {}
    d_ = DP.get(r.gsis_id)
    if d_ is not None:
        cls_ = DRAFT[(DRAFT.season == d_['season']) & (DRAFT.position == d_['position'])].sort_values('pick')
        ids_ = list(cls_.gsis_id); names_ = list(cls_.pfr_player_name)
        k_ = ids_.index(r.gsis_id) + 1 if r.gsis_id in ids_ else None
        out_['dr'] = dict(y=int(d_['season']), r=int(d_['round']), p=int(d_['pick']), t=c(d_['team']), sc=c(d_.get('college')), pos=c(d_['position']), k=k_, n=len(ids_),
                          b=[str(x) for x in names_[:k_ - 1]] if k_ and k_ <= 5 else None,
                          pb=int(_num(d_.get('probowls'))), ap=int(_num(d_.get('allpro'))), hof=bool(_num(d_.get('hof'))))
    else:
        ey_ = c(getattr(r, 'entry_year', None)); dn_ = _num(getattr(r, 'draft_number', None), None)
        if dn_: out_['dn'] = [int(dn_), int(ey_) if ey_ else None]  # drafted, but not in the draft file: the roster's overall pick
        elif ey_: out_['ud'] = int(ey_)  # undrafted only when the roster has no pick either, the year he came in
    cb_ = CB_BY_PFR.get(pfid) if pfid else None
    if cb_ is None and c(getattr(r, 'entry_year', None)): cb_ = CB_BY_NAME.get((str(r.full_name), int(c(r.entry_year))))
    if cb_ is None and len(COMB): out_['nc'] = 1  # the combine file has no row for him
    if cb_ is not None:
        g_ = CB_GRP(r.position); dr_ = []
        for k in CB_DRILLS:
            v = _cbv(cb_, k); dr_.append([k, v, _pct(g_, k, v) if v is not None else None])
        ath_ = [x[2] for x in dr_ if x[0] in CB_ATH and x[2] is not None]
        out_['cb'] = dict(y=int(cb_['season']), g=g_, d=dr_, sc=round(sum(ath_) / len(ath_)) if len(ath_) >= 2 else None, nr=len(ath_))
    return out_ or None
WIKI = {}
def _wiki(pfids):
    """PFR id -> [article title, description, opening paragraph] for the players on this build's rosters (cached, see above)."""
    path_ = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'cache', 'wiki.json')
    try: cache_ = json.load(open(path_))
    except Exception: cache_ = {}
    if os.environ.get('DBD_WIKI') != '1': return {k: v[:3] for k, v in cache_.items() if k in pfids and v and v[0]}
    import urllib.request, urllib.parse, urllib.error
    ua_ = {'User-Agent': 'DownByDown/2 (https://downbydown.com; https://github.com/genecrawford/downbydown) data build', 'Accept': 'application/json'}
    def get_(url_):
        with urllib.request.urlopen(urllib.request.Request(url_, headers=ua_), timeout=30) as f_: return json.load(f_)
    titles_ = {}
    try:
        q_ = 'SELECT ?id ?a WHERE { ?p wdt:P3561 ?id . ?a schema:about ?p ; schema:isPartOf <https://en.wikipedia.org/> }'
        for b_ in get_('https://query.wikidata.org/sparql?format=json&query=' + urllib.parse.quote(q_))['results']['bindings']:
            pid_ = b_['id']['value'].split('/')[-1]  # Wikidata writes "J/JeffJu00"
            titles_[pid_] = urllib.parse.unquote(b_['a']['value'].rsplit('/', 1)[-1]).replace('_', ' ')
    except Exception as e_:
        print('wikipedia: Wikidata query failed, using the cache:', e_)
    today_ = datetime.date.today().isoformat(); stale_ = (datetime.date.today() - datetime.timedelta(days=30)).isoformat(); fetched_ = 0
    for pid_ in sorted(pfids):
        t_ = titles_.get(pid_) or (cache_.get(pid_) or [None])[0]
        if not t_: continue
        have_ = cache_.get(pid_)
        if have_ and have_[0].replace('_', ' ') == t_ and len(have_) > 3 and have_[3] >= stale_: continue
        if fetched_ >= 600: break  # spread a cold cache over a few nights; every attempt counts, failed or not (Greptile, PR #110)
        fetched_ += 1
        try:
            j_ = get_('https://en.wikipedia.org/api/rest_v1/page/summary/' + urllib.parse.quote(t_.replace(' ', '_'), safe=''))
            if j_.get('type') == 'standard': cache_[pid_] = [(j_.get('titles', {}).get('normalized') or t_).replace('_', ' '), j_.get('description') or '', (j_.get('extract') or '')[:900], today_]
        except urllib.error.HTTPError as e_:
            if e_.code == 429: print('wikipedia: rate limited after', fetched_, 'requests; the rest wait for the next build'); break
            print('wikipedia: summary failed for', pid_, e_)
        except Exception as e_:
            print('wikipedia: summary failed for', pid_, e_)
        time.sleep(0.25)  # well under Wikimedia's rate limit, after failures too
    os.makedirs(os.path.dirname(path_), exist_ok=True)
    json.dump(cache_, open(path_, 'w'), indent=0, sort_keys=True, ensure_ascii=False)
    print('wikipedia:', len(titles_), 'titles,', fetched_, 'requests,', len(cache_), 'cached')
    return {k: v[:3] for k, v in cache_.items() if k in pfids and v and v[0]}
WIKI = _wiki({x for x in _rw.pfr_id if isinstance(x, str) and x} if 'pfr_id' in _rw.columns else set())
print('before the NFL:', len(DP), 'draft picks,', len(CB_BY_PFR), 'combine rows,', len(WIKI), 'Wikipedia articles on these rosters')

index_rows = []
team_players = {}
for t in T:
    roster = _rw[_rw.team == t]
    in_t = inj[inj.team == t] if len(inj) else inj
    if len(in_t): in_t = in_t[in_t.week == in_t.week.max()]
    dp_t = depth[depth.team == t] if len(depth) else depth
    if len(dp_t): dp_t = dp_t[dp_t['dt'] == dp_t['dt'].max()]  # ['dt'], not .dt: pandas would read the datetime accessor
    out_players = []
    for r in roster.itertuples():
        fn = r.football_name if isinstance(getattr(r, 'football_name', None), str) and r.football_name else r.first_name
        p = dict(id=r.gsis_id, name=r.full_name, short=f"{str(fn)[:1]}.{r.last_name}", pos=r.position, num=c(r.jersey_number), age=_age(r.birth_date), ht=_ht(r.height), wt=c(r.weight),
                 col=c(r.college), exp=int(_num(r.years_exp)), draft=_draft(r), status=c(r.status),
                 photo=(r.headshot_url if isinstance(getattr(r, 'headshot_url', None), str) and r.headshot_url.startswith('https://') else None), weeks=[], snaps={}, snapteam={}, pfr={}, inj=None, depth=None)
        if len(stats):  # every week this season, whichever team he was on
            for w in stats[stats.player_id == r.gsis_id].sort_values('week').itertuples():
                p['weeks'].append({k: (getattr(w, k) if k in ('team', 'opponent_team') else round(_num(getattr(w, k, 0)), 4)) for k in WEEK_FIELDS if k in stats.columns})
        # snap counts and PFR extras key by PFR id; names collide (two Justin Jeffersons), so the name fallback
        # is limited to teams this player actually has stat lines for
        pfid = r.pfr_id if isinstance(getattr(r, 'pfr_id', None), str) and r.pfr_id else None
        bf_ = _before_nfl(r, pfid)
        if bf_ is not None: p['bf'] = bf_
        if pfid and pfid in WIKI: p['wk'] = WIKI[pfid]  # [title, description, opening paragraph] (SCOPE §62)
        teams_of = {t} | {w['team'] for w in p['weeks'] if w.get('team')}
        if len(snaps):
            sn_p = snaps[snaps.pfr_player_id == pfid] if pfid and 'pfr_player_id' in snaps.columns else snaps[(snaps.player == r.full_name) & snaps.team.isin(teams_of)]
            for w in sn_p.itertuples():
                p['snaps'][str(int(w.week))] = int(round(_num(w.offense_pct) * 100))
                if isinstance(w.team, str) and w.team != t: p['snapteam'][str(int(w.week))] = w.team  # a week played for another team (trade)
        if len(pfr):
            pf_p = pfr[pfr.pfr_player_id == pfid] if pfid and 'pfr_player_id' in pfr.columns else pfr[(pfr.pfr_player_name == r.full_name) & pfr.team.isin(teams_of)]
            for w in pf_p.itertuples():
                p['pfr'][str(int(w.week))] = dict(drop=int(_num(w.receiving_drop)), bt=int(_num(w.receiving_broken_tackles)), rbt=int(_num(w.rushing_broken_tackles)), rat=c(w.receiving_rat) if _num(w.receiving_rat, None) is not None else None)
        if len(in_t):
            m = in_t[in_t.gsis_id == r.gsis_id]
            if len(m):
                w = m.iloc[0]; p['inj'] = dict(week=int(w.week), status=c(w.report_status) or c(w.practice_status), what=c(w.report_primary_injury) or c(w.practice_primary_injury))
        if r.gsis_id in injw_all: p['injw'] = injw_all[r.gsis_id]
        if len(dp_t):
            m = dp_t[dp_t.gsis_id == r.gsis_id]
            if len(m):
                w = m.sort_values('pos_rank').iloc[0]; p['depth'] = dict(slot=w['pos_abb'], rank=int(_num(w['pos_rank'], 9)), grp=c(w['pos_grp']), date=str(w['dt'])[:10])
        if not p['weeks'] and not p['snaps']:
            continue
        out_players.append(p)
        ws = p['weeks']; S = lambda k: sum(_num(x.get(k)) for x in ws)
        sv = list(p['snaps'].values())
        index_rows.append(dict(id=p['id'], name=p['name'], team=t, pos=p['pos'], num=p['num'], col=p['col'], photo=p['photo'], snap=int(round(sum(sv) / len(sv))) if sv else 0,
                               tgt=int(S('targets')), rec=int(S('receptions')), car=int(S('carries')), att=int(S('attempts')),
                               yds=int(round(S('receiving_yards') + S('rushing_yards') + S('passing_yards'))), td=int(S('receiving_tds') + S('rushing_tds') + S('passing_tds')),
                               epa=round(S('receiving_epa') + S('rushing_epa') + S('passing_epa'), 1), g=len(ws),
                               st=(p['inj']['status'] if p['inj'] else None), what=(p['inj']['what'] if p['inj'] else None), slot=(f"{p['depth']['slot']}{p['depth']['rank']}" if p['depth'] else None)))
    out_players.sort(key=lambda p: -(sum(p['snaps'].values()) / len(p['snaps'])) if p['snaps'] else 0)
    team_players[t] = out_players
# ---- grades: season metrics per player, and the league pool per position group (SCOPE §15)
# Pools (SCOPE §38): wide receivers and tight ends grade in separate pools, the way fantasy leagues rank them. A player's
# grades carry both his kind (rec, rb, qb: which stats and labels apply) and his pool (wr, te, rb, qb: who he is ranked against).
GROUPS = {'QB': 'qb', 'RB': 'rb', 'FB': 'rb', 'WR': 'wr', 'TE': 'te'}
KIND = {'wr': 'rec', 'te': 'rec', 'rb': 'rb', 'qb': 'qb'}
MINQ = {'wr': 15, 'te': 15, 'rb': 30, 'qb': 50}; MINLABEL = {'wr': '15 targets', 'te': '15 targets', 'rb': '30 touches', 'qb': '50 attempts'}
LOW = {'wr': ['drop'], 'te': ['drop'], 'rb': [], 'qb': ['sack', 'intr']}

def grade(p):
    pool_ = GROUPS.get(p['pos'])
    if not pool_: return None
    grp = KIND[pool_]
    ws = p['weeks']; S = lambda k: sum(_num(x.get(k)) for x in ws)
    played = {int(x['week']) for x in ws} | {int(k) for k in p['snaps']}; g = max(1, len(played))
    tg, rc, ca, att, sk = S('targets'), S('receptions'), S('carries'), S('attempts'), S('sacks_suffered')
    drops = sum(int(x.get('drop') or 0) for x in p['pfr'].values()); bt = sum(int(x.get('bt') or 0) + int(x.get('rbt') or 0) for x in p['pfr'].values())
    d = lambda a, b: (a / b) if b else None
    if grp == 'rec':
        m = dict(tshare=d(S('target_share'), len(ws)), adot=d(S('receiving_air_yards'), tg), yacpc=d(S('receiving_yards_after_catch'), rc), catch=d(rc, tg), epat=d(S('receiving_epa'), tg),
                 fdpt=d(S('receiving_first_downs'), tg), drop=d(drops, tg), ypg=S('receiving_yards') / g); q = tg >= MINQ[pool_]
    elif grp == 'rb':
        tch = ca + tg
        m = dict(ypc=d(S('rushing_yards'), ca), repc=d(S('rushing_epa'), ca), epat=d(S('receiving_epa'), tg) if tg >= 5 else None, btpt=d(bt, tch), expl=d(S('rushing_10') + S('receiving_20'), tch),
                 tpg=tch / g, tgtshare=d(tg, tch), ypt=d(S('rushing_yards') + S('receiving_yards'), tch)); q = tch >= MINQ['rb']
    else:
        qbw = [x for x in ws if _num(x.get('attempts')) > 0]; db = att + sk
        m = dict(epadb=d(S('passing_epa'), db), cpoe=d(sum(_num(x.get('passing_cpoe')) for x in qbw), len(qbw)), sack=d(sk, db), ypa=d(S('passing_yards'), att), tdr=d(S('passing_tds'), att),
                 intr=d(S('passing_interceptions'), att), adot=d(S('passing_air_yards'), att), rushepa=S('rushing_epa') / g); q = att >= MINQ['qb']
    return dict(grp=grp, pool=pool_, q=bool(q), m={k: (round(v, 4) if v is not None else None) for k, v in m.items()})

dist = {g: {} for g in MINQ}; npool = {g: 0 for g in MINQ}; wkyds = {g: [] for g in MINQ}; wkm = {g: {} for g in MINQ}
# per-game trend metrics (SCOPE §21): usage, yards, efficiency, role. Counts take a zero for a snaps-only week; rates only count games with a target, touch or dropback.
def game_metrics(g, w):
    g = KIND.get(g, g)
    if g == 'rec':
        tg = _num(w.get('targets')); r = {'tgt': tg, 'yds': _num(w.get('receiving_yards'))}
        if tg: r['epat'] = _num(w.get('receiving_epa')) / tg; r['adot'] = _num(w.get('receiving_air_yards')) / tg
    elif g == 'rb':
        tch = _num(w.get('carries')) + _num(w.get('targets')); r = {'tch': tch, 'yds': _num(w.get('rushing_yards')) + _num(w.get('receiving_yards')), 'tgt': _num(w.get('targets'))}
        if tch: r['epatch'] = (_num(w.get('rushing_epa')) + _num(w.get('receiving_epa'))) / tch
    else:
        db = _num(w.get('attempts')) + _num(w.get('sacks_suffered')); r = {'db': db, 'yds': _num(w.get('passing_yards'))}
        if db: r['epadb'] = _num(w.get('passing_epa')) / db
        if _num(w.get('attempts')): r['cpoe'] = _num(w.get('passing_cpoe'))
    return r
GAME_COUNTS = {'rec': ['tgt', 'yds'], 'rb': ['tch', 'yds', 'tgt'], 'qb': ['db', 'yds']}
YDS = {'rec': ('receiving_yards',), 'rb': ('rushing_yards', 'receiving_yards'), 'qb': ('passing_yards',)}
for _pl in ('wr', 'te'): GAME_COUNTS[_pl] = GAME_COUNTS['rec']; YDS[_pl] = YDS['rec']
# ---- playstyle fingerprint (SCOPE §23): eight usage traits per group as shares of a player's own plays, plus the league pool per trait
FP_BLITZ_MIN = 10
def fp_for(plays, posmap):
    """{player id: (group, traits)} for every rostered player with a target, carry or dropback in a team's play rows. The group is his roster position, so a receiver's trick-play pass does not make him a quarterback."""
    T = [q for q in plays if q['k'] in ('comp', 'inc', 'int') and q['pid']]
    R = [q for q in plays if q['k'] == 'run' and q['pid']]
    qbids = {q['qb'] for q in plays if q['qb'] and posmap.get(q['qb']) == 'QB'}
    D = [dict(q, _qb=(q['pid'] if q['k'] == 'scramble' else q['qb'])) for q in plays if (q['qb'] and q['k'] in ('comp', 'inc', 'int', 'sack')) or (q['k'] == 'scramble' and q['pid'] in qbids)]
    U = T + R
    share = lambda mine, team: (len(mine) / len(team)) if team else None
    def rate(mine, f, den=None):
        d = [q for q in mine if den is None or den(q)]
        return (sum(1 for q in d if f(q)) / len(d)) if d else None
    out = {}
    for pid in {q['pid'] for q in U} | qbids:
        g = GROUPS.get(posmap.get(pid))
        if not g: continue
        if KIND[g] == 'rec':
            m = [q for q in T if q['pid'] == pid]; comps = [q for q in m if q['k'] == 'comp']
            yds = sum(q['yds'] or 0 for q in comps); yac = sum(q['yac'] or 0 for q in comps)
            fp = dict(n=len(m), share=share(m, T), deep=rate(m, lambda q: q['air'] >= 20, lambda q: q['air'] is not None), scr=rate(m, lambda q: q['scr'] == 1), mid=rate(m, lambda q: q['loc'] == 'middle', lambda q: q['loc']),
                      yacs=(yac / yds) if yds > 0 else None, d3=share([q for q in m if q['dn'] == 3], [q for q in T if q['dn'] == 3]), rzs=share([q for q in m if q['yl'] is not None and q['yl'] <= 20], [q for q in T if q['yl'] is not None and q['yl'] <= 20]),
                      mot=rate(m, lambda q: q['mot'] == 1), pa=rate(m, lambda q: q['pa'] == 1))
        elif g == 'rb':
            m = [q for q in U if q['pid'] == pid]; r = [q for q in m if q['k'] == 'run']; tg = [q for q in m if q['k'] != 'run']
            fp = dict(n=len(m), share=share(m, U), ins=rate(r, lambda q: q['gap'] in ('guard', 'tackle')), sg=rate(r, lambda q: q['sg'] == 1), recs=(len(tg) / len(m)) if m else None,
                      d3=share([q for q in m if q['dn'] == 3], [q for q in U if q['dn'] == 3]), rzs=share([q for q in m if q['yl'] is not None and q['yl'] <= 20], [q for q in U if q['yl'] is not None and q['yl'] <= 20]),
                      shorty=share([q for q in m if q['togo'] is not None and q['togo'] <= 2], [q for q in U if q['togo'] is not None and q['togo'] <= 2]), rpo=rate(r, lambda q: q['rpo'] == 1), mot=rate(m, lambda q: q['mot'] == 1))
        else:
            m = [q for q in D if q['_qb'] == pid]; a = [q for q in m if q['k'] in ('comp', 'inc', 'int')]
            bz = [q for q in m if q['blz'] == 1]; nb = [q for q in m if q['blz'] != 1]
            e = lambda l: (sum(q['epa'] or 0 for q in l) / len(l)) if l else None
            fp = dict(n=len(a), share=share(m, D), deep=rate(a, lambda q: q['air'] >= 20, lambda q: q['air'] is not None), mid=rate(a, lambda q: q['loc'] == 'middle', lambda q: q['loc']), pa=rate(a, lambda q: q['pa'] == 1), rpo=rate(m, lambda q: q['rpo'] == 1),
                      scram=rate(m, lambda q: q['k'] == 'scramble'), sg=rate(m, lambda q: q['sg'] == 1), blz=(e(bz) - e(nb)) if len(bz) >= FP_BLITZ_MIN and nb else None, mot=rate(m, lambda q: q['mot'] == 1))
        out[pid] = (g, {k: (round(v, 4) if isinstance(v, float) else v) for k, v in fp.items()})
    return out
fpdist = {g: {} for g in MINQ}; fp_cache = {}
for t, pl in team_players.items():
    fpt = fp_cache.setdefault(t, fp_for(team_plays.get(t, []), {x['id']: x['pos'] for x in pl}))
    for p in pl:
        gr = grade(p); p['grades'] = gr
        fpe = fpt.get(p['id']); p['fp'] = fpe[1] if fpe else None
        if gr and gr['q'] and fpe and fpe[0] == gr['pool']:
            for k, v in fpe[1].items():
                if k not in ('n', 'share') and v is not None: fpdist[gr['pool']].setdefault(k, []).append(v)
        if gr and gr['q']:
            npool[gr['pool']] += 1
            for k, v in gr['m'].items():
                if v is not None: dist[gr['pool']].setdefault(k, []).append(v)
            # the pool's game weeks, the yardstick for a boom or a dud: every week he played, a snaps-only week counting as zero
            statwk = {int(w['week']) for w in p['weeks']}
            for w in p['weeks']:
                wkyds[gr['pool']].append(sum(_num(w.get(k)) for k in YDS[gr['pool']]))
                for k, v in game_metrics(gr['pool'], w).items(): wkm[gr['pool']].setdefault(k, []).append(v)
            for wk in p['snaps']:
                if int(wk) not in statwk:
                    wkyds[gr['pool']].append(0.0)
                    for k in GAME_COUNTS[gr['pool']]: wkm[gr['pool']].setdefault(k, []).append(0.0)
for g in dist:
    for k in dist[g]: dist[g][k].sort()
for g in fpdist:
    for k in fpdist[g]: fpdist[g][k].sort()
# ---- where the EPA comes from, depth by direction, success rate, ANY/A and tile ranks (SCOPE §29)
# Every regular-season dropback, target and run is split by what happened. Completions divide at the catch with nflverse's
# air EPA; a quarterback's side uses his credited EPA (qb_epa), so his passing parts add up to the weekly passing EPA the
# tiles show. Parts come from play-by-play and section totals from the weekly lines; the gap is the section's "other".
from collections import defaultdict
def _cell(air, loc):
    if air is None or loc not in ('left', 'middle', 'right'): return None
    return ('behind' if air < 0 else ('short' if air < 10 else ('inter' if air < 20 else 'deep'))) + '-' + loc
_fv = lambda x: None if x is None or (isinstance(x, float) and math.isnan(x)) else float(x)
EPQ = defaultdict(lambda: defaultdict(float)); EPR = defaultdict(lambda: defaultdict(float)); EPU = defaultdict(lambda: defaultdict(float))
GQ = defaultdict(lambda: defaultdict(lambda: [0, 0.0, 0])); GR = defaultdict(lambda: defaultdict(lambda: [0, 0.0, 0]))
LGQ = defaultdict(lambda: [0, 0.0]); LGR = defaultdict(lambda: [0, 0.0])
if have_pbp:
    _e = df[df.play_type.isin(['pass', 'run', 'qb_kneel', 'qb_spike'])]
    if 'season_type' in _e.columns: _e = _e[_e.season_type == 'REG']
    if ST_TW is not None: _e = _e[[(int(w), t) in ST_TW for w, t in zip(_e.week, _e.posteam)]]  # parts and totals cover the same games
    for r in _e.itertuples(index=False):
        e0 = _fv(r.epa) or 0.0; qe = _fv(getattr(r, 'qb_epa', None)); qe = e0 if qe is None else qe
        s0 = 1.0 if _fv(r.success) == 1 else 0.0; scr = _fv(r.qb_scramble) == 1
        if _fv(getattr(r, 'two_point_attempt', None)) == 1:  # the weekly EPA counts two-point tries; they get their own part and stay out of the rates
            if r.play_type == 'pass' and isinstance(r.passer_player_id, str):
                EPQ[r.passer_player_id]['two'] += qe
                if isinstance(r.receiver_player_id, str): EPR[r.receiver_player_id]['two'] += e0
            elif isinstance(r.rusher_player_id, str): EPU[r.rusher_player_id]['two'] += e0
            continue
        if r.play_type in ('pass', 'qb_spike') and not scr:
            pid = r.passer_player_id
            if not isinstance(pid, str): continue
            q = EPQ[pid]; q['db'] += 1; q['succ'] += s0
            if _fv(r.sack) == 1:
                q['sk'] += qe; q['nsk'] += 1; q['sky'] -= _fv(r.yards_gained) or 0; continue
            q['att'] += 1  # a spike is a pass attempt (ANY/A's denominator); its EPA sits with the incompletions
            if r.play_type == 'qb_spike':
                q['inc'] += qe; continue
            comp = _fv(r.complete_pass) == 1; cl = _cell(_fv(r.air_yards), r.pass_location if isinstance(r.pass_location, str) else None)
            if _fv(r.interception) == 1: q['int'] += qe; q['nint'] += 1
            elif comp:
                a = _fv(r.comp_air_epa) or 0.0; q['air'] += a; q['yac'] += qe - a
                q['yds'] += _fv(r.passing_yards) or 0; q['td'] += 1 if _fv(r.pass_touchdown) == 1 else 0
            else: q['inc'] += qe
            if cl:
                g = GQ[pid][cl]; g[0] += 1; g[1] += qe; g[2] += 1 if comp else 0; LGQ[cl][0] += 1; LGQ[cl][1] += qe
            tid = r.receiver_player_id
            if isinstance(tid, str):
                t = EPR[tid]; t['tg'] += 1; t['succ'] += s0
                if _fv(r.interception) == 1: t['int'] += e0
                elif comp: t['air'] += _fv(r.comp_air_epa) or 0.0; t['yac'] += _fv(r.comp_yac_epa) or 0.0
                else: t['inc'] += e0
                if cl:
                    g = GR[tid][cl]; g[0] += 1; g[1] += e0; g[2] += 1 if comp else 0; LGR[cl][0] += 1; LGR[cl][1] += e0
        else:
            pid = r.rusher_player_id
            if not isinstance(pid, str): continue
            u = EPU[pid]
            if scr:
                u['scr'] += e0; u['nscr'] += 1; EPQ[pid]['db'] += 1; EPQ[pid]['succ'] += s0
            else:
                u['run'] += e0; u['car'] += 1; u['succ'] += s0
def _lgrid(L):
    n = sum(v[0] for v in L.values())
    return {k: [round(v[0] / n, 4), round(v[1] / v[0], 3)] for k, v in L.items() if v[0]} if n else {}
lg_grid = dict(qb=_lgrid(LGQ), tgt=_lgrid(LGR))
def _grid(G):
    return {k: [v[0], round(v[1] / v[0], 3), v[2]] for k, v in G.items() if v[0]}
EP_PARTS = {'pass': ('air', 'yac', 'inc', 'int', 'sk'), 'rush': ('scr', 'run'), 'rec': ('air', 'yac', 'inc', 'int')}
EP_NOPC = ('two',)  # parts with no rate and no percentile
def ep_for(p, grp):
    """The player's split, or None when he has no plays in his role. Parts are [key, total, per play, percentile]; the percentile is filled once the pool is known."""
    ws = p['weeks']; S = lambda k: sum(_num(x.get(k)) for x in ws); pid = p['id']
    sec = []; d = lambda a, b: (a / b) if b else None
    if grp == 'qb':
        q = EPQ.get(pid)
        if not q or not q['db']: return None
        u = EPU.get(pid, {}); db = q['db']
        sec.append(['pass', S('passing_epa'), [[k, q[k], q[k] / db] for k in EP_PARTS['pass']] + ([['two', q['two'], None]] if q['two'] else [])])
        sec.append(['rush', S('rushing_epa'), [['scr', u.get('scr', 0.0), u.get('scr', 0.0) / db], ['run', u.get('run', 0.0), None]] + ([['two', u['two'], None]] if u.get('two') else [])])
        base = dict(u=int(db), sr=q['succ'] / db, any=d(q['yds'] + 20 * q['td'] - 45 * q['nint'] - q['sky'], q['att'] + q['nsk']), gr=_grid(GQ.get(pid, {})))
    elif KIND.get(grp, grp) == 'rec':
        t = EPR.get(pid)
        if not t or not t['tg']: return None
        sec.append(['rec', S('receiving_epa'), [[k, t[k], t[k] / t['tg']] for k in EP_PARTS['rec']] + ([['two', t['two'], None]] if t['two'] else [])])
        base = dict(u=int(t['tg']), sr=t['succ'] / t['tg'], gr=_grid(GR.get(pid, {})))
    else:
        u = EPU.get(pid, {}); t = EPR.get(pid, {}); car = u.get('car', 0); tg = t.get('tg', 0)
        if not car and not tg: return None
        sec.append(['rush', S('rushing_epa'), [['run', u.get('run', 0.0), d(u.get('run', 0.0), car)]] + ([['two', u['two'], None]] if u.get('two') else [])])
        if tg: sec.append(['rec', S('receiving_epa'), [[k, t.get(k, 0.0), t.get(k, 0.0) / tg] for k in EP_PARTS['rec']] + ([['two', t['two'], None]] if t.get('two') else [])])
        base = dict(u=int(car + tg), car=int(car), tg=int(tg), sr=(u.get('succ', 0.0) + t.get('succ', 0.0)) / (car + tg), gr=_grid(GR.get(pid, {})))
    out = []
    for k, tot, parts in sec:
        rp = [[pk, round(v, 3), (round(pr, 4) if pr is not None else None), None] for pk, v, pr in parts]
        out.append([k, round(tot, 3), round(tot - sum(x[1] for x in rp), 3), rp])
    base.update(sec=out, tot=round(sum(x[1] for x in out), 3))
    if base.get('any') is not None: base['any'] = round(base['any'], 3)
    base['sr'] = round(base['sr'], 4)
    return base
# the hero tiles' metrics, keyed as player.php names them; counting stats rank on season totals, as nfelo's do
TILE = {
    'rec': dict(tgt=lambda p, S, m: S('targets'), rec=lambda p, S, m: S('receptions'), yds=lambda p, S, m: S('receiving_yards'), td=lambda p, S, m: S('receiving_tds'),
                tsh=lambda p, S, m: m.get('tshare'), adot=lambda p, S, m: m.get('adot'), epat=lambda p, S, m: m.get('epat'), yac=lambda p, S, m: m.get('yacpc')),
    'rb': dict(car=lambda p, S, m: S('carries'), ruy=lambda p, S, m: S('rushing_yards'), rutd=lambda p, S, m: S('rushing_tds'), tgt=lambda p, S, m: S('targets'),
               tpg=lambda p, S, m: m.get('tpg'), epatch=lambda p, S, m: ((S('rushing_epa') + S('receiving_epa')) / (S('carries') + S('targets'))) if (S('carries') + S('targets')) else None,
               expl=lambda p, S, m: S('rushing_10') + S('receiving_20'), snap=lambda p, S, m: (sum(p['snaps'].values()) / len(p['snaps'])) if p['snaps'] else None),
    'qb': dict(att=lambda p, S, m: S('attempts'), cmp=lambda p, S, m: (S('completions') / S('attempts')) if S('attempts') else None, py=lambda p, S, m: S('passing_yards'),
               ptd=lambda p, S, m: S('passing_tds'), epadb=lambda p, S, m: m.get('epadb'), sack=lambda p, S, m: m.get('sack'), ruy=lambda p, S, m: S('rushing_yards'),
               any=lambda p, S, m: (p.get('ep') or {}).get('any')),
}
TILE['wr'] = TILE['te'] = TILE['rec']
TILE_LOW = {'sack'}
def _rank(vals, v, low=False):
    if v is None: return None
    better = sum(1 for x in vals if (x < v - 1e-9 if low else x > v + 1e-9)); ties = sum(1 for x in vals if abs(x - v) <= 1e-9)
    return [better + 1, 1 if ties > 1 else 0]
def _pc(vals, v):
    if v is None or not vals: return None
    below = sum(1 for x in vals if x < v - 1e-9); eq = sum(1 for x in vals if abs(x - v) <= 1e-9)
    return int(round(100 * (below + eq / 2) / len(vals)))
allp = [p for pl in team_players.values() for p in pl]
for p in allp:
    gr = p.get('grades'); p['ep'] = ep_for(p, gr['grp']) if gr and have_pbp else None
pool = {g: [p for p in allp if p.get('grades') and p['grades']['q'] and p['grades'].get('pool') == g] for g in MINQ}
for g, members in pool.items():
    # per-part rates (or totals where a part has no per-play rate), success, ANY/A and total EPA among the qualifiers
    pv = defaultdict(list)
    for p in members:
        ep = p.get('ep')
        if not ep: continue
        for sk, _, _, parts in ep['sec']:
            for pk, tot, per, _ in parts:
                if pk not in EP_NOPC: pv[sk + '.' + pk].append(per if per is not None else tot)
        for k in ('sr', 'any', 'tot'):
            if ep.get(k) is not None: pv[k].append(ep[k])
    tv = {k: [] for k in TILE[g]}
    for p in members:
        S = (lambda ws: (lambda k: sum(_num(x.get(k)) for x in ws)))(p['weeks']); m = p['grades']['m']
        for k, fn in TILE[g].items():
            v = fn(p, S, m)
            if v is not None: tv[k].append(v)
    for p in members:
        ep = p.get('ep')
        if ep:
            for sk, _, _, parts in ep['sec']:
                for x in parts: x[3] = None if x[0] in EP_NOPC else _pc(pv[sk + '.' + x[0]], x[2] if x[2] is not None else x[1])
            ep['rk'] = {k: _rank(pv[k], ep[k]) for k in ('sr', 'any', 'tot') if ep.get(k) is not None}
            ep['pc'] = {k: _pc(pv[k], ep[k]) for k in ('sr', 'any', 'tot') if ep.get(k) is not None}
        S = (lambda ws: (lambda k: sum(_num(x.get(k)) for x in ws)))(p['weeks']); m = p['grades']['m']
        p['trk'] = {k: _rank(tv[k], fn(p, S, m), k in TILE_LOW) for k, fn in TILE[g].items() if fn(p, S, m) is not None}
def quart(a):
    if not a: return None
    a = sorted(a); q = lambda f: a[min(len(a) - 1, int(len(a) * f))]
    return dict(p25=q(.25), p50=q(.5), p75=q(.75), n=len(a))
lg_groups = {g: dict(n=npool[g], min=MINLABEL[g], low=LOW[g], dist=dist[g], week=quart(wkyds[g]), game={k: quart(v) for k, v in wkm[g].items()}, fp=fpdist[g]) for g in MINQ}
# the combined receivers pool, as 1.13 and earlier read it, so the live site keeps grading until the 1.14 plugin is installed
lg_groups['rec'] = dict(n=npool['wr'] + npool['te'], min=MINLABEL['wr'], low=LOW['wr'], dist={k: sorted(dist['wr'].get(k, []) + dist['te'].get(k, [])) for k in set(dist['wr']) | set(dist['te'])},
                        week=quart(wkyds['wr'] + wkyds['te']), game={k: quart(wkm['wr'].get(k, []) + wkm['te'].get(k, [])) for k in set(wkm['wr']) | set(wkm['te'])},
                        fp={k: sorted(fpdist['wr'].get(k, []) + fpdist['te'].get(k, [])) for k in set(fpdist['wr']) | set(fpdist['te'])})
json.dump(clean(dict(season=season, through=through_week, groups=lg_groups, grid=lg_grid)), open(f'{out}/players/league.json', 'w'), separators=(',', ':'))
# ---- kickers (SCOPE §47): every kicker's season from the play-by-play, written to players/kickers.json with the career
# section below. Each try is measured against the league curve: a logistic on distance fitted to every try of the three
# seasons before (tools/kick_curve.py refits it), z = (yards - 40) / 10. 2023-25, 3,413 tries: 96% at 30, 89% at 40, 75% at 50, 53% at 60.
K_CURVE = (2.1024, -0.9952)
K_RANGES = [('Under 30', 0, 29), ('30–39', 30, 39), ('40–49', 40, 49), ('50–54', 50, 54), ('55+', 55, 99)]
def k_make(d): return 1 / (1 + math.exp(-(K_CURVE[0] + K_CURVE[1] * (d - 40) / 10)))
def k_fx(d): return 3 if d < 40 else 4 if d < 50 else 5 if d < 60 else 6   # ESPN standard: 0-39 3, 40-49 4, 50-59 5, 60+ 6; a missed try -1; an extra point +1, a miss -1
def k_rng(d): return next(i for i, (_, a, b) in enumerate(K_RANGES) if a <= d <= b)
def k_new(name): return dict(fg=[], pat=[0, 0], ko=[0, 0], games={}, team=None, name=name)
def k_clock(t): t = str(t or ''); return t[1:] if len(t) == 5 and t.startswith('0') else t   # 08:38 -> 8:38
kickers = {}; kick_box = defaultdict(list); k_gameinfo = {}
if have_pbp and 'kicker_player_id' in df.columns:
    _kd = df.sort_values(['game_id', 'play_id']) if 'play_id' in df.columns else df
    _kr = _r.sort_values('week') if 'week' in _r.columns else _r
    k_ros = {r.gsis_id: r for r in _kr.itertuples()}  # each kicker's latest roster row
    reg_ = lambda r: getattr(r, 'season_type', 'REG') == 'REG'
    kpend = None; kstart = defaultdict(list); kbox = defaultdict(lambda: dict(fgm=0, fga=0, miss=[], pm=0, pa=0, lng=0))
    for r in _kd.itertuples(index=False):
        gid = r.game_id
        if gid not in k_gameinfo: k_gameinfo[gid] = dict(roof=c(getattr(r, 'roof', None)), temp=c(getattr(r, 'temp', None)), wind=c(getattr(r, 'wind', None)), home=r.home_team, week=int(r.week), reg=reg_(r))
        kid = r.kicker_player_id if isinstance(r.kicker_player_id, str) else None
        # where the other team starts after a kickoff: its first snap of the drive that follows; onside kicks and recoveries left out
        if _fv(getattr(r, 'kickoff_attempt', 0)) == 1 and kid:
            onside = 'onside' in str(r.desc).lower() or _fv(getattr(r, 'own_kickoff_recovery', 0)) == 1
            kpend = None if onside else (gid, r.posteam, kid, reg_(r))
            if reg_(r):
                k = kickers.get(kid) or kickers.setdefault(kid, k_new(r.kicker_player_name))
                k['ko'][0] += 1; k['ko'][1] += int(_fv(getattr(r, 'touchback', 0)) == 1)
                # a game he only kicked off in (a shutout, two-point tries) is still a game: a zero-point week, counted in his games (Greptile, PR #70)
                k['games'].setdefault(gid, dict(w=int(r.week), opp=r.posteam, home=int(r.home_team == r.defteam), fgm=0, fga=0, lng=0, pm=0, pa=0, fx=0))
                if not k['team']: k['team'] = r.defteam
            continue
        if kpend and gid == kpend[0] and r.play_type in ('pass', 'run', 'punt', 'field_goal', 'qb_kneel', 'qb_spike'):
            if r.posteam == kpend[1] and _fv(r.yardline_100) is not None and kpend[3]: kstart[kpend[2]].append(100 - int(_fv(r.yardline_100)))
            kpend = None
        elif kpend and gid != kpend[0]: kpend = None
        if not kid: continue
        fga_ = _fv(getattr(r, 'field_goal_attempt', 0)) == 1; xpa_ = _fv(getattr(r, 'extra_point_attempt', 0)) == 1
        if not (fga_ or xpa_): continue
        b = kbox[(gid, r.posteam, kid)]; b['name'] = r.kicker_player_name
        if fga_:
            d = int(_fv(r.kick_distance) or 0); res = {'made': 'm', 'blocked': 'b'}.get(str(r.field_goal_result), 'x')
            b['fga'] += 1
            if res == 'm': b['fgm'] += 1; b['lng'] = max(b['lng'], d)
            else: b['miss'].append([d, res])
        else:
            good = str(r.extra_point_result) == 'good'; b['pa'] += 1; b['pm'] += int(good)
        if not reg_(r): continue
        k = kickers.get(kid) or kickers.setdefault(kid, k_new(r.kicker_player_name))
        k['team'] = r.posteam; k['name'] = r.kicker_player_name
        g = k['games'].setdefault(gid, dict(w=int(r.week), opp=r.defteam, home=int(r.home_team == r.posteam), fgm=0, fga=0, lng=0, pm=0, pa=0, fx=0))
        if fga_:
            g['fga'] += 1
            if res == 'm': g['fgm'] += 1; g['lng'] = max(g['lng'], d); g['fx'] += k_fx(d)
            else: g['fx'] -= 1
            wp_ = _fv(getattr(r, 'wp', None)); wpa_ = _fv(getattr(r, 'wpa', None))
            k['fg'].append([int(r.week), gid, d, res, int(_fv(r.qtr) or 0), k_clock(getattr(r, 'time', '')), int(_fv(r.score_differential) or 0), round(wp_, 4) if wp_ is not None else None, round(wpa_, 4) if wpa_ is not None else None])
        else:
            k['pat'][1] += 1; k['pat'][0] += int(good); g['pa'] += 1; g['pm'] += int(good); g['fx'] += 1 if good else -1
    for (gid, tm, kid), b in kbox.items():
        kick_box[(gid, tm)].append([kid, str(b.get('name') or ''), b['fgm'], b['fga'], b['miss'], b['pm'], b['pa'], b['lng']])
    kickers = {kid: k for kid, k in kickers.items() if k['fg'] or k['pat'][1]}  # a kickoff specialist with no tries has no page
    # each team's finals so far: the qualifier is a try for every game his team has played
    k_tg = defaultdict(int)
    for g_ in sched[(sched.home_score.notna()) & (sched.game_type == 'REG' if 'game_type' in sched.columns else sched.home_score.notna())].itertuples():
        k_tg[g_.home_team] += 1; k_tg[g_.away_team] += 1
    for kid, k in kickers.items():
        fg = k['fg']; m = sum(1 for x in fg if x[3] == 'm'); exp = sum(k_make(x[2]) for x in fg)
        by = [[0, 0, 0.0] for _ in K_RANGES]
        for x in fg: b = by[k_rng(x[2])]; b[1] += 1; b[0] += int(x[3] == 'm'); b[2] += k_make(x[2])
        ro = k_ros.get(kid); st_ = kstart.get(kid, [])
        games_ = sorted(k['games'].items(), key=lambda kv: kv[1]['w'])
        k.update(id=kid, pos='K', team=k['team'] or (c(getattr(ro, 'team', None)) if ro is not None else None),
                 name=(ro.full_name if ro is not None and isinstance(getattr(ro, 'full_name', None), str) else k['name']), short=k['name'],
                 num=c(getattr(ro, 'jersey_number', None)) if ro is not None else None, age=_age(getattr(ro, 'birth_date', None)) if ro is not None else None,
                 ht=_ht(getattr(ro, 'height', None)) if ro is not None else None, wt=c(getattr(ro, 'weight', None)) if ro is not None else None,
                 col=c(getattr(ro, 'college', None)) if ro is not None else None, exp=int(_num(getattr(ro, 'years_exp', 0))) if ro is not None else 0,
                 draft=_draft(ro) if ro is not None else None, status=c(getattr(ro, 'status', None)) if ro is not None else None,
                 photo=(ro.headshot_url if ro is not None and isinstance(getattr(ro, 'headshot_url', None), str) and ro.headshot_url.startswith('https://') else None),
                 fgm=m, fga=len(fg), blk=sum(1 for x in fg if x[3] == 'b'), lng=max([x[2] for x in fg if x[3] == 'm'] or [0]),
                 oe=round(m - exp, 2), exp_=round(exp, 2), by=[[a, b_, round(e_, 2)] for a, b_, e_ in by], avgd=round(sum(x[2] for x in fg) / len(fg), 1) if fg else None,
                 ko=[k['ko'][0], k['ko'][1], round(sum(st_) / len(st_), 1) if st_ else None, len(st_)],
                 pts=3 * m + k['pat'][0], fx=sum(g['fx'] for _, g in games_), g=len(games_), tg=k_tg.get(k['team'], 0),
                 games=[[g['w'], gid, g['opp'], g['home'], g['fgm'], g['fga'], g['lng'], g['pm'], g['pa'], g['fx'],
                         k_gameinfo[gid]['roof'], k_gameinfo[gid]['temp'], k_gameinfo[gid]['wind']] for gid, g in games_])
        k['q'] = bool(k['fga'] and k['fga'] >= max(1, k['tg']))
        del k['exp_']
    # injury and depth lines, as the skill players carry
    for kid, k in kickers.items():
        t = k['team']
        if len(inj) and 'gsis_id' in inj.columns:
            m_ = inj[(inj.gsis_id == kid) & (inj.team == t)]
            if len(m_):
                m_ = m_[m_.week == m_.week.max()]; w = m_.iloc[0]
                k['inj'] = dict(week=int(w.week), status=c(w.report_status) or c(w.practice_status), what=c(w.report_primary_injury) or c(w.practice_primary_injury))
        if len(depth):
            dp_ = depth[(depth.team == t)]
            if len(dp_):
                dp_ = dp_[(dp_['dt'] == dp_['dt'].max()) & (dp_.gsis_id == kid)]
                if len(dp_): w = dp_.sort_values('pos_rank').iloc[0]; k['depth'] = dict(slot='K', rank=int(_num(w['pos_rank'], 9)), date=str(w['dt'])[:10])
    # ranks and the pool behind every percentile: qualifying kickers only
    K_MET = {'fgpct': (lambda k: k['fgm'] / k['fga'] if k['fga'] else None, False), 'oe': (lambda k: k['oe'], False), 'oepa': (lambda k: k['oe'] / k['fga'] if k['fga'] else None, False),
             'f50': (lambda k: k['by'][3][0] + k['by'][4][0], False), 'avgd': (lambda k: k['avgd'], False), 'lng': (lambda k: k['lng'], False),
             'xppct': (lambda k: k['pat'][0] / k['pat'][1] if k['pat'][1] else None, False), 'kstart': (lambda k: k['ko'][2], True),
             'pts': (lambda k: k['pts'], False), 'ppg': (lambda k: k['pts'] / k['g'] if k['g'] else None, False), 'fxpg': (lambda k: k['fx'] / k['g'] if k['g'] else None, False)}
    kq = [k for k in kickers.values() if k['q']]
    k_dist = {}
    for mk, (fn, low) in K_MET.items():
        vals = sorted(v for v in (fn(k) for k in kq) if v is not None); k_dist[mk] = [round(v, 4) for v in vals]
        for k in kq:
            v = fn(k)
            if v is None: continue
            better = sum(1 for o in vals if (o < v if low else o > v)); tie = sum(1 for o in vals if o == v) > 1
            k.setdefault('trk', {})[mk] = [better + 1, int(tie)]
    for kid, k in kickers.items():
        index_rows.append(dict(id=kid, name=k['name'], team=k['team'], pos='K', num=k['num'], col=k['col'], photo=k['photo'], snap=0, tgt=0, rec=0, car=0, att=0, yds=0, td=0, epa=0, g=k['g'],
                               st=(k['inj']['status'] if k.get('inj') else None), what=(k['inj']['what'] if k.get('inj') else None), slot=(f"K{k['depth']['rank']}" if k.get('depth') else None),
                               fgm=k['fgm'], fga=k['fga'], kpts=k['pts']))
    print('kickers:', len(kickers), 'with a try or extra point;', len(kq), 'qualify;', sum(len(k['fg']) for k in kickers.values()), 'field goal tries')

# ---- the fantasy lens (SCOPE §34): points per format, range, booms and busts, position ranks, points allowed by each defense
# nflverse's weekly stats carry standard and full-PPR points; half PPR is their average. Every QB, RB (FB counts as RB), WR and TE
# with a stat line is in the pool, rostered or not, so ranks and points allowed count everyone who scored.
FX_FMT = ('std', 'half', 'ppr'); FX_POS = ('QB', 'RB', 'WR', 'TE', 'K')  # kickers since 2.8.0 (SCOPE §47): scored from the plays, the same in every format
FX_BOOM = {'QB': (25, 25, 25), 'RB': (12, 16, 20), 'WR': (12, 16, 20), 'TE': (9, 12, 15), 'K': (12, 12, 12)}   # standard, half, PPR: lines set in PPR, scaled for a reception's worth
FX_BUST = {'QB': (12, 12, 12), 'RB': (5, 6.5, 8), 'WR': (5, 6.5, 8), 'TE': (3, 4, 5), 'K': (5, 5, 5)}
FX_START = {'QB': 12, 'RB': 24, 'WR': 24, 'TE': 12, 'K': 12}                                           # the last weekly starter in a 12-team league
def _fxpct(a, q):
    a = sorted(a); i = (len(a) - 1) * q; lo = int(i); hi = min(lo + 1, len(a) - 1); return a[lo] + (a[hi] - a[lo]) * (i - lo)
fx_by = defaultdict(list); fx_pos = {}
if len(stats) and 'fantasy_points' in stats.columns and 'fantasy_points_ppr' in stats.columns:
    for w in stats.itertuples():
        fp_ = 'RB' if getattr(w, 'position', None) == 'FB' else getattr(w, 'position', None)
        if fp_ not in FX_POS or fp_ == 'K' or not isinstance(w.player_id, str): continue  # kickers come from the plays below
        sd, pp = _num(w.fantasy_points), _num(w.fantasy_points_ppr)
        fx_by[w.player_id].append(dict(w=int(w.week), opp=w.opponent_team, pts=(sd, (sd + pp) / 2, pp))); fx_pos[w.player_id] = fp_
# a game he played without a stat line (snaps, no touch) still counts, at zero points: it is a bust week and a game in his average (Greptile, PR #38)
fx_opp = {}
for g_ in sched.itertuples():
    fx_opp[(g_.home_team, int(g_.week))] = g_.away_team; fx_opp[(g_.away_team, int(g_.week))] = g_.home_team
fx_team = {p_['id']: t_ for t_, pl_ in team_players.items() for p_ in pl_}
fx_reg = int(sched[sched.game_type == 'REG'].week.max()) if 'game_type' in sched.columns and (sched.game_type == 'REG').any() else 18  # snap counts run into the playoffs; the lens is the regular season
for p in allp:
    ps_ = fx_pos.get(p['id']) or ('RB' if p['pos'] == 'FB' else p['pos'])
    if ps_ not in FX_POS: continue
    have = {x['w'] for x in fx_by.get(p['id'], [])}
    for wk_, sp_ in p['snaps'].items():
        wk_ = int(wk_)
        if sp_ and wk_ not in have and wk_ <= fx_reg:
            tm_ = p['snapteam'].get(str(wk_)) or fx_team[p['id']]  # a week played for another team (trade) carries that team
            if ST_TW is not None and (wk_, tm_) not in ST_TW: continue  # the stats haven't published that game yet: not a zero, just not counted
            fx_by[p['id']].append(dict(w=wk_, opp=fx_opp.get((tm_, wk_)), pts=(0.0, 0.0, 0.0))); fx_pos[p['id']] = ps_
            p.setdefault('fx0', []).append(wk_)  # the player page draws these weeks as zero-point games, not misses
for kid_, k_ in kickers.items():  # each game's kicking points (ESPN standard), the same in all three formats
    for g_ in k_['games']:
        if g_[0] <= fx_reg: fx_by[kid_].append(dict(w=g_[0], opp=g_[2], pts=(float(g_[9]),) * 3)); fx_pos[kid_] = 'K'
    fx_team[kid_] = k_['team']
fx_sum = {}
for pid_, ws_ in fx_by.items():
    ps_ = fx_pos[pid_]; s_ = {}
    for i_, fm in enumerate(FX_FMT):
        v = [x['pts'][i_] for x in ws_]
        s_[fm] = dict(tot=round(sum(v), 1), g=len(v), ppg=round(sum(v) / len(v), 2), lo=round(_fxpct(v, .2), 1), hi=round(_fxpct(v, .8), 1),
                      boom=sum(1 for x in v if x >= FX_BOOM[ps_][i_]), bust=sum(1 for x in v if x < FX_BUST[ps_][i_]))
    fx_sum[pid_] = s_
fx_rank = {}; fx_start = {}
for ps_ in FX_POS:
    ids_ = [x for x in fx_sum if fx_pos[x] == ps_]
    if not ids_: continue
    fx_start[ps_] = []
    for fm in FX_FMT:
        mx = max(fx_sum[x][fm]['g'] for x in ids_); q_ = [x for x in ids_ if fx_sum[x][fm]['g'] >= mx / 2]  # half the most games at the position, so a one-game wonder does not rank first
        tots = sorted((fx_sum[x][fm]['tot'] for x in ids_), reverse=True); ppgs = sorted((fx_sum[x][fm]['ppg'] for x in q_), reverse=True)
        for x in ids_:
            fx_rank.setdefault(x, {})[fm] = dict(tot=1 + sum(1 for o in tots if o > fx_sum[x][fm]['tot']), ppg=(1 + sum(1 for o in ppgs if o > fx_sum[x][fm]['ppg'])) if x in q_ else None, n=len(q_))
        fx_start[ps_].append(ppgs[min(len(ppgs), FX_START[ps_]) - 1] if ppgs else None)
for p in allp + list(kickers.values()):
    if p['id'] in fx_sum: p['fan'] = dict(pos=fx_pos[p['id']], s=fx_sum[p['id']], rk=fx_rank[p['id']])
for r_ in index_rows:
    if r_['id'] in fx_sum:
        r_['fp'] = [fx_sum[r_['id']][fm]['ppg'] for fm in FX_FMT]; r_['fr'] = [fx_rank[r_['id']][fm]['ppg'] for fm in FX_FMT]; r_['fpos'] = fx_pos[r_['id']]
# points allowed: every player at the position against that defense, per game the defense played
fx_al = defaultdict(lambda: defaultdict(lambda: [0.0, 0.0, 0.0])); fx_gm = defaultdict(set)
for pid_, ws_ in fx_by.items():
    for x in ws_:
        if not isinstance(x['opp'], str): continue
        a_ = fx_al[x['opp']][fx_pos[pid_]]
        for i_ in range(3): a_[i_] += x['pts'][i_]
        fx_gm[x['opp']].add(x['w'])
fx_allow = {d: {ps_: [round(fx_al[d][ps_][i_] / len(fx_gm[d]), 2) for i_ in range(3)] for ps_ in FX_POS} for d in fx_al if fx_gm[d]}
fx_arank = {d: {ps_: [0, 0, 0] for ps_ in FX_POS} for d in fx_allow}
for ps_ in FX_POS:
    for i_ in range(3):
        for k_, d in enumerate(sorted(fx_allow, key=lambda d: -fx_allow[d][ps_][i_])): fx_arank[d][ps_][i_] = k_ + 1  # 1 = allows the most
json.dump(clean(dict(season=season, through=through_week, fmt=list(FX_FMT), allow=fx_allow, rank=fx_arank, g={d: len(fx_gm[d]) for d in fx_allow}, start=fx_start,
                     boom={k: list(v) for k, v in FX_BOOM.items()}, bust={k: list(v) for k, v in FX_BUST.items()}, slot=FX_START)), open(f'{out}/fantasy.json', 'w'), separators=(',', ':'))
print('fantasy:', len(fx_sum), 'players,', len(fx_allow), 'defenses')

# ---- leaders (SCOPE §37): every Scorecard metric and Playstyle trait by group, and the fantasy boards, for the Leaders page.
# Rows are [id, value, usage, qualified]; the plugin sorts (lower-is-better stats ascending) and labels them from its own definitions.
LD_FLOOR = {'wr': 5, 'te': 5, 'rb': 10, 'qb': 20}   # usage floor for the lowest filter step: targets, touches, attempts
ld_players, ld_groups = {}, {g: {'g': defaultdict(list), 'fp': defaultdict(list)} for g in LD_FLOOR}
for p in allp:
    gr = p.get('grades')
    if not gr or gr.get('pool') not in LD_FLOOR: continue
    g = gr['pool']; S_ = (lambda ws: (lambda k: sum(_num(x.get(k)) for x in ws)))(p['weeks'])
    use = int(S_('targets')) if KIND[g] == 'rec' else (int(S_('carries') + S_('targets')) if g == 'rb' else int(S_('attempts')))
    if use < LD_FLOOR[g]: continue
    ld_players[p['id']] = [p['name'], fx_team.get(p['id']), p['pos'], p['num'], p['photo']]
    q_ = 1 if gr.get('q') else 0
    for k, v in (gr.get('m') or {}).items():
        if v is not None: ld_groups[g]['g'][k].append([p['id'], round(v, 4), use, q_])
    for k, v in (p.get('fp') or {}).items():
        if k in ('n', 'share') or v is None: continue
        ld_groups[g]['fp'][k].append([p['id'], round(v, 4), use, q_])
for g in ld_groups:
    for src in ('g', 'fp'):
        for k in ld_groups[g][src]: ld_groups[g][src][k].sort(key=lambda r: -r[1])
ld_fan = {}
fan_p = [p for p in allp + list(kickers.values()) if p.get('fan')]
for i_, fm in enumerate(FX_FMT):
    b = {}
    for ps_ in FX_POS:
        rows = [p for p in fan_p if p['fan']['pos'] == ps_ and p['fan']['rk'][fm]['ppg']]
        rows.sort(key=lambda p: p['fan']['rk'][fm]['ppg'])
        b['ppg.' + ps_] = [[p['id'], p['fan']['s'][fm]['ppg'], p['fan']['s'][fm]['g'], p['fan']['rk'][fm]['ppg']] for p in rows]
    b['tot'] = [[p['id'], p['fan']['s'][fm]['tot'], p['fan']['s'][fm]['g']] for p in sorted(fan_p, key=lambda p: -p['fan']['s'][fm]['tot'])]
    b['boom'] = [[p['id'], p['fan']['s'][fm]['boom'], p['fan']['s'][fm]['g']] for p in sorted(fan_p, key=lambda p: (-p['fan']['s'][fm]['boom'], -p['fan']['s'][fm]['ppg'])) if p['fan']['s'][fm]['boom']]
    b['lo'] = [[p['id'], p['fan']['s'][fm]['lo'], p['fan']['s'][fm]['g']] for p in sorted((p for p in fan_p if p['fan']['rk'][fm]['ppg'] and p['fan']['s'][fm]['g'] >= 3), key=lambda p: -p['fan']['s'][fm]['lo'])]
    ld_fan[fm] = b
for fm in ld_fan:
    for k, rows in ld_fan[fm].items():
        for r in rows:
            if r[0] not in ld_players:
                p = next(x for x in fan_p if x['id'] == r[0])
                ld_players[r[0]] = [p['name'], fx_team.get(p['id']), p['pos'], p['num'], p['photo']]
ld_out = {g: {'g': dict(v['g']), 'fp': dict(v['fp'])} for g, v in ld_groups.items()}
ld_out['rec'] = {src: {k: sorted(ld_out['wr'][src].get(k, []) + ld_out['te'][src].get(k, []), key=lambda r: -r[1]) for k in set(ld_out['wr'][src]) | set(ld_out['te'][src])} for src in ('g', 'fp')}  # 1.13's combined board
json.dump(clean(dict(season=season, through=through_week, min=dict(MINQ, rec=MINQ['wr']), floor=dict(LD_FLOOR, rec=LD_FLOOR['wr']), players=ld_players,
                     groups=ld_out, fan=ld_fan)), open(f'{out}/players/leaders.json', 'w'), separators=(',', ':'))
print('leaders:', len(ld_players), 'players,', {g: len(v['g'].get(next(iter(v['g']), ''), [])) for g, v in ld_groups.items()})

for t, pl in team_players.items():
    json.dump(clean(dict(season=season, team=t, through=through_week, players=pl)), open(f'{out}/players/{t}.json', 'w'), separators=(',', ':'))

index_rows.sort(key=lambda x: (-x['snap'], -x['tgt'] - x['car'] - x['att']))
# readable URLs (SCOPE §43): /player/{slug}/. The name lowercased, accents, apostrophes and periods dropped, other runs of punctuation
# a hyphen. Two players with the same slug both take their position and the last four digits of the id. DBD_Data::slugify() and
# dbdSlug() in dbd-site.js follow the same rule, so a link drawn before this file syncs still lands.
import unicodedata, re
def slugify(name):
    s = unicodedata.normalize('NFKD', str(name or '')).encode('ascii', 'ignore').decode().lower()
    s = re.sub(r"['’.]", '', s)
    return re.sub(r'[^a-z0-9]+', '-', s).strip('-') or 'player'
_sc = {}
for r_ in index_rows: _sc[slugify(r_['name'])] = _sc.get(slugify(r_['name']), 0) + 1
for r_ in index_rows:
    s_ = slugify(r_['name']); r_['slug'] = s_ if _sc[s_] == 1 else f"{s_}-{str(r_['pos']).lower()}-{r_['id'][-4:]}"
print('player slugs:', len(index_rows), 'with', sum(1 for v in _sc.values() if v > 1), 'shared names')
json.dump(clean(dict(season=season, through=through_week, players=index_rows)), open(f'{out}/players/index.json', 'w'), separators=(',', ':'))
# the hub's My team card (SCOPE §41): every indexed player as [name, team, pos, number, photo, slug], the photo trimmed to its id after nflverse's usual prefix
_PH = 'https://static.www.nfl.com/image/upload/f_auto,q_auto/league/'
json.dump({r['id']: [r['name'], r['team'], r['pos'], r.get('num'), (r.get('photo') or '')[len(_PH):] if str(r.get('photo') or '').startswith(_PH) else (r.get('photo') or ''), r['slug']]
           for r in index_rows}, open(f'{out}/players/mini.json', 'w'), separators=(',', ':'))

# ---------------------------------------------------------------- schedule: every week of the season
weeks = {}
for r in sched.sort_values(['week', 'gameday', 'gametime']).itertuples():
    g = dict(id=r.game_id, week=int(r.week), day=r.weekday, date=r.gameday, time=r.gametime, away=r.away_team, home=r.home_team,
             away_score=c(r.away_score), home_score=c(r.home_score), spread=c(r.spread_line), total=c(r.total_line),
             stadium=c(r.stadium), roof=c(getattr(r, 'roof', None)), game_type=r.game_type, status='final' if not (isinstance(r.home_score, float) and math.isnan(r.home_score)) else 'upcoming')
    weeks.setdefault(str(int(r.week)), []).append(g)
json.dump(dict(season=season, current_week=week, through_week=through_week, weeks=weeks), open(f'{out}/schedule.json', 'w'), separators=(',', ':'))

# ---------------------------------------------------------------- win probability (SCOPE §30): wp/w{N}.json, one file per week of final games
# nflverse's spread-adjusted home win probability before every snap. Its model does not hold together under the current overtime rules,
# so the series covers regulation only (a game tied after sixty minutes ends regulation at 50%) and overtime keeps its scoring plays.
# Each point carries the score going into the snap: nflverse's running totals include the play's own points.
import re as _re
def wp_clean(d):
    d = _re.sub(r'^\(\s*\d*:\d+\)\s*', '', str(d))
    d = _re.sub(r'\((?:No Huddle, )?Shotgun\)\s*|\(No Huddle\)\s*', '', d)
    d = _re.sub(r'[^.]*reported in as eligible\.\s*', '', d)
    d = _re.sub(r",\s*Center-[\w.'-]+(?:,\s*Holder-[\w.'-]+)?", '', d)   # snapper and holder credits
    d = _re.sub(r'\b\d{1,2}-(?=[A-Z])', '', d)                            # jersey numbers: 4-J.Elliott -> J.Elliott
    d = _re.sub(r'\s+', ' ', d).strip()
    return d if len(d) <= 150 else d[:147].rsplit(' ', 1)[0] + '…'
def wp_game(g):
    """One final game's record, or None when the play-by-play has no win probability for it."""
    s = []; meta = []; sc = (0, 0); ots = []; ot = False; reg_end = (0, 0); home_t = g.iloc[0].home_team; away_t = g.iloc[0].away_team
    for r in g.itertuples(index=False):  # the file's own order; timeouts and quarter ends are not snaps and would take the next snap's swing
        if not isinstance(r.play_type, str): continue
        hw = _fv(getattr(r, 'vegas_home_wp', None)); gs = _fv(r.game_seconds_remaining); q = int(_num(r.qtr))
        cur = (int(_num(r.total_home_score)), int(_num(r.total_away_score)))
        if q <= 4:
            if hw is not None and gs is not None:
                s.append([int(round(3600 - gs)), int(round(hw * 1000)), sc[0], sc[1]]); meta.append(r)
            reg_end = cur
        else:
            base = sc if ot else reg_end
            if cur != base:  # the scoring team is whichever total rose, so a pick-six or a safety is credited to the defense
                ots.append([int(round(3600 + 600 - (gs or 0))), home_t if cur[0] > base[0] else away_t, wp_clean(r.desc), cur[0], cur[1]])
            ot = True
        sc = cur
    if len(s) < 20: return None
    hs, as_ = sc
    fin = 1000 if hs > as_ else (0 if hs < as_ else 500); rfin = 500 if ot else fin
    after = [x[1] for x in s[1:]] + [rfin]
    plays = [dict(i=i, d=a - x[1]) for i, (x, a) in enumerate(zip(s, after))]
    win = 'home' if fin == 1000 else ('away' if fin == 0 else None)
    wv = (lambda v: v) if win == 'home' else (lambda v: 1000 - v)
    tp = lo = None
    if win:
        lo = min(range(len(s)), key=lambda k: wv(s[k][1]))
        if not ot:
            for p in plays:
                if wv(s[p['i']][1]) <= 500 < wv(after[p['i']]): tp = p['i']
    seq = [v for v in [x[1] for x in s] + [rfin] if v != 500]  # even odds favor no one: 490 -> 500 -> 510 is one change, 490 -> 500 -> 490 none
    top = sorted(plays, key=lambda p: -abs(p['d']))[:5]
    pl = lambda i: [i, after[i] - s[i][1], meta[i].posteam if isinstance(meta[i].posteam, str) else None, wp_clean(meta[i].desc)]
    return dict(pre=s[0][1], spread=c(getattr(g.iloc[0], 'spread_line', None)), s=s, fin=fin, ot=ot, reg=list(reg_end), otsc=ots,
                top=[pl(p['i']) for p in top], tp=pl(tp) if tp is not None else None, lo=lo,
                flips=sum(1 for u, v in zip(seq, seq[1:]) if (u - 500) * (v - 500) < 0))
os.makedirs(f'{out}/wp', exist_ok=True)
if have_pbp and 'vegas_home_wp' in df.columns:
    _w = df[df.season_type == 'REG'] if 'season_type' in df.columns else df
    final_ids = {g['id'] for gl in weeks.values() for g in gl if g['status'] == 'final'}
    byweek = {}
    for gid, g in _w[_w.game_id.isin(final_ids)].groupby('game_id'):
        rec = wp_game(g)
        if rec: byweek.setdefault(int(g.week.iloc[0]), {})[gid] = rec
    for wk, games in byweek.items():
        json.dump(dict(season=season, week=wk, games=games), open(f'{out}/wp/w{wk}.json', 'w'), separators=(',', ':'))
    print('win probability:', sum(len(v) for v in byweek.values()), 'games in', len(byweek), 'weeks')

# ---------------------------------------------------------------- lineups and box scores (SCOPE §32)
# lineups.json: each team's starters from its latest depth chart snapshot (the file is daily), every position, with jersey
# numbers from the roster and, for defenders and kickers, their season line. box/w{N}.json: each final game's player lines,
# offense with snap share, defense (sacks, interceptions) and kicking (field goals), from the weekly stats for every player.
DEF_K = ['def_tackles_solo', 'def_tackle_assists', 'def_sacks', 'def_interceptions', 'def_pass_defended', 'def_tackles_for_loss']
def _short(name):
    parts = str(name or '').split(' '); return (parts[0][:1] + '.' + parts[-1]) if len(parts) > 1 else str(name or '')
jersey = {r.gsis_id: c(r.jersey_number) for r in _r.itertuples() if isinstance(r.gsis_id, str)}
seasonal = {}
if len(stats):
    for pid, g in stats.groupby('player_id'):
        row = {k: float(g[k].fillna(0).sum()) for k in DEF_K + ['fg_made', 'fg_att'] if k in g.columns}
        if 'fg_long' in g.columns: row['fg_long'] = float(g['fg_long'].fillna(0).max())
        seasonal[pid] = row
def _defl(pid):
    s = seasonal.get(pid, {}); return [int(s.get('def_tackles_solo', 0) + s.get('def_tackle_assists', 0)), round(s.get('def_sacks', 0), 1), int(s.get('def_interceptions', 0)), int(s.get('def_pass_defended', 0)), round(s.get('def_tackles_for_loss', 0), 1)]
# league ranks for the playmaking stats the players-to-watch cards quote
_rk = {}
for k in ('def_sacks', 'def_interceptions', 'def_pass_defended'):
    vals = sorted((v.get(k, 0) for v in seasonal.values() if v.get(k, 0) > 0), reverse=True)
    _rk[k] = lambda x, vals=vals: [1 + sum(1 for y in vals if y > x), 1 if sum(1 for y in vals if y == x) > 1 else 0] if x > 0 else None  # [rank, tied]
if env('DBD_DEPTH'):
    _dc = pd.read_csv(env('DBD_DEPTH'), low_memory=False, usecols=['dt', 'team', 'player_name', 'gsis_id', 'pos_grp', 'pos_name', 'pos_abb', 'pos_slot', 'pos_rank'])
    _dc = _dc[_dc['dt'] == _dc.groupby('team')['dt'].transform('max')]  # each team's latest snapshot
    lineups = {}
    for t, g in _dc.groupby('team'):
        if t not in T: continue
        u = {'off': {}, 'def': {}, 'st': {}, 'grp': {}}
        for r in g.sort_values('pos_rank').itertuples():
            unit = 'st' if 'Special' in str(r.pos_grp) else ('def' if str(r.pos_grp).startswith('Base') else 'off')
            key = r.pos_abb + (str(int(r.pos_slot)) if r.pos_abb == 'WR' and r.pos_slot == r.pos_slot else '')  # receivers are told apart by slot
            if key in u[unit] or (unit == 'off' and r.pos_abb == 'FB'): continue  # the slot's starter is its lowest rank; a fullback is not in the three-receiver set
            if not isinstance(r.player_name, str) or not r.player_name.strip(): continue  # an entry with no name gives the slot to the next player listed
            pid = r.gsis_id if isinstance(r.gsis_id, str) else None
            e = dict(id=pid, name=c(r.player_name), pos=c(r.pos_name), num=jersey.get(pid))
            if unit == 'def' and pid:
                e['s'] = _defl(pid); sv = seasonal.get(pid, {})
                e['rk'] = [_rk['def_sacks'](sv.get('def_sacks', 0)), _rk['def_interceptions'](sv.get('def_interceptions', 0)), _rk['def_pass_defended'](sv.get('def_pass_defended', 0))]
            if unit == 'st' and pid and r.pos_abb == 'PK':
                sv = seasonal.get(pid, {}); e['fg'] = [int(sv.get('fg_made', 0)), int(sv.get('fg_att', 0)), int(sv.get('fg_long', 0))]
            u[unit][key] = e; u['grp'][unit] = c(r.pos_grp)
        lineups[t] = u
    json.dump(clean(dict(season=season, teams=lineups)), open(f'{out}/lineups.json', 'w'), separators=(',', ':'))
    print('lineups:', len(lineups), 'teams;', sum(len(v['off']) for v in lineups.values()), 'offensive and', sum(len(v['def']) for v in lineups.values()), 'defensive starters')
# box scores: every final game, both teams
os.makedirs(f'{out}/box', exist_ok=True)
if len(stats) or have_pbp:  # with no weekly file at all, every final is counted from the plays
    snap_of = {p['id']: p['snaps'] for pl in team_players.values() for p in pl}
    OFFK = ['completions', 'attempts', 'passing_yards', 'passing_tds', 'passing_interceptions', 'sacks_suffered', 'passing_epa', 'carries', 'rushing_yards', 'rushing_tds', 'rushing_epa', 'targets', 'receptions', 'receiving_yards', 'receiving_tds', 'receiving_epa']
    tcol = 'team' if 'team' in stats.columns else 'recent_team'
    _bxn = dict(zip(_r.gsis_id, _r.full_name))
    def box_pbp(gid, tm, wk):
        """One team's box score from the play-by-play, for a final game nflverse's weekly stats haven't posted yet (they can trail by a day).
        The same lines the weekly stats carry: passing on dropbacks (sacks apart, the quarterback's credited EPA), rushing on runs and kneels,
        receiving on targets; two-point tries left out. Defense from the sack and interception credits, kicking from the field goal tries."""
        g = df[df.game_id == gid]
        if not len(g): return None
        P = defaultdict(lambda: dict.fromkeys(OFFK, 0.0)); pn = {}
        one = lambda x: 1 if _fv(x) == 1 else 0
        for r in g[(g.posteam == tm) & g.play_type.isin(['pass', 'run', 'qb_kneel', 'qb_spike'])].itertuples(index=False):
            if one(getattr(r, 'two_point_attempt', None)): continue
            e = _fv(r.epa) or 0.0; qe = _fv(getattr(r, 'qb_epa', None)); qe = e if qe is None else qe
            if r.play_type in ('pass', 'qb_spike') and isinstance(r.passer_player_id, str):
                q = P[r.passer_player_id]; pn.setdefault(r.passer_player_id, r.passer_player_name); q['passing_epa'] += qe
                if one(r.sack): q['sacks_suffered'] += 1; continue
                q['attempts'] += 1; q['completions'] += one(r.complete_pass); q['passing_yards'] += _fv(r.passing_yards) or 0
                q['passing_tds'] += one(r.pass_touchdown); q['passing_interceptions'] += one(r.interception)
                if isinstance(r.receiver_player_id, str):
                    w = P[r.receiver_player_id]; pn.setdefault(r.receiver_player_id, r.receiver_player_name)
                    w['targets'] += 1; w['receptions'] += one(r.complete_pass); w['receiving_yards'] += _fv(r.receiving_yards) or 0
                    w['receiving_tds'] += one(r.pass_touchdown); w['receiving_epa'] += e
            elif isinstance(r.rusher_player_id, str):
                u = P[r.rusher_player_id]; pn.setdefault(r.rusher_player_id, r.rusher_player_name)
                u['carries'] += 1; u['rushing_yards'] += _fv(r.rushing_yards) or 0; u['rushing_tds'] += one(r.rush_touchdown); u['rushing_epa'] += e
        offr = []
        for pid, v in P.items():
            if v['attempts'] or v['carries'] or v['targets']:
                nm = _short(_bxn[pid]) if isinstance(_bxn.get(pid), str) else str(pn.get(pid) or '')
                offr.append([pid, nm, c(pos.get(pid)), (snap_of.get(pid) or {}).get(str(int(wk)))] + [round(v[k], 2) if 'epa' in k else int(v[k]) for k in OFFK])
        dd = defaultdict(lambda: [0.0, 0])
        gd = g[g.defteam == tm]
        for col, w in (('sack_player_name', 1.0), ('half_sack_1_player_name', 0.5), ('half_sack_2_player_name', 0.5)):
            if col in gd.columns:
                for n in gd[col].dropna(): dd[n][0] += w
        if 'interception_player_name' in gd.columns:
            for n in gd[gd.interception == 1].interception_player_name.dropna(): dd[n][1] += 1
        defr = sorted([[n, round(x[0], 1), int(x[1])] for n, x in dd.items()], key=lambda x: -(x[1] * 2 + x[2] * 3))
        kick = None
        fg = g[(g.posteam == tm) & (g.field_goal_attempt == 1)] if 'field_goal_attempt' in g.columns else g.iloc[0:0]
        if len(fg):
            mk = fg[fg.field_goal_result == 'made']
            kick = [str(fg.kicker_player_name.dropna().iloc[0]) if fg.kicker_player_name.notna().any() else '', int(len(mk)), int(len(fg)), int(mk.kick_distance.max()) if len(mk) else 0]
        return dict(team=tm, off=offr, d=defr, k=kick, src='pbp')
    byweek = {}; bx_pbp = []; bx_chk = None
    for wk, gl in weeks.items():
        for gm in gl:
            if gm['status'] != 'final': continue
            rec = {}
            for side, tm in (('away', gm['away']), ('home', gm['home'])):
                rows = stats[(stats.week == int(wk)) & (stats[tcol] == tm)] if len(stats) else stats
                offr, defr, kick = [], [], None
                for r in rows.itertuples():
                    v = {k: _num(getattr(r, k, 0)) for k in OFFK}
                    if v['attempts'] or v['carries'] or v['targets']:
                        offr.append([r.player_id, _short(getattr(r, 'player_display_name', '')), c(getattr(r, 'position', None)), (snap_of.get(r.player_id) or {}).get(str(int(wk)))] + [round(v[k], 2) if 'epa' in k else int(v[k]) for k in OFFK])
                    sk, it = _num(getattr(r, 'def_sacks', 0)), _num(getattr(r, 'def_interceptions', 0))
                    if sk or it: defr.append([_short(getattr(r, 'player_display_name', '')), round(sk, 1), int(it)])
                    if _num(getattr(r, 'fg_att', 0)): kick = [_short(getattr(r, 'player_display_name', '')), int(_num(r.fg_made)), int(_num(r.fg_att)), int(_num(getattr(r, 'fg_long', 0)))]
                defr.sort(key=lambda x: -(x[1] * 2 + x[2] * 3))
                rec[side] = dict(team=tm, off=offr, d=defr, k=kick)
                if have_pbp and offr and bx_chk is None:  # once: build this side from the plays too, to show the fallback matches the weekly lines
                    alt = box_pbp(gm['id'], tm, wk)
                    if alt:
                        A = {x[0]: x for x in alt['off']}; ki = {k: i + 4 for i, k in enumerate(OFFK)}; worst = [0, '']
                        for x in offr:
                            y = A.get(x[0])
                            for k in ('passing_yards', 'rushing_yards', 'receiving_yards', 'attempts', 'carries', 'targets'):
                                dlt = abs((y[ki[k]] if y else 0) - x[ki[k]])
                                if dlt > worst[0]: worst = [dlt, f"{x[1]} {k}"]
                        bx_chk = dict(game=gm['id'], team=tm, players=len(offr), pbp_players=len(alt['off']), worst=worst, d=[defr, alt['d']], k=[kick, alt['k']])
                if not offr and have_pbp:  # the weekly stats haven't posted this game yet: draw it from the plays
                    alt = box_pbp(gm['id'], tm, wk)
                    if alt and alt['off']: rec[side] = alt; bx_pbp.append(f"{gm['id']} {tm}")
            if any(rec[s_]['off'] for s_ in rec): byweek.setdefault(int(wk), {})[gm['id']] = rec  # a final with no lines from either source gets no box, not an empty one
    for wk, games in byweek.items():
        for gid_, rec_ in games.items():  # every kicker in the game (SCOPE §47), beside the one-kicker line 2.7.0 reads
            for s_ in rec_.values():
                if kick_box.get((gid_, s_['team'])): s_['kk'] = kick_box[(gid_, s_['team'])]
        json.dump(clean(dict(season=season, week=wk, keys=['id', 'name', 'pos', 'snap'] + OFFK, games=games)), open(f'{out}/box/w{wk}.json', 'w'), separators=(',', ':'))
    print('box scores:', sum(len(v) for v in byweek.values()), 'games in', len(byweek), 'weeks')
    print('box scores from the plays (weekly stats not posted yet):', len(bx_pbp), bx_pbp[:6])
    print('box fallback check against the weekly lines:', bx_chk)

# ---------------------------------------------------------------- the series and the records (SCOPE §33): series.json
# nflverse's game list starts in 1999. Every pair of teams on this season's schedule gets its series since then (record,
# home and road, playoffs, streak, most points and biggest win each way, the last five, the last meeting's quarterbacks,
# coaches and stadium); every team gets this season's record broken down. Moved franchises count as one team.
SR_MOVE = {'OAK': 'LV', 'SD': 'LAC', 'STL': 'LA'}
_srF = lambda t: SR_MOVE.get(t, t)
_sg = sched_all[sched_all.home_score.notna()].copy()
_sg['home_team'] = _sg.home_team.map(_srF); _sg['away_team'] = _sg.away_team.map(_srF)
_sg = _sg.sort_values(['gameday', 'gametime'])
def _sv(r, k):
    v = getattr(r, k, None); return c(v) if v is not None else None
def series_rec(a, b):
    m = _sg[((_sg.home_team == a) & (_sg.away_team == b)) | ((_sg.home_team == b) & (_sg.away_team == a))]
    if not len(m): return None
    w = l = t = hw = hl = ht = rw = rl = rt = pw = pl = 0; res = []; most = {a: [0, None], b: [0, None]}; big = {a: [0, None], b: [0, None]}; last5 = []
    for r in m.itertuples():
        home = r.home_team == a; sa = int(r.home_score if home else r.away_score); sb = int(r.away_score if home else r.home_score)
        o = 'W' if sa > sb else ('L' if sa < sb else 'T'); res.append(o); w += o == 'W'; l += o == 'L'; t += o == 'T'
        if r.game_type != 'REG': pw += o == 'W'; pl += o == 'L'
        if getattr(r, 'location', '') != 'Neutral':
            if home: hw += o == 'W'; hl += o == 'L'; ht += o == 'T'
            else: rw += o == 'W'; rl += o == 'L'; rt += o == 'T'
        for tm, s in ((a, sa), (b, sb)):
            if s > most[tm][0]: most[tm] = [s, int(r.season)]
        if sa - sb > big[a][0]: big[a] = [sa - sb, int(r.season)]
        if sb - sa > big[b][0]: big[b] = [sb - sa, int(r.season)]
        last5.append([r.game_id, int(r.season), int(r.week), r.game_type, r.away_team, int(r.away_score), r.home_team, int(r.home_score), int(_num(getattr(r, 'overtime', 0)))])
    k = 0
    for x in reversed(res):
        if x == res[-1]: k += 1
        else: break
    lm = m.iloc[-1]
    return dict(a=a, b=b, first=int(m.season.min()), n=len(m), w=w, l=l, t=t, home=[hw, hl, ht], road=[rw, rl, rt], post=[pw, pl],  # first: the pair's first meeting in the list
                streak=[a if res[-1] == 'W' else (b if res[-1] == 'L' else None), k], most=most, big=big, last5=last5[-5:],
                lastm=dict(id=lm['game_id'], date=str(lm['gameday']), away=lm['away_team'], home=lm['home_team'], away_score=int(lm['away_score']), home_score=int(lm['home_score']),
                           ot=int(_num(lm.get('overtime', 0))), qb=[c(lm.get('away_qb_name')), c(lm.get('home_qb_name'))], coach=[c(lm.get('away_coach')), c(lm.get('home_coach'))], stadium=c(lm.get('stadium'))))
def record_rec(tm):
    g = _sg[(_sg.season == season) & (_sg.game_type == 'REG') & ((_sg.home_team == tm) | (_sg.away_team == tm))].sort_values('week')
    conf, div = T[tm]['conf'], T[tm]['div']; rec = {}; pf = pa = 0; seq = []
    for r in g.itertuples():
        home = r.home_team == tm; opp = r.away_team if home else r.home_team
        s, o = (int(r.home_score), int(r.away_score)) if home else (int(r.away_score), int(r.home_score)); i = 0 if s > o else (1 if s < o else 2)
        pf += s; pa += o; seq.append('WLT'[i])
        for k in ['all', 'home' if home else 'away'] + (['div'] if T.get(opp, {}).get('div') == div else []) + (['conf'] if T.get(opp, {}).get('conf') == conf else ['nonconf']):
            rec.setdefault(k, [0, 0, 0])[i] += 1
    k = 0
    for x in reversed(seq):
        if x == seq[-1]: k += 1
        else: break
    return dict(rec=rec, pf=pf, pa=pa, g=len(seq), last5=''.join(seq[-5:]), streak=(seq[-1] + str(k)) if seq else '')
_pairs = {}
for gl in weeks.values():
    for gm in gl:
        key = '-'.join(sorted((gm['away'], gm['home'])))
        if key not in _pairs:
            s_ = series_rec(*sorted((gm['away'], gm['home'])))
            if s_: _pairs[key] = s_
json.dump(clean(dict(season=season, first=int(_sg.season.min()) if len(_sg) else None, pairs=_pairs, records={t: record_rec(t) for t in T})), open(f'{out}/series.json', 'w'), separators=(',', ':'))
print('series:', len(_pairs), 'pairs since', int(_sg.season.min()) if len(_sg) else '-', '; records for', len(T), 'teams')

# ---------------------------------------------------------------- movers (SCOPE §22): who moved in the last full week, against his own season
MV_FLOOR = {'snaps': 12.0, 'targets': 6.0, 'epa': 4.0}; MV_MING = 2; MV_PER = 5; MV_DEBUT = 25; MV_START = 50; MV_PRIOR = 30
done = [int(w) for w, gl in weeks.items() if gl and all(g['status'] == 'final' for g in gl)]
mv_week = max(done) if done else None
def mover_rows(mv_week):
    rows = []; played_n = 0
    for t, pl in team_players.items():
        for p in pl:
            wk = {int(w['week']): w for w in p['weeks']}; sn = {int(k): v for k, v in p['snaps'].items()}
            played = sorted(set(wk) | set(sn))
            if mv_week not in played: continue
            played_n += 1
            prior = [w for w in played if w < mv_week]
            wrow = wk.get(mv_week); tm_wk = (wrow or {}).get('team') or p['snapteam'].get(str(mv_week)) or t
            opp = (wrow or {}).get('opponent_team') or next((g['away'] if g['home'] == tm_wk else g['home'] for g in weeks.get(str(mv_week), []) if tm_wk in (g['home'], g['away'])), None)
            base = dict(id=p['id'], name=p['name'], team=tm_wk, pos=p['pos'], num=p['num'], photo=p['photo'], g=len(prior), opp=opp)  # the team he played for that week (a traded player's earlier weeks keep the old team)
            def val(kind, w):
                r = wk.get(w)
                if kind == 'snaps': return sn.get(w)
                if r is None: return 0.0
                if kind == 'targets': return 100 * _num(r.get('target_share'))
                if p['pos'] == 'QB': return _num(r.get('passing_epa'))
                if p['pos'] in ('RB', 'FB'): return _num(r.get('rushing_epa')) + _num(r.get('receiving_epa'))
                return _num(r.get('receiving_epa'))
            now_sn = sn.get(mv_week)
            if played[0] == mv_week and now_sn is not None and now_sn >= MV_DEBUT: rows.append(('face', dict(base, kind='debut', now=now_sn)))
            elif prior and now_sn is not None and now_sn >= MV_START and max([sn.get(w) or 0 for w in prior]) <= MV_PRIOR: rows.append(('face', dict(base, kind='first start', now=now_sn, before=max(sn.get(w) or 0 for w in prior))))
            if len(prior) < MV_MING: continue
            for k in MV_FLOOR:
                if k == 'targets' and p['pos'] == 'QB': continue
                now = val(k, mv_week)
                if now is None: continue
                pv = [v for v in (val(k, w) for w in prior) if v is not None]
                if not pv: continue
                before = sum(pv) / len(pv); delta = now - before
                if abs(delta) < MV_FLOOR[k]: continue
                series = [(None if w not in played else val(k, w)) for w in range(1, mv_week + 1)]
                rows.append((k, dict(base, before=round(before, 1), now=round(now, 1), delta=round(delta, 1), s=[None if v is None else round(v, 1) for v in series])))
    return rows, played_n
def movers_for(w):
    """The movers of week w (SCOPE §22), against each player's games before it; the week in review (§40) keeps every complete week's."""
    mrows, mv_n = mover_rows(w)
    m = dict(season=season, week=w, n=mv_n, faces=[r for k, r in mrows if k == 'face'])
    for k in MV_FLOOR:
        rs = [r for kk, r in mrows if kk == k]
        m[k] = dict(up=sorted([r for r in rs if r['delta'] > 0], key=lambda r: -r['delta'])[:MV_PER], down=sorted([r for r in rs if r['delta'] < 0], key=lambda r: r['delta'])[:MV_PER])
    return m
if mv_week:
    movers = movers_for(mv_week)
    json.dump(clean(movers), open(f'{out}/players/movers.json', 'w'), separators=(',', ':'))

# ---------------------------------------------------------------- career (SCOPE §24): season totals per player, regular season only
# data/career/{year}.json is built once per finished season from stats_player_week_{year}.csv.gz and never rebuilt; this season comes from the weekly stats already loaded.
import urllib.request, gzip, io
CAREER_FROM = 1999
CAREER_SUM = ['completions', 'attempts', 'passing_yards', 'passing_tds', 'passing_interceptions', 'sacks_suffered', 'passing_epa', 'carries', 'rushing_yards', 'rushing_tds', 'rushing_epa',
              'receptions', 'targets', 'receiving_yards', 'receiving_tds', 'receiving_epa', 'receiving_first_downs', 'receiving_air_yards', 'receiving_yards_after_catch']
def season_totals(wk):
    """{player id: season row} from a weekly stats frame: games, last team, sums, mean target share."""
    if not len(wk): return {}
    if 'season_type' in wk.columns: wk = wk[wk.season_type == 'REG']
    tcol = 'team' if 'team' in wk.columns else 'recent_team'; out = {}
    for pid, g in wk.sort_values('week').groupby('player_id'):
        row = dict(season=int(g.season.iloc[0]), g=int(len(g)), team=str(g[tcol].iloc[-1]), teams=[str(x) for x in dict.fromkeys(g[tcol].astype(str))],
                   name=c(g.player_display_name.iloc[-1]) if 'player_display_name' in g.columns else None, pos=c(g.position.iloc[-1]) if 'position' in g.columns else None)
        for k in CAREER_SUM:
            v = float(g[k].fillna(0).sum()) if k in g.columns else 0.0
            row[k] = round(v, 2) if 'epa' in k else int(round(v))
        ts = g['target_share'].dropna() if 'target_share' in g.columns else []
        row['tshare'] = round(float(ts.mean()), 4) if len(ts) else None
        out[pid] = row
    return out
os.makedirs(f'{out}/career', exist_ok=True)
career_years = {}
for y in range(CAREER_FROM, season):
    cp = f'{out}/career/{y}.json'
    if os.path.exists(cp):
        career_years[y] = json.load(open(cp)); continue
    try:
        raw = urllib.request.urlopen(f'https://github.com/nflverse/nflverse-data/releases/download/stats_player/stats_player_week_{y}.csv.gz', timeout=120).read()
        wk = pd.read_csv(io.BytesIO(gzip.decompress(raw)), low_memory=False)
        career_years[y] = season_totals(wk)
        json.dump(clean(career_years[y]), open(cp, 'w'), separators=(',', ':'))
        print('career: built', y, len(career_years[y]), 'players')
    except Exception as e:
        print('career: skipped', y, repr(e)[:120])
career_now = season_totals(stats) if len(stats) else {}
for t, pl in team_players.items():
    rows = {}
    for p in pl:
        hist = [career_years[y][p['id']] for y in sorted(career_years) if p['id'] in career_years[y]]
        if p['id'] in career_now: hist.append(career_now[p['id']])
        if hist: rows[p['id']] = [{k: v for k, v in r.items() if k not in ('name', 'pos')} for r in hist]
    os.makedirs(f'{out}/players/career', exist_ok=True)
    json.dump(clean(dict(season=season, team=t, through=through_week, players=rows)), open(f'{out}/players/career/{t}.json', 'w'), separators=(',', ':'))

# ---- kickers (SCOPE §47): players/kickers.json, every kicker's page in one file, with the league ranks behind it.
# Careers come from career/k{year}.json (tools/kick_career.py, built once per finished season); this season from the plays above.
from kick_career import fetch_year as k_fetch_year
k_years = {}
for y in range(CAREER_FROM, season):
    cp = f'{out}/career/k{y}.json'
    if os.path.exists(cp): k_years[y] = json.load(open(cp)); continue
    try:
        s_ = k_fetch_year(y)
        if s_ is None: continue
        k_years[y] = s_; json.dump(s_, open(cp, 'w'), separators=(',', ':')); print('career: built kickers', y, len(s_))
    except Exception as e:
        print('career: skipped kickers', y, repr(e)[:120])
for kid, k in kickers.items():
    hist = [dict(k_years[y][kid]) for y in sorted(k_years) if kid in k_years[y]]
    hist.append(dict(season=season, team=k['team'], g=k['g'], fgm=k['fgm'], fga=k['fga'], lng=k['lng'], f50=[k['by'][3][0] + k['by'][4][0], k['by'][3][1] + k['by'][4][1]], pm=k['pat'][0], pa=k['pat'][1]))
    k['career'] = hist
if kickers:
    k_league = [[0, 0] for _ in K_RANGES]
    for k in kickers.values():
        for i_, b_ in enumerate(k['by']): k_league[i_][0] += b_[0]; k_league[i_][1] += b_[1]
    json.dump(clean(dict(season=season, through=through_week, curve=list(K_CURVE), ranges=[r_[0] for r_ in K_RANGES], league=k_league,
                         n=sum(1 for k in kickers.values() if k['q']), dist=k_dist, kickers={kid: {x: v for x, v in k.items() if x not in ('games_',)} for kid, k in kickers.items()})),
              open(f'{out}/players/kickers.json', 'w'), separators=(',', ':'))
    print('kickers.json:', len(kickers), 'kickers,', os.path.getsize(f'{out}/players/kickers.json') // 1024, 'KB')

# ---------------------------------------------------------------- the defensive half (SCOPE §39): defense/{TEAM}.json, defense/league.json, plays/def/{TEAM}.json
# Every figure is the defense's: plays it defended (regular season), FTN's blitz, rusher and box counts, PFR's coverage and pressure charting
# per defender, nflverse's defender stat lines and snap counts. Ranks put 1st the best defense (or, for style figures, the most).
os.makedirs(os.path.join(out, 'defense'), exist_ok=True); os.makedirs(os.path.join(out, 'plays', 'def'), exist_ok=True)
if have_pbp:
    _nan = lambda v: v is None or (isinstance(v, float) and v != v)
    DF_ = lambda v: None if _nan(v) else float(v)
    DI_ = lambda v: 0 if _nan(v) else int(float(v))
    _cols = ['game_id', 'play_id', 'week', 'posteam', 'defteam', 'play_type', 'two_point_attempt', 'qb_dropback', 'rush_attempt', 'pass_attempt', 'qb_scramble', 'qb_spike', 'qb_kneel',
             'down', 'ydstogo', 'yardline_100', 'epa', 'success', 'yards_gained', 'first_down', 'touchdown', 'interception', 'fumble_lost', 'sack', 'qb_hit', 'air_yards', 'pass_location',
             'run_location', 'run_gap', 'complete_pass', 'xpass', 'cpoe', 'fixed_drive', 'fixed_drive_result', 'drive_inside20', 'half_seconds_remaining', 'score_differential',
             'receiver_player_id', 'rusher_player_id', 'penalty', 'penalty_team', 'penalty_yards', 'first_down_penalty', 'wp']
    _src = df[df.season_type == 'REG'] if 'season_type' in df.columns else df
    DP = _src[[c_ for c_ in _cols if c_ in _src.columns]].to_dict('records')
    DSN = [x for x in DP if x['play_type'] in ('pass', 'run') and DI_(x.get('two_point_attempt')) != 1 and DI_(x.get('qb_spike')) != 1 and DI_(x.get('qb_kneel')) != 1 and DF_(x['epa']) is not None]
    DTEAMS = sorted(T)
    FT = {}
    if env('DBD_FTN'):
        for x in pd.read_csv(env('DBD_FTN'), low_memory=False, usecols=['nflverse_game_id', 'nflverse_play_id', 'n_blitzers', 'n_pass_rushers', 'n_defense_box', 'is_play_action', 'is_screen_pass', 'is_motion']).itertuples():
            FT[(x.nflverse_game_id, int(x.nflverse_play_id))] = x
    def d_agg(rows):
        n = len(rows); db = [p for p in rows if DI_(p['qb_dropback']) == 1]; ru = [p for p in rows if DI_(p['rush_attempt']) == 1 and DI_(p['qb_scramble']) != 1]
        e = lambda L: sum(DF_(p['epa']) for p in L) / len(L) if L else None
        third = [p for p in rows if DI_(p['down']) == 3]
        return dict(n=n, epa=e(rows), sr=sum(DI_(p['success']) for p in rows) / n if n else None, ypp=sum(DI_(p['yards_gained']) for p in rows) / n if n else None,
                    expl=sum(1 for p in rows if (p['play_type'] == 'pass' and DI_(p['yards_gained']) >= 20) or (p['play_type'] == 'run' and DI_(p['yards_gained']) >= 10)) / n if n else None,
                    pepa=e(db), repa=e(ru), ypc=sum(DI_(p['yards_gained']) for p in ru) / len(ru) if ru else None,
                    sack=sum(DI_(p['sack']) for p in db) / len(db) if db else None, hit=sum(DI_(p['qb_hit']) for p in db) / len(db) if db else None,
                    intr=sum(DI_(p['interception']) for p in db) / len(db) if db else None,
                    third=sum(1 for p in third if DI_(p['first_down']) == 1 or DI_(p['touchdown']) == 1) / len(third) if third else None, ndb=len(db), nru=len(ru))
    DEPTH = (('bh', lambda a: a < 0), ('sh', lambda a: 0 <= a < 10), ('in', lambda a: 10 <= a < 20), ('dp', lambda a: a >= 20))
    def d_grid(rows):
        pa = [p for p in rows if DI_(p['pass_attempt']) == 1 and DI_(p['sack']) != 1 and DF_(p['air_yards']) is not None and p['pass_location'] in ('left', 'middle', 'right')]
        g_ = {}
        for dk, f in DEPTH:
            for loc in ('left', 'middle', 'right'):
                c_ = [p for p in pa if f(DF_(p['air_yards'])) and p['pass_location'] == loc]
                g_[dk + '.' + loc] = [len(c_), sum(DF_(p['epa']) for p in c_) / len(c_) if c_ else None, sum(DI_(p['complete_pass']) for p in c_) / len(c_) if c_ else None]
        return g_, len(pa)
    LANES = (('le', 'left', 'end'), ('lt', 'left', 'tackle'), ('lg', 'left', 'guard'), ('mid', 'middle', ''), ('rg', 'right', 'guard'), ('rt', 'right', 'tackle'), ('re', 'right', 'end'))
    def d_lanes(rows):
        ru = [p for p in rows if DI_(p['rush_attempt']) == 1 and DI_(p['qb_scramble']) != 1 and isinstance(p['run_location'], str)]
        l_ = {}
        for k_, loc, gap in LANES:
            c_ = [p for p in ru if p['run_location'] == loc and (loc == 'middle' or p['run_gap'] == gap)]
            l_[k_] = [len(c_), sum(DI_(p['yards_gained']) for p in c_) / len(c_) if c_ else None, sum(DF_(p['epa']) for p in c_) / len(c_) if c_ else None, sum(DI_(p['success']) for p in c_) / len(c_) if c_ else None]
        return l_, len(ru)
    def d_sit(rows):
        o_ = {}; e = lambda L: sum(DF_(p['epa']) for p in L) / len(L) if L else None
        for dn in (1, 2, 3):
            c_ = [p for p in rows if DI_(p['down']) == dn]; o_['d%d' % dn] = [len(c_), e(c_), sum(DI_(p['success']) for p in c_) / len(c_) if c_ else None]
        for k_, f in (('3s', lambda y: y <= 3), ('3m', lambda y: 4 <= y <= 6), ('3l', lambda y: y >= 7)):
            c_ = [p for p in rows if DI_(p['down']) == 3 and f(DI_(p['ydstogo']))]; o_[k_] = [len(c_), sum(1 for p in c_ if DI_(p['first_down']) == 1 or DI_(p['touchdown']) == 1) / len(c_) if c_ else None]
        c_ = [p for p in rows if DF_(p['yardline_100']) is not None and DF_(p['yardline_100']) <= 20]; o_['rz'] = [len(c_), e(c_), sum(DI_(p['touchdown']) for p in c_) / len(c_) if c_ else None]
        c_ = [p for p in rows if DF_(p['half_seconds_remaining']) is not None and DF_(p['half_seconds_remaining']) <= 120]; o_['2m'] = [len(c_), e(c_)]
        for k_, f in (('lead', lambda v: v < 0), ('close', lambda v: -8 <= v <= 8), ('trail', lambda v: v > 8)):  # score_differential is the offense's: negative means the defense leads
            c_ = [p for p in rows if DF_(p['score_differential']) is not None and f(DF_(p['score_differential']))]; o_[k_] = [len(c_), e(c_)]
        return o_
    def d_style(rows):
        e = lambda L: sum(DF_(p['epa']) for p in L) / len(L) if L else None
        ypc = lambda L: sum(DI_(p['yards_gained']) for p in L) / len(L) if L else None
        ft = lambda p: FT.get((p['game_id'], DI_(p['play_id'])))
        db = [(p, ft(p)) for p in rows if DI_(p['qb_dropback']) == 1]; db = [(p, f) for p, f in db if f is not None and not _nan(f.n_pass_rushers)]
        bz = [p for p, f in db if DI_(f.n_blitzers) > 0]; nb = [p for p, f in db if DI_(f.n_blitzers) == 0]
        ru = [(p, ft(p)) for p in rows if DI_(p['rush_attempt']) == 1 and DI_(p['qb_scramble']) != 1]; ru = [(p, f) for p, f in ru if f is not None and not _nan(f.n_defense_box)]
        heavy = [p for p, f in ru if DI_(f.n_defense_box) >= 8]; light = [p for p, f in ru if DI_(f.n_defense_box) <= 6]
        allp = [(p, ft(p)) for p in rows]; allp = [(p, f) for p, f in allp if f is not None]
        yes = lambda v: v in (True, 1, 'TRUE', 'True', '1') or (isinstance(v, float) and v == 1.0)
        passes = [p for p, f in allp if DI_(p['pass_attempt']) == 1]
        pa = [p for p, f in allp if yes(f.is_play_action) and DI_(p['pass_attempt']) == 1]; scr = [p for p, f in allp if yes(f.is_screen_pass)]; mot = [p for p, f in allp if yes(f.is_motion)]
        neutral = [p for p in rows if DI_(p['down']) in (1, 2) and DF_(p.get('wp')) is not None and 0.2 <= DF_(p['wp']) <= 0.8 and DF_(p.get('xpass')) is not None and DF_(p['half_seconds_remaining']) is not None and DF_(p['half_seconds_remaining']) > 120]
        rushers = [DI_(f.n_pass_rushers) for p, f in db]; cp_ = [DF_(p.get('cpoe')) for p in rows if DF_(p.get('cpoe')) is not None]
        return dict(n_db=len(db), blitz=len(bz) / len(db) if db else None, rush=sum(rushers) / len(rushers) if rushers else None, four=sum(1 for x in rushers if x <= 4) / len(rushers) if rushers else None,
                    e_bz=e(bz), e_nb=e(nb), box=sum(DI_(f.n_defense_box) for p, f in ru) / len(ru) if ru else None, heavy=len(heavy) / len(ru) if ru else None, ypc_h=ypc(heavy), ypc_l=ypc(light),
                    pa=len(pa) / len(passes) if passes else None, e_pa=e(pa), scr=len(scr) / len(allp) if allp else None, e_scr=e(scr), mot=len(mot) / len(allp) if allp else None, e_mot=e(mot),
                    proe=(sum(1 for p in neutral if DI_(p['qb_dropback']) == 1) / len(neutral) - sum(DF_(p['xpass']) for p in neutral) / len(neutral)) if neutral else None,
                    cpoe=sum(cp_) / len(cp_) if cp_ else None)
    DD = {t: dict(all=d_agg([p for p in DSN if p['defteam'] == t])) for t in DTEAMS}
    DLG = dict(all=d_agg(DSN)); DLG['grid'], _ = d_grid(DSN); DLG['lanes'], _ = d_lanes(DSN); DLG['sit'] = d_sit(DSN); DLG['style'] = d_style(DSN)
    OFFE = {t: (lambda L: sum(DF_(p['epa']) for p in L) / len(L) if L else None)([p for p in DSN if p['posteam'] == t]) for t in DTEAMS}
    _fin = sched[sched.home_score.notna() & (sched.game_type == 'REG')] if 'game_type' in sched.columns else sched[sched.home_score.notna()]
    _names = dict(zip(_r.gsis_id, _r.full_name))
    for t in DTEAMS:
        x_ = DD[t]; rows = [p for p in DSN if p['defteam'] == t]
        dr = {}
        for p in DP:
            if p['defteam'] == t and not _nan(p.get('fixed_drive')): dr[(p['game_id'], p['fixed_drive'])] = (p.get('fixed_drive_result'), DI_(p.get('drive_inside20')))
        rz = [v for v in dr.values() if v[1] == 1]
        x_['drives'] = len(dr); x_['ppd'] = sum(7 if v[0] == 'Touchdown' else (3 if v[0] == 'Field goal' else 0) for v in dr.values()) / len(dr) if dr else None
        x_['rz_td'] = sum(1 for v in rz if v[0] == 'Touchdown') / len(rz) if rz else None; x_['rz_n'] = len(rz)
        tk = [p for p in DP if p['defteam'] == t and (DI_(p['interception']) == 1 or DI_(p['fumble_lost']) == 1)]
        x_['take'] = len(tk); x_['int'] = sum(1 for p in tk if DI_(p['interception']) == 1); x_['fum'] = x_['take'] - x_['int']
        pen = [p for p in DP if DI_(p.get('penalty')) == 1 and p.get('penalty_team') == t and p['defteam'] == t]  # its own penalties while defending, not its offense's (Greptile)
        x_['pen'] = len(pen); x_['pen_yds'] = sum(DI_(p.get('penalty_yards')) for p in pen); x_['pen_fd'] = sum(1 for p in pen if DI_(p.get('first_down_penalty')) == 1)
        gl = [g for g in _fin.itertuples() if t in (g.home_team, g.away_team)]
        x_['g'] = len(gl); x_['pa'] = sum(int(g.away_score if g.home_team == t else g.home_score) for g in gl)
        x_['w'] = sum(1 for g in gl if (g.home_score if g.home_team == t else g.away_score) > (g.away_score if g.home_team == t else g.home_score))
        x_['l'] = sum(1 for g in gl if (g.home_score if g.home_team == t else g.away_score) < (g.away_score if g.home_team == t else g.home_score)); x_['t'] = x_['g'] - x_['w'] - x_['l']
        x_['pa_pg'] = x_['pa'] / x_['g'] if x_['g'] else None; x_['take_pg'] = x_['take'] / x_['g'] if x_['g'] else None
        wk_ = []
        for gid in sorted({p['game_id'] for p in rows}, key=lambda g_: int(str(g_).split('_')[1])):
            gr_ = [p for p in rows if p['game_id'] == gid]; opp = gr_[0]['posteam']
            orows = [p for p in DSN if p['posteam'] == opp and p['game_id'] != gid]; oe = sum(DF_(p['epa']) for p in orows) / len(orows) if orows else None
            g = next((g for g in gl if g.game_id == gid), None); a_ = d_agg(gr_)
            wk_.append(dict(gid=gid, wk=int(str(gid).split('_')[1]), opp=opp, home=bool(g is not None and g.home_team == t), epa=a_['epa'], oe=oe, n=a_['n'],
                            pa=(int(g.away_score if g.home_team == t else g.home_score) if g is not None else None), pf=(int(g.home_score if g.home_team == t else g.away_score) if g is not None else None)))
        x_['weeks'] = wk_
        adj = [w['epa'] - w['oe'] for w in wk_ if w['oe'] is not None]; x_['adj'] = sum(adj) / len(adj) if adj else None
        so = [w['oe'] for w in wk_ if w['oe'] is not None]; x_['sos'] = sum(so) / len(so) if so else None
        x_['grid'], x_['grid_n'] = d_grid(rows); x_['lanes'], x_['lanes_n'] = d_lanes(rows); x_['sit'] = d_sit(rows); x_['style'] = d_style(rows)
        who = defaultdict(lambda: [None, None, 0, 0.0, 0, 0])
        for p in rows:
            if DI_(p['pass_attempt']) == 1 and isinstance(p['receiver_player_id'], str): pid = p['receiver_player_id']
            elif DI_(p['rush_attempt']) == 1 and DI_(p['qb_scramble']) != 1 and isinstance(p['rusher_player_id'], str): pid = p['rusher_player_id']
            else: continue
            w = who[pid]; w[0] = _names.get(pid); w[1] = p['posteam']; w[2] += DI_(p['yards_gained']); w[3] += DF_(p['epa']); w[4] += 1; w[5] += DI_(p['touchdown'])
        x_['who'] = [[k_] + v for k_, v in sorted(who.items(), key=lambda kv: -kv[1][3]) if v[0]][:6]
    # pressure, coverage and missed tackles from PFR's defensive charting; defenders from the stat lines, PFR and snap counts
    PFRD = pd.read_csv(env('DBD_PFRD'), low_memory=False) if env('DBD_PFRD') else pd.DataFrame()
    if len(PFRD) and 'game_type' in PFRD.columns: PFRD = PFRD[PFRD.game_type == 'REG']
    _pfrid = {r_.gsis_id: r_.pfr_id for r_ in _r.itertuples() if isinstance(getattr(r_, 'pfr_id', None), str)}
    _ros = {r_.gsis_id: r_ for r_ in _r.itertuples()}
    _sn = snaps_all[snaps_all.game_type == 'REG'] if len(snaps_all) and 'game_type' in snaps_all.columns else snaps_all
    for t in DTEAMS:
        x_ = DD[t]; pf_t = PFRD[PFRD.team == t] if len(PFRD) else PFRD
        x_['pressures'] = int(pf_t.def_pressures.fillna(0).sum()) if len(pf_t) else None
        x_['press'] = x_['pressures'] / x_['all']['ndb'] if x_['pressures'] is not None and x_['all']['ndb'] else None
        x_['mtk'] = int(pf_t.def_missed_tackles.fillna(0).sum()) if len(pf_t) else None; x_['tkl'] = int(pf_t.def_tackles_combined.fillna(0).sum()) if len(pf_t) else None
        x_['mtr'] = x_['mtk'] / (x_['mtk'] + x_['tkl']) if x_['mtk'] is not None and (x_['mtk'] + x_['tkl']) else None
        st_t = stats[(stats.team == t) & stats.position_group.isin(['DL', 'LB', 'DB'])] if len(stats) and 'position_group' in stats.columns else pd.DataFrame()
        defs = {}
        for w in st_t.itertuples():
            d_ = defs.setdefault(w.player_id, dict(id=w.player_id, name=w.player_display_name, pos=w.position, grp=w.position_group, num=c(getattr(_ros.get(w.player_id), 'jersey_number', None)),
                                                    g=0, tkl=0, tfl=0, sk=0.0, qbh=0, int=0, pd=0, ff=0, sw={},
                                                    photo=(lambda u_: u_ if isinstance(u_, str) and u_.startswith('https://') else None)(getattr(_ros.get(w.player_id), 'headshot_url', None))))  # his headshot and his sacks by week, for the social graphics (SCOPE §85)
            d_['g'] += 1; d_['tkl'] += DI_(w.def_tackles_solo) + DI_(w.def_tackle_assists); d_['tfl'] += DI_(w.def_tackles_for_loss); d_['sk'] += DF_(w.def_sacks) or 0.0
            if DF_(w.def_sacks): d_['sw'][str(int(w.week))] = d_['sw'].get(str(int(w.week)), 0.0) + float(DF_(w.def_sacks))
            d_['qbh'] += DI_(w.def_qb_hits); d_['int'] += DI_(w.def_interceptions); d_['pd'] += DI_(w.def_pass_defended); d_['ff'] += DI_(w.def_fumbles_forced)
        for d_ in defs.values():
            pid_ = _pfrid.get(d_['id'])
            pr = pf_t[pf_t.pfr_player_id == pid_] if pid_ and len(pf_t) and 'pfr_player_id' in pf_t.columns else (pf_t[pf_t.pfr_player_name == d_['name']] if len(pf_t) else pf_t)
            d_['prs'] = int(pr.def_pressures.fillna(0).sum()) if len(pr) else 0; d_['tgt'] = int(pr.def_targets.fillna(0).sum()) if len(pr) else 0
            d_['cmp'] = int(pr.def_completions_allowed.fillna(0).sum()) if len(pr) else 0; d_['yds'] = int(pr.def_yards_allowed.fillna(0).sum()) if len(pr) else 0
            d_['tda'] = int(pr.def_receiving_td_allowed.fillna(0).sum()) if len(pr) else 0; d_['mt'] = int(pr.def_missed_tackles.fillna(0).sum()) if len(pr) else 0
            rv = pr[pr.def_passer_rating_allowed.notna() & (pr.def_targets.fillna(0) > 0)] if len(pr) else pr
            d_['rate'] = round(float((rv.def_passer_rating_allowed * rv.def_targets).sum() / rv.def_targets.sum()), 1) if len(rv) else None  # PFR's weekly ratings, weighted by targets
            s_ = _sn[(_sn.pfr_player_id == pid_) & (_sn.team == t)] if pid_ and len(_sn) and 'pfr_player_id' in _sn.columns else (_sn[(_sn.player == d_['name']) & (_sn.team == t)] if len(_sn) else _sn)
            d_['snap'] = int(round(100 * float(s_.defense_pct.fillna(0).sum()) / max(1, x_['g']))) if len(s_) else 0
        x_['defenders'] = sorted(defs.values(), key=lambda d_: (-d_['snap'], -d_['tkl']))
    # ranks among the 32 (1 = the best defense), the distributions behind the Scorecard bars, and the style ranks (1 = the most)
    def dclean(o):  # clean() and lists too: the grid, lanes and situations are lists of floats
        if isinstance(o, dict): return {k_: dclean(v) for k_, v in o.items()}
        if isinstance(o, (list, tuple)): return [dclean(v) for v in o]
        if isinstance(o, float): return None if o != o else round(o, 4)
        return o
    D_KEYS = dict(epa=0, sr=0, ypp=0, expl=0, pepa=0, repa=0, ypc=0, third=0, sack=1, hit=1, intr=1)   # 1: higher is better for the defense
    D_EXTRA = dict(ppd=0, rz_td=0, press=1, adj=0, take_pg=1, pa_pg=0, mtr=0)
    dget = lambda t, k: DD[t]['all'][k] if k in D_KEYS else DD[t].get(k)
    D_RANK = {t: {} for t in DTEAMS}; D_DIST = {}; D_VALS = {}
    for k_, hib in list(D_KEYS.items()) + list(D_EXTRA.items()):
        vals = [(t, dget(t, k_)) for t in DTEAMS if dget(t, k_) is not None]
        for i_, (t, _) in enumerate(sorted(vals, key=lambda tv: -tv[1] if hib else tv[1])): D_RANK[t][k_] = i_ + 1
        D_DIST[k_] = sorted(v for _, v in vals); D_VALS[k_] = {t: v for t, v in vals}
    S_KEYS = ('blitz', 'rush', 'four', 'e_bz', 'e_nb', 'box', 'heavy', 'ypc_h', 'ypc_l', 'pa', 'e_pa', 'scr', 'e_scr', 'mot', 'e_mot', 'proe', 'cpoe')
    S_VALS = {k_: {t: DD[t]['style'][k_] for t in DTEAMS if DD[t]['style'].get(k_) is not None} for k_ in S_KEYS}
    for k_ in ('pen', 'sos'): S_VALS[k_] = {t: DD[t][k_] for t in DTEAMS if DD[t].get(k_) is not None}
    for t in DTEAMS:
        DD[t]['rank'] = D_RANK[t]
        json.dump(dclean(dict(season=season, through=through_week, team=t, **DD[t])), open(f'{out}/defense/{t}.json', 'w'), separators=(',', ':'))
    json.dump(dclean(dict(season=season, through=through_week, lg=DLG, rank=D_RANK, dist=D_DIST, vals=D_VALS, style=S_VALS, off_epa=OFFE, hib={**D_KEYS, **D_EXTRA})), open(f'{out}/defense/league.json', 'w'), separators=(',', ':'))
    # a page for every defender (SCOPE §101): defenders/index.json and defenders/{TEAM}.json, careers cached in career/d{year}.json
    import build_defenders
    build_defenders.build(out, season, through_week, df[[c_ for c_ in build_defenders.PBP_COLS if c_ in df.columns]], stats, PFRD, _sn, _r,
                          DRAFT, {r_['slug'] for r_ in index_rows}, json.load(open(f'{out}/schedule.json')))
    # the explorer's rows for the snaps each team defended, in the offense files' format
    for t in DTEAMS:
        gids = {p['game_id'] for p in DSN if p['defteam'] == t}
        drows = []
        for o_, pl_ in team_plays.items():
            if o_ == t: continue
            drows += [[r_[k_] for k_ in keys] for r_ in pl_ if r_['g'] in gids]
        drows.sort(key=lambda r_: int(str(r_[0]).split('_')[1]))  # schedule order; the sort is stable, so each game keeps its play order (Greptile)
        own = json.load(open(f'{out}/plays/{t}.json'))
        json.dump(dict(season=season, team=t, side='def', byes=own.get('byes', []), games=own.get('games', []), keys=keys, plays=drows), open(f'{out}/plays/def/{t}.json', 'w'), separators=(',', ':'))
    print('defense:', len(DTEAMS), 'teams; best', min(DTEAMS, key=lambda t: D_RANK[t]['epa']), round(DD[min(DTEAMS, key=lambda t: D_RANK[t]['epa'])]['all']['epa'], 3))

# ---------------------------------------------------------------- the week in review (SCOPE §40): week/w{N}.json, one file per week with a final game
# Read back from the files this build has already written (schedule, wp, box, plays and player files), so the page shows the same numbers
# as the game pages, box scores and player pages. A complete week also keeps its movers, so past weeks still have theirs.
import glob
os.makedirs(f'{out}/week', exist_ok=True)
def _wk_clock(el):  # regulation seconds elapsed -> "Q4 2:26"
    q = min(4, el // 900 + 1); r = 900 * q - el; return f'Q{q} {r // 60}:{r % 60:02d}'
def _wk_desc(d):
    d = wp_clean(d); d = _re.sub(r'\s*\([^)]*\)', '', d); d = _re.sub(r'\s+', ' ', d).strip()
    return d if len(d) <= 120 else d[:117].rsplit(' ', 1)[0] + '…'
def _wk_t(t):  # "00:03" -> "0:03", "12:06" stays
    t = str(t or ''); return t[1:] if t.startswith('0') and len(t) > 4 else t
_wkP = {}
for f_ in glob.glob(f'{out}/plays/[A-Z]*.json'):
    _wkP[os.path.basename(f_)[:-5]] = json.load(open(f_))
_wkIdx = {p_['id']: p_ for p_ in json.load(open(f'{out}/players/index.json'))['players']} if os.path.exists(f'{out}/players/index.json') else {}
_wkPl = {t_: pl_ for t_, pl_ in team_players.items()}
# every team's EPA a play by week, offense, from the play files (scrambles and sacks included, as the explorer counts them)
_wkSeason = {}
for t_, P_ in _wkP.items():
    K_ = {k: i for i, k in enumerate(P_['keys'])}; wk_of = {g_['id']: g_['week'] for g_ in P_['games']}
    for row in P_['plays']:
        e_ = row[K_['epa']]
        if e_ is None: continue
        ss = _wkSeason.setdefault(t_, {}).setdefault(wk_of.get(row[K_['g']]), [0, 0.0, 0]); ss[0] += 1; ss[1] += e_; ss[2] += row[K_['succ']] or 0
_wk_done = []
for wk_s, gl_ in sorted(weeks.items(), key=lambda x: int(x[0])):
    N = int(wk_s)
    if not any(g_['status'] == 'final' for g_ in gl_): continue
    WP_ = json.load(open(f'{out}/wp/w{N}.json'))['games'] if os.path.exists(f'{out}/wp/w{N}.json') else {}
    BX_ = json.load(open(f'{out}/box/w{N}.json')) if os.path.exists(f'{out}/box/w{N}.json') else {'keys': [], 'games': {}}
    opp_ = {}
    for g_ in gl_: opp_[g_['away']] = g_['home']; opp_[g_['home']] = g_['away']
    G_ = []; swings_ = []
    for g_ in gl_:
        r_ = dict(id=g_['id'], away=g_['away'], home=g_['home'], day=g_.get('day'), date=g_.get('date'), time=g_.get('time'), spread=g_.get('spread'), status=g_['status'], a=g_.get('away_score'), h=g_.get('home_score'))
        w_ = WP_.get(g_['id'])
        if g_['status'] == 'final' and w_ and w_.get('s'):
            s_ = w_['s']; hw = (r_['h'] or 0) > (r_['a'] or 0); tie = r_['h'] == r_['a']; win = None if tie else (g_['home'] if hw else g_['away'])
            ch = (lambda x: x) if hw else (lambda x: 1000 - x)
            pre_w = None if tie else ch(int(w_['pre'])); low = None if tie else min(ch(p_[1]) for p_ in s_)
            step = max(1, len(s_) // 40); sp = [s_[i][1] for i in range(0, len(s_), step)] + [s_[-1][1] if not w_['ot'] else 500]
            if not tie and not hw: sp = [1000 - x for x in sp]  # drawn from the winner's side
            lead = 0; lc = 0
            for p_ in s_:
                d_ = (p_[2] > p_[3]) - (p_[2] < p_[3])
                if d_ and lead and d_ != lead: lc += 1
                if d_: lead = d_
            top_ = [x for x in (w_.get('top') or []) if ' kneels ' not in x[3]]  # regulation ending tied moves the model to 50% on the kneel; not a play that swung it
            big = max(top_, key=lambda x: abs(x[1])) if top_ else None
            tags = []
            if win and pre_w < 500: tags.append(['upset', f'Upset · {round(pre_w / 10)}% at kickoff'])
            if win and low < 250: tags.append(['comeback', f'Comeback from {max(1, round(low / 10))}%'])
            if w_['ot']: tags.append(['ot', 'Overtime'])
            if win and low > 500 and not w_['ot']: tags.append(['wire', 'Led all the way'])
            if tie: tags.append(['tie', 'Tie'])
            r_.update(win=win, pre=int(w_['pre']), pre_w=pre_w, low=low, flips=w_.get('flips', 0), lc=lc, ot=bool(w_['ot']), tags=tags, spark=sp,
                      big=[round(abs(big[1]) / 10), _wk_clock(s_[big[0]][0]), g_['home'] if big[1] > 0 else g_['away']] if big else None,
                      drama=(1000 - (low if low is not None else 500)) + 120 * lc + 30 * w_.get('flips', 0) + (200 if w_['ot'] else 0))
            for x in top_:
                helped = g_['home'] if x[1] > 0 else g_['away']; before = s_[x[0]][1]
                swings_.append(dict(g=g_['id'], t=helped, b=x[2], c=_wk_clock(s_[x[0]][0]), d=x[3], v=round(abs(x[1]) / 10, 1), ba=round((before if helped == g_['home'] else 1000 - before) / 10)))  # b: the team with the ball (SCOPE §47)
        G_.append(r_)
    swings_.sort(key=lambda x: -x['v'])
    fin_ids = {g_['id'] for g_ in gl_ if g_['status'] == 'final'}
    # ---- the best plays by EPA
    ep_ = []
    for t_, P_ in _wkP.items():
        K_ = {k: i for i, k in enumerate(P_['keys'])}
        for row in P_['plays']:
            if row[K_['g']] not in fin_ids or row[K_['epa']] is None: continue
            ep_.append((row[K_['epa']], t_, row))
    ep_.sort(key=lambda x: -x[0]); plays_ = []
    for e_, t_, row in ep_[:10]:
        K_ = {k: i for i, k in enumerate(_wkP[t_]['keys'])}
        plays_.append(dict(t=t_, o=opp_.get(t_), g=row[K_['g']], c=f"Q{row[K_['q']]} {_wk_t(row[K_['t']])}", e=round(e_, 2), d=_wk_desc(row[K_['desc']]), pid=row[K_['pid']], pl=row[K_['pl']]))
    # ---- every offense and defense that played, against its usual
    teams_ = []
    for t_, wks in _wkSeason.items():
        if N not in wks or t_ not in opp_: continue
        g_ = next((x for x in G_ if t_ in (x['away'], x['home']) and x['status'] == 'final'), None)
        if not g_: continue
        n_, e_, sc_ = wks[N]; rest = [v for w2, v in wks.items() if w2 != N]; rn = sum(v[0] for v in rest); re_ = sum(v[1] for v in rest)
        o_ = opp_[t_]; dn, de = (_wkSeason.get(o_, {}).get(N) or [0, 0.0, 0])[:2]
        orest = []  # what offenses managed against this defense in its other games
        for t2, P2 in _wkP.items():
            for gm in P2['games']:
                if gm['opp'] == t_ and gm['week'] != N and gm['week'] in _wkSeason.get(t2, {}): orest.append(_wkSeason[t2][gm['week']])
        on, oe = sum(v[0] for v in orest), sum(v[1] for v in orest)
        pf, pa = (g_['h'], g_['a']) if g_['home'] == t_ else (g_['a'], g_['h'])
        teams_.append(dict(t=t_, o=o_, home=g_['home'] == t_, pf=pf, pa=pa, n=n_, epa=round(e_ / n_, 3), sr=round(sc_ / n_, 3), usual=round(re_ / rn, 3) if rn else None,
                           depa=round(de / dn, 3) if dn else None, dusual=round(oe / on, 3) if on else None))
    # ---- the players: lines from the box file (weekly stats, or the play-by-play when they lag), fantasy from the weekly lines
    bk = {x: i for i, x in enumerate(BX_['keys'])}; lines_ = []; pbp_g = set()
    for gid, gb in BX_['games'].items():
        for sd in ('away', 'home'):
            tb = gb[sd]; tm = tb['team']
            if tb.get('src') == 'pbp': pbp_g.add(gid)
            for L in tb['off']:
                v = lambda x: (L[bk[x]] or 0) if x in bk else 0
                ip = _wkIdx.get(L[bk['id']]) or {}
                ps = ip.get('pos') or L[bk['pos']]; ps = 'RB' if ps == 'FB' else ps
                if ps not in ('QB', 'RB', 'WR', 'TE'): continue
                pe, ru, rc = v('passing_epa'), v('rushing_epa'), v('receiving_epa')
                tot = pe + ru if ps == 'QB' else (ru + rc if ps == 'RB' else rc)
                if ps == 'QB': txt = f"{v('completions')}/{v('attempts')}, {v('passing_yards')} yds" + (f", {v('passing_tds')} TD" if v('passing_tds') else '') + (f", {v('passing_interceptions')} INT" if v('passing_interceptions') else '') + (f" · {v('carries')}-{v('rushing_yards')} rush" if v('carries') >= 3 else '')
                elif ps == 'RB': txt = f"{v('carries')} car, {v('rushing_yards')} yds" + (f", {v('rushing_tds')} TD" if v('rushing_tds') else '') + (f" · {v('receptions')}-{v('receiving_yards')} rec" if v('receptions') else '')
                else: txt = f"{v('receptions')}/{v('targets')}, {v('receiving_yards')} yds" + (f", {v('receiving_tds')} TD" if v('receiving_tds') else '')
                fstd = v('passing_yards') / 25 + 4 * v('passing_tds') - 2 * v('passing_interceptions') + (v('rushing_yards') + v('receiving_yards')) / 10 + 6 * (v('rushing_tds') + v('receiving_tds'))
                lines_.append(dict(id=L[bk['id']], n=ip.get('name') or L[bk['name']], t=tm, o=opp_.get(tm), pos=ps, num=ip.get('num'), ph=ip.get('photo'), e=round(tot, 1), x=txt,
                                   src=tb.get('src', 'stats'), f=[round(fstd, 1), round(fstd + v('receptions') / 2, 1), round(fstd + v('receptions'), 1)]))
    fan_ = {}
    for t_, pl_ in _wkPl.items():
        for p_ in pl_:
            if p_['pos'] not in ('QB', 'RB', 'WR', 'TE', 'FB'): continue
            for w2 in p_['weeks']:
                if int(w2.get('week') or 0) != N: continue
                std, ppr = _num(w2.get('fantasy_points')), _num(w2.get('fantasy_points_ppr')); tm = w2.get('team') or t_
                fan_[p_['id']] = dict(id=p_['id'], n=p_['name'], t=tm, o=opp_.get(tm), pos='RB' if p_['pos'] == 'FB' else p_['pos'], num=p_['num'], ph=p_['photo'], f=[round(std, 1), round((std + ppr) / 2, 1), round(ppr, 1)])
    for l_ in lines_:  # a game the weekly stats haven't posted: points from the box line, no fumbles or two-point tries until they do
        if l_['src'] == 'pbp' and l_['id'] not in fan_: fan_[l_['id']] = dict(id=l_['id'], n=l_['n'], t=l_['t'], o=l_['o'], pos=l_['pos'], num=l_['num'], ph=l_['ph'], f=l_['f'], est=1)
    fx_ = {fm: sorted(fan_.values(), key=lambda r: -r['f'][i])[:16] for i, fm in enumerate(('std', 'half', 'ppr'))}
    pl_top = {ps: [{k: l_[k] for k in ('id', 'n', 't', 'o', 'pos', 'num', 'ph', 'e', 'x')} for l_ in sorted([l_ for l_ in lines_ if l_['pos'] == ps], key=lambda r: -r['e'])[:8]] for ps in ('QB', 'RB', 'WR', 'TE')}
    nfin = len(fin_ids); complete = nfin == len(gl_)
    played_t = {g_['away'] for g_ in gl_} | {g_['home'] for g_ in gl_}
    rec = dict(season=season, week=N, n=len(gl_), fin=nfin, complete=complete, byes=sorted(set(T) - played_t), games=G_, swings=swings_[:10], plays=plays_, teams=teams_,
               players=pl_top, fx=fx_, pbp=sorted(pbp_g), movers=movers_for(N) if complete else None)
    json.dump(clean(rec), open(f'{out}/week/w{N}.json', 'w'), separators=(',', ':')); _wk_done.append(N)
print('week in review:', len(_wk_done), 'weeks', _wk_done[-3:])

# ---------------------------------------------------------------- the weekly fantasy page (SCOPE §78): fan/w{N}.json for the coming week, frozen at its first kickoff
import build_fan
build_fan.build(out)

# ---------------------------------------------------------------- the playoff seeds (SCOPE §88): playoffs.json, from nflverse's standings
import build_playoffs
build_playoffs.build(out, season)

# ---------------------------------------------------------------- the Power Rankings (SCOPE §106): rankings.json, a week's ranking frozen once its weekly post is up
import build_rankings
build_rankings.build(out, season)

# ---------------------------------------------------------------- manifest
files = {}
for root, dirs_, names in os.walk(out):
    if os.path.abspath(root) == os.path.abspath(out): dirs_[:] = [x for x in dirs_ if x != 'archive']  # archived seasons keep their own manifests (SCOPE §44)
    for n in sorted(names):
        if n == 'manifest.json' or not n.endswith('.json'): continue
        p = os.path.join(root, n); rel = os.path.relpath(p, out).replace(os.sep, '/')
        files[rel] = hashlib.sha1(open(p, 'rb').read()).hexdigest()
# the archived seasons the site can sync, each with its manifest's hash (tools/archive.py writes them)
archive_ = {}
if os.path.isdir(f'{out}/archive'):
    for s_ in sorted(os.listdir(f'{out}/archive')):
        if s_.isdigit() and os.path.exists(f'{out}/archive/{s_}/manifest.json'): archive_[s_] = hashlib.sha1(open(f'{out}/archive/{s_}/manifest.json', 'rb').read()).hexdigest()
json.dump(dict(season=season, week=week, through_week=through_week, built_at=datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'), files=files, archive=archive_),
          open(f'{out}/manifest.json', 'w'), indent=1)
print('ok', len(T), 'teams, season', season, 'week', week, 'through', through_week, 'pbp' if have_pbp else 'no pbp yet')
