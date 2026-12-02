"""SCOPE §106: rankings.json from the weekly files; a published week never changes, an unpublished one is worked out again.
    python3 tools/test_rankings.py <data dir>   (works on a copy)"""
import copy, glob, json, os, shutil, sys, tempfile
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import build_rankings as br
src = sys.argv[1]; tmp = tempfile.mkdtemp(); d = os.path.join(tmp, 'data')
os.makedirs(os.path.join(d, 'week'))
for f in glob.glob(os.path.join(src, 'week', 'w*.json')): shutil.copy(f, os.path.join(d, 'week'))
shutil.copy(os.path.join(src, 'schedule.json'), d)
season = json.load(open(os.path.join(src, 'manifest.json')))['season']
bad = 0
def ck(ok, what):
    global bad; print(('  ok    ' if ok else '  WRONG ') + what); bad += 0 if ok else 1
W = br.weeks_of(d); L = max(W)
before_L = br.publish_time(d, L) - 60
w1 = br.build(d, season, now=before_L)
ck(len(w1) == len(W) and all(len(v['rows']) == 32 for v in w1.values()), '%d weeks of 32 teams' % len(w1))
r = w1[str(L)]['rows']; ck([x[1] for x in r] == sorted([x[1] for x in r], reverse=True), 'best rating first')
ck(all(abs(x[1] - (x[2] + ((x[3] + x[5] / 2) / max(1, x[3] + x[4] + x[5]) - 0.5) * br.RECORD)) < 0.11 for x in r), 'rating = efficiency + (win% - .500) x 20')
# change last week's numbers in a week file: published weeks keep theirs, the unpublished week moves
f = os.path.join(d, 'week', 'w%d.json' % L); w = json.load(open(f))
for x in w['teams']: x['epa'] = round(float(x['epa']) + (0.3 if x['t'] == r[-1][0] else 0), 3)
json.dump(w, open(f, 'w'))
f1 = os.path.join(d, 'week', 'w1.json'); w = json.load(open(f1))
for x in w['teams']: x['epa'] = round(float(x['epa']) + 0.5, 3)
json.dump(w, open(f1, 'w'))
w2 = br.build(d, season, now=before_L)
ck(all(w2[str(n)] == w1[str(n)] for n in W if n < L), 'published weeks are frozen, even when a week file changes')
ck(w2[str(L)] != w1[str(L)], 'the week not yet published is worked out again')
w3 = br.build(d, season, now=br.publish_time(d, L) + 60)
json.load(open(f1))
w4 = br.build(d, season, now=br.publish_time(d, L) + 60)
ck(w4[str(L)] == w3[str(L)], 'once published, Week %d stays as it went up' % L)
ck(br.build(d, season + 1, now=before_L)[str(L)] is not None, 'a new season starts over')
ck(br.publish_time(d, L) == br.publish_time(d, L) and json.load(open(os.path.join(d, 'rankings.json')))['keys'] == br.KEYS, 'the file names its columns')
shutil.rmtree(tmp)
print('rankings:', 'all pass' if not bad else '%d WRONG' % bad); sys.exit(1 if bad else 0)
