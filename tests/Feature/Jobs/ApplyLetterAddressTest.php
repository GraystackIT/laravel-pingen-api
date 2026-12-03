<?php

declare(strict_types=1);

use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Enums\AddressPlacement;
use GraystackIT\Pingen\Events\LetterAddressApplied;
use GraystackIT\Pingen\Events\LetterAddressFailed;
use GraystackIT\Pingen\Events\LetterSubmitted;
use GraystackIT\Pingen\Jobs\ApplyLetterAddress;
use GraystackIT\Pingen\Requests\LetterEvents\ListLetterEventsRequest;
use GraystackIT\Pingen\Requests\Letters\ApplyAddressRequest;
use GraystackIT\Pingen\Requests\Letters\GetLetterRequest;
use GraystackIT\Pingen\Requests\Letters\SendLetterRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

const JOB_LETTER = '11111111-2222-4333-8444-555555555555';

beforeEach(function (): void {
    Http::fake([
        'identity-staging.pingen.com/*' => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
    ]);

    Queue::fake();
    Event::fake([LetterAddressApplied::class, LetterAddressFailed::class, LetterSubmitted::class]);
});

function addressJob(
    AddressPlacement $placement = AddressPlacement::Place,
    bool $applied = false,
    bool $submit = false,
    ?int $deadline = null,
): ApplyLetterAddress {
    return new ApplyLetterAddress(
        organisationId: '00000000-0000-4000-8000-000000000001',
        letterId: JOB_LETTER,
        recipient: new Recipient("Test Recipient\nExample Street 1\n1010 Example City", 'AT'),
        placement: $placement,
        submit: $submit,
        applied: $applied,
        deadline: $deadline,
    );
}

/**
 * A mock answering the letter and its history.
 *
 * @param  array<string, mixed>  $letter  Letter attributes.
 * @param  array<int, array{0: string, 1?: array<int, mixed>}>  $events  Event history.
 * @param  array<class-string, MockResponse>  $more  Further responses.
 */
function letterMock(array $letter, array $events = [], array $more = []): MockClient
{
    return new MockClient([
        GetLetterRequest::class => MockResponse::make(letterResponse($letter), 200),
        ListLetterEventsRequest::class => MockResponse::make(letterEventsResponse($events), 200),
        ...$more,
    ]);
}

/**
 * The request classes the mock was asked, in order.
 *
 * @return array<int, class-string>
 */
function askedFor(MockClient $mock): array
{
    return array_map(
        static fn ($response): string => $response->getPendingRequest()->getRequest()::class,
        $mock->getRecordedResponses(),
    );
}

it('waits while Pingen is still inspecting the file', function (string $status): void {
    $mock = letterMock(['status' => $status]);

    addressJob()->handle(serviceWithMock($mock));

    expect(askedFor($mock))->toBe([GetLetterRequest::class]);

    Queue::assertPushed(ApplyLetterAddress::class, fn (ApplyLetterAddress $job): bool => $job->applied === false);
    Event::assertNothingDispatched();
})->with(['validating', 'processing', 'fixing']);

it('treats a valid letter without a page count as still being worked on', function (): void {
    // Seen on staging right after a cover page was requested: the letter
    // reads valid for a moment before the second inspection begins.
    $mock = letterMock(['status' => 'valid', 'file_pages' => null], [['created'], ['content_passed_inspection']]);

    addressJob(AddressPlacement::CoverPage, applied: true)->handle(serviceWithMock($mock));

    Queue::assertPushed(ApplyLetterAddress::class, fn (ApplyLetterAddress $job): bool => $job->applied === true);
    Event::assertNothingDispatched();
});

it('places the address once the inspection found the window empty', function (): void {
    $mock = letterMock(
        ['status' => 'action_required', 'address' => ''],
        [['created'], ['content_failed_inspection', ['address_empty']]],
        [ApplyAddressRequest::class => MockResponse::make('', 202)],
    );

    $job = addressJob();
    $job->handle(serviceWithMock($mock));

    expect(askedFor($mock))->toBe([GetLetterRequest::class, ListLetterEventsRequest::class, ApplyAddressRequest::class])
        ->and($mock->getLastPendingRequest()->getUrl())->toEndWith('/'.JOB_LETTER.'/resolve/place-address');

    // The next look carries the same deadline: the whole wait is bounded,
    // not each step of it.
    Queue::assertPushed(ApplyLetterAddress::class, fn (ApplyLetterAddress $next): bool => $next->applied === true
        && $next->deadline === $job->deadline);
    Event::assertNothingDispatched();
});

it('adds a cover page to a letter whose file has an address of its own', function (): void {
    $mock = letterMock(
        ['status' => 'valid'],
        [['created'], ['content_passed_inspection']],
        [ApplyAddressRequest::class => MockResponse::make('', 202)],
    );

    addressJob(AddressPlacement::CoverPage)->handle(serviceWithMock($mock));

    expect($mock->getLastPendingRequest()->getUrl())->toEndWith('/'.JOB_LETTER.'/create-cover-page');

    Queue::assertPushed(ApplyLetterAddress::class, fn (ApplyLetterAddress $job): bool => $job->applied === true);
});

it('will not place an address over one the file already carries', function (): void {
    // Pingen refuses this with a bare 409. Posting the letter anyway would
    // send it to whatever the file says, so the job stops and says why.
    $mock = letterMock(['status' => 'valid'], [['created'], ['content_passed_inspection']]);

    addressJob()->handle(serviceWithMock($mock));

    expect(askedFor($mock))->not->toContain(ApplyAddressRequest::class);

    Event::assertDispatched(LetterAddressFailed::class, fn (LetterAddressFailed $event): bool => str_contains($event->reason, 'already carries an address of its own (Test Recipient, Example Street 1, 1010 Example City)'));
    Queue::assertNothingPushed();
});

it('announces the address once Pingen reports it placed', function (): void {
    $mock = letterMock(['status' => 'valid'], [
        ['created'], ['content_failed_inspection', ['address_empty']], ['address_placed'], ['content_passed_inspection'],
    ]);

    addressJob(applied: true)->handle(serviceWithMock($mock));

    Event::assertDispatched(LetterAddressApplied::class, fn (LetterAddressApplied $event): bool => $event->letter->id === JOB_LETTER);
    Event::assertNotDispatched(LetterSubmitted::class);
    expect(askedFor($mock))->not->toContain(SendLetterRequest::class);
    Queue::assertNothingPushed();
});

it('submits the letter afterwards when auto-sending was asked for', function (): void {
    $mock = letterMock(
        ['status' => 'valid'],
        [['created'], ['cover_page_created'], ['content_passed_inspection']],
        [SendLetterRequest::class => MockResponse::make(letterResponse(['status' => 'submitted']), 200)],
    );

    addressJob(AddressPlacement::CoverPage, applied: true, submit: true)->handle(serviceWithMock($mock));

    $body = json_decode((string) $mock->getLastPendingRequest()->body(), true);

    expect(askedFor($mock))->toContain(SendLetterRequest::class)
        ->and($body['data']['attributes']['delivery_product'])->toBe('cheap');

    Event::assertDispatched(LetterAddressApplied::class);
    Event::assertDispatched(LetterSubmitted::class);
});

it('reports a letter that still fails inspection after the fix, with the reason', function (): void {
    $mock = letterMock(['status' => 'action_required'], [
        ['created'], ['content_failed_inspection', ['address_empty']], ['address_placed'],
        ['content_failed_inspection', ['fonts_not_embedded']],
    ]);

    addressJob(applied: true)->handle(serviceWithMock($mock));

    Event::assertDispatched(LetterAddressFailed::class, fn (LetterAddressFailed $event): bool => $event->reason === 'Pingen applied the address but the letter still fails inspection (fonts_not_embedded).'
        && $event->letter?->id === JOB_LETTER);
    Queue::assertNothingPushed();
});

it('does nothing for a letter a previous run already finished', function (): void {
    // A queue retry, or the same idempotency key sent twice, must neither
    // apply the address again nor announce it twice.
    $mock = letterMock(['status' => 'submitted'], [['created'], ['address_placed'], ['content_passed_inspection']]);

    addressJob(submit: true)->handle(serviceWithMock($mock));

    expect(askedFor($mock))->toBe([GetLetterRequest::class, ListLetterEventsRequest::class]);
    Event::assertNothingDispatched();
    Queue::assertNothingPushed();
});

it('gives up on a letter that cannot take an address any more', function (): void {
    $mock = letterMock(['status' => 'cancelled']);

    addressJob()->handle(serviceWithMock($mock));

    Event::assertDispatched(LetterAddressFailed::class, fn (LetterAddressFailed $event): bool => str_contains($event->reason, 'The letter is cancelled'));
    Queue::assertNothingPushed();
});

it('turns a refusal from Pingen into a failure instead of retrying', function (): void {
    $mock = letterMock(
        ['status' => 'action_required'],
        [['created'], ['content_failed_inspection', ['address_empty']]],
        [ApplyAddressRequest::class => MockResponse::make(errorResponse('conflict_state', ''), 409)],
    );

    addressJob()->handle(serviceWithMock($mock));

    Event::assertDispatched(LetterAddressFailed::class, fn (LetterAddressFailed $event): bool => str_contains($event->reason, '409 Invalid letter status'));
    Queue::assertNothingPushed();
});

it('gives up once the deadline has passed', function (): void {
    $mock = letterMock(['status' => 'validating']);

    addressJob(deadline: now()->subSecond()->getTimestamp())->handle(serviceWithMock($mock));

    expect($mock->getRecordedResponses())->toBe([]);
    Event::assertDispatched(LetterAddressFailed::class, fn (LetterAddressFailed $event): bool => str_contains($event->reason, 'did not settle within 30 minutes'));
    Queue::assertNothingPushed();
});

it('announces the failure when the queue gives up on it', function (): void {
    addressJob()->failed(new RuntimeException('Pingen is unreachable'));

    Event::assertDispatched(LetterAddressFailed::class, fn (LetterAddressFailed $event): bool => $event->reason === 'Gave up waiting for Pingen: Pingen is unreachable.');
});

it('runs on the configured queue after the poll interval', function (): void {
    config()->set('pingen.address_job.connection', 'redis');
    config()->set('pingen.address_job.queue', 'pingen');
    config()->set('pingen.address_job.poll_seconds', 15);

    $job = addressJob();

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('pingen')
        ->and($job->delay)->toBe(15)
        ->and($job->backoff())->toBe(15)
        ->and($job->retryUntil()->getTimestamp())->toBe($job->deadline);
});

it('survives being serialised onto a queue', function (): void {
    $copy = unserialize(serialize(addressJob(AddressPlacement::CoverPage, submit: true)));

    expect($copy->recipient->address)->toBe("Test Recipient\nExample Street 1\n1010 Example City")
        ->and($copy->placement)->toBe(AddressPlacement::CoverPage)
        ->and($copy->submit)->toBeTrue();
});
