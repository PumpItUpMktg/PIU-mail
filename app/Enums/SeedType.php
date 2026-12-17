<?php

namespace App\Enums;

enum SeedType: string
{
    /** An address a tech entered or picked on the map. */
    case FieldFind = 'field_find';

    /** A Joby job (connector in relay 05). */
    case Joby = 'joby';

    /** Homes of website visitors SQID identified (one area per county per month). */
    case WebsiteVisitor = 'website_visitor';

    /** Look-alike neighbors of one website visitor's home (one area per visitor). */
    case VisitorNeighbors = 'visitor_neighbors';
}
