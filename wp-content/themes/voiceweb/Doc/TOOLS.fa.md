# ابزارهای فنی بازیابی‌شدهٔ قالب VoiceWeb

## سیاست بازگردانی
فقط ابزارهایی از `tools/` نسخهٔ اولیه به پروژه برگشته‌اند که هدفشان توسعه، فونت، ترجمه، کنترل زیرساخت یا آزمون عمومی است. ابزارهای ساخت خودکار محصولات، تصاویر و داده‌های فروشگاه قبلی بازگردانده نشده‌اند. **حفظ یک ابزار تست، تأیید موفقیت تست نیست.**

## فایل‌های حاضر
| گروه | فایل‌ها |
|---|---|
| فونت و دارایی | `build-display-fonts.py`, `build-icon-subset.py`, `compile-translations.php` |
| زیرساخت | `check-user-tables.php`, `protect-directories.php`, `test-infrastructure.php` |
| حساب کاربری | `test-account-menu-browser.cjs`, `test-account-orders-browser.cjs` |
| فروشگاه و کاتالوگ | `test-catalog-browser.cjs`, `test-catalog-metadata.js`, `test-catalog-pricing.php`, `test-woocommerce-browser.cjs`, `test-woocommerce.php` |
| محتوای عمومی | `test-blog-components.php`, `test-single-template.php` |
| تراکنش و تنظیمات | `test-inquiries-browser.cjs`, `test-inquiries.php`, `test-sale-expiry.php`, `test-store-cache.cjs`, `test-product-price-expiry-browser.cjs` |

## روش استفاده
- ابتدا محتوای خودِ اسکریپت و پیش‌نیازهای محیط آن را بخوان؛ بعضی تست‌ها ممکن است **دادهٔ موقت ایجاد/ویرایش کنند**.
- فقط در staging و با اطلاعات تست استفاده کن؛ مشتری واقعی، فروشنده واقعی و محیط پرداخت زنده نباید در معرض fixture باشند.
- ابزارهای PHP معمولاً به bootstrap وردپرس نیاز دارند و از مسیر مناسب پروژه اجرا می‌شوند؛ برای اجرای کور از طریق URL ساخته نشده‌اند.
- اسکریپت‌های `.cjs` به Node و وابستگی‌های مرورگری قابل نصب نیاز دارند؛ محیط ابزار اصلی ممکن است در نسخهٔ تحویل حاضر نباشد.
- بعد از اجرای تست، cleanup و نبود سفارش/محصول آزمایشی را بررسی کن.
- هر خطای تست قدیمی ممکن است به fixture و محتوای قدیمی اشاره کند؛ اجرای مجدد/اصلاح را در گزارش تست جدید ثبت کن.

## تست‌های فعلی آکادمی در کجا هستند؟
`wp-content/plugins/mm-academy/tests/`، مستقل از ابزارهای تاریخی قالب. برای سرفصل‌ها، قیمت‌های مستقل، دستگاه اضافه، API و پنل، **اولویت با تست افزونه و تست عملی staging است**.
