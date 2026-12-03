<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Jobs;

use DateTimeInterface;
use GraystackIT\Pingen\Data\Letter;
use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Enums\AddressPlacement;
use GraystackIT\Pingen\Enums\LetterStatus;
use GraystackIT\Pingen\Events\LetterAddressApplied;
use GraystackIT\Pingen\Events\LetterAddressFailed;
use GraystackIT\Pingen\Exceptions\LetterRejectedException;
use GraystackIT\Pingen\Exceptions\PingenException;
use GraystackIT\Pingen\PingenService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a recipient address given through the API onto a letter, and submits
 * the letter afterwards when that was asked for.
 *
 * Pingen accepts the address only after it has inspected the uploaded file,
 * which takes seconds to minutes, and then inspects the letter again. So this
 * job polls, in three steps:
 *
 * 1. wait while the letter is `validating` / `processing` / `fixing`
 * 2. once it settled, send the address (see {@see \GraystackIT\Pingen\Services\LetterService::applyAddress()})
 * 3. wait again until Pingen reports the fix (`address_placed` or
 *    `cover_page_created`) and the letter is `valid` — then announce
 *    {@see LetterAddressApplied} and, if asked, submit it
 *
 * Every other outcome announces {@see LetterAddressFailed} and leaves the
 * letter an unsubmitted draft: an address that did not make it onto the
 * letter must never lead to a letter being posted to whatever the file says.
 *
 * Waiting is done by dispatching a fresh copy of the job with a delay, not by
 * `release()`: a released job comes back with its original payload, which
 * would forget that the address has already been sent. The deadline travels
 * with each copy, so the whole wait is bounded by `pingen.address_job.timeout_minutes`.
 *
 * Running twice is harmless. The fix is recognised by its event in the
 * letter's history, so a repeat — a queue retry, or the same idempotency key
 * sent again — finds the address already on and does not apply it a second time.
 */
class ApplyLetterAddress implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * API failures (5xx, timeouts, rate limits) tolerated before giving up early.
     */
    public int $maxExceptions = 5;

    /**
     * Unix time after which the job stops waiting.
     */
    public readonly int $deadline;

    /**
     * @param  string  $organisationId  UUID of the organisation the letter belongs to.
     * @param  string  $letterId  UUID of the letter.
     * @param  Recipient  $recipient  The address to put on it.
     * @param  AddressPlacement  $placement  Into the file's window, or on a cover page.
     * @param  bool  $submit  Whether to submit the letter once the address is on.
     * @param  string|null  $deliveryProduct  Postal product for the submit; null uses the default.
     * @param  string|null  $printMode  Simplex or duplex for the submit; null uses the default.
     * @param  string|null  $printSpectrum  Colour or greyscale for the submit; null uses the default.
     * @param  bool  $applied  Whether the address has already been sent to Pingen.
     * @param  int|null  $deadline  Unix time to give up at; null starts the clock now.
     */
    public function __construct(
        public readonly string $organisationId,
        public readonly string $letterId,
        public readonly Recipient $recipient,
        public readonly AddressPlacement $placement,
        public readonly bool $submit = false,
        public readonly ?string $deliveryProduct = null,
        public readonly ?string $printMode = null,
        public readonly ?string $printSpectrum = null,
        public readonly bool $applied = false,
        ?int $deadline = null,
    ) {
        $this->deadline = $deadline
            ?? Carbon::now()->addMinutes(max(1, (int) config('pingen.address_job.timeout_minutes', 30)))->getTimestamp();

        $connection = config('pingen.address_job.connection');
        $queue = config('pingen.address_job.queue');

        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }

        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }

        // Pingen has not looked at the file yet the moment it is created, so
        // the first look is worth delaying as much as every later one.
        $this->delay(self::pollSeconds());
    }

    /**
     * Seconds between two looks at the letter.
     */
    public static function pollSeconds(): int
    {
        return max(1, (int) config('pingen.address_job.poll_seconds', 10));
    }

    /**
     * The queue stops retrying a failing attempt at the deadline.
     */
    public function retryUntil(): DateTimeInterface
    {
        return Carbon::createFromTimestamp($this->deadline);
    }

    /**
     * Seconds before a failed attempt is retried.
     */
    public function backoff(): int
    {
        return self::pollSeconds();
    }

    /**
     * Take one step.
     *
     * @param  PingenService  $pingen  The service for the configured organisation.
     *
     * @throws PingenException When the API cannot be reached; the queue retries.
     */
    public function handle(PingenService $pingen): void
    {
        $service = $pingen->organisationId() === $this->organisationId
            ? $pingen
            : $pingen->forOrganisation($this->organisationId);

        try {
            $this->step($service);
        } catch (LetterRejectedException $exception) {
            // A 4xx is an answer, not an outage: retrying would get the same one.
            $this->giveUp($exception->getMessage());
        }
    }

    /**
     * Announce the failure when the queue itself gives up — the deadline
     * passed, or the API kept failing.
     *
     * @param  Throwable|null  $exception  Why the queue gave up.
     */
    public function failed(?Throwable $exception): void
    {
        $this->giveUp(
            'Gave up waiting for Pingen: '.($exception?->getMessage() ?? 'the job failed').'.',
        );
    }

    /**
     * Read the letter and do whatever its status calls for.
     *
     * @param  PingenService  $service  The service for the letter's organisation.
     *
     * @throws PingenException When the API refuses or cannot be reached.
     */
    private function step(PingenService $service): void
    {
        if (Carbon::now()->getTimestamp() > $this->deadline) {
            $this->giveUp(
                'The letter did not settle within '.(int) config('pingen.address_job.timeout_minutes', 30).' minutes.',
            );

            return;
        }

        $letter = $service->letters()->get($this->letterId);

        if ($this->isStillWorking($letter)) {
            $this->again($this->applied);

            return;
        }

        if ($this->fixRecorded($service)) {
            $this->finish($service, $letter);

            return;
        }

        if ($this->applied) {
            if ($letter->status === LetterStatus::ActionRequired) {
                $this->giveUp(
                    'Pingen accepted the address but the letter still fails inspection'
                    .$this->inspectionReason($service).'.',
                    $letter,
                );

                return;
            }

            // Sent, but Pingen has not started on it yet.
            $this->again(applied: true);

            return;
        }

        $this->apply($service, $letter);
    }

    /**
     * Send the address, if the letter's state allows it.
     *
     * @param  PingenService  $service  The service for the letter's organisation.
     * @param  Letter  $letter  The letter as just read.
     *
     * @throws PingenException When the API refuses or cannot be reached.
     */
    private function apply(PingenService $service, Letter $letter): void
    {
        if (! in_array($letter->status, [LetterStatus::ActionRequired, LetterStatus::Valid], true)) {
            $this->giveUp(
                "The letter is {$letter->rawStatus}; an address can only be applied to a letter that is "
                .'valid or on action_required.',
                $letter,
            );

            return;
        }

        if ($this->placement === AddressPlacement::Place && $letter->status === LetterStatus::Valid) {
            // Pingen refuses this with a bare 409. Saying why here is the
            // difference between a fixable PDF and a mystery.
            $this->giveUp(
                'The file already carries an address of its own ('
                .str_replace("\n", ', ', (string) $letter->address)
                .'), so it passed inspection and Pingen will not place another one into the window. '
                .'Leave the address window of the file empty, or use a cover page.',
                $letter,
            );

            return;
        }

        $service->letters()->applyAddress($this->letterId, $this->recipient, $this->placement, $letter);

        $this->again(applied: true);
    }

    /**
     * The address is on: announce it, and submit the letter if asked.
     *
     * @param  PingenService  $service  The service for the letter's organisation.
     * @param  Letter  $letter  The letter as just read.
     *
     * @throws PingenException When the submit cannot reach the API.
     */
    private function finish(PingenService $service, Letter $letter): void
    {
        if ($letter->status === LetterStatus::ActionRequired) {
            $this->giveUp(
                'Pingen applied the address but the letter still fails inspection'
                .$this->inspectionReason($service).'.',
                $letter,
            );

            return;
        }

        if ($letter->status !== LetterStatus::Valid) {
            // Already past this point — submitted by an earlier run of this
            // job, or by hand. Nothing left to do, and nothing to announce twice.
            Log::info('Pingen: address already applied, nothing left to do', [
                'letter_id' => $this->letterId,
                'status' => $letter->rawStatus,
            ]);

            return;
        }

        LetterAddressApplied::dispatch($letter);

        if ($this->submit) {
            $service->letters()->send(
                $this->letterId,
                $this->deliveryProduct,
                $this->printMode,
                $this->printSpectrum,
            );
        }
    }

    /**
     * Whether Pingen is still working on the letter.
     *
     * A letter can read `valid` for a moment after a cover page was requested,
     * before the new inspection starts; its page count is unset then, which is
     * what gives it away.
     *
     * @param  Letter  $letter  The letter as just read.
     */
    private function isStillWorking(Letter $letter): bool
    {
        return $letter->status->isPending()
            || ($letter->status === LetterStatus::Valid && $letter->filePages === null);
    }

    /**
     * Whether the letter's history shows the fix this job asks for.
     *
     * @param  PingenService  $service  The service for the letter's organisation.
     *
     * @throws PingenException When the API refuses or cannot be reached.
     */
    private function fixRecorded(PingenService $service): bool
    {
        $code = $this->placement === AddressPlacement::Place ? 'address_placed' : 'cover_page_created';

        foreach ($service->events()->list($this->letterId) as $event) {
            if ($event->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reasons of the latest failed inspection, as a clause.
     *
     * @param  PingenService  $service  The service for the letter's organisation.
     */
    private function inspectionReason(PingenService $service): string
    {
        try {
            $events = $service->events()->list($this->letterId);
        } catch (PingenException) {
            return '';
        }

        $reasons = [];

        foreach ($events as $event) {
            if ($event->code === 'content_failed_inspection') {
                $reasons = array_map(static fn (mixed $reason): string => (string) $reason, $event->data);
            }
        }

        return $reasons === [] ? '' : ' ('.implode(', ', $reasons).')';
    }

    /**
     * Look again after the poll interval.
     *
     * @param  bool  $applied  Whether the address has been sent by now.
     */
    private function again(bool $applied): void
    {
        dispatch(new self(
            organisationId: $this->organisationId,
            letterId: $this->letterId,
            recipient: $this->recipient,
            placement: $this->placement,
            submit: $this->submit,
            deliveryProduct: $this->deliveryProduct,
            printMode: $this->printMode,
            printSpectrum: $this->printSpectrum,
            applied: $applied,
            deadline: $this->deadline,
        ));
    }

    /**
     * Stop, and say why.
     *
     * @param  string  $reason  Why, in a sentence.
     * @param  Letter|null  $letter  The letter as last read.
     */
    private function giveUp(string $reason, ?Letter $letter = null): void
    {
        Log::warning('Pingen: the recipient address could not be applied', [
            'letter_id' => $this->letterId,
            'reason' => $reason,
        ]);

        LetterAddressFailed::dispatch($this->letterId, $reason, $letter);
    }
}
