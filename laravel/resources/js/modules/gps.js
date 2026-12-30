// One place that asks the phone where it is, for every site visit step and for the live location.

export function gpsAvailable() {
    return 'geolocation' in navigator
        && (window.isSecureContext || ['localhost', '127.0.0.1'].includes(window.location.hostname));
}

export function requestLiveGpsCoords(timeoutMs = 10000) {
    return new Promise((resolve, reject) => {
        if (!('geolocation' in navigator)) {
            reject(new Error('GPS geolocation is not supported by this browser.'));
            return;
        }
        if (!window.isSecureContext && !['localhost', '127.0.0.1'].includes(window.location.hostname)) {
            reject(new Error('Browser GPS requires HTTPS (or localhost). On live HTTPS domain this works automatically.'));
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (pos) => resolve({
                lat: Number(pos.coords.latitude.toFixed(7)),
                lng: Number(pos.coords.longitude.toFixed(7)),
                accuracy: Number.isFinite(pos.coords.accuracy) ? Math.round(pos.coords.accuracy) : null,
            }),
            (err) => {
                const msg = err.code === 1
                    ? 'Location permission denied. Please allow Location access in your browser.'
                    : err.code === 2
                        ? 'Location unavailable. Turn on GPS / Location Services and try again.'
                        : 'GPS request timed out. Move near a window or retry.';
                reject(new Error(msg));
            },
            { enableHighAccuracy: true, timeout: timeoutMs, maximumAge: 0 },
        );
    });
}

/** Metres between two GPS points, the same great-circle sum the server uses. */
export function distanceMeters(lat1, lng1, lat2, lng2) {
    const rad = (deg) => (deg * Math.PI) / 180;
    const dLat = rad(lat2 - lat1);
    const dLng = rad(lng2 - lng1);
    const a = Math.sin(dLat / 2) ** 2 + Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(dLng / 2) ** 2;
    return Math.round(6371000 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a))));
}

/** "just now", "4 min ago", "1 h 12 min ago": how long ago a moment was. */
export function agoLabel(moment, now = Date.now()) {
    const seconds = Math.max(0, Math.round((now - moment) / 1000));
    if (seconds < 60) return 'just now';
    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) return `${minutes} min ago`;
    const hours = Math.floor(minutes / 60);
    return minutes % 60 === 0 ? `${hours} h ago` : `${hours} h ${minutes % 60} min ago`;
}

/** A clock time in India, where every studio works: "12:41 pm". */
export function clockLabel(moment) {
    return new Intl.DateTimeFormat('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true, timeZone: 'Asia/Kolkata' })
        .format(new Date(moment)).toLowerCase();
}
