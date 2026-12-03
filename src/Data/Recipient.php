<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Data;

use GraystackIT\Pingen\Exceptions\ConfigurationException;

/**
 * A recipient address for Pingen to put on a letter itself.
 *
 * Pingen takes the address as the lines to print and the destination country
 * on its own; it appends the country name itself, so the lines end with the
 * postcode and town. Both are checked here, before anything is uploaded, so a
 * bad address fails in the caller's request rather than minutes later in a
 * queued job.
 */
final class Recipient
{
    /**
     * Longest address Pingen accepts, per its API specification.
     */
    public const MAX_LENGTH = 255;

    /**
     * The address lines, separated by "\n".
     */
    public readonly string $address;

    /**
     * Destination country, ISO 3166-1 alpha-2, upper case.
     */
    public readonly string $country;

    /**
     * @param  string|array<int, string>  $address  The lines to print, as one "\n"-separated string or a list.
     *                                              Without the country: Pingen adds that itself.
     * @param  string  $country  Destination country, ISO 3166-1 alpha-2.
     *
     * @throws ConfigurationException When the address is empty or too long, or the country is not two letters.
     */
    public function __construct(string|array $address, string $country)
    {
        $lines = is_array($address) ? $address : preg_split('/\R/u', $address);

        $lines = array_values(array_filter(
            array_map(static fn (mixed $line): string => trim((string) $line), (array) $lines),
            static fn (string $line): bool => $line !== '',
        ));

        $address = implode("\n", $lines);

        if ($address === '') {
            throw new ConfigurationException('A recipient address needs at least one line.');
        }

        if (mb_strlen($address) > self::MAX_LENGTH) {
            throw new ConfigurationException(
                'A recipient address may be at most '.self::MAX_LENGTH.' characters long; this one has '
                .mb_strlen($address).'.'
            );
        }

        $country = strtoupper(trim($country));

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new ConfigurationException(
                "The recipient country [{$country}] is not an ISO 3166-1 alpha-2 code such as CH or AT."
            );
        }

        $this->address = $address;
        $this->country = $country;
    }

    /**
     * The attributes Pingen expects for this address.
     *
     * @return array{address: string, country: string}
     */
    public function toAttributes(): array
    {
        return [
            'address' => $this->address,
            'country' => $this->country,
        ];
    }
}
