/**
 * Dashboard Tab JavaScript
 *
 * Handles trial activation, SEO calendar rendering, and dashboard interactivity.
 */

/**
 * N47. What a calendar read that failed does next. During setup, or while a plan is being built, the screen keeps
 * the building state and the last good view and asks again quietly, backing off to 30 s; a failure is never drawn.
 * Outside setup it asks once more after 3 s and draws the calm error only when that fails too. A refused license and
 * an ended trial are answers, not failures, so they show at once.
 *
 * @param {string} kind What failed (saiap_dashboard_send_error's kind, or 'transport').
 * @param {number} failures Consecutive failed reads, this one included.
 * @param {boolean} setupLive Setup is running, or the plan is being built.
 * @return {{show: boolean, retryMs: number}}
 */
function saiapCalendarFailureStep(kind, failures, setupLive) {
  if (kind === 'licence' || kind === 'trial_expired') return { show: true, retryMs: 0 };
  if (setupLive) return { show: false, retryMs: Math.min(30000, 5000 * Math.pow(2, Math.max(0, failures - 1))) };
  if (failures < 2) return { show: false, retryMs: 3000 };
  return { show: true, retryMs: 0 };
}
if (typeof module !== 'undefined' && module.exports) {
  module.exports = { saiapCalendarFailureStep: saiapCalendarFailureStep };
}

(function ($) {
  'use strict';

  // Calendar state
  let calendarData = [];
  let pageFixes = []; // The Site Agent's page fixes, on the same grid as posts
  let planSlots = []; // The days the plan fills (YYYY-MM-DD, one per post slot), for the loading shapes
  let searchConsoleThrough = null; // The newest day Search Console has data for (YYYY-MM-DD), or null: none
  // N47: one calendar read at a time, quiet retries, and the last good view kept.
  let calendarInFlight = false;
  let calendarAgain = false;
  let calendarFailures = 0;
  let calendarShown = false;
  let calendarRetryTimer = null;
  let savedCopy = null; // The proxy answered from the copy saved in WordPress (agent-saved-copy.php): {state, when, upcoming, ...}
  let selectedItem = null; // The item open in the drawer: {calendar_item_id} or {action_id}
  let currentMonth = new Date();
  let calendarVariant = 'locked';
  // Usage is used up (mock 8.3): the plan waits from today to the reset. `usagePausedOn` is today and `usageResets`
  // the reset day (YYYY-MM-DD), `usageUntil` the reset day as the range says it ("Dec 1"). Empty while there is room.
  let usagePausedOn = '';
  let usageResets = '';
  let usageUntil = '';
  let trialDayLimit = 7;
  let totalPlannedCount = 0; // Total planned posts across all months (from backend)
  let endOfferMade = !!window.saiapEndOffer; // The conversation holds the trial's end offer (setup-stream.js).
  let targetSet = false; // From the side panel (setup-stream.js): before the target is set, the plan's fixes are plain proposals

  /**
   * Initialize dashboard functionality.
   */
  function initDashboard() {
    // Note: Trial start handler is in admin.js to avoid duplicate handlers
    // when both scripts are loaded on the same page.

    // Initialize calendar if present
    const $calendar = $('.saiap-seo-calendar');
    if ($calendar.length) {
      calendarVariant = $calendar.data('variant') || 'locked';
      usagePausedOn = String($calendar.data('usage-paused') || '');
      usageResets = String($calendar.data('usage-resets') || '');
      usageUntil = String($calendar.data('usage-until') || '');
      trialDayLimit = parseInt($calendar.data('trial-day-limit'), 10) || 7;

      // THE LOCKED PREVIEW IS FINISHED WHEN PHP HANDS IT OVER. It is a
      // `.saiap-seo-calendar` like any other, so this function used to fetch a
      // real calendar over the top of it: renderCalendar() clears the grid with
      // `.saiap-calendar-day').remove()` before it draws, so the 22 demo titles
      // PHP had just written were wiped on every single load. Nobody who had
      // not started a trial had ever seen that preview.
      //
      // The refusal was the harmless half. If the backend DOES answer for this
      // domain (a lapsed customer, a reinstall, a domain someone else ran a
      // trial on) the same fetch filled a screen marked "This is a preview"
      // with that site's real posts and working View Post links. So the gate is
      // the variant PHP itself decided on, not the outcome of the request.
      const isPreview = $calendar.data('preview') === true ||
        $calendar.data('preview') === 'true' ||
        calendarVariant === 'locked';

      // Before the trial: the empty month as loading shapes, from nothing.
      if ($calendar.data('pre') === true || $calendar.data('pre') === 'true') {
        currentMonth = new Date();
        renderCalendar();
      }

      if (!isPreview) {
        // Check if setup is running
        const isSetupRunning = $calendar.data('setup-running') === true || $calendar.data('setup-running') === 'true';

        if (isSetupRunning) {
          // The setup chat above reloads the page when the run is done. Until
          // then the calendar shows what has been planned so far.
          initCalendar();
        } else {
          initCalendar();
          // The stream reloads straight into the normal dashboard once setup
          // is marked complete. If the first post has not landed yet, poll for
          // it so the customer sees it arrive instead of a quiet calendar.
          if (typeof saiapAdmin !== 'undefined' && saiapAdmin.firstPostInFlight) {
            createFirstPostDraft();
          }
        }
      }
    }

    // Calendar navigation
    $(document).on('click', '.saiap-calendar-prev', navigatePrevMonth);
    $(document).on('click', '.saiap-calendar-next', navigateNextMonth);
    $(document).on('click', '.saiap-pipeline-rerun', handleRerunPipeline);

    // Calendar item interactions - clicking a card opens modal, locked items redirect to checkout
    $(document).on('click', '.saiap-calendar-item-card, .saiap-cal-item', handleCardClick);
    // On a phone: this week as a list, or the month.
    $(document).on('click', '.saiap-agenda-view', function () {
      var month = $(this).data('view') === 'month';
      $('.saiap-admin-page').toggleClass('cp-show-month', month);
      $('.saiap-agenda-view').each(function () {
        var on = ($(this).data('view') === 'month') === month;
        $(this).toggleClass('is-on', on).attr('data-cp-state', on ? 'on' : '');
      });
    });
    // A page fix opens in the item drawer, like a post (mock T500). Without the
    // drawer (no chat on this page), its card in the chat above.
    $(document).on('click', '.saiap-cal-fix', function () {
      var id = String($(this).data('action-ref') || '');
      if (typeof window.saiapOpenItem === 'function' && id) {
        window.saiapOpenItem({ action_id: id }, this);
        return;
      }
      var el = id ? document.querySelector('[data-action-id="' + id.replace(/"/g, '') + '"]') : null;
      if (el) (el.hidden ? el.parentElement : el).scrollIntoView({ block: 'center', behavior: 'smooth' });
    });
    $(document).on('click', '.saiap-calendar-day--has-item.saiap-calendar-day--locked', handleLockedDayClick);
    $(document).on('click', '.saiap-calendar-item-card__view-link', handleViewPostClick);

    // Modal close
    $(document).on('click', '.saiap-modal__close, .saiap-modal__backdrop', closeModal);

    // Review prompt handlers
    $(document).on('click', '.saiap-review-btn-positive', handleReviewPositive);
    $(document).on('click', '.saiap-review-btn-negative', handleReviewNegative);
    $(document).on('click', '.saiap-review-btn-leave-review', handleReviewClick);
    $(document).on('click', '.saiap-review-dismiss-permanent', handleReviewDismissPermanent);
    $(document).on('click', '.saiap-review-dismiss-temp', handleReviewDismissTemp);
    // Treat X/backdrop close on the review modal as a temp dismiss so the
    // server records 'dismissed_temp'; otherwise the modal re-shows on every
    // page load (saiap_should_show_review_modal returns true while status is
    // empty). Generic closeModal still fires too and hides the DOM.
    $(document).on('click', '#saiap-review-modal .saiap-modal__close, #saiap-review-modal .saiap-modal__backdrop', handleReviewDismissTemp);
    $(document).on('click', '.saiap-review-btn-send-feedback', handleReviewSendFeedback);
    $(document).on('click', '.saiap-review-btn-close', closeReviewModal);

    // Setup retry handler
    $(document).on('click', '.saiap-setup-retry-btn', handleSetupRetry);

    // Generate Now button handler
    $(document).on('click', '.saiap-generate-now-btn', handleGenerateNow);
    $(document).on('click', '.saiap-change-date-btn', handleChangeDateClick);
    $(document).on('click', '.saiap-change-date-save', handleChangeDateSave);
    $(document).on('click', '.saiap-change-date-cancel', handleChangeDateCancel);
    $(document).on('click', '.saiap-skip-item-btn', handleSkipItem);
    $(document).on('click', '.saiap-edit-item-btn', handleEditItem);
    $(document).on('click', '.saiap-edit-save-btn', handleEditSave);
    $(document).on('click', '.saiap-edit-cancel-btn', handleEditCancel);

    // GSC onboarding init lives in the `$(document).ready` block at the bottom
    // of this file; calling it from here too binds the Skip handler twice and
    // fires two `/api/trial/setup` POSTs per click (BUG-StrategySessionDuplicateEvents).
  }

  // First post polling state
  let firstPostPollingInterval = null;
  let firstPostPollCount = 0;
  const FIRST_POST_POLL_INTERVAL_MS = 10 * 1000; // 10 seconds
  const FIRST_POST_MAX_POLLS = 36; // 6 minutes max (36 * 10s)

  /**
   * Start polling for the first post to become available.
   * The first post is generated in Step 8, which runs after calendar generation.
   */
  function createFirstPostDraft() {
    firstPostPollCount = 0;
    pollForFirstPost();
  }

  /**
   * Poll the backend for first post availability.
   */
  function pollForFirstPost() {
    firstPostPollCount++;

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_create_first_post_draft',
        nonce: saiapAdmin.formNonce
      },
      success: function (response) {
        if (response.success && response.data.post_id) {
          // First post created successfully
          stopFirstPostPolling();
          // The calendar shows the draft where it lands. No banner and no
          // pop-up over the page (Christian, 2026-10-07).
          loadCalendarData();
          trackSetupEvent('first_post_created', {
            success: true,
            post_id: response.data.post_id
          });
        } else if (firstPostPollCount < FIRST_POST_MAX_POLLS) {
          // Not available yet, schedule retry
          firstPostPollingInterval = setTimeout(pollForFirstPost, FIRST_POST_POLL_INTERVAL_MS);
        } else {
          // Max polls reached, give up
          stopFirstPostPolling();
          trackSetupEvent('first_post_created', {
            success: false,
            reason: 'timeout'
          });
        }
      },
      error: function () {
        if (firstPostPollCount < FIRST_POST_MAX_POLLS) {
          // Network error, retry
          firstPostPollingInterval = setTimeout(pollForFirstPost, FIRST_POST_POLL_INTERVAL_MS);
        } else {
          // Max polls reached, give up
          stopFirstPostPolling();
          console.log('First post creation skipped after max retries');
          trackSetupEvent('first_post_created', {
            success: false,
            reason: 'network_error'
          });
        }
      }
    });
  }

  /**
   * Stop polling for first post.
   */
  function stopFirstPostPolling() {
    if (firstPostPollingInterval) {
      clearTimeout(firstPostPollingInterval);
      firstPostPollingInterval = null;
    }
  }

  /**
   * Handle setup retry button click.
   */
  function handleSetupRetry(e) {
    e.preventDefault();

    const $btn = $(e.currentTarget);
    const originalText = $btn.text();

    // Disable button and show loading state
    $btn.prop('disabled', true).text('Retrying...');

    // Track retry attempt
    trackSetupEvent('setup_retry_attempted');

    // Clear setup flag and re-trigger setup
    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_retry_setup',
        nonce: saiapAdmin.trialNonce
      },
      success: function (response) {
        if (response.success) {
          // Setup re-triggered, reload the page to show fresh progress
          window.location.reload();
        } else {
          // Show error
          $btn.prop('disabled', false).text(originalText);
          showNotice(response.data?.message || 'Failed to retry setup. Please try again.', 'error');
        }
      },
      error: function () {
        $btn.prop('disabled', false).text(originalText);
        showNotice('Network error. Please check your connection and try again.', 'error');
      }
    });
  }

  /**
   * Track setup-related analytics events.
   */
  function trackSetupEvent(eventName, params) {
    params = params || {};
    params.source = saiapAdmin.trialSource || 'unknown';

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_track_setup_event',
        nonce: saiapAdmin.trialNonce,
        event_name: eventName,
        event_params: JSON.stringify(params)
      }
    });
  }

  // ===========================================================================
  // Calendar Functions
  // ===========================================================================
  // Note: handleStartTrial is defined in admin.js to avoid duplicate handlers
  // when both scripts are loaded on the same page.

  /**
   * Initialize the SEO calendar.
   */
  function initCalendar() {
    currentMonth = new Date();
    loadCalendarData();
  }

  /**
   * Load calendar data from the API.
   */
  function loadCalendarData() {
    // The choke point, so a future caller cannot reopen the hole initDashboard
    // closed: the locked preview's grid is PHP's finished work, never ours.
    if (calendarVariant === 'locked') {
      return;
    }

    // N47. One read at a time. Setup asks every 10 s while the plan is written, and a read can take longer than
    // that, so reads stacked up on the site's PHP workers; on a shared host (LiteSpeed) the extra ones are turned
    // away before WordPress runs, which is the "could not load your calendar" no request behind it ever reached
    // ClearPost (2026-11-13 16:40 to 16:41). A read asked for meanwhile runs once, when this one ends.
    if (calendarInFlight) {
      calendarAgain = true;
      return;
    }
    calendarInFlight = true;
    clearTimeout(calendarRetryTimer);

    const $grid = $('.saiap-seo-calendar__grid');
    const $loading = $grid.find('.saiap-seo-calendar__loading');

    // Show loading, unless a good view is already on screen: a quiet refresh never blanks it.
    if (!calendarShown) {
      $loading.show();
    }

    // The plan window on screen: 35 days, Monday to Sunday, and Home's This week (yesterday to five days on), which
    // can reach past the window's ends.
    const win = planWindow();
    const wk = stripDays(win.today);
    const far = new Date(win.today.getFullYear(), win.today.getMonth(), win.today.getDate() + 6); // the phone's list
    const startDate = wk[0] < win.start ? wk[0] : win.start;
    const endDate = far > win.end ? far : win.end;

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_get_calendar_items',
        nonce: saiapAdmin.trialNonce,
        start_date: formatDate(startDate),
        end_date: formatDate(endDate),
        // Keep this read in WordPress, and stand in with it when ClearPost is away (mock 6.3, 6.4).
        saved: 1
      },
      complete: function () {
        calendarInFlight = false;
        if (calendarAgain) {
          calendarAgain = false;
          loadCalendarData();
        }
      },
      success: function (response) {
        if (response.success) {
          $loading.hide();
          calendarFailures = 0;
          calendarShown = true;
          clearDashboardError();
          savedCopy = response.data.saved || null;
          calendarData = response.data.items || [];
          pageFixes = Array.isArray(response.data.page_fixes) ? response.data.page_fixes : [];
          planSlots = Array.isArray(response.data.plan_slots) ? response.data.plan_slots : [];
          searchConsoleThrough = response.data.search_console_through || null;
          // Update total planned count (all planned items across all months)
          if (typeof response.data.total_planned_count !== 'undefined') {
            totalPlannedCount = response.data.total_planned_count;
          }
          if (response.data.plan_cadence_cap) {
            saiapAdmin.planCadenceCap = response.data.plan_cadence_cap;
          }
          renderCalendar();
        } else {
          const data = (response && response.data) || {};
          if (!calendarFailed(data.error_code === 'trial_expired' ? 'trial_expired' : data.kind || 'backend')) {
            return;
          }
          $loading.hide();
          calendarData = [];

          // An expired trial is not a failure, it is the product working as
          // designed, and it already has its own CTA on this page.
          if (data.error_code === 'trial_expired') {
            renderCalendar();
            showCalendarUpgradePrompt();
            return;
          }

          // EVERYTHING BELOW IS A READ THAT DID NOT HAPPEN, so the screen must
          // stop asserting things about the customer's site. Drawing an empty
          // month and writing 0 into "Posts Scheduled" told a customer on day
          // four that their plan had been deleted.
          showDashboardError(data);
          showCalendarUnavailable(data);
        }
      },
      error: function (xhr) {
        if (!calendarFailed('transport')) {
          return;
        }
        $loading.hide();
        calendarData = [];

        // A non-JSON answer: a WordPress fatal, a proxy page, a dropped
        // request. There is no kind to read, so it is named as what it is.
        var data = (xhr && xhr.responseJSON && xhr.responseJSON.data) || {
          kind: 'backend',
          message: 'Your site could not load your calendar.',
          next: 'Your plan and your posts are untouched. Reload this page in a minute. If it keeps happening, send us the detail below.',
          detail: xhr && xhr.status ? 'HTTP ' + xhr.status : 'no response'
        };
        showDashboardError(data);
        showCalendarUnavailable(data);
      }
    });
  }

  /**
   * N47. Count a failed read and decide (saiapCalendarFailureStep). Returns true when the failure is to be drawn;
   * otherwise the last good view (or the building state) stays and the read is asked again on a timer.
   */
  function calendarFailed(kind) {
    calendarFailures += 1;
    var setupLive = window.saiapSetupLive === true || $('.saiap-seo-calendar').data('setup-running') === true;
    var step = saiapCalendarFailureStep(kind, calendarFailures, setupLive);
    if (step.show) {
      return true;
    }
    calendarRetryTimer = setTimeout(loadCalendarData, step.retryMs);
    return false;
  }

  /**
   * The one notice that names which failure this is.
   *
   * Two screens used to be pixel-identical here: a backend refusing every
   * connection, and a backend refusing this site's licence key. One of them the
   * customer can fix in thirty seconds on the Premium tab and the other they
   * can do nothing about, and the dashboard said neither. `kind` comes from
   * saiap_dashboard_send_error() in includes/dashboard.php.
   *
   * Every string here came off the wire, so every string here is escaped. The
   * transport detail goes behind a disclosure: a customer needs to be able to
   * send it to us, and must never have to read it to understand the screen.
   */
  function showDashboardError(data) {
    data = data || {};
    var kind = data.kind || 'backend';
    var message = data.message || 'ClearPost could not read your plan.';
    var next = data.next || '';
    var detail = data.detail || '';

    clearDashboardError();

    // WordPress's own notice classes, so this needs no stylesheet of its own.
    // A refused licence is a warning because there is something to do about it;
    // the other two are errors because there is not.
    var tone = kind === 'licence' ? 'notice-warning' : 'notice-error';
    var html = '<div class="notice ' + tone + ' inline saiap-dashboard-error ' +
      'saiap-dashboard-error--' + escapeHtml(kind) + '" style="margin: 0 0 24px;" data-cp="calm" data-cp-state="sys">';
    html += '<p class="saiap-dashboard-error__message" data-cp="calm.row"><strong>' + escapeHtml(message) + '</strong></p>';
    if (next) {
      html += '<p class="saiap-dashboard-error__next" data-cp="calm.row">' + escapeHtml(next) + '</p>';
    }
    if (kind === 'licence') {
      html += '<p><a class="button button-primary" data-cp="btn" data-cp-state="primary" href="' +
        escapeHtml(premiumTabUrl()) + '">Open the Premium tab</a></p>';
    }
    if (detail) {
      html += '<p><details class="saiap-dashboard-error__detail">' +
        '<summary data-cp="calm.foot">Show the technical detail</summary>' +
        '<code>' + escapeHtml(detail) + '</code></details></p>';
    }
    html += '</div>';

    var $dashboard = $('.saiap-dashboard');
    var $status = $dashboard.find('.saiap-dashboard-status').first();
    if ($status.length) {
      $status.after(html);
    } else {
      $dashboard.prepend(html);
    }
  }

  function clearDashboardError() {
    $('.saiap-dashboard-error').remove();
  }

  /**
   * The Premium tab on this install, taken from the page we are already on so a
   * subdirectory WordPress or a renamed admin still lands in the right place.
   */
  function premiumTabUrl() {
    var url = new URL(window.location.href);
    url.searchParams.set('page', 'saiap');
    url.searchParams.set('tab', 'premium');
    return url.toString();
  }

  /**
   * Say the calendar could not be read, instead of drawing an empty month.
   *
   * Thirty blank boxes under "30-Day Content Calendar" is a claim that the
   * month is empty. It is the single most alarming thing on the failed screen
   * and it is not true.
   */
  function showCalendarUnavailable(data) {
    var $grid = $('.saiap-seo-calendar__grid');
    if (!$grid.length) return;

    // renderCalendar() normally writes this. A month header left blank above a
    // failed grid looks like a second thing that is broken.
    $grid.find('.cp-day').remove();
    $grid.find('.saiap-seo-calendar__unavailable').remove();

    var kind = (data && data.kind) || 'backend';
    var line = kind === 'licence'
      ? 'Your content calendar is not shown here because ClearPost did not accept this site\'s license key. It has not been deleted.'
      : 'ClearPost could not read your content calendar just now. It has not been deleted, and nothing on your site has changed.';

    // Inline, and copied off `.saiap-seo-calendar__loading` above it: the grid
    // is `repeat(7, 1fr)`, so a child without `grid-column: 1 / -1` is squeezed
    // into a one-seventh column.
    $grid.append('<div class="saiap-seo-calendar__unavailable" ' +
      'style="grid-column: 1 / -1; display: flex; align-items: center; justify-content: center; ' +
      'min-height: 240px; padding: 24px; text-align: center; color: #646970;">' +
      '<p data-cp="cal.over">' + escapeHtml(line) + '</p></div>');
  }

  /**
   * Update the expired trial CTA with published/pending counts.
   */
  function updateExpiredTrialCTA() {
    if (calendarVariant !== 'trial_expired') {
      return;
    }

    const $message = $('#saiap-expired-message');
    if (!$message.length) {
      return;
    }

    $message.text('Resume automated publishing to keep your content engine running.');
  }

  /**
   * Render the calendar grid.
   */
  // Set by the setup chat when setup stops on an error ('saiap:setup-stopped').
  let setupStopped = false;
  window.addEventListener('saiap:setup-stopped', function () {
    if (setupStopped) return;
    setupStopped = true;
    if ($('.saiap-agent-cal').length && (calendarData.length || pageFixes.length)) renderCalendar();
  });

  function renderCalendar() {
    const $cal = $('.saiap-agent-cal');
    const $grid = $cal.find('.saiap-seo-calendar__grid');

    // Update expired trial CTA with counts
    updateExpiredTrialCTA();

    const win = planWindow();
    const today = win.today;
    const startStr = formatDate(win.start);
    const endStr = formatDate(win.end);
    const setupRunning = $cal.data('setup-running') === true || $cal.data('setup-running') === 'true';
    const inWindow = calendarData.filter(function (i) {
      const d = i.scheduled_for ? i.scheduled_for.substring(0, 10) : '';
      return d >= startStr && d <= endStr;
    });
    const fixesInWindow = pageFixes.filter(function (f) {
      const d = f.scheduled_for ? String(f.scheduled_for).substring(0, 10) : '';
      return d >= startStr && d <= endStr;
    });
    const done = inWindow.filter(isItemPublished).length +
      fixesInWindow.filter(function (f) { return f.state === 'executed'; }).length;
    const planned = inWindow.length + fixesInWindow.length;
    // Still planning: nothing on the calendar yet, so the days that will fill
    // show as loading shapes, never as an empty month.
    const ghosts = setupRunning && planned === 0;
    // The days the plan fills (the backend's `plan_slots`): while setup runs,
    // each one shows a loading shape until something lands on it.
    const useSlots = setupRunning && planSlots.length > 0;

    $cal.find('[data-cp="cal.title"]').text(MONTH_TITLES[win.index] || ('Month ' + (win.index + 1)));
    let suffix = '';
    const isPre = $cal.data('pre') === true || $cal.data('pre') === 'true';
    // While setup runs, the plan is building until every planned post has landed; then it is the plan, counted. The
    // backend counts only the rows written so far, so the plan's own days (`plan_slots`) say when it is whole: every
    // slot day has a post or a page fix on it, the same test the loading shapes use (dayFilled).
    const filledDays = {};
    calendarData.concat(pageFixes).forEach(function (i) { if (i.scheduled_for) filledDays[String(i.scheduled_for).substring(0, 10)] = true; });
    const postsDue = planSlots.length
      ? planSlots.every(function (d) { return filledDays[String(d).substring(0, 10)]; })
      : totalPlannedCount > 0 && inWindow.length >= totalPlannedCount;
    const swappedN = inWindow.filter(function (i) { return i.replaced && i.replaced.title && (!i.status || i.status === 'planned'); }).length;
    // While setup presents the plan, the day of a post she asked for says so, as the post arrives and when the plan is
    // revised (mock 2.6, 2.11: "Gift guide, you asked").
    const planRevised = inWindow.some(function (i) { return i.replaced && freshMark({ text: i.replaced.title, at: i.replaced.at }); });
    const askedOn = {};
    if (setupRunning) {
      inWindow.forEach(function (i) {
        if (i.asked && (planRevised || justArrived(i.created_at))) askedOn[String(i.scheduled_for).substring(0, 10)] = i.asked;
      });
    }
    // A post the agent proposes while it asks her (#104 round 27, mock 4.9): the range says so, and the legend names it.
    const proposedN = pageFixes.filter(function (f) { return f.kind === 'post' && f.proposed_for_question && f.state === 'proposed'; }).length;
    const $legend = $cal.find('[data-cp="cal.legend"]');
    $legend.find('.saiap-legend-proposed').remove();
    if (proposedN && $legend.length) {
      $legend.append('<span class="saiap-legend-proposed" data-cp="legend"><i style="background:#fff;border:1px dashed var(--cp-indigo-border)"></i>Proposed, not yet agreed</span>');
    }
    if (isPre) suffix = '';
    else if (ghosts) suffix = 'planning';
    else if (setupRunning && postsDue) suffix = planned + (planned === 1 ? ' item' : ' items') + (swappedN ? ', ' + swappedN + ' changed' : '');
    else if (setupRunning) suffix = 'building';
    // Months two and three say which month they are (mock); later, the title does, and the counts are more use.
    else if (win.index > 0 && win.index < 3) suffix = 'month ' + (NUMBER_WORDS[win.index + 1] || String(win.index + 1));
    else if (proposedN) suffix = proposedN + ' proposed';
    else if (done > 0) suffix = done + ' done, ' + (planned - done) + ' to go';
    else if (planned) suffix = planned + (planned === 1 ? ' item' : ' items');
    // data-paused-from is the trial's last day; the plan pauses the day after.
    const trialEnd = parseYmd($cal.data('paused-from'));
    const pausedFrom = trialEnd ? new Date(trialEnd.getFullYear(), trialEnd.getMonth(), trialEnd.getDate() + 1) : null;
    // Setup stopped part way (the setup chat says so): how far the plan got, of the days it fills (mock 6.1).
    if (setupRunning && setupStopped && planSlots.length && planned < planSlots.length) {
      suffix = 'stopped at ' + planned + ' of ' + planSlots.length + ', the rest fills in on restart';
    }
    let range = shortDate(win.start) + ' to ' + shortDate(win.end) + (suffix ? ' \u00b7 ' + suffix : '');
    if (pausedFrom) {
      range = 'Paused since ' + shortDate(trialEnd) + ' \u00b7 ' + done + ' done, ' + (planned - done) + ' paused';
    } else if (usagePausedOn && usageUntil && !setupRunning) {
      range = shortDate(win.start) + ' to ' + shortDate(win.end) + ' \u00b7 waits until ' + usageUntil;
    }
    if (savedCopy && savedCopy.state === 'down') {
      range = savedCopy.when ? 'Saved copy from ' + savedCopy.when : 'Saved copy';
    } else if (savedCopy && savedCopy.state === 'site_copy') {
      range = shortDate(win.start) + ' to ' + shortDate(win.end) + ' \u00b7 waiting until you reconnect';
    }
    $cal.find('[data-cp="cal.range"]').text(range);
    $cal.toggleClass('cp-cal--empty', ghosts);
    if (ghosts) {
      $cal.attr('data-cp-state', 'empty');
    } else {
      $cal.removeAttr('data-cp-state');
      $cal.find('.cp-cal__over').remove();
    }

    $grid.find('.cp-day').remove();
    // The days are drawn now, so nothing is loading any more.
    $grid.find('.saiap-seo-calendar__loading').hide();

    const currentDate = new Date(win.start);
    for (let n = 0; n < 35; n++) {
      const dateStr = formatDate(currentDate);
      const isToday = dateStr === formatDate(today);
      const isPast = !isToday && currentDate < today;
      const items = inWindow.filter((i) => i.scheduled_for.substring(0, 10) === dateStr);
      const hasLockedItem = items.some((item) => isDayLocked(currentDate, null, item));

      const classes = ['cp-day'];
      const isPaused = (!!pausedFrom && !isToday && currentDate >= pausedFrom) || (!isToday && dateStr > usagePausedOn && usageWaits(currentDate));
      if (isPast) classes.push('cp-day--past');
      if (isToday) classes.push('cp-day--today');
      if (isPaused) classes.push('cp-day--paused');
      if (hasLockedItem) classes.push('saiap-calendar-day--has-item', 'saiap-calendar-day--locked');
      // Parity contract tags (test-harness/parity/CONTRACT.md): invisible.
      const dayState = [isToday ? 'today' : (isPast ? 'past' : ''), isPaused ? 'paused' : ''].filter(Boolean).join(' ');
      let html = '<div class="' + classes.join(' ') + '" data-date="' + dateStr + '" data-cp="day"' +
        (dayState ? ' data-cp-state="' + dayState + '"' : '') + '>';
      const label = currentDate.getDate() === 1
        ? '<b>' + MONTHS_SHORT[currentDate.getMonth()] + ' 1</b>'
        : String(currentDate.getDate());
      const lastDay = parseYmd($cal.data('trial-ends'));
      const askedTag = askedOn[dateStr]
        ? '<span class="cp-daytag" data-cp="daytag">' + escapeHtml(askedOn[dateStr] + ', you asked') + '</span>' : '';
      const endTag = askedTag ? askedTag : trialEnd && dateStr === formatDate(trialEnd)
        ? '<span class="cp-daytag" data-cp="daytag">Trial ended</span>'
        // Once the agent has made its end offer, the trial's last day says so (mock 4.8, 5.1).
        : lastDay && endOfferMade && dateStr === formatDate(lastDay)
          ? '<span class="cp-daytag cp-daytag--amber" data-cp="daytag" data-cp-state="amber">Trial ends</span>' : '';
      html += '<span class="cp-day__n" data-cp="day.n">' + label + endTag + '</span>';

      fixesInWindow.filter(function (f) { return String(f.scheduled_for).substring(0, 10) === dateStr; })
        .slice(0, 2).forEach(function (fix) {
          html += pageFixHtml(fix, currentDate, isToday, today);
        });
      items.slice(0, 2).forEach(function (item) {
        html += calendarItemHtml(item, currentDate, isToday);
      });

      const fromToday = Math.round((currentDate - today) / 86400000);
      const dayFilled = items.length > 0 || fixesInWindow.some(function (f) { return String(f.scheduled_for).substring(0, 10) === dateStr; });
      // Every day gets an action (D17), so while the plan is coming every day from today shows a loading shape.
      const ghostHere = !dayFilled && fromToday >= 0 && (ghosts || useSlots);
      if (ghostHere) {
        html += '<div class="cp-item cp-item--ghost" data-cp="item" data-cp-state="ghost">' +
          '<div class="cp-skel" style="width:60%"></div><div class="cp-skel" style="width:85%"></div></div>';
      }

      html += '</div>';
      $grid.append(html);
      currentDate.setDate(currentDate.getDate() + 1);
    }

    const pick = calendarPick();
    if (pick) {
      $grid.find('.cp-day[data-date="' + pick + '"]').each(function () {
        $(this).addClass('cp-day--picked').attr('data-cp-state', (String($(this).attr('data-cp-state') || '') + ' picked').trim());
      });
    }
    // The phone's list is the days from today, whichever month the grid shows for a picked day.
    if ($cal.data('view') !== 'strip') renderAgenda(today, calendarData, pageFixes, MONTH_TITLES[planWindowOf(today).index] || 'Your plan');
    renderStrip(today, ghosts || useSlots);
    markSelected();
    fadeNew();
    if (pick && !pickShown) {
      pickShown = true;
      const day = $grid.find('.cp-day--picked').get(0);
      if (day && day.scrollIntoView) day.scrollIntoView({ block: 'center' });
    }
  }

  /** The day picked in Home's This week, on the Calendar tab (`?day=`), or ''. */
  function calendarPick() {
    const $cal = $('.saiap-agent-cal');
    return $cal.data('view') === 'calendar' && /^\d{4}-\d{2}-\d{2}$/.test(String($cal.data('pick') || '')) ? String($cal.data('pick')) : '';
  }
  let pickShown = false;

  /** Home's This week: yesterday, today and the five days after. */
  function stripDays(today) {
    const out = [];
    for (let i = -1; i < 6; i++) out.push(new Date(today.getFullYear(), today.getMonth(), today.getDate() + i));
    return out;
  }

  const WK_MARK = { fix: ['wrench', 'Page fix'], post: ['doc', 'Post'], links: ['link', 'Links'], meta: ['pen', 'Title'], refresh: ['doc', 'Refresh'] };

  /**
   * Home's This week strip (Christian, 2026-10-30), from the same data and the same tile rules as the calendar, so the
   * two never disagree: one mark per action by kind, amber while it waits for her, gray with a check once done, a
   * loading shape while the plan is being built. A day opens the Calendar tab at that day.
   */
  function renderStrip(today, building) {
    const $wk = $('.saiap-wk');
    if (!$wk.length) return;
    const base = String($wk.data('calendar-url') || 'admin.php?page=saiap&tab=calendar');
    let html = '';
    stripDays(today).forEach(function (d) {
      const ds = formatDate(d);
      const isToday = ds === formatDate(today);
      const isPast = d < today;
      const marks = [];
      const on = function (x) { return String(x.scheduled_for || '').substring(0, 10) === ds; };
      // The same actions the day's calendar cell shows (two fixes, two posts), with the states its tiles have.
      pageFixes.filter(on).slice(0, 2).forEach(function (f) {
        const out = {};
        pageFixHtml(f, d, isToday, today, out);
        marks.push({ kind: f.kind === 'post' ? 'post' : (smallKind(f) || 'fix'), title: f.title || '', states: out.states || [] });
      });
      calendarData.filter(on).slice(0, 2).forEach(function (i) {
        const out = {};
        calendarItemHtml(i, d, isToday, out);
        marks.push({ kind: 'post', title: i.title || (i.keyword && i.keyword.keyword) || '', states: out.states || [] });
      });
      let body = '';
      marks.forEach(function (m) {
        const t = m.states;
        // Done only where the tile says so (live): a day that passed is not proof that its work happened.
        const mk = t.includes('wait') ? 'wait' : t.includes('proposed') ? 'proposed' : t.includes('paused') ? 'paused'
          : t.includes('live') ? 'done' : m.kind;
        const icon = mk === 'wait' || mk === 'paused' ? 'clock' : mk === 'done' ? 'check' : mk === 'proposed' ? 'plus' : WK_MARK[m.kind][0];
        body += '<span class="cp-wk__mk cp-wk__mk--' + mk + '" data-cp="wk.mark" data-cp-state="' + mk + '" title="' + escapeHtml(m.title) + '">' +
          WK_ICON[icon] + '<span class="cp-wk__lab">' + escapeHtml(WK_MARK[m.kind][1]) + '</span></span>';
      });
      if (!marks.length && building && !isPast) {
        body = '<span class="cp-wk__mk cp-wk__mk--ghost" data-cp="wk.mark" data-cp-state="ghost"><span class="cp-skel"></span></span>';
      }
      const state = [isToday ? 'today' : '', isPast ? 'past' : ''].filter(Boolean).join(' ');
      html += '<a class="cp-wk__d' + (isToday ? ' is-today' : '') + (isPast ? ' is-past' : '') + '" data-cp="wk.day"' +
        (state ? ' data-cp-state="' + state + '"' : '') + ' href="' + escapeHtml(base + '&day=' + ds) + '">' +
        '<span class="cp-wk__n" data-cp="wk.n"><span class="cp-wk__dl">' + DAYS_SHORT[d.getDay()] + '</span><span class="cp-wk__ds">' +
        DAYS_SHORT[d.getDay()].charAt(0) + '</span> <b>' + d.getDate() + '</b></span>' +
        (body || '<span class="cp-wk__none"></span>') + '</a>';
    });
    $wk.find('.cp-wk__row').html(html);
  }

  /**
   * The calendar on a phone: this week from today as a list, with a switch to
   * the month. Shown by the stylesheet at phone widths only.
   */
  function renderAgenda(today, items, fixes, title) {
    const $agenda = $('.saiap-agenda');
    if (!$agenda.length) return;
    const pick = calendarPick();
    let html = '<div class="cp-agenda__h"><h3 data-cp="agenda.title">' + escapeHtml(title || 'This week') + '</h3>' +
      '<span class="cp-seg-mini"><button type="button" class="saiap-agenda-view is-on" data-view="list" data-cp="seg.opt" data-cp-state="on">List</button>' +
      '<button type="button" class="saiap-agenda-view" data-view="month" data-cp="seg.opt">Month</button></span></div>';
    const d = new Date(today);
    for (let n = 0; n < 7; n++) {
      const ds = formatDate(d);
      let body = '';
      fixes.filter((f) => String(f.scheduled_for).substring(0, 10) === ds).forEach(function (f) {
        body += pageFixHtml(f, d, n === 0, today);
      });
      items.filter((i) => i.scheduled_for.substring(0, 10) === ds).forEach(function (i) {
        body += calendarItemHtml(i, d, n === 0);
      });
      // An empty today says what is being readied tonight: tomorrow's page fix (mock 4.10, 7.6).
      let none = 'Nothing planned';
      if (n === 0) {
        const t = new Date(d);
        t.setDate(t.getDate() + 1);
        const tomorrowFix = fixes.some(function (f) {
          return String(f.scheduled_for).substring(0, 10) === formatDate(t) && (f.state === 'approved' || f.state === 'queued');
        });
        if (tomorrowFix) none += '. Getting ' + DAYS_LONG[t.getDay()] + '\'s fix ready tonight.';
      }
      const agState = [n === 0 ? 'today' : '', ds === pick ? 'picked' : ''].filter(Boolean).join(' ');
      html += '<div class="cp-ag" data-cp="agenda.row"><div class="cp-ag__d' + (n === 0 ? ' is-today' : '') + (ds === pick ? ' is-picked' : '') + '" data-cp="agenda.day"' +
        (agState ? ' data-cp-state="' + agState + '"' : '') + '>' + DAYS_SHORT[d.getDay()] + '<b>' + d.getDate() + '</b></div><div>' +
        (body || '<div class="cp-ag__none" data-cp="agenda.none">' + escapeHtml(none) + '</div>') + '</div></div>';
      d.setDate(d.getDate() + 1);
    }
    $agenda.html(html).prop('hidden', false);
  }

  const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const DAYS_SHORT = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const DAYS_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const MONTH_TITLES = ['Your first month', 'Your second month', 'Your third month', 'Your fourth month', 'Your fifth month',
    'Your sixth month', 'Your seventh month', 'Your eighth month', 'Your ninth month', 'Your tenth month', 'Your eleventh month',
    'Your twelfth month'];
  const NUMBER_WORDS = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve'];

  /** "Sep 21" */
  /**
   * A day on a card: the weekday when it is within six days of today ("Mon"), else the month and day
   * ("Sep 21"). A bare weekday weeks away reads as this week (pilot defect 6, 2026-10-22).
   */
  function cardDay(d) {
    const away = Math.round((new Date(d.getFullYear(), d.getMonth(), d.getDate()) - calendarToday()) / 86400000);
    return Math.abs(away) <= 6 ? DAYS_SHORT[d.getDay()] : shortDate(d);
  }

  function shortDate(d) {
    return MONTHS_SHORT[d.getMonth()] + ' ' + d.getDate();
  }

  /**
   * A plan change's mark on an item ("Wins gongfu tea set", "From your answer"),
   * while the change is news: the hour after it, as the side panel's "Changed
   * just now" (mock 4.5).
   */
  function freshMark(mark) {
    const t = mark && mark.text ? Date.parse(mark.at) : NaN;
    return Number.isFinite(t) && Date.now() - t >= 0 && Date.now() - t < 3600000 ? mark : null;
  }

  /** Put on the plan in the last ten seconds: the card glows as it arrives (mock 2.4, 2.6). */
  function justArrived(createdAt) {
    const t = createdAt ? Date.parse(createdAt) : NaN;
    return Number.isFinite(t) && Date.now() - t >= 0 && Date.now() - t < 10000;
  }

  /** When a just-arrived item stops being new, as an attribute for fadeNew(); '' when it is not new. */
  function newUntil(createdAt) {
    return justArrived(createdAt) ? ' data-new-until="' + (Date.parse(createdAt) + 10000) + '"' : '';
  }

  // A new item is marked for its first 10 seconds (mock 2.6), with the "you asked" tag of its day, not for as long as
  // the page stays open (mock 2.9, a minute later): draw the calendar again once the first mark's time is up.
  let fadeTimer = null;
  function fadeNew() {
    clearTimeout(fadeTimer);
    const until = $('.cp-item[data-new-until]').map(function () {
      return +this.getAttribute('data-new-until');
    }).get();
    if (!until.length) return;
    const next = Math.min.apply(null, until);
    fadeTimer = setTimeout(function () {
      if (Date.now() >= next) renderCalendar();
      else fadeNew();
    }, Math.max(500, next - Date.now()));
  }

  /** "2026-09-29 09:00:00" (site-local, as WordPress stores post_date) as a local Date. */
  function parseLocalDateTime(s) {
    const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(s || ''));
    return m ? new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]) : null;
  }

  /** "9 AM", "2:30 PM". */
  /** "2:00 PM": the clock with its minutes. */
  function clockWords(d) {
    return (d.getHours() % 12 || 12) + ':' + String(d.getMinutes()).padStart(2, '0') + (d.getHours() < 12 ? ' AM' : ' PM');
  }

  function hourWords(d) {
    const h = d.getHours() % 12 || 12;
    return h + (d.getMinutes() ? ':' + String(d.getMinutes()).padStart(2, '0') : '') + (d.getHours() < 12 ? ' AM' : ' PM');
  }

  /** "2026-09-25" (a site-local day) as a local Date at midnight. */
  function parseYmd(s) {
    const p = String(s || '').split('-');
    return p.length === 3 ? new Date(+p[0], +p[1] - 1, +p[2]) : null;
  }

  /** Today on the site's own clock (PHP's), not the browser's. */
  function calendarToday() {
    const fromSite = parseYmd($('.saiap-agent-cal').data('today'));
    if (fromSite) return fromSite;
    const d = new Date();
    d.setHours(0, 0, 0, 0);
    return d;
  }

  /**
   * The window on screen: 35 days from the Monday of the week the plan began,
   * stepping on in 35-day months so the window always holds today.
   */
  function planWindow() {
    // On the Calendar tab, the window holding the day picked in This week (it can be in the month before or after).
    return planWindowOf(parseYmd(calendarPick()) || calendarToday());
  }

  /** The 35-day window holding `at`. */
  function planWindowOf(at) {
    const today = calendarToday();
    const anchor = parseYmd($('.saiap-agent-cal').data('plan-start')) || today;
    const monday = new Date(anchor);
    monday.setDate(anchor.getDate() - ((anchor.getDay() + 6) % 7));
    const index = Math.max(0, Math.floor(Math.round((at - monday) / 86400000) / 35));
    const start = new Date(monday);
    start.setDate(monday.getDate() + 35 * index);
    const end = new Date(start);
    end.setDate(start.getDate() + 34);
    return { start: start, end: end, index: index, today: today };
  }

  /**
   * One calendar card, as a button that opens the item. Calendar items are
   * posts; the line under the title is the search volume, or, once something
   * has happened to it, what happened.
   */
  function calendarItemHtml(item, date, isToday, out) {
    const keyword = item.keyword || {};
    const title = item.title || keyword.keyword || 'Untitled';
    const states = ['post'];
    let type = 'New post';
    let status = '';
    let mark = '';
    const st = item.status;
    // Written, and WordPress publishes it on its date: "Draft ready · Tue 9 AM", or on the day "Publishes 9 AM today".
    const publishAt = item.wp_status === 'future' && item.wp_publish_at ? parseLocalDateTime(item.wp_publish_at) : null;
    // A post swapped in for another while it is still to come: the old title stays under it (mock 2.11).
    const swapped = item.replaced && item.replaced.title && (!st || st === 'planned');
    const planMark = freshMark(item.plan_mark);
    const shownSince = parseYmd(item.in_google_since);
    if (publishAt) {
      // Delivered ahead of its date: WordPress's own status says it is scheduled, whatever the row says.
      states.push('sched');
      // She allowed it after her publish time, so it waits for the day's next slot (mock 4.1c: "Allowed · 2:00 PM").
      status = item.wp_allowed && isToday ? 'Allowed \u00b7 ' + clockWords(publishAt)
        : isToday ? 'Publishes ' + hourWords(publishAt) + ' today' : 'Draft ready \u00b7 ' + cardDay(publishAt) + ' ' + hourWords(publishAt);
      mark = ICON_CLOCK;
    } else if (st === 'published' || st === 'completed') {
      // Once Google shows it: since when, from Search Console's per-page days. Not shown, and Search Console
      // already has a day after it went out: not in Google yet. Before that nobody can know (mock 4.7 to 5.6).
      if (shownSince) {
        states.push('live');
        status = 'In Google since ' + cardDay(shownSince);
        mark = ICON_CHECK;
      } else if (searchConsoleThrough && String(searchConsoleThrough) > formatDate(date)) {
        states.push('miss');
        status = 'Not in Google yet';
        mark = ICON_INFO;
      } else {
        states.push('live');
        status = 'Published ' + cardDay(date);
        mark = ICON_CHECK;
      }
    } else if (swapped) {
      states.push('changed');
      type = 'Swapped in';
    } else if (st === 'pending_review' && date < calendarToday()) {
      // Its day has passed and it is still a draft: say so, not "waiting for you" for ever (pilot defect 12).
      states.push('quiet');
      status = 'Still a draft';
      mark = ICON_INFO;
    } else if (st === 'pending_review') {
      states.push('wait');
      status = 'Draft \u00b7 waiting for you';
      mark = ICON_CLOCK;
    } else if ((st === 'queued' || st === 'generating' || st === 'processing') && date > calendarToday()) {
      // Written ahead of its date (mock 5.1: Thursday's post, drafted on Tuesday).
      states.push('prep');
      status = 'Drafting today';
      mark = '<span class="cp-spin"></span>';
    } else if (st === 'queued' || st === 'generating' || st === 'processing') {
      states.push('work');
      status = 'Writing it now';
      mark = '<span class="cp-spin"></span>';
    } else if (planMark) {
      // A plan change just touched it ("Links updated", mock 4.5).
      states.push(planMark.added ? 'added' : 'touched');
      status = planMark.text;
    } else if (st === 'executing') {
      states.push('work');
      status = 'Working now';
      mark = '<span class="cp-spin"></span>';
    } else if (st === 'failed') {
      states.push('miss');
      status = 'Did not go out';
      mark = ICON_INFO;
    } else if (st === 'skipped') {
      states.push('quiet');
      status = 'Skipped';
    } else if (isToday) {
      states.push('now');
      type += ' \u00b7 today';
    }
    if (justArrived(item.created_at)) states.push('new');
    if (isItemLocked(item) || (usageWaits(date) && st !== 'published' && !item.wp_post_id)) {
      states.push('paused');
      if (!status) {
        status = 'Paused';
        mark = ICON_CLOCK;
      }
    }
    const waits = waitsForReconnect(item.scheduled_for, title, ['published', 'completed', 'skipped', 'failed'].includes(st));
    if (waits) {
      // It waits, so it is not today's item any more (mock 6.4): no "· today", not marked as now.
      if (states.includes('now')) states.splice(states.indexOf('now'), 1);
      type = type.replace(/ \u00b7 today$/, '');
      states.push('quiet');
      status = '';
    }
    if (out) out.states = states;
    const volume = parseInt(keyword.search_volume, 10);
    let html = '<button type="button" class="cp-item saiap-cal-item' +
      states.filter((x) => x !== 'post').map((x) => ' cp-item--' + x).join('') +
      '" data-item-id="' + escapeHtml(String(item.id)) + '"' + newUntil(item.created_at) + ' data-cp="item" data-cp-state="' + states.join(' ') + '">';
    html += '<span class="cp-item__type" data-cp="item.type">' + ICON_DOC + escapeHtml(type) + '</span>';
    html += '<span class="cp-item__t" data-cp="item.title">' + escapeHtml(title) + '</span>';
    if (swapped && !status) {
      html += '<span class="cp-item__was" data-cp="item.was">' + escapeHtml(item.replaced.title) + '</span>';
    }
    if (waits) {
      html += '<span class="cp-item__st" data-cp="item.status">' + ICON_CLOCK + 'Waits until you reconnect</span>';
    } else if (status) {
      html += '<span class="cp-item__st" data-cp="item.status">' + mark + escapeHtml(status) + '</span>';
    } else if (volume > 0) {
      html += '<span class="cp-item__m" data-cp="item.meta">' + volume.toLocaleString('en-US') + ' searches/mo</span>';
    }
    html += '</button>';
    return html;
  }

  /**
   * A page fix from the Site Agent: "#12 on Google · 1,900 searches/mo" until
   * something happens to it, then what happened. Pressing it shows its card
   * in the chat, which shares its action_id.
   */
  function pageFixHtml(fix, date, isToday, today, out) {
    // A dated new post still waiting for her yes (`kind: 'post'`, #104 71cc982): a post tile in its waiting state,
    // as the mock draws a waiting post. Pressing it shows its card in the chat, like a fix.
    if (fix.kind === 'post' && fix.proposed_for_question && fix.state === 'proposed') {
      // A post the agent proposes while it asks her where it goes (#104 round 27, mock 4.9).
      if (out) out.states = ['post', 'proposed'];
      return '<button type="button" class="cp-item saiap-cal-fix cp-item--proposed" data-action-ref="' + escapeHtml(String(fix.action_id)) +
        '" data-cp="item" data-cp-state="post proposed">' +
        '<span class="cp-item__type" data-cp="item.type">' + ICON_DOC + 'Proposed post</span>' +
        '<span class="cp-item__t" data-cp="item.title">' + escapeHtml(fix.title || '') + '</span>' +
        '<span class="cp-item__st" data-cp="item.status">' + ICON_CLOCK + 'Waiting for your answer</span></button>';
    }
    if (fix.kind === 'post') {
      const live = fix.state === 'executed';
      if (out) out.states = ['post', live ? 'live' : 'wait'];
      return '<button type="button" class="cp-item saiap-cal-fix' + (live ? ' cp-item--live' : ' cp-item--wait') +
        '" data-action-ref="' + escapeHtml(String(fix.action_id)) + '" data-cp="item" data-cp-state="post ' + (live ? 'live' : 'wait') + '">' +
        '<span class="cp-item__type" data-cp="item.type">' + ICON_DOC + 'New post</span>' +
        '<span class="cp-item__t" data-cp="item.title">' + escapeHtml(fix.title || '') + '</span>' +
        '<span class="cp-item__st" data-cp="item.status">' + (live ? ICON_CHECK + 'Published' : ICON_CLOCK + 'Waiting for you') + '</span></button>';
    }
    const states = ['fix'];
    // Every day gets an action (D17, Christian 2026-10-14): the smaller changes between posts are on the grid too, in
    // the page-fix style with their own label and icon. `kind` from the backend (CONTRACT-BACKEND.md, D17), else the
    // action type says it.
    const small = smallKind(fix);
    let type = small ? SMALL_TYPE[small][1] : 'Page fix';
    let icon = small ? SMALL_TYPE[small][0] : ICON_WRENCH;
    let status = '';
    let mark = '';
    const st = fix.state;
    const daysAway = Math.round((date - today) / 86400000);
    const planMark = freshMark(fix.plan_mark);
    if (planMark && planMark.added) type = 'Page fix, added';
    if (small && st === 'executed') {
      // A smaller change that is done reads "Done" (mock 4.5 on).
      states.push('live');
      status = 'Done';
      mark = ICON_CHECK;
    } else if (st === 'executed') {
      states.push('live');
      // Live today: where the page stood before ("Live · was #12"), while it is news.
      status = daysAway === 0 && fix.current_rank ? 'Live \u00b7 was #' + fix.current_rank : 'Live since ' + cardDay(date);
      mark = ICON_CHECK;
    } else if (calendarVariant === 'trial_expired' || usageWaits(date)) {
      states.push('paused');
      status = 'Paused';
      mark = ICON_CLOCK;
    } else if (planMark && st !== 'executing' && st !== 'failed') {
      // A plan change just touched or added it ("Wins gongfu tea set", "From your answer", mock 4.5).
      states.push(planMark.added ? 'added' : 'touched');
      status = planMark.text;
    } else if (st === 'proposed' && (targetSet || daysAway < 0)) {
      // Before the target is set the plan is still a proposal, so its fixes read as planned; one whose day has passed
      // without her yes waits for her all the same (mock 5.5: day 5, nothing approved).
      states.push('wait');
      status = 'Waiting for you';
      mark = ICON_CLOCK;
    } else if (st === 'queued' && daysAway <= 1) {
      // Queued to run: getting ready. An approved change waiting for its day reads as planned, "· today" on its day
      // (mock 2.4, 4.10, 5.x, 6.x, 7.x; a smaller change never shows "Getting ready").
      states.push('prep');
      status = 'Getting ready';
      mark = '<span class="cp-spin"></span>';
    } else if (st === 'executing') {
      states.push('work');
      status = 'Working now';
      mark = '<span class="cp-spin"></span>';
    } else if (st === 'failed') {
      states.push('miss');
      status = 'Did not go out';
      mark = ICON_INFO;
    } else if (st === 'reverted' || st === 'skipped') {
      states.push('quiet');
      status = st === 'reverted' ? 'Put back' : 'Left as it was';
      // When she put it back (#104 reverted_at): the time that day, else the day (round 23, mock 6.6).
      const backAt = st === 'reverted' && fix.reverted_at ? new Date(fix.reverted_at) : null;
      if (backAt && !isNaN(backAt.getTime())) {
        status = 'Put back by you, ' + (formatDate(backAt) === formatDate(new Date()) ? clockWords(backAt) : cardDay(backAt));
      }
    } else if (isToday) {
      states.push('now');
      type += ' \u00b7 today';
    }
    if (justArrived(fix.created_at)) states.push('new');
    const waits = waitsForReconnect(fix.scheduled_for, fix.title || '', ['executed', 'reverted', 'skipped', 'failed'].includes(st));
    if (waits) {
      if (states.includes('now')) states.splice(states.indexOf('now'), 1);
      type = type.replace(/ \u00b7 today$/, '');
      states.push('quiet');
      status = '';
    }
    // The agent put part of its own change back (#104 round 27, mock 6.6b: "Title put back Nov 27").
    if (fix.put_back && fix.put_back.at && !waits) {
      const at = new Date(fix.put_back.at);
      if (!isNaN(at.getTime())) {
        states.length = 0; states.push('fix', 'quiet');
        status = (fix.put_back.part === 'title' ? 'Title put back ' : 'Put back ') + shortDate(at);
        mark = '';
      }
    }
    if (out) out.states = states;
    const meta = [];
    if (fix.current_rank) meta.push('#' + fix.current_rank + ' on Google');
    // Checked, and not in the top N for its search (#104 round 27, mock 3.3).
    else if (fix.not_in_top) meta.push('Not in the top ' + fix.not_in_top);
    if (fix.search_volume) meta.push(Number(fix.search_volume).toLocaleString('en-US') + ' searches/mo');
    let html = '<button type="button" class="cp-item cp-item--fix saiap-cal-fix' +
      states.filter((x) => x !== 'fix').map((x) => ' cp-item--' + x).join('') +
      '" data-action-ref="' + escapeHtml(String(fix.action_id)) + '"' + newUntil(fix.created_at) + ' data-cp="item" data-cp-state="' + states.join(' ') + '">';
    html += '<span class="cp-item__type" data-cp="item.type">' + icon + escapeHtml(type) + '</span>';
    html += '<span class="cp-item__t" data-cp="item.title">' + escapeHtml(fix.title || '') + '</span>';
    if (waits) {
      html += '<span class="cp-item__st" data-cp="item.status">' + ICON_CLOCK + 'Waits until you reconnect</span>';
    } else if (status) {
      html += '<span class="cp-item__st" data-cp="item.status">' + mark + escapeHtml(status) + '</span>';
    } else if (meta.length) {
      html += '<span class="cp-item__m" data-cp="item.meta">' + escapeHtml(meta.join(' \u00b7 ')) + '</span>';
    }
    html += '</button>';
    return html;
  }

  /**
   * While the subscription can't be confirmed on this copy of the site, the
   * next planned thing (from the saved copy) waits for her to reconnect (mock 6.4).
   */
  function waitsForReconnect(scheduledFor, title, done) {
    if (!savedCopy || savedCopy.state !== 'site_copy' || done) return false;
    // Today's change that has not run waits too (mock 6.4), as well as the next thing on the plan.
    if (String(scheduledFor || '').substring(0, 10) === formatDate(calendarToday())) return true;
    if (!Array.isArray(savedCopy.upcoming) || !savedCopy.upcoming.length) return false;
    const next = savedCopy.upcoming[0];
    return String(scheduledFor || '').substring(0, 10) === next.date && String(title) === String(next.title);
  }

  const SVG_OPEN = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">';
  const ICON_DOC = SVG_OPEN + '<path d="M4 1.8h5.2L12.5 5v9.2H4z"/><path d="M9 1.8V5h3.5M6 8h4.5M6 10.5h4.5"/></svg>';
  const ICON_CHECK = SVG_OPEN + '<path d="M3.5 8.5l3 3 6-7"/></svg>';
  const ICON_CLOCK = SVG_OPEN + '<circle cx="8" cy="8" r="6"/><path d="M8 4.8V8l2.2 1.6"/></svg>';
  const ICON_WRENCH = SVG_OPEN + '<path d="M10.2 2.2a3.3 3.3 0 0 0-3.9 4.4L2.2 10.7a1.4 1.4 0 0 0 2 2l4.1-4.1a3.3 3.3 0 0 0 4.4-3.9l-2 2-1.8-.4-.4-1.8z"/></svg>';
  const ICON_INFO = SVG_OPEN + '<circle cx="8" cy="8" r="6"/><path d="M8 7.2v4M8 4.9v.1"/></svg>';
  const ICON_LINK = SVG_OPEN + '<path d="M6.5 9.5l3-3"/><path d="M7.5 4.5l1-1a2.5 2.5 0 0 1 3.5 3.5l-1 1M8.5 11.5l-1 1A2.5 2.5 0 0 1 4 9l1-1"/></svg>';
  const ICON_PEN = SVG_OPEN + '<path d="M10.5 2.5l3 3L6 13H3v-3z"/></svg>';
  const ICON_PLUS = SVG_OPEN + '<path d="M8 3.5v9M3.5 8h9"/></svg>';
  const WK_ICON = { wrench: ICON_WRENCH, doc: ICON_DOC, link: ICON_LINK, pen: ICON_PEN, clock: ICON_CLOCK, check: ICON_CHECK, plus: ICON_PLUS };
  // The smaller changes on the calendar (D17): icon and tile label, as the mock draws them.
  const SMALL_TYPE = { links: [ICON_LINK, 'Links'], meta: [ICON_PEN, 'Title and description'], refresh: [ICON_DOC, 'Post refresh'] };
  function smallKind(fix) {
    if (fix.kind) return SMALL_TYPE[fix.kind] ? fix.kind : '';
    if (fix.action_type === 'add_inbound_links') return 'links';
    if (fix.action_type === 'rewrite_meta') return 'meta';
    return '';
  }

  /**
   * Navigate to previous month.
   */
  function navigatePrevMonth(e) {
    e.preventDefault();
    currentMonth.setMonth(currentMonth.getMonth() - 1);
    loadCalendarData();
  }

  /**
   * Navigate to next month.
   */
  function navigateNextMonth(e) {
    e.preventDefault();
    currentMonth.setMonth(currentMonth.getMonth() + 1);
    loadCalendarData();
  }

  /**
   * Refresh calendar data.
   */
  function refreshCalendar(e) {
    e.preventDefault();
    loadCalendarData();
  }

  // Regenerate polling state
  let regeneratePollingInterval = null;
  let regeneratePollCount = 0;
  const REGENERATE_POLL_INTERVAL_MS = 15 * 1000; // 15 seconds
  const REGENERATE_MAX_POLLS = 40; // 10 minutes max (40 * 15s)

  // Status phrases for the regenerate pipeline
  const pipelineStatusPhrases = [
    'Archiving old keywords...',
    'Starting strategy session...',
    'Generating seed keywords...',
    'Expanding keywords via API...',
    'Classifying keywords...',
    'Analyzing content gaps...',
    'Balancing location coverage...',
    'Selecting calendar keywords...',
    'Building your new calendar...',
    'Almost done...'
  ];

  /**
   * Handle re-run pipeline button click.
   * Archives keywords, re-runs full strategy session + research + calendar.
   */
  function handleRerunPipeline(e) {
    e.preventDefault();

    var confirmMessage = 'Regenerate your content calendar?\n\n' +
      'This will:\n' +
      '• Re-run keyword research from scratch\n' +
      '• Rebuild your content calendar with fresh keywords\n' +
      '• Keep any posts that are already published or in progress\n\n' +
      'This takes 3-5 minutes. Continue?';

    if (!confirm(confirmMessage)) {
      return;
    }

    var $btn = $(e.currentTarget);
    $btn.prop('disabled', true).addClass('saiap-btn-disabled');

    // Show banner with pipeline-specific phrases
    showRegeneratingBanner(pipelineStatusPhrases[0]);

    let statusIndex = 0;
    const statusCycleInterval = setInterval(function () {
      statusIndex = (statusIndex + 1) % pipelineStatusPhrases.length;
      updateRegeneratingStatus(pipelineStatusPhrases[statusIndex]);
    }, 6000); // Slower cycling since pipeline takes longer

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      timeout: 600000, // 10 minute timeout
      data: {
        action: 'saiap_rerun_pipeline',
        nonce: saiapAdmin.trialNonce
      },
      success: function (response) {
        clearInterval(statusCycleInterval);
        $btn.prop('disabled', false).removeClass('saiap-btn-disabled');

        if (response.success) {
          var data = response.data;
          var message = data.total + ' posts created, ' + data.keywords_discovered + ' keywords discovered';

          showRegeneratingSuccess(message);

          // Refresh calendar from the GET endpoint which includes keyword join data
          // (the pipeline response items don't include nested keyword objects)
          currentMonth = new Date();
          loadCalendarData();
        } else {
          hideRegeneratingBanner();
          showNotice(response.data?.message || 'Failed to re-run pipeline', 'error');
        }
      },
      error: function (xhr, status) {
        clearInterval(statusCycleInterval);
        $btn.prop('disabled', false).removeClass('saiap-btn-disabled');
        hideRegeneratingBanner();

        if (status === 'timeout') {
          showNotice('Pipeline re-run is taking longer than expected. Please refresh the page to check status.', 'warning');
        } else {
          showNotice('Network error. Please try again.', 'error');
        }
      }
    });
  }

  /**
   * Show the regenerating banner with spinner.
   */
  function showRegeneratingBanner(initialText) {
    // Remove any existing banner
    $('.saiap-regenerating-banner').remove();

    var text = initialText || 'Starting...';
    var $banner = $('<div class="saiap-regenerating-banner">' +
      '<div class="saiap-regenerating-banner__content">' +
        '<span class="saiap-regenerating-banner__spinner"></span>' +
        '<span class="saiap-regenerating-banner__text" data-cp="cal.over">' + text + '</span>' +
      '</div>' +
    '</div>');

    // Insert after the calendar header
    $('.saiap-seo-calendar__header').after($banner);
    $banner.hide().fadeIn(300);
  }

  /**
   * Update the regenerating banner status text.
   */
  function updateRegeneratingStatus(newText) {
    var $text = $('.saiap-regenerating-banner__text');
    if (!$text.length) return;

    $text.addClass('saiap-status-fade');
    setTimeout(function () {
      $text.text(newText);
      $text.removeClass('saiap-status-fade');
    }, 300);
  }

  /**
   * Show success state in regenerating banner.
   */
  function showRegeneratingSuccess(message) {
    var $banner = $('.saiap-regenerating-banner');
    if (!$banner.length) return;

    $banner.removeClass('saiap-regenerating-banner--loading')
           .addClass('saiap-regenerating-banner--success');

    $banner.html(
      '<div class="saiap-regenerating-banner__content">' +
        '<span class="saiap-regenerating-banner__checkmark">&#10003;</span>' +
        '<span class="saiap-regenerating-banner__text" data-cp="cal.over">Done! ' + escapeHtml(message) + '</span>' +
      '</div>'
    );

    // Auto-hide after 5 seconds
    setTimeout(function () {
      $banner.fadeOut(300, function () {
        $(this).remove();
      });
    }, 5000);
  }

  /**
   * Hide the regenerating banner.
   */
  function hideRegeneratingBanner() {
    $('.saiap-regenerating-banner').fadeOut(200, function () {
      $(this).remove();
    });
  }

  /**
   * Handle click on a calendar item card.
   */
  function handleCardClick(e) {
    e.stopPropagation(); // Prevent event bubbling to day cell
    const $card = $(e.currentTarget);
    const itemId = $card.data('item-id');

    if (!itemId) return;

    const item = calendarData.find((i) => i.id === itemId);
    if (!item) return;

    // The item drawer (mock 7.1), when the chat's bundle is on this page. A
    // post ClearPost wrote with no calendar row (an orphan) has only the modal.
    if (typeof window.saiapOpenItem === 'function' && !item.is_orphan) {
      window.saiapOpenItem({ calendar_item_id: String(itemId) }, e.currentTarget);
      return;
    }
    showItemModal(item);
  }

  /** Every item on the calendar in date order, for the drawer's arrows: posts and page fixes. */
  window.saiapCalendarTargets = function () {
    var all = calendarData
      .filter(function (i) { return i.id && !i.is_orphan; })
      .map(function (i) { return { d: String(i.scheduled_for).substring(0, 10), calendar_item_id: String(i.id), action_id: null }; })
      .concat(pageFixes.map(function (f) { return { d: String(f.scheduled_for).substring(0, 10), calendar_item_id: null, action_id: String(f.action_id) }; }));
    all.sort(function (a, b) { return a.d < b.d ? -1 : a.d > b.d ? 1 : (a.action_id ? -1 : 1); });
    return all;
  };

  /** The open item wears the indigo ring on the calendar (mock T500); null clears it. */
  window.saiapCalendarSelect = function (target) {
    selectedItem = target || null;
    markSelected();
  };

  /** The side panel says whether the target is set; a proposed fix only waits for her once it is. */
  window.saiapSetTargetSet = function (value) {
    value = !!value;
    if (value === targetSet) return;
    targetSet = value;
    if (pageFixes.some(function (f) { return f.state === 'proposed'; })) renderCalendar();
  };

  /** The conversation holds the trial's end offer: the trial's last day says "Trial ends" (mock 4.8, 5.1). */
  window.saiapSetEndOffer = function (value) {
    value = !!value;
    if (value === endOfferMade) return;
    endOfferMade = value;
    if ($('.saiap-agent-cal').data('trial-ends')) renderCalendar();
  };

  /** The drawer moved a date, skipped or swapped an item: draw the calendar again. */
  window.saiapReloadCalendar = function () {
    loadCalendarData();
  };

  function markSelected() {
    $('.cp-item.cp-item--sel').each(function () {
      var $el = $(this);
      $el.removeClass('cp-item--sel');
      $el.attr('data-cp-state', String($el.attr('data-cp-state') || '').split(' ').filter(function (t) { return t && t !== 'sel'; }).join(' '));
    });
    if (!selectedItem) return;
    var sel = selectedItem.calendar_item_id
      ? '.saiap-cal-item[data-item-id="' + String(selectedItem.calendar_item_id).replace(/"/g, '') + '"]'
      : '.saiap-cal-fix[data-action-ref="' + String(selectedItem.action_id).replace(/"/g, '') + '"]';
    $(sel).each(function () {
      var $el = $(this);
      $el.addClass('cp-item--sel');
      $el.attr('data-cp-state', (String($el.attr('data-cp-state') || '') + ' sel').trim());
    });
  }

  /**
   * Handle click on a locked calendar day - redirect to checkout.
   */
  function handleLockedDayClick(e) {
    e.preventDefault();

    // Get checkout URL from localized script data
    const checkoutUrl = saiapAdmin.checkoutUrl || 'https://buy.stripe.com/7sY6oIfwqgPu1Za7vC3AY06';

    // Open checkout in new tab. The click is recorded beside it, never awaited.
    if (window.saiapUpgradeClick) {
      window.saiapUpgradeClick('calendar_locked_day');
    }
    window.open(checkoutUrl, '_blank');
  }

  /**
   * Handle click on View/Edit Post link.
   */
  function handleViewPostClick(e) {
    e.stopPropagation(); // Prevent card click from triggering

    const $link = $(e.currentTarget);
    const wpPostId = $link.data('wp-post-id');

    if (!wpPostId) return;

    // Check if this is an edit link (pending_review) or view link (published)
    const isEdit = $link.hasClass('saiap-calendar-item-card__view-link--edit');

    // Build URL - edit goes to edit screen, view goes to post permalink
    let url;
    if (isEdit) {
      // Edit screen URL
      url = saiapAdmin.adminUrl + 'post.php?post=' + wpPostId + '&action=edit';
    } else {
      // View URL - use permalink if available, otherwise edit screen
      url = saiapAdmin.adminUrl + 'post.php?post=' + wpPostId + '&action=edit';
    }

    window.open(url, '_blank');
  }

  /**
   * Show calendar item modal.
   */
  function showItemModal(item) {
    const $modal = $('#saiap-calendar-modal');
    const $body = $modal.find('.saiap-modal__body');

    const keyword = item.keyword || {};
    const difficultyClass = getDifficultyClass(keyword.keyword_difficulty || 50);
    // NOTE: 'pending_review' is the calendar item status (content generated, awaiting human review).
    // This is separate from WordPress post status ('draft', 'publish', etc.).
    const isPendingReview = item.status === 'pending_review';

    let html = '<div class="saiap-calendar-item-detail" data-cp="drawer">';

    // Prominent review banner (yellow) for pending_review items
    if (isPendingReview) {
      html += '<div class="saiap-draft-review-banner" data-cp="sec">';
      html += '<div class="saiap-draft-review-banner__icon">&#9998;</div>';
      html += '<div class="saiap-draft-review-banner__content">';
      html += '<strong data-cp="sec.h">Ready for Review!</strong>';
      html += '<p>We generated this post for you. Review it and publish when ready.</p>';
      html += '</div>';
      if (item.wp_post_id) {
        var editUrl = saiapAdmin.adminUrl + 'post.php?post=' + item.wp_post_id + '&action=edit';
        html += '<a href="' + editUrl + '" class="button button-primary saiap-draft-review-banner__cta" data-cp="btn" data-cp-state="primary" target="_blank">Review &amp; Edit Draft</a>';
      } else {
        html += '<a href="' + saiapAdmin.adminUrl + 'edit.php" class="button button-primary saiap-draft-review-banner__cta" data-cp="btn" data-cp-state="primary" target="_blank">View Posts</a>';
      }
      html += '</div>';
    }

    // Title
    html += '<h3 class="saiap-calendar-item-detail__title" data-cp="drawer.title">' + escapeHtml(item.title) + '</h3>';

    // Meta row (simplified - no need for status badge since we have the banner)
    html += '<div class="saiap-calendar-item-detail__meta" data-cp="drawer.top">';
    html += '<span class="saiap-calendar-item-detail__date">' + escapeHtml(item.scheduled_for) + '</span>';
    if (item.keyword && item.keyword.content_type) {
      html +=
        '<span class="saiap-calendar-item-detail__type saiap-calendar-item-detail__type--' +
        item.keyword.content_type +
        '">' +
        escapeHtml(item.keyword.content_type) +
        '</span>';
    }
    if (item.keyword && item.keyword.funnel_stage) {
      html +=
        '<span class="saiap-calendar-item-detail__funnel-stage saiap-calendar-item-detail__funnel-stage--' +
        item.keyword.funnel_stage +
        '">' +
        getFunnelStageLabel(item.keyword.funnel_stage) +
        '</span>';
    }
    if (!isPendingReview && item.status) {
      // Only show status badge if not showing the review banner
      html +=
        '<span data-cp="drawer.status" class="saiap-calendar-item-detail__status saiap-calendar-item-detail__status--' +
        item.status +
        '">' +
        getStatusLabel(item.status) +
        '</span>';
    }
    html += '</div>';

    // Keyword info
    if (keyword.keyword) {
      html += '<div class="saiap-calendar-item-detail__keyword" data-cp="sec">';
      html += '<strong>Target Keyword:</strong> ' + escapeHtml(keyword.keyword);
      if (keyword.search_volume || keyword.keyword_difficulty !== undefined) {
        html += '<div class="saiap-kw-metrics">';
        if (keyword.search_volume) {
          html += '<span class="saiap-kw-volume">Volume: ' + keyword.search_volume.toLocaleString() + '</span>';
        }
        if (keyword.keyword_difficulty !== undefined) {
          html +=
            '<span class="saiap-kw-difficulty saiap-kw-difficulty--' +
            difficultyClass +
            '">Difficulty: ' +
            keyword.keyword_difficulty +
            '</span>';
        }
        html += '</div>';
      }
      html += '</div>';
    }

    // Post Type Map
    html += '<div class="saiap-calendar-item-detail__post-type" data-cp="sec">';
    html += '<strong>Post Type:</strong> <span class="saiap-post-type-badge">Auto-infer</span>';
    html += '</div>';

    // Who this post is written for, assigned during strategy planning.
    // Absent on items planned before this existed, and on any item where the
    // planner had nothing more specific than the site's general reader, so
    // only render when there is a real value.
    if (item.target_audience) {
      html += '<div class="saiap-calendar-item-detail__audience" data-cp="sec">';
      html += '<strong>Written for:</strong> <span class="saiap-audience-badge">' + escapeHtml(item.target_audience) + '</span>';
      html += '</div>';
    }

    // Prompt
    if (item.prompt) {
      html += '<div class="saiap-calendar-item-detail__section" data-cp="sec">';
      html += '<h4 data-cp="sec.h">Prompt</h4>';
      html += '<p>' + escapeHtml(item.prompt) + '</p>';
      html += '</div>';
    }

    // Content brief
    if (item.content_brief) {
      html += '<div class="saiap-calendar-item-detail__section" data-cp="sec">';
      html += '<h4 data-cp="sec.h">Content Brief</h4>';
      html += '<pre>' + escapeHtml(item.content_brief) + '</pre>';
      html += '</div>';
    }

    // Actions - different buttons based on status
    html += '<div class="saiap-calendar-item-detail__actions" data-cp="drawer.foot">';
    const isPublished = item.status === 'published' || item.status === 'completed';

    if (isPendingReview) {
      // Pending review - skip/secondary action only (primary CTA is in banner above)
      html += '<button type="button" class="button saiap-skip-item-btn" data-cp="btn" data-item-id="' + item.id + '">Skip This Post</button>';
    } else if (isPublished && item.wp_post_id) {
      // Published - show View Post
      var viewUrl = saiapAdmin.adminUrl + 'post.php?post=' + item.wp_post_id + '&action=edit';
      html += '<a href="' + viewUrl + '" class="button button-primary" data-cp="btn" data-cp-state="primary" target="_blank">View Post</a>';
    } else {
      // Not yet generated - show Generate Now
      html += '<button type="button" class="button button-primary saiap-generate-now-btn" data-cp="btn" data-cp-state="primary" data-item-id="' + item.id + '">Generate Now</button>';
      html += '<button type="button" class="button saiap-edit-item-btn" data-cp="btn" data-item-id="' + item.id + '">Edit</button>';
      html += '<button type="button" class="button saiap-change-date-btn" data-cp="btn" data-item-id="' + item.id + '" data-current-date="' + escapeHtml(item.scheduled_for) + '">Change Date</button>';
      html += '<button type="button" class="button saiap-skip-item-btn" data-cp="btn" data-item-id="' + item.id + '">Skip</button>';
    }
    html += '</div>';

    html += '</div>';

    $body.html(html);
    $modal.css('display', 'flex');
  }

  /**
   * Handle Generate Now button click.
   * Uses async generation with SSE for long-running Opus model generations.
   */
  function handleGenerateNow(e) {
    e.preventDefault();
    e.stopPropagation();

    var $btn = $(this);
    var itemId = $btn.data('item-id');

    if (!itemId) {
      showNotice('Missing calendar item ID', 'error');
      return;
    }

    // Find the calendar item in our cached data
    var item = calendarData.find(function (i) {
      return i.id === itemId;
    });

    if (!item) {
      showNotice('Calendar item not found', 'error');
      return;
    }

    // Disable button and show loading state
    var originalText = $btn.text();
    $btn.prop('disabled', true).text('Starting...');

    // Show generating progress message in modal
    var $detail = $('.saiap-calendar-item-detail');
    var $existingBanner = $detail.find('.saiap-generate-progress-banner, .saiap-generate-success-banner');
    $existingBanner.remove();

    var progressHtml = '<div class="saiap-generate-progress-banner">' +
      '<div class="saiap-generate-progress-banner__icon"><span class="spinner is-active"></span></div>' +
      '<div class="saiap-generate-progress-banner__content">' +
      '<strong>Starting generation...</strong>' +
      '<p>Connecting to AI service...</p>' +
      '</div>' +
      '</div>';
    $detail.prepend(progressHtml);

    // Step 1: Start async generation to get stream URL
    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      timeout: 30000, // 30 seconds to start the job
      data: {
        action: 'saiap_generate_from_calendar',
        nonce: saiapAdmin.trialNonce,
        item_id: itemId,
        prompt: item.prompt || '',
        content_brief: item.content_brief || '',
        title: item.title || ''
      },
      success: function (response) {
        if (response.success && response.data.stream_url) {
          $btn.text('Generating...');
          // Step 2: Connect to SSE stream for real-time updates
          connectToGenerateStream(
            response.data.stream_url,
            item,
            response.data.item_id,
            response.data.title || item.title || '',
            $btn,
            originalText
          );
        } else {
          handleGenerateError($btn, originalText, response.data?.message || 'Failed to start generation', response.data?.upgrade);
        }
      },
      error: function () {
        handleGenerateError($btn, originalText, 'Network error starting generation.');
      }
    });
  }

  /**
   * Connect to SSE stream for async generation status updates.
   */
  function connectToGenerateStream(streamUrl, item, itemId, title, $btn, originalText) {
    var $detail = $('.saiap-calendar-item-detail');
    var eventSource = new EventSource(streamUrl);
    var generatedContent = null;

    // Update progress banner with current state
    eventSource.addEventListener('status', function (e) {
      try {
        var data = JSON.parse(e.data);
        updateGenerateProgressBanner(data.state);
      } catch (err) {
        // Ignore parse errors
      }
    });

    // Generation complete - create the WordPress post
    eventSource.addEventListener('done', function (e) {
      eventSource.close();
      try {
        generatedContent = JSON.parse(e.data);
        updateGenerateProgressBanner('saving');
        // Step 3: Create the WordPress post with generated content
        createCalendarPost(generatedContent, item, itemId, title, $btn, originalText);
      } catch (err) {
        handleGenerateError($btn, originalText, 'Failed to parse generated content');
      }
    });

    // Generation failed
    eventSource.addEventListener('error', function (e) {
      eventSource.close();
      try {
        var data = JSON.parse(e.data);
        handleGenerateError($btn, originalText, data.message || 'Generation failed');
      } catch (err) {
        handleGenerateError($btn, originalText, 'Generation failed');
      }
    });

    // Connection error - EventSource auto-reconnects, but we handle persistent failures
    eventSource.onerror = function () {
      // EventSource will automatically try to reconnect
      // Only close after the connection is truly dead (readyState === CLOSED)
      if (eventSource.readyState === EventSource.CLOSED) {
        handleGenerateError($btn, originalText, 'Lost connection to generation service');
      }
    };

    // Safety timeout - close after 10 minutes
    setTimeout(function () {
      if (eventSource.readyState !== EventSource.CLOSED) {
        eventSource.close();
        handleGenerateError($btn, originalText, 'Generation timed out');
      }
    }, 600000);
  }

  /**
   * Update progress banner with generation state.
   */
  function updateGenerateProgressBanner(state) {
    var $banner = $('.saiap-generate-progress-banner__content');
    if (!$banner.length) return;

    var messages = {
      'queued': { title: 'Starting generation...', desc: 'Queued for processing...' },
      'analyzing': { title: 'Generating your post...', desc: 'AI is writing your content. This may take a few minutes.' },
      'saving': { title: 'Creating post...', desc: 'Saving to WordPress...' },
      'completed': { title: 'Done!', desc: 'Post created successfully.' }
    };

    var msg = messages[state] || { title: 'Generating your post...', desc: 'Please wait...' };
    $banner.html('<strong>' + msg.title + '</strong><p>' + msg.desc + '</p>');
  }

  /**
   * Create WordPress post from generated content.
   */
  function createCalendarPost(generatedContent, item, itemId, title, $btn, originalText) {
    var $detail = $('.saiap-calendar-item-detail');

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      timeout: 60000, // 60 seconds to create post
      data: {
        action: 'saiap_create_calendar_post',
        nonce: saiapAdmin.trialNonce,
        item_id: itemId,
        title: title || generatedContent.title || '',
        content: generatedContent.content || '',
        link: generatedContent.link || '',
        linkTitle: generatedContent.linkTitle || '',
        inline_image_tasks: generatedContent.meta?.inline_image_tasks ? JSON.stringify(generatedContent.meta.inline_image_tasks) : '',
        session_id: generatedContent.session_id || ''
      },
      success: function (response) {
        // Remove progress banner
        $detail.find('.saiap-generate-progress-banner').remove();

        if (response.success) {
          var postId = response.data?.post_id;
          var postStatus = response.data?.post_status || 'draft';
          var isPublished = postStatus === 'publish';
          var editUrl = postId ? saiapAdmin.adminUrl + 'post.php?post=' + postId + '&action=edit' : null;

          // Show success banner in modal with appropriate messaging
          var bannerText = isPublished
            ? 'Your post has been published!'
            : (response.data?.held_note ? escapeHtml(response.data.held_note) : 'Your post has been created as a draft. Review it and publish when ready.');
          var buttonText = isPublished ? 'View Post' : 'Review &amp; Edit Draft';

          var successHtml = '<div class="saiap-generate-success-banner">' +
            '<div class="saiap-generate-success-banner__icon">&#10003;</div>' +
            '<div class="saiap-generate-success-banner__content">' +
            '<strong>Post Generated Successfully!</strong>' +
            '<p>' + bannerText + '</p>' +
            '</div>' +
            (editUrl ? '<a href="' + editUrl + '" class="button button-primary saiap-generate-success-banner__cta" target="_blank">' + buttonText + '</a>' : '') +
            '</div>';
          $detail.prepend(successHtml);

          // Update the item in cache
          item.status = isPublished ? 'published' : 'pending_review';
          item.wp_post_id = postId;

          // Hide the actions section
          $detail.find('.saiap-calendar-item-detail__actions').hide();

          // Refresh calendar data in background
          loadCalendarData();
        } else {
          handleGenerateError($btn, originalText, response.data?.message || 'Failed to create post');
        }
      },
      error: function () {
        handleGenerateError($btn, originalText, 'Network error creating post.');
      }
    });
  }

  /**
   * Handle generation error - show error banner and reset button.
   */
  function handleGenerateError($btn, originalText, message, upgrade) {
    var $detail = $('.saiap-calendar-item-detail');
    $detail.find('.saiap-generate-progress-banner').remove();
    $btn.prop('disabled', false).text(originalText);
    showModalError(message || 'Generation failed', upgrade);
  }

  /**
   * Show an error message inside the modal, with the backend's upgrade button when a refusal carries one
   * (usage is full, mock ch. 8).
   */
  function showModalError(message, upgrade) {
    var $detail = $('.saiap-calendar-item-detail');
    var $existingError = $detail.find('.saiap-modal-error-banner');
    $existingError.remove();

    var errorHtml = '<div class="saiap-modal-error-banner">' +
      '<div class="saiap-modal-error-banner__icon">&#10007;</div>' +
      '<div class="saiap-modal-error-banner__content">' +
      '<strong>Error</strong>' +
      '<p>' + escapeHtml(message) + '</p>' +
      (upgrade && upgrade.url && upgrade.label && /^https:\/\//.test(upgrade.url)
        ? '<p><a class="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" href="' + escapeHtml(upgrade.url) + '">' + escapeHtml(upgrade.label) + '</a></p>'
        : '') +
      '</div>' +
      '</div>';
    $detail.prepend(errorHtml);
  }

  /**
   * Handle Change Date button click - show inline date picker.
   */
  function handleChangeDateClick(e) {
    e.preventDefault();
    e.stopPropagation();

    var $btn = $(this);
    var itemId = $btn.data('item-id');
    var currentDate = $btn.data('current-date') || '';

    // Extract just the date part (YYYY-MM-DD) if it includes time
    if (currentDate && currentDate.length > 10) {
      currentDate = currentDate.substring(0, 10);
    }

    // Hide the button and show inline date picker
    $btn.hide();

    var pickerHtml = '<div class="saiap-date-edit-inline" data-item-id="' + itemId + '">' +
      '<input type="date" class="saiap-date-edit-input" value="' + escapeHtml(currentDate) + '">' +
      '<button type="button" class="button button-primary saiap-change-date-save">Save</button>' +
      '<button type="button" class="button saiap-change-date-cancel">Cancel</button>' +
      '</div>';

    $btn.after(pickerHtml);
  }

  /**
   * Handle Change Date cancel - restore the button.
   */
  function handleChangeDateCancel(e) {
    e.preventDefault();
    e.stopPropagation();

    var $picker = $(this).closest('.saiap-date-edit-inline');
    var $btn = $picker.prev('.saiap-change-date-btn');

    $picker.remove();
    $btn.show();
  }

  /**
   * Handle Change Date save - update via AJAX.
   */
  function handleChangeDateSave(e) {
    e.preventDefault();
    e.stopPropagation();

    var $saveBtn = $(this);
    var $picker = $saveBtn.closest('.saiap-date-edit-inline');
    var itemId = $picker.data('item-id');
    var newDate = $picker.find('.saiap-date-edit-input').val();

    if (!newDate) {
      showNotice('Please select a date', 'error');
      return;
    }

    // Validate date format
    if (!/^\d{4}-\d{2}-\d{2}$/.test(newDate)) {
      showNotice('Invalid date format', 'error');
      return;
    }

    // Disable buttons during save
    $saveBtn.prop('disabled', true).text('Saving...');
    $picker.find('.saiap-change-date-cancel').prop('disabled', true);

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_update_calendar_item',
        nonce: saiapAdmin.trialNonce,
        item_id: itemId,
        scheduled_for: newDate
      },
      success: function (response) {
        if (response.success) {
          showNotice('Date updated successfully', 'success');
          closeModal();
          loadCalendarData();
        } else {
          showNotice(response.data?.message || 'Failed to update date', 'error');
          $saveBtn.prop('disabled', false).text('Save');
          $picker.find('.saiap-change-date-cancel').prop('disabled', false);
        }
      },
      error: function () {
        showNotice('Network error updating date', 'error');
        $saveBtn.prop('disabled', false).text('Save');
        $picker.find('.saiap-change-date-cancel').prop('disabled', false);
      }
    });
  }

  /**
   * Handle Skip button click - replace calendar item with different keyword.
   */
  function handleSkipItem(e) {
    e.preventDefault();
    e.stopPropagation();

    var $btn = $(this);
    var itemId = $btn.data('item-id');

    if (!itemId) {
      showNotice('Missing calendar item ID', 'error');
      return;
    }

    var originalText = $btn.text();
    $btn.prop('disabled', true).text('Finding replacement...');

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      timeout: 90000, // AI generation can take time
      data: {
        action: 'saiap_replace_calendar_item',
        nonce: saiapAdmin.trialNonce,
        item_id: itemId
      },
      success: function (response) {
        if (response.success) {
          showNotice('Replaced with new topic: ' + (response.data?.item?.title || 'New item'), 'success');
          closeModal();
          loadCalendarData();
        } else {
          showNotice(response.data?.message || 'Failed to replace item', 'error');
          $btn.prop('disabled', false).text(originalText);
        }
      },
      error: function () {
        showNotice('Network error replacing item', 'error');
        $btn.prop('disabled', false).text(originalText);
      }
    });
  }

  function handleEditItem(e) {
    e.preventDefault();
    e.stopPropagation();

    var $btn = $(this);
    var itemId = $btn.data('item-id');
    var $detail = $btn.closest('.saiap-calendar-item-detail');
    var $titleEl = $detail.find('h3').first();
    var currentTitle = $titleEl.text();

    $titleEl.html(
      '<input type="text" class="saiap-edit-title-input" value="' + escapeHtml(currentTitle) + '" style="width:100%;font-size:inherit;padding:4px 8px;" />'
    );

    $btn.closest('.saiap-calendar-item-detail__actions').html(
      '<button type="button" class="button button-primary saiap-edit-save-btn" data-item-id="' + itemId + '">Save</button>' +
      '<button type="button" class="button saiap-edit-cancel-btn" data-original-title="' + escapeHtml(currentTitle) + '">Cancel</button>'
    );
  }

  function handleEditSave(e) {
    e.preventDefault();
    var $btn = $(this);
    var itemId = $btn.data('item-id');
    var $detail = $btn.closest('.saiap-calendar-item-detail');
    var newTitle = $detail.find('.saiap-edit-title-input').val().trim();

    if (!newTitle) {
      showNotice('Title cannot be empty', 'error');
      return;
    }

    $btn.prop('disabled', true).text('Saving...');

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_update_calendar_item',
        nonce: saiapAdmin.trialNonce,
        item_id: itemId,
        title: newTitle
      },
      success: function (response) {
        if (response.success) {
          showNotice('Title updated', 'success');
          closeModal();
          loadCalendarData();
        } else {
          showNotice(response.data?.message || 'Failed to update title', 'error');
          $btn.prop('disabled', false).text('Save');
        }
      },
      error: function () {
        showNotice('Network error updating title', 'error');
        $btn.prop('disabled', false).text('Save');
      }
    });
  }

  function handleEditCancel(e) {
    e.preventDefault();
    var $btn = $(this);
    var originalTitle = $btn.data('original-title');
    var $detail = $btn.closest('.saiap-calendar-item-detail');
    $detail.find('h3').first().text(originalTitle);
    closeModal();
    loadCalendarData();
  }

  function closeModal(e) {
    if (e && e.currentTarget) {
      $(e.currentTarget).closest('.saiap-modal').css('display', 'none');
    } else {
      $('.saiap-modal:visible').css('display', 'none');
    }
  }

  /**
   * Show upgrade prompt for locked calendar.
   */
  function showCalendarUpgradePrompt() {
    // The overlay is already rendered by PHP for trial_expired variant
    // This function could show an additional modal if needed
  }

  // ===========================================================================
  // Helper Functions
  // ===========================================================================

  /**
   * Get the start date for the calendar grid.
   * Always starts from Sunday of the week containing the 1st of the month.
   */
  function getCalendarStartDate(month) {
    const firstDay = new Date(month.getFullYear(), month.getMonth(), 1);
    const dayOfWeek = firstDay.getDay();
    // Sunday is 0, so subtract the day of week to get to Sunday
    firstDay.setDate(firstDay.getDate() - dayOfWeek);
    return firstDay;
  }

  /**
   * Get the end date for the calendar grid.
   * Always shows 5-6 weeks total, extending into next month if needed.
   */
  function getCalendarEndDate(month, startDate) {
    // Calculate how many days from start to end (5-6 weeks = 35-42 days)
    // We want to show at least 5 full weeks (35 days) to fill the calendar grid
    const weeksToShow = 5;
    const daysToShow = weeksToShow * 7 - 1; // -1 because we include start date
    
    const endDate = new Date(startDate);
    endDate.setDate(startDate.getDate() + daysToShow);
    return endDate;
  }

  /**
   * Format date as YYYY-MM-DD.
   */
  function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return year + '-' + month + '-' + day;
  }

  /**
   * Format month and year label.
   */
  function formatMonthYear(date) {
    const months = [
      'January',
      'February',
      'March',
      'April',
      'May',
      'June',
      'July',
      'August',
      'September',
      'October',
      'November',
      'December'
    ];
    return months[date.getMonth()] + ' ' + date.getFullYear();
  }

  /**
   * Get trial start date from local storage or option.
   */
  function getTrialStartDate() {
    // This would be passed from PHP via wp_localize_script
    // For now, we check if there's a data attribute
    return null;
  }

  /**
   * Check if a calendar item should be locked when the trial has expired.
   *
   * THE QUESTION IS "IS IT ALREADY THEIRS", NOT "IS IT PUBLISHED". This asked
   * for status === 'published' and so padlocked every pending_review row, each
   * of which is a draft sitting in the customer's own WordPress right now. The
   * same card offers "Edit Post" in the next breath, and the padlocked day
   * around it opens Stripe on click. A customer was being sold access to a
   * draft they already had.
   *
   * A wp_post_id is the plugin's only evidence that a WordPress post exists for
   * this item, so it is the gate. The published check stays underneath it for
   * older rows delivered before the id was recorded.
   *
   * @param {Object} item Calendar item.
   * @returns {boolean} True if item should be locked.
   */
  /** Usage is used up and this day is from today to the reset day: its work waits for the reset (mock 8.3). */
  function usageWaits(date) {
    const d = formatDate(date);
    return !!usagePausedOn && d >= usagePausedOn && (!usageResets || d <= usageResets);
  }

  function isItemLocked(item) {
    if (calendarVariant !== 'trial_expired') {
      return false;
    }

    // Anything that already exists on this site, draft or published.
    if (item && item.wp_post_id) {
      return false;
    }

    // Published before wp_post_id was recorded.
    if (item && item.status === 'published') {
      return false;
    }

    // Everything else is work the trial never delivered.
    return true;
  }

  /**
   * Check if a calendar item is published or completed.
   *
   * @param {Object} item Calendar item.
   * @returns {boolean} True if item is published or completed.
   */
  function isItemPublished(item) {
    // A post scheduled in WordPress (written early, `future`) is not out yet.
    return item && (item.status === 'published' || item.status === 'completed') && item.wp_status !== 'future';
  }

  /**
   * Determine if a day is locked (for expired trial).
   * Now uses status-based locking instead of date-based.
   */
  function isDayLocked(date, trialStart, item) {
    if (calendarVariant !== 'trial_expired') {
      return false;
    }

    // Use status-based locking for items
    if (item) {
      return isItemLocked(item);
    }

    // Empty days in expired trial are not locked (nothing to lock)
    return false;
  }

  /**
   * Get difficulty class based on score.
   */
  function getDifficultyClass(difficulty) {
    if (difficulty < 30) return 'easy';
    if (difficulty < 60) return 'medium';
    return 'hard';
  }

  /**
   * Get human-readable status label.
   */
  function getStatusLabel(status) {
    const labels = {
      planned: 'Planned',
      pending_review: 'Pending Review',
      queued: 'Queued',
      generating: 'Generating',
      completed: 'Published',
      published: 'Published',
      skipped: 'Skipped'
    };
    return labels[status] || status;
  }

  /**
   * Get human-readable funnel stage label.
   */
  function getFunnelStageLabel(funnelStage) {
    const labels = {
      informational: 'Informational',
      consideration: 'Consideration',
      decision: 'Decision'
    };
    return labels[funnelStage] || funnelStage;
  }

  /**
   * Truncate string to max length.
   */
  function truncate(str, maxLength) {
    if (!str) return '';
    if (str.length <= maxLength) return str;
    return str.substring(0, maxLength - 3) + '...';
  }

  /**
   * Escape HTML special characters.
   */
  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  /**
   * Format a number with K/M suffixes for large values.
   */
  function formatNumber(num) {
    if (!num || num === 0) return '0';
    if (num >= 1000000) return (num / 1000000).toFixed(1) + 'M';
    if (num >= 1000) return (num / 1000).toFixed(1) + 'K';
    return String(num);
  }

  /**
   * Show a temporary notice.
   */
  function showNotice(message, type) {
    const $notice = $(
      '<div class="notice notice-' + type + ' is-dismissible"><p>' + escapeHtml(message) + '</p></div>'
    );
    $('.saiap-dashboard').prepend($notice);

    // Auto-dismiss after 5 seconds
    setTimeout(function () {
      $notice.fadeOut(function () {
        $(this).remove();
      });
    }, 5000);
  }

  // ===========================================================================
  // Review Prompt: Two-Step Sentiment Gate
  // ===========================================================================

  function showReviewStep(stepId) {
    $('.saiap-review-step').hide();
    $(stepId).show();
  }

  function closeReviewModal() {
    $('#saiap-review-modal').css('display', 'none');
  }

  function reviewAjax(action, extraData) {
    var data = $.extend({
      action: action,
      nonce: saiapAdmin.reviewPromptNonce
    }, extraData || {});

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: data
    });
  }

  function handleReviewPositive(e) {
    e.preventDefault();
    reviewAjax('saiap_review_prompt_sentiment', { sentiment: 'positive' });
    showReviewStep('#saiap-review-step-2a');
  }

  function handleReviewNegative(e) {
    e.preventDefault();
    reviewAjax('saiap_review_prompt_sentiment', { sentiment: 'negative' });
    showReviewStep('#saiap-review-step-2b');
  }

  function handleReviewClick() {
    // Link opens in new tab via target="_blank". Track the click and close modal.
    reviewAjax('saiap_review_prompt_clicked');
    closeReviewModal();
    // Hide the persistent nudge too.
    $('.saiap-review-nudge').fadeOut();
  }

  function handleReviewDismissPermanent(e) {
    e.preventDefault();
    reviewAjax('saiap_review_prompt_dismiss', { dismiss_type: 'permanent' });
    closeReviewModal();
    $('.saiap-review-nudge').fadeOut();
  }

  function handleReviewDismissTemp(e) {
    e.preventDefault();
    reviewAjax('saiap_review_prompt_dismiss', { dismiss_type: 'temp' });
    closeReviewModal();
  }

  function handleReviewSendFeedback(e) {
    e.preventDefault();
    var feedback = $('#saiap-review-feedback-text').val().trim();
    if (!feedback) {
      $('#saiap-review-feedback-text').focus();
      return;
    }

    var $btn = $(e.target);
    $btn.prop('disabled', true).text('Sending...');

    $.ajax({
      url: saiapAdmin.ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_review_prompt_feedback',
        nonce: saiapAdmin.reviewPromptNonce,
        feedback: feedback
      },
      success: function () {
        showReviewStep('#saiap-review-step-thanks');
        $('.saiap-review-nudge').fadeOut();
      },
      error: function () {
        $btn.prop('disabled', false).text('Send Feedback');
      }
    });
  }

  function initReviewPrompt() {
    if (saiapAdmin.showReviewModal) {
      $('#saiap-review-modal').css('display', 'flex');
    }
  }

  // ===========================================================================
  // GSC Onboarding: Auto-Trigger
  // ===========================================================================

  /**
   * Trigger the deferred setup via AJAX.
   *
   * Called when returning from GSC OAuth as a new user (setup hasn't run yet).
   * Search Console is otherwise offered once, in the chat (N6).
   *
   * Idempotent: the module-local guard ensures only the first invocation fires
   * the AJAX call; a later one runs its callback directly. Without this, two
   * AJAX calls race past the PHP/backend dedup guards and produce duplicate
   * setup runs (FK violations, 60-item calendars).
   */
  var saiapSetupTriggerFired = false;
  function triggerSetupAjax(callback, failCallback) {
    if (saiapSetupTriggerFired) {
      if (typeof callback === 'function') callback();
      return;
    }
    saiapSetupTriggerFired = true;
    $.ajax({
      url: ajaxurl,
      type: 'POST',
      data: {
        action: 'saiap_trigger_setup',
        nonce: window.saiapTriggerSetupNonce || ''
      },
      success: function (response) {
        if (response.success) {
          if (typeof callback === 'function') callback();
        } else if (response.data && response.data.message) {
          // The service said no, with its own reason (translated in PHP): show it
          // instead of leaving a "Starting setup..." button stuck, and put the
          // button back so she can try again or come back later.
          showNotice(response.data.message, 'error');
          // The one-shot guard would otherwise eat the next press into a plain
          // reload: a refusal is an answer, not a start, so re-arm it and let
          // the next press really send the trigger again.
          saiapSetupTriggerFired = false;
          if (typeof failCallback === 'function') failCallback();
        }
      }
    });
  }

  /**
   * Initialize GSC onboarding flows.
   *
   * Auto-triggers setup for a new user returning from GSC OAuth.
   *
   * An existing user who just connected GSC gets a notice printed by
   * dashboard.php; nothing here.
   */
  function initGscOnboarding() {
    // Clean up query params from URL to prevent re-trigger on refresh.
    var url = new URL(window.location.href);
    var paramsToRemove = ['gsc_connected', 'gsc_error', 'gsc_prompt'];
    var needsCleanup = false;
    paramsToRemove.forEach(function (p) {
      if (url.searchParams.has(p)) {
        url.searchParams.delete(p);
        needsCleanup = true;
      }
    });
    if (needsCleanup) {
      window.history.replaceState({}, '', url.toString());
    }

    // Auto-trigger setup (new user returning from GSC OAuth).
    if (window.saiapAutoTriggerSetup) {
      triggerSetupAjax(function () {
        // Reload to show the setup chat.
        window.location.reload();
      });
    }
  }

  // Initialize when DOM is ready
  $(document).ready(function () {
    initDashboard();
    initReviewPrompt();
    initGscOnboarding();
  });
})(jQuery);
