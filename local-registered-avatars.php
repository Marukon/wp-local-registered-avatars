<?php
/**
 * Plugin Name: Local Registered Avatars
 * Description: 彻底移除 WordPress 对 Gravatar 等外部头像服务的依赖，仅为注册用户提供本地头像上传、多尺寸响应式加载与零请求矢量首字母兜底，不引入任何阻塞前端加载的外部 CSS/JS 文件。
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Local Web Tools
 * License: GPL-2.0-or-later
 * Text Domain: local-registered-avatars
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Local_Registered_Avatars {

	public const VERSION           = '1.0.0';
	public const META_KEY          = '_lra_avatar';
	public const OPTION_GUEST_MODE = 'lra_guest_mode';
	public const OPTION_EMPTY_MODE = 'lra_unassigned_mode';
	public const SIZES             = array( 96, 192, 384 );
	public const MAX_FILE_BYTES    = 2097152; // 2 MiB
	public const MAX_DIMENSION     = 4096;
	private const DISABLED_SENTINEL = '__LRA_AVATAR_DISABLED__';

	/** @var array<string, mixed> */
	private static $pending_errors = array();

	public static function init(): void {
		// 1. 彻底移除 Gravatar 域名预解析与外部请求
		add_filter( 'wp_resource_hints', array( __CLASS__, 'filter_resource_hints' ), 999, 2 );
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'filter_pre_get_avatar_data' ), 999, 2 );
		add_filter( 'get_avatar_data', array( __CLASS__, 'filter_get_avatar_data' ), 999, 2 );
		add_filter( 'get_avatar_url', array( __CLASS__, 'filter_get_avatar_url' ), PHP_INT_MAX, 3 );
		add_filter( 'pre_get_avatar', array( __CLASS__, 'filter_pre_get_avatar' ), 999, 3 );

		// 2. 前端极简内联样式（仅当隐藏访客头像时按需输出约 140 字节，零外部文件阻塞）
		add_action( 'wp_head', array( __CLASS__, 'render_frontend_inline_style' ), 99 );

		// 3. 后台讨论设置集成（复用原生“设置 → 讨论”，不新建多余菜单或资源）
		add_action( 'admin_init', array( __CLASS__, 'register_discussion_settings' ) );

		// 4. 注册用户个人资料头像上传与媒体库选择（仅在 profile.php / user-edit.php 生效）
		add_action( 'user_edit_form_tag', array( __CLASS__, 'add_multipart_enctype' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile_avatar_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile_avatar_field' ) );
		add_action( 'admin_footer-profile.php', array( __CLASS__, 'render_media_picker_dialog' ) );
		add_action( 'admin_footer-user-edit.php', array( __CLASS__, 'render_media_picker_dialog' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_avatar' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile_avatar' ) );
		add_action( 'user_profile_update_errors', array( __CLASS__, 'attach_profile_errors' ), 10, 3 );

		// 5. 删除用户时同步清理本地头像文件
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ) );
	}

	/**
	 * 移除 WordPress 默认添加的 Gravatar DNS 预解析/预连接。
	 *
	 * @param array<int, string|array<string, string>> $urls
	 * @return array<int, string|array<string, string>>
	 */
	public static function filter_resource_hints( $urls, $relation_type ): array {
		if ( ! is_array( $urls ) ) {
			return array();
		}
		if ( 'dns-prefetch' !== $relation_type && 'preconnect' !== $relation_type ) {
			return $urls;
		}

		return array_values(
			array_filter(
				$urls,
				static function ( $url ): bool {
					$href = is_array( $url ) ? ( $url['href'] ?? '' ) : (string) $url;
					return false === stripos( $href, 'gravatar.com' );
				}
			)
		);
	}

	/**
	 * 在核心构造 Gravatar URL 之前接管头像数据解析。
	 *
	 * @param array<string, mixed> $args
	 * @param mixed                $id_or_email
	 * @return array<string, mixed>
	 */
	public static function filter_pre_get_avatar_data( $args, $id_or_email ): array {
		if ( ! is_array( $args ) ) {
			$args = array();
		}
		$size = isset( $args['size'] ) ? max( 16, min( 512, (int) $args['size'] ) ) : 96;
		$args['size']   = $size;
		$args['width']  = isset( $args['width'] ) && $args['width'] ? (int) $args['width'] : $size;
		$args['height'] = isset( $args['height'] ) && $args['height'] ? (int) $args['height'] : $size;

		$user = self::resolve_registered_user( $id_or_email );

		if ( $user instanceof WP_User ) {
			$local = self::get_user_local_avatar_info( (int) $user->ID );
			if ( null !== $local ) {
				$best_url             = self::pick_url_for_size( $local, $size );
				$args['url']          = $best_url;
				$args['found_avatar'] = true;
				$args['_lra']         = array(
					'type'  => 'local',
					'user'  => $user,
					'local' => $local,
				);
				return $args;
			}

			$empty_mode = get_option( self::OPTION_EMPTY_MODE, 'monogram' );
			$svg_uri    = ( 'placeholder' === $empty_mode )
				? self::build_neutral_svg_data_uri()
				: self::build_monogram_svg_data_uri( $user );

			$args['url']          = $svg_uri;
			$args['found_avatar'] = true;
			$args['_lra']         = array(
				'type' => 'svg',
				'user' => $user,
			);
			return $args;
		}

		// 未注册用户（例如游客评论）：绝不查询或请求任何外部头像服务
		$guest_mode = get_option( self::OPTION_GUEST_MODE, 'hide' );
		if ( 'placeholder' === $guest_mode ) {
			$args['url']          = self::build_neutral_svg_data_uri();
			$args['found_avatar'] = true;
			$args['_lra']         = array( 'type' => 'guest_placeholder' );
			return $args;
		}

		// 使用占位标记跳过 WP 核心的 Gravatar URL 构造与 get_avatar_url 过滤器链
		$args['url']          = self::DISABLED_SENTINEL;
		$args['found_avatar'] = false;
		$args['_lra']         = array( 'type' => 'disabled' );
		return $args;
	}

	/**
	 * 将临时禁用的占位标记还原为空字符串。
	 *
	 * @param array<string, mixed> $args
	 * @param mixed                $id_or_email
	 * @return array<string, mixed>
	 */
	public static function filter_get_avatar_data( $args, $id_or_email ) {
		if ( is_array( $args ) && isset( $args['url'] ) && self::DISABLED_SENTINEL === $args['url'] ) {
			$args['url']          = '';
			$args['found_avatar'] = false;
		}
		return $args;
	}

	/**
	 * 兜底拦截任何残留的 Gravatar URL 或禁用标记。
	 *
	 * @param mixed $url
	 * @param mixed $id_or_email
	 * @param mixed $args
	 */
	public static function filter_get_avatar_url( $url, $id_or_email, $args ): string {
		$url = (string) $url;
		if ( '' === $url || self::DISABLED_SENTINEL === $url || false !== stripos( $url, 'gravatar.com' ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * 输出符合现代 Web 标准的本地头像 <img> 标签（或访客隐藏时返回空串）。
	 *
	 * @param string|null          $avatar
	 * @param mixed                $id_or_email
	 * @param array<string, mixed> $args
	 * @return string
	 */
	public static function filter_pre_get_avatar( $avatar, $id_or_email, $args ): string {
		if ( ! is_array( $args ) ) {
			$args = array();
		}
		if ( empty( $args['force_display'] ) && ! get_option( 'show_avatars' ) ) {
			return '';
		}

		$data = get_avatar_data( $id_or_email, $args );
		if ( empty( $data['found_avatar'] ) || empty( $data['url'] ) || is_wp_error( $data['url'] ) ) {
			return '';
		}

		$size   = isset( $data['size'] ) ? (int) $data['size'] : 96;
		$width  = isset( $data['width'] ) && $data['width'] ? (int) $data['width'] : $size;
		$height = isset( $data['height'] ) && $data['height'] ? (int) $data['height'] : $size;

		$classes = array( 'avatar', 'avatar-' . $size, 'photo', 'lra-avatar' );
		if ( ! empty( $data['class'] ) ) {
			if ( is_array( $data['class'] ) ) {
				$classes = array_merge( $classes, $data['class'] );
			} elseif ( is_string( $data['class'] ) ) {
				$classes = array_merge( $classes, preg_split( '/\s+/', trim( $data['class'] ) ) ?: array() );
			}
		}
		$classes = array_unique( array_filter( array_map( 'sanitize_html_class', $classes ) ) );

		$alt = isset( $data['alt'] ) ? (string) $data['alt'] : '';
		if ( '' === $alt && isset( $data['_lra']['user'] ) && $data['_lra']['user'] instanceof WP_User ) {
			$alt = $data['_lra']['user']->display_name;
		}

		$src_url = (string) $data['url'];
		$is_data = 0 === strpos( $src_url, 'data:image/svg+xml,' );
		$src_attr = $is_data ? esc_attr( $src_url ) : esc_url( $src_url );

		$attrs = array(
			'alt'      => esc_attr( $alt ),
			'src'      => $src_attr,
			'class'    => esc_attr( implode( ' ', $classes ) ),
			'width'    => (string) $width,
			'height'   => (string) $height,
			'decoding' => esc_attr( ! empty( $data['decoding'] ) ? (string) $data['decoding'] : 'async' ),
		);

		// 响应式 srcset + sizes（仅针对本地上传的多尺寸位图）
		if ( isset( $data['_lra']['type'], $data['_lra']['local'] ) && 'local' === $data['_lra']['type'] ) {
			$srcset = self::build_srcset( $data['_lra']['local'] );
			if ( '' !== $srcset ) {
				$attrs['srcset'] = esc_attr( $srcset );
				$attrs['sizes']  = esc_attr( $width . 'px' );
			}
		}

		// 遵循现代资源优先级准则：默认对评论等非首屏头像使用 loading="lazy"，不与 fetchpriority="high" 或 "low" 混用
		$loading = isset( $data['loading'] ) && in_array( $data['loading'], array( 'lazy', 'eager' ), true )
			? (string) $data['loading']
			: 'lazy';
		$attrs['loading'] = $loading;

		if ( isset( $data['fetchpriority'] ) && in_array( $data['fetchpriority'], array( 'high', 'low' ), true ) ) {
			if ( 'lazy' !== $loading ) {
				$attrs['fetchpriority'] = (string) $data['fetchpriority'];
			}
		}

		$attr_html = '';
		foreach ( $attrs as $key => $val ) {
			$attr_html .= ' ' . $key . '="' . $val . '"';
		}

		$extra = ! empty( $data['extra_attr'] ) ? ' ' . trim( (string) $data['extra_attr'] ) : '';
		return '<img' . $attr_html . $extra . '>';
	}

	/**
	 * 访客隐藏头像模式下，输出极小内联样式折叠空头像容器（如 Argon 评论左侧列），零阻塞外部请求。
	 */
	public static function render_frontend_inline_style(): void {
		if ( is_admin() || 'hide' !== get_option( self::OPTION_GUEST_MODE, 'hide' ) ) {
			return;
		}
		if ( ! is_singular() ) {
			return;
		}
		echo '<style id="lra-avatar-layout">.comment-item-avatar:empty{display:none}.comment-item-left-wrapper:has(>.comment-item-avatar:empty):not(:has(.comment-upvote)){display:none}</style>' . "\n";
	}

	/**
	 * 严格解析已注册用户。对评论对象仅认 user_id > 0，绝不按访客填写的邮箱反查注册用户（防止邮箱冒充）。
	 *
	 * @param mixed $id_or_email
	 */
	public static function resolve_registered_user( $id_or_email ): ?WP_User {
		if ( $id_or_email instanceof WP_User ) {
			return $id_or_email->ID > 0 ? $id_or_email : null;
		}

		if ( $id_or_email instanceof WP_Comment ) {
			$uid = (int) $id_or_email->user_id;
			if ( $uid <= 0 ) {
				return null;
			}
			$user = get_userdata( $uid );
			return $user instanceof WP_User ? $user : null;
		}

		if ( $id_or_email instanceof WP_Post ) {
			$uid = (int) $id_or_email->post_author;
			if ( $uid <= 0 ) {
				return null;
			}
			$user = get_userdata( $uid );
			return $user instanceof WP_User ? $user : null;
		}

		if ( is_numeric( $id_or_email ) ) {
			$uid = (int) $id_or_email;
			if ( $uid <= 0 ) {
				return null;
			}
			$user = get_userdata( $uid );
			return $user instanceof WP_User ? $user : null;
		}

		if ( is_string( $id_or_email ) && '' !== $id_or_email && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
			return $user instanceof WP_User ? $user : null;
		}

		return null;
	}

	/**
	 * 获取已验证存在磁盘文件的用户本地头像信息。
	 *
	 * @return array{urls: array<int, string>, updated: int}|null
	 */
	private static function get_user_local_avatar_info( int $user_id ): ?array {
		$meta = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			return null;
		}

		$paths = self::get_avatar_storage_paths();
		$urls  = array();
		$ver   = isset( $meta['updated'] ) ? (int) $meta['updated'] : 0;

		foreach ( $meta['sizes'] as $dim => $filename ) {
			$dim      = (int) $dim;
			$filename = sanitize_file_name( (string) $filename );
			if ( '' === $filename ) {
				continue;
			}
			$full_path = $paths['basedir'] . '/' . $filename;
			if ( is_file( $full_path ) ) {
				$url = $paths['baseurl'] . '/' . rawurlencode( $filename );
				if ( $ver > 0 ) {
					$url .= '?v=' . $ver;
				}
				$urls[ $dim ] = $url;
			}
		}

		if ( empty( $urls ) ) {
			return null;
		}

		ksort( $urls, SORT_NUMERIC );
		return array(
			'urls'    => $urls,
			'updated' => $ver,
		);
	}

	/**
	 * @param array{urls: array<int, string>, updated: int} $local
	 */
	private static function pick_url_for_size( array $local, int $requested_size ): string {
		$target = $requested_size * 2; // 默认优先匹配 2x 清晰度的小尺寸文件
		foreach ( $local['urls'] as $dim => $url ) {
			if ( $dim >= $target ) {
				return $url;
			}
		}
		return (string) end( $local['urls'] );
	}

	/**
	 * @param array{urls: array<int, string>, updated: int} $local
	 */
	private static function build_srcset( array $local ): string {
		if ( count( $local['urls'] ) < 2 ) {
			return '';
		}
		$parts = array();
		foreach ( $local['urls'] as $dim => $url ) {
			$parts[] = $url . ' ' . $dim . 'w';
		}
		return implode( ', ', $parts );
	}

	/**
	 * 生成零外部请求的本地 SVG 首字母头像 Data URI（已注册但未上传图片时使用）。
	 */
	private static function build_monogram_svg_data_uri( WP_User $user ): string {
		$palette = array(
			'#3b5bdb', '#1c7ed6', '#0c8599', '#099268',
			'#2b8a3e', '#5c940d', '#d9480f', '#c92a2a',
			'#a61e4d', '#862e9c', '#5f3dc4', '#495057',
		);
		$bg = $palette[ (int) $user->ID % count( $palette ) ];

		$name = trim( (string) $user->display_name );
		if ( '' === $name ) {
			$name = trim( (string) $user->user_login );
		}
		if ( '' === $name ) {
			$initial = 'U';
		} elseif ( function_exists( 'mb_substr' ) && function_exists( 'mb_strtoupper' ) ) {
			$initial = mb_strtoupper( mb_substr( $name, 0, 1, 'UTF-8' ), 'UTF-8' );
		} else {
			$initial = strtoupper( substr( $name, 0, 1 ) );
		}

		$safe_char = htmlspecialchars( $initial, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 96 96">'
			. '<rect width="96" height="96" rx="48" fill="' . $bg . '"/>'
			. '<text x="50%" y="52%" dominant-baseline="central" text-anchor="middle" fill="#ffffff" '
			. 'font-family="system-ui,-apple-system,sans-serif" font-size="44" font-weight="600">'
			. $safe_char . '</text></svg>';

		return 'data:image/svg+xml,' . rawurlencode( $svg );
	}

	/**
	 * 生成中性纯矢量占位图标 Data URI（零文件请求）。
	 */
	private static function build_neutral_svg_data_uri(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 96 96">'
			. '<rect width="96" height="96" rx="48" fill="#dee2e6"/>'
			. '<circle cx="48" cy="36" r="16" fill="#868e96"/>'
			. '<path d="M20 82c0-14 12.5-24 28-24s28 10 28 24" fill="#868e96"/>'
			. '</svg>';
		return 'data:image/svg+xml,' . rawurlencode( $svg );
	}

	/**
	 * 在“设置 → 讨论”注册插件选项。
	 */
	public static function register_discussion_settings(): void {
		register_setting(
			'discussion',
			self::OPTION_GUEST_MODE,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ): string {
					return in_array( $value, array( 'hide', 'placeholder' ), true ) ? $value : 'hide';
				},
				'default'           => 'hide',
			)
		);

		register_setting(
			'discussion',
			self::OPTION_EMPTY_MODE,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ): string {
					return in_array( $value, array( 'monogram', 'placeholder' ), true ) ? $value : 'monogram';
				},
				'default'           => 'monogram',
			)
		);

		add_settings_field(
			'lra_guest_mode_field',
			'本地头像：访客策略',
			array( __CLASS__, 'render_guest_mode_setting' ),
			'discussion',
			'avatars'
		);

		add_settings_field(
			'lra_unassigned_mode_field',
			'本地头像：注册用户默认样式',
			array( __CLASS__, 'render_unassigned_mode_setting' ),
			'discussion',
			'avatars'
		);
	}

	public static function render_guest_mode_setting(): void {
		$current = get_option( self::OPTION_GUEST_MODE, 'hide' );
		?>
		<fieldset>
			<legend class="screen-reader-text">访客头像策略</legend>
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_GUEST_MODE ); ?>" value="hide" <?php checked( $current, 'hide' ); ?>>
				仅注册用户显示头像（未注册访客不输出头像）
			</label><br>
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_GUEST_MODE ); ?>" value="placeholder" <?php checked( $current, 'placeholder' ); ?>>
				访客显示内置中性矢量占位图（纯本地内联 SVG，零网络请求）
			</label>
		</fieldset>
		<?php
	}

	public static function render_unassigned_mode_setting(): void {
		$current = get_option( self::OPTION_EMPTY_MODE, 'monogram' );
		?>
		<fieldset>
			<legend class="screen-reader-text">注册用户未上传头像时的默认样式</legend>
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_EMPTY_MODE ); ?>" value="monogram" <?php checked( $current, 'monogram' ); ?>>
				本地内联 SVG 首字母头像（依据用户昵称与 ID 生成）
			</label><br>
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_EMPTY_MODE ); ?>" value="placeholder" <?php checked( $current, 'placeholder' ); ?>>
				本地内联 SVG 中性剪影图标
			</label>
		</fieldset>
		<?php
	}

	/**
	 * 为用户个人资料表单注入 multipart/form-data（原生表单上传，无需 wp.media 重型脚本）。
	 */
	public static function add_multipart_enctype(): void {
		echo ' enctype="multipart/form-data"';
	}

	/**
	 * 渲染个人资料页本地头像上传与媒体库选择组件（零外部 CSS/JS 文件，按需内联且无阻塞）。
	 */
	public static function render_profile_avatar_field( $user ): void {
		if ( ! ( $user instanceof WP_User ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}

		$local        = self::get_user_local_avatar_info( (int) $user->ID );
		$has_local    = null !== $local;
		$can_media    = current_user_can( 'upload_files' );
		$preview_html = get_avatar( $user->ID, 96, '', $user->display_name, array( 'loading' => 'eager' ) );
		?>
		<h2>本地头像（仅注册用户）</h2>
		<?php wp_nonce_field( 'lra_save_avatar_' . $user->ID, 'lra_avatar_nonce' ); ?>
		<input type="hidden" id="lra-media-id" name="lra_media_attachment_id" value="">
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="lra-avatar-file">上传或选择本地头像</label></th>
				<td>
					<div class="lra-profile-box">
						<div class="lra-preview-wrap" id="lra-preview-wrap">
							<?php echo $preview_html; ?>
						</div>
						<div class="lra-controls">
							<div class="lra-input-row">
								<input
									type="file"
									id="lra-avatar-file"
									name="lra_avatar_file"
									accept="image/webp,image/avif,image/jpeg,image/png"
									aria-describedby="lra-avatar-help lra-avatar-status"
								>
								<?php if ( $can_media ) : ?>
									<button
										type="button"
										id="lra-open-media"
										class="button button-secondary"
										data-rest-url="<?php echo esc_attr( rest_url( 'wp/v2/media' ) ); ?>"
										data-rest-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
									>从媒体库选择</button>
								<?php endif; ?>
							</div>
							<div class="lra-actions">
								<button type="button" id="lra-reset-pick" class="button" hidden>取消本次选择</button>
								<?php if ( $has_local ) : ?>
									<label class="lra-remove-label" for="lra-remove-avatar">
										<input type="checkbox" id="lra-remove-avatar" name="lra_remove_avatar" value="1">
										移除当前本地头像（恢复默认矢量首字母）
									</label>
								<?php endif; ?>
							</div>
							<p id="lra-avatar-help" class="description">
								支持 WebP、AVIF、JPG、PNG 格式，文件不超过 2 MB；保存后将自动居中裁剪为正方形并生成多倍清晰度本地文件（仅限注册用户，完全不经过 Gravatar）。
							</p>
							<p id="lra-avatar-status" class="lra-status" role="status" aria-live="polite"></p>
						</div>
					</div>
				</td>
			</tr>
		</table>
		<style>
			.lra-profile-box { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 1rem; }
			.lra-preview-wrap img { border-radius: 50%; object-fit: cover; border: 1px solid #8c8f94; display: block; }
			.lra-controls { display: flex; flex-direction: column; gap: 0.625rem; max-width: 36rem; }
			.lra-input-row { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; }
			.lra-controls input[type="file"] { min-height: 44px; padding: 0.5rem 0; }
			.lra-controls .button { min-height: 40px; }
			.lra-controls input:focus-visible, .lra-controls button:focus-visible { outline: 2px solid #2271b1; outline-offset: 2px; }
			.lra-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; }
			.lra-remove-label { display: inline-flex; align-items: center; gap: 0.375rem; min-height: 44px; cursor: pointer; }
			.lra-status { margin: 0; font-weight: 600; color: #1d2327; }
			.lra-status[data-error="true"] { color: #b32d2e; }
		</style>
		<script type="module">
			const fileInput = document.getElementById('lra-avatar-file');
			const mediaIdInput = document.getElementById('lra-media-id');
			const openMediaBtn = document.getElementById('lra-open-media');
			const previewWrap = document.getElementById('lra-preview-wrap');
			const resetBtn = document.getElementById('lra-reset-pick');
			const removeChk = document.getElementById('lra-remove-avatar');
			const statusEl = document.getElementById('lra-avatar-status');

			if (fileInput && mediaIdInput && previewWrap && resetBtn && statusEl) {
				const maxBytes = <?php echo (int) self::MAX_FILE_BYTES; ?>;
				const allowedTypes = new Set(['image/webp', 'image/avif', 'image/jpeg', 'image/png']);
				const originalImg = previewWrap.querySelector('img');
				const originalSrc = originalImg ? originalImg.getAttribute('src') : '';
				const originalSrcset = originalImg ? originalImg.getAttribute('srcset') : '';
				let activeObjectUrl = '';

				const clearPreviewUrl = () => {
					if (activeObjectUrl) {
						URL.revokeObjectURL(activeObjectUrl);
						activeObjectUrl = '';
					}
				};

				const restoreOriginal = () => {
					clearPreviewUrl();
					fileInput.value = '';
					mediaIdInput.value = '';
					fileInput.setCustomValidity('');
					fileInput.removeAttribute('aria-invalid');
					resetBtn.hidden = true;
					if (originalImg && originalSrc) {
						originalImg.setAttribute('src', originalSrc);
						if (originalSrcset) {
							originalImg.setAttribute('srcset', originalSrcset);
						}
					}
				};

				fileInput.addEventListener('change', () => {
					clearPreviewUrl();
					const file = fileInput.files && fileInput.files[0];
					if (!file) {
						if (!mediaIdInput.value) {
							restoreOriginal();
							statusEl.textContent = '';
							statusEl.removeAttribute('data-error');
						}
						return;
					}

					mediaIdInput.value = '';

					if (file.type && !allowedTypes.has(file.type)) {
						const msg = '仅支持 WebP、AVIF、JPG 或 PNG 图片。';
						fileInput.setCustomValidity(msg);
						fileInput.setAttribute('aria-invalid', 'true');
						statusEl.textContent = msg;
						statusEl.dataset.error = 'true';
						resetBtn.hidden = false;
						return;
					}

					if (file.size > maxBytes) {
						const msg = '文件超过 2 MB 上限，请压缩后再试。';
						fileInput.setCustomValidity(msg);
						fileInput.setAttribute('aria-invalid', 'true');
						statusEl.textContent = msg;
						statusEl.dataset.error = 'true';
						resetBtn.hidden = false;
						return;
					}

					fileInput.setCustomValidity('');
					fileInput.removeAttribute('aria-invalid');
					activeObjectUrl = URL.createObjectURL(file);
					if (originalImg) {
						originalImg.removeAttribute('srcset');
						originalImg.setAttribute('src', activeObjectUrl);
					}
					if (removeChk) {
						removeChk.checked = false;
					}
					resetBtn.hidden = false;
					statusEl.removeAttribute('data-error');
					statusEl.textContent = '已选择本地上传预览，请点击页面底部的“更新个人资料”保存。';
				});

				resetBtn.addEventListener('click', () => {
					restoreOriginal();
					statusEl.removeAttribute('data-error');
					statusEl.textContent = '已取消选择，保留原有头像。';
				});

				if (openMediaBtn) {
					const dialog = document.getElementById('lra-media-dialog');
					const closeBtn = document.getElementById('lra-dialog-close');
					const searchInput = document.getElementById('lra-media-search');
					const searchBtn = document.getElementById('lra-media-search-btn');
					const gridEl = document.getElementById('lra-media-grid');
					const dialogStatusEl = document.getElementById('lra-dialog-status');
					const loadMoreBtn = document.getElementById('lra-media-more');
					const restUrl = openMediaBtn.dataset.restUrl || '';
					const restNonce = openMediaBtn.dataset.restNonce || '';

					let currentPage = 1;
					let totalPages = 1;
					let currentQuery = '';
					let hasLoadedOnce = false;
					let isFetching = false;

					const fetchMedia = async (page = 1, append = false) => {
						if (!restUrl || isFetching || !gridEl || !dialogStatusEl || !loadMoreBtn) return;
						isFetching = true;
						dialogStatusEl.textContent = '正在加载媒体库图片…';
						loadMoreBtn.disabled = true;

						try {
							const endpoint = new URL(restUrl, window.location.origin);
							endpoint.searchParams.set('media_type', 'image');
							endpoint.searchParams.set('per_page', '24');
							endpoint.searchParams.set('page', String(page));
							if (currentQuery) {
								endpoint.searchParams.set('search', currentQuery);
							}

							const resp = await fetch(endpoint.toString(), {
								headers: { 'X-WP-Nonce': restNonce },
								credentials: 'same-origin',
							});
							if (!resp.ok) {
								throw new Error('HTTP ' + resp.status);
							}

							totalPages = Math.max(1, Number(resp.headers.get('X-WP-TotalPages') || '1'));
							currentPage = page;
							const items = await resp.json();

							if (!append) {
								gridEl.replaceChildren();
							}

							const supportedMimes = new Set(['image/webp', 'image/avif', 'image/jpeg', 'image/png']);
							let renderedCount = 0;

							for (const item of items) {
								if (item.mime_type && !supportedMimes.has(item.mime_type)) continue;
								const sizes = item.media_details && item.media_details.sizes ? item.media_details.sizes : {};
								const thumb = (sizes.thumbnail && sizes.thumbnail.source_url)
									|| (sizes.medium && sizes.medium.source_url)
									|| item.source_url;
								if (!thumb) continue;

								const btn = document.createElement('button');
								btn.type = 'button';
								btn.className = 'lra-media-item';
								btn.dataset.id = String(item.id);
								btn.dataset.url = thumb;
								btn.setAttribute('aria-pressed', mediaIdInput.value === String(item.id) ? 'true' : 'false');

								const img = document.createElement('img');
								img.src = thumb;
								img.width = 96;
								img.height = 96;
								img.loading = 'lazy';
								img.decoding = 'async';
								img.alt = item.alt_text || (item.title && item.title.rendered) || ('媒体 #' + item.id);

								const label = document.createElement('span');
								label.className = 'lra-media-name';
								label.textContent = (item.title && item.title.rendered) ? item.title.rendered : ('#' + item.id);

								btn.append(img, label);
								gridEl.append(btn);
								renderedCount++;
							}

							hasLoadedOnce = true;
							loadMoreBtn.hidden = currentPage >= totalPages;
							loadMoreBtn.disabled = false;
							if (!append && renderedCount === 0) {
								dialogStatusEl.textContent = '媒体库中没有匹配的 JPG/PNG/WebP/AVIF 图片。';
							} else {
								dialogStatusEl.textContent = '';
							}
						} catch (err) {
							dialogStatusEl.textContent = '加载媒体库失败，请稍后重试。';
							loadMoreBtn.disabled = false;
						} finally {
							isFetching = false;
						}
					};

					if (dialog) {
						if (!('closedBy' in HTMLDialogElement.prototype)) {
							const outside = (e) => {
								const r = dialog.getBoundingClientRect();
								return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
							};
							let pressedOutside = false;
							dialog.addEventListener('pointerdown', (e) => { pressedOutside = outside(e); });
							dialog.addEventListener('pointerup', (e) => { if (pressedOutside && outside(e)) dialog.close(); });
						}

						dialog.addEventListener('close', () => {
							dialog.returnValue = '';
						});

						openMediaBtn.addEventListener('click', () => {
							dialog.showModal();
							if (!hasLoadedOnce) {
								fetchMedia(1, false);
							}
						});

						if (closeBtn) {
							closeBtn.addEventListener('click', () => dialog.close());
						}

						if (searchBtn && searchInput) {
							const runSearch = () => {
								currentQuery = searchInput.value.trim();
								fetchMedia(1, false);
							};
							searchBtn.addEventListener('click', runSearch);
							searchInput.addEventListener('keydown', (e) => {
								if ('Enter' === e.key && !e.isComposing) {
									e.preventDefault();
									runSearch();
								}
							});
						}

						if (loadMoreBtn) {
							loadMoreBtn.addEventListener('click', () => {
								if (currentPage < totalPages) {
									fetchMedia(currentPage + 1, true);
								}
							});
						}

						if (gridEl) {
							gridEl.addEventListener('click', (e) => {
								const itemBtn = e.target instanceof Element ? e.target.closest('.lra-media-item') : null;
								if (!itemBtn) return;

								clearPreviewUrl();
								fileInput.value = '';
								fileInput.setCustomValidity('');
								fileInput.removeAttribute('aria-invalid');

								mediaIdInput.value = itemBtn.dataset.id || '';
								if (originalImg && itemBtn.dataset.url) {
									originalImg.removeAttribute('srcset');
									originalImg.setAttribute('src', itemBtn.dataset.url);
								}
								if (removeChk) {
									removeChk.checked = false;
								}
								for (const b of gridEl.querySelectorAll('.lra-media-item[aria-pressed="true"]')) {
									b.setAttribute('aria-pressed', 'false');
								}
								itemBtn.setAttribute('aria-pressed', 'true');
								resetBtn.hidden = false;
								statusEl.removeAttribute('data-error');
								statusEl.textContent = '已从媒体库选择头像预览，请点击页面底部的“更新个人资料”保存。';
								dialog.close('selected');
							});
						}
					}
				}
			}
		</script>
		<?php
	}

	/**
	 * 在个人资料页页脚输出原生 <dialog> 媒体库选择器（位于外层 #your-profile 表单之外，避免嵌套表单并实现零阻塞按需加载）。
	 */
	public static function render_media_picker_dialog(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		?>
		<dialog id="lra-media-dialog" class="lra-dialog" closedby="any" aria-labelledby="lra-dialog-title">
			<div class="lra-dialog-header">
				<h2 id="lra-dialog-title">从媒体库选择头像</h2>
				<button type="button" id="lra-dialog-close" class="button" aria-label="关闭媒体库窗口">关闭</button>
			</div>
			<search class="lra-dialog-search">
				<label for="lra-media-search" class="screen-reader-text">搜索媒体库图片</label>
				<input
					type="search"
					id="lra-media-search"
					placeholder="搜索图片标题或文件名…"
					autocorrect="off"
					autocapitalize="none"
					spellcheck="false"
					autofocus
				>
				<button type="button" id="lra-media-search-btn" class="button">搜索</button>
			</search>
			<p id="lra-dialog-status" class="lra-dialog-status" role="status" aria-live="polite"></p>
			<div id="lra-media-grid" class="lra-media-grid"></div>
			<div class="lra-dialog-footer">
				<button type="button" id="lra-media-more" class="button" hidden>加载更多</button>
			</div>
		</dialog>
		<style>
			.lra-dialog[open] {
				display: flex;
				flex-direction: column;
				gap: 0.75rem;
				width: min(720px, calc(100vw - 2rem));
				max-height: min(80vh, 680px);
				padding: 1.25rem;
				border: 1px solid #8c8f94;
				border-radius: 8px;
				background: #fff;
				color: #1d2327;
				box-sizing: border-box;
			}
			.lra-dialog:modal { overscroll-behavior: contain; }
			.lra-dialog::backdrop {
				overflow: hidden;
				overscroll-behavior: contain;
				background-color: rgba(0, 0, 0, 0.5);
			}
			.lra-dialog-header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
			.lra-dialog-header h2 { margin: 0; font-size: 1.125rem; }
			.lra-dialog-search { display: flex; gap: 0.5rem; }
			.lra-dialog-search input[type="search"] { flex: 1; min-height: 40px; padding: 0 0.75rem; }
			.lra-dialog-status { margin: 0; color: #50575e; min-height: 1.25rem; }
			.lra-media-grid {
				display: grid;
				grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
				gap: 0.75rem;
				overflow-y: auto;
				padding: 0.25rem;
			}
			.lra-media-item {
				display: flex;
				flex-direction: column;
				align-items: center;
				gap: 0.375rem;
				padding: 0.5rem;
				border: 2px solid #dcdcde;
				border-radius: 6px;
				background: #f6f7f7;
				cursor: pointer;
				text-align: center;
			}
			.lra-media-item:hover { border-color: #2271b1; }
			.lra-media-item[aria-pressed="true"] { border-color: #2271b1; background: #f0f6fc; }
			.lra-media-item:focus-visible, .lra-dialog button:focus-visible, .lra-dialog input:focus-visible {
				outline: 2px solid #2271b1;
				outline-offset: 2px;
			}
			.lra-media-item img { width: 96px; height: 96px; object-fit: cover; border-radius: 4px; display: block; }
			.lra-media-name { font-size: 0.75rem; line-height: 1.3; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #1d2327; }
			.lra-dialog-footer { display: flex; justify-content: center; }
		</style>
		<?php
	}

	/**
	 * 保存上传的本地头像或移除现有头像。
	 */
	public static function save_profile_avatar( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( empty( $_POST['lra_avatar_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lra_avatar_nonce'] ) ), 'lra_save_avatar_' . $user_id ) ) {
			return;
		}

		// 处理移除请求
		if ( ! empty( $_POST['lra_remove_avatar'] ) ) {
			self::delete_user_avatar_files( $user_id );
			delete_user_meta( $user_id, self::META_KEY );
		}

		// 处理直接文件上传；未上传文件时再检查是否从媒体库选择了图片
		if ( empty( $_FILES['lra_avatar_file'] ) || empty( $_FILES['lra_avatar_file']['name'] ) ) {
			if ( ! empty( $_POST['lra_media_attachment_id'] ) ) {
				self::save_avatar_from_media_library( $user_id, (int) $_POST['lra_media_attachment_id'] );
			}
			return;
		}

		$file = $_FILES['lra_avatar_file'];
		if ( ! isset( $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			self::$pending_errors[] = '头像上传失败（错误码：' . (int) ( $file['error'] ?? -1 ) . '）。';
			return;
		}

		if ( empty( $file['size'] ) || (int) $file['size'] > self::MAX_FILE_BYTES ) {
			self::$pending_errors[] = '头像文件不能超过 2 MB。';
			return;
		}

		$allowed_mimes = array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'avif'         => 'image/avif',
		);

		$checked = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $allowed_mimes );
		if ( empty( $checked['type'] ) || ! in_array( $checked['type'], $allowed_mimes, true ) ) {
			self::$pending_errors[] = '不支持的图片格式，请上传 WebP、AVIF、JPG 或 PNG。';
			return;
		}

		$img_info = wp_getimagesize( $file['tmp_name'] );
		if ( ! is_array( $img_info ) || empty( $img_info[0] ) || empty( $img_info[1] ) ) {
			self::$pending_errors[] = '无法读取图片尺寸，请确认文件未损坏。';
			return;
		}
		if ( $img_info[0] > self::MAX_DIMENSION || $img_info[1] > self::MAX_DIMENSION ) {
			self::$pending_errors[] = '图片像素尺寸过大（单边上限 4096px）。';
			return;
		}

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$paths = self::get_avatar_storage_paths();
		if ( ! wp_mkdir_p( $paths['basedir'] ) ) {
			self::$pending_errors[] = '无法创建本地头像目录，请检查 uploads 写入权限。';
			return;
		}
		self::ensure_directory_index( $paths['basedir'] );

		// 临时将上传目录切换到 local-avatars，交由 WP 核心做安全文件写入
		$dir_filter = static function ( array $upload ) use ( $paths ): array {
			$upload['path']   = $paths['basedir'];
			$upload['url']    = $paths['baseurl'];
			$upload['subdir'] = '';
			return $upload;
		};

		add_filter( 'upload_dir', $dir_filter );
		$uploaded = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'mimes'                    => $allowed_mimes,
				'unique_filename_callback' => static function ( $dir, $name, $ext ): string {
					return 'tmp-' . wp_generate_password( 12, false, false ) . $ext;
				},
			)
		);
		remove_filter( 'upload_dir', $dir_filter );

		if ( ! is_array( $uploaded ) || ! empty( $uploaded['error'] ) || empty( $uploaded['file'] ) ) {
			self::$pending_errors[] = '保存临时上传文件失败：' . (string) ( $uploaded['error'] ?? '未知错误' );
			return;
		}

		$temp_path = (string) $uploaded['file'];
		$generated = self::generate_avatar_variants( $user_id, $temp_path, (string) $checked['type'], $paths['basedir'] );

		// 无论成功与否都移除原始临时文件（完成重编码剥离 EXIF）
		wp_delete_file( $temp_path );

		if ( is_wp_error( $generated ) ) {
			self::$pending_errors[] = $generated->get_error_message();
			return;
		}

		// 清理旧版本文件并写入新元数据
		self::delete_user_avatar_files( $user_id );
		update_user_meta( $user_id, self::META_KEY, $generated );
	}

	/**
	 * 从 WordPress 媒体库已有图片附件生成本地多尺寸正方形头像（不修改或删除原媒体库文件）。
	 */
	private static function save_avatar_from_media_library( int $user_id, int $attachment_id ): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			self::$pending_errors[] = '当前账号无权访问媒体库选择头像。';
			return;
		}
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			self::$pending_errors[] = '所选媒体库项目不是有效的图片。';
			return;
		}

		$source_path = get_attached_file( $attachment_id );
		if ( empty( $source_path ) || ! is_file( $source_path ) ) {
			self::$pending_errors[] = '找不到所选媒体库图片的本地文件。';
			return;
		}

		$source_mime = (string) get_post_mime_type( $attachment_id );
		$allowed     = array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif' );
		if ( ! in_array( $source_mime, $allowed, true ) ) {
			self::$pending_errors[] = '所选媒体库图片格式不受支持，请选择 WebP、AVIF、JPG 或 PNG。';
			return;
		}

		$img_info = wp_getimagesize( $source_path );
		if ( ! is_array( $img_info ) || empty( $img_info[0] ) || empty( $img_info[1] ) ) {
			self::$pending_errors[] = '无法读取所选媒体库图片尺寸。';
			return;
		}
		if ( $img_info[0] > self::MAX_DIMENSION || $img_info[1] > self::MAX_DIMENSION ) {
			self::$pending_errors[] = '所选图片像素尺寸过大（单边上限 4096px）。';
			return;
		}

		$paths = self::get_avatar_storage_paths();
		if ( ! wp_mkdir_p( $paths['basedir'] ) ) {
			self::$pending_errors[] = '无法创建本地头像目录，请检查 uploads 写入权限。';
			return;
		}
		self::ensure_directory_index( $paths['basedir'] );

		$generated = self::generate_avatar_variants( $user_id, $source_path, $source_mime, $paths['basedir'], $attachment_id );
		if ( is_wp_error( $generated ) ) {
			self::$pending_errors[] = $generated->get_error_message();
			return;
		}

		self::delete_user_avatar_files( $user_id );
		update_user_meta( $user_id, self::META_KEY, $generated );
	}

	/**
	 * @param WP_Error $errors
	 */
	public static function attach_profile_errors( $errors, $update, $user ): void {
		if ( ! ( $errors instanceof WP_Error ) ) {
			return;
		}
		foreach ( self::$pending_errors as $idx => $message ) {
			$errors->add( 'lra_avatar_error_' . $idx, $message );
		}
		self::$pending_errors = array();
	}

	public static function on_delete_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			self::delete_user_avatar_files( $user_id );
		}
	}

	/**
	 * 生成多尺寸居中裁剪正方形本地头像（优先 WebP，保留透明通道并自动剥离 EXIF）。
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function generate_avatar_variants( int $user_id, string $source_path, string $source_mime, string $basedir, int $attachment_id = 0 ) {
		$token = wp_generate_password( 10, false, false );
		$sizes = array();

		$editor = wp_get_image_editor( $source_path );
		if ( is_wp_error( $editor ) ) {
			return new WP_Error( 'lra_editor_unavailable', '服务器缺少图像处理扩展（GD/Imagick），无法裁剪本地头像。' );
		}

		$target_mime = 'image/webp';
		$target_ext  = 'webp';
		if ( ! $editor->supports_mime_type( 'image/webp' ) ) {
			if ( 'image/png' === $source_mime ) {
				$target_mime = 'image/png';
				$target_ext  = 'png';
			} else {
				$target_mime = 'image/jpeg';
				$target_ext  = 'jpg';
			}
		}

		foreach ( self::SIZES as $dim ) {
			$variant_editor = wp_get_image_editor( $source_path );
			if ( is_wp_error( $variant_editor ) ) {
				continue;
			}
			$variant_editor->set_quality( 85 );
			$resized = $variant_editor->resize( $dim, $dim, true );
			if ( is_wp_error( $resized ) ) {
				continue;
			}

			$filename  = sprintf( 'u%d-%s-%d.%s', $user_id, $token, $dim, $target_ext );
			$dest_path = $basedir . '/' . $filename;
			$saved     = $variant_editor->save( $dest_path, $target_mime );

			if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && is_file( $saved['path'] ) ) {
				$sizes[ $dim ] = basename( (string) $saved['path'] );
			}
		}

		if ( empty( $sizes ) ) {
			return new WP_Error( 'lra_resize_failed', '生成多尺寸本地头像失败，请换一张图片重试。' );
		}

		$meta = array(
			'token'   => $token,
			'ext'     => $target_ext,
			'sizes'   => $sizes,
			'updated' => time(),
		);
		if ( $attachment_id > 0 ) {
			$meta['attachment_id'] = $attachment_id;
		}
		return $meta;
	}

	private static function delete_user_avatar_files( int $user_id ): void {
		$meta = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			return;
		}

		$paths    = self::get_avatar_storage_paths();
		$base_dir = realpath( $paths['basedir'] );
		if ( false === $base_dir ) {
			return;
		}

		foreach ( $meta['sizes'] as $filename ) {
			$filename = sanitize_file_name( (string) $filename );
			if ( '' === $filename ) {
				continue;
			}
			$target = realpath( $base_dir . '/' . $filename );
			if ( false !== $target && 0 === strpos( $target, $base_dir ) && is_file( $target ) ) {
				wp_delete_file( $target );
			}
		}
	}

	/**
	 * @return array{basedir: string, baseurl: string}
	 */
	private static function get_avatar_storage_paths(): array {
		$uploads = wp_upload_dir();
		return array(
			'basedir' => rtrim( (string) $uploads['basedir'], '/\\' ) . '/local-avatars',
			'baseurl' => rtrim( (string) $uploads['baseurl'], '/' ) . '/local-avatars',
		);
	}

	private static function ensure_directory_index( string $dir ): void {
		$index_file = $dir . '/index.php';
		if ( ! is_file( $index_file ) ) {
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
		}
	}
}

Local_Registered_Avatars::init();
