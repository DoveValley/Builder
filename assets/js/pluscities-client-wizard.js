/**
 * assets/js/pluscities-client-wizard.js — the New Client Wizard's client-side
 * logic from admin/pluscities_clients.php. Extracted 2026-12-23 so the
 * browser actually caches it across repeat visits to this screen instead of
 * re-parsing ~500 lines of inline <script> on every single page load.
 *
 * Depends on a global `pcCityTiersByNiche`, set by a tiny inline <script> in
 * the PHP file right before this one loads — the one piece of
 * server-rendered data this wizard needs; everything else here is pure
 * client-side logic with no server interpolation.
 */
(function() {
    var form = document.getElementById('pc-new-client-form');
    var nicheSelect = document.querySelector('select[name="niche_id"]');
    var nicheGroups = document.querySelectorAll('.pc-niche-topics');
    var bulkServiceGroups = document.querySelectorAll('.pc-niche-bulk-services');

    function enforceMax(selector, max) {
        var boxes = Array.prototype.slice.call(document.querySelectorAll(selector));
        var checkedCount = boxes.filter(function(b) { return b.checked; }).length;
        boxes.forEach(function(b) { if (!b.checked) b.disabled = (checkedCount >= max); });
    }
    function refreshCityEnforcement() {
        var activeNiche = nicheSelect.value;
        var visibleBoxes = document.querySelectorAll('.pc-city-cb[data-niche="' + activeNiche + '"]');
        var max = Math.min(6, visibleBoxes.length);
        enforceMax('.pc-city-cb[data-niche="' + activeNiche + '"]', max);
    }
    function refreshServiceEnforcement() {
        var activeNiche = nicheSelect.value;
        var visibleBoxes = document.querySelectorAll('.pc-service-cb[data-niche="' + activeNiche + '"]');
        var max = Math.min(4, visibleBoxes.length);
        enforceMax('.pc-service-cb[data-niche="' + activeNiche + '"]', max);
    }
    function onNicheChange() {
        var activeNiche = nicheSelect.value;
        // Reset every box first, not just the ones being hidden —
        // switching niches must never let a different niche's stale
        // picks ride along in the submission (a real bug caught before
        // shipping: hiding a group doesn't uncheck its boxes on its own,
        // and some block slugs exist in more than one niche's pool, so a
        // stray checked box could silently survive the whitelist
        // filter). Service pool joined this same per-niche scoping
        // 2026-11-26 once it became family-customizable.
        //
        // The newly-active niche's own boxes reset to b.defaultChecked
        // (the server-rendered `checked` attribute — happy-path picks
        // render pre-checked, 2026-11-26), not to false — otherwise
        // every niche would always start from a blank picker and this
        // whole feature would silently do nothing in this wizard.
        // .defaultChecked reflects the original markup and never
        // changes once JS starts toggling .checked, so this is safe to
        // call repeatedly as the niche selection changes back and forth.
        document.querySelectorAll('.pc-city-cb, .pc-service-cb').forEach(function(b) {
            b.disabled = false;
            b.checked = (b.getAttribute('data-niche') === activeNiche) ? b.defaultChecked : false;
        });
        nicheGroups.forEach(function(g) {
            g.style.display = (g.getAttribute('data-niche') === activeNiche) ? 'block' : 'none';
        });
        // Service checkboxes don't need the defaultChecked/stale-pick
        // handling above (nothing pre-checks them; a happy-path concept
        // only applies to the block-topic pickers, not this layer) —
        // just show the right niche's list and clear the others so a
        // hidden niche's checked boxes can't silently ride along in
        // services[].
        document.querySelectorAll('.pc-bulk-service-cb').forEach(function(b) {
            if (b.getAttribute('data-niche') !== activeNiche) b.checked = false;
        });
        bulkServiceGroups.forEach(function(g) {
            g.style.display = (g.getAttribute('data-niche') === activeNiche) ? 'block' : 'none';
        });
        refreshCityEnforcement();
        refreshServiceEnforcement();
        syncSelectAll();
        updateCombo();
    }
    nicheSelect.addEventListener('change', onNicheChange);
    document.querySelectorAll('.pc-city-cb').forEach(function(b) { b.addEventListener('change', refreshCityEnforcement); });
    document.querySelectorAll('.pc-service-cb').forEach(function(b) { b.addEventListener('change', refreshServiceEnforcement); });
    document.querySelectorAll('.pc-bulk-service-cb').forEach(function(b) { b.addEventListener('change', updateCombo); });

    // "Select all" only ever acts on the currently active niche's visible
    // service checkboxes — a hidden niche's boxes staying unchecked is
    // the same "no stale picks ride along" rule onNicheChange() already
    // enforces above.
    var selectAllEl = document.getElementById('pc-service-select-all');
    function activeServiceBoxes() {
        return document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]');
    }
    function syncSelectAll() {
        var boxes = Array.prototype.slice.call(activeServiceBoxes());
        selectAllEl.checked = boxes.length > 0 && boxes.every(function(b) { return b.checked; });
    }
    selectAllEl.addEventListener('change', function() {
        activeServiceBoxes().forEach(function(b) { b.checked = selectAllEl.checked; });
        updateCombo();
    });
    document.querySelectorAll('.pc-bulk-service-cb').forEach(function(b) { b.addEventListener('change', syncSelectAll); });

    // No more "Single city"/"Multiple cities" mode to pick — one city
    // list, one service checklist. Whether this becomes one inline page
    // or a background bulk job is the save handler's call (based on the
    // real combo count), not something chosen here. The one thing that
    // DOES depend on the combo count client-side: the Block Topics
    // picker only makes sense (and only ever existed) for the exactly-
    // one-page case, so it shows/hides based on the live count below.
    var comboHintEl   = document.getElementById('pc-combo-hint');
    var blockPickerEl = document.getElementById('pc-block-picker');

    // Per-combo exclusion grid (step 6, docs/pluscities-block-library-
    // redesign.md) — keyed "cityId|serviceSlug", only ever holds combos a
    // human explicitly unchecked. Starts empty (today's full-cross-
    // product behavior, unchanged) and is pruned to the active niche's
    // currently-selected city/service pairs on every rebuild, same
    // "no stale pick rides along" discipline onNicheChange() already
    // applies to the block-topic pickers above.
    var excludedCombos = new Set();
    // Every combo this function has ever assigned a city-size-tier default
    // to, mapped to what that default actually was — a tier default is a
    // one-time starting point per combo, never recomputed on a later
    // rebuild, so it can't silently overwrite a combo a human already
    // toggled by hand. Also the baseline for the "manually changed from
    // the default" marker below. Same mechanism as admin/pluscities_page_
    // add.php's own tierDefaultExcluded.
    var tierDefaultExcluded = new Map();
    var gridWrapEl    = document.getElementById('pc-combo-grid-wrap');
    var gridTableEl   = document.getElementById('pc-combo-grid-table');
    var excludedField = document.getElementById('pc-excluded-combos');

    function comboKey(cityId, svcSlug) { return cityId + '|' + svcSlug; }
    function syncExcludedField() { excludedField.value = Array.from(excludedCombos).join('\n'); }
    function activeCheckedServices() {
        return Array.prototype.slice.call(document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]:checked'))
            .map(function(cb) { return { slug: cb.value, label: cb.dataset.label }; });
    }

    function rebuildComboGrid(isSinglePage) {
        var services = activeCheckedServices();
        var cities = selectedCities;
        var validKeys = new Set();
        cities.forEach(function(c) { services.forEach(function(s) { validKeys.add(comboKey(c.id, s.slug)); }); });

        var activeNicheId = nicheSelect.value;
        var allServiceSlugs = services.map(function(s) { return s.slug; });
        cities.forEach(function(c) {
            var defaultSlugs = pcCityTierDefaultServices(c.population, allServiceSlugs, activeNicheId);
            services.forEach(function(s) {
                var key = comboKey(c.id, s.slug);
                if (tierDefaultExcluded.has(key)) return;
                var isExcludedByDefault = defaultSlugs.indexOf(s.slug) === -1;
                tierDefaultExcluded.set(key, isExcludedByDefault);
                if (isExcludedByDefault) excludedCombos.add(key);
            });
        });
        Array.from(excludedCombos).forEach(function(k) { if (!validKeys.has(k)) excludedCombos.delete(k); });
        Array.from(tierDefaultExcluded.keys()).forEach(function(k) { if (!validKeys.has(k)) tierDefaultExcluded.delete(k); });

        if (isSinglePage || cities.length < 1 || services.length < 1 || cities.length * services.length <= 1) {
            gridWrapEl.style.display = 'none';
            gridTableEl.innerHTML = '';
            return;
        }
        gridWrapEl.style.display = 'block';
        var html = '<thead><tr><th></th>' + services.map(function(s) { return '<th>' + s.label.replace(/</g, '&lt;') + '</th>'; }).join('') + '</tr></thead><tbody>';
        cities.forEach(function(c) {
            var tierInfo = pcCityTierInfo(c.population, activeNicheId);
            var tierLabel = tierInfo ? ' <span class="pc-combo-tier">— ' + tierInfo.tier + ' (' + tierInfo.reason + ')</span>' : '';
            html += '<tr><td class="pc-combo-city">' + (c.city + ', ' + c.ss).replace(/</g, '&lt;') + tierLabel + '</td>';
            services.forEach(function(s) {
                var key = comboKey(c.id, s.slug);
                var checked = !excludedCombos.has(key);
                var defaultChecked = !tierDefaultExcluded.get(key);
                var overridden = checked !== defaultChecked;
                html += '<td' + (overridden ? ' class="pc-combo-overridden" title="Manually changed from the default"' : '') + '>'
                    + '<input type="checkbox" class="pc-combo-cb" data-key="' + key + '" ' + (checked ? 'checked' : '') + '></td>';
            });
            html += '</tr>';
        });
        html += '</tbody>';
        gridTableEl.innerHTML = html;
        gridTableEl.querySelectorAll('.pc-combo-cb').forEach(function(cb) {
            cb.addEventListener('change', function() {
                var key = cb.dataset.key;
                if (cb.checked) excludedCombos.delete(key); else excludedCombos.add(key);
                // Live-update the "manually changed" marker on this one cell —
                // no full rebuild needed, same comparison rebuildComboGrid()
                // itself does at render time.
                var cell = cb.closest('td');
                var overridden = cb.checked === tierDefaultExcluded.get(key);
                cell.classList.toggle('pc-combo-overridden', overridden);
                cell.title = overridden ? 'Manually changed from the default' : '';
                syncExcludedField();
                refreshComboCountText();
            });
        });
        syncExcludedField();
    }

    function refreshComboCountText(isSinglePage) {
        var serviceCount = document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]:checked').length;
        var cityCount = selectedCities.length;
        if (!cityCount || !serviceCount) {
            comboHintEl.textContent = '';
        } else if (isSinglePage) {
            comboHintEl.textContent = 'This creates 1 page — pick its blocks below if you want something other than the defaults.';
        } else {
            var raw = cityCount * serviceCount;
            var n = raw - excludedCombos.size;
            comboHintEl.textContent = 'This creates ' + n + ' page' + (n === 1 ? '' : 's')
                + (excludedCombos.size ? ' (' + raw + ' minus ' + excludedCombos.size + ' excluded combo' + (excludedCombos.size === 1 ? '' : 's') + ')' : ' (' + cityCount + ' cit' + (cityCount === 1 ? 'y' : 'ies') + ' × ' + serviceCount + ' service' + (serviceCount === 1 ? '' : 's') + ')')
                + ', each using its service\'s recommended default blocks — built as a background job with live progress.';
        }
    }

    function updateCombo() {
        var activeNiche = nicheSelect.value;
        var serviceCount = document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + activeNiche + '"]:checked').length;
        var cityCount = selectedCities.length;
        var isSinglePage = cityCount === 1 && serviceCount === 1;
        blockPickerEl.style.display = isSinglePage ? 'block' : 'none';
        rebuildComboGrid(isSinglePage);
        refreshComboCountText(isSinglePage);
    }

    // ---- City picker: search-and-add, or "find cities near an anchor" ----
    // Fills the hidden `cities` field the save handler reads — one list,
    // one or many, no separate "first city" field anymore. Reuses
    // admin/infra/lib/cities.php's real city-lookup functions via the 2
    // read-only GET actions on this page's own save handler
    // (pluscities_clients_save.php?action=search_cities / cities_near) —
    // the exact same functions the Sales tool's own picker already uses,
    // not a second implementation (see cities.php's docblock, 2026-11-28).
    var selectedCities = []; // [{id, city, ss}]
    var citiesField      = document.getElementById('pc-bulk-cities');
    var selectedCitiesEl = document.getElementById('pc-selected-cities');
    var noCitiesEl       = document.getElementById('pc-no-cities');
    var citySearchEl     = document.getElementById('pc-city-search');

    function syncHiddenFields() {
        citiesField.value = selectedCities.map(function(c) { return c.id; }).join('\n');
    }
    function renderSelected() {
        selectedCitiesEl.innerHTML = '';
        selectedCities.forEach(function(c) {
            var chip = document.createElement('span');
            chip.className = 'pc-selected-chip';
            chip.textContent = c.city + ', ' + c.ss + ' ';
            var rm = document.createElement('button');
            rm.type = 'button'; rm.textContent = '×'; rm.title = 'Remove';
            rm.addEventListener('click', function() { removeCity(c.id); });
            chip.appendChild(rm);
            selectedCitiesEl.appendChild(chip);
        });
        noCitiesEl.style.display = selectedCities.length ? 'none' : 'block';
        syncHiddenFields();
        updateCombo();
    }
    // Single source of truth for both "what's checked by default" and
    // "why, in plain words" — same split as admin/pluscities_page_add.php's
    // own pcCityTierInfo()/pcCityTierDefaultServices(), just keyed per
    // niche here since this screen can switch niches mid-form.
    function pcCityTierInfo(population, nicheId) {
        var tiers = pcCityTiersByNiche[nicheId];
        if (!tiers || (tiers.smallMax == null && tiers.largeMin == null)) return null;
        if (population == null) return { tier: 'Small', reason: 'no population on file' };
        if (tiers.smallMax != null && population <= tiers.smallMax) return { tier: 'Small', reason: 'pop. ' + population.toLocaleString() };
        if (tiers.largeMin != null && population >= tiers.largeMin) return { tier: 'Large', reason: 'pop. ' + population.toLocaleString() };
        return { tier: 'Medium', reason: 'pop. ' + population.toLocaleString() };
    }
    function pcCityTierDefaultServices(population, allSlugs, nicheId) {
        var info = pcCityTierInfo(population, nicheId);
        if (!info || info.tier === 'Large') return allSlugs;
        var tiers = pcCityTiersByNiche[nicheId];
        var picked = info.tier === 'Small' ? tiers.smallServices : tiers.mediumServices;
        return allSlugs.filter(function(s) { return picked.indexOf(s) !== -1; });
    }
    function addCity(c) {
        if (selectedCities.some(function(s) { return s.id === c.id; })) return;
        selectedCities.push({id: c.id, city: c.city, ss: c.ss, population: c.population != null ? Number(c.population) : null});
        renderSelected();
    }
    function removeCity(id) {
        selectedCities = selectedCities.filter(function(c) { return c.id !== id; });
        renderSelected();
    }

    function citySearchDropdown(inputEl, dropdownEl, onPick) {
        var timer = null;
        inputEl.addEventListener('input', function() {
            clearTimeout(timer);
            var q = inputEl.value.trim();
            if (q.length < 2) { dropdownEl.classList.remove('is-open'); dropdownEl.innerHTML = ''; return; }
            timer = setTimeout(function() {
                fetch('pluscities_clients_save.php?action=search_cities&q=' + encodeURIComponent(q) + '&limit=10')
                    .then(function(r) { return r.json(); })
                    .then(function(rows) {
                        dropdownEl.innerHTML = '';
                        if (!rows || !rows.length) { dropdownEl.classList.remove('is-open'); return; }
                        rows.forEach(function(row) {
                            var rowEl = document.createElement('div');
                            rowEl.className = 'pc-city-dropdown-row';
                            rowEl.innerHTML = row.city + ', ' + row.ss + ' <small>pop. ' + Number(row.population).toLocaleString() + '</small>';
                            rowEl.addEventListener('click', function() {
                                onPick(row);
                                dropdownEl.classList.remove('is-open');
                                dropdownEl.innerHTML = '';
                            });
                            dropdownEl.appendChild(rowEl);
                        });
                        dropdownEl.classList.add('is-open');
                    }).catch(function() {});
            }, 250);
        });
        document.addEventListener('click', function(e) {
            if (e.target !== inputEl) { dropdownEl.classList.remove('is-open'); }
        });
    }

    // Plain search-and-add — already know which city you want.
    citySearchDropdown(
        document.getElementById('pc-city-search'),
        document.getElementById('pc-city-search-results'),
        function(row) {
            addCity(row);
            document.getElementById('pc-city-search').value = '';
        }
    );

    // "Find cities near an anchor" — pick an anchor, see what's nearby, check some, add.
    var anchor = null; // {id, city, ss, lat, lng}
    var anchorFindBtn = document.getElementById('pc-anchor-find-btn');
    var anchorAddBtn  = document.getElementById('pc-anchor-add-btn');
    var anchorResults = document.getElementById('pc-anchor-results');
    citySearchDropdown(
        document.getElementById('pc-anchor-search'),
        document.getElementById('pc-anchor-search-results'),
        function(row) {
            anchor = row;
            document.getElementById('pc-anchor-search').value = '';
            document.getElementById('pc-anchor-selected').textContent = 'Anchor: ' + row.city + ', ' + row.ss;
            anchorFindBtn.disabled = false;
        }
    );
    anchorFindBtn.addEventListener('click', function() {
        if (!anchor) return;
        anchorFindBtn.disabled = true; anchorFindBtn.textContent = 'Finding…';
        fetch('pluscities_clients_save.php?action=cities_near&lat=' + encodeURIComponent(anchor.lat)
            + '&lng=' + encodeURIComponent(anchor.lng) + '&limit=50')
            .then(function(r) { return r.json(); })
            .then(function(rows) {
                anchorFindBtn.disabled = false; anchorFindBtn.textContent = 'Find nearby cities';
                var miles = parseFloat(document.getElementById('pc-anchor-radius').value) || 25;
                var within = (rows || []).filter(function(row) { return row.distance_km <= miles * 1.60934; });
                anchorResults.innerHTML = '';
                if (!within.length) {
                    anchorResults.innerHTML = '<p style="font-size:.82rem;color:var(--pc-muted,#52607a);">No cities found within ' + miles + ' miles.</p>';
                    anchorAddBtn.style.display = 'none';
                    return;
                }
                within.forEach(function(row) {
                    var label = document.createElement('label');
                    label.className = 'pc-near-row';
                    var alreadyIn = selectedCities.some(function(s) { return s.id === row.id; });
                    label.innerHTML = '<input type="checkbox" class="pc-near-cb" ' + (alreadyIn ? 'checked disabled' : '') + '> '
                        + row.city + ', ' + row.ss + ' <small>' + (Math.round(row.distance_km * 0.621371 * 10) / 10) + ' mi, pop. ' + Number(row.population).toLocaleString() + '</small>';
                    label.querySelector('input').dataset.cityJson = JSON.stringify(row);
                    anchorResults.appendChild(label);
                });
                anchorAddBtn.style.display = 'inline-block';
            }).catch(function() {
                anchorFindBtn.disabled = false; anchorFindBtn.textContent = 'Find nearby cities';
            });
    });
    anchorAddBtn.addEventListener('click', function() {
        anchorResults.querySelectorAll('.pc-near-cb:checked:not(:disabled)').forEach(function(cb) {
            addCity(JSON.parse(cb.dataset.cityJson));
        });
    });

    onNicheChange();

    // Step UI — purely client-side, one plain form submitted once (same
    // backend as before). No session state to go stale, no server round
    // trips between steps — just show/hide + native reportValidity() for
    // per-step gating, reusing the browser's own validation UI instead of
    // hand-rolled error messages.
    var panels = Array.prototype.slice.call(document.querySelectorAll('.pc-step-panel'));
    var pills  = Array.prototype.slice.call(document.querySelectorAll('.pc-step-pill'));
    var currentStep = 1;

    function escapeHtml(s) {
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }
    function showStep(n) {
        currentStep = n;
        panels.forEach(function(p) { p.classList.toggle('is-active', p.getAttribute('data-step-panel') === String(n)); });
        pills.forEach(function(p) {
            var s = parseInt(p.getAttribute('data-step-pill'), 10);
            p.classList.toggle('is-active', s === n);
            p.classList.toggle('is-done', s < n);
        });
        if (n === 4) buildReview();
        form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    function validateStep(n) {
        var panel = document.querySelector('.pc-step-panel[data-step-panel="' + n + '"]');
        var fields = Array.prototype.slice.call(panel.querySelectorAll('input, select'));
        for (var i = 0; i < fields.length; i++) {
            if (!fields[i].reportValidity()) return false;
        }
        // "At least one city picked" has no native HTML constraint either,
        // now that the cities list is a hidden field the picker fills in
        // (CSS-hidden textarea with no visible anchor for
        // reportValidity() to use) — same anchor-on-a-real-visible-field
        // pattern as the service checkbox check right below.
        if (n === 3) {
            var citySearchInput = document.getElementById('pc-city-search');
            citySearchInput.setCustomValidity(selectedCities.length ? '' : 'Pick at least one city.');
            if (!citySearchInput.reportValidity()) return false;
        }
        // "At least one service checked" has no native HTML constraint —
        // anchor a custom validity message on one real checkbox in the
        // active niche's group rather than a hand-rolled alert(), so this
        // still uses the browser's own validation UI like everything else.
        if (n === 3) {
            var activeNiche = nicheSelect.value;
            var checkedAny = document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + activeNiche + '"]:checked').length > 0;
            var anchor = document.querySelector('.pc-bulk-service-cb[data-niche="' + activeNiche + '"]');
            if (anchor) {
                anchor.setCustomValidity(checkedAny ? '' : 'Pick at least one service.');
                if (!anchor.reportValidity()) return false;
            }
        }
        return true;
    }
    function reviewRow(label, value) {
        return '<div class="pc-review-row"><span>' + escapeHtml(label) + '</span><span>' + escapeHtml(value || '—') + '</span></div>';
    }
    // Click-to-expand review row — the count alone ("Cities: 3") doesn't say
    // WHICH 3, so this lets you check before actually creating the client
    // without having to step back to step 3. Falls back to a plain row
    // (no expand arrow) when there's nothing to list yet.
    function reviewExpandableRow(label, items) {
        if (!items.length) return reviewRow(label, '0');
        return '<details class="pc-review-row pc-review-expandable">'
            + '<summary><span>' + escapeHtml(label) + '</span><span>' + items.length + ' &#8250;</span></summary>'
            + '<div class="pc-review-expand-list">' + items.map(function(i) { return '<div>' + escapeHtml(i) + '</div>'; }).join('') + '</div>'
            + '</details>';
    }
    function buildReview() {
        var cityLabels = selectedCities.map(function(c) { return c.city + ', ' + c.ss; });
        var checkedServiceLabels = Array.prototype.slice.call(
            document.querySelectorAll('.pc-bulk-service-cb[data-niche="' + nicheSelect.value + '"]:checked')
        ).map(function(cb) { return cb.dataset.label; });
        var isSinglePage = cityLabels.length === 1 && checkedServiceLabels.length === 1;

        var agencySelect = form.querySelector('[name="agency_id"]');
        var val = function(name) { var el = form.querySelector('[name="' + name + '"]'); return el ? el.value : ''; };

        var html = reviewRow('Business name', val('business_name'))
            + reviewRow('Domain', val('domain'))
            + reviewRow('Agency', agencySelect.options[agencySelect.selectedIndex] ? agencySelect.options[agencySelect.selectedIndex].text : '')
            + reviewRow('Niche', nicheSelect.options[nicheSelect.selectedIndex] ? nicheSelect.options[nicheSelect.selectedIndex].text : '');
        // Hub & Hours (step 2) and the radius/path settings at the top of
        // step 3 were missing from this review entirely until now — the
        // one screen meant to let someone catch a typo before an
        // irreversible Create Client action didn't show the fields most
        // likely to actually have one (a hand-typed address/phone).
        html += reviewRow('Hub address', val('hub_address'))
            + reviewRow('Hub phone', val('hub_phone'))
            + reviewRow('License', [val('license_trade'), val('license_number'), val('license_state')].filter(function(v) { return v; }).join(' / '))
            + reviewRow('Years in business', val('years_in_business'))
            + reviewRow('Hours', 'Mon-Fri ' + (val('hours_mon_fri') || '—') + ', Sat ' + (val('hours_sat') || '—') + ', Sun ' + (val('hours_sun') || '—'))
            + reviewRow('Drive time for new cities', val('first_city_drive_minutes') + ' min')
            + reviewRow('Default service radius', val('radius_minutes') + ' min')
            + reviewRow('URL base path', val('url_base_path'));
        html += reviewExpandableRow('Cities', cityLabels);
        html += reviewExpandableRow('Services', checkedServiceLabels);
        html += reviewRow('Pages to create', String(cityLabels.length * checkedServiceLabels.length - excludedCombos.size)
            + (excludedCombos.size ? ' (' + excludedCombos.size + ' combo' + (excludedCombos.size === 1 ? '' : 's') + ' excluded)' : ''));
        if (isSinglePage) {
            html += reviewRow('City topics picked', String(document.querySelectorAll('.pc-city-cb:checked').length));
            html += reviewRow('Service topics picked', String(document.querySelectorAll('.pc-service-cb:checked').length));
        }
        document.getElementById('pc-review-body').innerHTML = html;
    }
    document.querySelectorAll('[data-step-next]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            if (!validateStep(currentStep)) return;
            showStep(currentStep + 1);
        });
    });
    document.querySelectorAll('[data-step-back]').forEach(function(btn) {
        btn.addEventListener('click', function() { showStep(currentStep - 1); });
    });
})();
