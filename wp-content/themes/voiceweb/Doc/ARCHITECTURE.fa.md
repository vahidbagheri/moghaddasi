# معماری کد و مرزبندی ماژول‌ها

**۱.۸.۱:** `includes/support-switch.php` نگهبان نشست موقت و UI؛ `includes/support-switch-session.php` جداسازی نشست Woo؛ `assets/support-switch.css` نوار بازگشت. [مستند](SUPPORT-SWITCH-v1.8.1.fa.md).

**ماژول‌های ۱.۸.۰:** `includes/digital-checkout.php` (hook آدرس)، `includes/spot-support.php` (صندوق درخواست، داشبورد، تاریخچه و ظرفیت)، `assets/spot-admin.css` (RTL). عملیات صدور و پرداخت همچنان در ماژول‌های موجود است. [مستند نسخه ۱.۸.۰](SPOTPLAYER-SUPPORT-v1.8.fa.md).


> **به‌روزرسانی نسخه ۱.۶.۰ (۹ دسامبر ۲۰۲۶):** مدل `bundle` اکنون فروش تکی، چند پارت، کامل و تکمیل مجموعه را با قیمت‌های مستقل پشتیبانی می‌کند. هر پارت در سفارش v3 کلید مستقل دارد؛ کلیدهای مشترک سفارش v2 و مدل `single` حفظ می‌شوند. قرارداد جدید، schema دسترسی ۴ و فعال‌سازی ۳، محدودیت‌ها و آزمون‌ها در [BUNDLE-SALES.fa.md](BUNDLE-SALES.fa.md) است؛ توضیحات قدیمی یک کلید برای محصول فقط به `single` و سفارش‌های v2 مربوط‌اند.

## ساختار اصلی پروژه
```
mahmoud-academy-complete/
├── public/                            # ریشهٔ نصب WordPress
│   └── wp-content/
│       ├── plugins/
│       │   ├── mm-academy/            # منطق آموزش اختصاصی
│       │   └── ...                    # افزونه‌های موجود حفظ شده‌اند
│       └── themes/
│           ├── voiceweb/              # والد، قابلیت‌های اصلی و Doc/tools بازیابی‌شده
│           │   ├── Doc/
│           │   ├── tools/
│           │   ├── inc/
│           │   └── template-parts/
│           └── voiceweb-child/        # UI آکادمی، bootstrap و assets
├── database/academy.sql               # فقط برای نصب تازه
├── documentation/                     # گزارش‌های بسته/مهاجرت/آزمایش‌های نسخهٔ قبل
├── doc/                                # ورودی مستقل برای AI/توسعه‌دهنده
└── README-FIRST.fa.md
```

## قالب والد: `voiceweb`
`functions.php` با استفاده از `inc/`، توابع وردپرس، ووکامرس و ACF را می‌سازد. مهم‌ترین قطعه‌ها:
- `inc/assets.php`: استایل و اسکریپت؛ مکانیزم بارگذاری CSS/JS سازگار با child.
- `inc/woocommerce.php`: نمایش و اکشن‌های محصول و فروشگاه.
- `inc/filters.php`, `inc/search.php`: جست‌وجو و فیلترهای پایه.
- `inc/front-page.php`, `template-parts/front/`: بلوک‌های صفحهٔ اصلی.
- `inc/acf-field-groups.php`: تعریف فیلدهای قابل تنظیم برای پنل.
- `inc/site-settings.php`, `inc/fonts.php`, `inc/cache.php`, `inc/security.php`: تنظیمات و زیرساخت.
- برخی ماژول‌های والد دارای شناسهٔ فنی تاریخی‌اند؛ تا زمانی که اثرشان در نصب جدید ارزیابی نشده، صرفاً به‌خاطر نامشان حذف نشوند.

## قالب چایلد: `voiceweb-child`
- `functions.php`: bootstrap؛ `inc/academy-bootstrap.php` را وارد می‌کند.
- `inc/academy-bootstrap.php`: هوک‌ها و منوهای سازگار با برند آموزشی، اتصال اسکریپت/قالب.
- `template-parts/front/hero.php`, `content.php`, `academy-guide.php`: بخش‌های اضافه/بازچینش صفحهٔ اصلی.
- `template-parts/brand/logo.php`: نمایش لوگوی برند آموزشی.
- `template-parts/academy/*`: سکشن‌ها، کاتالوگ، معرفی مدرس، یادداشت و صفحهٔ دوره.
- `assets/css/academy-home-bridge.css`, `academy-refine.css`, `global.css`: تغییرات CSS آموزشی.
- `assets/images/moghaddasi-mark.svg`, `course-placeholder.svg`: نشان و کاور موقت؛ کاور رسمی دوره هنوز لازم است.

## افزونهٔ `mm-academy` (جداسازی مسئولیت‌ها)
| فایل | مسئولیت | نکات حساس |
|---|---|---|
| `mm-academy.php` | وابستگی WooCommerce، بارگذاری ماژول‌ها، نسخه و سازگاری | `plugins_loaded` / `before_woocommerce_init` |
| `includes/catalog.php` | سرفصل‌های یک محصول، quote معتبر، پول دقیق | IRR صفر اعشار؛ USD دو اعشار |
| `includes/commerce.php` | انتخاب ارز، سبد، checkout، ذخیره snapshot سفارش | مبلغ قطعی سمت سرور، HPOS/Blocks |
| `includes/render.php` | انتخابگر خرید یک/چند/کل دوره | UI و قیمت نیازمند بازبینی واقعی |
| `includes/admin.php` | ویرایشگر سرفصل، تنظیمات درگاه و API | اعتبارسنجی nonce و کامل‌بودن فرم |
| `includes/access.php` | حقوق خرید، صدور/همگام‌سازی، مدیریت خطا و حساب | یک لایسنس برای هر user/course |
| `includes/license-policy.php` | سهمیه سیستم‌عامل، خرید ظرفیت اضافه، UI حساب/سفارش | بدون پرداخت سهمیه زیاد نشود |
| `includes/advisor.php` | راهنمای کاتالوگ، مدل اختیاری و rate limit | اطلاعات خصوصی سفارش به مدل نرود |
| `includes/spot-guide.php` | دستور کار داخل پنل | وضعیت ثبت API به معنی اتصال موفق نیست |
| `includes/migration.php` | راه‌اندازی برند آموزشی با journal/rollback | ابزار انتقال را روی دیتابیس اصلی بدون بک‌آپ اجرا نکن |

## جریان‌های اصلی
**فروش دوره:** فرم محصول → quote سرور → سبد ووکامرس → سفارش Woo → تأیید پرداخت → `mm_entitlements` → صف → SpotPlayer → `mm_licenses` → «آموزش‌های من».

**دستگاه اضافه:** درخواست برای سیستم‌عامل معتبر → رزرو یکتای `mm_activation_requests` → سفارش `order-pay` → تأیید Woo → `paid` → محاسبه quota از پرداخت‌های معتبر → API ویرایش همان لایسنس → نمایش در حساب.

**راهنمای آموزشی:** پرسش → کاتالوگ منتشرشده → جست‌وجوی محلی یا مدل اختیاری → اعتبارسنجی شناسه‌ها → لینک/قیمت واقعی Woo.

## لایهٔ داده
دوره‌ها با `post_type=product` ذخیره می‌شوند، **نه** `lesson` یا محصولات متعدد. متای سرفصل، قیمت‌ها و policy روی خود محصول است. خرید و مالکیت در order/item meta و جداول افزونه قرار می‌گیرند. برای ساختار دقیق به [DATA-MODEL.fa.md](DATA-MODEL.fa.md) مراجعه شود.

## محدودیت واقعی
وجود `declare_compatibility()` و وجود تست‌های واحد به‌تنهایی تضمین تست عملی روی دیتابیس و درگاه واقعی نیست. از تغییر عملیات مالی یا API بدون staging و نسخهٔ پشتیبان خودداری کنید.
