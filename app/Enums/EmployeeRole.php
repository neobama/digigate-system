<?php

namespace App\Enums;

enum EmployeeRole: string
{
    case Employee = 'employee';
    case Technical = 'technical';
    case Finance = 'finance';
    case Supervisor = 'supervisor';

    public function label(): string
    {
        return match ($this) {
            self::Employee => 'Karyawan',
            self::Technical => 'Teknis',
            self::Finance => 'Finance',
            self::Supervisor => 'Supervisor',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $role) => [$role->value => $role->label()])
            ->all();
    }
}
