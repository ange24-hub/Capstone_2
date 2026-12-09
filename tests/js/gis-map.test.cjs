const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const geometryScope = { window: {} };
vm.runInNewContext(fs.readFileSync('public/js/gis-geometry.js', 'utf8'), geometryScope);
const geometry = geometryScope.window.GisGeometry;

function startMap({ searchReviewIds = [], searchHouseholdId = null, failBuildingsOnce = false, writableBarangayId = null, hazardFeatures = {}, markers = [], pinStyles = {} } = {}) {
    const nodes = new Map();
    const element = () => ({
        value: '', open: false, hidden: false, options: [], events: {},
        children: [], append(...items) { this.children.push(...items); }, replaceChildren(...items) { this.children = items; }, setAttribute() {}, scrollIntoView() {},
        addEventListener(event, handler, options) { this.events[event] = handler; (this.eventOptions ||= {})[event] = options; },
    });
    const node = id => {
        if (!nodes.has(id)) nodes.set(id, element());
        return nodes.get(id);
    };
    const bounds = { isValid: () => true, pad() { return this; } };
    const active = new Set();
    const map = {
        events: {}, options: {},
        setView(position, zoom) { this.position = position; this.zoom = zoom; return this; }, createPane() {}, getPane: () => ({ style: {} }),
        on(event, handler) { (this.events[event] ||= []).push(handler); return this; },
        getZoom: () => 13, hasLayer: layer => active.has(layer),
        removeLayer(layer) { active.delete(layer); return this; },
        fitBounds() { this.fitted = true; }, getBoundsZoom: () => 11, setMinZoom() {}, setMaxBounds() {}, panInsideBounds() {},
        invalidateSize() {},
        project: () => ({ x: 100, y: 100 }), unproject: point => point,
        getContainer: () => node('household-map'), mouseEventToLatLng: event => event.latlng,
    };
    const layer = (options = {}) => ({
        options, children: [], events: {},
        on(event, handler) { this.events[event] = handler; return this; },
        addTo(target) {
            if (target === map && !active.has(this)) { active.add(this); this.events.add?.(); }
            if (target !== map) target.addLayer(this);
            return this;
        },
        addLayer(child) { this.children.push(child); return this; },
        eachLayer(handler) { this.children.forEach(handler); },
        getBounds: () => bounds, bringToFront() {},
        bindPopup(content) { this.popup = content; return this; }, bindTooltip() { return this; }, setLatLngs() {},
        setContent(content) { this.content = content; return this; },
        setLatLng(position) { this.position = position; return this; },
    });
    const overlays = new Map();
    const control = {
        expanded: false, addTo() { return this; },
        addOverlay(group, name) { overlays.set(name, group); },
        expand() { this.expanded = true; return this; },
    };
    const keys = ['municipal-boundary', 'barangay-boundaries', 'building-points', 'possible-rbi-matches', 'flood', 'landslide', 'storm-surge'];
    const styles = { household: { color: '#15803d' }, senior: { color: '#b45309' }, pwd: { color: '#7e22ce' }, senior_pwd: { color: '#1d4ed8' }, ...pinStyles };
    node('gis-map-config').textContent = JSON.stringify({ markers, searchHouseholdId, searchReviewIds, pinStyles: styles, layers: Object.fromEntries(keys.map(key => [key, key])), scoped: false,
        writableBarangayId, confirmUrl: '/households/__HOUSEHOLD__/confirm-location', membersUrl: '/households/__HOUSEHOLD__/members' });
    const requests = new Map();
    let tooltip;
    const fetch = async key => {
        requests.set(key, (requests.get(key) || 0) + 1);
        if (key === '/households/25/members') {
            return { ok: true, json: async () => [{ name: 'Ana Example', senior: true, pwd: true }] };
        }
        if (key === 'building-points' && failBuildingsOnce && requests.get(key) === 1) {
            return { ok: false, status: 503 };
        }
        return { ok: true, headers: { get: () => 'application/geo+json' }, json: async () => ({
            type: 'FeatureCollection',
            features: key === 'building-points' ? [{
                type: 'Feature', geometry: { type: 'Point', coordinates: [125.02, 10.26] },
                properties: { barangay: 'San Isidro', within_barangay_boundary: true },
            }] : key === 'possible-rbi-matches' ? [12, 13].map(hsn => ({
                geometry: { type: 'Point', coordinates: [125.02, 10.26] },
                properties: { barangay: 'San Isidro', barangay_id: 1, hsn, household_number: String(hsn), household_id: 100 + hsn, household_name: `Family ${hsn}`, pin_category: hsn === 12 ? 'senior' : 'pwd' },
            })) : key === 'barangay-boundaries' ? [
                { type: 'Feature', properties: { Name: 'San Isidro' }, geometry: { type: 'Polygon', coordinates: [[[125, 10.2], [125.05, 10.2], [125.05, 10.3], [125, 10.3], [125, 10.2]]] } },
                { type: 'Feature', properties: { Name: 'Canlupao' }, geometry: { type: 'Polygon', coordinates: [[[125.05, 10.2], [125.1, 10.2], [125.1, 10.3], [125.05, 10.3], [125.05, 10.2]]] } },
            ] : (hazardFeatures[key] || []),
        }) };
    };
    const L = {
        map: () => map, tileLayer: (url, options) => layer(options),
        svg: () => ({}), canvas: () => ({}), featureGroup: () => layer(), layerGroup: () => layer(),
        point: (x, y) => ({ x, y }), latLng: (lat, lng) => ({ lat, lng }), polygon: () => layer(),
        tooltip: () => (tooltip = layer()), circleMarker: (position, options) => Object.assign(layer(options), {
            getLatLng: () => position, getElement: () => null, openPopup() { this.opened = true; },
        }),
        control: { layers(base, initial) { Object.entries(initial).forEach(([name, group]) => overlays.set(name, group)); return control; } },
        geoJSON(data, options) {
            const group = layer();
            data.features.forEach(feature => {
                const featureLayer = feature.geometry.type === 'Point'
                    ? options.pointToLayer(feature, { lat: 10.26, lng: 125.02 }) : layer();
                featureLayer.feature = feature;
                options.onEachFeature(feature, featureLayer);
                group.addLayer(featureLayer);
            });
            return group;
        },
    };
    const reviewButtons = searchReviewIds.map(id => ({ hidden: true, dataset: { reviewHousehold: String(id) } }));
    const document = { querySelectorAll: () => reviewButtons, getElementById: node, createElement: element, createTextNode: textContent => ({ textContent }), querySelector: selector => selector.includes('csrf-token') ? { content: 'test-token' } : null };
    vm.runInNewContext(fs.readFileSync('public/js/gis-map.js', 'utf8'), {
        document, window: { L, GisGeometry: geometry, location: { hash: '#gis-resident-search' }, history: { replaceState(state, title, hash) { map.hash = hash; } } }, L, fetch, AbortController, setTimeout, clearTimeout,
        console: { error() {} },
    });
    return { map, active, overlays, control, requests, node, tooltip, reviewButtons };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('opening a classified household popup displays the full name and both labels once', async () => {
    const app = startMap();
    const list = app.node('test-members');
    list.dataset = { householdMembers: '25' };
    const popup = { getElement: () => ({ querySelectorAll: () => [list] }), isOpen: () => true, update() {} };
    await app.map.events.popupopen[0]({ popup });
    assert.deepEqual(list.children.map(item => item.textContent), ['Ana Example — Senior · PWD']);
});

test('selecting a resident shows the correct styled household pin even when the layer is hidden', async () => {
    const pinStyles = { pwd: { label: 'Household with PWD', color: '#7e22ce' } };
    const app = startMap({ markers: [{ id: 25, residents: [], latitude: 10.26, longitude: 125.02, pin_category: 'pwd' }], pinStyles });
    await settle();
    const group = app.overlays.get('Registered households');
    app.map.removeLayer(group);
    app.node('gis-resident-search').events.click({ target: { closest: () => ({ dataset: { zoomHousehold: '25' } }) } });
    assert.equal(app.active.has(group), true);
    assert.equal(group.children[0].options.fillColor, pinStyles.pwd.color);
    assert.equal(group.children[0].opened, true);
    assert.deepEqual(Array.from(app.map.position), [10.26, 125.02]);
    assert.equal(app.map.zoom, 21);
});

test('search immediately opens the target pin and late boundaries preserve the household zoom', async () => {
    const markers = [24, 25].map((id, index) => ({
        id, residents: [], latitude: 10.25 + index * 0.01, longitude: 125.02, pin_category: 'household',
    }));
    const app = startMap({ markers, searchHouseholdId: 25 });
    const group = app.overlays.get('Registered households');
    assert.equal(group.children[1].opened, true);
    assert.equal(group.children[0].opened, undefined);
    assert.equal(app.map.hash, '#household-map');
    await settle();
    assert.deepEqual(Array.from(app.map.position), [10.26, 125.02]);
    assert.equal(app.map.zoom, 21);
    assert.equal(app.map.fitted, undefined);
});

test('search waits for an eligible RBI review pin and leaves unmatched households unpinned', async () => {
    const app = startMap({ searchReviewIds: [999, 112] });
    assert.equal(app.map.zoom, 13);
    await settle();
    const review = app.overlays.get('Possible RBI matches');
    const pin = review.children[0].children[0];
    assert.equal(pin.opened, true);
    assert.equal(app.map.zoom, 21);
    assert.equal(app.reviewButtons[0].hidden, true);
    assert.equal(app.reviewButtons[1].hidden, false);
    assert.equal(app.map.hash, '#household-map');
    assert.equal(app.overlays.get('Registered households').children.length, 0);
});

test('buildings and boundaries load by default and can be restored without duplicate requests', async () => {
    const app = startMap();
    await settle();
    assert.equal(app.overlays.size, 8);
    for (const name of ['Municipal boundary', 'Barangay boundaries', 'Building polygons (symbols)']) {
        const group = app.overlays.get(name);
        assert.equal(app.active.has(group), true);
        assert.equal(group.children.length, 1);
        app.map.removeLayer(group);
    }
    app.node('gis-restore-layers').events.click();
    await settle();
    for (const name of ['Municipal boundary', 'Barangay boundaries', 'Building polygons (symbols)']) {
        assert.equal(app.active.has(app.overlays.get(name)), true);
    }
    assert.equal(app.requests.get('building-points'), 1);
    assert.equal(app.control.expanded, true);
});

test('possible matches are visible and shared locations list both RBI numbers', async () => {
    const app = startMap();
    await settle();
    const overlay = app.overlays.get('Possible RBI matches');
    assert.equal(app.active.has(overlay), true);
    assert.equal(app.node('gis-review-count').textContent, '2');
    const markers = overlay.children[0].children;
    assert.equal(markers.length, 1);
    assert.equal(markers[0].options.color, '#1d4ed8');
    const children = markers[0].popup().children;
    const rows = children.map(item => item.textContent);
    for (const number of [12, 13]) {
        assert.ok(rows.includes(`San Isidro: GIS HSN ${number} · RBI household ${number}`));
        assert.ok(rows.includes(`Family ${number}`));
        const form = children.find(item => item.action === `/households/${100 + number}/confirm-location`);
        assert.equal(form.method, 'post');
        assert.equal(form.children.find(input => input.name === 'hsn').value, number);
        assert.equal(form.children.at(-1).textContent, 'Confirm location');
    }
});

test('other barangays can review a pin without a confirmation button', async () => {
    const app = startMap({ writableBarangayId: 2 });
    await settle();
    const pin = app.overlays.get('Possible RBI matches').children[0].children[0];
    assert.equal(pin.popup().children.some(item => item.method === 'post'), false);
});

test('a shared review pin checks all three hazards at its source coordinates', async () => {
    const polygon = { type: 'Polygon', coordinates: [[[125, 10.2], [125.05, 10.2], [125.05, 10.3], [125, 10.3], [125, 10.2]]] };
    const app = startMap({ writableBarangayId: 2, hazardFeatures: {
        flood: [{ geometry: polygon, properties: { FloodSusc: 'HF' } }],
        'storm-surge': [{ geometry: polygon, properties: {} }],
    } });
    await settle();
    const content = app.overlays.get('Possible RBI matches').children[0].children[0].popup();
    const buttons = content.children.filter(item => item.textContent === 'Check hazard overlays');
    assert.equal(buttons.length, 1);
    assert.equal(buttons[0].type, 'button');
    await buttons[0].events.click({ stopPropagation() {} });
    const result = content.children.find(item => item.className === 'gis-hazard-result');
    const messages = result.children[0].children.map(item => item.children[1].textContent);
    assert.deepEqual(messages, ['High susceptibility', 'No supplied overlay at this point', 'Within mapped storm-surge area; level not specified']);
    assert.equal(buttons[0].disabled, false);
});

test('restore retries an empty visible building layer after its request failed', async () => {
    const app = startMap({ failBuildingsOnce: true });
    await settle();
    const buildings = app.overlays.get('Building polygons (symbols)');
    assert.equal(app.active.has(buildings), true);
    assert.equal(buildings.children.length, 0);
    assert.equal(app.node('gis-retry').hidden, false);
    app.node('gis-restore-layers').events.click();
    await settle();
    assert.equal(app.requests.get('building-points'), 2);
    assert.equal(buildings.children[0].children.length, 1);
    assert.equal(app.node('gis-retry').hidden, true);
});

test('hazard overlays remain available and load when selected', async () => {
    const app = startMap();
    await settle();
    assert.equal(app.requests.has('flood'), false);
    app.overlays.get('Flood susceptibility').addTo(app.map);
    await settle();
    assert.equal(app.requests.get('flood'), 1);
    app.node('gis-restore-layers').events.click();
    await settle();
    assert.equal(app.active.has(app.overlays.get('Flood susceptibility')), true);
    assert.equal(app.requests.has('landslide'), false);
});

test('barangay label follows the cursor across areas and works with boundary display disabled', async () => {
    const app = startMap();
    await settle();
    const canvas = app.node('household-map');
    const target = { closest: () => null };
    assert.equal(canvas.eventOptions.pointermove.capture, true);
    canvas.events.pointermove({ target, pointerType: 'mouse', latlng: { lat: 10.26, lng: 125.02 } });
    assert.equal(app.tooltip.content.textContent, 'Barangay San Isidro');
    assert.equal(app.active.has(app.tooltip), true);
    app.map.removeLayer(app.overlays.get('Barangay boundaries'));
    canvas.events.pointermove({ target, pointerType: 'mouse', latlng: { lat: 10.26, lng: 125.075 } });
    assert.equal(app.tooltip.content.textContent, 'Barangay Canlupao');
    canvas.events.pointermove({ target, pointerType: 'mouse', latlng: { lat: 11, lng: 125 } });
    assert.equal(app.active.has(app.tooltip), false);
});

test('phone taps show the barangay and controls or leaving the map dismiss the label', async () => {
    const app = startMap();
    await settle();
    const canvas = app.node('household-map');
    canvas.events.click({ target: { closest: () => null }, latlng: { lat: 10.26, lng: 125.02 } });
    assert.equal(app.tooltip.content.textContent, 'Barangay San Isidro');
    assert.equal(app.active.has(app.tooltip), true);
    canvas.events.pointermove({ target: { closest: () => ({}) }, pointerType: 'mouse' });
    assert.equal(app.active.has(app.tooltip), false);
    canvas.events.click({ target: { closest: () => null }, latlng: { lat: 10.26, lng: 125.075 } });
    assert.equal(app.active.has(app.tooltip), true);
    canvas.events.pointerleave();
    assert.equal(app.active.has(app.tooltip), false);
});
