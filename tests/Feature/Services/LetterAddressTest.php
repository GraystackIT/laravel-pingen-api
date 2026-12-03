<?php

declare(strict_types=1);

use GraystackIT\Pingen\Data\LetterDraft;
use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Enums\AddressPlacement;
use GraystackIT\Pingen\Events\LetterSubmitted;
use GraystackIT\Pingen\Exceptions\ConfigurationException;
use GraystackIT\Pingen\Exceptions\LetterRejectedException;
use GraystackIT\Pingen\Jobs\ApplyLetterAddress;
use GraystackIT\Pingen\Requests\FileUpload\RequestFileUploadRequest;
use GraystackIT\Pingen\Requests\FileUpload\UploadFileRequest;
use GraystackIT\Pingen\Requests\Letters\ApplyAddressRequest;
use GraystackIT\Pingen\Requests\Letters\CreateLetterRequest;
use GraystackIT\Pingen\Requests\Letters\GetLetterRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

beforeEach(function (): void {
    Http::fake([
        'identity-staging.pingen.com/*' => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
    ]);
});

function testRecipient(): Recipient
{
    return new Recipient("Test Recipient\nExample Street 1\n1010 Example City", 'AT');
}

it('creates a letter with a recipient as a draft and queues the address', function (): void {
    Queue::fake();
    Event::fake([LetterSubmitted::class]);

    $mock = new MockClient([
        RequestFileUploadRequest::class => MockResponse::make(fileUploadResponse(), 200),
        UploadFileRequest::class => MockResponse::make('', 200),
        CreateLetterRequest::class => MockResponse::make(letterResponse(['status' => 'validating']), 201),
    ]);

    $letter = serviceWithMock($mock)->send(new LetterDraft(
        contents: 'PDF-BYTES',
        fileName: 'invoice.pdf',
        autoSend: true,
        recipient: testRecipient(),
        addressPlacement: AddressPlacement::CoverPage,
    ));

    // Auto-sending would post the letter before the address is on it: the
    // create call must not submit, the job does that afterwards.
    $body = json_decode((string) $mock->getLastPendingRequest()->body(), true);

    expect($body['data']['attributes']['auto_send'])->toBeFalse();

    Event::assertNotDispatched(LetterSubmitted::class);

    Queue::assertPushed(ApplyLetterAddress::class, fn (ApplyLetterAddress $job): bool => $job->letterId === $letter->id
        && $job->organisationId === '00000000-0000-4000-8000-000000000001'
        && $job->placement === AddressPlacement::CoverPage
        && $job->submit === true
        && $job->deliveryProduct === 'cheap'
        && $job->applied === false
        && $job->recipient->country === 'AT');
});

it('uses the configured placement when the draft names none', function (): void {
    Queue::fake();
    config()->set('pingen.defaults.address_placement', 'cover');

    $mock = new MockClient([
        RequestFileUploadRequest::class => MockResponse::make(fileUploadResponse(), 200),
        UploadFileRequest::class => MockResponse::make('', 200),
        CreateLetterRequest::class => MockResponse::make(letterResponse(['status' => 'validating']), 201),
    ]);

    serviceWithMock($mock)->send(new LetterDraft('PDF-BYTES', 'invoice.pdf', recipient: testRecipient()));

    Queue::assertPushed(ApplyLetterAddress::class, fn (ApplyLetterAddress $job): bool => $job->placement === AddressPlacement::CoverPage
        && $job->submit === false);
});

it('refuses an unknown placement before anything is uploaded', function (): void {
    Queue::fake();
    config()->set('pingen.defaults.address_placement', 'envelope');

    $mock = new MockClient([]);

    try {
        serviceWithMock($mock)->send(new LetterDraft('PDF-BYTES', 'invoice.pdf', recipient: testRecipient()));
    } finally {
        expect($mock->getRecordedResponses())->toBe([]);
        Queue::assertNothingPushed();
    }
})->throws(ConfigurationException::class, '[envelope]');

it('queues nothing for a letter without a recipient', function (): void {
    Queue::fake();

    $mock = new MockClient([
        RequestFileUploadRequest::class => MockResponse::make(fileUploadResponse(), 200),
        UploadFileRequest::class => MockResponse::make('', 200),
        CreateLetterRequest::class => MockResponse::make(letterResponse(), 201),
    ]);

    serviceWithMock($mock)->send(new LetterDraft('PDF-BYTES', 'invoice.pdf'));

    Queue::assertNothingPushed();
});

it('places an address into the window', function (): void {
    $mock = new MockClient([ApplyAddressRequest::class => MockResponse::make('', 202)]);

    serviceWithMock($mock)->letters()->placeAddress('letter-7', testRecipient());

    expect($mock->getLastPendingRequest()->getUrl())->toEndWith('/deliveries/letters/letter-7/resolve/place-address');
});

it('picks the cover page endpoint by the letter status', function (string $status, string $endpoint): void {
    $mock = new MockClient([
        GetLetterRequest::class => MockResponse::make(letterResponse(['status' => $status], 'letter-7'), 200),
        ApplyAddressRequest::class => MockResponse::make('', 202),
    ]);

    serviceWithMock($mock)->letters()->addCoverPage('letter-7', testRecipient());

    expect($mock->getLastPendingRequest()->getUrl())->toEndWith('/deliveries/letters/letter-7/'.$endpoint);
})->with([
    ['action_required', 'resolve/cover-page'],
    ['valid', 'create-cover-page'],
]);

it('refuses a cover page for a letter that is past it, without asking Pingen', function (): void {
    $mock = new MockClient([
        GetLetterRequest::class => MockResponse::make(letterResponse(['status' => 'submitted'], 'letter-7'), 200),
    ]);

    serviceWithMock($mock)->letters()->addCoverPage('letter-7', testRecipient());
})->throws(LetterRejectedException::class, 'letter letter-7 is submitted');

it('explains the bare 409 Pingen answers a misplaced address with', function (): void {
    $mock = new MockClient([
        ApplyAddressRequest::class => MockResponse::make(errorResponse('conflict_state', ''), 409),
    ]);

    serviceWithMock($mock)->letters()->placeAddress('letter-7', testRecipient());
})->throws(LetterRejectedException::class, 'can only be readdressed with a cover page');
