"""Down by Down Power Rankings (SCOPE §106): data/rankings.json, one ranking per finished week, by a pure formula.

For each game: net = the offense's EPA a play minus the EPA a play its defense allowed (week/wN.json's epa and depa).
A team's efficiency is the weighted average of (net + the opponent's efficiency) over its games through the week, solved together
until it settles (so a game against a good team counts for more), with each week older counting 8% less (DECAY). It's shown x100:
points per 100 plays better than an average team. The record adds (win percentage - .500) x 20, up to 10 either way. A tie on the
rating (to one decimal) goes to the better record, then the team's letters.

A week's ranking goes up with that week's weekly post (the Tuesday after its last game, 8:00 AM Eastern, as DBD_Post::tuesday()), and
once that time has passed it is frozen: a later build keeps the numbers already published, so an nflverse correction never moves a
ranking people have seen. A week not yet published is worked out again on every build. Weeks 1 to 18 only; a new season starts over.

    rankings.json {season, formula, keys, weeks: {"12": {"pub": unix time, "rows": [[team, rating, eff, w, l, t, off rank, def rank,
                   last opponent or "", points for, points against], ... in rank order]}}}
"""
import datetime, glob, json, os
from zoneinfo import ZoneInfo

DECAY = 0.92
RECORD = 20
FORMULA = 1
LAST_WEEK = 18
KEYS = ['t', 'rating', 'eff', 'w', 'l', 'ties', 'off', 'def', 'opp', 'pf', 'pa']
ET = ZoneInfo('America/New_York')


def weeks_of(out):
    """{week: [team rows]} for every complete regular-season week file."""
    W = {}
    for f in glob.glob(os.path.join(out, 'week', 'w*.json')):
        try:
            w = json.load(open(f))
        except Exception:
            continue
        n = int(w.get('week') or 0)
        if 1 <= n <= LAST_WEEK and w.get('complete') and w.get('teams'):
            W[n] = w['teams']
    return W


def publish_time(out, n):
    """The Tuesday after week n's last game, 8:00 AM Eastern (DBD_Post::tuesday): a Monday game's Tuesday is the next day."""
    try:
        sched = json.load(open(os.path.join(out, 'schedule.json')))
    except Exception:
        return None
    dates = [g.get('date') for g in sched.get('weeks', {}).get(str(n), []) if g.get('date')]
    if not dates:
        return None
    d = datetime.date.fromisoformat(max(dates))
    ahead = (1 - d.weekday()) % 7 or 7  # strictly after: PHP's 'next tuesday' from noon of that day
    t = datetime.datetime.combine(d + datetime.timedelta(days=ahead), datetime.time(8, 0), tzinfo=ET)
    return int(t.timestamp())


def rank_week(W, n):
    """Week n's rows in rank order, from the games through week n."""
    games = {}
    for wk, rows in W.items():
        if wk > n:
            continue
        for x in rows:
            games.setdefault(x['t'], []).append(dict(week=wk, opp=x['o'], net=float(x['epa']) - float(x['depa']), epa=float(x['epa']), depa=float(x['depa']),
                                                     n=int(x.get('n') or 0), pf=int(x['pf']), pa=int(x['pa'])))
    if not games:
        return []
    plays = {(x['t'], wk): int(x.get('n') or 0) for wk, rows in W.items() if wk <= n for x in rows}
    r = {t: 0.0 for t in games}
    for _ in range(500):
        new = {}
        for t, gs in games.items():
            ws = [DECAY ** (n - g['week']) for g in gs]
            new[t] = sum(w * (g['net'] + r.get(g['opp'], 0.0)) for w, g in zip(ws, gs)) / sum(ws)
        m = sum(new.values()) / len(new)
        new = {t: v - m for t, v in new.items()}
        done = max(abs(new[t] - r[t]) for t in r) < 1e-10
        r = new
        if done:
            break
    rec = {}
    for t, gs in games.items():
        w = sum(1 for g in gs if g['pf'] > g['pa']); l = sum(1 for g in gs if g['pf'] < g['pa']); rec[t] = (w, l, len(gs) - w - l)
    pct = {t: (rec[t][0] + rec[t][2] / 2) / max(1, sum(rec[t])) for t in games}
    rating = {t: round(r[t] * 100 + (pct[t] - 0.5) * RECORD, 1) for t in games}
    # season-to-date EPA a play on each side (each game weighted by its plays), ranked 1 to 32
    off = {t: sum(g['epa'] * g['n'] for g in gs) / max(1, sum(g['n'] for g in gs)) for t, gs in games.items()}
    dfn = {t: sum(g['depa'] * plays.get((g['opp'], g['week']), 0) for g in gs) / max(1, sum(plays.get((g['opp'], g['week']), 0) for g in gs)) for t, gs in games.items()}
    orank = {t: i + 1 for i, t in enumerate(sorted(off, key=lambda t: -off[t]))}
    drank = {t: i + 1 for i, t in enumerate(sorted(dfn, key=lambda t: dfn[t]))}
    order = sorted(games, key=lambda t: (-rating[t], -pct[t], t))
    rows = []
    for t in order:
        lg = [g for g in games[t] if g['week'] == n]
        g = lg[0] if lg else None
        rows.append([t, rating[t], round(r[t] * 100, 1), rec[t][0], rec[t][1], rec[t][2], orank[t], drank[t],
                     g['opp'] if g else '', g['pf'] if g else 0, g['pa'] if g else 0])
    return rows


def build(out, season, now=None):
    now = int(now if now is not None else datetime.datetime.now(datetime.timezone.utc).timestamp())
    path = os.path.join(out, 'rankings.json')
    try:
        old = json.load(open(path))
    except Exception:
        old = {}
    keep = old.get('weeks', {}) if old.get('season') == season and old.get('formula') == FORMULA else {}
    W = weeks_of(out)
    weeks = {}
    for n in sorted(W):
        pub = publish_time(out, n)
        was = keep.get(str(n))
        if was and was.get('pub') and was['pub'] <= now:  # published: frozen
            weeks[str(n)] = was
            continue
        rows = rank_week(W, n)
        if rows:
            weeks[str(n)] = dict(pub=pub, rows=rows)
    json.dump(dict(season=season, formula=FORMULA, keys=KEYS, weeks=weeks), open(path, 'w'), separators=(',', ':'))
    frozen = sum(1 for n, v in weeks.items() if v.get('pub') and v['pub'] <= now)
    print('power rankings:', len(weeks), 'weeks,', frozen, 'published and frozen', ('; top ' + ', '.join(r[0] for r in weeks[str(max(map(int, weeks)))]['rows'][:5])) if weeks else '')
    return weeks


if __name__ == '__main__':
    import sys
    o = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), '..', 'data')
    s = json.load(open(os.path.join(o, 'manifest.json')))['season']
    build(o, s)
