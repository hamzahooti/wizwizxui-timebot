<?php
/**
 * GRB_Admin_UI — پوسته یکپارچه و سفید پنل مدیریت (هماهنگ با قالب افزونه فروشگاه گیفت‌کارت)
 *
 * وظایف:
 *  1. کاهش آیتم‌های منوی سمت راست وردپرس به چند بخش اصلی
 *     (بقیه صفحات فعال می‌مانند اما از منو پنهان شده و از طریق تب‌های داخل صفحه در دسترس‌اند)
 *  2. رندر نوار ناوبری یکپارچه (برند + گروه‌ها + تب صفحات) بالای همه صفحات GRB
 *  3. بارگذاری CSS/JS روی «همه» صفحات grb-*
 *  4. هایلایت صحیح آیتم منو وقتی کاربر در یک صفحه پنهان است
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Admin_UI {

	/** نسخه دارایی‌ها — برای شکستن کش بعد از تغییر قالب */
	const ASSET_VER = '2.3.0';

	/**
	 * گروه‌بندی صفحات.
	 * کلید هر گروه = اسلاگ صفحه‌ای که در منوی وردپرس «نمایش داده می‌شود».
	 * بقیه صفحات گروه فقط از طریق تب‌های داخل صفحه باز می‌شوند.
	 */
	public static function groups(): array {
		return [
			'grb-settings' => [
				'label' => 'تنظیمات ربات',
				'icon'  => '⚙️',
				'pages' => [
					'grb-settings' => '⚙️ تنظیمات اصلی',
					'grb-chlock'   => '🔒 قفل کانال',
				],
			],
			'grb-broadcast' => [
				'label' => 'ارسال و تبلیغ',
				'icon'  => '📢',
				'pages' => [
					'grb-broadcast'       => '📢 پیام انبوه',
					'grb-groupcast'       => '📣 انتشار در گروه‌ها',
					'grb-groupjoin'       => '➕ افزودن به گروه‌ها',
					'grb-groupharvest'    => '🔗 پیوستن از کانال',
					'grb-rubino-accounts' => '🪪 حساب‌های سلف',
				],
			],
			'grb-wallet' => [
				'label' => 'کاربران و مالی',
				'icon'  => '💰',
				'pages' => [
					'grb-wallet'      => '💰 کیف پول',
					'grb-rubino-subs' => '💳 اشتراک‌های روبینو',
					'grb-unsuspend'   => '🔓 رفع تعلیق',
					'grb-vnumber'     => '📱 شماره مجازی',
				],
			],
			'grb-groups' => [
				'label' => 'مدیریت گروه‌ها',
				'icon'  => '👥',
				'pages' => [
					'grb-groups' => '👥 گروه‌های نصب‌شده',
				],
			],
			'grb-services' => [
				'label' => 'خدمات و دانلودر',
				'icon'  => '🚀',
				'pages' => [
					'grb-services'       => '🚀 خدمات SMM',
					'grb-service-orders' => '📋 سفارش‌های خدمات',
					'grb-rubino'         => '🎬 روبینو دانلودر',
				],
			],
			'grb-ai' => [
				'label' => 'هوشمند و دعوت',
				'icon'  => '🤖',
				'pages' => [
					'grb-ai'      => '🤖 هوش مصنوعی',
					'grb-refplus' => '🎁 دعوت پیشرفته',
				],
			],
		];
	}

	public static function init(): void {
		// بعد از ثبت همه منوها (همه با priority<=20 ثبت می‌شوند) اجرا شود
		add_action( 'admin_menu', [ __CLASS__, 'consolidate_menu' ], 999 );
		// هایلایت آیتم منو برای صفحات پنهان
		add_filter( 'submenu_file', [ __CLASS__, 'highlight_submenu' ], 10, 2 );
		// نوار ناوبری بالای صفحات
		add_action( 'in_admin_header', [ __CLASS__, 'render_topnav' ] );
		// کلاس بدنه برای استایل‌دهی همه صفحات GRB
		add_filter( 'admin_body_class', [ __CLASS__, 'body_class' ] );
		// بارگذاری دارایی‌ها روی همه صفحات grb-*
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ], 5 );
		// مخفی‌کردن آیتم‌های فرعی منو در «همهٔ» صفحات ادمین (نه فقط صفحات grb)
		add_action( 'admin_head', [ __CLASS__, 'hide_submenu_css' ] );
	}

	/** استایل سبک و همیشگی برای پنهان‌کردن زیرمنوهای فرعی از سایدبار */
	public static function hide_submenu_css(): void {
		echo '<style>#adminmenu .grb-hidden-submenu{display:none !important;}</style>' . "\n";
	}

	/** آیا الان داخل یکی از صفحات GRB هستیم؟ */
	private static function current_page(): string {
		global $plugin_page;
		$p = (string) ( $plugin_page ?? '' );
		return ( strpos( $p, 'grb-' ) === 0 ) ? $p : '';
	}

	/** گروهی که صفحه فعلی به آن تعلق دارد */
	private static function group_of( string $page ): string {
		foreach ( self::groups() as $key => $g ) {
			if ( isset( $g['pages'][ $page ] ) ) return $key;
		}
		return '';
	}

	/* ─────────────────────────────────────────────────────────
	   ۱) کاهش آیتم‌های منو — فقط بخش‌های اصلی بمانند
	   نکته مهم: از remove_submenu_page استفاده نمی‌کنیم! آن تابع، اسلاگ را
	   از $submenu حذف می‌کند و باعث می‌شود WordPress در user_can_access_admin_page
	   دسترسی به آن صفحه را رد کند («شما اجازهٔ دسترسی به این برگه را ندارید»).
	   در عوض، آیتم‌های اضافی را در $submenu نگه می‌داریم (تا دسترسی حفظ شود) ولی
	   با افزودن کلاس CSS مخفی، آن‌ها را از منوی کناری پنهان می‌کنیم.
	   ───────────────────────────────────────────────────────── */
	public static function consolidate_menu(): void {
		global $submenu;
		if ( empty( $submenu['grb-settings'] ) ) return;

		$groups  = self::groups();
		$visible = array_keys( $groups ); // اسلاگ‌هایی که باید در منو دیده شوند

		$group_items  = [];
		$hidden_items = [];
		$other_items  = [];

		foreach ( $submenu['grb-settings'] as $item ) {
			$slug = $item[2] ?? '';
			if ( strpos( $slug, 'grb-' ) !== 0 ) {
				// آیتم غیرمربوط (مثلاً افزونهٔ دیگری) — دست‌نخورده در انتها
				$other_items[] = $item;
				continue;
			}
			if ( in_array( $slug, $visible, true ) ) {
				// آیتم اصلی گروه — برچسبش را به نام گروه تغییر بده
				$g = $groups[ $slug ];
				$item[0] = $g['icon'] . ' ' . $g['label'];
				$group_items[ $slug ] = $item;
			} else {
				// آیتم فرعی — ثبت‌شده می‌ماند (دسترسی حفظ می‌شود) ولی با کلاس CSS مخفی
				// عنصر چهارم آرایه = کلاس CSS اضافیِ <li> در WordPress
				$item[4] = trim( ( $item[4] ?? '' ) . ' grb-hidden-submenu' );
				$hidden_items[] = $item;
			}
		}

		// چیدمان نهایی: ابتدا آیتم‌های گروه به ترتیبِ groups()، سپس مخفی‌ها، سپس بقیه
		$ordered = [];
		foreach ( $groups as $slug => $g ) {
			if ( isset( $group_items[ $slug ] ) ) $ordered[] = $group_items[ $slug ];
		}
		foreach ( $hidden_items as $it ) $ordered[] = $it;
		foreach ( $other_items  as $it ) $ordered[] = $it;

		if ( $ordered ) $submenu['grb-settings'] = $ordered;
	}

	/** صفحات پنهان → هایلایت آیتم اصلی گروه خودشان */
	public static function highlight_submenu( $submenu_file, $parent_file ) {
		$page = self::current_page();
		if ( $page === '' ) return $submenu_file;
		$group = self::group_of( $page );
		return $group !== '' ? $group : $submenu_file;
	}

	/* ─────────────────────────────────────────────────────────
	   ۲) نوار ناوبری یکپارچه بالای صفحات
	   ───────────────────────────────────────────────────────── */
	public static function render_topnav(): void {
		$page = self::current_page();
		if ( $page === '' ) return;

		$groups       = self::groups();
		$active_group = self::group_of( $page );

		echo '<div class="grb-topnav">';

		// برند
		echo '<div class="grb-topnav-brand">';
		echo '<div class="grb-topnav-logo">🤖</div>';
		echo '<div><div class="t">ربات روبیکا</div><div class="s">پنل مدیریت یکپارچه BlueNet</div></div>';
		echo '</div>';

		// گروه‌ها
		echo '<div class="grb-topnav-groups">';
		foreach ( $groups as $slug => $g ) {
			$url = esc_url( admin_url( 'admin.php?page=' . $slug ) );
			$cls = ( $slug === $active_group ) ? ' class="active"' : '';
			echo '<a href="' . $url . '"' . $cls . '><span>' . $g['icon'] . '</span>' . esc_html( $g['label'] ) . '</a>';
		}
		echo '</div></div>';

		// تب‌های صفحات گروه فعال (فقط اگر گروه بیش از یک صفحه دارد)
		if ( $active_group !== '' && count( $groups[ $active_group ]['pages'] ) > 1 ) {
			echo '<div class="grb-subnav">';
			foreach ( $groups[ $active_group ]['pages'] as $slug => $label ) {
				$url = esc_url( admin_url( 'admin.php?page=' . $slug ) );
				$cls = ( $slug === $page ) ? ' class="active"' : '';
				echo '<a href="' . $url . '"' . $cls . '>' . esc_html( $label ) . '</a>';
			}
			echo '</div>';
		}
	}

	/* ─────────────────────────────────────────────────────────
	   ۳) کلاس بدنه + بارگذاری دارایی‌ها روی همه صفحات GRB
	   ───────────────────────────────────────────────────────── */
	public static function body_class( string $classes ): string {
		if ( self::current_page() !== '' ) $classes .= ' grb-admin-page';
		return $classes;
	}

	public static function enqueue( $hook ): void {
		if ( self::current_page() === '' ) return;
		$base = plugin_dir_url( dirname( __FILE__ ) );
		wp_enqueue_style(  'grb-admin-css', $base . 'assets/css/grb-admin.css', [], self::ASSET_VER );
		wp_enqueue_script( 'grb-admin-js',  $base . 'assets/js/grb-admin.js',  [], self::ASSET_VER, true );
	}
}
