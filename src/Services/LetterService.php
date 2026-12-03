<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Services;

use GraystackIT\Pingen\Connectors\PingenConnector;
use GraystackIT\Pingen\Data\Letter;
use GraystackIT\Pingen\Data\LetterDraft;
use GraystackIT\Pingen\Data\LetterPrice;
use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Enums\AddressPlacement;
use GraystackIT\Pingen\Enums\LetterStatus;
use GraystackIT\Pingen\Events\LetterCreated;
use GraystackIT\Pingen\Events\LetterSubmitted;
use GraystackIT\Pingen\Exceptions\ConfigurationException;
use GraystackIT\Pingen\Exceptions\LetterRejectedException;
use GraystackIT\Pingen\Exceptions\PingenException;
use GraystackIT\Pingen\Jobs\ApplyLetterAddress;
use GraystackIT\Pingen\Requests\Letters\ApplyAddressRequest;
use GraystackIT\Pingen\Requests\Letters\CalculatePriceRequest;
use GraystackIT\Pingen\Requests\Letters\CancelLetterRequest;
use GraystackIT\Pingen\Requests\Letters\CreateLetterRequest;
use GraystackIT\Pingen\Requests\Letters\DeleteLetterRequest;
use GraystackIT\Pingen\Requests\Letters\DownloadLetterFileRequest;
use GraystackIT\Pingen\Requests\Letters\GetLetterRequest;
use GraystackIT\Pingen\Requests\Letters\ListLettersRequest;
use GraystackIT\Pingen\Requests\Letters\SendLetterRequest;
use GraystackIT\Pingen\Requests\Letters\UpdateLetterRequest;
use GraystackIT\Pingen\Services\Concerns\MapsPingenErrors;
use GraystackIT\Pingen\Support\LetterRecorder;
use GraystackIT\Pingen\Support\PrintOptions;
use Illuminate\Support\Facades\Log;
use Saloon\Exceptions\Request\RequestException;

/**
 * Everything that can be done to a letter.
 *
 * {@see uploadAndCreate()} is the one method most callers need: it performs
 * the three calls the API requires — ask for a slot, put the file in it,
 * create the letter quoting the slot's signature — and gives back the letter.
 */
class LetterService
{
    use MapsPingenErrors;

    /**
     * @param  PingenConnector  $connector  Connector bound to the organisation.
     * @param  FileUploadService  $uploads  Handles the upload half of a send.
     * @param  LetterRecorder  $recorder  Writes letters to the log or the database.
     */
    public function __construct(
        private readonly PingenConnector $connector,
        private readonly FileUploadService $uploads,
        private readonly LetterRecorder $recorder,
    ) {}

    /**
     * Upload a file and create the letter from it.
     *
     * @param  LetterDraft  $draft  What to send.
     * @param  string|null  $idempotencyKey  A key of the caller's own for this letter. Pingen answers a
     *                                       repeat of it with the letter created the first time, which is
     *                                       what stops a retried hand-over posting a second one.
     *
     * @throws ConfigurationException When the draft names an option the configuration forbids.
     * @throws PingenException When any of the three calls fails.
     */
    public function uploadAndCreate(LetterDraft $draft, ?string $idempotencyKey = null): Letter
    {
        $options = $draft->resolved();

        if ($draft->recipient !== null) {
            // Checked before the upload, so a bad default fails here and not in
            // the queued job with the letter already created.
            $draft->placement();
        }

        $slot = $this->uploads->request();
        $this->uploads->upload($slot, $draft->contents, $draft->contentType);

        try {
            $response = $this->connector->send(new CreateLetterRequest(
                organisationId: $this->connector->organisationId(),
                fileUrl: $slot->url,
                fileUrlSignature: $slot->urlSignature,
                fileOriginalName: $draft->fileName,
                addressPosition: $options['address_position'],
                autoSend: $this->createsSubmitted($draft, $options),
                deliveryProduct: $options['delivery_product'],
                printMode: $options['print_mode'],
                printSpectrum: $options['print_spectrum'],
                idempotencyKey: $idempotencyKey,
            ));
        } catch (RequestException $exception) {
            Log::error('Pingen: letter creation failed', [
                'file' => $draft->fileName,
                'status' => $exception->getResponse()->status(),
            ]);

            throw $this->mapException($exception, rejectable: true);
        }

        return $this->created(Letter::fromResponse((array) $response->json()), $draft, $options);
    }

    /**
     * Create a letter from a file already uploaded to a slot.
     *
     * @param  LetterDraft  $draft  Supplies the name and the print options.
     * @param  string  $fileUrl  The signed URL the file was uploaded to.
     * @param  string  $fileUrlSignature  The signature returned with that URL.
     *
     * @throws PingenException When the API refuses.
     */
    public function create(LetterDraft $draft, string $fileUrl, string $fileUrlSignature): Letter
    {
        $options = $draft->resolved();

        if ($draft->recipient !== null) {
            $draft->placement();
        }

        try {
            $response = $this->connector->send(new CreateLetterRequest(
                organisationId: $this->connector->organisationId(),
                fileUrl: $fileUrl,
                fileUrlSignature: $fileUrlSignature,
                fileOriginalName: $draft->fileName,
                addressPosition: $options['address_position'],
                autoSend: $this->createsSubmitted($draft, $options),
                deliveryProduct: $options['delivery_product'],
                printMode: $options['print_mode'],
                printSpectrum: $options['print_spectrum'],
            ));
        } catch (RequestException $exception) {
            throw $this->mapException($exception, rejectable: true);
        }

        return $this->created(Letter::fromResponse((array) $response->json()), $draft, $options);
    }

    /**
     * Whether the create call itself submits the letter.
     *
     * Never when Pingen is to put the address on: the letter must wait for
     * that, and the queued job submits it afterwards instead.
     *
     * @param  LetterDraft  $draft  What is being sent.
     * @param  array{auto_send: bool}  $options  The resolved options.
     */
    private function createsSubmitted(LetterDraft $draft, array $options): bool
    {
        return $draft->recipient === null && $options['auto_send'];
    }

    /**
     * Record and announce a created letter, and queue its address if it has one.
     *
     * @param  Letter  $letter  The letter as the API returned it.
     * @param  LetterDraft  $draft  What was sent.
     * @param  array{auto_send: bool, delivery_product: ?string, print_mode: ?string, print_spectrum: ?string}  $options  The resolved options.
     */
    private function created(Letter $letter, LetterDraft $draft, array $options): Letter
    {
        $this->recorder->record($letter, $this->connector->organisationId());

        LetterCreated::dispatch($letter);

        if ($draft->recipient !== null) {
            ApplyLetterAddress::dispatch(
                organisationId: $this->connector->organisationId(),
                letterId: $letter->id,
                recipient: $draft->recipient,
                placement: $draft->placement(),
                submit: $options['auto_send'],
                deliveryProduct: $options['delivery_product'],
                printMode: $options['print_mode'],
                printSpectrum: $options['print_spectrum'],
            );
        } elseif ($options['auto_send']) {
            LetterSubmitted::dispatch($letter);
        }

        return $letter;
    }

    /**
     * Read one letter.
     *
     * @param  string  $letterId  UUID of the letter.
     *
     * @throws PingenException When the API refuses.
     */
    public function get(string $letterId): Letter
    {
        try {
            $response = $this->connector->send(
                new GetLetterRequest($this->connector->organisationId(), $letterId)
            );
        } catch (RequestException $exception) {
            throw $this->mapException($exception);
        }

        return Letter::fromResponse((array) $response->json());
    }

    /**
     * List letters.
     *
     * @param  int|null  $page  Page number, 1-based.
     * @param  int|null  $limit  Letters per page.
     * @param  string|null  $sort  Sort expression, e.g. "-created_at".
     * @param  array<string, scalar>  $filter  Filters, keyed by field name.
     * @return array{data: array<int, Letter>, meta: array<string, mixed>, links: array<string, mixed>}
     *
     * @throws PingenException When the API refuses.
     */
    public function list(?int $page = null, ?int $limit = null, ?string $sort = null, array $filter = []): array
    {
        try {
            $response = $this->connector->send(new ListLettersRequest(
                organisationId: $this->connector->organisationId(),
                page: $page,
                limit: $limit,
                sort: $sort,
                filter: $filter,
            ));
        } catch (RequestException $exception) {
            throw $this->mapException($exception);
        }

        /** @var array<string, mixed> $body */
        $body = (array) $response->json();

        return [
            'data' => Letter::collectionFromResponse($body),
            'meta' => is_array($body['meta'] ?? null) ? $body['meta'] : [],
            'links' => is_array($body['links'] ?? null) ? $body['links'] : [],
        ];
    }

    /**
     * Change a draft letter.
     *
     * @param  string  $letterId  UUID of the draft.
     * @param  array<string, mixed>  $attributes  Attributes to change.
     *
     * @throws PingenException When the API refuses.
     */
    public function update(string $letterId, array $attributes): Letter
    {
        try {
            $response = $this->connector->send(
                new UpdateLetterRequest($this->connector->organisationId(), $letterId, $attributes)
            );
        } catch (RequestException $exception) {
            throw $this->mapException($exception, rejectable: true);
        }

        return Letter::fromResponse((array) $response->json());
    }

    /**
     * Submit a draft letter to production.
     *
     * The print options are required here, because this is the call that
     * decides how the letter is physically produced. They fall back to the
     * configured defaults when not given.
     *
     * @param  string  $letterId  UUID of the draft.
     * @param  string|null  $deliveryProduct  Postal product.
     * @param  string|null  $printMode  Simplex or duplex.
     * @param  string|null  $printSpectrum  Colour or greyscale.
     *
     * @throws ConfigurationException When an option is missing or not allowed.
     * @throws PingenException When the API refuses.
     */
    public function send(
        string $letterId,
        ?string $deliveryProduct = null,
        ?string $printMode = null,
        ?string $printSpectrum = null,
    ): Letter {
        $options = PrintOptions::resolve($deliveryProduct, $printMode, $printSpectrum);

        // The submit call is where the product is finally chosen, so this is
        // the last point at which the three can still be missing.
        PrintOptions::assertComplete($options, 'Submitting a letter');

        try {
            $response = $this->connector->send(new SendLetterRequest(
                organisationId: $this->connector->organisationId(),
                letterId: $letterId,
                deliveryProduct: (string) $options['delivery_product'],
                printMode: (string) $options['print_mode'],
                printSpectrum: (string) $options['print_spectrum'],
            ));
        } catch (RequestException $exception) {
            $status = $exception->getResponse()->status();

            Log::error('Pingen: submitting a letter failed', [
                'letter_id' => $letterId,
                'status' => $status,
            ]);

            if ($status === 409) {
                // Pingen answers a letter it will not post with a bare
                // "Invalid deliverable status", which says nothing about why.
                // In practice the letter failed inspection and is sitting on
                // action_required, and its event history gives the reason.
                throw new LetterRejectedException(
                    'Pingen will not submit letter '.$letterId.': it is not in a submittable state '
                    .'(409 Invalid deliverable status). A letter that failed inspection waits on '
                    .'action_required until the file is corrected — read its status and its event '
                    .'history for the reason.',
                    $status,
                    previous: $exception,
                );
            }

            throw $this->mapException($exception, rejectable: true);
        }

        $letter = Letter::fromResponse((array) $response->json());

        $this->recorder->record($letter, $this->connector->organisationId());

        LetterSubmitted::dispatch($letter);

        return $letter;
    }

    /**
     * Have Pingen put a recipient address on a letter, the way the placement says.
     *
     * This only starts the fix: Pingen answers at once, moves the letter to
     * `fixing` and inspects it again in the background. {@see ApplyLetterAddress}
     * is what waits for the outcome.
     *
     * @param  string  $letterId  UUID of the letter.
     * @param  Recipient  $recipient  The address to put on it.
     * @param  AddressPlacement  $placement  Into the file's window, or on a cover page.
     * @param  Letter|null  $letter  The letter as just read, to save reading it again.
     *
     * @throws LetterRejectedException When the letter is not in a state that allows it.
     * @throws PingenException When the API refuses otherwise.
     */
    public function applyAddress(
        string $letterId,
        Recipient $recipient,
        AddressPlacement $placement,
        ?Letter $letter = null,
    ): void {
        match ($placement) {
            AddressPlacement::Place => $this->placeAddress($letterId, $recipient),
            AddressPlacement::CoverPage => $this->addCoverPage($letterId, $recipient, $letter),
        };
    }

    /**
     * Have Pingen print a recipient address into the window of the letter's file.
     *
     * Pingen allows this only for a letter on `action_required` — in practice
     * one whose window was empty. A file that carries an address of its own
     * passes inspection as `valid`, and this is refused; a cover page is the
     * way to readdress that one.
     *
     * @param  string  $letterId  UUID of the letter.
     * @param  Recipient  $recipient  The address to print.
     *
     * @throws LetterRejectedException When the letter is not on action_required.
     * @throws PingenException When the API refuses otherwise.
     */
    public function placeAddress(string $letterId, Recipient $recipient): void
    {
        $this->sendAddress($letterId, $recipient, ApplyAddressRequest::PLACE_ADDRESS);
    }

    /**
     * Have Pingen put a cover page carrying a recipient address in front of the letter.
     *
     * Pingen has one endpoint for a letter that failed inspection and another
     * for one that passed it; this picks by the letter's current status. The
     * cover page adds a sheet, and its address is the one the letter goes to.
     *
     * @param  string  $letterId  UUID of the letter.
     * @param  Recipient  $recipient  The address to print.
     * @param  Letter|null  $letter  The letter as just read; null reads it.
     *
     * @throws LetterRejectedException When the letter is neither valid nor on action_required.
     * @throws PingenException When the API refuses otherwise.
     */
    public function addCoverPage(string $letterId, Recipient $recipient, ?Letter $letter = null): void
    {
        $letter ??= $this->get($letterId);

        $action = match ($letter->status) {
            LetterStatus::ActionRequired => ApplyAddressRequest::RESOLVE_COVER_PAGE,
            LetterStatus::Valid => ApplyAddressRequest::CREATE_COVER_PAGE,
            default => throw new LetterRejectedException(
                'Pingen adds a cover page only to a letter that is valid or on action_required; '
                ."letter {$letterId} is {$letter->rawStatus}.",
            ),
        };

        $this->sendAddress($letterId, $recipient, $action);
    }

    /**
     * Send one of the address endpoints, explaining the refusal Pingen leaves bare.
     *
     * @param  string  $letterId  UUID of the letter.
     * @param  Recipient  $recipient  The address.
     * @param  string  $action  The endpoint, one of the {@see ApplyAddressRequest} constants.
     *
     * @throws PingenException When the API refuses.
     */
    private function sendAddress(string $letterId, Recipient $recipient, string $action): void
    {
        try {
            $this->connector->send(new ApplyAddressRequest(
                organisationId: $this->connector->organisationId(),
                letterId: $letterId,
                recipient: $recipient,
                action: $action,
            ));
        } catch (RequestException $exception) {
            if ($exception->getResponse()->status() === 409) {
                // Pingen says only "Invalid letter status", which does not say
                // which status each endpoint wants.
                throw new LetterRejectedException(
                    "Pingen will not apply the address to letter {$letterId} through {$action}: the letter is "
                    .'not in a state that allows it (409 Invalid letter status). Placing an address needs a '
                    .'letter on action_required, typically one whose window was empty; a letter whose file '
                    .'already carries an address is valid and can only be readdressed with a cover page.',
                    409,
                    previous: $exception,
                );
            }

            throw $this->mapException($exception, rejectable: true);
        }
    }

    /**
     * Stop a submitted letter before it is printed.
     *
     * @param  string  $letterId  UUID of the letter.
     *
     * @throws PingenException When the API refuses, including when it is too late.
     */
    public function cancel(string $letterId): void
    {
        try {
            $this->connector->send(
                new CancelLetterRequest($this->connector->organisationId(), $letterId)
            );
        } catch (RequestException $exception) {
            // Rejectable: a 409 here is the API saying the letter is past the
            // point of stopping, which is a state the caller has to tell apart
            // from a provider that could not be reached. Both used to arrive as
            // the same class, leaving the distinction to be made on the message.
            throw $this->mapException($exception, rejectable: true);
        }
    }

    /**
     * Delete a draft letter.
     *
     * @param  string  $letterId  UUID of the draft.
     *
     * @throws PingenException When the API refuses.
     */
    public function delete(string $letterId): void
    {
        try {
            $this->connector->send(
                new DeleteLetterRequest($this->connector->organisationId(), $letterId)
            );
        } catch (RequestException $exception) {
            throw $this->mapException($exception);
        }
    }

    /**
     * Download the letter exactly as it will be printed.
     *
     * @param  string  $letterId  UUID of the letter.
     * @return string The raw file bytes.
     *
     * @throws PingenException When the API refuses.
     */
    public function downloadFile(string $letterId): string
    {
        try {
            $response = $this->connector->send(
                new DownloadLetterFileRequest($this->connector->organisationId(), $letterId)
            );
        } catch (RequestException $exception) {
            throw $this->mapException($exception);
        }

        return $response->body();
    }

    /**
     * Ask what a letter would cost, without creating one.
     *
     * @param  string  $country  Destination country, ISO 3166-1 alpha-2.
     * @param  string|null  $deliveryProduct  Postal product.
     * @param  string|null  $printMode  Simplex or duplex.
     * @param  string|null  $printSpectrum  Colour or greyscale.
     * @param  array<int, string>  $paperTypes  One entry per sheet, e.g. ['normal', 'qr'].
     *
     * @throws ConfigurationException When an option is missing or not allowed.
     * @throws PingenException When the API refuses.
     */
    public function calculatePrice(
        string $country,
        ?string $deliveryProduct = null,
        ?string $printMode = null,
        ?string $printSpectrum = null,
        array $paperTypes = [],
    ): LetterPrice {
        $options = PrintOptions::resolve($deliveryProduct, $printMode, $printSpectrum);

        // A price is a price *for a product*, so all three are required here
        // even though a draft is created without them.
        PrintOptions::assertComplete($options, 'Quoting a price');

        // One entry per sheet, and required by this endpoint. A caller asking
        // only what a letter to a country costs means the common case: one
        // ordinary sheet.
        $paperTypes = $paperTypes === [] ? ['normal'] : $paperTypes;

        try {
            $response = $this->connector->send(new CalculatePriceRequest(
                organisationId: $this->connector->organisationId(),
                country: $country,
                deliveryProduct: (string) $options['delivery_product'],
                printMode: (string) $options['print_mode'],
                printSpectrum: (string) $options['print_spectrum'],
                paperTypes: $paperTypes,
            ));
        } catch (RequestException $exception) {
            throw $this->mapException($exception, rejectable: true);
        }

        return LetterPrice::fromResponse((array) $response->json());
    }
}
