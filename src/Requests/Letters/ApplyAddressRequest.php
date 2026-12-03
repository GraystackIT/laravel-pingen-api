<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Requests\Letters;

use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Requests\Concerns\BuildsJsonApiBody;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;

/**
 * Has Pingen put a recipient address onto an existing letter.
 *
 * One request class for three endpoints that take the same body and differ
 * only in which letters they accept, as tried against staging:
 *
 * - `resolve/place-address` prints the address into the file's window, for a
 *   letter on `action_required`
 * - `resolve/cover-page` adds a cover page, for a letter on `action_required`
 * - `create-cover-page` adds a cover page, for a letter that is `valid`
 *
 * Each answers 202 and moves the letter to `fixing`, after which Pingen
 * inspects it again. The endpoints carry request schemas in Pingen's API
 * specification but are not rendered in its documentation.
 */
class ApplyAddressRequest extends Request implements HasBody
{
    use BuildsJsonApiBody;

    public const PLACE_ADDRESS = 'resolve/place-address';

    public const RESOLVE_COVER_PAGE = 'resolve/cover-page';

    public const CREATE_COVER_PAGE = 'create-cover-page';

    protected Method $method = Method::PATCH;

    /**
     * @param  string  $organisationId  UUID of the owning organisation.
     * @param  string  $letterId  UUID of the letter.
     * @param  Recipient  $recipient  The address to put on it.
     * @param  string  $action  One of the constants above.
     */
    public function __construct(
        private readonly string $organisationId,
        private readonly string $letterId,
        private readonly Recipient $recipient,
        private readonly string $action,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/organisations/'.$this->organisationId.'/deliveries/letters/'.$this->letterId.'/'.$this->action;
    }

    protected function jsonApiId(): ?string
    {
        return $this->letterId;
    }

    protected function jsonApiType(): string
    {
        return 'letters';
    }

    /**
     * @return array<string, mixed>
     */
    protected function jsonApiAttributes(): array
    {
        return $this->recipient->toAttributes();
    }
}
