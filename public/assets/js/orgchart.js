/* Dwell Central — interactive organizational chart (d3 tree layout + pan/zoom).
   Every person appears once in each view, and every card keeps four things apart: who employs them, their
   department, where they work and who they report to.
   - Structure: companies, their divisions, and the properties they run, with who oversees each.
   - Reporting lines: people under their supervisor. Those who report to several people equally hang from
     one shared group, so joint leadership never looks like extra levels.
   - Locations: people where they physically work. */
(function ($, DC, d3) {
  'use strict';

  var S = DC.S;
  var esc = DC.esc;
  var CARD = { w: 300, top: 56, text: 72 };   // a person's name and title take the top; text starts beside the photo
  var GAP_X = 66;
  var GAP_Y = 14;
  var LINE = 16;          // height of a line of details
  var LARGE_TEAM = 6;     // an employer with more people than this is shown by location; smaller ones as one list
  var GREY = '#5F6470';
  var VIEWS = ['structure', 'reporting', 'properties'];

  DC.views.org = function ($main, sub, params) {
    $main.addClass('flush');
    var view = [sub[0], DC.store.get('org.view'), 'structure'].filter(function (v) { return VIEWS.indexOf(v) !== -1; })[0];
    var filters = { entity_id: '', property_id: '', department_id: '', type: '' };
    var people = [];
    var byId = {};
    var root = null;
    var leads = {};         // people who manage or oversee something
    var focusId = params.focus ? +params.focus : null;

    var L = S.lists;
    var $page = $('<div class="org-page"></div>');
    var $bar = $('<div class="org-toolbar">' +
      '<h1>Org chart</h1>' +
      '<div class="seg" role="group" aria-label="View"><button type="button" data-view="structure">Structure</button><button type="button" data-view="reporting">Reporting lines</button><button type="button" data-view="properties">Locations</button></div>' +
      '<div class="org-search">' + DC.icon('search') + '<input class="input" type="search" placeholder="Find a person" aria-label="Find a person" autocomplete="off"><div class="org-results" hidden></div></div>' +
      '<select class="select" name="entity_id" aria-label="Employer">' + DC.options(DC.employers(), '', 'All employers') + '</select>' +
      '<select class="select" name="property_id" aria-label="Location">' + DC.options(L.properties, '', 'All locations') + '</select>' +
      '<select class="select" name="department_id" aria-label="Department">' + DC.options(L.departments, '', 'All departments') + '</select>' +
      '<select class="select" name="type" aria-label="Employees or contractors">' + DC.typeOptions('') + '</select>' +
      '</div>');
    var $stage = $('<div class="org-stage"></div>');
    var $controls = $('<div class="org-controls">' +
      '<button type="button" class="icon-btn" data-act="in" aria-label="Zoom in" title="Zoom in">' + DC.icon('zoomin') + '</button>' +
      '<button type="button" class="icon-btn" data-act="out" aria-label="Zoom out" title="Zoom out">' + DC.icon('zoomout') + '</button>' +
      '<button type="button" class="icon-btn" data-act="fit" aria-label="Fit to screen" title="Fit to screen">' + DC.icon('fit') + '</button>' +
      '<button type="button" class="icon-btn" data-act="expand" aria-label="Expand all" title="Expand all">' + DC.icon('expand') + '</button>' +
      '<button type="button" class="icon-btn" data-act="collapse" aria-label="Collapse all" title="Collapse all">' + DC.icon('collapse') + '</button></div>');
    var $legend = $('<div class="org-legend"></div>');
    var $hint = $('<div class="org-hint" hidden></div>');
    $stage.append($controls, $legend, $hint);
    $page.append($bar, $stage);
    $main.append($page);

    var svg = d3.select($stage[0]).insert('svg', ':first-child').attr('role', 'img').attr('aria-label', 'Organizational chart');
    var defs = svg.append('defs');
    var g = svg.append('g');
    var gLinks = g.append('g');
    var gNodes = g.append('g');
    var zoom = d3.zoom().scaleExtent([0.15, 2.2]).on('zoom', function (e) { g.attr('transform', e.transform); });
    svg.call(zoom).on('dblclick.zoom', null);

    function setView(v) {
      view = v;
      DC.store.set('org.view', v);
      $bar.find('[data-view]').removeClass('is-on').filter('[data-view=' + v + ']').addClass('is-on');
      history.replaceState(null, '', '#/org/' + v);
      build(true);
    }

    function load() {
      $hint.prop('hidden', false).html('<div class="alert alert-info"><span class="spinner"></span> Loading…</div>');
      DC.get('people.list', { status: 'current' }).then(function (r) {
        people = r.people;
        byId = {};
        people.forEach(function (p) { byId[p.id] = p; });
        leads = {};
        people.forEach(function (p) { managersOf(p).forEach(function (m) { leads[m.id] = true; }); });
        L.entities.concat(L.departments).forEach(function (o) { (o.overseers || []).forEach(function (x) { leads[x.id] = true; }); });
        if (root) build(false); else setView(view);
        if (focusId && byId[focusId]) setTimeout(function () { reveal(focusId, true); }, 380);
      }).catch(function (e) { DC.forbiddenOr($stage, e); });
    }

    // ------------------------------------------------------------ hierarchy

    function visiblePeople() { return people.filter(function (p) { return DC.matchesPerson(p, filters); }); }
    function isFiltered() { return Object.keys(filters).some(function (k) { return filters[k]; }); }

    /** Everyone a person reports to: their supervisor first, then whoever shares that role. */
    function managersOf(p) {
      return (p.supervisor ? [p.supervisor] : []).concat(p.co_managers || []);
    }
    function names(list) {
      var n = list.map(function (x) { return x.name; });
      return n.length < 3 ? n.join(' and ') : n.slice(0, -1).join(', ') + ' and ' + n[n.length - 1];
    }

    /**
     * Nest people under their managers within a group; those whose managers are elsewhere sit at the top.
     * People with the same several managers share one "Report jointly to" group.
     */
    function nest(list, groupId, color) {
      var at = {};
      list.forEach(function (p) { at[p.id] = { type: 'person', id: 'p' + p.id, person: p, children: [] }; });
      var tops = [];
      var joint = {};
      list.forEach(function (p) {
        var node = at[p.id];
        var bosses = managersOf(p).filter(function (m) { return m.id && at[m.id] && m.id !== p.id; });
        if (!bosses.length) { tops.push(node); return; }
        if (bosses.length === 1) { at[bosses[0].id].children.push(node); return; }
        var key = 'joint:' + groupId + ':' + bosses.map(function (m) { return m.id; }).sort().join('-');
        if (!joint[key]) {
          joint[key] = groupNode(key, 'Report jointly to', wrap(names(bosses)), color || GREY, 'sub', []);
          at[bosses[0].id].children.push(joint[key]);
        }
        joint[key].children.push(node);
      });
      // Break accidental cycles: anything never reached from a top becomes a top.
      var seen = {};
      (function walk(nodes) { nodes.forEach(function (n) { if (!seen[n.id]) { seen[n.id] = true; walk(n.children); } }); })(tops);
      list.forEach(function (p) { if (!seen['p' + p.id]) { at[p.id].children = []; tops.push(at[p.id]); } });
      Object.keys(joint).forEach(function (k) { joint[k].lines.push(peopleCount(joint[k].children.map(function (n) { return n.person; }))); });
      sortNodes(tops);
      return tops;
    }
    function sortNodes(nodes) {
      nodes.sort(function (a, b) {
        return (b.children.length > 0) - (a.children.length > 0) || sortKey(a).localeCompare(sortKey(b));
      });
      nodes.forEach(function (n) { if (n.children.length) sortNodes(n.children); });
    }
    function sortKey(n) { return n.type === 'person' ? n.person.last_name + ' ' + n.person.first_name : '\uffff' + n.lines[0]; }

    /** kind: "group" (a company, filled) or "sub" (a division, location or shared group, outlined). */
    function groupNode(id, name, lines, color, kind, children) {
      return { type: kind, id: id, name: name, lines: lines.filter(Boolean), color: color, children: children };
    }
    function peopleCount(list) {
      var c = list.filter(function (p) { return p.is_contractor; }).length;
      return DC.plural(list.length, 'person', 'people') + (c ? (c === list.length ? ' · 1099' : ' · ' + c + ' on 1099') : '');
    }

    // ---- structure: companies → divisions and locations

    /** "Led by …" lines for a company or division: one line each when their roles differ, otherwise together. */
    function ledBy(overseers) {
      var list = (overseers || []).filter(function (o) { return !o.left; });
      if (!list.length) return [];
      if (list.some(function (o) { return o.label; })) return list.map(function (o) { return o.name + (o.label ? ' · ' + o.label : ''); });
      return wrap((list.length > 1 ? 'Led jointly by ' : 'Led by ') + names(list));
    }
    function groupOf(propertyId) { var pr = DC.byId(L.properties, propertyId); return pr ? pr.parent_id || pr.id : 0; }
    function entityColor(e) { var b = e && e.brand_id ? DC.byId(L.brands, e.brand_id) : null; return b ? b.color : GREY; }

    function structureNodes(list) {
      // Where each employer's people work is worked out from everyone, so a filter never reshuffles the chart.
      var outside = {};       // employer → how many people are outside its divisions
      var staffAt = {};       // property → employer → people
      var division = function (p) { var d = p.department && DC.byId(L.departments, p.department.id); return d && d.entity_id ? d : null; };
      var employer = function (p) { var e = p.entity && DC.byId(L.entities, p.entity.id); return e && e.kind !== 'contractor' ? e : null; };
      people.forEach(function (p) {
        var e = employer(p);
        var d = division(p);
        if (!e || (d && d.entity_id === e.id)) return;
        var g = p.property ? groupOf(p.property.id) : 0;
        outside[e.id] = (outside[e.id] || 0) + 1;
        (staffAt[g] = staffAt[g] || {})[e.id] = (staffAt[g][e.id] || 0) + 1;
      });
      var isLarge = function (id) { return (outside[id] || 0) > LARGE_TEAM; };
      /** 1099 contractors have no employer here: they belong with the company that runs the property they work at. */
      var host = function (p) {
        var g = p.property ? groupOf(p.property.id) : 0;
        var prop = DC.byId(L.properties, g);
        var best = null;
        var score = 0;
        L.entities.forEach(function (e) {
          if (!g || !isLarge(e.id)) return;
          var n = ((staffAt[g] || {})[e.id] || 0) + (prop && prop.brand_id && prop.brand_id === e.brand_id ? 1000 : 0);
          if (n > score) { best = e.id; score = n; }
        });
        return best;
      };
      var placed = {};        // company → [{person, division}]
      list.forEach(function (p) {
        var e = employer(p);
        var d = division(p);
        var home = e ? e.id : (d ? d.entity_id : host(p) || (p.entity ? p.entity.id : 0));
        (placed[home] = placed[home] || []).push({ person: p, division: d && d.entity_id === home ? d.id : null });
      });

      var done = {};
      function company(e) {
        done[e.id] = true;
        var mine = placed[e.id] || [];
        var color = entityColor(e);
        var rest = mine.filter(function (x) { return !x.division; }).map(function (x) { return x.person; });
        var kids = isLarge(e.id) ? [] : nest(rest, 'e' + e.id, color);
        L.departments.forEach(function (d) {
          if (d.entity_id !== e.id) return;
          var inIt = mine.filter(function (x) { return x.division === d.id; }).map(function (x) { return x.person; });
          if (!inIt.length && (isFiltered() || !(d.overseers || []).length)) return;
          kids.push(groupNode('div:' + d.id, d.name, ['Department of ' + e.name].concat(ledBy(d.overseers), peopleCount(inIt)), color, 'sub', nest(inIt, 'd' + d.id, color)));
        });
        L.entities.forEach(function (c) {
          if (c.oversight_entity_id !== e.id || done[c.id]) return;
          var node = company(c);
          if (node) kids.push(node);
        });
        if (isLarge(e.id)) kids = kids.concat(locationNodes(rest, 'e' + e.id, function () { return color; }, true));
        if (!kids.length && (isFiltered() || !(e.overseers || []).length)) return null;
        var node = groupNode('ent:' + e.id, e.name, ledBy(e.overseers), color, 'group', kids);
        node.lines.push(peopleCount(peopleIn(node)));
        return node;
      }
      var parentOf = function (e) { return e.oversight_entity_id && DC.byId(L.entities, e.oversight_entity_id); };
      var tops = [];
      L.entities.filter(function (e) { return !parentOf(e); }).concat(L.entities).forEach(function (e) {
        if (done[e.id] || (e.kind === 'contractor' && !placed[e.id])) return;
        var node = company(e);
        if (node) tops.push(node);
      });
      tops.sort(function (a, b) {
        var has = function (n) { return n.children.some(function (c) { return c.type === 'group'; }) ? 0 : 1; };
        return has(a) - has(b) || a.name.localeCompare(b.name);
      });
      if (placed[0]) {
        var none = placed[0].map(function (x) { return x.person; });
        tops.push(groupNode('ent:0', 'No employer recorded', [peopleCount(none)], GREY, 'group', nest(none, 'e0')));
      }
      return tops;
    }
    function peopleIn(n) {
      return (n.children || []).reduce(function (all, c) { return all.concat(peopleIn(c)); }, n.type === 'person' ? [n.person] : []);
    }

    /**
     * One node per location. In the structure, a property group is one node (its manager runs all of it);
     * in the Locations view, the properties inside it are shown separately.
     */
    function locationNodes(list, prefix, colorOf, merged) {
      var at = {};
      list.forEach(function (p) { var k = p.property ? (merged ? groupOf(p.property.id) : p.property.id) : 0; (at[k] = at[k] || []).push(p); });
      var inside = function (id) { return L.properties.filter(function (x) { return x.parent_id === id; }); };
      var ids = Object.keys(at).map(Number);
      if (!merged) ids.forEach(function (id) { var g = groupOf(id); if (g && ids.indexOf(g) === -1) ids.push(g); });
      function node(id) {
        var prop = DC.byId(L.properties, id);
        var here = at[id] || [];
        var parts = prop ? inside(id) : [];
        var kids = merged ? [] : parts.filter(function (x) { return at[x.id]; }).map(function (x) { return node(x.id); });
        var color = colorOf(prop, here);
        var n = groupNode('loc:' + prefix + ':' + id, prop ? prop.name : 'No location recorded', [], color, 'sub', kids.concat(nest(here, prefix + 'l' + id, color)));
        if (merged && parts.length) n.lines = wrap('With ' + names(parts));
        if (prop) n.lines = n.lines.concat(managedBy(prop));
        n.lines.push(peopleCount(peopleIn(n)));
        n.sort = (prop && prop.kind === 'office' ? 0 : (prop && prop.kind === 'team' ? 2 : 1)) + (prop ? prop.name : '\uffff');
        return n;
      }
      return ids.filter(function (id) { return merged || !id || groupOf(id) === id; }).map(node).sort(function (a, b) { return a.sort.localeCompare(b.sort); });
    }
    function managedBy(prop) {
      if (!DC.can('people.all')) return [];
      if (!prop.manager) return ['No manager recorded'];
      return [prop.manager.left ? 'No manager: ' + prop.manager.name + ' has left' : (prop.kind === 'property' ? 'Managed by ' : 'Led by ') + prop.manager.name];
    }

    // ---- reporting lines and locations

    function reportingNodes(list) {
      var tops = nest(list, 'all');
      var loose = tops.filter(function (n) { return !n.children.length && !managersOf(n.person).length && !leads[n.person.id]; });
      var kids = tops.filter(function (n) { return loose.indexOf(n) === -1; });
      if (loose.length) {
        var who = loose.map(function (n) { return n.person; });
        kids.push(groupNode('loose', 'No supervisor recorded', [peopleCount(who)], GREY, 'group', locationNodes(who, 'loose', function () { return GREY; }, true)));
        if (kids.length === 1) {
          $hint.prop('hidden', false).html('<div class="alert alert-info">' + DC.icon('info') + '<span>No supervisors are recorded yet, so everyone is grouped by location. ' +
            (DC.can('people.edit') ? 'Add supervisors in <a href="#/admin/people">People records</a> or import them.' : '') + '</span></div>');
        }
      }
      return kids;
    }

    function buildData() {
      var list = visiblePeople();
      var kids;
      $hint.prop('hidden', true);
      if (view === 'reporting') kids = reportingNodes(list);
      else if (view === 'properties') kids = locationNodes(list, 'all', function (prop) { var b = prop && DC.byId(L.brands, prop.brand_id); return b ? b.color : GREY; }, false);
      else kids = structureNodes(list);
      if (!list.length) $hint.prop('hidden', false).html('<div class="alert alert-info">' + DC.icon('info') + '<span>Nobody matches these filters.</span></div>');
      return { type: 'root', id: 'root', name: view === 'structure' ? 'All companies' : S.org, lines: [peopleCount(list)], children: kids };
    }
    function countPeople(n) { return peopleIn(n).length; }

    /** fit: start fresh and show the whole chart. Without it (a record changed), open groups stay open. */
    function build(fit) {
      var opened = null;
      if (!fit && root) {
        opened = {};
        allNodes().forEach(function (d) { if (d._children) opened[d.data.id] = !!d.children; });
      }
      var data = buildData();
      // Names, counts and managers may differ now, so everything is drawn again.
      gNodes.selectAll('*').remove();
      gLinks.selectAll('*').remove();
      defs.selectAll('*').remove();
      root = d3.hierarchy(data, function (d) { return d.children && d.children.length ? d.children : null; });
      root.x0 = 0; root.y0 = 0;
      // Start with the outline and people folded away (click to open); a short list opens completely.
      var everything = isFiltered() && countPeople(data) <= 14;
      root.descendants().forEach(function (d) {
        d._children = d.children;
        if (opened && d.data.id in opened ? !opened[d.data.id] : !everything && !opensFirst(d)) d.children = null;
      });
      renderLegend();
      update(root, 0);
      if (fit) fitView(0);
    }

    /** The outline opens; people stay folded away until someone opens their group (reporting lines start one level down). */
    function opensFirst(d) {
      return d.depth === 0 || (view === 'reporting' && d.depth === 1) ||
        (d.data.type === 'group' && d.data.children.some(function (c) { return c.type !== 'person'; }));
    }

    function renderLegend() {
      $legend.html('<span>' + DC.icon('briefcase') + 'Employer · department</span><span>' + DC.icon('pin') + 'Works at</span><span>' + DC.icon('tree') + 'Reports to</span>' +
        (people.some(function (p) { return DC.oversees(p.id).length; }) ? '<span>' + DC.icon('key') + 'Oversees</span>' : '') +
        '<span><b class="oc-key">1099</b>Contractor</span><span class="muted">Click a round button to open a group</span>');
    }

    // ------------------------------------------------------------ drawing

    function size(d) {
      if (d.data.type !== 'person') return { w: CARD.w, h: 44 + LINE * d.data.lines.length };
      return { w: CARD.w, h: CARD.top + LINE * rowsOf(d).reduce(function (n, r) { return n + r.lines.length; }, 0) };
    }
    function rowsOf(d) { return d.data.rows || (d.data.rows = detailRows(d.data.person)); }
    /** What a person's card says under their title. Employer, workplace and manager are separate on purpose. */
    function detailRows(p) {
      var bosses = managersOf(p);
      var oversees = DC.oversees(p.id);
      // Leaders with nobody recorded above them get no "reports to" line: the top of the chart isn't a gap in the data.
      return [
        ['briefcase', 'Employer and department', [p.is_contractor ? '1099 contractor' : (p.entity ? p.entity.name : 'No employer recorded'), p.department ? p.department.name : null].filter(Boolean).join(' · ')],
        ['pin', 'Works at', p.property ? p.property.name : 'No location recorded'],
        bosses.length || !leads[p.id] ? ['tree', 'Reports to', bosses.length ? names(bosses) : 'No supervisor recorded'] : null,
        oversees.length ? ['key', 'Oversees', oversees.join(' · ')] : null
      ].filter(Boolean).map(function (r) { return { icon: r[0], label: r[1], lines: wrap(r[2], CARD.w - CARD.text - 17 - 16) }; });
    }

    var ruler = document.createElement('canvas').getContext('2d');
    ruler.font = '400 11.5px Inter, system-ui, sans-serif';
    /** Break a line into as many as it needs to fit (by default, under a group's name). */
    function wrap(text, width) {
      var lines = [''];
      width = width || CARD.w - 56;
      String(text).split(' ').forEach(function (w) {
        var cur = lines[lines.length - 1];
        if (cur && ruler.measureText(cur + ' ' + w).width > width) lines.push(w);
        else lines[lines.length - 1] = cur ? cur + ' ' + w : w;
      });
      return lines;
    }

    function update(source, duration) {
      var layout = d3.tree().nodeSize([1, CARD.w + GAP_X]).separation(function (a, b) { return (size(a).h + size(b).h) / 2 + GAP_Y * (a.parent === b.parent ? 1 : 1.8); });
      layout(root);
      var nodes = root.descendants();
      var links = root.links();
      var t = svg.transition().duration(duration);

      var node = gNodes.selectAll('g.oc-node').data(nodes, function (d) { return d.data.id; });
      var enter = node.enter().append('g')
        .attr('class', function (d) { return 'oc-node oc-' + d.data.type; })
        .attr('transform', function () { return 'translate(' + (source.y0 || 0) + ',' + (source.x0 || 0) + ')'; })
        .attr('tabindex', 0).attr('role', 'button')
        .attr('aria-label', function (d) {
          return d.data.type !== 'person' ? [d.data.name].concat(d.data.lines).join(', ')
            : [d.data.person.name, d.data.person.job_title].concat(rowsOf(d).map(function (r) { return r.label + ': ' + r.lines.join(' '); })).filter(Boolean).join(', ');
        })
        .style('opacity', 0)
        .on('click', function (e, d) { e.stopPropagation(); activate(d); })
        .on('keydown', function (e, d) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); activate(d); } });
      enter.each(function (d) { drawNode(d3.select(this), d); });

      var merged = enter.merge(node);
      merged.transition(t).style('opacity', 1).attr('transform', function (d) { return 'translate(' + d.y + ',' + (d.x - size(d).h / 2) + ')'; });
      merged.each(function (d) { updateToggle(d3.select(this), d); });
      node.exit().transition(t).style('opacity', 0).attr('transform', function () { return 'translate(' + source.y + ',' + (source.x - size(source).h / 2) + ')'; }).remove();

      var link = gLinks.selectAll('path.oc-link').data(links, function (d) { return d.target.data.id; });
      var diagonal = function (s, tt) {
        var sx = s.y + size(s).w, sy = s.x, tx = tt.y, ty = tt.x, mx = (sx + tx) / 2;
        return 'M' + sx + ',' + sy + 'C' + mx + ',' + sy + ' ' + mx + ',' + ty + ' ' + tx + ',' + ty;
      };
      link.enter().insert('path').attr('class', 'oc-link')
        .attr('d', function () { var o = { x: source.x0 || 0, y: source.y0 || 0, data: source.data }; return diagonal(o, o); })
        .merge(link).transition(t).attr('d', function (d) { return diagonal(d.source, d.target); });
      link.exit().transition(t).attr('d', function () { var o = { x: source.x, y: source.y, data: source.data }; return diagonal(o, o); }).remove();

      nodes.forEach(function (d) { d.x0 = d.x; d.y0 = d.y; });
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

    var clipN = 0;
    function drawNode(sel, d) {
      var s = size(d);
      if (d.data.type === 'person') {
        var p = d.data.person;
        var color = DC.brandColor(p);
        sel.style('--c', color);
        sel.append('rect').attr('class', 'oc-card').attr('width', s.w).attr('height', s.h).attr('rx', 14);
        sel.append('rect').attr('class', 'oc-band').attr('x', 0).attr('y', 14).attr('width', 3).attr('height', s.h - 28).attr('rx', 1.5).style('fill', color);
        var cx = 38, cy = 34, r = 20;
        sel.append('circle').attr('class', 'oc-avatar-bg').attr('cx', cx).attr('cy', cy).attr('r', r).style('fill', color);
        if (p.photo) {
          var id = 'occlip' + (++clipN);
          defs.append('clipPath').attr('id', id).append('circle').attr('cx', cx).attr('cy', cy).attr('r', r);
          sel.append('image').attr('href', p.photo).attr('x', cx - r).attr('y', cy - r).attr('width', r * 2).attr('height', r * 2).attr('clip-path', 'url(#' + id + ')').attr('preserveAspectRatio', 'xMidYMid slice');
        } else {
          sel.append('text').attr('class', 'oc-initials').attr('x', cx).attr('y', cy).style('fill', color).text(p.initials);
        }
        var pills = [];
        if (p.is_contractor) pills.push(['1099', 'is-1099', '1099 contractor']);
        if (p.placement_note) pills.push(['Confirm', 'is-warn', 'Placement to confirm: ' + p.placement_note]);
        if (p.term_date) pills.push(['To ' + (+p.term_date.slice(5, 7)) + '/' + (+p.term_date.slice(8)), 'is-warn', 'Last day: ' + DC.date.full(p.term_date)]);
        if (p.status === 'leave') pills.push(['On leave', 'is-warn', 'On leave']);
        pills.slice(0, 2).forEach(function (x, i) {
          var pill = sel.append('g').attr('class', 'oc-pill ' + x[1]).attr('transform', 'translate(' + cx + ',' + (69 + i * 17) + ')');
          pill.append('rect').attr('x', -25).attr('y', -7).attr('width', 50).attr('height', 14).attr('rx', 7);
          pill.append('text').text(x[0]);
          pill.append('title').text(x[2]);
        });
        var tx = CARD.text, maxW = s.w - tx - 16;
        truncate(sel.append('text').attr('class', 'oc-name').attr('x', tx).attr('y', 24).text(p.name), maxW);
        truncate(sel.append('text').attr('class', 'oc-title').attr('x', tx).attr('y', 41).text(p.job_title || 'No title recorded'), maxW);
        var y = CARD.top + 4;
        rowsOf(d).forEach(function (row) {
          var ico = sel.append('g').attr('class', 'oc-ico').attr('transform', 'translate(' + tx + ',' + (y - 10) + ') scale(.5)').html(DC.icon(row.icon).replace(/^<svg[^>]*>|<\/svg>$/g, ''));
          ico.append('title').text(row.label);
          row.lines.forEach(function (line) {
            truncate(sel.append('text').attr('class', 'oc-meta').attr('x', tx + 17).attr('y', y).text(line), maxW - 17);
            y += LINE;
          });
        });
      } else {
        var c = d.data.color || '#113263';
        sel.style('--c', c);
        sel.append('rect').attr('class', 'oc-card').attr('width', s.w).attr('height', s.h).attr('rx', d.data.type === 'root' ? 28 : 14);
        if (d.data.type === 'sub') sel.append('rect').attr('class', 'oc-band').attr('x', 0).attr('y', 12).attr('width', 4).attr('height', s.h - 24).attr('rx', 2).style('fill', c);
        truncate(sel.append('text').attr('class', 'oc-name').attr('x', 22).attr('y', d.data.type === 'root' ? 28 : 26).text(d.data.name), s.w - 52);
        d.data.lines.forEach(function (line, i) {
          truncate(sel.append('text').attr('class', 'oc-meta').attr('x', 22).attr('y', (d.data.type === 'root' ? 46 : 44) + i * LINE).text(line), s.w - 52);
        });
      }
      var tg = sel.append('g').attr('class', 'oc-toggle').attr('transform', 'translate(' + s.w + ',' + (s.h / 2) + ')')
        .on('click', function (e) { e.stopPropagation(); toggle(d); });
      tg.append('circle').attr('r', 12);
      tg.append('text');
    }

    function updateToggle(sel, d) {
      var kids = d._children ? d._children.length : 0;
      var tg = sel.select('.oc-toggle');
      tg.style('display', kids ? null : 'none');
      // Collapsed: how many people are inside (not just the first level)
      var inside = kids ? d._children.reduce(function (s, c) { return s + countPeople(c.data); }, 0) : 0;
      tg.select('text').text(d.children ? '–' : String(inside || kids));
    }

    function activate(d) {
      if (d.data.type === 'person') DC.openPerson(d.data.person.id);
      else toggle(d);
    }

    function toggle(d) {
      if (!d._children) return;
      var was = d.x;
      d.children = d.children ? null : d._children;
      update(d, 280);
      follow(d, was);
    }

    /** Keep the group that was clicked where it was, then slide just enough to show what came out of it. */
    function follow(d, was) {
      var t = d3.zoomTransform(svg.node());
      var x = t.x, y = t.y + (was - d.x) * t.k;
      var w = $stage.width() - 72, h = $stage.height() - ($legend.is(':visible') ? $legend.outerHeight() + 24 : 16);
      var all = [d].concat(d.children || []);
      var edge = function (fn, of) { return fn.apply(null, all.map(of)); };
      var left = d.y * t.k, right = edge(Math.max, function (n) { return n.y + size(n).w; }) * t.k;
      var top = edge(Math.min, function (n) { return n.x - size(n).h / 2; }) * t.k, bottom = edge(Math.max, function (n) { return n.x + size(n).h / 2; }) * t.k;
      if (d.children) {
        x = Math.max(Math.min(x, w - right), 16 - left);
        y = bottom - top > h - 16 ? y : Math.max(Math.min(y, h - bottom), 16 - top);
      }
      svg.transition('follow').duration(280).call(zoom.transform, d3.zoomIdentity.translate(x, y).scale(t.k));
    }

    /** Every node, including those inside collapsed branches (d3's descendants() skips them). */
    function allNodes() {
      var out = [];
      (function walk(d) { out.push(d); (d._children || d.children || []).forEach(walk); })(root);
      return out;
    }

    function setAll(open) {
      allNodes().forEach(function (d) { if (d._children) d.children = open ? d._children : null; });
      if (!open) allNodes().forEach(function (d) { if (d._children && opensFirst(d)) d.children = d._children; });
      update(root, 280);
      setTimeout(function () { fitView(400); }, 300);
    }

    function fitView(duration) {
      var nodes = root.descendants().filter(function (d) { return isShown(d); });
      if (!nodes.length) return;
      var minX = Infinity, maxX = -Infinity, minY = Infinity, maxY = -Infinity;
      nodes.forEach(function (d) {
        var s = size(d);
        minX = Math.min(minX, d.y); maxX = Math.max(maxX, d.y + s.w + 14);
        minY = Math.min(minY, d.x - s.h / 2); maxY = Math.max(maxY, d.x + s.h / 2);
      });
      var w = $stage.width(), h = $stage.height() - ($legend.is(':visible') ? $legend.outerHeight() + 16 : 0);
      var scale = Math.min(1, 0.92 * Math.min(w / (maxX - minX || 1), h / (maxY - minY || 1)));
      scale = Math.max(scale, 0.3);
      var tx = (w - (maxX - minX) * scale) / 2 - minX * scale;
      var ty = (h - (maxY - minY) * scale) / 2 - minY * scale;
      if ((maxX - minX) * scale > w) tx = 24 - minX * scale; // wide trees start at the left
      svg.transition().duration(duration || 0).call(zoom.transform, d3.zoomIdentity.translate(tx, ty).scale(scale));
    }
    function isShown(d) { for (var a = d.parent; a; a = a.parent) { if (!a.children) return false; } return true; }

    /** Open the branches above a person, centre them and highlight their card. */
    function reveal(personId, open) {
      var target = null;
      allNodes().forEach(function (d) { if (d.data.type === 'person' && d.data.person.id === personId) target = d; });
      if (!target) { DC.toast('That person isn’t shown with the current filters.'); return; }
      for (var a = target.parent; a; a = a.parent) { if (!a.children && a._children) a.children = a._children; }
      update(root, 280);
      setTimeout(function () {
        var k = Math.max(d3.zoomTransform(svg.node()).k, 0.9);
        var w = $stage.width(), h = $stage.height();
        svg.transition().duration(450).call(zoom.transform, d3.zoomIdentity.translate(w / 2 - (target.y + CARD.w / 2) * k, h / 2 - target.x * k).scale(k));
        gNodes.selectAll('g.oc-node').classed('is-hit', function (d) { return d === target; });
        setTimeout(function () { gNodes.selectAll('g.oc-node').classed('is-hit', false); }, 4000);
        if (open) DC.openPerson(personId);
      }, 300);
    }

    // ------------------------------------------------------------ toolbar

    $bar.on('click', '[data-view]', function () { setView($(this).data('view')); });
    $bar.on('change', 'select', function () { filters[this.name] = this.value; build(true); });
    $controls.on('click', '[data-act]', function () {
      var act = $(this).data('act');
      if (act === 'in') svg.transition().duration(250).call(zoom.scaleBy, 1.25);
      if (act === 'out') svg.transition().duration(250).call(zoom.scaleBy, 0.8);
      if (act === 'fit') fitView(400);
      if (act === 'expand') setAll(true);
      if (act === 'collapse') setAll(false);
    });

    var $search = $bar.find('.org-search input');
    var $results = $bar.find('.org-results');
    var hits = [];
    var active = -1;
    function showResults() {
      var q = $search.val().trim().toLowerCase();
      if (!q) { $results.prop('hidden', true); return; }
      hits = people.filter(function (p) { return (p.name + ' ' + p.first_name + ' ' + p.last_name + ' ' + (p.job_title || '')).toLowerCase().indexOf(q) !== -1; }).slice(0, 8);
      active = hits.length ? 0 : -1;
      $results.html(hits.length ? hits.map(function (p, i) {
        return '<button type="button" data-id="' + p.id + '" class="' + (i === 0 ? 'is-active' : '') + '">' + DC.avatar(p, 'sm') + '<span><strong>' + esc(p.name) + '</strong><span>' + esc([p.job_title, p.property && p.property.name].filter(Boolean).join(' · ')) + '</span></span></button>';
      }).join('') : '<div class="empty" style="padding:12px">No one found</div>').prop('hidden', false);
    }
    function pick(id) { $results.prop('hidden', true); $search.val('').trigger('blur'); reveal(id, false); }
    $search.on('input', showResults).on('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        active = Math.max(0, Math.min(hits.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
        $results.find('button').removeClass('is-active').eq(active).addClass('is-active');
      } else if (e.key === 'Enter' && hits[active]) { e.preventDefault(); pick(hits[active].id); }
      else if (e.key === 'Escape') { $results.prop('hidden', true); }
    });
    $results.on('click', 'button', function () { pick(+$(this).data('id')); });
    $(document).on('mousedown.orgsearch', function (e) { if (!$(e.target).closest('.org-search').length) $results.prop('hidden', true); });

    DC.onPeopleChanged(load);
    load();
  };
})(jQuery, window.DC, window.d3);
