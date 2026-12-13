# فهرست خودکار توابع و hookهای افزونهٔ آکادمی

**نقشه افزایشی ۱.۸.۱:** `includes/support-switch.php` (`mm_academy_switch_can`, `mm_academy_switch_context`, `mm_academy_switch_original`, `mm_academy_switch_page`؛ `admin_post_mm_academy_support_switch_start/return`, `init`, `wp`, `rest_pre_dispatch`, `woocommerce_session_handler`)، `includes/support-switch-session.php`، `assets/support-switch.css` و `tests/support-switch-unit.php`. [مستند](SUPPORT-SWITCH-v1.8.1.fa.md).

**افزوده‌های دستی نسخه ۱.۸.۰ (نقشه افزایشی):** `mm-academy/includes/digital-checkout.php`، `mm-academy/includes/spot-support.php`، `mm-academy/assets/spot-admin.css` و دو تست جدید. [مستند نسخه ۱.۸.۰](SPOTPLAYER-SUPPORT-v1.8.fa.md).


این فهرست از **فایل‌های PHP موجود در بستهٔ فعلی** استخراج شده است؛ برای رفتار واقعی، منبع هر تابع را باز کنید.
ممکن است callbackهای ناشناس در این فهرست با نام تابع نیایند.

## `includes/access.php`

**توابع مهم:** `mm_academy_access_install()`, `mm_academy_owned_sections()`, `mm_academy_access_indices()`, `mm_academy_access_queue()`, `mm_academy_reconcile_order()`, `mm_academy_spot_request()`, `mm_academy_sync_license()`, `mm_academy_access_admin()`, `mm_academy_access_admin_operation()`

**Hookها:** `admin_menu`, `admin_post_mm_academy_access`, `init`, `mm_academy_paid_order`, `mm_academy_purchase_ready`, `mm_academy_sanitize_settings`, `mm_academy_settings_fields`, `mm_academy_sync_license`, `woocommerce_account_menu_items`, `woocommerce_account_my-courses_endpoint`, `woocommerce_order_refunded`, `woocommerce_order_status_cancelled`, `woocommerce_order_status_failed`

## `includes/admin.php`

**توابع مهم:** `mm_academy_admin_row()`, `mm_academy_admin_default_row()`, `mm_academy_admin_page()`, `mm_academy_settings_page()`

**Hookها:** `admin_enqueue_scripts`, `admin_menu`, `admin_post_mm_academy_settings`, `pre_get_posts`, `woocommerce_coupon_options`, `woocommerce_coupon_options_save`, `woocommerce_process_product_meta`, `woocommerce_product_data_panels`, `woocommerce_product_data_tabs`

## `includes/advisor.php`

**توابع مهم:** `mm_academy_advisor_install()`, `mm_academy_advisor_allow()`, `mm_academy_advisor_catalog()`, `mm_academy_advisor_normalize()`, `mm_academy_advisor_rank()`, `mm_academy_advisor_context()`, `mm_academy_advisor_model()`, `mm_academy_advisor_cards()`, `mm_academy_advisor_ajax()`

**Hookها:** `init`, `mm_academy_sanitize_settings`, `mm_academy_settings_fields`, `wp_ajax_mm_academy_advisor`, `wp_ajax_nopriv_mm_academy_advisor`

## `includes/catalog.php`

**توابع مهم:** `mm_academy_is_course()`, `mm_academy_sections()`, `mm_academy_valid_currency()`, `mm_academy_minor_units()`, `mm_academy_decimal()`, `mm_academy_valid_indices()`, `mm_academy_catalog_version()`, `mm_academy_available_sections()`, `mm_academy_quote()`, `mm_academy_quote_fingerprint()`, `mm_academy_money()`

**Hookها:** —

## `includes/commerce.php`

**توابع مهم:** `mm_academy_currency()`, `mm_academy_store_request()`, `mm_academy_cart_has_course()`, `mm_academy_order_has_course()`, `mm_academy_context_order()`, `mm_academy_payment_order()`, `mm_academy_catalog_price()`, `mm_academy_purchase_ready()`, `mm_academy_boot_cart()`, `mm_academy_request_selection()`, `mm_academy_quote_from_selection()`, `mm_academy_cart_conflict()`, `mm_academy_ajax_quote()`, `mm_academy_add_course()`, `mm_academy_set_currency()`, `mm_academy_cart_errors()`, `mm_academy_validate_course_order()`, `mm_academy_notify_paid_order()`

**Hookها:** `admin_post_mm_academy_add`, `admin_post_mm_academy_currency`, `admin_post_nopriv_mm_academy_add`, `admin_post_nopriv_mm_academy_currency`, `shutdown`, `template_redirect`, `wc_get_price_decimals`, `wc_price_args`, `woocommerce_add_cart_item_data`, `woocommerce_add_to_cart_validation`, `woocommerce_available_payment_gateways`, `woocommerce_before_calculate_totals`, `woocommerce_check_cart_items`, `woocommerce_checkout_create_order_line_item`, `woocommerce_checkout_order_processed`, `woocommerce_checkout_registration_enabled`, `woocommerce_checkout_registration_required`, `woocommerce_checkout_validate_order_before_payment`, `woocommerce_coupon_get_`, `woocommerce_coupon_get_amount`, `woocommerce_coupon_is_valid`, `woocommerce_currency`, `woocommerce_get_item_data`, `woocommerce_get_price_html`, `woocommerce_is_purchasable`, `woocommerce_is_sold_individually`, `woocommerce_is_virtual`, `woocommerce_order_status_completed`, `woocommerce_order_status_processing`, `woocommerce_payment_complete`, `woocommerce_product_get_`, `woocommerce_product_get_sale_price`, `woocommerce_store_api_add_to_cart_data`, `woocommerce_store_api_cart_errors`, `woocommerce_store_api_checkout_order_processed`, `wp_ajax_mm_academy_quote`

## `includes/license-policy.php`

**توابع مهم:** `mm_academy_platforms()`, `mm_academy_device_policy()`, `mm_academy_license_policy_snapshot()`, `mm_academy_paid_device_expansions()`, `mm_academy_device_quota()`, `mm_academy_license_applied_hash()`, `mm_academy_activation_install()`, `mm_academy_render_device_policy()`, `mm_academy_activation_quote()`, `mm_academy_activation_create_order()`, `mm_academy_activation_order_paid()`, `mm_academy_activation_release_unpaid_invoice()`, `mm_academy_license_portal_card()`

**Hookها:** `admin_post_mm_academy_activation_upgrade`, `admin_post_mm_academy_license_again`, `init`, `mm_academy_policy_validation_errors`, `mm_academy_product_policy_fields`, `mm_academy_product_policy_save`, `woocommerce_my_account_my_orders_column_mm_license`, `woocommerce_my_account_my_orders_columns`, `woocommerce_order_details_after_order_table`, `woocommerce_order_refunded`, `woocommerce_order_status_cancelled`, `woocommerce_order_status_completed`, `woocommerce_order_status_failed`, `woocommerce_order_status_processing`, `woocommerce_payment_complete`, `woocommerce_single_product_summary`, `wp_enqueue_scripts`

## `includes/migration.php`

**توابع مهم:** `mm_academy_seed_catalogue()`, `mm_academy_setup_brand()`, `mm_academy_rollback_brand()`, `mm_academy_setup_admin()`

**Hookها:** `admin_menu`, `admin_post_mm_academy_setup`

## `includes/render.php`

**توابع مهم:** `mm_academy_enqueue_course_assets()`, `mm_academy_render_currency_switcher()`, `mm_academy_render_selector()`

**Hookها:** `woocommerce_single_product_summary`, `wp`, `wp_enqueue_scripts`

## `includes/spot-guide.php`

**توابع مهم:** `mm_academy_spot_guide()`, `mm_academy_order_admin_box()`, `mm_academy_admin_order_kind()`

**Hookها:** `add_meta_boxes`, `add_meta_boxes_woocommerce_page_wc-orders`, `admin_menu`, `manage_edit-shop_order_columns`, `manage_shop_order_posts_custom_column`, `manage_woocommerce_page_wc-orders_columns`, `manage_woocommerce_page_wc-orders_custom_column`, `mm_academy_admin_dashboard`

## `mm-academy.php`

`mm_academy_settings()`, `mm_academy_boot()`
