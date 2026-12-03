<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Enums;

/**
 * The lifecycle state of a letter.
 *
 * The cases are the statuses Pingen's own API specification lists (the letter
 * statistics endpoint enumerates them; the `status` attribute itself is typed
 * as a plain string). Pingen still adds to that set without this package being
 * released, so every unrecognised value becomes {@see self::Unknown} while
 * {@see \GraystackIT\Pingen\Data\Letter::$rawStatus} keeps the string exactly
 * as it arrived. An application that meets a status this enum has never heard
 * of can therefore still read, store and display it, rather than crashing on a
 * value that is perfectly valid at the other end.
 *
 * Cases marked "confirmed" were observed on a staging account; the
 * descriptions of the rest are read off their names.
 */
enum LetterStatus: string
{
    /**
     * The uploaded file is being checked and rendered. Confirmed: this is the
     * status a letter is created with, before the inspection finishes.
     */
    case Validating = 'validating';

    /**
     * The file is being processed.
     */
    case Processing = 'processing';

    /**
     * Pingen is applying a fix to the file — an address placed into the
     * window, a cover page added — and will inspect it again. Confirmed.
     */
    case Fixing = 'fixing';

    /**
     * The file cleared inspection and the letter is ready to submit, but
     * nothing has been spent yet. Confirmed: this is what a letter created
     * through the API settles on once Pingen has read it.
     */
    case Valid = 'valid';

    /**
     * The inspection found something only the sender can resolve - an address
     * that could not be read, a font that is not embedded - and the letter
     * waits rather than failing. Confirmed.
     *
     * Distinct from Invalid: this one can still be fixed and submitted.
     */
    case ActionRequired = 'action_required';

    /**
     * Submitted, but the account has no credit left to pay for it.
     */
    case AwaitingCredits = 'awaiting_credits';

    /**
     * Under inspection.
     */
    case Inspection = 'inspection';

    /**
     * Submitted to production.
     */
    case Submitted = 'submitted';

    /**
     * Accepted for production.
     */
    case Accepted = 'accepted';

    /**
     * Being handed to the print centre.
     */
    case Transferring = 'transferring';

    /**
     * Being printed.
     */
    case Printing = 'printing';

    /**
     * Handed to the postal service.
     */
    case Sent = 'sent';

    /**
     * Delivered, for products that report it.
     */
    case Delivered = 'delivered';

    /**
     * Came back undelivered.
     */
    case Undeliverable = 'undeliverable';

    /**
     * A cancellation is in progress.
     */
    case Cancelling = 'cancelling';

    /**
     * Stopped before printing.
     */
    case Cancelled = 'cancelled';

    /**
     * Cancelled because it was left unsubmitted for too long.
     */
    case CancelledExpired = 'cancelled_expired';

    /**
     * Left unsubmitted for too long.
     */
    case Expired = 'expired';

    /**
     * Pingen refused the file. The letter will not be sent.
     */
    case Invalid = 'invalid';

    /**
     * Refused in production.
     */
    case Rejected = 'rejected';

    /**
     * The file cannot be printed.
     */
    case Unprintable = 'unprintable';

    /**
     * A status this version does not know.
     */
    case Unknown = 'unknown';

    /**
     * Whether the letter is settled and not yet submitted, so it can still be
     * changed or deleted without cost.
     */
    public function isDraft(): bool
    {
        return in_array($this, [self::Valid, self::ActionRequired], true);
    }

    /**
     * Whether Pingen is still working on the file and the status will move on
     * by itself.
     */
    public function isPending(): bool
    {
        return in_array($this, [self::Validating, self::Processing, self::Fixing], true);
    }

    /**
     * Whether the letter is waiting on the sender before it can go any further.
     */
    public function needsAttention(): bool
    {
        return in_array($this, [self::ActionRequired, self::AwaitingCredits], true);
    }

    /**
     * Whether the letter will not be posted.
     */
    public function isFailed(): bool
    {
        return in_array($this, [self::Invalid, self::Rejected, self::Unprintable], true);
    }

    /**
     * Whether the letter has reached a state nothing on the sender's side moves
     * it out of.
     *
     * Sent counts: for most products nothing further is ever reported. A
     * tracked product can still move on to Delivered or Undeliverable.
     */
    public function isFinal(): bool
    {
        // ActionRequired is deliberately absent: it looks like a dead end and
        // is not one, because fixing the file and submitting still works.
        return in_array($this, [
            self::Sent,
            self::Delivered,
            self::Undeliverable,
            self::Cancelled,
            self::CancelledExpired,
            self::Expired,
            self::Invalid,
            self::Rejected,
            self::Unprintable,
        ], true);
    }
}
