/**
 * The agent surface's shared pieces: the panel head, the composer, messages,
 * work rows, the customer's bubble and the collapsed question. Markup and class
 * names follow the mock storybook (test-harness/mock-storybook/components.py),
 * which is the spec; agent-surface.css carries its look. The data-cp tags are
 * the parity contract's (test-harness/parity/CONTRACT.md) and are invisible.
 */

import React, { useState, useRef, useEffect } from 'react';
import ReactDOM from 'react-dom';

const config = window.saiapSetupStream || {};
// The chat's own words, localized by setup-stream.php (the bundle this file ships
// in). Each English string stays as the fallback, so nothing changes until a
// translation arrives.
const { i18n = {} } = config;

/** `words` with `%s` (or `%d`), or `%1$s`, `%2$s`, ... filled from `args`, in order. */
export function fill(words, ...args) {
	let n = 0;
	return String(words).replace(/%(?:(\d+)\$)?[sd]/g, (m, at) => {
		const v = at ? args[parseInt(at, 10) - 1] : args[n++];
		return v === undefined || v === null ? m : String(v);
	});
}

/**
 * A fixed string of the agent surface, translated: setup-stream.php prints each one through __() under its key, and
 * the English stays here as the fallback (scripts/test-agent-surface.js checks the two agree). Placeholders as fill.
 */
export function tr(key, english, ...args) {
	const words = typeof i18n[key] === 'string' && i18n[key] ? i18n[key] : english;
	return args.length ? fill(words, ...args) : words;
}

/**
 * A sentence about a count, in the form the site's language uses for that count. setup-stream.php prints the string as
 * its translated forms (saiap_js_plural, from _n_noop) and the language's plural rule as `pluralIndex`, the form for
 * every count from 0 to 199 (from 200 on, a count takes the form of 100 + n % 100). Without them, English: `one` for
 * 1, `many` otherwise. Placeholders as fill.
 */
export function trPlural(key, count, one, many, ...args) {
	const n = Math.floor(Math.abs(Number(count))) || 0;
	const forms = key ? i18n[key] : null;
	const index = i18n.pluralIndex;
	let words = n === 1 ? one : many;
	if (Array.isArray(forms) && Array.isArray(index) && index.length === 200) {
		const form = forms[index[n < 200 ? n : 100 + (n % 100)]];
		if (typeof form === 'string' && form) words = form;
	}
	return fill(words, ...args);
}

/** A translated list (month or day names), when it came whole; else the English. */
export function trList(key, english) {
	return Array.isArray(i18n[key]) && i18n[key].length === english.length ? i18n[key] : english;
}

// ---------------------------------------------------------------------------
// Mounting
// ---------------------------------------------------------------------------

/** Each container's root: a container is mounted once and drawn again through the same root, never a second one. */
const roots = new WeakMap();

/**
 * Draw `element` into `container` with a React 18 root (createRoot, from wp.element on WordPress 6.2 and later, which
 * this plugin's 6.6 minimum always has). ReactDOM.render is gone in React 19; it stays only as the way in on a
 * WordPress older than 6.2, which has no createRoot. A root draws on its own schedule, not before mount() returns:
 * anything that measures or focuses what it drew does so in an effect, or watches for it (fitPanel).
 */
export function mount(container, element) {
	let root = roots.get(container);
	if (!root) {
		const wpElement = window.wp && window.wp.element;
		const createRoot = (wpElement && wpElement.createRoot) || ReactDOM.createRoot;
		if (typeof createRoot === 'function') {
			root = createRoot(container);
			roots.set(container, root);
		}
	}
	if (root) {
		root.render(element);
		return;
	}
	const { render } = ReactDOM;
	render(element, container);
}

// ---------------------------------------------------------------------------
// Time, in the site's own time zone (the customer's clock, not the browser's)
// ---------------------------------------------------------------------------

function fmt(ms, opts) {
	const d = new Date(ms);
	try {
		return d.toLocaleString([], config.timezone ? { ...opts, timeZone: config.timezone } : opts);
	} catch (e) {
		return d.toLocaleString([], opts);
	}
}

/** "Thursday" */
export function fmtWeekday(ms) {
	return fmt(ms, { weekday: 'long' });
}

/** "10:11 AM" */
export function clockTime(ms) {
	return fmt(ms, { hour: 'numeric', minute: '2-digit' });
}

/** "Sunday, 8:20 AM" */
export function dayTime(ms) {
	return `${fmt(ms, { weekday: 'long' })}, ${clockTime(ms)}`;
}

/** "Sun 8:20 AM": the head's clock on a phone. */
export function shortDayTime(ms) {
	return `${fmt(ms, { weekday: 'short' })} ${clockTime(ms)}`;
}

/** "Saturday, September 26": the day a run of work happened. */
export function dayLabel(ms) {
	return fmt(ms, { weekday: 'long', month: 'long', day: 'numeric' });
}

/** The calendar day in the site's zone, for grouping: "2026-09-26". */
export function dayKey(ms) {
	return fmt(ms, { year: 'numeric', month: '2-digit', day: '2-digit' });
}

/** "1:48" */
export function minSec(ms) {
	const total = Math.max(0, Math.ceil(ms / 1000));
	const m = Math.floor(total / 60);
	const s = total % 60;
	return `${m}:${s < 10 ? '0' : ''}${s}`;
}

/** A countdown that cannot read as a clock time: "9 min 48 s", "48 s". */
export function countdown(ms) {
	const total = Math.max(0, Math.ceil(ms / 1000));
	const m = Math.floor(total / 60);
	const s = total % 60;
	return m ? tr('countdownMinSec', '%1$s min %2$s s', m, s) : tr('countdownSec', '%s s', s);
}

// ---------------------------------------------------------------------------
// Icons and the ClearPost mark (decorative: aria-hidden, never compared)
// ---------------------------------------------------------------------------

const ICONS = {
	check: <path d="M3.5 8.5l3 3 6-7" />,
	clock: (
		<>
			<circle cx="8" cy="8" r="6" />
			<path d="M8 4.8V8l2.2 1.6" />
		</>
	),
	send: <path d="M8 13V3M3.8 7.2L8 3l4.2 4.2" />,
	pen: <path d="M10.5 2.5l3 3L6 13H3v-3z" />,
	info: (
		<>
			<circle cx="8" cy="8" r="6" />
			<path d="M8 7.2v4M8 4.9v.1" />
		</>
	),
	doc: (
		<>
			<path d="M4 1.8h5.2L12.5 5v9.2H4z" />
			<path d="M9 1.8V5h3.5M6 8h4.5M6 10.5h4.5" />
		</>
	),
	search: (
		<>
			<circle cx="7" cy="7" r="4.3" />
			<path d="M10.2 10.2L14 14" />
		</>
	),
	chart: (
		<>
			<path d="M2 13.5h12" />
			<path d="M3.5 11l3-3.5 2.5 2 4-5" />
		</>
	),
	globe: (
		<>
			<circle cx="8" cy="8" r="6" />
			<path d="M2 8h12M8 2c2 2.2 2 9.8 0 12M8 2c-2 2.2-2 9.8 0 12" />
		</>
	),
	wrench: <path d="M10.2 2.2a3.3 3.3 0 0 0-3.9 4.4L2.2 10.7a1.4 1.4 0 0 0 2 2l4.1-4.1a3.3 3.3 0 0 0 4.4-3.9l-2 2-1.8-.4-.4-1.8z" />,
	link: (
		<>
			<path d="M6.5 9.5l3-3" />
			<path d="M7.5 4.5l1-1a2.5 2.5 0 0 1 3.5 3.5l-1 1M8.5 11.5l-1 1A2.5 2.5 0 0 1 4 9l1-1" />
		</>
	),
	shield: (
		<>
			<path d="M8 1.8l5 2v4c0 3-2.2 5.3-5 6.4C5.2 13.1 3 10.8 3 7.8v-4z" />
			<path d="M8 5.5v3M8 10.6v.1" />
		</>
	),
	chev: <path d="M4 6l4 4 4-4" />,
	cal: (
		<>
			<rect x="2.5" y="3.5" width="11" height="10" rx="1.5" />
			<path d="M2.5 6.5h11M5.5 2v3M10.5 2v3" />
		</>
	),
	file: (
		<>
			<path d="M4 1.8h8v12.4H4z" />
			<path d="M6 5h4M6 7.5h4M6 10h2.5" />
		</>
	),
	undo: (
		<>
			<path d="M5 3.5L2.5 6 5 8.5" />
			<path d="M2.5 6h7a3.5 3.5 0 0 1 0 7H6" />
		</>
	),
};

export function Ico({ name, className }) {
	return (
		<svg
			className={className}
			viewBox="0 0 16 16"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.5"
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
		>
			{ICONS[name] || ICONS.info}
		</svg>
	);
}

/** The ClearPost sun, from assets/images/clearpost-sun-logo-icon-drawn.svg. */
export function Mark({ small }) {
	return (
		<span className={`cp-mark${small ? ' cp-mark--sm' : ''}`} aria-hidden="true">
			<svg viewBox="0 0 461 279" fill="#fff" aria-hidden="true">
				<rect x="17" y="236" width="426" height="43" rx="21.5" />
				<rect x="13.3154" y="142" width="65" height="43" rx="21.5" transform="rotate(18.0386 13.3154 142)" />
				<rect x="108.858" y="32.6328" width="65" height="43" rx="21.5" transform="rotate(52.5368 108.858 32.6328)" />
				<rect x="251.577" y="0.382324" width="65" height="43" rx="21.5" transform="rotate(90.5097 251.577 0.382324)" />
				<rect x="384.875" y="56.9009" width="65" height="43" rx="21.5" transform="rotate(123.768 384.875 56.9009)" />
				<rect x="460.145" y="182.293" width="65" height="43" rx="21.5" transform="rotate(160.788 460.145 182.293)" />
				<path d="M230.5 108C295.393 108 348 160.83 348 226C348 245.06 343.498 263.064 335.507 279H125.493C117.502 263.064 113 245.06 113 226C113 160.83 165.607 108 230.5 108Z" />
			</svg>
		</span>
	);
}

// ---------------------------------------------------------------------------
// The panel
// ---------------------------------------------------------------------------

/**
 * The panel head: name, status dot and words, and the clock line.
 * dot: live | wait | done | idle.
 */
export function AgentHead({ status, statusShort, dot, meta, metaShort }) {
	return (
		<div className="cp-agent__head">
			<Mark />
			<span className="cp-agent__name" data-cp="agent.name">ClearPost</span>
			{status ? (
				<span className="cp-status" data-cp="agent.status" data-cp-state={dot}>
					<span className={`cp-dot cp-dot--${dot}`} />
					<b>{statusShort ? <><span className="cp-meta__long">{status}</span><span className="cp-meta__short">{statusShort}</span></> : status}</b>
				</span>
			) : null}
			{meta ? (
				<span className="cp-agent__meta" data-cp="agent.meta">
					{metaShort ? <><span className="cp-meta__long">{meta}</span><span className="cp-meta__short">{metaShort}</span></> : meta}
				</span>
			) : null}
		</div>
	);
}

/**
 * The reply box, always under the thread. It sends only where the backend can
 * take the words (onSend set); elsewhere the send button stays off.
 */
let composerIds = 0;

export function Composer({ onSend, hint, placeholder: words, chip, onClearChip }) {
	const [text, setText] = useState('');
	const [busy, setBusy] = useState(false);
	// The box is a label for the textarea by id: without `for`, a click on the chip's words or the box's padding
	// pressed the first control inside it, the chip's Remove, and dropped what she was asking about.
	const fieldId = useRef(null);
	if (fieldId.current === null) fieldId.current = `cp-composer-${++composerIds}`;
	// A change attached from Results ("Ask about this in the chat", mock 7.4): it rides in the box as a chip.
	const placeholder = chip ? tr('askAboutThis', 'Ask about this') : words || tr('composerPlaceholder', 'Reply, correct me, or ask anything');
	const canSend = !!onSend && !!text.trim() && !busy;
	const send = () => {
		if (!canSend) return;
		setBusy(true);
		Promise.resolve(onSend(text.trim()))
			.then(() => setText(''))
			.catch(() => {})
			.then(() => setBusy(false));
	};
	return (
		<div className="cp-composer">
			{/* Typed into, the box itself is the reply box and her words are its own (mock 7.4: the chip, then what she typed). */}
			<label className="cp-composer__box" htmlFor={fieldId.current} data-cp={text ? 'composer' : undefined}>
				{chip ? (
					<span className="cp-ctx" data-cp="ctx">
						<Ico name={chip.icon || 'wrench'} />
						{chip.label}
						{onClearChip ? (
							<button type="button" className="cp-ctx__x" aria-label={tr('remove', 'Remove')} onClick={onClearChip}>
								&times;
							</button>
						) : null}
					</span>
				) : null}
				<span className="cp-composer__field">
					<textarea
						id={fieldId.current}
						className="cp-composer__textarea"
						data-cp={text ? 'composer.typed' : undefined}
						rows={1}
						value={text}
						autoFocus={!!chip}
						aria-label={placeholder}
						disabled={busy}
						onChange={(e) => setText(e.target.value)}
						onKeyDown={(e) => {
							if (e.key === 'Enter' && !e.shiftKey) {
								e.preventDefault();
								send();
							}
						}}
					/>
					{!text ? (
						<span className="cp-composer__input" data-cp="composer">
							{placeholder}
						</span>
					) : null}
				</span>
				<button
					type="button"
					className="cp-composer__send"
					aria-label={tr('send', 'Send')}
					disabled={!canSend}
					onClick={send}
				>
					<Ico name="send" />
				</button>
			</label>
			{hint ? <div className="cp-composer__hint" data-cp="composer.hint">{hint}</div> : null}
		</div>
	);
}

// ---------------------------------------------------------------------------
// Thread items
// ---------------------------------------------------------------------------

/** A search as Results lists it: trimmed, lower case, single spaces. */
export const normSearch = (k) => String(k || '').trim().toLowerCase().replace(/\s+/g, ' ');

/**
 * The searches Results tracks, from the first thread read's `tracked_searches` (or Results' own list). Kept on the
 * window because the Home chat, Results and the drawer are separate bundles. Null: not known, so none is linked.
 */
export function setTrackedSearches(list) {
	window.saiapTrackedSearches = Array.isArray(list) ? list.map(normSearch).filter(Boolean) : null;
}

/** Results with that search's row in view, or null when Results does not track it. */
export function trackedSearchHref(term) {
	const list = window.saiapTrackedSearches;
	const k = normSearch(term);
	if (!k || !Array.isArray(list) || !list.includes(k)) return null;
	return `${(window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/'}admin.php?page=saiap&tab=results&search=${encodeURIComponent(k)}`;
}

/**
 * A search named in a sentence. Christian, 2026-11-02: "it only makes sense to chipify something in the middle of a
 * sentence if you can click on it". One Results tracks is a chip that links to its row there; any other is plain words.
 */
export function kwMark(term, key) {
	const href = trackedSearchHref(term);
	return href ? (
		<a className="kw" data-cp="kw" data-cp-state="link" key={key} href={href}>
			{term}
		</a>
	) : (
		term
	);
}

/**
 * Inline marks in the agent's words: `search term` is a keyword, **x** is bold.
 */
function inline(text, keyBase) {
	const out = [];
	const re = /`([^`]+)`|\*\*([^*]+)\*\*/g;
	let last = 0;
	let m;
	let i = 0;
	while ((m = re.exec(text))) {
		if (m.index > last) out.push(text.slice(last, m.index));
		if (m[1] !== undefined) {
			out.push(kwMark(m[1], `${keyBase}-k${i++}`));
		} else {
			out.push(<strong key={`${keyBase}-b${i++}`}>{m[2]}</strong>);
		}
		last = re.lastIndex;
	}
	if (last < text.length) out.push(text.slice(last));
	return out;
}

const LIST_LINE = /^\s*(?:[-*•]|\d+[.)])\s+/;

/** An agent message: one paragraph per block, list blocks as list items. */
export function Msg({ text, cont, children, keywords, diff }) {
	// The backend's search terms (setup's `keywords`): the first occurrence of
	// each in the message is set in the keyword style.
	const kws = Array.isArray(keywords) ? keywords.filter(Boolean) : [];
	const used = new Set();
	const words = (t, keyBase) => {
		if (!kws.length) return inline(t, keyBase);
		const mine = kws.filter((k) => !used.has(k) && t.indexOf(k) >= 0);
		mine.forEach((k) => used.add(k));
		return mine.length ? marked(t, mine, [], null, keyBase) : inline(t, keyBase);
	};
	const blocks = String(text || '')
		.split(/\n\s*\n/)
		.map((b) => b.trim())
		.filter(Boolean);
	return (
		<div className={`cp-msg${cont ? ' cp-msg--cont' : ''}`} data-cp="msg">
			<span className="cp-msg__gut"><Mark small /></span>
			<div className="cp-msg__body">
				{diff && Array.isArray(diff.rows) && !(parseInt(diff.after, 10) > 0) ? <MsgDiff diff={diff} /> : null}
				{blocks.map((b, bi) => {
					const after = diff && Array.isArray(diff.rows) && Math.min(blocks.length, parseInt(diff.after, 10) || 0) === bi + 1 ? <MsgDiff key={`d${bi}`} diff={diff} /> : null;
					const lines = b.split('\n').filter((l) => l.trim());
					if (lines.length && lines.every((l) => LIST_LINE.test(l))) {
						return (
							<React.Fragment key={bi}>
								<ol>
									{lines.map((l, li) => (
										<li key={li} data-cp="msg.li">{words(l.replace(LIST_LINE, ''), `${bi}-${li}`)}</li>
									))}
								</ol>
								{after}
							</React.Fragment>
						);
					}
					return (
						<React.Fragment key={bi}>
							<p data-cp="msg.p">{words(lines.join(' '), String(bi))}</p>
							{after}
						</React.Fragment>
					);
				})}
				{children}
			</div>
		</div>
	);
}

export function Phase({ children, divRef, setup }) {
	return (
		<div className={`cp-phase${setup ? ' cp-phase--setup' : ''}`} data-cp="phase" ref={divRef} role="separator">
			{children}
		</div>
	);
}

/**
 * N45. Whether the side panel waits for her, so the head never says "Nothing needs you right now" beside a "Waiting
 * for you" card. The backend says it as `panel.waiting`; an older backend without it is read from the cards (an
 * amber badge on the "waiting" section, as the backend's panelWaits does).
 */
export function panelWaiting(panel) {
	if (!panel || typeof panel !== 'object') return false;
	if (typeof panel.waiting === 'boolean') return panel.waiting;
	const sections = Array.isArray(panel.sections) ? panel.sections : [];
	return sections.some((x) => x && x.id === 'waiting' && x.badge && x.badge.tone === 'amber');
}

/**
 * N38. What an allowed change's row says about when it goes live. The backend sends `goes_live` on an allowed row
 * dated later ("on Tuesday, November 17, the day it is planned for on your calendar"), so the row agrees with the
 * agent's line; without it (an older backend) the row says "next", as before. `choice` is the allow that let it run:
 * 'once' for Allow once, anything else for her yes on the row.
 */
export function queuedChangeNote(row, words = i18n) {
	const when = row && typeof row.goes_live === 'string' ? row.goes_live.trim() : '';
	const once = row && row.choice === 'once';
	if (when) {
		return fill(
			once
				? words.allowedOnceOn || 'You allowed this once. I\'ll make this change %s, and it shows here as done once it\'s on your page.'
				: words.changeQueuedOn || 'You said yes. I\'ll make this change %s, and it shows here as done once it\'s on your page.',
			when
		);
	}
	return once
		? words.allowedOnce || 'You allowed this once. I\'ll make this change next, and it shows here as done once it\'s on your page.'
		: words.changeQueued || 'You said yes. I\'ll make this change next, and it shows here as done once it\'s on your page.';
}

/**
 * The payment line the backend writes when she subscribes (#104 subscribed.ts, mock 5.4). Read by its mark, as the
 * backend reads it (thread.ts lineIs): a chat in another language holds the line translated, mark kept. Only a line
 * stored before marks, and never a translated one, is read by its English words.
 */
export function isSubscribedLine(e) {
	if (!e || e.kind !== 'event') return false;
	if (e.mark) return e.mark === 'subscribed';
	return !e.chat_language && /^Subscribed to ClearPost\b/.test(String(e.text || ''));
}

export function Event({ icon, children }) {
	return (
		<div className="cp-event" data-cp="event">
			<Ico name={icon || 'check'} />
			<span>{children}</span>
		</div>
	);
}

/** A block of the agent's actions. */
export function Work({ children }) {
	return <div className="cp-work" data-cp="work">{children}</div>;
}

/**
 * One action. state: done | live | stopped | detour | waiting (the parity contract's
 * own states; waiting: her site collects it, site-collect.php). meta: the right-hand detail. sub: the line under a live row.
 */
export function WorkRow({ icon, label, meta, state, sub, more }) {
	const [open, setOpen] = useState(false);
	// A done row opens to what it did (mock's chevron). A row with nothing stored draws no chevron: nothing to open.
	const lines = (more && more.lines) || [];
	const rows = (more && more.rows) || [];
	// The page's address comes from the backend's event: only an http(s) one is a link.
	const url = more ? safeHref(more.url) : null;
	const opens = (!state || state === 'done' || state === 'detour') && !!more && (lines.length > 0 || rows.length > 0 || !!url);
	const mark =
		state === 'live' ? (
			<span className="cp-spin" />
		) : state === 'stopped' ? (
			<span className="cp-stop" />
		) : state === 'detour' ? (
			<Ico name="info" />
		) : state === 'waiting' ? (
			<Ico name="clock" />
		) : (
			<Ico name="check" />
		);
	return (
		<>
			<div className={`cp-work__row${state && state !== 'done' ? ` cp-work__row--${state}` : ''}`} data-cp="work.row" data-cp-state={state || 'done'}>
				<span className="cp-work__ico"><Ico name={icon || 'doc'} /></span>
				<span className="cp-work__label" data-cp="work.label">{label}</span>
				<span className="cp-work__meta" data-cp="work.meta">{meta || ''}</span>
				<span className="cp-work__state" aria-hidden="true">{mark}</span>
				{opens ? (
					<button type="button" className={`cp-work__chev${open ? ' is-open' : ''}`} aria-expanded={open} aria-label={open ? tr('showLess', 'Show less') : tr('showMore', 'Show more')} onClick={() => setOpen(!open)}>
						<Ico name="chev" />
					</button>
				) : null}
			</div>
			{sub ? <div className="cp-work__sub" data-cp="work.sub">{sub}</div> : null}
			{opens && open ? (
				<div className="cp-work__more" data-cp="work.more">
					{lines.map((l, i) => <p key={i}>{l}</p>)}
					{rows.map((r, i) => <div className="cp-work__more-row" key={i}><span>{r.label}</span><span>{r.value}</span></div>)}
					{url ? <a href={url} target="_blank" rel="noopener noreferrer">{tr('seeThePage', 'See the page')}</a> : null}
				</div>
			) : null}
		</>
	);
}

/** The customer's words, with the label above (for example "Your answer"). */
export function You({ label, text, note }) {
	return (
		<div className="cp-you" data-cp="you">
			{label ? <span className="cp-you__label" data-cp="you.label">{label}</span> : null}
			<div className="cp-you__bubble" data-cp="you.text">{text}</div>
			{note ? (
				<span className="cp-you__note" data-cp="you.note">
					<Ico name="clock" />
					{note}
				</span>
			) : null}
		</div>
	);
}

/** A question already answered or timed out, collapsed to one line. */
export function AskDone({ children, icon, action }) {
	return (
		<div className="cp-ask-done" data-cp="ask.done">
			<Ico name={icon || 'clock'} />
			<span>{children}</span>
			{action || null}
		</div>
	);
}

// ---------------------------------------------------------------------------
// The agent's stored words (thread entries) and the side panel
// ---------------------------------------------------------------------------

/**
 * One paragraph with its search terms in the keyword style and its mentions of
 * work items as buttons. Each term and mention is marked at its first
 * occurrence in the paragraph.
 */
export function marked(text, keywords, refs, onRef, keyBase) {
	// Bold first, so a mark inside it stays bold: `**Your Matcha Bowls page**` with a link on the name. Each keyword and ref once.
	const runs = String(text).split('**');
	if (runs.length >= 3 && runs.length % 2 === 1) {
		const leftK = [...(keywords || [])];
		const leftR = [...(refs || [])];
		const take = (list, has) => list.splice(0, list.length).filter((x) => (has(x) ? true : (list.push(x), false)));
		return runs.flatMap((run, i) => {
			if (!run) return [];
			const k = take(leftK, (x) => x && run.indexOf(x) >= 0);
			const r = take(leftR, (x) => x && typeof x.text === 'string' && x.text && nameAt(run, x.text, 0) >= 0);
			const inner = marked(run, k, r, onRef, `${keyBase}-r${i}`);
			return i % 2 ? [<strong key={`${keyBase}-s${i}`}>{inner}</strong>] : inner;
		});
	}
	const marks = [];
	// No pill inside the words (Christian 2026-11-02: "it only makes sense to chipify something in the middle of a
	// sentence if you can click on it"): an entry's `pills` are not drawn; the words say "around" or "at this pace".
	(keywords || []).forEach((k) => {
		const i = k ? text.indexOf(k) : -1;
		if (i >= 0) marks.push({ i, len: k.length, kw: k });
	});
	(refs || []).forEach((r) => {
		const i = r && typeof r.text === 'string' && r.text ? nameAt(text, r.text, 0) : -1;
		// A page the words name and nothing else links to it (Christian, 2026-10-27); a work item keeps its drawer or card.
		const href = !r.action_id && !r.calendar_item_id && !r.opens ? safeHref(r.url) : null;
		if (i >= 0) marks.push({ i, len: r.text.length, ref: r, href, source: !!r.source });
	});
	marks.sort((a, b) => a.i - b.i);
	const out = [];
	let at = 0;
	marks.forEach((m, n) => {
		if (m.i < at) return; // overlapping: the earlier mark wins
		if (m.i > at) out.push(...inline(text.slice(at, m.i), `${keyBase}-p${n}`));
		const t = text.slice(m.i, m.i + m.len);
		if (m.kw) {
			out.push(kwMark(t, `${keyBase}-${n}`));
		} else if (m.href && m.source) {
			// A published source named in a chat message is a plain underlined link (approved page, Christian 2026-11-06).
			out.push(
				<a className="cp-plink" data-cp="plink" key={`${keyBase}-${n}`} href={m.href} target="_blank" rel="noopener noreferrer">
					{t}
				</a>
			);
		} else if (m.href) {
			out.push(
				<a className="cp-ref" data-cp="ref" key={`${keyBase}-${n}`} href={m.href} target="_blank" rel="noopener noreferrer">
					<Ico name="doc" />
					{t}
				</a>
			);
		} else {
			out.push(
				<button type="button" className="cp-ref" data-cp="ref" key={`${keyBase}-${n}`} onClick={() => onRef && onRef(m.ref)}>
					<Ico name="doc" />
					{t}
				</button>
			);
		}
		at = m.i + m.len;
	});
	if (at < text.length) out.push(...inline(text.slice(at), `${keyBase}-end`));
	return out;
}

/**
 * One malformed field never blanks the page (pre-launch review of PR #87, 2026-11-17): whatever throws while the
 * surface below this draws shows `fallback` in its place, the calm card, and the rest of WordPress stays as it was.
 */
export class Boundary extends React.Component {
	constructor(props) {
		super(props);
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	componentDidCatch(err) {
		console.error('[clearpost]', err);
	}

	render() {
		return this.state.failed ? this.props.fallback || null : this.props.children;
	}
}

/** The change a link opens at (#cp-action-<id>), or ''. A mangled hash (#cp-action-%E0) never throws. */
export function linkedActionId() {
	const m = /^#cp-action-(.+)$/.exec(window.location.hash || '');
	if (!m) return '';
	try {
		return decodeURIComponent(m[1]);
	} catch (e) {
		return '';
	}
}

/** An http(s) URL fit for an href, else null (the words came from a model). */
export function safeHref(url) {
	return typeof url === 'string' && /^https?:\/\//i.test(url) ? url : null;
}

/** Where a name stands as a whole name (never inside a longer word: "Tea" in "Teapots"), from `from` on, or -1. */
function nameAt(text, name, from) {
	for (let at = text.indexOf(name, from); at >= 0; at = text.indexOf(name, at + 1)) {
		const before = text.charAt(at - 1), after = text.charAt(at + name.length);
		if (!/[\p{L}\p{N}]/u.test(before) && !/[\p{L}\p{N}]/u.test(after)) return at;
	}
	return -1;
}

/**
 * Words with each existing page they name drawn as a link to it (the backend's `refs` with a `url`, or Results'
 * `links`): the first place each name stands, once per line, as `marked` links a mention once. Strings and links, for any line that is not the agent's message.
 */
export function linkNames(text, links, keyBase) {
	const str = String(text == null ? '' : text);
	const marks = [];
	(links || [])
		.filter((l) => l && typeof l.text === 'string' && l.text && safeHref(l.url))
		.sort((a, b) => b.text.length - a.text.length)
		.forEach((l) => {
			let at = nameAt(str, l.text, 0);
			while (at >= 0 && marks.some((m) => at < m.end && at + l.text.length > m.at)) at = nameAt(str, l.text, at + 1);
			if (at >= 0) marks.push({ at, end: at + l.text.length, url: safeHref(l.url), text: l.text });
		});
	if (!marks.length) return str;
	marks.sort((a, b) => a.at - b.at);
	const out = [];
	let from = 0;
	marks.forEach((m, i) => {
		if (m.at > from) out.push(str.slice(from, m.at));
		out.push(
			<a key={`${keyBase || 'l'}-${i}`} className="cp-plink" data-cp="plink" href={m.url} target="_blank" rel="noopener noreferrer">
				{str.slice(m.at, m.end)}
			</a>
		);
		from = m.end;
	});
	if (from < str.length) out.push(str.slice(from));
	return out;
}

/**
 * A line with **bold** leads and its marks (Results' lines): one list of marks covers the counts that open what they
 * count (`goes`, each `{text, go}`, taken in order, a repeated count at its next place) and the pages it names
 * (`links`, as linkNames). Marks never overlap; a count goes first. Bold may sit inside or around a mark ("**13**
 * changes", "**13 changes** need your OK"): each piece keeps its bold. `goLink(go, children, key)` draws a count's link.
 */
export function markedLine(text, { links, goes, goLink, keyBase } = {}) {
	const raw = String(text == null ? '' : text);
	// The words without the ** marks, and where the bold runs are in them.
	let plain = '';
	const bold = [];
	raw.split(/\*\*/).forEach((part, i) => {
		if (i % 2 && part) bold.push({ at: plain.length, end: plain.length + part.length });
		plain += part;
	});
	const marks = [];
	const free = (at, len) => !marks.some((m) => at < m.end && at + len > m.at);
	const after = {};
	(goLink ? goes || [] : []).forEach((g) => {
		if (!g || !g.text || !g.go) return;
		let at = nameAt(plain, g.text, after[g.text] || 0);
		while (at >= 0 && !free(at, g.text.length)) at = nameAt(plain, g.text, at + 1);
		if (at < 0) return;
		after[g.text] = at + g.text.length;
		marks.push({ at, end: at + g.text.length, go: g.go });
	});
	(links || [])
		.filter((l) => l && typeof l.text === 'string' && l.text && safeHref(l.url))
		.sort((a, b) => b.text.length - a.text.length)
		.forEach((l) => {
			let at = nameAt(plain, l.text, 0);
			while (at >= 0 && !free(at, l.text.length)) at = nameAt(plain, l.text, at + 1);
			if (at >= 0) marks.push({ at, end: at + l.text.length, url: safeHref(l.url) });
		});
	marks.sort((a, b) => a.at - b.at);
	// The words from `from` to `to`, each piece bold where a bold run covers it.
	const pieces = (from, to, key) => {
		const cuts = [...new Set([from, to, ...bold.flatMap((b) => [b.at, b.end]).filter((x) => x > from && x < to)])].sort((a, b) => a - b);
		return cuts.slice(0, -1).map((at, i) => {
			const words = plain.slice(at, cuts[i + 1]);
			return bold.some((b) => b.at <= at && cuts[i + 1] <= b.end) ? <b key={`${key}-${i}`}>{words}</b> : <React.Fragment key={`${key}-${i}`}>{words}</React.Fragment>;
		});
	};
	const out = [];
	let from = 0;
	const base = keyBase || 'm';
	marks.forEach((m, i) => {
		if (m.at > from) out.push(...pieces(from, m.at, `${base}-t${i}`));
		const inner = pieces(m.at, m.end, `${base}-k${i}`);
		out.push(
			m.go ? (
				goLink(m.go, inner, `${base}-g${i}`)
			) : (
				<a key={`${base}-l${i}`} className="cp-plink" data-cp="plink" href={m.url} target="_blank" rel="noopener noreferrer">
					{inner}
				</a>
			)
		);
		from = m.end;
	});
	if (from < plain.length) out.push(...pieces(from, plain.length, `${base}-t${marks.length}`));
	return out;
}

/** A number column ("12,600", "+250 to +630", "about 4 of 13") is set right-aligned, as in the mock. */
const NUMERIC = /^(about )?[+-]?[\d,]+%?( to [+-]?[\d,]+%?)?( of \d+)?$/;

/** A table inside an agent's message: the header row, then each row. Cells can be empty (a Total row). */
function MsgTable({ table }) {
	const head = Array.isArray(table.head) ? table.head : [];
	const rows = Array.isArray(table.rows) ? table.rows : [];
	const num = head.map((_, c) => c > 0 && rows.some((r) => r[c]) && rows.every((r) => !r[c] || NUMERIC.test(String(r[c]))));
	// A measuring table ("Here's when I'll look"): the first column on one line, the last as a muted hint (mock 4.3).
	const measure = table.style === 'measure';
	// A before-and-after table (an empty corner, then "Live again: yours" and "Taken off: mine", mock 6.6a): the row
	// names on one line, the first column tinted as what is live, the second struck through as what was taken off.
	// Only when the last column says it was taken off: an ordinary grid ("This week", "Last week") is never struck through.
	const compare = !measure && head.length === 3 && !String(head[0] || '').trim() && /\b(taken off|removed|before|old)\b/i.test(String(head[2] || ''));
	return (
		<div className="cp-table-wrap">
			<table className={`cp-table${measure ? ' cp-measure' : ''}${compare ? ' cp-table--compare' : ''}`}>
				<tbody>
					{head.length ? (
						<tr data-cp="table.row">{head.map((h, c) => <th key={c} style={num[c] ? { textAlign: 'right' } : null}>{h}</th>)}</tr>
					) : null}
					{rows.map((r, i) => (
						<tr key={i} data-cp="table.row" className={i === rows.length - 1 && /^total$/i.test(String(r[0] || '')) ? 'total' : ''}>
							{r.map((cell, c) => <td key={c} className={num[c] ? 'n' : measure && c > 0 && c === r.length - 1 ? 'hint' : compare && c ? (c === 1 ? 'on' : 'off') : ''}>{cell}</td>)}
						</tr>
					))}
				</tbody>
			</table>
		</div>
	);
}

/**
 * What changed, among the agent's words (thread.ts ThreadDiff): a plan diff (date, words with the line under them,
 * volume; a post taken out struck through) or a text diff (the page section, then each line added or taken out).
 */
export function MsgDiff({ diff }) {
	const rows = diff && Array.isArray(diff.rows) ? diff.rows : [];
	if (!rows.length) return null;
	if (diff.style === 'text') {
		const out = [];
		let sec = null;
		rows.forEach((r, i) => {
			if (r.section && r.section !== sec) {
				sec = r.section;
				out.push(<div key={`s${i}`} className="cp-tdiff__sec" data-cp="diff.sec">{r.section}</div>);
			}
			out.push(
				<div key={`r${i}`} className={`cp-tdiff__row cp-tdiff__row--${r.change}`} data-cp="diff.row" data-cp-state={r.change}>
					<b>{r.change === 'out' ? '-' : '+'}</b>
					<span>{r.text}</span>
				</div>
			);
		});
		return <div className="cp-tdiff">{out}</div>;
	}
	return (
		<div className="cp-diff">
			{rows.map((r, i) => (
				<div key={i} className={`cp-diff__row cp-diff__row--${r.change}`} data-cp="diff.row" data-cp-state={r.change}>
					<span className="d">{r.date || ''}</span>
					<span className={r.change === 'out' ? 't' : undefined}>
						{r.lead ? <b style={{ fontWeight: 600 }}>{r.lead}</b> : null}
						{r.lead ? ' ' : null}
						{r.text}
						{r.sub ? <span className="t2">{r.sub}</span> : null}
					</span>
					<span className="v">{r.value || ''}</span>
				</div>
			))}
		</div>
	);
}

/** "Tue, Oct 21" for a YYYY-MM-DD day: the site's own day, as the backend sends it, so no time zone moves it. */
export function chartDay(date) {
	const [y, m, d] = String(date).split('-').map(Number);
	if (!y || !m || !d) return String(date || '');
	return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
}

/**
 * A chart she can read point by point (Christian, 2026-10-28: "hover over the chart to see the values at each
 * point"). Over the plot, a thin guide snaps to the nearest drawn point and a tip says its day and each value there.
 * Mouse: hover. Touch: tap to show, tap elsewhere to hide. Keyboard: the chart takes focus, arrow keys move the
 * guide, Escape hides it. `points`: [{ x, date, early, rows: [text] }], x in the chart's own units (its viewBox);
 * only the numbers the chart already draws. `top`, `bottom`: the plot's edges, for the guide. `earlyWord`: the tip's
 * word for an early point (the same string as the Results legend's, translated by the caller); `label`, `earlyWord`
 * default to their English so a caller that passes nothing ships exactly what it shipped.
 */
export function HoverChart({ w, h, top, bottom, points, label, earlyWord = tr('chartEarlyWord', 'Early, may still change'), children }) {
	const [at, setAt] = useState(-1);
	const box = useRef(null);
	const pts = (points || []).filter((p) => p && Number.isFinite(p.x));
	useEffect(() => {
		if (at < 0) return undefined;
		// A tap elsewhere hides it (touch has no leave).
		const away = (e) => {
			if (box.current && !box.current.contains(e.target)) setAt(-1);
		};
		document.addEventListener('pointerdown', away);
		return () => document.removeEventListener('pointerdown', away);
	}, [at]);
	if (!pts.length) return <svg viewBox={`0 0 ${w} ${h}`} fontFamily="-apple-system, Segoe UI, Roboto, sans-serif">{children}</svg>;
	const nearest = (e) => {
		const r = box.current.getBoundingClientRect();
		const sx = ((e.clientX - r.left) * w) / Math.max(1, r.width);
		let best = 0;
		pts.forEach((p, i) => {
			if (Math.abs(p.x - sx) < Math.abs(pts[best].x - sx)) best = i;
		});
		return best;
	};
	const key = (e) => {
		if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
			e.preventDefault();
			const d = e.key === 'ArrowLeft' ? -1 : 1;
			setAt((i) => (i < 0 ? pts.length - 1 : Math.min(pts.length - 1, Math.max(0, i + d))));
		} else if (e.key === 'Escape') setAt(-1);
	};
	const p = at >= 0 ? pts[Math.min(at, pts.length - 1)] : null;
	const left = p ? (p.x / w) * 100 : 0;
	return (
		<div
			className="cp-hchart"
			ref={box}
			tabIndex={0}
			role="group"
			aria-label={label || tr('chartAria', 'Chart. Use the arrow keys to read each day.')}
			onPointerMove={(e) => e.pointerType === 'mouse' && setAt(nearest(e))}
			onPointerLeave={(e) => e.pointerType === 'mouse' && setAt(-1)}
			onPointerDown={(e) => e.pointerType !== 'mouse' && setAt(nearest(e))}
			onFocus={() => setAt((i) => (i < 0 ? pts.length - 1 : i))}
			onBlur={() => setAt(-1)}
			onKeyDown={key}
		>
			<svg viewBox={`0 0 ${w} ${h}`} fontFamily="-apple-system, Segoe UI, Roboto, sans-serif">
				{children}
				{p ? <line x1={p.x} x2={p.x} y1={top} y2={bottom} stroke="#6B7280" strokeWidth="1" data-cp="chart.guide" pointerEvents="none" /> : null}
			</svg>
			{p ? (
				<div className={`cp-hchart__tip${left > 60 ? ' cp-hchart__tip--left' : ''}`} style={{ left: `${left}%` }} role="status" data-cp="chart.tip">
					<b data-cp="chart.tip.date">{chartDay(p.date)}</b>
					{p.rows.map((t) => (
						<span key={t} data-cp="chart.tip.row">{t}</span>
					))}
					{p.early ? <span className="cp-hchart__early" data-cp="chart.tip.row">{earlyWord}</span> : null}
				</div>
			) : null}
		</div>
	);
}

const DAY_MS = 86400000;
const dateMs = (d) => Date.parse(`${d}T12:00:00Z`);
const utcFmt = (d, opts) => new Date(dateMs(d)).toLocaleDateString('en-US', { ...opts, timeZone: 'UTC' });

/**
 * A signal card's chart (thread.ts SignalChart, mock 4.6): the page's spot day by day, the fix marked, the days since
 * drawn hollow and dashed (measured, not yet a trend). Lower is better, so the axis runs down.
 */
export function SignalChart({ chart }) {
	const days = (chart && Array.isArray(chart.days) ? chart.days : []).filter((d) => d && d.position !== null && d.position !== undefined);
	const before = days.filter((d) => d.date <= chart.live_date);
	const after = days.filter((d) => d.date > chart.live_date);
	if (!before.length || !after.length) return null;
	const w = 720, h = 150, L = 40, R = 78, T = 16, B = 28;
	const first = dateMs(before[0].date);
	const total = Math.round((dateMs(after[after.length - 1].date) - first) / DAY_MS) + 1;
	const ix = (d) => Math.round((dateMs(d) - first) / DAY_MS);
	const x = (i) => L + (i * (w - L - R)) / (total > 1 ? total - 1 : 1);
	const all = days.map((d) => d.position);
	const lo = Math.floor(Math.min(...all)) - 1, hi = Math.ceil(Math.max(...all)) + 1;
	const y = (v) => T + ((h - T - B) * (v - lo)) / (hi - lo);
	const ticks = [];
	for (let v = lo + 1; v <= hi; v++) if (v % 2 === 0) ticks.push(v);
	const avg = Number(chart.before_average);
	const steady = before.every((d) => Math.abs(d.position - avg) <= 1);
	const lastBefore = before[before.length - 1];
	const fx = x(ix(lastBefore.date)) + (x(1) - x(0)) * 0.5;
	const live = chart.live_at ? `${fmt(Date.parse(chart.live_at), { weekday: 'short' })} ${clockTime(Date.parse(chart.live_at))}` : utcFmt(chart.live_date, { weekday: 'short' });
	const dayWord = (d) => {
		const n = Math.round((dateMs(d) - dateMs(chart.live_date)) / DAY_MS);
		return trPlural('sigDaysN', n, '%1$s, %2$s day', '%1$s, %2$s days', utcFmt(d, { weekday: 'short' }), n);
	};
	const label = (t, props, k) => <text key={k} data-cp="chart.label" {...props}>{t}</text>;
	const g = [];
	ticks.forEach((v) => {
		g.push(<line key={`g${v}`} x1={L} x2={w - R + 6} y1={y(v)} y2={y(v)} stroke="#F1F2F4" />);
		g.push(label(`#${v}`, { x: L - 8, y: y(v) + 4, textAnchor: 'end', fontSize: '11', fill: '#9CA3AF' }, `t${v}`));
	});
	g.push(<polyline key="pb" points={before.map((d) => `${x(ix(d.date)).toFixed(1)},${y(d.position).toFixed(1)}`).join(' ')} fill="none" stroke="#9CA3AF" strokeWidth="1.8" strokeLinejoin="round" />);
	g.push(<line key="fx" x1={fx} x2={fx} y1={T} y2={h - B} stroke="#C7D2FE" strokeDasharray="3 3" />);
	g.push(label(tr('sigFixLive', 'Fix live, %s', live), { x: fx - 6, y: T + 8, textAnchor: 'end', fontSize: '11', fill: '#4338CA' }, 'fl'));
	g.push(
		label(
			steady
				? tr('sigBeforeSteady', 'Before the fix: about #%1$s, every day (average %2$s)', Math.round(avg), avg.toFixed(1))
				: tr('sigBefore', 'Before the fix: about #%1$s (average %2$s)', Math.round(avg), avg.toFixed(1)),
			{ x: L + 60, y: y(Math.min(...before.map((d) => d.position)) - 0.9), fontSize: '11', fill: '#6B7280' },
			'bf'
		)
	);
	// D20: with early days (chart.early_from), settled days since the fix are filled on a dashed line and early ones
	// hollow on a dotted one; an earlier day's label sits above its point ("Sat 10.6"), the last says "Sun, early".
	const withEarly = !!chart.early_from;
	let prev = lastBefore;
	after.forEach((d, j) => {
		const i = ix(d.date);
		const isEarly = withEarly && (d.early || d.date >= chart.early_from);
		const last = j === after.length - 1;
		g.push(<line key={`al${j}`} x1={x(ix(prev.date))} y1={y(prev.position)} x2={x(i)} y2={y(d.position)} stroke="#4F46E5" strokeWidth="1.8" strokeDasharray={isEarly ? '2 2' : '4 3'} />);
		g.push(<circle key={`ac${j}`} cx={x(i)} cy={y(d.position)} r="4" fill={withEarly && !isEarly ? '#4F46E5' : '#fff'} stroke="#4F46E5" strokeWidth="2" />);
		if (withEarly && !last) {
			g.push(label(`${utcFmt(d.date, { weekday: 'short' })} ${d.position}`, { x: x(i), y: y(d.position) - 9, textAnchor: 'end', fontSize: '12', fontWeight: '600', fill: '#4338CA' }, `av${j}`));
		} else {
			g.push(label(String(d.position), { x: x(i) + 8, y: y(d.position) + 4, fontSize: '12', fontWeight: '600', fill: '#4338CA' }, `av${j}`));
			g.push(label(isEarly ? tr('dayEarly', '%s, early', utcFmt(d.date, { weekday: 'short' })) : dayWord(d.date), { x: x(i) + 8, y: y(d.position) + 18, fontSize: '11', fill: '#6B7280' }, `ad${j}`));
		}
		prev = d;
	});
	g.push(label(utcFmt(before[0].date, { month: 'short', day: 'numeric' }), { x: L, y: h - 8, fontSize: '11', fill: '#9CA3AF' }, 'x0'));
	g.push(label(utcFmt(after[after.length - 1].date, { weekday: 'short' }), { x: x(total - 1), y: h - 8, textAnchor: 'middle', fontSize: '11', fill: '#9CA3AF' }, 'x1'));
	const pos = (v) => tr('positionLower', 'Position %s, lower is better', Math.round(v * 10) / 10);
	const read = days.map((d) => ({ x: x(ix(d.date)), date: d.date, early: withEarly && d.date > chart.live_date && (d.early || d.date >= chart.early_from), rows: [pos(d.position)] }));
	return (
		<div className="cp-sig__chart">
			<HoverChart w={w} h={h} top={T} bottom={h - B} points={read} label={tr('positionChartAria', "The page's position day by day. Use the arrow keys to read each day.")}>{g}</HoverChart>
		</div>
	);
}

const LEDGER_ICON = { chart: 'chart', bag: 'chart', search: 'search', wrench: 'wrench', doc: 'doc', link: 'link', clock: 'clock', users: 'info', check: 'check' };

/** An itemised account inside an agent's message (mock 5.1, 5.3): sections of lines, each with its detail. */
function MsgLedger({ ledger }) {
	return (
		<div className="cp-ledger">
			{(ledger.sections || []).map((sec, si) => (
				<div key={si} className="cp-ledger__sec">
					<div className="cp-ledger__h" data-cp="ledger.h">
						{sec.heading}
						{sec.pill ? <>{'\u00a0'}<Pill badge={sec.pill} /></> : null}
						{sec.source ? <span className="cp-src" data-cp="src">{sec.source}</span> : null}
					</div>
					<ul>
						{(sec.rows || []).map((r, ri) => (
							<li key={ri} data-cp="ledger.row">
								<Ico name={LEDGER_ICON[r.icon] || 'check'} />
								<span>
									{inline(String(r.text || ''), `lg${si}-${ri}`)}
									{r.sub ? <small>{linkNames(r.sub, r.links, `lg${si}-${ri}`)}</small> : null}
								</span>
								<span className={`m${r.meta && /waiting/i.test(r.meta) ? ' m--amber' : ''}`}>{r.meta || ''}</span>
							</li>
						))}
					</ul>
				</div>
			))}
		</div>
	);
}

const DOW_SHORT = trList('daysShort', ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']);

/** "Thu, Oct 1" for a YYYY-MM-DD day (the site's day, as the backend sends it). */
function datedDay(date) {
	const [y, m, d] = String(date).split('-').map(Number);
	if (!y || !m || !d) return '';
	return `${DOW_SHORT[new Date(Date.UTC(y, m - 1, d)).getUTCDay()]}, ${MONTH_SHORT[m - 1]} ${d}`;
}

/** A dated list under an agent's message (mock 5.4, "Here's the next month"): each day, its bold lead and the words after. */
function MsgDated({ dated }) {
	return (
		<div className="cp-dated">
			<ul>
				{dated.rows.map((r, i) => (
					<li key={i} data-cp="dated.row">
						<span className="d">{datedDay(r.date)}</span>
						<span>
							{r.lead ? <b>{r.lead}</b> : null}
							{String(r.text || '')}
						</span>
					</li>
				))}
			</ul>
		</div>
	);
}

/** An agent entry from the thread: paragraphs (with a table after the first `table.after` of them), then list items. */
export function AgentEntry({ entry, cont, onRef, actions }) {
	const paragraphs = Array.isArray(entry.paragraphs) ? entry.paragraphs : [];
	const items = Array.isArray(entry.items) ? entry.items : [];
	const table = entry.table && Array.isArray(entry.table.rows) ? entry.table : null;
	const tableAt = table ? Math.min(paragraphs.length, Math.max(0, parseInt(table.after, 10) || 0)) : -1;
	const diff = entry.diff && Array.isArray(entry.diff.rows) ? entry.diff : null;
	const diffAt = diff ? Math.min(paragraphs.length, Math.max(0, parseInt(diff.after, 10) || 0)) : -1;
	const ledger = entry.ledger && Array.isArray(entry.ledger.sections) ? entry.ledger : null;
	const ledgerAt = ledger ? Math.min(paragraphs.length, Math.max(0, parseInt(ledger.after, 10) || 0)) : -1;
	// A mention is a link once in a message, where it first appears (mock 7.1: "Matcha Bowls page" twice, linked once).
	const linked = new Set();
	const refsFor = (text) => (entry.refs || []).filter((r) => {
		if (!r || !r.text || linked.has(r.text) || String(text).indexOf(r.text) < 0) return false;
		linked.add(r.text);
		return true;
	});
	// The list sits after `items_after` paragraphs when the backend says so (a paragraph after the list), else last.
	const itemsAt = entry.items_after === null || entry.items_after === undefined ? -1 : Math.max(0, parseInt(entry.items_after, 10) || 0);
	const list = () => items.length ? (
		<ol>
			{items.map((li, i) => (
				<li key={`l${i}`} data-cp="msg.li">{marked(String(li), entry.keywords, refsFor(li), onRef, `l${i}`)}</li>
			))}
		</ol>
	) : null;
	const dated = entry.dated && Array.isArray(entry.dated.rows) && entry.dated.rows.length ? entry.dated : null;
	// A ledger after the last words, with nothing after it, sits under the message, outside the bubble, as the mock
	// draws every ledger (5.1 to 5.6): its own left margin, the message's width.
	const ledgerOut = !!ledger && ledgerAt === paragraphs.length && !items.length && !(actions && actions.length);
	return (
		<>
		<div className={`cp-msg${cont ? ' cp-msg--cont' : ''}`} data-cp="msg">
			<span className="cp-msg__gut"><Mark small /></span>
			<div className="cp-msg__body">
				{tableAt === 0 ? <MsgTable table={table} /> : null}
				{diffAt === 0 ? <MsgDiff diff={diff} /> : null}
				{ledgerAt === 0 ? <MsgLedger ledger={ledger} /> : null}
				{itemsAt === 0 && paragraphs.length ? list() : null}
				{paragraphs.map((p, i) => (
					<React.Fragment key={`p${i}`}>
						<p data-cp="msg.p">{marked(String(p), entry.keywords, refsFor(p), onRef, `p${i}`)}</p>
						{tableAt === i + 1 ? <MsgTable table={table} /> : null}
						{diffAt === i + 1 ? <MsgDiff diff={diff} /> : null}
						{ledgerAt === i + 1 && !ledgerOut ? <MsgLedger ledger={ledger} /> : null}
						{itemsAt === i + 1 && i + 1 < paragraphs.length ? list() : null}
					</React.Fragment>
				))}
				{itemsAt >= 0 && itemsAt < paragraphs.length ? null : list()}
			</div>
		</div>
		{/* Buttons under the message, outside the bubble, as the mock draws them (2.8, 2.9, 5.3, 6.6b). */}
		{actions && actions.length ? <div className="cp-actions">{actions}</div> : null}
		{ledgerOut ? <MsgLedger ledger={ledger} /> : null}
		{/* The dated list sits under the message, as the mock draws it (its own left margin, outside the bubble). */}
		{dated ? <MsgDated dated={dated} /> : null}
		</>
	);
}

const MONTH_SHORT = trList('months', ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']);

/**
 * The target, tracked (mock 7.1, 7.9): months along the bottom, the site's
 * 28-day clicks as a line with the latest labelled, and the band from the day
 * the target was set to the target date, its ends labelled.
 */
function TargetChart({ chart }) {
	const measured = Array.isArray(chart.measured) ? chart.measured : [];
	const band = Array.isArray(chart.band) ? chart.band : [];
	if (!measured.length || !band.length) return null;
	// D20 (Christian, 2026-10-14): impressions as a gray line on their own scale at the right ("35k"); an early last
	// point (may still change) hollow at a dotted end.
	const impr = measured.filter((p) => typeof p.impressions === 'number');
	const w = 320, h = 128, L = 34, R = impr.length ? 58 : 40, T = 10, B = 20;
	const [fy, fm] = String(chart.from_month).split('-').map(Number);
	const [ty, tm] = String(chart.to_month).split('-').map(Number);
	const months = (ty - fy) * 12 + (tm - fm);
	if (!(months > 0)) return null;
	// x: months since the first month's first day, a day's share of its month added.
	const xi = (date) => {
		const [y, m, d] = String(date).split('-').map(Number);
		const dim = new Date(Date.UTC(y, m, 0)).getUTCDate();
		return (y - fy) * 12 + (m - fm) + (d - 1) / dim;
	};
	// The axis runs from the first month's first day to the last month's last day (the band ends on the target date,
	// Dec 31), so the band's end and its two numbers stay inside the chart; each month's name marks its first day.
	const xs = (i) => L + (i * (w - L - R)) / (months + 1);
	const lo = Math.min(...measured.map((p) => p.clicks), ...band.map((b) => b.low));
	const hi = Math.max(...measured.map((p) => p.clicks), ...band.map((b) => b.high));
	const ymin = Math.floor((lo - 200) / 100) * 100;
	const ymax = Math.ceil((hi + 170) / 100) * 100;
	const y = (v) => T + (h - T - B) * (1 - (v - ymin) / (ymax - ymin));
	const ticks = [];
	for (let v = Math.ceil(ymin / 500) * 500; v < ymax; v += 500) if (v > ymin) ticks.push(v);
	const n0 = (v) => Math.round(v).toLocaleString('en-US');
	const label = (t, attrs, k) => <text key={k} {...attrs} data-cp="chart.label">{t}</text>;
	const g = [];
	ticks.forEach((v) => {
		g.push(<line key={`g${v}`} x1={L} x2={w - R + 4} y1={y(v)} y2={y(v)} stroke="#F1F2F4" />);
		g.push(label(n0(v), { x: L - 5, y: y(v) + 3.5, textAnchor: 'end', fontSize: '9.5', fill: '#9CA3AF' }, `t${v}`));
	});
	// The impressions scale on the right, read with the left one (mock 7.x: both axes, then the months).
	let yi = null;
	if (impr.length) {
		const iv = impr.map((p) => p.impressions);
		const imin = Math.floor((Math.min(...iv) - 5000) / 10000) * 10000;
		const imax = Math.max(imin + 10000, Math.ceil(Math.max(...iv) / 10000) * 10000);
		yi = (v) => T + (h - T - B) * (1 - (v - imin) / (imax - imin));
		for (let v = imin + 5000; v < imax; v += 5000) g.push(label(`${v / 1000}k`, { x: w - 2, y: yi(v) + 3.5, textAnchor: 'end', fontSize: '9.5', fill: '#9CA3AF' }, `i${v}`));
	}
	for (let i = 0; i <= months; i++) {
		g.push(label(MONTH_SHORT[(fm - 1 + i) % 12], { x: xs(i), y: h - 5, textAnchor: 'middle', fontSize: '9.5', fill: '#9CA3AF' }, `m${i}`));
	}
	const pts = (arr, k) => arr.map((b) => `${xs(xi(b.date)).toFixed(1)},${y(b[k]).toFixed(1)}`).join(' ');
	// A measured line: settled points solid, early ones dotted on hollow points.
	function line(arr, yf, stroke, sw, r, k) {
		const solid = arr.filter((p) => !p.early);
		const early = arr.filter((p) => p.early);
		const end = solid[solid.length - 1];
		const at = (p) => `${xs(xi(p.date)).toFixed(1)},${yf(p).toFixed(1)}`;
		const out = [<polyline key={`${k}l`} points={solid.map(at).join(' ')} fill="none" stroke={stroke} strokeWidth={sw} strokeLinejoin="round" />];
		if (end && early.length) out.push(<polyline key={`${k}e`} points={[end].concat(early).map(at).join(' ')} fill="none" stroke={stroke} strokeWidth={sw} strokeDasharray="2 2" />);
		if (end) out.push(<circle key={`${k}c`} cx={xs(xi(end.date))} cy={yf(end)} r={r} fill={stroke} stroke="#fff" strokeWidth="1.5" />);
		early.forEach((p) => out.push(<circle key={`${k}o${p.date}`} cx={xs(xi(p.date))} cy={yf(p)} r={r} fill="#fff" stroke={stroke} strokeWidth="1.5" />));
		return out;
	}
	g.push(<polygon key="band" points={`${pts(band, 'high')} ${pts([...band].reverse(), 'low')}`} fill="rgba(99,102,241,0.12)" />);
	['low', 'high'].forEach((k) => g.push(<polyline key={k} points={pts(band, k)} fill="none" stroke="#4F46E5" strokeWidth="1.2" strokeDasharray="4 3" opacity=".7" />));
	const end = band[band.length - 1];
	g.push(label(n0(end.high), { x: xs(xi(end.date)) + 5, y: y(end.high) + 3, fontSize: '10', fontWeight: '600', fill: '#4F46E5' }, 'bh'));
	g.push(label(n0(end.low), { x: xs(xi(end.date)) + 5, y: y(end.low) + 3, fontSize: '10', fontWeight: '600', fill: '#4F46E5' }, 'bl'));
	if (yi) g.push(...line(impr, (p) => yi(p.impressions), '#9CA3AF', 1.6, 2.8, 'impr'));
	g.push(...line(measured, (p) => y(p.clicks), '#111827', 2, 3.5, 'clicks'));
	const settled = measured.filter((p) => !p.early);
	const last = settled.length ? settled[settled.length - 1] : measured[measured.length - 1];
	g.push(label(n0(last.clicks), { x: xs(xi(last.date)), y: y(last.clicks) - 9, textAnchor: 'middle', fontSize: '10', fontWeight: '600', fill: '#111827' }, 'now'));
	// Each measured day, and the band where it is drawn at that day (linear between its points, as the polygon is).
	const bandAt = (date) => {
		const t = xi(date);
		for (let i = 1; i < band.length; i++) {
			const a = band[i - 1], b = band[i], ta = xi(a.date), tb = xi(b.date);
			if (t >= ta && t <= tb) {
				const f = tb > ta ? (t - ta) / (tb - ta) : 0;
				return { low: a.low + (b.low - a.low) * f, high: a.high + (b.high - a.high) * f };
			}
		}
		return null;
	};
	const read = measured.map((p) => {
		const b = bandAt(p.date);
		const rows = [tr('hoverClicks', '%1$s clicks, last 28 days', n0(p.clicks))];
		if (typeof p.impressions === 'number') rows.push(tr('impressions', '%1$s impressions', n0(p.impressions)));
		if (b) rows.push(tr('hoverTarget', 'Target, a projection: %1$s to %2$s', n0(b.low), n0(b.high)));
		return { x: xs(xi(p.date)), date: p.date, early: !!p.early, rows };
	});
	return (
		<div className="cp-target__chart">
			<HoverChart w={w} h={h} top={T} bottom={h - B} points={read} label={tr('targetChartAria', 'Clicks against your target. Use the arrow keys to read each day.')}>{g}</HoverChart>
		</div>
	);
}

/** A pill: plain, indigo, amber, proj, est, guess or early. Indigo is only its color, so it is no state (parity CONTRACT.md). */
export function Pill({ badge }) {
	if (!badge || !badge.text) return null;
	const tone = badge.tone && badge.tone !== 'plain' ? badge.tone : '';
	return (
		<span className={`cp-pill${tone ? ` cp-pill--${tone}` : ''}`} data-cp="pill" data-cp-state={tone === 'indigo' ? '' : tone}>
			{badge.text}
		</span>
	);
}

/** A field's source label: "You changed this, 10:09 AM" for two minutes after an edit, then the backend's words. */
/** Her correction is news for two minutes after she makes it (mock 1.6); after that it is an ordinary line (1.7). */
function justEdited(f) {
	const at = f.edited_at ? Date.parse(f.edited_at) : NaN;
	return Number.isFinite(at) && Date.now() - at < 2 * 60 * 1000;
}

function fieldSource(f) {
	if (justEdited(f)) return tr('youChangedThis', 'You changed this, %s', clockTime(Date.parse(f.edited_at)));
	return f.source || '';
}

/** The line's state as shown: `edited` only while it is news; an edit with no time stays marked. */
function fieldState(f) {
	if (f.state === 'edited' && f.edited_at && !justEdited(f)) return '';
	return f.state || '';
}

/**
 * One line of a side-panel card. On the understanding card a line can be corrected: click it (or Tab to it and press
 * Enter or Space), type, Enter saves (Escape, or clicking away, leaves it as it was). From the keyboard the focus
 * comes back to the line when it closes.
 */
function Field({ f, onSave }) {
	const [editing, setEditing] = useState(false);
	const [text, setText] = useState(f.value || '');
	const [busy, setBusy] = useState(false);
	const line = useRef(null);
	const src = fieldSource(f);
	const state = fieldState(f);
	const start = () => {
		if (!onSave || editing) return;
		setText(f.value || '');
		setEditing(true);
	};
	const close = (refocus) => {
		setEditing(false);
		if (refocus) setTimeout(() => line.current && line.current.focus(), 0);
	};
	const save = () => {
		const v = text.trim();
		if (!v || v === f.value) {
			close(true);
			return;
		}
		setBusy(true);
		onSave(v)
			.then(() => close(true))
			.catch(() => {})
			.then(() => setBusy(false));
	};
	// Reachable and opened from the keyboard while it is a line; once it is an input, the input has the keys.
	const asButton = !!onSave && !editing && f.state !== 'loading';
	return (
		<div
			className={`cp-field${state ? ` cp-field--${state}` : ''}${onSave ? ' cp-field--editable' : ''}`}
			data-cp="field"
			data-cp-state={state}
			ref={line}
			role={asButton ? 'button' : undefined}
			tabIndex={asButton ? 0 : undefined}
			onClick={start}
			onKeyDown={(ev) => {
				if (asButton && ev.target === ev.currentTarget && (ev.key === 'Enter' || ev.key === ' ')) {
					ev.preventDefault();
					start();
				}
			}}
		>
			<div className="cp-field__label" data-cp="field.label">
				{f.label}
				{src ? <span className="cp-src" data-cp="src">{src}</span> : null}
			</div>
			{f.state === 'loading' ? (
				<>
					<div className="cp-skel" style={{ width: '78%' }} />
					<div className="cp-skel" style={{ width: '52%' }} />
				</>
			) : editing ? (
				<div className="cp-field__value" data-cp="field.value">
					<input
						type="text"
						className="cp-field__input"
						value={text}
						disabled={busy}
						autoFocus
						aria-label={f.label}
						onChange={(ev) => setText(ev.target.value)}
						onBlur={() => !busy && setEditing(false)}
						onKeyDown={(ev) => {
							if (ev.key === 'Enter') {
								ev.preventDefault();
								save();
							} else if (ev.key === 'Escape') {
								close(true);
							}
						}}
					/>
				</div>
			) : (
				<div className="cp-field__value" data-cp="field.value">
					{f.value}
					{f.tag && f.tag.text ? ' \u00a0' : ' '}
					<Pill badge={f.tag} />
					{f.note ? (
						<>
							<br />
							<span style={{ color: 'var(--cp-muted)', fontSize: 12 }}>{f.note}</span>
						</>
					) : null}
				</div>
			)}
		</div>
	);
}

/** The side panel: the backend's sections, in its order. `onEditField(sectionId, label, value)` makes the understanding card's lines editable. */
export function Rail({ panel, onEditField }) {
	const [shown, setShown] = useState(false);
	const sections = panel && Array.isArray(panel.sections) ? panel.sections : [];
	if (!sections.length) return null;
	// The plan's own section (id 'plan', else the first with counters, as panel.ts markPlanChanged finds it) links to the
	// Calendar tab under its card (Christian, 2026-10-30).
	const byId = sections.findIndex((x) => x.id === 'plan');
	const planAt = byId >= 0 ? byId : sections.findIndex((x) => Array.isArray(x.stats) && x.stats.length > 0);
	return (
		<aside className="cp-rail" data-cp="rail">
			{sections.map((s, si) => {
				// Below other sections, the understanding card is folded to one line until she asks to see it (mock 2.1, 7.1).
				if (s.id === 'understanding' && si > 0 && !shown) {
					return (
						<div key={s.id} className="cp-card" data-cp="card">
							<div className="cp-field" data-cp="field" style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
								<span style={{ fontSize: 13, fontWeight: 600 }}>{s.title}</span>
								{s.badge && s.badge.text ? (
									<span className="cp-src" data-cp="src" style={{ marginLeft: 'auto' }}>{s.badge.text}</span>
								) : null}
								<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" style={{ fontSize: 12 }} onClick={() => setShown(true)}>
									{tr('show', 'Show')}
								</button>
							</div>
						</div>
					);
				}
				// A field with no words is nothing to show.
				const fields = (s.fields || []).filter((f) => (f.label || '').trim() || (f.value || '').trim() || f.state === 'loading');
				const stats = s.stats || [];
				// The short copy of the target, once there is a reading since the start ("Now", no worth line), links to
				// Results, where the chart and the rest live (mock 7.3c).
				const toResults =
					s.id === 'target' && fields.some((f) => /^now\b/i.test(String(f.label || ''))) && !fields.some((f) => /worth/i.test(String(f.label || '')));
				const list = s.list || [];
				// What just changed in the plan, while it is news: within the hour (mock 2.11, 4.5).
				const changed = s.changed && s.changed.text && Date.now() - (Date.parse(s.changed.at) || 0) < 60 * 60 * 1000 ? s.changed : null;
				const hasCard = fields.length || stats.length || s.next || changed || list.length || s.chart || s.say;
				return (
					<React.Fragment key={s.id || si}>
						<div className="cp-rail__title" data-cp="rail.title">
							{s.title}
							<Pill badge={s.badge} />
						</div>
						{s.sub ? <div className="cp-rail__sub" data-cp="rail.sub">{s.sub}</div> : null}
						{hasCard ? (
							<div className="cp-card" data-cp="card">
								{s.chart ? <TargetChart chart={s.chart} /> : null}
								{s.chart ? (
									<div className="cp-target__leg" data-cp="chart.legend">
										<span data-cp="legend"><i className="m" />{tr('legendMeasured', 'Clicks, measured')}</span>
										<span data-cp="legend"><i className="p" />{tr('projection', 'Projection')}</span>
										{(s.chart.measured || []).some((p) => typeof p.impressions === 'number') ? <span data-cp="legend"><i className="i" />{tr('legendImpressions', 'Impressions, right scale')}</span> : null}
										{(s.chart.measured || []).some((p) => p.early) ? <span data-cp="legend"><i className="e" />{tr('legendEarly', 'Early')}</span> : null}
									</div>
								) : null}
								{fields.map((f, fi) => (
									<Field
										key={fi}
										f={f}
										onSave={onEditField && s.id === 'understanding' && f.state !== 'loading' && f.state !== 'asking' ? (v) => onEditField(s.id, f.label, v) : null}
									/>
								))}
								{toResults ? (
									<div className="cp-field" data-cp="field">
										<a
											className="cp-btn cp-btn--link"
											data-cp="btn"
											data-cp-state="link"
											style={{ fontSize: '12.5px' }}
											href={`${(window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/'}admin.php?page=saiap&tab=results`}
										>
											{tr('seeEverythingResults', 'See everything in Results')}
										</a>
									</div>
								) : null}
								{s.say ? <div className="cp-target__say" data-cp="target.say">{inline(String(s.say), `say${si}`)}</div> : null}
								{stats.length ? (
									<div className={`cp-stats${stats.length === 4 ? ' cp-stats--4' : ''}`}>
										{stats.map((st, i) => (
											<div key={i} className="cp-stat" data-cp="stat">
												<div className="cp-stat__n" data-cp="stat.n">{st.n}</div>
												<div className="cp-stat__l" data-cp="stat.l">{st.label}</div>
											</div>
										))}
									</div>
								) : null}
								{changed ? (
									<div className="cp-next" data-cp="next">
										<div className="cp-next__label" data-cp="next.label">{tr('changedJustNow', 'Changed just now')}</div>
										{changed.text}
									</div>
								) : null}
								{s.next ? (
									<div className="cp-next" data-cp="next">
										<div className="cp-next__label" data-cp="next.label">{s.next.label}</div>
										{s.next.sub ? (
											<>
												<b>{s.next.text}</b>
												<br />
												<span style={{ color: 'var(--cp-muted)' }}>{s.next.sub}</span>
											</>
										) : (
											s.next.text
										)}
									</div>
								) : null}
								{list.length && list.some((r) => r.when) ? (
									// The compact "Next up" list (mock 7.1): plain words, the line under them, the date beside them.
									<ul className="cp-mini-list">
										{list.map((r, i) => (
											<li key={i} data-cp="list.row" data-cp-state={r.state || ''} className={r.state === 'wait' ? 'is-wait' : undefined}>
												<Ico name={r.kind === 'fix' ? 'wrench' : r.kind === 'post' ? 'clock' : r.state === 'done' ? 'check' : r.state === 'wait' ? 'clock' : 'info'} />
												<span>
													{r.text}
													{r.sub ? <small>{r.sub}</small> : null}
												</span>
												<span className="d">{r.when || ''}</span>
											</li>
										))}
									</ul>
								) : list.length ? (
									<ul className="cp-list">
										{list.map((r, i) => (
											<li key={i} data-cp="list.row" data-cp-state={r.state || ''}>
												{r.state === 'live' ? <span className="cp-spin" style={{ marginTop: 3 }} /> : <Ico name={r.state === 'done' ? 'check' : r.state === 'wait' ? 'clock' : 'info'} />}
												{r.sub ? (
													<span>
														<b>{r.text}</b>
														<small>{r.sub}</small>
													</span>
												) : (
													<span>{r.text}</span>
												)}
											</li>
										))}
									</ul>
								) : null}
							</div>
						) : null}
						{si === planAt ? (
							<a className="cp-rail__cal" data-cp="rail.cal" href={`${(window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/'}admin.php?page=saiap&tab=calendar`}>
								{tr('seeFullCalendar', 'See the full calendar')} &rarr;
							</a>
						) : null}
					</React.Fragment>
				);
			})}
		</aside>
	);
}

// ---------------------------------------------------------------------------
// The projection: the backend sends numbers, the words are written here
// ---------------------------------------------------------------------------

const MONTH_NAMES = trList('monthsLong', ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']);
const n0 = (v) => Math.round(Number(v) || 0).toLocaleString('en-US');

/**
 * The band from today's clicks to the target month, on a plain axis, after the site's measured clicks one and two
 * months back when the backend sends them (`history`, oldest first; mock 2.6). Nothing unmeasured is drawn.
 */
function ProjectionChart({ baseline, range, band, targetMonth, nowMonth, estimate, history, fromZero }) {
	const W = 720;
	const H = 160;
	const L = 46;
	const R = 64;
	const T = 14;
	const B = 30;
	// One gridline above the band's top, so its number never sits on the frame (mock 2.6, 2.7: 2,500 over 2,230 and 2,000).
	const ymax = Math.max(500, (Math.floor((band.high || 0) / 500) + 1) * 500);
	const span = Math.max(1, ((targetMonth - nowMonth) % 12 + 12) % 12);
	const months = [];
	for (let i = -2; i <= span; i++) months.push(MONTH_SHORT[(nowMonth + i + 24) % 12]);
	const xs = months.map((_, i) => L + (i * (W - L - R)) / (months.length - 1));
	const y = (v) => T + (H - T - B) * (1 - v / ymax);
	const today = xs[2];
	const end = xs[xs.length - 1];
	const col = estimate ? '#B45309' : '#4F46E5';
	const fill = estimate ? 'rgba(251,191,36,0.14)' : 'rgba(99,102,241,0.12)';
	const ticks = [];
	for (let v = 0; v <= ymax; v += 500) ticks.push(v);
	// The measured months before today, at their own month's tick (the last one sent is a month back).
	const sent = !estimate && Array.isArray(history) ? history.filter((h) => h && Number.isFinite(Number(h.clicks))).slice(-2) : [];
	const past = sent.map((h, i) => ({ x: xs[2 - sent.length + i], v: Number(h.clicks) }));
	return (
		<svg viewBox={`0 0 ${W} ${H}`} fontFamily="-apple-system, Segoe UI, Roboto, sans-serif">
			{ticks.map((v) => (
				<React.Fragment key={`t${v}`}>
					<line x1={L} x2={W - R + 8} y1={y(v)} y2={y(v)} stroke="#F1F2F4" />
					<text data-cp="chart.label" x={L - 8} y={y(v) + 4} textAnchor="end" fontSize="11" fill="#9CA3AF">{n0(v)}</text>
				</React.Fragment>
			))}
			{months.map((m, i) => (
				<text data-cp="chart.label" key={`m${i}`} x={xs[i]} y={H - 8} textAnchor="middle" fontSize="11" fill="#9CA3AF">{m}</text>
			))}
			<line x1={today} x2={today} y1={T} y2={H - B} stroke="#D1D5DB" strokeDasharray="3 3" />
			<text data-cp="chart.label" x={today + 6} y={T + 10} fontSize="11" fill="#6B7280">{tr('today', 'Today')}</text>
			{estimate && range ? (
				<>
					{/* Today's estimate is a range: drawn as one, with its label (mock 2.7). */}
					<rect x={today - 5} y={y(range.high)} width="10" height={y(range.low) - y(range.high)} rx="5" fill="rgba(251,191,36,0.25)" stroke="#F5C875" strokeDasharray="3 2" />
					<text data-cp="chart.label" x={today - 10} y={y(range.high) - 8} textAnchor="end" fontSize="11" fill="#B45309">{tr('estimatedToday', 'Estimated today')}</text>
				</>
			) : null}
			{past.length ? (
				<polyline points={[...past, { x: today, v: baseline }].map((h) => `${h.x},${y(h.v)}`).join(' ')} fill="none" stroke={col} strokeWidth="2.5" strokeLinejoin="round" />
			) : null}
			{past.map((h) => (
				<circle key={`h${h.x}`} cx={h.x} cy={y(h.v)} r="3.5" fill="#fff" stroke={col} strokeWidth="2" />
			))}
			<circle cx={today} cy={y(baseline)} r="3.5" fill="#fff" stroke={col} strokeWidth="2" />
			{!estimate && past.length ? (
				<text data-cp="chart.label" x={past[0].x + 6} y={y(past[0].v) - 12} textAnchor="start" fontSize="11" fill="#6B7280">Search Console</text>
			) : !estimate ? (
				<text data-cp="chart.label" x={today - 8} y={y(baseline) - 12} textAnchor="end" fontSize="11" fill="#6B7280">Search Console</text>
			) : fromZero ? (
				<text data-cp="chart.label" x={today - 8} y={y(baseline) - 12} textAnchor="end" fontSize="11" fill="#6B7280">{tr('notMeasuredFrom0', 'Not measured yet, from 0')}</text>
			) : null}
			<polygon points={`${today},${y(baseline)} ${end},${y(band.high)} ${end},${y(band.low)}`} fill={fill} />
			<polyline points={`${today},${y(baseline)} ${end},${y(band.high)}`} fill="none" stroke={col} strokeWidth="1.5" strokeDasharray="5 4" opacity=".75" />
			<polyline points={`${today},${y(baseline)} ${end},${y(band.low)}`} fill="none" stroke={col} strokeWidth="1.5" strokeDasharray="5 4" opacity=".75" />
			<text data-cp="chart.label" x={end + 8} y={y(band.high) + 4} fontSize="12" fontWeight="600" fill={col}>{n0(band.high)}</text>
			<text data-cp="chart.label" x={end + 8} y={y(band.low) + 4} fontSize="12" fontWeight="600" fill={col}>{n0(band.low)}</text>
			<text data-cp="chart.label" x={(today + end) / 2} y={y(((band.low + band.high) / 2 + baseline) / 2) - 18} textAnchor="middle" fontSize="11" fill={col}>
				{estimate ? tr('estimateIfWorks', 'Estimate, if the plan works') : tr('projectionIfWorks', 'Projection, if the plan works')}
			</text>
		</svg>
	);
}

/** "2", "2.5", "0.4": a rate per 100, so a small rate is never "about 0 in 100" (the backend's projection.ts ratePer100). */
export function ratePer100(rate) {
	const p = (Number(rate) || 0) * 100;
	return String(p >= 10 ? Math.round(p) : p >= 0.1 ? Math.round(p * 10) / 10 : Math.max(Math.round(p * 100) / 100, 0.01));
}

/** "$580 to $1,340", or "$2,500" when both ends are the same. */
export function dollarRange(r) {
	if (Number(r.low) === 0) return tr('dollarsUpTo', 'up to $%s', n0(r.high));
	return Number(r.low) === Number(r.high) ? `$${n0(r.low)}` : tr('dollarsRange', '$%1$s to $%2$s', n0(r.low), n0(r.high));
}

/** The published sources a line names, for linkNames. */
export function sourceLinks(w) {
	return w ? [w.rate && w.rate.link, w.sale && w.sale.link].filter(Boolean) : [];
}

/**
 * Where a rate came from, as words only: researched by name ("worked out from ..."), "my assumption" only when it is.
 * Without `words` (a shop, or a backend from before the research pass) it reads the rate's own source. `comma`: a
 * researched source, which the sentence follows with a comma; the others sit in brackets. The punctuation is the
 * sentence's own (WorthBlock), so a translation places it.
 */
export function rateSource(rate, w, estimate) {
	const kind = w && w.rate ? w.rate.kind : rate && rate.source === 'assumption' ? 'assumption' : 'yours';
	if (kind === 'researched' || kind === 'worked_out') return { comma: true, words: w.rate.from };
	if (kind === 'yours') return { comma: false, words: w && w.rate ? w.rate.from : rate && rate.source === 'customer' ? tr('youToldMe', 'you told me') : tr('fromYourOrders', 'from your own orders') };
	const promise = (!w || w.shop) && !estimate && !!(window.saiapAdmin && window.saiapAdmin.ordersPromise);
	return { comma: false, words: promise ? tr('myAssumptionOrders', 'my assumption until your own orders show it') : tr('myAssumption', 'my assumption') };
}

/** The projection card (or, when the plan changed, the short "Projection updated" one). */
/**
 * What the projection could mean in customers and money (mock 2.6, 2.7): only while the plan card is the last thing
 * said, with the go-ahead under it. Numbers from the entry's `dollars`, the assumptions from the panel's
 * `customer_value` (which of them the customer told me, and which I assumed).
 */
export function WorthBlock({ d, cv, words, month, estimate }) {
	const w = words || null;
	const noun = w ? w.noun : tr('worthNoun', 'customer');
	const nouns = w ? w.nouns : tr('worthNouns', 'customers');
	const c = d.customers || {};
	const first = d.first_orders || {};
	const life = d.lifetime || {};
	const opc = cv && cv.orders_per_customer ? cv.orders_per_customer.value : null;
	const opcSource = cv && cv.orders_per_customer ? cv.orders_per_customer.source : '';
	const told = opcSource === 'customer' ? tr('youToldMe', 'you told me') : w && opcSource === 'assumption' ? tr('myAssumption', 'my assumption') : '';
	const badge = estimate ? { text: tr('estimate', 'Estimate'), tone: 'est' } : { text: tr('projection', 'Projection'), tone: 'proj' };
	const none = !(Number(c.high) >= 1);
	// The count picks the sentence's form in the site's language (trPlural). The two nouns come in English from
	// ClearPost's server ("patient", "patients"), so the English rule picks between them (trPlural with no key).
	const low = Math.round(Number(c.low) || 0);
	const high = Math.round(Number(c.high) || 0);
	const nounFor = (n) => trPlural(null, n, noun, nouns);
	const who = none
		? tr('worthUnderOne', 'Under 1 new %s', noun)
		: low === 0
			? trPlural('worthUpToN', high, 'Up to %1$s new %2$s', 'Up to %1$s new %2$s', n0(high), nounFor(high))
			: low === high
				? trPlural('worthNewN', low, '%1$s new %2$s', '%1$s new %2$s', n0(low), nounFor(low))
				: trPlural('worthNewRangeN', high, '%1$s to %2$s new %3$s', '%1$s to %2$s new %3$s', n0(low), n0(high), nounFor(high));
	// The first orders, then (a sale counted once has no "come back for" to add) what they come back for: one sentence.
	const firstMoney = w ? w.first_money : tr('worthFirstOrders', 'in first orders');
	const comeBack = w ? w.come_back : tr('worthComeBack', 'counting the orders they come back for');
	const about = Number(first.low) !== 0;
	const money = w && !w.repeat
		? about
			? tr('worthMoneyAbout', 'about %1$s a month %2$s', dollarRange(first), firstMoney)
			: tr('worthMoney', '%1$s a month %2$s', dollarRange(first), firstMoney)
		: about
			? tr('worthMoneyAboutAgain', 'about %1$s a month %2$s, or %3$s a month %4$s', dollarRange(first), firstMoney, dollarRange(life), comeBack)
			: tr('worthMoneyAgain', '%1$s a month %2$s, or %3$s a month %4$s', dollarRange(first), firstMoney, dollarRange(life), comeBack);
	const orderValue = cv && cv.average_order ? cv.average_order.value : null;
	const each = w ? w.each : tr('worthEach', 'an order');
	const saleSource = cv && cv.average_order ? cv.average_order.source : '';
	const saleFrom = w && w.sale && saleSource !== 'woocommerce' ? w.sale.from : '';
	// How the money is worked out, one whole sentence per shape: the rate's source after a comma (researched) or in
	// brackets, with or without the order's value, with or without the orders a customer comes back for. Every comma and
	// bracket is in a translated string; the placeholders hold words.
	const repeatWords = w && w.repeat ? w.repeat : tr('worthOrdersPer', 'about %s orders per customer', opc);
	const howWords = () => {
		const rate = ratePer100(cv.buy_rate.value);
		const buy = w ? w.buy : tr('worthBuy', 'buy');
		const src = rateSource(cv.buy_rate, w, estimate);
		// The order's value: "about" when it is my assumption, and where it came from in brackets when the backend says.
		const aboutPrice = saleSource === 'assumption' && w;
		const price = !orderValue
			? ''
			: saleFrom
				? aboutPrice
					? tr('worthPriceAboutFrom', 'about $%1$s %2$s (%3$s)', n0(orderValue), each, saleFrom)
					: tr('worthPriceFrom', '$%1$s %2$s (%3$s)', n0(orderValue), each, saleFrom)
				: aboutPrice
					? tr('worthPriceAbout', 'about $%1$s %2$s', n0(orderValue), each)
					: tr('worthPrice', '$%1$s %2$s', n0(orderValue), each);
		const repeat = !(opc > 1) ? '' : told ? tr('worthRepeatTold', '%1$s (%2$s)', repeatWords, told) : repeatWords;
		if (src.comma) {
			if (price && repeat) return tr('worthHowCommaAtAnd', 'If about %1$s in 100 visitors from Google %2$s, %3$s, at %4$s and %5$s.', rate, buy, src.words, price, repeat);
			if (price) return tr('worthHowCommaAt', 'If about %1$s in 100 visitors from Google %2$s, %3$s, at %4$s.', rate, buy, src.words, price);
			if (repeat) return tr('worthHowCommaAnd', 'If about %1$s in 100 visitors from Google %2$s, %3$s and %4$s.', rate, buy, src.words, repeat);
			return tr('worthHowComma', 'If about %1$s in 100 visitors from Google %2$s, %3$s.', rate, buy, src.words);
		}
		if (price && repeat) return tr('worthHowBracketAtAnd', 'If about %1$s in 100 visitors from Google %2$s (%3$s), at %4$s and %5$s.', rate, buy, src.words, price, repeat);
		if (price) return tr('worthHowBracketAt', 'If about %1$s in 100 visitors from Google %2$s (%3$s), at %4$s.', rate, buy, src.words, price);
		if (repeat) return tr('worthHowBracketAnd', 'If about %1$s in 100 visitors from Google %2$s (%3$s) and %4$s.', rate, buy, src.words, repeat);
		return tr('worthHowBracket', 'If about %1$s in 100 visitors from Google %2$s (%3$s).', rate, buy, src.words);
	};
	const how = cv && cv.buy_rate ? `${howWords()}${estimate ? ` ${tr('worthRough', 'Built on the visit estimate above, so it is just as rough.')}` : ''}` : '';
	return (
		<div className="cp-proj__worth" style={{ margin: '6px 18px 10px', padding: '10px 14px', border: '1px solid var(--cp-border-subtle)', borderRadius: 10, background: 'var(--cp-surface-2)' }}>
			<div className="cp-proj__k" data-cp="proj.k">{`${tr('worthFor', 'What that could mean for %s', w ? w.place : tr('worthYourShop', 'your shop'))} `}<Pill badge={badge} /></div>
			<div style={{ fontSize: 16, fontWeight: 600, color: estimate ? 'var(--cp-warning-text)' : 'var(--cp-indigo-600)', marginTop: 3 }}>
				{tr('worthByMonth', '%1$s a month by %2$s', who, month)}
			</div>
			{none ? null : (
				<div style={{ fontSize: 13, color: 'var(--cp-text-2)', marginTop: 1 }}>
					{money}
				</div>
			)}
			{how ? (
				<div style={{ fontSize: 12, color: 'var(--cp-muted)', marginTop: 5, lineHeight: 1.5 }}>
					{linkNames(how, sourceLinks(w), 'worth')}
				</div>
			) : null}
		</div>
	);
}

export function ProjectionEntry({ e, at, wait, actions, customerValue, valueWords }) {
	// The card's foot: its buttons while it waits here, or a line saying where things stand.
	const foot = actions ? (
		<div className="cp-proj__actions">{actions}</div>
	) : wait ? (
		<div className="cp-proj__actions"><span className="cp-proj__wait" data-cp="proj.wait">{wait}</span></div>
	) : null;
	const p = e.projection || {};
	const band = p.band || { low: 0, high: 0 };
	const estimate = e.basis === 'estimate';
	// No Search Console and no outside estimate (N11): today is not measured, so the band starts from 0 and is only what
	// the plan's keywords' search volumes could add. Never "about 0 clicks today": that would be a number about her site.
	const fromZero = estimate && e.estimate_from === 'volumes';
	const tm = String(e.target_date || '').split('-');
	const targetMonth = tm.length === 3 ? parseInt(tm[1], 10) - 1 : new Date().getMonth();
	const nowMonth = new Date(at || Date.now()).getMonth();
	const month = MONTH_NAMES[targetMonth];
	const badge = estimate ? { text: tr('estimate', 'Estimate'), tone: 'est' } : { text: tr('projection', 'Projection'), tone: 'proj' };
	const src = fromZero
		? tr('srcVolumes', "Source: search volumes of your plan's keywords")
		: estimate
			? tr('srcEstimates', 'Source: search volume estimates and public rankings')
			: tr('srcYourData', 'Your data: Search Console');
	const range = `${n0(band.low)} to ${n0(band.high)}`;
	if (e.was) {
		return (
			<div className="cp-proj cp-proj--mini" data-cp="proj" data-cp-state="mini">
				<div className="cp-proj__head">
					<h5 data-cp="proj.title">{tr('projUpdated', 'Projection updated')}</h5>
					<Pill badge={badge} />
					<span className="cp-src" data-cp="src">{src}</span>
				</div>
				<div className="cp-proj__nums">
					<div className="cp-proj__num">
						<div className="cp-proj__k" data-cp="proj.k">{tr('endOfMonth', 'End of %s, if the plan works', month)}</div>
						<div className={`cp-proj__v${estimate ? ' cp-proj__v--est' : ' cp-proj__v--range'}`} data-cp="proj.v" data-cp-state={estimate ? 'est' : ''}>
							{range} <small>{tr('clicksAMonth', 'clicks a month')}</small>
						</div>
					</div>
					<div className="cp-proj__num">
						<div className="cp-proj__k" data-cp="proj.k">{tr('beforeThisChange', 'Before this change')}</div>
						<div className="cp-proj__v cp-proj__v--was" data-cp="proj.v" data-cp-state="was">{`${n0(e.was.low)} to ${n0(e.was.high)}`}</div>
					</div>
				</div>
				{foot}
			</div>
		);
	}
	const fixGain = p.fixes_gain || {};
	const postGain = p.posts_gain || {};
	const nextMonth = MONTH_NAMES[(nowMonth + 1) % 12];
	return (
		<div className="cp-proj" data-cp="proj">
			<div className="cp-proj__head">
				<h5 data-cp="proj.title">{tr('projTitle', 'If this plan works: clicks from Google, per month')}</h5>
				<Pill badge={badge} />
				<span className="cp-src" data-cp="src">{src}</span>
			</div>
			<div className="cp-proj__nums">
				<div className="cp-proj__num">
					<div className="cp-proj__k" data-cp="proj.k">
						{estimate ? tr('today', 'Today') : tr('todayLast28', 'Today, last 28 days')}{' '}
						{estimate ? <Pill badge={badge} /> : <span className="cp-src" data-cp="src">Search Console</span>}
					</div>
					{fromZero ? (
						<div className="cp-proj__v cp-proj__v--est" data-cp="proj.v" data-cp-state="est">
							{tr('notMeasuredYet', 'Not measured yet')} <small>{tr('startFrom0', 'so I start from 0')}</small>
						</div>
					) : (
					<div className={`cp-proj__v${estimate ? ' cp-proj__v--est' : ''}`} data-cp="proj.v" data-cp-state={estimate ? 'est' : ''}>
						{estimate ? tr('aboutN', 'about %s', n0(p.baseline_clicks)) : n0(p.baseline_clicks)}{' '}
						<small>{estimate && p.baseline_range ? tr('clicksLikely', 'clicks, likely %1$s to %2$s', n0(p.baseline_range.low), n0(p.baseline_range.high)) : tr('clicks', 'clicks')}</small>
					</div>
					)}
				</div>
				<div className="cp-proj__num">
					<div className="cp-proj__k" data-cp="proj.k">
						{tr('endOfMonth', 'End of %s, if the plan works', month)} <Pill badge={badge} />
					</div>
					<div className={`cp-proj__v${estimate ? ' cp-proj__v--est' : ' cp-proj__v--range'}`} data-cp="proj.v" data-cp-state={estimate ? 'est' : ''}>
						{range} <small>{tr('clicksAMonth', 'clicks a month')}</small>
					</div>
				</div>
			</div>
			<div className="cp-proj__chart">
				<ProjectionChart baseline={p.baseline_clicks || 0} range={estimate ? p.baseline_range : null} band={band} targetMonth={targetMonth} nowMonth={nowMonth} estimate={estimate} history={e.history} fromZero={fromZero} />
			</div>
			{estimate ? (
				// Built without Search Console: say how rough it is, and offer the connection that replaces it (mock 2.7).
				<div className="cp-proj__banner" data-cp="proj.banner">
					<Ico name="info" />
					<span>
						{fromZero
							? tr('bannerZero', "I haven't measured your traffic yet, so this starts from 0 and estimates only what the plan's posts could add, from how often people search their keywords. Connect Search Console and I'll replace it with your real numbers.")
							: tr('bannerEstimate', "These are outside estimates and can be off by a third either way. Connect Search Console and I'll replace every number here with your real ones.")}
					</span>
					{config.gscConnectUrl ? (
						<a className="cp-btn" data-cp="btn" href={config.gscConnectUrl}>
							{tr('connect30', 'Connect, 30 seconds')}
						</a>
					) : null}
				</div>
			) : null}
			{actions && e.dollars ? (
				<>
					<WorthBlock d={e.dollars} cv={customerValue || e.customer_value} words={valueWords || e.value_words} month={month} estimate={estimate} />
					<div className="cp-proj__why" data-cp="proj.why" style={{ paddingBottom: 6 }}>
						<b>{tr('whyMonth', 'Why %s?', month)}</b>
						{' '}
						{tr('firstMonthPlan', "This is your first month's plan. The target is where it takes you by %s, because pages take two to four months to climb.", month)}
					</div>
				</>
			) : null}
			{fromZero ? (
				<div className="cp-proj__why" data-cp="proj.why">
					<b>{tr('howIGotThis', 'How I got this.')}</b>
					{` ${p.fix_count
						? tr('howZeroFixes', "Your traffic isn't measured yet, so I start from 0. If your %1$s pages on page two move up to positions 5 to 9 and about 3 in 10 new posts reach page one by %2$s, their share of the monthly searches for the keywords they target comes to roughly %3$s to %4$s clicks a month. That's an estimate from search volumes, not a measurement of your site. New posts usually take 2 to 4 months to rank, so %5$s will look flat.", p.fix_count, month, n0(band.low), n0(band.high), nextMonth)
						: tr('howZero', "Your traffic isn't measured yet, so I start from 0. If about 3 in 10 new posts reach page one by %1$s, their share of the monthly searches for the keywords they target comes to roughly %2$s to %3$s clicks a month. That's an estimate from search volumes, not a measurement of your site. New posts usually take 2 to 4 months to rank, so %4$s will look flat.", month, n0(band.low), n0(band.high), nextMonth)}`}
				</div>
			) : estimate && p.added ? (
				<div className="cp-proj__why" data-cp="proj.why">
					<b>{tr('howIGotThis', 'How I got this.')}</b>
					{` ${tr('howEstimate', 'Public ranking data suggests %1$s of your pages sit on page two. If they move up to positions 5 to 9 and about 3 in 10 new posts reach page one, you gain roughly %2$s to %3$s clicks a month by %4$s.', p.fix_count, n0(p.added.low), n0(p.added.high), month)}`}
				</div>
			) : (
			<div className="cp-proj__why" data-cp="proj.why">
				<b>{tr('howIGotThis', 'How I got this.')}</b>
				{` ${tr('howMeasured', "Your %1$s pages on page two move up to positions 5 to 9 (+%2$s to +%3$s clicks), and about 3 in 10 new posts reach page one by %4$s (+%5$s to +%6$s). New posts usually take 2 to 4 months to rank, so %7$s will look flat. That's normal, and I'll tell you when it's happening.", p.fix_count, n0(fixGain.low), n0(fixGain.high), month, n0(postGain.low), n0(postGain.high), nextMonth)}`}
			</div>
			)}
			{foot}
		</div>
	);
}

/** The agent writing its answer: three dots in its own message slot (the drawer and the chat). */
export function Typing() {
	return (
		<div className="cp-msg" data-cp="msg" data-cp-state="typing">
			<span className="cp-msg__gut"><Mark small /></span>
			<div className="cp-msg__body">
				<span className="cp-typing" role="status" aria-label={tr('clearpostWriting', 'ClearPost is writing')}>
					<i />
					<i />
					<i />
				</span>
			</div>
		</div>
	);
}
