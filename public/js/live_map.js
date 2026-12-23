/* global L */
/*
 * Map and drone cards of the live situation, used by the log page and the situation monitor.
 *
 * const map = LiveMap.create(element);   // element needs a height (CSS)
 * map.update(data);                      // data of GET /api/v1/live/{id}
 * map.resize();                          // after the element became visible or changed its size
 * map.destroy();                         // before the element is removed
 * LiveMap.renderDrones(element, data);   // cards with height, battery and age of the data
 * LiveMap.weatherText(data.weather);     // short text or ''
 */
window.LiveMap = (function () {
    'use strict';

    const TRAIL_POINTS = 400;
    const BATTERY_LOW = 30;
    const BATTERY_CRITICAL = 20;

    const decimal = (value, digits = 1) => Number(value).toLocaleString('de-DE', { maximumFractionDigits: digits });

    function ageText(seconds) {
        if (seconds === null || seconds === undefined) return 'keine Daten';
        if (seconds < 90) return 'aktuell';
        if (seconds < 5400) return `vor ${Math.round(seconds / 60)} min`;
        if (seconds < 172800) return `vor ${Math.round(seconds / 3600)} h`;
        return `vor ${Math.round(seconds / 86400)} Tagen`;
    }

    function batteryState(drone) {
        if (!drone.fresh || drone.battery_percent === null) return '';
        if (drone.battery_percent <= BATTERY_CRITICAL) return 'critical';
        return drone.battery_percent <= BATTERY_LOW ? 'low' : 'ok';
    }

    const hasPosition = drone => drone.latitude !== null && drone.longitude !== null;

    // Guest drones have no ID
    const keyOf = drone => drone.id || `name:${drone.name}`;

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function create(container) {
        if (typeof L === 'undefined') {
            container.replaceChildren(element('p', 'empty', 'Die Karte konnte nicht geladen werden. Lade die Seite neu.'));
            return { update() {}, resize() {}, destroy() {} };
        }
        container.classList.add('live-map');
        const map = L.map(container, { zoomControl: true }).setView([51.1657, 10.4515], 6);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
        }).addTo(map);

        const markers = new Map();
        const trails = new Map();
        let place = null;
        let follow = true; // until somebody moves the map
        let shown = [];

        const FitControl = L.Control.extend({
            options: { position: 'topright' },
            onAdd() {
                const button = element('button', 'btn btn-small live-map-fit', 'Alles zeigen');
                button.type = 'button';
                L.DomEvent.disableClickPropagation(button);
                button.addEventListener('click', () => { follow = true; fit(); });
                return button;
            }
        });
        map.addControl(new FitControl());
        map.on('dragstart', () => { follow = false; });
        // Every way to zoom by hand. Zooming by fit() must not count, so no Leaflet events
        ['wheel', 'dblclick'].forEach(name => container.addEventListener(name, () => { follow = false; }, { passive: true }));
        container.addEventListener('touchstart', event => { if (event.touches.length > 1) follow = false; }, { passive: true });
        container.addEventListener('keydown', event => { if (/^([+\-=]|Arrow.*)$/.test(event.key)) follow = false; });
        container.addEventListener('click', event => { if (event.target.closest('.leaflet-control-zoom')) follow = false; });

        const labelSpace = () => Math.min(170, Math.round(container.offsetWidth * 0.45));

        function isInView(position) {
            const point = map.latLngToContainerPoint(position);
            return point.x > 12 && point.y > 12 && point.x < container.offsetWidth - labelSpace() * 0.8 && point.y < container.offsetHeight - 12;
        }

        function fit() {
            if (!shown.length || !container.offsetWidth) return;
            // The label is on the right of the point
            map.fitBounds(L.latLngBounds(shown), { paddingTopLeft: [40, 46], paddingBottomRight: [labelSpace(), 46], maxZoom: 17 });
        }

        function droneIcon(drone) {
            const box = element('div', `live-drone${drone.fresh ? '' : ' old'}${batteryState(drone) === 'critical' ? ' critical' : ''}`);
            box.append(element('i'));
            const label = element('span', '', drone.name);
            if (drone.fresh && drone.height_m !== null) label.append(element('b', '', ` ${decimal(drone.height_m, 0)} m`));
            box.append(label);
            return L.divIcon({ className: '', html: box, iconSize: [0, 0] });
        }

        function update(data) {
            const { operation } = data;
            shown = [];
            if (operation.latitude !== null && operation.longitude !== null) {
                const position = [operation.latitude, operation.longitude];
                if (!place) {
                    place = L.marker(position, { icon: L.divIcon({ className: '', html: '<div class="live-place"></div>', iconSize: [0, 0] }), alt: 'Einsatzort', title: 'Einsatzort' }).addTo(map);
                } else {
                    place.setLatLng(position);
                }
                shown.push(position);
            } else if (place) {
                place.remove();
                place = null;
            }

            const present = new Set();
            data.drones.filter(hasPosition).forEach(drone => {
                const key = keyOf(drone);
                const position = [drone.latitude, drone.longitude];
                present.add(key);
                // An old position far away would shrink the map to a useless size
                if (drone.fresh) shown.push(position);
                if (markers.has(key)) {
                    markers.get(key).setLatLng(position).setIcon(droneIcon(drone));
                } else {
                    markers.set(key, L.marker(position, { icon: droneIcon(drone), alt: drone.name, zIndexOffset: 500 }).addTo(map));
                }
                if (!drone.fresh) return;
                if (!trails.has(key)) trails.set(key, L.polyline([], { className: 'live-trail', weight: 3, interactive: false }).addTo(map));
                const points = trails.get(key).getLatLngs();
                const last = points[points.length - 1];
                if (!last || last.lat !== drone.latitude || last.lng !== drone.longitude) {
                    trails.get(key).setLatLngs([...points, position].slice(-TRAIL_POINTS));
                }
            });
            [markers, trails].forEach(layers => layers.forEach((layer, key) => {
                if (present.has(key)) return;
                layer.remove();
                layers.delete(key);
            }));

            if (follow && shown.length && !shown.every(isInView)) fit();
            else if (follow && shown.length && map.getZoom() < 10) fit();
        }

        function resize() {
            map.invalidateSize();
            if (follow) fit();
        }
        const size = new ResizeObserver(resize);
        size.observe(container);

        return { update, resize, destroy() { size.disconnect(); map.remove(); } };
    }

    function renderDrones(container, data) {
        container.replaceChildren(...data.drones.map(drone => {
            const card = element('article', `live-card${drone.fresh ? '' : ' old'}`);
            const head = element('div', 'live-card-head');
            head.append(element('strong', '', drone.name), element('span', `state${drone.fresh ? ' state-ok' : ''}`, ageText(drone.age_seconds)));
            card.append(head);
            // Values of an old sample would look like the current situation
            if (!drone.fresh) {
                card.append(element('p', 'hint', drone.age_seconds === null ? 'UAV-BOS liefert für diese Drohne keine Telemetrie.' : 'Zurzeit kommen keine neuen Daten.'));
                return card;
            }
            const values = element('dl', 'live-values');
            const add = (label, value, state = '') => {
                const item = element('div', state);
                item.append(element('dt', '', label), element('dd', 'num', value));
                values.append(item);
            };
            add('Höhe', drone.height_m === null ? '–' : `${decimal(drone.height_m, 0)} m`);
            add('Entfernung', drone.home_distance_m === null ? '–' : `${decimal(drone.home_distance_m, 0)} m`);
            add('Akku', drone.battery_percent === null ? '–' : `${decimal(drone.battery_percent, 0)} %`, batteryState(drone));
            add('Restflugzeit', drone.remaining_seconds === null ? '–' : `${Math.floor(drone.remaining_seconds / 60)} min`);
            card.append(values);
            const state = batteryState(drone);
            if (state === 'low' || state === 'critical') {
                card.append(element('p', `note ${state === 'critical' ? 'note-stop' : 'note-air'}`, state === 'critical' ? 'Akku fast leer, sofort landen.' : 'Akku wird schwach.'));
            }
            return card;
        }));
    }

    function weatherText(weather) {
        if (!weather) return '';
        if (weather.stale) return `${weather.station}: keine aktuellen Werte (${ageText(weather.age_seconds)})`;
        const parts = [];
        if (weather.temperature_c !== null) parts.push(`${decimal(weather.temperature_c)} °C`);
        if (weather.wind_ms !== null) parts.push(weather.wind_ms < 0.1 ? 'windstill' : `Wind ${decimal(weather.wind_ms)} m/s${weather.wind_direction ? ` aus ${weather.wind_direction}` : ''}`);
        if (weather.gust_ms) parts.push(`Böen ${decimal(weather.gust_ms)} m/s`);
        if (weather.rain_mm_h) parts.push(`Regen ${decimal(weather.rain_mm_h)} mm/h`);
        return parts.length ? `${weather.station}: ${parts.join(', ')}` : '';
    }

    return { create, renderDrones, weatherText, ageText };
})();
