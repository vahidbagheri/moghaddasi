<?php
/** Shared controls for the student support desk and the license archive. */
defined( 'ABSPATH' ) || exit;

function mm_academy_license_inputs(): void {
    ?>
    <div class="mm-key-fields">
        <label>شناسهٔ لایسنس
            <input name="remote_id" type="text" dir="ltr" autocomplete="off" spellcheck="false" pattern="[a-fA-F0-9]{24}" maxlength="24" placeholder="ID" required>
        </label>
        <label>کلید لایسنس
            <input name="remote_key" type="password" dir="ltr" autocomplete="new-password" minlength="30" maxlength="10000" placeholder="Key" required>
        </label>
    </div>
    <label><input type="checkbox" name="confirmed_owner" value="1" required> مالک، دوره و بخش‌های خریداری‌شده را در پنل تطبیق دادم.</label>
    <?php
}

function mm_academy_license_action_heading( string $icon, string $title, string $hint ): void {
    ?>
    <summary>
        <span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
        <span><?php echo esc_html( $title ); ?><small><?php echo esc_html( $hint ); ?></small></span>
        <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
    </summary>
    <?php
}

function mm_academy_license_controls( array $row, array $rights, array $quota ): void {
    $id = (int) $row['id'];
    $state = $row['state'];
    $revoked = 'revoked' === $state;
    $remote = $revoked ? '' : $row['remote_id'];
    $review = in_array( $state, array( 'creating', 'needs_review' ), true );
    $active = count( array_filter( $rights, static fn( $right ) => 'active' === $right['state'] ) );
    $history = mm_academy_revoked_history( $row );
    $ready = array_key_exists( 'revoked_history', $row ) && null !== $history;
    $open = mm_academy_license_device_request( $id );
    $url = admin_url( 'admin-post.php' );
    $group = 'mm-license-' . $id;
    $archived = ! in_array( get_post_status( (int) $row['course_id'] ), array( 'publish', 'private' ), true );
    ?>
    <div class="mm-key-info">
        <span>شناسهٔ اسپات‌پلیر
            <?php if ( $remote ) : ?><code dir="ltr" data-mm-copy="شناسهٔ اسپات‌پلیر"><?php echo esc_html( $remote ); ?></code>
            <?php else : ?><strong><?php echo $revoked ? 'باطل شده' : 'ثبت نشده'; ?></strong><?php endif; ?>
        </span>
        <span>دسترسی فعال <strong><?php echo esc_html( number_format_i18n( $active ) ); ?></strong></span>
        <span>سقف کل دستگاه <strong><?php echo esc_html( number_format_i18n( $quota['p0'] ) ); ?></strong></span>
        <a href="https://panel.spotplayer.ir/" target="_blank" rel="noopener noreferrer">پنل اسپات‌پلیر <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
    </div>
    <?php if ( $archived && $active ) : ?>
        <p class="mm-key-note">این دوره در فروشگاه عرضه نمی‌شود. اطلاعات خرید و دسترسی دانشجو محفوظ است.</p>
    <?php endif; ?>
    <?php if ( ! $ready || $open < 0 ) : ?>
        <p class="mm-key-note is-warning">سابقهٔ لایسنس یا درخواست دستگاه در دسترس نیست. ساختار جدول‌های آکادمی را بررسی کنید.</p>
    <?php elseif ( $open && $active ) : ?>
        <p class="mm-key-note">برای تغییر کلید، ابتدا <a href="<?php echo esc_url( mm_academy_spot_url( 'replacements', array( 'license_id' => $id ) ) ); ?>">درخواست تعویض دستگاه #<?php echo $open; ?></a> را تعیین تکلیف کنید.</p>
    <?php endif; ?>
    <?php if ( $revoked && $active ) : ?>
        <p class="mm-key-note">لایسنس قبلی باطل شده و خرید دانشجو محفوظ است. برای ادامهٔ پخش، یک لایسنس جدید صادر یا دستی ثبت کنید.</p>
    <?php elseif ( ! empty( $row['last_error'] ) && ! $revoked ) : ?>
        <p class="mm-key-note is-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><?php echo esc_html( $row['last_error'] ); ?></p>
    <?php elseif ( ! $active ) : ?>
        <p class="mm-key-note">بدون دسترسی فعال، صدور و ثبت دستی لایسنس امکان‌پذیر نیست.</p>
    <?php endif; ?>

    <div class="mm-key-actions">
        <?php if ( $active && $revoked && $ready && ! $open ) : ?>
            <details name="<?php echo esc_attr( $group ); ?>">
                <?php mm_academy_license_action_heading( 'plus-alt2', 'صدور لایسنس جدید', 'با دسترسی و سهمیهٔ همین خرید' ); ?>
                <form method="post" action="<?php echo esc_url( $url ); ?>">
                    <?php mm_academy_access_admin_fields( $row ); ?>
                    <label><input type="checkbox" name="confirmed_new" value="1" required> بررسی کردم که برای این خرید لایسنس جایگزین صادر نشده است.</label>
                    <button class="button button-primary" name="operation" value="issue-new" data-mm-confirm="درخواست صدور یک کلید جدید به اسپات‌پلیر ارسال شود؟">صدور لایسنس جدید</button>
                </form>
            </details>
        <?php elseif ( $active && ! $revoked && 'revocation_required' !== $state ) : ?>
            <details name="<?php echo esc_attr( $group ); ?>">
                <?php mm_academy_license_action_heading( 'update', $remote ? 'همگام‌سازی مجدد' : 'تلاش دوباره برای صدور', $remote ? 'به‌روزرسانی همین لایسنس' : 'اگر کلیدی صادر نشده است' ); ?>
                <form method="post" action="<?php echo esc_url( $url ); ?>">
                    <?php mm_academy_access_admin_fields( $row ); ?>
                    <?php if ( ! $remote ) : ?>
                        <label><input type="checkbox" name="confirmed_absent" value="1" required> در پنل بررسی کردم که برای این درخواست لایسنسی صادر نشده است.</label>
                        <button class="button button-primary" name="operation" value="<?php echo $review ? 'retry-create' : 'retry'; ?>" data-mm-confirm="درخواست صدور دوبارهٔ لایسنس ثبت شود؟">تلاش دوباره برای صدور</button>
                    <?php else : ?>
                        <p>محدودهٔ درس‌ها و سقف دستگاه‌های همین کلید بر اساس خرید دانشجو به‌روز می‌شود.</p>
                        <?php if ( $review ) : ?><label><input type="checkbox" name="confirmed_review" value="1" required> مالک، دوره و فعال بودن لایسنس را در پنل بررسی کردم.</label><?php endif; ?>
                        <button class="button button-primary" name="operation" value="retry">همگام‌سازی مجدد</button>
                    <?php endif; ?>
                </form>
            </details>
        <?php endif; ?>
        <?php if ( $active && ! $remote && 'revocation_required' !== $state && $ready && ! $open ) : ?>
            <details name="<?php echo esc_attr( $group ); ?>">
                <?php mm_academy_license_action_heading( 'admin-network', 'ثبت دستی لایسنس', 'اتصال کلید موجود در پنل' ); ?>
                <form method="post" action="<?php echo esc_url( $url ); ?>">
                    <?php mm_academy_access_admin_fields( $row ); ?>
                    <p>شناسه و کلید فعال را از پنل مدرس کپی کنید. سهمیه و بخش‌های خرید با همین لایسنس همگام می‌شود.</p>
                    <?php mm_academy_license_inputs(); ?>
                    <button class="button button-primary" name="operation" value="link" data-mm-confirm="این کلید به حساب دانشجو متصل شود؟">ثبت دستی لایسنس</button>
                </form>
            </details>
        <?php endif; ?>
        <?php if ( ( $remote || $review ) && $ready && ( ! $open || ! $active ) ) : ?>
            <details name="<?php echo esc_attr( $group ); ?>" class="mm-key-danger">
                <?php mm_academy_license_action_heading( 'dismiss', 'ابطال لایسنس', $active ? 'حفظ خرید و امکان صدور جایگزین' : 'ثبت لغو نهایی در پنل' ); ?>
                <form method="post" action="<?php echo esc_url( $url ); ?>">
                    <?php mm_academy_access_admin_fields( $row ); ?>
                    <p>ابتدا لایسنس را در <a href="https://panel.spotplayer.ir/" target="_blank" rel="noopener noreferrer">پنل اسپات‌پلیر</a> باطل کنید. این دکمه فقط ابطال را در سایت ثبت و کلید را از حساب دانشجو پنهان می‌کند.</p>
                    <?php if ( ! $remote ) : ?>
                        <p>اگر صدور قبلی را در پنل پیدا کردید و آن را باطل کردید، مشخصات همان لایسنس را وارد کنید.</p>
                        <?php mm_academy_license_inputs(); ?>
                    <?php endif; ?>
                    <label><input type="checkbox" name="confirmed_revoked" value="1" required> ابطال کامل این لایسنس را در پنل مدرس تأیید می‌کنم.</label>
                    <button class="button" name="operation" value="<?php echo $active ? 'revoke-license' : 'confirm-revoked'; ?>" data-mm-confirm="ابطال این کلید در سایت ثبت شود؟ این عملیات قابل بازگشت نیست.">ثبت ابطال لایسنس</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
    <?php if ( $remote && $active && ! $open && $ready ) : ?>
        <p class="description">برای صدور لایسنس جدید یا ثبت دستی کلید دیگر، ابتدا ابطال لایسنس فعلی را ثبت کنید.</p>
    <?php endif; ?>
    <?php if ( $history ) : ?>
        <details>
            <summary>لایسنس‌های باطل‌شده (<?php echo esc_html( number_format_i18n( count( $history ) ) ); ?>)</summary>
            <ul>
                <?php foreach ( array_reverse( $history ) as $entry ) : ?>
                    <li><code dir="ltr" data-mm-copy="شناسهٔ لایسنس باطل‌شده"><?php echo esc_html( $entry['remote_id'] ); ?></code>
                        <bdi><?php echo esc_html( get_date_from_gmt( $entry['at'], 'Y/m/d H:i' ) ); ?></bdi> · کاربر #<?php echo (int) $entry['actor']; ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
    <?php
}
