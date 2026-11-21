/* Rankit Agent Ready — OKF knowledge graph (force-directed, no dependency).
   Data is provided by wp_add_inline_script() as window.rankagreOkfGraph. */
(function () {
  var G = window.rankagreOkfGraph || { nodes: [], edges: [] };
  var cv = document.getElementById('c');
  if (!cv) { return; }
  var ctx = cv.getContext('2d');
  function size() { cv.width = innerWidth; cv.height = innerHeight - 46; }
  size(); addEventListener('resize', size);
  var N = G.nodes.map(function (n) { return { id: n.id, label: String(n.label || ''), url: n.url, x: Math.random() * cv.width, y: Math.random() * cv.height, vx: 0, vy: 0 }; });
  var idx = {}; N.forEach(function (n, i) { idx[n.id] = i; });
  var E = G.edges.map(function (e) { return { a: idx[e.from], b: idx[e.to] }; }).filter(function (e) { return e.a != null && e.b != null; });
  function step() {
    var i, j;
    for (i = 0; i < N.length; i++) { for (j = i + 1; j < N.length; j++) {
      var dx = N[j].x - N[i].x, dy = N[j].y - N[i].y, d = Math.hypot(dx, dy) || 1, f = 1400 / (d * d);
      var fx = dx / d * f, fy = dy / d * f; N[i].vx -= fx; N[i].vy -= fy; N[j].vx += fx; N[j].vy += fy; } }
    E.forEach(function (e) { var a = N[e.a], b = N[e.b], dx = b.x - a.x, dy = b.y - a.y, d = Math.hypot(dx, dy) || 1, f = (d - 90) * 0.01;
      var fx = dx / d * f, fy = dy / d * f; a.vx += fx; a.vy += fy; b.vx -= fx; b.vy -= fy; });
    N.forEach(function (n) { n.x += n.vx *= 0.85; n.y += n.vy *= 0.85; n.x = Math.max(20, Math.min(cv.width - 20, n.x)); n.y = Math.max(20, Math.min(cv.height - 20, n.y)); });
    ctx.clearRect(0, 0, cv.width, cv.height);
    ctx.strokeStyle = 'rgba(120,150,255,0.25)';
    E.forEach(function (e) { ctx.beginPath(); ctx.moveTo(N[e.a].x, N[e.a].y); ctx.lineTo(N[e.b].x, N[e.b].y); ctx.stroke(); });
    N.forEach(function (n) { ctx.fillStyle = '#4f8cff'; ctx.beginPath(); ctx.arc(n.x, n.y, 5, 0, 6.28); ctx.fill();
      ctx.fillStyle = 'rgba(230,233,240,0.8)'; ctx.font = '11px system-ui'; ctx.fillText(n.label.slice(0, 28), n.x + 8, n.y + 3); });
    requestAnimationFrame(step);
  }
  step();
})();
