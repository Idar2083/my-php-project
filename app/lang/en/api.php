<?php

declare(strict_types=1);

return [
    'auth' => [
        'session_unavailable' => 'The session is temporarily unavailable.',
        'invalid_credentials' => 'Invalid credentials.',
        'logged_out' => 'Successfully logged out.',
        'self_demotion' => 'Administrators cannot demote themselves.',
        'last_admin' => 'The last administrator cannot be demoted.',
    ],

    'authorization' => [
        'unauthenticated' => 'Unauthenticated.',
        'forbidden' => 'Forbidden.',
    ],

    'categories' => [
        'pizza' => 'pizza',
        'drink' => 'drink',
        'snack' => 'snack',
        'dessert' => 'dessert',
    ],

    'cart' => [
        'empty' => 'The cart must contain at least one product.',
        'max_items' => 'The maximum number of :category items in the cart is :limit.',
        'max_total_items' => 'The cart cannot contain more than :max items.',
        'unsupported_category' => 'Unsupported product category.',
    ],

    'order' => [
        'checkout_key_conflict' => 'This checkout key is already associated with a different or unverifiable request.',
        'checkout_cart_changed' => 'The cart changed. Review it before placing the order.',
        'max_items' => 'An order cannot contain more than :max items.',
        'invalid_status' => 'Cannot update status of a :status order.',
        'payment_controls_status' => 'The requested status change conflicts with the order payment.',
        'payment_configuration' => 'Online payment is unavailable because the payment integration is not configured.',
        'payment_provider_unavailable' => 'YooKassa did not confirm the request outcome. Try continuing payment for this order later.',
        'payment_provider_rejected' => 'The payment provider rejected the request.',
        'payment_invalid_response' => 'The payment provider returned an invalid payment response.',
        'payment_in_progress' => 'This payment attempt is being submitted.',
        'checkout_cart_reserved' => 'This cart is already linked to an order. Continue payment from your orders.',
        'payment_retry_expired' => 'This payment attempt needs reconciliation before it can be sent again.',
        'payment_retry_not_allowed' => 'A new payment attempt is unavailable for this order.',
    ],

    'report' => [
        'generation_unavailable' => 'Report generation is temporarily unavailable.',
        'file_unavailable' => 'Report file is not available.',
        'file_missing' => 'File missing in storage.',
    ],
];
