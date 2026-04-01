<?php
/**
 * sms.php — SMS OTP sender via Fast2SMS (India)
 * Free tier at https://www.fast2sms.com
 * Configure: Admin → Settings → SMS/OTP → paste Authorization key
 */

function smsSendOtp($conn, $to_phone, $otp, $site_name = 'BlogSite') {
    // Normalize to 10-digit Indian number
    $digits = preg_replace('/\D/', '', $to_phone);
    if (strlen($digits) === 12 && substr($digits, 0, 2) === '91') $digits = substr($digits, 2);
    if (strlen($digits) === 11 && $digits[0] === '0')              $digits = substr($digits, 1);

    if (strlen($digits) !== 10) {
        return ['ok' => false, 'error' => 'Please enter a valid 10-digit Indian mobile number.'];
    }

    $api_key = function_exists('getSetting') ? getSetting($conn, 'fast2sms_api_key', '') : '';

    if (empty($api_key)) {
        return ['ok' => false, 'demo' => true, 'otp' => $otp,
                'error' => 'Fast2SMS API key not configured in Admin → Settings → SMS/OTP.'];
    }

    // Fast2SMS Quick SMS (route=q) — works on free accounts, no DLT needed
    $message = "Your {$site_name} password reset OTP is {$otp}. Valid for 10 minutes. Do not share.";

    $ch = curl_init('https://www.fast2sms.com/dev/bulkV2');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => [
            'authorization: ' . $api_key,
            'Content-Type: application/x-www-form-urlencoded',
            'Cache-Control: no-cache',
        ],
        CURLOPT_POSTFIELDS => http_build_query([
            'route'          => 'q',        // Quick SMS — free, no DLT
            'message'        => $message,
            'language'       => 'english',
            'flash'          => 0,
            'numbers'        => $digits,
        ]),
    ]);

    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) return ['ok' => false, 'error' => 'Connection error: ' . $err];

    $json = json_decode($resp, true);

    // Fast2SMS returns {"return":true,...} on success
    if (isset($json['return']) && $json['return'] === true) {
        return ['ok' => true];
    }

    // Extract error message
    $msg = '';
    if (!empty($json['message'])) {
        $msg = is_array($json['message']) ? implode(' ', $json['message']) : $json['message'];
    } elseif (!empty($json['status_code'])) {
        $msg = 'Error code: ' . $json['status_code'];
    } else {
        $msg = $resp ?: 'Unknown SMS error.';
    }

    return ['ok' => false, 'error' => $msg];
}