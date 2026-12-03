/*
 * Cascading Philippine address selects: Region → Province → City/Municipality → Barangay.
 * Data: PSGC static API (https://psgc.gitlab.io/api/).
 *
 * Markup is rendered by renderPhAddressFields() in config/ph_address.php:
 *   <div data-ph-address>
 *     <select data-ph-level="region|province|city|barangay" name="*_code">…
 *     <input type="hidden" data-ph-name="region|province|city|barangay" name="*_name">
 *   </div>
 * Server-rendered selected options are treated as the initial selection.
 *
 * API: PhAddress.init(root?), PhAddress.setValue(root, {region_code, province_code, city_code,
 *      barangay_code, street_address, legacy, keepErrors}), PhAddress.reset(root)
 */
(function () {
    'use strict';

    var API = 'https://psgc.gitlab.io/api/';
    var NO_PROVINCE = 'none';
    var LEVELS = ['region', 'province', 'city', 'barangay'];
    var PLACEHOLDER = {
        region: 'Select region',
        province: 'Select province',
        city: 'Select city or municipality',
        barangay: 'Select barangay'
    };
    var LOAD_ERROR = "We couldn't load this list. Check your connection, then click the list to try again.";
    var memory = {};

    function slim(list) {
        return list.map(function (row) {
            var item = { code: String(row.code), name: String(row.name) };
            if (row.regionName && row.regionName !== row.name) item.regionName = String(row.regionName);
            if (row.provinceCode !== undefined) item.provinceCode = row.provinceCode || '';
            return item;
        });
    }

    function getList(path) {
        if (memory[path]) return memory[path];
        var key = 'smiski-psgc:' + path;
        try {
            var stored = window.sessionStorage.getItem(key);
            if (stored) {
                memory[path] = Promise.resolve(JSON.parse(stored));
                return memory[path];
            }
        } catch (e) { /* storage unavailable */ }

        memory[path] = fetch(API + path, { headers: { Accept: 'application/json' } })
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            })
            .then(function (data) {
                if (!Array.isArray(data)) throw new Error('Unexpected response');
                var list = slim(data);
                try { window.sessionStorage.setItem(key, JSON.stringify(list)); } catch (e) { /* quota */ }
                return list;
            });
        memory[path].catch(function () { delete memory[path]; });
        return memory[path];
    }

    function byName(a, b) {
        return a.name.localeCompare(b.name, 'en', { numeric: true, sensitivity: 'base' });
    }

    function fv() { return window.FormValidation || null; }

    function Widget(root) {
        this.root = root;
        this.select = {};
        this.nameInput = {};
        this.seq = { region: 0, province: 0, city: 0, barangay: 0 };
        this.retry = {};
        var self = this;
        LEVELS.forEach(function (level) {
            self.select[level] = root.querySelector('select[data-ph-level="' + level + '"]');
            self.nameInput[level] = root.querySelector('input[data-ph-name="' + level + '"]');
        });
        this.street = root.querySelector('[data-ph-street]');
        this.legacy = root.querySelector('[data-ph-legacy]');
        this.regionsReady = null;
        this.bind();
    }

    Widget.prototype.bind = function () {
        var self = this;
        LEVELS.forEach(function (level) {
            var sel = self.select[level];
            if (!sel) return;
            sel.addEventListener('change', function () { self.onChange(level, {}, true); });
            var retry = function () {
                if (self.retry[level]) {
                    var again = self.retry[level];
                    self.retry[level] = null;
                    again();
                }
            };
            sel.addEventListener('mousedown', retry);
            sel.addEventListener('focus', retry);
        });
        var form = this.root.closest('form');
        if (form) {
            form.addEventListener('reset', function () {
                setTimeout(function () { self.reset(); }, 0);
            });
        }
    };

    Widget.prototype.currentPreset = function () {
        var preset = {};
        var self = this;
        LEVELS.forEach(function (level) {
            var sel = self.select[level];
            preset[level] = sel ? sel.value : '';
        });
        return preset;
    };

    Widget.prototype.setName = function (level) {
        var sel = this.select[level];
        var input = this.nameInput[level];
        if (!input) return;
        var opt = sel && !sel.disabled && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
        input.value = opt && opt.value && opt.value !== NO_PROVINCE ? (opt.getAttribute('data-name') || '') : '';
    };

    Widget.prototype.setPlaceholder = function (level, text, disabled, userAction) {
        var sel = this.select[level];
        if (!sel) return;
        sel.innerHTML = '';
        sel.appendChild(new Option(text, ''));
        sel.value = '';
        sel.disabled = !!disabled;
        sel.removeAttribute('aria-busy');
        if (userAction && fv()) fv().clearError(sel);
        this.setName(level);
    };

    Widget.prototype.clearBelow = function (level, userAction) {
        var self = this;
        LEVELS.slice(LEVELS.indexOf(level) + 1).forEach(function (child) {
            self.seq[child]++;
            self.retry[child] = null;
            self.setPlaceholder(child, PLACEHOLDER[child], true, userAction);
        });
    };

    Widget.prototype.loading = function (level) {
        var sel = this.select[level];
        this.seq[level]++;
        this.retry[level] = null;
        sel.innerHTML = '';
        sel.appendChild(new Option('Loading…', ''));
        sel.disabled = true;
        sel.setAttribute('aria-busy', 'true');
        this.setName(level);
        return this.seq[level];
    };

    Widget.prototype.fill = function (level, items, selected, extra) {
        var sel = this.select[level];
        sel.innerHTML = '';
        sel.appendChild(new Option(PLACEHOLDER[level], ''));
        items.forEach(function (item) {
            var label = item.regionName ? item.name + ' (' + item.regionName + ')' : item.name;
            var opt = new Option(label, item.code);
            opt.setAttribute('data-name', item.name);
            sel.appendChild(opt);
        });
        if (extra) sel.appendChild(extra);
        sel.disabled = false;
        sel.removeAttribute('aria-busy');
        var found = selected && Array.prototype.some.call(sel.options, function (o) { return o.value === selected; });
        sel.value = found ? selected : '';
        this.setName(level);
        return found;
    };

    Widget.prototype.failed = function (level, again) {
        var sel = this.select[level];
        sel.innerHTML = '';
        sel.appendChild(new Option("Couldn't load. Click to retry", ''));
        sel.disabled = false;
        sel.removeAttribute('aria-busy');
        this.setName(level);
        this.retry[level] = again;
        if (fv()) fv().showError(sel, LOAD_ERROR);
    };

    Widget.prototype.loadRegions = function (preset) {
        var self = this;
        var seq = this.loading('region');
        this.regionsReady = getList('regions.json').then(function (regions) {
            if (seq !== self.seq.region) return;
            if (self.fill('region', regions, preset.region) && preset.region) {
                self.onChange('region', preset, false);
            } else {
                self.clearBelow('region', false);
            }
        }, function () {
            if (seq !== self.seq.region) return;
            self.failed('region', function () { self.loadRegions(preset); });
        });
        return this.regionsReady;
    };

    Widget.prototype.onChange = function (level, preset, userAction) {
        var self = this;
        var sel = this.select[level];
        this.setName(level);
        if (userAction && this.legacy && sel.value) this.legacy.style.display = 'none';
        this.clearBelow(level, userAction);
        var code = sel.value;
        if (!code || level === 'barangay') return;

        if (level === 'region') {
            var seq = this.loading('province');
            Promise.all([
                getList('regions/' + code + '/provinces.json'),
                getList('regions/' + code + '/cities-municipalities.json')
            ]).then(function (lists) {
                if (seq !== self.seq.province) return;
                var provinces = lists[0].slice().sort(byName);
                var regionCities = lists[1];
                if (!provinces.length) {
                    // NCR: no provinces, cities belong to the region directly.
                    self.setPlaceholder('province', 'Not applicable', true, userAction);
                    self.fillCities(regionCities, preset, userAction);
                    return;
                }
                var independent = regionCities.filter(function (c) { return !c.provinceCode; });
                var extra = null;
                if (independent.length) {
                    extra = new Option('No province (independent city)', NO_PROVINCE);
                    extra.setAttribute('data-name', '');
                }
                var wanted = preset.province;
                if (!wanted && preset.city && independent.some(function (c) { return c.code === preset.city; })) {
                    wanted = NO_PROVINCE;
                }
                if (self.fill('province', provinces, wanted, extra) && wanted) {
                    self.onChange('province', preset, userAction);
                }
            }, function () {
                if (seq !== self.seq.province) return;
                self.failed('province', function () { self.onChange('region', preset, userAction); });
            });
            return;
        }

        if (level === 'province') {
            var regionCode = this.select.region.value;
            var path = code === NO_PROVINCE
                ? 'regions/' + regionCode + '/cities-municipalities.json'
                : 'provinces/' + code + '/cities-municipalities.json';
            var citySeq = this.loading('city');
            getList(path).then(function (cities) {
                if (citySeq !== self.seq.city) return;
                if (code === NO_PROVINCE) cities = cities.filter(function (c) { return !c.provinceCode; });
                self.fillCities(cities, preset, userAction, true);
            }, function () {
                if (citySeq !== self.seq.city) return;
                self.failed('city', function () { self.onChange('province', preset, userAction); });
            });
            return;
        }

        if (level === 'city') {
            var brgySeq = this.loading('barangay');
            getList('cities-municipalities/' + code + '/barangays.json').then(function (barangays) {
                if (brgySeq !== self.seq.barangay) return;
                self.fill('barangay', barangays.slice().sort(byName), preset.barangay);
            }, function () {
                if (brgySeq !== self.seq.barangay) return;
                self.failed('barangay', function () { self.onChange('city', preset, userAction); });
            });
        }
    };

    Widget.prototype.fillCities = function (cities, preset, userAction, alreadyLoading) {
        if (!alreadyLoading) this.seq.city++;
        if (this.fill('city', cities.slice().sort(byName), preset.city) && preset.city) {
            this.onChange('city', preset, userAction);
        }
    };

    Widget.prototype.reset = function () {
        var self = this;
        var start = function () {
            var regions = self.select.region;
            if (regions.options.length > 1 && !regions.disabled) {
                regions.value = '';
                self.setName('region');
                self.clearBelow('region', true);
            } else {
                self.loadRegions({});
            }
        };
        if (this.regionsReady) this.regionsReady.then(start, start); else start();
    };

    Widget.prototype.setValue = function (values) {
        values = values || {};
        var preset = {
            region: values.region_code || '',
            province: values.province_code || '',
            city: values.city_code || '',
            barangay: values.barangay_code || ''
        };
        if (this.street) this.street.value = values.street_address || '';
        if (this.legacy) {
            var legacyText = this.legacy.querySelector('[data-ph-legacy-text]');
            var showLegacy = !!values.legacy && !(preset.region && preset.city && preset.barangay);
            if (legacyText) legacyText.textContent = values.legacy || '';
            this.legacy.style.display = showLegacy ? '' : 'none';
        }
        var self = this;
        if (!values.keepErrors && fv()) {
            LEVELS.forEach(function (level) { fv().clearError(self.select[level]); });
            if (this.street) fv().clearError(this.street);
        }

        var apply = function () {
            var regions = self.select.region;
            if (regions.options.length > 1 && !regions.disabled) {
                regions.value = preset.region;
                if (regions.value !== preset.region) regions.value = '';
                self.onChange('region', preset, false);
            } else {
                self.loadRegions(preset);
            }
        };
        if (this.regionsReady) this.regionsReady.then(apply, apply); else apply();
    };

    function widgetFor(root) {
        if (!root) return null;
        if (!root._phAddress) {
            root._phAddress = new Widget(root);
            root._phAddress.loadRegions(root._phAddress.currentPreset());
        }
        return root._phAddress;
    }

    function init(scope) {
        Array.prototype.forEach.call((scope || document).querySelectorAll('[data-ph-address]'), widgetFor);
    }

    window.PhAddress = {
        init: init,
        setValue: function (root, values) {
            var widget = root && root._phAddress ? root._phAddress : null;
            if (!widget) {
                widget = new Widget(root);
                root._phAddress = widget;
            }
            widget.setValue(values);
        },
        reset: function (root) {
            var widget = widgetFor(root);
            if (widget) widget.reset();
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { init(); });
    } else {
        init();
    }
})();
