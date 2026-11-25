<?php

// In-app notifications and the few essential texts (NOT01, docs/01 §9). Only approved, non-sensitive
// values are filled in (order numbers, listing titles, amounts): never message text, CVs or bank details.

return [
    // Orders and money
    'order_paid_seller' => [
        'title' => 'New paid order :number',
        'body' => ':title. WHY ME is holding the payment. Accept the order, or decline it with a reason.',
        'sms' => 'WHY ME: new paid order :number. Open WHY ME to accept it.',
    ],
    'order_paid_buyer' => [
        'title' => 'Payment confirmed for :number',
        'body' => 'WHY ME is holding :amount for :title until you confirm you got it.',
    ],
    'order_accepted' => [
        'title' => 'Seller accepted order :number',
        'body' => ':title is being prepared.',
    ],
    'order_declined' => [
        'title' => 'Seller declined order :number',
        'body' => 'WHY ME will refund your payment for :title.',
    ],
    'order_dispatched' => [
        'title' => 'Order :number is on its way',
        'body' => ':title has been sent or is ready for pickup.',
    ],
    'order_delivered' => [
        'title' => 'Got your order :number?',
        'body' => 'The seller says you have :title. Confirm, or report a problem, by :date.',
        'sms' => 'WHY ME: the seller says order :number was delivered. Confirm in WHY ME, or report a problem, by :date.',
    ],
    'order_confirm_reminder' => [
        'title' => 'Please confirm order :number',
        'body' => 'Confirm you got :title, or report a problem, by :date. After that WHY ME checks the order with you.',
    ],
    'order_confirmed' => [
        'title' => 'Buyer confirmed order :number',
        'body' => 'The money for :title is now waiting for WHY ME to release it to you.',
    ],
    'order_release_queued' => [
        'title' => 'Order :number is ready for release',
        'body' => 'The buyer did not answer, so WHY ME checked the order. The money for :title is now waiting to be released to you.',
    ],
    'dispute_opened' => [
        'title' => 'Problem reported on order :number',
        'body' => 'The buyer reported a problem with :title. The money stays with WHY ME while it is sorted out.',
    ],
    'dispute_evidence' => [
        'title' => 'WHY ME needs more information on :number',
        'body' => 'Open the order to see what is needed about :title.',
    ],
    'dispute_decided' => [
        'title' => 'Decision on order :number',
        'body' => 'WHY ME has decided the problem reported with :title. Open the order to see the outcome.',
    ],
    'dispute_withdrawn' => [
        'title' => 'Problem report withdrawn on :number',
        'body' => 'The buyer withdrew the problem they reported with :title.',
    ],
    'refund_sent' => [
        'title' => 'Refund sent for order :number',
        'body' => ':amount is on its way back to you.',
    ],
    'refund_needs_details' => [
        'title' => 'Refund for :number needs your bank details',
        'body' => 'Paystack needs your bank account to finish the refund. Open the order to see what to do.',
        'sms' => 'WHY ME: your refund for order :number needs your bank details. Open WHY ME to finish it.',
    ],
    'payout_paid' => [
        'title' => ':amount paid to your bank',
        'body' => 'WHY ME paid you for order :number.',
    ],
    'payout_problem' => [
        'title' => 'Payout for order :number did not go through',
        'body' => 'WHY ME is looking into it. Check that your bank account is correct.',
        'sms' => 'WHY ME: a payout for order :number did not go through. Check your bank account in WHY ME.',
    ],
    'purchase_paid' => [
        'title' => 'Payment received: :item',
        'body' => 'It is on your account now (:number).',
    ],

    // Service requests and quotes
    'request_new' => [
        'title' => 'New service request :number',
        'body' => ':title. Accept it, decline it, or send a quote.',
    ],
    'request_rejected' => [
        'title' => 'Request :number was not sent',
        'body' => 'WHY ME could not send :title. Open it to see why.',
    ],
    'request_accepted' => [
        'title' => 'Request :number accepted',
        'body' => 'The provider accepted :title.',
    ],
    'request_declined' => [
        'title' => 'Request :number declined',
        'body' => 'The provider declined :title. You can ask someone else.',
    ],
    'request_started' => [
        'title' => 'Work started on :number',
        'body' => 'The provider has started :title.',
    ],
    'request_cancelled' => [
        'title' => 'Request :number cancelled',
        'body' => 'The customer cancelled :title.',
    ],
    'quote_sent' => [
        'title' => 'New quote for :number',
        'body' => ':amount for :title. Accept it or ask for changes.',
    ],
    'quote_accepted' => [
        'title' => 'Quote accepted for :number',
        'body' => 'The customer accepted :amount for :title. They pay WHY ME before you start.',
    ],
    'quote_declined' => [
        'title' => 'Quote declined for :number',
        'body' => 'The customer declined your :amount quote for :title.',
    ],

    // Jobs
    'application_new' => [
        'title' => 'New application :number',
        'body' => 'Someone applied for :title.',
    ],
    'application_reviewing' => [
        'title' => 'Your application is being reviewed',
        'body' => 'The employer is looking at your application for :title.',
    ],
    'application_shortlisted' => [
        'title' => 'You have been shortlisted',
        'body' => 'The employer shortlisted you for :title.',
    ],
    'application_accepted' => [
        'title' => 'Good news about :title',
        'body' => 'The employer accepted your application. Check your messages for next steps.',
    ],
    'application_refused' => [
        'title' => 'Application :number was not sent',
        'body' => 'WHY ME could not send your application for :title. Open it to see why.',
    ],
    'application_rejected' => [
        'title' => 'Update on your application',
        'body' => 'The employer did not go ahead with your application for :title.',
    ],
    'vacancy_approved' => [
        'title' => 'Vacancy is live',
        'body' => ':title is now open for applications.',
    ],
    'vacancy_rejected' => [
        'title' => 'Vacancy not approved',
        'body' => ':title was not approved: :reason',
    ],

    // Listings
    'listing_approved' => [
        'title' => 'Listing is live',
        'body' => ':title is now on WHY ME.',
    ],
    'listing_rejected' => [
        'title' => 'Listing needs changes',
        'body' => ':title was not approved: :reason',
    ],
    'listing_hidden' => [
        'title' => 'Listing taken down',
        'body' => 'WHY ME took down :title: :reason',
    ],

    // Plans and promotions
    'plan_ending' => [
        'title' => ':plan ends on :date',
        'body' => 'After that, listings above the free limit are paused. Add 30 days in Plans & promotion to keep them live.',
    ],
    'plan_ended' => [
        'title' => ':plan has ended',
        'body' => 'Listings above the free limit are paused, never deleted. Choose which stay live in Plans & promotion.',
    ],
    'featured_ending' => [
        'title' => 'Featured listing ends :date',
        'body' => ':title stops showing as Sponsored after that.',
    ],

    'items' => [
        'vendor_pro_30d' => 'Seller Pro, 30 days',
        'provider_pro_30d' => 'Service provider Pro, 30 days',
        'featured_listing_7d' => 'Featured listing, 7 days',
        'featured_listing_30d' => 'Featured listing, 30 days',
        'job_standard_30d' => 'Job post, 30 days',
        'job_featured_30d' => 'Featured job post, 30 days',
    ],
    'plans' => [
        'vendor_pro' => 'Seller Pro',
        'provider_pro' => 'Service provider Pro',
    ],
];
