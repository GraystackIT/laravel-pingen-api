<?php

declare(strict_types=1);

use GraystackIT\Pingen\Data\Recipient;
use GraystackIT\Pingen\Exceptions\ConfigurationException;

it('joins the lines and upper-cases the country', function (): void {
    $recipient = new Recipient(['  Test Recipient ', '', 'Example Street 1', '1010 Example City'], 'at');

    expect($recipient->address)->toBe("Test Recipient\nExample Street 1\n1010 Example City")
        ->and($recipient->country)->toBe('AT')
        ->and($recipient->toAttributes())->toBe([
            'address' => "Test Recipient\nExample Street 1\n1010 Example City",
            'country' => 'AT',
        ]);
});

it('accepts the lines as one string, whatever the line endings', function (): void {
    $recipient = new Recipient("Test Recipient\r\nExample Street 1\n\n1010 Example City\n", 'CH');

    expect($recipient->address)->toBe("Test Recipient\nExample Street 1\n1010 Example City");
});

it('refuses an empty address', function (): void {
    new Recipient(" \n ", 'AT');
})->throws(ConfigurationException::class, 'at least one line');

it('refuses an address longer than Pingen accepts', function (): void {
    new Recipient(str_repeat('x', Recipient::MAX_LENGTH + 1), 'AT');
})->throws(ConfigurationException::class, 'at most 255 characters');

it('refuses a country that is not a two-letter code', function (string $country): void {
    new Recipient('Test Recipient', $country);
})->throws(ConfigurationException::class, 'ISO 3166-1 alpha-2')->with(['AUT', 'Austria', 'A1', '']);
