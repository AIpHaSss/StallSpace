<?php

return [
    'admin_email_recipients' => array_values(array_filter(
        array_map(
            'trim',
            explode(',', (string) env('STALLSPACE_ADMIN_NOTIFICATION_EMAILS', ''))
        ),
        static fn (string $email): bool => $email !== ''
    )),
];
