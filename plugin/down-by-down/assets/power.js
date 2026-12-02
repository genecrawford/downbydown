/* Down by Down Power Rankings: the season so far (SCOPE §107, §108). The chart is drawn in PHP, all 32 teams, 11 to 32 hidden. This
   follows a team when its button, line or logo is tapped; adds a team picked from "Add a team…" (its line dashed, a button with an ×,
   and followed); takes it off again; keeps the end labels at each shown team's rank, stepped down so none overlap; and shows the
   followed team's rank, rating and record for the week under the pointer. Both drawings, the wide one and the phone one, move together. */
(function () {
	var box = document.querySelector('.pr-ss'); if (!box) { return; }
	var area = box.querySelector('.pr-ss-c'), tip = box.querySelector('.pr-ss-tip'), row = box.querySelector('.pr-ss-t'), svgs = area.querySelectorAll('svg'), sels = box.querySelectorAll('select');
	var addAt = row.querySelector('.pr-ss-add'), first = row.querySelector('button[data-t]'), top1 = first ? first.getAttribute('data-t') : '', cur = top1;
	function groups(t) { var o = []; svgs.forEach(function (s) { var g = s.querySelector('.tm[data-t="' + t + '"]'); if (g) { o.push(g); } }); return o; }
	function buttons() { return row.querySelectorAll('button[data-t]'); }
	function pick(t) {
		cur = t;
		svgs.forEach(function (s) {
			var G = s.querySelector('.tms');
			G.querySelectorAll('.tm').forEach(function (g) { var on = g.getAttribute('data-t') === t; g.classList.toggle('on', on); if (on) { G.appendChild(g); } });
		});
		buttons().forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-t') === t ? 'true' : 'false'); });
	}
	/* end labels: each shown team at its rank, pushed down to leave `gap` between labels; the drawing grows if they run past the bottom */
	function place() {
		svgs.forEach(function (s) {
			var g = s.getAttribute('data-g').split(',').map(Number), W = g[0], mt = g[3], step = g[4], low = g[5], K = g[6], gap = g[7], lg = g[8], fs = g[9], H = g[10];
			var y = function (r) { return mt + (r <= K ? (r - 1) * step : (K - 1) * step + (r - K) * low); };
			var shown = [].slice.call(s.querySelectorAll('.tm')).filter(function (e) { return !e.classList.contains('x') || e.classList.contains('add'); });
			shown.sort(function (a, b) { return +a.getAttribute('data-k') - +b.getAttribute('data-k'); });
			var last = -1e9;
			shown.forEach(function (e) {
				var v = Math.max(y(+e.getAttribute('data-k')), last + gap), im = e.querySelector('image'), tx = e.querySelector('.end'); last = v;
				if (im) { im.setAttribute('y', (v - lg / 2).toFixed(1)); }
				tx.setAttribute('y', (v + fs / 3).toFixed(1));
			});
			s.setAttribute('viewBox', '0 0 ' + W + ' ' + Math.max(H, Math.ceil(last + fs))); 
		});
	}
	function sync() {
		var on = {}; row.querySelectorAll('.pr-ss-chip button[data-t]').forEach(function (b) { on[b.getAttribute('data-t')] = 1; });
		sels.forEach(function (sel) { [].forEach.call(sel.options, function (o) { o.disabled = !!on[o.value]; }); sel.value = ''; });
	}
	function add(t) {
		var gs = groups(t); if (!gs.length || gs[0].classList.contains('add')) { return; }
		gs.forEach(function (g) { g.classList.add('add'); });
		var g = gs[0], chip = document.createElement('span'), b = document.createElement('button'), x = document.createElement('button'), k = g.getAttribute('data-k'), n = g.getAttribute('data-n');
		chip.className = 'pr-ss-chip';
		b.type = 'button'; b.setAttribute('data-t', t); b.title = n;
		if (g.getAttribute('data-l')) { var im = document.createElement('img'); im.src = g.getAttribute('data-l'); im.alt = ''; im.width = 22; im.height = 22; b.appendChild(im); }
		var sp = document.createElement('span'); sp.textContent = t; b.appendChild(sp); var rk = document.createElement('b'); rk.textContent = k; b.appendChild(rk);
		b.addEventListener('click', function () { pick(t); });
		x.type = 'button'; x.className = 'pr-ss-x'; x.textContent = '×'; x.setAttribute('aria-label', 'Take the ' + n + ' off the chart');
		x.addEventListener('click', function () { remove(t); });
		chip.appendChild(b); chip.appendChild(x); row.insertBefore(chip, addAt);
		place(); sync(); pick(t);
		row.scrollLeft = row.scrollWidth;
	}
	function remove(t) {
		groups(t).forEach(function (g) { g.classList.remove('add'); });
		var b = row.querySelector('.pr-ss-chip button[data-t="' + t + '"]'); if (b) { row.removeChild(b.parentNode); }
		place(); sync(); if (cur === t) { pick(top1); }
	}
	row.querySelectorAll('button[data-t]').forEach(function (b) { b.addEventListener('click', function () { pick(b.getAttribute('data-t')); }); });
	sels.forEach(function (sel) { sel.addEventListener('change', function () { if (sel.value) { add(sel.value); } }); });
	svgs.forEach(function (svg) {
		var g = svg.getAttribute('data-g').split(',').map(Number), W = g[0], ml = g[1], mr = g[2], N = 18;
		svg.addEventListener('click', function (e) { var t = e.target.closest('.tm'); if (t) { pick(t.getAttribute('data-t')); } });
		svg.addEventListener('pointermove', function (e) {
			var m = svg.getScreenCTM(); if (!m) { return; }
			var pt = svg.createSVGPoint(); pt.x = e.clientX; pt.y = e.clientY; var p = pt.matrixTransform(m.inverse());
			var w = Math.round((p.x - ml) / (W - ml - mr) * (N - 1)) + 1, tm = svg.querySelector('.tm.on'), c = tm && tm.querySelector('.dot[data-w="' + w + '"]');
			if (!c || p.x > W - mr) { tip.hidden = true; return; }
			var r = c.getBoundingClientRect(), b = area.getBoundingClientRect();
			tip.textContent = '';
			var h = document.createElement('b'); h.textContent = tm.getAttribute('data-n'); tip.appendChild(h);
			tip.appendChild(document.createTextNode('Week ' + w + ': ' + c.getAttribute('data-r') + ' · ' + c.getAttribute('data-v') + ' · ' + c.getAttribute('data-c')));
			tip.style.left = Math.min(Math.max(r.left + r.width / 2 - b.left, 90), b.width - 90) + 'px'; tip.style.top = (r.top - b.top) + 'px'; tip.hidden = false;
		});
		svg.addEventListener('pointerleave', function () { tip.hidden = true; });
	});
	sync();
})();
