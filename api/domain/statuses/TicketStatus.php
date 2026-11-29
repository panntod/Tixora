<?php
declare(strict_types=1);

final class TicketStatus
{
    public const ACTIVE = 'AKTIF';
    public const PENDING_PAYMENT = 'MENUNGGU_PEMBAYARAN';
    public const USED = 'SUDAH_PAKAI';
    public const CANCELLED = 'BATAL';

    public const ONE_PER_EVENT_STATUSES = [self::ACTIVE, self::PENDING_PAYMENT, self::USED];
    public const QUOTA_CONSUMING_STATUSES = [self::ACTIVE, self::PENDING_PAYMENT, self::USED];
}
