import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { agoLabel, clockLabel } from './modules/gps';

const activeInstances = new WeakMap();
const liveBoards = new WeakMap();
const REFRESH_MS = 60000;
const JSON_HEADERS = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

/** Names, addresses and labels typed by people go into map pop-ups as text, never as HTML. */
function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
}

function isStale(lastSeen, staleAfter) {
    return (Date.now() - Date.parse(lastSeen.at)) / 1000 > staleAfter;
}

/** Where a visitor was last seen: a blue dot while the phone is reporting, grey once it has gone quiet. */
function makeSeenIcon(stale, label = '') {
    return L.divIcon({
        className: `sv-leaflet-seen${stale ? ' is-stale' : ''}`,
        html: `<span class="sv-leaflet-live-ring"></span><span class="sv-leaflet-live-core"></span>${label ? `<span class="sv-leaflet-pin-tag">${esc(label)}</span>` : ''}`,
        iconSize: [26, 26],
        iconAnchor: [13, 13],
        popupAnchor: [0, -14],
    });
}

function seenSentence(lastSeen, staleAfter) {
    if (!lastSeen) return { text: 'No location received yet', stale: true };
    const at = Date.parse(lastSeen.at);
    const stale = isStale(lastSeen, staleAfter);
    return {
        stale,
        text: stale
            ? `Not seen since ${clockLabel(at)} (${agoLabel(at)}). The phone may be locked or its location is off.`
            : `Last seen ${agoLabel(at)} · ${clockLabel(at)}`,
    };
}

function parseCoord(value) {
    if (value === null || value === undefined || value === '') return null;
    const n = Number(value);
    return Number.isFinite(n) ? n : null;
}

function makePinIcon(variant, label) {
    return L.divIcon({
        className: `sv-leaflet-pin sv-leaflet-pin--${variant}`,
        html: `<span class="sv-leaflet-pin-dot"></span><span class="sv-leaflet-pin-tag">${label}</span>`,
        iconSize: [24, 24],
        iconAnchor: [12, 12],
        popupAnchor: [0, -14],
    });
}

function makeLiveDotIcon() {
    return L.divIcon({
        className: 'sv-leaflet-live-dot',
        html: '<span class="sv-leaflet-live-ring"></span><span class="sv-leaflet-live-core"></span>',
        iconSize: [26, 26],
        iconAnchor: [13, 13],
        popupAnchor: [0, -14],
    });
}

export function destroySiteVisitGpsMaps(scope = document) {
    scope.querySelectorAll?.('[data-sv-gps-map]').forEach((container) => {
        const inst = activeInstances.get(container);
        if (!inst) return;
        if (inst.watchId !== null && 'geolocation' in navigator) {
            navigator.geolocation.clearWatch(inst.watchId);
        }
        if (inst.trailTimer) clearInterval(inst.trailTimer);
        inst.resizeObserver?.disconnect();
        inst.map?.remove();
        activeInstances.delete(container);
        delete container.dataset.svMapReady;
    });
    scope.querySelectorAll?.('[data-sv-live-board]').forEach((board) => {
        const inst = liveBoards.get(board);
        if (!inst) return;
        clearInterval(inst.timer);
        inst.map?.remove();
        liveBoards.delete(board);
    });
}

/**
 * The path of the visit, for whoever assigns or reviews visits: every point the visitor's phone
 * reported, and where it was last seen. Refreshed every minute while the visit is on.
 */
function followTrail(container, map, state, basePoints) {
    const url = container.dataset.trackUrl;
    const seenText = container.closest('[data-sv-gps-card]')?.querySelector('[data-sv-last-seen]');
    let fitted = false;

    const draw = (track) => {
        const path = track.points.map((point) => [point.lat, point.lng]);
        if (path.length >= 2) {
            if (state.trailLine) state.trailLine.setLatLngs(path);
            else state.trailLine = L.polyline(path, { color: '#2563eb', weight: 3, opacity: 0.8 }).addTo(map);
        }
        state.trailDots?.remove();
        state.trailDots = L.layerGroup(track.points
            .filter((point) => point.source === 'track' || point.source === 'checkin')
            .map((point) => L.circleMarker([point.lat, point.lng], { radius: 4, color: '#2563eb', fillColor: '#ffffff', fillOpacity: 1, weight: 2 })
                .bindPopup(`Seen at ${clockLabel(Date.parse(point.at))}`))).addTo(map);

        const last = track.last_seen;
        if (last && track.in_progress) {
            const at = Date.parse(last.at);
            const stale = isStale(last, track.stale_after);
            const popup = `<strong>Last seen</strong><br>${clockLabel(at)} · ${agoLabel(at)}${last.accuracy_m !== null ? ` (±${last.accuracy_m}m)` : ''}`;
            if (state.seenMarker) {
                state.seenMarker.setLatLng([last.lat, last.lng]).setIcon(makeSeenIcon(stale)).setPopupContent(popup);
            } else {
                state.seenMarker = L.marker([last.lat, last.lng], { icon: makeSeenIcon(stale), zIndexOffset: 900 }).addTo(map).bindPopup(popup);
            }
        } else if (state.seenMarker) {
            state.seenMarker.remove();
            state.seenMarker = null;
        }
        if (!fitted && path.length > 0) {
            const all = [...basePoints, ...path];
            if (all.length >= 2) map.fitBounds(L.latLngBounds(all), { padding: [36, 36], maxZoom: 17 });
            else map.setView(all[0], 16);
            fitted = true;
        }
        if (seenText && track.in_progress) {
            const seen = seenSentence(last, track.stale_after);
            seenText.textContent = seen.text;
            seenText.classList.toggle('is-stale', seen.stale);
        }
    };

    const load = async () => {
        try {
            const response = await fetch(url, { headers: JSON_HEADERS });
            if (!response.ok) return false;
            const track = await response.json();
            draw(track);
            return track.in_progress === true;
        } catch {
            return true;
        }
    };

    void load().then((visitIsOn) => {
        if (!visitIsOn || !activeInstances.has(container)) return;
        state.trailTimer = setInterval(async () => {
            if (document.hidden) return;
            if (!(await load())) {
                clearInterval(state.trailTimer);
                state.trailTimer = null;
            }
        }, REFRESH_MS);
    });
}

/** The map maker's credit opens in a new tab, so a click on it never leaves the CRM. */
function creditInNewTab(map) {
    map.attributionControl?.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener noreferrer">Leaflet</a>');
}

/** Every visit that is on right now on one map, one dot per visitor, with when each was last seen. */
function mountLiveBoards(scope) {
    scope.querySelectorAll?.('[data-sv-live-board]').forEach((board) => {
        if (liveBoards.has(board)) return;
        const canvas = board.querySelector('[data-sv-live-canvas]');
        const changed = board.querySelector('[data-sv-live-changed]');
        const shown = () => [...board.querySelectorAll('[data-live-visit]')].map((row) => row.dataset.liveVisit).sort().join(',');
        const inst = { map: null, timer: null, markers: new Map() };
        liveBoards.set(board, inst);
        if (canvas) {
            inst.map = L.map(canvas, { zoomControl: true, attributionControl: true, scrollWheelZoom: false }).setView([20.5937, 78.9629], 5);
            creditInNewTab(inst.map);
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', {
                maxZoom: 19,
                attribution: 'Tiles &copy; Esri',
            }).addTo(inst.map);
            setTimeout(() => inst.map?.invalidateSize(), 180);
        }
        let fitted = false;

        const draw = (feed) => {
            const seenTasks = new Set();
            feed.visits.forEach((visit) => {
                const row = [...board.querySelectorAll('[data-live-visit]')].find((item) => item.dataset.liveVisit === visit.task);
                const seen = seenSentence(visit.last_seen, feed.stale_after);
                const text = row?.querySelector('[data-live-seen]');
                if (text) {
                    text.textContent = seen.text;
                    text.classList.toggle('is-stale', seen.stale);
                }
                if (!inst.map || !visit.last_seen) return;
                seenTasks.add(visit.task);
                const spot = [visit.last_seen.lat, visit.last_seen.lng];
                const icon = makeSeenIcon(seen.stale, visit.visitor.split(' ')[0]);
                const popup = `<strong>${esc(visit.visitor)}</strong><br>${esc(visit.client)} · ${visit.reached ? 'at the site' : 'on the way'}<br>${esc(seen.text)}<br><a href="${esc(visit.href)}">Open visit</a>`;
                const marker = inst.markers.get(visit.task);
                if (marker) marker.setLatLng(spot).setIcon(icon).setPopupContent(popup);
                else inst.markers.set(visit.task, L.marker(spot, { icon }).addTo(inst.map).bindPopup(popup));
            });
            inst.markers.forEach((marker, task) => {
                if (seenTasks.has(task)) return;
                marker.remove();
                inst.markers.delete(task);
            });
            if (inst.map && !fitted && inst.markers.size > 0) {
                const spots = [...inst.markers.values()].map((marker) => marker.getLatLng());
                if (spots.length >= 2) inst.map.fitBounds(L.latLngBounds(spots), { padding: [40, 40], maxZoom: 15 });
                else inst.map.setView(spots[0], 14);
                fitted = true;
            }
            // A visit started or was submitted since this page was opened: the list is out of date.
            if (changed) changed.hidden = feed.visits.map((visit) => visit.task).sort().join(',') === shown();
        };

        const load = async () => {
            if (document.hidden) return;
            try {
                const response = await fetch(board.dataset.feedUrl, { headers: JSON_HEADERS });
                if (response.ok) draw(await response.json());
            } catch {
                // The next refresh tries again.
            }
        };
        void load();
        inst.timer = setInterval(load, REFRESH_MS);
    });
}

export function mountSiteVisitGpsMaps(scope = document) {
    mountLiveBoards(scope);
    const containers = scope.querySelectorAll?.('[data-sv-gps-map]') ?? [];
    containers.forEach((container) => {
        if (container.dataset.svMapReady === '1') {
            activeInstances.get(container)?.map?.invalidateSize();
            return;
        }

        const canvas = container.querySelector('[data-sv-gps-canvas]');
        if (!canvas) return;

        const checkinLat = parseCoord(container.dataset.checkinLat);
        const checkinLng = parseCoord(container.dataset.checkinLng);
        const checkinAcc = parseCoord(container.dataset.checkinAcc);
        const reachedLat = parseCoord(container.dataset.reachedLat);
        const reachedLng = parseCoord(container.dataset.reachedLng);
        const reachedAcc = parseCoord(container.dataset.reachedAcc);
        const checkoutLat = parseCoord(container.dataset.checkoutLat);
        const checkoutLng = parseCoord(container.dataset.checkoutLng);
        const siteLat = parseCoord(container.dataset.siteLat);
        const siteLng = parseCoord(container.dataset.siteLng);

        const defaultCenter =
            reachedLat !== null && reachedLng !== null ? [reachedLat, reachedLng]
            : checkinLat !== null && checkinLng !== null ? [checkinLat, checkinLng]
            : checkoutLat !== null && checkoutLng !== null ? [checkoutLat, checkoutLng]
            : siteLat !== null && siteLng !== null ? [siteLat, siteLng]
            : [20.5937, 78.9629]; // India center fallback

        const hasAnyPin =
            (checkinLat !== null && checkinLng !== null) ||
            (reachedLat !== null && reachedLng !== null) ||
            (checkoutLat !== null && checkoutLng !== null) ||
            (siteLat !== null && siteLng !== null);

        const map = L.map(canvas, {
            zoomControl: true,
            attributionControl: true,
            scrollWheelZoom: false,
        }).setView(defaultCenter, hasAnyPin ? 16 : 5);
        creditInNewTab(map);

        const streetTiles = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 19,
            attribution: 'Tiles &copy; Esri',
        }).addTo(map);

        const satelliteTiles = L.layerGroup([
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
                maxZoom: 19,
                attribution: 'Tiles &copy; Esri',
            }),
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', {
                maxZoom: 19,
                opacity: 0.9,
            }),
        ]);

        L.control.layers(
            { Map: streetTiles, Satellite: satelliteTiles },
            {},
            { position: 'topright', collapsed: true },
        ).addTo(map);

        const points = [];
        const trail = [];

        if (siteLat !== null && siteLng !== null) {
            const sitePoint = [siteLat, siteLng];
            points.push(sitePoint);
            L.marker(sitePoint, { icon: makePinIcon('site', 'Site') })
                .addTo(map)
                .bindPopup(`<strong>Scheduled Site</strong><br>${esc(container.dataset.siteLabel)}`);
        }

        if (checkinLat !== null && checkinLng !== null) {
            const checkinPoint = [checkinLat, checkinLng];
            points.push(checkinPoint);
            trail.push(checkinPoint);
            L.marker(checkinPoint, { icon: makePinIcon('checkin', 'Start') })
                .addTo(map)
                .bindPopup(`<strong>1. Start Visit GPS</strong><br>${checkinLat.toFixed(6)}, ${checkinLng.toFixed(6)}${container.dataset.checkinLabel ? '<br>' + esc(container.dataset.checkinLabel) : ''}`);
            if (checkinAcc !== null && checkinAcc > 0 && checkinAcc <= 2000) {
                L.circle(checkinPoint, {
                    radius: checkinAcc,
                    color: '#059669',
                    fillColor: '#10b981',
                    fillOpacity: 0.12,
                    weight: 1,
                }).addTo(map);
            }
        }

        if (reachedLat !== null && reachedLng !== null) {
            const reachedPoint = [reachedLat, reachedLng];
            points.push(reachedPoint);
            trail.push(reachedPoint);
            L.marker(reachedPoint, { icon: makePinIcon('reached', 'Reached') })
                .addTo(map)
                .bindPopup(`<strong>2. Reached Site GPS</strong><br>${reachedLat.toFixed(6)}, ${reachedLng.toFixed(6)}${container.dataset.reachedLabel ? '<br>' + esc(container.dataset.reachedLabel) : ''}`);
            if (reachedAcc !== null && reachedAcc > 0 && reachedAcc <= 2000) {
                L.circle(reachedPoint, {
                    radius: reachedAcc,
                    color: '#d97706',
                    fillColor: '#f59e0b',
                    fillOpacity: 0.14,
                    weight: 1,
                }).addTo(map);
            }
        }

        if (checkoutLat !== null && checkoutLng !== null) {
            const checkoutPoint = [checkoutLat, checkoutLng];
            points.push(checkoutPoint);
            trail.push(checkoutPoint);
            L.marker(checkoutPoint, { icon: makePinIcon('checkout', 'Submit') })
                .addTo(map)
                .bindPopup(`<strong>3. Final Submit GPS</strong><br>${checkoutLat.toFixed(6)}, ${checkoutLng.toFixed(6)}${container.dataset.checkoutLabel ? '<br>' + esc(container.dataset.checkoutLabel) : ''}`);
        }

        if (trail.length >= 2) {
            L.polyline(trail, {
                color: '#4f46e5',
                weight: 2.5,
                dashArray: '5 6',
                opacity: 0.85,
            }).addTo(map);
        }

        if (points.length >= 2) {
            map.fitBounds(L.latLngBounds(points), { padding: [36, 36], maxZoom: 17 });
        } else if (points.length === 1) {
            map.setView(points[0], 16);
        }

        const state = {
            map,
            watchId: null,
            liveMarker: null,
            liveCircle: null,
            resizeObserver: null,
            trailLine: null,
            trailDots: null,
            seenMarker: null,
            trailTimer: null,
        };

        // Ensure tiles render cleanly inside <dialog> modals and tab switches
        if ('ResizeObserver' in window) {
            const ro = new ResizeObserver(() => {
                if (canvas.offsetWidth > 0 && canvas.offsetHeight > 0) {
                    map.invalidateSize();
                }
            });
            ro.observe(canvas);
            state.resizeObserver = ro;
        }
        setTimeout(() => map.invalidateSize(), 180);

        // Live Zomato-style watchPosition toggle button
        const liveBtn = container.closest('[data-sv-gps-card]')?.querySelector('[data-sv-gps-live-toggle]');
        const statusEl = container.closest('[data-sv-gps-card]')?.querySelector('[data-sv-gps-status]');
        const setStatus = (msg, isError = false) => {
            if (!statusEl) return;
            statusEl.textContent = msg;
            statusEl.classList.toggle('is-error', isError);
        };

        const stopLive = () => {
            if (state.watchId !== null && 'geolocation' in navigator) {
                navigator.geolocation.clearWatch(state.watchId);
                state.watchId = null;
            }
            if (liveBtn) {
                liveBtn.setAttribute('aria-pressed', 'false');
                liveBtn.classList.remove('is-live-on');
                liveBtn.textContent = 'Show Live Location';
            }
        };

        const startLive = () => {
            if (!('geolocation' in navigator)) {
                setStatus('Browser GPS support nahi karta.', true);
                return;
            }
            if (!window.isSecureContext && !['localhost', '127.0.0.1'].includes(window.location.hostname)) {
                setStatus('Live GPS ke liye HTTPS (ya localhost / Chrome flag) chahiye.', true);
                return;
            }
            if (liveBtn) {
                liveBtn.setAttribute('aria-pressed', 'true');
                liveBtn.classList.add('is-live-on');
                liveBtn.textContent = 'Live Tracking ON · Stop';
            }
            setStatus('Live GPS tracking active…');

            let centeredOnce = false;
            state.watchId = navigator.geolocation.watchPosition(
                (pos) => {
                    const lat = pos.coords.latitude;
                    const lng = pos.coords.longitude;
                    const acc = Number.isFinite(pos.coords.accuracy) ? Math.round(pos.coords.accuracy) : null;
                    const ll = [lat, lng];

                    if (!state.liveMarker) {
                        state.liveMarker = L.marker(ll, { icon: makeLiveDotIcon(), zIndexOffset: 1000 })
                            .addTo(map)
                            .bindPopup(`<strong>Your Live Location</strong><br>${lat.toFixed(6)}, ${lng.toFixed(6)}${acc !== null ? ` (±${acc}m)` : ''}`);
                    } else {
                        state.liveMarker.setLatLng(ll);
                        state.liveMarker.setPopupContent(`<strong>Your Live Location</strong><br>${lat.toFixed(6)}, ${lng.toFixed(6)}${acc !== null ? ` (±${acc}m)` : ''}`);
                    }

                    if (acc !== null && acc > 0 && acc <= 2000) {
                        if (!state.liveCircle) {
                            state.liveCircle = L.circle(ll, {
                                radius: acc,
                                color: '#2563eb',
                                fillColor: '#3b82f6',
                                fillOpacity: 0.14,
                                weight: 1.5,
                            }).addTo(map);
                        } else {
                            state.liveCircle.setLatLng(ll).setRadius(acc);
                        }
                    }

                    if (!centeredOnce) {
                        map.setView(ll, 17, { animate: true });
                        centeredOnce = true;
                    } else {
                        map.panTo(ll, { animate: true, duration: 0.6 });
                    }
                    setStatus(`Live GPS: ${lat.toFixed(6)}, ${lng.toFixed(6)}${acc !== null ? ` (±${acc}m)` : ''}`);
                },
                (err) => {
                    stopLive();
                    const msg = err.code === 1
                        ? 'Location permission denied. Browser mein Location allow karo.'
                        : err.code === 2
                            ? 'Location unavailable. Device ka GPS ON karo.'
                            : 'GPS timeout. Dubara try karo.';
                    setStatus(msg, true);
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 },
            );
        };

        if (liveBtn) {
            liveBtn.addEventListener('click', () => {
                if (state.watchId !== null) {
                    stopLive();
                    setStatus('Live GPS tracking stopped.');
                } else {
                    startLive();
                }
            });
        }

        container.dataset.svMapReady = '1';
        activeInstances.set(container, state);
        if (container.dataset.trackUrl) followTrail(container, map, state, points);
    });
}
