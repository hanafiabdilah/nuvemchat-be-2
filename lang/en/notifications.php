<?php

/**
 * The platform's own WhatsApp messages, in English.
 *
 * See lang/pt_BR/notifications.php for the rules that govern this file — in
 * particular that placeholders are `{{name}}` and never Laravel's `:name`.
 *
 * English is offered because `config('markets.locales')` offers it, so a market
 * can be opened defaulting to it. No market does today; these exist so that
 * opening one is a row in the Back Office rather than a deploy.
 */

return [

    'whatsapp_otp' => '🔐 Your Pingly verification code is *{{code}}*. It expires in {{ttl}} minutes. Do not share this code.',

    'password_reset_otp' => '🔑 Hi {{name}}, your code to reset your Chat Pingly password is *{{code}}*. It expires in {{ttl}} minutes. If you did not ask for it, ignore this message and do not share the code.',

    'password_changed' => '✅ Hi {{name}}, your Chat Pingly password was changed on {{datetime}}. If this was not you, contact support immediately.',

    'welcome_registration' => 'Hi {{name}}! 👋 Your Chat Pingly account is ready. Choose a plan to get started.',

    'prospect_recovery' => 'Hi {{name}}! 👋 This is the Chat Pingly team. You created your account but have not activated a plan yet. Do you have any questions, or would you like help getting started? Just reply to this message.',

    'subscription_activated' => 'Congratulations {{name}}! 🎉 Your {{plan}} subscription is active. Enjoy!',

    'subscription_due' => 'Hi {{name}}, your {{plan}} subscription is due on {{due_date}}. Amount: {{amount}}.',

    'subscription_past_due' => 'Hi {{name}}, we have not received payment for your {{plan}} subscription. Settle it to avoid suspension.',

    'subscription_suspended' => 'Hi {{name}}, your {{plan}} subscription was suspended for non-payment. You can reactivate it whenever you like.',

    'apiway_purchase_activated' => 'Hi {{name}}! 🎉 Your {{quantity}} API Way instance(s) are active. Open the dashboard to pair your WhatsApp.',

    'apiway_renewal_due' => 'Hi {{name}}, your API Way subscription is due on {{due_date}}. Amount: {{amount}}. Careful: after the due date the instance is switched off permanently.',

    'apiway_expired' => 'Hi {{name}}, your API Way subscription expired and the instance(s) were switched off permanently. Rent a new instance to carry on.',

    'apiway_provision_failed' => 'Hi {{name}}, we could not activate your API Way instance. Our team has been alerted and will get in touch.',

    'apiway_provision_refunded' => 'Hi {{name}}, we could not activate your API Way instance and {{amount}} is already back in your balance. You can try again from the dashboard.',

    'apiway_renewal_no_credit' => 'Hi {{name}}, your API Way subscription is due on {{due_date}} and your balance will not cover the renewal ({{amount}}). Top up before the due date: after it the instance is switched off permanently and cannot be recovered.',

    'credit_low_balance' => 'Hi {{name}}, your balance is running out: {{amount}} left. Top up to keep your AI replies and your instances running.',

    'virtual_number_renewal_no_credit' => 'Hi {{name}}, your number {{msisdn}} renews on {{due_date}} and your balance will not cover the renewal ({{amount}}). Top up before the due date: without balance the number is cancelled and cannot be recovered.',

    'virtual_number_cancelled_no_credit' => 'Hi {{name}}, your number {{msisdn}} was cancelled because there was no balance for the renewal. You can rent a new number from the dashboard whenever you like.',

    'virtual_number_refunded' => 'Hi {{name}}, we could not activate the virtual number and {{amount}} is already back in your balance. You can try again from the dashboard.',

    'gallery_storage_renewal_no_credit' => 'Hi {{name}}, your extra gallery storage ({{gb}} GB) renews on {{due_date}} and your balance will not cover the renewal ({{amount}}). Top up before the due date. Your files will not be deleted, but new uploads to the gallery are blocked while you are over the limit.',

    'gallery_storage_cancelled_no_credit' => 'Hi {{name}}, your extra gallery storage ({{gb}} GB) ended for want of balance. No file was deleted — they are all still available to send. To upload new files again, top up and rent the space once more.',
    'storage_almost_full' => 'Hi {{name}}, your workspace storage is at {{percent}}% ({{used}} of {{limit}}). Once it is full, new files (flows, campaigns, products, attachments and API uploads) will be refused. Upgrade your plan or add storage, or delete files you no longer use in the Gallery.',
    'storage_full' => 'Hi {{name}}, your workspace storage is full ({{used}} of {{limit}}). New files (flows, campaigns, products, attachments and API uploads) are being refused. Upgrade your plan or add storage, or delete files you no longer use in the Gallery.',

    'alert_connection_down' => '⚠️ {{name}}, the connection *{{connection}}* was disconnected: {{reason}}. Open Pingly → Connections to connect it again.',

    'alert_flow_failed' => '⚠️ {{name}}, the flow *{{flow}}* stopped in {{count}} conversation(s) on *{{connection}}* because messages could not be sent. Reason: {{reason}}',

    'alert_receipt_approved' => '✅ {{name}}, receipt approved: *{{contact}}* paid {{amount}} ({{connection}}).',

    'alert_receipt_rejected' => '❌ {{name}}, receipt rejected from *{{contact}}* ({{connection}}): {{reason}}.',

    'alert_lead_summary' => '📊 {{name}}, {{period}}: *{{leads}}* new leads.{{details}}',
    'alert_ads_summary' => '📈 {{name}}, {{period}}: *{{spend}}* spent on ads, *{{leads}}* leads, *{{sales}}* sales ({{revenue}}). ROAS: *{{roas}}*.{{details}}',

    'alert_incident_expiring' => '⏳ {{name}}, the incident *{{incident}}* ends at {{time}}. If the problem is still there, extend it in Pingly; once it ends, messages are answered as usual again.',

    'alert_test' => '✅ {{name}}, all set: Pingly alerts will reach this number.',

];
