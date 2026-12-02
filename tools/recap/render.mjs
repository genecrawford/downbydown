// The week in 90 seconds (SCOPE §109): read the week's script from the site, record each scene with Speechify, film scenes.html frame by
// frame in headless Chrome, join picture and voice with ffmpeg, and send the MP4, a thumbnail and captions back to the site.
//
//   SITE=https://downbydown.com TOKEN=… SPEECHIFY_KEY=… node tools/recap/render.mjs <week> [--no-upload] [--out dir]
//   SCRIPT=file.json reads the script from a file instead of the site (a local test). Needs Node 22+, ffmpeg and Chrome.
import { spawn, spawnSync, execFileSync } from 'node:child_process';
import fs from 'node:fs'; import path from 'node:path'; import os from 'node:os';

const HERE = path.dirname(new URL(import.meta.url).pathname);
const args = process.argv.slice(2); const WEEK = parseInt(args[0], 10);
const flag = k => args.includes(k); const opt = (k, d) => { const i = args.indexOf(k); return i >= 0 ? args[i + 1] : d; };
const SITE = (process.env.SITE || '').replace(/\/+$/, ''), TOKEN = process.env.TOKEN || '', KEY = process.env.SPEECHIFY_KEY || '';
const FF = process.env.FFMPEG || 'ffmpeg';
const CHROME = process.env.CHROME || (process.platform === 'darwin' ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : 'google-chrome');
const VOICE = process.env.VOICE || 'dominic_32', FPS = 30, W = 1080, H = 1920;
const LEAD = 0.5, PRE = 0.3, GAP = 0.7, HOLD = 2.5;   // seconds: before the first scene, before each voice, after each voice, after the last
if (!WEEK) throw new Error('usage: render.mjs <week>');
const OUT = path.resolve(opt('--out', path.join(os.tmpdir(), 'dxd-recap-' + WEEK))); fs.mkdirSync(OUT, { recursive: true });
const work = fs.mkdtempSync(path.join(os.tmpdir(), 'dxd-rc-')); const frames = path.join(work, 'f'); fs.mkdirSync(frames);
const sleep = ms => new Promise(r => setTimeout(r, ms));
const log = (...a) => console.log(new Date().toISOString().slice(11, 19), ...a);

// 1. the script
let S;
if (process.env.SCRIPT) S = JSON.parse(fs.readFileSync(process.env.SCRIPT, 'utf8'));
else {
  const r = await fetch(`${SITE}/?rest_route=/dbd/v1/recap&week=${WEEK}`, { method: 'POST', headers: { 'X-DBD-Token': TOKEN, Accept: 'application/json' } });
  if (!r.ok) throw new Error(`the site answered ${r.status} for the script`);
  S = await r.json();
}
if (!S.scenes?.length) throw new Error('the script has no scenes');
log(S.header, '·', S.scenes.length, 'scenes');

// 2. the voice, a recording a scene
const dur = f => { const m = /Duration: (\d+):(\d+):([\d.]+)/.exec(spawnSync(FF, ['-hide_banner', '-i', f]).stderr.toString()); if (!m) throw new Error('no duration for ' + f); return +m[1] * 3600 + +m[2] * 60 + +m[3]; };
let chars = 0, t = LEAD;
for (const [i, s] of S.scenes.entries()) {
  s.say = s.lines.map(l => l[0]).join(' ');
  const f = path.join(work, `a${i}.mp3`);
  for (let k = 0; ; k++) {
    const r = await fetch('https://api.speechify.ai/v1/audio/speech', { method: 'POST', headers: { Authorization: 'Bearer ' + KEY, 'Content-Type': 'application/json' },
      body: JSON.stringify({ input: s.say, voice_id: S.voice || VOICE, model: 'simba-3.5', output_format: 'mp3_24000_64' }) });
    if (r.ok) { const j = await r.json(); fs.writeFileSync(f, Buffer.from(j.audio_data, 'base64')); chars += j.billable_characters_count || 0; break; }
    if (k >= 3) throw new Error(`Speechify answered ${r.status}: ${(await r.text()).slice(0, 200)}`);
    await sleep(3000 * (k + 1));
  }
  s.file = f; s.a = +dur(f).toFixed(3);
  s.start = +t.toFixed(3); s.voice = +(t + PRE).toFixed(3); s.D = +(PRE + s.a + GAP + (i === S.scenes.length - 1 ? HOLD : 0)).toFixed(3); t += s.D;
}
S.total = +t.toFixed(3);
log('voice:', chars, 'characters,', S.total.toFixed(1), 'seconds');

// 3. the page, filmed frame by frame
const page = path.join(HERE, '.page-' + WEEK + '.html');
fs.writeFileSync(page, fs.readFileSync(path.join(HERE, 'scenes.html'), 'utf8').replace('/*DATA*/', () => JSON.stringify(S).replace(/</g, '\\u003c')));
const port = 9800 + Math.floor(Math.random() * 150);
const chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${path.join(work, 'p')}`, `--window-size=${W},${H}`, '--no-sandbox',
  '--hide-scrollbars', '--force-device-scale-factor=1', '--mute-audio', '--allow-file-access-from-files', '--no-first-run', 'about:blank'], { stdio: 'ignore' });
let ws, seq = 0; const wait = new Map();
try {
  for (let i = 0; i < 120 && !ws; i++) { try { const l = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json(); const pg = l.find(x => x.type === 'page'); if (pg) ws = new WebSocket(pg.webSocketDebuggerUrl); } catch { } if (!ws) await sleep(250); }
  if (!ws) throw new Error('Chrome didn’t start');
  if (ws.readyState !== 1) await new Promise((r, j) => { ws.addEventListener('open', r); ws.addEventListener('error', j); });
  ws.addEventListener('message', e => { const m = JSON.parse(e.data); if (m.id && wait.has(m.id)) { wait.get(m.id)(m); wait.delete(m.id); } });
  const cdp = (method, params = {}) => new Promise(r => { const id = ++seq; wait.set(id, r); ws.send(JSON.stringify({ id, method, params })); });
  const ev = async x => { const r = await cdp('Runtime.evaluate', { expression: x, awaitPromise: true, returnByValue: true }); if (r.result?.exceptionDetails) throw new Error(JSON.stringify(r.result.exceptionDetails).slice(0, 600)); return r.result?.result?.value; };
  await cdp('Emulation.setDeviceMetricsOverride', { width: W, height: H, deviceScaleFactor: 1, mobile: false });
  await cdp('Page.enable'); await cdp('Page.navigate', { url: 'file://' + page }); await sleep(1500);
  await Promise.race([ev('window.ready'), sleep(30000)]);  // a logo that never loads doesn't hold the film up
  const n = Math.round(S.total * FPS); log('filming', n, 'frames');
  for (let i = 0; i < n; i++) {
    await ev(`render(${i / FPS})`);
    const r = await cdp('Page.captureScreenshot', { format: 'jpeg', quality: 90, clip: { x: 0, y: 0, width: W, height: H, scale: 1 } });
    fs.writeFileSync(path.join(frames, String(i).padStart(5, '0') + '.jpg'), Buffer.from(r.result.data, 'base64'));
    if (i % 600 === 0) log('frame', i);
  }
  // the thumbnail: the open, once its counts are in, cropped to 4:5
  const o = S.scenes[0]; await ev(`render(${(o.start + Math.min(o.D - 0.2, o.voice - o.start + o.a)).toFixed(3)})`);
  const r = await cdp('Page.captureScreenshot', { format: 'jpeg', quality: 90, clip: { x: 0, y: 0, width: W, height: 1350, scale: 1 } });
  fs.writeFileSync(path.join(OUT, 'thumb.jpg'), Buffer.from(r.result.data, 'base64'));
} finally { chrome.kill(); fs.rmSync(page, { force: true }); }

// 4. picture and voice together
const ins = S.scenes.flatMap(s => ['-i', s.file]);
const fil = S.scenes.map((s, i) => `[${i + 1}:a]adelay=${Math.round(s.voice * 1000)}|${Math.round(s.voice * 1000)}[a${i}]`).join(';') + ';' + S.scenes.map((s, i) => `[a${i}]`).join('') + `amix=inputs=${S.scenes.length}:normalize=0,apad[a]`;
const mp4 = path.join(OUT, 'video.mp4');
execFileSync(FF, ['-hide_banner', '-loglevel', 'error', '-y', '-framerate', String(FPS), '-i', path.join(frames, '%05d.jpg'), ...ins, '-filter_complex', fil, '-map', '0:v', '-map', '[a]', '-shortest',
  '-vf', 'scale=out_range=tv,format=yuv420p', '-c:v', 'libx264', '-color_range', 'tv', '-crf', '20', '-preset', 'medium', '-c:a', 'aac', '-b:a', '160k', '-ar', '48000', '-ac', '2', '-movflags', '+faststart', mp4], { stdio: 'inherit' });

// 5. captions (.srt): each sentence as shown, timed by its share of the scene's recording
const ts = x => { const ms = Math.max(0, Math.round(x * 1000)); const p = (v, n = 2) => String(v).padStart(n, '0'); return `${p(Math.floor(ms / 3600000))}:${p(Math.floor(ms / 60000) % 60)}:${p(Math.floor(ms / 1000) % 60)},${p(ms % 1000, 3)}`; };
let srt = '', k = 0;
for (const s of S.scenes) { let acc = 0; for (const [said, shown] of s.lines) { const a = s.voice + s.a * acc / s.say.length; acc += said.length + 1; const b = s.voice + s.a * Math.min(1, acc / s.say.length); srt += `${++k}\n${ts(a)} --> ${ts(b)}\n${shown}\n\n`; } }
fs.writeFileSync(path.join(OUT, 'captions.srt'), srt);
const D = dur(mp4); log('wrote', mp4, (fs.statSync(mp4).size / 1048576).toFixed(1), 'MB,', D.toFixed(1), 's');
fs.rmSync(work, { recursive: true, force: true });

// 6. back to the site
if (!flag('--no-upload')) {
  const fd = new FormData();
  fd.set('week', String(WEEK)); fd.set('season', String(S.season)); fd.set('dur', D.toFixed(2));
  fd.set('video', new Blob([fs.readFileSync(mp4)], { type: 'video/mp4' }), 'video.mp4');
  fd.set('thumb', new Blob([fs.readFileSync(path.join(OUT, 'thumb.jpg'))], { type: 'image/jpeg' }), 'thumb.jpg');
  fd.set('srt', new Blob([srt], { type: 'text/plain' }), 'captions.srt');
  for (let i = 0; ; i++) {
    const r = await fetch(`${SITE}/?rest_route=/dbd/v1/recap/video`, { method: 'POST', headers: { 'X-DBD-Token': TOKEN, Accept: 'application/json' }, body: fd });
    const body = (await r.text()).slice(0, 400);
    if (r.ok) { log('sent to the site:', r.status); break; }
    if (i >= 2 || (r.status >= 400 && r.status < 500)) throw new Error(`the site answered ${r.status}: ${body}`);
    await sleep(15000);
  }
}
