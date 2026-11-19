/**
 * Trial Setup Stream: live narration view for automated setup.
 *
 * Replaces the static "Analyzing your content..." spinner with an SSE-driven
 * stream of the strategy session's thinking, tool calls, and the final
 * confirmation gate.
 *
 * Part of FEAT-ChatDrivenSetup.
 */

import { nextMondayLabel, savedTargetLine } from './saved-target';
import React, { useState, useRef, useEffect, useCallback, useMemo } from 'react';
import {
	Typing,
	AgentHead,
	Composer,
	Msg,
	Phase,
	Event,
	Work,
	WorkRow,
	You,
	AskDone,
	Ico,
	AgentEntry,
	Rail,
	Pill,
	ProjectionEntry,
	clockTime,
	dayTime,
	fmtWeekday,
	shortDayTime,
	dayLabel,
	dayKey,
	minSec,
	countdown,
	marked,
	SignalChart,
	linkNames,
	setTrackedSearches,
	safeHref,
	isSubscribedLine,
	queuedChangeNote,
	panelWaiting,
	Boundary,
	mount,
	linkedActionId,
	tr,
	trPlural,
	markedLine,
} from './agent-ui';
import { openItem, openItemFromUrl } from './item-drawer';

const config = window.saiapSetupStream || {};
const { i18n = {} } = config;

// A calm card's "What's safe" says in bold whether anything on her site changed: its first sentence (mock T401).
function calmWords(label, text, refs) {
	const m = /^what[’']s safe$/i.test(String(label || '').trim()) && typeof text === 'string' ? /^(.+?[.!?])(\s+[\s\S]*)?$/.exec(text) : null;
	if (m) {
		return (
			<>
				<b>{m[1]}</b>
				{m[2] || ''}
			</>
		);
	}
	// A planned post or a change the line names opens its drawer, as in the agent's words (mock 8.3's "What waits").
	const items = (refs || []).filter((r) => r && (r.calendar_item_id || r.action_id));
	return items.length && typeof text === 'string' ? marked(text, [], items, openRef, `calm-${String(label || '')}`) : text;
}

// The side panel on a phone is its chip; two or more share one row (mock 7.6).
function RailChips({ chips }) {
	const row = chips.map((c, i) => (
		<div key={i} className="wpm-rail-chip" data-cp="rail.chip">{c}</div>
	));
	return chips.length > 1 ? <div className="cp-rail-chips">{row}</div> : row;
}

/** Humanized label for each tool name in the strategy session. */
const TOOL_LABELS = {
	list_posts: { label: tr('toolListPosts', 'Reading through your posts') },
	search_posts: { label: tr('toolSearchPosts', 'Searching your existing posts') },
	get_post_content: { label: tr('toolPostContent', 'Studying a post in detail') },
	get_keywords: { label: tr('toolKeywords', 'Sorting keyword candidates') },
	get_gsc_performance: { label: tr('toolGsc', 'Pulling your Search Console data') },
	submit_context_and_seeds: { label: tr('toolSeeds', 'Locking in topics and seed keywords') },
	submit_calendar: { label: tr('toolCalendar', 'Building your 30-day calendar') },
	submit_post: { label: tr('toolPost', 'Finalizing your post') },
	web_search: { label: tr('toolWeb', 'Researching the web') },
	ask_user_question: { label: tr('toolAsk', 'Checking in with you') },
};

function labelForTool(toolName) {
	if (TOOL_LABELS[toolName]) return TOOL_LABELS[toolName];
	// A tool this build does not know yet: its name in words, never snake_case.
	const words = String(toolName || '').replace(/_/g, ' ').trim();
	return { label: words ? words.charAt(0).toUpperCase() + words.slice(1) : tr('statusWorking', 'Working') };
}

/**
 * One read out at a time. A call while one is out runs it once more when that one returns, so the last call still
 * sees what is newest and a burst of calls costs at most two requests. A page opened during setup replays its
 * history, and every answered question in it asked for a thread and panel read: about 20 admin-ajax requests in one
 * second, which a small WordPress host serves seconds late (round 39: 3.5a's version 2 card waited behind them).
 */
function oneAtATime(read) {
	let out = false;
	let again = false;
	const run = () => {
		if (out) {
			again = true;
			return;
		}
		out = true;
		Promise.resolve()
			.then(read)
			.catch(() => {})
			.then(() => {
				out = false;
				if (again) {
					again = false;
					run();
				}
			});
	};
	return run;
}

/**
 * Fetch a short-lived stream token from the WP AJAX proxy.
 */
let tokenOut = null;
function fetchStreamToken(saved) {
	// A token asked for while one is on its way is that one: the history's replayed questions each asked for their own.
	if (!saved && tokenOut) return tokenOut;
	const p = fetchStreamTokenNow(saved);
	if (!saved) tokenOut = p.finally(() => { tokenOut = null; });
	return saved ? p : tokenOut;
}
function fetchStreamTokenNow(saved) {
	const body = new FormData();
	body.append('action', 'saiap_setup_stream_token');
	body.append('nonce', config.nonce);
	// The Dashboard chat: with no token, the setup session saved in WordPress (agent-saved-copy.php).
	if (saved) body.append('saved', '1');

	return fetch(config.ajaxurl, { method: 'POST', body })
		.then((r) => r.json())
		.then((res) => {
			if (saved && res && res.success && res.data && res.data.saved && Array.isArray(res.data.events)) return res.data;
			if (!res || !res.success || !res.data || !res.data.token) {
				throw new Error((res && res.data && res.data.message) || 'Token request failed');
			}
			return res.data;
		});
}

/**
 * Submit the user's confirmation-gate answer via the WP AJAX proxy.
 */
function submitAnswer(token, answer) {
	const body = new FormData();
	body.append('action', 'saiap_setup_stream_answer');
	body.append('nonce', config.nonce);
	body.append('token', token);
	body.append('answer', answer);
	return fetch(config.ajaxurl, { method: 'POST', body })
		.then((r) => r.json())
		.then((res) => {
			if (!res || !res.success) {
				throw new Error((res && res.data && res.data.message) || tr('answerSubmitFailed', 'Answer submit failed'));
			}
			return res.data;
		});
}

/**
 * Round 22 (#104 POST /api/trial/setup/typing): while she types into a setup question's Something else box, its
 * timer holds. `typing` true takes or renews a 60-second hold; false lets the timer run again with what it had left.
 */
function submitTyping(token, toolUseId, typing) {
	const body = new FormData();
	body.append('action', 'saiap_setup_stream_typing');
	body.append('nonce', config.nonce);
	body.append('token', token);
	body.append('tool_use_id', toolUseId);
	body.append('typing', typing ? '1' : '0');
	return fetch(config.ajaxurl, { method: 'POST', body })
		.then((r) => r.json())
		.then((res) => (res && res.success ? res.data : null))
		.catch(() => null);
}

/** The calendar under the chat reads the plan again (dashboard.js), after the conversation changed it. */
function reloadCalendar() {
	if (typeof window.saiapReloadCalendar === 'function') window.saiapReloadCalendar();
}

/**
 * Reducer-style normalized model of the narration feed.
 * - turns: [{ turn, iterations, complete }]
 * - items: flat list of rendered items for the history panel in order
 *   types: 'turn_marker' | 'tool' | 'question' | 'answer' | 'terminal' | 'error'
 *   each item carries `seq` (parsed from event id) so a `supersede` event can
 *   discard items whose seq is >= the supersede threshold.
 * - currentText: text currently streaming (ephemeral, not in items)
 * - pendingQuestion: current ask_user_question payload (or null), with `seq`
 *   so `supersede` can drop a stale gate from a failed attempt.
 */
export function initialModel() {
	return {
		turns: [],
		items: [],
		currentText: '',
		currentTurn: null,
		currentIteration: null,
		pendingQuestion: null,
		terminal: null, // { kind: 'complete' | 'error', data }
		lastEventId: null,
		// When the newest backend event happened (its own `ts`, never later
		// than now). A stall is measured from here once the run has started.
		lastEventAt: null,
	};
}

function parseSeq(eventId) {
	if (typeof eventId !== 'string') return 0;
	const n = parseInt(eventId.split(':')[1] || '0', 10);
	return Number.isFinite(n) ? n : 0;
}

/**
 * Once the session is over, nothing is still running. A tool that never got
 * its result is shown as stopped: not a spinner (it will never finish) and not
 * a green check (it did not finish).
 */
function stopRunningTools(items) {
	return items.map((item) =>
		item.type === 'tool' && item.status === 'running' ? { ...item, status: 'stopped' } : item
	);
}

/** Epoch ms from a number or a date string, or null. */
function toEpochMs(value) {
	if (typeof value === 'number' && Number.isFinite(value)) return value;
	if (typeof value === 'string') {
		const ms = Date.parse(value);
		if (!Number.isNaN(ms)) return ms;
	}
	return null;
}

function reduce(model, event) {
	const next = { ...model };
	if (event.id) {
		next.lastEventId = event.id;
		const at = toEpochMs(event.ts);
		next.lastEventAt = at === null ? Date.now() : Math.min(at, Date.now());
	}
	const seq = parseSeq(event.id);

	switch (event.type) {
		case 'turn_start': {
			// SSE reconnects replay events. Dedupe the turn marker so the step
			// header never renders twice (and React never sees duplicate keys).
			const turnNum = event.data.turn;
			const alreadyHasMarker = model.items.some(
				(it) => it.type === 'turn_marker' && it.turn === turnNum
			);
			next.turns = alreadyHasMarker
				? model.turns
				: [...model.turns, { turn: turnNum, complete: false, seq }];
			next.currentTurn = turnNum;
			next.currentIteration = 1;
			next.currentText = '';
			next.items = alreadyHasMarker
				? model.items
				: [
					...model.items,
					{ key: `turn-start-${event.id}`, seq, type: 'turn_marker', turn: turnNum },
				];
			return next;
		}

		case 'thinking_delta': {
			next.currentText = (model.currentText || '') + (event.data.delta || '');
			next.currentIteration = event.data.iteration || next.currentIteration;
			return next;
		}

		case 'assistant_text': {
			// Authoritative, persisted copy of a completed text block (newer
			// backends). Replaces the locally accumulated thinking_delta text, so
			// live and replayed sessions render the same paragraph once.
			const text = event.data.text || '';
			if (!text.trim()) return next;
			const dupe = model.items.some(
				(it) => it.type === 'assistant_text' && it.text === text
			);
			next.currentText = '';
			if (dupe) return next;
			next.items = [
				...model.items,
				{ key: `text-${event.id}`, seq, type: 'assistant_text', text, keywords: event.data.keywords, diff: event.data.diff || null },
			];
			return next;
		}

		case 'tool_call': {
			// Commit any in-flight streamed text as an assistant bubble before
			// the tool card so the transcript reads chronologically. A backend
			// that sends `assistant_text` has already committed it, so skip the
			// copy or the same paragraph renders twice.
			const committedItems = [...model.items];
			if (model.currentText && model.currentText.trim()) {
				const alreadyCommitted = committedItems.some(
					(it) => it.type === 'assistant_text' && it.text === model.currentText
				);
				if (!alreadyCommitted) {
					committedItems.push({
						key: `text-${event.id}-pre`,
						seq,
						type: 'assistant_text',
						text: model.currentText,
					});
				}
			}
			const newKey = `tool-${event.data.tool_use_id || event.id}`;
			// A later call with the same id updates the running row ("Now: ..." under it, round 4b `sub`).
			if (event.data.tool_use_id && committedItems.some((it) => it.key === newKey)) {
				next.items = committedItems.map((it) =>
					it.key === newKey ? { ...it, sub: event.data.sub || '', label: event.data.label || it.label, meta: event.data.meta || it.meta } : it
				);
				return next;
			}
			// Each call is its own row in the model. Repeated calls to the same
			// tool fold into one row with a count ("Sorting keyword candidates
			// x6") when the thread is drawn (buildThread), once their results and
			// the backend's own words for them are known: a call the backend
			// labels ("Read 14 pages") stays its own row.
			committedItems.push({
				key: newKey,
				seq,
				type: 'tool',
				toolName: event.data.tool_name,
				input: event.data.input,
				status: 'running',
				count: 1,
				phase: event.data.phase,
				label: event.data.label || '',
				meta: event.data.meta || '',
				sub: event.data.sub || '',
				// The site turned our outside read away, and setup reads it through WordPress instead (#104 round 27, mock 1.8b).
				detour: event.data.detour === true,
			});
			next.items = committedItems;
			next.currentText = '';
			return next;
		}

		case 'tool_result': {
			// Rows this one replaces are gone from the chat (mock 2.2, 2.10: research folds into one line).
			const folds = Array.isArray(event.data.folds) ? event.data.folds.map((id) => `tool-${id}`) : [];
			next.items = model.items.filter((item) => !(item.type === 'tool' && folds.includes(item.key))).map((item) => {
				if (
					item.type === 'tool' &&
					item.key === `tool-${event.data.tool_use_id}`
				) {
					return {
						...item,
						status: 'complete',
						result: event.data.result,
						label: event.data.label || item.label,
						meta: event.data.meta || '',
						more: event.data.more || item.more || null,
						detour: item.detour || event.data.detour === true,
					};
				}
				return item;
			});
			return next;
		}

		case 'ask_user_question': {
			// The same question with the same context is one question, even if a
			// replay hands it a new id. A revision round changes the context.
			let sameAt = -1;
			model.items.forEach((it, k) => {
				if (it.type === 'question' && it.question === event.data.question && it.context === event.data.context) sameAt = k;
			});
			if (sameAt >= 0) {
				// Folded into the first, the re-ask's id stays with it, so the answer that carries that id finds it.
				const id = event.data.tool_use_id;
				const same = model.items[sameAt];
				if (id && id !== same.toolUseId && !(same.aliasIds || []).includes(id)) {
					next.items = model.items.map((it, k) => (k === sameAt ? { ...it, aliasIds: [...(it.aliasIds || []), id] } : it));
				}
				return next;
			}
			next.pendingQuestion = {
				seq,
				toolUseId: event.data.tool_use_id || null,
				question: event.data.question,
				context: event.data.context,
				options: event.data.options,
				// Read when the backend sends them: the question's number in its
				// set, a hint per option, and its own wait before going ahead.
				step: event.data.step,
				stepOf: event.data.step_total,
				hints: event.data.hints,
				pick: typeof event.data.pick === 'number' ? event.data.pick : null,
				// What the timer goes with when that is not the pick: an index,
				// or null for nothing. Absent (undefined): the same as the pick.
				timeoutPick: event.data.timeout_pick,
				// With no pick: the option her Skip presses.
				skipTo: typeof event.data.skip_to === 'number' ? event.data.skip_to : null,
				// The agent's own line under the options ({key}, {time}), when it wrote one.
				timeoutNote: typeof event.data.timeout_note === 'string' ? event.data.timeout_note : '',
				timeoutMs: event.data.timeout_ms,
				// Server timestamp for when the gate opened (the event's own `ts`
				// if there is no `asked_at`). Replayed on reconnect, so the
				// deadline shown on the card stays the backend's deadline.
				askedAt: toEpochMs(event.data.asked_at) ?? toEpochMs(event.ts),
				answered: false,
			};
			// Commit the paragraph that led up to the question first, so it stays
			// above the question and its answer instead of trailing after them.
			const text = model.currentText || '';
			const textDone =
				!text.trim() ||
				model.items.some((it) => it.type === 'assistant_text' && it.text === text);
			next.currentText = '';
			// Also drop a marker in the history so it's visible on scrollback.
			next.items = [
				...model.items,
				...(textDone ? [] : [{ key: `text-${event.id}-pre`, seq, type: 'assistant_text', text }]),
				{
					key: `question-${event.id}`,
					seq,
					type: 'question',
					question: event.data.question,
					context: event.data.context,
					step: event.data.step,
					stepOf: event.data.step_total,
					timeoutMs: event.data.timeout_ms,
					// For the Change link once it is answered.
					options: event.data.options,
					hints: event.data.hints,
					toolUseId: event.data.tool_use_id || null,
				},
			];
			return next;
		}

		// The question's timer held while she typed, and ran again with what it had left (#104 questionTimer.ts).
		case 'question_timer_paused':
		case 'question_timer_resumed': {
			const pq = next.pendingQuestion;
			if (!pq || pq.answered || (pq.toolUseId && event.data.tool_use_id && pq.toolUseId !== event.data.tool_use_id)) return next;
			const paused = event.type === 'question_timer_paused';
			next.pendingQuestion = {
				...pq,
				timerPaused: paused,
				resumedDeadline: paused ? null : (toEpochMs(event.ts) || Date.now()) + (Number(event.data.remaining_ms) || 0),
			};
			return next;
		}

		// A question that waits for her (no timer, no pick) and was not answered while setup could wait: setup
		// carries on, nothing was chosen, and the card closes (#104 question_released). Setup's Off limits
		// question goes on waiting in her chat (Christian, 2026-10-26).
		case 'question_released': {
			const pq = next.pendingQuestion;
			if (pq && !pq.answered && (!pq.toolUseId || !event.data || !event.data.tool_use_id || pq.toolUseId === event.data.tool_use_id)) {
				next.pendingQuestion = null;
			}
			return next;
		}

		case 'question_answered': {
			next.pendingQuestion = next.pendingQuestion
				? { ...next.pendingQuestion, answered: true, answer: event.data.answer }
				: null;
			next.items = [
				...model.items,
				{
					key: `answer-${event.id}`,
					seq,
					type: 'answer',
					answer: event.data.answer,
					// The backend's own timeout answered, not the customer.
					auto: event.data.auto_answered === true,
					// The question it answers, so the question stays above it however much came between.
					toolUseId: event.data.tool_use_id || null,
				},
			];
			return next;
		}

		case 'supersede': {
			// A retry path on the backend pruned events with seq >= from_seq.
			// Drop matching items + clear pendingQuestion if it came from the
			// superseded range. Turns/state from earlier seqs are kept intact.
			const fromSeq = (event.data && event.data.from_seq) || 0;
			next.items = model.items.filter(
				(item) => typeof item.seq !== 'number' || item.seq < fromSeq
			);
			next.turns = model.turns.filter(
				(t) => typeof t.seq !== 'number' || t.seq < fromSeq
			);
			if (
				model.pendingQuestion &&
				typeof model.pendingQuestion.seq === 'number' &&
				model.pendingQuestion.seq >= fromSeq
			) {
				next.pendingQuestion = null;
			}
			next.currentText = '';
			next.currentIteration = null;
			return next;
		}

		case 'turn_complete': {
			next.turns = model.turns.map((t) =>
				t.turn === event.data.turn ? { ...t, complete: true } : t
			);
			return next;
		}

		case 'session_complete': {
			next.terminal = { kind: 'complete', data: event.data, at: toEpochMs(event.ts) };
			next.items = stopRunningTools(model.items);
			return next;
		}

		case 'session_error': {
			next.terminal = { kind: 'error', data: event.data };
			const stoppedItems = stopRunningTools(model.items);
			// Stopped while the plan was being written: the projection, setup's next step, never began (mock 6.1).
			if (stoppedItems.some((it) => it.type === 'tool' && it.toolName === 'submit_calendar')) {
				let lastTool = -1;
				stoppedItems.forEach((it, i) => {
					if (it.type === 'tool') lastTool = i;
				});
				stoppedItems.splice(lastTool + 1, 0, {
					...stoppedItems[lastTool],
					key: `tool-projection-${event.id}`,
					type: 'tool',
					toolName: 'projection',
					status: 'stopped',
					count: 1,
					label: i18n.projectionLabel || 'Your projection',
					meta: i18n.notStarted || 'Not started',
				});
			}
			next.items = [
				...stoppedItems,
				{
					key: `error-${event.id}`,
					type: 'error',
					// Only the backend's words for her. `reason` is a machine code (the token path never prints one either):
					// with no message the card says its own fixed words.
					message: typeof event.data.message === 'string' ? event.data.message : '',
				},
			];
			return next;
		}

		case 'stream_closed': {
			// Local, not from the backend: the connection is gone for good (the
			// server closed it, or reconnecting gave up). Nothing more will
			// arrive, so nothing on screen may keep spinning.
			next.terminal = model.terminal || { kind: 'closed', data: {} };
			next.items = stopRunningTools(model.items);
			next.currentText = '';
			return next;
		}

		case 'stream_opened': {
			// Local: a Retry got the connection back after it was lost for good.
			// The run may still be going, so it is no longer over.
			if (model.terminal?.kind !== 'closed') return model;
			next.terminal = null;
			return next;
		}

		default:
			return model;
	}
}

/**
 * The reducer, plus the backend's time on every item it adds (`at`, epoch ms,
 * or null). The Dashboard chat places "since you were last here" by it.
 */
export function reduceTimed(model, event) {
	const next = reduce(model, event);
	if (next.items === model.items) return next;
	const at = toEpochMs(event.ts);
	next.items = next.items.map((it) => (it.at === undefined ? { ...it, at } : it));
	return next;
}

/**
 * SSE subscription hook. Opens EventSource with a query-param token,
 * feeds events into the reducer, auto-reconnects with Last-Event-ID.
 *
 * `replayOnly` is the Dashboard chat: the backend replays the session's
 * event_log and then sends `ready` (trialSetupStreamController.ts), so
 * `ready` means the history is all here and the socket is closed.
 */
/** How long Home's replay waits for the backend's first (or next) word before it shows the history as failed. */
const REPLAY_TIMEOUT_MS = 20 * 1000;

function useSetupStream({ apiBase, domain, token, onReady, onTerminal, replayOnly, savedEvents, onReplayed }) {
	const [model, setModel] = useState(initialModel);
	const [connState, setConnState] = useState('idle'); // idle | connecting | open | reconnecting | closed | failed
	const esRef = useRef(null);
	const retryRef = useRef(0);
	// The replay as it came, for the Dashboard's saved copy (onReplayed, once it is all here).
	const replayRef = useRef([]);
	const onReplayedRef = useRef(onReplayed);
	onReplayedRef.current = onReplayed;

	// Ids of every event already applied. A reconnect replays history with the original ids, and each one must land
	// exactly once. A Set, kept beside the model: the model used to carry a map copied on every event, O(n) each.
	const seenRef = useRef(new Set());
	// The newest event id that arrived, for a reconnect's `since`.
	const lastIdRef = useRef(null);
	// Events that arrived since the last render. They land together, once per frame: under the legacy root every
	// setState from an EventSource listener was its own synchronous render of the whole chat, once per replayed event.
	const pending = useRef({ list: [], frame: 0, timer: 0 });

	// ClearPost is away: the setup session last saved in WordPress, drawn the same way.
	useEffect(() => {
		if (!Array.isArray(savedEvents)) return;
		const seen = new Set();
		pending.current.list = [];
		setModel(
			savedEvents.reduce((m, ev) => {
				if (ev.id) {
					if (seen.has(ev.id)) return m;
					seen.add(ev.id);
				}
				return reduceTimed(m, { type: ev.type, id: ev.id, data: ev.data, ts: ev.ts });
			}, initialModel())
		);
		seenRef.current = seen;
		setConnState('closed');
	}, [savedEvents]);
	// The token is refreshed while the question is open. That must not tear
	// down the stream: reopening from scratch replays the whole history. A
	// reconnect picks up the newest token from here.
	const tokenRef = useRef(token);
	tokenRef.current = token;
	const hasToken = !!token;

	// What arrived since the last render, applied in one render. Called by the frame, and at once before the connection's
	// state changes, so a closed history is never drawn without its last events.
	const flush = useCallback(() => {
		const p = pending.current;
		if (p.frame && typeof cancelAnimationFrame === 'function') cancelAnimationFrame(p.frame);
		clearTimeout(p.timer);
		p.frame = 0;
		p.timer = 0;
		const batch = p.list;
		if (!batch.length) return;
		p.list = [];
		setModel((prev) => batch.reduce(reduceTimed, prev));
	}, []);

	const applyEvent = useCallback((type, payload) => {
		if (payload.id) {
			if (seenRef.current.has(payload.id)) return;
			seenRef.current.add(payload.id);
			lastIdRef.current = payload.id;
		}
		const p = pending.current;
		p.list.push({ type, id: payload.id, data: payload.data, ts: payload.ts });
		if (p.frame || p.timer) return;
		// The next frame, or a short timer in a tab that draws no frames (hidden), whichever comes first.
		if (typeof requestAnimationFrame === 'function') p.frame = requestAnimationFrame(flush);
		p.timer = setTimeout(flush, 100);
	}, [flush]);

	useEffect(() => {
		if (!apiBase || !domain || !hasToken) return undefined;

		let cancelled = false;
		retryRef.current = 0;

		let replayed = false;
		function finishReplay() {
			if (replayed || !onReplayedRef.current || !replayRef.current.length) return;
			replayed = true;
			onReplayedRef.current(replayRef.current);
		}

		// Home's replay. A backend the browser cannot reach keeps EventSource in CONNECTING, never CLOSED, so the error
		// handler below never gives up and Home said "Loading what ClearPost has done..." for good. With nothing from
		// the backend for this long, the history failed: the calm card and its Retry.
		let quiet = null;
		const settle = () => {
			clearTimeout(quiet);
			quiet = null;
		};
		const wait = () => {
			if (!replayOnly) return;
			settle();
			quiet = setTimeout(() => {
				if (cancelled) return;
				if (esRef.current) esRef.current.close();
				flush();
				setConnState('failed');
			}, REPLAY_TIMEOUT_MS);
		};

		function open(lastEventId) {
			setConnState(lastEventId ? 'reconnecting' : 'connecting');
			wait();
			const url = new URL(apiBase.replace(/\/$/, '') + '/api/trial/setup/stream');
			url.searchParams.set('domain', domain);
			url.searchParams.set('token', tokenRef.current);
			if (lastEventId) url.searchParams.set('since', lastEventId);

			const es = new EventSource(url.toString());
			esRef.current = es;

			es.addEventListener('ready', () => {
				if (replayOnly) {
					settle();
					es.close();
					flush();
					setConnState('closed');
					finishReplay();
					return;
				}
				setConnState('open');
				retryRef.current = 0;
				applyEvent('stream_opened', { data: {} });
				if (onReady) onReady();
			});

			es.addEventListener('error', (evt) => {
				// Server sent an `event: error` or the transport broke.
				// EventSource will auto-reconnect unless closed.
				if (es.readyState === EventSource.CLOSED) {
					if (cancelled) return;
					retryRef.current += 1;
					if (retryRef.current > 6) {
						applyEvent('stream_closed', { data: {} });
						flush();
						setConnState('failed');
						return;
					}
					// Manual reconnect from the last event that arrived, unless this stream was closed meanwhile (a Retry).
					setTimeout(() => {
						if (!cancelled) open(lastIdRef.current);
					}, 1500);
					setConnState('reconnecting');
				}
			});

			// Register listeners for each event type we care about.
			const types = [
				'turn_start',
				'thinking_delta',
				'assistant_text',
				'tool_call',
				'tool_result',
				'turn_complete',
				'ask_user_question',
				'question_answered',
				'question_timer_paused',
				'question_timer_resumed',
				'question_released',
				'session_complete',
				'session_error',
				'supersede',
			];
			types.forEach((t) => {
				es.addEventListener(t, (evt) => {
					try {
						wait();
						const payload = JSON.parse(evt.data || '{}');
						const id = evt.lastEventId || payload.id;
						applyEvent(t, { id, data: payload.data, ts: payload.ts });
						if (replayOnly && t !== 'thinking_delta') replayRef.current.push({ type: t, id, data: payload.data, ts: payload.ts });
						if (t === 'session_complete' || t === 'session_error') {
							settle();
							if (replayOnly) finishReplay();
							flush();
							setConnState('closed');
							if (onTerminal) onTerminal(t, payload.data);
							es.close();
						}
					} catch (err) {
						console.error('[setup-stream] failed to parse event', t, err);
					}
				});
			});

			// No site on the backend yet: nothing to replay. Only the chat asks
			// for a replay of a site that may never have run setup.
			es.addEventListener('waiting', () => {
				if (!replayOnly) return;
				settle();
				es.close();
				flush();
				setConnState('closed');
			});

			es.addEventListener('terminal', () => {
				settle();
				applyEvent('stream_closed', { data: {} });
				flush();
				setConnState('closed');
				es.close();
			});
		}

		open(null);

		return () => {
			cancelled = true;
			settle();
			if (esRef.current) {
				esRef.current.close();
				esRef.current = null;
			}
		};
	}, [apiBase, domain, hasToken, applyEvent, flush, onReady, onTerminal, replayOnly]);

	return { model, connState };
}

// ---------------------------------------------------------------------------
// Components
// ---------------------------------------------------------------------------

/**
 * Section names for the setup session's turns, in the mock's words.
 * Turn 3 has no marker of its own in the stream today.
 */
const TURN_PHASES = {
	1: tr('turnReading', 'Reading your site'),
	2: tr('turnResearching', 'Researching your market'),
	3: tr('turnPlanning', 'Planning'),
	4: tr('turnFirstPiece', 'First piece of work'),
};

/** What the head says while a turn runs. */
const TURN_STATUS = {
	1: tr('turnReading', 'Reading your site'),
	2: tr('turnResearching', 'Researching your market'),
	3: tr('statusBuilding', 'Building your plan'),
	4: tr('turnWorkingFirst', 'Working on your first piece'),
};

/** What the head says between a finished step and the next. */
const TURN_DONE = {
	1: tr('turnFinishedReading', 'Finished reading'),
};

const TOOL_ICONS = {
	list_posts: 'doc',
	search_posts: 'search',
	get_post_content: 'doc',
	get_keywords: 'search',
	get_gsc_performance: 'chart',
	submit_context_and_seeds: 'doc',
	submit_calendar: 'doc',
	submit_post: 'doc',
	web_search: 'globe',
	ask_user_question: 'info',
};

/**
 * The right-hand detail of a work row: the tool result's `summary`, when the
 * backend wrote one for a person to read. The event log's own debug summaries
 * ("array (12)", "no result", JSON) are never shown.
 */
function readableSummary(result) {
	const s = result && typeof result.summary === 'string' ? result.summary.trim() : '';
	if (!s || s.length > 80) return '';
	if (/^(array \(|no result\b|[[{"])/i.test(s)) return '';
	return s;
}

/** Re-renders only itself, every second: a clock or a counter, never the whole chat around it. `children(now)`. */
function Tick({ children }) {
	const [now, setNow] = useState(() => Date.now());
	useEffect(() => {
		const id = setInterval(() => setNow(Date.now()), COUNTDOWN_TICK_MS);
		return () => clearInterval(id);
	}, []);
	return children(now);
}

/** Whether the moment `at` (epoch ms) has passed: one render when it does, none before. Null: never. */
function useReached(at) {
	const [, bump] = useState(0);
	const due = typeof at === 'number' && Number.isFinite(at);
	const reached = due && Date.now() >= at;
	useEffect(() => {
		if (!due || reached) return undefined;
		const id = setTimeout(() => bump((n) => n + 1), Math.min(at - Date.now() + 5, 2147483647));
		return () => clearTimeout(id);
	}, [at, due, reached]);
	return reached;
}

/** How long the backend waits for an answer (USER_ANSWER_TIMEOUT_MS), unless the event says. */
const BACKEND_ANSWER_TIMEOUT_MS = 10 * 60 * 1000;
const COUNTDOWN_TICK_MS = 1000;

function questionTimeoutMs(q) {
	const t = q && parseInt(q.timeoutMs, 10);
	return Number.isFinite(t) && t > 0 ? t : BACKEND_ANSWER_TIMEOUT_MS;
}

/**
 * "Question 1 of 3", when the backend numbers its questions. `form`: 'short' is "Question 1" (her answer's label),
 * 'count' is "1 of 3" (the head on a phone).
 */
function questionStep(q, form) {
	const n = q && parseInt(q.step, 10);
	const of = q && parseInt(q.stepOf, 10);
	if (!Number.isFinite(n)) return '';
	if (form === 'count') return Number.isFinite(of) ? tr('nOfM', '%1$s of %2$s', n, of) : String(n);
	if (form === 'short' || !Number.isFinite(of)) return tr('questionN', 'Question %s', n);
	return tr('questionNOfM', 'Question %1$s of %2$s', n, of);
}

/** Posts a work row already reports ("Wrote ...", #104 round 30), so the chat does not draw them again from WordPress. */
function placedPostIds(entries) {
	const ids = new Set();
	for (const e of entries) {
		if (e.kind === 'work' && Array.isArray(e.rows)) {
			for (const r of e.rows) if (r && r.wp_post_id) ids.add(String(r.wp_post_id));
		}
	}
	return ids;
}

/**
 * Actions the conversation draws itself, so they are not drawn again on their own: an action entry, and a row of a
 * card ("Since you were last here") that names its action.
 */
function placedActionIds(entries) {
	const ids = new Set();
	for (const e of entries) {
		if (e.kind === 'action' && e.action_id) ids.add(String(e.action_id));
		// A work row naming the change it reports (#104 round 29: one that ran without asking her).
		if (e.kind === 'work' && Array.isArray(e.rows)) {
			for (const r of e.rows) if (r && r.action_id) ids.add(String(r.action_id));
		}
		if (e.kind === 'card' && Array.isArray(e.rows)) {
			for (const r of e.rows) if (r && r.action_id) ids.add(String(r.action_id));
		}
	}
	for (const id of cardPlaceIds(entries).keys()) ids.add(id);
	return ids;
}

/**
 * Where each change's card is drawn when the conversation places it: the last entry that names it, an `action`
 * entry or a reply that asks about it (`asks_about`, else `emailed_actions` on a reply). A reply asking "Do you want
 * to go ahead with the second round of links?" carries that card under its words, not the card that happens to come
 * next in time. A change a work or card row reports stays there. Map of action id to the entry id.
 */
function cardPlaceIds(entries) {
	const at = new Map();
	const reported = new Set();
	for (const e of entries || []) {
		if ((e.kind === 'work' || e.kind === 'card') && Array.isArray(e.rows)) {
			for (const r of e.rows) if (r && r.action_id) reported.add(String(r.action_id));
		}
	}
	for (const e of entries || []) {
		if (e.kind === 'action' && e.action_id) at.set(String(e.action_id), e.id);
		if (e.kind === 'agent') {
			const ids = Array.isArray(e.asks_about) ? e.asks_about : Array.isArray(e.emailed_actions) ? e.emailed_actions : [];
			for (const id of ids) if (id && !reported.has(String(id))) at.set(String(id), e.id);
		}
	}
	return at;
}

/** Her answer is her own words, not one of the question's options. */
function ownWordsAnswer(item, answer) {
	const opts = Array.isArray(item.options) ? item.options.map(String) : [];
	return opts.length > 0 && !!answer && !opts.includes(String(answer));
}

/** An option that asks for the customer's own words instead of standing for itself. */
const OWN_WORDS = /^(something else|other|let'?s adjust something|adjust something)\b/i;

/**
 * The question each answer answers: the latest one still open with its tool id (or the id of a re-ask the reducer
 * folded into it). An answer with no id, or an id no open question has, takes the latest open question that has no id
 * (an older event); an id that matches nothing else answers no question and is drawn on its own, so it never takes a
 * later answer's question. Setup goes on while a question waits, so work and words often come between the two.
 * Map: answer item -> question item.
 */
function questionForAnswer(items) {
	const pairs = new Map();
	const open = [];
	const hasId = (q, id) => q.toolUseId === id || (Array.isArray(q.aliasIds) && q.aliasIds.includes(id));
	const lastAt = (test) => {
		for (let k = open.length - 1; k >= 0; k--) if (test(open[k])) return k;
		return -1;
	};
	for (const it of items) {
		if (it.type === 'question') open.push(it);
		if (it.type !== 'answer' || !open.length) continue;
		let at = it.toolUseId ? lastAt((q) => hasId(q, it.toolUseId)) : open.length - 1;
		if (at < 0) at = lastAt((q) => !q.toolUseId);
		if (at >= 0) pairs.set(it, open.splice(at, 1)[0]);
	}
	return pairs;
}

/**
 * The thread, in the mock's shapes: consecutive tool calls become one block of
 * work rows, an answered question stays as one line above the customer's
 * bubble (or one collapsed line when nobody answered), and back-to-back
 * messages share one gutter mark.
 */
export function buildThread(items, { stalled = false, renderOther, changeAnswer, errorSaid = false } = {}) {
	const out = [];
	let work = [];
	let prevMsg = false;
	const flush = () => {
		if (!work.length) return;
		const rows = [];
		// Repeated calls to the same tool with nothing of their own to say fold
		// into one row ("x3"); rows that carry a result line stay apart.
		work.forEach((it) => {
			// The backend's own words for the row win (round 3a `label`/`meta`).
			const meta = it.meta || readableSummary(it.result);
			const last = rows[rows.length - 1];
			if (last && !it.label && !last.label && !meta && !last.meta && !it.sub && !last.sub && last.toolName === it.toolName && (last.phase || null) === (it.phase || null)) {
				last.count += 1;
				last.status = it.status;
				return;
			}
			rows.push({ key: it.key, toolName: it.toolName, phase: it.phase, status: it.status, meta, label: it.label || '', sub: it.sub || '', more: it.more || null, count: 1, detour: !!it.detour });
		});
		out.push(
			<Work key={`work-${work[0].key}`}>
				{rows.map((r) => {
					const status = stalled && r.status === 'running' ? 'waiting' : r.status;
					const label = r.label || labelForTool(r.toolName).label;
					return (
						<WorkRow
							key={r.key}
							icon={TOOL_ICONS[r.toolName]}
							label={r.count > 1 ? `${label} ×${r.count}` : label}
							meta={
								status === 'stopped'
									? r.meta || i18n.toolStopped || 'Stopped'
									: status === 'waiting'
										? i18n.toolWaiting || 'Waiting'
										: r.meta
							}
							more={r.more}
							state={r.detour && status !== 'running' ? 'detour' : status === 'running' ? 'live' : status === 'complete' ? 'done' : 'stopped'}
							sub={status === 'running' && r.sub ? r.sub : ''}
						/>
					);
				})}
			</Work>
		);
		work = [];
	};

	const askedBy = questionForAnswer(items);
	for (let i = 0; i < items.length; i++) {
		const item = items[i];
		if (item.type === 'tool') {
			work.push(item);
			prevMsg = false;
			continue;
		}
		// Drawn with its answer, wherever that came (setup goes on while a question waits). An open question is on its
		// card; an unanswered one from an earlier visit has nothing left to ask.
		if (item.type === 'question') continue;
		flush();
		switch (item.type) {
			case 'turn_marker':
				// A step with nothing shown under it before the next step (a history that starts later) draws no divider.
				if (items[i + 1] && items[i + 1].type === 'turn_marker') break;
				out.push(<Phase key={item.key} setup>{TURN_PHASES[item.turn] || tr('stepN', 'Step %s', item.turn)}</Phase>);
				prevMsg = false;
				break;
			case 'assistant_text':
				out.push(<Msg key={item.key} text={item.text} keywords={item.keywords} diff={item.diff} cont={prevMsg} />);
				prevMsg = true;
				break;
			case 'answer': {
				const q = askedBy.get(item);
				if (!q) {
					// An answer with no question before it (a replay that lost it).
					out.push(<You key={item.key} label={tr('yourAnswer', 'Your answer')} text={item.answer} />);
				} else if (item.auto) {
					const mins = Math.round(questionTimeoutMs(q) / 60000);
					// A numbered setup question collapses to its step ("Question 3 of 3. ...").
					const line = (questionStep(q) || String(q.question || '')).trim();
					const change = q.toolUseId && changeAnswer ? (a) => changeAnswer(q.toolUseId, a) : null;
					out.push(
						<DoneQuestion
							key={q.key}
							line={`${line}${/[.?!]$/.test(line) ? ' ' : '. '}${trPlural('noAnswerChose', mins, 'No answer after %1$s minute, so I chose %2$s', 'No answer after %1$s minutes, so I chose %2$s', mins, item.answer)}`}
							card={change ? setupQuestionCard(q) : null}
							onChange={change}
						/>
					);
				} else {
					// Her answer, with the question it answers above it (Christian, 2026-11-19): the question, answered,
					// and her words or her choice as her own message under it.
					const text = String(q.question || '').trim();
					const own = ownWordsAnswer(q, item.answer);
					out.push(
						<AskDone key={`${q.key}-done`} icon={own ? 'pen' : 'check'}>
							{own ? (
								<>
									{`${text}${/[.?!]$/.test(text) ? ' ' : '. '}`}
									<b>{tr('ownAnswer', 'You wrote your own answer')}</b>
								</>
							) : (
								text
							)}
						</AskDone>
					);
					out.push(<You key={item.key} label={questionStep(q) ? questionStep(q, 'short') : tr('yourAnswer', 'Your answer')} text={item.answer} />);
				}
				prevMsg = false;
				break;
			}
			case 'error':
				// The agent's own calm card already says what happened, what's safe and what's next (mock 6.1).
				if (errorSaid) break;
				out.push(<ErrorBanner key={item.key} message={item.message} />);
				prevMsg = false;
				break;
			default:
				if (renderOther) {
					const el = renderOther(item, i);
					if (el) out.push(el);
				}
				prevMsg = false;
		}
	}
	flush();
	return out;
}

function ErrorBanner({ title, message, next, onRetry }) {
	return (
		<div className="saiap-setup-stream__error-banner" data-cp="calm">
			<strong data-cp="calm.row">{title || i18n.failed || 'Setup stopped before it finished.'}</strong>
			{message ? <span data-cp="calm.row">{message}</span> : null}
			<span data-cp="calm.row">
				{next ||
					i18n.failedNext ||
					'Nothing has been published to your site. Email support@clearpostplugin.com and we will restart it from our side.'}
			</span>
			{onRetry ? (
				<button type="button" className="button saiap-setup-stream__retry" data-cp="btn" onClick={onRetry}>
					{i18n.retry || 'Retry'}
				</button>
			) : null}
		</div>
	);
}

/** Stands for the countdown inside a whole translated sentence; `timed` puts the ticking element in its place. */
const TIMER = '\u0001';
function timed(words, remainingMs, tail = '') {
	const [before, ...after] = String(words).split(TIMER);
	return (
		<>
			{before}
			<span className="cp-ask__timer" data-cp="ask.timer">{countdown(remainingMs)}</span>
			{`${after.join('')}${tail}`}
		</>
	);
}

/** A drawer or a dialog is open over the page: the keys are for it, never for a question under it. */
function overlayOpen() {
	return [...document.querySelectorAll('.cp-drawer, [role="dialog"], [aria-modal="true"]')].some((el) => el.getClientRects().length > 0);
}

/**
 * The question card. Letter keys pick an option (the keyboard too); Something
 * else opens a box for the customer's own words. The footer counts down to the
 * deadline the backend keeps, after which it goes ahead by itself; nothing is
 * sent from here when the clock runs out.
 *
 * q: { question, why, step, options: [{ key, text, hint, pick }], allowElse,
 *      elseLabel, deadline (epoch ms or null), skip (text, or null for none),
 *      timeoutKey (the option the timer goes with when it is not the pick, null
 *      when it goes with nothing; absent: the pick) }
 * onSubmit({ key, text }) returns a promise.
 */
function AskCard({ q, onSubmit, startOpen }) {
	// Answered, the card stays off until the conversation replaces it.
	const [busy, guard] = useInFlight({ hold: true });
	const [freeText, setFreeText] = useState('');
	const elseFieldRef = useRef(null);
	const [open, setOpen] = useState(!!startOpen && q.allowElse);
	const [error, setError] = useState('');
	const [remainingMs, setRemainingMs] = useState(() => (q.deadline ? Math.max(0, q.deadline - Date.now()) : null));
	// The timer held while she types (round 22): `held` once the backend says so; `heldDeadline` where it ends after.
	const [held, setHeld] = useState(false);
	const [heldDeadline, setHeldDeadline] = useState(null);
	const hasText = !!freeText.trim();
	// Setup goes on without an answer after a while, so her typing holds that too, with or without a timer on show.
	const onTyping = q.onTyping;
	useEffect(() => {
		if (!onTyping || busy) return undefined;
		if (!hasText) {
			if (!held) return undefined;
			onTyping(false).then((r) => {
				setHeld(false);
				if (r && typeof r.remaining_ms === 'number') setHeldDeadline(Date.now() + r.remaining_ms);
			});
			return undefined;
		}
		// Said at once as she types; the backend's answer corrects it only when it could not hold the timer.
		setHeld(true);
		const hold = () => onTyping(true).then((r) => { if (!r || r.paused === false) setHeld(false); });
		hold();
		const id = setInterval(hold, 30000);
		return () => clearInterval(id);
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [hasText, busy, !!onTyping]);
	const paused = q.timeoutKey !== null && !!(q.paused || held);
	const deadline = paused ? null : heldDeadline || q.deadline;

	const submit = (key, text) => {
		if (!text) return;
		setError('');
		guard(() => onSubmit({ key, text })).catch((err) => {
			setError((err && err.message) || i18n.answerFailed || "Couldn't send your answer. Please try again.");
		});
	};

	useEffect(() => {
		if (!deadline) return undefined;
		setRemainingMs(Math.max(0, deadline - Date.now()));
		const id = setInterval(() => setRemainingMs(Math.max(0, deadline - Date.now())), COUNTDOWN_TICK_MS);
		return () => clearInterval(id);
	}, [deadline]);

	const opts = q.options;
	const lastKey = opts.length ? opts[opts.length - 1].key : '';
	const pick = opts.find((o) => o.pick);
	const timeoutOpt = q.timeoutKey === undefined ? pick : opts.find((o) => o.key === q.timeoutKey);

	// A letter picks its option; the letter after the last opens Something else. Only while the focus is in this card
	// and no drawer or dialog is open (WCAG 2.1.4): a letter typed anywhere else, the item drawer or another card
	// included, never answers. A card that opens while nothing has the focus takes it, so "Keys A to C work too" holds.
	const cardRef = useRef(null);
	useEffect(() => {
		const a = document.activeElement;
		if (cardRef.current && (!a || a === document.body)) cardRef.current.focus({ preventScroll: true });
	}, []);
	const onKey = (e) => {
		if (busy || open || e.metaKey || e.ctrlKey || e.altKey || e.key.length !== 1) return;
		const t = e.target;
		if (t && (t.tagName === 'TEXTAREA' || t.tagName === 'INPUT' || t.isContentEditable)) return;
		if (overlayOpen()) return;
		const k = e.key.toUpperCase();
		const o = opts.find((x) => x.key === k);
		if (o) {
			e.preventDefault();
			submit(o.key, o.text);
		} else if (q.allowElse && opts.length && k.charCodeAt(0) === lastKey.charCodeAt(0) + 1) {
			e.preventDefault();
			setOpen(true);
		}
	};

	const elseLabel = q.elseLabel || tr('somethingElse', 'Something else');
	// The agent's own line: {key} is the option the timer goes with, {time} the countdown.
	const noteKey = timeoutOpt ? timeoutOpt.key : '';
	const note = q.note && (noteKey || !q.note.includes('{key}')) ? q.note.replace(/\{key\}/g, noteKey) : '';
	const keysLine = opts.length > 1 ? ` ${tr('keysWork', 'Keys %1$s to %2$s work too.', opts[0].key, q.allowElse ? String.fromCharCode(lastKey.charCodeAt(0) + 1) : lastKey)}` : '';
	let foot;
	if (paused) {
		foot = i18n.timerPaused || 'Timer paused while you type.';
	} else if (note && (q.timeoutKey === null || remainingMs === null || remainingMs > 0)) {
		const [before, ...after] = note.split('{time}');
		foot = after.length && remainingMs !== null ? (
			<>
				{before}
				<span className="cp-ask__timer" data-cp="ask.timer">{countdown(remainingMs)}</span>
				{after.join('')}
			</>
		) : note.replace(/\{time\}/g, '');
	} else if (q.timeoutKey === null) {
		foot = tr('waitForThis', "I'll wait for this one.");
	} else if (remainingMs === null) {
		foot = <>{`${tr('noRush', 'No rush.')}${keysLine}`}</>;
	} else if (remainingMs > 0 && pick && timeoutOpt && timeoutOpt !== pick) {
		// The pick needs her (Connect Search Console), so the timer carries on
		// without it. Its first word is the verb: Connect, Connecting.
		const verb = pick.text.split(' ')[0];
		const doing = /[^e]e$/i.test(verb) ? `${verb.slice(0, -1)}ing` : `${verb}ing`;
		foot = timed(tr('needsYouTimed', "%1$s needs you, so if you're away I'll carry on without it in %2$s. You can %3$s later.", doing, TIMER, verb.toLowerCase()), remainingMs);
	} else if (remainingMs > 0 && !pick && timeoutOpt) {
		foot = timed(tr('noPickTimed', "No pick from me on this one: you know your customers and I don't. If you're busy, I'll go with %1$s in %2$s.", timeoutOpt.key, TIMER), remainingMs);
	} else if (remainingMs > 0) {
		foot = timed(
			pick
				? tr('rushPickTimed', "No rush. If you're busy, I'll go with %1$s in %2$s and you can change it later.", pick.key, TIMER)
				: tr('rushTimed', "No rush. If you're busy, I'll go ahead on my own in %s.", TIMER),
			remainingMs,
			keysLine
		);
	} else {
		foot = i18n.answerDeadlinePassed || "I haven't heard from you, so I'm going ahead on my own.";
	}

	return (
		<div className="cp-ask" data-cp="ask" ref={cardRef} tabIndex={-1} onKeyDown={onKey}>
			<div className="cp-ask__top">
				<span className="cp-ask__step" data-cp="ask.step">{q.step || i18n.oneQuestion || 'One question'}</span>
				{q.skip ? (
					<button type="button" className="cp-ask__skip" data-cp="ask.skip" disabled={busy} onClick={() => submit(q.skipKey || null, q.skip)}>
						{i18n.skip || 'Skip'}
					</button>
				) : null}
			</div>
			<div className="cp-ask__q" data-cp="ask.q">{q.question}</div>
			{q.why ? <div className="cp-ask__why" data-cp="ask.why">{q.why}</div> : null}
			<div className="cp-ask__opts">
				{opts.map((o) => (
					<button
						key={o.key}
						type="button"
						className="cp-opt"
						data-cp="ask.opt"
						disabled={busy}
						onClick={() => submit(o.key, o.text)}
					>
						<span className="cp-opt__key" data-cp="ask.key">{o.key}</span>
						<span className="cp-opt__text" data-cp="ask.text">
							{o.text}
							{o.hint ? <span className="cp-opt__hint" data-cp="ask.hint">{o.hint}</span> : null}
						</span>
						{o.pick ? (
							<span className="cp-opt__aside" data-cp="ask.aside"><span className="cp-pill cp-pill--indigo" data-cp="pill">{tr('myPick', 'My pick')}</span></span>
						) : (
							<span />
						)}
					</button>
				))}
				{!q.allowElse ? null : open ? (
					<div className="cp-opt cp-opt--else cp-opt--open">
						{/* The chosen option stays a real control: pressing it puts the cursor back in her answer. */}
						<button type="button" className="cp-opt__head" data-cp="ask.opt" data-cp-state="else open" onClick={() => elseFieldRef.current && elseFieldRef.current.focus()}>
							<span className="cp-opt__key" data-cp="ask.key"><Ico name="pen" /></span>
							<span className="cp-opt__text" data-cp="ask.text">{elseLabel}</span>
						</button>
						<textarea
							ref={elseFieldRef}
							className="cp-else-field"
							data-cp="ask.input"
							value={freeText}
							onChange={(e) => setFreeText(e.target.value)}
							onKeyDown={(e) => {
								if (e.key === 'Enter' && !e.shiftKey) {
									e.preventDefault();
									submit(null, freeText.trim());
								}
								if (e.key === 'Escape') {
									setOpen(false);
									setFreeText('');
								}
							}}
							autoFocus
							disabled={busy}
							rows={2}
							aria-label={elseLabel}
						/>
						<div className="cp-else-actions" data-cp="ask.send">
							{tr('enterToSend', 'Enter to send. Shift and Enter for a new line.')}
							<button
								type="button"
								className="cp-btn cp-btn--primary"
								data-cp="btn"
								data-cp-state="primary"
								disabled={busy || !freeText.trim()}
								onClick={() => submit(null, freeText.trim())}
							>
								{tr('send', 'Send')}
							</button>
						</div>
					</div>
				) : (
					<button
						type="button"
						className="cp-opt cp-opt--else"
						data-cp="ask.opt"
						data-cp-state="else"
						disabled={busy}
						onClick={() => setOpen(true)}
					>
						<span className="cp-opt__key" data-cp="ask.key"><Ico name="pen" /></span>
						<span className="cp-opt__text" data-cp="ask.text">
							{elseLabel}
							<span className="cp-opt__hint" data-cp="ask.hint">{tr('ownWordsHint', 'Tell me in your own words.')}</span>
						</span>
						<span />
					</button>
				)}
			</div>
			<div className="cp-ask__foot" data-cp="ask.foot">
				<Ico name="clock" />
				<span>{foot}</span>
			</div>
			{error ? <Event icon="info">{error}</Event> : null}
		</div>
	);
}

/** The setup session's open question, as the card wants it. */
function SetupAsk({ pendingQuestion, token, onAnswered }) {
	const q = setupQuestionCard(pendingQuestion);
	q.deadline = pendingQuestion.timerPaused
		? null
		: pendingQuestion.resumedDeadline ||
			(typeof pendingQuestion.askedAt === 'number' ? pendingQuestion.askedAt : Date.now()) + questionTimeoutMs(pendingQuestion);
	q.paused = !!pendingQuestion.timerPaused;
	// Her typing holds the timer (#104 /api/trial/setup/typing); a question with no id cannot be held.
	if (pendingQuestion.toolUseId) q.onTyping = (typing) => submitTyping(token, pendingQuestion.toolUseId, typing);
	// Skip goes with the agent's best guess; with no pick and nothing the timer
	// goes with (it waits), there is no guess to go with.
	const guess = q.options.some((o) => o.pick) || q.timeoutKey !== null;
	const skipOption = pendingQuestion.skipTo !== null && pendingQuestion.skipTo !== undefined ? q.options[pendingQuestion.skipTo] : null;
	q.skip = skipOption ? skipOption.text : guess ? i18n.skipAnswer || "I'd rather skip this one. Go with your best guess." : null;
	q.skipKey = skipOption ? skipOption.key : null;
	return <AskCard q={q} onSubmit={({ text }) => submitAnswer(token, text).then(() => onAnswered(text))} />;
}

/**
 * A setup question as the card wants it. `hints` run parallel to `options`
 * and `pick` indexes into them (round 3a); an own-words option becomes the
 * Something else box.
 */
function setupQuestionCard(sq) {
	const raw = Array.isArray(sq.options) ? sq.options : [];
	const hints = Array.isArray(sq.hints) ? sq.hints : [];
	const options = [];
	const keyAt = {};
	raw.forEach((o, i) => {
		if (OWN_WORDS.test(String(o))) return;
		keyAt[i] = String.fromCharCode(65 + options.length);
		options.push({ key: String.fromCharCode(65 + options.length), text: String(o), hint: hints[i] || '', pick: sq.pick === i });
	});
	return {
		question: sq.question,
		why: sq.context,
		step: questionStep(sq),
		options,
		allowElse: true,
		elseLabel: raw.find((o) => OWN_WORDS.test(String(o))) || tr('somethingElse', 'Something else'),
		deadline: null,
		skip: null,
		timeoutKey: sq.timeoutPick === null ? null : keyAt[sq.timeoutPick],
		note: sq.timeoutNote || '',
	};
}

/**
 * An answered question, collapsed to one line, with Change: the card opens
 * again (no clock this time) and the new answer goes to the backend, which
 * keeps the old one beside it. Own words are not changed from here.
 */
function DoneQuestion({ line, card, onChange, icon }) {
	const [open, setOpen] = useState(false);
	const canChange = !!onChange && !!card && card.options.length > 0;
	return (
		<>
			<AskDone
				icon={icon}
				action={
					canChange && !open ? (
						<button type="button" className="cp-btn cp-btn--link cp-ask-done__change" data-cp="btn" data-cp-state="link" onClick={() => setOpen(true)}>
							{i18n.change || 'Change'}
						</button>
					) : null
				}
			>
				{line}
			</AskDone>
			{open ? <AskCard q={card} startOpen={false} onSubmit={({ key, text }) => onChange({ key, text }).then(() => setOpen(false))} /> : null}
		</>
	);
}

function ConnectionStatus({ state, onRetry }) {
	if (state === 'open') return null;
	let text = '';
	if (state === 'idle' || state === 'connecting') text = i18n.connecting || 'Connecting...';
	else if (state === 'reconnecting') text = i18n.disconnected || 'Lost the connection. Reconnecting...';
	else if (state === 'failed')
		text =
			i18n.connFailed ||
			'Lost the connection to ClearPost and could not get it back. Your pages are untouched. Press Retry to reconnect and pick the run back up.';
	else if (state === 'closed') return null;
	if (!text) return null;
	return (
		<div className="cp-event saiap-setup-stream__conn" data-cp="event">
			<Ico name="info" />
			<span>{text}</span>
			{state === 'failed' && onRetry ? (
				<button type="button" className="button saiap-setup-stream__retry" data-cp="btn" onClick={onRetry}>
					{i18n.retry || 'Retry'}
				</button>
			) : null}
		</div>
	);
}

// ---------------------------------------------------------------------------
// Top-level
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// The stored conversation and the side panel (CONTRACT-BACKEND.md)
// ---------------------------------------------------------------------------

/**
 * The agent's stored conversation and side panel, read through admin-ajax and
 * polled. The thread is read whole once, then only what is newer. Either read
 * failing leaves the rest of the chat as it was: a backend without these
 * routes simply has nothing to add.
 */
const LISTEN_MS = 2 * 60 * 1000;
const LISTEN_POLL_MS = 4 * 1000;
/** What the agent writes as an answer: its words, a question, a card or a revised plan (2.11). */
const ANSWER_KINDS = new Set(['agent', 'question', 'card', 'projection']);

function useAgentContext({ pollMs, savedCopy }) {
	const [entries, setEntries] = useState([]);
	const [panel, setPanel] = useState(null);
	const [threadLoaded, setThreadLoaded] = useState(false);
	const lastId = useRef(null);
	// The Dashboard chat (savedCopy): reads are kept in WordPress, and while
	// ClearPost is away the proxy answers from that copy with a `saved` block
	// (agent-saved-copy.php). The first read that gets through again reloads
	// the page, so the stream, the calendar and the chat start over together.
	const [saved, setSaved] = useState(null);
	const savedRef = useRef(null);
	const noteSaved = useCallback((res) => {
		if (!savedCopy || !res) return;
		if (res.saved) {
			savedRef.current = res.saved;
			setSaved(res.saved);
		} else if (savedRef.current) {
			window.location.reload();
		}
	}, [savedCopy]);

	// `read`: the entries came from a read of the thread. Only a read moves the point the next read starts from, so a
	// line written meanwhile by another way in (her open of "Preview the whole page", mock 3.5) is still read after a
	// press or a message returns a newer id.
	const addEntries = useCallback((list, read = false) => {
		if (!Array.isArray(list) || !list.length) return;
		setEntries((prev) => {
			const seen = new Set(prev.map((e) => e.id));
			const next = [...prev];
			list.forEach((e) => {
				if (e && !seen.has(e.id)) next.push(e);
				// An entry it already holds, changed in place (#104 round 32: the row her answer resumed, handed back with it).
				else if (e) next[next.findIndex((x) => x.id === e.id)] = e;
				if (read && e && typeof e.id === 'number' && (lastId.current === null || e.id > lastId.current)) lastId.current = e.id;
			});
			return next;
		});
	}, []);

	const readThread = () => {
		// The first read carries her last visit, so the agent can say what it did while she was away (#104 round 29).
		const fields = lastId.current !== null ? { after: lastId.current } : config.lastSeen ? { seen: config.lastSeen } : {};
		if (savedCopy) fields.saved = 1;
		return postAjax('saiap_agent_thread', config.feedNonce, fields)
			.then((res) => {
				noteSaved(res);
				// The first read says which searches Results tracks: those link from the chat, the rest are words.
				if (res && Array.isArray(res.tracked_searches)) setTrackedSearches(res.tracked_searches);
				addEntries(res.entries, true);
				// An empty thread is read: the next read is a later one (`after`), not a first read again.
				if (lastId.current === null && res && Number.isInteger(res.last_id)) lastId.current = res.last_id;
			})
			.catch(() => {})
			.then(() => setThreadLoaded(true));
	};
	const readThreadRef = useRef(readThread);
	readThreadRef.current = readThread;
	const loadThread = useMemo(() => oneAtATime(() => readThreadRef.current()), []);

	// The calendar marks the trial's last day once the end offer is in the conversation.
	useEffect(() => {
		// Or the agent's day-5 trial account that ends with a question in place of the offer (#104 round 27 `trial_end`, 5.5).
		const made = entries.some((e) => (e.kind === 'card' && e.card === 'end') || (e.kind === 'agent' && e.trial_end));
		window.saiapEndOffer = made;
		if (typeof window.saiapSetEndOffer === 'function') window.saiapSetEndOffer(made);
	}, [entries]);

	// New words in the conversation after the first read (an answer taken, a plan change, a change made): the calendar
	// shows the plan as it is now, not as the page found it (round 23: the flows' calendars stayed on the old plan).
	const firstCount = useRef(null);
	const entryTotal = entries.length;
	useEffect(() => {
		if (!threadLoaded) return;
		if (firstCount.current === null) {
			firstCount.current = entryTotal;
			return;
		}
		if (entryTotal > firstCount.current) {
			firstCount.current = entryTotal;
			reloadCalendar();
		}
	}, [entryTotal, threadLoaded]);

	const readPanel = () =>
		postAjax('saiap_agent_panel', config.feedNonce, savedCopy ? { saved: 1 } : {})
			.then((res) => {
				setPanel(res);
				if (typeof window.saiapSetTargetSet === 'function') window.saiapSetTargetSet(!!(res && res.target));
			})
			.catch(() => {});
	const readPanelRef = useRef(readPanel);
	readPanelRef.current = readPanel;
	const loadPanel = useMemo(() => oneAtATime(() => readPanelRef.current()), []);

	// Right after the customer speaks, the agent's reply is due: read the
	// thread every few seconds for a while instead of waiting for the next
	// poll, so the answer shows up as it lands.
	const [listenUntil, setListenUntil] = useState(0);
	// An answer is due after this entry id (her words, a card press, Allow once): the chat shows the agent typing
	// until an answer newer than it arrives, or the listening window ends. Null: nothing due.
	const [dueAfter, setDueAfter] = useState(null);
	const entriesRef = useRef(entries);
	entriesRef.current = entries;
	const expectAnswer = useCallback((list) => {
		const ids = [...(Array.isArray(list) ? list : []), ...entriesRef.current].map((e) => Number(e && e.id)).filter(Number.isFinite);
		setDueAfter(ids.length ? Math.max(...ids) : 0);
	}, []);
	useEffect(() => {
		loadThread();
		loadPanel();
		const id = setInterval(() => {
			// Unreachable: the chat's own countdown tries again (retry below).
			if (document.hidden || (savedRef.current && savedRef.current.state === 'down')) return;
			loadThread();
			loadPanel();
		}, listenUntil > Date.now() ? LISTEN_POLL_MS : pollMs);
		// The window ends: so does any answer due in it, so a later window (a skip, a changed answer) brings no dots.
		const stop = listenUntil > Date.now() ? setTimeout(() => { setListenUntil(0); setDueAfter(null); }, listenUntil - Date.now()) : null;
		return () => {
			clearInterval(id);
			if (stop) clearTimeout(stop);
		};
	}, [loadThread, loadPanel, pollMs, listenUntil]);

	/** The customer speaks, or answers a question (question_id, key). */
	const send = useCallback(
		(fields) =>
			postAjax('saiap_agent_thread_send', config.feedNonce, savedCopy ? { ...fields, saved: 1 } : fields).then((res) => {
				addEntries(res.entries);
				// The answer is written onto the question once. A read of what is
				// newer never brings the question back, so write it here.
				if (fields.question_id) {
					const at = new Date().toISOString();
					setEntries((prev) =>
						prev.map((e) =>
							e.kind === 'question' && e.question_id === fields.question_id && !e.answer
								? { ...e, answer: { key: fields.key || null, text: fields.text, at, auto: false, via: fields.via || 'chat' } }
								: e
						)
					);
				}
				if (!res.queued) setListenUntil(Date.now() + LISTEN_MS);
				// Her own words are answered (an option picked on a question is not): the agent is writing.
				if (!res.queued && !(fields.question_id && fields.key) && !fields.topic) expectAnswer(res.entries);
				return res;
			}),
		[addEntries, savedCopy, expectAnswer]
	);

	/**
	 * The customer changes an answer (POST /api/site-agent/thread/answer). A
	 * thread question shows the new answer at once; the old one is kept beside
	 * it by the backend.
	 */
	const changeAnswer = useCallback(
		(questionId, { key, text }) =>
			postAjax('saiap_agent_thread_change', config.feedNonce, { question_id: questionId, key: key || '', text: text || '' }).then((res) => {
				addEntries(res.entries);
				const at = new Date().toISOString();
				setEntries((prev) =>
					prev.map((e) =>
						e.kind === 'question' && e.question_id === questionId && e.answer
							? { ...e, answer: { key: key || null, text, at, auto: false, via: 'chat', changed_from: e.answer } }
							: e
					)
				);
				setListenUntil(Date.now() + LISTEN_MS);
				// Her changed answer shows on the understanding card at once.
				loadPanel();
				return res;
			}),
		[addEntries, loadPanel]
	);

	/** Something the agent will answer was said elsewhere (a setup answer, a decision): read soon. `answer`: it answers. */
	const listen = useCallback((opts) => {
		setListenUntil(Date.now() + LISTEN_MS);
		if (opts && opts.answer) expectAnswer();
		// What she did changes the side panel (a yes, an answer): read it now; the listening window reads what follows.
		loadThread();
		loadPanel();
	}, [expectAnswer, loadThread, loadPanel]);

	// Words sent from an item's drawer ("Ask me about this") land in this conversation too.
	useEffect(() => {
		const onSaid = (e) => {
			addEntries(e.detail && e.detail.entries);
			setListenUntil(Date.now() + LISTEN_MS);
		};
		window.addEventListener('saiap:thread', onSaid);
		return () => window.removeEventListener('saiap:thread', onSaid);
	}, [addEntries]);

	/**
	 * A card's button that the agent acts on (POST /api/site-agent/thread/press): her words, and what the agent
	 * writes back, land in the thread; setting the target also changes the side panel.
	 */
	const press = useCallback(
		({ does, entry_id, action_id }) =>
			postAjax('saiap_agent_thread_press', config.feedNonce, { does, entry_id: entry_id ?? '', action_id: action_id ?? '' }).then((res) => {
				addEntries(res.entries);
				loadPanel();
				if (res.pending) {
					setListenUntil(Date.now() + LISTEN_MS);
					expectAnswer(res.entries);
				}
				return res;
			}),
		[addEntries, loadPanel, expectAnswer]
	);

	/** A correction to a line of the understanding card (POST /api/site-agent/panel/field). */
	const editField = useCallback(
		(sectionId, label, value) =>
			postAjax('saiap_agent_panel_field', config.feedNonce, { section_id: sectionId, label, value }).then((res) => {
				if (res && res.field) {
					setPanel((prev) =>
						prev && Array.isArray(prev.sections)
							? {
									...prev,
									sections: prev.sections.map((sec) =>
										sec.id === sectionId ? { ...sec, fields: (sec.fields || []).map((f) => (f.label === label ? { ...f, ...res.field } : f)) } : sec
									),
								}
							: prev
					);
				}
				addEntries(res && res.entries);
				loadPanel();
				return res;
			}),
		[addEntries, loadPanel]
	);

	/** Try ClearPost again now (the saved copy's countdown and its Try now). */
	const retry = useCallback(() => {
		loadThread();
		loadPanel();
	}, [loadThread, loadPanel]);

	// The agent is writing its answer: one is due and nothing that answers (its words, a question, a card) has come
	// since its trigger. An event line ("You allowed this once, from the email") is no answer.
	const answered = dueAfter !== null && entries.some((e) => e && ANSWER_KINDS.has(e.kind) && Number(e.id) > dueAfter);
	useEffect(() => {
		if (answered) setDueAfter(null);
	}, [answered]);
	const answering = dueAfter !== null && !answered && listenUntil > Date.now();
	return { entries, panel, threadLoaded, send, listen, changeAnswer, press, editField, saved, retry, answering };
}

/** The agent's words are the last thing said, answering her message just before, within the last five minutes. */
function repliedJustNow(entries, nowMs) {
	const said = entries.filter((e) => e.kind !== 'phase');
	const last = said[said.length - 1];
	const before = said[said.length - 2];
	const at = last ? toEpochMs(last.at) : null;
	return !!last && last.kind === 'agent' && !!before && before.kind === 'customer' && at !== null && nowMs - at >= 0 && nowMs - at < 5 * 60 * 1000;
}

/** A calm card that waits on her to act is the last thing said (#104 round 27 `waits`, mock 6.5). */
function calmWaits(entries) {
	const last = [...entries].reverse().find((e) => e.kind !== 'phase');
	return !!last && last.kind === 'card' && last.card === 'calm' && last.waits === true;
}

/**
 * The trial's end offer ("After Thursday": keep going or stop) is the last
 * thing said and still open: her decision is what the agent waits on.
 */
function endOfferOpen(entries) {
	const last = [...entries].reverse().find((e) => e.kind !== 'phase');
	return !!last && last.kind === 'card' && last.card === 'end' && (last.buttons || []).some((b) => b.does === 'subscribe');
}

/**
 * Whether anything waits for her: one answer for both heads, setup's and Home's, so neither says it is working or
 * "Nothing needs you right now" beside something only she can move (N45). The plan's go-ahead (its buttons on the
 * projection card or under the latest reply), a change asking for her yes, a question in the conversation, the
 * trial's end offer, a calm card that waits on her, or the side panel's own "Waiting for you". `plan` and `change`
 * are the parts setup's head words on their own. Home's head left out the plan's go-ahead, so with no `panel.waiting`
 * (a panel the backend built on another branch, or a failed read) it said nothing needed her beside the go-ahead.
 */
export function waitsForHer({ actions, entries, panel, proj }) {
	const list = entries || [];
	const plan = !!(proj && ((proj.inline && proj.inline.buttons.length) || (proj.below && proj.below.buttons.length)));
	const change = (actions || []).some((r) => r.state === 'proposed' && r.can && r.can.approve);
	const any = plan || change || list.some((e) => e.kind === 'question' && !e.answer) || endOfferOpen(list) || calmWaits(list) || panelWaiting(panel);
	return { plan, change, any };
}

/**
 * The trial's end offer folds once it is behind her (mock 4.8, 4.9): when a
 * later day has begun in the conversation and the trial is still on, the
 * day's words and the offer become one line, the card's own `fold` with when
 * it was sent, and Show opens them again. After the trial they stay open:
 * the offer is what she reads then (5.3).
 */
function foldEndOffers(items, readOnly) {
	if (readOnly) return items;
	const out = [...items];
	const isThread = (x, kind) => x && x.type === 'thread' && x.entry && x.entry.kind === kind;
	for (let i = out.length - 1; i >= 0; i--) {
		const it = out[i];
		if (!isThread(it, 'card') || it.entry.card !== 'end' || !it.entry.fold) continue;
		if (!out.slice(i + 1).some((x) => isThread(x, 'phase'))) continue;
		let s = i;
		while (s > 0 && isThread(out[s - 1], 'agent')) s--;
		if (s > 0 && isThread(out[s - 1], 'phase')) s--;
		out.splice(s, i + 1 - s, { key: `fold-${it.entry.id}`, type: 'fold', at: it.at, line: it.entry.fold, hidden: out.slice(s, i + 1) });
	}
	return out;
}

/** A folded stretch of the conversation: one line, and Show opens it where it was. */
function Folded({ line, at, children }) {
	const [open, setOpen] = useState(false);
	if (open) return <>{children}</>;
	return (
		<div className="cp-done" data-cp="done">
			<Ico name="check" />
			<span>
				{line} <b>{tr('sentAt', 'Sent %s', dayTime(at))}</b>
			</span>
			<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" onClick={() => setOpen(true)}>
				{i18n.show || 'Show'}
			</button>
		</div>
	);
}

export function threadItems(entries) {
	return entries.map((e) => ({ key: `thread-${e.id}`, type: 'thread', at: toEpochMs(e.at), entry: e }));
}

/**
 * Setup's own events, in their order, with the stored conversation and the
 * work since merged in by time.
 */
function mergeByTime(ordered, others) {
	const rest = [...others].sort((a, b) => (a.at || 0) - (b.at || 0));
	const out = [];
	let j = 0;
	ordered.forEach((it) => {
		if (typeof it.at === 'number') {
			while (j < rest.length && (rest[j].at || 0) < it.at) out.push(rest[j++]);
		}
		out.push(it);
	});
	while (j < rest.length) out.push(rest[j++]);
	return out;
}

/** A question from the thread, as the card wants it. */
function threadQuestion(entry) {
	// Skip goes with the agent's pick, as on setup's questions (mock 4.4, 4.7, 4.9); with no pick there is nothing to skip to.
	// Skip goes with my pick; a question whose note says it needs her (mock 5.5: "No timer on this one. It needs you.")
	// has nothing to skip to.
	const needsHer = /\bneeds you\b/i.test(String(entry.timeout_note || ''));
	const pick = needsHer ? null : (entry.options || []).find((o) => o.pick);
	return {
		question: entry.question,
		why: entry.why,
		step: '',
		options: (entry.options || []).map((o) => ({ key: o.key, text: o.text, hint: o.hint, pick: !!o.pick })),
		allowElse: !!entry.allow_else,
		elseLabel: tr('somethingElse', 'Something else'),
		deadline: toEpochMs(entry.expires_at),
		skip: pick ? pick.text : null,
		skipKey: pick ? pick.key : null,
		note: entry.timeout_note || '',
	};
}

/** Questions the agent answered itself when nobody did: setup tool ids and thread question ids. */
function autoAnsweredIds(setupItems, entries) {
	const ids = new Set();
	setupItems.forEach((it, i) => {
		const next = setupItems[i + 1];
		if (it.type === 'question' && it.toolUseId && next && next.type === 'answer' && next.auto) ids.add(it.toolUseId);
	});
	entries.forEach((e) => {
		if (e.kind === 'question' && e.answer && (e.answer.auto || e.answer.via === 'timer')) ids.add(e.question_id);
	});
	return ids;
}

/** Her permission answer typed or pressed as her own thread line ("Your answer · 8:14 am": Always allow). */
function isPermitAnswer(e) {
	const t = e && e.kind === 'customer' ? String(e.text || '').trim() : '';
	return !!t && [i18n.alwaysAllow || 'Always allow', i18n.allowOnce || 'Allow once'].includes(t);
}

/** Changes whose next thread line is her answer to them: the thread draws the answer, so the change does not (mock 6.6b). */
function answeredAfterIds(entries) {
	const ids = new Set();
	entries.forEach((e, i) => {
		if (e.kind === 'action' && e.action_id && isPermitAnswer(entries[i + 1])) ids.add(String(e.action_id));
	});
	return ids;
}

/** Changes whose next thread line (after her answer, if she gave one) is an event that carries their permission line: the line goes there, once. */
function allowedAfterIds(entries, actions) {
	const ids = new Set();
	entries.forEach((e, i) => {
		const next = entries[i + 1 + (isPermitAnswer(entries[i + 1]) ? 1 : 0)];
		if (e.kind !== 'action' || !next || next.kind !== 'event' || !next.allowed) return;
		const row = actions.find((r) => String(r.id) === String(e.action_id));
		if (row && row.action_type === next.allowed.kind) ids.add(String(e.action_id));
	});
	return ids;
}

/** End offers she took: a payment line after them (#104 subscribed.ts "Subscribed to ClearPost ..."), mock 5.4. */
function subscribedEndIds(entries) {
	const ids = new Set();
	let open = null;
	for (const e of entries) {
		if (e.kind === 'card' && e.card === 'end') open = e.id;
		else if (open !== null && isSubscribedLine(e)) {
			ids.add(open);
			open = null;
		}
	}
	return ids;
}

/** End offers she has answered in her own words since (mock 5.6): the offer is still open, so its buttons give way. */
function answeredEndIds(entries) {
	const ids = new Set();
	let open = null;
	for (const e of entries) {
		if (e.kind === 'card' && e.card === 'end') open = e.id;
		else if (open !== null && e.kind === 'customer' && (e.via || 'chat') === 'chat' && !e.presses) {
			ids.add(open);
			open = null;
		}
	}
	return ids;
}

/** Her chat messages that answer the question just before them (mock 4.8: "Your answer"). Thread entry ids. */
function chatAnswerIds(entries) {
	const ids = new Set();
	entries.forEach((e, i) => {
		const q = entries[i - 1];
		if (e.kind === 'customer' && (e.via || 'chat') === 'chat' && q && q.kind === 'question' && q.answer && !q.answer.auto && q.answer.via !== 'timer' && q.answer.text === e.text) ids.add(e.id);
		// An option she picked from the email's links (not a reply in her own words): mock 4.5, T221.
		const opt = q && q.kind === 'question' && q.answer && q.answer.via === 'email' && q.answer.key ? (q.options || []).find((o) => o.key === q.answer.key) : null;
		if (e.kind === 'customer' && e.via === 'email' && opt && opt.text === e.text) ids.add(e.id);
	});
	return ids;
}

/** An option's choice without the reason after it: "The shop page. That's where people buy." -> "The shop page" (mock 4.5). */
function leadWords(text) {
	const t = String(text || '').trim();
	const m = /^(.+?)\.\s+\S/.exec(t);
	return m ? m[1] : t.replace(/\.$/, '');
}

/** Stands for her answer inside a translated sentence, so the answer alone is bold. */
const ANSWER = '\u0002';

/** "Which page should Google show? <b>The shop page</b>" (D33: her answer, plainly; mock 4.5, 5.1, 7.12) */
function answeredLine(entry, at) {
	const q = String(entry.question || '').trim();
	const a = entry.answer;
	const sep = /[.?!]$/.test(q) ? ' ' : '. ';
	if (a.auto || a.via === 'timer') {
		const mins = Math.max(1, Math.round((toEpochMs(a.at) - (at || toEpochMs(a.at))) / 60000));
		return q + sep + trPlural('noAnswerChose', mins, 'No answer after %1$s minute, so I chose %2$s', 'No answer after %1$s minutes, so I chose %2$s', mins, a.text);
	}
	const email = a.via === 'email';
	const words = email ? tr('answeredFromEmail', '%s, answered from the email', ANSWER) : ANSWER;
	const bold = a.key ? leadWords(a.text) : email ? a.text : tr('ownAnswer', 'You wrote your own answer');
	const [before, ...after] = String(words).split(ANSWER);
	return (
		<>
			{q + sep + before}
			<b>{bold}</b>
			{after.join('')}
		</>
	);
}

/** The mark an answered thread question carries: her choice a check, her own words a pen, my pick a clock (mock 4.5, 7.12). */
function answeredIcon(a) {
	if (a.auto || a.via === 'timer') return 'clock';
	return a.key ? 'check' : 'pen';
}

/** Scroll to, or open, what an agent's mention points at. */
function openRef(ref) {
	if (!ref) return;
	// A mention that points at a change's card on Results (round 4b `opens: 'results'`): that card, here or there.
	if (ref.opens === 'results' && ref.action_id) {
		const id = String(ref.action_id);
		const card = document.querySelector(`[data-wc-action="${CSS.escape(id)}"]`);
		if (card) card.scrollIntoView({ block: 'center', behavior: 'smooth' });
		else window.location.href = `${(window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/'}admin.php?page=saiap&tab=results#cp-action-${encodeURIComponent(id)}`;
		return;
	}
	// Otherwise the item's drawer (mock 7.2), over the page; closing it comes back to the mention.
	if (ref.calendar_item_id || ref.action_id) {
		openItem({ calendar_item_id: ref.calendar_item_id || null, action_id: ref.action_id || null }, document.activeElement);
	}
}

/**
 * A card's button: what it does decides whether it is a link or an action.
 * `plain`: a row's own action ("See it live", "Undo"), which sits inside the
 * row's action slot and carries no tag of its own.
 */
function CardButton({ b, plain, entryId }) {
	// `reconnect` (mock 6.4): the sign-in link went to this masked address.
	const [sentTo, setSentTo] = useState(null);
	const [publishFailed, setPublishFailed] = useState(false);
	const [retryNote, setRetryNote] = useState('');
	const undo = useUndo();
	const [pressing, guard] = useInFlight();
	const cls = plain ? 'cp-since__btn' : `cp-btn${b.style ? ` cp-btn--${b.style}` : ''}`;
	const state = b.style || '';
	const tag = plain ? {} : { 'data-cp': 'btn', 'data-cp-state': state };
	if (b.does === 'open_url' && safeHref(b.url)) {
		return <a className={cls} {...tag} href={safeHref(b.url)} target="_blank" rel="noopener noreferrer">{b.text}</a>;
	}
	if (b.does === 'subscribe') {
		const url = (window.saiapAdmin && window.saiapAdmin.checkoutUrl) || config.checkoutUrl || '';
		if (url) return <a className={cls} {...tag} href={url} target="_blank" rel="noopener noreferrer" data-saiap-upgrade="chat_card">{b.text}</a>;
	}
	if (b.does === 'manage_billing') {
		// Stripe's billing page for her own subscription, through Settings' link (D43); the invoice's page otherwise.
		const url = safeHref(config.billingPortalUrl || b.url);
		if (url) return <a className={cls} {...tag} href={url} target="_blank" rel="noopener noreferrer">{b.text}</a>;
	}
	if (b.does === 'upgrade_plan' && config.usageUpgradeUrl) {
		// Move to the next plan (mock 8.3): ClearPost opens Stripe's plan switch, and Stripe returns her to Home.
		return <a className={cls} {...tag} href={config.usageUpgradeUrl}>{b.text}</a>;
	}
	if (b.does === 'buy_usage' && config.usageSettingsUrl) {
		// Buy more usage: Settings, scrolled to the meter, where the amounts are (mock 8.4).
		return <a className={cls} {...tag} href={config.usageSettingsUrl}>{b.text}</a>;
	}
	if (b.does === 'email_support') {
		return <a className={cls} {...tag} href="mailto:support@clearpostplugin.com">{b.text}</a>;
	}
	if (b.does === 'send_steps' && /^mailto:/.test(String(b.url || ''))) {
		return <a className={cls} {...tag} href={b.url}>{b.text}</a>;
	}
	const onClick = () => {
		if (b.does === 'retry') {
			// Setup stopped (#104 round 30, mock 6.1): start it again, then show it from the top.
			// A refusal says its reason right here (the service's own words), and the
			// button stays on, so a second press is one click away, not a reload.
			setRetryNote('');
			guard(() => (config.trialNonce ? postAjax('saiap_retry_setup', config.trialNonce) : null))
				.then(() => window.location.reload())
				.catch((err) => setRetryNote(err && err.answered
					? err.message
					: (i18n.retryFailed || 'That did not go through, so setup did not start. Nothing was written to your site. Try again in a minute.')));
		}
		else if (b.does === 'publish_here') {
			// Inside her WordPress: pull, collect, report. Then the thread as it now stands.
			setPublishFailed(false);
			guard(() => postAjax('saiap_agent_publish_here', config.feedNonce, { calendar_item_id: b.calendar_item_id || '', entry_id: entryId || '' }))
				.then(() => window.location.reload())
				.catch(() => setPublishFailed(true));
		}
		else if (b.does === 'ask') {
			const box = document.querySelector('.cp-composer__textarea');
			if (box) box.focus();
		} else if (b.does === 'revert_action' && b.action_id) {
			undo.run(b.action_id);
		} else if (b.does === 'reconnect') {
			guard(() => postAjax('saiap_agent_reconnect', config.feedNonce))
				.then((res) => res && setSentTo(res.sent_to || ''))
				.catch(() => {});
		}
	};
	// A button with nothing to act on (an open_url with no address) is shown as a disabled control.
	const inert = (b.does === 'open_url' && !b.url) || (b.does === 'revert_action' && !b.action_id);
	const text = sentTo === null ? b.text : sentTo ? tr('sentTo', 'Sent to %s', sentTo) : tr('sent', 'Sent');
	const button = <button type="button" className={cls} {...tag} disabled={inert || undo.busy || pressing || sentTo !== null} onClick={onClick}>{text}</button>;
	// Calm and plain: the request may have ended after the post went live, so it never says nothing happened.
	if (publishFailed) return <>{button}<div className="cp-event" data-cp="event">{tr('publishFailed', "That didn't finish, and your post is safe. Reload this page to see where it stands, or try again in a minute.")}</div></>;
	// A refused retry keeps the button and says the service's reason, never a blind reload.
	if (retryNote) return <>{button}<div className="cp-event" data-cp="event">{retryNote}</div></>;
	return undo.note ? <>{button}{undo.note}</> : button;
}

/**
 * One press at a time (pre-launch review, 2026-10-30): a button that asks ClearPost for something is off from the
 * first press until the answer comes back, so a double click never sends it twice. `guard(fn)` gives back fn's
 * promise; a press while one is out (caught by the ref, before React draws the disabled button) gets a promise that
 * never settles, so nothing after it runs. `hold`: the control stays off after it succeeds (an answered question, an
 * undo that reloads the page), and comes back on only after a failure.
 */
function useInFlight({ hold = false } = {}) {
	const going = useRef(false);
	const [busy, setBusy] = useState(false);
	const guard = useCallback(
		(fn) => {
			if (going.current) return new Promise(() => {});
			going.current = true;
			setBusy(true);
			const done = () => {
				going.current = false;
				setBusy(false);
			};
			return Promise.resolve()
				.then(fn)
				.then(
					(res) => {
						if (!hold) done();
						return res;
					},
					(err) => {
						done();
						throw err;
					}
				);
		},
		[hold]
	);
	return [busy, guard];
}

/**
 * A card's or a reply's buttons as shown. After the trial the chat is read-only and the backend refuses the rest
 * (access_ended): only the links stay (checkout, billing, support, a page) and the sign-in link.
 */
const READ_ONLY_DOES = new Set(['subscribe', 'manage_billing', 'email_support', 'open_url', 'reconnect']);
function shownButtons(buttons) {
	return (buttons || []).filter((b) => !config.readOnly || READ_ONLY_DOES.has(b.does));
}

/**
 * Undo from the chat (a row's Undo, Revert instead): busy while it runs, the page reloads when it lands (the chat then
 * says what came off), and a refusal or a failure says so under the button, never silently (round 31).
 */
function useUndo() {
	const [busy, guard] = useInFlight({ hold: true });
	const [failed, setFailed] = useState('');
	const run = (actionId) => {
		setFailed('');
		guard(() => decideAction(actionId, 'revert'))
			.then(() => window.location.reload())
			.catch((err) => {
				setFailed((err && err.message) || i18n.undoFailed || 'The undo did not go through, so the page still has this change. Try again in a minute.');
			});
	};
	return { busy, run, note: failed ? <span className="cp-note" role="status">{failed}</span> : null };
}

/** A card cell's words: its first line, then any line under it in the smaller style ("for handmade matcha bowl"). */
function cellLines(text, style) {
	const [first, ...rest] = String(text || '').split('\n');
	return rest.length ? (
		<>
			{first}
			<br />
			<span style={style}>{rest.join(' ')}</span>
		</>
	) : (
		first
	);
}

/** The thread's cards: since, live, signal, calm and end, in the mock's shapes. */
function CardEntry({ e, kindOfAction, readOnly, answered, subscribed }) {
	const rows = e.rows || [];
	// The offer she took folds to her choice, like an answered question (mock 5.4): "After Thursday, October 1: You chose
	// to keep going, $99 a month", from the card's own title and the button she pressed.
	const took = e.card === 'end' && subscribed && !readOnly ? (e.buttons || []).find((b) => b.does === 'subscribe') : null;
	if (took) {
		const words = String(took.text || '');
		return <AskDone>{tr('youChoseTo', '%1$s: You chose to %2$s', e.title, `${words.charAt(0).toLowerCase()}${words.slice(1)}`)}</AskDone>;
	}
	// An end offer she answered in her own words while the trial is on: "Still open" in place of its buttons (mock 5.6).
	const buttons = answered && e.card === 'end' && !readOnly ? [] : shownButtons(e.buttons).map((b, i) => <CardButton key={i} b={b} entryId={e.id} />);
	switch (e.card) {
		case 'since':
			return (
				<div className="cp-since" data-cp="since" data-at={e.at || ''}>
					<div className="cp-since__head" data-cp="since.head">{linkNames(e.title, e.refs, 'h')}</div>
					{rows.map((r, i) => (
						<div key={i} className={`cp-since__row${r.state ? ` cp-since__row--${r.state}` : ''}`} data-cp="since.row" data-cp-state={r.state || ''}>
							<span className="cp-since__ico"><Ico name={r.state === 'miss' ? 'info' : r.state === 'next' ? 'clock' : 'check'} /></span>
							<div>
								<div className="cp-since__t" data-cp="since.t">{linkNames(r.text, e.refs, `t${i}`)}</div>
								{(() => {
									const allowed =
										r.allowed === 'always' && ((kindOfAction && kindOfAction(r.action_id)) || (AGENT_ACTIONS[r.kind] && AGENT_ACTIONS[r.kind].kind)) ? (
											<span className="cp-allowed" data-cp="allowed"><Ico name="check" />{tr('alwaysLabel', 'You always allow %s', (kindOfAction && kindOfAction(r.action_id)) || AGENT_ACTIONS[r.kind].kind)}</span>
										) : r.allowed === 'once' ? (
											<span className="cp-allowed" data-cp="allowed"><Ico name="check" />{i18n.allowedOnceLabel || 'You allowed this once'}</span>
										) : null;
									// The permission line sits under the reason, in its lines (mock 4.3).
									return r.detail ? (
										<div className="cp-since__why" data-cp="since.why">
											{linkNames(r.detail, e.refs, `d${i}`)}
											{allowed ? (
												<>
													<br />
													{allowed}
												</>
											) : null}
										</div>
									) : (
										allowed
									);
								})()}
							</div>
							<span className="cp-since__act" data-cp="since.act">
								{shownButtons(r.buttons).map((b, bi) => <CardButton key={bi} b={b} plain />)}
							</span>
						</div>
					))}
					{e.foot || buttons.length ? <div className="cp-since__foot" data-cp="since.foot">{linkNames(e.foot, e.refs, 'f')}{buttons}</div> : null}
				</div>
			);
		case 'live':
			return (
				<div className="cp-live" data-cp="live">
					<div className="cp-live__head" data-cp="live.head">
						<Ico name="check" />
						<b>{linkNames(e.title, e.refs, 'h')}</b>
						{e.source ? <span className="cp-src" data-cp="src">{linkNames(e.source, e.refs, 's')}</span> : null}
					</div>
					<ul>
						{rows.map((r, i) => (
							<li key={i} data-cp="live.row">
								{Array.isArray(r.cells) && r.cells.length ? r.cells.map((c, k) => <span key={k}>{c}</span>) : <span>{r.text}</span>}
							</li>
						))}
					</ul>
					{buttons.length ? <div className="cp-live__foot">{buttons}</div> : null}
				</div>
			);
		case 'signal':
			return (
				<div className="cp-sig" data-cp="sig">
					<div className="cp-sig__head">
						<h5 data-cp="sig.title">{linkNames(e.title, e.refs, 'h')}</h5>
						{e.source ? <span className="cp-src" data-cp="src">{linkNames(e.source, e.refs, 's')}</span> : null}
					</div>
					<table>
						<tbody>
							{rows.map((r, i) => (
								<tr key={i} data-cp="table.row">
									{Array.isArray(r.cells) && r.cells.length ? (
										r.head ? (
											r.cells.map((c, k) => <th key={k}>{cellLines(c, { textTransform: 'none', letterSpacing: 0, fontWeight: 400 })}</th>)
										) : (
											r.cells.map((c, k) => (
												<td key={k} className={k === 1 ? 'n was' : k === 2 ? 'n' : k === r.cells.length - 1 ? 'read' : ''}>
													{k === r.cells.length - 1 && r.tag && r.tag.text ? (
														<>
															<Pill badge={r.tag} />
															<br />
														</>
													) : null}
													{cellLines(c, { color: 'var(--cp-muted)', fontSize: 12 })}
												</td>
											))
										)
									) : (
										<td>
											{r.text} <Pill badge={r.tag} />
										</td>
									)}
								</tr>
							))}
						</tbody>
					</table>
					{e.chart ? <SignalChart chart={e.chart} /> : null}
					{e.foot ? <div className="cp-sig__foot" data-cp="sig.foot"><Ico name="info" /><span>{linkNames(e.foot, e.refs, 'f')}</span></div> : null}
					{buttons.length ? <div className="cp-actions">{buttons}</div> : null}
				</div>
			);
		case 'calm':
			return (
				<>
					<div className="cp-calm" data-cp="calm">
						{rows.map((r, i) => {
							const own = shownButtons(r.buttons).map((b, k) => <CardButton key={k} b={b} />);
							// Label and words in two columns, a line's own button under its words (mock 6.1 to 6.5).
							return Array.isArray(r.cells) && r.cells.length === 2 ? (
								<div key={i} className="cp-calm__row" data-cp="calm.row">
									<span>{r.cells[0]}</span>
									<span>
										{calmWords(r.cells[0], r.cells[1], e.refs)}
										{own.length ? <div style={{ marginTop: 6 }}>{own}</div> : null}
									</span>
								</div>
							) : (
								<div key={i} className="cp-calm__row cp-calm__row--one" data-cp="calm.row">{r.text}</div>
							);
						})}
						{e.foot || (buttons.length && e.foot !== null) ? (
							<div className="cp-calm__foot" data-cp="calm.foot">
								{buttons}
								{e.foot ? <span className="cp-right">{e.foot}</span> : null}
							</div>
						) : null}
					</div>
					{/* With no foot at all, the buttons follow the card (mock 6.5). */}
					{!e.foot && e.foot === null && buttons.length ? <div className="cp-actions">{buttons}</div> : null}
				</>
			);
		case 'end': {
			const groups = [];
			rows.forEach((r) => {
				const g = r.group || '';
				if (!groups.length || groups[groups.length - 1].name !== g) groups.push({ name: g, rows: [] });
				groups[groups.length - 1].rows.push(r);
			});
			return (
				<div className="cp-endoffer" data-cp="end">
					<div className="cp-endoffer__head">
						<h5 data-cp="end.title">{e.title}</h5>
						{e.source ? <span className="cp-src" data-cp="src">{e.source}</span> : null}
					</div>
					<div className="cp-endoffer__cols">
						{groups.map((g, gi) => (
							<div key={gi} className={`cp-endoffer__col cp-endoffer__col--${gi === 0 ? 'go' : 'stop'}`}>
								{g.name ? <h6 data-cp="end.colh">{g.name}</h6> : null}
								<ul>{g.rows.map((r, i) => <EndRow key={i} text={r.text} go={gi === 0} />)}</ul>
							</div>
						))}
					</div>
					{readOnly && config.trialEndedAt ? (
						// After the trial the offer is history: what it was open until, in place of its buttons (mock 5.3).
						<div className="cp-endoffer__price" data-cp="end.price">
							<span className="cp-proj__wait" data-cp="proj.wait">
								{tr('openUntil', 'Open until the end of %s', fmtWeekday(config.trialEndedAt * 1000))}
							</span>
						</div>
					) : buttons.length ? (
						<div className="cp-endoffer__price" data-cp="end.price">{buttons}</div>
					) : (
						// Answered while the trial is on (her "Not now"): the offer is still open (mock 5.6).
						<div className="cp-endoffer__price" data-cp="end.price">
							<span className="cp-proj__wait" data-cp="proj.wait">{i18n.stillOpen || 'Still open'}</span>
						</div>
					)}
					{e.foot && !readOnly && !answered ? <div className="cp-endoffer__fine" data-cp="end.fine">{e.foot}</div> : null}
				</div>
			);
		}
		default:
			return null;
	}
}

/**
 * A row of the end-of-trial card. The rows are a grid: on the "keep going"
 * side the date ("Oct 2", "To Oct 24") in its own narrow column, on the "stop"
 * side a small mark, then the words.
 */
function EndRow({ text, go }) {
	const m = go ? /^((?:To )?[A-Z][a-z]{2} \d{1,2}) (.+)$/.exec(text || '') : null;
	return (
		<li data-cp="end.row">
			{go ? <span className="d">{m ? m[1] : ''}</span> : <Ico name="clock" />}
			<span>{m ? m[2] : text}</span>
		</li>
	);
}

/**
 * Where the plan's go-ahead stands. The newest projection keeps the buttons nobody has pressed yet; they sit on
 * its card while it is the last thing said, and move under the latest reply once the conversation goes on (the
 * card then says so). A newer projection replaces an older one. Once the target is set, none are left.
 */
export function projectionControls(entries, panel, setupAsking) {
	const projs = entries.filter((e) => e.kind === 'projection');
	const out = { wait: {}, inline: null, below: null };
	if (!projs.length) return out;
	const latest = projs[projs.length - 1];
	// Set: the panel holds the target, or the conversation has the backend's own record of it after this card.
	const targetSet = !!(panel && panel.target) ||
		entries.some((e) => e.kind === 'event' && /^You set the target/.test(String(e.text || '')) && toEpochMs(e.at) >= toEpochMs(latest.at));
	projs.forEach((p) => {
		if (p !== latest) out.wait[p.id] = i18n.projReplaced || 'Replaced by the change below';
	});
	if (targetSet) {
		out.wait[latest.id] = i18n.projTargetSet || 'Target set. Your plan is under way.';
		return out;
	}
	const pressed = new Set(
		entries.filter((e) => e.kind === 'customer' && e.presses && String(e.presses.entry_id) === String(latest.id)).map((e) => e.presses.does)
	);
	const left = (latest.buttons || []).filter((b) => !pressed.has(b.does));
	const after = entries.filter((e) => toEpochMs(e.at) > toEpochMs(latest.at) || (e.id > latest.id && e.kind !== 'projection'));
	if (!after.length) {
		out.inline = { id: latest.id, buttons: left };
		return out;
	}
	out.wait[latest.id] = i18n.projWaitBelow || 'Waiting for your go-ahead below';
	// A question the agent asked after it is answered first: in the conversation, or setup's own (mock 2.10).
	if (!setupAsking && !after.some((e) => e.kind === 'question' && !e.answer)) out.below = { id: latest.id, buttons: left };
	return out;
}

/** The plan's go-ahead under the latest reply, once the conversation has gone on past the projection. */
function BelowControls({ proj, press }) {
	if (!proj || !proj.below || !proj.below.buttons.length) return null;
	const id = proj.below.id;
	return (
		<div className="cp-actions">
			{proj.below.buttons.map((b, i) => <PressButton key={i} b={b} onPress={press ? (x) => press({ does: x.does, entry_id: id }) : null} />)}
		</div>
	);
}

/** A button the agent acts on, or a plain one. */
function PressButton({ b, onPress }) {
	const cls = `cp-btn${b.style ? ` cp-btn--${b.style}` : ''}`;
	const [busy, guard] = useInFlight();
	return (
		<button type="button" className={cls} data-cp="btn" data-cp-state={b.style || ''} disabled={!onPress || busy} onClick={() => onPress && guard(() => onPress(b)).catch(() => {})}>
			{b.does === 'undo_plan_change' ? <Ico name="undo" /> : null}
			{b.text}
		</button>
	);
}

/**
 * One stored entry of the conversation. ctx: { send, actionRow(action_id),
 * startElse (question_id whose Something else box opens) }.
 */
export function renderThreadEntry(item, ctx) {
	const e = item.entry;
	switch (e.kind) {
		case 'phase':
			return <Phase key={item.key}>{e.label}</Phase>;
		case 'agent': {
			// Buttons under the words (mock 5.3). After the trial only the links stay (shownButtons): subscribe is how she picks up again.
			const words = (
				<AgentEntry
					key={item.key}
					entry={e}
					onRef={openRef}
					actions={shownButtons(e.buttons).map((b, i) => <CardButton key={i} b={b} />)}
				/>
			);
			// The changes this reply asks about, their cards under its words (cardPlaceIds).
			const asked = ctx.actionRow && ctx.cardAt ? [...ctx.cardAt].filter(([, at]) => at === e.id).map(([id]) => ctx.actionRow(id, `${item.key}-card-${id}`)).filter(Boolean) : [];
			return asked.length ? <React.Fragment key={item.key}>{words}{asked}</React.Fragment> : words;
		}
		case 'customer': {
			// A changed answer (round 3a `answers.changed`): say so, and whether it overrides my pick.
			const changed = e.answers && e.answers.changed;
			const label =
				e.label ||
				(changed
					? ctx.autoIds && ctx.autoIds.has(e.answers.question_id)
						? i18n.changedAfterPick || 'Changed answer, after my pick'
						: i18n.changedAnswer || 'Changed answer'
					: e.via === 'email'
						? ctx.answerIds && ctx.answerIds.has(e.id)
							? `${i18n.answerFromEmail || 'Your answer, from the email'} · ${clockTime(item.at)}`
							: `${tr('repliedByEmail', 'Replied by email')} · ${clockTime(item.at)}`
						: ctx.answerIds && ctx.answerIds.has(e.id)
							? i18n.yourAnswer || 'Your answer'
							: '');
			// Words written while the agent is mid-step wait for the step to end.
			const note = e.queued
				? i18n.queuedNote || 'Kept in your WordPress. It sends when ClearPost is back.'
				: ctx.waitingKey === item.key ? i18n.readNext || "I'll read this as soon as this step finishes" : '';
			// Asked about one change (from Results or a drawer): the change rides above her words (mock 7.4).
			const about =
				!label && e.about && e.about.label ? (
					<span className="cp-you-ctx" data-cp="ctx">
						<Ico name={e.about.calendar_item_id ? 'doc' : 'wrench'} />
						{e.about.label}
					</span>
				) : null;
			return <You key={item.key} label={about || label} text={e.text} note={note} />;
		}
		case 'event': {
			// What it reports ran under a permission: that line follows it (mock 4.3, 4.8).
			const a = e.allowed && AGENT_ACTIONS[e.allowed.kind] ? e.allowed : null;
			// A pill after its words ("You set the target: ... Estimate", mock 5.5).
			const tag = e.tag && e.tag.text ? (
				<>
					{' \u00a0'}
					<Pill badge={e.tag} />
				</>
			) : null;
			const words = linkNames(e.text, e.refs, 'e');
			if (!a) return <Event key={item.key}>{words}{tag}</Event>;
			// On the event's own line, after its words (mock 4.1c, 5.1).
			return (
				<Event key={item.key}>
					{words}{' '}
					<span className="cp-allowed" data-cp="allowed">
						<Ico name="check" />
						{a.how === 'always'
							? tr('alwaysLabel', 'You always allow %s', AGENT_ACTIONS[a.kind].kind)
							: i18n.allowedOnceLabel || 'You allowed this once'}
					</span>
				</Event>
			);
		}
		case 'work':
			return (
				<Work key={item.key}>
					{(e.rows || []).map((r, i) => (
						<WorkRow
							key={i}
							icon="doc"
							more={r.more}
							label={linkNames(r.label, e.refs, `w${i}`)}
							meta={
								r.meta ||
								// With no detail, the permission it ran under takes the right-hand slot (mock 6.4b).
								(r.allowed && AGENT_ACTIONS[r.allowed.kind] ? (
									<span className="cp-allowed" data-cp="allowed">
										<Ico name="check" />
										{r.allowed.how === 'always'
											? tr('alwaysLabel', 'You always allow %s', AGENT_ACTIONS[r.allowed.kind].kind)
											: i18n.allowedOnceLabel || 'You allowed this once'}
									</span>
								) : (
									''
								))
							}
							sub={r.sub || ''}
							state={r.state || 'done'}
						/>
					))}
				</Work>
			);
		case 'question':
			if (e.answer) {
				// Own words are not changed from here; an option can be.
				const change = ctx.changeAnswer && e.answer.key ? (a) => ctx.changeAnswer(e.question_id, a) : null;
				return (
					<DoneQuestion
						key={item.key}
						line={answeredLine(e, item.at)}
						icon={answeredIcon(e.answer)}
						card={change ? { ...threadQuestion(e), deadline: null } : null}
						onChange={change}
					/>
				);
			}
			if (!ctx.send) return null;
			return (
				<AskCard
					key={item.key}
					q={threadQuestion(e)}
					startOpen={ctx.startElse === e.question_id}
					onSubmit={({ key, text }) => ctx.send({ text, question_id: e.question_id, key: key || '' })}
				/>
			);
		case 'action':
			// Drawn once, at the last entry that places it (a later reply may ask about it).
			if (ctx.cardAt && ctx.cardAt.has(String(e.action_id)) && ctx.cardAt.get(String(e.action_id)) !== e.id) return null;
			return ctx.actionRow ? ctx.actionRow(e.action_id, item.key) : null;
		case 'card':
			return <CardEntry key={item.key} e={e} kindOfAction={ctx.kindOfAction} readOnly={!!config.readOnly} answered={!!(ctx.answeredEnds && ctx.answeredEnds.has(e.id))} subscribed={!!(ctx.subscribedEnds && ctx.subscribedEnds.has(e.id))} />;
		case 'projection': {
			const pc = ctx.proj || { wait: {}, inline: null };
			const inline = pc.inline && pc.inline.id === e.id && pc.inline.buttons.length
				? pc.inline.buttons.map((b, i) => <PressButton key={i} b={b} onPress={ctx.press ? (x) => ctx.press({ does: x.does, entry_id: e.id }) : null} />)
				: null;
			return <ProjectionEntry key={item.key} e={e} at={item.at} wait={pc.wait[e.id]} actions={inline} customerValue={ctx.panel && ctx.panel.customer_value} valueWords={ctx.panel && ctx.panel.value_words} />;
		}
		default:
			return null;
	}
}

/**
 * Change it from the waiting email (&cp_change=<action id>, sent here by the backend's signed link, emailApprove.ts).
 * The plugin cannot see that check, so the param alone is trusted only as far as the card itself: once the thread
 * and the feed are read, and only for a card still waiting in her own feed that she has not pressed Change it on,
 * the chat's own Change it (the same press as her click, nothing on her site changes), then the card in view and
 * the cursor in the reply box. The query is taken off the address first, so a reload presses nothing.
 */
function useEmailChange(agent, actions, feedRead) {
	const done = useRef(false);
	const id = useMemo(() => new URLSearchParams(window.location.search).get('cp_change') || '', []);
	const { threadLoaded, entries, press } = agent;
	useEffect(() => {
		if (done.current || !id || !threadLoaded || !feedRead) return;
		done.current = true;
		const url = new URL(window.location.href);
		url.searchParams.delete('cp_change');
		window.history.replaceState(null, '', url.toString());
		const show = () =>
			setTimeout(() => {
				const card = document.querySelector(`.cp-wi[data-action-id="${id.replace(/["\\]/g, '')}"]`);
				if (card) {
					card.scrollIntoView({ block: 'center' });
					card.classList.add('cp-wi--hl');
					setTimeout(() => card.classList.remove('cp-wi--hl'), 2000);
				}
				const box = document.querySelector('.cp-composer__textarea');
				if (box) box.focus({ preventScroll: true });
			}, 0);
		const row = (actions || []).find((r) => String(r.id) === id);
		const pressed = (entries || []).some((e) => e.kind === 'customer' && e.presses && e.presses.does === 'change_it' && String(e.presses.action_id) === id);
		// After the trial nothing is pressed for her (the backend refuses it, access_ended): the card is only shown.
		if (row && row.state === 'proposed' && !pressed && !config.readOnly) press({ does: 'change_it', action_id: id }).then(show, show);
		else show();
	}, [id, threadLoaded, feedRead, actions, entries, press]);
}

/** The action types of a Results kind ("9 page rewrites" are update_post and rewrite_meta). */
const KIND_TYPES = {
	page_rewrite: ['update_post', 'rewrite_meta'],
	post: ['generate_post'],
	links: ['add_inbound_links'],
	photos: ['describe_photos'],
	drafts: ['trash_draft'],
};

/**
 * The waiting changes a link from Results asks for (&cp_waiting=<kind|all>, Christian 2026-10-28: "go directly to the
 * items where I'm needed"): the ids of those still waiting, of that kind (all of them for `all`), oldest first. None of
 * that kind waits any more: none, and the chat opens as it always does. Pure.
 */
function waitingOfKind(actions, kind) {
	const waiting = (actions || []).filter((r) => r.state === 'proposed');
	const types = KIND_TYPES[kind];
	return (types ? waiting.filter((r) => types.includes(r.action_type)) : waiting)
		.slice()
		.sort((a, b) => (toEpochMs(a.created_at) || 0) - (toEpochMs(b.created_at) || 0))
		.map((r) => String(r.id));
}

/**
 * Opened from a count on Results (&cp_waiting=): once the feed is read, those cards are marked for a moment; the
 * thread opens at the first (DashboardChat's anchor). The query is taken off the address, so a reload marks nothing.
 */
function useWaitingLink(actions, ready) {
	const done = useRef(false);
	const kind = useMemo(() => new URLSearchParams(window.location.search).get('cp_waiting') || '', []);
	useEffect(() => {
		if (done.current || !kind || !ready) return;
		done.current = true;
		const url = new URL(window.location.href);
		url.searchParams.delete('cp_waiting');
		window.history.replaceState(null, '', url.toString());
		const ids = waitingOfKind(actions, kind);
		// The cards draw a moment after the thread and the feed are read: look for them for up to two seconds.
		let tries = 0;
		const mark = () => {
			const cards = ids.map((id) => document.querySelector(`.cp-wi[data-action-id="${id.replace(/["\\]/g, '')}"]`)).filter(Boolean);
			if (!cards.length && tries++ < 20) {
				setTimeout(mark, 100);
				return;
			}
			cards.forEach((c) => c.classList.add('cp-wi--hl'));
			setTimeout(() => cards.forEach((c) => c.classList.remove('cp-wi--hl')), 3000);
		};
		// No cleanup: the feed's next read must not cancel the mark's own end (it runs once, `done`).
		setTimeout(mark, 0);
	}, [kind, ready, actions]);
	return kind;
}

/**
 * An answer from an email link: send it once the question is loaded, or open
 * its Something else box. The link's query is then taken off the address.
 */
function useEmailAnswer(entries, threadLoaded, send) {
	const done = useRef(false);
	const [linkError, setLinkError] = useState('');
	const ask = config.emailAnswer;
	useEffect(() => {
		if (done.current || !ask || !threadLoaded) return;
		done.current = true;
		const url = new URL(window.location.href);
		['cp_q', 'cp_a', 'cp_else', 'cp_exp', 'cp_sig'].forEach((k) => url.searchParams.delete(k));
		window.history.replaceState(null, '', url.toString());
		const q = entries.find((e) => e.kind === 'question' && e.question_id === ask.question_id);
		// After the trial an answer link sends nothing (the backend refuses it, access_ended); the pause bar says why.
		if (!q || q.answer || ask.else || !ask.key || config.readOnly) return;
		const opt = (q.options || []).find((o) => o.key === ask.key);
		if (!opt) return;
		// The link's signature goes back with it; the backend refuses a link that
		// is not ours, not this question's or out of date, and writes nothing.
		send({ text: opt.text, question_id: q.question_id, key: opt.key, via: 'email', exp: ask.exp || '', sig: ask.sig || '' }).catch((err) => {
			setLinkError(
				err && err.code === 'link_expired'
					? i18n.linkExpired || 'That link in the email has expired, so nothing was sent. Answer here instead.'
					: i18n.linkRefused || "That link in the email didn't work for this site, so nothing was sent. Answer here instead."
			);
		});
	}, [threadLoaded, entries, ask, send]);
	return { startElse: ask && ask.else ? ask.question_id : null, linkError };
}

/**
 * A stream that connects and then sends nothing. Same rule as the old setup
 * loader in dashboard.php: ten minutes after setup was triggered, stop
 * waiting. Once steps have arrived, the same ten minutes run from the last
 * one, so a run that stalls halfway is caught too. The grace keeps a fresh
 * connection (a reload, a Retry) from being declared stalled before the
 * backend has had a chance to replay anything.
 */
const SILENT_TIMEOUT_MS = (parseInt(config.setupTimeoutMinutes, 10) || 10) * 60 * 1000;
const SILENT_GRACE_MS = 30 * 1000;
const SETUP_STARTED_AT = config.setupTriggeredAt ? config.setupTriggeredAt * 1000 : Date.now();

function formatElapsed(ms) {
	const total = Math.max(0, Math.floor(ms / 1000));
	const m = Math.floor(total / 60);
	const sec = total % 60;
	return `${m}:${sec < 10 ? '0' : ''}${sec}`;
}

/** Same event the old loader sent (`setup_timeout`), so the stall is counted. */
function trackStall(kind) {
	const admin = window.saiapAdmin;
	if (!admin || !admin.ajaxurl || !admin.trialNonce) return;
	const body = new URLSearchParams();
	body.set('action', 'saiap_track_setup_event');
	body.set('nonce', admin.trialNonce);
	body.set('event_name', 'setup_timeout');
	body.set('event_params', JSON.stringify({ kind }));
	fetch(admin.ajaxurl, { method: 'POST', credentials: 'same-origin', body }).catch(() => {});
}

/** "4s", "1m 04s": how long a row has been running, as the rows after it say it. */
function ranFor(ms) {
	const total = Math.max(0, Math.floor(ms / 1000));
	const m = Math.floor(total / 60);
	const s = total % 60;
	return m ? tr('ranMinSec', '%1$sm %2$ss', m, s < 10 ? `0${s}` : String(s)) : tr('ranSec', '%ss', s);
}

/** The row shows until anything is in the chat (the agent's first words or its first step), and never once setup stopped. */
export function gettingStartedShown(thread, model, stalled) {
	return thread.length === 0 && !model.currentText && !stalled;
}

/**
 * The first seconds after Start, before the first step (Christian, 2026-11-19): a work row like the ones that follow
 * it, counting quietly, with what's safe under it; after 10 seconds, that some hosts take a little longer.
 */
export function GettingStarted({ domain, startedAt, nowMs }) {
	const ran = Math.max(0, nowMs - startedAt);
	return (
		<Work>
			<WorkRow
				icon="globe"
				label={domain ? tr('gettingStartedOn', 'Getting started on %s', domain) : tr('statusGettingStarted', 'Getting started')}
				meta={ranFor(ran)}
				state="live"
				sub={ran >= 10 * 1000 ? tr('stillConnecting', 'Still connecting. Some hosts take a little longer.') : tr('safeWhileReading', 'Nothing changes on your site while I read it.')}
			/>
		</Work>
	);
}

/**
 * Setup's head: what the agent is doing, in a word or three, and the clock. While setup works it says the step it is
 * on ("Reading your site", "Building your plan"), as the mock draws it (1.7, 2.4), even when a question waits in the
 * chat (Off limits waits with no timer while setup carries on): only setup's own open question, the plan's go-ahead,
 * a change asking for her yes, or a stop changes it. `herTurn` is waitsForHer's answer; Home's head reads its `any`,
 * setup's only `plan`. `meta` and `metaShort` are functions of the time: the head re-renders on its own every second
 * (Tick), the rest of the chat does not. Pure, exported for scripts/test-agent-surface.js.
 */
export function setupHead({ model, panel, actions, stalled, cardOpen, waiting, herTurn, hasActivity, headDeadline, nowMs = Date.now() }) {
	const started = clockTime(SETUP_STARTED_AT);
	const clockStarted = (n) => tr('startedAt', '%1$s \u00b7 started %2$s', clockTime(n), started);
	let status = TURN_STATUS[model.currentTurn] || i18n.statusWorking || 'Working';
	// Reading through WordPress after the site turned the outside read away (mock 1.8b).
	if (model.currentTurn === 1 && model.items.some((it) => it.type === 'tool' && it.detour)) status = i18n.statusReadingWp || 'Reading your site from WordPress';
	// The first piece of work names its page (mock 3.1: "Fixing your Matcha Bowls page"), from the side panel's own
	// "First piece of work" section (#104 round 27).
	const firstPiece = model.currentTurn === 4 && panel && Array.isArray(panel.sections)
		? panel.sections.find((x) => x.id === 'first_piece_of_work') : null;
	if (firstPiece && /^Fixing /.test(String(firstPiece.sub || ''))) status = String(firstPiece.sub).split('.')[0];
	// A step done and the next not yet begun: say what finished.
	const turnDone = model.turns.some((t) => t.turn === model.currentTurn && t.complete);
	let dot = 'live';
	if (turnDone && TURN_DONE[model.currentTurn]) {
		status = TURN_DONE[model.currentTurn];
		dot = 'done';
	}
	// A draft that failed: the head stops saying it is working (pageFixFlow.ts), as the card and the chat do.
	if (firstPiece && firstPiece.badge && firstPiece.badge.text === 'Trying again') {
		status = i18n.statusTryingAgain || 'Trying again within the hour';
		dot = 'wait';
	}
	// The plan is being written (submit_calendar running): building it, or building it again after an earlier
	// version stopped part way (mock 2.4, 2.5).
	const planCalls = model.items.filter((it) => it.type === 'tool' && it.toolName === 'submit_calendar');
	const planRun = planCalls.length && planCalls[planCalls.length - 1].status === 'running' ? planCalls[planCalls.length - 1] : null;
	if (planRun) {
		status = planCalls.length > 1 ? i18n.statusRebuilding || 'Rebuilding your plan' : i18n.statusBuilding || 'Building your plan';
	}
	let meta = clockStarted;
	// On a phone the head keeps only the clock, or where the questions are.
	let metaShort = (n) => clockTime(n);
	if (stalled) {
		status = i18n.statusStopped || 'Stopped';
		dot = 'idle';
		meta = (n) => clockTime(n);
		// Setup said when it tries again by itself (#104 setupRetry.ts, mock 6.1).
		const retryAt = model.terminal?.kind === 'error' ? toEpochMs(model.terminal.data && model.terminal.data.retry_at) : null;
		if (retryAt && retryAt > nowMs) {
			const retrying = tr('retryingAt', 'Trying again by myself at %s', clockTime(retryAt).replace(/\s?[AP]M$/i, ''));
			meta = () => retrying;
			metaShort = meta;
		}
	} else if (cardOpen) {
		const step = questionStep(model.pendingQuestion);
		status = i18n.statusWaiting || 'Waiting for you';
		dot = 'wait';
		// The head's clock is the time now, as everywhere else in the head (mock 2.10, 3.5).
		meta = (n) =>
			headDeadline && headDeadline > n
				? `${clockTime(n)} \u00b7 ${tr('continueWithout', "I'll continue without it in %s", countdown(headDeadline - n))}`
				: step
					? `${step} \u00b7 ${clockTime(n)}`
					: clockStarted(n);
		if (step) {
			const count = questionStep(model.pendingQuestion, 'count');
			metaShort = () => count;
		}
	} else if (waiting.goAhead) {
		// The conversation went on past a waiting change; its go-ahead stays on its card.
		status = i18n.statusGoAhead || 'Waiting for your go-ahead';
		dot = 'wait';
		meta = clockStarted;
	} else if (actions.some((r) => r.state === 'proposed' && r.can && r.can.approve)) {
		// The first piece of work is ready and waits for a yes.
		const ready = actions.find((r) => r.state === 'proposed' && r.can && r.can.approve);
		dot = 'wait';
		if (ready.replaces) {
			// A new version she asked for: it waits on her go-ahead, and the clock is the time now (mock 3.5a).
			status = i18n.statusGoAhead || 'Waiting for your go-ahead';
			meta = clockStarted;
		} else {
			status = i18n.statusWaiting || 'Waiting for you';
			const readyLine = tr('startedAt', '%1$s \u00b7 started %2$s', tr('readyAt', 'Ready at %s', clockTime(toEpochMs(ready.created_at) || nowMs)), started);
			meta = () => readyLine;
		}
	} else if (actions.some((r) => r.state === 'collecting')) {
		// Allowed, and waiting for her site to pick it up (site-collect.php, mock 3.6b): nothing is hers to do.
		status = i18n.statusSiteWaits || 'Waiting for your site';
		dot = 'wait';
		meta = clockStarted;
	} else if (herTurn.plan) {
		// The plan waits for a go-ahead.
		status = i18n.statusGoAhead || 'Waiting for your go-ahead';
		dot = 'wait';
	} else if (model.currentTurn === 4 && actions.some((r) => r.state === 'executed')) {
		// The first piece of work is on the site.
		status = i18n.statusFirstLive || 'Your first fix is live';
		dot = 'done';
	} else if (model.terminal?.kind === 'complete') {
		status = i18n.statusFinished || 'Setup finished';
		dot = 'done';
		const finishedLine = clockStarted(model.terminal.at || nowMs);
		meta = () => finishedLine;
	} else if (!hasActivity) {
		// The first seconds after Start: under way, with the same live dot as reading (Christian, 2026-11-19).
		status = tr('statusGettingStarted', 'Getting started');
		const startedLine = tr('startedOnly', 'started %s', started);
		meta = () => startedLine;
		metaShort = meta;
	}

	return { status, dot, meta, metaShort };
}

function SetupStream() {
	const [token, setToken] = useState('');
	const [apiBase, setApiBase] = useState(config.apiBase || '');
	const [domain, setDomain] = useState(config.domain || '');
	const [initError, setInitError] = useState('');
	// The seq of the last question the customer answered here. A revision
	// round sends a new ask_user_question with a new seq, which re-opens the
	// gate on its own.
	const [lastAnsweredSeq, setLastAnsweredSeq] = useState(null);

	useEffect(() => {
		let cancelled = false;
		fetchStreamToken()
			.then((res) => {
				if (cancelled) return;
				setToken(res.token);
				if (res.apiBase) setApiBase(res.apiBase);
				if (res.domain) setDomain(res.domain);
			})
			.catch((err) => {
				if (!cancelled) setInitError(err.message || 'Failed to connect');
			});
		return () => {
			cancelled = true;
		};
	}, []);

	// Retry after a stall: drop the token, which closes the stream, then open a
	// new one with a fresh token. A real reconnect, not a reload.
	const [connectStartedAt, setConnectStartedAt] = useState(() => Date.now());
	const retryConnection = useCallback(() => {
		setToken('');
		setInitError('');
		setConnectStartedAt(Date.now());
		fetchStreamToken()
			.then((res) => {
				setToken(res.token);
				if (res.apiBase) setApiBase(res.apiBase);
				if (res.domain) setDomain(res.domain);
			})
			.catch((err) => setInitError(err.message || 'Failed to connect'));
	}, []);

	const handleTerminal = useCallback((type) => {
		// Once the session completes, reload the dashboard so the PHP-rendered
		// calendar view replaces this stream UI with the populated calendar.
		//
		// First tell WordPress setup is done. Without this the PHP gate keeps
		// rendering the stream until the first post lands in WordPress (or 15
		// minutes pass), and the dashboard it finally shows reads "0 Posts
		// Generated" while the post is still on its way.
		if (type === 'session_complete') {
			try {
				const body = new URLSearchParams();
				body.set('action', 'saiap_mark_setup_completed');
				body.set('nonce', config.nonce || '');
				fetch(config.ajaxurl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString(),
				}).catch((err) => {
					console.warn('[setup-stream] mark_setup_completed failed:', err);
				});
			} catch (err) {
				console.warn('[setup-stream] mark_setup_completed threw:', err);
			}
			setTimeout(() => {
				window.location.reload();
			}, 1800);
		}
	}, []);

	const { model, connState } = useSetupStream({
		apiBase,
		domain,
		token,
		onTerminal: handleTerminal,
	});

	const agent = useAgentContext({ pollMs: 15 * 1000 });
	const { startElse, linkError } = useEmailAnswer(agent.entries, agent.threadLoaded, agent.send);
	// The plan finished building (or building again): the calendar under the chat draws it (mock 2.6, 2.4 to 2.5).
	const plansBuilt = model.items.filter((it) => it.type === 'tool' && it.toolName === 'submit_calendar' && it.status === 'complete').length;
	useEffect(() => {
		if (plansBuilt) reloadCalendar();
	}, [plansBuilt]);
	// While the plan is being written the calendar fills in as it goes (mock 2.4: "15 of 31 built on my pick"): read it
	// when the writing starts and every 10 seconds until it ends.
	const planWriting = model.items.some((it) => it.type === 'tool' && it.toolName === 'submit_calendar' && it.status === 'running');
	// N47: while setup runs or the plan is written, a calendar read that fails keeps the building view and retries
	// quietly (dashboard.js saiapCalendarFailureStep); it never draws the red error.
	const setupLive = !model.terminal || planWriting;
	useEffect(() => {
		window.saiapSetupLive = setupLive;
	}, [setupLive]);
	useEffect(() => {
		if (!planWriting) return undefined;
		reloadCalendar();
		const id = setInterval(reloadCalendar, 10000);
		return () => clearInterval(id);
	}, [planWriting]);
	// An answer (hers, or the timer's going with the pick) changes the understanding card at once (mock 1.7: "Not
	// answered", "My guess"), so the card is read again when one lands, not at the next 15-second poll.
	const answersSeen = model.items.filter((it) => it.type === 'answer').length;
	const retryAgent = agent.retry;
	// The same when setup moves on (a new step, a question asked or let go, the plan built, the end): the side panel
	// changes with it ("Set this as our target and start" leads straight into the first piece), so it is read now, not
	// at the next 15-second poll. One read at a time (agent.retry).
	const turnNow = model.currentTurn;
	const asking = !!model.pendingQuestion;
	const ended = !!model.terminal;
	useEffect(() => {
		if (answersSeen || turnNow || asking || plansBuilt || ended) retryAgent();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [answersSeen, turnNow, asking, plansBuilt, ended]);

	// The Site Agent's changes start during setup (the first page fix asks for
	// permission before setup ends), so the setup chat reads its feed too.
	const [actions, setActions] = useState([]);
	const [perms, setPerms] = useState([]);
	const loadActions = useCallback(() => {
		postAjax('saiap_work_feed_load', config.feedNonce, { limit: 50 })
			.then((res) => {
				setActions(Array.isArray(res.actions) ? res.actions : []);
				setPerms(Array.isArray(res.permissions) ? res.permissions : []);
			})
			.catch(() => {});
	}, []);
	useEffect(() => {
		loadActions();
		const id = setInterval(() => {
			if (!document.hidden) loadActions();
		}, 15 * 1000);
		return () => clearInterval(id);
	}, [loadActions]);
	// New words in the thread usually come with a change (version 2 of the page fix after she asked for one, mock
	// 3.5a): read the feed again then, not only every 15 seconds.
	const entryCount = agent.entries.length;
	const seenEntries = useRef(entryCount);
	useEffect(() => {
		if (entryCount > seenEntries.current) loadActions();
		seenEntries.current = entryCount;
	}, [entryCount, loadActions]);
	const listenAfter = agent.listen;
	const onDecided = useCallback((decided, state, choice) => {
		setActions((prev) => applyDecision(prev, decided, state, choice));
		reloadCalendar();
		// What she decided is the agent's cue: its next words are due, so read the conversation often for a while
		// (as after she speaks), not at the next 15-second poll (mock 4.1c). Allow once and Always allow are answered.
		if (listenAfter) listenAfter({ answer: !!choice && (state === 'queued' || state === 'approved') });
	}, [listenAfter]);
	const placed = useMemo(
		() => placedActionIds(agent.entries),
		[agent.entries]
	);
	const cardAt = useMemo(() => cardPlaceIds(agent.entries), [agent.entries]);

	const pendingSeq = model.pendingQuestion?.seq ?? null;
	const currentAnswered = pendingSeq !== null && lastAnsweredSeq === pendingSeq;
	const { listen } = agent;
	const handleAnswered = useCallback(() => {
		if (pendingSeq !== null) setLastAnsweredSeq(pendingSeq);
		// The answer lands on the side panel ("You told me") and may start a reply.
		listen();
	}, [pendingSeq, listen]);

	// The card is up only while the question is open. Once it is answered (here,
	// by the backend's own timeout, or on a replay) the feed's question and
	// answer markers carry it.
	const cardOpen =
		!!model.pendingQuestion && !model.pendingQuestion.answered && !currentAnswered;

	// A stall: connected, nothing new arriving, and not the customer's turn.
	// Measured from setup start until the first step, then from the newest
	// step. Tick an elapsed counter, and past the deadline swap the live line
	// for the stall message and a Retry.
	const hasActivity = model.items.length > 0 || !!model.currentText;
	const isSilent = !model.terminal && !!token && !hasActivity;
	// The plan or a change waits for the customer's yes: nothing is stalled, the agent is waiting on her.
	const setupAsking = !!(model.pendingQuestion && !model.pendingQuestion.answered);
	const proj = projectionControls(agent.entries, agent.panel, setupAsking);
	const herTurn = waitsForHer({ actions, entries: agent.entries, panel: agent.panel, proj });
	const awaitingYes = herTurn.plan || herTurn.change;
	const waiting = waitingControls(actions, agent.entries, model.items);
	const stallWatch = !model.terminal && !!token && !cardOpen && !awaitingYes;
	const quietSince = hasActivity ? model.lastEventAt || connectStartedAt : SETUP_STARTED_AT;
	// One question, whose pick needs her (Connect Search Console) while its timer carries on without it: the head
	// counts down with the card (mock 1.9).
	const pq = cardOpen ? model.pendingQuestion : null;
	const headDeadline =
		pq && !questionStep(pq) && typeof pq.pick === 'number' && typeof pq.timeoutPick === 'number' && pq.timeoutPick !== pq.pick
			? (typeof pq.askedAt === 'number' ? pq.askedAt : Date.now()) + questionTimeoutMs(pq)
			: null;
	// No clock state up here: a second's tick re-rendered the whole thread. The deadlines below each re-render once, when
	// they pass, and the counters that do tick (the head's clock, the elapsed times) are each their own <Tick>.
	const stallDeadline = Math.max(quietSince + SILENT_TIMEOUT_MS, connectStartedAt + SILENT_GRACE_MS);
	const timedOut = useReached(stallWatch ? stallDeadline : null) && stallWatch;
	// Mid-run, the counter appears once a step has been quiet past the grace,
	// so a normal run does not carry a ticking clock.
	const pastGrace = useReached(stallWatch && hasActivity ? quietSince + SILENT_GRACE_MS : null);
	const showQuiet = stallWatch && hasActivity && !timedOut && pastGrace;
	// A minute with no first step brings the calm card (mock 6.2b).
	const silentMinute = useReached(SETUP_STARTED_AT + 60 * 1000);
	useEffect(() => {
		if (timedOut) trackStall(hasActivity ? 'mid_run' : 'silent_stream');
	}, [timedOut]);

	// Fetch a fresh token when the question arrives. The session takes 10+
	// minutes and the first token (5-minute TTL) has expired by then, so the
	// answer would be refused.
	useEffect(() => {
		if (!cardOpen) return undefined;
		let cancelled = false;
		fetchStreamToken()
			.then((res) => {
				if (!cancelled && res && res.token) setToken(res.token);
			})
			.catch(() => {});
		return () => {
			cancelled = true;
		};
	}, [cardOpen, pendingSeq]);

	// Auto-scroll the history panel to bottom when new content arrives, unless
	// the user has manually scrolled up. Also scroll the page so the live
	// indicator at the bottom of the feed stays in view on short viewports.
	const historyRef = useRef(null);
	const rootRef = useRef(null);
	const pinnedRef = useRef(true);
	const followNewest = () => {
		const el = historyRef.current;
		if (!el || !pinnedRef.current) return;
		el.scrollTop = el.scrollHeight;
		// On a phone, a newest item taller than the view (a question card) opens at its top, not its end (mock 1.4m);
		// on a wider screen it opens at its end, where its buttons are (3.2, 3.3).
		const last = el.lastElementChild;
		if (last && window.matchMedia && window.matchMedia('(max-width: 600px)').matches) {
			const top = el.scrollTop + last.getBoundingClientRect().top - el.getBoundingClientRect().top - parseFloat(getComputedStyle(el).paddingTop || 0);
			if (top < el.scrollTop) el.scrollTop = top;
		}
	};
	useEffect(followNewest, [model.items, model.currentText, timedOut, cardOpen]);
	// What is drawn after the newest item lands (a chart, a card's rows, the panel's height settling) still keeps
	// the newest in view while she follows.
	useEffect(() => {
		const el = historyRef.current;
		if (!el || typeof ResizeObserver === 'undefined') return undefined;
		let raf = 0;
		const again = () => {
			cancelAnimationFrame(raf);
			raf = requestAnimationFrame(followNewest);
		};
		const ro = new ResizeObserver(again);
		const watch = () => {
			ro.disconnect();
			ro.observe(el);
			[...el.children].forEach((c) => ro.observe(c));
		};
		watch();
		const mo = new MutationObserver(() => {
			watch();
			again();
		});
		mo.observe(el, { childList: true });
		return () => {
			cancelAnimationFrame(raf);
			ro.disconnect();
			mo.disconnect();
		};
	}, []);

	const onHistoryScroll = useCallback(() => {
		const el = historyRef.current;
		if (!el) return;
		const atBottom = el.scrollTop + el.clientHeight >= el.scrollHeight - 40;
		// Still following when the newest item starts in view (it opens at its top when it is taller than the view).
		const last = el.lastElementChild;
		const lastStarts = !!last && last.getBoundingClientRect().top >= el.getBoundingClientRect().top - 2;
		pinnedRef.current = atBottom || lastStarts;
	}, []);

	const currentStatusLabel = useMemo(() => {
		if (model.terminal?.kind === 'complete') {
			return i18n.done || 'Setup complete. Loading your dashboard...';
		}
		// No error line here. The ErrorBanner in the feed above already says it,
		// and repeating it in the footer printed the same sentence twice.
		if (model.terminal?.kind === 'error') return null;
		if (!token) return i18n.preparing || 'Getting started...';
		return null;
	}, [model.terminal, token]);

	// The head carries the run's state now; the calendar's overlay says what
	// the plan is waiting on, in step with the run.
	const stalled =
		(!!initError && !token) ||
		model.terminal?.kind === 'error' ||
		model.terminal?.kind === 'closed' ||
		connState === 'failed' ||
		timedOut;
	const overPhase = !hasActivity ? 'silent' : (model.currentTurn || 1) <= 1 ? 'reading' : 'research';
	useEffect(() => {
		const el = document.querySelector('.saiap-agent-cal [data-cp="cal.over"]');
		if (!el) return;
		el.textContent =
			overPhase === 'silent'
				? i18n.calOverSilent || 'Your plan fills in here once I start reading your site.'
				: overPhase === 'reading'
					? i18n.calOverReading ||
						'Your plan fills in here, day by day, once I have asked my questions and done the research. About 10 minutes.'
					: i18n.calOverResearch || 'Your plan lands here in a few minutes, as soon as the research is done.';
	}, [overPhase]);
	// Setup stopped on an error: the calendar says how far the plan got (mock 6.1).
	const stoppedOnError = model.terminal?.kind === 'error';
	useEffect(() => {
		if (stoppedOnError) window.dispatchEvent(new CustomEvent('saiap:setup-stopped'));
	}, [stoppedOnError]);

	// The token request's own message is a backend log line ("setup session not
	// found for this domain"). Log it, never print it: the customer gets copy
	// written for them.
	if (initError && !token) {
		return (
			<div className="saiap-setup-stream">
				<ErrorBanner
					title={i18n.tokenFailed || 'ClearPost could not open the setup session for this site.'}
					next={
						i18n.tokenNext ||
						'Your pages are untouched and nothing has been published. Press Retry to try again, and email support@clearpostplugin.com if it comes back the same.'
					}
					onRetry={retryConnection}
				/>
			</div>
		);
	}

	// The head: what the agent is doing, and the clock (setupHead).
	const nowMs = Date.now();
	const { status, dot, meta, metaShort } = setupHead({ model, panel: agent.panel, actions, stalled, cardOpen, waiting, herTurn, hasActivity, headDeadline, nowMs });

	// An answer typed into the reply box goes to the open question; anything
	// else is the customer speaking, kept in the conversation.
	const sendReply = cardOpen
		? (text) => submitAnswer(token, text).then(() => handleAnswered())
		: (text) => agent.send({ text });
	const thread = mergeByTime(model.items, [
		...threadItems(agent.entries),
		...actions.filter((r) => !placed.has(String(r.id))).map(itemFromAction),
	]);
	const allowedAfter = allowedAfterIds(agent.entries, actions);
	const answeredAfter = answeredAfterIds(agent.entries);
	const actionRow = (id, key) => {
		const row = actions.find((r) => String(r.id) === String(id));
		return row ? <AgentRow perms={perms} actions={actions} key={key} row={row} at={itemFromAction(row).at} onDecided={onDecided} press={agent.press} waiting={waiting} noAllowed={allowedAfter.has(String(id))} answered={answeredAfter.has(String(id))} /> : null;
	};
	const autoIds = autoAnsweredIds(model.items, agent.entries);
	const answerIds = chatAnswerIds(agent.entries);
	const answeredEnds = answeredEndIds(agent.entries);
	const subscribedEnds = subscribedEndIds(agent.entries);
	const kindOfAction = (id) => kindOfActionIn(actions, id);
	// The agent is working through a step: what the customer writes now is read
	// when the step ends, and the reply box says so.
	const working = !stalled && !cardOpen && !model.terminal && !!token && hasActivity && !awaitingYes;
	const lastItem = thread[thread.length - 1];
	const waitingKey = working && lastItem && lastItem.type === 'thread' && lastItem.entry.kind === 'customer' ? lastItem.key : null;
	const hasRail = !!(agent.panel && Array.isArray(agent.panel.sections) && agent.panel.sections.length);
	const onPhone = window.matchMedia && window.matchMedia('(max-width: 600px)').matches;
	// On a phone the side panel is its chip, so a chip alone still means the agent has a side panel.
	// On a phone the rail is hidden: with no chip either, the chat stands alone (mock 8.3m).
	const solo = (!hasRail || onPhone) && !(agent.panel && agent.panel.chip);
	const startRow = gettingStartedShown(thread, model, stalled);

	return (
		<section className={`cp-agent${hasRail ? '' : ' cp-agent--solo'} saiap-agent`} ref={rootRef} data-cp="agent" data-cp-state={solo ? 'solo' : ''}>
			<Tick>{(n) => <AgentHead status={status} dot={dot} meta={meta(n)} metaShort={metaShort(n)} />}</Tick>
			{agent.panel && agent.panel.chip ? <RailChips chips={Array.isArray(agent.panel.chips) && agent.panel.chips.length ? agent.panel.chips : [agent.panel.chip]} /> : null}
			<div className="cp-thread-wrap">
				<div className="cp-thread saiap-thread" ref={historyRef} onScroll={onHistoryScroll} data-cp="thread">
					{!hasActivity && !timedOut && (
						<>
							<Phase>{TURN_PHASES[1]}</Phase>
							{startRow ? <Tick>{(n) => <GettingStarted domain={domain} startedAt={SETUP_STARTED_AT} nowMs={n} />}</Tick> : null}
							{/* A minute with no first step, and the backend has not said why: say what it usually is, what is
							    safe and what to do (mock 6.2b). Nothing on #104 writes this card, so the page does. */}
							{silentMinute && !agent.entries.some((e) => e.kind === 'card' && e.card === 'calm') ? (
								<div className="cp-calm" data-cp="calm">
									<div className="cp-calm__row" data-cp="calm.row">
										<span>{i18n.calmWhat || 'What happened'}</span>
										<span>{i18n.silentWhat || "I haven't sent a single step in over a minute. Usually the connection between your WordPress and ClearPost dropped without saying so."}</span>
									</div>
									<div className="cp-calm__row" data-cp="calm.row">
										<span>{i18n.calmSafe || "What's safe"}</span>
										<span>{calmWords("What's safe", i18n.silentSafe || 'Nothing has been read or written yet. If the hold-up is on our side, we add the time back to your trial, so your 7 days don\'t run down while you wait. To have a person look at it with you, write to support@clearpostplugin.com.')}</span>
									</div>
									<div className="cp-calm__row" data-cp="calm.row">
										<span>{i18n.calmDo || 'What to do'}</span>
										<span>{i18n.silentDo || "Reconnect. It picks up from the start and takes a few seconds. If it comes back the same, write to support; I'll have logged where it stopped."}</span>
									</div>
									<div className="cp-calm__foot" data-cp="calm.foot">
										<button type="button" className="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" onClick={retryConnection}>
											{i18n.reconnect || 'Reconnect'}
										</button>
									</div>
								</div>
							) : null}
						</>
					)}

					{buildThread(thread, {
						stalled: timedOut,
						changeAnswer: agent.changeAnswer,
						errorSaid: agent.entries.some((e) => e.kind === 'card' && e.card === 'calm'),
						renderOther: (it) =>
							it.type === 'thread'
								? renderThreadEntry(it, { send: agent.send, startElse, actionRow, cardAt, waitingKey, changeAnswer: agent.changeAnswer, autoIds, answerIds, answeredEnds, subscribedEnds, kindOfAction, proj, press: agent.press, panel: agent.panel })
								: it.type === 'agent'
									? <AgentRow perms={perms} actions={actions} key={it.key} row={it.row} at={it.at} onDecided={onDecided} press={agent.press} waiting={waiting} />
									: null,
					})}

					{/* Streaming text, at the end of the thread as it arrives. */}
					{model.currentText ? <Msg text={model.currentText} cont /> : null}
					{/* Her words or a press are being answered (the agent's turn). Not while setup works through a step (it
					    reads her words when the step ends, and the reply box says so) or asks its own question. */}
					{agent.answering && !model.currentText && !working && !cardOpen ? <Typing /> : null}

					<BelowControls proj={proj} press={agent.press} />

					{linkError ? <Event icon="info">{linkError}</Event> : null}

					{showQuiet && (
						<Event icon="clock">
							<Tick>{(n) => tr('sinceLastStep', '%s since the last step', formatElapsed(n - quietSince))}</Tick>
						</Event>
					)}

					{timedOut && (
						<div className="saiap-setup-stream__timeout" role="status" data-cp="calm">
							<strong data-cp="calm.row">
								<Tick>
									{(n) =>
										hasActivity
											? tr('stallTitleMid', 'No new step from setup in %d minutes.', Math.max(1, Math.floor((n - quietSince) / 60000)))
											: tr('stallTitle', 'No progress from setup in %d minutes.', Math.max(1, Math.floor((n - quietSince) / 60000)))}
								</Tick>
							</strong>
							<span data-cp="calm.row">
								{hasActivity
									? i18n.stallBodyMid ||
										'The connection to ClearPost is open, but nothing new has come through since the last step above.'
									: i18n.stallBody ||
										'The connection to ClearPost is open, but no step has come through. Nothing has been written to your site.'}
							</span>
							<span data-cp="calm.row">
								{i18n.stallNext ||
									'Press Retry to connect again. If nothing changes, email support@clearpostplugin.com and we will restart setup from our side.'}
							</span>
							<button type="button" className="button saiap-setup-stream__retry" data-cp="btn" onClick={retryConnection}>
								{i18n.retry || 'Retry'}
							</button>
						</div>
					)}

					{/* While the Getting started row is up, it says this already: "Getting started..." and "Tuning in..." would say it twice. */}
					{!cardOpen && currentStatusLabel && !startRow ? <Event icon="check">{currentStatusLabel}</Event> : null}
					{!cardOpen && !currentStatusLabel && !(startRow && (connState === 'idle' || connState === 'connecting')) ? <ConnectionStatus state={connState} onRetry={retryConnection} /> : null}

					{cardOpen && (
						<SetupAsk
							key={pendingSeq}
							pendingQuestion={model.pendingQuestion}
							token={token}
							onAnswered={handleAnswered}
						/>
					)}
				</div>
				{waiting.active ? <AgentRow perms={perms} actions={actions} row={waiting.active} onDecided={onDecided} press={agent.press} waiting={waiting} strip="pinned" /> : null}
				<Composer
					onSend={sendReply}
					hint={working ? i18n.typeWhileWorking || "You can type while I work. I'll read it at my next step." : ''}
				/>
			</div>
			{hasRail ? <Rail panel={agent.panel} onEditField={agent.editField} /> : null}
		</section>
	);
}

// ---------------------------------------------------------------------------
// The Dashboard chat: the same view once setup is over
// ---------------------------------------------------------------------------

/** How often the chat asks for new work while the tab is open. */
const CHAT_POLL_MS = 60 * 1000;

function postAjax(action, nonce, fields) {
	const body = new FormData();
	body.append('action', action);
	body.append('nonce', nonce);
	Object.keys(fields || {}).forEach((k) => body.append(k, fields[k]));
	return fetch(config.ajaxurl, { method: 'POST', credentials: 'same-origin', body })
		.then((r) => r.json())
		.then((res) => {
			if (!res || !res.success) {
				const err = new Error((res && res.data && res.data.message) || tr('requestFailed', 'Request failed'));
				// `error_code` is what the setup handlers send with a refusal; older handlers send `error`.
				err.code = (res && res.data && (res.data.error_code || res.data.error)) || '';
				// Whether the answer carried words worth showing the customer (a JSON parse
				// failure or a dropped connection carries none, so a caller renders its own note).
				err.answered = !!(res && res.data && res.data.message);
				throw err;
			}
			return res.data;
		});
}

/** "today, 9:24 AM", "yesterday, 9:24 AM", "Saturday, 9:24 AM", "Sep 21, 9:24 AM". */
function formatWhen(ms) {
	const d = new Date(ms);
	const time = d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
	const startOf = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
	const days = Math.round((startOf(new Date()) - startOf(d)) / 86400000);
	if (days === 0) return `today, ${time}`;
	if (days === 1) return `yesterday, ${time}`;
	if (days > 1 && days < 7) return `${d.toLocaleDateString([], { weekday: 'long' })}, ${time}`;
	return `${d.toLocaleDateString([], { month: 'short', day: 'numeric' })}, ${time}`;
}

/**
 * The Site Agent's action types, in the words the chat uses. Plain words, not
 * the Work tab's labels: "meta" means nothing to a shop owner. Unknown types
 * print themselves, tense-neutral.
 */
const AGENT_ACTIONS = {
	rewrite_meta: { pending: tr('actMetaPending', 'Change the title and Google description of'), done: tr('actMetaDone', 'Changed the title and Google description of'), kind: tr('actMetaKind', 'changing a page\'s title and Google description') },
	add_inbound_links: { pending: tr('actLinksPending', 'Link your older posts to'), done: tr('actLinksDone', 'Linked older posts to'), kind: tr('actLinksKind', 'adding links between your pages') },
	update_post: { pending: tr('actUpdatePending', 'Update'), done: tr('actUpdateDone', 'Updated'), kind: tr('actUpdateKind', 'rewriting a page\'s text') },
	generate_post: { pending: tr('actPostPending', 'Write a new post:'), done: tr('actPostDone', 'Wrote a new post:'), kind: tr('actPostKind', 'publishing a post on its date') },
	trash_draft: { pending: tr('actTrashPending', 'Move to the Trash:'), done: tr('actTrashDone', 'Moved to the Trash:'), kind: tr('actTrashKind', 'moving drafts I think you won\'t use to the Trash') },
	describe_photos: { pending: tr('actPhotosPending', 'Describe photos that have none on'), done: tr('actPhotosDone', 'Described photos on'), kind: tr('actPhotosKind', 'describing photos that have none') },
	change_plan: { pending: tr('actPlanPending', 'Change the plan:'), done: tr('actPlanDone', 'Changed the plan:'), kind: tr('actPlanKind', 'changing the plan') },
	revert_own_change: { pending: tr('actRevertOwn', 'Put back my change to'), done: tr('actRevertOwn', 'Put back my change to'), kind: tr('actRevertOwnKind', 'putting back my own change') },
};

/** What Always allow covers for the feed action with this id, in words ('' when it is not in the feed). */
function kindOfActionIn(actions, id) {
	const row = id ? actions.find((r) => String(r.id) === String(id)) : null;
	return row && AGENT_ACTIONS[row.action_type] ? AGENT_ACTIONS[row.action_type].kind : '';
}

/** What Always allow covers for this row, in words. */
function kindOf(row) {
	const kind = AGENT_ACTIONS[row.action_type];
	return kind ? kind.kind : tr('actOtherKind', 'changes of this kind');
}

/** The parity contract's state for a decided row (test-harness/parity/CONTRACT.md). Invisible. */
// collecting: her site collects the change itself (site-collect.php); a clock, never a spinner. Why and when are in
// the agent's line beside it (threadWriters.ts writeCollectingLine), so the row says only that it waits.
const AGENT_ROW_STATE = { executed: 'done', reverted: 'done', failed: 'stopped', skipped: 'stopped', collecting: 'waiting' };

/**
 * The button on a done line, by kind, as Results labels it (work-feed.js): Revert for a page rewrite, Undo for links,
 * photo descriptions and a draft in the Trash. A new post and a put-back get none, as on Results (Christian 2026-10-29).
 * The same kinds as #104 results.ts's can_revert (page_rewrite, links, photos, drafts): change both together.
 */
const DONE_UNDO = { update_post: 'revert', rewrite_meta: 'revert', add_inbound_links: 'undo', describe_photos: 'undo', trash_draft: 'undo' };

const AGENT_STATE_NOTES = {
	approved: i18n.changeQueued || 'You said yes. I\'ll make this change next, and it shows here as done once it\'s on your page.',
	queued: i18n.changeQueued || 'You said yes. I\'ll make this change next, and it shows here as done once it\'s on your page.',
	reverted: tr('noteReverted', 'You undid this. It is off the page now.'),
	skipped: i18n.changeLeft || 'Skipped. I left the page as it is and won\'t make this change. I may suggest this page again if its Search Console numbers change.',
	failed: tr('noteFailed', 'This did not run. Nothing on the page changed.'),
};

/**
 * Send a yes or a no through the Work tab's own decide action, with its nonce.
 * Rejects with the note PHP or the backend wrote for the customer, if any.
 */
function decideAction(actionId, decision, always) {
	const body = new FormData();
	body.append('action', 'saiap_work_feed_decide');
	body.append('nonce', config.feedNonce);
	body.append('action_id', actionId);
	body.append('decision', decision);
	if (always) body.append('always', '1');
	return fetch(config.ajaxurl, { method: 'POST', credentials: 'same-origin', body })
		.then((r) => r.json())
		.then((res) => {
			if (!res || !res.success) throw new Error((res && res.data && res.data.note) || '');
			return res.data;
		});
}

/**
 * A yes, a no or an undo, applied to the rows on screen. The row shows the
 * outcome in place, from the state the backend sent back; the next read brings
 * the stored row. Always allow also hands the other waiting changes of that
 * kind to ClearPost (the backend does the same), so they stop asking here too.
 */
function applyDecision(rows, decided, state, choice) {
	const none = { approve: false, skip: false, revert: false };
	return rows.map((r) => {
		if (r.id === decided.id) return { ...r, state: state || r.state, choice, can: none };
		if (choice === 'always' && r.action_type === decided.action_type && r.state === 'proposed') {
			return { ...r, state: 'approved', choice, can: none };
		}
		return r;
	});
}

function itemFromPost(post) {
	return { key: `post-${post.id}`, type: 'post', at: post.at, post };
}

function itemFromAction(row) {
	const at = toEpochMs(row.executed_at) ?? toEpochMs(row.created_at);
	return { key: `agent-${row.id}`, type: 'agent', at, row };
}

function PostRow({ post }) {
	const verb = post.status === 'publish' ? i18n.published || 'Published' : i18n.wrote || 'Wrote';
	return (
		<Work>
			<WorkRow icon="doc" label={`${verb} ${post.title}`} meta={post.at ? clockTime(post.at) : ''} state="done" />
		</Work>
	);
}

/** The trash_draft keep line: the site's own Trash days (EMPTY_TRASH_DAYS), else no number at all. */
function trashKeep(days) {
	const d = Number(days);
	// The Trash off: the move is refused, so it never claims the draft will wait there.
	if (days === 0) return tr('trashOff', 'Your site has the WordPress Trash turned off, so I won\'t move it: nothing would be kept.');
	if (!(Number.isInteger(d) && d > 0)) return tr('trashKeepWhile', 'It stays in your WordPress Trash for a while, and Undo puts it back as a draft.');
	return trPlural('trashKeepFor', d, 'It stays in your WordPress Trash for %s day, and Undo puts it back as a draft.', 'It stays in your WordPress Trash for %s days, and Undo puts it back as a draft.', d);
}

/**
 * What a waiting change says, by kind: the permission question, the line under the card, and the pill.
 * The mock's words (3.2, 3.3, 3.8, 4.1c, 6.6b).
 */
const WAITING_COPY = {
	update_post: {
		q: tr('askUpdatePage', 'May I update this page?'),
		keep: tr('keepPage', 'Nothing changes on your site until you allow it. Your current page is kept, so you can put it back in one click.'),
		keepShort: tr('keepPageShort', 'Nothing changes until you allow it. Your current page is kept, one click to put back.'),
	},
	rewrite_meta: {
		q: tr('askUpdatePage', 'May I update this page?'),
		keep: tr('keepPage', 'Nothing changes on your site until you allow it. Your current page is kept, so you can put it back in one click.'),
		keepShort: tr('keepPageShort', 'Nothing changes until you allow it. Your current page is kept, one click to put back.'),
	},
	generate_post: {
		q: tr('askPublishPost', 'May I publish this post?'),
		keep: tr('keepDraft', 'It\'s already in WordPress under Posts, as a draft. Edit it there if you like; I\'ll pick up your changes.'),
		pill: tr('pillDraftWp', 'Draft in WordPress'),
		src: tr('srcNotPublished', 'Not published'),
	},
	trash_draft: {
		q: tr('askTrashDraft', 'May I move this draft to the Trash?'),
		keep: trashKeep(config.trashDays),
		src: tr('srcDraftNever', 'A draft, never published'),
	},
	add_inbound_links: { q: tr('askAddLinks', 'May I add links between your pages?') },
	describe_photos: { q: tr('askDescribePhotos', 'May I describe photos that have none?') },
	revert_own_change: { q: tr('askPutTitleBack', 'May I put your title back?') },
};

/**
 * A post the agent proposed and has not written: no calendar row, no draft in WordPress. The
 * publish copy ("It's already in WordPress under Posts, as a draft") would be untrue, so it asks
 * to write it (pilot defect 2, 2026-10-22: 12 such asks on myfrancewedding.com).
 */
function unwrittenPost(row) {
	return !!row && row.action_type === 'generate_post' && !row.calendar_item_id && !row.wp_post_id && !row.edit_url && !row.draft;
}

const UNWRITTEN_COPY = {
	q: tr('askWritePost', 'May I write this post?'),
	keep: tr('keepUnwritten', 'I haven\'t written it yet, so there is no draft to read. Allow it and I put it on today\'s plan and write it.'),
	pill: tr('pillNotWritten', 'Not written yet'),
	src: tr('srcNotOnCalendar', 'Not on your calendar yet'),
};

/** What a waiting change says: its kind's words, or the unwritten post's. */
function waitingCopy(row) {
	return unwrittenPost(row) ? { ...(WAITING_COPY[row.action_type] || {}), ...UNWRITTEN_COPY } : WAITING_COPY[row.action_type] || {};
}

/** "9:00 AM" from "09:00"; `bare` drops AM/PM ("9:00"). */
function slotClock(hhmm, bare) {
	const [h, m] = String(hhmm).split(':').map(Number);
	const t = `${h % 12 || 12}:${String(m || 0).padStart(2, '0')}`;
	return bare ? t : `${t} ${h < 12 ? 'AM' : 'PM'}`;
}

/**
 * A waiting post that, allowed now, misses her publish time and takes the day's second slot (#104 feed `goes_out`,
 * mock 4.1b): the line under the card says so.
 */
function slotCopy(row) {
	const g = row && row.goes_out;
	if (!g || g.slot !== 'second' || row.action_type !== 'generate_post') return null;
	return {
		keep: tr('slotKeep', "It's a draft in your Posts. Posts go out at %1$s; allow it after %2$s and it goes out in the %3$s slot today.", slotClock(g.time), slotClock(g.time, true), slotClock(g.second)),
	};
}

/** "Oct 3" or "October 3", in the site's own time zone. */
function siteDate(iso, month) {
	const d = new Date(iso);
	if (!iso || Number.isNaN(d.getTime())) return '';
	const opts = { month: month || 'short', day: 'numeric' };
	try {
		return d.toLocaleDateString('en-US', config.timezone ? { ...opts, timeZone: config.timezone } : opts);
	} catch (e) {
		return d.toLocaleDateString('en-US', opts);
	}
}

/**
 * A fix for one of my own live changes (`follows`, mock 7.3c): what it changes is mine, so it says so, and putting
 * back her page from before my change is the other choice beside Allow.
 */
function followsCopy(row, followed) {
	if (!followed) return null;
	const mine = row.action_type === 'update_post' ? tr('myRewrite', 'My rewrite') : tr('myChange', 'My change');
	const at = followed.executed_at || followed.created_at || null;
	return {
		src: at ? tr('mineLiveSince', '%1$s, live since %2$s', mine, siteDate(at)) : tr('mineLive', '%s, live', mine),
		keep: at
			? tr('followsKeepOn', 'Nothing changes until you choose. Revert puts back your page from before %s, exactly as it was.', siteDate(at, 'long'))
			: tr('followsKeep', 'Nothing changes until you choose. Revert puts back your page from before my change, exactly as it was.'),
	};
}

/** One side of a waiting change's preview (round 4b `preview.now` / `preview.after`). */
function PreviewCol({ side, after, title, compact, shop }) {
	if (!side) return null;
	const serp = side.serp;
	const pg = side.page;
	const added = side.added;
	// A shop page's own product photos, when the backend sends them (`page.images`: [{ url, alt }]); none otherwise.
	// Never the mock's illustrated matcha bowls, which every shop page drew whatever the shop sold.
	const photos = pg && shop && Array.isArray(pg.images) ? pg.images.filter((im) => im && safeHref(im.url)).slice(0, 4) : [];
	return (
		<div className={`cp-col${after ? ' cp-col--after' : ''}`}>
			{title ? <div className="cp-col__h" data-cp="wi.colh">{after ? <Ico name="check" /> : null}{title}</div> : null}
			{serp ? (
				<>
					<div className="cp-lab" data-cp="wi.lab">{tr('howInGoogle', 'How it looks in Google')}</div>
					<div className="cp-serp" data-cp="serp">
						<div className="cp-serp__u" data-cp="serp.url">{serp.url}</div>
						<div className="cp-serp__t" data-cp="serp.title">{serp.title}</div>
						<div className="cp-serp__d" data-cp="serp.desc">{serp.desc}</div>
					</div>
					{serp.note ? <div className="cp-serpnote" data-cp="serp.note"><Ico name="info" /><span>{serp.note}</span></div> : null}
				</>
			) : null}
			{pg || added ? (
				<>
					<div className="cp-lab" data-cp="wi.lab">{tr('onThePage', 'On the page')}</div>
					{compact && added ? (
						// On a phone the page after a fix is only what changes: the page stays, then the new section.
						<div className="cp-pg" data-cp="page">
							<div className="cp-pg__count" data-cp="page.note" style={{ margin: '0 0 6px' }}>{i18n.pageStays || 'Your intro and products stay as they are. Then:'}</div>
							<div className="cp-newsec" data-cp="page.new" style={{ marginTop: 0 }}>
								{added.tag ? <div className="cp-newsec__tag" data-cp="page.newtag">{added.tag}</div> : null}
								{added.title ? <h6 data-cp="page.title">{added.title}</h6> : null}
								{added.text ? <p>{added.text}</p> : null}
								<NewSecHeadings added={added} />
							</div>
						</div>
					) : (
					<div className="cp-pg" data-cp="page">
						{pg && pg.title ? <h6 data-cp="page.title">{pg.title}</h6> : null}
						{pg && pg.text ? <p>{pg.text}</p> : null}
						<PreviewTable table={pg && pg.table} />
						{/* A shop page's products, under its text: a guide or a post has none (mock 3.2 against 7.3c). */}
						{photos.length ? (
							<div className={`cp-pgrid${added ? ' cp-pgrid--sm' : ''}`}>
								{photos.map((im, i) => (
									<img key={i} src={safeHref(im.url)} alt={typeof im.alt === 'string' ? im.alt : ''} loading="lazy" />
								))}
							</div>
						) : null}
						{pg && pg.note ? <div className="cp-pg__count" data-cp="page.note">{pg.note}</div> : null}
						{added ? (
							<div className="cp-newsec" data-cp="page.new">
								{added.tag ? <div className="cp-newsec__tag" data-cp="page.newtag">{added.tag}</div> : null}
								{added.title ? <h6 data-cp="page.title">{added.title}</h6> : null}
								{added.text ? <p>{added.text}</p> : null}
								<NewSecHeadings added={added} />
							</div>
						) : null}
					</div>
					)}
				</>
			) : null}
		</div>
	);
}

/** A small table the page has, its first row the head (feed.ts `page.table`, mock 7.3c's brewing table). */
function PreviewTable({ table }) {
	if (!table || !Array.isArray(table.head) || !Array.isArray(table.rows) || !table.rows.length) return null;
	const row = (cells, head, key) => (
		<tr key={key} className={head ? 'is-head' : undefined} data-cp="page.tr" data-cp-state={head ? 'head' : ''}>
			{cells.map((c, i) => <td key={i} data-cp="page.td">{c}</td>)}
		</tr>
	);
	return (
		<table className="cp-pg__tbl" data-cp="page.table">
			<tbody>
				{row(table.head, true, 'h')}
				{table.rows.filter(Array.isArray).map((r, i) => row(r, false, i))}
			</tbody>
		</table>
	);
}

/** The added section's sub-headings, listed under its opening (feed.ts `added.headings`, mock 3.2). */
function NewSecHeadings({ added }) {
	const h = Array.isArray(added.headings) ? added.headings.filter(Boolean) : [];
	return h.length ? (
		<ul>
			{h.map((t, i) => (
				<li key={i}>{t}</li>
			))}
		</ul>
	) : null;
}

/**
 * The permission strip of a waiting change: Allow once, Always allow, and the buttons that ask the agent about it
 * (Change it, Why this?) through /thread/press. `pinned`: the phone's version, pinned under the thread.
 */
/** wp-admin's address on this site. */
function adminBase() {
	return (window.saiapAdmin && window.saiapAdmin.adminUrl) || '/wp-admin/';
}

/**
 * The strip's links (round 5b): where each one goes. "Open in the WordPress editor" opens the post's draft;
 * "Preview the whole page" the page as it will read once allowed; "Show version 1" the card it replaces;
 * "Show me the 3 links" and "See all 31" open the list under the card.
 */
function permitLinks(row, older, open, setOpen, followed) {
	const out = [];
	const linkBtn = (text, props) => (
		<a key={text} className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" {...props}>
			{text}
		</a>
	);
	const toggle = (text, which) => (
		<button key={text} type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" aria-expanded={open === which} onClick={() => setOpen(open === which ? '' : which)}>
			{text}
		</button>
	);
	if (older) {
		out.push(
			<button
				key="older"
				type="button"
				className="cp-btn cp-btn--link"
				data-cp="btn"
				data-cp-state="link"
				onClick={() => {
					const el = document.querySelector(`.cp-wi[data-action-id="${String(older.id).replace(/"/g, '')}"]`);
					if (!el) return;
					el.scrollIntoView({ block: 'center', behavior: 'smooth' });
					el.classList.add('cp-wi--hl');
					setTimeout(() => el.classList.remove('cp-wi--hl'), 2000);
				}}
			>
				{tr('showVersion', 'Show version %s', older.n)}
			</button>
		);
	}
	if ((row.action_type === 'update_post' || row.action_type === 'rewrite_meta') && row.target_path && !followed) {
		// The nonce lets the preview page tell the conversation she opened it (agent-thread.php saiap_agent_note_preview_opened).
		out.push(linkBtn(tr('previewWholePage', 'Preview the whole page'), { href: `${adminBase()}admin-post.php?action=saiap_preview_change&action_id=${encodeURIComponent(row.id)}&_wpnonce=${encodeURIComponent(config.feedNonce || '')}`, target: '_blank', rel: 'noopener noreferrer' }));
	}
	if (row.action_type === 'generate_post' && (row.edit_url || row.wp_post_id || row.calendar_item_id)) {
		const href =
			row.edit_url ||
			`${adminBase()}admin-post.php?action=saiap_open_in_editor&calendar_item_id=${encodeURIComponent(row.calendar_item_id || '')}&post_id=${encodeURIComponent(row.wp_post_id || '')}`;
		out.push(linkBtn(tr('openInEditor', 'Open in the WordPress editor'), { href, target: '_blank', rel: 'noopener noreferrer' }));
	}
	// The draft it would move, on its edit screen (every mention of an existing post links to it).
	if (row.action_type === 'trash_draft' && row.edit_url) {
		out.push(linkBtn(tr('openDraft', 'Open the draft'), { href: row.edit_url, target: '_blank', rel: 'noopener noreferrer' }));
	}
	const sources = row.sources || [];
	if (row.action_type === 'add_inbound_links' && sources.length) {
		out.push(toggle(trPlural('showLinksN', sources.length, 'Show me the %s link', 'Show me the %s links', sources.length), 'links'));
	}
	const photos = row.photos || [];
	if (row.action_type === 'describe_photos' && photos.length) {
		out.push(toggle(tr('seeAllN', 'See all %s', photos.length), 'photos'));
	}
	return out;
}

/** What "Show me the 3 links" and "See all 31" open: each link, or each photo and the words it would get. */
function PermitList({ row, open }) {
	if (open === 'links') {
		return (
			<ul className="cp-wi__list">
				{(row.sources || []).map((src, i) => (
					<li key={i}>
						<b>{src.title || src.path}</b>
						{src.anchor ? ` ${tr('linksWithQuoted', 'links with \u201c%s\u201d', src.anchor)}` : null}
						{src.why ? <span className="cp-wi__list-why"> {src.why}</span> : null}
					</li>
				))}
			</ul>
		);
	}
	if (open === 'photos') {
		return (
			<ul className="cp-wi__list">
				{(row.photos || []).map((ph, i) => (
					<li key={i}>
						<b>{ph.label}</b>: &ldquo;{ph.alt}&rdquo;
					</li>
				))}
			</ul>
		);
	}
	return null;
}

function Permit({ row, busy, decide, press, pressed, pinned, mini, older, followed }) {
	const undo = useUndo();
	const [asking, guard] = useInFlight();
	const [open, setOpen] = useState('');
	const copy = waitingCopy(row);
	const can = row.can || {};
	// Change it opens the change box: the cursor goes to the reply box while the agent asks what to change.
	const ask = (does) =>
		press &&
		guard(() =>
			press({ does, action_id: row.id }).then((res) => {
				if (does === 'change_it') {
					const box = document.querySelector('.cp-agent .cp-composer__textarea');
					if (box) box.focus({ preventScroll: true });
				}
				return res;
			})
		).catch(() => {});
	const talk = row.action_type === 'update_post' || row.action_type === 'rewrite_meta' || row.action_type === 'generate_post';
	// Something from this card is out (a yes, a press, an undo): every button on it waits for the answer.
	const locked = busy || asking || undo.busy;
	// A fix for my own change: the other choice is to put back her page from before it (mock 7.3c).
	const revertInstead = followed ? (
		<button
			type="button"
			className={`cp-btn${pinned ? ' cp-btn--link' : ''}`}
			data-cp="btn"
			data-cp-state={pinned ? 'link' : ''}
			disabled={locked}
			onClick={() => undo.run(followed.id)}
		>
			{pinned ? null : <Ico name="undo" />}
			{i18n.revertInstead || 'Revert instead'}
		</button>
	) : null;
	const change = revertInstead || (talk && !pressed.has('change_it') ? (
		<button type="button" className={`cp-btn${pinned ? ' cp-btn--link' : ''}`} data-cp="btn" data-cp-state={pinned ? 'link' : ''} disabled={locked || !press} onClick={() => ask('change_it')}>
			{i18n.changeIt || 'Change it'}
		</button>
	) : null);
	const why = talk && !mini && !pressed.has('why_this') ? (
		<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" disabled={locked || !press} onClick={() => ask('why_this')}>
			{i18n.whyThis || 'Why this?'}
		</button>
	) : null;
	const once = can.approve ? (
		<button type="button" className="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" disabled={locked} onClick={() => decide('approve', 'once')}>
			{i18n.allowOnce || 'Allow once'}
		</button>
	) : null;
	const always = can.approve ? (
		<button type="button" className="cp-btn" data-cp="btn" disabled={locked} onClick={() => decide('approve', 'always')}>
			{i18n.alwaysAllow || 'Always allow'}
		</button>
	) : null;
	const q = <><Ico name="shield" /><span>{copy.q || i18n.askQuestion || 'May I make this change?'}</span></>;
	// On a phone the strip's own link to the whole page as it will read, short (mock 3.8).
	const preview =
		pinned && (row.action_type === 'update_post' || row.action_type === 'rewrite_meta') && row.target_path && !followed ? (
			<a
				className="cp-btn cp-btn--link"
				data-cp="btn"
				data-cp-state="link"
				href={`${adminBase()}admin-post.php?action=saiap_preview_change&action_id=${encodeURIComponent(row.id)}`}
				target="_blank"
				rel="noopener noreferrer"
			>
				{i18n.preview || 'Preview'}
			</a>
		) : null;
	if (pinned) {
		return (
			<div className="cp-pin" data-cp="permit" data-cp-state="pinned" data-action-id={row.id}>
				<div className="cp-permit__q" data-cp="permit.q" style={{ marginBottom: 8 }}>{q}</div>
				<div className="cp-pin__row" style={{ gridTemplateColumns: '1fr 1fr' }}>{once}{always}</div>
				{change || why || preview ? (
					<div className="cp-pinlinks">
						{change}
						{why}
						{preview}
					</div>
				) : null}
				{undo.note}
			</div>
		);
	}
	return (
		<div className="cp-permit" data-cp="permit">
			<div className="cp-permit__q" data-cp="permit.q">{q}</div>
			<div className="cp-permit__row">{once}{always}{change}{why}{permitLinks(row, older, open, setOpen, followed)}</div>
			{undo.note}
			<PermitList row={row} open={open} />
			{can.approve ? (
				<div className="cp-permit__note" data-cp="permit.note">
					<b>{i18n.alwaysAllow || 'Always allow'}</b>{' '}
					{tr('alwaysNoteMine', 'means I stop asking before %s. You can change it any time in Settings.', unwrittenPost(row) ? tr('kindWritePublish', 'writing and publishing a post') : kindOf(row))}
				</div>
			) : null}
		</div>
	);
}

/** The phone's Now / After this fix switch over a waiting change's preview: After shows first. */
function PreviewToggle({ preview, shop }) {
	const [side, setSide] = useState('after');
	return (
		<div className="cp-wi__narrow cp-narrow">
			<div className="cp-toggle" role="tablist">
				<button type="button" role="tab" className={side === 'now' ? 'on' : ''} data-cp="seg.opt" data-cp-state={side === 'now' ? 'on' : ''} aria-selected={side === 'now'} onClick={() => setSide('now')}>
					{i18n.previewNow || 'Now'}
				</button>
				<button type="button" role="tab" className={side === 'after' ? 'on' : ''} data-cp="seg.opt" data-cp-state={side === 'after' ? 'on' : ''} aria-selected={side === 'after'} onClick={() => setSide('after')}>
					{i18n.previewAfter || 'After this fix'}
				</button>
			</div>
			<div className="cp-wi__cols">
				<PreviewCol side={side === 'now' ? preview.now : preview.after} after={side === 'after'} title="" compact={side === 'after'} shop={shop} />
			</div>
		</div>
	);
}

/**
 * A change waiting for the customer's go-ahead, as the mock draws it (3.2): the card, what changes, and the
 * permission strip. The strip stays on the card when the conversation goes on past it (one strip per change); a
 * newer version of the same change replaces it.
 */
/** A post's draft beside what it is built on (mock 3.3, 4.1b): the page, then "Built on what you told me". */
function DraftDoc({ draft, builtOn }) {
	const blocks = (draft && draft.blocks) || [];
	const body = [];
	for (let i = 0; i < blocks.length; i++) {
		if (blocks[i].kind === 'li') {
			const items = [];
			while (i < blocks.length && blocks[i].kind === 'li') items.push(blocks[i++]);
			i--;
			body.push(
				<ol key={`ol${i}`}>
					{items.map((b, k) => (
						<li key={k} data-cp="doc.li">{b.text}</li>
					))}
				</ol>
			);
		} else {
			body.push(<p key={i} data-cp="doc.p">{blocks[i].text}</p>);
		}
	}
	return (
		<div className="cp-doc">
			{draft ? (
				<div className="cp-doc__page" data-cp="doc">
					<h4 data-cp="doc.title">{draft.title}</h4>
					{(draft.meta || []).map((m, i) => (
						<div key={i} className="cp-doc__meta" data-cp="doc.meta" style={i ? { marginTop: '-6px' } : undefined}>
							{m}
						</div>
					))}
					{body}
				</div>
			) : (
				<div />
			)}
			{builtOn.length ? (
				<div className="cp-col cp-col--after">
					<div className="cp-col__h" data-cp="wi.colh">{i18n.builtOn || 'Built on what you told me'}</div>
					<div className="cp-card" data-cp="card">
						{builtOn.map((f) => (
							<div className="cp-field" data-cp="field" key={f.label}>
								<div className="cp-field__label" data-cp="field.label">
									{f.label}
									{f.source ? <span className="cp-src" data-cp="src">{f.source}</span> : null}
								</div>
								<div className="cp-field__value" data-cp="field.value">{f.value}</div>
							</div>
						))}
					</div>
				</div>
			) : null}
		</div>
	);
}

function WaitingChange({ row, busy, decide, press, pressed, wait, stripHere, error, keywords, older, followed }) {
	const copy = { ...waitingCopy(row), ...(followsCopy(row, followed) || {}), ...(slotCopy(row) || {}) };
	const preview = row.preview || (row.params && row.params.preview) || null;
	const mini = !preview && row.action_type !== 'generate_post';
	// A page a customer buys from (the backend's `sells`, setupPlan.ts sellsFrom): its preview shows the products under the text.
	const shop = row.sells === true;
	const builtOn = Array.isArray(row.built_on) ? row.built_on : [];
	const kind = AGENT_ACTIONS[row.action_type];
	return (
		<div className={`cp-wi${mini ? ' cp-wi--mini' : ''}`} data-cp="wi" data-cp-state={mini ? 'mini' : ''} data-action-id={row.id}>
			<div className="cp-wi__head">
				<span className="cp-wi__ico"><Ico name={row.action_type === 'add_inbound_links' ? 'link' : row.action_type === 'generate_post' || row.action_type === 'trash_draft' ? 'doc' : 'pen'} /></span>
				<h5 data-cp="wi.title">
					{row.target_label_narrow ? (
						<>
							<span className="cp-wide">{row.target_label}</span>
							<span className="cp-narrow">{row.target_label_narrow}</span>
						</>
					) : row.action_type === 'trash_draft' && row.target_label ? tr('moveToTrashLabel', 'Move to the Trash: %s', row.target_label) : row.target_label || (kind ? `${kind.pending} ${row.target_path || ''}`.trim() : '')}
				</h5>
				<span className="cp-pill cp-pill--amber" data-cp="pill" data-cp-state="amber">
					<span className="cp-wide">{copy.pill || i18n.waitingPill || 'Waiting for you'}</span>
					<span className="cp-narrow">{i18n.forYouPill || 'For you'}</span>
				</span>
				<span className="cp-src cp-wide" data-cp="src">{copy.src || i18n.notLiveYet || 'Not live yet'}</span>
			</div>
			{row.reason ? (
				<div className="cp-wi__sub" data-cp="wi.sub">
					{/* The search it is for, in the keyword style, as the agent wrote it elsewhere; the phone keeps it plain. */}
					{/* Each existing page it names links to it (`reason_links`, the backend's): every mention of a post is a link. */}
					<span className="cp-wide">
						{[].concat(marked(String(row.reason), (row.keyword ? [row.keyword] : []).concat(keywords || []).filter((k) => String(row.reason).includes(k) && !(row.reason_links || []).some((l) => l && l.text && l.text.includes(k))).slice(0, 1), [], null, 'sub')).map((part, i) =>
							typeof part === 'string' ? <React.Fragment key={`sub-t${i}`}>{linkNames(part, row.reason_links, `sub${i}`)}</React.Fragment> : part
						)}
					</span>
					<span className="cp-narrow">{linkNames(row.reason_narrow || row.reason, row.reason_links, 'subn')}</span>
				</div>
			) : null}
			{preview ? (
				<>
					<div className="cp-wi__cols cp-wide">
						<PreviewCol side={preview.now} title={i18n.previewNowH || 'Now on your site'} shop={shop} />
						<PreviewCol side={preview.after} after title={i18n.previewAfterH || 'After this fix'} shop={shop} />
					</div>
					<PreviewToggle preview={preview} shop={shop} />
				</>
			) : null}
			{row.action_type === 'generate_post' && (row.draft || builtOn.length) ? <DraftDoc draft={row.draft} builtOn={builtOn} /> : null}
			{(!mini || row.action_type === 'trash_draft') && copy.keep ? (
				<div className="cp-wi__keep" data-cp="wi.keep">
					<Ico name={row.action_type === 'generate_post' ? 'file' : followed ? 'undo' : 'shield'} />
					<span className="cp-wide">{copy.keep}</span>
					<span className="cp-narrow">{followed ? copy.keep : copy.keepShort || copy.keep}</span>
				</div>
			) : null}
			{wait ? (
				<div className="cp-wi__actions"><span className="cp-wi__wait" data-cp="wi.wait">{wait}</span></div>
			) : stripHere ? (
				<div className="cp-wide"><Permit row={row} busy={busy} decide={decide} press={press} pressed={pressed} mini={mini} older={older} followed={followed} /></div>
			) : null}
			{error ? <div className="saiap-setup-stream__work-error" role="alert" data-cp="event">{error}</div> : null}
		</div>
	);
}

function AgentRow({ row, at, onDecided, readOnly, perms, actions, press, waiting, strip, noAllowed, answered }) {
	const kind = AGENT_ACTIONS[row.action_type];
	const happened = row.state === 'executed' || row.state === 'reverted';
	const verb = kind ? (happened ? kind.done : kind.pending) : String(row.action_type || '').replace(/_/g, ' ');
	const target = row.target_label || row.target_path || '';
	const [busy, guard] = useInFlight();
	const [error, setError] = useState('');
	const can = readOnly ? {} : row.can || {};
	const proposed = row.state === 'proposed';
	// The latest Allow once of this kind was this change (round 3a `allowed_once`).
	const perm = (perms || []).find((p) => p.action_type === row.action_type);
	const allowedOnce = !!(perm && perm.allowed_once && String(perm.allowed_once.action_id) === String(row.id));
	// The change whose yes was Always allow: the latest of its kind asked about before Always began.
	const since = perm && perm.always_since ? toEpochMs(perm.always_since) : null;
	const grantedAlways =
		!!since &&
		!row.always_allowed &&
		(actions || [])
			.filter((r) => r.action_type === row.action_type && (toEpochMs(r.created_at) || 0) <= since)
			.sort((a, b) => (toEpochMs(b.created_at) || 0) - (toEpochMs(a.created_at) || 0))
			.findIndex((r) => String(r.id) === String(row.id)) === 0;
	const decide = (decision, choice) => {
		setError('');
		guard(() => decideAction(row.id, decision, choice === 'always'))
			.then((res) => onDecided(row, res.state, choice))
			.catch((err) => {
				setError(
					err.message ||
						(decision === 'revert' ? i18n.undoFailed : '') ||
						i18n.decideFailed ||
						'That did not go through, so nothing on the page changed. Try again in a minute.'
				);
			});
	};
	// Her undo waits for her site to pick it up (site-collect.php): said under the change, which stays live until then.
	const undoWaits = row.collect && row.collect.mode === 'revert' ? <Event icon="clock">{i18n.collectUndo || 'Your undo is waiting for your site to pick it up.'}</Event> : null;
	// The answer the customer gave on this page, or the one that let it run.
	let stateNote = AGENT_STATE_NOTES[row.state];
	if ((row.state === 'queued' || row.state === 'approved') && row.choice !== 'always') {
		// N38: the day it goes live when the backend says it (an allowed change dated later), else "next".
		stateNote = queuedChangeNote(row);
	} else if ((row.state === 'queued' || row.state === 'approved') && row.choice === 'always') {
		stateNote = tr('allowedAlways', 'I\'ll make changes like this without asking from now on (%s), starting with this one. It shows here as done once it\'s on your page.', kindOf(row));
	}
	// A kind that asks ran without Always allow and not from her own words: she allowed it once, even when a later
	// change of the same kind holds the kind's Allow once record now (`allowed_once` keeps only the latest).
	const askedOnce =
		allowedOnce ||
		(row.state === 'executed' && !row.always_allowed && !grantedAlways && !(row.params && row.params.from_customer) && !!WAITING_COPY[row.action_type] && !(since && (toEpochMs(row.created_at) || 0) > since));
	if (row.state === 'executed' && !row.choice && (askedOnce || grantedAlways) && row.target_label) {
		// A change she saw and said yes to, now done: one line naming what she
		// saw (View opens a post), then her answer: Always allow as her own
		// words with the moment she gave it, or that she allowed it once.
		const copy = WAITING_COPY[row.action_type] || {};
		const home = String(config.homeUrl || '/').replace(/\/$/, '');
		const view = row.action_type === 'generate_post' && row.target_path ? `${home}${row.target_path}` : '';
		// A small change asked about on a mini card (no before and after to see) and always allowed there, run later:
		// its place keeps only her answer; what it did is reported when it runs (mock 4.3: links, photo descriptions).
		const miniCard = !(row.preview || (row.params && row.params.preview)) && row.action_type !== 'generate_post';
		const ranLater = since && row.executed_at && (toEpochMs(row.executed_at) || 0) > since;
		if (grantedAlways && miniCard && ranLater) {
			if (answered) return null;
			return <You label={`${copy.q || i18n.askQuestion || 'May I make this change?'} \u00b7 ${clockTime(since)}`} text={i18n.alwaysAllow || 'Always allow'} />;
		}
		return (
			<>
				<div className="cp-done" data-cp="done" data-action-id={row.id}>
					<Ico name="check" />
					<span>
						{row.fix_updated && row.executed_at ? tr('fixUpdatedAt', '%1$s. Updated at %2$s', row.target_label, clockTime(row.executed_at)) : row.target_label}
						{/* Allowed once: said on the line itself, after its words (mock 5.1). */}
						{!grantedAlways && !noAllowed ? (
							<>
								{' '}
								<span className="cp-allowed" data-cp="allowed">
									<Ico name="check" />
									{i18n.allowedOnceLabel || 'You allowed this once'}
								</span>
							</>
						) : null}
					</span>
					{view ? (
						<a className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" href={view} target="_blank" rel="noopener noreferrer">
							{i18n.view || 'View'}
						</a>
					) : null}
					{/* Undo it from here, the way Results does, while it is live and can be put back (Christian 2026-10-29). */}
					{can.revert && !undoWaits && DONE_UNDO[row.action_type] ? (
						<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" disabled={busy} onClick={() => decide('revert')}>
							<Ico name="undo" />
							{DONE_UNDO[row.action_type] === 'revert' ? i18n.revert || 'Revert' : i18n.undo || 'Undo'}
						</button>
					) : null}
				</div>
				{error ? <Event icon="info">{error}</Event> : null}
				{undoWaits}
				{grantedAlways && !answered ? (
					<>
						<You label={`${copy.q || i18n.askQuestion || 'May I make this change?'} \u00b7 ${clockTime(since)}`} text={i18n.alwaysAllow || 'Always allow'} />
						{noAllowed ? null : (
							<span className="cp-allowed" data-cp="allowed">
								<Ico name="check" />
								{tr('alwaysLabel', 'You always allow %s', kindOf(row))}
							</span>
						)}
					</>
				) : null}
			</>
		);
	}
	// A version a later one replaced: drawn above it while that one waits (mock 3.5a), and gone once it has landed (3.6).
	if (row.replaced_by) {
		const newer = (actions || []).find((a) => String(a.id) === String(row.replaced_by));
		if (!newer || newer.state !== 'proposed') return null;
		const v = String(newer.target_label || '').match(/version (\d+)$/);
		return <WaitingChange row={row} busy={busy} decide={decide} press={null} pressed={new Set()} wait={v ? tr('replacedByVersion', 'Replaced by version %s below', v[1]) : i18n.replacedBelow || 'Replaced by the change below'} stripHere={false} error="" keywords={waiting && waiting.keywords} />;
	}
	if (!proposed) {
		// Done, undone, skipped or failed: one work row, the note under it, and
		// the permission it ran under.
		return (
			<>
				<Work>
					<span data-action-id={row.id} hidden />
					<WorkRow
						icon={row.action_type === 'add_inbound_links' ? 'link' : row.action_type === 'generate_post' ? 'doc' : 'pen'}
						label={`${verb}${target ? ` ${target}` : ''}`}
						meta={row.state === 'collecting' ? i18n.collectWait || 'Waiting for your site to pick this up' : at ? clockTime(at) : ''}
						state={AGENT_ROW_STATE[row.state] || 'done'}
						sub={stateNote && !row.choice ? stateNote : ''}
						more={row.state === 'executed' && row.reason ? { lines: [row.reason] } : null}
					/>
				</Work>
				{row.choice && stateNote ? <span className="cp-allowed cp-allowed--note" data-cp="allowed"><Ico name="check" />{stateNote}</span> : null}
				{(row.state === 'executed' && row.always_allowed) || (!row.choice && grantedAlways) ? (
					<span className="cp-allowed" data-cp="allowed">
						<Ico name="check" />
						{tr('alwaysLabel', 'You always allow %s', kindOf(row))}
					</span>
				) : row.state === 'executed' && !row.choice && allowedOnce ? (
					<span className="cp-allowed" data-cp="allowed">
						<Ico name="check" />
						{i18n.allowedOnceLabel || 'You allowed this once'}
					</span>
				) : null}
				{undoWaits}
				{row.state === 'executed' && can.revert && !undoWaits ? (
					<div className="cp-actions">
						<button type="button" className="cp-btn" data-cp="btn" disabled={busy} onClick={() => decide('revert')}>
							{i18n.undo || 'Undo'}
						</button>
					</div>
				) : null}
				{error ? <Event icon="info">{error}</Event> : null}
			</>
		);
	}
	// Waiting for a yes: the card, what changes, and the permission strip (or where things stand).
	const w = (waiting && waiting.byId[String(row.id)]) || { wait: '', stripHere: true, pressed: new Set() };
	// The live change of mine this one fixes (`follows`), when there is one.
	const followed = row.follows ? (actions || []).find((a) => String(a.id) === String(row.follows)) || { id: row.follows } : null;
	// The strip alone: pinned under the thread on a phone (`pinned`), where the card's own strip is hidden.
	if (strip) {
		if (readOnly || !(can.approve || can.skip)) return null;
		return (
			<div className={strip === 'pinned' ? 'cp-narrow' : 'cp-wide'}>
				<Permit row={row} busy={busy} decide={decide} press={press} pressed={w.pressed} pinned={strip === 'pinned'} mini={!(row.preview || (row.params && row.params.preview)) && row.action_type !== 'generate_post'} older={w.older} followed={followed} />
			</div>
		);
	}
	return (
		<WaitingChange
			row={row}
			busy={busy}
			decide={decide}
			press={readOnly ? null : press}
			pressed={w.pressed}
			wait={readOnly ? i18n.pausedWaiting || 'This was waiting for your go-ahead when your trial ended. Nothing on the page changed.' : w.wait}
			stripHere={!readOnly && w.stripHere && (can.approve || can.skip)}
			error={error}
			keywords={waiting && waiting.keywords}
			older={w.older}
			followed={followed}
		/>
	);
}

/**
 * Where each waiting change stands in the conversation (3.4 to 3.7): replaced by a newer version of the same
 * change (the same kind on the same page), asked to be changed, or waiting with the conversation gone on past it
 * (its strip stays on its card, without the buttons already pressed; `goAhead`). `active` is the one the phone pins
 * under the thread.
 */
function waitingControls(actions, entries, setupItems) {
	// Every search term the agent has set in the keyword style, longest first.
	const kw = new Set();
	(setupItems || []).forEach((it) => (it.keywords || []).forEach((k) => k && kw.add(k)));
	(entries || []).forEach((e) => (e.keywords || []).forEach((k) => k && kw.add(k)));
	const out = { byId: {}, goAhead: false, active: null, keywords: [...kw].sort((a, b) => b.length - a.length) };
	const proposed = (actions || []).filter((r) => r.state === 'proposed').sort((a, b) => (toEpochMs(a.created_at) || 0) - (toEpochMs(b.created_at) || 0));
	proposed.forEach((row) => {
		const at = toEpochMs(row.created_at) || 0;
		const pressed = new Set(
			(entries || []).filter((e) => e.kind === 'customer' && e.presses && String(e.presses.action_id) === String(row.id)).map((e) => e.presses.does)
		);
		// A change she asked for did not happen: the card is hers again (pageFixFlow.ts).
		if (row.change_open) pressed.delete('change_it');
		// Two versions can carry the same minute, so the label's "version N" orders them when the times do not.
		const versionOf = (r) => parseInt((String(r.target_label || '').match(/version (\d+)$/) || [null, '1'])[1], 10);
		const newer =
			proposed.find((r) => r.replaces && String(r.replaces) === String(row.id)) ||
			proposed.find(
				(r) =>
					r !== row &&
					r.target_path &&
					r.target_path === row.target_path &&
					// A new version is the same kind of change: links and a rewrite of one page are two asks, not versions.
					r.action_type === row.action_type &&
					((toEpochMs(r.created_at) || 0) > at || ((toEpochMs(r.created_at) || 0) === at && versionOf(r) > versionOf(row)))
			);
		// What came after it: later in time, or anything from the customer's own press on it onwards (a press and the
		// card can carry the same minute).
		const pressAt = (entries || []).findIndex((e) => e.kind === 'customer' && e.presses && String(e.presses.action_id) === String(row.id));
		// Another change waiting beside it is not the conversation going on: each keeps its own strip (mock 4.1c).
		const waitingIds = new Set(proposed.map((r) => String(r.id)));
		const after = (entries || []).filter(
			(e, i) => (toEpochMs(e.at) > at || (pressAt >= 0 && i >= pressAt)) && !(e.kind === 'action' && waitingIds.has(String(e.action_id)))
		);
		let wait = '';
		if (newer) {
			const v = String(newer.target_label || '').match(/version (\d+)$/);
			wait = v ? tr('replacedByVersion', 'Replaced by version %s below', v[1]) : i18n.replacedBelow || 'Replaced by the change below';
		} else if (pressed.has('change_it')) {
			wait = i18n.askedChange || 'You asked for a change';
		} else if (after.length) {
			// The conversation went on past it: the card keeps its own strip, and no second copy goes under the latest
			// reply (Christian, 2026-10-28: "keep only the one on the card itself"). The head still says it waits.
			out.goAhead = true;
		}
		if (!newer && !pressed.has('change_it')) out.active = row;
		// The version this one replaces ("Show version 1"): the backend's `replaces`, else the older card for the same page.
		const olderRow = row.replaces
			? (actions || []).find((r) => String(r.id) === String(row.replaces))
			: proposed
					.filter((r) => r !== row && r.target_path && r.target_path === row.target_path && r.action_type === row.action_type)
					.filter((r) => (toEpochMs(r.created_at) || 0) < at || ((toEpochMs(r.created_at) || 0) === at && versionOf(r) < versionOf(row)))
					.pop();
		const olderN = olderRow ? String(versionOf(olderRow)) : null;
		out.byId[String(row.id)] = { wait, stripHere: !wait, pressed, older: olderRow ? { id: olderRow.id, n: olderN } : null };
	});
	return out;
}

function SetupFinished({ terminal }) {
	return (
		<Phase setup>
			{tr('setupFinished', 'Setup finished \u00b7 %s', terminal.at ? clockTime(terminal.at) : '')}
		</Phase>
	);
}

// ---------------------------------------------------------------------------
// The saved copy (mock 6.3, 6.4): ClearPost can't be reached, or can't confirm
// the subscription on this copy of the site. The proxies answered from the
// copy kept in WordPress (agent-saved-copy.php); the words around it are here.
// ---------------------------------------------------------------------------

/** How often the saved copy tries ClearPost again, in seconds. */
const SAVED_RETRY_S = 30;

/** "Gongfu Tea Sets" for the Gongfu Tea Sets page; "How Much Matcha per Cup?" for How Much Matcha per Cup? A Simple Guide. */
function shortTitle(t) {
	const title = String((t && t.title) || '');
	if (t && t.kind === 'fix') return title.replace(/ page$/i, '');
	const q = title.indexOf('? ');
	const c = title.indexOf(': ');
	if (q > 0 && (c < 0 || q < c)) return title.slice(0, q + 1);
	if (c > 0) return title.slice(0, c);
	return title;
}

/** "Sep 25", on the site's clock. */
function monthDay(ms) {
	const opts = { month: 'short', day: 'numeric' };
	try {
		return new Date(ms).toLocaleDateString('en-US', config.timezone ? { ...opts, timeZone: config.timezone } : opts);
	} catch (e) {
		return new Date(ms).toLocaleDateString('en-US', opts);
	}
}

/** The calm block, label and words side by side. `sys`: the plugin speaking, not the agent. */
function SavedCalm({ rows, sys, foot }) {
	return (
		<div className={`cp-calm${sys ? ' cp-calm--sys' : ''}`} data-cp="calm" data-cp-state={sys ? 'sys' : ''}>
			{rows.map(([label, text], i) => (
				<div key={i} className="cp-calm__row" data-cp="calm.row">
					<span>{label}</span>
					<span>{calmWords(label, text)}</span>
				</div>
			))}
			{foot ? <div className="cp-calm__foot" data-cp="calm.foot">{foot}</div> : null}
		</div>
	);
}

/**
 * What the chat shows around the saved copy: the head, the bar under it, what
 * is added to the thread, the side panel and the reply box. Null when the
 * chat is live.
 */
function useSavedView(saved, agent) {
	const down = !!saved && saved.state === 'down';
	const copy = !!saved && saved.state === 'site_copy';
	const [left, setLeft] = useState(SAVED_RETRY_S);
	const [mail, setMail] = useState({ busy: false, sentTo: '', sent: false, failed: false });

	// Unreachable: count down, then try again, every 30 seconds.
	useEffect(() => {
		if (!down) return undefined;
		const id = setInterval(() => setLeft((n) => Math.max(0, n - 1)), 1000);
		return () => clearInterval(id);
	}, [down]);
	useEffect(() => {
		if (!down || left > 0) return;
		agent.retry();
		setLeft(SAVED_RETRY_S);
	}, [down, left, agent]);

	// The plan pill in the header says it too (trial.php draws it from the same flag on the next load).
	useEffect(() => {
		if (!copy) return;
		const pill = document.querySelector('[data-cp="trial"][data-cp-state="paid"]');
		if (!pill) return;
		pill.setAttribute('data-cp-state', 'nokey');
		// A pill with no next charge to name has no line yet (no price in the pill, 2026-10-28): it gets one.
		let price = pill.querySelector('[data-cp="trial.price"]');
		if (!price) {
			price = document.createElement('span');
			price.className = 'cp-trial__price';
			price.setAttribute('data-cp', 'trial.price');
			pill.appendChild(price);
		}
		price.textContent = i18n.pillNotConfirmed || 'Subscription active \u00b7 sign-in needed';
		price.style.color = 'var(--cp-warning-text)';
	}, [copy]);

	if (!saved) return null;

	const up = Array.isArray(saved.upcoming) ? saved.upcoming : [];
	const tomorrow = up.find((t) => t.tomorrow) || null;
	const kindWord = (t) => (t.kind === 'fix' ? tr('kindPageFix', 'page fix') : tr('kindPost', 'post'));
	const panel = agent.panel;
	const todayLabel = dayLabel(Date.now());

	if (down) {
		const next = tomorrow
			? tomorrow.asks
				? tr('savedTomorrowAsks', "Tomorrow's %1$s (%2$s) waits until then, and I'll show it to you for your OK when I'm back. It isn't lost.", kindWord(tomorrow), shortTitle(tomorrow))
				: tr('savedTomorrow', "Tomorrow's %1$s (%2$s) waits until then. It isn't lost.", kindWord(tomorrow), shortTitle(tomorrow))
			: tr('savedNothingLost', 'Nothing planned is lost.');
		const tg = panel && panel.target;
		const targetField = savedTargetLine(tg);
		const sections = [];
		if (targetField) {
			const fields = [targetField];
			if (tg && tg.basis === 'search_console' && tg.baseline_clicks != null && tg.set_at) {
				fields.push({
					label: tr('savedLastReading', 'Last reading'),
					source: 'Search Console',
					value: tr('savedClicksLoaded', '%1$s clicks, last 28 days, loaded %2$s', Math.round(Number(tg.baseline_clicks)).toLocaleString('en-US'), monthDay(Date.parse(tg.set_at))),
				});
			}
			fields.push({ label: tr('savedLatest', 'Latest'), value: tr('savedCantLoad', "Can't load right now") });
			sections.push({ id: 'target', title: tr('yourTarget', 'Your target'), badge: { text: tr('savedCopy', 'Saved copy'), tone: 'plain' }, fields });
		}
		if (up.length) {
			sections.push({
				id: 'coming_up',
				title: tr('comingUp', 'Coming up'),
				badge: { text: tr('savedCopy', 'Saved copy'), tone: 'plain' },
				fields: up.map((t) => ({
					label: t.tomorrow ? tr('tomorrowDay', 'Tomorrow, %s', t.day) : t.day,
					value: t.kind === 'fix' ? tr('pageFixTitle', 'Page fix: %s', t.title) : t.draft ? tr('draftForYou', '%s, a draft for you', String(t.title).split(':')[0]) : tr('newPostTitle', 'New post: %s', t.title),
				})),
			});
		}
		return {
			head: { status: tr('cantReach', "Can't reach ClearPost"), dot: 'idle', meta: saved.when ? tr('savedCopyFrom', 'Saved copy from %s', saved.when) : tr('savedCopy', 'Saved copy') },
			bar: (
				<div className="cp-sysbar" data-cp="sysbar">
					<Ico name="info" />
					<span>
						{saved.when
							? tr('cantReachServersAt', "Can't reach ClearPost's servers. This is the copy of your chat saved in your WordPress at %s.", saved.when)
							: tr('cantReachServers', "Can't reach ClearPost's servers. This is the copy of your chat saved in your WordPress.")}
					</span>
					<span className="cp-right">
						{tr('tryingAgainIn', 'Trying again in %s', minSec(left * 1000))}
						<button type="button" className="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" style={{ fontSize: 12 }} onClick={() => setLeft(0)}>
							{tr('tryNow', 'Try now')}
						</button>
					</span>
				</div>
			),
			thread: (shown) => {
				const phases = shown.filter((it) => it.type === 'thread' && it.entry && it.entry.kind === 'phase');
				const last = phases.length ? phases[phases.length - 1].entry.label : '';
				return (
					<>
						{last !== todayLabel ? <Phase>{todayLabel}</Phase> : null}
						<SavedCalm
							sys
							rows={[
								[tr('calmUnavailable', 'Unavailable'), tr('savedUnavailable', "Sending me messages, today's live status, and your latest Search Console numbers.")],
								[tr('calmSafe', "What's safe"), <><b>{tr('savedSafeLead', 'Your site, and everything on it.')}</b>{` ${tr('savedSafeRest', "What's live stays live, and nothing on your site changes while ClearPost is unreachable.")}`}</>],
								[tr('calmWhatNext', 'What happens next'), tr('savedReconnects', 'It reconnects by itself every 30 seconds. %s', next)],
							]}
						/>
					</>
				);
			},
			panel: { sections },
			composer: (
				<Composer
					onSend={(text) => agent.send({ text })}
					placeholder={tr('savedPlaceholder', 'Write here. It sends as soon as ClearPost is back.')}
					hint={tr('savedHint', 'Messages you write now are kept in your WordPress and sent on reconnect.')}
				/>
			),
		};
	}

	// The subscription can't be confirmed on this copy of the site.
	const trial = saved.subscription === 'trial';
	const domain = saved.domain || config.domain || '';
	const sendLink = () => {
		setMail({ busy: true, sentTo: '', sent: false, failed: false });
		postAjax('saiap_agent_reconnect', config.feedNonce)
			.then((res) => setMail({ busy: false, sentTo: (res && res.sent_to) || '', sent: true, failed: false }))
			.catch(() => setMail({ busy: false, sentTo: '', sent: false, failed: true }));
	};
	// The address the trial started with, as this copy of WordPress kept it; ClearPost sends the link there.
	const address = config.trialEmail || '';
	let fix = address
		? tr('fixEmailTo', "Reconnect by signing in. I'll email a link to %s, the address you subscribed with. One click and I carry on.", address)
		: tr('fixEmail', "Reconnect by signing in. I'll email a link to the address you subscribed with. One click and I carry on.");
	if (mail.sent) {
		// The backend names where it sent it (masked); keep the full address only when it is the same one.
		const same = !mail.sentTo || (address[0] === mail.sentTo[0] && address.split('@')[1] === mail.sentTo.split('@')[1]);
		const to = address && same ? address : mail.sentTo;
		fix = to
			? tr('fixEmailedTo', 'Reconnect by signing in. I emailed a link to %s, the address you subscribed with. One click and I carry on.', to)
			: tr('fixEmailed', 'Reconnect by signing in. I emailed a link to the address you subscribed with. One click and I carry on.');
	} else if (mail.failed) {
		fix = tr('fixEmailFailed', "Reconnect by signing in. The email didn't go out just now. Press the button again, or write to support@clearpostplugin.com.");
	}
	const targetLine = savedTargetLine(agent.panel && agent.panel.target);
	return {
		head: { status: tr('waitingReconnect', 'Waiting for you to reconnect'), dot: 'wait', meta: todayLabel },
		bar: null,
		thread: () => (
			<>
				<Phase>{tr('today', 'Today')}</Phase>
				<AgentEntry
					entry={{
						kind: 'agent',
						paragraphs: [
							trial
								? tr('trialFineOn', "Your trial is fine. I can't work on %s right now, because I can't confirm it from this WordPress. That usually happens after a site is restored from a backup or moved, and it's quick to fix.", domain)
								: tr('subFineOn', "Your subscription is fine. I can't work on %s right now, because I can't confirm it from this WordPress. That usually happens after a site is restored from a backup or moved, and it's quick to fix.", domain),
						],
					}}
				/>
				<SavedCalm
					rows={[
						[tr('calmSafe', "What's safe"), <><b>{tr('copySafeLead', 'Everything on your site.')}</b>{` ${tr('copySafeRest', 'Nothing was changed or removed. Your plan, target and history are all here.')}`}</>],
						[
							tr('calmWaiting', "What's waiting"),
							tomorrow
								? tr('copyTomorrowWaits', "Tomorrow's %1$s, %2$s, waits until you reconnect. Nothing is skipped.", kindWord(tomorrow), shortTitle(tomorrow))
								: tr('copyPlanWaits', 'Your plan waits until you reconnect. Nothing is skipped.'),
						],
						[tr('calmHowFix', 'How to fix it'), fix],
					]}
					foot={
						<>
							<button type="button" className="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" disabled={mail.busy} onClick={sendLink}>
								{tr('emailSignIn', 'Email me a sign-in link')}
							</button>
							<span className="cp-right">
								{tr('stillStuck', 'Still stuck?')} <b style={{ color: 'var(--cp-text-2)', fontWeight: 500 }}>support@clearpostplugin.com</b>
							</span>
						</>
					}
				/>
			</>
		),
		panel: {
			sections: [
				{
					id: 'your_subscription',
					title: tr('yourSubscription', 'Your subscription'),
					badge: { text: tr('signInNeeded', 'Sign-in needed'), tone: 'amber' },
					fields: [
						{
							label: tr('subscription', 'Subscription'),
							value: trial
								? tr('trialActiveFor', 'Trial active for %s', domain)
								: saved.next_charge
									? tr('activeForNext', 'Active for %1$s, next charge %2$s', domain, saved.next_charge)
									: tr('activeFor', 'Active for %s', domain),
						},
						{ label: tr('thisWordPress', 'This WordPress'), value: tr('needsSignIn', 'Needs a sign-in') },
						{ label: tr('work', 'Work'), value: tr('waitingUntilReconnect', 'Waiting until you reconnect') },
					],
				},
				...(targetLine
					? [{
							id: 'target',
							title: tr('yourTarget', 'Your target'),
							fields: [targetLine, ...(agent.panel.target.basis === 'search_console' ? [{ label: tr('nextCheckIn', 'Next check-in'), value: nextMondayLabel(Date.now(), config.timezone) }] : [])],
						}]
					: []),
			],
		},
		composer: <Composer onSend={null} />,
	};
}

/**
 * After setup, the stream stays as the top of the Dashboard. On page load it
 * replays the setup session from the backend, adds the posts ClearPost wrote
 * (from WordPress) and the Site Agent's stored changes (from its feed), and
 * marks where the customer's last visit ends. Then it polls for new work.
 */
function DashboardChat() {
	const [token, setToken] = useState('');
	const [apiBase, setApiBase] = useState(config.apiBase || '');
	const [domain, setDomain] = useState(config.domain || '');
	const [initError, setInitError] = useState('');
	const [posts, setPosts] = useState(null);
	const [postsFailed, setPostsFailed] = useState(false);
	const [actions, setActions] = useState([]);
	// The feed has answered (or failed) once: Change it from the email waits for it.
	const [feedRead, setFeedRead] = useState(false);
	const [perms, setPerms] = useState([]);
	// ClearPost is away: the setup session saved in WordPress, and what the proxy said about it.
	const [savedSetup, setSavedSetup] = useState(null);
	const [setupSaved, setSetupSaved] = useState(null);
	// The agent's latest run (#104 feed `last_run`): one that has started and not ended is work in progress (mock 6.4b).
	const [lastRun, setLastRun] = useState(null);
	const agent = useAgentContext({ pollMs: CHAT_POLL_MS, savedCopy: true });
	const { startElse, linkError } = useEmailAnswer(agent.entries, agent.threadLoaded, agent.send);
	useEmailChange(agent, actions, feedRead);
	const waitKind = useWaitingLink(actions, feedRead && agent.threadLoaded);
	const actionsRef = useRef(actions);
	actionsRef.current = actions;
	// "Ask about this in the chat" on Results opens here with that change attached (&cp_about=, &cp_about_action=).
	const [about, setAbout] = useState(() => {
		const q = new URLSearchParams(window.location.search);
		const label = q.get('cp_about');
		return label ? { label, action_id: q.get('cp_about_action') || '', topic: q.get('cp_topic') === 'rank_tracking' ? 'rank_tracking' : '' } : null;
	});
	const clearAbout = useCallback(() => {
		setAbout(null);
		const url = new URL(window.location.href);
		url.searchParams.delete('cp_about');
		url.searchParams.delete('cp_about_action');
		url.searchParams.delete('cp_topic');
		window.history.replaceState(null, '', url.toString());
	}, []);
	const sendReply = useCallback(
		(text) =>
			about
				? agent.send({ text, about_label: about.label, about_action_id: about.action_id, ...(about.topic ? { topic: about.topic } : {}) }).then((res) => {
						clearAbout();
						return res;
					})
				: agent.send({ text }),
		[about, agent, clearAbout]
	);

	// Read once: this visit's marker stays put while the page is open.
	const lastSeenMs = useMemo(() => (parseInt(config.lastSeen, 10) || 0) * 1000, []);

	const loadHistory = useCallback(() => {
		setToken('');
		setInitError('');
		fetchStreamToken(true)
			.then((res) => {
				if (res.saved) {
					setSetupSaved(res.saved);
					setSavedSetup(res.events);
					return;
				}
				setToken(res.token);
				if (res.apiBase) setApiBase(res.apiBase);
				if (res.domain) setDomain(res.domain);
			})
			.catch((err) => setInitError(err.message || 'Failed to connect'));
	}, []);

	const loadWork = useCallback(() => {
		postAjax('saiap_chat_posts', config.nonce)
			.then((res) => {
				setPosts(res.posts || []);
				setPostsFailed(false);
			})
			.catch(() => setPostsFailed(true));
		// The Site Agent's feed ships with feat/site-agent. Until the backend
		// serves it, the proxy answers with an error and the chat shows the
		// rest, so a refusal here is never the customer's problem.
		postAjax('saiap_work_feed_load', config.feedNonce, { limit: 50, saved: 1 })
			.then((res) => {
				setActions(Array.isArray(res.actions) ? res.actions : []);
				setPerms(Array.isArray(res.permissions) ? res.permissions : []);
				setLastRun(res.last_run || null);
			})
			.catch(() => {})
			.finally(() => setFeedRead(true));
	}, []);

	// A replay that came through is kept in WordPress, for the day ClearPost cannot be reached. Only when it changed
	// since this browser last saved it, or a day has passed: every Home load posted up to 2,000 events and wrote them
	// into an option.
	const saveSetup = useCallback((events) => {
		const last = events.length ? `${events.length}:${events[events.length - 1].id}` : '';
		const key = `saiap_setup_saved_${config.domain || ''}`;
		try {
			const kept = JSON.parse(window.localStorage.getItem(key) || 'null');
			if (kept && kept.last === last && Date.now() - kept.at < 24 * 60 * 60 * 1000) return;
		} catch (e) {
			// No storage: save, as before.
		}
		postAjax('saiap_agent_save_setup', config.feedNonce, { events: JSON.stringify(events) })
			.then(() => {
				try {
					window.localStorage.setItem(key, JSON.stringify({ last, at: Date.now() }));
				} catch (e) {
					// Nothing kept: the next load saves again.
				}
			})
			.catch(() => {});
	}, []);

	useEffect(() => {
		loadHistory();
		loadWork();
		// Her site collects (site-collect.php): opening this page is a check-in, so a change waiting for her site lands
		// now, and the feed is read again when it has.
		postAjax('saiap_collect_now', config.feedNonce)
			.then((res) => {
				if (res && res.jobs) loadWork();
			})
			.catch(() => {});
		const id = setInterval(() => {
			if (!document.hidden) loadWork();
		}, CHAT_POLL_MS);
		return () => clearInterval(id);
	}, [loadHistory, loadWork]);

	// New words in the conversation come with what they report on: read the changes again when it grows (as the setup
	// chat does), so a change the agent just made or asked about shows its state now (mock 4.1c).
	const workSeen = useRef(null);
	const workEntries = agent.entries.length;
	useEffect(() => {
		if (!agent.threadLoaded) return;
		if (workSeen.current !== null && workEntries > workSeen.current) loadWork();
		workSeen.current = workEntries;
	}, [workEntries, agent.threadLoaded, loadWork]);

	const { model, connState } = useSetupStream({ apiBase, domain, token, replayOnly: true, savedEvents: savedSetup, onReplayed: saveSetup });

	// The saved copy is on screen: `down` (ClearPost unreachable) or `site_copy`
	// (the subscription can't be confirmed on this copy of the site). Mock 6.3, 6.4.
	// ClearPost answers again (the saved copy's retry got through): the rest of the page leaves the saved copy too, the
	// setup history, the changes and the calendar read afresh (mock 6.3, back to the live Dashboard).
	const wasSaved = useRef(false);
	useEffect(() => {
		if (agent.saved) {
			wasSaved.current = true;
			return;
		}
		if (!wasSaved.current || !agent.threadLoaded) return;
		wasSaved.current = false;
		setSetupSaved(null);
		loadHistory();
		loadWork();
		reloadCalendar();
	}, [agent.saved, agent.threadLoaded, loadHistory, loadWork]);
	const saved = agent.saved || setupSaved;
	const savedView = useSavedView(saved, agent);

	// A yes, a no or an undo from the chat. The row shows the outcome in place,
	// from the state the backend sent back; the next poll brings the stored row.
	// Always allow also hands the other waiting changes of that kind to
	// ClearPost (the backend does the same), so they stop asking here too.
	const listenAfter = agent.listen;
	const onDecided = useCallback((decided, state, choice) => {
		setActions((prev) => applyDecision(prev, decided, state, choice));
		reloadCalendar();
		// What she decided is the agent's cue: its next words are due, so read the conversation often for a while
		// (as after she speaks), not at the next 15-second poll (mock 4.1c). Allow once and Always allow are answered.
		if (listenAfter) listenAfter({ answer: !!choice && (state === 'queued' || state === 'approved') });
		// And they come into view: the chat follows the newest again after her decision (4.1c, 5.3).
		followRef.current = true;
		anchorRef.current = { find: null };
	}, [listenAfter]);

	const historyFailed = (!!initError && !token) || connState === 'failed';
	const historyDone = connState === 'closed' || historyFailed;
	const loaded = historyDone && (posts !== null || postsFailed);
	const failed = historyFailed || postsFailed;

	// The visit counts as seen only once the history was shown, so a failed
	// load never swallows what was new.
	const seenSent = useRef(false);
	useEffect(() => {
		if (!loaded || failed || seenSent.current) return;
		seenSent.current = true;
		postAjax('saiap_chat_seen', config.nonce).catch(() => {});
	}, [loaded, failed]);

	// Setup in the order it happened, with the stored conversation and the
	// work since merged in by time. An action the conversation places itself
	// is drawn there, not again on its own.
	const placed = useMemo(
		() => placedActionIds(agent.entries),
		[agent.entries]
	);
	const cardAt = useMemo(() => cardPlaceIds(agent.entries), [agent.entries]);
	const placedPosts = useMemo(() => placedPostIds(agent.entries), [agent.entries]);
	const work = useMemo(
		() => [
			...(posts || []).filter((p) => !placedPosts.has(String(p.id))).map(itemFromPost),
			...actions.filter((r) => !placed.has(String(r.id))).map(itemFromAction),
			...threadItems(agent.entries),
		],
		[posts, actions, placed, placedPosts, agent.entries]
	);
	const setupItems = model.terminal?.kind === 'complete'
		? [...model.items, { key: 'setup-finished', type: 'setup_finished', at: model.terminal.at }]
		: model.items;
	const items = foldEndOffers(mergeByTime(setupItems, work), !!config.readOnly);
	const autoIds = autoAnsweredIds(model.items, agent.entries);
	const answerIds = chatAnswerIds(agent.entries);
	const answeredEnds = answeredEndIds(agent.entries);
	const subscribedEnds = subscribedEndIds(agent.entries);
	const allowedAfter = allowedAfterIds(agent.entries, actions);
	const answeredAfter = answeredAfterIds(agent.entries);
	const kindOfAction = (id) => kindOfActionIn(actions, id);
	const threadHasDays = agent.entries.some((e) => e.kind === 'phase');
	const sinceIndex = lastSeenMs && !saved ? items.findIndex((it) => typeof it.at === 'number' && it.at > lastSeenMs) : -1;
	// A "Since you were last here" card in the conversation says it already, so no divider as well.
	const sinceCard = agent.entries.some((e) => e.kind === 'card' && e.card === 'since');

	// Open on the marker when there is one, so the new work is the first thing
	// read and setup is one scroll up: a return visit opens at the top of this
	// visit's "Since you were last here" (mock 4.3, T238), or at the divider.
	// Otherwise open at the newest. The place holds while the page finishes
	// drawing (cards, charts and the panel's height settle after the first
	// paint) until she scrolls, types or clicks in the thread.
	const historyRef = useRef(null);
	const dividerRef = useRef(null);
	const positioned = useRef(false);
	const anchorRef = useRef(null);
	const followRef = useRef(true);
	const placeThread = () => {
		const el = historyRef.current;
		const a = anchorRef.current;
		if (!el || !a) return;
		const at = a.find ? a.find(el) : null;
		if (at) {
			el.scrollTop += at.getBoundingClientRect().top - el.getBoundingClientRect().top - 14; // The thread's own padding, as the design draws its first line.
		} else {
			el.scrollTop = el.scrollHeight;
		}
	};
	useEffect(() => {
		const el = historyRef.current;
		if (!el || !loaded) return;
		if (!positioned.current) {
			// Opened from Results ("Open on the Dashboard", #cp-action-<id>): at that change. The id is escaped for the
			// selector: a hash such as #cp-action-%5C threw inside querySelector and blanked Home.
			const actionId = linkedActionId();
			// This visit's news: the newest "Since you were last here" card written after her last visit. A phone shows
			// only this visit's part of the conversation, so it opens at that part's start (mock 4.10).
			const phone = window.matchMedia && window.matchMedia('(max-width: 600px)').matches;
			const visitCard = (t) => {
				const cards = [...t.querySelectorAll('[data-cp="since"]')];
				const c = cards.length && lastSeenMs ? cards[cards.length - 1] : null;
				return c && Date.parse(c.getAttribute('data-at') || '') > lastSeenMs ? c : null;
			};
			// Opened from a count on Results (&cp_waiting=): at the first of those waiting cards.
			const firstWaiting = (t) => {
				if (!waitKind) return null;
				const id = waitingOfKind(actionsRef.current, waitKind)[0];
				return id ? t.querySelector(`.cp-wi[data-action-id="${id.replace(/["\\]/g, '')}"]`) : null;
			};
			anchorRef.current = {
				find: (t) =>
					(actionId && t.querySelector(`[data-action-id="${CSS.escape(actionId)}"]`)) ||
					firstWaiting(t) ||
					dividerRef.current ||
					(visitCard(t) && (phone ? [...t.children].find((c) => c.getClientRects().length) : visitCard(t))) ||
					null,
			};
		} else if (!followRef.current && el.scrollTop + el.clientHeight >= el.scrollHeight - 80) {
			// Something new arrived while she reads at the bottom: follow it.
			anchorRef.current = { find: null };
		} else if (!followRef.current) {
			return;
		}
		// Still opening (nothing touched yet): the place chosen holds as the rest arrives.
		placeThread();
		positioned.current = true;
	}, [loaded, items.length]);
	useEffect(() => {
		const el = historyRef.current;
		if (!el || !loaded || typeof ResizeObserver === 'undefined') return undefined;
		let raf = 0;
		const again = () => {
			if (!followRef.current) return;
			cancelAnimationFrame(raf);
			raf = requestAnimationFrame(placeThread);
		};
		const ro = new ResizeObserver(again);
		const watch = () => {
			ro.disconnect();
			ro.observe(el);
			[...el.children].forEach((c) => ro.observe(c));
		};
		watch();
		const mo = new MutationObserver(() => {
			watch();
			again();
		});
		mo.observe(el, { childList: true });
		const stop = () => {
			followRef.current = false;
		};
		const kinds = ['wheel', 'touchstart', 'keydown', 'mousedown'];
		kinds.forEach((k) => el.addEventListener(k, stop, { passive: true }));
		return () => {
			cancelAnimationFrame(raf);
			ro.disconnect();
			mo.disconnect();
			kinds.forEach((k) => el.removeEventListener(k, stop));
		};
	}, [loaded]);

	// The trial ended: the history stays, with no buttons and no reply box.
	const readOnly = !!config.readOnly;
	// The saved copy: the history stays, and nothing on it acts until ClearPost is back.
	const frozen = readOnly || !!saved;

	// The thread: setup as it happened, then the work since, a divider at the
	// start of each day, and the marker where this visit's news begins.
	const shown = [];
	let lastDay = '';
	items.forEach((item, i) => {
		if (i === sinceIndex && !sinceCard) shown.push({ key: 'since', type: 'since' });
		if (!threadHasDays && (item.type === 'post' || item.type === 'agent') && typeof item.at === 'number') {
			const day = dayKey(item.at);
			if (day !== lastDay && i !== sinceIndex) shown.push({ key: `day-${day}`, type: 'day', at: item.at });
			lastDay = day;
		} else if (typeof item.at === 'number') {
			// Setup's own lines and the end of setup say which day it is too: no divider for the same day (mock 3.9).
			lastDay = dayKey(item.at);
		}
		shown.push(item);
	});

	const lastVisit = lastSeenMs ? dayTime(lastSeenMs) : '';

	const proj = projectionControls(agent.entries, agent.panel);
	const waiting = waitingControls(actions, agent.entries, model.items);
	const renderOther = (item) => {
		if (item.type === 'post') return <PostRow key={item.key} post={item.post} />;
		if (item.type === 'agent') {
			return <AgentRow perms={perms} actions={actions} key={item.key} row={item.row} at={item.at} onDecided={onDecided} readOnly={frozen} press={agent.press} waiting={waiting} />;
		}
		if (item.type === 'setup_finished') return <SetupFinished key={item.key} terminal={model.terminal} />;
		if (item.type === 'day') return <Phase key={item.key}>{dayLabel(item.at)}</Phase>;
		if (item.type === 'fold') {
			return (
				<Folded key={item.key} line={item.line} at={item.at}>
					{item.hidden.map((h) => renderOther(h))}
				</Folded>
			);
		}
		if (item.type === 'thread') {
			return renderThreadEntry(item, {
				cardAt,
				send: frozen ? null : agent.send,
				changeAnswer: frozen ? null : agent.changeAnswer,
				proj,
				panel: agent.panel,
				press: frozen ? null : agent.press,
				autoIds,
				answerIds,
				answeredEnds,
				subscribedEnds,
				kindOfAction,
				startElse,
				actionRow: (id, key) => {
					const row = actions.find((r) => String(r.id) === String(id));
					return row ? (
						<AgentRow perms={perms} actions={actions} key={key} row={row} at={itemFromAction(row).at} onDecided={onDecided} readOnly={frozen} press={agent.press} waiting={waiting} noAllowed={allowedAfter.has(String(id))} answered={answeredAfter.has(String(id))} />
					) : null;
				},
			});
		}
		if (item.type === 'since') {
			return (
				<Phase key={item.key} divRef={dividerRef}>
					{tr('sinceDivider', 'Since you were last here, %s', lastVisit)}
				</Phase>
			);
		}
		return null;
	};

	// Setup is over and the first post is on its way to WordPress, but not
	// there yet (the same signal as the calendar's "Generating your first
	// post"). Once the post lands, the next poll lists it and this line goes.
	// Once the agent keeps its own record (a conversation after setup, or work
	// in its feed), that record says what it is doing: the first post is being
	// written only while a post action is under way there.
	const agentRecord = actions.length > 0 || agent.entries.some((e) => e.kind !== 'phase' && e.kind !== 'event');
	const writingFirst =
		!!config.firstPostInFlight &&
		Array.isArray(posts) &&
		posts.length === 0 &&
		(!agentRecord || actions.some((r) => r.action_type === 'generate_post' && ['approved', 'queued', 'executing'].includes(r.state)));

	const railPanel = savedView ? savedView.panel : agent.panel;
	const hasRail = !!(railPanel && Array.isArray(railPanel.sections) && railPanel.sections.length);
	const onPhone = window.matchMedia && window.matchMedia('(max-width: 600px)').matches;

	// The head: is anything waiting on the customer, and the clock.
	const nowMs = Date.now();
	// She paid today: the payment line the backend wrote on payment (#104 subscribed.ts, mock 5.4).
	const subscribedToday = agent.entries.some((e) => isSubscribedLine(e) && e.at && monthDay(Date.parse(e.at)) === monthDay(nowMs));
	let status = '';
	let statusShort = '';
	let dot = 'idle';
	let meta = dayTime(nowMs);
	if (savedView) {
		({ status, dot, meta } = savedView.head);
	} else if (readOnly) {
		status = i18n.statusPaused || 'Paused';
		meta = config.trialEndedAt
			? tr('trialEndedOn', 'Trial ended %s', dayLabel(config.trialEndedAt * 1000))
			: '';
	} else if (config.usageStoppedUntil) {
		// Usage is used up (mock 8.3): everything that uses it has stopped until the reset.
		// A trial's usage never resets, so its head says until she subscribes instead of a date.
		status = config.usageStoppedTrial
			? (i18n.statusStoppedTrial || 'Stopped until you subscribe')
			: tr('statusStoppedUntil', 'Stopped until %s', config.usageStoppedUntil);
	} else if (waitsForHer({ actions, entries: agent.entries, panel: agent.panel, proj }).any) {
		status = i18n.statusWaiting || 'Waiting for you';
		dot = 'wait';
	} else if (writingFirst) {
		status = i18n.statusWriting || 'Writing your first post';
		dot = 'live';
	} else if (subscribedToday) {
		// She paid today (mock 5.4): the payment line the backend wrote on payment (subscribed.ts) is the day's news.
		status = i18n.statusSubscribed || 'Subscribed';
		dot = 'done';
	} else if (loaded && repliedJustNow(agent.entries, nowMs)) {
		// She asked and the agent has just answered (mock 7.4): the head says so for a few minutes.
		status = i18n.statusReplied || 'Replied just now';
		dot = 'done';
	} else if (loaded && lastRun && lastRun.status === 'started' && nowMs - (toEpochMs(lastRun.at) || 0) < 30 * 60 * 1000) {
		status = i18n.statusWorking || 'Working';
		dot = 'live';
	} else if (loaded) {
		status = i18n.statusQuiet || 'Nothing needs you right now';
		statusShort = i18n.statusQuietShort || 'Nothing needs you';
	}
	// D30 (standing approval, 2026-10-23): the head after setup is the day and the time only. The notes that followed
	// it (the trial's day, "plan updated", "last visit") had no single rule across the screens, so they are gone.

	return (
		<section className={`cp-agent${hasRail ? '' : ' cp-agent--solo'} saiap-agent saiap-agent--dashboard${loaded ? ' is-loaded' : ''}`} data-cp="agent" data-cp-state={(hasRail && !onPhone) || (agent.panel && agent.panel.chip) ? '' : 'solo'}>
			<AgentHead status={status} statusShort={statusShort} dot={dot} meta={meta} metaShort={savedView ? '' : shortDayTime(nowMs)} />
			{agent.panel && agent.panel.chip ? <RailChips chips={Array.isArray(agent.panel.chips) && agent.panel.chips.length ? agent.panel.chips : [agent.panel.chip]} /> : null}
			<div className="cp-thread-wrap">
				{savedView ? savedView.bar : null}
				<div className="cp-thread saiap-thread" ref={historyRef} data-cp="thread">
					{!loaded && (
						<Event icon="clock">{i18n.chatLoading || 'Loading what ClearPost has done on your site...'}</Event>
					)}

					{loaded && buildThread(shown, { renderOther, changeAnswer: frozen ? null : agent.changeAnswer })}

					{loaded && savedView ? savedView.thread(shown) : null}

					{loaded && !frozen && agent.answering ? <Typing /> : null}

					{loaded && !frozen ? <BelowControls proj={proj} press={agent.press} /> : null}

					{loaded && writingFirst && (
						<Work>
							<WorkRow
								icon="doc"
								label={i18n.writingFirstRow || 'Writing your first post'}
								meta=""
								state="live"
								sub={i18n.writingFirst || 'It appears here, and in your Posts as a draft, when it is ready.'}
							/>
						</Work>
					)}

					{loaded && !failed && !writingFirst && items.length === 0 && (
						<Event icon="info">
							{i18n.chatEmpty ||
								'Nothing to show here yet. When ClearPost writes a post or changes a page on your site, it appears here.'}
						</Event>
					)}

					{loaded && !failed && !saved && !writingFirst && items.length > 0 && lastSeenMs > 0 && sinceIndex === -1 && (
						<Event icon="check">
							{tr('nothingNew', 'Nothing new since your last visit, %s. What comes next is in This week, just below.', lastVisit)}
						</Event>
					)}

					{loaded && !saved && config.tabsChanged ? (
						// The first visit after the tab change says what moved where, once (mock 7.7, T535). An update from
						// 2.0.94 on has read the rest before, so only Home and Calendar are news (`home`).
						<Event icon="info">
							{markedLine(tr('tabsChanged', 'The tabs changed. **Dashboard** is now **Home**, and your calendar has its own tab, **Calendar**.'), { keyBase: 'tabs' })}
							{config.tabsChanged === 'home' ? null : (
								<>
									{' '}
									{markedLine(
										tr('tabsChangedMore', '**Work** is now **Results**, and **Generate** is now **Write a post**. What I know about you is in **What I understand about you**, on the right. Your plan, billing and AI assistants are in **Settings**.'),
										{ keyBase: 'tabs2' }
									)}
								</>
							)}
						</Event>
					) : null}

					{linkError ? <Event icon="info">{linkError}</Event> : null}

					{loaded && failed && (
						<div className="saiap-setup-stream__history-error" role="status" data-cp="calm">
							<strong data-cp="calm.row">{i18n.historyFailed || 'Some of your history with ClearPost did not load.'}</strong>
							<span data-cp="calm.row">
								{i18n.historyNext ||
									'Your site and your plan are untouched, and your calendar works as usual. Press Retry to load it again.'}
							</span>
							<button
								type="button"
								className="button saiap-setup-stream__retry" data-cp="btn"
								onClick={() => {
									if (historyFailed) loadHistory();
									loadWork();
								}}
							>
								{i18n.retry || 'Retry'}
							</button>
						</div>
					)}
				</div>
				{readOnly ? (
					<div className="cp-pausebar" role="note" data-cp="pausebar">
						{i18n.pausedLine || 'Paused since your trial ended. Everything here stays readable, and nothing you wrote is lost.'}
					</div>
				) : savedView ? (
					savedView.composer
				) : (
					<>
						{waiting.active ? <AgentRow perms={perms} actions={actions} row={waiting.active} onDecided={onDecided} press={agent.press} waiting={waiting} strip="pinned" /> : null}
						<Composer onSend={sendReply} chip={about ? { label: about.label, icon: about.action_id ? 'wrench' : 'chart' } : null} onClearChip={clearAbout} />
					</>
				)}
			</div>
			{hasRail ? <Rail panel={railPanel} onEditField={frozen ? null : agent.editField} /> : null}
		</section>
	);
}

// The item drawer, for the calendar's cards (dashboard.js) and the chat's mentions.
window.saiapOpenItem = openItem;

// The panel fills the screen below its own top (agent-surface-wp.css). Its top moves with what WordPress puts above it
// (admin notices, dismissed or not), so it is measured on load, on resize and whenever the page's content changes size,
// and kept on the page root as --saiap-agent-top for whichever panel is showing.
function fitPanel(page) {
	const fit = () => {
		const panel = page.querySelector('.saiap-agent');
		if (!panel) return;
		const top = Math.max(0, Math.round(panel.getBoundingClientRect().top + window.scrollY));
		if (page.style.getPropertyValue('--saiap-agent-top') !== top + 'px') page.style.setProperty('--saiap-agent-top', top + 'px');
	};
	// The chat draws a moment after mount() (a React 18 root), so measure once it has, and whenever it moves.
	fit();
	requestAnimationFrame(fit);
	window.addEventListener('load', fit);
	window.addEventListener('resize', fit);
	if (typeof ResizeObserver !== 'undefined') new ResizeObserver(fit).observe(document.getElementById('wpbody-content') || document.body);
}

/** What Home (or setup) shows when something in it throws while it draws: the calm card, and a Retry that reloads. */
function ChatFailed() {
	return (
		<div className="saiap-setup-stream__history-error" role="status" data-cp="calm">
			<strong data-cp="calm.row">{i18n.historyFailed || 'Some of your history with ClearPost did not load.'}</strong>
			<span data-cp="calm.row">
				{i18n.historyNext || 'Your site and your plan are untouched, and your calendar works as usual. Press Retry to load it again.'}
			</span>
			<button type="button" className="button saiap-setup-stream__retry" data-cp="btn" onClick={() => window.location.reload()}>
				{i18n.retry || 'Retry'}
			</button>
		</div>
	);
}

document.addEventListener('DOMContentLoaded', () => {
	const root = document.getElementById('saiap-setup-stream-root');
	if (root) {
		mount(root, <Boundary fallback={<ChatFailed />}>{root.dataset.mode === 'dashboard' ? <DashboardChat /> : <SetupStream />}</Boundary>);
		const page = root.closest('.saiap-admin-page');
		if (page) fitPanel(page);
	}
	openItemFromUrl();
});
