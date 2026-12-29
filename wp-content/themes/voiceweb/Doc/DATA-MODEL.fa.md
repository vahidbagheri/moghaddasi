# مدل داده و قراردادهای پایگاه داده

**نسخهٔ ۱.۱۰.۰** در جدول `{prefix}mm_licenses`، ستون اختیاری `revoked_history` از نوع `longtext`، فهرست JSON ابطال‌های هر پرونده را نگه می‌دارد. هر مدخل دارای `remote_id`، اثر انگشت SHA-256 کلید با حروف کوچک، زمان UTC و شناسهٔ پشتیبان است. حالت `revoked` تا اقدام صریح پشتیبان باقی می‌ماند. ابطال و خالی کردن کلید جاری با یک به‌روزرسانی قفل‌شده انجام می‌شوند. گزینهٔ `mm_academy_license_history_schema=1` تکمیل ارتقای افزایشی را نشان می‌دهد. نسخهٔ ساختار دسترسی همچنان ۴ است.

در ردیف سفارش‌های جدید، `_mm_purchase.device_policy` سیاست دستگاه در زمان ثبت سفارش است. اولین پرداخت آن را در `policy_snapshot` ذخیره می‌کند. ظرفیت خریداری‌شده جداگانه طبق پرداخت‌های معتبر محاسبه می‌شود. هنگام حذف محصول فقط ردیف‌هایی که سهمیهٔ ثبت‌شده ندارند از آخرین سیاست موجود محصول پر می‌شوند. عنوان از ردیف سفارش و سپس از محصول یا عنوان بخش بازیابی می‌شود.

**۱.۸.۱:** جدول افزایشی `{prefix}mm_support_switches` برای گزارش ورود موقت و گزینه schema `mm_academy_support_switch_schema=1`؛ نشانگر نشست موقت در WP session metadata است، نه جدول لایسنس. قرارداد کامل: [مستند](SUPPORT-SWITCH-v1.8.1.fa.md).

**جدول افزایشی ۱.۸.۰:** `mm_license_support` با prefix واقعی WP، schema option `mm_academy_support_schema=1`، `id/user_id/course_id/license_scope/open_key/state/reason/reply/reviewer_id/created_at/updated_at`. open_key یکتای nullable؛ یک درخواست باز برای هر مالک/دوره/scope. وضعیت‌های new/reviewing/resolved/closed. هیچ جدول پیشین حذف نمی‌شود. قرارداد کامل: [مستند نسخه ۱.۸.۰](SPOTPLAYER-SUPPORT-v1.8.fa.md).


> **به‌روزرسانی نسخه ۱.۶.۰ (۹ دسامبر ۲۰۲۶):** مدل `bundle` اکنون فروش تکی، چند پارت، کامل و تکمیل مجموعه را با قیمت‌های مستقل پشتیبانی می‌کند. هر پارت در سفارش v3 کلید مستقل دارد؛ کلیدهای مشترک سفارش v2 و مدل `single` حفظ می‌شوند. قرارداد جدید، schema دسترسی ۴ و فعال‌سازی ۳، محدودیت‌ها و آزمون‌ها در [BUNDLE-SALES.fa.md](BUNDLE-SALES.fa.md) است؛ توضیحات قدیمی یک کلید برای محصول فقط به `single` و سفارش‌های v2 مربوط‌اند.

این سند بر اساس فایل‌های `mm-academy/includes/*` نسخهٔ `1.2.0` نوشته شده و قرارداد جدید در BUNDLE-SALES آمده؛ قبل از هر migration با کد و SQL نصب فعلی مطابقت داده شود. پیشوند جدول‌ها `{$wpdb->prefix}` است، لزوماً `wp_` نیست.

## محصول آموزشی
- `wp_posts` / `WC_Product_Simple` با `post_type=product` و حالت virtual؛ هر دوره **یک** محصول است.
- `_mm_academy_enabled`: فعال بودن فروش آموزشی (`yes`).
- `_mm_academy_sections`: آرایهٔ سرفصل‌ها؛ سرفصل شناسهٔ پایدار `id`، `title`، `description`، `minutes`، `level`، `keywords`، `spot_indices`، قیمت‌های مستقل، وضعیت enabled/archived دارد. ساختار دقیق ورودی و ذخیره در `admin.php`.
- `_mm_academy_full_irr` و `_mm_academy_full_usd`: قیمت بستهٔ کامل، مستقل از نرخ ارز.
- `_mm_spot_course_id`: شناسهٔ دورهٔ مربوط در اسپات‌پلیر.
- `_mm_academy_summary`: متن تأییدشده برای راهنمای آموزشی.
- `_mm_license_policy`: سیاست پایهٔ دستگاه و قیمت اضافه (`included`, `platforms[p1..p6]`, `price_irr`, `price_usd`).
- `_mm_catalogue_review_required`: نشانگر محتوای نیازمند بازبینی (در داده‌های واردشده).
- سایر متاهای مرتبط را در فایل‌ها جست‌وجو کن؛ کلید جدید بدون ثبت migration به‌کار نبر.

## ردیف سفارش
- متای آیتم سفارش `_mm_purchase`: snapshot شامل course_id، فهرست section IDs، عنوان‌ها، محتوای مجاز و مبلغ در ارز سفارش. منبع ثبت دسترسی پس از پرداخت است.
- متای سفارش `_mm_activation_upgrade`: شناسهٔ درخواست دستگاه اضافه، course_id، platform و license_scope.
- سفارش‌های واقعی با `wc_get_order()`، متدهای WooCommerce و hooks پرداخت پردازش می‌شوند؛ بر فرض قرار گرفتن همه سفارش‌ها در `wp_posts` تکیه نکن (HPOS).

## جداول افزونه
| جدول | هدف | کلید/قید مهم |
|---|---|---|
| `mm_entitlements` | حقوق دسترسی سرفصل‌های پرداخت‌شده | UNIQUE `(order_item_id, section_id)`؛ state، user/course و license_scope |
| `mm_licenses` | کلید و وضعیت SpotPlayer | UNIQUE `(user_id, course_id, license_scope)`؛ remote_id، license_key، applied_hash، policy_snapshot و lock |
| `mm_activation_requests` | سفارش/درخواست دستگاه اضافی | UNIQUE `(order_id)` و `(reservation_key)`؛ platform، state، user/course و license_scope |
| `mm_advisor_limits` | محدودیت مصرف گفت‌وگو | `bucket` هش‌شده و زمان expiry |

> نام جدول‌های بالا **بدون پیشوند پایگاه‌داده** نوشته شده است. فیلدهای دقیق را از `access.php`, `license-policy.php`, `advisor.php` و دستور `dbDelta` بخوان.

## وضعیت‌ها و قفل‌ها
- حق دسترسی معتبر از سطرهای `mm_entitlements.state='active'` استخراج می‌شود.
- دادهٔ لایسنس ممکن است `pending`, `creating`, `needs_review`, `active`, `revoked` یا نیازمند همگام‌سازی باشد. **متن UI را معادل قطعی موفقیت API فرض نکن.**
- `lock_until`, `lock_token` و `applied_hash` برای کنترل اجرای هم‌زمان/تکراری همگام‌سازی هستند.
- افزایش سهمیه فقط از درخواست‌های معتبرِ پولی مشتق می‌شود؛ `reserved` و `pending` دسترسی اضافه نمی‌کنند.
- `policy_snapshot` پایهٔ مجاز دستگاه‌های مشتری را در نخستین مالکیت ثبت می‌کند؛ ویرایش محصول حقوق قبلی را خودکار کم نمی‌کند.
- تغییر وضعیت بازپرداخت و لغو باید با حقوق ناشی از همهٔ خریدهای معتبر کاربر سنجیده شود؛ چک نکن که «یک سفارش لغو شد، پس لایسنس را کلاً حذف کن».

## نکتهٔ حساس دربارهٔ محتوا
در مدل قدیمی single، نگاشت سرفصل به اسپات‌پلیر فقط شماره‌ها/بازه‌های **بسته** مانند `0-3,7` را قبول می‌کند؛ بازهٔ باز ممکن است ویدئوهای آینده را ناخواسته در دسترس قرار دهد. اگر محتوا یا ترتیب در SpotPlayer تغییر کرد، فرایند migration حقوق کاربران فعلی را طراحی کن.

## تنظیمات و اطلاعات حساس
- گزینهٔ وردپرس `mm_academy_settings`: درگاه‌های IRR/USD، کلید API (اگر به‌صورت ثابت سرور نباشد)، انتخاب مدل و محدودیت مصرف.
- ثابت‌های اختیاری سرور: `MM_SPOTPLAYER_API_KEY` و `MM_ADVISOR_API_KEY`.
- **مقادیر واقعی کلیدها نباید در Doc، خروجی تست، مخزن گیت یا پاسخ مدل چاپ شوند.**
- فایل نصب تازه `database/academy.sql` جایگزین سفارش/کاربر سایت عملیاتی نیست.
