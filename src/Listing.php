<?php

namespace DazzaDev\SifenPy;

use DazzaDev\SifenXmlGenerator\DataLoader;
use InvalidArgumentException;

/**
 * SIFEN catalogs (document types, cities, units, currencies...) to populate forms.
 */
class Listing
{
    /**
     * Names of the available catalogs
     *
     * @return string[]
     */
    public static function catalogs(): array
    {
        return DataLoader::catalogs();
    }

    /**
     * Items of a catalog, each with at least code and name
     *
     * @return array<int, array>
     */
    public static function get(string $catalog): array
    {
        if (! in_array($catalog, self::catalogs(), true)) {
            throw new InvalidArgumentException("Unknown catalog: {$catalog}");
        }

        return (new DataLoader($catalog))->all();
    }
}
