<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Events;

use GraystackIT\Pingen\Data\Letter;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The recipient address given through the API could not be put on the letter.
 *
 * The letter stays an unsubmitted draft — nothing was posted and nothing was
 * charged — and waits for the application to correct it or delete it.
 */
class LetterAddressFailed
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  string  $letterId  UUID of the letter.
     * @param  string  $reason  Why, in a sentence.
     * @param  Letter|null  $letter  The letter as last read, when it could be read.
     */
    public function __construct(
        public readonly string $letterId,
        public readonly string $reason,
        public readonly ?Letter $letter = null,
    ) {}
}
