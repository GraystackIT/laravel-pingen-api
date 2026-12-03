<?php

declare(strict_types=1);

use GraystackIT\Pingen\Data\Letter;
use GraystackIT\Pingen\Enums\LetterStatus;

it('reads a letter out of a JSON:API document', function (): void {
    $letter = Letter::fromResponse(letterResponse(['status' => 'sent', 'tracking_number' => 'TRACK-1']));

    expect($letter->id)->toBe('11111111-2222-4333-8444-555555555555')
        ->and($letter->status)->toBe(LetterStatus::Sent)
        ->and($letter->rawStatus)->toBe('sent')
        ->and($letter->fileOriginalName)->toBe('invoice.pdf')
        ->and($letter->filePages)->toBe(2)
        ->and($letter->country)->toBe('AT')
        ->and($letter->priceValue)->toBe(1.65)
        ->and($letter->priceCurrency)->toBe('CHF')
        ->and($letter->trackingNumber)->toBe('TRACK-1')
        ->and($letter->createdAt?->toDateString())->toBe('2026-11-06');
});

it('keeps an unrecognised status instead of throwing', function (): void {
    // Pingen extends its vocabulary without this package being released. A
    // status we have never seen must still be readable, not fatal.
    $letter = Letter::fromResponse(letterResponse(['status' => 'something_new_in_2027']));

    expect($letter->status)->toBe(LetterStatus::Unknown)
        ->and($letter->rawStatus)->toBe('something_new_in_2027');
});

it('survives a document with almost nothing in it', function (): void {
    $letter = Letter::fromResponse(['data' => ['id' => 'l-1', 'type' => 'letters']]);

    expect($letter->id)->toBe('l-1')
        ->and($letter->status)->toBe(LetterStatus::Unknown)
        ->and($letter->filePages)->toBeNull()
        ->and($letter->paperTypes)->toBe([])
        ->and($letter->submittedAt)->toBeNull();
});

it('reads a collection document', function (): void {
    $letters = Letter::collectionFromResponse([
        'data' => [
            letterResponse([], 'a-1')['data'],
            letterResponse(['status' => 'sent'], 'b-2')['data'],
        ],
    ]);

    expect($letters)->toHaveCount(2)
        ->and($letters[0]->id)->toBe('a-1')
        ->and($letters[1]->status)->toBe(LetterStatus::Sent);
});

it('keeps the whole resource for anything not modelled', function (): void {
    $letter = Letter::fromResponse(letterResponse(['some_future_field' => 'value']));

    expect($letter->raw['attributes']['some_future_field'])->toBe('value');
});

it('knows which statuses are drafts and which are final', function (): void {
    expect(LetterStatus::Valid->isDraft())->toBeTrue()
        ->and(LetterStatus::ActionRequired->isDraft())->toBeTrue()
        ->and(LetterStatus::Sent->isDraft())->toBeFalse()
        ->and(LetterStatus::Sent->isFinal())->toBeTrue()
        ->and(LetterStatus::Delivered->isFinal())->toBeTrue()
        ->and(LetterStatus::CancelledExpired->isFinal())->toBeTrue()
        ->and(LetterStatus::Processing->isFinal())->toBeFalse()
        ->and(LetterStatus::Submitted->isFinal())->toBeFalse();
});

it('maps every status Pingen lists', function (string $raw): void {
    // The list Pingen's API specification gives (the letter statistics
    // endpoint enumerates it). None of them may fall through to Unknown.
    expect(LetterStatus::tryFrom($raw))->not->toBeNull()
        ->and(LetterStatus::from($raw))->not->toBe(LetterStatus::Unknown);
})->with([
    'accepted', 'action_required', 'awaiting_credits', 'cancelled', 'cancelled_expired', 'cancelling',
    'delivered', 'expired', 'fixing', 'inspection', 'invalid', 'printing', 'processing', 'rejected',
    'sent', 'submitted', 'transferring', 'undeliverable', 'unprintable', 'valid', 'validating',
]);

it('knows which statuses are still being worked on', function (): void {
    // Confirmed on staging: a letter Pingen is putting an address on reads
    // `fixing` until the second inspection finishes.
    expect(LetterStatus::Fixing->isPending())->toBeTrue()
        ->and(LetterStatus::Validating->isPending())->toBeTrue()
        ->and(LetterStatus::Valid->isPending())->toBeFalse()
        ->and(LetterStatus::AwaitingCredits->needsAttention())->toBeTrue()
        ->and(LetterStatus::Unprintable->isFailed())->toBeTrue();
});

it('recognises the statuses observed on a live account', function (string $raw, LetterStatus $expected): void {
    // Captured from staging: a letter is created `validating`, and a file the
    // inspection cannot clear lands on `action_required` rather than failing.
    $letter = Letter::fromResponse(['data' => [
        'id' => 'l-1',
        'type' => 'letters',
        'attributes' => ['status' => $raw],
    ]]);

    expect($letter->status)->toBe($expected)
        ->and($letter->rawStatus)->toBe($raw);
})->with([
    ['validating', LetterStatus::Validating],
    ['action_required', LetterStatus::ActionRequired],
]);

it('does not treat action_required as the end of the road', function (): void {
    // It reads like a dead end and is not one: the file can be corrected and
    // the letter submitted, so an application must not archive it.
    expect(LetterStatus::ActionRequired->isFinal())->toBeFalse()
        ->and(LetterStatus::ActionRequired->needsAttention())->toBeTrue()
        ->and(LetterStatus::Invalid->isFinal())->toBeTrue();
});

it('treats a validated letter as still unspent', function (): void {
    // Confirmed against staging: a letter created through the API settles on
    // `valid`, not `draft`, once the inspection passes. Anything that asks
    // "can this still be changed" must accept both, or every API-created
    // letter looks committed the moment it becomes usable.
    expect(LetterStatus::Valid->isDraft())->toBeTrue()
        ->and(LetterStatus::Valid->isFinal())->toBeFalse()
        ->and(LetterStatus::from('valid'))->toBe(LetterStatus::Valid);
});
