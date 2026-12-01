<?php

namespace App\Enums;

/** Lob postcard sizes (owner: all three, chosen per mailing via the design). */
enum PostcardSize: string
{
    case Small = '4x6';
    case Medium = '6x9';
    case Large = '6x11';

    public function label(): string
    {
        return str_replace('x', '×', $this->value).' in';
    }

    /** List price per card (print + First Class postage) from config. */
    public function price(): float
    {
        return (float) config("piu.lob.prices.{$this->value}");
    }
}
