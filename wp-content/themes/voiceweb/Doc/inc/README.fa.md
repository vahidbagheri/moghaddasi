# ماژول‌های فنی قالب والد در `inc/`

این پوشه در اصل جزو ساختار VoiceWeb است. اسناد `inc/*.fa.md` از نسخهٔ اولیه بازیابی شده‌اند و ممکن است جزییات ACF/هوک‌ها را به شکل تاریخی توضیح دهند. برای وضعیت جدید **همیشه فایل PHP مربوط را هم بخوان**.

| ماژول PHP | کارکرد |
|---|---|
| `acf-field-groups.php` | ثبت فیلدهای ACF؛ صفحه اصلی، محصول و تنظیمات |
| `assets.php` | loader استایل/اسکریپت و قرارداد child override |
| `woocommerce.php` | ووکامرس والد: ویترین، محصول، archive و hooks |
| `filters.php`, `search.php` | فیلتر و جست‌وجوی کاتالوگ |
| `front-page.php` | دادهٔ صفحهٔ اصلی |
| `site-settings.php`, `admin.php` | تنظیمات سایت/پیشخوان |
| `security.php`, `cache.php`, `fonts.php`, `log.php` | امنیت، کش، فونت و لاگ |
| `ajax-callbacks.php`, `actions.php`, `helpers.php` | منطق مشترک و AJAX |
| `brand.php`, `category-landing.php`, `gift-landing.php` | اجزای برند و لندینگ؛ دادهٔ فعال آن‌ها را با سایت جدید تطبیق بده |
| `leather-magazine.php` | نام فنی تاریخیِ بخشی از قالب والد؛ از آن محتوای فروشگاه قبلی بازگردانده نشده است |

## خط قرمز
هیچ کدام از این ماژول‌ها را فقط به‌خاطر نام قبلی پاک نکن، چون ممکن است هنوز بخشی از فیلترها، هدر، دسته‌بندی یا کوئری اصلی را کنترل کند. تغییر ظاهر آموزشی در چایلد و منطق آموزش در `mm-academy` انجام شود.

## مستندات فنی زیرپوشه
- [`acf-field-groups.fa.md`](acf-field-groups.fa.md)
- [`assets.fa.md`](assets.fa.md)
- [`fonts.fa.md`](fonts.fa.md)
- [`helpers.fa.md`](helpers.fa.md)
- [`ajax-callbacks.fa.md`](ajax-callbacks.fa.md)
- [`search.fa.md`](search.fa.md)
- [`security.fa.md`](security.fa.md)
- [`site-settings.fa.md`](site-settings.fa.md)
