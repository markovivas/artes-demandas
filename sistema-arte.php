<?php
/**
 * Plugin Name: Sistema Arte
 * Description: Sistema de gerenciamento de demandas de arte com formulário público, lista de pendências e quadro Kanban no WordPress.
 * Version: 1.2.0
 * Author: Marco Antonio Vivas
 * Text Domain: sistema-arte
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sistema_Arte_Plugin {
	const POST_TYPE           = 'arte_demanda';
	const STATUS_TAXONOMY     = 'arte_status';
	const META_REQUESTER      = '_arte_requester_name';
	const META_LOCATION       = '_arte_location';
	const META_CONTACT        = '_arte_contact';
	const META_DETAILS        = '_arte_details';
	const META_DUE_DATE       = '_arte_due_date';
	const META_PRIORITY       = '_arte_priority';
	const META_SEQUENCE       = '_arte_sequence_id';
	const META_ATTACHMENT_ID  = '_arte_attachment_id';
	const META_ATTACHMENT_IDS = '_arte_attachment_ids';
	const META_FINAL_ART_ID   = '_arte_final_art_id';
	const META_FINAL_ART_IDS  = '_arte_final_art_ids';
	const META_ACTIVITY_LOG   = '_arte_activity_log';
	const OPTION_LAST_ID      = 'arte_last_sequence_id';
	const OPTION_LOCATIONS    = 'arte_locations';
	const AJAX_NONCE_ACTION   = 'arte_kanban_nonce';
	const FORM_NONCE_ACTION   = 'arte_front_form_nonce';
	const EDIT_NONCE_ACTION   = 'arte_front_edit_nonce';
	const STATUS_BACKLOG      = 'demanda';
	const STATUS_TODO         = 'fazer';
	const STATUS_DOING        = 'fazendo';
	const STATUS_DONE         = 'feito';
	const STATUS_ARCHIVED     = 'arquivada';
	const MAX_FILE_SIZE       = 10485760; // 10MB
	const MAX_DETAILS_LENGTH  = 2000;
	const TRACKING_PER_PAGE   = 10;

	/**
	 * Cache for posts by status to avoid duplicate queries.
	 *
	 * @var array
	 */
	private $posts_cache = array();

	/**
	 * Boot plugin hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'register_status_taxonomy' ) );
		add_action( 'init', array( $this, 'maybe_handle_front_submission' ) );
		add_action( 'init', array( $this, 'maybe_handle_front_edit' ) );
		add_action( 'init', array( $this, 'maybe_handle_approval_action' ) );
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_boxes' ) );
		add_action( 'post_edit_form_tag', array( $this, 'add_edit_form_enctype' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_public_assets' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'ensure_sequence_id' ), 10, 3 );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'ensure_default_status' ), 20, 3 );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save_final_art_meta' ), 30, 3 );
		add_action( 'wp_ajax_arte_update_status', array( $this, 'ajax_update_status' ) );
		add_action( 'admin_post_arte_archive_demanda', array( $this, 'handle_archive_request' ) );
		add_action( 'admin_post_arte_restore_demanda', array( $this, 'handle_restore_request' ) );
		add_action( 'admin_post_arte_save_locations', array( $this, 'handle_locations_save' ) );
		add_action( 'admin_post_arte_factory_reset', array( $this, 'handle_factory_reset' ) );
		add_filter( 'upload_mimes', array( $this, 'allow_common_upload_types' ) );

		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
	}

	/**
	 * Plugin activation handler.
	 *
	 * @return void
	 */
	public static function activate() {
		$plugin = new self();
		$plugin->register_post_type();
		$plugin->register_status_taxonomy();
		$plugin->create_default_terms();
		$plugin->maybe_seed_locations();
		flush_rewrite_rules();
	}

	/**
	 * Register custom post type.
	 *
	 * @return void
	 */
	public function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels' => array(
					'name'          => __( 'Demandas de Arte', 'sistema-arte' ),
					'singular_name' => __( 'Demanda de Arte', 'sistema-arte' ),
					'add_new_item'  => __( 'Nova Demanda de Arte', 'sistema-arte' ),
					'edit_item'     => __( 'Editar Demanda', 'sistema-arte' ),
					'menu_name'     => __( 'Demandas de Arte', 'sistema-arte' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false,
				'supports'        => array( 'title', 'editor', 'author', 'thumbnail' ),
				'has_archive'     => false,
				'rewrite'         => false,
				'capability_type' => 'post',
				'show_in_rest'    => false,
				'menu_icon'       => 'dashicons-art',
			)
		);
	}

	/**
	 * Register taxonomy for workflow statuses.
	 *
	 * @return void
	 */
	public function register_status_taxonomy() {
		register_taxonomy(
			self::STATUS_TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Status', 'sistema-arte' ),
					'singular_name' => __( 'Status', 'sistema-arte' ),
				),
				'public'            => false,
				'show_ui'           => true,
				'show_admin_column' => true,
				'hierarchical'      => false,
				'rewrite'           => false,
			)
		);

		$this->create_default_terms();
	}

	/**
	 * Create workflow terms when missing.
	 *
	 * @return void
	 */
	private function create_default_terms() {
		$terms = array(
			self::STATUS_BACKLOG  => __( 'Demanda', 'sistema-arte' ),
			self::STATUS_TODO     => __( 'Fazer', 'sistema-arte' ),
			self::STATUS_DOING    => __( 'Fazendo', 'sistema-arte' ),
			self::STATUS_DONE     => __( 'Feito', 'sistema-arte' ),
			self::STATUS_ARCHIVED => __( 'Arquivada', 'sistema-arte' ),
		);

		foreach ( $terms as $slug => $label ) {
			if ( ! term_exists( $slug, self::STATUS_TAXONOMY ) ) {
				wp_insert_term(
					$label,
					self::STATUS_TAXONOMY,
					array(
						'slug' => $slug,
					)
				);
			}
		}
	}

	/**
	 * Seed default locations on first run.
	 *
	 * @return void
	 */
	private function maybe_seed_locations() {
		$stored = get_option( self::OPTION_LOCATIONS, null );

		if ( null !== $stored ) {
			return;
		}

		update_option(
			self::OPTION_LOCATIONS,
			array(
				'Gabinete',
				'Saude',
				'Educacao',
				'Assistencia Social',
				'Comunicacao',
			),
			false
		);
	}

	/**
	 * Register shortcode.
	 *
	 * @return void
	 */
	public function register_shortcode() {
		add_shortcode( 'Sistema-Arte', array( $this, 'render_shortcode' ) );
		add_shortcode( 'sistema-arte', array( $this, 'render_shortcode' ) );
		add_shortcode( 'Sistema-Arte-Acompanhar', array( $this, 'render_tracking_shortcode' ) );
		add_shortcode( 'sistema-arte-acompanhar', array( $this, 'render_tracking_shortcode' ) );
	}

	/**
	 * Register public assets.
	 *
	 * @return void
	 */
	public function enqueue_public_assets() {
		wp_register_style(
			'arte-google-fonts',
			'https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap',
			array(),
			null
		);

		wp_register_style(
			'arte-font-awesome',
			'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css',
			array(),
			'6.5.2'
		);

		wp_register_style(
			'sistema-arte-public',
			plugin_dir_url( __FILE__ ) . 'assets/css/public.css',
			array( 'arte-google-fonts', 'arte-font-awesome' ),
			'1.5.0'
		);

		wp_register_script(
			'sistema-arte-public',
			plugin_dir_url( __FILE__ ) . 'assets/js/public.js',
			array(),
			'1.5.0',
			true
		);
	}

	/**
	 * Get icon markup matching the modern intranet design.
	 *
	 * @param string $icon Icon key.
	 * @return string
	 */
	public function get_icon( $icon ) {
		$icons = array(
			'palette'    => '<i class="fa-solid fa-palette" aria-hidden="true"></i>',
			'paintbrush' => '<i class="fa-solid fa-paintbrush" aria-hidden="true"></i>',
			'user'       => '<i class="fa-solid fa-user-tie" aria-hidden="true"></i>',
			'pen'        => '<i class="fa-solid fa-pen-nib" aria-hidden="true"></i>',
			'paperclip'  => '<i class="fa-solid fa-paperclip" aria-hidden="true"></i>',
			'upload'     => '<i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>',
			'clock'      => '<i class="fa-solid fa-clock" aria-hidden="true"></i>',
			'info'       => '<i class="fa-solid fa-circle-info" aria-hidden="true"></i>',
			'send'       => '<i class="fa-solid fa-paper-plane" aria-hidden="true"></i>',
			'check'      => '<i class="fa-solid fa-check" aria-hidden="true"></i>',
			'edit'       => '<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>',
			'trash'      => '<i class="fa-regular fa-trash-can" aria-hidden="true"></i>',
			'times'      => '<i class="fa-solid fa-xmark" aria-hidden="true"></i>',
			'search'     => '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>',
			'download'   => '<i class="fa-solid fa-download" aria-hidden="true"></i>',
			'eye'        => '<i class="fa-solid fa-eye" aria-hidden="true"></i>',
			'file'       => '<i class="fa-solid fa-file" aria-hidden="true"></i>',
			'phone'      => '<i class="fa-solid fa-phone" aria-hidden="true"></i>',
			'flag'       => '<i class="fa-solid fa-flag" aria-hidden="true"></i>',
		);

		return $icons[ $icon ] ?? '';
	}

	/**
	 * Enqueue admin assets on plugin pages.
	 *
	 * @param string $hook Admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook ) {
		$allowed_hooks = array(
			'toplevel_page_sistema-arte-kanban',
			'sistema-arte_page_sistema-arte-arquivadas',
			'sistema-arte_page_sistema-arte-locais',
			'sistema-arte_page_sistema-arte-ferramentas',
		);

		if ( ! in_array( $hook, $allowed_hooks, true ) ) {
			return;
		}

		wp_enqueue_style(
			'sistema-arte-admin',
			plugin_dir_url( __FILE__ ) . 'assets/css/admin.css',
			array(),
			'1.4.0'
		);

		wp_enqueue_script( 'jquery-ui-sortable' );
		wp_enqueue_script(
			'sistema-arte-admin',
			plugin_dir_url( __FILE__ ) . 'assets/js/admin.js',
			array( 'jquery', 'jquery-ui-sortable' ),
			'1.4.0',
			true
		);

		wp_localize_script(
			'sistema-arte-admin',
			'arteKanban',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::AJAX_NONCE_ACTION ),
				'loadingText' => __( 'Atualizando...', 'sistema-arte' ),
				'errorText'   => __( 'Erro ao atualizar. Recarregando...', 'sistema-arte' ),
			)
		);
	}

	/**
	 * Register top-level menu and submenus.
	 *
	 * @return void
	 */
	public function register_admin_page() {
		add_menu_page(
			__( 'Sistema Arte', 'sistema-arte' ),
			__( 'Sistema Arte', 'sistema-arte' ),
			'edit_posts',
			'sistema-arte-kanban',
			array( $this, 'render_admin_page' ),
			'dashicons-format-gallery',
			26
		);

		add_submenu_page(
			'sistema-arte-kanban',
			__( 'Sistema Arte', 'sistema-arte' ),
			__( 'Kanban', 'sistema-arte' ),
			'edit_posts',
			'sistema-arte-kanban',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'sistema-arte-kanban',
			__( 'Demandas Arquivadas', 'sistema-arte' ),
			__( 'Demandas Arquivadas', 'sistema-arte' ),
			'edit_posts',
			'sistema-arte-arquivadas',
			array( $this, 'render_archived_page' )
		);

		add_submenu_page(
			'sistema-arte-kanban',
			__( 'Locais', 'sistema-arte' ),
			__( 'Locais', 'sistema-arte' ),
			'manage_options',
			'sistema-arte-locais',
			array( $this, 'render_locations_page' )
		);

		add_submenu_page(
			'sistema-arte-kanban',
			__( 'Ferramentas', 'sistema-arte' ),
			__( 'Ferramentas', 'sistema-arte' ),
			'manage_options',
			'sistema-arte-ferramentas',
			array( $this, 'render_tools_page' )
		);
	}

	/**
	 * Register admin meta boxes for demand editing.
	 *
	 * @return void
	 */
	public function register_meta_boxes() {
		add_meta_box(
			'arte-final-art',
			__( 'Arte Pronta', 'sistema-arte' ),
			array( $this, 'render_final_art_meta_box' ),
			self::POST_TYPE,
			'side',
			'high'
		);
	}

	/**
	 * Ensure the demand edit form can upload files.
	 *
	 * @param WP_Post $post Current post object.
	 * @return void
	 */
	public function add_edit_form_enctype( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		if ( self::POST_TYPE !== $post->post_type ) {
			return;
		}

		echo ' enctype="multipart/form-data"';
	}

	/**
	 * Ensure a sequential code exists.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 * @param bool    $update Update flag.
	 * @return void
	 */
	public function ensure_sequence_id( $post_id, $post, $update ) {
		if ( wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		if ( get_post_meta( $post_id, self::META_SEQUENCE, true ) ) {
			return;
		}

		$last_id   = (int) get_option( self::OPTION_LAST_ID, 0 );
		$next_id   = $last_id + 1;
		$formatted = sprintf( 'A%03d', $next_id );

		update_post_meta( $post_id, self::META_SEQUENCE, $formatted );
		update_option( self::OPTION_LAST_ID, $next_id, false );
	}

	/**
	 * Ensure default workflow status exists on save.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 * @param bool    $update Update flag.
	 * @return void
	 */
	public function ensure_default_status( $post_id, $post, $update ) {
		if ( wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		$terms = wp_get_post_terms( $post_id, self::STATUS_TAXONOMY, array( 'fields' => 'ids' ) );

		if ( empty( $terms ) ) {
			wp_set_object_terms( $post_id, self::STATUS_BACKLOG, self::STATUS_TAXONOMY, false );
		}
	}

	/**
	 * Handle public form submission.
	 *
	 * @return void
	 */
	public function maybe_handle_front_submission() {
		if ( 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		if ( empty( $_POST['arte_front_submit'] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			$this->redirect_with_notice( 'erro=login_obrigatorio' );
		}

		$nonce = isset( $_POST['arte_front_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['arte_front_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::FORM_NONCE_ACTION ) ) {
			return;
		}

		$title     = sanitize_text_field( wp_unslash( $_POST['arte_title'] ?? '' ) );
		$requester = sanitize_text_field( wp_unslash( $_POST['arte_requester'] ?? '' ) );
		$location  = sanitize_text_field( wp_unslash( $_POST['arte_location'] ?? '' ) );
		$contact   = sanitize_text_field( wp_unslash( $_POST['arte_contact'] ?? '' ) );
		$details   = sanitize_textarea_field( wp_unslash( $_POST['arte_details'] ?? '' ) );
		$due_date  = sanitize_text_field( wp_unslash( $_POST['arte_due_date'] ?? '' ) );
		$priority  = sanitize_text_field( wp_unslash( $_POST['arte_priority'] ?? '' ) );

		if ( empty( $due_date ) ) {
			$due_date = $this->get_default_due_date_value();
		}

		$required = array( $title, $requester, $location, $contact, $details, $due_date, $priority );

		foreach ( $required as $field ) {
			if ( empty( $field ) ) {
				$this->redirect_with_notice( 'erro=campos_obrigatorios' );
			}
		}

		$normalized_due_date = $this->normalize_due_date( $due_date );
		if ( ! empty( $normalized_due_date ) && strtotime( $normalized_due_date ) < current_time( 'timestamp' ) ) {
			$this->redirect_with_notice( 'erro=data_no_passado' );
		}

		// Check file sizes for multi-upload or single-upload
		if ( ! empty( $_FILES['arte_attachments']['name'][0] ) ) {
			$files = $_FILES['arte_attachments'];
			$count = is_array( $files['name'] ) ? count( $files['name'] ) : 0;
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! empty( $files['name'][ $i ] ) && $files['size'][ $i ] > self::MAX_FILE_SIZE ) {
					$this->redirect_with_notice( 'erro=arquivo_muito_grande' );
				}
			}
		} elseif ( ! empty( $_FILES['arte_attachment']['name'] ) && $_FILES['arte_attachment']['size'] > self::MAX_FILE_SIZE ) {
			$this->redirect_with_notice( 'erro=arquivo_muito_grande' );
		}

		$author_id = get_current_user_id();

		if ( current_user_can( 'edit_others_posts' ) && ! empty( $_POST['arte_author'] ) ) {
			$selected_author = absint( $_POST['arte_author'] );
			if ( $selected_author > 0 && get_userdata( $selected_author ) ) {
				$author_id = $selected_author;
			}
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $details,
				'post_author'  => $author_id,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			$this->redirect_with_notice( 'erro=falha_ao_salvar' );
		}

		update_post_meta( $post_id, self::META_REQUESTER, $requester );
		update_post_meta( $post_id, self::META_LOCATION, $location );
		update_post_meta( $post_id, self::META_CONTACT, $contact );
		update_post_meta( $post_id, self::META_DETAILS, $details );
		update_post_meta( $post_id, self::META_DUE_DATE, $normalized_due_date );
		update_post_meta( $post_id, self::META_PRIORITY, $priority );

		$current_user_id = get_current_user_id();
		if ( $current_user_id ) {
			update_user_meta( $current_user_id, '_arte_user_contact', $contact );
			update_user_meta( $current_user_id, '_arte_user_location', $location );
		}

		$attachment_ids = array();

		// Handle multiple file upload
		if ( ! empty( $_FILES['arte_attachments']['name'][0] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';

			$files      = $_FILES['arte_attachments'];
			$file_count = is_array( $files['name'] ) ? count( $files['name'] ) : 0;

			for ( $i = 0; $i < $file_count; $i++ ) {
				if ( empty( $files['name'][ $i ] ) || $files['size'][ $i ] > self::MAX_FILE_SIZE ) {
					continue;
				}

				$file = array(
					'name'     => $files['name'][ $i ],
					'type'     => $files['type'][ $i ],
					'tmp_name' => $files['tmp_name'][ $i ],
					'error'    => $files['error'][ $i ],
					'size'     => $files['size'][ $i ],
				);

				$upload = wp_handle_upload( $file, array( 'test_form' => false ) );

				if ( ! empty( $upload['file'] ) && empty( $upload['error'] ) ) {
					$attachment_id = wp_insert_attachment(
						array(
							'post_mime_type' => $upload['type'],
							'post_parent'    => $post_id,
							'post_title'     => sanitize_file_name( $file['name'] ),
							'post_content'   => '',
							'post_status'    => 'inherit',
						),
						$upload['file']
					);

					if ( ! is_wp_error( $attachment_id ) ) {
						$attach_data = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
						wp_update_attachment_metadata( $attachment_id, $attach_data );
						$attachment_ids[] = $attachment_id;
					}
				}
			}
		} elseif ( ! empty( $_FILES['arte_attachment']['name'] ) ) {
			// Single file legacy fallback
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';

			$attachment_id = media_handle_upload( 'arte_attachment', $post_id );

			if ( ! is_wp_error( $attachment_id ) ) {
				$attachment_ids[] = $attachment_id;
			}
		}

		if ( ! empty( $attachment_ids ) ) {
			$attachment_ids = array_values( array_unique( array_map( 'intval', $attachment_ids ) ) );
			update_post_meta( $post_id, self::META_ATTACHMENT_IDS, $attachment_ids );
			update_post_meta( $post_id, self::META_ATTACHMENT_ID, $attachment_ids[0] );

			foreach ( $attachment_ids as $att_id ) {
				if ( wp_attachment_is_image( $att_id ) ) {
					set_post_thumbnail( $post_id, $att_id );
					break;
				}
			}
		}

		wp_set_object_terms( $post_id, self::STATUS_BACKLOG, self::STATUS_TAXONOMY, false );
		$this->log_activity( $post_id, 'criada', __( 'Demanda criada', 'sistema-arte' ) );
		$this->redirect_with_notice( 'sucesso=1' );
	}

	/**
	 * Get all attachment IDs for a demand (with legacy fallback).
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public function get_attachment_ids( $post_id ) {
		$ids = get_post_meta( $post_id, self::META_ATTACHMENT_IDS, true );
		if ( is_array( $ids ) && ! empty( $ids ) ) {
			return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		}

		$legacy_id = (int) get_post_meta( $post_id, self::META_ATTACHMENT_ID, true );
		return $legacy_id ? array( $legacy_id ) : array();
	}

	/**
	 * Handle edit submission for a pending demand.
	 *
	 * @return void
	 */
	public function maybe_handle_front_edit() {
		if ( 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		if ( empty( $_POST['arte_front_edit_submit'] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			$this->redirect_with_notice( 'erro=login_obrigatorio' );
		}

		$nonce = isset( $_POST['arte_edit_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['arte_edit_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::EDIT_NONCE_ACTION ) ) {
			return;
		}

		$post_id = isset( $_POST['arte_demand_id'] ) ? absint( $_POST['arte_demand_id'] ) : 0;
		if ( ! $post_id ) {
			$this->redirect_with_notice( 'erro=demanda_invalida' );
		}

		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			$this->redirect_with_notice( 'erro=demanda_invalida' );
		}

		// Permission check: author or edit_others_posts
		$current_user_id = get_current_user_id();
		$can_edit        = ( (int) $post->post_author === $current_user_id ) || current_user_can( 'edit_others_posts' );
		if ( ! $can_edit ) {
			$this->redirect_with_notice( 'erro=permissao_negada' );
		}

		// Status check: must be pending (not done, not archived)
		$terms          = wp_get_post_terms( $post_id, self::STATUS_TAXONOMY, array( 'fields' => 'slugs' ) );
		$current_status = ! empty( $terms ) ? $terms[0] : self::STATUS_BACKLOG;
		if ( in_array( $current_status, array( self::STATUS_DONE, self::STATUS_ARCHIVED ), true ) ) {
			$this->redirect_with_notice( 'erro=demanda_nao_editavel' );
		}

		$title     = sanitize_text_field( wp_unslash( $_POST['arte_title'] ?? '' ) );
		$requester = sanitize_text_field( wp_unslash( $_POST['arte_requester'] ?? '' ) );
		$location  = sanitize_text_field( wp_unslash( $_POST['arte_location'] ?? '' ) );
		$contact   = sanitize_text_field( wp_unslash( $_POST['arte_contact'] ?? '' ) );
		$details   = sanitize_textarea_field( wp_unslash( $_POST['arte_details'] ?? '' ) );
		$due_date  = sanitize_text_field( wp_unslash( $_POST['arte_due_date'] ?? '' ) );
		$priority  = sanitize_text_field( wp_unslash( $_POST['arte_priority'] ?? '' ) );

		$required = array( $title, $requester, $location, $contact, $details, $due_date, $priority );
		foreach ( $required as $field ) {
			if ( empty( $field ) ) {
				$this->redirect_with_notice( 'erro=campos_obrigatorios' );
			}
		}

		$normalized_due_date = $this->normalize_due_date( $due_date );

		// Check new attachments size
		$has_new_attachments = ! empty( $_FILES['arte_edit_attachments']['name'][0] );
		if ( $has_new_attachments ) {
			$files = $_FILES['arte_edit_attachments'];
			$count = is_array( $files['name'] ) ? count( $files['name'] ) : 0;
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! empty( $files['name'][ $i ] ) && $files['size'][ $i ] > self::MAX_FILE_SIZE ) {
					$this->redirect_with_notice( 'erro=arquivo_muito_grande' );
				}
			}
		}

		$post_args = array(
			'ID'           => $post_id,
			'post_title'   => $title,
			'post_content' => $details,
		);

		if ( current_user_can( 'edit_others_posts' ) && ! empty( $_POST['arte_author'] ) ) {
			$selected_author = absint( $_POST['arte_author'] );
			if ( $selected_author > 0 && get_userdata( $selected_author ) ) {
				$post_args['post_author'] = $selected_author;
			}
		}

		wp_update_post( $post_args );

		update_post_meta( $post_id, self::META_REQUESTER, $requester );
		update_post_meta( $post_id, self::META_LOCATION, $location );
		update_post_meta( $post_id, self::META_CONTACT, $contact );
		update_post_meta( $post_id, self::META_DETAILS, $details );
		update_post_meta( $post_id, self::META_DUE_DATE, $normalized_due_date );
		update_post_meta( $post_id, self::META_PRIORITY, $priority );

		$edit_user_id = get_current_user_id();
		if ( $edit_user_id ) {
			update_user_meta( $edit_user_id, '_arte_user_contact', $contact );
			update_user_meta( $edit_user_id, '_arte_user_location', $location );
		}

		// Process attachment deletions
		$current_attachments = $this->get_attachment_ids( $post_id );
		if ( ! empty( $_POST['arte_delete_attachments'] ) && is_array( $_POST['arte_delete_attachments'] ) ) {
			$to_delete = array_map( 'absint', $_POST['arte_delete_attachments'] );
			foreach ( $to_delete as $del_id ) {
				if ( in_array( $del_id, $current_attachments, true ) ) {
					wp_delete_attachment( $del_id, true );
					$current_attachments = array_diff( $current_attachments, array( $del_id ) );
				}
			}
		}

		// Process new attachments
		if ( $has_new_attachments ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';

			$files = $_FILES['arte_edit_attachments'];
			$count = is_array( $files['name'] ) ? count( $files['name'] ) : 0;

			for ( $i = 0; $i < $count; $i++ ) {
				if ( empty( $files['name'][ $i ] ) || $files['size'][ $i ] > self::MAX_FILE_SIZE ) {
					continue;
				}

				$file = array(
					'name'     => $files['name'][ $i ],
					'type'     => $files['type'][ $i ],
					'tmp_name' => $files['tmp_name'][ $i ],
					'error'    => $files['error'][ $i ],
					'size'     => $files['size'][ $i ],
				);

				$upload = wp_handle_upload( $file, array( 'test_form' => false ) );

				if ( ! empty( $upload['file'] ) && empty( $upload['error'] ) ) {
					$att_id = wp_insert_attachment(
						array(
							'post_mime_type' => $upload['type'],
							'post_parent'    => $post_id,
							'post_title'     => sanitize_file_name( $file['name'] ),
							'post_content'   => '',
							'post_status'    => 'inherit',
						),
						$upload['file']
					);

					if ( ! is_wp_error( $att_id ) ) {
						$attach_data = wp_generate_attachment_metadata( $att_id, $upload['file'] );
						wp_update_attachment_metadata( $att_id, $attach_data );
						$current_attachments[] = $att_id;
					}
				}
			}
		}

		$current_attachments = array_values( array_unique( array_filter( array_map( 'intval', $current_attachments ) ) ) );
		update_post_meta( $post_id, self::META_ATTACHMENT_IDS, $current_attachments );

		if ( ! empty( $current_attachments ) ) {
			update_post_meta( $post_id, self::META_ATTACHMENT_ID, $current_attachments[0] );

			foreach ( $current_attachments as $att_id ) {
				if ( wp_attachment_is_image( $att_id ) ) {
					set_post_thumbnail( $post_id, $att_id );
					break;
				}
			}
		} else {
			delete_post_meta( $post_id, self::META_ATTACHMENT_ID );
			delete_post_thumbnail( $post_id );
		}

		$current_user = wp_get_current_user();
		$user_name    = $current_user->display_name ? $current_user->display_name : $current_user->user_login;
		$this->log_activity( $post_id, 'editada', sprintf( __( 'Demanda editada por %s', 'sistema-arte' ), $user_name ) );

		$this->redirect_with_notice( 'sucesso=demanda_editada' );
	}

	/**
	 * Handle client approval or revision requests from the tracking page.
	 *
	 * @return void
	 */
	public function maybe_handle_approval_action() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['arte_action'] ?? '' ) );
		if ( ! in_array( $action, array( 'approve_art', 'request_revision' ), true ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			$this->redirect_with_notice( 'login_obrigatorio' );
		}

		$demand_id = absint( $_POST['demand_id'] ?? 0 );
		if ( ! $demand_id || get_post_type( $demand_id ) !== self::POST_TYPE ) {
			$this->redirect_with_notice( 'demanda_invalida' );
		}

		$current_user_id = get_current_user_id();
		$post            = get_post( $demand_id );
		if ( (int) $post->post_author !== $current_user_id && ! current_user_can( 'edit_others_posts' ) ) {
			$this->redirect_with_notice( 'permissao_negada' );
		}

		check_admin_referer( 'arte_approve_nonce_' . $demand_id, 'arte_nonce' );

		$user      = wp_get_current_user();
		$user_name = $user->display_name ? $user->display_name : $user->user_login;

		if ( 'approve_art' === $action ) {
			update_post_meta( $demand_id, '_arte_approval_status', 'approved' );
			$this->log_activity( $demand_id, 'arte_aprovada', sprintf( __( 'Arte aprovada pelo solicitante (%s)', 'sistema-arte' ), $user_name ) );
			$this->redirect_with_notice( 'sucesso=arte_aprovada' );
		} elseif ( 'request_revision' === $action ) {
			$notes = sanitize_textarea_field( wp_unslash( $_POST['revision_notes'] ?? '' ) );
			update_post_meta( $demand_id, '_arte_approval_status', 'revision_requested' );
			update_post_meta( $demand_id, '_arte_revision_notes', $notes );
			wp_set_object_terms( $demand_id, self::STATUS_DOING, self::STATUS_TAXONOMY, false );
			$this->log_activity( $demand_id, 'revisao_solicitada', sprintf( __( 'Ajuste solicitado por %s: "%s"', 'sistema-arte' ), $user_name, wp_trim_words( $notes, 20 ) ) );
			$this->redirect_with_notice( 'sucesso=revisao_solicitada' );
		}
	}

	/**
	 * Render public shortcode.
	 *
	 * @return string
	 */
	public function render_shortcode() {
		if ( ! is_user_logged_in() ) {
			return $this->render_login_required_notice();
		}

		wp_enqueue_style( 'sistema-arte-public' );
		wp_enqueue_script( 'sistema-arte-public' );

		$requester_value = $this->get_default_requester_name();
		$current_user_id = get_current_user_id();
		$saved_contact   = $current_user_id ? (string) get_user_meta( $current_user_id, '_arte_user_contact', true ) : '';
		$saved_location  = $current_user_id ? (string) get_user_meta( $current_user_id, '_arte_user_location', true ) : '';

		ob_start();
		?>
		<div class="arte-shell">
			<div class="arte-hero">
				<div class="arte-hero__icon">
					<?php echo $this->get_icon( 'palette' ); ?>
				</div>
				<div class="arte-hero__copy">
					<h2><?php esc_html_e( 'Sistema de Demandas de Arte', 'sistema-arte' ); ?></h2>
					<p><?php esc_html_e( 'Solicite materiais gráficos, artes digitais e acompanhe o andamento das suas solicitações.', 'sistema-arte' ); ?></p>
				</div>
				<div class="arte-hero__graphic" aria-hidden="true">
					<?php echo $this->get_icon( 'paintbrush' ); ?>
				</div>
			</div>

			<?php $this->render_form_notice(); ?>

			<div class="arte-grid">
				<!-- Formulário de Cadastro -->
				<section class="arte-card">
					<div class="arte-card__header">
						<h3 class="arte-card__title">
							<?php echo $this->get_icon( 'pen' ); ?>
							<?php esc_html_e( 'Cadastrar Nova Demanda', 'sistema-arte' ); ?>
						</h3>
					</div>
					<div class="arte-card__body">
						<form method="post" enctype="multipart/form-data" class="arte-form">
							<?php wp_nonce_field( self::FORM_NONCE_ACTION, 'arte_front_nonce' ); ?>

							<!-- Seção 1: Dados do Solicitante -->
							<div class="arte-section">
								<div class="arte-section__heading">
									<span class="arte-section__icon"><?php echo $this->get_icon( 'user' ); ?></span>
									<div class="arte-section__title">
										<h3><?php esc_html_e( '1. Dados do Solicitante', 'sistema-arte' ); ?></h3>
									</div>
								</div>

								<div class="arte-form-grid arte-form-grid--two">
									<div class="arte-field">
										<label for="arte_requester"><?php esc_html_e( 'Seu nome completo', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<input type="text" id="arte_requester" name="arte_requester" value="<?php echo esc_attr( $requester_value ); ?>" placeholder="<?php esc_attr_e( 'Digite seu nome completo', 'sistema-arte' ); ?>" required>
									</div>

									<div class="arte-field">
										<label for="arte_location"><?php esc_html_e( 'Local / Secretaria', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<select id="arte_location" name="arte_location" required>
											<option value=""><?php esc_html_e( 'Selecione seu local...', 'sistema-arte' ); ?></option>
											<?php foreach ( $this->get_locations() as $location ) : ?>
												<option value="<?php echo esc_attr( $location ); ?>" <?php selected( $saved_location, $location ); ?>><?php echo esc_html( $location ); ?></option>
											<?php endforeach; ?>
										</select>
									</div>
								</div>

								<div class="arte-form-grid arte-form-grid--two" style="margin-top: 16px;">
									<div class="arte-field">
										<label for="arte_contact"><?php esc_html_e( 'Telefone / WhatsApp', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<input type="text" id="arte_contact" name="arte_contact" class="arte-phone-input" value="<?php echo esc_attr( $saved_contact ); ?>" placeholder="(00) 00000-0000" inputmode="numeric" maxlength="15" required>
									</div>

									<?php if ( current_user_can( 'edit_others_posts' ) ) : ?>
										<div class="arte-field">
											<label for="arte_author"><?php esc_html_e( 'Atribuir a (autor)', 'sistema-arte' ); ?></label>
											<?php
											wp_dropdown_users(
												array(
													'name'             => 'arte_author',
													'id'               => 'arte_author',
													'show_option_none' => __( 'Selecionar autor...', 'sistema-arte' ),
													'option_none_value' => '',
													'orderby'          => 'display_name',
													'order'            => 'ASC',
												)
											);
											?>
											<small class="arte-help-text"><?php esc_html_e( 'Atribua esta demanda a um usuário específico.', 'sistema-arte' ); ?></small>
										</div>
									<?php endif; ?>
								</div>
							</div>

							<!-- Seção 2: Detalhes da Solicitação -->
							<div class="arte-section">
								<div class="arte-section__heading">
									<span class="arte-section__icon"><?php echo $this->get_icon( 'pen' ); ?></span>
									<div class="arte-section__title">
										<h3><?php esc_html_e( '2. Detalhes da Solicitação', 'sistema-arte' ); ?></h3>
									</div>
								</div>

								<div class="arte-form-grid arte-form-grid--one">
									<div class="arte-field">
										<label for="arte_title"><?php esc_html_e( 'Título da Arte', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<input type="text" id="arte_title" name="arte_title" placeholder="<?php esc_attr_e( 'Ex.: Banner Campanha de Vacinação', 'sistema-arte' ); ?>" required>
									</div>

									<div class="arte-field">
										<label for="arte_details"><?php esc_html_e( 'Descrição / Detalhes da Arte', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<textarea id="arte_details" name="arte_details" rows="5" placeholder="<?php esc_attr_e( 'Descreva o objetivo, textos, medidas/formato, público-alvo e instruções específicas...', 'sistema-arte' ); ?>" required maxlength="<?php echo esc_attr( self::MAX_DETAILS_LENGTH ); ?>" data-counter-id="arte-details-counter"></textarea>
										<div class="arte-field-footer">
											<small class="arte-help-text"><?php esc_html_e( 'Quanto mais detalhada a descrição, melhor a arte atenderá suas necessidades.', 'sistema-arte' ); ?></small>
											<small class="arte-char-counter"><span id="arte-details-counter">0</span>/<?php echo esc_html( self::MAX_DETAILS_LENGTH ); ?></small>
										</div>
									</div>
								</div>

								<div class="arte-form-grid arte-form-grid--two" style="margin-top: 16px;">
									<div class="arte-field">
										<label for="arte_due_date"><?php esc_html_e( 'Data de Entrega Desejada', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<input type="datetime-local" id="arte_due_date" name="arte_due_date" value="<?php echo esc_attr( $this->get_default_due_date_value() ); ?>" min="<?php echo esc_attr( current_time( 'Y-m-d\TH:i' ) ); ?>" required>
										<div class="arte-date-pills" role="group" aria-label="<?php esc_attr_e( 'Atalhos rápidos de prazo', 'sistema-arte' ); ?>">
											<button type="button" class="arte-date-pill" data-days="3">+3 dias</button>
											<button type="button" class="arte-date-pill is-active" data-days="7">+7 dias (Padrão)</button>
											<button type="button" class="arte-date-pill" data-days="15">+15 dias</button>
											<button type="button" class="arte-date-pill" data-action="next-monday">Próxima Seg</button>
										</div>
									</div>

									<div class="arte-field">
										<label for="arte_priority"><?php esc_html_e( 'Prioridade', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
										<select id="arte_priority" name="arte_priority" required>
											<option value="baixa"><?php esc_html_e( 'Baixa', 'sistema-arte' ); ?></option>
											<option value="media" selected><?php esc_html_e( 'Média', 'sistema-arte' ); ?></option>
											<option value="alta"><?php esc_html_e( 'Alta', 'sistema-arte' ); ?></option>
										</select>
									</div>
								</div>
							</div>

							<!-- Seção 3: Anexar Arquivos -->
							<div class="arte-section">
								<div class="arte-section__heading">
									<span class="arte-section__icon"><?php echo $this->get_icon( 'paperclip' ); ?></span>
									<div class="arte-section__title">
										<h3><?php esc_html_e( '3. Anexar Arquivos (Opcional)', 'sistema-arte' ); ?></h3>
									</div>
								</div>

								<div class="arte-upload-container">
									<label class="arte-upload-box" for="arte_attachments">
										<input type="file" id="arte_attachments" name="arte_attachments[]" multiple accept=".pdf,.xls,.xlsx,.csv,.txt,.png,.jpg,.jpeg,.gif,.webp,.doc,.docx,.ppt,.pptx,.zip,.rar">
										<div class="arte-upload__content">
											<div class="arte-upload__icon"><?php echo $this->get_icon( 'upload' ); ?></div>
											<div class="arte-upload__text">
												<strong><?php esc_html_e( 'Clique para selecionar ou arraste um ou mais arquivos aqui', 'sistema-arte' ); ?></strong>
												<span><?php esc_html_e( 'Formatos: PDF, XLS, CSV, TXT, PNG, JPG, GIF, WEBP, DOC, PPT, ZIP, RAR', 'sistema-arte' ); ?></span>
												<span><?php esc_html_e( 'Tamanho máximo: 10MB por arquivo', 'sistema-arte' ); ?></span>
											</div>
										</div>
									</label>
									<div class="arte-upload__file-list"></div>
								</div>
							</div>

							<!-- Bloco Informativo de Observações -->
							<div class="arte-note">
								<div class="arte-note__icon"><?php echo $this->get_icon( 'info' ); ?></div>
								<div class="arte-note__content">
									<h4 class="arte-note__title"><?php esc_html_e( 'Observações importantes', 'sistema-arte' ); ?></h4>
									<ul class="arte-note__list">
										<li><?php esc_html_e( 'As solicitações entram na fila de produção com status "Demanda".', 'sistema-arte' ); ?></li>
										<li><?php esc_html_e( 'Você pode editar suas solicitações na lista ao lado enquanto estiverem pendentes.', 'sistema-arte' ); ?></li>
										<li><?php esc_html_e( 'Você pode acompanhar todo o progresso na página "Acompanhar Demandas".', 'sistema-arte' ); ?></li>
									</ul>
								</div>
							</div>

							<!-- Ações -->
							<div class="arte-actions">
								<button type="reset" class="arte-button arte-button--ghost"><?php esc_html_e( 'Limpar', 'sistema-arte' ); ?></button>
								<button type="submit" name="arte_front_submit" value="1" class="arte-button arte-button--primary">
									<?php echo $this->get_icon( 'send' ); ?>
									<?php esc_html_e( 'Enviar Solicitação', 'sistema-arte' ); ?>
								</button>
							</div>
						</form>
					</div>
				</section>

				<!-- Card de Demandas Pendentes -->
				<section class="arte-card arte-card--pending">
					<div class="arte-card__header">
						<h3 class="arte-card__title">
							<?php echo $this->get_icon( 'clock' ); ?>
							<?php esc_html_e( 'Demandas Pendentes', 'sistema-arte' ); ?>
						</h3>
					</div>
					<div class="arte-card__body arte-card__body--flush">
						<?php $this->render_pending_table(); ?>
					</div>
				</section>
			</div>

			<!-- Modal de Edição -->
			<?php $this->render_edit_modal(); ?>

			<!-- Modal de Visualização Rápida (Quick View) -->
			<?php $this->render_quick_view_modal(); ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Render edit modal for pending demands.
	 *
	 * @return void
	 */
	private function render_edit_modal() {
		?>
		<div class="arte-modal-overlay" id="arte-edit-modal" aria-hidden="true" role="dialog">
			<div class="arte-modal-card">
				<div class="arte-modal__header">
					<h3>
						<?php echo $this->get_icon( 'edit' ); ?>
						<?php esc_html_e( 'Editar Demanda', 'sistema-arte' ); ?>
						<span class="arte-id-badge" id="arte-edit-sequence-badge">#</span>
					</h3>
					<button type="button" class="arte-modal__close" title="<?php esc_attr_e( 'Fechar', 'sistema-arte' ); ?>">&times;</button>
				</div>
				<div class="arte-modal__body">
					<form method="post" enctype="multipart/form-data" class="arte-form">
						<?php wp_nonce_field( self::EDIT_NONCE_ACTION, 'arte_edit_nonce' ); ?>
						<input type="hidden" name="arte_demand_id" id="arte-edit-demand-id" value="">

						<div class="arte-form-grid arte-form-grid--one">
							<div class="arte-field">
								<label for="arte-edit-title"><?php esc_html_e( 'Título da Arte', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<input type="text" id="arte-edit-title" name="arte_title" required>
							</div>
						</div>

						<div class="arte-form-grid arte-form-grid--two" style="margin-top: 14px;">
							<div class="arte-field">
								<label for="arte-edit-requester"><?php esc_html_e( 'Seu nome completo', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<input type="text" id="arte-edit-requester" name="arte_requester" required>
							</div>
							<div class="arte-field">
								<label for="arte-edit-location"><?php esc_html_e( 'Local / Secretaria', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<select id="arte-edit-location" name="arte_location" required>
									<option value=""><?php esc_html_e( 'Selecione...', 'sistema-arte' ); ?></option>
									<?php foreach ( $this->get_locations() as $location ) : ?>
										<option value="<?php echo esc_attr( $location ); ?>"><?php echo esc_html( $location ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>

						<?php if ( current_user_can( 'edit_others_posts' ) ) : ?>
							<div class="arte-form-grid arte-form-grid--one" style="margin-top: 14px;">
								<div class="arte-field">
									<label for="arte-edit-author"><?php esc_html_e( 'Atribuir a (autor)', 'sistema-arte' ); ?></label>
									<?php
									wp_dropdown_users(
										array(
											'name'             => 'arte_author',
											'id'               => 'arte-edit-author',
											'show_option_none' => __( 'Selecionar autor...', 'sistema-arte' ),
											'option_none_value' => '',
											'orderby'          => 'display_name',
											'order'            => 'ASC',
										)
									);
									?>
								</div>
							</div>
						<?php endif; ?>

						<div class="arte-form-grid arte-form-grid--one" style="margin-top: 14px;">
							<div class="arte-field">
								<label for="arte-edit-contact"><?php esc_html_e( 'Telefone / WhatsApp', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<input type="text" id="arte-edit-contact" name="arte_contact" class="arte-phone-input" placeholder="(00) 00000-0000" maxlength="15" required>
							</div>
						</div>

						<div class="arte-form-grid arte-form-grid--one" style="margin-top: 14px;">
							<div class="arte-field">
								<label for="arte-edit-details"><?php esc_html_e( 'Detalhes da Solicitação', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<textarea id="arte-edit-details" name="arte_details" rows="5" required maxlength="<?php echo esc_attr( self::MAX_DETAILS_LENGTH ); ?>" data-counter-id="arte-edit-details-counter"></textarea>
								<div class="arte-field-footer">
									<small class="arte-char-counter"><span id="arte-edit-details-counter">0</span>/<?php echo esc_html( self::MAX_DETAILS_LENGTH ); ?></small>
								</div>
							</div>
						</div>

						<div class="arte-form-grid arte-form-grid--two" style="margin-top: 14px;">
							<div class="arte-field">
								<label for="arte-edit-due-date"><?php esc_html_e( 'Data de Entrega Desejada', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<input type="datetime-local" id="arte-edit-due-date" name="arte_due_date" required>
								<div class="arte-date-pills" data-target="arte-edit-due-date" role="group" aria-label="<?php esc_attr_e( 'Atalhos rápidos de prazo', 'sistema-arte' ); ?>">
									<button type="button" class="arte-date-pill" data-days="3">+3d</button>
									<button type="button" class="arte-date-pill" data-days="7">+7d</button>
									<button type="button" class="arte-date-pill" data-days="15">+15d</button>
									<button type="button" class="arte-date-pill" data-action="next-monday">Próx. Seg</button>
								</div>
							</div>
							<div class="arte-field">
								<label for="arte-edit-priority"><?php esc_html_e( 'Prioridade', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<select id="arte-edit-priority" name="arte_priority" required>
									<option value="baixa"><?php esc_html_e( 'Baixa', 'sistema-arte' ); ?></option>
									<option value="media"><?php esc_html_e( 'Média', 'sistema-arte' ); ?></option>
									<option value="alta"><?php esc_html_e( 'Alta', 'sistema-arte' ); ?></option>
								</select>
							</div>
						</div>

						<div class="arte-section" style="margin-top: 20px; padding-top: 16px;">
							<div class="arte-section__heading">
								<span class="arte-section__icon"><?php echo $this->get_icon( 'paperclip' ); ?></span>
								<div class="arte-section__title">
									<h3><?php esc_html_e( 'Gerenciar Anexos', 'sistema-arte' ); ?></h3>
								</div>
							</div>

							<div id="arte-existing-attachments-container"></div>

							<div class="arte-upload-container" id="arte-edit-upload-container" style="margin-top: 12px;">
								<label class="arte-upload-box">
									<input type="file" name="arte_edit_attachments[]" multiple accept=".pdf,.xls,.xlsx,.csv,.txt,.png,.jpg,.jpeg,.gif,.webp,.doc,.docx,.ppt,.pptx,.zip,.rar">
									<div class="arte-upload__content">
										<div class="arte-upload__icon"><?php echo $this->get_icon( 'upload' ); ?></div>
										<div class="arte-upload__text">
											<strong><?php esc_html_e( 'Adicionar novos arquivos à demanda', 'sistema-arte' ); ?></strong>
											<span><?php esc_html_e( 'Clique ou arraste novos arquivos aqui.', 'sistema-arte' ); ?></span>
										</div>
									</div>
								</label>
								<div class="arte-upload__file-list"></div>
							</div>
						</div>

						<div class="arte-actions">
							<button type="button" class="arte-button arte-button--ghost" data-arte-modal-close><?php esc_html_e( 'Cancelar', 'sistema-arte' ); ?></button>
							<button type="submit" name="arte_front_edit_submit" value="1" class="arte-button arte-button--primary">
								<?php echo $this->get_icon( 'check' ); ?>
								<?php esc_html_e( 'Salvar Alterações', 'sistema-arte' ); ?>
							</button>
						</div>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render quick view modal for demand details.
	 *
	 * @return void
	 */
	private function render_quick_view_modal() {
		?>
		<div class="arte-modal-overlay" id="arte-view-modal" aria-hidden="true" role="dialog">
			<div class="arte-modal-card">
				<div class="arte-modal__header">
					<h3>
						<i class="fa-solid fa-circle-info"></i>
						<?php esc_html_e( 'Detalhes da Demanda', 'sistema-arte' ); ?>
						<span class="arte-id-badge" id="arte-view-sequence-badge">#</span>
					</h3>
					<button type="button" class="arte-modal__close" title="<?php esc_attr_e( 'Fechar', 'sistema-arte' ); ?>">&times;</button>
				</div>
				<div class="arte-modal__body">
					<div class="arte-view-details">
						<div class="arte-view-header-meta">
							<h2 id="arte-view-title" class="arte-view-title"></h2>
							<div class="arte-view-badges">
								<span id="arte-view-priority-badge" class="arte-priority"></span>
							</div>
						</div>

						<div class="arte-view-grid">
							<div class="arte-view-item">
								<span class="arte-view-label"><i class="fa-solid fa-user"></i> <?php esc_html_e( 'Solicitante', 'sistema-arte' ); ?></span>
								<strong id="arte-view-requester"></strong>
							</div>
							<div class="arte-view-item">
								<span class="arte-view-label"><i class="fa-solid fa-building"></i> <?php esc_html_e( 'Local / Secretaria', 'sistema-arte' ); ?></span>
								<strong id="arte-view-location"></strong>
							</div>
							<div class="arte-view-item">
								<span class="arte-view-label"><i class="fa-solid fa-phone"></i> <?php esc_html_e( 'Telefone / WhatsApp', 'sistema-arte' ); ?></span>
								<strong id="arte-view-contact"></strong>
							</div>
							<div class="arte-view-item">
								<span class="arte-view-label"><i class="fa-solid fa-calendar"></i> <?php esc_html_e( 'Data de Entrega', 'sistema-arte' ); ?></span>
								<strong id="arte-view-due-date"></strong>
							</div>
						</div>

						<div class="arte-view-section">
							<span class="arte-view-label"><i class="fa-solid fa-align-left"></i> <?php esc_html_e( 'Descrição da Solicitação', 'sistema-arte' ); ?></span>
							<div id="arte-view-description" class="arte-view-text-box"></div>
						</div>

						<div class="arte-view-section" id="arte-view-attachments-section">
							<span class="arte-view-label"><i class="fa-solid fa-paperclip"></i> <?php esc_html_e( 'Anexos da Solicitação', 'sistema-arte' ); ?></span>
							<div id="arte-view-attachments" class="arte-existing-attachments"></div>
						</div>
					</div>
				</div>
				<div class="arte-modal__footer" style="padding: 16px 24px; border-top: 1px solid var(--arte-cinza); display: flex; justify-content: flex-end;">
					<button type="button" class="arte-button arte-button--ghost" data-arte-modal-close><?php esc_html_e( 'Fechar', 'sistema-arte' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render tracking shortcode for the logged-in requester.
	 *
	 * @return string
	 */
	public function render_tracking_shortcode() {
		if ( ! is_user_logged_in() ) {
			return $this->render_login_required_notice();
		}

		wp_enqueue_style( 'sistema-arte-public' );

		$paged = isset( $_GET['arte_paged'] ) ? absint( $_GET['arte_paged'] ) : 1;
		if ( $paged < 1 ) {
			$paged = 1;
		}

		$search = isset( $_GET['arte_search'] ) ? sanitize_text_field( wp_unslash( $_GET['arte_search'] ) ) : '';
		$status_filter = isset( $_GET['arte_filter_status'] ) ? sanitize_text_field( wp_unslash( $_GET['arte_filter_status'] ) ) : '';

		$query_args = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => self::TRACKING_PER_PAGE,
			'paged'          => $paged,
			'author'         => get_current_user_id(),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		if ( ! empty( $search ) ) {
			$query_args['s'] = $search;
		}

		if ( ! empty( $status_filter ) ) {
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => self::STATUS_TAXONOMY,
					'field'    => 'slug',
					'terms'    => $status_filter,
				),
			);
		}

		$query = new WP_Query( $query_args );

		ob_start();
		?>
		<div class="arte-shell">
			<div class="arte-hero">
				<div class="arte-hero__icon">
					<?php echo $this->get_icon( 'palette' ); ?>
				</div>
				<div class="arte-hero__copy">
					<h2><?php esc_html_e( 'Acompanhar Minhas Demandas', 'sistema-arte' ); ?></h2>
					<p><?php esc_html_e( 'Consulte o status das suas solicitações de arte e baixe os arquivos prontos.', 'sistema-arte' ); ?></p>
				</div>
				<div class="arte-hero__graphic" aria-hidden="true">
					<?php echo $this->get_icon( 'paintbrush' ); ?>
				</div>
			</div>

			<div class="arte-card arte-tracking-card">
				<div class="arte-card__body">
					<form method="get" class="arte-search-form">
						<div class="arte-search-row">
							<input type="text" name="arte_search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Buscar por título ou ID...', 'sistema-arte' ); ?>" class="arte-search-input">
							<select name="arte_filter_status" class="arte-filter-select">
								<option value=""><?php esc_html_e( 'Todos os status', 'sistema-arte' ); ?></option>
								<option value="demanda" <?php selected( $status_filter, 'demanda' ); ?>><?php esc_html_e( 'Demanda', 'sistema-arte' ); ?></option>
								<option value="fazer" <?php selected( $status_filter, 'fazer' ); ?>><?php esc_html_e( 'Fazer', 'sistema-arte' ); ?></option>
								<option value="fazendo" <?php selected( $status_filter, 'fazendo' ); ?>><?php esc_html_e( 'Fazendo', 'sistema-arte' ); ?></option>
								<option value="feito" <?php selected( $status_filter, 'feito' ); ?>><?php esc_html_e( 'Feito', 'sistema-arte' ); ?></option>
								<option value="arquivada" <?php selected( $status_filter, 'arquivada' ); ?>><?php esc_html_e( 'Arquivada', 'sistema-arte' ); ?></option>
							</select>
							<button type="submit" class="arte-button arte-button--primary arte-button--sm">
								<?php echo $this->get_icon( 'search' ); ?> <?php esc_html_e( 'Buscar', 'sistema-arte' ); ?>
							</button>
						</div>
					</form>

					<?php if ( ! $query->have_posts() ) : ?>
						<p class="arte-empty-state"><i class="fa-solid fa-folder-open"></i><?php esc_html_e( 'Você ainda não possui demandas cadastradas.', 'sistema-arte' ); ?></p>
					<?php else : ?>
						<div class="arte-table-responsive">
							<table class="arte-pending-table arte-tracking-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'ID', 'sistema-arte' ); ?></th>
										<th><?php esc_html_e( 'Título', 'sistema-arte' ); ?></th>
										<th><?php esc_html_e( 'Status', 'sistema-arte' ); ?></th>
										<th><?php esc_html_e( 'Entrega', 'sistema-arte' ); ?></th>
										<th><?php esc_html_e( 'Arte Pronta', 'sistema-arte' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php while ( $query->have_posts() ) : ?>
										<?php
										$query->the_post();
										$post_id       = get_the_ID();
										$sequence      = get_post_meta( $post_id, self::META_SEQUENCE, true );
										$due_date      = get_post_meta( $post_id, self::META_DUE_DATE, true );
										$final_art_ids = $this->get_final_art_ids( $post_id );
										?>
										<?php
										$status_slug = $this->get_status_slug( $post_id );
										$step_index  = 1;
										if ( 'demanda' === $status_slug ) {
											$step_index = 1;
										} elseif ( 'fazer' === $status_slug ) {
											$step_index = 2;
										} elseif ( 'fazendo' === $status_slug ) {
											$step_index = 3;
										} elseif ( 'feito' === $status_slug ) {
											$step_index = 4;
										}
										$step_labels = array(
											1 => __( '1/4 Demanda', 'sistema-arte' ),
											2 => __( '2/4 A Fazer', 'sistema-arte' ),
											3 => __( '3/4 Em Produção', 'sistema-arte' ),
											4 => __( '4/4 Concluído', 'sistema-arte' ),
										);
										$approval_status = get_post_meta( $post_id, '_arte_approval_status', true );
										?>
										<tr>
											<td><span class="arte-id-badge"><?php echo esc_html( $sequence ); ?></span></td>
											<td><strong><?php echo esc_html( get_the_title() ); ?></strong></td>
											<td>
												<span class="arte-status-pill arte-status-<?php echo esc_attr( $status_slug ); ?>"><?php echo esc_html( $this->get_status_label( $post_id ) ); ?></span>
												<div class="arte-mini-stepper" title="<?php echo esc_attr( $step_labels[ $step_index ] ?? '' ); ?>">
													<span class="arte-step-dot <?php echo $step_index >= 1 ? 'is-done' : ''; ?>"></span>
													<span class="arte-step-line <?php echo $step_index >= 2 ? 'is-done' : ''; ?>"></span>
													<span class="arte-step-dot <?php echo $step_index >= 2 ? 'is-done' : ''; ?>"></span>
													<span class="arte-step-line <?php echo $step_index >= 3 ? 'is-done' : ''; ?>"></span>
													<span class="arte-step-dot <?php echo $step_index >= 3 ? 'is-done' : ''; ?>"></span>
													<span class="arte-step-line <?php echo $step_index >= 4 ? 'is-done' : ''; ?>"></span>
													<span class="arte-step-dot <?php echo $step_index >= 4 ? 'is-done' : ''; ?>"></span>
												</div>
											</td>
											<td><?php echo esc_html( $this->format_due_date( $due_date ) ); ?></td>
											<td class="arte-final-art-cell">
												<?php if ( ! empty( $final_art_ids ) ) : ?>
													<div class="arte-art-downloads">
														<?php foreach ( $final_art_ids as $art_id ) : ?>
															<?php
															$art_url      = wp_get_attachment_url( $art_id );
															$art_file     = get_attached_file( $art_id );
															$art_filename = $art_file ? basename( $art_file ) : basename( $art_url );
															?>
															<a href="<?php echo esc_url( $art_url ); ?>" target="_blank" rel="noopener noreferrer" class="arte-btn-visualizar"><?php echo $this->get_icon( 'eye' ); ?> <?php esc_html_e( 'Visualizar', 'sistema-arte' ); ?></a>
															<a href="<?php echo esc_url( $art_url ); ?>" download="<?php echo esc_attr( $art_filename ); ?>" class="arte-btn-baixar"><?php echo $this->get_icon( 'download' ); ?> <?php esc_html_e( 'Baixar', 'sistema-arte' ); ?></a>
														<?php endforeach; ?>
													</div>
													<?php if ( 'approved' === $approval_status ) : ?>
														<span class="arte-approved-badge"><i class="fa-solid fa-circle-check"></i> <?php esc_html_e( 'Arte Aprovada', 'sistema-arte' ); ?></span>
													<?php else : ?>
														<div class="arte-approval-actions">
															<form method="post" style="display:inline-block;">
																<?php wp_nonce_field( 'arte_approve_nonce_' . $post_id, 'arte_nonce' ); ?>
																<input type="hidden" name="arte_action" value="approve_art">
																<input type="hidden" name="demand_id" value="<?php echo esc_attr( $post_id ); ?>">
																<button type="submit" class="arte-btn-approve" title="<?php esc_attr_e( 'Aprovar esta arte', 'sistema-arte' ); ?>">
																	<i class="fa-solid fa-check"></i> <?php esc_html_e( 'Aprovar', 'sistema-arte' ); ?>
																</button>
															</form>
															<button type="button" class="arte-btn-revision" data-demand-id="<?php echo esc_attr( $post_id ); ?>" data-sequence="<?php echo esc_attr( $sequence ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'arte_approve_nonce_' . $post_id ) ); ?>" title="<?php esc_attr_e( 'Solicitar Ajuste ou Revisão', 'sistema-arte' ); ?>">
																<i class="fa-solid fa-rotate-left"></i> <?php esc_html_e( 'Pedir Ajuste', 'sistema-arte' ); ?>
															</button>
														</div>
													<?php endif; ?>
												<?php else : ?>
													<span class="arte-muted-text"><?php esc_html_e( 'Aguardando', 'sistema-arte' ); ?></span>
												<?php endif; ?>
											</td>
										</tr>
									<?php endwhile; ?>
								</tbody>
							</table>
						</div>

						<?php $this->render_pagination( $query, $paged ); ?>
					<?php endif; ?>
				</div>
			</div>

			<!-- Modal de Pedido de Ajuste -->
			<div class="arte-modal-overlay" id="arte-revision-modal" aria-hidden="true" role="dialog">
				<div class="arte-modal-card" style="max-width: 520px;">
					<div class="arte-modal__header">
						<h3>
							<i class="fa-solid fa-rotate-left"></i>
							<?php esc_html_e( 'Solicitar Ajuste na Arte', 'sistema-arte' ); ?>
							<span class="arte-id-badge" id="arte-revision-sequence-badge">#</span>
						</h3>
						<button type="button" class="arte-modal__close" title="<?php esc_attr_e( 'Fechar', 'sistema-arte' ); ?>">&times;</button>
					</div>
					<form method="post" class="arte-form">
						<div class="arte-modal__body">
							<input type="hidden" name="arte_action" value="request_revision">
							<input type="hidden" name="demand_id" id="arte-revision-demand-id" value="">
							<input type="hidden" name="arte_nonce" id="arte-revision-nonce" value="">
							<p style="margin-top:0; color:var(--arte-texto-mutado); font-size:0.9rem;">
								<?php esc_html_e( 'Descreva com detalhes o que precisa ser ajustado na arte. A solicitação voltará para a equipe de design.', 'sistema-arte' ); ?>
							</p>
							<div class="arte-field">
								<label for="arte-revision-notes"><?php esc_html_e( 'O que precisa ser alterado?', 'sistema-arte' ); ?> <span class="arte-required">*</span></label>
								<textarea id="arte-revision-notes" name="revision_notes" rows="4" required placeholder="<?php esc_attr_e( 'Ex.: Alterar a data do evento para dia 25, trocar a imagem de fundo...', 'sistema-arte' ); ?>"></textarea>
							</div>
						</div>
						<div class="arte-modal__footer" style="padding: 16px 24px; border-top: 1px solid var(--arte-cinza); display: flex; justify-content: flex-end; gap: 10px;">
							<button type="button" class="arte-button arte-button--ghost" data-arte-modal-close><?php esc_html_e( 'Cancelar', 'sistema-arte' ); ?></button>
							<button type="submit" class="arte-button arte-button--primary">
								<i class="fa-solid fa-paper-plane"></i> <?php esc_html_e( 'Enviar Pedido de Ajuste', 'sistema-arte' ); ?>
							</button>
						</div>
					</form>
				</div>
			</div>
		</div>
		<?php

		wp_reset_postdata();

		return (string) ob_get_clean();
	}

	/**
	 * Render pagination for tracking page.
	 *
	 * @param WP_Query $query Current query.
	 * @param int      $paged Current page.
	 * @return void
	 */
	private function render_pagination( $query, $paged ) {
		$total_pages = $query->max_num_pages;

		if ( $total_pages <= 1 ) {
			return;
		}

		$search = isset( $_GET['arte_search'] ) ? sanitize_text_field( wp_unslash( $_GET['arte_search'] ) ) : '';
		$status_filter = isset( $_GET['arte_filter_status'] ) ? sanitize_text_field( wp_unslash( $_GET['arte_filter_status'] ) ) : '';

		$base_url = add_query_arg(
			array_filter(
				array(
					'arte_search'        => $search,
					'arte_filter_status' => $status_filter,
				)
			),
			esc_url( remove_query_arg( 'arte_paged' ) )
		);

		echo '<div class="arte-pagination">';
		for ( $i = 1; $i <= $total_pages; $i++ ) {
			$url = add_query_arg( 'arte_paged', $i, $base_url );
			if ( $i === $paged ) {
				echo '<span class="arte-pagination-current">' . esc_html( $i ) . '</span>';
			} else {
				echo '<a href="' . esc_url( $url ) . '" class="arte-pagination-link">' . esc_html( $i ) . '</a>';
			}
		}
		echo '</div>';
	}

	/**
	 * Render public notices.
	 *
	 * @return void
	 */
	private function render_form_notice() {
		if ( empty( $_GET['arte_status'] ) ) {
			return;
		}

		$status = sanitize_text_field( wp_unslash( $_GET['arte_status'] ) );

		$messages = array(
			'sucesso'              => __( 'Solicitação enviada com sucesso.', 'sistema-arte' ),
			'demanda_editada'      => __( 'Demanda atualizada com sucesso.', 'sistema-arte' ),
			'campos_obrigatorios'  => __( 'Preencha todos os campos obrigatórios antes de enviar.', 'sistema-arte' ),
			'login_obrigatorio'    => __( 'Você precisa estar logado para abrir ou editar uma solicitação.', 'sistema-arte' ),
			'falha_ao_salvar'      => __( 'Não foi possível salvar a solicitação. Tente novamente.', 'sistema-arte' ),
			'permissao_negada'     => __( 'Você não tem permissão para editar esta demanda.', 'sistema-arte' ),
			'demanda_invalida'     => __( 'Demanda não encontrada ou inválida.', 'sistema-arte' ),
			'demanda_nao_editavel' => __( 'Esta demanda já foi finalizada ou arquivada e não pode mais ser alterada.', 'sistema-arte' ),
			'data_no_passado'      => __( 'A data de entrega não pode ser no passado.', 'sistema-arte' ),
			'arquivo_muito_grande' => __( 'O arquivo enviado é muito grande. Máximo: 10MB por arquivo.', 'sistema-arte' ),
			'arte_aprovada'        => __( 'Arte aprovada com sucesso! Obrigado pelo feedback.', 'sistema-arte' ),
			'revisao_solicitada'   => __( 'Pedido de ajuste enviado com sucesso. A demanda retornou para a fila de produção.', 'sistema-arte' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$is_success = in_array( $status, array( 'sucesso', 'demanda_editada', 'arte_aprovada', 'revisao_solicitada' ), true );
		$class      = $is_success ? 'arte-alert--success' : 'arte-alert--error';
		$icon       = $is_success ? '<i class="fa-solid fa-circle-check"></i>' : '<i class="fa-solid fa-triangle-exclamation"></i>';

		echo '<div class="arte-alert ' . esc_attr( $class ) . '">' . $icon . '<span>' . esc_html( $messages[ $status ] ) . '</span></div>';
	}

	/**
	 * Render message for non-authenticated visitors.
	 *
	 * @return string
	 */
	private function render_login_required_notice() {
		wp_enqueue_style( 'sistema-arte-public' );

		$current_url = home_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) );
		$login_url   = wp_login_url( $current_url );

		ob_start();
		?>
		<div class="arte-shell">
			<div class="arte-card arte-login-card">
				<h2><?php esc_html_e( 'Acesso restrito', 'sistema-arte' ); ?></h2>
				<p><?php esc_html_e( 'Você precisa estar autenticado no portal para abrir e gerenciar demandas de arte.', 'sistema-arte' ); ?></p>
				<p><a class="arte-button arte-button--primary" href="<?php echo esc_url( $login_url ); ?>"><?php echo $this->get_icon( 'user' ); ?> <?php esc_html_e( 'Fazer login', 'sistema-arte' ); ?></a></p>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Render pending table with Edit action for demand authors.
	 *
	 * @return void
	 */
	private function render_pending_table() {
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 8,
				'orderby'        => 'meta_value',
				'order'          => 'ASC',
				'meta_key'       => self::META_DUE_DATE,
				'tax_query'      => array(
					array(
						'taxonomy' => self::STATUS_TAXONOMY,
						'field'    => 'slug',
						'terms'    => array( self::STATUS_DONE, self::STATUS_ARCHIVED ),
						'operator' => 'NOT IN',
					),
				),
			)
		);

		if ( ! $query->have_posts() ) {
			echo '<p class="arte-empty-state"><i class="fa-solid fa-inbox"></i>' . esc_html__( 'Nenhuma demanda pendente no momento.', 'sistema-arte' ) . '</p>';
			return;
		}

		$current_user_id = get_current_user_id();
		$can_edit_others = current_user_can( 'edit_others_posts' );

		?>
		<div class="arte-table-responsive">
			<table class="arte-pending-table">
				<thead>
					<tr>
						<th class="arte-col-id arte-col-center"><?php esc_html_e( 'ID', 'sistema-arte' ); ?></th>
						<th class="arte-col-title"><?php esc_html_e( 'Título', 'sistema-arte' ); ?></th>
						<th class="arte-col-due-date arte-col-center" title="<?php esc_attr_e( 'Data de Vencimento', 'sistema-arte' ); ?>"><?php esc_html_e( 'Venc.', 'sistema-arte' ); ?></th>
						<th class="arte-col-priority arte-col-center" title="<?php esc_attr_e( 'Prioridade', 'sistema-arte' ); ?>"><?php esc_html_e( 'Prior.', 'sistema-arte' ); ?></th>
						<th class="arte-col-actions arte-col-center"><?php esc_html_e( 'Ações', 'sistema-arte' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					while ( $query->have_posts() ) :
						$query->the_post();
						$post_id     = get_the_ID();
						$post_object = get_post( $post_id );
						$sequence    = get_post_meta( $post_id, self::META_SEQUENCE, true );
						$due_date    = get_post_meta( $post_id, self::META_DUE_DATE, true );
						$priority    = get_post_meta( $post_id, self::META_PRIORITY, true );
						$can_edit    = $can_edit_others || ( (int) $post_object->post_author === $current_user_id );

						$attachment_ids = $this->get_attachment_ids( $post_id );
						$attachments_payload = array();
						foreach ( $attachment_ids as $att_id ) {
							$file_path = get_attached_file( $att_id );
							$attachments_payload[] = array(
								'id'   => $att_id,
								'name' => $file_path ? wp_basename( $file_path ) : __( 'Arquivo', 'sistema-arte' ),
								'url'  => wp_get_attachment_url( $att_id ),
							);
						}

						$demand_json = wp_json_encode(
							array(
								'id'          => $post_id,
								'sequence'    => $sequence,
								'title'       => get_the_title(),
								'requester'   => get_post_meta( $post_id, self::META_REQUESTER, true ),
								'location'    => get_post_meta( $post_id, self::META_LOCATION, true ),
								'contact'     => get_post_meta( $post_id, self::META_CONTACT, true ),
								'details'     => get_post_meta( $post_id, self::META_DETAILS, true ),
								'due_date'    => $due_date,
								'priority'    => $priority,
								'author'      => $post_object->post_author,
								'attachments' => $attachments_payload,
							)
						);

						$priority_label = ucfirst( $priority );
						if ( 'baixa' === $priority ) {
							$priority_label = __( 'Baixa', 'sistema-arte' );
						} elseif ( 'media' === $priority ) {
							$priority_label = __( 'Média', 'sistema-arte' );
						} elseif ( 'alta' === $priority ) {
							$priority_label = __( 'Alta', 'sistema-arte' );
						}
						$urgency = $this->get_due_date_urgency_info( $due_date );
						?>
						<tr>
							<td class="arte-col-id arte-col-center">
								<span class="arte-id-badge"><?php echo esc_html( $sequence ); ?></span>
							</td>
							<td class="arte-col-title" title="<?php echo esc_attr( get_the_title() ); ?>">
								<div class="arte-pending-title-wrap">
									<div class="arte-mobile-meta">
										<span class="arte-id-badge"><?php echo esc_html( $sequence ); ?></span>
										<span class="arte-priority-icon arte-priority-icon--<?php echo esc_attr( $priority ); ?>" title="<?php echo esc_attr( sprintf( __( 'Prioridade: %s', 'sistema-arte' ), $priority_label ) ); ?>">
											<?php echo $this->get_icon( 'flag' ); ?>
										</span>
									</div>
									<strong class="arte-pending-title" title="<?php echo esc_attr( get_the_title() ); ?>"><?php echo esc_html( get_the_title() ); ?></strong>
								</div>
							</td>
							<td class="arte-col-due-date arte-col-center" title="<?php echo esc_attr( $urgency['tooltip'] ); ?>">
								<span class="arte-due-badge <?php echo esc_attr( $urgency['class'] ); ?>">
									<?php echo esc_html( $urgency['display'] ); ?>
								</span>
							</td>
							<td class="arte-col-priority arte-col-center">
								<span class="arte-priority-icon arte-priority-icon--<?php echo esc_attr( $priority ); ?>" title="<?php echo esc_attr( sprintf( __( 'Prioridade: %s', 'sistema-arte' ), $priority_label ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Prioridade: %s', 'sistema-arte' ), $priority_label ) ); ?>">
									<?php echo $this->get_icon( 'flag' ); ?>
								</span>
							</td>
							<td class="arte-col-actions arte-col-center">
								<div class="arte-row-actions">
									<button type="button" class="arte-btn-action arte-btn-view" data-demand="<?php echo esc_attr( $demand_json ); ?>" data-arte-view="<?php echo esc_attr( $demand_json ); ?>" title="<?php esc_attr_e( 'Visualizar Detalhes', 'sistema-arte' ); ?>" aria-label="<?php esc_attr_e( 'Visualizar Detalhes', 'sistema-arte' ); ?>">
										<?php echo $this->get_icon( 'eye' ); ?>
									</button>
									<?php if ( $can_edit ) : ?>
										<button type="button" class="arte-btn-action arte-btn-edit arte-btn-edit--icon-only" data-demand="<?php echo esc_attr( $demand_json ); ?>" title="<?php esc_attr_e( 'Editar Demanda', 'sistema-arte' ); ?>" aria-label="<?php esc_attr_e( 'Editar Demanda', 'sistema-arte' ); ?>">
											<?php echo $this->get_icon( 'edit' ); ?>
										</button>
									<?php endif; ?>
								</div>
							</td>
						</tr>
					<?php endwhile; ?>
				</tbody>
			</table>
		</div>

		<div class="arte-pending-footer">
			<a href="<?php echo esc_url( $this->get_tracking_page_url() ); ?>" class="arte-pending-footer__link">
				<i class="fa-solid fa-arrow-up-right-from-square"></i>
				<?php esc_html_e( 'Ver histórico completo em Acompanhar Demandas →', 'sistema-arte' ); ?>
			</a>
		</div>
		<?php

		wp_reset_postdata();
	}

	/**
	 * Render Kanban page.
	 *
	 * @return void
	 */
	public function render_admin_page() {
		$columns = array(
			self::STATUS_BACKLOG => __( 'Demanda', 'sistema-arte' ),
			self::STATUS_TODO    => __( 'Fazer', 'sistema-arte' ),
			self::STATUS_DOING   => __( 'Fazendo', 'sistema-arte' ),
			self::STATUS_DONE    => __( 'Feito', 'sistema-arte' ),
		);

		$backlog_posts = $this->get_posts_by_status( self::STATUS_BACKLOG );
		$todo_posts    = $this->get_posts_by_status( self::STATUS_TODO );
		$doing_posts   = $this->get_posts_by_status( self::STATUS_DOING );
		$done_posts    = $this->get_posts_by_status( self::STATUS_DONE );

		$active_count = count( $backlog_posts ) + count( $todo_posts ) + count( $doing_posts );
		$doing_count  = count( $doing_posts );

		$all_active     = array_merge( $backlog_posts, $todo_posts, $doing_posts );
		$critical_count = 0;
		$now            = current_time( 'timestamp' );
		foreach ( $all_active as $p ) {
			$due = get_post_meta( $p->ID, self::META_DUE_DATE, true );
			if ( ! empty( $due ) ) {
				$ts = strtotime( $due );
				if ( $ts && $ts <= ( $now + 2 * DAY_IN_SECONDS ) ) {
					$critical_count++;
				}
			}
		}

		$done_this_month = 0;
		$current_month   = current_time( 'Y-m' );
		foreach ( $done_posts as $p ) {
			if ( strpos( $p->post_modified, $current_month ) === 0 ) {
				$done_this_month++;
			}
		}
		?>
		<div class="wrap arte-admin-wrap">
			<h1><?php esc_html_e( 'Sistema Arte - Kanban', 'sistema-arte' ); ?></h1>
			<?php $this->render_admin_notice(); ?>
			<p><?php esc_html_e( 'Gerencie o fluxo das demandas arrastando os cards entre as colunas.', 'sistema-arte' ); ?></p>

			<!-- Cards de KPIs / Resumo -->
			<div class="arte-kpi-grid">
				<div class="arte-kpi-card arte-kpi-card--primary">
					<div class="arte-kpi-card__icon"><i class="fa-solid fa-list-check"></i></div>
					<div class="arte-kpi-card__info">
						<span class="arte-kpi-card__label"><?php esc_html_e( 'Demandas Ativas', 'sistema-arte' ); ?></span>
						<strong class="arte-kpi-card__value"><?php echo esc_html( $active_count ); ?></strong>
					</div>
				</div>
				<div class="arte-kpi-card arte-kpi-card--info">
					<div class="arte-kpi-card__icon"><i class="fa-solid fa-paintbrush"></i></div>
					<div class="arte-kpi-card__info">
						<span class="arte-kpi-card__label"><?php esc_html_e( 'Em Produção', 'sistema-arte' ); ?></span>
						<strong class="arte-kpi-card__value"><?php echo esc_html( $doing_count ); ?></strong>
					</div>
				</div>
				<div class="arte-kpi-card arte-kpi-card--warning">
					<div class="arte-kpi-card__icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
					<div class="arte-kpi-card__info">
						<span class="arte-kpi-card__label"><?php esc_html_e( 'Prazos Críticos / Atrasadas', 'sistema-arte' ); ?></span>
						<strong class="arte-kpi-card__value"><?php echo esc_html( $critical_count ); ?></strong>
					</div>
				</div>
				<div class="arte-kpi-card arte-kpi-card--success">
					<div class="arte-kpi-card__icon"><i class="fa-solid fa-circle-check"></i></div>
					<div class="arte-kpi-card__info">
						<span class="arte-kpi-card__label"><?php esc_html_e( 'Concluídas no Mês', 'sistema-arte' ); ?></span>
						<strong class="arte-kpi-card__value"><?php echo esc_html( $done_this_month ); ?></strong>
					</div>
				</div>
			</div>

			<!-- Barra de Filtros Rápidos -->
			<div class="arte-kanban-filter-bar">
				<div class="arte-filter-group arte-filter-group--search">
					<i class="fa-solid fa-magnifying-glass"></i>
					<input type="text" id="arte-kanban-search" placeholder="<?php esc_attr_e( 'Buscar por código, título ou solicitante...', 'sistema-arte' ); ?>">
				</div>
				<div class="arte-filter-group">
					<select id="arte-kanban-filter-location">
						<option value=""><?php esc_html_e( 'Todos os locais / secretarias', 'sistema-arte' ); ?></option>
						<?php foreach ( $this->get_locations() as $loc ) : ?>
							<option value="<?php echo esc_attr( $loc ); ?>"><?php echo esc_html( $loc ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="arte-filter-group">
					<select id="arte-kanban-filter-priority">
						<option value=""><?php esc_html_e( 'Todas as prioridades', 'sistema-arte' ); ?></option>
						<option value="alta"><?php esc_html_e( 'Alta prioridade', 'sistema-arte' ); ?></option>
						<option value="media"><?php esc_html_e( 'Média prioridade', 'sistema-arte' ); ?></option>
						<option value="baixa"><?php esc_html_e( 'Baixa prioridade', 'sistema-arte' ); ?></option>
					</select>
				</div>
				<button type="button" id="arte-kanban-reset-filters" class="button button-secondary">
					<i class="fa-solid fa-filter-circle-xmark"></i> <?php esc_html_e( 'Limpar Filtros', 'sistema-arte' ); ?>
				</button>
			</div>

			<div class="arte-kanban">
				<?php foreach ( $columns as $slug => $label ) : ?>
					<?php $column_posts = $this->get_posts_by_status( $slug ); ?>
					<section class="arte-kanban-column" data-status="<?php echo esc_attr( $slug ); ?>">
						<header>
							<h2><?php echo esc_html( $label ); ?></h2>
							<span><?php echo esc_html( count( $column_posts ) ); ?></span>
						</header>
						<div class="arte-kanban-list">
							<?php foreach ( $column_posts as $post ) : ?>
								<?php $this->render_kanban_card( $post ); ?>
							<?php endforeach; ?>
						</div>
					</section>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render archived page.
	 *
	 * @return void
	 */
	public function render_archived_page() {
		$posts = $this->get_posts_by_status( self::STATUS_ARCHIVED );
		?>
		<div class="wrap arte-admin-wrap">
			<h1><?php esc_html_e( 'Demandas Arquivadas', 'sistema-arte' ); ?></h1>
			<?php $this->render_admin_notice(); ?>
			<?php if ( empty( $posts ) ) : ?>
				<p><?php esc_html_e( 'Nenhuma demanda arquivada no momento.', 'sistema-arte' ); ?></p>
			<?php else : ?>
				<table class="widefat striped arte-archive-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'ID', 'sistema-arte' ); ?></th>
							<th><?php esc_html_e( 'Título', 'sistema-arte' ); ?></th>
							<th><?php esc_html_e( 'Local', 'sistema-arte' ); ?></th>
							<th><?php esc_html_e( 'Entrega', 'sistema-arte' ); ?></th>
							<th><?php esc_html_e( 'Prioridade', 'sistema-arte' ); ?></th>
							<th><?php esc_html_e( 'Ações', 'sistema-arte' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $posts as $post ) : ?>
							<?php
							$location       = get_post_meta( $post->ID, self::META_LOCATION, true );
							$priority       = get_post_meta( $post->ID, self::META_PRIORITY, true );
							$attachment_ids = $this->get_attachment_ids( $post->ID );
							?>
							<tr>
								<td><?php echo esc_html( get_post_meta( $post->ID, self::META_SEQUENCE, true ) ); ?></td>
								<td><?php echo esc_html( get_the_title( $post ) ); ?></td>
								<td><?php echo esc_html( $location ); ?></td>
								<td><?php echo esc_html( $this->format_due_date( get_post_meta( $post->ID, self::META_DUE_DATE, true ) ) ); ?></td>
								<td><span class="arte-priority arte-priority-<?php echo esc_attr( $priority ); ?>"><?php echo esc_html( ucfirst( $priority ) ); ?></span></td>
								<td class="arte-table-actions">
									<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>" class="button button-secondary"><?php esc_html_e( 'Abrir demanda', 'sistema-arte' ); ?></a>
									<?php foreach ( $attachment_ids as $attachment_id ) : ?>
										<a href="<?php echo esc_url( wp_get_attachment_url( $attachment_id ) ); ?>" class="button" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Ver anexo', 'sistema-arte' ); ?></a>
									<?php endforeach; ?>
									<a href="<?php echo esc_url( $this->get_restore_url( $post->ID ) ); ?>" class="button button-primary"><?php esc_html_e( 'Restaurar', 'sistema-arte' ); ?></a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render locations page.
	 *
	 * @return void
	 */
	public function render_locations_page() {
		?>
		<div class="wrap arte-admin-wrap">
			<h1><?php esc_html_e( 'Locais', 'sistema-arte' ); ?></h1>
			<?php $this->render_admin_notice(); ?>
			<p><?php esc_html_e( 'Cadastre um local por linha. Essa lista será usada no formulário público.', 'sistema-arte' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="arte-settings-form">
				<input type="hidden" name="action" value="arte_save_locations">
				<?php wp_nonce_field( 'arte_save_locations' ); ?>
				<textarea name="arte_locations" rows="12" class="large-text code"><?php echo esc_textarea( implode( "\n", $this->get_locations() ) ); ?></textarea>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Salvar locais', 'sistema-arte' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Render maintenance tools page.
	 *
	 * @return void
	 */
	public function render_tools_page() {
		?>
		<div class="wrap arte-admin-wrap">
			<h1><?php esc_html_e( 'Ferramentas', 'sistema-arte' ); ?></h1>
			<?php $this->render_admin_notice(); ?>
			<div class="arte-danger-box">
				<h2><?php esc_html_e( 'Zerar demandas', 'sistema-arte' ); ?></h2>
				<p><?php esc_html_e( 'Essa ação apaga permanentemente todas as demandas do plugin, incluindo anexos enviados com elas e artes prontas vinculadas.', 'sistema-arte' ); ?></p>
				<p><?php esc_html_e( 'Também reinicia o contador sequencial e restaura a lista de locais para o padrão inicial.', 'sistema-arte' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="arte-settings-form arte-danger-form">
					<input type="hidden" name="action" value="arte_factory_reset">
					<?php wp_nonce_field( 'arte_factory_reset' ); ?>
					<p>
						<label>
							<input type="checkbox" name="arte_confirm_reset" value="1" required>
							<?php esc_html_e( 'Eu entendo que esta ação não pode ser desfeita.', 'sistema-arte' ); ?>
						</label>
					</p>
					<p>
						<label for="arte-reset-phrase"><strong><?php esc_html_e( 'Digite <code>ZERAR DEMANDAS</code> para confirmar:', 'sistema-arte' ); ?></strong></label><br>
						<input type="text" id="arte-reset-phrase" name="arte_reset_phrase" class="regular-text" autocomplete="off" required>
					</p>
					<p>
						<button type="submit" class="button button-secondary arte-danger-button"><?php esc_html_e( 'Zerar demandas', 'sistema-arte' ); ?></button>
					</p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render metabox for uploading the final art on the demand edit screen.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	public function render_final_art_meta_box( $post ) {
		$final_art_ids = $this->get_final_art_ids( $post->ID );

		wp_nonce_field( 'arte_save_final_art', 'arte_final_art_nonce' );
		?>
		<p><?php esc_html_e( 'Envie aqui a arte final pronta para esta demanda. É possível enviar múltiplos arquivos.', 'sistema-arte' ); ?></p>
		<?php if ( ! empty( $final_art_ids ) ) : ?>
			<div class="arte-final-art-list">
				<strong><?php esc_html_e( 'Arquivos atuais:', 'sistema-arte' ); ?></strong>
				<ul>
					<?php foreach ( $final_art_ids as $art_id ) : ?>
						<li>
							<a href="<?php echo esc_url( wp_get_attachment_url( $art_id ) ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html( wp_basename( get_attached_file( $art_id ) ) ); ?>
							</a>
							<label class="arte-remove-file">
								<input type="checkbox" name="arte_remove_final_art[]" value="<?php echo esc_attr( $art_id ); ?>">
								<?php esc_html_e( 'Remover', 'sistema-arte' ); ?>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
		<p>
			<input type="file" name="arte_final_attachments[]" accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.psd,.ai,.cdr,.zip,.rar" multiple>
		</p>
		<p class="description"><?php esc_html_e( 'Selecione um ou mais arquivos. Formatos aceitos: PDF, PNG, JPG, GIF, WEBP, PSD, AI, CDR, ZIP, RAR. Máximo: 10MB por arquivo.', 'sistema-arte' ); ?></p>
		<?php
	}

	/**
	 * Render one Kanban card.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	private function render_kanban_card( $post ) {
		$sequence       = get_post_meta( $post->ID, self::META_SEQUENCE, true );
		$priority       = get_post_meta( $post->ID, self::META_PRIORITY, true );
		$due_date       = get_post_meta( $post->ID, self::META_DUE_DATE, true );
		$requester      = get_post_meta( $post->ID, self::META_REQUESTER, true );
		$location       = get_post_meta( $post->ID, self::META_LOCATION, true );
		$attachment_ids = $this->get_attachment_ids( $post->ID );
		$final_art_ids  = $this->get_final_art_ids( $post->ID );

		// Find first image attachment if any for card thumbnail
		$thumb_id = null;
		foreach ( $attachment_ids as $att_id ) {
			if ( wp_attachment_is_image( $att_id ) ) {
				$thumb_id = $att_id;
				break;
			}
		}

		$urgency     = $this->get_due_date_urgency_info( $due_date );
		$search_data = strtolower( $sequence . ' ' . get_the_title( $post ) . ' ' . $requester );
		?>
		<article class="arte-kanban-card" data-post-id="<?php echo esc_attr( $post->ID ); ?>" data-search="<?php echo esc_attr( $search_data ); ?>" data-location="<?php echo esc_attr( $location ); ?>" data-priority="<?php echo esc_attr( $priority ); ?>">
			<div class="arte-kanban-meta">
				<strong><?php echo esc_html( $sequence ); ?></strong>
				<span class="arte-priority arte-priority-<?php echo esc_attr( $priority ); ?>"><?php echo esc_html( ucfirst( $priority ) ); ?></span>
			</div>
			<h3><?php echo esc_html( get_the_title( $post ) ); ?></h3>
			<?php if ( $thumb_id ) : ?>
				<div class="arte-card-thumbnail">
					<?php echo wp_get_attachment_image( $thumb_id, 'thumbnail', false, array( 'alt' => '' ) ); ?>
				</div>
			<?php endif; ?>
			<p><?php echo esc_html( wp_trim_words( $post->post_content, 18 ) ); ?></p>
			<ul>
				<li><strong><?php esc_html_e( 'Solicitante:', 'sistema-arte' ); ?></strong> <?php echo esc_html( $requester ); ?></li>
				<li><strong><?php esc_html_e( 'Local:', 'sistema-arte' ); ?></strong> <?php echo esc_html( $location ); ?></li>
				<li><strong><?php esc_html_e( 'Entrega:', 'sistema-arte' ); ?></strong> <span class="arte-due-badge <?php echo esc_attr( $urgency['class'] ); ?>" title="<?php echo esc_attr( $urgency['tooltip'] ); ?>"><?php echo esc_html( $this->format_due_date( $due_date ) ); ?><?php if ( ! empty( $urgency['tag'] ) ) : ?> <small style="font-weight:700;">(<?php echo esc_html( $urgency['tag'] ); ?>)</small><?php endif; ?></span></li>
			</ul>
			<?php $this->render_attachment_links( $post->ID ); ?>
			<?php if ( ! empty( $final_art_ids ) ) : ?>
				<div class="arte-final-art-mini">
					<strong><?php esc_html_e( 'Arte pronta:', 'sistema-arte' ); ?></strong>
					<?php foreach ( $final_art_ids as $art_id ) : ?>
						<?php if ( wp_attachment_is_image( $art_id ) ) : ?>
							<?php echo wp_get_attachment_image( $art_id, 'thumbnail', false, array( 'alt' => '', 'class' => 'arte-mini-thumb' ) ); ?>
						<?php else : ?>
							<a href="<?php echo esc_url( wp_get_attachment_url( $art_id ) ); ?>" target="_blank" rel="noopener noreferrer" class="arte-mini-file"><?php echo esc_html( wp_basename( get_attached_file( $art_id ) ) ); ?></a>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<div class="arte-kanban-actions">
				<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php esc_html_e( 'Abrir demanda', 'sistema-arte' ); ?></a>
				<a href="<?php echo esc_url( $this->get_archive_url( $post->ID ) ); ?>" class="arte-archive-link" onclick="return confirm('<?php esc_attr_e( 'Tem certeza que deseja arquivar esta demanda?', 'sistema-arte' ); ?>')"><?php esc_html_e( 'Arquivar demanda', 'sistema-arte' ); ?></a>
			</div>
		</article>
		<?php
	}

	/**
	 * Get posts by workflow status with caching.
	 *
	 * @param string $status_slug Status term slug.
	 * @return WP_Post[]
	 */
	private function get_posts_by_status( $status_slug ) {
		if ( isset( $this->posts_cache[ $status_slug ] ) ) {
			return $this->posts_cache[ $status_slug ];
		}

		$this->posts_cache[ $status_slug ] = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'meta_value',
				'order'          => 'ASC',
				'meta_key'       => self::META_DUE_DATE,
				'tax_query'      => array(
					array(
						'taxonomy' => self::STATUS_TAXONOMY,
						'field'    => 'slug',
						'terms'    => $status_slug,
					),
				),
			)
		);

		return $this->posts_cache[ $status_slug ];
	}

	/**
	 * Count posts in a workflow status (uses cache).
	 *
	 * @param string $status_slug Status term slug.
	 * @return int
	 */
	private function count_posts_by_status( $status_slug ) {
		return count( $this->get_posts_by_status( $status_slug ) );
	}

	/**
	 * Update status from Kanban drag and drop.
	 *
	 * @return void
	 */
	public function ajax_update_status() {
		check_ajax_referer( self::AJAX_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permissão negada.', 'sistema-arte' ) ), 403 );
		}

		$post_id = isset( $_POST['postId'] ) ? absint( $_POST['postId'] ) : 0;
		$status  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		if ( ! $post_id || ! in_array( $status, array( self::STATUS_BACKLOG, self::STATUS_TODO, self::STATUS_DOING, self::STATUS_DONE ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Dados inválidos.', 'sistema-arte' ) ), 400 );
		}

		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Demanda não encontrada.', 'sistema-arte' ) ), 404 );
		}

		$old_status = $this->get_status_label( $post_id );
		$result = wp_set_object_terms( $post_id, $status, self::STATUS_TAXONOMY, false );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => __( 'Falha ao atualizar o status.', 'sistema-arte' ) ), 500 );
		}

		$new_status = $this->get_status_label( $post_id );
		$this->log_activity( $post_id, 'status_alterada', sprintf( __( 'Status alterado de "%s" para "%s"', 'sistema-arte' ), $old_status, $new_status ) );

		wp_send_json_success( array( 'new_status' => $new_status ) );
	}

	/**
	 * Save the final art attachments from the edit screen.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 * @param bool    $update Update flag.
	 * @return void
	 */
	public function save_final_art_meta( $post_id, $post, $update ) {
		if ( wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$has_nonce = isset( $_POST['arte_final_art_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['arte_final_art_nonce'] ) ), 'arte_save_final_art' );
		$has_file  = ! empty( $_FILES['arte_final_attachments']['name'][0] );
		$remove    = ! empty( $_POST['arte_remove_final_art'] );

		if ( ! $has_nonce && ! $has_file && ! $remove ) {
			return;
		}

		if ( ! $has_nonce ) {
			return;
		}

		$final_art_ids = $this->get_final_art_ids( $post_id );

		if ( $remove ) {
			$remove_ids = array_map( 'absint', (array) $_POST['arte_remove_final_art'] );
			foreach ( $remove_ids as $remove_id ) {
				if ( in_array( $remove_id, $final_art_ids, true ) ) {
					wp_delete_attachment( $remove_id, true );
					$key = array_search( $remove_id, $final_art_ids, true );
					if ( false !== $key ) {
						unset( $final_art_ids[ $key ] );
					}
				}
			}
			$final_art_ids = array_values( $final_art_ids );
		}

		if ( $has_file ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';

			$files = $_FILES['arte_final_attachments'];
			$file_count = is_array( $files['name'] ) ? count( $files['name'] ) : 0;

			for ( $i = 0; $i < $file_count; $i++ ) {
				if ( empty( $files['name'][ $i ] ) ) {
					continue;
				}

				if ( $files['size'][ $i ] > self::MAX_FILE_SIZE ) {
					continue;
				}

				$file = array(
					'name'     => $files['name'][ $i ],
					'type'     => $files['type'][ $i ],
					'tmp_name' => $files['tmp_name'][ $i ],
					'error'    => $files['error'][ $i ],
					'size'     => $files['size'][ $i ],
				);

				$upload = wp_handle_upload( $file, array( 'test_form' => false ) );

				if ( ! empty( $upload['file'] ) ) {
					$attachment_id = wp_insert_attachment(
						array(
							'post_mime_type' => $upload['type'],
							'post_parent'    => $post_id,
							'post_title'     => sanitize_file_name( $file['name'] ),
							'post_content'   => '',
							'post_status'    => 'inherit',
						),
						$upload['file']
					);

					if ( ! is_wp_error( $attachment_id ) ) {
						require_once ABSPATH . 'wp-admin/includes/image.php';
						$attach_data = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
						wp_update_attachment_metadata( $attachment_id, $attach_data );
						$final_art_ids[] = $attachment_id;
					}
				}
			}
		}

		$final_art_ids = array_values( array_unique( array_map( 'intval', $final_art_ids ) ) );
		update_post_meta( $post_id, self::META_FINAL_ART_IDS, $final_art_ids );

		if ( ! empty( $final_art_ids ) ) {
			update_post_meta( $post_id, self::META_FINAL_ART_ID, $final_art_ids[0] );
		} else {
			delete_post_meta( $post_id, self::META_FINAL_ART_ID );
		}
	}

	/**
	 * Save admin-managed locations.
	 *
	 * @return void
	 */
	public function handle_locations_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'sistema-arte' ) );
		}

		check_admin_referer( 'arte_save_locations' );

		$raw_locations = isset( $_POST['arte_locations'] ) ? wp_unslash( $_POST['arte_locations'] ) : '';
		$lines         = preg_split( '/\r\n|\r|\n/', (string) $raw_locations );
		$locations     = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $lines ) ) ) );

		update_option( self::OPTION_LOCATIONS, $locations, false );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'sistema-arte-locais',
					'arte_status' => 'locais_salvos',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Reset plugin data to the initial state.
	 *
	 * @return void
	 */
	public function handle_factory_reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'sistema-arte' ) );
		}

		check_admin_referer( 'arte_factory_reset' );

		$confirmed = ! empty( $_POST['arte_confirm_reset'] );
		$phrase    = isset( $_POST['arte_reset_phrase'] ) ? sanitize_text_field( wp_unslash( $_POST['arte_reset_phrase'] ) ) : '';

		if ( ! $confirmed || 'ZERAR DEMANDAS' !== $phrase ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'        => 'sistema-arte-ferramentas',
						'arte_status' => 'reset_invalido',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$post_ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( $post_ids as $post_id ) {
			$final_art_ids  = $this->get_final_art_ids( $post_id );
			$req_att_ids    = $this->get_attachment_ids( $post_id );
			$attachment_ids = array_merge( $req_att_ids, $final_art_ids );

			foreach ( array_unique( array_filter( $attachment_ids ) ) as $attachment_id ) {
				if ( get_post( $attachment_id ) ) {
					wp_delete_attachment( $attachment_id, true );
				}
			}

			wp_delete_post( $post_id, true );
		}

		delete_option( self::OPTION_LAST_ID );
		delete_option( self::OPTION_LOCATIONS );
		$this->maybe_seed_locations();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'sistema-arte-ferramentas',
					'arte_status' => 'reset_ok',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Archive a demand.
	 *
	 * @return void
	 */
	public function handle_archive_request() {
		$this->handle_status_action( 'arte_archive_demanda', self::STATUS_ARCHIVED, 'sistema-arte-kanban' );
	}

	/**
	 * Restore an archived demand.
	 *
	 * @return void
	 */
	public function handle_restore_request() {
		$this->handle_status_action( 'arte_restore_demanda', self::STATUS_BACKLOG, 'sistema-arte-arquivadas' );
	}

	/**
	 * Shared status action handler.
	 *
	 * @param string $action_nonce Nonce base.
	 * @param string $target_status Status slug.
	 * @param string $return_page Admin page slug.
	 * @return void
	 */
	private function handle_status_action( $action_nonce, $target_status, $return_page ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'sistema-arte' ) );
		}

		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;

		check_admin_referer( $action_nonce . '_' . $post_id );

		if ( $post_id ) {
			wp_set_object_terms( $post_id, $target_status, self::STATUS_TAXONOMY, false );
			$this->log_activity( $post_id, 'status_alterada', sprintf( __( 'Status alterado para "%s"', 'sistema-arte' ), $this->get_status_label( $post_id ) ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => $return_page,
					'arte_status' => 'ok',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Log an activity for a demand.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $action  Action slug.
	 * @param string $details Action details.
	 * @return void
	 */
	private function log_activity( $post_id, $action, $details = '' ) {
		$log = get_post_meta( $post_id, self::META_ACTIVITY_LOG, true );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		$user = wp_get_current_user();
		$log[] = array(
			'time'    => current_time( 'mysql' ),
			'user_id' => $user->ID,
			'user_name' => $user->display_name,
			'action'  => $action,
			'details' => $details,
		);

		// Keep only last 50 entries.
		if ( count( $log ) > 50 ) {
			$log = array_slice( $log, -50 );
		}

		update_post_meta( $post_id, self::META_ACTIVITY_LOG, $log );
	}

	/**
	 * Get final art attachment IDs for a demand.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private function get_final_art_ids( $post_id ) {
		$ids = get_post_meta( $post_id, self::META_FINAL_ART_IDS, true );
		if ( is_array( $ids ) && ! empty( $ids ) ) {
			return array_map( 'intval', $ids );
		}

		// Fallback to legacy single ID.
		$legacy_id = (int) get_post_meta( $post_id, self::META_FINAL_ART_ID, true );
		if ( $legacy_id > 0 ) {
			return array( $legacy_id );
		}

		return array();
	}

	/**
	 * Normalize datetime-local value to MySQL datetime.
	 *
	 * @param string $due_date Raw due date.
	 * @return string
	 */
	private function normalize_due_date( $due_date ) {
		if ( empty( $due_date ) ) {
			return '';
		}

		$datetime = \DateTime::createFromFormat( 'Y-m-d\TH:i', $due_date, wp_timezone() );

		if ( false === $datetime ) {
			return '';
		}

		return $datetime->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Default due date: today + 7 days at 17:00.
	 *
	 * @return string
	 */
	private function get_default_due_date_value() {
		$datetime = new \DateTimeImmutable( 'now', wp_timezone() );
		$datetime = $datetime->modify( '+7 days' )->setTime( 17, 0 );

		return $datetime->format( 'Y-m-d\TH:i' );
	}

	/**
	 * Format due date for display.
	 *
	 * @param string $due_date Stored value.
	 * @param string $format   Date format. Default 'd/m/Y H:i'.
	 * @return string
	 */
	private function format_due_date( $due_date, $format = 'd/m/Y H:i' ) {
		if ( empty( $due_date ) ) {
			return __( 'Sem prazo', 'sistema-arte' );
		}

		$timestamp = strtotime( $due_date );

		if ( ! $timestamp ) {
			return $due_date;
		}

		return wp_date( $format, $timestamp );
	}

	/**
	 * Get urgency info for due date presentation.
	 *
	 * @param string $due_date Stored due date.
	 * @return array{class: string, tooltip: string, display: string, tag: string}
	 */
	private function get_due_date_urgency_info( $due_date ) {
		if ( empty( $due_date ) ) {
			return array(
				'class'   => 'arte-due--normal',
				'tooltip' => __( 'Sem prazo definido', 'sistema-arte' ),
				'display' => __( 'Sem prazo', 'sistema-arte' ),
				'tag'     => '',
			);
		}

		$timestamp = strtotime( $due_date );
		if ( ! $timestamp ) {
			return array(
				'class'   => 'arte-due--normal',
				'tooltip' => $due_date,
				'display' => $due_date,
				'tag'     => '',
			);
		}

		$now          = current_time( 'timestamp' );
		$diff_seconds = $timestamp - $now;
		$diff_days    = (int) round( $diff_seconds / DAY_IN_SECONDS );
		$full_date    = wp_date( 'd/m/Y H:i', $timestamp );
		$compact_date = wp_date( 'd/m', $timestamp );

		if ( $diff_seconds < 0 ) {
			$days_ago = abs( $diff_days );
			$tag      = ( $days_ago === 0 ) ? __( 'Venceu hoje', 'sistema-arte' ) : sprintf( __( 'Atrasada há %d dia(s)', 'sistema-arte' ), $days_ago );
			return array(
				'class'   => 'arte-due--overdue',
				'tooltip' => sprintf( '%s (Prazo: %s)', $tag, $full_date ),
				'display' => $compact_date,
				'tag'     => __( 'Atrasada', 'sistema-arte' ),
			);
		} elseif ( $diff_seconds <= ( 2 * DAY_IN_SECONDS ) ) {
			$tag = ( $diff_days <= 0 ) ? __( 'Vence hoje', 'sistema-arte' ) : __( 'Vence amanhã', 'sistema-arte' );
			return array(
				'class'   => 'arte-due--urgent',
				'tooltip' => sprintf( '%s às %s (Prazo: %s)', $tag, wp_date( 'H:i', $timestamp ), $full_date ),
				'display' => $compact_date,
				'tag'     => $tag,
			);
		} else {
			return array(
				'class'   => 'arte-due--normal',
				'tooltip' => sprintf( __( 'Faltam %d dias (Prazo: %s)', 'sistema-arte' ), $diff_days, $full_date ),
				'display' => $compact_date,
				'tag'     => '',
			);
		}
	}

	/**
	 * Get the tracking page URL.
	 *
	 * @return string
	 */
	private function get_tracking_page_url() {
		global $wpdb;
		$page_id = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE '%[Sistema-Arte-Acompanhar%' LIMIT 1" );
		if ( $page_id ) {
			return get_permalink( $page_id );
		}
		return home_url( '/acompanhar-demandas/' );
	}

	/**
	 * Get the status label for a demand.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_status_label( $post_id ) {
		$terms = wp_get_post_terms( $post_id, self::STATUS_TAXONOMY );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return __( 'Sem status', 'sistema-arte' );
		}

		return $terms[0]->name;
	}

	/**
	 * Get the status slug for a demand.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_status_slug( $post_id ) {
		$terms = wp_get_post_terms( $post_id, self::STATUS_TAXONOMY );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return 'sem-status';
		}

		return $terms[0]->slug;
	}

	/**
	 * Get stored locations.
	 *
	 * @return string[]
	 */
	private function get_locations() {
		$this->maybe_seed_locations();

		$locations = get_option( self::OPTION_LOCATIONS, array() );

		if ( ! is_array( $locations ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'sanitize_text_field', $locations )
			)
		);
	}

	/**
	 * Get default requester name for the public form.
	 *
	 * @return string
	 */
	private function get_default_requester_name() {
		if ( ! empty( $_POST['arte_requester'] ) ) {
			return sanitize_text_field( wp_unslash( $_POST['arte_requester'] ) );
		}

		if ( ! is_user_logged_in() ) {
			return '';
		}

		$user = wp_get_current_user();

		if ( ! $user || 0 === (int) $user->ID ) {
			return '';
		}

		if ( ! empty( $user->display_name ) ) {
			return (string) $user->display_name;
		}

		if ( ! empty( $user->user_firstname ) || ! empty( $user->user_lastname ) ) {
			return trim( $user->user_firstname . ' ' . $user->user_lastname );
		}

		return (string) $user->user_login;
	}

	/**
	 * Render attachment links for all attachments of a demand.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function render_attachment_links( $post_id ) {
		$attachment_ids = $this->get_attachment_ids( $post_id );
		if ( empty( $attachment_ids ) ) {
			return;
		}
		?>
		<div class="arte-attachment-box">
			<strong><?php esc_html_e( 'Anexos:', 'sistema-arte' ); ?></strong>
			<?php foreach ( $attachment_ids as $attachment_id ) : ?>
				<?php
				$url = wp_get_attachment_url( $attachment_id );
				if ( ! $url ) {
					continue;
				}
				$filename = wp_basename( get_attached_file( $attachment_id ) );
				?>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer" class="arte-attachment-item">
					<?php echo $this->get_icon( 'paperclip' ); ?>
					<?php echo esc_html( $filename ? $filename : __( 'Abrir arquivo', 'sistema-arte' ) ); ?>
				</a>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Render attachment link block when available.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return void
	 */
	private function render_attachment_link( $attachment_id ) {
		if ( ! $attachment_id ) {
			return;
		}

		$url = wp_get_attachment_url( $attachment_id );

		if ( ! $url ) {
			return;
		}

		$filename = wp_basename( get_attached_file( $attachment_id ) );
		?>
		<div class="arte-attachment-box">
			<strong><?php esc_html_e( 'Anexo:', 'sistema-arte' ); ?></strong>
			<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer" class="arte-attachment-item">
				<?php echo $this->get_icon( 'paperclip' ); ?>
				<?php echo esc_html( $filename ? $filename : __( 'Abrir arquivo', 'sistema-arte' ) ); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Render admin notices.
	 *
	 * @return void
	 */
	private function render_admin_notice() {
		if ( empty( $_GET['arte_status'] ) ) {
			return;
		}

		$status = sanitize_text_field( wp_unslash( $_GET['arte_status'] ) );

		$messages = array(
			'locais_salvos'  => __( 'Lista de locais salva com sucesso.', 'sistema-arte' ),
			'reset_ok'       => __( 'Plugin restaurado para o estado inicial com sucesso.', 'sistema-arte' ),
			'reset_invalido' => __( 'Confirmação inválida. Nenhuma demanda foi apagada.', 'sistema-arte' ),
			'ok'             => __( 'Ação executada com sucesso.', 'sistema-arte' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = ( 'reset_invalido' === $status ) ? 'notice-error' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $messages[ $status ] ) . '</p></div>';
	}

	/**
	 * Build archive action URL.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_archive_url( $post_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'arte_archive_demanda',
					'post_id' => $post_id,
				),
				admin_url( 'admin-post.php' )
			),
			'arte_archive_demanda_' . $post_id
		);
	}

	/**
	 * Build restore action URL.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_restore_url( $post_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'arte_restore_demanda',
					'post_id' => $post_id,
				),
				admin_url( 'admin-post.php' )
			),
			'arte_restore_demanda_' . $post_id
		);
	}

	/**
	 * Expand accepted upload formats.
	 *
	 * @param array $mimes Existing MIME map.
	 * @return array
	 */
	public function allow_common_upload_types( $mimes ) {
		$mimes['txt']  = 'text/plain';
		$mimes['csv']  = 'text/csv';
		$mimes['xls']  = 'application/vnd.ms-excel';
		$mimes['xlsx'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
		$mimes['doc']  = 'application/msword';
		$mimes['docx'] = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
		$mimes['ppt']  = 'application/vnd.ms-powerpoint';
		$mimes['pptx'] = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
		$mimes['rar']  = 'application/vnd.rar';
		$mimes['psd']  = 'image/vnd.adobe.photoshop';
		$mimes['ai']   = 'application/postscript';
		$mimes['cdr']  = 'application/cdr';

		return $mimes;
	}

	/**
	 * Redirect back with a notice key.
	 *
	 * @param string $query_string Query fragment.
	 * @return void
	 */
	private function redirect_with_notice( $query_string ) {
		$url = wp_get_referer();

		if ( ! $url && ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$url = home_url( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}

		if ( ! $url ) {
			$url = home_url( '/' );
		}

		$url = remove_query_arg( 'arte_status', $url );

		if ( false !== strpos( $query_string, 'sucesso=demanda_editada' ) ) {
			$url = add_query_arg( 'arte_status', 'demanda_editada', $url );
		} elseif ( false !== strpos( $query_string, 'sucesso=1' ) ) {
			$url = add_query_arg( 'arte_status', 'sucesso', $url );
		} elseif ( false !== strpos( $query_string, 'campos_obrigatorios' ) ) {
			$url = add_query_arg( 'arte_status', 'campos_obrigatorios', $url );
		} elseif ( false !== strpos( $query_string, 'login_obrigatorio' ) ) {
			$url = add_query_arg( 'arte_status', 'login_obrigatorio', $url );
		} elseif ( false !== strpos( $query_string, 'permissao_negada' ) ) {
			$url = add_query_arg( 'arte_status', 'permissao_negada', $url );
		} elseif ( false !== strpos( $query_string, 'demanda_invalida' ) ) {
			$url = add_query_arg( 'arte_status', 'demanda_invalida', $url );
		} elseif ( false !== strpos( $query_string, 'demanda_nao_editavel' ) ) {
			$url = add_query_arg( 'arte_status', 'demanda_nao_editavel', $url );
		} elseif ( false !== strpos( $query_string, 'data_no_passado' ) ) {
			$url = add_query_arg( 'arte_status', 'data_no_passado', $url );
		} elseif ( false !== strpos( $query_string, 'arquivo_muito_grande' ) ) {
			$url = add_query_arg( 'arte_status', 'arquivo_muito_grande', $url );
		} else {
			$url = add_query_arg( 'arte_status', 'falha_ao_salvar', $url );
		}

		wp_safe_redirect( $url );
		exit;
	}
}

$GLOBALS['sistema_arte_plugin'] = new Sistema_Arte_Plugin();
$GLOBALS['sistema_arte_plugin']->init();
