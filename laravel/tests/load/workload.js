import http from 'k6/http';
import { check, sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Counter, Rate, Trend } from 'k6/metrics';

const fixture = new SharedArray('private synthetic actors', () => JSON.parse(open(__ENV.ATELIER_LOAD_FIXTURE_PATH)).actors);
const base = 'http://app.atelier.test:18087';
if (__ENV.ATELIER_LOAD_BASE !== base) throw new Error('Only the isolated loopback-mapped fixture host is allowed.');
const reads = new Trend('read_latency', true);
const writes = new Trend('write_latency', true);
const unexpected = new Rate('unexpected_errors');
const throttles = new Counter('expected_429');
const accepted = new Counter('accepted_notes');
const denied = new Counter('foreign_access_denied');
const profile = __ENV.ATELIER_LOAD_PROFILE || 'smoke';
const scenarios = {
    smoke: { executor: 'constant-vus', vus: 5, duration: '2m' },
    baseline: { executor: 'constant-vus', vus: 50, duration: '10m' },
    launch: { executor: 'ramping-vus', startVUs: 0, stages: [{ duration: '30s', target: 50 }, { duration: '30s', target: 100 }, { duration: '30s', target: 200 }, { duration: '15m', target: 200 }, { duration: '15s', target: 0 }] },
    probe: { executor: 'shared-iterations', vus: 1, iterations: 10, maxDuration: '1m' },
};
if (!scenarios[profile]) throw new Error('Unsupported measured load profile.');
export const options = {
    scenarios: { measured: scenarios[profile] },
    hosts: { 'app.atelier.test': '127.0.0.1' },
    noConnectionReuse: false,
    discardResponseBodies: false,
    summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(95)', 'p(99)'],
    systemTags: ['status', 'method', 'name', 'scenario', 'expected_response'],
    thresholds: {
        unexpected_errors: [{ threshold: 'rate<0.005', abortOnFail: true, delayAbortEval: '30s' }],
        ...(profile === 'probe' ? {} : {
            read_latency: [{ threshold: 'p(95)<=300', abortOnFail: true, delayAbortEval: '45s' }, 'p(99)<=1500'],
            write_latency: [{ threshold: 'p(95)<=500', abortOnFail: true, delayAbortEval: '45s' }, 'p(99)<=1500'],
        }),
        checks: ['rate==1'],
        expected_429: ['count==0'],
    },
};

export default function () {
    const actor = fixture[(__VU - 1) % fixture.length];
    const headers = { Accept: 'application/json', Cookie: `atelier_workspace_session=${actor.cookie}`, 'X-CSRF-TOKEN': actor.csrf, 'Content-Type': 'application/json' };
    const step = __ITER % 20;
    let response, expected = 200, write = false;
    if (step === 0) {
        response = http.get(`${base}/api/v1/leads/${actor.foreign}`, { headers, redirects: 0, timeout: '10s', tags: { name: 'foreign-lead-denial' } });
        expected = 404;
        if (response.status === 404) denied.add(1);
    } else if (step === 3 || step === 13) {
        write = true;
        const key = uuid();
        response = http.post(`${base}/api/v1/leads/${actor.lead}/conversations`, JSON.stringify({ channel: 'phone', notes: 'Synthetic measured load note', request_key: key }), { headers, redirects: 0, timeout: '10s', tags: { name: 'lead-conversation' } });
        if (response.status === 200) accepted.add(1);
    } else if (step % 4 === 1) {
        response = http.get(`${base}/api/v1/leads/${actor.lead}`, { headers, redirects: 0, timeout: '10s', tags: { name: 'lead-detail' } });
    } else {
        response = http.get(`${base}/api/v1/leads?page=${(__ITER % 20) + 1}`, { headers, redirects: 0, timeout: '10s', tags: { name: 'lead-list' } });
    }
    const throttle = response.status === 429;
    throttles.add(throttle ? 1 : 0);
    unexpected.add(response.status !== expected && !throttle);
    check(response, { 'expected status or explicit rate limit': r => r.status === expected || r.status === 429 });
    if (!throttle) (write ? writes : reads).add(response.timings.duration);
    if (response.status === 200 && !write && step % 4 !== 1) {
        const data = response.json('data');
        check(data, { 'list has bounded rows': rows => Array.isArray(rows) && rows.length <= 25 });
    }
    sleep(profile === 'probe' ? 0.1 : 3);
}

function uuid() {
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
        const n = Math.floor(Math.random() * 16);
        return (c === 'x' ? n : (n & 3) | 8).toString(16);
    });
}

export function handleSummary(data) {
    // Metric aggregates only: private cookies, CSRF tokens and response bodies
    // never enter the public result artifact.
    return { [__ENV.ATELIER_LOAD_SUMMARY]: JSON.stringify({ profile, metrics: data.metrics, state: data.state, options: data.options }, null, 2) };
}
