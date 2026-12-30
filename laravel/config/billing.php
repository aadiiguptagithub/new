<?php

return [
    'razorpay_test_checkout' => (bool) env('RAZORPAY_TEST_CHECKOUT', false),
    'razorpay_live_checkout' => (bool) env('RAZORPAY_LIVE_CHECKOUT', false),
    'razorpay_test_mandates' => (bool) env('RAZORPAY_TEST_MANDATES', false),
];
