/**
 * The target line on the saved views (the backend is down, or this WordPress needs a sign-in). From the stored target, never
 * from a display card: the rail draws "Target by Dec 31", "By December 31" or no target card at all, depending on the day.
 * No set target: null, and no card.
 */
export function savedTargetLine(target) {
	if (!target || !target.band || !target.target_date) return null;
	const n = (x) => Math.round(Number(x)).toLocaleString('en-US');
	const by = new Date(`${String(target.target_date).slice(0, 10)}T12:00:00Z`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
	const estimate = target.basis === 'estimate';
	return {
		label: 'Target',
		value: `${n(target.band.low)} to ${n(target.band.high)} clicks a month by ${by}`,
		source: null,
		state: null,
		tag: estimate ? { text: 'Estimate', tone: 'est' } : { text: 'Projection', tone: 'proj' },
	};
}

/** "Monday, October 19": the first Monday after `nowMs`, in the site's zone. */
export function nextMondayLabel(nowMs, timeZone) {
	let zone = timeZone || undefined;
	try {
		new Intl.DateTimeFormat('en-US', { timeZone: zone });
	} catch (e) {
		// A zone this browser does not know (a stored "+05:30"): its own, rather than a card that fails to draw.
		zone = undefined;
	}
	const weekday = (ms) => new Date(ms).toLocaleDateString('en-US', { weekday: 'long', timeZone: zone });
	// Whole days from now can land on the wrong local day only across a clock change at the very edge of a day, and a
	// Monday found by its own weekday in the site's zone is still a Monday.
	let ms = nowMs;
	for (let i = 0; i < 7; i++) {
		ms += 86400000;
		if (weekday(ms) === 'Monday') break;
	}
	return new Date(ms).toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', timeZone: zone });
}
