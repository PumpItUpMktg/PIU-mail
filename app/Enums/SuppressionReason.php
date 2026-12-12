<?php

namespace App\Enums;

enum SuppressionReason: string
{
    case DoNotMail = 'do_not_mail';
    case ExistingCustomer = 'existing_customer';
    case Complaint = 'complaint';
    case ReturnedMail = 'returned_mail';
    case DanielsLaw = 'daniels_law';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DoNotMail => 'Asked not to be mailed',
            self::ExistingCustomer => 'Existing customer',
            self::Complaint => 'Complaint',
            self::ReturnedMail => 'Returned mail',
            self::DanielsLaw => "Daniel's Law notice",
            self::Other => 'Other',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $r) => [$r->value => $r->label()])->all();
    }
}
