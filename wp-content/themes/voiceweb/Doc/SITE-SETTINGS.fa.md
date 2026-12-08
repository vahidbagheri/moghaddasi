# تنظیمات برند، منو، صفحهٔ اصلی و افزونه

## برند عمومی
نام نمایشی: «محمود مقدسی»؛ هویت آموزشی با موضوع فلسفه، زندگی و روان‌درمانی اگزیستانسیال. لوگوی جدید در `voiceweb-child/template-parts/brand/logo.php` و SVG در `assets/images/moghaddasi-mark.svg` است. این لوگو با فونت و CSS چایلد رندر می‌شود؛ در موبایل، وضعیت فشرده هدر و اندازه container بررسی شود.

## تنظیمات قالب
فیلدهای ACF و تنظیمات WordPress از قبل در قالب والد وجود دارند. `voiceweb-child/inc/academy-bootstrap.php` فقط در نصب تازه و در نبود منوی انتخاب‌شده، یک منوی آموزشی می‌سازد. اگر مدیر منوی فعلی را تنظیم کرده باشد، **نباید آن را بازنویسی کرد**.

## صفحهٔ اصلی
برگهٔ front و بخش‌های آن از `voiceweb_front_value()` و `voiceweb_front_categories()` و سکشن‌های ACF/ووکامرس داده می‌خوانند. رندر جدید در `voiceweb-child/template-parts/front/content.php` انجام می‌شود و قالب والد `voiceweb/front-page.php` محفوظ است.

## تنظیمات دوره
از ویرایش محصول ساده: `_mm_academy_enabled`, `_mm_academy_sections`, `_mm_academy_full_irr`, `_mm_academy_full_usd`, `_mm_spot_course_id`, `_mm_license_policy` و خلاصهٔ مورد تأیید راهنما. قیمت محصول معمولی Woo لزوماً منبع قیمت سرفصل‌ها نیست؛ منطق `catalog.php` را بخوان.

## تنظیمات API و مالی
گزینهٔ `mm_academy_settings` و منوی آکادمی → تنظیمات. درگاه IRR و USD فقط در صورت اعتبار واقعی پذیرندگی فعال شود؛ SpotPlayer API key و مدل AI با رازهای سرور کنترل شوند. **در اسناد/تصاویر/کد چایلد مقدار واقعی کلید را قرار نده.**
