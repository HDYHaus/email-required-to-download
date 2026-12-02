<?php
/**
 * Shortcode, submissions, and downloads.
 *
 * @package EmailRequiredDownload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ERDL_Frontend {
	private $repository;

	public function __construct( ERDL_Repository $repository ) {
		$this->repository = $repository;
	}

	public function init() {
		add_shortcode( 'email_required_download', array( $this, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_nopriv_erdl_submit_lead', array( $this, 'submit_lead' ) );
		add_action( 'admin_post_erdl_submit_lead', array( $this, 'submit_lead' ) );
		add_action( 'admin_post_nopriv_erd_submit_lead', array( $this, 'submit_lead' ) );
		add_action( 'admin_post_erd_submit_lead', array( $this, 'submit_lead' ) );
		add_action( 'admin_post_nopriv_erdl_download', array( $this, 'download' ) );
		add_action( 'admin_post_erdl_download', array( $this, 'download' ) );
		// Previously emailed URLs use action=erd_download; keep the endpoint for their token lifetime.
		add_action( 'admin_post_nopriv_erd_download', array( $this, 'download' ) );
		add_action( 'admin_post_erd_download', array( $this, 'download' ) );
	}

	public function enqueue() {
		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$has_shortcode = has_shortcode( $post->post_content, 'email_required_download' );
		$has_block     = has_block( 'email-required-to-download/download', $post->post_content );
		if ( ! $has_shortcode && ! $has_block ) {
			return;
		}

		wp_enqueue_style( 'erdl-frontend', ERDL_PLUGIN_URL . 'assets/css/frontend.css', array(), ERDL_VERSION );
	}

	public function shortcode( $atts ) {
		$atts  = shortcode_atts( array( 'id' => 0 ), $atts, 'email_required_download' );
		return $this->render_offer( absint( $atts['id'] ) );
	}

	public function render_offer( $offer_id, array $display_args = array() ) {
		$offer = $this->repository->get_offer( absint( $offer_id ) );
		$files = $offer ? $this->repository->get_offer_files( $offer->id ) : array();

		if ( ! $offer || ! $files ) {
			return '<div class="erdl-message erdl-error">' . esc_html__( 'This download is not available.', 'email-required-to-download' ) . '</div>';
		}

		$offer            = $this->apply_display_args( $offer, $display_args );
		$show_title       = $this->display_enabled( $display_args, 'title_mode', ! empty( $offer->show_title ) );
		$show_description = $this->display_enabled( $display_args, 'description_mode', ! empty( $offer->description ) );
		$message   = '';
		$show_form = true;
		$settings  = $this->repository->get_settings();
		$status = $this->query_value( 'erdl_status', 'erd_status' );
		$request_offer = $this->query_value( 'erdl_offer', 'erd_offer' );
		$token = $this->query_value( 'erdl_token', 'erd_token' );
		if ( null !== $status && null !== $request_offer && absint( $request_offer ) === absint( $offer->id ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$status = sanitize_key( wp_unslash( $status ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'invalid' === $status ) {
				$message = '<div class="erdl-message erdl-error">' . esc_html__( 'Please enter a valid email address and accept the consent checkbox.', 'email-required-to-download' ) . '</div>';
			} elseif ( 'sent' === $status ) {
				$message = '<div class="erdl-message erdl-success">' . esc_html__( 'Thanks. Check your inbox for the download link.', 'email-required-to-download' ) . '</div>';
			} elseif ( 'email_failed' === $status ) {
				$message = '<div class="erdl-message erdl-error">' . esc_html__( 'We could not send the download email. Please try again or contact the site owner.', 'email-required-to-download' ) . '</div>';
			} elseif ( 'ready' === $status && ! empty( $token ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$token = sanitize_text_field( wp_unslash( $token ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( $this->repository->validate_token( $token, $offer->id ) ) {
					$message   = '<div class="erdl-message erdl-success">' . wp_kses_post( $offer->success_message ) . $this->download_links( $token, $files, $offer ) . '</div>';
					$show_form = false;
				} else {
					$message = '<div class="erdl-message erdl-error">' . esc_html__( 'This download link is invalid or expired. Submit the form again to get a new link.', 'email-required-to-download' ) . '</div>';
				}
			}
		}

		ob_start();
		?>
		<div class="erdl-download" id="erdl-download-<?php echo esc_attr( $offer->id ); ?>"<?php echo $this->button_style_attr( $offer ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php if ( $show_title ) : ?>
				<h2 class="erdl-title"><?php echo esc_html( $offer->title ); ?></h2>
			<?php endif; ?>
			<?php if ( $show_description && ! empty( $offer->description ) ) : ?>
				<div class="erdl-description"><?php echo wp_kses_post( wpautop( $offer->description ) ); ?></div>
			<?php endif; ?>
			<?php echo $message; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php if ( $show_form ) : ?>
				<form class="erdl-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="erdl_submit_lead">
					<input type="hidden" name="offer_id" value="<?php echo esc_attr( $offer->id ); ?>">
					<input type="hidden" name="redirect_to" value="<?php echo esc_url( $this->redirect_url( $offer->id ) ); ?>">
					<?php wp_nonce_field( 'erdl_submit_lead_' . absint( $offer->id ) ); ?>
					<label>
						<span><?php esc_html_e( 'Email', 'email-required-to-download' ); ?></span>
						<input type="email" name="email" required autocomplete="email">
					</label>
					<?php if ( $offer->name_required ) : ?>
						<label>
							<span><?php esc_html_e( 'Name', 'email-required-to-download' ); ?></span>
							<input type="text" name="name" required autocomplete="name">
						</label>
					<?php endif; ?>
					<label class="erdl-consent">
						<input type="checkbox" name="consent" value="1" required>
						<span><?php echo wp_kses_post( $offer->consent_text ); ?></span>
					</label>
					<?php if ( $offer->require_confirmation ) : ?>
						<p class="erdl-hint">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: human-readable token expiry duration */
									__( 'We will email your download link. The link expires in %s.', 'email-required-to-download' ),
									$this->token_expiry_label( $settings['token_expiry_hours'] )
								)
							);
							?>
						</p>
					<?php endif; ?>
					<button type="submit"><?php echo esc_html( $offer->button_text ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public function submit_lead() {
		$offer_id = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0;
		$offer    = $this->repository->get_offer( $offer_id );
		$redirect = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : home_url( '/' );

		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! $offer || ( ! wp_verify_nonce( $nonce, 'erdl_submit_lead_' . $offer_id ) && ! wp_verify_nonce( $nonce, 'erd_submit_lead_' . $offer_id ) ) ) {
			wp_safe_redirect( add_query_arg( array( 'erdl_status' => 'invalid', 'erdl_offer' => $offer_id ), $redirect ) );
			exit;
		}

		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$consent = ! empty( $_POST['consent'] );

		if ( ! is_email( $email ) || ! $consent || ( $offer->name_required && '' === $name ) ) {
			wp_safe_redirect( add_query_arg( array( 'erdl_status' => 'invalid', 'erdl_offer' => $offer_id ), $redirect ) );
			exit;
		}

		$settings = $this->repository->get_settings();
		$expires  = time() + ( max( 1, absint( $settings['token_expiry_hours'] ) ) * HOUR_IN_SECONDS );
		$active_leads = $this->repository->get_active_leads_by_email( $offer_id, $email );
		foreach ( $active_leads as $active_lead ) {
			if ( ! $this->repository->validate_token( $active_lead->token, $offer_id ) ) {
				continue;
			}

			if ( $offer->require_confirmation ) {
				$sent = $this->send_confirmation_email( $email, $offer, $this->access_url( $redirect, $offer_id, $active_lead->token ) );
				$this->repository->update_lead_email_status( $active_lead->id, $sent ? 'sent' : 'failed' );
				wp_safe_redirect( add_query_arg( array( 'erdl_status' => $sent ? 'sent' : 'email_failed', 'erdl_offer' => $offer_id ), $redirect ) );
				exit;
			}

			wp_safe_redirect( add_query_arg( array( 'erdl_status' => 'ready', 'erdl_offer' => $offer_id, 'erdl_token' => $active_lead->token ), $redirect ) );
			exit;
		}

		$lead_id  = $this->repository->create_lead(
			array(
				'offer_id'         => $offer_id,
				'email'            => $email,
				'name'             => $name,
				'token'            => 'pending',
				'token_expires_at' => gmdate( 'Y-m-d H:i:s', $expires ),
				'consent_text'     => $offer->consent_text,
				'email_status'     => $offer->require_confirmation ? 'pending' : 'not_required',
				'referrer'         => wp_get_referer() ? wp_get_referer() : '',
				'ip_hash'          => $this->hash_ip(),
				'user_agent'       => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_textarea_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			)
		);
		if ( ! $lead_id ) {
			ERDL_Tokens::log_validation_failure( 'lead_insert_failed' );
			wp_safe_redirect( add_query_arg( array( 'erdl_status' => 'email_failed', 'erdl_offer' => $offer_id ), $redirect ) );
			exit;
		}

		$token = ERDL_Tokens::create( $lead_id, $offer_id, $expires );
		if ( ! $this->repository->update_lead_token( $lead_id, $token ) ) {
			ERDL_Tokens::log_validation_failure( 'token_write_failed_after_submission' );
			wp_safe_redirect( add_query_arg( array( 'erdl_status' => 'email_failed', 'erdl_offer' => $offer_id ), $redirect ) );
			exit;
		}

		if ( $offer->require_confirmation ) {
			$sent = $this->send_confirmation_email( $email, $offer, $this->access_url( $redirect, $offer_id, $token ) );
			$this->repository->update_lead_email_status( $lead_id, $sent ? 'sent' : 'failed' );
			wp_safe_redirect( add_query_arg( array( 'erdl_status' => $sent ? 'sent' : 'email_failed', 'erdl_offer' => $offer_id ), $redirect ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( array( 'erdl_status' => 'ready', 'erdl_offer' => $offer_id, 'erdl_token' => $token ), $redirect ) );
		exit;
	}

	public function download() {
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token_data = $this->repository->validate_token( $token );

		if ( ! $token_data ) {
			wp_die( esc_html__( 'This download link is invalid or expired.', 'email-required-to-download' ), 403 );
		}

		$lead  = $token_data['lead'];
		$parts = $token_data['parts'];
		$offer = $this->repository->get_offer( $parts['offer_id'] );
		$file  = $this->repository->get_offer_file( $parts['offer_id'], isset( $_GET['file_id'] ) ? absint( $_GET['file_id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $offer || ! $file ) {
			wp_die( esc_html__( 'This download link is invalid.', 'email-required-to-download' ), 403 );
		}

		$this->repository->mark_downloaded( $lead->id );
		if ( isset( $offer->delivery_mode ) && 'protected' === $offer->delivery_mode ) {
			$this->stream_protected_file( $file, ! empty( $offer->force_download ) );
		}

		wp_safe_redirect( esc_url_raw( $file->file_url ) );
		exit;
	}

	private function send_confirmation_email( $email, $offer, $access_url ) {
		$subject = sprintf(
			/* translators: %s: offer title */
			__( 'Your download: %s', 'email-required-to-download' ),
			$offer->title
		);
		$message = sprintf(
			/* translators: 1: offer title, 2: download URL, 3: human-readable token expiry duration */
			__( "Thanks for requesting %1\$s.\n\nDownload it here:\n%2\$s\n\nThis link expires in %3\$s.", 'email-required-to-download' ),
			$offer->title,
			$access_url,
			$this->token_expiry_label( $this->repository->get_settings()['token_expiry_hours'] )
		);

		return wp_mail( $email, $subject, $message );
	}

	private function download_links( $token, array $files, $offer ) {
		if ( 1 === count( $files ) ) {
			return ' <a class="erdl-download-button" href="' . esc_url( $this->download_url( $token, $files[0]->id ) ) . '">' . esc_html( $offer->button_text ) . '</a>';
		}

		$output = '<div class="erdl-download-list">';
		foreach ( $files as $file ) {
			$label   = $file->file_label ? $file->file_label : $this->file_label_from_url( $file->file_url );
			$output .= '<a class="erdl-download-button" href="' . esc_url( $this->download_url( $token, $file->id ) ) . '">' . esc_html( $label ) . '</a>';
		}
		$output .= '</div>';

		return $output;
	}

	private function apply_display_args( $offer, array $display_args ) {
		$offer = clone $offer;

		if ( ! empty( $display_args['button_text'] ) ) {
			$offer->button_text = $display_args['button_text'];
		}

		if ( ! empty( $display_args['use_button_colors'] ) ) {
			$offer->use_button_colors = 1;
			if ( ! empty( $display_args['button_bg_color'] ) ) {
				$offer->button_bg_color = $display_args['button_bg_color'];
			}
			if ( ! empty( $display_args['button_text_color'] ) ) {
				$offer->button_text_color = $display_args['button_text_color'];
			}
		}

		return $offer;
	}

	private function display_enabled( array $display_args, $key, $offer_default ) {
		$mode = isset( $display_args[ $key ] ) ? $display_args[ $key ] : 'offer';
		if ( 'show' === $mode ) {
			return true;
		}
		if ( 'hide' === $mode ) {
			return false;
		}

		return $offer_default;
	}

	private function stream_protected_file( $file, $force_download ) {
		$path = isset( $file->protected_path ) ? $file->protected_path : '';
		$real_path = $path ? realpath( $path ) : false;
		$protected_dir = ERDL_Activator::protected_dir();
		$real_dir      = $protected_dir ? realpath( $protected_dir ) : false;
		if ( ! $real_path || ! $real_dir || 0 !== strpos( $real_path, trailingslashit( $real_dir ) ) || ! file_exists( $real_path ) || ! is_readable( $real_path ) ) {
			wp_die( esc_html__( 'This download file is not available.', 'email-required-to-download' ), 404 );
		}

		$filename = $this->download_filename( $file );
		$mime     = ! empty( $file->mime_type ) ? $file->mime_type : 'application/octet-stream';

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $real_path ) );
		header( 'Content-Disposition: ' . ( $force_download ? 'attachment' : 'inline' ) . '; filename="' . rawurlencode( $filename ) . '"' );
		readfile( $real_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	private function download_filename( $file ) {
		$source    = basename( $file->protected_path );
		$filename  = ! empty( $file->file_label ) ? sanitize_file_name( $file->file_label ) : $source;
		$extension = pathinfo( $source, PATHINFO_EXTENSION );
		if ( '' !== $extension && strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) !== strtolower( $extension ) ) {
			$filename .= '.' . $extension;
		}

		return $filename;
	}

	private function button_style_attr( $offer ) {
		if ( empty( $offer->use_button_colors ) ) {
			return '';
		}

		$styles = array();
		$bg_color = ! empty( $offer->button_bg_color ) ? sanitize_hex_color( $offer->button_bg_color ) : '';
		if ( $bg_color ) {
			$styles[] = '--erdl-button-bg:' . $bg_color;
		}
		$text_color = ! empty( $offer->button_text_color ) ? sanitize_hex_color( $offer->button_text_color ) : '';
		if ( $text_color ) {
			$styles[] = '--erdl-button-color:' . $text_color;
		}

		return $styles ? ' style="' . esc_attr( implode( ';', $styles ) ) . '"' : '';
	}

	private function access_url( $redirect, $offer_id, $token ) {
		return add_query_arg(
			array(
				'erdl_status' => 'ready',
				'erdl_offer'  => absint( $offer_id ),
				'erdl_token'  => $token,
			),
			$redirect
		);
	}

	private function download_url( $token, $file_id = 0 ) {
		$args = array(
			'action' => 'erdl_download',
			'token'  => $token,
		);
		if ( $file_id ) {
			$args['file_id'] = absint( $file_id );
		}

		return add_query_arg(
			$args,
			admin_url( 'admin-post.php' )
		);
	}

	private function current_url() {
		$scheme = is_ssl() ? 'https://' : 'http://';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return esc_url_raw( $scheme . $host . $uri );
	}

	/** Read the renamed query variable while keeping existing emailed URLs valid. */
	private function query_value( $new_key, $legacy_key ) {
		if ( isset( $_GET[ $new_key ] ) && is_scalar( $_GET[ $new_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return sanitize_text_field( wp_unslash( (string) $_GET[ $new_key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( isset( $_GET[ $legacy_key ] ) && is_scalar( $_GET[ $legacy_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return sanitize_text_field( wp_unslash( (string) $_GET[ $legacy_key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		return null;
	}

	private function redirect_url( $offer_id ) {
		$url = remove_query_arg( array( 'erdl_status', 'erdl_offer', 'erdl_token', 'erd_status', 'erd_offer', 'erd_token' ), $this->current_url() );
		return $url . '#erdl-download-' . absint( $offer_id );
	}

	private function file_label_from_url( $file_url ) {
		$path = wp_parse_url( $file_url, PHP_URL_PATH );
		if ( $path ) {
			return basename( $path );
		}

		return __( 'Download file', 'email-required-to-download' );
	}

	private function token_expiry_label( $hours ) {
		$hours = max( 1, absint( $hours ) );
		return sprintf(
			/* translators: %d: number of hours */
			_n( '%d hour', '%d hours', $hours, 'email-required-to-download' ),
			$hours
		);
	}

	private function hash_ip() {
		$settings = $this->repository->get_settings();
		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $ip ? hash_hmac( 'sha256', $ip, $settings['ip_hash_salt'] ) : '';
	}
}
