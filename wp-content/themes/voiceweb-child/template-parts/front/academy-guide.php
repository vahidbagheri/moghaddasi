<?php
/** Adds course discovery to the ORIGINAL VoiceWeb home; all native blocks remain. */
defined( 'ABSPATH' ) || exit;
if ( ! shortcode_exists( 'mm_academy_advisor' ) ) { return; }
?>
<section class="vw-store-section mm-voiceweb-advisor" aria-labelledby="mm-home-advisor-title" dir="rtl">
  <div class="vw-store-heading"><div><span class="vw-store-eyebrow">راهنمای یادگیری</span>
      <h2 id="mm-home-advisor-title">کدام آموزش برای شما مناسب است؟</h2>
      <p>موضوع یا هدف خود را بنویسید تا از میان دوره‌ها و سرفصل‌های موجود راهنمایی شوید.</p>
  </div></div>
  <?php echo do_shortcode( '[mm_academy_advisor]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted shortcode output. ?>
</section>
