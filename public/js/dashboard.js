/**
 * dashboard.js — fills the dashboard from /api/dashboard_stats.
 *
 * Served from our own origin so the strict CSP (script-src 'self') allows it.
 * Charts are hand-drawn as inline SVG — no charting library and no CDN, which
 * keeps the page fast, dependency-free, and CSP-clean.
 *
 * Flow: the page paints skeletons server-side, this fetches the JSON, then
 * swaps each skeleton for real content. If the request fails, the skeletons are
 * replaced by an inline error rather than spinning forever.
 */
(function () {
    'use strict';

    var G = { g900: '#1b5e20', g800: '#2e7d32', g700: '#388e3c', g600: '#43a047' };
    var INK = '#0f172a', MUTED = '#94a3b8', LINE = 'rgba(15,23,42,.08)';

    /* Status colours for the loan donut — green for healthy, warm for risk. */
    var STATUS_COLOURS = {
        active: G.g600, disbursed: G.g700, pending: '#f59e0b', approved: '#0ea5e9',
        closed: '#94a3b8', rejected: '#cbd5e1', defaulted: '#dc2626'
    };

    var SVG_NS = 'http://www.w3.org/2000/svg';

    function el(name, attrs, text) {
        var n = document.createElementNS(SVG_NS, name);
        for (var k in attrs) { if (attrs.hasOwnProperty(k)) n.setAttribute(k, String(attrs[k])); }
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }
    function svgRoot(w, h) {
        var s = el('svg', { viewBox: '0 0 ' + w + ' ' + h, role: 'img' });
        return s;
    }
    function icon(name) {
        var p = {
            users: '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>',
            piggy: '<path d="M19 5c-1.5 0-2.8 1.4-3 2-3.5-1.5-11-.3-11 5 0 1.8 0 3 2 4.5V20h4v-2h3v2h4v-4c1-.5 1.7-1 2-2h2v-4h-2c0-1-.5-1.5-1-2V5z"/>',
            loan: '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
            chart: '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
            income: '<line x1="12" y1="20" x2="12" y2="10"/><polyline points="6 14 12 20 18 14"/>',
            transfer: '<polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
            receipt: '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1z"/>'
        };
        return '<svg viewBox="0 0 24 24" aria-hidden="true">' + (p[name] || p.chart) + '</svg>';
    }

    /* Compact money for axis labels: 1.2M, 450K. Values arrive in minor units. */
    function shortMoney(minor, scale) {
        var v = minor / (scale || 1);
        var abs = Math.abs(v);
        if (abs >= 1e9) return (v / 1e9).toFixed(1).replace(/\.0$/, '') + 'B';
        if (abs >= 1e6) return (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M';
        if (abs >= 1e3) return (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'K';
        return String(Math.round(v));
    }

    function setLegend(node, items) {
        if (!node) return;
        node.innerHTML = '';
        items.forEach(function (it) {
            var s = document.createElement('span');
            s.className = 'dash-leg';
            var sw = document.createElement('i');
            sw.style.background = it.colour;
            s.appendChild(sw);
            s.appendChild(document.createTextNode(it.label));
            node.appendChild(s);
        });
    }

    function emptyNote(host, msg) {
        host.innerHTML = '';
        var d = document.createElement('div');
        d.className = 'dash-queue-empty';
        d.textContent = msg;
        host.appendChild(d);
    }

    /* ── Chart 1: savings deposits vs withdrawals (dual area/line) ───── */
    function drawSavings(host, legendHost, data) {
        if (!host) return;
        var pts = (data && data.points) || [];
        var hasAny = pts.some(function (p) { return p.deposits > 0 || p.withdrawals > 0; });
        if (!hasAny) { emptyNote(host, 'No savings activity in the last 30 days.'); return; }

        var W = 560, H = 200, PL = 46, PR = 10, PT = 12, PB = 26;
        var iw = W - PL - PR, ih = H - PT - PB;
        var max = 0;
        pts.forEach(function (p) { max = Math.max(max, p.deposits, p.withdrawals); });
        if (max <= 0) max = 1;

        var s = svgRoot(W, H);
        s.setAttribute('aria-label', 'Savings deposits and withdrawals over the last 30 days');

        // horizontal gridlines + y labels
        for (var g = 0; g <= 3; g++) {
            var y = PT + ih - (ih * g / 3);
            s.appendChild(el('line', { x1: PL, y1: y, x2: W - PR, y2: y, stroke: LINE, 'stroke-width': 1 }));
            s.appendChild(el('text', {
                x: PL - 7, y: y + 3.5, 'text-anchor': 'end',
                'font-size': 9.5, fill: MUTED
            }, shortMoney(max * g / 3, data.scale)));
        }

        var x = function (i) { return PL + (pts.length === 1 ? iw / 2 : iw * i / (pts.length - 1)); };
        var y = function (v) { return PT + ih - (ih * v / max); };

        function series(key, colour, fillId) {
            var d = '', area = '';
            pts.forEach(function (p, i) {
                var cmd = i === 0 ? 'M' : 'L';
                d += cmd + x(i).toFixed(1) + ' ' + y(p[key]).toFixed(1) + ' ';
            });
            area = d + 'L' + x(pts.length - 1).toFixed(1) + ' ' + (PT + ih) + ' L' + x(0).toFixed(1) + ' ' + (PT + ih) + ' Z';
            s.appendChild(el('path', { d: area, fill: colour, 'fill-opacity': .10 }));
            s.appendChild(el('path', { d: d.trim(), fill: 'none', stroke: colour, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }));
        }
        series('deposits', G.g600);
        series('withdrawals', '#f59e0b');

        // sparse x labels (every ~7 days)
        pts.forEach(function (p, i) {
            if (i % 7 !== 0 && i !== pts.length - 1) return;
            s.appendChild(el('text', {
                x: x(i), y: H - 8, 'text-anchor': 'middle', 'font-size': 9.5, fill: MUTED
            }, p.label));
        });

        host.innerHTML = '';
        host.appendChild(s);
        setLegend(legendHost, [
            { label: 'Deposits', colour: G.g600 },
            { label: 'Withdrawals', colour: '#f59e0b' }
        ]);
    }

    /* ── Chart 2: loan portfolio donut ───────────────────────────────── */
    function drawLoans(host, legendHost, data) {
        if (!host) return;
        var slices = ((data && data.slices) || []).filter(function (s) { return s.count > 0; });
        var total = slices.reduce(function (a, b) { return a + b.count; }, 0);
        if (total === 0) { emptyNote(host, 'No loans on record yet.'); return; }

        var W = 260, H = 200, cx = 100, cy = 100, r = 72, thick = 26;
        var s = svgRoot(W, H);
        s.setAttribute('aria-label', 'Loan portfolio by status');

        var angle = -Math.PI / 2; // start at 12 o'clock
        var legend = [];
        slices.forEach(function (sl) {
            var frac = sl.count / total;
            var sweep = frac * Math.PI * 2;
            var end = angle + sweep;
            var colour = STATUS_COLOURS[sl.status] || G.g700;

            // A full circle can't be drawn with one arc — use a circle instead.
            if (frac >= 0.999) {
                s.appendChild(el('circle', {
                    cx: cx, cy: cy, r: r - thick / 2,
                    fill: 'none', stroke: colour, 'stroke-width': thick
                }));
            } else {
                var x1 = cx + Math.cos(angle) * (r - thick / 2);
                var y1 = cy + Math.sin(angle) * (r - thick / 2);
                var x2 = cx + Math.cos(end) * (r - thick / 2);
                var y2 = cy + Math.sin(end) * (r - thick / 2);
                var large = sweep > Math.PI ? 1 : 0;
                s.appendChild(el('path', {
                    d: 'M ' + x1.toFixed(2) + ' ' + y1.toFixed(2) +
                       ' A ' + (r - thick / 2) + ' ' + (r - thick / 2) + ' 0 ' + large + ' 1 ' +
                       x2.toFixed(2) + ' ' + y2.toFixed(2),
                    fill: 'none', stroke: colour, 'stroke-width': thick
                }));
            }
            angle = end;
            legend.push({ label: sl.label + ' (' + sl.count + ')', colour: colour });
        });

        s.appendChild(el('text', {
            x: cx, y: cy - 2, 'text-anchor': 'middle', 'font-size': 26,
            'font-weight': 800, fill: INK
        }, String(total)));
        s.appendChild(el('text', {
            x: cx, y: cy + 15, 'text-anchor': 'middle', 'font-size': 10, fill: MUTED
        }, total === 1 ? 'loan' : 'loans'));

        host.innerHTML = '';
        host.appendChild(s);
        setLegend(legendHost, legend);
    }

    /* ── Chart 3: repayments bar chart ───────────────────────────────── */
    function drawRepayments(host, data) {
        if (!host) return;
        var bars = (data && data.bars) || [];
        var max = 0;
        bars.forEach(function (b) { max = Math.max(max, b.total); });
        if (max <= 0) { emptyNote(host, 'No repayments collected yet.'); return; }

        var W = 380, H = 200, PL = 48, PR = 8, PT = 12, PB = 26;
        var iw = W - PL - PR, ih = H - PT - PB;
        var s = svgRoot(W, H);
        s.setAttribute('aria-label', 'Repayments collected over the last 6 months');

        for (var g = 0; g <= 3; g++) {
            var y = PT + ih - (ih * g / 3);
            s.appendChild(el('line', { x1: PL, y1: y, x2: W - PR, y2: y, stroke: LINE, 'stroke-width': 1 }));
            s.appendChild(el('text', {
                x: PL - 7, y: y + 3.5, 'text-anchor': 'end', 'font-size': 9.5, fill: MUTED
            }, shortMoney(max * g / 3, data.scale)));
        }

        var slot = iw / bars.length;
        var bw = Math.min(34, slot * 0.55);
        bars.forEach(function (b, i) {
            var h = ih * (b.total / max);
            var bx = PL + slot * i + (slot - bw) / 2;
            var by = PT + ih - h;
            s.appendChild(el('rect', {
                x: bx, y: by, width: bw, height: Math.max(h, b.total > 0 ? 2 : 0),
                rx: 5, fill: G.g600, 'fill-opacity': i === bars.length - 1 ? 1 : .72
            }));
            s.appendChild(el('text', {
                x: bx + bw / 2, y: H - 8, 'text-anchor': 'middle', 'font-size': 9.5, fill: MUTED
            }, b.label));
        });

        host.innerHTML = '';
        host.appendChild(s);
    }

    /* ── Chart 4: member growth line ─────────────────────────────────── */
    function drawMembers(host, data) {
        if (!host) return;
        var pts = (data && data.points) || [];
        if (pts.length === 0) { emptyNote(host, 'No member data yet.'); return; }

        var W = 380, H = 200, PL = 40, PR = 12, PT = 14, PB = 26;
        var iw = W - PL - PR, ih = H - PT - PB;
        var max = 0, min = Infinity;
        pts.forEach(function (p) { max = Math.max(max, p.total); min = Math.min(min, p.total); });
        if (max === 0) max = 1;
        var lo = Math.max(0, Math.floor(min * 0.9));
        var span = Math.max(max - lo, 1);

        var s = svgRoot(W, H);
        s.setAttribute('aria-label', 'Cumulative member growth over the last 6 months');

        for (var g = 0; g <= 3; g++) {
            var y = PT + ih - (ih * g / 3);
            s.appendChild(el('line', { x1: PL, y1: y, x2: W - PR, y2: y, stroke: LINE, 'stroke-width': 1 }));
            s.appendChild(el('text', {
                x: PL - 7, y: y + 3.5, 'text-anchor': 'end', 'font-size': 9.5, fill: MUTED
            }, String(Math.round(lo + span * g / 3))));
        }

        var x = function (i) { return PL + (pts.length === 1 ? iw / 2 : iw * i / (pts.length - 1)); };
        var y = function (v) { return PT + ih - (ih * (v - lo) / span); };

        var d = '';
        pts.forEach(function (p, i) { d += (i === 0 ? 'M' : 'L') + x(i).toFixed(1) + ' ' + y(p.total).toFixed(1) + ' '; });
        var area = d + 'L' + x(pts.length - 1).toFixed(1) + ' ' + (PT + ih) + ' L' + x(0).toFixed(1) + ' ' + (PT + ih) + ' Z';
        s.appendChild(el('path', { d: area, fill: G.g600, 'fill-opacity': .10 }));
        s.appendChild(el('path', { d: d.trim(), fill: 'none', stroke: G.g700, 'stroke-width': 2.2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }));

        pts.forEach(function (p, i) {
            s.appendChild(el('circle', { cx: x(i), cy: y(p.total), r: 3, fill: '#fff', stroke: G.g700, 'stroke-width': 2 }));
            s.appendChild(el('text', {
                x: x(i), y: H - 8, 'text-anchor': 'middle', 'font-size': 9.5, fill: MUTED
            }, p.label));
        });

        host.innerHTML = '';
        host.appendChild(s);
    }

    /* ── Stat cards ──────────────────────────────────────────────────── */
    function renderStats(host, stats) {
        if (!host) return;
        var keys = Object.keys(stats || {});
        host.innerHTML = '';
        host.setAttribute('aria-busy', 'false');
        if (keys.length === 0) {
            emptyNote(host, 'No figures available for your role.');
            return;
        }
        keys.forEach(function (k) {
            var s = stats[k];
            var card = document.createElement('div');
            card.className = 'dash-stat';

            var top = document.createElement('div');
            top.className = 'dash-stat-top';
            var lab = document.createElement('span');
            lab.className = 'dash-stat-label';
            lab.textContent = s.label;
            var ic = document.createElement('span');
            ic.className = 'dash-stat-ic';
            ic.innerHTML = icon(s.icon);
            top.appendChild(lab);
            top.appendChild(ic);

            var val = document.createElement('div');
            val.className = 'dash-stat-value';
            if (s.money) {
                val.classList.add('is-money');
                val.textContent = s.money.display;
            } else {
                val.textContent = String(s.value);
            }

            card.appendChild(top);
            card.appendChild(val);
            host.appendChild(card);
        });
    }

    /* ── Attention queue ─────────────────────────────────────────────── */
    function renderQueues(host, queues) {
        if (!host) return;
        host.innerHTML = '';
        if (!queues || queues.length === 0) {
            emptyNote(host, 'Nothing waiting on you. All clear.');
            return;
        }
        var ul = document.createElement('ul');
        ul.className = 'dash-queue';
        queues.forEach(function (q) {
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = q.href;
            var txt = document.createElement('span');
            txt.textContent = q.label;
            var n = document.createElement('span');
            n.className = 'dash-count';
            n.textContent = String(q.count);
            a.appendChild(txt);
            a.appendChild(n);
            li.appendChild(a);
            ul.appendChild(li);
        });
        host.appendChild(ul);
    }

    /* ── Quick actions (role-aware, derived from what the API returned) ─ */
    function renderActions(host, payload) {
        if (!host) return;
        var s = payload.stats || {}, c = payload.charts || {};
        var actions = [];
        if (s.savings_balance || s.today_deposits) {
            actions.push({ label: 'Record a deposit', href: '/savings/accounts' });
        }
        if (s.members_total) {
            actions.push({ label: 'Register a member', href: '/members/register' });
        }
        if (c.loan_status) {
            actions.push({ label: 'View loans', href: '/loans/list' });
        }
        if (s.repayments_month) {
            actions.push({ label: 'Record a repayment', href: '/repayments/list' });
        }
        if (s.expenses_month) {
            actions.push({ label: 'Log an expense', href: '/expenses/list' });
        }
        host.innerHTML = '';
        if (actions.length === 0) {
            emptyNote(host, 'No quick actions for your role.');
            return;
        }
        actions.forEach(function (a) {
            var li = document.createElement('li');
            var link = document.createElement('a');
            link.href = a.href;
            link.textContent = a.label;
            var arrow = document.createElement('span');
            arrow.className = 'dash-count';
            arrow.textContent = '›';
            link.appendChild(arrow);
            li.appendChild(link);
            host.appendChild(li);
        });
    }

    function showError(msg) {
        var box = document.getElementById('dash-error');
        if (box) {
            box.hidden = false;
            box.innerHTML = '<div class="dash-err">' + msg + '</div>';
        }
        ['dash-stats', 'chart-savings', 'chart-loans', 'chart-repayments', 'chart-members', 'dash-queues', 'dash-actions']
            .forEach(function (id) {
                var n = document.getElementById(id);
                if (n) { n.innerHTML = ''; n.setAttribute('aria-busy', 'false'); }
            });
    }

    document.addEventListener('DOMContentLoaded', function () {
        fetch('/api/dashboard_stats', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (payload) {
                if (!payload || !payload.ok) throw new Error('bad payload');
                renderStats(document.getElementById('dash-stats'), payload.stats);
                renderQueues(document.getElementById('dash-queues'), payload.queues);
                renderActions(document.getElementById('dash-actions'), payload);

                var charts = payload.charts || {};
                drawSavings(document.getElementById('chart-savings'), document.getElementById('legend-savings'), charts.savings_trend);
                drawLoans(document.getElementById('chart-loans'), document.getElementById('legend-loans'), charts.loan_status);
                drawRepayments(document.getElementById('chart-repayments'), charts.repayments);
                drawMembers(document.getElementById('chart-members'), charts.member_growth);
            })
            .catch(function () {
                showError('We couldn\u2019t load your dashboard figures. Please refresh the page.');
            });
    });
}());
