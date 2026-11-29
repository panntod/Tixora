<?php
declare(strict_types=1);

final class EventStatus
{
    public const DRAFT = 'DRAF';
    public const PENDING_REVIEW = 'MENUNGGU_TINJAUAN';
    public const APPROVED = 'DISETUJUI';
    public const PUBLISHED = 'TERBIT';
    public const REJECTED = 'DITOLAK';
    public const COMPLETED = 'SELESAI';
    public const CANCELLED = 'BATAL';

    public const ALL = [
        self::DRAFT, self::PENDING_REVIEW, self::APPROVED,
        self::PUBLISHED, self::REJECTED, self::COMPLETED, self::CANCELLED,
    ];

    public static function normalize(string $status): string
    {
        return strtoupper(trim($status)) === 'PUBLISHED' ? self::PUBLISHED : strtoupper(trim($status));
    }

    public static function label(string $status): string
    {
        $status = self::normalize($status);
        return [
            self::DRAFT => 'Draf',
            self::PENDING_REVIEW => 'Menunggu tinjauan',
            self::APPROVED => 'Disetujui',
            self::PUBLISHED => 'Terbit',
            self::REJECTED => 'Ditolak',
            self::COMPLETED => 'Selesai',
            self::CANCELLED => 'Dibatalkan',
            'PUBLISHED' => 'Terbit (legacy)',
        ][$status] ?? 'Status tidak dikenal';
    }
}
