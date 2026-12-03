<?php

declare(strict_types=1);

namespace GraystackIT\Pingen\Enums;

/**
 * How Pingen puts a recipient address given through the API onto a letter.
 */
enum AddressPlacement: string
{
    /**
     * Print the address into the window of the uploaded file. Adds no sheet,
     * but needs the address window of the file to be empty: Pingen only does
     * it for a letter whose inspection failed, typically with `address_empty`.
     */
    case Place = 'place';

    /**
     * Put a cover page carrying the address in front of the file. Works
     * whether or not the file has an address of its own, and adds a sheet.
     */
    case CoverPage = 'cover';
}
