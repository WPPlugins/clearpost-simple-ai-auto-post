/**
 * Results: the whole site over time, the pages then and now, the searches
 * tracked, then everything the agent did (mock 7.3, 7.3b).
 *
 * Results are overall and over time (Christian, 2026-10-07). No change gets a
 * verdict, a score or a measurement window here, and no number is credited to
 * one change. Every number is read from `GET /api/site-agent/results`
 * (`SiteAgentResults`, test-harness/parity/CONTRACT-BACKEND.md, round 9),
 * through the admin-ajax proxy in includes/work-feed.php. The words around the
 * numbers are written here.
 *
 * Results never asks for anything: a change that needs her points to the
 * Dashboard, where its buttons are. Revert and Undo stay on every live change.
 */

import React, { useState, useEffect, useCallback, useContext, useRef } from 'react';
import { markedLine, safeHref, HoverChart, setTrackedSearches, normSearch, ratePer100, linkNames, sourceLinks, Boundary, linkedActionId, mount } from './agent-ui';

const config = window.saiapWorkFeed || {};
// Results' own words, printed by includes/work-feed.php so translators see them (the template claim, 2.1.70).
const { i18n = {} } = config;

// ---------------------------------------------------------------------------
// The WP AJAX proxies. The licence key stays server-side.
// ---------------------------------------------------------------------------

function postAjax(action, fields, nonce) {
	const body = new FormData();
	body.append('action', action);
	body.append('nonce', nonce || config.nonce);
	Object.keys(fields || {}).forEach((k) => body.append(k, fields[k]));
	return fetch(config.ajaxurl, { method: 'POST', body })
		.then((r) => r.json())
		.then((res) => {
			if (!res || !res.success) {
				const data = res && res.data;
				const err = new Error((data && (data.note || data.message)) || (i18n.requestFailed || 'Request failed'));
				err.payload = data || null;
				throw err;
			}
			return res.data;
		});
}

const loadResults = () => postAjax('saiap_results_load', {});
const sendDecision = (actionId, decision, from) => postAjax('saiap_work_feed_decide', { action_id: actionId, decision, ...(from ? { from } : {}) });
const setTracking = (keyword, tracked) => postAjax('saiap_results_track', { keyword, tracked: tracked ? 'true' : 'false' });

// ---------------------------------------------------------------------------
// Words for numbers and dates
// ---------------------------------------------------------------------------

const n0 = (v) => Math.round(Number(v) || 0).toLocaleString('en-US');
/** A position on Google: 12.3, 14, 8.6. */
const spot = (v) => String(Math.round(Number(v) * 10) / 10);
const has = (v) => v !== null && v !== undefined;

// The calendar's own names, not the browser's zone or locale: printed by the layer, one list per shape.
const MONTHS = i18n.months && i18n.months.length === 12 ? i18n.months : ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const DAYS = i18n.daysShort && i18n.daysShort.length === 7 ? i18n.daysShort : ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const DAYS_LONG = i18n.daysLong && i18n.daysLong.length === 7 ? i18n.daysLong : ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

/** 'YYYY-MM-DD' as a UTC date, so a calendar day never shifts with the browser's zone. */
function ymd(s) {
	const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(s || ''));
	return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])) : null;
}
const monthDay = (s) => {
	const d = ymd(s);
	return d ? `${MONTHS[d.getUTCMonth()]} ${d.getUTCDate()}` : '';
};
const dayMonthDay = (s) => {
	const d = ymd(s);
	return d ? `${DAYS[d.getUTCDay()]} ${MONTHS[d.getUTCMonth()]} ${d.getUTCDate()}` : '';
};
const weekdayShort = (s) => {
	const d = ymd(s);
	return d ? DAYS[d.getUTCDay()] : '';
};
const weekdayLong = (s) => {
	const d = ymd(s);
	return d ? DAYS_LONG[d.getUTCDay()] : '';
};
/** Today on the site's own clock, YYYY-MM-DD. */
function siteToday() {
	const m = siteMoment(new Date().toISOString());
	return m ? m.day : new Date().toISOString().slice(0, 10);
}
/**
 * A day as a sentence says it: "Thursday" within six days of today, else "Thu Feb 12". A bare weekday
 * weeks away reads as this week (pilot defect 6, 2026-10-22).
 */
function dayWords(s) {
	const d = ymd(s);
	const t = ymd(siteToday());
	if (!d || !t) return '';
	return Math.abs(Math.round((d - t) / 86400000)) <= 6 ? weekdayLong(s) : dayMonthDay(s);
}
/** "Aug 29 to Sep 4", "Sep 5 to 11". */
function weekRange(start, end) {
	const a = ymd(start);
	const b = ymd(end);
	if (!a || !b) return '';
	return (i18n.weekRangeTo || '%1$s to %2$s')
		.replace('%1$s', monthDay(start))
		.replace('%2$s', a.getUTCMonth() === b.getUTCMonth() ? b.getUTCDate() : monthDay(end));
}

/** A moment in the site's own time zone: { day: 'YYYY-MM-DD', clock: '10:19 AM' }. */
function siteMoment(iso) {
	const d = new Date(iso);
	if (!iso || Number.isNaN(d.getTime())) return null;
	const opts = { year: 'numeric', month: '2-digit', day: '2-digit', hour: 'numeric', minute: '2-digit', hour12: true };
	if (config.timezone) opts.timeZone = config.timezone;
	let parts;
	try {
		parts = new Intl.DateTimeFormat('en-US', opts).formatToParts(d);
	} catch (e) {
		delete opts.timeZone;
		parts = new Intl.DateTimeFormat('en-US', opts).formatToParts(d);
	}
	const p = {};
	parts.forEach((x) => {
		p[x.type] = x.value;
	});
	return { day: `${p.year}-${p.month}-${p.day}`, clock: `${p.hour}:${p.minute} ${String(p.dayPeriod || '').toUpperCase()}` };
}

/** Within the last week, the day and the time ("Fri, 10:19 AM"); else the date ("Sep 25"). */
function recent(iso) {
	return Date.now() - new Date(iso).getTime() < 7 * 86400000;
}
function sinceWords(iso) {
	const m = siteMoment(iso);
	if (!m) return '';
	return recent(iso) ? `${DAYS[ymd(m.day).getUTCDay()]}, ${m.clock}` : monthDay(m.day);
}

/**
 * The pages Results' lines name, each with its link (the read's `links`, Christian 2026-10-27: every mention links).
 */
const PageLinks = React.createContext([]);

/**
 * **bold** leads in the backend's words, each page they name a link to it, and, with `goes`, each count they name a
 * link to what it counts (markedLine: one list of marks).
 */
function Inline({ text, goes, onGo }) {
	const goLink = (go, children, key) => (
		<GoLink key={key} go={go} onGo={onGo}>
			{children}
		</GoLink>
	);
	return <>{markedLine(text, { links: useContext(PageLinks), goes, goLink: goes ? goLink : null })}</>;
}

/** Where a link into the Dashboard chat goes, with a change attached to the reply box. */
function chatUrl(label, actionId) {
	const base = config.dashboardUrl || 'admin.php?page=saiap&tab=home';
	const q = `&cp_about=${encodeURIComponent(label)}${actionId ? `&cp_about_action=${encodeURIComponent(actionId)}` : ''}`;
	return base + q;
}
function dashboardAt(actionId) {
	return `${config.dashboardUrl || 'admin.php?page=saiap&tab=home'}#cp-action-${encodeURIComponent(actionId)}`;
}

// ---------------------------------------------------------------------------
// The whole site, over time
// ---------------------------------------------------------------------------

function niceStep(raw) {
	const pow = 10 ** Math.floor(Math.log10(Math.max(raw, 1)));
	return [1, 2, 2.5, 5, 10].map((m) => m * pow).find((s) => s >= raw) || 10 * pow;
}
const firstOfMonth = (d) => new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), 1));
const addMonths = (d, n) => new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n, 1));

/**
 * Measured clicks as one solid line over the target band. The band starts the
 * day she started and widens to the target month; it is a projection and is
 * drawn as one, never as a measurement.
 */
function SiteChart({ site, startedOn, gscConnected }) {
	const series = (site.series || []).filter((p) => ymd(p.date) && has(p.clicks_28d));
	const target = site.target;
	// D20 (Christian, 2026-10-14): impressions as a gray line on their own scale at the right; the band stays on clicks.
	const impr = series.filter((p) => has(p.impressions_28d));
	const W = 780;
	const H = 210;
	const L = 34;
	const R = impr.length ? 74 : 40;
	const T = 10;
	const B = 20;
	// No numbers at all: say why, not an empty axis of months (pilot defect 7).
	if (!series.length) {
		// Not connected: one big Connect, the same Search Console start as Settings, straight from here (Christian, 2026-11-09).
		if (gscConnected === false) {
			return (
				<div className="cp-chart-empty" data-cp="chart.empty">
					<p data-cp="chart.label">{i18n.chartEmptyDisconnected || "Search Console isn't connected, so I have no clicks to show. Connect it and they show here."}</p>
					{config.gscConnectUrl ? (
						<a className="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" href={config.gscConnectUrl}>
							{i18n.connect || 'Connect'}
						</a>
					) : null}
				</div>
			);
		}
		return (
			<p className="cp-chart-empty" data-cp="chart.label">
				{i18n.chartEmptyNoNumbers || 'No Search Console numbers yet. They show here once Google has a full 28 days.'}
			</p>
		);
	}
	const first = ymd(series[0].date);
	if (!first) return null;
	const lastDay = ymd(series.length ? series[series.length - 1].date : startedOn);
	const x0 = firstOfMonth(first);
	// Without a target band the chart ends with the data, not on an empty month after it (pilot defect 7). With one,
	// it ends on the target date, where the band reaches the target.
	const x1 = target && ymd(target.by) ? ymd(target.by) : lastDay;
	const span = Math.max(1, x1 - x0);
	const x = (d) => L + ((Math.min(Math.max(d - x0, 0), span)) * (W - L - R)) / span;
	const base = has(site.baseline_clicks_28d) ? site.baseline_clicks_28d : series.length ? series[series.length - 1].clicks_28d : 0;
	const values = series.map((p) => p.clicks_28d).concat(target ? [target.low, target.high, base] : []);
	const lo = Math.min(...values);
	const hi = Math.max(...values);
	const pad = Math.max((hi - lo) * 0.15, 10);
	// Clicks are never below zero, so neither is the scale (pilot defect 7).
	const ymin = Math.max(0, lo - pad);
	const ymax = hi + pad;
	const y = (v) => T + (H - T - B) * (1 - (v - ymin) / (ymax - ymin));
	const step = niceStep((ymax - ymin) / 4);
	const ticks = [];
	for (let v = Math.ceil(ymin / step) * step; v <= ymax; v += step) ticks.push(v);
	const months = [];
	for (let d = x0; d <= x1; d = addMonths(d, 1)) months.push(d);
	// The first month starts before the first point: its label sits at the left edge, on the data.
	// The impressions scale: whole ten-thousands around the line, a label every 5,000 inside them.
	const iv = impr.map((p) => p.impressions_28d);
	const imin = iv.length ? Math.max(0, Math.floor((Math.min(...iv) - 5000) / 10000) * 10000) : 0;
	const imax = iv.length ? Math.max(imin + 10000, Math.ceil(Math.max(...iv) / 10000) * 10000) : 1;
	const yi = (v) => T + (H - T - B) * (1 - (v - imin) / (imax - imin));
	const iticks = [];
	for (let v = imin + 5000; v < imax; v += 5000) iticks.push(v);
	const label = (t, props) => (
		<text data-cp="chart.label" {...props}>
			{t}
		</text>
	);

	let band = null;
	let bandAt = () => null;
	const start = ymd(startedOn);
	if (target && start) {
		// Slow at first, then climbing: new posts take months to rank. The backend's own rule (results.ts targetBandOn,
		// t squared from her start to the target date), so the band drawn, the tip and the agent's "the path to it runs
		// from about 1,250 to 1,330" are one number.
		const pts = [];
		for (let d = start; d < x1; d = new Date(d.getTime() + 7 * 86400000)) pts.push(d);
		pts.push(x1);
		const at = (d, end) => base + (end - base) * Math.pow(Math.min(Math.max((d - start) / Math.max(1, x1 - start), 0), 1), 2);
		bandAt = (d) => (d >= start && d <= x1 ? { low: at(d, target.low), high: at(d, target.high) } : null);
		const top = pts.map((d) => `${x(d).toFixed(1)},${y(at(d, target.high)).toFixed(1)}`);
		const bottom = pts.map((d) => `${x(d).toFixed(1)},${y(at(d, target.low)).toFixed(1)}`);
		band = (
			<>
				<polygon points={top.concat(bottom.slice().reverse()).join(' ')} fill="rgba(99,102,241,0.12)" />
				<polyline points={top.join(' ')} fill="none" stroke="#4F46E5" strokeWidth="1.2" strokeDasharray="4 3" opacity=".7" />
				<polyline points={bottom.join(' ')} fill="none" stroke="#4F46E5" strokeWidth="1.2" strokeDasharray="4 3" opacity=".7" />
				{label(n0(target.high), { x: (x(x1) + 5).toFixed(1), y: (y(target.high) + 3).toFixed(1), fontSize: '10', fontWeight: '600', fill: '#4F46E5' })}
				{label(n0(target.low), { x: (x(x1) + 5).toFixed(1), y: (y(target.low) + 3).toFixed(1), fontSize: '10', fontWeight: '600', fill: '#4F46E5' })}
			</>
		);
	}
	// Early days (may still change) end the line dotted, on hollow points; the label sits on the last settled point.
	const settled = series.filter((p) => !p.early);
	const early = series.filter((p) => p.early);
	const last = settled.length ? settled[settled.length - 1] : series[series.length - 1];
	const line = (pts, yf, stroke, sw, r, key) => {
		const solid = pts.filter((p) => !p.early);
		const tail = solid.length ? [solid[solid.length - 1]].concat(pts.filter((p) => p.early)) : [];
		const end = solid[solid.length - 1];
		return (
			<React.Fragment key={key}>
				<polyline points={solid.map((p) => `${x(ymd(p.date)).toFixed(1)},${yf(p).toFixed(1)}`).join(' ')} fill="none" stroke={stroke} strokeWidth={sw} strokeLinejoin="round" />
				{tail.length > 1 ? <polyline points={tail.map((p) => `${x(ymd(p.date)).toFixed(1)},${yf(p).toFixed(1)}`).join(' ')} fill="none" stroke={stroke} strokeWidth={sw} strokeDasharray="2 2" /> : null}
				{end ? <circle cx={x(ymd(end.date)).toFixed(1)} cy={yf(end).toFixed(1)} r={r} fill={stroke} stroke="#fff" strokeWidth="1.5" /> : null}
				{pts.filter((p) => p.early).map((p) => (
					<circle key={p.date} cx={x(ymd(p.date)).toFixed(1)} cy={yf(p).toFixed(1)} r={r} fill="#fff" stroke={stroke} strokeWidth="1.5" />
				))}
			</React.Fragment>
		);
	};
	const lastEarly = early[early.length - 1];
	// What hovering a day reads (Christian, 2026-10-28): the numbers the chart draws there, nothing else.
	const read = series.map((p) => {
		const d = ymd(p.date);
		const b = bandAt(d);
		const rows = [(i18n.hoverClicks || '%1$s clicks, last 28 days').replace('%1$s', n0(p.clicks_28d))];
		if (has(p.impressions_28d)) rows.push((i18n.impressions || '%1$s impressions').replace('%1$s', n0(p.impressions_28d)));
		if (b) rows.push((i18n.hoverTarget || 'Target, a projection: %1$s to %2$s').replace('%1$s', n0(b.low)).replace('%2$s', n0(b.high)));
		return { x: x(d), date: p.date, early: !!p.early, rows };
	});
	return (
		<HoverChart w={W} h={H} top={T} bottom={H - B} points={read} label={i18n.chartAria || 'Clicks and impressions from Google, day by day. Use the arrow keys to read each day.'} earlyWord={i18n.legendEarly || 'Early, may still change'}>
			{ticks.map((v) => (
				<React.Fragment key={`t${v}`}>
					<line x1={L} x2={W - R + 4} y1={y(v).toFixed(1)} y2={y(v).toFixed(1)} stroke="#F1F2F4" />
					{label(n0(v), { x: L - 5, y: (y(v) + 3.5).toFixed(1), textAnchor: 'end', fontSize: '9.5', fill: '#9CA3AF' })}
				</React.Fragment>
			))}
			{iticks.map((v) => (
				<React.Fragment key={`i${v}`}>{label(n0(v), { x: W - 2, y: (yi(v) + 3.5).toFixed(1), textAnchor: 'end', fontSize: '9.5', fill: '#9CA3AF' })}</React.Fragment>
			))}
			{months.map((d) => (
				<React.Fragment key={`m${d.getTime()}`}>
					{label(MONTHS[d.getUTCMonth()], { x: x(d).toFixed(1), y: H - 5, textAnchor: 'middle', fontSize: '9.5', fill: '#9CA3AF' })}
				</React.Fragment>
			))}
			{band}
			{series.length ? (
				<>
					{impr.length ? line(impr, (p) => yi(p.impressions_28d), '#9CA3AF', 1.6, 2.8, 'impr') : null}
					{line(series, (p) => y(p.clicks_28d), '#111827', 2, 3.5, 'clicks')}
					{label(n0(last.clicks_28d), { x: x(ymd(last.date)).toFixed(1), y: (y(last.clicks_28d) - 9).toFixed(1), textAnchor: 'middle', fontSize: '10', fontWeight: '600', fill: '#111827' })}
					{lastEarly
						? label((i18n.earlyLabel || '%1$s, early: %2$s').replace('%1$s', weekdayShort(lastEarly.date)).replace('%2$s', n0(lastEarly.clicks_28d)), { x: (x(ymd(lastEarly.date)) + 7).toFixed(1), y: (y(lastEarly.clicks_28d) + 14).toFixed(1), fontSize: '9.5', fill: '#6B7280' })
						: null}
				</>
			) : null}
		</HoverChart>
	);
}

function gainWorthWords(g) {
	const w = g.value_words || null;
	const noun = w ? w.noun : i18n.worthNoun || 'customer';
	const nouns = w ? w.nouns : i18n.worthNouns || 'customers';
	const lo = g.customers_low;
	const hi = g.customers_high;
	const who =
		lo === hi
			? (i18n.worthAbout || 'About %1$s more %2$s a month').replace('%1$s', lo).replace('%2$s', lo === 1 ? noun : nouns)
			: hi - lo === 1
			? (i18n.worthAboutOr || 'About %1$s or %2$s more %3$s a month').replace('%1$s', lo).replace('%2$s', hi).replace('%3$s', nouns)
			: (i18n.worthAboutTo || 'About %1$s to %2$s more %3$s a month').replace('%1$s', lo).replace('%2$s', hi).replace('%3$s', nouns);
	const rate = ratePer100(g.buy_rate < 1 ? g.buy_rate : g.buy_rate / 100);
	const head = `${who}, ${(i18n.worthHead || 'roughly $%1$s a month in lifetime value.').replace('%1$s', n0(g.lifetime))}`;
	if (w && w.rate && w.sale) {
		const line = (i18n.worthLine || 'about %1$s in 100 visitors %2$s').replace('%1$s', rate).replace('%2$s', w.buy);
		const said =
			w.rate.kind === 'assumption'
				? (i18n.worthAssumption || 'My assumption: %1$s.').replace('%1$s', line)
				: (i18n.worthSaid || '%1$s, %2$s.').replace('%1$s', line.charAt(0).toUpperCase() + line.slice(1)).replace('%2$s', w.rate.from);
		// The worth is the sale times its repeats, so each part keeps its own source.
		const sale = g.sale_value ? (i18n.worthSale || '$%1$s %2$s (%3$s)').replace('%1$s', n0(g.sale_value)).replace('%2$s', w.each).replace('%3$s', w.sale.from) : w.sale.from;
		return `${head} ${said} ${(i18n.worthSentence || 'A %1$s is worth about $%2$s: %3$s%4$s.')
			.replace('%1$s', noun)
			.replace('%2$s', n0(g.customer_worth))
			.replace('%3$s', sale)
			.replace('%4$s', w.repeat ? (i18n.worthRepeat || ', %1$s').replace('%1$s', w.repeat) : '')}`;
	}
	const basis = (i18n.worthBasis || '%1$s in 100 visitors buy, a customer is worth $%2$s.').replace('%1$s', rate).replace('%2$s', n0(g.customer_worth));
	return `${head} ${
		g.assumed ? (i18n.worthAssumed || 'My assumption: %1$s').replace('%1$s', basis) : (i18n.worthTold || 'From what you told me: %1$s').replace('%1$s', basis)
	}`;
}

/** The 28 days a total covers, in words: "last 28 days, Oct 4 to Oct 31". */
function windowWords(dataTo) {
	const end = ymd(dataTo);
	if (!end) return '';
	const from = new Date(end.getTime() - 27 * 86400000).toISOString().slice(0, 10);
	return (i18n.windowWords || 'last 28 days, %1$s to %2$s').replace('%1$s', monthDay(from)).replace('%2$s', monthDay(dataTo));
}

function ResultsHead({ data }) {
	const links = useContext(PageLinks);
	const site = data.site || {};
	const target = site.target;
	const since = site.since_start;
	// The newest early day the chart draws, when there is one: those days are not in the Now number yet.
	const earlyTo = (site.series || []).filter((p) => p.early).map((p) => p.date).sort().pop() || null;
	return (
		<div className="cp-rhead">
			<div className="cp-rhead__chart" id="cp-results-chart" data-cp="results.chart">
				<h2 data-cp="results.h">{i18n.headChartTitle || 'CLICKS AND IMPRESSIONS FROM GOOGLE, LAST 28 DAYS'}</h2>
				<SiteChart site={site} startedOn={data.started_on} gscConnected={data.gsc_connected} />
				<div className="cp-target__leg" data-cp="chart.legend">
					{(site.series || []).length ? (
						<span data-cp="legend">
							<i className="m" />
							{i18n.legendClicks || 'Clicks, measured'}
						</span>
					) : null}
					{target ? (
						<span data-cp="legend">
							<i className="p" />
							{i18n.legendTarget || 'Your target, a projection'}
						</span>
					) : null}
					{(site.series || []).some((p) => has(p.impressions_28d)) ? (
						<span data-cp="legend">
							<i className="i" />
							{i18n.legendImpressions || 'Impressions, right scale'}
						</span>
					) : null}
					{(site.series || []).some((p) => p.early) ? (
						<span data-cp="legend">
							<i className="e" />
							{i18n.legendEarly || 'Early, may still change'}
						</span>
					) : null}
				</div>
			</div>
			<div className="cp-rhead__side">
				<div className="cp-rstat" data-cp="results.stat">
					<small>
						{i18n.statNow || 'Now'}
						<em>
							{data.data_to
								? windowWords(data.data_to)
								: data.gsc_connected === false
								? i18n.statSourceDisconnected || 'Search Console, not connected'
								: i18n.statSource || 'Search Console'}
						</em>
					</small>
					{has(site.clicks_28d) ? (
						<b>
							{n0(site.clicks_28d)}
							<span className="cp-rstat__unit">{site.clicks_28d === 1 ? i18n.click || 'click' : i18n.clicks || 'clicks'}</span>
							{has(since) ? <span>{(i18n.sinceStarted || '%1$s%2$s since you started').replace('%1$s', since < 0 ? '-' : '+').replace('%2$s', n0(Math.abs(since)))}</span> : null}
						</b>
					) : (
						<b>
							<span>{i18n.noNumbersYet || 'No numbers yet'}</span>
						</b>
					)}
					{has(site.impressions_28d) && has(site.clicks_28d) ? (
						<span className="cp-rstat__impr">
							{(i18n.impressions || '%1$s impressions').replace('%1$s', n0(site.impressions_28d))}
							{has(site.baseline_impressions_28d)
								? (i18n.impressionsChange || ', %1$s from %2$s')
										.replace('%1$s', site.impressions_28d < site.baseline_impressions_28d ? i18n.impressionsDown || 'down' : i18n.impressionsUp || 'up')
										.replace('%2$s', n0(site.baseline_impressions_28d))
								: ''}
						</span>
					) : null}
					{/* What the number counts and from where (Christian, 2026-10-28: he could not tell what 125 was). */}
					{data.data_to && has(site.clicks_28d) ? (
						<span className="cp-rstat__src" data-cp="results.src">
							{(i18n.statSrc || 'From Search Console, through %1$s.').replace('%1$s', monthDay(data.data_to))}
							{earlyTo && earlyTo > data.data_to
								? ` ${(i18n.earlyNotCounted || 'Early days to %1$s not counted yet.').replace('%1$s', monthDay(earlyTo))}`
								: ''}
						</span>
					) : null}
				</div>
				{site.gain_worth ? (
					<div className="cp-rstat cp-rstat--say cp-rstat--worth" data-cp="results.stat" data-cp-state="say">
						{linkNames(gainWorthWords(site.gain_worth), sourceLinks(site.gain_worth.value_words), 'gain')}
					</div>
				) : null}
				{target ? (
					<div className="cp-rstat" data-cp="results.stat">
						<small>
							{(i18n.targetBy || 'Target by %1$s').replace('%1$s', monthDay(target.by))}{' '}
							<em>
								<span className="cp-pill cp-pill--proj" data-cp="pill" data-cp-state="proj">
									{i18n.pillProjection || 'Projection'}
								</span>
							</em>
						</small>
						<b>{(i18n.targetRange || '%1$s to %2$s').replace('%1$s', n0(target.low)).replace('%2$s', n0(target.high))}</b>
					</div>
				) : null}
				{!target && has(site.clicks_28d) ? (
					// No target yet: its place says how to set one, instead of an empty column (pilot, 2026-10-28).
					<div className="cp-rstat cp-rstat--say" data-cp="results.stat" data-cp-state="say">
						<small>{i18n.targetLabel || 'Target'}</small>
						{i18n.targetNotSet ||
							"Not set yet. Tell me in the chat how many clicks a month you want, and by when, and I'll draw the path to it on this chart and say how it's going."}{' '}
						<a href={chatUrl(i18n.aboutYourTarget || 'About: your target')} data-cp="btn" data-cp-state="link">
							{i18n.setTargetLink || 'Set a target in the chat'}
						</a>
					</div>
				) : null}
				{site.say ? (
					<div className="cp-rstat cp-rstat--say" data-cp="results.stat" data-cp-state="say">
						<PageLinks.Provider value={[...links, ...(site.say_links || [])]}>
							<Inline text={site.say} />
						</PageLinks.Provider>
					</div>
				) : null}
			</div>
		</div>
	);
}

// ---------------------------------------------------------------------------
// One sentence of counts, then the pages then and now
// ---------------------------------------------------------------------------

/**
 * Where a count in the summary opens (the backend's `go`, set in code from the words; Christian, 2026-10-28: "all of
 * these should be links"): the Dashboard's waiting cards of a kind, this page's log of a kind or its chart, or a page
 * in her WordPress (a draft's editor). Null: nowhere this page knows.
 */
function goHref(go) {
	if (!go) return null;
	const dash = config.dashboardUrl || 'admin.php?page=saiap&tab=home';
	if (go.to === 'waiting') return `${dash}&cp_waiting=${encodeURIComponent(go.kind || 'all')}`;
	if (go.to === 'log') return `?page=saiap&tab=results&kind=${encodeURIComponent(go.kind)}#cp-log`;
	if (go.to === 'chart') return '#cp-results-chart';
	if (go.to === 'page') return safeHref(go.url);
	return null;
}

/** A count that opens what it counts. On this page (the log, the chart) it moves there without a reload. */
function GoLink({ go, onGo, children }) {
	const href = goHref(go);
	if (!href) return <>{children}</>;
	const here = go.to === 'log' || go.to === 'chart';
	return (
		<a
			className="cp-sumgo"
			data-cp="sum.go"
			href={href}
			{...(go.to === 'page' ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
			onClick={
				here && onGo
					? (ev) => {
							ev.preventDefault();
							onGo(go);
						}
					: undefined
			}
		>
			{children}
		</a>
	);
}

/** One chip: the value bold, then the label. It opens what it counts (`go`), else a page on her site in a new tab. */
function Chip({ chip, onGo }) {
	const words = (
		<>
			{chip.value ? <b>{chip.value}</b> : null}
			{chip.value && chip.label ? ' ' : null}
			{chip.label}
		</>
	);
	return (
		<span data-cp="sum.item">
			{goHref(chip.go) ? (
				<GoLink go={chip.go} onGo={onGo}>
					{words}
				</GoLink>
			) : safeHref(chip.link) ? (
				<a href={safeHref(chip.link)} target="_blank" rel="noopener noreferrer">
					{words}
				</a>
			) : (
				words
			)}
		</span>
	);
}

/** The counts of one line of the summary, in order (a backend before `in`: every count, for either line). */
function goesIn(summary, where) {
	const goes = Array.isArray(summary.goes) ? summary.goes : [];
	return goes.filter((g) => g && (!g.in || g.in === where));
}

function Summary({ summary, onGo }) {
	if (!summary || !summary.headline) return null;
	// The agent's chips (label, value, link: FEAT-AgentWritesAllCopy); a backend that sends only items, those.
	const chips = Array.isArray(summary.chips) ? summary.chips.filter((c) => c && (c.value || c.label)) : [];
	return (
		<div className="cp-sum" data-cp="sum">
			<h2 data-cp="sum.h"><Inline text={summary.headline} goes={goesIn(summary, 'headline')} onGo={onGo} /></h2>
			{summary.line ? <p data-cp="sum.p"><Inline text={summary.line} goes={goesIn(summary, 'line')} onGo={onGo} /></p> : null}
			{chips.length ? (
				<div className="cp-sum__have">
					{chips.map((c, i) => (
						<Chip key={i} chip={c} onGo={onGo} />
					))}
				</div>
			) : summary.items && summary.items.length ? (
				<div className="cp-sum__have">
					{summary.items.map((t, i) => (
						<span key={i} data-cp="sum.item">
							<Inline text={t} />
						</span>
					))}
				</div>
			) : null}
		</div>
	);
}

function changeLine(p) {
	const m = siteMoment(p.changed_at);
	const when = m ? `${dayMonthDay(m.day)}${recent(p.changed_at) ? `, ${m.clock}` : ''}` : '';
	let words;
	if (p.change === 'post') words = (i18n.changeNewPost || 'New post, published %1$s').replace('%1$s', when);
	else if (p.existing_post_year)
		words = (i18n.changeRewrittenYear || 'Your %1$s post, rewritten %2$s')
			.replace('%1$s', p.existing_post_year)
			.replace('%2$s', when);
	else words = (i18n.changeRewritten || 'Rewritten %1$s').replace('%1$s', when);
	return p.keyword ? `${words} ${(i18n.forKeyword || '· for %1$s').replace('%1$s', p.keyword)}` : words;
}

function Pages({ pages, foot, dataTo, latest }) {
	if (!pages || !pages.length) return null;
	const notShown = i18n.notShown || 'Not shown';
	const newPage = i18n.newPage || 'New page';
	const later = (p) =>
		p.in_google === false ? i18n.notInGoogleYet || 'Not in Google yet' : p.numbers_on ? weekdayLong(p.numbers_on) || p.numbers_on : notShown;
	// D20: an early reading says so ("Sat, early: 10.6"); impressions sit under each clicks figure.
	const earlyDay = latest && dataTo && latest > dataTo ? weekdayShort(latest) : '';
	const early = (p, v) =>
		p.now && p.now.early && earlyDay ? (i18n.earlyLabel || '%1$s, early: %2$s').replace('%1$s', earlyDay).replace('%2$s', v) : v;
	const shown = (o) =>
		o && has(o.impressions) ? <small className="cp-pages__impr">{(i18n.impressions || '%1$s impressions').replace('%1$s', n0(o.impressions))}</small> : null;
	const cells = (p) => {
		const before = p.before
			? [has(p.before.clicks) ? n0(p.before.clicks) : notShown, has(p.before.position) ? spot(p.before.position) : notShown]
			: [newPage, newPage];
		const now = p.now
			? [has(p.now.clicks) ? early(p, n0(p.now.clicks)) : notShown, has(p.now.position) ? early(p, spot(p.now.position)) : notShown]
			: [later(p), later(p)];
		return [
			[before[0], shown(p.before)],
			[now[0], shown(p.now)],
			[before[1], null],
			[now[1], null],
		];
	};
	const any = pages.some((p) => p.now && !p.now.early);
	return (
		<div className="cp-pages">
			<div className="cp-pages__h">
				<h3>{i18n.pagesHeading || 'Your pages, then and now'}</h3>
				<span>
					{(any
						? (i18n.pagesWindow28 || 'Search Console, settled days, last 28 days to %1$s')
						: (i18n.pagesWindow || 'Search Console, settled days to %1$s')
					).replace('%1$s', dayMonthDay(dataTo))}
					{earlyDay ? (i18n.pagesEarly || ', %1$s early').replace('%1$s', weekdayLong(latest)) : ''}
				</span>
			</div>
			<table className="cp-table">
				<tbody>
					<tr data-cp="table.row">
						<th>{i18n.thPage || 'Page'}</th>
						<th className="n">
							{i18n.thClicksBefore || 'Clicks, 28 days before the change'}
							<small className="cp-pages__thsub">{i18n.thAndImpressions || 'and impressions'}</small>
						</th>
						<th className="n">
							{i18n.thClicksNow || 'Clicks, last 28 days'}
							<small className="cp-pages__thsub">{i18n.thAndImpressions || 'and impressions'}</small>
						</th>
						<th className="n">{i18n.thPositionBefore || 'Position on Google, before'}</th>
						<th className="n">{i18n.thPositionNow || 'Position on Google, now'}</th>
					</tr>
					{pages.map((p) => (
						<tr key={p.action_id} data-cp="table.row">
							<td>
								<b>{p.title}</b>
								<small>{changeLine(p)}</small>
							</td>
							{cells(p).map((c, i) => (
								<td key={i} className="n">
									{c[0]}
									{c[1]}
								</td>
							))}
						</tr>
					))}
				</tbody>
			</table>
			{foot ? <div className="cp-pages__foot"><Inline text={foot} /></div> : null}
		</div>
	);
}

// ---------------------------------------------------------------------------
// Searches I track for you (moved here from the Dashboard)
// ---------------------------------------------------------------------------

/** 30 days of daily spots, #1 at the top, one neutral grey. */
function Spark({ days }) {
	const pts = (days || []).map((d, i) => [i, d.position]).filter((p) => has(p[1]));
	if (!pts.length) {
		return (
			<span className="cp-ranks__none" data-cp="ranks.none">
				&ndash;
			</span>
		);
	}
	const w = 110;
	const h = 26;
	const n = Math.max(2, (days || []).length);
	const vals = pts.map((p) => p[1]);
	const mid = (Math.min(...vals) + Math.max(...vals)) / 2;
	const sp = Math.max(6, Math.max(...vals) - Math.min(...vals) + 1);
	const lo = mid - sp / 2;
	const x = (i) => 2 + (i * (w - 4)) / (n - 1);
	const y = (p) => 2 + ((p - lo) * (h - 4)) / sp;
	const last = pts[pts.length - 1];
	return (
		<svg viewBox={`0 0 ${w} ${h}`} width={w} height={h} aria-hidden="true">
			<polyline points={pts.map((p) => `${x(p[0]).toFixed(1)},${y(p[1]).toFixed(1)}`).join(' ')} fill="none" stroke="#6B7280" strokeWidth="1.5" strokeLinejoin="round" />
			<circle cx={x(last[0]).toFixed(1)} cy={y(last[1]).toFixed(1)} r="2.2" fill="#111827" />
		</svg>
	);
}

function changeWords(r) {
	if (!has(r.position) || r.position_from === 'rank_tracker') return '–';
	if (r.first_shown_on) return (i18n.shownSince || 'Shown since %1$s').replace('%1$s', monthDay(r.first_shown_on));
	if (!has(r.start_position)) return '–';
	const d = Math.round((r.start_position - r.position) * 10) / 10;
	if (d === 0) return i18n.changeSamePlace || 'Same place';
	const places = Math.abs(d);
	return (i18n.changePlaces || '%1$s %2$s %3$s')
		.replace('%1$s', places)
		.replace('%2$s', places === 1 ? i18n.place || 'place' : i18n.places || 'places')
		.replace('%3$s', d > 0 ? i18n.higher || 'higher' : i18n.lower || 'lower');
}

/** Why a search is on the list: we fill it, she never picks (Christian, 2026-10-28). */
const SOURCE_WORDS = {
	plan: i18n.sourcePlan || 'In your plan',
	asked: i18n.sourceAsked || 'You asked',
	tracker: i18n.sourceTracker || 'Rank tracker',
	search_console: i18n.sourceSearchConsole || 'From Search Console',
};
/** Rows shown before "Show all". */
const RANKS_SHOWN = 15;

/** The search a keyword chip in the chat linked to (`&search=`, agent-ui.js trackedSearchHref), lower case. */
const linkedSearch = normSearch(new URLSearchParams(window.location.search).get('search'));

function Ranks({ ranks, onToggle, busy, gscConnected }) {
	const rows = (ranks && ranks.rows) || [];
	const linkedAt = linkedSearch ? rows.findIndex((r) => normSearch(r.keyword) === linkedSearch) : -1;
	// Opened from a search named in the chat: its row is shown (past the first 15 too) and brought into view once.
	const [all, setAll] = useState(linkedAt >= RANKS_SHOWN);
	const shownLinked = useRef(false);
	useEffect(() => {
		if (linkedAt < 0 || shownLinked.current) return;
		shownLinked.current = true;
		const el = document.querySelector(`[data-cp-search="${CSS.escape(linkedSearch)}"]`);
		if (el) el.scrollIntoView({ block: 'center' });
	}, [linkedAt]);
	if (!ranks) return null;
	const numbersOn = ranks.numbers_on;
	// The 30 days the lines show, ending on the newest settled day (or the early one when a reading is early).
	const endDay = ranks.early_from && ranks.latest ? ranks.latest : ranks.data_to;
	const firstDay = rows.length && ymd(endDay)
		? new Date(ymd(endDay).getTime() - 29 * 86400000).toISOString().slice(0, 10)
		: null;
	const stopped = ranks.stopped || 0;
	const lead =
		(i18n.ranksTrackLead || 'I track every search your plan aims at and the searches Google already shows your pages for, %1$s in all')
			.replace('%1$s', ranks.tracked) +
		(stopped ? (i18n.ranksStopped || ', and %1$s you stopped').replace('%1$s', stopped) : '') +
		'.';
	const bounce = i18n.ranksBounce || "Positions bounce from day to day; the line shows each day's reading";
	const foot = ranks.early_from && ranks.latest
		? `${lead} ${bounce}. ${(i18n.ranksEarlyLine || "%1$s's positions are early and may still change; the change in places starts once a day since you started has settled.").replace('%1$s', weekdayLong(ranks.latest))}`
		: numbersOn
		? `${lead} ${bounce}. ${(i18n.ranksFirstReadings || "The first readings since you started come with %1$s's check-in.").replace('%1$s', weekdayLong(numbersOn))}`
		: `${lead} ${bounce}${
			firstDay && ranks.data_to
				? ` ${(i18n.ranksRange || 'from %1$s to %2$s').replace('%1$s', monthDay(firstDay)).replace('%2$s', monthDay(ranks.data_to))}`
				: ''
		}. ${(i18n.ranksChangeDates || "Your pages' change dates are in the table above.")}`;
	// D20: while the newest readings are early, every spot now says so and the change in places waits for a settled day.
	const earlyDay = ranks.early_from && ranks.latest ? weekdayShort(ranks.latest) : '';
	// The position now, or why there is none; an older reading or the rank tracker's check says its day.
	const now = (r) => (has(r.position) ? spot(r.position) : numbersOn ? weekdayLong(numbersOn) : r.note || '–');
	const nowSmall = (r) => {
		if (!has(r.position)) return '';
		if (r.position_from === 'rank_tracker') return (i18n.googleCheck || 'Google check, %1$s').replace('%1$s', monthDay(r.position_on));
		if (r.position_on)
			return (i18n.onDay || 'On %1$s').replace('%1$s', monthDay(r.position_on)) + (r.early ? `, ${i18n.earlyWord || 'early'}` : '');
		return earlyDay ? `${earlyDay}, ${i18n.earlyWord || 'early'}` : '';
	};
	const shown = all ? rows : rows.slice(0, RANKS_SHOWN);
	return (
		<div className="cp-ranks" data-cp="ranks">
			<div className="cp-ranks__h">
				<h3 data-cp="ranks.h">{i18n.ranksHeading || 'Searches I track for you'}</h3>
				<span data-cp="src">
					{ranks.data_to || (earlyDay && ranks.latest)
						? (i18n.ranksSrc || 'Search Console, daily, to %1$s. Searches and difficulty from keyword research').replace(
								'%1$s',
								earlyDay ? `${dayMonthDay(ranks.latest)}, ${i18n.earlyWord || 'early'}` : dayMonthDay(ranks.data_to)
							)
						: gscConnected === false
						? i18n.ranksNotConnected || "Search Console isn't connected. Searches from keyword research"
						: i18n.ranksNoNumbers || 'No Search Console numbers yet. Searches from keyword research'}
				</span>
			</div>
			{rows.length ? (
				<table className="cp-table">
					<tbody>
						<tr data-cp="table.row">
							<th>{i18n.thSearch || 'Search'}</th>
							<th className="n">{i18n.thSearchesMonth || 'Searches a month'}</th>
							<th className="n">{i18n.thDifficulty || 'Difficulty, 0 to 100'}</th>
							<th className="n">
								{ranks.since
									? (i18n.thPositionSince || 'Position on Google, %1$s').replace('%1$s', monthDay(ranks.since))
									: i18n.thPositionBefore || 'Position on Google, before'}
							</th>
							<th className="n">{i18n.thRanksPositionNow || 'Position now'}</th>
							<th className="n">{i18n.thChange || 'Change'}</th>
							<th>{i18n.thLast30 || 'Last 30 days'}</th>
							<th>{i18n.thTrack || 'Track'}</th>
						</tr>
						{shown.map((r) => (
							<tr key={r.keyword} data-cp="table.row" data-cp-state={r.tracked ? '' : 'off'} data-cp-search={normSearch(r.keyword)}>
								<td>
									<span className="kw" data-cp="kw">
										{r.keyword}
									</span>
									{SOURCE_WORDS[r.source] ? (
										<small className="cp-ranks__why" data-cp="ranks.why">
											{SOURCE_WORDS[r.source]}
										</small>
									) : null}
								</td>
								<td className="n">{has(r.volume) ? n0(r.volume) : '–'}</td>
								<td className="n">{has(r.difficulty) ? String(r.difficulty) : '–'}</td>
								<td className="n">{has(r.start_position) ? spot(r.start_position) : r.start_note || '–'}</td>
								<td className="n">
									{now(r)}
									{nowSmall(r) ? <small className="cp-pages__impr">{nowSmall(r)}</small> : null}
								</td>
								<td className="n">{earlyDay ? '–' : changeWords(r)}</td>
								<td>
									<Spark days={r.days} />
								</td>
								<td>
									<button
										type="button"
										role="switch"
										aria-checked={r.tracked ? 'true' : 'false'}
										aria-label={(i18n.trackAria || 'Track %1$s').replace('%1$s', r.keyword)}
										className={`cp-track${r.tracked ? ' is-on' : ''}`}
										data-cp="track"
										data-cp-state={r.tracked ? 'on' : ''}
										aria-busy={busy === r.keyword ? 'true' : 'false'}
										disabled={!!busy || !!config.readOnly}
										onClick={() => onToggle(r)}
									>
										<i />
									</button>
								</td>
							</tr>
						))}
					</tbody>
				</table>
			) : (
				<p className="cp-ranks__empty" data-cp="event">
					{i18n.noTrackedSearches || "I'm not tracking any searches for you yet."}
				</p>
			)}
			{rows.length > RANKS_SHOWN ? (
				<div className="cp-ranks__more">
					<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" aria-expanded={all ? 'true' : 'false'} onClick={() => setAll(!all)}>
						{all
							? i18n.showFewer || 'Show fewer'
							: (i18n.showAllSearches || 'Show all %1$s searches').replace('%1$s', rows.length)}
					</button>
				</div>
			) : null}
			<div className="cp-ranks__foot" data-cp="ranks.foot">
				{rows.length ? foot : ''}
				<a
					className="cp-btn cp-btn--link ml"
					data-cp="btn"
					data-cp-state="link"
					href={chatUrl(i18n.aboutRanks || 'About: Searches I track for you', null) + '&cp_topic=rank_tracking'}
				>
					{i18n.askTrackAnother || 'Ask me to track another search'}
				</a>
			</div>
		</div>
	);
}

// ---------------------------------------------------------------------------
// Everything I've done
// ---------------------------------------------------------------------------

const KINDS = [
	['page_rewrite', i18n.kindPageRewrites || 'Page rewrites'],
	['post', i18n.kindPosts || 'Posts'],
	['links', i18n.kindLinks || 'Links'],
	['photos', i18n.kindPhotos || 'Photos'],
	['drafts', i18n.kindDrafts || 'Drafts'],
	['plan', i18n.kindPlan || 'Plan changes'],
	['other', i18n.kindOther || 'Other'],
];
const KIND_ICON = { page_rewrite: 'wrench', post: 'doc', links: 'link', photos: 'file', drafts: 'doc', plan: 'clock', other: 'info' };

const ICON_PATHS = {
	wrench: <path d="M10.2 2.2a3.3 3.3 0 0 0-3.9 4.4L2.2 10.7a1.4 1.4 0 0 0 2 2l4.1-4.1a3.3 3.3 0 0 0 4.4-3.9l-2 2-1.8-.4-.4-1.8z" />,
	doc: (
		<>
			<path d="M4 1.5h5.5L12 4v10.5H4z" />
			<path d="M9.5 1.5V4H12M6 7.5h4M6 10h4" />
		</>
	),
	link: (
		<>
			<path d="M6.8 9.2a2.5 2.5 0 0 0 3.5 0l2.2-2.2a2.5 2.5 0 0 0-3.5-3.5l-.9.9" />
			<path d="M9.2 6.8a2.5 2.5 0 0 0-3.5 0L3.5 9a2.5 2.5 0 0 0 3.5 3.5l.9-.9" />
		</>
	),
	file: (
		<>
			<rect x="2" y="3" width="12" height="10" rx="1.5" />
			<path d="M2.5 11l3.5-3.5 3 3 2-2 2.5 2.5" />
		</>
	),
	clock: (
		<>
			<circle cx="8" cy="8" r="6" />
			<path d="M8 4.5V8l2.5 1.5" />
		</>
	),
	undo: <path d="M5 4L2 7l3 3M2 7h7.5a3.5 3.5 0 0 1 0 7H7" />,
	info: (
		<>
			<circle cx="8" cy="8" r="6" />
			<path d="M8 7.5v3.5M8 5h.01" />
		</>
	),
};
function Ico({ name }) {
	return (
		<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
			{ICON_PATHS[name] || ICON_PATHS.info}
		</svg>
	);
}

/** "Rewrote a page", "Wrote a new post · ready to read". What it is and where it stands, never how it did. */
function kindWords(e) {
	const s = e.state;
	switch (e.kind) {
		case 'post':
			if (s === 'scheduled') return i18n.postScheduled || 'Wrote a new post · ready to read';
			if (s === 'waiting') return i18n.postWaiting || 'Wrote a new post · waiting for you';
			if (s === 'working') return i18n.postWorking || 'Writing a new post';
			if (s === 'live' || s === 'partial') return i18n.postLive || 'Published a new post';
			if (s === 'reverted') return i18n.postReverted || 'Published a new post · taken down';
			return i18n.postNotOut || 'A new post that did not go out';
		case 'page_rewrite':
			if (s === 'waiting') return i18n.rewriteWaiting || 'Rewrite a page · waiting for you';
			if (s === 'scheduled') return i18n.rewriteScheduled || 'Rewrite a page · set for its date';
			if (s === 'working') return i18n.rewriteWorking || 'Rewriting a page';
			if (s === 'reverted') return i18n.rewriteReverted || 'Rewrote a page · put back';
			if (s === 'skipped' || s === 'failed') return i18n.rewriteNotOut || 'A page rewrite that did not go out';
			return i18n.rewriteDone || 'Rewrote a page';
		case 'links':
			if (s === 'partial') return i18n.linksPartial || 'Added internal links · partly done';
			if (s === 'reverted') return i18n.linksReverted || 'Added internal links · taken out';
			if (s === 'waiting' || s === 'scheduled' || s === 'working') return i18n.linksDoing || 'Add internal links';
			return i18n.linksDone || 'Added internal links';
		case 'photos':
			if (s === 'waiting' || s === 'scheduled' || s === 'working') return i18n.photosDoing || 'Describe photos';
			if (s === 'reverted') return i18n.photosReverted || 'Described photos · taken out';
			return i18n.photosDone || 'Described photos';
		case 'drafts':
			if (s === 'waiting' || s === 'scheduled' || s === 'working') return i18n.draftsDoing || 'Move a draft to the Trash';
			if (s === 'reverted') return i18n.draftsReverted || 'Moved a draft to the Trash · put back';
			if (s === 'skipped' || s === 'failed') return i18n.draftsLeft || 'A draft I left alone';
			return i18n.draftsDone || 'Moved a draft to the Trash';
		case 'plan':
			return i18n.planChanged || 'Changed the plan';
		default:
			return String(e.action_type || (i18n.kindFallback || 'A change')).replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
	}
}

const PERMISSION_WORDS = {
	always: (e) => (e.kind === 'post' ? i18n.permAlwaysPost || 'you always allow publishing' : i18n.permAlways || 'you always allow this'),
	once: () => i18n.permOnce || 'you allowed it once',
	asked_now: () => i18n.permYes || 'you said yes',
	her_words: () => i18n.permAsked || 'you asked for it',
};

function whenWords(e) {
	const m = siteMoment(e.done_at);
	const day = m ? dayMonthDay(m.day) : '';
	let after = '';
	if (e.state === 'scheduled' && e.publish_on) after = (i18n.forOn || 'for %1$s').replace('%1$s', dayMonthDay(e.publish_on));
	else if (e.permission && PERMISSION_WORDS[e.permission]) after = PERMISSION_WORDS[e.permission](e);
	return [day, after].filter(Boolean).join(' · ');
}

/** The card's state, as a fact with its date: never a verdict. */
function stateLabel(e) {
	switch (e.state) {
		case 'scheduled':
			return e.kind === 'post'
				? i18n.stateDraftReady || 'Draft ready'
				: e.publish_on
				? (i18n.stateSetFor || 'Set for %1$s').replace('%1$s', monthDay(e.publish_on))
				: i18n.stateSetForDate || 'Set for its date';
		case 'waiting':
			return i18n.stateWaiting || 'Waiting for you';
		case 'working':
			return i18n.stateWorking || 'Working on it';
		case 'live':
			return (i18n.stateLiveSince || 'Live since %1$s').replace('%1$s', sinceWords(e.done_at));
		case 'partial':
			return e.count
				? (i18n.stateLiveCount || 'Live, %1$s of %2$s').replace('%1$s', e.count).replace('%2$s', partialTotal(e))
				: i18n.stateLivePartial || 'Live, partly done';
		case 'reverted':
			return i18n.statePutBack || 'Put back';
		case 'skipped':
			return i18n.stateLeft || 'Left as it was';
		case 'failed':
			return i18n.stateNotOut || 'Did not go out';
		default:
			return '';
	}
}

/** "2 of 3": the title says how many it set out to do ("from 2 of 3 posts"), when it does. */
function partialTotal(e) {
	const m = /\b(\d+) of (\d+)\b/.exec(String(e.title || ''));
	return m && +m[1] === e.count ? m[2] : '';
}

function wcState(e) {
	if (e.fix_waiting || e.state === 'waiting') return 'wait';
	if (e.state === 'scheduled' || e.state === 'working') return 'sched';
	if (e.state === 'live') return 'live';
	if (e.state === 'partial') return 'partial';
	return '';
}

function aboutLabel(e) {
	const t = String(e.title || '');
	return (i18n.aboutPrefix || 'About: %1$s').replace('%1$s', e.kind === 'post' ? t.split(':')[0].trim() : t);
}

// ---------------------------------------------------------------------------
// Everything I've done: one list, grouped by day, one row per item (T560, Christian 2026-10-28)
// ---------------------------------------------------------------------------

const MONTHS_LONG = i18n.monthsLong && i18n.monthsLong.length === 12 ? i18n.monthsLong : ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/** Days from the site's day `day` to today. */
function daysAgo(day) {
	const d = ymd(day);
	const t = ymd(siteToday());
	return d && t ? Math.round((t - d) / 86400000) : null;
}

/** The row's group: Today, Yesterday, Earlier this week, Last week, then the month. */
function groupOf(e) {
	const m = siteMoment(e.done_at);
	if (!m) return { key: 'undated', label: i18n.groupEarlier || 'Earlier' };
	const ago = daysAgo(m.day);
	if (ago !== null && ago <= 0) return { key: 'today', label: i18n.groupToday || 'Today' };
	if (ago === 1) return { key: 'yesterday', label: i18n.groupYesterday || 'Yesterday' };
	// Weeks run Monday to Sunday, as the check-in's do.
	const since = (ymd(siteToday()).getUTCDay() + 6) % 7;
	if (ago !== null && ago <= since) return { key: 'week', label: i18n.groupThisWeek || 'Earlier this week' };
	if (ago !== null && ago <= since + 7) return { key: 'lastweek', label: i18n.groupLastWeek || 'Last week' };
	const d = ymd(m.day);
	const sameYear = d.getUTCFullYear() === ymd(siteToday()).getUTCFullYear();
	return { key: m.day.slice(0, 7), label: `${MONTHS_LONG[d.getUTCMonth()]}${sameYear ? '' : ` ${d.getUTCFullYear()}`}` };
}

/** The row's time: the clock today and yesterday, the weekday and clock this week, else the date. */
function timeOf(e, group) {
	const m = siteMoment(e.done_at);
	if (!m) return '';
	if (group === 'today' || group === 'yesterday') return m.clock;
	if (group === 'week') return `${DAYS[ymd(m.day).getUTCDay()]}, ${m.clock}`;
	return monthDay(m.day);
}

/** "Tue" within six days of today, else "Oct 3". */
function shortDay(day) {
	const ago = daysAgo(day);
	return ago !== null && Math.abs(ago) <= 6 ? weekdayShort(day) : monthDay(day);
}

/** The state pill: words and their kind (`wait` amber, `sched` indigo, `in` in Google, '' live or done). */
function pillOf(e) {
	if (e.fix_waiting || e.state === 'waiting') return { text: i18n.stateWaiting || 'Waiting for you', kind: 'wait' };
	switch (e.state) {
		case 'scheduled':
			if (e.kind === 'post') {
				if (!e.publish_on) return { text: i18n.stateDraftReady || 'Draft ready', kind: 'sched' };
				// Its day has passed and it is still a draft (pilot defect 12).
				if (e.publish_on < siteToday()) return { text: i18n.pillStillDraft || 'Still a draft', kind: 'wait' };
				const at = e.publish_time ? `, ${String(e.publish_time).toUpperCase()}` : '';
				return { text: (i18n.pillPublishes || 'Publishes %1$s').replace('%1$s', shortDay(e.publish_on)) + at, kind: 'sched' };
			}
			return {
				text: e.publish_on
					? (i18n.stateSetFor || 'Set for %1$s').replace('%1$s', shortDay(e.publish_on))
					: i18n.stateSetForDate || 'Set for its date',
				kind: 'sched',
			};
		case 'working':
			return { text: i18n.stateWorking || 'Working on it', kind: 'sched' };
		case 'partial': {
			const total = partialTotal(e);
			return {
				text:
					e.count && total
						? (i18n.pillLiveOf || 'Live \u00b7 %1$s of %2$s').replace('%1$s', n0(e.count)).replace('%2$s', total)
						: i18n.pillLivePartial || 'Live \u00b7 partly done',
				kind: '',
			};
		}
		case 'reverted':
			return { text: i18n.statePutBack || 'Put back', kind: '' };
		case 'skipped':
			return { text: i18n.stateLeft || 'Left as it was', kind: '' };
		case 'failed':
			return { text: i18n.stateNotOut || 'Did not go out', kind: '' };
		case 'live':
			if (e.kind === 'drafts') return { text: i18n.pillTrash || 'In the Trash', kind: '' };
			if (e.kind === 'post' && e.in_google === false) return { text: i18n.pillLiveNotInGoogle || 'Live \u00b7 not in Google yet', kind: '' };
			if (has(e.position))
				return {
					text:
						(i18n.pillInGooglePosition || 'In Google \u00b7 position %1$s').replace('%1$s', spot(e.position)) +
						(e.position_early ? `, ${i18n.earlyWord || 'early'}` : ''),
					kind: 'in',
				};
			if (e.kind === 'post' && e.in_google === true) return { text: i18n.pillInGoogle || 'In Google', kind: 'in' };
			if (e.numbers_on) return { text: (i18n.pillLiveFirstNumbers || 'Live \u00b7 first numbers %1$s').replace('%1$s', weekdayLong(e.numbers_on)), kind: '' };
			return { text: i18n.pillLive || 'Live', kind: '' };
		default:
			return { text: '', kind: '' };
	}
}

/** A page name as a sentence says it: "the Matcha Bowls page", "your Oolong brewing guide", a post's own title. */
function pageName(title) {
	const t = String(title || '');
	if (/\bpage$/i.test(t)) return `${i18n.pageThe || 'the'} `;
	// A plain-words name ("Oolong brewing guide") is hers; a title in title case stands alone.
	return t.split(/\s+/).slice(1).some((w) => w.length > 3 && /^[a-z]/.test(w)) ? `${i18n.pageYour || 'your'} ` : '';
}

/** A page known only by its address reads as words, never a slug: "/7-seo-tools-for-x/" is "7 seo tools for x". */
function nameOf(title) {
	const t = String(title || '');
	if (t.charAt(0) !== '/') return t;
	const slug = t.split('/').filter(Boolean).pop() || t;
	return slug.replace(/[-_]+/g, ' ').replace(/^./, (c) => c.toUpperCase());
}

/** The row's sentence: [words before the name, the name, words after]. The name opens the page or post. */
function rowLine(e) {
	const t = nameOf(e.title);
	// A name read from an address has no article ("Added 2 links to 7 seo tools for x").
	const art = (x) => (String(e.title || '').charAt(0) === '/' ? '' : pageName(x));
	switch (e.kind) {
		case 'post': {
			const verb =
				{
					scheduled: `${i18n.rowDrafted || 'Drafted'} `,
					waiting: `${i18n.rowDrafted || 'Drafted'} `,
					working: `${i18n.rowWriting || 'Writing'} `,
					live: `${i18n.rowPublished || 'Published'} `,
					partial: `${i18n.rowPublished || 'Published'} `,
					reverted: `${i18n.rowTookDown || 'Took down'} `,
				}[e.state] || `${i18n.rowPlanned || 'Planned'} `;
			return [verb, t, ''];
		}
		case 'page_rewrite': {
			const verb =
				e.state === 'waiting' && !e.fix_waiting
					? `${i18n.rowReadyRewrite || 'Ready to rewrite'} `
					: e.state === 'scheduled'
					? `${i18n.rowWillRewrite || 'Will rewrite'} `
					: e.state === 'working'
					? `${i18n.rowRewriting || 'Rewriting'} `
					: `${i18n.rowRewrote || 'Rewrote'} `;
			return [verb + art(t), t, ''];
		}
		case 'links': {
			const m = /^Links to (?:the |your )?(.+?) from (\d+)(?: of \d+)?(?: older)? posts?$/i.exec(t);
			if (!m) {
				// The page by its own name (the read, or this WordPress, gave its title).
				const k = e.count ? `${n0(e.count)} ${e.count === 1 ? i18n.link || 'link' : i18n.links || 'links'}` : i18n.links || 'links';
				return [(i18n.addedTo || 'Added %1$s to %2$s').replace('%1$s', k).replace('%2$s', art(t)), t, ''];
			}
			const n = e.count || Number(m[2]);
			const word = n === 1 ? i18n.link || 'link' : i18n.links || 'links';
			const postWord = n === 1 ? i18n.post || 'post' : i18n.posts || 'posts';
			return [
				(i18n.addedLinksTo || 'Added %1$s %2$s to %3$s')
					.replace('%1$s', n0(n))
					.replace('%2$s', word)
					.replace('%3$s', pageName(m[1]) || `${i18n.pageThe || 'the'} `),
				m[1],
				`, ${(i18n.fromOlderPosts || 'from %1$s older %2$s').replace('%1$s', n0(n)).replace('%2$s', postWord)}`,
			];
		}
		case 'photos':
			return [`${i18n.rowDescribed || 'Described'} `, t.replace(/^Descriptions? for /i, ''), ''];
		case 'drafts':
			if (e.state === 'waiting' || e.state === 'scheduled' || e.state === 'working')
				return [`${i18n.rowMove || 'Move'} `, t, ` ${i18n.rowToTrash || 'to the Trash'}`];
			if (e.state === 'reverted') return [`${i18n.rowPutBack || 'Put back'} `, t, ` ${i18n.rowInDrafts || 'in your drafts'}`];
			return [`${i18n.rowMoved || 'Moved'} `, t, ` ${i18n.rowToTrash || 'to the Trash'}`];
		default:
			return [`${kindWords(e)}: `, t, ''];
	}
}

/** Where the row's name opens: the page or post itself, the Media Library for photos, else a page the read links. */
function nameHref(e, name, links) {
	if (e.kind === 'photos') return config.mediaUrl || 'upload.php';
	const own = safeHref(e.link) || safeHref(e.url);
	if (own) return own;
	// The read keys a page by the title it sent; this WordPress may have renamed the row (path_title, work-feed.php).
	const l = (links || []).find((x) => [name, e.title, e.path_title].filter(Boolean).some((n) => x.text === n || x.title === n || x.path === n));
	return l ? safeHref(l.url) : null;
}

/** The second line and the pill's explanation: a reason when it needs her or stopped short, else what changed. */
function subAndTip(e) {
	const cap = (x) => (x ? x.charAt(0).toUpperCase() + x.slice(1) : x);
	// The row draws Connect itself (connect_gsc), so the backend's "in Settings" pointer, kept for older plugins, goes.
	if (e.connect_gsc && config.gscConnectUrl && e.state_text) e = { ...e, state_text: e.state_text.replace(' in Settings', '') };
	// It needs her, stopped short, or did not stay: the reason is the line, never only a tooltip.
	if (e.fix_waiting || ['waiting', 'partial', 'failed', 'skipped', 'reverted'].includes(e.state)) return { sub: e.state_text || cap(e.what_changed) || '', tip: '' };
	return { sub: cap(e.what_changed) || '', tip: e.state_text || '' };
}

/** The second line's action, when the row has one to offer. */
function goOf(e) {
	if (e.fix_waiting) return { text: i18n.goSeeFix || 'See my fix on Home', href: dashboardAt(e.fix_waiting) };
	if (e.state === 'waiting') return { text: i18n.goOpenHome || 'Open on Home', href: dashboardAt(e.action_id) };
	if (e.state === 'scheduled' && e.kind === 'post') return { text: i18n.goReadHome || 'Read it on Home', href: dashboardAt(e.action_id) };
	if (e.state === 'partial') return { text: i18n.goShowHow || 'Show me how to add it', href: chatUrl(aboutLabel(e), e.action_id) };
	return null;
}

function DoneRow({ e: raw, highlight, onRevert, busy, note, firstConnect }) {
	// A change on the site with a fix for it waiting is still live: Revert stays, the pill is the fix's.
	const e = raw.fix_waiting && raw.state === 'waiting' ? { ...raw, state: 'live' } : raw;
	const links = useContext(PageLinks);
	const [lead, name, tail] = rowLine(e);
	const href = nameHref(e, name, links);
	const pill = pillOf(e);
	const { sub, tip } = subAndTip(e);
	const go = goOf(e);
	const live = e.state === 'live' || e.state === 'partial';
	const external = (h) => (/^https?:/.test(h) && !(String(h).startsWith(window.location.origin + '/') && String(h).includes('/wp-admin/')) ? { target: '_blank', rel: 'noopener noreferrer' } : {});
	// A click on the row (not on a link or button in it) opens the item drawer where the page has one (7.2).
	const drawer = typeof window.saiapOpenItem === 'function';
	const open = (ev) => {
		if (!drawer || (ev.target !== ev.currentTarget && ev.target.closest('a, button'))) return;
		window.saiapOpenItem({ action_id: e.action_id }, ev.currentTarget);
	};
	const key = (ev) => {
		if (ev.target === ev.currentTarget && (ev.key === 'Enter' || ev.key === ' ')) {
			ev.preventDefault();
			open(ev);
		}
	};
	return (
		<div
			className={`cp-dl__row${highlight ? ' is-hl' : ''}`}
			data-cp="dl.row"
			data-wc-action={e.action_id}
			onClick={open}
			{...(drawer ? { tabIndex: 0, onKeyDown: key, 'aria-label': (i18n.rowAria || '%1$s. Open its details').replace('%1$s', `${lead}${name}${tail}`) } : {})}
		>
			<span className="cp-dl__ic">
				<Ico name={KIND_ICON[e.kind] || 'info'} />
			</span>
			<div className="cp-dl__main">
				<div className="cp-dl__t" data-cp="dl.t">
					{lead}
					{href ? (
						<a className="cp-plink" data-cp="plink" href={href} {...external(href)}>
							{name}
						</a>
					) : (
						<span className="cp-dl__name">{name}</span>
					)}
					{tail}
				</div>
			</div>
			<span className="cp-dl__act" data-cp="dl.act">
				{/* After the trial nothing is put back from here (the backend refuses it, access_ended). */}
				{e.can_revert && live && !config.readOnly ? (
					<button type="button" data-cp="btn" disabled={busy} onClick={() => onRevert(e)}>
						<Ico name="undo" />
						{e.kind === 'page_rewrite' || e.kind === 'post' ? i18n.btnRevert || 'Revert' : i18n.btnUndo || 'Undo'}
					</button>
				) : null}
				{e.connect_gsc && config.gscConnectUrl && firstConnect ? (
					<a className="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" href={config.gscConnectUrl}>
						{i18n.btnConnectSearchConsole || 'Connect Search Console'}
					</a>
				) : null}
				<a data-cp="btn" href={chatUrl(aboutLabel(e), e.action_id)}>
					{i18n.btnAskAbout || 'Ask about this'}
				</a>
			</span>
			{pill.text ? (
				<span className={`cp-dl__pill${pill.kind ? ` cp-dl__pill--${pill.kind}` : ''}`} data-cp="dl.pill" data-cp-state={pill.kind}>
					<i />
					{pill.text}
					{tip ? (
						<span className="cp-dl__tip" data-cp="dl.tip">
							<Inline text={tip} />
						</span>
					) : null}
				</span>
			) : null}
			<span className="cp-dl__time" data-cp="dl.time">
				{timeOf(e, groupOf(e).key)}
			</span>
			{sub || go || note ? (
				<div className="cp-dl__sub" data-cp="dl.sub">
					{sub ? <Inline text={sub} /> : null}
					{sub && go ? ' ' : null}
					{go ? (
						<a className="go" data-cp="dl.go" href={go.href} {...external(go.href)}>
							{go.text}
						</a>
					) : null}
					{note ? (
						<span className="cp-wc__note" role="alert" data-cp="event">
							{' '}
							{note}
						</span>
					) : null}
				</div>
			) : null}
		</div>
	);
}

/** How many rows show before "Show N more". */
const DONE_SHOWN = 40;

function DoneList({ entries, linkedId, onRevert, busyId, notes }) {
	const [all, setAll] = useState(false);
	const shown = all ? entries : entries.slice(0, Math.max(DONE_SHOWN, entries.findIndex((e) => String(e.action_id) === linkedId) + 1));
	const groups = [];
	shown.forEach((e) => {
		const g = groupOf(e);
		const last = groups[groups.length - 1];
		if (last && last.key === g.key) last.rows.push(e);
		else groups.push({ ...g, rows: [e] });
	});
	// Connect on the first row that needs it only, not on every live post.
	const firstConnectId = (shown.find((e) => e.connect_gsc) || {}).action_id;
	return (
		<div className="cp-dl" data-cp="dl">
			{groups.map((g, gi) => (
				<React.Fragment key={`${g.key}-${gi}`}>
					<div className="cp-dl__day" data-cp="dl.day">
						{g.label}
					</div>
					{g.rows.map((e) => (
						<DoneRow key={e.action_id} e={e} highlight={linkedId === String(e.action_id)} onRevert={onRevert} busy={busyId === e.action_id} note={notes[e.action_id]} firstConnect={e.action_id === firstConnectId} />
					))}
				</React.Fragment>
			))}
			{shown.length < entries.length ? (
				<button type="button" className="cp-dl__more" data-cp="dl.more" onClick={() => setAll(true)}>
					{(i18n.showMore || 'Show %1$s more').replace('%1$s', n0(entries.length - shown.length))}
				</button>
			) : null}
		</div>
	);
}

function Filters({ log, kind, setKind, order, setOrder }) {
	const count = (k) => log.filter((e) => e.kind === k).length;
	const opt = (k, text, n) => (
		<button key={k} type="button" className={kind === k ? 'is-on' : ''} data-cp="filter" data-cp-state={kind === k ? 'on' : ''} aria-pressed={kind === k ? 'true' : 'false'} onClick={() => setKind(k)}>
			{text} <small>{n}</small>
		</button>
	);
	return (
		<div className="cp-dl-filters" data-cp="filters">
			<div className="cp-dlseg">
				{opt('all', i18n.filterAll || 'All', log.length)}
				{KINDS.filter(([k]) => count(k) > 0 || kind === k).map(([k, text]) => opt(k, text, count(k)))}
			</div>
			<button type="button" className="r" onClick={() => setOrder(order === 'newest' ? 'oldest' : 'newest')}>
				{order === 'newest' ? i18n.orderNewest || 'Newest first' : i18n.orderOldest || 'Oldest first'}
			</button>
		</div>
	);
}

function Side() {
	return (
		<div className="cp-side">
			<h4 data-cp="side.h">{i18n.sideHeading || 'How to read this'}</h4>
			<div className="cp-card" data-cp="card">
				<div className="cp-how" data-cp="how">
					<p>
						<b>{i18n.sideSiteLead || 'Your whole site over time'}</b>{' '}
						{i18n.sideSiteRest ||
							"is what counts. Many things move a page at once (Google, the season, your other pages), so I show each page then and now, with dates, and I don't credit any one change."}
					</p>
					<p>
						<b>{i18n.side28Lead || 'Every 28-day number'}</b>{' '}
						{i18n.side28Rest ||
							'is exactly 28 days, ending on the latest settled day Search Console has. Newer days are early readings that may still change, so I mark them early and leave them out of the totals.'}
					</p>
					<p>
						<b>{i18n.sideMondayLead || 'Every Monday'}</b>{' '}
						{i18n.sideMondayRest || "I write you a check-in in the chat: what moved, and what I'm doing about it."}
					</p>
				</div>
			</div>
		</div>
	);
}

// ---------------------------------------------------------------------------
// When it goes wrong, and what to do about it
// ---------------------------------------------------------------------------

/**
 * What went wrong in her terms, what to do and what is safe, then the plumbing
 * behind a control (includes/work-feed.php sends that shape).
 */
function ResultsError({ error }) {
	const [showDetail, setShowDetail] = useState(false);
	return (
		<div className="cp-results-error" data-cp="calm" data-cp-state="sys">
			<strong data-cp="calm.row">{error.message || (i18n.errorDefault || 'Your results did not load.')}</strong>
			{error.next ? <p data-cp="calm.row">{error.next}</p> : null}
			{error.kind === 'licence' ? (
				<p>
					<a className="cp-btn" data-cp="btn" href={config.premiumUrl || 'admin.php?page=saiap&tab=premium'}>
						{i18n.errorLicenceBtn || 'Check your license'}
					</a>
				</p>
			) : null}
			{error.detail ? (
				<p>
					<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" onClick={() => setShowDetail(!showDetail)}>
						{showDetail ? i18n.errorHideDetail || 'Hide the technical detail' : i18n.errorShowDetail || 'Show the technical detail'}
					</button>
					{showDetail ? <code data-cp="calm.foot">{error.detail}</code> : null}
				</p>
			) : null}
		</div>
	);
}

// ---------------------------------------------------------------------------
// Top-level
// ---------------------------------------------------------------------------

function kindFromUrl() {
	const k = new URLSearchParams(window.location.search).get('kind');
	return k && KINDS.some(([x]) => x === k) ? k : 'all';
}

function Results() {
	const [data, setData] = useState(null);
	const [error, setError] = useState(null);
	const [kind, setKindState] = useState(kindFromUrl);
	const [order, setOrder] = useState('newest');
	const [busyId, setBusyId] = useState(null);
	const [notes, setNotes] = useState({});
	const [trackBusy, setTrackBusy] = useState(null);
	// A mangled hash never throws (it blanked Results): no id, and the page opens at its top.
	const linkedId = linkedActionId() || null;

	useEffect(() => {
		loadResults()
			.then((d) => {
				// A search named on this page (a log line, the drawer) links to its row only when it is tracked.
				if (d && d.ranks && Array.isArray(d.ranks.rows)) setTrackedSearches(d.ranks.rows.filter((r) => r.tracked).map((r) => r.keyword));
				setData(d);
			})
			.catch((err) =>
				setError(
					err.payload && typeof err.payload === 'object'
						? err.payload
						: {
						kind: 'unknown',
						message: i18n.errorDefault || 'Your results did not load.',
						next: i18n.errorUnknownNext || 'Nothing on your site has changed. Reload this tab in a minute.',
						detail: err.message,
					}
				)
			);
	}, []);

	// A filter is part of the address, so a reload or a shared link keeps it.
	const setKind = useCallback((k) => {
		setKindState(k);
		const url = new URL(window.location.href);
		if (k === 'all') url.searchParams.delete('kind');
		else url.searchParams.set('kind', k);
		window.history.replaceState(null, '', url.toString());
	}, []);

	// Opened from a mention in the chat (#cp-action-<id>): that change's card, in view.
	useEffect(() => {
		if (!data || !linkedId) return;
		const entry = (data.log || []).find((e) => String(e.action_id) === linkedId);
		if (entry && kind !== 'all' && entry.kind !== kind) setKindState('all');
		const el = document.querySelector(`[data-wc-action="${CSS.escape(linkedId)}"]`);
		if (el) el.scrollIntoView({ block: 'center' });
	}, [data, linkedId, kind]);

	// A count in the summary that opens this page's log of a kind, or its chart (goHref).
	const onGo = useCallback(
		(go) => {
			if (go.to === 'log') setKind(go.kind);
			const el = document.getElementById(go.to === 'chart' ? 'cp-results-chart' : 'cp-log');
			if (el) el.scrollIntoView({ block: 'start', behavior: 'smooth' });
		},
		[setKind]
	);

	const reverting = useRef(false);
	const onRevert = useCallback((e) => {
		if (reverting.current) return;
		reverting.current = true;
		setBusyId(e.action_id);
		sendDecision(e.action_id, 'revert', 'results')
			.then(() => {
				// The chat confirms it and shows what is live again (mock 6.6).
				window.location.href = dashboardAt(e.action_id);
			})
			.catch((err) => {
				reverting.current = false;
				setBusyId(null);
				const note =
				(err.payload && err.payload.note) || (i18n.noteRevertFailed || "That didn't go through, so nothing changed. Try again in a minute.");
				setNotes((n) => ({ ...n, [e.action_id]: note }));
			});
	}, []);

	const onToggle = useCallback((row) => {
		const next = !row.tracked;
		const flip = (on) =>
			setData((d) => {
				const moved = on === row.tracked ? 0 : on ? 1 : -1;
				return {
					...d,
					ranks: {
						...d.ranks,
						tracked: d.ranks.tracked + moved,
						stopped: Math.max(0, (d.ranks.stopped || 0) - moved),
						rows: d.ranks.rows.map((r) => (r.keyword === row.keyword ? { ...r, tracked: on } : r)),
					},
				};
			});
		flip(next);
		setTrackBusy(row.keyword);
		setTracking(row.keyword, next)
			.catch(() => flip(row.tracked))
			.then(() => setTrackBusy(null));
	}, []);

	if (error) return <ResultsError error={error} />;
	if (!data) {
		return (
			<p className="cp-results-loading" data-cp="event">
				{i18n.loading || 'Reading your results...'}
			</p>
		);
	}

	const log = Array.isArray(data.log) ? data.log : [];
	let shown = kind === 'all' ? log : log.filter((e) => e.kind === kind);
	if (order === 'oldest') shown = shown.slice().reverse();

	return (
		<PageLinks.Provider value={Array.isArray(data.links) ? data.links : []}>
			<div className="cp-results">
				<ResultsHead data={data} />
				<div className="cp-worktab">
					<div>
						<Summary summary={data.summary} onGo={onGo} />
						<Pages pages={data.pages} foot={data.pages_foot} dataTo={data.data_to} latest={data.latest} />
						<Ranks ranks={data.ranks} onToggle={onToggle} busy={trackBusy} gscConnected={data.gsc_connected} />
						<h3 className="cp-log__h" id="cp-log">{i18n.logHeading || "Everything I've done"}</h3>
						{log.length ? (
							<>
								<Filters log={log} kind={kind} setKind={setKind} order={order} setOrder={setOrder} />
								{shown.length ? (
									<DoneList entries={shown} linkedId={linkedId} onRevert={onRevert} busyId={busyId} notes={notes} />
								) : (
									<p className="cp-log__none" data-cp="event">
										{i18n.logNoneKind || 'Nothing of this kind yet.'}
									</p>
								)}
							</>
						) : (
							<p className="cp-log__none" data-cp="event">
								{i18n.logNone || 'Nothing done on your site yet. Everything I do lands here, newest first.'}
							</p>
						)}
					</div>
					<Side />
				</div>
			</div>
		</PageLinks.Provider>
	);
}

document.addEventListener('DOMContentLoaded', () => {
	const root = document.getElementById('saiap-work-feed-root');
	// One malformed field shows the calm card, never a blank tab.
	const failed = {
		kind: 'unknown',
		message: i18n.errorDefault || 'Your results did not load.',
		next: i18n.errorUnknownNext || 'Nothing on your site has changed. Reload this tab in a minute.',
	};
	if (root) mount(root, <Boundary fallback={<ResultsError error={failed} />}><Results /></Boundary>);
});

export { kindWords, stateLabel, whenWords, changeWords, wcState, weekRange, gainWorthWords, SiteChart, Ranks };
