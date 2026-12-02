// The default period of the withdrawal report (decision 0059): the last 90 days up to today, as
// days in the admin user's time zone, the same default the server uses.
// Pure, so it is tested without the admin (tests/admin/report-period.test.mjs).

/**
 * Today as Y-m-d in a time zone, UTC when the zone is unknown.
 *
 * @param {Date} now
 * @param {string} timeZone
 * @returns {string}
 */
export function dayIn(now, timeZone) {
    const parts = (zone) => new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
    try {
        return parts(timeZone || 'UTC');
    } catch {
        return parts('UTC');
    }
}

/**
 * @param {Date} now
 * @param {string} timeZone
 * @returns {{ from: string, to: string }}
 */
export function reportPeriod(now, timeZone) {
    const to = dayIn(now, timeZone);
    const from = new Date(`${to}T00:00:00Z`);
    from.setUTCDate(from.getUTCDate() - 89);
    return { from: from.toISOString().slice(0, 10), to };
}
