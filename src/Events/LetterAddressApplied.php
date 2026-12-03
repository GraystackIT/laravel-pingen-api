<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Events;

use GraystackIT\Pingen\Data\Letter;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Pingen put the recipient address given through the API onto the letter, and
 * the letter passed inspection with it.
 *
 * When the draft asked to be auto-sent, {@see LetterSubmitted} follows.
 */
class LetterAddressApplied
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  Letter  $letter  The letter as the API returned it after the fix.
     */
    public function __construct(
        public readonly Letter $letter,
    ) {}
}
