> **توجه:** این سند از مستندات فنی قالب والد بازیابی شده است. نمونه‌های تاریخی ممکن است نیازمند تطبیق با برند و داده‌های فعلی باشند. مرجع وضعیت جاری: [HANDOFF.fa.md](HANDOFF.fa.md).

**افزوده نسخه ۱.۸.۱:** نشست مشاهده‌ای مدیر کل برای پشتیبانی مشتری از `mm-academy`؛ مستقل از ورود Google/OTP و بدون تغییر رمز یا ثبت login معمول دانشجو. [مستند امنیت و بازگشت](SUPPORT-SWITCH-v1.8.1.fa.md).

# ورود، ثبت‌نام، ایمیل و گوگل VoiceWeb Auth

[سند تحویل](./HANDOFF.fa.md) · [اجرا و آزمون](./RUNBOOK.fa.md) ·
[README افزونه](../../../plugins/voiceweb-auth/README.fa.md)

[راه‌اندازی مرحله‌به‌مرحلهٔ گوگل با لینک مستقیم](#google-login-setup)

نسخهٔ بررسی‌شده `1.2.1`؛ نیازمند WordPress `6.3+` و PHP `8.0+`.
آخرین تطبیق Auth: ۲۲ نوامبر ۲۰۲۶. افزونه مستقل از قالب، ACF، jQuery و Bootstrap است؛
ووکامرس اختیاری است و در صورت وجود، حساب و نقش customer را فراهم می‌کند.

اصلاح ۱٫۲٫۱: مقصد خالی پس از ورود به URL حساب تبدیل می‌شود. مقصد معتبر با `vwa_login`
یک سند تازه می‌گیرد و پس از رندر واردشده، این پارامتر غیرمحرمانه از نشانی حذف می‌شود.
حساب ووکامرس، برگهٔ shortcode ورود و درخواست تکمیل ورود، `no-store/private` هستند.
فرم مهمان قدیمی و بازگشت bfcache، نشست واقعی را بررسی می‌کنند و بدون کد مجدد به حساب می‌روند.
مقصد صریح checkout و پارامترهای سفارش حفظ می‌شوند؛ queryهای قدیمی خطا/اتصال حذف می‌شوند.

## روش‌ها و اولویت — نسخهٔ ۱٫۲

**تنظیمات ← ورود ویس وب** برای پیامک، کد ایمیلی، گوگل و رمز عبور یک کلید فعال‌سازی و
عدد اولویت دارد. عدد کمتر جلوتر است و اولین روش فعال فرم پیش‌فرض می‌شود. اولویت‌های برابر
به ترتیب پیامک/ایمیل/گوگل/رمز مرتب می‌شوند. غیرفعال‌سازی در REST نیز اعمال می‌شود؛ اگر همه
خاموش شوند، رمز عبور فعال نگه داشته می‌شود. پیش‌فرض پیامک، ایمیل و رمز فعال‌اند و گوگل خاموش است.
با ارتقا کش HTML/JS/CSS پاک شود تا فرم و تنظیمات جدید با هم بارگیری شوند.

ایمیل با کد یک‌بارمصرف و `wp_mail()` کار می‌کند؛ تنظیمات ارسال از WP Mail SMTP گرفته می‌شود
و فایل‌های آن افزونه تغییر نمی‌کنند. پس از تأیید ایمیل، حساب موجود وارد یا customer/subscriber
با رمز تصادفی امن ساخته می‌شود. کد خام در دیتابیس Auth قرار نمی‌گیرد؛ binding مرورگر، پنج
حدس، اعتبار/ارسال دوباره و محدودیت IP/ایمیل روی سرور اعمال می‌شوند. ارسال SMTP واقعی روی مقصد باید آزمایش شود.

برای گوگل، Client ID و Client Secret از OAuth Client نوع Web application در پنل ثبت شوند؛
**Authorized redirect URI** را دقیقاً از پنل کپی کن. مسیر بازگشت عمومی بیرون wp-admin است:
`https://example.com/?vwa_google_callback=1`، تا با مخفی‌بودن آدرس مدیریت هم سازگار باشد.
دامنهٔ عمومی HTTPS یا localhost قابل قبول گوگل لازم است؛ `.local` معیار آزمون واقعی نیست.
ثابت‌های `VOICEWEB_GOOGLE_CLIENT_ID` و `VOICEWEB_GOOGLE_CLIENT_SECRET` بر مقادیر پنل اولویت دارند.
کلید محرمانه AES-256-GCM است؛ خالی گذاشتن فیلد آن را پاک نمی‌کند.

گوگل از Authorization Code + PKCE و state/nonce وابسته به مرورگر استفاده می‌کند.
توکن هویت فقط از پاسخ HTTPS مستقیم token endpoint خوانده می‌شود، نه ورودی مرورگر؛
issuer/audience/azp/expiry/nonce بررسی می‌شوند. اتصال پایدار بر پایهٔ `sub` است.
Gmail و Workspace تأییدشده می‌توانند به حساب موجود همان ایمیل متصل شوند؛ اولین اتصال سایر
ایمیل‌های گوگل به اثبات مالکیت فعلی صندوق با کد ایمیلی نیاز دارد. این مرحله در حالت فقط گوگل هم کار می‌کند.
توکن دسترسی یا refresh token نگهداری نمی‌شود. بازگشت و مرحلهٔ اتصال نباید cache شوند.
[قرارداد رسمی گوگل](https://developers.google.com/identity/openid-connect/openid-connect).

ایمیل و گوگل، مانند SMS، پیش‌فرض برای customer/subscriber فاقد دسترسی مدیریت/ویرایش دیگران
مجازند؛ فیلترهای `voiceweb_auth_allow_email_login` و `voiceweb_auth_allow_google_login` قابل استفاده‌اند.
ثبت‌نام غیرفعال، ایجاد حساب با هر سه روش را می‌بندد ولی ورود مشتری موجود را حفظ می‌کند.

آزمون تازهٔ ۲۲ نوامبر: ۹۱ regression قبلی، ۸۱ بررسی روش‌ها، ۳۲ SMS و بوت یک‌خطی موفق؛
۹ سناریوی مرورگر روی template و asset واقعی و ۴ بررسی HTTP کوکی/داشبورد واقعی موفق و خطای JS صفر بود.
Google/SMTP واقعی آزمایش نشدند؛ جزئیات اجرا در [RUNBOOK](./RUNBOOK.fa.md) است.

<a id="google-login-setup"></a>

## راه‌اندازی مرحله‌به‌مرحلهٔ ورود گوگل با URL

آخرین تطبیق راهنما با رابط و مستندات رسمی گوگل: **۲۲ نوامبر ۲۰۲۶**.
لینک‌های کنسول زیر پس از ورود به حساب گوگل باز می‌شوند؛ بالای هر صفحه پروژهٔ درست، مثلاً
`MoghaddasiAcademy`، را انتخاب کن. این پیوندهای نمونه شناسهٔ پروژه یا کلید محرمانه ندارند.

| مرحله | لینک مستقیم |
|---|---|
| ساخت یا انتخاب پروژه | [Google Cloud Console](https://console.cloud.google.com/) |
| معرفی برنامه و شروع تنظیمات | [Google Auth Platform — Branding](https://console.cloud.google.com/auth/branding) |
| ساخت یا ویرایش کلاینت | [Google Auth Platform — Clients](https://console.cloud.google.com/auth/clients) |
| مخاطبان و انتشار برنامه | [Google Auth Platform — Audience](https://console.cloud.google.com/auth/audience) |
| تنظیمات افزونه روی دامنهٔ اصلی، پس از نصب روی آن | [ورود ویس وب در example.com](https://example.com/wp-admin/options-general.php?page=voiceweb-auth) |
| تنظیمات افزونه روی نصب محلی فعلی | [ورود ویس وب در academy.local](https://academy.local/wp-admin/options-general.php?page=voiceweb-auth) |

### ۱. پروژه را بساز

1. [Google Cloud Console](https://console.cloud.google.com/) را با حسابی باز کن که قرار است مالک پروژه باشد.
2. بالای صفحه روی **Select a project** و سپس **New Project** بزن.
3. در **Project name** بنویس `MoghaddasiAcademy` و **Create** را بزن.
4. پس از ساخته‌شدن، همان پروژه را از انتخابگر بالای صفحه انتخاب کن.

### ۲. صفحهٔ معرفی برنامه را تنظیم کن

1. [Branding](https://console.cloud.google.com/auth/branding) را باز کن و اگر نمایش داده شد، **Get started** را بزن.
2. در **App Information**، مقدار **App name** را `MoghaddasiAcademy` و **User support email** را ایمیل پشتیبانی خودت قرار بده؛ **Next**.
3. در **Audience**، برای ورود مشتریان فروشگاه **External** را انتخاب کن؛ **Next**.
4. در **Contact Information**، ایمیل تماس خودت را وارد کن؛ **Next**.
5. در **Finish** شرایط را بخوان و در صورت موافقت، تیک پذیرش و سپس **Continue → Create** را بزن.
6. اگر پروژه قبلاً تنظیم شده، مشخصات موجود در Branding را بررسی و تغییرات را ذخیره کن.

### ۳. کلاینت وب را آماده کن

1. [Clients](https://console.cloud.google.com/auth/clients) را باز کن.
2. روی **Create client** بزن.
3. در **Application type** گزینهٔ **Web application** را انتخاب کن.
4. در **Name** بنویس `MoghaddasiAcademy Website`.
5. به بخش **Authorized redirect URIs** برو و **Add URI** را بزن.

### ۴. نشانی بازگشت را دقیق وارد کن

در پیشخوانِ نصب مقصد، **تنظیمات ← ورود ویس وب ← ورود با گوگل** را باز کن و مقدار
**Authorized redirect URI** نمایش‌داده‌شده را عیناً در کلاینت گوگل وارد کن. اگر نصب مقصد
واقعاً روی `https://example.com` باشد، نشانی این است:

```text
https://example.com/?vwa_google_callback=1
```

این مثال را برای سایت دارای دامنهٔ دیگر کپی نکن؛ مرجع، نشانی تولیدشده در پنل همان نصب است.
`https`، دامنه با یا بدون `www`، اسلش و پارامتر `vwa_google_callback=1` باید دقیقاً مطابق باشند.
نشانی بازگشت، صفحهٔ اصلی با همین پارامتر است؛ پس از ورود موفق، افزونه کاربر را به حساب می‌برد.

گوگل پسوند `.local` را برای redirect URI نمی‌پذیرد؛ `academy.local` محل ثبت تنظیمات محلی است،
ولی نشانی بازگشت واقعی گوگل باید دامنهٔ عمومی HTTPS یا localhost مجاز باشد. برای تست localhost،
خود وردپرس هم باید واقعاً با همان hostname و پورت اجرا شود و پنل افزونه همان URI را نمایش بدهد.
می‌توان کلاینت دامنهٔ اصلی را پیش از انتقال ساخت؛ آزمایش آن پس از اجرای سایت روی همان دامنه ممکن است.

### ۵. Client ID و Client Secret را بردار

1. پس از ثبت URI، روی **Create** بزن.
2. **Client ID** و **Client Secret** را از نتیجهٔ ساخت بردار؛ کلید محرمانه را همان زمان در محل امن نگه دار.
3. برای ویرایش URIهای کلاینت، دوباره از [Clients](https://console.cloud.google.com/auth/clients) همان کلاینت را باز کن.

مقدار واقعی Client Secret در Doc، Git یا گفتگو ثبت نشود؛ آن را مستقیماً در پنل افزونه یا
پیکربندی خصوصی سرور وارد کن.

### ۶. کلیدها را در وردپرس وارد کن

1. به پیشخوان نصب مقصد وارد شو و **تنظیمات ← ورود ویس وب** را باز کن. برای سایت اصلی روی
   `example.com`، [نشانی نمونهٔ تنظیمات](https://example.com/wp-admin/options-general.php?page=voiceweb-auth) است.
2. در بخش **ورود با گوگل**، مقادیر را در **Google Client ID** و **Google Client Secret** وارد کن.
3. در جدول روش‌های ورود، گزینهٔ **حساب گوگل** را فعال کن.
4. اولویت دلخواه را تعیین کن؛ عدد کمتر زودتر نمایش داده می‌شود. برای نمایش اولیهٔ گوگل،
   به آن اولویت کمتر از سایر روش‌های فعال بده.
5. اگر مشتری جدید هم باید حساب بسازد، گزینهٔ اجازهٔ ثبت‌نام را فعال نگه دار.
6. **ذخیرهٔ تنظیمات** را بزن. کلید محرمانه رمزگذاری می‌شود و فیلد آن پس از ذخیره خالی دیده می‌شود؛
   خالی‌بودن فیلد به معنی پاک‌شدن کلید ذخیره‌شده نیست.

اگر آدرس ورود مدیریت مخفی شده، ابتدا از مسیر معمول مدیریت وارد شو و سپس صفحهٔ تنظیمات را باز کن.
پس از انتقال از محیط محلی، کلیدها و URI نصب مقصد را دوباره بررسی کن.

### ۷. ورود مشتری را آزمایش و برنامه را منتشر کن

1. سایت مقصد را در پنجرهٔ ناشناس مرورگر باز کن و **ورود با گوگل → ادامه با گوگل** را بزن.
2. با حساب گوگلِ یک مشتری آزمایش کن؛ حساب دارای نقش مدیریت در افزونه اجازهٔ ورود بدون رمز ندارد.
3. پس از تأیید گوگل، باید حساب مشتری بدون رفرش دستی باز شود. برای اولین اتصال ایمیل‌های
   غیر Gmail/Workspace ممکن است تأیید کد ایمیلی لازم شود؛ ارسال ایمیل سایت باید تنظیم باشد.
4. پس از آزمون، در [Audience](https://console.cloud.google.com/auth/audience)، برای انتشار عمومی
   گزینهٔ **Publish app** را بزن تا وضعیت **In production** شود و الزامات اعلام‌شدهٔ گوگل را تکمیل کن.

افزونه فقط `openid email` درخواست می‌کند. طبق راهنمای گوگل، ورود با scopeهای پایهٔ هویت،
استثنای برخی محدودیت‌های Testing است؛ محدودیت «فقط کاربران آزمایشی» را بدون بررسی scopeهای
واقعی پروژه به این افزونه تعمیم نده. جزئیات در [راهنمای Audience](https://support.google.com/cloud/answer/15549945?hl=en) آمده است.

### خطاهای رایج در راه‌اندازی

| وضعیت | اقدام |
|---|---|
| `redirect_uri_mismatch` | URI پنل همان نصب را با مقدار ثبت‌شده در Clients، شامل پروتکل، دامنه، اسلش و query تطبیق بده. |
| گوگل نشانی `.local` را قبول نمی‌کند | از دامنهٔ عمومی HTTPS یا localhost واقعاً پیکربندی‌شده استفاده کن. |
| پیام «ورود گوگل هنوز تنظیم نشده» | فعال‌بودن روش گوگل و ثبت Client ID/Secret را در نصب مقصد بررسی کن. |
| ورود حساب مدیر رد می‌شود | با حساب مشتری تست کن؛ ورود مدیر از مسیر معمول وردپرس و رمز است. |
| ثبت‌نام مشتری جدید رد می‌شود | گزینهٔ ثبت‌نام افزونه را بررسی کن. |

مراجع: [راه‌اندازی رسمی گوگل](https://developers.google.com/identity/oauth2/web/guides/get-google-api-clientid)،
[قوانین redirect URI](https://developers.google.com/identity/protocols/oauth2/web-server#uri-validation)،
[مدیریت مخاطبان و انتشار](https://support.google.com/cloud/answer/15549945?hl=en).

## نصب و استفاده در سایت دیگر

روش معمول: پوشهٔ کامل `voiceweb-auth` را به `wp-content/plugins` منتقل و افزونه را فعال کن.
جدول‌ها در فعال‌سازی و بررسی نسخهٔ `init` ساخته می‌شوند. تنظیمات در
**تنظیمات ← ورود ویس وب** است؛ تنظیمات هدر ACF ارتباطی با اعتبارنامهٔ پیامک ندارد.

روش واردکردن بدون فعال‌سازی افزونه، با باقی‌بودن پوشه در مسیر زیر:

```php
require_once WP_CONTENT_DIR . '/plugins/voiceweb-auth/voiceweb-auth.php';
```

می‌توان پوشه را با ساختار کامل داخل قالب نیز گذاشت و فایل اصلی را require کرد. URL asset
از محل زیر `wp-content` محاسبه می‌شود؛ برای مسیر بیرون آن از `voiceweb_auth_asset_url`
استفاده کن. فایل اصلی autoloader محدود به namespace `VoiceWeb\Auth` دارد و بوت دوباره
محافظت شده است. اگر `plugins_loaded` گذشته باشد بوت فوری انجام می‌شود؛ در حالت عادی
روی همین hook با اولویت ۲۵ است. در نصب فعلی افزونه فعال است و require اضافی لازم نیست.

برای نمایش فرم، دکمه یا لینک قابل اتصال به مودال:

```text
[voiceweb_auth]
[voiceweb_auth_button]
```

```php
if ( function_exists( 'voiceweb_auth_account_link' ) ) {
    echo voiceweb_auth_account_link( array( 'class' => 'my-account-button' ) );
}
```

لینک‌های معمول `wp-login.php` در فرانت‌اند به مودال وصل می‌شوند؛ `data-vwa-ignore`
روی یک لینک، این رفتار را برای آن مستثنا می‌کند. حساب مهمان Woo از template افزونه
استفاده می‌کند. در قالب VoiceWeb، حساب واردشدهٔ دسکتاپ منوی قالب را دارد، نه فرم ورود.

## مسیر کاربر و اعتبارسنجی

1. شمارهٔ موبایل ایرانی با رقم لاتین/فارسی/عربی وارد می‌شود. فاصله، پرانتز و خط تیره
   پاک می‌شوند؛ `+98`، `0098` یا `98` معتبر به `09…` استاندارد می‌شوند.
2. سرویس منتخب کد شش‌رقمی می‌فرستد؛ challenge به مرورگر فعلی متصل است.
3. اگر موبایل قبلاً تأیید و متصل شده باشد، کد معتبر همان کاربر را وارد می‌کند.
4. برای موبایل جدید، تأیید کد اجازهٔ ده‌دقیقه‌ای ساخت حساب می‌دهد؛ سپس username و password
   دریافت می‌شوند و کاربر وارد می‌شود.
5. در ورودهای بعدی OTP مسیر پیش‌فرض است؛ گزینهٔ «ورود با رمز ثابت» نیز موجود است.

| ورودی | قرارداد مؤثر |
|---|---|
| موبایل | دقیقاً `09` و ۹ رقم بعدی؛ مقدار ذخیره‌شده ۱۱ رقم لاتین |
| کد | ۶ رقم؛ فاصلهٔ هنگام paste حذف و ارقام استاندارد می‌شوند |
| نام کاربری جدید | ۳ تا ۳۲ نویسه؛ `[a-zA-Z0-9][a-zA-Z0-9._-]{2,31}` و validate_username وردپرس |
| رمز جدید | ۸ تا ۱۲۸ نویسه؛ بدون فاصلهٔ ابتدا/انتها |
| هویت ورود با رمز | نام کاربری، ایمیل واقعی یا موبایل تأییدشده |
| remember | پیش‌فرض true؛ کوکی ورود بومی وردپرس |
| redirect | با `wp_validate_redirect()`؛ fallback به صفحهٔ حساب |

برای حساب قدیمی، وجود `billing_phone` اثبات مالکیت نیست. کاربر موبایل را با OTP تأیید
می‌کند، «قبلاً حساب دارید؟» را انتخاب و رمز صحیح حساب موجود را وارد می‌کند؛ سپس شماره
به آن حساب متصل می‌شود. از اتصال خودکار حساب بر پایهٔ تلفن یا شباهت ایمیل پرهیز شده است.

حساب بدون ایمیل ساختگی ساخته می‌شود. ایمیل واقعی در checkout یا جزئیات حساب Woo دریافت
می‌شود؛ مشتری بدون ایمیل با نام کاربری/موبایل وارد می‌شود. نمایش نام و موبایل در هدر ابتدا
از `_voiceweb_verified_phone` و سپس billing می‌آید؛ موبایل گیرندهٔ دفترچه هویت OTP را تغییر نمی‌دهد.

OTP به‌صورت پیش‌فرض فقط برای نقش customer/subscriber و حساب فاقد `manage_options` و
`edit_others_posts` مجاز است. تغییر سیاست از `voiceweb_auth_allow_sms_login` امکان دارد.
مدیر از رمز و مسیر بومی WordPress استفاده می‌کند.

## انتخاب و تنظیم سرویس پیامک

option اصلی `voiceweb_auth_settings` و مقدار provider یکی از `mehrafraz` یا `kavenegar`
است. تنظیمات هر دو سرویس حفظ می‌شوند؛ فقط انتخاب فعلی ارسال می‌کند. پس از شکست ارسال
سرویس دیگر خودکار امتحان نمی‌شود. در این نصب مهر افراز تنظیم شده و کاوه‌نگار تنظیم نشده است.

### مهر افراز

ارسال با WordPress HTTP API به `https://mehrafraz.com/fullrest/api/Send` و بررسی پاسخ HTTP
و پاسخ خود سرویس است؛ کد cURL نمونهٔ اولیه با رمز ثابت مبنای نسخهٔ اجرایی نیست.
نام کاربری، رمز، domain و فرستندهٔ اختیاری از تنظیمات خوانده می‌شوند؛ domain پیش‌فرض `agency`
است. نام سایت و کد در متن و خط پایانی سازگار WebOTP درج می‌شوند.

رمز تنظیمات خالی بماند، رمز قبلی حفظ می‌شود. ثابت‌های `VOICEWEB_SMS_USERNAME` و
`VOICEWEB_SMS_PASSWORD` در wp-config می‌توانند بر تنظیمات اولویت داشته باشند؛ مقدار واقعی
را در مخزن یا Doc قرار نده. اعتبارنامه از فرانت‌اند خوانده نمی‌شود.

### کاوه‌نگار Lookup

در تنظیمات، «کاوه‌نگار — الگو / Lookup» را انتخاب و API key و نام دقیق الگوی تأییدشده
را وارد کن. مسیر ارسال `verify/lookup.json` است؛ شمارهٔ فرستنده برای این متد لازم نیست.
`token` به‌صورت خودکار کد OTP است؛ آن را در پنل الگو با `%token` استفاده کن.

| تنظیم | اعتبارسنجی |
|---|---|
| نام الگو | حروف/عدد لاتین و خط تیره؛ ۱ تا ۱۰۰؛ بدون فاصله یا زیرخط |
| token2 / token3 | اختیاری و ثابت؛ تا ۱۰۰ نویسه، بدون whitespace |
| token10 | اختیاری و ثابت؛ تا ۱۰۰ نویسه و تا ۵ فاصله |
| token20 | اختیاری و ثابت؛ تا ۱۰۰ نویسه و تا ۸ فاصله |

فیلد خالی به سرویس ارسال نمی‌شود. نامعتبر بودن ورودی، مقدار قبلی تنظیم را حفظ و خطای
مدیریت نمایش می‌دهد. اولویت key: ثابت `VOICEWEB_KAVENEGAR_API_KEY`، سپس ثابت عمومی
`KAVENEGAR_API_KEY`، سپس مقدار رمزگذاری‌شدهٔ تنظیمات؛ filter
`voiceweb_auth_kavenegar_api_key` نیز برای پیکربندی خصوصی موجود است.

نمونهٔ **متن الگو** برای دامنهٔ واقعی، نه کلید یا دادهٔ واقعی:

```text
کد ورود شما: %token

@example.com #%token
```

دامنه باید با دامنهٔ صفحهٔ ورود تطبیق داشته باشد. خط WebOTP را در الگوی تأییدشدهٔ پنل
بگذار؛ افزونه نمی‌تواند متن الگوی تأییدشدهٔ سرویس را از سمت سایت تغییر دهد.

### نگهداری امن اعتبارنامه

رمز مهر افراز و API key کاوه‌نگار با AES-256-GCM و کلید مشتق‌شده از salt وردپرس رمزگذاری
می‌شوند. فیلد محرمانه در HTML/JS مقدار واقعی ندارد. تغییر salts ممکن است رمزگشایی تنظیمات
پیشین را ناممکن کند؛ در آن صورت اعتبارنامه را دوباره ثبت کن. تنظیمات سرویس در REST عمومی
منتشر نمی‌شوند. پیامک، OTP و توکن در لاگ افزونه چاپ نمی‌شوند.

## تکمیل خودکار و تجربهٔ رابط

- کد با `autocomplete="one-time-code"` و WebOTP در مرورگر پشتیبان قابل دریافت است.
- username، current-password و new-password با مدیر رمز مرورگر سازگارند.
- ورود دستی، paste، ویرایش موبایل، بازگشت، ارسال دوباره، نمایش رمز و پیام خطا موجودند.
- مودال فوکوس و صفحه‌کلید را مدیریت می‌کند؛ اندازه و جای آن با کیبورد و viewport موبایل هماهنگ است.
- نوار موبایل افزونه دارای safe area است؛ حالت پایه خانه/فروشگاه/حساب و در VoiceWeb با hook
  قالب شامل سبد نیز هست. فعال/غیرفعال‌کردن آن در تنظیمات Auth انجام می‌شود.

WebOTP تضمین عمومی autofill نیست: HTTPS، مرورگر پشتیبان، متن پیامک مطابق دامنه و اجازهٔ
کاربر لازم است. `http://woo-theme-1405.local` معیار آزمون عملیاتی WebOTP نیست.
مدیر رمز مرورگر نیز ممکن است تابع تنظیمات و رضایت کاربر باشد.

## REST و قرارداد درخواست‌ها

همهٔ مسیرها POST و زیر `/wp-json/voiceweb-auth/v1/` هستند. اجرای callback به guard داخلی
وابسته است؛ permission_callback عمومی به معنی حذف Origin/CSRF نیست.

| مسیر | ورودی/نتیجهٔ اصلی |
|---|---|
| `session` | ایجاد/خواندن cookie دستگاه؛ csrf، methods مرتب، sms_available، google_available، logged_in و account_url |
| `request-code` | phone؛ challenge، phone استاندارد، expires_in و resend_after |
| `verify-code` | challenge + code + remember/redirect_to؛ ورود یا registration_required |
| `register` | challenge تأییدشده + username/password + remember/redirect_to؛ ورود |
| `password-login` | identity/password؛ challenge اختیاری برای اتصال حساب قدیمی؛ ورود |
| `request-email-code` | email و google_proof اختیاری برای اتصال گوگل؛ challenge، email، expires_in، resend_after |
| `verify-email-code` | challenge/code و remember/redirect_to؛ ورود یا ساخت حساب با ایمیل تأییدشده |
| `google-start` | remember/redirect_to؛ URL مجوز گوگل بدون کلید محرمانه |

callback گوگل استثنائاً GET به URI پنل است؛ Origin ندارد و به‌جایش state یک‌بارمصرف،
انقضا و cookie همان مرورگر را پیش از هر تبادل کد بررسی می‌کند.

ابتدا session با Origin یا Referer همان سایت درخواست می‌شود. مسیرهای بعدی cookie خصوصی
`vwa_device` و header `X-VWA-CSRF` لازم دارند. scheme/host/port باید دقیقاً همان سایت باشد.
در Postman یا تست HTTP نیز guard را حذف نکن؛ session و cookie/header معتبر فراهم کن.

cookie دستگاه ۶۴ نویسهٔ hex، HttpOnly، SameSite=Lax و ۳۰روزه است؛ روی HTTPS دارای Secure
است. CSRF، HMAC وابسته به cookie و bucket ساعتی است؛ bucket فعلی و قبلی پذیرفته می‌شوند.
challenge مرورگر دیگر معتبر نیست. پاسخ REST `no-store, private, max-age=0` و
`Vary: Origin, Cookie` دارد. CDN نباید session، OTP یا پاسخ ورود را cache کند.

خطاهای اعتبارسنجی معمولاً ۴۰۰، guard و سیاست دسترسی ۴۰۳، رمز نادرست ۴۰۱، محدودیت تلاش
۴۲۹ و سرویس/خطای داخلی ۵۰۳ هستند؛ نام خطا با `vwa_` شروع می‌شود. UI از متن خوانا استفاده
می‌کند و اطلاعات خام سرویس به مشتری نشت نمی‌کند.

## OTP، محدودیت تلاش و هم‌زمانی

OTP با random_int بین ۱۰۰۰۰۰ و ۹۹۹۹۹۹ ساخته می‌شود. فقط HMAC کد، challenge و binding
در جدول است؛ کد خام ذخیره نمی‌شود. اعتبار پیش‌فرض ۳۰۰ ثانیه و فاصلهٔ ارسال ۶۰ ثانیه است.
تنظیم معتبر برای عمر کد ۱۸۰–۶۰۰ و فاصلهٔ ارسال ۴۵–۱۸۰ ثانیه است.

پنج کد غلط challenge را مصرف می‌کند. ارسال جدید پس از موفقیت، challengeهای فعال/تأییدشدهٔ
قبلی همان موبایل و دستگاه را مصرف می‌کند. تأیید برای ثبت‌نام ده دقیقه اعتبار دارد؛ این
اثبات نیز یک‌بارمصرف است. تراکنش و قفل ردیف مانع ثبت‌نام هم‌زمان یا استفادهٔ دوباره می‌شوند.

| محدودیت | سقف |
|---|---|
| ارسال از IP | ۳۰ در ساعت |
| ارسال برای موبایل | ۳ در ۱۵ دقیقه و ۱۰ در روز |
| ارسال ایمیل | ۳۰ در ساعت از IP، ۳ در ۱۵ دقیقه و ۱۰ در روز برای هر آدرس |
| بررسی کد ایمیلی | ۱۰۰ در ۱۵ دقیقه از IP |
| شروع ورود گوگل | ۳۰ در ۱۵ دقیقه از IP |
| بررسی کد از IP | ۱۰۰ در ۱۵ دقیقه |
| ثبت‌نام از دستگاه | ۲۰ در ۱۵ دقیقه |
| ورود با رمز از IP | ۳۰ در ۱۵ دقیقه |
| ورود با رمز برای هویت استاندارد | ۱۰ در ۱۵ دقیقه |

rate limit در bucket زمانی دیتابیس ذخیره می‌شود، نه شمارندهٔ صرفاً JS؛ تغییر نام کاربری
به ایمیل/موبایل همان حساب سقف رمز آن حساب را دور نمی‌زند. lease اتمی ارسال برای موبایل
از ارسال هم‌زمان جلوگیری می‌کند. پراکسی‌هدرها پیش‌فرض مورد اعتماد نیستند؛ برای استقرار
پشت reverse proxy از `voiceweb_auth_client_ip` با resolver مورد اعتماد استفاده کن.

## مدل داده و چرخهٔ نگهداری

prefix از `$wpdb->prefix` گرفته می‌شود؛ در راهنما فرض `wp_` نکن. جدول‌ها InnoDB هستند:

| جدول | داده و قید مهم |
|---|---|
| `voiceweb_auth_challenges` | id HMAC، phone، otp_hash، binding_hash، state، attempts، created_at/expires_at |
| `voiceweb_auth_phones` | phone کلید اصلی، user_id یکتا، username_key HMAC یکتا، verified_at |
| `voiceweb_auth_limits` | کلید HMAC + bucket، hits، owner_hash برای lease و expires_at |
| `voiceweb_auth_flows` | درخواست ایمیل/گوگل؛ id و code/binding به‌صورت HMAC، payload رمزگذاری‌شده، state/attempts/expiry |
| `voiceweb_auth_identities` | کلید HMAC شناسهٔ ثابت گوگل به user_id؛ قفل مشترک ساخت حساب با ایمیل/گوگل |

state درخواست `pending → active → verified → consumed` است. failed-send حذف/غیرفعال
می‌شود؛ code مصرف‌شده قابل بازیابی نیست. کاربر و هش رمز در جدول‌های استاندارد WordPress
قرار دارند. `_voiceweb_verified_phone` متای هویت و billing_phone دادهٔ مشتری Woo است.
ثبت‌نام اتمی از ایجاد نام کاربری/تلفن تکراری جلوگیری می‌کند.

option `voiceweb_auth_db_version` با نسخهٔ فعلی افزونه مقایسه می‌شود. cron روزانه
`voiceweb_auth_cleanup` فقط challenge، flow و limit منقضی را پاک می‌کند. غیرفعال‌سازی cron را
برمی‌دارد، ولی کاربران و اتصال موبایل را حذف نمی‌کند. حذف کاربر، اتصال آن را پاک می‌کند.
backup و انتقال شامل جدول‌های افزونه، users/usermeta و پیکربندی محرمانه باشد.

آخرین نتیجهٔ فنی SMS در option `voiceweb_auth_sms_status` فقط با زمان، provider،
http_status و provider_status ثبت می‌شود؛ این option متن پیام، کد یا شماره را ندارد.
برای عیب‌یابی پاسخ خام سرویس یا آرایهٔ تنظیمات را dump نکن.

## نقشهٔ توسعه

| فایل در `wp-content/plugins/voiceweb-auth/` | مسئولیت |
|---|---|
| `voiceweb-auth.php` | metadata، autoload، activation/deactivation و helper عمومی |
| `includes/class-plugin.php` | boot، ثبت بخش‌ها، path/url |
| `includes/class-auth.php` | REST، flow ورود/ثبت‌نام و کوکی بومی |
| `includes/class-database.php` | schema، تراکنش، challenge، limit و اتصال موبایل |
| `includes/class-security.php` | رقم/موبایل، HMAC، دستگاه، Origin و CSRF |
| `includes/class-sms.php` | انتخاب gateway و مهر افراز |
| `includes/class-kavenegar.php` | Lookup کاوه‌نگار و اعتبارسنجی پاسخ |
| `includes/class-google.php` | شروع OAuth، callback عمومی، PKCE، state/nonce و اتصال sub |
| `includes/class-settings.php` | تنظیمات خصوصی، رمزگذاری و اعتبارسنجی |
| `includes/class-ui.php` / `class-text.php` | markup، shortcode، asset و متن رابط |
| `templates/auth.php` / `woocommerce-login.php` | فرم مستقل و مهمان حساب Woo |
| `assets/auth.js` / `auth.css` | رفتار، autofill و استایل مستقل |
| `assets/settings.js` | نمایش تنظیمات سرویس منتخب |

| hook | قرارداد |
|---|---|
| `voiceweb_auth_sms_gateway` | جایگزین نمونهٔ مشتق‌شده از `VoiceWeb\Auth\SMS` با configured/send |
| `voiceweb_auth_kavenegar_api_key` | key خصوصی از لایهٔ پیکربندی |
| `voiceweb_auth_asset_url` | base URL پوشه برای محل سفارشی |
| `voiceweb_auth_account_url` | مقصد حساب |
| `voiceweb_auth_registration_enabled` | سیاست ثبت‌نام |
| `voiceweb_auth_registration_errors` | اعتبارسنجی افزوده، خروجی WP_Error |
| `voiceweb_auth_allow_sms_login` | allowed + WP_User |
| `voiceweb_auth_client_ip` | resolver IP |
| `voiceweb_auth/mobile_navigation_items` | افزودن markup آیتم نوار؛ action، نه filter آرایه |
| `voiceweb_auth_registered` | action PHP پس از ساخت حساب |
| `voiceweb:authenticated` | رویداد مرورگر پس از ورود |

برای امضای کامل هر callback، محل do_action/apply_filters در کد را بخوان.
آزمون‌ها `regression.php`، `module-bootstrap.php`، `sms-gateways.php` و `browser-smoke.cjs`
در پوشهٔ tests هستند. فرمان و حدود آزمون در [RUNBOOK](./RUNBOOK.fa.md) آمده است.

## منابع API استفاده‌شده

مسیر پیاده‌سازی با [REST مهر افراز](https://mehrafraz.com/fullrest/Help/Api/POST-api-Send)،
[Lookup کاوه‌نگار](https://kavenegar.com/rest.html) و
[WebOTP و متن پیامک](https://developer.chrome.com/docs/identity/web-apis/web-otp) مستند شده است.
پیش از تغییر قرارداد سرویس، مستند رسمی همان سرویس و تست پاسخ‌های خطا را دوباره بررسی کن.
