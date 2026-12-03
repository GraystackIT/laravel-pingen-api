<?php

declare(strict_types=1);

use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Requests\Letters\ApplyAddressRequest;
use GraystackIT\Pingen\Requests\Letters\CalculatePriceRequest;
use GraystackIT\Pingen\Requests\Letters\CreateLetterRequest;
use GraystackIT\Pingen\Requests\Letters\SendLetterRequest;
use GraystackIT\Pingen\Requests\Letters\UpdateLetterRequest;
use GraystackIT\Pingen\Requests\Webhooks\CreateWebhookRequest;

/**
 * Decode a request body back into an array.
 *
 * @return array<string, mixed>
 */
function decodedBody(object $request): array
{
    return json_decode((string) $request->body(), true, 512, JSON_THROW_ON_ERROR);
}

it('wraps attributes in the JSON:API envelope', function (): void {
    $body = decodedBody(new CreateLetterRequest(
        organisationId: 'org-1',
        fileUrl: 'https://storage.example.test/u',
        fileUrlSignature: 'sig',
        fileOriginalName: 'invoice.pdf',
        addressPosition: 'left',
    ));

    expect($body)->toHaveKey('data')
        ->and($body['data']['type'])->toBe('letters')
        ->and($body['data']['attributes']['file_original_name'])->toBe('invoice.pdf')
        ->and($body['data']['attributes']['address_position'])->toBe('left');
});

it('drops attributes that were not given', function (): void {
    // An absent attribute means "use the account default"; an explicit null
    // would mean "unset it". Every optional argument here means the former, so
    // nulls must not reach the wire.
    $body = decodedBody(new CreateLetterRequest(
        organisationId: 'org-1',
        fileUrl: 'https://storage.example.test/u',
        fileUrlSignature: 'sig',
        fileOriginalName: 'invoice.pdf',
        addressPosition: 'left',
    ));

    expect($body['data']['attributes'])->not->toHaveKey('delivery_product')
        ->and($body['data']['attributes'])->not->toHaveKey('print_mode')
        ->and($body['data']['attributes'])->not->toHaveKey('meta_data');
});

it('keeps a false auto_send, which is not the same as absent', function (): void {
    $body = decodedBody(new CreateLetterRequest(
        organisationId: 'org-1',
        fileUrl: 'https://storage.example.test/u',
        fileUrlSignature: 'sig',
        fileOriginalName: 'invoice.pdf',
        addressPosition: 'left',
        autoSend: false,
    ));

    expect($body['data']['attributes'])->toHaveKey('auto_send')
        ->and($body['data']['attributes']['auto_send'])->toBeFalse();
});

it('never sends meta data', function (): void {
    // Pingen's meta_data is a fixed recipient/sender schema, not free storage:
    // anything else is refused with a 400 and the letter is not created.
    $create = decodedBody(new CreateLetterRequest(
        organisationId: 'org-1',
        fileUrl: 'https://storage.example.test/u',
        fileUrlSignature: 'sig',
        fileOriginalName: 'invoice.pdf',
        addressPosition: 'left',
    ));
    $send = decodedBody(new SendLetterRequest('org-1', 'letter-7', 'cheap', 'simplex', 'grayscale'));

    expect($create['data']['attributes'])->not->toHaveKey('meta_data')
        ->and($send['data']['attributes'])->not->toHaveKey('meta_data');
});

it('sends a recipient address to the endpoint it names', function (string $action): void {
    $request = new ApplyAddressRequest(
        organisationId: 'org-1',
        letterId: 'letter-7',
        recipient: new Recipient("Test Recipient\nExample Street 1\n1010 Example City", 'at'),
        action: $action,
    );

    expect($request->resolveEndpoint())->toBe('/organisations/org-1/deliveries/letters/letter-7/'.$action)
        ->and(decodedBody($request)['data'])->toBe([
            'id' => 'letter-7',
            'type' => 'letters',
            'attributes' => [
                'address' => "Test Recipient\nExample Street 1\n1010 Example City",
                'country' => 'AT',
            ],
        ]);
})->with([
    ApplyAddressRequest::PLACE_ADDRESS,
    ApplyAddressRequest::RESOLVE_COVER_PAGE,
    ApplyAddressRequest::CREATE_COVER_PAGE,
]);

it('uses the right resource type per endpoint', function (): void {
    $price = decodedBody(new CalculatePriceRequest('org-1', 'AT', 'cheap', 'simplex', 'grayscale'));
    $webhook = decodedBody(new CreateWebhookRequest('org-1', 'letters', 'https://app.test/hook', 'key'));

    // The price calculator is its own resource type; Pingen rejects the
    // document with "Value \"letter_price_calculator\" is required" otherwise.
    expect($price['data']['type'])->toBe('letter_price_calculator')
        ->and($webhook['data']['type'])->toBe('webhooks')
        ->and($webhook['data']['attributes']['signing_key'])->toBe('key');
});

it('builds the endpoints the API documents', function (): void {
    expect((new CreateLetterRequest('org-1', 'u', 's', 'f.pdf', 'left'))->resolveEndpoint())
        ->toBe('/organisations/org-1/deliveries/letters')
        ->and((new CalculatePriceRequest('org-1', 'AT', 'cheap', 'simplex', 'grayscale'))->resolveEndpoint())
        ->toBe('/organisations/org-1/deliveries/letters/price-calculator')
        ->and((new CreateWebhookRequest('org-1', 'letters', 'https://app.test/hook', 'key'))->resolveEndpoint())
        ->toBe('/organisations/org-1/webhooks');
});

it('carries the resource id on a PATCH and omits it on a create', function (): void {
    // Pingen requires data.id on every PATCH - the id is in the path too, but
    // the document is rejected without it - and the server assigns the id on
    // a create, so sending one there is wrong.
    $send = decodedBody(new SendLetterRequest('org-1', 'letter-7', 'cheap', 'simplex', 'grayscale'));
    $update = decodedBody(new UpdateLetterRequest('org-1', 'letter-7', ['print_mode' => 'duplex']));
    $create = decodedBody(new CreateLetterRequest(
        organisationId: 'org-1',
        fileUrl: 'https://storage.example.test/u',
        fileUrlSignature: 'sig',
        fileOriginalName: 'invoice.pdf',
        addressPosition: 'left',
    ));

    expect($send['data']['id'])->toBe('letter-7')
        ->and($update['data']['id'])->toBe('letter-7')
        ->and($create['data'])->not->toHaveKey('id');
});
