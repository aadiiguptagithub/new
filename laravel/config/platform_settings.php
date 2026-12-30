<?php

$configured = env('PLATFORM_SMTP_ALLOWED_ENDPOINTS');
$smtpEndpoints = [];

if ($configured === null || trim((string) $configured) === '') {
    foreach (explode(',', (string) env('PLATFORM_SMTP_ALLOWED_HOSTS', '127.0.0.1')) as $host) {
        $host = strtolower(trim($host));
        if ($host !== '') {
            $smtpEndpoints[$host] = $host === '127.0.0.1' ? [1025 => 'smtp'] : [465 => 'smtps'];
        }
    }
} else {
    foreach (explode(',', (string) $configured) as $endpoint) {
        if (preg_match('/\A(smtps?):\/\/([a-z0-9.-]+):([1-9][0-9]{0,4})\z/', strtolower(trim($endpoint)), $parts) && (int) $parts[3] <= 65535) {
            $smtpEndpoints[$parts[2]][(int) $parts[3]] = $parts[1];
        }
    }
}

return ['smtp_endpoints' => $smtpEndpoints, 'captcha_login_enabled' => (bool) env('PLATFORM_CAPTCHA_LOGIN_ENABLED', true)];
