<?php

namespace App\Domains\Academic\Enums;

/**
 * The kind of a slot in a lesson time pattern (pola jam). Only slots of kind
 * pelajaran get a lesson number (jam ke-).
 */
enum JenisSlotJam: string
{
    case Pelajaran = 'pelajaran';
    case Istirahat = 'istirahat';
    case Upacara = 'upacara';
    case Apel = 'apel';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Pelajaran => 'Pelajaran',
            self::Istirahat => 'Istirahat',
            self::Upacara => 'Upacara',
            self::Apel => 'Apel',
            self::Lainnya => 'Lainnya',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $jenis) {
            $options[$jenis->value] = $jenis->label();
        }

        return $options;
    }
}
