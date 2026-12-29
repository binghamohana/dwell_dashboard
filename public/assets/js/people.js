/* Dwell Central — directory, profiles, past employees, people records and the edit form. */
(function ($, DC) {
  'use strict';

  var S = DC.S;
  var esc = DC.esc;
  var MONTHS = DC.date.MONTHS;

  function personMeta(p) {
    var bits = [];
    if (p.property) bits.push('<span>' + DC.icon('pin') + esc(p.property.name) + '</span>');
    if (p.department) bits.push('<span>' + DC.icon('briefcase') + esc(p.department.name) + '</span>');
    return bits.join('');
  }

  function birthdayLabel(p) {
    if (!p.birthday) return '';
    if (p.birthday.status === 'missing') return '<span class="muted">—</span>';
    return esc(p.birthday.label) + (p.birthday.status === 'needs_review' ? ' <span class="badge warn">Needs review</span>' : '');
  }

  function hireLabel(p) {
    if (!p.hire_date) return '<span class="muted">—</span>';
    return esc(DC.date.full(p.hire_date)) + (p.service_years != null ? '<div class="sub">' + (p.service_years ? DC.plural(p.service_years, 'year') : (p.hire_date > S.today ? 'Starts soon' : 'Under a year')) + '</div>' : '') +
      (p.hire_status === 'needs_review' ? ' <span class="badge warn">Needs review</span>' : '');
  }

  // ------------------------------------------------------------------ profile drawer

  DC.openPerson = function (id) {
    var $box = $('<div><div class="empty"><span class="spinner"></span></div></div>');
    DC.drawer($box);
    DC.get('people.get', { id: id }).then(function (res) {
      renderProfile($box, res.person);
    }, function (err) {
      $box.html('<div class="empty"><strong>Not available</strong>' + esc(err.message) + '</div>');
    });
  };

  function personLink(ref) {
    if (!ref) return NONE;
    if (!ref.id) return esc(ref.name);
    return '<button type="button" class="person-link" data-person="' + ref.id + '">' + esc(ref.name) + '</button>';
  }
  /** Their supervisor, then whoever shares that role as an equal. */
  function managersOf(p) { return (p.supervisor ? [p.supervisor] : []).concat(p.co_managers || []); }
  var NONE = '<span class="muted">—</span>';
  var TO_CONFIRM = '<span class="badge warn">To confirm</span>';

  function statusBadge(p) {
    return p.status === 'active' ? '' : '<span class="badge ' + (p.status === 'terminated' ? '' : 'warn') + '">' + esc(S.statuses[p.status]) + '</span>';
  }

  function renderProfile($box, p) {
    var past = p.status === 'terminated';
    var h = '<div class="profile-top">' + DC.avatar(p, 'xl') +
      '<h2>' + esc(p.name) + '</h2>' +
      (p.job_title ? '<div class="title">' + esc(p.job_title) + '</div>' : '') +
      '<div class="legal">' + (p.preferred_name ? 'Legal name: ' + esc(p.first_name + ' ' + p.last_name) + ' · ' : '') + esc(p.code) + '</div>' +
      '<div class="badges">' +
        (p.brand ? '<span class="badge" style="background:color-mix(in srgb,' + esc(p.brand.color) + ' 14%,#fff);color:' + esc(p.brand.color) + '">' + esc(p.brand.name) + '</span>' : '') +
        statusBadge(p) +
        (p.is_contractor ? '<span class="badge outline">1099 contractor</span>' : '') +
        (p.term_date && !past ? '<span class="badge warn">Last day ' + esc(DC.date.md(p.term_date)) + '</span>' : '') +
        (p.verified_at ? '<span class="badge ok">' + DC.icon('check') + 'Verified</span>' : '') +
      '</div><div class="profile-actions">' +
        (DC.can('people.edit') ? '<button type="button" class="btn btn-sm js-edit">' + DC.icon('edit') + 'Edit</button>' : '') +
        (past ? '' : '<a class="btn btn-sm btn-ghost" href="#/org/reporting?focus=' + p.id + '">' + DC.icon('tree') + 'Org chart</a>' +
          (p.work_email ? '<a class="btn btn-sm btn-ghost" href="mailto:' + esc(p.work_email) + '">' + DC.icon('mail') + 'Email</a>' : '')) +
        (DC.can('people.edit') && !past && !p.term_date ? '<button type="button" class="btn btn-sm btn-ghost js-leave">' + DC.icon('out') + 'Leaving</button>' : '') +
      '</div></div>';

    if (p.placement_note) {
      h += '<div class="alert alert-warn">' + DC.icon('alert') + '<span><strong>Placement to confirm.</strong> ' + esc(p.placement_note) + '</span></div>';
    }
    if (past || p.term_date) h += leavingSection(p, past);

    var bosses = managersOf(p);
    h += '<div class="section-title">' + (past ? 'Previous role' : 'Work') + '</div><dl class="dl">';
    h += '<dt>Employer</dt><dd>' + (p.entity ? esc(p.entity.name) : NONE) + (p.is_contractor ? '<span class="sub">On a 1099 contract, not an employee</span>' : '') + '</dd>';
    h += '<dt>Department</dt><dd>' + (p.department ? esc(p.department.name) : NONE) + '</dd>';
    h += '<dt>' + (past ? 'Worked at' : 'Works at') + '</dt><dd>' + (p.property ? esc(p.property.name) : NONE) +
      (p.additional_properties && p.additional_properties.length ? '<span class="sub">Also: ' + esc(p.additional_properties.map(function (x) { return x.name; }).join(', ')) + '</span>' : '') + '</dd>';
    h += '<dt>' + (past ? 'Reported to' : 'Reports to') + '</dt><dd>' + (bosses.length ? bosses.map(personLink).join('<br>') : NONE) +
      (bosses.length > 1 ? '<span class="sub">Jointly, as equals</span>' : '') + '</dd>';
    if (p.dotted_line) h += '<dt>Dotted line</dt><dd>' + personLink(p.dotted_line) + '</dd>';
    var oversees = past ? [] : DC.oversees(p.id);
    if (oversees.length) h += '<dt>Oversees</dt><dd>' + oversees.map(esc).join('<br>') + '</dd>';
    h += '<dt>Work email</dt><dd>' + (p.work_email ? '<a href="mailto:' + esc(p.work_email) + '">' + esc(p.work_email) + '</a>' : '<span class="muted">—</span>') + '</dd>';
    if (p.classification) h += '<dt>Classification</dt><dd>' + esc(S.classifications[p.classification] || p.classification) + '</dd>';
    h += '</dl>';

    if (p.reports && p.reports.length) {
      h += '<div class="section-title">Direct reports (' + p.reports.length + ')</div><div class="mini-list">' + p.reports.map(miniPerson).join('') + '</div>';
    }
    if (p.dotted_reports && p.dotted_reports.length) {
      h += '<div class="section-title">Dotted-line reports</div><div class="mini-list">' + p.dotted_reports.map(miniPerson).join('') + '</div>';
    }

    if (p.birthday) {
      h += '<div class="section-title">' + (past ? 'Dates' : 'Celebrations') + '</div><dl class="dl">';
      h += '<dt>Birthday</dt><dd>' + birthdayLabel(p) + (p.birth_year ? '<span class="sub">Year on file (administrators only)</span>' : '') + '</dd>';
      h += '<dt>Hire date</dt><dd>' + hireLabel(p) + (p.original_hire_date ? '<span class="sub">Originally hired ' + esc(DC.date.full(p.original_hire_date)) + '</span>' : '') + '</dd>';
      if (!past) h += '<dt>Celebrated by</dt><dd>' + (p.owner.id
        ? personLink({ id: p.owner.id, name: p.owner.name }) + '<span class="sub">' + esc(p.owner.label) + (p.owner.note ? ' · ' + esc(p.owner.note) : '') + '</span>'
        : '<span class="badge danger">' + DC.icon('alert') + 'No owner</span><span class="sub">' + esc(p.owner.note || '') + '</span>') + '</dd>';
      if (past) { /* nobody is reminded about past employees */ } else if (p.excluded) {
        h += '<dt>Automatic emails</dt><dd><span class="badge outline">Not celebrated</span><span class="sub">' + esc(p.excluded) + '</span></dd>';
      } else if (!p.celebrate_birthday || !p.celebrate_anniversary) {
        h += '<dt>Preferences</dt><dd>' + (!p.celebrate_birthday ? 'Prefers no birthday celebration. ' : '') + (!p.celebrate_anniversary ? 'Prefers no anniversary celebration.' : '') + '</dd>';
      }
      if (p.upcoming && p.upcoming.length) {
        h += '<dt>Coming up</dt><dd>' + p.upcoming.map(function (e) {
          return '<div>' + DC.typeBadge(e.type, e.years) + ' ' + esc(DC.date.relative(e.date, S.today)) + (DC.date.diffDays(S.today, e.date) >= 7 ? '' : '') + ' <span class="muted small">' + esc(DC.date.md(e.date)) + '</span></div>';
        }).join('') + '</dd>';
      }
      h += '</dl>';
    }

    h += recordsSections(p, past);

    if (p.issues && p.issues.length && DC.can('people.edit')) {
      h += '<div class="section-title">Needs attention</div><div class="issues-box">' + p.issues.map(function (i) {
        return '<span class="badge ' + (i === 'unverified' ? 'outline' : 'warn') + '">' + esc(S.issueLabels[i] || i) + '</span>';
      }).join('') + '</div>';
    }
    if (DC.can('people.private')) {
      h += '<div class="section-title">Administrators only</div><dl class="dl">' +
        '<dt>HR ID</dt><dd>' + (p.hr_id ? esc(p.hr_id) : '<span class="muted">—</span>') + '</dd>' +
        '<dt>Source</dt><dd>' + esc(p.source || '—') + '</dd>' +
        '<dt>Verified</dt><dd>' + (p.verified_at ? esc(DC.date.stamp(p.verified_at, S.tz)) : 'Not yet') + ' <button type="button" class="link-btn js-verify" data-v="' + (p.verified_at ? 0 : 1) + '">' + (p.verified_at ? 'Remove' : 'Mark as verified') + '</button></dd>' +
        '</dl>' + (p.notes ? '<div class="note-box">' + esc(p.notes) + '</div>' : '') +
        (DC.can('audit.view') ? '<p><button type="button" class="link-btn js-history">View change history</button></p>' : '');
    }
    $box.html(h);
    var show = function (person) { renderProfile($box.off(), person); DC.peopleChanged(); };
    $box.on('click', '[data-person]', function () { DC.openPerson(+$(this).data('person')); });
    $box.on('click', '.js-leave', function () { leaveDialog(p, show); });
    $box.on('click', '.js-stay', function () { stayDialog(p, show); });
    $box.on('click', '.js-separation', function () { separationDialog(p, show); });
    $box.on('click', '.js-doc-add', function () { documentDialog(p, show); });
    $box.on('click', '.js-doc-delete', function () {
      var doc = DC.byId(p.documents, $(this).data('id'));
      DC.confirm({ title: 'Remove this document?', message: '“' + doc.title + '” will be erased from ' + p.name + '’s record. This can’t be undone.', ok: 'Remove', danger: true }).then(function (ok) {
        if (ok) DC.post('documents.delete', { id: doc.id }).then(function (r) { DC.toast('Removed.'); show(r.person); }).catch(DC.fail);
      });
    });
    $box.find('.js-edit').on('click', function () { DC.editPerson(p.id, function () { DC.openPerson(p.id); }); });
    $box.find('.js-verify').on('click', function () {
      DC.post('people.verify', { id: p.id, verified: $(this).data('v') === 1 }).then(function (r) { renderProfile($box.off(), r.person); DC.toast('Saved.'); DC.peopleChanged(); }).catch(DC.fail);
    });
    $box.find('.js-history').on('click', function () { historyDialog(p); });
  }

  function miniPerson(r) {
    return '<button type="button" class="mini-person" data-person="' + r.id + '"><span class="avatar sm" style="--c:#2B4F86">' + esc(initials(r.name)) + '</span><span><strong>' + esc(r.name) + '</strong><span>' +
      esc([r.job_title, r.joint ? 'reports jointly' : null].filter(Boolean).join(' · ')) + '</span></span></button>';
  }
  function initials(name) { var p = String(name).split(' '); return ((p[0] || '')[0] || '') + ((p[1] || '')[0] || ''); }

  // ------------------------------------------------------------------ leaving, coming back and employment records

  /** When someone leaves or left, and the buttons to change it. */
  function leavingSection(p, past) {
    var h = '<div class="section-title">' + (past ? 'Left the company' : 'Leaving') + '</div><dl class="dl">';
    h += '<dt>Last day</dt><dd>' + (p.term_date ? esc(DC.date.full(p.term_date)) : TO_CONFIRM + '<span class="sub">Nobody has recorded it yet.</span>') +
      (past ? '' : '<span class="sub">Moves to Past employees on ' + esc(DC.date.full(DC.date.addDays(p.term_date, 1))) + '</span>') + '</dd>';
    if (p.separation) {
      h += '<dt>Separation type</dt><dd>' + (p.separation.type_label ? esc(p.separation.type_label) : TO_CONFIRM) + '</dd>';
      if (p.separation.notes) h += '<dt>Notes</dt><dd style="white-space:pre-wrap">' + esc(p.separation.notes) + '</dd>';
    }
    h += '</dl>';
    var actions = '';
    if (DC.can('separations.edit')) actions += '<button type="button" class="btn btn-sm btn-ghost js-separation">' + DC.icon('edit') + 'Separation record</button>';
    else if (DC.can('people.edit')) actions += '<button type="button" class="btn btn-sm btn-ghost js-leave">' + DC.icon('edit') + (p.term_date ? 'Change last day' : 'Add last day') + '</button>';
    if (DC.can('people.edit')) actions += '<button type="button" class="btn btn-sm btn-ghost js-stay">' + (past ? 'Back on the team' : 'They’re staying') + '</button>';
    return h + (actions ? '<div class="btn-row">' + actions + '</div>' : '');
  }

  /** Earlier employment (rehires), and documents for people with that access. */
  function recordsSections(p, past) {
    var h = '';
    if (p.earlier_periods && p.earlier_periods.length) {
      h += '<div class="section-title">Earlier employment</div>' + p.earlier_periods.map(function (e) {
        var when = (e.start_date ? DC.date.full(e.start_date) : 'Start not recorded') + ' – ' + (e.last_day ? DC.date.full(e.last_day) : 'last day not recorded');
        var where = [e.entity_name, e.department_name, e.property_name].filter(Boolean).join(' · ');
        return '<div class="period">' + (e.was_mistake
          ? '<strong>Corrected on ' + esc(DC.date.full(e.returned_on)) + '</strong><span>They were marked as having left, but never did. What was written is kept here.</span>'
          : '<strong>' + esc(when) + '</strong><span>' + esc(e.job_title || 'No title recorded') + '</span>' +
            (where ? '<span class="muted">' + esc(where) + '</span>' : '') +
            (e.supervisor_name ? '<span class="muted">Reported to ' + esc(e.supervisor_name) + '</span>' : '')) +
          (e.type_label ? '<span class="muted">Separation: ' + esc(e.type_label) + '</span>' : '') +
          (e.notes ? '<span class="muted" style="white-space:pre-wrap">' + esc(e.notes) + '</span>' : '') + '</div>';
      }).join('');
    }
    if (p.documents) {
      h += '<div class="section-title">' + DC.icon('lock') + 'Documents</div>';
      h += p.documents.length ? '<div class="doc-list">' + p.documents.map(function (d) {
        return '<div class="doc-row">' + DC.icon('file') + '<span><a href="' + esc(d.url) + '">' + esc(d.title) + '</a><span class="sub">' +
          esc([d.file_name, size(d.size), 'added ' + DC.date.stamp(d.created_at, S.tz) + (d.uploaded_by ? ' by ' + d.uploaded_by : '')].join(' · ')) + '</span></span>' +
          (DC.can('separations.edit') ? '<button type="button" class="icon-btn js-doc-delete" data-id="' + d.id + '" aria-label="Remove ' + esc(d.title) + '">' + DC.icon('x') + '</button>' : '') + '</div>';
      }).join('') + '</div>' : '<p class="small muted" style="margin:0 0 10px">None yet.</p>';
      if (DC.can('separations.edit')) h += '<div class="btn-row"><button type="button" class="btn btn-sm btn-ghost js-doc-add">' + DC.icon('upload') + 'Add a document</button></div>';
    }
    return h;
  }
  function size(bytes) { return bytes < 1000000 ? Math.max(1, Math.round(bytes / 1000)) + ' KB' : (bytes / 1000000).toFixed(1) + ' MB'; }

  function separationFields(sep) {
    return '<fieldset class="group confidential"><legend>' + DC.icon('lock') + 'Confidential</legend>' +
      '<div class="field"><label>Separation type</label><select class="select" name="type">' +
        DC.options(Object.keys(S.separationTypes).map(function (k) { return { id: k, name: S.separationTypes[k] }; }), sep.type, 'To confirm') + '</select></div>' +
      '<div class="field"><label>Notes <span class="opt">(optional)</span></label><textarea class="textarea" name="notes" maxlength="6000" rows="4">' + esc(sep.notes || '') + '</textarea>' +
        '<div class="field-hint">Only people with access to separation records see the type, notes and documents.</div></div></fieldset>';
  }

  function saveDialog(title, eyebrow, $f, ok, save) {
    var $save = $('<button type="button" class="btn"></button>').text(ok);
    var $cancel = $('<button type="button" class="btn btn-ghost">Cancel</button>').on('click', function () { d.close(); });
    var d = DC.dialog({ title: title, eyebrow: eyebrow, body: $f, foot: [$cancel, $save] });
    $f.on('submit', function (e) { e.preventDefault(); $save.trigger('click'); });
    $save.on('click', function () {
      DC.formErrors($f, null);
      DC.busy($save, save(), 'Saving…').then(function (person) { if (person) d.close(); }).catch(function (err) { DC.formErrors($f, err); });
    });
    return d;
  }

  /** Someone is leaving, or has left. person: null to choose who. */
  function leaveDialog(p, onSaved) {
    if (p) return open(null);
    peopleOptions().then(open).catch(DC.fail);
    function open(people) {
      var past = p && p.status === 'terminated';
      var $f = $('<form novalidate>' +
        (people ? '<div class="field"><label>Who</label><select class="select" name="employee_id"><option value="">Choose…</option>' + people.map(function (o) { return '<option value="' + o.id + '">' + esc(o.name + (o.job_title ? ' — ' + o.job_title : '')) + '</option>'; }).join('') + '</select></div>' : '') +
        '<div class="field"><label>Last day</label><input class="input" type="date" name="last_day" value="' + esc((p && p.term_date) || '') + '" style="max-width:220px">' +
          '<div class="field-hint">They stay on the team through this day and move to Past employees the day after. A date that has passed moves them now.</div></div>' +
        (past ? '' : '<label class="check"><input type="checkbox" name="unknown"> <span>They’ve already left, but I don’t know the date. Move them now and mark the last day “to confirm”.</span></label>') +
        (DC.can('separations.edit') ? '<div style="height:14px"></div>' + separationFields((p && p.separation) || {}) : '') + '</form>');
      $f.on('change', '[name=unknown]', function () { $f.find('[name=last_day]').prop('disabled', this.checked).val(this.checked ? '' : (p && p.term_date) || ''); });
      saveDialog(p ? p.name + (past ? ': last day' : ' is leaving') : 'Someone is leaving', 'Nothing is deleted', $f, 'Save', function () {
        var id = p ? p.id : +$f.find('[name=employee_id]').val();
        var day = $f.find('[name=last_day]').val();
        var unknown = past || $f.find('[name=unknown]').is(':checked');
        if (!id) return Promise.reject({ message: 'Please choose who is leaving.', field: 'employee_id' });
        if (!day && !unknown) return Promise.reject({ message: 'Please enter their last day, or tick the box if nobody knows it yet.', field: 'last_day' });
        return DC.post('people.leave', { id: id, last_day: day }).then(function (r) {
          optionsCache = null;
          if (!DC.can('separations.edit')) return r;
          return DC.post('separations.save', { employee_id: id, type: $f.find('[name=type]').val(), notes: $f.find('[name=notes]').val() });
        }).then(function (r) {
          DC.toast(r.person.status === 'terminated' ? r.person.name + ' is now under Past employees.' : 'Saved. They move to Past employees after ' + DC.date.md(r.person.term_date) + '.');
          if (onSaved) onSaved(r.person);
          return r.person;
        });
      });
    }
  }

  /** The confidential record: type, notes and the last day. */
  function separationDialog(p, onSaved) {
    var $f = $('<form novalidate><div class="field"><label>Last day</label><input class="input" type="date" name="last_day" value="' + esc(p.term_date || '') + '" style="max-width:220px">' +
      (p.status === 'terminated' ? '<div class="field-hint">Leave it blank if nobody knows it yet; it stays flagged.</div>' : '') + '</div>' + separationFields(p.separation || {}) + '</form>');
    saveDialog('Separation record', p.name, $f, 'Save', function () {
      return DC.post('separations.save', { employee_id: p.id, last_day: $f.find('[name=last_day]').val(), type: $f.find('[name=type]').val(), notes: $f.find('[name=notes]').val() })
        .then(function (r) { DC.toast('Saved.'); optionsCache = null; if (onSaved) onSaved(r.person); return r.person; });
    });
  }

  /** Staying after all, back after a mistake, or rehired. */
  function stayDialog(p, onSaved) {
    var done = function (r) { DC.toast(p.name + ' is on the current team.'); optionsCache = null; if (onSaved) onSaved(r.person); return r.person; };
    if (p.status !== 'terminated') {
      DC.confirm({ title: p.name + ' is staying?', message: 'Their last day (' + DC.date.full(p.term_date) + ') will be removed.', ok: 'Remove the last day' }).then(function (ok) {
        if (ok) DC.post('people.stay', { id: p.id }).then(done).catch(DC.fail);
      });
      return;
    }
    var $f = $('<form novalidate><div class="checks">' +
      '<label class="check"><input type="radio" name="how" value="rehired" checked> <span><strong>They were rehired.</strong> The earlier employment stays in their history.</span></label>' +
      '<label class="check"><input type="radio" name="how" value="mistake"> <span><strong>They never left.</strong> The last day is removed.</span></label></div>' +
      '<div class="field js-date"><label>New start date</label><input class="input" type="date" name="hire_date" style="max-width:220px"></div></form>');
    $f.on('change', '[name=how]', function () { $f.find('.js-date').toggle(this.value === 'rehired'); });
    saveDialog('Back on the team', p.name, $f, 'Save', function () {
      var rehired = $f.find('[name=how]:checked').val() === 'rehired';
      var day = $f.find('[name=hire_date]').val();
      if (rehired && !day) return Promise.reject({ message: 'Please enter their new start date.', field: 'hire_date' });
      return DC.post('people.stay', rehired ? { id: p.id, hire_date: day } : { id: p.id }).then(done);
    });
  }

  function documentDialog(p, onSaved) {
    var $f = $('<form novalidate><div class="field"><label>File</label><input class="input" type="file" name="file">' +
      '<div class="field-hint">PDF, Word, Excel, image, email or text, up to ' + Math.floor(S.uploadMax / 1000000) + ' MB.</div></div>' +
      '<div class="field"><label>Name <span class="opt">(optional)</span></label><input class="input" name="title" maxlength="160" placeholder="Such as Separation letter"></div></form>');
    saveDialog('Add a document', p.name, $f, 'Upload', function () {
      var file = $f.find('[name=file]')[0].files[0];
      if (!file) return Promise.reject({ message: 'Please choose a file.', field: 'file' });
      if (S.uploadMax && file.size > S.uploadMax) return Promise.reject({ message: 'That file is too large (' + Math.floor(S.uploadMax / 1000000) + ' MB maximum).', field: 'file' });
      var fd = new FormData();
      fd.append('employee_id', p.id);
      fd.append('title', $f.find('[name=title]').val());
      fd.append('file', file);
      return DC.api('documents.upload', 'POST', fd, { timeout: 300000 }).then(function (r) { DC.toast('Document added.'); if (onSaved) onSaved(r.person); return r.person; });
    });
  }

  function historyDialog(p) {
    var d = DC.dialog({ title: 'Change history', eyebrow: p.name, wide: true, body: '<div class="empty"><span class="spinner"></span></div>' });
    DC.get('people.history', { id: p.id }).then(function (res) {
      if (!res.history.length) { d.$body.html('<div class="empty">No changes recorded.</div>'); return; }
      d.$body.html('<div class="list">' + res.history.map(function (h) {
        var det = '';
        if (h.details && typeof h.details === 'object' && !Array.isArray(h.details)) {
          det = Object.keys(h.details).map(function (k) {
            var c = h.details[k];
            if (!c || typeof c !== 'object') return '';
            return '<div><code>' + esc(k) + '</code> ' + (c.changed ? 'changed' : esc(c.from == null ? '—' : c.from) + ' → ' + esc(c.to == null ? '—' : c.to)) + '</div>';
          }).join('');
        }
        return '<div class="list-item" style="align-items:flex-start"><div class="li-body"><div style="font-weight:600;font-size:14px">' + esc(h.summary) + '</div>' +
          '<div class="li-sub">' + esc(DC.date.stamp(h.created_at, S.tz)) + ' · ' + esc(h.actor) + '</div>' + (det ? '<div class="audit-details">' + det + '</div>' : '') + '</div></div>';
      }).join('') + '</div>');
    }).catch(function (err) { d.$body.html('<div class="alert alert-error">' + esc(err.message) + '</div>'); });
  }

  // Views can refresh themselves when a record changes.
  var changeHandlers = [];
  DC.onPeopleChanged = function (fn) { changeHandlers = [fn]; };
  DC.peopleChanged = function () { changeHandlers.forEach(function (fn) { fn(); }); };

  // ------------------------------------------------------------------ edit form (administrators)

  var optionsCache = null;
  function peopleOptions() {
    if (optionsCache) return Promise.resolve(optionsCache);
    return DC.get('people.options').then(function (r) { optionsCache = r.people; setTimeout(function () { optionsCache = null; }, 30000); return r.people; });
  }

  /** Several people sharing one role: a list of pickers. opts: {label: ask for each person's part, add: button text} */
  DC.peoplePicker = function (selected, people, opts) {
    var $box = $('<div class="people-picker"><div class="js-rows"></div><button type="button" class="link-btn js-more">' + esc(opts.add) + '</button></div>');
    function row(o) {
      var known = !o.id || people.some(function (p) { return p.id === o.id; });
      $box.find('.js-rows').append('<div class="pp-row"><select class="select" aria-label="Person"><option value="">Choose…</option>' + (known ? '' : '<option value="' + o.id + '" selected>' + esc(o.name) + ' (not on the current team)</option>') +
        people.map(function (p) { return '<option value="' + p.id + '"' + (p.id === o.id ? ' selected' : '') + '>' + esc(p.name + (p.job_title ? ' — ' + p.job_title : '')) + '</option>'; }).join('') + '</select>' +
        (opts.label ? '<input class="input" maxlength="80" placeholder="' + esc(opts.label) + '" aria-label="' + esc(opts.label) + '" value="' + esc(o.label || '') + '">' : '') +
        '<button type="button" class="icon-btn js-less" aria-label="Remove">' + DC.icon('x') + '</button></div>');
    }
    (selected || []).forEach(row);
    $box.on('click', '.js-more', function () { row({}); $box.find('.pp-row').last().find('select').trigger('focus'); });
    $box.on('click', '.js-less', function () { $(this).closest('.pp-row').remove(); });
    $box.data('value', function () {
      return $box.find('.pp-row').map(function () { var id = +$(this).find('select').val(); return id ? { id: id, label: $(this).find('input').val() || '' } : null; }).get();
    });
    return $box;
  };

  DC.editPerson = function (id, onSaved) {
    Promise.all([id ? DC.get('people.get', { id: id }) : Promise.resolve({ person: null }), peopleOptions()]).then(function (res) {
      editDialog(res[0].person, res[1].filter(function (o) { return !id || o.id !== id; }), onSaved);
    }).catch(DC.fail);
  };

  function editDialog(p, people, onSaved) {
    p = p || { status: 'active', celebrate_birthday: true, celebrate_anniversary: true, birthday: { status: 'missing' }, additional_properties: [] };
    var L = S.lists;
    var bday = p.birthday || {};
    /** ref: who is chosen now. Someone who has left isn't in the list, but stays chosen, so saving never erases them. */
    var personOpts = function (ref, empty) {
      var gone = ref && ref.id && !people.some(function (o) { return o.id === ref.id; });
      return '<option value="">' + esc(empty) + '</option>' + (gone ? '<option value="' + ref.id + '" selected>' + esc(ref.name) + ' (past employee)</option>' : '') + people.map(function (o) {
        return '<option value="' + o.id + '"' + (ref && ref.id === o.id ? ' selected' : '') + '>' + esc(o.name + (o.job_title ? ' — ' + o.job_title : '') + (o.has_email ? '' : ' (no email)')) + '</option>';
      }).join('');
    };
    var monthOpts = '<option value="">Month</option>' + MONTHS.map(function (m, i) { return '<option value="' + (i + 1) + '"' + (bday.month === i + 1 ? ' selected' : '') + '>' + m + '</option>'; }).join('');
    var dayOpts = '<option value="">Day</option>';
    for (var dd = 1; dd <= 31; dd++) dayOpts += '<option value="' + dd + '"' + (bday.day === dd ? ' selected' : '') + '>' + dd + '</option>';
    var extra = (p.additional_properties || []).map(function (x) { return x.id; });
    var activeProps = L.properties.filter(function (x) { return x.is_active !== false || x.id === (p.property && p.property.id) || extra.indexOf(x.id) !== -1; });

    var $f = $('<form novalidate autocomplete="off">' +
      '<fieldset class="group"><legend>Name</legend><div class="row-3">' +
        '<div class="field"><label>First name (legal)</label><input class="input" name="first_name" value="' + esc(p.first_name || '') + '" maxlength="80"></div>' +
        '<div class="field"><label>Last name (legal)</label><input class="input" name="last_name" value="' + esc(p.last_name || '') + '" maxlength="120"></div>' +
        '<div class="field"><label>Goes by <span class="opt">(optional)</span></label><input class="input" name="preferred_name" value="' + esc(p.preferred_name || '') + '" maxlength="80"></div>' +
      '</div></fieldset>' +
      '<fieldset class="group"><legend>Work</legend><div class="row">' +
        '<div class="field"><label>Job title</label><input class="input" name="job_title" value="' + esc(p.job_title || '') + '" maxlength="160"></div>' +
        '<div class="field"><label>Work email</label><input class="input" type="email" name="work_email" value="' + esc(p.work_email || '') + '" maxlength="190"></div>' +
        '<div class="field"><label>Employer (legal entity)</label><select class="select" name="entity_id">' + DC.options(L.entities.filter(function (x) { return !x.business_only || (p.entity && p.entity.id === x.id); }), p.entity && p.entity.id) + '</select></div>' +
        '<div class="field"><label>Department</label><select class="select" name="department_id">' + DC.options(L.departments, p.department && p.department.id) + '</select></div>' +
        '<div class="field"><label>Works at (property or office)</label><select class="select" name="property_id">' + DC.options(activeProps, p.property && p.property.id) + '</select></div>' +
        '<div class="field"><label>Company / brand</label><select class="select" name="brand_id">' + DC.options(L.brands, p.brand_id, 'From the legal entity') + '</select></div>' +
        '<div class="field"><label>Classification</label><select class="select" name="classification">' + DC.options(Object.keys(S.classifications).map(function (k) { return { id: k, name: S.classifications[k] }; }), p.classification) + '</select></div>' +
        '<div class="field"><label>Employee ID (HR) <span class="opt">(optional)</span></label><input class="input" name="hr_id" value="' + esc(p.hr_id || '') + '" maxlength="64"></div>' +
      '</div>' +
      '<div class="field"><span class="field-label">Also works at</span><div class="check-grid">' + activeProps.map(function (x) {
        return '<label class="check"><input type="checkbox" name="additional_property_ids" value="' + x.id + '"' + (extra.indexOf(x.id) !== -1 ? ' checked' : '') + '> ' + esc(x.name) + '</label>';
      }).join('') + '</div></div></fieldset>' +
      '<fieldset class="group"><legend>Reporting</legend><div class="row">' +
        '<div class="field"><label>Supervisor</label><select class="select" name="supervisor_id">' + personOpts(p.supervisor, 'No supervisor') + '</select></div>' +
        '<div class="field"><label>Dotted-line manager <span class="opt">(optional)</span></label><select class="select" name="dotted_line_id">' + personOpts(p.dotted_line, 'None') + '</select></div>' +
      '</div><div class="field"><span class="field-label">Also reports to <span class="opt">(as equals)</span></span><div class="js-co"></div>' +
        '<div class="field-hint">For joint leadership: they share the supervisor’s role, and see and look after this person the same way.</div></div>' +
      '<div class="field"><label>Placement to confirm <span class="opt">(optional)</span></label><input class="input" name="placement_note" value="' + esc(p.placement_note || '') + '" maxlength="255" placeholder="What’s unclear, such as who they report to">' +
        '<div class="field-hint">Flags the record until you clear this.</div></div>' +
      '<div class="field"><label>Celebration owner</label><select class="select" name="celebration_owner_id">' + personOpts(p.celebration_owner, 'Automatic (supervisor, then property manager)') + '</select>' +
        '<div class="field-hint">' + (p.owner ? (p.owner.id ? 'Currently: ' + esc(p.owner.name) + ' (' + esc(p.owner.label) + ').' : 'Currently nobody: ' + esc(p.owner.note || '') + '.') : 'Who gets the reminder emails for this person.') + '</div></div></fieldset>' +
      '<fieldset class="group"><legend>Dates</legend><div class="row-3">' +
        '<div class="field"><label>Hire date (most recent)</label><input class="input" type="date" name="hire_date" value="' + esc(p.hire_date || '') + '"></div>' +
        '<div class="field"><label>Original hire date <span class="opt">(if rehired)</span></label><input class="input" type="date" name="original_hire_date" value="' + esc(p.original_hire_date || '') + '"></div>' +
        '<div class="field"><label>Status</label><select class="select" name="status">' + DC.options(Object.keys(S.statuses).map(function (k) { return { id: k, name: S.statuses[k] }; }), p.status, false) + '</select></div>' +
      '</div><div class="row-3">' +
        '<div class="field"><label>Birthday</label><select class="select" name="birth_month">' + monthOpts + '</select></div>' +
        '<div class="field"><label>&nbsp;</label><select class="select" name="birth_day" aria-label="Birthday day">' + dayOpts + '</select></div>' +
        (S.storeBirthYear ? '<div class="field"><label>Birth year <span class="opt">(admins only)</span></label><input class="input" name="birth_year" inputmode="numeric" maxlength="4" value="' + esc(p.birth_year || '') + '"></div>'
          : '<div class="field"><label>Last day <span class="opt">(if leaving)</span></label><input class="input" type="date" name="term_date" value="' + esc(p.term_date || '') + '"></div>') +
      '</div>' + (S.storeBirthYear ? '<div class="row-3"><div class="field"><label>Last day <span class="opt">(if leaving)</span></label><input class="input" type="date" name="term_date" value="' + esc(p.term_date || '') + '"></div></div>' : '') +
      '<div class="checks">' +
        '<label class="check"><input type="checkbox" name="birthday_review"' + (bday.status === 'needs_review' ? ' checked' : '') + '> <span><strong>Birthday needs review</strong> (not celebrated until confirmed)</span></label>' +
        '<label class="check"><input type="checkbox" name="celebrate_birthday"' + (p.celebrate_birthday !== false ? ' checked' : '') + '> Celebrate their birthday</label>' +
        '<label class="check"><input type="checkbox" name="celebrate_anniversary"' + (p.celebrate_anniversary !== false ? ' checked' : '') + '> Celebrate their work anniversary</label>' +
      '</div></fieldset>' +
      (p.id ? '<fieldset class="group"><legend>Photo</legend><div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">' + DC.avatar(p, 'lg') +
        '<label class="btn btn-sm btn-ghost">' + DC.icon('camera') + 'Upload approved photo<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" hidden></label>' +
        (p.photo ? '<button type="button" class="btn btn-sm btn-danger-ghost js-photo-remove">Remove</button>' : '') +
        '<div class="field-hint" style="flex-basis:100%">Only upload photos the person has approved. Photos are visible only to signed-in staff.</div></div></fieldset>' : '') +
      '<fieldset class="group"><legend>Internal notes</legend><div class="field"><textarea class="textarea" name="notes" maxlength="4000" placeholder="Visible to system administrators only">' + esc(p.notes || '') + '</textarea></div>' +
        '<label class="check"><input type="checkbox" name="verified"' + (p.verified_at ? ' checked' : '') + '> <span><strong>Verified against HR records.</strong> Imports won’t change a verified record without your approval.</span></label></fieldset>' +
      '</form>');

    var $co = DC.peoplePicker(p.co_managers, people, { add: 'Add a person' }).appendTo($f.find('.js-co'));

    var $save = $('<button type="button" class="btn">' + (p.id ? 'Save changes' : 'Add person') + '</button>');
    var $cancel = $('<button type="button" class="btn btn-ghost">Cancel</button>');
    var foot = [];
    if (p.id && p.status !== 'terminated') foot.push($('<button type="button" class="btn btn-danger-ghost">Delete</button>').on('click', function () { deletePerson(p, d, onSaved); }), $('<span class="spacer"></span>'));
    foot.push($cancel, $save);
    var d = DC.dialog({ title: p.id ? 'Edit ' + p.name : 'Add a person', eyebrow: p.code || 'New record', xwide: true, body: $f, foot: foot });
    $cancel.on('click', function () { d.close(); });

    $f.find('[name=photo]').on('change', function () {
      var file = this.files[0];
      if (!file) return;
      var fd = new FormData();
      fd.append('id', p.id);
      fd.append('photo', file);
      DC.toast('Uploading photo…');
      DC.api('people.photo', 'POST', fd).then(function () { DC.toast('Photo saved.'); d.close(); DC.peopleChanged(); if (onSaved) onSaved(); }).catch(DC.fail);
    });
    $f.find('.js-photo-remove').on('click', function () {
      DC.post('people.photo_remove', { id: p.id }).then(function () { DC.toast('Photo removed.'); d.close(); DC.peopleChanged(); if (onSaved) onSaved(); }).catch(DC.fail);
    });

    $save.on('click', function () {
      var v = function (n) { return $f.find('[name=' + n + ']').val(); };
      var data = {
        first_name: v('first_name'), last_name: v('last_name'), preferred_name: v('preferred_name'), job_title: v('job_title'), work_email: v('work_email'),
        department_id: v('department_id'), property_id: v('property_id'), entity_id: v('entity_id'), brand_id: v('brand_id'), classification: v('classification'),
        hr_id: v('hr_id'), supervisor_id: v('supervisor_id'), dotted_line_id: v('dotted_line_id'), celebration_owner_id: v('celebration_owner_id'),
        hire_date: v('hire_date'), original_hire_date: v('original_hire_date'), term_date: v('term_date'), status: v('status'),
        birth_month: v('birth_month'), birth_day: v('birth_day'), birthday_status: $f.find('[name=birthday_review]').is(':checked') ? 'needs_review' : 'ok',
        celebrate_birthday: $f.find('[name=celebrate_birthday]').is(':checked'), celebrate_anniversary: $f.find('[name=celebrate_anniversary]').is(':checked'),
        notes: v('notes'), verified: $f.find('[name=verified]').is(':checked'),
        placement_note: v('placement_note'), co_manager_ids: $co.data('value')().map(function (x) { return x.id; }),
        additional_property_ids: $f.find('[name=additional_property_ids]:checked').map(function () { return +this.value; }).get()
      };
      if (S.storeBirthYear) data.birth_year = v('birth_year');
      if (p.id) data.id = p.id;
      DC.formErrors($f, null);
      DC.busy($save, DC.post('people.save', data), 'Saving…').then(function (r) {
        d.close();
        DC.toast(p.id ? 'Saved.' : 'Added ' + r.person.name + '.');
        optionsCache = null;
        DC.peopleChanged();
        if (onSaved) onSaved(r.person);
      }).catch(function (err) { DC.formErrors($f, err); });
    });
  }

  function deletePerson(p, d, onSaved) {
    DC.confirm({
      title: 'Delete ' + p.name + '?',
      message: 'Only delete a record added by mistake. When someone leaves, set their last day instead: they move to Past employees and their history is kept.',
      ok: 'Delete record', danger: true
    }).then(function (ok) {
      if (!ok) return;
      DC.post('people.delete', { id: p.id }).then(function () {
        d.close(); DC.closeDrawer(true); DC.toast('Deleted.'); optionsCache = null; DC.peopleChanged();
      }).catch(DC.fail);
    });
  }

  // ------------------------------------------------------------------ directory

  DC.views.people = function ($main, sub) {
    var state = $.extend({ entity_id: '', property_id: '', department_id: '', type: '', status: 'current', group: 'property' }, DC.store.get('dir', {}));
    state.q = '';
    if (['property', 'entity', 'none'].indexOf(state.group) === -1) state.group = 'property';
    if (['current', 'active', 'leave'].indexOf(state.status) === -1) state.status = 'current';
    if (sub[0] === 'placement' && DC.can('people.all')) { // from the dashboard: everyone whose placement is unclear
      state = { q: '', entity_id: '', property_id: '', department_id: '', type: '', status: 'placement', group: state.group };
    }
    var people = [];
    var $actions = DC.can('people.edit') ? $('<button class="btn btn-sm">' + DC.icon('plus') + 'Add person</button>').on('click', function () { DC.editPerson(null, function (np) { if (np) DC.openPerson(np.id); }); }) : null;
    $main.append(DC.pageHead('Directory', 'Everyone on the team' + (DC.can('people.all') ? '' : ' you look after'), $actions));
    var L = S.lists;
    var $filters = $('<div class="filters">' +
      '<input class="input search" type="search" placeholder="Search name, title or email" aria-label="Search">' +
      '<select class="select" name="entity_id" aria-label="Employer">' + DC.options(DC.employers(), state.entity_id, 'All employers') + '</select>' +
      '<select class="select" name="property_id" aria-label="Location">' + DC.options(L.properties, state.property_id, 'All locations') + '</select>' +
      '<select class="select" name="department_id" aria-label="Department">' + DC.options(L.departments, state.department_id, 'All departments') + '</select>' +
      '<select class="select" name="type" aria-label="Employees or contractors">' + DC.typeOptions(state.type) + '</select>' +
      (DC.can('people.all') ? '<select class="select" name="status" aria-label="Status"><option value="current">Active and on leave</option><option value="active">Active</option><option value="leave">On leave</option><option value="placement">Placement to confirm</option></select>' : '') +
      '<div class="seg" role="group" aria-label="Group by"><button type="button" data-group="property">By location</button><button type="button" data-group="entity">By employer</button><button type="button" data-group="none">A–Z</button></div>' +
      '<span class="count"></span></div>');
    var $list = $('<div></div>');
    $main.append($filters, $list);
    $filters.find('[name=status]').val(state.status);
    $filters.find('[data-group=' + state.group + ']').addClass('is-on');

    function load() {
      DC.loading($list);
      DC.get('people.list', { status: state.status === 'placement' ? 'current' : state.status }).then(function (r) { people = r.people; render(); }).catch(function (e) { DC.forbiddenOr($list, e); });
    }
    function matches(p) {
      if (!DC.matchesPerson(p, state) || (state.status === 'placement' && !p.placement_note)) return false;
      if (state.q) {
        var hay = (p.name + ' ' + p.first_name + ' ' + p.last_name + ' ' + (p.job_title || '') + ' ' + (p.work_email || '')).toLowerCase();
        return state.q.toLowerCase().split(/\s+/).every(function (w) { return hay.indexOf(w) !== -1; });
      }
      return true;
    }
    function card(p) {
      return '<button type="button" class="person-card" data-id="' + p.id + '">' + DC.avatar(p) + '<span class="pc-body"><span class="pc-name">' + esc(p.name) + '</span>' +
        '<span class="pc-title" style="display:block">' + esc(p.job_title || ' ') + '</span><span class="pc-meta">' + personMeta(p) +
        (p.is_contractor ? '<span class="badge outline">1099</span>' : '') + statusBadge(p) +
        (p.term_date ? '<span class="badge warn">Last day ' + esc(DC.date.md(p.term_date)) + '</span>' : '') +
        (p.placement_note ? '<span class="badge warn">Placement to confirm</span>' : '') + '</span></span></button>';
    }
    function render() {
      var list = people.filter(matches);
      $filters.find('.count').text(DC.plural(list.length, 'person', 'people'));
      if (!list.length) {
        $list.html('<div class="panel"><div class="empty"><strong>Nobody matches</strong>' + (people.length ? 'Try a different search or filter.' : (DC.can('import.run') ? '<a href="#/admin/import">Import the employee spreadsheet</a> to get started.' : 'No one is assigned to you yet.')) + '</div></div>');
        return;
      }
      var groups = {};
      var order = [];
      list.forEach(function (p) {
        var key = state.group === 'property' ? (p.property ? p.property.name : 'No location recorded') : (state.group === 'entity' ? (p.entity ? p.entity.name : 'No employer recorded') : '');
        if (!groups[key]) { groups[key] = []; order.push(key); }
        groups[key].push(p);
      });
      order.sort(function (a, b) { return (a.indexOf('No ') === 0) - (b.indexOf('No ') === 0) || a.localeCompare(b); });
      var h = '';
      order.forEach(function (k) {
        if (k) h += '<div class="group-head"><h2>' + esc(k) + '</h2><span class="n">' + DC.plural(groups[k].length, 'person', 'people') + '</span></div>';
        h += '<div class="people-grid">' + groups[k].map(card).join('') + '</div>';
      });
      $list.html(h);
    }
    function save() { DC.store.set('dir', { entity_id: state.entity_id, property_id: state.property_id, department_id: state.department_id, type: state.type, group: state.group, status: state.status }); }

    $filters.on('input', '.search', DC.debounce(function () { state.q = this.value.trim(); render(); }, 120));
    $filters.on('change', 'select', function () {
      state[this.name] = this.value; save();
      if (this.name === 'status') load(); else render();
    });
    $filters.on('click', '[data-group]', function () {
      state.group = $(this).data('group'); save();
      $filters.find('[data-group]').removeClass('is-on'); $(this).addClass('is-on'); render();
    });
    $list.on('click', '.person-card', function () { DC.openPerson(+$(this).data('id')); });
    DC.onPeopleChanged(load);
    load();
    if (sub[0] && /^\d+$/.test(sub[0])) DC.openPerson(+sub[0]);
  };

  // ------------------------------------------------------------------ past employees

  DC.views.past = function ($main) {
    var data = { past: [], leaving: [] };
    var state = { q: '', entity_id: '', property_id: '', type: '', confirm: '' };
    var priv = DC.can('separations.view');
    var L = S.lists;
    var $actions = DC.can('people.edit') ? $('<button class="btn btn-sm">' + DC.icon('out') + 'Someone is leaving</button>').on('click', function () { leaveDialog(null, function (np) { DC.peopleChanged(); DC.openPerson(np.id); }); }) : null;
    $main.append(DC.pageHead('Past employees', 'People who have left, kept with their employment history. Nobody is deleted.', $actions));
    var $soon = $('<div></div>').appendTo($main);
    var $filters = $('<div class="filters">' +
      '<input class="input search" type="search" placeholder="Search name or title" aria-label="Search">' +
      '<select class="select" name="entity_id" aria-label="Employer">' + DC.options(DC.employers(), '', 'All employers') + '</select>' +
      '<select class="select" name="property_id" aria-label="Location">' + DC.options(L.properties, '', 'All locations') + '</select>' +
      '<select class="select" name="type" aria-label="Employees or contractors">' + DC.typeOptions('') + '</select>' +
      '<select class="select" name="confirm" aria-label="To confirm"><option value="">All records</option><option value="1">Something to confirm</option></select>' +
      '<span class="count"></span></div>').appendTo($main);
    var $table = $('<div class="table-wrap"></div>').appendTo($main);
    $main.append('<p class="small muted" style="margin-top:14px">' + (priv
      ? 'Separation types, notes and documents are confidential: only people with access to separation records see them, and every document opened is logged.'
      : 'Separation types, notes and documents are confidential.' + (DC.can('users.manage') ? ' You can give yourself or others access under <a href="#/admin/users">Users &amp; access</a>.' : ' An administrator can give you access.')) + '</p>');

    function load() {
      DC.get('people.past').then(function (r) { data = r; render(); }).catch(function (e) { DC.forbiddenOr($table, e); });
    }
    function toConfirm(p) { return !p.term_date || (priv && !p.separation.type); }
    function render() {
      $soon.html(data.leaving.length ? '<div class="panel" style="margin-bottom:18px"><h2>Leaving soon</h2><div class="list">' + data.leaving.map(function (p) {
        var days = DC.date.diffDays(S.today, p.term_date);
        return '<div class="list-item clickable" data-id="' + p.id + '"><div class="li-date' + (days ? '' : ' today') + '"><div class="m">' + esc(DC.date.md(p.term_date).split(' ')[0]) + '</div><div class="d">' + (+p.term_date.slice(8)) + '</div></div>' +
          '<div class="li-body"><div class="li-main">' + esc(p.name) + '</div><div class="li-sub">' + esc([p.job_title, p.entity && p.entity.name, p.property && p.property.name].filter(Boolean).join(' · ')) + '</div></div>' +
          '<div class="li-side"><span class="badge warn">' + (days === 0 ? 'Last day is today' : (days === 1 ? 'Last day is tomorrow' : 'In ' + days + ' days')) + '</span></div></div>';
      }).join('') + '</div></div>' : '');
      var q = state.q.toLowerCase();
      var list = data.past.filter(function (p) {
        return DC.matchesPerson(p, state) && (!state.confirm || toConfirm(p)) && (!q || (p.name + ' ' + p.first_name + ' ' + p.last_name + ' ' + (p.job_title || '')).toLowerCase().indexOf(q) !== -1);
      });
      $filters.toggle(data.past.length > 0).find('.count').text(DC.plural(list.length, 'person', 'people'));
      if (!list.length) {
        $table.html('<div class="empty"><strong>' + (data.past.length ? 'Nobody matches' : 'Nobody yet') + '</strong>' + (data.past.length ? 'Try a different search or filter.' : 'When someone’s last day has passed, they appear here.') + '</div>');
        return;
      }
      $table.html('<table class="table"><thead><tr><th>Name and previous title</th><th class="hide-sm">Division</th><th class="hide-sm">Location</th><th class="hide-sm">Started</th><th>Last day</th>' +
        (priv ? '<th>Separation</th><th class="num">Documents</th>' : '') + '</tr></thead><tbody>' + list.map(function (p) {
        return '<tr class="clickable" data-id="' + p.id + '"><td><div class="person-cell">' + DC.avatar(p, 'sm') + '<div><strong>' + esc(p.name) + '</strong><span class="sub">' + esc(p.job_title || 'No title recorded') + '</span>' +
            (p.has_account ? '<div><a class="badge danger" href="#/admin/users">Can still sign in</a></div>' : '') + '</div></div></td>' +
          '<td class="hide-sm col-w">' + (p.is_contractor ? '1099 contractor' : (p.entity ? esc(p.entity.name) : NONE)) + (p.department ? '<div class="sub">' + esc(p.department.name) + '</div>' : '') + '</td>' +
          '<td class="hide-sm">' + (p.property ? esc(p.property.name) : NONE) + '</td>' +
          '<td class="hide-sm nowrap">' + (p.hire_date ? esc(DC.date.full(p.hire_date)) + (p.original_hire_date ? '<div class="sub">First hired ' + esc(DC.date.full(p.original_hire_date)) + '</div>' : '') : NONE) + '</td>' +
          '<td class="nowrap">' + (p.term_date ? esc(DC.date.full(p.term_date)) : TO_CONFIRM) + '</td>' +
          (priv ? '<td>' + (p.separation.type_label ? esc(p.separation.type_label) : TO_CONFIRM) + '</td><td class="num">' + (p.documents || NONE) + '</td>' : '') + '</tr>';
      }).join('') + '</tbody></table>');
    }
    $filters.on('input', '.search', DC.debounce(function () { state.q = this.value.trim(); render(); }, 120));
    $filters.on('change', 'select', function () { state[this.name] = this.value; render(); });
    $table.on('click', 'a', function (e) { e.stopPropagation(); });
    $table.add($soon).on('click', '.clickable', function () { DC.openPerson(+$(this).data('id')); });
    DC.onPeopleChanged(load);
    DC.loading($table);
    load();
  };

  // ------------------------------------------------------------------ people records (administrators)

  DC.views['admin/people'] = function ($main, sub) {
    var state = { q: '', issue: sub[0] === 'issue' ? (sub[1] || '') : '', entity_id: '', property_id: '', type: '', status: 'current' };
    // Only past employees can be missing their last day.
    if (state.issue === 'last_day_missing') state.status = 'terminated';
    var people = [];
    var $actions = $('<a class="btn btn-sm btn-ghost" href="#/admin/import">' + DC.icon('upload') + 'Import</a>').add(
      $('<button class="btn btn-sm">' + DC.icon('plus') + 'Add person</button>').on('click', function () { DC.editPerson(null); }));
    $main.append(DC.pageHead('People records', 'Maintain records, fix data issues and confirm details against HR.', $actions));
    var issueOpts = '<option value="">All records</option>' + Object.keys(S.issueLabels).map(function (k) { return '<option value="' + k + '">' + esc(S.issueLabels[k]) + '</option>'; }).join('');
    var $filters = $('<div class="filters">' +
      '<input class="input search" type="search" placeholder="Search" aria-label="Search">' +
      '<select class="select" name="issue" aria-label="Data issue">' + issueOpts + '</select>' +
      '<select class="select" name="entity_id" aria-label="Employer">' + DC.options(DC.employers(), '', 'All employers') + '</select>' +
      '<select class="select" name="property_id" aria-label="Location">' + DC.options(S.lists.properties, '', 'All locations') + '</select>' +
      '<select class="select" name="type" aria-label="Employees or contractors">' + DC.typeOptions('') + '</select>' +
      '<select class="select" name="status" aria-label="Status"><option value="current">Current team</option><option value="active">Active</option><option value="leave">On leave</option><option value="terminated">Past employees</option><option value="all">Everyone</option></select>' +
      '<span class="count"></span></div>');
    $filters.find('[name=issue]').val(state.issue);
    $filters.find('[name=status]').val(state.status);
    var $table = $('<div class="table-wrap"></div>');
    $main.append($filters, $table);

    function load() {
      DC.loading($table);
      DC.get('people.list', { status: state.status }).then(function (r) { people = r.people; render(); }).catch(function (e) { DC.forbiddenOr($table, e); });
    }
    function render() {
      var q = state.q.toLowerCase();
      var list = people.filter(function (p) {
        if (state.issue && (p.issues || []).indexOf(state.issue) === -1) return false;
        if (!DC.matchesPerson(p, state)) return false;
        if (q && (p.name + ' ' + p.last_name + ' ' + p.code + ' ' + (p.job_title || '') + ' ' + (p.work_email || '')).toLowerCase().indexOf(q) === -1) return false;
        return true;
      });
      $filters.find('.count').text(DC.plural(list.length, 'record'));
      if (!list.length) { $table.html('<div class="empty"><strong>No records</strong>' + (people.length ? 'Nothing matches these filters.' : '<a href="#/admin/import">Import the employee spreadsheet</a> or add people one at a time.') + '</div>'); return; }
      var h = '<table class="table"><thead><tr><th>Person</th><th class="hide-sm">Location and employer</th><th class="hide-sm">Reports to</th><th>Celebrated by</th><th>Birthday</th><th class="hide-sm">Hire date</th><th>Needs</th><th></th></tr></thead><tbody>';
      list.forEach(function (p) {
        var flags = (p.issues || []).filter(function (i) { return i !== 'unverified'; });
        h += '<tr class="clickable' + (p.status === 'terminated' ? ' is-off' : '') + '" data-id="' + p.id + '">' +
          '<td><div class="person-cell">' + DC.avatar(p, 'sm') + '<div><strong>' + esc(p.name) + '</strong><span class="sub">' + esc(p.job_title || p.code) + '</span></div></div></td>' +
          '<td class="hide-sm col-w">' + (p.property ? esc(p.property.name) : '<span class="muted">—</span>') + (p.entity ? '<div class="sub">' + esc(p.entity.name) + '</div>' : '') + '</td>' +
          '<td class="hide-sm">' + (managersOf(p).map(function (m) { return esc(m.name); }).join('<br>') || NONE) + '</td>' +
          '<td class="col-w">' + (p.owner && p.owner.id ? esc(p.owner.name) + '<div class="sub">' + esc(p.owner.label) + '</div>' : (p.status === 'active' ? '<span class="badge danger">None</span>' : '<span class="muted">—</span>')) + '</td>' +
          '<td class="nowrap">' + birthdayLabel(p) + '</td>' +
          '<td class="hide-sm nowrap">' + hireLabel(p) + '</td>' +
          '<td>' + (flags.length ? flags.map(function (i) { return '<span class="badge warn" style="margin:0 4px 4px 0">' + esc(S.issueLabels[i]) + '</span>'; }).join('') : (p.verified_at ? '<span class="badge ok">Verified</span>' : '<span class="muted small">—</span>')) + '</td>' +
          '<td><button type="button" class="icon-btn js-edit" aria-label="Edit ' + esc(p.name) + '">' + DC.icon('edit') + '</button></td></tr>';
      });
      $table.html(h + '</tbody></table>');
    }
    $filters.on('input', '.search', DC.debounce(function () { state.q = this.value.trim(); render(); }, 120));
    $filters.on('change', 'select', function () {
      state[this.name] = this.value;
      var status = state.status;
      if (this.name === 'issue') {
        history.replaceState(null, '', '#/admin/people' + (this.value ? '/issue/' + this.value : ''));
        if (this.value === 'last_day_missing') status = 'terminated';
        else if (this.value && status === 'terminated') status = 'current';
      }
      if (this.name === 'status' || status !== state.status) { state.status = status; $filters.find('[name=status]').val(status); load(); } else render();
    });
    $table.on('click', '.js-edit', function (e) { e.stopPropagation(); DC.editPerson(+$(this).closest('tr').data('id')); });
    $table.on('click', 'tr.clickable', function () { DC.openPerson(+$(this).data('id')); });
    DC.onPeopleChanged(load);
    load();
  };
})(jQuery, window.DC);
