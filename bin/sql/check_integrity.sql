-- READ ONLY. Jalankan seluruh script pada skema 022; tidak mengubah data.
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL search_path = public, pg_catalog;
SET LOCAL TIME ZONE 'Asia/Jakarta';
-- BLOKIR: periksa sebelum deploy; query historis 021, legacy harga dapat memerlukan review manual.
SELECT 'BLOKIR' AS tingkat, 'role_wajib' AS pemeriksaan, q.id FROM (SELECT v.id::text AS id FROM (VALUES ('b0000000-0000-4000-8000-000000000001'::uuid),('b0000000-0000-4000-8000-000000000002'::uuid),('b0000000-0000-4000-8000-000000000003'::uuid)) v(id) LEFT JOIN roles r ON r.id=v.id WHERE r.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kategori_lintas_acara' AS pemeriksaan, q.id FROM (SELECT t.id::text FROM tickets t LEFT JOIN ticket_categories c ON c.id=t.ticket_category_id WHERE t.ticket_category_id IS NOT NULL AND (c.id IS NULL OR c.event_id<>t.event_id)) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pembayaran_pemilik' AS pemeriksaan, q.id FROM (SELECT p.id::text FROM payments p LEFT JOIN tickets t ON t.id=p.ticket_id WHERE t.id IS NULL OR p.user_id<>t.user_id) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'rundown_lintas_acara' AS pemeriksaan, q.id FROM (SELECT r.id::text FROM rundowns r LEFT JOIN committees c ON c.id=r.committee_id WHERE r.committee_id IS NOT NULL AND (c.id IS NULL OR c.event_id<>r.event_id)) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'checkin_relasi_status_waktu' AS pemeriksaan, q.id FROM (SELECT l.id::text FROM ticket_checkin_logs l LEFT JOIN tickets t ON t.id=l.ticket_id WHERE t.id IS NULL OR l.event_id<>t.event_id OR l.participant_id<>t.user_id OR t.status_tiket IS DISTINCT FROM 'SUDAH_PAKAI' OR t.status_kehadiran IS DISTINCT FROM TRUE OR l.checked_in_at<t.waktu_daftar) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pengguna_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM users WHERE is_active IS NULL OR (status_pengajuan IS NOT NULL AND status_pengajuan NOT IN ('MENUNGGU','DISETUJUI','DITOLAK'))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'acara_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM events WHERE status_verifikasi IS NULL OR status_verifikasi NOT IN ('DRAF','MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','DITOLAK','SELESAI','BATAL') OR kuota<0 OR tanggal_selesai<tanggal_mulai OR (status_verifikasi IN ('MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','SELESAI') AND (tanggal_selesai<=tanggal_mulai OR kuota<=0))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kategori_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM ticket_categories WHERE kuota<0 OR harga<0 OR harga='NaN'::numeric OR wajib_ktm IS NULL OR berakhir_dijual<mulai_dijual) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kehadiran_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM tickets WHERE status_tiket IS NULL OR status_tiket NOT IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI','BATAL') OR status_kehadiran IS NULL OR status_kehadiran IS DISTINCT FROM (status_tiket='SUDAH_PAKAI') OR waktu_daftar IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pembayaran_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM payments WHERE status NOT IN ('MENUNGGU','BERHASIL','KEDALUWARSA','DIBATALKAN') OR jumlah<=0 OR jumlah='NaN'::numeric OR created_at IS NULL OR batas_waktu<=created_at OR (status='BERHASIL' AND (dibayar_pada IS NULL OR dibayar_pada<created_at OR dibayar_pada>batas_waktu)) OR (status<>'BERHASIL' AND dibayar_pada IS NOT NULL) OR (snapshot_harga IS NOT NULL AND (snapshot_harga<0 OR snapshot_harga='NaN'::numeric))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'rab_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM rab_details WHERE rencana IS NULL OR realisasi IS NULL OR rencana<0 OR realisasi<0 OR rencana='NaN'::numeric OR realisasi='NaN'::numeric) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pendaftaran_ganda' AS pemeriksaan, q.id FROM (SELECT event_id::text||'/'||user_id::text FROM tickets WHERE status_tiket IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI') GROUP BY event_id,user_id HAVING COUNT(*)>1) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'order_ganda' AS pemeriksaan, q.id FROM (SELECT ticket_id::text FROM payments GROUP BY ticket_id HAVING COUNT(*)>1) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'checkin_ganda' AS pemeriksaan, q.id FROM (SELECT ticket_id::text FROM ticket_checkin_logs GROUP BY ticket_id HAVING COUNT(*)>1) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kuota_acara' AS pemeriksaan, q.id FROM (SELECT e.id::text FROM events e JOIN tickets t ON t.event_id=e.id WHERE t.status_tiket IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI') GROUP BY e.id,e.kuota HAVING COUNT(*)>e.kuota) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kuota_kategori' AS pemeriksaan, q.id FROM (SELECT c.id::text FROM ticket_categories c JOIN tickets t ON t.ticket_category_id=c.id WHERE t.status_tiket IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI') GROUP BY c.id,c.kuota HAVING COUNT(*)>c.kuota) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'alokasi_kategori' AS pemeriksaan, q.id FROM (SELECT e.id::text FROM events e JOIN ticket_categories c ON c.event_id=e.id GROUP BY e.id,e.kuota HAVING SUM(c.kuota)>e.kuota) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'status_tiket_pembayaran' AS pemeriksaan, q.id FROM (SELECT t.id::text FROM tickets t LEFT JOIN payments p ON p.ticket_id=t.id LEFT JOIN ticket_categories c ON c.id=t.ticket_category_id WHERE
 (t.status_tiket='MENUNGGU_PEMBAYARAN' AND p.status IS DISTINCT FROM 'MENUNGGU') OR
 (p.id IS NOT NULL AND ((p.status='MENUNGGU' AND t.status_tiket<>'MENUNGGU_PEMBAYARAN') OR (p.status IN ('KEDALUWARSA','DIBATALKAN') AND t.status_tiket<>'BATAL') OR (p.status='BERHASIL' AND t.status_tiket NOT IN ('AKTIF','SUDAH_PAKAI','BATAL')))) OR
 (t.status_tiket IN ('AKTIF','SUDAH_PAKAI') AND COALESCE((to_jsonb(t)->>'harga_saat_daftar')::numeric, c.harga,0)>0 AND p.status IS DISTINCT FROM 'BERHASIL') OR
 ((to_jsonb(t)->>'harga_saat_daftar') IS NOT NULL AND ((to_jsonb(t)->>'harga_saat_daftar')::numeric=0 AND p.id IS NOT NULL OR p.id IS NOT NULL AND (p.jumlah<>(to_jsonb(t)->>'harga_saat_daftar')::numeric OR (p.snapshot_harga IS NOT NULL AND p.snapshot_harga<>(to_jsonb(t)->>'harga_saat_daftar')::numeric))))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'event_owner_orphan' AS pemeriksaan, q.id FROM (SELECT e.id::text FROM events e LEFT JOIN users u ON u.id=e.owner_id WHERE u.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'user_role_orphan' AS pemeriksaan, q.id FROM (SELECT u.id::text FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE r.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'peserta_or_event_orphan' AS pemeriksaan, q.id FROM (SELECT t.id::text FROM tickets t LEFT JOIN users u ON u.id=t.user_id LEFT JOIN events e ON e.id=t.event_id WHERE u.id IS NULL OR e.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kategori_orphan' AS pemeriksaan, q.id FROM (SELECT c.id::text FROM ticket_categories c LEFT JOIN events e ON e.id=c.event_id WHERE e.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'operasional_orphan' AS pemeriksaan, q.id FROM (SELECT x.id::text FROM (SELECT id,event_id FROM committees UNION ALL SELECT id,event_id FROM rundowns UNION ALL SELECT id,event_id FROM rab_details) x LEFT JOIN events e ON e.id=x.event_id WHERE e.id IS NULL) AS q(id)

UNION ALL
SELECT 'BLOKIR' AS tingkat, 'rundown_waktu' AS pemeriksaan, q.id FROM (SELECT id::text FROM rundowns WHERE NOT (btrim(waktu_mulai) ~ '^([0-9]|[01][0-9]|2[0-3])[.:][0-5][0-9]$' AND btrim(waktu_selesai) ~ '^([0-9]|[01][0-9]|2[0-3])[.:][0-5][0-9]$' AND lpad(replace(btrim(waktu_selesai),':','.'),5,'0') > lpad(replace(btrim(waktu_mulai),':','.'),5,'0'))) AS q(id);
-- REVIEW: backlog operasional, bukan alasan menghapus histori.
SELECT 'REVIEW' AS tingkat,'pending_expired' AS pemeriksaan,count(*) AS jumlah FROM payments p JOIN tickets t ON t.id=p.ticket_id JOIN events e ON e.id=t.event_id WHERE p.status='MENUNGGU' AND LEAST(p.batas_waktu,e.tanggal_mulai)<=clock_timestamp()::timestamp
UNION ALL SELECT 'REVIEW','event_ended',count(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi='TERBIT' AND tanggal_selesai<=clock_timestamp()::timestamp
UNION ALL SELECT 'REVIEW','admin_aktif',count(*) FROM users WHERE role_id='b0000000-0000-4000-8000-000000000001' AND is_active IS TRUE AND deleted_at IS NULL
UNION ALL SELECT 'REVIEW','constraint_not_valid',count(*) FROM pg_constraint WHERE connamespace='public'::regnamespace AND NOT convalidated;
SELECT filename,applied_at FROM schema_migrations ORDER BY filename;
SELECT conrelid::regclass AS tabel, conname, convalidated FROM pg_constraint WHERE connamespace='public'::regnamespace AND NOT convalidated ORDER BY 1,2;
SELECT tgrelid::regclass AS tabel, tgname, tgenabled FROM pg_trigger WHERE NOT tgisinternal AND tgrelid IN ('events'::regclass,'tickets'::regclass,'payments'::regclass,'event_location_requests'::regclass,'ticket_checkin_logs'::regclass) ORDER BY 1,2;
SELECT event_id,count(*) FROM event_location_requests WHERE status='MENUNGGU' GROUP BY event_id HAVING count(*)>1;
COMMIT;
