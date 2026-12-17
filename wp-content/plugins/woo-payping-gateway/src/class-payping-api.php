<?php
namespace WooPayping;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Thin HTTP client for the PayPing v3 payment API.
 *
 * The gateway class builds request bodies and applies its public filters,
 * then hands the final request here. Everything the remote API returns is
 * normalized into a Result object so callers never parse raw responses.
 * The Bearer token is only used to build the request; it never leaves
 * this class and is never part of a Result.
 */
final class Payping_Api {

    /**
     * POST /pay — create a payment, return its code and start URL fragment.
     */
    public function create_payment( $url, $args ) {
        if ( is_array( $args['headers'] ?? null ) && 'Bearer ' === ( $args['headers']['Authorization'] ?? null ) ) {
            return Result::fail( 0, __( 'توکن پی‌پینگ در تنظیمات پرداخت فروشگاه وارد نشده است. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' ) );
        }

        $response = wp_safe_remote_post( $url, $args );

        if ( is_wp_error( $response ) ) {
            return self::payment_connection_error( $response );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $json = json_decode( (string) $body, true );

        $request_id = self::payment_support_id( wp_remote_retrieve_header( $response, 'x-paypingrequest-id' ) );

        if ( 200 === $code && is_string( $json['paymentCode'] ?? null ) && '' !== sanitize_text_field( $json['paymentCode'] ) ) {
            return Result::ok( $code )
                ->set( 'payment_code', sanitize_text_field( (string) $json['paymentCode'] ) )
                ->set( 'request_id', $request_id );
        }

        // The provider can echo request data in its error text. Use structured
        // diagnostics so that checkout and order history can both use the result.
        return Result::fail( $code, self::payment_response_message( $code, $json ) )
            ->set( 'request_id', $request_id )
            ->set( 'trace_id', self::payment_support_id( $json['paypingTraceId'] ?? '' ) )
            ->set( 'provider_code', filter_var( $json['metaData']['code'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 999999 ) ) ) );
    }

    private static function payment_response_message( $status, $json ) {
        switch ( $status ) {
            case 200:
                return __( 'پی‌پینگ پاسخ داد، اما کد لازم برای باز کردن درگاه را برنگرداند. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
            case 400:
            case 422:
                $fields = is_array( $json['errors'] ?? null ) ? array_change_key_case( $json['errors'], CASE_LOWER ) : array();
                if ( isset( $fields['amount'] ) ) {
                    return __( 'پی‌پینگ مبلغ سفارش را نپذیرفت. برای بررسی مبلغ با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
                }
                if ( isset( $fields['returnurl'] ) ) {
                    return __( 'پی‌پینگ نشانی بازگشت به فروشگاه را نپذیرفت. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
                }
                if ( isset( $fields['payeridentity'] ) || isset( $fields['payername'] ) ) {
                    return __( 'پی‌پینگ مشخصات پرداخت‌کننده را نپذیرفت. نام، ایمیل و شمارهٔ موبایل ثبت‌شده در سفارش را بررسی کنید.', 'woo-payping-gateway' );
                }
                return __( 'پی‌پینگ اطلاعات درخواست پرداخت را نپذیرفت. برای بررسی سفارش با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
            case 401:
                return __( 'پی‌پینگ احراز هویت فروشگاه را نپذیرفت و لینک پرداخت ساخته نشد. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
            case 403:
                return __( 'پی‌پینگ به فروشگاه اجازهٔ ساخت لینک پرداخت نداد. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
            case 404:
                return __( 'سرویس ساخت لینک پرداخت در نشانی پی‌پینگ در دسترس نبود. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
            case 429:
                return __( 'پی‌پینگ موقتاً درخواست پرداخت بیشتری نمی‌پذیرد. چند دقیقه بعد دوباره تلاش کنید.', 'woo-payping-gateway' );
        }

        if ( $status >= 500 && $status < 600 ) {
            return __( 'سرویس پی‌پینگ هنگام ساخت لینک پرداخت خطا داد. کمی بعد دوباره تلاش کنید.', 'woo-payping-gateway' );
        }

        return __( 'پی‌پینگ لینک پرداخت را صادر نکرد. برای بررسی سفارش با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
    }

    private static function payment_connection_error( $error ) {
        $curl_code = preg_match( '/\bcURL error (\d{1,3}):/i', $error->get_error_message(), $matches ) ? (int) $matches[1] : 0;
        if ( 28 === $curl_code ) {
            $message = __( 'پاسخ پی‌پینگ به‌موقع نرسید. کمی بعد دوباره تلاش کنید.', 'woo-payping-gateway' );
        } elseif ( 6 === $curl_code ) {
            $message = __( 'سرور فروشگاه نتوانست نشانی پی‌پینگ را پیدا کند. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
        } elseif ( in_array( $curl_code, array( 35, 51, 60, 77 ), true ) ) {
            $message = __( 'برقراری ارتباط امن فروشگاه با پی‌پینگ ناموفق بود. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
        } elseif ( 'http_request_not_executed' === $error->get_error_code() ) {
            $message = __( 'تنظیمات وردپرس اجازهٔ ارتباط با پی‌پینگ را نداد. با پشتیبانی فروشگاه تماس بگیرید.', 'woo-payping-gateway' );
        } else {
            $message = __( 'سرور فروشگاه نتوانست از پی‌پینگ پاسخ بگیرد. کمی بعد دوباره تلاش کنید.', 'woo-payping-gateway' );
        }

        return Result::fail( 0, $message )->set( 'curl_code', $curl_code );
    }

    private static function payment_support_id( $value ) {
        return is_string( $value ) && preg_match( '/\A[A-Za-z0-9_:\-]{1,100}\z/', $value ) ? $value : '';
    }

    /**
     * POST /pay/verify — confirm a payment.
     *
     * A 409 with metaData code 110 means the payment was already verified
     * before; the result is flagged so the caller can treat it as success.
     */
    public function verify_payment( $url, $args ) {
        $response = wp_safe_remote_post( $url, $args );

        if ( is_wp_error( $response ) ) {
            return Result::from_wp_error( $response );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $json = json_decode( (string) $body, true );

        $result = ( 200 === $code )
            ? Result::ok( $code )
            : Result::fail( $code, self::error_message( $body, $code ) );

        $result->set( 'body', is_array( $json ) ? $json : [] )
            ->set( 'trace_id', self::trace_id( $body ) );

        if ( 409 === $code && 110 === (int) ( $json['metaData']['code'] ?? 0 ) ) {
            $result->duplicate = true;
        }

        return $result;
    }

    /**
     * GET against the refund service (status, balance, configuration).
     *
     * The refund service lives under /v1/refund on the same host and speaks
     * plain JSON instead of the problem+json the payment API uses, so its
     * bodies are handed to the caller untouched.
     */
    public function refund_get( $url, $args ) {
        $response = wp_safe_remote_get( $url, $args );

        if ( is_wp_error( $response ) ) {
            return Result::from_wp_error( $response );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $json = json_decode( (string) $body, true );

        if ( 200 === $code && is_array( $json ) ) {
            return Result::ok( $code )
                ->set( 'body', $json )
                ->set( 'trace_id', self::trace_id( $body ) );
        }

        return Result::fail( $code, self::error_message( $body, $code ) )
            ->set( 'trace_id', self::trace_id( $body ) );
    }

    /**
     * POST against the refund service (create refund, cancel, initialize).
     */
    public function refund_post( $url, $args ) {
        $response = wp_safe_remote_post( $url, $args );

        if ( is_wp_error( $response ) ) {
            return Result::from_wp_error( $response );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $json = json_decode( (string) $body, true );

        if ( 200 === $code ) {
            return Result::ok( $code )
                ->set( 'body', is_array( $json ) ? $json : [] )
                ->set( 'trace_id', self::trace_id( $body ) );
        }

        return Result::fail( $code, self::error_message( $body, $code ) )
            ->set( 'trace_id', self::trace_id( $body ) );
    }

    /**
     * Human readable message for a failed PayPing API response.
     *
     * PayPing replies with RFC 7807 problem+json errors where the
     * description for the merchant sits in metaData.errors. Unknown
     * payloads fall back to the raw body, or a generic message when the
     * body is empty or too long to be useful.
     */
    public static function error_message( $body, $status_code ) {
        $data     = json_decode( (string) $body, true );
        $messages = [];

        if ( is_array( $data ) ) {
            foreach ( $data['metaData']['errors'] ?? [] as $error ) {
                if ( ! empty( $error['message'] ) ) {
                    $messages[] = sanitize_text_field( $error['message'] );
                }
            }

            // The refund service validates with a dictionary of messages
            // per field instead of the metaData list the payment API uses.
            if ( ! $messages && ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
                foreach ( $data['errors'] as $error_messages ) {
                    if ( is_array( $error_messages ) ) {
                        foreach ( $error_messages as $error_message ) {
                            if ( ! empty( $error_message ) ) {
                                $messages[] = sanitize_text_field( (string) $error_message );
                            }
                        }
                    } elseif ( ! empty( $error_messages ) ) {
                        $messages[] = sanitize_text_field( (string) $error_messages );
                    }
                }
            }

            if ( ! $messages && ! empty( $data['detail'] ) ) {
                $messages[] = sanitize_text_field( $data['detail'] );
            }
        }

        if ( ! $messages ) {
            $raw = trim( wp_strip_all_tags( (string) $body ) );
            $messages[] = ( '' !== $raw && mb_strlen( $raw ) <= 200 )
                ? $raw
                : sprintf( __( 'خطای نامشخص در ارتباط با درگاه پی‌پینگ (کد %s)', 'woo-payping-gateway' ), $status_code );
        }

        $message = implode( ' | ', $messages );

        $error_code = (int) ( $data['metaData']['code'] ?? 0 );
        if ( $error_code ) {
            $message .= ' | ' . __( 'کد خطا', 'woo-payping-gateway' ) . ': ' . $error_code;
        }

        return $message;
    }

    /**
     * PayPing puts its support trace id on every error body.
     */
    private static function trace_id( $body ) {
        $data = json_decode( (string) $body, true );
        return isset( $data['paypingTraceId'] ) ? sanitize_text_field( (string) $data['paypingTraceId'] ) : '';
    }
}

/**
 * One API call outcome. ok/duplicate speak for themselves, extras carry
 * whatever the specific call returned (payment_code, body, trace_id, ...).
 */
final class Result {

    public $ok          = false;
    public $status_code = 0;
    public $message     = '';
    public $duplicate   = false;
    public $extras      = [];

    public function __construct( $ok, $status_code, $message ) {
        $this->ok          = $ok;
        $this->status_code = (int) $status_code;
        $this->message     = (string) $message;
    }

    public static function ok( $status_code ) {
        return new self( true, $status_code, '' );
    }

    public static function fail( $status_code, $message ) {
        return new self( false, $status_code, $message );
    }

    public static function from_wp_error( $wp_error ) {
        return self::fail( 0, $wp_error->get_error_message() );
    }

    public function set( $key, $value ) {
        $this->extras[ $key ] = $value;
        return $this;
    }

    public function get( $key, $default = '' ) {
        return array_key_exists( $key, $this->extras ) ? $this->extras[ $key ] : $default;
    }
}
