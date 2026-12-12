<?php
/** Isolated regression tests: php tests/advisor-unit.php. No database or provider requests. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function add_shortcode( ...$args ) {}
function wp_html_excerpt( $text, $length ) { return mb_substr( strip_tags( $text ), 0, $length ); }
function wp_json_encode( $value, $flags ) { return json_encode( $value, $flags ); }

require dirname( __DIR__ ) . '/includes/advisor.php';
require dirname( __DIR__ ) . '/includes/migration.php';

$tests = 0;
function check( $condition, $message ) {
    global $tests;
    ++$tests;
    if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $message ); }
}

$catalog = array();
$ids = array();
foreach ( mm_academy_seed_catalogue() as $index => $course ) {
    $id = $index + 1;
    $sections = array();
    foreach ( $course['sections'] as $section_index => $title ) {
        $sections[] = array( 'id' => $id . '-' . $section_index, 'title' => $title, 'description' => '', 'keywords' => $course['keywords'], 'level' => '', 'minutes' => 0 );
    }
    $catalog[ $id ] = array( 'course_id' => $id, 'title' => $course['title'], 'summary' => $course['summary'], 'sections' => $sections );
    $ids[ $course['slug'] ] = $id;
}

check( mm_academy_advisor_normalize( 'تصميم‌گيریِ، ٣٠ دقيقه' ) === 'تصمیم گیری 30 دقیقه', 'Persian orthography and digits' );
check( mm_academy_advisor_rank( 'می‌خواهم درباره معنای زندگی بیشتر یاد بگیرم', $catalog )[0] === $ids['meaning-of-life'], 'Exact public course title outranks related sections' );
check( mm_academy_advisor_rank( 'برای آشنایی با فلسفه از کجا شروع کنم؟', $catalog )[0] === $ids['philosophy-of-religion'], 'Philosophy title outranks shared keywords' );
check( mm_academy_advisor_rank( 'برای فهم فقدان و عزاداری دنبال آموزش هستم', $catalog )[0] === $ids['understanding-grief'], 'Related Persian terms find grief course' );
check( mm_academy_advisor_rank( 'برنامه نویسی', $catalog ) === array(), 'Unrelated query does not give a course' );
check( mm_academy_advisor_rank( 'زندگی', $catalog ) === array(), 'Generic word alone does not give a course' );
check( mm_academy_advisor_rank( 'تنها', $catalog ) === array(), 'Does not mistake a substring for a full word' );

$select = mm_academy_advisor_query( 'تصمیم‌گیری برای احساس تنهایی' );
$ranked = mm_academy_advisor_matches( $select, $catalog );
$chosen = mm_academy_advisor_local( $select, $ranked )['recommendations'][0];
check( $chosen['section_ids'] === array( $ids['existential-psychotherapy'] . '-2' ), 'Direct lesson matches win over inherited course keywords' );

$prior = array( 'برای فلسفه دوره می‌خواهم.', 'نمونه پاسخ درباره سوگ.' );
$short = mm_academy_advisor_topic( mm_academy_advisor_query( 'کدام کوتاه‌تر است؟' ), $prior );
check( $short['short'] && isset( $short['terms']['فلسفه'] ) && ! isset( $short['terms']['سوگ'] ), 'Time refinement uses the previous user topic and ignores the guide response' );
$new = mm_academy_advisor_topic( mm_academy_advisor_query( 'سرفصل کوتاه درباره سوگ' ), $prior );
check( isset( $new['terms']['سوگ'] ) && ! isset( $new['terms']['فلسفه'] ), 'User can change topics while refining' );

$philosophy = $ids['philosophy-of-religion'];
$catalog[ $philosophy ]['sections'][0]['minutes'] = 35;
$catalog[ $philosophy ]['sections'][0]['level'] = 'advanced';
$catalog[ $philosophy ]['sections'][1]['minutes'] = 14;
$catalog[ $philosophy ]['sections'][1]['level'] = 'beginner';

$beginner = mm_academy_advisor_topic( mm_academy_advisor_query( 'همین موضوع، مقدماتی، کمتر از ۳۰ دقیقه' ), $prior );
$ranked = mm_academy_advisor_matches( $beginner, $catalog );
$recommendations = mm_academy_advisor_local( $beginner, $ranked )['recommendations'];
check( count( $recommendations ) === 1 && $recommendations[0]['section_ids'] === array( $philosophy . '-1' ), 'Time and level select a matching recorded section' );

$too_short = mm_academy_advisor_topic( mm_academy_advisor_query( 'همین موضوع، حداکثر ۱۲ دقیقه' ), $prior );
$ranked = mm_academy_advisor_matches( $too_short, $catalog );
check( mm_academy_advisor_local( $too_short, $ranked )['recommendations'] === array(), 'An explicit duration excludes over-length and undocumented sections' );
$followups = mm_academy_advisor_followups( $catalog, $too_short, $ranked, array() );
check( count( $followups ) === 1 && mm_academy_advisor_query( $followups[0]['prompt'] )['continuation'], 'No verified duration offers a grounded retry' );

$context = mm_academy_advisor_context( 'درباره فلسفه', $catalog, array_keys( $ranked ) );
check( array_key_first( $context ) === $philosophy, 'Provider sees ranked courses first' );
check( mm_academy_advisor_valid_recommendation( array( 'course_id' => $philosophy, 'section_ids' => array( $philosophy . '-1' ) ), $context ), 'Valid course and lesson IDs match the provider context' );
check( ! mm_academy_advisor_valid_recommendation( array( 'course_id' => -$philosophy, 'section_ids' => array() ), $context ), 'Invalid IDs are rejected without numeric coercion' );
check( ! mm_academy_advisor_valid_recommendation( array( 'course_id' => $philosophy, 'section_ids' => array( 'unknown' ) ), $context ), 'Unknown section IDs are rejected' );

echo 'PASS: ' . $tests . " advisor assertions\n";
