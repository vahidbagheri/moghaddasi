<?php
/** Adds course discovery to the ORIGINAL VoiceWeb home; all native blocks remain. */
defined( 'ABSPATH' ) || exit;
if ( ! shortcode_exists( 'mm_academy_advisor' ) ) { return; }
?>
<div class="vw-store-section mm-voiceweb-advisor" id="learning-guide">
  <?php echo do_shortcode( '[mm_academy_advisor]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted shortcode output. ?>
</div>
