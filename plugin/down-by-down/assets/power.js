/* Down by Down Power Rankings: the season so far (SCOPE §107). The chart is drawn in PHP; this only follows a team when its button,
   line or logo is tapped (in both drawings, the wide and the phone one), and shows the followed team's rank, rating and record for the
   week under the pointer. */
(function () {
	var box = document.querySelector('.pr-ss'); if (!box) { return; }
	var area = box.querySelector('.pr-ss-c'), tip = box.querySelector('.pr-ss-tip'), btns = box.querySelectorAll('.pr-ss-t button'), svgs = area.querySelectorAll('svg');
	var cur = btns.length ? btns[0].getAttribute('data-t') : '';
	function pick(t) {
		cur = t;
		svgs.forEach(function (s) {
			var G = s.querySelector('.tms');
			G.querySelectorAll('.tm').forEach(function (g) { var on = g.getAttribute('data-t') === t; g.classList.toggle('on', on); if (on) { G.appendChild(g); } });
		});
		btns.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-t') === t ? 'true' : 'false'); });
	}
	btns.forEach(function (b) { b.addEventListener('click', function () { pick(b.getAttribute('data-t')); }); });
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
})();
