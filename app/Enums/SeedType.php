<?php

namespace App\Enums;

enum SeedType: string
{
    /** An address a tech entered or picked on the map. */
    case FieldFind = 'field_find';

    /** A Joby job (connector in relay 05). */
    case Joby = 'joby';
}
