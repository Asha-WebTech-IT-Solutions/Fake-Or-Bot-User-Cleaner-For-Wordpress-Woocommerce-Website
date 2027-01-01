<?php
/**
 * Plugin Name:       Asha Bot User Cleaner
 * Plugin URI:        https://ashawebtechitsolutions.com/
 * Description:       Finds and deletes fake signups in bulk. Keeps staff, customers with orders, and people with an address, posts or comments. Open Tools > Bot User Cleaner.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Asha WebTech IT Solution Private Limited
 * Author URI:        https://ashawebtechitsolutions.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package AshaBotUserCleaner
 */
defined( 'ABSPATH' ) || exit;

final class Asha_Bot_User_Cleaner {

	const SLUG  = 'asha-bot-user-cleaner';
	const NONCE = 'asha_bot_user_cleaner';

	/** @var array|null Sets of ids and emails that must be kept. */
	private $keep = null;

	public function __construct() {
		add_action( 'admin_menu', function () {
			add_management_page( 'Bot User Cleaner', 'Bot User Cleaner', 'delete_users', self::SLUG, array( $this, 'page' ) );
		} );
		add_action( 'wp_ajax_asha_buc_scan', array( $this, 'ajax_scan' ) );
		add_action( 'wp_ajax_asha_buc_delete', array( $this, 'ajax_delete' ) );
		add_action( 'admin_post_asha_buc_csv', array( $this, 'csv' ) );
		add_action( 'admin_post_asha_buc_signup', array( $this, 'signup_off' ) );
	}

	private function allowed() {
		return ! is_multisite() && current_user_can( 'delete_users' ) && current_user_can( 'manage_options' );
	}

	/* ---------- Who must be kept ---------- */

	/** Runs a query and stops everything if it fails, so a database error can never look like "no orders". */
	private function col( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$r                = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Database error, nothing was deleted: ' . $wpdb->last_error );
		}
		return $r;
	}

	private function load_keep() {
		global $wpdb;
		$ids    = array();
		$emails = array();
		$orders = $wpdb->prefix . 'wc_orders';
		if ( $orders === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders ) ) ) ) { // phpcs:ignore WordPress.DB
			$ids    = array_merge( $ids, $this->col( "SELECT DISTINCT customer_id FROM $orders WHERE customer_id > 0" ) );
			$emails = array_merge( $emails, $this->col( "SELECT DISTINCT billing_email FROM $orders WHERE billing_email <> ''" ) );
		}
		$ids      = array_merge( $ids, $this->col( "SELECT DISTINCT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_customer_user' AND m.meta_value NOT IN ('', '0') AND p.post_type LIKE 'shop\\_%'" ) );
		$emails   = array_merge( $emails, $this->col( "SELECT DISTINCT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_billing_email' AND m.meta_value <> '' AND p.post_type LIKE 'shop\\_%'" ) );
		$authors  = $this->col( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_author > 0" );
		$comments = $this->col( "SELECT DISTINCT user_id FROM {$wpdb->comments} WHERE user_id > 0 AND comment_approved = '1'" );

		$this->keep = array(
			'ids'     => array_flip( array_map( 'intval', $ids ) ),
			'emails'  => array_flip( array_map( 'strtolower', array_map( 'trim', $emails ) ) ),
			'content' => array_flip( array_map( 'intval', array_merge( $authors, $comments ) ) ),
		);
	}

	/** Advert words and links that people do not have in their name. */
	private function is_advert( $u ) {
		$t = $u->user_login . ' | ' . $u->display_name . ' | ' . $u->first . ' | ' . $u->last;
		if ( preg_match( '~https?:|www\.|\bpromo[\s_-]?code|promocode|\bbing\s?x\b|bingx|\bbinance\b|\b\d[\d\s.,]*\s?(usd|usdt|btc|eth|eur)\b|\b(usdt|bitcoin|crypto|casino|airdrop|jackpot|withdraw(al)?|t\.me|telegra\.ph|graph\.org|bit\.ly)\b|\$\s?\d{2,}~iu', $t ) ) {
			return true;
		}
		// A web address inside the name. Email usernames like name@site.com are normal, so remove those first.
		$t = preg_replace( '~\S+@\S+~', '', $t );
		return (bool) preg_match( '~\b[a-z0-9-]{3,}\.(com|net|org|ru|xyz|top|site|online|club|info|shop|click|link|io)(/|\b)~i', $t );
	}

	/**
	 * Group for one user row: staff, order, content, address, advert or empty.
	 * Only "advert" and "empty" can ever be deleted.
	 */
	private function group( $u ) {
		$roles = maybe_unserialize( $u->caps );
		$roles = is_array( $roles ) ? array_keys( array_filter( $roles ) ) : array();
		if ( (int) $u->ID === get_current_user_id() || (int) $u->ID === 1 || array_diff( $roles, array( 'customer', 'subscriber' ) ) ) {
			return 'staff';
		}
		if ( isset( $this->keep['ids'][ (int) $u->ID ] ) || isset( $this->keep['emails'][ strtolower( trim( $u->user_email ) ) ] ) ) {
			return 'order';
		}
		/**
		 * Lets other code protect a user, for example a course student or a forum member.
		 *
		 * @param bool $keep    True to keep this user.
		 * @param int  $user_id User ID.
		 */
		if ( isset( $this->keep['content'][ (int) $u->ID ] ) || apply_filters( 'asha_bot_user_cleaner_keep', false, (int) $u->ID ) ) {
			return 'content';
		}
		if ( '' !== trim( $u->address . $u->phone . $u->ship ) ) {
			return 'address';
		}
		if ( $this->is_advert( $u ) ) {
			return 'advert';
		}
		return 'empty';
	}

	/** Next rows after an id, with the few meta values we need. */
	private function rows( $after, $limit ) {
		global $wpdb;
		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $wpdb->prepare( "SELECT ID, user_login, user_email, display_name, user_registered FROM {$wpdb->users} WHERE ID > %d ORDER BY ID LIMIT %d", $after, $limit ) ); // phpcs:ignore WordPress.DB
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Database error, nothing was deleted: ' . $wpdb->last_error );
		}
		if ( ! $rows ) {
			return array();
		}
		$cap  = $wpdb->get_blog_prefix() . 'capabilities';
		$map  = array( $cap => 'caps', 'first_name' => 'first', 'last_name' => 'last', 'billing_address_1' => 'address', 'billing_phone' => 'phone', 'shipping_address_1' => 'ship' );
		$by   = array();
		foreach ( $rows as $r ) {
			foreach ( $map as $p ) {
				$r->$p = '';
			}
			$by[ $r->ID ] = $r;
		}
		$ids  = implode( ',', array_map( 'intval', array_keys( $by ) ) );
		$keys = "'" . implode( "','", array_map( 'esc_sql', array_keys( $map ) ) ) . "'";
		$meta = $wpdb->get_results( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN ($ids) AND meta_key IN ($keys)" ); // phpcs:ignore WordPress.DB
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Database error, nothing was deleted: ' . $wpdb->last_error );
		}
		foreach ( $meta as $m ) {
			if ( isset( $map[ $m->meta_key ] ) ) {
				$by[ $m->user_id ]->{$map[ $m->meta_key ]} = (string) $m->meta_value;
			}
		}
		return $rows;
	}

	private function before( $src ) {
		$d = isset( $src['before'] ) ? sanitize_text_field( wp_unslash( $src['before'] ) ) : '';
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? get_gmt_from_date( $d . ' 00:00:00' ) : '';
	}

	/* ---------- Scan, list, delete ---------- */

	private function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! $this->allowed() ) {
			wp_send_json_error( 'You are not allowed to do this.', 403 );
		}
	}

	public function ajax_scan() {
		$this->guard();
		try {
			$this->load_keep();
			$n      = array_fill_keys( array( 'staff', 'order', 'content', 'address', 'advert', 'empty' ), 0 );
			$show   = array( 'advert' => array(), 'empty' => array() );
			$before = $this->before( $_POST );
			$after  = 0;
			while ( $rows = $this->rows( $after, 2000 ) ) {
				foreach ( $rows as $u ) {
					$after = (int) $u->ID;
					$g     = $this->group( $u );
					if ( isset( $show[ $g ] ) && $before && $u->user_registered >= $before ) {
						continue;
					}
					$n[ $g ]++;
					if ( isset( $show[ $g ] ) ) {
						$show[ $g ][] = array( $u->user_login, $u->user_email, substr( $u->user_registered, 0, 10 ) );
						if ( count( $show[ $g ] ) > 50 ) {
							array_shift( $show[ $g ] );
						}
					}
				}
			}
			wp_send_json_success( array( 'n' => $n, 'show' => array_map( 'array_reverse', $show ) ) );
		} catch ( RuntimeException $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	private function groups( $src ) {
		$g = isset( $src['groups'] ) ? explode( ',', sanitize_text_field( wp_unslash( $src['groups'] ) ) ) : array();
		return array_values( array_intersect( array( 'advert', 'empty' ), $g ) );
	}

	/** Deletes for about 12 seconds, then the page asks for the next part. Every user is checked again here. */
	public function ajax_delete() {
		$this->guard();
		$groups = $this->groups( $_POST );
		if ( ! $groups || ! isset( $_POST['confirm'] ) || 'DELETE' !== $_POST['confirm'] ) {
			wp_send_json_error( 'Please choose a group and type DELETE.' );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		ignore_user_abort( true );
		$after  = isset( $_POST['after'] ) ? absint( $_POST['after'] ) : 0;
		$before = $this->before( $_POST );
		$stop   = microtime( true ) + 12;
		$done   = 0;
		$fail   = 0;
		$end    = false;
		try {
			$this->load_keep();
			while ( microtime( true ) < $stop ) {
				$rows = $this->rows( $after, 100 );
				if ( ! $rows ) {
					$end = true;
					break;
				}
				foreach ( $rows as $u ) {
					if ( microtime( true ) >= $stop ) {
						break;
					}
					$after = (int) $u->ID;
					if ( ! in_array( $this->group( $u ), $groups, true ) || ( $before && $u->user_registered >= $before ) ) {
						continue;
					}
					wp_delete_user( $after ) ? $done++ : $fail++;
				}
			}
		} catch ( RuntimeException $e ) {
			wp_send_json_error( $e->getMessage() );
		}
		wp_send_json_success( array( 'done' => $done, 'fail' => $fail, 'after' => $after, 'end' => $end ) );
	}

	public function csv() {
		check_admin_referer( self::NONCE );
		$groups = $this->groups( $_GET );
		if ( ! $this->allowed() || ! $groups ) {
			wp_die( 'Not allowed.', 403 );
		}
		try {
			$this->load_keep();
		} catch ( RuntimeException $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		$before = $this->before( $_GET );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=bot-users.csv' );
		$f     = fopen( 'php://output', 'w' );
		$after = 0;
		// Names starting with these signs can run as a formula in Excel.
		$safe  = fn( $v ) => preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
		fputcsv( $f, array( 'ID', 'Username', 'Email', 'Name', 'Joined', 'Group' ), ',', '"', '' );
		while ( $rows = $this->rows( $after, 2000 ) ) {
			foreach ( $rows as $u ) {
				$after = (int) $u->ID;
				$g     = $this->group( $u );
				if ( in_array( $g, $groups, true ) && ! ( $before && $u->user_registered >= $before ) ) {
					fputcsv( $f, array_map( $safe, array( $u->ID, $u->user_login, $u->user_email, $u->display_name, $u->user_registered, 'advert' === $g ? 'Sure bot' : 'Never ordered' ) ), ',', '"', '' );
				}
			}
		}
		fclose( $f );
		exit;
	}

	public function signup_off() {
		check_admin_referer( self::NONCE );
		if ( ! $this->allowed() ) {
			wp_die( 'Not allowed.', 403 );
		}
		update_option( 'woocommerce_enable_myaccount_registration', 'no' );
		update_option( 'users_can_register', 0 );
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::SLUG ) );
		exit;
	}

	/* ---------- Screen ---------- */

	public function page() {
		if ( ! $this->allowed() ) {
			echo '<div class="wrap"><h1>Bot User Cleaner</h1><p>Only an administrator can use this. It does not support multisite.</p></div>';
			return;
		}
		$open = 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) || get_option( 'users_can_register' );
		$csv  = wp_nonce_url( admin_url( 'admin-post.php?action=asha_buc_csv' ), self::NONCE );
		?>
		<div class="wrap" id="bu">
			<style>#bu [hidden]{display:none!important}#bu-msg:not(:empty){position:sticky;bottom:0;max-width:900px;box-sizing:border-box;padding:12px 20px;background:#1d2327;color:#fff;font-size:15px}#bu .box{background:#fff;border:1px solid #c3c4c7;padding:16px 20px;margin:16px 0;max-width:900px}#bu h2{margin-top:0}#bu .big{font-size:22px;font-weight:600}#bu td,#bu th{vertical-align:middle}#bu .list{max-height:260px;overflow:auto;margin-top:10px}#bu progress{width:100%;height:20px}#bu #bu-msg.err{background:#b32d2e;font-weight:600}#bu label{display:inline-block;margin:4px 0}#bu .by{margin-top:32px;color:#646970}</style>
			<h1>Bot User Cleaner</h1>

			<div class="box"><h2>1. Stop new bots</h2>
			<?php if ( $open ) : ?>
				<p><b>New signup is ON</b> on the My Account page. Bots can still join. Customers can still make an account at checkout if you allow it in WooCommerce.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="asha_buc_signup"><?php wp_nonce_field( self::NONCE ); ?><button class="button">Turn off signup</button></form>
			<?php else : ?>
				<p>Signup on the My Account page is off. Good.</p>
			<?php endif; ?></div>

			<div class="box"><h2>2. Find bots</h2>
				<p><label>Only accounts that joined before <input type="date" id="bu-before"></label> (you can leave this empty)</p>
				<p><button class="button button-primary" id="bu-scan">Scan users</button> Scanning does not delete anything.</p>
				<div id="bu-res" hidden>
					<table class="widefat striped"><tbody>
						<tr><td><label><input type="checkbox" value="advert" checked> <b>Sure bots</b></label><br>The name has an advert, like USD, promo code or a web link. No order.</td><td class="big" data-n="advert"></td><td><a class="button button-small" data-csv="advert" href="#">Download list</a></td></tr>
						<tr><td><label><input type="checkbox" value="empty"> <b>Never ordered</b></label><br>No order, address, phone, post or comment. Most are bots, but <b>a few can be real people who only signed up</b>. Check the list first.</td><td class="big" data-n="empty"></td><td><a class="button button-small" data-csv="empty" href="#">Download list</a></td></tr>
					</tbody></table>
					<p><b>Always kept:</b> staff <span data-n="staff"></span>, customers with an order <span data-n="order"></span>, people with an address or phone <span data-n="address"></span>, people with posts or comments <span data-n="content"></span>.</p>
					<p><b>Do you use a course, forum or membership plugin?</b> Those members can be inside "Never ordered", because this plugin does not read other plugins' data. Check the list with care.</p>
					<details><summary>See the newest 50 in "Sure bots"</summary><div class="list" data-l="advert"></div></details>
					<details><summary>See the newest 50 in "Never ordered"</summary><div class="list" data-l="empty"></div></details>
				</div>
			</div>

			<div class="box" id="bu-del" hidden><h2>3. Delete</h2>
				<p><b>This cannot be undone.</b> Take a full database backup first.</p>
				<p><label><input type="checkbox" id="bu-bak"> I took a backup</label></p>
				<p><label>Type DELETE: <input type="text" id="bu-word" autocomplete="off" size="10"></label></p>
				<p><button class="button button-primary" id="bu-go" disabled>Delete</button> <button class="button" id="bu-stop" hidden>Stop</button></p>
				<progress id="bu-bar" value="0" max="1" hidden></progress>
			</div>
			<p id="bu-msg" role="status"></p>
			<p class="by">Designed &amp; developed by <a href="https://ashawebtechitsolutions.com/" target="_blank" rel="noopener">Asha WebTech IT Solution Private Limited</a></p>
		</div>
		<script>
		(() => {
			const $ = s => document.querySelector('#bu ' + s), $$ = s => [...document.querySelectorAll('#bu ' + s)];
			const url = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, nonce = <?php echo wp_json_encode( wp_create_nonce( self::NONCE ) ); ?>, csv = <?php echo wp_json_encode( html_entity_decode( $csv ) ); ?>;
			let n = {}, before = '', stop = false, busy = false;
			const say = (t, bad) => { $('#bu-msg').textContent = t; $('#bu-msg').className = bad ? 'err' : ''; };
			const post = async (action, data) => {
				const r = await fetch(url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action, _ajax_nonce: nonce, before, ...data }) });
				let j; try { j = await r.json(); } catch (e) { throw new Error('The server stopped (' + r.status + ').'); }
				if (!j || !j.success) throw new Error((j && j.data) || 'Please reload this page and try again.');
				return j.data;
			};
			const picked = () => $$('#bu-res input[type=checkbox]:checked').map(x => x.value);
			const total = () => picked().reduce((a, g) => a + (n[g] || 0), 0);
			const ready = () => { const t = total(); $('#bu-go').textContent = 'Delete ' + t.toLocaleString() + ' accounts'; $('#bu-go').disabled = busy || !t || !$('#bu-bak').checked || $('#bu-word').value !== 'DELETE'; };
			const scan = async () => {
				before = $('#bu-before').value; $('#bu-scan').disabled = true; say('Scanning…');
				try {
					const d = await post('asha_buc_scan', {}); n = d.n;
					$$('[data-n]').forEach(e => { e.textContent = n[e.dataset.n].toLocaleString(); });
					$$('[data-csv]').forEach(a => { a.href = csv + '&groups=' + a.dataset.csv + '&before=' + before; });
					$$('[data-l]').forEach(b => { const t = document.createElement('table'); t.className = 'widefat striped'; d.show[b.dataset.l].forEach(r => { const tr = t.insertRow(); r.forEach(v => { tr.insertCell().textContent = v; }); }); b.replaceChildren(t); });
					$('#bu-res').hidden = $('#bu-del').hidden = false; say('');
				} catch (e) { say(e.message, true); }
				$('#bu-scan').disabled = false; ready();
			};
			$('#bu-scan').onclick = scan;
			$('#bu-before').onchange = () => { $('#bu-res').hidden = $('#bu-del').hidden = true; };
			document.getElementById('bu').addEventListener('input', ready);
			$('#bu-stop').onclick = () => { stop = true; say('Stopping after this part…'); };
			$('#bu-go').onclick = async () => {
				const groups = picked().join(','), t = total(); let after = 0, done = 0, fail = 0, tries = 0;
				busy = true; stop = false; ready(); $('#bu-scan').disabled = true; $$('#bu-res input,#bu-del input').forEach(i => { i.disabled = true; });
				$('#bu-stop').hidden = $('#bu-bar').hidden = false; $('#bu-bar').max = t; $('#bu-bar').value = 0; say('Deleting… keep this page open.');
				let end = false, err = '';
				while (!end && !stop) {
					try {
						const d = await post('asha_buc_delete', { groups, after, confirm: 'DELETE' });
						done += d.done; fail += d.fail; after = d.after; end = d.end; tries = 0;
						$('#bu-bar').value = done; if (!stop) say('Deleted ' + done.toLocaleString() + ' of ' + t.toLocaleString() + '. Keep this page open.');
					} catch (e) { if (++tries > 3) { err = e.message; break; } await new Promise(r => setTimeout(r, 3000 * tries)); }
				}
				busy = false; $('#bu-stop').hidden = true; $('#bu-word').value = ''; $$('#bu-res input,#bu-del input').forEach(i => { i.disabled = false; });
				await scan();
				say((err ? err + ' ' : '') + (end ? 'Finished. ' : 'Stopped. ') + 'Deleted ' + done.toLocaleString() + ' accounts.' + (fail ? ' Could not delete ' + fail + '.' : ''), !!err);
			};
			window.addEventListener('beforeunload', e => { if (busy) e.preventDefault(); });
		})();
		</script>
		<?php
	}
}
new Asha_Bot_User_Cleaner();
