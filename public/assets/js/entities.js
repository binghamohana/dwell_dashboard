/* Dwell Central — business entities: an ownership map, a list, due dates, how to renew, the review list, and
   a profile for each entity (registrations, filings and deadlines, ownership, properties). Only executives
   and administrators given entity access reach this page; the server checks every request. */
(function ($, DC, d3) {
  'use strict';

  var esc = DC.esc;
  var CARD = { w: 276, h: 76 };
  var OWNER = { w: 228, h: 58 };
  var GAP_X = 92;
  var GAP_Y = 16;
  var COL = CARD.w + GAP_X;
  var TABS = [['map', 'Map'], ['list', 'List'], ['due', 'Due dates'], ['guides', 'How to renew'], ['review', 'Review']];
  var HEALTH = {
    bad: { c: '#B3402F', label: 'Overdue or not in good standing' },
    attention: { c: '#93650F', label: 'Due within 30 days or needs follow-up' },
    good: { c: '#2E7A50', label: 'In good standing' },
    unknown: { c: '#2B4F86', label: 'Not verified yet' },
    closed: { c: '#A9A6A5', label: 'Closed' }
  };
  var STANDING_BADGE = { good: 'ok', attention: 'warn', bad: 'danger', closed: 'outline', unknown: 'info' };
  var STATES = ['Georgia', 'Delaware', 'Arizona', 'Arkansas', 'Alabama', 'Florida', 'North Carolina', 'South Carolina', 'Tennessee', 'Texas',
    'City of Atlanta', 'City of Marietta', 'Cobb County', 'DeKalb County', 'Fulton County', 'Internal Revenue Service'];
  var ROLES = ['Member', 'Managing member', 'Manager', 'Shareholder', 'General partner', 'Limited partner', 'Trustee', 'Beneficiary'];

  // ------------------------------------------------------------------ small helpers

  /** A link to an official site. Only http(s) addresses are drawn (the server accepts nothing else). */
  function ext(url, label, cls) {
    if (!url || !/^https?:\/\//i.test(url)) return '';
    return '<a class="' + (cls || 'em-ext') + '" href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(label) + DC.icon('link') + '</a>';
  }
  function host(url) { return String(url || '').replace(/^https?:\/\/(www\.)?/i, '').split(/[/?#]/)[0].toLowerCase(); }
  /** A guide's text made safe to show: web addresses become links, and [Form name](https://…) names one. */
  function rich(text) {
    var re = /\[([^\]\n]{1,160})\]\((https?:\/\/(?:[^\s()<>"]|\([^\s()<>"]*\))+)\)|https?:\/\/[^\s<>"]+/gi, out = '', at = 0, m;
    text = String(text || '');
    while ((m = re.exec(text))) {
      var link = m[2] || m[0].replace(/[.,;:!?)\]]+$/, '');
      var plain = link.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '');
      out += esc(text.slice(at, m.index)) + ext(link, m[1] || (plain.length > 46 ? host(link) + '/…' : plain));
      at = m.index + (m[2] ? m[0].length : link.length);
    }
    return out + esc(text.slice(at));
  }
  /** A guide keeps one item per line. A pasted list's own bullets or numbers are dropped. */
  function lines(text) {
    return String(text || '').split('\n').map(function (s) { return s.replace(/^\s*(?:[-•*–]|\d{1,2}[.)])\s+/, '').trim(); }).filter(Boolean);
  }
  function listOf(tag, cls, text) {
    return '<' + tag + ' class="' + cls + '">' + lines(text).map(function (s) { return '<li>' + rich(s) + '</li>'; }).join('') + '</' + tag + '>';
  }
  function copyBtn(value, what) {
    return '<button type="button" class="em-copy" data-copy="' + esc(value) + '" title="Copy" aria-label="' + esc('Copy ' + what + ' ' + value) + '">' + esc(value) + DC.icon('copy') + '</button>';
  }
  function bindCopy($el) {
    $el.on('click', '.em-copy', function () {
      var v = String($(this).attr('data-copy'));
      DC.copy(v).then(function () { DC.toast('Copied ' + v); }).catch(function () { DC.toast('Couldn’t copy. Select the text instead.', 'error'); });
    });
  }
  function money(n) { return n == null ? '' : '$' + Number(n).toLocaleString('en-US', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); }
  function fmt(d) { return d ? DC.date.full(d) : ''; }
  function pct(p) { return p == null ? '' : (Math.round(p * 1000) / 1000) + '%'; }
  function when(days) {
    if (days == null) return '';
    if (days < 0) return DC.plural(-days, 'day') + ' overdue';
    if (days === 0) return 'Due today';
    return 'In ' + DC.plural(days, 'day');
  }
  /** "reminder Mar 2", or that the reminder window has started; nothing once the date has passed. */
  function reminderText(o, cap) {
    if (!o.remind_on || o.days == null || o.days < 0) return '';
    var t = o.days <= o.reminder_days ? 'inside the ' + o.reminder_days + '-day reminder window' : 'reminder ' + DC.date.md(o.remind_on);
    return cap ? t.charAt(0).toUpperCase() + t.slice(1) : t;
  }
  function initials(name) { return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join(''); }
  function pairs(map) { return Object.keys(map).map(function (k) { return [k, map[k]]; }); }
  function push(map, k, v) { (map[k] = map[k] || []).push(v); }
  function short(v) { if (v === null || v === undefined || v === '') return '—'; v = String(v); return v.length > 80 ? v.slice(0, 79) + '…' : v; }
  function addMonths(iso, n) {
    var p = iso.split('-').map(Number), m = p[1] - 1 + n, y = p[0] + Math.floor(m / 12);
    m = ((m % 12) + 12) % 12;
    var last = new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
    return y + '-' + String(m + 1).padStart(2, '0') + '-' + String(Math.min(p[2], last)).padStart(2, '0');
  }
  function dd(label, value, sub) {
    if (value === null || value === undefined || value === '') return '';
    return '<dt>' + esc(label) + '</dt><dd>' + esc(value) + (sub ? '<span class="sub">' + esc(sub) + '</span>' : '') + '</dd>';
  }
  function truncate(textSel, max) {
    var el = textSel.node();
    var full = textSel.text();
    if (!el || el.getComputedTextLength() <= max) return;
    textSel.append('title').text(full);
    var lo = 0, hi = full.length;
    while (lo < hi) {
      var mid = Math.ceil((lo + hi) / 2);
      el.firstChild.nodeValue = full.slice(0, mid) + '…';
      if (el.getComputedTextLength() <= max) lo = mid; else hi = mid - 1;
    }
    el.firstChild.nodeValue = full.slice(0, lo) + '…';
  }

  // Form fields (every value is escaped; names match the server's field names so errors land beside them).
  var F = {
    wrap: function (name, label, input, o) {
      return '<div class="field' + (o.cls ? ' ' + o.cls : '') + '"><label for="em-' + name + '">' + esc(label) + (o.opt ? ' <span class="opt">(optional)</span>' : '') + '</label>' + input +
        (o.hint ? '<div class="field-hint">' + esc(o.hint) + '</div>' : '') + '</div>';
    },
    text: function (name, label, value, o) {
      o = o || {};
      return F.wrap(name, label, '<input class="input" id="em-' + name + '" name="' + name + '" type="' + (o.type || 'text') + '"' + (o.list ? ' list="' + o.list + '"' : '') +
        (o.ph ? ' placeholder="' + esc(o.ph) + '"' : '') + (o.attrs || '') + ' value="' + esc(value == null ? '' : value) + '">', o);
    },
    area: function (name, label, value, o) {
      o = o || {};
      return F.wrap(name, label, '<textarea class="textarea" id="em-' + name + '" name="' + name + '" rows="' + (o.rows || 3) + '"' + (o.ph ? ' placeholder="' + esc(o.ph) + '"' : '') + '>' + esc(value == null ? '' : value) + '</textarea>', o);
    },
    select: function (name, label, options, value, o) {
      o = o || {};
      var html = o.empty !== undefined ? '<option value="">' + esc(o.empty) + '</option>' : '';
      options.forEach(function (opt) {
        html += '<option value="' + esc(opt[0]) + '"' + (String(opt[0]) === String(value == null ? '' : value) ? ' selected' : '') + '>' + esc(opt[1]) + '</option>';
      });
      return F.wrap(name, label, '<select class="select" id="em-' + name + '" name="' + name + '">' + html + '</select>', o);
    },
    check: function (name, label, checked) {
      return '<label class="check"><input type="checkbox" name="' + name + '"' + (checked ? ' checked' : '') + '> <span>' + esc(label) + '</span></label>';
    }
  };
  function vals($f) {
    var out = {};
    $f.find('[name]').each(function () {
      if ($(this).closest('[hidden]').length) return; // fields for the option not chosen
      if (this.type === 'checkbox') out[this.name] = this.checked;
      else out[this.name] = $(this).val();
    });
    return out;
  }
  function datalist(id, items) {
    var seen = {};
    return '<datalist id="' + id + '">' + items.filter(function (v) { if (!v || seen[v]) return false; seen[v] = true; return true; })
      .map(function (v) { return '<option value="' + esc(v) + '">'; }).join('') + '</datalist>';
  }

  // ------------------------------------------------------------------ the page

  DC.views.entities = function ($main, sub, params) {
    $main.addClass('flush');
    var tab = TABS.some(function (t) { return t[0] === sub[0]; }) ? sub[0] : DC.store.get('entities.tab', 'map');
    if (!TABS.some(function (t) { return t[0] === tab; })) tab = 'map';
    var D = null;   // everything from entities.overview
    var X = null;   // indexes built from it
    var L = null;   // option labels
    var opts = { closed: !!DC.store.get('entities.closed', false), owners: DC.store.get('entities.owners', true) !== false };
    var listFilter = { q: '', status: '', state: '' };
    var dueFilter = { range: '90', where: '' };
    var reviewFilter = { status: 'open', topic: '' };
    var collapsed = {};
    var lastTransform = null;
    var drawerFor = null;
    var guideSel = +params.guide || null; // the guide open on the How to renew tab
    var map = null;

    var $page = $('<div class="org-page em-page"></div>');
    var $bar = $('<div class="org-toolbar em-toolbar">' +
      '<h1>Entities</h1>' +
      '<div class="seg" role="tablist" aria-label="View">' + TABS.map(function (t) { return '<button type="button" role="tab" data-tab="' + t[0] + '">' + t[1] + '</button>'; }).join('') + '</div>' +
      '<div class="org-search">' + DC.icon('search') + '<input class="input" type="search" placeholder="Find an entity" aria-label="Find an entity" autocomplete="off"><div class="org-results" hidden></div></div>' +
      '<span class="em-toolbar-end"></span></div>');
    var $body = $('<div class="em-body"></div>');
    $page.append($bar, $body);
    $main.append($page);
    if (DC.can('entities.edit')) {
      $bar.find('.em-toolbar-end').append(
        $('<button type="button" class="btn btn-ghost btn-sm">' + DC.icon('upload') + 'Import workbook</button>').on('click', importDialog),
        $('<button type="button" class="btn btn-sm">' + DC.icon('plus') + 'Add entity</button>').on('click', function () { entityForm(null); }));
    }

    function url(withId) {
      return '#/entities/' + tab + (withId && drawerFor && drawerFor.type === 'entity' ? '?id=' + drawerFor.id
        : tab === 'guides' && guideSel ? '?guide=' + guideSel : '');
    }
    function setTab(t) {
      tab = t;
      DC.store.set('entities.tab', t);
      $bar.find('[data-tab]').removeClass('is-on').attr('aria-selected', 'false').filter('[data-tab="' + t + '"]').addClass('is-on').attr('aria-selected', 'true');
      history.replaceState(null, '', url(true));
      render();
    }
    $bar.on('click', '[data-tab]', function () { setTab($(this).data('tab')); });

    function load() {
      return DC.get('entities.overview').then(function (r) {
        D = r; L = r.labels; index(); render();
      });
    }
    /** Reload after a change, then show what was changed (or keep the open profile up to date). */
    function refresh(next) {
      return load().then(function () {
        if (next === 'close') { DC.closeDrawer(true); drawerFor = null; history.replaceState(null, '', url(false)); }
        else if (next && next.entity) openEntity(next.entity);
        else if (next && next.owner) openOwner(next.owner);
        else if (drawerFor && DC.drawerOpen) {
          if (drawerFor.type === 'entity' && X.e[drawerFor.id]) openEntity(drawerFor.id);
          else if (drawerFor.type === 'owner' && X.owners[drawerFor.id]) openOwner(drawerFor.id);
          else { DC.closeDrawer(true); drawerFor = null; }
        }
        if (next && next.steps) stepsDialog(DC.byId(D.obligations, next.steps));
      }).catch(DC.fail);
    }

    function index() {
      X = { e: {}, owners: {}, regs: {}, obls: {}, up: {}, down: {}, owned: {}, props: {}, reviews: {}, guides: {}, covers: {} };
      D.entities.forEach(function (e) { X.e[e.id] = e; });
      D.owners.forEach(function (o) { X.owners[o.id] = o; });
      D.registrations.forEach(function (r) { push(X.regs, r.entity_id, r); });
      D.obligations.forEach(function (o) { push(X.obls, o.entity_id, o); });
      D.relationships.forEach(function (r) {
        push(X.up, r.child_id, r);
        if (r.parent_entity_id) push(X.down, r.parent_entity_id, r); else push(X.owned, r.parent_owner_id, r);
      });
      D.property_links.forEach(function (l) { push(X.props, l.entity_id, l); });
      D.reviews.forEach(function (v) { if (v.entity_id) push(X.reviews, v.entity_id, v); });
      D.guides.forEach(function (g) { X.guides[g.id] = g; });
      D.obligations.forEach(function (o) { if (o.guide_id && counts(o)) push(X.covers, o.guide_id, o); }); // in due order
    }

    /** A filing someone still has to do: it applies, and its entity isn't closed. */
    function counts(o) { return o.is_active && !!X.e[o.entity_id] && X.e[o.entity_id].status !== 'closed'; }

    function activeObls(id) { return (X.obls[id] || []).filter(function (o) { return o.is_active; }); }
    function nextDue(id) { return activeObls(id).filter(function (o) { return o.next_due_date; })[0] || null; }
    function openReviews(id) { return (X.reviews[id] || []).filter(function (v) { return v.status === 'open'; }); }
    function health(e) {
      if (e.status === 'closed') return 'closed';
      var obls = activeObls(e.id), regs = X.regs[e.id] || [];
      if (obls.some(function (o) { return o.days != null && o.days < 0; }) || regs.some(function (r) { return r.standing === 'bad'; })) return 'bad';
      if (obls.some(function (o) { return (o.days != null && o.days <= 30) || o.follow_up; }) || regs.some(function (r) { return r.standing === 'attention'; })) return 'attention';
      var main = regs.filter(function (r) { return r.kind === 'home' || r.kind === 'foreign'; });
      if (e.status === 'active' && main.length && main.every(function (r) { return r.standing === 'good'; })) return 'good';
      return 'unknown';
    }
    function ownerName(r) { return r.parent_entity_id ? (X.e[r.parent_entity_id] || {}).name : (X.owners[r.parent_owner_id] || {}).name; }
    function parentKey(r) { return r.parent_entity_id ? 'e' + r.parent_entity_id : 'o' + r.parent_owner_id; }
    /** Which owner places an entity on the map: largest share, then entities before people, confirmed first, oldest link. */
    function rank(a, b) {
      return (b.percent || 0) - (a.percent || 0) || (!!b.parent_entity_id - !!a.parent_entity_id) ||
        ((b.status === 'confirmed') - (a.status === 'confirmed')) || a.id - b.id;
    }
    function ownersOf(id) { return (X.up[id] || []).slice().sort(rank); }
    function walk(start, next) {
      var seen = {}, stack = [start];
      while (stack.length) {
        var n = stack.pop();
        next(n).forEach(function (m) { if (!seen[m]) { seen[m] = true; stack.push(m); } });
      }
      return seen;
    }
    function below(id) { return walk(id, function (n) { return (X.down[n] || []).map(function (r) { return r.child_id; }); }); }
    function above(id) { return walk(id, function (n) { return (X.up[n] || []).filter(function (r) { return r.parent_entity_id; }).map(function (r) { return r.parent_entity_id; }); }); }
    function statusBadge(s) { return '<span class="badge ' + ({ active: 'ok', inactive: 'outline', closed: 'outline', unknown: 'info' }[s] || '') + '">' + esc(L.statuses[s] || s) + '</span>'; }
    function regChips(regs, mainOnly) {
      var list = regs.filter(function (r) { return !mainOnly || r.kind === 'home' || r.kind === 'foreign'; });
      if (!list.length) return '<span class="muted">' + (mainOnly && regs.length ? 'Local only' : 'None recorded') + '</span>';
      return '<span class="em-chips">' + list.map(function (r) {
        return '<span class="em-chip st-' + esc(r.standing) + '" title="' + esc(L.reg_kinds[r.kind] + ' · ' + L.standings[r.standing] + (r.status ? ' (' + r.status + ')' : '')) + '"><i></i>' +
          esc(r.jurisdiction) + (mainOnly ? '' : ' <small>' + esc(r.kind === 'home' ? 'formed here' : r.kind === 'foreign' ? 'registered' : L.reg_kinds[r.kind].toLowerCase()) + '</small>') + '</span>';
      }).join('') + '</span>';
    }

    function render() {
      if (!D) return;
      map = null;
      $body.empty().toggleClass('is-map', tab === 'map');
      if (tab === 'map') { renderMap(); return; }
      var $c = $('<div class="em-content"></div>').appendTo($body);
      if (tab === 'list') renderList($c);
      else if (tab === 'due') renderDue($c);
      else if (tab === 'guides') renderGuides($c);
      else renderReview($c);
    }

    // ------------------------------------------------------------------ map

    function buildForest() {
      var nodes = {}, primary = {}, cross = [], parentOf = {};
      D.entities.forEach(function (e) {
        if (opts.closed || e.status !== 'closed') nodes['e' + e.id] = { key: 'e' + e.id, type: 'entity', entity: e, children: [] };
      });
      if (opts.owners) D.owners.forEach(function (o) { if (X.owned[o.id]) nodes['o' + o.id] = { key: 'o' + o.id, type: 'owner', owner: o, children: [] }; });
      Object.keys(X.up).forEach(function (cid) {
        if (!nodes['e' + cid]) return;
        X.up[cid].filter(function (r) { return nodes[parentKey(r)]; }).sort(rank).forEach(function (r, i) {
          if (i === 0) primary[cid] = r; else cross.push(r);
        });
      });
      // A loop in the data (the server refuses them) would hide entities: draw that link as a cross-link instead.
      Object.keys(primary).forEach(function (cid) {
        var k = parentKey(primary[cid]), guard = 0;
        while (k && k.charAt(0) === 'e' && guard++ < 2000) {
          if (k === 'e' + cid) { cross.push(primary[cid]); delete primary[cid]; break; }
          var up = primary[k.slice(1)];
          k = up ? parentKey(up) : null;
        }
      });
      Object.keys(nodes).forEach(function (k) {
        var n = nodes[k];
        if (n.type === 'entity' && primary[n.entity.id]) {
          n.link = primary[n.entity.id];
          parentOf[k] = parentKey(n.link);
          nodes[parentOf[k]].children.push(n);
        }
      });
      var roots = [], unplaced = [];
      Object.keys(nodes).forEach(function (k) {
        var n = nodes[k];
        if (parentOf[k]) return;
        // Unplaced: nobody owns it and it owns nothing on the map (an entity that only co-owns something is still a root).
        var ownsShown = n.type === 'entity' && (X.down[n.entity.id] || []).some(function (r) { return nodes['e' + r.child_id]; });
        if (n.type === 'entity' && !ownsShown && !(X.up[n.entity.id] || []).length) unplaced.push(n.entity);
        else roots.push(n);
      });
      var name = function (n) { return n.type === 'owner' ? n.owner.name : n.entity.name; };
      (function sortAll(list) {
        list.sort(function (a, b) { return (b.children.length > 0) - (a.children.length > 0) || name(a).localeCompare(name(b)); });
        list.forEach(function (n) { sortAll(n.children); });
      })(roots);
      roots.sort(function (a, b) { return (b.type === 'owner') - (a.type === 'owner') || (b.children.length > 0) - (a.children.length > 0) || name(a).localeCompare(name(b)); });
      unplaced.sort(function (a, b) { return a.name.localeCompare(b.name); });
      var closed = opts.closed ? [] : D.entities.filter(function (e) { return e.status === 'closed'; }).sort(function (a, b) { return a.name.localeCompare(b.name); });
      return { root: { key: 'root', type: 'root', children: roots }, nodes: nodes, cross: cross, parentOf: parentOf, unplaced: unplaced, closed: closed };
    }

    function trayItem(e) {
      return '<button type="button" class="em-tray-item" data-entity="' + e.id + '"><i style="--c:' + HEALTH[health(e)].c + '"></i><span>' + esc(e.name) + '</span></button>';
    }
    function tray(forest) {
      if (!forest.unplaced.length && !forest.closed.length) return '';
      var open = DC.store.get('entities.tray', true) !== false;
      var $t = $('<div class="em-tray' + (open ? '' : ' is-closed') + '"><button type="button" class="em-tray-head" aria-expanded="' + open + '"><strong>Not on the map</strong><span class="n">' +
        (forest.unplaced.length + forest.closed.length) + '</span>' + DC.icon('down') + '</button><div class="em-tray-body"></div></div>');
      var html = '';
      if (forest.unplaced.length) {
        html += '<div class="em-tray-label">Not placed yet</div><p class="em-tray-hint">No owner recorded. Open one and add who owns it' +
          (D.can_edit ? '' : ' (someone with edit access can)') + '.</p>' + forest.unplaced.map(trayItem).join('');
      }
      if (forest.closed.length) html += '<div class="em-tray-label">Closed</div>' + forest.closed.map(trayItem).join('');
      $t.find('.em-tray-body').html(html);
      $t.on('click', '.em-tray-head', function () {
        var nowOpen = $t.hasClass('is-closed');
        $t.toggleClass('is-closed', !nowOpen);
        $(this).attr('aria-expanded', String(nowOpen));
        DC.store.set('entities.tray', nowOpen);
      });
      $t.on('click', '[data-entity]', function () { openEntity(+$(this).data('entity')); });
      return $t;
    }

    function renderMap() {
      if (!D.entities.length) { renderEmpty(); return; }
      var forest = buildForest();
      var $stage = $('<div class="org-stage em-stage"></div>').appendTo($body);
      var $controls = $('<div class="org-controls">' + [['in', 'zoomin', 'Zoom in'], ['out', 'zoomout', 'Zoom out'], ['fit', 'fit', 'Fit to screen'], ['expand', 'expand', 'Expand all'], ['collapse', 'collapse', 'Collapse all']].map(function (b) {
        return '<button type="button" class="icon-btn" data-act="' + b[0] + '" aria-label="' + b[2] + '" title="' + b[2] + '">' + DC.icon(b[1]) + '</button>';
      }).join('') + '</div>');
      var $legend = $('<div class="org-legend em-legend">' + ['good', 'attention', 'bad', 'unknown', 'closed'].map(function (k) {
        return '<span><i style="--c:' + HEALTH[k].c + '"></i>' + esc(HEALTH[k].label) + '</span>';
      }).join('') + '<span class="muted">Line: owner · dashed: not confirmed · dotted: also owned by</span></div>');
      var $opts = $('<div class="em-mapopts">' +
        '<button type="button" class="chip' + (opts.owners ? ' is-on' : '') + '" data-opt="owners" aria-pressed="' + opts.owners + '">People and outside owners</button>' +
        '<button type="button" class="chip' + (opts.closed ? ' is-on' : '') + '" data-opt="closed" aria-pressed="' + opts.closed + '">Closed entities</button></div>');
      var $tray = tray(forest);
      $stage.append($controls, $legend, $opts, $tray);

      var svg = d3.select($stage[0]).insert('svg', ':first-child').attr('role', 'img').attr('aria-label', 'Map of business entities and who owns them');
      var g = svg.append('g');
      var gCross = g.append('g'), gLinks = g.append('g'), gNodes = g.append('g'), gPct = g.append('g');
      var zoom = d3.zoom().scaleExtent([0.12, 2.2]).on('zoom', function (ev) { g.attr('transform', ev.transform); lastTransform = ev.transform; });
      svg.call(zoom).on('dblclick.zoom', null);
      var root = null;

      function size(d) { return d.data.type === 'owner' ? OWNER : CARD; }
      function kids(n) { return n.children && n.children.length && !collapsed[n.key] ? n.children : null; }
      function countAll(n) { return n.children.reduce(function (s, c) { return s + 1 + countAll(c); }, 0); }
      function diag(s, t) {
        var sx = s.px + size(s).w, sy = s.py, tx = t.px, ty = t.py, mx = (sx + tx) / 2;
        if (tx < sx + 30) mx = Math.max(sx, tx) + 60; // a parent further right than its child: loop around
        return 'M' + sx + ',' + sy + 'C' + mx + ',' + sy + ' ' + (tx < sx + 30 ? tx - 60 : mx) + ',' + ty + ' ' + tx + ',' + ty;
      }

      function drawNode(sel, d) {
        var s = size(d);
        if (d.data.type === 'owner') {
          var o = d.data.owner;
          sel.style('--c', o.kind === 'person' ? '#3A3938' : '#737170');
          sel.append('rect').attr('class', 'oc-card').attr('width', s.w).attr('height', s.h).attr('rx', s.h / 2);
          sel.append('circle').attr('class', 'oc-avatar-bg').attr('cx', 29).attr('cy', s.h / 2).attr('r', 19);
          sel.append('text').attr('class', 'oc-initials').attr('x', 29).attr('y', s.h / 2).text(initials(o.name));
          truncate(sel.append('text').attr('class', 'oc-name').attr('x', 58).attr('y', 25).text(o.name), s.w - 84);
          sel.append('text').attr('class', 'oc-meta').attr('x', 58).attr('y', 42).text((o.kind === 'person' ? 'Person' : 'Outside owner') + ' · owns ' + (X.owned[o.id] || []).length);
        } else {
          var e = d.data.entity, nd = nextDue(e.id), flags = openReviews(e.id).length;
          sel.style('--c', HEALTH[health(e)].c).classed('is-closed', e.status === 'closed');
          sel.append('rect').attr('class', 'oc-card').attr('width', s.w).attr('height', s.h).attr('rx', 14);
          sel.append('rect').attr('class', 'oc-band').attr('x', 0).attr('y', 12).attr('width', 4).attr('height', s.h - 24).attr('rx', 2);
          truncate(sel.append('text').attr('class', 'oc-name').attr('x', 18).attr('y', 23).text(e.name), s.w - (flags ? 66 : 42));
          truncate(sel.append('text').attr('class', 'oc-title').attr('x', 18).attr('y', 41).text([e.entity_type, e.formation_state, L.statuses[e.status]].filter(Boolean).join(' · ')), s.w - 42);
          var due = nd ? (nd.days < 0 ? 'Overdue since ' : 'Due ') + DC.date.md(nd.next_due_date) + ': ' + nd.title
            : (activeObls(e.id).length ? 'Due date to confirm' : 'No filings recorded');
          truncate(sel.append('text').attr('class', 'oc-meta em-due' + (nd && nd.days <= 30 ? ' is-soon' : '')).attr('x', 18).attr('y', 58).text(due), s.w - 42);
          if (flags) {
            var fg = sel.append('g').attr('class', 'em-flag').attr('transform', 'translate(' + (s.w - 24) + ',20)');
            fg.append('title').text(DC.plural(flags, 'open review item'));
            fg.append('circle').attr('r', 9);
            fg.append('text').text(flags);
          }
        }
        var tg = sel.append('g').attr('class', 'oc-toggle').attr('transform', 'translate(' + s.w + ',' + (s.h / 2) + ')')
          .on('click', function (ev) { ev.stopPropagation(); collapsed[d.data.key] = !collapsed[d.data.key]; draw(); });
        tg.append('circle').attr('r', 12);
        tg.append('text');
      }

      function draw() {
        root = d3.hierarchy(forest.root, kids);
        d3.tree().nodeSize([CARD.h + GAP_Y, COL]).separation(function (a, b) { return a.parent === b.parent ? 1 : 1.15; })(root);
        var nodes = root.descendants().filter(function (d) { return d.depth > 0; });
        var byKey = {};
        nodes.forEach(function (d) { d.px = d.y - COL; d.py = d.x; byKey[d.data.key] = d; });
        var links = root.links().filter(function (l) { return l.source.depth > 0; });
        var cross = forest.cross.filter(function (r) { return byKey['e' + r.child_id] && byKey[parentKey(r)]; });

        gLinks.selectAll('path').data(links, function (l) { return l.target.data.key; }).join('path')
          .attr('class', function (l) { return 'oc-link' + (l.target.data.link.status === 'pending' ? ' is-pending' : ''); })
          .attr('d', function (l) { return diag(l.source, l.target); });
        gCross.selectAll('path').data(cross, function (r) { return r.id; }).join('path')
          .attr('class', 'em-cross').attr('d', function (r) { return diag(byKey[parentKey(r)], byKey['e' + r.child_id]); })
          .each(function (r) {
            d3.select(this).selectAll('title').data([r]).join('title')
              .text(ownerName(r) + ' also owns ' + X.e[r.child_id].name + (r.percent != null ? ' (' + pct(r.percent) + ')' : ''));
          });
        var labels = links.filter(function (l) { return l.target.data.link.percent != null; }).map(function (l) {
          return { key: l.target.data.key, x: l.target.px - 8, y: l.target.py - 6, text: pct(l.target.data.link.percent) };
        }).concat(cross.filter(function (r) { return r.percent != null; }).map(function (r) {
          var t = byKey['e' + r.child_id];
          return { key: 'x' + r.id, x: t.px - 8, y: t.py + 15, text: pct(r.percent) };
        }));
        gPct.selectAll('text').data(labels, function (l) { return l.key; }).join('text')
          .attr('class', 'em-pct').attr('x', function (l) { return l.x; }).attr('y', function (l) { return l.y; }).text(function (l) { return l.text; });

        var sel = gNodes.selectAll('g.oc-node').data(nodes, function (d) { return d.data.key; });
        sel.exit().remove();
        var enter = sel.enter().append('g')
          .attr('class', function (d) { return 'oc-node em-node em-' + d.data.type; })
          .attr('tabindex', 0).attr('role', 'button')
          .attr('aria-label', function (d) { return d.data.type === 'owner' ? d.data.owner.name + ', owner' : d.data.entity.name; })
          .on('click', function (ev, d) { ev.stopPropagation(); activate(d); })
          .on('keydown', function (ev, d) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); activate(d); } });
        enter.each(function (d) { drawNode(d3.select(this), d); });
        enter.merge(sel)
          .attr('transform', function (d) { return 'translate(' + d.px + ',' + (d.py - size(d).h / 2) + ')'; })
          .each(function (d) {
            var tg = d3.select(this).select('.oc-toggle');
            tg.style('display', d.data.children.length ? null : 'none');
            tg.select('text').text(collapsed[d.data.key] ? String(countAll(d.data)) : '–');
            tg.attr('aria-label', collapsed[d.data.key] ? 'Show what it owns' : 'Hide what it owns');
          });
        return byKey;
      }

      function activate(d) {
        if (d.data.type === 'owner') openOwner(d.data.owner.id);
        else openEntity(d.data.entity.id);
      }

      function leftEdge() { return $tray && $tray.length && !$tray.hasClass('is-closed') && $stage.width() > 900 ? 290 : 24; }
      function fit(duration) {
        var nodes = root.descendants().filter(function (d) { return d.depth > 0; });
        if (!nodes.length) return;
        var minX = Infinity, maxX = -Infinity, minY = Infinity, maxY = -Infinity;
        nodes.forEach(function (d) {
          var s = size(d);
          minX = Math.min(minX, d.px - 40); maxX = Math.max(maxX, d.px + s.w + 14);
          minY = Math.min(minY, d.py - s.h / 2); maxY = Math.max(maxY, d.py + s.h / 2);
        });
        var left = leftEdge(), bottom = ($legend.outerHeight() || 0) + 24, w = $stage.width() - left, h = $stage.height() - 56 - bottom;
        var scale = Math.max(0.3, Math.min(1, 0.94 * Math.min(w / (maxX - minX || 1), h / (maxY - minY || 1))));
        var tx = left + (w - (maxX - minX) * scale) / 2 - minX * scale;
        var ty = 52 + (h - (maxY - minY) * scale) / 2 - minY * scale;
        if ((maxX - minX) * scale > w) tx = left - minX * scale;
        if ((maxY - minY) * scale > h) ty = 60 - minY * scale;
        svg.transition().duration(duration || 0).call(zoom.transform, d3.zoomIdentity.translate(tx, ty).scale(scale));
      }

      /** Open the branches above an entity, centre it and highlight it. False if it isn't on the map. */
      function reveal(id) {
        var key = 'e' + id;
        if (forest.nodes[key]) for (var k = forest.parentOf[key]; k; k = forest.parentOf[k]) delete collapsed[k];
        var byKey = draw();
        var t = byKey[key];
        if (!t) {
          // Not placed yet, or closed: point at it in the tray instead.
          var $item = $stage.find('.em-tray').removeClass('is-closed').find('.em-tray-item').removeClass('is-hit').filter('[data-entity="' + id + '"]').addClass('is-hit');
          if ($item[0]) $item[0].scrollIntoView({ block: 'nearest' });
          return false;
        }
        var k2 = Math.max(d3.zoomTransform(svg.node()).k, 0.85);
        var w = $stage.width(), h = $stage.height();
        svg.transition().duration(450).call(zoom.transform, d3.zoomIdentity.translate(w / 2 - (t.px + CARD.w / 2) * k2, h / 2 - t.py * k2).scale(k2));
        gNodes.selectAll('g.oc-node').classed('is-hit', function (d) { return d.data.key === key; });
        setTimeout(function () { gNodes.selectAll('g.oc-node').classed('is-hit', false); }, 4000);
        return true;
      }

      $controls.on('click', '[data-act]', function () {
        var act = $(this).data('act');
        if (act === 'in') svg.transition().duration(250).call(zoom.scaleBy, 1.25);
        if (act === 'out') svg.transition().duration(250).call(zoom.scaleBy, 0.8);
        if (act === 'fit') fit(400);
        if (act === 'expand') { collapsed = {}; draw(); fit(400); }
        if (act === 'collapse') {
          collapsed = {};
          forest.root.children.forEach(function (n) { if (n.children.length) collapsed[n.key] = true; });
          draw(); fit(400);
        }
      });
      $opts.on('click', '[data-opt]', function () {
        var k = $(this).data('opt');
        opts[k] = !opts[k];
        DC.store.set('entities.' + k, opts[k]);
        lastTransform = null;
        render();
      });

      draw();
      if (lastTransform) svg.call(zoom.transform, lastTransform); else fit(0);
      map = { reveal: reveal };
    }

    function renderEmpty() {
      var $c = $('<div class="em-content"></div>').appendTo($body.removeClass('is-map'));
      var $p = $('<div class="panel"><div class="empty"><strong>No business entities yet</strong>' +
        esc(D.can_edit ? 'Import the entity workbook to load them, or add them one at a time.' : 'Someone with edit access can import the entity workbook.') + '</div></div>');
      if (D.can_edit) {
        $p.find('.empty').append($('<div class="em-empty-actions"></div>').append(
          $('<button type="button" class="btn btn-sm">' + DC.icon('upload') + 'Import workbook</button>').on('click', importDialog),
          $('<button type="button" class="btn btn-ghost btn-sm">' + DC.icon('plus') + 'Add entity</button>').on('click', function () { entityForm(null); })));
      }
      $c.append($p);
    }

    // ------------------------------------------------------------------ summary numbers

    function kpis() {
      var live = D.entities.filter(function (e) { return e.status !== 'closed'; });
      var obls = D.obligations.filter(function (o) { return o.is_active && o.next_due_date && X.e[o.entity_id] && X.e[o.entity_id].status !== 'closed'; });
      var overdue = obls.filter(function (o) { return o.days < 0; }).length;
      var d30 = obls.filter(function (o) { return o.days >= 0 && o.days <= 30; }).length;
      var d90 = obls.filter(function (o) { return o.days >= 0 && o.days <= 90; }).length;
      var flags = D.reviews.filter(function (v) { return v.status === 'open'; }).length;
      // Same rule as the map's tray (closed entities hidden): no owner recorded and owns nothing that's still open.
      var unplaced = live.filter(function (e) {
        return !(X.up[e.id] || []).length && !(X.down[e.id] || []).some(function (r) { return X.e[r.child_id] && X.e[r.child_id].status !== 'closed'; });
      }).length;
      function k(label, value, foot, cls, go) {
        return '<button type="button" class="kpi' + (cls ? ' ' + cls : '') + '" data-go="' + go + '"><div class="k-label">' + esc(label) + '</div><div class="k-value">' + value + '</div><div class="k-foot">' + esc(foot) + '</div></button>';
      }
      return '<div class="kpis em-kpis">' +
        k('Entities', live.length, unplaced ? unplaced + ' not placed on the map yet' : 'All placed on the map', '', 'map') +
        k('Overdue', overdue, overdue ? 'Needs action now' : 'Nothing overdue', overdue ? 'alert-kpi' : '', 'due:overdue') +
        k('Due in 30 days', d30, 'Filings and payments', d30 ? 'warn' : '', 'due:30') +
        k('Due in 90 days', d90, 'Including the next 30', '', 'due:90') +
        k('To review', flags, 'Open conflicts and questions', flags ? 'warn' : '', 'review') + '</div>';
    }
    function bindKpis($c) {
      $c.on('click', '[data-go]', function () {
        var go = String($(this).data('go')).split(':');
        if (go[0] === 'due') dueFilter.range = go[1];
        setTab(go[0]);
      });
    }

    // ------------------------------------------------------------------ list

    function renderList($c) {
      var states = {};
      D.entities.forEach(function (e) { if (e.formation_state) states[e.formation_state] = true; });
      var $filters = $('<div class="filters">' +
        '<input class="input search" type="search" placeholder="Filter by name, file number, state or DBA" aria-label="Filter entities" value="' + esc(listFilter.q) + '">' +
        '<select class="select" name="status" aria-label="Status"><option value="">Every status</option>' + pairs(L.statuses).map(function (s) { return '<option value="' + s[0] + '"' + (listFilter.status === s[0] ? ' selected' : '') + '>' + esc(s[1]) + '</option>'; }).join('') + '</select>' +
        '<select class="select" name="state" aria-label="Formed in"><option value="">Formed anywhere</option>' + Object.keys(states).sort().map(function (s) { return '<option' + (listFilter.state === s ? ' selected' : '') + '>' + esc(s) + '</option>'; }).join('') + '</select>' +
        '<span class="count"></span></div>');
      var $wrap = $('<div class="table-wrap"></div>');
      $c.append(kpis(), $filters, $wrap);
      bindKpis($c);
      function text(e) {
        return [e.name, e.legal_name, e.aliases, e.file_number, e.dba, e.formation_state, e.entity_type]
          .concat((X.regs[e.id] || []).map(function (r) { return [r.file_number, r.account_number, r.jurisdiction].join(' '); })).filter(Boolean).join(' ').toLowerCase();
      }
      function draw() {
        var q = listFilter.q.trim().toLowerCase();
        var list = D.entities.filter(function (e) {
          return (!q || text(e).indexOf(q) !== -1) && (!listFilter.status || e.status === listFilter.status) && (!listFilter.state || e.formation_state === listFilter.state);
        });
        $filters.find('.count').text(DC.plural(list.length, 'entity', 'entities'));
        if (!list.length) { $wrap.html('<div class="empty"><strong>No entities match</strong>Try a different filter.</div>'); return; }
        $wrap.html('<table class="table"><thead><tr><th>Entity</th><th class="hide-sm">Type and formation</th><th>Registered in</th><th>Next due</th><th class="hide-sm">Owned by</th><th>Status</th></tr></thead><tbody>' +
          list.map(function (e) {
            var nd = nextDue(e.id), owners = ownersOf(e.id);
            return '<tr class="clickable' + (e.status === 'closed' ? ' is-off' : '') + '" data-id="' + e.id + '" tabindex="0">' +
              '<td><span class="em-dot" style="--c:' + HEALTH[health(e)].c + '" title="' + esc(HEALTH[health(e)].label) + '"></span><strong>' + esc(e.name) + '</strong>' +
                (e.legal_name && e.legal_name !== e.name ? '<div class="sub">' + esc(e.legal_name) + '</div>' : '') + '</td>' +
              '<td class="hide-sm">' + esc(e.entity_type || '') + '<div class="sub">' + esc([e.formation_state, fmt(e.formation_date)].filter(Boolean).join(' · ')) + '</div></td>' +
              '<td>' + regChips(X.regs[e.id] || [], true) + '</td>' +
              '<td>' + (nd ? '<span class="nowrap' + (nd.days < 0 ? ' em-late' : '') + '">' + esc(fmt(nd.next_due_date)) + '</span><div class="sub">' + esc(nd.title) + '</div>' : '<span class="muted">—</span>') + '</td>' +
              '<td class="hide-sm">' + (owners.length ? esc(ownerName(owners[0])) + (owners.length > 1 ? '<div class="sub">+ ' + (owners.length - 1) + ' more</div>' : '') : '<span class="badge warn">Not placed</span>') + '</td>' +
              '<td>' + statusBadge(e.status) + '</td></tr>';
          }).join('') + '</tbody></table>');
      }
      $filters.on('input', '.search', DC.debounce(function () { listFilter.q = $filters.find('.search').val(); draw(); }, 120));
      $filters.on('change', 'select', function () { listFilter[this.name] = this.value; draw(); });
      $wrap.on('click', 'tr[data-id]', function () { openEntity(+$(this).data('id')); });
      $wrap.on('keydown', 'tr[data-id]', function (ev) { if (ev.key === 'Enter') openEntity(+$(this).data('id')); });
      draw();
    }

    // ------------------------------------------------------------------ due dates

    function renderDue($c) {
      var places = {};
      D.obligations.forEach(function (o) { if (o.jurisdiction) places[o.jurisdiction] = true; });
      var $filters = $('<div class="filters"><div class="seg" role="group" aria-label="Which deadlines">' +
        [['overdue', 'Overdue'], ['30', '30 days'], ['90', '90 days'], ['365', '12 months'], ['all', 'All'], ['follow', 'Follow-up']].map(function (r) {
          return '<button type="button" data-range="' + r[0] + '"' + (dueFilter.range === r[0] ? ' class="is-on"' : '') + '>' + r[1] + '</button>';
        }).join('') + '</div>' +
        '<select class="select" name="where" aria-label="Jurisdiction"><option value="">Every jurisdiction</option>' + Object.keys(places).sort().map(function (p) {
          return '<option' + (dueFilter.where === p ? ' selected' : '') + '>' + esc(p) + '</option>';
        }).join('') + '</select><span class="count"></span></div>');
      var $list = $('<div class="panel em-due-list"></div>');
      $c.append(kpis(), $filters, $list,
        '<p class="small muted em-foot">Each filing keeps its own due date and reminder lead time (30 days unless changed), ready for calendar reminders. ' +
        'Amounts marked “not verified” come from the published fee schedule but couldn’t be confirmed for that entity.</p>');
      bindKpis($c);
      function draw() {
        var list = D.obligations.filter(function (o) {
          if (!counts(o)) return false;
          if (dueFilter.where && o.jurisdiction !== dueFilter.where) return false;
          if (dueFilter.range === 'follow') return o.follow_up || !o.next_due_date;
          if (!o.next_due_date) return dueFilter.range === 'all';
          if (dueFilter.range === 'overdue') return o.days < 0;
          return dueFilter.range === 'all' || o.days <= +dueFilter.range;
        });
        $filters.find('.count').text(DC.plural(list.length, 'filing'));
        if (!list.length) { $list.html('<div class="empty"><strong>Nothing here</strong>' + (dueFilter.range === 'overdue' ? 'Nothing is overdue.' : 'No filings match.') + '</div>'); return; }
        var groups = [], at = {};
        list.forEach(function (o) {
          var k = !o.next_due_date ? 'zz' : o.days < 0 ? '00' : o.next_due_date.slice(0, 7);
          if (!at[k]) { at[k] = { key: k, label: k === 'zz' ? 'Due date to confirm' : k === '00' ? 'Overdue' : DC.date.monthYear(o.next_due_date), items: [] }; groups.push(at[k]); }
          at[k].items.push(o);
        });
        groups.sort(function (a, b) { return a.key < b.key ? -1 : 1; });
        $list.html(groups.map(function (gr) {
          return '<div class="em-due-head"><span>' + esc(gr.label) + '</span><span class="n">' + gr.items.length + '</span></div>' + gr.items.map(dueItem).join('');
        }).join(''));
      }
      $filters.on('click', '[data-range]', function () { dueFilter.range = String($(this).data('range')); $filters.find('[data-range]').removeClass('is-on'); $(this).addClass('is-on'); draw(); });
      $filters.on('change', 'select', function () { dueFilter.where = this.value; draw(); });
      $list.on('click', '.list-item', function (ev) { if (!$(ev.target).closest('a,button').length) openEntity(+$(this).data('entity')); });
      $list.on('click', '.js-done-obl', function () { doneForm(DC.byId(D.obligations, $(this).data('id'))); });
      $list.on('click', '.js-steps', function () { stepsDialog(DC.byId(D.obligations, $(this).data('id'))); });
      draw();
    }
    function dueItem(o) {
      var e = X.e[o.entity_id];
      var dt = o.next_due_date ? DC.date.parse(o.next_due_date) : null;
      var box = dt ? '<div class="li-date' + (o.days < 0 ? ' is-late' : '') + '"><div class="m">' + DC.date.MONTHS[dt.getUTCMonth()].slice(0, 3) + '</div><div class="d">' + dt.getUTCDate() + '</div></div>'
        : '<div class="li-date"><div class="m">Date</div><div class="d">?</div></div>';
      var bits = [o.jurisdiction,
        o.amount != null ? money(o.amount) + (o.amount_verified ? '' : ' (not verified)') : (o.amount_note ? (o.amount_note.length <= 48 ? o.amount_note : 'Amount: see the profile') : null),
        reminderText(o, true)].filter(Boolean);
      var side = (o.next_due_date ? '<span class="badge ' + (o.days < 0 ? 'danger' : o.days <= 30 ? 'warn' : 'outline') + '">' + esc(when(o.days)) + '</span>' : '') +
        (o.follow_up && !o.follow_up_note ? '<span class="badge warn">' + DC.icon('alert') + 'Follow up</span>' : '') + // the note itself says it, below the title
        stepsBtn(o) + ext(o.file_url, 'File / pay', 'btn btn-ghost btn-xs em-ext-btn') +
        (D.can_edit ? '<button type="button" class="btn btn-quiet btn-xs js-done-obl" data-id="' + o.id + '">' + DC.icon('check') + 'Done</button>' : '');
      return '<div class="list-item clickable" data-entity="' + o.entity_id + '">' + box +
        '<div class="li-body"><div class="li-main">' + esc(e.name) + ' — ' + esc(o.title) + '</div><div class="li-sub">' + esc(bits.join(' · ')) + '</div>' +
        (o.follow_up && o.follow_up_note ? '<div class="li-sub em-warn-text">' + DC.icon('alert') + esc(o.follow_up_note) + '</div>' : '') + '</div>' +
        '<div class="li-side">' + side + '</div></div>';
    }

    // ------------------------------------------------------------------ how to renew

    function stepsBtn(o) {
      return X.guides[o.guide_id] ? '<button type="button" class="btn btn-ghost btn-xs js-steps" data-id="' + o.id + '">' + DC.icon('steps') + 'Steps</button>' : '';
    }
    /** The registration or license a filing is for: the linked one, else the only one there. */
    function regOf(o) {
      var regs = X.regs[o.entity_id] || [], there = regs.filter(function (r) { return r.jurisdiction === o.jurisdiction; });
      return DC.byId(regs, o.registration_id) || (there.length === 1 ? there[0] : null);
    }
    /** The numbers an agency looks an entity up by: [label, value]. */
    function numbersOf(o) {
      var e = X.e[o.entity_id], r = regOf(o), local = !!r && r.kind === 'license';
      var file = r ? r.file_number : o.jurisdiction === e.formation_state ? e.file_number : null;
      return [[local ? 'License' : o.jurisdiction === 'Georgia' ? 'Control number' : 'File number', file]]
        .concat(r && r.account_number ? [['Account', r.account_number]] : [], local && e.sic ? [['SIC', e.sic]] : []);
    }
    /** What the agency's site or form asks for, from the entity's own record, ready to copy. */
    function askedHtml(o) {
      var e = X.e[o.entity_id], r = regOf(o) || {}, local = r.kind === 'license';
      var row = function (label, value, extra) {
        return value ? '<dt>' + esc(label) + '</dt><dd>' + copyBtn(value, label) + (extra || '') + '</dd>' : '';
      };
      return '<div class="em-asked"><div class="section-title">You’ll be asked for</div><dl class="dl em-dl">' +
        numbersOf(o).map(function (n) { return n[1] ? row(n[0], n[1]) : '<dt>' + esc(n[0]) + '</dt><dd class="muted">Not recorded yet</dd>'; }).join('') +
        row('Legal name', e.legal_name || e.name) + row('DBA', r.dba || e.dba) +
        (local
          ? row('NAICS', e.naics) + row('Location', r.address) + (e.has_ein ? '<dt>EIN</dt><dd>' + einHtml(e) + '</dd>' : '') +
            dd(r.expires_on && r.expires_on < D.today ? 'License expired' : 'License expires', fmt(r.expires_on))
          : row('Registered agent', r.registered_agent) + row('Agent address', r.agent_address) + row('Principal office', e.principal_address)) +
        '</dl>' + (local && r.notes ? '<div class="em-asked-note">' + esc(r.notes) + '</div>' : '') + '</div>';
    }

    /** A guide's body: where to start, what to have ready, the steps, what to watch for, who to ask. o: the filing, when it's for one. */
    function guideHtml(g, o) {
      var part = function (title, html) { return html ? '<div class="section-title">' + title + '</div>' + html : ''; };
      var own = o && o.file_url && host(o.file_url) !== host(g.portal_url) ? ext(o.file_url, host(o.file_url), 'btn btn-ghost btn-sm') : '';
      var start = ext(g.portal_url, 'Open ' + (g.portal_name || host(g.portal_url)), 'btn btn-sm') + own;
      return (start ? '<div class="em-start">' + start + '</div>' : '') +
        (g.sign_in ? '<div class="em-signin">' + DC.icon('key') + '<div>' + lines(g.sign_in).map(rich).join('<br>') + '</div></div>' : '') +
        (g.have_ready ? part('Have ready', listOf('ul', 'em-ready', g.have_ready)) : '') +
        (g.steps ? part('Steps', listOf('ol', 'em-steps', g.steps)) : '') +
        (g.watch_out ? '<div class="em-watch"><strong>' + DC.icon('alert') + 'Watch out for</strong>' + listOf('ul', 'em-ul', g.watch_out) + '</div>' : '') +
        (g.contact ? part('Questions', '<div class="em-contact">' + lines(g.contact).map(rich).join('<br>') + '</div>') : '') +
        (g.checked_on || g.source ? '<div class="em-source">' + (g.checked_on ? 'Checked ' + esc(fmt(g.checked_on)) + (g.source ? ' against ' : '') : 'Source: ') + lines(g.source).map(rich).join(' · ') + '</div>' : '');
    }

    /** How to renew one entity's filing: its own numbers first, then the shared guide. */
    function stepsDialog(o) {
      var e = o && X.e[o.entity_id], g = o && X.guides[o.guide_id];
      if (!e || !g) return;
      var cls = o.days == null ? 'info' : o.days < 0 ? 'danger' : o.days <= 30 ? 'warn' : 'outline';
      var facts = [o.window_opens ? (o.window_opens > D.today ? 'Opens ' + fmt(o.window_opens) : 'Open now') : '',
        o.amount != null ? money(o.amount) + (o.amount_verified ? '' : ' (not verified)') : '', o.amount_note, o.last_done_on ? 'Last done ' + fmt(o.last_done_on) : ''].filter(Boolean);
      var $b = $('<div class="em-how"></div>').html(
        '<div class="em-next"><strong>' + (o.next_due_date ? 'Due ' + esc(fmt(o.next_due_date)) : 'Due date to confirm') + '</strong>' +
          (o.next_due_date ? '<span class="badge ' + cls + '">' + esc(when(o.days)) + '</span>' : '') + '</div>' +
        (facts.length ? '<div class="small muted">' + esc(facts.join(' · ')) + '</div>' : '') +
        (o.follow_up && o.follow_up_note ? '<div class="em-warn-text small">' + DC.icon('alert') + esc(o.follow_up_note) + '</div>' : '') +
        (g.summary ? '<p class="em-sum">' + rich(g.summary) + '</p>' : '') + askedHtml(o) + guideHtml(g, o));
      bindCopy($b);
      bindEin($b, e);
      var same = (X.covers[g.id] || []).length;
      var foot = [$('<button type="button" class="btn btn-quiet btn-sm"></button>').text(same > 1 ? 'All ' + same + ' filings like this' : 'Open the guide').on('click', function () { openGuide(g.id); })];
      if (D.can_edit) {
        foot.push($('<button type="button" class="btn btn-quiet btn-sm">' + DC.icon('edit') + 'Edit guide</button>').on('click', function () { d.close(); guideForm(g, o.id); }), $('<span class="spacer"></span>'),
          $('<button type="button" class="btn">' + DC.icon('check') + 'Mark done</button>').on('click', function () { d.close(); doneForm(o); }));
      }
      var d = DC.dialog({ title: o.title, eyebrow: e.name + ' · how to renew', wide: true, body: $b, foot: foot });
    }
    function openGuide(id) {
      DC.closeDialogs();
      DC.closeDrawer(true);
      drawerFor = null;
      guideSel = id;
      setTab('guides');
    }

    /** Checklists for every renewal come first, then whatever is due soonest. */
    function guideList() {
      var due = function (g) { return ((X.covers[g.id] || [])[0] || {}).next_due_date || '9999'; };
      return D.guides.slice().sort(function (a, b) {
        return (!!a.jurisdiction - !!b.jurisdiction) || (due(a) < due(b) ? -1 : due(a) > due(b) ? 1 : 0) || a.title.localeCompare(b.title);
      });
    }
    function entityCount(list) { var seen = {}; return list.filter(function (o) { return seen[o.entity_id] ? false : (seen[o.entity_id] = true); }).length; }
    function overdue(list) { return list.filter(function (o) { return o.next_due_date && o.days < 0; }).length; }
    /** "$1,840", or nothing when some amounts aren't known. */
    function totalOf(list) {
      return list.length && list.every(function (o) { return o.amount != null; }) ? money(list.reduce(function (n, o) { return n + Number(o.amount); }, 0)) : '';
    }
    function dueBadge(o) { return '<span class="badge ' + (o.days < 0 ? 'danger' : o.days <= 30 ? 'warn' : 'outline') + '">' + esc(when(o.days)) + '</span>'; }

    function renderGuides($c) {
      var list = guideList();
      if (!list.length) {
        $c.html('<div class="panel"><div class="empty"><strong>No renewal guides yet</strong>A guide holds the steps, documents and links for one kind of renewal, shared by every entity that files it.<div class="em-empty-actions"></div></div></div>');
        if (D.can_edit) {
          $c.find('.em-empty-actions').append($('<button type="button" class="btn btn-sm">' + DC.icon('plus') + 'Add a guide</button>').on('click', function () { guideForm(null); }),
            $('<button type="button" class="btn btn-ghost btn-sm">' + DC.icon('upload') + 'Import workbook</button>').on('click', importDialog));
        }
        return;
      }
      var g = X.guides[guideSel] || list[0];
      guideSel = g.id;
      history.replaceState(null, '', url(true));
      var covers = X.covers[g.id] || [], n = entityCount(covers), over = overdue(covers), next = covers.filter(function (o) { return o.next_due_date && o.days >= 0; })[0];
      var line = function (x) {
        var c = X.covers[x.id] || [], d = c[0] && c[0].next_due_date, over = overdue(c);
        return x.jurisdiction ? (c.length ? DC.plural(entityCount(c), 'entity', 'entities') + (d ? ' · ' + (over ? over + ' overdue' : DC.date.full(d)) : '') : 'Nothing uses it yet') : 'For every renewal';
      };
      var late = function (x) { var c = (X.covers[x.id] || [])[0]; return c && c.days != null && c.days <= 30 ? ' is-' + (c.days < 0 ? 'late' : 'soon') : ''; };
      var $w = $('<div class="em-guides"></div>').html(
        '<nav class="em-guide-nav" aria-label="Renewal guides">' + list.map(function (x) {
          return '<button type="button" data-guide="' + x.id + '"' + (x === g ? ' class="is-on" aria-current="true"' : '') + '><strong>' + esc(x.title) + '</strong><span class="' + late(x).trim() + '">' + esc(line(x)) + '</span></button>';
        }).join('') + (D.can_edit ? '<button type="button" class="btn btn-ghost btn-sm js-add-guide">' + DC.icon('plus') + 'Add a guide</button>' : '') + '</nav>' +
        '<div class="em-guide-pick">' + F.select('guide_pick', 'Guide', list.map(function (x) { return [x.id, x.title + ' (' + line(x) + ')']; }), g.id) + '</div>' +
        '<article class="panel em-guide"><div class="em-guide-head"><div><div class="eyebrow">' + esc(g.jurisdiction || 'Every renewal') + '</div><h2>' + esc(g.title) + '</h2></div><span class="em-item-actions">' +
          '<button type="button" class="icon-btn em-mini js-copy-guide" aria-label="Copy link" title="Copy link">' + DC.icon('link') + '</button>' + (D.can_edit ? editBtn('js-edit-guide', g.id, 'Edit guide') : '') + '</span></div>' +
          (g.summary ? '<p class="em-sum">' + rich(g.summary) + '</p>' : '') +
          (n ? '<div class="em-chips em-guide-facts"><span class="badge info">' + DC.plural(n, 'entity', 'entities') + '</span>' + (over ? '<span class="badge danger">' + over + ' overdue</span>' : '') +
            (next ? '<span class="badge outline">Next due ' + esc(fmt(next.next_due_date)) + '</span>' + dueBadge(next) : '') +
            (totalOf(covers) ? '<span class="badge outline">' + esc(totalOf(covers)) + ' in all</span>' : '') + '</div>' : '') +
          guideHtml(g) + (g.jurisdiction ? coversHtml(g) : seasonHtml()) + '</article>').appendTo($c);
      var pick = function (id) { guideSel = +id; render(); $body.scrollTop(0); };
      $w.on('click', '[data-guide]', function () { pick($(this).data('guide')); });
      $w.on('change', '[name=guide_pick]', function () { pick(this.value); });
      $w.on('click', '.js-add-guide', function () { guideForm(null); });
      $w.on('click', '.js-edit-guide', function () { guideForm(g); });
      $w.on('click', '.js-copy-guide', function () { DC.copy(location.origin + location.pathname + '#/entities/guides?guide=' + g.id).then(function () { DC.toast('Link copied.'); }); });
      $w.on('click', '.js-open-entity', function () { openEntity(+$(this).data('id')); });
      $w.on('click', '.js-steps', function () { stepsDialog(DC.byId(D.obligations, $(this).data('id'))); });
      $w.on('click', '.js-done-obl', function () { doneForm(DC.byId(D.obligations, $(this).data('id'))); });
      bindCopy($w);
    }
    /** The entities a guide covers, with the numbers to look each one up by. */
    function coversHtml(g) {
      var groups = [], at = {};
      (X.covers[g.id] || []).forEach(function (o) {
        if (!at[o.title]) { at[o.title] = { title: o.title, items: [] }; groups.push(at[o.title]); }
        at[o.title].items.push(o);
      });
      return groups.map(function (gr) {
        return sectionHead(groups.length > 1 ? gr.title : 'Entities it covers', gr.items.length, totalOf(gr.items) ? '<span class="small muted">' + esc(totalOf(gr.items)) + ' in all</span>' : '') +
          '<div class="table-wrap em-covers is-stacked"><table class="table"><thead><tr><th>Entity</th><th>Due</th><th class="num">Amount</th><th></th></tr></thead><tbody>' + gr.items.map(function (o) {
            var e = X.e[o.entity_id];
            return '<tr><td><button type="button" class="person-link js-open-entity" data-id="' + e.id + '">' + esc(e.name) + '</button>' +
                '<div class="em-nums">' + numbersOf(o).map(function (x) { return '<span class="em-num"><span>' + esc(x[0]) + '</span> ' + (x[1] ? copyBtn(x[1], x[0]) : '<span class="muted">not recorded</span>') + '</span>'; }).join('') + '</div>' +
                (o.follow_up ? '<div class="sub em-warn-text">' + DC.icon('alert') + esc(o.follow_up_note || 'Needs follow-up') + '</div>' : '') + '</td>' +
              '<td class="nowrap">' + (o.next_due_date ? esc(fmt(o.next_due_date)) + '<div class="sub' + (o.days < 0 ? ' em-late' : '') + '">' + esc(when(o.days)) + '</div>' : 'To confirm') +
                (o.last_done_on ? '<div class="sub">Done ' + esc(fmt(o.last_done_on)) + '</div>' : '') + '</td>' +
              '<td class="num nowrap' + (o.amount == null ? ' is-blank' : '') + '">' + (o.amount != null ? esc(money(o.amount)) + (o.amount_verified ? '' : '<div class="sub">not verified</div>') : '—') + '</td>' +
              '<td class="em-row-actions"><button type="button" class="btn btn-ghost btn-xs js-steps" data-id="' + o.id + '">Details</button>' +
                (D.can_edit ? '<button type="button" class="btn btn-quiet btn-xs js-done-obl" data-id="' + o.id + '">' + DC.icon('check') + 'Done</button>' : '') + '</td></tr>';
          }).join('') + '</tbody></table></div>';
      }).join('');
    }
    /** The next 12 months in order: one line per filing and date, however many entities share it. */
    function seasonHtml() {
      var rows = [], at = {};
      D.obligations.filter(function (o) { return counts(o) && o.next_due_date && o.days <= 365; }).forEach(function (o) {
        var k = [o.next_due_date, o.title, o.jurisdiction].join('|');
        if (!at[k]) rows.push(at[k] = []);
        at[k].push(o);
      });
      if (!rows.length) return '';
      return sectionHead('The next 12 months, in order') + '<div class="table-wrap em-covers is-stacked is-season"><table class="table"><thead><tr><th>Due</th><th>What</th><th class="num">Entities</th><th class="num">Total</th></tr></thead><tbody>' + rows.map(function (list) {
        var o = list[0], g = X.guides[o.guide_id], n = entityCount(list), label = o.title + (o.jurisdiction && o.title.indexOf(o.jurisdiction) === -1 ? ' (' + o.jurisdiction + ')' : '');
        return '<tr><td class="nowrap">' + esc(fmt(o.next_due_date)) + '<div class="sub' + (o.days < 0 ? ' em-late' : '') + '">' + esc(when(o.days)) + '</div></td>' +
          '<td>' + (g ? '<button type="button" class="person-link" data-guide="' + g.id + '">' + esc(label) + '</button>' : esc(label)) +
            '<div class="sub">' + esc([list.length <= 2 ? list.map(function (x) { return X.e[x.entity_id].name; }).join(', ') : '', o.window_opens ? (o.window_opens > D.today ? 'Opens ' + fmt(o.window_opens) : 'Open now') : ''].filter(Boolean).join(' · ')) + '</div></td>' +
          '<td class="num">' + n + '<span class="em-if-stacked">' + (n === 1 ? ' entity' : ' entities') + '</span></td>' +
          '<td class="num' + (totalOf(list) ? '' : ' is-blank') + '">' + (esc(totalOf(list)) || '—') + '</td></tr>';
      }).join('') + '</tbody></table></div>';
    }

    // ------------------------------------------------------------------ review list

    function reviewCard(v, showEntity) {
      var e = v.entity_id ? X.e[v.entity_id] : null;
      return '<div class="em-review sev-' + esc(v.severity) + (v.status === 'resolved' ? ' is-resolved' : '') + '">' +
        '<div class="em-review-head"><span class="badge ' + ({ high: 'danger', medium: 'warn', low: 'outline' }[v.severity]) + '">' + esc(L.severities[v.severity]) + '</span>' +
          '<span class="badge outline">' + esc(L.topics[v.topic]) + '</span>' +
          (showEntity ? (e ? '<button type="button" class="person-link js-open-entity" data-id="' + e.id + '">' + esc(e.name) + '</button>' : '<span class="muted small">About the whole list</span>') : '') + '</div>' +
        '<div class="em-review-title">' + esc(v.title) + '</div>' +
        (v.detail ? '<div class="em-review-detail">' + esc(v.detail) + '</div>' : '') +
        (v.suggestion ? '<div class="em-review-next"><strong>Next step:</strong> ' + esc(v.suggestion) + '</div>' : '') +
        (v.source ? '<div class="sub">Source: ' + esc(v.source) + '</div>' : '') +
        (v.status === 'resolved' ? '<div class="em-resolved">' + DC.icon('check') + '<span>Resolved' + (v.resolved_by ? ' by ' + esc(v.resolved_by) : '') + (v.resolved_at ? ', ' + esc(DC.date.stamp(v.resolved_at, DC.S.tz)) : '') +
          (v.resolution ? ': ' + esc(v.resolution) : '') + '</span></div>' : '') +
        (D.can_edit ? '<div class="em-review-actions">' + (v.status === 'open'
          ? '<button type="button" class="btn btn-ghost btn-xs js-resolve" data-id="' + v.id + '">' + DC.icon('check') + 'Resolve</button>'
          : '<button type="button" class="btn btn-quiet btn-xs js-reopen" data-id="' + v.id + '">Reopen</button>') +
          '<button type="button" class="btn btn-quiet btn-xs js-edit-review" data-id="' + v.id + '">' + DC.icon('edit') + 'Edit</button></div>' : '') +
        '</div>';
    }
    function bindReviewActions($el) {
      $el.on('click', '.js-resolve', function () { resolveForm(DC.byId(D.reviews, $(this).data('id'))); });
      $el.on('click', '.js-reopen', function () {
        DC.post('entities.review.save', { id: +$(this).data('id'), op: 'reopen' }).then(function () { DC.toast('Reopened.'); refresh(); }).catch(DC.fail);
      });
      $el.on('click', '.js-edit-review', function () { reviewForm(DC.byId(D.reviews, $(this).data('id'))); });
    }

    function renderReview($c) {
      var open = D.reviews.filter(function (v) { return v.status === 'open'; }).length;
      var $filters = $('<div class="filters"><div class="seg" role="group" aria-label="Open or resolved">' +
        '<button type="button" data-st="open"' + (reviewFilter.status === 'open' ? ' class="is-on"' : '') + '>Open (' + open + ')</button>' +
        '<button type="button" data-st="resolved"' + (reviewFilter.status === 'resolved' ? ' class="is-on"' : '') + '>Resolved (' + (D.reviews.length - open) + ')</button></div>' +
        '<select class="select" name="topic" aria-label="Topic"><option value="">Every topic</option>' + pairs(L.topics).map(function (t) {
          return '<option value="' + t[0] + '"' + (reviewFilter.topic === t[0] ? ' selected' : '') + '>' + esc(t[1]) + '</option>';
        }).join('') + '</select><span class="count"></span></div>');
      if (D.can_edit) $filters.append($('<button type="button" class="btn btn-sm">' + DC.icon('plus') + 'Add item</button>').on('click', function () { reviewForm(null); }));
      var $list = $('<div></div>');
      $c.append(kpis(), $filters, $list);
      bindKpis($c);
      function draw() {
        var list = D.reviews.filter(function (v) { return v.status === reviewFilter.status && (!reviewFilter.topic || v.topic === reviewFilter.topic); });
        $filters.find('.count').text(DC.plural(list.length, 'item'));
        if (!list.length) { $list.html('<div class="panel"><div class="empty"><strong>Nothing here</strong>' + (reviewFilter.status === 'open' ? 'No open questions.' : 'Nothing resolved yet.') + '</div></div>'); return; }
        if (reviewFilter.status === 'resolved') { $list.html(list.map(function (v) { return reviewCard(v, true); }).join('')); return; }
        $list.html(['high', 'medium', 'low'].map(function (s) {
          var items = list.filter(function (v) { return v.severity === s; });
          return items.length ? '<div class="group-head"><h2>' + esc(L.severities[s]) + ' priority</h2><span class="n">' + DC.plural(items.length, 'item') + '</span></div>' + items.map(function (v) { return reviewCard(v, true); }).join('') : '';
        }).join(''));
      }
      $filters.on('click', '[data-st]', function () { reviewFilter.status = $(this).data('st'); $filters.find('[data-st]').removeClass('is-on'); $(this).addClass('is-on'); draw(); });
      $filters.on('change', 'select', function () { reviewFilter.topic = this.value; draw(); });
      $list.on('click', '.js-open-entity', function () { openEntity(+$(this).data('id')); });
      bindReviewActions($list);
      draw();
    }

    // ------------------------------------------------------------------ profile

    function sectionHead(title, n, actions) {
      return '<div class="em-sec"><div class="section-title">' + esc(title) + (n ? '<span class="n">' + n + '</span>' : '') + '</div>' + (actions || '') + '</div>';
    }
    function addBtn(cls, label) { return D.can_edit ? '<button type="button" class="btn btn-ghost btn-xs ' + cls + '">' + DC.icon('plus') + esc(label) + '</button>' : ''; }
    function editBtn(cls, id, label) { return '<button type="button" class="icon-btn em-mini ' + cls + '" data-id="' + id + '" aria-label="' + esc(label) + '" title="' + esc(label) + '">' + DC.icon('edit') + '</button>'; }

    function regHtml(r) {
      return '<div class="em-item">' +
        '<div class="em-item-head"><strong>' + esc(r.jurisdiction) + '</strong><span class="badge outline">' + esc(L.reg_kinds[r.kind]) + '</span>' +
          '<span class="badge ' + STANDING_BADGE[r.standing] + '">' + esc(L.standings[r.standing]) + '</span>' +
          (D.can_edit ? '<span class="em-item-actions">' + editBtn('js-edit-reg', r.id, 'Edit registration') + '</span>' : '') + '</div>' +
        '<dl class="dl em-dl">' + dd('Agency', r.agency) + dd(r.kind === 'license' ? 'License number' : 'File number', r.file_number) + dd('Account number', r.account_number) +
          dd('Registered', fmt(r.registered_on)) +
          dd('Registry status', r.status, [r.status_checked_on ? 'Checked ' + fmt(r.status_checked_on) : '', r.status_source].filter(Boolean).join(' · ')) +
          dd('Registered agent', r.registered_agent, r.agent_address) + dd('Last annual filing', r.last_annual_filing) + dd('Expires', fmt(r.expires_on)) +
          dd('DBA', r.dba) + dd('Location', r.address) + dd('Handled by', r.handled_by) + '</dl>' +
        (r.record_url ? '<div class="em-links">' + ext(r.record_url, 'Official record') + (r.lookup_hint ? '<span class="sub">' + esc(r.lookup_hint) + '</span>' : '') + '</div>' : '') +
        (r.notes ? '<div class="note-box">' + esc(r.notes) + '</div>' : '') + '</div>';
    }
    function oblHtml(o) {
      var cls = o.days == null ? 'info' : o.days < 0 ? 'danger' : o.days <= 30 ? 'warn' : 'ok';
      return '<div class="em-item' + (o.is_active ? '' : ' is-off') + '">' +
        '<div class="em-item-head"><strong>' + esc(o.title) + '</strong>' +
          (!o.is_active ? '<span class="badge outline">No longer applies</span>'
            : o.next_due_date ? '<span class="badge ' + cls + '">' + esc(fmt(o.next_due_date)) + ' · ' + esc(when(o.days)) + '</span>' : '<span class="badge info">Due date to confirm</span>') +
          (o.follow_up ? '<span class="badge warn">' + DC.icon('alert') + 'Follow up</span>' : '') +
          (D.can_edit ? '<span class="em-item-actions">' + (o.is_active ? '<button type="button" class="btn btn-ghost btn-xs js-done-obl" data-id="' + o.id + '">' + DC.icon('check') + 'Mark done</button>' : '') +
            editBtn('js-edit-obl', o.id, 'Edit filing') + '</span>' : '') + '</div>' +
        (o.follow_up && o.follow_up_note ? '<div class="em-warn-text small">' + esc(o.follow_up_note) + '</div>' : '') +
        '<dl class="dl em-dl">' + dd('Type', L.obl_kinds[o.kind]) + dd('Where', o.jurisdiction) + dd('How often', L.frequencies[o.frequency]) + dd('Due', o.due_rule) +
          dd('Window opens', fmt(o.window_opens)) +
          dd('Amount', o.amount != null ? money(o.amount) + (o.amount_verified ? ' (verified)' : ' (not verified)') : '', o.amount_note) +
          (o.amount == null && o.amount_note ? dd('Amount', o.amount_note) : '') +
          dd('Reminder', o.is_active && o.remind_on ? fmt(o.remind_on) + ' (' + DC.plural(o.reminder_days, 'day') + ' before)' : '') +
          dd('Last done', fmt(o.last_done_on), o.last_done_note) + dd('Rule checked', fmt(o.verified_on)) + dd('Handled by', o.handled_by) + '</dl>' +
        ((o.file_url || o.info_url || X.guides[o.guide_id]) ? '<div class="em-links">' + (X.guides[o.guide_id] ? '<button type="button" class="em-ext js-steps" data-id="' + o.id + '">' +
          DC.icon('steps') + 'How to renew</button>' : '') + ext(o.file_url, 'File or pay') + ext(o.info_url, 'Official rule') + '</div>' : '') +
        (o.notes ? '<div class="note-box">' + esc(o.notes) + '</div>' : '') + '</div>';
    }
    function relHtml(r, dir, isPrimary) {
      var other = dir === 'up'
        ? (r.parent_entity_id ? { t: 'entity', id: r.parent_entity_id, name: X.e[r.parent_entity_id].name } : { t: 'owner', id: r.parent_owner_id, name: X.owners[r.parent_owner_id].name, kind: X.owners[r.parent_owner_id].kind })
        : { t: 'entity', id: r.child_id, name: X.e[r.child_id].name };
      return '<div class="em-rel">' +
        '<button type="button" class="person-link js-open-' + other.t + '" data-id="' + other.id + '">' + esc(other.name) + '</button>' +
        (other.t === 'owner' ? '<span class="muted small">' + (other.kind === 'person' ? 'person' : 'outside owner') + '</span>' : '') +
        (r.percent != null ? '<span class="badge info">' + pct(r.percent) + '</span>' : '') +
        (r.role ? '<span class="badge outline">' + esc(r.role) + '</span>' : '') +
        '<span class="badge ' + (r.status === 'confirmed' ? 'ok' : 'warn') + '">' + esc(L.link_statuses[r.status]) + '</span>' +
        (isPrimary ? '<span class="muted small">shown on the map</span>' : '') +
        (D.can_edit ? '<span class="em-item-actions">' + (r.status === 'pending' ? '<button type="button" class="btn btn-ghost btn-xs js-confirm-rel" data-id="' + r.id + '">' + DC.icon('check') + 'Confirm</button>' : '') +
          editBtn('js-edit-rel', r.id, 'Edit ownership') + '</span>' : '') +
        ((r.source || r.note) ? '<div class="sub">' + esc([r.note, r.source ? 'Source: ' + r.source : ''].filter(Boolean).join(' · ')) + '</div>' : '') +
        '</div>';
    }
    function propHtml(l) {
      return '<div class="em-rel"><strong>' + esc(l.property_name) + '</strong><span class="badge outline">' + esc(L.property_roles[l.role]) + '</span>' +
        '<span class="badge ' + (l.status === 'confirmed' ? 'ok' : 'warn') + '">' + esc(L.link_statuses[l.status]) + '</span>' +
        (l.property_id ? '' : '<span class="muted small">no property record yet</span>') +
        (D.can_edit ? '<span class="em-item-actions">' + editBtn('js-edit-prop', l.id, 'Edit property link') + '</span>' : '') +
        (l.note ? '<div class="sub">' + esc(l.note) + '</div>' : '') + '</div>';
    }
    function nextHtml(e, nd) {
      var more = activeObls(e.id).filter(function (o) { return o.next_due_date && o !== nd && o.days <= 365; }).length;
      var cls = nd.days < 0 ? 'danger' : nd.days <= 30 ? 'warn' : 'outline';
      return '<div class="em-next"><strong>' + esc(fmt(nd.next_due_date)) + '</strong><span class="badge ' + cls + '">' + esc(when(nd.days)) + '</span></div>' +
        '<div>' + esc(nd.title) + '</div>' +
        '<span class="sub">' + esc([nd.amount != null ? money(nd.amount) + (nd.amount_verified ? ' (verified)' : ' (amount not verified)') : (nd.amount_note || 'Amount not recorded'),
          reminderText(nd)].filter(Boolean).join(' · ')) + '</span>' +
        (nd.follow_up ? '<span class="sub em-warn-text">' + DC.icon('alert') + esc(nd.follow_up_note || 'Needs follow-up') + '</span>' : '') +
        (more ? '<span class="sub">' + DC.plural(more, 'more filing') + ' due in the next 12 months</span>' : '');
    }
    function whereHtml(nd, regs) {
      var out = [];
      if (nd && nd.file_url) out.push(ext(nd.file_url, 'File or pay: ' + nd.title, 'em-go'));
      regs.filter(function (r) { return (r.kind === 'home' || r.kind === 'foreign') && r.record_url; }).forEach(function (r) {
        out.push(ext(r.record_url, 'Official record in ' + r.jurisdiction, 'em-go') + (r.lookup_hint ? '<span class="sub">' + esc(r.lookup_hint) + '</span>' : ''));
      });
      if (nd && nd.info_url) out.push(ext(nd.info_url, 'The rule for this filing', 'em-go'));
      return out.length ? out.map(function (h) { return '<div class="em-go-row">' + h + '</div>'; }).join('') : '<span class="muted">No links recorded yet.</span>';
    }

    /** Each filing still to do, in due order, with its guide in one line. */
    function howHtml(e) {
      var said = {};
      return activeObls(e.id).map(function (o) {
        var g = X.guides[o.guide_id], about = g && !said[g.id] ? g.summary : '';
        if (g) said[g.id] = true;
        return '<div class="em-how-row"><div><strong>' + esc(o.title) + '</strong><span class="sub">' + esc([o.next_due_date ? 'Due ' + fmt(o.next_due_date) : 'Due date to confirm', g ? '' : 'no steps recorded yet'].filter(Boolean).join(' · ')) + '</span>' +
          (about ? '<div class="em-how-sum">' + rich(about) + '</div>' : '') + '</div>' + stepsBtn(o) + '</div>';
      }).join('');
    }

    function profileHtml(e) {
      var regs = X.regs[e.id] || [], obls = X.obls[e.id] || [], up = ownersOf(e.id), down = X.down[e.id] || [], props = X.props[e.id] || [];
      var open = openReviews(e.id), resolved = (X.reviews[e.id] || []).length - open.length;
      var nd = nextDue(e.id), h = health(e);
      var brand = e.brand_id ? DC.byId(D.brands, e.brand_id) : null;
      var sortedObls = obls.slice().sort(function (a, b) { return (b.is_active - a.is_active) || ((a.next_due_date || '9999') < (b.next_due_date || '9999') ? -1 : 1); });
      return '<div class="profile-top em-top">' +
          '<div class="eyebrow">Business entity</div><h2>' + esc(e.name) + '</h2>' +
          (e.legal_name && e.legal_name !== e.name ? '<div class="legal">' + esc(e.legal_name) + '</div>' : '') +
          '<div class="badges">' + statusBadge(e.status) + (e.entity_type ? '<span class="badge outline">' + esc(e.entity_type) + '</span>' : '') +
            '<span class="badge outline"><span class="dot" style="color:' + HEALTH[h].c + '"></span>' + esc(HEALTH[h].label) + '</span>' +
            (!up.length ? '<span class="badge warn">Not placed on the map</span>' : '') + '</div>' +
          '<div class="profile-actions">' + (D.can_edit ? '<button type="button" class="btn btn-sm js-edit">' + DC.icon('edit') + 'Edit details</button>' : '') +
            '<button type="button" class="btn btn-ghost btn-sm js-copy-link">' + DC.icon('link') + 'Copy link</button></div></div>' +
        '<div class="em-answers">' +
          '<div class="em-answer"><div class="em-q">Where is it registered?</div>' + (regs.length ? regChips(regs, false) : '<span class="muted">No registrations recorded yet.</span>') + '</div>' +
          '<div class="em-answer"><div class="em-q">What’s due next?</div>' + (nd ? nextHtml(e, nd)
            : '<span class="muted">' + (activeObls(e.id).length ? 'A filing is recorded, but its next due date needs confirming.' : 'No filings recorded yet.') + '</span>') + '</div>' +
          '<div class="em-answer"><div class="em-q">Where do I go?</div>' + whereHtml(nd, regs) + '</div>' +
          (activeObls(e.id).length ? '<div class="em-answer"><div class="em-q">How do I renew it?</div>' + howHtml(e) + '</div>' : '') + '</div>' +

        sectionHead('Details') + '<dl class="dl">' +
          dd('Legal name', e.legal_name) + dd('Also known as', e.aliases ? e.aliases.split('\n').join(' · ') : '') +
          dd('Entity type', e.entity_type) + dd('Formed', [e.formation_state, fmt(e.formation_date)].filter(Boolean).join(', ')) +
          dd('File number', e.file_number, e.formation_state ? 'In ' + e.formation_state : '') +
          '<dt>EIN</dt><dd>' + (e.has_ein ? einHtml(e) : '<span class="muted">Not recorded</span>') +
            (e.ein_note ? '<span class="sub">' + esc(e.ein_note) + '</span>' : '') + '</dd>' +
          dd('EIN start date', fmt(e.federal_start)) + dd('DBA', e.dba) + dd('SIC / NAICS', [e.sic, e.naics].filter(Boolean).join(' / ')) +
          dd('Principal office', e.principal_address) + dd('Mailing address', e.mailing_address) + dd('Company', brand ? brand.name : '') +
          dd('People employed', e.people ? DC.plural(e.people, 'current person', 'current people') : '') + '</dl>' +
          (e.notes ? '<div class="note-box">' + esc(e.notes) + '</div>' : '') +

        sectionHead('Registrations', regs.length, addBtn('js-add-reg', 'Add')) +
          (regs.length ? regs.map(regHtml).join('') : '<p class="muted small">None recorded. Add the state it’s formed in, any other state it’s registered in, and local licenses.</p>') +

        sectionHead('Filings and deadlines', obls.length, addBtn('js-add-obl', 'Add')) +
          (obls.length ? sortedObls.map(oblHtml).join('') : '<p class="muted small">None recorded yet.</p>') +

        sectionHead('Owned by', up.length, addBtn('js-add-owner', 'Add owner')) +
          (up.length ? '<div class="em-rels">' + up.map(function (r, i) { return relHtml(r, 'up', i === 0 && up.length > 1); }).join('') + '</div>'
            : '<p class="muted small">No owner recorded yet, so it isn’t placed on the map.</p>') +
        sectionHead('Owns', down.length, addBtn('js-add-owned', 'Add')) +
          (down.length ? '<div class="em-rels">' + down.map(function (r) { return relHtml(r, 'down'); }).join('') + '</div>' : '<p class="muted small">Doesn’t own other entities here.</p>') +

        sectionHead('Properties', props.length, addBtn('js-add-prop', 'Add')) +
          (props.length ? '<div class="em-rels">' + props.map(propHtml).join('') + '</div>' : '<p class="muted small">None linked yet. These will connect to the property dashboard when it’s built.</p>') +

        sectionHead('To review', open.length, addBtn('js-add-review', 'Add')) +
          (open.length ? open.map(function (v) { return reviewCard(v, false); }).join('') : '<p class="muted small">Nothing open.</p>') +
          (resolved ? '<p class="small muted">' + DC.plural(resolved, 'resolved item') + ' (see Review).</p>' : '') +

        sectionHead('Change history') + '<div class="js-history"><button type="button" class="link-btn js-load-history">Show recent changes</button></div>';
    }

    function openEntity(id) {
      var e = X && X.e[id];
      if (!e) { DC.toast('That entity isn’t available.', 'error'); return; }
      var same = drawerFor && drawerFor.type === 'entity' && drawerFor.id === id && DC.drawerOpen;
      var scroll = same ? $('.drawer-body').scrollTop() : 0;
      drawerFor = { type: 'entity', id: id };
      history.replaceState(null, '', url(true));
      var $p = $('<div class="em-profile"></div>').html(profileHtml(e));
      bindProfile($p, e);
      var dr = DC.drawer($p, function () { drawerFor = null; history.replaceState(null, '', url(false)); });
      dr.$el.addClass('em-drawer');
      if (scroll) dr.$body.scrollTop(scroll);
    }

    function bindProfile($p, e) {
      $p.on('click', '.js-edit', function () { entityForm(e); });
      $p.on('click', '.js-copy-link', function () {
        DC.copy(location.origin + location.pathname + '#/entities/' + tab + '?id=' + e.id).then(function () { DC.toast('Link copied.'); });
      });
      bindEin($p, e);
      $p.on('click', '.js-add-reg', function () { registrationForm(e, null); });
      $p.on('click', '.js-edit-reg', function () { registrationForm(e, DC.byId(X.regs[e.id] || [], $(this).data('id'))); });
      $p.on('click', '.js-add-obl', function () { obligationForm(e, null); });
      $p.on('click', '.js-edit-obl', function () { obligationForm(e, DC.byId(X.obls[e.id] || [], $(this).data('id'))); });
      $p.on('click', '.js-done-obl', function () { doneForm(DC.byId(X.obls[e.id] || [], $(this).data('id'))); });
      $p.on('click', '.js-steps', function () { stepsDialog(DC.byId(X.obls[e.id] || [], $(this).data('id'))); });
      $p.on('click', '.js-add-owner', function () { relationshipForm({ child_id: e.id }); });
      $p.on('click', '.js-add-owned', function () { relationshipForm({ parent_entity_id: e.id }); });
      $p.on('click', '.js-add-prop', function () { propertyForm(e, null); });
      $p.on('click', '.js-edit-prop', function () { propertyForm(e, DC.byId(X.props[e.id] || [], $(this).data('id'))); });
      $p.on('click', '.js-add-review', function () { reviewForm(null, e.id); });
      $p.on('click', '.js-load-history', function () {
        var $h = $p.find('.js-history').html('<span class="spinner"></span>');
        DC.get('entities.history', { id: e.id }).then(function (r) {
          $h.html(r.entries.length ? '<div class="em-history">' + r.entries.map(function (x) {
            return '<div class="em-h"><div class="sub">' + esc(DC.date.stamp(x.created_at, DC.S.tz)) + ' · ' + esc(x.actor) + '</div><div>' + esc(x.summary) + '</div>' + changesHtml(x.details) + '</div>';
          }).join('') + '</div>' : '<p class="muted small">No changes recorded yet.</p>');
        }).catch(function (err) { $h.empty(); DC.fail(err); });
      });
      bindLinks($p);
      bindReviewActions($p);
    }
    function einHtml(e) { return '<span class="js-ein-val em-mono">' + esc(e.ein_masked) + '</span> <button type="button" class="link-btn js-ein">Show</button>'; }
    /** The full EIN is fetched when asked for (each look is logged) and hides itself again after 30 seconds. */
    function bindEin($el, e) {
      $el.on('click', '.js-ein', function () {
        var $b = $(this), $v = $b.siblings('.js-ein-val');
        if ($b.data('shown')) { $v.text(e.ein_masked); $b.text('Show').data('shown', false); return; }
        DC.post('entities.ein', { id: e.id }).then(function (r) {
          $v.text(r.ein); $b.text('Hide').data('shown', true);
          setTimeout(function () { if ($b.data('shown')) { $v.text(e.ein_masked); $b.text('Show').data('shown', false); } }, 30000);
        }).catch(DC.fail);
      });
    }
    /** Ownership links and names that open other profiles (shared by entity and owner profiles). */
    function bindLinks($p) {
      $p.on('click', '.js-open-entity', function () { openEntity(+$(this).data('id')); });
      $p.on('click', '.js-open-owner', function () { openOwner(+$(this).data('id')); });
      $p.on('click', '.js-edit-rel', function () { relationshipForm(DC.byId(D.relationships, $(this).data('id'))); });
      $p.on('click', '.js-confirm-rel', function () {
        DC.post('entities.relationship.save', { id: +$(this).data('id'), status: 'confirmed' }).then(function () { DC.toast('Confirmed.'); refresh(); }).catch(DC.fail);
      });
    }
    function changesHtml(d) {
      if (!d || typeof d !== 'object') return '';
      var rows = Object.keys(d).filter(function (k) { return d[k] && typeof d[k] === 'object' && ('to' in d[k] || 'changed' in d[k]); }).map(function (k) {
        var v = d[k];
        return '<div><code>' + esc(k.replace(/_/g, ' ')) + '</code> ' + (v.changed ? 'changed' : esc(short(v.from)) + ' → ' + esc(short(v.to))) + '</div>';
      });
      return rows.length ? '<div class="audit-details">' + rows.join('') + '</div>' : '';
    }

    function openOwner(id) {
      var o = X && X.owners[id];
      if (!o) return;
      drawerFor = { type: 'owner', id: id };
      var owned = X.owned[id] || [];
      var $p = $('<div class="em-profile"></div>').html(
        '<div class="profile-top em-top"><div class="eyebrow">' + (o.kind === 'person' ? 'Owner · person' : 'Owner · outside party') + '</div><h2>' + esc(o.name) + '</h2>' +
          (D.can_edit ? '<div class="profile-actions"><button type="button" class="btn btn-sm js-edit-owner">' + DC.icon('edit') + 'Edit</button></div>' : '') + '</div>' +
        sectionHead('Owns', owned.length) + (owned.length ? '<div class="em-rels">' + owned.map(function (r) { return relHtml(r, 'down'); }).join('') + '</div>' : '<p class="muted small">Not linked to any entity.</p>') +
        (o.notes ? sectionHead('Notes') + '<div class="note-box">' + esc(o.notes) + '</div>' : ''));
      $p.on('click', '.js-edit-owner', function () { ownerForm(o); });
      bindLinks($p);
      var dr = DC.drawer($p, function () { drawerFor = null; });
      dr.$el.addClass('em-drawer');
    }

    // ------------------------------------------------------------------ forms

    /**
     * A form in a dialog that posts to one action. o: {title, eyebrow, html, action, extra, prep(data, $f),
     * after(result) → what to show next, del: {label, message, action, data, after}, saveLabel, done, init($f)}
     */
    function formDialog(o) {
      var $f = $('<form novalidate></form>').html(o.html);
      var $save = $('<button type="button" class="btn"></button>').text(o.saveLabel || 'Save');
      var foot = [];
      if (o.del) {
        foot.push($('<button type="button" class="btn btn-danger-ghost btn-sm"></button>').text(o.del.label).on('click', function () {
          DC.confirm({ title: o.del.label + '?', message: o.del.message, ok: o.del.label, danger: true }).then(function (yes) {
            if (!yes) return;
            DC.post(o.del.action, o.del.data).then(function () { d.close(); DC.toast('Removed.'); refresh(o.del.after); }).catch(function (err) { DC.formErrors($f, err); });
          });
        }), $('<span class="spacer"></span>'));
      }
      foot.push($('<button type="button" class="btn btn-ghost">Cancel</button>').on('click', function () { d.close(); }), $save);
      var d = DC.dialog({ title: o.title, eyebrow: o.eyebrow, wide: o.wide !== false, body: $f, foot: foot });
      if (o.init) o.init($f);
      $f.on('submit', function (ev) { ev.preventDefault(); $save.trigger('click'); });
      $save.on('click', function () {
        var data = $.extend(vals($f), o.extra || {});
        if (o.prep) data = o.prep(data, $f);
        if (data && data.__error) { DC.formErrors($f, data.__error); return; }
        DC.formErrors($f, null);
        DC.busy($save, DC.post(o.action, data), 'Saving…').then(function (r) {
          d.close();
          DC.toast(o.done || 'Saved.');
          refresh(o.after ? o.after(r) : null);
        }).catch(function (err) { DC.formErrors($f, err); });
      });
      return d;
    }

    function places() { return STATES.concat(D.registrations.map(function (r) { return r.jurisdiction; })); }

    function entityForm(e) {
      var isNew = !e;
      e = e || { status: 'unknown' };
      var types = L.types.concat(D.entities.map(function (x) { return x.entity_type; }));
      var html =
        '<div class="row">' + F.text('name', 'Name', e.name, { hint: 'The short name used across Dwell Central.' }) + F.text('legal_name', 'Legal name', e.legal_name, { opt: true }) + '</div>' +
        '<div class="row-3">' + F.text('entity_type', 'Entity type', e.entity_type, { list: 'em-types', ph: 'LLC' }) + F.select('status', 'Status', pairs(L.statuses), e.status) +
          F.select('brand_id', 'Company', D.brands.map(function (b) { return [b.id, b.name]; }), e.brand_id, { empty: 'None' }) + '</div>' +
        '<div class="row-3">' + F.text('formation_state', 'Formed in', e.formation_state, { list: 'em-places' }) + F.text('formation_date', 'Formation date', e.formation_date, { type: 'date' }) +
          F.text('file_number', 'File or control number', e.file_number) + '</div>' +
        '<div class="row-3">' + F.text('ein', 'EIN', '', { ph: e.has_ein ? e.ein_masked + ' (blank keeps it)' : '12-3456789', attrs: ' autocomplete="off" inputmode="numeric"' }) +
          F.text('federal_start', 'EIN start date', e.federal_start, { type: 'date' }) + F.text('ein_note', 'EIN note', e.ein_note) + '</div>' +
        (e.has_ein ? '<div class="checks">' + F.check('ein_clear', 'Remove the recorded EIN', false) + '</div>' : '') +
        '<div class="row-3">' + F.text('dba', 'DBA', e.dba) + F.text('sic', 'SIC', e.sic) + F.text('naics', 'NAICS', e.naics) + '</div>' +
        '<div class="row">' + F.text('principal_address', 'Principal office', e.principal_address) + F.text('mailing_address', 'Mailing address', e.mailing_address) + '</div>' +
        F.area('aliases', 'Also known as', e.aliases, { rows: 2, hint: 'One spelling per line. Imports use these to recognize the entity.' }) +
        F.area('notes', 'Notes', e.notes) +
        datalist('em-types', types) + datalist('em-places', places());
      formDialog({
        title: isNew ? 'Add an entity' : e.name, eyebrow: isNew ? 'New entity' : 'Edit entity', html: html, action: 'entities.save', extra: { id: e.id || null },
        prep: function (data) { if (!data.ein) delete data.ein; return data; },
        after: function (r) { return { entity: r.id }; },
        del: !isNew && !e.people ? { label: 'Delete entity', action: 'entities.delete', data: { id: e.id }, after: 'close',
          message: 'Delete ' + e.name + ' and everything recorded for it here (registrations, filings, ownership links, property links and review items)? To keep the history, set its status to Closed instead.' } : null
      });
    }

    function registrationForm(e, r) {
      var isNew = !r;
      r = r || { kind: (X.regs[e.id] || []).some(function (x) { return x.kind === 'home'; }) ? 'foreign' : 'home', standing: 'unknown' };
      var html =
        '<div class="row-3">' + F.select('kind', 'Type', pairs(L.reg_kinds), r.kind) + F.text('jurisdiction', 'Where', r.jurisdiction, { list: 'em-places', ph: 'Georgia, City of Atlanta…' }) +
          F.text('agency', 'Agency', r.agency, { ph: 'Secretary of State' }) + '</div>' +
        '<div class="row">' + F.text('file_number', 'File or license number', r.file_number) +
          F.text('account_number', 'Account number', r.account_number, { hint: 'If the agency uses one besides the license number.' }) + '</div>' +
        '<div class="row">' + F.text('registered_on', 'Registered on', r.registered_on, { type: 'date' }) + F.text('expires_on', 'Expires', r.expires_on, { type: 'date' }) + '</div>' +
        '<fieldset class="group"><legend>Standing</legend><div class="row-3">' + F.select('standing', 'Standing', pairs(L.standings), r.standing) +
          F.text('status', 'Registry status (their wording)', r.status, { ph: 'Active/Compliance' }) + F.text('status_checked_on', 'Checked on', r.status_checked_on, { type: 'date' }) + '</div>' +
          '<div class="row">' + F.text('status_source', 'Checked where', r.status_source, { ph: 'Georgia eCorp' }) + F.text('last_annual_filing', 'Last annual filing', r.last_annual_filing, { ph: '2026' }) + '</div></fieldset>' +
        '<div class="row">' + F.text('registered_agent', 'Registered agent', r.registered_agent) + F.text('agent_address', 'Agent address', r.agent_address) + '</div>' +
        '<div class="row">' + F.text('record_url', 'Official record link', r.record_url, { type: 'url', ph: 'https://' }) +
          F.text('lookup_hint', 'How to look it up', r.lookup_hint, { ph: 'Search control number 12345678' }) + '</div>' +
        '<div class="row-3">' + F.text('handled_by', 'Handled by', r.handled_by) + F.text('dba', 'DBA', r.dba) + F.text('address', 'Location', r.address) + '</div>' +
        F.area('notes', 'Notes', r.notes) + datalist('em-places', places());
      formDialog({
        title: isNew ? 'Add a registration' : r.jurisdiction, eyebrow: e.name, html: html, action: 'entities.registration.save',
        extra: isNew ? { entity_id: e.id } : { id: r.id },
        del: isNew ? null : { label: 'Remove registration', action: 'entities.registration.delete', data: { id: r.id },
          message: 'Remove the ' + r.jurisdiction + ' registration from ' + e.name + '? Filings linked to it are kept.' }
      });
    }

    function obligationForm(e, o) {
      var isNew = !o;
      o = o || { kind: 'annual_registration', frequency: 'annual', reminder_days: 30, is_active: true };
      var regs = X.regs[e.id] || [];
      var html =
        '<div class="row">' + F.text('title', 'Filing or payment', o.title, { ph: 'Georgia annual registration' }) + F.select('kind', 'Type', pairs(L.obl_kinds), o.kind) + '</div>' +
        '<div class="row-3">' + F.text('jurisdiction', 'Where', o.jurisdiction, { list: 'em-places' }) +
          F.select('registration_id', 'For the registration', regs.map(function (r) { return [r.id, r.jurisdiction + ' · ' + L.reg_kinds[r.kind]]; }), o.registration_id, { empty: 'None' }) +
          F.select('frequency', 'How often', pairs(L.frequencies), o.frequency) + '</div>' +
        F.area('due_rule', 'When it’s due', o.due_rule, { rows: 2, ph: 'Between January 1 and April 1 every year' }) +
        '<div class="row-3">' + F.text('next_due_date', 'Next due date', o.next_due_date, { type: 'date' }) + F.text('window_opens', 'Filing opens', o.window_opens, { type: 'date' }) +
          F.text('reminder_days', 'Remind this many days before', o.reminder_days, { type: 'number', attrs: ' min="0" max="365"' }) + '</div>' +
        '<div class="row-3">' + F.text('amount', 'Amount ($)', o.amount, { ph: '60' }) + F.text('amount_note', 'About the amount', o.amount_note) +
          '<div class="field"><span class="field-label">Amount checked</span>' + F.check('amount_verified', 'Verified with the agency', o.amount_verified) + '</div></div>' +
        F.select('guide_id', 'How to renew it', D.guides.map(function (g) { return [g.id, g.title]; }), o.guide_id, { empty: 'No guide yet' }) +
        '<div class="row">' + F.text('file_url', 'Where to file or pay (link)', o.file_url, { type: 'url', ph: 'https://' }) + F.text('info_url', 'Official rule (link)', o.info_url, { type: 'url', ph: 'https://' }) + '</div>' +
        '<div class="row-3">' + F.text('verified_on', 'Rule checked on', o.verified_on, { type: 'date' }) + F.text('handled_by', 'Handled by', o.handled_by) + F.text('last_done_on', 'Last done', o.last_done_on, { type: 'date' }) + '</div>' +
        '<div class="checks">' + F.check('follow_up', 'Needs follow-up', o.follow_up) + '</div>' + F.area('follow_up_note', 'What to follow up', o.follow_up_note, { rows: 2 }) +
        F.area('notes', 'Notes', o.notes) +
        '<div class="checks">' + F.check('is_active', 'Still applies (untick when it no longer does)', o.is_active) + '</div>' + datalist('em-places', places());
      formDialog({
        title: isNew ? 'Add a filing or payment' : o.title, eyebrow: e.name, html: html, action: 'entities.obligation.save',
        extra: isNew ? { entity_id: e.id } : { id: o.id },
        del: isNew ? null : { label: 'Delete filing', action: 'entities.obligation.delete', data: { id: o.id },
          message: 'Delete “' + o.title + '” for ' + e.name + '? If it simply stopped applying, untick “Still applies” instead.' }
      });
    }

    /** steps: the filing whose steps to show again after saving. */
    function guideForm(g, steps) {
      var isNew = !g;
      g = g || { checked_on: D.today };
      var used = isNew ? 0 : D.obligations.filter(function (o) { return o.guide_id === g.id; }).length;
      var each = 'One per line. Web addresses become links; [Form name](https://…) gives one a name.';
      formDialog({
        title: isNew ? 'Add a renewal guide' : g.title, eyebrow: isNew ? 'How to renew' : 'Edit guide' + (used ? ' · used by ' + DC.plural(used, 'filing') : ''),
        action: 'entities.guide.save', extra: isNew ? {} : { id: g.id },
        html: '<div class="row">' + F.text('title', 'Name', g.title, { ph: 'City of Marietta business license' }) +
            F.text('jurisdiction', 'Where', g.jurisdiction, { list: 'em-places', hint: 'Leave blank for a checklist that applies to every renewal.' }) + '</div>' +
          F.area('summary', 'In short', g.summary, { rows: 2 }) +
          '<div class="row">' + F.text('portal_name', 'Where to start', g.portal_name, { ph: 'ATLBIZ' }) + F.text('portal_url', 'Link to start from', g.portal_url, { type: 'url', ph: 'https://' }) + '</div>' +
          F.area('sign_in', 'Signing in', g.sign_in, { rows: 2, hint: 'Name the 1Password item. Never put a password here: everyone with entity access can read guides.' }) +
          F.area('have_ready', 'Have ready', g.have_ready, { rows: 4, hint: each }) + F.area('steps', 'Steps', g.steps, { rows: 8, hint: each }) + F.area('watch_out', 'Watch out for', g.watch_out, { rows: 4, hint: each }) +
          F.area('contact', 'Questions (phone, email, office)', g.contact, { rows: 3 }) +
          '<div class="row">' + F.area('source', 'Official pages it was checked against', g.source, { rows: 2 }) + F.text('checked_on', 'Checked on', g.checked_on, { type: 'date' }) + '</div>' + datalist('em-places', places()),
        after: function (r) { guideSel = r.id; return steps ? { steps: steps } : null; },
        del: isNew ? null : { label: 'Delete guide', action: 'entities.guide.delete', data: { id: g.id },
          message: 'Delete “' + g.title + '”?' + (used ? ' The ' + DC.plural(used, 'filing') + ' using it ' + (used === 1 ? 'is' : 'are') + ' kept, without steps.' : '') }
      });
    }

    function doneForm(o) {
      if (!o) return;
      var step = { annual: 12, quarterly: 3, monthly: 1 }[o.frequency];
      var next = step && o.next_due_date ? 'The next due date moves to ' + fmt(addMonths(o.next_due_date, step)) + '.'
        : o.frequency === 'one_time' ? 'It happens once, so it will be closed.' : 'Set the next due date afterwards.';
      formDialog({
        title: 'Mark done', eyebrow: (X.e[o.entity_id] || {}).name + ' · ' + o.title, wide: false, saveLabel: 'Mark done', done: 'Marked done.',
        html: '<p class="em-lead">' + esc(next) + '</p><div class="row">' + F.text('done_on', 'Done on', D.today, { type: 'date', attrs: ' max="' + esc(D.today) + '"' }) +
          F.text('note', 'Note', '', { ph: 'Confirmation number, who filed it' }) + '</div>',
        action: 'entities.obligation.done', extra: { id: o.id }
      });
    }

    function relationshipForm(r) {
      var editing = !!r.id;
      var child = r.child_id ? X.e[r.child_id] : null;
      var parent = !editing && r.parent_entity_id ? X.e[r.parent_entity_id] : null;
      var entityOpts = function (skip) { return D.entities.filter(function (x) { return !skip[x.id]; }).map(function (x) { return [x.id, x.name + (x.status === 'closed' ? ' (closed)' : '')]; }); };
      var html = '';
      if (editing) {
        html += '<p class="em-lead">' + esc(ownerName(r)) + ' owns ' + esc(child.name) + '.</p>';
      } else if (parent) {
        var skipUp = above(parent.id); skipUp[parent.id] = true;
        html += F.select('child_id', 'Entity it owns', entityOpts(skipUp), '', { empty: 'Choose…' });
      } else {
        var skipDown = below(child.id); skipDown[child.id] = true;
        html += '<div class="field"><span class="field-label">The owner is</span><div class="seg js-owner-kind" role="group"><button type="button" data-k="entity" class="is-on">Another entity</button>' +
            '<button type="button" data-k="owner">A person or outside party</button></div></div>' +
          '<div class="js-k-entity">' + F.select('parent_entity_id', 'Entity', entityOpts(skipDown), '', { empty: 'Choose…' }) + '</div>' +
          '<div class="js-k-owner" hidden>' + F.select('parent_owner_id', 'Person or party', D.owners.map(function (o) { return [o.id, o.name]; }), '', { empty: 'Someone new…' }) +
            '<div class="row js-new-owner">' + F.text('owner_name', 'New owner’s name', '') + F.select('owner_kind', 'They are', pairs(L.owner_kinds), 'person') + '</div></div>';
      }
      html += '<div class="row-3">' + F.text('percent', 'Share (%)', r.percent, { ph: 'e.g. 67', attrs: ' inputmode="decimal"' }) +
          F.text('role', 'Role', r.role, { ph: 'Member', list: 'em-roles' }) + F.select('status', 'Status', pairs(L.link_statuses), r.status || 'pending') + '</div>' +
        '<div class="row">' + F.text('source', 'Source', r.source, { ph: 'Operating agreement, K-1, annual report' }) + F.text('note', 'Note', r.note) + '</div>' +
        datalist('em-roles', ROLES);
      formDialog({
        title: editing ? 'Ownership' : parent ? 'Add an entity it owns' : 'Add an owner', eyebrow: editing ? child.name : (parent || child).name,
        html: html, action: 'entities.relationship.save',
        extra: editing ? { id: r.id } : parent ? { parent_entity_id: parent.id } : { child_id: child.id },
        init: function ($f) {
          $f.on('click', '.js-owner-kind button', function () {
            var k = $(this).data('k');
            $f.find('.js-owner-kind button').removeClass('is-on');
            $(this).addClass('is-on');
            $f.find('.js-k-entity').prop('hidden', k !== 'entity');
            $f.find('.js-k-owner').prop('hidden', k !== 'owner');
          });
          $f.on('change', '[name=parent_owner_id]', function () { $f.find('.js-new-owner').prop('hidden', !!this.value); });
        },
        prep: function (data, $f) {
          if (!editing && !parent && $f.find('.js-owner-kind .is-on').data('k') === 'owner' && !data.parent_owner_id && !String(data.owner_name || '').trim()) {
            return { __error: { field: 'owner_name', message: 'Type the new owner’s name, or pick someone from the list.' } };
          }
          return data;
        },
        del: editing ? { label: 'Remove link', action: 'entities.relationship.delete', data: { id: r.id }, message: 'Remove “' + ownerName(r) + ' owns ' + child.name + '”?' } : null
      });
    }

    function ownerForm(o) {
      var linked = (X.owned[o.id] || []).length;
      formDialog({
        title: o.name, eyebrow: 'Owner', wide: false, action: 'entities.owner.save', extra: { id: o.id },
        html: F.text('name', 'Name', o.name) + F.select('kind', 'They are', pairs(L.owner_kinds), o.kind) + F.area('notes', 'Notes', o.notes),
        del: linked ? null : { label: 'Delete owner', action: 'entities.owner.delete', data: { id: o.id }, after: 'close', message: 'Delete ' + o.name + '? They aren’t linked to any entity.' }
      });
    }

    function propertyForm(e, l) {
      var isNew = !l;
      l = l || { role: 'owns', status: 'pending' };
      var html = (isNew
        ? '<div class="row">' + F.select('property_id', 'Property in Dwell Central', D.properties.map(function (p) { return [p.id, p.name]; }), '', { empty: 'Not in the list…' }) +
          F.text('property_name', 'Or its name or address', '', { ph: '1090 Hollywood Rd' }) + '</div>'
        : '<p class="em-lead">' + esc(l.property_name) + (l.property_id ? '' : ' (no property record yet)') + '</p>') +
        '<div class="row">' + F.select('role', 'Relationship', pairs(L.property_roles), l.role) + F.select('status', 'Status', pairs(L.link_statuses), l.status) + '</div>' +
        F.area('note', 'Note', l.note, { rows: 2 });
      formDialog({
        title: isNew ? 'Link a property' : 'Property link', eyebrow: e.name, html: html, action: 'entities.property.save',
        extra: isNew ? { entity_id: e.id } : { id: l.id },
        del: isNew ? null : { label: 'Remove link', action: 'entities.property.delete', data: { id: l.id }, message: 'Remove ' + l.property_name + ' from ' + e.name + '?' }
      });
    }

    function reviewForm(v, entityId) {
      var isNew = !v;
      v = v || { topic: 'other', severity: 'medium', entity_id: entityId || null };
      formDialog({
        title: isNew ? 'Add a review item' : 'Review item', eyebrow: 'To review', action: 'entities.review.save', extra: isNew ? {} : { id: v.id },
        html: F.select('entity_id', 'Entity', D.entities.map(function (x) { return [x.id, x.name]; }), v.entity_id, { empty: 'About the whole list' }) +
          '<div class="row">' + F.select('topic', 'Topic', pairs(L.topics), v.topic) + F.select('severity', 'Priority', pairs(L.severities), v.severity) + '</div>' +
          F.text('title', 'Issue', v.title) + F.area('detail', 'Details', v.detail) + F.area('suggestion', 'Suggested next step', v.suggestion, { rows: 2 }) + F.text('source', 'Source', v.source)
      });
    }

    function resolveForm(v) {
      if (!v) return;
      formDialog({
        title: 'Resolve', eyebrow: v.title, wide: false, saveLabel: 'Resolve', done: 'Resolved.', action: 'entities.review.save', extra: { id: v.id, op: 'resolve' },
        html: F.area('resolution', 'What was decided or done', '', { rows: 3, hint: 'Kept with the item, so the reasoning isn’t lost.' })
      });
    }

    // ------------------------------------------------------------------ import

    function importDialog() {
      var file = null, hash = null;
      var $b = $('<div class="em-import">' +
        '<p class="em-lead">Upload the entity workbook (.xlsx). You’ll see what would change before anything is saved. The file isn’t kept on the server.</p>' +
        '<label class="dropzone">' + DC.icon('upload') + '<strong>Choose the entity workbook</strong><span>Sheets: Entities, Registrations, Guides, Deadlines, Ownership, Properties, Review</span><input type="file" accept=".xlsx" hidden></label>' +
        '<div class="js-out"></div></div>');
      var $apply = $('<button type="button" class="btn" disabled>Apply changes</button>');
      var d = DC.dialog({ title: 'Import the entity workbook', eyebrow: 'Entities', xwide: true, body: $b,
        foot: [$('<button type="button" class="btn btn-ghost">Cancel</button>').on('click', function () { d.close(); }), $apply] });
      var $drop = $b.find('.dropzone'), $out = $b.find('.js-out');
      $b.find('input[type=file]').on('change', function () { if (this.files[0]) preview(this.files[0]); this.value = ''; });
      $drop.on('dragover', function (ev) { ev.preventDefault(); $drop.addClass('is-over'); })
        .on('dragleave drop', function () { $drop.removeClass('is-over'); })
        .on('drop', function (ev) { ev.preventDefault(); var f = ev.originalEvent.dataTransfer.files[0]; if (f) preview(f); });

      function preview(f) {
        file = f; hash = null;
        $apply.prop('disabled', true);
        var fd = new FormData();
        fd.append('file', f);
        $out.html('<div class="alert alert-info"><span class="spinner"></span> Reading ' + esc(f.name) + '…</div>');
        DC.api('entities.import.preview', 'POST', fd, { timeout: 180000 }).then(function (r) { show(r.preview); })
          .catch(function (err) { $out.html('<div class="alert alert-error">' + DC.icon('alert') + '<span>' + esc(err.message) + '</span></div>'); });
      }
      function show(p) {
        hash = p.hash;
        $apply.prop('disabled', !p.ready);
        var html = '<div class="table-wrap em-import-sum"><table class="table"><thead><tr><th>Sheet</th><th class="num">Add</th><th class="num">Update</th><th class="num">Unchanged</th><th class="num">Skipped</th></tr></thead><tbody>' +
          p.sheets.map(function (s) {
            return '<tr' + (s.sheet ? '' : ' class="is-off"') + '><td>' + esc(s.name) + (s.sheet ? '' : '<div class="sub">Not in this file</div>') + '</td><td class="num">' + s.create + '</td><td class="num">' + s.update +
              '</td><td class="num">' + s.unchanged + '</td><td class="num">' + s.skipped + '</td></tr>';
          }).join('') + '</tbody></table></div>';
        if (p.errors.length) html += '<div class="alert alert-error">' + DC.icon('alert') + '<div><strong>This file can’t be imported yet.</strong><ul class="em-ul">' + p.errors.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div></div>';
        if (p.warnings.length) {
          html += '<details class="em-details"><summary>' + DC.plural(p.warnings.length + p.more_warnings, 'note') + ' about rows that were adjusted or skipped</summary><ul class="em-ul">' +
            p.warnings.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + (p.more_warnings ? '<li>…and ' + p.more_warnings + ' more</li>' : '') + '</ul></details>';
        }
        if (p.changes.length) {
          html += '<div class="section-title">What will change</div><div class="em-changes">' + p.changes.map(function (c) {
            return '<div class="em-change"><span class="act ' + esc(c.action) + '">' + (c.action === 'create' ? 'Add' : 'Update') + '</span><span class="muted small">' + esc(c.sheet) + '</span> <strong>' + esc(c.label) + '</strong>' +
              (c.fields && c.fields.length ? '<div class="em-fields">' + c.fields.map(function (x) {
                return '<div><span class="muted">' + esc(x.label) + ':</span> ' + (x.from ? '<s>' + esc(x.from) + '</s> → ' : '') + esc(x.to) + '</div>';
              }).join('') + '</div>' : '') + '</div>';
          }).join('') + (p.more_changes ? '<div class="em-change muted">…and ' + p.more_changes + ' more</div>' : '') + '</div>';
        } else if (!p.errors.length) {
          html += '<div class="alert alert-ok">' + DC.icon('check') + '<span>Everything in this file is already in Dwell Central.</span></div>';
        }
        $out.html(html);
      }
      $apply.on('click', function () {
        if (!file || !hash) return;
        var fd = new FormData();
        fd.append('file', file);
        fd.append('hash', hash);
        DC.busy($apply, DC.api('entities.import.apply', 'POST', fd, { timeout: 180000 }), 'Applying…').then(function (r) {
          d.close();
          DC.toast('Imported: ' + r.result.created + ' added, ' + r.result.updated + ' updated.');
          refresh();
        }).catch(function (err) {
          if (err.status === 409) { DC.toast(err.message, 'error'); preview(file); }
          else $out.prepend('<div class="alert alert-error">' + DC.icon('alert') + '<span>' + esc(err.message) + '</span></div>');
        });
      });
    }

    // ------------------------------------------------------------------ search

    var $search = $bar.find('.org-search input');
    var $results = $bar.find('.org-results');
    var hits = [];
    var active = -1;
    function searchText(e) {
      return [e.name, e.legal_name, e.aliases, e.file_number, e.dba].concat((X.regs[e.id] || []).map(function (r) { return [r.file_number, r.account_number].join(' '); })).filter(Boolean).join(' ').toLowerCase();
    }
    function showResults() {
      var q = $search.val().trim().toLowerCase();
      if (!q || !D) { $results.prop('hidden', true); return; }
      hits = D.entities.filter(function (e) { return searchText(e).indexOf(q) !== -1; }).slice(0, 10);
      active = hits.length ? 0 : -1;
      $results.html(hits.length ? hits.map(function (e, i) {
        return '<button type="button" data-id="' + e.id + '" class="' + (i === 0 ? 'is-active' : '') + '"><span class="em-dot" style="--c:' + HEALTH[health(e)].c + '"></span><span><strong>' + esc(e.name) + '</strong><span>' +
          esc([e.entity_type, e.formation_state, L.statuses[e.status]].filter(Boolean).join(' · ')) + '</span></span></button>';
      }).join('') : '<div class="empty" style="padding:12px">No entity found</div>').prop('hidden', false);
    }
    function pick(id) {
      $results.prop('hidden', true);
      $search.val('').trigger('blur');
      if (tab === 'map' && map && !map.reveal(id)) DC.toast('It isn’t on the map: no owner is recorded yet, or it’s closed.');
      openEntity(id);
    }
    $search.on('input', showResults).on('keydown', function (ev) {
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault();
        active = Math.max(0, Math.min(hits.length - 1, active + (ev.key === 'ArrowDown' ? 1 : -1)));
        $results.find('button').removeClass('is-active').eq(active).addClass('is-active');
      } else if (ev.key === 'Enter' && hits[active]) { ev.preventDefault(); pick(hits[active].id); }
      else if (ev.key === 'Escape') { $results.prop('hidden', true); }
    });
    $results.on('click', 'button', function () { pick(+$(this).data('id')); });
    $(document).off('mousedown.emsearch').on('mousedown.emsearch', function (ev) { if (!$(ev.target).closest('.em-toolbar .org-search').length) $results.prop('hidden', true); });

    // ------------------------------------------------------------------ start

    $bar.find('[data-tab="' + tab + '"]').addClass('is-on').attr('aria-selected', 'true');
    DC.loading($body);
    load().then(function () {
      if (params.id && X.e[+params.id]) openEntity(+params.id);
    }).catch(function (err) {
      $body.empty();
      DC.forbiddenOr($('<div class="em-content"></div>').appendTo($body), err);
    });
  };
})(jQuery, window.DC, window.d3);
