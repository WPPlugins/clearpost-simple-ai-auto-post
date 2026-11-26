/**
 * The item drawer (mock storybook 7.1, 7.1b, 7.2): one calendar item or change,
 * opened on the right over the page, with no dimmer. Opened from a calendar
 * card or from a mention in the chat; the arrows step through the calendar
 * without closing; closing returns to where the customer was.
 *
 * It always answers the same five things, in order: what it is (kind, date,
 * where it stands), the search it targets, why it is in the plan, the work
 * itself (the draft, or before and after), and what it could do. The facts
 * come from GET /api/site-agent/item (CONTRACT-BACKEND.md, round 5b); the
 * fixed sentences around them are written here, as for the panel.
 *
 * Markup and class names follow the mock (chapters/ch7.py `drawer`); the
 * data-cp tags are the parity contract's and are invisible.
 */

import React, { useState, useEffect, useCallback, useRef } from 'react';
import { Ico, Mark, You, AgentEntry, safeHref, HoverChart, Typing, kwMark, Boundary, tr, trList, trPlural, mount } from './agent-ui';

const config = window.saiapSetupStream || {};
// The drawer's fixed sentences, localized by setup-stream.php (the bundle this
// file ships in). Each English string stays as the fallback, so nothing changes
// until a translation arrives.
const { i18n = {} } = config;
const MONTHS = trList('monthsLong', ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']);
const WEEKDAYS = trList('daysLong', ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']);
const MONTHS_SHORT = trList('months', ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']);
const WEEKDAYS_SHORT = trList('daysShort', ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']);

// ---------------------------------------------------------------------------
// Dates. A plan day (YYYY-MM-DD) is a calendar date with no zone; a moment
// (ISO) is read on the site's own clock.
// ---------------------------------------------------------------------------

function ymd(s) {
	const m = String(s || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
	return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])) : null;
}
/** "Tuesday, September 29" */
function longDay(s) {
	const d = ymd(s);
	return d ? `${WEEKDAYS[d.getUTCDay()]}, ${MONTHS[d.getUTCMonth()]} ${d.getUTCDate()}` : '';
}
/** "Tuesday" */
function weekday(s) {
	const d = ymd(s);
	return d ? WEEKDAYS[d.getUTCDay()] : '';
}
/** "Tue" */
function weekdayShort(s) {
	const d = ymd(s);
	return d ? WEEKDAYS_SHORT[d.getUTCDay()] : '';
}
/** "Sep 24" */
function shortDay(s) {
	const d = ymd(s);
	return d ? `${MONTHS_SHORT[d.getUTCMonth()]} ${d.getUTCDate()}` : '';
}
const has = (v) => v !== null && v !== undefined;

function addDays(s, n) {
	const d = ymd(s);
	if (!d) return '';
	d.setUTCDate(d.getUTCDate() + n);
	return d.toISOString().slice(0, 10);
}
function siteParts(iso, opts) {
	const d = new Date(iso);
	if (isNaN(d.getTime())) return '';
	try {
		return d.toLocaleString('en-US', config.timezone ? { ...opts, timeZone: config.timezone } : opts);
	} catch (e) {
		return d.toLocaleString('en-US', opts);
	}
}
/** The site's calendar day of a moment, YYYY-MM-DD. */
function siteDay(iso) {
	const p = siteParts(iso, { year: 'numeric', month: '2-digit', day: '2-digit' });
	const m = p.match(/(\d{2})\/(\d{2})\/(\d{4})/);
	return m ? `${m[3]}-${m[1]}-${m[2]}` : '';
}
/** "4:10 PM" */
function clock(iso) {
	return siteParts(iso, { hour: 'numeric', minute: '2-digit' });
}
/** Today on the site's clock. */
function today() {
	return siteDay(new Date().toISOString());
}
/**
 * A day as a sentence says it: "Tuesday" within six days of today, else "Tue Sep 29". A bare weekday
 * weeks away reads as this week (pilot defect 6, 2026-10-22: "Published Monday" for Sep 21).
 */
function dayWords(s) {
	const d = ymd(s);
	if (!d) return '';
	const away = Math.round((d - ymd(today())) / 86400000);
	return Math.abs(away) <= 6 ? weekday(s) : `${weekdayShort(s)} ${shortDay(s)}`;
}
/** "Tue" within six days of today, else "Sep 29" (for the step labels). */
function dayShortWords(s) {
	const d = ymd(s);
	if (!d) return '';
	return Math.abs(Math.round((d - ymd(today())) / 86400000)) <= 6 ? weekdayShort(s) : shortDay(s);
}
/** "Saturday" within the last week, else "Sep 26". */
function sinceDay(iso) {
	const day = siteDay(iso);
	const days = Math.round((ymd(today()) - ymd(day)) / 86400000);
	return days >= 0 && days < 7 ? weekday(day) : shortDay(day);
}
const fmtNum = (n) => Number(n).toLocaleString('en-US');

// ---------------------------------------------------------------------------
// The calls
// ---------------------------------------------------------------------------

function postAjax(action, nonce, fields) {
	const body = new FormData();
	body.append('action', action);
	body.append('nonce', nonce);
	Object.keys(fields || {}).forEach((k) => body.append(k, fields[k] == null ? '' : fields[k]));
	return fetch(config.ajaxurl, { method: 'POST', credentials: 'same-origin', body })
		.then((r) => r.json())
		.then((res) => {
			if (!res || !res.success) {
				const err = new Error((res && res.data && (res.data.note || res.data.message)) || '');
				err.code = (res && res.data && res.data.error) || '';
				throw err;
			}
			return res.data;
		});
}

/** The calendar's own actions (move a date, skip, swap), through its nonce. */
function calendarAjax(action, fields) {
	const admin = window.saiapAdmin || {};
	return postAjax(action, admin.trialNonce || '', fields);
}

/** Tell the calendar what changed, and the chat what was said. */
function reloadCalendar() {
	if (typeof window.saiapReloadCalendar === 'function') window.saiapReloadCalendar();
}
function toChat(entries) {
	// She said something: the drawer's copy of the conversation is out of date until it reads what is newer.
	if (threadCopy) threadCopy.at = 0;
	window.dispatchEvent(new CustomEvent('saiap:thread', { detail: { entries: entries || [] } }));
}

/**
 * The conversation, as the drawer reads it. Every open and every arrow step asked for the whole thread, and the
 * answer poll was a bare interval, so stepping quickly stacked admin-ajax calls: the pile-up a shared host turns away
 * (N47, the calendar's). Now one read is out at a time (a call meanwhile gets that read), the first read is whole and
 * each later one asks only for what is newer (`after`), and a copy read in the last 30 seconds is used as it is.
 * `fresh`: read what is newer even inside the 30 seconds (the answer poll).
 */
const THREAD_FRESH_MS = 30 * 1000;
let threadCopy = null; // { at, lastId, entries }
let threadOut = null;
function readThread(fresh) {
	if (threadOut) return threadOut;
	if (!fresh && threadCopy && Date.now() - threadCopy.at < THREAD_FRESH_MS) return Promise.resolve(threadCopy.entries);
	const after = threadCopy ? threadCopy.lastId : 0;
	threadOut = postAjax('saiap_agent_thread', config.feedNonce, { after })
		.then((res) => {
			const got = (res.entries || []).filter((e) => e && e.id != null);
			const byId = new Map((threadCopy ? threadCopy.entries : []).map((e) => [e.id, e]));
			got.forEach((e) => byId.set(e.id, e));
			const entries = [...byId.values()];
			const ids = entries.map((e) => Number(e.id)).filter(Number.isFinite);
			threadCopy = { at: Date.now(), lastId: ids.reduce((a, b) => Math.max(a, b), after), entries };
			return entries;
		})
		.finally(() => {
			threadOut = null;
		});
	return threadOut;
}

// ---------------------------------------------------------------------------
// Where it stands: the steps and the status line
// ---------------------------------------------------------------------------

function alwaysAllowed(item) {
	return !!(item.permission && item.permission.always_since);
}

function steps(item) {
	const S = (label, state) => ({ label, state });
	if (item.kind === 'fix') {
		// No verdict step: a live fix is read with the whole site at every Monday check-in.
		const planned = tr('stepPlanned', 'Planned');
		const order = [planned, tr('stepApproved', 'Approved'), tr('stepLive', 'Live'), tr('stepReread', 'Re-read'), tr('stepCheckIns', 'Check-ins')];
		const at = { proposed: 1, queued: 2, live: item.first_sign ? 4 : 3, measured: 4 }[item.stage];
		if (item.stage === 'reverted') return [S(planned, 'done'), S(order[1], 'done'), S(order[2], 'done'), S(tr('stepPutBack', 'Put back'), 'now')];
		if (at === undefined) return [S(planned, 'done'), S(item.stage === 'skipped' ? tr('stepLeftAsItWas', 'Left as it was') : tr('stepDidNotGoOut', 'Did not go out'), 'now')];
		return order.map((l, i) => S(l, i < at ? 'done' : i === at ? 'now' : ''));
	}
	const day = dayShortWords(item.scheduled_for);
	const planned = tr('stepPlanned', 'Planned');
	const written = tr('stepWritten', 'Written');
	const look = tr('stepYourLook', 'Your look');
	const published = tr('stepPublished', 'Published');
	const google = tr('stepInGoogle', 'In Google');
	switch (item.stage) {
		case 'written':
			return alwaysAllowed(item)
				? [S(planned, 'done'), S(written, 'done'), S(tr('stepPublishes', 'Publishes %s', day), 'now'), S(google, '')]
				: [S(planned, 'done'), S(written, 'done'), S(look, 'now'), S(published, ''), S(google, '')];
		case 'writing':
			return [S(planned, 'done'), S(written, 'now'), S(look, ''), S(published, ''), S(google, '')];
		case 'published':
			return [S(planned, 'done'), S(written, 'done'), S(published, 'done'), S(google, 'now')];
		case 'skipped':
			return [S(planned, 'done'), S(tr('stepSkipped', 'Skipped'), 'now')];
		case 'failed':
			return [S(planned, 'done'), S(tr('stepDidNotGoOut', 'Did not go out'), 'now')];
		default:
			return [S(planned, 'done'), S(written, ''), S(look, ''), S(published, ''), S(google, '')];
	}
}

/** { tone, icon, lead, rest } */
function status(item) {
	const day = dayWords(item.scheduled_for);
	if (item.kind === 'fix') {
		switch (item.stage) {
			case 'proposed':
				return { tone: 'amber', icon: 'clock', lead: tr('drWaitingGoAhead', 'Waiting for your go-ahead.'), rest: ` ${tr('drNothingUntilAllow', 'Nothing on the page changes until you allow it.')}` };
			case 'queued':
				return { tone: 'indigo', icon: 'clock', lead: tr('drAllowed', 'Allowed.'), rest: ` ${tr('drGoesLiveNext', 'It goes live next.')}` };
			case 'live': {
				const first = item.position && item.position.first_numbers_on;
				const since = item.baseline && item.baseline.clicks_since !== null && item.baseline.clicks_since !== undefined;
				const earlyFrom = item.baseline && item.baseline.clicks_since_early_from;
				// The line's leading space lives in this template literal, outside the translated strings (their msgids
				// carry no leading space), so a translator cannot trim the chat's line spacing away. agent-ui.js's first-month
				// line does the same with a `{' '}` at its render site.
				const numbers = since && earlyFrom
					? ` ${tr('liveEarlyReading', "%s's early reading is in, and you'll see the settled numbers, with your whole site, at every Monday check-in.", weekday(earlyFrom))}`
					: since
					? ` ${(i18n.liveNumbers || "You'll see its numbers, with your whole site, at every Monday check-in.")}`
					: first
						? ` ${tr('liveNumbersSinceStart', "Position numbers since the fix start %s, and you'll see them, with your whole site, at every Monday check-in.", weekday(first))}`
						: '';
				if (item.first_sign && item.live_at) {
					const hours = Math.max(1, Math.round((new Date(item.first_sign.at) - new Date(item.live_at)) / 3600000));
					return { tone: 'indigo', icon: 'chart', lead: tr('drFirstSign', 'First sign in: %1$s %2$s hours after it went live.', item.first_sign.text, hours), rest: numbers };
				}
				return { tone: 'indigo', icon: 'chart', lead: tr('drLiveSince', 'Live since %s.', dayWords(siteDay(item.live_at))), rest: numbers };
			}
			case 'measured':
				return { tone: 'indigo', icon: 'chart', lead: tr('drLiveSince', 'Live since %s.', dayWords(siteDay(item.live_at))), rest: ` ${tr('drNumbersOnResults', 'Its numbers are on Results, with your whole site.')}` };
			case 'reverted':
				return { tone: 'grey', icon: 'clock', lead: tr('drPutBack', 'Put back.'), rest: ` ${tr('drOldPageLive', 'Your old page is live again.')}` };
			default:
				return { tone: 'grey', icon: 'info', lead: tr('drNothingChanged', 'Nothing changed on the page.'), rest: '' };
		}
	}
	switch (item.stage) {
		case 'written': {
			const ready = item.written_at ? ` ${tr('drDraftReadySince', 'The draft has been ready since %1$s, %2$s, so you can read it, change it or hold it first.', sinceDay(item.written_at), clock(item.written_at).toLowerCase())}` : '';
			if (alwaysAllowed(item)) {
				return {
					tone: 'indigo',
					icon: 'clock',
					lead: item.publishes_at ? tr('drPublishesAt', 'Publishes %1$s at %2$s.', day, clock(item.publishes_at)) : tr('drPublishes', 'Publishes %s.', day),
					rest: ` ${tr('drAlwaysPublish', 'You always allow publishing (since %s).', sinceDay(item.permission.always_since))}${ready}`,
				};
			}
			return { tone: 'amber', icon: 'clock', lead: tr('drDraftReady', 'The draft is ready.'), rest: ` ${tr('drWaitsBeforePublish', 'It waits for your go-ahead before it publishes on %s.', day)}` };
		}
		case 'writing':
			return { tone: 'grey', icon: 'clock', lead: tr('drWritingNow', 'Writing it now.'), rest: ` ${tr('drEmailWhenReady', "You'll get an email when the draft is ready.")}` };
		case 'published':
			return { tone: 'indigo', icon: 'chart', lead: tr('drPublishedOn', 'Published %s.', dayWords(siteDay(item.live_at || '')) || day), rest: ` ${tr('drWatchGoogle', 'I watch how it does in Google from here.')}` };
		case 'skipped':
			return { tone: 'grey', icon: 'info', lead: tr('drSkipped', 'Skipped.'), rest: ` ${tr('drNothingThisDay', 'Nothing goes out on this day.')}` };
		case 'failed':
			return { tone: 'grey', icon: 'info', lead: tr('drDidNotGoOut', 'This did not go out.'), rest: ` ${tr('drNothingPublished', 'Nothing was published.')}` };
		default: {
			const on = item.write_on ? dayWords(item.write_on) : '';
			return {
				tone: 'grey',
				icon: 'clock',
				lead: on ? tr('drPlannedWriteOn', 'Planned. I write it on %s,', on) : tr('drPlanned', 'Planned.'),
				rest: on ? ` ${tr('drTwoDaysAhead', "two days ahead, and you'll get an email when the draft is ready.")}` : ` ${tr('drEmailWhenReady', "You'll get an email when the draft is ready.")}`,
			};
		}
	}
}

/**
 * The link the status box ends with (Christian, 2026-10-28: "there's no link to the post"): a published post's live
 * page, a draft's editor in this WordPress, a live fix's page when no "What I changed" section links it. A planned
 * post has nothing to open yet.
 */
function statusLink(item) {
	const d = item.local_draft || null;
	if (item.kind === 'post') {
		if (item.stage === 'published') {
			const href = titleHref(item);
			return href ? { href, text: tr('drViewLivePost', 'View the live post') } : null;
		}
		const edit = item.stage === 'written' && d ? safeHref(d.edit_url) : null;
		if (edit) return { href: edit, text: tr('drOpenDraftWp', 'Open the draft in WordPress') };
		return null;
	}
	const live = item.stage === 'live' || item.stage === 'measured';
	return live && !item.changes && safeHref(item.href) ? { href: item.href, text: tr('drSeeLivePage', 'See the live page') } : null;
}

/** The title links to the page when there is one to see: a published post, or the page a fix is for. */
function titleHref(item) {
	if (item.kind === 'post') return item.stage === 'published' ? safeHref(item.href) || safeHref(item.local_draft && item.local_draft.url) : null;
	return safeHref(item.href);
}

// ---------------------------------------------------------------------------
// Pieces
// ---------------------------------------------------------------------------

function Sec({ title, right, children }) {
	return (
		<div className="cp-sec" data-cp="sec">
			<div className="cp-sec__h" data-cp="sec.h">
				{title}
				{right}
			</div>
			{children}
		</div>
	);
}
const Src = ({ children }) => <span className="cp-src" data-cp="src">{children}</span>;
const ProjPill = () => <span className="cp-pill cp-pill--proj" data-cp="pill" data-cp-state="proj">{tr('projection', 'Projection')}</span>;
const small = { fontSize: '14px', paddingTop: '3px' };

function KV({ cells }) {
	const shown = cells.filter((c) => c && c.v !== null && c.v !== undefined && c.v !== '');
	if (!shown.length) return null;
	return (
		<div className="cp-kv" data-cp="kv">
			{shown.map((c) => (
				<div key={c.k}>
					<div className="k">
						{c.k}
						{c.pill}
					</div>
					<div className={`v${c.proj ? ' v--proj' : ''}`} style={c.small ? small : undefined}>
						{c.v}
					</div>
					{c.sub ? (
						<div className="k" style={{ marginTop: '2px' }}>
							{c.sub}
						</div>
					) : null}
				</div>
			))}
		</div>
	);
}

function Paragraphs({ list }) {
	return (list || []).map((p, i) => (
		<p key={i}>
			{p.lead ? <b>{p.lead}</b> : null}
			{p.lead ? ' ' : ''}
			{p.text}
		</p>
	));
}

function SearchSec({ s }) {
	return (
		<Sec title={tr('drTargetSearch', 'Target search')}>
			<p>
				{kwMark(s.keyword, 'kw')}
				{/* A period only after words: never one standing alone after the search (pilot, 2026-10-28). */}
				{s.variants || s.note ? `${s.variants ? ` ${tr('drCloseVariants', 'and %s close variants', fmtNum(s.variants))}` : ''}${s.note ? `, ${s.note}` : ''}.` : ''}
			</p>
			<KV
				cells={[
					// Where the number comes from sits with the number (Christian, 2026-10-28).
					{ k: tr('drSearchesMonth', 'Searches a month'), v: s.volume !== null && s.volume !== undefined ? fmtNum(s.volume) : null, sub: s.source === 'search_console' ? 'Search Console' : tr('estimate', 'Estimate') },
					{ k: tr('drWhere', 'Where'), v: s.where && !/^auto$/i.test(String(s.where).trim()) ? s.where : null, small: true },
					{ k: tr('drWhoRanks', 'Who ranks now'), v: s.who_ranks, small: true, sub: s.who_ranks_source || undefined },
				]}
			/>
		</Sec>
	);
}

function DraftSec({ item }) {
	const d = item.local_draft;
	const site = d && d.site_word ? d.site_word : tr('drSiteWord', 'site');
	const meta = [];
	if (d) {
		meta.push(['doc', trPlural('drWordsN', d.words, '%s word', '%s words', fmtNum(d.words))]);
		if (d.links) meta.push(['link', trPlural('drLinksTo', d.links, '%1$s link to your %2$s', '%1$s links to your %2$s', fmtNum(d.links), site)]);
		if (d.photos) meta.push(['file', trPlural('drPhotosFrom', d.photos, '%s photo from your Media Library', '%s photos from your Media Library', fmtNum(d.photos))]);
	}
	if (item.voice) meta.push(['pen', item.voice]);
	// A draft's editor link sits in the status box (statusLink); a published post's editor link stays here.
	const edit = item.stage === 'published' ? (d && d.edit_url) || '' : '';
	// Nothing to show (the post is not on this WordPress): no heading over an empty section (pilot defect 9).
	if (!d && !meta.length && !edit) return null;
	return (
		<Sec title={item.stage === 'published' ? tr('drThePost', 'The post') : tr('drTheDraft', 'The draft')}>
			{d ? (
				<div className="cp-excerpt" data-cp="doc">
					<h6 data-cp="doc.title">{d.title}</h6>
					{d.excerpt}
				</div>
			) : null}
			{meta.length ? (
				<div className="cp-meta-row" data-cp="meta">
					{meta.map(([icon, text]) => (
						<span key={text}>
							<Ico name={icon} />
							{text}
						</span>
					))}
				</div>
			) : null}
			{edit ? (
				<a className="cp-linkout" data-cp="btn" href={edit} target="_blank" rel="noopener noreferrer">
					{tr('drOpenPostWp', 'Open the post in WordPress')} <Ico name="link" />
				</a>
			) : null}
		</Sec>
	);
}

function ProjectionSec({ item }) {
	const p = item.projection;
	const rest =
		item.projection_note ||
		(item.kind === 'fix' ? tr('drOnceFive', 'once it reaches positions 5 to 9.') : tr('drOncePageOne', 'once it reaches page one, which for a post like this usually takes 2 to 4 months.'));
	return (
		<Sec title={tr('drIfItWorks', 'If it works')} right={<ProjPill />}>
			<p>
				<b>{tr('drClicksRange', '%1$s to %2$s clicks a month', fmtNum(p.low), fmtNum(p.high))}</b>{' '}
				{rest}
			</p>
		</Sec>
	);
}

/** Exported for scripts/test-agent-surface.js. */
export function ChangesSec({ item }) {
	const c = item.changes;
	return (
		<Sec title={tr('drWhatIChanged', 'What I changed')}>
			<div className="cp-cmp">
				<div className="cp-cmp__row cp-cmp__head" data-cp="cmp.row">
					<div />
					<div>{c.before_on ? tr('drBeforeOn', 'Before, %s', shortDay(c.before_on)) : tr('drBefore', 'Before')}</div>
					<div className="a">{c.after_on ? tr('drNowLiveSince', 'Now, live since %s', shortDay(c.after_on)) : tr('drNow', 'Now')}</div>
				</div>
				{c.rows.map((r) => (
					<div className="cp-cmp__row" data-cp="cmp.row" key={r.label}>
						<div className="l">{r.label}</div>
						<div className="b">{r.before}</div>
						<div className="a">{r.after}</div>
					</div>
				))}
			</div>
			{safeHref(item.href) ? (
				<a className="cp-linkout" data-cp="btn" href={safeHref(item.href)} target="_blank" rel="noopener noreferrer">
					{tr('drSeeLivePage', 'See the live page')} <Ico name="link" />
				</a>
			) : null}
		</Sec>
	);
}

/** The page's position, as read, against where the fix should land (a band). Lower is better. */
function PositionChart({ item }) {
	const pos = item.position;
	const live = siteDay(item.live_at);
	const end = addDays(live, 28);
	const start = addDays(live, -12);
	const total = Math.round((ymd(end) - ymd(start)) / 86400000);
	const W = 472, H = 118, L = 26, R = 8, T = 12, B = 22;
	const days = (pos.days || []).filter((d) => d.date >= start && d.date <= end);
	const before = days.filter((d) => d.date < live);
	const maxP = Math.max(16, ...days.map((d) => Math.ceil(d.position) + 2));
	const minP = Math.max(1, pos.expected.low - 1);
	const x = (date) => L + (Math.round((ymd(date) - ymd(start)) / 86400000) * (W - L - R)) / Math.max(1, total);
	const y = (p) => T + ((H - T - B) * (p - minP)) / (maxP - minP);
	const avg = before.length ? Math.round(before.reduce((a, d) => a + d.position, 0) / before.length) : null;
	const ticks = [...new Set([pos.expected.low, pos.expected.high, avg, maxP].filter((t) => t !== null))].sort((a, b) => a - b);
	const since = days.filter((d) => d.date > live);
	const label = (t, props) => <text data-cp="chart.label" fontSize="9.5" {...props}>{t}</text>;
	const last = days[days.length - 1];
	const early = !!(last && last.early && last.date > live);
	const settled = early ? days.slice(0, -1) : days;
	const end0 = early ? settled[settled.length - 1] : null;
	// What hovering a day reads (Christian, 2026-10-28): its position and, from the fix on, where I expect it to land.
	const read = days.map((d) => ({
		x: x(d.date),
		date: d.date,
		early: !!d.early,
		rows: [tr('positionLower', 'Position %s, lower is better', Math.round(d.position * 10) / 10)].concat(
			d.date >= live ? [tr('drExpectLand', 'Where I expect it to land, a projection: #%1$s to #%2$s', pos.expected.low, pos.expected.high)] : []
		),
	}));
	return (
		<div className="cp-pos">
			<HoverChart w={W} h={H} top={T - 4} bottom={H - B} points={read} label={tr('positionChartAria', "The page's position day by day. Use the arrow keys to read each day.")}>
				{ticks.map((p) => (
					<g key={p}>
						<line x1={L} x2={W - R} y1={y(p)} y2={y(p)} stroke="#F1F2F4" />
						{label(`#${p}`, { x: L - 5, y: y(p) + 3.5, textAnchor: 'end', fill: '#9CA3AF' })}
					</g>
				))}
				<rect x={x(live)} y={y(pos.expected.low)} width={x(end) - x(live)} height={y(pos.expected.high) - y(pos.expected.low)} fill="rgba(99,102,241,0.10)" />
				{label(tr('drExpectLandLabel', 'Where I expect it to land (projection)'), { x: x(addDays(end, -1)), y: y(pos.expected.low) + 11, textAnchor: 'end', fill: '#4F46E5' })}
				<line x1={x(live)} x2={x(live)} y1={T - 4} y2={H - B} stroke="#4F46E5" strokeWidth="1.2" />
				{label(tr('drLiveOn', 'Live %s', shortDay(live)), { x: x(live) + 4, y: H - 6, fill: '#4F46E5' })}
				{label(shortDay(end), { x: x(end), y: H - 6, textAnchor: 'end', fill: '#9CA3AF' })}
				{label(shortDay(start), { x: x(start), y: H - 6, fill: '#9CA3AF' })}
				{settled.length ? (
					<polyline
						points={settled.map((d) => `${x(d.date).toFixed(1)},${y(d.position).toFixed(1)}`).join(' ')}
						fill="none"
						stroke="#111827"
						strokeWidth="1.8"
						strokeLinejoin="round"
					/>
				) : null}
				{early ? (
					// Mock 7.2: the early day after the fix hangs off the settled line, dashed and hollow, in indigo.
					<>
						{end0 ? <circle cx={x(end0.date)} cy={y(end0.position)} r="3.2" fill="#111827" stroke="#fff" strokeWidth="1.5" /> : null}
						{end0 ? <line x1={x(end0.date)} y1={y(end0.position)} x2={x(last.date)} y2={y(last.position)} stroke="#4F46E5" strokeWidth="1.8" strokeDasharray="2 2" /> : null}
						<circle cx={x(last.date)} cy={y(last.position)} r="3.2" fill="#fff" stroke="#4F46E5" strokeWidth="1.5" />
						{label(String(Math.round(last.position * 10) / 10), { x: x(last.date) + 6, y: y(last.position) + 3.5, fontSize: '10', fill: '#4338CA', fontWeight: '600' })}
						{label(tr('drEarlyMayChange', '%s, early, may still change', weekdayShort(last.date)), { x: x(last.date) + 6, y: y(last.position) + 15, fill: '#6B7280' })}
					</>
				) : last ? (
					<circle cx={x(last.date)} cy={y(last.position)} r="3.2" fill={last.early ? '#fff' : '#111827'} stroke={last.early ? '#111827' : '#fff'} strokeWidth="1.5" />
				) : null}
				{!since.length && pos.first_numbers_on
					? label(tr('drNoReadingYet', 'No reading since the fix yet. First numbers %s', weekday(pos.first_numbers_on)), { x: x(live) + 6, y: y(Math.min(maxP - 1.8, (avg || maxP - 4) + 1.9)), fontSize: '10', fill: '#6B7280' })
					: null}
			</HoverChart>
		</div>
	);
}

function PositionSec({ item }) {
	const pos = item.position;
	const sinceKnown = item.baseline && item.baseline.clicks_since !== null && item.baseline.clicks_since !== undefined;
	const words = [];
	if (item.first_sign) words.push(tr('drFirstSignOn', '%1$s on %2$s at %3$s.', item.first_sign.text, weekday(siteDay(item.first_sign.at)), clock(item.first_sign.at)));
	// D20: the newest day is an early reading (it may still change); no "two to three days behind".
	const live = siteDay(item.live_at);
	const sinceDays = (pos.days || []).filter((d) => d.date > live);
	if (sinceDays.length && sinceDays.every((d) => d.early)) {
		const d0 = sinceDays[0];
		words.push(tr('drFirstDaySince', '%1$s is the first day since the fix: %2$s, an early reading that may still change, because Google settles a day two to three days later.', weekday(d0.date), Math.round(d0.position * 10) / 10));
	} else if (!sinceKnown && pos.first_numbers_on) {
		words.push(tr('drFirstReadingOn', "The first reading since the fix comes on %s, as an early one, and I'll show you each one.", weekday(pos.first_numbers_on)));
	}
	words.push(tr('drPositionsBounce', 'Positions bounce for a week or two after a rewrite, so I watch the trend.'));
	return (
		<Sec title={pos.keyword ? tr('drPositionFor', 'Position for %s, lower is better', pos.keyword) : tr('drPositionGoogle', 'Position in Google, lower is better')} right={<Src>Search Console</Src>}>
			<PositionChart item={item} />
			<p style={{ fontSize: '12.5px', color: 'var(--cp-muted)', marginTop: '4px' }}>{words.join(' ')}</p>
		</Sec>
	);
}

function BaselineSec({ item }) {
	const b = item.baseline;
	const first = item.position && item.position.first_numbers_on;
	return (
		<Sec title={tr('drClicksThenNow', 'Clicks and impressions, then and now')}>
			<KV
				cells={[
					{
						k: tr('dr28Before', '28 days before %s', shortDay(siteDay(item.live_at))),
						v: b.clicks_before !== null && b.clicks_before !== undefined ? fmtNum(b.clicks_before) : null,
						sub: has(b.impressions_before) ? `${tr('impressions', '%1$s impressions', fmtNum(b.impressions_before))} \u00b7 Search Console` : 'Search Console',
					},
					{
						// D20: only early days since it went live: say so ("Saturday, early").
						k: b.clicks_since_early_from && b.clicks_since_early_from <= addDays(siteDay(item.live_at), 1) ? tr('dayEarly', '%s, early', weekday(b.clicks_since_early_from)) : tr('drSinceLive', 'Since it went live'),
						v: b.clicks_since !== null && b.clicks_since !== undefined ? fmtNum(b.clicks_since) : first ? tr('drFirstNumbers', 'First numbers %s', weekday(first)) : null,
						small: b.clicks_since === null || b.clicks_since === undefined,
						sub: has(b.clicks_since) ? (has(b.impressions_since) ? `${tr('impressions', '%1$s impressions', fmtNum(b.impressions_since))} \u00b7 Search Console` : 'Search Console') : null,
					},
					item.projection
						? { k: `${tr('drIfItWorks', 'If it works')} `, pill: <ProjPill />, v: tr('rangeTo', '%1$s to %2$s', fmtNum(item.projection.low), fmtNum(item.projection.high)), proj: true }
						: null,
				]}
			/>
		</Sec>
	);
}

/** "About: How to Choose a Chawan" */
function aboutLabel(item) {
	const t = String(item.title || '');
	return tr('drAbout', 'About: %s', item.kind === 'post' ? t.split(':')[0].trim() : t);
}

function AskBox({ item, onSent }) {
	const [text, setText] = useState('');
	const [busy, setBusy] = useState(false);
	const canSend = !!text.trim() && !busy && !config.readOnly;
	const send = () => {
		if (!canSend) return;
		setBusy(true);
		postAjax('saiap_agent_thread_send', config.feedNonce, {
			text: text.trim(),
			about_label: aboutLabel(item),
			about_calendar_item_id: item.calendar_item_id || '',
			about_action_id: item.calendar_item_id ? '' : item.action_id || '',
		})
			.then((res) => {
				toChat(res.entries);
				setText('');
				const mine = (res.entries || []).filter((e) => e && e.kind === 'customer').pop();
				onSent(mine ? { entry: mine } : { note: tr('drSentAnswerInChat', "Sent. I'll answer in your chat.") });
			})
			.catch(() => onSent({ note: tr('drDidNotSend', "That didn't send. Nothing changed; try again in a minute.") }))
			.then(() => setBusy(false));
	};
	return (
		<label className="cp-askbox">
			<span className="cp-ctx" data-cp="ctx">
				<Ico name={item.kind === 'fix' ? 'wrench' : 'doc'} />
				{aboutLabel(item)}
			</span>
			<span className="cp-composer__field">
				<textarea
					className="cp-composer__textarea"
					rows={1}
					value={text}
					aria-label={tr('drAskMe', 'Ask me about this')}
					disabled={busy || !!config.readOnly}
					onChange={(e) => setText(e.target.value)}
					onKeyDown={(e) => {
						if (e.key === 'Enter' && !e.shiftKey) {
							e.preventDefault();
							send();
						}
					}}
				/>
				{!text ? (
					<span className="cp-askbox__t cp-composer__input" data-cp="composer">
						{tr('drAskMe', 'Ask me about this')}
					</span>
				) : null}
			</span>
			<button type="button" className="cp-composer__send" aria-label={tr('send', 'Send')} disabled={!canSend} onClick={send}>
				<Ico name="send" />
			</button>
		</label>
	);
}

// ---------------------------------------------------------------------------
// Talking about this item (Christian, 2026-10-28): her words, then the agent's answer, here in the drawer.
// The exchange is in the chat too; the drawer reads the same conversation.
// ---------------------------------------------------------------------------

/** How long the drawer waits for the answer before it says it will be in the chat. */
const ANSWER_WAIT_MS = 120 * 1000;
const ANSWER_POLL_MS = 3000;

/** Her message is about this item. */
function aboutThis(e, item) {
	const a = e && e.kind === 'customer' ? e.about : null;
	if (!a) return false;
	return (!!item.calendar_item_id && a.calendar_item_id === item.calendar_item_id) || (!!item.action_id && a.action_id === item.action_id);
}

/**
 * The agent's answer to her message `id`: the first answer after it that read through it. `strict` (a message sent
 * from this drawer): only an answer that says it read it, never other words the agent wrote meanwhile. History
 * also takes an older answer that did not record what it read.
 */
function answerTo(entries, id, strict) {
	const read = (r) => (r.answered_through == null ? !strict : Number(r.answered_through) >= Number(id));
	return entries.find((r) => r.kind === 'agent' && Number(r.id) > Number(id) && read(r)) || null;
}

/** Pure. This item's last exchanges in the conversation, oldest first: [{ you, reply }]. */
export function itemExchanges(entries, item, max = 2) {
	const list = (entries || []).filter((e) => e && e.id != null);
	return list.filter((e) => aboutThis(e, item)).map((e) => ({ you: e, reply: answerTo(list, e.id) })).slice(-max);
}


/** The chat this drawer sits over (Home), or Home from another tab. */
function chatHref() {
	return `${(window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/'}admin.php?page=saiap`;
}
function onHome() {
	const q = new URLSearchParams(window.location.search);
	return q.get('page') === 'saiap' && (!q.get('tab') || q.get('tab') === 'home' || q.get('tab') === 'dashboard');
}

/** "Show in calendar": the Calendar tab at the item's day, with this panel open on it. Not on the Calendar tab itself. */
function calHref(item, target) {
	if (!item || document.querySelector('.saiap-agent-cal[data-view="calendar"]')) return '';
	const day = /^\d{4}-\d{2}-\d{2}/.exec(String(item.scheduled_for || ''));
	const open = target.calendar_item_id ? `&cp_item=${encodeURIComponent(target.calendar_item_id)}` : target.action_id ? `&cp_fix=${encodeURIComponent(target.action_id)}` : '';
	return `${(window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/'}admin.php?page=saiap&tab=calendar${day ? `&day=${day[0]}` : ''}${open}`;
}

function DrawerTalk({ talk, close }) {
	if (!talk.length) return null;
	const openRef = (ref) => {
		if (ref && (ref.calendar_item_id || ref.action_id)) openItem({ calendar_item_id: ref.calendar_item_id || null, action_id: ref.action_id || null });
	};
	return (
		<div className="cp-drtalk" data-cp="drawer.talk">
			{talk.map((x) => (
				<React.Fragment key={x.you.id}>
					<You text={x.you.text} />
					{x.reply ? (
						<AgentEntry entry={x.reply} onRef={openRef} />
					) : x.late ? (
						<div className="cp-dr__fine" role="status">{tr('drTakingLonger', 'This is taking longer than usual. My answer will be in your chat.')}</div>
					) : (
						<Typing />
					)}
				</React.Fragment>
			))}
			<a
				className="cp-dr__also"
				data-cp="drawer.also"
				href={chatHref()}
				onClick={(e) => {
					// Already on Home: the chat is under the drawer.
					if (onHome()) {
						e.preventDefault();
						close();
					}
				}}
			>
				{tr('drAlsoInChat', 'Also in your chat')}
			</a>
		</div>
	);
}

/**
 * The item's exchanges: what the conversation holds about it when the drawer opens, then each message she sends
 * here, with the answer read from the conversation as it arrives.
 */
function useItemTalk(item) {
	const [talk, setTalk] = useState([]);
	const key = item ? `${item.calendar_item_id || ''}|${item.action_id || ''}` : '';
	useEffect(() => {
		setTalk([]);
		if (!item) return undefined;
		let live = true;
		readThread()
			.then((entries) => {
				if (!live) return;
				const now = Date.now();
				const found = itemExchanges(entries, item).map((x) => ({ ...x, sentAt: Date.parse(x.you.at) || 0 }));
				// An unanswered message older than the wait is not waited on here.
				setTalk((prev) => [...found.map((x) => ({ ...x, late: !x.reply && now - x.sentAt > ANSWER_WAIT_MS })), ...prev.filter((p) => !found.some((f) => f.you.id === p.you.id))]);
			})
			.catch(() => {});
		return () => {
			live = false;
		};
	}, [key]);
	const waiting = talk.some((x) => !x.reply && !x.late);
	useEffect(() => {
		if (!waiting) return undefined;
		let live = true;
		let timer = 0;
		// The next read waits for the last one to come back (never an interval that stacks them).
		const poll = () => {
			timer = setTimeout(() => {
				readThread(true)
					.then((entries) => {
						if (!live) return;
						setTalk((prev) =>
							prev.map((x) => {
								if (x.reply || x.late) return x;
								const reply = answerTo(entries, x.you.id, true);
								if (reply) return { ...x, reply };
								return Date.now() - x.sentAt > ANSWER_WAIT_MS ? { ...x, late: true } : x;
							})
						);
					})
					.catch(() => {})
					.then(() => {
						if (live) poll();
					});
			}, ANSWER_POLL_MS);
		};
		poll();
		return () => {
			live = false;
			clearTimeout(timer);
		};
	}, [waiting, talk.length]);
	const sent = useCallback((entry) => setTalk((prev) => [...prev, { you: entry, reply: null, sentAt: Date.now() }]), []);
	return [talk, sent];
}

// ---------------------------------------------------------------------------
// The foot: only adjustments to this item (mock T43, T503)
// ---------------------------------------------------------------------------

function Foot({ item, refresh, close, note, said }) {
	const [busy, setBusy] = useState(false);
	const [moving, setMoving] = useState(false);
	const [date, setDate] = useState(item.scheduled_for || '');
	const readOnly = !!config.readOnly;
	const run = (p, after) => {
		setBusy(true);
		return p
			.then((res) => {
				setBusy(false);
				if (after) after(res);
			})
			.catch((err) => {
				setBusy(false);
				note((err && err.message) || tr('drDidNotGoThrough', "That didn't go through, so nothing changed. Try again in a minute."));
			});
	};
	// Her words, about this item, to the chat; the agent answers there.
	const say = (words) =>
		run(
			postAjax('saiap_agent_thread_send', config.feedNonce, {
				text: words,
				about_label: aboutLabel(item),
				about_calendar_item_id: item.calendar_item_id || '',
				about_action_id: item.calendar_item_id ? '' : item.action_id || '',
			}),
			(res) => {
				toChat(res.entries);
				// The answer comes here, under her words, as for the ask box.
				const mine = (res.entries || []).filter((e) => e && e.kind === 'customer').pop();
				if (mine && said) {
					note('');
					said(mine);
				} else note(tr('drSentAnswerInChat', "Sent. I'll answer in your chat."));
			}
		);
	const btn = (text, onClick, opts = {}) => (
		<button type="button" key={text} className={`cp-btn${opts.ghost ? ' cp-btn--ghost' : ''}`} data-cp="btn" disabled={busy || readOnly} onClick={onClick}>
			{opts.icon ? <Ico name={opts.icon} /> : null}
			{text}
		</button>
	);
	const moveDate = btn(tr('drMoveDate', 'Move date'), () => setMoving(true), { ghost: item.stage === 'written', icon: 'clock' });
	const skip = btn(
		tr('drSkipPost', 'Skip this post'),
		() => run(calendarAjax('saiap_update_calendar_item', { item_id: item.calendar_item_id, status: 'skipped' }), () => { reloadCalendar(); close(); }),
		{ ghost: true }
	);
	if (moving) {
		return (
			<>
				<input type="date" className="saiap-date-edit-input" value={date} min={today()} onChange={(e) => setDate(e.target.value)} aria-label={tr('drNewDate', 'New date')} />
				<button
					type="button"
					className="cp-btn cp-btn--primary"
					disabled={busy || !/^\d{4}-\d{2}-\d{2}$/.test(date)}
					onClick={() => run(calendarAjax('saiap_update_calendar_item', { item_id: item.calendar_item_id, scheduled_for: date }), () => { setMoving(false); reloadCalendar(); refresh(); })}
				>
					{tr('save', 'Save')}
				</button>
				<button type="button" className="cp-btn cp-btn--ghost" disabled={busy} onClick={() => setMoving(false)}>
					{tr('cancel', 'Cancel')}
				</button>
			</>
		);
	}
	if (item.kind === 'fix') {
		if (item.can_revert) {
			return (
				<>
					<button
						type="button"
						className="cp-btn"
						data-cp="btn"
						disabled={busy || readOnly}
						onClick={() =>
							run(
								postAjax('saiap_work_feed_decide', config.feedNonce, { action_id: item.action_id, decision: 'revert' }),
								() => { reloadCalendar(); refresh(); }
							)
						}
					>
						<Ico name="undo" />
						{tr('drRevertOld', 'Revert to the old page')}
					</button>
					<span className="cp-sep" />
					<span className="cp-dr__fine" data-cp="drawer.fine" style={{ width: 'auto', margin: 0 }}>
						{item.before_words ? tr('drRevertWords', 'Reverting puts back the %s-word page.', fmtNum(item.before_words)) : tr('drRevertPage', 'Reverting puts back your old page.')}
					</span>
				</>
			);
		}
		if (item.stage === 'proposed') {
			return btn(tr('drSeeInChat', 'See it in the chat'), () => {
				close();
				const el = document.querySelector(`[data-action-id="${String(item.action_id).replace(/"/g, '')}"]`);
				if (el) (el.hidden ? el.parentElement : el).scrollIntoView({ block: 'center', behavior: 'smooth' });
			});
		}
		return null;
	}
	if (!item.calendar_item_id) return null;
	if (item.stage === 'written') {
		return (
			<>
				{btn(tr('changeIt', 'Change it'), () => say(tr('changeIt', 'Change it')))}
				{btn(tr('drHoldIt', 'Hold it for me'), () => say(tr('drHoldIt', 'Hold it for me')))}
				<span className="cp-sep" />
				{moveDate}
				{skip}
			</>
		);
	}
	if (item.stage === 'planned') {
		return (
			<>
				{moveDate}
				{btn(tr('drSwapTopic', 'Swap for another topic'), () => run(calendarAjax('saiap_replace_calendar_item', { item_id: item.calendar_item_id }), () => { reloadCalendar(); close(); }))}
				{skip}
			</>
		);
	}
	return null;
}

// ---------------------------------------------------------------------------
// The drawer
// ---------------------------------------------------------------------------

function sameTarget(a, b) {
	return !!a && !!b && ((a.calendar_item_id && a.calendar_item_id === b.calendar_item_id) || (a.action_id && a.action_id === b.action_id));
}

function ItemDrawer({ target, onClose, onStep }) {
	const [item, setItem] = useState(null);
	const [error, setError] = useState('');
	const [notice, setNotice] = useState('');
	const ref = useRef(null);

	const load = useCallback(() => {
		setError('');
		postAjax('saiap_agent_item', config.feedNonce, target.calendar_item_id ? { calendar_item_id: target.calendar_item_id } : { action_id: target.action_id })
			.then((res) => setItem(res))
			.catch(() => setError(tr('drCouldNotOpen', "I couldn't open this just now. Nothing about it has changed. Try again in a minute.")));
	}, [target]);

	useEffect(() => {
		setItem(null);
		setNotice('');
		load();
	}, [load]);

	useEffect(() => {
		const onKey = (e) => {
			if (e.key === 'Escape') onClose();
		};
		document.addEventListener('keydown', onKey);
		return () => document.removeEventListener('keydown', onKey);
	}, [onClose]);

	useEffect(() => {
		if (ref.current) ref.current.focus();
	}, [target]);

	const list = typeof window.saiapCalendarTargets === 'function' ? window.saiapCalendarTargets() : [];
	const at = list.findIndex((t) => sameTarget(t, target));
	const step = (d) => {
		if (at < 0 || !list.length) return;
		onStep(list[(at + d + list.length) % list.length]);
	};

	const kindFix = item ? item.kind === 'fix' : !!(target.action_id && !target.calendar_item_id);
	const top = item
		? item.kind === 'fix'
			? item.live_at
				? tr('drLiveSinceLower', 'live since %s', longDay(siteDay(item.live_at)))
				: longDay(item.scheduled_for)
			: longDay(item.scheduled_for)
		: '';
	const st = item ? status(item) : null;
	const link = item ? statusLink(item) : null;
	const titleLink = item ? titleHref(item) : null;
	const [talk, sent] = useItemTalk(item);
	const scrollRef = useRef(null);
	// Her words and the answer as they arrive: in view at the end of the drawer.
	useEffect(() => {
		const el = scrollRef.current;
		if (el && talk.length) el.scrollTop = el.scrollHeight;
	}, [talk.length, talk.filter((x) => x.reply).length]);
	const live = item && item.kind === 'fix' && (item.stage === 'live' || item.stage === 'measured' || item.stage === 'reverted');

	return (
		<aside className="cp-drawer" data-cp="drawer" role="dialog" aria-label={item ? item.title : tr('drItem', 'Item')} tabIndex={-1} ref={ref}>
			<div className="cp-dr__scroll" ref={scrollRef}>
				<div className="cp-dr__top" data-cp="drawer.top">
					<span className={`cp-dr__kind${kindFix ? ' cp-dr__kind--fix' : ''}`} data-cp="drawer.kind" data-cp-state={kindFix ? 'fix' : ''}>
						<Ico name={kindFix ? 'wrench' : 'doc'} />
						{kindFix ? tr('drPageFix', 'Page fix') : tr('drNewPost', 'New post')}
					</span>
					{top ? <span>&middot; {top}</span> : null}
					{calHref(item, target) ? (
						// Over Home (a chat mention), the panel opens the Calendar tab at its day, highlighted (Christian, 2026-10-30).
						<a className="cp-dr__cal" data-cp="drawer.cal" style={{ marginLeft: 'auto' }} href={calHref(item, target)}>
							<Ico name="cal" />
							{tr('drShowInCalendar', 'Show in calendar')}
						</a>
					) : (
						<span style={{ marginLeft: 'auto' }} />
					)}
					<span className="cp-dr__nav">
						<button type="button" aria-label={tr('drPrevItem', 'Previous item')} disabled={list.length < 2} onClick={() => step(-1)}>
							<Ico name="chev" />
						</button>
						<button type="button" aria-label={tr('drNextItem', 'Next item')} disabled={list.length < 2} onClick={() => step(1)}>
							<Ico name="chev" />
						</button>
					</span>
					<button type="button" className="cp-dr__x" style={{ marginLeft: 0 }} aria-label={tr('close', 'Close')} onClick={onClose}>
						&times;
					</button>
				</div>
				{error ? (
					<div className="cp-drstatus cp-drstatus--grey" data-cp="drawer.status" data-cp-state="gray" role="alert">
						<Ico name="info" />
						<span>{error}</span>
					</div>
				) : null}
				{item ? (
					<>
						<h3 className="cp-dr__title" data-cp="drawer.title">
							{titleLink ? (
								<a className="cp-dr__titlelink" href={titleLink} target="_blank" rel="noopener noreferrer">
									{item.title}
								</a>
							) : (
								item.title
							)}
						</h3>
						{item.kind === 'fix' && item.url ? <div className="cp-dr__url" data-cp="drawer.url">{item.url}</div> : null}
						<div className="cp-steps">
							{steps(item).map((s) => (
								<span key={s.label} className={`cp-step${s.state ? ` cp-step--${s.state}` : ''}${s.state === 'now' && st.tone !== 'amber' ? ' is-indigo' : ''}`} data-cp="step" data-cp-state={s.state}>
									<i>{s.state === 'done' ? <Ico name="check" /> : null}</i>
									{s.label}
								</span>
							))}
						</div>
						<div className={`cp-drstatus cp-drstatus--${st.tone}`} data-cp="drawer.status" data-cp-state={st.tone === 'indigo' ? '' : st.tone === 'grey' ? 'gray' : st.tone}>
							<Ico name={st.icon} />
							<span>
								<b>{st.lead}</b>
								{st.rest}
								{link ? (
									<a className="cp-linkout" data-cp="btn" href={link.href} target="_blank" rel="noopener noreferrer">
										{link.text} <Ico name="link" />
									</a>
								) : null}
							</span>
						</div>
						{!live && item.search ? <SearchSec s={item.search} /> : null}
						{!live && item.why && item.why.length ? (
							<Sec title={tr('drWhyInPlan', "Why it's in the plan")}>
								<Paragraphs list={item.why} />
							</Sec>
						) : null}
						{item.kind === 'post' && (item.stage === 'written' || item.stage === 'published') ? <DraftSec item={item} /> : null}
						{item.kind === 'post' && (item.stage === 'planned' || item.stage === 'writing') && item.cover && item.cover.length ? (
							<Sec title={tr('drWhatCover', "What I'll cover")}>
								{item.cover.map((c, i) => (
									<p key={i}>{c}</p>
								))}
								{item.write_on ? (
									<p style={{ color: 'var(--cp-muted)', fontSize: '12.5px' }}>
										{tr('drWantInOut', 'Want something in or out? Tell me before %s and it goes into the draft.', weekday(item.write_on))}
									</p>
								) : null}
							</Sec>
						) : null}
						{!live && item.projection ? <ProjectionSec item={item} /> : null}
						{live && item.changes ? <ChangesSec item={item} /> : null}
						{live && item.stage !== 'reverted' && item.position ? <PositionSec item={item} /> : null}
						{live && item.stage !== 'reverted' && item.baseline ? <BaselineSec item={item} /> : null}
						<DrawerTalk talk={talk} close={onClose} />
					</>
				) : !error ? (
					<div className="saiap-setup-stream__loading" style={{ padding: '24px 0' }}>
						<div className="cp-skel" style={{ width: '70%' }} />
						<div className="cp-skel" style={{ width: '90%', marginTop: 10 }} />
					</div>
				) : null}
			</div>
			{/* D17 (mock 7.1, 7.1b, 7.2): the ask box sits above the buttons, out of the scrolling part, so it is always in view. */}
			{item && (!config.readOnly || notice) ? (
				<div style={{ flex: 'none', padding: '8px 24px 0' }}>
					{config.readOnly ? null : (
						<AskBox
							item={item}
							onSent={(r) => {
								setNotice(r.note || '');
								if (r.entry) sent(r.entry);
							}}
						/>
					)}
					{notice ? <div className="cp-dr__fine" role="status">{notice}</div> : null}
				</div>
			) : null}
			<div className="cp-dr__foot" data-cp="drawer.foot">
				{item ? <Foot item={item} refresh={load} close={onClose} note={setNotice} said={sent} /> : null}
			</div>
		</aside>
	);
}

// ---------------------------------------------------------------------------
// Mounting: one drawer, first in the page (the mock draws it over the page)
// ---------------------------------------------------------------------------

let root = null;
let opener = null;
let current = null;

function render() {
	if (!root) return;
	const select = window.saiapCalendarSelect || (() => {});
	if (!current) {
		select(null);
		mount(root, <></>);
		return;
	}
	select(current);
	const key = current.calendar_item_id || current.action_id;
	// Something in the item that throws while it draws: the drawer says it could not open it, and closes as usual.
	const failed = (
		<aside className="cp-drawer" data-cp="drawer" role="dialog" aria-label={tr('drItem', 'Item')} tabIndex={-1}>
			<div className="cp-dr__scroll">
				<div className="cp-dr__top" data-cp="drawer.top">
					<span style={{ marginLeft: 'auto' }} />
					<button type="button" className="cp-dr__x" style={{ marginLeft: 0 }} aria-label={tr('close', 'Close')} onClick={closeItem}>
						&times;
					</button>
				</div>
				<div className="cp-drstatus cp-drstatus--grey" data-cp="drawer.status" data-cp-state="gray" role="alert">
					<Ico name="info" />
					<span>{tr('drCouldNotOpen', "I couldn't open this just now. Nothing about it has changed. Try again in a minute.")}</span>
				</div>
			</div>
		</aside>
	);
	mount(
		root,
		<Boundary key={key} fallback={failed}>
			<ItemDrawer key={key} target={current} onClose={closeItem} onStep={openItemTarget} />
		</Boundary>
	);
}

function openItemTarget(target) {
	current = target;
	render();
}

function closeItem() {
	current = null;
	render();
	// Back to where the customer was: the card or the mention that opened it.
	if (opener && document.body.contains(opener)) opener.focus({ preventScroll: true });
	opener = null;
	const url = new URL(window.location.href);
	if (url.searchParams.has('cp_item') || url.searchParams.has('cp_fix')) {
		url.searchParams.delete('cp_item');
		url.searchParams.delete('cp_fix');
		window.history.replaceState(null, '', url.toString());
	}
}

/**
 * Open the drawer on a calendar item ({calendar_item_id}) or a change
 * ({action_id}). `from` is the element pressed, which gets the focus back.
 */
export function openItem(target, from) {
	if (!target || (!target.calendar_item_id && !target.action_id)) return;
	if (!root) {
		const page = document.querySelector('.wrap.saiap-admin-page');
		if (!page) return;
		root = document.createElement('div');
		root.className = 'saiap-item-drawer-root';
		page.insertBefore(root, page.firstChild);
	}
	opener = from || document.activeElement;
	openItemTarget({ calendar_item_id: target.calendar_item_id || null, action_id: target.calendar_item_id ? null : target.action_id || null });
}

/** `?cp_item=<calendar item id>` or `?cp_fix=<action id>` opens the drawer on load (a link from an email or a test). */
export function openItemFromUrl() {
	const q = new URLSearchParams(window.location.search);
	if (q.get('cp_item')) openItem({ calendar_item_id: q.get('cp_item') });
	else if (q.get('cp_fix')) openItem({ action_id: q.get('cp_fix') });
}
