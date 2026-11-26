<?php
/**
 * Usage this month (mock chapter 8, approved by Christian 2026-10-30).
 *
 * One monthly allowance per plan, read from GET /api/site-agent/usage. The Settings meter (Plan and billing) is the only
 * place a percentage appears; the banner under the tabs shows only while usage is full; "Move to <next plan>" and the
 * "Buy more usage" amounts ask ClearPost for a Stripe page and go there. Stripe returns her to Home, which reads usage
 * afresh so the banner clears. When ClearPost cannot be reached, nothing here is shown: no page waits on it.
 *
 * @package Simple_AI_Auto_Post
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A request ClearPost refused because usage is full: the message, and the backend's upgrade button when it sent one.
 */
class SAIAP_Usage_Exhausted extends Exception {
	/** @var array|null {url, label} */
	public $upgrade = null;
}

/** The amounts Buy more usage offers (the backend checks them too). */
const SAIAP_USAGE_AMOUNTS = array( '10', '20', '50', 'other' );

/**
 * This site's usage, from a short cache. Null when there is none to show: no plan or trial, or ClearPost did not answer.
 *
 * @return array|null
 */
function saiap_get_usage() {
	if ( ! function_exists( 'saiap_get_user_scenario' ) || ! in_array( saiap_get_user_scenario(), array( 'paid', 'active_trial' ), true ) ) {
		return null;
	}
	$cached = get_transient( 'saiap_usage' );
	if ( false !== $cached ) {
		return is_array( $cached ) ? $cached : null;
	}
	// A short timeout: the banner and the meter never hold a page up.
	$result = saiap_agent_api( 'GET', 'usage', array(), null, array(), 3 );
	$usage  = 200 === $result['status'] ? saiap_usage_from_response( $result['body'] ) : null;
	// A failure is remembered for a minute, so a slow ClearPost costs one wait, not one per page. Just back from Stripe,
	// a still-full answer is kept only 20 seconds: the payment's webhook may land a moment after she does.
	$ttl = $usage ? 5 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS;
	if ( $usage && $usage['full'] && get_transient( 'saiap_usage_back' ) ) {
		$ttl = 20;
	}
	set_transient( 'saiap_usage', $usage ? $usage : 'none', $ttl );
	return $usage;
}

/**
 * The day usage resets, as the chat's head says it ("Dec 1"), while usage is used up; empty otherwise.
 *
 * @return string
 */
function saiap_usage_stopped_until() {
	$u = saiap_get_usage();
	return $u && $u['full'] ? wp_date( 'M j', $u['resets_at'] ) : '';
}

/** True while a trial's usage is used up: the chat head says "Stopped until you subscribe", since a trial's usage never resets. */
function saiap_usage_stopped_trial() {
	$u = saiap_get_usage();
	return $u && $u['full'] && 'trial' === $u['access'];
}

/**
 * The plan's name for the header pill and Settings: the one ClearPost names in this month's usage, else read from the
 * subscription's price (Premium $99, Pro $199, ClearPost Max $299), else Premium. N17 (approved): the $299 plan was
 * called Pro 90; a backend that still sends that name is shown the new one.
 *
 * @return string
 */
function saiap_plan_name() {
	$u = saiap_get_usage();
	if ( $u && $u['plan'] && '' !== $u['plan']['name'] ) {
		return $u['plan']['name'];
	}
	$sub    = get_option( 'saiap_subscription', null );
	$amount = is_array( $sub ) && isset( $sub['amount'] ) && is_numeric( $sub['amount'] ) ? (int) $sub['amount'] : 0;
	if ( 19900 === $amount ) {
		return __( 'Pro', 'clearpost-simple-ai-auto-post' );
	}
	if ( 29900 === $amount ) {
		return __( 'ClearPost Max', 'clearpost-simple-ai-auto-post' );
	}
	return __( 'Premium', 'clearpost-simple-ai-auto-post' );
}

/**
 * Forget the cached usage (back from Stripe, or a request was refused because usage is full).
 */
function saiap_forget_usage() {
	delete_transient( 'saiap_usage' );
}

/**
 * The backend's answer, checked and cut to what the plugin shows. Null when it is not a usage answer.
 *
 * @param mixed $body The decoded GET /api/site-agent/usage body.
 * @return array|null
 */
function saiap_usage_from_response( $body ) {
	if ( ! is_array( $body ) || ! isset( $body['percent'], $body['period_start'], $body['resets_at'] ) || ! is_numeric( $body['percent'] ) ) {
		return null;
	}
	$start  = strtotime( (string) $body['period_start'] );
	$resets = strtotime( (string) $body['resets_at'] );
	if ( ! $start || ! $resets ) {
		return null;
	}
	$plan = function ( $p ) {
		if ( ! is_array( $p ) || ! isset( $p['name'], $p['price_cents'] ) || ! is_numeric( $p['price_cents'] ) ) {
			return null;
		}
		$name = sanitize_text_field( (string) $p['name'] );
		// N17 (approved): the plan once called Pro 90 is ClearPost Max, whatever an older backend calls it.
		if ( 'Pro 90' === $name ) {
			$name = __( 'ClearPost Max', 'clearpost-simple-ai-auto-post' );
		}
		return array( 'name' => $name, 'price_cents' => (int) $p['price_cents'] );
	};
	$time = function ( $key ) use ( $body ) {
		$t = isset( $body[ $key ] ) ? strtotime( (string) $body[ $key ] ) : false;
		return $t ? $t : null;
	};
	$full = ! empty( $body['full'] );
	return array(
		'access'            => isset( $body['access'] ) && 'trial' === $body['access'] ? 'trial' : 'license',
		'percent'           => $full ? 100 : max( 0, min( 99, (int) $body['percent'] ) ),
		'full'              => $full,
		'period_start'      => $start,
		'resets_at'         => $resets,
		'used_up_at'        => $time( 'used_up_at' ),
		'projected_full_at' => $time( 'projected_full_at' ),
		'bought'            => ! empty( $body['bought'] ),
		'bought_pct'        => isset( $body['bought_pct'] ) && is_numeric( $body['bought_pct'] ) ? max( 0, min( 100, (int) $body['bought_pct'] ) ) : 0,
		'plan_used_up'      => ! empty( $body['plan_used_up'] ),
		'plan'              => $plan( $body['plan'] ?? null ),
		'next_plan'         => $plan( $body['next_plan'] ?? null ),
		'can_buy'           => ! empty( $body['can_buy'] ) && ! ( isset( $body['access'] ) && 'trial' === $body['access'] ),
	);
}

/**
 * Where a "Buy more usage" button goes: Settings, scrolled to Plan and billing, where the meter is.
 *
 * @return string
 */
function saiap_usage_settings_url() {
	return admin_url( 'admin.php?page=saiap&tab=ai-settings#cp-usage' );
}

/**
 * The link that asks ClearPost for Stripe's page: the plan switch (`upgrade`) or Checkout for an amount (`buy`).
 *
 * @param string $what   upgrade or buy.
 * @param string $amount For buy: 10, 20, 50 or other.
 * @return string
 */
function saiap_usage_action_url( $what, $amount = '' ) {
	$args = array(
		'action'   => 'saiap_usage_' . ( 'buy' === $what ? 'buy' : 'upgrade' ),
		'_wpnonce' => wp_create_nonce( 'saiap_usage' ),
	);
	if ( 'buy' === $what ) {
		$args['amount'] = $amount;
	}
	return add_query_arg( $args, admin_url( 'admin-post.php' ) );
}

/**
 * The amount a Buy more usage button sent, as the backend takes it: 10, 20, 50 or "other". Null for anything else.
 *
 * @param mixed $raw The amount from the request.
 * @return int|string|null
 */
function saiap_usage_amount( $raw ) {
	$raw = is_scalar( $raw ) ? (string) $raw : '';
	if ( ! in_array( $raw, SAIAP_USAGE_AMOUNTS, true ) ) {
		return null;
	}
	return 'other' === $raw ? 'other' : (int) $raw;
}

/**
 * Stripe's page from the backend's answer, only on the Stripe host it should be on.
 *
 * @param array  $result From saiap_agent_api().
 * @param string $host   billing.stripe.com or checkout.stripe.com.
 * @return string Empty when the answer has no such page.
 */
function saiap_usage_stripe_url( $result, $host ) {
	$url = ( 200 === $result['status'] && is_array( $result['body'] ) && isset( $result['body']['url'] ) ) ? (string) $result['body']['url'] : '';
	return ( 0 === strpos( $url, 'https://' ) && wp_parse_url( $url, PHP_URL_HOST ) === $host ) ? $url : '';
}

/**
 * Which button sent her: Buy more usage (an amount) or Move to (the plan switch). The hook WordPress fires is
 * admin_post_<action>; comparing with the bare action sent every amount to the plan switch (parity round 36).
 *
 * @return string buy or upgrade.
 */
function saiap_usage_go_kind() {
	return 'admin_post_saiap_usage_buy' === current_action() ? 'buy' : 'upgrade';
}

/**
 * Move to the next plan or buy usage: ask ClearPost for the Stripe page and go there. Stripe returns her to Home.
 */
function saiap_usage_go() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sign in as an administrator of this site to manage billing.', 'clearpost-simple-ai-auto-post' ), 403 );
	}
	check_admin_referer( 'saiap_usage' );
	$buy    = 'buy' === saiap_usage_go_kind();
	$return = add_query_arg( 'cp_usage', 'back', admin_url( 'admin.php?page=saiap&tab=home' ) );
	if ( $buy ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked by check_admin_referer() above.
		$amount = saiap_usage_amount( isset( $_GET['amount'] ) ? sanitize_key( wp_unslash( $_GET['amount'] ) ) : '' );
		if ( null === $amount ) {
			wp_die( esc_html__( 'That amount is not one ClearPost offers. Go back and pick $10, $20, $50 or Other amount.', 'clearpost-simple-ai-auto-post' ), esc_html__( 'Billing', 'clearpost-simple-ai-auto-post' ), array( 'response' => 400, 'back_link' => true ) );
		}
		$url = saiap_usage_stripe_url( saiap_agent_api( 'POST', 'usage/buy', array(), array( 'amount' => $amount, 'return_url' => $return ) ), 'checkout.stripe.com' );
	} else {
		$url = saiap_usage_stripe_url( saiap_agent_api( 'POST', 'usage/upgrade', array(), array( 'return_url' => $return ) ), 'billing.stripe.com' );
	}
	if ( '' !== $url ) {
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
	wp_die(
		wp_kses_post(
			sprintf(
				/* translators: %s: support email address link */
				__( "We couldn't open Stripe's page just now. Nothing was charged, and your plan and your site are unchanged. Try again in a minute, or write to %s and we'll handle it for you.", 'clearpost-simple-ai-auto-post' ),
				'<a href="mailto:support@clearpostplugin.com">support@clearpostplugin.com</a>'
			)
		),
		esc_html__( 'Billing', 'clearpost-simple-ai-auto-post' ),
		array( 'back_link' => true )
	);
}
add_action( 'admin_post_saiap_usage_buy', 'saiap_usage_go' );
add_action( 'admin_post_saiap_usage_upgrade', 'saiap_usage_go' );

/**
 * Back from Stripe (Home with cp_usage=back): read usage afresh, so a purchase or a new plan clears the banner, and the
 * plan afresh (the hourly licence check runs on this page), so a move to Pro shows in the header pill at once (mock 8.9).
 */
function saiap_usage_on_return() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: it only drops a cache.
	if ( isset( $_GET['page'], $_GET['cp_usage'] ) && 'saiap' === $_GET['page'] && 'back' === $_GET['cp_usage'] ) {
		saiap_forget_usage();
		delete_transient( 'saiap_trial_last_sync' );
		set_transient( 'saiap_usage_back', 1, 2 * MINUTE_IN_SECONDS );
	}
}
add_action( 'admin_init', 'saiap_usage_on_return' );

/**
 * A refusal because usage is full (403, error_code usage_exhausted): its message and its button, or null.
 * The cached usage is dropped, so the banner shows on the next page.
 *
 * @param mixed $body The decoded refusal body ({error, error_code, trial, upgrade: {url, label}}).
 * @return array|null { message: string, upgrade: {url, label}|null }
 */
function saiap_usage_refusal( $body ) {
	if ( ! is_array( $body ) || ! isset( $body['error_code'] ) || 'usage_exhausted' !== $body['error_code'] ) {
		return null;
	}
	saiap_forget_usage();
	$up = isset( $body['upgrade'] ) && is_array( $body['upgrade'] ) ? $body['upgrade'] : array();
	$ok = isset( $up['url'], $up['label'] ) && 0 === strpos( (string) $up['url'], 'https://' );
	return array(
		'message' => isset( $body['error'] ) ? sanitize_text_field( (string) $body['error'] ) : '',
		'upgrade' => $ok ? array( 'url' => esc_url_raw( (string) $up['url'] ), 'label' => sanitize_text_field( (string) $up['label'] ) ) : null,
	);
}

/**
 * "Tuesday, December 1": a day in the site's own time zone.
 *
 * @param int $ts A timestamp.
 * @return string
 */
function saiap_usage_day( $ts ) {
	return wp_date( 'l, F j', $ts );
}

/**
 * The meter's note: what uses it and when it fills (normal), what stopped (full), or what is being used (after buying).
 *
 * @param array $u saiap_get_usage().
 * @return string HTML.
 */
function saiap_usage_note( $u ) {
	$next = $u['next_plan'] && 'license' === $u['access'] ? $u['next_plan']['name'] : '';
	if ( $u['bought'] && $u['plan_used_up'] && ! $u['full'] ) {
		/* translators: %s: the day usage resets, e.g. December 1 */
		return esc_html( sprintf( __( 'Your plan\'s usage is used up, so I\'m using what you bought now. It ends on %s with whatever is left; nothing carries over, and your usage starts fresh.', 'clearpost-simple-ai-auto-post' ), wp_date( 'F j', $u['resets_at'] ) ) );
	}
	if ( $u['full'] ) {
		$at = $u['used_up_at'];
		if ( $at && wp_date( 'Y-m-d', $at ) === wp_date( 'Y-m-d' ) ) {
			/* translators: %s: a time, e.g. 10:41 AM */
			$when = sprintf( __( 'Used up at %s today.', 'clearpost-simple-ai-auto-post' ), wp_date( 'g:i A', $at ) );
		} elseif ( $at ) {
			/* translators: %1$s: a day, e.g. Monday, November 23; %2$s: a time, e.g. 10:41 AM */
			$when = sprintf( __( 'Used up on %1$s at %2$s.', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $at ), wp_date( 'g:i A', $at ) );
		} else {
			$when = __( 'Used up.', 'clearpost-simple-ai-auto-post' );
		}
		if ( 'trial' === $u['access'] ) {
			// A trial's usage never resets: it ends with the trial (usageService.ts, the period ends at expires_at).
			/* translators: %s: the day the trial ends, e.g. Thursday, October 1 */
			return esc_html( $when . ' ' . sprintf( __( 'Until you subscribe, I stop everything that uses it, posts included. Your trial ends on %s.', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $u['resets_at'] ) ) );
		}
		/* translators: %s: the day usage resets, e.g. Tuesday, December 1 */
		$out = $when . ' ' . sprintf( __( 'Until it resets on %s, I stop everything that uses it, posts included.', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $u['resets_at'] ) );
		if ( '' !== $next ) {
			// Pro has twice Premium's usage; other steps up are not drawn, so they say only "more".
			$more = 'Premium' === ( $u['plan']['name'] ?? '' ) && 'Pro' === $next ? __( 'twice the usage', 'clearpost-simple-ai-auto-post' ) : __( 'more usage', 'clearpost-simple-ai-auto-post' );
			$out .= ' ' . ( $u['can_buy']
				/* translators: %1$s: the next plan, e.g. Pro; %2$s: "twice the usage" or "more usage" */
				? sprintf( __( 'Move to %1$s for %2$s every month, or buy more usage for this month only. Nothing carries over.', 'clearpost-simple-ai-auto-post' ), $next, $more )
				/* translators: %1$s: the next plan, e.g. Pro; %2$s: "twice the usage" or "more usage" */
				: sprintf( __( 'Move to %1$s for %2$s every month.', 'clearpost-simple-ai-auto-post' ), $next, $more ) );
		} elseif ( $u['can_buy'] ) {
			$out .= ' ' . __( 'Buy more usage for this month only. Nothing carries over.', 'clearpost-simple-ai-auto-post' );
		}
		return esc_html( $out );
	}
	$out = esc_html__( 'Everything I do uses some of it: writing posts, fixing pages, adding links, and answering you here.', 'clearpost-simple-ai-auto-post' );
	$p   = $u['projected_full_at'];
	if ( $p && $p < $u['resets_at'] ) {
		/* translators: %s: the projected day, e.g. Tuesday, November 24 */
		$out .= ' ' . esc_html( sprintf( __( 'At this pace it\'s full around %s', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $p ) ) ) . '.';
	}
	if ( 'trial' === $u['access'] ) {
		/* translators: %s: the day the trial ends, e.g. October 1 */
		return $out . ' ' . esc_html( sprintf( __( 'When it\'s full I stop all of it, posts included, until you subscribe. It doesn\'t reset: it\'s your trial\'s usage, until your trial ends on %s.', 'clearpost-simple-ai-auto-post' ), wp_date( 'F j', $u['resets_at'] ) ) );
	}
	/* translators: %s: the day usage resets, e.g. December 1 */
	$stop = sprintf( __( 'When it\'s full I stop all of it, posts included, until it resets on %s', 'clearpost-simple-ai-auto-post' ), wp_date( 'F j', $u['resets_at'] ) );
	if ( '' !== $next ) {
		$stop .= $u['can_buy']
			/* translators: %s: the next plan, e.g. Pro */
			? sprintf( __( ', unless you move to %s or buy more usage for this month.', 'clearpost-simple-ai-auto-post' ), $next )
			/* translators: %s: the next plan, e.g. Pro */
			: sprintf( __( ', unless you move to %s.', 'clearpost-simple-ai-auto-post' ), $next );
	} elseif ( $u['can_buy'] ) {
		$stop .= __( ', unless you buy more usage for this month.', 'clearpost-simple-ai-auto-post' );
	} else {
		$stop .= '.';
	}
	return $out . ' ' . esc_html( $stop );
}

/**
 * The usage meter in Settings, Plan and billing (mock 8.1, 8.4, 8.7). Nothing when usage is unknown.
 */
function saiap_render_usage_meter() {
	$u = saiap_get_usage();
	if ( ! $u ) {
		return;
	}
	$pct       = (int) $u['percent'];
	$plan_name = $u['plan'] ? $u['plan']['name'] : '';
	$since     = sprintf(
		/* translators: %s: the day the usage period started, e.g. Nov 1 */
		$u['bought'] ? __( 'used since %s, including usage you bought', 'clearpost-simple-ai-auto-post' ) : __( 'used since %s', 'clearpost-simple-ai-auto-post' ),
		wp_date( 'M j', $u['period_start'] )
	);
	?>
	<div class="cp-meter" data-cp="usage.meter">
		<div class="cp-meter__top">
			<span class="cp-meter__h" data-cp="usage.h"><?php echo esc_html( 'trial' === $u['access'] ? __( 'Usage in your trial', 'clearpost-simple-ai-auto-post' ) : __( 'Usage this month', 'clearpost-simple-ai-auto-post' ) ); ?></span>
			<b class="cp-meter__pct" data-cp="usage.pct"><?php echo esc_html( $pct . '%' ); ?></b>
			<span class="cp-meter__since" data-cp="usage.since"><?php echo esc_html( $since ); ?></span>
			<span class="cp-right cp-meter__resets" data-cp="usage.resets">
				<?php
				echo esc_html(
					'trial' === $u['access']
						/* translators: %s: the day the trial ends, e.g. Thursday, October 1 */
						? sprintf( __( 'Trial ends %s', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $u['resets_at'] ) )
						/* translators: %s: the day usage resets, e.g. Tuesday, December 1 */
						: sprintf( __( 'Resets %s', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $u['resets_at'] ) )
				);
				?>
			</span>
		</div>
		<div class="cp-meter__bar">
			<?php if ( $u['full'] ) : ?>
				<i class="warn" style="width:100%;border-radius:6px"></i>
			<?php else : ?>
				<i style="width:<?php echo esc_attr( $pct ); ?>%"></i>
			<?php endif; ?>
			<?php if ( $u['bought'] && $u['bought_pct'] > 0 ) : ?>
				<b style="left:<?php echo esc_attr( 100 - $u['bought_pct'] ); ?>%;width:<?php echo esc_attr( $u['bought_pct'] ); ?>%"></b>
			<?php endif; ?>
		</div>
		<?php if ( $u['bought'] && $u['bought_pct'] > 0 ) : ?>
			<?php
			$month = wp_date( 'F', $u['period_start'] );
			$own   = '' !== $plan_name
				/* translators: %1$s: plan, e.g. Premium; %2$s: month, e.g. November */
				? sprintf( __( '%1$s\'s usage for %2$s', 'clearpost-simple-ai-auto-post' ), $plan_name, $month )
				/* translators: %s: month, e.g. November */
				: sprintf( __( 'Your plan\'s usage for %s', 'clearpost-simple-ai-auto-post' ), $month );
			if ( $u['plan_used_up'] ) {
				$own .= __( ': used up', 'clearpost-simple-ai-auto-post' );
			}
			// "Just started" while none of what she bought is used yet (the solid part has not reached the stripes).
			$fresh = $pct <= 100 - $u['bought_pct'] + 1;
			$ends  = wp_date( 'F j', $u['resets_at'] );
			$extra = $fresh
				/* translators: %s: the day it ends, e.g. December 1 */
				? sprintf( __( 'Usage you bought: just started, ends %s', 'clearpost-simple-ai-auto-post' ), $ends )
				/* translators: %s: the day it ends, e.g. December 1 */
				: sprintf( __( 'Usage you bought: ends %s', 'clearpost-simple-ai-auto-post' ), $ends );
			?>
			<div class="cp-meter__key" data-cp="chart.legend"><span data-cp="legend"><i></i><?php echo esc_html( $own ); ?></span><span data-cp="legend"><i class="t"></i><?php echo esc_html( $extra ); ?></span></div>
		<?php endif; ?>
		<div class="cp-meter__note" data-cp="usage.note"><?php echo wp_kses_post( saiap_usage_note( $u ) ); ?></div>
		<?php
		$up = 'license' === $u['access'] && $u['next_plan'];
		if ( $up || $u['can_buy'] ) :
			?>
			<div class="cp-meter__acts">
				<?php if ( $up ) : ?>
					<a class="cp-btn cp-btn--primary" data-cp="usage.upgrade" data-cp-state="primary" href="<?php echo esc_url( saiap_usage_action_url( 'upgrade' ) ); ?>">
						<?php
						/* translators: %1$s: the next plan, e.g. Pro; %2$s: its monthly price, e.g. $199 */
						echo esc_html( sprintf( __( 'Move to %1$s, %2$s a month', 'clearpost-simple-ai-auto-post' ), $u['next_plan']['name'], saiap_format_money( $u['next_plan']['price_cents'], 'usd' ) ) );
						?>
					</a>
				<?php endif; ?>
				<?php if ( $u['can_buy'] ) : ?>
					<span class="cp-meter__buy">
						<span class="cp-meter__buyh" data-cp="usage.buy.h"><?php esc_html_e( 'Buy more usage', 'clearpost-simple-ai-auto-post' ); ?></span>
						<?php foreach ( array( '10' => '$10', '20' => '$20', '50' => '$50', 'other' => __( 'Other amount', 'clearpost-simple-ai-auto-post' ) ) as $amount => $label ) : ?>
							<a class="cp-btn" data-cp="usage.buy" data-cp-state="<?php echo esc_attr( 'other' === $amount ? 'other' : 'a' . $amount ); ?>" href="<?php echo esc_url( saiap_usage_action_url( 'buy', (string) $amount ) ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</span>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * The usage-full banner under the tabs (mock 8.3; shorter at 390, 8.3m). On ClearPost's own admin pages only, and only
 * while usage is full.
 */
function saiap_render_usage_banner() {
	$u = saiap_get_usage();
	if ( ! $u || ! $u['full'] ) {
		return;
	}
	$next  = 'license' === $u['access'] && $u['next_plan'] ? $u['next_plan']['name'] : '';
	$plan  = $u['plan'] ? $u['plan']['name'] : '';
	$month = wp_date( 'F', $u['period_start'] );
	$trial = 'trial' === $u['access'];
	$whose = $trial
		? __( 'Your trial\'s usage', 'clearpost-simple-ai-auto-post' )
		: ( '' !== $plan
		/* translators: %1$s: month, e.g. November; %2$s: plan, e.g. Premium */
		? sprintf( __( '%1$s\'s usage on your %2$s plan', 'clearpost-simple-ai-auto-post' ), $month, $plan )
		/* translators: %s: month, e.g. November */
		: sprintf( __( '%s\'s usage', 'clearpost-simple-ai-auto-post' ), $month ) );
	$up_url  = saiap_usage_action_url( 'upgrade' );
	$buy_url = saiap_usage_settings_url();
	if ( 'trial' === $u['access'] && function_exists( 'saiap_get_checkout_url' ) ) {
		$up_url = saiap_get_checkout_url();
	}
	$up_text = '' !== $next
		/* translators: %s: the next plan, e.g. Pro */
		? sprintf( __( 'Move to %s', 'clearpost-simple-ai-auto-post' ), $next )
		: ( 'trial' === $u['access'] ? __( 'Subscribe', 'clearpost-simple-ai-auto-post' ) : '' );
	$up_attr = 'trial' === $u['access'] ? ' target="_blank" rel="noopener" data-saiap-upgrade="usage_banner"' : '';
	?>
	<div class="cp-banner" role="status" data-cp="banner">
		<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="8" r="6"/><path d="M8 7.2v4M8 4.9v.1"/></svg>
		<span class="cp-banner__wide">
			<b>
				<?php
				echo esc_html(
					$trial
						? __( 'ClearPost has stopped until you subscribe.', 'clearpost-simple-ai-auto-post' )
						/* translators: %s: the day usage resets, e.g. Tuesday, December 1 */
						: sprintf( __( 'ClearPost has stopped until %s.', 'clearpost-simple-ai-auto-post' ), saiap_usage_day( $u['resets_at'] ) )
				);
				?>
			</b>
			<?php
			echo esc_html(
				$trial
					/* translators: %1$s: whose usage ("Your trial's usage"); %2$s: the day the trial ends, e.g. Thursday, October 1 */
					? sprintf( __( '%1$s is used up, so no posts, page changes or replies until then. Your trial ends on %2$s, and everything live stays live.', 'clearpost-simple-ai-auto-post' ), $whose, saiap_usage_day( $u['resets_at'] ) )
					/* translators: %s: whose usage, e.g. November's usage on your Premium plan */
					: sprintf( __( '%s is used up, so no posts, page changes or replies until then. Everything live stays live.', 'clearpost-simple-ai-auto-post' ), $whose )
			);
			?>
		</span>
		<span class="cp-banner__narrow">
			<b>
				<?php
				echo esc_html(
					$trial
						? __( 'Stopped until you subscribe.', 'clearpost-simple-ai-auto-post' )
						/* translators: %s: the day usage resets, e.g. Tue, Dec 1 */
						: sprintf( __( 'Stopped until %s.', 'clearpost-simple-ai-auto-post' ), wp_date( 'D, M j', $u['resets_at'] ) )
				);
				?>
			</b>
			<?php
			echo esc_html(
				$trial
					? __( 'Your trial\'s usage is used up: no posts, changes or replies until then.', 'clearpost-simple-ai-auto-post' )
					/* translators: %s: month, e.g. November */
					: sprintf( __( '%s\'s usage is used up: no posts, changes or replies until then.', 'clearpost-simple-ai-auto-post' ), $month )
			);
			if ( '' !== $up_text ) {
				echo ' <a data-cp="banner.upgrade" href="' . esc_url( $up_url ) . '"' . $up_attr . '>' . esc_html( $up_text ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $up_attr is a fixed string.
			}
			if ( $u['can_buy'] ) {
				echo '' !== $up_text ? ' ' . esc_html__( 'or', 'clearpost-simple-ai-auto-post' ) . ' ' : ' ';
				echo '<a data-cp="banner.buy" href="' . esc_url( $buy_url ) . '">' . esc_html( '' !== $up_text ? __( 'buy more usage', 'clearpost-simple-ai-auto-post' ) : __( 'Buy more usage', 'clearpost-simple-ai-auto-post' ) ) . '</a>';
			}
			?>
		</span>
		<?php if ( '' !== $up_text ) : ?>
			<a class="cp-btn cp-btn--primary cp-banner__wide" data-cp="banner.upgrade" data-cp-state="primary" href="<?php echo esc_url( $up_url ); ?>"<?php echo $up_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed string. ?>><?php echo esc_html( $up_text ); ?></a>
		<?php endif; ?>
		<?php if ( $u['can_buy'] ) : ?>
			<a class="cp-btn cp-banner__wide" data-cp="banner.buy" href="<?php echo esc_url( $buy_url ); ?>"><?php esc_html_e( 'Buy more usage', 'clearpost-simple-ai-auto-post' ); ?></a>
		<?php endif; ?>
	</div>
	<?php
}
