<?php

namespace App\Enums;

enum VoucherConnectionStatus: string
{
    case Connected = 'connected';
    case Disconnected = 'disconnected';
    case Unknown = 'unknown';

    public static function fromLiveStatus(?string $status): self
    {
        return match ($status) {
            'connected' => self::Connected,
            'idle' => self::Disconnected,
            default => self::Unknown,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Connected => 'Connected',
            self::Disconnected => 'Disconnected',
            self::Unknown => 'Unknown',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Connected => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::Disconnected => 'bg-slate-100 text-slate-600 ring-slate-500/20',
            self::Unknown => 'bg-amber-50 text-amber-700 ring-amber-600/20',
        };
    }
}
