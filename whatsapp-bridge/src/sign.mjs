import { createHmac, timingSafeEqual } from 'node:crypto';

const MAX_AGE = 300;

/** The same words are signed on both sides: time, method, path and body. */
export function signature(secret, time, method, path, body = '') {
    return `sha256=${createHmac('sha256', secret).update(`${time}\n${method}\n${path}\n`).update(body).digest('hex')}`;
}

export function isSigned(secret, { time, given, method, path, body }) {
    if (!/^\d{10}$/.test(time ?? '') || Math.abs(Date.now() / 1000 - Number(time)) > MAX_AGE) return false;
    const expected = Buffer.from(signature(secret, time, method, path, body));
    const actual = Buffer.from(String(given ?? ''));
    return actual.length === expected.length && timingSafeEqual(actual, expected);
}
