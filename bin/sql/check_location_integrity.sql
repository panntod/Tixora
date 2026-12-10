-- Read-only, jalankan sesudah migration 022. REVIEW tidak mengubah riwayat.
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL search_path=public,pg_catalog;
SELECT filename,applied_at FROM schema_migrations WHERE filename='022_event_location_editing.sql';
SELECT status,COUNT(*) AS jumlah FROM event_location_requests GROUP BY status ORDER BY status;
SELECT event_id,COUNT(*) AS pending_ganda FROM event_location_requests WHERE status='MENUNGGU' GROUP BY event_id HAVING COUNT(*)>1;
SELECT id,location_revision,ST_SRID(location::geometry) AS srid FROM events
WHERE location_revision<0 OR (location IS NOT NULL AND (ST_SRID(location::geometry)<>4326 OR ST_Y(location::geometry) NOT BETWEEN -90 AND 90 OR ST_X(location::geometry) NOT BETWEEN -180 AND 180));
-- Pending yang menjadi tidak layak tetap harus dapat ditolak atau ditarik (bukan disetujui).
SELECT r.id,e.judul_event,e.status_verifikasi,e.tanggal_mulai,r.base_revision,e.location_revision,
    CASE WHEN e.deleted_at IS NOT NULL THEN 'soft delete'
         WHEN r.owner_id<>e.owner_id OR r.base_revision<>e.location_revision THEN 'revisi/owner berbeda'
         WHEN e.status_verifikasi NOT IN ('DISETUJUI','TERBIT') THEN 'status berubah'
         WHEN e.tanggal_mulai<=clock_timestamp()::timestamp THEN 'acara mulai'
         WHEN EXISTS(SELECT 1 FROM ticket_checkin_logs l WHERE l.event_id=e.id) OR EXISTS(SELECT 1 FROM tickets t WHERE t.event_id=e.id AND (t.status_tiket='SUDAH_PAKAI' OR t.status_kehadiran IS TRUE)) THEN 'sudah check-in'
         WHEN u.deleted_at IS NOT NULL OR u.is_active IS DISTINCT FROM TRUE OR u.role_id<>'b0000000-0000-4000-8000-000000000002' OR u.status_pengajuan IS DISTINCT FROM 'DISETUJUI' THEN 'owner tidak layak'
    END AS perlu_review
FROM event_location_requests r JOIN events e ON e.id=r.event_id JOIN users u ON u.id=r.owner_id WHERE r.status='MENUNGGU';
-- Setiap request seharusnya memiliki audit requested, terminal decision, dan applied jika disetujui.
SELECT r.id,r.status FROM event_location_requests r
WHERE NOT EXISTS(SELECT 1 FROM event_owner_action_logs l WHERE l.event_id=r.event_id AND l.target_id=r.id AND l.action_type='location.requested')
   OR (r.status<>'MENUNGGU' AND NOT EXISTS(SELECT 1 FROM event_owner_action_logs l WHERE l.event_id=r.event_id AND l.target_id=r.id AND l.action_type=CASE r.status WHEN 'DISETUJUI' THEN 'location.approved' WHEN 'DITOLAK' THEN 'location.rejected' ELSE 'location.withdrawn' END))
   OR (r.status='DISETUJUI' AND NOT EXISTS(SELECT 1 FROM event_owner_action_logs l WHERE l.event_id=r.event_id AND l.target_id=r.id AND l.action_type='location.applied'));
SELECT 'events' AS tabel,count(*) AS jumlah FROM events
UNION ALL SELECT 'tickets',count(*) FROM tickets
UNION ALL SELECT 'payments',count(*) FROM payments
UNION ALL SELECT 'ticket_checkin_logs',count(*) FROM ticket_checkin_logs
UNION ALL SELECT 'committees',count(*) FROM committees
UNION ALL SELECT 'rundowns',count(*) FROM rundowns
UNION ALL SELECT 'rab_details',count(*) FROM rab_details;
COMMIT;
