<?php

namespace App\Enums;

enum Role:string
{
    case Owner = 'owner';
    case Cashier = 'cashier';
    case Purchasing = 'purchasing';
    case Accountant = 'accountant';


    public function label(): string{
        return match ($this) {
            self::Owner => 'Pemilik',
            self::Cashier => 'kasir',
            self::Purchasing => 'pembelian',
            self::Accountant => 'akuntant',
        };
    }
}