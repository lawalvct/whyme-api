<?php

namespace App\Modules\Notifications\Enums;

/**
 * Everything WHY ME tells people about (NOT01). Text lives in lang/{locale}/notifications.php
 * under the type's value (title, body, and sms for the essential ones).
 */
enum NotificationType: string
{
    // Orders and money: always on.
    case OrderPaidSeller = 'order_paid_seller';
    case OrderPaidBuyer = 'order_paid_buyer';
    case OrderAccepted = 'order_accepted';
    case OrderDeclined = 'order_declined';
    case OrderDispatched = 'order_dispatched';
    case OrderDelivered = 'order_delivered';
    case OrderConfirmReminder = 'order_confirm_reminder';
    case OrderConfirmed = 'order_confirmed';
    case OrderReleaseQueued = 'order_release_queued';
    case DisputeOpened = 'dispute_opened';
    case DisputeEvidence = 'dispute_evidence';
    case DisputeDecided = 'dispute_decided';
    case DisputeWithdrawn = 'dispute_withdrawn';
    case RefundSent = 'refund_sent';
    case RefundNeedsDetails = 'refund_needs_details';
    case PayoutPaid = 'payout_paid';
    case PayoutProblem = 'payout_problem';
    case PurchasePaid = 'purchase_paid';

    // Service requests and quotes.
    case RequestNew = 'request_new';
    case RequestRejected = 'request_rejected';
    case RequestAccepted = 'request_accepted';
    case RequestDeclined = 'request_declined';
    case RequestStarted = 'request_started';
    case RequestCancelled = 'request_cancelled';
    case QuoteSent = 'quote_sent';
    case QuoteAccepted = 'quote_accepted';
    case QuoteDeclined = 'quote_declined';

    // Jobs.
    case ApplicationNew = 'application_new';
    case ApplicationReviewing = 'application_reviewing';
    case ApplicationShortlisted = 'application_shortlisted';
    case ApplicationAccepted = 'application_accepted';
    case ApplicationRejected = 'application_rejected';
    case ApplicationRefused = 'application_refused';
    case VacancyApproved = 'vacancy_approved';
    case VacancyRejected = 'vacancy_rejected';

    // Listings (moderation outcomes).
    case ListingApproved = 'listing_approved';
    case ListingRejected = 'listing_rejected';
    case ListingHidden = 'listing_hidden';

    // Plans and promotions.
    case PlanEnding = 'plan_ending';
    case PlanEnded = 'plan_ended';
    case FeaturedEnding = 'featured_ending';

    /** money | requests | jobs | listings | plans. Only money can't be turned off. */
    public function category(): string
    {
        return match ($this) {
            self::RequestNew, self::RequestRejected, self::RequestAccepted, self::RequestDeclined, self::RequestStarted,
            self::RequestCancelled, self::QuoteSent, self::QuoteAccepted, self::QuoteDeclined => 'requests',
            self::ApplicationNew, self::ApplicationReviewing, self::ApplicationShortlisted, self::ApplicationAccepted,
            self::ApplicationRejected, self::ApplicationRefused, self::VacancyApproved, self::VacancyRejected => 'jobs',
            self::ListingApproved, self::ListingRejected, self::ListingHidden => 'listings',
            self::PlanEnding, self::PlanEnded, self::FeaturedEnding => 'plans',
            default => 'money',
        };
    }

    /** The few notices worth a text message (they cost money; WHY ME switches texts on). */
    public function sendsSms(): bool
    {
        return in_array($this, [self::OrderPaidSeller, self::OrderDelivered, self::RefundNeedsDetails, self::PayoutProblem], true);
    }
}
