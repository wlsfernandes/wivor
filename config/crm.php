<?php

return [
    // Sender for CRM campaigns; falls back to the application's MAIL_FROM_* identity.
    'from_address' => env('CRM_FROM_ADDRESS'),
    'from_name' => env('CRM_FROM_NAME'),

    // Mailer used only for CRM campaigns; transactional mail keeps the default mailer.
    'mailer' => env('CRM_MAILER', 'crm_ses'),

    'ses' => [
        // Configuration set whose event destination publishes bounces and complaints to SNS.
        'configuration_set' => env('CRM_SES_CONFIGURATION_SET', 'wivor-crm'),
        // Only SNS messages from this topic are accepted by /crm/ses/notifications.
        'sns_topic_arn' => env('CRM_SES_SNS_TOPIC_ARN'),
    ],

    // Global limits across all campaigns. Raise to about 80% of the real SES quota once checked.
    'send_rate_per_second' => (float) env('CRM_SEND_RATE_PER_SECOND', 1),
    'daily_limit' => (int) env('CRM_DAILY_LIMIT', 2000),

    // Sending pauses when a campaign passes these rates, below the levels at which AWS reviews an account.
    'pause_bounce_rate' => (float) env('CRM_PAUSE_BOUNCE_RATE', 0.04),
    'pause_complaint_rate' => (float) env('CRM_PAUSE_COMPLAINT_RATE', 0.0008),
    'pause_minimum_sent' => (int) env('CRM_PAUSE_MINIMUM_SENT', 100),
];
