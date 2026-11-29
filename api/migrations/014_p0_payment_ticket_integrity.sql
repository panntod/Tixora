-- Migrasi 014: penguatan integritas transaksi pembayaran dan kepemilikan tiket.
-- Tidak menghapus atau mengubah data. Jika data lama melanggar aturan, migrasi
-- sengaja berhenti agar data dapat direkonsiliasi secara manual sebelum constraint dibuat.

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM tickets
        WHERE status_tiket IN ('AKTIF', 'MENUNGGU_PEMBAYARAN', 'SUDAH_PAKAI')
        GROUP BY event_id, user_id
        HAVING COUNT(*) > 1
    ) THEN
        RAISE EXCEPTION
            'Migrasi 014 dihentikan: ditemukan tiket aktif/reservasi ganda per user-event. Rekonsiliasi data secara manual tanpa menghapus riwayat sebelum menjalankan ulang.';
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_indexes
        WHERE schemaname = current_schema()
          AND indexname = 'uq_tickets_one_per_user_event'
    ) THEN
        CREATE UNIQUE INDEX uq_tickets_one_per_user_event
            ON tickets (event_id, user_id)
            WHERE status_tiket IN ('AKTIF', 'MENUNGGU_PEMBAYARAN', 'SUDAH_PAKAI');
    END IF;

    IF EXISTS (
        SELECT 1
        FROM payments
        GROUP BY ticket_id
        HAVING COUNT(*) > 1
    ) THEN
        RAISE EXCEPTION
            'Migrasi 014 dihentikan: ditemukan lebih dari satu order pembayaran untuk satu tiket. Rekonsiliasi order secara manual sebelum menjalankan ulang.';
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_indexes
        WHERE schemaname = current_schema()
          AND indexname = 'uq_payments_one_order_per_ticket'
    ) THEN
        CREATE UNIQUE INDEX uq_payments_one_order_per_ticket
            ON payments (ticket_id);
    END IF;
END $$;

-- Nominal order pembayaran harus positif; order gratis tidak dibuat di tabel payments.
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'chk_payments_jumlah_positive'
          AND conrelid = 'payments'::regclass
    ) THEN
        IF EXISTS (SELECT 1 FROM payments WHERE jumlah <= 0) THEN
            RAISE EXCEPTION
                'Migrasi 014 dihentikan: ditemukan order pembayaran dengan jumlah <= 0. Periksa data sebelum menjalankan ulang.';
        END IF;

        ALTER TABLE payments
            ADD CONSTRAINT chk_payments_jumlah_positive CHECK (jumlah > 0) NOT VALID;
    END IF;
END $$;
