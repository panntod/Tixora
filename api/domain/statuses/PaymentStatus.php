<?php
declare(strict_types=1);

final class PaymentStatus
{
    public const PENDING = 'MENUNGGU';
    public const SUCCEEDED = 'BERHASIL';
    public const EXPIRED = 'KEDALUWARSA';
    public const CANCELLED = 'DIBATALKAN';
}
