<?php
// Helpful features for GiveWP

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Bail if GiveWP is not active
if ( ! class_exists( 'Give' ) ) {
	return;
}


// Change the donation status to complete if the WC Order status is "Processing"
// This sends the thank you email out right away instead of waiting until the product ships and is marked "Completed" in WC
if ( ! function_exists( 'squarecandy_give_wc_sync_payment_status' ) ) :
	add_filter( 'give_wc_sync_payment_status', 'squarecandy_give_wc_sync_payment_status', 999, 3 );
	function squarecandy_give_wc_sync_payment_status( $wc_order_status, $donation_id, $wc_order ) {
		// get the original WC status again because Give smooshes 'pending', 'processing' and 'on-hold' into 'pending' before this hook in $wc_order_status
		$wc_original_status = $wc_order->get_status();

		if ( 'processing' === $wc_original_status ) {
			$wc_order_status = 'completed';
		}

		return $wc_order_status;
	}
endif;


// Validate Give form submissions
if ( ! function_exists( 'give_squarecandy_validate_submission' ) ) :
	/**
	 * Validate the submission of a Give form
	 *
	 * @param array $valid_data
	 * @param array $data
	 *
	 * @return array
	 */
	function give_squarecandy_validate_submission( $valid_data, $data ) {

		// check for a valid gateway
		$gateway     = $valid_data['gateway'] ?? false;
		$formid      = $data['give-form-id'] ?? false;
		$valid_forms = give_get_enabled_payment_gateways( $formid );

		// if gateway slug is not a key in the array of valid gateways, or gateway is totally empty, set error state
		if ( ! array_key_exists( $gateway, $valid_forms ) || empty( $gateway ) ) {
			give_set_error( 'gateway_invalid', __( 'Something went wrong. We were not able to detect a selected payment gateway. Please contact customer support for assistance.', 'give' ) );
		}

		// Confirm javascript is enabled
		$jscheck = $data['givewp_js_test'] ?? false;
		// throw an error if the jscheck value is not today's date.
		// also check for yesterday in case someone submits immeidately after midnight
		if ( (int) wp_date( 'Ymd' ) !== (int) $jscheck && ( (int) wp_date( 'Ymd' ) - 1 ) !== (int) $jscheck ) {
			// show the user an error message
			give_set_error( 'jscheck_invalid', __( 'We were not able to verify your submission. Please ensure you are using a browser with javascript enabled - it is required for the functionality of this donation form. If you are still having trouble, please contact customer support for assistance.', 'give' ) );
			// log the error
			give_record_log( 'Invalid JS check (Square Candy Security Check)', $data, 0, 'error' );
		}

		// Reject account creation on forms that don't offer registration (GiveWP creates the WP user before payment runs).
		$wants_account = ! empty( $data['give_create_account'] ) || 'needs-to-register' === ( $data['give-purchase-var'] ?? '' );
		if ( $wants_account && ! is_user_logged_in() && ! in_array( give_show_login_register_option( (int) $formid ), array( 'registration', 'both' ), true ) ) {
			give_set_error( 'registration_invalid', __( 'Account registration is not available on this form.', 'give' ) );
		}

		// Reject attack-style name fields. Read raw $_POST: give_clean() blanks serialized values, so $data never shows the payload.
		foreach ( array( 'give_first', 'give_last', 'give_title' ) as $name_field ) {
			if ( ! isset( $_POST[ $name_field ] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by Give before this hook runs
				continue;
			}
			$name_value = wp_unslash( $_POST[ $name_field ] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only pattern-tested, never stored
			if ( ! is_string( $name_value ) || mb_strlen( $name_value ) > 100 || preg_match( '/attacker|tcpdf|[{}\\\\<>]|\b[OCas]:\d+:/i', $name_value ) ) {
				give_set_error( 'invalid_name_chars', __( 'Please enter a valid name.', 'give' ) );
				break;
			}
		}

		return $valid_data;
	}
	add_action( 'give_checkout_error_checks', 'give_squarecandy_validate_submission', 10, 2 );
endif;

// create a new hidden field for the js check
if ( ! function_exists( 'give_squarecandy_add_hidden_jscheck_field' ) ) :
	add_action( 'give_fields_payment_mode_before_gateways', 'give_squarecandy_add_hidden_jscheck_field', 10, 1 );
	function give_squarecandy_add_hidden_jscheck_field( $collection ) {
		$collection->append( give_field( 'hidden', 'givewp_js_test' ) );
	}
endif;

// load the js check value into the hidden field
if ( ! function_exists( 'give_squarecandy_jscheck_footer_script' ) ) :
	function give_squarecandy_jscheck_footer_script() {
		// generate date to check against
		$jscheck = wp_date( 'Ymd' );
		?>
		<script type="text/javascript">
			// use javascript to load the date value into the hidden field with name givewp_js_test
			var jsCheck = document.querySelector('input[name="givewp_js_test"]');
			if (jsCheck) {
				jsCheck.value = '<?php echo $jscheck; ?>';
			}
		</script>
		<?php
	}
	add_action( 'wp_footer', 'give_squarecandy_jscheck_footer_script', 9999 );
endif;


// GIVEWP - Data Export Improvements
// ADD THE ABILITY TO FILTER BY & EXPORT THE ANONYMOUS DONATION FIELD
if ( class_exists( 'Give\Donations\DonationsAdminPage' ) ) :

	/**
	* GIVEWP - Add checkbox to select the 'Anonymous Donation' to an export via Donations > Tools > Export > Generate CSV
	*/
	if ( ! function_exists( 'squarecandy_give_export_donation_standard_payment_fields' ) ) :
		add_action( 'give_export_donation_standard_payment_fields', 'squarecandy_give_export_donation_standard_payment_fields' );
		function squarecandy_give_export_donation_standard_payment_fields() {
			?>
			<li>
				<label for="give-export-anonymous-donation">
					<input type="checkbox" checked
						name="give_give_donations_export_option[anonymous_donation]"
						id="give-export-anonymous-donation"><?php _e( 'Anonymous Donation', 'give' ); ?>
				</label>
			</li>
			<?php
		}
	endif;

	/**
	* GIVEWP - Filter to modify Donation CSV data when exporting donation
	* If 'anonymous_donation' export checkbox checked, pull the '_give_anonymous_donation' value for the donation
	*
	* @param array Donation data
	* @param Give_Payment              $payment Instance of Give_Payment
	* @param array                     $columns Donation data $columns that are not being merge
	* @param Give_Export_Donations_CSV $this    Instance of Give_Export_Donations_CSV
	*
	* @return array Donation data
	*/
	if ( ! function_exists( 'squarecandy_give_export_donation_data' ) ) :
		add_filter( 'give_export_donation_data', 'squarecandy_give_export_donation_data', 10, 4 );
		function squarecandy_give_export_donation_data( $data, $payment, $columns, $give ) {

			$data['anonymous_donation'] = ! empty( $payment->payment_meta['_give_anonymous_donation'] ) ? 'Anonymous' : '';
			return $data;
		}
	endif;

	/**
	 * GIVEWP - Filter to get columns name when exporting donation
	 * If 'anonymous_donation' export checkbox checked, customize the title for the column in the csv
	 *
	 * @since 2.1
	 *
	 * @param array $cols    columns name for CSV
	 * @param array $columns columns select by admin to export
	 */
	if ( ! function_exists( 'squarecandy_give_export_donation_get_columns_name' ) ) :
		add_filter( 'give_export_donation_get_columns_name', 'squarecandy_give_export_donation_get_columns_name', 10, 2 );
		function squarecandy_give_export_donation_get_columns_name( $cols, $columns ) {
			if ( isset( $columns['anonymous_donation'] ) ) {
				$cols['anonymous_donation'] = __( 'Anonymous Donation', 'give' );
			}
			return $cols;
		}
	endif;

	// GIVEWP - ADD AN ANONYMOUS DONATION FILTER TO LIST VIEW

	/**
	 * Payments View.
	 *
	 * On the admin donations list page, adds a link to view only anonymous donations
	 * (based on give_recurring_payments_table_views)
	 *
	 * @since  1.0
	 * @access public
	 *
	 * @param array $views
	 * @param Give_Payment_History_Table $donation_table
	 *
	 * @return array
	 */
	if ( ! function_exists( 'squarecandy_give_anonymous_payments_table_views' ) ) :
		add_filter( 'give_payments_table_views', 'squarecandy_give_anonymous_payments_table_views', 20, 2 );
		function squarecandy_give_anonymous_payments_table_views( $views, $donation_table ) {

			$current = isset( $_GET['anonymous_donation'] ) ? $_GET['anonymous_donation'] : ''; //phpcs:ignore WordPress.Security.NonceVerification.Recommended

			// bc of the way give sets up their existing filter links, they can end up with ?anonymous_donation in them too, so filter that out
			if ( '1' === $current ) {
				foreach ( $views as $key => $url ) {
					$views[ $key ] = str_replace( '&#038;anonymous_donation=1', '', $url );
				}
			}

			//set up a GiveWP query to get the number of anonymous donations
			$args = array(
				'number'     => -1, // Extract all donations
				'meta_query' => array(
					array(
						array(
							'key'   => '_give_anonymous_donation',
							'value' => '1',
						),
					),
				),
			);

			$donations_obj = new Give_Payments_Query( $args );
			$count         = count( $donations_obj->get_payments() );
			$renewal_count = '&nbsp;<span class="count">(' . $count . ')</span>';

			// get a new admin url for our query, first removing other possible parameters from the url
			// (there's prob a better to do this but this is how givewp does it)
			$status_url = add_query_arg(
				array( 'anonymous_donation' => '1' ),
				remove_query_arg(
					array(
						'paged',
						'_wpnonce',
						'_wp_http_referer',
						'donation_type',
						'status',
					)
				)
			);

			$views['anonymous_donation'] = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( $status_url ),
				'1' === $current ? ' class="current"' : '',
				__( 'Anonymous', 'give-anonymous' ) . $renewal_count
			);

			return $views;
		}
	endif;

	/**
	 * GIVEWP - On the admin donations list page, add a hidden input for 'anonymous_donation'
	 */
	if ( ! function_exists( 'squarecandy_give_recurring_payment_table_advanced_filters' ) ) :
		add_action( 'give_payment_table_advanced_filters', 'squarecandy_give_recurring_payment_table_advanced_filters' );
		function squarecandy_give_recurring_payment_table_advanced_filters() {
			if ( ! empty( $_GET['anonymous_donation'] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				?>
				<input type="hidden" name="anonymous_donation" value="<?php echo give_clean( $_GET['anonymous_donation'] ); //phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>">
				<?php
			}
		}
	endif;

	/**
	 * Filter to modify Payment table Meta Query
	 * On the admin donations list page, add the value of GET['anonymous_donation'] to the query
	 */
	if ( ! function_exists( 'squarecandy_give_recurring_payment_table_payments_query' ) ) :
		add_filter( 'give_payment_table_payments_query', 'squarecandy_give_recurring_payment_table_payments_query' );
		function squarecandy_give_recurring_payment_table_payments_query( $args ) {
			if ( ! empty( $_GET['anonymous_donation'] ) && '1' === give_clean( $_GET['anonymous_donation'] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$args['meta_query'] = array(
					array(
						'key'   => '_give_anonymous_donation',
						'value' => '1',
					),
				);
			}
			return $args;
		}
	endif;

	if ( ! function_exists( 'squarecandy_give_payments_table_columns' ) ) :
		add_filter( 'give_payments_table_columns', 'squarecandy_give_payments_table_columns' );
		// GIVEWP - ADD AN ANONYMOUS DONATION COLUMN TO LIST VIEW
		function squarecandy_give_payments_table_columns( $columns ) {
			$details                       = array_pop( $columns );
			$columns['anonymous_donation'] = __( 'Anonymous', 'give' );
			$columns['details']            = $details;
			return $columns;
		}
	endif;

	if ( ! function_exists( 'squarecandy_give_payments_table_column' ) ) :
		add_filter( 'give_payments_table_column', 'squarecandy_give_payments_table_column', 10, 3 );
		function squarecandy_give_payments_table_column( $value, $payment_id, $column_name ) {
			if ( 'anonymous_donation' === $column_name ) {
				$anon  = give_get_meta( $payment_id, '_give_anonymous_donation', true );
				$value = $anon ? 'Yes' : '';
			}
			return $value;
		}
	endif;
endif; // end GiveWP


add_action( 'admin_enqueue_scripts', 'squarecandy_givewp_campaign_workaround' );
function squarecandy_givewp_campaign_workaround() {
	$screen = get_current_screen();
	if ( 'give_forms_page_give-campaigns' === $screen->base ) {
		// use jQuery one to launch our script when the Add a campaign modal is opened
		// then watch the form and when we're on the donation amount page, enable the "continue" button
		// if you close and then open the modal, disconnect and then rerun the script
		$script = "
		function undisableButton() {
			if( jQuery('button.dy7naL1zW7YbFkcE67R9').length ){
				const continueButton = jQuery('.givewp-modal-wrapper .givewp-campaigns__form button[type=submit]');
				continueButton.attr('disabled',false);
				continueButton.removeClass('disabled');
			}
		}
		const observer = new MutationObserver(() => {
			undisableButton()
		});
		jQuery(document).on('click','#give-admin-campaigns-root .button-primary',function(){
			undisableButton();
			observer.observe(document.querySelector('.givewp-modal-wrapper .givewp-campaigns__form'), {
			  subtree: true,
			  childList: true,
			});
		});
		jQuery(document).on('click','.givewp-modal-close',function(){
			observer.disconnect();
		});";
		wp_add_inline_script( 'jquery', $script, 'before' ); //requires jquery
	}
}

// Redirect GiveWP Donor Single Overview to Legacy Overview
// /wp-admin/edit.php?post_type=give_forms&page=give-donors&view=overview&id=1234 TO
// /wp-admin/edit.php?post_type=give_forms&page=give-donors&view=legacy-overview&id=1234

// NOTE: remove this when https://givewp.featureos.app/p/give-manager-role-should-be-able-to-edit-donor-profiles is resolved
add_action( 'admin_init', 'squarecandy_givewp_redirect_donor_overview' );
function squarecandy_givewp_redirect_donor_overview() {
	if ( isset( $_GET['post_type'] ) && 'give_forms' === $_GET['post_type'] && isset( $_GET['page'] ) && 'give-donors' === $_GET['page'] && isset( $_GET['view'] ) && 'overview' === $_GET['view'] ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$redirect_url = add_query_arg(
			array(
				'view' => 'legacy-overview',
			),
			remove_query_arg( 'view' )
		);
		wp_safe_redirect( esc_url_raw( $redirect_url ) );
		exit;
	}
}

